<?php
/**
 * Source contract for the delivered-by-default introductory completion.
 *
 * Owner policy: an introduction that has ended is delivered after a ten-minute deadline, so the
 * continuation payment link is never delayed by a stalled Google Meet integration; a mistaken
 * completion is recovered by scheduling a replacement introduction that carries no new payment.
 */
$root = dirname(__DIR__);
$read = static function (string $relative) use ($root): string {
    $path = $root . '/' . $relative;
    if (!is_file($path)) throw new RuntimeException('Missing source file: ' . $relative);
    return (string) file_get_contents($path);
};
$check = static function (string $label, bool $condition): void {
    if (!$condition) throw new RuntimeException('Intro default completion contract failed: ' . $label);
};

$worker = $read('src/Integrations/IntroCompletionDeadlineWorker.php');
$plugin = $read('delnavazan-platform.php');
$preparation = $read('src/Core/Application/PostIntroPreparationService.php');
$repository = $read('src/Integrations/GoogleWorkspace/GoogleWorkspaceRepository.php');
$view = $read('src/Admin/View/EnrolmentWorkspaceView.php');
$administrator = $read('src/Core/Application/AdministratorIntroBookingService.php');
$runbook = $read('../docs/MEET-RECORDING-RUNBOOK.md');
$gate = $read('../.github/workflows/pr-runtime-gate.yml');

$check('the deadline worker is scheduled like the other five-minute workers',
    str_contains($plugin, 'IntroCompletionDeadlineWorker::register();')
    && str_contains($worker, "add_action(self::HOOK,array(__CLASS__,'run'));")
    && str_contains($worker, "add_action('init',array(__CLASS__,'ensureScheduled'));")
    && str_contains($worker, "'dzn_five_minutes'"));
$check('the owner deadline is ten minutes after the scheduled end',
    str_contains($preparation, 'AUTOMATIC_COMPLETION_GRACE_SECONDS = 600;')
    && str_contains($worker, 'public const GRACE_SECONDS=PostIntroPreparationService::AUTOMATIC_COMPLETION_GRACE_SECONDS;'));
$check('an occurrence that has not ended is never completed',
    str_contains($worker, '$ends+self::GRACE_SECONDS>$stamp') && str_contains($worker, "'deadline_not_reached'"));
$check('provider evidence is assessed before the default completion runs',
    strpos($worker, 'settleClassroom($classroomId,$now,true)') !== false
    && strpos($worker, 'settleClassroom($classroomId,$now,true)') < strpos($worker, 'recordAutomaticCompletion'));
$check('a qualifying provider outcome keeps its attributed path',
    str_contains($worker, "==='delivered'") && str_contains($worker, "'state'=>'delivered'"));
$check('the default completion is recorded as a delivered outcome with its own source',
    str_contains($preparation, 'public const SOURCE_AUTOMATIC')
    && str_contains($preparation, 'public function recordAutomaticCompletion')
    && str_contains($preparation, 'self::SOURCE_AUTOMATIC')
    && str_contains($preparation, 'self::OUTCOME_DELIVERED'));
$check('the default completion never depends on the provider evidence system actor',
    !str_contains(substr($preparation, (int) strpos($preparation, 'public function recordAutomaticCompletion')), 'ProviderEvidenceSystemActor'));
$check('the deadline worker only sees an active slot of a confirmed, non-erased booking',
    str_contains($repository, 'public function dueIntroCompletions')
    && str_contains($repository, 'm.active_slot=1')
    && str_contains($repository, "c.state='confirmed'")
    && str_contains($repository, 'r.privacy_erased_at IS NULL')
    && str_contains($repository, '(m.lesson_id IS NULL OR m.lesson_id=0)'));
$check('the deadline worker never replaces an existing introductory outcome',
    str_contains($repository, 'o.id IS NULL') && str_contains($worker, "'already_recorded'"));
$check('a stale classroom schedule is refused before completion',
    str_contains($worker, "'classroom_schedule_stale'") && str_contains($worker, '$classroom->starts_at_utc!==(string)$confirmation->starts_at_utc'));
$check('the default completion is audited with its assessment',
    str_contains($worker, "'intro_attendance.default_completed'")
    && str_contains($worker, "'intro-automatic-completion|'")
    && str_contains($worker, "'delivered_by_default_after_grace'"));
$check('a stalled continuation raises an operator alert instead of failing silently',
    str_contains($worker, "'intro_preparation_stalled'") && str_contains($worker, "MeetAlertService"));
$check('a wrongly completed introduction can be re-organized from the case',
    str_contains($view, 'private static function replacementIntroPanel')
    && str_contains($view, 'dzn-intro-reorganize')
    && str_contains($view, "'dzn_open' => 'intro'")
    && str_contains($view, 'no second payment is created'));
$check('the re-organize link prefills the intro dialog without inventing a slot',
    str_contains($view, "'dzn_intro_student'") && str_contains($view, "'dzn_intro_course'")
    && str_contains($view, "'dzn_intro_teacher'") && str_contains($view, "\$_GET['dzn_intro_' . \$field]"));
$check('the replacement booking command still creates no payment',
    str_contains($administrator, 'It never creates payment'));
$check('the operator runbook documents the ten-minute policy and the free replacement',
    str_contains($runbook, 'ends_at_utc + 600 s')
    && str_contains($runbook, 'Re-organize this introduction')
    && str_contains($runbook, 'intro_attendance.default_completed'));
$check('the contract runs in the PR gate', str_contains($gate, 'php platform/tests/intro-default-completion-contract.php'));

require __DIR__ . '/emergency-continuity-contract.php';
echo "Intro default completion contract passed\n";
