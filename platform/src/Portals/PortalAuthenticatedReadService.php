<?php
namespace Delnavazan\Platform\Portals;

use Delnavazan\Platform\Core\Application\IntroLessonOutcomeProjection;

/**
 * Authenticated, read-only composition surface for first-party portal UIs.
 *
 * It resolves the current WordPress session to a canonical principal, discovers
 * only candidate IDs owned by that principal, and re-proves every returned
 * object through PortalAccessPolicy. It exposes no mutation authority.
 */
final class PortalAuthenticatedReadService {
    private PortalPrincipalResolver $principals;

    public function __construct(?PortalPrincipalResolver $principals = null) {
        $this->principals = $principals ?? new PortalPrincipalResolver();
    }

    private const LIMIT = 80;

    /** Public metadata never includes exception messages, SQL or user identifiers. */
    public static function failedRead(string $service, \Throwable $error): array {
        $correlation = bin2hex(random_bytes(8));
        $timestamp = gmdate('c');
        error_log('[dzn_portal_read_failed] ' . json_encode(array('correlation_id' => $correlation, 'service' => $service, 'severity' => 'error', 'timestamp' => $timestamp, 'exception_class' => get_class($error))));
        // One event per failed upstream call; the presentation layer must not emit a second alert.
        do_action('dzn_portal_read_failed', array(
            'correlation_id' => $correlation,
            'service' => $service,
            'severity' => 'error',
            'timestamp' => $timestamp,
            'exception_class' => get_class($error),
        ));
        return array('state' => 'unavailable', 'correlation_id' => $correlation);
    }

    /** A failed SELECT must not be normalised into a genuinely empty result. */
    private static function assertDbRead(): void {
        global $wpdb;
        if ($wpdb->last_error !== '') throw new \RuntimeException('portal_upstream_aggregate_invalid');
    }

    /**
     * A single canonical lesson that fails its per-row re-proof is skipped, not fatal. The denial
     * itself is already recorded by PortalAccessPolicy::deny with its reason code and target id, so
     * this event only carries correlation fields and never an exception message or SQL.
     */
    private static function skippedLesson(string $kind, int $lessonId, \Throwable $error): void {
        $timestamp = gmdate('c');
        error_log('[dzn_portal_lesson_skipped] ' . json_encode(array('kind' => $kind, 'lesson_id' => $lessonId, 'severity' => 'warning', 'timestamp' => $timestamp, 'exception_class' => get_class($error))));
        do_action('dzn_portal_lesson_skipped', array(
            'kind' => $kind,
            'lesson_id' => $lessonId,
            'severity' => 'warning',
            'timestamp' => $timestamp,
            'exception_class' => get_class($error),
        ));
    }

    /**
     * One Teacher assignment whose canonical projection cannot be assembled is skipped, not fatal.
     * The projection failure names the Student's enrolment, not the assignment row, so the event
     * carries the enrolment id; as with a lesson skip it never carries a message or SQL.
     */
    private static function skippedAssignment(int $enrolmentId, \Throwable $error): void {
        $timestamp = gmdate('c');
        error_log('[dzn_portal_assignment_skipped] ' . json_encode(array('kind' => 'assignment', 'enrolment_id' => $enrolmentId, 'severity' => 'warning', 'timestamp' => $timestamp, 'exception_class' => get_class($error))));
        do_action('dzn_portal_assignment_skipped', array(
            'kind' => 'assignment',
            'enrolment_id' => $enrolmentId,
            'severity' => 'warning',
            'timestamp' => $timestamp,
            'exception_class' => get_class($error),
        ));
    }

    /**
     * One Student enrolment whose canonical projection cannot be assembled is skipped, not fatal.
     * As with a lesson or assignment skip the event carries correlation fields only: the denial and
     * its reason are already persisted by PortalAccessPolicy, and no message or SQL may leak.
     */
    private static function skippedEnrolment(int $studentId, int $enrolmentId, \Throwable $error): void {
        $timestamp = gmdate('c');
        error_log('[dzn_portal_enrolment_skipped] ' . json_encode(array('kind' => 'enrolment', 'student_id' => $studentId, 'enrolment_id' => $enrolmentId, 'severity' => 'warning', 'timestamp' => $timestamp, 'exception_class' => get_class($error))));
        do_action('dzn_portal_enrolment_skipped', array(
            'kind' => 'enrolment',
            'student_id' => $studentId,
            'enrolment_id' => $enrolmentId,
            'severity' => 'warning',
            'timestamp' => $timestamp,
            'exception_class' => get_class($error),
        ));
    }

    public function student(): array {
        $principal = $this->principals->resolve('student');
        $lessons = $this->lessonsFor('student', (int) $principal['id'], $principal);
        $enrolments = $this->studentEnrolments((int) $principal['id'], $principal);
        $bookingRequests = $this->studentBookingRequests((int) $principal['id']);
        $bookingClasses = (new StudentUpcomingBookingReadService(null, null, $this->principals))->forStudent((int) $principal['id']);
        $readHealth = array('post_intro' => array('state' => 'ok'), 'reschedule_proposals' => array('state' => 'ok'), 'support_group' => array('state' => 'ok'));
        try {
            $postIntro = (new PostIntroStudentReadService())->forStudent((int) $principal['id']);
        } catch (\Throwable $error) {
            // A new workflow surface must never take the whole Student Portal down.
            $readHealth['post_intro'] = self::failedRead('post_intro', $error);
            $postIntro = array();
        }
        try {
            $rescheduleProposals = $this->studentRescheduleProposals((int) $principal['id']);
        } catch (\Throwable $error) {
            // An additive workflow surface must never take down the whole Student Portal.
            $readHealth['reschedule_proposals'] = self::failedRead('reschedule_proposals', $error);
            $rescheduleProposals = array();
        }
        try {
            // The Academy-created class group: an additive contact surface, never a second
            // authority. A failed read keeps the direct support chat available.
            $supportGroup = (new StudentSupportGroupReadService())->forStudent((int) $principal['id']);
        } catch (\Throwable $error) {
            $readHealth['support_group'] = self::failedRead('support_group', $error);
            $supportGroup = StudentSupportGroupReadService::unavailable();
        }
        return array(
            'principal' => (new PortalInternalReadSurface())->principal($principal),
            // The Theme must not substitute the site timezone (or the WordPress
            // display name) for this student's canonical profile facts.
            'profile' => $this->studentProfile((int) $principal['id']),
            'lessons' => $lessons,
            'enrolments' => $enrolments,
            'booking_requests' => $bookingRequests,
            'booking_classes' => $bookingClasses,
            'post_intro' => $postIntro,
            'reschedule_proposals' => $rescheduleProposals,
            'support_group' => $supportGroup,
            'read_health' => $readHealth,
        );
    }

    /** Bounded current-Term progress for the Teacher's visible canonical Lessons. */
    private function attachTeacherTermProgress(array $lessons): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $cache = array();
        foreach ( $lessons as &$lesson ) {
            $termId = (int) ( $lesson['term_id'] ?? 0 );
            if ( $termId < 1 ) { continue; }
            if ( ! isset( $cache[ $termId ] ) ) {
                $row = $wpdb->get_row( $wpdb->prepare(
                    "SELECT COUNT(*) total,SUM(lifecycle_state='completed') completed,SUM(lifecycle_state='cancelled') cancelled
                     FROM {$p}lessons WHERE term_id=%d AND record_model='canonical_term_lesson_v1' AND archived_at IS NULL",
                    $termId
                ) );
                if ( $wpdb->last_error !== '' ) throw new PortalReadFailure();
                $total = (int) ( $row->total ?? 0 );
                $completed = (int) ( $row->completed ?? 0 );
                $cancelled = (int) ( $row->cancelled ?? 0 );
                $termRow = $wpdb->get_row( $wpdb->prepare( "SELECT sequence_number FROM {$p}terms WHERE id=%d", $termId ) );
                if ( $wpdb->last_error !== '' ) throw new PortalReadFailure();
                $cache[ $termId ] = array( 'total' => $total, 'completed' => $completed, 'cancelled' => $cancelled, 'remaining' => max( 0, $total - $completed - $cancelled ), 'sequence' => (int) ( $termRow->sequence_number ?? 0 ), 'replacement' => null );
                // The Student-visible replacement allowance is owned by the Term allocation
                // authority. The Teacher needs the same authoritative balance to avoid showing a
                // static or stale entitlement in the class detail.
                try {
                    $cache[ $termId ]['replacement'] = ( new \Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository() )->termReplacementAllocation( $termId );
                } catch ( \Throwable $error ) {
                    $cache[ $termId ]['replacement'] = null;
                }
            }
            $lesson['term_lesson_total'] = $cache[ $termId ]['total'];
            $lesson['term_lesson_completed'] = $cache[ $termId ]['completed'];
            $lesson['term_lesson_cancelled'] = $cache[ $termId ]['cancelled'];
            $lesson['term_lesson_remaining'] = $cache[ $termId ]['remaining'];
            $lesson['term_sequence'] = $cache[ $termId ]['sequence'];
            if ( is_array( $cache[ $termId ]['replacement'] ) ) {
                $allocation = $cache[ $termId ]['replacement'];
                $lesson['replacement_allowance'] = max( 0, (int) ( $allocation['allowance'] ?? 0 ) );
                $lesson['replacement_used'] = max( 0, (int) ( $allocation['used'] ?? 0 ) );
                $lesson['replacement_pending_allocated'] = max( 0, (int) ( $allocation['pending'] ?? 0 ) );
                $lesson['replacement_available'] = max( 0, (int) ( $allocation['available'] ?? 0 ) );
            }
        }
        unset( $lesson );
        return $lessons;
    }

    /** Pending teacher-initiated reschedule proposals owned by this Student. */
    private function studentRescheduleProposals(int $studentId): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT r.uid proposal_uid,r.proposed_starts_at_utc,r.proposed_ends_at_utc,r.schedule_timezone,r.state,
                    l.uid lesson_uid,l.reference_code lesson_reference,l.course_id,l.lesson_type,
                    v.uid original_schedule_version_uid,v.starts_at_utc original_starts_at_utc,v.ends_at_utc original_ends_at_utc,
                    (SELECT e.reason_code FROM {$p}lesson_reschedule_events e WHERE e.proposal_id=r.id AND e.event_type='proposed' ORDER BY e.id ASC LIMIT 1) proposal_reason,
                    COALESCE(NULLIF(i.name_fa,''),i.name_en,c.name_fa,c.name_en) instrument_name,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),t.persian_name) teacher_name
             FROM {$p}lesson_reschedule_proposals r
             INNER JOIN {$p}lessons l ON l.id=r.lesson_id AND l.archived_at IS NULL
             INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.id=r.schedule_version_id AND v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL
             LEFT JOIN {$p}courses c ON c.id=l.course_id
             LEFT JOIN {$p}instruments i ON i.id=c.instrument_id
             LEFT JOIN {$p}teachers t ON t.id=r.teacher_id AND t.archived_at IS NULL
             WHERE r.student_id=%d AND ".\Delnavazan\Platform\Core\Application\LessonRescheduleService::actionablePendingSqlCondition('r',$p.'canonical_lesson_schedule_versions')."
             ORDER BY r.proposed_starts_at_utc,r.id LIMIT 20",
            $studentId
        ) );
        if ( $wpdb->last_error !== '' ) throw new PortalReadFailure();
        $result = array();
        foreach ( (array) $rows as $row ) {
            $result[] = array(
                'version' => 'student_reschedule_proposal_v1',
                'proposal_uid' => (string) $row->proposal_uid,
                'lesson_uid' => (string) $row->lesson_uid,
                'lesson_reference' => (string) $row->lesson_reference,
                'instrument_name' => (string) $row->instrument_name,
                'teacher_name' => (string) $row->teacher_name,
                'kind' => (string) ($row->proposal_reason ?? '') === 'teacher_replacement_proposed' ? 'replacement' : 'reschedule',
                'original_starts_at_utc' => (string) $row->original_starts_at_utc,
                'original_ends_at_utc' => (string) $row->original_ends_at_utc,
                'starts_at_utc' => (string) $row->proposed_starts_at_utc,
                'ends_at_utc' => (string) $row->proposed_ends_at_utc,
                'schedule_timezone' => (string) $row->schedule_timezone,
                'state' => (string) $row->state,
            );
        }
        return $result;
    }

    /** A deliberately small, self-owned profile projection for portal presentation. */
    private function studentProfile(int $studentId): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT display_name,email,phone,whatsapp_phone,country_code,city,timezone,locale,calendar_preference
             FROM {$p}students
             WHERE id=%d AND status='active' AND archived_at IS NULL",
            $studentId
        ), ARRAY_A);
        if ($wpdb->last_error !== '') throw new PortalReadFailure();
        if (!is_array($row)) throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        return array(
            'full_name' => (string) ($row['display_name'] ?? ''),
            'email' => (string) ($row['email'] ?? ''),
            'mobile' => (string) ($row['phone'] ?? ''),
            'whatsapp_phone' => (string) ($row['whatsapp_phone'] ?? ''),
            'country_code' => (string) ($row['country_code'] ?? ''),
            'city' => (string) ($row['city'] ?? ''),
            'timezone' => (string) ($row['timezone'] ?? ''),
            'locale' => (string) ($row['locale'] ?? ''),
            'calendar_preference' => (string) ($row['calendar_preference'] ?? ''),
        );
    }

    /** Pending introductory requests are scoped by both the canonical Student and its resolution event. */
    private function studentBookingRequests(int $studentId): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $requests = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT r.id,r.uid,r.reference_code,r.lifecycle_status,r.resolution_state,r.created_at,i.name_fa instrument_name_fa,i.name_en instrument_name_en,c.name_fa course_name_fa,c.name_en course_name_en,
                    conf.state confirmation_state,intro.uid intro_uid,intro.reference_code intro_reference,intro.state intro_state,intro.amount_minor intro_amount_minor,intro.currency intro_currency,intro.failure_reason_code intro_failure_reason_code,intro.payment_due_at intro_payment_due_at
             FROM {$p}booking_requests r
             INNER JOIN {$p}booking_request_identity_resolution_events e ON e.id=r.current_identity_resolution_id AND e.booking_request_id=r.id AND e.student_id=r.student_id AND e.outcome='resolved'
             INNER JOIN {$p}instruments i ON i.id=r.requested_instrument_id
             LEFT JOIN {$p}courses c ON c.id=r.selected_intro_course_id
             LEFT JOIN {$p}booking_request_confirmations conf ON conf.id=(SELECT MAX(recent_confirmation.id) FROM {$p}booking_request_confirmations recent_confirmation WHERE recent_confirmation.booking_request_id=r.id)
             LEFT JOIN {$p}intro_payment_obligations intro ON intro.booking_request_id=r.id
             WHERE r.student_id=%d AND r.lifecycle_status='submitted' AND r.privacy_erased_at IS NULL
             ORDER BY r.id DESC LIMIT %d",
            $studentId,
            self::LIMIT
        ) );
        self::assertDbRead();
        $result = array();
        foreach ( $requests as $request ) {
            $times = (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT local_date,local_start_time,timezone FROM {$p}booking_request_requested_times WHERE booking_request_id=%d ORDER BY sequence_number ASC LIMIT 3",
                (int) $request->id
            ), ARRAY_A );
            self::assertDbRead();
            $introPayment = null;
            if ( (string) ( $request->intro_uid ?? '' ) !== '' ) {
                $introPayment = array(
                    'obligation_uid' => (string) $request->intro_uid,
                    'reference' => (string) $request->intro_reference,
                    'state' => (string) $request->intro_state,
                    'amount_minor' => (int) $request->intro_amount_minor,
                    'currency' => (string) $request->intro_currency,
                    'failure_reason_code' => $request->intro_failure_reason_code === null ? null : (string) $request->intro_failure_reason_code,
                    'payment_due_at' => $request->intro_payment_due_at === null ? null : (string) $request->intro_payment_due_at,
                    'payment_required' => (string) $request->confirmation_state === 'awaiting_payment' && (string) $request->intro_state === 'pending',
                );
            }
            $result[] = array(
                'version' => 'student_booking_request_v1',
                'uid' => (string) $request->uid,
                'reference' => (string) $request->reference_code,
                'lifecycle_status' => (string) $request->lifecycle_status,
                'resolution_state' => (string) $request->resolution_state,
                'confirmation_state' => $request->confirmation_state === null ? null : (string) $request->confirmation_state,
                'intro_payment' => $introPayment,
                'instrument' => (string) ( $request->instrument_name_fa ?: $request->instrument_name_en ),
                'course' => (string) ( $request->course_name_fa ?: $request->course_name_en ),
                'requested_times' => array_map( static fn( array $time ): array => array( 'local_date' => (string) $time['local_date'], 'local_start_time' => substr( (string) $time['local_start_time'], 0, 5 ), 'timezone' => (string) $time['timezone'] ), $times ),
                'created_at' => (string) $request->created_at,
            );
        }
        return $result;
    }

    public function teacher(?string $fromUtc = null, ?string $toUtc = null): array {
        $principal = $this->principals->resolve('teacher');
        if ( ! ( new \Delnavazan\Platform\Core\Infrastructure\Repository\PrincipalInvitationRepository() )->hasActiveTeacherAuthority( (int) $this->principals->wordpressUserId(), (int) $principal['id'] ) ) throw new \InvalidArgumentException( 'teacher_onboarding_required' );
        $lessons = $this->lessonsFor('teacher', (int) $principal['id'], $principal, $fromUtc, $toUtc);
        $lessons = $this->attachTeacherTermProgress($lessons);
        $assignments = $this->teacherAssignments((int) $principal['id'], $principal);
        $bookingClasses = (new TeacherUpcomingBookingReadService(null, null, $this->principals))->forTeacher((int) $principal['id'], $fromUtc, $toUtc);
        $bookingProvisioning = (new TeacherBookingProvisioningReadService(null, $this->principals))->forTeacher((int) $principal['id']);
        return array(
            'principal' => (new PortalInternalReadSurface())->principal($principal),
            'lessons' => $lessons,
            'assignments' => $assignments,
            'booking_classes' => $bookingClasses,
            'booking_provisioning' => $bookingProvisioning,
            'god_mode_test_classes' => (new \Delnavazan\Platform\Core\Application\GodMode\GodModeTeacherReadService())->forTeacher((int) $principal['id'], (int) $this->principals->wordpressUserId()),
        );
    }

    private function lessonsFor(string $kind, int $principalId, array $principal, ?string $fromUtc = null, ?string $toUtc = null): array {
        global $wpdb;
        $column = $kind === 'teacher' ? 'teacher_id' : 'student_id';
        $table = $wpdb->prefix . 'dzn_lessons';
        $schedules = $wpdb->prefix . 'dzn_canonical_lesson_schedule_versions';
        $legacySchedules = $wpdb->prefix . 'dzn_lesson_schedule_versions';
        // A canonical Lesson becomes portal-visible when its occurrence is scheduled. An
        // authorised but unscheduled Lesson has no date/time to present and must not make the
        // whole portal read fail closed; the canonical schedule read still validates every row
        // that is selected. A supplied local-day window is applied in SQL so the portal only
        // materialises bounded current occurrences, not a lifetime history.
        // Teacher schedule reads may provide only a lower bound so the portal can show the full
        // future schedule without imposing an arbitrary time or row cap. Student reads remain
        // bounded by the existing caller contract.
        $window = null !== $fromUtc;
        $direction = $window ? 'ASC' : 'DESC';
        $where = $window ? ' AND v.starts_at_utc>=%s' . ( null !== $toUtc ? ' AND v.starts_at_utc<%s' : '' ) : '';
        // Canonical Lessons keep the authoritative Teacher on the applicable schedule
        // version; older rows may also carry it directly on lessons.teacher_id. Query both
        // representations so newly provisioned future classes remain visible to Teachers.
        $ownerWhere = $kind === 'teacher'
            ? '(l.teacher_id=%d OR v.teacher_id=%d)'
            : 'l.student_id=%d';
        $canonicalArgs = $kind === 'teacher' ? array($principalId, $principalId) : array($principalId);
        if ($window) { $canonicalArgs[] = $fromUtc; if ( null !== $toUtc ) $canonicalArgs[] = $toUtc; }
        if ( $kind !== 'teacher' || ! $window ) $canonicalArgs[] = self::LIMIT;
        $canonicalLimit = ( $kind === 'teacher' && $window ) ? '' : ' LIMIT %d';
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT l.id FROM {$table} l INNER JOIN {$schedules} v ON v.lesson_id=l.id AND v.applicable_slot=1 WHERE {$ownerWhere} AND l.record_model='canonical_term_lesson_v1'{$where} ORDER BY v.starts_at_utc {$direction},l.id {$direction}{$canonicalLimit}",
                ...$canonicalArgs
            )
        );
        self::assertDbRead();
        $rows = array();
        foreach ((array) $ids as $id) {
            try {
                $rows[] = PortalAccessPolicy::assertObject(
                    $kind === 'teacher' ? 'teacher_portal' : 'student_portal',
                    'lesson',
                    (int) $id,
                    $principal,
                    null,
                    $this->principals,
                    $kind === 'teacher'
                );
            } catch (\InvalidArgumentException $error) {
                // A single canonical lesson that fails its per-row ownership/integrity re-proof
                // is a data anomaly, not a portal outage: skip it and record it so the remaining
                // classes still render. A genuine SELECT failure is still surfaced by
                // assertDbRead() and must never be normalised into an apparently empty list.
                self::assertDbRead();
                self::skippedLesson($kind, (int) $id, $error);
            }
        }
        // Older staff-entered classes are a separate, read-only compatibility projection. They
        // must have the exact current legacy schedule pointer and never acquire canonical portal
        // capabilities (join/absence) merely by becoming visible.
        $legacyArgs = array($principalId);
        if ($window) { $legacyArgs[] = $fromUtc; if ( null !== $toUtc ) $legacyArgs[] = $toUtc; }
        if ( $kind !== 'teacher' || ! $window ) $legacyArgs[] = self::LIMIT;
        $legacyIds = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT l.id FROM {$table} l INNER JOIN {$legacySchedules} v ON v.id=l.current_schedule_version_id AND v.lesson_id=l.id AND v.superseded_at IS NULL WHERE l.{$column}=%d AND l.record_model='legacy_phase1' AND l.status IN ('scheduled','completed') AND l.archived_at IS NULL{$where} ORDER BY v.starts_at_utc {$direction},l.id {$direction}{$canonicalLimit}",
                ...$legacyArgs
            )
        );
        self::assertDbRead();
        foreach ((array) $legacyIds as $id) {
            try {
                $rows[] = $this->legacyLessonFor($kind, (int) $id, $principalId);
            } catch (\InvalidArgumentException $error) {
                // An imported legacy class that fails its read-only projection is a data anomaly,
                // not a portal outage. As with a canonical lesson, skip only that row and keep the
                // rest of the schedule visible; a genuine SELECT failure still surfaces below.
                self::assertDbRead();
                self::skippedLesson($kind, (int) $id, $error);
            }
        }
        usort($rows, static fn(array $a, array $b): int => strcmp((string) $a['starts_at_utc'], (string) $b['starts_at_utc']));
        return $rows;
    }

    /** A legacy class is visible only to its exact canonical portal principal and is read-only. */
    private function legacyLessonFor(string $kind, int $lessonId, int $principalId): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $column = $kind === 'teacher' ? 'teacher_id' : 'student_id';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT l.id,l.uid,l.reference_code,l.lesson_type,l.status,l.student_id,l.teacher_id,l.booking_request_id,v.id schedule_id,v.starts_at_utc,v.ends_at_utc,v.schedule_timezone,c.reference_code course_reference,c.name_fa course_name_fa,c.name_en course_name_en,s.reference_code student_reference,s.display_name student_name,intro.outcome intro_outcome FROM {$p}lessons l INNER JOIN {$p}lesson_schedule_versions v ON v.id=l.current_schedule_version_id AND v.lesson_id=l.id AND v.superseded_at IS NULL LEFT JOIN {$p}courses c ON c.id=l.course_id LEFT JOIN {$p}students s ON s.id=l.student_id LEFT JOIN {$p}booking_request_intro_outcomes intro ON intro.booking_request_id=l.booking_request_id WHERE l.id=%d AND l.{$column}=%d AND l.record_model='legacy_phase1' AND l.status IN ('scheduled','completed') AND l.archived_at IS NULL",
            $lessonId,
            $principalId
        ));
        if ($wpdb->last_error !== '') throw new PortalReadFailure();
        if (!$row) throw new \InvalidArgumentException('portal_object_not_portal_visible');
        if ((int) $row->id < 1 || (int) $row->schedule_id < 1 || trim((string) $row->starts_at_utc) === '' || trim((string) $row->ends_at_utc) === '' || trim((string) $row->schedule_timezone) === '') throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        $introDelivered = IntroLessonOutcomeProjection::isDelivered(
            'legacy_phase1',
            (string) $row->lesson_type,
            (int) ($row->booking_request_id ?? 0),
            (string) ($row->intro_outcome ?? '')
        );
        return array(
            'version' => 'portal_lesson_v1',
            'lesson_uid' => trim((string) $row->uid) ?: 'legacy-' . (int) $row->id,
            'reference_code' => trim((string) $row->reference_code) ?: 'Class #' . (int) $row->id,
            'lesson_kind' => (string) $row->lesson_type,
            // Do not present a legacy class as canonical-authorised: no absence or public
            // capability action may be created from this compatibility projection.
            'lifecycle_state' => (string) $row->status === 'completed' ? 'completed' : 'scheduled',
            'enrolment_uid' => '',
            'course_reference' => trim((string) $row->course_reference) ?: 'Course',
            'course_name' => trim((string) ($row->course_name_fa ?: $row->course_name_en)) ?: (trim((string) $row->course_reference) ?: 'Course'),
            'term_reference' => '',
            'starts_at_utc' => (string) $row->starts_at_utc,
            'ends_at_utc' => (string) $row->ends_at_utc,
            'schedule_timezone' => (string) $row->schedule_timezone,
            'schedule_version_uid' => 'legacy-schedule-' . (int) $row->schedule_id,
            'delivery_state_summary' => $introDelivered ? 'delivered' : ((string) $row->status === 'completed' ? 'completed' : 'not_recorded'),
            'attendance_state_summary' => $introDelivered ? IntroLessonOutcomeProjection::SETTLED : 'not_recorded',
            'join_available' => false,
            'join_refusal_reason' => 'legacy_class_read_only',
            'absence_available' => false,
            'absence_refusal_reason' => 'legacy_class_read_only',
            'assignment_state' => $kind === 'teacher' ? 'legacy_read_only' : null,
            'student_display_reference' => $kind === 'teacher' ? (trim((string) $row->student_reference) ?: 'Student') : null,
            // A legacy introduction belongs to a Student, not to a reference code: name that
            // Student exactly as the canonical read does so the Teacher never sees `DZN-STU-…`
            // where every other class shows a person.
            'student_name' => $kind === 'teacher' ? trim((string) ($row->student_name ?? '')) : '',
        );
    }

    private function studentEnrolments(int $studentId, array $principal): array {
        global $wpdb;
        $table = $wpdb->prefix . 'dzn_enrolments';
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT id FROM {$table} WHERE student_id=%d AND archived_at IS NULL ORDER BY id DESC LIMIT %d",
                $studentId,
                self::LIMIT
            )
        );
        self::assertDbRead();
        $rows = array();
        foreach ((array) $ids as $id) {
            try {
                $model = (string) $wpdb->get_var($wpdb->prepare("SELECT record_model FROM {$table} WHERE id=%d", (int) $id));
                self::assertDbRead();
                if ($model === 'legacy_phase1') {
                    $rows[] = $this->legacyEnrolmentFor($studentId, (int) $id);
                    continue;
                }
                $rows[] = PortalAccessPolicy::assertObject('student_portal', 'enrolment', (int) $id, $principal, null, $this->principals);
            } catch (\InvalidArgumentException $error) {
                // A single unprojectable enrolment must not blank the Student portal. Skip it and
                // name it in the skip event; a genuine SELECT failure is still re-checked below
                // and surfaced rather than normalised into an apparently empty list.
                self::assertDbRead();
                self::skippedEnrolment($studentId, (int) $id, $error);
            }
        }
        return $rows;
    }

    /**
     * Read-only projection for an imported Enrolment. Historical records are not
     * canonical aggregates, but failing the whole portal because one exists is
     * worse than showing a clearly marked legacy, non-actionable card.
     */
    private function legacyEnrolmentFor(int $studentId, int $enrolmentId): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT e.*,c.reference_code course_reference,c.name_fa course_name_fa,c.name_en course_name_en,
                    t.display_name teacher_name,t.reference_code teacher_reference,
                    s.display_name student_name,s.reference_code student_reference,
                    i.name_fa instrument_name_fa,i.name_en instrument_name_en
             FROM {$p}enrolments e
             INNER JOIN {$p}students s ON s.id=e.student_id
             LEFT JOIN {$p}courses c ON c.id=e.course_id
             LEFT JOIN {$p}teachers t ON t.id=e.teacher_id
             LEFT JOIN {$p}instruments i ON i.id=c.instrument_id
             WHERE e.id=%d AND e.student_id=%d AND e.archived_at IS NULL LIMIT 1",
            $enrolmentId,
            $studentId
        ));
        if ($wpdb->last_error !== '') throw new PortalReadFailure();
        if (!$row) throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
        $instrumentName = trim((string) ($row->instrument_name_fa ?? ''));
        if ($instrumentName === '') $instrumentName = trim((string) ($row->instrument_name_en ?? ''));
        $courseName = trim((string) ($row->course_name_fa ?? ''));
        if ($courseName === '') $courseName = trim((string) ($row->course_name_en ?? ''));
        return array(
            'assignment_uid' => '',
            'enrolment_uid' => (string) $row->uid,
            'course_reference' => (string) ($row->course_reference ?? ''),
            'course_name' => $courseName,
            'instrument_name' => $instrumentName,
            'teacher_name' => trim((string) ($row->teacher_name ?? '')),
            'student_name' => trim((string) ($row->student_name ?? '')),
            'term_reference' => '',
            'term_sequence' => 0,
            'assignment_state' => 'legacy_read_only',
            'accepted_at' => null,
            'student_display_reference' => (string) ($row->student_reference ?? ''),
            'enrolment_reference' => (string) ($row->reference_code ?? ''),
            'lifecycle_state' => 'current',
            'assigned_teacher_display_reference' => (string) ($row->teacher_reference ?? ''),
            'schedule_summary' => array('frequency_per_week' => 0, 'timezone' => ''),
            'fulfilment_state' => 'legacy_read_only',
            'payment_verified' => null,
            'provisioning_message_code' => '',
            'term_state' => 'legacy_read_only',
            'replacement_allowance' => 0,
            'replacement_used' => 0,
            'replacement_pending_allocated' => 0,
            'replacement_allocated_total' => 0,
            'replacement_available' => 0,
            'replacement_remaining' => 0,
            'replacement_lessons' => array(),
            'legacy_read_only' => true,
        );
    }

    private function teacherAssignments(int $teacherId, array $principal): array {
        global $wpdb;
        $table = $wpdb->prefix . 'dzn_teacher_assignments';
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT enrolment_id FROM {$table} WHERE teacher_id=%d AND applicable_slot=1 ORDER BY id DESC LIMIT %d",
                $teacherId,
                self::LIMIT
            )
        );
        self::assertDbRead();
        $rows = array();
        foreach ((array) $ids as $enrolmentId) {
            try {
                $rows[] = PortalAccessPolicy::assertObject('teacher_portal', 'assignment', (int) $enrolmentId, $principal, null, $this->principals, true);
            } catch (\InvalidArgumentException $error) {
                // A current assignment whose canonical projection is incomplete (for example an
                // enrolment that is converted but not yet funded, so it has no applicable Term)
                // is a data-readiness anomaly, not a Teacher portal outage: skip that row and keep
                // the rest of the Teacher workspace reachable. A genuine SELECT failure is still
                // surfaced by assertDbRead() and must never look like an empty assignment list.
                self::assertDbRead();
                self::skippedAssignment((int) $enrolmentId, $error);
            }
        }
        return $rows;
    }
}
