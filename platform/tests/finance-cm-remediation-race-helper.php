<?php
/**
 * Disposable child-process helper for the ORP-REM-045 two-connection race proofs.
 *
 * Never a standalone test and never runs in production. The parent Finance runtime starts it with
 * DZN_CM_RACE_ACTION and DZN_WP_ROOT pointing at the disposable WordPress install. Each process
 * opens its own database connection through wp-load.php and exercises the real Finance/intro
 * services (or, for the override-before-initialization lock holder, inserts an uncommitted valid
 * override chain while holding the shared policy -> Teacher locks).
 */

use Delnavazan\Platform\Core\Application\Finance\FinanceRule;
use Delnavazan\Platform\Core\Application\Finance\FinanceSupport;
use Delnavazan\Platform\Core\Application\Finance\Integrity\FinancePayabilityIntegrity;
use Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService;
use Delnavazan\Platform\Core\Application\PostIntroPreparationService;

if (getenv('DZN_CM_RACE_ACTION') === '' || getenv('DZN_WP_ROOT') === '') {
    fwrite(STDERR, "Finance CM race helper refused.\n");
    exit(1);
}
$root = (string) getenv('DZN_WP_ROOT');
if (!is_file(rtrim($root, '/') . '/wp-load.php')) {
    fwrite(STDERR, "Finance CM race helper requires DZN_WP_ROOT.\n");
    exit(1);
}
require rtrim($root, '/') . '/wp-load.php';
if (!in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Finance CM race helper is disposable-runtime only.\n");
    exit(1);
}
wp_set_current_user(1);

$action = (string) getenv('DZN_CM_RACE_ACTION');
$barrier = (string) getenv('DZN_CM_RACE_START');
if ($barrier !== '') {
    $deadline = microtime(true) + 20.0;
    while (!is_file($barrier) && microtime(true) < $deadline) usleep(20000);
    if (!is_file($barrier)) throw new RuntimeException('finance_cm_race_barrier_timeout');
}
$marker = static function (string $path): void {
    if ($path !== '') file_put_contents($path, 'ready');
};

try {
    if ($action === 'override_holder') {
        $lessonId = (int) getenv('DZN_CM_RACE_LESSON');
        $lockedFile = (string) getenv('DZN_CM_RACE_LOCKED');
        $parentStarted = (string) getenv('DZN_CM_RACE_PARENT_STARTED');
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $snapshot = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d", $lessonId));
        if (!$snapshot) throw new RuntimeException('finance_cm_race_snapshot_missing');
        $teacherId = (int) $snapshot->teacher_id;
        if ($wpdb->query('START TRANSACTION') === false) throw new RuntimeException('finance_cm_race_tx_failed');
        try {
            FinanceSupport::lockPolicyRoot(false);
            FinanceSupport::lockTeacherRoot($teacherId, 1);
            if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_payability_evaluations WHERE lesson_id=%d", $lessonId)) !== 0) {
                throw new RuntimeException('finance_cm_race_evaluations_already_exist');
            }
            $now = gmdate('Y-m-d H:i:s');
            $base = array(
                'lesson_id' => $lessonId,
                'disposition' => 'non_payable',
                'basis_code' => 'introductory_policy_non_payable',
                'lesson_kind' => 'introductory',
                'delivery_outcome_id' => null,
                'delivery_state' => null,
                'attendance_state' => null,
                'remedy_class' => null,
                'academy_obligation_id' => null,
                'schedule_version_id' => (int) $snapshot->schedule_version_id,
                'snapshot_id' => (int) $snapshot->id,
                'override_id' => null,
                'policy_key' => (string) $snapshot->intro_policy_key,
                'policy_version' => (int) $snapshot->intro_policy_version,
            );
            $digest1 = FinancePayabilityIntegrity::digest($base);
            $wpdb->insert($p . 'finance_payability_evaluations', array(
                'lesson_id' => $lessonId, 'evaluation_sequence' => 1, 'applicable_slot' => 1,
                'disposition' => 'non_payable', 'basis_code' => 'introductory_policy_non_payable', 'lesson_kind' => 'introductory',
                'delivery_outcome_id' => null, 'delivery_state' => null, 'attendance_state' => null, 'remedy_class' => null,
                'academy_obligation_id' => null, 'schedule_version_id' => (int) $snapshot->schedule_version_id,
                'snapshot_id' => (int) $snapshot->id, 'override_id' => null,
                'policy_key' => (string) $snapshot->intro_policy_key, 'policy_version' => (int) $snapshot->intro_policy_version,
                'derivation_digest' => $digest1, 'rule_version' => FinanceRule::PAYABILITY_DERIVATION_VERSION,
                'reason_code' => 'operator_decision', 'evidence_channel' => 'staff_record',
                'evidence_reference_digest' => hash('sha256', 'finance-cm-race-derived'), 'evidence_at' => $now,
                'superseded_at' => null, 'superseded_by_evaluation_id' => null,
                'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1,
            ));
            $eval1 = (int) $wpdb->insert_id;
            if ($eval1 < 1) throw new RuntimeException('finance_cm_race_eval1_failed');
            $wpdb->insert($p . 'finance_payability_overrides', array(
                'lesson_id' => $lessonId, 'override_sequence' => 1, 'prior_evaluation_id' => $eval1,
                'prior_derivation_digest' => $digest1, 'disposition' => 'pending', 'reason_code' => 'operator_decision',
                'note' => 'Synthetic concurrent override', 'evidence_channel' => 'staff_record',
                'evidence_reference_digest' => hash('sha256', 'finance-cm-race-override'), 'evidence_at' => $now,
                'result_evaluation_id' => null, 'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1,
            ));
            $overrideId = (int) $wpdb->insert_id;
            if ($overrideId < 1) throw new RuntimeException('finance_cm_race_override_failed');
            $overrideValues = $base;
            $overrideValues['disposition'] = 'pending';
            $overrideValues['basis_code'] = 'administrator_override';
            $overrideValues['override_id'] = $overrideId;
            $overrideValues['policy_key'] = null;
            $overrideValues['policy_version'] = null;
            $digest2 = FinancePayabilityIntegrity::digest($overrideValues);
            $wpdb->insert($p . 'finance_payability_evaluations', array(
                'lesson_id' => $lessonId, 'evaluation_sequence' => 2, 'applicable_slot' => null,
                'disposition' => 'pending', 'basis_code' => 'administrator_override', 'lesson_kind' => 'introductory',
                'delivery_outcome_id' => null, 'delivery_state' => null, 'attendance_state' => null, 'remedy_class' => null,
                'academy_obligation_id' => null, 'schedule_version_id' => (int) $snapshot->schedule_version_id,
                'snapshot_id' => (int) $snapshot->id, 'override_id' => $overrideId,
                'policy_key' => null, 'policy_version' => null,
                'derivation_digest' => $digest2, 'rule_version' => FinanceRule::PAYABILITY_DERIVATION_VERSION,
                'reason_code' => 'operator_decision', 'evidence_channel' => 'staff_record',
                'evidence_reference_digest' => hash('sha256', 'finance-cm-race-override'), 'evidence_at' => $now,
                'superseded_at' => null, 'superseded_by_evaluation_id' => null,
                'recorded_at' => $now, 'recorded_by' => 1, 'created_at' => $now, 'created_by' => 1,
            ));
            $eval2 = (int) $wpdb->insert_id;
            if ($eval2 < 1) throw new RuntimeException('finance_cm_race_eval2_failed');
            $wpdb->update($p . 'finance_payability_overrides', array('result_evaluation_id' => $eval2), array('id' => $overrideId));
            $wpdb->query($wpdb->prepare("UPDATE {$p}finance_payability_evaluations SET superseded_at=%s,superseded_by_evaluation_id=%d,applicable_slot=NULL WHERE id=%d", $now, $eval2, $eval1));
            $wpdb->query($wpdb->prepare("UPDATE {$p}finance_payability_evaluations SET applicable_slot=1 WHERE id=%d", $eval2));
            $marker($lockedFile);
            if ($parentStarted !== '') {
                $deadline = microtime(true) + 15.0;
                while (!is_file($parentStarted) && microtime(true) < $deadline) usleep(20000);
            }
            usleep(200000);
            if ($wpdb->query('COMMIT') === false) throw new RuntimeException('finance_cm_race_commit_failed');
            echo json_encode(array('ok' => true, 'override_id' => $overrideId, 'evaluation_id' => $eval2));
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }
    } elseif ($action === 'correct_outcome') {
        $requestId = (int) getenv('DZN_CM_RACE_REQUEST');
        $marker((string) getenv('DZN_CM_RACE_MARKER'));
        $result = (new PostIntroPreparationService())->correctOutcome($requestId, 1, 'student_no_show', 'Synthetic CM race correction');
        echo json_encode(array('ok' => true, 'outcome' => $result['outcome'] ?? null, 'state' => $result['state'] ?? null));
    } elseif ($action === 'capture_after_completion') {
        $lessonId = (int) getenv('DZN_CM_RACE_LESSON');
        $marker((string) getenv('DZN_CM_RACE_MARKER'));
        $result = (new LessonFinanceOrchestrationService())->captureAfterCompletion($lessonId, 'legacy_intro_completion');
        echo json_encode(array('ok' => true, 'result' => $result));
    } else {
        throw new RuntimeException('finance_cm_race_unknown_action');
    }
} catch (Throwable $error) {
    echo json_encode(array('ok' => false, 'error' => trim($error->getMessage())));
    exit(0);
}
