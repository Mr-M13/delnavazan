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

final class Fake114Wpdb {
    public string $prefix = 'wp_';
    public array $rows = array('booking_allocation_notifications' => array(), 'booking_request_student_notifications' => array(), 'notification_rule_deliveries' => array(), 'notification_rule_attempts' => array());
    public array $audit = array();
    public int $insert_id = 0;
    public ?array $failUpdate = null;
    public ?array $mutateOnGetRow = null;
    private ?array $snapshot = null;
    public function query(string $sql) {
        if (trim($sql) === 'START TRANSACTION') { $this->snapshot = array($this->rows, $this->audit, $this->insert_id); return 1; }
        if (trim($sql) === 'COMMIT') { $this->snapshot = null; return 1; }
        if (trim($sql) === 'ROLLBACK') {
            if ($this->snapshot !== null) { [$this->rows, $this->audit, $this->insert_id] = $this->snapshot; $this->snapshot = null; }
            return 1;
        }
        return 1;
    }
    public function prepare(string $sql, ...$args): string {
        $i = 0;
        return (string) preg_replace_callback('/%[sd]/', function (array $m) use ($args, &$i): string {
            $v = $args[$i++] ?? '';
            return $m[0] === '%d' ? (string) (int) $v : "'" . addslashes((string) $v) . "'";
        }, $sql);
    }
    private function tableFromSql(string $sql): string {
        foreach (array_keys($this->rows) as $table) if (str_contains($sql, $table)) return $table;
        if (str_contains($sql, 'platform_audit_events')) return 'platform_audit_events';
        return '';
    }
    public function get_results(string $sql, $output = null): array {
        $table = $this->tableFromSql($sql);
        $out = array();
        foreach ($this->rows[$table] ?? array() as $row) {
            $state = (string) ($row['state'] ?? '');
            $error = (string) ($row['last_error_code'] ?? '');
            if ($table === 'booking_allocation_notifications') {
                if (!in_array($state, array('failed', 'retryable'), true)) continue;
                if (!($error === '' || str_starts_with($error, 'sms_'))) continue;
            } elseif ($table === 'booking_request_student_notifications') {
                if (!in_array($state, array('failed', 'retryable'), true)) continue;
                if (!(str_starts_with($error, 'mobile_') || str_starts_with($error, 'sms_') || $error === 'send_refused')) continue;
            } elseif ($table === 'notification_rule_deliveries') {
                if ($state !== 'failed') continue;
                if (!(str_contains($error, 'sms') || str_contains($error, 'parameter') || in_array($error, array('channel_failed', 'retry_exhausted', 'send_refused'), true))) continue;
            }
            $out[] = $row;
        }
        usort($out, static fn(array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
        return $out;
    }
    private function auditKey(string $sql): string {
        return preg_match("/idempotency_key='([^']*)'/", $sql, $m) ? stripslashes($m[1]) : '';
    }
    public function get_var(string $sql) {
        if (str_contains($sql, 'platform_audit_events')) {
            $key = $this->auditKey($sql);
            $matches = array_values(array_filter($this->audit, static fn(array $a): bool => $a['idempotency_key'] === $key));
            if (str_contains($sql, 'COUNT(*)')) return (string) count(array_filter($matches, static fn(array $a): bool => !str_contains($sql, "event_type='sms_provider_error_114.recovery_requeued'") || $a['event_type'] === 'sms_provider_error_114.recovery_requeued'));
            if (str_contains($sql, 'SELECT safe_detail')) return $matches ? $matches[0]['safe_detail'] : '';
            return $matches ? (string) $matches[0]['id'] : '';
        }
        if (preg_match('/SELECT COALESCE\(MAX\(attempt_sequence\),0\) FROM \S+ WHERE delivery_id=(\d+)/', $sql, $m)) {
            $table = $this->tableFromSql($sql);
            $max = 0;
            foreach ($this->rows[$table] ?? array() as $row) if ((int) $row['delivery_id'] === (int) $m[1]) $max = max($max, (int) $row['attempt_sequence']);
            return (string) $max;
        }
        if (preg_match('/SELECT outcome_code FROM \S+ WHERE delivery_id=(\d+)/', $sql, $m)) {
            $best = null;
            foreach ($this->rows['notification_rule_attempts'] ?? array() as $row) {
                if ((int) $row['delivery_id'] !== (int) $m[1]) continue;
                if (str_contains($sql, "channel='sms'") && (string) ($row['channel'] ?? '') !== 'sms') continue;
                if (str_contains($sql, 'outcome_code LIKE') && !(str_contains((string) ($row['outcome_code'] ?? ''), 'parameter_validation') && str_contains((string) ($row['outcome_code'] ?? ''), '114'))) continue;
                if ($best === null || (int) $row['attempt_sequence'] > (int) $best['attempt_sequence']) $best = $row;
            }
            return $best === null ? '' : (string) ($best['outcome_code'] ?? '');
        }
        if (preg_match('/SELECT state FROM \S+ WHERE id=(\d+)/', $sql, $m)) {
            $table = $this->tableFromSql($sql);
            foreach ($this->rows[$table] as $row) if ((int) $row['id'] === (int) $m[1]) return (string) $row['state'];
        }
        return '';
    }
    public function get_row(string $sql, $output = null) {
        if (!preg_match('/FROM \S+ WHERE id=(\d+) FOR UPDATE/', $sql, $m)) return null;
        $table = $this->tableFromSql($sql);
        foreach ($this->rows[$table] as $i => $row) {
            if ((int) $row['id'] !== (int) $m[1]) continue;
            if ($this->mutateOnGetRow !== null && str_contains($table, $this->mutateOnGetRow['table']) && (int) $row['id'] === (int) $this->mutateOnGetRow['id']) {
                if (isset($this->mutateOnGetRow['set']) && is_array($this->mutateOnGetRow['set'])) {
                    $this->rows[$table][$i] = array_merge($row, $this->mutateOnGetRow['set']);
                } else {
                    $this->rows[$table][$i]['state'] = 'queued';
                }
                $row = $this->rows[$table][$i];
            }
            return $row;
        }
        return null;
    }
    public function insert(string $table, array $data): int {
        if (!str_contains($table, 'platform_audit_events')) return 0;
        $data['id'] = count($this->audit) + 1;
        $this->audit[] = $data;
        $this->insert_id = (int) $data['id'];
        return 1;
    }
    public function update(string $table, array $data, array $where): int {
        if ($this->failUpdate !== null && str_contains($table, $this->failUpdate['table']) && (int) ($where['id'] ?? 0) === (int) $this->failUpdate['id']) return 0;
        foreach ($this->rows as $name => $rows) {
            if (!str_contains($table, $name)) continue;
            foreach ($rows as $i => $row) {
                if ((int) $row['id'] !== (int) ($where['id'] ?? 0)) continue;
                if (isset($where['state']) && (string) $row['state'] !== (string) $where['state']) return 0;
                $this->rows[$name][$i] = array_merge($row, $data);
                return 1;
            }
        }
        return 0;
    }
}

function fixture114(): Fake114Wpdb {
    $db = new Fake114Wpdb();
    // Expiry fixtures are relative to the current instant so the test does not become time-dependent.
    $recent = gmdate('Y-m-d H:i:s', time() - 3600);
    $future = gmdate('Y-m-d H:i:s', time() + 86400);
    $past = gmdate('Y-m-d H:i:s', time() - 604800);
    $db->rows['booking_allocation_notifications'][] = array('id'=>1,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'sms_send_refused','reference_id'=>10,'updated_at'=>$recent);
    $db->rows['booking_request_student_notifications'][] = array('id'=>2,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'mobile_failed_parameter_validation_114','notification_kind'=>'term_payment_teacher','updated_at'=>$recent);
    $db->rows['booking_request_student_notifications'][] = array('id'=>3,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'mobile_send_refused','notification_kind'=>'requested_teacher','updated_at'=>$recent);
    $db->rows['booking_request_student_notifications'][] = array('id'=>8,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'mobile_unknown_sms','notification_kind'=>'term_payment_teacher','updated_at'=>$recent);
    $db->rows['booking_request_student_notifications'][] = array('id'=>9,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'mobile_send_refused','notification_kind'=>'term_payment_teacher','updated_at'=>$recent);
    $db->rows['notification_rule_deliveries'][] = array('id'=>4,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'retry_exhausted','event_key'=>'lesson.reminder.student','expires_at'=>null,'updated_at'=>$recent);
    $db->rows['notification_rule_deliveries'][] = array('id'=>5,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'channel_failed','event_key'=>'post_intro.invitation.student','expires_at'=>$future,'updated_at'=>$recent);
    $db->rows['notification_rule_deliveries'][] = array('id'=>6,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'send_refused','event_key'=>'booking.new.teacher','expires_at'=>null,'updated_at'=>$recent);
    $db->rows['notification_rule_deliveries'][] = array('id'=>7,'state'=>'failed','attempt_count'=>3,'last_error_code'=>'retry_exhausted','event_key'=>'lesson.reminder.student','expires_at'=>$past,'updated_at'=>$recent);
    $db->rows['notification_rule_attempts'][] = array('id'=>1,'delivery_id'=>4,'attempt_sequence'=>1,'channel'=>'sms','state'=>'failed','outcome_code'=>'parameter_validation_114');
    $db->rows['notification_rule_attempts'][] = array('id'=>2,'delivery_id'=>5,'attempt_sequence'=>1,'channel'=>'email','state'=>'failed','outcome_code'=>'send_refused');
    return $db;
}

require_once dirname(__DIR__, 2) . '/deployment/qa/sms-provider-error-114-recovery.php';
$assert = static function (string $name, bool $ok): void { if (!$ok) throw new RuntimeException('SMS 114 recovery unit failed: ' . $name); };
$checksum = str_repeat('a', 64);

$wpdb = fixture114();
$report = dzn_sms114_report();
$assert('report is read-only and fingerprinted', $report['ok'] && $report['mutation_performed'] === false && preg_match('/^[0-9a-f]{64}$/', $report['fingerprint']) === 1);
$assert('report finds all candidate rows including legacy rule failures and ambiguity candidates', $report['counts']['candidates'] === 9);
$assert('only rows with positive 114 refusal evidence are recoverable', $report['counts']['relevant'] === 2);
$byKey = array();
foreach ($report['sms_provider_error_114_candidates'] as $candidate) $byKey[$candidate['table'] . ':' . $candidate['id']] = $candidate;
$assert('allocation booking rows are obsolete and skipped', $byKey['booking_allocation_notifications:1']['relevant'] === false && $byKey['booking_allocation_notifications:1']['decision'] === 'booking_request_obsolete_do_not_resend');
$assert('historical booking notification is skipped', $byKey['booking_request_student_notifications:3']['decision'] === 'historical_or_obsolete_booking_notification_do_not_resend');
$assert('term payment notification with genuine 114 evidence is relevant', $byKey['booking_request_student_notifications:2']['relevant'] === true);
$assert('ambiguous mobile unknown term-payment row is blocked', $byKey['booking_request_student_notifications:8']['relevant'] === false && $byKey['booking_request_student_notifications:8']['decision'] === 'ambiguous_handoff_do_not_requeue');
$assert('generic non-114 term-payment row lacks positive 114 evidence', $byKey['booking_request_student_notifications:9']['relevant'] === false && $byKey['booking_request_student_notifications:9']['decision'] === 'insufficient_114_refusal_evidence');
$assert('rule delivery with null expiry and genuine 114 attempt is relevant', $byKey['notification_rule_deliveries:4']['relevant'] === true && $byKey['notification_rule_deliveries:4']['decision'] === 'open_operational_rule_delivery');
$assert('rule delivery without 114 attempt evidence is skipped', $byKey['notification_rule_deliveries:5']['relevant'] === false && $byKey['notification_rule_deliveries:5']['decision'] === 'insufficient_114_refusal_evidence');
$assert('excluded arrival/absence rule events are skipped', $byKey['notification_rule_deliveries:6']['relevant'] === false);
$assert('expired rule delivery is skipped', $byKey['notification_rule_deliveries:7']['relevant'] === false);

$threw = false;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', str_repeat('b', 64), $checksum); } catch (Throwable $e) { $threw = $e->getMessage() === 'fingerprint_mismatch'; }
$assert('fingerprint mismatch refuses recovery', $threw);

$recovered = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report['fingerprint'], $checksum);
$assert('relevant 114-evidenced rows requeued transactionally', $recovered['ok'] && $recovered['mutation_performed'] && count($recovered['requeued']) === 2);
$assert('post verification is computed', $recovered['post_verification']['duplicate_prevented'] === true && $recovered['post_verification']['original_failure_preserved_in_audit'] === true && $recovered['post_verification']['verified_requeued'] === 2);
$assert('audit preserves actual previous errors without hardcoding', count($wpdb->audit) === 2);
$details = implode("\n", array_column($wpdb->audit, 'safe_detail'));
$assert('audit records sanitised previous failure', str_contains($details, 'previous_error=retry_exhausted') && str_contains($details, 'previous_error=mobile_failed_parameter_validation_114') && str_contains($details, 'incident=sms_provider_error_114') && !str_contains($details, 'provider_error=114'));
$assert('requeued rows carry safe status', (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'retryable' && (string) $wpdb->rows['notification_rule_deliveries'][0]['state'] === 'queued');
$ruleDelivery = null;
foreach ($wpdb->rows['notification_rule_deliveries'] as $row) if ((int) $row['id'] === 4) $ruleDelivery = $row;
$attemptSequences = array_values(array_map(static fn(array $row): int => (int) $row['attempt_sequence'], array_filter($wpdb->rows['notification_rule_attempts'], static fn(array $row): bool => (int) $row['delivery_id'] === 4)));
sort($attemptSequences);
$assert('rule recovery never resets attempt_count below existing attempts', is_array($ruleDelivery) && (int) $ruleDelivery['attempt_count'] === 3);
$assert('rule recovery preserves existing attempt rows and next sequence is unique', $attemptSequences === array(1) && !in_array((int) $ruleDelivery['attempt_count'] + 1, $attemptSequences, true));

$wpdb = fixture114();
$report2 = dzn_sms114_report();
$key = hash('sha256', 'sms114-recovery:booking_request_student_notifications:2:' . $report2['fingerprint'] . ':' . $checksum);
$wpdb->audit[] = array('id'=>1,'idempotency_key'=>$key,'event_type'=>'sms_provider_error_114.recovery_requeued','safe_detail'=>'table=booking_request_student_notifications;previous_error=mobile_send_refused');
$duplicate = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report2['fingerprint'], $checksum);
$assert('duplicate requeue is refused', count(array_filter($duplicate['skipped'], static fn(array $r): bool => $r['decision'] === 'already_requeued_duplicate_prevented')) === 1 && count($duplicate['requeued']) === 1);

$wpdb = fixture114();
$report3 = dzn_sms114_report();
$wpdb->failUpdate = array('table'=>'notification_rule_deliveries','id'=>4);
$threw = false;
try { dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report3['fingerprint'], $checksum); } catch (Throwable $e) { $threw = str_starts_with($e->getMessage(), 'recovery_rolled_back:'); }
$assert('affected-row mismatch rolls back entire batch', $threw && $wpdb->audit === array() && (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'failed' && (string) $wpdb->rows['notification_rule_deliveries'][0]['state'] === 'failed');

$wpdb = fixture114();
$report4 = dzn_sms114_report();
$wpdb->mutateOnGetRow = array('table'=>'notification_rule_deliveries','id'=>4);
$changed = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report4['fingerprint'], $checksum);
$assert('state changed after report is skipped safely', count($changed['requeued']) === 1 && count(array_filter($changed['skipped'], static fn(array $r): bool => $r['decision'] === 'state_changed_since_report')) === 1);

$wpdb = fixture114();
$report5 = dzn_sms114_report();
$wpdb->mutateOnGetRow = array('table'=>'booking_request_student_notifications','id'=>2,'set'=>array('last_error_code'=>'mobile_unknown_sms'));
$lockedAmbiguous = dzn_sms114_recover('RECOVER_SMS_ERROR_114', 'token', $report5['fingerprint'], $checksum);
$blockedRow = array_values(array_filter($lockedAmbiguous['skipped'], static fn(array $r): bool => $r['table'] === 'booking_request_student_notifications' && $r['id'] === 2));
$assert('locked revalidation blocks a row that became mobile_unknown_sms', count($lockedAmbiguous['requeued']) === 1 && count($blockedRow) === 1 && $blockedRow[0]['decision'] === 'ambiguous_handoff_blocked');
$assert('locked ambiguity block leaves the row failed and unknown', (string) $wpdb->rows['booking_request_student_notifications'][0]['state'] === 'failed' && (string) $wpdb->rows['booking_request_student_notifications'][0]['last_error_code'] === 'mobile_unknown_sms');

echo "SMS provider error 114 recovery unit passed\n";
