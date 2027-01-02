<?php
/**
 * Disposable WordPress/MariaDB runtime proof for the teacher statement read seam and download.
 *
 * It builds real statements through the canonical statement authority (`TeacherStatementService`)
 * from real recorded snapshots, payability and golden-hour facts, links real authenticated Teacher
 * principals, and proves the teacher-scoped read seam. It then emits the cookies and nonces the
 * companion shell wrapper uses to exercise the real `admin-post.php` download handler end to end
 * (success, cross-teacher denial, invalid nonce and unauthenticated access).
 *
 * Run with: DZN_TEACHER_STATEMENT_RUNTIME_TEST=authority wp eval-file ... --user=1
 */
if (getenv('DZN_TEACHER_STATEMENT_RUNTIME_TEST') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Teacher statement runtime refused.\n");
    exit(1);
}
require __DIR__ . '/phase-2a2u-fixture.php';

use Delnavazan\Platform\Core\Application\{AdminAttendanceConfirmationService, CanonicalAttendanceIntakeService, CanonicalLessonAuthorityService, CanonicalLessonDeliveryService};
use Delnavazan\Platform\Core\Application\Finance\{DeliveryFinancePropagationService, FinancePolicyService, FinanceReconciliationService, GoldenHourPolicyService, GoldenHourRule, LessonFinanceSnapshotService, LessonPayabilityService, TeacherStatementService};
use Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney;
use Delnavazan\Platform\Core\Application\Finance\Read\TeacherStatementReadService;
use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceStatementIntegrity;
use Delnavazan\Platform\Core\Application\Diagnostics\WorkerHealthService;
use Delnavazan\Platform\Core\Application\Finance\Statements\{TeacherStatementEmailService,TeacherStatementPaymentService,TeacherStatementReversalService};

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$fixture = get_option('dzn_phase_2a2j_fixture');
dzn_u_fix_assert(is_array($fixture) && count($fixture['sources'] ?? array()) >= 8, 'Phase-J production fixture required');
wp_set_current_user(1);
dzn_u_fix_reset();

$policies = new FinancePolicyService();
$snapshots = new LessonFinanceSnapshotService();
$payability = new LessonPayabilityService();
$statements = new TeacherStatementService();
$payments = new TeacherStatementPaymentService();
$read = new TeacherStatementReadService();

/** Create a real authenticated Teacher principal (active onboarding, WP user and link). */
function dzn_ts_link_teacher(int $teacherId, string $slug): int {
    global $wpdb; $p = $wpdb->prefix . 'dzn_'; $at = gmdate('Y-m-d H:i:s');
    if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_onboarding_states WHERE teacher_id=%d", $teacherId)) === 0) {
        $wpdb->insert($p . 'teacher_onboarding_states', array(
            'teacher_id' => $teacherId, 'state' => 'active', 'readiness_state' => 'ready',
            'version' => 1, 'created_at' => $at, 'updated_at' => $at, 'created_by' => 1, 'updated_by' => 1,
        ));
    }
    $userId = wp_insert_user(array(
        'user_login' => $slug, 'user_pass' => wp_generate_password(32, true, true),
        'user_email' => $slug . '@teacher-statement-runtime.invalid', 'role' => 'dzn_teacher',
    ));
    if (is_wp_error($userId)) throw new RuntimeException('principal user creation failed: ' . $userId->get_error_message());
    if ($wpdb->insert($p . 'teacher_principal_links', array(
        'teacher_id' => $teacherId, 'wordpress_user_id' => (int) $userId, 'status' => 'active',
        'linked_at' => $at, 'linked_by' => 1,
    )) !== 1) throw new RuntimeException('principal link creation failed: ' . $wpdb->last_error);
    // The teacher principal projection must agree with the active link for schema verification.
    $wpdb->update($p . 'teachers', array('wordpress_user_id' => (int) $userId), array('id' => $teacherId));
    return (int) $userId;
}

$suffix = strtolower(substr(hash('sha256', (string) microtime(true) . wp_generate_uuid4()), 0, 10));

// Two independent Teachers: A owns the statement, B must never read it.
$chainA = dzn_u_fix_chain($fixture);
$chainB = dzn_u_fix_chain($fixture);
$teacherA = (int) $chainA['teacher_id'];
$teacherB = (int) $chainB['teacher_id'];
// The chain provisions a UTC availability profile; align the Teacher row so the canonical
// teacher-authority join (profile timezone = teacher timezone) resolves.
$wpdb->update($p . 'teachers', array('timezone' => 'UTC'), array('id' => $teacherA));
$wpdb->update($p . 'teachers', array('timezone' => 'UTC'), array('id' => $teacherB));

// The availability evaluator requires an active/ready onboarding row, so link both principals
// before any occurrence is scheduled.
$userA = dzn_ts_link_teacher($teacherA, 'ts-teacher-a-' . $suffix);
$userB = dzn_ts_link_teacher($teacherB, 'ts-teacher-b-' . $suffix);

// Enable a real golden-hour policy (all-day window at 20%) so bonuses are actually captured.
(new GoldenHourPolicyService())->save(GoldenHourRule::GLOBAL_IRAN_KEY, array(
    'enabled' => true, 'timezone' => 'Asia/Tehran', 'weekdays' => array(1, 2, 3, 4, 5, 6, 7),
    'start' => '00:00', 'end' => '24:00', 'bonus_percentage' => 20,
    'effective_from' => gmdate('Y-m-d H:i:s', time() - 86400),
));

// Three real canonical occurrences: two delivered (payable), one teacher non-delivery (non-payable).
$payableA = dzn_u_fix_occurrence($chainA, $fixture, 'ts-a-1', 2, 1);
$payableA2 = dzn_u_fix_occurrence($chainA, $fixture, 'ts-a-2', 2, 1);
$nonPayable = dzn_u_fix_occurrence($chainA, $fixture, 'ts-a-3', 2, 1);

dzn_u_fix_rate($teacherA, array(
    'scope_kind' => 'teacher', 'course_scope_id' => 0, 'amount_minor' => 12000, 'currency' => 'TOM',
    'effective_from' => gmdate('Y-m-d H:i:s', time() - 3600), 'compensation_basis' => 'per_session',
), 'ts-rate-a');

$occurrences = array($payableA, $payableA2, $nonPayable);
$periodStart = gmdate('Y-m-d H:i:s', min(strtotime((string) $payableA['starts_at_utc']), strtotime((string) $payableA2['starts_at_utc']), strtotime((string) $nonPayable['starts_at_utc'])) - 3600);
$periodEnd = gmdate('Y-m-d H:i:s', max(strtotime((string) $payableA['ends_at_utc']), strtotime((string) $payableA2['ends_at_utc']), strtotime((string) $nonPayable['ends_at_utc'])));
dzn_u_fix_settle($occurrences);
dzn_u_fix_assert(strtotime($periodEnd . ' UTC') < time(), 'the statement period must have elapsed');

// The scheduling helper releases capacity after each occurrence, so the canonical anchor is the
// recorded delivery outcome. Two delivered occurrences are payable; a teacher non-delivery with its
// academy obligation is non-payable.
$outA = dzn_u_fix_outcome($payableA, 'delivered', 'ts-a-1', 'authorised');
$outA2 = dzn_u_fix_outcome($payableA2, 'delivered', 'ts-a-2', 'authorised');
$outNon = dzn_u_fix_outcome($nonPayable, 'teacher_non_delivery', 'ts-a-3', 'authorised');
dzn_u_fix_complete($payableA, 'ts-a-1');
dzn_u_fix_complete($payableA2, 'ts-a-2');
(new CanonicalLessonAuthorityService())->cancel((int) $nonPayable['lesson_id'], 'authorised', dzn_u_fix_evidence('ts-cancel'), dzn_u_fix_key('ts-cancel'));

foreach ($occurrences as $index => $occurrence) {
    $snapshots->capture((int) $occurrence['lesson_id'], dzn_u_fix_key('ts-cap-' . $index));
    $payability->evaluate((int) $occurrence['lesson_id'], dzn_u_fix_key('ts-eval-' . $index));
}

// Record the statement-timezone policy the issue gate requires.
$policies->record('FINANCE_STATEMENT_TIMEZONE', array(
    'policy_value' => 'Australia/Brisbane', 'value_type' => 'timezone',
    'effective_from' => gmdate('Y-m-d H:i:s', time() - 7200),
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'ts-tz-policy', 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_u_fix_key('ts-tz-policy'));

// Draft and issue through the real statement authority.
$draft = $statements->draft($teacherA, $periodStart, $periodEnd, dzn_u_fix_key('ts-draft'));
$statementId = (int) $draft['statement_id'];
dzn_u_fix_assert($statementId > 0, 'draft statement required');
$issued = $statements->issue($statementId, dzn_u_fix_key('ts-issue'));
dzn_u_fix_assert((string) $issued['state'] === 'issued', 'statement must be issued');

// An issued statement keeps its recorded line: a payability override of one of its Lessons is refused
// with the statement-supersession rule and the recorded line set does not move.
$issuedLines = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}finance_statement_lines WHERE statement_id=%d ORDER BY id", $statementId), ARRAY_A);
dzn_u_fix_refused(fn() => $payability->override((int) $payableA2['lesson_id'], 'non_payable', 'operator_decision', array(
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'ts-override-issued', 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_u_fix_key('ts-override-issued')), 'statement_supersession_required', 'an override of a Lesson an issued statement records');
dzn_u_fix_assert($issuedLines === $wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}finance_statement_lines WHERE statement_id=%d ORDER BY id", $statementId), ARRAY_A), 'a refused override must not change an issued statement line');

// Multiple lessons: two payable (with golden-hour bonus) and one non-payable.
$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statements WHERE id=%d", $statementId));
dzn_u_fix_assert((int) $row->total_line_count === 3, 'statement must carry exactly three lesson lines');
dzn_u_fix_assert((int) $row->payable_line_count === 2 && (int) $row->non_payable_line_count === 1, 'statement must carry two payable and one non-payable line');
dzn_u_fix_assert((int) $row->payable_amount_minor === 28800, 'two 12000-base lines with a 20% bonus must total 28800 minor units');

/* ---------------------------------------------------------------- teacher A: own statements + lines */
wp_set_current_user($userA);
$own = $read->ownStatements();
$ownIds = array_map(static fn(array $s): int => (int) $s['statement_id'], $own);
dzn_u_fix_assert(in_array($statementId, $ownIds, true), 'Teacher A must see their own statement');

$lines = $read->statementLines($statementId, true);
dzn_u_fix_assert(count($lines) === 3, 'Teacher A must read all three recorded lesson lines');
$payableSum = 0; $bonusSeen = 0;
foreach ($lines as $line) {
    dzn_u_fix_assert(is_int($line['base_amount_minor']) && is_int($line['bonus_amount_minor']) && is_int($line['line_amount_minor']), 'line amounts must be integers');
    dzn_u_fix_assert($line['base_amount_minor'] + $line['bonus_amount_minor'] === $line['line_amount_minor'], 'base + bonus must equal the recorded line amount');
    if ($line['disposition'] === 'payable') {
        $payableSum += $line['line_amount_minor'];
        $bonusSeen += $line['bonus_amount_minor'];
    } else {
        dzn_u_fix_assert($line['line_amount_minor'] === 0 && $line['base_amount_minor'] === 0 && $line['bonus_amount_minor'] === 0, 'a non-payable line must record zero amounts');
    }
}
dzn_u_fix_assert($payableSum === (int) $row->payable_amount_minor, 'the displayed payable lines must reconcile to the recorded total');
dzn_u_fix_assert($bonusSeen > 0, 'the payable lines must carry the recorded golden-hour bonus');

/* ---------------------------------------------------------------- teacher B: cross-teacher denial */
wp_set_current_user($userB);
$ownB = array_map(static fn(array $s): int => (int) $s['statement_id'], $read->ownStatements());
dzn_u_fix_assert(!in_array($statementId, $ownB, true), 'Teacher B must not see Teacher A statement');
$denied = false;
try { $read->statementLines($statementId); } catch (\Throwable $e) { $denied = true; }
dzn_u_fix_assert($denied, 'Teacher B must be denied Teacher A statement lines');

/* ---------------------------------------------------------------- line owner binding */
// A recorded line that names another Teacher is an ownership conflict. The admin proof refuses it, the
// teacher read seam never hands those lines to any Teacher, and the administrator can diagnose it with
// identity only — no amount is ever read.
$ownerLineId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_statement_lines WHERE statement_id=%d ORDER BY line_sequence,id LIMIT 1", $statementId));
$ownerLineTeacher = (int) $wpdb->get_var($wpdb->prepare("SELECT teacher_id FROM {$p}finance_statement_lines WHERE id=%d", $ownerLineId));
dzn_u_fix_assert($ownerLineId > 0 && $ownerLineTeacher === $teacherA, 'the fixture line must start owned by Teacher A');
$wpdb->update($p . 'finance_statement_lines', array('teacher_id' => $teacherB), array('id' => $ownerLineId));
$ownerProof = ''; try { FinanceStatementIntegrity::assertTotals($statementId); } catch (\Throwable $e) { $ownerProof = trim($e->getMessage()); }
dzn_u_fix_assert($ownerProof === 'statement_owner_mismatch', 'the admin proof must refuse a statement line owned by another Teacher');
wp_set_current_user($userA);
$ownerRead = ''; try { $read->statementLines($statementId, true); } catch (\Throwable $e) { $ownerRead = trim($e->getMessage()); }
dzn_u_fix_assert($ownerRead === 'statement_owner_mismatch', 'Teacher A must never read a line that names Teacher B');
$ownerRows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_statement_lines WHERE statement_id=%d AND teacher_id=%d", $statementId, $teacherB));
dzn_u_fix_assert($ownerRows === 1, 'the foreign line is still recorded, so the refusal is a proof failure and never a silent drop');
wp_set_current_user(1);
$ownership = $read->ownershipMismatches($teacherA);
dzn_u_fix_assert(count($ownership) === 1 && (int) $ownership[0]['statement_id'] === $statementId, 'the admin diagnosis must name the conflicting statement');
dzn_u_fix_assert($ownership[0]['mismatched_line_count'] === 1 && $ownership[0]['mismatched_line_teacher_ids'] === array($teacherB), 'the admin diagnosis must name the foreign line owner');
foreach (array('payable_amount_minor', 'line_amount_minor', 'amount_minor', 'rate_amount_minor') as $amountKey) {
    dzn_u_fix_assert(!array_key_exists($amountKey, $ownership[0]), 'the admin ownership diagnosis must carry no amount: ' . $amountKey);
}
$wpdb->update($p . 'finance_statement_lines', array('teacher_id' => $ownerLineTeacher), array('id' => $ownerLineId));
FinanceStatementIntegrity::assertTotals($statementId);
wp_set_current_user($userA);
dzn_u_fix_assert(count($read->statementLines($statementId, true)) === 3, 'restoring the recorded owner must restore the teacher read');

// An invalid statement id must be denied for the owner too.
wp_set_current_user($userA);
$invalidDenied = false;
try { $read->statementLines(99999999); } catch (\Throwable $e) { $invalidDenied = true; }
dzn_u_fix_assert($invalidDenied, 'an unknown statement id must be denied');

/* ---------------------------------------------------------------- teacher self-service statement email */
// The Teacher principal holds no finance-admin authority, yet must enqueue and read their own statement.
$email = new TeacherStatementEmailService();
wp_set_current_user($userA);
dzn_u_fix_assert(!current_user_can('dzn_view_finance_authority'), 'a Teacher must not hold the finance-admin view capability');
$ownStatement = $read->ownStatement($statementId);
dzn_u_fix_assert((int) $ownStatement['statement_id'] === $statementId, 'Teacher A must read their own statement without finance-admin authority');

$adminSeamRefused = false;
try { $email->enqueue($statementId); } catch (\Throwable $e) { $adminSeamRefused = true; }
dzn_u_fix_assert($adminSeamRefused, 'the administrator enqueue seam must stay capability-protected for a Teacher');

$queued = $email->enqueueOwn($statementId);
dzn_u_fix_assert(($queued['queued'] ?? null) === true, 'Teacher A must be able to enqueue their own statement');
dzn_u_fix_assert((string) $queued['reason'] === 'queued' && (string) $queued['state'] === 'pending', 'a fresh self-service enqueue must be pending');
dzn_u_fix_assert((int) ($queued['intent_id'] ?? 0) > 0 && !array_key_exists('ok', $queued), 'the enqueue outcome must carry the intent id and no ok key');
dzn_u_fix_assert(TeacherStatementEmailService::uiStatus($queued) === 'queued', 'the teacher self-service action must report queued on success');

$replay = $email->enqueueOwn($statementId);
dzn_u_fix_assert(($replay['queued'] ?? null) === true && (string) $replay['reason'] === 'already_queued', 'a replay must report the existing intent');
dzn_u_fix_assert((int) $replay['intent_id'] === (int) $queued['intent_id'] && TeacherStatementEmailService::uiStatus($replay) === 'queued', 'a replay must reuse the same intent and still report queued');
$intents = static fn(): int => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_statement_email_intents WHERE statement_id=%d", $statementId));
dzn_u_fix_assert($intents() === 1, 'a replayed enqueue must never create a second email intent');

// The worker must deliver a Teacher-created intent through the teacher-scoped seam, not admin authority.
$delivered = static fn() => true;
add_filter('pre_wp_mail', $delivered, 10, 1);
wp_set_current_user($userA);
$run = $email->processDue(5);
remove_filter('pre_wp_mail', $delivered, 10);
dzn_u_fix_assert((int) ($run['transport_accepted'] ?? 0) >= 1, 'the worker must deliver the teacher self-service intent');
$intent = (array) $wpdb->get_row($wpdb->prepare("SELECT state,attempt_count,transport_accepted_at,delivered_at FROM {$p}finance_statement_email_intents WHERE statement_id=%d", $statementId));
dzn_u_fix_assert((string) ($intent['state'] ?? '') === 'transport_accepted', 'the delivered intent must record transport acceptance');
dzn_u_fix_assert($intent['transport_accepted_at'] !== null && $intent['delivered_at'] === null, 'transport acceptance is not delivery');
dzn_u_fix_assert((int) $intent['attempt_count'] === 1, 'one delivery attempt must be recorded');

$afterSend = $email->enqueueOwn($statementId);
dzn_u_fix_assert(($afterSend['queued'] ?? null) === true && (string) $afterSend['reason'] === 'already_transport_accepted', 'a replay after acceptance must not queue another email');
dzn_u_fix_assert($intents() === 1, 'a replay after acceptance must never create a second email intent');

// The actual statement-email worker callback must fail health on a retryable batch result.
$wpdb->update($p . 'finance_statement_email_intents', array(
    'state' => 'retryable', 'next_attempt_at' => gmdate('Y-m-d H:i:s'), 'lease_token_digest' => null,
    'lease_expires_at' => null, 'transport_accepted_at' => null,
), array('statement_id' => $statementId));
$mailFailure = static fn() => false;
add_filter('pre_wp_mail', $mailFailure, 10, 1);
do_action(\Delnavazan\Platform\Integrations\TeacherStatementEmailWorker::HOOK);
remove_filter('pre_wp_mail', $mailFailure, 10);
$statementEmailHealth = null;
foreach ((new WorkerHealthService())->inventory() as $workerRow) {
    if ($workerRow['hook'] === \Delnavazan\Platform\Integrations\TeacherStatementEmailWorker::HOOK) $statementEmailHealth = $workerRow;
}
dzn_u_fix_assert($statementEmailHealth !== null && $statementEmailHealth['state'] === 'failed' && $statementEmailHealth['last_worker_outcome'] === 'failed' && $statementEmailHealth['last_error_code'] === 'dzn_teacher_statement_email_retryable' && $statementEmailHealth['last_callback_completed_at'] !== null, 'statement email worker callback must record a retryable batch result as failed health evidence');
$wpdb->update($p . 'finance_statement_email_intents', array(
    'state' => 'transport_accepted', 'next_attempt_at' => gmdate('Y-m-d H:i:s'), 'lease_token_digest' => null,
    'lease_expires_at' => null, 'transport_accepted_at' => gmdate('Y-m-d H:i:s'),
), array('statement_id' => $statementId));

// Another Teacher must never read or enqueue this statement, and no intent may be created for it.
wp_set_current_user($userB);
$foreignOwnRead = false;
try { $read->ownStatement($statementId); } catch (\Throwable $e) { $foreignOwnRead = true; }
dzn_u_fix_assert($foreignOwnRead, 'Teacher B must not read Teacher A statement through the own-statement seam');
$foreignEmail = $email->enqueueOwn($statementId);
dzn_u_fix_assert(($foreignEmail['queued'] ?? null) === false && (string) $foreignEmail['reason'] === 'statement_not_found', 'Teacher B must not enqueue Teacher A statement');
dzn_u_fix_assert($foreignEmail['intent_id'] === null && TeacherStatementEmailService::uiStatus($foreignEmail) === 'failed', 'a refused cross-teacher enqueue must report failed and carry no intent');
dzn_u_fix_assert($intents() === 1, 'a refused cross-teacher enqueue must never create an intent');

// The disposable run keeps no delivery intent; the recorded statement evidence stays untouched.
$wpdb->query($wpdb->prepare("DELETE FROM {$p}finance_statement_email_attempts WHERE intent_id IN (SELECT id FROM {$p}finance_statement_email_intents WHERE statement_id=%d)", $statementId));
$wpdb->query($wpdb->prepare("DELETE FROM {$p}finance_statement_email_intents WHERE statement_id=%d", $statementId));

/* ---------------------------------------------------------------- paid status */
wp_set_current_user($userA);
$before = $read->statementLines($statementId, true);
wp_set_current_user(1); // an administrator records the settlement
$payment = $payments->record($statementId, array(
    'paid_at' => gmdate('Y-m-d H:i:s'), 'method_code' => 'manual_bank_transfer',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'ts-payment-' . $suffix,
), dzn_u_fix_key('ts-payment'));
dzn_u_fix_assert((string) $payment['state'] === 'paid', 'the statement must be recorded paid');
$paidShape = $wpdb->get_row($wpdb->prepare("SELECT state FROM {$p}finance_statements WHERE id=%d", $statementId));
dzn_u_fix_assert((string) $paidShape->state === 'paid', 'the statement state must be paid');
wp_set_current_user($userA);
$paidLines = $read->statementLines($statementId, true);
dzn_u_fix_assert($paidLines === $before, 'settlement must not alter the recorded statement lines');

/* ---------------------------------------------------------------- historical immutability */
// A later rate change must not alter the issued statement's recorded lines.
wp_set_current_user(1);
dzn_u_fix_rate($teacherA, array(
    'scope_kind' => 'teacher', 'course_scope_id' => 0, 'amount_minor' => 999999, 'currency' => 'TOM',
    'effective_from' => gmdate('Y-m-d H:i:s', time() + 3600), 'compensation_basis' => 'per_session',
), 'ts-rate-a-later');
wp_set_current_user($userA);
$after = $read->statementLines($statementId, true);
dzn_u_fix_assert($after === $before, 'a later rate change must not alter the issued statement lines');

/* ---------------------------------------------------------------- payability re-derivation and the audited operator control */
// A delivery outcome change is a canonical fact: the delivery authority re-derives payability
// append-only, and the audited operator override is the only way a pending review is resolved.
wp_set_current_user(1);
$chainC = dzn_u_fix_chain($fixture);
$teacherC = (int) $chainC['teacher_id'];
$wpdb->update($p . 'teachers', array('timezone' => 'UTC'), array('id' => $teacherC));
$userC = dzn_ts_link_teacher($teacherC, 'ts-teacher-c-' . $suffix);
dzn_u_fix_assert($userC > 0, 'the re-derivation Teacher principal must exist');
dzn_u_fix_rate($teacherC, array(
    'scope_kind' => 'teacher', 'course_scope_id' => 0, 'amount_minor' => 12000, 'currency' => 'TOM',
    'effective_from' => gmdate('Y-m-d H:i:s', time() - 3600), 'compensation_basis' => 'per_session',
), 'ts-rate-c');
$reDerived = dzn_u_fix_occurrence($chainC, $fixture, 'ts-c-1', 2, 1);
dzn_u_fix_settle(array($reDerived));
dzn_u_fix_outcome($reDerived, 'delivered', 'ts-c-1', 'authorised');
dzn_u_fix_complete($reDerived, 'ts-c-1');
$reDeriveLesson = (int) $reDerived['lesson_id'];
$snapshots->capture($reDeriveLesson, dzn_u_fix_key('ts-cap-c'));
$firstEvaluation = $payability->evaluate($reDeriveLesson, dzn_u_fix_key('ts-eval-c'));
dzn_u_fix_assert((string) $firstEvaluation['disposition'] === 'payable', 'the delivered re-derivation fixture must start payable');
$evaluationCount = static function () use ($wpdb, $p, $reDeriveLesson): int {
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $reDeriveLesson));
};
dzn_u_fix_assert($evaluationCount() === 1, 'one evaluation must exist before the delivery change');

$deliveryService = new CanonicalLessonDeliveryService();
$disputeInput = array('outcome_code' => 'review_required', 'reason_code' => 'late_report_dispute') + dzn_u_fix_evidence('ts-c-dispute');
$deliveryService->dispute($reDeriveLesson, $disputeInput, dzn_u_fix_key('ts-c-dispute'));
$afterDispute = $payability->effective($reDeriveLesson);
dzn_u_fix_assert((string) $afterDispute['disposition'] === 'pending' && (string) $afterDispute['basis_code'] === 'delivery_review_required', 'a disputed completion must re-derive pending payability');
dzn_u_fix_assert($evaluationCount() === 2, 'the delivery change must append exactly one evaluation');
$supersededEvaluation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_payability_evaluations WHERE id=%d", (int) $firstEvaluation['evaluation_id']));
dzn_u_fix_assert($supersededEvaluation->applicable_slot === null && (int) $supersededEvaluation->superseded_by_evaluation_id === (int) $afterDispute['evaluation_id'], 'the superseded evaluation keeps its row and names its successor');

$overrideInput = array('reason_code' => 'operator_decision', 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ts-operator-review', 'evidence_at' => gmdate('Y-m-d H:i:s'), 'note' => 'Reviewed the late report with the Teacher.');
$overrideKey = dzn_u_fix_key('ts-operator-override');
$resolved = $payability->override($reDeriveLesson, 'payable', 'operator_decision', $overrideInput, $overrideKey);
dzn_u_fix_assert((string) $payability->effective($reDeriveLesson)['disposition'] === 'payable', 'the audited override must resolve the pending review');
$resolvedReplay = $payability->override($reDeriveLesson, 'payable', 'operator_decision', $overrideInput, $overrideKey);
dzn_u_fix_assert(!empty($resolvedReplay['idempotent']) && (int) $resolvedReplay['evaluation_id'] === (int) $resolved['evaluation_id'], 'an identical override replay must converge on the recorded evaluation');
dzn_u_fix_assert($evaluationCount() === 3, 'the override replay must not append a second evaluation');

$disputeOutcomeId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d AND applicable_slot=1", $reDeriveLesson));
$correctInput = array('outcome_code' => 'delivered', 'reason_code' => 'administrator_resolved_dispute') + dzn_u_fix_evidence('ts-c-correct');
$correctKey = dzn_u_fix_key('ts-c-correct');
$deliveryService->correct($reDeriveLesson, $disputeOutcomeId, $correctInput, $correctKey);
$afterCorrection = $payability->effective($reDeriveLesson);
dzn_u_fix_assert((string) $afterCorrection['disposition'] === 'payable' && (string) $afterCorrection['basis_code'] === 'delivered_occurrence' && $afterCorrection['override_id'] === null, 'a verified delivery correction must re-derive the fact-based payability');
dzn_u_fix_assert($evaluationCount() === 4, 'the delivery correction must append exactly one evaluation');
$correctReplay = $deliveryService->correct($reDeriveLesson, $disputeOutcomeId, $correctInput, $correctKey);
dzn_u_fix_assert(!empty($correctReplay['idempotent']), 'an identical delivery correction must converge');
dzn_u_fix_assert($evaluationCount() === 4, 'an identical delivery replay must not append another evaluation');

// A post-commit propagation failure must be durable and operator-visible; Resolve cannot bypass
// convergence, while an authorised retry re-derives from the current delivery outcome and resolves.
$snapshotTable=$p.'finance_lesson_snapshots';
$snapshotHold=$p.'finance_lesson_snapshots_propagation_hold';
$propagationService=new DeliveryFinancePropagationService();
$renamedSnapshots=$wpdb->query("RENAME TABLE `{$snapshotTable}` TO `{$snapshotHold}`");
dzn_u_fix_assert($renamedSnapshots!==false,'propagation failure fixture must rename the snapshot table: '.$wpdb->last_error);
try{
    $deliveryService->dispute($reDeriveLesson,array('outcome_code'=>'review_required','reason_code'=>'late_report_dispute_propagation')+dzn_u_fix_evidence('ts-c-propagation-failure'),dzn_u_fix_key('ts-c-propagation-failure'));
    $currentOutcomeId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d AND applicable_slot=1",$reDeriveLesson));
    $duplicateFailureThrown=false;
    try{$propagationService->propagate($reDeriveLesson,$currentOutcomeId,true);}catch(Throwable$error){$duplicateFailureThrown=true;}
    dzn_u_fix_assert($duplicateFailureThrown,'a repeated propagation failure while snapshots are unavailable must still fail');
    $failedRetryThrown=false;
    try{$propagationService->retry($reDeriveLesson);}catch(Throwable$error){$failedRetryThrown=true;}
    dzn_u_fix_assert($failedRetryThrown,'a retry while snapshots are unavailable must fail rather than report convergence');
}finally{
    $restoredSnapshots=$wpdb->query("RENAME TABLE `{$snapshotHold}` TO `{$snapshotTable}`");
    dzn_u_fix_assert($restoredSnapshots!==false,'propagation failure fixture must restore the snapshot table: '.$wpdb->last_error);
}
$currentOutcomeId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d AND applicable_slot=1",$reDeriveLesson));
$propagationExceptionId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND state='open' ORDER BY id DESC LIMIT 1",DeliveryFinancePropagationService::FAILURE_REASON,$reDeriveLesson));
dzn_u_fix_assert($propagationExceptionId>0,'a committed delivery change whose Finance propagation failed must record a durable exception');
dzn_u_fix_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND state='open'",DeliveryFinancePropagationService::FAILURE_REASON,$reDeriveLesson))===1&&(int)$wpdb->get_var($wpdb->prepare("SELECT occurrence_count FROM {$p}finance_exceptions WHERE id=%d",$propagationExceptionId))>=2,'repeated propagation failures must converge on one open exception with an incremented occurrence count');
dzn_u_fix_assert($payability->effectiveDeliveryOutcomeId($reDeriveLesson)!==$currentOutcomeId,'the propagation failure fixture must leave the effective payability naming the previous outcome');
// The shared Phase-J fixture seeds active principal links without the compatibility projection;
// align the fixture rows before the schema verifier runs (test-only setup, no production path).
$projectionRepair=$wpdb->query("UPDATE {$p}teachers t INNER JOIN {$p}teacher_principal_links l ON l.teacher_id=t.id AND l.status='active' AND l.revoked_at IS NULL SET t.wordpress_user_id=l.wordpress_user_id");
dzn_u_fix_assert($projectionRepair!==false,'the schema verifier fixture must project active Teacher principal links: '.$wpdb->last_error);
try{\Delnavazan\Platform\Core\Infrastructure\Migration\Migrator::maybe_upgrade();}catch(Throwable$error){dzn_u_fix_assert(false,'the schema verifier must accept a stored delivery_correction_propagation_failed exception: '.$error->getMessage());}
dzn_u_fix_assert((string)$wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_exceptions WHERE id=%d",$propagationExceptionId))==='open','a failed retry must leave the propagation exception open');
$reconciliationService=new FinanceReconciliationService();
$propagationOpenBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND state='open'",DeliveryFinancePropagationService::FAILURE_REASON,$reDeriveLesson));
$bypassResolve=null;
try{$reconciliationService->resolveException($propagationExceptionId,array('resolution_note'=>'Attempted bypass before propagation convergence.'),dzn_u_fix_key('ts-propagation-bypass'));}catch(Throwable$error){$bypassResolve=$error;}
dzn_u_fix_assert($bypassResolve instanceof \Delnavazan\Platform\Core\Application\Finance\FinanceRefusalException&&$bypassResolve->reasonCode()===DeliveryFinancePropagationService::FAILURE_REASON,'resolving a propagation failure before convergence must be refused');
dzn_u_fix_assert((string)$wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_exceptions WHERE id=%d",$propagationExceptionId))==='open','a refused premature resolution must leave the propagation exception open');
dzn_u_fix_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND state='open'",DeliveryFinancePropagationService::FAILURE_REASON,$reDeriveLesson))===$propagationOpenBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND teacher_id IS NULL",DeliveryFinancePropagationService::FAILURE_REASON,$reDeriveLesson))===0,'a refused premature resolution must converge on the existing exception instead of creating a teacher-less duplicate');
$evalBeforeRetry=$evaluationCount();
$retriedPropagation=$propagationService->retry($reDeriveLesson);
dzn_u_fix_assert((string)($retriedPropagation['state']??'')==='propagated'&&$payability->effectiveDeliveryOutcomeId($reDeriveLesson)===$currentOutcomeId,'authorised propagation retry must converge on the current delivery outcome');
dzn_u_fix_assert($evaluationCount()===$evalBeforeRetry+1,'the first successful propagation retry must append exactly one evaluation');
$retriedAgain=$propagationService->retry($reDeriveLesson);
dzn_u_fix_assert((string)($retriedAgain['state']??'')==='propagated'&&$payability->effectiveDeliveryOutcomeId($reDeriveLesson)===$currentOutcomeId&&$evaluationCount()===$evalBeforeRetry+1,'a repeated propagation retry must converge idempotently without appending another evaluation');
$afterRetry=$payability->effective($reDeriveLesson);
dzn_u_fix_assert((string)$afterRetry['disposition']==='pending'&&(string)$afterRetry['basis_code']==='delivery_review_required','propagation retry must append the derived payability for the disputed outcome');
$resolvedPropagation=$reconciliationService->resolveException($propagationExceptionId,array('resolution_note'=>'Propagation retry converged on the current delivery outcome.'),dzn_u_fix_key('ts-propagation-resolve'));
dzn_u_fix_assert((string)($resolvedPropagation['state']??'')==='resolved'&&(string)$wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_exceptions WHERE id=%d",$propagationExceptionId))==='resolved','a propagation exception resolves only after convergence is proved and audited');

// A statement-blocker exception on a completed legacy introductory Lesson (which legitimately has
// no delivery outcome row) must become resolvable once the statement guard is cleared.
wp_set_current_user(1);
$chainD=dzn_u_fix_chain($fixture);
$teacherD=(int)$chainD['teacher_id'];
$wpdb->update($p.'teachers',array('timezone'=>'UTC'),array('id'=>$teacherD));
$studentD=(int)$wpdb->get_var($wpdb->prepare("SELECT student_id FROM {$p}enrolments WHERE id=%d",(int)$chainD['enrolment_id']));
$courseD=(int)$chainD['course_id'];
// Disposable fixture setup: the fresh install seeds INTRO_PAYABILITY_POLICY at install time,
// which is later than this synthetic elapsed occurrence. Move the seeded version's effective
// instant earlier so the test occurrence is covered; no production rule is changed.
$introPolicyAdjusted=$wpdb->update($p.'finance_policies',array('effective_from'=>gmdate('Y-m-d H:i:s',time()-10000)),array('policy_key'=>'INTRO_PAYABILITY_POLICY','policy_version'=>1));
dzn_u_fix_assert($introPolicyAdjusted===1,'the disposable intro payability policy fixture must cover the synthetic past occurrence: '.$wpdb->last_error);
dzn_u_fix_rate($teacherD,array('scope_kind'=>'teacher','course_scope_id'=>0,'amount_minor'=>11000,'currency'=>'TOM','effective_from'=>gmdate('Y-m-d H:i:s',time()-9000),'compensation_basis'=>'per_session'),'ts-rate-d');
$outcomeLessStart=gmdate('Y-m-d H:i:s',time()-7200);
$outcomeLessEnd=gmdate('Y-m-d H:i:s',time()-5400);
$nowLegacy=gmdate('Y-m-d H:i:s');
$insertedLegacy=$wpdb->insert($p.'lessons',array('uid'=>\Delnavazan\Platform\Core\Support\Identifier::uid(),'reference_code'=>null,'student_id'=>$studentD,'teacher_id'=>$teacherD,'course_id'=>$courseD,'enrolment_id'=>null,'term_id'=>null,'lesson_type'=>'introductory','record_model'=>'legacy_phase1','status'=>'completed','activity_type'=>'production','sequence_number'=>null,'current_schedule_version_id'=>null,'replacement_for_lesson_id'=>null,'created_at'=>$nowLegacy,'updated_at'=>$nowLegacy,'created_by'=>1,'updated_by'=>1,'archived_at'=>null,'archived_by'=>null));
dzn_u_fix_assert($insertedLegacy===1,'the outcome-less legacy introductory Lesson fixture must insert: '.$wpdb->last_error);
$outcomeLessLesson=(int)$wpdb->insert_id;
$legacySchedule=$wpdb->insert($p.'lesson_schedule_versions',array('lesson_id'=>$outcomeLessLesson,'version_number'=>1,'starts_at_utc'=>$outcomeLessStart,'ends_at_utc'=>$outcomeLessEnd,'schedule_timezone'=>'UTC','local_wall_date'=>substr($outcomeLessStart,0,10),'local_wall_time'=>substr($outcomeLessStart,11),'reason'=>'synthetic_ts_outcome_less','changed_by'=>1,'created_at'=>$nowLegacy,'superseded_at'=>null));
dzn_u_fix_assert($legacySchedule===1,'the outcome-less legacy schedule fixture must insert: '.$wpdb->last_error);
$wpdb->update($p.'lessons',array('current_schedule_version_id'=>(int)$wpdb->insert_id),array('id'=>$outcomeLessLesson));
dzn_u_fix_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d",$outcomeLessLesson))===0,'the outcome-less fixture must carry no delivery outcome');
$snapshots->capture($outcomeLessLesson,dzn_u_fix_key('ts-cap-d'));
$payability->evaluate($outcomeLessLesson,dzn_u_fix_key('ts-eval-d'));
$outcomeLessPeriodStart=gmdate('Y-m-d H:i:s',strtotime($outcomeLessStart.' UTC')-3600);
$outcomeLessPeriodEnd=gmdate('Y-m-d H:i:s',strtotime($outcomeLessEnd.' UTC')+60);
$outcomeLessDraft=$statements->draft($teacherD,$outcomeLessPeriodStart,$outcomeLessPeriodEnd,dzn_u_fix_key('ts-d-draft'));
$outcomeLessStatementId=(int)$outcomeLessDraft['statement_id'];
dzn_u_fix_assert($outcomeLessStatementId>0,'the outcome-less completed Lesson must draft through the statement authority');
$statements->issue($outcomeLessStatementId,dzn_u_fix_key('ts-d-issue'));
$outcomeLessRefusal=null;
try{$payability->override($outcomeLessLesson,'payable','operator_decision',array('evidence_channel'=>'staff_record','evidence_reference'=>'ts-d-override','evidence_at'=>gmdate('Y-m-d H:i:s')),dzn_u_fix_key('ts-d-override'));}catch(Throwable$error){$outcomeLessRefusal=$error;}
dzn_u_fix_assert($outcomeLessRefusal instanceof \Delnavazan\Platform\Core\Application\Finance\FinanceRefusalException&&$outcomeLessRefusal->reasonCode()==='statement_supersession_required','a payability override on an outcome-less issued statement must raise statement_supersession_required');
$outcomeLessExceptionId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND state='open' ORDER BY id DESC LIMIT 1",'statement_supersession_required',$outcomeLessLesson));
dzn_u_fix_assert($outcomeLessExceptionId>0,'an outcome-less statement blocker must record durable exception evidence');
$outcomeLessOpenBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND state='open'",'statement_supersession_required',$outcomeLessLesson));
dzn_u_fix_assert($propagationService->statementBlockerRepaired($outcomeLessLesson,'statement_supersession_required')===false,'an issued-statement blocker must not be reported repaired before supersession');
$outcomeLessBlockedResolve=null;
try{$reconciliationService->resolveException($outcomeLessExceptionId,array('resolution_note'=>'Attempted resolve before statement supersession.'),dzn_u_fix_key('ts-d-blocker-bypass'));}catch(Throwable$error){$outcomeLessBlockedResolve=$error;}
dzn_u_fix_assert($outcomeLessBlockedResolve instanceof \Delnavazan\Platform\Core\Application\Finance\FinanceRefusalException&&$outcomeLessBlockedResolve->reasonCode()==='statement_supersession_required','resolving an outcome-less statement blocker before supersession must be refused');
dzn_u_fix_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND state='open'",'statement_supersession_required',$outcomeLessLesson))===$outcomeLessOpenBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND teacher_id IS NULL",'statement_supersession_required',$outcomeLessLesson))===0,'a refused outcome-less statement-blocker resolution must not create a duplicate teacher-less exception');
$statements->supersede($outcomeLessStatementId,array('reason_code'=>'operator_evidence_correction','evidence_channel'=>'staff_record','evidence_reference'=>'ts-d-supersede','evidence_at'=>gmdate('Y-m-d H:i:s')),dzn_u_fix_key('ts-d-supersede'));
dzn_u_fix_assert($propagationService->statementBlockerRepaired($outcomeLessLesson,'statement_supersession_required')===true,'a repaired outcome-less statement blocker must become resolvable once the guard clears and effective payability exists');
$outcomeLessResolved=$reconciliationService->resolveException($outcomeLessExceptionId,array('resolution_note'=>'Issued statement superseded; effective payability remains valid.'),dzn_u_fix_key('ts-d-resolve'));
dzn_u_fix_assert((string)($outcomeLessResolved['state']??'')==='resolved'&&(string)$wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_exceptions WHERE id=%d",$outcomeLessExceptionId))==='resolved','the repaired outcome-less statement-blocker exception must resolve successfully');

// The paid statement is the recorded authority: a payability override and a delivery-driven
// re-derivation are both refused (a paid statement needs its payment reversed first) and the paid
// lines never move.
wp_set_current_user(1);
dzn_u_fix_refused(fn() => $payability->override((int) $payableA['lesson_id'], 'non_payable', 'operator_evidence_correction', array(
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'ts-override-paid', 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_u_fix_key('ts-override-paid')), 'statement_reversal_required', 'an override of a Lesson a paid statement records');
$deliveryService->dispute((int) $payableA['lesson_id'], array('outcome_code' => 'review_required', 'reason_code' => 'late_report_dispute') + dzn_u_fix_evidence('ts-paid-dispute'), dzn_u_fix_key('ts-paid-dispute'));
dzn_u_fix_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d", 'statement_reversal_required', (int) $payableA['lesson_id'])) >= 1, 'a refused re-derivation of a paid statement Lesson must record durable evidence');
dzn_u_fix_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d", DeliveryFinancePropagationService::FAILURE_REASON, (int) $payableA['lesson_id'])) === 0, 'a statement-blocker refusal must not create a duplicate generic propagation exception');
$statementBlockerExceptionId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND state='open' ORDER BY id DESC LIMIT 1",'statement_reversal_required',(int)$payableA['lesson_id']));
$statementBlockerOpenBefore=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND state='open'",'statement_reversal_required',(int)$payableA['lesson_id']));
$blockerResolveRefused=null;
try{$reconciliationService->resolveException($statementBlockerExceptionId,array('resolution_note'=>'Attempted resolve while paid statement blocker remains.'),dzn_u_fix_key('ts-paid-blocker-bypass'));}catch(Throwable$error){$blockerResolveRefused=$error;}
dzn_u_fix_assert($blockerResolveRefused instanceof \Delnavazan\Platform\Core\Application\Finance\FinanceRefusalException&&$blockerResolveRefused->reasonCode()==='statement_reversal_required','resolving a statement-blocker exception before the statement guard is clear must be refused');
dzn_u_fix_assert((string)$wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_exceptions WHERE id=%d",$statementBlockerExceptionId))==='open','a refused statement-blocker resolution must leave the exception open');
dzn_u_fix_assert((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND state='open'",'statement_reversal_required',(int)$payableA['lesson_id']))===$statementBlockerOpenBefore&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND teacher_id IS NULL",'statement_reversal_required',(int)$payableA['lesson_id']))===0,'a refused statement-blocker resolution must converge on the existing exception instead of creating a teacher-less duplicate');
dzn_u_fix_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_statements WHERE id=%d", $statementId)) === 'paid', 'the paid statement state must not move');
wp_set_current_user($userA);
dzn_u_fix_assert($read->statementLines($statementId, true) === $paidLines, 'a refused payability change must not alter the paid statement lines');
wp_set_current_user(1);
dzn_u_fix_refused(fn() => $statements->issue($statementId, dzn_u_fix_key('ts-issue-paid')), 'statement_state_transition_conflict', 'issuing a paid statement again');

/* ---------------------------------------------------------------- ORP-CLS-008 attendance-to-finance corrections */
wp_set_current_user(1);
(new CanonicalAttendanceIntakeService())->recordCutoverPolicy(gmdate('Y-m-d H:i:s', time() + 1), dzn_u_fix_key('ts-attendance-cutover'));
$chainE = dzn_u_fix_chain($fixture);
$chainF = dzn_u_fix_chain($fixture);
$chainG = dzn_u_fix_chain($fixture);
$chainH = dzn_u_fix_chain($fixture);
$teacherE = (int) $chainE['teacher_id'];
$teacherF = (int) $chainF['teacher_id'];
$teacherG = (int) $chainG['teacher_id'];
$teacherH = (int) $chainH['teacher_id'];
foreach (array($teacherE, $teacherF, $teacherG, $teacherH) as $correctionTeacher) {
    $wpdb->update($p . 'teachers', array('timezone' => 'UTC'), array('id' => $correctionTeacher));
}
$userE = dzn_ts_link_teacher($teacherE, 'ts-teacher-e-' . $suffix);
$userF = dzn_ts_link_teacher($teacherF, 'ts-teacher-f-' . $suffix);
$userG = dzn_ts_link_teacher($teacherG, 'ts-teacher-g-' . $suffix);
$userH = dzn_ts_link_teacher($teacherH, 'ts-teacher-h-' . $suffix);
dzn_u_fix_assert($userE > 0 && $userF > 0 && $userG > 0 && $userH > 0, 'the correction scenario Teacher principals must exist');
foreach (array(array($teacherE, 'ts-rate-e'), array($teacherF, 'ts-rate-f'), array($teacherG, 'ts-rate-g'), array($teacherH, 'ts-rate-h')) as $rateSpec) {
    dzn_u_fix_rate((int) $rateSpec[0], array(
        'scope_kind' => 'teacher', 'course_scope_id' => 0, 'amount_minor' => 12000, 'currency' => 'TOM',
        'effective_from' => gmdate('Y-m-d H:i:s', time() - 3600), 'compensation_basis' => 'per_session',
    ), (string) $rateSpec[1]);
}
$correctionOccurrences = array(
    'e' => dzn_u_fix_occurrence($chainE, $fixture, 'ts-e-1', 2, 1, false),
    'f' => dzn_u_fix_occurrence($chainF, $fixture, 'ts-f-1', 2, 1, false),
    'g1' => dzn_u_fix_occurrence($chainG, $fixture, 'ts-g-1', 2, 1, false),
    'g2' => dzn_u_fix_occurrence($chainH, $fixture, 'ts-h-2', 2, 1, false),
);
dzn_u_fix_settle(array_values($correctionOccurrences));
$attendance = new AdminAttendanceConfirmationService();
$obligationService = new \Delnavazan\Platform\Core\Application\CanonicalAcademyObligationService();
$obligationCount = static function (int $lessonId) use ($wpdb, $p): int {
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}canonical_academy_obligations WHERE source_lesson_id=%d", $lessonId));
};
$openException = static function (int $lessonId, string $reason) use ($wpdb, $p): int {
    return (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND state='open' ORDER BY id DESC LIMIT 1", $reason, $lessonId));
};
$outcomeRows = static function (int $lessonId) use ($wpdb, $p): array {
    return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d ORDER BY outcome_sequence,id", $lessonId)) ?: array();
};

// E: delivered -> cancelled (mutual) on a completed Lesson inside an ISSUED statement.
$lessonE = (int) $correctionOccurrences['e']['lesson_id'];
$versionE = (int) $correctionOccurrences['e']['schedule_version_id'];
dzn_u_fix_outcome($correctionOccurrences['e'], 'delivered', 'ts-e-1', 'authorised');
dzn_u_fix_complete($correctionOccurrences['e'], 'ts-e-1');
$snapshots->capture($lessonE, dzn_u_fix_key('ts-cap-e'));
$payability->evaluate($lessonE, dzn_u_fix_key('ts-eval-e'));
$periodStartE = gmdate('Y-m-d H:i:s', strtotime((string) $correctionOccurrences['e']['starts_at_utc'] . ' UTC') - 3600);
$periodEndE = (string) $correctionOccurrences['e']['ends_at_utc'];
$draftE = $statements->draft($teacherE, $periodStartE, $periodEndE, dzn_u_fix_key('ts-e-draft'));
$statementE = (int) $draftE['statement_id'];
dzn_u_fix_assert($statementE > 0, 'the issued-statement correction scenario must draft');
$statements->issue($statementE, dzn_u_fix_key('ts-e-issue'));
$previewE = $attendance->previewStatus($lessonE, $versionE, array('attendance_status' => 'cancelled', 'cause_code' => 'mutual'));
dzn_u_fix_assert(!empty($previewE['ready']) && !empty($previewE['entitlement']['creates_academy_obligation']) && empty($previewE['entitlement']['consumes_replacement_allowance']), 'The issued-statement cancellation preview must report the restored academy entitlement');
dzn_u_fix_assert(($previewE['remuneration']['disposition'] ?? '') === 'non_payable' && ($previewE['remuneration']['basis_code'] ?? '') === 'academy_obligation' && !empty($previewE['remuneration']['requires_rederivation']), 'The issued-statement cancellation preview must report the derived non-payable remuneration and re-derivation');
dzn_u_fix_assert(($previewE['statement']['blocker'] ?? '') === 'statement_supersession_required' && !empty($previewE['statement']['requires_supersession']), 'The issued-statement preview must disclose the controlled supersession step');
$cancelledE = $attendance->applyStatus($lessonE, $versionE, array(
    'attendance_status' => 'cancelled', 'cause_code' => 'mutual',
    'correction_reason' => 'Synthetic mutual cancellation inside an issued statement',
    'evidence_reference' => 'ts-e-cancel-mutual', 'evidence_channel' => 'staff_record',
), dzn_u_fix_key('ts-e-cancel-mutual'));
dzn_u_fix_assert(($cancelledE['attendance_status'] ?? '') === 'cancelled' && ($cancelledE['attendance_cause'] ?? '') === 'mutual' && empty($cancelledE['idempotent']), 'The issued-statement cancellation must record the explicit outcome and cause');
$outcomesE = $outcomeRows($lessonE);
dzn_u_fix_assert(count($outcomesE) === 2 && (string) $outcomesE[1]->outcome_code === 'cancelled' && (string) $outcomesE[1]->cause_code === 'mutual' && (int) $outcomesE[1]->reconciles_completion_event_id > 0, 'Delivered-to-cancelled must preserve completion lineage and append the cancelled outcome');
dzn_u_fix_assert((string) $outcomesE[0]->outcome_code === 'delivered' && $outcomesE[0]->applicable_slot === null && (int) $outcomesE[0]->superseded_by_outcome_id === (int) $outcomesE[1]->id, 'The prior delivered outcome must remain immutable');
dzn_u_fix_assert($obligationCount($lessonE) === 1 && count($obligationService->forLesson($lessonE)) === 1 && (string) $obligationService->forLesson($lessonE)[0]->source_kind === 'cancelled_outcome', 'Mutual cancellation must restore exactly one academy obligation');
dzn_u_fix_assert((string) $wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}lessons WHERE id=%d", $lessonE)) === 'completed', 'Completion history must be preserved without reopening the Lesson');
$exceptionE = $openException($lessonE, 'statement_supersession_required');
dzn_u_fix_assert($exceptionE > 0 && $propagationService->statementBlockerRepaired($lessonE, 'statement_supersession_required') === false, 'An issued statement must block propagation with durable exception evidence');
$effectiveEBefore = $payability->effective($lessonE);
dzn_u_fix_assert((string) $effectiveEBefore['disposition'] === 'payable' && (string) $effectiveEBefore['basis_code'] === 'delivered_occurrence', 'The issued statement must block the payability append until superseded');
$blockedResolveE = null;
try { $reconciliationService->resolveException($exceptionE, array('resolution_note' => 'Attempted before supersession.'), dzn_u_fix_key('ts-e-blocked-resolve')); } catch (\Throwable $error) { $blockedResolveE = $error; }
dzn_u_fix_assert($blockedResolveE !== null && $blockedResolveE->getMessage() === 'statement_supersession_required', 'The issued-statement blocker must refuse resolution before supersession');
$supersededE = $statements->supersede($statementE, array(
    'reason_code' => 'operator_evidence_correction', 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'ts-e-supersede', 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_u_fix_key('ts-e-supersede'));
$statementE2 = (int) $supersededE['statement_id'];
dzn_u_fix_assert($statementE2 > 0 && $statements->assertTotals($statementE2)['payable_amount_minor'] === 0, 'Supersession must build the replacement draft from the corrected payability with zero payable amount');
$lineE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_lines WHERE statement_id=%d AND lesson_id=%d", $statementE2, $lessonE));
dzn_u_fix_assert($lineE !== null && (string) $lineE->disposition === 'non_payable' && (string) $lineE->basis_code === 'academy_obligation' && (int) $lineE->line_amount_minor === 0, 'The replacement draft line must be non-payable academy obligation');
dzn_u_fix_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_statements WHERE id=%d", $statementE)) === 'superseded', 'The issued predecessor must become superseded');
$effectiveEAfter = $payability->effective($lessonE);
dzn_u_fix_assert((string) $effectiveEAfter['disposition'] === 'non_payable' && (string) $effectiveEAfter['basis_code'] === 'academy_obligation', 'Supersession must re-derive the corrected payability atomically before drafting');
dzn_u_fix_assert($propagationService->statementBlockerRepaired($lessonE, 'statement_supersession_required') === true, 'The issued-statement blocker must report repaired after supersession and re-derivation');
$resolvedE = $reconciliationService->resolveException($exceptionE, array('resolution_note' => 'Issued statement superseded with corrected payability.'), dzn_u_fix_key('ts-e-resolve'));
dzn_u_fix_assert((string) ($resolvedE['state'] ?? '') === 'resolved', 'The issued-statement blocker must resolve after verified repair');
$issuedE2 = $statements->issue($statementE2, dzn_u_fix_key('ts-e-issue-2'));
dzn_u_fix_assert((string) ($issuedE2['state'] ?? '') === 'issued', 'The corrected replacement statement must issue');

// F: delivered -> cancelled (teacher) on a completed Lesson inside a PAID statement.
$lessonF = (int) $correctionOccurrences['f']['lesson_id'];
$versionF = (int) $correctionOccurrences['f']['schedule_version_id'];
dzn_u_fix_outcome($correctionOccurrences['f'], 'delivered', 'ts-f-1', 'authorised');
dzn_u_fix_complete($correctionOccurrences['f'], 'ts-f-1');
$snapshots->capture($lessonF, dzn_u_fix_key('ts-cap-f'));
$payability->evaluate($lessonF, dzn_u_fix_key('ts-eval-f'));
$periodStartF = gmdate('Y-m-d H:i:s', strtotime((string) $correctionOccurrences['f']['starts_at_utc'] . ' UTC') - 3600);
$periodEndF = (string) $correctionOccurrences['f']['ends_at_utc'];
$draftF = $statements->draft($teacherF, $periodStartF, $periodEndF, dzn_u_fix_key('ts-f-draft'));
$statementF = (int) $draftF['statement_id'];
dzn_u_fix_assert($statementF > 0, 'the paid-statement correction scenario must draft');
$statements->issue($statementF, dzn_u_fix_key('ts-f-issue'));
$paidF = $payments->record($statementF, array(
    'paid_at' => gmdate('Y-m-d H:i:s'), 'method_code' => 'manual_bank_transfer',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'ts-f-payment-' . $suffix,
), dzn_u_fix_key('ts-f-payment'));
dzn_u_fix_assert((string) ($paidF['state'] ?? '') === 'paid', 'the paid-statement correction fixture must settle');
$paidLinesF = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}finance_statement_lines WHERE statement_id=%d ORDER BY id", $statementF), ARRAY_A);
$previewF = $attendance->previewStatus($lessonF, $versionF, array('attendance_status' => 'cancelled', 'cause_code' => 'teacher'));
dzn_u_fix_assert(!empty($previewF['ready']) && ($previewF['statement']['blocker'] ?? '') === 'statement_reversal_required' && !empty($previewF['statement']['requires_payment_reversal']), 'The paid-statement preview must disclose the payment reversal step');
$cancelledF = $attendance->applyStatus($lessonF, $versionF, array(
    'attendance_status' => 'cancelled', 'cause_code' => 'teacher',
    'correction_reason' => 'Synthetic teacher cancellation inside a paid statement',
    'evidence_reference' => 'ts-f-cancel-teacher', 'evidence_channel' => 'staff_record',
), dzn_u_fix_key('ts-f-cancel-teacher'));
dzn_u_fix_assert(($cancelledF['attendance_cause'] ?? '') === 'teacher' && $obligationCount($lessonF) === 1, 'Teacher cancellation inside a paid statement must record the obligation');
$exceptionF = $openException($lessonF, 'statement_reversal_required');
dzn_u_fix_assert($exceptionF > 0 && $propagationService->statementBlockerRepaired($lessonF, 'statement_reversal_required') === false, 'A paid statement must block propagation with durable exception evidence');
dzn_u_fix_assert($paidLinesF === $wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}finance_statement_lines WHERE statement_id=%d ORDER BY id", $statementF), ARRAY_A), 'The correction must not alter the paid statement lines');
$reversalF = (new TeacherStatementReversalService())->reverse($statementF, array(
    'reason_code' => 'operator_evidence_correction', 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'ts-f-reversal', 'evidence_at' => gmdate('Y-m-d H:i:s'), 'reversed_at' => gmdate('Y-m-d H:i:s'),
), dzn_u_fix_key('ts-f-reversal'));
dzn_u_fix_assert((string) ($reversalF['state'] ?? '') === 'reversed', 'The paid statement payment must reverse preserving the original payment event');
dzn_u_fix_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_statement_events WHERE statement_id=%d AND event_type='payment_recorded'", $statementF)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_statement_events WHERE statement_id=%d AND event_type='payment_reversed'", $statementF)) === 1, 'Payment reversal must append one event without deleting payment evidence');
dzn_u_fix_assert($propagationService->statementBlockerRepaired($lessonF, 'statement_reversal_required') === false, 'Reversal alone must leave the propagation blocker unrepaired until payability converges');
$retryF = $propagationService->retry($lessonF);
dzn_u_fix_assert((string) ($retryF['state'] ?? '') === 'propagated', 'Propagation retry after payment reversal must converge');
$effectiveF = $payability->effective($lessonF);
dzn_u_fix_assert((string) $effectiveF['disposition'] === 'non_payable' && (string) $effectiveF['basis_code'] === 'academy_obligation', 'The corrected paid-statement Lesson must become non-payable academy obligation');
dzn_u_fix_assert($propagationService->statementBlockerRepaired($lessonF, 'statement_reversal_required') === true, 'The paid-statement blocker must report repaired after reversal and re-derivation');
$resolvedF = $reconciliationService->resolveException($exceptionF, array('resolution_note' => 'Payment reversed and payability converged.'), dzn_u_fix_key('ts-f-resolve'));
dzn_u_fix_assert((string) ($resolvedF['state'] ?? '') === 'resolved', 'The paid-statement blocker must resolve after verified repair');
$draftF2 = $statements->draft($teacherF, $periodStartF, $periodEndF, dzn_u_fix_key('ts-f-draft-2'));
$statementF2 = (int) $draftF2['statement_id'];
dzn_u_fix_assert($statementF2 > 0 && $statements->assertTotals($statementF2)['payable_amount_minor'] === 0, 'A corrected statement draft after reversal must carry the non-payable line');
dzn_u_fix_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}finance_statements WHERE id=%d", $statementF)) === 'reversed', 'The original paid statement must remain reversed history');
$issuedF2 = $statements->issue($statementF2, dzn_u_fix_key('ts-f-issue-2'));
dzn_u_fix_assert((string) ($issuedF2['state'] ?? '') === 'issued', 'The corrected replacement statement after reversal must issue');

// G1: delivered -> teacher_non_delivery through the unified attendance authority. Preview and
// execution agree, completion history is reconciled append-only and remuneration propagates.
$lessonG1 = (int) $correctionOccurrences['g1']['lesson_id'];
$versionG1 = (int) $correctionOccurrences['g1']['schedule_version_id'];
dzn_u_fix_outcome($correctionOccurrences['g1'], 'delivered', 'ts-g-1', 'authorised');
dzn_u_fix_complete($correctionOccurrences['g1'], 'ts-g-1');
$snapshots->capture($lessonG1, dzn_u_fix_key('ts-cap-g1'));
$payability->evaluate($lessonG1, dzn_u_fix_key('ts-eval-g1'));
$previewG1 = $attendance->previewStatus($lessonG1, $versionG1, array('attendance_status' => 'teacher_non_delivery'));
dzn_u_fix_assert(!empty($previewG1['ready']) && !empty($previewG1['entitlement']['creates_academy_obligation']) && ($previewG1['remuneration']['disposition'] ?? '') === 'non_payable' && ($previewG1['remuneration']['basis_code'] ?? '') === 'academy_obligation', 'The teacher non-delivery preview must report the obligation and non-payable basis');
$nonDeliveryG1 = $attendance->applyStatus($lessonG1, $versionG1, array(
    'attendance_status' => 'teacher_non_delivery',
    'correction_reason' => 'Synthetic teacher non-delivery correction', 'evidence_reference' => 'ts-g1-non-delivery',
    'evidence_channel' => 'staff_record',
), dzn_u_fix_key('ts-g1-non-delivery'));
dzn_u_fix_assert(($nonDeliveryG1['attendance_status'] ?? '') === 'teacher_non_delivery', 'The unified authority must record teacher non-delivery');
$outcomesG1 = $outcomeRows($lessonG1);
dzn_u_fix_assert(count($outcomesG1) === 2 && (string) $outcomesG1[1]->outcome_code === 'teacher_non_delivery' && (int) $outcomesG1[1]->reconciles_completion_event_id > 0, 'Teacher non-delivery must reconcile the completed occurrence append-only');
dzn_u_fix_assert($obligationCount($lessonG1) === 1 && (string) $obligationService->forLesson($lessonG1)[0]->source_kind === 'teacher_non_delivery', 'Teacher non-delivery must create exactly one obligation');
$effectiveG1 = $payability->effective($lessonG1);
dzn_u_fix_assert((string) $effectiveG1['disposition'] === 'non_payable' && (string) $effectiveG1['basis_code'] === 'academy_obligation', 'Teacher non-delivery must propagate the non-payable academy obligation through the committed settlement path');
$repeatG1 = $attendance->applyStatus($lessonG1, $versionG1, array(
    'attendance_status' => 'teacher_non_delivery',
    'correction_reason' => 'Synthetic repeated teacher non-delivery correction', 'evidence_reference' => 'ts-g1-non-delivery-repeat',
    'evidence_channel' => 'staff_record',
), dzn_u_fix_key('ts-g1-non-delivery-repeat'));
dzn_u_fix_assert(!empty($repeatG1['idempotent']) && $obligationCount($lessonG1) === 1 && count($outcomeRows($lessonG1)) === 2, 'A repeated teacher non-delivery correction must converge without duplicate outcome or obligation');

// G2: delivered -> cancelled (Student) has no academy obligation and non-payable occurrence basis.
$lessonG2 = (int) $correctionOccurrences['g2']['lesson_id'];
$versionG2 = (int) $correctionOccurrences['g2']['schedule_version_id'];
dzn_u_fix_outcome($correctionOccurrences['g2'], 'delivered', 'ts-g-2', 'authorised');
dzn_u_fix_complete($correctionOccurrences['g2'], 'ts-g-2');
$snapshots->capture($lessonG2, dzn_u_fix_key('ts-cap-g2'));
$payability->evaluate($lessonG2, dzn_u_fix_key('ts-eval-g2'));
$previewG2 = $attendance->previewStatus($lessonG2, $versionG2, array('attendance_status' => 'cancelled', 'cause_code' => 'student'));
dzn_u_fix_assert(!empty($previewG2['ready']) && empty($previewG2['entitlement']['creates_academy_obligation']) && empty($previewG2['entitlement']['restores_entitlement']), 'Student cancellation preview must report no restored academy entitlement');
dzn_u_fix_assert(($previewG2['remuneration']['disposition'] ?? '') === 'non_payable' && ($previewG2['remuneration']['basis_code'] ?? '') === 'occurrence_not_attempted', 'Student cancellation preview must derive non-payable occurrence_not_attempted');
$cancelledG2 = $attendance->applyStatus($lessonG2, $versionG2, array(
    'attendance_status' => 'cancelled', 'cause_code' => 'student',
    'correction_reason' => 'Synthetic student cancellation correction', 'evidence_reference' => 'ts-g2-cancel-student',
    'evidence_channel' => 'staff_record',
), dzn_u_fix_key('ts-g2-cancel-student'));
dzn_u_fix_assert(($cancelledG2['attendance_cause'] ?? '') === 'student' && $obligationCount($lessonG2) === 0, 'Student cancellation must create no academy obligation');
$effectiveG2 = $payability->effective($lessonG2);
dzn_u_fix_assert((string) $effectiveG2['disposition'] === 'non_payable' && (string) $effectiveG2['basis_code'] === 'occurrence_not_attempted', 'Student cancellation must propagate the occurrence_not_attempted basis');
$outcomesG2 = $outcomeRows($lessonG2);
dzn_u_fix_assert(count($outcomesG2) === 2 && (string) $outcomesG2[1]->outcome_code === 'cancelled' && (string) $outcomesG2[1]->cause_code === 'student' && (string) $outcomesG2[1]->remedy_class === 'none', 'Student cancellation must keep the remedy-free cancelled profile');
$previewG2Delivered = $attendance->previewStatus($lessonG2, $versionG2, array('attendance_status' => 'delivered'));
dzn_u_fix_assert(!empty($previewG2Delivered['ready']) && !empty($previewG2Delivered['proposed']['changes_outcome']) && ($previewG2Delivered['remuneration']['disposition'] ?? '') === 'payable' && ($previewG2Delivered['remuneration']['basis_code'] ?? '') === 'delivered_occurrence', 'Preview must report delivered-after-Student-cancellation as ready and payable under delivered_occurrence');
$deliveredG2 = $attendance->applyStatus($lessonG2, $versionG2, array(
    'attendance_status' => 'delivered',
    'correction_reason' => 'Synthetic correction from Student cancellation back to delivered',
    'evidence_reference' => 'ts-g2-delivered-after-cancel', 'evidence_channel' => 'staff_record',
), dzn_u_fix_key('ts-g2-delivered-after-cancel'));
dzn_u_fix_assert(($deliveredG2['attendance_status'] ?? '') === 'delivered' && $obligationCount($lessonG2) === 0, 'Delivered after Student cancellation must converge without creating an academy obligation');
$outcomesG2After = $outcomeRows($lessonG2);
dzn_u_fix_assert(count($outcomesG2After) === 3 && (string) $outcomesG2After[2]->outcome_code === 'delivered' && $outcomesG2After[2]->reconciles_completion_event_id === null && (string) $outcomesG2After[2]->cause_code === '', 'Delivered after Student cancellation must append a remedy-free delivered outcome and clear the contradiction lineage');
$effectiveG2After = $payability->effective($lessonG2);
dzn_u_fix_assert((string) $effectiveG2After['disposition'] === 'payable' && (string) $effectiveG2After['basis_code'] === 'delivered_occurrence', 'Delivered after Student cancellation must re-derive payable delivered_occurrence');
$repeatG2After = $attendance->applyStatus($lessonG2, $versionG2, array(
    'attendance_status' => 'delivered',
    'correction_reason' => 'Synthetic repeated correction from Student cancellation back to delivered',
    'evidence_reference' => 'ts-g2-delivered-after-cancel-repeat', 'evidence_channel' => 'staff_record',
), dzn_u_fix_key('ts-g2-delivered-after-cancel-repeat'));
dzn_u_fix_assert(!empty($repeatG2After['idempotent']) && count($outcomeRows($lessonG2)) === 3 && $obligationCount($lessonG2) === 0, 'Repeated delivered-after-cancellation correction must converge without new outcomes or obligations');
$previewCause = $attendance->previewStatus($lessonG2, $versionG2, array('attendance_status' => 'delivered', 'cause_code' => 'mutual'));
dzn_u_fix_assert(empty($previewCause['ready']) && in_array('attendance_cause_code_invalid', $previewCause['blockers'], true), 'Preview must reject a non-empty cause for a non-cancelled status');
$previewTerminal = $attendance->previewStatus($lessonG2, $versionG2, array('attendance_status' => 'reassess'));
dzn_u_fix_assert(empty($previewTerminal['ready']) && in_array('attendance_case_not_confirmable', $previewTerminal['blockers'], true), 'Preview must mirror terminal-case refusal for reassess after settlement');
$previewSettledNonDelivery = $attendance->previewStatus($lessonG2, $versionG2, array('attendance_status' => 'teacher_non_delivery'));
dzn_u_fix_assert(!empty($previewSettledNonDelivery['ready']) && !empty($previewSettledNonDelivery['entitlement']['creates_academy_obligation']) && ($previewSettledNonDelivery['remuneration']['disposition'] ?? '') === 'non_payable' && ($previewSettledNonDelivery['remuneration']['basis_code'] ?? '') === 'academy_obligation', 'Preview must report teacher_non_delivery ready over a settled attendance case');
$previewSettledReview = $attendance->previewStatus($lessonG2, $versionG2, array('attendance_status' => 'review_required'));
dzn_u_fix_assert(!empty($previewSettledReview['ready']), 'Preview must report review_required ready over a settled attendance case when no academy obligation exists');
$settledNonDelivery = $attendance->applyStatus($lessonG2, $versionG2, array(
    'attendance_status' => 'teacher_non_delivery',
    'correction_reason' => 'Synthetic teacher non-delivery after settled attendance case',
    'evidence_reference' => 'ts-g2-settled-non-delivery', 'evidence_channel' => 'staff_record',
), dzn_u_fix_key('ts-g2-settled-non-delivery'));
dzn_u_fix_assert(($settledNonDelivery['attendance_status'] ?? '') === 'teacher_non_delivery' && $obligationCount($lessonG2) === 1, 'Teacher non-delivery over a settled attendance case must converge and create one obligation');
$outcomesG2Settled = $outcomeRows($lessonG2);
dzn_u_fix_assert(count($outcomesG2Settled) === 4 && (string) $outcomesG2Settled[3]->outcome_code === 'teacher_non_delivery' && (int) $outcomesG2Settled[3]->reconciles_completion_event_id > 0, 'Teacher non-delivery over a settled case must append a reconciled outcome');
$effectiveG2Settled = $payability->effective($lessonG2);
dzn_u_fix_assert((string) $effectiveG2Settled['disposition'] === 'non_payable' && (string) $effectiveG2Settled['basis_code'] === 'academy_obligation', 'Teacher non-delivery over a settled case must derive non-payable academy_obligation');

/* ---------------------------------------------------------------- emit HTTP handshake for the shell wrapper */
function dzn_ts_cookie_nonce(int $userId, string $action): array {
    $cookie = wp_generate_auth_cookie($userId, time() + 3600, 'logged_in');
    $name = defined('LOGGED_IN_COOKIE') ? LOGGED_IN_COOKIE : 'wordpress_logged_in';
    $previous = $_COOKIE[$name] ?? null;
    $_COOKIE[$name] = $cookie;
    wp_set_current_user($userId);
    $nonce = wp_create_nonce($action);
    if ($previous === null) unset($_COOKIE[$name]); else $_COOKIE[$name] = $previous;
    return array('cookie' => $name . '=' . $cookie, 'nonce' => $nonce);
}
$aAuth = dzn_ts_cookie_nonce($userA, 'dzn_teacher_statement_download');
$bAuth = dzn_ts_cookie_nonce($userB, 'dzn_teacher_statement_download');
$teacherRefA = (string) $wpdb->get_var($wpdb->prepare("SELECT reference_code FROM {$p}teachers WHERE id=%d", $teacherA));
$teacherRefB = (string) $wpdb->get_var($wpdb->prepare("SELECT reference_code FROM {$p}teachers WHERE id=%d", $teacherB));
$payload = array(
    'url' => admin_url('admin-post.php'),
    'action' => 'dzn_teacher_statement_download',
    'statement_id' => $statementId,
    'teacher_a_reference' => $teacherRefA,
    'teacher_b_reference' => $teacherRefB,
    'expected_total_text' => PricingMoney::format((int) $row->payable_amount_minor, (string) $row->currency, true),
    'expected_line_count' => 3,
    'a_cookie' => $aAuth['cookie'],
    'a_nonce' => $aAuth['nonce'],
    'b_cookie' => $bAuth['cookie'],
    'b_nonce' => $bAuth['nonce'],
);

echo "teacher-statement-runtime: service assertions OK\n";
echo 'DZN_TEACHER_STATEMENT_HTTP=' . wp_json_encode($payload) . "\n";
