<?php
namespace Delnavazan\Platform\Core\Application\Diagnostics;

/**
 * Signed, normalised context for opening one exact record's diagnostics.
 *
 * The Inspect link is issued from the record the operator is already looking at, so the route
 * never searches by a free-text identifier. The signature binds the record type, the exact id,
 * the return target and the actor. A supplied but invalid or expired token is refused rather
 * than ignored: a tampered contextual link can never silently retarget another record.
 *
 * Direct URLs without a token are still allowed, and are still subject to the record and section
 * capabilities in RecordDiagnosticsReadService. The token is context, never an access grant.
 */
final class RecordDiagnosticsContext {
    public const TTL_SECONDS = 86400;

    private const RETURNS = array(
        'academy' => array('label' => 'Back to the Enrolments tab', 'page' => 'dzn-academy'),
        'lesson' => array('label' => 'Back to the class record', 'page' => 'dzn-lesson'),
        'term' => array('label' => 'Back to the Term record', 'page' => 'dzn-term'),
    );

    public static function normaliseType(mixed $type): string {
        $type = is_string($type) ? strtolower(trim($type)) : '';
        return in_array($type, RecordDiagnosticsReadService::TYPES, true) ? $type : '';
    }

    /** @return list<string> */
    public static function types(): array {
        return RecordDiagnosticsReadService::TYPES;
    }

    public static function normaliseReturn(mixed $return, string $type): string {
        $return = is_string($return) ? strtolower(trim($return)) : '';
        if (!isset(self::RETURNS[$return])) return $type === 'lesson' ? 'academy' : 'term';
        if ($return === 'lesson' && $type !== 'lesson') return $type === 'term' ? 'term' : 'academy';
        if ($return === 'term' && $type !== 'term') return $type === 'lesson' ? 'academy' : 'term';
        return $return;
    }

    /** @return array{label:string,url:string} */
    public static function returnLink(string $return, string $type, int $id): array {
        $return = self::normaliseReturn($return, $type);
        $definition = self::RETURNS[$return];
        $args = array('page' => $definition['page']);
        if ($return === 'lesson') $args['id'] = $id;
        if ($return === 'term') $args['id'] = $id;
        $url = 'admin.php?' . http_build_query($args, '', '&', PHP_QUERY_RFC3986);
        return array('label' => $definition['label'], 'url' => $url);
    }

    public static function issue(string $type, int $id, string $return, int $userId, string $salt, ?int $now = null): string {
        $type = self::normaliseType($type);
        if ($type === '' || $id < 1) throw new \InvalidArgumentException('record_identity_required');
        if ($userId < 1) throw new \InvalidArgumentException('authenticated_actor_required');
        $context = array(
            'type' => $type,
            'id' => $id,
            'return' => self::normaliseReturn($return, $type),
            'user_id' => $userId,
            'issued_at' => $now ?? time(),
        );
        $payload = self::encodePayload($context);
        $signature = hash_hmac('sha256', 'dzn_record_diagnostics:v1:' . $payload, $salt);
        return self::base64Url($payload) . '.' . substr($signature, 0, 32);
    }

    public static function verify(string $token, string $type, int $id, int $userId, string $salt, ?int $now = null): ?string {
        if ($token === '' || $userId < 1) return null;
        $parts = explode('.', $token);
        if (count($parts) !== 2) return null;
        $payload = self::base64UrlDecode($parts[0]);
        if ($payload === null) return null;
        $expected = hash_hmac('sha256', 'dzn_record_diagnostics:v1:' . $payload, $salt);
        if (!hash_equals(substr($expected, 0, 32), $parts[1])) return null;
        $context = json_decode($payload, true);
        if (!is_array($context)) return null;
        $issuedAt = (int) ($context['issued_at'] ?? 0);
        $now = $now ?? time();
        if ($issuedAt < 1 || $issuedAt > $now + 300 || $now - $issuedAt > self::TTL_SECONDS) return null;
        if ((string) ($context['type'] ?? '') !== $type || (int) ($context['id'] ?? 0) !== $id) return null;
        if ((int) ($context['user_id'] ?? 0) !== $userId) return null;
        return self::normaliseReturn($context['return'] ?? '', $type);
    }

    private static function encodePayload(array $context): string {
        ksort($context);
        return (string) json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function base64Url(string $value): string {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string {
        $padding = strlen($value) % 4;
        if ($padding > 0) $value .= str_repeat('=', 4 - $padding);
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }
}
