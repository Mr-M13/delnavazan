<?php
/**
 * Guarded removal of stray unscheduled canonical lessons for one paid Term.
 *
 * A paid post-intro Term materialises its weekly lessons through the activation
 * loop, which creates then schedules each canonical lesson in sequence. When an
 * operator manually issues standard lessons through the admin "issue lesson"
 * paths, and the activation loop then retries, the count-derived canonical
 * sequence can diverge from the capacity claim's expected_session, leaving the
 * Term with `authorised` lessons that were never scheduled (and whose sequence
 * slots block the recovery loop from re-materialising them). This command removes
 * exactly those stray lessons so the reviewed recovery surface
 * (`wp dzn-post-intro recover <enrolmentId> --user=1`) can re-create them
 * correctly.
 *
 * It never touches a scheduled lesson, never touches catalogue/configuration
 * data, and never touches the Term, Enrolment, Student or Teacher rows. It
 * deletes only: the stray lesson rows, their lifecycle events, and the canonical
 * lesson command rows whose result_lesson_id points at a stray (so a replayed
 * idempotency key cannot re-attach the wrong lesson).
 *
 * Safety properties:
 *   - WP-CLI only; executed only through remove-stray-canonical-lessons.sh and
 *     the workflow-dispatch-only remove-stray-canonical-lessons.yml;
 *   - report mode is read-only and returns the pre-state fingerprint;
 *   - execute mode requires that fingerprint, a verified full database export,
 *     the exact confirm token and the protected workflow attestation;
 *   - refuses a Term that is not canonical, that has no stray lesson, or that has
 *     no retained (scheduled) lesson to prove it is a partial activation;
 *   - refuses any stray lesson that a downstream table still references;
 *   - writes exactly one `post_intro.stray_lessons_removed` audit event.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	fwrite( STDERR, "Refused: WP-CLI execution only.\n" );
	exit( 1 );
}

if ( ! defined( 'DZN_STRAY_CONFIRM_TOKEN' ) ) {
	define( 'DZN_STRAY_CONFIRM_TOKEN', 'REMOVE_STRAY_LESSONS' );
}
// SHA-256 of the protected workflow attestation token. The preimage is never
// stored in the repository; the workflow maps the existing protected secret.
if ( ! defined( 'DZN_STRAY_ATTESTATION_SHA256' ) ) {
	define( 'DZN_STRAY_ATTESTATION_SHA256', 'b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102' );
}

const DZN_STRAY_CANONICAL_TERM_MODEL   = 'canonical_enrolment_term_v1';
const DZN_STRAY_CANONICAL_LESSON_MODEL = 'canonical_term_lesson_v1';

/**
 * Tables that legitimately carry a lesson_id reference to a stray lesson and are
 * part of the stray aggregate itself (removed in the same transaction) or are
 * empty by definition. Everything else with a lesson_id column is a downstream
 * dependency and blocks removal.
 */
const DZN_STRAY_LESSON_SELF = array(
	'lessons',
	'canonical_lesson_lifecycle_events',
	'canonical_lesson_schedule_versions',
);

/**
 * Pure pre-flight decision. Returns a list of refusal codes; empty means the
 * Term's stray lessons are removable. Kept free of database access so a unit
 * harness can exercise every branch.
 *
 * @param array<string,mixed> $state
 * @return array<int,string>
 */
function dzn_stray_decision( array $state ): array {
	$problems = array();
	if ( (int) ( $state['term_reference_count'] ?? 0 ) === 0 ) {
		$problems[] = 'term_not_found';
		return $problems;
	}
	if ( (int) ( $state['term_reference_count'] ?? 0 ) > 1 ) {
		$problems[] = 'term_reference_ambiguous';
		return $problems;
	}
	$term = (array) ( $state['term'] ?? array() );
	if ( (string) ( $term['record_model'] ?? '' ) !== DZN_STRAY_CANONICAL_TERM_MODEL ) {
		$problems[] = 'term_not_canonical';
	}
	if ( count( (array) ( $state['stray_lessons'] ?? array() ) ) === 0 ) {
		$problems[] = 'stray_lessons_none';
	}
	if ( count( (array) ( $state['retained_lessons'] ?? array() ) ) === 0 ) {
		$problems[] = 'term_has_no_retained_lesson';
	}
	foreach ( (array) ( $state['stray_lessons'] ?? array() ) as $lesson ) {
		if ( (string) ( $lesson['record_model'] ?? '' ) !== DZN_STRAY_CANONICAL_LESSON_MODEL
			|| (string) ( $lesson['lesson_type'] ?? '' ) !== 'standard'
			|| (string) ( $lesson['lifecycle_state'] ?? '' ) !== 'authorised'
			|| (int) ( $lesson['archived_at_present'] ?? 0 ) === 1 ) {
			$problems[] = 'stray_lesson_not_removable';
			break;
		}
	}
	if ( (int) ( $state['downstream_reference_count'] ?? 0 ) > 0 ) {
		$problems[] = 'stray_downstream_reference';
	}
	return array_values( array_unique( $problems ) );
}

function dzn_stray_emit( array $payload, int $code = 0 ): void {
	$payload['stray_removal_performed'] = ! empty( $payload['stray_removal_performed'] );
	echo wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), "\n";
	exit( $code );
}

function dzn_stray_fail( string $error, string $stage, array $extra = array() ): void {
	dzn_stray_emit( array_merge( array( 'ok' => false, 'error' => $error, 'stage' => $stage ), $extra ), 1 );
}

/** Only whitelisted identifiers are ever interpolated into SQL. */
function dzn_stray_ident( string $name ): string {
	if ( ! preg_match( '/\A[a-z0-9_]+\z/', $name ) ) {
		throw new RuntimeException( 'invalid_identifier' );
	}
	return '`' . $name . '`';
}

function dzn_stray_table( string $short ): string {
	global $wpdb;
	if ( ! preg_match( '/\A[a-z0-9_]+\z/', $short ) ) {
		throw new RuntimeException( 'invalid_identifier' );
	}
	return $wpdb->prefix . 'dzn_' . $short;
}

/**
 * Every dzn_* table that carries the given column, excluding tables whose rows
 * are part of the stray aggregate itself.
 *
 * @param array<int,string> $except
 * @return array<int,string>
 */
function dzn_stray_referencing_tables( string $column, array $except ): array {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare(
		'SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME=%s AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME',
		$column,
		$wpdb->esc_like( $wpdb->prefix . 'dzn_' ) . '%'
	) );
	$skip = array();
	foreach ( $except as $short ) {
		$skip[ $wpdb->prefix . 'dzn_' . $short ] = true;
	}
	$tables = array();
	foreach ( (array) $rows as $row ) {
		$table = (string) ( $row->TABLE_NAME ?? '' );
		if ( $table === '' || isset( $skip[ $table ] ) || ! preg_match( '/\A[A-Za-z0-9_]+\z/', $table ) ) {
			continue;
		}
		$tables[] = $table;
	}
	return $tables;
}

/** @param array<int,string> $tables */
function dzn_stray_reference_count( array $tables, string $column, int $id ): int {
	global $wpdb;
	$total = 0;
	foreach ( $tables as $table ) {
		if ( ! preg_match( '/\A[A-Za-z0-9_]+\z/', $table ) || ! preg_match( '/\A[a-z0-9_]+\z/', $column ) ) {
			throw new RuntimeException( 'invalid_identifier' );
		}
		$count = $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . dzn_stray_ident( $table ) . ' WHERE ' . dzn_stray_ident( $column ) . '=%d',
			$id
		) );
		if ( $wpdb->last_error !== '' ) {
			throw new RuntimeException( 'reference_count_failed' );
		}
		$total += (int) $count;
	}
	return $total;
}

/**
 * Load the complete pre-state for one Term. Read-only.
 *
 * @return array<string,mixed>
 */
function dzn_stray_state( string $term_reference ): array {
	global $wpdb;
	$terms_table   = dzn_stray_table( 'terms' );
	$matches       = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM {$terms_table} WHERE reference_code=%s ORDER BY id ASC",
		$term_reference
	) );
	$state = array(
		'expected_term_reference'    => $term_reference,
		'now'                        => gmdate( 'Y-m-d H:i:s' ),
		'term_reference_count'       => count( (array) $matches ),
		'term'                       => null,
		'stray_lessons'              => array(),
		'retained_lessons'           => array(),
		'downstream_reference_count' => 0,
	);
	if ( ! is_array( $matches ) || count( $matches ) !== 1 ) {
		return $state;
	}
	$row = $matches[0];
	$state['term'] = array(
		'id'               => (int) $row->id,
		'uid'              => (string) ( $row->uid ?? '' ),
		'reference_code'   => (string) ( $row->reference_code ?? '' ),
		'record_model'     => (string) ( $row->record_model ?? '' ),
		'status'           => (string) ( $row->status ?? '' ),
		'enrolment_id'     => (int) ( $row->enrolment_id ?? 0 ),
		'lesson_allocation'=> (int) ( $row->lesson_allocation ?? 0 ),
		'updated_at'       => (string) ( $row->updated_at ?? '' ),
	);
	$term_id = (int) $row->id;

	$lessons_table = dzn_stray_table( 'lessons' );
	$versions      = dzn_stray_table( 'canonical_lesson_schedule_versions' );
	$lessons       = $wpdb->get_results( $wpdb->prepare(
		"SELECT l.id, l.uid, l.record_model, l.lesson_type, l.lifecycle_state, l.canonical_sequence, l.archived_at,
		        EXISTS ( SELECT 1 FROM {$versions} v WHERE v.lesson_id = l.id ) AS has_schedule
		 FROM {$lessons_table} l
		 WHERE l.term_id=%d AND l.record_model=%s
		 ORDER BY l.canonical_sequence ASC, l.id ASC",
		$term_id,
		DZN_STRAY_CANONICAL_LESSON_MODEL
	) );
	foreach ( (array) $lessons as $lesson ) {
		$is_stray = (string) $lesson->lesson_type === 'standard'
			&& (string) $lesson->lifecycle_state === 'authorised'
			&& null === $lesson->archived_at
			&& (int) $lesson->has_schedule === 0;
		$lesson_row = array(
			'id'                    => (int) $lesson->id,
			'uid'                   => (string) ( $lesson->uid ?? '' ),
			'canonical_sequence'    => (int) $lesson->canonical_sequence,
			'lifecycle_state'       => (string) ( $lesson->lifecycle_state ?? '' ),
			'lesson_type'           => (string) ( $lesson->lesson_type ?? '' ),
			'record_model'          => (string) ( $lesson->record_model ?? '' ),
			'archived_at_present'   => null !== $lesson->archived_at ? 1 : 0,
			'has_schedule_version'  => (int) $lesson->has_schedule,
		);
		if ( $is_stray ) {
			$state['stray_lessons'][] = $lesson_row;
		} else {
			$state['retained_lessons'][] = $lesson_row;
		}
	}

	$stray_ids  = array_map( static fn( array $lesson ): int => (int) $lesson['id'], $state['stray_lessons'] );
	$referencing = dzn_stray_referencing_tables( 'lesson_id', DZN_STRAY_LESSON_SELF );
	$downstream  = 0;
	foreach ( $stray_ids as $stray_id ) {
		$downstream += dzn_stray_reference_count( $referencing, 'lesson_id', $stray_id );
	}
	$state['downstream_reference_count'] = $downstream;

	if ( $wpdb->last_error !== '' ) {
		throw new RuntimeException( 'prestate_read_failed' );
	}
	return $state;
}

/** Stable across report and execute; never includes the clock. */
function dzn_stray_fingerprint( array $state ): string {
	$canonical = array(
		'version'           => 'remove-stray-canonical-lessons-v1',
		'term'              => array(
			'id'           => (int) ( $state['term']['id'] ?? 0 ),
			'reference'    => (string) ( $state['term']['reference_code'] ?? '' ),
			'record_model' => (string) ( $state['term']['record_model'] ?? '' ),
			'status'       => (string) ( $state['term']['status'] ?? '' ),
			'updated_at'   => (string) ( $state['term']['updated_at'] ?? '' ),
		),
		'stray_lessons'     => array_map( static fn( array $lesson ): array => array(
			'id'               => (int) $lesson['id'],
			'sequence'         => (int) $lesson['canonical_sequence'],
			'lifecycle_state'  => (string) $lesson['lifecycle_state'],
		), (array) $state['stray_lessons'] ),
		'retained_lessons'  => array_map( static fn( array $lesson ): array => array(
			'id'               => (int) $lesson['id'],
			'sequence'         => (int) $lesson['canonical_sequence'],
			'has_schedule'     => (int) $lesson['has_schedule_version'],
		), (array) $state['retained_lessons'] ),
	);
	return hash( 'sha256', wp_json_encode( $canonical ) . '|' . (string) ( $state['expected_term_reference'] ?? '' ) );
}

/** @return array<string,mixed> */
function dzn_stray_public_state( array $state, array $problems, string $fingerprint ): array {
	return array(
		'term'                       => $state['term'],
		'stray_lessons'              => array_map( static fn( array $lesson ): array => array(
			'id'               => $lesson['id'],
			'canonical_sequence' => $lesson['canonical_sequence'],
			'lifecycle_state'  => $lesson['lifecycle_state'],
		), (array) $state['stray_lessons'] ),
		'retained_lessons'           => array_map( static fn( array $lesson ): array => array(
			'id'               => $lesson['id'],
			'canonical_sequence' => $lesson['canonical_sequence'],
		), (array) $state['retained_lessons'] ),
		'stray_count'                => count( (array) $state['stray_lessons'] ),
		'retained_count'             => count( (array) $state['retained_lessons'] ),
		'downstream_reference_count' => (int) $state['downstream_reference_count'],
		'refusal_codes'              => $problems,
		'fingerprint'                => $fingerprint,
	);
}

/**
 * Delete the stray lessons, their lifecycle events and their command rows in one
 * transaction, and record one audit event. Re-verifies the pre-state under lock.
 *
 * @return array<string,mixed>
 */
function dzn_stray_execute( string $term_reference, string $fingerprint ): array {
	global $wpdb;
	$now    = gmdate( 'Y-m-d H:i:s' );
	$state  = dzn_stray_state( $term_reference );
	$locked = dzn_stray_decision( $state );
	if ( $locked !== array() ) {
		throw new RuntimeException( 'preflight_refused:' . implode( ',', $locked ) );
	}
	if ( dzn_stray_fingerprint( $state ) !== $fingerprint ) {
		throw new RuntimeException( 'prestate_changed' );
	}
	$term_id   = (int) $state['term']['id'];
	$stray_ids = array_map( static fn( array $lesson ): int => (int) $lesson['id'], $state['stray_lessons'] );

	$lessons_table  = dzn_stray_table( 'lessons' );
	$events_table   = dzn_stray_table( 'canonical_lesson_lifecycle_events' );
	$commands_table = dzn_stray_table( 'canonical_lesson_commands' );
	$versions_table = dzn_stray_table( 'canonical_lesson_schedule_versions' );
	$terms_table    = dzn_stray_table( 'terms' );
	$audit          = dzn_stray_table( 'platform_audit_events' );

	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		throw new RuntimeException( 'transaction_start_failed' );
	}
	try {
		$live_term = $wpdb->get_row( $wpdb->prepare( "SELECT id,reference_code,archived_at FROM {$terms_table} WHERE id=%d FOR UPDATE", $term_id ) );
		if ( ! $live_term || (string) $live_term->reference_code !== $term_reference || null !== $live_term->archived_at ) {
			throw new RuntimeException( 'prestate_changed' );
		}
		foreach ( $stray_ids as $stray_id ) {
			$live = $wpdb->get_row( $wpdb->prepare(
				"SELECT id,lifecycle_state,archived_at FROM {$lessons_table} WHERE id=%d FOR UPDATE",
				$stray_id
			) );
			if ( ! $live || (string) $live->lifecycle_state !== 'authorised' || null !== $live->archived_at ) {
				throw new RuntimeException( 'prestate_changed' );
			}
			$version_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$versions_table} WHERE lesson_id=%d", $stray_id ) );
			if ( 0 !== $version_count ) {
				throw new RuntimeException( 'prestate_changed' );
			}
		}

		$in = implode( ',', array_map( 'intval', $stray_ids ) );

		$events_deleted = $wpdb->query( "DELETE FROM {$events_table} WHERE lesson_id IN ({$in})" );
		if ( false === $events_deleted || $wpdb->last_error !== '' ) {
			throw new RuntimeException( 'lifecycle_event_delete_failed' );
		}

		$commands_deleted = $wpdb->query( "DELETE FROM {$commands_table} WHERE result_lesson_id IN ({$in})" );
		if ( false === $commands_deleted || $wpdb->last_error !== '' ) {
			throw new RuntimeException( 'command_delete_failed' );
		}

		$lessons_deleted = $wpdb->query( "DELETE FROM {$lessons_table} WHERE id IN ({$in})" );
		if ( false === $lessons_deleted || $wpdb->last_error !== '' ) {
			throw new RuntimeException( 'lesson_delete_failed' );
		}

		$digest  = hash_hmac( 'sha256', 'remove-stray-canonical-lessons:' . $term_reference . ':' . $fingerprint, wp_salt( 'dzn_platform_audit' ) );
		$audited = $wpdb->insert( $audit, array(
			'aggregate_type'  => 'term',
			'aggregate_id'    => $term_id,
			'event_type'      => 'post_intro.stray_lessons_removed',
			'actor_type'      => 'system',
			'actor_id'        => null,
			'reason_code'     => 'remove_stray_canonical_lessons',
			'safe_detail'     => wp_json_encode( array(
				'term_reference'   => $term_reference,
				'term_id'          => $term_id,
				'stray_lesson_ids' => $stray_ids,
				'fingerprint'      => $fingerprint,
			) ),
			'idempotency_key' => $digest,
			'occurred_at'     => $now,
		) );
		if ( false === $audited ) {
			throw new RuntimeException( 'audit_write_failed' );
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			throw new RuntimeException( 'commit_failed' );
		}
	} catch ( Throwable $error ) {
		$wpdb->query( 'ROLLBACK' );
		throw $error;
	}

	return array(
		'term_id'         => $term_id,
		'stray_lesson_ids' => $stray_ids,
		'audit_digest'    => $digest,
	);
}

/** @return array<string,mixed> */
function dzn_stray_verify( int $term_id, array $stray_ids, array $retained_lessons, string $audit_digest ): array {
	global $wpdb;
	$lessons_table  = dzn_stray_table( 'lessons' );
	$versions_table = dzn_stray_table( 'canonical_lesson_schedule_versions' );
	$terms_table    = dzn_stray_table( 'terms' );
	$audit          = dzn_stray_table( 'platform_audit_events' );

	$strays_remaining = 0;
	if ( $stray_ids !== array() ) {
		$strays_remaining = (int) $wpdb->get_var(
			'SELECT COUNT(*) FROM ' . dzn_stray_ident( $lessons_table ) . ' WHERE id IN (' . implode( ',', array_map( 'intval', $stray_ids ) ) . ')'
		);
	}

	$retained_intact = true;
	foreach ( $retained_lessons as $lesson ) {
		$retained_id = (int) $lesson['id'];
		$row         = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$lessons_table} WHERE id=%d AND archived_at IS NULL", $retained_id ) );
		if ( ! $row ) {
			$retained_intact = false;
			break;
		}
		if ( (int) ( $lesson['has_schedule_version'] ?? 0 ) === 1 ) {
			$has_version = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$versions_table} WHERE lesson_id=%d", $retained_id ) );
			if ( $has_version < 1 ) {
				$retained_intact = false;
				break;
			}
		}
	}

	$term_intact    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$terms_table} WHERE id=%d AND archived_at IS NULL", $term_id ) ) === 1;
	$audit_recorded = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$audit} WHERE idempotency_key=%s", $audit_digest ) ) === 1;

	return array(
		'stray_lessons_remaining' => $strays_remaining,
		'retained_lessons_intact' => $retained_intact,
		'term_intact'             => $term_intact,
		'audit_recorded'          => $audit_recorded,
	);
}

// ---------------------------------------------------------------------------
// Entry point
// ---------------------------------------------------------------------------

if ( defined( 'DZN_STRAY_PAYLOAD_LIBRARY' ) ) {
	return;
}

$dzn_stray_args = isset( $args ) && is_array( $args ) ? array_values( $args ) : array();
$dzn_stray_arg  = static function ( int $index ) use ( $dzn_stray_args ): string {
	$value = (string) ( $dzn_stray_args[ $index ] ?? '' );
	return 'none' === $value ? '' : $value;
};

$dzn_stray_mode       = strtolower( '' !== $dzn_stray_arg( 0 ) ? $dzn_stray_arg( 0 ) : 'report' );
$dzn_stray_term       = strtoupper( trim( $dzn_stray_arg( 1 ) ) );
$dzn_stray_confirm    = $dzn_stray_arg( 2 );
$dzn_stray_expected   = strtolower( trim( $dzn_stray_arg( 3 ) ) );
$dzn_stray_backup     = $dzn_stray_arg( 4 );
$dzn_stray_backup_sha = strtolower( trim( $dzn_stray_arg( 5 ) ) );
$dzn_stray_attest     = $dzn_stray_arg( 6 );

if ( ! in_array( $dzn_stray_mode, array( 'report', 'execute' ), true ) ) {
	dzn_stray_fail( 'mode_invalid', 'args' );
}
if ( ! preg_match( '/\ADZN-TRM-[A-Z0-9]+\z/', $dzn_stray_term ) ) {
	dzn_stray_fail( 'term_reference_invalid', 'args' );
}

try {
	$dzn_stray_state = dzn_stray_state( $dzn_stray_term );
} catch ( Throwable $error ) {
	dzn_stray_fail( $error->getMessage(), 'prestate' );
}

$dzn_stray_problems    = dzn_stray_decision( $dzn_stray_state );
$dzn_stray_fingerprint = dzn_stray_fingerprint( $dzn_stray_state );
$dzn_stray_public      = dzn_stray_public_state( $dzn_stray_state, $dzn_stray_problems, $dzn_stray_fingerprint );

if ( 'report' === $dzn_stray_mode ) {
	// Report always exits 0 so the workflow can print the refusal codes; the
	// workflow asserts .ok == true before it offers a fingerprint.
	dzn_stray_emit( array_merge(
		array( 'ok' => $dzn_stray_problems === array(), 'mode' => 'report', 'stray_removal_performed' => false ),
		$dzn_stray_public
	), 0 );
}

if ( DZN_STRAY_CONFIRM_TOKEN !== $dzn_stray_confirm ) {
	dzn_stray_fail( 'confirm_token_invalid', 'args', $dzn_stray_public );
}
if ( ! preg_match( '/\A[0-9a-f]{64}\z/', $dzn_stray_expected ) || $dzn_stray_expected !== $dzn_stray_fingerprint ) {
	dzn_stray_fail( 'fingerprint_mismatch', 'fingerprint', $dzn_stray_public );
}
if ( '' === $dzn_stray_attest || ! hash_equals( DZN_STRAY_ATTESTATION_SHA256, hash( 'sha256', $dzn_stray_attest ) ) ) {
	dzn_stray_fail( 'attestation_invalid', 'attestation' );
}
if ( '' === $dzn_stray_backup || ! is_readable( $dzn_stray_backup ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $dzn_stray_backup_sha ) ) {
	dzn_stray_fail( 'backup_unavailable', 'backup' );
}
if ( ! hash_equals( $dzn_stray_backup_sha, (string) hash_file( 'sha256', $dzn_stray_backup ) ) ) {
	dzn_stray_fail( 'backup_checksum_mismatch', 'backup' );
}
if ( filesize( $dzn_stray_backup ) < 65536 ) {
	dzn_stray_fail( 'backup_implausibly_small', 'backup' );
}
if ( $dzn_stray_problems !== array() ) {
	dzn_stray_fail( 'preflight_refused', 'preflight', $dzn_stray_public );
}

try {
	$dzn_stray_result = dzn_stray_execute( $dzn_stray_term, $dzn_stray_fingerprint );
} catch ( Throwable $error ) {
	dzn_stray_fail( $error->getMessage(), 'execute', $dzn_stray_public );
}

$dzn_stray_verification = dzn_stray_verify(
	(int) $dzn_stray_result['term_id'],
	(array) $dzn_stray_result['stray_lesson_ids'],
	(array) $dzn_stray_state['retained_lessons'],
	(string) $dzn_stray_result['audit_digest']
);

$dzn_stray_verified = 0 === $dzn_stray_verification['stray_lessons_remaining']
	&& $dzn_stray_verification['retained_lessons_intact']
	&& $dzn_stray_verification['term_intact']
	&& $dzn_stray_verification['audit_recorded'];

dzn_stray_emit( array_merge(
	array(
		'ok'                     => $dzn_stray_verified,
		'mode'                   => 'execute',
		'stray_removal_performed' => true,
		'removed'                => array(
			'term_id'          => (int) $dzn_stray_result['term_id'],
			'stray_lesson_ids' => array_map( 'intval', (array) $dzn_stray_result['stray_lesson_ids'] ),
		),
		'post_verification'      => $dzn_stray_verification,
		'backup_sha256'          => $dzn_stray_backup_sha,
	),
	$dzn_stray_public
), $dzn_stray_verified ? 0 : 1 );
