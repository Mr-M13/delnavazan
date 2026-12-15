<?php
/**
 * Pure decision unit harness for deployment/qa/remove-introductory-enrolment.php.
 *
 * Exercises every refusal branch of dzn_remove_decision() and the clean path
 * without a database. Runs in the PR gate's production-tooling step:
 *   php deployment/qa/remove-introductory-enrolment-unit.php
 */

define( 'WP_CLI', true );
define( 'DZN_REMOVE_PAYLOAD_LIBRARY', true );

require __DIR__ . '/remove-introductory-enrolment.php';

/**
 * @param array<string,mixed> $overrides
 * @return array<string,mixed>
 */
function dzn_remove_unit_state( array $overrides = array() ): array {
	$state = array(
		'expected_enrolment_reference' => 'ENR-000091',
		'expected_request_references'  => array( 'REQ-01M8SMBPMX5DGSGN0MQXG4DP4J', 'REQ-01M9R7TM2YCC67YERS3A6EGDA0' ),
		'now'                          => '2026-12-16 12:00:00',
		'enrolment_reference_count'    => 1,
		'enrolment'                    => array(
			'id'                            => 91,
			'uid'                           => 'U91',
			'reference_code'                => 'ENR-000091',
			'record_model'                  => 'canonical_student_course_v1',
			'status'                        => 'current',
			'lifecycle_state'               => 'current',
			'student_id'                    => 21,
			'teacher_id'                    => 7,
			'course_id'                     => 3,
			'accepted_service_arrangement_id' => 0,
			'archived_at_present'           => 0,
			'updated_at'                    => '2026-12-10 10:00:00',
		),
		'student'                      => array( 'id' => 21, 'reference_code' => 'DZN-STU-000017', 'available' => 1 ),
		'requests'                     => array(
			array(
				'expected_reference'         => 'REQ-01M8SMBPMX5DGSGN0MQXG4DP4J',
				'reference_count'            => 1,
				'id'                         => 101,
				'uid'                        => 'U101',
				'reference_code'             => 'REQ-01M8SMBPMX5DGSGN0MQXG4DP4J',
				'student_id'                 => 21,
				'lifecycle_status'           => 'closed',
				'resolution_state'           => 'cancelled',
				'privacy_erased_at_present'  => 0,
				'updated_at'                 => '2026-12-02 09:00:00',
			),
			array(
				'expected_reference'         => 'REQ-01M9R7TM2YCC67YERS3A6EGDA0',
				'reference_count'            => 1,
				'id'                         => 102,
				'uid'                        => 'U102',
				'reference_code'             => 'REQ-01M9R7TM2YCC67YERS3A6EGDA0',
				'student_id'                 => 21,
				'lifecycle_status'           => 'closed',
				'resolution_state'           => 'declined',
				'privacy_erased_at_present'  => 0,
				'updated_at'                 => '2026-12-14 10:00:00',
			),
		),
		'terms'                        => array(),
		'lessons'                      => array(),
		'outside_lessons'              => array(),
		'downstream_reference_count'   => 0,
		'downstream_references'        => array(),
		'lesson_reference_count'       => 0,
		'delete_sets'                  => array(
			'enrolments'      => array( 91 ),
			'booking_requests' => array( 101, 102 ),
		),
		'arrangement'                  => array( 'id' => 0, 'reference_code' => '', 'missing' => 0, 'shared_count' => 0, 'removable' => false ),
		'preserve_counts'              => array(),
	);
	$merged = array_replace_recursive( $state, $overrides );
	return $merged;
}

/**
 * @param array<string,mixed> $state
 * @param array<int,string>   $expected
 */
function dzn_remove_unit_expect( string $name, array $state, array $expected ): void {
	$problems = dzn_remove_decision( $state );
	sort( $problems, SORT_STRING );
	sort( $expected, SORT_STRING );
	if ( $problems !== $expected ) {
		fwrite( STDERR, 'FAIL ' . $name . ': expected [' . implode( ',', $expected ) . '], got [' . implode( ',', $problems ) . "]\n" );
		exit( 1 );
	}
	echo 'ok   ' . $name . "\n";
}

$cases = array(
	array( 'clean removal', array(), array() ),
	array( 'enrolment not found', array( 'enrolment_reference_count' => 0 ), array( 'enrolment_not_found' ) ),
	array( 'enrolment reference ambiguous', array( 'enrolment_reference_count' => 2 ), array( 'enrolment_reference_ambiguous' ) ),
	array( 'enrolment already archived', array( 'enrolment' => array( 'archived_at_present' => 1 ) ), array( 'enrolment_already_archived' ) ),
	array( 'student unavailable', array( 'student' => array( 'available' => 0 ) ), array( 'student_unavailable' ) ),
	array( 'request not found', array( 'requests' => array( 1 => array( 'reference_count' => 0 ) ) ), array( 'request_not_found' ) ),
	array( 'request reference ambiguous', array( 'requests' => array( 1 => array( 'reference_count' => 2 ) ) ), array( 'request_reference_ambiguous' ) ),
	array( 'request already erased', array( 'requests' => array( 1 => array( 'privacy_erased_at_present' => 1 ) ) ), array( 'request_already_erased' ) ),
	array( 'request not closed', array( 'requests' => array( 1 => array( 'lifecycle_status' => 'submitted' ) ) ), array( 'request_not_closed' ) ),
	array( 'request student mismatch', array( 'requests' => array( 1 => array( 'student_id' => 99 ) ) ), array( 'request_student_mismatch' ) ),
	array( 'term payment recorded', array( 'terms' => array( array(
		'id' => 55, 'reference_code' => 'DZN-TRM-000005', 'status' => 'scheduled', 'record_model' => 'legacy_phase1',
		'payment_state' => 'paid', 'archived_at_present' => 0, 'updated_at' => '2026-12-10 10:00:00',
	) ) ), array( 'term_payment_recorded' ) ),
	array( 'lesson already started (past)', array( 'lessons' => array( array(
		'id' => 61, 'reference_code' => 'L61', 'status' => 'scheduled', 'record_model' => 'legacy_phase1', 'lesson_type' => 'standard',
		'booking_request_id' => 0, 'starts_at_utc' => '2026-12-01 10:00:00', 'ends_at_utc' => '2026-12-01 11:00:00',
		'archived_at_present' => 0, 'updated_at' => '2026-12-10 10:00:00',
	) ) ), array( 'lesson_already_started' ) ),
	array( 'lesson already started (no start)', array( 'lessons' => array( array(
		'id' => 61, 'reference_code' => 'L61', 'status' => 'scheduled', 'record_model' => 'legacy_phase1', 'lesson_type' => 'standard',
		'booking_request_id' => 0, 'starts_at_utc' => '', 'ends_at_utc' => '', 'archived_at_present' => 0, 'updated_at' => '2026-12-10 10:00:00',
	) ) ), array( 'lesson_already_started' ) ),
	array( 'lesson linked to external request', array( 'lessons' => array( array(
		'id' => 61, 'reference_code' => 'L61', 'status' => 'scheduled', 'record_model' => 'legacy_phase1', 'lesson_type' => 'standard',
		'booking_request_id' => 999, 'starts_at_utc' => '2026-12-20 10:00:00', 'ends_at_utc' => '2026-12-20 11:00:00',
		'archived_at_present' => 0, 'updated_at' => '2026-12-10 10:00:00',
	) ) ), array( 'lesson_linked_to_external_request' ) ),
	array( 'lesson linked to target request is removable', array( 'lessons' => array( array(
		'id' => 61, 'reference_code' => 'L61', 'status' => 'scheduled', 'record_model' => 'legacy_phase1', 'lesson_type' => 'standard',
		'booking_request_id' => 101, 'starts_at_utc' => '2026-12-20 10:00:00', 'ends_at_utc' => '2026-12-20 11:00:00',
		'archived_at_present' => 0, 'updated_at' => '2026-12-10 10:00:00',
	) ) ), array() ),
	array( 'lesson outside enrolment linked', array( 'outside_lessons' => array( 7 ) ), array( 'lesson_outside_enrolment_linked' ) ),
	array( 'lesson reference exists', array( 'lesson_reference_count' => 3 ), array( 'lesson_reference_exists' ) ),
	array( 'downstream reference exists', array( 'downstream_reference_count' => 1, 'downstream_references' => array( 'post_intro_preparations' => 1 ) ), array( 'downstream_reference_exists' ) ),
	array( 'arrangement missing', array(
		'enrolment' => array( 'accepted_service_arrangement_id' => 77 ),
		'arrangement' => array( 'id' => 77, 'missing' => 1, 'shared_count' => 0, 'removable' => false ),
	), array( 'arrangement_not_found' ) ),
	array( 'arrangement shared', array(
		'enrolment' => array( 'accepted_service_arrangement_id' => 77 ),
		'arrangement' => array( 'id' => 77, 'missing' => 0, 'shared_count' => 1, 'removable' => false ),
	), array( 'arrangement_shared' ) ),
	array( 'unshared arrangement is removable', array(
		'enrolment' => array( 'accepted_service_arrangement_id' => 77 ),
		'arrangement' => array( 'id' => 77, 'reference_code' => 'ASA-77', 'missing' => 0, 'shared_count' => 0, 'removable' => true ),
	), array() ),
	array( 'multiple refusals reported together', array(
		'enrolment' => array( 'archived_at_present' => 1 ),
		'requests' => array( 0 => array( 'lifecycle_status' => 'submitted' ) ),
	), array( 'enrolment_already_archived', 'request_not_closed' ) ),
	array( 'empty request list is not a decision refusal', array( 'requests' => array() ), array() ),
);

foreach ( $cases as $index => $case ) {
	dzn_remove_unit_expect( (string) $case[0], dzn_remove_unit_state( $case[1] ), $case[2] );
}

echo 'remove-introductory-enrolment unit harness: all ' . count( $cases ) . " cases passed\n";
