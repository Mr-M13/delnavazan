<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Read-only projection for the Enrolment Desk.
 *
 * One list, one detail page, one next action. The Desk deliberately reads through
 * EnrolmentWorkspaceReadService so it can never diverge from the records the rest of the
 * admin uses, and it performs no writes: every command stays with the existing services.
 *
 * See docs/ENROLMENT-DESK-SPEC-2026-11-23.md.
 */
final class EnrolmentDeskReadService {

    /**
     * Plain-language status for a journey stage. Kept as a pure lookup so the contract can
     * pin the vocabulary and the next action rather than the SQL.
     */
    private const STATUSES = array(
        'identity'         => array( 'label' => 'Identity not verified', 'next' => 'Verify the Student identity', 'tone' => 'warn', 'anchor' => '' ),
        'new'              => array( 'label' => 'New request',           'next' => 'Match a Teacher',              'tone' => 'warn', 'anchor' => '&dzn_open=intro#dzn-create-intro' ),
        'awaiting_teacher' => array( 'label' => 'Waiting for a Teacher', 'next' => 'Review the Teacher offer',     'tone' => 'warn', 'anchor' => '' ),
        'trial_scheduled'  => array( 'label' => 'Intro booked',          'next' => 'Open the intro',               'tone' => 'ok',   'anchor' => '' ),
        'provisioning'     => array( 'label' => 'Intro being prepared',  'next' => 'Review the classroom',         'tone' => 'warn', 'anchor' => '' ),
        'outcome_due'      => array( 'label' => 'Outcome due',           'next' => 'Record the outcome',           'tone' => 'warn', 'anchor' => '#dzn-record-outcome' ),
        'continuation'     => array( 'label' => 'Waiting for payment',   'next' => 'Open the payment step',        'tone' => 'warn', 'anchor' => '#dzn-execute-agreement' ),
        'enrolled'         => array( 'label' => 'Active term',           'next' => 'Open the enrolment',           'tone' => 'ok',   'anchor' => '' ),
        'declined'         => array( 'label' => 'Declined',              'next' => 'View history',                 'tone' => 'muted', 'anchor' => '' ),
        'closed'           => array( 'label' => 'Closed',                'next' => 'View history',                 'tone' => 'muted', 'anchor' => '' ),
        'needs_review'     => array( 'label' => 'Needs review',          'next' => 'Review the mixed records',     'tone' => 'warn', 'anchor' => '' ),
    );

    public function __construct( private ?EnrolmentWorkspaceReadService $workspace = null ) {
        $this->workspace ??= new EnrolmentWorkspaceReadService();
    }

    /** @return array{label:string,next:string,tone:string,anchor:string} */
    public static function status( string $stageKey ): array {
        // The Desk is fed the workspace stage keys (teacher_match, intro_outcome, post_intro, …),
        // not this table's journey keys. Normalise through the shared mapping first, so one key
        // vocabulary decides the label instead of falling back to the raw key. See OPS-01.
        $key = BookingJourneyReadService::statusForStage( $stageKey )['key'];
        if ( isset( self::STATUSES[ $key ] ) ) {
            return self::STATUSES[ $key ];
        }
        return array(
            'label'  => 'Needs review',
            'next'   => 'Review the mixed records',
            'tone'   => 'warn',
            'anchor' => '',
        );
    }

    /**
     * One row per person. Rows are the composed booking summaries, decorated with the Desk
     * status, so the list and the case page can never disagree about the underlying facts.
     *
     * @return array{rows:array<int,array<string,mixed>>,total:int}
     */
    public function people( int $limit = 60 ): array {
        $limit = max( 20, min( 60, $limit ) );
        $rows = array();
        $seen = array();

        // 1. The intake queue: requests that still need a Teacher, a slot or an identity.
        $page = $this->workspace->bookingCases( array( 'per_page' => $limit ), false );
        foreach ( (array) ( $page['rows'] ?? array() ) as $row ) {
            $row = (array) $row;
            $id  = (int) ( $row['id'] ?? 0 );
            if ( $id < 1 ) {
                continue;
            }
            $seen[ $id ] = true;
            $rows[] = $this->decorate( $row );
        }

        // 2. Confirmed and awaiting-payment introductions. Their request lifecycle is already
        //    closed/teacher_confirmed, so the intake queue never lists them; without this the
        //    Desk would be empty exactly when a person is booked and waiting.
        foreach ( $this->confirmedIntros( $limit, $seen ) as $row ) {
            $rows[] = $this->decorate( $row );
        }

        // 3. Live terms. The spec's one-list promise covers people who are already enrolled;
        //    without them the Desk silently loses everyone past the payment step.
        foreach ( $this->activeTerms( $limit ) as $row ) {
            $rows[] = $row;
        }

        // A converted introduction keeps its confirmation row and also owns a term row, so the
        // same person would appear twice. The journey is one record: collapse it before paging.
        $rows = self::onePerProgression( $rows );

        usort( $rows, static function ( array $a, array $b ): int {
            $left  = (string) ( $a['sort_at'] ?? $a['created_at'] ?? '' );
            $right = (string) ( $b['sort_at'] ?? $b['created_at'] ?? '' );
            return strcmp( $right, $left );
        } );

        return array( 'rows' => array_slice( $rows, 0, $limit ), 'total' => count( $rows ) );
    }

    /**
     * The at-a-glance counters that used to sit on the retired Enrolment dashboard.
     *
     * Read through the workspace projection so the desk and the records can never disagree,
     * and so no counter is duplicated as a second query.
     *
     * @return array<string,mixed>
     */
    public function snapshot( int $days = 90 ): array {
        return $this->workspace->enrolmentSnapshot( $days );
    }

    /**
     * The class finder: one class anywhere on its timeline.
     *
     * A window (`span`) replaces the closed/open split the retired queue used, so the same list
     * answers "what happened", "what is on today" and "what is coming" without an operator
     * guessing which half of the record holds the class. The workspace owns the filter shape.
     *
     * @param array<string,mixed> $filters q, span, from, to, order, page, per_page.
     * @return array<string,mixed>
     */
    public function classFinder( array $filters = array() ): array {
        return $this->workspace->classes( $filters + array( 'per_page' => 25 ), false );
    }

    /**
     * What the public offer actually holds, per instrument: who can teach it, who is
     * studying it, how much of the week is bookable, and how often an intro became a term.
     *
     * Every number has one definition and it is the existing one:
     * - Teachers and bookable hours come from InstrumentCoverageClockReadService, the one
     *   authority for bookable slots, so the desk can never contradict the Coverage atlas.
     *   A Teacher counts when the atlas would offer them this instrument; a slot counts when
     *   at least one of them can actually teach it.
     * - Students follow the Desk's own definition of a live term: a current enrolment with a
     *   current applicable Term, which is what activeTerms() lists.
     * - Intro → term follows conversionReport(): requests created in the period that produced
     *   an Enrolment. A request that never had an intro delivered is still a request, so the
     *   denominator stays the whole period and the rate reconciles with the snapshot.
     *
     * A failed coverage read degrades to "not shown" instead of inventing a number.
     *
     * @return array{rows:array<int,array<string,mixed>>,coverage:bool,message:string,weeks:int,week_start:string,week_end:string,period_days:int}
     */
    public function instrumentStats( int $days = 90, int $weeks = 4 ): array {
        global $wpdb;
        $p     = $wpdb->prefix . 'dzn_';
        $days  = max( 1, min( 730, $days ) );
        $weeks = max( 1, min( 12, $weeks ) );

        $teachers = array();
        $covered  = array();
        $measured = array();
        $weekStart = '';
        $weekEnd   = '';
        $coverage  = false;
        $message   = '';
        try {
            $clock     = new InstrumentCoverageClockReadService();
            $today     = ( new \DateTimeImmutable( 'now', new \DateTimeZone( AcademyClock::identifier() ) ) )->format( 'Y-m-d' );
            $weekStart = InstrumentCoverageWeek::start( $today );
            for ( $i = 0; $i < $weeks; $i++ ) {
                $data = $clock->admin( array( 'week_start' => InstrumentCoverageWeek::shift( $weekStart, $i ) ) );
                if ( (string) ( $data['status'] ?? '' ) !== 'ok' ) continue;
                $coverage = true;
                foreach ( (array) ( $data['instruments'] ?? array() ) as $row ) {
                    $id = (int) ( $row['id'] ?? 0 );
                    if ( $id < 1 ) continue;
                    $metrics            = (array) ( $row['metrics'] ?? array() );
                    $covered[ $id ]     = ( $covered[ $id ] ?? 0 ) + (int) ( $metrics['covered_segments'] ?? 0 );
                    $measured[ $id ]    = ( $measured[ $id ] ?? 0 ) + (int) ( $metrics['measured_segments'] ?? 0 );
                    // Eligibility does not change week to week; keep the highest count read.
                    $teachers[ $id ] = max( $teachers[ $id ] ?? 0, (int) ( $row['eligible_teacher_count'] ?? 0 ) );
                }
            }
            $weekEnd = InstrumentCoverageWeek::end( InstrumentCoverageWeek::shift( $weekStart, $weeks - 1 ) );
        } catch ( \Throwable $error ) {
            $coverage = false;
            $message  = 'Bookable hours and Teacher counts could not be read. No number is shown rather than a guess.';
        }
        // A clock that answers "unavailable" without throwing is still a failed read.
        if ( ! $coverage && $message === '' ) {
            $message = 'Bookable hours and Teacher counts are not available right now.';
        }

        $students = array();
        foreach ( (array) $wpdb->get_results(
            "SELECT c.instrument_id instrument_id,COUNT(DISTINCT e.student_id) students
               FROM {$p}enrolments e
               INNER JOIN {$p}courses c ON c.id=e.course_id
               INNER JOIN {$p}terms t ON t.enrolment_id=e.id AND t.applicable_slot=1
                    AND t.archived_at IS NULL AND t.lifecycle_state='current'
              WHERE e.archived_at IS NULL AND e.lifecycle_state='current' AND c.instrument_id>0
              GROUP BY c.instrument_id"
        ) ?: array() as $row ) {
            $students[ (int) $row->instrument_id ] = (int) $row->students;
        }

        $intros = array();
        $from   = gmdate( 'Y-m-d H:i:s', time() - ( $days * 86400 ) );
        foreach ( (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT r.requested_instrument_id instrument_id,COUNT(DISTINCT r.id) total,
                    COUNT(DISTINCT CASE WHEN pp.enrolment_id>0 THEN r.id END) converted
               FROM {$p}booking_requests r
               LEFT JOIN {$p}post_intro_preparations pp ON pp.booking_request_id=r.id
              WHERE r.created_at>=%s AND r.privacy_erased_at IS NULL AND r.requested_instrument_id>0
              GROUP BY r.requested_instrument_id",
            $from
        ) ) ?: array() as $row ) {
            $intros[ (int) $row->instrument_id ] = array(
                'total'     => (int) $row->total,
                'converted' => (int) $row->converted,
            );
        }

        $rows = array();
        $ids  = array_unique( array_merge( array_keys( $teachers ), array_keys( $students ), array_keys( $intros ) ) );
        foreach ( $ids as $id ) {
            $id      = (int) $id;
            $total   = (int) ( $intros[ $id ]['total'] ?? 0 );
            $won     = (int) ( $intros[ $id ]['converted'] ?? 0 );
            $rows[ $id ] = array(
                'instrument_id'      => $id,
                'active_teachers'    => $coverage ? (int) ( $teachers[ $id ] ?? 0 ) : null,
                'active_students'    => (int) ( $students[ $id ] ?? 0 ),
                'coverage_percent'   => (int) ( $measured[ $id ] ?? 0 ) > 0 ? self::share( (int) $covered[ $id ], (int) $measured[ $id ] ) : null,
                'covered_minutes'    => (int) ( $covered[ $id ] ?? 0 ) * InstrumentCoverageClockAnalyzer::SLOT_MINUTES,
                'measured_minutes'   => (int) ( $measured[ $id ] ?? 0 ) * InstrumentCoverageClockAnalyzer::SLOT_MINUTES,
                'intros_total'       => $total,
                'intros_converted'   => $won,
                'conversion_percent' => self::share( $won, $total ),
            );
        }
        return array(
            'rows'        => $rows,
            'coverage'    => $coverage,
            'message'     => $message,
            'weeks'       => $weeks,
            'week_start'  => $weekStart,
            'week_end'    => $weekEnd,
            'period_days' => $days,
        );
    }

    /**
     * Whole-percent share, rounded, with no answer when there is nothing to divide by.
     * Pure so the contract can pin the rule instead of the SQL.
     */
    public static function share( int $part, int $whole ): ?int {
        if ( $whole < 1 ) return null;
        return (int) round( 100 * max( 0, min( $part, $whole ) ) / $whole );
    }

    /**
     * Collapse the rows that describe one progression.
     *
     * An introduction that converts keeps its confirmation row — the confirmation state stays
     * "confirmed" after the lesson — and the term it produced is a row of its own, so the same
     * person is listed twice: once as an intro without term facts, once as a term without its
     * intro. The operator reads one journey (intro → enrolment → term), so those rows become one
     * record. The term wins the live status and the schedule; the intro keeps the case link. A
     * person with two genuinely different progressions (two instruments, or a new request after
     * an earlier enrolment) keeps two rows, because those are two journeys, not a duplicate.
     *
     * Rows without a request or an enrolment identity are never merged: we do not guess.
     * Pure by design — no $wpdb, no admin_url — so the contract can exercise it directly.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    public static function onePerProgression( array $rows ): array {
        $out   = array();
        $index = array();
        foreach ( $rows as $row ) {
            $row = (array) $row;
            $key = self::progressionKey( $row );
            if ( '' === $key ) {
                $out[] = $row;
                continue;
            }
            if ( ! isset( $index[ $key ] ) ) {
                $index[ $key ] = count( $out );
                $out[]         = $row;
                continue;
            }
            $out[ $index[ $key ] ] = self::mergeProgression( $out[ $index[ $key ] ], $row );
        }
        return array_values( $out );
    }

    /** The progression a row belongs to. A request converts into at most one enrolment. */
    private static function progressionKey( array $row ): string {
        $requestId = (int) ( $row['request_id'] ?? 0 );
        if ( $requestId > 0 ) {
            return 'request:' . $requestId;
        }
        $enrolmentId = (int) ( $row['enrolment_id'] ?? 0 );
        return $enrolmentId > 0 ? 'enrolment:' . $enrolmentId : '';
    }

    /**
     * Merge the intro row and the term row of one progression into the single row the list
     * shows, keeping both halves so the detail page can say what led to what.
     */
    private static function mergeProgression( array $a, array $b ): array {
        $intro  = ! empty( $a['is_term'] ) ? $b : $a;
        $term   = ! empty( $a['is_term'] ) ? $a : ( ! empty( $b['is_term'] ) ? $b : array() );
        $merged = $intro + $term;
        $facts  = is_array( $term['term'] ?? null ) ? (array) $term['term'] : array();

        if ( $term !== array() ) {
            foreach ( array( 'desk_status', 'desk_tone', 'desk_teacher', 'desk_when', 'age_label' ) as $field ) {
                if ( isset( $term[ $field ] ) && '' !== (string) $term[ $field ] ) {
                    $merged[ $field ] = $term[ $field ];
                }
            }
            $merged['is_term'] = true;
            $merged['term']    = $facts;
            if ( (int) ( $term['enrolment_id'] ?? 0 ) > 0 ) {
                $merged['enrolment_id'] = (int) $term['enrolment_id'];
            }
            if ( (string) ( $facts['enrolment_reference'] ?? '' ) !== '' ) {
                $merged['reference'] = (string) $facts['enrolment_reference'];
            }
        }

        $introReference = trim( (string) ( $intro['reference'] ?? '' ) );
        if ( '' !== $introReference ) {
            $merged['desk_origin'] = 'Intro ' . $introReference;
        }
        $merged['desk_next'] = 'Open the progression';
        $merged['sort_at']   = max( (string) ( $a['sort_at'] ?? '' ), (string) ( $b['sort_at'] ?? '' ) );
        $merged['progression'] = array(
            'intro' => array(
                'request_id' => (int) ( $intro['request_id'] ?? $intro['id'] ?? 0 ),
                'reference'  => $introReference,
                'when'       => (string) ( $intro['desk_when'] ?? '' ),
                'teacher'    => (string) ( $intro['desk_teacher'] ?? '' ),
                'status'     => (string) ( $intro['desk_status'] ?? '' ),
            ),
            'term'  => $facts,
        );
        return $merged;
    }

    /**
     * Requests whose latest confirmation is confirmed or awaiting payment, with the
     * authoritative journey status so the Desk cannot invent its own vocabulary.
     *
     * @param array<int,bool> $exclude
     * @return array<int,array<string,mixed>>
     */
    private function confirmedIntros( int $limit, array $exclude ): array {
        global $wpdb;
        $p   = $wpdb->prefix . 'dzn_';
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT r.id
               FROM {$p}booking_requests r
               INNER JOIN {$p}booking_request_confirmations c ON c.id=(
                   SELECT MAX(cf.id) FROM {$p}booking_request_confirmations cf WHERE cf.booking_request_id=r.id
               )
              WHERE r.privacy_erased_at IS NULL
                AND c.state IN ('confirmed','awaiting_payment')
              ORDER BY c.starts_at_utc DESC
              LIMIT %d",
            $limit
        ) );
        if ( ! is_array( $ids ) ) {
            return array();
        }
        $journey = new BookingJourneyReadService();
        $rows    = array();
        foreach ( $ids as $rawId ) {
            $requestId = (int) $rawId;
            if ( $requestId < 1 || isset( $exclude[ $requestId ] ) ) {
                continue;
            }
            $case = $this->workspace->bookingCase( $requestId );
            if ( ! $case ) {
                continue;
            }
            $status    = $journey->status( $requestId );
            $stageKey  = is_array( $status ) ? (string) ( $status['status'] ?? '' ) : '';
            if ( $stageKey !== '' ) {
                $case['stage_key'] = $stageKey;
            }
            $rows[] = (array) $case;
        }
        return $rows;
    }

    /**
     * One person: the composed booking case plus the Desk status. The detail view renders the
     * five steps from these facts; it does not query anything itself.
     *
     * @return array<string,mixed>|null
     */
    public function person( int $requestId ): ?array {
        if ( $requestId < 1 ) {
            return null;
        }
        $case = $this->workspace->bookingCase( $requestId );
        if ( ! $case ) {
            return null;
        }
        // Normalise once, exactly as the list does, so the list and the detail page cannot show
        // different words for the same person. See OPS-02.
        $case['stage_key'] = BookingJourneyReadService::statusForStage( (string) ( $case['stage_key'] ?? '' ) )['key'];
        // The enrolment the intro converted into is the second half of the same record, so the
        // person page reads it too instead of leaving the Term step empty.
        $enrolmentId = (int) ( $case['post_intro']['enrolment_id'] ?? 0 );
        $term        = $enrolmentId > 0 ? $this->termFacts( $enrolmentId ) : array();
        return array(
            'case'        => $case,
            'desk'        => self::status( (string) ( $case['stage_key'] ?? '' ) ),
            'steps'       => $this->steps( $case, $term ),
            'alerts'      => $this->alerts( $case ),
            'payment'     => $this->paymentFacts( $requestId ),
            'term'        => $term,
            'progression' => $this->progression( $case, $term ),
        );
    }

    /**
     * The live term of an enrolment, in the words the Term step needs.
     *
     * @return array<string,mixed>
     */
    private function termFacts( int $enrolmentId ): array {
        global $wpdb;
        $p     = $wpdb->prefix . 'dzn_';
        $empty = array(
            'has_term'            => false,
            'enrolment_id'        => 0,
            'enrolment_reference' => '',
            'enrolment_state'     => '',
            'course'              => '',
            'teacher'             => '',
            'term_id'             => 0,
            'term_reference'      => '',
            'term_state'          => '',
            'term_status'         => '',
            'payment_state'       => '',
            'lesson_allocation'   => 0,
            'completed'           => 0,
            'remaining'           => 0,
            'starts_at'           => '',
            'ends_at'             => '',
            'weekly_slot'         => '',
            'progress'            => '',
        );
        if ( $enrolmentId < 1 ) {
            return $empty;
        }
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT e.id,e.reference_code,e.lifecycle_state,e.preferred_weekday,e.preferred_local_time,e.schedule_timezone,
                    COALESCE(NULLIF(c.name_fa,''),c.name_en) course,
                    COALESCE(NULLIF(tr.display_name,''),NULLIF(tr.english_name,''),tr.persian_name) teacher,
                    t.id term_id,t.reference_code term_reference,t.lifecycle_state term_state,
                    t.status term_status,t.payment_state,t.lesson_allocation,t.starts_at,t.ends_at,
                    (SELECT COUNT(*) FROM {$p}lessons l
                      WHERE l.term_id=t.id AND l.lesson_type='standard'
                        AND COALESCE(l.lifecycle_state,l.status)='completed') completed
               FROM {$p}enrolments e
               LEFT JOIN {$p}courses c ON c.id=e.course_id
               LEFT JOIN {$p}teachers tr ON tr.id=e.teacher_id
               LEFT JOIN {$p}terms t ON t.enrolment_id=e.id AND t.applicable_slot=1
                    AND t.archived_at IS NULL AND t.lifecycle_state='current'
              WHERE e.id=%d
              ORDER BY t.id DESC LIMIT 1",
            $enrolmentId
        ) );
        if ( ! $row ) {
            return $empty;
        }
        $allocation = max( 0, (int) $row->lesson_allocation );
        $completed  = max( 0, (int) $row->completed );
        $termId     = (int) ( $row->term_id ?? 0 );
        return array(
            'has_term'            => $termId > 0,
            'enrolment_id'        => (int) $row->id,
            'enrolment_reference' => (string) $row->reference_code,
            'enrolment_state'     => (string) ( $row->lifecycle_state ?? '' ),
            'course'              => (string) ( $row->course ?? '' ),
            'teacher'             => trim( (string) ( $row->teacher ?? '' ) ),
            'term_id'             => $termId,
            'term_reference'      => (string) ( $row->term_reference ?? '' ),
            'term_state'          => (string) ( $row->term_state ?? '' ),
            'term_status'         => (string) ( $row->term_status ?? '' ),
            'payment_state'       => (string) ( $row->payment_state ?? '' ),
            'lesson_allocation'   => $allocation,
            'completed'           => $completed,
            'remaining'           => max( 0, $allocation - $completed ),
            'starts_at'           => (string) ( $row->starts_at ?? '' ),
            'ends_at'             => (string) ( $row->ends_at ?? '' ),
            'weekly_slot'         => self::weeklySlot( (int) ( $row->preferred_weekday ?? 0 ), (string) ( $row->preferred_local_time ?? '' ), (string) ( $row->schedule_timezone ?? '' ) ),
            'progress'            => $allocation > 0 ? $completed . '/' . $allocation : '',
        );
    }

    /**
     * The one line that shows the journey as one record: the introduction that was delivered and
     * the enrolment/term it produced, in that order.
     *
     * @param array<string,mixed> $case
     * @param array<string,mixed> $term
     * @return array{label:string,intro:array<string,mixed>,term:array<string,mixed>}
     */
    private function progression( array $case, array $term ): array {
        $intro = array(
            'request_id' => (int) ( $case['id'] ?? 0 ),
            'reference'  => (string) ( $case['reference'] ?? '' ),
            'when'       => $this->deskWhen( $case ),
            'teacher'    => $this->deskTeacher( $case ),
            'delivered'  => (int) ( $case['post_intro']['enrolment_id'] ?? 0 ) > 0 || is_array( $case['outcome'] ?? null ),
        );
        $parts = array();
        if ( (string) $intro['reference'] !== '' ) {
            $parts[] = 'Intro ' . (string) $intro['reference']
                . ( (string) $intro['when'] !== '' ? ' · ' . (string) $intro['when'] : '' )
                . ( (string) $intro['teacher'] !== '' ? ' · ' . (string) $intro['teacher'] : '' );
        }
        if ( ! empty( $term['has_term'] ) ) {
            $parts[] = 'Active term ' . (string) ( $term['enrolment_reference'] ?? '' )
                . ( (string) ( $term['progress'] ?? '' ) !== '' ? ' · ' . (string) $term['progress'] : '' );
        }
        return array( 'label' => implode( ' → ', $parts ), 'intro' => $intro, 'term' => $term );
    }

    /** "Tue 18:45 Europe/Berlin" from the enrolment's weekly slot; empty when nothing is set. */
    private static function weeklySlot( int $weekday, string $localTime, string $timezone ): string {
        $labels = array( 1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun' );
        $day    = $labels[ $weekday ] ?? '';
        $time   = substr( $localTime, 0, 5 );
        if ( '' === $day && '' === $time ) {
            return '';
        }
        return trim( $day . ' ' . $time ) . ( '' !== $time && '' !== $timezone ? ' ' . $timezone : '' );
    }

    /**
     * Payment facts for step 4. Read-only: the preparation and the offer are the records the
     * continuation writes; the Desk only displays them and never computes an amount itself.
     *
     * @return array<string,mixed>
     */
    public function paymentFacts( int $requestId ): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $facts = array(
            'preparation_uid'   => '',
            'preparation_state' => '',
            'offer_uid'         => '',
            'offer_state'       => '',
            'amount_minor'      => 0,
            'currency'          => '',
            'next_sequence'     => 0,
            'next_amount_minor' => 0,
            'obligations'       => array(),
        );
        if ( $requestId < 1 ) {
            return $facts;
        }
        $prep = $wpdb->get_row( $wpdb->prepare(
            "SELECT uid,state,offer_id FROM {$p}post_intro_preparations WHERE booking_request_id=%d ORDER BY id DESC LIMIT 1",
            $requestId
        ) );
        if ( ! $prep ) {
            return $facts;
        }
        $facts['preparation_uid']   = (string) $prep->uid;
        $facts['preparation_state'] = (string) $prep->state;
        if ( (int) $prep->offer_id < 1 ) {
            return $facts;
        }
        $offer = $wpdb->get_row( $wpdb->prepare(
            "SELECT uid,state,amount_due_minor,currency FROM {$p}commercial_offers WHERE id=%d",
            (int) $prep->offer_id
        ) );
        if ( $offer ) {
            $facts['offer_uid']    = (string) $offer->uid;
            $facts['offer_state']  = (string) $offer->state;
            $facts['amount_minor'] = (int) $offer->amount_due_minor;
            $facts['currency']     = (string) $offer->currency;
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT o.obligation_sequence,o.amount_minor,o.currency,CASE WHEN s.id IS NULL THEN 0 ELSE 1 END settled
               FROM {$p}commercial_offer_obligations o
               LEFT JOIN {$p}commercial_obligation_settlements s ON s.obligation_id=o.id
              WHERE o.offer_id=%d ORDER BY o.obligation_sequence ASC",
            (int) $prep->offer_id
        ) );
        foreach ( (array) $rows as $row ) {
            $settled = (int) $row->settled === 1;
            $facts['obligations'][] = array(
                'sequence'     => (int) $row->obligation_sequence,
                'amount_minor' => (int) $row->amount_minor,
                'currency'     => (string) $row->currency,
                'settled'      => $settled,
            );
            if ( ! $settled && $facts['next_sequence'] === 0 ) {
                $facts['next_sequence']     = (int) $row->obligation_sequence;
                $facts['next_amount_minor'] = (int) $row->amount_minor;
            }
        }
        return $facts;
    }

    /**
     * Current canonical terms, as list rows. Read-only, and deliberately canonical only: legacy
     * terms are historical records. A term that came from an introduction also carries that
     * request, so the two halves of one progression can be merged into one row.
     *
     * @return array<int,array<string,mixed>>
     */
    private function activeTerms( int $limit ): array {
        global $wpdb;
        $p    = $wpdb->prefix . 'dzn_';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT e.id,e.reference_code,e.student_id,e.lifecycle_state,e.preferred_weekday,
                    e.preferred_local_time,e.schedule_timezone,e.updated_at,
                    t.id term_id,t.reference_code term_reference,t.status term_status,
                    t.lifecycle_state term_state,t.payment_state,t.lesson_allocation,
                    t.starts_at,t.ends_at,
                    (SELECT MAX(pp.booking_request_id) FROM {$p}post_intro_preparations pp
                      WHERE pp.enrolment_id=e.id) request_id,
                    s.display_name learner,
                    COALESCE(NULLIF(c.name_fa,''),c.name_en) instrument,
                    COALESCE(NULLIF(tr.display_name,''),NULLIF(tr.english_name,''),tr.persian_name) teacher,
                    (SELECT COUNT(*) FROM {$p}lessons l
                      WHERE l.term_id=t.id AND l.lesson_type='standard'
                        AND COALESCE(l.lifecycle_state,l.status)='completed') completed
               FROM {$p}enrolments e
               INNER JOIN {$p}students s ON s.id=e.student_id
               INNER JOIN {$p}courses c ON c.id=e.course_id
               INNER JOIN {$p}terms t ON t.enrolment_id=e.id AND t.applicable_slot=1 AND t.archived_at IS NULL AND t.lifecycle_state='current'
               LEFT JOIN {$p}teachers tr ON tr.id=e.teacher_id
              WHERE e.archived_at IS NULL AND e.lifecycle_state='current'
              ORDER BY t.id DESC LIMIT %d",
            $limit
        ) );
        $result = array();
        foreach ( (array) $rows as $row ) {
            $allocation  = max( 0, (int) $row->lesson_allocation );
            $completed   = max( 0, (int) $row->completed );
            $teacher     = trim( (string) ( $row->teacher ?? '' ) );
            $slot        = self::weeklySlot( (int) ( $row->preferred_weekday ?? 0 ), (string) ( $row->preferred_local_time ?? '' ), (string) ( $row->schedule_timezone ?? '' ) );
            $enrolmentId = (int) $row->id;
            $requestId   = (int) ( $row->request_id ?? 0 );
            $progress    = $completed . '/' . $allocation;
            $result[] = array(
                'id'           => $requestId,
                'request_id'   => $requestId,
                'enrolment_id' => $enrolmentId,
                'student_id'   => (int) ( $row->student_id ?? 0 ),
                'is_term'      => true,
                'reference'    => (string) $row->reference_code,
                'learner_name' => (string) $row->learner,
                'instrument'   => (string) $row->instrument,
                'desk_status'  => 'Active term · ' . $progress . ( '' !== $teacher ? ' · ' . $teacher : '' ),
                'desk_next'    => 'Open the enrolment',
                'desk_tone'    => 'ok',
                'desk_href'    => $requestId > 0
                    ? admin_url( 'admin.php?page=dzn-enrolment-desk&request_id=' . $requestId )
                    : admin_url( 'admin.php?page=dzn-enrolment&id=' . $enrolmentId ),
                'desk_teacher' => $teacher,
                'desk_when'    => $slot,
                'age_label'    => '',
                'sort_at'      => (string) ( $row->updated_at ?? '' ),
                'term'         => array(
                    'has_term'            => true,
                    'enrolment_id'        => $enrolmentId,
                    'enrolment_reference' => (string) $row->reference_code,
                    'enrolment_state'     => (string) ( $row->lifecycle_state ?? '' ),
                    'course'              => (string) $row->instrument,
                    'teacher'             => $teacher,
                    'term_id'             => (int) $row->term_id,
                    'term_reference'      => (string) ( $row->term_reference ?? '' ),
                    'term_state'          => (string) ( $row->term_state ?? '' ),
                    'term_status'         => (string) ( $row->term_status ?? '' ),
                    'payment_state'       => (string) ( $row->payment_state ?? '' ),
                    'lesson_allocation'   => $allocation,
                    'completed'           => $completed,
                    'remaining'           => max( 0, $allocation - $completed ),
                    'starts_at'           => (string) ( $row->starts_at ?? '' ),
                    'ends_at'             => (string) ( $row->ends_at ?? '' ),
                    'weekly_slot'         => $slot,
                    'progress'            => $progress,
                ),
            );
        }
        return $result;
    }

    /** @param array<string,mixed> $row */
    private function decorate( array $row ): array {
        $desk = self::status( (string) ( $row['stage_key'] ?? '' ) );
        // Both identities of the one record: the request that started the journey and the
        // enrolment it converted into. The list merges on them instead of listing the person twice.
        $row['request_id']   = (int) ( $row['id'] ?? 0 );
        $row['enrolment_id'] = (int) ( $row['post_intro']['enrolment_id'] ?? 0 );
        return $row + array(
            'desk_status' => $desk['label'],
            'desk_next'   => $desk['next'],
            'desk_tone'   => $desk['tone'],
            'desk_href'   => $this->caseUrl( (int) ( $row['id'] ?? 0 ), $desk['anchor'] ),
            'desk_teacher' => $this->deskTeacher( $row ),
            'desk_when'    => $this->deskWhen( $row ),
        );
    }

    /** The Teacher the row is already committed to, if any; "not selected" is not a name. */
    private function deskTeacher( array $row ): string {
        $name = trim( (string) ( $row['teacher_name'] ?? '' ) );
        return 'teacher not selected' === strtolower( $name ) ? '' : $name;
    }

    /** The booked slot when one exists, otherwise the first preferred time the learner gave. */
    private function deskWhen( array $row ): string {
        $confirmation = (array) ( $row['confirmation'] ?? array() );
        $booked       = trim( (string) ( $confirmation['label'] ?? '' ) );
        if ( '' !== $booked ) {
            return $booked;
        }
        $times = (array) ( $row['requested_times'] ?? array() );
        $first = (array) ( $times[0] ?? array() );
        return trim( (string) ( $first['label'] ?? '' ) );
    }

    /**
     * The five steps, each with a state and a human sentence. Read-only: the Desk shows what
     * is true and points at the one control that changes it.
     *
     * @param array<string,mixed> $case
     * @param array<string,mixed> $term
     * @return array<int,array<string,mixed>>
     */
    private function steps( array $case, array $term = array() ): array {
        $identity  = (array) ( $case['identity_state'] ?? array() );
        $confirmed = $case['confirmed'] ?? null;
        $outcome   = $case['outcome'] ?? null;
        $postIntro = $case['post_intro'] ?? null;
        $teacher   = trim( (string) ( $case['teacher_name'] ?? '' ) );
        // The enrolment lives on the preparation; the composed case has no top-level key for it.
        $enrolmentId = (int) ( $case['post_intro']['enrolment_id'] ?? 0 );
        $hasTerm     = ! empty( $term['has_term'] );
        $termDetail  = '';
        if ( $hasTerm ) {
            $progress   = (string) ( $term['progress'] ?? '' );
            $termDetail = 'Active term' . ( '' !== $progress ? ' · ' . $progress : '' );
            if ( (string) ( $term['weekly_slot'] ?? '' ) !== '' ) {
                $termDetail .= ' · ' . (string) $term['weekly_slot'];
            }
            if ( trim( (string) ( $term['teacher'] ?? '' ) ) !== '' ) {
                $termDetail .= ' · ' . (string) $term['teacher'];
            }
        } elseif ( $enrolmentId > 0 ) {
            $reference  = trim( (string) ( $term['enrolment_reference'] ?? '' ) );
            $termDetail = 'Enrolment ' . ( '' !== $reference ? $reference : '#' . $enrolmentId ) . ' created; no current term';
        }
        $slot = 'Not chosen yet';
        if ( is_array( $confirmed ) && ! empty( $confirmed['starts_at_utc'] ) ) {
            $slot = (string) ( $confirmed['local_label'] ?? $confirmed['starts_at_utc'] );
        } elseif ( ! empty( $case['requested_times'][0] ) ) {
            $first = (array) $case['requested_times'][0];
            $slot = trim( (string) ( $first['local_date'] ?? '' ) . ' ' . substr( (string) ( $first['local_time'] ?? '' ), 0, 5 ) . ' ' . ( string ) ( $first['timezone'] ?? '' ) );
        }

        return array(
            array(
                'number' => 1,
                'title'  => 'Contact & identity',
                'state'  => (string) ( $identity['key'] ?? '' ) === 'verified' ? 'done' : 'current',
                'detail' => (string) ( $identity['label'] ?? 'Unknown' ) . ' · ' . (string) ( $case['email'] ?? '' ) . ' · ' . (string) ( $case['phone'] ?? '' ),
                'note'   => 'Collected by the intake form. Only verify when the identity is ambiguous.',
            ),
            array(
                'number' => 2,
                'title'  => 'Teacher & schedule',
                'state'  => $teacher !== '' ? 'done' : 'current',
                'detail' => $teacher !== '' ? $teacher . ' · ' . $slot : 'No Teacher booked yet',
                'note'   => 'One picker: Teacher, weekly slot, and whether an intro is needed.',
            ),
            array(
                'number' => 3,
                'title'  => 'Price & plan',
                'state'  => is_array( $postIntro ) && (string) ( $postIntro['state'] ?? '' ) !== '' ? 'done' : ( $teacher !== '' ? 'current' : 'pending' ),
                'detail' => is_array( $postIntro ) && (string) ( $postIntro['state'] ?? '' ) !== ''
                    ? 'Plan: ' . (string) ( $postIntro['plan_label'] ?? $postIntro['state'] )
                    : 'Set when the continuation is prepared',
                'note'   => 'From the catalogue and region. An override needs a recorded reason.',
            ),
            array(
                'number' => 4,
                'title'  => 'Payment',
                'state'  => $hasTerm ? 'done' : ( is_array( $outcome ) ? 'current' : 'pending' ),
                'detail' => $hasTerm
                    ? 'The term is funded' . ( (string) ( $term['payment_state'] ?? '' ) !== '' ? ' (' . (string) $term['payment_state'] . ')' : '' ) . '. The introduction that led here is the same record.'
                    : ( is_array( $outcome )
                        ? 'Intro outcome recorded (' . (string) ( $outcome['label'] ?? $outcome['outcome'] ?? '' ) . '). The payment link is issued from the agreement step.'
                        : 'Nothing is due until the introductory stage is completed.' ),
                'note'   => 'No class exists before the payment is verified.',
            ),
            array(
                'number' => 5,
                'title'  => 'Term',
                'state'  => $enrolmentId > 0 ? 'done' : 'pending',
                'detail' => $enrolmentId > 0 && '' !== $termDetail
                    ? $termDetail
                    : 'Created automatically when the payment settles, then classes are generated',
                'note'   => $hasTerm
                    ? 'The classes run from this term schedule; the introduction that led here is the same record.'
                    : 'The first regular class is the next weekly occurrence after the intro slot.',
                'action' => 'Open the enrolment',
                'href'   => $enrolmentId > 0 ? admin_url( 'admin.php?page=dzn-enrolment&id=' . $enrolmentId ) : '',
            ),
        );
    }

    /**
     * Exceptions as single cards: one sentence and one action, never a blocker count.
     *
     * @param array<string,mixed> $case
     * @return array<int,array<string,string>>
     */
    private function alerts( array $case ): array {
        $alerts = array();
        $summary = (array) ( $case['notification_summary'] ?? array() );
        if ( (int) ( $summary['failed'] ?? 0 ) > 0 ) {
            $alerts[] = array(
                'text'   => (int) $summary['failed'] . ' message(s) failed to hand off. A queued message is not delivery.',
                'action' => 'Review notifications',
                'href'   => $this->caseUrl( (int) ( $case['id'] ?? 0 ), '' ),
            );
        }
        $identity = (array) ( $case['identity_state'] ?? array() );
        if ( (string) ( $identity['key'] ?? '' ) !== 'verified' ) {
            $alerts[] = array(
                'text'   => 'The Student identity is not verified, so no agreement can be recorded.',
                'action' => 'Verify the identity',
                'href'   => $this->caseUrl( (int) ( $case['id'] ?? 0 ), '' ),
            );
        }
        return $alerts;
    }

    private function caseUrl( int $requestId, string $anchor ): string {
        if ( $requestId < 1 ) {
            return admin_url( 'admin.php?page=dzn-enrolment-desk' );
        }
        return admin_url( 'admin.php?page=dzn-enrolment-workspace&request_id=' . $requestId ) . $anchor;
    }
}
