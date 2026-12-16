<?php
/**
 * Source contract for the post-introductory enrolment recovery surface.
 *
 * The recovery surface is one Academy row action ("Resume enrolment") plus the attested
 * historical occurrence and the move-first-class corrections behind it. This contract pins
 * the durable operator-facing shape: the engine's six steps and closed action vocabulary,
 * an operator sentence for every new refusal code, the Teacher-side recorded history that
 * survives an empty pending list, and the Academy/admin entry points that own the commands.
 */
$root = dirname(__DIR__, 2);
$read = static function (string $path) use ($root): string {
    $full = $root . '/' . ltrim($path, '/');
    if (!is_readable($full)) throw new RuntimeException('missing file: ' . $path);
    return (string) file_get_contents($full);
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$contains = static function (string $haystack, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($haystack, $needle), $message . ': ' . $needle);
};
$phpFiles = static function (string $directory): array {
    $files = array();
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') $files[] = $file->getPathname();
    }
    sort($files);
    return $files;
};

$resume = $read('platform/src/Core/Application/PostIntroEnrolmentResumeService.php');
$controller = $read('platform/src/Admin/Controller/AcademyTabController.php');
$view = $read('platform/src/Admin/View/AcademyTabView.php');
$readService = $read('platform/src/Core/Application/AcademyTabReadService.php');
$admin = $read('platform/src/Admin/Controller/PostIntroAdminController.php');
$template = $read('theme/template-parts/teacher-portal/post-intro-outcomes.php');
$bridge = $read('theme/inc/platform-bridge.php');
$migrator = $read('platform/src/Core/Infrastructure/Migration/Migrator.php');

// 1. One engine with six named steps.
$contains($resume, array(
    "public const STEP_INSPECT = 'inspect';",
    "public const STEP_PREPARATION = 'preparation';",
    "public const STEP_INVITATION = 'invitation';",
    "public const STEP_RESERVATION = 'reservation';",
    "public const STEP_CHECKOUT = 'checkout';",
    "public const STEP_ACTIVATION = 'activation';",
), 'the resume engine must declare its six step constants');

// 2. One closed action vocabulary.
$contains($resume, array(
    'prepare_continuation',
    'retry_preparation',
    'repair_invitation',
    'resend_invitation',
    'resolve_slot',
    'reopen_payment_window',
    'close_stale_checkout',
    'resume_activation',
), 'the recovery action vocabulary must stay closed');
$assert(str_contains($resume, "'correlation_id' => \$correlationId"), 'every resume result must carry its correlation id');

// 3. Every new refusal code carries an operator sentence in the admin layer (the same quote
// scan the operator-refusal ratchet uses: the code must be quoted somewhere under src/Admin).
$adminSource = '';
foreach ($phpFiles($root . '/platform/src/Admin') as $file) $adminSource .= (string) file_get_contents($file);
$quoted = static function (string $code) use ($adminSource): bool {
    return str_contains($adminSource, "'" . $code . "'") || str_contains($adminSource, '"' . $code . '"');
};
foreach (array(
    'intro_occurrence_history_locked',
    'historical_occurrence_evidence_missing',
    'intro_occurrence_attestation_date_required',
    'intro_occurrence_attestation_time_required',
    'intro_occurrence_attestation_outcome_required',
    'intro_occurrence_attestation_out_of_order',
    'intro_occurrence_attestation_time_invalid',
    'intro_occurrence_attestation_audit_failed',
    'first_regular_class_date_required',
    'first_regular_class_time_required',
    'first_regular_class_not_found',
    'first_regular_slot_not_future',
    'continuation_slot_wall_date_required',
    'continuation_slot_wall_time_required',
    'commercial_pattern_wall_date_required',
    'commercial_pattern_wall_time_required',
    'commercial_pattern_not_active',
    'commercial_pattern_claims_exist',
    'post_intro_resume_lock_unavailable',
    'post_intro_resume_in_progress',
    'post_intro_resume_failed',
    'checkout_sessions_stale',
    'post_intro_activation_required',
    'post_intro_slot_unresolved',
) as $code) {
    $assert($quoted($code), 'the operator must receive a sentence for: ' . $code);
}

// 4. The Teacher portal keeps the recorded outcome history even when nothing is pending, and
// renders it outside the pending-items guard.
$assert(str_contains($template, '! $items && ! $recorded'), 'the outcome section must stay when recorded history exists');
$itemsEnd = strpos($template, '<?php endif; ?>');
$historyAt = strpos($template, 'dzn-tp-outcome-history');
$assert(is_int($itemsEnd) && is_int($historyAt) && $historyAt > $itemsEnd, 'the recorded history must render outside the pending-items guard');

// 5. Pending outcome cards keep the booked slot timezone while recorded outcomes render in the
// Teacher's own timezone.
$contains($bridge, array(
    '$outcome_row->schedule_timezone',
    '$recorded_row->starts_at_utc, $teacher_timezone',
), 'recorded outcomes must use the Teacher timezone and pending cards their slot timezone');

// 6. The Academy tab and the Post-intro automation page own the same three corrections and the
// attempt history, and the migration fast path knows recovery diagnostics 099.
$contains($controller, array('resume_enrolment', 'attest_intro_occurrence', 'move_first_class'), 'the Academy controller must own the three recovery commands');
$contains($view, array(
    'data-dzn-academy-open="resume"',
    'dzn-academy-resume',
    'dzn-academy-move-first-class',
    'dzn-academy-attest-occurrence',
    'dzn-academy-attempts',
    'Resume enrolment',
), 'the Academy view must render the resume action, the dialogs and the attempt history');
$contains($readService, array('resumeEligible', 'recentAttempts'), 'the Academy read model must expose resume eligibility and the recent attempts');
$contains($admin, array(
    'attest_intro_occurrence',
    'recoveryAttemptsForPreparation',
    'dzn-post-intro-attempts',
    'occurrence_attested',
    'first_class_moved',
), 'the Post-intro automation page must own the corrections and show the attempt table');
$assert(str_contains($migrator, "in_array( '099_post_intro_recovery_diagnostics', \$completed, true )"), 'the migration fast path must know recovery diagnostics 099');

echo "Post-intro enrolment recovery contract passed.\n";
