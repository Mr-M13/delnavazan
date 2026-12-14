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

    public static function keyIsSensitive(string $key): bool {
        return preg_match(self::SENSITIVE_KEY, $key) === 1;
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
