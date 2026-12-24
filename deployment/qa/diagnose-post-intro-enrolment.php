<?php
/**
 * Read-only post-intro enrolment diagnosis.
 *
 * This payload writes nothing. It dumps the post-intro recovery surface for one
 * Enrolment (by ENR reference) or one booking request (by numeric id) so an
 * incident like a stuck "Resume enrolment" can be diagnosed without a database
 * shell: the historical lesson and occurrence, the continuation hold, the
 * offer, checkout, settlement and activation states, and the notification and
 * audit trail.
 *
 * Every statement is a SELECT. No confirm token, no attestation, no provider
 * call and no notification are involved. It is executed only through
 * deployment/qa/diagnose-post-intro-enrolment.sh and the workflow-dispatch-only
 * diagnose-post-intro-enrolment.yml.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	fwrite( STDERR, "Refused: WP-CLI execution only.\n" );
	exit( 1 );
}

global $wpdb;

function dzn_diag_enrol_emit( array $payload ): void {
	echo wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), "\n";
	exit( 0 );
}

/** Cap long lists so the artifact stays readable. */
function dzn_diag_enrol_cap( array $rows, int $limit = 60 ): array {
	return array_slice( array_values( $rows ), 0, $limit );
}

/** Detect free-text note/detail/summary fields that must never be emitted. */
function dzn_diag_enrol_sensitive_key( string $key ): bool {
	$normalised = strtolower( $key );
	if ( in_array( $normalised, array(
		'note', 'notes', 'detail', 'reason', 'feedback_reason', 'summary', 'description', 'message',
		'exception_detail', 'conflict_detail', 'last_error_detail',
	), true ) ) {
		return true;
	}
	return str_ends_with( $normalised, '_detail' )
		|| str_ends_with( $normalised, '_notes' )
		|| str_ends_with( $normalised, '_note' )
		|| str_contains( $normalised, 'payload' );
}

/** Convert a wpdb row to a plain array of scalar values with free text redacted. */
function dzn_diag_enrol_plain( ?object $row ): ?array {
	if ( null === $row ) {
		return null;
	}
	$out = array();
	foreach ( (array) $row as $key => $value ) {
		if ( dzn_diag_enrol_sensitive_key( (string) $key ) ) {
			$out[ $key ] = null === $value || '' === (string) $value ? $value : '[redacted]';
			continue;
		}
		$out[ $key ] = is_scalar( $value ) || null === $value ? $value : wp_json_encode( $value );
	}
	return $out;
}

$args = isset( $args ) && is_array( $args ) ? array_values( $args ) : array();
$arg  = static function ( int $index ) use ( $args ): string {
	$value = strtolower( trim( (string) ( $args[ $index ] ?? '' ) ) );
	return '' === $value || 'none' === $value ? '' : $value;
};

$enrolment_ref = strtoupper( str_replace( '-', '', $arg( 0 ) ) );
$request_id    = (int) $arg( 1 );
$job_id_raw    = $arg( 2 );
$job_id        = (int) $job_id_raw;

if ( '' === $enrolment_ref && $request_id < 1 && $job_id < 1 ) {
	dzn_diag_enrol_emit( array( 'ok' => false, 'read_only' => true, 'error' => 'args_invalid' ) );
}
if ( '' !== $enrolment_ref && ! preg_match( '/\AENR[0-9]{6}\z/', $enrolment_ref ) ) {
	dzn_diag_enrol_emit( array( 'ok' => false, 'read_only' => true, 'error' => 'enrolment_reference_invalid' ) );
}
if ( '' !== $job_id_raw && ! preg_match( '/\A[1-9][0-9]*\z/', $job_id_raw ) ) {
	dzn_diag_enrol_emit( array( 'ok' => false, 'read_only' => true, 'error' => 'job_id_invalid' ) );
}

// Run as a real administrator so capability-guarded read services behave exactly
// as they do in the admin request. Nothing in this payload writes.
$admin_ids = get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) );
if ( ! empty( $admin_ids ) ) {
	wp_set_current_user( (int) $admin_ids[0] );
}

// Resolve a bounded activation job identifier to its preparation, booking
// request and enrolment references using SELECTs only. An explicit request or
// enrolment input takes precedence over values derived from the job.
$activation_job = null;
if ( $job_id > 0 ) {
	$activation_job = dzn_diag_enrol_plain( $wpdb->get_row( $wpdb->prepare(
		"SELECT id,uid,purchase_id,preparation_id,offer_id,entitlement_id,state,attempt_count,next_attempt_at,last_error_code,checkpoint,completed_at,created_at,updated_at FROM {$wpdb->prefix}dzn_post_intro_activation_jobs WHERE id=%d",
		$job_id
	) ) );
	if ( is_array( $activation_job ) ) {
		$job_preparation_id = (int) ( $activation_job['preparation_id'] ?? 0 );
		if ( $job_preparation_id > 0 ) {
			$job_preparation = dzn_diag_enrol_plain( $wpdb->get_row( $wpdb->prepare(
				"SELECT id,booking_request_id,student_id,enrolment_id,state FROM {$wpdb->prefix}dzn_post_intro_preparations WHERE id=%d",
				$job_preparation_id
			) ) );
			if ( is_array( $job_preparation ) ) {
				if ( $request_id < 1 && (int) ( $job_preparation['booking_request_id'] ?? 0 ) > 0 ) {
					$request_id = (int) $job_preparation['booking_request_id'];
				}
				if ( '' === $enrolment_ref && (int) ( $job_preparation['enrolment_id'] ?? 0 ) > 0 ) {
					$enrolment_ref = 'ENR' . str_pad( (string) (int) $job_preparation['enrolment_id'], 6, '0', STR_PAD_LEFT );
				}
			}
		}
	}
}

$report = array(
	'ok'        => true,
	'read_only' => true,
	'requested' => array(
		'enrolment_reference' => '' === $enrolment_ref ? null : 'ENR' . $enrolment_ref,
		'request_id'          => $request_id > 0 ? $request_id : null,
		'job_id'              => $job_id > 0 ? $job_id : null,
	),
	'activation_job'         => $activation_job,
	'failed_activation_jobs' => array(),
);

// Bounded failed-job inventory: identifiers/references and safe state fields only.
$failed_jobs = $wpdb->get_results(
	"SELECT j.id,j.uid,j.preparation_id,j.offer_id,j.entitlement_id,j.state,j.attempt_count,j.last_error_code,j.checkpoint,j.created_at,j.updated_at,j.completed_at,p.booking_request_id,p.enrolment_id,p.student_id,p.state preparation_state,br.reference_code booking_request_reference,en.reference_code enrolment_reference
	   FROM {$wpdb->prefix}dzn_post_intro_activation_jobs j
	   LEFT JOIN {$wpdb->prefix}dzn_post_intro_preparations p ON p.id=j.preparation_id
	   LEFT JOIN {$wpdb->prefix}dzn_booking_requests br ON br.id=p.booking_request_id
	   LEFT JOIN {$wpdb->prefix}dzn_enrolments en ON en.id=p.enrolment_id
	  WHERE j.state='failed'
	  ORDER BY j.id DESC
	  LIMIT 20"
);
$report['failed_activation_jobs'] = array_map( 'dzn_diag_enrol_plain', is_array( $failed_jobs ) ? $failed_jobs : array() );

// --- enrolment -----------------------------------------------------------------
$enrolment = null;
if ( '' !== $enrolment_ref ) {
	$enrolment_id = (int) substr( $enrolment_ref, 3 );
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM {$wpdb->prefix}dzn_enrolments WHERE id=%d",
		$enrolment_id
	) );
	$enrolment = dzn_diag_enrol_plain( $row );
}
$report['enrolment'] = $enrolment;

// --- requested booking request -------------------------------------------------
$request = null;
if ( $request_id > 0 ) {
	$request = dzn_diag_enrol_plain( $wpdb->get_row( $wpdb->prepare(
		"SELECT * FROM {$wpdb->prefix}dzn_booking_requests WHERE id=%d",
		$request_id
	) ) );
}
$report['request'] = $request;

// --- student -------------------------------------------------------------------
$student = null;
$student_id = 0;
if ( is_array( $enrolment ) && (int) ( $enrolment['student_id'] ?? 0 ) > 0 ) {
	$student_id = (int) $enrolment['student_id'];
} elseif ( is_array( $request ) && (int) ( $request['student_id'] ?? 0 ) > 0 ) {
	$student_id = (int) $request['student_id'];
}
if ( $student_id > 0 ) {
	$student = dzn_diag_enrol_plain( $wpdb->get_row( $wpdb->prepare(
		"SELECT id,uid,reference_code,status,archived_at,created_at FROM {$wpdb->prefix}dzn_students WHERE id=%d",
		$student_id
	) ) );
}
$report['student'] = $student;

// --- booking requests, confirmations, cancellations, outcomes ------------------
$request_rows = array();
if ( $student_id > 0 ) {
	$request_rows = dzn_diag_enrol_cap( (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,student_id,requested_instrument_id,selected_intro_course_id,lifecycle_status,resolution_state,version,created_at FROM {$wpdb->prefix}dzn_booking_requests WHERE student_id=%d ORDER BY id DESC LIMIT 60",
		$student_id
	) ) );
} elseif ( is_array( $request ) ) {
	$request_rows = array( $request );
}
$report['booking_requests'] = array_values( array_map( 'dzn_diag_enrol_plain', $request_rows ) );

$request_ids = array_values( array_filter( array_map( static function ( ?array $r ): int {
	return is_array( $r ) ? (int) ( $r['id'] ?? 0 ) : 0;
}, $report['booking_requests'] ), static fn ( int $id ): bool => $id > 0 ) );

$report['confirmations']        = array();
$report['cancellations']        = array();
$report['intro_outcomes']       = array();
$report['recurring_overrides']  = array();
$report['preparations']         = array();
$report['coordination_cases']   = array();
$report['arrangements']         = array();
$report['notifications']        = array();

if ( $request_ids !== array() ) {
	$placeholders = implode( ',', array_fill( 0, count( $request_ids ), '%d' ) );

	$confirmations = $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,delivery_id,booking_request_id,requested_time_id,teacher_id,connection_id,state,version,starts_at_utc,ends_at_utc,schedule_timezone,local_wall_date,local_wall_time,provider_code,failure_reason_code,attempt_count,next_attempt_at,confirmed_at,created_at,updated_at FROM {$wpdb->prefix}dzn_booking_request_confirmations WHERE booking_request_id IN ($placeholders) ORDER BY id DESC LIMIT 60",
		...$request_ids
	) );
	$report['confirmations'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $confirmations ), 60 );

	$confirmation_ids = array_values( array_filter( array_map( static function ( ?array $c ): int {
		return is_array( $c ) ? (int) ( $c['id'] ?? 0 ) : 0;
	}, $report['confirmations'] ), static fn ( int $id ): bool => $id > 0 ) );

	if ( $confirmation_ids !== array() ) {
		$cplaceholders = implode( ',', array_fill( 0, count( $confirmation_ids ), '%d' ) );
		$report['cancellations'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id,uid,confirmation_id,booking_request_id,delivery_id,teacher_id,student_id,reason_code,previous_confirmation_state,previous_delivery_state,previous_request_lifecycle,previous_request_resolution,cancelled_at,cancelled_by FROM {$wpdb->prefix}dzn_booking_request_cancellations WHERE confirmation_id IN ($cplaceholders) ORDER BY id DESC LIMIT 60",
			...$confirmation_ids
		) ) ), 60 );

		$report['recurring_overrides'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id,uid,confirmation_id,booking_request_id,teacher_id,actor_type,actor_id,authority_basis,schedule_timezone,local_wall_date,local_wall_time,starts_at_utc,ends_at_utc,recorded_at FROM {$wpdb->prefix}dzn_booking_request_recurring_slot_overrides WHERE confirmation_id IN ($cplaceholders) ORDER BY id DESC LIMIT 60",
			...$confirmation_ids
		) ) ), 60 );
	}

	$report['intro_outcomes'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,booking_request_id,confirmation_id,teacher_id,student_id,outcome,occurred_at,source,recorded_by,recorded_at FROM {$wpdb->prefix}dzn_booking_request_intro_outcomes WHERE booking_request_id IN ($placeholders) ORDER BY id DESC LIMIT 60",
		...$request_ids
	) ) ), 60 );

	$report['preparations'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,booking_request_id,outcome_id,student_id,teacher_id,intro_lesson_id,standard_course_id,product_id,region_code,coordination_case_id,candidate_id,assent_id,proposal_family_id,proposal_option_id,proposal_version_id,provisional_event_id,arrangement_id,enrolment_id,continuation_case_id,slot_authority_id,reservation_id,offer_id,offer_uid,pattern_id,state,exception_code,prepared_at,student_action_at,teacher_notified_at,last_attempt_at,created_at,updated_at FROM {$wpdb->prefix}dzn_post_intro_preparations WHERE booking_request_id IN ($placeholders) ORDER BY id DESC LIMIT 60",
		...$request_ids
	) ) ), 60 );

	$report['coordination_cases'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,booking_request_id,state,state_reason_code,version,closed_at FROM {$wpdb->prefix}dzn_coordination_cases WHERE booking_request_id IN ($placeholders) ORDER BY id DESC LIMIT 60",
		...$request_ids
	) ) ), 60 );

	$report['arrangements'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,booking_request_id,coordination_case_id,proposal_family_id,proposal_option_id,proposal_version_id,provisional_acceptance_event_id,student_id,teacher_id,prospective_subject_ref,course_id,capacity_classification,authority_route,accepting_wordpress_user_id,confirmation_value,confirmed_at,accepted_at FROM {$wpdb->prefix}dzn_accepted_service_arrangements WHERE booking_request_id IN ($placeholders) ORDER BY id DESC LIMIT 60",
		...$request_ids
	) ) ), 60 );

	$report['notifications'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT n.id,n.uid,n.delivery_id,n.confirmation_id,n.notification_kind,n.state,n.attempt_count,n.next_attempt_at,n.last_error_code,n.handed_off_at,n.created_at,n.updated_at FROM {$wpdb->prefix}dzn_booking_request_student_notifications n INNER JOIN {$wpdb->prefix}dzn_booking_request_confirmations c ON c.id=n.confirmation_id WHERE c.booking_request_id IN ($placeholders) ORDER BY n.id DESC LIMIT 60",
		...$request_ids
	) ) ), 60 );
}

// --- lessons (introductory and canonical) --------------------------------------
$report['intro_lessons']          = array();
$report['lesson_schedule_versions'] = array();
$report['canonical_schedule_versions'] = array();
$report['canonical_lifecycle_events']  = array();
$report['canonical_delivery_outcomes'] = array();

$intro_lesson_rows = array();
if ( $student_id > 0 ) {
	$intro_lesson_rows = (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,student_id,teacher_id,course_id,enrolment_id,term_id,lesson_type,status,sequence_number,current_schedule_version_id,replacement_for_lesson_id,record_model,lifecycle_state,canonical_sequence,teacher_assignment_id,cancelled_at,completed_at,archived_at,created_at,updated_at FROM {$wpdb->prefix}dzn_lessons WHERE student_id=%d ORDER BY id DESC LIMIT 80",
		$student_id
	) );
}
$report['intro_lessons'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', $intro_lesson_rows ), 80 );

$lesson_ids = array_values( array_filter( array_map( static function ( ?array $l ): int {
	return is_array( $l ) ? (int) ( $l['id'] ?? 0 ) : 0;
}, $report['intro_lessons'] ), static fn ( int $id ): bool => $id > 0 ) );

if ( $lesson_ids !== array() ) {
	$lplaceholders = implode( ',', array_fill( 0, count( $lesson_ids ), '%d' ) );

	$report['lesson_schedule_versions'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,lesson_id,version_number,starts_at_utc,ends_at_utc,schedule_timezone,local_wall_date,local_wall_time,changed_by,created_at,superseded_at FROM {$wpdb->prefix}dzn_lesson_schedule_versions WHERE lesson_id IN ($lplaceholders) ORDER BY lesson_id,version_number LIMIT 80",
		...$lesson_ids
	) ) ), 80 );

	$report['canonical_schedule_versions'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,lesson_id,version_number,applicable_slot,enrolment_id,term_id,teacher_assignment_id,teacher_id,starts_at_utc,ends_at_utc,duration_minutes,buffer_minutes,duration_source,occupied_ends_at_utc,schedule_timezone,local_wall_date,local_wall_time,availability_basis,override_reason_code,reason_code,evidence_at,superseded_at,superseded_by_version_id,created_at FROM {$wpdb->prefix}dzn_canonical_lesson_schedule_versions WHERE lesson_id IN ($lplaceholders) ORDER BY lesson_id,version_number LIMIT 80",
		...$lesson_ids
	) ) ), 80 );

	$report['canonical_lifecycle_events'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,lesson_id,event_sequence,from_state,to_state,reason_code,evidence_channel,occurred_at,recorded_at,recorded_by FROM {$wpdb->prefix}dzn_canonical_lesson_lifecycle_events WHERE lesson_id IN ($lplaceholders) ORDER BY lesson_id,event_sequence LIMIT 80",
		...$lesson_ids
	) ) ), 80 );

	$report['canonical_delivery_outcomes'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,lesson_id,outcome_sequence,applicable_slot,enrolment_id,term_id,teacher_assignment_id,teacher_id,outcome_code,delivery_state,attendance_state,remedy_class,occurrence_attempted,schedule_version_id,occurrence_starts_at_utc,occurrence_ends_at_utc,reconciles_completion_event_id,reason_code,evidence_channel,evidence_at,superseded_at,superseded_by_outcome_id,recorded_at,recorded_by FROM {$wpdb->prefix}dzn_canonical_lesson_delivery_outcomes WHERE lesson_id IN ($lplaceholders) ORDER BY lesson_id,outcome_sequence LIMIT 80",
		...$lesson_ids
	) ) ), 80 );
}

// --- canonical continuation (the hold) ------------------------------------------
$report['continuation_cases']    = array();
$report['continuation_decisions'] = array();
$report['continuation_reservations'] = array();
$report['slot_authorities']      = array();
$report['continuation_command_counts'] = array();

if ( $student_id > 0 ) {
	$cases = (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,intro_lesson_id,intro_schedule_version_id,intro_starts_at_utc,intro_ends_at_utc,intro_timezone,intro_local_wall_date,intro_local_wall_time,student_id,teacher_id,course_id,enrolment_id,teacher_assignment_id,accepted_service_arrangement_id,rule_version,current_decision,decision_at,case_version,latest_decision_id FROM {$wpdb->prefix}dzn_canonical_continuation_cases WHERE student_id=%d ORDER BY id DESC LIMIT 20",
		$student_id
	) );
	$report['continuation_cases'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', $cases ), 20 );

	$case_ids = array_values( array_filter( array_map( static function ( ?array $c ): int {
		return is_array( $c ) ? (int) ( $c['id'] ?? 0 ) : 0;
	}, $report['continuation_cases'] ), static fn ( int $id ): bool => $id > 0 ) );

	if ( $case_ids !== array() ) {
		$kplaceholders = implode( ',', array_fill( 0, count( $case_ids ), '%d' ) );

		$report['continuation_decisions'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id,uid,continuation_case_id,decision_sequence,decision,source,actor_basis,actor_user_id,principal_link_id,guardian_grant_id,evidence_at,occurred_at,recorded_at FROM {$wpdb->prefix}dzn_canonical_continuation_decisions WHERE continuation_case_id IN ($kplaceholders) ORDER BY decision_sequence LIMIT 40",
			...$case_ids
		) ) ), 40 );

		$report['continuation_reservations'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id,uid,continuation_case_id,decision_id,slot_authority_id,teacher_id,student_id,course_id,source_intro_lesson_id,source_intro_schedule_version_id,starts_at_utc,ends_at_utc,occupied_ends_at_utc,duration_minutes,buffer_minutes,schedule_timezone,local_wall_date,local_wall_time,reserved_at,expires_at,state,rule_version,reservation_version FROM {$wpdb->prefix}dzn_canonical_continuation_reservations WHERE continuation_case_id IN ($kplaceholders) ORDER BY id DESC LIMIT 20",
			...$case_ids
		) ) ), 20 );
	}

	$intro_lesson_id_rows = array_values( array_filter( array_map( static function ( ?array $c ): int {
		return is_array( $c ) ? (int) ( $c['intro_lesson_id'] ?? 0 ) : 0;
	}, $report['continuation_cases'] ), static fn ( int $id ): bool => $id > 0 ) );

	if ( $intro_lesson_id_rows !== array() ) {
		$aplaceholders = implode( ',', array_fill( 0, count( $intro_lesson_id_rows ), '%d' ) );
		$report['slot_authorities'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id,uid,intro_lesson_id,intro_schedule_version_id,student_id,teacher_id,course_id,schedule_timezone,local_wall_date,local_wall_time,starts_at_utc,ends_at_utc,occupied_ends_at_utc,duration_minutes,buffer_minutes,authority_basis,reason_code,evidence_at,rule_version,recorded_at,recorded_by FROM {$wpdb->prefix}dzn_canonical_continuation_slot_authorities WHERE intro_lesson_id IN ($aplaceholders) ORDER BY id DESC LIMIT 20",
			...$intro_lesson_id_rows
		) ) ), 20 );
	}

	$report['continuation_command_counts'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT command_domain,operation,COUNT(*) command_count,MAX(created_at) last_created_at FROM {$wpdb->prefix}dzn_canonical_continuation_commands WHERE student_id=%d GROUP BY command_domain,operation ORDER BY command_domain,operation LIMIT 40",
		$student_id
	) ) ), 40 );
}

// --- offers, plan choices, checkout ---------------------------------------------
$report['offers']        = array();
$report['obligations']   = array();
$report['plan_choices']  = array();
$report['checkout_sessions'] = array();

if ( $student_id > 0 ) {
	$offers = (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,authority_basis,source_kind,continuation_case_id,intro_lesson_id,slot_authority_id,reservation_id,student_id,teacher_id,course_id,product_id,course_price_id,region_code,currency,base_amount_minor,discount_total_minor,amount_due_minor,plan_kind,committed_sessions,promotion_id,account_adjustment_id,calculation_version,evidence_at,issued_at,expires_at,state,offer_version FROM {$wpdb->prefix}dzn_commercial_offers WHERE student_id=%d ORDER BY id DESC LIMIT 40",
		$student_id
	) );
	$report['offers'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', $offers ), 40 );

	$offer_ids = array_values( array_filter( array_map( static function ( ?array $o ): int {
		return is_array( $o ) ? (int) ( $o['id'] ?? 0 ) : 0;
	}, $report['offers'] ), static fn ( int $id ): bool => $id > 0 ) );

	if ( $offer_ids !== array() ) {
		$oplaceholders = implode( ',', array_fill( 0, count( $offer_ids ), '%d' ) );
		$report['obligations'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id,uid,offer_id,obligation_sequence,sessions_from,sessions_to,sessions_covered,amount_minor,currency,due_at FROM {$wpdb->prefix}dzn_commercial_offer_obligations WHERE offer_id IN ($oplaceholders) ORDER BY offer_id,obligation_sequence LIMIT 60",
			...$offer_ids
		) ) ), 60 );

		$report['checkout_sessions'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id,uid,student_id,offer_id,obligation_id,amount_minor,currency,state,active_slot,provider_key,created_at,expires_at,closed_at,close_reason FROM {$wpdb->prefix}dzn_checkout_sessions WHERE offer_id IN ($oplaceholders) ORDER BY id DESC LIMIT 40",
			...$offer_ids
		) ) ), 40 );
	}

	$report['plan_choices'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,preparation_id,active_slot,student_id,plan_kind,quoted_amount_due_minor,currency,instalment_due_at,policy_version,offer_id,chosen_at,chosen_by,created_at FROM {$wpdb->prefix}dzn_post_intro_plan_choices WHERE student_id=%d ORDER BY id DESC LIMIT 40",
		$student_id
	) ) ), 40 );
}

// --- payments, entitlements, claims, patterns, activation ------------------------
$report['purchases']      = array();
$report['settlements']    = array();
$report['payment_evidence'] = array();
$report['entitlements']   = array();
$report['funding_plans']  = array();
$report['capacity_claims'] = array();
$report['claim_intervals'] = array();
$report['recurring_patterns'] = array();
$report['activation_jobs']   = array();
$report['commercial_exceptions'] = array();

if ( $student_id > 0 ) {
	$report['purchases'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,offer_id,beneficiary_student_id,product_id,currency,amount_minor,plan_kind,state,reconciliation_state,accepted_at,first_evidence_id,purchase_version FROM {$wpdb->prefix}dzn_commercial_purchases WHERE beneficiary_student_id=%d ORDER BY id DESC LIMIT 40",
		$student_id
	) ) ), 40 );

	$purchase_ids = array_values( array_filter( array_map( static function ( ?array $p ): int {
		return is_array( $p ) ? (int) ( $p['id'] ?? 0 ) : 0;
	}, $report['purchases'] ), static fn ( int $id ): bool => $id > 0 ) );

	if ( $offer_ids !== array() && $student_id > 0 ) {
		$oplaceholders = implode( ',', array_fill( 0, count( $offer_ids ), '%d' ) );
		$report['settlements'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT s.id,s.uid,s.obligation_id,s.evidence_id,s.amount_minor,s.currency,s.settled_at,o.offer_id,o.obligation_sequence,o.sessions_covered FROM {$wpdb->prefix}dzn_commercial_obligation_settlements s INNER JOIN {$wpdb->prefix}dzn_commercial_offer_obligations o ON o.id=s.obligation_id WHERE o.offer_id IN ($oplaceholders) ORDER BY s.id DESC LIMIT 60",
			...$offer_ids
		) ) ), 60 );

		$report['payment_evidence'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id,uid,reference_code,provider_key,evidence_kind,amount_minor,currency,provider_occurred_at,ingested_at,processing_state,reason_code,offer_id,purchase_id,obligation_id FROM {$wpdb->prefix}dzn_commercial_payment_evidence WHERE offer_id IN ($oplaceholders) ORDER BY id DESC LIMIT 60",
			...$offer_ids
		) ) ), 60 );
	}

	if ( is_array( $enrolment ) ) {
		$report['funding_plans'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT term_id,enrolment_id,entitlement_id,purchase_id,offer_id,committed_sessions,plan_kind,bound_at FROM {$wpdb->prefix}dzn_commercial_term_funding_plans WHERE enrolment_id=%d ORDER BY term_id DESC LIMIT 20",
			(int) $enrolment['id']
		) ) ), 20 );
	}

	$report['entitlements'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,purchase_id,beneficiary_student_id,session_count,state,term_id,enrolment_id,issued_at,bound_at,entitlement_version FROM {$wpdb->prefix}dzn_commercial_entitlements WHERE beneficiary_student_id=%d ORDER BY id DESC LIMIT 20",
		$student_id
	) ) ), 20 );

	$report['capacity_claims'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,entitlement_id,purchase_id,term_id,student_id,teacher_id,course_id,source_kind,pattern_id,predecessor_reservation_id,committed_sessions,interval_count,state,release_reason_code,established_at,released_at,claim_version,rule_version FROM {$wpdb->prefix}dzn_commercial_capacity_claims WHERE student_id=%d ORDER BY id DESC LIMIT 20",
		$student_id
	) ) ), 20 );

	$claim_ids = array_values( array_filter( array_map( static function ( ?array $cl ): int {
		return is_array( $cl ) ? (int) ( $cl['id'] ?? 0 ) : 0;
	}, $report['capacity_claims'] ), static fn ( int $id ): bool => $id > 0 ) );

	if ( $claim_ids !== array() ) {
		$clplaceholders = implode( ',', array_fill( 0, count( $claim_ids ), '%d' ) );
		$report['claim_intervals'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id,uid,claim_id,teacher_id,interval_sequence,expected_session,starts_at_utc,ends_at_utc,occupied_ends_at_utc,duration_minutes,buffer_minutes,schedule_timezone,local_wall_date,local_wall_time,state,satisfied_lesson_id,satisfied_schedule_version_id,satisfied_at,released_at,interval_version FROM {$wpdb->prefix}dzn_commercial_capacity_claim_intervals WHERE claim_id IN ($clplaceholders) ORDER BY claim_id,interval_sequence LIMIT 80",
			...$claim_ids
		) ) ), 80 );
	}

	$report['recurring_patterns'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,student_id,teacher_id,course_id,source_kind,source_slot_authority_id,intro_lesson_id,weekday,local_wall_time,schedule_timezone,duration_minutes,buffer_minutes,anchor_starts_at_utc,anchor_local_wall_date,pattern_version,rule_version,state,superseded_by_pattern_id,evidence_at,recorded_at FROM {$wpdb->prefix}dzn_commercial_recurring_patterns WHERE student_id=%d ORDER BY id DESC LIMIT 20",
		$student_id
	) ) ), 20 );

	$preparation_ids = array_values( array_filter( array_map( static function ( ?array $p ): int {
		return is_array( $p ) ? (int) ( $p['id'] ?? 0 ) : 0;
	}, $report['preparations'] ), static fn ( int $id ): bool => $id > 0 ) );

	if ( $preparation_ids !== array() ) {
		$prepplaceholders = implode( ',', array_fill( 0, count( $preparation_ids ), '%d' ) );
		$report['activation_jobs'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id,uid,purchase_id,preparation_id,offer_id,entitlement_id,state,attempt_count,next_attempt_at,last_error_code,checkpoint,completed_at,created_at,updated_at FROM {$wpdb->prefix}dzn_post_intro_activation_jobs WHERE preparation_id IN ($prepplaceholders) ORDER BY id DESC LIMIT 20",
			...$preparation_ids
		) ) ), 20 );
	}

	$report['commercial_exceptions'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,reason_code,severity,state,fingerprint,offer_id,purchase_id,obligation_id,evidence_id,claim_id,term_id,detected_at,last_seen_at,occurrence_count,resolved_at,resolved_by FROM {$wpdb->prefix}dzn_commercial_exceptions WHERE student_id=%d ORDER BY id DESC LIMIT 40",
		$student_id
	) ) ), 40 );
}

// --- terms, assignments, canonical classes ---------------------------------------
$report['terms']        = array();
$report['teacher_assignments'] = array();
$report['term_lessons'] = array();

if ( is_array( $enrolment ) ) {
	$report['terms'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,enrolment_id,sequence_number,status,lesson_allocation,replacement_allowance,starts_at,ends_at,activated_at,completed_at,payment_state,created_at,updated_at,archived_at FROM {$wpdb->prefix}dzn_terms WHERE enrolment_id=%d ORDER BY sequence_number LIMIT 20",
		(int) $enrolment['id']
	) ) ), 20 );

	$report['teacher_assignments'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,enrolment_id,teacher_id,assignment_sequence,state,applicable_slot,predecessor_assignment_id,assignment_origin,source_accepted_service_arrangement_id,assigned_at,assigned_by,terminated_at,terminated_by FROM {$wpdb->prefix}dzn_teacher_assignments WHERE enrolment_id=%d ORDER BY assignment_sequence LIMIT 20",
		(int) $enrolment['id']
	) ) ), 20 );

	$report['term_lessons'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		"SELECT id,uid,reference_code,student_id,teacher_id,course_id,enrolment_id,term_id,lesson_type,status,sequence_number,current_schedule_version_id,record_model,lifecycle_state,canonical_sequence,teacher_assignment_id,cancelled_at,completed_at,archived_at FROM {$wpdb->prefix}dzn_lessons WHERE enrolment_id=%d ORDER BY term_id,canonical_sequence,sequence_number LIMIT 80",
		(int) $enrolment['id']
	) ) ), 80 );
}

// --- audit trail ------------------------------------------------------------------
$report['audit_events'] = array();
$audit_scopes          = array();

if ( is_array( $enrolment ) ) {
	$audit_scopes[] = array( 'enrolment', (int) $enrolment['id'] );
}
foreach ( $request_ids as $rid ) {
	$audit_scopes[] = array( 'booking_request', $rid );
}
foreach ( $lesson_ids as $lid ) {
	$audit_scopes[] = array( 'lesson', $lid );
}
foreach ( $report['continuation_cases'] as $case_row ) {
	if ( is_array( $case_row ) ) {
		$audit_scopes[] = array( 'continuation_case', (int) ( $case_row['id'] ?? 0 ) );
	}
}
$audit_scopes = array_values( array_filter( $audit_scopes, static fn ( array $s ): bool => $s[1] > 0 ) );

if ( $audit_scopes !== array() ) {
	$conditions = array();
	$bindings   = array();
	foreach ( $audit_scopes as $scope ) {
		$conditions[] = '(aggregate_type = %s AND aggregate_id = %d)';
		$bindings[]   = $scope[0];
		$bindings[]   = $scope[1];
	}
	$report['audit_events'] = dzn_diag_enrol_cap( array_map( 'dzn_diag_enrol_plain', (array) $wpdb->get_results( $wpdb->prepare(
		'SELECT id,aggregate_type,aggregate_id,event_type,actor_type,actor_id,reason_code,occurred_at FROM ' . $wpdb->prefix . 'dzn_platform_audit_events WHERE ' . implode( ' OR ', $conditions ) . ' ORDER BY id DESC LIMIT 120',
		...$bindings
	) ) ), 120 );
}

dzn_diag_enrol_emit( $report );
