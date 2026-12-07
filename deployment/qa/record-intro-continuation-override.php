<?php
/**
 * Record the administrator-attested recurring-slot override for one confirmed
 * Introduction, then resume the post-intro preparation.
 *
 * The continuation authority derives the weekly continuation slot from the
 * confirmed introduction and refuses to build the offer unless the Teacher's
 * published availability continuously covers that window. When the Teacher did
 * deliver the introduction at that slot — for example under a claim override —
 * the administrator can attest the agreement explicitly; that attested override
 * is what lets the platform accept the continuation slot instead of silently
 * blocking every retry behind `teacher_unavailable`.
 *
 * This command reuses the platform's own public authority
 * (`IntroLessonLifecycleService::recordAdministratorAgreementOverride`) and
 * then the platform's own `PostIntroPreparationService::retry()`. It invents no
 * scheduling rule and writes no lesson, enrolment, commercial or payment row.
 *
 * Safety properties:
 *   - WP-CLI only; executed only through record-intro-continuation-override.sh
 *     and the workflow-dispatch-only record-intro-continuation-override.yml;
 *   - report mode is read-only and returns the pre-state fingerprint;
 *   - execute mode requires that fingerprint, a verified full database export,
 *     the exact confirm token and the protected workflow attestation;
 *   - the override is recorded for the confirmation's own stored window and
 *     actor; the platform's policy decides whether it matches;
 *   - preparation resumes through the ordinary retry path, so every remaining
 *     continuation rule still applies.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	fwrite( STDERR, "Refused: WP-CLI execution only.\n" );
	exit( 1 );
}

$dzn_rio_args = isset( $args ) && is_array( $args ) ? array_values( $args ) : array();
$dzn_rio_arg  = static function ( int $index ) use ( $dzn_rio_args ): string {
	$value = (string) ( $dzn_rio_args[ $index ] ?? '' );
	return 'none' === $value ? '' : $value;
};

$dzn_rio_mode        = strtolower( '' !== $dzn_rio_arg( 0 ) ? $dzn_rio_arg( 0 ) : 'report' );
$dzn_rio_reference   = strtoupper( trim( $dzn_rio_arg( 1 ) ) );
$dzn_rio_confirm     = $dzn_rio_arg( 2 );
$dzn_rio_expected    = strtolower( trim( $dzn_rio_arg( 3 ) ) );
$dzn_rio_backup      = $dzn_rio_arg( 4 );
$dzn_rio_backup_sha  = strtolower( trim( $dzn_rio_arg( 5 ) ) );
$dzn_rio_attestation = $dzn_rio_arg( 6 );
$dzn_rio_note        = trim( $dzn_rio_arg( 7 ) );

$dzn_rio_confirm_token = 'RECORD_INTRO_OVERRIDE';
// SHA-256 of the protected workflow attestation token. The preimage is never
// stored in the repository; the workflow maps the existing protected secret.
$dzn_rio_attestation_sha256 = 'b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102';

function dzn_rio_emit( array $payload, int $code = 0 ): void {
	echo wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), "\n";
	exit( $code );
}

function dzn_rio_fail( string $error, string $stage, array $extra = array() ): void {
	dzn_rio_emit( array_merge( array( 'ok' => false, 'error' => $error, 'stage' => $stage ), $extra ), 1 );
}

/**
 * Read-only dispatch state of the post-intro invitation for one confirmation.
 *
 * The preparation reaching `prepared` is what creates the invitation row; this
 * block proves what then happened to it — queued, handed off to the provider,
 * or failed with a controlled error code.
 *
 * @return array<string,mixed>|null
 */
function dzn_rio_notification( int $confirmationId ): ?array {
	global $wpdb;
	if ( $confirmationId < 1 ) {
		return null;
	}
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT id,notification_kind,state,attempt_count,next_attempt_at,last_error_code,handed_off_at,created_at,updated_at FROM {$wpdb->prefix}dzn_booking_request_student_notifications WHERE confirmation_id=%d AND notification_kind=%s ORDER BY id DESC LIMIT 1",
		$confirmationId,
		'post_intro_invitation'
	) );
	if ( $row === null ) {
		return null;
	}
	return array(
		'id'              => (int) $row->id,
		'kind'            => (string) $row->notification_kind,
		'state'           => (string) $row->state,
		'attempt_count'   => (int) $row->attempt_count,
		'next_attempt_at' => (string) ( $row->next_attempt_at ?? '' ),
		'last_error_code' => (string) ( $row->last_error_code ?? '' ),
		'handed_off_at'   => (string) ( $row->handed_off_at ?? '' ),
		'created_at'      => (string) $row->created_at,
		'updated_at'      => (string) $row->updated_at,
	);
}

if ( ! in_array( $dzn_rio_mode, array( 'report', 'execute' ), true ) ) {
	dzn_rio_fail( 'mode_invalid', 'args' );
}

$dzn_rio_repo         = new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingAllocationRepository();
$dzn_rio_cancellations = new \Delnavazan\Platform\Core\Infrastructure\Repository\ConfirmedIntroBookingCancellationRepository();
$dzn_rio_repository   = new \Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository();

$dzn_rio_request_id = $dzn_rio_repo->requestIdForReference( $dzn_rio_reference );
if ( null === $dzn_rio_request_id ) {
	dzn_rio_fail( 'request_not_found', 'resolve', array( 'reference' => $dzn_rio_reference ) );
}

$dzn_rio_confirmation = $dzn_rio_cancellations->confirmationForRequest( (int) $dzn_rio_request_id, false );
if ( null === $dzn_rio_confirmation ) {
	dzn_rio_fail( 'booking_missing', 'resolve' );
}

$dzn_rio_preparation = $dzn_rio_repository->preparationByBooking( (int) $dzn_rio_request_id, false );
if ( null === $dzn_rio_preparation ) {
	dzn_rio_fail( 'preparation_missing', 'resolve' );
}

$dzn_rio_course_id = (int) ( $dzn_rio_preparation->standard_course_id ?? 0 );
if ( $dzn_rio_course_id < 1 ) {
	$dzn_rio_course_id = (int) ( $dzn_rio_confirmation->course_id ?? 0 );
}
if ( $dzn_rio_course_id < 1 ) {
	dzn_rio_fail( 'ongoing_course_missing', 'resolve' );
}

$dzn_rio_actor = 0;
foreach ( (array) get_users( array( 'role' => 'administrator', 'number' => 100, 'orderby' => 'ID', 'order' => 'ASC' ) ) as $dzn_rio_candidate ) {
	if ( user_can( (int) $dzn_rio_candidate->ID, 'dzn_manage_booking_request_coordination' ) ) {
		$dzn_rio_actor = (int) $dzn_rio_candidate->ID;
		break;
	}
}
if ( $dzn_rio_actor < 1 ) {
	dzn_rio_fail( 'administrator_unavailable', 'actor' );
}
wp_set_current_user( $dzn_rio_actor );

$dzn_rio_override_state = static function ( object $confirmation, ?object $override ): array {
	return array(
		'id'            => (int) ( $override->id ?? 0 ),
		'matches'       => null !== $override && \Delnavazan\Platform\Core\Application\IntroRecurringSlotOverridePolicy::matches( (array) $override, (array) $confirmation ),
		'authority'     => (string) ( $override->authority_basis ?? '' ),
		'recorded_at'   => (string) ( $override->recorded_at ?? '' ),
	);
};

$dzn_rio_override = $dzn_rio_repository->recurringSlotOverrideForConfirmation( (int) $dzn_rio_confirmation->id );
$dzn_rio_snapshot = array(
	'reference'    => $dzn_rio_reference,
	'request_id'   => (int) $dzn_rio_request_id,
	'confirmation' => array(
		'id'               => (int) $dzn_rio_confirmation->id,
		'starts_at_utc'    => (string) $dzn_rio_confirmation->starts_at_utc,
		'ends_at_utc'      => (string) $dzn_rio_confirmation->ends_at_utc,
		'schedule_timezone' => (string) $dzn_rio_confirmation->schedule_timezone,
		'local_wall_date'  => (string) $dzn_rio_confirmation->local_wall_date,
		'local_wall_time'  => (string) $dzn_rio_confirmation->local_wall_time,
		'teacher_id'       => (int) $dzn_rio_confirmation->teacher_id,
	),
	'course_id'    => $dzn_rio_course_id,
	'preparation'  => array(
		'id'             => (int) $dzn_rio_preparation->id,
		'state'          => (string) $dzn_rio_preparation->state,
		'exception_code' => (string) ( $dzn_rio_preparation->exception_code ?? '' ),
	),
	'override'     => $dzn_rio_override_state( $dzn_rio_confirmation, $dzn_rio_override ),
	'actor_id'     => $dzn_rio_actor,
);
$dzn_rio_fingerprint = hash( 'sha256', (string) wp_json_encode( $dzn_rio_snapshot ) );

if ( 'report' === $dzn_rio_mode ) {
	dzn_rio_emit( array(
		'ok'                => true,
		'mode'              => 'report',
		'reference'         => $dzn_rio_reference,
		'request_id'        => (int) $dzn_rio_request_id,
		'actor_id'          => $dzn_rio_actor,
		'confirmation'      => $dzn_rio_snapshot['confirmation'],
		'course_id'         => $dzn_rio_course_id,
		'preparation'       => $dzn_rio_snapshot['preparation'],
		'override'          => $dzn_rio_snapshot['override'],
		'override_recorded' => (bool) $dzn_rio_snapshot['override']['matches'],
		'notification'      => dzn_rio_notification( (int) $dzn_rio_confirmation->id ),
		'fingerprint'       => $dzn_rio_fingerprint,
	) );
}

if ( ! hash_equals( $dzn_rio_confirm_token, $dzn_rio_confirm ) ) {
	dzn_rio_fail( 'confirm_token_invalid', 'execute' );
}
if ( ! preg_match( '/\A[0-9a-f]{64}\z/', $dzn_rio_expected ) || ! hash_equals( $dzn_rio_fingerprint, $dzn_rio_expected ) ) {
	dzn_rio_fail( 'fingerprint_mismatch', 'execute', array( 'observed' => $dzn_rio_fingerprint ) );
}
if ( '' === $dzn_rio_attestation || ! hash_equals( $dzn_rio_attestation_sha256, (string) hash( 'sha256', $dzn_rio_attestation ) ) ) {
	dzn_rio_fail( 'workflow_attestation_invalid', 'execute' );
}
if ( '' === $dzn_rio_backup || ! is_readable( $dzn_rio_backup ) ) {
	dzn_rio_fail( 'database_export_unavailable', 'execute' );
}
if ( ! hash_equals( $dzn_rio_backup_sha, (string) hash_file( 'sha256', $dzn_rio_backup ) ) ) {
	dzn_rio_fail( 'database_export_checksum_mismatch', 'execute' );
}
if ( mb_strlen( $dzn_rio_note ) < 3 || mb_strlen( $dzn_rio_note ) > 500 ) {
	dzn_rio_fail( 'note_required', 'execute' );
}

$dzn_rio_lifecycle = new \Delnavazan\Platform\Core\Application\IntroLessonLifecycleService();
$dzn_rio_lifecycle->recordAdministratorAgreementOverride(
	(int) $dzn_rio_confirmation->id,
	(int) $dzn_rio_request_id,
	(int) $dzn_rio_confirmation->teacher_id,
	$dzn_rio_actor,
	(string) $dzn_rio_confirmation->starts_at_utc,
	(string) $dzn_rio_confirmation->ends_at_utc,
	(string) $dzn_rio_confirmation->schedule_timezone,
	(string) $dzn_rio_confirmation->local_wall_date,
	(string) $dzn_rio_confirmation->local_wall_time,
	(string) $dzn_rio_course_id
);

$dzn_rio_override = $dzn_rio_repository->recurringSlotOverrideForConfirmation( (int) $dzn_rio_confirmation->id );
$dzn_rio_override_after = $dzn_rio_override_state( $dzn_rio_confirmation, $dzn_rio_override );

$dzn_rio_retry       = array();
$dzn_rio_retry_error = '';
try {
	$dzn_rio_retry = ( new \Delnavazan\Platform\Core\Application\PostIntroPreparationService() )->retry( (int) $dzn_rio_preparation->id );
} catch ( \Throwable $dzn_rio_error ) {
	$dzn_rio_retry_error = $dzn_rio_error->getMessage();
}

$dzn_rio_after      = $dzn_rio_repository->preparationByBooking( (int) $dzn_rio_request_id, false );
$dzn_rio_state      = null === $dzn_rio_after ? '' : (string) $dzn_rio_after->state;
$dzn_rio_exception  = null === $dzn_rio_after ? '' : (string) ( $dzn_rio_after->exception_code ?? '' );
$dzn_rio_invitation = $dzn_rio_repository->notificationForBookingKind( (int) $dzn_rio_request_id, 'post_intro_invitation' ) !== null;

dzn_rio_emit( array(
	'ok'                 => true,
	'mode'               => 'execute',
	'reference'          => $dzn_rio_reference,
	'request_id'         => (int) $dzn_rio_request_id,
	'actor_id'           => $dzn_rio_actor,
	'confirmation_id'    => (int) $dzn_rio_confirmation->id,
	'course_id'          => $dzn_rio_course_id,
	'override'           => $dzn_rio_override_after,
	'override_recorded'  => (bool) $dzn_rio_override_after['matches'],
	'fingerprint'        => $dzn_rio_fingerprint,
	'retry'              => $dzn_rio_retry,
	'retry_error'        => $dzn_rio_retry_error,
	'preparation'        => array(
		'state'          => $dzn_rio_state,
		'exception_code' => $dzn_rio_exception,
		'prepared_at'    => null === $dzn_rio_after ? '' : (string) ( $dzn_rio_after->prepared_at ?? '' ),
	),
	'invitation_exists'  => $dzn_rio_invitation,
	'notification'       => dzn_rio_notification( (int) $dzn_rio_confirmation->id ),
	'post_verification'  => array(
		'override_matches'    => (bool) $dzn_rio_override_after['matches'],
		'preparation_state'   => $dzn_rio_state,
		'exception_code'      => $dzn_rio_exception,
		'invitation_exists'   => $dzn_rio_invitation,
	),
) );
