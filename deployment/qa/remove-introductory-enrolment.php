<?php
/**
 * Guarded removal of one Student's introductory Enrolment and its introductory
 * booking Requests.
 *
 * A Student who never continued after an introductory booking keeps a closed
 * Declined/Cancelled booking request and a converted introductory Enrolment
 * ("ENR…") in the Academy queues, with no in-app removal path (the generic
 * archive path refuses converted enrolments, and erased requests are refused
 * once closed). This command removes exactly that graph:
 *
 *   - the named booking requests are hard-deleted together with every row of
 *     the same user-activity chain that references them (the graph discovered
 *     through the reviewed purge-table classification);
 *   - the named enrolment is hard-deleted together with the same chain;
 *   - any Terms and Lessons under the enrolment are archived in order, never
 *     deleted (payment-recorded, already-started, externally-linked or
 *     otherwise referenced lessons are refused);
 *   - the Student and WordPress account rows are never touched;
 *   - catalogue/configuration tables are counted before and after and must be
 *     unchanged;
 *   - money, provider, canonical-class, post-intro automation and notification
 *     tables are never collected or deleted: any row in one of those families
 *     that still references the removal graph refuses the whole command.
 *
 * Safety properties:
 *   - WP-CLI only; executed only through remove-introductory-enrolment.sh and
 *     the workflow-dispatch-only remove-introductory-enrolment.yml;
 *   - report mode is read-only and returns the pre-state fingerprint;
 *   - execute mode requires that fingerprint, a verified full database export,
 *     the exact confirm token, the protected workflow attestation and a 3–500
 *     character correction note;
 *   - refuses a request that is not closed, already privacy-erased or owned by
 *     another Student; refuses an archived enrolment or an unavailable Student;
 *   - writes one `enrolment.introductory_removal` and one
 *     `booking_request.introductory_removal` audit event per removed request.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	fwrite( STDERR, "Refused: WP-CLI execution only.\n" );
	exit( 1 );
}

if ( ! defined( 'DZN_REMOVE_CONFIRM_TOKEN' ) ) {
	define( 'DZN_REMOVE_CONFIRM_TOKEN', 'REMOVE_INTRO_ENROLMENT' );
}
// SHA-256 of the protected workflow attestation token. The preimage is never
// stored in the repository; the workflow maps the existing protected secret.
if ( ! defined( 'DZN_REMOVE_ATTESTATION_SHA256' ) ) {
	define( 'DZN_REMOVE_ATTESTATION_SHA256', 'b74053a74d5419f2bb026036e1dd05ca233b7ccef2df5949acd4ef1303041102' );
}

const DZN_REMOVE_VERSION = 'remove-introductory-enrolment-v1';

/**
 * Tables that carry the enrolment's class material. Terms and Lessons are
 * archived in order, never deleted; schedule versions stay valid history.
 */
const DZN_REMOVE_ARCHIVE_SCOPE = array(
	'terms',
	'lessons',
	'lesson_schedule_versions',
);

/**
 * Table families that are never collected or deleted by the graph walk. A row
 * in one of these tables that still references the removal graph blocks the
 * command (downstream_reference_exists) so money, provider, canonical-class,
 * automation and notification records can never be deleted here. The Student
 * and Teacher principal tables are also listed so the walk can never collect
 * a principal row even if a future column change added a reference.
 */
const DZN_REMOVE_EXCLUDED_PREFIXES = array(
	'commercial_',
	'finance_',
	'intro_payment_',
	'payment_execution_',
	'payment_provider_',
	'collection_intent_',
	'refund_review_',
	'renewal_cycle_',
	'recurring_enrolment',
	'recurring_protection',
	'canonical_',
	'post_intro_',
	'direct_term_',
	'notification',
	'portal_',
	'provider_',
	'integration_',
	'consent_',
	'god_mode_',
	'telnyx_',
	'meet_',
	'livekit_',
	'recording',
	'whatsapp_booking_groups',
);

const DZN_REMOVE_EXCLUDED_EXACT = array(
	'students',
	'teachers',
	'checkout_sessions',
	'intro_checkout_sessions',
	'account_claim_attempts',
	'academy_directory_contacts',
);

/**
 * Tables that legitimately carry a lesson_id reference to one of the archived
 * lessons (they keep the lesson as history) or are empty by definition.
 * Everything else with a lesson_id column is a downstream dependency and
 * blocks removal.
 */
const DZN_REMOVE_LESSON_SELF = array(
	'lessons',
	'lesson_schedule_versions',
);

function dzn_remove_emit( array $payload, int $code = 0 ): void {
	$payload['removal_performed'] = ! empty( $payload['removal_performed'] );
	echo wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), "\n";
	exit( $code );
}

function dzn_remove_fail( string $error, string $stage, array $extra = array() ): void {
	dzn_remove_emit( array_merge( array( 'ok' => false, 'error' => $error, 'stage' => $stage ), $extra ), 1 );
}

/** Only whitelisted identifiers are ever interpolated into SQL. */
function dzn_remove_ident( string $name ): string {
	if ( ! preg_match( '/\A[a-z0-9_]+\z/', $name ) ) {
		throw new RuntimeException( 'invalid_identifier' );
	}
	return '`' . $name . '`';
}

function dzn_remove_table( string $short ): string {
	global $wpdb;
	if ( ! preg_match( '/\A[a-z0-9_]+\z/', $short ) ) {
		throw new RuntimeException( 'invalid_identifier' );
	}
	return $wpdb->prefix . 'dzn_' . $short;
}

function dzn_remove_plan( string $file ): array {
	if ( '' === $file || ! is_readable( $file ) || 'purge-test-data-tables.php' !== basename( $file ) ) {
		throw new RuntimeException( 'plan_file_unavailable' );
	}
	$plan = require $file;
	if ( ! is_array( $plan ) || ! isset( $plan['preserve'], $plan['purge'] ) ) {
		throw new RuntimeException( 'plan_file_invalid' );
	}
	return $plan;
}

function dzn_remove_columns( string $physical ): array {
	static $cache = array();
	if ( isset( $cache[ $physical ] ) ) {
		return $cache[ $physical ];
	}
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare(
		'SELECT COLUMN_NAME,DATA_TYPE,COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s ORDER BY ORDINAL_POSITION',
		$physical
	) );
	$columns = array();
	foreach ( (array) $rows as $row ) {
		$name = (string) ( $row->COLUMN_NAME ?? '' );
		if ( '' === $name ) {
			continue;
		}
		$columns[ $name ] = array(
			'type' => strtolower( (string) ( $row->DATA_TYPE ?? '' ) ),
			'key'  => (string) ( $row->COLUMN_KEY ?? '' ),
		);
	}
	$cache[ $physical ] = $columns;
	return $columns;
}

function dzn_remove_table_exists( string $physical ): bool {
	static $cache = array();
	if ( isset( $cache[ $physical ] ) ) {
		return $cache[ $physical ];
	}
	global $wpdb;
	$exists = (int) $wpdb->get_var( $wpdb->prepare(
		'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',
		$physical
	) ) === 1;
	$cache[ $physical ] = $exists;
	return $exists;
}

/**
 * @param list<array{column:string,ids:list<int>,extra?:string}> $conditions
 * @return array{sql:string,args:list<int>}
 */
function dzn_remove_condition_sql( array $conditions ): array {
	$parts = array();
	$args  = array();
	foreach ( $conditions as $condition ) {
		$ids = array_values( array_unique( array_map( 'intval', (array) ( $condition['ids'] ?? array() ) ) ) );
		if ( ! $ids ) {
			continue;
		}
		$column = dzn_remove_ident( (string) $condition['column'] );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$part = $column . ' IN (' . $placeholders . ')';
		$extra = trim( (string) ( $condition['extra'] ?? '' ) );
		if ( '' !== $extra ) {
			$part = '(' . $extra . ' AND ' . $part . ')';
		}
		$parts[] = $part;
		$args    = array_merge( $args, $ids );
	}
	return array( 'sql' => implode( ' OR ', $parts ), 'args' => $args );
}

/** @return list<int> */
function dzn_remove_ids_for_conditions( string $physical, array $conditions ): array {
	$where = dzn_remove_condition_sql( $conditions );
	if ( '' === $where['sql'] ) {
		return array();
	}
	global $wpdb;
	$sql = 'SELECT id FROM ' . dzn_remove_ident( $physical ) . ' WHERE ' . $where['sql'];
	$rows = $wpdb->get_col( $wpdb->prepare( $sql, ...$where['args'] ) );
	return array_values( array_unique( array_map( 'intval', (array) $rows ) ) );
}

/** @param list<int> $ids */
function dzn_remove_rows_by_id( string $physical, array $ids, int &$deleted ): int {
	global $wpdb;
	$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
	$total = 0;
	foreach ( array_chunk( $ids, 500 ) as $chunk ) {
		$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
		$sql = 'DELETE FROM ' . dzn_remove_ident( $physical ) . ' WHERE id IN (' . $placeholders . ')';
		$result = $wpdb->query( $wpdb->prepare( $sql, ...$chunk ) );
		if ( false === $result ) {
			throw new RuntimeException( 'delete_failed:' . $physical . ':' . (string) $wpdb->last_error );
		}
		$total += (int) $result;
	}
	$deleted += $total;
	return $total;
}

function dzn_remove_rows_by_conditions( string $physical, array $conditions, int &$deleted ): int {
	$where = dzn_remove_condition_sql( $conditions );
	if ( '' === $where['sql'] ) {
		return 0;
	}
	global $wpdb;
	$sql = 'DELETE FROM ' . dzn_remove_ident( $physical ) . ' WHERE ' . $where['sql'];
	$result = $wpdb->query( $wpdb->prepare( $sql, ...$where['args'] ) );
	if ( false === $result ) {
		throw new RuntimeException( 'delete_failed:' . $physical . ':' . (string) $wpdb->last_error );
	}
	$deleted += (int) $result;
	return (int) $result;
}

function dzn_remove_excluded( string $short ): bool {
	foreach ( DZN_REMOVE_EXCLUDED_PREFIXES as $prefix ) {
		if ( str_starts_with( $short, $prefix ) ) {
			return true;
		}
	}
	return in_array( $short, DZN_REMOVE_EXCLUDED_EXACT, true );
}

/**
 * Purge tables the walk may delete from: the reviewed purge classification
 * minus the archive scope, the accepted service arrangement (handled by its
 * own guard and removal step) and every excluded family.
 *
 * @return list<string>
 */
function dzn_remove_scope( array $plan ): array {
	$scope = array();
	foreach ( (array) $plan['purge'] as $short ) {
		$short = (string) $short;
		if ( in_array( $short, DZN_REMOVE_ARCHIVE_SCOPE, true ) ) {
			continue;
		}
		if ( 'accepted_service_arrangements' === $short ) {
			continue;
		}
		if ( dzn_remove_excluded( $short ) ) {
			continue;
		}
		$scope[] = $short;
	}
	return $scope;
}

/**
 * Map discovered ids into the removal graph. The mapping deliberately covers
 * only references that belong to the introductory booking/enrolment chain:
 * there is no student_id, teacher_id, term_id, lesson_id, schedule-version,
 * commercial or finance column here, so a principal row, a class row or a
 * money row can never be collected.
 *
 * @return array<string,list<int>>
 */
function dzn_remove_conditions_for_table( string $short, array $columns, array $sets ): array {
	$conditions = array();
	$map = array(
		'booking_request_id' => 'booking_requests',
		'enrolment_id'       => 'enrolments',
		'confirmation_id'    => 'booking_request_confirmations',
		'delivery_id'        => 'booking_request_teacher_deliveries',
		'coordination_case_id' => 'coordination_cases',
		'proposal_family_id' => 'proposal_families',
		'proposal_option_id' => 'proposal_options',
		'requested_time_id'  => 'booking_request_requested_times',
		'assignment_id'      => 'teacher_assignments',
	);
	if ( str_starts_with( $short, 'booking_allocation_' ) ) {
		$map['offer_id'] = 'booking_allocation_offers';
	}
	foreach ( $map as $column => $entity ) {
		if ( isset( $columns[ $column ] ) && ! empty( $sets[ $entity ] ) ) {
			$conditions[] = array( 'column' => $column, 'ids' => $sets[ $entity ] );
		}
	}
	if ( 'operational_exceptions' === $short ) {
		if ( ! empty( $sets['booking_requests'] ?? array() ) ) {
			$conditions[] = array( 'column' => 'entity_id', 'ids' => $sets['booking_requests'], 'extra' => "entity_type='booking_request'" );
		}
		if ( ! empty( $sets['enrolments'] ?? array() ) ) {
			$conditions[] = array( 'column' => 'entity_id', 'ids' => $sets['enrolments'], 'extra' => "entity_type='enrolment'" );
		}
	}
	if ( in_array( $short, array( 'platform_audit_events', 'platform_outbox' ), true ) ) {
		if ( ! empty( $sets['booking_requests'] ?? array() ) ) {
			$conditions[] = array( 'column' => 'aggregate_id', 'ids' => $sets['booking_requests'], 'extra' => "aggregate_type='booking_request'" );
		}
		if ( ! empty( $sets['enrolments'] ?? array() ) ) {
			$conditions[] = array( 'column' => 'aggregate_id', 'ids' => $sets['enrolments'], 'extra' => "aggregate_type='enrolment'" );
		}
	}
	return $conditions;
}

/**
 * Iteratively follow the removal graph through the walk scope until fixpoint.
 *
 * @param array<string,list<int>> $sets
 * @return array<string,list<int>>
 */
function dzn_remove_discover( array $plan, array $sets ): array {
	$scope = dzn_remove_scope( $plan );
	for ( $pass = 0; $pass < 12; $pass++ ) {
		$changed = false;
		foreach ( $scope as $short ) {
			$short = (string) $short;
			$physical = dzn_remove_table( $short );
			if ( ! dzn_remove_table_exists( $physical ) ) {
				continue;
			}
			$columns = dzn_remove_columns( $physical );
			if ( ! isset( $columns['id'] ) ) {
				continue;
			}
			$conditions = dzn_remove_conditions_for_table( $short, $columns, $sets );
			if ( ! $conditions ) {
				continue;
			}
			$ids = dzn_remove_ids_for_conditions( $physical, $conditions );
			$new = array_values( array_diff( $ids, $sets[ $short ] ?? array() ) );
			if ( $new ) {
				$sets[ $short ] = array_values( array_unique( array_merge( $sets[ $short ] ?? array(), $ids ) ) );
				$changed = true;
			}
		}
		if ( ! $changed ) {
			break;
		}
	}
	foreach ( $sets as $short => $ids ) {
		sort( $ids, SORT_NUMERIC );
		$sets[ $short ] = array_values( array_unique( array_map( 'intval', $ids ) ) );
	}
	return $sets;
}

/**
 * Every dzn_* table that carries the given column, excluding tables whose rows
 * are part of the archived lesson aggregate itself.
 *
 * @param array<int,string> $except
 * @return array<int,string>
 */
function dzn_remove_referencing_tables( string $column, array $except ): array {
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
function dzn_remove_reference_count( array $tables, string $column, int $id ): int {
	global $wpdb;
	$total = 0;
	foreach ( $tables as $table ) {
		if ( ! preg_match( '/\A[A-Za-z0-9_]+\z/', $table ) || ! preg_match( '/\A[a-z0-9_]+\z/', $column ) ) {
			throw new RuntimeException( 'invalid_identifier' );
		}
		$count = $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . dzn_remove_ident( $table ) . ' WHERE ' . dzn_remove_ident( $column ) . '=%d',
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
 * Resolve the enrolment reference in both display forms. The admin UI renders
 * `ENR-000018` without the dash (`ENR000018`) while the stored reference_code
 * keeps it; both inputs must resolve to the same single row.
 *
 * @return array{plain:string,candidates:list<string>}
 */
function dzn_remove_enrolment_candidates( string $enrolment_ref ): array {
	$plain = str_replace( '-', '', $enrolment_ref );
	$candidates = array( $enrolment_ref );
	if ( str_starts_with( $plain, 'ENR' ) && strlen( $plain ) > 3 ) {
		$dashed = 'ENR-' . substr( $plain, 3 );
		if ( ! in_array( $dashed, $candidates, true ) ) {
			$candidates[] = $dashed;
		}
	}
	return array( 'plain' => $plain, 'candidates' => array_values( array_unique( $candidates ) ) );
}

/**
 * Load the complete read-only pre-state for one enrolment and its named
 * requests.
 *
 * @param list<string> $request_refs
 * @return array<string,mixed>
 */
function dzn_remove_state( string $enrolment_ref, array $request_refs, array $plan ): array {
	global $wpdb;
	$state = array(
		'expected_enrolment_reference' => $enrolment_ref,
		'expected_request_references'  => array_values( $request_refs ),
		'now'                          => gmdate( 'Y-m-d H:i:s' ),
		'enrolment_reference_count'    => 0,
		'enrolment'                    => null,
		'student'                      => null,
		'requests'                     => array(),
		'terms'                        => array(),
		'lessons'                      => array(),
		'outside_lessons'              => array(),
		'preparations'                 => array(),
		'downstream_reference_count'   => 0,
		'downstream_references'        => array(),
		'lesson_reference_count'       => 0,
		'delete_sets'                  => array(),
		'arrangement'                  => array( 'id' => 0, 'reference_code' => '', 'missing' => 0, 'shared_count' => 0, 'removable' => false, 'reference_count' => 0, 'references' => array() ),
		'preserve_counts'              => array(),
	);

	$enrolments_table = dzn_remove_table( 'enrolments' );
	$resolved = dzn_remove_enrolment_candidates( $enrolment_ref );
	$placeholders = implode( ',', array_fill( 0, count( $resolved['candidates'] ), '%s' ) );
	$matches = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM {$enrolments_table} WHERE reference_code IN ({$placeholders}) ORDER BY id ASC",
		...$resolved['candidates']
	) );
	$state['enrolment_reference_count'] = count( (array) $matches );
	if ( count( (array) $matches ) !== 1 ) {
		return $state;
	}
	$row = $matches[0];
	$state['enrolment'] = array(
		'id'               => (int) $row->id,
		'uid'              => (string) ( $row->uid ?? '' ),
		'reference_code'   => (string) ( $row->reference_code ?? '' ),
		'record_model'     => (string) ( $row->record_model ?? '' ),
		'status'           => (string) ( $row->status ?? '' ),
		'lifecycle_state'  => (string) ( $row->lifecycle_state ?? '' ),
		'student_id'       => (int) ( $row->student_id ?? 0 ),
		'teacher_id'       => (int) ( $row->teacher_id ?? 0 ),
		'course_id'        => (int) ( $row->course_id ?? 0 ),
		'accepted_service_arrangement_id' => (int) ( $row->accepted_service_arrangement_id ?? 0 ),
		'archived_at_present' => null !== $row->archived_at ? 1 : 0,
		'updated_at'       => (string) ( $row->updated_at ?? '' ),
	);
	$enrolment_id = (int) $row->id;

	$students_table = dzn_remove_table( 'students' );
	$student_id = (int) ( $row->student_id ?? 0 );
	$student = null;
	if ( $student_id > 0 ) {
		$student = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$students_table} WHERE id=%d LIMIT 1", $student_id ) );
	}
	$state['student'] = array(
		'id'             => $student_id,
		'reference_code' => (string) ( $student->reference_code ?? '' ),
		'available'      => ( null !== $student && null === $student->archived_at && 'archived' !== (string) ( $student->status ?? '' ) ) ? 1 : 0,
	);

	$requests_table = dzn_remove_table( 'booking_requests' );
	foreach ( $request_refs as $request_ref ) {
		$request_matches = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$requests_table} WHERE reference_code=%s ORDER BY id ASC",
			$request_ref
		) );
		$entry = array(
			'expected_reference' => $request_ref,
			'reference_count'    => count( (array) $request_matches ),
			'id'                 => 0,
			'uid'                => '',
			'reference_code'     => '',
			'student_id'         => 0,
			'lifecycle_status'   => '',
			'resolution_state'   => '',
			'privacy_erased_at_present' => 0,
			'updated_at'         => '',
		);
		if ( count( (array) $request_matches ) === 1 ) {
			$req = $request_matches[0];
			$entry['id']                 = (int) $req->id;
			$entry['uid']                = (string) ( $req->uid ?? '' );
			$entry['reference_code']     = (string) ( $req->reference_code ?? '' );
			$entry['student_id']         = (int) ( $req->student_id ?? 0 );
			$entry['lifecycle_status']   = (string) ( $req->lifecycle_status ?? '' );
			$entry['resolution_state']   = (string) ( $req->resolution_state ?? '' );
			$entry['privacy_erased_at_present'] = null !== $req->privacy_erased_at ? 1 : 0;
			$entry['updated_at']         = (string) ( $req->updated_at ?? '' );
		}
		$state['requests'][] = $entry;
	}

	$terms_table = dzn_remove_table( 'terms' );
	$terms = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM {$terms_table} WHERE enrolment_id=%d AND archived_at IS NULL ORDER BY sequence_number ASC, id ASC",
		$enrolment_id
	) );
	$term_ids = array();
	foreach ( (array) $terms as $term ) {
		$term_ids[] = (int) $term->id;
		$state['terms'][] = array(
			'id'               => (int) $term->id,
			'reference_code'   => (string) ( $term->reference_code ?? '' ),
			'status'           => (string) ( $term->status ?? '' ),
			'record_model'     => (string) ( $term->record_model ?? '' ),
			'payment_state'    => (string) ( $term->payment_state ?? '' ),
			'archived_at_present' => null !== $term->archived_at ? 1 : 0,
			'updated_at'       => (string) ( $term->updated_at ?? '' ),
		);
	}

	$lessons_table = dzn_remove_table( 'lessons' );
	$versions_table = dzn_remove_table( 'lesson_schedule_versions' );
	if ( $term_ids ) {
		$in = implode( ',', array_map( 'intval', $term_ids ) );
		$lessons = $wpdb->get_results(
			"SELECT l.*, v.starts_at_utc AS starts_at_utc, v.ends_at_utc AS ends_at_utc
			 FROM {$lessons_table} l
			 LEFT JOIN {$versions_table} v ON v.id = l.current_schedule_version_id AND v.superseded_at IS NULL
			 WHERE l.term_id IN ({$in}) AND l.archived_at IS NULL
			 ORDER BY l.sequence_number ASC, l.id ASC"
		);
		foreach ( (array) $lessons as $lesson ) {
			$state['lessons'][] = array(
				'id'               => (int) $lesson->id,
				'reference_code'   => (string) ( $lesson->reference_code ?? '' ),
				'status'           => (string) ( $lesson->status ?? '' ),
				'record_model'     => (string) ( $lesson->record_model ?? '' ),
				'lesson_type'      => (string) ( $lesson->lesson_type ?? '' ),
				'booking_request_id' => (int) ( $lesson->booking_request_id ?? 0 ),
				'starts_at_utc'    => (string) ( $lesson->starts_at_utc ?? '' ),
				'ends_at_utc'      => (string) ( $lesson->ends_at_utc ?? '' ),
				'archived_at_present' => null !== $lesson->archived_at ? 1 : 0,
				'updated_at'       => (string) ( $lesson->updated_at ?? '' ),
			);
		}
	}

	$request_ids = array();
	foreach ( $state['requests'] as $request ) {
		if ( (int) $request['id'] > 0 ) {
			$request_ids[] = (int) $request['id'];
		}
	}
	if ( $request_ids ) {
		$in = implode( ',', array_map( 'intval', array_unique( $request_ids ) ) );
		$term_ids_list = $term_ids ? implode( ',', array_map( 'intval', $term_ids ) ) : '';
		$outside = $wpdb->get_results(
			"SELECT l.*, v.starts_at_utc AS starts_at_utc, v.ends_at_utc AS ends_at_utc
			 FROM {$lessons_table} l
			 LEFT JOIN {$versions_table} v ON v.id = l.current_schedule_version_id AND v.superseded_at IS NULL
			 WHERE l.booking_request_id IN ({$in})"
				. ( '' !== $term_ids_list ? " AND (l.term_id IS NULL OR l.term_id NOT IN ({$term_ids_list}))" : ' AND l.term_id IS NULL' )
				. ' ORDER BY l.id ASC'
		);
		foreach ( (array) $outside as $lesson ) {
			$state['outside_lessons'][] = array(
				'id'               => (int) $lesson->id,
				'reference_code'   => (string) ( $lesson->reference_code ?? '' ),
				'status'           => (string) ( $lesson->status ?? '' ),
				'record_model'     => (string) ( $lesson->record_model ?? '' ),
				'lesson_type'      => (string) ( $lesson->lesson_type ?? '' ),
				'booking_request_id' => (int) ( $lesson->booking_request_id ?? 0 ),
				'term_id'          => (int) ( $lesson->term_id ?? 0 ),
				'starts_at_utc'    => (string) ( $lesson->starts_at_utc ?? '' ),
				'ends_at_utc'      => (string) ( $lesson->ends_at_utc ?? '' ),
				'archived_at_present' => null !== $lesson->archived_at ? 1 : 0,
				'reference_count'  => 0,
				'updated_at'       => (string) ( $lesson->updated_at ?? '' ),
			);
		}
		$outside_lesson_ids = array_values( array_unique( array_map( static fn( array $lesson ): int => (int) $lesson['id'], $state['outside_lessons'] ) ) );
		if ( $outside_lesson_ids ) {
			$lesson_referencing = dzn_remove_referencing_tables( 'lesson_id', DZN_REMOVE_LESSON_SELF );
			$intro_referencing = dzn_remove_referencing_tables( 'intro_lesson_id', DZN_REMOVE_LESSON_SELF );
			foreach ( $state['outside_lessons'] as $index => $lesson ) {
				$references = array();
				foreach ( array_unique( array_merge( $lesson_referencing, $intro_referencing ) ) as $ref_short ) {
					$ref_table = dzn_remove_table( $ref_short );
					if ( ! dzn_remove_table_exists( $ref_table ) ) {
						continue;
					}
					$ref_ids = array();
					foreach ( dzn_remove_columns( $ref_table ) as $ref_column => $meta ) {
						if ( ! in_array( $ref_column, array( 'lesson_id', 'intro_lesson_id' ), true ) ) {
							continue;
						}
						$ref_ids = array_merge( $ref_ids, array_map( 'intval', (array) $wpdb->get_col(
							$wpdb->prepare(
								'SELECT id FROM ' . dzn_remove_ident( $ref_table ) . ' WHERE ' . dzn_remove_ident( $ref_column ) . '=%d ORDER BY id ASC LIMIT 200',
								(int) $lesson['id']
							)
						) ) );
					}
					if ( $ref_ids ) {
						$references[ $ref_short ] = array_values( array_unique( $ref_ids ) );
					}
				}
				$state['outside_lessons'][ $index ]['references'] = $references;
				$state['outside_lessons'][ $index ]['reference_count'] = array_sum( array_map( 'count', $references ) );
			}
		}
	}

	// Post-intro preparations bound to the named requests or the enrolment are
	// removed with the graph, but only when they are terminal and nothing
	// else references them; every other preparation row refuses the removal.
	$preparations_table = dzn_remove_table( 'post_intro_preparations' );
	if ( $request_ids && dzn_remove_table_exists( $preparations_table ) ) {
		$in = implode( ',', array_map( 'intval', array_unique( $request_ids ) ) );
		$preparation_rows = $wpdb->get_results(
			"SELECT * FROM {$preparations_table} WHERE booking_request_id IN ({$in}) OR enrolment_id=%d ORDER BY id ASC",
			$enrolment_id
		);
		$preparation_ids = array();
		foreach ( (array) $preparation_rows as $preparation ) {
			$preparation_ids[] = (int) $preparation->id;
		}
		$preparation_referencing = $preparation_ids ? dzn_remove_referencing_tables( 'preparation_id', array() ) : array();
		foreach ( (array) $preparation_rows as $preparation ) {
			$state['preparations'][] = array(
				'id'                 => (int) $preparation->id,
				'uid'                => (string) ( $preparation->uid ?? '' ),
				'booking_request_id' => (int) ( $preparation->booking_request_id ?? 0 ),
				'enrolment_id'       => (int) ( $preparation->enrolment_id ?? 0 ),
				'state'              => (string) ( $preparation->state ?? '' ),
				'exception_code'     => (string) ( $preparation->exception_code ?? '' ),
				'arrangement_id'     => (int) ( $preparation->arrangement_id ?? 0 ),
				'offer_id'           => (int) ( $preparation->offer_id ?? 0 ),
				'outcome_id'         => (int) ( $preparation->outcome_id ?? 0 ),
				'reference_count'    => dzn_remove_reference_count( $preparation_referencing, 'preparation_id', (int) $preparation->id ),
				'updated_at'         => (string) ( $preparation->updated_at ?? '' ),
			);
		}
	}

	// The removal graph: seeds are the enrolment and the named requests only.
	$seeds = array( 'enrolments' => array( $enrolment_id ), 'booking_requests' => $request_ids );
	$sets = dzn_remove_discover( $plan, $seeds );
	foreach ( $sets as $short => $ids ) {
		if ( $ids ) {
			$state['delete_sets'][ $short ] = $ids;
		}
	}

	// Downstream refusal: any excluded table still referencing the graph.
	// post_intro_preparations is skipped here: its rows are handled by the
	// dedicated preparation guards below the decision surface.
	$downstream = array();
	$total = 0;
	foreach ( (array) $plan['purge'] as $short ) {
		$short = (string) $short;
		if ( 'post_intro_preparations' === $short ) {
			continue;
		}
		if ( ! dzn_remove_excluded( $short ) ) {
			continue;
		}
		$physical = dzn_remove_table( $short );
		if ( ! dzn_remove_table_exists( $physical ) ) {
			continue;
		}
		$columns = dzn_remove_columns( $physical );
		$conditions = dzn_remove_conditions_for_table( $short, $columns, $sets );
		if ( ! $conditions ) {
			continue;
		}
		$where = dzn_remove_condition_sql( $conditions );
		$count = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . dzn_remove_ident( $physical ) . ' WHERE ' . $where['sql'],
			...$where['args']
		) );
		if ( $count > 0 ) {
			$entry = array( 'count' => $count, 'row_ids' => array() );
			if ( isset( $columns['id'] ) ) {
				$entry['row_ids'] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
					'SELECT id FROM ' . dzn_remove_ident( $physical ) . ' WHERE ' . $where['sql'] . ' ORDER BY id ASC LIMIT 200',
					...$where['args']
				) ) );
			}
			$downstream[ $short ] = $entry;
			$total += $count;
		}
	}
	$state['downstream_references'] = $downstream;
	$state['downstream_reference_count'] = $total;

	// Archived lessons must not be referenced outside their own aggregate.
	$lesson_ids = array();
	foreach ( $state['lessons'] as $lesson ) {
		$lesson_ids[] = (int) $lesson['id'];
	}
	if ( $lesson_ids ) {
		$referencing = dzn_remove_referencing_tables( 'lesson_id', DZN_REMOVE_LESSON_SELF );
		$lesson_total = 0;
		foreach ( $lesson_ids as $lesson_id ) {
			$lesson_total += dzn_remove_reference_count( $referencing, 'lesson_id', $lesson_id );
		}
		$state['lesson_reference_count'] = $lesson_total;
	}

	// The accepted service arrangement is removed only when no other enrolment
	// shares it and no row outside the deleted graph references it.
	$asa_id = (int) ( $state['enrolment']['accepted_service_arrangement_id'] ?? 0 );
	if ( $asa_id > 0 ) {
		$asa_table = dzn_remove_table( 'accepted_service_arrangements' );
		$asa = $wpdb->get_row( $wpdb->prepare( "SELECT id,reference_code FROM {$asa_table} WHERE id=%d LIMIT 1", $asa_id ) );
		$state['arrangement']['missing'] = null === $asa ? 1 : 0;
		if ( null !== $asa ) {
			$state['arrangement']['id'] = $asa_id;
			$state['arrangement']['reference_code'] = (string) ( $asa->reference_code ?? '' );
			$state['arrangement']['shared_count'] = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$enrolments_table} WHERE accepted_service_arrangement_id=%d AND id<>%d",
				$asa_id,
				$enrolment_id
			) );
			$state['arrangement']['removable'] = 0 === $state['arrangement']['shared_count'];
			$asa_references = array();
			foreach ( array( 'accepted_service_arrangement_id', 'arrangement_id' ) as $asa_column ) {
				foreach ( dzn_remove_referencing_tables( $asa_column, array() ) as $asa_short ) {
					if ( in_array( $asa_short, array( 'enrolments', 'post_intro_preparations' ), true ) ) {
						continue;
					}
					$asa_physical = dzn_remove_table( $asa_short );
					if ( ! dzn_remove_table_exists( $asa_physical ) ) {
						continue;
					}
					if ( dzn_remove_excluded( $asa_short ) ) {
						// Excluded tables are never walked: any reference refuses.
						$count = (int) $wpdb->get_var( $wpdb->prepare(
							'SELECT COUNT(*) FROM ' . dzn_remove_ident( $asa_physical ) . ' WHERE ' . dzn_remove_ident( $asa_column ) . '=%d',
							$asa_id
						) );
						if ( $count > 0 ) {
							$asa_references[ $asa_short ] = $count;
						}
						continue;
					}
					// Walked tables: only rows NOT in the delete graph refuse.
					$columns = dzn_remove_columns( $asa_physical );
					$ids = $sets[ $asa_short ] ?? array();
					$sql = 'SELECT COUNT(*) FROM ' . dzn_remove_ident( $asa_physical ) . ' WHERE ' . dzn_remove_ident( $asa_column ) . '=%d';
					$args = array( $asa_id );
					if ( isset( $columns['id'] ) && $ids ) {
						$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
						$sql .= ' AND id NOT IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
						$args = array_merge( $args, $ids );
					}
					$count = (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$args ) );
					if ( $count > 0 ) {
						$asa_references[ $asa_short ] = $count;
					}
				}
			}
			$state['arrangement']['references'] = $asa_references;
			$state['arrangement']['reference_count'] = array_sum( $asa_references );
		}
	}

	$preserve = array();
	foreach ( (array) $plan['preserve'] as $short ) {
		$physical = dzn_remove_table( (string) $short );
		if ( ! dzn_remove_table_exists( $physical ) ) {
			$preserve[ (string) $short ] = 0;
			continue;
		}
		$preserve[ (string) $short ] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . dzn_remove_ident( $physical ) );
	}
	$state['preserve_counts'] = $preserve;

	if ( $wpdb->last_error !== '' ) {
		throw new RuntimeException( 'prestate_read_failed' );
	}
	return $state;
}

/**
 * Pure pre-flight decision. Returns a list of refusal codes; empty means the
 * enrolment and its named requests are removable. Kept free of database access
 * so a unit harness can exercise every branch.
 *
 * @param array<string,mixed> $state
 * @return array<int,string>
 */
function dzn_remove_decision( array $state ): array {
	$problems = array();
	if ( (int) ( $state['enrolment_reference_count'] ?? 0 ) === 0 ) {
		$problems[] = 'enrolment_not_found';
		return $problems;
	}
	if ( (int) ( $state['enrolment_reference_count'] ?? 0 ) > 1 ) {
		$problems[] = 'enrolment_reference_ambiguous';
		return $problems;
	}
	$enrolment = (array) ( $state['enrolment'] ?? array() );
	if ( (int) ( $enrolment['archived_at_present'] ?? 0 ) === 1 ) {
		$problems[] = 'enrolment_already_archived';
	}
	if ( (int) ( $state['student']['available'] ?? 0 ) !== 1 ) {
		$problems[] = 'student_unavailable';
	}
	$request_ids = array();
	foreach ( (array) ( $state['requests'] ?? array() ) as $request ) {
		if ( (int) ( $request['reference_count'] ?? 0 ) === 0 ) {
			$problems[] = 'request_not_found';
			continue;
		}
		if ( (int) ( $request['reference_count'] ?? 0 ) > 1 ) {
			$problems[] = 'request_reference_ambiguous';
			continue;
		}
		if ( (int) ( $request['privacy_erased_at_present'] ?? 0 ) === 1 ) {
			$problems[] = 'request_already_erased';
		}
		if ( 'closed' !== (string) ( $request['lifecycle_status'] ?? '' ) ) {
			$problems[] = 'request_not_closed';
		}
		if ( (int) ( $request['student_id'] ?? 0 ) !== (int) ( $enrolment['student_id'] ?? 0 ) ) {
			$problems[] = 'request_student_mismatch';
		}
		$request_ids[] = (int) $request['id'];
	}
	$request_ids = array_values( array_unique( array_map( 'intval', $request_ids ) ) );
	foreach ( (array) ( $state['terms'] ?? array() ) as $term ) {
		if ( ! in_array( (string) ( $term['payment_state'] ?? '' ), array( 'unknown', 'not_required', 'pending', 'not_applicable' ), true ) ) {
			$problems[] = 'term_payment_recorded';
			break;
		}
	}
	foreach ( (array) ( $state['lessons'] ?? array() ) as $lesson ) {
		$starts = (string) ( $lesson['starts_at_utc'] ?? '' );
		if ( '' === $starts || strtotime( $starts ) <= strtotime( (string) ( $state['now'] ?? '' ) ) ) {
			$problems[] = 'lesson_already_started';
		}
		$linked = (int) ( $lesson['booking_request_id'] ?? 0 );
		if ( $linked > 0 && ! in_array( $linked, $request_ids, true ) ) {
			$problems[] = 'lesson_linked_to_external_request';
		}
	}
	foreach ( (array) ( $state['outside_lessons'] ?? array() ) as $outside ) {
		if ( 0 === (int) ( $outside['archived_at_present'] ?? 0 ) ) {
			$starts = (string) ( $outside['starts_at_utc'] ?? '' );
			$status = (string) ( $outside['status'] ?? '' );
			if ( strtotime( $starts ) !== false && strtotime( $starts ) <= strtotime( (string) ( $state['now'] ?? '' ) ) ) {
				$problems[] = 'lesson_already_started';
			} elseif ( '' === $starts && 'draft' !== $status ) {
				$problems[] = 'lesson_already_started';
			}
		}
		if ( (int) ( $outside['reference_count'] ?? 0 ) > 0 ) {
			$problems[] = 'lesson_reference_exists';
		}
	}
	foreach ( (array) ( $state['preparations'] ?? array() ) as $preparation ) {
		if ( ! in_array( (int) ( $preparation['booking_request_id'] ?? 0 ), $request_ids, true ) ) {
			$problems[] = 'preparation_request_outside_scope';
		}
		if ( ! in_array( (string) ( $preparation['state'] ?? '' ), array( 'expired', 'exception' ), true ) ) {
			$problems[] = 'preparation_not_terminal';
		}
		if ( (int) ( $preparation['reference_count'] ?? 0 ) > 0 ) {
			$problems[] = 'preparation_referenced';
		}
	}
	if ( (int) ( $state['lesson_reference_count'] ?? 0 ) > 0 ) {
		$problems[] = 'lesson_reference_exists';
	}
	if ( (int) ( $state['downstream_reference_count'] ?? 0 ) > 0 ) {
		$problems[] = 'downstream_reference_exists';
	}
	if ( (int) ( $enrolment['accepted_service_arrangement_id'] ?? 0 ) > 0 ) {
		if ( (int) ( $state['arrangement']['missing'] ?? 0 ) === 1 ) {
			$problems[] = 'arrangement_not_found';
		} elseif ( (int) ( $state['arrangement']['shared_count'] ?? 0 ) > 0 ) {
			$problems[] = 'arrangement_shared';
		} elseif ( (int) ( $state['arrangement']['reference_count'] ?? 0 ) > 0 ) {
			$problems[] = 'arrangement_referenced';
		}
	}
	return array_values( array_unique( $problems ) );
}

/** Stable across report and execute; never includes the clock. */
function dzn_remove_fingerprint( array $state ): string {
	$canonical = array(
		'version'    => DZN_REMOVE_VERSION,
		'enrolment'  => array(
			'id'               => (int) ( $state['enrolment']['id'] ?? 0 ),
			'uid'              => (string) ( $state['enrolment']['uid'] ?? '' ),
			'reference'        => (string) ( $state['enrolment']['reference_code'] ?? '' ),
			'record_model'     => (string) ( $state['enrolment']['record_model'] ?? '' ),
			'status'           => (string) ( $state['enrolment']['status'] ?? '' ),
			'lifecycle_state'  => (string) ( $state['enrolment']['lifecycle_state'] ?? '' ),
			'updated_at'       => (string) ( $state['enrolment']['updated_at'] ?? '' ),
			'student_id'       => (int) ( $state['enrolment']['student_id'] ?? 0 ),
			'teacher_id'       => (int) ( $state['enrolment']['teacher_id'] ?? 0 ),
			'course_id'        => (int) ( $state['enrolment']['course_id'] ?? 0 ),
			'accepted_service_arrangement_id' => (int) ( $state['enrolment']['accepted_service_arrangement_id'] ?? 0 ),
			'archived'         => (int) ( $state['enrolment']['archived_at_present'] ?? 0 ),
		),
		'requests'   => array_map( static fn( array $request ): array => array(
			'id'             => (int) $request['id'],
			'uid'            => (string) ( $request['uid'] ?? '' ),
			'reference'      => (string) ( $request['reference_code'] ?? '' ),
			'lifecycle_status' => (string) ( $request['lifecycle_status'] ?? '' ),
			'resolution_state' => (string) ( $request['resolution_state'] ?? '' ),
			'erased'         => (int) ( $request['privacy_erased_at_present'] ?? 0 ),
			'updated_at'     => (string) ( $request['updated_at'] ?? '' ),
			'student_id'     => (int) ( $request['student_id'] ?? 0 ),
		), (array) ( $state['requests'] ?? array() ) ),
		'terms'      => array_map( static fn( array $term ): array => array(
			'id'            => (int) $term['id'],
			'reference'     => (string) ( $term['reference_code'] ?? '' ),
			'status'        => (string) ( $term['status'] ?? '' ),
			'payment_state' => (string) ( $term['payment_state'] ?? '' ),
			'updated_at'    => (string) ( $term['updated_at'] ?? '' ),
		), (array) ( $state['terms'] ?? array() ) ),
		'lessons'    => array_map( static fn( array $lesson ): array => array(
			'id'               => (int) $lesson['id'],
			'reference'        => (string) ( $lesson['reference_code'] ?? '' ),
			'status'           => (string) ( $lesson['status'] ?? '' ),
			'booking_request_id' => (int) ( $lesson['booking_request_id'] ?? 0 ),
			'starts_at_utc'    => (string) ( $lesson['starts_at_utc'] ?? '' ),
			'ends_at_utc'      => (string) ( $lesson['ends_at_utc'] ?? '' ),
		), (array) ( $state['lessons'] ?? array() ) ),
		'outside_lessons' => array_map( static fn( array $lesson ): array => array(
			'id'               => (int) $lesson['id'],
			'reference'        => (string) ( $lesson['reference_code'] ?? '' ),
			'status'           => (string) ( $lesson['status'] ?? '' ),
			'booking_request_id' => (int) ( $lesson['booking_request_id'] ?? 0 ),
			'starts_at_utc'    => (string) ( $lesson['starts_at_utc'] ?? '' ),
			'ends_at_utc'      => (string) ( $lesson['ends_at_utc'] ?? '' ),
			'archived'         => (int) ( $lesson['archived_at_present'] ?? 0 ),
			'references'       => (array) ( $lesson['references'] ?? array() ),
		), (array) ( $state['outside_lessons'] ?? array() ) ),
		'preparations'  => array_map( static fn( array $preparation ): array => array(
			'id'               => (int) $preparation['id'],
			'uid'              => (string) ( $preparation['uid'] ?? '' ),
			'booking_request_id' => (int) ( $preparation['booking_request_id'] ?? 0 ),
			'enrolment_id'     => (int) ( $preparation['enrolment_id'] ?? 0 ),
			'state'            => (string) ( $preparation['state'] ?? '' ),
			'updated_at'       => (string) ( $preparation['updated_at'] ?? '' ),
		), (array) ( $state['preparations'] ?? array() ) ),
		'arrangement' => array(
			'id'           => (int) ( $state['arrangement']['id'] ?? 0 ),
			'shared_count' => (int) ( $state['arrangement']['shared_count'] ?? 0 ),
		),
		'delete_sets' => dzn_remove_sorted_sets( (array) ( $state['delete_sets'] ?? array() ) ),
		'preserve_counts' => dzn_remove_sorted_map( (array) ( $state['preserve_counts'] ?? array() ) ),
	);
	$expected = (string) ( $state['expected_enrolment_reference'] ?? '' )
		. '|' . implode( ',', array_values( (array) ( $state['expected_request_references'] ?? array() ) ) );
	return hash( 'sha256', wp_json_encode( $canonical ) . '|' . $expected );
}

/** @param array<string,list<int>> $sets */
function dzn_remove_sorted_sets( array $sets ): array {
	$ordered = array();
	foreach ( $sets as $short => $ids ) {
		$ordered[ (string) $short ] = array_values( array_map( 'intval', (array) $ids ) );
	}
	ksort( $ordered );
	return $ordered;
}

/** @param array<string,int> $map */
function dzn_remove_sorted_map( array $map ): array {
	$ordered = array();
	foreach ( $map as $key => $value ) {
		$ordered[ (string) $key ] = (int) $value;
	}
	ksort( $ordered );
	return $ordered;
}

/** @return array<string,mixed> */
function dzn_remove_public_state( array $state, array $problems, string $fingerprint ): array {
	$delete_total = 0;
	$delete_counts = array();
	foreach ( (array) ( $state['delete_sets'] ?? array() ) as $short => $ids ) {
		$delete_counts[ (string) $short ] = count( (array) $ids );
		$delete_total += count( (array) $ids );
	}
	return array(
		'enrolment_reference_count'  => (int) $state['enrolment_reference_count'],
		'enrolment'                  => $state['enrolment'],
		'student'                    => $state['student'],
		'requests'                   => array_map( static fn( array $request ): array => array(
			'expected_reference' => (string) $request['expected_reference'],
			'reference_count'    => (int) $request['reference_count'],
			'id'                 => (int) $request['id'],
			'reference_code'     => (string) $request['reference_code'],
			'student_id'         => (int) $request['student_id'],
			'lifecycle_status'   => (string) $request['lifecycle_status'],
			'resolution_state'   => (string) $request['resolution_state'],
			'erased'             => (int) $request['privacy_erased_at_present'],
		), (array) ( $state['requests'] ?? array() ) ),
		'terms'                      => array_map( static fn( array $term ): array => array(
			'id'            => (int) $term['id'],
			'reference_code' => (string) ( $term['reference_code'] ?? '' ),
			'status'        => (string) ( $term['status'] ?? '' ),
			'payment_state' => (string) ( $term['payment_state'] ?? '' ),
		), (array) ( $state['terms'] ?? array() ) ),
		'lessons'                    => array_map( static fn( array $lesson ): array => array(
			'id'               => (int) $lesson['id'],
			'reference_code'   => (string) ( $lesson['reference_code'] ?? '' ),
			'status'           => (string) ( $lesson['status'] ?? '' ),
			'booking_request_id' => (int) ( $lesson['booking_request_id'] ?? 0 ),
			'starts_at_utc'    => (string) ( $lesson['starts_at_utc'] ?? '' ),
		), (array) ( $state['lessons'] ?? array() ) ),
		'outside_lessons'            => array_map( static fn( array $lesson ): array => array(
			'id'               => (int) $lesson['id'],
			'reference_code'   => (string) ( $lesson['reference_code'] ?? '' ),
			'status'           => (string) ( $lesson['status'] ?? '' ),
			'booking_request_id' => (int) ( $lesson['booking_request_id'] ?? 0 ),
			'starts_at_utc'    => (string) ( $lesson['starts_at_utc'] ?? '' ),
			'archived'         => (int) ( $lesson['archived_at_present'] ?? 0 ),
			'reference_count'  => (int) ( $lesson['reference_count'] ?? 0 ),
			'references'       => (array) ( $lesson['references'] ?? array() ),
		), (array) ( $state['outside_lessons'] ?? array() ) ),
		'preparations'               => array_map( static fn( array $preparation ): array => array(
			'id'               => (int) $preparation['id'],
			'uid'              => (string) ( $preparation['uid'] ?? '' ),
			'booking_request_id' => (int) ( $preparation['booking_request_id'] ?? 0 ),
			'enrolment_id'     => (int) ( $preparation['enrolment_id'] ?? 0 ),
			'state'            => (string) ( $preparation['state'] ?? '' ),
			'exception_code'   => (string) ( $preparation['exception_code'] ?? '' ),
			'reference_count'  => (int) ( $preparation['reference_count'] ?? 0 ),
		), (array) ( $state['preparations'] ?? array() ) ),
		'arrangement'                => $state['arrangement'],
		'downstream_reference_count' => (int) $state['downstream_reference_count'],
		'downstream_references'      => $state['downstream_references'],
		'lesson_reference_count'     => (int) $state['lesson_reference_count'],
		'delete_sets'                => $state['delete_sets'],
		'delete_counts'              => $delete_counts,
		'delete_total_rows'          => $delete_total,
		'refusal_codes'              => $problems,
		'fingerprint'                => $fingerprint,
	);
}

/** @return list<int> */
function dzn_remove_admin(): ?WP_User {
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
	foreach ( (array) $admins as $admin ) {
		if ( $admin instanceof WP_User && user_can( $admin, 'manage_options' ) ) {
			return $admin;
		}
	}
	return null;
}

/**
 * Archive the terms and lessons in order, delete the discovered graph and the
 * unshared arrangement, and record the audit events, in one transaction.
 * Re-verifies the pre-state under lock.
 *
 * @param list<string> $request_refs
 * @return array<string,mixed>
 */
function dzn_remove_execute( string $enrolment_ref, array $request_refs, string $note, string $fingerprint, array $plan ): array {
	global $wpdb;
	$state = dzn_remove_state( $enrolment_ref, $request_refs, $plan );
	$locked = dzn_remove_decision( $state );
	if ( $locked !== array() ) {
		throw new RuntimeException( 'preflight_refused:' . implode( ',', $locked ) );
	}
	if ( dzn_remove_fingerprint( $state ) !== $fingerprint ) {
		throw new RuntimeException( 'prestate_changed' );
	}

	$enrolment = (array) $state['enrolment'];
	$enrolment_id = (int) $enrolment['id'];
	$stored_ref = (string) $enrolment['reference_code'];
	$student_id = (int) $enrolment['student_id'];
	$request_rows = (array) $state['requests'];
	$request_ids = array();
	foreach ( $request_rows as $request ) {
		$request_ids[] = (int) $request['id'];
	}
	$request_ids = array_values( array_unique( array_map( 'intval', $request_ids ) ) );
	$term_ids = array();
	foreach ( (array) $state['terms'] as $term ) {
		$term_ids[] = (int) $term['id'];
	}
	$lesson_ids = array();
	$target_linked_lesson_ids = array();
	foreach ( (array) $state['lessons'] as $lesson ) {
		$lesson_ids[] = (int) $lesson['id'];
		if ( in_array( (int) $lesson['booking_request_id'], $request_ids, true ) ) {
			$target_linked_lesson_ids[] = (int) $lesson['id'];
		}
	}
	$asa_id = (int) $enrolment['accepted_service_arrangement_id'];
	$asa_removable = 0 === (int) ( $state['arrangement']['shared_count'] ?? 1 );

	$seeds = array( 'enrolments' => array( $enrolment_id ), 'booking_requests' => $request_ids );
	$sets = dzn_remove_discover( $plan, $seeds );
	$preserve = $state['preserve_counts'];

	$enrolments_table = dzn_remove_table( 'enrolments' );
	$requests_table = dzn_remove_table( 'booking_requests' );
	$terms_table = dzn_remove_table( 'terms' );
	$lessons_table = dzn_remove_table( 'lessons' );
	$asa_table = dzn_remove_table( 'accepted_service_arrangements' );
	$preparations_table = dzn_remove_table( 'post_intro_preparations' );
	$audit = dzn_remove_table( 'platform_audit_events' );
	$now = gmdate( 'Y-m-d H:i:s' );

	if ( false === $wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' ) ) {
		throw new RuntimeException( 'foreign_key_disable_failed' );
	}
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
		throw new RuntimeException( 'transaction_start_failed' );
	}
	try {
		// Re-check every row the fingerprint covers, under lock.
		$live_enrolment = $wpdb->get_row( $wpdb->prepare( "SELECT id,reference_code,archived_at FROM {$enrolments_table} WHERE id=%d FOR UPDATE", $enrolment_id ) );
		if ( ! $live_enrolment || (string) $live_enrolment->reference_code !== $stored_ref || null !== $live_enrolment->archived_at ) {
			throw new RuntimeException( 'prestate_changed' );
		}
		foreach ( $request_rows as $request ) {
			$request_id = (int) $request['id'];
			$live = $wpdb->get_row( $wpdb->prepare( "SELECT id,reference_code,lifecycle_status,privacy_erased_at FROM {$requests_table} WHERE id=%d FOR UPDATE", $request_id ) );
			if ( ! $live
				|| (string) $live->reference_code !== (string) $request['reference_code']
				|| 'closed' !== (string) $live->lifecycle_status
				|| null !== $live->privacy_erased_at ) {
				throw new RuntimeException( 'prestate_changed' );
			}
		}
		foreach ( (array) $state['terms'] as $term ) {
			$term_id = (int) $term['id'];
			$live = $wpdb->get_row( $wpdb->prepare( "SELECT id,archived_at,payment_state FROM {$terms_table} WHERE id=%d FOR UPDATE", $term_id ) );
			if ( ! $live || null !== $live->archived_at
				|| ! in_array( (string) $live->payment_state, array( 'unknown', 'not_required', 'pending', 'not_applicable' ), true ) ) {
				throw new RuntimeException( 'prestate_changed' );
			}
		}
		foreach ( (array) $state['lessons'] as $lesson ) {
			$lesson_id = (int) $lesson['id'];
			$live = $wpdb->get_row( $wpdb->prepare( "SELECT id,archived_at FROM {$lessons_table} WHERE id=%d FOR UPDATE", $lesson_id ) );
			if ( ! $live || null !== $live->archived_at ) {
				throw new RuntimeException( 'prestate_changed' );
			}
		}
		foreach ( (array) $state['outside_lessons'] as $outside ) {
			$outside_id = (int) $outside['id'];
			$live = $wpdb->get_row( $wpdb->prepare( "SELECT id,archived_at,booking_request_id FROM {$lessons_table} WHERE id=%d FOR UPDATE", $outside_id ) );
			if ( ! $live
				|| ( 0 === (int) $outside['archived_at_present'] && null !== $live->archived_at )
				|| ( 1 === (int) $outside['archived_at_present'] && null === $live->archived_at )
				|| (int) $live->booking_request_id !== (int) ( $outside['booking_request_id'] ?? 0 ) ) {
				throw new RuntimeException( 'prestate_changed' );
			}
		}
		foreach ( (array) $state['preparations'] as $preparation ) {
			$preparation_id = (int) $preparation['id'];
			$live = $wpdb->get_row( $wpdb->prepare( "SELECT id,state FROM {$preparations_table} WHERE id=%d FOR UPDATE", $preparation_id ) );
			if ( ! $live || ! in_array( (string) $live->state, array( 'expired', 'exception' ), true ) ) {
				throw new RuntimeException( 'prestate_changed' );
			}
		}

		// Archive lessons first: a lesson linked to a target request loses the
		// link so the removed request graph leaves no dangling reference.
		foreach ( (array) $state['lessons'] as $lesson ) {
			$lesson_id = (int) $lesson['id'];
			$clear_link = in_array( $lesson_id, $target_linked_lesson_ids, true );
			$sql = 'UPDATE ' . dzn_remove_ident( $lessons_table ) . ' SET status=%s, archived_at=%s, updated_at=%s';
			if ( $clear_link ) {
				$sql .= ', booking_request_id=NULL';
			}
			$sql .= ' WHERE id=%d AND archived_at IS NULL';
			$updated = $wpdb->query( $wpdb->prepare( $sql, 'archived', $now, $now, $lesson_id ) );
			if ( 1 !== $updated ) {
				throw new RuntimeException( 'lesson_archive_failed:' . $lesson_id );
			}
		}
		// Outside lessons linked to a named request: archive when still live,
		// otherwise only clear the link.
		$outside_lesson_ids = array();
		foreach ( (array) $state['outside_lessons'] as $outside ) {
			$outside_id = (int) $outside['id'];
			$outside_lesson_ids[] = $outside_id;
			if ( 0 === (int) ( $outside['archived_at_present'] ?? 0 ) ) {
				$updated = $wpdb->query( $wpdb->prepare(
					'UPDATE ' . dzn_remove_ident( $lessons_table ) . ' SET status=%s, archived_at=%s, updated_at=%s, booking_request_id=NULL WHERE id=%d AND archived_at IS NULL',
					'archived',
					$now,
					$now,
					$outside_id
				) );
				if ( 1 !== $updated ) {
					throw new RuntimeException( 'outside_lesson_archive_failed:' . $outside_id );
				}
			} else {
				$updated = $wpdb->query( $wpdb->prepare(
					'UPDATE ' . dzn_remove_ident( $lessons_table ) . ' SET booking_request_id=NULL, updated_at=%s WHERE id=%d AND booking_request_id IS NOT NULL',
					$now,
					$outside_id
				) );
				if ( 1 !== $updated ) {
					throw new RuntimeException( 'outside_lesson_link_clear_failed:' . $outside_id );
				}
			}
		}
		foreach ( (array) $state['terms'] as $term ) {
			$term_id = (int) $term['id'];
			$updated = $wpdb->query( $wpdb->prepare(
				"UPDATE {$terms_table} SET status=%s, archived_at=%s, updated_at=%s WHERE id=%d AND archived_at IS NULL",
				'archived',
				$now,
				$now,
				$term_id
			) );
			if ( 1 !== $updated ) {
				throw new RuntimeException( 'term_archive_failed:' . $term_id );
			}
		}

		// Delete the discovered graph, re-deriving live ids inside the
		// transaction so rows created after the report are still removed.
		$deleted = 0;
		$deleted_by_table = array();
		foreach ( dzn_remove_scope( $plan ) as $short ) {
			$short = (string) $short;
			$physical = dzn_remove_table( $short );
			if ( ! dzn_remove_table_exists( $physical ) ) {
				continue;
			}
			$columns = dzn_remove_columns( $physical );
			$conditions = dzn_remove_conditions_for_table( $short, $columns, $sets );
			if ( isset( $columns['id'] ) ) {
				$ids = array_values( array_unique( array_merge(
					(array) ( $sets[ $short ] ?? array() ),
					dzn_remove_ids_for_conditions( $physical, $conditions )
				) ) );
				if ( $ids ) {
					$deleted_by_table[ $short ] = dzn_remove_rows_by_id( $physical, $ids, $deleted );
				}
			} elseif ( $conditions ) {
				$deleted_by_table[ $short ] = dzn_remove_rows_by_conditions( $physical, $conditions, $deleted );
			}
		}

		// Remove the terminal post-intro preparations bound to the named
		// requests or this enrolment.
		$preparation_ids = array();
		foreach ( (array) $state['preparations'] as $preparation ) {
			$preparation_id = (int) $preparation['id'];
			$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$preparations_table} WHERE id=%d", $preparation_id ) );
			if ( 1 !== $removed ) {
				throw new RuntimeException( 'preparation_delete_failed:' . $preparation_id );
			}
			$preparation_ids[] = $preparation_id;
		}

		// Remove the accepted service arrangement only while no other
		// enrolment shares it.
		$asa_removed = false;
		if ( $asa_id > 0 && $asa_removable ) {
			$removed = $wpdb->query( $wpdb->prepare(
				"DELETE FROM {$asa_table} WHERE id=%d AND NOT EXISTS ( SELECT 1 FROM {$enrolments_table} e2 WHERE e2.accepted_service_arrangement_id=%d AND e2.id<>%d )",
				$asa_id,
				$asa_id,
				$enrolment_id
			) );
			if ( false === $removed ) {
				throw new RuntimeException( 'arrangement_delete_failed' );
			}
			$asa_removed = 1 === $removed;
			if ( ! $asa_removed ) {
				throw new RuntimeException( 'prestate_changed' );
			}
		}

		// Audit events are written after the graph deletes so they survive.
		$safe_detail = wp_json_encode( array(
			'enrolment_reference'  => $stored_ref,
			'request_references'   => array_values( array_map( static fn( array $request ): string => (string) $request['reference_code'], $request_rows ) ),
			'student_id'           => $student_id,
			'note'                 => $note,
			'fingerprint'          => $fingerprint,
			'archived_term_ids'    => array_values( array_map( 'intval', $term_ids ) ),
			'archived_lesson_ids'  => array_values( array_map( 'intval', $lesson_ids ) ),
			'outside_lesson_ids'   => array_values( array_map( 'intval', $outside_lesson_ids ) ),
			'preparation_ids'      => array_values( array_map( 'intval', $preparation_ids ) ),
			'deleted_rows'         => $deleted,
			'deleted_by_table'     => $deleted_by_table,
			'asa_removed'          => $asa_removed,
		) );
		$audit_digests = array();
		$enrolment_digest = hash_hmac( 'sha256', 'remove-introductory-enrolment:' . $stored_ref . ':' . $fingerprint . ':enrolment', wp_salt( 'dzn_platform_audit' ) );
		$audited = $wpdb->insert( $audit, array(
			'aggregate_type'  => 'enrolment',
			'aggregate_id'    => $enrolment_id,
			'event_type'      => 'enrolment.introductory_removal',
			'actor_type'      => 'system',
			'actor_id'        => null,
			'reason_code'     => 'remove_introductory_enrolment',
			'safe_detail'     => $safe_detail,
			'idempotency_key' => $enrolment_digest,
			'occurred_at'     => $now,
		) );
		if ( false === $audited ) {
			throw new RuntimeException( 'audit_write_failed' );
		}
		$audit_digests[] = $enrolment_digest;
		foreach ( $request_rows as $request ) {
			$request_digest = hash_hmac( 'sha256', 'remove-introductory-enrolment:' . (string) $request['reference_code'] . ':' . $fingerprint . ':request', wp_salt( 'dzn_platform_audit' ) );
			$audited = $wpdb->insert( $audit, array(
				'aggregate_type'  => 'booking_request',
				'aggregate_id'    => (int) $request['id'],
				'event_type'      => 'booking_request.introductory_removal',
				'actor_type'      => 'system',
				'actor_id'        => null,
				'reason_code'     => 'remove_introductory_enrolment',
				'safe_detail'     => wp_json_encode( array(
					'request_reference'  => (string) $request['reference_code'],
					'enrolment_reference' => $stored_ref,
					'student_id'         => $student_id,
					'note'               => $note,
					'fingerprint'        => $fingerprint,
				) ),
				'idempotency_key' => $request_digest,
				'occurred_at'     => $now,
			) );
			if ( false === $audited ) {
				throw new RuntimeException( 'audit_write_failed' );
			}
			$audit_digests[] = $request_digest;
		}

		if ( false === $wpdb->query( 'COMMIT' ) ) {
			throw new RuntimeException( 'commit_failed' );
		}
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
	} catch ( Throwable $error ) {
		$wpdb->query( 'ROLLBACK' );
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
		throw $error;
	}

	return array(
		'enrolment_id'            => $enrolment_id,
		'student_id'              => $student_id,
		'request_ids'             => $request_ids,
		'term_ids'                => $term_ids,
		'lesson_ids'              => $lesson_ids,
		'target_linked_lesson_ids' => $target_linked_lesson_ids,
		'outside_lesson_ids'      => $outside_lesson_ids,
		'preparation_ids'         => $preparation_ids,
		'sets'                    => $sets,
		'preserve_counts'         => $preserve,
		'audit_digests'           => $audit_digests,
		'asa_removed'             => $asa_removed,
		'deleted_by_table'        => $deleted_by_table,
	);
}

/** Rows still present for the exact collected ids or direct graph conditions. */
function dzn_remove_residual_count( array $plan, array $sets, array $exclude_audit_keys = array() ): int {
	global $wpdb;
	$exclude_audit_keys = array_values( array_unique( array_filter(
		array_map( 'strval', $exclude_audit_keys ),
		static fn( string $key ): bool => '' !== $key
	) ) );
	$total = 0;
	foreach ( dzn_remove_scope( $plan ) as $short ) {
		$short = (string) $short;
		$physical = dzn_remove_table( $short );
		if ( ! dzn_remove_table_exists( $physical ) ) {
			continue;
		}
		$columns = dzn_remove_columns( $physical );
		$conditions = dzn_remove_conditions_for_table( $short, $columns, $sets );
		$parts = array();
		$args = array();
		if ( isset( $columns['id'] ) && ! empty( $sets[ $short ] ) ) {
			$ids = array_values( array_unique( array_map( 'intval', $sets[ $short ] ) ) );
			$parts[] = 'id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$args = array_merge( $args, $ids );
		}
		$condition = dzn_remove_condition_sql( $conditions );
		if ( '' !== $condition['sql'] ) {
			$parts[] = $condition['sql'];
			$args = array_merge( $args, $condition['args'] );
		}
		if ( ! $parts ) {
			continue;
		}
		$exclude = '';
		if ( 'platform_audit_events' === $short && $exclude_audit_keys && isset( $columns['idempotency_key'] ) ) {
			// The command's own audit events are written inside the same
			// transaction and match the aggregate conditions; they are the
			// proof of removal, never residual target rows.
			$exclude = ' AND idempotency_key NOT IN (' . implode( ',', array_fill( 0, count( $exclude_audit_keys ), '%s' ) ) . ')';
			$args = array_merge( $args, $exclude_audit_keys );
		}
		$sql = 'SELECT COUNT(*) FROM ' . dzn_remove_ident( $physical ) . ' WHERE (' . implode( ' OR ', $parts ) . ')' . $exclude;
		$total += (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$args ) );
	}
	return $total;
}

/**
 * Post-verification must prove the exact graph rows are gone, the class
 * material is archived, and the Student, catalogue and administrator were not
 * changed.
 *
 * @param array<string,mixed> $result
 * @return array<string,mixed>
 */
function dzn_remove_verify( array $plan, array $result ): array {
	global $wpdb;
	$enrolments_table = dzn_remove_table( 'enrolments' );
	$requests_table = dzn_remove_table( 'booking_requests' );
	$terms_table = dzn_remove_table( 'terms' );
	$lessons_table = dzn_remove_table( 'lessons' );
	$students_table = dzn_remove_table( 'students' );
	$preparations_table = dzn_remove_table( 'post_intro_preparations' );
	$audit = dzn_remove_table( 'platform_audit_events' );

	$enrolment_removed = 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$enrolments_table} WHERE id=%d", (int) $result['enrolment_id'] ) );

	$requests_removed = true;
	$requests_remaining = array();
	foreach ( (array) $result['request_ids'] as $request_id ) {
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$requests_table} WHERE id=%d", (int) $request_id ) );
		if ( $count > 0 ) {
			$requests_removed = false;
			$requests_remaining[] = (int) $request_id;
		}
	}

	$residual_rows = dzn_remove_residual_count( $plan, (array) $result['sets'], (array) ( $result['audit_digests'] ?? array() ) );

	$terms_archived = true;
	foreach ( (array) $result['term_ids'] as $term_id ) {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$terms_table} WHERE id=%d AND archived_at IS NOT NULL", (int) $term_id ) );
		if ( ! $row ) {
			$terms_archived = false;
			break;
		}
	}

	$lessons_archived = true;
	foreach ( (array) $result['lesson_ids'] as $lesson_id ) {
		$lesson_id = (int) $lesson_id;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id,booking_request_id FROM {$lessons_table} WHERE id=%d AND archived_at IS NOT NULL", $lesson_id ) );
		if ( ! $row ) {
			$lessons_archived = false;
			break;
		}
		if ( in_array( $lesson_id, array_map( 'intval', (array) $result['target_linked_lesson_ids'] ), true ) && null !== $row->booking_request_id ) {
			$lessons_archived = false;
			break;
		}
	}

	$outside_lessons_archived = true;
	foreach ( (array) $result['outside_lesson_ids'] as $outside_id ) {
		$outside_id = (int) $outside_id;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id,booking_request_id FROM {$lessons_table} WHERE id=%d AND archived_at IS NOT NULL", $outside_id ) );
		if ( ! $row || null !== $row->booking_request_id ) {
			$outside_lessons_archived = false;
			break;
		}
	}

	$preparations_removed = true;
	$preparations_remaining = array();
	foreach ( (array) $result['preparation_ids'] as $preparation_id ) {
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$preparations_table} WHERE id=%d", (int) $preparation_id ) );
		if ( $count > 0 ) {
			$preparations_removed = false;
			$preparations_remaining[] = (int) $preparation_id;
		}
	}

	$student_intact = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM {$students_table} WHERE id=%d AND archived_at IS NULL",
		(int) $result['student_id']
	) ) === 1;

	$catalogue_unchanged = true;
	foreach ( (array) $result['preserve_counts'] as $short => $count ) {
		$physical = dzn_remove_table( (string) $short );
		if ( ! dzn_remove_table_exists( $physical ) ) {
			continue;
		}
		if ( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . dzn_remove_ident( $physical ) ) !== (int) $count ) {
			$catalogue_unchanged = false;
			break;
		}
	}

	$admin = dzn_remove_admin();
	$admin_intact = null !== $admin;

	$digests = array_values( array_map( static fn( string $digest ): string => (string) $digest, (array) $result['audit_digests'] ) );
	$audit_recorded = false;
	if ( $digests ) {
		$in = implode( ',', array_fill( 0, count( $digests ), '%s' ) );
		$audit_recorded = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$audit} WHERE idempotency_key IN ({$in})", ...$digests ) ) === count( $digests );
	}

	return array(
		'enrolment_removed' => $enrolment_removed,
		'requests_removed'  => $requests_removed,
		'requests_remaining' => $requests_remaining,
		'residual_rows'     => $residual_rows,
		'terms_archived'    => $terms_archived,
		'lessons_archived'  => $lessons_archived,
		'outside_lessons_archived' => $outside_lessons_archived,
		'preparations_removed' => $preparations_removed,
		'preparations_remaining' => $preparations_remaining,
		'student_intact'    => $student_intact,
		'catalogue_unchanged' => $catalogue_unchanged,
		'admin_intact'      => $admin_intact,
		'audit_recorded'    => $audit_recorded,
	);
}

// ---------------------------------------------------------------------------
// Entry point
// ---------------------------------------------------------------------------

if ( defined( 'DZN_REMOVE_PAYLOAD_LIBRARY' ) ) {
	return;
}

$dzn_remove_args = isset( $args ) && is_array( $args ) ? array_values( $args ) : array();
$dzn_remove_arg  = static function ( int $index ) use ( $dzn_remove_args ): string {
	$value = (string) ( $dzn_remove_args[ $index ] ?? '' );
	return 'none' === $value ? '' : $value;
};

$dzn_remove_mode        = strtolower( '' !== $dzn_remove_arg( 0 ) ? $dzn_remove_arg( 0 ) : 'report' );
$dzn_remove_enrolment   = strtoupper( trim( $dzn_remove_arg( 1 ) ) );
$dzn_remove_requests    = strtoupper( trim( $dzn_remove_arg( 2 ) ) );
$dzn_remove_confirm     = $dzn_remove_arg( 3 );
$dzn_remove_expected    = strtolower( trim( $dzn_remove_arg( 4 ) ) );
$dzn_remove_backup      = $dzn_remove_arg( 5 );
$dzn_remove_backup_sha  = strtolower( trim( $dzn_remove_arg( 6 ) ) );
$dzn_remove_attest      = $dzn_remove_arg( 7 );
$dzn_remove_plan_file   = '' !== $dzn_remove_arg( 8 ) ? $dzn_remove_arg( 8 ) : __DIR__ . '/purge-test-data-tables.php';
$dzn_remove_note        = $dzn_remove_arg( 9 );

if ( ! in_array( $dzn_remove_mode, array( 'report', 'execute' ), true ) ) {
	dzn_remove_fail( 'mode_invalid', 'args' );
}
if ( ! preg_match( '/\AENR-?[A-Z0-9]{1,32}\z/', $dzn_remove_enrolment ) ) {
	dzn_remove_fail( 'enrolment_reference_invalid', 'args' );
}
$dzn_remove_request_refs = array();
foreach ( explode( ',', $dzn_remove_requests ) as $dzn_remove_request ) {
	$dzn_remove_request = trim( $dzn_remove_request );
	if ( '' === $dzn_remove_request ) {
		continue;
	}
	if ( ! preg_match( '/\AREQ-[0-9A-Z]{26}\z/', $dzn_remove_request ) ) {
		dzn_remove_fail( 'request_reference_invalid', 'args', array( 'request_reference' => $dzn_remove_request ) );
	}
	$dzn_remove_request_refs[] = $dzn_remove_request;
}
$dzn_remove_request_refs = array_values( array_unique( $dzn_remove_request_refs ) );
sort( $dzn_remove_request_refs, SORT_STRING );
if ( ! $dzn_remove_request_refs ) {
	dzn_remove_fail( 'request_references_missing', 'args' );
}
if ( 'production' !== ( function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : '' ) ) {
	dzn_remove_fail( 'production_environment_required', 'preflight' );
}

try {
	$dzn_remove_plan = dzn_remove_plan( $dzn_remove_plan_file );
} catch ( Throwable $error ) {
	dzn_remove_fail( $error->getMessage(), 'plan' );
}

try {
	$dzn_remove_state = dzn_remove_state( $dzn_remove_enrolment, $dzn_remove_request_refs, $dzn_remove_plan );
} catch ( Throwable $error ) {
	dzn_remove_fail( $error->getMessage(), 'prestate' );
}

$dzn_remove_problems    = dzn_remove_decision( $dzn_remove_state );
$dzn_remove_fingerprint = dzn_remove_fingerprint( $dzn_remove_state );
$dzn_remove_public      = dzn_remove_public_state( $dzn_remove_state, $dzn_remove_problems, $dzn_remove_fingerprint );

if ( 'report' === $dzn_remove_mode ) {
	// Report always exits 0 so the workflow can print the refusal codes; the
	// workflow asserts .ok == true before it offers a fingerprint.
	dzn_remove_emit( array_merge(
		array( 'ok' => $dzn_remove_problems === array(), 'mode' => 'report', 'removal_performed' => false ),
		$dzn_remove_public
	), 0 );
}

if ( DZN_REMOVE_CONFIRM_TOKEN !== $dzn_remove_confirm ) {
	dzn_remove_fail( 'confirm_token_invalid', 'args', $dzn_remove_public );
}
if ( ! preg_match( '/\A[0-9a-f]{64}\z/', $dzn_remove_expected ) || $dzn_remove_expected !== $dzn_remove_fingerprint ) {
	dzn_remove_fail( 'fingerprint_mismatch', 'fingerprint', $dzn_remove_public );
}
if ( '' === $dzn_remove_attest || ! hash_equals( DZN_REMOVE_ATTESTATION_SHA256, hash( 'sha256', $dzn_remove_attest ) ) ) {
	dzn_remove_fail( 'attestation_invalid', 'attestation' );
}
if ( '' === $dzn_remove_backup || ! is_readable( $dzn_remove_backup ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $dzn_remove_backup_sha ) ) {
	dzn_remove_fail( 'backup_unavailable', 'backup' );
}
if ( ! hash_equals( $dzn_remove_backup_sha, (string) hash_file( 'sha256', $dzn_remove_backup ) ) ) {
	dzn_remove_fail( 'backup_checksum_mismatch', 'backup' );
}
if ( filesize( $dzn_remove_backup ) < 65536 ) {
	dzn_remove_fail( 'backup_implausibly_small', 'backup' );
}
$dzn_remove_note_length = function_exists( 'mb_strlen' ) ? mb_strlen( $dzn_remove_note, 'UTF-8' ) : strlen( $dzn_remove_note );
if ( $dzn_remove_note_length < 3 || $dzn_remove_note_length > 500 ) {
	dzn_remove_fail( 'note_invalid', 'note', array( 'note_length' => $dzn_remove_note_length ) );
}
if ( $dzn_remove_problems !== array() ) {
	dzn_remove_fail( 'preflight_refused', 'preflight', $dzn_remove_public );
}

try {
	$dzn_remove_result = dzn_remove_execute( $dzn_remove_enrolment, $dzn_remove_request_refs, $dzn_remove_note, $dzn_remove_fingerprint, $dzn_remove_plan );
} catch ( Throwable $error ) {
	dzn_remove_fail( $error->getMessage(), 'execute', $dzn_remove_public );
}

$dzn_remove_verification = dzn_remove_verify( $dzn_remove_plan, $dzn_remove_result );

$dzn_remove_verified = $dzn_remove_verification['enrolment_removed']
	&& $dzn_remove_verification['requests_removed']
	&& 0 === $dzn_remove_verification['residual_rows']
	&& $dzn_remove_verification['terms_archived']
	&& $dzn_remove_verification['lessons_archived']
	&& $dzn_remove_verification['outside_lessons_archived']
	&& $dzn_remove_verification['preparations_removed']
	&& $dzn_remove_verification['student_intact']
	&& $dzn_remove_verification['catalogue_unchanged']
	&& $dzn_remove_verification['admin_intact']
	&& $dzn_remove_verification['audit_recorded'];

dzn_remove_emit( array_merge(
	array(
		'ok'                => $dzn_remove_verified,
		'mode'              => 'execute',
		'removal_performed' => true,
		'removed'           => array(
			'enrolment_id'   => (int) $dzn_remove_result['enrolment_id'],
			'request_ids'    => array_values( array_map( 'intval', (array) $dzn_remove_result['request_ids'] ) ),
			'archived_term_ids' => array_values( array_map( 'intval', (array) $dzn_remove_result['term_ids'] ) ),
			'archived_lesson_ids' => array_values( array_map( 'intval', (array) $dzn_remove_result['lesson_ids'] ) ),
			'outside_lesson_ids' => array_values( array_map( 'intval', (array) $dzn_remove_result['outside_lesson_ids'] ) ),
			'preparation_ids'    => array_values( array_map( 'intval', (array) $dzn_remove_result['preparation_ids'] ) ),
			'asa_removed'    => (bool) $dzn_remove_result['asa_removed'],
			'deleted_by_table' => (array) $dzn_remove_result['deleted_by_table'],
		),
		'post_verification' => $dzn_remove_verification,
		'backup_sha256'     => $dzn_remove_backup_sha,
	),
	$dzn_remove_public
), $dzn_remove_verified ? 0 : 1 );
