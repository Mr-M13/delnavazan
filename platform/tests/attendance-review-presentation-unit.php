<?php
use Delnavazan\Platform\Core\Application\CanonicalAttendanceReviewQueueReadService;

$root = dirname(__DIR__);
require_once $root . '/src/Core/Infrastructure/Repository/CanonicalAttendanceRepository.php';
require_once $root . '/src/Core/Application/CanonicalAttendanceValidator.php';
require_once $root . '/src/Core/Application/CanonicalAttendanceRule.php';
require_once $root . '/src/Core/Application/CanonicalAttendanceReviewQueueReadService.php';

$GLOBALS['wpdb'] = (object) array('prefix' => 'wp_');
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$throws = static function (callable $call, string $expected, string $message): void {
    try {
        $call();
    } catch (Throwable $error) {
        if ($error instanceof InvalidArgumentException && $error->getMessage() === $expected) return;
        throw new RuntimeException($message . ' (got ' . get_class($error) . ': ' . $error->getMessage() . ')');
    }
    throw new RuntimeException($message . ' (no exception)');
};

final class DznAttendanceReviewFakeRepository {
    public array $rows = array();
    public ?object $caseRow = null;
    public array $evidenceByCase = array();
    public array $latestByCase = array();
    public array $anomaliesByCase = array();
    public array $decisionsByCase = array();
    public bool $throwEvidence = false;
    public bool $throwLatestDecision = false;
    public bool $throwAnomalies = false;
    public bool $throwDecisions = false;
    public bool $throwQueue = false;
    public array $lastFilters = array();
    public function reviewQueueDetailed(int $limit = 100, array $filters = array()): array { $this->lastFilters = $filters; if ($this->throwQueue) throw new RuntimeException('review_queue_read_failed'); return array_values($this->rows); }
    public function reviewCaseDetailed(int $caseId): ?object { return $this->caseRow; }
    public function evidenceForCase(int $caseId): array { if ($this->throwEvidence) throw new RuntimeException('review_read_failed'); return $this->evidenceByCase[$caseId] ?? array(); }
    public function latestDecision(int $caseId): ?object { if ($this->throwLatestDecision) throw new RuntimeException('decision_read_failed'); return $this->latestByCase[$caseId] ?? null; }
    public function currentAnomaliesForCase(int $caseId): array { if ($this->throwAnomalies) throw new RuntimeException('anomaly_read_failed'); return $this->anomaliesByCase[$caseId] ?? array(); }
    public function decisionsForCase(int $caseId): array { if ($this->throwDecisions) throw new RuntimeException('decisions_read_failed'); return $this->decisionsByCase[$caseId] ?? array(); }
}

$service = new CanonicalAttendanceReviewQueueReadService(null, 'Asia/Tehran');
$scopeDigest = 's' . str_repeat('a', 63);
$provider = static function (int $id, string $role, string $join, string $leave, array $extra = array()) use ($scopeDigest): object {
    return (object) array_merge(array(
        'id' => $id, 'evidence_kind' => 'provider_interval', 'provider_code' => 'google_meet',
        'provider_session_digest' => $scopeDigest,
        'provider_account_digest' => 'acct-' . $role . '-' . $id,
        'participant_role' => $role, 'verification_state' => 'verified',
        'participant_identity_state' => 'resolved',
        'resolved_teacher_id' => $role === 'teacher' ? 7 : null,
        'resolved_student_id' => $role === 'student' ? 5 : null,
        'join_at_utc' => $join, 'leave_at_utc' => $leave,
        'observed_at' => $leave, 'reason_code' => 'provider_attendance_evidence',
    ), $extra);
};
$attendee = static function (int $id, string $account, string $join, string $leave) use ($scopeDigest): object {
    return (object) array(
        'id' => $id, 'evidence_kind' => 'provider_interval', 'provider_code' => 'google_meet',
        'provider_session_digest' => $scopeDigest, 'provider_account_digest' => $account,
        'participant_role' => 'attendee', 'verification_state' => 'unverified', 'participant_identity_state' => 'unknown',
        'resolved_teacher_id' => null, 'resolved_student_id' => null,
        'join_at_utc' => $join, 'leave_at_utc' => $leave, 'observed_at' => $leave, 'reason_code' => 'provider_attendance_evidence',
    );
};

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
    'joined_term_id' => 13, 'term_lesson_allocation' => 12, 'term_state' => 'current', 'term_enrolment_id' => 19,
    'joined_enrolment_id' => 19, 'enrolment_state' => 'current', 'enrolment_student_id' => 5, 'enrolment_course_id' => 31,
    'current_assignment_id' => 11, 'current_assignment_enrolment_id' => 19, 'current_assignment_teacher_id' => 7,
    'origin_lesson_id' => null, 'origin_sequence' => null, 'origin_type' => null,
    'origin_term_id' => null, 'origin_enrolment_id' => null, 'origin_student_id' => null, 'origin_teacher_id' => null,
    'origin_teacher_assignment_id' => null, 'origin_assignment_id' => null, 'origin_assignment_enrolment_id' => null, 'origin_assignment_teacher_id' => null,
);
$baseDecision = (object) array('id' => 80, 'decision_sequence' => 3, 'decision_kind' => 'anomaly_opened', 'state_after' => 'ready_for_review', 'decision_basis' => 'scoped_review', 'rule_version' => 'canonical_attendance_presence_v3', 'qualifying_overlap_seconds' => 600, 'created_at' => '2026-12-31 12:45:00');
$windowV3 = 'qualifying window (30m before to 30m after the scheduled class)';

$filters = $service->normalizeFilters(array('q' => ' Sara ', 'reason' => 'provider_anomaly', 'date' => '2026-12-31', 'class_type' => 'regular'));
$assert($filters['q'] === 'Sara' && $filters['reason'] === 'provider_anomaly' && $filters['class_type'] === 'regular', 'Review filters must sanitize and retain supported values');
$assert($filters['date_start_utc'] === '2026-12-30 20:30:00' && $filters['date_end_utc'] === '2026-12-31 20:30:00', 'Class-date filter must convert the Academy-timezone calendar day to exact UTC bounds');
$invalidFilters = $service->normalizeFilters(array('reason' => 'raw-code', 'date' => '2026-13-40', 'class_type' => 'other'));
$assert($invalidFilters['reason'] === '' && $invalidFilters['date'] === '' && $invalidFilters['class_type'] === '', 'Unsupported filters must not alter the query.');

// 1. Regular class with insufficient duration and a local Academy-time display.
$regularEvidence = array(
    $provider(1, 'teacher', '2026-12-31 12:00:00', '2026-12-31 12:12:00'),
    $provider(2, 'student', '2026-12-31 12:00:00', '2026-12-31 12:10:00'),
);
$regular = $service->present($base, $regularEvidence, $baseDecision, array((object) array('id' => 9, 'code' => 'overlap_below_threshold')), array($baseDecision));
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
$assert($regular['teacher_presence']['label'] === 'Verified presence: 12m 0s within the ' . $windowV3 . '.', 'Teacher presence label must name the qualifying window');
$assert($regular['student_presence']['label'] === 'Verified presence: 10m 0s within the ' . $windowV3 . '.', 'Student presence label must name the qualifying window');
$assert($regular['rule_summary']['seconds'] === 600 && $regular['rule_summary']['participants'] === 2, 'v3 rule summary must measure simultaneous participant presence');
$assert($regular['rule_summary']['label'] === 'Required presence: at least 2 participants simultaneously present for 20m 0s within the ' . $windowV3 . '. Rule-assessed simultaneous presence: 10m 0s across 2 participants.', 'v3 rule summary must state the rule-consistent requirement and result');
$assert(!str_contains($regular['rule_summary']['label'], 'Required verified overlap'), 'v3 rule summary must not use legacy overlap wording');
$assert(($regular['technical']['anomaly_codes'][0] ?? '') === 'overlap_below_threshold', 'Blocker codes must remain in technical details');

// 2. Introductory class with a student advance absence claim and missing provider evidence.
$intro = $base;
$intro['id'] = 126; $intro['lesson_id'] = 134; $intro['schedule_version_id'] = 123; $intro['term_id'] = 0; $intro['enrolment_id'] = 0; $intro['teacher_assignment_id'] = 0;
$intro['joined_lesson_id'] = 134; $intro['lesson_type'] = 'introductory'; $intro['lesson_record_model'] = 'legacy_phase1'; $intro['lesson_sequence'] = null;
$intro['lesson_enrolment_id'] = 0; $intro['lesson_term_id'] = 0; $intro['lesson_teacher_assignment_id'] = 0;
$intro['joined_version_id'] = 123; $intro['version_enrolment_id'] = 0; $intro['version_term_id'] = 0; $intro['version_teacher_id'] = 0; $intro['version_teacher_assignment_id'] = 0;
$intro['joined_term_id'] = null; $intro['joined_enrolment_id'] = null; $intro['term_lesson_allocation'] = null; $intro['term_enrolment_id'] = null; $intro['enrolment_student_id'] = 5; $intro['origin_lesson_id'] = null;
$absenceEvidence = array(
    (object) array('id' => 31, 'evidence_kind' => 'advance_absence_claim', 'source_kind' => 'student', 'reason_code' => 'student_advance_absence', 'verification_state' => 'unverified', 'observed_at' => '2026-12-31 12:00:00', 'received_at' => '2026-12-30 09:00:00'),
);
$absence = $service->present($intro, $absenceEvidence, $baseDecision, array((object) array('id' => 10, 'code' => 'provider_evidence_missing')), array($baseDecision));
$assert($absence['class_type'] === 'introductory' && $absence['session_label'] === 'Not term-based', 'Introductory class must be labelled introductory without term session');
$assert($absence['identity']['reliable'] === true, 'An introductory class with authoritative exact lesson/version identity must be reliable');
$assert($absence['category'] === 'student_absence_request' && in_array('provider_anomaly', $absence['categories'], true), 'Student absence request must stay distinct from provider anomaly while noting both');
$assert(count($absence['absence_requests']) === 1 && $absence['absence_requests'][0]['reason_label'] === 'Student submitted an advance absence notice', 'Student absence request reason must be displayed in plain language');
$assert($absence['absence_requests'][0]['submitted_local'] === '2026-12-30 12:30', 'Absence submission time must be converted to Academy timezone');
$assert($absence['teacher_presence']['status'] === 'unavailable' && $absence['teacher_presence']['label'] === 'Unavailable — no provider attendance evidence recorded.', 'Missing provider evidence must be explicitly identified as unavailable');
$assert(in_array('No provider attendance evidence was recorded', $absence['reasons'], true), 'Provider anomaly must appear as a plain-language reason');

// 3. Replacement class keeps its origin session number and term total.
$replacement = $base;
$replacement['id'] = 125; $replacement['lesson_id'] = 108; $replacement['schedule_version_id'] = 149;
$replacement['joined_lesson_id'] = 108; $replacement['lesson_type'] = 'replacement'; $replacement['lesson_sequence'] = 13;
$replacement['origin_lesson_id'] = 88; $replacement['origin_sequence'] = 3; $replacement['origin_type'] = 'standard';
$replacement['origin_term_id'] = 13; $replacement['origin_enrolment_id'] = 19; $replacement['origin_student_id'] = 5; $replacement['origin_teacher_id'] = 7;
$replacement['origin_teacher_assignment_id'] = 11; $replacement['origin_assignment_id'] = 11; $replacement['origin_assignment_enrolment_id'] = 19; $replacement['origin_assignment_teacher_id'] = 7;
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
$historical = $base; $historical['id'] = 124; $historical['version_superseded_at'] = '2027-01-01 00:00:00';
$old = $service->present($historical, array(), $baseDecision, array(), array($baseDecision));
$assert($old['identity']['reliable'] === false && $old['identity']['status'] === 'historical' && in_array('historical_schedule_version', $old['identity']['issues'], true), 'Historical/superseded schedule must be marked unreliable and non-actionable');

// 6. Missing/conflicting relationships and unavailable evidence fail safe.
$conflict = $base; $conflict['id'] = 135; $conflict['lesson_student_id'] = 99;
$bad = $service->present($conflict, array(), null, array(), array());
$assert($bad['identity']['reliable'] === false && in_array('lesson_identity_conflict', $bad['identity']['issues'], true), 'Conflicting lesson student relationship must disable manual adjudication');
$missing = $base; $missing['id'] = 136; $missing['joined_version_id'] = null; $missing['version_starts_at_utc'] = ''; $missing['version_ends_at_utc'] = '';
$noVersion = $service->present($missing, array(), null, array(), array());
$assert($noVersion['identity']['reliable'] === false && $noVersion['scheduled_label'] === 'Unavailable — exact schedule relationship could not be verified', 'Missing schedule version must make time unavailable and identity unreliable');
$unverified = $base;
$unverified['id'] = 128;
$unverifiedEvidence = array(
    $provider(40, 'teacher', '2026-12-31 12:00:00', '', array('leave_at_utc' => '')),
    $provider(41, 'student', '2026-12-31 12:00:00', '2026-12-31 12:30:00', array('verification_state' => 'unverified', 'participant_identity_state' => 'unmapped', 'resolved_student_id' => null)),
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
$assert($nonDelivery['claims'][0]['reason_label'] === 'Teacher reported that the class was not delivered', 'Teacher non-delivery claim reason must be plain language');

// 8. Overlapping devices union and presence is measured inside the frozen qualifying window.
$deviceRows = array(
    $provider(60, 'teacher', '2026-12-31 11:35:00', '2026-12-31 11:50:00', array('provider_account_digest' => 'acct-device-1')),
    $provider(61, 'teacher', '2026-12-31 11:40:00', '2026-12-31 11:55:00', array('provider_account_digest' => 'acct-device-2')),
    $provider(62, 'student', '2026-12-31 11:35:00', '2026-12-31 11:50:00'),
);
$devices = $service->present($base, $deviceRows, $baseDecision, array(), array($baseDecision));
$assert($devices['teacher_presence']['seconds'] === 1200, 'Overlapping Teacher device intervals must be unioned, never double-counted');
$assert($devices['teacher_presence']['label'] === 'Verified presence: 20m 0s within the ' . $windowV3 . '.', 'Grace-window presence must be labelled with the qualifying window');
$assert($devices['rule_summary']['seconds'] === 900 && $devices['rule_summary']['participants'] === 3, 'v3 rule summary must union per-participant intervals inside the qualifying window');

// 9. Verified intervals entirely outside the qualifying window use the reachable zero-overlap state.
$outsideRows = array(
    $provider(65, 'teacher', '2026-12-31 09:00:00', '2026-12-31 09:10:00'),
    $provider(66, 'student', '2026-12-31 09:00:00', '2026-12-31 09:10:00'),
);
$outside = $service->present($base, $outsideRows, $baseDecision, array(), array($baseDecision));
$assert($outside['teacher_presence']['status'] === 'verified_zero' && $outside['teacher_presence']['seconds'] === 0, 'Intervals outside the qualifying window must not claim positive verified presence');
$assert($outside['teacher_presence']['label'] === 'Verified presence was recorded, but none fell within the ' . $windowV3 . '.', 'Zero-overlap label must be reachable and name the qualifying window');
$assert($outside['rule_summary']['seconds'] === 0, 'Rule assessment must not count intervals outside the qualifying window');

// 10. v3 presence is evidence-based across attendees; identified role absence must not claim no provider evidence.
$attendeeRows = array(
    $attendee(70, 'acct-attendee-1', '2026-12-31 12:00:00', '2026-12-31 12:25:00'),
    $attendee(71, 'acct-attendee-2', '2026-12-31 12:00:00', '2026-12-31 12:25:00'),
);
$pendingDecision = (object) array('id' => 81, 'decision_sequence' => 2, 'decision_kind' => 'assessment', 'state_after' => 'settlement_pending', 'decision_basis' => 'scoped_automatically_eligible', 'rule_version' => 'canonical_attendance_presence_v3', 'qualifying_overlap_seconds' => 1500, 'created_at' => '2026-12-31 12:30:00');
$attendeeItem = $service->present(array_merge($base, array('state' => 'settlement_pending')), $attendeeRows, $pendingDecision, array(), array($pendingDecision));
$assert($attendeeItem['rule_summary']['seconds'] === 1500 && $attendeeItem['rule_summary']['participants'] === 2, 'v3 rule summary must include attendee/unresolved provider intervals');
$assert(str_contains($attendeeItem['rule_summary']['label'], 'Rule-assessed simultaneous presence: 25m 0s across 2 participants.'), 'v3 rule summary must state the simultaneous presence result');
$assert($attendeeItem['teacher_presence']['status'] === 'unavailable' && !str_contains($attendeeItem['teacher_presence']['label'], 'no provider attendance evidence recorded'), 'Teacher presence must not claim no provider evidence when provider rows exist');
$assert($attendeeItem['teacher_presence']['label'] === 'Unavailable — no provider attendance interval was recorded for the Teacher.', 'Teacher presence must state the missing identified role without denying provider evidence');
$assert($attendeeItem['student_presence']['label'] === 'Unavailable — no provider attendance interval was recorded for the Student.', 'Student presence must state the missing identified role without denying provider evidence');
$assert($attendeeItem['category'] === 'other_review' && !in_array('provider_anomaly', $attendeeItem['categories'], true), 'An eligible pending case without provider anomaly codes must not be badged as a provider anomaly');
$attendeeAnomaly = $service->present(array_merge($base, array('state' => 'settlement_pending')), $attendeeRows, $pendingDecision, array((object) array('id' => 14, 'code' => 'participant_identity_unverified')), array($pendingDecision));
$assert($attendeeAnomaly['category'] === 'provider_anomaly' && in_array('A provider participant could not be reliably matched to this class', $attendeeAnomaly['reasons'], true), 'Provider anomaly must derive from actual anomaly codes and plain-language labels');

// 11. Reason categories, claim labels and attribution semantics.
$pendingWithEvidence = $service->present(array_merge($base, array('state' => 'settlement_pending')), $regularEvidence, $pendingDecision, array(), array($pendingDecision));
$assert(!in_array('provider_anomaly', $pendingWithEvidence['categories'], true) && $pendingWithEvidence['category'] === 'other_review', 'Mere provider evidence must never create a provider anomaly category');
$assert($pendingWithEvidence['latest_label'] === 'Latest assessment: eligible; settlement is pending.', 'Eligible pending settlement latest label must be preserved');

$issueEvidence = array(
    $provider(75, 'teacher', '2026-12-31 12:00:00', '2026-12-31 12:12:00'),
    (object) array('id' => 76, 'evidence_kind' => 'delivery_claim', 'source_kind' => 'teacher', 'reason_code' => 'teacher_delivery_issue', 'verification_state' => 'unverified', 'observed_at' => '2026-12-31 12:35:00', 'received_at' => '2026-12-31 12:36:00'),
);
$issue = $service->present($base, $issueEvidence, $baseDecision, array((object) array('id' => 15, 'code' => 'open_interval')), array($baseDecision));
$assert($issue['category'] === 'teacher_non_delivery' && in_array('provider_anomaly', $issue['categories'], true), 'Teacher delivery issue must be the primary category even when provider anomalies coexist');
$assert($issue['claims'][0]['reason_label'] === 'Teacher reported a delivery issue', 'Current teacher_delivery_issue code must map to plain language');
$assert(in_array('Teacher reported a delivery issue or that the class was not delivered.', $issue['reasons'], true), 'Teacher issue must appear in plain-language reasons');

$confirmation = $service->present($base, array((object) array('id' => 77, 'evidence_kind' => 'delivery_claim', 'source_kind' => 'teacher', 'reason_code' => 'teacher_reports_delivered', 'verification_state' => 'unverified', 'observed_at' => '2026-12-31 12:35:00', 'received_at' => '2026-12-31 12:36:00')), $baseDecision, array(), array($baseDecision));
$assert(!in_array('teacher_non_delivery', $confirmation['categories'], true) && $confirmation['category'] === 'other_review', 'A Teacher delivery confirmation must not be classified as teacher non-delivery');
$assert($confirmation['claims'][0]['reason_label'] === 'Teacher submitted a delivery confirmation', 'Teacher delivery confirmation label must remain truthful');

$adminConfirmation = $service->present($base, array((object) array('id' => 78, 'evidence_kind' => 'attendance_claim', 'source_kind' => 'student', 'reason_code' => 'administrator_attendance_confirmation', 'attribution' => 'administrator_on_behalf', 'verification_state' => 'unverified', 'observed_at' => '2026-12-31 12:40:00', 'received_at' => '2026-12-31 12:41:00')), $baseDecision, array(), array($baseDecision));
$assert($adminConfirmation['absence_requests'] === array() && !in_array('student_absence_request', $adminConfirmation['categories'], true), 'An administrator attendance confirmation must not be shown as a Student absence request');
$assert($adminConfirmation['claims'][0]['reason_label'] === 'Administrator recorded an attendance confirmation', 'Administrator attendance confirmation label must be explicit');

// 12. Replacement-origin and Term/Enrolment cross-checks are enforced.
$badOrigin = $replacement; $badOrigin['id'] = 137; $badOrigin['origin_term_id'] = 99;
$originItem = $service->present($badOrigin, array(), $baseDecision, array(), array($baseDecision));
$assert($originItem['identity']['reliable'] === false && in_array('replacement_origin_unverified', $originItem['identity']['issues'], true), 'Replacement origin from another Term must disable manual adjudication');
$legitOrigin = $replacement; $legitOrigin['id'] = 141;
$legitOrigin['origin_teacher_id'] = 8; $legitOrigin['origin_teacher_assignment_id'] = 12; $legitOrigin['origin_assignment_id'] = 12; $legitOrigin['origin_assignment_teacher_id'] = 8;
$legitOriginItem = $service->present($legitOrigin, array(), $baseDecision, array(), array($baseDecision));
$assert($legitOriginItem['identity']['reliable'] === true && $legitOriginItem['class_type'] === 'replacement', 'A replacement origin legitimately issued under a prior Teacher Assignment must remain reliable');
$mismatchedOriginTeacher = $replacement; $mismatchedOriginTeacher['id'] = 142; $mismatchedOriginTeacher['origin_teacher_id'] = 8; $mismatchedOriginTeacher['origin_assignment_teacher_id'] = 9;
$mismatchedOriginItem = $service->present($mismatchedOriginTeacher, array(), $baseDecision, array(), array($baseDecision));
$assert($mismatchedOriginItem['identity']['reliable'] === false && in_array('replacement_origin_unverified', $mismatchedOriginItem['identity']['issues'], true), 'Replacement origin whose own Teacher does not match its recorded Assignment must disable manual adjudication');
$missingAssignment = $base; $missingAssignment['id'] = 145; $missingAssignment['current_assignment_id'] = null;
$missingAssignmentItem = $service->present($missingAssignment, array(), $baseDecision, array(), array($baseDecision));
$assert($missingAssignmentItem['identity']['reliable'] === false && in_array('lesson_assignment_unverified', $missingAssignmentItem['identity']['issues'], true), 'A missing current Teacher Assignment must disable manual adjudication');
$crossAssignmentTeacher = $base; $crossAssignmentTeacher['id'] = 146; $crossAssignmentTeacher['current_assignment_teacher_id'] = 9;
$crossAssignmentTeacherItem = $service->present($crossAssignmentTeacher, array(), $baseDecision, array(), array($baseDecision));
$assert($crossAssignmentTeacherItem['identity']['reliable'] === false && in_array('lesson_assignment_unverified', $crossAssignmentTeacherItem['identity']['issues'], true), 'A Teacher Assignment belonging to another Teacher must disable manual adjudication');
$crossAssignmentEnrolment = $base; $crossAssignmentEnrolment['id'] = 147; $crossAssignmentEnrolment['current_assignment_enrolment_id'] = 20;
$crossAssignmentEnrolmentItem = $service->present($crossAssignmentEnrolment, array(), $baseDecision, array(), array($baseDecision));
$assert($crossAssignmentEnrolmentItem['identity']['reliable'] === false && in_array('lesson_assignment_unverified', $crossAssignmentEnrolmentItem['identity']['issues'], true), 'A Teacher Assignment belonging to another Enrolment must disable manual adjudication');
$courseMismatch = $base; $courseMismatch['id'] = 148; $courseMismatch['enrolment_course_id'] = 32;
$courseMismatchItem = $service->present($courseMismatch, array(), $baseDecision, array(), array($baseDecision));
$assert($courseMismatchItem['identity']['reliable'] === false && in_array('lesson_course_enrolment_conflict', $courseMismatchItem['identity']['issues'], true), 'A Lesson Course that does not match its Enrolment must disable manual adjudication');
$missingEnrolmentCourse = $base; $missingEnrolmentCourse['id'] = 149; $missingEnrolmentCourse['enrolment_course_id'] = null;
$missingEnrolmentCourseItem = $service->present($missingEnrolmentCourse, array(), $baseDecision, array(), array($baseDecision));
$assert($missingEnrolmentCourseItem['identity']['reliable'] === false && in_array('lesson_course_enrolment_conflict', $missingEnrolmentCourseItem['identity']['issues'], true), 'A missing Enrolment Course must disable manual adjudication');
$missingOriginAssignment = $replacement; $missingOriginAssignment['id'] = 143; $missingOriginAssignment['origin_assignment_id'] = 0;
$missingOriginAssignmentItem = $service->present($missingOriginAssignment, array(), $baseDecision, array(), array($baseDecision));
$assert($missingOriginAssignmentItem['identity']['reliable'] === false && in_array('replacement_origin_unverified', $missingOriginAssignmentItem['identity']['issues'], true), 'Replacement origin with a missing Assignment must disable manual adjudication');
$mismatchedOriginEnrolment = $replacement; $mismatchedOriginEnrolment['id'] = 144; $mismatchedOriginEnrolment['origin_assignment_enrolment_id'] = 20;
$mismatchedOriginEnrolmentItem = $service->present($mismatchedOriginEnrolment, array(), $baseDecision, array(), array($baseDecision));
$assert($mismatchedOriginEnrolmentItem['identity']['reliable'] === false && in_array('replacement_origin_unverified', $mismatchedOriginEnrolmentItem['identity']['issues'], true), 'Replacement origin Assignment/Enrolment mismatch must disable manual adjudication');
$badTerm = $base; $badTerm['id'] = 138; $badTerm['term_enrolment_id'] = 99;
$termItem = $service->present($badTerm, array(), $baseDecision, array(), array($baseDecision));
$assert($termItem['identity']['reliable'] === false && in_array('lesson_term_enrolment_conflict', $termItem['identity']['issues'], true), 'Term/Enrolment relationship conflict must disable manual adjudication');
$badEnrolment = $base; $badEnrolment['id'] = 139; $badEnrolment['enrolment_student_id'] = 99;
$enrolmentItem = $service->present($badEnrolment, array(), $baseDecision, array(), array($baseDecision));
$assert($enrolmentItem['identity']['reliable'] === false && in_array('lesson_term_enrolment_conflict', $enrolmentItem['identity']['issues'], true), 'Enrolment/Student relationship conflict must disable manual adjudication');

// 13. Repository-backed server gate, queue reason filtering and unavailable-row shape.
$fake = new DznAttendanceReviewFakeRepository();
$repoService = new CanonicalAttendanceReviewQueueReadService($fake, 'Asia/Tehran');
$fake->caseRow = (object) $base;
$fake->evidenceByCase[123] = $regularEvidence;
$fake->latestByCase[123] = $baseDecision;
$fake->anomaliesByCase[123] = array((object) array('id' => 9, 'code' => 'overlap_below_threshold'));
$fake->decisionsByCase[123] = array($baseDecision);
$resolved = $repoService->resolveForCommand(123);
$assert((int) $resolved['case_id'] === 123 && $resolved['identity']['reliable'] === true, 'resolveForCommand must allow an identity-verified case');
$fake->caseRow = null;
$throws(static fn() => $repoService->resolveForCommand(999), 'canonical_attendance_case_required', 'resolveForCommand must refuse a missing case');
$fake->caseRow = (object) $historical;
$throws(static fn() => $repoService->resolveForCommand(124), 'attendance_identity_unverified', 'resolveForCommand must refuse a historical schedule version');
$fake->caseRow = (object) $conflict;
$throws(static fn() => $repoService->resolveForCommand(135), 'attendance_identity_unverified', 'resolveForCommand must refuse a conflicting lesson identity');
$fake->caseRow = (object) $missing;
$throws(static fn() => $repoService->resolveForCommand(136), 'attendance_identity_unverified', 'resolveForCommand must refuse a missing schedule relationship');
$fake->caseRow = (object) $crossAssignmentTeacher;
$throws(static fn() => $repoService->resolveForCommand(146), 'attendance_identity_unverified', 'resolveForCommand must refuse a cross-linked Teacher Assignment');
$fake->caseRow = (object) $courseMismatch;
$throws(static fn() => $repoService->resolveForCommand(148), 'attendance_identity_unverified', 'resolveForCommand must refuse a Lesson/Enrolment Course mismatch');

$queueFake = new DznAttendanceReviewFakeRepository();
$issueRow = array_merge($base, array('id' => 130, 'state' => 'ready_for_review'));
$adminRow = array_merge($base, array('id' => 131, 'state' => 'ready_for_review'));
$queueFake->rows = array((object) $intro, (object) $base, (object) $issueRow, (object) $adminRow);
$queueFake->evidenceByCase[126] = $absenceEvidence;
$queueFake->evidenceByCase[123] = $regularEvidence;
$queueFake->evidenceByCase[130] = array((object) array('id' => 79, 'evidence_kind' => 'delivery_claim', 'source_kind' => 'teacher', 'reason_code' => 'teacher_delivery_issue', 'verification_state' => 'unverified', 'observed_at' => '2026-12-31 12:35:00', 'received_at' => '2026-12-31 12:36:00'));
$queueFake->evidenceByCase[131] = array((object) array('id' => 80, 'evidence_kind' => 'attendance_claim', 'source_kind' => 'student', 'reason_code' => 'administrator_attendance_confirmation', 'attribution' => 'administrator_on_behalf', 'verification_state' => 'unverified', 'observed_at' => '2026-12-31 12:40:00', 'received_at' => '2026-12-31 12:41:00'));
$queueFake->anomaliesByCase[126] = array((object) array('id' => 10, 'code' => 'provider_evidence_missing'));
$queueFake->anomaliesByCase[123] = array((object) array('id' => 9, 'code' => 'overlap_below_threshold'));
$queueFake->latestByCase[126] = $baseDecision;
$queueFake->latestByCase[123] = $baseDecision;
$queueFake->latestByCase[130] = $baseDecision;
$queueFake->latestByCase[131] = $baseDecision;
$queueService = new CanonicalAttendanceReviewQueueReadService($queueFake, 'Asia/Tehran');
$ids = static fn(array $items): array => array_map(static fn(array $item): int => (int) $item['case_id'], $items);
$assert($ids($queueService->queue(array('reason' => 'student_absence_request'))) === array(126), 'Queue reason filter must select only student absence request cases');
$assert($ids($queueService->queue(array('reason' => 'provider_anomaly'))) === array(126, 123), 'Queue reason filter must select provider anomaly cases without mere provider evidence');
$assert($ids($queueService->queue(array('reason' => 'teacher_non_delivery'))) === array(130), 'Queue reason filter must select teacher non-delivery cases');
$assert($ids($queueService->queue(array('reason' => 'other_review'))) === array(131), 'Queue reason filter must not classify an administrator confirmation as a Student absence request');
$queueService->queue(array('q' => 'Sara', 'class_type' => 'regular', 'reason' => 'provider_anomaly'), 50);
$assert($queueFake->lastFilters['q'] === 'Sara' && $queueFake->lastFilters['class_type'] === 'regular' && $queueFake->lastFilters['reason'] === 'provider_anomaly', 'Queue must pass normalised filters to the detailed repository read');

$unavailableFake = new DznAttendanceReviewFakeRepository();
$unavailableFake->rows = array((object) array('id' => 140, 'uid' => 'CASE140', 'state' => 'ready_for_review', 'case_version' => 1, 'student_id' => 5, 'teacher_id' => 7, 'term_id' => 13, 'enrolment_id' => 19));
$unavailableFake->throwEvidence = true;
$unavailableService = new CanonicalAttendanceReviewQueueReadService($unavailableFake, 'Asia/Tehran');
$unavailable = $unavailableService->queue();
$assert(count($unavailable) === 1 && $unavailable[0]['identity']['reliable'] === false && $unavailable[0]['identity']['issues'] === array('review_row_unreadable'), 'Unreadable review rows must fail closed as unavailable');
$assert($unavailableService->lastReadStatus() === 'degraded' && $unavailableService->lastUnavailableCount() === 1, 'Unreadable evidence must report a degraded queue status, not healthy');
// Each dependent read must independently degrade the queue rather than look healthy.
foreach (array('throwEvidence', 'throwLatestDecision', 'throwAnomalies', 'throwDecisions') as $failureFlag) {
    $depFake = new DznAttendanceReviewFakeRepository();
    $depFake->caseRow = (object) $base;
    $depFake->rows = array((object) $base);
    $depFake->$failureFlag = true;
    $depService = new CanonicalAttendanceReviewQueueReadService($depFake, 'Asia/Tehran');
    $depItems = $depService->queue();
    $assert(count($depItems) === 1 && $depItems[0]['identity']['issues'] === array('review_row_unreadable'), 'Dependent read failure ' . $failureFlag . ' must fail closed as unavailable');
    $assert($depService->lastReadStatus() === 'degraded' && $depService->lastUnavailableCount() === 1, 'Dependent read failure ' . $failureFlag . ' must report degraded, not ok');
}
$queueFailFake = new DznAttendanceReviewFakeRepository();
$queueFailFake->throwQueue = true;
$queueFailService = new CanonicalAttendanceReviewQueueReadService($queueFailFake, 'Asia/Tehran');
$queueFailed = false;
try { $queueFailService->queue(); } catch (RuntimeException $error) { $queueFailed = $error->getMessage() === 'review_queue_read_failed'; }
$assert($queueFailed && $queueFailService->lastReadStatus() === 'read_failed', 'Queue read failure must propagate and report read_failed');
$requiredTechnicalKeys = array('lesson_id', 'lesson_uid', 'lesson_reference', 'lesson_type', 'lesson_model', 'lesson_sequence', 'lesson_state', 'lesson_archived', 'schedule_version_id', 'schedule_version_uid', 'schedule_version_number', 'schedule_applicable_slot', 'schedule_superseded_at', 'occurrence_start_utc', 'occurrence_end_utc', 'window_end_utc', 'version_starts_at_utc', 'version_ends_at_utc', 'version_timezone', 'student_id', 'teacher_id', 'term_id', 'enrolment_id', 'teacher_assignment_id', 'rule_version', 'latest_decision', 'anomaly_codes', 'evidence', 'provider_evidence', 'decision_history', 'identity_issues');
foreach ($requiredTechnicalKeys as $key) {
    $assert(array_key_exists($key, $unavailable[0]['technical']), 'Unavailable row technical details must include ' . $key);
}
$assert($unavailable[0]['technical']['lesson_archived'] === '' && isset($unavailable[0]['rule_summary']['label']), 'Unavailable row technical and rule summary shape must render without undefined keys');

echo "Attendance review presentation unit passed\n";
