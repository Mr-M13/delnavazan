<?php
/** Behavioural unit for the guarded SMS provider error 114 report/recovery payload. */
define('ABSPATH', '/tmp/');
define('DZN_SMS114_LIBRARY_ONLY', true);
if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');

function get_current_user_id(): int { return 7; }
function user_can(int $id, string $cap): bool { return $id === 7 && $cap === 'manage_options'; }
function wp_set_current_user(int $id): void {}
function get_users(array $args = array()): array { return array(7); }
function wp_json_encode($value): string { return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }

$platformRoot = dirname(__DIR__);
require_once $platformRoot . '/src/Integrations/Notifications/SmsIrTemplateRegistry.php';
require_once $platformRoot . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $platformRoot . '/src/Integrations/Notifications/Rules/NotificationEventRegistry.php';

final class Fake114Wpdb {
    public string $prefix = 'wp_';
    public array $rows = array(
        'booking_allocation_notifications' => array(),
        'booking_request_student_notifications' => array(),
        'notification_rule_deliveries' => array(),
        'notification_rule_attempts' => array(),
        'platform_audit_events' => array(),
    );
    public int $insert_id = 0;
    public string $last_error = '';
    public array $failReadTables = array();
    public ?int $failLockReadOnId = null;
    public ?array $failUpdate = null;
    public ?array $mutateOnGetRow = null;
    public ?array $mutateAttemptsOnLock = null;
    public bool $failAuditCountRead = false;
    public ?string $auditCountOverride = null;
    public ?string $tamperAuditDetail = null;
    private ?array $snapshot = null;

    public function query(string $sql) {
        $trim = trim($sql);
        if ($trim === 'START TRANSACTION') {
            $this->snapshot = array($this->rows, $this->insert_id);
            return 1;
        }
        if ($trim === 'COMMIT') { $this->snapshot = null; return 1; }
        if ($trim === 'ROLLBACK') {
            if ($this->snapshot !== null) {
                [$this->rows, $this->insert_id] = $this->snapshot;
                $this->snapshot = null;
            }
            return 1;
        }
        return 1;
    }

    public function prepare(string $sql, ...$args): string {
        if (count($args) === 1 && is_array($args[0])) $args = $args[0];
        $i = 0;
        return (string) preg_replace_callback('/%[sd]/', function (array $m) use ($args, &$i): string {
            $v = $args[$i++] ?? '';
            return $m[0] === '%d' ? (string) (int) $v : "'" . addslashes((string) $v) . "'";
        }, $sql);
    }

    private function tableFromSql(string $sql): string {
        foreach (array('booking_allocation_notifications', 'booking_request_student_notifications', 'notification_rule_attempts', 'notification_rule_deliveries', 'platform_audit_events') as $table) {
            if (str_contains($sql, $this->prefix . 'dzn_' . $table)) return $table;
        }
        return '';
    }

    public function get_results(string $sql, $output = null): array {
        $this->last_error = '';
        $table = $this->tableFromSql($sql);
        if (!empty($this->failReadTables[$table])) {
            $this->last_error = 'injected_read_failure';
            return array();
        }
        if ($table === 'booking_allocation_notifications') {
            $out = array();
            foreach ($this->rows[$table] as $row) {
                $state = (string) ($row['state'] ?? '');
                $error = (string) ($row['last_error_code'] ?? '');
                if (!in_array($state, array('failed', 'retryable'), true)) continue;
                if (!($error === '' || str_starts_with($error, 'sms_'))) continue;
                $out[] = $row;
            }
            usort($out, static fn(array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
            return array_slice($out, 0, 501);
        }
        if ($table === 'booking_request_student_notifications') {
            $out = array();
            foreach ($this->rows[$table] as $row) {
                $state = (string) ($row['state'] ?? '');
                $error = strtolower((string) ($row['last_error_code'] ?? ''));
                if (!in_array($state, array('failed', 'retryable'), true)) continue;
                $common = str_contains($error, '114') || str_contains($error, 'parameter') || str_starts_with($error, 'requeued_after_') || str_contains($error, 'ambiguous') || str_contains($error, 'conflicting') || str_contains($error, 'outcome_unknown') || str_contains($error, 'unconfirmed');
                if (!($common || str_starts_with($error, 'mobile_unknown') || in_array($error, array('send_refused', 'mobile_send_refused'), true))) continue;
                $out[] = $row;
            }
            usort($out, static fn(array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
            return array_slice($out, 0, 501);
        }
        if ($table === 'notification_rule_deliveries') {
            $out = array();
            foreach ($this->rows[$table] as $row) {
                if ((string) ($row['state'] ?? '') !== 'failed') continue;
                $error = strtolower((string) ($row['last_error_code'] ?? ''));
                $common = str_contains($error, '114') || str_contains($error, 'parameter') || str_starts_with($error, 'requeued_after_') || str_contains($error, 'ambiguous') || str_contains($error, 'conflicting') || str_contains($error, 'outcome_unknown') || str_contains($error, 'unconfirmed');
                if (!$common) continue;
                $out[] = $row;
            }
            usort($out, static fn(array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
            return array_slice($out, 0, 501);
        }
        if ($table === 'notification_rule_attempts') {
            $deliveryId = preg_match('/delivery_id=(\d+)/', $sql, $m) ? (int) $m[1] : 0;
            if ($deliveryId > 0 && str_contains($sql, 'FOR UPDATE') && $this->mutateAttemptsOnLock !== null && (int) ($this->mutateAttemptsOnLock['delivery_id'] ?? 0) === $deliveryId) {
                foreach ((array) $this->mutateAttemptsOnLock['add'] as $extra) {
                    $extra['id'] = count($this->rows[$table]) + 1;
                    $extra['delivery_id'] = $deliveryId;
                    $this->rows[$table][] = $extra;
                }
                $this->mutateAttemptsOnLock = null;
            }
            $out = array();
            foreach ($this->rows[$table] as $row) if ((int) $row['delivery_id'] === $deliveryId) $out[] = $row;
            usort($out, static fn(array $a, array $b): int => array((int) $a['attempt_sequence'], (string) $a['channel'], (int) $a['id']) <=> array((int) $b['attempt_sequence'], (string) $b['channel'], (int) $b['id']));
            return $out;
        }
        return array();
    }

    public function get_row(string $sql, $output = null) {
        $this->last_error = '';
        if (!preg_match('/FROM (\S+) WHERE id=(\d+) FOR UPDATE/', $sql, $m)) return null;
        $table = $this->tableFromSql($sql);
        $id = (int) $m[2];
        if ($this->failLockReadOnId !== null && $this->failLockReadOnId === $id) {
            $this->last_error = 'injected_locking_read_failure';
            return null;
        }
        foreach ($this->rows[$table] as $i => $row) {
            if ((int) $row['id'] !== $id) continue;
            if ($this->mutateOnGetRow !== null && (string) ($this->mutateOnGetRow['table'] ?? '') === $table && (int) ($this->mutateOnGetRow['id'] ?? 0) === $id) {
                $this->rows[$table][$i] = array_merge($row, (array) ($this->mutateOnGetRow['set'] ?? array()));
                $this->mutateOnGetRow = null;
                $row = $this->rows[$table][$i];
            }
            return $row;
        }
        return null;
    }

    private function auditKey(string $sql): string {
        return preg_match("/idempotency_key='([^']*)'/", $sql, $m) ? stripslashes($m[1]) : '';
    }

    public function get_var(string $sql) {
        $this->last_error = '';
        if (str_contains($sql, 'platform_audit_events')) {
            if ($this->failAuditCountRead && str_contains($sql, 'COUNT(*)')) {
                $this->last_error = 'injected_audit_read_failure';
                return '';
            }
            $key = $this->auditKey($sql);
            $matches = array_values(array_filter($this->rows['platform_audit_events'], static fn(array $a): bool => (string) ($a['idempotency_key'] ?? '') === $key));
            if (str_contains($sql, 'COUNT(*)')) return $this->auditCountOverride !== null ? $this->auditCountOverride : (string) count($matches);
            if (str_contains($sql, 'SELECT safe_detail')) return $matches ? (string) ($matches[0]['safe_detail'] ?? '') : '';
            return $matches ? (string) $matches[0]['id'] : '';
        }
        if (preg_match('/SELECT state FROM \S+ WHERE id=(\d+)/', $sql, $m)) {
            $table = $this->tableFromSql($sql);
            foreach ($this->rows[$table] as $row) if ((int) $row['id'] === (int) $m[1]) return (string) ($row['state'] ?? '');
        }
        return '';
    }

    public function insert(string $table, array $data): int {
        if (!str_contains($table, 'platform_audit_events')) return 0;
        if ($this->tamperAuditDetail !== null) $data['safe_detail'] = $this->tamperAuditDetail;
        $data['id'] = count($this->rows['platform_audit_events']) + 1;
        $this->rows['platform_audit_events'][] = $data;
        $this->insert_id = (int) $data['id'];
        return 1;
    }

    public function update(string $table, array $data, array $where): int {
        $name = $this->tableFromSql($table);
        foreach ($this->rows[$name] as $i => $row) {
            if ((int) $row['id'] !== (int) ($where['id'] ?? 0)) continue;
            foreach ($where as $key => $expected) {
                if ($key === 'id') continue;
                if ((string) ($row[$key] ?? '') !== (string) $expected) return 0;
            }
            if ($this->failUpdate !== null && ($this->failUpdate['table'] ?? '') === $name && (int) ($this->failUpdate['id'] ?? 0) === (int) $row['id']) return 0;
            $this->rows[$name][$i] = array_merge($row, $data);
            return 1;
        }
        return 0;
    }
}

function fixture114(): Fake114Wpdb {
    $db = new Fake114Wpdb();
    $recent = gmdate('Y-m-d H:i:s', time() - 3600);
    $future = gmdate('Y-m-d H:i:s', time() + 86400);
    $past = gmdate('Y-m-d H:i:s', time() - 604800);
    $db->rows['booking_allocation_notifications'][] = array('id'=>1,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'sms_send_refused','reference_id'=>10,'updated_at'=>$recent);
    $studentBase = array('delivery_id'=>20,'confirmation_id'=>0,'next_attempt_at'=>null,'lease_token_digest'=>null,'lease_expires_at'=>null,'handed_off_at'=>null,'updated_at'=>$recent);
    $db->rows['booking_request_student_notifications'][] = $studentBase + array('id'=>2,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'refused_mobile_failed_parameter_validation_114','notification_kind'=>'term_payment_teacher');
    $db->rows['booking_request_student_notifications'][] = $studentBase + array('id'=>3,'state'=>'failed','attempt_count'=>1,'last_error_code'=>'mobile_send_refused','notification_kind'=>'requested_teacher');
    $db->rows['booking_request_student_notifications'][] = $studentBase + array('id'=>4,'state'=>'failed','attempt_count'=>2,'last_error_code'=>'mobile_failed_parameter_validation_1140','notification_kind'=>'term_payment_teacher');
    $db->rows['booking_request_student_notifications'][] = $studentBase + array('id'=>5,'state'=>'failed','attempt_count'=>2,'last_error_code'=>'mobile_unknown_sms','notification_kind'=>'term_payment_teacher');
    $db->rows['booking_request_student_notifications'][] = $studentBase + array('id'=>6,'state'=>'retryable','attempt_count'=>1,'last_error_code'=>'refused_mobile_failed_parameter_validation_114','notification_kind'=>'term_payment_teacher');
    $db->rows['booking_request_student_notifications'][] = $studentBase + array('id'=>7,'state'=>'failed','attempt_count'=>2,'last_error_code'=>'mobile_failed_parameter_validation_114','notification_kind'=>'term_payment_teacher');
    $db->rows['booking_request_student_notifications'][] = $studentBase + array('id'=>8,'state'=>'retryable','attempt_count'=>2,'last_error_code'=>'requeued_after_sms_114_fix','notification_kind'=>'term_payment_teacher');
    $db->rows['booking_request_student_notifications'][] = array_merge($studentBase, array('id'=>9,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'refused_mobile_failed_parameter_validation_114','notification_kind'=>'term_payment_teacher','handed_off_at'=>$recent));
    $db->rows['booking_request_student_notifications'][] = array_merge($studentBase, array('id'=>10,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'refused_mobile_failed_parameter-validation_114','notification_kind'=>'term_payment_teacher'));
    $ruleBase = array('rule_id'=>1,'version_id'=>1,'event_id'=>5,'event_key'=>'post_intro.term_payment.teacher','channels'=>'["sms"]','state'=>'failed','next_attempt_at'=>null,'updated_at'=>$recent);
    $rule = static fn(array $over): array => array_merge($ruleBase, $over);
    $newRuleCode = 'refused_parameter_validation_114';
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>10,'expires_at'=>$future,'delivery_version'=>2,'attempt_count'=>1,'last_error_code'=>$newRuleCode));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>11,'expires_at'=>$future,'delivery_version'=>1,'channels'=>'["sms","email"]','attempt_count'=>1,'last_error_code'=>$newRuleCode));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>12,'expires_at'=>$future,'delivery_version'=>1,'attempt_count'=>2,'last_error_code'=>$newRuleCode));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>13,'expires_at'=>$future,'delivery_version'=>1,'attempt_count'=>2,'last_error_code'=>$newRuleCode));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>14,'expires_at'=>$future,'delivery_version'=>1,'attempt_count'=>2,'last_error_code'=>$newRuleCode));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>15,'expires_at'=>$future,'delivery_version'=>1,'attempt_count'=>1,'last_error_code'=>'parameter_validation_1140'));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>16,'expires_at'=>$past,'delivery_version'=>1,'attempt_count'=>1,'last_error_code'=>$newRuleCode));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>17,'expires_at'=>$future,'delivery_version'=>1,'attempt_count'=>1,'last_error_code'=>$newRuleCode));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>18,'expires_at'=>$future,'delivery_version'=>1,'event_key'=>'lesson.reminder.student','attempt_count'=>1,'last_error_code'=>$newRuleCode));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>19,'expires_at'=>$future,'delivery_version'=>1,'attempt_count'=>1,'last_error_code'=>'parameter_validation_114'));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>20,'expires_at'=>$future,'delivery_version'=>1,'attempt_count'=>1,'last_error_code'=>'requeued_after_sms_114_fix'));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>21,'expires_at'=>$future,'delivery_version'=>1,'attempt_count'=>2,'last_error_code'=>$newRuleCode));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>22,'expires_at'=>$future,'delivery_version'=>1,'attempt_count'=>2,'last_error_code'=>$newRuleCode));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>23,'expires_at'=>$future,'delivery_version'=>1,'attempt_count'=>2,'last_error_code'=>$newRuleCode));
    $db->rows['notification_rule_deliveries'][] = $rule(array('id'=>24,'expires_at'=>$future,'delivery_version'=>1,'attempt_count'=>1,'last_error_code'=>'refused_parameter-validation_114'));
    $attempt = static fn(int $id, int $delivery, int $seq, string $channel, string $state, ?string $outcome): array => array(
        'id'=>$id,'delivery_id'=>$delivery,'attempt_sequence'=>$seq,'channel'=>$channel,'state'=>$state,
        'outcome_code'=>$outcome,'attempted_at'=>$recent,'finished_at'=>$recent,
    );
    $db->rows['notification_rule_attempts'] = array(
        $attempt(1, 10, 1, 'sms', 'failed', 'refused_parameter_validation_114'),
        $attempt(2, 11, 1, 'sms', 'failed', 'refused_parameter_validation_114'),
        $attempt(3, 12, 1, 'sms', 'failed', 'refused_parameter_validation_114'),
        $attempt(4, 12, 2, 'sms', 'failed', 'sms_provider_status_ambiguous'),
        $attempt(5, 13, 1, 'sms', 'failed', 'refused_parameter_validation_114'),
        $attempt(6, 13, 2, 'sms', 'handed_off', null),
        $attempt(7, 14, 1, 'sms', 'failed', 'refused_parameter_validation_114'),
        $attempt(8, 14, 2, 'sms', 'acknowledged', 'acknowledged'),
        $attempt(9, 15, 1, 'sms', 'failed', 'parameter_validation_1140'),
        $attempt(10, 16, 1, 'sms', 'failed', 'refused_parameter_validation_114'),
        $attempt(11, 17, 1, 'email', 'failed', 'refused_parameter_validation_114'),
        $attempt(12, 18, 1, 'sms', 'failed', 'refused_parameter_validation_114'),
        $attempt(13, 19, 1, 'sms', 'failed', 'parameter_validation_114'),
        $attempt(14, 20, 1, 'sms', 'failed', 'parameter_validation_114'),
        $attempt(15, 21, 1, 'sms', 'failed', 'provider_failed'),
        $attempt(16, 21, 2, 'sms', 'failed', 'refused_parameter_validation_114'),
        $attempt(17, 22, 1, 'sms', 'failed', 'handoff_error'),
        $attempt(18, 22, 2, 'sms', 'failed', 'refused_parameter_validation_114'),
        $attempt(19, 23, 2, 'sms', 'failed', 'refused_parameter_validation_114'),
        $attempt(20, 24, 1, 'sms', 'failed', 'refused_parameter-validation_114'),
    );
    return $db;
}

function candidateByKey(array $report, string $key): ?array {
    foreach ($report['sms_provider_error_114_candidates'] as $candidate) {
        if ($candidate['table'] . ':' . $candidate['id'] === $key) return $candidate;
    }
    return null;
}

require_once dirname(__DIR__, 2) . '/deployment/qa/sms-provider-error-114-recovery.php';
$assert = static function (string $name, bool $ok): void { if (!$ok) throw new RuntimeException('SMS 114 recovery unit failed: ' . $name); };
$checksum = str_repeat('a', 64);

$wpdb = fixture114();
$report = dzn_sms114_report();
$assert('report is read-only and fingerprinted', $report['ok'] && $report['mutation_performed'] === false && preg_match('/^[0-9a-f]{64}$/', $report['fingerprint']) === 1 && ($report['scan']['complete'] ?? false) === true && ($report['scan']['limit_per_table'] ?? 0) === 500);
$assert('report inspects all candidate rows and complete attempt histories', $report['counts']['candidates'] === 25);
$assert('only exact single-channel terminal 114 rows are recoverable', $report['counts']['relevant'] === 2);
$student = candidateByKey($report, 'booking_request_student_notifications:2');
$assert('student exact 114 row is relevant with attempt and parameter-contract binding', is_array($student) && $student['relevant'] === true && ($student['channel'] ?? '') === 'sms' && ($student['attempt_identity']['attempt_count'] ?? 0) === 3 && ($student['parameter_contract']['template_key'] ?? '') === 'teacher_term_payment' && preg_match('/^[0-9a-f]{64}$/', (string) ($student['parameter_contract']['digest'] ?? '')) === 1);
$assert('allocation row is obsolete and never recoverable', (candidateByKey($report, 'booking_allocation_notifications:1')['decision'] ?? '') === 'booking_request_obsolete_do_not_resend');
$assert('historical student row is skipped', (candidateByKey($report, 'booking_request_student_notifications:3')['relevant'] ?? true) === false && (candidateByKey($report, 'booking_request_student_notifications:3')['decision'] ?? '') === 'historical_or_obsolete_booking_notification_do_not_resend');
$assert('lookalike student 1140 is refused', (candidateByKey($report, 'booking_request_student_notifications:4')['relevant'] ?? true) === false && (candidateByKey($report, 'booking_request_student_notifications:4')['decision'] ?? '') === 'lookalike_114_evidence_refused');
$assert('ambiguous student row is blocked', (candidateByKey($report, 'booking_request_student_notifications:5')['decision'] ?? '') === 'ambiguous_handoff_do_not_requeue');
$assert('non-failed student row is refused', (candidateByKey($report, 'booking_request_student_notifications:6')['decision'] ?? '') === 'non_failed_student_notification');
$assert('legacy student 114 evidence is reportable but not recoverable', (candidateByKey($report, 'booking_request_student_notifications:7')['relevant'] ?? true) === false && (candidateByKey($report, 'booking_request_student_notifications:7')['decision'] ?? '') === 'legacy_unverified_114_evidence_refused');
$assert('legacy student recovery marker requires review', (candidateByKey($report, 'booking_request_student_notifications:8')['relevant'] ?? true) === false && (candidateByKey($report, 'booking_request_student_notifications:8')['decision'] ?? '') === 'legacy_recovery_marker_requires_review');
$rule = candidateByKey($report, 'notification_rule_deliveries:10');
$assert('single-channel SMS rule delivery with exact 114 attempt is relevant', is_array($rule) && $rule['relevant'] === true && ($rule['channels'] ?? array()) === array('sms') && ($rule['attempt_identity']['attempt_id'] ?? 0) === 1 && ($rule['attempt_identity']['attempt_sequence'] ?? 0) === 1 && ($rule['attempt_history_digest'] ?? '') !== '' && ($rule['delivery_version'] ?? 0) === 2);
$assert('multi-channel rule delivery is never replayable', (candidateByKey($report, 'notification_rule_deliveries:11')['decision'] ?? '') === 'multi_channel_rule_delivery_do_not_replay');
$assert('older 114 followed by newer ambiguous SMS attempt is refused', (candidateByKey($report, 'notification_rule_deliveries:12')['decision'] ?? '') === 'ambiguous_attempt_history_do_not_requeue');
$assert('older 114 followed by unfinished SMS attempt is refused', (candidateByKey($report, 'notification_rule_deliveries:13')['decision'] ?? '') === 'unfinished_attempt_history_do_not_requeue');
$assert('attempt history with acceptance is refused', (candidateByKey($report, 'notification_rule_deliveries:14')['decision'] ?? '') === 'acceptance_history_do_not_requeue');
$assert('lookalike rule 1140 is refused', (candidateByKey($report, 'notification_rule_deliveries:15')['decision'] ?? '') === 'lookalike_114_evidence_refused');
$assert('expired rule delivery is refused at report', (candidateByKey($report, 'notification_rule_deliveries:16')['decision'] ?? '') === 'expired_rule_delivery');
$assert('sibling channel attempt history is refused', (candidateByKey($report, 'notification_rule_deliveries:17')['decision'] ?? '') === 'sibling_channel_evidence_do_not_replay');
$assert('rule event without an SMS template contract is refused', (candidateByKey($report, 'notification_rule_deliveries:18')['decision'] ?? '') === 'parameter_correction_not_deployed_or_template_unmapped');
$assert('legacy rule 114 evidence is reportable but not recoverable', (candidateByKey($report, 'notification_rule_deliveries:19')['relevant'] ?? true) === false && (candidateByKey($report, 'notification_rule_deliveries:19')['decision'] ?? '') === 'legacy_unverified_114_evidence_refused');
$assert('legacy rule recovery marker requires review', (candidateByKey($report, 'notification_rule_deliveries:20')['relevant'] ?? true) === false && (candidateByKey($report, 'notification_rule_deliveries:20')['decision'] ?? '') === 'legacy_recovery_marker_requires_review');
$assert('student exact 114 with handed_off evidence is refused', (candidateByKey($report, 'booking_request_student_notifications:9')['relevant'] ?? true) === false && (candidateByKey($report, 'booking_request_student_notifications:9')['decision'] ?? '') === 'handed_off_evidence_present_do_not_requeue');
$assert('rule with earlier provider_failed then verified 114 is refused', (candidateByKey($report, 'notification_rule_deliveries:21')['relevant'] ?? true) === false && (candidateByKey($report, 'notification_rule_deliveries:21')['decision'] ?? '') === 'prior_attempt_non_acceptance_unproven');
$assert('rule with earlier handoff_error then verified 114 is refused', (candidateByKey($report, 'notification_rule_deliveries:22')['relevant'] ?? true) === false && (candidateByKey($report, 'notification_rule_deliveries:22')['decision'] ?? '') === 'prior_attempt_non_acceptance_unproven');
$assert('rule with missing attempt sequence is refused', (candidateByKey($report, 'notification_rule_deliveries:23')['relevant'] ?? true) === false && (candidateByKey($report, 'notification_rule_deliveries:23')['decision'] ?? '') === 'attempt_history_inconsistent');
$assert('malformed punctuation student code is not treated as exact 114', (candidateByKey($report, 'booking_request_student_notifications:10')['relevant'] ?? true) === false && (candidateByKey($report, 'booking_request_student_notifications:10')['decision'] ?? '') === 'lookalike_114_evidence_refused');
$assert('malformed punctuation rule code is not treated as exact 114', (candidateByKey($report, 'notification_rule_deliveries:24')['relevant'] ?? true) === false && (candidateByKey($report, 'notification_rule_deliveries:24')['decision'] ?? '') === 'lookalike_114_evidence_refused');
$fingerprintBefore = $report['fingerprint'];
$wpdb->rows['notification_rule_deliveries'][0]['delivery_version'] = 3;
$assert('report fingerprint binds delivery version and evidence', dzn_sms114_report()['fingerprint'] !== $fingerprintBefore);

$wpdb = fixture114();
$report = dzn_sms114_report();
$threw = false;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', str_repeat('b', 64), $checksum); } catch (Throwable $e) { $threw = $e->getMessage() === 'fingerprint_mismatch'; }
$assert('fingerprint mismatch refuses recovery', $threw);
$recovered = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report['fingerprint'], $checksum);
$assert('relevant exact 114 rows requeued transactionally', $recovered['ok'] && $recovered['mutation_performed'] && count($recovered['requeued']) === 2);
$assert('post verification is computed', $recovered['post_verification']['duplicate_prevented'] === true && $recovered['post_verification']['original_failure_preserved_in_audit'] === true && $recovered['post_verification']['verified_requeued'] === 2);
$assert('public recovery output omits internal expected audit detail', !array_key_exists('expected_detail', $recovered['requeued'][0] ?? array()) && !str_contains((string) wp_json_encode($recovered), 'safe_detail=') && !str_contains((string) wp_json_encode($recovered), 'backup_sha256='));
$assert('refused rows produce no queue mutation or audit', count($wpdb->rows['platform_audit_events']) === 2 && count($wpdb->rows['notification_rule_deliveries']) === 15);
$details = implode("\n", array_column($wpdb->rows['platform_audit_events'], 'safe_detail'));
$assert('audit preserves failure, channel, attempt, parameter contract and incident evidence', str_contains($details, 'channel=sms') && str_contains($details, 'previous_error=refused_mobile_failed_parameter_validation_114') && str_contains($details, 'previous_error=refused_parameter_validation_114') && str_contains($details, 'attempt=3:') && str_contains($details, 'attempt=1:1') && str_contains($details, 'parameter_contract=') && str_contains($details, 'incident=sms_provider_error_114') && !str_contains($details, 'provider_error=114'));
$studentRow = null; $ruleRow = null; $ruleAttempts = array();
foreach ($wpdb->rows['booking_request_student_notifications'] as $row) if ((int) $row['id'] === 2) $studentRow = $row;
foreach ($wpdb->rows['notification_rule_deliveries'] as $row) if ((int) $row['id'] === 10) $ruleRow = $row;
foreach ($wpdb->rows['notification_rule_attempts'] as $row) if ((int) $row['delivery_id'] === 10) $ruleAttempts[] = $row;
$assert('student requeue preserves attempt history and clears lease', is_array($studentRow) && (string) $studentRow['state'] === 'retryable' && (int) $studentRow['attempt_count'] === 3 && (string) $studentRow['last_error_code'] === 'requeued_after_verified_sms_114_refusal' && $studentRow['lease_token_digest'] === null && (string) $studentRow['next_attempt_at'] !== '');
$assert('rule requeue is single-channel SMS, preserves attempt count, bumps version and keeps attempts', is_array($ruleRow) && (string) $ruleRow['state'] === 'queued' && (int) $ruleRow['attempt_count'] === 1 && (int) $ruleRow['delivery_version'] === 3 && count($ruleAttempts) === 1 && (string) $ruleAttempts[0]['outcome_code'] === 'refused_parameter_validation_114');
foreach ($wpdb->rows['notification_rule_deliveries'] as $row) if ((int) $row['id'] !== 10) $assert('refused rule deliveries remain failed', (string) $row['state'] === 'failed' && (string) $row['last_error_code'] !== 'requeued_after_verified_sms_114_refusal');
foreach ($wpdb->rows['booking_request_student_notifications'] as $row) if ((int) $row['id'] !== 2) $assert('refused student deliveries remain failed/retryable without recovery marker', (string) $row['last_error_code'] !== 'requeued_after_verified_sms_114_refusal');
$assert('non-requeued advanced cases produced no audit rows', count($wpdb->rows['platform_audit_events']) === 2);

$wpdb = fixture114();
$report2 = dzn_sms114_report();
$studentCandidate = candidateByKey($report2, 'booking_request_student_notifications:2');
$key = hash('sha256', 'sms114-recovery:v2:booking_request_student_notifications:2:' . (string) $studentCandidate['evidence_digest'] . ':' . $report2['fingerprint'] . ':' . $checksum);
$wpdb->rows['platform_audit_events'][] = array('id'=>1,'idempotency_key'=>$key,'event_type'=>'sms_provider_error_114.recovery_requeued','safe_detail'=>'table=booking_request_student_notifications;channel=sms;previous_error=refused_mobile_failed_parameter_validation_114');
$duplicate = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report2['fingerprint'], $checksum);
$assert('duplicate requeue is refused by exact evidence key', count(array_filter($duplicate['skipped'], static fn(array $r): bool => $r['decision'] === 'already_requeued_duplicate_prevented')) === 1 && count($duplicate['requeued']) === 1 && count($wpdb->rows['platform_audit_events']) === 2);

$wpdb = fixture114();
$report3 = dzn_sms114_report();
$wpdb->failUpdate = array('table'=>'notification_rule_deliveries','id'=>10);
$threw = false;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report3['fingerprint'], $checksum); } catch (Throwable $e) { $threw = str_starts_with($e->getMessage(), 'recovery_rolled_back:'); }
$assert('affected-row mismatch rolls back the entire batch including audit', $threw && $wpdb->rows['platform_audit_events'] === array() && (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'failed' && (string) $wpdb->rows['notification_rule_deliveries'][0]['state'] === 'failed');

$wpdb = fixture114();
$report4 = dzn_sms114_report();
$wpdb->mutateOnGetRow = array('table'=>'booking_request_student_notifications','id'=>2,'set'=>array('last_error_code'=>'mobile_unknown_sms'));
$lockedAmbiguous = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report4['fingerprint'], $checksum);
$blockedStudent = array_values(array_filter($lockedAmbiguous['skipped'], static fn(array $r): bool => $r['table'] === 'booking_request_student_notifications' && $r['id'] === 2));
$assert('locked student ambiguity blocks requeue without audit or state rewrite', count($lockedAmbiguous['requeued']) === 1 && count($blockedStudent) === 1 && $blockedStudent[0]['decision'] === 'ambiguous_handoff_blocked');
$assert('locked student ambiguity leaves row failed/unknown and only rule audit written', (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'failed' && (string) $wpdb->rows['booking_request_student_notifications'][0]['last_error_code'] === 'mobile_unknown_sms' && count($wpdb->rows['platform_audit_events']) === 1);

$wpdb = fixture114();
$report5 = dzn_sms114_report();
$wpdb->mutateOnGetRow = array('table'=>'booking_request_student_notifications','id'=>2,'set'=>array('updated_at'=>gmdate('Y-m-d H:i:s', time() - 10)));
$changedEvidence = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report5['fingerprint'], $checksum);
$changedStudent = array_values(array_filter($changedEvidence['skipped'], static fn(array $r): bool => $r['table'] === 'booking_request_student_notifications' && $r['id'] === 2));
$assert('locked student evidence change is refused without mutation', count($changedStudent) === 1 && $changedStudent[0]['decision'] === 'evidence_changed_since_report' && (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'failed' && count($wpdb->rows['platform_audit_events']) === 1);

$wpdb = fixture114();
$report6 = dzn_sms114_report();
$wpdb->mutateOnGetRow = array('table'=>'notification_rule_deliveries','id'=>10,'set'=>array('expires_at'=>gmdate('Y-m-d H:i:s', time() - 5)));
$lockedExpired = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report6['fingerprint'], $checksum);
$expiredRule = array_values(array_filter($lockedExpired['skipped'], static fn(array $r): bool => $r['table'] === 'notification_rule_deliveries' && $r['id'] === 10));
$assert('locked expiry revalidation refuses a rule delivery that expired after report', count($lockedExpired['requeued']) === 1 && count($expiredRule) === 1 && $expiredRule[0]['decision'] === 'expired_since_report');
$rule10 = null;
foreach ($wpdb->rows['notification_rule_deliveries'] as $row) if ((int) $row['id'] === 10) $rule10 = $row;
$assert('locked expiry refusal leaves rule delivery failed and un-audited', is_array($rule10) && (string) $rule10['state'] === 'failed' && (string) $rule10['last_error_code'] === 'refused_parameter_validation_114' && count($wpdb->rows['platform_audit_events']) === 1);

$wpdb = fixture114();
$report7 = dzn_sms114_report();
$wpdb->mutateAttemptsOnLock = array('delivery_id'=>10,'add'=>array(array('attempt_sequence'=>2,'channel'=>'sms','state'=>'handed_off','outcome_code'=>null,'attempted_at'=>gmdate('Y-m-d H:i:s'),'finished_at'=>null)));
$lockedAttempts = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report7['fingerprint'], $checksum);
$attemptBlocked = array_values(array_filter($lockedAttempts['skipped'], static fn(array $r): bool => $r['table'] === 'notification_rule_deliveries' && $r['id'] === 10));
$assert('locked complete attempt history reread blocks newer unfinished SMS attempt', count($lockedAttempts['requeued']) === 1 && count($attemptBlocked) === 1 && $attemptBlocked[0]['decision'] === 'ambiguous_handoff_blocked');
$assert('locked attempt-history refusal mutates no rule queue or audit row', (string) $wpdb->rows['notification_rule_deliveries'][0]['state'] === 'failed' && (string) $wpdb->rows['notification_rule_deliveries'][0]['last_error_code'] === 'refused_parameter_validation_114' && count($wpdb->rows['platform_audit_events']) === 1);

$wpdb = fixture114();
$report8 = dzn_sms114_report();
$wpdb->mutateAttemptsOnLock = array('delivery_id'=>10,'add'=>array(array('attempt_sequence'=>2,'channel'=>'sms','state'=>'acknowledged','outcome_code'=>'acknowledged','attempted_at'=>gmdate('Y-m-d H:i:s'),'finished_at'=>gmdate('Y-m-d H:i:s'))));
$lockedAccepted = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report8['fingerprint'], $checksum);
$acceptedBlocked = array_values(array_filter($lockedAccepted['skipped'], static fn(array $r): bool => $r['table'] === 'notification_rule_deliveries' && $r['id'] === 10));
$assert('locked newer acceptance blocks rule recovery with no queue mutation', count($lockedAccepted['requeued']) === 1 && count($acceptedBlocked) === 1 && $acceptedBlocked[0]['decision'] === 'newer_acceptance_blocked' && (string) $wpdb->rows['notification_rule_deliveries'][0]['state'] === 'failed' && count($wpdb->rows['platform_audit_events']) === 1);


// Scoped/paginated candidate scan completeness and read-error handling.
$wpdb = fixture114();
$goodReport = dzn_sms114_report();
$assert('base report scan is complete', $goodReport['ok'] && $goodReport['scan']['complete'] === true);
$wpdb->failReadTables['notification_rule_deliveries'] = true;
$failedCandidates = dzn_sms114_report();
$assert('candidate table read failure is a structured failed report', $failedCandidates['ok'] === false && ($failedCandidates['error'] ?? '') === 'candidate_scan_failed' && ($failedCandidates['scan']['complete'] ?? true) === false && isset($failedCandidates['scan']['read_errors']['notification_rule_deliveries']));
$threw = false;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $goodReport['fingerprint'], $checksum); } catch (Throwable $e) { $threw = $e->getMessage() === 'candidate_scan_failed'; }
$assert('recovery refuses a failed candidate scan with no mutation or audit', $threw && count($wpdb->rows['platform_audit_events']) === 0 && (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'failed' && (string) $wpdb->rows['notification_rule_deliveries'][0]['state'] === 'failed');

$wpdb = fixture114();
$goodReport = dzn_sms114_report();
$wpdb->failReadTables['notification_rule_attempts'] = true;
$failedAttemptScan = dzn_sms114_report();
$assert('attempt history read failure is a structured failed report', $failedAttemptScan['ok'] === false && ($failedAttemptScan['error'] ?? '') === 'candidate_scan_failed' && ($failedAttemptScan['scan']['complete'] ?? true) === false && count($failedAttemptScan['scan']['read_errors']) >= 1);
$threw = false;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $goodReport['fingerprint'], $checksum); } catch (Throwable $e) { $threw = $e->getMessage() === 'candidate_scan_failed'; }
$assert('recovery refuses an attempt-history read failure with no mutation or audit', $threw && count($wpdb->rows['platform_audit_events']) === 0 && (string) $wpdb->rows['notification_rule_deliveries'][0]['state'] === 'failed');

$wpdb = fixture114();
for ($i = 0; $i < 505; $i++) {
    $wpdb->rows['notification_rule_deliveries'][] = array(
        'id' => 1000 + $i, 'uid' => 'unrelated-' . $i, 'rule_id' => 1, 'version_id' => 1, 'event_id' => 5,
        'event_key' => 'post_intro.term_payment.teacher', 'channels' => '["sms"]', 'state' => 'failed',
        'attempt_count' => 1, 'last_error_code' => 'send_refused', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        'next_attempt_at' => null, 'delivery_version' => 1, 'updated_at' => gmdate('Y-m-d H:i:s', time() - 3600),
    );
}
$wpdb->rows['notification_rule_deliveries'][] = array(
    'id' => 2000, 'uid' => 'verified-beyond-limit', 'rule_id' => 1, 'version_id' => 1, 'event_id' => 5,
    'event_key' => 'post_intro.term_payment.teacher', 'channels' => '["sms"]', 'state' => 'failed',
    'attempt_count' => 1, 'last_error_code' => 'refused_parameter_validation_114',
    'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'next_attempt_at' => null, 'delivery_version' => 1,
    'updated_at' => gmdate('Y-m-d H:i:s', time() - 3600),
);
$wpdb->rows['notification_rule_attempts'][] = array(
    'id' => 500, 'delivery_id' => 2000, 'attempt_sequence' => 1, 'channel' => 'sms', 'state' => 'failed',
    'outcome_code' => 'refused_parameter_validation_114', 'attempted_at' => gmdate('Y-m-d H:i:s', time() - 3600),
    'finished_at' => gmdate('Y-m-d H:i:s', time() - 3600),
);
$scopedReport = dzn_sms114_report();
$beyond = candidateByKey($scopedReport, 'notification_rule_deliveries:2000');
$assert('verified candidate beyond 500 unrelated failures is found', $scopedReport['ok'] && $scopedReport['scan']['complete'] === true && is_array($beyond) && $beyond['relevant'] === true && $beyond['decision'] === 'expiry_open_operational_rule_delivery');

$wpdb = fixture114();
for ($i = 0; $i < 501; $i++) {
    $wpdb->rows['notification_rule_deliveries'][] = array(
        'id' => 3000 + $i, 'uid' => 'scoped-overflow-' . $i, 'rule_id' => 1, 'version_id' => 1, 'event_id' => 5,
        'event_key' => 'post_intro.term_payment.teacher', 'channels' => '["sms"]', 'state' => 'failed',
        'attempt_count' => 1, 'last_error_code' => 'refused_parameter_validation_114',
        'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'next_attempt_at' => null, 'delivery_version' => 1,
        'updated_at' => gmdate('Y-m-d H:i:s', time() - 3600),
    );
}
$overflow = dzn_sms114_report();
$assert('scoped candidate overflow is explicit and incomplete', $overflow['ok'] === false && ($overflow['error'] ?? '') === 'candidate_scan_incomplete' && ($overflow['scan']['complete'] ?? true) === false && !empty($overflow['scan']['truncated_tables']['notification_rule_deliveries']));
$threw = false;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $overflow['fingerprint'], $checksum); } catch (Throwable $e) { $threw = $e->getMessage() === 'candidate_scan_incomplete'; }
$assert('recovery refuses an incomplete candidate scan with no mutation or audit', $threw && count($wpdb->rows['platform_audit_events']) === 0 && (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'failed');


// Lossy normalization must never authorize replay or hide a raw evidence change under lock.
$wpdb = fixture114();
$report = dzn_sms114_report();
$wpdb->mutateOnGetRow = array('table'=>'notification_rule_deliveries','id'=>10,'set'=>array('last_error_code'=>'refused_parameter-validation_114'));
$punctRule = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report['fingerprint'], $checksum);
$punctRuleSkip = array_values(array_filter($punctRule['skipped'], static fn(array $r): bool => $r['table'] === 'notification_rule_deliveries' && $r['id'] === 10));
$rule10 = null;
foreach ($wpdb->rows['notification_rule_deliveries'] as $row) if ((int) $row['id'] === 10) $rule10 = $row;
$assert('punctuation-only rule error change under lock is refused without rewrite', count($punctRuleSkip) === 1 && $punctRuleSkip[0]['decision'] === 'lookalike_114_evidence_refused' && is_array($rule10) && (string) $rule10['state'] === 'failed' && (string) $rule10['last_error_code'] === 'refused_parameter-validation_114' && count($wpdb->rows['platform_audit_events']) === 1);

$wpdb = fixture114();
$report = dzn_sms114_report();
$wpdb->mutateOnGetRow = array('table'=>'booking_request_student_notifications','id'=>2,'set'=>array('last_error_code'=>'refused_mobile_failed_parameter-validation_114'));
$punctStudent = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report['fingerprint'], $checksum);
$punctStudentSkip = array_values(array_filter($punctStudent['skipped'], static fn(array $r): bool => $r['table'] === 'booking_request_student_notifications' && $r['id'] === 2));
$student2 = null;
foreach ($wpdb->rows['booking_request_student_notifications'] as $row) if ((int) $row['id'] === 2) $student2 = $row;
$assert('punctuation-only student error change under lock is refused without rewrite', count($punctStudentSkip) === 1 && $punctStudentSkip[0]['decision'] === 'lookalike_114_evidence_refused' && is_array($student2) && (string) $student2['state'] === 'failed' && (string) $student2['last_error_code'] === 'refused_mobile_failed_parameter-validation_114' && count($wpdb->rows['platform_audit_events']) === 1);

// A locking-read failure after an earlier candidate wrote must abort and roll back everything.
$wpdb = fixture114();
$report = dzn_sms114_report();
$wpdb->failLockReadOnId = 10;
$lockError = null;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report['fingerprint'], $checksum); } catch (Throwable $e) { $lockError = $e->getMessage(); }
$wpdb->failLockReadOnId = null;
$student2 = null; $rule10 = null;
foreach ($wpdb->rows['booking_request_student_notifications'] as $row) if ((int) $row['id'] === 2) $student2 = $row;
foreach ($wpdb->rows['notification_rule_deliveries'] as $row) if ((int) $row['id'] === 10) $rule10 = $row;
$assert('locking-read failure after earlier write aborts and rolls back the batch', is_string($lockError) && str_contains($lockError, 'recovery_rolled_back:recovery_locked_read_failed') && $wpdb->rows['platform_audit_events'] === array() && is_array($student2) && (string) $student2['state'] === 'failed' && (string) $student2['last_error_code'] === 'refused_mobile_failed_parameter_validation_114' && is_array($rule10) && (string) $rule10['state'] === 'failed' && (string) $rule10['last_error_code'] === 'refused_parameter_validation_114');

// A full SQL sentinel page containing malformed matches ahead of a verified refusal must be incomplete (never silently complete).
$wpdb = fixture114();
for ($i = 0; $i < 501; $i++) {
    $wpdb->rows['notification_rule_deliveries'][] = array(
        'id' => 4000 + $i, 'uid' => 'malformed-overflow-' . $i, 'rule_id' => 1, 'version_id' => 1, 'event_id' => 5,
        'event_key' => 'post_intro.term_payment.teacher', 'channels' => '["sms"]', 'state' => 'failed',
        'attempt_count' => 1, 'last_error_code' => 'parameterXvalidation_114',
        'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'next_attempt_at' => null, 'delivery_version' => 1,
        'updated_at' => gmdate('Y-m-d H:i:s', time() - 3600),
    );
}
$wpdb->rows['notification_rule_deliveries'][] = array(
    'id' => 5000, 'uid' => 'verified-after-malformed', 'rule_id' => 1, 'version_id' => 1, 'event_id' => 5,
    'event_key' => 'post_intro.term_payment.teacher', 'channels' => '["sms"]', 'state' => 'failed',
    'attempt_count' => 1, 'last_error_code' => 'refused_parameter_validation_114',
    'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'next_attempt_at' => null, 'delivery_version' => 1,
    'updated_at' => gmdate('Y-m-d H:i:s', time() - 3600),
);
$wpdb->rows['notification_rule_attempts'][] = array(
    'id' => 600, 'delivery_id' => 5000, 'attempt_sequence' => 1, 'channel' => 'sms', 'state' => 'failed',
    'outcome_code' => 'refused_parameter_validation_114', 'attempted_at' => gmdate('Y-m-d H:i:s', time() - 3600),
    'finished_at' => gmdate('Y-m-d H:i:s', time() - 3600),
);
$fullPage = dzn_sms114_report();
$assert('full SQL sentinel page ahead of verified candidate is incomplete, not silently complete', $fullPage['ok'] === false && ($fullPage['error'] ?? '') === 'candidate_scan_incomplete' && ($fullPage['scan']['complete'] ?? true) === false && !empty($fullPage['scan']['truncated_tables']['notification_rule_deliveries']) && candidateByKey($fullPage, 'notification_rule_deliveries:5000') === null);


// Report output must never carry raw stored error text or attempt outcome text, while raw changes still change the fingerprint.
$wpdb = fixture114();
$studentClone = $wpdb->rows['booking_request_student_notifications'][0];
$studentClone['id'] = 30;
$studentClone['state'] = 'failed';
$studentClone['attempt_count'] = 1;
$studentClone['last_error_code'] = 'refused_mobile_failed_parameter_validation_114 ZzLeakStudentText';
$studentClone['handed_off_at'] = null;
$studentClone['next_attempt_at'] = null;
$studentClone['lease_token_digest'] = null;
$studentClone['lease_expires_at'] = null;
$studentClone['notification_kind'] = 'term_payment_teacher';
$wpdb->rows['booking_request_student_notifications'][] = $studentClone;
$ruleClone = $wpdb->rows['notification_rule_deliveries'][0];
$ruleClone['id'] = 40;
$ruleClone['state'] = 'failed';
$ruleClone['attempt_count'] = 2;
$ruleClone['delivery_version'] = 1;
$ruleClone['expires_at'] = gmdate('Y-m-d H:i:s', time() + 86400);
$ruleClone['updated_at'] = gmdate('Y-m-d H:i:s', time() - 3600);
$ruleClone['last_error_code'] = 'refused_parameter_validation_114 ZzLeakRuleText';
$wpdb->rows['notification_rule_deliveries'][] = $ruleClone;
$wpdb->rows['notification_rule_attempts'][] = array(
    'id' => 900, 'delivery_id' => 40, 'attempt_sequence' => 1, 'channel' => 'sms', 'state' => 'failed',
    'outcome_code' => 'refused_parameter_validation_114 ZzLeakPriorText',
    'attempted_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'finished_at' => gmdate('Y-m-d H:i:s', time() - 3600),
);
$wpdb->rows['notification_rule_attempts'][] = array(
    'id' => 901, 'delivery_id' => 40, 'attempt_sequence' => 2, 'channel' => 'sms', 'state' => 'failed',
    'outcome_code' => 'refused_parameter_validation_114',
    'attempted_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'finished_at' => gmdate('Y-m-d H:i:s', time() - 3600),
);
$leakReport = dzn_sms114_report();
$leakJson = wp_json_encode($leakReport);
$assert('serialized report contains no raw student or attempt diagnostic free text', stripos((string) $leakJson, 'zzleakstudenttext') === false && stripos((string) $leakJson, 'zzleakruletext') === false && stripos((string) $leakJson, 'zzleakpriortext') === false);
$leakCandidate = candidateByKey($leakReport, 'notification_rule_deliveries:40');
$assert('report exposes only allowlisted diagnostic labels and digests for rule candidates', is_array($leakCandidate) && !isset($leakCandidate['attempt_history']) && !isset($leakCandidate['latest_attempt']) && !isset($leakCandidate['error_code']) && ($leakCandidate['error_label'] ?? '') === 'lookalike_114_code' && preg_match('/^[0-9a-f]{64}$/', (string) ($leakCandidate['attempt_identity']['outcome_digest'] ?? '')) === 1 && preg_match('/^[0-9a-f]{64}$/', (string) ($leakCandidate['evidence_digest'] ?? '')) === 1);
$studentLeakCandidate = candidateByKey($leakReport, 'booking_request_student_notifications:30');
$assert('report exposes only allowlisted diagnostic labels and digests for student candidates', is_array($studentLeakCandidate) && !isset($studentLeakCandidate['error_code']) && ($studentLeakCandidate['error_label'] ?? '') === 'lookalike_114_code' && preg_match('/^[0-9a-f]{64}$/', (string) ($studentLeakCandidate['attempt_identity']['stored_error_digest'] ?? '')) === 1);
$wpdb->rows['booking_request_student_notifications'][] = array_merge($studentClone, array('id' => 31, 'last_error_code' => 'refused_mobile_failed_parameter_validation_114', 'notification_kind' => 'ZzLeakKindText'));
$malformedRule = array_merge($ruleClone, array('id' => 41, 'event_key' => 'ZzLeakEventText.114', 'channels' => '["ZzLeakChannelText","sms"]', 'last_error_code' => 'refused_parameter_validation_114', 'attempt_count' => 1));
$wpdb->rows['notification_rule_deliveries'][] = $malformedRule;
$wpdb->rows['notification_rule_attempts'][] = array(
    'id' => 902, 'delivery_id' => 41, 'attempt_sequence' => 1, 'channel' => 'sms', 'state' => 'failed',
    'outcome_code' => 'refused_parameter_validation_114',
    'attempted_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'finished_at' => gmdate('Y-m-d H:i:s', time() - 3600),
);
$malformedReport = dzn_sms114_report();
$malformedJson = (string) wp_json_encode($malformedReport);
$assert('malformed event key, notification kind and channel values are redacted or allowlisted', stripos($malformedJson, 'zzleakeventtext') === false && stripos($malformedJson, 'zzleakkindextext') === false && stripos($malformedJson, 'zzleakchanneltext') === false);
$malformedStudent = candidateByKey($malformedReport, 'booking_request_student_notifications:31');
$malformedRuleCandidate = candidateByKey($malformedReport, 'notification_rule_deliveries:41');
$assert('malformed student kind publishes only unregistered label', is_array($malformedStudent) && ($malformedStudent['notification_kind'] ?? '') === 'unregistered_notification_kind' && ($malformedStudent['attempt_identity']['notification_kind'] ?? '') === 'unregistered_notification_kind');
$assert('malformed rule event and channel publish only unregistered labels', is_array($malformedRuleCandidate) && ($malformedRuleCandidate['event_key'] ?? '') === 'unregistered_event_key' && ($malformedRuleCandidate['notification_kind'] ?? '') === 'unregistered_event_key' && ($malformedRuleCandidate['channels'] ?? array()) === array('unregistered_channel', 'sms'));
$assert('registered event key, kind and channels remain meaningful', (candidateByKey($malformedReport, 'notification_rule_deliveries:10')['event_key'] ?? '') === 'post_intro.term_payment.teacher' && (candidateByKey($malformedReport, 'booking_request_student_notifications:2')['notification_kind'] ?? '') === 'term_payment_teacher' && (candidateByKey($malformedReport, 'notification_rule_deliveries:10')['channels'] ?? array()) === array('sms'));
$assert('token-shaped exception and provider diagnostics use fixed fallback labels', dzn_sms114_safe_error_code(new RuntimeException('token_like_exception_secret')) === 'recovery_error' && dzn_sms114_safe_error_code(new RuntimeException('fingerprint_mismatch')) === 'fingerprint_mismatch' && dzn_sms114_safe_error_code(new RuntimeException('recovery_rolled_back:post_audit_count_verification_failed')) === 'recovery_rolled_back:post_audit_count_verification_failed' && dzn_sms114_safe_reason_label('provider_token_like_secret') === 'provider_reason_redacted' && dzn_sms114_safe_reason_label('acknowledged') === 'acknowledged' && dzn_sms114_safe_reason_label('') === '');
$leakFingerprint = $malformedReport['fingerprint'];
foreach ($wpdb->rows['notification_rule_attempts'] as $attemptIndex => $attemptRow) if ((int) $attemptRow['id'] === 900) $wpdb->rows['notification_rule_attempts'][$attemptIndex]['outcome_code'] = 'refused_parameter_validation_114 ZzLeakPriorTexu';
$leakReportChanged = dzn_sms114_report();
$assert('raw prior-attempt outcome change changes report fingerprint without leaking text', $leakReportChanged['fingerprint'] !== $leakFingerprint && stripos((string) wp_json_encode($leakReportChanged), 'zzleakpriortexu') === false);

// Post-verification failures must abort and roll back before COMMIT (no queue or audit changes survive).
$wpdb = fixture114();
$reportVerify = dzn_sms114_report();
$wpdb->failAuditCountRead = true;
$verifyError = null;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $reportVerify['fingerprint'], $checksum); } catch (Throwable $e) { $verifyError = $e->getMessage(); }
$wpdb->failAuditCountRead = false;
$assert('failed audit verification read aborts before commit and rolls back all rows', $verifyError === 'recovery_rolled_back:post_audit_verification_read_failed' && $wpdb->rows['platform_audit_events'] === array() && (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'failed' && (string) $wpdb->rows['notification_rule_deliveries'][0]['state'] === 'failed');

$wpdb = fixture114();
$reportVerify = dzn_sms114_report();
$wpdb->auditCountOverride = '2';
$verifyError = null;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $reportVerify['fingerprint'], $checksum); } catch (Throwable $e) { $verifyError = $e->getMessage(); }
$wpdb->auditCountOverride = null;
$assert('wrong audit verification count aborts before commit and rolls back all rows', $verifyError === 'recovery_rolled_back:post_audit_count_verification_failed' && $wpdb->rows['platform_audit_events'] === array() && (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'failed' && (string) $wpdb->rows['booking_request_student_notifications'][0]['last_error_code'] === 'refused_mobile_failed_parameter_validation_114' && (string) $wpdb->rows['notification_rule_deliveries'][0]['state'] === 'failed');

$wpdb = fixture114();
$reportVerify = dzn_sms114_report();
$wpdb->tamperAuditDetail = 'table=booking_request_student_notifications;channel=sms;previous_error=tampered';
$verifyError = null;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $reportVerify['fingerprint'], $checksum); } catch (Throwable $e) { $verifyError = $e->getMessage(); }
$wpdb->tamperAuditDetail = null;
$assert('mismatched audit evidence aborts before commit and rolls back all rows', $verifyError === 'recovery_rolled_back:post_audit_evidence_verification_failed' && $wpdb->rows['platform_audit_events'] === array() && (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'failed' && (string) $wpdb->rows['notification_rule_deliveries'][0]['state'] === 'failed');

$wpdb = fixture114();
$reportVerify = dzn_sms114_report();
$wpdb->tamperAuditDetail = 'table=booking_request_student_notifications;channel=sms;previous_error=' . 'refused_mobile_failed_parameter_validation_114';
$verifyError = null;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $reportVerify['fingerprint'], $checksum); } catch (Throwable $e) { $verifyError = $e->getMessage(); }
$wpdb->tamperAuditDetail = null;
$assert('truncated audit detail retaining only table/channel/error aborts and rolls back', $verifyError === 'recovery_rolled_back:post_audit_evidence_verification_failed' && $wpdb->rows['platform_audit_events'] === array() && (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'failed' && (string) $wpdb->rows['notification_rule_deliveries'][0]['state'] === 'failed');

$wpdb = fixture114();
$reportVerify = dzn_sms114_report();
$wpdb->tamperAuditDetail = 'table=booking_request_student_notifications;channel=sms;previous_error=' . 'refused_mobile_failed_parameter_validation_114_lookalike';
$verifyError = null;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $reportVerify['fingerprint'], $checksum); } catch (Throwable $e) { $verifyError = $e->getMessage(); }
$wpdb->tamperAuditDetail = null;
$assert('lookalike previous-error suffix in audit detail aborts and rolls back', $verifyError === 'recovery_rolled_back:post_audit_evidence_verification_failed' && $wpdb->rows['platform_audit_events'] === array() && (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'failed' && (string) $wpdb->rows['notification_rule_deliveries'][0]['state'] === 'failed');

echo "SMS provider error 114 recovery unit passed\n";
