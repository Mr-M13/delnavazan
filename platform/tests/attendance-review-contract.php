<?php
/** Source contract for the identity-safe administrative attendance review presentation. */
$root = dirname(__DIR__);
$read = static function (string $path) use ($root): string {
    $source = file_get_contents($root . '/' . $path);
    if (false === $source) throw new RuntimeException('Unable to read ' . $path);
    return $source;
};
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

$repo = $read('src/Core/Infrastructure/Repository/CanonicalAttendanceRepository.php');
$readService = $read('src/Core/Application/CanonicalAttendanceReviewQueueReadService.php');
$controller = $read('src/Admin/Controller/AttendanceReviewController.php');

foreach (array('reviewQueueDetailed', 'reviewCaseDetailed', 'LEFT JOIN {$this->p}lessons l ON l.id=c.lesson_id', 'LEFT JOIN {$this->p}canonical_lesson_schedule_versions v ON v.id=c.schedule_version_id AND v.lesson_id=c.lesson_id', 'LEFT JOIN {$this->p}students s ON s.id=c.student_id', 'LEFT JOIN {$this->p}teachers t ON t.id=c.teacher_id', 'LEFT JOIN {$this->p}courses co ON co.id=l.course_id', 'LEFT JOIN {$this->p}instruments ins ON ins.id=co.instrument_id', 'LEFT JOIN {$this->p}terms term ON term.id=c.term_id', 'LEFT JOIN {$this->p}enrolments en ON en.id=c.enrolment_id', 'LEFT JOIN {$this->p}teacher_assignments ta ON ta.id=l.teacher_assignment_id', 'en.course_id enrolment_course_id', 'ta.enrolment_id current_assignment_enrolment_id', 'ta.teacher_id current_assignment_teacher_id', 'current_assignment_id', 'LEFT JOIN {$this->p}lessons origin ON origin.id=l.canonical_replacement_origin_lesson_id', 'term.enrolment_id term_enrolment_id', 'en.student_id enrolment_student_id', 'origin.term_id origin_term_id', 'origin.enrolment_id origin_enrolment_id', 'origin.student_id origin_student_id', 'origin.teacher_id origin_teacher_id', 'origin.teacher_assignment_id origin_teacher_assignment_id', 'LEFT JOIN {$this->p}teacher_assignments oa ON oa.id=origin.teacher_assignment_id', 'origin_assignment_teacher_id', 'esc_like', 'v.starts_at_utc>=%s', 'l.lesson_type=\'introductory\'', 'l.lesson_type=\'replacement\'', 'canonical_term_lesson_v1', 'rowsChecked(', 'rowChecked(', 'varChecked(', 'canonical_attendance_evidence_read_failed', 'canonical_attendance_decision_read_failed', 'canonical_attendance_anomaly_read_failed') as $needle) {
    $assert(str_contains($repo, $needle), 'Review queue repository must resolve authoritative identities/filters: ' . $needle);
}
$assert(!str_contains($repo, 'teacher_availability') && !str_contains($repo, 'recurring_pattern'), 'Review identity must never infer historical class identity from current recurring schedules.');

foreach (array('AcademyClock::identifier()', 'resolveForCommand', 'attendance_identity_unverified', 'schedule_version_relationship_missing', 'schedule_version_relationship_conflict', 'historical_schedule_version', 'replacement_origin_unverified', 'lesson_term_enrolment_conflict', 'lesson_identity_conflict', 'lesson_assignment_unverified', 'lesson_course_enrolment_conflict', 'current_assignment_id', 'current_assignment_teacher_id', 'current_assignment_enrolment_id', 'enrolment_course_id', 'lastReadStatus', 'degraded', 'support_html', 'SupportViewController::button', 'absence_requests', 'teacher_presence', 'student_presence', 'Provider attendance anomaly', 'Teacher non-delivery concern', 'Student absence request / report', 'Other review-required case', 'Unavailable — no provider attendance evidence recorded.', 'Unavailable — exact schedule relationship could not be verified', 'currentAnomaliesForCase', 'CanonicalAttendanceRule::window(', 'CanonicalAttendanceRule::assessScopedPresence(', 'CanonicalAttendanceRule::legacyScopedAssessment(', 'PROVIDER_ANOMALY_CODES', 'teacher_delivery_issue', 'administrator_attendance_confirmation', 'attribution', 'unionSeconds(', 'verified_zero', 'no provider attendance interval was recorded for the ', 'rule_summary', 'origin_assignment_teacher_id', 'origin_teacher_assignment_id') as $needle) {
    $assert(str_contains($readService, $needle), 'Attendance review read service must implement identity-safe presentation: ' . $needle);
}
$assert(!str_contains($readService, 'weeklyRules') && !str_contains($readService, 'recurring('), 'Attendance review read model must not use recurring weekly availability/schedule inference.');
$assert(!str_contains($readService, 'if($hasProvider||array_intersect'), 'Provider anomaly category must not be derived from mere provider evidence presence.');

foreach (array('CanonicalAttendanceReviewQueueReadService', 'resolveForCommand($case)', 'attendance_identity_unverified', 'Scheduled class (Academy time', 'Why review is needed', 'Attendance evidence', 'Student absence request:', 'Teacher attendance:', 'Student attendance:', 'Class attendance rule:', 'rule_summary', 'Technical details', 'Manual commands disabled', 'Some attendance review cases could not be read safely', 'degraded, not healthy', 'lesson_assignment_unverified', 'lesson_course_enrolment_conflict', 'name="q"', 'name="date"', 'name="class_type"', 'name="reason"', 'support_html', 'renderTechnical', 'occurrence_start_utc', 'Reassess evidence first', 'Settle delivered', 'without changing the Lesson outcome', 'operator_key', 'wp_generate_uuid4()', 'attendance_reason', 'stale_case_version', 'esc_html($joinUtc!==\'\'?$joinUtc:\'open\')', 'esc_html($leaveUtc!==\'\'?$leaveUtc:\'open\')', 'esc_html($receivedUtc!==\'\'?$receivedUtc:\'unavailable\')', '$t[\'lesson_archived\']??\'\'') as $needle) {
    $assert(str_contains($controller, $needle), 'Attendance review controller must render/filter the redesigned review surface safely: ' . $needle);
}
$assert(!str_contains($controller, 'anomaliesForCase('), 'The review controller must not present append-only anomaly history as current.');
$assert(substr_count($controller, 'resolveForCommand($case)') >= 1, 'The server must verify authoritative class identity before dispatching a review command.');
$assert(str_contains($read('tests/attendance-review-presentation-unit.php'), 'historical_schedule_version') && str_contains($read('tests/attendance-review-presentation-unit.php'), 'Replacement for session 3 of 12'), 'Presentation unit coverage must include historical, replacement, rescheduled and conflict scenarios.');

echo "Attendance review presentation contract passed\n";
