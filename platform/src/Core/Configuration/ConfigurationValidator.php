<?php
namespace Delnavazan\Platform\Core\Configuration;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure validation and normalisation for configuration values.
 *
 * It runs identically in WordPress, REST, WP-CLI and the contract tests. No request superglobal is
 * read here and no database is touched, so a value can be validated, previewed and dry-run before
 * an administrator or authorised automation publishes it.
 */
final class ConfigurationValidator {
    public const ALLOWED_ANNOUNCEMENT_AUDIENCES = array('public', 'student', 'teacher', 'all');
    public const ALLOWED_ANNOUNCEMENT_STYLES = array('notice', 'info', 'warning', 'maintenance');
    public const ALLOWED_HTML_TAGS = array('p', 'br', 'strong', 'b', 'em', 'i', 'u', 'a', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'blockquote', 'span');

    /** @return array{ok:bool,value?:mixed,errors:string[]} */
    public static function validate(string $key, $value): array {
        $def = ConfigurationCatalogue::get($key);
        if ($def === null) return self::fail(array('unknown_configuration_key'));
        if (($def['editable'] ?? true) !== true) return self::fail(array('configuration_key_not_editable'));
        if (self::looksLikeSecretKey($key)) return self::fail(array('secrets_are_not_configurable'));
        $type = (string)($def['type'] ?? 'text');
        switch ($type) {
            case 'text':
                return self::validateText($def, $value, false);
            case 'textarea':
                return self::validateText($def, $value, true);
            case 'html':
                return self::validateHtml($def, $value);
            case 'url':
                return self::validateUrl($def, $value);
            case 'email':
                return self::validateEmail($def, $value);
            case 'tel':
                return self::validateTel($def, $value);
            case 'color':
                return self::validateColor($def, $value);
            case 'select':
                return self::validateSelect($def, $value);
            case 'boolean':
                return self::validateBoolean($def, $value);
            case 'integer':
                return self::validateInteger($def, $value);
            case 'decimal':
                return self::validateDecimal($def, $value);
            case 'announcements':
                return self::validateAnnouncements($value);
            default:
                return self::fail(array('unsupported_configuration_type'));
        }
    }

    /** @return array<string,mixed> */
    public static function normaliseForDisplay(string $key, $value) {
        $def = ConfigurationCatalogue::get($key);
        if ($def === null) return $value;
        $checked = self::validate($key, $value);
        if (!empty($checked['ok'])) return $checked['value'];
        $type = (string)($def['type'] ?? 'text');
        if ($type === 'boolean') return (bool)($def['default'] ?? false);
        if ($type === 'integer') return (int)($def['default'] ?? 0);
        if ($type === 'announcements') return array();
        return $def['default'] ?? '';
    }

    /** @return string[] */
    public static function placeholders(string $text): array {
        preg_match_all('/\{([a-z][a-z0-9_]{0,31})\}/', $text, $matches);
        $names = array_values(array_unique($matches[1] ?? array()));
        sort($names, SORT_STRING);
        return $names;
    }

    private static function validateText(array $def, $value, bool $multiline): array {
        if (is_array($value) || is_object($value)) return self::fail(array('text_expected'));
        $text = (string)$value;
        if (!mb_check_encoding($text, 'UTF-8')) return self::fail(array('invalid_encoding'));
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text)) return self::fail(array('control_characters_not_allowed'));
        if (preg_match('/<\?|<%|<script\b|<\/script\s*>|javascript\s*:|vbscript\s*:|data\s*:\s*text\/html/i', $text)) return self::fail(array('executable_content_not_allowed'));
        if (strip_tags($text) !== $text) return self::fail(array('html_tags_not_allowed_in_text_field'));
        $text = str_replace(array("\r\n", "\r"), "\n", $text);
        if (!$multiline) $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        else $text = trim($text);
        $max = (int)($def['max_length'] ?? 500);
        if (mb_strlen($text) > $max) return self::fail(array('text_too_long'));
        if (($def['section'] ?? '') === 'translations' || !empty($def['placeholders'])) {
            if (str_contains($text, '{{') || str_contains($text, '}}')) return self::fail(array('malformed_placeholder'));
            if (preg_match('/\{[^}]*$/', $text)) return self::fail(array('malformed_placeholder'));
            $expected = array_values((array)($def['placeholders'] ?? array()));
            if ($expected === array() && !empty($def['default']) && is_string($def['default'])) $expected = self::placeholders($def['default']);
            sort($expected, SORT_STRING);
            $actual = self::placeholders($text);
            if ($expected !== $actual) return self::fail(array('placeholder_mismatch'));
        }
        return self::ok($text);
    }

    private static function validateHtml(array $def, $value): array {
        if (is_array($value) || is_object($value)) return self::fail(array('html_expected'));
        $html = trim((string)$value);
        $max = (int)($def['max_length'] ?? 2000);
        if (strlen($html) > $max) return self::fail(array('html_too_long'));
        $checked = self::sanitizeHtml($html);
        if (empty($checked['ok'])) return $checked;
        return self::ok($checked['value']);
    }

    /** Strict allowlist sanitisation; dangerous markup is rejected, not silently trusted. */
    public static function sanitizeHtml(string $html): array {
        $html = trim($html);
        if ($html === '') return self::ok('');
        $dangerous = array(
            '/<\s*\/?\s*(script|style|iframe|object|embed|form|input|button|select|textarea|meta|link|base|svg|math)\b/i',
            '/<\?(php|=)?|<%|%>/i',
            '/\bon[a-z]{2,}\s*=/i',
            '/javascript\s*:|vbscript\s*:|data\s*:\s*text\/html/i',
            '/expression\s*\(|-moz-binding\s*:|behavior\s*:/i',
        );
        foreach ($dangerous as $pattern) {
            if (preg_match($pattern, $html)) return self::fail(array('unsafe_html_rejected'));
        }
        // Validate every anchor href before stripping attributes so a javascript: link is rejected.
        if (preg_match_all('/<a\b([^>]*)>/i', $html, $anchors)) {
            foreach ($anchors[1] as $attrs) {
                if (!preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attrs, $hrefMatch)) {
                    return self::fail(array('html_link_missing_safe_href'));
                }
                $href = trim(html_entity_decode((string)($hrefMatch[1] !== '' ? $hrefMatch[1] : ($hrefMatch[2] !== '' ? $hrefMatch[2] : ($hrefMatch[3] ?? ''))), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $url = self::validateSafeUrl($href, array('http', 'https', 'mailto', 'tel'));
                if (empty($url['ok'])) return self::fail(array('unsafe_html_link'));
            }
        }
        $allowed = '<' . implode('><', self::ALLOWED_HTML_TAGS) . '>';
        $clean = strip_tags($html, $allowed);
        // Strip every attribute from non-anchor tags.
        $clean = preg_replace_callback('/<(\/?)([a-z0-9]+)\b[^>]*>/i', static function(array $m): string {
            $tag = strtolower($m[2]);
            if (!in_array($tag, ConfigurationValidator::ALLOWED_HTML_TAGS, true)) return '';
            if ($m[1] === '/') return '</' . $tag . '>';
            if ($tag !== 'a') return '<' . $tag . '>';
            return '<a>';
        }, $clean) ?? '';
        // Rewrite anchors with only a validated href and safe rel.
        $clean = preg_replace_callback('/<a>([\s\S]*?)<\/a>/i', static function(array $m): string {
            return '<a>' . $m[1] . '</a>';
        }, $clean) ?? $clean;
        // Re-insert safe href values by matching anchors in order against original href list.
        $safeHrefs = array();
        if (preg_match_all('/<a\b([^>]*)>/i', $html, $anchorAttrs)) {
            foreach ($anchorAttrs[1] as $attrs) {
                if (preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attrs, $hm)) {
                    $raw = (string)($hm[1] !== '' ? $hm[1] : ($hm[2] !== '' ? $hm[2] : ($hm[3] ?? '')));
                    $checked = self::validateSafeUrl(html_entity_decode(trim($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8'), array('http', 'https', 'mailto', 'tel'));
                    if (!empty($checked['ok'])) $safeHrefs[] = (string)$checked['value'];
                }
            }
        }
        $index = 0;
        $clean = preg_replace_callback('/<a>([\s\S]*?)<\/a>/i', static function(array $m) use (&$index, $safeHrefs): string {
            $href = $safeHrefs[$index++] ?? '';
            if ($href === '') return $m[1];
            $rel = str_starts_with($href, 'http://') || str_starts_with($href, 'https://') ? ' target="_blank" rel="noopener noreferrer"' : '';
            return '<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"' . $rel . '>' . $m[1] . '</a>';
        }, $clean) ?? $clean;
        $clean = trim($clean);
        if (strip_tags($clean) === '' && $clean !== '') {
            // Markup without visible text is not useful and could hide content; keep only safe break/empty cleanup.
            if (!preg_match('/<(br|p|ul|ol|li|h2|h3|h4|blockquote)\b/i', $clean)) return self::fail(array('html_has_no_safe_content'));
        }
        return self::ok($clean);
    }

    private static function validateUrl(array $def, $value): array {
        if (is_array($value) || is_object($value)) return self::fail(array('url_expected'));
        $text = trim((string)$value);
        if (mb_strlen($text) > (int)($def['max_length'] ?? 300)) return self::fail(array('url_too_long'));
        $checked = self::validateSafeUrl($text, array('http', 'https'));
        if (empty($checked['ok'])) return $checked;
        return self::ok($checked['value']);
    }

    private static function validateEmail(array $def, $value): array {
        if (is_array($value) || is_object($value)) return self::fail(array('email_expected'));
        $email = trim((string)$value);
        if (strlen($email) > (int)($def['max_length'] ?? 190) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) return self::fail(array('invalid_email'));
        if (preg_match('/[\r\n]/', $email)) return self::fail(array('invalid_email'));
        return self::ok($email);
    }

    private static function validateTel(array $def, $value): array {
        if (is_array($value) || is_object($value)) return self::fail(array('telephone_expected'));
        $tel = trim((string)$value);
        if (strlen($tel) > (int)($def['max_length'] ?? 32) || !preg_match('/^[0-9+()\-.\s]{5,32}$/', $tel)) return self::fail(array('invalid_telephone'));
        if (strlen(preg_replace('/\D+/', '', $tel) ?? '') < 5) return self::fail(array('invalid_telephone'));
        return self::ok($tel);
    }

    private static function validateColor(array $def, $value): array {
        if (is_array($value) || is_object($value)) return self::fail(array('color_expected'));
        $color = trim((string)$value);
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) return self::fail(array('invalid_hex_color'));
        return self::ok(strtolower($color));
    }

    private static function validateSelect(array $def, $value): array {
        if (is_array($value) || is_object($value)) return self::fail(array('select_expected'));
        $choice = trim((string)$value);
        $options = (array)($def['options'] ?? array());
        if (!array_key_exists($choice, $options)) return self::fail(array('invalid_option'));
        return self::ok($choice);
    }

    private static function validateBoolean(array $def, $value): array {
        if (is_bool($value)) return self::ok($value);
        if ($value === 0 || $value === 1) return self::ok((bool)$value);
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if (in_array($lower, array('1', 'true', 'on', 'yes'), true)) return self::ok(true);
            if (in_array($lower, array('0', 'false', 'off', 'no', ''), true)) return self::ok(false);
        }
        return self::fail(array('boolean_expected'));
    }

    private static function validateInteger(array $def, $value): array {
        if (is_int($value)) $int = $value;
        elseif (is_string($value) && preg_match('/^-?\d+$/', trim($value))) $int = (int)trim($value);
        elseif (is_float($value) && floor($value) === $value) $int = (int)$value;
        else return self::fail(array('integer_expected'));
        if (isset($def['min']) && $int < (int)$def['min']) return self::fail(array('integer_below_minimum'));
        if (isset($def['max']) && $int > (int)$def['max']) return self::fail(array('integer_above_maximum'));
        return self::ok($int);
    }

    private static function validateDecimal(array $def, $value): array {
        if (is_int($value) || is_float($value)) $number = (float)$value;
        elseif (is_string($value) && preg_match('/^-?\d+(?:\.\d+)?$/', trim($value))) $number = (float)trim($value);
        else return self::fail(array('decimal_expected'));
        if (!is_finite($number)) return self::fail(array('decimal_expected'));
        if (isset($def['min']) && $number < (float)$def['min']) return self::fail(array('decimal_below_minimum'));
        if (isset($def['max']) && $number > (float)$def['max']) return self::fail(array('decimal_above_maximum'));
        return self::ok($number);
    }

    private static function validateAnnouncements($value): array {
        if (!is_array($value) || !array_is_list($value)) return self::fail(array('announcements_list_expected'));
        if (count($value) > 20) return self::fail(array('too_many_announcements'));
        $out = array();
        $seenIds = array();
        foreach ($value as $index => $item) {
            if (!is_array($item)) return self::fail(array('announcement_item_invalid'));
            $unknown = array_diff(array_keys($item), array('id', 'title', 'message', 'link_label', 'link_url', 'audience', 'starts_at', 'ends_at', 'enabled', 'style'));
            if ($unknown !== array()) return self::fail(array('announcement_unknown_field'));
            $title = isset($item['title']) && is_scalar($item['title']) ? trim((string)$item['title']) : '';
            if ($title === '' || mb_strlen($title) > 160) return self::fail(array('announcement_title_invalid'));
            if (strip_tags($title) !== $title || preg_match('/<\?|<%|[\x00-\x1F]/', $title)) return self::fail(array('announcement_title_invalid'));
            $message = isset($item['message']) && is_scalar($item['message']) ? trim((string)$item['message']) : '';
            if ($message === '' || mb_strlen($message) > 2000) return self::fail(array('announcement_message_invalid'));
            if (strip_tags($message) !== $message || preg_match('/<\?|<%|javascript\s*:|[\x00-\x08\x0B\x0C\x0E-\x1F]/i', $message)) return self::fail(array('announcement_message_invalid'));
            $audience = (string)($item['audience'] ?? 'public');
            if (!in_array($audience, self::ALLOWED_ANNOUNCEMENT_AUDIENCES, true)) return self::fail(array('announcement_audience_invalid'));
            $style = isset($item['style']) && is_scalar($item['style']) ? trim((string) $item['style']) : '';
            if ($style !== '' && !in_array($style, self::ALLOWED_ANNOUNCEMENT_STYLES, true)) return self::fail(array('announcement_style_invalid'));
            $linkLabel = isset($item['link_label']) && is_scalar($item['link_label']) ? trim((string)$item['link_label']) : '';
            if (mb_strlen($linkLabel) > 80 || strip_tags($linkLabel) !== $linkLabel) return self::fail(array('announcement_link_label_invalid'));
            $linkUrl = isset($item['link_url']) && is_scalar($item['link_url']) ? trim((string)$item['link_url']) : '';
            if ($linkUrl !== '') {
                $checked = self::validateSafeUrl($linkUrl, array('http', 'https'));
                if (empty($checked['ok'])) return self::fail(array('announcement_link_url_invalid'));
                $linkUrl = (string)$checked['value'];
                if ($linkLabel === '') return self::fail(array('announcement_link_label_required'));
            } elseif ($linkLabel !== '') {
                return self::fail(array('announcement_link_url_required'));
            }
            $enabled = true;
            if (array_key_exists('enabled', $item)) {
                $checkedEnabled = self::validateBoolean(array(), $item['enabled']);
                if (empty($checkedEnabled['ok'])) return self::fail(array('announcement_enabled_invalid'));
                $enabled = (bool)$checkedEnabled['value'];
            }
            $starts = self::normaliseDate($item['starts_at'] ?? '');
            if (is_array($starts) && isset($starts['error'])) return self::fail(array('announcement_start_invalid'));
            $ends = self::normaliseDate($item['ends_at'] ?? '');
            if (is_array($ends) && isset($ends['error'])) return self::fail(array('announcement_end_invalid'));
            $startValue = is_array($starts) ? (string)$starts['value'] : '';
            $endValue = is_array($ends) ? (string)$ends['value'] : '';
            if ($startValue !== '' && $endValue !== '' && strcmp($startValue, $endValue) >= 0) return self::fail(array('announcement_date_window_invalid'));
            $id = isset($item['id']) && is_scalar($item['id']) ? trim((string)$item['id']) : '';
            if ($id === '') $id = 'ann-' . substr(sha1($title . '|' . $index), 0, 12);
            if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $id)) return self::fail(array('announcement_id_invalid'));
            if (isset($seenIds[$id])) return self::fail(array('announcement_id_duplicate'));
            $seenIds[$id] = true;
            $out[] = array(
                'id' => $id,
                'title' => $title,
                'message' => $message,
                'link_label' => $linkLabel,
                'link_url' => $linkUrl,
                'audience' => $audience,
                'starts_at' => $startValue,
                'ends_at' => $endValue,
                'enabled' => $enabled,
                'style' => $style,
            );
        }
        return self::ok($out);
    }

    /** @return array{ok:bool,value?:string,error?:string} */
    private static function normaliseDate($value): array {
        if ($value === null || $value === '') return array('value' => '');
        if (!is_string($value)) return array('error' => 'invalid_date');
        $text = trim($value);
        if ($text === '') return array('value' => '');
        $formats = array('Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i', DateTime::ATOM, 'Y-m-d\TH:i:s\Z');
        try {
            $date = null;
            foreach ($formats as $format) {
                $candidate = DateTimeImmutable::createFromFormat($format, $text, new DateTimeZone('UTC'));
                if ($candidate instanceof DateTimeImmutable) {
                    $errors = DateTimeImmutable::getLastErrors();
                    if ($errors === false || (($errors['warning_count'] ?? 0) === 0 && ($errors['error_count'] ?? 0) === 0)) {
                        $date = $candidate;
                        break;
                    }
                }
            }
            if (!$date instanceof DateTimeImmutable) return array('error' => 'invalid_date');
            return array('value' => $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        } catch (\Throwable $e) {
            return array('error' => 'invalid_date');
        }
    }

    /** @return array{ok:bool,value?:string,errors?:string[]} */
    public static function validateSafeUrl(string $url, array $allowedSchemes = array('http', 'https')): array {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000) return self::fail(array('invalid_url'));
        if (preg_match('/[\x00-\x20<>"\'\\\\]/', $url)) return self::fail(array('invalid_url'));
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme'])) return self::fail(array('invalid_url'));
        $scheme = strtolower((string)$parts['scheme']);
        if (!in_array($scheme, $allowedSchemes, true)) return self::fail(array('invalid_url_scheme'));
        if (in_array($scheme, array('http', 'https'), true)) {
            if (empty($parts['host']) || !preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', (string)$parts['host'])) return self::fail(array('invalid_url_host'));
            if (isset($parts['user']) || isset($parts['pass'])) return self::fail(array('invalid_url_credentials'));
        } elseif ($scheme === 'mailto') {
            $address = substr($url, 7);
            if (strpos($address, '?') !== false) $address = substr($address, 0, strpos($address, '?'));
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) return self::fail(array('invalid_url'));
        } elseif ($scheme === 'tel') {
            $number = substr($url, 4);
            if (!preg_match('/^[0-9+()\-.\s]{5,32}$/', $number)) return self::fail(array('invalid_url'));
        }
        return self::ok($url);
    }

    private static function looksLikeSecretKey(string $key): bool {
        return (bool)preg_match('/(^|[._-])(secret|token|password|passwd|api[_-]?key|private[_-]?key|credential|webhook[_-]?secret)([._-]|$)/i', $key);
    }

    /** @return array{ok:bool,value?:mixed,errors?:string[]} */
    private static function ok($value): array { return array('ok' => true, 'value' => $value); }

    /** @return array{ok:bool,errors:string[]} */
    private static function fail(array $errors): array { return array('ok' => false, 'errors' => array_values($errors)); }

    /** Registry self-check used by the unit contract; every editable default must validate cleanly. */
    public static function validateRegistry(): array {
        $errors = array();
        $sections = ConfigurationCatalogue::sections();
        foreach (ConfigurationCatalogue::all() as $key => $def) {
            if (($def['key'] ?? '') !== $key) $errors[] = $key . ':key_mismatch';
            if (!isset($sections[$def['section'] ?? ''])) $errors[] = $key . ':unknown_section';
            if (($def['editable'] ?? true) === true) {
                $result = self::validate($key, $def['default'] ?? null);
                if (empty($result['ok'])) $errors[] = $key . ':default_invalid:' . implode(',', $result['errors'] ?? array());
            }
        }
        return $errors;
    }
}
