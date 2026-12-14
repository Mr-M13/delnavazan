<?php
/**
 * Pure unit harness for the Phase 4 enrolment composition.
 *
 * It proves the 12-session status table, the funding boundary, the renewal caption and the
 * duration formatter without a database or WordPress.
 */
$root = dirname(__DIR__);
require_once $root . '/src/Core/Application/AcademyTermProgress.php';
require_once $root . '/src/Core/Application/AcademyClassDetailReadService.php';

use Delnavazan\Platform\Core\Application\AcademyClassDetailReadService;
use Delnavazan\Platform\Core\Application\AcademyTermProgress;

$require = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

$now = '2026-12-14 09:00:00';
$future = '2026-12-20 10:00:00';
$past = '2026-12-10 10:00:00';

/** @param array<string,mixed> $overrides */
$lesson = static function (array $overrides = array()) use ($future): array {
    return array_merge(array(
        'lesson_id' => 1,
        'lesson_type' => 'standard',
        'state' => 'authorised',
        'status' => 'canonical',
        'sequence' => 1,
        'outcome_code' => '',
        'starts_at_utc' => $future,
        'ends_at_utc' => '2026-12-20 10:45:00',
        'local_date' => '2026-12-20',
        'local_time' => '10:00:00',
        'timezone' => 'UTC',
        'version_count' => 1,
    ), $overrides);
};
$compose = static function (array $lessons, ?int $funded = 12) use ($now): array {
    return AcademyTermProgress::compose(
        array('lesson_allocation' => 12, 'replacement_allowance' => 2),
        $lessons,
        $funded,
        $now
    );
};
$slot = static function (array $progress, int $index): array {
    foreach ($progress['slots'] as $slot) if ((int) $slot['index'] === $index) return $slot;
    throw new RuntimeException('Missing session slot ' . $index);
};

$statuses = array_keys(AcademyTermProgress::STATUS_LABELS);
foreach (array('completed', 'in_progress', 'awaiting', 'cancelled', 'absent', 'rescheduled', 'not_funded', 'scheduled', 'not_scheduled') as $requiredStatus) {
    $require(in_array($requiredStatus, $statuses, true), 'Missing status label: ' . $requiredStatus);
}

$progress = $compose(array(
    $lesson(array('lesson_id' => 1, 'sequence' => 1, 'state' => 'completed', 'outcome_code' => 'delivered')),
    $lesson(array('lesson_id' => 2, 'sequence' => 2, 'state' => 'completed')),
    $lesson(array('lesson_id' => 3, 'sequence' => 3, 'state' => 'completed', 'outcome_code' => 'student_no_show')),
    $lesson(array('lesson_id' => 4, 'sequence' => 4, 'state' => 'cancelled')),
    $lesson(array('lesson_id' => 5, 'sequence' => 5, 'state' => 'authorised', 'starts_at_utc' => $past, 'ends_at_utc' => '2026-12-10 10:45:00')),
    $lesson(array('lesson_id' => 6, 'sequence' => 6, 'version_count' => 2)),
    $lesson(array('lesson_id' => 7, 'sequence' => 7, 'state' => 'completed', 'outcome_code' => 'delivered')),
    $lesson(array('lesson_id' => 8, 'sequence' => 8)),
));
$require(count($progress['slots']) === 12, 'The visual must always compose 12 session indicators');
$require($slot($progress, 1)['status'] === 'completed', 'A verified delivered class is completed');
$require($slot($progress, 1)['attendance_verified'] === true, 'A delivered class must carry verified attendance');
$require($slot($progress, 2)['status'] === 'completed' && $slot($progress, 2)['attendance_verified'] === false, 'A completed class without an outcome is completed but not verified');
$require($slot($progress, 3)['status'] === 'absent', 'A student no-show is absent, not completed');
$require($slot($progress, 4)['status'] === 'cancelled', 'A cancelled lesson is cancelled');
$require($slot($progress, 5)['status'] === 'awaiting', 'An ended class with no outcome is awaiting');
$require($slot($progress, 6)['status'] === 'rescheduled', 'A moved occurrence is rescheduled while it is still upcoming');
$require($slot($progress, 6)['rescheduled'] === true, 'The rescheduled slot must expose its history flag');
$require($slot($progress, 8)['status'] === 'scheduled', 'A future untouched class is scheduled');
$require($slot($progress, 9)['status'] === 'not_scheduled', 'An empty funded slot is not scheduled');
$require($progress['counts']['completed'] === 3, 'Completed counts must include verified and unverified completion');
$require($progress['counts']['absent'] === 1, 'Absent must be counted separately');
$require($progress['counts']['awaiting'] === 1, 'Awaiting must be counted');
$require($progress['counts']['rescheduled'] === 1, 'Rescheduled must be counted');
$require($progress['counts']['in_progress'] === 0, 'The ended fixtures must not be in progress');

$inProgress = $compose(array($lesson(array(
    'lesson_id' => 51,
    'sequence' => 1,
    'state' => 'authorised',
    'starts_at_utc' => '2026-12-14 08:50:00',
    'ends_at_utc' => '2026-12-14 09:35:00',
))));
$require($slot($inProgress, 1)['status'] === 'in_progress', 'A class that has started and not ended is in progress, not awaiting an outcome');
$require($slot($inProgress, 1)['detail'] !== '' && str_contains($slot($inProgress, 1)['aria'], 'In progress'), 'The in-progress indicator must carry its accessible label');
$noEnd = $compose(array($lesson(array(
    'lesson_id' => 52,
    'sequence' => 1,
    'state' => 'authorised',
    'starts_at_utc' => '2026-12-14 08:50:00',
    'ends_at_utc' => '',
))));
$require($slot($noEnd, 1)['status'] === 'in_progress', 'A started class without a recorded end is never called awaiting merely because its start passed');
$require($progress['completed_lessons'] === 4, 'The row count must use the same composition and include a completed lifecycle whatever the delivery outcome');

// The funding boundary is a cap, never a prediction: sessions 11 and 12 have no lesson and
// are not funded; a completed class above the cap stays completed.
$funded = $compose(array(
    $lesson(array('lesson_id' => 21, 'sequence' => 1, 'state' => 'completed', 'outcome_code' => 'delivered')),
    $lesson(array('lesson_id' => 22, 'sequence' => 11, 'state' => 'completed', 'outcome_code' => 'delivered')),
    $lesson(array('lesson_id' => 23, 'sequence' => 12)),
), 10);
$require($slot($funded, 11)['status'] === 'completed', 'A factual completion above the funded allowance is never hidden by funding');
$require($slot($funded, 12)['status'] === 'not_funded', 'An unfunded upcoming session is not funded');
$require($funded['funded_sessions'] === 10, 'The funded session count must come from the existing funding authority');
$require($funded['counts']['not_funded'] === 1, 'The summary must count not-funded sessions');

$unplanned = $compose(array(), null);
$require($unplanned['funded_sessions'] === 12, 'No funding plan preserves the full academic allocation');
$require($unplanned['counts']['not_scheduled'] === 12, 'No lessons means twelve not-scheduled indicators');

$noSchedule = $compose(array($lesson(array('lesson_id' => 41, 'sequence' => 1, 'starts_at_utc' => ''))));
$require($slot($noSchedule, 1)['status'] === 'not_scheduled', 'A lesson without any schedule is not scheduled, never invented as a class');
$require($slot($noSchedule, 1)['lesson_id'] === 41, 'The unscheduled lesson identity must remain visible for the integrity warning');

// Duplicate sequences and excess standard lessons are integrity warnings, not extra slots.
$integrity = $compose(array(
    $lesson(array('lesson_id' => 31, 'sequence' => 1)),
    $lesson(array('lesson_id' => 32, 'sequence' => 1)),
    $lesson(array('lesson_id' => 33, 'sequence' => 13)),
    $lesson(array('lesson_id' => 34, 'lesson_type' => 'replacement', 'sequence' => 0)),
), 12);
$require($integrity['integrity']['duplicate_sequence'] === 1, 'A duplicate sequence must be counted once as an integrity warning');
$require($integrity['integrity']['excess_standard'] === 1, 'A standard lesson above the allocation must be an excess warning');
$require($integrity['integrity']['replacement_lessons'] === 1, 'Replacement lessons are counted separately from the 12 standard slots');
$require($integrity['counts']['scheduled'] === 1, 'A duplicate sequence must not become a second indicator');

// Renewal history is a caption over stored Term rows, never a state.
$renewal = AcademyTermProgress::renewalCaption(3, array(
    array('sequence_number' => 1, 'status' => 'closed', 'ends_at' => '2026-01-10 00:00:00'),
    array('sequence_number' => 2, 'status' => 'closed', 'ends_at' => '2026-04-10 00:00:00'),
    array('sequence_number' => 3, 'status' => 'current', 'ends_at' => '2026-07-10 00:00:00'),
));
$require($renewal['renewal_count'] === 2, 'Two prior Terms are two renewals');
$require(str_contains($renewal['caption'], 'Renewed 2 times'), 'The caption must state the renewal count');
$require(str_contains($renewal['caption'], '10 Apr 2026'), 'The caption must state when the previous Term ended');
$require(count($renewal['history']) === 3, 'The caption must carry the stored Term history');

$require(AcademyClassDetailReadService::claimLabel('advance_absence_claim', 'student_advance_absence', 'administrator_on_behalf') === 'Absence request', 'An advance absence claim is an absence request');
$require(AcademyClassDetailReadService::claimLabel('attendance_claim', 'administrator_attendance_confirmation', 'administrator_on_behalf') === 'Attendance confirmation', 'An administrator attendance claim is a confirmation, not an absence request');
$require(AcademyClassDetailReadService::claimLabel('attendance_claim', 'student_attendance_claim', 'own_principal') === 'Attendance claim', 'A student attendance claim is not an absence request');
$require(AcademyClassDetailReadService::claimLabel('delivery_claim', 'teacher_delivery', 'own_principal') === 'Teacher delivery claim', 'A teacher delivery claim keeps its own label');
$require(AcademyClassDetailReadService::formatDuration(2700) === '45 min', 'A scheduled duration formats as minutes');
$require(AcademyClassDetailReadService::formatDuration(90) === '1 min 30s', 'A duration with a remainder formats both parts');
$require(AcademyClassDetailReadService::formatDuration(45) === '45s', 'A sub-minute duration formats as seconds');
$require(AcademyClassDetailReadService::formatDuration(0) === '—', 'An absent duration renders as a dash, never a false zero');

echo "Academy enrolment unit passed\n";
