<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationAttemptRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationOutboxRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationSuppressionRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationTemplateRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationWorkflowRepository;

/**
 * §6.6/§9/§8.1 — the system-actor dispatch runtime: lease, hand off, close, recover.
 *
 * S owns no transport: hand-off happens only through `NotificationTransportPort`, which receives an
 * already-authorised, idempotent, channel-neutral command. The lease counter is the existing
 * `platform_outbox.attempt_count`, incremented exactly once per acquisition, and the two exhaustion gates
 * are read in the contract's fixed order — the ceiling first, the window second — so every closure has
 * exactly one deterministic shape.
 */
final class NotificationDispatchService {
    private const CAPABILITY='dzn_operate_notification_dispatch';
    public function __construct(
        private ?NotificationRepository $repository=null,
        private ?NotificationWorkflowRepository $workflows=null,
        private ?NotificationOutboxRepository $outbox=null,
        private ?NotificationAttemptRepository $attempts=null,
        private ?NotificationTransportPort $transport=null,
        private ?NotificationSubjectReadPort $subjects=null,
        private ?NotificationRecipientReadPort $recipients=null,
        private ?NotificationSuppressionRepository $suppressions=null,
        private ?NotificationTemplateRepository $templates=null
    ){
        $this->repository??=new NotificationRepository();
        $this->workflows??=new NotificationWorkflowRepository();
        $this->outbox??=new NotificationOutboxRepository();
        $this->attempts??=new NotificationAttemptRepository();
        $this->suppressions??=new NotificationSuppressionRepository();
        $this->templates??=new NotificationTemplateRepository();
    }

    /**
     * Claim one lease: re-read the aggregate and the outbox row under the S lock order, re-evaluate the
     * frozen required set, then write `status='leased'` with the attempt row in the same transaction.
     *
     * A lost race simply loses the claim: the status transition is guarded on the exact prior value, and the
     * lease token's unique key makes a duplicate lease impossible.
     */
    public function claimLease(array $input,string $key):array{
        NotificationSupport::requireCapability(self::CAPABILITY);
        $actor=NotificationSupport::actor();
        $evidence=NotificationSupport::evidence($input);
        $digest=NotificationSupport::keyDigest($key);
        $now=NotificationSupport::now();
        // §6.5/§9: a queued notification whose mandatory window has already closed is expired before any
        // claim set is read, so it can never be leased and sent outside its window.
        $this->expireOverdue($evidence,$now,$actor);
        for($pass=0;$pass<3;$pass++){
        $candidates=$this->outbox->claimable($now,1);
        if($candidates===array())return array('claimed'=>false,'reason'=>'no_claimable_work');
        $row=$candidates[0];
        $notificationId=(int)$row->notification_id;
        $this->repository->begin();
        try{
            $notification=$this->repository->find($notificationId,true);
            if(!$notification||(string)$notification->state!=='queued')throw new \RuntimeException('invalid_notification_state');
            $locked=$this->outbox->row((int)$row->id,true);
            // §10: the claim set is re-validated under the guard, not trusted from the pre-lock read — a row a
            // concurrent deferral or retry moved into the future is no longer claimable, so the loser observes
            // the moved instant instead of leasing work the notification itself postponed.
            if(!$locked||(string)$locked->status!=='queued'||$locked->leased_at!==null||(string)$locked->expires_at<=$now
                ||$locked->scheduled_for===null||(string)$locked->available_at>$now)throw new \RuntimeException('notification_lease_not_acquired');
            $version=$this->workflows->version((int)$notification->workflow_version_id,true);
            $this->requireFrozenVersion($version);
            // §7.3/§10: prove the aggregate, mirror and attempt history under lock before any eligibility/lease.
            $integrity=$this->aggregateGuard($notification,$version,$locked);
            if($retryRefusal=$integrity['retry_refusal']??null)return $this->refuseRetry($notification,$locked,$evidence,$digest,$now,$actor,$retryRefusal);
            $policy=$integrity['policy'];
            // §9: the claim re-evaluates the complete frozen required set and the suppression check before
            // any lease exists, and a notification that is no longer eligible is closed terminally here.
            $guard=$this->guardEligibility($notification,$version,$now);
            if((string)$guard['outcome']['outcome']!=='pass')return $this->refuseClaim($notification,$locked,$guard,$evidence,$digest,$now,$actor);
            $token=NotificationSupport::uid();
            $tokenDigest=hash_hmac('sha256','lease:'.$token,NotificationSupport::salt());
            $leaseExpires=NotificationSupport::addSeconds($now,(int)$policy['retry_initial_backoff_seconds']);
            if($leaseExpires===null)throw new \InvalidArgumentException('retry_schedule_divergence');
            $attemptCount=$this->outbox->lease((int)$locked->id,$now,$tokenDigest);
            $attemptId=$this->attempts->insertAttempt(array(
                'uid'=>NotificationSupport::uid(),'notification_id'=>$notificationId,'outbox_id'=>(int)$locked->id,
                'attempt_sequence'=>$attemptCount,'lease_token_digest'=>$tokenDigest,'state'=>'leased',
                'leased_at'=>$now,'lease_expires_at'=>$leaseExpires,'finished_at'=>null,'outcome_code'=>null,'failure_class'=>null,
                'duration_ms'=>null,'applied_jitter_bp'=>null,'base_backoff_seconds'=>null,'backoff_seconds'=>null,'next_available_at'=>null,
                'attempt_version'=>1,'created_at'=>$now,'updated_at'=>$now,'created_by'=>$actor,'updated_by'=>$actor,
            ));
            $this->repository->transition($notificationId,'queued',array('state'=>'dispatching','updated_at'=>$now,'updated_by'=>$actor));
            $this->repository->insertEvent($this->eventRow($notificationId,'dispatching','queued','dispatching','dispatching',$evidence,$now,$actor,$guard['bound_digest']));
            $this->attempts->insertEvent(array(
                'uid'=>NotificationSupport::uid(),'attempt_id'=>$attemptId,'event_sequence'=>1,'event_type'=>'leased',
                'from_state'=>null,'to_state'=>'leased','reason_code'=>'leased','occurred_at'=>$now,'recorded_at'=>$now,
                'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
            ));
            $this->repository->insertCommand(array(
                'uid'=>NotificationSupport::uid(),'command_domain'=>NotificationRule::DOMAIN,'operation'=>'claim_lease',
                'command_key_digest'=>$digest,'command_payload_digest'=>NotificationSupport::payloadDigest(array('domain'=>NotificationRule::DOMAIN,'operation'=>'claim_lease','notification_id'=>$notificationId,'attempt_sequence'=>$attemptCount)),
                'notification_id'=>$notificationId,'result_state'=>'dispatching','result_id'=>$attemptId,'created_at'=>$now,'created_by'=>$actor,
            ));
            $this->repository->commit();
            return array('claimed'=>true,'notification_id'=>$notificationId,'attempt_id'=>$attemptId,'attempt_sequence'=>$attemptCount,'lease_expires_at'=>$leaseExpires,'state'=>'dispatching');
        }catch(\Throwable $e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return array('claimed'=>false,'reason'=>'idempotent_replay','attempt_id'=>(int)$winner->result_id,'state'=>(string)$winner->result_state);
            if(str_contains($e->getMessage(),'notification_lease_not_acquired'))return array('claimed'=>false,'reason'=>'lost_race');
            if($this->isRowLocalIntegrityFailure($e)){
                $refusal=in_array($e->getMessage(),array('tier_f_instant_unavailable','tier_f_instant_divergence'),true)?$e->getMessage():'provider_outcome_unknown';
                if($this->quarantineCorruptRow($notificationId,(int)$row->id,$evidence,$digest,$now,$actor,$refusal))continue;
            }
            throw $e;
        }
        }
        return array('claimed'=>false,'reason'=>'no_claimable_work');
    }
    /** ORP-NOT-005: row-local corruption vs storage-wide unavailability. */
    private function isRowLocalIntegrityFailure(\Throwable $error):bool{
        return in_array($error->getMessage(),array('attempt_lifecycle_invalid','workflow_rule_set_mutated','terminal_reason_invalid','retry_exhaustion_invalid','retry_window_exhaustion_invalid','retry_schedule_divergence','eligibility_abort_invalid','lease_cancellation_invalid','schedule_derivation_divergence','tier_f_instant_unavailable','tier_f_instant_divergence'),true);
    }
    /** Isolate one corrupt queued row for review without touching its attempt evidence. */
    private function quarantineCorruptRow(int $notificationId,int $outboxId,array $evidence,string $digest,string $now,int $actor,string $refusalCode='provider_outcome_unknown'):bool{
        $this->repository->begin();
        try{
            $notification=$this->repository->find($notificationId,true);
            $row=$this->outbox->row($outboxId,true);
            if(!$notification||!$row||(string)$notification->state!=='queued'||(string)$row->status!=='queued'||$row->leased_at!==null){
                $this->repository->rollback();return false;
            }
            $quarantineDigest=hash_hmac('sha256','notification_row_quarantine:'.$notificationId.':'.$outboxId.':'.$digest,NotificationSupport::salt());
            $this->refuseClaim($notification,$row,array('outcome'=>array('outcome'=>$refusalCode,'code'=>$refusalCode),'suppression_id'=>null,'bound_digest'=>null),$evidence,$quarantineDigest,$now,$actor);
            return true;
        }catch(\Throwable $e){$this->repository->rollback();throw $e;}
    }

    /**
     * §9 — re-evaluate the complete frozen required set and the suppression check on the claim path.
     *
     * A notification that is no longer eligible moves to its controlled terminal state without a send.
     */
    public function reEvaluateEligibility(int $attemptId,array $input,string $key):array{
        NotificationSupport::requireCapability(self::CAPABILITY);
        $actor=NotificationSupport::actor();
        $evidence=NotificationSupport::evidence($input);
        $digest=NotificationSupport::keyDigest($key);
        $attempt=$this->attempts->find($attemptId);
        if(!$attempt||$attempt->finished_at!==null)throw new \RuntimeException('notification_not_found');
        $notificationId=(int)$attempt->notification_id;
        $notification=$this->repository->find($notificationId);
        if(!$notification)throw new \RuntimeException('notification_not_found');
        $version=$this->workflows->version((int)$notification->workflow_version_id);
        $this->requireFrozenVersion($version);
        $this->repository->begin();
        try{
            $now=NotificationSupport::now();
            // §6.2/§6.8: every required fact is resolved through its own read port under the guard — subject,
            // recipient, consent, guardian authority and the active suppression — never hard-coded eligible.
            $guard=$this->guardEligibility($notification,$version,$now);
            $outcome=$guard['outcome'];
            if($outcome['outcome']!=='pass'){
                $code=(string)$outcome['code'];
                $state=NotificationRule::controlledState($code);
                $fields=array('state'=>$state,'failure_reason_code'=>$code,'updated_at'=>$now,'updated_by'=>$actor);
                if($code==='suppressed'&&$guard['suppression_id']!==null)$fields['suppression_id']=(int)$guard['suppression_id'];
                $this->repository->transition($notificationId,(string)$notification->state,$fields);
                $this->repository->insertEvent($this->eventRow($notificationId,$state,(string)$notification->state,$state,$code,$evidence,$now,$actor,$guard['bound_digest']));
                // §6.6/§9: an attempt that was already open when the re-evaluation refused the notification
                // is its own audited closure — `eligibility_abort` carrying the refusal code identically on
                // the attempt and the notification — never a retryable retry closure. It derives and
                // persists no retry schedule, appends its own attempt event and re-arms nothing.
                $this->attempts->closeAttempt((int)$attempt->id,array(
                    'state'=>'failed','finished_at'=>$now,'outcome_code'=>$code,
                    'failure_class'=>NotificationRule::ELIGIBILITY_ABORT_CLASS,'updated_at'=>$now,'updated_by'=>$actor,
                ));
                $this->attempts->insertEvent($this->attemptEvent((int)$attempt->id,'failed',(string)$attempt->state,'failed',$code,$now,$actor));
                $this->outbox->closeAny((int)$attempt->outbox_id,$state,$code);
                $this->repository->commit();
                return array('eligible'=>false,'outcome'=>$code,'state'=>$state);
            }
            $this->repository->insertEvent($this->eventRow($notificationId,'dispatching',(string)$notification->state,'dispatching','dispatching',$evidence,$now,$actor,$guard['bound_digest']));
            $this->repository->commit();
            return array('eligible'=>true,'outcome'=>'pass');
        }catch(\Throwable $e){
            $this->repository->rollback();
            throw $e;
        }
    }

    /**
     * §13 — hand the already-authorised command to the channel-neutral port. S stores no provider
     * identifier and no raw payload: only the acknowledgement and, on a permanent refusal, one member of
     * the closed §6.6 terminal-reason vocabulary.
     *
     * The command is built here from the persisted aggregate and its proved frozen snapshot alone; the
     * caller's `evidence_channel`/`evidence_reference`/`evidence_at` envelope is used for the audit trail
     * and can contribute nothing to what the transport receives.
     */
    public function handOff(int $attemptId,array $authorisedCommand,string $key):array{
        NotificationSupport::requireCapability(self::CAPABILITY);
        if($this->transport===null)throw new \RuntimeException('notification_transport_port_required');
        $actor=NotificationSupport::actor();
        $digest=NotificationSupport::keyDigest($key);
        $attempt=$this->attempts->find($attemptId);
        if(!$attempt||$attempt->finished_at!==null)throw new \RuntimeException('notification_not_found');
        // §9/§6.8: a successful re-evaluation of the complete frozen required set — every fact re-resolved
        // through the subject, recipient and suppression sources — is an unavoidable prerequisite to any
        // hand-off, so a consent withdrawal or a suppression that appeared while the work sat queued closes
        // the notification without a send.
        $eligibility=$this->reEvaluateEligibility($attemptId,$authorisedCommand,$key.':eligibility');
        if(($eligibility['eligible']??false)!==true)return array('attempt_id'=>$attemptId,'state'=>(string)($eligibility['state']??'failed'),'eligible'=>false,'outcome'=>(string)($eligibility['outcome']??'ineligible'),'acknowledged'=>false,'permanent_failure'=>null);
        $notification=$this->repository->find((int)$attempt->notification_id);
        if(!$notification)throw new \RuntimeException('notification_not_found');
        // §6.4/§13: the channel-neutral command is built from the frozen snapshot — the resolved
        // `template_version_id`, the contract-proved variable codes and the decrypted parameter envelope —
        // never from a caller-supplied payload. It is built *before* the reservation, so an unavailable
        // cipher or an unprovable variable contract leaves the attempt `leased` and the work claimable.
        try{$command=$this->authorisedCommand($notification,$attempt);}catch(\RuntimeException $error){
            if($error->getMessage()!=='ineligible_subject_state')throw $error;
            if((string)$notification->intent_key!=='STUDENT_ACCOUNT_CLAIM_ISSUED')throw $error;
            return $this->abortStaleClaimGeneration($attemptId,$authorisedCommand,$key);
        }
        // §6.6/§10: the durable hand-off reservation — the exact `leased → handed_off` transition plus its
        // digest-only command row — commits *before* the port is called, so one attempt can never be handed
        // off twice and a replay of the same key never reaches the port again.
        $reservation=$this->reserveHandOff($attemptId,$digest,$actor,$notification,$command,$authorisedCommand,$key);
        if(($reservation['reserved']??false)!==true)return $reservation;
        // Re-read the durable state after reservation so a cancelled/abandoned attempt never reaches a provider.
        $liveAttempt=$this->attempts->find($attemptId);
        $liveNotification=$liveAttempt?$this->repository->find((int)$liveAttempt->notification_id):null;
        if(!$liveAttempt||$liveAttempt->finished_at!==null||(string)$liveAttempt->state!=='handed_off'
            ||!$liveNotification||(string)$liveNotification->state!=='dispatching'){
            return array('attempt_id'=>$attemptId,'state'=>$liveNotification?(string)$liveNotification->state:'failed','handed_off'=>false,'acknowledged'=>false,'permanent_failure'=>null,'outcome'=>'dispatch_cancelled');
        }
        // The attempt stays open until the outcome is recorded: `handed_off → acknowledged | failed`.
        $response=$this->transport->handoff($command);
        $result=array(
            'attempt_id'=>$attemptId,'state'=>'handed_off','handed_off'=>true,
            'acknowledged'=>(bool)($response['acknowledged']??false),
            'permanent_failure'=>$response['permanent_failure']??null,
            'ambiguous'=>!empty($response['ambiguous']),
            'retryable'=>!empty($response['retryable']),
        );
        foreach(array('provider_attempted','provider_evidence_digest','provider_evidence_at','provider_outcome','channel') as $key){
            if(array_key_exists($key,$response))$result[$key]=$response[$key];
        }
        // ORP-NOT-005: only closed per-channel outcome codes cross the service boundary. Raw adapter
        // responses, provider payloads and channel identifiers outside the bounded shape are discarded.
        $outcomes=self::safeChannelOutcomes($response['channels']??($response['channel_outcomes']??array()));
        if($outcomes!==array())$result['channel_outcomes']=$outcomes;
        // ORP-NOT-005: only a transport outcome that explicitly proves pre-send non-acceptance for this
        // exact attempt can authorize the durable verified-retry marker. The proof is bound to the attempt.
        $preSend=empty($response['acknowledged'])&&empty($response['ambiguous'])&&!empty($response['retryable'])
            &&($response['permanent_failure']??null)===null
            &&($outcomes===array()||array_values(array_unique($outcomes))===array('retryable'));
        if($preSend)$result['pre_send_retry_proof']=self::preSendRetryProof($liveAttempt);
        return $result;
    }
    /** Exact-attempt proof issued only from a verified pre-send transport result. */
    private static function preSendRetryProof(object $attempt):string{
        return hash_hmac('sha256','notification_pre_send_retry:'.(int)$attempt->id.':'.(int)$attempt->notification_id.':'.(int)$attempt->attempt_sequence.':'.(string)$attempt->lease_token_digest,NotificationSupport::salt());
    }
    /** Normalise a transport result map to bounded channel keys and closed outcome codes. */
    private static function safeChannelOutcomes($channels):array{
        if(!is_array($channels))return array();
        $outcomes=array();
        foreach($channels as $channel=>$result){
            $name=strtolower(trim((string)$channel));
            if(preg_match('/^[a-z][a-z0-9_]{0,15}$/',$name)!==1)continue;
            if(is_string($result)&&in_array($result,NotificationRule::CHANNEL_OUTCOMES,true)){$outcomes[$name]=$result;continue;}
            if(!is_array($result))continue;
            if(!empty($result['acknowledged']))$outcomes[$name]='acknowledged';
            elseif(!empty($result['ambiguous']))$outcomes[$name]='ambiguous';
            elseif(!empty($result['retryable'])||!empty($result['pre_send_retryable']))$outcomes[$name]='retryable';
            elseif(trim((string)($result['permanent_failure']??''))!=='')$outcomes[$name]='refused';
            else $outcomes[$name]='unknown';
        }
        ksort($outcomes);
        return $outcomes;
    }

    /**
     * §6.6/§10 — the durable, idempotent hand-off reservation.
     *
     * One transaction locks the aggregate, its outbox row and the attempt row in the fixed S lock order and
     * moves the attempt `leased → handed_off` exactly once: the transition is guarded on the persisted source
     * state, on the outbox row carrying the *same* lease token and on a lease that has not elapsed, and the
     * digest-only command row is written in the same transaction. A replay of the same key, and a second
     * hand-off of an attempt already reserved, both return the persisted reservation without touching the
     * port; a closed attempt, a lease held under another token and an elapsed lease are refused outright —
     * an elapsed lease belongs to recovery, never to the port.
     */
    private function reserveHandOff(int $attemptId,string $digest,int $actor,object $observedNotification,array $parameters,array $input,string $key):array{
        $now=NotificationSupport::now();
        $this->repository->begin();
        try{
            if($winner=$this->repository->command($digest)){$this->repository->commit();return $this->replayHandOff($attemptId,$winner);}
            $attempt=$this->attempts->find($attemptId);
            if(!$attempt||$attempt->finished_at!==null)throw new \RuntimeException('notification_not_found');
            $notification=$this->repository->find((int)$attempt->notification_id,true);
            if(!$notification)throw new \RuntimeException('notification_not_found');
            $row=$this->outbox->row((int)$attempt->outbox_id,true);
            if(!$row)throw new \RuntimeException('notification_outbox_row_required');
            $locked=$this->attempts->find($attemptId,true);
            if(!$locked||$locked->finished_at!==null)throw new \RuntimeException('notification_not_found');
            if((string)$locked->state==='handed_off'){$this->repository->commit();return array('attempt_id'=>$attemptId,'state'=>'handed_off','handed_off'=>true,'acknowledged'=>false,'permanent_failure'=>null,'replay'=>true);}
            if((string)$locked->state!=='leased')throw new \RuntimeException('notification_attempt_state_conflict');
            if((string)$locked->lease_expires_at<=$now){$this->repository->commit();return array('attempt_id'=>$attemptId,'state'=>'leased','handed_off'=>false,'acknowledged'=>false,'permanent_failure'=>null,'outcome'=>NotificationRule::LEASE_EXPIRED_OUTCOME);}
            if((string)$notification->state!=='dispatching'||(string)$row->status!=='leased'||$row->leased_at===null||(string)$row->lease_token_digest!==(string)$locked->lease_token_digest)throw new \RuntimeException('notification_attempt_state_conflict');
            if((string)$notification->intent_key==='STUDENT_ACCOUNT_CLAIM_ISSUED'){
                if((int)$notification->id!==(int)$observedNotification->id||!StudentAccountClaimNotificationGuard::lockCurrent($notification,$parameters)){
                    $this->repository->rollback();
                    return $this->abortStaleClaimGeneration($attemptId,$input,$key);
                }
            }
            $this->attempts->closeAttempt($attemptId,array('state'=>'handed_off','updated_at'=>$now,'updated_by'=>$actor));
            $this->attempts->insertEvent($this->attemptEvent($attemptId,'handed_off','leased','handed_off','handed_off',$now,$actor));
            $this->repository->insertCommand(array(
                'uid'=>NotificationSupport::uid(),'command_domain'=>NotificationRule::DOMAIN,'operation'=>'hand_off',
                'command_key_digest'=>$digest,'command_payload_digest'=>NotificationSupport::payloadDigest(array('domain'=>NotificationRule::DOMAIN,'operation'=>'hand_off','attempt_id'=>$attemptId)),
                'notification_id'=>(int)$locked->notification_id,'result_state'=>'handed_off','result_id'=>$attemptId,'created_at'=>$now,'created_by'=>$actor,
            ));
            $this->repository->commit();
            return array('attempt_id'=>$attemptId,'state'=>'handed_off','handed_off'=>true,'acknowledged'=>false,'permanent_failure'=>null,'reserved'=>true);
        }catch(\Throwable $e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replayHandOff($attemptId,$winner);
            throw $e;
        }
    }
    /** One hand-off key names one attempt: a replay never reaches the port and never rewrites a result. */
    private function replayHandOff(int $attemptId,object $winner):array{
        if((int)$winner->result_id!==$attemptId)throw new \RuntimeException(NotificationRule::REPLAY_CONFLICT);
        return array('attempt_id'=>$attemptId,'state'=>(string)$winner->result_state,'handed_off'=>true,'acknowledged'=>false,'permanent_failure'=>null,'replay'=>true);
    }

    /**
     * §6.6/§9 — close one attempt with a non-terminal or terminal class.
     *
     * A terminal class closes the notification as terminal `failed` with its own declared vocabulary
     * member, at every attempt sequence. A non-terminal closure is measured by the two gates in order: at
     * the ceiling it is `failed`/`retry_exhausted`; with an attempt remaining a clamp that leaves a usable
     * window re-arms by moving `available_at` alone, and a clamp that leaves none is
     * `expired`/`retry_window_exhausted`.
     */
    public function recordOutcome(int $attemptId,array $input,string $key,string $operation='record_outcome'):array{
        NotificationSupport::requireCapability(self::CAPABILITY);
        $actor=NotificationSupport::actor();
        $evidence=NotificationSupport::evidence($input);
        $digest=NotificationSupport::keyDigest($key);
        $acknowledged=!empty($input['acknowledged']);
        $failureClass=trim((string)($input['failure_class']??''));
        $reason=trim((string)($input['reason_code']??''));
        $preSendProof=trim((string)($input['pre_send_retry_proof']??''));
        $ackDiagnostic=trim((string)($input['acknowledgement_diagnostic']??''));
        if(!$acknowledged&&!in_array($failureClass,NotificationRule::FAILURE_CLASSES,true))throw new \InvalidArgumentException('terminal_reason_invalid');
        if($ackDiagnostic!==''&&!NotificationRule::acknowledgementDiagnostic($ackDiagnostic))throw new \InvalidArgumentException('terminal_reason_invalid');
        $this->repository->begin();
        try{
            if($winner=$this->repository->command($digest)){$this->repository->commit();return array('attempt_id'=>$attemptId,'state'=>(string)$winner->result_state,'created'=>false,'idempotent'=>true);}
            // §10: the attempt row is only ever locked *last*, after the aggregate and its outbox row, so the
            // fixed order aggregate → outbox row → attempt row holds on every path and a hand-off racing a
            // closure on one attempt can never deadlock. The ids are discovered by an unlocked read first.
            $attempt=$this->attempts->find($attemptId);
            if(!$attempt||$attempt->finished_at!==null)throw new \RuntimeException('notification_not_found');
            $notification=$this->repository->find((int)$attempt->notification_id,true);
            if(!$notification)throw new \RuntimeException('notification_not_found');
            $row=$this->outbox->row((int)$attempt->outbox_id,true);
            if(!$row)throw new \RuntimeException('notification_outbox_row_required');
            $attempt=$this->attempts->find($attemptId,true);
            if(!$attempt||$attempt->finished_at!==null)throw new \RuntimeException('notification_not_found');
            // §6.6/§10: the locked lifecycle admits exactly one acknowledgement source — `handed_off` — and
            // two closure sources: an open `leased` attempt and an already handed-off one. An attempt that is
            // still `leased` can never be acknowledged without a hand-off, and a state outside the open
            // vocabulary can never be closed again.
            $source=(string)$attempt->state;
            if($acknowledged){
                if($source!=='handed_off')throw new \RuntimeException('notification_attempt_state_conflict');
            }elseif(!in_array($source,NotificationRule::ATTEMPT_OPEN_STATES,true)){
                throw new \RuntimeException('notification_attempt_state_conflict');
            }
            // ORP-NOT-005: ordinary release/abandonment never rearms an attempt that crossed the hand-off
            // boundary; an unresolved handed-off attempt stays open for evidence review/reconciliation.
            if(in_array($operation,array('release_lease','abandon_lease'),true)&&$source==='handed_off'){
                throw new \RuntimeException('notification_attempt_state_conflict');
            }
            // ORP-NOT-005: the verified pre-send marker is accepted only from the authoritative transport
            // hand-off outcome for this exact attempt, never from a caller-supplied label alone.
            if($reason===NotificationRule::PRE_SEND_RETRY_OUTCOME){
                if($operation!=='record_outcome'||$acknowledged||$failureClass!=='retryable'||$source!=='handed_off'
                    ||$preSendProof===''||!hash_equals(self::preSendRetryProof($attempt),$preSendProof)){
                    throw new \RuntimeException('notification_attempt_state_conflict');
                }
            }
            $policy=$this->retryPolicy($this->workflows->version((int)$notification->workflow_version_id,true));
            $now=NotificationSupport::now();
            if($acknowledged){
                // §6.5: the hand-off acknowledgement moves the notification to `dispatched`; delivery itself
                // is only ever written from a verified, normalised delivery fact. A partial-outcome
                // diagnostic stays beside the acknowledgement without changing the closure shape or rearming.
                $ackReason=$ackDiagnostic!==''?$ackDiagnostic:NotificationRule::ACKNOWLEDGED_OUTCOME;
                $this->attempts->closeAttempt($attemptId,array('state'=>'acknowledged','finished_at'=>$now,'outcome_code'=>NotificationRule::ACKNOWLEDGED_OUTCOME,'failure_class'=>null,'updated_at'=>$now,'updated_by'=>$actor));
                $this->attempts->insertEvent($this->attemptEvent($attemptId,'acknowledged',(string)$attempt->state,'acknowledged',$ackReason,$now,$actor));
                $this->repository->transition((int)$notification->id,(string)$notification->state,array('state'=>'dispatched','updated_at'=>$now,'updated_by'=>$actor));
                $this->repository->insertEvent($this->eventRow((int)$notification->id,'dispatched',(string)$notification->state,'dispatched',$ackReason,$evidence,$now,$actor));
                $this->outbox->markAcknowledged((int)$row->id,$now);
                $this->recordDispatchCommand($digest,$operation,(int)$notification->id,'dispatched',$now,$actor);
                $this->repository->commit();
                return array('attempt_id'=>$attemptId,'notification_id'=>(int)$notification->id,'state'=>'dispatched','outcome_diagnostic'=>$ackReason,'created'=>true);
            }
            if($failureClass==='terminal'){
                // The single authoritative normaliser: the port's normalised cause maps onto the vocabulary,
                // and the same member is written on the attempt and on the notification.
                $code=NotificationIntegrity::normaliseTerminalReason($reason);
                $this->attempts->closeAttempt($attemptId,array('state'=>'failed','finished_at'=>$now,'outcome_code'=>$code,'failure_class'=>'terminal','updated_at'=>$now,'updated_by'=>$actor));
                $this->attempts->insertEvent($this->attemptEvent($attemptId,'failed',(string)$attempt->state,'failed',$code,$now,$actor));
                $this->repository->transition((int)$notification->id,(string)$notification->state,array('state'=>'failed','failure_reason_code'=>$code,'updated_at'=>$now,'updated_by'=>$actor));
                $this->repository->insertEvent($this->eventRow((int)$notification->id,'failed',(string)$notification->state,'failed',$code,$evidence,$now,$actor));
                $this->outbox->closeExhausted((int)$row->id,$code);
                $this->recordDispatchCommand($digest,$operation,(int)$notification->id,'failed',$now,$actor);
                $this->repository->commit();
                return array('attempt_id'=>$attemptId,'notification_id'=>(int)$notification->id,'state'=>'failed','failure_reason_code'=>$code,'class'=>'terminal','created'=>true);
            }
            $outcome=NotificationRule::nonTerminalClosureCode($failureClass)??'retryable';
            if($failureClass==='retryable'&&$reason===NotificationRule::PRE_SEND_RETRY_OUTCOME)$outcome=NotificationRule::PRE_SEND_RETRY_OUTCOME;
            $closure=NotificationRetry::closure($policy,array(
                'attempt_sequence'=>(int)$attempt->attempt_sequence,'finished_at'=>$now,
                'expires_at'=>$notification->expires_at,'notification_key_digest'=>(string)$notification->notification_key_digest,
                'workflow_version'=>(int)$row->workflow_version,
            ));
            if($closure['re_arm']===true){
                // §9: one digest-only retry evidence proves the re-arm on **both** append-only histories, so
                // it is derived once, here, from the schedule this transaction persists.
                $retryEvidence=$this->retryEvidence($notification,$attempt,$closure);
                $this->attempts->closeAttempt($attemptId,array(
                    'state'=>'failed','finished_at'=>$now,'outcome_code'=>$outcome,'failure_class'=>$failureClass,
                    'applied_jitter_bp'=>$closure['applied_jitter_bp'],'base_backoff_seconds'=>$closure['base_backoff_seconds'],
                    'backoff_seconds'=>$closure['backoff_seconds'],'next_available_at'=>$closure['next_available_at'],
                    'updated_at'=>$now,'updated_by'=>$actor,
                ));
                $this->attempts->insertEvent($this->attemptEvent($attemptId,'failed',(string)$attempt->state,'failed',$outcome,$now,$actor));
                $this->attempts->insertEvent(array(
                    'uid'=>NotificationSupport::uid(),'attempt_id'=>$attemptId,'event_sequence'=>$this->attempts->nextSequence($attemptId),
                    'event_type'=>NotificationRule::RETRY_SCHEDULED_EVENT,'from_state'=>'failed','to_state'=>'failed','reason_code'=>$outcome,
                    'evidence_reference_digest'=>$retryEvidence,
                    'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
                ));
                $this->repository->transition((int)$notification->id,(string)$notification->state,array('state'=>'queued','updated_at'=>$now,'updated_by'=>$actor));
                $this->repository->insertEvent($this->eventRow((int)$notification->id,'queued',(string)$notification->state,'queued',$outcome,$evidence,$now,$actor));
                // §9: the notification's own append-only history records the same digest-only retry evidence,
                // appended in the same transaction as the schedule, the transition and the re-arm, as the
                // audit companion of the `queued` row the re-arm just produced.
                $this->repository->insertEvent($this->eventRow((int)$notification->id,NotificationRule::RETRY_SCHEDULED_EVENT,'queued','queued',$outcome,$evidence,$now,$actor,$retryEvidence));
                // Only a closure that re-arms moves `available_at`: the mirrored `scheduled_for` follows the
                // aggregate and is never rewritten by a retry.
                $this->outbox->rearm((int)$row->id,(string)$closure['next_available_at']);
                $this->recordDispatchCommand($digest,$operation,(int)$notification->id,'queued',$now,$actor);
                $this->repository->commit();
                return array('attempt_id'=>$attemptId,'notification_id'=>(int)$notification->id,'state'=>'queued','re_arm'=>true,'next_available_at'=>$closure['next_available_at'],'created'=>true);
            }
            // Exhaustion derives nothing and re-arms nothing; the closing attempt keeps its own
            // non-terminal class and closure code, and only the notification's reason code is rewritten.
            $this->attempts->closeAttempt($attemptId,array('state'=>'failed','finished_at'=>$now,'outcome_code'=>$outcome,'failure_class'=>$failureClass,'updated_at'=>$now,'updated_by'=>$actor));
            $this->attempts->insertEvent($this->attemptEvent($attemptId,'failed',(string)$attempt->state,'failed',$outcome,$now,$actor));
            // §6.6/§9: the gate→code mapping is single-sourced, so ceiling exhaustion always closes
            // `failed`/`retry_exhausted` and window exhaustion always closes `expired`/`retry_window_exhausted`.
            $exhaustionCode=NotificationRetry::exhaustionReasonCode($closure)??NotificationRule::WINDOW_EXHAUSTION_CODE;
            if($exhaustionCode===NotificationRule::CEILING_EXHAUSTION_CODE){
                $this->repository->transition((int)$notification->id,(string)$notification->state,array('state'=>'failed','failure_reason_code'=>$exhaustionCode,'updated_at'=>$now,'updated_by'=>$actor));
                $this->repository->insertEvent($this->eventRow((int)$notification->id,'failed',(string)$notification->state,'failed',$exhaustionCode,$evidence,$now,$actor));
                $this->outbox->closeExhausted((int)$row->id,$exhaustionCode);
                $this->recordDispatchCommand($digest,$operation,(int)$notification->id,'failed',$now,$actor);
                $this->repository->commit();
                return array('attempt_id'=>$attemptId,'notification_id'=>(int)$notification->id,'state'=>'failed','failure_reason_code'=>$exhaustionCode,'exhaustion'=>'ceiling','created'=>true);
            }
            $this->repository->transition((int)$notification->id,(string)$notification->state,array('state'=>'expired','failure_reason_code'=>$exhaustionCode,'updated_at'=>$now,'updated_by'=>$actor));
            $this->repository->insertEvent($this->eventRow((int)$notification->id,'expired',(string)$notification->state,'expired',$exhaustionCode,$evidence,$now,$actor));
            $this->outbox->closeExhausted((int)$row->id,$exhaustionCode);
            $this->recordDispatchCommand($digest,$operation,(int)$notification->id,'expired',$now,$actor);
            $this->repository->commit();
            return array('attempt_id'=>$attemptId,'notification_id'=>(int)$notification->id,'state'=>'expired','failure_reason_code'=>$exhaustionCode,'exhaustion'=>'window','created'=>true);
        }catch(\Throwable $e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return array('attempt_id'=>$attemptId,'state'=>(string)$winner->result_state,'created'=>false,'idempotent'=>true);
            throw $e;
        }
    }

    /**
     * §6.6/§9 — release a held lease without a send.
     *
     * The release is a **non-terminal** closure bounded exactly like every other one: it re-arms only while
     * an attempt remains **and** the §9 clamp leaves a usable window, and otherwise exhausts through the same
     * ceiling-first two gates. It therefore closes through the shared `record_outcome` path — never as a
     * bare `abandoned` row that a protected read would refuse as an undeclared non-terminal closure — and an
     * attempt that was never a live lease is refused by the same source-state guard.
     */
    public function releaseLease(int $attemptId,array $input,string $key):array{return $this->recordOutcome($attemptId,array_merge($input,array('failure_class'=>'retryable','reason_code'=>(string)($input['reason_code']??'released'))),$key,'release_lease');}

    /**
     * An operator/integrity release of a stuck lease. The release is a **non-terminal** closure, so it can
     * never borrow a terminal-class reason code, and it follows the same ceiling-first two-gate rule.
     */
    public function abandonLease(int $attemptId,array $input,string $key):array{return $this->recordOutcome($attemptId,array_merge($input,array('failure_class'=>'retryable','reason_code'=>(string)($input['reason_code']??'abandoned'))),$key,'abandon_lease');}

    /**
     * §9 — recover every expired lease from its persisted attempt row.
     *
     * The closure instant is the persisted `lease_expires_at`, never a fresh clock read, so a crash between
     * persisting the schedule and re-arming the row cannot change the instant and a second pass replays the
     * persisted values without double-counting the ceiling.
     */
    public function recoverExpiredLeases(array $input,string $key):array{
        NotificationSupport::requireCapability(self::CAPABILITY);
        $actor=NotificationSupport::actor();
        $evidence=NotificationSupport::evidence($input);
        $now=NotificationSupport::now();
        $recovered=0;$closed=0;
        foreach($this->attempts->expiredLeases($now) as $attempt){
            $attemptId=(int)$attempt->id;
            // §10: the same fixed order every other path uses — the aggregate, then its outbox row, then the
            // attempt row — so recovery cannot deadlock against a concurrent hand-off or closure.
            $attempt=$this->attempts->find($attemptId);
            if(!$attempt||$attempt->finished_at!==null)continue;
            $notification=$this->repository->find((int)$attempt->notification_id,true);
            if(!$notification)continue;
            $row=$this->outbox->row((int)$attempt->outbox_id,true);
            if(!$row)continue;
            $attempt=$this->attempts->find($attemptId,true);
            if(!$attempt||$attempt->finished_at!==null)continue;
            $policy=$this->retryPolicy($this->workflows->version((int)$notification->workflow_version_id,true));
            $this->repository->begin();
            try{
                $closure=NotificationRetry::closure($policy,array(
                    'attempt_sequence'=>(int)$attempt->attempt_sequence,'finished_at'=>(string)$attempt->lease_expires_at,
                    'expires_at'=>$notification->expires_at,'notification_key_digest'=>(string)$notification->notification_key_digest,
                    'workflow_version'=>(int)$row->workflow_version,
                ));
                if($closure['re_arm']===true){
                    $retryEvidence=$this->retryEvidence($notification,$attempt,$closure);
                    // A repeated recovery pass over an already-closed attempt replays the persisted values.
                    $this->attempts->closeAttempt($attemptId,array(
                        'state'=>'expired','finished_at'=>$now,'outcome_code'=>NotificationRule::LEASE_EXPIRED_OUTCOME,'failure_class'=>NotificationRule::LEASE_EXPIRED_CLASS,
                        'applied_jitter_bp'=>$closure['applied_jitter_bp'],'base_backoff_seconds'=>$closure['base_backoff_seconds'],
                        'backoff_seconds'=>$closure['backoff_seconds'],'next_available_at'=>$closure['next_available_at'],
                        'updated_at'=>$now,'updated_by'=>$actor,
                    ));
                    $this->attempts->insertEvent($this->attemptEvent($attemptId,'expired','leased','expired',NotificationRule::LEASE_EXPIRED_OUTCOME,$now,$actor));
                    $this->attempts->insertEvent(array(
                        'uid'=>NotificationSupport::uid(),'attempt_id'=>$attemptId,'event_sequence'=>$this->attempts->nextSequence($attemptId),
                        'event_type'=>NotificationRule::RETRY_SCHEDULED_EVENT,'from_state'=>'expired','to_state'=>'expired','reason_code'=>NotificationRule::LEASE_EXPIRED_OUTCOME,
                        'evidence_reference_digest'=>$retryEvidence,
                        'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
                    ));
                    $this->repository->transition((int)$notification->id,(string)$notification->state,array('state'=>'queued','updated_at'=>$now,'updated_by'=>$actor));
                    $this->repository->insertEvent($this->eventRow((int)$notification->id,'queued',(string)$notification->state,'queued',NotificationRule::LEASE_EXPIRED_OUTCOME,$evidence,$now,$actor));
                    // §9: the notification's own history records the same digest-only retry evidence, so the
                    // lease-expiry re-arm is proved on both histories exactly like a port-reported one.
                    $this->repository->insertEvent($this->eventRow((int)$notification->id,NotificationRule::RETRY_SCHEDULED_EVENT,'queued','queued',NotificationRule::LEASE_EXPIRED_OUTCOME,$evidence,$now,$actor,$retryEvidence));
                    $this->outbox->rearm((int)$row->id,(string)$closure['next_available_at']);
                    $this->recordDispatchCommand(NotificationSupport::keyDigest($key.'-'.$attemptId),'recover_expired_leases',(int)$notification->id,'queued',$now,$actor);
                    $this->repository->commit();
                    $recovered++;
                    continue;
                }
                $this->attempts->closeAttempt($attemptId,array('state'=>'expired','finished_at'=>$now,'outcome_code'=>NotificationRule::LEASE_EXPIRED_OUTCOME,'failure_class'=>NotificationRule::LEASE_EXPIRED_CLASS,'updated_at'=>$now,'updated_by'=>$actor));
                $this->attempts->insertEvent($this->attemptEvent($attemptId,'expired','leased','expired',NotificationRule::LEASE_EXPIRED_OUTCOME,$now,$actor));
                // §6.6/§9: the same single-sourced gate→code mapping the closure path uses, so recovery can
                // never report a different code for the same gate.
                $code=NotificationRetry::exhaustionReasonCode($closure);
                if($code===null)throw new \InvalidArgumentException('retry_schedule_divergence');
                $state=$code===NotificationRule::CEILING_EXHAUSTION_CODE?'failed':'expired';
                $this->repository->transition((int)$notification->id,(string)$notification->state,array('state'=>$state,'failure_reason_code'=>$code,'updated_at'=>$now,'updated_by'=>$actor));
                $this->repository->insertEvent($this->eventRow((int)$notification->id,$state,(string)$notification->state,$state,$code,$evidence,$now,$actor));
                $this->outbox->closeExhausted((int)$row->id,$code);
                $this->recordDispatchCommand(NotificationSupport::keyDigest($key.'-'.$attemptId),'recover_expired_leases',(int)$notification->id,$state,$now,$actor);
                $this->repository->commit();
                $closed++;
            }catch(\Throwable $e){
                $this->repository->rollback();
                throw $e;
            }
        }
        return array('recovered'=>$recovered,'closed'=>$closed);
    }

    private function retryPolicy(?object $version):array{
        if(!$version)throw new \InvalidArgumentException('unroutable_intent');
        $rows=$this->ruleRows($version,'retry');
        return NotificationRetry::validatePolicy($rows);
    }
    /**
     * §7.3/§9/§10 — prove the aggregate under its own locks before any eligibility verdict or lease.
     *
     * The frozen composition and retry policy, the persisted tier-F announced instant, the frozen logical
     * identity and the attempt history are re-derived while the notification and its outbox row are locked,
     * and the shared aggregate verification runs over them. It returns the policy the closure arithmetic
     * uses, so the claim and the closures are decided from one proved read.
     *
     * @throws \RuntimeException the shared aggregate verification code when the row disagrees with itself.
     */
    private function aggregateGuard(object $notification,?object $version,?object $row):array{
        $this->requireFrozenVersion($version);
        $tier=NotificationRule::intentTier((string)$notification->intent_key);
        $composition=NotificationSchedule::validateComposition($this->ruleRows($version,'schedule'),$tier);
        $policy=NotificationRetry::validatePolicy($this->ruleRows($version,'retry'));
        $binding=NotificationRule::requiredBinding((string)$notification->intent_key);
        $subjectInstant=$tier==='F'
            ?NotificationIntegrity::persistedInstant((string)$binding['aggregate'],(int)$notification->subject_aggregate_id,$binding['instant'])
            :null;
        $workflow=$this->workflows->workflow((int)$version->workflow_id);
        $attempts=$this->attempts->attemptsFor((int)$notification->id);
        NotificationIntegrity::aggregateIntegrity(
            $notification,$composition,$policy,$subjectInstant,$row,
            $attempts,(int)$version->version_number,
            array(
                'workflow_key'=>$workflow?(string)$workflow->workflow_key:'',
                'workflow_version'=>(int)$version->version_number,
                'intent_key'=>(string)$version->intent_key,'audience'=>(string)$version->audience,'outbox'=>$row,
            )
        );
        $unproven=$this->unprovenRetryOutcome($notification,$attempts);
        if($unproven!==null)return array('retry_refusal'=>$unproven);
        return array('composition'=>$composition,'policy'=>$policy,'subject_instant'=>$subjectInstant,'attempts'=>$attempts);
    }
    /** ORP-NOT-005: close an unprovable legacy retry refusal before any lease exists. */
    private function refuseRetry(object $notification,object $row,array $evidence,string $digest,string $now,int $actor,string $code):array{
        return $this->refuseClaim($notification,$row,array('outcome'=>array('outcome'=>$code,'code'=>$code),'suppression_id'=>null,'bound_digest'=>null),$evidence,$digest,$now,$actor);
    }
    /**
     * ORP-NOT-005: prove every prior re-arming closure did not leave an unverifiable provider hand-off.
     * Returns the closed terminal code to refuse a legacy/unproven retry, or null when every prior
     * non-terminal closure is positively proven non-accepting.
     */
    private function unprovenRetryOutcome(object $notification,array $attempts):?string{
        if((string)$notification->state!=='queued'||$attempts===array())return null;
        foreach($attempts as $attempt){
            if($attempt->finished_at===null)continue;
            $class=(string)($attempt->failure_class??'');
            if(!in_array($class,array('retryable','defer'),true))continue;
            $outcome=(string)($attempt->outcome_code??'');
            $handedOff=false;
            try{
                $events=$this->attempts->events((int)$attempt->id);
                if($events===array())return 'provider_outcome_unknown';
                $previous=null;$index=0;
                foreach($events as $event){
                    $index++;
                    if((int)($event->event_sequence??0)!==$index)return 'provider_outcome_unknown';
                    $type=(string)($event->event_type??'');
                    if(!in_array($type,NotificationRule::ATTEMPT_EVENT_TYPES,true))return 'provider_outcome_unknown';
                    $from=$event->from_state===null?null:(string)$event->from_state;
                    $to=(string)($event->to_state??'');
                    if($from!==$previous)return 'provider_outcome_unknown';
                    if($type===NotificationRule::RETRY_SCHEDULED_EVENT){
                        if($to!==$from)return 'provider_outcome_unknown';
                    }elseif(!NotificationRule::legalAttemptTransition($from,$to)){
                        return 'provider_outcome_unknown';
                    }
                    if($type==='handed_off'||$to==='handed_off'||$from==='handed_off')$handedOff=true;
                    $previous=$to;
                }
                if($previous!==(string)($attempt->state??''))return 'provider_outcome_unknown';
            }catch(\Throwable $e){
                if($e->getMessage()==='diagnostic_query_failed')throw $e;
                return 'provider_outcome_unknown';
            }
            if($outcome===NotificationRule::LEASE_EXPIRED_OUTCOME){
                if($handedOff)return 'provider_outcome_unknown';
                continue;
            }
            if($outcome===NotificationRule::PRE_SEND_RETRY_OUTCOME){
                if(!$handedOff)return 'provider_outcome_unknown';
                continue;
            }
            if($handedOff)return 'provider_outcome_unknown';
        }
        return null;
    }
    /** The frozen rule set of one version, proved against its stored digest before any decision uses it. */
    private function requireFrozenVersion(?object $version):object{
        if(!$version)throw new \InvalidArgumentException('unroutable_intent');
        $rows=array();
        foreach($this->workflows->rulesFor((int)$version->id) as $row){
            $rows[]=array(
                'rule_kind'=>(string)$row->rule_kind,'rule_code'=>(string)$row->rule_code,'ordinal'=>(int)$row->ordinal,
                'parameter_a'=>$row->parameter_a,'parameter_b'=>$row->parameter_b,'parameter_c'=>$row->parameter_c,'parameter_d'=>$row->parameter_d,
            );
        }
        NotificationIntegrity::versionIntegrity($version,$rows);
        return $version;
    }
    /** One rule kind of one version, in the canonical decode shape the validators consume. */
    private function ruleRows(object $version,string $kind):array{
        $rows=array();
        foreach($this->workflows->rulesFor((int)$version->id) as $row){
            if((string)$row->rule_kind!==$kind)continue;
            $rows[]=array('rule_kind'=>(string)$row->rule_kind,'rule_code'=>(string)$row->rule_code,'ordinal'=>(int)$row->ordinal,'parameter_a'=>$row->parameter_a,'parameter_b'=>$row->parameter_b,'parameter_c'=>$row->parameter_c,'parameter_d'=>$row->parameter_d);
        }
        return $rows;
    }
    private function eligibility(?object $version):array{
        if(!$version)throw new \InvalidArgumentException('unroutable_intent');
        return NotificationEligibility::validateRequiredSet((string)$version->intent_key,(string)$version->audience,(string)$version->recipient_kind,$this->ruleRows($version,'eligibility'));
    }
    /**
     * §6.2/§6.8 — resolve every required fact through its own read port and evaluate the frozen set.
     *
     * The bound evidence is read from the subject's immutable history bounded by the notification's own
     * `observed_at`, the recipient facts come from the identity/consent projection, and the suppression
     * check is the active register match for the recipient digest and the workflow's purpose. No fact
     * defaults to eligible: an unreadable source refuses exactly as its rule declares.
     */
    private function guardEligibility(object $notification,?object $version,string $now):array{
        $eligibility=$this->eligibility($version);
        $intent=(string)$notification->intent_key;
        $binding=NotificationRule::requiredBinding($intent);
        $subjectId=(int)$notification->subject_aggregate_id;
        $subject=$this->subjects?->subject((string)$binding['aggregate'],$subjectId,$binding['instant']);
        $recipient=$this->recipient($notification,$subjectId,$binding);
        $bound=NotificationEligibility::boundEvidence($intent,$subjectId,(string)$notification->observed_at);
        $route=(string)($recipient['route']??'');
        $suppression=$this->suppressions->active((string)$notification->recipient_digest,$intent,$now,NotificationRule::providerStopApplies($intent,$route));
        $facts=array(
            'subject_exists'=>(bool)($subject['exists']??false),'bound_evidence'=>$bound,
            'recipient_resolvable'=>(bool)($recipient['resolvable']??false),
            'recipient_opted_in'=>(bool)($recipient['opted_in']??false),
            'guardian_authority_present'=>(bool)($recipient['guardian_authority_present']??false),
            'suppressed'=>$suppression!==null,'scheduled_for'=>(string)$notification->scheduled_for,
            'subject_instant'=>NotificationRule::intentTier($intent)==='F'?($subject['instant']??null):null,
        );
        return array(
            'outcome'=>NotificationEligibility::evaluate($eligibility,$facts),'facts'=>$facts,
            'bound_digest'=>$bound!==null?NotificationEligibility::boundEvidenceDigest($intent,$subjectId,$bound):null,
            'suppression_id'=>$suppression!==null?(int)$suppression->id:null,
        );
    }
    /** The #221 invitation subject resolves to its canonical Student recipient through the binding. */
    private function recipient(object $notification,int $subjectId,array $binding):?array{
        if($this->recipients instanceof NotificationBoundRecipientReadPort)return $this->recipients->recipientForBinding((string)$notification->audience,(string)$notification->recipient_kind,$subjectId,$binding);
        return $this->recipients?->recipient((string)$notification->audience,(string)$notification->recipient_kind,$subjectId);
    }
    /**
     * A claim refused on eligibility closes the queued notification in its controlled terminal state without
     * a lease, records the digest-only command for replay, closes the outbox row in place and commits.
     */
    private function refuseClaim(object $notification,object $row,array $guard,array $evidence,string $digest,string $now,int $actor):array{
        $notificationId=(int)$notification->id;
        $code=(string)$guard['outcome']['code'];
        // §6.5/§6.8: the refusal path, the abort closure and the verifier share one state mapping.
        $state=NotificationRule::controlledState($code);
        $fields=array('state'=>$state,'failure_reason_code'=>$code,'updated_at'=>$now,'updated_by'=>$actor);
        if($code==='suppressed'&&$guard['suppression_id']!==null)$fields['suppression_id']=(int)$guard['suppression_id'];
        $this->repository->transition($notificationId,'queued',$fields);
        $this->repository->insertEvent($this->eventRow($notificationId,$state,'queued',$state,$code,$evidence,$now,$actor,$guard['bound_digest']));
        $this->outbox->closeAny((int)$row->id,$state,$code);
        $this->repository->insertCommand(array(
            'uid'=>NotificationSupport::uid(),'command_domain'=>NotificationRule::DOMAIN,'operation'=>'claim_lease',
            'command_key_digest'=>$digest,'command_payload_digest'=>NotificationSupport::payloadDigest(array('domain'=>NotificationRule::DOMAIN,'operation'=>'claim_lease','notification_id'=>$notificationId,'result_state'=>$state)),
            'notification_id'=>$notificationId,'result_state'=>$state,'result_id'=>$notificationId,'created_at'=>$now,'created_by'=>$actor,
        ));
        $this->repository->commit();
        return array('claimed'=>false,'reason'=>$code,'notification_id'=>$notificationId,'state'=>$state);
    }
    /**
     * §6.5/§9 — expire every queued notification whose mandatory window has already closed before a claim.
     *
     * The transition and the outbox closure are one transaction, so the overdue row is never claimable and
     * never sent outside its window. The aggregate and then its outbox row are locked in the S lock order, so
     * a competing pass simply observes the terminal state and does nothing.
     */
    private function expireOverdue(array $evidence,string $now,int $actor):void{
        foreach($this->outbox->overdue($now,50) as $row){
            $this->repository->begin();
            try{
                $notification=$this->repository->find((int)$row->notification_id,true);
                if(!$notification||(string)$notification->state!=='queued'||(string)$notification->expires_at>$now){$this->repository->rollback();continue;}
                $locked=$this->outbox->row((int)$row->id,true);
                if(!$locked||(string)$locked->status!=='queued'||$locked->leased_at!==null){$this->repository->rollback();continue;}
                $code=NotificationRule::WINDOW_EXHAUSTION_CODE;
                $this->repository->transition((int)$notification->id,'queued',array('state'=>'expired','failure_reason_code'=>$code,'updated_at'=>$now,'updated_by'=>$actor));
                $this->repository->insertEvent($this->eventRow((int)$notification->id,'expired','queued','expired',$code,$evidence,$now,$actor));
                $this->outbox->expireOverdue((int)$row->id,$code);
                $this->repository->commit();
            }catch(\Throwable $e){
                $this->repository->rollback();
                throw $e;
            }
        }
    }
    /**
     * §6.4/§13 — the authoritative, channel-neutral command, a strict allowlist built from the persisted
     * aggregate and its proved frozen snapshot.
     *
     * Exactly the six frozen fields cross the port boundary; nothing the caller supplied is merged in, so
     * no raw payload, provider-specific field or operator envelope can reach `NotificationTransportPort`.
     */
    private function authorisedCommand(object $notification,object $attempt):array{
        $snapshotId=(int)($notification->rendered_snapshot_id??0);
        if($snapshotId<1)throw new \RuntimeException('template_variable_mismatch');
        $snapshot=$this->templates->snapshot($snapshotId);
        if(!$snapshot||(int)$snapshot->template_version_id!==(int)$notification->template_version_id)throw new \RuntimeException('template_variable_mismatch');
        $parameters=NotificationSupport::decryptEnvelope($snapshot->rendered_params_envelope,$snapshot->cipher_version===null?null:(string)$snapshot->cipher_version);
        if($parameters===null)throw new \RuntimeException('envelope_decrypt_failure');
        // A newer #221 generation has a different digest.  The old snapshot may be decrypted solely to
        // prove this before hand-off; it cannot reach a transport once it is no longer current.
        if(!StudentAccountClaimNotificationGuard::current($notification,$parameters))throw new \RuntimeException('ineligible_subject_state');
        // §6.4: the snapshot must first prove its frozen variable contract, its declared code set and a
        // reproducing key-ordered parameter digest, or nothing crosses the boundary.
        $version=$this->templates->version((int)$notification->template_version_id);
        if(!$version)throw new \RuntimeException('template_variable_mismatch');
        $proof=NotificationIntegrity::renderedSnapshot($version,$snapshot,$parameters);
        return array(
            'notification_key_digest'=>(string)$notification->notification_key_digest,
            'attempt_sequence'=>(int)$attempt->attempt_sequence,
            'audience'=>(string)$notification->audience,
            'template_version_id'=>(int)$notification->template_version_id,
            'variable_codes'=>$proof['contract']['variable_codes'],
            'parameters'=>$parameters,
        );
    }
    /** Close an attempt whose encrypted claim code no longer belongs to the current #221 generation. */
    private function abortStaleClaimGeneration(int $attemptId,array $input,string $key):array{
        $actor=NotificationSupport::actor();$evidence=NotificationSupport::evidence($input);$now=NotificationSupport::now();
        $this->repository->begin();
        try{
            $hint=$this->attempts->find($attemptId);
            if(!$hint||$hint->finished_at!==null)throw new \RuntimeException('notification_not_found');
            $notification=$this->repository->find((int)$hint->notification_id,true);
            $row=$this->outbox->row((int)$hint->outbox_id,true);
            $attempt=$this->attempts->find($attemptId,true);
            if(!$notification||!$row||(string)$notification->state!=='dispatching'||!in_array((string)$attempt->state,NotificationRule::ATTEMPT_OPEN_STATES,true))throw new \RuntimeException('notification_attempt_state_conflict');
            $code='ineligible_subject_state';$state=NotificationRule::controlledState($code);
            $this->repository->transition((int)$notification->id,'dispatching',array('state'=>$state,'failure_reason_code'=>$code,'updated_at'=>$now,'updated_by'=>$actor));
            $this->repository->insertEvent($this->eventRow((int)$notification->id,$state,'dispatching',$state,$code,$evidence,$now,$actor,null));
            $this->attempts->closeAttempt($attemptId,array('state'=>'failed','finished_at'=>$now,'outcome_code'=>$code,'failure_class'=>NotificationRule::ELIGIBILITY_ABORT_CLASS,'updated_at'=>$now,'updated_by'=>$actor));
            $this->attempts->insertEvent($this->attemptEvent($attemptId,'failed',(string)$attempt->state,'failed',$code,$now,$actor));
            $this->outbox->closeAny((int)$row->id,$state,$code);
            $this->repository->commit();
            return array('attempt_id'=>$attemptId,'state'=>$state,'eligible'=>false,'outcome'=>$code,'acknowledged'=>false,'permanent_failure'=>null);
        }catch(\Throwable $error){$this->repository->rollback();throw $error;}
    }
    private function attemptEvent(int $attemptId,string $eventType,?string $from,string $to,string $reason,string $now,int $actor):array{
        return array(
            'uid'=>NotificationSupport::uid(),'attempt_id'=>$attemptId,'event_sequence'=>$this->attempts->nextSequence($attemptId),
            'event_type'=>$eventType,'from_state'=>$from,'to_state'=>$to,'reason_code'=>$reason,
            'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
        );
    }
    private function eventRow(int $notificationId,string $eventType,?string $from,string $to,?string $reason,array $evidence,string $now,int $actor,?string $evidenceDigest=null):array{
        return array(
            'uid'=>NotificationSupport::uid(),'notification_id'=>$notificationId,'event_sequence'=>$this->repository->nextSequence($notificationId),
            'event_type'=>$eventType,'from_state'=>$from,'to_state'=>$to,'reason_code'=>$reason,'evidence_channel'=>$evidence['channel'],
            'evidence_reference_digest'=>$evidenceDigest??$evidence['digest'],'evidence_at'=>$evidence['at'],
            'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
        );
    }
    /**
     * §9 — the one digest-only retry evidence of a re-arm, shared by the closing attempt's audit companion
     * and the notification's own `retry_scheduled` row so both histories prove the identical persisted
     * schedule: the immutable notification identity, the attempt sequence and the persisted jittered
     * back-off are its only inputs.
     */
    private function retryEvidence(object $notification,object $attempt,array $closure):string{
        return NotificationSupport::retryEvidenceDigest((string)$notification->notification_key_digest,(int)$attempt->attempt_sequence,(int)$closure['applied_jitter_bp'],(int)$closure['backoff_seconds']);
    }
    private function recordDispatchCommand(string $digest,string $operation,int $notificationId,string $resultState,string $now,int $actor):void{
        $this->repository->insertCommand(array(
            'uid'=>NotificationSupport::uid(),'command_domain'=>NotificationRule::DOMAIN,'operation'=>$operation,
            'command_key_digest'=>$digest,'command_payload_digest'=>NotificationSupport::payloadDigest(array('domain'=>NotificationRule::DOMAIN,'operation'=>$operation,'notification_id'=>$notificationId,'result_state'=>$resultState)),
            'notification_id'=>$notificationId,'result_state'=>$resultState,'result_id'=>$notificationId,'created_at'=>$now,'created_by'=>$actor,
        ));
    }
}
