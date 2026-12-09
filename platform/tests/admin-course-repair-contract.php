<?php
declare(strict_types=1);

/**
 * Administrator Course repair for a post-introductory lineage that was
 * committed to the introductory Course instead of the standard Course.
 *
 * The repair must stay narrow: prepared/checkout_pending only, no offer, no
 * Term, no lesson, same Student/Teacher, same instrument, target is an active
 * standard Course; it updates the operative arrangement and enrolment and
 * records one audit event. The Course continuity guard itself is not weakened.
 */

$root = dirname(__DIR__, 2);
$fail = static function (string $message): void {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

$servicePath = $root . '/platform/src/Core/Application/AdministratorCourseRepairService.php';
$continuationPath = $root . '/platform/src/Core/Application/PostIntroContinuationService.php';
$guardPath = $root . '/platform/src/Core/Application/PostIntroCourseContinuity.php';

foreach (array($servicePath, $continuationPath, $guardPath) as $path) {
    if (!is_file($path)) {
        $fail('missing source file: ' . $path);
    }
}

$service = (string) file_get_contents($servicePath);
$continuation = (string) file_get_contents($continuationPath);
$guard = (string) file_get_contents($guardPath);

foreach (array(
    'dzn_manage_post_intro_automation',
    'dzn_finalize_service_arrangements',
    'dzn_convert_service_arrangements_to_enrolments',
) as $capability) {
    if (strpos($service, $capability) === false) {
        $fail('repair service does not require capability ' . $capability);
    }
}

if (strpos($service, 'public function repair(string $preparationUid, int $administratorId, string $note, string $idempotencyKey): array') === false) {
    $fail('repair service signature is missing');
}
if (strpos($service, "array('prepared', 'checkout_pending')") === false) {
    $fail('repair service does not restrict the preparation state');
}
if (strpos($service, "course_repair_offer_exists") === false) {
    $fail('repair service does not refuse an existing offer');
}
if (strpos($service, "course_repair_term_exists") === false) {
    $fail('repair service does not refuse an existing Term or lesson');
}
if (strpos($service, "course_repair_target_not_standard") === false) {
    $fail('repair service does not require an active standard target Course');
}
if (strpos($service, "course_repair_instrument_conflict") === false) {
    $fail('repair service does not require the same instrument');
}
if (strpos($service, "UPDATE {\$domain}accepted_service_arrangements SET course_id=%d") === false) {
    $fail('repair service does not correct the accepted arrangement Course');
}
if (strpos($service, "UPDATE {\$domain}enrolments SET course_id=%d") === false) {
    $fail('repair service does not correct the enrolment Course');
}
if (strpos($service, "post_intro.course_repaired") === false) {
    $fail('repair service does not record the repair audit event');
}

if (strpos($service, "\$auditTable = \$domain . 'platform_audit_events';") === false) {
    $fail('repair service does not target the dzn-prefixed audit table');
}
if (strpos($service, "administrator-course-repair:") === false) {
    $fail('repair service does not derive an idempotent audit key');
}
if (strpos($service, "'changed' => true") === false || strpos($service, "'changed' => \$changed") === false) {
    $fail('repair service does not report whether it changed the lineage');
}

if (strpos($guard, "continuation_course_conflict") === false) {
    $fail('Course continuity guard lost its refusal code');
}
if (strpos($continuation, 'PostIntroCourseContinuity::assertAligned') === false) {
    $fail('continuation path no longer calls the Course continuity guard');
}

$assessmentPath = $root . '/platform/src/Core/Application/EnrolmentConversionAssessment.php';
$assessment = is_file($assessmentPath) ? (string) file_get_contents($assessmentPath) : '';
if (strpos($assessment, 'self::courseAgrees($a,$v)') === false) {
    $fail('conversion assessment does not tolerate the audited Course repair');
}
if (strpos($assessment, "event_type='post_intro.course_repaired'") === false
    || strpos($assessment, "(int)(\$data['from_course_id']??0)===\$from") === false
    || strpos($assessment, "(int)(\$data['to_course_id']??0)===\$to") === false) {
    $fail('Course repair tolerance is not gated on the recorded repair evidence');
}

fwrite(STDOUT, "PASS: administrator Course repair is narrow, audited and keeps the continuity guard\n");
