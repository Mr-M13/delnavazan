<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\Finance\{GoldenHourCalculator,GoldenHourPolicyService,GoldenHourRule};
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;

/**
 * Read-only projection for the Enrolments tab.
 *
 * The tab answers two questions from one place: which introductory lessons are in
 * flight, and which enrolments are running. It reads the current tables directly and
 * composes the existing canonical attendance, delivery and recording reads for class
 * evidence; it never writes and never re-derives an authority the command services own.
 *
 * A confirmed request appears in exactly one of Booked, Completed or Past, and a
 * converted request leaves the introduction ledger entirely so the Enrolments section
 * owns it. A started but unpaid enrolment is not yet converted: the introduction stays
 * in Completed with its payment state until verified payment activates the Term or the
 * five-week window closes. A submitted request that is not booked yet still belongs in
 * New introductions while it waits for an accepted Service Arrangement or for the
 * Teacher to answer a live offer, so pre-booking work never disappears from the ledger.
 */
final class AcademyTabReadService {
    /** Introduction prep states that still belong to the post-intro continuation. */
    private const ACTIVE_PREPARATION_STATES = array(
        'prepared', 'checkout_pending', 'payment_received', 'pending', 'preparing', 'exception',
    );

    /** Confirmation states that still describe a live or pending introductory booking. */
    private const CONFIRMATION_STATES = array(
        'confirmed', 'awaiting_payment', 'pending_projection', 'retryable', 'failed', 'awaiting_conference',
    );

    /** Capabilities that may read the introductory ledger. */
    private const INTRO_CAPABILITIES = array(
        'dzn_view_booking_requests',
        'dzn_manage_booking_request_coordination',
        'dzn_use_enrolment_desk',
    );

    /** Non-fatal enrichment failures, so the view can distinguish unavailable from empty. */
    private array $readHealth = array();

    /** Capabilities that may read the enrolment ledger. */
    private const ENROLMENT_CAPABILITIES = array(
        'dzn_manage_enrolments',
        'dzn_manage_terms',
        'dzn_manage_lessons',
        'dzn_manage_canonical_lessons',
        'dzn_use_enrolment_desk',
    );

    public function canReadIntros(): bool {
        return self::canAny(self::INTRO_CAPABILITIES);
    }

    public function canReadEnrolments(): bool {
        return self::canAny(self::ENROLMENT_CAPABILITIES);
    }

    /**
     * The four introduction sections: coordination (unconfirmed requests), new
     * introductions (confirmed, upcoming), completed introductions (delivered, still
     * inside the continuation window) and the collapsed not-converted history.
     *
     * With no allowlisted sort the sections keep their own default order: coordination
     * is urgency then earliest requested time, new introductions are soonest first and
     * completed introductions are most recently ended first. A requested sort is applied
     * to the complete classified section, never to a pre-classification page.
     *
     * @return array{coordination:list<array<string,mixed>>,booked:list<array<string,mixed>>,completed:list<array<string,mixed>>,past:list<array<string,mixed>>,counts:array{coordination:int,booked:int,completed:int,past:int}}
     */
    public function intros(int $limit = 300, string $sort = '', string $direction = 'asc', string $coordinationSort = '', string $coordinationDirection = 'asc'): array {
        if (!$this->canReadIntros()) throw new \RuntimeException('Unauthorized');
        $this->readHealth = array();
        $rows = $this->enrichRows(array_merge($this->introRows($limit), $this->awaitingRows($limit), $this->waitingRows($limit)));
        $now = gmdate('Y-m-d H:i:s');
        $sections = array('coordination' => array(), 'waiting_list' => array(), 'booked' => array(), 'completed' => array(), 'past' => array());
        foreach ($rows as $row) {
            $waiting = (string) ($row['waiting_state'] ?? '');
            if ($waiting !== '') {
                $row['stage'] = array('key' => 'waiting', 'label' => 'Waiting list');
                $sections['waiting_list'][] = $row;
                continue;
            }
            $awaiting = (string) ($row['awaiting_state'] ?? '');
            if ($awaiting !== '') {
                $row['stage'] = self::awaitingStage($awaiting);
                $sections['coordination'][] = $row;
                continue;
            }
            $bucket = self::classify($row, $now);
            if ($bucket === 'converted' || !isset($sections[$bucket])) continue;
            $row['stage'] = self::stage($row, $now);
            $sections[$bucket][] = $row;
        }
        foreach ($sections as $key => &$section) {
            if ($key === 'coordination') {
                if ($coordinationSort !== '') $section = AcademyTableSort::sort($section, $coordinationSort, $coordinationDirection, 'coordination');
                else self::sortCoordination($section);
            } elseif ($key === 'waiting_list') {
                self::sortNewestFirst($section);
            } elseif ($sort !== '' && in_array($sort, AcademyTableSort::INTRO_COLUMNS, true)) {
                $section = AcademyTableSort::sort($section, $sort, $direction, 'intro');
            } elseif ($key === 'booked') {
                self::sortSoonestFirst($section);
            } else {
                self::sortNewestFirst($section);
            }
        }
        unset($section);
        return $sections + array('counts' => array(
            'coordination' => count($sections['coordination']),
            'waiting_list' => count($sections['waiting_list']),
            'booked' => count($sections['booked']),
            'completed' => count($sections['completed']),
            'past' => count($sections['past']),
        ), 'read_health' => array(
            'status' => $this->readHealth === array() ? 'ok' : 'degraded',
            'sources' => $this->readHealth,
        ));
    }

    /** @return array{status:string,sources:array<string,string>} */
    public function lastReadHealth(): array {
        return array(
            'status' => $this->readHealth === array() ? 'ok' : 'degraded',
            'sources' => $this->readHealth,
        );
    }

    /**
     * Running enrolments with their current Term, progress and next class.
     *
     * @return list<array<string,mixed>>
     */
    public function enrolments(int $limit = 300, string $sort = '', string $direction = 'asc'): array {
        if (!$this->canReadEnrolments()) throw new \RuntimeException('Unauthorized');
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $limit = max(1, min(1000, $limit));
        $this->readHealth = array();
        // `authorised` is the pre-payment canonical state created when a Student continues an
        // introduction. It stays in Completed introductions until verified payment activates the
        // Term; only a current or paused enrolment is a running Academy enrolment.
        $rawRows = $wpdb->get_results($wpdb->prepare(
            "SELECT e.id,e.reference_code,e.student_id,e.teacher_id,e.course_id,e.record_model,
                    e.lifecycle_state,e.status,e.created_at,e.direct_source,
                    st.display_name student_display_name,st.first_name student_first_name,
                    st.last_name student_last_name,st.reference_code student_reference,
                    st.timezone student_timezone,st.whatsapp_phone student_whatsapp,
                    st.phone student_phone,st.email student_email,
                    t.display_name teacher_display_name,t.english_name teacher_english_name,
                    t.persian_name teacher_persian_name,t.reference_code teacher_reference,
                    t.timezone teacher_timezone,
                    COALESCE(NULLIF(c.name_en,''),c.name_fa,'Course') course_name,
                    COALESCE(NULLIF(i.name_en,''),i.name_fa,'Instrument') instrument_name,
                    i.reference_code instrument_reference
               FROM {$p}enrolments e
               LEFT JOIN {$p}students st ON st.id=e.student_id
               LEFT JOIN {$p}teachers t ON t.id=e.teacher_id
               LEFT JOIN {$p}courses c ON c.id=e.course_id
               LEFT JOIN {$p}instruments i ON i.id=c.instrument_id
              WHERE e.archived_at IS NULL
                AND (
                    (e.record_model='canonical_student_course_v1'
                        AND e.status='canonical'
                        AND e.lifecycle_state IN ('current','paused'))
                    OR
                    (COALESCE(e.record_model,'legacy_phase1')<>'canonical_student_course_v1'
                        AND e.status='active')
                )
              ORDER BY e.created_at DESC,e.id DESC
              LIMIT %d",
            $limit
        ));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($rawRows)) {
            $this->readHealth['enrolment_ledger'] = 'unavailable';
            return array();
        }
        $rows = $rawRows;
        if (!$rows) return array();
        $ids = array_map(static fn(object $row): int => (int) $row->id, $rows);
        $terms = $this->currentTerms($ids);
        $termIds = array_map(static fn(array $term): int => (int) $term['id'], array_values($terms));
        $termLessons = $this->termLessons($termIds);
        $funding = $this->termFunding($termIds);
        $history = $this->termHistory($ids);
        $imports = $this->importedProgress($ids);
        $next = $this->nextClasses($ids, $terms);
        $classComposition = $this->classesForEnrolments($ids, $terms);
        $classes = $classComposition['classes'];
        $integrity = $classComposition['integrity'];
        $details = (new AcademyClassDetailReadService())->details(self::flattenClasses($classes));
        $now = gmdate('Y-m-d H:i:s');

        $fundingKnown = !isset($this->readHealth['term_funding']);
        $enrolments = array();
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $term = $terms[$id] ?? null;
            $termId = $term === null ? 0 : (int) $term['id'];
            $progress = $term === null
                ? AcademyTermProgress::empty()
                : AcademyTermProgress::compose(
                    $term,
                    $termLessons[$termId] ?? array(),
                    $funding[$termId] ?? null,
                    $now,
                    $fundingKnown
                );
            $completed = $termId > 0 ? max((int) $progress['completed_lessons'], (int) ($imports[$id] ?? 0)) : (int) ($imports[$id] ?? 0);
            $renewal = AcademyTermProgress::renewalCaption(
                $term === null ? 0 : (int) ($term['sequence_number'] ?? 0),
                $history[$id] ?? array()
            );
            $enrolmentClasses = $classes[$id] ?? array();
            foreach ($enrolmentClasses as &$class) {
                if (isset($details[(int) $class['lesson_id']])) $class['detail'] = $details[(int) $class['lesson_id']];
            }
            unset($class);
            $enrolments[] = array(
                'enrolment_id' => $id,
                'reference' => (string) ($row->reference_code ?? ''),
                'record_model' => (string) ($row->record_model ?? ''),
                'direct_source' => (string) ($row->direct_source ?? ''),
                'student_name' => self::personName(
                    (string) ($row->student_display_name ?? ''),
                    (string) ($row->student_first_name ?? ''),
                    (string) ($row->student_last_name ?? '')
                ),
                'student_reference' => (string) ($row->student_reference ?? ''),
                'student_id' => (int) ($row->student_id ?? 0),
                'student_whatsapp' => self::recorded((string) ($row->student_whatsapp ?? ''), (string) ($row->student_phone ?? '')),
                'student_mobile' => (string) ($row->student_phone ?? ''),
                'student_email' => (string) ($row->student_email ?? ''),
                'student_timezone' => (string) ($row->student_timezone ?? ''),
                'instrument_name' => (string) $row->instrument_name,
                'instrument_reference' => (string) ($row->instrument_reference ?? ''),
                'teacher_name' => self::personName(
                    (string) ($row->teacher_display_name ?? ''),
                    (string) ($row->teacher_english_name ?? ''),
                    (string) ($row->teacher_persian_name ?? '')
                ),
                'teacher_reference' => (string) ($row->teacher_reference ?? ''),
                'teacher_id' => (int) ($row->teacher_id ?? 0),
                'teacher_timezone' => (string) ($row->teacher_timezone ?? ''),
                'course_name' => (string) $row->course_name,
                'term_id' => $termId,
                'term_reference' => $term === null ? '' : (string) ($term['reference_code'] ?? ''),
                'term_sequence' => $term === null ? 0 : (int) ($term['sequence_number'] ?? 0),
                'term_status' => $term === null ? '' : (string) ($term['status'] ?? ''),
                'class_total' => $term === null ? 0 : (int) ($term['lesson_allocation'] ?? 0),
                'class_completed' => max(0, $completed),
                'replacement_total' => $term === null ? 0 : (int) ($term['replacement_allowance'] ?? 0),
                'replacement_used' => (int) ($progress['integrity']['replacement_lessons'] ?? 0),
                'term_progress' => $progress,
                'term_funded_sessions' => $progress['funded_sessions'] === null ? null : (int) $progress['funded_sessions'],
                'renewal_count' => $term === null ? 0 : (int) $renewal['renewal_count'],
                'renewal_caption' => $term === null ? '' : (string) $renewal['caption'],
                'term_history' => $term === null ? array() : (array) $renewal['history'],
                'integrity' => $integrity[$id] ?? array('stray_unscheduled' => 0, 'legacy_canonical_duplicates' => 0),
                'next_class_utc' => $next[$id]['starts_at_utc'] ?? '',
                'next_class_timezone' => $next[$id]['schedule_timezone'] ?? '',
                'next_class_lesson_id' => $next[$id]['lesson_id'] ?? 0,
                'classes' => $enrolmentClasses,
                'term_available' => !isset($this->readHealth['terms']),
                'term_lessons_available' => !isset($this->readHealth['term_lessons']),
                'term_funding_available' => !isset($this->readHealth['term_funding']),
                'next_class_available' => !isset($this->readHealth['next_classes']),
                'classes_available' => !isset($this->readHealth['enrolment_classes']),
            );
        }
        if ($sort !== '') $enrolments = AcademyTableSort::sort($enrolments, $sort, $direction, 'enrolment');
        return $enrolments;
    }

    /**
     * Which pre-booking wait one unconfirmed request is in. A live pending offer has
     * already named its Teacher, so the next move belongs to that Teacher; without one
     * the request still needs a Teacher and an accepted Service Arrangement.
     *
     * @param object $row A row carrying `awaiting_offer_id`.
     * @return 'awaiting_teacher'|'needs_teacher'
     */
    public static function awaitingState(object $row): string {
        return (int) ($row->awaiting_offer_id ?? 0) > 0 ? 'awaiting_teacher' : 'needs_teacher';
    }

    /** @return array{key:string,label:string} */
    public static function awaitingStage(string $state): array {
        return $state === 'awaiting_teacher'
            ? array('key' => 'awaiting_teacher', 'label' => 'Awaiting Teacher acceptance')
            : array('key' => 'needs_teacher', 'label' => 'Needs Teacher');
    }

    /**
     * Partition one normalised introduction row. Pure so the bucket rules can be
     * proved without a database.
     *
     * @param array<string,mixed> $row
     * @return 'booked'|'completed'|'past'|'converted'
     */
    public static function classify(array $row, ?string $now = null): string {
        if (!empty($row['converted'])) return 'converted';
        // A recorded continuation decision closes the case: the introduction is history,
        // whether the Student declined in the portal or an administrator recorded it here.
        if ((string) ($row['continuation_decision'] ?? '') === 'not_continuing') return 'past';
        $now = $now ?? gmdate('Y-m-d H:i:s');
        $outcome = (string) ($row['intro_outcome'] ?? '');
        if (in_array($outcome, array('student_no_show', 'teacher_cancelled', 'student_cancelled'), true)) {
            return 'past';
        }
        $preparation = (string) ($row['preparation_state'] ?? '');
        if ($outcome === 'delivered') {
            if (!in_array($preparation, self::ACTIVE_PREPARATION_STATES, true)) return 'past';
            // An unpaid continuation closes automatically at the same five-week boundary that
            // expires its reservation. Payment already received or being prepared is never
            // reclassified as not converted by elapsed time alone.
            if (in_array($preparation, array('prepared', 'checkout_pending'), true)
                && self::conversionWindowClosed($row, $now)) return 'past';
            return 'completed';
        }
        $confirmation = (string) ($row['confirmation_state'] ?? '');
        if ($confirmation === 'cancelled') return 'past';
        if (!in_array($confirmation, self::CONFIRMATION_STATES, true)) return 'past';
        // An introduction with no allocated Teacher is still waiting to be placed, so it stays
        // in the New section even when its requested window has already passed.
        if ((int) ($row['teacher_id'] ?? 0) < 1) return 'booked';
        $ends = (string) ($row['ends_at_utc'] ?? '');
        if ($ends !== '' && $ends < $now) return 'past';
        return 'booked';
    }

    /**
     * Whether the five-week post-intro continuity window for one row has closed.
     *
     * The same frozen rule that expires the continuation reservation decides this, so the
     * Academy view and the capacity authority cannot disagree about the boundary. A row
     * without a usable introductory end instant fails open and stays in Completed.
     *
     * @param array<string,mixed> $row
     */
    private static function conversionWindowClosed(array $row, string $now): bool {
        // A reservation frozen under the earlier thirty-day rule closes on its own expiry; new
        // reservations and cases without one follow the current five-week rule.
        $frozen = trim((string) ($row['continuation_expires_at'] ?? ''));
        if ($frozen !== '') return EmergencySuspensionService::deadlinePassed($frozen, $now);
        $ends = trim((string) ($row['ends_at_utc'] ?? ''));
        if ($ends === '') return false;
        try {
            return EmergencySuspensionService::deadlinePassed(CanonicalContinuationRule::expiresAt($ends), $now);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether this row is a delivered, lapsed, never-paid continuation whose payment window an
     * operator may reopen. A live hold needs no repair; an accepted plan or settled money is never
     * reopened. An issued plan is eligible even while its own deadline is still open: that is the
     * state an earlier offer-only reopen left behind, and repairing it is the command's purpose.
     *
     * @param array<string,mixed> $row
     */
    public static function reopenEligible(array $row, ?string $now = null): bool {
        if (!empty($row['converted'])) return false;
        if ((string) ($row['intro_outcome'] ?? '') !== 'delivered') return false;
        if ((string) ($row['continuation_decision'] ?? '') !== 'continue_with_teacher') return false;
        $state = (string) ($row['preparation_state'] ?? '');
        if (!in_array($state, array('prepared', 'checkout_pending', 'expired', 'exception'), true)) return false;
        if ((int) ($row['offer_id'] ?? 0) < 1 || (int) ($row['settlement_count'] ?? 0) > 0) return false;
        $now = $now ?? gmdate('Y-m-d H:i:s');
        if (!self::conversionWindowClosed($row, $now)) return false;
        // One issued plan in a closed continuation. An accepted, expired or superseded plan is
        // never revived; the offer deadline itself is not the eligibility test.
        return (string) ($row['offer_state'] ?? '') === 'issued';
    }

    /** Resume is available for every delivered, not-yet-converted introduction. */
    public static function resumeEligible(array $row): bool {
        if (!empty($row['converted'])) return false;
        return (string) ($row['intro_outcome'] ?? '') === 'delivered';
    }

    /**
     * @return list<array{step:string,recovery_action:string,result:string,reason_code:string,attempted_at:string,correlation_id:string}>
     */
    public static function recentAttempts(int $requestId, int $limit = 6): array {
        try {
            $rows = (new PostIntroRepository())->recoveryAttemptsForRequest($requestId, $limit);
        } catch (\Throwable) {
            return array();
        }
        $attempts = array();
        foreach ($rows as $row) {
            $attempts[] = array(
                'step' => (string) ($row->step ?? ''),
                'recovery_action' => (string) ($row->recovery_action ?? ''),
                'result' => (string) ($row->result ?? ''),
                'reason_code' => (string) ($row->reason_code ?? ''),
                'attempted_at' => (string) ($row->attempted_at ?? ''),
                'correlation_id' => (string) ($row->correlation_id ?? ''),
            );
        }
        return $attempts;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{key:string,label:string}
     */
    public static function stage(array $row, ?string $now = null): array {
        $now = $now ?? gmdate('Y-m-d H:i:s');
        $outcome = (string) ($row['intro_outcome'] ?? '');
        $preparation = (string) ($row['preparation_state'] ?? '');
        if ($outcome === 'student_no_show') return array('key' => 'no_show', 'label' => 'No show');
        if ($outcome === 'teacher_cancelled') return array('key' => 'teacher_cancelled', 'label' => 'Teacher cancelled');
        if ($outcome === 'student_cancelled') return array('key' => 'student_cancelled', 'label' => 'Student cancelled');
        if ($outcome === 'delivered') {
            if (in_array($preparation, array('prepared', 'checkout_pending'), true)) {
                if (self::conversionWindowClosed($row, $now)) return array('key' => 'not_converted', 'label' => 'Attended · not converted');
                return array('key' => 'payment_pending', 'label' => 'Attended · payment pending');
            }
            if ($preparation === 'payment_received') return array('key' => 'payment_received', 'label' => 'Attended · payment received');
            if (in_array($preparation, array('pending', 'preparing'), true)) return array('key' => 'preparing', 'label' => 'Attended · preparing enrolment');
            if ($preparation === 'exception') return array('key' => 'exception', 'label' => 'Attended · needs review');
            return array('key' => 'delivered', 'label' => 'Attended · not converted');
        }
        $confirmation = (string) ($row['confirmation_state'] ?? '');
        if ($confirmation === 'cancelled') {
            return (string) ($row['cancellation_reason'] ?? '') === 'student_no_show'
                ? array('key' => 'no_show', 'label' => 'No show')
                : array('key' => 'cancelled', 'label' => 'Cancelled');
        }
        if ($confirmation === 'awaiting_payment') return array('key' => 'intro_payment', 'label' => 'Intro payment pending');
        if (in_array($confirmation, array('pending_projection', 'retryable', 'failed', 'awaiting_conference'), true)) {
            return array('key' => 'scheduling', 'label' => 'Scheduling');
        }
        $ends = (string) ($row['ends_at_utc'] ?? '');
        if ($confirmation === 'confirmed' && $ends !== '' && $ends < $now) {
            return array('key' => 'awaiting_outcome', 'label' => 'Awaiting outcome');
        }
        if ($confirmation === 'confirmed') return array('key' => 'scheduled', 'label' => 'Scheduled');
        return array('key' => 'closed', 'label' => 'Closed');
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function introRows(int $limit): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $limit = max(1, min(1000, $limit));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.id request_id,r.reference_code request_reference,r.student_id,r.created_at request_created_at,
                    st.display_name student_display_name,st.first_name student_first_name,
                    st.last_name student_last_name,st.reference_code student_reference,
                    st.timezone student_timezone,
                    st.email student_email,st.phone student_phone,st.country_code student_country,
                    st.whatsapp_phone student_whatsapp,
                    cs.full_name contact_name,cs.email contact_email,
                    cs.mobile contact_mobile,cs.country contact_country,cs.whatsapp_number contact_whatsapp,
                    COALESCE(NULLIF(i.name_en,''),i.name_fa,'Instrument') instrument_name,
                    i.reference_code instrument_reference,
                    co.id course_id,COALESCE(NULLIF(co.name_en,''),NULLIF(co.name_fa,''),'') course_name,
                    co.reference_code course_reference,
                    c.id confirmation_id,c.state confirmation_state,c.version confirmation_version,c.starts_at_utc,c.ends_at_utc,
                    c.teacher_id,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),t.persian_name,'Teacher') teacher_name,
                    t.reference_code teacher_reference,t.timezone teacher_timezone,
                    o.outcome intro_outcome,
                    pi.uid preparation_uid,pi.state preparation_state,pi.enrolment_id preparation_enrolment_id,
                    pi.intro_lesson_id preparation_lesson_id,
                    pe.record_model preparation_enrolment_model,
                    pe.lifecycle_state preparation_enrolment_lifecycle,
                    pe.status preparation_enrolment_status,
                    cc.enrolment_id continuation_enrolment_id,cc.current_decision continuation_decision,
                    ce.record_model continuation_enrolment_model,
                    ce.lifecycle_state continuation_enrolment_lifecycle,
                    ce.status continuation_enrolment_status,
                    cr.expires_at continuation_expires_at,
                    ofr.id offer_id,ofr.state offer_state,ofr.expires_at offer_expires_at,ofr.plan_kind offer_plan_kind,
                    ofr.amount_due_minor offer_amount_due_minor,ofr.currency offer_currency,
                    (SELECT COUNT(*) FROM {$p}commercial_obligation_settlements settlement
                       INNER JOIN {$p}commercial_offer_obligations obligation ON obligation.id=settlement.obligation_id
                      WHERE obligation.offer_id=ofr.id) settlement_count,
                    (SELECT COALESCE(SUM(settlement.amount_minor),0) FROM {$p}commercial_obligation_settlements settlement
                       INNER JOIN {$p}commercial_offer_obligations obligation ON obligation.id=settlement.obligation_id
                      WHERE obligation.offer_id=ofr.id) settlement_amount_minor,
                    (SELECT mc2.classroom_state FROM {$p}meet_classrooms mc2
                      WHERE mc2.booking_confirmation_id=c.id AND mc2.active_slot=1
                      ORDER BY mc2.id DESC LIMIT 1) meet_classroom_state,
                    (SELECT mc3.failure_reason_code FROM {$p}meet_classrooms mc3
                      WHERE mc3.booking_confirmation_id=c.id AND mc3.active_slot=1
                      ORDER BY mc3.id DESC LIMIT 1) meet_failure_code,
                    x.reason_code cancellation_reason
               FROM {$p}booking_requests r
               LEFT JOIN {$p}booking_request_contact_snapshots cs
                      ON cs.booking_request_id=r.id AND cs.snapshot_sequence=1
               LEFT JOIN {$p}students st ON st.id=r.student_id
               LEFT JOIN {$p}instruments i ON i.id=r.requested_instrument_id
               LEFT JOIN {$p}courses co ON co.id=r.selected_intro_course_id
               LEFT JOIN {$p}booking_request_confirmations c
                      ON c.id=(SELECT MAX(c2.id) FROM {$p}booking_request_confirmations c2
                                WHERE c2.booking_request_id=r.id)
               LEFT JOIN {$p}teachers t ON t.id=c.teacher_id
               LEFT JOIN {$p}booking_request_intro_outcomes o ON o.booking_request_id=r.id
               LEFT JOIN {$p}post_intro_preparations pi ON pi.booking_request_id=r.id
               LEFT JOIN {$p}enrolments pe ON pe.id=pi.enrolment_id AND pe.archived_at IS NULL
               LEFT JOIN {$p}canonical_continuation_cases cc ON cc.id=pi.continuation_case_id
               LEFT JOIN {$p}canonical_continuation_reservations cr ON cr.continuation_case_id=cc.id
               LEFT JOIN {$p}commercial_offers ofr ON ofr.id=(SELECT MAX(o2.id) FROM {$p}commercial_offers o2 WHERE o2.continuation_case_id=cc.id)
               LEFT JOIN {$p}enrolments ce ON ce.id=cc.enrolment_id AND ce.archived_at IS NULL
               LEFT JOIN {$p}booking_request_cancellations x
                      ON x.id=(SELECT MAX(x2.id) FROM {$p}booking_request_cancellations x2
                                WHERE x2.booking_request_id=r.id)
              WHERE r.privacy_erased_at IS NULL
                AND c.id IS NOT NULL
              ORDER BY COALESCE(c.starts_at_utc,r.created_at) DESC,r.id DESC
              LIMIT %d",
            $limit
        ));
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            $this->readHealth['intro_ledger'] = 'unavailable';
            return array();
        }

        $normalised = array();
        $now = gmdate('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $item = array(
                'request_id' => (int) $row->request_id,
                'request_reference' => (string) ($row->request_reference ?? ''),
                'student_id' => (int) ($row->student_id ?? 0),
                'student_name' => self::personName(
                    (string) ($row->student_display_name ?? ''),
                    (string) ($row->student_first_name ?? ''),
                    (string) ($row->student_last_name ?? ''),
                    (string) ($row->contact_name ?? '')
                ),
                'student_reference' => (string) ($row->student_reference ?? ''),
                'student_timezone' => (string) ($row->student_timezone ?? ''),
                'student_email' => self::recorded((string) ($row->student_email ?? ''), (string) ($row->contact_email ?? '')),
                'student_mobile' => self::recorded((string) ($row->student_phone ?? ''), (string) ($row->contact_mobile ?? '')),
                'student_whatsapp' => self::recorded(
                    self::recorded((string) ($row->student_whatsapp ?? ''), (string) ($row->contact_whatsapp ?? '')),
                    self::recorded((string) ($row->student_phone ?? ''), (string) ($row->contact_mobile ?? ''))
                ),
                'student_country' => strtoupper(self::recorded((string) ($row->student_country ?? ''), (string) ($row->contact_country ?? ''))),
                'instrument_name' => (string) $row->instrument_name,
                'instrument_reference' => (string) ($row->instrument_reference ?? ''),
                'course_id' => (int) ($row->course_id ?? 0),
                'course_name' => (string) ($row->course_name ?? ''),
                'course_reference' => (string) ($row->course_reference ?? ''),
                'teacher_name' => (string) $row->teacher_name,
                'teacher_reference' => (string) ($row->teacher_reference ?? ''),
                'teacher_id' => (int) ($row->teacher_id ?? 0),
                'teacher_timezone' => (string) ($row->teacher_timezone ?? ''),
                'confirmation_id' => (int) ($row->confirmation_id ?? 0),
                'confirmation_state' => (string) ($row->confirmation_state ?? ''),
                'confirmation_version' => (int) ($row->confirmation_version ?? 0),
                'starts_at_utc' => (string) ($row->starts_at_utc ?? ''),
                'ends_at_utc' => (string) ($row->ends_at_utc ?? ''),
                'intro_outcome' => (string) ($row->intro_outcome ?? ''),
                'preparation_uid' => (string) ($row->preparation_uid ?? ''),
                'preparation_state' => (string) ($row->preparation_state ?? ''),
                'intro_lesson_id' => (int) ($row->preparation_lesson_id ?? 0),
                'preparation_enrolment_id' => (int) ($row->preparation_enrolment_id ?? 0),
                'continuation_enrolment_id' => (int) ($row->continuation_enrolment_id ?? 0),
                'continuation_decision' => (string) ($row->continuation_decision ?? ''),
                'continuation_expires_at' => (string) ($row->continuation_expires_at ?? ''),
                'offer_id' => (int) ($row->offer_id ?? 0),
                'offer_state' => (string) ($row->offer_state ?? ''),
                'offer_expires_at' => (string) ($row->offer_expires_at ?? ''),
                'offer_plan_kind' => (string) ($row->offer_plan_kind ?? ''),
                'offer_amount_due_minor' => (int) ($row->offer_amount_due_minor ?? 0),
                'offer_currency' => (string) ($row->offer_currency ?? ''),
                'settlement_count' => (int) ($row->settlement_count ?? 0),
                'settlement_amount_minor' => (int) ($row->settlement_amount_minor ?? 0),
                'meet_classroom_state' => (string) ($row->meet_classroom_state ?? ''),
                'meet_failure_code' => (string) ($row->meet_failure_code ?? ''),
                'cancellation_reason' => (string) ($row->cancellation_reason ?? ''),
                'converted' => self::convertedEnrolment($row, 'preparation')
                    || self::convertedEnrolment($row, 'continuation'),
                'request_created_at' => (string) ($row->request_created_at ?? ''),
            );
            $item['reopen_eligible'] = self::reopenEligible($item, $now);
            $item['resume_eligible'] = self::resumeEligible($item);
            $item['recent_attempts'] = self::recentAttempts((int) $item['request_id']);
            $normalised[] = $item;
        }
        return $normalised;
    }

    /**
     * Submitted requests that are not booked yet but are still Academy work: the ones
     * waiting for a Teacher to answer a live offer, and the ones waiting for an accepted
     * Service Arrangement before any offer can be made. They join New introductions so
     * the ledger never hides pre-booking work.
     *
     * @return list<array<string,mixed>>
     */
    private function awaitingRows(int $limit): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $limit = max(1, min(1000, $limit));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.id request_id,r.reference_code request_reference,r.student_id,r.created_at request_created_at,
                    st.display_name student_display_name,st.first_name student_first_name,
                    st.last_name student_last_name,st.reference_code student_reference,
                    st.timezone student_timezone,
                    st.email student_email,st.phone student_phone,st.country_code student_country,
                    st.whatsapp_phone student_whatsapp,
                    cs.full_name contact_name,cs.email contact_email,
                    cs.mobile contact_mobile,cs.country contact_country,cs.whatsapp_number contact_whatsapp,
                    COALESCE(NULLIF(i.name_en,''),i.name_fa,'Instrument') instrument_name,
                    i.reference_code instrument_reference,
                    co.id course_id,COALESCE(NULLIF(co.name_en,''),NULLIF(co.name_fa,''),'') course_name,
                    co.reference_code course_reference,
                    po.id awaiting_offer_id,po.teacher_id awaiting_teacher_id,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),t.persian_name,'') teacher_name,
                    t.reference_code teacher_reference,t.timezone teacher_timezone,
                    COALESCE(ot.starts_at_utc,rt.starts_at_utc,'') starts_at_utc,
                    COALESCE(ot.instructional_ends_at_utc,rt.instructional_ends_at_utc,'') ends_at_utc
               FROM {$p}booking_requests r
               LEFT JOIN {$p}booking_request_contact_snapshots cs
                      ON cs.booking_request_id=r.id AND cs.snapshot_sequence=1
               LEFT JOIN {$p}students st ON st.id=r.student_id
               LEFT JOIN {$p}instruments i ON i.id=r.requested_instrument_id
               LEFT JOIN {$p}courses co ON co.id=r.selected_intro_course_id
               LEFT JOIN {$p}coordination_cases cc ON cc.booking_request_id=r.id
               LEFT JOIN {$p}accepted_service_arrangements asa ON asa.booking_request_id=r.id
               LEFT JOIN {$p}booking_allocation_offers po
                      ON po.booking_request_id=r.id AND po.state='pending' AND po.active_slot=1
               LEFT JOIN {$p}teachers t ON t.id=po.teacher_id
               LEFT JOIN {$p}booking_request_requested_times ot ON ot.id=po.requested_time_id
               LEFT JOIN {$p}booking_request_requested_times rt
                      ON rt.id=(SELECT rt2.id FROM {$p}booking_request_requested_times rt2
                                 WHERE rt2.booking_request_id=r.id
                                 ORDER BY rt2.sequence_number,rt2.id LIMIT 1)
              WHERE r.privacy_erased_at IS NULL
                AND r.lifecycle_status='submitted' AND r.resolution_state='unresolved'
                AND NOT EXISTS (SELECT 1 FROM {$p}booking_request_confirmations ac
                                 WHERE ac.booking_request_id=r.id)
                AND (
                    po.id IS NOT NULL
                    OR (cc.id IS NOT NULL AND r.student_id IS NOT NULL AND asa.id IS NULL)
                )
              ORDER BY COALESCE(ot.starts_at_utc,rt.starts_at_utc,r.created_at) DESC,r.id DESC
              LIMIT %d",
            $limit
        ));
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            $this->readHealth['coordination_ledger'] = 'unavailable';
            return array();
        }

        $items = array();
        foreach ($rows as $row) {
            $items[] = array(
                'request_id' => (int) $row->request_id,
                'request_reference' => (string) ($row->request_reference ?? ''),
                'student_id' => (int) ($row->student_id ?? 0),
                'student_name' => self::personName(
                    (string) ($row->student_display_name ?? ''),
                    (string) ($row->student_first_name ?? ''),
                    (string) ($row->student_last_name ?? ''),
                    (string) ($row->contact_name ?? '')
                ),
                'student_reference' => (string) ($row->student_reference ?? ''),
                'student_timezone' => (string) ($row->student_timezone ?? ''),
                'student_email' => self::recorded((string) ($row->student_email ?? ''), (string) ($row->contact_email ?? '')),
                'student_mobile' => self::recorded((string) ($row->student_phone ?? ''), (string) ($row->contact_mobile ?? '')),
                'student_whatsapp' => self::recorded(
                    self::recorded((string) ($row->student_whatsapp ?? ''), (string) ($row->contact_whatsapp ?? '')),
                    self::recorded((string) ($row->student_phone ?? ''), (string) ($row->contact_mobile ?? ''))
                ),
                'student_country' => strtoupper(self::recorded((string) ($row->student_country ?? ''), (string) ($row->contact_country ?? ''))),
                'instrument_name' => (string) $row->instrument_name,
                'instrument_reference' => (string) ($row->instrument_reference ?? ''),
                'course_id' => (int) ($row->course_id ?? 0),
                'course_name' => (string) ($row->course_name ?? ''),
                'course_reference' => (string) ($row->course_reference ?? ''),
                'teacher_name' => (string) ($row->teacher_name ?? ''),
                'teacher_reference' => (string) ($row->teacher_reference ?? ''),
                'teacher_id' => (int) ($row->awaiting_teacher_id ?? 0),
                'teacher_timezone' => (string) ($row->teacher_timezone ?? ''),
                'confirmation_id' => 0,
                'confirmation_state' => '',
                'confirmation_version' => 0,
                'starts_at_utc' => (string) ($row->starts_at_utc ?? ''),
                'ends_at_utc' => (string) ($row->ends_at_utc ?? ''),
                'intro_outcome' => '',
                'preparation_uid' => '',
                'preparation_state' => '',
                'intro_lesson_id' => 0,
                'preparation_enrolment_id' => 0,
                'continuation_enrolment_id' => 0,
                'continuation_decision' => '',
                'continuation_expires_at' => '',
                'offer_id' => 0,
                'offer_state' => '',
                'offer_expires_at' => '',
                'offer_plan_kind' => '',
                'offer_amount_due_minor' => 0,
                'offer_currency' => '',
                'settlement_count' => 0,
                'settlement_amount_minor' => 0,
                'meet_classroom_state' => '',
                'meet_failure_code' => '',
                'cancellation_reason' => '',
                'converted' => false,
                'request_created_at' => (string) ($row->request_created_at ?? ''),
                'reopen_eligible' => false,
                'awaiting_state' => self::awaitingState($row),
            );
        }
        return $items;
    }

    /**
     * Retired requests resting in the waiting list. They keep a submitted lifecycle but carry
     * `resolution_state='waiting_list'`, so they appear in no allocation, matching or
     * coordination surface. The original weekday/time facts are read from the waiting entry so
     * the operator can reactivate at the same weekly slot.
     *
     * @return list<array<string,mixed>>
     */
    private function waitingRows(int $limit): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $limit = max(1, min(1000, $limit));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.id request_id,r.reference_code request_reference,r.student_id,r.created_at request_created_at,
                    st.display_name student_display_name,st.first_name student_first_name,
                    st.last_name student_last_name,st.reference_code student_reference,
                    st.timezone student_timezone,
                    st.email student_email,st.phone student_phone,st.country_code student_country,
                    st.whatsapp_phone student_whatsapp,
                    cs.full_name contact_name,cs.email contact_email,
                    cs.mobile contact_mobile,cs.country contact_country,cs.whatsapp_number contact_whatsapp,
                    COALESCE(NULLIF(i.name_en,''),i.name_fa,'Instrument') instrument_name,
                    i.reference_code instrument_reference,
                    co.id course_id,COALESCE(NULLIF(co.name_en,''),NULLIF(co.name_fa,''),'') course_name,
                    co.reference_code course_reference,
                    we.retired_reason_code retired_reason_code,we.retired_at retired_at,
                    we.original_local_date original_local_date,we.original_local_start_time original_local_start_time,
                    we.original_timezone original_timezone,we.no_match_notified_at no_match_notified_at,
                    COALESCE(rt.starts_at_utc,'') starts_at_utc,
                    COALESCE(rt.instructional_ends_at_utc,'') ends_at_utc
               FROM {$p}booking_requests r
               INNER JOIN {$p}booking_request_waiting_entries we ON we.booking_request_id=r.id AND we.state='waiting'
               LEFT JOIN {$p}booking_request_contact_snapshots cs
                      ON cs.booking_request_id=r.id AND cs.snapshot_sequence=1
               LEFT JOIN {$p}students st ON st.id=r.student_id
               LEFT JOIN {$p}instruments i ON i.id=r.requested_instrument_id
               LEFT JOIN {$p}courses co ON co.id=r.selected_intro_course_id
               LEFT JOIN {$p}booking_request_requested_times rt
                      ON rt.id=(SELECT rt2.id FROM {$p}booking_request_requested_times rt2
                                 WHERE rt2.booking_request_id=r.id
                                 ORDER BY rt2.sequence_number,rt2.id LIMIT 1)
              WHERE r.privacy_erased_at IS NULL
                AND r.lifecycle_status='submitted' AND r.resolution_state='waiting_list'
              ORDER BY we.retired_at DESC,r.id DESC
              LIMIT %d",
            $limit
        ));
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            $this->readHealth['waiting_list_ledger'] = 'unavailable';
            return array();
        }

        $items = array();
        foreach ($rows as $row) {
            $items[] = array(
                'request_id' => (int) $row->request_id,
                'request_reference' => (string) ($row->request_reference ?? ''),
                'student_id' => (int) ($row->student_id ?? 0),
                'student_name' => self::personName(
                    (string) ($row->student_display_name ?? ''),
                    (string) ($row->student_first_name ?? ''),
                    (string) ($row->student_last_name ?? ''),
                    (string) ($row->contact_name ?? '')
                ),
                'student_reference' => (string) ($row->student_reference ?? ''),
                'student_timezone' => (string) ($row->student_timezone ?? ''),
                'student_email' => self::recorded((string) ($row->student_email ?? ''), (string) ($row->contact_email ?? '')),
                'student_mobile' => self::recorded((string) ($row->student_phone ?? ''), (string) ($row->contact_mobile ?? '')),
                'student_whatsapp' => self::recorded(
                    self::recorded((string) ($row->student_whatsapp ?? ''), (string) ($row->contact_whatsapp ?? '')),
                    self::recorded((string) ($row->student_phone ?? ''), (string) ($row->contact_mobile ?? ''))
                ),
                'student_country' => strtoupper(self::recorded((string) ($row->student_country ?? ''), (string) ($row->contact_country ?? ''))),
                'instrument_name' => (string) $row->instrument_name,
                'instrument_reference' => (string) ($row->instrument_reference ?? ''),
                'course_id' => (int) ($row->course_id ?? 0),
                'course_name' => (string) ($row->course_name ?? ''),
                'course_reference' => (string) ($row->course_reference ?? ''),
                'teacher_name' => '',
                'teacher_reference' => '',
                'teacher_id' => 0,
                'teacher_timezone' => '',
                'confirmation_id' => 0,
                'confirmation_state' => '',
                'confirmation_version' => 0,
                'starts_at_utc' => (string) ($row->starts_at_utc ?? ''),
                'ends_at_utc' => (string) ($row->ends_at_utc ?? ''),
                'intro_outcome' => '',
                'preparation_uid' => '',
                'preparation_state' => '',
                'intro_lesson_id' => 0,
                'preparation_enrolment_id' => 0,
                'continuation_enrolment_id' => 0,
                'continuation_decision' => '',
                'continuation_expires_at' => '',
                'offer_id' => 0,
                'offer_state' => '',
                'offer_expires_at' => '',
                'offer_plan_kind' => '',
                'offer_amount_due_minor' => 0,
                'offer_currency' => '',
                'settlement_count' => 0,
                'settlement_amount_minor' => 0,
                'meet_classroom_state' => '',
                'meet_failure_code' => '',
                'cancellation_reason' => '',
                'converted' => false,
                'request_created_at' => (string) ($row->request_created_at ?? ''),
                'reopen_eligible' => false,
                'awaiting_state' => '',
                'waiting_state' => 'waiting',
                'retired_reason_code' => (string) ($row->retired_reason_code ?? ''),
                'retired_at' => (string) ($row->retired_at ?? ''),
                'original_local_date' => (string) ($row->original_local_date ?? ''),
                'original_local_start_time' => (string) ($row->original_local_start_time ?? ''),
                'original_timezone' => (string) ($row->original_timezone ?? ''),
                'no_match_notified_at' => (string) ($row->no_match_notified_at ?? ''),
            );
        }
        return $items;
    }

    /**
     * Join the shared evidence the Phase 3 tables present: requested times, account state,
     * recording choice, prior-intro count, Term, expiry, Meet projection and notification
     * evidence. Every value comes from the table that owns it; this method writes nothing.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function enrichRows(array $rows): array {
        if (!$rows) return array();
        $requestIds = array_values(array_unique(array_filter(array_map(
            static fn(array $row): int => (int) ($row['request_id'] ?? 0), $rows
        ))));
        $studentIds = array_values(array_unique(array_filter(array_map(
            static fn(array $row): int => (int) ($row['student_id'] ?? 0), $rows
        ))));
        $enrolmentIds = array();
        foreach ($rows as $row) {
            foreach (array('preparation_enrolment_id', 'continuation_enrolment_id') as $field) {
                $id = (int) ($row[$field] ?? 0);
                if ($id > 0) $enrolmentIds[] = $id;
            }
        }
        $times = $this->requestedTimes($requestIds);
        $prior = $this->historicalIntroCounts($studentIds);
        $accounts = $this->accountStates($studentIds);
        $terms = $enrolmentIds ? $this->currentTerms($enrolmentIds) : array();
        $timesAvailable = $times !== null;
        $priorAvailable = $prior !== null;
        $accountsAvailable = $accounts !== null;
        $termsAvailable = !isset($this->readHealth['terms']);
        if (!$timesAvailable) $this->readHealth['requested_times'] = 'unavailable';
        if (!$priorAvailable) $this->readHealth['intro_history'] = 'unavailable';
        if (!$accountsAvailable) $this->readHealth['account_state'] = 'unavailable';
        $times ??= array();
        $prior ??= array();
        $accounts ??= array();
        $consent = new RecordingDecisionAuthorityService();
        $notifications = new NotificationDeliveryStatusReadService();
        $goldenPolicy = new GoldenHourPolicyService();
        $goldenCache = array();
        $now = gmdate('Y-m-d H:i:s');

        foreach ($rows as &$row) {
            $requestId = (int) ($row['request_id'] ?? 0);
            $studentId = (int) ($row['student_id'] ?? 0);
            $row['requested_times'] = $times[$requestId] ?? array();
            $row['requested_times_available'] = $timesAvailable;
            $row['first_requested_utc'] = (string) ($row['requested_times'][0]['starts_at_utc'] ?? '');
            $row['urgency_rank'] = self::coordinationUrgency($row, $now);
            $row['offer_history'] = array('available' => false, 'reason' => 'restricted', 'offers' => array(), 'alerts' => array());
            if ((string) ($row['awaiting_state'] ?? '') !== ''
                && current_user_can('dzn_view_booking_requests')
                && current_user_can('dzn_manage_booking_request_coordination')) {
                try {
                    $intake = (new EnrolmentWorkspaceReadService())->bookingIntake($requestId);
                    if (is_array($intake)) {
                        $row['offer_history'] = array(
                            'available' => true,
                            'reason' => null,
                            'offers' => (array) ($intake['offers'] ?? array()),
                            'alerts' => (array) ($intake['alerts'] ?? array()),
                        );
                    }
                } catch (\Throwable) {
                    // The Academy caps do not always include the booking-view cap; the row is still
                    // usable and the history stays explicitly unavailable rather than fabricated.
                    $row['offer_history']['reason'] = 'unavailable';
                    $this->readHealth['offer_history'] = 'unavailable';
                }
            }
            if (!$priorAvailable) {
                $row['prior_intro_count'] = null;
                $row['prior_intro_label'] = 'Introduction history unavailable';
            } else {
                $row['prior_intro_count'] = max(0, (int) ($prior[$studentId] ?? 0) - 1);
                $row['prior_intro_label'] = $row['prior_intro_count'] === 0
                    ? 'First introduction'
                    : (string) $row['prior_intro_count'] . ' prior introduction' . ((int) $row['prior_intro_count'] === 1 ? '' : 's');
            }

            $account = $accountsAvailable
                ? ($accounts[$studentId] ?? array('key' => 'none', 'label' => 'No account yet'))
                : array('key' => 'unavailable', 'label' => 'Account state unavailable');
            $row['account_state'] = $account['key'];
            $row['account_state_label'] = $account['label'];
            try {
                $explicit = $studentId > 0 && $consent->hasExplicitStudentRecordingDecision($studentId);
                $row['recording_consent'] = $explicit;
                $row['recording_consent_label'] = $explicit ? 'Recording choice recorded' : 'Default recording · no explicit choice';
            } catch (\Throwable) {
                $row['recording_consent'] = null;
                $row['recording_consent_label'] = 'Recording choice unavailable';
                $this->readHealth['recording_consent'] = 'unavailable';
            }

            $enrolmentId = max((int) ($row['preparation_enrolment_id'] ?? 0), (int) ($row['continuation_enrolment_id'] ?? 0));
            $term = $enrolmentId > 0 && $termsAvailable ? ($terms[$enrolmentId] ?? null) : null;
            $row['term_available'] = $termsAvailable;
            $row['term_id'] = $term === null ? 0 : (int) $term['id'];
            $row['term_reference'] = $term === null ? '' : (string) ($term['reference_code'] ?? '');
            $row['term_sequence'] = $term === null ? 0 : (int) ($term['sequence_number'] ?? 0);
            $row['term_status'] = $term === null ? '' : (string) ($term['status'] ?? '');

            $expiry = trim((string) ($row['continuation_expires_at'] ?? ''));
            if ($expiry === '') $expiry = self::continuationExpiry((string) ($row['ends_at_utc'] ?? ''));
            $row['expiry_at'] = $expiry;
            $remaining = self::remainingDays($expiry, $now);
            $row['expiry_remaining_days'] = $remaining;
            $row['expiry_label'] = self::expiryLabel($expiry, $now);

            $evidence = array('available' => false);
            $evidenceAvailable = false;
            if ($requestId > 0 && (string) ($row['awaiting_state'] ?? '') === '') {
                try {
                    $evidence = $notifications->forBookingRequest($requestId);
                    $evidenceAvailable = (bool) ($evidence['available'] ?? true);
                    if (!$evidenceAvailable) $this->readHealth['notification_evidence'] = 'unavailable';
                } catch (\Throwable) {
                    $evidence = array('available' => false);
                    $evidenceAvailable = false;
                    $this->readHealth['notification_evidence'] = 'unavailable';
                }
            }
            $row['notification_evidence_available'] = $evidenceAvailable;
            $row['delivery_evidence'] = self::notificationEvidence($evidence, 'confirmed', $evidenceAvailable);
            $row['reminder_evidence'] = self::reminderEvidence($evidence, (string) ($row['starts_at_utc'] ?? ''), $now, $evidenceAvailable);
            $row['payment_link_evidence'] = self::notificationEvidence($evidence, 'post_intro_invitation', $evidenceAvailable);

            $pending = max(0, (int) ($row['offer_amount_due_minor'] ?? 0) - (int) ($row['settlement_amount_minor'] ?? 0));
            $row['pending_amount_minor'] = $pending;
            $row['pending_amount_label'] = self::amountLabel($pending, (string) ($row['offer_currency'] ?? ''));

            $meet = self::meetState((string) ($row['confirmation_state'] ?? ''), (string) ($row['meet_classroom_state'] ?? ''), (string) ($row['meet_failure_code'] ?? ''));
            $row['meet_state'] = $meet['key'];
            $row['meet_state_label'] = $meet['label'];

            $start = (string) ($row['starts_at_utc'] ?? '');
            $row['golden_hour'] = self::goldenHour($goldenPolicy, $start, $goldenCache, (string) ($row['ends_at_utc'] ?? ''));
        }
        unset($row);
        return $rows;
    }

    /**
     * @param list<int> $requestIds
     * @return array<int,list<array<string,mixed>>>|null null when the source could not be read
     */
    private function requestedTimes(array $requestIds): ?array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $ids = array_values(array_filter(array_unique($requestIds), static fn(int $id): bool => $id > 0));
        if (!$ids) return array();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id time_id,booking_request_id,sequence_number,local_date,local_start_time,timezone,starts_at_utc
               FROM {$p}booking_request_requested_times
              WHERE booking_request_id IN ({$placeholders})
              ORDER BY booking_request_id,sequence_number,id",
            ...$ids
        ));
        if ($wpdb->last_error !== '' || !is_array($rows)) return null;
        $times = array();
        foreach ($rows as $row) {
            $requestId = (int) $row->booking_request_id;
            if (count($times[$requestId] ?? array()) >= 3) continue;
            $times[$requestId][] = array(
                'id' => (int) ($row->time_id ?? 0),
                'sequence' => (int) $row->sequence_number,
                'local_date' => (string) ($row->local_date ?? ''),
                'local_time' => (string) ($row->local_start_time ?? ''),
                'timezone' => (string) ($row->timezone ?? ''),
                'starts_at_utc' => (string) ($row->starts_at_utc ?? ''),
            );
        }
        return $times;
    }

    /**
     * @param list<int> $studentIds
     * @return array<int,int>|null null when the source could not be read
     */
    private function historicalIntroCounts(array $studentIds): ?array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $ids = array_values(array_filter(array_unique($studentIds), static fn(int $id): bool => $id > 0));
        if (!$ids) return array();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT student_id,COUNT(*) total FROM {$p}booking_requests
              WHERE privacy_erased_at IS NULL AND student_id IN ({$placeholders})
              GROUP BY student_id",
            ...$ids
        ));
        if ($wpdb->last_error !== '' || !is_array($rows)) return null;
        $counts = array();
        foreach ($rows as $row) $counts[(int) $row->student_id] = (int) $row->total;
        return $counts;
    }

    /**
     * Account activation is the canonical principal link; the claim invitation is the
     * pre-activation evidence. Neither is inferred from a mailto address.
     *
     * @param list<int> $studentIds
     * @return array<int,array{key:string,label:string}>|null null when the source could not be read
     */
    private function accountStates(array $studentIds): ?array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $ids = array_values(array_filter(array_unique($studentIds), static fn(int $id): bool => $id > 0));
        if (!$ids) return array();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $linked = $wpdb->get_results($wpdb->prepare(
            "SELECT student_id FROM {$p}student_principal_links
              WHERE status='active' AND active_slot=1 AND revoked_at IS NULL AND student_id IN ({$placeholders})
              GROUP BY student_id",
            ...$ids
        ));
        if ($wpdb->last_error !== '' || !is_array($linked)) return null;
        $states = array();
        foreach ($linked as $row) $states[(int) $row->student_id] = array('key' => 'active', 'label' => 'Account active');
        $invitations = $wpdb->get_results($wpdb->prepare(
            "SELECT student_id,state FROM {$p}student_account_claim_invitations
              WHERE student_id IN ({$placeholders}) ORDER BY id DESC",
            ...$ids
        ));
        if ($wpdb->last_error !== '' || !is_array($invitations)) return null;
        foreach ($invitations as $row) {
            $studentId = (int) $row->student_id;
            if (isset($states[$studentId])) continue;
            $state = (string) $row->state;
            $states[$studentId] = match ($state) {
                'active' => array('key' => 'invited', 'label' => 'Invitation active'),
                'claimed' => array('key' => 'claimed', 'label' => 'Account claimed'),
                'revoked' => array('key' => 'revoked', 'label' => 'Invitation revoked'),
                default => array('key' => 'none', 'label' => 'No account yet'),
            };
        }
        return $states;
    }

    /** The frozen continuation expiry or the current five-week rule, never a second policy. */
    public static function continuationExpiry(string $endsAtUtc): string {
        $ends = trim($endsAtUtc);
        if ($ends === '') return '';
        try {
            return CanonicalContinuationRule::expiresAt($ends);
        } catch (\Throwable) {
            return '';
        }
    }

    /** Whole UTC days between now and an expiry instant; negative once it has passed. */
    public static function remainingDays(string $expiryAtUtc, ?string $now = null): int {
        $expiry = trim($expiryAtUtc);
        if ($expiry === '') return 0;
        $now = $now ?? gmdate('Y-m-d H:i:s');
        $expiryTs = strtotime($expiry . ' UTC');
        $nowTs = strtotime($now . ' UTC');
        if ($expiryTs === false || $nowTs === false) return 0;
        return (int) floor(($expiryTs - $nowTs) / 86400);
    }

    public static function expiryLabel(string $expiryAtUtc, ?string $now = null): string {
        $expiry = trim($expiryAtUtc);
        if ($expiry === '') return 'No expiry recorded';
        $now = $now ?? gmdate('Y-m-d H:i:s');
        $expiryTs = strtotime($expiry . ' UTC');
        $nowTs = strtotime($now . ' UTC');
        if ($expiryTs === false || $nowTs === false) return 'Expiry unavailable';
        $seconds = $expiryTs - $nowTs;
        if ($seconds < 0) {
            $days = (int) floor(abs($seconds) / 86400);
            return $days < 1 ? 'Expired' : 'Expired ' . $days . ' d ago';
        }
        if ($seconds < 86400) return 'Expires today';
        return (int) floor($seconds / 86400) . ' d left';
    }

    /** @param array{summary?:array<string,int>,rows?:list<array<string,mixed>>,available?:bool} $evidence */
    public static function notificationEvidence(array $evidence, string $eventKey, ?bool $sourceAvailable = null): array {
        $available = $sourceAvailable ?? (bool) ($evidence['available'] ?? true);
        if (!$available) {
            return array('key' => 'unavailable', 'label' => 'Evidence unavailable', 'confirmed' => false, 'at' => '');
        }
        foreach ((array) ($evidence['rows'] ?? array()) as $row) {
            if (!is_array($row) || (string) ($row['event_key'] ?? '') !== $eventKey) continue;
            $category = (string) ($row['category'] ?? '');
            $labels = array(
                NotificationDeliveryStatusReadService::DELIVERY_CONFIRMED => 'Delivered · confirmed by delivery evidence',
                NotificationDeliveryStatusReadService::HANDED_OFF => 'Handed off · delivery not confirmed',
                NotificationDeliveryStatusReadService::QUEUED => 'Queued',
                NotificationDeliveryStatusReadService::FAILED => 'Failed',
                NotificationDeliveryStatusReadService::PORTAL_RECORDED => 'Recorded in the portal',
                NotificationDeliveryStatusReadService::CLOSED => 'Closed',
            );
            return array(
                'key' => $category,
                'label' => $labels[$category] ?? 'Evidence unavailable',
                'confirmed' => $category === NotificationDeliveryStatusReadService::DELIVERY_CONFIRMED,
                'at' => (string) ($row['delivery_confirmed_at'] ?? $row['handed_off_at'] ?? $row['updated_at'] ?? ''),
            );
        }
        return array('key' => 'missing', 'label' => 'No evidence yet', 'confirmed' => false, 'at' => '');
    }

    /** A reminder is due inside the existing 24-hour window; no evidence means it is not sent. */
    public static function reminderEvidence(array $evidence, string $startsAtUtc, ?string $now = null, ?bool $sourceAvailable = null): array {
        $found = self::notificationEvidence($evidence, 'intro_reminder', $sourceAvailable);
        if ($found['key'] !== 'missing') return $found;
        $start = trim($startsAtUtc);
        if ($start === '') return array('key' => 'not_scheduled', 'label' => 'Not scheduled', 'confirmed' => false, 'at' => '');
        $now = $now ?? gmdate('Y-m-d H:i:s');
        $startTs = strtotime($start . ' UTC');
        $nowTs = strtotime($now . ' UTC');
        if ($startTs === false || $nowTs === false) return array('key' => 'unavailable', 'label' => 'Reminder unavailable', 'confirmed' => false, 'at' => '');
        if ($startTs <= $nowTs) return array('key' => 'past', 'label' => 'Reminder window passed', 'confirmed' => false, 'at' => '');
        if ($startTs - $nowTs <= 86400) return array('key' => 'due_unsent', 'label' => 'Due · not sent', 'confirmed' => false, 'at' => '');
        return array('key' => 'not_due', 'label' => 'Not due', 'confirmed' => false, 'at' => '');
    }

    /** @return array{key:string,label:string} */
    public static function meetState(string $confirmationState, string $classroomState, string $failureCode): array {
        $confirmationState = trim($confirmationState);
        if ($confirmationState === '') return array('key' => 'none', 'label' => 'Not booked');
        if ($confirmationState === 'cancelled') return array('key' => 'cancelled', 'label' => 'Cancelled');
        if (in_array($classroomState, array('ready', 'rescheduled'), true)) return array('key' => 'ready', 'label' => 'Meet ready');
        if ($classroomState === 'provisioning') return array('key' => 'queued', 'label' => 'Projection queued');
        if (in_array($classroomState, array('failed', 'blocked'), true)) {
            return array('key' => 'blocked', 'label' => $failureCode !== '' ? 'Projection blocked · ' . $failureCode : 'Projection blocked');
        }
        if ($confirmationState === 'pending_projection') return array('key' => 'queued', 'label' => 'Projection queued');
        if (in_array($confirmationState, array('retryable', 'failed'), true)) {
            return array('key' => 'retryable', 'label' => $failureCode !== '' ? 'Projection retryable · ' . $failureCode : 'Projection retryable');
        }
        if ($confirmationState === 'awaiting_conference') return array('key' => 'awaiting_conference', 'label' => 'Awaiting conference');
        if ($confirmationState === 'awaiting_payment') return array('key' => 'awaiting_payment', 'label' => 'Awaiting intro payment');
        if ($confirmationState === 'confirmed') return array('key' => 'confirmed', 'label' => 'Confirmed · no Meet room');
        return array('key' => 'unknown', 'label' => 'Projection state unavailable');
    }

    /**
     * The existing global Iran golden-hour policy evaluated at the confirmed instant.
     * This is the same projection standard classes and Teacher availability use, not an
     * introduction-specific rule.
     *
     * @param array<string,array<string,mixed>> $cache
     * @return array{key:string,label:string}
     */
    public static function goldenHour(GoldenHourPolicyService $policy, string $startsAtUtc, array &$cache = array(), string $endsAtUtc = ''): array {
        $start = trim($startsAtUtc);
        if ($start === '') return array('key' => 'not_scheduled', 'label' => 'Golden hour · not scheduled');
        // Policy versions may change inside one UTC day. Cache by the class start instant so a
        // later class never inherits an earlier class's resolved policy, and never the read time.
        if (!array_key_exists($start, $cache)) {
            try {
                $cache[$start] = $policy->effectiveBonusAt($start);
            } catch (\Throwable) {
                $cache[$start] = null;
            }
        }
        return self::goldenHourLabel((array) ($cache[$start] ?? array()), $start, $endsAtUtc);
    }

    /**
     * The badge decision for one class interval.
     *
     * The policy summary alone is not enough: a policy is enabled for a day while its windows cover
     * only part of that day. This asks the existing eligibility calculator which rates actually
     * intersect the confirmed class, so an out-of-window class is not labelled golden.
     *
     * @param array<string,mixed> $bonus `GoldenHourPolicyService::effectiveBonusAt()` summary
     * @return array{key:string,label:string}
     */
    public static function goldenHourLabel(array $bonus, string $startsAtUtc, string $endsAtUtc = ''): array {
        $start = trim($startsAtUtc);
        if ($start === '') return array('key' => 'not_scheduled', 'label' => 'Golden hour · not scheduled');
        if (!array_key_exists('enabled', $bonus)) return array('key' => 'unavailable', 'label' => 'Golden hour unavailable');
        if (empty($bonus['enabled'])) return array('key' => 'no', 'label' => 'Not a golden hour');
        $end = trim($endsAtUtc);
        if ($end === '' || $end <= $start) {
            // A call site without the end still asks about the class instant, not the whole day.
            $end = gmdate('Y-m-d H:i:s', strtotime($start . ' UTC') + 60);
        }
        $timezone = (string) ($bonus['timezone'] ?? GoldenHourRule::GLOBAL_IRAN_TIMEZONE);
        try {
            $eligibility = GoldenHourCalculator::eligibility(
                $start,
                $end,
                (array) ($bonus['rules'] ?? array()),
                $timezone,
                'Academy golden-hour badge'
            );
        } catch (\Throwable) {
            return array('key' => 'unavailable', 'label' => 'Golden hour unavailable');
        }
        $rates = array_keys((array) ($eligibility['seconds_by_basis_points'] ?? array()));
        $rates = array_values(array_unique(array_map('intval', $rates)));
        sort($rates, SORT_NUMERIC);
        if ($rates === array()) return array('key' => 'no', 'label' => 'Not a golden hour');
        $labels = array_map(static fn(int $points): string => GoldenHourRule::percentageLabel($points), $rates);
        return array('key' => 'yes', 'label' => 'Golden hour · ' . implode('/', $labels) . '%');
    }

    public static function amountLabel(int $minor, string $currency): string {
        if ($minor < 1) return 'No pending amount';
        $currency = strtoupper(trim($currency));
        return number_format($minor / 100, 2, '.', ',') . ($currency !== '' ? ' ' . $currency : '');
    }

    /**
     * Coordination urgency: a request that still needs a Teacher outranks one waiting for
     * an offered Teacher, and a requested time inside the next 24 hours (or passed)
     * outranks one further out. Pure so the ordering is testable without a database.
     *
     * @param array<string,mixed> $row
     */
    public static function coordinationUrgency(array $row, ?string $now = null): int {
        $now = $now ?? gmdate('Y-m-d H:i:s');
        $nowTs = strtotime($now . ' UTC');
        $first = trim((string) ($row['first_requested_utc'] ?? ''));
        $firstTs = $first !== '' ? strtotime($first . ' UTC') : false;
        $soon = $firstTs !== false && $nowTs !== false && $firstTs <= $nowTs + 86400;
        $needs = (string) ($row['awaiting_state'] ?? '') === 'needs_teacher';
        return ($needs ? 0 : 2) + ($soon ? 0 : 1);
    }

    /** @param list<array<string,mixed>> $rows */
    private static function sortCoordination(array &$rows): void {
        $now = gmdate('Y-m-d H:i:s');
        usort($rows, static function (array $a, array $b) use ($now): int {
            $urgency = self::coordinationUrgency($a, $now) <=> self::coordinationUrgency($b, $now);
            if ($urgency !== 0) return $urgency;
            $left = (string) ($a['first_requested_utc'] ?? '');
            $right = (string) ($b['first_requested_utc'] ?? '');
            if ($left === '' && $right !== '') return 1;
            if ($left !== '' && $right === '') return -1;
            if ($left !== $right) return strcmp($left, $right);
            return (int) ($a['request_id'] ?? 0) <=> (int) ($b['request_id'] ?? 0);
        });
    }

    /** @param list<array<string,mixed>> $rows */
    private static function sortSoonestFirst(array &$rows): void {
        usort($rows, static function (array $a, array $b): int {
            $left = (string) ($a['starts_at_utc'] ?? '');
            $right = (string) ($b['starts_at_utc'] ?? '');
            if ($left === '' && $right !== '') return 1;
            if ($left !== '' && $right === '') return -1;
            if ($left !== $right) return strcmp($left, $right);
            return (int) ($a['request_id'] ?? 0) <=> (int) ($b['request_id'] ?? 0);
        });
    }

    /**
     * Whether one linked enrolment represents a real conversion rather than an unpaid reservation.
     *
     * The continuation authority creates the canonical enrolment in `authorised` state before
     * payment; only activation moves it to `current`. Counting that provisional row as converted
     * would remove the introduction from Completed while its payment is still pending.
     */
    private static function convertedEnrolment(object $row, string $prefix): bool {
        if ((int) ($row->{$prefix . '_enrolment_id'} ?? 0) < 1) return false;
        $model = (string) ($row->{$prefix . '_enrolment_model'} ?? '');
        $state = (string) ($row->{$prefix . '_enrolment_lifecycle'} ?? '');
        $status = (string) ($row->{$prefix . '_enrolment_status'} ?? '');
        if ($model === 'canonical_student_course_v1') {
            return in_array($state, array('current', 'paused', 'closed'), true);
        }
        return $status === 'active';
    }

    /**
     * The newest Term per enrolment, by sequence then id.
     *
     * @param list<int> $enrolmentIds
     * @return array<int,array<string,mixed>>
     */
    private function currentTerms(array $enrolmentIds): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $ids = array_values(array_filter(array_unique($enrolmentIds), static fn(int $id): bool => $id > 0));
        if (!$ids) return array();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.id,t.enrolment_id,t.reference_code,t.sequence_number,t.status,
                    t.lesson_allocation,t.replacement_allowance
               FROM {$p}terms t
               INNER JOIN (
                    SELECT enrolment_id,MAX(sequence_number) sequence_number
                      FROM {$p}terms
                     WHERE archived_at IS NULL AND enrolment_id IN ({$placeholders})
                     GROUP BY enrolment_id
               ) latest ON latest.enrolment_id=t.enrolment_id AND latest.sequence_number=t.sequence_number
              WHERE t.archived_at IS NULL
              ORDER BY t.enrolment_id,t.id DESC",
            ...$ids
        ));
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            $this->readHealth['terms'] = 'unavailable';
            return array();
        }
        $terms = array();
        foreach ($rows as $row) {
            $enrolmentId = (int) $row->enrolment_id;
            if (!isset($terms[$enrolmentId])) {
                $terms[$enrolmentId] = array(
                    'id' => (int) $row->id,
                    'reference_code' => (string) ($row->reference_code ?? ''),
                    'sequence_number' => (int) $row->sequence_number,
                    'status' => (string) $row->status,
                    'lesson_allocation' => (int) $row->lesson_allocation,
                    'replacement_allowance' => (int) $row->replacement_allowance,
                );
            }
        }
        return $terms;
    }

    /**
     * The one session-progress composition for each Term.
     *
     * This replaces the earlier "completed OR lifecycle completed + replacement" aggregate with a
     * single row set that the 12-session visual and the row count both consume. The formula is in
     * AcademyTermProgress: canonical lifecycle state when present, legacy `status` otherwise, and
     * the effective canonical delivery outcome for absence. It is not a second projection beside
     * the Enrolment workspace's count; it is the Academy's read of the same lesson truth.
     *
     * @param list<int> $termIds
     * @return array<int,list<array<string,mixed>>>
     */
    private function termLessons(array $termIds): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $ids = array_values(array_filter(array_unique($termIds), static fn(int $id): bool => $id > 0));
        if (!$ids) return array();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT l.id lesson_id,l.term_id,l.lesson_type,l.lifecycle_state,l.status,
                    COALESCE(l.canonical_sequence,l.sequence_number,0) sequence,
                    o.outcome_code,o.attendance_state,o.delivery_state,
                    sv.starts_at_utc,sv.ends_at_utc,sv.local_wall_date,sv.local_wall_time,sv.schedule_timezone,sv.duration_minutes,
                    lsv.starts_at_utc legacy_starts_at_utc,lsv.ends_at_utc legacy_ends_at_utc,
                    lsv.local_wall_date legacy_local_wall_date,lsv.local_wall_time legacy_local_wall_time,
                    lsv.schedule_timezone legacy_schedule_timezone,
                    (SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions v2 WHERE v2.lesson_id=l.id) canonical_version_count,
                    (SELECT COUNT(*) FROM {$p}lesson_schedule_versions v3 WHERE v3.lesson_id=l.id) legacy_version_count
               FROM {$p}lessons l
               LEFT JOIN {$p}canonical_lesson_delivery_outcomes o
                      ON o.lesson_id=l.id AND o.applicable_slot=1
               LEFT JOIN {$p}canonical_lesson_schedule_versions sv
                      ON sv.lesson_id=l.id AND sv.applicable_slot=1 AND sv.superseded_at IS NULL
               LEFT JOIN {$p}lesson_schedule_versions lsv
                      ON lsv.id=l.current_schedule_version_id AND lsv.superseded_at IS NULL
              WHERE l.archived_at IS NULL AND l.term_id IN ({$placeholders})
              ORDER BY l.term_id,l.canonical_sequence,l.sequence_number,l.id",
            ...$ids
        ));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($rows)) {
            $this->readHealth['term_lessons'] = 'unavailable';
            return array();
        }
        $lessons = array();
        foreach ($rows as $row) {
            $state = trim((string) ($row->lifecycle_state ?? ''));
            if ($state === '') $state = (string) ($row->status ?? '');
            $starts = trim((string) ($row->starts_at_utc ?? ''));
            if ($starts === '') $starts = trim((string) ($row->legacy_starts_at_utc ?? ''));
            $ends = trim((string) ($row->ends_at_utc ?? ''));
            if ($ends === '') $ends = trim((string) ($row->legacy_ends_at_utc ?? ''));
            $localDate = trim((string) ($row->local_wall_date ?? ''));
            if ($localDate === '') $localDate = trim((string) ($row->legacy_local_wall_date ?? ''));
            $localTime = trim((string) ($row->local_wall_time ?? ''));
            if ($localTime === '') $localTime = trim((string) ($row->legacy_local_wall_time ?? ''));
            $zone = trim((string) ($row->schedule_timezone ?? ''));
            if ($zone === '') $zone = trim((string) ($row->legacy_schedule_timezone ?? ''));
            $versionCount = (int) ($row->canonical_version_count ?? 0) > 0
                ? (int) $row->canonical_version_count
                : (int) ($row->legacy_version_count ?? 0);
            $lessons[(int) $row->term_id][] = array(
                'lesson_id' => (int) $row->lesson_id,
                'lesson_type' => (string) ($row->lesson_type ?? 'standard'),
                'state' => $state,
                'status' => (string) ($row->status ?? ''),
                'sequence' => (int) ($row->sequence ?? 0),
                'outcome_code' => (string) ($row->outcome_code ?? ''),
                'attendance_state' => (string) ($row->attendance_state ?? ''),
                'delivery_state' => (string) ($row->delivery_state ?? ''),
                'starts_at_utc' => $starts,
                'ends_at_utc' => $ends,
                'local_date' => $localDate,
                'local_time' => $localTime,
                'timezone' => $zone,
                'version_count' => $versionCount,
            );
        }
        return $lessons;
    }

    /**
     * The existing commercial funding authority, read per Term. `null` means "no funding plan",
     * which preserves the academic allocation exactly as the lesson issuance guard does.
     *
     * @param list<int> $termIds
     * @return array<int,?int>
     */
    private function termFunding(array $termIds): array {
        global $wpdb;
        $funding = array();
        foreach (array_values(array_filter(array_unique($termIds), static fn(int $id): bool => $id > 0)) as $termId) {
            try {
                $funding[$termId] = CommercialTermFundingService::standardAllowance($termId);
                // WordPress returns null from a failed query as well as from a missing plan. Keep
                // the failed read distinct so "no plan" still preserves full allocation while a
                // database failure stays unknown instead of silently funding every session.
                if ((string) ($wpdb->last_error ?? '') !== '') {
                    $funding[$termId] = null;
                    $this->readHealth['term_funding'] = 'unavailable';
                }
            } catch (\Throwable) {
                $funding[$termId] = null;
                $this->readHealth['term_funding'] = 'unavailable';
            }
        }
        return $funding;
    }

    /**
     * Every Term of each enrolment, newest sequence last, for the renewal caption and history.
     * This is stored Term history, never a renewal automation state.
     *
     * @param list<int> $enrolmentIds
     * @return array<int,list<array<string,string>>>
     */
    private function termHistory(array $enrolmentIds): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $ids = array_values(array_filter(array_unique($enrolmentIds), static fn(int $id): bool => $id > 0));
        if (!$ids) return array();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT enrolment_id,sequence_number,status,starts_at,ends_at
               FROM {$p}terms
              WHERE archived_at IS NULL AND enrolment_id IN ({$placeholders})
              ORDER BY enrolment_id,sequence_number,id",
            ...$ids
        ));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($rows)) {
            $this->readHealth['term_history'] = 'unavailable';
            return array();
        }
        $history = array();
        foreach ($rows as $row) {
            $history[(int) $row->enrolment_id][] = array(
                'sequence_number' => (int) $row->sequence_number,
                'status' => (string) $row->status,
                'starts_at' => (string) ($row->starts_at ?? ''),
                'ends_at' => (string) ($row->ends_at ?? ''),
            );
        }
        return $history;
    }

    /**
     * Historical imports record their completed classes in the audit evidence, not
     * in a schedule. The same evidence bootstrap uses for the desk is read here.
     *
     * @param list<int> $enrolmentIds
     * @return array<int,int>
     */
    private function importedProgress(array $enrolmentIds): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $ids = array_values(array_filter(array_unique($enrolmentIds), static fn(int $id): bool => $id > 0));
        if (!$ids) return array();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT aggregate_id,safe_detail
               FROM {$p}platform_audit_events
              WHERE aggregate_type='enrolment'
                AND event_type='enrolment.historical_import'
                AND aggregate_id IN ({$placeholders})
              ORDER BY id ASC",
            ...$ids
        ));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($rows)) {
            $this->readHealth['imported_progress'] = 'unavailable';
            return array();
        }
        $imports = array();
        foreach ($rows as $row) {
            $detail = json_decode((string) $row->safe_detail, true);
            $imports[(int) $row->aggregate_id] = is_array($detail) ? (int) ($detail['completed_classes'] ?? 0) : 0;
        }
        return $imports;
    }

    /**
     * The next scheduled class per enrolment across canonical and legacy schedules.
     *
     * Both schedule truths can hold a current row for one lesson. The union is therefore deduped
     * by lesson id with canonical preference before the next occurrence is chosen, and only the
     * current Term's lessons can supply it. An older Term's future class never becomes "next".
     *
     * @param list<int> $enrolmentIds
     * @param array<int,array<string,mixed>> $terms
     * @return array<int,array{starts_at_utc:string,schedule_timezone:string,lesson_id:int}>
     */
    private function nextClasses(array $enrolmentIds, array $terms): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $ids = array_values(array_filter(array_unique($enrolmentIds), static fn(int $id): bool => $id > 0));
        if (!$ids) return array();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        // The canonical schedule is selected first, before the future/status filter. Selecting
        // the next class from a raw union could let a legacy future row speak for a lesson whose
        // canonical occurrence is already past; the legacy branch is therefore only for lessons
        // with no canonical applicable version at all. The future/status filters run after the
        // canonical choice, so a past canonical occurrence can never fall through to legacy.
        $sql = "SELECT l.enrolment_id,l.id lesson_id,l.term_id,sv.starts_at_utc,sv.schedule_timezone,
                       COALESCE(l.lifecycle_state,l.status) state,'canonical' source
                  FROM {$p}lessons l
                  INNER JOIN {$p}canonical_lesson_schedule_versions sv
                          ON sv.lesson_id=l.id AND sv.superseded_at IS NULL AND sv.applicable_slot=1
                 WHERE l.archived_at IS NULL AND l.enrolment_id IN ({$placeholders})
                UNION ALL
                SELECT l.enrolment_id,l.id lesson_id,l.term_id,sv.starts_at_utc,sv.schedule_timezone,
                       COALESCE(l.lifecycle_state,l.status) state,'legacy' source
                  FROM {$p}lessons l
                  INNER JOIN {$p}lesson_schedule_versions sv
                          ON sv.id=l.current_schedule_version_id AND sv.superseded_at IS NULL
                 WHERE l.archived_at IS NULL AND l.enrolment_id IN ({$placeholders})
                   AND NOT EXISTS (SELECT 1 FROM {$p}canonical_lesson_schedule_versions cv
                                    WHERE cv.lesson_id=l.id AND cv.applicable_slot=1 AND cv.superseded_at IS NULL)";
        $params = array_merge($ids, $ids);
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$params));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($rows)) {
            $this->readHealth['next_classes'] = 'unavailable';
            return array();
        }
        // Canonical wins for the same lesson; two schedule truths describe one occurrence.
        $deduped = array();
        foreach ($rows as $row) {
            $lessonId = (int) $row->lesson_id;
            $rank = (string) $row->source === 'canonical' ? 0 : 1;
            if (!isset($deduped[$lessonId]) || $rank < $deduped[$lessonId]['rank']) {
                $deduped[$lessonId] = array(
                    'rank' => $rank,
                    'enrolment_id' => (int) $row->enrolment_id,
                    'term_id' => (int) $row->term_id,
                    'school' => $row,
                );
            }
        }
        $next = array();
        $now = gmdate('Y-m-d H:i:s');
        foreach ($deduped as $entry) {
            $enrolmentId = (int) $entry['enrolment_id'];
            $termId = (int) $entry['term_id'];
            $currentTerm = (int) ($terms[$enrolmentId]['id'] ?? 0);
            // Current-Term-only: a future class in an older Term is history, not the next class.
            if ($currentTerm > 0 && $termId !== $currentTerm) continue;
            if ($currentTerm < 1 && $termId > 0) continue;
            $row = $entry['school'];
            if (!in_array((string) ($row->state ?? ''), array('authorised', 'scheduled'), true)) continue;
            if ((string) $row->starts_at_utc < $now) continue;
            if (isset($next[$enrolmentId]) && (string) $next[$enrolmentId]['starts_at_utc'] <= (string) $row->starts_at_utc) continue;
            $next[$enrolmentId] = array(
                'starts_at_utc' => (string) $row->starts_at_utc,
                'schedule_timezone' => (string) ($row->schedule_timezone ?? ''),
                'lesson_id' => (int) $row->lesson_id,
            );
        }
        return $next;
    }

    /**
     * The classes of each enrolment's current Term, earliest first, with their current status.
     *
     * Current-Term-only was approved for the enrolment expansion. A `legacy_phase1` enrolment stays
     * readable: it has no canonical Term, so its legacy lessons and legacy schedule pointer are
     * shown. A lesson in an older Term is history and never appears here.
     *
     * Both schedule truths can describe one lesson; the row is deduped by lesson id with canonical
     * preference. A current-Term lesson with no schedule in either truth is excluded from the list
     * and counted as an integrity warning: it is neither invented as a session nor silently
     * presented as scheduled.
     *
     * @param list<int> $enrolmentIds
     * @param array<int,array<string,mixed>> $terms
     * @return array{classes:array<int,list<array<string,mixed>>>,integrity:array<int,array{stray_unscheduled:int,legacy_canonical_duplicates:int}>}
     */
    private function classesForEnrolments(array $enrolmentIds, array $terms): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $ids = array_values(array_filter(array_unique($enrolmentIds), static fn(int $id): bool => $id > 0));
        if (!$ids) return array('classes' => array(), 'integrity' => array());
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT l.id,l.uid lesson_uid,l.enrolment_id,l.term_id,l.lesson_type,l.lifecycle_state,l.status,l.record_model,
                    l.canonical_sequence,l.sequence_number,l.teacher_assignment_id,l.current_schedule_version_id,
                    COALESCE(ta.teacher_id,l.teacher_id) teacher_id,
                    t.sequence_number term_sequence,
                    sv.id schedule_version_id,sv.starts_at_utc,sv.ends_at_utc,sv.duration_minutes,
                    sv.local_wall_date,sv.local_wall_time,sv.schedule_timezone,
                    lsv.id legacy_schedule_version_id,lsv.starts_at_utc legacy_starts_at_utc,lsv.ends_at_utc legacy_ends_at_utc,
                    lsv.local_wall_date legacy_local_wall_date,lsv.local_wall_time legacy_local_wall_time,
                    lsv.schedule_timezone legacy_schedule_timezone,
                    legacy_latest.id legacy_latest_version_id,legacy_latest.starts_at_utc legacy_latest_starts_at_utc,
                    legacy_latest.ends_at_utc legacy_latest_ends_at_utc,legacy_latest.local_wall_date legacy_latest_local_wall_date,
                    legacy_latest.local_wall_time legacy_latest_local_wall_time,legacy_latest.schedule_timezone legacy_latest_schedule_timezone,
                    (SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions v2 WHERE v2.lesson_id=l.id) canonical_version_count,
                    (SELECT COUNT(*) FROM {$p}lesson_schedule_versions v3 WHERE v3.lesson_id=l.id) legacy_version_count,
                    latest.id latest_schedule_version_id,latest.starts_at_utc latest_starts_at_utc,latest.ends_at_utc latest_ends_at_utc,
                    latest.local_wall_date latest_local_wall_date,latest.local_wall_time latest_local_wall_time,latest.schedule_timezone latest_schedule_timezone,
                    o.outcome_code,o.attendance_state,
                    ac.id attendance_case_id,ac.state attendance_case_state,ac.case_version attendance_case_version,
                    (SELECT ob.id FROM {$p}canonical_academy_obligations ob WHERE ob.source_lesson_id=l.id AND ob.state='owed' ORDER BY ob.id ASC LIMIT 1) academy_obligation_id,
                    (SELECT rl.id FROM {$p}lessons rl WHERE rl.canonical_replacement_origin_lesson_id=l.id AND rl.record_model='canonical_term_lesson_v1' ORDER BY rl.id ASC LIMIT 1) replacement_lesson_id
               FROM {$p}lessons l
               LEFT JOIN {$p}terms t ON t.id=l.term_id
               LEFT JOIN {$p}teacher_assignments ta ON ta.enrolment_id=l.enrolment_id AND ta.applicable_slot=1
               LEFT JOIN {$p}canonical_lesson_schedule_versions sv
                      ON sv.lesson_id=l.id AND sv.applicable_slot=1 AND sv.superseded_at IS NULL
               LEFT JOIN {$p}canonical_lesson_schedule_versions latest
                      ON latest.id=(SELECT MAX(v4.id) FROM {$p}canonical_lesson_schedule_versions v4 WHERE v4.lesson_id=l.id)
               LEFT JOIN {$p}lesson_schedule_versions lsv
                      ON lsv.id=l.current_schedule_version_id AND lsv.superseded_at IS NULL
               LEFT JOIN {$p}lesson_schedule_versions legacy_latest
                      ON legacy_latest.id=(SELECT MAX(v5.id) FROM {$p}lesson_schedule_versions v5 WHERE v5.lesson_id=l.id)
               LEFT JOIN {$p}canonical_lesson_delivery_outcomes o
                      ON o.lesson_id=l.id AND o.applicable_slot=1
               LEFT JOIN {$p}canonical_attendance_cases ac
                      ON ac.lesson_id=l.id AND ac.schedule_version_id=sv.id
              WHERE l.enrolment_id IN ({$placeholders})
                AND l.archived_at IS NULL
              ORDER BY l.term_id,l.canonical_sequence,l.sequence_number,l.id",
            ...$ids
        ));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($rows)) {
            $this->readHealth['enrolment_classes'] = 'unavailable';
            return array('classes' => array(), 'integrity' => array());
        }

        $now = gmdate('Y-m-d H:i:s');
        $classes = array();
        $integrity = array();
        $seen = array();
        $canAttendance = AcademyClassCommandService::canChangeAttendance();
        foreach ($rows as $row) {
            $enrolmentId = (int) $row->enrolment_id;
            $integrity[$enrolmentId] ??= array('stray_unscheduled' => 0, 'legacy_canonical_duplicates' => 0);
            $termId = (int) ($row->term_id ?? 0);
            $currentTerm = (int) ($terms[$enrolmentId]['id'] ?? 0);
            // Current-Term-only. A legacy enrolment has no current Term and keeps its legacy rows.
            if ($currentTerm > 0 && $termId !== $currentTerm) continue;
            if ($currentTerm < 1 && $termId > 0) continue;
            if (isset($seen[$enrolmentId][(int) $row->id])) {
                $integrity[$enrolmentId]['legacy_canonical_duplicates']++;
                continue;
            }
            $seen[$enrolmentId][(int) $row->id] = true;
            // One lesson with both schedule truths is the same occurrence, deduped with canonical
            // preference. The counter reports the deduped fact; it never becomes a second row.
            if ((int) ($row->schedule_version_id ?? 0) > 0 && (int) ($row->legacy_schedule_version_id ?? 0) > 0) {
                $integrity[$enrolmentId]['legacy_canonical_duplicates']++;
            }
            $hasSchedule = (int) ($row->schedule_version_id ?? 0) > 0
                || (int) ($row->latest_schedule_version_id ?? 0) > 0
                || (int) ($row->legacy_schedule_version_id ?? 0) > 0
                || (int) ($row->legacy_latest_version_id ?? 0) > 0;
            $starts = trim((string) ($row->starts_at_utc ?? ''));
            if ($starts === '') $starts = trim((string) ($row->latest_starts_at_utc ?? ''));
            if ($starts === '') $starts = trim((string) ($row->legacy_starts_at_utc ?? ''));
            if ($starts === '') $starts = trim((string) ($row->legacy_latest_starts_at_utc ?? ''));
            $ends = trim((string) ($row->ends_at_utc ?? ''));
            if ($ends === '') $ends = trim((string) ($row->latest_ends_at_utc ?? ''));
            if ($ends === '') $ends = trim((string) ($row->legacy_ends_at_utc ?? ''));
            if ($ends === '') $ends = trim((string) ($row->legacy_latest_ends_at_utc ?? ''));
            $zone = trim((string) ($row->schedule_timezone ?? ''));
            if ($zone === '') $zone = trim((string) ($row->latest_schedule_timezone ?? ''));
            if ($zone === '') $zone = trim((string) ($row->legacy_schedule_timezone ?? ''));
            if ($zone === '') $zone = trim((string) ($row->legacy_latest_schedule_timezone ?? ''));
            $localDate = trim((string) ($row->local_wall_date ?? ''));
            if ($localDate === '') $localDate = trim((string) ($row->latest_local_wall_date ?? ''));
            if ($localDate === '') $localDate = trim((string) ($row->legacy_local_wall_date ?? ''));
            if ($localDate === '') $localDate = trim((string) ($row->legacy_latest_local_wall_date ?? ''));
            $localTime = trim((string) ($row->local_wall_time ?? ''));
            if ($localTime === '') $localTime = trim((string) ($row->latest_local_wall_time ?? ''));
            if ($localTime === '') $localTime = trim((string) ($row->legacy_local_wall_time ?? ''));
            if ($localTime === '') $localTime = trim((string) ($row->legacy_latest_local_wall_time ?? ''));
            if (!$hasSchedule || $starts === '') {
                // A lesson with no schedule row at all is a stray integrity fact, never a class.
                // A completed or cancelled lesson whose occurrence was released keeps its latest
                // historical version for display; it is not stray and no action targets it.
                $integrity[$enrolmentId]['stray_unscheduled']++;
                continue;
            }
            $state = (string) ($row->lifecycle_state ?? '');
            if ($state === '') $state = (string) ($row->status ?? '');
            $outcome = (string) ($row->outcome_code ?? '');
            $attendance = (string) ($row->attendance_state ?? '');
            $canonical = (string) ($row->record_model ?? '') === 'canonical_term_lesson_v1';
            $authorised = $canonical && $state === 'authorised';
            // Reschedule timing is start-based. Attendance actions and the "Awaiting outcome"
            // state are end-based; a class that has started but not ended is in progress.
            $started = $starts !== '' && $starts < $now;
            $occurrenceEnded = $ends !== '' && $ends <= $now;
            $statusKey = self::classStatus($state, $attendance, $outcome, $starts, $ends, $now);
            // The action version is the authority the command may act on: the canonical applicable
            // version for a canonical lesson, or the current legacy pointer for a legacy lesson.
            // A historical version is never actionable.
            $scheduleVersionId = $canonical
                ? (int) ($row->schedule_version_id ?? 0)
                : (int) ($row->legacy_schedule_version_id ?? 0);
            // Evidence is bound to the exact occurrence shown for this class. The applicable
            // version is current; the latest historical version is shown for a completed/cancelled
            // released occurrence and is labelled historical by the detail read.
            $evidenceScheduleVersionId = (int) ($row->schedule_version_id ?? 0);
            if ($evidenceScheduleVersionId < 1) $evidenceScheduleVersionId = (int) ($row->latest_schedule_version_id ?? 0);
            if ($evidenceScheduleVersionId < 1) $evidenceScheduleVersionId = (int) ($row->legacy_schedule_version_id ?? 0);
            if ($evidenceScheduleVersionId < 1) $evidenceScheduleVersionId = (int) ($row->legacy_latest_version_id ?? 0);
            $scheduleHistorical = $evidenceScheduleVersionId > 0 && $scheduleVersionId < 1;
            $actions = self::classActions($authorised, $started, $scheduleVersionId);
            $classes[$enrolmentId][] = array(
                'lesson_id' => (int) $row->id,
                'lesson_uid' => (string) ($row->lesson_uid ?? ''),
                'lesson_type' => (string) ($row->lesson_type ?? ''),
                'sequence' => (int) ($row->canonical_sequence ?: $row->sequence_number ?: 0),
                'term_sequence' => (int) ($row->term_sequence ?? 0),
                'starts_at_utc' => $starts,
                'schedule_timezone' => $zone,
                'timezone' => $zone,
                'ends_at_utc' => $ends,
                'duration_minutes' => (int) ($row->duration_minutes ?? 0),
                'local_date' => $localDate,
                'local_time' => $localTime,
                'schedule_version_id' => $scheduleVersionId,
                'evidence_schedule_version_id' => $evidenceScheduleVersionId,
                'schedule_historical' => $scheduleHistorical,
                'version_count' => (int) ($row->canonical_version_count ?? 0) > 0
                    ? (int) $row->canonical_version_count
                    : (int) ($row->legacy_version_count ?? 0),
                'assignment_id' => (int) ($row->teacher_assignment_id ?? 0),
                'teacher_id' => (int) ($row->teacher_id ?? 0),
                'state' => $state,
                'canonical' => $canonical,
                'authorised' => $authorised,
                'attendance_state' => $attendance,
                'outcome_code' => $outcome,
                'attendance_case_id' => (int) ($row->attendance_case_id ?? 0),
                'attendance_case_state' => (string) ($row->attendance_case_state ?? ''),
                'attendance_case_version' => (int) ($row->attendance_case_version ?? 0),
                'attendance_status_text' => self::attendanceStatusText($outcome, $attendance, (string) ($row->attendance_case_state ?? ''), self::classStatusLabel($statusKey)),
                'status_key' => $statusKey,
                'status_label' => $state === 'cancelled'
                    ? self::classStatusLabel($statusKey)
                    : (($outcome !== '' || (string) ($row->attendance_case_state ?? '') !== '')
                        ? self::attendanceStatusText($outcome, $attendance, (string) ($row->attendance_case_state ?? ''), self::classStatusLabel($statusKey))
                        : self::classStatusLabel($statusKey)),
                'can_absent' => $actions['absent'] && $occurrenceEnded,
                'can_cancel' => $actions['cancel'] && (string) ($row->lesson_type ?? '') !== 'owed_replacement',
                'can_reschedule' => $actions['reschedule'],
                'can_change_attendance' => $canAttendance && in_array($state, array('authorised', 'completed'), true) && $occurrenceEnded && $scheduleVersionId > 0,
                'owed_obligation_id' => (int) ($row->academy_obligation_id ?? 0),
                'replacement_lesson_id' => (int) ($row->replacement_lesson_id ?? 0),
                'is_owed_replacement' => (string) ($row->lesson_type ?? '') === 'owed_replacement',
                'can_schedule_owed_replacement' => $canonical
                    && (int) ($row->academy_obligation_id ?? 0) > 0
                    && (int) ($row->replacement_lesson_id ?? 0) < 1
                    && !EmergencySuspensionService::teacherSuspended((int) ($row->teacher_id ?? 0))
                    && AcademyClassCommandService::canScheduleOwedReplacement(),
            );
        }
        return array('classes' => $classes, 'integrity' => $integrity);
    }

    /**
     * Flatten the per-enrolment classes for the batch detail read.
     *
     * @param array<int,list<array<string,mixed>>> $classes
     * @return list<array<string,mixed>>
     */
    private static function flattenClasses(array $classes): array {
        $flat = array();
        foreach ($classes as $rows) foreach ($rows as $row) $flat[] = $row;
        return $flat;
    }

    /**
     * The actions an Academy class row may offer.
     *
     * Cancel and Change time both act on one applicable schedule version, so they are offered only
     * when the row carries it. An authorised canonical class without one is an integrity
     * exception to investigate, not a cancellable or movable row. Reschedule is start-based;
     * attendance actions are end-gated by the caller, because a class that has started but not
     * ended is still in progress.
     *
     * @return array{absent:bool,cancel:bool,reschedule:bool}
     */
    public static function classActions(bool $authorised, bool $started, int $scheduleVersionId): array {
        return array(
            'absent' => $authorised && $started,
            'cancel' => $authorised && $scheduleVersionId > 0,
            'reschedule' => $authorised && !$started && $scheduleVersionId > 0,
        );
    }

    /** Human-readable current canonical attendance/delivery state for the class row and dialog. */
    private static function attendanceStatusText(string $outcome, string $attendance, string $caseState, string $fallback): string {
        if ($outcome !== '') {
            return match ($outcome) {
                'delivered' => 'Delivered — attended',
                'student_no_show' => 'Student no-show',
                'interruption' => 'Interrupted',
                'teacher_non_delivery' => 'Teacher/academy non-delivery',
                'cancelled' => 'Cancelled',
                'review_required' => 'Review required',
                default => ucfirst(str_replace('_', ' ', $outcome)) . ($attendance !== '' ? ' (' . str_replace('_', ' ', $attendance) . ')' : ''),
            };
        }
        if ($caseState !== '') {
            return match ($caseState) {
                'closed_no_change' => 'Closed — no attendance change',
                'settlement_pending' => 'Settlement pending',
                'ready_for_review', 'review_required' => 'Review required',
                'settled' => 'Attendance settled',
                'adjudicated' => 'Attendance adjudicated',
                default => 'Attendance case ' . str_replace('_', ' ', $caseState),
            };
        }
        return $fallback;
    }

    /** One class status key, shared by the label and the row styling. */
    private static function classStatus(string $state, string $attendance, string $outcome, string $startsAtUtc, string $endsAtUtc, string $now): string {
        if ($state === 'cancelled') return 'cancelled';
        if ($state === 'completed') return $attendance === 'student_absent' || $outcome === 'student_no_show' ? 'absent' : 'completed';
        if ($attendance !== '' || $outcome !== '') return $attendance === 'student_absent' ? 'absent' : 'recorded';
        if ($endsAtUtc !== '' && $endsAtUtc <= $now) return 'awaiting_outcome';
        if ($startsAtUtc !== '' && $startsAtUtc <= $now) return 'in_progress';
        return 'scheduled';
    }

    private static function classStatusLabel(string $key): string {
        return match ($key) {
            'completed' => 'Completed',
            'absent' => 'Absent',
            'cancelled' => 'Cancelled',
            'recorded' => 'Delivered outcome recorded',
            'in_progress' => 'In progress',
            'awaiting_outcome' => 'Awaiting outcome',
            default => 'Scheduled',
        };
    }

    private static function personName(string $display, string $first, string $last, string $fallback = ''): string {
        $display = trim($display);
        if ($display !== '') return $display;
        $combined = trim($first . ' ' . $last);
        if ($combined !== '') return $combined;
        $fallback = trim($fallback);
        return $fallback !== '' ? $fallback : 'Not recorded';
    }

    /** The Student record wins; the intake snapshot is the fallback. */
    private static function recorded(string $primary, string $fallback): string {
        $primary = trim($primary);
        return $primary !== '' ? $primary : trim($fallback);
    }

    /** @param list<array<string,mixed>> $rows */
    private static function sortNewestFirst(array &$rows): void {
        usort($rows, static function (array $a, array $b): int {
            $left = (string) ($a['starts_at_utc'] ?? '');
            $right = (string) ($b['starts_at_utc'] ?? '');
            if ($left === $right) return (int) ($b['request_id'] ?? 0) <=> (int) ($a['request_id'] ?? 0);
            return strcmp($right, $left);
        });
    }

    private static function canAny(array $capabilities): bool {
        foreach ($capabilities as $capability) if (current_user_can($capability)) return true;
        return false;
    }
}
