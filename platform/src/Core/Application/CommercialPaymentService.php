<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\Finance\RefundEvidencePolicy;
use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalContinuationRepository,CommercialAuthorityRepository,CommercialPaymentRepository};
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Provider-neutral payment evidence, obligation settlement and purchase acceptance authority.
 *
 * A provider is only a source of evidence. Nothing here trusts a browser redirect, success page,
 * button click or client-supplied amount: acceptance requires verified evidence attributed to one
 * exact Platform-issued obligation, matching that obligation's amount and currency, whose
 * provider-confirmed occurrence instant falls inside the offer window. Financial settlement and
 * academic effectiveness are deliberately distinct: an obligation may be settled while its tranche
 * remains academically ineffective until every lower-sequence obligation is settled.
 */
final class CommercialPaymentService {
    private const CAPABILITY='dzn_ingest_commercial_payment_evidence';
    public function __construct(
        private ?CommercialAuthorityRepository $repository=null,
        private ?CommercialPaymentRepository $payments=null,
        private ?CommercialExceptionService $exceptions=null,
        private ?CanonicalContinuationRepository $continuations=null
    ){
        $this->repository??=new CommercialAuthorityRepository();
        $this->payments??=new CommercialPaymentRepository();
        $this->exceptions??=new CommercialExceptionService();
        $this->continuations??=new CanonicalContinuationRepository();
    }

    /** Serialize one provider reference's financial lifecycle (acceptance vs reversal) before any transaction. */
    public function ingest(array $input,string $key):array{
        $providerKey=strtolower(trim((string)($input['provider_key']??'')));
        $providerReference=trim((string)($input['provider_reference']??''));
        $kind=(string)($input['evidence_kind']??'');
        if(in_array($kind,array('refund','chargeback'),true)&&$providerKey!==''&&$providerReference!==''){
            $lockKey='financial:'.$providerKey.':'.CommercialIdempotency::providerReference($providerKey,$providerReference);
            $capacity=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
            $lock=$capacity->acquireNamedLock($lockKey);
            try{return $this->ingestLocked($input,$key);}
            finally{$capacity->releaseNamedLock($lock);}
        }
        return $this->ingestLocked($input,$key);
    }

    /** Ingest one provider evidence fact. Duplicate evidence converges; it never settles twice. */
    private function ingestLocked(array $input,string $key):array{
        CommercialSupport::requireCapability(self::CAPABILITY);
        $actor=CommercialSupport::actor();
        $providerKey=strtolower(trim((string)($input['provider_key']??'')));
        if(preg_match('/^[a-z0-9_]{1,32}$/D',$providerKey)!==1)throw new \InvalidArgumentException('Controlled provider key required');
        $providerReference=trim((string)($input['provider_reference']??''));
        if($providerReference==='')throw new \InvalidArgumentException('Provider evidence reference required');
        $providerDigest=CommercialIdempotency::providerReference($providerKey,$providerReference);
        $kind=(string)($input['evidence_kind']??'');
        if(!in_array($kind,CommercialRule::EVIDENCE_KINDS,true))throw new \InvalidArgumentException('Controlled evidence kind required');
        // Provenance is recorded, never guessed. An unproven fact is refused instead of being
        // labelled live; historical rows are the only rows that may carry `unknown`.
        $providerMode=PaymentProvenance::storedMode((string)($input['provider_mode']??''));
        if($providerMode===PaymentProvenance::UNKNOWN)throw new \InvalidArgumentException('Controlled payment provenance required');
        $amount=($input['amount_minor']??null)===null||$input['amount_minor']===''?null:CommercialSupport::amount($input['amount_minor'],'Exact minor-unit amount required');
        $currency=($input['currency']??null)===null||$input['currency']===''?null:CommercialRule::currency((string)$input['currency']);
        if(($amount===null)!==($currency===null))throw new \InvalidArgumentException('Exact amount and explicit currency must be supplied together');
        if($currency===null&&(string)($input['currency']??'')!=='')throw new \InvalidArgumentException('Supported currency required');
        $occurredAt=($input['provider_occurred_at']??null)===null||$input['provider_occurred_at']===''?null:CommercialSupport::utc($input['provider_occurred_at'],'Valid provider occurrence time required');
        if($kind==='success'&&($amount===null||$occurredAt===null))throw new \InvalidArgumentException('Successful evidence requires an exact amount and its provider occurrence time');
        $feeState=(string)($input['fee_state']??(array_key_exists('fee_minor',$input)&&$input['fee_minor']!==null?'known':($providerKey==='stripe'?'pending':'known')));
        if(!in_array($feeState,array('known','pending'),true))throw new \InvalidArgumentException('Controlled payment fee state required');
        $fee=$feeState==='known'?($input['fee_minor']??null)===null||$input['fee_minor']===''?0:CommercialSupport::amount($input['fee_minor'],'Exact minor-unit fee required'):null;
        if($fee!==null&&$amount!==null&&$fee>$amount)throw new \InvalidArgumentException('Payment fee cannot exceed the payment amount');
        if($occurredAt!==null&&$occurredAt>gmdate('Y-m-d H:i:s',time()+300))throw new \InvalidArgumentException('Provider occurrence time cannot be in the future');
        $obligationReference=trim((string)($input['obligation_reference']??''));
        $obligationDigest=$obligationReference===''?null:CommercialIdempotency::obligationReference($obligationReference);
        $accountReference=trim((string)($input['provider_account_reference']??''));
        $accountDigest=$accountReference===''?null:CommercialIdempotency::evidence($accountReference);
        $evidence=CommercialSupport::evidence($input);
        $relatedDigests=$this->relatedObjectDigests($input['related_object_digests']??array());
        $providerAccountId=isset($input['provider_account_id'])&&is_numeric($input['provider_account_id'])?max(0,(int)$input['provider_account_id']):0;
        $transitionAt=null;
        if(isset($input['provider_transition_at'])&&is_string($input['provider_transition_at'])&&trim($input['provider_transition_at'])!==''){
            $transitionAt=CommercialSupport::utc($input['provider_transition_at'],'Valid provider transition time required');
        }
        $deferredConstraints=(isset($input['deferred_constraints'])&&is_array($input['deferred_constraints']))?$this->deferredConstraints($input['deferred_constraints']):array();
        $attributionSource='';
        if(isset($input['attribution_source'])){
            $candidate=is_string($input['attribution_source'])?trim($input['attribution_source']):'';
            if(!in_array($candidate,array('metadata','mapping'),true))throw new \InvalidArgumentException('commercial_attribution_source_invalid');
            $attributionSource=$candidate;
        }
        if($attributionSource!=='')$deferredConstraints['attribution_source']=$attributionSource;
        if($providerAccountId>0)$deferredConstraints['provider_account_id']=$providerAccountId;
        if($transitionAt!==null)$deferredConstraints['transition_at']=$transitionAt;
        $eventUid=null;
        if(isset($input['event_uid'])&&is_string($input['event_uid'])&&preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D',$input['event_uid'])===1){
            $eventUid=$input['event_uid'];$deferredConstraints['event_uid']=$eventUid;
        }
        $verifiedAccountDigest=null;
        if(isset($input['provider_account_verified_digest'])&&is_string($input['provider_account_verified_digest'])&&preg_match('/^[0-9a-f]{64}$/D',$input['provider_account_verified_digest'])===1){
            $verifiedAccountDigest=$input['provider_account_verified_digest'];
            if($accountReference!==''&&!hash_equals($verifiedAccountDigest,\Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::reference($accountReference))){
                throw new \InvalidArgumentException('commercial_evidence_account_conflict');
            }
            $deferredConstraints['provider_account_verified_digest']=$verifiedAccountDigest;
        }
        $now=CommercialSupport::now();

        $obligation=$obligationDigest===null?null:$this->repository->obligationByReferenceDigest($obligationDigest);
        $offer=$obligation===null?null:$this->repository->offer((int)$obligation->offer_id);
        // A replay is idempotent ONLY when every immutable provider fact is identical; a null value is
        // part of the identity. A material difference is preserved and routed, never rewritten.
        $factDigest=CommercialIdempotency::providerFact(array(
            'provider_key'=>$providerKey,'provider_reference_digest'=>$providerDigest,'evidence_kind'=>$kind,
            'amount_minor'=>$amount,'currency'=>$currency,'obligation_reference_digest'=>$obligationDigest,
            'provider_occurred_at'=>$occurredAt,'provider_account_digest'=>$accountDigest,
            'offer_id'=>$offer!==null?(int)$offer->id:null,'obligation_id'=>$obligation!==null?(int)$obligation->id:null,
        ));
        $existing=$this->payments->evidenceByProviderReference($providerKey,$providerDigest);
        if($existing){
            // A verified lost dispute proves the authoritative lifecycle state of a quarantined
            // pre-lifecycle accepted chargeback row, but only when every immutable fact matches.
            if($kind==='chargeback'&&$this->isLegacyAcceptedChargeback($existing)&&hash_equals((string)$existing->evidence_fact_digest,$factDigest)){
                $outcome=$this->resolveLegacyChargebackWithVerifiedLoss($existing,$factDigest,$offer,$obligation,$providerKey,$providerDigest,$actor,$now,$providerAccountId,$transitionAt,$eventUid);
                if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,(int)$existing->id,$offer,$obligation,null,$actor,($outcome['conflicting']??false)===true);
                return $outcome;
            }
            // Verified refund/chargeback evidence retained before mapping or settlement is
            // re-evaluated deterministically once the canonical obligation/settlement is available.
            if($this->isDeferredFinancialEvidence($existing,$kind)){
                if(!$this->financialFactsMatch($existing,$providerKey,$providerDigest,$kind,$amount,$currency,$occurredAt,$accountDigest)){
                    $outcome=$this->recordFinancialConflict($existing,$offer,$obligation,$providerKey,$providerDigest);
                    if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,(int)$existing->id,$offer,$obligation,null,$actor,true);
                    return $outcome;
                }
                if($obligation===null||$offer===null){
                    if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,(int)$existing->id,null,null,null,$actor);
                    return $this->evidenceOutcome($existing);
                }
                $outcome=$this->reconcileFinancialEvidence((int)$existing->id,(int)$obligation->id,'dzn_phase_2a2t_reconcile_ingest:'.$providerDigest.':'.(int)$obligation->id);
                if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,(int)$existing->id,$offer,$obligation,null,$actor,($outcome['conflicting']??false)===true);
                return $outcome;
            }
            // Every duplicate-evidence path compares the recorded immutable fact identity through
            // the one canonical recovery boundary: identical facts converge, a material difference
            // is preserved and routed.
            $outcome=$this->convergeExistingEvidence($existing,$factDigest,$offer,$obligation,$providerKey,$providerDigest,false);
            if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,(int)$existing->id,$offer,$obligation,null,$actor,($outcome['conflicting']??false)===true);
            // A replayed settlement must still trigger deferred reconciliation (ordinary replay once
            // returned before the post-commit seam and could strand acknowledged evidence).
            if($kind==='success'&&(string)$existing->processing_state==='accepted'&&$existing->obligation_id!==null&&($outcome['conflicting']??false)!==true){
                $this->afterSettlementCommit((int)$existing->obligation_id);
            }
            return $outcome;
        }
        if($obligation===null||$offer===null){
            // Unattributable evidence is never guessed: it is preserved and routed for reconciliation.
            $outcome=$this->recordUnattributed($input,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,$providerMode,$relatedDigests,$deferredConstraints,$eventUid);
            if($eventUid!==null&&!empty($outcome['evidence_id'])&&empty($outcome['conflicting']))$this->recordFinancialEventEvidenceLink($eventUid,(int)$outcome['evidence_id'],$offer,$obligation,null,$actor);
            return $outcome;
        }
        $studentId=(int)$offer->beneficiary_student_id;
        $digest=CommercialSupport::keyString($key);
        $payload=CommercialIdempotency::payload(array(
            'domain'=>CommercialRule::DOMAIN,'operation'=>'ingest_payment_evidence','provider_key'=>$providerKey,
            'provider_reference_digest'=>$providerDigest,'evidence_kind'=>$kind,'amount_minor'=>$amount,'currency'=>$currency,
            'obligation_id'=>(int)$obligation->id,'provider_occurred_at'=>$occurredAt,'evidence_reference_digest'=>$evidence['digest'],
        ));
        $this->repository->begin();
        try{
            if($winner=$this->repository->command($digest)){$result=$this->replay($winner,$payload);$this->repository->commit();return $result;}
            $this->repository->lockAccountRoot($studentId,$actor);
            $offer=$this->repository->offer((int)$offer->id,true);
            $obligation=$this->repository->obligation((int)$obligation->id,true);
            if(!$offer||!$obligation)throw new \InvalidArgumentException('commercial_obligation_required');
            // The owning mutation boundary proves the authoritative cross-authority aggregate — and
            // that each immutable pricing snapshot still exactly corresponds to its locked source —
            // before any redemption, adjustment consumption, evidence acceptance, settlement,
            // purchase, entitlement or funding truth is created.
            CommercialLineageValidator::assertForOffer($offer,true,$this->repository);
            if(in_array($kind,array('refund','chargeback'),true)&&$relatedDigests!==array()&&$providerAccountId>0&&!$this->mappingDigestsMatchObligation($relatedDigests,$providerAccountId,(int)$obligation->id)){
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,(string)$obligation->obligation_reference_digest,$accountDigest,$evidence,$actor,$now,'ambiguous_obligation_attribution',$providerMode,$eventUid,true);
            }
            if($kind!=='success'){
                $outcome=$this->recordNonSettlement($offer,$obligation,$kind,$providerKey,$providerDigest,$factDigest,$amount,$currency,$occurredAt,$accountDigest,$evidence,$digest,$payload,$actor,$now,$providerMode,$providerAccountId,$transitionAt,$eventUid,$verifiedAccountDigest,$relatedDigests,$deferredConstraints);
                if($eventUid!==null&&!empty($outcome['evidence_id']))$this->recordFinancialEventEvidenceLink($eventUid,(int)$outcome['evidence_id'],$offer,$obligation,null,$actor,($outcome['conflicting']??false)===true);
                return $outcome;
            }
            // A continuation closed by booking cancellation, decline or another terminal decision
            // can never accept a delayed payment silently. The verified evidence is preserved and
            // routed to a commercial exception; no settlement, purchase or entitlement is created.
            if($this->continuationClosed($offer)){
                $this->repository->commit();
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,'payment_after_booking_closure',$providerMode,$eventUid);
            }

            // Exact, provider-neutral acceptance checks. Nothing here can be influenced by a client.
            if(!in_array((string)$offer->state,array('issued','accepted'),true)){
                $this->repository->commit();
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,'invalid_or_expired_offer',$providerMode,$eventUid);
            }
            // The offer window bounds the initial checkout only. An accepted commitment remains
            // collectable for its later obligations even after that original hold.
            if((string)$offer->state==='issued'&&$offer->expires_at!==null&&$occurredAt!==null&&\Delnavazan\Platform\Core\Application\EmergencySuspensionService::deadlinePassed((string)$offer->expires_at,$occurredAt,false)){
                $this->repository->commit();
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,'late_payment_after_offer_window',$providerMode,$eventUid);
            }
            if((int)$obligation->amount_minor!==(int)$amount){
                $this->repository->commit();
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,'amount_mismatch',$providerMode,$eventUid);
            }
            if((string)$obligation->currency!==(string)$currency){
                $this->repository->commit();
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,'currency_mismatch',$providerMode,$eventUid);
            }
            $settlement=$this->payments->settlementForObligation((int)$obligation->id,true);
            if($settlement){
                $this->repository->commit();
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,'conflicting_payment_evidence',$providerMode,$eventUid);
            }
            $purchase=$this->repository->purchaseByOffer((int)$offer->id,true);
            $evidenceId=$this->payments->insertEvidence(array(
                'uid'=>Identifier::uid(),'reference_code'=>null,'provider_key'=>$providerKey,'provider_account_digest'=>$accountDigest,'provider_mode'=>$providerMode,
                'evidence_reference_digest'=>$providerDigest,'evidence_fact_digest'=>$factDigest,'evidence_kind'=>$kind,'amount_minor'=>$amount,'currency'=>$currency,
                'obligation_reference_digest'=>$obligationDigest,'provider_occurred_at'=>$occurredAt,'ingested_at'=>$now,
                'processing_state'=>'accepted','reason_code'=>null,'offer_id'=>(int)$offer->id,
                'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,
                'created_at'=>$now,'created_by'=>$actor,
            ));
            do_action('dzn_phase_2a2r1_after_evidence_insert',$evidenceId);
            $result=$this->settleAcceptedEvidence($offer,$obligation,$evidenceId,$purchase,(int)$amount,(string)$currency,(string)$occurredAt,$digest,$payload,$actor,$now,$providerMode,true,$fee,$feeState);
            if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,$evidenceId,$offer,$obligation,$purchase,$actor);
            $this->repository->commit();
            $this->afterSettlementCommit((int)$obligation->id);
            return $result;
        }catch(\Throwable$e){
            $this->repository->rollback();
            $constraint=$this->repository->duplicate($e)??$this->payments->duplicate($e);
            if($constraint==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replay($winner,$payload);
            // A concurrent duplicate of the same provider reference converges on the recorded fact:
            // identical facts are idempotent, a material difference is preserved and routed.
            if(in_array($constraint,array('provider_reference','evidence_id'),true)){
                $recorded=$this->payments->evidenceByProviderReference($providerKey,$providerDigest);
                if($recorded){
                    $outcome=$this->convergeExistingEvidence($recorded,$factDigest,$offer,$obligation,$providerKey,$providerDigest,false);
                    if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,(int)$recorded->id,$offer,$obligation,null,$actor,($outcome['conflicting']??false)===true);
                    return $outcome;
                }
            }
            throw $e;
        }
    }


    /**
     * Accept a fully discounted offer whose authorised amount due is exactly zero.
     *
     * The caller owns the surrounding commercial transaction, has locked the account root and has
     * proved that the offer belongs to the acting Student. One internal `promotion` evidence row and
     * one zero-value settlement per obligation are written, so purchase, entitlement, funding and
     * activation derive exactly as they do for verified provider evidence. No provider charge is
     * created and no provider boundary is bypassed.
     *
     * @return array<string,mixed>
     */
    public function settleZeroValueOffer(object $offer,string $key,int $actor,string $now):array{
        $offerId=(int)$offer->id;
        if($offerId<1||(int)$offer->amount_due_minor!==0)throw new \InvalidArgumentException('commercial_zero_value_offer_required');
        if($this->continuationClosed($offer))throw new \InvalidArgumentException('payment_after_booking_closure');
        if((string)$offer->state!=='issued')throw new \InvalidArgumentException('commercial_zero_value_offer_not_payable');
        $obligations=$this->repository->obligationsForOffer($offerId,true);
        if(!$obligations)throw new \InvalidArgumentException('commercial_obligation_required');
        $benefitsConsumed=$offer->promotion_id!==null&&$this->repository->redemptionForOffer($offerId)!==null;
        $result=null;
        foreach($obligations as $obligation){
            $sequence=(int)$obligation->obligation_sequence;
            $providerKey='platform';
            $reference='promotion-zero:'.(string)$offer->uid.':'.$sequence;
            $providerDigest=CommercialIdempotency::providerReference($providerKey,$reference);
            $existing=$this->payments->evidenceByProviderReference($providerKey,$providerDigest,true);
            if($existing){$result=$this->evidenceOutcome($existing);continue;}
            $obligationDigest=(string)$obligation->obligation_reference_digest;
            $purchase=$this->repository->purchaseByOffer($offerId,true);
            $factDigest=CommercialIdempotency::providerFact(array(
                'provider_key'=>$providerKey,'provider_reference_digest'=>$providerDigest,'evidence_kind'=>'promotion',
                'amount_minor'=>0,'currency'=>(string)$offer->currency,'obligation_reference_digest'=>$obligationDigest,
                'provider_occurred_at'=>$now,'provider_account_digest'=>null,'offer_id'=>$offerId,'obligation_id'=>(int)$obligation->id,
            ));
            $evidenceId=$this->payments->insertEvidence(array(
                'uid'=>Identifier::uid(),'reference_code'=>null,'provider_key'=>$providerKey,'provider_account_digest'=>null,'provider_mode'=>PaymentProvenance::PLATFORM,
                'evidence_reference_digest'=>$providerDigest,'evidence_fact_digest'=>$factDigest,'evidence_kind'=>'promotion',
                'amount_minor'=>0,'currency'=>(string)$offer->currency,'obligation_reference_digest'=>$obligationDigest,
                'provider_occurred_at'=>$now,'ingested_at'=>$now,'processing_state'=>'accepted','reason_code'=>null,
                'offer_id'=>$offerId,'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,
                'created_at'=>$now,'created_by'=>$actor,
            ));
            $digest=CommercialSupport::keyString($key.':zero:'.$sequence);
            $payload=CommercialIdempotency::payload(array(
                'domain'=>CommercialRule::DOMAIN,'operation'=>'settle_zero_value','offer_id'=>$offerId,
                'obligation_id'=>(int)$obligation->id,'amount_minor'=>0,'currency'=>(string)$offer->currency,
                'occurred_at'=>$now,
            ));
            // Re-read after the previous iteration may have accepted the offer and created the
            // purchase/entitlement. The commercial benefits are consumed once per offer.
            $current=$this->repository->offer($offerId,true);
            if(!$current)throw new \InvalidArgumentException('commercial_offer_required');
            $purchase=$this->repository->purchaseByOffer($offerId,true);
            $result=$this->settleAcceptedEvidence($current,$obligation,$evidenceId,$purchase,0,(string)$offer->currency,$now,$digest,$payload,$actor,$now,PaymentProvenance::PLATFORM,!$benefitsConsumed);
            $benefitsConsumed=true;
        }
        if($result===null)throw new \RuntimeException('commercial_zero_value_settlement_required');
        return $result;
    }

    /**
     * Settle one accepted evidence row and materialise its purchase/entitlement truth.
     * The caller owns the surrounding transaction and commit.
     *
     * @return array<string,mixed>
     */
    private function settleAcceptedEvidence(object $offer,object $obligation,int $evidenceId,?object $purchase,int $amount,string $currency,string $occurredAt,string $digest,string $payload,int $actor,string $now,string $providerMode,bool $consumeBenefits=true,?int $fee=null,?string $feeState=null):array{
        // Central defence-in-depth: every settlement entry path (provider ingestion, unmatched
        // repair, zero-value promotion) must refuse a closed continuation before money truth.
        if($this->continuationClosed($offer))throw new \InvalidArgumentException('payment_after_booking_closure');
        $feeState=$feeState??($providerMode===PaymentProvenance::LIVE?'pending':'known');
        $studentId=(int)$offer->beneficiary_student_id;
        // Accepted purchase convergence is the ONLY boundary at which the accepted offer's
        // commercial benefits are consumed. Offer issuance merely snapshots them.
        if($consumeBenefits)$this->consumeBenefits($offer,$occurredAt,$now,$actor);
        $this->payments->insertSettlement(array(
            'uid'=>Identifier::uid(),'obligation_id'=>(int)$obligation->id,'evidence_id'=>$evidenceId,'provider_mode'=>$providerMode,
            'amount_minor'=>$amount,'currency'=>$currency,'settled_at'=>$now,
            'created_at'=>$now,'created_by'=>$actor,
        ));
        $purchaseId=$purchase?(int)$purchase->id:$this->createPurchase($offer,$evidenceId,$occurredAt,$now,$actor);
        $this->payments->updateEvidenceAttribution($evidenceId,array('purchase_id'=>$purchaseId));
        $this->payments->insertFact(array(
            'uid'=>Identifier::uid(),'purchase_id'=>$purchaseId,'evidence_id'=>$evidenceId,'obligation_id'=>(int)$obligation->id,'provider_mode'=>$providerMode,
            'amount_minor'=>$amount,'currency'=>$currency,'occurred_at'=>$occurredAt,'recorded_at'=>$now,
            'created_at'=>$now,'created_by'=>$actor,
        ));
        do_action('dzn_phase_2a2r1_after_settlement',$purchaseId);
        if($amount>0&&$currency==='AUD'&&PaymentProvenance::isLiveRevenue($providerMode)){
            if(function_exists('do_action'))do_action('dzn_finance_cash_student_payment',array(
                'source_uid'=>'commercial:obligation:'.(int)$obligation->id,
                'gross_minor'=>$amount,
                'fee_minor'=>$fee,
                'fee_state'=>$feeState,
                'transaction_date'=>substr($occurredAt,0,10),
                'description'=>'Student payment · Offer #'.(int)$offer->id.' · Obligation #'.(int)$obligation->id,
                'category'=>'Student payments',
            ));
        }
        $entitlementId=$this->ensureEntitlement($purchaseId,$offer,$now,$actor);
        if((string)$offer->state!=='accepted')$this->repository->updateOfferState((int)$offer->id,(int)$offer->offer_version,array('state'=>'accepted','updated_at'=>$now,'updated_by'=>$actor));
        if((string)$offer->source_kind==='direct_term')do_action('dzn_direct_term_after_entitlement_issued',$entitlementId,(int)$offer->id,(int)$offer->anchor_term_id);
        $this->repository->insertCommand(array(
            'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'ingest_payment_evidence',
            'command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>$studentId,'teacher_id'=>(int)$offer->teacher_id,
            'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,'purchase_id'=>$purchaseId,'entitlement_id'=>$entitlementId,
            'result_state'=>'settled','result_id'=>$evidenceId,'created_at'=>$now,'created_by'=>$actor,
        ));
        $status=$this->funding()->obligationStatus((int)$offer->id);
        if($obligation->obligation_sequence>1&&!$status['prerequisites_satisfied']){
            $this->exceptions->recordWithinTransaction(array(
                'reason_code'=>CommercialRule::RECONCILIATION_SIGNAL_PREREQUISITE,'severity'=>'info',
                'summary'=>'Instalment settled before its predecessor; academic funding stays blocked',
                'student_id'=>$studentId,'offer_id'=>(int)$offer->id,'purchase_id'=>$purchaseId,
                'obligation_id'=>(int)$obligation->id,'evidence_id'=>$evidenceId,'teacher_id'=>(int)$offer->teacher_id,
                'fingerprint_value'=>$purchaseId.':'.(int)$obligation->obligation_sequence,
            ));
        }
        return array(
            'evidence_id'=>$evidenceId,'processing_state'=>'accepted','reason_code'=>null,
            'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,'obligation_sequence'=>(int)$obligation->obligation_sequence,
            'purchase_id'=>$purchaseId,'entitlement_id'=>$entitlementId,
            'effective_sessions'=>$this->funding()->effectiveSessions((int)$offer->id),
            'created'=>true,
        );
    }

    /**
     * Attribute an exact unmatched provider evidence row and settle it.
     *
     * This is intentionally narrower than a generic evidence edit: the provider facts
     * (reference, amount, currency, occurrence and account digest) are immutable and must match the
     * canonical obligation exactly. Only the missing obligation/offer attribution is corrected, and
     * the existing open exception is resolved in the same transaction.
     *
     * @return array<string,mixed>
     */
    public function repairUnmatchedEvidence(string $providerReference,string $obligationReference,string $accountReference,string $occurredAt,int $amount,string $currency,string $key,string $providerMode=''):array{
        CommercialSupport::requireCapability(self::CAPABILITY);
        $actor=CommercialSupport::actor();
        $now=CommercialSupport::now();
        $repairMode=trim($providerMode)===''?PaymentProvenance::UNKNOWN:PaymentProvenance::storedMode($providerMode);
        if(!in_array($repairMode,array(PaymentProvenance::LIVE,PaymentProvenance::TEST,PaymentProvenance::UNKNOWN),true))throw new \InvalidArgumentException('Controlled provider mode required');
        if(trim($providerReference)===''||trim($obligationReference)===''||trim($accountReference)===''||trim($key)==='')throw new \InvalidArgumentException('commercial_evidence_repair_required');
        $providerKey='stripe';
        $kind='success';
        $providerDigest=CommercialIdempotency::providerReference($providerKey,$providerReference);
        $obligationDigest=CommercialIdempotency::obligationReference($obligationReference);
        $accountDigest=CommercialIdempotency::evidence($accountReference);
        $occurredAt=CommercialSupport::utc($occurredAt,'Valid provider occurrence time required');
        if($amount<1)throw new \InvalidArgumentException('Exact minor-unit amount required');
        $currency=CommercialRule::currency($currency);
        $digest=CommercialSupport::keyString($key);
        $payload=CommercialIdempotency::payload(array(
            'domain'=>CommercialRule::DOMAIN,'operation'=>'ingest_payment_evidence','repair_unmatched'=>true,
            'provider_key'=>$providerKey,'provider_reference_digest'=>$providerDigest,
            'obligation_reference_digest'=>$obligationDigest,'amount_minor'=>$amount,'currency'=>$currency,
            'provider_occurred_at'=>$occurredAt,'provider_account_digest'=>$accountDigest,
        ));
        $this->repository->begin();
        try{
            if($winner=$this->repository->command($digest)){$result=$this->replay($winner,$payload);$this->repository->commit();return $result;}
            $evidence=$this->payments->evidenceByProviderReference($providerKey,$providerDigest,true);
            if(!$evidence)throw new \InvalidArgumentException('commercial_evidence_required');
            if((string)$evidence->processing_state!=='unmatched'||(string)$evidence->reason_code!=='unmatched_payment_evidence')throw new \InvalidArgumentException('commercial_evidence_not_unmatched');
            if((string)$evidence->provider_key!==$providerKey||(string)$evidence->evidence_kind!==$kind
                ||(int)$evidence->amount_minor!==$amount||(string)$evidence->currency!==$currency
                ||(string)$evidence->provider_occurred_at!==$occurredAt
                ||!hash_equals((string)$evidence->provider_account_digest,$accountDigest))throw new \InvalidArgumentException('commercial_evidence_conflict');
            $recordedMode=(string)($evidence->provider_mode??PaymentProvenance::UNKNOWN);
            if($recordedMode!==PaymentProvenance::UNKNOWN&&$repairMode!==PaymentProvenance::UNKNOWN&&$recordedMode!==$repairMode)throw new \InvalidArgumentException('commercial_evidence_conflict');
            $settlementMode=$recordedMode===PaymentProvenance::UNKNOWN?$repairMode:$recordedMode;
            $obligation=$this->repository->obligationByReferenceDigest($obligationDigest);
            $offer=$obligation?$this->repository->offer((int)$obligation->offer_id):null;
            if(!$obligation||!$offer)throw new \InvalidArgumentException('commercial_obligation_required');
            $studentId=(int)$offer->beneficiary_student_id;
            $this->repository->lockAccountRoot($studentId,$actor);
            $offer=$this->repository->offer((int)$offer->id,true);
            $obligation=$this->repository->obligation((int)$obligation->id,true);
            if(!$offer||!$obligation)throw new \InvalidArgumentException('commercial_obligation_required');
            CommercialLineageValidator::assertForOffer($offer,true,$this->repository);
            $factDigest=CommercialIdempotency::providerFact(array(
                'provider_key'=>$providerKey,'provider_reference_digest'=>$providerDigest,'evidence_kind'=>$kind,
                'amount_minor'=>$amount,'currency'=>$currency,'obligation_reference_digest'=>$obligationDigest,
                'provider_occurred_at'=>$occurredAt,'provider_account_digest'=>$accountDigest,
                'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
            ));
            if($this->continuationClosed($offer)){
                $purchase=$this->repository->purchaseByOffer((int)$offer->id,true);
                $capacityRepository=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
                $unmatchedException=$capacityRepository->openExceptionForEvidence((int)$evidence->id);
                $this->payments->updateEvidenceAttribution((int)$evidence->id,array(
                    'evidence_fact_digest'=>$factDigest,'obligation_reference_digest'=>$obligationDigest,
                    'provider_mode'=>$settlementMode,
                    'processing_state'=>'rejected','reason_code'=>'payment_after_booking_closure','ingested_at'=>$now,
                    'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
                ));
                $this->exceptions->recordWithinTransaction(array(
                    'reason_code'=>'payment_after_booking_closure','severity'=>'error',
                    'summary'=>'A verified payment arrived after its continuation was closed; it is preserved as evidence for finance review and never reactivates the booking',
                    'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
                    'obligation_id'=>(int)$obligation->id,'evidence_id'=>(int)$evidence->id,'teacher_id'=>(int)$offer->teacher_id,
                    'fingerprint_value'=>$providerKey.':'.$providerDigest,
                ));
                if($unmatchedException){
                    $capacityRepository->resolveException((int)$unmatchedException->id,'open','resolved',$now,$actor,'Provider evidence rejected because the continuation was already closed');
                }
                $this->repository->insertCommand(array(
                    'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'ingest_payment_evidence',
                    'command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>(int)$offer->beneficiary_student_id,
                    'teacher_id'=>(int)$offer->teacher_id,'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
                    'purchase_id'=>$purchase?(int)$purchase->id:null,'result_state'=>'rejected','result_id'=>(int)$evidence->id,
                    'created_at'=>$now,'created_by'=>$actor,
                ));
                $this->repository->commit();
                $outcome=$this->evidenceOutcome($this->payments->evidence((int)$evidence->id));
                $outcome['rejected']=true;$outcome['repaired']=false;
                return $outcome;
            }
            if(!in_array((string)$offer->state,array('issued','accepted'),true))throw new \InvalidArgumentException('invalid_or_expired_offer');
            if((string)$offer->state==='issued'&&$offer->expires_at!==null&&\Delnavazan\Platform\Core\Application\EmergencySuspensionService::deadlinePassed((string)$offer->expires_at,$occurredAt,false))throw new \InvalidArgumentException('late_payment_after_offer_window');
            if((int)$obligation->amount_minor!==$amount||(string)$obligation->currency!==$currency)throw new \InvalidArgumentException('commercial_evidence_conflict');
            if($this->payments->settlementForObligation((int)$obligation->id,true))throw new \InvalidArgumentException('conflicting_payment_evidence');
            $this->payments->updateEvidenceAttribution((int)$evidence->id,array(
                'evidence_fact_digest'=>$factDigest,'obligation_reference_digest'=>$obligationDigest,
                'provider_mode'=>$settlementMode,
                'processing_state'=>'accepted','reason_code'=>null,'ingested_at'=>$now,
                'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
            ));
            $purchase=$this->repository->purchaseByOffer((int)$offer->id,true);
            $result=$this->settleAcceptedEvidence($offer,$obligation,(int)$evidence->id,$purchase,$amount,$currency,$occurredAt,$digest,$payload,$actor,$now,$settlementMode);
            $capacityRepository=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
            $exception=$capacityRepository->openExceptionForEvidence((int)$evidence->id);
            if($exception)$capacityRepository->resolveException((int)$exception->id,'open','resolved',$now,$actor,'Provider evidence attributed during reviewed reconciliation');
            $this->repository->commit();
            $this->afterSettlementCommit((int)$obligation->id);
            $result['repaired']=true;
            return $result;
        }catch(\Throwable$e){
            $this->repository->rollback();
            $constraint=$this->repository->duplicate($e)??$this->payments->duplicate($e);
            if($constraint==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replay($winner,$payload);
            throw $e;
        }
    }

    /**
     * Align an accepted evidence ingestion instant with the already-recorded settlement instant.
     *
     * This is a narrow repair for evidence accepted before a reconciliation settlement existed. It
     * changes only the platform ingestion timestamp, never the provider reference, amount, currency,
     * occurrence instant or account digest, and re-proves the settlement/fact/purchase linkage.
     *
     * @return array<string,mixed>
     */
    public function alignAcceptedEvidenceIngestionTime(int $evidenceId,string $key):array{
        CommercialSupport::requireCapability(self::CAPABILITY);
        $actor=CommercialSupport::actor();
        $now=CommercialSupport::now();
        if($evidenceId<1||trim($key)==='')throw new \InvalidArgumentException('commercial_evidence_repair_required');
        $digest=CommercialSupport::keyString($key);
        $payload=CommercialIdempotency::payload(array(
            'domain'=>CommercialRule::DOMAIN,'operation'=>'ingest_payment_evidence','timeline_repair'=>true,'evidence_id'=>$evidenceId,
        ));
        $this->repository->begin();
        try{
            if($winner=$this->repository->command($digest)){$result=$this->replay($winner,$payload);$this->repository->commit();return $result;}
            $evidence=$this->payments->evidence($evidenceId,true);
            if(!$evidence||!CommercialValidator::evidenceValid($evidence))throw new \InvalidArgumentException('commercial_evidence_required');
            // The timeline repair applies to the two accepted settlement presentations: a provider
            // `success` charge and the internal zero-value `promotion` fact of a fully discounted
            // offer. Anything else is a different fact and must not be rewritten.
            $repairableKind=(string)$evidence->evidence_kind==='success'
                ||((string)$evidence->evidence_kind==='promotion'&&(int)$evidence->amount_minor===0&&(string)$evidence->provider_key==='platform');
            if((string)$evidence->processing_state!=='accepted'||!$repairableKind
                ||$evidence->obligation_id===null||$evidence->offer_id===null)throw new \InvalidArgumentException('commercial_evidence_not_repairable');
            $obligation=$this->repository->obligation((int)$evidence->obligation_id,true);
            $offer=$this->repository->offer((int)$evidence->offer_id,true);
            if(!$obligation||!$offer)throw new \InvalidArgumentException('commercial_obligation_required');
            $settlement=$this->payments->settlementForObligation((int)$obligation->id,true);
            $fact=$this->payments->factForEvidence($evidenceId,true);
            if(!$settlement||(int)$settlement->evidence_id!==$evidenceId||!$fact||(int)$fact->evidence_id!==$evidenceId)throw new \InvalidArgumentException('commercial_evidence_not_repairable');
            $purchase=$this->repository->purchase((int)$fact->purchase_id,true);
            if(!$purchase||(int)$purchase->first_evidence_id!==$evidenceId)throw new \InvalidArgumentException('commercial_evidence_not_repairable');
            if((int)$settlement->amount_minor!==(int)$evidence->amount_minor||(string)$settlement->currency!==(string)$evidence->currency)throw new \InvalidArgumentException('commercial_evidence_conflict');
            $settledAt=(string)$settlement->settled_at;
            if(!CommercialValidator::utc($settledAt)||$settledAt<(string)$evidence->ingested_at)throw new \InvalidArgumentException('commercial_evidence_timeline_conflict');
            if($settledAt!==(string)$evidence->ingested_at){
                $this->payments->updateEvidenceAttribution($evidenceId,array('ingested_at'=>$settledAt));
                $entitlement=$this->repository->entitlementForPurchase((int)$purchase->id);
                $this->repository->insertCommand(array(
                    'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'ingest_payment_evidence',
                    'command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>(int)$purchase->beneficiary_student_id,
                    'teacher_id'=>(int)$offer->teacher_id,'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
                    'purchase_id'=>(int)$purchase->id,'entitlement_id'=>$entitlement?(int)$entitlement->id:null,'claim_id'=>null,'term_id'=>null,
                    'result_state'=>'settled','result_id'=>$evidenceId,'created_at'=>$now,'created_by'=>$actor,
                ));
            }
            $this->repository->commit();
            $fresh=$this->payments->evidence($evidenceId);
            return $this->evidenceOutcome($fresh??$evidence);
        }catch(\Throwable$e){
            $this->repository->rollback();
            $constraint=$this->repository->duplicate($e)??$this->payments->duplicate($e);
            if($constraint==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replay($winner,$payload);
            throw $e;
        }
    }

    /**
     * The one canonical duplicate-provider-evidence recovery boundary.
     *
     * The winner is reloaded from the authoritative evidence store and revalidated; the incoming
     * immutable facts are canonicalised with the SAME digest algorithm the stored row carries, so
     * only an exact match converges idempotently. A materially different fact set never overwrites,
     * mutates or duplicates the winner: it is preserved and durably routed as a controlled conflict,
     * and no settlement truth is manufactured from it.
     *
     * @param bool $withinTransaction true when the caller owns the transaction (sequential pre-check
     *                               inside a commitment path); false after a rolled-back uniqueness
     *                               race, where the durable conflict needs its own transaction.
     */
    private function convergeExistingEvidence(object $recorded,string $factDigest,?object $offer,?object $obligation,string $providerKey,string $providerDigest,bool $withinTransaction):array{
        if(!CommercialValidator::evidenceValid($recorded))throw new \InvalidArgumentException('commercial_evidence_required');
        if(hash_equals((string)$recorded->evidence_fact_digest,$factDigest))return $this->evidenceOutcome($recorded);
        $conflicting=!CommercialValidator::evidenceAttributionMatches($recorded,$offer,$obligation);
        $reason=$conflicting?'ambiguous_obligation_attribution':'conflicting_payment_evidence';
        $payload=array(
            'reason_code'=>$reason,'severity'=>'error',
            'summary'=>'A provider-evidence fact that differs from the recorded fact arrived for the same provider reference',
            'student_id'=>$offer!==null?(int)$offer->beneficiary_student_id:null,
            'teacher_id'=>$offer!==null?(int)$offer->teacher_id:null,
            'offer_id'=>$recorded->offer_id===null?($offer!==null?(int)$offer->id:null):(int)$recorded->offer_id,
            'obligation_id'=>$recorded->obligation_id===null?($obligation!==null?(int)$obligation->id:null):(int)$recorded->obligation_id,
            'evidence_id'=>(int)$recorded->id,'fingerprint_value'=>$providerKey.':'.$providerDigest,
        );
        if($withinTransaction)$this->exceptions->recordWithinTransaction($payload);
        else $this->exceptions->recordAfterFailure($payload);
        $outcome=$this->evidenceOutcome($recorded);
        $outcome['conflicting']=true;
        $outcome['conflict_reason']=$reason;
        return $outcome;
    }

    public function evidence(int $evidenceId):array{
        CommercialSupport::requireCapability('dzn_view_commercial_authority');
        $row=$this->payments->evidence($evidenceId);
        if(!$row||!CommercialValidator::evidenceValid($row))throw new \InvalidArgumentException('commercial_evidence_required');
        return $this->evidenceOutcome($row);
    }
    public function evidenceForPurchase(int $purchaseId):array{
        CommercialSupport::requireCapability('dzn_view_commercial_authority');
        $rows=array();
        foreach($this->payments->evidenceForPurchase($purchaseId) as $row)$rows[]=$this->evidenceOutcome($row);
        return $rows;
    }

    /** Preserve unattributable evidence and route it; never guess which obligation it belongs to. */
    private function recordUnattributed(array $input,string $providerKey,string $providerDigest,string $factDigest,string $kind,?int $amount,?string $currency,?string $occurredAt,?string $obligationDigest,?string $accountDigest,array $evidence,int $actor,string $now,string $providerMode,array $relatedDigests=array(),array $deferredConstraints=array(),?string $eventUid=null):array{
        $requiresAttribution=in_array($kind,array('success','refund','chargeback'),true);
        $this->payments->begin();
        try{
            $existing=$this->payments->evidenceByProviderReference($providerKey,$providerDigest,true);
            if($existing){
                $outcome=$this->convergeExistingEvidence($existing,$factDigest,null,null,$providerKey,$providerDigest,true);
                if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,(int)$existing->id,null,null,null,$actor,($outcome['conflicting']??false)===true);
                $this->payments->commit();
                return $outcome;
            }
            $evidenceId=$this->payments->insertEvidence(array(
                'uid'=>Identifier::uid(),'reference_code'=>null,'provider_key'=>$providerKey,'provider_account_digest'=>$accountDigest,'provider_mode'=>$providerMode,
                'evidence_reference_digest'=>$providerDigest,'evidence_fact_digest'=>$factDigest,'evidence_kind'=>$kind,'amount_minor'=>$amount,'currency'=>$currency,
                'obligation_reference_digest'=>$obligationDigest,'provider_occurred_at'=>$occurredAt,'ingested_at'=>$now,
                'processing_state'=>$requiresAttribution?'unmatched':'accepted',
                'reason_code'=>$requiresAttribution?'unmatched_payment_evidence':null,
                'offer_id'=>null,'purchase_id'=>null,'obligation_id'=>null,'created_at'=>$now,'created_by'=>$actor,
            ));
            do_action('dzn_phase_2a2r1_after_unattributed_evidence_insert',$evidenceId);
            if($requiresAttribution){
                $detail=null;
                if(in_array($kind,array('refund','chargeback'),true)&&($relatedDigests!==array()||$deferredConstraints!==array())){
                    $payloadDetail=array_merge(array('deferred_financial_evidence'=>true,'related_object_digests'=>$relatedDigests),$deferredConstraints);
                    $encoded=function_exists('wp_json_encode')?wp_json_encode($payloadDetail):json_encode($payloadDetail);
                    $detail=is_string($encoded)?$encoded:null;
                }
                $this->exceptions->recordWithinTransaction(array(
                    'reason_code'=>'unmatched_payment_evidence','severity'=>'warning',
                    'summary'=>'Provider evidence could not be attributed to a Platform obligation',
                    'safe_detail'=>$detail,
                    'evidence_id'=>$evidenceId,'fingerprint_value'=>$providerKey.':'.$providerDigest,
                ));
            }
            if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,$evidenceId,null,null,null,$actor);
            $this->payments->commit();
            $row=$this->payments->evidence($evidenceId);
            return $this->evidenceOutcome($row);
        }catch(\Throwable$e){
            $this->payments->rollback();
            // A concurrent initially-unattributed fact may have won the unique provider-reference race.
            // The winner is reloaded and compared by immutable fact identity: identical facts converge
            // idempotently, a materially different fact set is preserved and durably routed as a
            // conflict, and conflicting evidence never silently converges onto the first row.
            $existing=$this->payments->evidenceByProviderReference($providerKey,$providerDigest);
            if($existing){
                $outcome=$this->convergeExistingEvidence($existing,$factDigest,null,null,$providerKey,$providerDigest,false);
                if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,(int)$existing->id,null,null,null,$actor,($outcome['conflicting']??false)===true);
                return $outcome;
            }
            throw $e;
        }
    }

    /** Validate the closed set of digest-only deferred attribution constraints. */
    private function deferredConstraints(array $value):array{
        $out=array();
        if(isset($value['provider_account_id'])&&is_numeric($value['provider_account_id'])&&(int)$value['provider_account_id']>0)$out['provider_account_id']=(int)$value['provider_account_id'];
        if(isset($value['metadata_obligation_id'])&&is_numeric($value['metadata_obligation_id'])&&(int)$value['metadata_obligation_id']>0)$out['metadata_obligation_id']=(int)$value['metadata_obligation_id'];
        if(isset($value['metadata_obligation_digest'])&&is_string($value['metadata_obligation_digest'])&&preg_match('/^[0-9a-f]{64}$/D',$value['metadata_obligation_digest'])===1)$out['metadata_obligation_digest']=$value['metadata_obligation_digest'];
        if(isset($value['transition_at'])&&is_string($value['transition_at'])&&CommercialValidator::utc($value['transition_at']))$out['transition_at']=$value['transition_at'];
        if(isset($value['event_uid'])&&is_string($value['event_uid'])&&preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D',$value['event_uid'])===1)$out['event_uid']=$value['event_uid'];
        return $out;
    }

    /** A non-success fact is durable evidence with no financial or academic consequence. */
    private function recordNonSettlement(object $offer,object $obligation,string $kind,string $providerKey,string $providerDigest,string $factDigest,?int $amount,?string $currency,?string $occurredAt,?string $accountDigest,array $evidence,string $digest,string $payload,int $actor,string $now,string $providerMode,?int $providerAccountId=null,?string $transitionAt=null,?string $eventUid=null,?string $verifiedAccountDigest=null,array $relatedDigests=array(),array $deferredConstraints=array()):array{
        $purchase=$this->repository->purchaseByOffer((int)$offer->id);
        $reasonCode=null;$overExposure=false;$ambiguousChargeback=false;
        if($kind==='refund'||$kind==='chargeback'){
            if($amount===null||$currency===null||$amount<1){
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,(string)$obligation->obligation_reference_digest,$accountDigest,$evidence,$actor,$now,'financial_evidence_amount_required',$providerMode,$eventUid);
            }
            $settlement=$this->payments->settlementForObligation((int)$obligation->id,true);
            $obligationCurrency=strtoupper(trim((string)$obligation->currency));
            if(strtoupper(trim((string)$currency))!==$obligationCurrency){
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,(string)$obligation->obligation_reference_digest,$accountDigest,$evidence,$actor,$now,'currency_mismatch',$providerMode,$eventUid);
            }
            if($kind==='chargeback'){
                $markerDecision=$this->chargebackMarkerDecision($providerKey,$providerDigest,$providerAccountId??0,$amount,$currency,$transitionAt,(int)$obligation->id);
                if(in_array($markerDecision,array('chargeback_reversed','conflicting_payment_evidence'),true)){
                    $suppressedMeta=array();
                    if($eventUid!==null)$suppressedMeta['event_uid']=$eventUid;
                    if($verifiedAccountDigest!==null)$suppressedMeta['provider_account_verified_digest']=$verifiedAccountDigest;
                    if(isset($deferredConstraints['attribution_source']))$suppressedMeta['attribution_source']=$deferredConstraints['attribution_source'];
                    if($relatedDigests!==array()){
                        $proof=$this->mappingProofFromDigests($relatedDigests,$providerAccountId??0);
                        if($proof!==array())$suppressedMeta=array_merge($suppressedMeta,$proof);
                    }
                    $suppressedDetail=$this->metadataDetailJson((int)$obligation->id,(string)$obligation->obligation_reference_digest,$providerAccountId,$transitionAt,$suppressedMeta);
                    return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,(string)$obligation->obligation_reference_digest,$accountDigest,$evidence,$actor,$now,$markerDecision,$providerMode,$eventUid,false,$suppressedDetail,$providerKey.':'.$providerDigest.':suppressed');
                }
                if($markerDecision==='ambiguous_chargeback_conflict')$ambiguousChargeback=true;
            }
            if(!$settlement){
                return $this->recordDeferredFinancialEvidence($offer,$obligation,$purchase,$kind,$providerKey,$providerDigest,$factDigest,$amount,$currency,$occurredAt,(string)$obligation->obligation_reference_digest,$accountDigest,$actor,$now,$digest,$payload,$providerMode,$providerAccountId,$transitionAt,$eventUid,$verifiedAccountDigest,$ambiguousChargeback,$relatedDigests,$deferredConstraints);
            }
            $settledCurrency=strtoupper(trim((string)$settlement->currency));
            if(strtoupper(trim((string)$currency))!==$settledCurrency){
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,(string)$obligation->obligation_reference_digest,$accountDigest,$evidence,$actor,$now,'currency_mismatch',$providerMode,$eventUid);
            }
            if(($providerMode===PaymentProvenance::MANUAL||$providerKey==='manual')&&$this->payments->legacyChargebackTotalForObligation((int)$obligation->id)>0){
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,(string)$obligation->obligation_reference_digest,$accountDigest,$evidence,$actor,$now,'legacy_chargeback_state_unresolved',$providerMode,$eventUid);
            }
            $decision=RefundEvidencePolicy::assess(
                (int)$settlement->amount_minor,
                $this->payments->acceptedRefundTotalForObligation((int)$obligation->id),
                $amount,
                $this->payments->acceptedChargebackTotalForObligation((int)$obligation->id)+$this->payments->legacyChargebackTotalForObligation((int)$obligation->id),
                $settledCurrency,strtoupper(trim((string)$currency)),$kind
            );
            if(!$decision['accepted']){
                $decisionReason=$decision['reason_code']??RefundEvidencePolicy::OVER_REFUND_REASON;
                if(in_array($decisionReason,array(RefundEvidencePolicy::OVER_REFUND_REASON,RefundEvidencePolicy::OVER_CHARGEBACK_REASON),true)){
                    if($providerMode===PaymentProvenance::MANUAL||$providerKey==='manual'){
                        // Staff-recorded manual refunds move no provider money at this boundary: a
                        // reservation consumed by later verified exposure must fail closed, never use
                        // the verified-external-money over-exposure exception.
                        return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,(string)$obligation->obligation_reference_digest,$accountDigest,$evidence,$actor,$now,$decisionReason,$providerMode,$eventUid);
                    }
                    // Verified provider money already moved beyond the captured amount: record the
                    // complete exposure and escalate it so no further reimbursement is authorised.
                    $overExposure=true;$reasonCode=$decisionReason;
                }else{
                    return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,(string)$obligation->obligation_reference_digest,$accountDigest,$evidence,$actor,$now,$decisionReason,$providerMode,$eventUid);
                }
            }elseif($kind==='chargeback'){
                $reasonCode=RefundEvidencePolicy::CHARGEBACK_ACCEPTED_REASON;
            }
        }
        $evidenceId=$this->payments->insertEvidence(array(
            'uid'=>Identifier::uid(),'reference_code'=>null,'provider_key'=>$providerKey,'provider_account_digest'=>$accountDigest,'provider_mode'=>$providerMode,
            'evidence_reference_digest'=>$providerDigest,'evidence_fact_digest'=>$factDigest,'evidence_kind'=>$kind,'amount_minor'=>$amount,'currency'=>$currency,
            'obligation_reference_digest'=>(string)$obligation->obligation_reference_digest,'provider_occurred_at'=>$occurredAt,
            'ingested_at'=>$now,'processing_state'=>'accepted','reason_code'=>$reasonCode,'offer_id'=>(int)$offer->id,
            'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,'created_at'=>$now,'created_by'=>$actor,
        ));
        if($kind==='refund'||$kind==='chargeback'){
            $chargeback=$kind==='chargeback';
            $extraMeta=array();if($eventUid!==null)$extraMeta['event_uid']=$eventUid;if($verifiedAccountDigest!==null)$extraMeta['provider_account_verified_digest']=$verifiedAccountDigest;
            if(isset($deferredConstraints['attribution_source']))$extraMeta['attribution_source']=$deferredConstraints['attribution_source'];
            if($relatedDigests!==array()){
                $proof=$this->mappingProofFromDigests($relatedDigests,$providerAccountId??0);
                if($proof!==array())$extraMeta=array_merge($extraMeta,$proof);
            }
            $detail=$this->metadataDetailJson((int)$obligation->id,(string)$obligation->obligation_reference_digest,$providerAccountId,$transitionAt,$extraMeta);
            if($overExposure){
                $this->exceptions->recordWithinTransaction(array(
                    'reason_code'=>$reasonCode,'severity'=>'error',
                    'summary'=>'Verified provider refund/chargeback exposure exceeds the settled amount; it is preserved in full and further reimbursement is blocked pending finance review',
                    'safe_detail'=>$detail,
                    'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
                    'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,
                    'evidence_id'=>$evidenceId,'teacher_id'=>(int)$offer->teacher_id,'fingerprint_value'=>$providerKey.':'.$providerDigest,
                ));
            }else{
                $this->exceptions->recordWithinTransaction(array(
                    'reason_code'=>$chargeback?'chargeback_evidence_received':'refund_evidence_received',
                    'severity'=>$chargeback?'error':'warning',
                    'summary'=>$chargeback
                        ?'Chargeback evidence recorded; settlement and academic consequences require explicit authority'
                        :'Refund evidence recorded; academic and commercial consequences require explicit authority',
                    'safe_detail'=>$detail,
                    'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
                    'obligation_id'=>(int)$obligation->id,'evidence_id'=>$evidenceId,'teacher_id'=>(int)$offer->teacher_id,
                    'fingerprint_value'=>$evidenceId,
                ));
            }
            if($ambiguousChargeback){
                $this->exceptions->recordWithinTransaction(array(
                    'reason_code'=>'conflicting_payment_evidence','severity'=>'error',
                    'summary'=>'A chargeback loss and an authoritative reversal disagree at the same or unordered provider transition; chargeback exposure is retained pending finance review',
                    'safe_detail'=>$detail,
                    'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
                    'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,
                    'evidence_id'=>$evidenceId,'teacher_id'=>(int)$offer->teacher_id,
                    'fingerprint_value'=>$providerKey.':'.$providerDigest,
                ));
            }
            if($kind==='chargeback'){
                $this->resolveOpenLifecycleException('chargeback_pending',$providerKey.':'.$providerDigest,'Chargeback accepted by provider; pending dispute superseded',$actor,$now);
            }else{
                $this->resolveOpenLifecycleException('refund_failed',$providerKey.':'.$providerDigest,'Refund succeeded by provider; failed delivery superseded',$actor,$now);
            }
        }
        $this->repository->insertCommand(array(
            'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'ingest_payment_evidence',
            'command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>(int)$offer->beneficiary_student_id,
            'teacher_id'=>(int)$offer->teacher_id,'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
            'purchase_id'=>$purchase?(int)$purchase->id:null,'result_state'=>'recorded','result_id'=>$evidenceId,
            'created_at'=>$now,'created_by'=>$actor,
        ));
        if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,$evidenceId,$offer,$obligation,$purchase,$actor);
        $this->repository->commit();
        $row=$this->payments->evidence($evidenceId);
        return $this->evidenceOutcome($row);
    }

    /** Retain verified refund/chargeback evidence that arrived before its settlement. */
    private function recordDeferredFinancialEvidence(object $offer,object $obligation,?object $purchase,string $kind,string $providerKey,string $providerDigest,string $factDigest,int $amount,string $currency,?string $occurredAt,string $obligationDigest,?string $accountDigest,int $actor,string $now,string $digest,string $payload,string $providerMode,?int $providerAccountId=null,?string $transitionAt=null,?string $eventUid=null,?string $verifiedAccountDigest=null,bool $ambiguousChargeback=false,array $relatedDigests=array(),array $deferredConstraints=array()):array{
        $evidenceId=$this->payments->insertEvidence(array(
            'uid'=>Identifier::uid(),'reference_code'=>null,'provider_key'=>$providerKey,'provider_account_digest'=>$accountDigest,'provider_mode'=>$providerMode,
            'evidence_reference_digest'=>$providerDigest,'evidence_fact_digest'=>$factDigest,'evidence_kind'=>$kind,'amount_minor'=>$amount,'currency'=>$currency,
            'obligation_reference_digest'=>$obligationDigest,'provider_occurred_at'=>$occurredAt,'ingested_at'=>$now,
            'processing_state'=>'deferred','reason_code'=>'awaiting_settlement','offer_id'=>(int)$offer->id,
            'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,'created_at'=>$now,'created_by'=>$actor,
        ));
        $extraMeta=array();if($eventUid!==null)$extraMeta['event_uid']=$eventUid;if($verifiedAccountDigest!==null)$extraMeta['provider_account_verified_digest']=$verifiedAccountDigest;
        if(isset($deferredConstraints['attribution_source']))$extraMeta['attribution_source']=$deferredConstraints['attribution_source'];
        if($relatedDigests!==array()){
            $proof=$this->mappingProofFromDigests($relatedDigests,$providerAccountId??0);
            if($proof!==array())$extraMeta=array_merge($extraMeta,$proof);
        }
        $detail=$this->metadataDetailJson((int)$obligation->id,(string)$obligationDigest,$providerAccountId,$transitionAt,$extraMeta);
        $this->exceptions->recordWithinTransaction(array(
            'reason_code'=>$kind==='chargeback'?'chargeback_evidence_received':'refund_evidence_received',
            'severity'=>$kind==='chargeback'?'error':'warning',
            'summary'=>$kind==='chargeback'
                ?'Verified chargeback evidence retained before settlement; it will be re-evaluated when the payment settles'
                :'Verified refund evidence retained before settlement; it will be re-evaluated when the payment settles',
            'safe_detail'=>$detail,
            'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
            'obligation_id'=>(int)$obligation->id,'evidence_id'=>$evidenceId,'teacher_id'=>(int)$offer->teacher_id,
            'fingerprint_value'=>$evidenceId,
        ));
        if($ambiguousChargeback){
            $this->exceptions->recordWithinTransaction(array(
                'reason_code'=>'conflicting_payment_evidence','severity'=>'error',
                'summary'=>'A deferred chargeback loss and an authoritative reversal disagree at the same or unordered provider transition; exposure is retained pending finance review',
                'safe_detail'=>$detail,
                'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
                'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,
                'evidence_id'=>$evidenceId,'teacher_id'=>(int)$offer->teacher_id,
                'fingerprint_value'=>$providerKey.':'.$providerDigest,
            ));
        }
        if($kind==='chargeback'){
            $this->resolveOpenLifecycleException('chargeback_pending',$providerKey.':'.$providerDigest,'Chargeback accepted by provider; pending dispute superseded while awaiting settlement',$actor,$now);
        }else{
            $this->resolveOpenLifecycleException('refund_failed',$providerKey.':'.$providerDigest,'Refund succeeded by provider; failed delivery superseded while awaiting settlement',$actor,$now);
        }
        $this->repository->insertCommand(array(
            'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'ingest_payment_evidence',
            'command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>(int)$offer->beneficiary_student_id,
            'teacher_id'=>(int)$offer->teacher_id,'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
            'purchase_id'=>$purchase?(int)$purchase->id:null,'result_state'=>'deferred','result_id'=>$evidenceId,
            'created_at'=>$now,'created_by'=>$actor,
        ));
        if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,$evidenceId,$offer,$obligation,$purchase,$actor);
        $this->repository->commit();
        $row=$this->payments->evidence($evidenceId);
        return $this->evidenceOutcome($row);
    }

    /** Validate and normalise the digest-only related provider-object references of one fact. */
    private function relatedObjectDigests(mixed $value):array{
        if(!is_array($value))return array();
        $digests=array();
        foreach($value as $digest){
            if(!is_string($digest)||preg_match('/^[0-9a-f]{64}$/D',$digest)!==1)throw new \InvalidArgumentException('Related provider object digest invalid');
            $digests[$digest]=true;
            if(count($digests)>32)throw new \InvalidArgumentException('Related provider object digest limit exceeded');
        }
        return array_keys($digests);
    }

    private function isDeferredFinancialEvidence(object $evidence,string $kind):bool{
        return in_array($kind,array('refund','chargeback'),true)
            && in_array((string)$evidence->evidence_kind,array('refund','chargeback'),true)
            && in_array((string)$evidence->processing_state,array('unmatched','deferred'),true);
    }

    /** Re-prove only immutable provider facts before attributing retained financial evidence. */
    private function financialFactsMatch(object $existing,string $providerKey,string $providerDigest,string $kind,?int $amount,?string $currency,?string $occurredAt,?string $accountDigest):bool{
        if((string)$existing->provider_key!==$providerKey)return false;
        if((string)$existing->evidence_reference_digest!==$providerDigest)return false;
        if((string)$existing->evidence_kind!==$kind)return false;
        $recordedAmount=$existing->amount_minor===null?null:(int)$existing->amount_minor;
        if($recordedAmount!==$amount)return false;
        $recordedCurrency=$existing->currency===null?null:strtoupper(trim((string)$existing->currency));
        $incomingCurrency=$currency===null?null:strtoupper(trim((string)$currency));
        if($recordedCurrency!==$incomingCurrency)return false;
        $recordedOccurred=$existing->provider_occurred_at===null?null:(string)$existing->provider_occurred_at;
        if($recordedOccurred!==$occurredAt)return false;
        $recordedAccount=$existing->provider_account_digest===null?null:(string)$existing->provider_account_digest;
        return $recordedAccount===$accountDigest;
    }

    private function recordFinancialConflict(object $existing,?object $offer,?object $obligation,string $providerKey,string $providerDigest):array{
        $this->exceptions->recordAfterFailure(array(
            'reason_code'=>'conflicting_payment_evidence','severity'=>'error',
            'summary'=>'A retained refund/chargeback fact was re-delivered with materially different provider facts',
            'student_id'=>$offer!==null?(int)$offer->beneficiary_student_id:null,
            'offer_id'=>$offer!==null?(int)$offer->id:null,
            'obligation_id'=>$obligation!==null?(int)$obligation->id:null,
            'evidence_id'=>(int)$existing->id,'fingerprint_value'=>$providerKey.':'.$providerDigest,
        ));
        $outcome=$this->evidenceOutcome($existing);
        $outcome['conflicting']=true;
        $outcome['conflict_reason']='conflicting_payment_evidence';
        return $outcome;
    }

    private function financialFactDigestForEvidence(object $evidence,object $offer,object $obligation):string{
        return CommercialIdempotency::providerFact(array(
            'provider_key'=>(string)$evidence->provider_key,
            'provider_reference_digest'=>(string)$evidence->evidence_reference_digest,
            'evidence_kind'=>(string)$evidence->evidence_kind,
            'amount_minor'=>$evidence->amount_minor===null?null:(int)$evidence->amount_minor,
            'currency'=>$evidence->currency===null?null:(string)$evidence->currency,
            'obligation_reference_digest'=>(string)$obligation->obligation_reference_digest,
            'provider_occurred_at'=>$evidence->provider_occurred_at===null?null:(string)$evidence->provider_occurred_at,
            'provider_account_digest'=>$evidence->provider_account_digest===null?null:(string)$evidence->provider_account_digest,
            'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
        ));
    }

    /** Pre-lifecycle accepted chargeback rows lack the authoritative lifecycle marker. */
    private function isLegacyAcceptedChargeback(object $evidence):bool{
        return (string)$evidence->evidence_kind==='chargeback'
            &&(string)$evidence->processing_state==='accepted'
            &&($evidence->reason_code===null||(string)$evidence->reason_code==='');
    }

    /**
     * Resolve a quarantined legacy accepted chargeback through a verified lost-dispute event.
     * Every immutable provider fact must match exactly; the row is marked authoritative and the
     * unresolved legacy exception is resolved with an audit note, never silently deleted.
     */
    private function resolveLegacyChargebackWithVerifiedLoss(object $existing,string $factDigest,?object $offer,?object $obligation,string $providerKey,string $providerDigest,int $actor,string $now,?int $providerAccountId=null,?string $transitionAt=null,?string $eventUid=null):array{
        $offerId=$existing->offer_id!==null?(int)$existing->offer_id:($offer?(int)$offer->id:0);
        $offerRow=$offerId>0?$this->repository->offer($offerId):null;
        if(!$offerRow)return $this->recordFinancialConflict($existing,$offer,$obligation,$providerKey,$providerDigest);
        $this->repository->begin();
        try{
            $this->repository->lockAccountRoot((int)$offerRow->beneficiary_student_id,$actor);
            $evidence=$this->payments->evidence((int)$existing->id,true);
            if(!$evidence||!$this->isLegacyAcceptedChargeback($evidence)||!hash_equals((string)$evidence->evidence_fact_digest,$factDigest)){
                $this->repository->rollback();
                $row=$this->payments->evidence((int)$existing->id);
                if(!$row)throw new \RuntimeException('commercial_evidence_required');
                $outcome=$this->evidenceOutcome($row);
                $outcome['conflicting']=true;$outcome['conflict_reason']='conflicting_payment_evidence';
                return $outcome;
            }
            $offerRow=$this->repository->offer((int)$offerId,true);
            $obligationId=$evidence->obligation_id!==null?(int)$evidence->obligation_id:($obligation?(int)$obligation->id:null);
            $obligationRow=$obligationId?$this->repository->obligation($obligationId,true):null;
            $purchase=$offerRow?$this->repository->purchaseByOffer((int)$offerRow->id,true):null;
            $this->payments->updateEvidenceAttribution((int)$evidence->id,array('reason_code'=>RefundEvidencePolicy::CHARGEBACK_ACCEPTED_REASON));
            $capacity=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
            $open=$capacity->openExceptionForEvidence((int)$evidence->id);
            if($open&&(string)$open->reason_code==='legacy_chargeback_state_unresolved'){
                $capacity->resolveException((int)$open->id,'open','resolved',$now,$actor,'Verified lost-dispute event established the authoritative chargeback state');
            }
            if($obligationId!==null&&$obligationId>0){
                $legacyFingerprint=CommercialIdempotency::fingerprint('legacy_chargeback_state_unresolved','commercial','manual_refund:legacy_chargeback:obligation:'.$obligationId);
                $legacyException=$capacity->exceptionByFingerprint($legacyFingerprint);
                if($legacyException&&(string)$legacyException->state==='open'){
                    $capacity->resolveException((int)$legacyException->id,'open','resolved',$now,$actor,'Verified lost-dispute event established the authoritative chargeback state');
                }
            }
            if($offerRow&&$obligationRow){
                $proofMetadata=array();
                if($providerAccountId!==null&&$providerAccountId>0)$proofMetadata['provider_account_id']=$providerAccountId;
                if($transitionAt!==null)$proofMetadata['transition_at']=$transitionAt;
                if($eventUid!==null)$proofMetadata['event_uid']=$eventUid;
                $proofDetail=$this->metadataDetailJson((int)$obligationRow->id,(string)$obligationRow->obligation_reference_digest,null,null,$proofMetadata);
                $existingException=$capacity->latestExceptionForEvidenceReason((int)$evidence->id,'chargeback_evidence_received');
                $needsProof=true;
                if($existingException&&is_string($existingException->safe_detail)&&trim($existingException->safe_detail)!==''){
                    $existingDetail=json_decode((string)$existingException->safe_detail,true);
                    if(is_array($existingDetail)){
                        $accountOk=($providerAccountId===null||$providerAccountId<1||(isset($existingDetail['provider_account_id'])&&(int)$existingDetail['provider_account_id']===$providerAccountId));
                        $timeOk=($transitionAt===null||(isset($existingDetail['transition_at'])&&(string)$existingDetail['transition_at']===$transitionAt));
                        if($accountOk&&$timeOk)$needsProof=false;
                    }
                }
                if($needsProof){
                    $fingerprintValue=(string)$evidence->id.($existingException!==null?':legacy_verified':'');
                    $this->exceptions->recordWithinTransaction(array(
                        'reason_code'=>'chargeback_evidence_received','severity'=>'error',
                        'summary'=>'Verified lost-dispute event established the authoritative chargeback lifecycle for a legacy accepted chargeback row',
                        'safe_detail'=>$proofDetail,
                        'student_id'=>(int)$offerRow->beneficiary_student_id,'offer_id'=>(int)$offerRow->id,
                        'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligationRow->id,
                        'evidence_id'=>(int)$evidence->id,'teacher_id'=>(int)$offerRow->teacher_id,
                        'fingerprint_value'=>$fingerprintValue,
                    ));
                }
            }
            if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,(int)$evidence->id,$offerRow,$obligationRow,$purchase,$actor);
            $this->repository->commit();
            $row=$this->payments->evidence((int)$evidence->id);
            $outcome=$this->evidenceOutcome($row??$evidence);
            $outcome['legacy_resolved']=true;
            return $outcome;
        }catch(\Throwable$e){
            $this->repository->rollback();
            throw $e;
        }
    }

    private function chargebackReversalFingerprint(string $providerKey,string $providerDigest):string{
        return CommercialIdempotency::fingerprint('chargeback_reversed','commercial',$providerKey.':'.$providerDigest);
    }

    private function chargebackReversalMarker(string $providerKey,string $providerDigest):?object{
        $capacity=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
        return $capacity->exceptionByFingerprint($this->chargebackReversalFingerprint($providerKey,$providerDigest));
    }
    /** Normalize one reversal observation's digest-only facts. */
    private function makeReversalObservation(int $amountMinor,string $currency,?int $providerAccountId,?int $obligationId,?string $transitionAt):array{
        return array(
            'amount_minor'=>$amountMinor,'currency'=>strtoupper(trim($currency)),
            'provider_account_id'=>$providerAccountId,'obligation_id'=>$obligationId,
            'transition_at'=>$transitionAt,'evidence_id'=>null,
            'prior_processing_state'=>null,'prior_reason_code'=>null,
        );
    }
    private function reversalObservationFromDetail(array $detail):array{
        return array(
            'amount_minor'=>isset($detail['amount_minor'])&&is_numeric($detail['amount_minor'])?(int)$detail['amount_minor']:null,
            'currency'=>isset($detail['currency'])&&is_string($detail['currency'])?strtoupper(trim($detail['currency'])):null,
            'provider_account_id'=>isset($detail['provider_account_id'])&&is_numeric($detail['provider_account_id'])?(int)$detail['provider_account_id']:null,
            'obligation_id'=>isset($detail['obligation_id'])&&is_numeric($detail['obligation_id'])?(int)$detail['obligation_id']:null,
            'transition_at'=>isset($detail['transition_at'])&&is_string($detail['transition_at'])&&trim($detail['transition_at'])!==''?trim($detail['transition_at']):null,
            'evidence_id'=>isset($detail['evidence_id'])&&is_numeric($detail['evidence_id'])?(int)$detail['evidence_id']:null,
            'prior_processing_state'=>isset($detail['prior_processing_state'])&&is_string($detail['prior_processing_state'])?$detail['prior_processing_state']:null,
            'prior_reason_code'=>array_key_exists('prior_reason_code',$detail)&&is_string($detail['prior_reason_code'])?$detail['prior_reason_code']:null,
        );
    }
    /** Load the complete, digest-only reversal observation history or fail closed. */
    private function reversalObservationHistory(string $providerDigest):array{
        $capacity=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
        $page=$capacity->reversalObservationHistory($providerDigest);
        if(empty($page['ok']))return array('observations'=>array(),'complete'=>false,'ok'=>false);
        $out=array();
        foreach($page['rows'] as $row){
            $detail=is_string($row->safe_detail??null)?json_decode((string)$row->safe_detail,true):null;
            if(!is_array($detail))return array('observations'=>array(),'complete'=>false,'ok'=>false);
            $out[]=$this->reversalObservationFromDetail($detail);
        }
        return array('observations'=>$out,'complete'=>!empty($page['complete']),'ok'=>true);
    }
    private function reversalObservationsConflict(array $observations):bool{
        if(count($observations)<=1)return false;
        $base=null;
        foreach($observations as $obs){
            if(!is_array($obs)||!empty($obs['invalid']))return true;
            if(!array_key_exists('amount_minor',$obs)||!array_key_exists('currency',$obs)||!array_key_exists('provider_account_id',$obs)||!array_key_exists('obligation_id',$obs))return true;
            if($obs['amount_minor']===null||$obs['currency']===null)return true;
            $facts=array($obs['amount_minor'],$obs['currency'],$obs['provider_account_id'],$obs['obligation_id']);
            if($base===null)$base=$facts;elseif($facts!==$base)return true;
        }
        return false;
    }
    /**
     * Facts of the verified chargeback loss used to resolve reversal authority.
     *
     * An unmatched loss does not have a stored obligation id yet; the caller passes the obligation
     * proven under lock so the original verified account/transition facts can be compared with the
     * reversal history regardless of whether attribution existed when the loss arrived.
     */
    private function chargebackLossFacts(object $evidence,array $metadata,?int $obligationId=null):?array{
        $amount=$evidence->amount_minor===null?null:(int)$evidence->amount_minor;
        $currency=$evidence->currency===null?null:strtoupper(trim((string)$evidence->currency));
        $account=isset($metadata['provider_account_id'])&&is_numeric($metadata['provider_account_id'])?(int)$metadata['provider_account_id']:null;
        $transition=isset($metadata['transition_at'])&&is_string($metadata['transition_at'])&&trim($metadata['transition_at'])!==''?trim($metadata['transition_at']):null;
        $obligation=$obligationId??($evidence->obligation_id===null?null:(int)$evidence->obligation_id);
        if($amount===null||$amount<1||$currency===null||$account===null||$account<1||$transition===null||$obligation===null||$obligation<1)return null;
        if(isset($metadata['metadata_obligation_id'])&&is_numeric($metadata['metadata_obligation_id'])&&(int)$metadata['metadata_obligation_id']!==$obligation)return null;
        return array('amount_minor'=>$amount,'currency'=>$currency,'provider_account_id'=>$account,'obligation_id'=>$obligation,'transition_at'=>$transition);
    }
    /**
     * Resolve reversal authority from the complete retained observation set and provider ordering.
     * Stale observations older than the loss remain historical and never undo a newer valid reversal.
     *
     * @return array{authority:string,conflict:bool}
     */
    private function evaluateChargebackAuthority(array $history,?array $lossFacts):array{
        if(empty($history['ok'])||empty($history['complete']))return array('authority'=>'ambiguous','conflict'=>true);
        $observations=$history['observations'];
        if($observations===array())return array('authority'=>'none','conflict'=>false);
        foreach($observations as $obs)if(!is_array($obs)||!empty($obs['invalid']))return array('authority'=>'ambiguous','conflict'=>true);
        if($this->reversalObservationsConflict($observations))return array('authority'=>'ambiguous','conflict'=>true);
        if($lossFacts===null)return array('authority'=>'ambiguous','conflict'=>true);
        $maxTransition=null;
        foreach($observations as $obs){
            if($obs['amount_minor']===null||$obs['currency']===null||$obs['provider_account_id']===null||$obs['obligation_id']===null||empty($obs['transition_at'])||!is_string($obs['transition_at']))return array('authority'=>'ambiguous','conflict'=>true);
            if($obs['amount_minor']!==$lossFacts['amount_minor']||strtoupper((string)$obs['currency'])!==$lossFacts['currency']||$obs['provider_account_id']!==$lossFacts['provider_account_id']||$obs['obligation_id']!==$lossFacts['obligation_id'])return array('authority'=>'ambiguous','conflict'=>true);
            if($maxTransition===null||strcmp($obs['transition_at'],$maxTransition)>0)$maxTransition=$obs['transition_at'];
        }
        if($maxTransition!==null&&$maxTransition>$lossFacts['transition_at'])return array('authority'=>'reversed','conflict'=>false);
        return array('authority'=>'none','conflict'=>true);
    }
    /**
     * Decide a later chargeback against the complete retained reversal history and provider ordering.
     * Returns none/reversed/ambiguous_chargeback_conflict; incomplete/failed reads fail closed.
     */
    private function chargebackMarkerDecision(string $providerKey,string $providerDigest,int $providerAccountId,int $amount,string $currency,?string $transitionAt,?int $obligationId=null):string{
        $history=$this->reversalObservationHistory($providerDigest);
        if(empty($history['ok'])||empty($history['complete']))return 'ambiguous_chargeback_conflict';
        if($history['observations']===array())return 'none';
        $currency=strtoupper(trim($currency));
        $lossFacts=($providerAccountId>0&&$transitionAt!==null&&$obligationId!==null&&$obligationId>0)
            ?array('amount_minor'=>$amount,'currency'=>$currency,'provider_account_id'=>$providerAccountId,'obligation_id'=>$obligationId,'transition_at'=>$transitionAt)
            :null;
        $authority=$this->evaluateChargebackAuthority($history,$lossFacts);
        if($authority['authority']==='reversed')return 'chargeback_reversed';
        if($authority['authority']==='ambiguous'||!empty($authority['conflict']))return 'ambiguous_chargeback_conflict';
        return 'none';
    }
    /** Re-lock and prove the event's provider mappings still support the obligation at write time. */
    private function reversalAttributionValid(array $relatedDigests,?string $source,?int $accountId,?int $targetObligationId):bool{
        if($relatedDigests===array())return true;
        if($accountId===null||$accountId<1)return $source===null;
        $providers=new \Delnavazan\Platform\Core\Infrastructure\Repository\PaymentProviderRepository();
        $objects=$providers->activeObjectsByReferenceDigests($relatedDigests,$accountId,true);
        if($objects===array())return $source!=='mapping';
        if($targetObligationId===null||$targetObligationId<1)return false;
        $proven=array();
        foreach($objects as $mapping){
            try{\Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIntegrity::mapping($mapping);}catch(\Throwable){return false;}
            if((int)$mapping->payment_provider_account_id!==$accountId)return false;
            $mappedKind=(string)$mapping->canonical_kind;
            if($mappedKind==='obligation')$proven[(int)$mapping->canonical_id]=true;
            elseif($mappedKind==='collection_intent'){
                $mappedObligation=$providers->obligationForCollectionIntent((int)$mapping->canonical_id);
                if($mappedObligation===null)return false;
                $proven[$mappedObligation]=true;
            }else{return false;}
        }
        return count($proven)===1&&isset($proven[$targetObligationId]);
    }

    private function resolveOpenLifecycleException(string $reason,string $fingerprintValue,string $note,int $actor,string $now):void{
        $capacity=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
        $fingerprint=CommercialIdempotency::fingerprint($reason,'commercial',$fingerprintValue);
        $existing=$capacity->openException($fingerprint,true);
        if($existing&&(string)$existing->state==='open'){
            $capacity->resolveException((int)$existing->id,'open','resolved',$now,$actor,$note);
        }
    }

    private function resolveUnmatchedExceptionForEvidence(object $evidence,string $note,int $actor,string $now):void{
        if((string)$evidence->processing_state!=='unmatched')return;
        $capacity=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
        $existing=$capacity->openExceptionForEvidence((int)$evidence->id);
        if($existing&&(string)$existing->reason_code==='unmatched_payment_evidence'){
            $capacity->resolveException((int)$existing->id,'open','resolved',$now,$actor,$note);
        }
    }

    private function latestRetainedMetadataDetail(int $evidenceId):array{
        return $this->retainedAttributionProofMetadata($evidenceId);
    }

    /**
     * Dedicated reader for immutable loss attribution proof, independent of reversal observations.
     * The repository selects the latest non-observation proof row by evidence identity in SQL; the
     * reader never scans a bounded page of newer observation rows that could hide it.
     */
    private function retainedAttributionProofMetadata(int $evidenceId):array{
        $capacity=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
        $exception=$capacity->attributionProofForEvidence($evidenceId);
        if(!$exception||!is_string($exception->safe_detail??null)||trim((string)$exception->safe_detail)==='')return array();
        $detail=json_decode((string)$exception->safe_detail,true);
        return is_array($detail)?$detail:array();
    }

    private function recordFinancialEvidenceException(object $offer,object $obligation,?object $purchase,int $evidenceId,string $kind,string $actorNote,array $extraMetadata=array()):void{
        $chargeback=$kind==='chargeback';
        $capacity=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
        $fingerprint=CommercialIdempotency::fingerprint($chargeback?'chargeback_evidence_received':'refund_evidence_received','commercial',(string)$evidenceId);
        if($capacity->exceptionByFingerprint($fingerprint)!==null)return;
        $metadata=array_merge($this->latestRetainedMetadataDetail($evidenceId),$extraMetadata);
        $detail=$this->metadataDetailJson((int)$obligation->id,(string)$obligation->obligation_reference_digest,null,null,$metadata);
        $this->exceptions->recordWithinTransaction(array(
            'reason_code'=>$chargeback?'chargeback_evidence_received':'refund_evidence_received',
            'severity'=>$chargeback?'error':'warning',
            'summary'=>$chargeback
                ?'Chargeback evidence reconciled after settlement; academic and commercial consequences require explicit authority'
                :'Refund evidence reconciled after settlement; academic and commercial consequences require explicit authority',
            'safe_detail'=>$detail,
            'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
            'purchase_id'=>$purchase!==null?(int)$purchase->id:null,
            'obligation_id'=>(int)$obligation->id,'evidence_id'=>$evidenceId,'teacher_id'=>(int)$offer->teacher_id,
            'fingerprint_value'=>$evidenceId,
        ));
    }

    /** Fire a post-commit seam so retained out-of-order financial facts can be reconciled. */
    private function afterSettlementCommit(int $obligationId):void{
        if($obligationId>0&&function_exists('do_action'))do_action('dzn_phase_2a2r1_after_settlement_commit',$obligationId);
    }

    /**
     * Re-prove inside the locked write boundary that retained evidence still belongs to the target
     * obligation: exact same account/mapping resolution, metadata constraint and existing attribution.
     */
    private function verifyRetainedAttribution(object $evidence,int $obligationId,object $obligation):bool{
        $state=(string)$evidence->processing_state;
        $capacity=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
        $providers=new \Delnavazan\Platform\Core\Infrastructure\Repository\PaymentProviderRepository();
        $accountMatches=static function(int $accountId,?string $verifiedBindingDigest=null)use($evidence,$providers):bool{
            if($accountId<1)return false;
            $account=$providers->account($accountId);
            if(!$account)return false;
            if((string)$account->provider_key!==(string)$evidence->provider_key)return false;
            if((string)$account->mode!==(string)$evidence->provider_mode)return false;
            if($verifiedBindingDigest!==null&&$verifiedBindingDigest!==''){
                if(!preg_match('/^[0-9a-f]{64}$/D',$verifiedBindingDigest)||!hash_equals((string)$account->account_reference_digest,$verifiedBindingDigest))return false;
            }
            $digest=$evidence->provider_account_digest===null?null:(string)$evidence->provider_account_digest;
            if($digest!==null&&$digest!==''){
                if($verifiedBindingDigest!==null&&$verifiedBindingDigest!==''){
                    if(preg_match('/^[0-9a-f]{64}$/D',$digest)!==1)return false;
                }else{
                    $canonical=\Delnavazan\Platform\Core\Application\PaymentExecution\PaymentProviderAccountService::canonicalReference($account);
                    if($canonical===null)return false;
                    if(!hash_equals(CommercialIdempotency::evidence($canonical),$digest))return false;
                }
            }
            return true;
        };
        if($state==='deferred'){
            $recorded=$evidence->obligation_id===null?null:(int)$evidence->obligation_id;
            if($recorded!==$obligationId)return false;
            $detail=$this->retainedAttributionProofMetadata((int)$evidence->id);
            if($detail===array())return false;
            if(!isset($detail['metadata_obligation_id'])||(int)$detail['metadata_obligation_id']!==$obligationId)return false;
            if(!isset($detail['metadata_obligation_digest'])||!hash_equals((string)$obligation->obligation_reference_digest,(string)$detail['metadata_obligation_digest']))return false;
            if(array_key_exists('provider_account_id',$detail)&&!$accountMatches((int)$detail['provider_account_id'],isset($detail['provider_account_verified_digest'])?(string)$detail['provider_account_verified_digest']:null))return false;
            $acctId=isset($detail['provider_account_id'])?(int)$detail['provider_account_id']:0;
            $source=isset($detail['attribution_source'])&&is_string($detail['attribution_source'])?$detail['attribution_source']:null;
            if(array_key_exists('attribution_mapping_ids',$detail)){
                $ids=is_array($detail['attribution_mapping_ids'])?array_values(array_unique(array_filter(array_map('intval',$detail['attribution_mapping_ids']),static fn($value):bool=>$value>0))):array();
                if($ids===array()||$acctId<1)return false;
                $objects=$providers->activeObjectsByIds($ids,$acctId,true);
                if(count($objects)!==count($ids))return false;
                $proven=array();
                foreach($objects as $mapping){
                    try{\Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIntegrity::mapping($mapping);}catch(\Throwable){return false;}
                    if((int)$mapping->payment_provider_account_id!==$acctId)return false;
                    $mappedKind=(string)$mapping->canonical_kind;
                    if($mappedKind==='obligation')$proven[(int)$mapping->canonical_id]=true;
                    elseif($mappedKind==='collection_intent'){
                        $mappedObligation=$providers->obligationForCollectionIntent((int)$mapping->canonical_id);
                        if($mappedObligation===null)return false;
                        $proven[$mappedObligation]=true;
                    }else{return false;}
                }
                if(count($proven)!==1||!isset($proven[$obligationId]))return false;
            }
            if(!empty($detail['related_object_digests'])&&is_array($detail['related_object_digests'])){
                // Every active mapping currently naming this event's provider objects must still
                // point at the single target obligation: a newly added contradictory mapping for a
                // different related object blocks posting even while the original mapping remains.
                if($acctId<1)return false;
                $objects=$providers->activeObjectsByReferenceDigests($detail['related_object_digests'],$acctId,true);
                if($objects===array())return false;
                $proven=array();
                foreach($objects as $mapping){
                    try{\Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIntegrity::mapping($mapping);}catch(\Throwable){return false;}
                    if((int)$mapping->payment_provider_account_id!==$acctId)return false;
                    $mappedKind=(string)$mapping->canonical_kind;
                    if($mappedKind==='obligation')$proven[(int)$mapping->canonical_id]=true;
                    elseif($mappedKind==='collection_intent'){
                        $mappedObligation=$providers->obligationForCollectionIntent((int)$mapping->canonical_id);
                        if($mappedObligation===null)return false;
                        $proven[$mappedObligation]=true;
                    }else{return false;}
                }
                if(count($proven)!==1||!isset($proven[$obligationId]))return false;
            }
            if($source==='mapping'&&(!array_key_exists('attribution_mapping_ids',$detail)||empty($detail['attribution_mapping_ids'])))return false;
            return true;
        }
        if($state!=='unmatched')return true;
        $exception=$capacity->latestExceptionForEvidenceReason((int)$evidence->id,'unmatched_payment_evidence',true);
        if(!$exception||!is_string($exception->safe_detail)||trim($exception->safe_detail)==='')return false;
        $detail=json_decode($exception->safe_detail,true);
        if(!is_array($detail)||empty($detail['related_object_digests'])||!is_array($detail['related_object_digests']))return false;
        $accountId=isset($detail['provider_account_id'])?(int)$detail['provider_account_id']:0;
        if(!$accountMatches($accountId,isset($detail['provider_account_verified_digest'])?(string)$detail['provider_account_verified_digest']:null))return false;
        if(isset($detail['metadata_obligation_id'])&&(int)$detail['metadata_obligation_id']!==$obligationId)return false;
        if(isset($detail['metadata_obligation_digest'])&&!hash_equals((string)$obligation->obligation_reference_digest,(string)$detail['metadata_obligation_digest']))return false;
        $objects=$providers->activeObjectsByReferenceDigests($detail['related_object_digests'],$accountId,true);
        if($objects===array())return false;
        $obligations=array();
        foreach($objects as $mapping){
            try{\Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIntegrity::mapping($mapping);}catch(\Throwable){return false;}
            if((int)$mapping->payment_provider_account_id!==$accountId)return false;
            $kind=(string)$mapping->canonical_kind;
            if($kind==='obligation')$obligations[(int)$mapping->canonical_id]=true;
            elseif($kind==='collection_intent'){
                $mapped=$providers->obligationForCollectionIntent((int)$mapping->canonical_id);
                if($mapped===null)return false;
                $obligations[$mapped]=true;
            }else{return false;}
        }
        return count($obligations)===1&&isset($obligations[$obligationId]);
    }

    /** Capture the exact active mapping ids and digest-only object references for deferred attribution. */
    private function mappingProofFromDigests(array $digests,int $accountId):array{
        $digests=array_values(array_unique(array_filter($digests,static fn($value):bool=>is_string($value)&&preg_match('/^[0-9a-f]{64}$/D',$value)===1)));
        if($digests===array()||$accountId<1)return array();
        $providers=new \Delnavazan\Platform\Core\Infrastructure\Repository\PaymentProviderRepository();
        $objects=$providers->activeObjectsByReferenceDigests($digests,$accountId,true);
        $ids=array();
        foreach($objects as $mapping)$ids[]=(int)$mapping->id;
        return array('related_object_digests'=>$digests,'attribution_mapping_ids'=>array_values(array_unique($ids)));
    }

    /** Lock and prove every active mapping naming the event's objects resolves to one target obligation. */
    private function mappingDigestsMatchObligation(array $digests,int $accountId,int $obligationId):bool{
        $digests=array_values(array_unique(array_filter($digests,static fn($value):bool=>is_string($value)&&preg_match('/^[0-9a-f]{64}$/D',$value)===1)));
        if($digests===array()||$accountId<1||$obligationId<1)return false;
        $providers=new \Delnavazan\Platform\Core\Infrastructure\Repository\PaymentProviderRepository();
        $objects=$providers->activeObjectsByReferenceDigests($digests,$accountId,true);
        if($objects===array())return false;
        $proven=array();
        foreach($objects as $mapping){
            try{\Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIntegrity::mapping($mapping);}catch(\Throwable){return false;}
            if((int)$mapping->payment_provider_account_id!==$accountId)return false;
            $mappedKind=(string)$mapping->canonical_kind;
            if($mappedKind==='obligation')$proven[(int)$mapping->canonical_id]=true;
            elseif($mappedKind==='collection_intent'){
                $mappedObligation=$providers->obligationForCollectionIntent((int)$mapping->canonical_id);
                if($mappedObligation===null)return false;
                $proven[$mappedObligation]=true;
            }else{return false;}
        }
        return count($proven)===1&&isset($proven[$obligationId]);
    }

    /** Capture the exact active mapping ids that provisionally attributed unmatched evidence. */
    private function mappingAttributionProof(object $evidence):array{
        $metadata=$this->retainedAttributionProofMetadata((int)$evidence->id);
        $digests=isset($metadata['related_object_digests'])&&is_array($metadata['related_object_digests'])?$metadata['related_object_digests']:array();
        $accountId=isset($metadata['provider_account_id'])?(int)$metadata['provider_account_id']:0;
        $proof=$this->mappingProofFromDigests($digests,$accountId);
        if($proof!==array())$proof['attribution_source']='mapping';
        return $proof;
    }

    /** Build the digest-only attribution/lifecycle metadata retained with a financial exception. */
    private function metadataDetailJson(int $obligationId,string $obligationDigest,?int $accountId=null,?string $transitionAt=null,array $existing=array()):?string{
        $subset=array();
        foreach(array('provider_account_id','metadata_obligation_id','metadata_obligation_digest','transition_at','event_uid','provider_account_verified_digest','related_object_digests','attribution_mapping_ids','attribution_source') as $key){
            if(isset($existing[$key]))$subset[$key]=$existing[$key];
        }
        if(!isset($subset['provider_account_id'])&&$accountId!==null&&$accountId>0)$subset['provider_account_id']=$accountId;
        if(!isset($subset['metadata_obligation_id'])&&$obligationId>0)$subset['metadata_obligation_id']=$obligationId;
        if(!isset($subset['metadata_obligation_digest'])&&$obligationDigest!=='' )$subset['metadata_obligation_digest']=$obligationDigest;
        if(!isset($subset['transition_at'])&&$transitionAt!==null&&$transitionAt!=='')$subset['transition_at']=$transitionAt;
        if($subset===array())return null;
        $encoded=function_exists('wp_json_encode')?wp_json_encode($subset):json_encode($subset);
        return is_string($encoded)?$encoded:null;
    }

    /** Deterministic command key for one verified provider-event delivery's evidence outcome link. */
    private function financialEventLinkDigest(string $eventUid):string{
        return CommercialSupport::keyString('dzn_financial_event_link:'.$eventUid);
    }

    /**
     * Persist the delivery-to-outcome link keyed by the verified event uid, independently of
     * exception dedupe text, so maintenance can publish an owed decision after an interrupted append
     * for accepted, deferred, rejected, unmatched and reused-evidence outcomes alike.
     */
    private function recordFinancialEventEvidenceLink(string $eventUid,int $evidenceId,?object $offer=null,?object $obligation=null,?object $purchase=null,?int $actor=null,bool $conflicted=false):void{
        if($evidenceId<1||preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D',$eventUid)!==1)return;
        try{
            $digest=$this->financialEventLinkDigest($eventUid);
            if($this->repository->command($digest)!==null)return;
            $payload=CommercialIdempotency::payload(array('domain'=>CommercialRule::DOMAIN,'operation'=>'record_event_evidence_link','event_uid'=>$eventUid,'evidence_id'=>$evidenceId));
            $this->repository->insertCommand(array(
                'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'record_event_evidence_link',
                'command_key_digest'=>$digest,'command_payload_digest'=>$payload,
                'student_id'=>$offer?(int)$offer->beneficiary_student_id:null,'teacher_id'=>$offer?(int)$offer->teacher_id:null,
                'offer_id'=>$offer?(int)$offer->id:null,'obligation_id'=>$obligation?(int)$obligation->id:null,
                'purchase_id'=>$purchase?(int)$purchase->id:null,'result_state'=>$conflicted?'conflicted':'linked','result_id'=>$evidenceId,
                'created_at'=>CommercialSupport::now(),'created_by'=>$actor??CommercialSupport::actor(),
            ));
        }catch(\Throwable $e){
            if($this->repository->duplicate($e)!=='command_key_digest')throw $e;
        }
    }

    /**
     * Deterministically re-evaluate one retained refund/chargeback fact once attribution and, where
     * required, settlement are available.
     *
     * The provider facts of the retained evidence row are immutable; only attribution, lifecycle
     * state, reason and the canonical fact digest are corrected. Concurrent settlement/refund work is
     * serialised under the Student commercial account-root lock (taken before any evidence/offer row
     * lock, matching ingest), and the deterministic idempotent command returns the recorded result on
     * replay, so replaying or racing the reconciliation can never subtract the same money twice.
     *
     * @return array<string,mixed>
     */
    public function reconcileFinancialEvidence(int $evidenceId,int $obligationId,string $key):array{
        CommercialSupport::requireCapability(self::CAPABILITY);
        $actor=CommercialSupport::actor();
        $now=CommercialSupport::now();
        if($evidenceId<1||$obligationId<1||trim($key)==='')throw new \InvalidArgumentException('financial_reconciliation_required');
        $payload=CommercialIdempotency::payload(array('domain'=>CommercialRule::DOMAIN,'operation'=>'reconcile_financial_evidence','evidence_id'=>$evidenceId,'obligation_id'=>$obligationId));
        // Read-only pre-check finds the Student account root before the transaction lock order begins.
        $preEvidence=$this->payments->evidence($evidenceId);
        if(!$preEvidence)throw new \InvalidArgumentException('commercial_evidence_required');
        $preObligation=$this->repository->obligation($obligationId);
        $preOffer=$preObligation?$this->repository->offer((int)$preObligation->offer_id):null;
        if(!$preObligation||!$preOffer)throw new \InvalidArgumentException('commercial_obligation_required');
        // A no-settlement reconciliation records a historical deferred outcome; once settlement
        // exists the same logical attempt uses a distinct deterministic key so it re-evaluates
        // instead of replaying the earlier deferred result.
        $digest=CommercialSupport::keyString($key.($this->payments->settlementForObligation($obligationId)!==null?':settled':''));
        $studentId=(int)$preOffer->beneficiary_student_id;
        $this->repository->begin();
        try{
            if($winner=$this->repository->command($digest)){
                $result=$this->replayFinancialReconciliation($winner,$payload,$evidenceId);
                $this->repository->commit();
                return $result;
            }
            $this->repository->lockAccountRoot($studentId,$actor);
            $evidence=$this->payments->evidence($evidenceId,true);
            if(!$evidence)throw new \InvalidArgumentException('commercial_evidence_required');
            $offer=$this->repository->offer((int)$preOffer->id,true);
            $obligation=$this->repository->obligation($obligationId,true);
            if(!$offer||!$obligation)throw new \InvalidArgumentException('commercial_obligation_required');
            CommercialLineageValidator::assertForOffer($offer,true,$this->repository);
            $kind=(string)$evidence->evidence_kind;
            if(!in_array($kind,array('refund','chargeback'),true))throw new \InvalidArgumentException('commercial_evidence_not_reconcilable');
            if(!in_array((string)$evidence->processing_state,array('unmatched','deferred'),true)){
                $result=$this->evidenceOutcome($evidence);
                $result['reconciled']=in_array((string)$evidence->processing_state,array('accepted','rejected','reversed'),true);
                $this->repository->commit();
                return $result;
            }
            if(!$this->verifyRetainedAttribution($evidence,$obligationId,$obligation)){
                $this->exceptions->recordWithinTransaction(array(
                    'reason_code'=>'ambiguous_obligation_attribution','severity'=>'error',
                    'summary'=>'Retained financial evidence no longer proves exact attribution to the settlement obligation; it was not applied',
                    'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
                    'obligation_id'=>(int)$obligation->id,'evidence_id'=>(int)$evidence->id,'teacher_id'=>(int)$offer->teacher_id,
                    'fingerprint_value'=>(string)$evidence->provider_key.':'.(string)$evidence->evidence_reference_digest,
                ));
                $this->repository->commit();
                $outcome=$this->evidenceOutcome($evidence);
                $outcome['conflicting']=true;$outcome['conflict_reason']='ambiguous_obligation_attribution';
                return $outcome;
            }
            $providerKey=(string)$evidence->provider_key;
            $providerDigest=(string)$evidence->evidence_reference_digest;
            $wasUnmatched=(string)$evidence->processing_state==='unmatched';
            $transitionProof=$wasUnmatched?$this->mappingAttributionProof($evidence):array();
            $amount=$evidence->amount_minor===null?null:(int)$evidence->amount_minor;
            $currency=$evidence->currency===null?'':strtoupper(trim((string)$evidence->currency));
            $factDigest=$this->financialFactDigestForEvidence($evidence,$offer,$obligation);
            $purchase=$this->repository->purchaseByOffer((int)$offer->id,true);
            $ambiguousReconciledChargeback=false;
            if($kind==='chargeback'){
                $exception=$this->retainedAttributionProofMetadata((int)$evidence->id);
                $eventAccount=isset($exception['provider_account_id'])?(int)$exception['provider_account_id']:0;
                $eventTransition=isset($exception['transition_at'])?(string)$exception['transition_at']:null;
                $markerDecision=$this->chargebackMarkerDecision($providerKey,$providerDigest,$eventAccount,$amount??0,$currency,$eventTransition,$obligationId);
                if(in_array($markerDecision,array('chargeback_reversed','conflicting_payment_evidence'),true)){
                    $row=$this->rejectRetainedFinancialEvidence($evidence,$offer,$obligation,$purchase,$factDigest,$markerDecision,$providerKey,$providerDigest,$actor,$now,$transitionProof);
                    $this->insertFinancialReconciliationCommand($digest,$payload,$evidence,$offer,$obligation,$purchase,'rejected',$actor,$now);
                    $this->repository->commit();
                    $outcome=$this->evidenceOutcome($row);
                    $outcome['reconciled']=true;$outcome['rejected']=true;
                    return $outcome;
                }
                if($markerDecision==='ambiguous_chargeback_conflict')$ambiguousReconciledChargeback=true;
            }
            if($amount===null||$amount<1||$currency===''){
                $row=$this->rejectRetainedFinancialEvidence($evidence,$offer,$obligation,$purchase,$factDigest,'financial_evidence_amount_required',$providerKey,$providerDigest,$actor,$now,$transitionProof);
                $this->insertFinancialReconciliationCommand($digest,$payload,$evidence,$offer,$obligation,$purchase,'rejected',$actor,$now);
                $this->repository->commit();
                $outcome=$this->evidenceOutcome($row);
                $outcome['reconciled']=true;
                $outcome['rejected']=true;
                return $outcome;
            }
            $settlement=$this->payments->settlementForObligation((int)$obligation->id,true);
            if(!$settlement){
                // Attribution exists but the money has not settled yet: move unmatched -> deferred.
                $this->payments->updateEvidenceAttribution((int)$evidence->id,array(
                    'evidence_fact_digest'=>$factDigest,'obligation_reference_digest'=>(string)$obligation->obligation_reference_digest,
                    'processing_state'=>'deferred','reason_code'=>'awaiting_settlement',
                    'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
                    'purchase_id'=>$purchase?(int)$purchase->id:null,
                ));
                if($wasUnmatched){
                    $this->resolveUnmatchedExceptionForEvidence($evidence,'Provider financial evidence attributed; awaiting settlement',$actor,$now);
                    $this->recordFinancialEvidenceException($offer,$obligation,$purchase,(int)$evidence->id,$kind,'deferred',$transitionProof);
                }
                $this->insertFinancialReconciliationCommand($digest,$payload,$evidence,$offer,$obligation,$purchase,'deferred',$actor,$now);
                $this->repository->commit();
                $row=$this->payments->evidence((int)$evidence->id);
                $outcome=$this->evidenceOutcome($row??$evidence);
                $outcome['reconciled']=false;
                return $outcome;
            }
            $settledCurrency=strtoupper(trim((string)$settlement->currency));
            $obligationCurrency=strtoupper(trim((string)$obligation->currency));
            if($currency!==$obligationCurrency||$currency!==$settledCurrency){
                $row=$this->rejectRetainedFinancialEvidence($evidence,$offer,$obligation,$purchase,$factDigest,'currency_mismatch',$providerKey,$providerDigest,$actor,$now,$transitionProof);
                $this->insertFinancialReconciliationCommand($digest,$payload,$evidence,$offer,$obligation,$purchase,'rejected',$actor,$now);
                $this->repository->commit();
                $outcome=$this->evidenceOutcome($row);
                $outcome['reconciled']=true;
                $outcome['rejected']=true;
                return $outcome;
            }
            $decision=RefundEvidencePolicy::assess(
                (int)$settlement->amount_minor,
                $this->payments->acceptedRefundTotalForObligation((int)$obligation->id),
                $amount,
                $this->payments->acceptedChargebackTotalForObligation((int)$obligation->id)+$this->payments->legacyChargebackTotalForObligation((int)$obligation->id),
                $settledCurrency,$currency,$kind
            );
            $overExposure=false;$reasonCode=null;
            $retainedMetadata=$this->retainedAttributionProofMetadata((int)$evidence->id);
            if($transitionProof!==array())$retainedMetadata=array_merge($retainedMetadata,$transitionProof);
            $overDetail=$this->metadataDetailJson((int)$obligation->id,(string)$obligation->obligation_reference_digest,0,null,$retainedMetadata);
            if(!$decision['accepted']){
                $reason=$decision['reason_code']??RefundEvidencePolicy::OVER_REFUND_REASON;
                if(in_array($reason,array(RefundEvidencePolicy::OVER_REFUND_REASON,RefundEvidencePolicy::OVER_CHARGEBACK_REASON),true)){
                    $overExposure=true;$reasonCode=$reason;
                }else{
                    $row=$this->rejectRetainedFinancialEvidence($evidence,$offer,$obligation,$purchase,$factDigest,$reason,$providerKey,$providerDigest,$actor,$now,$transitionProof);
                    $this->insertFinancialReconciliationCommand($digest,$payload,$evidence,$offer,$obligation,$purchase,'rejected',$actor,$now);
                    $this->repository->commit();
                    $outcome=$this->evidenceOutcome($row);
                    $outcome['reconciled']=true;$outcome['rejected']=true;
                    return $outcome;
                }
            }elseif($kind==='chargeback'){
                $reasonCode=RefundEvidencePolicy::CHARGEBACK_ACCEPTED_REASON;
            }
            $this->payments->updateEvidenceAttribution((int)$evidence->id,array(
                'evidence_fact_digest'=>$factDigest,'obligation_reference_digest'=>(string)$obligation->obligation_reference_digest,
                'processing_state'=>'accepted','reason_code'=>$reasonCode,
                'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
                'purchase_id'=>$purchase?(int)$purchase->id:null,
            ));
            if($wasUnmatched)$this->resolveUnmatchedExceptionForEvidence($evidence,'Provider financial evidence attributed and accepted after reviewed reconciliation',$actor,$now);
            if($overExposure){
                $this->exceptions->recordWithinTransaction(array(
                    'reason_code'=>$reasonCode,'severity'=>'error',
                    'summary'=>'Verified provider refund/chargeback exposure exceeds the settled amount; it is preserved in full and further reimbursement is blocked pending finance review',
                    'safe_detail'=>$overDetail,
                    'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
                    'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,
                    'evidence_id'=>(int)$evidence->id,'teacher_id'=>(int)$offer->teacher_id,
                    'fingerprint_value'=>$providerKey.':'.$providerDigest,
                ));
            }else{
                $this->recordFinancialEvidenceException($offer,$obligation,$purchase,(int)$evidence->id,$kind,'reconciled',$transitionProof);
            }
            if($ambiguousReconciledChargeback){
                $this->exceptions->recordWithinTransaction(array(
                    'reason_code'=>'conflicting_payment_evidence','severity'=>'error',
                    'summary'=>'Reconciled chargeback loss conflicts with an authoritative reversal at the same or unordered provider transition; exposure is retained pending finance review',
                    'safe_detail'=>$overDetail,
                    'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
                    'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,
                    'evidence_id'=>(int)$evidence->id,'teacher_id'=>(int)$offer->teacher_id,
                    'fingerprint_value'=>$providerKey.':'.$providerDigest,
                ));
            }
            if($kind==='chargeback')$this->resolveOpenLifecycleException('chargeback_pending',$providerKey.':'.$providerDigest,'Chargeback accepted by provider; pending dispute superseded',$actor,$now);
            else $this->resolveOpenLifecycleException('refund_failed',$providerKey.':'.$providerDigest,'Refund succeeded by provider; failed delivery superseded',$actor,$now);
            $this->insertFinancialReconciliationCommand($digest,$payload,$evidence,$offer,$obligation,$purchase,'accepted',$actor,$now);
            $this->repository->commit();
            $row=$this->payments->evidence((int)$evidence->id);
            $outcome=$this->evidenceOutcome($row??$evidence);
            $outcome['reconciled']=true;
            if($overExposure)$outcome['over_exposure']=true;
            return $outcome;
        }catch(\Throwable$e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replayFinancialReconciliation($winner,$payload,$evidenceId);
            throw $e;
        }
    }

    /** Reject retained financial evidence while preserving provider facts and continuing the audit trail. */
    private function rejectRetainedFinancialEvidence(object $evidence,object $offer,object $obligation,?object $purchase,string $factDigest,string $reason,string $providerKey,string $providerDigest,int $actor,string $now,array $extraMetadata=array()):object{
        $this->resolveUnmatchedExceptionForEvidence($evidence,'Retained provider financial evidence could not be reconciled: '.$reason,$actor,$now);
        $this->payments->updateEvidenceAttribution((int)$evidence->id,array(
            'evidence_fact_digest'=>$factDigest,'obligation_reference_digest'=>(string)$obligation->obligation_reference_digest,
            'processing_state'=>'rejected','reason_code'=>$reason,
            'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
            'purchase_id'=>$purchase?(int)$purchase->id:null,
        ));
        $metadata=array_merge($this->retainedAttributionProofMetadata((int)$evidence->id),$extraMetadata);
        $detail=$this->metadataDetailJson((int)$obligation->id,(string)$obligation->obligation_reference_digest,null,null,$metadata);
        $this->exceptions->recordWithinTransaction(array(
            'reason_code'=>$reason,'severity'=>'error',
            'summary'=>'A verified refund or chargeback could not be reconciled safely; the provider fact is preserved as evidence for finance review',
            'safe_detail'=>$detail,
            'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
            'purchase_id'=>$purchase?(int)$purchase->id:null,
            'obligation_id'=>(int)$obligation->id,'evidence_id'=>(int)$evidence->id,'teacher_id'=>(int)$offer->teacher_id,
            'fingerprint_value'=>$providerKey.':'.$providerDigest,
        ));
        $row=$this->payments->evidence((int)$evidence->id);
        if(!$row)throw new \RuntimeException('commercial_evidence_required');
        return $row;
    }

    private function insertFinancialReconciliationCommand(string $digest,string $payload,object $evidence,object $offer,object $obligation,?object $purchase,string $state,int $actor,string $now):void{
        $this->repository->insertCommand(array(
            'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'reconcile_financial_evidence',
            'command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>(int)$offer->beneficiary_student_id,
            'teacher_id'=>(int)$offer->teacher_id,'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
            'purchase_id'=>$purchase?(int)$purchase->id:null,'result_state'=>$state,'result_id'=>(int)$evidence->id,
            'created_at'=>$now,'created_by'=>$actor,
        ));
    }

    private function replayFinancialReconciliation(object $command,string $payload,int $evidenceId):array{
        if(!hash_equals((string)$command->command_payload_digest,$payload))throw new \RuntimeException('Idempotency conflict');
        if((string)$command->command_domain!==CommercialRule::DOMAIN||(string)$command->operation!=='reconcile_financial_evidence')throw new \RuntimeException('Contaminated financial reconciliation command');
        $evidence=$this->payments->evidence($evidenceId);
        if(!$evidence||!CommercialValidator::evidenceValid($evidence))throw new \RuntimeException('Contaminated commercial payment result');
        $outcome=$this->evidenceOutcome($evidence);
        $outcome['reconciled']=true;
        return $outcome;
    }

    /** Normalize persisted/live reversal outcomes through one decoder. */
    public static function chargebackReversalOutcome(array $result):string{
        $state=strtolower(trim((string)($result['state']??'')));
        return $state==='conflict'?'conflicted':$state;
    }

    /**
     * Apply one authoritative reversed dispute to its accepted chargeback evidence.
     *
     * A reversal never moves money or creates a refund; it only removes the accepted chargeback
     * from the refundable-balance exposure (accepted -> reversed) and preserves the event history.
     * A reversal that disagrees with the recorded chargeback facts, or that arrives before the
     * chargeback evidence exists, leaves a durable reversal marker/exception so a later out-of-order
     * acceptance can never re-consume the balance.
     *
     * @return array{state:string,evidence_id:?int,obligation_id:?int,purchase_id:?int,offer_id:?int}
     */
    /** Persist the recoverable event-specific conflict outcome for an attribution-conflict reversal. */
    public function persistChargebackReversalConflict(int $eventId,?int $obligationId,?int $evidenceId,?int $offerId,?int $purchaseId):void{
        CommercialSupport::requireCapability(self::CAPABILITY);
        $actor=CommercialSupport::actor();
        if($eventId<1)return;
        $coreKey='dzn_phase_2a2t_chargeback_reversal:'.$eventId;
        $keyDigest=CommercialSupport::keyString($coreKey);
        if($this->repository->command($keyDigest)!==null)return;
        $payload=CommercialIdempotency::payload(array('domain'=>CommercialRule::DOMAIN,'operation'=>'apply_chargeback_reversal_conflict','event_id'=>$eventId,'obligation_id'=>$obligationId,'evidence_id'=>$evidenceId));
        $now=CommercialSupport::now();
        try{
            $this->repository->insertCommand(array(
                'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'apply_chargeback_reversal',
                'command_key_digest'=>$keyDigest,'command_payload_digest'=>$payload,'student_id'=>null,'teacher_id'=>null,
                'offer_id'=>$offerId,'obligation_id'=>$obligationId,'purchase_id'=>$purchaseId,
                'result_state'=>'conflicted','result_id'=>$evidenceId,'created_at'=>$now,'created_by'=>$actor,
            ));
        }catch(\Throwable $e){
            if($this->repository->duplicate($e)!=='command_key_digest')throw $e;
        }
    }

    /** Replay an already-committed reversal outcome for one provider event before mutable attribution is recalculated. */
    public function replayChargebackReversalCommand(int $eventId):?array{
        CommercialSupport::requireCapability(self::CAPABILITY);
        if($eventId<1)return null;
        $keyDigest=CommercialSupport::keyString('dzn_phase_2a2t_chargeback_reversal:'.$eventId);
        $winner=$this->repository->command($keyDigest);
        if($winner===null)return null;
        if((string)$winner->command_domain!==CommercialRule::DOMAIN||(string)$winner->operation!=='apply_chargeback_reversal')throw new \RuntimeException('Contaminated reversal command');
        return array(
            'state'=>self::chargebackReversalOutcome(array('state'=>(string)$winner->result_state)),
            'evidence_id'=>$winner->result_id===null?null:(int)$winner->result_id,
            'obligation_id'=>$winner->obligation_id===null?null:(int)$winner->obligation_id,
            'purchase_id'=>$winner->purchase_id===null?null:(int)$winner->purchase_id,
            'offer_id'=>$winner->offer_id===null?null:(int)$winner->offer_id,
            'idempotent'=>true,
        );
    }
    public function applyChargebackReversal(string $providerKey,string $providerReference,int $amountMinor,string $currency,?string $occurredAt,?int $obligationId,string $key,?int $providerAccountId=null,?string $transitionAt=null,array $relatedDigests=array(),?string $attributionSource=null,?int $attributionAccountId=null):array{
        $providerKey=strtolower(trim($providerKey));
        $providerReference=trim($providerReference);
        if($providerKey===''||$providerReference==='')throw new \InvalidArgumentException('chargeback_reversal_required');
        $providerDigest=CommercialIdempotency::providerReference($providerKey,$providerReference);
        $capacity=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
        $lock=$capacity->acquireNamedLock('financial:'.$providerKey.':'.$providerDigest);
        try{
            $result=$this->applyChargebackReversalLocked($providerKey,$providerReference,$amountMinor,$currency,$occurredAt,$obligationId,$key,$providerAccountId,$transitionAt,$relatedDigests,$attributionSource,$attributionAccountId);
            $evidenceId=isset($result['evidence_id'])&&$result['evidence_id']!==null?(int)$result['evidence_id']:0;
            if($evidenceId>0){
                // Post-commit seam before review draining so interruption immediately after commit is
                // observable; the owed-review marker was already written in the commit transaction.
                if(function_exists('do_action'))do_action('dzn_phase_2a2t_after_chargeback_reversal_commit',$evidenceId,(string)($result['state']??''));
                $this->ensureChargebackReviewByEvidence($evidenceId,isset($result['offer_id'])&&$result['offer_id']!==null?(int)$result['offer_id']:null,isset($result['obligation_id'])&&$result['obligation_id']!==null?(int)$result['obligation_id']:null,isset($result['purchase_id'])&&$result['purchase_id']!==null?(int)$result['purchase_id']:null,isset($result['restored_occurred_at'])?(string)$result['restored_occurred_at']:null);
            }
            return $result;
        }finally{$capacity->releaseNamedLock($lock);}
    }
    /** Durably ensure a routed review case for accepted chargeback evidence, retrying after partial failure. */
    public function ensureChargebackReviewByEvidence(int $evidenceId,?int $offerId=null,?int $obligationId=null,?int $purchaseId=null,?string $occurredAt=null):void{
        CommercialSupport::requireCapability(self::CAPABILITY);
        if($evidenceId<1)return;
        $capacity=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
        $pending=$capacity->openRestoredReviewExceptionForEvidence($evidenceId);
        $evidence=$this->payments->evidence($evidenceId);
        if(!$evidence||(string)$evidence->evidence_kind!=='chargeback'||(string)$evidence->processing_state!=='accepted'){
            if($pending!==null){
                $capacity->resolveException((int)$pending->id,'open','resolved',CommercialSupport::now(),CommercialSupport::actor(),'Restored chargeback review is no longer owed by current evidence state');
            }
            return;
        }
        $obligationId=$obligationId??($evidence->obligation_id===null?null:(int)$evidence->obligation_id);
        $purchaseId=$purchaseId??($evidence->purchase_id===null?null:(int)$evidence->purchase_id);
        $offerId=$offerId??($evidence->offer_id===null?null:(int)$evidence->offer_id);
        if($obligationId===null||$obligationId<1||$purchaseId===null||$purchaseId<1){
            $this->recordRestoredReviewPending($evidenceId,$offerId,$obligationId,$purchaseId,$occurredAt);
            return;
        }
        $occurredAt=($occurredAt===null||trim($occurredAt)==='')?($evidence->provider_occurred_at!==null?(string)$evidence->provider_occurred_at:CommercialSupport::now()):$occurredAt;
        $reference='dzn_phase_2a2t_refund_review:'.$obligationId.':'.$evidenceId.':chargeback';
        $input=array('purchase_id'=>$purchaseId,'obligation_id'=>$obligationId,'evidence_id'=>$evidenceId,'kind'=>'chargeback','evidence_channel'=>'provider_evidence','evidence_reference'=>$reference,'evidence_at'=>$occurredAt);
        try{
            $service=new \Delnavazan\Platform\Core\Application\RefundReviewService();
            if(\Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionWorkerContext::active())$service->recordRefundEvidence($input,$reference,true);
            else $service->recordRefundEvidence($input,$reference,false);
            if($pending!==null){
                $capacity->resolveException((int)$pending->id,'open','resolved',CommercialSupport::now(),CommercialSupport::actor(),'Restored chargeback routed review created');
            }
        }catch(\Throwable $error){
            $this->recordRestoredReviewPending($evidenceId,$offerId,$obligationId,$purchaseId,$occurredAt);
        }
    }
    /** Deterministic retry-marker row for a restored chargeback review obligation. */
    private function restoredReviewMarkerData(int $evidenceId,?int $offerId,?int $obligationId,?int $purchaseId,?string $occurredAt):array{
        $detail=function_exists('wp_json_encode')?wp_json_encode(array(
            'restored_chargeback_review'=>true,'evidence_id'=>$evidenceId,'obligation_id'=>$obligationId,
            'purchase_id'=>$purchaseId,'offer_id'=>$offerId,'occurred_at'=>$occurredAt,
        )):json_encode(array(
            'restored_chargeback_review'=>true,'evidence_id'=>$evidenceId,'obligation_id'=>$obligationId,
            'purchase_id'=>$purchaseId,'offer_id'=>$offerId,'occurred_at'=>$occurredAt,
        ));
        return array(
            'reason_code'=>'financial_reconciliation_pending','severity'=>'error',
            'summary'=>'Restored chargeback evidence owes its routed review case; it is retried idempotently',
            'safe_detail'=>is_string($detail)?$detail:null,
            'offer_id'=>$offerId,'obligation_id'=>$obligationId,'purchase_id'=>$purchaseId,'evidence_id'=>$evidenceId,
            'fingerprint_value'=>'restored_review:'.($obligationId??0).':'.$evidenceId,
        );
    }
    private function markRestoredReviewOwedWithinTransaction(int $evidenceId,?int $offerId,?int $obligationId,?int $purchaseId,?string $occurredAt):void{
        $this->exceptions->recordWithinTransaction($this->restoredReviewMarkerData($evidenceId,$offerId,$obligationId,$purchaseId,$occurredAt));
    }
    private function recordRestoredReviewPending(int $evidenceId,?int $offerId,?int $obligationId,?int $purchaseId,?string $occurredAt):void{
        $this->exceptions->recordAfterFailure($this->restoredReviewMarkerData($evidenceId,$offerId,$obligationId,$purchaseId,$occurredAt));
    }
    private function applyReversedChargebackState(object $evidence,object $capacity,int $actor,string $now):void{
        $state=(string)$evidence->processing_state;
        if($state==='accepted'){
            $this->payments->updateEvidenceAttribution((int)$evidence->id,array('processing_state'=>'reversed','reason_code'=>'chargeback_reversed'));
            $open=$capacity->openExceptionForEvidence((int)$evidence->id);
            if($open&&(string)$open->reason_code==='chargeback_evidence_received'){
                $capacity->resolveException((int)$open->id,'open','resolved',$now,$actor,'Chargeback reversed by provider evidence');
            }
        }elseif($state==='deferred'||$state==='unmatched'){
            $this->payments->updateEvidenceAttribution((int)$evidence->id,array('processing_state'=>'rejected','reason_code'=>'chargeback_reversed'));
            if($state==='unmatched'){
                $open=$capacity->openExceptionForEvidence((int)$evidence->id);
                if($open&&(string)$open->reason_code==='unmatched_payment_evidence'){
                    $capacity->resolveException((int)$open->id,'open','resolved',$now,$actor,'Dispute reversed before settlement');
                }
            }
        }
    }
    /** Locked mapping/account proof for a retained loss before restoration can post it. */
    private function lossAttributionStillValid(object $evidence,object $obligation,array $metadata):bool{
        if(!isset($metadata['metadata_obligation_id'])||(int)$metadata['metadata_obligation_id']!==(int)$obligation->id)return false;
        if(!isset($metadata['metadata_obligation_digest'])||!hash_equals((string)$obligation->obligation_reference_digest,(string)$metadata['metadata_obligation_digest']))return false;
        $digests=isset($metadata['related_object_digests'])&&is_array($metadata['related_object_digests'])?$metadata['related_object_digests']:array();
        if($digests===array())return true;
        $accountId=isset($metadata['provider_account_id'])&&is_numeric($metadata['provider_account_id'])?(int)$metadata['provider_account_id']:0;
        if($accountId<1)return false;
        $providers=new \Delnavazan\Platform\Core\Infrastructure\Repository\PaymentProviderRepository();
        $account=$providers->account($accountId);
        if(!$account)return false;
        if((string)$account->provider_key!==(string)$evidence->provider_key||(string)$account->mode!==(string)$evidence->provider_mode)return false;
        if(isset($metadata['provider_account_verified_digest'])&&is_string($metadata['provider_account_verified_digest'])&&$metadata['provider_account_verified_digest']!==''){
            if(!hash_equals((string)$account->account_reference_digest,(string)$metadata['provider_account_verified_digest']))return false;
        }
        // A proof carrying related provider objects must also carry the exact mapping ids captured
        // when attribution happened; an absent mapping proof can never be bypassed by detaching the
        // current mapping. The saved ids must all still be active and resolve to this obligation.
        if(!array_key_exists('attribution_mapping_ids',$metadata))return false;
        $ids=is_array($metadata['attribution_mapping_ids'])?array_values(array_unique(array_filter(array_map('intval',$metadata['attribution_mapping_ids']),static fn($value):bool=>$value>0))):array();
        if($ids===array())return false;
        $objects=$providers->activeObjectsByIds($ids,$accountId,true);
        if(count($objects)!==count($ids))return false;
        $proven=array();
        foreach($objects as $mapping){
            try{\Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIntegrity::mapping($mapping);}catch(\Throwable){return false;}
            if((int)$mapping->payment_provider_account_id!==$accountId)return false;
            $mappedKind=(string)$mapping->canonical_kind;
            if($mappedKind==='obligation')$proven[(int)$mapping->canonical_id]=true;
            elseif($mappedKind==='collection_intent'){
                $mapped=$providers->obligationForCollectionIntent((int)$mapping->canonical_id);
                if($mapped===null)return false;
                $proven[$mapped]=true;
            }else{return false;}
        }
        if(count($proven)!==1||!isset($proven[$obligation->id]))return false;
        $source=isset($metadata['attribution_source'])&&is_string($metadata['attribution_source'])?$metadata['attribution_source']:null;
        if(!in_array($source,array('metadata','mapping'),true))return false;
        return $this->reversalAttributionValid($digests,$source,$accountId,(int)$obligation->id);
    }
    /** Restore/re-evaluate a suppressed or reversed chargeback loss to counted accounting. */
    private function restoreCountedChargebackEvidence(object $evidence,?object $offer,?object $obligation,?object $purchase,int $actor,string $now):array{
        $state=(string)$evidence->processing_state;
        $reason=$evidence->reason_code===null?null:(string)$evidence->reason_code;
        if($state==='accepted')return array();
        if($state==='rejected'&&$reason!=='chargeback_reversed')return array();
        if(!in_array($state,array('reversed','rejected','deferred','unmatched'),true))return array();
        if($offer===null||$obligation===null)return array();
        $metadata=$this->retainedAttributionProofMetadata((int)$evidence->id);
        if(!$this->lossAttributionStillValid($evidence,$obligation,$metadata))return array();
        $settlement=$this->payments->settlementForObligation((int)$obligation->id,true);
        if(!$settlement){
            $this->payments->updateEvidenceAttribution((int)$evidence->id,array('processing_state'=>'deferred','reason_code'=>'awaiting_settlement'));
            return array();
        }
        $amount=$evidence->amount_minor===null?null:(int)$evidence->amount_minor;
        $currency=$evidence->currency===null?'':strtoupper(trim((string)$evidence->currency));
        if($amount===null||$amount<1||$currency==='')return array();
        $settledCurrency=strtoupper(trim((string)$settlement->currency));
        $obligationCurrency=strtoupper(trim((string)$obligation->currency));
        if($currency!==$settledCurrency||$currency!==$obligationCurrency)return array();
        $decision=RefundEvidencePolicy::assess(
            (int)$settlement->amount_minor,$this->payments->acceptedRefundTotalForObligation((int)$obligation->id),
            $amount,$this->payments->acceptedChargebackTotalForObligation((int)$obligation->id)+$this->payments->legacyChargebackTotalForObligation((int)$obligation->id),
            $settledCurrency,$currency,'chargeback'
        );
        $over=in_array($decision['reason_code']??null,array(RefundEvidencePolicy::OVER_REFUND_REASON,RefundEvidencePolicy::OVER_CHARGEBACK_REASON),true);
        if(!$decision['accepted']&&!$over)return array();
        $reasonCode=$decision['accepted']?RefundEvidencePolicy::CHARGEBACK_ACCEPTED_REASON:(string)$decision['reason_code'];
        $this->payments->updateEvidenceAttribution((int)$evidence->id,array('processing_state'=>'accepted','reason_code'=>$reasonCode));
        $detail=$this->metadataDetailJson((int)$obligation->id,(string)$obligation->obligation_reference_digest,null,null,$metadata);
        if($over){
            $this->exceptions->recordWithinTransaction(array(
                'reason_code'=>$reasonCode,'severity'=>'error',
                'summary'=>'Verified provider refund/chargeback exposure exceeds the settled amount; it is preserved in full and further reimbursement is blocked pending finance review',
                'safe_detail'=>$detail,
                'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
                'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,
                'evidence_id'=>(int)$evidence->id,'teacher_id'=>(int)$offer->teacher_id,
                'fingerprint_value'=>(string)$evidence->provider_key.':'.(string)$evidence->evidence_reference_digest,
            ));
        }else{
            $this->recordFinancialEvidenceException($offer,$obligation,$purchase,(int)$evidence->id,'chargeback','restored',$metadata);
        }
        $restoredOccurredAt=$evidence->provider_occurred_at!==null?(string)$evidence->provider_occurred_at:$now;
        // The routed review obligation is written inside the same restoration transaction, before
        // commit, so a stop immediately after commit cannot lose it; replay and maintenance drain it.
        $this->markRestoredReviewOwedWithinTransaction((int)$evidence->id,(int)$offer->id,(int)$obligation->id,$purchase?(int)$purchase->id:null,$restoredOccurredAt);
        return array('restored_accepted_evidence_id'=>(int)$evidence->id,'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,'purchase_id'=>$purchase?(int)$purchase->id:null,'restored_occurred_at'=>$restoredOccurredAt);
    }
    private function reversalAttributionWriteConflict(object $capacity,string $providerKey,string $providerDigest,string $key,string $payload,?object $offer,?object $obligation,?object $purchase,int $evidenceId,int $actor,string $now):array{
        $encoded=function_exists('wp_json_encode')?wp_json_encode(array('provider_reference_digest'=>$providerDigest,'conflict_reason'=>'attribution_write_revalidation_failed')):json_encode(array('provider_reference_digest'=>$providerDigest,'conflict_reason'=>'attribution_write_revalidation_failed'));
        $this->exceptions->recordWithinTransaction(array(
            'reason_code'=>'conflicting_payment_evidence','severity'=>'error',
            'summary'=>'A reversal\'s provider-object attribution changed before its write boundary; exposure and reversal markers were not changed',
            'safe_detail'=>is_string($encoded)?$encoded:null,
            'student_id'=>$offer?(int)$offer->beneficiary_student_id:null,'offer_id'=>$offer?(int)$offer->id:null,
            'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>$obligation?(int)$obligation->id:null,
            'evidence_id'=>$evidenceId>0?$evidenceId:null,'teacher_id'=>$offer?(int)$offer->teacher_id:null,
            'fingerprint_value'=>$providerKey.':'.$providerDigest,
        ));
        $this->repository->insertCommand(array(
            'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'apply_chargeback_reversal',
            'command_key_digest'=>$key,'command_payload_digest'=>$payload,'student_id'=>$offer?(int)$offer->beneficiary_student_id:null,
            'teacher_id'=>$offer?(int)$offer->teacher_id:null,'offer_id'=>$offer?(int)$offer->id:null,
            'obligation_id'=>$obligation?(int)$obligation->id:null,'purchase_id'=>$purchase?(int)$purchase->id:null,
            'result_state'=>'conflicted','result_id'=>$evidenceId>0?$evidenceId:null,'created_at'=>$now,'created_by'=>$actor,
        ));
        $this->repository->commit();
        return array('state'=>'conflicted','evidence_id'=>$evidenceId>0?$evidenceId:null,'obligation_id'=>$obligation?(int)$obligation->id:null,'purchase_id'=>$purchase?(int)$purchase->id:null,'offer_id'=>$offer?(int)$offer->id:null);
    }
    private function applyChargebackReversalLocked(string $providerKey,string $providerReference,int $amountMinor,string $currency,?string $occurredAt,?int $obligationId,string $key,?int $providerAccountId=null,?string $transitionAt=null,array $relatedDigests=array(),?string $attributionSource=null,?int $attributionAccountId=null):array{
        CommercialSupport::requireCapability(self::CAPABILITY);
        $actor=CommercialSupport::actor();
        $now=CommercialSupport::now();
        if(trim($key)==='')throw new \InvalidArgumentException('chargeback_reversal_required');
        if($transitionAt!==null)$transitionAt=CommercialSupport::utc($transitionAt,'Valid provider transition time required');
        $providerDigest=CommercialIdempotency::providerReference($providerKey,$providerReference);
        $digest=CommercialSupport::keyString($key);
        $payload=CommercialIdempotency::payload(array('domain'=>CommercialRule::DOMAIN,'operation'=>'apply_chargeback_reversal','provider_key'=>$providerKey,'provider_reference_digest'=>$providerDigest,'amount_minor'=>$amountMinor,'currency'=>strtoupper(trim($currency)),'obligation_id'=>$obligationId,'provider_account_id'=>$providerAccountId,'transition_at'=>$transitionAt));
        $this->repository->begin();
        try{
            if($winner=$this->repository->command($digest)){
                if(!hash_equals((string)$winner->command_payload_digest,$payload)||(string)$winner->command_domain!==CommercialRule::DOMAIN||(string)$winner->operation!=='apply_chargeback_reversal')throw new \RuntimeException('Idempotency conflict');
                $this->repository->commit();
                return array('state'=>self::chargebackReversalOutcome(array('state'=>(string)$winner->result_state)),'evidence_id'=>$winner->result_id===null?null:(int)$winner->result_id,'obligation_id'=>$winner->obligation_id===null?null:(int)$winner->obligation_id,'purchase_id'=>$winner->purchase_id===null?null:(int)$winner->purchase_id,'offer_id'=>$winner->offer_id===null?null:(int)$winner->offer_id,'idempotent'=>true);
            }
            $existing=$this->payments->evidenceByProviderReference($providerKey,$providerDigest);
            $capacity=new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository();
            $history=$this->reversalObservationHistory($providerDigest);
            $attributionAccount=$attributionAccountId??$providerAccountId;
            if(!$existing){
                $offerContext=null;$obligationContext=null;$purchaseContext=null;
                if($obligationId!==null&&$obligationId>0){
                    $obligationContext=$this->repository->obligation($obligationId);
                    if($obligationContext){
                        $offerContext=$this->repository->offer((int)$obligationContext->offer_id);
                        if($offerContext)$purchaseContext=$this->repository->purchaseByOffer((int)$offerContext->id);
                    }
                }
                if(!$this->reversalAttributionValid($relatedDigests,$attributionSource,$attributionAccount,$obligationId)){
                    return $this->reversalAttributionWriteConflict($capacity,$providerKey,$providerDigest,$digest,$payload,$offerContext,$obligationContext,$purchaseContext,0,$actor,$now);
                }
                $incoming=$this->makeReversalObservation($amountMinor,strtoupper(trim($currency)),$providerAccountId,$obligationId,$transitionAt);
                $combined=array_merge($history['observations'],array($incoming));
                $conflict=empty($history['ok'])||empty($history['complete'])||$this->reversalObservationsConflict($combined);
                if($conflict){
                    $this->recordReversalObservation($capacity,$providerKey,$providerDigest,$incoming,$digest,$offerContext,$obligationContext,$purchaseContext,$actor,$now,0,true,null,null);
                    $this->repository->insertCommand(array(
                        'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'apply_chargeback_reversal',
                        'command_key_digest'=>$digest,'command_payload_digest'=>$payload,
                        'student_id'=>$offerContext?(int)$offerContext->beneficiary_student_id:null,
                        'teacher_id'=>$offerContext?(int)$offerContext->teacher_id:null,
                        'offer_id'=>$offerContext?(int)$offerContext->id:null,'obligation_id'=>$obligationId,
                        'purchase_id'=>$purchaseContext?(int)$purchaseContext->id:null,'result_state'=>'conflicted','result_id'=>null,
                        'created_at'=>$now,'created_by'=>$actor,
                    ));
                    $this->repository->commit();
                    return array('state'=>'conflicted','evidence_id'=>null,'obligation_id'=>$obligationId,'purchase_id'=>null,'offer_id'=>null);
                }
                $this->recordReversalObservation($capacity,$providerKey,$providerDigest,$incoming,$digest,$offerContext,$obligationContext,$purchaseContext,$actor,$now,0,false,null,null);
                $this->repository->insertCommand(array(
                    'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'apply_chargeback_reversal',
                    'command_key_digest'=>$digest,'command_payload_digest'=>$payload,
                    'student_id'=>$offerContext?(int)$offerContext->beneficiary_student_id:null,
                    'teacher_id'=>$offerContext?(int)$offerContext->teacher_id:null,
                    'offer_id'=>$offerContext?(int)$offerContext->id:null,'obligation_id'=>$obligationId,
                    'purchase_id'=>$purchaseContext?(int)$purchaseContext->id:null,'result_state'=>'reversed','result_id'=>null,
                    'created_at'=>$now,'created_by'=>$actor,
                ));
                $this->repository->commit();
                return array('state'=>'reversed','evidence_id'=>null,'obligation_id'=>$obligationId,'purchase_id'=>null,'offer_id'=>null);
            }
            $offer=$existing->offer_id===null?null:$this->repository->offer((int)$existing->offer_id);
            $studentId=$offer?(int)$offer->beneficiary_student_id:0;
            if($studentId>0)$this->repository->lockAccountRoot($studentId,$actor);
            $evidence=$this->payments->evidence((int)$existing->id,true);
            if(!$evidence)throw new \RuntimeException('commercial_evidence_required');
            $offer=$evidence->offer_id===null?null:$this->repository->offer((int)$evidence->offer_id,true);
            $obligation=$evidence->obligation_id===null?null:$this->repository->obligation((int)$evidence->obligation_id,true);
            $purchase=$offer?$this->repository->purchaseByOffer((int)$offer->id,true):null;
            if(!$this->reversalAttributionValid($relatedDigests,$attributionSource,$attributionAccount,$obligationId??($evidence->obligation_id===null?null:(int)$evidence->obligation_id))){
                return $this->reversalAttributionWriteConflict($capacity,$providerKey,$providerDigest,$digest,$payload,$offer,$obligation,$purchase,(int)$evidence->id,$actor,$now);
            }
            $priorState=(string)$evidence->processing_state;
            $priorReason=$evidence->reason_code===null?null:(string)$evidence->reason_code;
            $lossMetadata=$this->retainedAttributionProofMetadata((int)$evidence->id);
            $effectiveObligation=$obligationId??($evidence->obligation_id===null?null:(int)$evidence->obligation_id);
            // The loss's own stored obligation proves reversal authority directly. An unmatched loss has
            // no such attribution yet: its authority is resolved only after a mapping proves the
            // obligation under lock during reconciliation, never from reversal metadata alone.
            $lossFacts=$this->chargebackLossFacts($evidence,$lossMetadata);
            $effectiveAccount=$providerAccountId??(isset($lossMetadata['provider_account_id'])&&is_numeric($lossMetadata['provider_account_id'])?(int)$lossMetadata['provider_account_id']:null);
            $incoming=$this->makeReversalObservation($amountMinor,strtoupper(trim($currency)),$effectiveAccount,$effectiveObligation,$transitionAt);
            $combined=array_merge($history['observations'],array($incoming));
            $historyWithIncoming=array('ok'=>!empty($history['ok'])&&!empty($history['complete']),'complete'=>!empty($history['complete']),'observations'=>$combined);
            $authority=$this->evaluateChargebackAuthority($historyWithIncoming,$lossFacts);
            $legacyProofMissing=$this->isLegacyAcceptedChargeback($evidence)&&$lossFacts===null;
            $lossTransition=$lossFacts['transition_at']??(isset($lossMetadata['transition_at'])&&is_string($lossMetadata['transition_at'])?$lossMetadata['transition_at']:null);
            $incomingConflict=empty($history['ok'])||empty($history['complete'])
                ||$this->reversalObservationsConflict($combined)
                ||($authority['authority']==='ambiguous')
                ||!empty($authority['conflict'])
                ||(string)$evidence->evidence_kind!=='chargeback'
                ||($evidence->amount_minor!==null&&(int)$evidence->amount_minor!==$amountMinor)
                ||($evidence->currency!==null&&strtoupper(trim((string)$evidence->currency))!==strtoupper(trim($currency)))
                ||($obligationId!==null&&$evidence->obligation_id!==null&&(int)$evidence->obligation_id!==$obligationId)
                ||$legacyProofMissing
                ||($providerAccountId!==null&&isset($lossMetadata['provider_account_id'])&&(int)$lossMetadata['provider_account_id']>0&&$providerAccountId!==(int)$lossMetadata['provider_account_id'])
                ||($transitionAt!==null&&$lossTransition!==null&&$transitionAt<=$lossTransition)
                ||($priorState==='rejected'&&$priorReason!=='chargeback_reversed');
            if($authority['authority']==='reversed'){
                $this->applyReversedChargebackState($evidence,$capacity,$actor,$now);
                if($incomingConflict){
                    $this->recordReversalObservation($capacity,$providerKey,$providerDigest,$incoming,$digest,$offer,$obligation,$purchase,$actor,$now,(int)$evidence->id,true,null,null);
                    $this->repository->insertCommand(array(
                        'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'apply_chargeback_reversal',
                        'command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>$offer?(int)$offer->beneficiary_student_id:null,
                        'teacher_id'=>$offer?(int)$offer->teacher_id:null,'offer_id'=>$offer?(int)$offer->id:null,
                        'obligation_id'=>$obligation?(int)$obligation->id:null,'purchase_id'=>$purchase?(int)$purchase->id:null,
                        'result_state'=>'conflicted','result_id'=>(int)$evidence->id,'created_at'=>$now,'created_by'=>$actor,
                    ));
                    $this->repository->commit();
                    return array('state'=>'conflicted','evidence_id'=>(int)$evidence->id,'obligation_id'=>$obligation?(int)$obligation->id:null,'purchase_id'=>$purchase?(int)$purchase->id:null,'offer_id'=>$offer?(int)$offer->id:null);
                }
                $this->recordReversalObservation($capacity,$providerKey,$providerDigest,$incoming,$digest,$offer,$obligation,$purchase,$actor,$now,(int)$evidence->id,false,$priorState,$priorReason);
                $this->resolveOpenLifecycleException('chargeback_pending',$providerKey.':'.$providerDigest,'Dispute reversed/closed by provider; pending state superseded',$actor,$now);
                $this->repository->insertCommand(array(
                    'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'apply_chargeback_reversal',
                    'command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>$offer?(int)$offer->beneficiary_student_id:null,
                    'teacher_id'=>$offer?(int)$offer->teacher_id:null,'offer_id'=>$offer?(int)$offer->id:null,
                    'obligation_id'=>$obligation?(int)$obligation->id:null,'purchase_id'=>$purchase?(int)$purchase->id:null,
                    'result_state'=>'reversed','result_id'=>(int)$evidence->id,'created_at'=>$now,'created_by'=>$actor,
                ));
                $this->repository->commit();
                return array('state'=>'reversed','evidence_id'=>(int)$evidence->id,'obligation_id'=>$obligation?(int)$obligation->id:null,'purchase_id'=>$purchase?(int)$purchase->id:null,'offer_id'=>$offer?(int)$offer->id:null);
            }
            $restored=$this->restoreCountedChargebackEvidence($evidence,$offer,$obligation,$purchase,$actor,$now);
            $this->recordReversalObservation($capacity,$providerKey,$providerDigest,$incoming,$digest,$offer,$obligation,$purchase,$actor,$now,(int)$evidence->id,true,null,null);
            $this->repository->insertCommand(array(
                'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'apply_chargeback_reversal',
                'command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>$offer?(int)$offer->beneficiary_student_id:null,
                'teacher_id'=>$offer?(int)$offer->teacher_id:null,'offer_id'=>$offer?(int)$offer->id:null,
                'obligation_id'=>$obligation?(int)$obligation->id:null,'purchase_id'=>$purchase?(int)$purchase->id:null,
                'result_state'=>'conflicted','result_id'=>(int)$evidence->id,'created_at'=>$now,'created_by'=>$actor,
            ));
            $this->repository->commit();
            return array_merge(array('state'=>'conflicted','evidence_id'=>(int)$evidence->id,'obligation_id'=>$obligation?(int)$obligation->id:null,'purchase_id'=>$purchase?(int)$purchase->id:null,'offer_id'=>$offer?(int)$offer->id:null),$restored);
        }catch(\Throwable$e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest))){
                if(!hash_equals((string)$winner->command_payload_digest,$payload)||(string)$winner->command_domain!==CommercialRule::DOMAIN||(string)$winner->operation!=='apply_chargeback_reversal')throw new \RuntimeException('Idempotency conflict');
                return array('state'=>self::chargebackReversalOutcome(array('state'=>(string)$winner->result_state)),'evidence_id'=>$winner->result_id===null?null:(int)$winner->result_id,'obligation_id'=>$winner->obligation_id===null?null:(int)$winner->obligation_id,'purchase_id'=>$winner->purchase_id===null?null:(int)$winner->purchase_id,'offer_id'=>$winner->offer_id===null?null:(int)$winner->offer_id,'idempotent'=>true);
            }
            throw $e;
        }
    }

    /** Retain one digest-only reversal observation and its visible conflict/state authority. */
    private function recordReversalObservation(object $capacity,string $providerKey,string $providerDigest,array $observation,string $observationKey,?object $offer,?object $obligation,?object $purchase,int $actor,string $now,int $evidenceId,bool $conflict,?string $priorState=null,?string $priorReason=null):void{
        $detail=array(
            'provider_reference_digest'=>$providerDigest,'reversal_observation'=>true,
            'amount_minor'=>$observation['amount_minor'],'currency'=>$observation['currency'],
            'provider_account_id'=>$observation['provider_account_id'],'obligation_id'=>$observation['obligation_id'],
            'transition_at'=>$observation['transition_at'],
        );
        if($evidenceId>0){$detail['evidence_id']=$evidenceId;$detail['prior_processing_state']=$priorState;$detail['prior_reason_code']=$priorReason;}
        if($conflict)$detail['observation_conflict']=true;
        $json=function_exists('wp_json_encode')?wp_json_encode($detail):json_encode($detail);
        $encoded=is_string($json)?$json:null;
        if($conflict){
            $this->exceptions->recordWithinTransaction(array(
                'reason_code'=>'conflicting_payment_evidence','severity'=>'error',
                'summary'=>'A provider reversal observation conflicts with recorded attribution or another reversal; chargeback exposure is retained pending finance review',
                'safe_detail'=>$encoded,
                'student_id'=>$offer?(int)$offer->beneficiary_student_id:null,'offer_id'=>$offer?(int)$offer->id:null,
                'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>$obligation?(int)$obligation->id:null,
                'evidence_id'=>$evidenceId>0?$evidenceId:null,'teacher_id'=>$offer?(int)$offer->teacher_id:null,
                'fingerprint_value'=>$providerKey.':'.$providerDigest.':'.$observationKey.':conflict',
            ));
            return;
        }
        $canonical=$capacity->exceptionByFingerprint($this->chargebackReversalFingerprint($providerKey,$providerDigest));
        $fingerprintValue=$canonical===null?$providerKey.':'.$providerDigest:$providerKey.':'.$providerDigest.':'.$observationKey;
        $this->exceptions->recordWithinTransaction(array(
            'reason_code'=>'chargeback_reversed','severity'=>'warning',
            'summary'=>$canonical===null
                ?'A provider dispute was reversed or closed without an accepted chargeback or an accepted chargeback was reversed; the refundable balance reflects the authoritative state'
                :'A further consistent provider reversal observation was retained for the dispute',
            'safe_detail'=>$encoded,
            'student_id'=>$offer?(int)$offer->beneficiary_student_id:null,'offer_id'=>$offer?(int)$offer->id:null,
            'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>$obligation?(int)$obligation->id:null,
            'evidence_id'=>$evidenceId>0?$evidenceId:null,'teacher_id'=>$offer?(int)$offer->teacher_id:null,
            'fingerprint_value'=>$fingerprintValue,
        ));
    }

    /** Refuse evidence that cannot be accepted, and keep the evidence plus its reason durable. */
    private function reject(object $offer,object $obligation,string $providerKey,string $providerDigest,string $factDigest,string $kind,?int $amount,?string $currency,?string $occurredAt,?string $obligationDigest,?string $accountDigest,array $evidence,int $actor,string $now,string $reason,string $providerMode,?string $eventUid=null,bool $conflicting=false,?string $safeDetail=null,?string $fingerprintValue=null):array{
        $purchase=$this->repository->purchaseByOffer((int)$offer->id);
        $evidenceId=$this->payments->insertEvidence(array(
            'uid'=>Identifier::uid(),'reference_code'=>null,'provider_key'=>$providerKey,'provider_account_digest'=>$accountDigest,'provider_mode'=>$providerMode,
            'evidence_reference_digest'=>$providerDigest,'evidence_fact_digest'=>$factDigest,'evidence_kind'=>$kind,'amount_minor'=>$amount,'currency'=>$currency,
            'obligation_reference_digest'=>$obligationDigest,'provider_occurred_at'=>$occurredAt,'ingested_at'=>$now,
            'processing_state'=>'rejected','reason_code'=>$reason,'offer_id'=>(int)$offer->id,
            'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,'created_at'=>$now,'created_by'=>$actor,
        ));
        $summary=match($reason){
            RefundEvidencePolicy::OVER_REFUND_REASON=>'A provider refund would exceed the settled amount; it is preserved as evidence and excluded from the refundable total',
            RefundEvidencePolicy::OVER_CHARGEBACK_REASON=>'A provider chargeback would exceed the settled amount; it is preserved as evidence and excluded from the refundable total',
            'currency_mismatch'=>'Provider financial evidence currency does not match the settled obligation; it is preserved as evidence without conversion',
            'financial_evidence_amount_required'=>'Provider financial evidence arrived without an exact amount and currency; it is preserved as evidence for finance review',
            'chargeback_reversed'=>'An accepted chargeback is already superseded by an authoritative reversal; the later evidence is preserved for review',
            'payment_after_booking_closure'=>'A verified payment arrived after its continuation was closed; it is preserved as evidence for finance review and never reactivates the booking',
            'ambiguous_obligation_attribution'=>'Provider object mappings for this financial evidence no longer prove one obligation; the fact is preserved for review without posting',
            default=>'Verified provider evidence could not be accepted for this obligation',
        };
        $this->exceptions->recordWithinTransaction(array(
            'reason_code'=>$reason,'severity'=>in_array($reason,array('amount_mismatch','currency_mismatch','conflicting_payment_evidence','ambiguous_obligation_attribution','late_payment_after_offer_window','payment_after_booking_closure',RefundEvidencePolicy::OVER_REFUND_REASON,RefundEvidencePolicy::OVER_CHARGEBACK_REASON,'financial_evidence_amount_required','chargeback_reversed'),true)?'error':'warning',
            'summary'=>$summary,
            'safe_detail'=>$safeDetail,
            'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
            'obligation_id'=>(int)$obligation->id,'evidence_id'=>$evidenceId,'teacher_id'=>(int)$offer->teacher_id,
            'fingerprint_value'=>$fingerprintValue??$providerKey.':'.$providerDigest,
        ));
        if($eventUid!==null)$this->recordFinancialEventEvidenceLink($eventUid,$evidenceId,$offer,$obligation,$purchase,$actor,$conflicting);
        $this->repository->commit();
        $row=$this->payments->evidence($evidenceId);
        $outcome=$this->evidenceOutcome($row);
        $outcome['rejected']=true;
        if($conflicting){$outcome['conflicting']=true;$outcome['conflict_reason']='ambiguous_obligation_attribution';}
        return $outcome;
    }

    private function createPurchase(object $offer,int $evidenceId,string $occurredAt,string $now,int $actor):int{
        return $this->repository->insertPurchase(array(
            'uid'=>Identifier::uid(),'reference_code'=>null,'offer_id'=>(int)$offer->id,
            'beneficiary_student_id'=>(int)$offer->beneficiary_student_id,'product_id'=>(int)$offer->product_id,
            'currency'=>(string)$offer->currency,'amount_minor'=>(int)$offer->amount_due_minor,'plan_kind'=>(string)$offer->plan_kind,
            'state'=>'accepted','reconciliation_state'=>'none','accepted_at'=>$occurredAt,'first_evidence_id'=>$evidenceId,
            'purchase_version'=>1,'created_at'=>$now,'created_by'=>$actor,'updated_at'=>$now,'updated_by'=>$actor,
        ));
    }
    private function ensureEntitlement(int $purchaseId,object $offer,string $now,int $actor):int{
        $existing=$this->repository->entitlementForPurchase($purchaseId,true);
        if($existing)return (int)$existing->id;
        return $this->repository->insertEntitlement(array(
            'uid'=>Identifier::uid(),'reference_code'=>null,'purchase_id'=>$purchaseId,
            'beneficiary_student_id'=>(int)$offer->beneficiary_student_id,'session_count'=>(int)$offer->committed_sessions,
            'state'=>'issued','term_id'=>null,'enrolment_id'=>null,'issued_at'=>$now,'bound_at'=>null,
            'entitlement_version'=>1,'created_at'=>$now,'created_by'=>$actor,'updated_at'=>$now,'updated_by'=>$actor,
        ));
    }
    /**
     * Consume the exact commercial benefits represented by the accepted immutable offer.
     *
     * Runs inside the purchase-acceptance transaction. The promotion row (and the adjustment row)
     * are locked before their limits or state are read, so concurrent acceptance can never exceed a
     * global or per-beneficiary limit, and an adjustment can never discount two purchases. Every
     * check is revalidated against the recorded snapshot rather than trusted from issuance time, and
     * a repeat of the same acceptance converges on the existing redemption/consumption.
     */
    private function consumeBenefits(object $offer,string $occurredAt,string $now,int $actor):void{
        $offerId=(int)$offer->id;
        $studentId=(int)$offer->beneficiary_student_id;
        if($offer->promotion_id!==null){
            $promotion=$this->repository->promotion((int)$offer->promotion_id,true);
            if(!$promotion)throw new \InvalidArgumentException('commercial_promotion_integrity_conflict');
            $redeemed=$this->repository->redemptionForOffer($offerId);
            if($redeemed&&(int)$redeemed->promotion_id!==(int)$promotion->id)throw new \InvalidArgumentException('commercial_promotion_integrity_conflict');
            if(!$redeemed){
                $recorded=(int)($offer->promotion_amount_minor??0);
                if($recorded<1)throw new \InvalidArgumentException('commercial_promotion_integrity_conflict');
                $prior=$this->repository->purchasesForBeneficiary($studentId);
                $eligibility=(new CommercialPromotionService($this->repository))->resolveEligibility($promotion,$studentId,(int)$offer->product_id,(string)$offer->currency,(int)$offer->base_amount_minor,$occurredAt,$prior!==array(),$this->repository,true);
                if(!$eligibility['eligible'])throw new \InvalidArgumentException('promotion_ineligible:'.$eligibility['reason']);
                if((int)$eligibility['amount_minor']!==$recorded)throw new \InvalidArgumentException('promotion_snapshot_conflict');
                $sequence=$this->repository->redemptionCount((int)$promotion->id,true)+1;
                if($promotion->max_redemptions!==null&&$sequence>(int)$promotion->max_redemptions)throw new \InvalidArgumentException('promotion_usage_limit_reached');
                $beneficiaryCount=$this->repository->beneficiaryRedemptionCount((int)$promotion->id,$studentId,true);
                if($beneficiaryCount+1>(int)$promotion->per_beneficiary_limit)throw new \InvalidArgumentException('promotion_beneficiary_limit_reached');
                $this->repository->insertRedemption(array(
                    'uid'=>Identifier::uid(),'promotion_id'=>(int)$promotion->id,'beneficiary_student_id'=>$studentId,
                    'offer_id'=>$offerId,'redemption_sequence'=>$sequence,'state'=>'consumed','consumed_at'=>$now,
                    'revoked_at'=>null,'revoked_by'=>null,'reason_code'=>null,'created_at'=>$now,'created_by'=>$actor,
                ));
            }
        }
        if($offer->account_adjustment_id!==null){
            // The locked source already proved exact correspondence to the immutable
            // commercial_offer_adjustments snapshot (identity, economics, pipeline order, recomputed
            // value against the post-promotion running amount and the re-derived snapshot digest)
            // through the canonical lineage validator; only the state transition remains here.
            $adjustment=$this->repository->adjustment((int)$offer->account_adjustment_id,true);
            if(!$adjustment)throw new \InvalidArgumentException('commercial_adjustment_integrity_conflict');
            if((int)$adjustment->beneficiary_student_id!==$studentId)throw new \InvalidArgumentException('commercial_adjustment_beneficiary_mismatch');
            if($adjustment->product_id!==null&&(int)$adjustment->product_id!==(int)$offer->product_id)throw new \InvalidArgumentException('commercial_adjustment_product_mismatch');
            if((string)$adjustment->kind==='fixed'&&(string)$adjustment->currency!==(string)$offer->currency)throw new \InvalidArgumentException('commercial_adjustment_currency_mismatch');
            if((int)($offer->account_adjustment_amount_minor??0)<1)throw new \InvalidArgumentException('commercial_adjustment_integrity_conflict');
            $state=(string)$adjustment->state;
            if($state==='consumed'){
                if((int)$adjustment->consumed_offer_id!==$offerId)throw new \InvalidArgumentException('commercial_adjustment_already_consumed');
                return;
            }
            if($state!=='granted')throw new \InvalidArgumentException('commercial_adjustment_not_available');
            $sequence=$this->repository->maxAdjustmentEventSequence((int)$adjustment->id)+1;
            $this->repository->updateAdjustmentState((int)$adjustment->id,(int)$adjustment->adjustment_version,array(
                'state'=>'consumed','consumed_offer_id'=>$offerId,'consumed_at'=>$now,'updated_at'=>$now,'updated_by'=>$actor,
            ));
            $this->repository->insertAdjustmentEvent(array(
                'uid'=>Identifier::uid(),'adjustment_id'=>(int)$adjustment->id,'event_sequence'=>$sequence,
                'event_type'=>'consumed','from_state'=>'granted','to_state'=>'consumed','offer_id'=>$offerId,
                'reason_code'=>'accepted_purchase','evidence_channel'=>(string)$offer->evidence_channel,
                'evidence_reference_digest'=>(string)$offer->evidence_reference_digest,'occurred_at'=>$occurredAt,
                'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
            ));
        }
    }
    /**
     * A continuation offer is closed for payment once its case is not continuing. A released
     * reservation alone is the normal post-handoff state of a continuing case and must not close
     * later instalments or idempotent activation retries.
     */
    private function continuationClosed(object $offer):bool{
        return PostIntroContinuationClosure::forOffer($offer,$this->continuations);
    }
    private function funding():CommercialTermFundingService{return new CommercialTermFundingService($this->repository,$this->payments);}
    private function evidenceOutcome(object $evidence):array{
        $purchaseId=$evidence->purchase_id===null?null:(int)$evidence->purchase_id;
        $entitlementId=null;
        if($purchaseId!==null){$entitlement=$this->repository->entitlementForPurchase($purchaseId);$entitlementId=$entitlement?(int)$entitlement->id:null;}
        return array(
            'evidence_id'=>(int)$evidence->id,'processing_state'=>(string)$evidence->processing_state,
            'reason_code'=>$evidence->reason_code===null?null:(string)$evidence->reason_code,
            'offer_id'=>$evidence->offer_id===null?null:(int)$evidence->offer_id,
            'obligation_id'=>$evidence->obligation_id===null?null:(int)$evidence->obligation_id,
            'purchase_id'=>$purchaseId,'entitlement_id'=>$entitlementId,
            'effective_sessions'=>$evidence->offer_id===null?0:$this->funding()->effectiveSessions((int)$evidence->offer_id),
            'rejected'=>(string)$evidence->processing_state==='rejected','repaired'=>false,
            'created'=>false,'idempotent'=>true,
        );
    }
    private function replay(object $command,string $payload):array{
        if(!hash_equals((string)$command->command_payload_digest,$payload))throw new \RuntimeException('Idempotency conflict');
        if((string)$command->command_domain!==CommercialRule::DOMAIN||(string)$command->operation!=='ingest_payment_evidence')throw new \RuntimeException('Contaminated commercial payment command');
        $evidence=$this->payments->evidence((int)$command->result_id);
        if(!$evidence||!CommercialValidator::evidenceValid($evidence))throw new \RuntimeException('Contaminated commercial payment result');
        return $this->evidenceOutcome($evidence);
    }
}
