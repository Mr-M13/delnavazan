<?php
namespace Delnavazan\Platform\Core\Application\Diagnostics;

/**
 * Record-appropriate redaction for diagnostic evidence.
 *
 * The system support bundle deliberately erases identifiers, amounts and payloads, which makes it
 * unsuitable for investigating one record. This policy keeps record references, states, times,
 * counts and reason codes — the facts an investigation needs — and removes credentials, contact
 * values, message bodies and raw provider payloads. Audit `safe_detail` is already expected to be
 * safe, but it is still filtered here so a future producer cannot leak through the diagnostics
 * surface.
 */
final class RecordDiagnosticsRedaction {
    private const SENSITIVE_KEY = '/token|secret|password|credential|authorization|payload|message|body|phone|email|whatsapp|contact|address/i';
    private const MAX_STRING = 300;
    private const MAX_ITEMS = 20;
    private const MAX_DEPTH = 3;
    public const MAX_ISSUE_DESCRIPTION = 2000;

    public static function keyIsSensitive(string $key): bool {
        return preg_match(self::SENSITIVE_KEY, $key) === 1;
    }

    /**
     * Bounded, redacted operator-authored issue description for the Markdown report.
     *
     * This text is free-form, so key-based redaction cannot see it. It is therefore bounded and
     * scrubbed for the same categories the record policy already excludes: contact values,
     * bearer/credential assignments and links carrying credentials or tokens. Record references,
     * dates, times, states and reason codes remain useful investigation context.
     */
    public static function issueDescription(mixed $value): string {
        if (!is_string($value) && !is_int($value) && !is_float($value)) return '';
        $text = (string) $value;
        $text = strip_tags($text);
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        $text = str_replace(array("\r\n", "\r"), "\n", $text);
        $text = (string) preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer [redacted]', $text);
        $text = (string) preg_replace('/\b(token|secret|password|passcode|api[_-]?key|authorization|credential)\b\s*[:=]\s*[^\s,;]+/i', '$1=[redacted]', $text);
        $text = (string) preg_replace_callback('/https?:\/\/[^\s]+/i', static function (array $match): string {
            $url = (string) $match[0];
            if (preg_match('/[?&](token|key|secret|sig|signature|code|password|auth)=/i', $url) || preg_match('/:\/\/[^\/\s@]+:[^\/\s@]+@/', $url)) return '[redacted link]';
            return $url;
        }, $text);
        $text = (string) preg_replace_callback('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', static fn(): string => '[redacted email]', $text);
        $text = (string) preg_replace_callback('/(?<!\d)(?!\d{4}-\d{2}-\d{2})(?:\+?\d[\d().\-\s]{6,}\d)(?!\d)/', static function (array $match): string {
            $digits = preg_replace('/\D+/', '', (string) $match[0]) ?? '';
            if (strlen($digits) < 9 || strlen($digits) > 15) return (string) $match[0];
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $match[0])) return (string) $match[0];
            return '[redacted number]';
        }, $text);
        $text = (string) preg_replace("/[ \t]+/", ' ', $text);
        $text = trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
        if (function_exists('mb_substr')) {
            if (mb_strlen($text, 'UTF-8') > self::MAX_ISSUE_DESCRIPTION) $text = mb_substr($text, 0, self::MAX_ISSUE_DESCRIPTION, 'UTF-8');
        } elseif (strlen($text) > self::MAX_ISSUE_DESCRIPTION) {
            $text = substr($text, 0, self::MAX_ISSUE_DESCRIPTION);
        }
        return trim($text);
    }

    /**
     * Normalise an audit safe_detail JSON value to a small, printable map.
     *
     * @return array<string,scalar>
     */
    public static function auditDetail(mixed $detail): array {
        if (is_string($detail)) {
            if (trim($detail) === '') return array();
            $decoded = json_decode($detail, true);
            if (!is_array($decoded)) return array('detail' => self::string($detail));
            $detail = $decoded;
        }
        if (!is_array($detail)) return array();
        $clean = array();
        self::walk($detail, $clean, 0);
        return $clean;
    }

    /** A compact, printable representation of a scalar or bounded structure. */
    public static function printable(mixed $value): string {
        if (is_bool($value)) return $value ? 'true' : 'false';
        if (is_int($value) || is_float($value)) return (string) $value;
        if (is_string($value)) return self::string($value);
        if (is_array($value)) {
            $parts = array();
            $count = 0;
            foreach ($value as $key => $item) {
                if (++$count > self::MAX_ITEMS) { $parts[] = '…'; break; }
                if (is_string($key) && self::keyIsSensitive($key)) continue;
                $parts[] = (is_string($key) ? $key . '=' : '') . self::printable($item);
            }
            return implode(', ', $parts);
        }
        return '';
    }

    private static function walk(array $source, array &$target, int $depth): void {
        $count = 0;
        foreach ($source as $key => $value) {
            if (++$count > self::MAX_ITEMS) break;
            if (is_string($key) && self::keyIsSensitive($key)) continue;
            $label = is_string($key) ? $key : (string) $key;
            if (is_array($value)) {
                if ($depth >= self::MAX_DEPTH) { $target[$label] = self::printable($value); continue; }
                $nested = array();
                self::walk($value, $nested, $depth + 1);
                $target[$label] = self::printable($nested);
                continue;
            }
            $target[$label] = is_bool($value) ? ($value ? 1 : 0) : (is_scalar($value) ? self::string((string) $value) : '');
        }
    }

    private static function string(string $value): string {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');
        if (strlen($value) <= self::MAX_STRING) return $value;
        return substr($value, 0, self::MAX_STRING - 1) . '…';
    }
}
