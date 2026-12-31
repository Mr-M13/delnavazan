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

foreach (array('reviewQueueDetailed', 'reviewCaseDetailed', 'LEFT JOIN {$this->p}lessons l ON l.id=c.lesson_id', 'LEFT JOIN {$this->p}canonical_lesson_schedule_versions v ON v.id=c.schedule_version_id AND v.lesson_id=c.lesson_id', 'LEFT JOIN {$this->p}students s ON s.id=c.student_id', 'LEFT JOIN {$this->p}teachers t ON t.id=c.teacher_id', 'LEFT JOIN {$this->p}courses co ON co.id=l.course_id', 'LEFT JOIN {$this->p}instruments ins ON ins.id=co.instrument_id', 'LEFT JOIN {$this->p}terms term ON term.id=c.term_id', 'LEFT JOIN {$this->p}enrolments en ON en.id=c.enrolment_id', 'LEFT JOIN {$this->p}lessons origin ON origin.id=l.canonical_replacement_origin_lesson_id', 'esc_like', 'v.starts_at_utc>=%s', 'l.lesson_type=\'introductory\'', 'l.lesson_type=\'replacement\'', 'canonical_term_lesson_v1') as $needle) {
    $assert(str_contains($repo, $needle), 'Review queue repository must resolve authoritative identities/filters: ' . $needle);
}
$assert(!str_contains($repo, 'teacher_availability') && !str_contains($repo, 'recurring_pattern'), 'Review identity must never infer historical class identity from current recurring schedules.');

foreach (array('AcademyClock::identifier()', 'resolveForCommand', 'attendance_identity_unverified', 'schedule_version_relationship_missing', 'schedule_version_relationship_conflict', 'historical_schedule_version', 'replacement_origin_unverified', 'lesson_identity_conflict', 'support_html', 'SupportViewController::button', 'absence_requests', 'teacher_presence', 'student_presence', 'Provider attendance anomaly', 'Teacher non-delivery concern', 'Student absence request / report', 'Other review-required case', 'Unavailable — no provider attendance evidence recorded.', 'Unavailable — exact schedule relationship could not be verified', 'currentAnomaliesForCase') as $needle) {
    $assert(str_contains($readService, $needle), 'Attendance review read service must implement identity-safe presentation: ' . $needle);
}
$assert(!str_contains($readService, 'weeklyRules') && !str_contains($readService, 'recurring('), 'Attendance review read model must not use recurring weekly availability/schedule inference.');

foreach (array('CanonicalAttendanceReviewQueueReadService', 'resolveForCommand($case)', 'attendance_identity_unverified', 'Scheduled class (Academy time', 'Why review is needed', 'Attendance evidence', 'Student absence request:', 'Teacher attendance:', 'Student attendance:', 'Required verified overlap', 'Technical details', 'Manual commands disabled', 'name="q"', 'name="date"', 'name="class_type"', 'name="reason"', 'support_html', 'renderTechnical', 'occurrence_start_utc', 'Reassess evidence first', 'Settle delivered', 'without changing the Lesson outcome', 'operator_key', 'wp_generate_uuid4()', 'attendance_reason', 'stale_case_version') as $needle) {
    $assert(str_contains($controller, $needle), 'Attendance review controller must render/filter the redesigned review surface safely: ' . $needle);
}
$assert(!str_contains($controller, 'anomaliesForCase('), 'The review controller must not present append-only anomaly history as current.');
$assert(substr_count($controller, 'resolveForCommand($case)') >= 1, 'The server must verify authoritative class identity before dispatching a review command.');
$assert(str_contains($read('tests/attendance-review-presentation-unit.php'), 'historical_schedule_version') && str_contains($read('tests/attendance-review-presentation-unit.php'), 'Replacement for session 3 of 12'), 'Presentation unit coverage must include historical, replacement, rescheduled and conflict scenarios.');

echo "Attendance review presentation contract passed\n";
