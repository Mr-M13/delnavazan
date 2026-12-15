<?php
/**
 * Pure unit harness for the Phase 5 shared record diagnostics.
 *
 * No database, WordPress or network is used. It proves the Term #7 fixture distinguishes the
 * failed attempt, retry blocker, verified cleanup and verified recovery; that recovery is never
 * inferred from cleanup or from a claim alone; that Class historical schedule evidence keeps its
 * own values; that source failure and permission are explicit; that the Markdown report and
 * signed context behave; and that audit details are redacted.
 */
$root = dirname(__DIR__);
require_once $root . '/src/Core/Application/Diagnostics/RecordDiagnosticsReadService.php';
require_once $root . '/src/Core/Application/Diagnostics/RecordDiagnosticsContext.php';
require_once $root . '/src/Core/Application/Diagnostics/RecordDiagnosticsRedaction.php';
require_once $root . '/src/Core/Application/Diagnostics/TermDiagnosticsAssessor.php';
require_once $root . '/src/Core/Application/Diagnostics/ClassDiagnosticsAssessor.php';
require_once $root . '/src/Core/Application/Diagnostics/RecordDiagnosticsReport.php';
require_once $root . '/src/Core/Application/Diagnostics/RecordAuditTimelineReadService.php';

use Delnavazan\Platform\Core\Application\Diagnostics\ClassDiagnosticsAssessor;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordAuditTimelineReadService;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsContext;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsReadService;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsRedaction;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsReport;
use Delnavazan\Platform\Core\Application\Diagnostics\TermDiagnosticsAssessor;

final class RecordDiagnosticsUnitWpdb {
    public string $prefix = 'wp_';
    public string $users = 'wp_users';
    public string $last_error = '';
    /** @param list<array<string,mixed>> $rows */
    public function __construct(private array $rows) {}
    public function prepare(string $query, ...$args): string { return $query; }
    public function get_var(string $query): int { $this->last_error = ''; return count($this->rows); }
    public function get_results(string $query): array { $this->last_error = ''; return array_map(static fn(array $row): object => (object) $row, $this->rows); }
}

$require = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$fixture = require $root . '/tests/fixtures/term-7-diagnostics.php';
$now = '2026-12-14 09:00:00';

$assessTerm = static function (array $input) use ($now): array {
    return (new TermDiagnosticsAssessor())->assess($input + array(
        'capacity_permitted' => true,
        'funding_permitted' => true,
        'now' => $now,
    ));
};
$finding = static function (array $report, string $code): ?array {
    foreach ((array) ($report['findings'] ?? array()) as $finding) if ((string) ($finding['code'] ?? '') === $code) return $finding;
    return null;
};
$expectedRow = static function (array $report, string $needle): ?array {
    foreach ((array) ($report['expected_actual'] ?? array()) as $row) if (str_contains((string) ($row['field'] ?? ''), $needle)) return $row;
    return null;
};

// ---------------------------------------------------------------------------
// 1. The Term #7 acceptance fixture.
// ---------------------------------------------------------------------------
$input = array(
    'term' => $fixture['term'],
    'enrolment' => $fixture['enrolment'],
    'lessons' => $fixture['lessons'],
    'schedule_versions' => $fixture['schedule_versions'],
    'schedule_events' => $fixture['schedule_events'],
    'term_events' => $fixture['term_events'],
    'capacity_claim' => $fixture['capacity_claim'],
    'capacity_intervals' => $fixture['capacity_intervals'],
    'funding' => $fixture['funding'],
    'audit' => $fixture['audit_events'],
);
$report = $assessTerm($input);
$require($report['identity']['reference'] === 'DZN-TRM-7', 'The fixture must open the exact Term #7 record');
$require($report['state']['lessons']['total'] === 4, 'The fixture must hold four lesson records');
$require($report['state']['lessons']['scheduled'] === 1, 'Only one lesson may have an applicable schedule version');
$require($report['state']['lessons']['unscheduled'] === 3, 'The other three lessons must remain unscheduled');
$require($report['state']['schedule']['pointer_set'] === 0, 'The canonical current-version pointer must be unset');
$require($report['state']['schedule']['pointer_expected_null'] === 4, 'All four canonical lessons must expose the unset pointer as the expected shape');
$pointerFinding = $finding($report, 'canonical_pointer_expected_null');
$require($pointerFinding !== null && $pointerFinding['status'] === 'confirmed', 'The unset pointer must be a confirmed expected shape');
$require(str_contains($pointerFinding['detail'], 'required canonical shape') && str_contains($pointerFinding['detail'], 'not a missing schedule'), 'The report must not call the unset pointer a missing schedule');
$require(str_contains($pointerFinding['detail'], '7101'), 'The report must name the existing schedule version despite the unset pointer');
$identityFinding = $finding($report, 'term_identity');
$require($identityFinding !== null && $identityFinding['status'] === 'confirmed', 'The Term identity must be confirmed');

$require($report['state']['capacity']['mismatch_count'] === 1, 'Exactly one protected interval must be out of recurring order');
$mismatch = $report['state']['capacity']['mismatches'][0];
$require((int) $mismatch['expected_session'] === 2, 'The wrong protected interval must be session 2');
$require((int) $mismatch['occupies_session'] === 4, 'Session 2 must occupy the session-4 recurring date');
$intervalFinding = $finding($report, 'protected_interval_session_mismatch');
$require($intervalFinding !== null && $intervalFinding['status'] === 'confirmed', 'The interval mismatch must be confirmed by interval and recurrence evidence');

$require($report['attempts']['failed'] === true, 'The failed activation attempt must be recorded');
$require($report['attempts']['retry_blocked'] === true, 'The retry blocker must be separate from the original failure');
$require($report['attempts']['cleanup_verified'] === true, 'The verified cleanup must be recorded');
$require($report['attempts']['recovery_verified'] === false, 'No recovery evidence exists, so recovery must not be verified');
$require($report['attempts']['activation_session_mismatch'] === true, 'The requested session and selected sequence must be compared');
$require((int) $report['attempts']['requested_session'] === 2, 'The attempt must name the requested session 2');
$require((int) $report['attempts']['selected_sequence'] === 4, 'The attempt must name the selected canonical sequence 4');
$require($report['recurring_claim'] === array('matched' => 12, 'expected' => 12), 'The all-12-dates-matched claim must be read');
$claimFinding = $finding($report, 'recurring_dates_claim_contradicted');
$require($claimFinding !== null && $claimFinding['status'] === 'confirmed', 'The all-dates-matched claim must be contradicted by one applied schedule version');
$cleanupFinding = $finding($report, 'cleanup_verified');
$require($cleanupFinding !== null && str_contains($cleanupFinding['detail'], 'Cleanup is not recovery'), 'Cleanup must be labelled as separate from recovery');
$recoveryFinding = $finding($report, 'recovery_not_inferred');
$require($recoveryFinding !== null && $recoveryFinding['status'] === 'unknown', 'Recovery must remain unknown when only cleanup is verified');
$inferred = $finding($report, 'activation_selected_wrong_sequence');
$require($inferred !== null && $inferred['status'] === 'inferred', 'The selected-sequence mismatch must be inferred, not claimed as a transaction-body fact');
$require(str_contains($inferred['detail'], 'inferred'), 'The inferred finding must say that the internal cause is inferred');

$allStatuses = array();
foreach ($report['findings'] as $row) $allStatuses[(string) $row['status']] = true;
foreach (array('confirmed', 'inferred', 'unknown') as $status) $require(isset($allStatuses[$status]), 'Every report must carry the ' . $status . ' status vocabulary');
$summary = $report['findings_summary'];
$require($summary['confirmed'] > 0 && $summary['inferred'] > 0 && $summary['unknown'] > 0, 'The finding summary must count all three states');

$requested = $expectedRow($report, 'Activation requested session');
$require($requested !== null && $requested['state'] === 'mismatch' && $requested['historical'] === true, 'The requested-session row must be a historical mismatch');
$require(str_contains($requested['expected'], 'Session 2') && str_contains($requested['actual'], 'sequence 4'), 'The expected/actual row must keep the historical session 2 against sequence 4');
$intervalRow = $expectedRow($report, 'Protected interval for session 2');
$require($intervalRow !== null && $intervalRow['state'] === 'mismatch' && $intervalRow['historical'] === true, 'The protected interval row must keep the historical wrong value');
$claimRow = $expectedRow($report, 'All 12 recurring dates matched');
$require($claimRow !== null && $claimRow['state'] === 'contradicted', 'The all-dates claim row must be contradicted, not rewritten to today');
$require($report['state']['closure_blockers'] !== array(), 'The open authorised lessons and protected capacity must produce closure blockers');

// ---------------------------------------------------------------------------
// 2. Recovery is verified only by evidence and state, never by cleanup or a claim.
// ---------------------------------------------------------------------------
$recovered = $fixture;
$recovered['lessons'] = array();
$recovered['schedule_versions'] = array();
$recovered['capacity_intervals'] = array();
$weekly = array('2026-11-03', '2026-11-10', '2026-11-17', '2026-11-24', '2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22', '2026-12-29', '2027-01-05', '2027-01-12', '2027-01-19');
for ($session = 1; $session <= 12; $session++) {
    $lessonId = 700 + $session;
    $lesson = $fixture['lessons'][0];
    $lesson['id'] = $lessonId;
    $lesson['uid'] = 'LES' . str_pad((string) $lessonId, 23, '0');
    $lesson['canonical_sequence'] = $session;
    $recovered['lessons'][] = $lesson;
    $version = $fixture['schedule_versions'][0];
    $version['id'] = 7100 + $session;
    $version['uid'] = 'SCH' . str_pad((string) (7100 + $session), 23, '0');
    $version['lesson_id'] = $lessonId;
    $version['starts_at_utc'] = $weekly[$session - 1] . ' 10:00:00';
    $version['ends_at_utc'] = $weekly[$session - 1] . ' 10:45:00';
    $version['occupied_ends_at_utc'] = $weekly[$session - 1] . ' 11:00:00';
    $version['local_wall_date'] = $weekly[$session - 1];
    $recovered['schedule_versions'][] = $version;
    $interval = $fixture['capacity_intervals'][0];
    $interval['id'] = 80 + $session;
    $interval['expected_session'] = $session;
    $interval['interval_sequence'] = $session;
    $interval['starts_at_utc'] = $weekly[$session - 1] . ' 10:00:00';
    $interval['ends_at_utc'] = $weekly[$session - 1] . ' 10:45:00';
    $interval['occupied_ends_at_utc'] = $weekly[$session - 1] . ' 11:00:00';
    $interval['local_wall_date'] = $weekly[$session - 1];
    $recovered['capacity_intervals'][] = $interval;
}
$recovered['audit_events'][] = array(
    'id' => 9010, 'aggregate_type' => 'term', 'aggregate_id' => 7, 'event' => 'term_recovery_verified',
    'event_label' => 'Term recovery verified', 'actor_type' => 'administrator', 'actor_id' => 1,
    'actor' => 'Administrator', 'reason' => '', 'occurred_at' => '2026-10-30 09:00:00', 'attempt_state' => 'verified',
    'detail' => array('verified' => 1),
);
$recoveredReport = $assessTerm(array(
    'term' => $recovered['term'], 'enrolment' => $recovered['enrolment'], 'lessons' => $recovered['lessons'],
    'schedule_versions' => $recovered['schedule_versions'], 'term_events' => $recovered['term_events'],
    'capacity_claim' => $recovered['capacity_claim'], 'capacity_intervals' => $recovered['capacity_intervals'],
    'funding' => $recovered['funding'], 'audit' => $recovered['audit_events'],
));
$require($recoveredReport['attempts']['recovery_verified'] === true, 'Recovery must be verified when evidence and current state both prove it');
$require($recoveredReport['state']['lessons']['scheduled'] === 12, 'Recovery state must show twelve applicable schedule versions');
$require($recoveredReport['state']['capacity']['mismatch_count'] === 0, 'Recovery state must have intervals in recurring order');
$require($finding($recoveredReport, 'recovery_verified') !== null, 'A proven recovery must produce a confirmed recovery finding');

$claimOnly = $fixture;
$claimOnly['audit_events'][] = array(
    'id' => 9011, 'aggregate_type' => 'term', 'aggregate_id' => 7, 'event' => 'term_recovery_verified',
    'event_label' => 'Term recovery claimed', 'actor_type' => 'administrator', 'actor_id' => 1,
    'actor' => 'Administrator', 'reason' => '', 'occurred_at' => '2026-10-30 09:00:00', 'attempt_state' => 'verified',
    'detail' => array('verified' => 1),
);
$claimOnlyReport = $assessTerm(array(
    'term' => $claimOnly['term'], 'enrolment' => $claimOnly['enrolment'], 'lessons' => $claimOnly['lessons'],
    'schedule_versions' => $claimOnly['schedule_versions'], 'term_events' => $claimOnly['term_events'],
    'capacity_claim' => $claimOnly['capacity_claim'], 'capacity_intervals' => $claimOnly['capacity_intervals'],
    'funding' => $claimOnly['funding'], 'audit' => $claimOnly['audit_events'],
));
$require($claimOnlyReport['attempts']['recovery_verified'] === false, 'A recovery claim without current state must not verify recovery');
$require($finding($claimOnlyReport, 'recovery_claim_unproven') !== null, 'An unproven recovery claim must be labelled unknown');

// A failed source is unavailable, never a false empty/healthy Term.
$failedLessons = $input;
$failedLessons['lessons_available'] = false;
$failedLessons['lessons'] = array();
$failedLessons['schedule_versions_available'] = false;
$failedLessons['schedule_versions'] = array();
$failedLessonsReport = $assessTerm($failedLessons);
$require(($finding($failedLessonsReport, 'lessons_unavailable')['status'] ?? '') === 'unknown', 'A failed lesson source must be unknown');
$require(($finding($failedLessonsReport, 'term_lesson_allocation')['status'] ?? '') === '', 'A failed lesson source must not produce a confirmed allocation mismatch');

$failedSchedule = $input;
$failedSchedule['schedule_versions_available'] = false;
$failedSchedule['schedule_versions'] = array();
$failedScheduleReport = $assessTerm($failedSchedule);
$require(($finding($failedScheduleReport, 'schedule_versions_unavailable')['status'] ?? '') === 'unknown', 'A failed schedule-version source must be unknown');
$require(($finding($failedScheduleReport, 'recurring_dates_claim_contradicted')['status'] ?? '') === '', 'A failed schedule source must not create a false claim contradiction');
$require(($finding($failedScheduleReport, 'recurring_dates_claim_unverifiable')['status'] ?? '') === 'unknown', 'A claim without schedule evidence must be unverifiable');
$require(($expectedRow($failedScheduleReport, 'Scheduled occurrences')['state'] ?? '') === 'unavailable', 'A failed schedule source must mark expected/actual unavailable');
$require(($failedScheduleReport['state']['schedule']['source_available'] ?? true) === false, 'The schedule state must carry its source availability');

$legacyTermInput = $input;
$legacyTermInput['term']['record_model'] = 'legacy_phase1';
$legacyTermInput['term']['status'] = 'active';
$legacyTermInput['term']['lifecycle_state'] = null;
$legacyTermInput['term']['applicable_slot'] = null;
$legacyTermInput['lessons'] = array();
$legacyTermInput['schedule_versions'] = array();
$legacyTermReport = $assessTerm($legacyTermInput);
$require(($finding($legacyTermReport, 'term_legacy')['status'] ?? '') === 'confirmed', 'A legacy Term must be labelled as legacy');
$require(($finding($legacyTermReport, 'canonical_pointer_expected_null')['status'] ?? '') === '', 'A legacy Term with no canonical lessons must not claim a canonical pointer shape');

// ---------------------------------------------------------------------------
// 3. Class evidence: canonical pointer and historical versions.
// ---------------------------------------------------------------------------
$classFixture = array(
    'lesson' => array(
        'id' => 501, 'uid' => 'LES5010000000000000000000', 'reference_code' => 'DZN-LSN-501',
        'student_id' => 71, 'teacher_id' => 72, 'course_id' => 73, 'enrolment_id' => 70, 'term_id' => 7,
        'lesson_type' => 'standard', 'status' => 'canonical', 'record_model' => 'canonical_term_lesson_v1',
        'lifecycle_state' => 'authorised', 'canonical_sequence' => 5, 'current_schedule_version_id' => null,
        'teacher_assignment_id' => 74, 'created_at' => '2026-10-21 09:00:00', 'updated_at' => '2026-10-21 09:00:00',
    ),
    'enrolment' => $fixture['enrolment'],
    'term' => $fixture['term'],
    'assignment' => $fixture['assignment'],
    'student' => $fixture['student'],
    'teacher' => $fixture['teacher'],
    'course' => $fixture['course'],
    'schedule_versions' => array(
        array('id' => 5501, 'lesson_id' => 501, 'version_number' => 1, 'applicable_slot' => 0, 'superseded_at' => '2026-10-02 09:00:00', 'starts_at_utc' => '2026-10-01 10:00:00', 'ends_at_utc' => '2026-10-01 10:45:00', 'duration_minutes' => 45),
        array('id' => 5502, 'lesson_id' => 501, 'version_number' => 2, 'applicable_slot' => 1, 'superseded_at' => null, 'starts_at_utc' => '2026-10-08 10:00:00', 'ends_at_utc' => '2026-10-08 10:45:00', 'duration_minutes' => 45),
    ),
    'schedule_events' => array(),
    'legacy_versions' => array(),
    'meet' => array(),
    'calendar' => array(),
    'audit' => array(),
    'schedule_integrity' => 'valid',
    'delivery' => array('available' => true, 'outcome' => 'delivered', 'attendance_verified' => true, 'completion_basis' => 'verified'),
    'delivery_permitted' => true,
    'delivery_loaded' => true,
    'attendance' => array('case_required' => false, 'integrity_conflict' => false, 'case_state' => 'confirmed', 'evidence_count' => 1, 'claim_count' => 0),
    'attendance_permitted' => true,
    'attendance_loaded' => true,
    'notifications' => array('available' => true, 'summary' => array('sent' => 1), 'rows' => array()),
    'notifications_permitted' => true,
    'notifications_loaded' => true,
);
$classReport = (new ClassDiagnosticsAssessor())->assess($classFixture);
$require($classReport['identity']['title'] === 'Class 5 · DZN-LSN-501', 'The class identity must use the exact record');
$require($classReport['state']['schedule']['scheduled'] === true && $classReport['state']['schedule']['applicable_version_id'] === 5502, 'The applicable version must be the current one');
$require(str_contains((string) $finding($classReport, 'canonical_pointer_expected_null')['detail'], 'required canonical shape'), 'The canonical unset pointer must be labelled expected');
$historical = null;
$current = null;
foreach ($classReport['expected_actual'] as $row) {
    if (str_contains((string) $row['field'], 'version 1')) $historical = $row;
    if (str_contains((string) $row['field'], 'version 2')) $current = $row;
}
$require($historical !== null && $historical['historical'] === true, 'Version 1 must remain historical');
$require(str_contains($historical['actual'], '2026-10-01 10:00:00'), 'Historical version 1 must keep its own recorded time');
$require(str_contains($historical['actual'], '2026-10-01 10:45:00'), 'Historical version 1 must keep its own recorded end');
$require($current !== null && $current['historical'] === false && str_contains($current['actual'], '2026-10-08 10:00:00'), 'The current version must keep its own time and not replace historical evidence');
$require($finding($classReport, 'historical_schedule_versions') !== null, 'Historical versions must be named');

// Two applicable versions must be an explicit conflict, with the first-wins selector matching
// attendanceEvidence (never silently last-wins).
$twoApplicable = $classFixture;
$twoApplicable['schedule_versions'] = array(
    array('id' => 5511, 'lesson_id' => 501, 'version_number' => 1, 'applicable_slot' => 1, 'superseded_at' => null, 'starts_at_utc' => '2026-10-08 10:00:00', 'ends_at_utc' => '2026-10-08 10:45:00', 'duration_minutes' => 45),
    array('id' => 5512, 'lesson_id' => 501, 'version_number' => 2, 'applicable_slot' => 1, 'superseded_at' => null, 'starts_at_utc' => '2026-10-15 10:00:00', 'ends_at_utc' => '2026-10-15 10:45:00', 'duration_minutes' => 45),
);
$twoApplicable['schedule_integrity'] = 'conflict';
$twoApplicableReport = (new ClassDiagnosticsAssessor())->assess($twoApplicable);
$conflictFinding = $finding($twoApplicableReport, 'multiple_applicable_versions');
$require($conflictFinding !== null && $conflictFinding['status'] === 'confirmed' && $conflictFinding['severity'] === 'critical', 'Two applicable versions must produce a confirmed critical conflict finding');
$require((int) ($twoApplicableReport['state']['schedule']['applicable_count'] ?? 0) === 2, 'The applicable version count must be two');
$require((int) ($twoApplicableReport['state']['schedule']['applicable_version_id'] ?? 0) === 5511, 'The displayed applicable version must be the first (matching attendanceEvidence)');
$require(($twoApplicableReport['state']['schedule']['conflict'] ?? false) === true, 'The schedule state must flag the conflict');
$applicableRow = null;
foreach ($twoApplicableReport['expected_actual'] as $row) if (($row['field'] ?? '') === 'Applicable schedule versions') $applicableRow = $row;
$require($applicableRow !== null && $applicableRow['state'] === 'mismatch' && str_contains((string) $applicableRow['actual'], '2 applicable'), 'The expected/actual row must expose the multiple applicable versions');
$require(($finding($twoApplicableReport, 'class_schedule_state')['severity'] ?? '') === 'critical', 'The schedule state finding must be critical for conflicting applicable versions');

$noAttendance = $classFixture;
$noAttendance['attendance_permitted'] = false;
$noAttendance['attendance'] = null;
$noAttendanceReport = (new ClassDiagnosticsAssessor())->assess($noAttendance);
$permissionFinding = $finding($noAttendanceReport, 'attendance_permission');
$require($permissionFinding !== null && $permissionFinding['status'] === 'unknown', 'A missing attendance capability must be an unknown permission statement');
$require($finding($noAttendanceReport, 'attendance_case_not_recorded') === null, 'A missing capability must never become a false no-case result');

$notLoaded = $classFixture;
$notLoaded['delivery_loaded'] = false;
$notLoaded['delivery'] = null;
$notLoadedReport = (new ClassDiagnosticsAssessor())->assess($notLoaded);
$require($finding($notLoadedReport, 'delivery_unavailable') === null, 'A section that was not loaded must not be labelled unavailable');
$require($finding($notLoadedReport, 'delivery_outcome') === null, 'A section that was not loaded must not be reported as no outcome');

$failedSource = $classFixture;
$failedSource['delivery'] = null;
$failedSource['delivery_loaded'] = true;
$failedSourceReport = (new ClassDiagnosticsAssessor())->assess($failedSource);
$require(($finding($failedSourceReport, 'delivery_unavailable')['status'] ?? '') === 'unknown', 'A failed source must be unknown, never empty or healthy');

// A legacy Phase-1 class stays readable without a canonical claim.
$legacy = $classFixture;
$legacy['lesson']['record_model'] = 'legacy_phase1';
$legacy['lesson']['status'] = 'active';
$legacy['lesson']['lifecycle_state'] = null;
$legacy['lesson']['canonical_sequence'] = null;
$legacy['schedule_versions'] = array();
$legacy['schedule_events'] = array();
$legacy['legacy_versions'] = array(array('id' => 5601, 'lesson_id' => 501, 'version_number' => 1, 'superseded_at' => null, 'starts_at_utc' => '2026-10-08 10:00:00', 'ends_at_utc' => '2026-10-08 10:45:00', 'duration_minutes' => 45));
$legacy['schedule_integrity'] = 'not_applicable';
$legacy['delivery'] = array('legacy' => true);
$legacy['attendance'] = array('legacy' => true);
$legacyReport = (new ClassDiagnosticsAssessor())->assess($legacy);
$require($legacyReport['identity']['record_model'] === 'legacy_phase1', 'The legacy record model must stay readable');
$require($legacyReport['state']['schedule']['truth'] === 'legacy' && $legacyReport['state']['schedule']['scheduled'] === true, 'A legacy schedule must remain readable');
$require(($finding($legacyReport, 'legacy_pointer_state')['status'] ?? '') === 'confirmed', 'The legacy pointer state must be explicit');
$require(($finding($legacyReport, 'delivery_legacy')['status'] ?? '') === 'unknown', 'Canonical delivery must not be claimed for a legacy class');
$require(($finding($legacyReport, 'attendance_legacy')['status'] ?? '') === 'unknown', 'Canonical attendance must not be claimed for a legacy class');

// A failed Class schedule source must not become an unscheduled class.
$failedClass = $classFixture;
$failedClass['schedule_versions_available'] = false;
$failedClass['schedule_events_available'] = false;
$failedClass['schedule_versions'] = array();
$failedClass['schedule_events'] = array();
$failedClass['schedule_integrity'] = 'unavailable';
$failedClassReport = (new ClassDiagnosticsAssessor())->assess($failedClass);
$require(($finding($failedClassReport, 'schedule_truth_unavailable')['status'] ?? '') === 'unknown', 'A failed canonical schedule source must be unknown');
$require(($finding($failedClassReport, 'class_schedule_state')['status'] ?? '') === '', 'A failed schedule source must not claim the class is unscheduled');
$require(array_key_exists('scheduled', $failedClassReport['state']['schedule']) && $failedClassReport['state']['schedule']['scheduled'] === null, 'The schedule state must not be false when its source failed');


// ---------------------------------------------------------------------------
// 3b. Audit principal actors do not borrow a WP user name from the same numeric id.
// ---------------------------------------------------------------------------
$require(RecordAuditTimelineReadService::actorLabel('teacher', 'Wrong WP User', 'Synthetic Teacher', '') === 'Synthetic Teacher', 'A teacher actor must resolve the teacher name, never the WP user name');
$require(RecordAuditTimelineReadService::actorLabel('student', 'Wrong WP User', '', 'Synthetic Student') === 'Synthetic Student', 'A student actor must resolve the student name');
$require(RecordAuditTimelineReadService::actorLabel('student_reply', 'Wrong WP User', '', 'Synthetic Student') === 'Synthetic Student', 'A verified student reply must resolve the student name');
$require(RecordAuditTimelineReadService::actorLabel('administrator', 'Administrator', 'Other', 'Other') === 'Administrator', 'An administrator actor must resolve the WP user name');
$require(RecordAuditTimelineReadService::actorLabel('system', 'Wrong WP User', '', '') === 'System', 'A system actor must not borrow any user or principal name');
$previousWpdb = $GLOBALS['wpdb'] ?? null;
$GLOBALS['wpdb'] = new RecordDiagnosticsUnitWpdb(array(
    array('id' => 1, 'aggregate_type' => 'term', 'aggregate_id' => 7, 'event_type' => 'term_teacher_event', 'actor_type' => 'teacher', 'actor_id' => 72, 'reason_code' => '', 'safe_detail' => null, 'occurred_at' => '2026-12-14 09:01:00', 'wp_user_name' => 'Wrong WP User', 'teacher_name' => 'Synthetic Teacher', 'student_name' => ''),
    array('id' => 2, 'aggregate_type' => 'term', 'aggregate_id' => 7, 'event_type' => 'term_student_reply_event', 'actor_type' => 'student_reply', 'actor_id' => 71, 'reason_code' => '', 'safe_detail' => null, 'occurred_at' => '2026-12-14 09:02:00', 'wp_user_name' => 'Wrong WP User', 'teacher_name' => '', 'student_name' => 'Synthetic Student'),
    array('id' => 3, 'aggregate_type' => 'term', 'aggregate_id' => 7, 'event_type' => 'term_admin_event', 'actor_type' => 'administrator', 'actor_id' => 1, 'reason_code' => '', 'safe_detail' => null, 'occurred_at' => '2026-12-14 09:03:00', 'wp_user_name' => 'Administrator', 'teacher_name' => 'Other', 'student_name' => 'Other'),
    array('id' => 4, 'aggregate_type' => 'term', 'aggregate_id' => 7, 'event_type' => 'term_system_event', 'actor_type' => 'system', 'actor_id' => null, 'reason_code' => '', 'safe_detail' => null, 'occurred_at' => '2026-12-14 09:04:00', 'wp_user_name' => 'Wrong WP User', 'teacher_name' => 'Other', 'student_name' => 'Other'),
));
$principalTimeline = (new RecordAuditTimelineReadService())->forAggregates(array('term' => array(7)), 1, 25);
$actorByEvent = array();
foreach ($principalTimeline['rows'] as $row) $actorByEvent[(string) $row['event']] = (string) $row['actor'];
$require(($actorByEvent['term_teacher_event'] ?? '') === 'Synthetic Teacher', 'A principal teacher actor must not be misattributed to a WP user display name');
$require(($actorByEvent['term_student_reply_event'] ?? '') === 'Synthetic Student', 'A principal student reply actor must resolve the student name');
$require(($actorByEvent['term_admin_event'] ?? '') === 'Administrator', 'An administrator actor must use the WP user name');
$require(($actorByEvent['term_system_event'] ?? '') === 'System', 'A system actor must remain System');
if ($previousWpdb === null) unset($GLOBALS['wpdb']); else $GLOBALS['wpdb'] = $previousWpdb;

// ---------------------------------------------------------------------------
// 4. Markdown report and redaction.
// ---------------------------------------------------------------------------
$report['timeline'] = array(array('occurred_at' => '2026-10-21 09:05:00', 'label' => 'Term activation failed', 'event' => 'term_activation_failed', 'state' => 'failed', 'source' => 'platform_audit_events', 'detail' => array('reason_code' => 'activation_session_mismatch')));
$report['related'] = array(array('kind' => 'student', 'label' => 'Student', 'value' => 'Synthetic Student', 'url' => 'admin.php?page=dzn-student&id=71', 'permitted' => true, 'reason' => ''));
$report['sources'] = array(array('key' => 'terms', 'label' => 'Term record', 'state' => 'available', 'records' => 1, 'read_at' => $now, 'data_as_of' => '2026-10-21 09:00:00', 'detail' => '1 row(s) read.'));
$report['read_at'] = $now;
$markdown = RecordDiagnosticsReport::markdown($report);
foreach (array('## Findings (Confirmed / Inferred / Unknown)', '## Current state and dependencies', '## Expected vs actual', '## Timeline', '## Related records', '## Source freshness and availability', 'Cleanup is not recovery', 'Recovery is not verified', 'Historical evidence, kept as recorded') as $needle) {
    $require(str_contains($markdown, $needle), 'The Markdown report must contain: ' . $needle);
}
$require(!str_contains($markdown, 'synthetic.student@dzn.invalid'), 'The report must not contain contact details');
$details = RecordDiagnosticsRedaction::auditDetail('{"email":"student@dzn.invalid","phone":"0400000000","amount":1200,"reason_code":"ok","payload":{"raw":"x"}}');
$require(!isset($details['email']) && !isset($details['phone']) && !isset($details['payload']), 'Audit redaction must strip contact values and payloads');
$require(($details['amount'] ?? '') === '1200' && ($details['reason_code'] ?? '') === 'ok', 'Audit redaction must keep counts, amounts and reason codes');

$issueRaw = "Term DZN-TRM-7 interval 2 on 2026-11-03 10:00, reason activation_session_mismatch. Contact analyst@example.test or +61 400 000 000. Authorization: Bearer abc.def.ghi token=supersecret https://example.test/x?token=secret123";
$issueClean = RecordDiagnosticsRedaction::issueDescription($issueRaw);
$require(str_contains($issueClean, 'DZN-TRM-7') && str_contains($issueClean, '2026-11-03 10:00') && str_contains($issueClean, 'activation_session_mismatch'), 'Issue redaction must keep record references, dates and reason codes');
$require(!str_contains($issueClean, 'analyst@example.test') && str_contains($issueClean, '[redacted email]'), 'Issue redaction must remove email addresses');
$require(!str_contains($issueClean, '400 000 000') && str_contains($issueClean, '[redacted number]'), 'Issue redaction must remove phone numbers');
$require(!str_contains($issueClean, 'abc.def.ghi') && !str_contains($issueClean, 'supersecret') && !str_contains($issueClean, 'secret123'), 'Issue redaction must remove bearer tokens, credential assignments and token-bearing links');
$require(strlen(RecordDiagnosticsRedaction::issueDescription(str_repeat('a', 2500))) <= 2000, 'The issue description must be bounded');
$issueMarkdown = RecordDiagnosticsReport::markdown($report, $issueRaw);
$require(str_contains($issueMarkdown, '## Issue description (operator-provided)'), 'The Markdown report must carry a dedicated issue description section');
$require(str_contains($issueMarkdown, '> Term DZN-TRM-7 interval 2') && str_contains($issueMarkdown, '[redacted email]'), 'The issue description in the Markdown report must be redacted');
$require(!str_contains($issueMarkdown, 'analyst@example.test') && !str_contains($issueMarkdown, 'supersecret'), 'The Markdown report must not contain the unredacted issue description');
$require(str_contains(RecordDiagnosticsReport::markdown($report, ''), 'No issue description was provided.'), 'An empty issue description must be explicit in the report section');
$require(RecordDiagnosticsReadService::latestEvidenceTimestamp(array('starts_at_utc' => '2099-01-01 00:00:00', 'expires_at' => '2099-01-01 00:00:00', 'rows' => array(array('evidence_at' => '2026-12-10 10:00:00', 'updated_at' => '2026-12-11 10:00:00')))) === '2026-12-11 10:00:00', 'Source data_as_of must include evidence_at and exclude future scheduled timestamps');
$conflictSource = RecordDiagnosticsReadService::conflictSource('canonical_lesson_delivery_outcomes', 'Delivery evidence', 'canonical_delivery_integrity_conflict', $now);
$require(($conflictSource['state'] ?? '') === 'conflict' && (int) ($conflictSource['records'] ?? -1) === 0 && str_contains((string) ($conflictSource['detail'] ?? ''), 'integrity gate refused'), 'An integrity-gate refusal must be a conflict state with zero healthy rows');

// ---------------------------------------------------------------------------
// 5. Signed record context.
// ---------------------------------------------------------------------------
$salt = 'unit-test-salt';
$token = RecordDiagnosticsContext::issue('term', 7, 'academy', 42, $salt, 1_000_000);
$require(RecordDiagnosticsContext::verify($token, 'term', 7, 42, $salt, 1_000_100) === 'academy', 'A valid signed context must verify the exact record and return target');
$require(RecordDiagnosticsContext::verify($token, 'term', 8, 42, $salt, 1_000_100) === null, 'A context must not open a different record id');
$require(RecordDiagnosticsContext::verify($token, 'lesson', 7, 42, $salt, 1_000_100) === null, 'A context must not change the record type');
$require(RecordDiagnosticsContext::verify($token, 'term', 7, 43, $salt, 1_000_100) === null, 'A context must not be usable by a different actor');
$require(RecordDiagnosticsContext::verify($token, 'term', 7, 42, $salt, 1_100_000) === null, 'An expired context must be refused');
$require(RecordDiagnosticsContext::normaliseReturn('lesson', 'term') === 'term', 'A return target must be normalised for the record type');
$require(RecordDiagnosticsContext::normaliseType('booking_request') === '', 'Phase 5 must not expose an out-of-scope record type');

echo "Record diagnostics unit passed\n";
