<?php
/**
 * Regression: a failed projection SELECT must surface as a service failure even though the denial
 * audit's own successful statements clear `$wpdb->last_error`, while an ordinary projection refusal
 * still skips exactly one row and keeps healthy rows visible. Uses the real PortalAccessPolicy.
 */
namespace Delnavazan\Platform\Portals {
    final class PortalPrincipalResolver {
        public function resolve(string $kind): array {
            return array('id' => 9, 'kind' => $kind);
        }
        public function wordpressUserId(): int {
            return 501;
        }
    }
}

namespace {
    if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');

    $GLOBALS['portal_db_failure_events'] = array();
    $GLOBALS['portal_db_failure_denials'] = 0;

    function do_action($hook, $payload = null) {
        $GLOBALS['portal_db_failure_events'][] = array('hook' => $hook, 'payload' => $payload);
    }
    function user_can($user, $capability) { return true; }
    function wp_generate_uuid4() { return '01HZZZZZZZZZZZZZZZZZZZZZZZ'; }
    function wp_json_encode($value) { return json_encode($value); }

    $root = dirname(__DIR__, 2);
    require_once $root . '/platform/src/Portals/PortalRule.php';
    require_once $root . '/platform/src/Portals/PortalReadFailure.php';
    require_once $root . '/platform/src/Portals/PortalReadQuery.php';
    require_once $root . '/platform/src/Portals/PortalOwnerPorts.php';
    require_once $root . '/platform/src/Portals/PortalReadModels.php';
    require_once $root . '/platform/src/Portals/PortalAuthenticatedReadService.php';
    require_once $root . '/platform/src/Core/Infrastructure/Repository/CanonicalLessonAuthorityRepository.php';
    require_once $root . '/platform/src/Core/Infrastructure/Repository/CanonicalLessonScheduleRepository.php';
    require_once $root . '/platform/src/Core/Application/CanonicalLessonScheduleValidator.php';
    require_once $root . '/platform/src/Core/Application/CanonicalLessonAuthorityValidator.php';
    require_once $root . '/platform/src/Core/Infrastructure/Repository/TeacherAssignmentRepository.php';
    require_once $root . '/platform/src/Core/Infrastructure/Repository/EnrolmentConversionRepository.php';
    require_once $root . '/platform/src/Core/Application/TermReplacementAllocationRule.php';
    require_once $root . '/platform/src/Core/Application/LessonRescheduleStore.php';
    require_once $root . '/platform/src/Core/Infrastructure/Repository/LessonRescheduleRepository.php';
    require_once $root . '/platform/src/Core/Application/TeacherAssignmentAssessment.php';

    /** A SELECT failure the audit cannot erase: get_var leaves last_error set for this marker. */
    final class PortalDbFailureFakeDB {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public function prepare($sql, ...$args): string { return $args === array() ? $sql : vsprintf($sql, $args); }
        public function get_col($sql): array {
            $this->last_error = '';
            if (str_contains($sql, 'dzn_teacher_assignments')) return array(1, 2, 3);
            return array();
        }
        public function get_var($sql) {
            if (str_contains($sql, 'SHOW TABLES LIKE')) { $this->last_error = ''; return 'wp_dzn_portal_access_denials'; }
            if (str_contains($sql, 'broken_projection_read')) { $this->last_error = 'Synthetic read failure: SELECT FROM dzn_courses'; return null; }
            $this->last_error = '';
            return null;
        }
        public function get_row($sql) { $this->last_error = ''; return null; }
        public function get_results($sql, $output = null): array { $this->last_error = ''; return array(); }
        public function insert($table, $data) { $GLOBALS['portal_db_failure_denials']++; $this->last_error = ''; return 1; }
    }


    /** A repository read failure between two successful reads must not become a clean empty answer. */
    final class PortalDbFailureRepositoryFakeDB {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public string $mode = 'snapshot_fail';
        public int $snapshotReads = 0;
        public int $assentReads = 0;
        public int $allowanceReads = 0;
        public int $laterReads = 0;
        public function prepare($sql, ...$args): string { return $args === array() ? $sql : vsprintf($sql, $args); }
        public function get_row($sql) {
            if (str_contains($sql, 'teacher_availability_assent_snapshots')) {
                $this->snapshotReads++;
                if ($this->mode === 'snapshot_fail') { $this->last_error = 'Synthetic snapshot failure: SELECT FROM wp_dzn_teacher_availability_assent_snapshots'; return null; }
                $this->last_error = '';
                return null;
            }
            if (str_contains($sql, 'teacher_availability_assents')) {
                $this->assentReads++;
                $this->last_error = '';
                return (object) array('id' => 8, 'teacher_id' => 3, 'snapshot_id' => 7, 'uid' => 'ASSENT', 'version' => 2);
            }
            if (str_contains($sql, 'dzn_terms WHERE id=')) {
                $this->allowanceReads++;
                if ($this->mode === 'allowance_fail') { $this->last_error = 'Synthetic allowance failure: SELECT replacement_allowance FROM wp_dzn_terms'; return null; }
                $this->last_error = '';
                return null;
            }
            $this->last_error = '';
            if (str_contains($sql, 'dzn_enrolments WHERE id=')) return (object) array('id' => 1, 'accepted_service_arrangement_id' => 11, 'record_model' => 'canonical_student_course_v1');
            if (str_contains($sql, 'dzn_accepted_service_arrangements WHERE id=')) return (object) array('id' => 11, 'proposal_version_id' => 21);
            if (str_contains($sql, 'dzn_proposal_versions WHERE id=')) return (object) array('id' => 21, 'source_assent_snapshot_id' => 7, 'source_assent_id' => 8);
            return null;
        }
        public function get_var($sql) { $this->laterReads++; $this->last_error = ''; return 0; }
        public function get_results($sql, $output = null): array { $this->laterReads++; $this->last_error = ''; return array(); }
        public function get_col($sql): array { $this->laterReads++; $this->last_error = ''; return array(); }
        public function insert($table, $data) { return 1; }
    }

    /** Early failed SELECT then a later successful one: the schedule read must still surface. */
    final class PortalDbFailureValidatorFakeDB {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $versionReads = 0;
        public int $eventReads = 0;
        public function prepare($sql, ...$args): string { return $args === array() ? $sql : vsprintf($sql, $args); }
        public function get_row($sql) {
            $this->last_error = '';
            if (str_contains($sql, 'wp_dzn_lessons WHERE id=')) {
                return (object) array(
                    'id' => 7, 'record_model' => 'canonical_term_lesson_v1', 'enrolment_id' => 1,
                    'term_id' => 2, 'teacher_assignment_id' => 3, 'teacher_id' => 4,
                    'current_schedule_version_id' => null, 'archived_at' => null,
                    'replacement_for_lesson_id' => null,
                );
            }
            return null;
        }
        public function get_results($sql, $output = null): array {
            if (str_contains($sql, 'canonical_lesson_schedule_versions')) {
                $this->versionReads++;
                $this->last_error = 'Synthetic versions failure: SELECT FROM wp_dzn_canonical_lesson_schedule_versions';
                return array();
            }
            if (str_contains($sql, 'canonical_lesson_schedule_events')) {
                $this->eventReads++;
                $this->last_error = '';
                return array();
            }
            $this->last_error = '';
            return array();
        }
        public function get_col($sql): array { $this->last_error = ''; return array(); }
        public function get_var($sql) { $this->last_error = ''; return null; }
        public function insert($table, $data) { return 1; }
    }

    final class PortalDbFailureFakeAssignmentPort implements \Delnavazan\Platform\Portals\TeacherAssignmentPortalReadPort {
        public static string $mode = 'db_failure';
        public static int $target = 2;
        public static array $seen = array();
        public function forSubject($subject, int $enrolmentId): array {
            self::$seen[] = $enrolmentId;
            if ($enrolmentId === self::$target) {
                if (self::$mode === 'db_failure') {
                    global $wpdb;
                    $wpdb->get_var('SELECT broken_projection_read FROM wp_dzn_courses');
                }
                throw new \InvalidArgumentException('portal_upstream_aggregate_invalid');
            }
            return array(
                'assignment_uid' => 'ASG-' . $enrolmentId,
                'enrolment_uid' => 'ENR-' . $enrolmentId,
                'course_reference' => 'CRS-1',
                'course_name' => 'Synthetic Course',
                'instrument_name' => 'Synthetic Instrument',
                'teacher_name' => 'Synthetic Teacher',
                'student_name' => 'Synthetic Student',
                'term_reference' => 'DZN-TRM-1',
                'assignment_state' => 'current',
                'accepted_at' => '2026-01-01 00:00:00',
                'student_display_reference' => 'DZN-STU-1',
                'enrolment_reference' => 'ENR-' . $enrolmentId,
                'lifecycle_state' => 'current',
                'assigned_teacher_display_reference' => 'DZN-TCH-1',
                'schedule_summary' => array('frequency_per_week' => 1, 'timezone' => 'Asia/Tehran'),
            );
        }
        public function pageForSubject($subject, ?string $cursor, int $limit): array { return array(); }
    }

    final class PortalDbFailureFakeSchedulePort implements \Delnavazan\Platform\Portals\CanonicalLessonSchedulePortalReadPort {
        public function forSubject($subject, int $lessonId): array { return array(); }
        public function pageForSubject($subject, ?string $cursor, int $limit): array { return array(); }
    }
    final class PortalDbFailureFakeDeliveryPort implements \Delnavazan\Platform\Portals\CanonicalLessonDeliveryPortalReadPort {
        public function summaryForSubject($subject, int $lessonId): array { return array(); }
    }
    final class PortalDbFailureFakeAttendancePort implements \Delnavazan\Platform\Portals\CanonicalAttendancePortalReadPort {
        public function summaryForSubject($subject, int $lessonId, int $scheduleVersionId): array { return array(); }
        public function assertCapabilityClaimAdmissible(\Delnavazan\Platform\Portals\PublicCapabilityReadSubject $subject): void {}
        public function submitCapabilityClaim(\Delnavazan\Platform\Portals\PublicCapabilityReadSubject $subject, string $redemptionReference): array { return array(); }
    }

    $failures = 0;
    function check_portal_db_failure(bool $condition, string $message): void {
        global $failures;
        if ($condition) { echo 'PASS ' . $message . "\n"; return; }
        $failures++;
        fwrite(STDERR, 'FAIL ' . $message . "\n");
    }

    \Delnavazan\Platform\Portals\PortalOwnerPorts::configureReadPorts(
        new PortalDbFailureFakeAssignmentPort(),
        new PortalDbFailureFakeSchedulePort(),
        new PortalDbFailureFakeDeliveryPort(),
        new PortalDbFailureFakeAttendancePort()
    );

    /** Runs the private per-row composition of the real service. */
    function portal_teacher_assignments(\Delnavazan\Platform\Portals\PortalAuthenticatedReadService $service): array {
        $method = new \ReflectionMethod($service, 'teacherAssignments');
        $method->setAccessible(true);
        return $method->invoke($service, 9, array('id' => 9, 'kind' => 'teacher'));
    }

    function portal_skips(): array {
        return array_values(array_filter($GLOBALS['portal_db_failure_events'], static fn(array $event): bool => $event['hook'] === 'dzn_portal_assignment_skipped'));
    }

    // 1. A failed projection SELECT must not look like a row-level refusal.
    global $wpdb;
    $wpdb = new PortalDbFailureFakeDB();
    $GLOBALS['portal_db_failure_events'] = array();
    $GLOBALS['portal_db_failure_denials'] = 0;
    PortalDbFailureFakeAssignmentPort::$mode = 'db_failure';
    PortalDbFailureFakeAssignmentPort::$target = 2;
    PortalDbFailureFakeAssignmentPort::$seen = array();
    $service = new \Delnavazan\Platform\Portals\PortalAuthenticatedReadService(new \Delnavazan\Platform\Portals\PortalPrincipalResolver());
    $thrown = null;
    try { portal_teacher_assignments($service); } catch (\Throwable $error) { $thrown = $error; }
    check_portal_db_failure($thrown instanceof \Delnavazan\Platform\Portals\PortalReadFailure, 'failed projection SELECT surfaces as PortalReadFailure after the audit clears last_error');
    check_portal_db_failure($thrown !== null && $thrown->getMessage() === 'portal_upstream_aggregate_invalid', 'failure carries only the controlled code, never SQL or a database message');
    check_portal_db_failure($thrown !== null && !str_contains($thrown->getMessage(), 'Synthetic'), 'no synthetic database text leaks through the failure');
    check_portal_db_failure(portal_skips() === array(), 'a database failure is never normalised into a skipped assignment');
    check_portal_db_failure(PortalDbFailureFakeAssignmentPort::$seen === array(1, 2), 'rows before the failure were re-proven and the failure stopped the read');

    // 2. An ordinary projection refusal still skips exactly one row and keeps healthy rows.
    $wpdb = new PortalDbFailureFakeDB();
    $GLOBALS['portal_db_failure_events'] = array();
    $GLOBALS['portal_db_failure_denials'] = 0;
    PortalDbFailureFakeAssignmentPort::$mode = 'refusal';
    PortalDbFailureFakeAssignmentPort::$target = 2;
    PortalDbFailureFakeAssignmentPort::$seen = array();
    $service = new \Delnavazan\Platform\Portals\PortalAuthenticatedReadService(new \Delnavazan\Platform\Portals\PortalPrincipalResolver());
    $rows = portal_teacher_assignments($service);
    check_portal_db_failure(array_column($rows, 'enrolment_uid') === array('ENR-1', 'ENR-3'), 'one refused assignment is skipped and healthy assignments remain visible');
    check_portal_db_failure(PortalDbFailureFakeAssignmentPort::$seen === array(1, 2, 3), 'every candidate assignment is still re-proven');
    $skips = portal_skips();
    check_portal_db_failure(count($skips) === 1, 'exactly one assignment skip event is recorded');
    $payload = $skips[0]['payload'] ?? array();
    check_portal_db_failure((int) ($payload['enrolment_id'] ?? 0) === 2 && ($payload['kind'] ?? '') === 'assignment' && ($payload['severity'] ?? '') === 'warning', 'the skip event names the refused enrolment with correlation fields only');
    check_portal_db_failure(!str_contains(json_encode($payload), 'portal_upstream_aggregate_invalid') && !str_contains(json_encode($payload), 'Synthetic'), 'the skip event carries no refusal reason, SQL or message');
    check_portal_db_failure($GLOBALS['portal_db_failure_denials'] > 0, 'the genuine refusal is still audited as a denial');


    // 3. A failure inside a multi-query validator is captured before the next query clears it.
    $wpdb = new PortalDbFailureValidatorFakeDB();
    $GLOBALS['portal_db_failure_events'] = array();
    $thrown = null;
    try {
        \Delnavazan\Platform\Core\Application\CanonicalLessonScheduleValidator::validForLesson(7);
    } catch (\Throwable $error) {
        $thrown = $error;
    }
    check_portal_db_failure($thrown instanceof \Delnavazan\Platform\Portals\PortalReadFailure, 'a failed versions SELECT inside the schedule validator surfaces as PortalReadFailure');
    check_portal_db_failure($thrown !== null && $thrown->getMessage() === 'portal_upstream_aggregate_invalid', 'the validator failure carries only the controlled code');
    check_portal_db_failure($thrown !== null && !str_contains($thrown->getMessage(), 'Synthetic'), 'the validator failure leaks no SQL or database text');
    check_portal_db_failure($wpdb->versionReads === 1 && $wpdb->eventReads === 0, 'the failed read is captured before the later events SELECT can clear last_error');
    check_portal_db_failure(portal_skips() === array(), 'a validator database failure is never normalised into a skipped lesson');


    // 4. A failed assent-snapshot SELECT inside assignment history is not a clean initial_source refusal.
    $assignment = (object) array(
        'id' => 1, 'enrolment_id' => 1, 'assignment_sequence' => 1, 'uid' => '01ZZZZZZZZZZZZZZZZZZZZZZZZ',
        'assigned_at' => '2026-12-12 10:00:00', 'assigned_by' => 1, 'created_at' => '2026-12-12 10:00:00', 'created_by' => 1,
        'state' => 'assigned', 'applicable_slot' => 1, 'terminated_at' => null, 'terminated_by' => null,
        'assignment_origin' => 'initial_final_arrangement', 'predecessor_assignment_id' => null,
        'source_accepted_service_arrangement_id' => 11,
    );
    $wpdb = new PortalDbFailureRepositoryFakeDB();
    $GLOBALS['portal_db_failure_events'] = array();
    $thrown = null; $valid = null; $failure = null;
    try { $valid = \Delnavazan\Platform\Core\Application\TeacherAssignmentAssessment::validHistory(new \Delnavazan\Platform\Core\Infrastructure\Repository\TeacherAssignmentRepository(), 1, array($assignment), $failure); }
    catch (\Throwable $error) { $thrown = $error; }
    check_portal_db_failure($thrown instanceof \Delnavazan\Platform\Portals\PortalReadFailure, 'a failed assent-snapshot SELECT inside assignment history surfaces as PortalReadFailure');
    check_portal_db_failure($thrown !== null && $thrown->getMessage() === 'portal_upstream_aggregate_invalid' && !str_contains($thrown->getMessage(), 'Synthetic'), 'the assignment-history failure carries only the controlled code');
    check_portal_db_failure($wpdb->snapshotReads === 1 && $wpdb->assentReads === 0, 'the failed snapshot read is captured before the assent SELECT can clear last_error');
    check_portal_db_failure(portal_skips() === array(), 'a failed assignment-history read is never normalised into a row skip');

    // 5. The same history with a snapshot row genuinely absent is a clean refusal, not a database failure.
    $wpdb = new PortalDbFailureRepositoryFakeDB(); $wpdb->mode = 'snapshot_missing';
    $thrown = null; $valid = null; $failure = null;
    try { $valid = \Delnavazan\Platform\Core\Application\TeacherAssignmentAssessment::validHistory(new \Delnavazan\Platform\Core\Infrastructure\Repository\TeacherAssignmentRepository(), 1, array($assignment), $failure); }
    catch (\Throwable $error) { $thrown = $error; }
    check_portal_db_failure($thrown === null && $valid === false && $failure === 'initial_source', 'a clean missing snapshot row stays a normal initial_source refusal');
    check_portal_db_failure($wpdb->snapshotReads === 1 && $wpdb->assentReads === 1, 'a clean missing row still lets the later assent read run');

    // 6. A failed replacement-allowance SELECT is not a successful zero allocation.
    $wpdb = new PortalDbFailureRepositoryFakeDB(); $wpdb->mode = 'allowance_fail';
    $thrown = null;
    try { (new \Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository())->termReplacementAllocation(5); }
    catch (\Throwable $error) { $thrown = $error; }
    check_portal_db_failure($thrown instanceof \Delnavazan\Platform\Portals\PortalReadFailure, 'a failed replacement-allowance SELECT surfaces as PortalReadFailure');
    check_portal_db_failure($thrown !== null && $thrown->getMessage() === 'portal_upstream_aggregate_invalid' && !str_contains($thrown->getMessage(), 'Synthetic'), 'the allowance failure carries only the controlled code');
    check_portal_db_failure($wpdb->allowanceReads === 1 && $wpdb->laterReads === 0, 'the failed allowance read is captured before the later reads can clear last_error');

    // 7. A genuinely absent Term is still the legitimate zero allowance.
    $wpdb = new PortalDbFailureRepositoryFakeDB(); $wpdb->mode = 'allowance_missing';
    $allocation = (new \Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository())->termReplacementAllocation(5);
    check_portal_db_failure(is_array($allocation) && (int) $allocation['allowance'] === 0 && (int) $allocation['available'] === 0, 'a clean missing Term still returns the legitimate zero allocation');
    check_portal_db_failure($wpdb->allowanceReads === 1 && $wpdb->laterReads > 0, 'a clean missing allowance row still lets the later reads run');

    /** A failed replacement-authorisation SELECT inside valid() must not become a lesson refusal. */
    final class PortalDbFailureAuthorityFakeDB {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public string $mode = 'authorisation_fail';
        public int $authorisationReads = 0;
        public function prepare($sql, ...$args): string { return $args === array() ? $sql : vsprintf($sql, $args); }
        public function get_row($sql) {
            $this->last_error = '';
            if (str_contains($sql, 'wp_dzn_lessons WHERE id=5')) return (object) array('id' => 5, 'record_model' => 'canonical_term_lesson_v1', 'lifecycle_state' => 'completed', 'enrolment_id' => 1, 'term_id' => 2, 'teacher_assignment_id' => 6, 'teacher_id' => 4, 'canonical_sequence' => 1, 'lesson_type' => 'standard', 'student_id' => 1, 'course_id' => 10);
            if (str_contains($sql, 'wp_dzn_terms WHERE id=2')) return (object) array('id' => 2, 'record_model' => 'canonical_enrolment_term_v1', 'enrolment_id' => 1);
            if (str_contains($sql, 'wp_dzn_enrolments WHERE id=1')) return (object) array('id' => 1, 'record_model' => 'canonical_student_course_v1', 'student_id' => 1, 'course_id' => 10);
            if (str_contains($sql, 'wp_dzn_teacher_assignments WHERE id=3')) return (object) array('id' => 3, 'enrolment_id' => 1, 'teacher_id' => 4);
            if (str_contains($sql, 'wp_dzn_teacher_assignments WHERE id=6')) return (object) array('id' => 6, 'enrolment_id' => 1, 'teacher_id' => 4);
            return null;
        }
        public function get_results($sql, $output = null): array {
            $this->last_error = '';
            if (str_contains($sql, 'wp_dzn_canonical_lesson_lifecycle_events WHERE lesson_id=5')) return array(
                (object) array('event_sequence' => 1, 'from_state' => null, 'to_state' => 'authorised'),
                (object) array('event_sequence' => 2, 'from_state' => 'authorised', 'to_state' => 'completed'),
            );
            return array();
        }
        public function get_var($sql) {
            if (str_contains($sql, 'wp_dzn_lesson_reschedule_proposals')) {
                $this->authorisationReads++;
                if ($this->mode === 'authorisation_fail') { $this->last_error = 'Synthetic authorisation failure: SELECT COUNT(*) FROM wp_dzn_lesson_reschedule_proposals'; return null; }
                $this->last_error = '';
                return 1;
            }
            $this->last_error = '';
            return null;
        }
        public function get_col($sql): array { $this->last_error = ''; return array(); }
        public function insert($table, $data) { return 1; }
    }

    // 8. A failed replacement-authorisation SELECT inside valid() is not a lesson-level refusal.
    $replacementLesson = (object) array(
        'id' => 7, 'record_model' => 'canonical_term_lesson_v1', 'status' => 'canonical',
        'lifecycle_state' => 'authorised', 'enrolment_id' => 1, 'term_id' => 2,
        'teacher_assignment_id' => 3, 'teacher_id' => 4, 'canonical_sequence' => 1,
        'lesson_type' => 'replacement', 'canonical_replacement_origin_lesson_id' => 5,
        'archived_at' => null, 'replacement_for_lesson_id' => null,
        'student_id' => 1, 'course_id' => 10,
    );
    $replacementEvents = array((object) array('event_sequence' => 1, 'from_state' => null, 'to_state' => 'authorised'));

    $wpdb = new PortalDbFailureAuthorityFakeDB(); $wpdb->mode = 'authorisation_fail';
    $thrown = null; $valid = null;
    try { $valid = \Delnavazan\Platform\Core\Application\CanonicalLessonAuthorityValidator::valid($replacementLesson, $replacementEvents, new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonAuthorityRepository()); }
    catch (\Throwable $error) { $thrown = $error; }
    check_portal_db_failure($thrown instanceof \Delnavazan\Platform\Portals\PortalReadFailure, 'a failed replacement-authorisation SELECT inside valid() surfaces as PortalReadFailure');
    check_portal_db_failure($wpdb->authorisationReads === 1, 'the replacement-authorisation read is reached before the failure surfaces');

    // 9. The same replacement lesson with the authorisation genuinely accepted stays a clean valid result.
    $wpdb = new PortalDbFailureAuthorityFakeDB(); $wpdb->mode = 'authorisation_clean';
    $thrown = null; $valid = null;
    try { $valid = \Delnavazan\Platform\Core\Application\CanonicalLessonAuthorityValidator::valid($replacementLesson, $replacementEvents, new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonAuthorityRepository()); }
    catch (\Throwable $error) { $thrown = $error; }
    check_portal_db_failure($thrown === null && $valid === true, 'a clean accepted authorisation still validates the replacement lesson');
    check_portal_db_failure($wpdb->authorisationReads === 1, 'the replacement-authorisation read runs once on the clean path');

    if ($failures > 0) { fwrite(STDERR, 'Portal read database failure unit FAILED (' . $failures . ')' . "\n"); exit(1); }
    echo "Portal read database failure unit PASS\n";
}
