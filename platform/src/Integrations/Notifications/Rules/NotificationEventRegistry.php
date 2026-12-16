<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;

require_once __DIR__ . '/../NotificationCatalogue.php';

/**
 * The central event registry for the configurable notification engine.
 *
 * It is the single contract surface between domain event publishers and admin-configured rules. Every
 * registered event declares its stable identifier, display name, category, payload facts (the typed
 * fields rules may evaluate), the condition fields and operators those facts permit, the recipients a
 * rule may target, the template variables copy may use, and the payload fields that carry scheduling
 * reference timestamps.
 *
 * Two sources feed it:
 *  - the 27 catalogue events (NotificationCatalogue is the single source for their copy, variables,
 *    audiences and channels — this registry never duplicates copy);
 *  - lifecycle events that exist in the domain today but have no notification yet. Those are marked
 *    `has_copy => false`: a rule may use them, but the administrator must author the copy in the rule
 *    itself, and the website inbox channel stays unavailable until the event gains catalogue copy.
 *
 * Facts are flat, typed scalars (or string lists) published by the domain after transaction commit.
 * The registry is transport-neutral and WordPress-free so tests and the dashboard can read it directly.
 */
final class NotificationEventRegistry {
    public const VERSION = '2026-12-16';

    /** Condition operators permitted per fact type. */
    public const TYPE_STRING = 'string';
    public const TYPE_NUMBER = 'number';
    public const TYPE_BOOLEAN = 'boolean';
    public const TYPE_LIST = 'list';
    public const TYPE_INSTANT = 'instant'; // validated UTC 'Y-m-d H:i:s'

    /** Generic fact contracts applied per audience. */
    private const FACTS_STUDENT = array(
        'student_id' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq', 'in', 'not_in')),
        'payment_state' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'in', 'not_in', 'exists', 'not_exists')),
        'booking_kind' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'in', 'not_in', 'exists', 'not_exists')),
    );
    private const FACTS_TEACHER = array(
        'teacher_id' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq', 'in', 'not_in')),
    );
    private const FACTS_ADMIN = array(
        'booking_reference' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'exists', 'not_exists')),
    );

    /** Extra facts per event key; merged over the audience base. Instant-typed facts double as reference fields. */
    private const EVENT_FACTS = array(
        'booking.confirmed.student' => array(
            'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'in', 'not_in')),
            'instrument' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'exists', 'not_exists')),
        ),
        'booking.rescheduled.student' => array(
            'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'old_start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'post_intro.invitation.student' => array(
            'invitation_deadline_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'post_intro.survey.student' => array(
            'hold_status' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'in', 'not_in', 'exists', 'not_exists')),
        ),
        'renewal.reminder.student' => array(
            'term_end_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'remaining_sessions' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'booking.intro_reminder.student' => array(
            'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'instrument' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'exists', 'not_exists')),
        ),
        'lesson.reminder.student' => array(
            'lesson_id' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq')),
            'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'lesson.cancelled.student' => array(
            'lesson_id' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'booking.no_match.student' => array(
            'requested_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'booking.waiting_list_match_found.student' => array(
            'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'attendance.absence_reported.teacher' => array(
            'lesson_id' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq')),
            'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'booking.new.teacher' => array(
            'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'response_deadline_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'booking.cancelled.teacher' => array(
            'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'lesson.cancelled.teacher' => array(
            'lesson_id' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq')),
            'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'reschedule.change.rejected.teacher' => array(
            'lesson_id' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq')),
            'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'reschedule.replacement.rejected.teacher' => array(
            'lesson_id' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq')),
            'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'booking.referral.admin' => array(
            'requested_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'instrument' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'booking.payment_unreconciled.admin' => array(
            'amount' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq', 'gt', 'gte', 'lt', 'lte')),
        ),
        'booking.submitted.admin' => array(
            'requested_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'instrument' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'exists', 'not_exists')),
            'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')),
        ),
        'attendance.absence_reported.admin' => array(
            'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'claim_kind' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'in', 'not_in')),
            'allowance_state' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'exists', 'not_exists')),
        ),
        'renewal.manual_payment_required.student' => array(
            'due_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'amount' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq', 'gt', 'gte', 'lt', 'lte')),
        ),
        'renewal.guarantee_deadline_approaching.student' => array(
            'due_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
            'amount' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq', 'gt', 'gte', 'lt', 'lte')),
        ),
        'renewal.term_lapsed.student' => array(
            'term_end_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
        ),
        'renewal.reminder_14d.student' => array(
            'term_end_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
        ),
        'renewal.reminder_7d.student' => array(
            'term_end_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
        ),
        'renewal.reminder_due.student' => array(
            'term_end_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')),
        ),
        'direct_term.payment_link.student' => array(
            'term_reference' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'exists', 'not_exists')),
            'amount' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq', 'gt', 'gte', 'lt', 'lte')),
        ),
    );

    /**
     * Lifecycle events that exist in the domain but have no associated notification today. Rules may be
     * created for them; the administrator authors the copy in the rule (has_copy => false).
     * key => {label, audience, facts[], reference_fields[], recipients[]}
     */
    private const LIFECYCLE_EVENTS = array(
        'booking.request.accepted' => array(
            'label' => 'Booking request accepted', 'audience' => 'student',
            'facts' => array('course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')), 'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists'))),
        ),
        'booking.request.declined' => array(
            'label' => 'Booking request declined', 'audience' => 'student',
            'facts' => array('course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')), 'decline_reason' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'in', 'not_in'))),
        ),
        'booking.waiting_list_retired' => array(
            'label' => 'Waiting-list request retired', 'audience' => 'student',
            'facts' => array('course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')), 'retirement_reason' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'in', 'not_in'))),
        ),
        'payment.completed' => array(
            'label' => 'Payment completed', 'audience' => 'student',
            'facts' => array('amount' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq', 'gt', 'gte', 'lt', 'lte')), 'purpose' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'in', 'not_in'))),
        ),
        'payment.failed' => array(
            'label' => 'Payment failed', 'audience' => 'student',
            'facts' => array('amount' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq', 'gt', 'gte', 'lt', 'lte')), 'purpose' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'in', 'not_in'))),
        ),
        'enrolment.activated' => array(
            'label' => 'Enrolment activated', 'audience' => 'student',
            'facts' => array('course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')), 'activated_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists'))),
        ),
        'enrolment.created' => array(
            'label' => 'Enrolment created', 'audience' => 'student',
            'facts' => array('course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq'))),
        ),
        'lesson.scheduled' => array(
            'label' => 'Lesson scheduled', 'audience' => 'student',
            'facts' => array('lesson_id' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq')), 'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq')), 'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists'))),
        ),
        'lesson.rescheduled' => array(
            'label' => 'Lesson rescheduled', 'audience' => 'student',
            'facts' => array('lesson_id' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq')), 'start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')), 'old_start_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists'))),
        ),
        'attendance.confirmed' => array(
            'label' => 'Attendance confirmed', 'audience' => 'student',
            'facts' => array('lesson_id' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq')), 'outcome' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'in', 'not_in'))),
        ),
        'term.expired' => array(
            'label' => 'Term expired', 'audience' => 'student',
            'facts' => array('term_end_at' => array('type' => self::TYPE_INSTANT, 'operators' => array('exists', 'not_exists')), 'course' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq'))),
        ),
        'renewal.charged' => array(
            'label' => 'Renewal charged', 'audience' => 'student',
            'facts' => array('amount' => array('type' => self::TYPE_NUMBER, 'operators' => array('eq', 'neq', 'gt', 'gte', 'lt', 'lte')), 'instalment' => array('type' => self::TYPE_STRING, 'operators' => array('eq', 'neq', 'in', 'not_in'))),
        ),
    );

    /** @var array<string,array>|null */
    private static $cache = null;

    /** @return array<string,array> every registered event, keyed by its stable identifier. */
    public static function events(): array {
        if (self::$cache !== null) return self::$cache;
        // Reserve the cache slot before building so a re-entrant call (lifecycleVariables below
        // reads the contract back) sees the partially built registry instead of rebuilding forever.
        $events = array();
        self::$cache = $events;
        foreach (NotificationCatalogue::events() as $key => $catalogueEvent) {
            $audience = (string) ($catalogueEvent['audience'] ?? 'admin');
            $base = self::baseFacts($audience);
            $extra = self::EVENT_FACTS[$key] ?? array();
            $facts = array_merge($base, $extra);
            $referenceFields = array();
            foreach ($facts as $field => $contract) {
                if (($contract['type'] ?? null) === self::TYPE_INSTANT) $referenceFields[] = $field;
            }
            $events[$key] = array(
                'key' => $key,
                'label' => (string) ($catalogueEvent['label'] ?? $key),
                'category' => (string) ($catalogueEvent['category'] ?? 'optional'),
                'audience' => $audience,
                'channels' => (array) ($catalogueEvent['channels'] ?? array()),
                'variables' => NotificationCatalogue::variables($key),
                'facts' => $facts,
                'condition_fields' => $facts,
                'reference_fields' => $referenceFields,
                'recipients' => self::recipientsForAudience($audience),
                'has_copy' => true,
                'mandatory' => NotificationCatalogue::isMandatory($key),
                'purpose' => (string) ($catalogueEvent['purpose'] ?? ''),
            );
        }
        foreach (self::LIFECYCLE_EVENTS as $key => $lifecycle) {
            $facts = array_merge(self::baseFacts((string) $lifecycle['audience']), (array) $lifecycle['facts']);
            $referenceFields = array();
            foreach ($facts as $field => $contract) {
                if (($contract['type'] ?? null) === self::TYPE_INSTANT) $referenceFields[] = $field;
            }
            $events[$key] = array(
                'key' => $key,
                'label' => (string) $lifecycle['label'],
                'category' => 'lifecycle',
                'audience' => (string) $lifecycle['audience'],
                'channels' => array('email', 'whatsapp', 'sms'), // outbound only: no catalogue copy for the website inbox yet
                'variables' => self::lifecycleVariablesForFacts($facts),
                'facts' => $facts,
                'condition_fields' => $facts,
                'reference_fields' => $referenceFields,
                'recipients' => self::recipientsForAudience((string) $lifecycle['audience']),
                'has_copy' => false,
                'mandatory' => false,
                'purpose' => '',
            );
        }
        ksort($events);
        return self::$cache = $events;
    }

    /** @return array<string,array>|null the full contract of one event. */
    public static function contract(string $eventKey): ?array {
        return self::events()[$eventKey] ?? null;
    }

    public static function has(string $eventKey): bool {
        return isset(self::events()[$eventKey]);
    }

    /** @return string[] stable identifiers of every registered event. */
    public static function keys(): array {
        return array_keys(self::events());
    }

    /** @return array condition-field allowlist for the evaluator: field => {type, operators}. */
    public static function conditionFields(string $eventKey): array {
        $contract = self::contract($eventKey);
        return $contract === null ? array() : (array) $contract['condition_fields'];
    }

    /** @return string[] payload fields carrying scheduling reference timestamps. */
    public static function referenceFields(string $eventKey): array {
        $contract = self::contract($eventKey);
        return $contract === null ? array() : (array) $contract['reference_fields'];
    }

    /** @return string[] recipient kinds a rule may target for this event. */
    public static function recipients(string $eventKey): array {
        $contract = self::contract($eventKey);
        return $contract === null ? array() : (array) $contract['recipients'];
    }

    public static function label(string $eventKey): string {
        $contract = self::contract($eventKey);
        return $contract === null ? $eventKey : (string) $contract['label'];
    }

    public static function isCatalogue(string $eventKey): bool {
        return NotificationCatalogue::get($eventKey) !== null;
    }

    /** Whether the event is one of the 27 catalogue events (with reviewed copy and provider templates). */
    public static function hasCopy(string $eventKey): bool {
        $contract = self::contract($eventKey);
        return $contract !== null && !empty($contract['has_copy']);
    }

    /** Facts a published payload should carry; used by the publisher's payload normaliser. */
    public static function factNames(string $eventKey): array {
        return array_keys(self::conditionFields($eventKey));
    }

    private static function baseFacts(string $audience): array {
        switch ($audience) {
            case 'teacher': return self::FACTS_TEACHER;
            case 'admin': return self::FACTS_ADMIN;
            default: return self::FACTS_STUDENT;
        }
    }

    private static function recipientsForAudience(string $audience): array {
        switch ($audience) {
            case 'teacher': return array('teacher');
            case 'admin': return array('admin');
            default: return array('student');
        }
    }

    /**
     * Registry-only events have no catalogue variables; copy authored for them may use the event's own
     * fact names plus the standard link/identity variables the renderers understand. Takes the event's
     * own facts directly so the registry build never re-enters the (still-building) cache.
     */
    private static function lifecycleVariablesForFacts(array $facts): array {
        $vars = array('portal_url', 'name', 'course', 'when', 'amount');
        foreach (array('teacher', 'student', 'term_reference', 'instrument', 'outcome', 'decline_reason', 'retirement_reason', 'purpose', 'instalment') as $extra) {
            if (array_key_exists($extra, $facts)) $vars[] = $extra;
        }
        $vars = array_values(array_unique($vars));
        sort($vars);
        return $vars;
    }
}
