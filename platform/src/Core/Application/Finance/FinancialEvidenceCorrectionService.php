<?php
namespace Delnavazan\Platform\Core\Application\Finance;

use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency;
use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionRule;
use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentProviderObjectService;

/**
 * Scoped ORP corrective Finance workflow for unmatched/deferred provider financial evidence
 * (Administrator decision A-16.4 / Q-8 Option A with safeguards).
 *
 * Purely informational triage notes require one Finance authority. Any explicit provider-object
 * mapping that could alter refundable balances, entitlements or obligations requires a secondary
 * independent authorised actor distinct from the proposer. No provider money movement occurs here:
 * approvals reuse the existing provider-object mapping authority (which may trigger the existing
 * deterministic reconciliation seam); this service never calls Stripe/refund/charge APIs. Evidence
 * shown to operators is sanitized, raw provider references are never persisted (digest only), and
 * all actions are append-only audited in the shared audit table with idempotent request keys.
 */
final class FinancialEvidenceCorrectionService {
    public const VIEW_CAPABILITY = 'dzn_view_finance_authority';
    public const MANAGER_CAPABILITY = 'dzn_manage_refund_reviews';
    public const STATEMENT_CAPABILITY = 'dzn_manage_finance_statements';
    public const APPROVER_CAPABILITY = 'dzn_manage_payment_providers';
    private const EVENT_NOTE = 'finance.evidence_correction.info';
    private const EVENT_PROPOSED = 'finance.evidence_correction.mapping_proposed';
    private const EVENT_APPROVED = 'finance.evidence_correction.mapping_approved';
    private const NOTE_CATEGORIES = array('provider_statement_checked', 'triaged', 'escalated_to_administrator', 'awaiting_provider_evidence');
    private const OBJECT_KINDS = array('charge', 'intent');

    /** @var callable|null */
    private $linker;

    public function __construct(?callable $linker = null) {
        $this->linker = $linker;
    }

    /** @return array<int,string> */
    public static function noteCategories(): array {
        return self::NOTE_CATEGORIES;
    }

    public static function canInitiate(): bool {
        return self::canAny(array(self::MANAGER_CAPABILITY, self::STATEMENT_CAPABILITY));
    }

    public static function canApprove(): bool {
        return self::canAny(array(self::APPROVER_CAPABILITY))
            && self::canAny(array(self::MANAGER_CAPABILITY, self::STATEMENT_CAPABILITY, 'dzn_manage_finance_policies'));
    }

    /** @return list<array<string,mixed>> */
    public function listEvidence(int $limit = 50): array {
        self::requireCapability(self::VIEW_CAPABILITY);
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $limit = max(1, min(100, $limit));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id,evidence_kind,provider_key,processing_state,reason_code,amount_minor,currency,provider_occurred_at,obligation_id,offer_id,provider_reference_digest FROM {$p}commercial_payment_evidence WHERE evidence_kind IN ('refund','chargeback') AND processing_state IN ('unmatched','deferred') ORDER BY id DESC LIMIT %d",
            $limit
        ));
        $this->assertReadOk();
        $out = array();
        foreach ((array) $rows as $row) {
            $out[] = array(
                'evidence_id' => (int) $row->id,
                'evidence_kind' => (string) $row->evidence_kind,
                'provider_key' => (string) $row->provider_key,
                'processing_state' => (string) $row->processing_state,
                'reason_code' => $row->reason_code === null ? null : (string) $row->reason_code,
                'amount_minor' => $row->amount_minor === null ? null : (int) $row->amount_minor,
                'currency' => $row->currency === null ? null : (string) $row->currency,
                'provider_occurred_at' => $row->provider_occurred_at === null ? null : (string) $row->provider_occurred_at,
                'obligation_id' => $row->obligation_id === null ? null : (int) $row->obligation_id,
                'offer_id' => $row->offer_id === null ? null : (int) $row->offer_id,
                'reference_digest_present' => trim((string) ($row->provider_reference_digest ?? '')) !== '',
            );
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public function listProposals(int $limit = 50): array {
        self::requireCapability(self::VIEW_CAPABILITY);
        global $wpdb;
        $table = $wpdb->prefix . 'dzn_platform_audit_events';
        $limit = max(1, min(100, $limit));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id,aggregate_id,actor_id,safe_detail,occurred_at FROM {$table} WHERE event_type=%s AND aggregate_type='commercial_payment_evidence' ORDER BY id DESC LIMIT %d",
            self::EVENT_PROPOSED,
            $limit
        ));
        $this->assertReadOk();
        $out = array();
        foreach ((array) $rows as $row) {
            $detail = json_decode((string) $row->safe_detail, true);
            if (!is_array($detail)) continue;
            $approved = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE event_type=%s AND aggregate_type='financial_evidence_correction' AND aggregate_id=%d LIMIT 1",
                self::EVENT_APPROVED,
                (int) $row->id
            ));
            $approvedDetail = $approved ? $wpdb->get_row($wpdb->prepare("SELECT safe_detail,actor_id,occurred_at FROM {$table} WHERE id=%d LIMIT 1", (int) $approved)) : null;
            $out[] = array(
                'proposal_id' => (int) $row->id,
                'evidence_id' => (int) $row->aggregate_id,
                'proposed_by' => (int) $row->actor_id,
                'proposed_at' => (string) $row->occurred_at,
                'provider_account_id' => (int) ($detail['provider_account_id'] ?? 0),
                'object_kind' => (string) ($detail['object_kind'] ?? ''),
                'canonical_kind' => (string) ($detail['canonical_kind'] ?? ''),
                'canonical_id' => (int) ($detail['canonical_id'] ?? 0),
                'object_reference_digest' => (string) ($detail['object_reference_digest'] ?? ''),
                'note' => (string) ($detail['note'] ?? ''),
                'state' => $approved ? 'approved' : 'pending',
                'approved_by' => $approvedDetail ? (int) $approvedDetail->actor_id : null,
                'approved_at' => $approvedDetail ? (string) $approvedDetail->occurred_at : null,
            );
        }
        return $out;
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function recordTriageNote(array $input, string $rawKey): array {
        self::requireCapabilityAny(array(self::MANAGER_CAPABILITY, self::STATEMENT_CAPABILITY));
        $actor = self::actor();
        $evidenceId = self::positiveInt($input['evidence_id'] ?? null);
        $category = (string) ($input['category'] ?? 'triaged');
        if (!in_array($category, self::NOTE_CATEGORIES, true)) throw new \InvalidArgumentException('financial_correction_category_invalid');
        $note = self::note($input['note'] ?? '');
        $digest = self::commandKey('note', $rawKey);
        $identity = array('evidence_id' => $evidenceId, 'category' => $category, 'note' => $note);
        $existing = $this->auditByKey($digest);
        if ($existing !== null) return $this->replayNote($existing, $identity);
        $evidence = $this->eligibleEvidence($evidenceId);
        $id = $this->insertAudit(array(
            'aggregate_type' => 'commercial_payment_evidence',
            'aggregate_id' => $evidenceId,
            'event_type' => self::EVENT_NOTE,
            'actor_type' => 'user',
            'actor_id' => $actor,
            'reason_code' => 'financial_evidence_triage',
            'safe_detail' => self::json(array_merge($identity, array('evidence_kind' => (string) $evidence->evidence_kind, 'processing_state' => (string) $evidence->processing_state))),
            'idempotency_key' => $digest,
            'occurred_at' => gmdate('Y-m-d H:i:s'),
        ));
        return array('recorded' => true, 'event_id' => $id, 'evidence_id' => $evidenceId, 'category' => $category, 'replayed' => false);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function proposeMapping(array $input, string $rawKey): array {
        self::requireCapabilityAny(array(self::MANAGER_CAPABILITY, self::STATEMENT_CAPABILITY));
        $actor = self::actor();
        $evidenceId = self::positiveInt($input['evidence_id'] ?? null);
        $accountId = self::positiveInt($input['provider_account_id'] ?? null);
        $objectKind = (string) ($input['object_kind'] ?? '');
        if (!in_array($objectKind, self::OBJECT_KINDS, true)) throw new \InvalidArgumentException('financial_correction_object_kind_invalid');
        $canonicalKind = 'obligation';
        $canonicalId = self::positiveInt($input['canonical_id'] ?? null);
        $reference = self::providerReference($input['object_reference'] ?? '');
        $referenceDigest = PaymentExecutionIdempotency::reference($reference);
        $note = self::note($input['note'] ?? '');
        $digest = self::commandKey('propose', $rawKey);
        $identity = array(
            'evidence_id' => $evidenceId, 'provider_account_id' => $accountId, 'object_kind' => $objectKind,
            'canonical_kind' => $canonicalKind, 'canonical_id' => $canonicalId,
            'object_reference_digest' => $referenceDigest, 'note' => $note,
        );
        $existing = $this->auditByKey($digest);
        if ($existing !== null) return $this->replayProposal($existing, $identity);
        $evidence = $this->eligibleEvidence($evidenceId);
        $account = $this->providerAccount($accountId);
        if ((string) $account->provider_key !== (string) $evidence->provider_key) throw new \InvalidArgumentException('financial_correction_provider_account_mismatch');
        if (isset($account->mode) && isset($evidence->provider_mode) && (string) $evidence->provider_mode !== '' && (string) $evidence->provider_mode !== 'unknown' && (string) $account->mode !== (string) $evidence->provider_mode) throw new \InvalidArgumentException('financial_correction_provider_account_mismatch');
        if (isset($account->state) && (string) $account->state === 'closed') throw new \InvalidArgumentException('financial_correction_provider_account_inactive');
        $this->requireObligation($canonicalId);
        $active = $this->activeMapping($accountId, $objectKind, $referenceDigest);
        if ($active !== null) {
            if ((string) $active->canonical_kind === $canonicalKind && (int) $active->canonical_id === $canonicalId) throw new \RuntimeException('financial_correction_mapping_exists');
            throw new \RuntimeException('financial_correction_mapping_conflict');
        }
        $id = $this->insertAudit(array(
            'aggregate_type' => 'commercial_payment_evidence',
            'aggregate_id' => $evidenceId,
            'event_type' => self::EVENT_PROPOSED,
            'actor_type' => 'user',
            'actor_id' => $actor,
            'reason_code' => 'financial_evidence_mapping_proposed',
            'safe_detail' => self::json($identity),
            'idempotency_key' => $digest,
            'occurred_at' => gmdate('Y-m-d H:i:s'),
        ));
        return array(
            'proposal_id' => $id, 'state' => 'pending', 'evidence_id' => $evidenceId,
            'provider_account_id' => $accountId, 'object_kind' => $objectKind,
            'canonical_kind' => $canonicalKind, 'canonical_id' => $canonicalId,
            'object_reference_digest' => $referenceDigest, 'proposed_by' => $actor, 'replayed' => false,
        );
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function approveMapping(int $proposalId, array $input, string $rawKey): array {
        self::requireApproverAuthority();
        $actor = self::actor();
        $proposalId = self::positiveInt($proposalId);
        $table = self::auditTable();
        global $wpdb;
        $proposal = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id=%d AND event_type=%s AND aggregate_type='commercial_payment_evidence' LIMIT 1",
            $proposalId,
            self::EVENT_PROPOSED
        ));
        $this->assertReadOk();
        if (!$proposal) throw new \InvalidArgumentException('financial_correction_proposal_not_found');
        $detail = json_decode((string) $proposal->safe_detail, true);
        if (!is_array($detail)) throw new \RuntimeException('financial_correction_proposal_invalid');
        if ((int) $proposal->actor_id === $actor) throw new \RuntimeException('financial_correction_secondary_authorisation_required');
        $digest = self::commandKey('approve:' . $proposalId, $rawKey);
        $existing = $this->auditByKey($digest);
        if ($existing !== null) return $this->replayApproval($existing, $proposalId, (int) $proposal->actor_id);
        $priorApproval = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE event_type=%s AND aggregate_type='financial_evidence_correction' AND aggregate_id=%d ORDER BY id ASC LIMIT 1",
            self::EVENT_APPROVED,
            $proposalId
        ));
        if ($priorApproval) {
            $priorDetail = json_decode((string) $priorApproval->safe_detail, true);
            return array(
                'proposal_id' => $proposalId, 'state' => 'approved', 'evidence_id' => (int) $proposal->aggregate_id,
                'provider_object_id' => (int) ($priorDetail['provider_object_id'] ?? 0),
                'proposed_by' => (int) $proposal->actor_id, 'approved_by' => (int) $priorApproval->actor_id, 'replayed' => true,
            );
        }
        $reference = self::providerReference($input['object_reference'] ?? '');
        if (!hash_equals((string) ($detail['object_reference_digest'] ?? ''), PaymentExecutionIdempotency::reference($reference))) {
            throw new \InvalidArgumentException('financial_correction_reference_mismatch');
        }
        $approvalNote = self::note($input['note'] ?? '');
        $evidence = $this->eligibleEvidence((int) $proposal->aggregate_id);
        $account = $this->providerAccount((int) ($detail['provider_account_id'] ?? 0));
        if ((string) $account->provider_key !== (string) $evidence->provider_key) throw new \InvalidArgumentException('financial_correction_provider_account_mismatch');
        if (isset($account->mode) && isset($evidence->provider_mode) && (string) $evidence->provider_mode !== '' && (string) $evidence->provider_mode !== 'unknown' && (string) $account->mode !== (string) $evidence->provider_mode) throw new \InvalidArgumentException('financial_correction_provider_account_mismatch');
        if (isset($account->state) && (string) $account->state === 'closed') throw new \InvalidArgumentException('financial_correction_provider_account_inactive');
        $canonicalKind = (string) ($detail['canonical_kind'] ?? '');
        $canonicalId = (int) ($detail['canonical_id'] ?? 0);
        if ($canonicalKind !== 'obligation' || $canonicalId < 1) throw new \RuntimeException('financial_correction_proposal_invalid');
        $this->requireObligation($canonicalId);
        $objectKind = (string) ($detail['object_kind'] ?? '');
        if (!in_array($objectKind, self::OBJECT_KINDS, true)) throw new \RuntimeException('financial_correction_proposal_invalid');
        $linkInput = array(
            'provider_account_id' => (int) $account->id,
            'object_kind' => $objectKind,
            'canonical_kind' => $canonicalKind,
            'canonical_id' => $canonicalId,
            'object_reference' => $reference,
        );
        $linkKey = 'financial-correction-approval-' . $proposalId;
        try {
            $linked = $this->linkProviderObject($linkInput, $linkKey);
        } catch (\Throwable $e) {
            $existingMapping = $this->activeMapping((int) $account->id, $objectKind, (string) $detail['object_reference_digest']);
            if ($existingMapping !== null && (string) $existingMapping->canonical_kind === $canonicalKind && (int) $existingMapping->canonical_id === $canonicalId) {
                $linked = array('provider_object_id' => (int) $existingMapping->id, 'state' => 'linked', 'created' => false);
            } elseif ($e instanceof \InvalidArgumentException || $e instanceof \RuntimeException) {
                $message = (string) $e->getMessage();
                if (in_array($message, array('payment_provider_account_required', 'payment_provider_account_inactive', 'payment_provider_object_canonical_conflict', 'payment_provider_object_conflict'), true)) {
                    throw new \RuntimeException($message);
                }
                throw new \RuntimeException('financial_correction_mapping_failed');
            } else {
                throw new \RuntimeException('financial_correction_mapping_failed');
            }
        }
        $providerObjectId = (int) ($linked['provider_object_id'] ?? 0);
        if ($providerObjectId < 1) throw new \RuntimeException('financial_correction_mapping_failed');
        $approvalDetail = array(
            'proposal_id' => $proposalId,
            'evidence_id' => (int) $proposal->aggregate_id,
            'provider_object_id' => $providerObjectId,
            'proposed_by' => (int) $proposal->actor_id,
            'approved_by' => $actor,
            'approval_note' => $approvalNote,
            'object_reference_digest' => (string) $detail['object_reference_digest'],
        );
        $eventId = $this->insertAudit(array(
            'aggregate_type' => 'financial_evidence_correction',
            'aggregate_id' => $proposalId,
            'event_type' => self::EVENT_APPROVED,
            'actor_type' => 'user',
            'actor_id' => $actor,
            'reason_code' => 'financial_evidence_mapping_approved',
            'safe_detail' => self::json($approvalDetail),
            'idempotency_key' => $digest,
            'occurred_at' => gmdate('Y-m-d H:i:s'),
        ));
        return array(
            'proposal_id' => $proposalId, 'state' => 'approved', 'evidence_id' => (int) $proposal->aggregate_id,
            'provider_object_id' => $providerObjectId, 'proposed_by' => (int) $proposal->actor_id,
            'approved_by' => $actor, 'approval_event_id' => $eventId, 'replayed' => false,
        );
    }

    /** @return array<string,mixed> */
    private function eligibleEvidence(int $evidenceId): object {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id,evidence_kind,provider_key,provider_mode,processing_state,reason_code,amount_minor,currency,provider_occurred_at,obligation_id,offer_id,provider_reference_digest FROM {$p}commercial_payment_evidence WHERE id=%d LIMIT 1",
            $evidenceId
        ));
        $this->assertReadOk();
        if (!$row) throw new \InvalidArgumentException('financial_correction_evidence_not_found');
        if (!in_array((string) $row->evidence_kind, array('refund', 'chargeback'), true)
            || !in_array((string) $row->processing_state, array('unmatched', 'deferred'), true)) {
            throw new \RuntimeException('financial_correction_evidence_not_eligible');
        }
        return $row;
    }

    private function providerAccount(int $accountId): object {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $row = $wpdb->get_row($wpdb->prepare("SELECT id,provider_key,mode,state FROM {$p}payment_provider_accounts WHERE id=%d LIMIT 1", $accountId));
        $this->assertReadOk();
        if (!$row) throw new \InvalidArgumentException('financial_correction_provider_account_required');
        return $row;
    }

    private function requireObligation(int $obligationId): void {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $found = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$p}commercial_offer_obligations WHERE id=%d LIMIT 1", $obligationId));
        $this->assertReadOk();
        if (!$found) throw new \InvalidArgumentException('financial_correction_obligation_required');
    }

    private function activeMapping(int $accountId, string $objectKind, string $referenceDigest): ?object {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$p}payment_provider_objects WHERE payment_provider_account_id=%d AND object_kind=%s AND object_reference_digest=%s AND active_slot=1 LIMIT 1",
            $accountId,
            $objectKind,
            $referenceDigest
        ));
        $this->assertReadOk();
        return $row ?: null;
    }

    /** @return array<string,mixed> */
    private function linkProviderObject(array $input, string $key): array {
        if (is_callable($this->linker)) return (array) call_user_func($this->linker, $input, $key);
        return (new PaymentProviderObjectService())->link($input, $key);
    }

    /** @return array<string,mixed>|null */
    private function auditByKey(string $digest): ?object {
        global $wpdb;
        $table = self::auditTable();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE idempotency_key=%s LIMIT 1", $digest));
        $this->assertReadOk();
        return $row ?: null;
    }

    /** @param array<string,mixed> $row */
    private function insertAudit(array $row): int {
        global $wpdb;
        $table = self::auditTable();
        if ($wpdb->insert($table, $row) === false) {
            $existing = $this->auditByKey((string) $row['idempotency_key']);
            if (!$existing) throw new \RuntimeException('financial_correction_audit_failed');
            return (int) $existing->id;
        }
        return (int) $wpdb->insert_id;
    }

    /** @param array<string,mixed> $identity @return array<string,mixed> */
    private function replayNote(object $existing, array $identity): array {
        $detail = json_decode((string) $existing->safe_detail, true);
        if ((string) $existing->event_type !== self::EVENT_NOTE
            || !is_array($detail)
            || (int) $existing->aggregate_id !== (int) $identity['evidence_id']
            || (string) ($detail['category'] ?? '') !== (string) $identity['category']
            || (string) ($detail['note'] ?? '') !== (string) $identity['note']) {
            throw new \RuntimeException('financial_correction_idempotency_conflict');
        }
        return array('recorded' => true, 'event_id' => (int) $existing->id, 'evidence_id' => (int) $identity['evidence_id'], 'category' => (string) $identity['category'], 'replayed' => true);
    }

    /** @param array<string,mixed> $identity @return array<string,mixed> */
    private function replayProposal(object $existing, array $identity): array {
        $detail = json_decode((string) $existing->safe_detail, true);
        if ((string) $existing->event_type !== self::EVENT_PROPOSED || !is_array($detail)
            || (int) $existing->aggregate_id !== (int) $identity['evidence_id']
            || (int) ($detail['provider_account_id'] ?? 0) !== (int) $identity['provider_account_id']
            || (string) ($detail['object_kind'] ?? '') !== (string) $identity['object_kind']
            || (string) ($detail['canonical_kind'] ?? '') !== (string) $identity['canonical_kind']
            || (int) ($detail['canonical_id'] ?? 0) !== (int) $identity['canonical_id']
            || !hash_equals((string) ($detail['object_reference_digest'] ?? ''), (string) $identity['object_reference_digest'])
            || (string) ($detail['note'] ?? '') !== (string) $identity['note']) {
            throw new \RuntimeException('financial_correction_idempotency_conflict');
        }
        return array(
            'proposal_id' => (int) $existing->id, 'state' => 'pending', 'evidence_id' => (int) $identity['evidence_id'],
            'provider_account_id' => (int) $identity['provider_account_id'], 'object_kind' => (string) $identity['object_kind'],
            'canonical_kind' => (string) $identity['canonical_kind'], 'canonical_id' => (int) $identity['canonical_id'],
            'object_reference_digest' => (string) $identity['object_reference_digest'], 'proposed_by' => (int) $existing->actor_id, 'replayed' => true,
        );
    }

    /** @return array<string,mixed> */
    private function replayApproval(object $existing, int $proposalId, int $proposedBy): array {
        $detail = json_decode((string) $existing->safe_detail, true);
        if ((string) $existing->event_type !== self::EVENT_APPROVED
            || (string) $existing->aggregate_type !== 'financial_evidence_correction'
            || (int) $existing->aggregate_id !== $proposalId
            || !is_array($detail)) {
            throw new \RuntimeException('financial_correction_idempotency_conflict');
        }
        return array(
            'proposal_id' => $proposalId, 'state' => 'approved', 'evidence_id' => (int) ($detail['evidence_id'] ?? 0),
            'provider_object_id' => (int) ($detail['provider_object_id'] ?? 0),
            'proposed_by' => $proposedBy, 'approved_by' => (int) $existing->actor_id, 'replayed' => true,
        );
    }

    private static function auditTable(): string {
        global $wpdb;
        return $wpdb->prefix . 'dzn_platform_audit_events';
    }

    private static function assertReadOk(): void {
        global $wpdb;
        if ((string) ($wpdb->last_error ?? '') !== '') throw new \RuntimeException('financial_correction_read_failed');
    }

    private static function actor(): int {
        $actor = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        return $actor;
    }

    private static function canAny(array $capabilities): bool {
        if (!function_exists('current_user_can')) return false;
        foreach ($capabilities as $capability) if (current_user_can($capability)) return true;
        return false;
    }

    private static function requireCapability(string $capability): void {
        if (!self::canAny(array($capability))) throw new \RuntimeException('Unauthorized');
    }

    private static function requireCapabilityAny(array $capabilities): void {
        if (!self::canAny($capabilities)) throw new \RuntimeException('Unauthorized');
    }

    private static function requireApproverAuthority(): void {
        if (!self::canApprove()) throw new \RuntimeException('Unauthorized');
    }

    private static function positiveInt(mixed $value): int {
        if (is_int($value) && $value > 0) return $value;
        if (is_string($value) && preg_match('/^\d{1,15}$/D', trim($value)) === 1 && (int) trim($value) > 0) return (int) trim($value);
        throw new \InvalidArgumentException('financial_correction_required_identifier');
    }

    private static function note(mixed $value): string {
        $text = trim((string) $value);
        if (function_exists('sanitize_textarea_field')) $text = trim((string) sanitize_textarea_field($text));
        if ($text === '' || strlen($text) < 3 || strlen($text) > 500) throw new \InvalidArgumentException('financial_correction_note_required');
        return $text;
    }

    private static function providerReference(mixed $value): string {
        $reference = trim((string) $value);
        if (preg_match('/^[A-Za-z0-9_.:-]{3,191}$/D', $reference) !== 1) throw new \InvalidArgumentException('financial_correction_provider_reference_invalid');
        return $reference;
    }

    private static function commandKey(string $scope, string $rawKey): string {
        $raw = trim($rawKey);
        if ($raw === '') throw new \InvalidArgumentException('financial_correction_command_key_required');
        $salt = function_exists('wp_salt') ? (string) wp_salt('dzn_financial_correction') : 'dzn-financial-correction';
        return hash_hmac('sha256', 'financial-evidence-correction|' . $scope . '|' . $raw, $salt);
    }

    private static function json(array $value): string {
        $encoded = function_exists('wp_json_encode') ? wp_json_encode($value, JSON_UNESCAPED_SLASHES) : json_encode($value, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) throw new \RuntimeException('financial_correction_persistence_failed');
        return $encoded;
    }
}
