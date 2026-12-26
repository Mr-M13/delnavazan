<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

use Delnavazan\Platform\Core\Application\Finance\RefundEvidencePolicy;

/**
 * Persistence boundary for provider-neutral commercial payment evidence.
 *
 * Evidence rows are immutable and deduplicated by provider reference; a payment fact and an
 * obligation settlement are appended once and never rewritten. No provider SDK, provider object,
 * raw provider payload or provider-specific column exists here: the provider is only a source of
 * evidence, and canonical acceptance stays with the commercial purchase authority.
 */
final class CommercialPaymentRepository {
    private string $p;
    public function __construct(){global $wpdb;$this->p=$wpdb->prefix.'dzn_';}
    public function begin():void{global $wpdb;if($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')===false||$wpdb->query('START TRANSACTION')===false)throw new \RuntimeException('Transaction start failed');}
    public function commit():void{global $wpdb;if($wpdb->query('COMMIT')===false)throw new \RuntimeException('Transaction commit failed');}
    public function rollback():void{global $wpdb;$wpdb->query('ROLLBACK');}

    public function evidence(int $evidenceId,bool $lock=false):?object{return $this->one("SELECT * FROM {$this->p}commercial_payment_evidence WHERE id=%d".($lock?' FOR UPDATE':''),$evidenceId);}
    public function evidenceByProviderReference(string $providerKey,string $referenceDigest,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}commercial_payment_evidence WHERE provider_key=%s AND evidence_reference_digest=%s".($lock?' FOR UPDATE':''),$providerKey,$referenceDigest);
    }
    /** Correct the attribution of an unmatched provider fact without changing its provider facts. */
    public function updateEvidenceAttribution(int $evidenceId,array $changes):void{
        global $wpdb;
        if($wpdb->update($this->p.'commercial_payment_evidence',$changes,array('id'=>$evidenceId))===false)throw new \RuntimeException('Payment evidence attribution persistence failed');
    }
    public function evidenceForPurchase(int $purchaseId):array{
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}commercial_payment_evidence WHERE purchase_id=%d ORDER BY id",$purchaseId))?:array();
    }
    public function insertEvidence(array $data):int{return $this->insert('commercial_payment_evidence',$data,'Payment evidence persistence failed');}
    /**
     * Accepted refunds already counted against one obligation.
     *
     * Only accepted refund evidence participates, so rejected over-refund facts stay visible in the
     * ledger without ever reducing the refundable total.
     */
    public function acceptedRefundTotalForObligation(int $obligationId): int {
        return $this->exposureSum(
            "SELECT COALESCE(SUM(amount_minor),0) FROM {$this->p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund' AND processing_state='accepted'",
            $obligationId
        );
    }
    /**
     * Accepted chargebacks already counted against one obligation.
     *
     * A reversed or pending dispute is not accepted and is excluded; only an authoritative accepted
     * chargeback reduces the remaining refundable captured amount.
     */
    public function acceptedChargebackTotalForObligation(int $obligationId): int {
        return $this->exposureSum(
            "SELECT COALESCE(SUM(amount_minor),0) FROM {$this->p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='chargeback' AND processing_state='accepted' AND reason_code IN ('".RefundEvidencePolicy::CHARGEBACK_ACCEPTED_REASON."','".RefundEvidencePolicy::OVER_CHARGEBACK_REASON."')",
            $obligationId
        );
    }
    /** Pre-lifecycle accepted chargeback rows whose authoritative state is unresolved (legacy snapshots). */
    public function legacyChargebackTotalForObligation(int $obligationId): int {
        return $this->exposureSum(
            "SELECT COALESCE(SUM(amount_minor),0) FROM {$this->p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='chargeback' AND processing_state='accepted' AND (reason_code IS NULL OR reason_code='')",
            $obligationId
        );
    }
    /** Pre-lifecycle accepted chargeback rows with no authoritative lifecycle marker. */
    public function legacyAcceptedChargebackEvidence(int $afterId = 0, int $limit = 500): array {
        global $wpdb;
        $afterId=max(0,$afterId);$limit=max(1,min(2000,$limit));
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_payment_evidence WHERE id>%d AND evidence_kind='chargeback' AND processing_state='accepted' AND (reason_code IS NULL OR reason_code='') ORDER BY id ASC LIMIT %d",
            $afterId,$limit
        ))?:array();
    }
    /** Bounded page of obligations with retained deferred financial evidence (maintenance sweep). */
    public function deferredFinancialObligationIds(int $afterId = 0, int $limit = 25): array {
        global $wpdb;
        $afterId=max(0,$afterId);$limit=max(1,min(200,$limit));
        return array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT DISTINCT obligation_id FROM {$this->p}commercial_payment_evidence WHERE obligation_id>%d AND obligation_id IS NOT NULL AND evidence_kind IN ('refund','chargeback') AND processing_state='deferred' ORDER BY obligation_id ASC LIMIT %d",$afterId,$limit)));
    }
    /** Verified refund/chargeback evidence retained against an obligation while settlement was absent. */
    public function deferredFinancialEvidenceForObligation(int $obligationId, int $limit = 100): array {
        global $wpdb;
        $limit=max(1,min(500,$limit));
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind IN ('refund','chargeback') AND processing_state='deferred' ORDER BY id ASC LIMIT %d",
            $obligationId,$limit
        ))?:array();
    }
    /** Verified but unmapped refund/chargeback evidence retained for deterministic re-evaluation. */
    public function unmatchedFinancialEvidence(int $afterId = 0, int $limit = 100): array {
        global $wpdb;
        $afterId=max(0,$afterId);$limit=max(1,min(2000,$limit));
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}commercial_payment_evidence WHERE id>%d AND evidence_kind IN ('refund','chargeback') AND processing_state='unmatched' AND offer_id IS NULL ORDER BY id ASC LIMIT %d",$afterId,$limit))?:array();
    }
    /**
     * Bounded unmatched candidates that name one active provider-object mapping of this exact
     * obligation (or one of its collection intents). Recovery is scoped to the obligation instead
     * of scanning the whole unmatched backlog on every settlement or mapping callback.
     */
    public function unmatchedFinancialEvidenceForObligation(int $obligationId, int $limit = 100): array {
        global $wpdb;
        $limit=max(1,min(500,$limit));
        return $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT e.* FROM {$this->p}commercial_payment_evidence e
             INNER JOIN {$this->p}commercial_exceptions x ON x.evidence_id=e.id AND x.reason_code='unmatched_payment_evidence'
             INNER JOIN {$this->p}payment_provider_objects o ON o.state='linked' AND o.active_slot=1
               AND ((o.canonical_kind='obligation' AND o.canonical_id=%d)
                 OR (o.canonical_kind='collection_intent' AND o.canonical_id IN (SELECT id FROM {$this->p}collection_intents WHERE obligation_id=%d)))
             WHERE e.processing_state='unmatched' AND e.offer_id IS NULL AND e.evidence_kind IN ('refund','chargeback')
               AND x.safe_detail IS NOT NULL
               AND INSTR(x.safe_detail,CONCAT('\"',o.object_reference_digest,'\"'))>0
             ORDER BY e.id ASC LIMIT %d",
            $obligationId,$obligationId,$limit
        ))?:array();
    }
    /** Durable reversal command for one provider event (including reversal-before-loss with no evidence row). */
    public function reversalCommandForEvent(int $eventId): ?object {
        global $wpdb;
        if ($eventId < 1) return null;
        $digest=\Delnavazan\Platform\Core\Application\CommercialIdempotency::key('dzn_phase_2a2t_chargeback_reversal:'.$eventId);
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_commands WHERE command_key_digest=%s AND operation='apply_chargeback_reversal' LIMIT 1",
            $digest
        ));
    }
    /** Delivery link command for one verified provider event uid. */
    public function eventLinkForEventUid(string $eventUid): ?object {
        global $wpdb;
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $eventUid) !== 1) return null;
        $linkDigest=\Delnavazan\Platform\Core\Application\CommercialIdempotency::key('dzn_financial_event_link:'.$eventUid);
        $row=$wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_commands WHERE command_key_digest=%s AND operation='record_event_evidence_link' LIMIT 1",
            $linkDigest
        ));
        return $row?:null;
    }
    /** Evidence linked to one verified provider event through its link command or retained metadata. */
    public function evidenceIdForEventUid(string $eventUid): ?int {
        $link=$this->eventLinkForEventUid($eventUid);
        if($link!==null&&$link->result_id!==null&&(int)$link->result_id>0)return(int)$link->result_id;
        global $wpdb;
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $eventUid) !== 1) return null;
        $needle = '"event_uid":"' . $eventUid . '"';
        $id = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT evidence_id FROM {$this->p}commercial_exceptions WHERE evidence_id IS NOT NULL AND INSTR(safe_detail,%s)>0 ORDER BY id DESC LIMIT 1",
            $needle
        ));
        return $id > 0 ? $id : null;
    }

    public function factForEvidence(int $evidenceId,bool $lock=false):?object{return $this->one("SELECT * FROM {$this->p}commercial_payment_facts WHERE evidence_id=%d".($lock?' FOR UPDATE':''),$evidenceId);}
    public function factsForPurchase(int $purchaseId):array{
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}commercial_payment_facts WHERE purchase_id=%d ORDER BY id",$purchaseId))?:array();
    }
    public function insertFact(array $data):int{return $this->insert('commercial_payment_facts',$data,'Payment fact persistence failed');}

    public function settlementByUid(string $uid,bool $lock=false):?object{return $this->one("SELECT * FROM {$this->p}commercial_obligation_settlements WHERE uid=%s".($lock?' FOR UPDATE':''),$uid);}
    public function settlementForObligation(int $obligationId,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}commercial_obligation_settlements WHERE obligation_id=%d".($lock?' FOR UPDATE':''),$obligationId);
    }
    public function settlementsForOffer(int $offerId,bool $lock=false):array{
        global $wpdb;$suffix=$lock?' FOR UPDATE':'';
        return $wpdb->get_results($wpdb->prepare("SELECT s.* FROM {$this->p}commercial_obligation_settlements s INNER JOIN {$this->p}commercial_offer_obligations o ON o.id=s.obligation_id WHERE o.offer_id=%d ORDER BY o.obligation_sequence{$suffix}",$offerId))?:array();
    }
    public function insertSettlement(array $data):int{return $this->insert('commercial_obligation_settlements',$data,'Obligation settlement persistence failed');}
    /** Read-only readiness evidence: accepted settlements attributed to one provider account digest. */
    public function acceptedSettlementCountForProviderAccount(string $providerKey,string $accountDigest):int{
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->p}commercial_obligation_settlements s INNER JOIN {$this->p}commercial_payment_evidence e ON e.id=s.evidence_id WHERE e.provider_key=%s AND e.processing_state='accepted' AND e.provider_account_digest=%s",
            $providerKey,$accountDigest
        ));
    }

    /**
     * Recent provider evidence attributed to one account digest, for operator diagnostics.
     *
     * Only controlled processing state, evidence kind, amount/currency and instants are returned. No
     * provider reference, payload, account credential or student identity is exposed.
     */
    public function recentEvidenceForProviderAccount(string $providerKey,string $accountDigest,int $limit=10):array{
        global $wpdb;$limit=max(1,min(25,$limit));
        return $wpdb->get_results($wpdb->prepare(
            "SELECT id,provider_key,evidence_kind,amount_minor,currency,processing_state,reason_code,provider_occurred_at,ingested_at FROM {$this->p}commercial_payment_evidence WHERE provider_key=%s AND provider_account_digest=%s ORDER BY id DESC LIMIT %d",
            $providerKey,$accountDigest,$limit
        ))?:array();
    }

    public function duplicate(\Throwable $e):?string{
        if(!preg_match("/Duplicate entry .* for key ['`](?:[^'`.]+\\.)?([^'`]+)['`]/i",$e->getMessage(),$m))return null;
        $key=strtolower((string)$m[1]);
        return in_array($key,array('uid','reference_code','provider_reference','evidence_id','obligation_id'),true)?$key:null;
    }

    /**
     * Read one accepted-exposure aggregate fail-closed.
     *
     * A failed SELECT (false/null/error) must never look like zero accepted refunds or chargebacks:
     * callers evaluate settlement ceilings and manual-refund limits under locks and would otherwise
     * overstate the remaining refundable balance and accept over-exposure evidence.
     */
    private function exposureSum(string $sql,int $obligationId):int{
        global $wpdb;
        $wpdb->last_error='';
        $value=$wpdb->get_var($wpdb->prepare($sql,$obligationId));
        if((string)($wpdb->last_error??'')!==''||$value===null||$value===false||!is_numeric($value)){
            throw new \RuntimeException('financial_exposure_read_failed');
        }
        return (int)$value;
    }
    private function one(string $sql,...$args):?object{global $wpdb;return $wpdb->get_row($wpdb->prepare($sql,...$args));}
    private function insert(string $table,array $data,string $message):int{
        global $wpdb;
        $old=$wpdb->suppress_errors(true);
        $ok=$wpdb->insert($this->p.$table,$data);
        $error=$wpdb->last_error;
        $wpdb->suppress_errors($old);
        if($ok===false)throw new \RuntimeException($message.': '.$error);
        return (int)$wpdb->insert_id;
    }
}
