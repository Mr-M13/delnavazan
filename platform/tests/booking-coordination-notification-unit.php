<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/src/Core/Support/BrandIdentity.php';
require_once $root . '/src/Integrations/Notifications/NotificationTemplateValidationException.php';
require_once $root . '/src/Integrations/Notifications/NotificationButtons.php';
require_once $root . '/src/Integrations/Notifications/NotificationTemplateSanitizer.php';
require_once $root . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $root . '/src/Integrations/Notifications/NotificationCatalogue.php';
require_once $root . '/src/Integrations/Notifications/PhoneNumberNormalizer.php';
require_once $root . '/src/Integrations/Notifications/SmsIrTemplateRegistry.php';
require_once $root . '/src/Core/Application/SmsProviderRoutingPolicy.php';
require_once $root . '/src/Core/Application/BookingCoordinationNotificationService.php';

use Delnavazan\Platform\Core\Application\BookingCoordinationNotificationService;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationTemplateSanitizer;
use Delnavazan\Platform\Integrations\Notifications\SmsIrTemplateRegistry;

$fail = static function (string $message, bool $ok): void {
    if (!$ok) throw new RuntimeException('Booking coordination notification unit failed: ' . $message);
};

// Catalogue and SMS provider mapping are wired for the new Teacher event.
$eventKey = BookingCoordinationNotificationService::EVENT_KEY;
$event = NotificationCatalogue::get($eventKey);
$fail('event is declared', is_array($event));
$fail('event is a Teacher booking notice', ($event['audience'] ?? '') === 'teacher' && ($event['category'] ?? '') === 'booking');
$fail('event offers website, email and SMS exactly', ($event['channels'] ?? array()) === array('website', 'email', 'sms'));
$fail('event has a registered producer class', (string) ($event['producer'] ?? '') === 'BookingCoordinationNotificationService' && !empty($event['producer_registered']));
$fail('SMS is a real mobile producer channel', NotificationCatalogue::producesMobileChannel($eventKey, 'sms') && !NotificationCatalogue::producesMobileChannel($eventKey, 'whatsapp'));
$fail('event copy is valid in both languages', is_array(NotificationCatalogue::exactCopy($eventKey, 'email', 'fa-IR')) && is_array(NotificationCatalogue::exactCopy($eventKey, 'email', 'en')) && is_array(NotificationCatalogue::exactCopy($eventKey, 'sms', 'fa-IR')) && is_array(NotificationCatalogue::exactCopy($eventKey, 'sms', 'en')) && is_array(NotificationCatalogue::exactCopy($eventKey, 'website', 'fa-IR')) && is_array(NotificationCatalogue::exactCopy($eventKey, 'website', 'en')));
foreach (array('email', 'website', 'sms') as $channel) {
    foreach (array('fa-IR', 'en') as $locale) {
        $copy = NotificationCatalogue::exactCopy($eventKey, $channel, $locale);
        $validated = NotificationTemplateSanitizer::validate($eventKey, $channel, (string) ($copy['subject'] ?? ''), (string) ($copy['body'] ?? ''));
        $fail($channel . '/' . $locale . ' copy validates: ' . implode(' ', $validated['errors']), $validated['ok']);
    }
}
$faSms = (string) NotificationCatalogue::exactCopy($eventKey, 'sms', 'fa-IR')['body'];
$enSms = (string) NotificationCatalogue::exactCopy($eventKey, 'sms', 'en')['body'];
$fail('SMS fits two Persian segments', NotificationTemplateSanitizer::smsSegmentation($faSms)['segments'] <= 2);
$fail('English SMS fits two segments', NotificationTemplateSanitizer::smsSegmentation($enSms)['segments'] <= 2);
$fail('Persian and English SMS keep the same placeholders', preg_match_all('/\{\{([a-z0-9_]+)\}\}/', $faSms, $faVars) === preg_match_all('/\{\{([a-z0-9_]+)\}\}/', $enSms, $enVars) && array_values(array_unique($faVars[1])) === array_values(array_unique($enVars[1])));
$expectedBody = strtr($faSms, array('{{instrument}}' => '#INSTRUMENT#', '{{when}}' => '#WHEN#', '{{teacher_portal_url}}' => '#TEACHER_PORTAL_URL#'));
$fail('SMS.ir registry owns the reviewed body', SmsIrTemplateRegistry::keyForEvent($eventKey) === 'teacher_coord_request' && (string) (SmsIrTemplateRegistry::definitions()['teacher_coord_request']['body'] ?? '') === $expectedBody);
$fail('Persian email and portal copy encourage checking the account and first come first served', str_contains((string) NotificationCatalogue::exactCopy($eventKey, 'email', 'fa-IR')['body'], 'حساب کاربری خود را بررسی کنید') && str_contains((string) NotificationCatalogue::exactCopy($eventKey, 'email', 'fa-IR')['body'], 'اولین پاسخ، اولین پذیرش') && str_contains((string) NotificationCatalogue::exactCopy($eventKey, 'website', 'fa-IR')['body'], 'اولین پاسخ، اولین پذیرش'));
$fail('English copy encourages checking the account and first come first served', str_contains((string) NotificationCatalogue::exactCopy($eventKey, 'email', 'en')['body'], 'check your account') && str_contains((string) NotificationCatalogue::exactCopy($eventKey, 'email', 'en')['body'], 'first come, first served'));

$request = array(
    'id' => 9, 'lifecycle_status' => 'submitted', 'resolution_state' => 'unresolved', 'privacy_erased_at' => null,
    'student_id' => 5, 'selected_intro_course_id' => 4, 'requested_instrument_id' => 2,
    'instrument_name' => 'تار', 'course_name' => 'کلاس آشنایی تار',
    'has_open_case' => true, 'has_claimable_time' => true, 'no_active_offer' => true, 'no_confirmation' => true, 'no_active_delivery' => true,
);
$teachers = array(
    array('teacher_id' => 11, 'teacher_name' => 'استاد ندا', 'teacher_email' => 't11@example.invalid', 'teacher_phone' => '09121112233', 'teacher_country_code' => 'IR', 'teacher_timezone' => 'Asia/Tehran'),
    array('teacher_id' => 22, 'teacher_name' => 'Teacher Two', 'teacher_email' => 't22@example.invalid', 'teacher_phone' => '+61411122233', 'teacher_country_code' => 'AU', 'teacher_timezone' => 'Australia/Brisbane'),
);
$time = array('id' => 31, 'starts_at_utc' => '2026-12-21 08:00:00', 'timezone' => 'UTC');
$make = static function (array $req, array $ts, ?array $tm) {
    $state = new stdClass();
    $state->portal = array(); $state->portalRecords = array(); $state->email = array(); $state->sms = array(); $state->claimed = array();
    $service = new BookingCoordinationNotificationService(
        static fn(int $id, string $now): ?array => $id === 9 ? $req : null,
        static fn(int $id, string $now): array => $id === 9 ? $ts : array(),
        static fn(int $id, string $now): ?array => $id === 9 ? $tm : null,
        static function (int $teacherId, string $eventKey, string $kind, int $source, array $vars, ?string $link) use ($state): ?int {
            if (isset($state->portal[$teacherId])) return $state->portal[$teacherId];
            $state->portal[$teacherId] = count($state->portal) + 1;
            $state->portalRecords[] = compact('teacherId', 'eventKey', 'kind', 'source', 'vars', 'link');
            return $state->portal[$teacherId];
        },
        static fn(string $eventKey, int $requestId, string $audience, int $teacherId): bool => isset($state->portal[$teacherId]),
        static function (string $eventKey, int $requestId, string $audience, int $teacherId, string $channel) use ($state): bool {
            if (isset($state->claimed[$teacherId])) return false;
            $state->claimed[$teacherId] = true;
            return true;
        },
        static function (string $email, string $subject, string $body, string $audience, ?array $buttons) use ($state): bool {
            $state->email[] = compact('email', 'subject', 'body', 'audience', 'buttons');
            return true;
        },
        static function (string $provider, string $to, int $id, string $body, string $eventKey, array $vars) use ($state): array {
            $state->sms[] = compact('provider', 'to', 'id', 'body', 'eventKey', 'vars');
            return array('acknowledged' => true, 'permanent_failure' => null);
        },
        static fn(string $eventKey, string $channel): bool => true,
        static fn(string $eventKey, string $channel): bool => true,
        static fn(string $provider): bool => true,
        static fn(string $audience, int $recipientId, string $eventKey): bool => false,
        static fn(): string => 'https://example.invalid/teacher-portal/?teacher-view=classes'
    );
    return array($service, $state);
};

[$service, $state] = $make($request, $teachers, $time);
$result = $service->dispatch(9);
$fail('broadcast notifies every eligible Teacher', $result['produced'] === true && $result['recipients'] === 2 && $result['notified'] === 2);
$fail('portal, email and SMS are produced for both Teachers', count($state->portalRecords) === 2 && count($state->email) === 2 && count($state->sms) === 2);
$fail('variables include Teacher, instrument, course, localized time and portal', ($state->portalRecords[0]['vars']['teacher'] ?? '') === 'استاد ندا' && ($state->portalRecords[0]['vars']['instrument'] ?? '') === 'تار' && ($state->portalRecords[0]['vars']['course'] ?? '') === 'کلاس آشنایی تار' && ($state->portalRecords[0]['vars']['when'] ?? '') === '2026-12-21 11:30 Asia/Tehran' && ($state->portalRecords[0]['vars']['teacher_portal_url'] ?? '') === 'https://example.invalid/teacher-portal/?teacher-view=classes');
$fail('each Teacher gets their own timezone', ($state->portalRecords[1]['vars']['when'] ?? '') === '2026-12-21 18:00 Australia/Brisbane');
$fail('email subject and body carry the event context', str_contains($state->email[0]['body'], 'کلاس آشنایی تار') && str_contains($state->email[0]['body'], 'استاد ندا') && str_contains($state->email[1]['body'], 'Teacher Two'));
$fail('SMS uses the mapped event and variables', ($state->sms[0]['eventKey'] ?? '') === $eventKey && ($state->sms[0]['provider'] ?? '') === 'sms_ir' && str_contains($state->sms[0]['body'], 'تار'));

$second = $service->dispatch(9);
$fail('a repeated dispatch is idempotent per Teacher', $second['produced'] === false && $second['notified'] === 0 && count($state->email) === 2 && count($state->sms) === 2);

// Simulate a missing portal row while the durable receipt already exists: a manual claim collision must skip.
[$collisionService, $collisionState] = (static function () use ($request, $teachers, $time): array {
    $state = new stdClass(); $state->email = array(); $state->sms = array();
    $service = new BookingCoordinationNotificationService(
        static fn(int $id, string $now): ?array => $request,
        static fn(int $id, string $now): array => $teachers,
        static fn(int $id, string $now): ?array => $time,
        static fn(int $teacherId, string $eventKey, string $kind, int $source, array $vars, ?string $link): ?int => null,
        static fn(string $eventKey, int $requestId, string $audience, int $teacherId): bool => false,
        static fn(string $eventKey, int $requestId, string $audience, int $teacherId, string $channel): bool => false,
        static function (string $email, string $subject, string $body, string $audience, ?array $buttons) use ($state): bool { $state->email[] = $email; return true; },
        static function (string $provider, string $to, int $id, string $body, string $eventKey, array $vars) use ($state): array { $state->sms[] = $to; return array('acknowledged' => true); },
        static fn(string $eventKey, string $channel): bool => true,
        static fn(string $eventKey, string $channel): bool => true,
        static fn(string $provider): bool => true,
        static fn(string $audience, int $recipientId, string $eventKey): bool => false,
        static fn(): string => 'https://example.invalid/teacher-portal/?teacher-view=classes'
    );
    return array($service, $state);
})();
$collision = $collisionService->dispatch(9);
$fail('a durable receipt prevents duplicate sends without a portal row', $collision['produced'] === false && $collisionState->email === array() && $collisionState->sms === array() && ($collision['teachers'][11]['reason'] ?? '') === 'already_claimed');

$closed = $request;
$closed['has_open_case'] = false;
[$closedService, $closedState] = $make($closed, $teachers, $time);
$closedResult = $closedService->dispatch(9);
$fail('a request without an open coordination case is skipped', $closedResult['produced'] === false && ($closedResult['reason'] ?? '') === 'not_awaiting_coordination' && $closedState->email === array() && $closedState->sms === array());
$waiting = $request;
$waiting['resolution_state'] = 'waiting_list';
[$waitingService, $waitingState] = $make($waiting, $teachers, $time);
$waitingResult = $waitingService->dispatch(9);
$fail('a waiting-list request is skipped', $waitingResult['produced'] === false && $waitingState->email === array());
$none = $make($request, array(), $time);
$noneResult = $none[0]->dispatch(9);
$fail('no eligible Teacher produces no send', $noneResult['produced'] === false && ($noneResult['reason'] ?? '') === 'no_eligible_teachers');

echo "Booking coordination notification unit passed\n";
