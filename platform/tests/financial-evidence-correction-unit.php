<?php
/** Pure unit proof for the scoped Q-8 Finance evidence correction workflow. */
final class DznQ8FakeWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public array $evidence = array();
    public array $accounts = array();
    public array $obligations = array();
    public array $mappings = array();
    public array $audit = array();
    public bool $failNextAuditInsert = false;
    public bool $missNextAuditLookup = false;
    public bool $missNextPriorApproval = false;
    private int $nextAuditId = 1;

    public function prepare(string $sql, ...$args): string {
        $i = 0;
        return (string) preg_replace_callback('/%[sd]/', static function (array $m) use (&$i, $args): string {
            $v = $args[$i++] ?? '';
            if ($m[0] === '%d') return (string) (int) $v;
            return "'" . str_replace("'", "\\'", (string) $v) . "'";
        }, $sql);
    }

    private function assertKnownColumns(string $sql): bool {
        // Fail closed like MariaDB if a query names a column that does not exist in the canonical schema.
        if (preg_match('/\bprovider_reference_digest\b/', $sql) === 1) {
            $this->last_error = "Unknown column 'provider_reference_digest' in 'field list'";
            return false;
        }
        return true;
    }

    public function get_row(string $sql) {
        $this->last_error = '';
        if (!$this->assertKnownColumns($sql)) return null;
        if (preg_match('/FROM wp_dzn_commercial_payment_evidence WHERE id=(\d+)/', $sql, $m)) return isset($this->evidence[(int) $m[1]]) ? (object) $this->evidence[(int) $m[1]] : null;
        if (preg_match('/FROM wp_dzn_payment_provider_accounts WHERE id=(\d+)/', $sql, $m)) return isset($this->accounts[(int) $m[1]]) ? (object) $this->accounts[(int) $m[1]] : null;
        if (preg_match('/FROM wp_dzn_commercial_offer_obligations WHERE id=(\d+)/', $sql, $m)) return isset($this->obligations[(int) $m[1]]) ? (object) $this->obligations[(int) $m[1]] : null;
        if (preg_match('/payment_provider_objects WHERE payment_provider_account_id=(\d+) AND canonical_kind=\'([^\']+)\' AND canonical_id=(\d+) AND object_kind=\'([^\']+)\' AND active_slot=1/', $sql, $m)) {
            foreach ($this->mappings as $row) {
                if ((int) $row['payment_provider_account_id'] === (int) $m[1] && $row['canonical_kind'] === $m[2] && (int) $row['canonical_id'] === (int) $m[3] && $row['object_kind'] === $m[4] && (int) ($row['active_slot'] ?? 0) === 1) return (object) $row;
            }
            return null;
        }
        if (preg_match("/payment_provider_objects WHERE payment_provider_account_id=(\d+) AND object_kind='([^']+)' AND object_reference_digest='([0-9a-f]+)' LIMIT 1/", $sql, $m)) {
            foreach ($this->mappings as $row) {
                if ((int) $row['payment_provider_account_id'] === (int) $m[1] && $row['object_kind'] === $m[2] && hash_equals($row['object_reference_digest'], $m[3])) return (object) $row;
            }
            return null;
        }
        if (str_contains($sql, 'dzn_platform_audit_events WHERE idempotency_key=')) {
            if ($this->missNextAuditLookup) { $this->missNextAuditLookup = false; return null; }
            preg_match("/idempotency_key='([^']+)'/", $sql, $m);
            foreach ($this->audit as $row) if ($row['idempotency_key'] === ($m[1] ?? '')) return (object) $row;
            return null;
        }
        if (str_contains($sql, 'dzn_platform_audit_events WHERE id=') && str_contains($sql, 'event_type=')) {
            preg_match('/WHERE id=(\d+) AND event_type=\'([^\']+)\'/', $sql, $m);
            foreach ($this->audit as $row) if ((int) $row['id'] === (int) ($m[1] ?? 0) && $row['event_type'] === ($m[2] ?? '')) return (object) $row;
            return null;
        }
        if (str_contains($sql, "event_type='finance.evidence_correction.mapping_approved'") && str_contains($sql, 'aggregate_id=')) {
            if ($this->missNextPriorApproval) { $this->missNextPriorApproval = false; return null; }
            preg_match('/aggregate_id=(\d+)/', $sql, $m);
            foreach ($this->audit as $row) if ($row['event_type'] === 'finance.evidence_correction.mapping_approved' && (int) $row['aggregate_id'] === (int) ($m[1] ?? 0)) return (object) $row;
            return null;
        }
        if (str_contains($sql, 'dzn_platform_audit_events WHERE id=')) {
            preg_match('/WHERE id=(\d+)/', $sql, $m);
            foreach ($this->audit as $row) if ((int) $row['id'] === (int) ($m[1] ?? 0)) return (object) $row;
            return null;
        }
        return null;
    }

    public function get_results(string $sql) {
        $this->last_error = '';
        if (!$this->assertKnownColumns($sql)) return null;
        if (str_contains($sql, 'commercial_payment_evidence WHERE evidence_kind IN')) return array_map(static fn(array $r) => (object) $r, array_values(array_filter($this->evidence, static fn(array $r) => in_array($r['evidence_kind'], array('refund','chargeback'), true) && in_array($r['processing_state'], array('unmatched','deferred'), true))));
        if (str_contains($sql, "event_type='finance.evidence_correction.mapping_proposed'")) return array_map(static fn(array $r) => (object) $r, array_values(array_filter($this->audit, static fn(array $r) => $r['event_type'] === 'finance.evidence_correction.mapping_proposed' && $r['aggregate_type'] === 'commercial_payment_evidence')));
        return array();
    }

    public function get_var(string $sql) {
        $this->last_error = '';
        if (str_contains($sql, "event_type='finance.evidence_correction.mapping_approved'") && str_contains($sql, 'aggregate_id=')) {
            preg_match('/aggregate_id=(\d+)/', $sql, $m);
            foreach ($this->audit as $row) if ($row['event_type'] === 'finance.evidence_correction.mapping_approved' && (int) $row['aggregate_id'] === (int) ($m[1] ?? 0)) return (int) $row['id'];
            return null;
        }
        return null;
    }

    public function insert(string $table, array $data): int|false {
        $this->last_error = '';
        if (!str_contains($table, 'dzn_platform_audit_events')) return 0;
        if ($this->failNextAuditInsert) { $this->failNextAuditInsert = false; $this->last_error = 'Simulated audit insert failure'; return false; }
        foreach ($this->audit as $row) if ($row['idempotency_key'] === $data['idempotency_key']) { $this->last_error = 'Duplicate entry for key idempotency_key'; return false; }
        $data['id'] = $this->nextAuditId++;
        $this->insert_id = $data['id'];
        $this->audit[] = $data;
        return 1;
    }
}

if (!function_exists('get_current_user_id')) {
    function get_current_user_id(): int { return (int) ($GLOBALS['dzn_q8_user'] ?? 0); }
}
if (!function_exists('current_user_can')) {
    function current_user_can(string $cap): bool { return in_array($cap, (array) ($GLOBALS['dzn_q8_caps'] ?? array()), true); }
}
if (!function_exists('wp_salt')) {
    function wp_salt(string $scheme = 'auth'): string { return 'q8-unit-salt-' . $scheme; }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
}
if (!function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field(string $value): string { return trim(strip_tags($value)); }
}

require_once dirname(__DIR__) . '/src/Core/Application/CommercialIdempotency.php';
require_once dirname(__DIR__) . '/src/Core/Application/PaymentExecution/PaymentExecutionRule.php';
require_once dirname(__DIR__) . '/src/Core/Application/PaymentExecution/PaymentExecutionIdempotency.php';
require_once dirname(__DIR__) . '/src/Core/Application/PaymentExecution/PaymentProviderAccountService.php';
require_once dirname(__DIR__) . '/src/Core/Application/Finance/FinancialEvidenceCorrectionService.php';

use Delnavazan\Platform\Core\Application\Finance\FinancialEvidenceCorrectionService;
use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency;

$fail = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$db = new DznQ8FakeWpdb();
$accountLiveDigest = PaymentExecutionIdempotency::reference('acct_live');
$db->evidence = array(
    501 => array('id' => 501, 'evidence_kind' => 'refund', 'provider_key' => 'stripe', 'provider_mode' => 'live', 'provider_account_digest' => $accountLiveDigest, 'processing_state' => 'unmatched', 'reason_code' => 'unmatched_payment_evidence', 'amount_minor' => 5000, 'currency' => 'AUD', 'provider_occurred_at' => '2026-12-26 01:02:03', 'obligation_id' => null, 'offer_id' => null, 'evidence_reference_digest' => str_repeat('a', 64)),
    502 => array('id' => 502, 'evidence_kind' => 'chargeback', 'provider_key' => 'stripe', 'provider_mode' => 'live', 'provider_account_digest' => $accountLiveDigest, 'processing_state' => 'deferred', 'reason_code' => 'awaiting_settlement', 'amount_minor' => 2500, 'currency' => 'AUD', 'provider_occurred_at' => '2026-12-26 02:03:04', 'obligation_id' => 77, 'offer_id' => 7, 'evidence_reference_digest' => str_repeat('b', 64)),
    503 => array('id' => 503, 'evidence_kind' => 'success', 'provider_key' => 'stripe', 'provider_mode' => 'live', 'provider_account_digest' => $accountLiveDigest, 'processing_state' => 'accepted', 'reason_code' => null, 'amount_minor' => 5000, 'currency' => 'AUD', 'provider_occurred_at' => '2026-12-26 01:00:00', 'obligation_id' => 77, 'offer_id' => 7, 'evidence_reference_digest' => str_repeat('c', 64)),
    504 => array('id' => 504, 'evidence_kind' => 'refund', 'provider_key' => 'stripe', 'provider_mode' => 'live', 'provider_account_digest' => $accountLiveDigest, 'processing_state' => 'unmatched', 'reason_code' => 'unmatched_payment_evidence', 'amount_minor' => 2000, 'currency' => 'AUD', 'provider_occurred_at' => '2026-12-26 03:03:03', 'obligation_id' => null, 'offer_id' => null, 'evidence_reference_digest' => str_repeat('d', 64)),
    505 => array('id' => 505, 'evidence_kind' => 'refund', 'provider_key' => 'stripe', 'provider_mode' => 'live', 'provider_account_digest' => str_repeat('f', 64), 'processing_state' => 'unmatched', 'reason_code' => 'unmatched_payment_evidence', 'amount_minor' => 2000, 'currency' => 'AUD', 'provider_occurred_at' => '2026-12-26 03:03:03', 'obligation_id' => null, 'offer_id' => null, 'evidence_reference_digest' => str_repeat('e', 64)),
    506 => array('id' => 506, 'evidence_kind' => 'refund', 'provider_key' => 'stripe', 'provider_mode' => 'live', 'provider_account_digest' => $accountLiveDigest, 'processing_state' => 'unmatched', 'reason_code' => 'unmatched_payment_evidence', 'amount_minor' => 2000, 'currency' => 'AUD', 'provider_occurred_at' => '2026-12-26 03:03:03', 'obligation_id' => null, 'offer_id' => null, 'evidence_reference_digest' => str_repeat('7', 64)),
);
$db->accounts = array(
    9 => array('id' => 9, 'provider_key' => 'stripe', 'mode' => 'live', 'state' => 'active', 'reference_code' => 'acct_live', 'account_reference_digest' => $accountLiveDigest),
    10 => array('id' => 10, 'provider_key' => 'stripe', 'mode' => 'test', 'state' => 'active', 'reference_code' => 'acct_test', 'account_reference_digest' => PaymentExecutionIdempotency::reference('acct_test')),
    11 => array('id' => 11, 'provider_key' => 'stripe', 'mode' => 'live', 'state' => 'closed', 'reference_code' => 'acct_closed', 'account_reference_digest' => PaymentExecutionIdempotency::reference('acct_closed')),
    12 => array('id' => 12, 'provider_key' => 'stripe', 'mode' => 'live', 'state' => 'suspended', 'reference_code' => 'acct_suspended', 'account_reference_digest' => PaymentExecutionIdempotency::reference('acct_suspended')),
);
$db->obligations = array(77 => array('id' => 77, 'currency' => 'AUD'), 78 => array('id' => 78, 'currency' => 'AUD'), 79 => array('id' => 79, 'currency' => 'USD'), 80 => array('id' => 80, 'currency' => 'AUD'));
$existingDigest = PaymentExecutionIdempotency::reference('ch_existing');
$db->mappings = array(
    array('id' => 3, 'payment_provider_account_id' => 9, 'object_kind' => 'charge', 'object_reference_digest' => $existingDigest, 'canonical_kind' => 'obligation', 'canonical_id' => 77, 'active_slot' => 1),
    array('id' => 4, 'payment_provider_account_id' => 9, 'object_kind' => 'charge', 'object_reference_digest' => PaymentExecutionIdempotency::reference('ch_detached'), 'canonical_kind' => 'obligation', 'canonical_id' => 77, 'active_slot' => null),
    array('id' => 5, 'payment_provider_account_id' => 9, 'object_kind' => 'charge', 'object_reference_digest' => PaymentExecutionIdempotency::reference('ch_canonical_other'), 'canonical_kind' => 'obligation', 'canonical_id' => 78, 'active_slot' => 1),
);
$GLOBALS['wpdb'] = $db;
$GLOBALS['dzn_q8_user'] = 1;
$GLOBALS['dzn_q8_caps'] = array();
$service = new FinancialEvidenceCorrectionService();

$expect = static function (callable $call, string $code) use ($fail): void {
    try { $call(); } catch (Throwable $e) { $fail($e->getMessage() === $code, 'Expected ' . $code . ', got ' . $e->getMessage()); return; }
    throw new RuntimeException('Expected refusal ' . $code);
};

/* Capability gates. */
$expect(fn() => $service->recordTriageNote(array('evidence_id' => 501, 'note' => 'Triage'), 'n0'), 'Unauthorized');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 501, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 77, 'object_reference' => 'ch_123', 'note' => 'Proposal'), 'p0'), 'Unauthorized');
$expect(fn() => $service->listEvidence(), 'Unauthorized');

/* Informational correction: single Finance authority; append-only audit; idempotent/conflict. */
$GLOBALS['dzn_q8_caps'] = array('dzn_view_finance_authority','dzn_manage_refund_reviews');
$beforeEvidence = json_encode($db->evidence);
$note = $service->recordTriageNote(array('evidence_id' => 501, 'category' => 'provider_statement_checked', 'note' => 'Checked provider statement row'), 'note-key-1');
$fail(($note['recorded'] ?? false) === true && ($note['replayed'] ?? true) === false && count($db->audit) === 1, 'Informational triage note must append one audit event');
$fail($db->audit[0]['event_type'] === 'finance.evidence_correction.info' && (int) $db->audit[0]['aggregate_id'] === 501 && (int) $db->audit[0]['actor_id'] === 1, 'Informational note audit must bind evidence and actor');
$noteReplay = $service->recordTriageNote(array('evidence_id' => 501, 'category' => 'provider_statement_checked', 'note' => 'Checked provider statement row'), 'note-key-1');
$fail(($noteReplay['replayed'] ?? false) === true && (int) $noteReplay['event_id'] === (int) $note['event_id'] && count($db->audit) === 1, 'Same-key informational note must replay without another audit row');
$expect(fn() => $service->recordTriageNote(array('evidence_id' => 501, 'category' => 'provider_statement_checked', 'note' => 'Different note'), 'note-key-1'), 'financial_correction_idempotency_conflict');
$db->missNextAuditLookup = true;
$expect(fn() => $service->recordTriageNote(array('evidence_id' => 501, 'category' => 'provider_statement_checked', 'note' => 'Different note race payload'), 'note-key-1'), 'financial_correction_idempotency_conflict');
$fail(count($db->audit) === 1, 'A concurrent same-key insert with a changed note payload must conflict without another audit row');
$expect(fn() => $service->recordTriageNote(array('evidence_id' => 503, 'note' => 'Accepted success not eligible'), 'note-key-2'), 'financial_correction_evidence_not_eligible');
$fail(json_encode($db->evidence) === $beforeEvidence, 'Informational triage note must not mutate evidence, balances or obligations');
$listed = $service->listEvidence();
$fail($listed[0]['evidence_id'] === 501 && ($listed[0]['reference_digest_present'] ?? false) === true && !isset($listed[0]['provider_reference_digest']) && !isset($listed[0]['evidence_reference_digest']), 'Sanitized evidence list must expose only digest presence from the canonical evidence_reference_digest column');
$fail(count($service->listProposals()) === 0, 'No proposals should exist after informational note');

/* Proposal validation and sanitized digest storage (no raw provider object reference). */
$GLOBALS['dzn_q8_caps'] = array('dzn_view_finance_authority','dzn_manage_finance_statements');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 503, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 77, 'object_reference' => 'ch_123', 'note' => 'Proposal'), 'p-ineligible'), 'financial_correction_evidence_not_eligible');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 501, 'provider_account_id' => 10, 'object_kind' => 'charge', 'canonical_id' => 77, 'object_reference' => 'ch_123', 'note' => 'Proposal'), 'p-mode'), 'financial_correction_provider_account_mismatch');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 501, 'provider_account_id' => 11, 'object_kind' => 'charge', 'canonical_id' => 77, 'object_reference' => 'ch_123', 'note' => 'Proposal'), 'p-closed'), 'financial_correction_provider_account_inactive');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 501, 'provider_account_id' => 12, 'object_kind' => 'charge', 'canonical_id' => 77, 'object_reference' => 'ch_123', 'note' => 'Proposal'), 'p-suspended'), 'financial_correction_provider_account_inactive');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 505, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 77, 'object_reference' => 'ch_123', 'note' => 'Proposal'), 'p-binding'), 'financial_correction_provider_account_mismatch');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 502, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 78, 'object_reference' => 'ch_123', 'note' => 'Proposal'), 'p-obligation-mismatch'), 'financial_correction_obligation_mismatch');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 504, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 79, 'object_reference' => 'ch_123', 'note' => 'Proposal'), 'p-currency-mismatch'), 'financial_correction_currency_mismatch');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 501, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 77, 'object_reference' => 'ch_detached', 'note' => 'Proposal'), 'p-detached'), 'financial_correction_mapping_conflict');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 501, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 78, 'object_reference' => 'ch_canonical_new', 'note' => 'Proposal'), 'p-canonical-conflict'), 'financial_correction_mapping_conflict');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 501, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 999, 'object_reference' => 'ch_123', 'note' => 'Proposal'), 'p-obl'), 'financial_correction_obligation_required');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 501, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 77, 'object_reference' => 'ch_existing', 'note' => 'Proposal'), 'p-exists'), 'financial_correction_mapping_exists');
$expect(fn() => $service->proposeMapping(array('evidence_id' => 501, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 78, 'object_reference' => 'ch_existing', 'note' => 'Proposal'), 'p-conflict'), 'financial_correction_mapping_conflict');
$db->mappings = array_values(array_filter($db->mappings, static fn(array $row): bool => (int) $row['id'] !== 3));
$proposal = $service->proposeMapping(array('evidence_id' => 501, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 77, 'object_reference' => 'ch_123', 'note' => 'Provider statement row 5'), 'proposal-key-1');
$fail(($proposal['state'] ?? '') === 'pending' && (int) $proposal['proposed_by'] === 1 && (int) $proposal['proposal_id'] > 0, 'Mapping proposal must remain pending with proposer traceability');
$proposalEvent = $db->audit[count($db->audit) - 1];
$fail(!str_contains((string) $proposalEvent['safe_detail'], 'ch_123'), 'Raw provider object reference must never be stored in proposal audit');
$fail(str_contains((string) $proposalEvent['safe_detail'], PaymentExecutionIdempotency::reference('ch_123')), 'Proposal audit must store the provider reference digest');
$proposalReplay = $service->proposeMapping(array('evidence_id' => 501, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 77, 'object_reference' => 'ch_123', 'note' => 'Provider statement row 5'), 'proposal-key-1');
$fail(($proposalReplay['replayed'] ?? false) === true && (int) $proposalReplay['proposal_id'] === (int) $proposal['proposal_id'] && count($db->audit) === 2, 'Same-key proposal must replay without another audit row');
$fail(count($service->listProposals()) === 1 && $service->listProposals()[0]['state'] === 'pending' && !isset($service->listProposals()[0]['object_reference']), 'Pending proposal list must be sanitized and pending');

/* Secondary independent authorisation + explicit reference re-entry + existing authority reuse. */
$GLOBALS['dzn_q8_caps'] = array('dzn_manage_refund_reviews', 'dzn_manage_finance_statements', 'dzn_manage_payment_providers', 'dzn_manage_finance_policies');
$expect(fn() => $service->approveMapping((int) $proposal['proposal_id'], array('object_reference' => 'ch_123', 'note' => 'Approved reviewed'), 'approve-own'), 'financial_correction_secondary_authorisation_required');
$GLOBALS['dzn_q8_user'] = 2;
$GLOBALS['dzn_q8_caps'] = array('dzn_manage_payment_providers');
$expect(fn() => $service->approveMapping((int) $proposal['proposal_id'], array('object_reference' => 'ch_123', 'note' => 'Approved reviewed'), 'approve-nofin'), 'Unauthorized');
$GLOBALS['dzn_q8_caps'] = array('dzn_view_finance_authority','dzn_manage_payment_providers','dzn_manage_refund_reviews');
$expect(fn() => $service->approveMapping((int) $proposal['proposal_id'], array('object_reference' => 'ch_other', 'note' => 'Approved reviewed'), 'approve-wrong'), 'financial_correction_reference_mismatch');
$linkCalls = 0;
$serviceApprover = new FinancialEvidenceCorrectionService(static function (array $input, string $key) use (&$linkCalls, $db): array {
    $linkCalls++;
    if ($input['object_reference'] !== 'ch_123' || $input['provider_account_id'] !== 9 || $input['object_kind'] !== 'charge' || $input['canonical_kind'] !== 'obligation' || $input['canonical_id'] !== 77) throw new RuntimeException('bad_link_input');
    if ($key !== 'financial-correction-approval-' . 2) throw new RuntimeException('bad_link_key');
    $db->mappings[] = array('id' => 88, 'payment_provider_account_id' => 9, 'object_kind' => 'charge', 'object_reference_digest' => PaymentExecutionIdempotency::reference('ch_123'), 'canonical_kind' => 'obligation', 'canonical_id' => 77, 'active_slot' => 1);
    return array('provider_object_id' => 88, 'state' => 'linked', 'created' => true);
});
$approved = $serviceApprover->approveMapping((int) $proposal['proposal_id'], array('object_reference' => 'ch_123', 'note' => 'Approved reviewed provider statement'), 'approve-key-1');
$fail(($approved['state'] ?? '') === 'approved' && (int) $approved['provider_object_id'] === 88 && $linkCalls === 1, 'Secondary authorised approval must execute existing mapping authority once');
$approvalEvent = $db->audit[count($db->audit) - 1];
$fail($approvalEvent['event_type'] === 'finance.evidence_correction.mapping_approved' && (int) $approvalEvent['actor_id'] === 2 && !str_contains((string) $approvalEvent['safe_detail'], 'ch_123'), 'Approval audit must record approver 2 and no raw provider reference');
$approvedReplay = $serviceApprover->approveMapping((int) $proposal['proposal_id'], array('object_reference' => 'ch_123', 'note' => 'Approved reviewed provider statement'), 'approve-key-1');
$fail(($approvedReplay['replayed'] ?? false) === true && $linkCalls === 1 && count($db->audit) === 3, 'Same-key approval replay must not invoke mapping authority twice');
$secondKey = $serviceApprover->approveMapping((int) $proposal['proposal_id'], array('object_reference' => 'ch_123', 'note' => 'Another approval note'), 'approve-key-2');
$fail(($secondKey['replayed'] ?? false) === true && $linkCalls === 1 && count($db->audit) === 3, 'Already-approved proposal with a new key must replay without another mapping/audit');
$fail($service->listProposals()[0]['state'] === 'approved' && (int) $service->listProposals()[0]['approved_by'] === 2, 'Approved proposal list must show state and approver');
$GLOBALS['dzn_q8_user'] = 1;
$proposalReplayApproved = $service->proposeMapping(array('evidence_id' => 501, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 77, 'object_reference' => 'ch_123', 'note' => 'Provider statement row 5'), 'proposal-key-1');
$fail(($proposalReplayApproved['state'] ?? '') === 'approved' && (int) ($proposalReplayApproved['approved_by'] ?? 0) === 2, 'Proposal replay after approval must report the approved state and approver');

/* Approval audit failure after link is recoverable even if the link hook already reconciled evidence. */
$GLOBALS['dzn_q8_user'] = 1;
$GLOBALS['dzn_q8_caps'] = array('dzn_view_finance_authority','dzn_manage_refund_reviews');
$recoverProposal = $service->proposeMapping(array('evidence_id' => 506, 'provider_account_id' => 9, 'object_kind' => 'charge', 'canonical_id' => 80, 'object_reference' => 'ch_recover', 'note' => 'Recoverable approval proposal'), 'proposal-recover-key');
$recoverProposalId = (int) $recoverProposal['proposal_id'];
$recoverLinkCalls = 0;
$recoverApprover = new FinancialEvidenceCorrectionService(static function (array $input, string $key) use (&$recoverLinkCalls, $db, $recoverProposalId): array {
    $recoverLinkCalls++;
    if ($key !== 'financial-correction-approval-' . $recoverProposalId) throw new RuntimeException('bad_recovery_link_key');
    $db->mappings[] = array('id' => 99, 'payment_provider_account_id' => 9, 'object_kind' => 'charge', 'object_reference_digest' => PaymentExecutionIdempotency::reference('ch_recover'), 'canonical_kind' => 'obligation', 'canonical_id' => 80, 'active_slot' => 1);
    return array('provider_object_id' => 99, 'state' => 'linked', 'created' => true);
});
$GLOBALS['dzn_q8_user'] = 2;
$GLOBALS['dzn_q8_caps'] = array('dzn_view_finance_authority','dzn_manage_payment_providers','dzn_manage_refund_reviews');
$db->failNextAuditInsert = true;
$expect(fn() => $recoverApprover->approveMapping($recoverProposalId, array('object_reference' => 'ch_recover', 'note' => 'Recover approval'), 'approve-recover-1'), 'financial_correction_approval_audit_pending');
$fail($recoverLinkCalls === 1, 'The first approval attempt must create the mapping once before the audit failure');
$db->evidence[506]['processing_state'] = 'accepted';
$recoveredApproval = $recoverApprover->approveMapping($recoverProposalId, array('object_reference' => 'ch_recover', 'note' => 'Recover approval'), 'approve-recover-2');
$fail(($recoveredApproval['state'] ?? '') === 'approved' && (int) $recoveredApproval['provider_object_id'] === 99 && $recoverLinkCalls === 1, 'Approval retry must recover the existing matching mapping and write only the missing approval audit');
$recoverApprovals = array_values(array_filter($db->audit, static fn(array $row): bool => $row['event_type'] === 'finance.evidence_correction.mapping_approved' && (int) $row['aggregate_id'] === $recoverProposalId));
$fail(count($recoverApprovals) === 1 && (int) $recoverApprovals[0]['actor_id'] === 2, 'Approval recovery must persist exactly one approval audit bound to the approver');

/* Simulated concurrent second approver that missed the committed approval row must not duplicate it. */
$GLOBALS['dzn_q8_user'] = 3;
$db->missNextPriorApproval = true;
$expect(fn() => $recoverApprover->approveMapping($recoverProposalId, array('object_reference' => 'ch_recover', 'note' => 'Concurrent second approval'), 'approve-recover-race'), 'financial_correction_idempotency_conflict');
$recoverApprovalsAfterRace = array_values(array_filter($db->audit, static fn(array $row): bool => $row['event_type'] === 'finance.evidence_correction.mapping_approved' && (int) $row['aggregate_id'] === $recoverProposalId));
$fail(count($recoverApprovalsAfterRace) === 1 && $recoverLinkCalls === 1, 'Concurrent approval race must leave one deterministic approval audit and one mapping call');

echo "Financial evidence correction unit passed\n";
