<?php
/**
 * Reverse one Student no-show that was recorded by mistake.
 *
 * The operator surface already owns this correction, but it is reached only
 * from the Individual case page inside the Enrolment workspace, and a closure
 * that changed the request, the confirmation and the coordination case can look
 * like a terminal state from the queue. When the mistake is certain, this
 * command performs exactly the reversal the operator panel performs, through
 * the same service, and records the same audit event.
 *
 * It is not a general write tool. It reuses
 * `IntroNoShowReversalService::assess()` / `reverse()`, so every refusal the
 * panel enforces is enforced here too:
 *   - the request must be the no-show the reference names;
 *   - a closure must keep the states it replaced (`previous_*`);
 *   - the preparation must still be the non-delivered exception;
 *   - no lesson, no issued invitation and no downstream commercial artefact
 *     may exist;
 *   - the correction is idempotent and writes one audit event.
 *
 * Safety properties:
 *   - WP-CLI only; executed only through reverse-intro-no-show.sh and the
 *     workflow-dispatch-only reverse-intro-no-show.yml;
 *   - report mode is read-only and returns the pre-state fingerprint;
 *   - execute mode requires that fingerprint, a verified full database export,
 *     the exact confirm token and the protected workflow attestation;
 *   - the acting principal is an administrator that actually holds both
 *     required capabilities, never a synthesized user;
 *   - the audit event records that administrator as the actor.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	fwrite( STDERR, "Refused: WP-CLI execution only.\n" );
	exit( 1 );
}

$dzn_rin_args = isset( $args ) && is_array( $args ) ? array_values( $args ) : array();
$dzn_rin_arg  = static function ( int $index ) use ( $dzn_rin_args ): string {
	$value = (string) ( $dzn_rin_args[ $index ] ?? '' );
	return 'none' === $value ? '' : $value;
};

$dzn_rin_mode        = strtolower( $dzn_rin_arg( 0 ) );
$dzn_rin_reference   = strtoupper( trim( $dzn_rin_arg( 1 ) ) );
$dzn_rin_confirm     = $dzn_rin_arg( 2 );
$dzn_rin_expected    = strtolower( trim( $dzn_rin_arg( 3 ) ) );
$dzn_rin_backup      = $dzn_rin_arg( 4 );
$dzn_rin_backup_sha  = strtolower( trim( $dzn_rin_arg( 5 ) ) );
$dzn_rin_attestation = $dzn_rin_arg( 6 );
$dzn_rin_note        = trim( $dzn_rin_arg( 7 ) );

$dzn_rin_confirm_token = 'REVERSE_INTRO_NO_SHOW';
// SHA-256 of the protected workflow attestation token. The preimage is never
// stored in the repository; the workflow maps the existing protected secret.
$dzn_rin_attestation_sha256 = 'b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102';

foreach ( array(
	'DZN_RIN_CONFIRM_TOKEN'         => $dzn_rin_confirm_token,
	'DZN_RIN_ATTESTATION_SHA256'    => $dzn_rin_attestation_sha256,
) as $dzn_rin_constant => $dzn_rin_value ) {
	if ( ! defined( $dzn_rin_constant ) ) {
		define( $dzn_rin_constant, $dzn_rin_value );
	}
}

global $wpdb;

function dzn_rin_emit( array $payload, int $code = 0 ): void {
	$payload['reversal_performed'] = ! empty( $payload['reversal_performed'] );
	echo wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), "\n";
	exit( $code );
}

function dzn_rin_fail( string $error, string $stage, array $extra = array() ): void {
	dzn_rin_emit( array_merge( array( 'ok' => false, 'error' => $error, 'stage' => $stage ), $extra ), 1 );
}

/**
 * Resolve the acting principal: a real administrator that holds both
 * capabilities the reversal service requires. Nothing is invented or elevated.
 *
 * @return array{actor:int,available:bool}
 */
function dzn_rin_actor(): array {
	$admins = get_users(
		array(
			'role'    => 'administrator',
			'number'  => 50,
			'orderby' => 'ID',
			'order'   => 'ASC',
			'fields'  => 'all',
		)
	);
	foreach ( (array) $admins as $admin ) {
		$id = (int) ( $admin->ID ?? 0 );
		if ( $id < 1 ) {
			continue;
		}
		if ( user_can( $id, 'dzn_manage_booking_request_coordination' ) && user_can( $id, 'dzn_manage_post_intro_automation' ) ) {
			return array( 'actor' => $id, 'available' => true );
		}
	}
	return array( 'actor' => 0, 'available' => false );
}

/**
 * The exact state the approval fingerprint covers. Only identifiers, states and
 * timestamps: no name, email, phone or free text.
 *
 * @return array<string,mixed>
 */
function dzn_rin_snapshot( string $reference, int $requestId, array $assessment, ?object $request, ?object $confirmation, ?object $preparation, bool $lesson, bool $invitation, int $actor ): array {
	return array(
		'reference'    => $reference,
		'request_id'   => $requestId,
		'request'      => array(
			'lifecycle'    => (string) ( $request->lifecycle_status ?? '' ),
			'resolution'   => (string) ( $request->resolution_state ?? '' ),
			'privacy'      => (string) ( $request->privacy_erased_at ?? '' ),
			'updated_at'   => (string) ( $request->updated_at ?? '' ),
		),
		'confirmation' => array(
			'id'       => (int) ( $confirmation->id ?? 0 ),
			'state'    => (string) ( $confirmation->state ?? '' ),
			'version'  => (int) ( $confirmation->version ?? 0 ),
			'ends_at'  => (string) ( $confirmation->ends_at_utc ?? '' ),
			'updated'  => (string) ( $confirmation->updated_at ?? '' ),
		),
		'preparation'  => array(
			'id'             => (int) ( $preparation->id ?? 0 ),
			'state'          => (string) ( $preparation->state ?? '' ),
			'exception_code' => (string) ( $preparation->exception_code ?? '' ),
			'updated_at'     => (string) ( $preparation->updated_at ?? '' ),
		),
		'assessment'   => array(
			'applicable'   => ! empty( $assessment['applicable'] ),
			'code'         => (string) ( $assessment['code'] ?? '' ),
			'outcome_id'   => (int) ( $assessment['outcome_id'] ?? 0 ),
			'cancellation_id' => (int) ( $assessment['cancellation_id'] ?? 0 ),
			'intro_ends'   => (string) ( $assessment['intro_ends_at'] ?? '' ),
		),
		'lesson'       => $lesson,
		'invitation'   => $invitation,
		'actor'        => $actor,
	);
}

/**
 * Post-execution read: the outcome must now be `delivered`, and the audit event
 * for this command must exist.
 *
 * @return array<string,mixed>
 */
function dzn_rin_post_state( int $requestId, string $key ): array {
	$dzn_rin_repo         = new \Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository();
	$dzn_rin_cancellations = new \Delnavazan\Platform\Core\Infrastructure\Repository\ConfirmedIntroBookingCancellationRepository();
	$request              = $dzn_rin_cancellations->requestForRead( $requestId );
	$confirmation         = $dzn_rin_cancellations->confirmationForRequest( $requestId, false );
	$outcome              = $dzn_rin_repo->outcomeByBooking( $requestId, false );
	$preparation          = $dzn_rin_repo->preparationByBooking( $requestId, false );
	$event                = $dzn_rin_repo->auditEventByKey( $key );
	return array(
		'outcome'              => (string) ( $outcome->outcome ?? '' ),
		'preparation_state'    => (string) ( $preparation->state ?? '' ),
		'exception_code'       => (string) ( $preparation->exception_code ?? '' ),
		'request_lifecycle'    => (string) ( $request->lifecycle_status ?? '' ),
		'request_resolution'   => (string) ( $request->resolution_state ?? '' ),
		'confirmation_state'   => (string) ( $confirmation->state ?? '' ),
		'lesson_exists'        => $dzn_rin_repo->lessonForBooking( $requestId ) !== null,
		'invitation_exists'    => $dzn_rin_repo->notificationForBookingKind( $requestId, 'post_intro_invitation' ) !== null,
		'audit_recorded'       => $event !== null && (string) ( $event->event_type ?? '' ) === \Delnavazan\Platform\Core\Application\IntroNoShowReversalService::EVENT_TYPE,
	);
}

/**
 * Read-only explanation of a refusal: which guard tripped and the records that
 * caused it. Identifiers, states and timestamps only; no name, contact or note.
 *
 * @return array<string,mixed>
 */
function dzn_rin_diagnosis( int $requestId, array $assessment, ?object $request, ?object $confirmation, ?object $preparation, ?object $lesson, bool $invitation ): array {
	global $wpdb;
	$dzn_rin_repo = new \Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository();
	$outcome      = $dzn_rin_repo->outcomeByBooking( $requestId, false );

	$reflection = new \ReflectionClass( \Delnavazan\Platform\Core\Application\IntroNoShowReversalService::class );
	$downstream = array();
	foreach ( (array) $reflection->getReflectionConstant( 'DOWNSTREAM' )->getValue() as $column ) {
		$value = (int) ( $preparation->$column ?? 0 );
		if ( $value > 0 ) {
			$downstream[ $column ] = $value;
		}
	}

	$guards = array();
	if ( $preparation === null ) {
		$guards[] = 'preparation_missing';
	} elseif ( (string) $preparation->state !== 'exception' || (string) $preparation->exception_code !== 'intro_student_no_show' ) {
		$guards[] = 'preparation_not_no_show_exception';
	}
	if ( $downstream !== array() ) {
		$guards[] = 'downstream_reference_exists';
	}
	// The booking's own introductory lesson is not a commercial relation; only a lesson bound
	// to an Enrolment or Term blocks a recorded-outcome reversal.
	if ( $dzn_rin_repo->commercialLessonForBooking( $requestId ) !== null ) {
		$guards[] = 'commercial_lesson_exists';
	}
	if ( $invitation ) {
		$guards[] = 'invitation_exists';
	}

	$schedule = null;
	if ( $lesson !== null ) {
		$version = $dzn_rin_repo->currentScheduleVersion( (int) $lesson->id );
		if ( $version !== null ) {
			$schedule = array(
				'id'              => (int) $version->id,
				'version_number'  => (int) $version->version_number,
				'starts_at_utc'   => (string) $version->starts_at_utc,
				'ends_at_utc'     => (string) $version->ends_at_utc,
				'superseded_at'   => (string) ( $version->superseded_at ?? '' ),
			);
		}
	}

	$events = $wpdb->get_results( $wpdb->prepare(
		"SELECT event_type,reason_code,actor_type,occurred_at FROM {$wpdb->prefix}dzn_platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d ORDER BY id DESC LIMIT 8",
		$requestId
	) );

	return array(
		'refusal'      => (string) ( $assessment['code'] ?? '' ),
		'guards'       => $guards,
		'request'      => array(
			'lifecycle'  => (string) ( $request->lifecycle_status ?? '' ),
			'resolution' => (string) ( $request->resolution_state ?? '' ),
			'created_at' => (string) ( $request->created_at ?? '' ),
			'updated_at' => (string) ( $request->updated_at ?? '' ),
		),
		'confirmation' => array(
			'id'            => (int) ( $confirmation->id ?? 0 ),
			'state'         => (string) ( $confirmation->state ?? '' ),
			'version'       => (int) ( $confirmation->version ?? 0 ),
			'starts_at_utc' => (string) ( $confirmation->starts_at_utc ?? '' ),
			'ends_at_utc'   => (string) ( $confirmation->ends_at_utc ?? '' ),
		),
		'outcome'      => array(
			'id'          => (int) ( $outcome->id ?? 0 ),
			'outcome'     => (string) ( $outcome->outcome ?? '' ),
			'source'      => (string) ( $outcome->source ?? '' ),
			'occurred_at' => (string) ( $outcome->occurred_at ?? '' ),
			'recorded_at' => (string) ( $outcome->recorded_at ?? '' ),
		),
		'preparation'  => array(
			'id'              => (int) ( $preparation->id ?? 0 ),
			'state'           => (string) ( $preparation->state ?? '' ),
			'exception_code'  => (string) ( $preparation->exception_code ?? '' ),
			'intro_lesson_id' => (int) ( $preparation->intro_lesson_id ?? 0 ),
			'downstream'      => $downstream,
			'prepared_at'     => (string) ( $preparation->prepared_at ?? '' ),
			'last_attempt_at' => (string) ( $preparation->last_attempt_at ?? '' ),
		),
		'lesson'       => $lesson === null ? null : array(
			'id'           => (int) $lesson->id,
			'status'       => (string) $lesson->status,
			'lesson_type'  => (string) $lesson->lesson_type,
			'record_model' => (string) ( $lesson->record_model ?? '' ),
			'enrolment_id' => (int) ( $lesson->enrolment_id ?? 0 ),
			'term_id'      => (int) ( $lesson->term_id ?? 0 ),
			'created_at'   => (string) $lesson->created_at,
			'completed_at' => (string) ( $lesson->completed_at ?? '' ),
			'cancelled_at' => (string) ( $lesson->cancelled_at ?? '' ),
			'archived_at'  => (string) ( $lesson->archived_at ?? '' ),
			'schedule'     => $schedule,
		),
		'audit'        => array_map(
			static fn( object $event ): array => array(
				'event_type'  => (string) $event->event_type,
				'reason_code' => (string) ( $event->reason_code ?? '' ),
				'actor_type'  => (string) $event->actor_type,
				'occurred_at' => (string) $event->occurred_at,
			),
			(array) $events
		),
	);
}

if ( ! in_array( $dzn_rin_mode, array( 'report', 'execute' ), true ) ) {
	dzn_rin_fail( 'mode_invalid', 'arguments' );
}
if ( ! preg_match( '/\AREQ-[0-9A-Z]{26}\z/', $dzn_rin_reference ) ) {
	dzn_rin_fail( 'request_reference_invalid', 'arguments' );
}

$dzn_rin_actor_state = dzn_rin_actor();
if ( ! $dzn_rin_actor_state['available'] ) {
	dzn_rin_fail( 'administrator_with_reversal_capabilities_unavailable', 'actor' );
}
$dzn_rin_actor = (int) $dzn_rin_actor_state['actor'];
wp_set_current_user( $dzn_rin_actor );

$dzn_rin_lookup = new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingAllocationRepository();
$dzn_rin_request_id = $dzn_rin_lookup->requestIdForReference( $dzn_rin_reference );
if ( $dzn_rin_request_id === null || $dzn_rin_request_id < 1 ) {
	dzn_rin_fail( 'request_not_found', 'lookup', array( 'reference' => $dzn_rin_reference ) );
}
$dzn_rin_request_id = (int) $dzn_rin_request_id;

$dzn_rin_reversal = new \Delnavazan\Platform\Core\Application\IntroNoShowReversalService();
$dzn_rin_cancellations = new \Delnavazan\Platform\Core\Infrastructure\Repository\ConfirmedIntroBookingCancellationRepository();
$dzn_rin_post = new \Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository();

try {
	$dzn_rin_assessment = $dzn_rin_reversal->assess( $dzn_rin_request_id );
	$dzn_rin_request    = $dzn_rin_cancellations->requestForRead( $dzn_rin_request_id );
	$dzn_rin_confirmation = $dzn_rin_cancellations->confirmationForRequest( $dzn_rin_request_id, false );
	$dzn_rin_preparation  = $dzn_rin_post->preparationByBooking( $dzn_rin_request_id, false );
	$dzn_rin_lesson_row   = $dzn_rin_post->lessonForBooking( $dzn_rin_request_id );
	$dzn_rin_lesson       = $dzn_rin_lesson_row !== null;
	$dzn_rin_invitation   = $dzn_rin_post->notificationForBookingKind( $dzn_rin_request_id, 'post_intro_invitation' ) !== null;
} catch ( \Throwable $error ) {
	dzn_rin_fail( 'assessment_failed', 'assess', array( 'detail' => mb_substr( $error->getMessage(), 0, 200 ) ) );
}

$dzn_rin_snapshot = dzn_rin_snapshot(
	$dzn_rin_reference,
	$dzn_rin_request_id,
	$dzn_rin_assessment,
	$dzn_rin_request,
	$dzn_rin_confirmation,
	$dzn_rin_preparation,
	$dzn_rin_lesson,
	$dzn_rin_invitation,
	$dzn_rin_actor
);
$dzn_rin_fingerprint = hash( 'sha256', (string) wp_json_encode( $dzn_rin_snapshot ) );

// One idempotency key per approved pre-state. A retry after a crash replays the
// recorded event instead of reversing twice; a changed pre-state cannot match
// the fingerprint the operator approved.
$dzn_rin_idempotency = 'operator-reversal-' . substr( $dzn_rin_fingerprint, 0, 40 );
$dzn_rin_audit_key   = hash_hmac( 'sha256', 'intro-no-show-reversal:' . $dzn_rin_idempotency, wp_salt( 'dzn_platform_audit' ) );

$dzn_rin_report = array(
	'ok'             => true,
	'mode'           => $dzn_rin_mode,
	'reference'      => $dzn_rin_reference,
	'request_id'     => $dzn_rin_request_id,
	'actor_id'       => $dzn_rin_actor,
	'applicable'     => ! empty( $dzn_rin_assessment['applicable'] ),
	'code'           => (string) ( $dzn_rin_assessment['code'] ?? '' ),
	'confirmation_id' => (int) ( $dzn_rin_assessment['confirmation_id'] ?? 0 ),
	'cancellation_id' => (int) ( $dzn_rin_assessment['cancellation_id'] ?? 0 ),
	'outcome_id'     => (int) ( $dzn_rin_assessment['outcome_id'] ?? 0 ),
	'preparation_id' => (int) ( $dzn_rin_assessment['preparation_id'] ?? 0 ),
	'intro_ends_at'  => (string) ( $dzn_rin_assessment['intro_ends_at'] ?? '' ),
	'lesson_exists'  => $dzn_rin_lesson,
	'invitation_exists' => $dzn_rin_invitation,
	'fingerprint'    => $dzn_rin_fingerprint,
);

if ( $dzn_rin_mode === 'report' ) {
	$dzn_rin_report['diagnosis'] = dzn_rin_diagnosis(
		$dzn_rin_request_id,
		$dzn_rin_assessment,
		$dzn_rin_request,
		$dzn_rin_confirmation,
		$dzn_rin_preparation,
		$dzn_rin_lesson_row,
		$dzn_rin_invitation
	);
	$dzn_rin_report['reversal_performed'] = false;
	dzn_rin_emit( $dzn_rin_report );
}

if ( ! hash_equals( DZN_RIN_CONFIRM_TOKEN, $dzn_rin_confirm ) ) {
	dzn_rin_fail( 'confirm_token_invalid', 'execute' );
}
if ( ! preg_match( '/\A[0-9a-f]{64}\z/', $dzn_rin_expected ) || ! hash_equals( $dzn_rin_fingerprint, $dzn_rin_expected ) ) {
	dzn_rin_fail( 'fingerprint_mismatch', 'execute', array( 'fingerprint' => $dzn_rin_fingerprint ) );
}
if ( '' === $dzn_rin_attestation || ! hash_equals( DZN_RIN_ATTESTATION_SHA256, (string) hash( 'sha256', $dzn_rin_attestation ) ) ) {
	dzn_rin_fail( 'workflow_attestation_invalid', 'execute' );
}
if ( '' === $dzn_rin_backup || ! is_file( $dzn_rin_backup ) || ! is_readable( $dzn_rin_backup ) ) {
	dzn_rin_fail( 'database_export_missing', 'execute' );
}
if ( ! preg_match( '/\A[0-9a-f]{64}\z/', $dzn_rin_backup_sha ) || ! hash_equals( $dzn_rin_backup_sha, (string) hash_file( 'sha256', $dzn_rin_backup ) ) ) {
	dzn_rin_fail( 'database_export_checksum_mismatch', 'execute' );
}
if ( ! empty( $dzn_rin_assessment ) && empty( $dzn_rin_assessment['applicable'] ) ) {
	dzn_rin_fail( (string) ( $dzn_rin_assessment['code'] ?? 'not_applicable' ), 'assess' );
}
if ( mb_strlen( $dzn_rin_note ) < 3 || mb_strlen( $dzn_rin_note ) > 500 ) {
	dzn_rin_fail( 'intro_no_show_reversal_note_required', 'execute' );
}

$dzn_rin_preparation_error = '';
try {
	$dzn_rin_result = $dzn_rin_reversal->reverse( $dzn_rin_request_id, $dzn_rin_idempotency, $dzn_rin_note );
} catch ( \Throwable $error ) {
	// `reverse()` commits the correction and only then resumes preparation. A
	// failure from `prepare()` (for example an expired continuation window) is
	// not a failed reversal, so report what actually happened instead of
	// claiming nothing changed.
	$dzn_rin_preparation_error = mb_substr( $error->getMessage(), 0, 200 );
	$dzn_rin_result            = null;
}

$dzn_rin_post_state = dzn_rin_post_state( $dzn_rin_request_id, $dzn_rin_audit_key );
if ( ! $dzn_rin_post_state['audit_recorded'] || 'delivered' !== $dzn_rin_post_state['outcome'] ) {
	dzn_rin_fail(
		'reversal_not_confirmed',
		'verify',
		array(
			'preparation_error' => $dzn_rin_preparation_error,
			'post_verification' => $dzn_rin_post_state,
		)
	);
}

$dzn_rin_report['reversal_performed']  = true;
$dzn_rin_report['post_verification']   = $dzn_rin_post_state;
$dzn_rin_report['replayed']            = (bool) ( $dzn_rin_result['replayed'] ?? false );
$dzn_rin_report['preparation_error']   = $dzn_rin_preparation_error;
dzn_rin_emit( $dzn_rin_report );
