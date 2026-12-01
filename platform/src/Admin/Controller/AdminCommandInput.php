<?php
namespace Delnavazan\Platform\Admin\Controller;

/**
 * The posted input of one rendered administration command form.
 *
 * A form that renders `command_key` posts the same key on every retry of that rendered form, so a
 * double-click or a browser retry replays the command the operator submitted instead of starting a
 * second one. A legacy form that never rendered the field still works: it gets one fresh key for that
 * request only. A posted key that is present but malformed is refused, never silently replaced.
 */
final class AdminCommandInput {
    public const KEY_FIELD = 'command_key';
    private const KEY_MIN_LENGTH = 8;
    private const KEY_MAX_LENGTH = 191;
    private const KEY_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D';

    /** Resolve the idempotency key this submission carries, or mint the legacy fallback. */
    public static function key(array $post, string $fallbackPrefix): string {
        if (!array_key_exists(self::KEY_FIELD, $post)) return $fallbackPrefix . wp_generate_uuid4();
        $raw = $post[self::KEY_FIELD];
        if (!is_scalar($raw)) throw new \InvalidArgumentException('command_key_invalid');
        $key = trim((string) $raw);
        if (strlen($key) < self::KEY_MIN_LENGTH || strlen($key) > self::KEY_MAX_LENGTH || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException('command_key_invalid');
        }
        return $key;
    }

    /**
     * Resolve the instant a command form captured when it was rendered.
     *
     * A command whose payload names "now" would otherwise differ between two submissions of the same
     * rendered form, so a replay with the same key could only conflict. The form posts the captured
     * instant beside the command key, and this validates it as a real past-or-present UTC instant. A
     * legacy form without the field, or a malformed/future value, falls back to the caller's instant.
     */
    public static function instant(array $post, string $field, string $fallback): string {
        $raw = $post[$field] ?? null;
        if (!is_scalar($raw)) return $fallback;
        $value = trim((string) $raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) !== 1) return $fallback;
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        if (!$parsed || $parsed->format('Y-m-d H:i:s') !== $value) return $fallback;
        return $value <= gmdate('Y-m-d H:i:s') ? $value : $fallback;
    }
}
