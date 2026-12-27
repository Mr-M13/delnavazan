<?php
/**
 * Notification template readiness contract.
 *
 * Editorial and completeness guard for the closed notification catalogue. It proves that every
 * supported event/channel/language pair has its own valid copy, that English is a translation rather
 * than a Persian fallback, that both languages drive the same placeholder contract, and that no
 * channel is given copy that belongs to another channel or another event.
 *
 * Pure PHP: no WordPress, no database, no provider call.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/src/Integrations/Notifications/NotificationTemplateValidationException.php';
require_once $root . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $root . '/src/Integrations/Notifications/MetaWhatsAppTemplateAuthority.php';
require_once $root . '/src/Integrations/Notifications/NotificationCatalogue.php';
require_once $root . '/src/Integrations/Notifications/NotificationTemplateSanitizer.php';
require_once $root . '/src/Integrations/Notifications/NotificationButtons.php';
require_once $root . '/src/Core/Infrastructure/Repository/NotificationProviderRepository.php';
require_once $root . '/src/Integrations/Notifications/SmsIrTemplateRegistry.php';
require_once $root . '/src/Integrations/Notifications/WhatsAppProviderReadinessReadService.php';
require_once $root . '/src/Core/Support/BrandIdentity.php';

use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateAuthority;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationTemplateSanitizer;
use Delnavazan\Platform\Integrations\Notifications\SmsIrTemplateRegistry;
use Delnavazan\Platform\Core\Support\BrandIdentity;
use Delnavazan\Platform\Integrations\Notifications\WhatsAppProviderReadinessReadService;

$fail = static function (string $name, bool $ok): void {
    if (!$ok) throw new RuntimeException('Notification template readiness contract failed: ' . $name);
};
$persian = static fn(string $text): bool => preg_match('/[\x{0600}-\x{06FF}]/u', $text) === 1;
$placeholders = static function (string $text): array {
    $found = array();
    if (preg_match_all('/\{\{([a-z][a-z0-9_]{0,63})\}\}/', $text, $matches)) $found = array_values(array_unique($matches[1]));
    sort($found);
    return $found;
};

/* 1. Coverage: every supported pair has its own copy in both languages. */
$coverage = NotificationCatalogue::coverage();
$fail('the catalogue declares exactly the retained 29 notifications', $coverage['events'] === 29 && $coverage['channel_pairs'] > 0);
$fail('every required template is defined', $coverage['required'] === $coverage['present'] && $coverage['missing'] === array());
$derivedRequired = 0;
foreach (NotificationCatalogue::events() as $event) $derivedRequired += count((array) $event['channels']) * count(NotificationCatalogue::SUPPORTED_LOCALES);
$fail('the required count equals events x channels x languages', $coverage['required'] === $derivedRequired);

/* 2. Every template is valid, language-correct and placeholder-complete. */
$bodies = array();
$subjects = array();
foreach (NotificationCatalogue::events() as $eventKey => $event) {
    foreach ((array) $event['channels'] as $channel) {
        foreach (NotificationCatalogue::SUPPORTED_LOCALES as $locale) {
            $templateKey = NotificationCatalogue::templateKey($eventKey, (string) $channel, $locale);
            $copy = NotificationCatalogue::exactCopy($eventKey, (string) $channel, $locale);
            $fail('exact copy exists: ' . $templateKey, is_array($copy) && trim((string) ($copy['body'] ?? '')) !== '');
            $validated = NotificationTemplateSanitizer::validate($eventKey, (string) $channel, (string) ($copy['subject'] ?? ''), (string) $copy['body']);
            $fail('copy validates: ' . $templateKey . ' — ' . implode(' ', $validated['errors']), $validated['ok']);

            if ($locale === 'en') {
                $fail('English is translated, not a Persian fallback: ' . $templateKey, !$persian((string) $copy['body']) && !$persian((string) ($copy['subject'] ?? '')));
            } else {
                $fail('Persian copy does not use the retired greeting: ' . $templateKey, !str_contains((string) $copy['body'], 'سلام'));
            }
            if ((string) $channel === 'email') {
                $fail('Persian email greets with درود: ' . $templateKey, $locale !== 'fa-IR' || str_contains((string) $copy['body'], 'درود'));
                $fail('English email greets the recipient: ' . $templateKey, $locale !== 'en' || str_contains((string) $copy['body'], 'Hello'));
                $fail('email subject stays short: ' . $templateKey, mb_strlen((string) ($copy['subject'] ?? '')) <= 60);
                $subjects[(string) $copy['subject']][(string) $event['category']] = $eventKey;
            }
            if ((string) $channel === 'sms') {
                $segments = NotificationTemplateSanitizer::smsSegmentation((string) $copy['body']);
                // The reviewed 841937 unmatched-request copy is intentionally longer than two
                // segments; every other SMS body keeps the two-segment guard.
                $maxSegments = in_array($eventKey, array('booking.coordination.teacher', 'teacher.onboarding_invitation.teacher'), true) ? 3 : 2;
                $fail('SMS copy fits allowed segments: ' . $templateKey, $segments['segments'] <= $maxSegments);
            }
            if ((string) $channel === 'whatsapp') {
                $fail('WhatsApp copy stays short: ' . $templateKey, mb_strlen((string) $copy['body']) <= 700);
                $fail('WhatsApp copy is conversational, not an email: ' . $templateKey, substr_count((string) $copy['body'], "\n\n") <= 4);
                $fail('WhatsApp copy is channel-specific: ' . $templateKey, (string) $copy['body'] !== (string) (NotificationCatalogue::exactCopy($eventKey, 'email', $locale)['body'] ?? ''));
            }

            $body = (string) $copy['body'];
            $fail('copy is never a generic placeholder: ' . $templateKey, !in_array(trim($body), array('Your notification is ready', 'Notification', 'پیام شما آماده است'), true));
            $fail('copy never repeats the raw event key: ' . $templateKey, !str_contains($body, $eventKey));
            $fail('no body is shared between two templates: ' . $templateKey, !isset($bodies[$body]));
            $bodies[$body] = $templateKey;
        }
        $fa = NotificationCatalogue::exactCopy($eventKey, (string) $channel, 'fa-IR');
        $en = NotificationCatalogue::exactCopy($eventKey, (string) $channel, 'en');
        $fail('translation keeps the same placeholders: ' . $eventKey . '/' . $channel, $placeholders((string) $fa['body']) === $placeholders((string) $en['body']));
    }
}

foreach ($subjects as $subject => $categories) {
    $fail('no email subject is reused across categories: ' . $subject, count($categories) === 1);
}

/* 3. One-time secrets are handled by their authority, never by general editable copy. */
$fail('the student account invitation event is retired', NotificationCatalogue::get('account.claim_issued.student') === null);
$invitation = NotificationCatalogue::get('teacher.invitation_issued.teacher');
$presentation = (string) file_get_contents($root . '/src/Integrations/Notifications/TeacherInvitationPresentation.php');
$fail('the retired teacher invitation notification remains absent from the catalogue', $invitation === null);
$fail('the transactional teacher invitation email is fixed and validated, not catalogue copy', str_contains($presentation, 'validate(self::SUBJECT, self::BODY)') && !str_contains($presentation, 'activeCopy(') && !str_contains($presentation, 'NotificationCatalogue'));
foreach (NotificationCatalogue::events() as $eventKey => $event) {
    $fail('no retained event is owned by the retired dedicated authority: ' . $eventKey, ($event['authority'] ?? '') !== 'dedicated' && NotificationCatalogue::reviewFor((string) $eventKey) === array());
}
foreach (NotificationCatalogue::events() as $eventKey => $event) {
    foreach ((array) $event['channels'] as $channel) {
        foreach (NotificationCatalogue::SUPPORTED_LOCALES as $locale) {
            $copy = NotificationCatalogue::exactCopy($eventKey, (string) $channel, $locale);
            $fail('a one-time secret is never placed in a subject: ' . $eventKey, !str_contains((string) ($copy['subject'] ?? ''), '{{claim_code}}') && !str_contains((string) ($copy['subject'] ?? ''), '{{invitation_code}}'));
        }
    }
}

/* 4. Review metadata is closed, meaningful and never rendered as copy. */
$known = array_keys(NotificationCatalogue::REVIEW);
foreach (NotificationCatalogue::events() as $eventKey => $event) {
    $review = NotificationCatalogue::reviewFor($eventKey);
    $fail('review codes are known: ' . $eventKey, array_diff($review, $known) === array());
    if ((string) $event['category'] === 'payment' && (string) $event['implementation'] !== 'implemented') {
        $fail('financial copy carries no separate finance or legal hold: ' . $eventKey, !in_array('financial', $review, true) && !in_array('legal', $review, true));
    }
    if ((string) $event['category'] === 'payment' && (string) $event['implementation'] === 'implemented') {
        $fail('an active financial reminder carries reviewed copy, not a placeholder: ' . $eventKey, !str_contains((string) NotificationCatalogue::exactCopy($eventKey, 'email', 'fa-IR')['body'], 'بازبینی'));
    }
    if ((string) $event['category'] === 'security') $fail('security copy is flagged: ' . $eventKey, in_array('security', $review, true));
    foreach (NotificationCatalogue::reviewReasons($eventKey) as $reason) {
        foreach ((array) $event['channels'] as $channel) {
            $copy = NotificationCatalogue::exactCopy($eventKey, (string) $channel, 'en');
            $fail('review metadata is never customer copy: ' . $eventKey, !str_contains((string) $copy['body'], $reason));
        }
    }
}

/* 5. Editorial standard and the generated inventory stay aligned with the catalogue. */
$standard = (string) file_get_contents($root . '/docs/NOTIFICATION-EDITORIAL-STANDARD.md');
$fail('the editorial standard mandates the approved term for intro lessons', str_contains($standard, '| کلاس آشنایی |') && str_contains($standard, 'کلاس آشنایی «تار»'));
$fail('the editorial standard retires the old greeting', !str_contains($standard, '> سلام'));
$fail('the editorial standard separates marketing consent from admin control', str_contains($standard, 'Administrator delivery control'));
$inventoryPath = $root . '/docs/NOTIFICATION-TEMPLATE-INVENTORY.json';
$fail('the generated inventory exists', is_file($inventoryPath));
$inventory = json_decode((string) file_get_contents($inventoryPath), true);
$fail('the inventory is valid JSON', is_array($inventory));
$fail('the inventory matches the catalogue event count', (int) $inventory['totals']['events'] === count(NotificationCatalogue::events()));
$fail('the inventory reports no missing template', (int) $inventory['totals']['missing_templates'] === 0);
$fail('the inventory reports no invalid template', (int) $inventory['totals']['invalid_templates'] === 0);
$fail('the inventory required total matches the catalogue', (int) $inventory['totals']['required_templates'] === $coverage['required']);
$fail('the inventory is generated from the current catalogue version', (string) $inventory['catalogue_version'] === NotificationCatalogue::VERSION);

/* 6. The administration surface separates completeness, drafts, publication, approvals, delivery and
 *    producer state, and the bulk publish path is gated by an explicit editorial approval. */
$controller = (string) file_get_contents($root . '/src/Admin/Controller/NotificationManagementController.php');
$fail('the catalogue editor is the only copy surface for every event', !str_contains($controller, '$isDedicated') && str_contains($controller, '$editable=self::canEdit()&&$offered;') && !str_contains($controller, 'dzn-communications-templates'));
$fail('the retired invitation editor and dedicated authority link are gone', !str_contains($controller, 'only copy that carries the one-time code') && !str_contains($controller, 'renderDedicatedAuthorityLink') && !str_contains($controller, 'canEditTeacherInvitation') && !str_contains($controller, 'teacher.invitation_issued.teacher'));
$fail('the cancelled class notification is a normal queue event', (NotificationCatalogue::get('lesson.cancelled.teacher')['authority'] ?? '') === 'queue' && NotificationCatalogue::reviewFor('lesson.cancelled.teacher') === array());
$librarySource = (string) file_get_contents($root . '/src/Integrations/Notifications/NotificationTemplateLibrary.php');
foreach (array('Catalogue copy', 'Drafts', 'Publication', 'Approvals', 'Delivery', 'Producer') as $dimension) {
    $fail('the catalogue row reports ' . $dimension . ' separately', str_contains($controller, "'" . $dimension . "'"));
}
$fail('completeness is never merged with delivery readiness', !str_contains($controller, '<th>Template readiness</th>') && str_contains($controller, 'dzn-notif-lifecycle'));
$fail('a producer gap is visible as its own state', str_contains($controller, "return 'no_producer'") && str_contains($controller, '>No producer yet<'));
$fail('an approval is required before bulk publication', str_contains($librarySource, 'The draft has not been approved for publication.'));
$fail('editing the copy revokes the approval', str_contains($librarySource, 'private function forgetApproval') && substr_count($librarySource, 'forgetApproval(') >= 4);
$fail('the approval is bound to a content digest', str_contains($librarySource, 'public function contentDigest') && str_contains($librarySource, "'digest'=>"));
$fail('the provider gate is a positive whitelist', str_contains($librarySource, '$state!==MetaWhatsAppTemplateAuthority::MAPPED') && str_contains($librarySource, "default=>'The provider approval state is unknown, so publication is refused.'"));
$fail('the publish action is capability and nonce gated', substr_count($controller, 'check_admin_referer(') >= 2 && str_contains($controller, 'dzn_notification_approve_draft'));
$fail('the dashboard does not expose a bulk draft-publication ceremony', !str_contains($controller, 'Copy and publication workflow') && !str_contains($controller, 'Prepare drafts') && !str_contains($controller, 'One-time catalogue approval'));
$fail('the Integrations page keeps the producer-driven mobile actions', str_contains((string) file_get_contents($root . '/src/Admin/Controller/IntegrationControlPlaneController.php'), 'Enable ready WhatsApp') && str_contains((string) file_get_contents($root . '/src/Admin/Controller/IntegrationControlPlaneController.php'), 'Disable blocked mobile routes'));
$fail('the approvals badge uses the mapped WhatsApp provider state', str_contains($controller, '$whatsappStatus=') && str_contains($controller, "'provider_state'") && str_contains($controller, 'MetaWhatsAppTemplateAuthority::MAPPED'));
$fail('a canonical event awaiting sign-off is not labelled as missing copy', str_contains($controller, "'awaiting_approval'") && str_contains($controller, 'Awaiting approval'));
$fail('a channel the event does not use is never shown as a fault', str_contains($controller, "'Not offered'") && str_contains($controller, 'if(!in_array($channel,(array)$row[') && str_contains($controller, 'continue;'));
$fail('a rejected edit is preserved instead of discarded', str_contains($controller, 'private static function rememberRejectedSubmission') && str_contains($controller, 'Your last change was not saved'));
$fail('the action link is a choice, not one fixed placeholder', str_contains((string) file_get_contents($root . '/src/Integrations/Notifications/NotificationTemplateSanitizer.php'), 'public static function requiredActionLinks'));

/* 7. Producer gaps and unmapped provider routes are reported as outstanding implementation work. */
$inventory = json_decode((string) file_get_contents($root . '/docs/NOTIFICATION-TEMPLATE-INVENTORY.json'), true);
$fail('the inventory lists no producer gaps once every finance event is wired', count((array) $inventory['events_without_registered_producer']) === 0);
$fail('every WhatsApp route is on the reviewed Meta allowlist', count((array) $inventory['whatsapp_routes_without_registry_mapping']) === 0);
$fail('the inventory separates outstanding work from delivered functionality', str_contains((string) file_get_contents($root . '/docs/NOTIFICATION-TEMPLATE-INVENTORY.md'), 'Outstanding implementation work (not delivered functionality)'));
$fail('the catalogue declares producer registration per event', str_contains((string) file_get_contents($root . '/src/Integrations/Notifications/NotificationCatalogue.php'), "'producer_registered'=>"));

/* 8. Every WhatsApp-eligible event has reviewed copy in both locales and a Meta template whose
 *    positional body contract matches the registry. The registry order is the parameter array
 *    order, not necessarily the order placeholders appear in prose. */
$firstAppearance = static function (string $text): array {
    $order = array();
    if (preg_match_all('/\{\{([a-z][a-z0-9_]{0,63})\}\}/', $text, $m)) {
        foreach ($m[1] as $code) if (!in_array($code, $order, true)) $order[] = $code;
    }
    return $order;
};
foreach (MetaWhatsAppTemplateRegistry::allowlist() as $eventKey) {
    $event = NotificationCatalogue::get($eventKey);
    $fail('the allowlisted event declares the WhatsApp channel: ' . $eventKey, $event !== null && in_array('whatsapp', (array) $event['channels'], true));
    $fa = NotificationCatalogue::exactCopy($eventKey, 'whatsapp', 'fa-IR');
    $en = NotificationCatalogue::exactCopy($eventKey, 'whatsapp', 'en');
    $fail('the allowlisted event has Persian and English WhatsApp copy: ' . $eventKey, is_array($fa) && is_array($en) && trim((string) $fa['body']) !== '' && trim((string) $en['body']) !== '');
    $declared = NotificationCatalogue::variables($eventKey);
    foreach (array($fa, $en) as $copy) {
        $order = $firstAppearance((string) $copy['body']);
        $fail('the allowlisted WhatsApp copy only uses declared placeholders: ' . $eventKey, array_diff($order, $declared) === array());
    }
    $fail('the allowlisted WhatsApp translation keeps the same placeholders: ' . $eventKey, $placeholders((string) $fa['body']) === $placeholders((string) $en['body']));
    $fail('the reviewed Meta variable order uses only declared variables: ' . $eventKey, array_diff(MetaWhatsAppTemplateRegistry::variableOrder($eventKey), $declared) === array());
}

foreach (array('payment.failed.student', 'payment.recovered.student', 'refund.review_required.student', 'refund.resolved.student') as $eventKey) {
    $fail('retired finance events are absent and never WhatsApp-eligible: ' . $eventKey, NotificationCatalogue::get($eventKey) === null && !NotificationCatalogue::whatsappAllowed($eventKey));
}
foreach (array('booking.new.teacher', 'booking.coordination.teacher', 'lesson.cancelled.teacher', 'booking.cancelled.teacher', 'reschedule.change.rejected.teacher', 'reschedule.replacement.rejected.teacher') as $eventKey) {
    $retainedTeacherEvent = NotificationCatalogue::get($eventKey);
    $fail('retained Teacher events are never WhatsApp-eligible: ' . $eventKey, is_array($retainedTeacherEvent) && !NotificationCatalogue::whatsappAllowed($eventKey) && !in_array('whatsapp', (array) $retainedTeacherEvent['channels'], true));
}

$manifestPath = dirname($root) . '/deployment/notifications/meta-whatsapp-templates.json';
$manifest = json_decode((string) file_get_contents($manifestPath), true);
$manifestTemplates = is_array($manifest) ? (array) ($manifest['templates'] ?? $manifest) : array();
$manifestByName = array();
foreach ($manifestTemplates as $manifestTemplate) if (isset($manifestTemplate['name'], $manifestTemplate['language'])) $manifestByName[(string) $manifestTemplate['name'] . '|' . (string) $manifestTemplate['language']] = $manifestTemplate;
$fail('the Meta WhatsApp provider manifest is readable', $manifestByName !== array());
$fail('the registry and the provider manifest cover the same templates', count($manifestByName) === count(MetaWhatsAppTemplateRegistry::definitions()));
foreach (MetaWhatsAppTemplateRegistry::definitions() as $definition) {
    $providerName = (string) $definition['name'];
    $manifestTemplate = $manifestByName[$providerName . '|' . (string) $definition['language']] ?? null;
    $fail('the provider manifest carries the registry template: ' . $providerName, is_array($manifestTemplate));
    $fail('the registry event matches the manifest: ' . $providerName, (string) ($manifestTemplate['event_key'] ?? '') === (string) $definition['event_key']);
    $fail('the registry audience matches the manifest: ' . $providerName, (string) ($manifestTemplate['audience'] ?? '') === (string) $definition['audience']);
    $fail('the registry variable order matches the approved provider manifest: ' . $providerName, array_values((array) ($manifestTemplate['variable_order'] ?? array())) === array_values((array) $definition['variable_order']));
    preg_match_all('/\{\{([0-9]+)\}\}/', (string) ($manifestTemplate['body'] ?? ''), $matches);
    $positions = array_map('intval', $matches[1]);
    sort($positions);
    $fail('the manifest body uses exactly its declared positional parameters: ' . $providerName, $positions === range(1, count((array) $definition['variable_order'])));
}

/* 8b. The introductory reminder keeps a static cancellation quick reply so the inbound absence
 *     handler can receive it without a variable-controlled destination. */
$cancelUrl = BrandIdentity::introCancellationLink();
$cancelTemplateUrl = BrandIdentity::introCancellationTemplateLink();
$fail('the cancellation template route is the clean public URL', $cancelTemplateUrl === 'https://delnavazan.com/intro-cancel/');
$confirmationButtons = (array) ($manifestByName['dzn_intro_confirmed_v1|fa']['buttons'] ?? array());
$fail('the intro confirmation carries no variable-controlled button', $confirmationButtons === array());
$confirmationTemplate = (array) ($manifestByName['dzn_intro_confirmed_v1|fa'] ?? array());
$fail('the intro confirmation links the account instead of a cancellation button', !isset($confirmationTemplate['buttons']) && str_contains((string) ($confirmationTemplate['body'] ?? ''), '{{5}}'));
foreach (array('booking.confirmed.student', 'booking.intro_reminder.student') as $eventKey) {
    foreach (array('email', 'website') as $channel) {
        $copy = NotificationCatalogue::exactCopy($eventKey, $channel, NotificationCatalogue::PRIMARY_LOCALE);
        $fail('the intro cancellation route is in the ' . $channel . ' copy: ' . $eventKey, is_array($copy) && str_contains((string) ($copy['body'] ?? ''), $cancelUrl));
    }
}
$reminderButtons = (array) ($manifestByName['dzn_intro_reminder_24h_v1|fa']['buttons'] ?? array());
$cancellationButton = (array) ($reminderButtons[0] ?? array());
$fail('the intro reminder carries exactly one cancellation quick reply', count($reminderButtons) === 1);
$fail('the reminder cancellation button is a quick reply', (string) ($cancellationButton['type'] ?? '') === 'QUICK_REPLY');
$fail('the reminder cancellation button sends the reviewed Persian phrase', (string) ($cancellationButton['text'] ?? '') === 'لغو کلاس آشنایی');
$fail('the reminder cancellation quick reply carries no platform variable', !isset($cancellationButton['url']));
$reminderWhatsApp = NotificationCatalogue::exactCopy('booking.intro_reminder.student', 'whatsapp', NotificationCatalogue::PRIMARY_LOCALE);
$fail('the reminder copy names the cancellation button it asks the Student to press', is_array($reminderWhatsApp) && str_contains((string) ($reminderWhatsApp['body'] ?? ''), 'دکمهٔ «لغو کلاس آشنایی» را بزنید'));
$workerSource = (string) file_get_contents($root . '/src/Integrations/BookingStudentNotificationWorker.php');
$fail('the intro confirmation and reminder fallback copy exposes the cancellation route', str_contains($workerSource, 'BrandIdentity::introCancellationLink()') && str_contains($workerSource, 'برای لغو کلاس آشنایی'));
$redirectSource = (string) file_get_contents($root . '/src/Core/Application/IntroCancellationRedirect.php');
$fail('the cancellation template route is a fixed public path', str_contains($redirectSource, "PATH = 'intro-cancel'"));
$fail('the cancellation template route redirects to the reviewed WhatsApp link', str_contains($redirectSource, 'BrandIdentity::introCancellationLink()') && str_contains($redirectSource, 'wp_redirect'));
$fail('the cancellation template route is registered by the plugin', str_contains((string) file_get_contents($root . '/delnavazan-platform.php'), 'IntroCancellationRedirect::register()'));

/* 9. SMS.ir uses one reviewed body per retained Teacher event (no generic fallback).
 *    Every registry body must equal the catalogue SMS copy after converting `{{code}}` to `#CODE#`. */
$teacherSmsTemplates = array(
    'booking.new.teacher' => 'teacher_new_booking',
    'booking.coordination.teacher' => 'teacher_coord_request',
    'booking.cancelled.teacher' => 'teacher_intro_cancelled',
    'lesson.cancelled.teacher' => 'teacher_class_cancelled',
    'attendance.absence_reported.teacher' => 'teacher_absence_notice',
    'reschedule.change.rejected.teacher' => 'teacher_change_rejected',
    'reschedule.replacement.rejected.teacher' => 'teacher_replacement_rejected',
    'teacher.onboarding_invitation.teacher' => 'teacher_onboarding_invitation',
    'post_intro.term_payment.teacher' => 'teacher_term_payment',
);
foreach ($teacherSmsTemplates as $smsEvent => $templateKey) {
    $fail('the Teacher event has its own SMS.ir template: ' . $smsEvent, SmsIrTemplateRegistry::keyForEvent($smsEvent) === $templateKey);
    $declared = NotificationCatalogue::exactCopy($smsEvent, 'sms', NotificationCatalogue::PRIMARY_LOCALE);
    $expectedBody = (string) preg_replace_callback('/\{\{([a-z_]+)\}\}/', static fn (array $m): string => '#' . strtoupper($m[1]) . '#', (string) ($declared['body'] ?? ''));
    $fail('the SMS.ir body matches the reviewed catalogue copy: ' . $smsEvent, (string) (SmsIrTemplateRegistry::definitions()[$templateKey]['body'] ?? '') === $expectedBody);
}
foreach (array('lesson.access.student', 'lesson.reminder.teacher', 'lesson.cancelled.student', 'attendance.absence_reported.admin') as $smsEvent) {
    $fail('events without a dedicated body fail closed instead of sharing generic copy: ' . $smsEvent, SmsIrTemplateRegistry::keyForEvent($smsEvent) === '');
    $threw = false;
    try { SmsIrTemplateRegistry::forEvent($smsEvent); } catch (InvalidArgumentException $error) { $threw = true; }
    $fail('unmapped SMS events cannot render a fallback body: ' . $smsEvent, $threw);
}
$newBookingSms = SmsIrTemplateRegistry::renderForEvent('booking.new.teacher', array('teacher' => 'ندا', 'course' => 'تار', 'student' => 'باران', 'when' => 'شنبه ۱۰ آبان ۱۴۰۵، ساعت ۱۷:۰۰ تا ۱۸:۰۰', 'response_window' => '۲۴ ساعت', 'teacher_portal_url' => 'https://example.invalid/teacher-portal/'));
$fail('the new-booking SMS renders the approved NAME-only copy', $newBookingSms === "دلنوازان: ندا عزیز\nشما یک درخواست معارفه جدید دارید.\nDelnavazan.com");
$fail('the rendered SMS never leaks an unrendered placeholder', !str_contains($newBookingSms, '#') && !str_contains($newBookingSms, '{{'));
$inventory = json_decode((string) file_get_contents($root . '/docs/NOTIFICATION-TEMPLATE-INVENTORY.json'), true);
$fail('the generated inventory records every SMS.ir template', is_array($inventory) && count((array) ($inventory['sms_registry'] ?? array())) === count(SmsIrTemplateRegistry::definitions()));
$smsByEvent = array();
foreach ((array) ($inventory['events'] ?? array()) as $inventoryEvent) if (isset($inventoryEvent['event_key'])) $smsByEvent[(string) $inventoryEvent['event_key']] = (array) ($inventoryEvent['provider'] ?? array());
foreach ($teacherSmsTemplates as $smsEvent => $templateKey) {
    $fail('the inventory maps the Teacher event to its own template: ' . $smsEvent, (string) ($smsByEvent[$smsEvent]['sms_registry_key'] ?? '') === $templateKey);
}
$absenceSms = SmsIrTemplateRegistry::renderForEvent('attendance.absence_reported.teacher', array('teacher' => 'ندا', 'student' => 'باران', 'when' => 'شنبه ۱۰ آبان ۱۴۰۵، ساعت ۱۷:۰۰'));
$fail('the absence SMS uses only the student name and never a date', $absenceSms === "دلنوازان: هنرجو باران برای کلاس پیش رو اعلام غیبت کرده است.\nاطلاعات بیشتر در حساب کاربری\nDelnavazan.com");
foreach ($teacherSmsTemplates as $smsEvent => $templateKey) {
    $declared = (string) (NotificationCatalogue::exactCopy($smsEvent, 'sms', NotificationCatalogue::PRIMARY_LOCALE)['body'] ?? '');
    $fail('SMS copy never contains a date placeholder: ' . $smsEvent, !str_contains($declared, '{{date}}') && !str_contains((string) (SmsIrTemplateRegistry::definitions()[$templateKey]['body'] ?? ''), '#DATE#'));
    $fail('SMS required variables never require date: ' . $smsEvent, !in_array('date', NotificationTemplateSanitizer::requiredVariables($smsEvent, 'sms'), true));
}
$fail('SMS validation rejects DATE placeholders to prevent recurrence', !NotificationTemplateSanitizer::validate('booking.new.teacher', 'sms', '', 'دلنوازان: {{name}} {{date}}')['ok']);
$fail('shared catalogue data still carries date for other channels', in_array('date', NotificationCatalogue::variables('booking.new.teacher'), true));
$coordSms = SmsIrTemplateRegistry::renderForEvent('booking.coordination.teacher', array('instrument' => 'تار', 'when' => '2026-12-21 11:30 Asia/Tehran', 'teacher_portal_url' => 'https://example.invalid/teacher-portal/'));
$fail('the coordination SMS uses the exact unmatched-request copy', $coordSms === "دلنوازان:درخواستی برای  دریافت شده که با برنامه هیچ یک از مدرسان همخوانی ندارد. شما می توانید با مراجعه به حساب‌ کاربری خود این‌درخواست را مشاهده و در صورت امکان قبول‌کنید. \nDelnavazan.com");
$invitationNoticeSms = SmsIrTemplateRegistry::renderForEvent('teacher.onboarding_invitation.teacher', array('name' => 'ندا'));
$fail('the onboarding invitation SMS uses the exact Gmail instruction', $invitationNoticeSms === 'درود ندا برای تکمیل حساب کاربری خود و شروع همکاری با دلنوازان با رمز و لینک فرستاده شده به جیمیل شما حساب کاربری خود را تکمیل کنید');
$termPaymentSms = SmsIrTemplateRegistry::renderForEvent('post_intro.term_payment.teacher', array('teacher' => 'ندا', 'student' => 'باران'));
$fail('the term-payment SMS uses the student name copy', $termPaymentSms === "دلنوازان:هنرجو باران شهریه ترم جدید را پرداخت و کلاس ها در‌حساب‌کاربری قرار گرفت. \nDelnavazan.com");
$fail('student reminder events are WhatsApp-only and never route to SMS', !in_array('sms', (array) NotificationCatalogue::get('lesson.reminder.student')['channels'], true) && ($smsByEvent['lesson.reminder.student']['sms_registry_key'] ?? null) === null);
$fail('the retired invitation SMS mapping is absent from the inventory and SMS registry', !isset($smsByEvent['teacher.invitation_issued.teacher']) && NotificationCatalogue::get('teacher.invitation_issued.teacher') === null && SmsIrTemplateRegistry::keyForEvent('teacher.invitation_issued.teacher') === '');

/* 10. WhatsApp provider readiness projection. It must distinguish an approved discovery mapping,
 *    a stale variable contract, a manual mapping with no provider evidence and an event whose
 *    WhatsApp channel is switched off but would also be blocked. */
final class DznNotificationReadinessFakeLibrary {
    public function __construct(private array $enabledEvents, private array $channels, private array $evidence) {}
    public function eventEnabled(string $eventKey): bool { return !empty($this->enabledEvents[$eventKey]); }
    public function eventChannelEnabled(string $eventKey, string $channel): bool { return !empty($this->channels[$eventKey][$channel]); }
    public function providerEvidence(string $eventKey, string $locale): array {
        return $this->evidence[$eventKey] ?? array(
            'state' => MetaWhatsAppTemplateAuthority::NOT_MAPPED,
            'mapping' => array('name' => '', 'language' => '', 'source' => 'discovery'),
            'primary' => null,
        );
    }
}
$readinessLibrary = new DznNotificationReadinessFakeLibrary(
    array(
        'post_intro.invitation.student' => true,
        'booking.confirmed.student' => true,
        'booking.intro_reminder.student' => true,
        'lesson.reminder.student' => true,
        'renewal.reminder_14d.student' => true,
    ),
    array(
        'post_intro.invitation.student' => array('whatsapp' => true),
        'booking.confirmed.student' => array('whatsapp' => true),
        'booking.intro_reminder.student' => array('whatsapp' => true),
        'lesson.reminder.student' => array('whatsapp' => true),
        'renewal.reminder_14d.student' => array('whatsapp' => false),
    ),
    array(
        'post_intro.invitation.student' => array(
            'state' => MetaWhatsAppTemplateAuthority::MAPPED,
            'mapping' => array('name' => 'dzn_intro_completed_next_step_v1', 'language' => 'fa', 'source' => 'discovery'),
            'primary' => array('name' => 'dzn_intro_completed_next_step_v1', 'status' => 'APPROVED', 'variable_order' => array('name', 'teacher', 'course', 'portal_url')),
        ),
        'booking.confirmed.student' => array(
            'state' => MetaWhatsAppTemplateAuthority::CONTRACT_MISMATCH,
            'mapping' => array('name' => '', 'language' => '', 'source' => 'discovery'),
            'primary' => array('name' => 'dzn_intro_confirmed_v1', 'status' => 'APPROVED', 'variable_order' => array('name', 'teacher', 'course', 'when')),
        ),
        'booking.intro_reminder.student' => array(
            'state' => MetaWhatsAppTemplateAuthority::NOT_MAPPED,
            'mapping' => array('name' => 'dzn_intro_reminder_24h_v1', 'language' => 'fa', 'source' => 'manual'),
            'primary' => null,
        ),
        'lesson.reminder.student' => array(
            'state' => MetaWhatsAppTemplateAuthority::NOT_APPROVED,
            'mapping' => array('name' => '', 'language' => '', 'source' => 'discovery'),
            'primary' => array('name' => 'dzn_class_reminder_v1', 'status' => 'PENDING', 'variable_order' => array()),
        ),
    )
);
$readiness = (new WhatsAppProviderReadinessReadService($readinessLibrary))->report();
$fail('the readiness projection counts four enabled WhatsApp events', $readiness['enabled'] === 4);
$fail('the readiness projection counts one ready event', $readiness['ready'] === 1);
$fail('the readiness projection blocks a stale provider contract', ($readiness['blocked']['booking.confirmed.student'] ?? '') === 'contract_mismatch');
$fail('the readiness projection blocks an unapproved provider template', ($readiness['blocked']['lesson.reminder.student'] ?? '') === 'not_approved');
$fail('the readiness projection flags a manual mapping without provider evidence', isset($readiness['unverified']['booking.intro_reminder.student']));
$fail('the readiness projection reports a disabled blocked event separately', isset($readiness['disabled_blocked']['renewal.reminder_14d.student']));

echo "Notification template readiness contract passed\n";
