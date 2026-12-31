<?php
use Delnavazan\Platform\Core\Application\CanonicalAttendanceReviewQueueReadService;

$root = dirname(__DIR__);
require_once $root . '/src/Core/Infrastructure/Repository/CanonicalAttendanceRepository.php';
require_once $root . '/src/Core/Application/CanonicalAttendanceRule.php';
require_once $root . '/src/Core/Application/CanonicalAttendanceReviewQueueReadService.php';

$GLOBALS['wpdb'] = (object) array('prefix' => 'wp_');
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$service = new CanonicalAttendanceReviewQueueReadService(null, 'Asia/Tehran');

$base = array(
    'id' => 123, 'uid' => 'CASE123', 'state' => 'ready_for_review', 'case_version' => 2,
    'lesson_id' => 94, 'schedule_version_id' => 148, 'student_id' => 5, 'teacher_id' => 7,
    'enrolment_id' => 19, 'term_id' => 13, 'teacher_assignment_id' => 11,
    'occurrence_start_utc' => '2026-12-31 12:00:00', 'occurrence_end_utc' => '2026-12-31 12:30:00', 'window_end_utc' => '2026-12-31 13:00:00',
    'rule_version' => 'canonical_attendance_presence_v3',
    'joined_lesson_id' => 94, 'lesson_uid' => 'LESSON94', 'lesson_reference' => 'LESSON-94',
    'lesson_type' => 'standard', 'lesson_record_model' => 'canonical_term_lesson_v1', 'lesson_sequence' => 4,
    'lesson_state' => 'completed', 'lesson_archived_at' => null,
    'lesson_student_id' => 5, 'lesson_teacher_id' => 7, 'lesson_course_id' => 31,
    'lesson_enrolment_id' => 19, 'lesson_term_id' => 13, 'lesson_teacher_assignment_id' => 11,
    'joined_version_id' => 148, 'version_uid' => 'VER148', 'version_number' => 2,
    'version_starts_at_utc' => '2026-12-31 12:00:00', 'version_ends_at_utc' => '2026-12-31 12:30:00',
    'version_timezone' => 'UTC', 'version_applicable_slot' => 1, 'version_superseded_at' => null,
    'version_enrolment_id' => 19, 'version_term_id' => 13, 'version_teacher_id' => 7, 'version_teacher_assignment_id' => 11,
    'joined_student_id' => 5, 'student_name' => 'Sara Example', 'student_reference' => 'DZN-STU-000005',
    'joined_teacher_id' => 7, 'teacher_name' => 'Nima Example', 'teacher_reference' => 'DZN-TRM-000007',
    'joined_course_id' => 31, 'course_name_fa' => 'دورهٔ عادی', 'course_name_en' => 'Regular Course',
    'joined_instrument_id' => 3, 'instrument_name_fa' => 'سه‌تار', 'instrument_name_en' => 'Setar',
    'joined_term_id' => 13, 'term_lesson_allocation' => 12, 'term_state' => 'current',
    'joined_enrolment_id' => 19, 'enrolment_state' => 'current',
    'origin_lesson_id' => null, 'origin_sequence' => null, 'origin_type' => null,
);
$baseDecision = (object) array('id' => 80, 'decision_sequence' => 3, 'decision_kind' => 'anomaly_opened', 'state_after' => 'ready_for_review', 'decision_basis' => 'scoped_review', 'rule_version' => 'canonical_attendance_presence_v3', 'qualifying_overlap_seconds' => 600, 'created_at' => '2026-12-31 12:45:00');

$filters = $service->normalizeFilters(array('q' => ' Sara ', 'reason' => 'provider_anomaly', 'date' => '2026-12-31', 'class_type' => 'regular'));
$assert($filters['q'] === 'Sara' && $filters['reason'] === 'provider_anomaly' && $filters['class_type'] === 'regular', 'Review filters must sanitize and retain supported values');
$assert($filters['date_start_utc'] === '2026-12-30 20:30:00' && $filters['date_end_utc'] === '2026-12-31 20:30:00', 'Class-date filter must convert the Academy-timezone calendar day to exact UTC bounds');
$invalidFilters = $service->normalizeFilters(array('reason' => 'raw-code', 'date' => '2026-13-40', 'class_type' => 'other'));
$assert($invalidFilters['reason'] === '' && $invalidFilters['date'] === '' && $invalidFilters['class_type'] === '', 'Unsupported filters must not alter the query.');

// 1. Regular class with insufficient duration and a local Academy-time display.
$regular = $service->present($base, array(
    (object) array('id' => 1, 'evidence_kind' => 'provider_interval', 'provider_code' => 'google_meet', 'participant_role' => 'teacher', 'verification_state' => 'verified', 'participant_identity_state' => 'resolved', 'resolved_teacher_id' => 7, 'join_at_utc' => '2026-12-31 12:00:00', 'leave_at_utc' => '2026-12-31 12:12:00', 'observed_at' => '2026-12-31 12:15:00', 'reason_code' => 'provider_attendance_evidence'),
    (object) array('id' => 2, 'evidence_kind' => 'provider_interval', 'provider_code' => 'google_meet', 'participant_role' => 'student', 'verification_state' => 'verified', 'participant_identity_state' => 'resolved', 'resolved_student_id' => 5, 'join_at_utc' => '2026-12-31 12:00:00', 'leave_at_utc' => '2026-12-31 12:10:00', 'observed_at' => '2026-12-31 12:15:00', 'reason_code' => 'provider_attendance_evidence'),
), $baseDecision, array((object) array('id' => 9, 'code' => 'overlap_below_threshold')), array($baseDecision));
$assert($regular['class_type'] === 'regular' && $regular['session_label'] === 'Session 4 of 12', 'Regular class must show session 4 of 12');
$assert($regular['student']['name'] === 'Sara Example' && $regular['teacher']['name'] === 'Nima Example', 'Student and teacher names must be displayed');
$assert($regular['instrument'] === 'سه‌تار' && $regular['course'] === 'دورهٔ عادی', 'Instrument and course must be displayed');
$assert($regular['scheduled_timezone'] === 'Asia/Tehran' && $regular['scheduled_label'] === 'Asia/Tehran 2026-12-31 15:30', 'Scheduled time must be converted to the configured Academy timezone.');
$assert($regular['identity']['reliable'] === true, 'A valid canonical regular class identity must be reliable');
$assert($regular['category'] === 'provider_anomaly' && in_array('provider_anomaly', $regular['categories'], true), 'Provider duration shortfall must be classified as provider anomaly');
$assert(in_array('Verified attendance duration was below the required threshold', $regular['reasons'], true), 'Review reason must be plain language, not a blocker code');
$assert(!in_array('overlap_below_threshold', $regular['reasons'], true), 'Main reasons must not expose raw blocker codes');
$assert($regular['teacher_presence']['status'] === 'verified' && $regular['teacher_presence']['seconds'] === 720, 'Teacher verified duration must be measured reliably');
$assert($regular['student_presence']['seconds'] === 600, 'Student verified duration must be measured reliably');
$assert($regular['teacher_presence']['label'] === 'Verified presence: 12m 0s within the class window.', 'Teacher presence label must be readable');
$assert(($regular['technical']['anomaly_codes'][0] ?? '') === 'overlap_below_threshold', 'Blocker codes must remain in technical details');

// 2. Introductory class with a student advance absence claim and missing provider evidence.
$intro = $base;
$intro['id'] = 126; $intro['lesson_id'] = 134; $intro['schedule_version_id'] = 123; $intro['term_id'] = 0; $intro['enrolment_id'] = 0; $intro['teacher_assignment_id'] = 0;
$intro['joined_lesson_id'] = 134; $intro['lesson_type'] = 'introductory'; $intro['lesson_record_model'] = 'legacy_phase1'; $intro['lesson_sequence'] = null;
$intro['lesson_enrolment_id'] = 0; $intro['lesson_term_id'] = 0; $intro['lesson_teacher_assignment_id'] = 0;
$intro['joined_version_id'] = 123; $intro['version_enrolment_id'] = 0; $intro['version_term_id'] = 0; $intro['version_teacher_id'] = 0; $intro['version_teacher_assignment_id'] = 0;
$intro['joined_term_id'] = null; $intro['joined_enrolment_id'] = null; $intro['term_lesson_allocation'] = null; $intro['origin_lesson_id'] = null;
$absence = $service->present($intro, array(
    (object) array('id' => 31, 'evidence_kind' => 'advance_absence_claim', 'source_kind' => 'student', 'reason_code' => 'student_advance_absence', 'verification_state' => 'unverified', 'observed_at' => '2026-12-31 12:00:00', 'received_at' => '2026-12-30 09:00:00'),
), $baseDecision, array((object) array('id' => 10, 'code' => 'provider_evidence_missing')), array($baseDecision));
$assert($absence['class_type'] === 'introductory' && $absence['session_label'] === 'Not term-based', 'Introductory class must be labelled introductory without term session');
$assert($absence['identity']['reliable'] === true, 'An introductory class with authoritative exact lesson/version identity must be reliable');
$assert($absence['category'] === 'student_absence_request' && in_array('provider_anomaly', $absence['categories'], true), 'Student absence request must stay distinct from provider anomaly while noting both');
$assert(count($absence['absence_requests']) === 1 && $absence['absence_requests'][0]['reason_label'] === 'Student submitted an advance absence notice', 'Student absence request reason must be displayed in plain language');
$assert($absence['absence_requests'][0]['submitted_local'] === '2026-12-30 12:30', 'Absence submission time must be converted to Academy timezone');
$assert($absence['teacher_presence']['status'] === 'unavailable' && str_contains($absence['teacher_presence']['label'], 'no provider attendance evidence'), 'Missing provider evidence must be explicitly identified as unavailable');
$assert(in_array('No provider attendance evidence was recorded', $absence['reasons'], true), 'Provider anomaly must appear as a plain-language reason');

// 3. Replacement class keeps its origin session number and term total.
$replacement = $base;
$replacement['id'] = 125; $replacement['lesson_id'] = 108; $replacement['schedule_version_id'] = 149;
$replacement['joined_lesson_id'] = 108; $replacement['lesson_type'] = 'replacement'; $replacement['lesson_sequence'] = 13;
$replacement['origin_lesson_id'] = 88; $replacement['origin_sequence'] = 3; $replacement['origin_type'] = 'standard';
$replacement['joined_version_id'] = 149;
$rep = $service->present($replacement, array(), $baseDecision, array((object) array('id' => 11, 'code' => 'open_interval')), array($baseDecision));
$assert($rep['class_type'] === 'replacement' && $rep['class_type_label'] === 'Replacement class' && $rep['session_label'] === 'Replacement for session 3 of 12', 'Replacement class must identify origin session and term total');
$assert($rep['identity']['reliable'] === true, 'A valid replacement origin must keep identity reliable');
$assert(in_array('A participant attendance interval is still open', $rep['reasons'], true), 'Open interval must be explained in plain language');

// 4. Rescheduled/exact occurrence time comes from the exact schedule version, never a weekly schedule.
$rescheduled = $base;
$rescheduled['id'] = 127; $rescheduled['occurrence_start_utc'] = '2027-01-02 07:15:00'; $rescheduled['occurrence_end_utc'] = '2027-01-02 07:45:00';
$rescheduled['version_starts_at_utc'] = '2027-01-02 07:15:00'; $rescheduled['version_ends_at_utc'] = '2027-01-02 07:45:00'; $rescheduled['version_applicable_slot'] = 1; $rescheduled['version_superseded_at'] = null;
$moved = $service->present($rescheduled, array(), $baseDecision, array(), array($baseDecision));
$assert($moved['identity']['reliable'] === true && $moved['scheduled_label'] === 'Asia/Tehran 2027-01-02 10:45', 'Rescheduled occurrence must show its exact version time in Academy timezone');

// 5. Historical/superseded schedule version is not actionable.
$historical = $base; $historical['version_superseded_at'] = '2027-01-01 00:00:00';
$old = $service->present($historical, array(), $baseDecision, array(), array($baseDecision));
$assert($old['identity']['reliable'] === false && $old['identity']['status'] === 'historical' && in_array('historical_schedule_version', $old['identity']['issues'], true), 'Historical/superseded schedule must be marked unreliable and non-actionable');

// 6. Missing/conflicting relationships and unavailable evidence fail safe.
$conflict = $base; $conflict['lesson_student_id'] = 99;
$bad = $service->present($conflict, array(), null, array(), array());
$assert($bad['identity']['reliable'] === false && in_array('lesson_identity_conflict', $bad['identity']['issues'], true), 'Conflicting lesson student relationship must disable manual adjudication');
$missing = $base; $missing['joined_version_id'] = null; $missing['version_starts_at_utc'] = ''; $missing['version_ends_at_utc'] = '';
$noVersion = $service->present($missing, array(), null, array(), array());
$assert($noVersion['identity']['reliable'] === false && $noVersion['scheduled_label'] === 'Unavailable — exact schedule relationship could not be verified', 'Missing schedule version must make time unavailable and identity unreliable');
$unverified = $base;
$unverified['id'] = 128;
$unverifiedEvidence = array(
    (object) array('id' => 40, 'evidence_kind' => 'provider_interval', 'provider_code' => 'google_meet', 'participant_role' => 'teacher', 'verification_state' => 'verified', 'participant_identity_state' => 'resolved', 'resolved_teacher_id' => 7, 'join_at_utc' => '2026-12-31 12:00:00', 'leave_at_utc' => '', 'observed_at' => '2026-12-31 12:20:00', 'reason_code' => 'provider_attendance_evidence'),
    (object) array('id' => 41, 'evidence_kind' => 'provider_interval', 'provider_code' => 'google_meet', 'participant_role' => 'student', 'verification_state' => 'unverified', 'participant_identity_state' => 'unmapped', 'resolved_student_id' => null, 'join_at_utc' => '2026-12-31 12:00:00', 'leave_at_utc' => '2026-12-31 12:30:00', 'observed_at' => '2026-12-31 12:30:00', 'reason_code' => 'provider_attendance_evidence'),
);
$incomplete = $service->present($unverified, $unverifiedEvidence, $baseDecision, array((object) array('id' => 12, 'code' => 'open_interval'), (object) array('id' => 13, 'code' => 'provider_identity_unmapped')), array($baseDecision));
$assert(str_contains($incomplete['teacher_presence']['label'], 'an interval is still open'), 'Open teacher interval must be identified as unavailable/incomplete');
$assert(str_contains($incomplete['student_presence']['label'], 'evidence is unverified'), 'Unverified student identity must be identified as unavailable');

// 7. Teacher non-delivery claim is distinguished from absence requests and provider anomalies.
$claim = $base;
$claim['id'] = 129; $claim['state'] = 'ready_for_review';
$teacherClaim = array((object) array('id' => 50, 'evidence_kind' => 'delivery_claim', 'source_kind' => 'teacher', 'reason_code' => 'teacher_reports_non_delivery', 'verification_state' => 'unverified', 'observed_at' => '2026-12-31 12:35:00', 'received_at' => '2026-12-31 12:36:00'));
$nonDelivery = $service->present($claim, $teacherClaim, null, array(), array());
$assert($nonDelivery['category'] === 'teacher_non_delivery' && in_array('teacher_non_delivery', $nonDelivery['categories'], true), 'Teacher non-delivery concern must be classified distinctly');
$assert($nonDelivery['absence_requests'] === array() && count($nonDelivery['claims']) === 1, 'Teacher claim must not be shown as a student absence request');

echo "Attendance review presentation unit passed\n";
