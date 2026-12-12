<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Read-only aggregate snapshot for the Academy dashboard shell.
 *
 * This is deliberately separate from the capped Academy tab ledger: that read limits
 * before classification and drops converted rows, so its counts describe a page, not
 * the population. Every figure here is an aggregate over the authoritative tables,
 * with the same predicates the lifecycle services use. A failed read returns null and
 * a degraded read_health entry, never a false zero.
 *
 * The all-time conversion rate is the owner-approved distinct-intro formula:
 * denominator = delivered introductory outcomes with authoritative attendance
 * evidence (never automatic completion, never a rebooked or rescheduled-away
 * superseded occurrence); numerator = those intros whose post-intro preparation
 * recorded a received/activated payment and whose linked canonical enrolment
 * belongs to the same introduction. It is not the date-cohort conversion report,
 * which stays separate.
 */
final class AcademySnapshotReadService {
    public const TEACHER_ZONE = 'Asia/Tehran';
    public const EXPECTED_ACADEMY_ZONE = 'Australia/Brisbane';

    private const INTRO_CAPABILITIES = array(
        'dzn_view_booking_requests',
        'dzn_manage_booking_request_coordination',
    );

    private const TERM_CAPABILITIES = array(
        'dzn_manage_enrolments',
        'dzn_manage_terms',
        'dzn_manage_canonical_terms',
        'dzn_manage_canonical_lessons',
        'dzn_manage_canonical_lesson_schedules',
        'dzn_use_enrolment_desk',
    );

    private const ACTIVE_PREPARATION_STATES = array(
        'prepared', 'checkout_pending', 'payment_received', 'pending', 'preparing', 'exception',
    );

    private const CONFIRMATION_STATES = array(
        'confirmed', 'awaiting_payment', 'pending_projection', 'retryable', 'failed', 'awaiting_conference',
    );

    public static function canReadIntros(): bool {
        return self::canAny(self::INTRO_CAPABILITIES);
    }

    public static function canReadTerms(): bool {
        return self::canAny(self::TERM_CAPABILITIES);
    }

    /**
     * The two clocks and the policy warning the shell renders. Academy first, Teacher
     * second. Zones stay IANA identifiers; no fixed offset is ever composed here.
     *
     * @return array{academy:array<string,mixed>,teacher:array<string,mixed>,warning:string}
     */
    public static function clockCards(?\DateTimeImmutable $now = null): array {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $academyZone = AcademyClock::identifier();
        $recorded = AcademyClock::recorded();
        $warning = '';
        if (!$recorded) {
            $warning = 'The saved Academy timezone policy is missing or invalid, so the Academy clock uses the site timezone ('
                . $academyZone . '). Set the Academy timezone in Booking availability.';
        } elseif ($academyZone !== self::EXPECTED_ACADEMY_ZONE) {
            $warning = 'The saved Academy timezone is ' . $academyZone . ', not ' . self::EXPECTED_ACADEMY_ZONE
                . '. The shell and renewal boundaries follow the saved policy.';
        }
        return array(
            'academy' => self::clockCard($now, $academyZone, 'academy', 'Academy time', $recorded),
            'teacher' => self::clockCard($now, self::TEACHER_ZONE, 'teacher', 'Teacher time', true),
            'warning' => $warning,
        );
    }

    /**
     * @return array{key:string,label:string,zone:string,datetime:string,date:string,time:string,recorded:bool,is_brisbane:bool}
     */
    public static function clockCard(\DateTimeImmutable $now, string $zone, string $key, string $label, bool $recorded): array {
        try {
            $timezone = new \DateTimeZone($zone);
            $effective = $zone;
        } catch (\Throwable) {
            $timezone = new \DateTimeZone('UTC');
            $effective = 'UTC';
        }
        $local = $now->setTimezone($timezone);
        return array(
            'key' => $key,
            'label' => $label,
            'zone' => $effective,
            'datetime' => $local->format(\DATE_ATOM),
            'date' => $local->format('D, j M Y'),
            'time' => $local->format('H:i:s'),
            'recorded' => $recorded,
            'is_brisbane' => $effective === self::EXPECTED_ACADEMY_ZONE,
        );
    }

    /**
     * The Brisbane local-day boundaries that every "Today" and "Next 7 days" figure
     * uses. DateTimeZone handles the local calendar, so no fixed offset can drift.
     *
     * @return array{start_utc:string,end_utc:string,next7_end_utc:string,local_date:string}
     */
    public static function dayBounds(\DateTimeImmutable $now, \DateTimeZone $zone): array {
        $utc = new \DateTimeZone('UTC');
        $start = $now->setTimezone($zone)->setTime(0, 0, 0);
        $end = $start->modify('+1 day');
        $next7End = $end->modify('+7 days');
        return array(
            'start_utc' => $start->setTimezone($utc)->format('Y-m-d H:i:s'),
            'end_utc' => $end->setTimezone($utc)->format('Y-m-d H:i:s'),
            'next7_end_utc' => $next7End->setTimezone($utc)->format('Y-m-d H:i:s'),
            'local_date' => $start->format('Y-m-d'),
        );
    }

    /**
     * Owner-approved renewal labels for active Terms, in whole Brisbane local days.
     * 8–28 = almost ending, 0–7 while not ended = ending, after the end = closed.
     * Mutually exclusive; more than 28 days carries no label.
     *
     * @return array{key:string,label:string,visible:bool}
     */
    public static function renewalLabelForDays(int $days): array {
        if ($days < 0) return array('key' => 'closed', 'label' => 'Closed / overdue', 'visible' => false);
        if ($days <= 7) return array('key' => 'ending', 'label' => 'Ending · needs renewal', 'visible' => true);
        if ($days <= 28) return array('key' => 'almost_ending', 'label' => 'Almost ending', 'visible' => true);
        return array('key' => 'none', 'label' => '', 'visible' => false);
    }

    /**
     * @return array{key:string,label:string,visible:bool,days:?int}
     */
    public static function renewalState(string $endsAtUtc, \DateTimeImmutable $now, ?\DateTimeZone $zone = null): array {
        try {
            $zone ??= AcademyClock::timezone();
            $end = new \DateTimeImmutable($endsAtUtc, new \DateTimeZone('UTC'));
            $today = $now->setTimezone($zone)->setTime(0, 0, 0);
            $endDay = $end->setTimezone($zone)->setTime(0, 0, 0);
            $days = (int) $today->diff($endDay)->format('%r%a');
            // The instant decides closure. A Term ending later today is still open;
            // at or after its exact end it is closed even before local midnight.
            if ($now >= $end) {
                return array('key' => 'closed', 'label' => 'Closed / overdue', 'visible' => false, 'days' => $days);
            }
        } catch (\Throwable) {
            return array('key' => 'none', 'label' => '', 'visible' => false, 'days' => null);
        }
        return self::renewalLabelForDays($days) + array('days' => $days);
    }

    /**
     * Delivered is attendance evidence; automatic completion alone is not, and an
     * administrative completion starts the payment workflow rather than attendance.
     * It qualifies only when the caller has found independent attendance evidence.
     */
    public static function conversionEligibleOutcome(string $outcome, string $source, bool $independentAttendance = false): bool {
        $source = trim($source);
        if ($outcome !== 'delivered' || $source === '' || $source === 'automatic_completion') return false;
        return $source !== 'administrator_completion' || $independentAttendance;
    }

    /**
     * @return array{available:bool,value:?int,label:string}
     */
    public static function conversionPercentage(?int $numerator, ?int $denominator): array {
        $available = $numerator !== null && $denominator !== null && $denominator > 0;
        if (!$available) return array('available' => false, 'value' => null, 'label' => 'Unavailable');
        $value = (int) round(min(100, max(0, ($numerator / $denominator) * 100)));
        return array('available' => true, 'value' => $value, 'label' => $value . '%');
    }

    /**
     * The exact keys the shell renders. Null means "not read" or "read failed"; the
     * view renders Unavailable rather than 0.
     *
     * @param array<string,mixed> $clocks
     * @return array<string,mixed>
     */
    public static function emptySnapshot(array $clocks = array()): array {
        return array(
            'generated_at_utc' => gmdate('Y-m-d H:i:s'),
            'clocks' => $clocks,
            'intros' => array(
                'active' => null,
                'coordination' => null,
                'today' => null,
                'completed' => null,
                'enrolled' => null,
                'not_converted' => null,
                'conversion' => array(
                    'numerator' => null,
                    'denominator' => null,
                    'percentage' => null,
                    'available' => false,
                    'label' => 'Unavailable',
                ),
            ),
            'terms' => array(
                'active' => null,
                'scheduled_today' => null,
                'scheduled_next_7' => null,
                'ending' => null,
                'almost_ending' => null,
                'closed_overdue' => null,
            ),
            'read_health' => array(
                'status' => 'ok',
                'sources' => array('intros' => 'ok', 'terms' => 'ok'),
                'errors' => array(),
            ),
        );
    }

    /**
     * @return array<string,mixed>
     */
    public function snapshot(?\DateTimeImmutable $now = null): array {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $snapshot = self::emptySnapshot(self::clockCards($now));

        if (self::canReadIntros()) {
            try {
                $snapshot['intros'] = $this->introMetrics($now);
            } catch (\Throwable $error) {
                $snapshot['read_health']['sources']['intros'] = 'unavailable';
                $snapshot['read_health']['errors']['intros'] = 'read_failed';
                self::logFailure('intros', $error);
            }
        } else {
            $snapshot['read_health']['sources']['intros'] = 'restricted';
        }

        if (self::canReadTerms()) {
            try {
                $snapshot['terms'] = $this->termMetrics($now);
            } catch (\Throwable $error) {
                $snapshot['read_health']['sources']['terms'] = 'unavailable';
                $snapshot['read_health']['errors']['terms'] = 'read_failed';
                self::logFailure('terms', $error);
            }
        } else {
            $snapshot['read_health']['sources']['terms'] = 'restricted';
        }

        $sources = array_values($snapshot['read_health']['sources']);
        if (in_array('unavailable', $sources, true)) {
            $snapshot['read_health']['status'] = 'degraded';
        } elseif (in_array('restricted', $sources, true)) {
            $snapshot['read_health']['status'] = 'restricted';
        }
        return $snapshot;
    }

    /**
     * @return array<string,mixed>
     */
    private function introMetrics(\DateTimeImmutable $now): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $nowUtc = $now->format('Y-m-d H:i:s');
        $bounds = self::dayBounds($now, AcademyClock::timezone());

        $coordination = $this->scalar(
            "SELECT COUNT(*) FROM {$p}booking_requests r
              WHERE r.privacy_erased_at IS NULL
                AND r.lifecycle_status='submitted' AND r.resolution_state='unresolved'
                AND NOT EXISTS (SELECT 1 FROM {$p}booking_request_confirmations ac WHERE ac.booking_request_id=r.id)
                AND (
                    EXISTS (SELECT 1 FROM {$p}booking_allocation_offers po
                             WHERE po.booking_request_id=r.id AND po.state='pending' AND po.active_slot=1)
                    OR (EXISTS (SELECT 1 FROM {$p}coordination_cases cc WHERE cc.booking_request_id=r.id)
                        AND r.student_id IS NOT NULL
                        AND NOT EXISTS (SELECT 1 FROM {$p}accepted_service_arrangements asa WHERE asa.booking_request_id=r.id))
                )"
        );
        $confirmed = $this->scalar(
            "SELECT COUNT(*) FROM {$p}booking_requests r
             INNER JOIN {$p}booking_request_confirmations c
                     ON c.id=(SELECT MAX(c2.id) FROM {$p}booking_request_confirmations c2
                               WHERE c2.booking_request_id=r.id)
              WHERE r.privacy_erased_at IS NULL
                AND " . $this->liveIntroRequestSql('r') . "
                AND c.state IN ('confirmed','awaiting_payment','pending_projection','retryable','failed','awaiting_conference')
                AND c.ends_at_utc>=%s
                AND NOT EXISTS (SELECT 1 FROM {$p}booking_request_intro_outcomes o
                                 WHERE o.booking_request_id=r.id AND o.outcome='delivered')
                AND " . $this->convertedEnrolmentExists('r'),
            array($nowUtc)
        );
        $today = $this->scalar(
            "SELECT COUNT(*) FROM {$p}booking_requests r
             INNER JOIN {$p}booking_request_confirmations c
                     ON c.id=(SELECT MAX(c2.id) FROM {$p}booking_request_confirmations c2
                               WHERE c2.booking_request_id=r.id)
              WHERE r.privacy_erased_at IS NULL
                AND " . $this->liveIntroRequestSql('r') . "
                AND c.state IN ('confirmed','awaiting_payment','pending_projection','retryable','failed','awaiting_conference')
                AND c.starts_at_utc>=%s AND c.starts_at_utc<%s",
            array($bounds['start_utc'], $bounds['end_utc'])
        );
        $completed = $this->scalar(
            "SELECT COUNT(DISTINCT r.id) FROM {$p}booking_request_intro_outcomes o
             INNER JOIN {$p}booking_requests r ON r.id=o.booking_request_id
             INNER JOIN {$p}post_intro_preparations p ON p.booking_request_id=o.booking_request_id
             INNER JOIN {$p}booking_request_confirmations c ON c.id=o.confirmation_id
             LEFT JOIN {$p}canonical_continuation_cases cc ON cc.id=p.continuation_case_id
             LEFT JOIN {$p}canonical_continuation_reservations cr
                    ON cr.id=(SELECT MAX(cr2.id) FROM {$p}canonical_continuation_reservations cr2
                               WHERE cr2.continuation_case_id=cc.id)
              WHERE r.privacy_erased_at IS NULL
                AND o.outcome='delivered'
                AND p.state IN ('prepared','checkout_pending','payment_received','pending','preparing','exception')
                AND COALESCE(cc.current_decision,'')<>'not_continuing'
                AND COALESCE(cr.expires_at, DATE_ADD(c.ends_at_utc, INTERVAL " . CanonicalContinuationRule::HOLD_DAYS . " DAY)) > %s
                AND " . $this->convertedEnrolmentExists('r'),
            array($nowUtc)
        );
        // The denominator is every delivered, attended intro with authoritative
        // non-automatic evidence. It deliberately does not require a preparation row:
        // an attended intro whose continuation row was never created is still attended.
        // An intro linked only to a legacy Enrolment is excluded unless it also carries
        // the canonical payment + same-intro enrolment lineage.
        $denominator = $this->scalar(
            "SELECT COUNT(DISTINCT r.id) FROM {$p}booking_request_intro_outcomes o
             INNER JOIN {$p}booking_requests r ON r.id=o.booking_request_id
              WHERE r.privacy_erased_at IS NULL
                AND o.outcome='delivered'
                AND o.source<>'' AND o.source<>'automatic_completion'
                AND (o.source<>'administrator_completion' OR " . $this->independentIntroAttendanceExists('o') . ")
                AND NOT " . $this->closedIntroOccurrenceExists('o') . "
                AND (
                    NOT (" . $this->legacyEnrolmentLinkExists('o') . ")
                    OR " . $this->canonicalPaidEnrolmentExists('o') . "
                )
                AND " . $this->supersededOccurrenceExists('o')
        );
        $numerator = $this->scalar(
            "SELECT COUNT(DISTINCT r.id) FROM {$p}booking_request_intro_outcomes o
             INNER JOIN {$p}booking_requests r ON r.id=o.booking_request_id
              WHERE r.privacy_erased_at IS NULL
                AND o.outcome='delivered'
                AND o.source<>'' AND o.source<>'automatic_completion'
                AND (o.source<>'administrator_completion' OR " . $this->independentIntroAttendanceExists('o') . ")
                AND NOT " . $this->closedIntroOccurrenceExists('o') . "
                AND " . $this->canonicalPaidEnrolmentExists('o') . "
                AND " . $this->supersededOccurrenceExists('o')
        );
        // Enrolled is the commercial count, not the conversion numerator: a paid
        // introduction whose delivered outcome came only from automatic completion is a
        // real enrolment, but it never becomes attendance evidence for the rate.
        $enrolled = $this->scalar(
            "SELECT COUNT(DISTINCT r.id) FROM {$p}booking_request_intro_outcomes o
             INNER JOIN {$p}booking_requests r ON r.id=o.booking_request_id
              WHERE r.privacy_erased_at IS NULL
                AND o.outcome='delivered'
                AND " . $this->canonicalPaidEnrolmentExists('o')
        );

        $rate = self::conversionPercentage($numerator, $denominator);
        return array(
            'active' => $coordination + $confirmed,
            'coordination' => $coordination,
            'today' => $today,
            'completed' => $completed,
            'enrolled' => $enrolled,
            // Not converted is the attended cohort minus the attendance-evidenced
            // conversion numerator, so it can never go negative. Enrolled is the
            // broader commercial count shown beside it.
            'not_converted' => max(0, $denominator - $numerator),
            'conversion' => array(
                'numerator' => $numerator,
                'denominator' => $denominator,
                'percentage' => $rate['value'],
                'available' => $rate['available'],
                'label' => $rate['label'],
            ),
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function termMetrics(\DateTimeImmutable $now): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $zone = AcademyClock::timezone();
        $terms = $this->rows(
            "SELECT t.id,t.ends_at,
                    COALESCE(t.ends_at,(
                        SELECT MAX(csv.ends_at_utc)
                          FROM {$p}lessons l
                          INNER JOIN {$p}canonical_lesson_schedule_versions csv
                                  ON csv.lesson_id=l.id AND csv.applicable_slot=1 AND csv.superseded_at IS NULL
                         WHERE l.term_id=t.id AND l.archived_at IS NULL AND l.activity_type<>'test'
                    )) effective_ends_at
               FROM {$p}terms t
              WHERE t.archived_at IS NULL
                AND (
                    (t.record_model='canonical_enrolment_term_v1'
                        AND t.applicable_slot=1
                        AND t.lifecycle_state IN ('current','authorised'))
                    OR
                    (COALESCE(t.record_model,'legacy_phase1')<>'canonical_enrolment_term_v1'
                        AND t.status IN ('active','current'))
                )"
        );
        $ending = 0;
        $almost = 0;
        $closed = 0;
        foreach ($terms as $term) {
            $ends = trim((string) ($term->effective_ends_at ?? ''));
            if ($ends === '') continue;
            $state = self::renewalState($ends, $now, $zone);
            if ($state['key'] === 'ending') $ending++;
            elseif ($state['key'] === 'almost_ending') $almost++;
            elseif ($state['key'] === 'closed') $closed++;
        }
        $bounds = self::dayBounds($now, $zone);
        $scheduled = $this->row(
            "SELECT
                    COUNT(DISTINCT CASE WHEN effective.starts_at_utc>=%s AND effective.starts_at_utc<%s THEN effective.lesson_id END) today,
                    COUNT(DISTINCT CASE WHEN effective.starts_at_utc>=%s AND effective.starts_at_utc<%s THEN effective.lesson_id END) next7
               FROM (
                    SELECT l.id lesson_id,csv.starts_at_utc
                      FROM {$p}lessons l
                      INNER JOIN {$p}canonical_lesson_schedule_versions csv
                              ON csv.lesson_id=l.id AND csv.applicable_slot=1 AND csv.superseded_at IS NULL
                     WHERE l.archived_at IS NULL
                       AND l.lesson_type='standard'
                       AND COALESCE(l.lifecycle_state,l.status) NOT IN ('cancelled','archived')
                    UNION ALL
                    SELECT l.id lesson_id,lsv.starts_at_utc
                      FROM {$p}lessons l
                      INNER JOIN {$p}lesson_schedule_versions lsv
                              ON lsv.id=l.current_schedule_version_id AND lsv.superseded_at IS NULL
                     WHERE l.archived_at IS NULL
                       AND l.lesson_type='standard'
                       AND COALESCE(l.lifecycle_state,l.status) NOT IN ('cancelled','archived')
                       AND NOT EXISTS (
                           SELECT 1 FROM {$p}canonical_lesson_schedule_versions csv2
                            WHERE csv2.lesson_id=l.id AND csv2.applicable_slot=1 AND csv2.superseded_at IS NULL
                       )
               ) effective",
            array($bounds['start_utc'], $bounds['end_utc'], $bounds['end_utc'], $bounds['next7_end_utc'])
        );
        return array(
            'active' => count($terms),
            'scheduled_today' => (int) ($scheduled->today ?? 0),
            'scheduled_next_7' => (int) ($scheduled->next7 ?? 0),
            'ending' => $ending,
            'almost_ending' => $almost,
            'closed_overdue' => $closed,
        );
    }

    /**
     * Canonical enrolments a new Term can be created for. The Term authority still
     * re-reads and validates the aggregate; this is only the dialog's option list.
     *
     * @return list<object>
     */
    public function termEnrolmentOptions(int $limit = 300): array {
        if (!current_user_can('dzn_manage_canonical_terms')) throw new \RuntimeException('Unauthorized');
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $limit = max(1, min(500, $limit));
        return $wpdb->get_results($wpdb->prepare(
            "SELECT e.id,e.reference_code,e.student_id,e.course_id,e.lifecycle_state,
                    COALESCE(NULLIF(s.display_name,''),NULLIF(CONCAT_WS(' ',s.first_name,s.last_name),''),'Student') student_name,
                    COALESCE(NULLIF(c.name_en,''),NULLIF(c.name_fa,''),'Course') course_name
               FROM {$p}enrolments e
               INNER JOIN {$p}students s ON s.id=e.student_id
               LEFT JOIN {$p}courses c ON c.id=e.course_id
              WHERE e.archived_at IS NULL
                AND e.record_model='canonical_student_course_v1'
                AND e.status='canonical'
                AND e.applicable_slot=1
                AND e.accepted_service_arrangement_id>0
                AND e.lifecycle_state IN ('authorised','current','paused')
              ORDER BY student_name,e.id
              LIMIT %d",
            $limit
        )) ?: array();
    }

    /**
     * Active canonical enrolments with a current Term, assigned Teacher and remaining
     * allocation, as the Enrolment workspace already computes them. Historical rows are
     * filtered out: the Academy quick action creates canonical classes only.
     *
     * @return list<object>
     */
    public function classEnrolmentOptions(int $limit = 300): array {
        if (!current_user_can('dzn_manage_canonical_lessons')
            || !current_user_can('dzn_manage_canonical_lesson_schedules')) {
            throw new \RuntimeException('Unauthorized');
        }
        $options = (new EnrolmentWorkspaceReadService())->enrolmentOptions($limit);
        return array_values(array_filter(
            $options,
            static fn(object $option): bool => (string) ($option->record_model ?? '') === 'canonical_student_course_v1'
        ));
    }

    /** The live introductory request states: pre-booking and the normal confirmed closure. */
    private function liveIntroRequestSql(string $alias): string {
        return "(({$alias}.lifecycle_status='submitted' AND {$alias}.resolution_state='unresolved')"
            . " OR ({$alias}.lifecycle_status='closed' AND {$alias}.resolution_state='teacher_confirmed'))";
    }

    /** The continuation hold in force for a completed intro, or the frozen rule boundary. */
    private function convertedEnrolmentExists(string $alias): string {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        return "NOT EXISTS (
                    SELECT 1 FROM {$p}post_intro_preparations cp
                    INNER JOIN {$p}enrolments cpe ON cpe.id=cp.enrolment_id AND cpe.archived_at IS NULL
                     WHERE cp.booking_request_id={$alias}.id
                       AND (
                           (cpe.record_model='canonical_student_course_v1' AND cpe.lifecycle_state IN ('current','paused','closed'))
                           OR (COALESCE(cpe.record_model,'legacy_phase1')<>'canonical_student_course_v1' AND cpe.status='active')
                       )
                )
                AND NOT EXISTS (
                    SELECT 1 FROM {$p}canonical_continuation_cases ccc
                    INNER JOIN {$p}lessons ccl ON ccl.id=ccc.intro_lesson_id AND ccl.booking_request_id={$alias}.id
                    INNER JOIN {$p}enrolments cce ON cce.id=ccc.enrolment_id AND cce.archived_at IS NULL
                     WHERE (
                           (cce.record_model='canonical_student_course_v1' AND cce.lifecycle_state IN ('current','paused','closed'))
                           OR (COALESCE(cce.record_model,'legacy_phase1')<>'canonical_student_course_v1' AND cce.status='active')
                       )
                )";
    }

    /** Whether the intro's preparation or continuation case points at a legacy Enrolment. */
    private function legacyEnrolmentLinkExists(string $outcomeAlias): string {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        return "EXISTS (
                    SELECT 1 FROM {$p}post_intro_preparations lp
                    INNER JOIN {$p}enrolments le ON le.id=lp.enrolment_id
                     WHERE lp.booking_request_id={$outcomeAlias}.booking_request_id
                       AND COALESCE(le.record_model,'legacy_phase1')='legacy_phase1'
                )
                OR EXISTS (
                    SELECT 1 FROM {$p}canonical_continuation_cases lcc
                    INNER JOIN {$p}lessons lcl ON lcl.id=lcc.intro_lesson_id AND lcl.booking_request_id={$outcomeAlias}.booking_request_id
                    INNER JOIN {$p}enrolments lce ON lce.id=lcc.enrolment_id
                     WHERE COALESCE(lce.record_model,'legacy_phase1')='legacy_phase1'
                )";
    }

    /**
     * Independent attendance evidence for an administratively completed introduction.
     *
     * `administrator_completion` starts the payment workflow when an offline agreement is
     * executed; it is not attendance. Only durable Google Meet participant sessions inside
     * the same classroom occurrence qualify: two distinct non-liaison accounts present
     * together for at least the locked attendance threshold. The intro outcome row itself
     * is never evidence.
     */
    private function independentIntroAttendanceExists(string $outcomeAlias): string {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $threshold = CanonicalAttendanceRule::THRESHOLD_SECONDS;
        $pre = CanonicalAttendanceRule::PRE_GRACE_SECONDS;
        $post = CanonicalAttendanceRule::POST_GRACE_SECONDS;
        return "EXISTS (
                    SELECT 1
                      FROM {$p}meet_classrooms mc
                      INNER JOIN {$p}booking_request_confirmations mcc ON mcc.id=mc.booking_confirmation_id
                      INNER JOIN {$p}meet_conference_records mcr ON mcr.classroom_id=mc.id
                      INNER JOIN {$p}meet_participant_sessions s1 ON s1.conference_record_id=mcr.id
                      INNER JOIN {$p}meet_participant_sessions s2 ON s2.conference_record_id=mcr.id AND s2.id>s1.id
                     WHERE mc.booking_confirmation_id={$outcomeAlias}.confirmation_id
                       AND mc.lesson_id IS NULL
                       AND mc.classroom_kind='booking_confirmation'
                       AND mc.active_slot=1
                       AND mc.classroom_state IN ('ready','rescheduled')
                       AND mc.starts_at_utc=mcc.starts_at_utc
                       AND mc.ends_at_utc=mcc.ends_at_utc
                       AND s1.participant_account_digest<>''
                       AND s2.participant_account_digest<>''
                       AND s1.participant_account_digest<>s2.participant_account_digest
                       AND s1.classroom_id=mc.id AND s2.classroom_id=mc.id
                       AND s1.mapping_state<>'liaison'
                       AND s2.mapping_state<>'liaison'
                       AND s1.join_at_utc IS NOT NULL AND s1.leave_at_utc IS NOT NULL
                       AND s2.join_at_utc IS NOT NULL AND s2.leave_at_utc IS NOT NULL
                       AND s1.leave_at_utc>s1.join_at_utc
                       AND s2.leave_at_utc>s2.join_at_utc
                       AND LEAST(s1.leave_at_utc,s2.leave_at_utc,DATE_ADD(mcc.ends_at_utc, INTERVAL {$post} SECOND))
                           >GREATEST(s1.join_at_utc,s2.join_at_utc,DATE_SUB(mcc.starts_at_utc, INTERVAL {$pre} SECOND))
                       AND TIMESTAMPDIFF(SECOND,
                               GREATEST(s1.join_at_utc,s2.join_at_utc,DATE_SUB(mcc.starts_at_utc, INTERVAL {$pre} SECOND)),
                               LEAST(s1.leave_at_utc,s2.leave_at_utc,DATE_ADD(mcc.ends_at_utc, INTERVAL {$post} SECOND))
                           )>={$threshold}
                       AND NOT EXISTS (
                           SELECT 1
                             FROM {$p}canonical_attendance_participant_mappings lm
                            WHERE lm.provider_code='google_meet'
                              AND lm.participant_role='liaison'
                              AND lm.state='verified'
                              AND lm.revoked_at IS NULL
                              AND lm.provider_account_digest IN (s1.participant_account_digest,s2.participant_account_digest)
                       )
                )";
    }

    /**
     * A delivered outcome can survive a later cancellation or no-show closure. The
     * closure rewrites the confirmation and request, so their current state — not the
     * stale outcome, and not the append-only closure ledger — decides eligibility. A
     * reversed no-show restores both states while keeping its ledger row.
     */
    private function closedIntroOccurrenceExists(string $outcomeAlias): string {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        return "EXISTS (
                    SELECT 1
                      FROM {$p}booking_request_confirmations cc
                      INNER JOIN {$p}booking_requests cr ON cr.id=cc.booking_request_id
                     WHERE cc.id={$outcomeAlias}.confirmation_id
                       AND (
                           cc.state='cancelled'
                           OR (cr.lifecycle_status='closed' AND cr.resolution_state IN ('cancelled','student_no_show'))
                       )
                )";
    }

    /**
     * The authoritative same-intro payment lineage: the preparation is received/activated,
     * its continuation case owns the canonical Enrolment, and that case's introductory
     * Lesson is the outcome's booking request. A paid preparation pointing at an unrelated
     * Enrolment does not satisfy this.
     */
    private function canonicalPaidEnrolmentExists(string $outcomeAlias): string {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        return "EXISTS (
                    SELECT 1 FROM {$p}post_intro_preparations pp
                    INNER JOIN {$p}enrolments pe ON pe.id=pp.enrolment_id AND pe.archived_at IS NULL
                    INNER JOIN {$p}canonical_continuation_cases pcc ON pcc.id=pp.continuation_case_id
                    INNER JOIN {$p}lessons pcl ON pcl.id=pcc.intro_lesson_id AND pcl.booking_request_id={$outcomeAlias}.booking_request_id
                     WHERE pp.booking_request_id={$outcomeAlias}.booking_request_id
                       AND pp.state IN ('payment_received','activated')
                       AND pe.record_model='canonical_student_course_v1'
                       AND pe.status='canonical'
                       AND pcc.enrolment_id=pe.id
                )";
    }

    /**
     * A rebooked introduction, or an occurrence whose continuation case no longer matches
     * the current confirmation, is superseded. Provider, Teacher and administrative
     * outcomes also carry the scheduled occurrence end, so compare that end with the
     * current confirmation. Administrator completion records the action instant, so it is
     * judged by the continuation case identity instead. The replacement occurrence of a
     * rebook is a new request with its own evidence.
     */
    private function supersededOccurrenceExists(string $alias): string {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        return "NOT EXISTS (
                    SELECT 1 FROM {$p}platform_audit_events ae
                     WHERE ae.aggregate_type='booking_request'
                       AND ae.aggregate_id={$alias}.booking_request_id
                       AND ae.event_type='booking_request.intro_rebooked'
                )
                AND NOT EXISTS (
                    SELECT 1 FROM {$p}booking_request_intro_outcomes so
                    INNER JOIN {$p}post_intro_preparations sp ON sp.booking_request_id=so.booking_request_id
                    INNER JOIN {$p}canonical_continuation_cases scc ON scc.id=sp.continuation_case_id
                    INNER JOIN {$p}booking_request_confirmations sc ON sc.id=so.confirmation_id
                     WHERE so.id={$alias}.id
                       AND (scc.intro_starts_at_utc<>sc.starts_at_utc OR scc.intro_ends_at_utc<>sc.ends_at_utc)
                )
                AND NOT EXISTS (
                    SELECT 1 FROM {$p}booking_request_intro_outcomes po
                    INNER JOIN {$p}booking_request_confirmations pc ON pc.id=po.confirmation_id
                     WHERE po.id={$alias}.id
                       AND po.source IN ('provider_evidence','teacher_portal','admin')
                       AND po.occurred_at<>pc.ends_at_utc
                )";
    }

    /** @param list<mixed> $params */
    private function scalar(string $sql, array $params = array()): int {
        global $wpdb;
        $prepared = $params === array() ? $sql : $wpdb->prepare($sql, ...$params);
        $value = $wpdb->get_var($prepared);
        if ((string) $wpdb->last_error !== '') throw new \RuntimeException('The Academy snapshot could not be read.');
        return (int) $value;
    }

    /**
     * @param list<mixed> $params
     * @return list<object>
     */
    private function rows(string $sql, array $params = array()): array {
        global $wpdb;
        $prepared = $params === array() ? $sql : $wpdb->prepare($sql, ...$params);
        $rows = $wpdb->get_results($prepared) ?: array();
        if ((string) $wpdb->last_error !== '') throw new \RuntimeException('The Academy snapshot could not be read.');
        return $rows;
    }

    /** @param list<mixed> $params */
    private function row(string $sql, array $params = array()): object {
        global $wpdb;
        $prepared = $params === array() ? $sql : $wpdb->prepare($sql, ...$params);
        $row = $wpdb->get_row($prepared);
        if ((string) $wpdb->last_error !== '') throw new \RuntimeException('The Academy snapshot could not be read.');
        if (!$row) throw new \RuntimeException('The Academy snapshot could not be read.');
        return $row;
    }

    private static function canAny(array $capabilities): bool {
        foreach ($capabilities as $capability) if (current_user_can($capability)) return true;
        return false;
    }

    private static function logFailure(string $source, \Throwable $error): void {
        if (function_exists('error_log')) {
            error_log('[Delnavazan Academy snapshot] ' . $source . ' ' . get_class($error) . ': ' . $error->getMessage());
        }
    }
}
