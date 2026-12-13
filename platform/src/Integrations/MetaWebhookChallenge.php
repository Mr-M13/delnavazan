<?php
declare(strict_types=1);

namespace Delnavazan\Platform\Integrations;

/**
 * Bound the opaque value Meta echoes back during webhook subscription verification.
 * The challenge is provider-supplied text; it is never HTML, a header or a URL.
 */
final class MetaWebhookChallenge {
    public const MAX_BYTES = 256;

    public static function valid(mixed $value): bool {
        if (!is_string($value) || $value === '' || strlen($value) > self::MAX_BYTES) return false;
        if (preg_match('//u', $value) !== 1) return false; // reject invalid UTF-8
        return preg_match('/[\x00-\x1F\x7F]/', $value) !== 1; // no control characters
    }
}
