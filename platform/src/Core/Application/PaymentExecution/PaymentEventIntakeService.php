<?php
namespace Delnavazan\Platform\Core\Application\PaymentExecution;

use Delnavazan\Platform\Core\Application\{CollectionIntentService,CommercialExceptionService,CommercialIdempotency,CommercialPaymentService,RefundReviewService,RenewalCycleService};
use Delnavazan\Platform\Core\Application\Finance\Intro\IntroPaymentService;
use Delnavazan\Platform\Core\Application\PaymentProvenance;
use Delnavazan\Platform\Core\Infrastructure\Repository\{CheckoutSessionRepository,CommercialCapacityRepository,CommercialPaymentRepository,PaymentExecutionRepository,PaymentProviderRepository,PaymentSecretRepository};
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Provider-event intake: durable receipt, verification, event identity, translation and decision
 * (contract §9, §10).
 *
 * The webhook is the first externally supplied, unauthenticated request path that can reach commercial
 * authority, so it can never change commercial truth directly: it may only produce provider-neutral
 * evidence that the existing R1 acceptance boundary re-validates. A verified event is translated only
 * inside the bounded worker principal of §9.7, and the adapter writes no commercial row.
 */
final class PaymentEventIntakeService {
    private const CAPABILITY='dzn_ingest_payment_provider_events';
    private const VIEW_CAPABILITY='dzn_view_payment_execution_authority';
    /** How often a delivery that cannot own a claim re-reads the decision the owner is publishing. */
    private const CLAIM_WAIT_INTERVAL_MICROSECONDS=25000;
    /**
     * [C10-2] The claim this worker currently owns, while it is inside one decision operation. Every R1/R2
     * work unit proves and renews this claim's bounded window before it runs — and, from inside the unit's
     * own transaction, before every statement the unit executes — so an expired or replaced generation
     * stops *before* the next statement instead of discovering the loss only when it appends the decision.
     * Cleared when the operation ends, on every path including a thrown exception.
     */
    private ?array $ownedDecisionClaim=null;
    /** [C11-1] The statement-boundary listener that fences the R1/R2 work unit in progress. */
    private ?\Closure $decisionUnitFence=null;
    /** [C11-1] The work unit in progress, for the controlled closed-window reason. */
    private string $decisionUnitName='';
    /** [C11-1] Re-entrancy depth: the fence's own proof statement is never fenced by itself. */
    private int $decisionUnitFenceDepth=0;
    /** [C11-1] Whether the unit's own transaction is open on this connection right now. */
    private bool $decisionUnitInTransaction=false;
    /** [C11-1] The fence sees each statement exactly as it is about to run. */
    private const DECISION_UNIT_FENCE_PRIORITY=PHP_INT_MAX;
    /** [C11-1] The bounded window one work unit may run inside, in the `gmdate` shape the claim uses. */
    private const DECISION_WINDOW_CLOSED_REASON='decision_claim_window_closed';
    /** The controlled HTTP status of each refusal reason: nothing distinguishes provider from account. */
    private const HTTP_STATUS=array(
        'signature_verified'=>200,'signature_invalid'=>400,'signature_outside_tolerance'=>400,
        'webhook_secret_unconfigured'=>503,'unsupported_signature_scheme'=>400,
        'webhook_account_unresolved'=>404,'provider_account_inactive'=>404,'unsupported_payment_provider'=>404,
        'method_not_allowed'=>405,'https_required'=>400,'unsupported_content_type'=>400,
        'payload_too_large'=>413,'empty_payload'=>400,'unexpected_request_shape'=>400,
    );

    public function __construct(
        private ?PaymentProviderRepository $repository=null,
        private ?PaymentProviderAccountService $accounts=null,
        private ?PaymentExecutionRepository $execution=null,
        private ?CommercialPaymentService $payments=null,
        private ?CommercialExceptionService $exceptions=null,
        private ?PaymentExecutionWorkerContext $worker=null,
        private ?CheckoutSessionRepository $checkoutSessions=null
    ){
        $this->repository??=new PaymentProviderRepository();
        $this->accounts??=new PaymentProviderAccountService();
        $this->execution??=new PaymentExecutionRepository();
        $this->payments??=new CommercialPaymentService();
        $this->exceptions??=new CommercialExceptionService();
        $this->worker??=new PaymentExecutionWorkerContext();
        $this->checkoutSessions??=new CheckoutSessionRepository();
    }

    public static function statusFor(string $reason):int{
        return self::HTTP_STATUS[$reason]??200;
    }

    /**
     * Receive one inbound provider request.
     *
     * A delivery is receipted only once it is attributable: a supported provider, a resolved account and
     * a signature header must all be present. A precheck refusal decided before parsing is receipted
     * against that resolved account so the exact raw bytes stay durable. A non-`POST` delivery, an
     * unsupported provider, an unresolved account or a request with no signature header writes nothing;
     * the HTTP-level requirements of §9.2 arrive as a controlled `precheck_refusal` reason.
     */
    public function receive(string $providerKey,?string $accountSelector,string $rawBody,array $headers,array $meta=array()):array{
        $now=(string)($meta['received_at']??PaymentExecutionSupport::now());
        $source=(string)($meta['source']??'');
        $signature=$this->signatureHeader($headers);
        $selector=trim((string)$accountSelector);
        $precheck=isset($meta['precheck_refusal'])?(string)$meta['precheck_refusal']:null;
        $providerKey=strtolower(trim($providerKey));
        // [H1-1] A receipt is audit evidence of a delivery that could be attributed and verified, never a
        // row for every byte a scanner sends. A method refusal, an unsupported provider, an unresolved
        // account or a request with no signature header is answered without writing anything, so
        // unauthenticated traffic can never grow the evidence tables.
        if($precheck==='method_not_allowed')return $this->outcome($precheck);
        if(PaymentExecutionRule::provider($providerKey)===null)return $this->outcome('unsupported_payment_provider');
        if($selector==='')return $this->outcome('webhook_account_unresolved');
        $account=$this->accounts->resolveByReferenceCode($selector);
        if(!$account)return $this->outcome('webhook_account_unresolved');
        if($signature===null||trim($signature)==='')return $this->outcome('signature_invalid');
        if($precheck!==null){
            $this->recordReceipt($providerKey,(int)$account->id,$selector,$rawBody,$signature,'refused',$precheck,'',$source,$now);
            return $this->outcome($precheck);
        }
        if((string)$account->state!=='active'){
            $this->recordReceipt($providerKey,(int)$account->id,$selector,$rawBody,$signature,'refused','provider_account_inactive','',$source,$now);
            return $this->outcome('provider_account_inactive');
        }
        $keyVersion=$this->activeSigningKeyVersion((string)$account->provider_key,(int)$account->id,(string)$account->mode);
        $context=new ProviderVerificationContext((string)$account->provider_key,(int)$account->id,(string)$account->mode,$keyVersion);
        $translator=PaymentProviderRegistry::translator((string)$account->provider_key);
        $verdict=$translator->verify($rawBody,$headers,$context);
        $state=$verdict->isVerified()?'verified':'refused';
        $reason=$verdict->isVerified()?null:$verdict->reason();
        $receiptId=$this->recordReceipt((string)$account->provider_key,(int)$account->id,$selector,$rawBody,$signature,$state,$reason,$verdict->keyVersion(),$source,$now);
        if(!$verdict->isVerified())return array('status'=>self::statusFor($verdict->reason()),'verification_state'=>'refused','reason_code'=>$verdict->reason(),'receipt_id'=>$receiptId);
        $envelopes=$translator->translate($rawBody,$headers,$context,$now);
        $results=array();
        foreach($envelopes as $envelope)$results[]=$this->recordVerifiedEvent($receiptId,$account,$envelope,$now);
        return array('status'=>200,'verification_state'=>'verified','reason_code'=>'signature_verified','receipt_id'=>$receiptId,'events'=>$results);
    }

    /**
     * The explicit, idempotent drain for an event whose decision is still owed (contract §9.7).
     *
     * A received event has no durable raw payload by design, so a drain completes it from a
     * **re-delivered** body: the body is verified against the recorded account's single active signing
     * secret against the exact bytes supplied, the resulting event identity must equal the recorded
     * one, and only then is the owed decision appended — exactly once. Safe to run repeatedly.
     *
     * [C9-1] The drain appends nothing directly: like every other delivery it goes through the event's
     * decision claim, so a drain that races a webhook redelivery produces one decision, and the loser
     * converges on it rather than running the translation and the R2 consequence a second time.
     */
    public function drain(int $eventId,string $rawBody,array $headers):array{
        PaymentExecutionSupport::requireCapability(self::CAPABILITY);
        $eventId=PaymentExecutionSupport::positiveInt($eventId,'Valid provider event required');
        $event=$this->repository->event($eventId);
        if(!$event)throw new \InvalidArgumentException('payment_provider_event_required');
        PaymentExecutionIntegrity::event($event);
        $last=$this->decisionForEvent($eventId);
        if(!$this->decisionIsOwed($last))return $this->convergedDecision($eventId,$last);
        $receipt=$this->repository->receipt((int)$event->receipt_id);
        if(!$receipt||$receipt->payment_provider_account_id===null)throw new \RuntimeException('payment_event_receipt_corrupt');
        $account=$this->accounts->resolveByReferenceCode((string)$this->selectorOf($event,$receipt));
        if(!$account)throw new \InvalidArgumentException('webhook_account_unresolved');
        $context=new ProviderVerificationContext((string)$account->provider_key,(int)$account->id,(string)$account->mode,$this->activeSigningKeyVersion((string)$account->provider_key,(int)$account->id,(string)$account->mode));
        $translator=PaymentProviderRegistry::translator((string)$account->provider_key);
        $verdict=$translator->verify($rawBody,$headers,$context);
        if(!$verdict->isVerified())throw new \InvalidArgumentException('provider_event_not_authoritative');
        $match=null;
        foreach($translator->translate($rawBody,$headers,$context,PaymentExecutionSupport::now()) as $envelope){
            if(hash_equals((string)$event->event_reference_digest,PaymentExecutionIdempotency::eventReference((string)$envelope->eventReference()))){$match=$envelope;break;}
        }
        if($match===null)throw new \InvalidArgumentException('provider_event_not_authoritative');
        // [C8-4] The recorded event is immutable. A body that matches the event identity but not the
        // recorded immutable facts is a conflicting duplicate: the original event is preserved unchanged,
        // the controlled conflict decision is appended, and no evidence is submitted for the changed
        // facts — a drain may never translate a payload the event never recorded.
        $same=hash_equals((string)$event->event_fact_digest,$this->factDigest((string)$event->provider_key,(string)$event->event_reference_digest,$match));
        $effective=$event;
        if(!$same&&$this->legacyDisputeTypeEquivalent((string)$event->event_type,$match)){
            $legacy=$this->factDigest((string)$event->provider_key,(string)$event->event_reference_digest,$match,(string)$event->event_type);
            if(hash_equals((string)$event->event_fact_digest,$legacy)){
                $same=true;$effective=clone $event;$effective->event_type=(string)$match->eventType();
            }
        }
        if(!$same)return $this->recordConflict($event);
        return $this->completeDecision($effective,fn():array=>$this->decide($effective,$match),'drain');
    }

    public function receipts(int $limit=50):array{
        PaymentExecutionSupport::requireCapability(self::VIEW_CAPABILITY);
        return array_slice(array_map(array($this,'receiptView'),$this->repository->receipts()),-max(1,min($limit,200)));
    }
    public function events(int $limit=50):array{
        PaymentExecutionSupport::requireCapability(self::VIEW_CAPABILITY);
        return array_slice(array_map(array($this,'eventView'),$this->repository->events()),-max(1,min($limit,200)));
    }
    public function decisions(int $eventId):array{
        PaymentExecutionSupport::requireCapability(self::VIEW_CAPABILITY);
        return array_map(array($this,'decisionView'),$this->repository->decisions($eventId));
    }
    /** Outstanding R2 consequences by state (§13 diagnostics). */
    public function outstandingConsequences():array{
        PaymentExecutionSupport::requireCapability(self::VIEW_CAPABILITY);
        $counts=array_fill_keys(PaymentExecutionRule::R2_CONSEQUENCE_STATES,0);
        foreach($this->repository->allDecisions() as $decision)if(isset($counts[(string)$decision->r2_consequence_state]))$counts[(string)$decision->r2_consequence_state]++;
        return $counts;
    }
    /** Outstanding events that are durably recorded but still owe a decision. */
    public function outstandingEvents():int{
        PaymentExecutionSupport::requireCapability(self::VIEW_CAPABILITY);
        $outstanding=0;
        foreach($this->repository->events() as $event)if($this->decisionIsOwed($this->decisionForEvent((int)$event->id)))$outstanding++;
        return $outstanding;
    }

    /**
     * [C9-1] Live per-event decision claims by state, age and fencing generation (§13).
     *
     * Never a claim token, a payload or a provider reference: an operator sees which events one worker is
     * currently completing, how long it has held them and which generation owns them.
     */
    public function outstandingDecisionClaims():array{
        PaymentExecutionSupport::requireCapability(self::VIEW_CAPABILITY);
        $rows=array();
        foreach($this->repository->decisionClaims() as $claim){
            PaymentExecutionIntegrity::decisionClaim($claim);
            if((string)$claim->claim_state!=='claimed')continue;
            $rows[]=array(
                'claim_id'=>(int)$claim->id,'provider_event_id'=>(int)$claim->provider_event_id,
                'claim_state'=>(string)$claim->claim_state,'claim_generation'=>(int)$claim->claim_generation,
                'age_seconds'=>max(0,time()-(int)strtotime((string)$claim->claimed_at.' UTC')),
            );
        }
        return $rows;
    }

    private function decisionIsPending(object $decision):bool{
        return (string)$decision->r2_consequence_state==='pending'||(string)$decision->reason_code==='payment_worker_principal_required';
    }
    /** An event owes a decision while it has none at all, or while its latest one is still pending. */
    private function decisionIsOwed(?object $decision):bool{
        return $decision===null||$this->decisionIsPending($decision);
    }
    /**
     * [C9-1] The decision that decides one event: the newest row that is not the supplemental changed-body conflict record.
     *
     * A changed-body conflict row records that a *different* delivery carried materially different facts;
     * it never discharges the event's own decision and never replaces it, so "does this event still owe a
     * decision" is asked of that timeline. A delivery's own terminal conflict is recorded with the distinct
     * `conflicting_provider_evidence` reason and *does* discharge its decision, so replay converges and
     * maintenance does not treat it as an orphan.
     */
    private function decisionForEvent(int $providerEventId):?object{
        $latest=$this->repository->latestDecision($providerEventId);
        if($latest&&(string)$latest->reason_code!=='conflicting_provider_event')return $latest;
        foreach(array_reverse($this->repository->decisions($providerEventId)) as $decision)
            if((string)$decision->reason_code!=='conflicting_provider_event')return $decision;
        return null;
    }

    /** One verified event: durable identity first, then idempotency, conflict or a first decision. */
    private function recordVerifiedEvent(int $receiptId,object $account,ProviderEventEnvelope $envelope,string $receivedAt):array{
        $providerKey=(string)$account->provider_key;
        $eventReferenceDigest=PaymentExecutionIdempotency::eventReference((string)$envelope->eventReference());
        $factDigest=$this->factDigest($providerKey,$eventReferenceDigest,$envelope);
        // A duplicate this worker can already read converges before anything is inserted.
        $existing=$this->repository->eventByReferenceDigest($providerKey,$eventReferenceDigest);
        if($existing)return $this->convergeExisting($existing,$factDigest,$envelope);
        // [C8-3] The unique `provider_event` index — never the read — is the arbiter between two workers
        // that both saw no event: the insert reports whether this worker created the row, and a worker
        // that lost the index takes exactly the same convergence path as the worker that read a duplicate.
        $inserted=$this->insertEvent($receiptId,$account,$envelope,$eventReferenceDigest,$factDigest,$receivedAt);
        $event=$this->repository->event((int)$inserted['event_id']);
        if(!$event)throw new \RuntimeException('payment_event_corrupt');
        if(!$inserted['created'])return $this->convergeExisting($event,$factDigest,$envelope);
        // [C9-1] The event this worker created still owes its first decision, and that decision is owned
        // by exactly one worker: the claim is taken before any R1/R2 work is run.
        return $this->completeDecision($event,fn():array=>$this->decide($event,$envelope),'first_decision');
    }

    /**
     * [C8-3] The single convergence path of §9.5.
     *
     * Identical facts converge idempotently; a duplicate delivery may complete an R2 consequence that is
     * still `pending`, and it never appends a row for a consequence that is already applied, refused or
     * not applicable. Materially different facts preserve the original event unchanged and append the
     * controlled `conflicting_provider_event` decision — a worker that lost the insert race must never
     * translate its own view of the facts.
     *
     * [C9-1] Convergence never means "no decision": an event that was recorded and then left owing — a
     * worker that committed the event row and died before its first decision, which the round-8 candidate
     * returned as `recorded` forever — is completed here by the next delivery, through the same
     * serialised claim path a first decision and a pending retry take.
     */
    private function convergeExisting(object $existing,string $factDigest,ProviderEventEnvelope $envelope):array{
        $same=hash_equals((string)$existing->event_fact_digest,$factDigest);
        $effective=$existing;
        if(!$same&&$this->legacyDisputeTypeEquivalent((string)$existing->event_type,$envelope)){
            $legacyDigest=$this->factDigest((string)$existing->provider_key,(string)$existing->event_reference_digest,$envelope,(string)$existing->event_type);
            if(hash_equals((string)$existing->event_fact_digest,$legacyDigest)){
                $same=true;
                $effective=clone $existing;
                $effective->event_type=(string)$envelope->eventType();
            }
        }
        if($same){
            return $this->completeDecision($effective,fn():array=>$this->decide($effective,$envelope),'duplicate');
        }
        return $this->recordConflict($existing);
    }

    /** Legacy pre-lifecycle events used coarser normalized types for disputes and non-succeeded refunds. */
    private function legacyDisputeTypeEquivalent(string $storedType,ProviderEventEnvelope $envelope):bool{
        $raw=(string)$envelope->rawType();
        $normalized=(string)$envelope->eventType();
        if($storedType==='chargeback_recorded'&&str_starts_with($raw,'charge.dispute.')){
            return in_array($normalized,array('chargeback_pending','chargeback_recorded','chargeback_reversed'),true);
        }
        if($storedType==='unrecognised_provider_event'&&($raw==='charge.refunded'||str_starts_with($raw,'refund.'))){
            return in_array($normalized,array('refund_pending','refund_failed','refund_recorded'),true);
        }
        return false;
    }

    /**
     * Insert the durable event row or resolve the winner of a concurrent delivery ([C8-3]).
     *
     * Returns the event id together with the proof of ownership: `created` is true only for the worker
     * whose insert actually wrote the row. A worker that meets the unique `provider_event` index gets the
     * winner's recorded event id and `created = false`, so it never translates or decides a duplicate.
     */
    private function insertEvent(int $receiptId,object $account,ProviderEventEnvelope $envelope,string $eventReferenceDigest,string $factDigest,string $receivedAt):array{
        $now=PaymentExecutionSupport::now();
        $this->repository->begin();
        try{
            $eventId=$this->repository->insertEvent(array(
                'uid'=>Identifier::uid(),'receipt_id'=>$receiptId,'provider_key'=>(string)$account->provider_key,
                'payment_provider_account_id'=>(int)$account->id,'event_reference_digest'=>$eventReferenceDigest,
                'event_fact_digest'=>$factDigest,'event_type'=>(string)$envelope->eventType(),
                'raw_type_digest'=>PaymentExecutionIdempotency::rawType((string)$envelope->rawType()),
                'payload_digest'=>(string)$envelope->payloadDigest(),'provider_occurred_at'=>$envelope->providerOccurredAt(),
                'received_at'=>$receivedAt,'created_at'=>$now,'created_by'=>null,
            ));
            $this->repository->commit();
        }catch(\Throwable $e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='provider_event'){
                $winner=$this->repository->eventByReferenceDigest((string)$account->provider_key,$eventReferenceDigest);
                if($winner)return array('event_id'=>(int)$winner->id,'created'=>false);
            }
            throw $e;
        }
        return array('event_id'=>$eventId,'created'=>true);
    }

    /**
     * The controlled conflict decision: the original event is preserved unchanged and no evidence is
     * ever submitted for the changed facts ([C8-4]).
     *
     * [C9-1] It is appended through the same per-event claim as every other decision, so two concurrent
     * deliveries of one event identity with different facts append exactly one conflict row, and the R1
     * commercial exception is recorded once, by the one worker that appended it.
     */
    private function recordConflict(object $event):array{
        $result=$this->completeDecision($event,fn():array=>$this->conflictDecision(),'conflict',true);
        if(!empty($result['created']))$this->exceptions->recordAfterFailure(array(
            'reason_code'=>'conflicting_payment_evidence','severity'=>'warning',
            'summary'=>'A provider event was re-delivered with materially different facts',
            'safe_detail'=>'conflicting_provider_event',
            'fingerprint_value'=>((int)$event->id).':'.(string)$event->event_reference_digest,
        ));
        return $result;
    }
    private function conflictDecision():array{
        return array(
            'decision_state'=>'conflicted','reason_code'=>'conflicting_provider_event','evidence_kind'=>null,
            'offer_id'=>null,'obligation_id'=>null,'purchase_id'=>null,'commercial_evidence_id'=>null,
            'collection_intent_id'=>null,'renewal_cycle_id'=>null,'renewal_cycle_state'=>null,
            'collection_intent_state'=>null,'r2_consequence_state'=>'not_applicable','r2_reason_code'=>null,
            'execution_command_id'=>null,'recorded_by'=>null,
        );
    }

    /**
     * [C9-1]/[C9-2] The one serialised path that appends a decision for one event.
     *
     * A decision is appended by **exactly one worker**: the worker must own the event's live decision
     * claim *before* it runs any R1/R2 work, the claim's generation and token fence the append inside the
     * same transaction that records the row, and a delivery that cannot own the claim performs no work at
     * all — it re-reads what the owner recorded and converges. The claim therefore covers the three
     * cases a redelivery may legitimately complete: the first decision of a newly recorded event, the
     * first decision of an event that was recorded and then left owing (a worker that died between the
     * event insert and its decision), and the terminal consequence of a decision that is still `pending`
     * or was refused for want of the §9.7 worker principal.
     *
     * `$alwaysAppends` is true only for the controlled conflict decision: materially different facts for
     * a recorded event identity owe their own conflict row even though a terminal decision already
     * exists, because a duplicate must never converge on changed facts (§9.5).
     */
    private function completeDecision(object $event,callable $decide,string $context,bool $alwaysAppends=false):array{
        $eventId=(int)$event->id;
        $last=$this->decisionForEvent($eventId);
        if(!$alwaysAppends&&!$this->decisionIsOwed($last))return $this->convergedDecision($eventId,$last);
        $claim=$this->acquireDecisionClaim($eventId);
        // A conflict row is owed unconditionally, so its worker waits, bounded, for the event's own
        // decision to be published rather than dropping the changed facts because one owner was busy.
        if($claim===null&&$alwaysAppends)$claim=$this->awaitDecisionClaim($eventId);
        if($claim===null)return $this->convergeOnOwner($eventId);
        try{
            // The owner always re-reads under its own claim before it does any work: a generation that
            // took over an abandoned claim may find that the owed decision was already completed, and a
            // decision that is no longer owed is never appended a second time.
            $current=$this->decisionForEvent($eventId);
            if(!$alwaysAppends&&!$this->decisionIsOwed($current)){
                $this->abandonDecisionClaim($claim);
                return $this->convergedDecision($eventId,$current);
            }
            // [C10-2] Ownership covers the entire decision operation: the claim's bounded window is
            // opened here — before any decision work runs — proved and renewed before every R1/R2 work
            // unit, fenced from inside each unit's own transaction before every statement that unit runs
            // ([C11-1]), and closed when the decision is published. A generation that cannot renew its
            // window performs no further work at all, and a unit whose window closes mid-transaction is
            // rolled back by its own service instead of committing part of itself.
            $this->openDecisionWindow($eventId,$claim);
            try{
                $decision=$decide();
            }finally{
                $this->closeDecisionWindow();
            }
        }catch(DecisionClaimWindowClosed $e){
            // [C10-2]/[C11-1] The window this generation worked inside has closed: its lease expired
            // before the next statement or work unit ran, or exactly one successor generation took the
            // claim over. The fence aborts the unit's own transaction *before* that statement executes, so
            // this generation committed no part of the unit, performs no further decision or consequence
            // work and appends nothing. It releases the live claim if it still owns it — an event must
            // never wait out a lease nobody is working inside — and converges on the decision the current
            // owner publishes, exactly like any other delivery that cannot own the claim.
            $this->abandonDecisionClaim($claim);
            return $this->convergeOnOwner($eventId);
        }catch(\Throwable $e){
            $this->abandonDecisionClaim($claim);
            throw $e;
        }
        try{
            return $this->appendDecisionUnderClaim($event,$decision,$claim,$context);
        }catch(\Throwable $e){
            // A failed append (including a pre-append seam failure) must not leave a live claim
            // blocking recovery until lease expiry: release ownership so maintenance/recovery can
            // immediately re-claim and publish the owed decision from durable evidence.
            $this->abandonDecisionClaim($claim);
            throw $e;
        }
    }

    /**
     * [C10-2] Open the bounded window this worker works inside, and announce it.
     *
     * The window is the claim's own lease, issued at acquisition with the fencing generation and token
     * that this worker will have to re-prove before every work unit — and, inside each unit's own
     * transaction, before every statement that unit runs. The hook fires *before* any decision work runs
     * and outside the §9.7 worker context, so an observer can see which generation owns the event's
     * decision without gaining the worker principal, and carries ids only — never a token, a payload or a
     * provider reference.
     */
    private function openDecisionWindow(int $eventId,array $claim):void{
        $this->ownedDecisionClaim=$claim;
        PaymentExecutionSupport::hook('dzn_phase_2a2t_after_provider_event_decision_claim',$eventId,(int)$claim['generation']);
    }
    /** Close the window: no later code path in this process may treat the claim as owned again. */
    private function closeDecisionWindow():void{
        $this->ownedDecisionClaim=null;
    }

    /**
     * [C11-1] Run one R1/R2 work unit inside its own fenced, bounded window.
     *
     * The window is opened before the unit runs — the entry gate proves this generation's own live,
     * unexpired claim and renews it over the unit about to run — and the unit's own transaction is then
     * fenced statement by statement (`fenceDecisionUnitStatement()`), so
     *
     * - the claim row stays locked for the whole transaction the unit runs in, which is what makes a
     *   decision-claim takeover impossible while the unit is executing: a takeover needs that same row and
     *   an *expired* lease, and the unit holds the row and a live window for its whole transaction; and
     * - a unit whose window has closed stops **before** the statement that would have run outside the
     *   window, so its own R1/R2 service rolls the transaction back and the stale generation commits no
     *   work at all — never "its work, plus a fence failure noticed at the append".
     */
    private function decisionWorkUnit(string $unit,callable $work):mixed{
        $this->assertDecisionWorkWindow($unit);
        $this->armDecisionUnitFence($unit);
        try{
            return $work();
        }finally{
            $this->disarmDecisionUnitFence();
        }
    }

    /** The claim this worker owns, or a controlled programming failure when there is none. */
    private function ownedClaimFor(string $unit):array{
        $claim=$this->ownedDecisionClaim;
        if($claim===null)throw new \LogicException('payment_event_decision_work_without_claim:'.$unit);
        return $claim;
    }

    /**
     * [C10-2] The entry gate of one R1/R2 work unit: prove, and only then renew, the bounded window the
     * unit is about to run inside.
     *
     * The locking proof and the renewal are one transaction. A claim that is no longer this generation's
     * live, unexpired window is never renewed and the generation stops *before* the unit begins, instead of
     * starting work it cannot commit.
     */
    private function assertDecisionWorkWindow(string $unit):void{
        $claim=$this->ownedClaimFor($unit);
        $now=PaymentExecutionSupport::now();
        $this->repository->begin();
        try{
            $live=$this->repository->fenceDecisionClaimWindow((int)$claim['claim_id'],(int)$claim['generation'],(string)$claim['token'],$this->claimLease($now),$now);
            $this->repository->commit();
        }catch(\Throwable $e){
            $this->repository->rollback();
            throw $e;
        }
        if(!$live)throw new DecisionClaimWindowClosed(self::DECISION_WINDOW_CLOSED_REASON.':'.$unit);
    }

    /**
     * [C11-1] Fence every statement of one R1/R2 work unit for exactly that unit's duration.
     *
     * The listener is registered on the connection's statement boundary before the unit runs and removed
     * again in a `finally`, so no statement of any later work — and no statement of any other code path —
     * is fenced by it.
     */
    private function armDecisionUnitFence(string $unit):void{
        $this->decisionUnitName=$unit;
        $this->decisionUnitInTransaction=false;
        $fence=function($query):string{return $this->fenceDecisionUnitStatement((string)$query);};
        $this->decisionUnitFence=$fence;
        if(!function_exists('add_filter'))throw new \LogicException('payment_event_decision_fence_unavailable');
        add_filter(PaymentExecutionRule::DECISION_UNIT_FENCE_FILTER,$fence,self::DECISION_UNIT_FENCE_PRIORITY,1);
    }
    private function disarmDecisionUnitFence():void{
        $fence=$this->decisionUnitFence;
        $this->decisionUnitFence=null;
        $this->decisionUnitName='';
        $this->decisionUnitInTransaction=false;
        if($fence!==null&&function_exists('remove_filter'))remove_filter(PaymentExecutionRule::DECISION_UNIT_FENCE_FILTER,$fence,self::DECISION_UNIT_FENCE_PRIORITY);
    }

    /**
     * [C11-1] Fence one statement of the R1/R2 work unit in progress, from inside that unit's transaction.
     *
     * The listener never rewrites the statement: it returns the query unchanged. Transaction control and
     * session configuration are passed through untouched — an unwind must never be blocked, and
     * `START TRANSACTION` is what opens the transaction the fence then holds — while every other statement,
     * the unit transaction's own `COMMIT` included, is preceded by the fenced proof of the window it runs
     * inside. Because that proof is a locking read taken on the unit's own connection and inside the unit's
     * own transaction, the claim row is held for the rest of that transaction: a decision-claim takeover —
     * which needs the same row and an expired lease — can never interleave with a unit. A proof that finds
     * no live window raises the controlled closed-window stop **before** the statement executes, so the
     * enclosing R1/R2 transaction rolls back and the stale generation commits no work at all. A statement
     * that runs inside the unit's transaction is bounded by the window granted at the unit's entry and only
     * proves it; the routing write R1 records outside any transaction is additionally given a renewed
     * window, so no takeover can slip in front of it either.
     */
    private function fenceDecisionUnitStatement(string $query):string{
        if($this->decisionUnitFenceDepth>0)return $query;
        $claim=$this->ownedDecisionClaim;
        if($claim===null)return $query;
        $sql=ltrim((string)$query);
        if($sql==='')return $query;
        if(preg_match('/'.PaymentExecutionRule::DECISION_UNIT_UNFENCED_STATEMENTS.'/i',$sql)===1){
            // Transaction control and session configuration are never fenced: an unwind must never be
            // blocked, and `START TRANSACTION` is what opens the transaction the fence then holds. Only the
            // fact that the unit's own transaction is open is tracked, and only to decide whether a
            // statement inside it needs its window re-proved alone or renewed as well.
            if(stripos($sql,'START')===0)$this->decisionUnitInTransaction=true;
            elseif(stripos($sql,'ROLLBACK')===0)$this->decisionUnitInTransaction=false;
            return $query;
        }
        $inTransaction=$this->decisionUnitInTransaction;
        if(stripos($sql,'COMMIT')===0)$this->decisionUnitInTransaction=false;
        $now=PaymentExecutionSupport::now();
        $this->decisionUnitFenceDepth++;
        try{
            $live=$this->repository->fenceDecisionClaimWindow((int)$claim['claim_id'],(int)$claim['generation'],(string)$claim['token'],$inTransaction?null:$this->claimLease($now),$now);
        }finally{
            $this->decisionUnitFenceDepth--;
        }
        if(!$live)throw new DecisionClaimWindowClosed(self::DECISION_WINDOW_CLOSED_REASON.':statement:'.$this->decisionUnitName);
        return $query;
    }

    /** The recorded decision a delivery converges on, or the recorded state when the event owes one. */
    private function convergedDecision(int $eventId,?object $decision):array{
        return array(
            'event_id'=>$eventId,'decision_id'=>$decision?(int)$decision->id:null,
            'decision_state'=>$decision?(string)$decision->decision_state:'recorded',
            'reason_code'=>$decision?$decision->reason_code:'recorded',
            'converged'=>true,'pending'=>false,'created'=>false,
        );
    }

    /**
     * [C9-1]/[C9-2] Take the live decision claim of one event, or report that another worker owns it.
     *
     * The unique `event_claim` index — never a read — is the arbiter between two workers that both saw a
     * decision owed: the insert reports whether this worker claimed the event, and a worker that meets
     * the index runs no decision and no consequence work. An abandoned live claim (its lease has expired)
     * is taken over by exactly one conditional statement that issues a new fencing generation and token;
     * every other worker observes zero affected rows and converges instead of working.
     */
    private function acquireDecisionClaim(int $providerEventId):?array{
        $now=PaymentExecutionSupport::now();
        $live=$this->repository->liveDecisionClaim($providerEventId);
        if($live){
            PaymentExecutionIntegrity::decisionClaim($live);
            if(!$this->claimIsAbandoned($live,$now))return null;
            $token=$this->claimToken();
            if($this->repository->takeoverDecisionClaim((int)$live->id,(int)$live->claim_generation,$token,$this->claimLease($now),$now)!==1)return null;
            return array('claim_id'=>(int)$live->id,'generation'=>(int)$live->claim_generation+1,'token'=>$token);
        }
        $token=$this->claimToken();
        $this->repository->begin();
        try{
            $claimId=$this->repository->insertDecisionClaim(array(
                'uid'=>Identifier::uid(),'provider_event_id'=>$providerEventId,'claim_state'=>'claimed',
                'claim_generation'=>1,'claim_token_digest'=>$token,'lease_expires_at'=>$this->claimLease($now),
                'claimed_at'=>$now,'settled_at'=>null,'active_claim_slot'=>1,'created_at'=>$now,'updated_at'=>$now,
                'created_by'=>$this->recordedBy(),'updated_by'=>$this->recordedBy(),
            ));
            $this->repository->commit();
        }catch(\Throwable $e){
            $this->repository->rollback();
            // A worker that meets `UNIQUE event_claim` adopts nothing: it owns no decision work at all.
            if($this->repository->duplicate($e)==='event_claim')return null;
            throw $e;
        }
        return array('claim_id'=>$claimId,'generation'=>1,'token'=>$token);
    }

    /**
     * [C9-1]/[C9-2] Bounded re-attempts of the decision claim, for the one row every changed-facts
     * delivery owes.
     *
     * It never performs decision work of its own and never waits longer than the structural window; when
     * the window closes the caller converges, and the next delivery or drain records the conflict.
     */
    private function awaitDecisionClaim(int $providerEventId):?array{
        $deadline=microtime(true)+PaymentExecutionRule::DECISION_CLAIM_WAIT_MILLISECONDS/1000;
        do{
            usleep(self::CLAIM_WAIT_INTERVAL_MICROSECONDS);
            $claim=$this->acquireDecisionClaim($providerEventId);
            if($claim!==null)return $claim;
        }while(microtime(true)<$deadline);
        return null;
    }

    /**
     * [C9-1]/[C9-2] Converge without doing any work: the loser of the claim re-reads the owner's decision.
     *
     * The wait is bounded and finite, and it never appends, translates or runs an R1/R2 consequence. If
     * the owner is still working when the wait ends, the delivery reports the event as durably still
     * owing its decision — the §9.5 pending state, visible in the read model and completed by the next
     * delivery or drain, never by a second worker here.
     */
    private function convergeOnOwner(int $providerEventId):array{
        $deadline=microtime(true)+PaymentExecutionRule::DECISION_CLAIM_WAIT_MILLISECONDS/1000;
        do{
            $last=$this->decisionForEvent($providerEventId);
            if(!$this->decisionIsOwed($last))return $this->convergedDecision($providerEventId,$last);
            if($this->repository->liveDecisionClaim($providerEventId)===null)break;
            usleep(self::CLAIM_WAIT_INTERVAL_MICROSECONDS);
        }while(microtime(true)<$deadline);
        $last=$this->decisionForEvent($providerEventId);
        if(!$this->decisionIsOwed($last))return $this->convergedDecision($providerEventId,$last);
        return array(
            'event_id'=>$providerEventId,'decision_id'=>$last?(int)$last->id:null,
            'decision_state'=>$last?(string)$last->decision_state:'recorded',
            'reason_code'=>$last?$last->reason_code:'decision_claim_in_flight',
            'converged'=>false,'pending'=>true,'context'=>'claim_in_flight','created'=>false,
        );
    }

    /**
     * [C9-1]/[C9-2]/[C12-1] Append the decision under the claim's fence, or write nothing at all.
     *
     * The conditional `claimed → settled` transition and the decision insert are **one transaction**: the
     * affected-row count proves this generation still owns the event and takes the claim row's lock, so
     * the next `decision_sequence` is allocated under that lock and two workers can never derive the same
     * one. An owner that lost its fence — an expired claim another generation took over — rolls back,
     * writes no decision and converges on whatever the successor recorded.
     *
     * [C12-1] The append is the last step the claim's bounded window covers, so the transition requires the
     * worker's own live slot and an unexpired lease as well as its generation and token — and it requires
     * them of the window as it stands at the instant the statement runs, never as the worker last read it.
     * [C14-1] That instant is only honest because this transaction takes the claim row's lock *before* the
     * transition it fences: the repository's transition acquires the row with its own fenced locking read,
     * where a wait is harmless because it decides nothing, and runs the conditional `claimed → settled`
     * update only once the row is held — so an append that had to wait for that lock is judged after the
     * wait, never with the database instant the waiting statement started with. A window that lapsed after
     * the final R1/R2 work unit but before this transaction — because the seam between them held for longer
     * than the lease, whether a hook callback delayed it or the append was queued behind another
     * transaction's lock on the claim row — therefore appends nothing here; the owner releases the live
     * claim it appended nothing to and converges, so the event is completed by the next delivery instead of
     * being held behind a lease nobody is working inside.
     */
    private function appendDecisionUnderClaim(object $event,array $decision,array $claim,string $context):array{
        // [C12-1] Observable seam of the contract's last bounded step: every R1/R2 work unit has finished and
        // the decision is about to be published under the claim's fence. It fires outside the §9.7 worker
        // context and outside any transaction, and carries ids only — never a token, payload or reference.
        PaymentExecutionSupport::hook('dzn_phase_2a2t_before_provider_event_decision_append',(int)$event->id,(int)$claim['generation']);
        // [C12-1] The instants the appended row records are read only *after* that seam, so they can never
        // predate the fence. The fence itself trusts no instant read here or anywhere else: the conditional
        // `claimed → settled` transition of the repository judges the claim's window with the database's own
        // clock, inside the statement that runs it, so a seam that outlives the lease is refused there rather
        // than published through here.
        $now=PaymentExecutionSupport::now();
        $this->repository->begin();
        try{
            if($this->repository->settleDecisionClaim((int)$claim['claim_id'],(int)$claim['generation'],(string)$claim['token'])!==1){
                $this->repository->rollback();
                // [C12-1] The append was refused — the bounded window closed before this statement, either
                // because the lease lapsed after the last work unit or because exactly one successor
                // generation took the claim over. This generation appends nothing in either case, so it
                // releases the live claim it still owns (fenced by its own generation and token, so a
                // successor's claim is never touched) and converges on the current owner's decision.
                $this->abandonDecisionClaim($claim);
                return $this->convergeOnOwner((int)$event->id);
            }
            $decisionId=$this->repository->insertDecision(array(
                'uid'=>Identifier::uid(),'provider_event_id'=>(int)$event->id,
                'decision_sequence'=>$this->repository->maxDecisionSequence((int)$event->id),
                'decision_state'=>$decision['decision_state'],'reason_code'=>$decision['reason_code'],
                'evidence_kind'=>$decision['evidence_kind']??null,'offer_id'=>$decision['offer_id']??null,
                'obligation_id'=>$decision['obligation_id']??null,'purchase_id'=>$decision['purchase_id']??null,
                'commercial_evidence_id'=>$decision['commercial_evidence_id']??null,
                'collection_intent_id'=>$decision['collection_intent_id']??null,'renewal_cycle_id'=>$decision['renewal_cycle_id']??null,
                'renewal_cycle_state'=>$decision['renewal_cycle_state']??null,'collection_intent_state'=>$decision['collection_intent_state']??null,
                'r2_consequence_state'=>$decision['r2_consequence_state']??'not_applicable','r2_reason_code'=>$decision['r2_reason_code']??null,
                'execution_command_id'=>$decision['execution_command_id']??null,'decided_at'=>$now,'recorded_at'=>$now,
                'recorded_by'=>$decision['recorded_by']??$this->recordedBy(),'created_at'=>$now,'created_by'=>$decision['recorded_by']??$this->recordedBy(),
            ));
            $this->repository->commit();
        }catch(\Throwable $e){
            $this->repository->rollback();
            $this->abandonDecisionClaim($claim);
            throw $e;
        }
        PaymentExecutionSupport::hook('dzn_phase_2a2t_after_provider_event_decision',(int)$event->id,$decisionId);
        return array(
            'event_id'=>(int)$event->id,'decision_id'=>$decisionId,'decision_state'=>$decision['decision_state'],
            'reason_code'=>$decision['reason_code'],'r2_consequence_state'=>$decision['r2_consequence_state']??'not_applicable',
            'context'=>$context,'converged'=>false,'pending'=>false,'created'=>true,
        );
    }

    /**
     * Free the live slot after this worker appended nothing.
     *
     * A release that cannot be written is not fatal: the claim's lease is the durable recovery path, so a
     * claim this worker still owns expires and exactly one later generation takes it over.
     */
    private function abandonDecisionClaim(array $claim):void{
        try{
            $this->repository->releaseDecisionClaim((int)$claim['claim_id'],(int)$claim['generation'],(string)$claim['token'],PaymentExecutionSupport::now());
        }catch(\Throwable $ignored){
            // Deliberately swallowed: the lease, not this statement, is what makes the claim recoverable.
        }
    }

    /** A live claim is abandoned once its lease has expired; a live claim always carries one ([C9-1]). */
    private function claimIsAbandoned(object $claim,string $now):bool{
        $lease=$claim->lease_expires_at===null?null:(string)$claim->lease_expires_at;
        return $lease!==null&&$lease<$now;
    }
    private function claimLease(string $now):string{
        return gmdate('Y-m-d H:i:s',strtotime($now.' UTC')+PaymentExecutionRule::DECISION_CLAIM_LEASE_SECONDS);
    }
    private function claimToken():string{
        return hash('sha256',Identifier::uid().'|'.bin2hex(random_bytes(32)));
    }

    /**
     * Decide one already-recorded, verified event.
     *
     * Attribution is exact or refused, amounts are compared and never adopted, and the R1/R2
     * consequences run inside the bounded worker principal of §9.7 — never under a caller's identity.
     * Verified refund/chargeback lifecycle facts are always recorded; a refund/chargeback that arrives
     * before mapping or settlement is retained for deterministic reconciliation rather than discarded.
     */
    private function decide(object $event,ProviderEventEnvelope $envelope):array{
        $eventType=(string)$event->event_type;
        if(!PaymentExecutionRule::member($eventType,PaymentExecutionRule::EVENT_TYPES))return $this->refusal('unrecognised_provider_event');
        if($eventType==='provider_recurring_semantics_unresolved')return $this->refusal('provider_recurring_semantics_unresolved');
        if($eventType==='unrecognised_provider_event')return $this->refusal('unrecognised_provider_event');
        // Pre-introductory payment obligations are a separate, explicitly scoped authority. They use
        // the same verified Stripe webhook, account binding and event idempotency but never enter R1.
        $introReference=$envelope->obligationReference();
        if($introReference!==null&&$this->introReference((string)$introReference)){
            if($envelope->providerAccountReference()!==null&&!hash_equals($this->accountDigest((int)$event->payment_provider_account_id),PaymentExecutionIdempotency::reference((string)$envelope->providerAccountReference())))return $this->refusal('unmapped_provider_account');
            if(PaymentExecutionSupport::workerPrincipalId()<1)return $this->refusal('payment_worker_principal_required');
            $introMode=$this->providerModeForEvent($event);
            if($introMode===null)return $this->refusal('unmapped_provider_account');
            try{return $this->worker->run(fn():array=>$this->translateIntro($event,$envelope,(string)$introReference,$introMode));}
            catch(\RuntimeException $e){if($e->getMessage()==='payment_worker_principal_required')return $this->refusal('payment_worker_principal_required');throw $e;}
        }
        $isFinancial=in_array($eventType,array('refund_recorded','chargeback_recorded'),true);
        // Refund/chargeback lifecycle facts without a money consequence are durable observed
        // decisions: pending/failed refunds, pending disputes and reversed disputes are never pruned
        // and never reduce or consume the settled balance on their own.
        $lifecycle=in_array($eventType,array('refund_pending','refund_failed','chargeback_pending','chargeback_reversed'),true);
        if(($isFinancial||$lifecycle)){
            $introMapped=$this->introMappingAttribution($event,$envelope);
            if($introMapped['refusal']!==null)return $this->refuseIntroAttributedFactUnderWorker($event,$envelope,(string)$introMapped['refusal']);
            if($introMapped['reference']!==null){
                if($envelope->providerAccountReference()!==null&&!hash_equals($this->accountDigest((int)$event->payment_provider_account_id),PaymentExecutionIdempotency::reference((string)$envelope->providerAccountReference())))return $this->refuseIntroAttributedFactUnderWorker($event,$envelope,'unmapped_provider_account');
                if(PaymentExecutionSupport::workerPrincipalId()<1)return $this->refusal('payment_worker_principal_required');
                $introMode=$this->providerModeForEvent($event);
                if($introMode===null)return $this->refuseIntroAttributedFactUnderWorker($event,$envelope,'unmapped_provider_account');
                try{return $this->worker->run(fn():array=>$this->translateIntro($event,$envelope,(string)$introMapped['reference'],$introMode));}
                catch(\RuntimeException $e){if($e->getMessage()==='payment_worker_principal_required')return $this->refusal('payment_worker_principal_required');throw $e;}
            }
        }
        if($lifecycle){
            if($envelope->providerAccountReference()!==null&&!hash_equals($this->accountDigest((int)$event->payment_provider_account_id),PaymentExecutionIdempotency::reference((string)$envelope->providerAccountReference())))return $this->refusal('unmapped_provider_account');
            if(PaymentExecutionSupport::workerPrincipalId()<1)return $this->refusal('payment_worker_principal_required');
            try{
                return $this->worker->run(function()use($event,$envelope,$eventType):array{
                    $obligationReference=$envelope->obligationReference();
                    $obligationId=$obligationReference===null?null:$this->obligationFor((string)$obligationReference);
                    $resolved=$obligationId;
                    if($eventType==='chargeback_reversed'){
                        $replayedReversal=$this->payments->replayChargebackReversalCommand((int)$event->id);
                        if($replayedReversal!==null){
                            $replayedEvidenceId=isset($replayedReversal['evidence_id'])&&$replayedReversal['evidence_id']!==null?(int)$replayedReversal['evidence_id']:0;
                            if($replayedEvidenceId>0){
                                // A committed restoration may have been interrupted after commit and before
                                // its routed review was drained; replay drains the durable marker first.
                                $this->payments->ensureChargebackReviewByEvidence(
                                    $replayedEvidenceId,
                                    isset($replayedReversal['offer_id'])&&$replayedReversal['offer_id']!==null?(int)$replayedReversal['offer_id']:null,
                                    isset($replayedReversal['obligation_id'])&&$replayedReversal['obligation_id']!==null?(int)$replayedReversal['obligation_id']:null,
                                    isset($replayedReversal['purchase_id'])&&$replayedReversal['purchase_id']!==null?(int)$replayedReversal['purchase_id']:null
                                );
                            }
                            if(CommercialPaymentService::chargebackReversalOutcome($replayedReversal)==='conflicted'){
                                return $this->conflictDecisionFor('chargeback',$replayedReversal['offer_id']??null,$replayedReversal['obligation_id']??null,$replayedReversal['purchase_id']??null,$replayedReversal['evidence_id']??null);
                            }
                            return $this->observedDecision($event,$eventType,$replayedReversal['obligation_id']??null,$replayedReversal);
                        }
                        $reversalAttribution=$this->attributionFor($event,$envelope,$resolved);
                        if(($reversalAttribution['refusal']??null)==='ambiguous_obligation_attribution'){
                            return $this->reversalAttributionConflict($event,$envelope,$resolved??($reversalAttribution['obligation_id']!==null?(int)$reversalAttribution['obligation_id']:null));
                        }
                        if($reversalAttribution['refusal']===null&&$reversalAttribution['obligation_id']!==null)$resolved=(int)$reversalAttribution['obligation_id'];
                        $reversalSource='unresolved';
                        if($reversalAttribution['refusal']===null&&$reversalAttribution['obligation_id']!==null)$reversalSource=($obligationId!==null&&$obligationReference!==null)?'metadata':'mapping';
                        elseif($obligationId!==null&&$obligationReference!==null)$reversalSource='metadata';
                        $reversalDigests=$this->relatedObjectDigests($envelope);
                        $evidenceReference=$envelope->evidenceReference()??(string)$envelope->eventReference();
                        PaymentExecutionSupport::hook('dzn_phase_2a2t_after_reversal_attribution_before_write',(int)$event->id,$resolved===null?null:(int)$resolved);
                        $reversal=$this->decisionWorkUnit('r2_chargeback_reversal',fn():array=>$this->payments->applyChargebackReversal(
                            (string)$envelope->providerKey(),$evidenceReference,(int)($envelope->amountMinor()??0),
                            (string)($envelope->currency()??''),$envelope->providerOccurredAt(),$resolved,
                            'dzn_phase_2a2t_chargeback_reversal:'.(int)$event->id,
                            (int)$event->payment_provider_account_id,
                            $envelope->eventCreatedAt()??$envelope->providerOccurredAt(),
                            $reversalDigests,$reversalSource,(int)$event->payment_provider_account_id
                        ));
                        if(($reversal['obligation_id']??null)!==null)$resolved=(int)$reversal['obligation_id'];
                        if(CommercialPaymentService::chargebackReversalOutcome($reversal)==='conflicted'){
                            return $this->conflictDecisionFor('chargeback',$reversal['offer_id']??null,$resolved,$reversal['purchase_id']??null,isset($reversal['evidence_id'])?(int)$reversal['evidence_id']:null);
                        }
                        return $this->observedDecision($event,$eventType,$resolved,$reversal);
                    }
                    if($obligationReference===null||$obligationId!==null){
                        $attribution=$this->attributionFor($event,$envelope,$resolved);
                        if($attribution['refusal']===null&&$attribution['obligation_id']!==null)$resolved=$attribution['obligation_id'];
                    }
                    $this->recordLifecycleException($event,$envelope,$eventType,$resolved);
                    return $this->observedDecision($event,$eventType,$resolved,null);
                });
            }catch(\RuntimeException $e){
                if($e->getMessage()==='payment_worker_principal_required')return $this->refusal('payment_worker_principal_required');
                throw $e;
            }
        }
        // §9.6: the provider occurrence instant is authority, never the receive order.
        $obligationId=$envelope->obligationReference()===null?null:$this->obligationFor((string)$envelope->obligationReference());
        if($envelope->obligationReference()!==null&&$obligationId===null&&!$isFinancial)return $this->refusal('ambiguous_obligation_attribution');
        if($envelope->providerAccountReference()!==null&&!hash_equals($this->accountDigest((int)$event->payment_provider_account_id),PaymentExecutionIdempotency::reference((string)$envelope->providerAccountReference())))return $this->refusal('unmapped_provider_account');
        if(PaymentExecutionSupport::workerPrincipalId()<1)return $this->refusal('payment_worker_principal_required');
        try{
            return $this->worker->run(function()use($event,$envelope,$obligationId,$isFinancial):array{
                // A refund/chargeback whose metadata names an obligation that does not exist yet is
                // preserved unattributed (never guessed and never discarded) and reconciled later.
                if($isFinancial&&$envelope->obligationReference()!==null&&$obligationId===null){
                    return $this->translate($event,$envelope,null,true);
                }
                // A Checkout Session is authoritative before any mapping is written: the exact local
                // session, its mode and its obligation must agree, so a metadata mismatch can never
                // create a mapping to the wrong obligation.
                $objectReference=$envelope->providerObjectReference();
                $checkoutMode=$objectReference!==null?StripeProviderMode::modeFromCheckoutReference($objectReference):null;
                $isCheckoutSession=(string)$event->provider_key==='stripe'
                    &&$checkoutMode!==null
                    &&in_array((string)$envelope->eventType(),array('payment_succeeded','payment_failed','payment_requires_action'),true);
                if($isCheckoutSession){
                    $eventAccount=$this->repository->account((int)$event->payment_provider_account_id);
                    $eventMode=$eventAccount?(string)$eventAccount->mode:'';
                    if($checkoutMode!==$eventMode)return $this->refusal('unmapped_provider_object');
                    $checkoutRefusal=$this->checkoutSessionAttribution((string)$objectReference,$obligationId,$eventMode);
                    if($checkoutRefusal!==null)return $this->refusal($checkoutRefusal);
                }
                // A verified event is the only production writer of object mappings. It runs under
                // the worker principal, never under the administrator provider-object capability,
                // and the mapping only lets attribution find the obligation the provider already
                // names; R1 still validates every amount, currency and obligation fact.
                $this->linkVerifiedObjects($event,$envelope,$obligationId);
                $attribution=$this->attributionFor($event,$envelope,$obligationId);
                if($attribution['refusal']!==null){
                    // A verified refund/chargeback that cannot be attributed yet is retained as
                    // unmatched financial evidence with its related object digests and a visible
                    // exception; later mapping/settlement re-evaluates it deterministically.
                    if($isFinancial)return $this->translate($event,$envelope,null,true,$attribution['refusal']==='unmapped_provider_object');
                    return $this->refusal($attribution['refusal']);
                }
                $resolved=$attribution['obligation_id'];
                // §9.6: the provider occurrence instant is authority, never the receive order. The
                // stale check runs after attribution because a refund or dispute may adopt its
                // obligation from the mapped PaymentIntent or Charge rather than event metadata.
                // Only a settlement attempt can be stale against the settlement it would create:
                // a refund or chargeback necessarily happens after the payment, and a delayed
                // Checkout delivery can make its object older than the recorded settlement while
                // the refund itself is new money-out evidence. Refund identity dedupes by `re_…`,
                // so no stale guard is needed (or correct) there.
                if($resolved!==null
                    &&in_array((string)$envelope->eventType(),array('payment_succeeded','payment_failed','payment_requires_action'),true)
                    &&$this->isStale($resolved,$envelope->providerOccurredAt()))return $this->refusal('stale_provider_event','ignored');
                if(in_array((string)$envelope->eventType(),array('refund_recorded','chargeback_recorded'),true)){
                    PaymentExecutionSupport::hook('dzn_phase_2a2t_after_attribution_before_posting',(int)$event->id,$resolved===null?null:(int)$resolved);
                }
                return $this->translate($event,$envelope,$resolved);
            });
        }catch(\RuntimeException $e){
            if($e->getMessage()==='payment_worker_principal_required')return $this->refusal('payment_worker_principal_required');
            throw $e;
        }
    }

    /** Keep a contradictory-attribution reversal from changing exposure or creating an authoritative marker. */
    private function reversalAttributionConflict(object $event,ProviderEventEnvelope $envelope,?int $obligationId):array{
        $providerKey=(string)$envelope->providerKey();
        $reference=$envelope->evidenceReference()??(string)$envelope->eventReference();
        $providerDigest=CommercialIdempotency::providerReference($providerKey,(string)$reference);
        $payments=new CommercialPaymentRepository();
        $existing=$payments->evidenceByProviderReference($providerKey,$providerDigest);
        $evidenceId=$existing?($existing->id===null?null:(int)$existing->id):null;
        $resolvedObligation=$obligationId??($existing&&$existing->obligation_id!==null?(int)$existing->obligation_id:null);
        if($existing&&$existing->obligation_id!==null)$resolvedObligation=(int)$existing->obligation_id;
        $offerId=$existing&&$existing->offer_id!==null?(int)$existing->offer_id:null;
        $purchaseId=$existing&&$existing->purchase_id!==null?(int)$existing->purchase_id:null;
        $teacherId=null;$studentId=null;
        if($resolvedObligation!==null&&$resolvedObligation>0){
            $context=$this->execution->obligationContext($resolvedObligation);
            if($context){
                if($offerId===null)$offerId=(int)$context->offer_id;
                if($purchaseId===null&&$context->purchase_id!==null)$purchaseId=(int)$context->purchase_id;
                $teacherId=(int)$context->teacher_id;$studentId=(int)$context->student_id;
            }
        }
        $encoded=function_exists('wp_json_encode')?wp_json_encode(array('provider_reference_digest'=>$providerDigest,'conflict_reason'=>'ambiguous_obligation_attribution')):json_encode(array('provider_reference_digest'=>$providerDigest,'conflict_reason'=>'ambiguous_obligation_attribution'));
        $this->exceptions->recordAfterFailure(array(
            'reason_code'=>'conflicting_payment_evidence','severity'=>'error',
            'summary'=>'A reversal\'s provider-object attribution conflicts with the obligation it names; exposure and reversal markers were not changed',
            'safe_detail'=>is_string($encoded)?$encoded:null,
            'student_id'=>$studentId,'teacher_id'=>$teacherId,'offer_id'=>$offerId,'purchase_id'=>$purchaseId,
            'obligation_id'=>$resolvedObligation,'evidence_id'=>$evidenceId,'fingerprint_value'=>$providerKey.':'.$providerDigest,
        ));
        $this->payments->persistChargebackReversalConflict((int)$event->id,$resolvedObligation,$evidenceId,$offerId,$purchaseId);
        return $this->conflictDecisionFor('chargeback',$offerId,$resolvedObligation,$purchaseId,$evidenceId);
    }

    /** The durable, non-money observed decision for a verified refund/chargeback lifecycle fact. */
    private function observedDecision(object $event,string $eventType,?int $obligationId,?array $reversal):array{
        $offerId=null;$purchaseId=null;$evidenceId=$reversal['evidence_id']??null;
        if($reversal!==null){
            $offerId=$reversal['offer_id']??null;$purchaseId=$reversal['purchase_id']??null;
            if(($reversal['obligation_id']??null)!==null)$obligationId=(int)$reversal['obligation_id'];
        }
        if($obligationId!==null){
            $context=$this->execution->obligationContext($obligationId);
            if($context){
                if($offerId===null)$offerId=(int)$context->offer_id;
                if($purchaseId===null&&$context->purchase_id!==null)$purchaseId=(int)$context->purchase_id;
            }
        }
        return array(
            'decision_state'=>'observed','reason_code'=>$eventType,
            'evidence_kind'=>str_starts_with($eventType,'refund')?'refund':'chargeback',
            'offer_id'=>$offerId,'obligation_id'=>$obligationId,'purchase_id'=>$purchaseId,
            'commercial_evidence_id'=>$evidenceId,'collection_intent_id'=>null,'renewal_cycle_id'=>null,
            'renewal_cycle_state'=>null,'collection_intent_state'=>null,'r2_consequence_state'=>'not_applicable',
            'r2_reason_code'=>null,'execution_command_id'=>null,'recorded_by'=>$this->recordedBy(),
        );
    }

    /** Record the operator-visible exception for a failed refund or pending dispute lifecycle fact. */
    private function recordLifecycleException(object $event,ProviderEventEnvelope $envelope,string $eventType,?int $obligationId):void{
        if(!in_array($eventType,array('refund_failed','chargeback_pending'),true))return;
        $providerKey=(string)$envelope->providerKey();
        $reference=$envelope->evidenceReference()??(string)$envelope->eventReference();
        $digest=CommercialIdempotency::providerReference($providerKey,(string)$reference);
        $offerId=null;$purchaseId=null;$teacherId=null;$studentId=null;
        if($obligationId!==null){
            $context=$this->execution->obligationContext($obligationId);
            if($context){$offerId=(int)$context->offer_id;$purchaseId=$context->purchase_id!==null?(int)$context->purchase_id:null;$teacherId=(int)$context->teacher_id;$studentId=(int)$context->student_id;}
        }
        $this->exceptions->recordAfterFailure(array(
            'reason_code'=>$eventType,'severity'=>'warning',
            'summary'=>$eventType==='refund_failed'
                ?'A provider refund failed; no money was returned and the fact is preserved for reconciliation'
                :'A provider dispute is pending; no chargeback is counted unless the dispute is lost',
            'student_id'=>$studentId,'teacher_id'=>$teacherId,'offer_id'=>$offerId,'purchase_id'=>$purchaseId,
            'obligation_id'=>$obligationId,'fingerprint_value'=>$providerKey.':'.$digest,
        ));
    }

    /** Digest-only identities of the provider objects a verified event names (for later attribution). */
    private function relatedObjectDigests(ProviderEventEnvelope $envelope):array{
        $references=array();
        if($envelope->providerObjectReference()!==null)$references[]=(string)$envelope->providerObjectReference();
        foreach($envelope->relatedObjectReferences() as $reference)$references[]=(string)$reference;
        $digests=array();
        foreach(array_unique($references) as $reference){
            if(trim($reference)==='')continue;
            $digests[PaymentExecutionIdempotency::reference($reference)]=true;
        }
        return array_keys($digests);
    }

    /** Submit the normalised facts to R1 and run the bounded R2 consequence under the worker context. */
    private function translate(object $event,ProviderEventEnvelope $envelope,?int $obligationId,bool $submitUnattributed=false,bool $includeRelatedDigests=true):array{
        $providerMode=$this->providerModeForEvent($event);
        if($providerMode===null)return $this->refusal('unmapped_provider_account');
        $evidenceKind=$this->evidenceKind((string)$envelope->eventType());
        $occurredAt=$envelope->providerOccurredAt()??(string)$event->received_at;
        $canonicalObligationReference=$submitUnattributed?null:$this->canonicalObligationReference($obligationId);
        $financial=in_array((string)$envelope->eventType(),array('refund_recorded','chargeback_recorded'),true);
        $input=array(
            'provider_key'=>(string)$envelope->providerKey(),
            // Refund/dispute evidence is keyed by its own `re_…`/`dp_…` identity so the
            // charge.refunded, refund.created and refund.updated deliveries of one refund converge
            // on one evidence row. Every other event keeps the event id as its evidence reference.
            'provider_reference'=>$envelope->evidenceReference()??(string)$envelope->eventReference(),
            'evidence_kind'=>$evidenceKind,
            'amount_minor'=>$envelope->amountMinor(),'currency'=>$envelope->currency(),
            'provider_occurred_at'=>$occurredAt,
            'obligation_reference'=>$submitUnattributed?null:($canonicalObligationReference??$envelope->obligationReference()),
            'provider_account_reference'=>$envelope->providerAccountReference(),
            'provider_mode'=>$providerMode,
            'evidence_channel'=>'provider_evidence','evidence_at'=>$occurredAt,
            'evidence_reference'=>'dzn_phase_2a2t_event:'.(string)$event->uid,
            'event_uid'=>(string)$event->uid,
        );
        if($financial){
            if($includeRelatedDigests)$input['related_object_digests']=$this->relatedObjectDigests($envelope);
            if(!$submitUnattributed)$input['attribution_source']=$envelope->obligationReference()!==null?'metadata':'mapping';
            $input['provider_account_id']=(int)$event->payment_provider_account_id;
            $verifiedAccountDigest=$this->accountDigest((int)$event->payment_provider_account_id);
            if($verifiedAccountDigest!=='')$input['provider_account_verified_digest']=$verifiedAccountDigest;
            $input['provider_transition_at']=$envelope->eventCreatedAt()??$occurredAt;
            $constraints=array('provider_account_id'=>(int)$event->payment_provider_account_id);
            $metadataReference=$envelope->obligationReference();
            if($metadataReference!==null){
                $constraintId=$this->obligationFor((string)$metadataReference);
                if($constraintId!==null)$constraints['metadata_obligation_id']=$constraintId;
                else $constraints['metadata_obligation_digest']=preg_match('/^[0-9a-f]{64}$/D',(string)$metadataReference)===1?(string)$metadataReference:CommercialIdempotency::obligationReference((string)$metadataReference);
            }
            $input['deferred_constraints']=$constraints;
        }
        $feeContext=$this->feeContext($event,$envelope);
        if($feeContext!==array())$input=array_merge($input,$feeContext);
        $key='dzn_phase_2a2t_evidence:'.(string)$event->uid.':'.$evidenceKind;
        // [C10-2]/[C11-1] The R1 submission is one work unit of the decision operation: the owner must
        // still hold its bounded, unexpired window before it may submit anything to R1, and every statement
        // R1 runs inside its own transaction is fenced by that window, so a generation whose window closes
        // mid-submission commits nothing of it.
        try{
            $result=$this->decisionWorkUnit('r1_evidence_submission',fn():array=>$this->payments->ingest($input,$key));
        }catch(\InvalidArgumentException $e){
            if($financial)return $this->recordUnresolvableFinancialEvent($event,$envelope,$obligationId,$e->getMessage(),$evidenceKind);
            return $this->refusedSubmission($evidenceKind,$obligationId,null,null);
        }
        $processing=(string)($result['processing_state']??'rejected');
        $evidenceId=isset($result['evidence_id'])?(int)$result['evidence_id']:null;
        $purchaseId=isset($result['purchase_id'])&&$result['purchase_id']!==null?(int)$result['purchase_id']:null;
        $recordedObligation=$obligationId??(isset($result['obligation_id'])&&$result['obligation_id']!==null?(int)$result['obligation_id']:null);
        $offerId=isset($result['offer_id'])?(int)$result['offer_id']:null;
        if(($result['conflicting']??false)===true){
            // A materially conflicting delivery must never inherit the recorded row's accepted
            // outcome or run the normal review consequence; its decision records the conflict.
            return $this->conflictDecisionFor($evidenceKind,$offerId,$recordedObligation,$purchaseId,$evidenceId);
        }
        if($financial&&in_array($processing,array('deferred','unmatched'),true)){
            // Retain the verified fact for deterministic reconciliation; the event owes completion
            // (r2 pending) until the retained evidence is accepted or finally rejected.
            return array(
                'decision_state'=>'translated','reason_code'=>'evidence_deferred','evidence_kind'=>$evidenceKind,
                'offer_id'=>$offerId,'obligation_id'=>$recordedObligation,'purchase_id'=>$purchaseId,
                'commercial_evidence_id'=>$evidenceId,'collection_intent_id'=>null,'renewal_cycle_id'=>null,
                'renewal_cycle_state'=>null,'collection_intent_state'=>null,'r2_consequence_state'=>'pending',
                'r2_reason_code'=>'financial_evidence_deferred','execution_command_id'=>null,'recorded_by'=>$this->recordedBy(),
            );
        }
        if($processing!=='accepted')return $this->refusedSubmission($evidenceKind,$recordedObligation,$offerId,$purchaseId,$evidenceId);
        $this->recoverKnownPaymentFee('commercial',$result,$feeContext,$envelope,$providerMode);
        $consequence=$this->consequence((string)$envelope->eventType(),$recordedObligation,$purchaseId,$evidenceId,$occurredAt);
        return array_merge(array(
            'decision_state'=>'translated','reason_code'=>'evidence_submitted','evidence_kind'=>$evidenceKind,
            'offer_id'=>$offerId,'obligation_id'=>$recordedObligation,'purchase_id'=>$purchaseId,'commercial_evidence_id'=>$evidenceId,
            'execution_command_id'=>null,'recorded_by'=>$this->recordedBy(),
        ),$consequence);
    }

    private function introReference(string $reference):bool{
        return preg_match('/^DZN-INTRO-[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/D',trim($reference))===1;
    }

    /**
     * Read the Stripe processing fee when the event names a Charge, PaymentIntent or Balance
     * Transaction. A missing fee is `pending` at the ledger layer, never a reason to reject a payment.
     */
    private function feeContext(object $event,ProviderEventEnvelope $envelope):array{
        $provider=(string)$envelope->providerKey();
        if(!PaymentProviderRegistry::hasFeeReader($provider)||(string)$envelope->eventType()!=='payment_succeeded')return array();
        $references=array();
        foreach($envelope->relatedObjectReferences() as $reference){
            if(str_starts_with($reference,'bt_'))$references['balance_transaction']=$reference;
            elseif(str_starts_with($reference,'ch_'))$references['charge']=$reference;
            elseif(str_starts_with($reference,'pi_'))$references['payment_intent']=$reference;
        }
        if($references===array())return array();
        $fee=PaymentProviderRegistry::feeReader($provider)->read((int)$event->payment_provider_account_id,$references);
        if((string)($fee['state']??'')!=='known'||$fee['fee_minor']===null)return array();
        return array('fee_minor'=>(int)$fee['fee_minor'],'fee_state'=>'known');
    }

    /**
     * A later delivery can name the Stripe fee for a receipt that was first posted while the fee was
     * still pending. Appending that fee leg is best-effort: the verified payment already committed and
     * must not be refused because an ancillary provider lookup is late.
     */
    private function recoverKnownPaymentFee(string $domain,array $result,array $feeContext,ProviderEventEnvelope $envelope,string $providerMode):void{
        if($feeContext===array()||$providerMode!==PaymentProvenance::LIVE||(string)$envelope->currency()!=='AUD')return;
        $obligationId=(int)($result['obligation_id']??0);
        if($obligationId<1)return;
        $prefix=$domain==='intro_payment'?'intro:obligation:':'commercial:obligation:';
        if(function_exists('do_action'))do_action('dzn_finance_cash_known_fee',array(
            'source_domain'=>$domain,'source_uid'=>$prefix.$obligationId,
            'fee_minor'=>(int)$feeContext['fee_minor'],
            'transaction_date'=>(string)$envelope->providerOccurredAt(),
        ));
    }

    /** The verified provider account's mode, or null when the fact cannot prove test or live. */
    private function providerModeForEvent(object $event):?string{
        $account=$this->repository->account((int)$event->payment_provider_account_id);
        $mode=$account?strtolower(trim((string)($account->mode??''))):'';
        return in_array($mode,array('test','live'),true)?$mode:null;
    }

    private function translateIntro(object $event,ProviderEventEnvelope $envelope,string $reference,string $providerMode):array{
        $feeContext=array();
        try{
            $input=array(
                'reference'=>$reference,'provider_key'=>(string)$envelope->providerKey(),
                'event_reference'=>(string)$envelope->eventReference(),'event_kind'=>(string)$envelope->eventType(),
                'amount_minor'=>$envelope->amountMinor(),'currency'=>$envelope->currency(),
                'provider_occurred_at'=>$envelope->providerOccurredAt(),
                'provider_transition_at'=>$envelope->eventCreatedAt()??$envelope->providerOccurredAt(),
                'provider_mode'=>$providerMode,
                // A refund's own `re_…` or dispute's `dp_…` identity dedupes/group lifecycle facts
                // so repeated deliveries can never create a second money consequence.
                'refund_reference'=>$envelope->evidenceReference(),
            );
            $feeContext=$this->feeContext($event,$envelope);
            if($feeContext!==array())$input=array_merge($input,$feeContext);
            $result=(new IntroPaymentService())->recordProviderEvent($input);
        }catch(\InvalidArgumentException){
            return $this->refusal('provider_event_not_authoritative');
        }
        if(empty($result['accepted']))return $this->refusal('provider_event_not_authoritative');
        $introObligationId=isset($result['obligation_id'])?(int)$result['obligation_id']:0;
        if($introObligationId>0&&(string)$envelope->eventType()==='payment_succeeded'){
            $this->linkVerifiedObjects($event,$envelope,$introObligationId,'intro_obligation');
        }
        $this->recoverKnownPaymentFee('intro_payment',$result,$feeContext,$envelope,$providerMode);
        return array(
            'decision_state'=>'translated','reason_code'=>empty($result['idempotent'])?'evidence_submitted':'duplicate_provider_event',
            'evidence_kind'=>$this->evidenceKind((string)$envelope->eventType()),'offer_id'=>null,'obligation_id'=>null,'purchase_id'=>null,
            'commercial_evidence_id'=>null,'collection_intent_id'=>null,'renewal_cycle_id'=>null,'renewal_cycle_state'=>null,
            'collection_intent_state'=>null,'r2_consequence_state'=>'not_applicable','r2_reason_code'=>null,'execution_command_id'=>null,
            'recorded_by'=>$this->recordedBy(),
        );
    }

    /** Preserve a verified financial event whose amount/currency cannot safely enter R1 evidence. */
    private function recordUnresolvableFinancialEvent(object $event,ProviderEventEnvelope $envelope,?int $obligationId,string $error,string $evidenceKind):array{
        $providerKey=(string)$envelope->providerKey();
        $reference=$envelope->evidenceReference()??(string)$envelope->eventReference();
        $providerDigest=CommercialIdempotency::providerReference($providerKey,(string)$reference);
        $code=preg_match('/^[a-z0-9_]{1,64}$/D',$error)===1?$error:'financial_evidence_invalid';
        $amount=$envelope->amountMinor();$currency=$envelope->currency();
        $detail=array('provider_reference_digest'=>$providerDigest,'amount_minor'=>$amount,'currency'=>$currency,'reason_code'=>$code);
        $encoded=function_exists('wp_json_encode')?wp_json_encode($detail):json_encode($detail);
        $offerId=null;$purchaseId=null;$teacherId=null;$studentId=null;
        if($obligationId!==null){
            $context=$this->execution->obligationContext($obligationId);
            if($context){$offerId=(int)$context->offer_id;$purchaseId=$context->purchase_id!==null?(int)$context->purchase_id:null;$teacherId=(int)$context->teacher_id;$studentId=(int)$context->student_id;}
        }
        $this->exceptions->recordAfterFailure(array(
            'reason_code'=>'financial_evidence_unresolvable','severity'=>'error',
            'summary'=>'A verified provider financial event could not be recorded as exact evidence because its amount or currency is invalid/unsupported; it was not discarded and requires finance review',
            'safe_detail'=>is_string($encoded)?$encoded:null,
            'student_id'=>$studentId,'teacher_id'=>$teacherId,'offer_id'=>$offerId,'purchase_id'=>$purchaseId,
            'obligation_id'=>$obligationId,'fingerprint_value'=>$providerKey.':'.$providerDigest,
        ));
        return array(
            'decision_state'=>'observed','reason_code'=>'financial_evidence_unresolvable','evidence_kind'=>$evidenceKind,
            'offer_id'=>$offerId,'obligation_id'=>$obligationId,'purchase_id'=>$purchaseId,'commercial_evidence_id'=>null,
            'collection_intent_id'=>null,'renewal_cycle_id'=>null,'renewal_cycle_state'=>null,'collection_intent_state'=>null,
            'r2_consequence_state'=>'not_applicable','r2_reason_code'=>null,'execution_command_id'=>null,'recorded_by'=>$this->recordedBy(),
        );
    }

    private function refusedSubmission(string $evidenceKind,?int $obligationId,?int $offerId,?int $purchaseId,?int $evidenceId=null):array{
        return array('decision_state'=>'refused','reason_code'=>'provider_event_not_authoritative','evidence_kind'=>$evidenceKind,
            'offer_id'=>$offerId,'obligation_id'=>$obligationId,'purchase_id'=>$purchaseId,'commercial_evidence_id'=>$evidenceId,
            'collection_intent_id'=>null,'renewal_cycle_id'=>null,'renewal_cycle_state'=>null,'collection_intent_state'=>null,
            'r2_consequence_state'=>'not_applicable','r2_reason_code'=>null,'execution_command_id'=>null,'recorded_by'=>$this->recordedBy());
    }

    /**
     * The bounded, ordered, idempotent R2 consequence of §10.1.
     *
     * Step 1 always precedes step 2, both under the same bounded identity, and a cycle that cannot be
     * collected is refused with a controlled reason rather than silently left stranded.
     */
    private function consequence(string $eventType,?int $obligationId,?int $purchaseId,?int $evidenceId,string $occurredAt):array{
        $blank=array('collection_intent_id'=>null,'renewal_cycle_id'=>null,'renewal_cycle_state'=>null,'collection_intent_state'=>null,'r2_consequence_state'=>'not_applicable','r2_reason_code'=>null);
        if(!in_array($eventType,array('payment_succeeded','payment_failed','refund_recorded','chargeback_recorded'),true))return $blank;
        if($obligationId===null)return $blank;
        // Refund and chargeback review is a commercial consequence of accepted evidence, not of a
        // recurring collection intent. A one-off Checkout purchase has no intent and must still
        // produce a routed review case, so this branch precedes the intent lookup.
        if($eventType==='refund_recorded'||$eventType==='chargeback_recorded'){
            if($purchaseId===null||$evidenceId===null)return array_merge($blank,array('r2_consequence_state'=>'refused','r2_reason_code'=>'accepted_payment_evidence_required'));
            $kind=$eventType==='refund_recorded'?'refund':'chargeback';
            $this->refundReview($kind,$obligationId,$purchaseId,$evidenceId,$occurredAt);
            $intent=$this->execution->intentForObligation($obligationId);
            $state=$intent?$this->intentState($intent):$blank;
            return array_merge($state,array('r2_consequence_state'=>'applied','r2_reason_code'=>null));
        }
        $intent=$this->execution->intentForObligation($obligationId);
        if(!$intent)return $blank;
        $intentState=(string)$intent->state;
        $state=$this->intentState($intent);
        if($eventType==='payment_failed'){
            if($intentState!=='submitted')return array_merge($state,array('r2_consequence_state'=>'refused','r2_reason_code'=>'collection_intent_not_submitted'));
            $this->r2($state,'failure',$occurredAt);
            return array_merge($state,array('collection_intent_state'=>'failed','r2_consequence_state'=>'applied','r2_reason_code'=>null));
        }
        // payment_succeeded: confirm the intent, then confirm the cycle, from one decision unit.
        if($intentState==='confirmed'){
            $state['collection_intent_state']='confirmed';
        }elseif($intentState==='submitted'){
            $this->r2($state,'confirm_intent',$occurredAt);
            $state['collection_intent_state']='confirmed';
        }else{
            return array_merge($state,array('r2_consequence_state'=>$intentState==='pending'?'pending':'refused','r2_reason_code'=>'collection_intent_not_submitted'));
        }
        if(in_array($state['renewal_cycle_state'],array('collected','term_bound'),true))return array_merge($state,array('r2_consequence_state'=>'applied','r2_reason_code'=>null));
        if($state['renewal_cycle_state']==='payment_required'){
            $this->r2($state,'confirm_cycle',$occurredAt);
            return array_merge($state,array('renewal_cycle_state'=>'collected','r2_consequence_state'=>'applied','r2_reason_code'=>null));
        }
        return array_merge($state,array('r2_consequence_state'=>'refused','r2_reason_code'=>'renewal_cycle_not_collectable'));
    }

    /** @return array<string,mixed> */
    private function intentState(object $intent):array{
        $cycle=$this->execution->cycleForIntent((int)$intent->id);
        return array('collection_intent_id'=>(int)$intent->id,'renewal_cycle_id'=>$cycle?(int)$cycle->id:(int)$intent->renewal_cycle_id,
            'renewal_cycle_state'=>$cycle?(string)$cycle->state:null,'collection_intent_state'=>(string)$intent->state);
    }

    /**
     * Record and route one provider refund or chargeback review.
     *
     * The evidence is already accepted by R1; this only creates the human review obligation. The
     * deterministic reference makes a redelivered event idempotent, and the service itself returns
     * the existing case for the same evidence rather than creating a second one.
     */
    private function refundReview(string $kind,int $obligationId,int $purchaseId,int $evidenceId,string $occurredAt):void{
        $reference='dzn_phase_2a2t_refund_review:'.$obligationId.':'.$evidenceId.':'.$kind;
        $input=array('purchase_id'=>$purchaseId,'obligation_id'=>$obligationId,'evidence_id'=>$evidenceId,'kind'=>$kind,
            'evidence_channel'=>'provider_evidence','evidence_reference'=>$reference,'evidence_at'=>$occurredAt);
        $this->decisionWorkUnit('r2_'.$kind,fn():array=>(new RefundReviewService())->recordRefundEvidence($input,$reference,true));
    }

    /** Delegate exactly one R2 command with a deterministic, decision-derived key (§10.1 rule 2). */
    private function r2(array $state,string $step,string $occurredAt):void{
        $reference='dzn_phase_2a2t_r2_consequence:'.(int)$state['collection_intent_id'].':'.$step;
        $input=array('evidence_channel'=>'provider_evidence','evidence_reference'=>$reference,'evidence_at'=>$occurredAt,'confirmed'=>true);
        // [C10-2]/[C11-1] Each R2 command is its own work unit: the window is proved and renewed immediately
        // before it and then fences every statement the command runs inside its own transaction, so a
        // generation whose window closes mid-command commits no part of that consequence.
        $this->decisionWorkUnit('r2_'.$step,function()use($step,$state,$input,$reference):void{
            if($step==='confirm_intent'){
                (new CollectionIntentService())->confirm((int)$state['collection_intent_id'],$input,$reference);
            }elseif($step==='confirm_cycle'){
                (new RenewalCycleService())->confirmCollection((int)$state['renewal_cycle_id'],$input,$reference);
            }elseif($step==='failure'){
                $input['failure_reason_code']='provider_payment_failed';
                (new CollectionIntentService())->recordFailure((int)$state['collection_intent_id'],$input,$reference);
            }
        });
    }

    /**
     * Deterministically reconcile retained out-of-order financial evidence for one obligation.
     *
     * Work is bounded and scoped to the target obligation: pending deferred evidence already
     * attributed to it, deferred evidence awaiting settlement, and unmatched evidence whose
     * retained related-object digests name one of this obligation's active provider mappings.
     * A settlement or mapping callback therefore never scans the global backlog.
     *
     * @return array<int,array<string,mixed>>
     */
    public function reconcileDeferredFinancialEvidence(int $obligationId):array{
        if($obligationId<1)return array();
        $payments=new CommercialPaymentRepository();
        $candidates=array();
        foreach($this->repository->pendingFinancialEvidenceForObligation($obligationId,50) as $evidence){
            if(in_array((string)$evidence->processing_state,array('accepted','rejected','reversed'),true))$candidates[(int)$evidence->id]='finalize';
        }
        foreach($payments->deferredFinancialEvidenceForObligation($obligationId,100) as $evidence)$candidates[(int)$evidence->id]='reconcile';
        foreach($payments->unmatchedFinancialEvidenceForObligation($obligationId,100) as $evidence)$candidates[(int)$evidence->id]='reconcile';
        $results=array();
        foreach(array_keys($candidates) as $evidenceId){
            $evidence=$payments->evidence((int)$evidenceId);
            if(!$evidence||!in_array((string)$evidence->evidence_kind,array('refund','chargeback'),true))continue;
            try{
                $state=(string)$evidence->processing_state;
                $mode=$candidates[$evidenceId]??'finalize';
                if($mode==='reconcile'&&in_array($state,array('deferred','unmatched'),true)){
                    $outcome=$this->payments->reconcileFinancialEvidence((int)$evidenceId,$obligationId,'dzn_phase_2a2t_reconcile_financial:'.(int)$evidenceId.':'.$obligationId);
                    $evidence=$payments->evidence((int)$evidenceId)??$evidence;
                }
                $state=(string)$evidence->processing_state;
                if($state==='accepted'){
                    $this->ensureFinancialReview((string)$evidence->evidence_kind,$obligationId,(int)($evidence->purchase_id??0),(int)$evidenceId,(string)($evidence->provider_occurred_at??PaymentExecutionSupport::now()));
                }
                if(in_array($state,array('accepted','rejected','reversed'),true)){
                    $this->completeDeferredFinancialDecisions((int)$evidenceId,$obligationId);
                }
                $results[(int)$evidenceId]=array('evidence_id'=>(int)$evidenceId,'processing_state'=>$state,'reason_code'=>$evidence->reason_code);
            }catch(\Throwable $error){
                $this->recordReconciliationPendingException($obligationId,(int)$evidenceId,$evidence,$error);
                $results[(int)$evidenceId]=array('evidence_id'=>(int)$evidenceId,'processing_state'=>(string)$evidence->processing_state,'error'=>true);
            }
        }
        return $results;
    }

    private function financialReconciliationCursors():array{
        $cursors=function_exists('get_option')?get_option('dzn_financial_reconciliation_cursors',array()):array();
        return is_array($cursors)?$cursors:array();
    }

    private function saveFinancialReconciliationCursors(array $cursors):void{
        if(function_exists('update_option'))update_option('dzn_financial_reconciliation_cursors',$cursors,false);
    }

    /**
     * Bounded maintenance recovery sweep independent of webhook redelivery.
     *
     * Each pass processes a fixed maximum page per category with durable cursors so a large
     * permanent backlog cannot add unbounded synchronous work or starve later rows; the next
     * scheduled pass continues from the cursor and wraps when a page is exhausted.
     *
     * @return array{obligations:int,orphans_completed:int,results:array<int,array<string,mixed>>}
     */
    public function reconcileOutstandingFinancialEvidence():array{
        $payments=new CommercialPaymentRepository();
        $cursors=$this->financialReconciliationCursors();
        $now=PaymentExecutionSupport::now();

        // 1. Bounded page of historical accepted chargeback rows lacking the lifecycle marker.
        $legacyLimit=25;
        $legacyBatch=$payments->legacyAcceptedChargebackEvidence((int)($cursors['legacy']??0),$legacyLimit);
        foreach($legacyBatch as $legacy){
            $obligationId=$legacy->obligation_id===null?0:(int)$legacy->obligation_id;
            $context=$obligationId>0?$this->execution->obligationContext($obligationId):null;
            try{
                $this->exceptions->recordAfterFailure(array(
                    'reason_code'=>'legacy_chargeback_state_unresolved','severity'=>'error',
                    'summary'=>'A legacy accepted chargeback row has no authoritative lifecycle marker; refunds are blocked until finance reviews its state',
                    'student_id'=>$context?(int)$context->student_id:null,
                    'teacher_id'=>$context?(int)$context->teacher_id:null,
                    'offer_id'=>$context?(int)$context->offer_id:null,
                    'purchase_id'=>$context&&$context->purchase_id!==null?(int)$context->purchase_id:null,
                    'obligation_id'=>$obligationId>0?$obligationId:null,
                    'evidence_id'=>(int)$legacy->id,
                    'fingerprint_value'=>'manual_refund:legacy_chargeback:obligation:'.$obligationId,
                ));
            }catch(\Throwable){}
        }
        $cursors['legacy']=count($legacyBatch)<$legacyLimit?0:(int)$legacyBatch[count($legacyBatch)-1]->id;

        // 2. Bounded page of verified events that committed R1 evidence but lost their first
        //    decision before publication; recover the link through retained event_uid metadata.
        $orphanLimit=15;$orphansCompleted=0;
        $orphanBatch=$this->repository->eventsMissingDecision((int)($cursors['orphan']??0),$orphanLimit);
        foreach($orphanBatch as $orphanEvent){
            if((string)($orphanEvent->event_type??'')==='chargeback_reversed'){
                $reversalCommand=$payments->reversalCommandForEvent((int)$orphanEvent->id);
                if($reversalCommand!==null){
                    try{
                        $this->recoverOwedReversalDecision($orphanEvent,$reversalCommand);
                        $orphansCompleted++;
                    }catch(\Throwable $error){
                        try{$this->recordReconciliationPendingException((int)($reversalCommand->obligation_id??0),0,(object)array('id'=>0,'obligation_id'=>$reversalCommand->obligation_id,'processing_state'=>'observed','reason_code'=>'chargeback_reversed'),$error);}catch(\Throwable){}
                    }
                    continue;
                }
            }
            $eventLink=$payments->eventLinkForEventUid((string)$orphanEvent->uid);
            if($eventLink!==null&&(string)$eventLink->result_state==='conflicted'){
                try{
                    $this->recoverOwedConflictDecision($orphanEvent,$eventLink,$payments);
                    $orphansCompleted++;
                }catch(\Throwable $error){
                    try{$this->recordReconciliationPendingException((int)($eventLink->obligation_id??0),$eventLink->result_id===null?0:(int)$eventLink->result_id,(object)array('id'=>$eventLink->result_id,'obligation_id'=>$eventLink->obligation_id,'processing_state'=>'conflicted','reason_code'=>'conflicting_provider_evidence'),$error);}catch(\Throwable){}
                }
                continue;
            }
            $evidenceId=$payments->evidenceIdForEventUid((string)$orphanEvent->uid);
            if($evidenceId===null)continue;
            $evidence=$payments->evidence($evidenceId);
            if(!$evidence||!in_array((string)$evidence->evidence_kind,array('refund','chargeback'),true))continue;
            try{
                $this->recoverOwedFinancialDecision($orphanEvent,$evidence);
                $orphansCompleted++;
            }catch(\Throwable $error){
                try{$this->recordReconciliationPendingException($evidence->obligation_id===null?0:(int)$evidence->obligation_id,$evidenceId,$evidence,$error);}catch(\Throwable){}
            }
        }
        $cursors['orphan']=count($orphanBatch)<$orphanLimit?0:(int)$orphanBatch[count($orphanBatch)-1]->id;

        $obligations=array();

        // 3. Bounded page of deferred obligations.
        $deferredLimit=15;
        $deferredBatch=$payments->deferredFinancialObligationIds((int)($cursors['deferred']??0),$deferredLimit);
        foreach($deferredBatch as $id)$obligations[(int)$id]=true;
        $cursors['deferred']=count($deferredBatch)<$deferredLimit?0:(int)$deferredBatch[count($deferredBatch)-1];

        // 4. Bounded page of pending deferred evidence ids.
        $pendingLimit=15;
        $pendingBatch=$this->repository->pendingFinancialEvidenceIds((int)($cursors['pending']??0),$pendingLimit);
        foreach($pendingBatch as $evidenceId){
            $evidence=$payments->evidence((int)$evidenceId);
            if(!$evidence)continue;
            if($evidence->obligation_id!==null&&(int)$evidence->obligation_id>0){$obligations[(int)$evidence->obligation_id]=true;continue;}
            if(in_array((string)$evidence->processing_state,array('accepted','rejected','reversed'),true)){
                try{$this->completeDeferredFinancialDecisions((int)$evidenceId,0);}catch(\Throwable){}
            }
        }
        $cursors['pending']=count($pendingBatch)<$pendingLimit?0:(int)$pendingBatch[count($pendingBatch)-1];

        // 5. Bounded page of unmatched evidence that can now be attributed through active mappings.
        $unmatchedLimit=50;
        $unmatchedBatch=$payments->unmatchedFinancialEvidence((int)($cursors['unmatched']??0),$unmatchedLimit);
        $capacity=new CommercialCapacityRepository();
        foreach($unmatchedBatch as $evidence){
            $exception=$capacity->latestExceptionForEvidenceReason((int)$evidence->id,'unmatched_payment_evidence');
            if(!$exception||!is_string($exception->safe_detail)||trim($exception->safe_detail)==='')continue;
            $detail=json_decode($exception->safe_detail,true);
            if(!is_array($detail)||empty($detail['related_object_digests'])||!is_array($detail['related_object_digests']))continue;
            $accountId=isset($detail['provider_account_id'])?(int)$detail['provider_account_id']:0;
            if($accountId<1)continue;
            $objects=$this->repository->activeObjectsByReferenceDigests($detail['related_object_digests'],$accountId);
            if($objects===array())continue;
            $ids=array();$ambiguous=false;
            foreach($objects as $mapping){
                try{PaymentExecutionIntegrity::mapping($mapping);}catch(\Throwable){$ambiguous=true;break;}
                if((int)$mapping->payment_provider_account_id!==$accountId){$ambiguous=true;break;}
                if((string)$mapping->canonical_kind==='obligation')$ids[(int)$mapping->canonical_id]=true;
                elseif((string)$mapping->canonical_kind==='collection_intent'){
                    $mapped=$this->repository->obligationForCollectionIntent((int)$mapping->canonical_id);
                    if($mapped===null){$ambiguous=true;break;}
                    $ids[$mapped]=true;
                }else{$ambiguous=true;break;}
            }
            if($ambiguous||count($ids)!==1)continue;
            $target=(int)array_key_first($ids);
            if(isset($detail['metadata_obligation_id'])&&(int)$detail['metadata_obligation_id']!==$target)continue;
            if(isset($detail['metadata_obligation_digest'])){
                $context=$this->execution->obligationContext($target);
                if(!$context||!hash_equals((string)$context->obligation_reference_digest,(string)$detail['metadata_obligation_digest']))continue;
            }
            $obligations[$target]=true;
        }
        $cursors['unmatched']=count($unmatchedBatch)<$unmatchedLimit?0:(int)$unmatchedBatch[count($unmatchedBatch)-1]->id;

        // 6. Bounded page of durable restored-chargeback review retry markers.
        $restoredLimit=25;
        $restoredBatch=$capacity->pendingRestoredReviewExceptions((int)($cursors['restored_review']??0),$restoredLimit);
        foreach($restoredBatch as $restoredException){
            $detail=is_string($restoredException->safe_detail??null)?json_decode((string)$restoredException->safe_detail,true):null;
            if(!is_array($detail))continue;
            $evidenceId=isset($detail['evidence_id'])?(int)$detail['evidence_id']:0;
            if($evidenceId<1)continue;
            try{
                $this->payments->ensureChargebackReviewByEvidence(
                    $evidenceId,
                    isset($detail['offer_id'])&&$detail['offer_id']!==null?(int)$detail['offer_id']:null,
                    isset($detail['obligation_id'])&&$detail['obligation_id']!==null?(int)$detail['obligation_id']:null,
                    isset($detail['purchase_id'])&&$detail['purchase_id']!==null?(int)$detail['purchase_id']:null,
                    isset($detail['occurred_at'])&&is_string($detail['occurred_at'])?$detail['occurred_at']:null
                );
            }catch(\Throwable){}
        }
        $cursors['restored_review']=count($restoredBatch)<$restoredLimit?0:(int)$restoredBatch[count($restoredBatch)-1]->id;

        $this->saveFinancialReconciliationCursors($cursors);
        $results=array();
        foreach(array_keys($obligations) as $obligationId){
            $results[(int)$obligationId]=$this->reconcileDeferredFinancialEvidence((int)$obligationId);
        }
        return array('obligations'=>count($obligations),'orphans_completed'=>$orphansCompleted,'results'=>$results);
    }

    /** Publish the owed decision for an event whose R1 evidence already committed. */
    private function recoverOwedFinancialDecision(object $event,object $evidence):void{
        $evidenceId=(int)$evidence->id;
        $obligationId=$evidence->obligation_id===null?0:(int)$evidence->obligation_id;
        $state=(string)$evidence->processing_state;
        $this->completeDecision($event,function()use($evidence,$evidenceId,$obligationId,$state):array{
            if($state==='accepted'){
                $this->ensureFinancialReview((string)$evidence->evidence_kind,$obligationId,(int)($evidence->purchase_id??0),$evidenceId,(string)($evidence->provider_occurred_at??PaymentExecutionSupport::now()));
                return $this->reconciledDecisionForEvidence($evidence,$obligationId);
            }
            if(in_array($state,array('rejected','reversed'),true))return $this->reconciledDecisionForEvidence($evidence,$obligationId);
            return $this->deferredDecisionForEvidence($evidence,$obligationId);
        },'maintenance_recovery');
    }

    private function recoverOwedReversalDecision(object $event,object $command):void{
        $resultState=(string)$command->result_state;
        $evidenceId=$command->result_id===null?null:(int)$command->result_id;
        $offerId=$command->offer_id===null?null:(int)$command->offer_id;
        $obligationId=$command->obligation_id===null?null:(int)$command->obligation_id;
        $purchaseId=$command->purchase_id===null?null:(int)$command->purchase_id;
        if(CommercialPaymentService::chargebackReversalOutcome(array('state'=>$resultState))==='conflicted'){
            $decision=$this->conflictDecisionFor('chargeback',$offerId,$obligationId,$purchaseId,$evidenceId);
        }else{
            $decision=array('decision_state'=>'observed','reason_code'=>'chargeback_reversed','evidence_kind'=>'chargeback',
                'offer_id'=>$offerId,'obligation_id'=>$obligationId,'purchase_id'=>$purchaseId,'commercial_evidence_id'=>$evidenceId,
                'collection_intent_id'=>null,'renewal_cycle_id'=>null,'renewal_cycle_state'=>null,'collection_intent_state'=>null,
                'r2_consequence_state'=>'not_applicable','r2_reason_code'=>null,'execution_command_id'=>null,'recorded_by'=>$this->recordedBy());
        }
        $this->completeDecision($event,static fn():array=>$decision,'maintenance_reversal_recovery');
        if($evidenceId!==null&&$evidenceId>0){
            try{$this->payments->ensureChargebackReviewByEvidence($evidenceId,$offerId,$obligationId,$purchaseId);}catch(\Throwable){}
        }
    }

    /** Publish the terminal conflict decision for an event whose own delivery conflicted and lost its append. */
    private function recoverOwedConflictDecision(object $event,object $link,CommercialPaymentRepository $payments):void{
        $evidenceId=$link->result_id===null?null:(int)$link->result_id;
        $evidence=$evidenceId!==null?$payments->evidence($evidenceId):null;
        $evidenceKind=$evidence?($evidence->evidence_kind===null?null:(string)$evidence->evidence_kind):null;
        $offerId=$link->offer_id!==null?(int)$link->offer_id:($evidence&&$evidence->offer_id!==null?(int)$evidence->offer_id:null);
        $obligationId=$link->obligation_id!==null?(int)$link->obligation_id:($evidence&&$evidence->obligation_id!==null?(int)$evidence->obligation_id:null);
        $purchaseId=$link->purchase_id!==null?(int)$link->purchase_id:($evidence&&$evidence->purchase_id!==null?(int)$evidence->purchase_id:null);
        $decision=$this->conflictDecisionFor($evidenceKind,$offerId,$obligationId,$purchaseId,$evidenceId);
        $this->completeDecision($event,static fn():array=>$decision,'maintenance_conflict_recovery');
    }

    /**
     * Terminal conflict for a delivery whose own verified facts conflicted with already-recorded
     * evidence. Unlike the supplemental changed-body conflict (`conflicting_provider_event`), this
     * row is the event's terminal decision and is never excluded from the decision timeline.
     */
    private function conflictDecisionFor(?string $evidenceKind,?int $offerId,?int $obligationId,?int $purchaseId,?int $evidenceId):array{
        return array('decision_state'=>'conflicted','reason_code'=>'conflicting_provider_evidence','evidence_kind'=>$evidenceKind,
            'offer_id'=>$offerId,'obligation_id'=>$obligationId,'purchase_id'=>$purchaseId,'commercial_evidence_id'=>$evidenceId,
            'collection_intent_id'=>null,'renewal_cycle_id'=>null,'renewal_cycle_state'=>null,'collection_intent_state'=>null,
            'r2_consequence_state'=>'not_applicable','r2_reason_code'=>null,'execution_command_id'=>null,'recorded_by'=>$this->recordedBy());
    }

    private function deferredDecisionForEvidence(object $evidence,int $obligationId):array{
        $kind=(string)$evidence->evidence_kind;
        $obligation=$evidence->obligation_id!==null?(int)$evidence->obligation_id:($obligationId>0?$obligationId:null);
        $context=$obligation!==null?$this->execution->obligationContext($obligation):null;
        $offerId=$evidence->offer_id!==null?(int)$evidence->offer_id:($context?(int)$context->offer_id:null);
        $purchaseId=$evidence->purchase_id!==null?(int)$evidence->purchase_id:($context&&$context->purchase_id!==null?(int)$context->purchase_id:null);
        return array('decision_state'=>'translated','reason_code'=>'evidence_deferred','evidence_kind'=>$kind,
            'offer_id'=>$offerId,'obligation_id'=>$obligation,'purchase_id'=>$purchaseId,
            'commercial_evidence_id'=>(int)$evidence->id,'collection_intent_id'=>null,'renewal_cycle_id'=>null,
            'renewal_cycle_state'=>null,'collection_intent_state'=>null,'r2_consequence_state'=>'pending',
            'r2_reason_code'=>'financial_evidence_deferred','execution_command_id'=>null,'recorded_by'=>$this->recordedBy());
    }

    /** Durable count of non-money financial lifecycle decisions for diagnostics. */
    public function financialLifecycleStates():array{
        PaymentExecutionSupport::requireCapability(self::VIEW_CAPABILITY);
        $counts=array('refund_pending'=>0,'refund_failed'=>0,'chargeback_pending'=>0,'chargeback_reversed'=>0,'evidence_deferred'=>0);
        foreach($this->repository->allDecisions() as $decision){
            $reason=(string)$decision->reason_code;
            if(isset($counts[$reason]))$counts[$reason]++;
        }
        return $counts;
    }

    /** Ensure one idempotent routed refund/chargeback review case exists for accepted evidence. */
    private function ensureFinancialReview(string $kind,int $obligationId,int $purchaseId,int $evidenceId,string $occurredAt):void{
        if(!in_array($kind,array('refund','chargeback'),true)||$purchaseId<1||$obligationId<1||$evidenceId<1)return;
        $reference='dzn_phase_2a2t_refund_review:'.$obligationId.':'.$evidenceId.':'.$kind;
        $input=array('purchase_id'=>$purchaseId,'obligation_id'=>$obligationId,'evidence_id'=>$evidenceId,'kind'=>$kind,
            'evidence_channel'=>'provider_evidence','evidence_reference'=>$reference,'evidence_at'=>$occurredAt===''?PaymentExecutionSupport::now():$occurredAt);
        $service=new RefundReviewService();
        if(PaymentExecutionWorkerContext::active()){
            $service->recordRefundEvidence($input,$reference,true);
            return;
        }
        $service->recordRefundEvidence($input,$reference,false);
    }

    /** Complete the pending deferred decision(s) once the retained evidence reached a final state. */
    private function completeDeferredFinancialDecisions(int $evidenceId,int $obligationId):void{
        $eventIds=$this->repository->pendingDecisionEventIdsForEvidence($evidenceId);
        if($eventIds===array())return;
        $payments=new CommercialPaymentRepository();
        $evidence=$payments->evidence($evidenceId);
        if(!$evidence)return;
        foreach($eventIds as $eventId){
            $event=$this->repository->event((int)$eventId);
            if(!$event)continue;
            $decision=$this->reconciledDecisionForEvidence($evidence,$obligationId);
            $this->completeDecision($event,static fn():array=>$decision,'reconciled');
        }
    }

    private function reconciledDecisionForEvidence(object $evidence,int $obligationId):array{
        $evidenceId=(int)$evidence->id;
        $kind=(string)$evidence->evidence_kind;
        $state=(string)$evidence->processing_state;
        $obligation=$evidence->obligation_id===null?($obligationId>0?$obligationId:null):(int)$evidence->obligation_id;
        $context=$obligation!==null?$this->execution->obligationContext($obligation):null;
        $offerId=$evidence->offer_id!==null?(int)$evidence->offer_id:($context?(int)$context->offer_id:null);
        $purchaseId=$evidence->purchase_id!==null?(int)$evidence->purchase_id:($context&&$context->purchase_id!==null?(int)$context->purchase_id:null);
        $base=array('evidence_kind'=>$kind,'offer_id'=>$offerId,'obligation_id'=>$obligation,'purchase_id'=>$purchaseId,
            'commercial_evidence_id'=>$evidenceId,'collection_intent_id'=>null,'renewal_cycle_id'=>null,
            'renewal_cycle_state'=>null,'collection_intent_state'=>null,'execution_command_id'=>null,'recorded_by'=>null);
        if($state==='accepted'){
            $intent=$obligation!==null?$this->execution->intentForObligation($obligation):null;
            if($intent)$base=array_merge($base,$this->intentState($intent));
            return array_merge($base,array('decision_state'=>'translated','reason_code'=>'evidence_reconciled',
                'r2_consequence_state'=>'applied','r2_reason_code'=>null));
        }
        return array_merge($base,array('decision_state'=>'refused','reason_code'=>'evidence_rejected',
            'r2_consequence_state'=>'refused','r2_reason_code'=>'financial_evidence_rejected'));
    }

    private function recordReconciliationPendingException(int $obligationId,int $evidenceId,object $evidence,\Throwable $error):void{
        try{
            $context=$this->execution->obligationContext($obligationId);
            $this->exceptions->recordAfterFailure(array(
                'reason_code'=>'financial_reconciliation_pending','severity'=>'error',
                'summary'=>'Retained refund/chargeback evidence could not be reconciled automatically; it remains visible for retry/review',
                'student_id'=>$context?(int)$context->student_id:null,'teacher_id'=>$context?(int)$context->teacher_id:null,
                'offer_id'=>$context?(int)$context->offer_id:null,
                'purchase_id'=>$context&&$context->purchase_id!==null?(int)$context->purchase_id:null,
                'obligation_id'=>$obligationId>=1?$obligationId:null,'evidence_id'=>$evidenceId,
                'fingerprint_value'=>'reconcile:'.$obligationId.':'.$evidenceId,
            ));
        }catch(\Throwable){
            if(function_exists('do_action'))do_action('dzn_financial_reconciliation_failed',$obligationId,$evidenceId,get_class($error));
        }
    }

    private function refusal(string $reason,string $state='refused'):array{
        return array('decision_state'=>$state,'reason_code'=>$reason,'evidence_kind'=>null,'offer_id'=>null,'obligation_id'=>null,
            'purchase_id'=>null,'commercial_evidence_id'=>null,'collection_intent_id'=>null,'renewal_cycle_id'=>null,
            'renewal_cycle_state'=>null,'collection_intent_state'=>null,'r2_consequence_state'=>'not_applicable','r2_reason_code'=>null,
            'execution_command_id'=>null,'recorded_by'=>$this->recordedBy());
    }

    private function recordReceipt(string $providerKey,?int $accountId,string $selector,string $rawBody,?string $signature,string $state,?string $reason,string $keyVersion,string $source,string $now):int{
        $this->repository->begin();
        try{
            $receiptId=$this->repository->insertReceipt(array(
                'uid'=>Identifier::uid(),'provider_key'=>$providerKey===''?'unknown':$providerKey,
                'payment_provider_account_id'=>$accountId,'account_selector_digest'=>$selector===''?null:PaymentExecutionIdempotency::accountSelector($selector),
                'request_digest'=>PaymentExecutionIdempotency::payloadDigest($rawBody),
                'signature_digest'=>$signature===null?null:PaymentExecutionIdempotency::signature($signature),
                'signature_key_version'=>$keyVersion===''?null:$keyVersion,'verification_state'=>$state,
                'refusal_reason_code'=>$reason,'source_digest'=>$source===''?null:PaymentExecutionIdempotency::source($source),
                'body_bytes'=>strlen($rawBody),'received_at'=>$now,'created_at'=>$now,'created_by'=>null,
            ));
            $this->repository->commit();
        }catch(\Throwable $e){
            $this->repository->rollback();
            throw $e;
        }
        return $receiptId;
    }
    private function outcome(string $reason):array{
        return array('status'=>self::statusFor($reason),'verification_state'=>'refused','reason_code'=>$reason,'receipt_id'=>null);
    }
    private function factDigest(string $providerKey,string $eventReferenceDigest,ProviderEventEnvelope $envelope,?string $eventTypeOverride=null):string{
        return PaymentExecutionIdempotency::eventFact(array(
            'provider_key'=>$providerKey,'event_reference_digest'=>$eventReferenceDigest,
            'event_type'=>$eventTypeOverride??(string)$envelope->eventType(),'raw_type_digest'=>PaymentExecutionIdempotency::rawType((string)$envelope->rawType()),
            'payload_digest'=>(string)$envelope->payloadDigest(),'provider_occurred_at'=>$envelope->providerOccurredAt(),
            'amount_minor'=>$envelope->amountMinor(),'currency'=>$envelope->currency(),
            'obligation_reference_digest'=>$envelope->obligationReference()===null?null:PaymentExecutionIdempotency::reference((string)$envelope->obligationReference()),
        ));
    }
    private function selectorOf(object $event,object $receipt):string{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $reference=(string)$wpdb->get_var($wpdb->prepare("SELECT reference_code FROM {$p}payment_provider_accounts WHERE id=%d",(int)$event->payment_provider_account_id));
        return $reference;
    }
    private function obligationFor(string $obligationReference):?int{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $digest=CommercialIdempotency::obligationReference($obligationReference);
        $id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_offer_obligations WHERE obligation_reference_digest=%s",$digest));
        // Older Checkout sessions carried the already-keyed obligation digest in Stripe metadata.
        // Accept that exact immutable value without re-hashing it; new sessions carry the raw
        // offer:sequence reference and resolve through the normal branch above.
        if($id<1&&preg_match('/^[a-f0-9]{64}$/D',$obligationReference)===1){
            $id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_offer_obligations WHERE obligation_reference_digest=%s",$obligationReference));
        }
        return $id>0?$id:null;
    }

    /** The canonical raw offer:sequence reference for one obligation, used as R1 input. */
    private function canonicalObligationReference(?int $obligationId):?string{
        if($obligationId===null||$obligationId<1)return null;
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $row=$wpdb->get_row($wpdb->prepare(
            "SELECT offer.uid, obligation.obligation_sequence FROM {$p}commercial_offer_obligations obligation INNER JOIN {$p}commercial_offers offer ON offer.id=obligation.offer_id WHERE obligation.id=%d",
            $obligationId
        ));
        return $row?((string)$row->uid.':'.(int)$row->obligation_sequence):null;
    }
    private function accountDigest(int $accountId):string{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        return (string)$wpdb->get_var($wpdb->prepare("SELECT account_reference_digest FROM {$p}payment_provider_accounts WHERE id=%d",$accountId));
    }
    /**
     * Record the PaymentIntent/Charge identities a verified Checkout Session names.
     *
     * Only a Checkout Session is authoritative enough to create a mapping from an inbound event:
     * its exact local row, mode and obligation have already been proved, and its PaymentIntent is
     * the identity future refunds and disputes attribute through. A bare `payment_intent.succeeded`
     * event is never allowed to move an object onto an obligation from metadata alone. The writer
     * is idempotent and refuses to rewrite an existing mapping; a conflict is left for attribution
     * to see.
     */
    private function linkVerifiedObjects(object $event,ProviderEventEnvelope $envelope,?int $obligationId,string $canonicalKind='obligation'):void{
        if($obligationId===null||$obligationId<1)return;
        if((string)$envelope->eventType()!=='payment_succeeded')return;
        $origin=(string)($envelope->providerObjectReference()??'');
        if($canonicalKind==='obligation'&&!str_starts_with($origin,'cs_'))return;
        if($canonicalKind==='intro_obligation'&&!str_starts_with($origin,'cs_')&&!str_starts_with($origin,'pi_'))return;
        $accountId=(int)$event->payment_provider_account_id;
        $references=array();
        if($origin!=='')$references[]=$origin;
        foreach($envelope->relatedObjectReferences() as $reference)$references[]=(string)$reference;
        $seen=array();
        foreach($references as $reference){
            $kind=$this->providerObjectKind($reference);
            if($kind===null)continue;
            $digest=PaymentExecutionIdempotency::reference($reference);
            $identity=$kind.':'.$digest;
            if(isset($seen[$identity]))continue;
            $seen[$identity]=true;
            (new PaymentProviderObjectService())->linkVerifiedEvent(array(
                'provider_account_id'=>$accountId,'object_kind'=>$kind,'canonical_kind'=>$canonicalKind,
                'canonical_id'=>$obligationId,'object_reference'=>$reference,'source_reference'=>(string)$envelope->eventReference(),
            ),'dzn_phase_2a2t_link_verified_object:'.(string)$event->uid.':'.$kind.':'.$digest);
        }
    }
    /** Only the two object kinds a payment event can safely attribute: an intent or a charge. */
    private function providerObjectKind(string $reference):?string{
        if(str_starts_with($reference,'pi_'))return 'intent';
        if(str_starts_with($reference,'ch_'))return 'charge';
        return null;
    }
    /** Run the refusal exception write under the bounded worker principal, including unauthenticated webhooks. */
    private function refuseIntroAttributedFactUnderWorker(object $event,ProviderEventEnvelope $envelope,string $reason):array{
        if(PaymentExecutionSupport::workerPrincipalId()<1)return $this->refusal('payment_worker_principal_required');
        try{
            return $this->worker->run(fn():array=>$this->refuseIntroAttributedFact($event,$envelope,$reason));
        }catch(\RuntimeException $e){
            if($e->getMessage()==='payment_worker_principal_required')return $this->refusal('payment_worker_principal_required');
            throw $e;
        }
    }

    /**
     * Refuse a verified introductory refund/dispute/lifecycle fact without discarding its only
     * operator-visible trace. The event carries no canonical obligation/evidence row in this branch,
     * so a fingerprint-keyed controlled exception preserves the digest, amount, currency and refusal
     * reason while repeating deliveries converge on the same open row. Raw provider references are
     * never stored.
     */
    private function refuseIntroAttributedFact(object $event,ProviderEventEnvelope $envelope,string $reason):array{
        $eventType=(string)$envelope->eventType();
        $financial=in_array($eventType,array('refund_recorded','chargeback_recorded'),true);
        $lifecycle=in_array($eventType,array('refund_pending','refund_failed','chargeback_pending','chargeback_reversed'),true);
        if($financial||$lifecycle){
            $providerKey=(string)$envelope->providerKey();
            $reference=$envelope->evidenceReference()??(string)$envelope->eventReference();
            $providerDigest=CommercialIdempotency::providerReference($providerKey,(string)$reference);
            $detail=array(
                'provider_reference_digest'=>$providerDigest,'event_type'=>$eventType,
                'refusal_reason'=>$reason,'amount_minor'=>$envelope->amountMinor(),
                'currency'=>$envelope->currency(),'authority'=>'intro_payment',
            );
            $encoded=function_exists('wp_json_encode')?wp_json_encode($detail):json_encode($detail);
            $this->exceptions->recordAfterFailure(array(
                'reason_code'=>'ambiguous_obligation_attribution',// controlled vocabulary for unattributable payment facts
                'severity'=>$financial?'error':'warning',
                'summary'=>$financial
                    ?'A verified introductory refund or chargeback could not be attributed safely; no money or exposure was changed and Finance review is required'
                    :'A verified introductory payment lifecycle event could not be attributed safely; it was preserved for Finance review',
                'safe_detail'=>is_string($encoded)?$encoded:null,
                'fingerprint_value'=>$providerKey.':'.$providerDigest.':'.$eventType,
            ));
        }
        return $this->refusal($reason);
    }

    /**
     * Resolve a refund/dispute event to an introductory payment obligation through exact
     * provider-object mappings created by the verified introductory payment.
     *
     * Related Charge/PaymentIntent identities are scoped to the event's active provider account;
     * a mapping on another account, conflicting targets, metadata for a different authority or a
     * missing/foreign introductory obligation is refused rather than guessed.
     *
     * @return array{refusal:?string,reference:?string}
     */
    private function introMappingAttribution(object $event,ProviderEventEnvelope $envelope):array{
        $accountId=(int)$event->payment_provider_account_id;
        $account=$this->repository->account($accountId);
        if(!$account||(string)($account->provider_key??'')!==(string)$envelope->providerKey())return array('refusal'=>'unmapped_provider_account','reference'=>null);
        $references=array();
        $objectReference=$envelope->providerObjectReference();
        if($objectReference!==null)$references[]=(string)$objectReference;
        foreach($envelope->relatedObjectReferences() as $reference)$references[]=(string)$reference;
        $digests=array();
        foreach(array_unique($references) as $reference){
            if(trim((string)$reference)==='')continue;
            $digests[PaymentExecutionIdempotency::reference((string)$reference)]=true;
        }
        if($digests===array())return array('refusal'=>null,'reference'=>null);
        // An introductory mapping on another provider account proves the object belongs elsewhere:
        // never fall through into commercial unmatched-evidence intake for a conflicting account.
        $all=$this->repository->activeObjectsByReferenceDigests(array_keys($digests),null);
        $introOnOtherAccount=false;
        foreach($all as $mapping){
            try{PaymentExecutionIntegrity::mapping($mapping);}catch(\Throwable){return array('refusal'=>'ambiguous_obligation_attribution','reference'=>null);}
            if((int)$mapping->payment_provider_account_id!==$accountId&&(string)$mapping->canonical_kind==='intro_obligation')$introOnOtherAccount=true;
        }
        if($introOnOtherAccount)return array('refusal'=>'ambiguous_obligation_attribution','reference'=>null);
        $introIds=array();$otherCanonical=false;
        foreach($all as $mapping){
            if((int)$mapping->payment_provider_account_id!==$accountId)continue;
            $kind=(string)$mapping->canonical_kind;
            if($kind==='intro_obligation'){$introIds[(int)$mapping->canonical_id]=true;continue;}
            // Non-intro mappings on related objects are only a mixed-relation conflict when this
            // event also names an introductory mapping. A commercial-only mapping set must continue
            // through commercial attribution/retention unchanged.
            $otherCanonical=true;
        }
        if($introIds===array())return array('refusal'=>null,'reference'=>null);
        if($otherCanonical||count($introIds)!==1)return array('refusal'=>'ambiguous_obligation_attribution','reference'=>null);
        if($envelope->obligationReference()!==null)return array('refusal'=>'ambiguous_obligation_attribution','reference'=>null);
        $introId=(int)array_key_first($introIds);
        global $wpdb;$table=$wpdb->prefix.'dzn_';
        $obligation=$wpdb->get_row($wpdb->prepare(
            "SELECT id,reference_code,provider_key,currency FROM {$table}intro_payment_obligations WHERE id=%d LIMIT 1",
            $introId
        ));
        if(!$obligation||(string)$obligation->provider_key!==(string)$envelope->providerKey())return array('refusal'=>'unmapped_provider_object','reference'=>null);
        $mode=(string)($account->mode??'');
        $payment=$wpdb->get_row($wpdb->prepare(
            "SELECT id FROM {$table}intro_payment_events WHERE intro_obligation_id=%d AND provider_key=%s AND provider_mode=%s AND event_kind='payment_succeeded' AND result_state='accepted' LIMIT 1",
            $introId,(string)$envelope->providerKey(),$mode
        ));
        if(!$payment)return array('refusal'=>'unmapped_provider_account','reference'=>null);
        return array('refusal'=>null,'reference'=>(string)$obligation->reference_code);
    }

    /**
     * Resolve attribution through the event object and the objects it names.
     *
     * The event object is the primary identity; related PaymentIntent/Charge identities are used
     * only when the event object has no local mapping (a refund has no intent metadata) or when
     * they agree with it. Distinct canonical obligations are always refused as ambiguous.
     *
     * @return array{refusal:?string,obligation_id:?int}
     */
    private function attributionFor(object $event,ProviderEventEnvelope $envelope,?int $obligationId):array{
        $accountId=(int)$event->payment_provider_account_id;
        $objectReference=$envelope->providerObjectReference();
        $eventAccount=$this->repository->account($accountId);
        $eventMode=$eventAccount?(string)$eventAccount->mode:'';
        if($objectReference!==null){
            $checkoutMode=StripeProviderMode::modeFromCheckoutReference($objectReference);
            $isCheckoutSession=(string)$event->provider_key==='stripe'
                &&$checkoutMode!==null
                &&in_array((string)$envelope->eventType(),array('payment_succeeded','payment_failed','payment_requires_action'),true);
            if($isCheckoutSession){
                if($checkoutMode!==$eventMode)return array('refusal'=>'unmapped_provider_object','obligation_id'=>$obligationId);
                return array('refusal'=>$this->checkoutSessionAttribution($objectReference,$obligationId,$eventMode),'obligation_id'=>$obligationId);
            }
        }
        $references=array();
        if($objectReference!==null)$references[]=$objectReference;
        foreach($envelope->relatedObjectReferences() as $reference)$references[]=(string)$reference;
        $owned=array();
        foreach(array_unique($references) as $reference){
            foreach($this->repository->activeObjectsByReferenceDigest($accountId,PaymentExecutionIdempotency::reference($reference)) as $mapping){
                PaymentExecutionIntegrity::mapping($mapping);
                if((string)$mapping->state!=='linked')continue;
                $ownedId=$this->canonicalObligation($mapping);
                if($ownedId!==null)$owned[$ownedId]=true;
            }
        }
        if($owned===array()){
            if($objectReference!==null)return array('refusal'=>$this->objectAttribution($accountId,$objectReference,$obligationId),'obligation_id'=>$obligationId);
            return array('refusal'=>null,'obligation_id'=>$obligationId);
        }
        if(count($owned)>1)return array('refusal'=>'ambiguous_obligation_attribution','obligation_id'=>$obligationId);
        $ownedId=(int)array_key_first($owned);
        if($obligationId!==null&&$obligationId!==$ownedId)return array('refusal'=>'ambiguous_obligation_attribution','obligation_id'=>$obligationId);
        return array('refusal'=>null,'obligation_id'=>$obligationId??$ownedId);
    }

    /**
     * [C8-2] Exact provider-object-to-obligation attribution (§10 rule 1).
     *
     * The event's own provider object must carry **exactly one active mapping**, and the canonical
     * obligation that mapping already owns must be exactly the obligation the event resolved:
     *
     * - an absent mapping, or a historical (`superseded`/`detached`) one, is never authority and is
     *   refused with `unmapped_provider_object`;
     * - more than one active candidate — the provider-side unique index is kind-scoped — is refused as
     *   ambiguous rather than arbitrated;
     * - a mapping whose canonical row owns a different obligation (or owns none while the event names
     *   one) can never submit evidence for the obligation the event names; it is refused with
     *   `ambiguous_obligation_attribution`. A signed event for an object linked to one canonical row can
     *   therefore never settle, or attempt to settle, an obligation that mapping does not own.
     *
     * Returns the controlled refusal reason, or null when the attribution is exact. An event that names no
     * obligation and an object whose mapping owns none are compatible: neither claims an attribution, so
     * R1's own routing (§10 rule 1, `unmatched_payment_evidence`) decides what the evidence is worth.
     */
    private function objectAttribution(int $accountId,string $objectReference,?int $obligationId):?string{
        $candidates=$this->repository->activeObjectsByReferenceDigest($accountId,PaymentExecutionIdempotency::reference($objectReference));
        if(count($candidates)!==1)return $candidates===array()?'unmapped_provider_object':'ambiguous_obligation_attribution';
        $mapping=$candidates[0];
        PaymentExecutionIntegrity::mapping($mapping);
        if((string)$mapping->state!=='linked')return 'unmapped_provider_object';
        return $this->canonicalObligation($mapping)===$obligationId?null:'ambiguous_obligation_attribution';
    }
    /** A Checkout Session is attributable only through the exact locally stored session digest and mode. */
    private function checkoutSessionAttribution(string $sessionReference,?int $obligationId,string $eventMode):?string{
        if($obligationId===null)return 'ambiguous_obligation_attribution';
        $matches=$this->checkoutSessions->byProviderReferenceDigest('stripe',PaymentExecutionIdempotency::reference($sessionReference));
        if(count($matches)!==1)return $matches===array()?'unmapped_provider_object':'ambiguous_obligation_attribution';
        $session=$matches[0];
        // Historical rows installed before Schema 060 carry the safe default `test`; a live event can
        // therefore never be attributed to a historical test Checkout Session.
        if(isset($session->provider_mode)&&(string)$session->provider_mode!==$eventMode)return 'unmapped_provider_object';
        return (int)$session->obligation_id===$obligationId?null:'ambiguous_obligation_attribution';
    }
    /** The one R1 obligation an active mapping already owns, or null when it owns none ([C8-2]). */
    private function canonicalObligation(object $mapping):?int{
        return match((string)$mapping->canonical_kind){
            'obligation'=>(int)$mapping->canonical_id,
            'collection_intent'=>$this->repository->obligationForCollectionIntent((int)$mapping->canonical_id),
            default=>null,
        };
    }
    private function isStale(?int $obligationId,?string $occurredAt):bool{
        if($obligationId===null||$occurredAt===null)return false;
        $settlement=$this->execution->settlementForObligation($obligationId);
        return $settlement&&(string)$settlement->settled_at>$occurredAt;
    }
    private function evidenceKind(string $eventType):string{
        return match($eventType){
            'payment_succeeded'=>'success','payment_failed'=>'failure','payment_requires_action'=>'attempt',
            'refund_recorded','refund_pending','refund_failed'=>'refund',
            'chargeback_recorded','chargeback_pending','chargeback_reversed'=>'chargeback',
            'mandate_recorded'=>'mandate',default=>'attempt',
        };
    }
    private function recordedBy():?int{
        $id=PaymentExecutionSupport::workerPrincipalId();
        return $id>0?$id:null;
    }
    private function activeSigningKeyVersion(string $providerKey,int $accountId,string $mode):string{
        $row=(new PaymentSecretRepository())->activeSecret($providerKey,'webhook_signing_secret',$accountId,$mode);
        return $row?(string)$row->key_version:'';
    }
    private function signatureHeader(array $headers):?string{
        foreach($headers as $name=>$value)if(strtolower((string)$name)==='stripe-signature')return (string)$value;
        return null;
    }
    private function receiptView(object $receipt):array{
        return array('receipt_id'=>(int)$receipt->id,'provider_key'=>(string)$receipt->provider_key,
            'payment_provider_account_id'=>$receipt->payment_provider_account_id===null?null:(int)$receipt->payment_provider_account_id,
            'verification_state'=>(string)$receipt->verification_state,'refusal_reason_code'=>$receipt->refusal_reason_code,
            'signature_key_version'=>$receipt->signature_key_version,'body_bytes'=>(int)$receipt->body_bytes,'received_at'=>(string)$receipt->received_at);
    }
    private function eventView(object $event):array{
        return array('event_id'=>(int)$event->id,'provider_key'=>(string)$event->provider_key,
            'payment_provider_account_id'=>(int)$event->payment_provider_account_id,'event_type'=>(string)$event->event_type,
            'provider_occurred_at'=>$event->provider_occurred_at,'received_at'=>(string)$event->received_at);
    }
    private function decisionView(object $decision):array{
        return array('decision_id'=>(int)$decision->id,'decision_sequence'=>(int)$decision->decision_sequence,
            'decision_state'=>(string)$decision->decision_state,'reason_code'=>$decision->reason_code,
            'evidence_kind'=>$decision->evidence_kind,'obligation_id'=>$decision->obligation_id===null?null:(int)$decision->obligation_id,
            'purchase_id'=>$decision->purchase_id===null?null:(int)$decision->purchase_id,
            'collection_intent_id'=>$decision->collection_intent_id===null?null:(int)$decision->collection_intent_id,
            'renewal_cycle_id'=>$decision->renewal_cycle_id===null?null:(int)$decision->renewal_cycle_id,
            'renewal_cycle_state'=>$decision->renewal_cycle_state,'collection_intent_state'=>$decision->collection_intent_state,
            'r2_consequence_state'=>(string)$decision->r2_consequence_state,'r2_reason_code'=>$decision->r2_reason_code,
            'recorded_by'=>$decision->recorded_by===null?null:(int)$decision->recorded_by,'decided_at'=>(string)$decision->decided_at);
    }
}
