<?php
declare(strict_types=1);

/**
 * Contract: in-app administrator student account reset.
 *
 * The student-reset record action removes a Student's operational history
 * (requests, enrolments, terms, lessons, preparations, arrangements) inside the
 * reviewed purge classification while keeping the student row, WordPress
 * account, guardian grants, consents and preferences.
 */

$root = dirname(__DIR__, 2);
$read = static function (string $path) use ($root): string {
    $content = @file_get_contents($root . $path);
    if ($content === false) {
        fwrite(STDERR, "Missing file: {$path}\n");
        exit(1);
    }
    return $content;
};

$service = $read('/platform/src/Core/Application/StudentAccountResetService.php');
$registry = $read('/platform/src/Admin/RecordAction/RecordActionRegistry.php');
$controller = $read('/platform/src/Admin/Controller/StudentWorkspaceController.php');
$recordController = $read('/platform/src/Admin/RecordAction/RecordActionController.php');
$copy = $read('/platform/src/Admin/OperatorRefusalCopy.php');

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$assert(str_contains($service, 'final class StudentAccountResetService'), 'StudentAccountResetService must exist.');
$assert(str_contains($service, "private const VERSION = 'student-account-reset-v1';"), 'Service must declare its own version.');
$assert(str_contains($service, 'START TRANSACTION') && str_contains($service, 'ROLLBACK') && str_contains($service, 'COMMIT'), 'Reset must run in one transaction.');
$assert(str_contains($service, 'FOREIGN_KEY_CHECKS'), 'Reset must toggle FOREIGN_KEY_CHECKS.');
$assert(str_contains($service, 'FOR UPDATE'), 'Reset must re-check state under FOR UPDATE.');
$assert(str_contains($service, "'student.account_reset'"), 'Reset must record a student.account_reset audit event.');
$assert(str_contains($service, 'hash_hmac') && str_contains($service, 'wp_salt'), 'Audit event must carry a keyed idempotency digest.');
$assert(str_contains($service, "dzn_manage_students"), 'Reset must require the student management capability.');
$assert(!str_contains($service, 'wp_delete_user'), 'Reset must never delete a WordPress user.');
$assert(!preg_match('/DELETE\s+FROM\s+\{[^}]*students/s', $service), 'Reset must never delete the student row.');
$assert(!preg_match('/DELETE\s+FROM\s+[^;]*wp_users/i', $service), 'Reset must never delete a WordPress user row.');
$assert(str_contains($service, "'preserve' =>") && str_contains($service, "'purge' =>"), 'Reset must embed the reviewed purge/preserve classification.');
foreach (array('request_not_closed', 'request_already_erased', 'term_payment_recorded', 'lesson_already_started', 'lesson_reference_exists', 'preparation_not_terminal', 'arrangement_shared', 'arrangement_referenced', 'downstream_reference_exists') as $code) {
    $assert(str_contains($service, "'{$code}'"), "Service must hold refusal guard {$code}.");
    $assert(str_contains($copy, "'{$code}'"), "OperatorRefusalCopy must map refusal guard {$code}.");
    $assert(str_contains($recordController, "'{$code}'"), "RecordActionController must map refusal guard {$code}.");
}
$assert(str_contains($registry, "use Delnavazan\\Platform\\Core\\Application\\StudentAccountResetService;"), 'Registry must import the reset service.');
$assert(str_contains($registry, "'student-reset' => array("), 'Registry must define the student-reset action.');
$assert(str_contains($registry, "'student-reset' => self::run("), 'Registry must handle the student-reset action.');
$assert(str_contains($registry, "StudentAccountResetService())->reset("), 'Registry handler must call the reset service with the note.');
$assert(str_contains($registry, "self::field('note'"), 'Reset action must require an operator note field.');
$assert(str_contains($controller, "'student-deactivate', 'student-reactivate', 'student-archive', 'student-restore', 'student-reset'"), 'Student toolbar must render the reset button.');
$assert(str_contains($recordController, "'student_reset_note_invalid'"), 'RecordActionController must map the reset-note refusal.');

if ($failures !== array()) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "student-account-reset contract ok\n";
