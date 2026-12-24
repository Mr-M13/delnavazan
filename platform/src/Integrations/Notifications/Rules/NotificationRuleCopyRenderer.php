<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

use Delnavazan\Platform\Integrations\Notifications\NotificationButtons;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationTemplateSanitizer;

require_once __DIR__ . '/../NotificationButtons.php';
require_once __DIR__ . '/../NotificationCatalogue.php';
require_once __DIR__ . '/../NotificationTemplateSanitizer.php';

/**
 * Renders rule-owned copy for one channel and locale.
 *
 * The rule version stores its copy overrides (per channel, per locale). A missing override falls back
 * to the catalogue's reviewed default copy, so a seeded parity rule renders exactly the reviewed
 * wording and an edited rule renders the administrator's approved wording. Rendering reuses the
 * canonical machinery — NotificationButtons for CTAs, the sanitizer's placeholder contract for
 * variable validation — so an edited body can never smuggle a variable the event does not declare or
 * markup the renderer does not allow.
 */
final class NotificationRuleCopyRenderer {
    /**
     * @param array $copyOverrides {channel: {locale: {subject,body}}} from the rule version
     * @param array $variables     rendered parameter values keyed by variable code
     * @return array{ok:bool,subject?:string,body?:string,button_parts?:?array,source?:string,error?:string}
     */
    public static function render(string $eventKey, string $channel, string $locale, array $copyOverrides, array $variables): array {
        $isCatalogue = NotificationCatalogue::get($eventKey) !== null;
        $allowed = $isCatalogue
            ? NotificationCatalogue::variables($eventKey)
            : NotificationEventRegistry::contract($eventKey)['variables'] ?? array();

        $copy = $copyOverrides[$channel][$locale] ?? null;
        $source = 'rule';
        if (!is_array($copy) || trim((string) ($copy['body'] ?? '')) === '') {
            if (!$isCatalogue) return array('ok' => false, 'error' => 'copy_missing_for_lifecycle_event');
            $copy = NotificationCatalogue::defaultCopy($eventKey, $channel, $locale);
            $source = 'default';
        }
        if (!is_array($copy)) return array('ok' => false, 'error' => 'copy_unavailable');

        $subject = (string) ($copy['subject'] ?? '');
        $body = (string) ($copy['body'] ?? '');

        // Placeholder contract: only event-declared variables, and every used one must be supplied
        // with a nonempty value before any channel may hand the copy to a provider.
        if (preg_match_all('/\{\{([a-z][a-z0-9_]{0,63})\}\}/', $subject . "\n" . $body, $matches)) {
            foreach (array_unique($matches[1]) as $code) {
                if (!in_array($code, $allowed, true)) return array('ok' => false, 'error' => 'unknown_variable:' . $code);
                if (!array_key_exists($code, $variables)) return array('ok' => false, 'error' => 'template_variable_missing:' . $code);
                if (trim((string) $variables[$code]) === '') return array('ok' => false, 'error' => 'required_variable_empty:' . $code);
            }
        }
        $replace = static function (string $text) use ($variables, $allowed): string {
            return (string) preg_replace_callback('/\{\{([a-z][a-z0-9_]{0,63})\}\}/', static function (array $m) use ($variables, $allowed): string {
                if (!in_array($m[1], $allowed, true) || !array_key_exists($m[1], $variables)) {
                    throw new \RuntimeException('template_variable_mismatch');
                }
                return (string) $variables[$m[1]];
            }, $text);
        };
        try {
            $renderedSubject = $replace($subject);
            $buttonResult = NotificationButtons::render($isCatalogue ? $eventKey : '', $channel, $body, $replace);
            $renderedBody = (string) $buttonResult['body'];
        } catch (\Throwable $e) {
            return array('ok' => false, 'error' => 'render_failed (' . $e->getMessage() . ')');
        }
        if ($channel === 'sms') $renderedSubject = '';
        if (trim($renderedBody) === '' && $channel !== 'sms') return array('ok' => false, 'error' => 'empty_body');

        // Channel limits: refuse to hand over a body the provider could not carry.
        if ($channel === 'whatsapp' && mb_strlen($renderedBody) > NotificationTemplateSanitizer::MAX_WHATSAPP) {
            return array('ok' => false, 'error' => 'whatsapp_body_too_long');
        }
        if ($channel === 'sms') {
            $plain = NotificationTemplateSanitizer::plain($renderedBody);
            $segmentation = NotificationTemplateSanitizer::smsSegmentation($plain);
            if ($segmentation['segments'] > 2) return array('ok' => false, 'error' => 'sms_exceeds_two_segments');
            $renderedBody = $plain;
        }
        if ($channel === 'website' && mb_strlen($renderedBody) > 300) return array('ok' => false, 'error' => 'website_body_too_long');

        return array(
            'ok' => true,
            'subject' => $renderedSubject,
            'body' => $renderedBody,
            'button_parts' => $buttonResult['button_parts'] ?? null,
            'source' => $source,
        );
    }

    /** Authoring-time validation of one copy override against the event contract. */
    public static function validate(string $eventKey, string $channel, string $locale, string $subject, string $body): array {
        if (!NotificationEventRegistry::has($eventKey)) {
            return array('ok' => false, 'errors' => array('unknown event ' . $eventKey), 'subject' => $subject, 'body' => $body);
        }
        if (NotificationCatalogue::get($eventKey) !== null) {
            return NotificationTemplateSanitizer::validate($eventKey, $channel, $subject, $body);
        }
        // Registry-only events: the sanitizer's catalogue-coupled rules are applied in reduced form.
        $errors = array();
        $allowed = NotificationEventRegistry::contract($eventKey)['variables'] ?? array();
        if (mb_strlen($subject) > NotificationTemplateSanitizer::MAX_SUBJECT) $errors[] = 'subject exceeds ' . NotificationTemplateSanitizer::MAX_SUBJECT . ' characters';
        $limit = $channel === 'sms' ? NotificationTemplateSanitizer::MAX_SMS : ($channel === 'whatsapp' ? NotificationTemplateSanitizer::MAX_WHATSAPP : NotificationTemplateSanitizer::MAX_BODY);
        if (mb_strlen($body) > $limit) $errors[] = 'body exceeds ' . $limit . ' characters for ' . $channel;
        if (NotificationTemplateSanitizer::containsExecutableContent($subject) || NotificationTemplateSanitizer::containsExecutableContent($body)) {
            $errors[] = 'executable content is not allowed';
        }
        if (preg_match_all('/\{\{([a-z][a-z0-9_]{0,63})\}\}/', $subject . "\n" . $body, $matches)) {
            foreach ($matches[1] as $code) {
                if (!in_array($code, $allowed, true)) $errors[] = 'unknown variable {{' . $code . '}} for event ' . $eventKey;
            }
        }
        if (NotificationButtons::hasButtons($body)) $errors[] = 'buttons are only available for catalogue events';
        if ($channel !== 'website' && $channel !== 'sms' && $channel !== 'whatsapp' && $channel !== 'email') $errors[] = 'unknown channel ' . $channel;
        return array('ok' => $errors === array(), 'errors' => $errors, 'subject' => $subject, 'body' => $body);
    }
}
