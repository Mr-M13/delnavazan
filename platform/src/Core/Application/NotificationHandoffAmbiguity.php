<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Shared predicate for notification hand-off outcomes that are unknown/ambiguous.
 *
 * An unknown outcome cannot be proven unaccepted and must not be re-armed by a worker,
 * resend action or ordinary operator recovery without explicit Level 3 review.
 */
final class NotificationHandoffAmbiguity {
    /** Exact persisted codes that represent an unknown provider hand-off. */
    public const EXACT_CODES = array('handoff_outcome_unknown', 'handoff_unknown', 'sms_outcome_unknown');
    /** Explicit positive marker persisted only when a retry attempt proved no transport accepted. */
    public const PRE_SEND_RETRY_CODE = 'pre_send_retryable';
    /** Distinct marker written only by the verified operator SMS-114 recovery command. */
    public const PROTECTED_SMS114_REQUEUE_CODE = 'requeued_after_verified_sms_114_refusal';

    public static function isCode(?string $code): bool {
        $code = trim((string) $code);
        if ($code === '') return false;
        if (in_array($code, self::EXACT_CODES, true)) return true;
        // Legacy Student-worker rows persisted mobile ambiguity as retryable before the
        // dispatcher preserved an explicit unknown state; new codes are mobile_unknown_<channel>.
        // Any provider_outcome_unknown diagnostic also stays an ambiguity block.
        return str_starts_with($code, 'mobile_unknown')
            || str_starts_with($code, 'mobile_retryable')
            || str_contains($code, 'outcome_unknown')
            || str_contains($code, 'ambiguous')
            || str_contains($code, 'conflicting')
            || str_contains($code, 'unconfirmed');
    }

    /** True only for explicit positive retry evidence written by this release or the verified recovery command. */
    public static function hasPositiveRetryEvidence(?string $code): bool {
        $code = trim((string) $code);
        if ($code === '') return false;
        return $code === self::PRE_SEND_RETRY_CODE
            || str_starts_with($code, self::PRE_SEND_RETRY_CODE . '_')
            || $code === self::PROTECTED_SMS114_REQUEUE_CODE;
    }

    /**
     * Shared gate for ordinary operator requeue (Post-intro resend/reminder and generic recovery).
     * A row with no recorded attempt is safe; any attempted legacy row requires explicit positive
     * evidence or a proven terminal refusal, never a bare generic diagnostic.
     */
    public static function permitsManualRequeue(?string $code, string $state, int $attemptCount): bool {
        $code = trim((string) $code);
        if (self::isCode($code)) return false;
        if ($attemptCount < 1) return true;
        if (self::hasPositiveRetryEvidence($code)) return true;
        if (str_starts_with($code, 'refused_')) return true;
        if ($state === 'failed' && $code === 'contact_unusable') return true;
        return false;
    }

    /**
     * Keep the ambiguity primary while retaining a bounded secondary diagnostic (for example an
     * SMS parameter-validation refusal) in the same safe machine-code field.
     */
    public static function combine(string $primary, ?string $secondary): string {
        $primary = trim($primary, '_');
        $secondary = trim((string) $secondary, '_');
        if ($secondary !== '') {
            $suffix = preg_replace('/^(?:mobile|sms)_/', '', $secondary) ?? $secondary;
            if ($suffix !== '') $primary .= '_' . $suffix;
        }
        return substr($primary, 0, 64);
    }
}
