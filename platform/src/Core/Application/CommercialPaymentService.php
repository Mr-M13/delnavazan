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

    /** Ingest one provider evidence fact. Duplicate evidence converges; it never settles twice. */
    public function ingest(array $input,string $key):array{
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
            // Every duplicate-evidence path compares the recorded immutable fact identity through
            // the one canonical recovery boundary: identical facts converge, a material difference
            // is preserved and routed.
            return $this->convergeExistingEvidence($existing,$factDigest,$offer,$obligation,$providerKey,$providerDigest,false);
        }
        if($obligation===null||$offer===null){
            // Unattributable evidence is never guessed: it is preserved and routed for reconciliation.
            return $this->recordUnattributed($input,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,$providerMode);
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
            if($kind!=='success')return $this->recordNonSettlement($offer,$obligation,$kind,$providerKey,$providerDigest,$factDigest,$amount,$currency,$occurredAt,$accountDigest,$evidence,$digest,$payload,$actor,$now,$providerMode);
            // A continuation closed by booking cancellation, decline or another terminal decision
            // can never accept a delayed payment silently. The verified evidence is preserved and
            // routed to a commercial exception; no settlement, purchase or entitlement is created.
            if($this->continuationClosed($offer)){
                $this->repository->commit();
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,'payment_after_booking_closure',$providerMode);
            }

            // Exact, provider-neutral acceptance checks. Nothing here can be influenced by a client.
            if(!in_array((string)$offer->state,array('issued','accepted'),true)){
                $this->repository->commit();
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,'invalid_or_expired_offer',$providerMode);
            }
            // The offer window bounds the initial checkout only. An accepted commitment remains
            // collectable for its later obligations even after that original hold.
            if((string)$offer->state==='issued'&&$offer->expires_at!==null&&$occurredAt!==null&&$occurredAt>(string)$offer->expires_at){
                $this->repository->commit();
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,'late_payment_after_offer_window',$providerMode);
            }
            if((int)$obligation->amount_minor!==(int)$amount){
                $this->repository->commit();
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,'amount_mismatch',$providerMode);
            }
            if((string)$obligation->currency!==(string)$currency){
                $this->repository->commit();
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,'currency_mismatch',$providerMode);
            }
            $settlement=$this->payments->settlementForObligation((int)$obligation->id,true);
            if($settlement){
                $this->repository->commit();
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,$obligationDigest,$accountDigest,$evidence,$actor,$now,'conflicting_payment_evidence',$providerMode);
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
            $this->repository->commit();
            return $result;
        }catch(\Throwable$e){
            $this->repository->rollback();
            $constraint=$this->repository->duplicate($e)??$this->payments->duplicate($e);
            if($constraint==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replay($winner,$payload);
            // A concurrent duplicate of the same provider reference converges on the recorded fact:
            // identical facts are idempotent, a material difference is preserved and routed.
            if(in_array($constraint,array('provider_reference','evidence_id'),true)){
                $recorded=$this->payments->evidenceByProviderReference($providerKey,$providerDigest);
                if($recorded)return $this->convergeExistingEvidence($recorded,$factDigest,$offer,$obligation,$providerKey,$providerDigest,false);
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
            if((string)$offer->state==='issued'&&$offer->expires_at!==null&&$occurredAt>(string)$offer->expires_at)throw new \InvalidArgumentException('late_payment_after_offer_window');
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
    private function recordUnattributed(array $input,string $providerKey,string $providerDigest,string $factDigest,string $kind,?int $amount,?string $currency,?string $occurredAt,?string $obligationDigest,?string $accountDigest,array $evidence,int $actor,string $now,string $providerMode):array{
        $requiresAttribution=in_array($kind,array('success','refund','chargeback'),true);
        $this->payments->begin();
        try{
            $existing=$this->payments->evidenceByProviderReference($providerKey,$providerDigest,true);
            if($existing){
                $outcome=$this->convergeExistingEvidence($existing,$factDigest,null,null,$providerKey,$providerDigest,true);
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
                $this->exceptions->recordWithinTransaction(array(
                    'reason_code'=>'unmatched_payment_evidence','severity'=>'warning',
                    'summary'=>'Provider evidence could not be attributed to a Platform obligation',
                    'evidence_id'=>$evidenceId,'fingerprint_value'=>$providerKey.':'.$providerDigest,
                ));
            }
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
            if($existing)return $this->convergeExistingEvidence($existing,$factDigest,null,null,$providerKey,$providerDigest,false);
            throw $e;
        }
    }

    /** A non-success fact is durable evidence with no financial or academic consequence. */
    private function recordNonSettlement(object $offer,object $obligation,string $kind,string $providerKey,string $providerDigest,string $factDigest,?int $amount,?string $currency,?string $occurredAt,?string $accountDigest,array $evidence,string $digest,string $payload,int $actor,string $now,string $providerMode):array{
        $purchase=$this->repository->purchaseByOffer((int)$offer->id);
        // A refund is money returned, so it is measured against the settled amount. A fact that would
        // exceed the remaining refundable amount is still preserved, but it is rejected with a
        // controlled reason and excluded from the refunded total: it can never silently over-refund.
        // The caller already holds the Student account-root lock, so this read is serialised with
        // every other refund ingestion for the same account.
        if($kind==='refund'&&$amount!==null){
            $settlement=$this->payments->settlementForObligation((int)$obligation->id,true);
            $decision=RefundEvidencePolicy::assess(
                $settlement?(int)$settlement->amount_minor:0,
                $this->payments->acceptedRefundTotalForObligation((int)$obligation->id),
                $amount
            );
            if(!$decision['accepted']){
                return $this->reject($offer,$obligation,$providerKey,$providerDigest,$factDigest,$kind,$amount,$currency,$occurredAt,(string)$obligation->obligation_reference_digest,$accountDigest,$evidence,$actor,$now,$decision['reason_code']??RefundEvidencePolicy::OVER_REFUND_REASON,$providerMode);
            }
        }
        $evidenceId=$this->payments->insertEvidence(array(
            'uid'=>Identifier::uid(),'reference_code'=>null,'provider_key'=>$providerKey,'provider_account_digest'=>$accountDigest,'provider_mode'=>$providerMode,
            'evidence_reference_digest'=>$providerDigest,'evidence_fact_digest'=>$factDigest,'evidence_kind'=>$kind,'amount_minor'=>$amount,'currency'=>$currency,
            'obligation_reference_digest'=>(string)$obligation->obligation_reference_digest,'provider_occurred_at'=>$occurredAt,
            'ingested_at'=>$now,'processing_state'=>'accepted','reason_code'=>null,'offer_id'=>(int)$offer->id,
            'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,'created_at'=>$now,'created_by'=>$actor,
        ));
        if($kind==='refund'||$kind==='chargeback'){
            $chargeback=$kind==='chargeback';
            $this->exceptions->recordWithinTransaction(array(
                'reason_code'=>$chargeback?'chargeback_evidence_received':'refund_evidence_received',
                'severity'=>$chargeback?'error':'warning',
                'summary'=>$chargeback
                    ?'Chargeback evidence recorded; settlement and academic consequences require explicit authority'
                    :'Refund evidence recorded; academic and commercial consequences require explicit authority',
                'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
                'obligation_id'=>(int)$obligation->id,'evidence_id'=>$evidenceId,'teacher_id'=>(int)$offer->teacher_id,
                'fingerprint_value'=>$evidenceId,
            ));
        }
        $this->repository->insertCommand(array(
            'uid'=>Identifier::uid(),'command_domain'=>CommercialRule::DOMAIN,'operation'=>'ingest_payment_evidence',
            'command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>(int)$offer->beneficiary_student_id,
            'teacher_id'=>(int)$offer->teacher_id,'offer_id'=>(int)$offer->id,'obligation_id'=>(int)$obligation->id,
            'purchase_id'=>$purchase?(int)$purchase->id:null,'result_state'=>'recorded','result_id'=>$evidenceId,
            'created_at'=>$now,'created_by'=>$actor,
        ));
        $this->repository->commit();
        $row=$this->payments->evidence($evidenceId);
        return $this->evidenceOutcome($row);
    }

    /** Refuse evidence that cannot be accepted, and keep the evidence plus its reason durable. */
    private function reject(object $offer,object $obligation,string $providerKey,string $providerDigest,string $factDigest,string $kind,?int $amount,?string $currency,?string $occurredAt,?string $obligationDigest,?string $accountDigest,array $evidence,int $actor,string $now,string $reason,string $providerMode):array{
        $purchase=$this->repository->purchaseByOffer((int)$offer->id);
        $evidenceId=$this->payments->insertEvidence(array(
            'uid'=>Identifier::uid(),'reference_code'=>null,'provider_key'=>$providerKey,'provider_account_digest'=>$accountDigest,'provider_mode'=>$providerMode,
            'evidence_reference_digest'=>$providerDigest,'evidence_fact_digest'=>$factDigest,'evidence_kind'=>$kind,'amount_minor'=>$amount,'currency'=>$currency,
            'obligation_reference_digest'=>$obligationDigest,'provider_occurred_at'=>$occurredAt,'ingested_at'=>$now,
            'processing_state'=>'rejected','reason_code'=>$reason,'offer_id'=>(int)$offer->id,
            'purchase_id'=>$purchase?(int)$purchase->id:null,'obligation_id'=>(int)$obligation->id,'created_at'=>$now,'created_by'=>$actor,
        ));
        $this->exceptions->recordWithinTransaction(array(
            'reason_code'=>$reason,'severity'=>in_array($reason,array('amount_mismatch','currency_mismatch','conflicting_payment_evidence','late_payment_after_offer_window','payment_after_booking_closure',RefundEvidencePolicy::OVER_REFUND_REASON),true)?'error':'warning',
            'summary'=>$reason===RefundEvidencePolicy::OVER_REFUND_REASON
                ?'A provider refund would exceed the settled amount; it is preserved as evidence and excluded from the refundable total'
                :($reason==='payment_after_booking_closure'
                    ?'A verified payment arrived after its continuation was closed; it is preserved as evidence for finance review and never reactivates the booking'
                    :'Verified provider evidence could not be accepted for this obligation'),
            'student_id'=>(int)$offer->beneficiary_student_id,'offer_id'=>(int)$offer->id,
            'obligation_id'=>(int)$obligation->id,'evidence_id'=>$evidenceId,'teacher_id'=>(int)$offer->teacher_id,
            'fingerprint_value'=>$providerKey.':'.$providerDigest,
        ));
        $this->repository->commit();
        $row=$this->payments->evidence($evidenceId);
        $outcome=$this->evidenceOutcome($row);
        $outcome['rejected']=true;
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
