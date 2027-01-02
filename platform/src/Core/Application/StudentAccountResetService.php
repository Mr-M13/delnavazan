<?php
declare(strict_types=1);

namespace Delnavazan\Platform\Core\Application;

use RuntimeException;
use Throwable;

/**
 * Administrator student-account reset.
 *
 * Removes a Student's operational history — closed introductory requests, enrolments,
 * terms and lessons (archived, never deleted), proposals, coordination cases, teacher
 * assignments, availability assents, terminal post-intro preparations and the unshared
 * accepted service arrangement — inside the reviewed purge table classification.
 * The Student row, the WordPress account, guardian/acceptance records, consents and
 * profile preferences are preserved. Every guard is re-checked under SELECT ... FOR
 * UPDATE inside one transaction, and one student.account_reset audit event records the
 * acting administrator and the note.
 */
final class StudentAccountResetService
{
private const VERSION = 'student-account-reset-v1';

/**
 * Tables that carry the enrolment's class material. Terms and Lessons are
 * archived in order, never deleted; schedule versions stay valid history.
 */
private const ARCHIVE_SCOPE = array(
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
private const EXCLUDED_PREFIXES = array(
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

private const EXCLUDED_EXACT = array(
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
private const LESSON_SELF = array(
	'lessons',
	'lesson_schedule_versions',
);

private static function ident( string $name ): string {
	if ( ! preg_match( '/\A[a-z0-9_]+\z/', $name ) ) {
		throw new RuntimeException( 'invalid_identifier' );
	}
	return '`' . $name . '`';
}

private static function table( string $short ): string {
	global $wpdb;
	if ( ! preg_match( '/\A[a-z0-9_]+\z/', $short ) ) {
		throw new RuntimeException( 'invalid_identifier' );
	}
	return $wpdb->prefix . 'dzn_' . $short;
}

private static function columns( string $physical ): array {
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

private static function table_exists( string $physical ): bool {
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
private static function condition_sql( array $conditions ): array {
	$parts = array();
	$args  = array();
	foreach ( $conditions as $condition ) {
		$ids = array_values( array_unique( array_map( 'intval', (array) ( $condition['ids'] ?? array() ) ) ) );
		if ( ! $ids ) {
			continue;
		}
		$column = self::ident( (string) $condition['column'] );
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
private static function ids_for_conditions( string $physical, array $conditions ): array {
	$where = self::condition_sql( $conditions );
	if ( '' === $where['sql'] ) {
		return array();
	}
	global $wpdb;
	$sql = 'SELECT id FROM ' . self::ident( $physical ) . ' WHERE ' . $where['sql'];
	$rows = $wpdb->get_col( $wpdb->prepare( $sql, ...$where['args'] ) );
	return array_values( array_unique( array_map( 'intval', (array) $rows ) ) );
}

/** @param list<int> $ids */
private static function rows_by_id( string $physical, array $ids, int &$deleted ): int {
	global $wpdb;
	$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
	$total = 0;
	foreach ( array_chunk( $ids, 500 ) as $chunk ) {
		$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
		$sql = 'DELETE FROM ' . self::ident( $physical ) . ' WHERE id IN (' . $placeholders . ')';
		$result = $wpdb->query( $wpdb->prepare( $sql, ...$chunk ) );
		if ( false === $result ) {
			throw new RuntimeException( 'delete_failed:' . $physical . ':' . (string) $wpdb->last_error );
		}
		$total += (int) $result;
	}
	$deleted += $total;
	return $total;
}

private static function rows_by_conditions( string $physical, array $conditions, int &$deleted ): int {
	$where = self::condition_sql( $conditions );
	if ( '' === $where['sql'] ) {
		return 0;
	}
	global $wpdb;
	$sql = 'DELETE FROM ' . self::ident( $physical ) . ' WHERE ' . $where['sql'];
	$result = $wpdb->query( $wpdb->prepare( $sql, ...$where['args'] ) );
	if ( false === $result ) {
		throw new RuntimeException( 'delete_failed:' . $physical . ':' . (string) $wpdb->last_error );
	}
	$deleted += (int) $result;
	return (int) $result;
}

private static function excluded( string $short ): bool {
	foreach ( self::EXCLUDED_PREFIXES as $prefix ) {
		if ( str_starts_with( $short, $prefix ) ) {
			return true;
		}
	}
	return in_array( $short, self::EXCLUDED_EXACT, true );
}

/**
 * Purge tables the walk may delete from: the reviewed purge classification
 * minus the archive scope, the accepted service arrangement (handled by its
 * own guard and removal step) and every excluded family.
 *
 * @return list<string>
 */
private static function scope( array $plan ): array {
	$scope = array();
	foreach ( (array) $plan['purge'] as $short ) {
		$short = (string) $short;
		if ( in_array( $short, self::ARCHIVE_SCOPE, true ) ) {
			continue;
		}
		if ( 'accepted_service_arrangements' === $short ) {
			continue;
		}
		if ( self::excluded( $short ) ) {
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
private static function conditions_for_table( string $short, array $columns, array $sets ): array {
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
private static function discover( array $plan, array $sets ): array {
	$scope = self::scope( $plan );
	for ( $pass = 0; $pass < 12; $pass++ ) {
		$changed = false;
		foreach ( $scope as $short ) {
			$short = (string) $short;
			$physical = self::table( $short );
			if ( ! self::table_exists( $physical ) ) {
				continue;
			}
			$columns = self::columns( $physical );
			if ( ! isset( $columns['id'] ) ) {
				continue;
			}
			$conditions = self::conditions_for_table( $short, $columns, $sets );
			if ( ! $conditions ) {
				continue;
			}
			$ids = self::ids_for_conditions( $physical, $conditions );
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
private static function referencing_tables( string $column, array $except ): array {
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
private static function reference_count( array $tables, string $column, int $id ): int {
	global $wpdb;
	$total = 0;
	foreach ( $tables as $table ) {
		if ( ! preg_match( '/\A[A-Za-z0-9_]+\z/', $table ) || ! preg_match( '/\A[a-z0-9_]+\z/', $column ) ) {
			throw new RuntimeException( 'invalid_identifier' );
		}
		$count = $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . self::ident( $table ) . ' WHERE ' . self::ident( $column ) . '=%d',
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

    private static function plan(): array
    {
        static $plan = null;
        if ( null === $plan ) {
            $plan = array (
  'schema_revision' => '2026-11-16',
  'preserve' =>
  array (
    0 => 'canonical_attendance_cutover_policies',
    1 => 'commercial_policies',
    2 => 'commercial_prices',
    3 => 'commercial_products',
    4 => 'commercial_promotions',
    5 => 'consent_purposes',
    6 => 'core_dataset_corrections',
    7 => 'core_dataset_operator_commands',
    8 => 'core_dataset_provenance',
    9 => 'core_dataset_reconciliation_findings',
    10 => 'core_dataset_reconciliation_runs',
    11 => 'courses',
    12 => 'finance_cash_accounts',
    13 => 'finance_policies',
    14 => 'finance_policy_roots',
    15 => 'finance_regional_prices',
    16 => 'finance_settings',
    17 => 'god_mode_authorisations',
    18 => 'instrument_intro_course_defaults',
    19 => 'instruments',
    20 => 'meet_workspace_authorizations',
    21 => 'meet_workspace_connections',
    22 => 'meet_workspace_credentials',
    23 => 'notification_template_versions',
    24 => 'notification_templates',
    25 => 'notification_workflow_rules',
    26 => 'notification_workflow_versions',
    27 => 'notification_workflows',
    28 => 'payment_provider_account_commands',
    29 => 'payment_provider_account_events',
    30 => 'payment_provider_accounts',
    31 => 'payment_provider_secret_events',
    32 => 'payment_provider_secrets',
    33 => 'recording_notice_versions',
    34 => 'stripe_live_activation_events',
    35 => 'telnyx_templates',
  ),
  'purge' =>
  array (
    0 => 'academy_directory_contacts',
    1 => 'accepted_service_arrangements',
    2 => 'account_claim_attempts',
    3 => 'booking_allocation_alerts',
    4 => 'booking_allocation_cursors',
    5 => 'booking_allocation_notifications',
    6 => 'booking_allocation_offers',
    7 => 'booking_request_cancellation_commands',
    8 => 'booking_request_cancellations',
    9 => 'booking_request_confirmations',
    10 => 'booking_request_contact_snapshots',
    11 => 'booking_request_duplicate_flags',
    12 => 'booking_request_identity_resolution_events',
    13 => 'booking_request_intro_outcomes',
    14 => 'booking_request_privacy_tombstones',
    15 => 'booking_request_provider_retraction_jobs',
    16 => 'booking_request_recurring_slot_overrides',
    17 => 'booking_request_requested_times',
    18 => 'booking_request_student_notifications',
    19 => 'booking_request_submission_keys',
    20 => 'booking_request_teacher_commands',
    21 => 'booking_request_teacher_declines',
    22 => 'booking_request_teacher_deliveries',
    23 => 'booking_request_waiting_entries',
    24 => 'booking_requests',
    25 => 'canonical_academy_obligations',
    26 => 'canonical_attendance_case_anomalies',
    27 => 'canonical_attendance_cases',
    28 => 'canonical_attendance_commands',
    29 => 'canonical_attendance_conflicts',
    30 => 'canonical_attendance_decisions',
    31 => 'canonical_attendance_evidence',
    32 => 'canonical_attendance_participant_mappings',
    33 => 'canonical_continuation_cases',
    34 => 'canonical_continuation_commands',
    35 => 'canonical_continuation_decisions',
    36 => 'canonical_continuation_interventions',
    37 => 'canonical_continuation_reservations',
    38 => 'canonical_continuation_slot_authorities',
    39 => 'canonical_lesson_commands',
    40 => 'canonical_lesson_delivery_commands',
    41 => 'canonical_lesson_delivery_outcomes',
    42 => 'canonical_lesson_lifecycle_events',
    43 => 'canonical_lesson_schedule_commands',
    44 => 'canonical_lesson_schedule_events',
    45 => 'canonical_lesson_schedule_versions',
    46 => 'checkout_sessions',
    47 => 'collection_intent_commands',
    48 => 'collection_intent_events',
    49 => 'collection_intents',
    50 => 'commercial_account_adjustment_events',
    51 => 'commercial_account_adjustments',
    52 => 'commercial_account_roots',
    53 => 'commercial_capacity_claim_intervals',
    54 => 'commercial_capacity_claims',
    55 => 'commercial_commands',
    56 => 'commercial_entitlements',
    57 => 'commercial_exceptions',
    58 => 'commercial_obligation_settlements',
    59 => 'commercial_offer_adjustments',
    60 => 'commercial_offer_obligations',
    61 => 'commercial_offer_policies',
    62 => 'commercial_offers',
    63 => 'commercial_payment_evidence',
    64 => 'commercial_payment_facts',
    65 => 'commercial_promotion_redemptions',
    66 => 'commercial_purchases',
    67 => 'commercial_recurring_patterns',
    68 => 'commercial_term_funding_plans',
    69 => 'consent_dataset_items',
    70 => 'consent_processing_events',
    71 => 'consent_processing_jobs',
    72 => 'consent_recording_authorisations',
    73 => 'coordination_case_candidates',
    74 => 'coordination_cases',
    75 => 'direct_term_activation_jobs',
    76 => 'enrolment_conversion_commands',
    77 => 'enrolment_direct_commands',
    78 => 'enrolment_identity_roots',
    79 => 'enrolment_lifecycle_commands',
    80 => 'enrolment_lifecycle_events',
    81 => 'enrolments',
    82 => 'finance_cash_commands',
    83 => 'finance_cash_reconciliations',
    84 => 'finance_cash_source_links',
    85 => 'finance_cash_transactions',
    86 => 'finance_cash_transfers',
    87 => 'finance_exceptions',
    88 => 'finance_golden_hour_details',
    89 => 'finance_lesson_snapshots',
    90 => 'finance_manual_refund_events',
    91 => 'finance_manual_refund_reservations',
    92 => 'finance_notification_intents',
    93 => 'finance_payability_commands',
    94 => 'finance_payability_evaluations',
    95 => 'finance_payability_overrides',
    96 => 'finance_policy_commands',
    97 => 'finance_reconciliation_commands',
    98 => 'finance_reconciliation_findings',
    99 => 'finance_reconciliation_runs',
    100 => 'finance_remuneration_agreement_commands',
    101 => 'finance_remuneration_agreement_events',
    102 => 'finance_remuneration_agreements',
    103 => 'finance_snapshot_commands',
    104 => 'finance_snapshot_corrections',
    105 => 'finance_statement_batch_runs',
    106 => 'finance_statement_commands',
    107 => 'finance_statement_email_attempts',
    108 => 'finance_statement_email_intents',
    109 => 'finance_statement_event_cash_links',
    110 => 'finance_statement_events',
    111 => 'finance_statement_lines',
    112 => 'finance_statement_versions',
    113 => 'finance_statements',
    114 => 'finance_teacher_rate_commands',
    115 => 'finance_teacher_rate_events',
    116 => 'finance_teacher_rates',
    117 => 'finance_teacher_roots',
    118 => 'god_mode_audit_events',
    119 => 'god_mode_cleanup_receipts',
    120 => 'god_mode_notification_tests',
    121 => 'god_mode_participant_mappings',
    122 => 'god_mode_scenario_runs',
    123 => 'god_mode_session_events',
    124 => 'god_mode_sessions',
    125 => 'integration_connections',
    126 => 'integration_credentials',
    127 => 'integration_oauth_authorizations',
    128 => 'intro_checkout_sessions',
    129 => 'intro_payment_commands',
    130 => 'intro_payment_events',
    131 => 'intro_payment_obligations',
    132 => 'lesson_reschedule_calendar_jobs',
    133 => 'lesson_reschedule_events',
    134 => 'lesson_reschedule_notifications',
    135 => 'lesson_reschedule_proposals',
    136 => 'lesson_schedule_versions',
    137 => 'lessons',
    138 => 'livekit_attendance_connections',
    139 => 'livekit_attendance_events',
    140 => 'livekit_attendance_rooms',
    141 => 'meet_classroom_events',
    142 => 'meet_classroom_references',
    143 => 'meet_classrooms',
    144 => 'meet_conference_records',
    145 => 'meet_participant_sessions',
    146 => 'meet_recording_access_events',
    147 => 'meet_recording_alerts',
    148 => 'meet_recording_artifacts',
    149 => 'notification_attempt_events',
    150 => 'notification_attempts',
    151 => 'notification_commands',
    152 => 'notification_deliveries',
    153 => 'notification_events',
    154 => 'notification_manual_send_batches',
    155 => 'notification_manual_send_recipients',
    156 => 'notification_privacy_tombstones',
    157 => 'notification_rendered_snapshots',
    158 => 'notification_suppression_commands',
    159 => 'notification_suppression_events',
    160 => 'notification_suppressions',
    161 => 'notification_template_commands',
    162 => 'notification_workflow_commands',
    163 => 'notifications',
    164 => 'operational_exceptions',
    165 => 'payment_execution_attempts',
    166 => 'payment_execution_commands',
    167 => 'payment_execution_dispatches',
    168 => 'payment_execution_results',
    169 => 'payment_provider_event_decision_claims',
    170 => 'payment_provider_event_decisions',
    171 => 'payment_provider_event_receipts',
    172 => 'payment_provider_events',
    173 => 'payment_provider_object_commands',
    174 => 'payment_provider_object_events',
    175 => 'payment_provider_objects',
    176 => 'platform_audit_events',
    177 => 'platform_outbox',
    178 => 'portal_access_denials',
    179 => 'portal_lesson_capability_roots',
    180 => 'portal_notifications',
    181 => 'portal_public_action_events',
    182 => 'portal_public_capabilities',
    183 => 'portal_public_capability_commands',
    184 => 'portal_public_capability_events',
    185 => 'post_intro_activation_jobs',
    186 => 'post_intro_feedback',
    187 => 'post_intro_plan_choices',
    188 => 'post_intro_preparations',
    189 => 'proposal_acceptance_events',
    190 => 'proposal_families',
    191 => 'proposal_option_outcome_events',
    192 => 'proposal_options',
    193 => 'proposal_versions',
    194 => 'provider_calendar_event_mappings',
    195 => 'provider_event_conflicts',
    196 => 'provider_identity_mappings',
    197 => 'provider_ingest_events',
    198 => 'provider_ingest_outcomes',
    199 => 'provider_integration_commands',
    200 => 'provider_meeting_mappings',
    201 => 'provider_projection_secrets',
    202 => 'recording_archive_confirmations',
    203 => 'recording_commands',
    204 => 'recording_decision_commands',
    205 => 'recording_decisions',
    206 => 'recording_events',
    207 => 'recording_playback_access',
    208 => 'recordings',
    209 => 'recovery_case_commands',
    210 => 'recovery_case_events',
    211 => 'recovery_cases',
    212 => 'recurring_enrolment_commands',
    213 => 'recurring_enrolment_events',
    214 => 'recurring_enrolments',
    215 => 'recurring_protection_commands',
    216 => 'recurring_protection_events',
    217 => 'recurring_protections',
    218 => 'refund_review_cases',
    219 => 'refund_review_commands',
    220 => 'refund_review_events',
    221 => 'renewal_cycle_commands',
    222 => 'renewal_cycle_events',
    223 => 'renewal_cycles',
    224 => 'student_acceptance_authority_grants',
    225 => 'student_acceptance_capacity_classifications',
    226 => 'student_account_claim_events',
    227 => 'student_account_claim_generations',
    228 => 'student_account_claim_invitations',
    229 => 'student_account_invitation_generations',
    230 => 'student_account_invitations',
    231 => 'student_principal_links',
    232 => 'student_schedule_roots',
    233 => 'students',
    234 => 'teacher_accepting_states',
    235 => 'teacher_assignment_commands',
    236 => 'teacher_assignment_lifecycle_events',
    237 => 'teacher_assignments',
    238 => 'teacher_availability_assent_snapshots',
    239 => 'teacher_availability_assents',
    240 => 'teacher_availability_exceptions',
    241 => 'teacher_availability_instrument_states',
    242 => 'teacher_availability_profiles',
    243 => 'teacher_availability_rules',
    244 => 'teacher_booking_priorities',
    245 => 'teacher_course_eligibilities',
    246 => 'teacher_induction_progress',
    247 => 'teacher_invitation_generations',
    248 => 'teacher_invitations',
    249 => 'teacher_lesson_notes',
    250 => 'teacher_onboarding_events',
    251 => 'teacher_onboarding_states',
    252 => 'teacher_principal_links',
    253 => 'teacher_profile_links',
    254 => 'teacher_schedule_roots',
    255 => 'teachers',
    256 => 'telnyx_events',
    257 => 'telnyx_messages',
    258 => 'term_commands',
    259 => 'term_lifecycle_events',
    260 => 'terms',
    261 => 'whatsapp_booking_groups',  ),
);
        }
        return $plan;
    }

    private static function short_from_physical( string $physical ): string
    {
        global $wpdb;
        $prefix = $wpdb->prefix . 'dzn_';
        return str_starts_with( $physical, $prefix ) ? substr( $physical, strlen( $prefix ) ) : $physical;
    }

    private static function preserve_counts( array $plan ): array
    {
        global $wpdb;
        $counts = array();
        foreach ( (array) ( $plan['preserve'] ?? array() ) as $short ) {
            $physical = self::table( (string) $short );
            $counts[ (string) $short ] = self::table_exists( $physical )
                ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::ident( $physical ) )
                : 0;
        }
        return $counts;
    }

    private static function reference_map( array $physical_tables, int $id ): array
    {
        global $wpdb;
        $references = array();
        foreach ( $physical_tables as $physical ) {
            if ( ! self::table_exists( $physical ) ) {
                continue;
            }
            $columns = self::columns( $physical );
            foreach ( array( 'lesson_id', 'intro_lesson_id' ) as $column ) {
                if ( ! isset( $columns[ $column ] ) ) {
                    continue;
                }
                $ids = $wpdb->get_col( $wpdb->prepare(
                    'SELECT id FROM ' . self::ident( $physical ) . ' WHERE ' . self::ident( $column ) . '=%d ORDER BY id ASC LIMIT 200',
                    $id
                ) );
                if ( $ids ) {
                    $references[ self::short_from_physical( $physical ) . ':' . $column ] = array_values( array_map( 'intval', $ids ) );
                }
            }
        }
        return $references;
    }

    private static function sorted_sets( array $sets ): array
    {
        $sorted = array();
        ksort( $sets );
        foreach ( $sets as $short => $ids ) {
            $ids = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
            sort( $ids );
            $sorted[ (string) $short ] = $ids;
        }
        return $sorted;
    }

    public static function state( int $studentId ): array
    {
        global $wpdb;
        $plan = self::plan();
        $state = array(
            'version' => self::VERSION,
            'now' => gmdate( 'Y-m-d H:i:s' ),
            'student' => null,
            'requests' => array(),
            'enrolments' => array(),
            'outside_lessons' => array(),
            'preparations' => array(),
            'arrangements' => array(),
            'delete_sets' => array(),
            'downstream_references' => array(),
            'downstream_reference_count' => 0,
            'lesson_reference_count' => 0,
            'preserve_counts' => self::preserve_counts( $plan ),
        );

        $students_table = self::table( 'students' );
        $student = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$students_table} WHERE id=%d", $studentId ) );
        if ( ! $student ) {
            return $state;
        }
        $state['student'] = array(
            'id' => (int) $student->id,
            'reference' => (string) ( $student->reference_code ?? '' ),
            'available' => null === ( $student->archived_at ?? null ) && 'archived' !== (string) ( $student->status ?? '' ),
        );

        $requests_table = self::table( 'booking_requests' );
        $request_ids = array();
        foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$requests_table} WHERE student_id=%d ORDER BY id ASC", $studentId ) ) as $row ) {
            $request_ids[] = (int) $row->id;
            $state['requests'][] = array(
                'id' => (int) $row->id,
                'uid' => (string) ( $row->uid ?? '' ),
                'reference' => (string) ( $row->reference_code ?? '' ),
                'student_id' => (int) ( $row->student_id ?? 0 ),
                'lifecycle_status' => (string) ( $row->lifecycle_status ?? '' ),
                'resolution_state' => (string) ( $row->resolution_state ?? '' ),
                'erased' => null !== ( $row->privacy_erased_at ?? null ),
                'updated_at' => (string) ( $row->updated_at ?? '' ),
            );
        }

        $enrolments_table = self::table( 'enrolments' );
        $terms_table = self::table( 'terms' );
        $lessons_table = self::table( 'lessons' );
        $versions_table = self::table( 'lesson_schedule_versions' );
        $lesson_ref_tables = array_values( array_unique( array_merge(
            self::referencing_tables( 'lesson_id', self::LESSON_SELF ),
            self::referencing_tables( 'intro_lesson_id', self::LESSON_SELF )
        ) ) );
        $enrolment_ids = array();
        $known_lesson_ids = array();
        foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$enrolments_table} WHERE student_id=%d ORDER BY id ASC", $studentId ) ) as $row ) {
            $enrolment_id = (int) $row->id;
            $enrolment_ids[] = $enrolment_id;
            $terms = array();
            $term_ids = array();
            foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$terms_table} WHERE enrolment_id=%d AND archived_at IS NULL ORDER BY sequence_number ASC, id ASC", $enrolment_id ) ) as $term ) {
                $term_ids[] = (int) $term->id;
                $terms[] = array(
                    'id' => (int) $term->id,
                    'reference' => (string) ( $term->reference_code ?? '' ),
                    'status' => (string) ( $term->status ?? '' ),
                    'record_model' => (string) ( $term->record_model ?? '' ),
                    'payment_state' => (string) ( $term->payment_state ?? '' ),
                    'updated_at' => (string) ( $term->updated_at ?? '' ),
                );
            }
            $lessons = array();
            if ( $term_ids ) {
                $in_terms = implode( ',', array_map( 'intval', $term_ids ) );
                foreach ( (array) $wpdb->get_results( "SELECT l.*, v.starts_at_utc AS starts_at_utc, v.ends_at_utc AS ends_at_utc FROM {$lessons_table} l LEFT JOIN {$versions_table} v ON v.id=l.current_schedule_version_id AND v.superseded_at IS NULL WHERE l.term_id IN ({$in_terms}) AND l.archived_at IS NULL ORDER BY l.id ASC" ) as $lesson ) {
                    $lesson_id = (int) $lesson->id;
                    $known_lesson_ids[ $lesson_id ] = true;
                    $references = self::reference_map( $lesson_ref_tables, $lesson_id );
                    $lessons[] = array(
                        'id' => $lesson_id,
                        'reference' => (string) ( $lesson->reference_code ?? '' ),
                        'status' => (string) ( $lesson->status ?? '' ),
                        'record_model' => (string) ( $lesson->record_model ?? '' ),
                        'lesson_type' => (string) ( $lesson->lesson_type ?? '' ),
                        'booking_request_id' => (int) ( $lesson->booking_request_id ?? 0 ),
                        'term_id' => (int) ( $lesson->term_id ?? 0 ),
                        'starts_at_utc' => (string) ( $lesson->starts_at_utc ?? '' ),
                        'ends_at_utc' => (string) ( $lesson->ends_at_utc ?? '' ),
                        'reference_count' => array_sum( array_map( 'count', $references ) ),
                        'references' => $references,
                        'updated_at' => (string) ( $lesson->updated_at ?? '' ),
                    );
                }
            }
            $state['enrolments'][] = array(
                'id' => $enrolment_id,
                'uid' => (string) ( $row->uid ?? '' ),
                'reference' => (string) ( $row->reference_code ?? '' ),
                'record_model' => (string) ( $row->record_model ?? '' ),
                'status' => (string) ( $row->status ?? '' ),
                'lifecycle_state' => (string) ( $row->lifecycle_state ?? '' ),
                'accepted_service_arrangement_id' => (int) ( $row->accepted_service_arrangement_id ?? 0 ),
                'archived_at_present' => null !== ( $row->archived_at ?? null ) ? 1 : 0,
                'updated_at' => (string) ( $row->updated_at ?? '' ),
                'terms' => $terms,
                'lessons' => $lessons,
            );
        }

        if ( $request_ids ) {
            $in_requests = implode( ',', array_map( 'intval', $request_ids ) );
            foreach ( (array) $wpdb->get_results( "SELECT l.*, v.starts_at_utc AS starts_at_utc, v.ends_at_utc AS ends_at_utc FROM {$lessons_table} l LEFT JOIN {$versions_table} v ON v.id=l.current_schedule_version_id AND v.superseded_at IS NULL WHERE l.booking_request_id IN ({$in_requests}) ORDER BY l.id ASC" ) as $lesson ) {
                $lesson_id = (int) $lesson->id;
                if ( isset( $known_lesson_ids[ $lesson_id ] ) ) {
                    continue;
                }
                $references = self::reference_map( $lesson_ref_tables, $lesson_id );
                $state['outside_lessons'][] = array(
                    'id' => $lesson_id,
                    'reference' => (string) ( $lesson->reference_code ?? '' ),
                    'status' => (string) ( $lesson->status ?? '' ),
                    'booking_request_id' => (int) ( $lesson->booking_request_id ?? 0 ),
                    'starts_at_utc' => (string) ( $lesson->starts_at_utc ?? '' ),
                    'ends_at_utc' => (string) ( $lesson->ends_at_utc ?? '' ),
                    'archived_at_present' => null !== ( $lesson->archived_at ?? null ) ? 1 : 0,
                    'reference_count' => array_sum( array_map( 'count', $references ) ),
                    'references' => $references,
                    'updated_at' => (string) ( $lesson->updated_at ?? '' ),
                );
            }
        }

        $preparations_table = self::table( 'post_intro_preparations' );
        if ( ( $request_ids || $enrolment_ids ) && self::table_exists( $preparations_table ) ) {
            $where = array();
            if ( $request_ids ) {
                $where[] = 'booking_request_id IN (' . implode( ',', array_map( 'intval', $request_ids ) ) . ')';
            }
            if ( $enrolment_ids ) {
                $where[] = 'enrolment_id IN (' . implode( ',', array_map( 'intval', $enrolment_ids ) ) . ')';
            }
            $preparation_ref_tables = self::referencing_tables( 'preparation_id', array() );
            foreach ( (array) $wpdb->get_results( "SELECT * FROM {$preparations_table} WHERE " . implode( ' OR ', $where ) . ' ORDER BY id ASC' ) as $preparation ) {
                $references = array();
                foreach ( $preparation_ref_tables as $physical ) {
                    if ( ! self::table_exists( $physical ) || ! isset( self::columns( $physical )['preparation_id'] ) ) {
                        continue;
                    }
                    $ids = $wpdb->get_col( $wpdb->prepare(
                        'SELECT id FROM ' . self::ident( $physical ) . ' WHERE preparation_id=%d ORDER BY id ASC LIMIT 200',
                        (int) $preparation->id
                    ) );
                    if ( $ids ) {
                        $references[ self::short_from_physical( $physical ) ] = array_values( array_map( 'intval', $ids ) );
                    }
                }
                $state['preparations'][] = array(
                    'id' => (int) $preparation->id,
                    'uid' => (string) ( $preparation->uid ?? '' ),
                    'booking_request_id' => (int) ( $preparation->booking_request_id ?? 0 ),
                    'enrolment_id' => (int) ( $preparation->enrolment_id ?? 0 ),
                    'state' => (string) ( $preparation->state ?? '' ),
                    'exception_code' => (string) ( $preparation->exception_code ?? '' ),
                    'reference_count' => array_sum( array_map( 'count', $references ) ),
                    'references' => $references,
                    'updated_at' => (string) ( $preparation->updated_at ?? '' ),
                );
            }
        }

        $asa_ids = array();
        foreach ( $state['enrolments'] as $enrolment ) {
            $asa = (int) $enrolment['accepted_service_arrangement_id'];
            if ( $asa > 0 ) {
                $asa_ids[ $asa ] = true;
            }
        }
        $asa_table = self::table( 'accepted_service_arrangements' );
        $scoped_preparation_ids = array_map( static fn( array $p ): int => (int) $p['id'], $state['preparations'] );
        foreach ( array_keys( $asa_ids ) as $asa_id ) {
            $asa = self::table_exists( $asa_table ) ? $wpdb->get_row( $wpdb->prepare( "SELECT id, reference_code FROM {$asa_table} WHERE id=%d", (int) $asa_id ) ) : null;
            $in_enrolments = implode( ',', array_map( 'intval', $enrolment_ids ) );
            $shared = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$enrolments_table} WHERE accepted_service_arrangement_id=%d AND id NOT IN ({$in_enrolments})", (int) $asa_id ) );
            $asa_references = array();
            if ( $asa ) {
                foreach ( array( 'accepted_service_arrangement_id', 'arrangement_id' ) as $asa_column ) {
                    foreach ( self::referencing_tables( $asa_column, array( 'enrolments' ) ) as $physical ) {
                        if ( ! self::table_exists( $physical ) ) {
                            continue;
                        }
                        $columns = self::columns( $physical );
                        if ( ! isset( $columns[ $asa_column ] ) ) {
                            continue;
                        }
                        $short = self::short_from_physical( $physical );
                        if ( 'post_intro_preparations' === $short && isset( $columns['id'] ) && $scoped_preparation_ids ) {
                            $exclude = ' AND id NOT IN (' . implode( ',', array_map( 'intval', $scoped_preparation_ids ) ) . ')';
                        } else {
                            $exclude = '';
                        }
                        $count = (int) $wpdb->get_var( $wpdb->prepare(
                            'SELECT COUNT(*) FROM ' . self::ident( $physical ) . ' WHERE ' . self::ident( $asa_column ) . '=%d' . $exclude,
                            (int) $asa_id
                        ) );
                        if ( $count > 0 ) {
                            $asa_references[ $short . ':' . $asa_column ] = $count;
                        }
                    }
                }
            }
            $state['arrangements'][] = array(
                'id' => (int) $asa_id,
                'reference' => $asa ? (string) ( $asa->reference_code ?? '' ) : '',
                'missing' => $asa ? 0 : 1,
                'shared_count' => $shared,
                'reference_count' => array_sum( $asa_references ),
                'references' => $asa_references,
            );
        }

        if ( $enrolment_ids || $request_ids ) {
            $seeds = array();
            if ( $enrolment_ids ) {
                $seeds['enrolments'] = $enrolment_ids;
            }
            if ( $request_ids ) {
                $seeds['booking_requests'] = $request_ids;
            }
            $state['delete_sets'] = self::discover( $plan, $seeds );
        }

        $downstream = array();
        foreach ( (array) ( $plan['purge'] ?? array() ) as $short ) {
            $short = (string) $short;
            if ( 'post_intro_preparations' === $short || ! self::excluded( $short ) ) {
                continue;
            }
            $physical = self::table( $short );
            if ( ! self::table_exists( $physical ) ) {
                continue;
            }
            $conditions = self::conditions_for_table( $short, self::columns( $physical ), $state['delete_sets'] );
            if ( ! $conditions ) {
                continue;
            }
            $ids = self::ids_for_conditions( $physical, $conditions );
            if ( $ids ) {
                $downstream[ $short ] = array( 'count' => count( $ids ), 'row_ids' => array_slice( array_map( 'intval', $ids ), 0, 200 ) );
            }
        }
        $state['downstream_references'] = $downstream;
        $state['downstream_reference_count'] = array_sum( array_map( static fn( array $entry ): int => (int) $entry['count'], $downstream ) );
        foreach ( $state['enrolments'] as $enrolment ) {
            foreach ( $enrolment['lessons'] as $lesson ) {
                $state['lesson_reference_count'] += (int) $lesson['reference_count'];
            }
        }
        return $state;
    }

    public static function refusals( array $state ): array
    {
        $student = $state['student'] ?? null;
        if ( ! is_array( $student ) ) {
            return array( 'student_not_found' );
        }
        $problems = array();
        if ( empty( $student['available'] ) ) {
            $problems[] = 'student_is_archived';
        }
        $request_ids = array();
        foreach ( (array) ( $state['requests'] ?? array() ) as $request ) {
            $request_ids[] = (int) $request['id'];
            if ( ! empty( $request['erased'] ) ) {
                $problems[] = 'request_already_erased';
            }
            if ( 'closed' !== (string) ( $request['lifecycle_status'] ?? '' ) ) {
                $problems[] = 'request_not_closed';
            }
            if ( (int) ( $request['student_id'] ?? 0 ) !== (int) $student['id'] ) {
                $problems[] = 'request_student_mismatch';
            }
        }
        $now = strtotime( (string) ( $state['now'] ?? '' ) ) ?: time();
        foreach ( (array) ( $state['enrolments'] ?? array() ) as $enrolment ) {
            foreach ( (array) ( $enrolment['terms'] ?? array() ) as $term ) {
                if ( ! in_array( (string) ( $term['payment_state'] ?? '' ), array( 'unknown', 'not_required', 'pending', 'not_applicable' ), true ) ) {
                    $problems[] = 'term_payment_recorded';
                }
            }
            foreach ( (array) ( $enrolment['lessons'] ?? array() ) as $lesson ) {
                $starts = (string) ( $lesson['starts_at_utc'] ?? '' );
                if ( '' === $starts || ( strtotime( $starts ) ?: 0 ) <= $now ) {
                    $problems[] = 'lesson_already_started';
                }
                $linked = (int) ( $lesson['booking_request_id'] ?? 0 );
                if ( $linked > 0 && ! in_array( $linked, $request_ids, true ) ) {
                    $problems[] = 'lesson_linked_to_external_request';
                }
                if ( (int) ( $lesson['reference_count'] ?? 0 ) > 0 ) {
                    $problems[] = 'lesson_reference_exists';
                }
            }
        }
        foreach ( (array) ( $state['outside_lessons'] ?? array() ) as $outside ) {
            if ( 0 === (int) ( $outside['archived_at_present'] ?? 0 ) ) {
                $starts = (string) ( $outside['starts_at_utc'] ?? '' );
                $status = (string) ( $outside['status'] ?? '' );
                $started_at = strtotime( $starts ) ?: 0;
                if ( $started_at > 0 && $started_at <= $now ) {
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
        foreach ( (array) ( $state['arrangements'] ?? array() ) as $arrangement ) {
            if ( (int) ( $arrangement['missing'] ?? 0 ) === 1 ) {
                $problems[] = 'arrangement_not_found';
            } elseif ( (int) ( $arrangement['shared_count'] ?? 0 ) > 0 ) {
                $problems[] = 'arrangement_shared';
            } elseif ( (int) ( $arrangement['reference_count'] ?? 0 ) > 0 ) {
                $problems[] = 'arrangement_referenced';
            }
        }
        if ( (int) ( $state['downstream_reference_count'] ?? 0 ) > 0 ) {
            $problems[] = 'downstream_reference_exists';
        }
        return array_values( array_unique( $problems ) );
    }

    public static function fingerprint( array $state ): string
    {
        $preserve = (array) ( $state['preserve_counts'] ?? array() );
        ksort( $preserve );
        $payload = array(
            'version' => self::VERSION,
            'student' => $state['student'] ?? null,
            'requests' => (array) ( $state['requests'] ?? array() ),
            'enrolments' => (array) ( $state['enrolments'] ?? array() ),
            'outside_lessons' => (array) ( $state['outside_lessons'] ?? array() ),
            'preparations' => (array) ( $state['preparations'] ?? array() ),
            'arrangements' => (array) ( $state['arrangements'] ?? array() ),
            'delete_sets' => self::sorted_sets( (array) ( $state['delete_sets'] ?? array() ) ),
            'preserve_counts' => $preserve,
        );
        return hash( 'sha256', (string) json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
    }

    public function reset( int $studentId, string $note ): array
    {
        if ( ! current_user_can( 'dzn_manage_students' ) ) {
            throw new RuntimeException( 'capability_denied' );
        }
        $note = trim( $note );
        $length = function_exists( 'mb_strlen' ) ? mb_strlen( $note ) : strlen( $note );
        if ( $length < 3 || $length > 500 ) {
            throw new RuntimeException( 'student_reset_note_invalid' );
        }
        return self::perform( $studentId, $note );
    }

    private static function perform( int $studentId, string $note ): array
    {
        global $wpdb;
        $plan = self::plan();
        $state = self::state( $studentId );
        $problems = self::refusals( $state );
        if ( $problems ) {
            throw new RuntimeException( (string) $problems[0] );
        }
        $now = (string) $state['now'];
        $sets = (array) $state['delete_sets'];
        $enrolments_table = self::table( 'enrolments' );
        $requests_table = self::table( 'booking_requests' );
        $terms_table = self::table( 'terms' );
        $lessons_table = self::table( 'lessons' );
        $preparations_table = self::table( 'post_intro_preparations' );
        $asa_table = self::table( 'accepted_service_arrangements' );
        $audit_table = self::table( 'platform_audit_events' );
        $students_table = self::table( 'students' );

        $wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            $wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
            throw new RuntimeException( 'transaction_start_failed' );
        }
        try {
            foreach ( $state['enrolments'] as $enrolment ) {
                $live = $wpdb->get_row( $wpdb->prepare( "SELECT id,archived_at FROM {$enrolments_table} WHERE id=%d FOR UPDATE", (int) $enrolment['id'] ) );
                if ( ! $live || null !== $live->archived_at ) {
                    throw new RuntimeException( 'prestate_changed' );
                }
            }
            foreach ( $state['requests'] as $request ) {
                $live = $wpdb->get_row( $wpdb->prepare( "SELECT id,lifecycle_status,privacy_erased_at FROM {$requests_table} WHERE id=%d FOR UPDATE", (int) $request['id'] ) );
                if ( ! $live || 'closed' !== (string) $live->lifecycle_status || null !== $live->privacy_erased_at ) {
                    throw new RuntimeException( 'prestate_changed' );
                }
            }
            foreach ( $state['enrolments'] as $enrolment ) {
                foreach ( $enrolment['terms'] as $term ) {
                    $live = $wpdb->get_row( $wpdb->prepare( "SELECT id,archived_at,payment_state FROM {$terms_table} WHERE id=%d FOR UPDATE", (int) $term['id'] ) );
                    if ( ! $live || null !== $live->archived_at || ! in_array( (string) $live->payment_state, array( 'unknown', 'not_required', 'pending', 'not_applicable' ), true ) ) {
                        throw new RuntimeException( 'prestate_changed' );
                    }
                }
                foreach ( $enrolment['lessons'] as $lesson ) {
                    $live = $wpdb->get_row( $wpdb->prepare( "SELECT id,archived_at FROM {$lessons_table} WHERE id=%d FOR UPDATE", (int) $lesson['id'] ) );
                    if ( ! $live || null !== $live->archived_at ) {
                        throw new RuntimeException( 'prestate_changed' );
                    }
                }
            }
            foreach ( $state['outside_lessons'] as $outside ) {
                $live = $wpdb->get_row( $wpdb->prepare( "SELECT id,archived_at,booking_request_id FROM {$lessons_table} WHERE id=%d FOR UPDATE", (int) $outside['id'] ) );
                if ( ! $live
                    || ( 0 === (int) $outside['archived_at_present'] && null !== $live->archived_at )
                    || ( 1 === (int) $outside['archived_at_present'] && null === $live->archived_at )
                    || (int) $live->booking_request_id !== (int) ( $outside['booking_request_id'] ?? 0 ) ) {
                    throw new RuntimeException( 'prestate_changed' );
                }
            }
            foreach ( $state['preparations'] as $preparation ) {
                $live = $wpdb->get_row( $wpdb->prepare( "SELECT id,state FROM {$preparations_table} WHERE id=%d FOR UPDATE", (int) $preparation['id'] ) );
                if ( ! $live || ! in_array( (string) $live->state, array( 'expired', 'exception' ), true ) ) {
                    throw new RuntimeException( 'prestate_changed' );
                }
            }

            $request_ids = array_map( static fn( array $r ): int => (int) $r['id'], $state['requests'] );
            $lesson_ids = array();
            foreach ( $state['enrolments'] as $enrolment ) {
                foreach ( $enrolment['lessons'] as $lesson ) {
                    $lesson_id = (int) $lesson['id'];
                    $lesson_ids[] = $lesson_id;
                    $linked = (int) ( $lesson['booking_request_id'] ?? 0 );
                    $clear = ( $linked > 0 && in_array( $linked, $request_ids, true ) ) ? ', booking_request_id=NULL' : '';
                    $updated = $wpdb->query( $wpdb->prepare(
                        'UPDATE ' . self::ident( $lessons_table ) . " SET status=%s, archived_at=%s, updated_at=%s{$clear} WHERE id=%d AND archived_at IS NULL",
                        'archived',
                        $now,
                        $now,
                        $lesson_id
                    ) );
                    if ( 1 !== $updated ) {
                        throw new RuntimeException( 'lesson_archive_failed:' . $lesson_id );
                    }
                }
            }
            $outside_lesson_ids = array();
            foreach ( $state['outside_lessons'] as $outside ) {
                $outside_id = (int) $outside['id'];
                $outside_lesson_ids[] = $outside_id;
                if ( 0 === (int) $outside['archived_at_present'] ) {
                    $updated = $wpdb->query( $wpdb->prepare(
                        'UPDATE ' . self::ident( $lessons_table ) . ' SET status=%s, archived_at=%s, updated_at=%s, booking_request_id=NULL WHERE id=%d AND archived_at IS NULL',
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
                        'UPDATE ' . self::ident( $lessons_table ) . ' SET booking_request_id=NULL, updated_at=%s WHERE id=%d AND booking_request_id IS NOT NULL',
                        $now,
                        $outside_id
                    ) );
                    if ( 1 !== $updated ) {
                        throw new RuntimeException( 'outside_lesson_link_clear_failed:' . $outside_id );
                    }
                }
            }
            $term_ids = array();
            foreach ( $state['enrolments'] as $enrolment ) {
                foreach ( $enrolment['terms'] as $term ) {
                    $term_id = (int) $term['id'];
                    $term_ids[] = $term_id;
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
            }
            $deleted = 0;
            $deleted_by_table = array();
            foreach ( self::scope( $plan ) as $short ) {
                $short = (string) $short;
                $physical = self::table( $short );
                if ( ! self::table_exists( $physical ) ) {
                    continue;
                }
                $columns = self::columns( $physical );
                $ids = isset( $sets[ $short ] ) ? array_map( 'intval', (array) $sets[ $short ] ) : array();
                $conditions = self::conditions_for_table( $short, $columns, $sets );
                if ( $conditions ) {
                    $ids = array_merge( $ids, self::ids_for_conditions( $physical, $conditions ) );
                }
                $ids = array_values( array_unique( array_filter( $ids ) ) );
                if ( ! $ids ) {
                    continue;
                }
                $before = $deleted;
                self::rows_by_id( $physical, $ids, $deleted );
                if ( $deleted > $before ) {
                    $deleted_by_table[ $short ] = $deleted - $before;
                }
            }
            $preparation_ids = array();
            foreach ( $state['preparations'] as $preparation ) {
                $preparation_id = (int) $preparation['id'];
                $removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$preparations_table} WHERE id=%d", $preparation_id ) );
                if ( 1 !== $removed ) {
                    throw new RuntimeException( 'preparation_delete_failed:' . $preparation_id );
                }
                $preparation_ids[] = $preparation_id;
            }
            $arrangement_ids = array();
            foreach ( $state['arrangements'] as $arrangement ) {
                $arrangement_id = (int) $arrangement['id'];
                $removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$asa_table} WHERE id=%d", $arrangement_id ) );
                if ( 1 !== $removed ) {
                    throw new RuntimeException( 'arrangement_delete_failed:' . $arrangement_id );
                }
                $arrangement_ids[] = $arrangement_id;
            }
            $fingerprint = self::fingerprint( $state );
            $actor = (int) get_current_user_id();
            $idempotency_key = hash_hmac( 'sha256', 'student-account-reset:' . $studentId . ':' . $fingerprint, (string) wp_salt( 'dzn_platform_audit' ) );
            $safe_detail = array(
                'student_id' => $studentId,
                'note' => $note,
                'fingerprint' => $fingerprint,
                'enrolment_ids' => array_map( static fn( array $e ): int => (int) $e['id'], $state['enrolments'] ),
                'request_ids' => $request_ids,
                'archived_term_ids' => $term_ids,
                'archived_lesson_ids' => $lesson_ids,
                'outside_lesson_ids' => $outside_lesson_ids,
                'preparation_ids' => $preparation_ids,
                'arrangement_ids' => $arrangement_ids,
                'deleted_rows' => $deleted,
                'deleted_by_table' => $deleted_by_table,
            );
            $inserted = $wpdb->insert( $audit_table, array(
                'aggregate_type' => 'student',
                'aggregate_id' => $studentId,
                'event_type' => 'student.account_reset',
                'actor_type' => 'user',
                'actor_id' => $actor > 0 ? $actor : null,
                'reason_code' => 'administrator_action',
                'safe_detail' => (string) json_encode( $safe_detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
                'idempotency_key' => $idempotency_key,
                'occurred_at' => gmdate( 'Y-m-d H:i:s' ),
            ) );
            if ( false === $inserted ) {
                throw new RuntimeException( 'audit_insert_failed' );
            }

            // Post-verification inside the transaction so a mismatch rolls back.
            $verification = array(
                'student_intact' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$students_table} WHERE id=%d", $studentId ) ) === 1,
                'enrolments_removed' => true,
                'requests_removed' => true,
                'audit_recorded' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$audit_table} WHERE idempotency_key=%s", $idempotency_key ) ) === 1,
            );
            foreach ( $state['enrolments'] as $enrolment ) {
                if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$enrolments_table} WHERE id=%d", (int) $enrolment['id'] ) ) !== 0 ) {
                    $verification['enrolments_removed'] = false;
                }
            }
            foreach ( $state['requests'] as $request ) {
                if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$requests_table} WHERE id=%d", (int) $request['id'] ) ) !== 0 ) {
                    $verification['requests_removed'] = false;
                }
            }
            $verification['catalogue_unchanged'] = self::preserve_counts( $plan ) === $state['preserve_counts'];
            foreach ( $verification as $passed ) {
                if ( ! $passed ) {
                    throw new RuntimeException( 'verification_failed' );
                }
            }
            $wpdb->query( 'COMMIT' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            $wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
            throw $error;
        }
        $wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );

        return array(
            'student_id' => $studentId,
            'enrolment_ids' => $safe_detail['enrolment_ids'],
            'request_ids' => $request_ids,
            'archived_term_ids' => $term_ids,
            'archived_lesson_ids' => $lesson_ids,
            'outside_lesson_ids' => $outside_lesson_ids,
            'preparation_ids' => $preparation_ids,
            'arrangement_ids' => $arrangement_ids,
            'deleted_rows' => $deleted,
            'deleted_by_table' => $deleted_by_table,
            'verification' => $verification,
        );
    }
}
