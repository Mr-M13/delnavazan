<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

require_once __DIR__ . '/NotificationRuleEventPublisher.php';

/**
 * Hook listeners that publish domain lifecycle events into the rule-engine outbox.
 *
 * Every listener is deliberately fail-soft: a publication failure is logged and swallowed so the
 * rule engine can never break the legacy delivery path or the underlying domain transaction.
 * Listeners registered here fire either inside an aggregate transaction (the outbox row commits
 * atomically with the business state) or immediately after commit, matching the legacy producers'
 * own timing so parity rules seeded from the catalogue reproduce the same observable behaviour.
 */
final class NotificationRulePublisherListeners {
    public static function register(): void {
        add_action('dzn_phase_2a2m_after_lesson_transition', array(self::class, 'onLessonTransition'), 10, 2);
        add_action('dzn_intro_reschedule_committed', array(self::class, 'onIntroRescheduleCommitted'), 10, 2);
        add_action('dzn_phase_2a2r1_after_settlement', array(self::class, 'onSettlement'), 10, 1);
        add_action('dzn_phase_2a2r2_after_cycle_event_insert', array(self::class, 'onCycleEvent'), 10, 2);
    }

    /** `renewal.term_lapsed.student` follows the committed `lapse` transition of a renewal cycle. */
    public static function onCycleEvent(string $operation, int $cycleId): void {
        if ($operation !== 'lapse') return;
        try {
            $row = class_exists('\Delnavazan\Platform\Core\Application\RenewalAutomationNotificationService')
                ? \Delnavazan\Platform\Core\Application\RenewalAutomationNotificationService::resolveSubject('renewal.term_lapsed.student', $cycleId)
                : null;
            if (!is_array($row) || (int) ($row['student_id'] ?? 0) < 1) return;
            NotificationRuleEventPublisher::dispatch(
                'renewal.term_lapsed.student', 'renewal_cycle', $cycleId,
                array(
                    'student_id' => (int) $row['student_id'],
                    'course' => (string) ($row['course_name'] ?? ''),
                    'name' => (string) ($row['student_name'] ?? ''),
                    'portal_url' => function_exists('home_url') ? home_url('/student-portal/') : '',
                ),
                'renewal_lapsed:' . $cycleId, true
            );
        } catch (\Throwable $error) {
            if (function_exists('do_action')) do_action('dzn_notification_rule_publish_failed', 'renewal.term_lapsed.student', (string) $error->getMessage());
        }
    }

    /** Canonical lesson cancelled: publish both the teacher and the student cancellation events. */
    public static function onLessonTransition(string $operation, int $lessonId): void {
        if ($operation !== 'cancel') return;
        try {
            $lesson = class_exists('\Delnavazan\Platform\Core\Application\LessonLifecycleNotificationService')
                ? \Delnavazan\Platform\Core\Application\LessonLifecycleNotificationService::resolveLesson($lessonId)
                : null;
            if (!$lesson) return;
            $when = $lesson['starts_at_utc'];
            NotificationRuleEventPublisher::dispatch(
                'lesson.cancelled.teacher', 'lesson', $lessonId,
                array(
                    'teacher_id' => (int) $lesson['teacher_id'],
                    'lesson_id' => $lessonId,
                    'start_at' => $when,
                    'course' => (string) $lesson['course_name'],
                    'teacher' => (string) $lesson['teacher_name'],
                    'student' => (string) $lesson['student_name'],
                    'when' => $when,
                    'teacher_portal_url' => home_url('/teacher-portal/'),
                ),
                'lesson_cancel:' . $lessonId . ':teacher',
                true
            );
            NotificationRuleEventPublisher::dispatch(
                'lesson.cancelled.student', 'lesson', $lessonId,
                array(
                    'student_id' => (int) $lesson['student_id'],
                    'lesson_id' => $lessonId,
                    'course' => (string) $lesson['course_name'],
                    'teacher' => (string) $lesson['teacher_name'],
                    'name' => (string) $lesson['student_name'],
                    'when' => $when,
                    'portal_url' => home_url('/student-portal/'),
                ),
                'lesson_cancel:' . $lessonId . ':student',
                true
            );
        } catch (\Throwable $error) {
            do_action('dzn_notification_rule_publish_failed', 'lesson.cancelled', (string) $error->getMessage());
        }
    }

    /** Intro reschedule committed (post-commit hook): the reminder must track the new start. */
    public static function onIntroRescheduleCommitted(int $confirmationId, int $version): void {
        try {
            global $wpdb;
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT r.student_id, c.teacher_id, c.starts_at_utc, r.selected_intro_course_id AS course_id,
                        s.display_name AS student_name, s.timezone AS student_timezone,
                        t.display_name AS teacher_name,
                        cr.name_fa AS course_name, cr.name_en AS course_name_en
                   FROM {$wpdb->prefix}dzn_booking_request_confirmations c
                   JOIN {$wpdb->prefix}dzn_booking_requests r ON r.id = c.booking_request_id
                   JOIN {$wpdb->prefix}dzn_students s ON s.id = r.student_id
                   JOIN {$wpdb->prefix}dzn_teachers t ON t.id = c.teacher_id
                   LEFT JOIN {$wpdb->prefix}dzn_courses cr ON cr.id = r.selected_intro_course_id
                  WHERE c.id = %d LIMIT 1",
                $confirmationId
            ));
            if (!$row) return;
            NotificationRuleEventPublisher::dispatch(
                'booking.rescheduled.student', 'booking', $confirmationId,
                array(
                    'student_id' => (int) $row->student_id,
                    'start_at' => (string) $row->starts_at_utc,
                    'course' => self::courseLabel($row),
                    'name' => self::personLabel($row->student_name),
                    'teacher' => self::personLabel($row->teacher_name),
                    'when' => (string) $row->starts_at_utc,
                    'portal_url' => home_url('/student-portal/'),
                ),
                'intro_reschedule:' . $confirmationId,
                false
            );
        } catch (\Throwable $error) {
            do_action('dzn_notification_rule_publish_failed', 'booking.rescheduled.student', (string) $error->getMessage());
        }
    }

    /** Verified settlement: the payment-completed fact that suppresses obsolete follow-ups. */
    public static function onSettlement(int $purchaseId): void {
        try {
            global $wpdb;
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT o.beneficiary_student_id AS student_id,
                        o.course_id, o.source_kind,
                        SUM(s.amount_minor) AS amount_minor,
                        MAX(s.settled_at) AS settled_at,
                        st.display_name AS student_name,
                        cr.name_fa AS course_name, cr.name_en AS course_name_en
                   FROM {$wpdb->prefix}dzn_commercial_purchases p
                   JOIN {$wpdb->prefix}dzn_commercial_offers o ON o.id = p.offer_id
                   JOIN {$wpdb->prefix}dzn_commercial_offer_obligations ob ON ob.offer_id = o.id
                   JOIN {$wpdb->prefix}dzn_commercial_obligation_settlements s ON s.obligation_id = ob.id
                   JOIN {$wpdb->prefix}dzn_students st ON st.id = o.beneficiary_student_id
                   JOIN {$wpdb->prefix}dzn_courses cr ON cr.id = o.course_id
                  WHERE p.id = %d
                  GROUP BY o.beneficiary_student_id, o.course_id, o.source_kind, st.display_name, cr.name_fa, cr.name_en
                  LIMIT 1",
                $purchaseId
            ));
            if (!$row) return;
            NotificationRuleEventPublisher::dispatch(
                'payment.completed', 'payment', $purchaseId,
                array(
                    'student_id' => (int) $row->student_id,
                    'amount' => (int) $row->amount_minor,
                    'purpose' => (string) $row->source_kind,
                    'course' => self::courseLabel($row),
                    'name' => self::personLabel($row->student_name),
                    'when' => (string) $row->settled_at,
                    'portal_url' => home_url('/student-portal/'),
                ),
                'payment_completed:' . $purchaseId,
                true
            );
        } catch (\Throwable $error) {
            do_action('dzn_notification_rule_publish_failed', 'payment.completed', (string) $error->getMessage());
        }
    }

    private static function courseLabel(object $row): string {
        if (!empty($row->course_name)) return (string) $row->course_name;
        if (!empty($row->course_name_en)) return (string) $row->course_name_en;
        return '';
    }

    private static function personLabel(?string $value): string {
        $value = trim((string) $value);
        return $value !== '' ? $value : 'هنرجو';
    }
}
