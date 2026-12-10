<?php
declare(strict_types=1);

/**
 * Administrator-attested continuation case bootstrap.
 *
 * The admin send-link route must be able to open the canonical continuation case for a
 * prepared introduction when the Student never recorded a decision. It must use the same
 * append-only case/decision/reservation records as the Student route, with an explicit
 * administrator authority basis, and it must not weaken the Course continuity guard.
 */

$root = dirname(__DIR__, 2);
$fail = static function (string $message): void {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$servicePath = $root . '/platform/src/Core/Application/CanonicalContinuationService.php';
$continuationPath = $root . '/platform/src/Core/Application/PostIntroContinuationService.php';
$validatorPath = $root . '/platform/src/Core/Application/CanonicalContinuationValidator.php';

foreach (array($servicePath, $continuationPath, $validatorPath) as $path) {
    if (!is_file($path)) {
        $fail('missing source file: ' . $path);
    }
}

$service = (string) file_get_contents($servicePath);
$continuation = (string) file_get_contents($continuationPath);
$validator = (string) file_get_contents($validatorPath);

if (strpos($service, 'public function continueAsAdministrator(int $introLessonId,array $input,string $key):array') === false) {
    $fail('CanonicalContinuationService::continueAsAdministrator is missing');
}
if (strpos($service, "'operation'=>'administrator_continuation'") === false) {
    $fail('administrator continuation idempotency operation is missing');
}
if (strpos($service, "recordDecision(\$case,CanonicalContinuationRule::DECISION_CONTINUE,'administrator',\$evidence,'administrator',null,null") === false) {
    $fail('administrator continuation decision is not recorded with source/basis administrator');
}
if (strpos($service, 'openCase($context,CanonicalContinuationRule::DECISION_CONTINUE,$now,$actor,$ongoingCourseId)') === false) {
    $fail('administrator continuation does not open the canonical case');
}
if (strpos($service, 'holdFirstRegularSlot($case,$decisionId,$slot,$context,$now,$actor)') === false) {
    $fail('administrator continuation does not hold the authorised first slot');
}
if (strpos($service, 'CAPABILITY_ADMIN') === false) {
    $fail('administrator continuation does not require the canonical continuation capability');
}

if (strpos($continuation, '(new CanonicalContinuationService())->continueAsAdministrator(') === false) {
    $fail('admin send-link route does not open a canonical case when none exists');
}
if (strpos($continuation, "'ongoing_course_id' => (int) \$preparation->standard_course_id") === false) {
    $fail('admin case open does not target the preparation standard Course');
}
if (strpos($continuation, "'evidence_channel' => 'staff_record'") === false) {
    $fail('admin case open does not record staff evidence');
}
if (substr_count($continuation, "throw new \\RuntimeException('continuation_case_missing')") > 1) {
    $fail('admin send-link has more than one continuation_case_missing guard');
}

if (strpos($validator, "'administrator'") === false) {
    $fail('canonical continuation validator does not allow administrator authority');
}
if (strpos($validator, "'student','teacher','administrator'") === false) {
    $fail('canonical continuation validator does not allow administrator decisions');
}

// An introduction that has left the legacy model can never validate again, so the operator's own
// closure must still work: the refusal is recorded as an audited override instead of trapping the
// case forever. The command payload is digested before the guard, so replay semantics are unchanged.
if (substr_count($service, 'canonical_continuation_integrity_conflict') < 2) {
    $fail('admin continuation closure must tolerate an inconsistent aggregate instead of trapping the case');
}
foreach (array(
    'canonical_continuation.inconsistent_case_closed',
    'continuation_override_audit_failed',
    "'aggregate_conflict'=>\$aggregateConflict",
) as $needle) {
    if (strpos($service, $needle) === false) {
        $fail('admin continuation override is missing ' . $needle);
    }
}

// A post-delivery decision must survive the booking's terminal confirmation state: an introduction
// that ended or was cancelled still has its booking record, and the case must remain closable.
$repositoryPath = dirname(__DIR__) . '/src/Core/Infrastructure/Repository/CanonicalContinuationRepository.php';
$repository = is_file($repositoryPath) ? (string) file_get_contents($repositoryPath) : '';
if (strpos($service, 'recordedIntroBooking') === false || strpos($repository, 'function recordedIntroBooking') === false) {
    $fail('an ended or cancelled introduction must still be closable through its recorded booking');
}

// A rebooked introduction legitimately owns a second accepted arrangement for the same
// Student/Teacher/Course pair. The booking that produced the introduction is the exact identity,
// so it is resolved first instead of failing closed on the pair-wide count.
if (strpos($service, 'acceptedArrangementsForBooking') === false || strpos($repository, 'function acceptedArrangementsForBooking') === false) {
    $fail('a rebooked introduction must resolve its own booking arrangement before the pair-wide ambiguity is raised');
}

fwrite(STDOUT, "PASS: administrator continuation case bootstrap is wired to the canonical records\n");
