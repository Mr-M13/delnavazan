<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalAttendanceRepository,CanonicalLessonAuthorityRepository,CanonicalLessonScheduleRepository};
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Canonical attendance intake and review authority (Phase 2A.2-P).
 *
 * Phase P evaluates evidence and owns intake/review. It does NOT own canonical delivery truth:
 * ordinary automatic success is delegated to Phase O (`delivered`), and Lesson completion is
 * delegated to Lesson authority, both through {@see CanonicalAttendanceSettlementService}. Nothing
 * here writes Phase-O, lifecycle, obligation or replacement storage directly, and nothing here can
 * create a Phase-M replacement, academy obligation, refund, remedial Lesson or reschedule.
 *
 * Owner locks implemented:
 *  - ordinary delivery settles automatically only from trusted provider evidence whose provider
 *    account resolves through the durable participant identity registry to the exact canonical
 *    Teacher and Student of the occurrence, with >=1200s of qualifying simultaneous overlap inside
 *    [start, end + 15 minutes);
 *  - caller assertion of identity or verification is never accepted: a missing, unverified, revoked,
 *    ambiguous or mismatched mapping can never contribute qualifying attendance;
 *  - failure to prove success never identifies responsibility: no outcome, obligation or
 *    replacement is created, only an anomaly/review;
 *  - Student "Notify Absence" is only an advance claim about expected non-attendance;
 *  - human claims are evidence, never settlement, and never outrank provider evidence;
 *  - conflicting evidence requires administrative adjudication (no last-write-wins), and every
 *    refused conflicting provider event leaves a durable conflict receipt;
 *  - unresolved Phase-P review never blocks Term closure and is never auto-published as Phase-O
 *    `review_required`;
 *  - Phase P is prospective only: a cutover instant must be prospective at activation, and every
 *    admitted case is bound to the exact immutable policy row that admitted it.
 */
final class CanonicalAttendanceIntakeService {
    // `livekit` is the server-owned classroom provider. It is admitted deliberately here rather
    // than through `other_trusted_provider`, so evidence provenance, replay and review stay exact.
    public const PROVIDER_CODES=array('google_meet','zoom','teams','livekit','other_trusted_provider');
    private const PROVIDER_CAPABILITY='dzn_ingest_canonical_attendance_evidence';
    private const STUDENT_CLAIM_CAPABILITY='dzn_submit_own_attendance_claim';
    private const TEACHER_CLAIM_CAPABILITY='dzn_submit_own_delivery_claim';
    private const REVIEW_CAPABILITY='dzn_manage_canonical_attendance_review';
    private const POLICY_VERSION='canonical_attendance_cutover_v1';
    // Zero is the schema-permitted non-user audit actor. Capability proof and attribution remain
    // the authoritative caller evidence; this value is never treated as a WordPress principal.
    private const PUBLIC_CAPABILITY_AUDIT_ACTOR=0;
    private const CLAIM_KINDS=array('advance_absence_claim','attendance_claim','delivery_claim','review_request');
    private const ADJUDICATIONS=array('settle_delivered','record_no_change','review_required','teacher_non_delivery');
    public function __construct(
        private ?CanonicalAttendanceRepository $repository=null,
        private ?CanonicalLessonAuthorityRepository $lessons=null,
        private ?CanonicalLessonScheduleRepository $schedules=null,
        private ?CanonicalAttendanceSettlementService $settlement=null,
        private ?CanonicalAttendanceLegacyScopeVerifier $legacyScopes=null
    ){
        $this->repository??=new CanonicalAttendanceRepository();
        $this->lessons??=new CanonicalLessonAuthorityRepository();
        $this->schedules??=new CanonicalLessonScheduleRepository();
        $this->settlement??=new CanonicalAttendanceSettlementService();
    }

    private function legacyScopeVerifier(): CanonicalAttendanceLegacyScopeVerifier{
        return $this->legacyScopes??=new CanonicalAttendanceLegacyScopeVerifier();
    }

    /**
     * Record the durable prospective cutover boundary. No production cutover is performed here, and
     * a cutover instant may never be backdated: the activation instant must still be in the future.
     */
    public function recordCutoverPolicy(string $cutoverUtc,string $key):array{
        $this->requireCapability(self::REVIEW_CAPABILITY);
        if(!CanonicalAttendanceValidator::utc($cutoverUtc))throw new \InvalidArgumentException('Valid UTC cutover instant required');
        $actor=$this->actor();
        $digest=CanonicalAttendanceIdempotency::key($key);
        $facts=array('domain'=>'canonical_attendance_v1','operation'=>'record_cutover_policy','policy_version'=>self::POLICY_VERSION,'cutover_utc'=>$cutoverUtc,'rule_version'=>CanonicalAttendanceRule::RULE_VERSION);
        $payload=CanonicalAttendanceIdempotency::payload($facts);
        $this->repository->begin();
        try{
            if($winner=$this->repository->command($digest)){ $this->repository->commit(); return $this->replayCommand($winner,$payload,'record_cutover_policy'); }
            // Prospective-only applies to a genuinely NEW command; an exact replay of an already
            // recorded durable command is resolved above and never re-validated against the wall clock.
            if((int)strtotime($cutoverUtc.' UTC')<=(int)strtotime(gmdate('Y-m-d H:i:s').' UTC'))throw new \InvalidArgumentException('cutover_instant_not_prospective');
            // One immutable policy per cutover instant: a different command identity attempting the
            // same instant is a genuine authority conflict, never a silent database-id tie-break.
            if($this->repository->policyForInstant($cutoverUtc,true))throw new \InvalidArgumentException('duplicate_cutover_instant');
            $now=gmdate('Y-m-d H:i:s');
            $id=$this->repository->insertCutoverPolicy(array(
                'uid'=>Identifier::uid(),'policy_version'=>self::POLICY_VERSION,'cutover_utc'=>$cutoverUtc,
                'rule_version'=>CanonicalAttendanceRule::RULE_VERSION,
                'threshold_seconds'=>CanonicalAttendanceRule::THRESHOLD_SECONDS,
                'pre_grace_seconds'=>CanonicalAttendanceRule::PRE_GRACE_SECONDS,
                'post_grace_seconds'=>CanonicalAttendanceRule::POST_GRACE_SECONDS,
                'created_at'=>$now,'created_by'=>$actor,
            ));
            $this->insertCommand($digest,$payload,'record_cutover_policy',$facts,null,null,'recorded',null,$now,$actor);
            $this->repository->commit();
            return array('policy_id'=>$id,'cutover_utc'=>$cutoverUtc,'created'=>true,'operation'=>'record_cutover_policy');
        }catch(\Throwable$e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replayCommand($winner,$payload,'record_cutover_policy');
            if($this->repository->duplicate($e)==='cutover_instant')throw new \InvalidArgumentException('duplicate_cutover_instant');
            throw $e;
        }
    }

    /**
     * Corroborate a pre-upgrade provider receipt's omitted provenance and evidence references
     * against immutable evidence already recorded for the same provider event.
     *
     * Read-only. Returns `matched` when canonical evidence exists for this exact occurrence and
     * provider event and stores the same keyed provenance and evidence-reference digests, `mismatch`
     * when canonical evidence exists but proves the incoming omitted facts changed, and `absent`
     * when no canonical evidence exists (an interrupted legacy handoff with no corroborating proof).
     */
    public function legacyProviderEventProof(string $providerCode,string $rawEventKey,int $lessonId,int $scheduleVersionId,string $provenanceReference,string $evidenceReference):string{
        if(!in_array($providerCode,self::PROVIDER_CODES,true))return 'mismatch';
        $rawEventKey=trim($rawEventKey);
        if($rawEventKey==='')return 'mismatch';
        $evidence=$this->repository->evidenceByEventKey(CanonicalAttendanceIdempotency::providerEventKey($rawEventKey));
        if(!$evidence)return 'absent';
        if((string)($evidence->provider_code??'')!==$providerCode)return 'mismatch';
        if((int)($evidence->lesson_id??0)!==$lessonId||(int)($evidence->schedule_version_id??0)!==$scheduleVersionId)return 'mismatch';
        $provenanceReference=trim($provenanceReference);
        $expectedProvenance=$provenanceReference!==''?CanonicalAttendanceIdempotency::evidence($provenanceReference):'';
        $expectedEvidence=CanonicalAttendanceIdempotency::evidence($evidenceReference!==''?$evidenceReference:$rawEventKey);
        if(!hash_equals((string)($evidence->provenance_digest??''),$expectedProvenance))return 'mismatch';
        if(!hash_equals((string)($evidence->evidence_reference_digest??''),$expectedEvidence))return 'mismatch';
        return 'matched';
    }

    /** Ingest trusted provider evidence for one exact Lesson occurrence, then assess. */
    public function ingestProviderEvidence(int $lessonId,int $scheduleVersionId,array $input,string $key):array{
        $this->requireCapability(self::PROVIDER_CAPABILITY);
        $intent=$this->providerIntent($input);
        $digest=CanonicalAttendanceIdempotency::key($key);
        $this->repository->begin();
        try{
            [$case,$lesson,$version,$created]=$this->lockOccurrence($lessonId,$scheduleVersionId);
            $suspended=EmergencySuspensionService::occurrenceSuspended((int)($lesson->teacher_id??0),(string)($version->starts_at_utc??''),(string)($version->ends_at_utc??''));
            $intent=$this->resolveIdentity($intent);
            // Role enrichment is decided inside the locked occurrence transaction from the exact
            // existing base evidence. Cross-occurrence, cross-schedule or changed-payload attempts
            // must conflict exactly as the base event key would; frozen v1/v2 policies are never
            // rewritten. Only a same-occurrence, role-neutral v3 observation may append enrichment.
            $existingBase=$this->repository->evidenceByEventKey((string)$intent['provider_event_key_digest'],true);
            if($existingBase!==null&&!$this->sameEvidenceContext($existingBase,$case,$intent)){
                if($this->isAuthorizedMeetRoleEnrichment($existingBase,$case,$intent)&&$this->sameRoleNeutralEvidenceContext($existingBase,$case,$intent)){
                    if(CanonicalAttendanceRule::isLegacy((string)($case->rule_version??''))){
                        $this->repository->commit();
                        return array(
                            'case_id'=>(int)$case->id,'evidence_id'=>(int)$existingBase->id,
                            'assessment'=>null,'settlement'=>null,'created'=>false,
                            'settlement_pending'=>false,'legacy_identity_frozen'=>true,
                            'state'=>(string)$case->state,
                        );
                    }
                    $role=(string)($intent['participant_role']??'');
                    $rawEventKey=(string)($input['provider_event_key']??'');
                    if($rawEventKey===''||!in_array($role,array('teacher','student'),true)){
                        throw new \InvalidArgumentException('Provider event key required');
                    }
                    $intent['provider_event_key_digest']=CanonicalAttendanceIdempotency::providerEventKey($rawEventKey.':role:'.$role);
                    $digest=CanonicalAttendanceIdempotency::key($key.':role:'.$role);
                }else{
                    if($suspended)throw new \InvalidArgumentException('lesson_suspended_under_bcp_001');
                    $this->recordConflict($case,$existingBase,$intent,$this->conflictKind($existingBase,$case));
                    $this->repository->commit();
                    throw new IdempotencyConflictException('Idempotency conflict');
                }
            }
            $payload=CanonicalAttendanceIdempotency::payload($this->evidenceFacts($case,$intent));
            $replay=$this->ingestReplay($digest,$case,$intent);
            if($replay!==null){
                $this->repository->commit();
                if(!empty($replay['converge'])){
                    if($suspended){
                        // An exact replay resolves to its recorded result during suspension/grace
                        // without creating new settlement, completion or Finance consequences.
                        unset($replay['converge']);
                        return array_merge($replay,array('state'=>'settlement_pending','settlement'=>null,'settlement_pending'=>true));
                    }
                    if(!$this->canSettleDirectly()){
                        unset($replay['converge']);
                        return array_merge($replay,array('state'=>'settlement_pending','settlement'=>null,'settlement_pending'=>true));
                    }
                    $replay=$this->convergeSettlement((int)$case->id,$replay);
                    $replay['settlement_pending']=((string)($replay['state']??'')==='settlement_pending');
                    return $replay;
                }
                $replay['settlement_pending']=false;
                return $replay;
            }
            // Mutable suspension guard is after exact replay resolution and before any new
            // evidence, conflict receipt, command, assessment or settlement write.
            $this->assertOccurrenceNotSuspended($lesson,$version);
            $evidenceId=null;
            $existing=$this->repository->evidenceByEventKey((string)$intent['provider_event_key_digest'],true);
            if($existing){
                if(!$this->sameEvidenceContext($existing,$case,$intent)){
                    $this->recordConflict($case,$existing,$intent,$this->conflictKind($existing,$case));
                    $this->repository->commit();
                    throw new IdempotencyConflictException('Idempotency conflict');
                }
                // Exact duplicate provider event: retain the receipt, do not double-count, still assess.
                $evidenceId=(int)$existing->id;
            }else{
                $now=gmdate('Y-m-d H:i:s');
                $evidenceId=$this->insertEvidence($case,$lesson,$intent,$now,$this->actor());
            }
            // P-1: the complete aggregate, including the row just inserted, must validate before any
            // assessment, judgement or canonical settlement is attempted.
            if(!CanonicalAttendanceValidator::validForCase((int)$case->id,$this->repository,$this->lessons,$this->schedules,true))throw new \InvalidArgumentException('canonical_attendance_integrity_conflict');
            $now=gmdate('Y-m-d H:i:s');
            $this->insertCommand($digest,CanonicalAttendanceIdempotency::payload($this->evidenceFacts($case,$intent)),'ingest_provider_evidence',$this->evidenceFacts($case,$intent),$case,$evidenceId,'recorded',null,$now,$this->actor());
            $assessment=$this->assessAndDecide($case,$lesson);
            $this->repository->commit();
            $settlement=$this->maybeSettle($case,$assessment);
            return array('case_id'=>(int)$case->id,'evidence_id'=>$evidenceId,'assessment'=>$assessment,'settlement'=>$settlement,'created'=>$created,'settlement_pending'=>$settlement===null&&(string)($assessment['state']??'')==='settlement_pending');
        }catch(\Throwable$e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest))){
                $replay=$this->replayIngestCommand($winner,$lessonId,$scheduleVersionId,$intent);
                $replayCaseId=(int)($replay['case_id']??0);
                $freshCase=$replayCaseId>0?$this->repository->caseById($replayCaseId):null;
                $replay['settlement_pending']=$freshCase!==null&&(string)$freshCase->state==='settlement_pending';
                return $replay;
            }
            throw $e;
        }
    }

    /**
     * Submit a human claim (advance absence, attendance, delivery or review request).
     * Claims are evidence only: they never settle, complete, cancel or create entitlement.
     */
    public function submitClaim(int $lessonId,int $scheduleVersionId,array $input,string $key,bool $staffConfirmation=false):array{
        $kind=(string)($input['claim_kind']??'');
        if(!in_array($kind,self::CLAIM_KINDS,true))throw new \InvalidArgumentException('Controlled claim kind required');
        if(!is_user_logged_in())$this->requireCapability($kind==='delivery_claim'?self::TEACHER_CLAIM_CAPABILITY:self::STUDENT_CLAIM_CAPABILITY);
        $actor=$this->actor();
        $intent=$this->claimIntent($kind,$input);
        $digest=CanonicalAttendanceIdempotency::key($key);
        // A successful replay must not be re-refused merely because the occurrence later changed,
        // and it must never write a second claim. Resolve that under the same occurrence locks: an
        // existing command is a replay, so it skips the state guard; a new command is revalidated
        // before the case or claim is written.
        $occurrenceGuard=$staffConfirmation
            ?function(object $lockedLesson,object $lockedVersion)use($digest):void{
                if($this->repository->command($digest)!==null)return;
                $this->assertStaffConfirmationOccurrence($lockedLesson,$lockedVersion);
            }
            :null;
        $this->repository->begin();
        try{
            [$case,$lesson,$version,$created]=$this->lockOccurrence($lessonId,$scheduleVersionId,null,null,$occurrenceGuard);
            $facts=$this->claimFacts($case,$intent);
            $payload=CanonicalAttendanceIdempotency::payload($facts);
            if($winner=$this->repository->command($digest)){ $replay=$this->replayCommand($winner,$payload,'submit_claim'); $this->repository->commit(); return $replay; }
            $this->assertOccurrenceNotSuspended($lesson,$version);
            $late=$this->isAfterTermClosure((int)$case->term_id);
            $this->authoriseOwnership($kind,$case,$late);
            $now=gmdate('Y-m-d H:i:s');
            $intent['attribution']=$this->isAdministrator()?'administrator_on_behalf':'own_principal';
            $evidenceId=$this->insertEvidence($case,$lesson,$intent,$now,$actor);
            if(!CanonicalAttendanceValidator::validForCase((int)$case->id,$this->repository,$this->lessons,$this->schedules,true))throw new \InvalidArgumentException('canonical_attendance_integrity_conflict');
            if($late)$this->openAnomaly($case,'late_evidence',$now,$actor);
            $assessment=$this->assessAndDecide($case,$lesson);
            $this->insertCommand($digest,$payload,'submit_claim',$facts,$case,$evidenceId,'recorded',$assessment['decision_id'],$now,$actor);
            $this->repository->commit();
            return array('case_id'=>(int)$case->id,'evidence_id'=>$evidenceId,'assessment'=>$assessment,'settlement'=>null,'created'=>$created);
        }catch(\Throwable$e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replayClaimCommand($winner,$lessonId,$scheduleVersionId,$intent);
            throw $e;
        }
    }

    /**
     * Record a claim that arrived as a provider message and was bound to its sender out of band.
     *
     * The caller has already matched the message sender's phone number to `$studentId` through the
     * durable notification contact projection, and runs inside {@see AttendanceReplySystemActor}, so
     * the evidence carries a real principal instead of a caller-asserted identity. Inputs are still
     * only a claim: this never settles attendance, never adjudicates and never creates a replacement.
     * The occurrence, finality, window and Term gates are the same ones the signed-in Student path
     * enforces, and the recorded case must belong to the resolved Student.
     */
    public function submitVerifiedReplyClaim(int $lessonId,int $scheduleVersionId,int $studentId,string $kind,array $input,string $key):array{
        if($studentId<1)throw new \InvalidArgumentException('verified_reply_sender_required');
        if(!in_array($kind,array('advance_absence_claim','attendance_claim'),true))throw new \InvalidArgumentException('verified_reply_kind_invalid');
        if((string)($input['claim_kind']??$kind)!==$kind)throw new \InvalidArgumentException('verified_reply_kind_invalid');
        $actor=$this->actor();
        $intent=$this->claimIntent($kind,$input);
        $digest=CanonicalAttendanceIdempotency::key($key);
        $this->repository->begin();
        try{
            [$case,$lesson,$version,$created]=$this->lockOccurrence($lessonId,$scheduleVersionId);
            $facts=$this->claimFacts($case,$intent);
            $payload=CanonicalAttendanceIdempotency::payload($facts);
            if($winner=$this->repository->command($digest)){ $replay=$this->replayClaimCommand($winner,$lessonId,$scheduleVersionId,$intent); $this->repository->commit(); return $replay; }
            $this->assertOccurrenceNotSuspended($lesson,$version);
            if((int)$case->student_id!==$studentId)throw new \InvalidArgumentException('verified_reply_binding_mismatch');
            if((string)$case->state==='settled')throw new \InvalidArgumentException('verified_reply_outcome_final');
            if(gmdate('Y-m-d H:i:s')>=(string)$case->window_end_utc)throw new \InvalidArgumentException('verified_reply_window_closed');
            $late=$this->isAfterTermClosure((int)$case->term_id);
            if($late)throw new \InvalidArgumentException('verified_reply_late_evidence');
            $now=gmdate('Y-m-d H:i:s');
            $intent['attribution']='verified_sender_reply';
            $evidenceId=$this->insertEvidence($case,$lesson,$intent,$now,$actor);
            if(!CanonicalAttendanceValidator::validForCase((int)$case->id,$this->repository,$this->lessons,$this->schedules,true))throw new \InvalidArgumentException('canonical_attendance_integrity_conflict');
            $assessment=$this->assessAndDecide($case,$lesson);
            $this->insertCommand($digest,$payload,'submit_claim',$facts,$case,$evidenceId,'recorded',$assessment['decision_id'],$now,$actor);
            $this->repository->commit();
            return array('case_id'=>(int)$case->id,'evidence_id'=>$evidenceId,'assessment'=>$assessment,'settlement'=>null,'created'=>$created);
        }catch(\Throwable $e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replayClaimCommand($winner,$lessonId,$scheduleVersionId,$intent);
            throw $e;
        }
    }

    /** Phase-W handoff: capability proof is re-bound to the exact occurrence before intake. */
    public function submitCapabilityClaim(\Delnavazan\Platform\Portals\PublicCapabilityReadSubject $subject,string $redemptionReference):array{
        if($subject->purpose!=='lesson_absence'||$subject->studentId===null)throw new \InvalidArgumentException('portal_capability_binding_mismatch');
        if(trim($redemptionReference)==='')throw new \InvalidArgumentException('portal_confirmation_invalid');
        $digest=CanonicalAttendanceIdempotency::key('portal_absence:'.$redemptionReference);
        $redemptionDigest=hash('sha256',$redemptionReference);
        $payload=CanonicalAttendanceIdempotency::payload(array('operation'=>'submit_capability_claim','capability_id'=>$subject->capabilityId,'lesson_id'=>$subject->lessonId,'schedule_version_id'=>$subject->scheduleVersionId,'generation'=>$subject->generation,'redemption_reference_digest'=>$redemptionDigest));
        $this->repository->begin();
        try{
            global $wpdb;$p=$wpdb->prefix.'dzn_';
            $cap=$wpdb->get_row($wpdb->prepare("SELECT c.* FROM {$p}portal_public_capabilities c INNER JOIN {$p}portal_public_action_events a ON a.id=c.consumed_action_event_id AND a.action_state='confirmed_submitting' WHERE c.id=%d AND c.lesson_id=%d AND c.schedule_version_id=%d AND c.purpose=%s AND c.generation=%d AND c.subject_student_id=%d AND c.state='consumed' FOR UPDATE",$subject->capabilityId,$subject->lessonId,$subject->scheduleVersionId,\Delnavazan\Platform\Portals\PortalRule::ABSENCE,$subject->generation,$subject->studentId));
            if(!$cap)throw new \InvalidArgumentException('portal_capability_binding_mismatch');
            // Resolve an exact durable result before mutable finality, window, and term gates.
            if($winner=$this->repository->command($digest)){$replay=$this->replayCommand($winner,$payload,'submit_capability_claim');$this->repository->commit();return array_merge($replay,array('lesson_id'=>$subject->lessonId,'schedule_version_id'=>$subject->scheduleVersionId,'student_id'=>$subject->studentId,'attribution'=>'public_capability_on_behalf','redemption_reference_digest'=>$redemptionDigest));}
            $studentLink=$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}student_principal_links WHERE student_id=%d AND status='active' AND revoked_at IS NULL LIMIT 1",$subject->studentId));
            if(!$studentLink)throw new \InvalidArgumentException('portal_capability_binding_mismatch');
            $capabilityAudit=array('capability_id'=>(int)$cap->id,'generation'=>(int)$cap->generation,'redemption_reference_digest'=>$redemptionDigest,'evidence_reference_digest'=>CanonicalAttendanceIdempotency::evidence($redemptionReference),'attribution'=>'public_capability_on_behalf');
            [$case,$lesson,$version,$created]=$this->lockOccurrence($subject->lessonId,$subject->scheduleVersionId,self::PUBLIC_CAPABILITY_AUDIT_ACTOR,$capabilityAudit);
            $this->assertOccurrenceNotSuspended($lesson,$version);
            if((int)$case->student_id!==$subject->studentId)throw new \InvalidArgumentException('portal_capability_binding_mismatch');
            if((string)$case->state==='settled')throw new \InvalidArgumentException('portal_absence_outcome_final');
            if(gmdate('Y-m-d H:i:s')>=(string)$case->window_end_utc)throw new \InvalidArgumentException('portal_absence_window_closed');
            if($this->isAfterTermClosure((int)$case->term_id))throw new \InvalidArgumentException('portal_absence_late_evidence');
            $intent=array('source_kind'=>'student','evidence_kind'=>'advance_absence_claim','provider_code'=>null,'provider_account_digest'=>null,'provider_session_digest'=>null,'provider_event_key_digest'=>null,'provider_payload_digest'=>null,'participant_role'=>null,'participant_identity_state'=>null,'resolved_student_id'=>null,'resolved_teacher_id'=>null,'verification_state'=>'unverified','join_at_utc'=>null,'leave_at_utc'=>null,'observed_at'=>gmdate('Y-m-d H:i:s'),'provenance_digest'=>null,'reason_code'=>'public_capability_absence','evidence_reference_digest'=>CanonicalAttendanceIdempotency::evidence($redemptionReference),'attribution'=>'public_capability_on_behalf');
            $evidenceId=$this->insertEvidence($case,$lesson,$intent,gmdate('Y-m-d H:i:s'),self::PUBLIC_CAPABILITY_AUDIT_ACTOR);
            if(!CanonicalAttendanceValidator::validForCase((int)$case->id,$this->repository,$this->lessons,$this->schedules,true,$capabilityAudit))throw new \InvalidArgumentException('canonical_attendance_integrity_conflict');
            $this->insertCommand($digest,$payload,'submit_capability_claim',array('lesson_id'=>$subject->lessonId,'schedule_version_id'=>$subject->scheduleVersionId),$case,$evidenceId,'submitted',null,gmdate('Y-m-d H:i:s'),self::PUBLIC_CAPABILITY_AUDIT_ACTOR);
            $this->repository->commit();
            return array('case_id'=>(int)$case->id,'evidence_id'=>$evidenceId,'lesson_id'=>$subject->lessonId,'schedule_version_id'=>$subject->scheduleVersionId,'student_id'=>$subject->studentId,'attribution'=>'public_capability_on_behalf','redemption_reference_digest'=>hash('sha256',$redemptionReference),'state'=>'submitted');
        }catch(\Throwable $e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest))){
                $payload=CanonicalAttendanceIdempotency::payload(array('operation'=>'submit_capability_claim','capability_id'=>$subject->capabilityId,'lesson_id'=>$subject->lessonId,'schedule_version_id'=>$subject->scheduleVersionId,'generation'=>$subject->generation,'redemption_reference_digest'=>hash('sha256',$redemptionReference)));
                $replay=$this->replayCommand($winner,$payload,'submit_capability_claim');
                return array_merge($replay,array('lesson_id'=>$subject->lessonId,'schedule_version_id'=>$subject->scheduleVersionId,'student_id'=>$subject->studentId,'attribution'=>'public_capability_on_behalf','redemption_reference_digest'=>hash('sha256',$redemptionReference)));
            }
            throw $e;
        }
    }

    /**
     * Non-mutating public-capability preflight. Phase W owns the durable redemption claim; this
     * read port must never create or lock a canonical attendance case before that claim commits.
     * The handoff repeats the mutable checks inside its own transaction because this proof can race
     * with finality.
     */
    public function assertCapabilityClaimAdmissible(\Delnavazan\Platform\Portals\PublicCapabilityReadSubject $subject):void{
        if($subject->purpose!=='lesson_absence'||$subject->studentId===null)throw new \InvalidArgumentException('portal_capability_binding_mismatch');
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        if((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}student_principal_links WHERE student_id=%d AND status='active' AND revoked_at IS NULL AND active_slot=1",$subject->studentId))!==1)throw new \InvalidArgumentException('portal_principal_required');
        // An existing case is read only; absence is valid and must not be materialised here.
        $case=$this->repository->caseFor($subject->lessonId,$subject->scheduleVersionId,false);
        $hintLesson=$this->lessons->lesson($subject->lessonId);
        $hintVersion=$this->schedules->version($subject->scheduleVersionId);
        if($hintLesson&&$hintVersion)$this->assertOccurrenceNotSuspended($hintLesson,$hintVersion);
        if(!$case){
            // No case exists yet, so derive the owner occurrence directly. This is deliberately
            // read-only: Phase W must prove the mutable gates before it consumes the capability.
            $lesson=$this->lessons->lesson($subject->lessonId);
            $version=$this->schedules->version($subject->scheduleVersionId);
            $versions=$this->schedules->versionsForLesson($subject->lessonId);
            $latest=$versions?$versions[count($versions)-1]:null;
            if(!$lesson||!$version||!$latest||(int)$version->lesson_id!==$subject->lessonId||(int)$latest->id!==$subject->scheduleVersionId)throw new \InvalidArgumentException('schedule_version_conflict');
            if((int)$lesson->student_id!==$subject->studentId)throw new \InvalidArgumentException('portal_capability_binding_mismatch');
            $window=CanonicalAttendanceRule::window((string)$version->starts_at_utc,(string)$version->ends_at_utc);
            if(gmdate('Y-m-d H:i:s')>=(string)$window['window_end_utc'])throw new \InvalidArgumentException('portal_absence_window_closed');
            if($this->isAfterTermClosure((int)$lesson->term_id))throw new \InvalidArgumentException('portal_absence_late_evidence');
            return;
        }
        if((int)$case->student_id!==$subject->studentId)throw new \InvalidArgumentException('portal_capability_binding_mismatch');
        if((string)$case->state==='settled')throw new \InvalidArgumentException('portal_absence_outcome_final');
        if(gmdate('Y-m-d H:i:s')>=(string)$case->window_end_utc)throw new \InvalidArgumentException('portal_absence_window_closed');
        if($this->isAfterTermClosure((int)$case->term_id))throw new \InvalidArgumentException('portal_absence_late_evidence');
    }

    /** Administrative adjudication: the only Phase-P path allowed to change effective canonical truth. */
    public function adjudicate(int $caseId,array $input,string $key):array{
        $this->requireCapability(self::REVIEW_CAPABILITY);
        $outcome=(string)($input['adjudication']??'');
        if(!in_array($outcome,self::ADJUDICATIONS,true))throw new \InvalidArgumentException('Controlled adjudication required');
        // P-6: the administrator must adjudicate the exact case version they reviewed.
        $expected=(int)($input['expected_case_version']??0);
        if($expected<1)throw new \InvalidArgumentException('expected_case_version_required');
        $actor=$this->actor();
        $digest=CanonicalAttendanceIdempotency::key($key);
        $this->repository->begin();
        try{
            $case=$this->hydrateDurableCase($caseId,'adjudicate');
            $facts=array('case_id'=>$caseId,'adjudication'=>$outcome,'expected_case_version'=>$expected,'lesson_id'=>(int)$case->lesson_id);
            $payload=CanonicalAttendanceIdempotency::payload($facts);
            if($winner=$this->repository->command($digest)){
                $this->validateAdjudicationCommand($winner,$payload,$caseId,$outcome,$expected,(int)$case->lesson_id);
                $this->repository->commit();
                return $this->resumeAdjudicationCommand($winner,$caseId,$outcome,$expected,$facts,$payload,$digest,true);
            }
            $this->assertCaseNotSuspended($case);
            if((int)$case->case_version!==$expected)throw new \RuntimeException('stale_case_version');
            $now=gmdate('Y-m-d H:i:s');
            if($outcome==='record_no_change'){
                $decisionId=$this->recordDecision($case,'admin_adjudication','closed_no_change',null,'administrative_no_change',array(),$now,$actor);
                $this->insertCommand($digest,$payload,'adjudicate',$facts,$case,null,'closed_no_change',$decisionId,$now,$actor);
                $this->repository->commit();
                return array('case_id'=>$caseId,'adjudication'=>$outcome,'state'=>'closed_no_change','decision_id'=>$decisionId,'settlement'=>null);
            }
            // Outbound authority actions (Phase-O delivered truth, Phase-O review/non-delivery) are
            // performed OUTSIDE this transaction: durable intent and original command are persisted
            // together first, then delegation converges, then the final adjudication decision is
            // recorded. The persisted original command makes an interrupted call resumable by its
            // original key/payload without granting fresh authority or rebasing onto newer truth.
            $effective=(new CanonicalLessonDeliveryGuard())->effective((int)$case->lesson_id);
            if($outcome==='settle_delivered'&&$effective!==null&&!in_array((string)$effective->outcome_code,array('delivered','review_required'),true)){
                throw new \InvalidArgumentException('canonical_truth_conflict');
            }
            // Every outbound administrative intent records the exact expected delivery predecessor
            // (none or the exact current effective outcome id). Resolution never retries or adopts
            // a different current outcome and links the published outcome to this intent.
            $expectedOutcomeId=$effective!==null?(int)$effective->id:null;
            $intentDecision=$this->recordDecision($case,'admin_adjudication','settlement_pending',null,'administrative_'.$outcome,array(),$now,$actor,$expectedOutcomeId);
            $this->insertCommand($digest,$payload,'adjudicate',$facts,$case,null,'settlement_pending',$intentDecision,$now,$actor);
            $this->repository->commit();
            do_action('dzn_phase_2a2p_after_adjudication_intent',$caseId,$intentDecision);
            return $this->continueAdjudication($caseId,$outcome,$intentDecision,$facts,$payload,$digest,$expected,false);
        }catch(\Throwable$e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest))){
                return $this->replayAdjudicationCommand($winner,$caseId,$outcome,$expected);
            }
            throw $e;
        }
    }

    /** Validate an existing adjudication command against the exact original request payload/context. */
    private function validateAdjudicationCommand(object $command,string $payload,int $caseId,string $outcome,int $expected,int $lessonId):void{
        if(!hash_equals((string)$command->command_payload_digest,$payload))throw new IdempotencyConflictException('Idempotency conflict');
        if((string)$command->command_domain!=='canonical_attendance_v1'||(string)$command->operation!=='adjudicate')throw new \RuntimeException('Contaminated canonical attendance command');
        if((int)($command->case_id??0)!==$caseId||(int)($command->lesson_id??0)!==$lessonId)throw new IdempotencyConflictException('Idempotency conflict');
        if($command->expected_case_version!==null&&(int)$command->expected_case_version!==$expected)throw new IdempotencyConflictException('Idempotency conflict');
    }

    /**
     * Resume an existing adjudication command by its original identity: completed legacy/final
     * commands return their recorded result; pending durable-intent commands resume only the exact
     * original intent, or refuse when that intent is no longer authoritative.
     */
    private function resumeAdjudicationCommand(object $winner,int $caseId,string $outcome,int $expected,array $facts,string $payload,string $digest,bool $replay):array{
        $this->validateAdjudicationCommand($winner,$payload,$caseId,$outcome,$expected,(int)$facts['lesson_id']);
        if((string)$winner->result_state!=='settlement_pending'){
            return $this->replayCommand($winner,$payload,'adjudicate');
        }
        $intentDecisionId=$winner->result_decision_id===null?0:(int)$winner->result_decision_id;
        if($intentDecisionId<1)throw new \RuntimeException('Contaminated canonical attendance command');
        return $this->continueAdjudication($caseId,$outcome,$intentDecisionId,$facts,$payload,$digest,$expected,$replay);
    }

    /** Continue a durable administrative adjudication intent without creating fresh authority. */
    private function continueAdjudication(int $caseId,string $outcome,int $intentDecisionId,array $facts,string $payload,string $digest,int $expected,bool $replay):array{
        $intent=$this->repository->decision($intentDecisionId);
        if(!$intent||(int)$intent->case_id!==$caseId
            ||(string)$intent->decision_kind!=='admin_adjudication'
            ||(string)$intent->state_after!=='settlement_pending'
            ||(string)($intent->decision_basis??'')!=='administrative_'.$outcome){
            throw new \RuntimeException('Contaminated canonical attendance intent');
        }
        if($outcome==='settle_delivered')return $this->continueAdministrativeSettleDelivered($caseId,$intent,$facts,$payload,$digest,$expected,$replay);
        return $this->continueAdministrativeNonDelivery($caseId,$intent,$facts,$payload,$digest,$expected,$replay);
    }

    /** Resume or complete the exact pinned delivered-outcome resolution for an administrative intent. */
    private function continueAdministrativeSettleDelivered(int $caseId,object $intent,array $facts,string $payload,string $digest,int $expected,bool $replay):array{
        $case=$this->repository->caseById($caseId);
        if(!$case)throw new \InvalidArgumentException('canonical_attendance_case_required');
        $this->assertCaseNotSuspended($case);
        $intentDecisionId=(int)$intent->id;
        $intentSeq=(int)$intent->decision_sequence;
        $decisions=$this->repository->decisionsForCase($caseId);
        $pin=null;
        foreach($decisions as$decision){
            if((int)$decision->decision_sequence===$intentSeq+1
                &&(string)$decision->decision_kind==='settlement_requested'
                &&(string)$decision->state_after==='settlement_pending'
                &&(string)($decision->decision_basis??'')==='administrative_settle_delivered'
                &&(int)($decision->result_outcome_id??0)>0){
                $pin=$decision;
            }
        }
        if($pin!==null){
            $pinnedOutcomeId=(int)$pin->result_outcome_id;
            $pinSeq=(int)$pin->decision_sequence;
            foreach($decisions as$decision){
                if((int)$decision->decision_sequence===$pinSeq+1
                    &&(string)$decision->decision_kind==='admin_adjudication'
                    &&(string)$decision->state_after==='settled'
                    &&(string)($decision->decision_basis??'')==='administrative_settle_delivered'
                    &&(int)($decision->result_outcome_id??0)===$pinnedOutcomeId){
                    return $this->recordedAdministrativeSettleResult($case,$intentDecisionId,$pin,$decision,$pinnedOutcomeId,true);
                }
            }
            if((string)$case->state==='settled'){
                $latest=$case->latest_decision_id===null?null:$this->repository->decision((int)$case->latest_decision_id);
                if($latest!==null
                    &&(string)$latest->state_after==='settled'
                    &&in_array((string)$latest->decision_kind,array('settlement_completed','admin_adjudication'),true)
                    &&(int)($latest->result_outcome_id??0)===$pinnedOutcomeId
                    &&(int)$latest->decision_sequence===$pinSeq+1){
                    (new CanonicalLessonDeliveryService())->assertEffectiveDeliveredOutcome((int)$case->lesson_id,$pinnedOutcomeId);
                    return $this->recordedAdministrativeSettleResult($case,$intentDecisionId,$pin,$latest,$pinnedOutcomeId,true,true);
                }
                throw new \InvalidArgumentException('attendance_settlement_review_required');
            }
            if((string)$case->state!=='settlement_pending'||(int)$case->latest_decision_id!==(int)$pin->id){
                throw new \InvalidArgumentException('attendance_settlement_not_pending');
            }
            return $this->finalizeAdministrativeSettleDelivered($caseId,$intentDecisionId,(int)$pin->id,$pinnedOutcomeId,$replay);
        }
        if((string)$case->state!=='settlement_pending'||(int)$case->latest_decision_id!==$intentDecisionId){
            throw new \InvalidArgumentException('attendance_settlement_not_pending');
        }
        do_action('dzn_phase_2a2p_before_delivery_intent_resolution',$caseId,$intentDecisionId);
        $expectedPredecessorId=$intent->result_outcome_id===null?0:(int)$intent->result_outcome_id;
        $actor=$this->actor();
        $hydrated=null;
        $pinDecisionId=0;
        try{
            $resolved=(new CanonicalLessonDeliveryService())->resolveDeliveredOutcomeForIntent(
                (int)$case->lesson_id,
                $expectedPredecessorId,
                array(
                    'reason_code'=>'attendance_adjudicated_settlement',
                    'evidence_channel'=>'authenticated_platform',
                    'evidence_reference'=>'attendance-case-'.$case->uid,
                    'evidence_at'=>gmdate('Y-m-d H:i:s'),
                ),
                'attendance-adjudication-outcome-'.$case->uid.'-intent-'.$intentDecisionId.'-e'.$expectedPredecessorId,
                function(?object $effective,object $lesson) use($caseId,$intentDecisionId,&$hydrated):void{
                    $hydrated=$this->hydrateDurableCase($caseId,'adjudicate_resolve');
                    if((string)$hydrated->state!=='settlement_pending'||(int)$hydrated->latest_decision_id!==$intentDecisionId){
                        throw new \InvalidArgumentException('attendance_settlement_not_pending');
                    }
                },
                function(int $outcomeId,?int $predecessorId,bool $created) use(&$hydrated,&$pinDecisionId,$actor):void{
                    if(!is_object($hydrated))throw new \InvalidArgumentException('attendance_settlement_not_pending');
                    $now=gmdate('Y-m-d H:i:s');
                    $pinDecisionId=$this->recordDecision($hydrated,'settlement_requested','settlement_pending',null,'administrative_settle_delivered',array(),$now,$actor,$outcomeId);
                }
            );
        }catch(\InvalidArgumentException $error){
            if($error->getMessage()==='stale_delivery_outcome')throw new \InvalidArgumentException('attendance_settlement_review_required');
            throw $error;
        }
        if($pinDecisionId<1||(int)($resolved['outcome_id']??0)<1)throw new \RuntimeException('attendance_settlement_incomplete');
        return $this->finalizeAdministrativeSettleDelivered($caseId,$intentDecisionId,$pinDecisionId,(int)$resolved['outcome_id'],$replay);
    }

    /** Finalize a pinned administrative delivered settlement under the canonical delivery lock. */
    private function finalizeAdministrativeSettleDelivered(int $caseId,int $intentDecisionId,int $pinDecisionId,int $pinnedOutcomeId,bool $replay):array{
        $case=$this->repository->caseById($caseId);
        if(!$case)throw new \InvalidArgumentException('canonical_attendance_case_required');
        $pin=$this->repository->decision($pinDecisionId);
        if(!$pin||(int)$pin->case_id!==$caseId
            ||(string)$pin->decision_kind!=='settlement_requested'
            ||(string)$pin->state_after!=='settlement_pending'
            ||(string)($pin->decision_basis??'')!=='administrative_settle_delivered'
            ||(int)($pin->result_outcome_id??0)!==$pinnedOutcomeId){
            throw new \InvalidArgumentException('attendance_settlement_review_required');
        }
        $pinSeq=(int)$pin->decision_sequence;
        $decisions=$this->repository->decisionsForCase($caseId);
        foreach($decisions as$decision){
            if((int)$decision->decision_sequence===$pinSeq+1
                &&(string)$decision->decision_kind==='admin_adjudication'
                &&(string)$decision->state_after==='settled'
                &&(string)($decision->decision_basis??'')==='administrative_settle_delivered'
                &&(int)($decision->result_outcome_id??0)===$pinnedOutcomeId){
                return $this->recordedAdministrativeSettleResult($case,$intentDecisionId,$pin,$decision,$pinnedOutcomeId,true);
            }
        }
        if((string)$case->state==='settled'){
            $latest=$case->latest_decision_id===null?null:$this->repository->decision((int)$case->latest_decision_id);
            if($latest!==null
                &&(string)$latest->state_after==='settled'
                &&in_array((string)$latest->decision_kind,array('settlement_completed','admin_adjudication'),true)
                &&(int)($latest->result_outcome_id??0)===$pinnedOutcomeId
                &&(int)$latest->decision_sequence===$pinSeq+1){
                (new CanonicalLessonDeliveryService())->assertEffectiveDeliveredOutcome((int)$case->lesson_id,$pinnedOutcomeId);
                return $this->recordedAdministrativeSettleResult($case,$intentDecisionId,$pin,$latest,$pinnedOutcomeId,true,true);
            }
            throw new \InvalidArgumentException('attendance_settlement_review_required');
        }
        if((string)$case->state!=='settlement_pending'||(int)$case->latest_decision_id!==$pinDecisionId){
            throw new \InvalidArgumentException('attendance_settlement_not_pending');
        }
        $lessonId=(int)$case->lesson_id;
        $settlement=$this->settlement->settleDelivered($caseId,true,$pinDecisionId);
        $settledOutcomeId=(int)($settlement['outcome_id']??0);
        if($settledOutcomeId<1||$settledOutcomeId!==$pinnedOutcomeId)throw new \InvalidArgumentException('attendance_settlement_review_required');
        do_action('dzn_phase_2a2p_before_adjudication_finalization',$caseId,$settledOutcomeId);
        $actor=$this->actor();
        $result=(new CanonicalLessonDeliveryService())->withEffectiveDeliveredOutcome($lessonId,$settledOutcomeId,function() use($caseId,$settlement,$settledOutcomeId,$intentDecisionId,$pinDecisionId,$actor):array{
            $hydrated=$this->hydrateDurableCase($caseId,'adjudicate_final');
            if((string)$hydrated->state!=='settlement_pending'||(int)$hydrated->latest_decision_id!==$pinDecisionId){
                // Accept a concurrent exact same-pin winner only when durable settled evidence
                // links the exact pinned outcome; any other disposition still refuses.
                if((string)$hydrated->state==='settled'&&$hydrated->latest_decision_id!==null){
                    $latest=$this->repository->decision((int)$hydrated->latest_decision_id,true);
                    if($latest&&(int)$latest->case_id===$caseId
                        &&(string)$latest->state_after==='settled'
                        &&(int)($latest->result_outcome_id??0)===$settledOutcomeId
                        &&((string)$latest->decision_kind==='admin_adjudication'
                            ?(string)($latest->decision_basis??'')==='administrative_settle_delivered'
                            :(string)$latest->decision_kind==='settlement_completed')
                        &&(($pinRow=$this->repository->decision($pinDecisionId,true))!==null)
                        &&(int)$latest->decision_sequence===(int)$pinRow->decision_sequence+1){
                        return array('case_id'=>(int)$hydrated->id,'adjudication'=>'settle_delivered','state'=>'settled','decision_id'=>(int)$latest->id,'settlement'=>$settlement,'intent_decision_id'=>$intentDecisionId,'pin_decision_id'=>$pinDecisionId,'converged'=>true);
                    }
                }
                throw new \InvalidArgumentException('attendance_settlement_not_pending');
            }
            $state='settled';
            $now=gmdate('Y-m-d H:i:s');
            $decisionId=$this->recordDecision($hydrated,'admin_adjudication',$state,null,'administrative_settle_delivered',array(),$now,$actor,$settledOutcomeId);
            return array('case_id'=>(int)$hydrated->id,'adjudication'=>'settle_delivered','state'=>$state,'decision_id'=>$decisionId,'settlement'=>$settlement,'intent_decision_id'=>$intentDecisionId,'pin_decision_id'=>$pinDecisionId);
        });
        if($replay){$result['idempotent']=true;$result['operation']='adjudicate';$result['evidence_id']=null;}
        return $result;
    }

    /** Return the immutable recorded result for a completed administrative settlement command. */
    private function recordedAdministrativeSettleResult(object $case,int $intentDecisionId,object $pin,object $final,int $pinnedOutcomeId,bool $replay,bool $converged=false):array{
        $result=array(
            'case_id'=>(int)$case->id,'operation'=>'adjudicate','adjudication'=>'settle_delivered','idempotent'=>true,
            'evidence_id'=>null,'state'=>'settled','decision_id'=>(int)$final->id,
            'settlement'=>array('lesson_id'=>(int)$case->lesson_id,'outcome_id'=>$pinnedOutcomeId,'lesson_state'=>'completed','converged'=>true),
            'intent_decision_id'=>$intentDecisionId,'pin_decision_id'=>(int)$pin->id,
        );
        if($converged)$result['converged']=true;
        return $result;
    }

    /** Resume or finalize a durable administrative review/non-delivery adjudication intent. */
    private function continueAdministrativeNonDelivery(int $caseId,object $intent,array $facts,string $payload,string $digest,int $expected,bool $replay):array{
        $case=$this->repository->caseById($caseId);
        if(!$case)throw new \InvalidArgumentException('canonical_attendance_case_required');
        $this->assertCaseNotSuspended($case);
        $intentDecisionId=(int)$intent->id;
        $outcome=(string)substr((string)$intent->decision_basis,strlen('administrative_'));
        $outcomeCode=$outcome==='review_required'?'review_required':'teacher_non_delivery';
        $intentSeq=(int)$intent->decision_sequence;
        $decisions=$this->repository->decisionsForCase($caseId);
        $pin=null;
        foreach($decisions as$decision){
            if((int)$decision->decision_sequence===$intentSeq+1
                &&(string)$decision->decision_kind==='settlement_requested'
                &&(string)$decision->state_after==='settlement_pending'
                &&(string)($decision->decision_basis??'')==='administrative_'.$outcome
                &&(int)($decision->result_outcome_id??0)>0){
                $pin=$decision;
            }
        }
        if($pin!==null){
            $pinnedOutcomeId=(int)$pin->result_outcome_id;
            $pinSeq=(int)$pin->decision_sequence;
            foreach($decisions as$decision){
                if((int)$decision->decision_sequence===$pinSeq+1
                    &&(string)$decision->decision_kind==='admin_adjudication'
                    &&(string)$decision->state_after==='adjudicated'
                    &&(string)($decision->decision_basis??'')==='administrative_'.$outcome
                    &&(int)($decision->result_outcome_id??0)===$pinnedOutcomeId){
                    return $this->recordedAdministrativeNonDeliveryResult($case,$intentDecisionId,$pin,$decision,$pinnedOutcomeId,$outcome);
                }
            }
            if((string)$case->state!=='settlement_pending'||(int)$case->latest_decision_id!==(int)$pin->id){
                throw new \InvalidArgumentException('attendance_settlement_not_pending');
            }
            return $this->finalizeAdministrativeNonDelivery($caseId,$intentDecisionId,$intent,(int)$pin->id,$pinnedOutcomeId,$outcomeCode,$replay);
        }
        if((string)$case->state!=='settlement_pending'||(int)$case->latest_decision_id!==$intentDecisionId){
            throw new \InvalidArgumentException('attendance_settlement_not_pending');
        }
        $lesson=$this->lessons->lesson((int)$case->lesson_id);
        $lessonState=(string)($lesson->lifecycle_state??'');
        if(!in_array($lessonState,array('authorised','completed'),true))throw new \InvalidArgumentException('lesson_not_delivery_recordable');
        do_action('dzn_phase_2a2p_before_delivery_intent_resolution',$caseId,$intentDecisionId);
        $expectedPredecessorId=$intent->result_outcome_id===null?0:(int)$intent->result_outcome_id;
        $actor=$this->actor();
        $hydrated=null;
        $pinDecisionId=0;
        try{
            $resolved=(new CanonicalLessonDeliveryService())->resolveAdjudicatedOutcomeForIntent(
                (int)$case->lesson_id,
                $outcomeCode,
                $expectedPredecessorId,
                array(
                    'reason_code'=>'attendance_administrative_adjudication',
                    'evidence_channel'=>'authenticated_platform',
                    'evidence_reference'=>'attendance-case-'.$case->uid,
                    'evidence_at'=>gmdate('Y-m-d H:i:s'),
                ),
                'attendance-adjudication-outcome-'.$case->uid.'-'.$outcomeCode.'-intent-'.$intentDecisionId.'-e'.$expectedPredecessorId,
                function(?object $effective,object $lesson) use($caseId,$intentDecisionId,&$hydrated):void{
                    $hydrated=$this->hydrateDurableCase($caseId,'adjudicate_outcome_resolve');
                    if((string)$hydrated->state!=='settlement_pending'||(int)$hydrated->latest_decision_id!==$intentDecisionId){
                        throw new \InvalidArgumentException('attendance_settlement_not_pending');
                    }
                },
                function(int $outcomeId,?int $predecessorId,bool $created) use(&$hydrated,&$pinDecisionId,$actor,$outcome):void{
                    if(!is_object($hydrated))throw new \InvalidArgumentException('attendance_settlement_not_pending');
                    $now=gmdate('Y-m-d H:i:s');
                    $pinDecisionId=$this->recordDecision($hydrated,'settlement_requested','settlement_pending',null,'administrative_'.$outcome,array(),$now,$actor,$outcomeId);
                }
            );
        }catch(\InvalidArgumentException $error){
            if($error->getMessage()==='stale_delivery_outcome')throw new \InvalidArgumentException('attendance_settlement_review_required');
            throw $error;
        }
        if($pinDecisionId<1||(int)($resolved['outcome_id']??0)<1)throw new \RuntimeException('attendance_settlement_incomplete');
        return $this->finalizeAdministrativeNonDelivery($caseId,$intentDecisionId,$intent,$pinDecisionId,(int)$resolved['outcome_id'],$outcomeCode,$replay);
    }

    /** Finalize a pinned review/non-delivery adjudication only while its exact published outcome remains effective. */
    private function finalizeAdministrativeNonDelivery(int $caseId,int $intentDecisionId,object $intent,int $pinDecisionId,int $pinnedOutcomeId,string $outcomeCode,bool $replay):array{
        $case=$this->repository->caseById($caseId);
        if(!$case)throw new \InvalidArgumentException('canonical_attendance_case_required');
        $outcome=(string)substr((string)$intent->decision_basis,strlen('administrative_'));
        $pin=$this->repository->decision($pinDecisionId);
        if(!$pin||(int)$pin->case_id!==$caseId
            ||(string)$pin->decision_kind!=='settlement_requested'
            ||(string)$pin->state_after!=='settlement_pending'
            ||(string)($pin->decision_basis??'')!=='administrative_'.$outcome
            ||(int)($pin->result_outcome_id??0)!==$pinnedOutcomeId){
            throw new \InvalidArgumentException('attendance_settlement_review_required');
        }
        $pinSeq=(int)$pin->decision_sequence;
        $decisions=$this->repository->decisionsForCase($caseId);
        foreach($decisions as$decision){
            if((int)$decision->decision_sequence===$pinSeq+1
                &&(string)$decision->decision_kind==='admin_adjudication'
                &&(string)$decision->state_after==='adjudicated'
                &&(string)($decision->decision_basis??'')==='administrative_'.$outcome
                &&(int)($decision->result_outcome_id??0)===$pinnedOutcomeId){
                return $this->recordedAdministrativeNonDeliveryResult($case,$intentDecisionId,$pin,$decision,$pinnedOutcomeId,$outcome);
            }
        }
        if((string)$case->state!=='settlement_pending'||(int)$case->latest_decision_id!==$pinDecisionId){
            throw new \InvalidArgumentException('attendance_settlement_not_pending');
        }
        do_action('dzn_phase_2a2p_before_adjudication_finalization',$caseId,$pinnedOutcomeId);
        $actor=$this->actor();
        $result=(new CanonicalLessonDeliveryService())->withEffectiveOutcome((int)$case->lesson_id,$pinnedOutcomeId,$outcomeCode,function() use($caseId,$intentDecisionId,$pinDecisionId,$pinnedOutcomeId,$outcome,$actor):array{
            $hydrated=$this->hydrateDurableCase($caseId,'adjudicate_final');
            if((string)$hydrated->state!=='settlement_pending'||(int)$hydrated->latest_decision_id!==$pinDecisionId){
                throw new \InvalidArgumentException('attendance_settlement_not_pending');
            }
            $state='adjudicated';
            $now=gmdate('Y-m-d H:i:s');
            $decisionId=$this->recordDecision($hydrated,'admin_adjudication',$state,null,'administrative_'.$outcome,array(),$now,$actor,$pinnedOutcomeId);
            return array('case_id'=>(int)$hydrated->id,'adjudication'=>$outcome,'state'=>$state,'decision_id'=>$decisionId,'settlement'=>null,'intent_decision_id'=>$intentDecisionId,'pin_decision_id'=>$pinDecisionId,'outcome_id'=>$pinnedOutcomeId);
        });
        if($replay){$result['idempotent']=true;$result['operation']='adjudicate';$result['evidence_id']=null;}
        return $result;
    }

    /** Return the immutable recorded result for a completed review/non-delivery adjudication. */
    private function recordedAdministrativeNonDeliveryResult(object $case,int $intentDecisionId,object $pin,object $final,int $pinnedOutcomeId,string $outcome):array{
        return array(
            'case_id'=>(int)$case->id,'operation'=>'adjudicate','adjudication'=>$outcome,'idempotent'=>true,
            'evidence_id'=>null,'state'=>'adjudicated','decision_id'=>(int)$final->id,
            'settlement'=>null,'intent_decision_id'=>$intentDecisionId,
            'pin_decision_id'=>(int)$pin->id,'outcome_id'=>$pinnedOutcomeId,
        );
    }

    /** Re-run assessment for a case (administrator) so a pending settlement can converge. */
    public function reassess(int $caseId,array $input,string $key):array{
        $this->requireCapability(self::REVIEW_CAPABILITY);
        $expected=(int)($input['expected_case_version']??0);
        if($expected<1)throw new \InvalidArgumentException('expected_case_version_required');
        $digest=CanonicalAttendanceIdempotency::key($key);
        $this->repository->begin();
        try{
            $case=$this->hydrateDurableCase($caseId,'reassess');
            $lesson=$this->lessons->lesson((int)$case->lesson_id,true);
            $facts=array('case_id'=>$caseId,'operation'=>'reassess','expected_case_version'=>$expected);
            $payload=CanonicalAttendanceIdempotency::payload($facts);
            if($winner=$this->repository->command($digest)){ $replay=$this->replayCommand($winner,$payload,'reassess'); $this->repository->commit(); return $replay; }
            $this->assertCaseNotSuspended($case);
            if((int)$case->case_version!==$expected)throw new \RuntimeException('stale_case_version');
            $assessment=$this->assessAndDecide($case,$lesson);
            $this->insertCommand($digest,$payload,'reassess',$facts,$case,null,$assessment['state'],$assessment['decision_id'],gmdate('Y-m-d H:i:s'),$this->actor());
            $this->repository->commit();
            $settlement=$this->maybeSettle($case,$assessment);
            return array('case_id'=>$caseId,'assessment'=>$assessment,'settlement'=>$settlement);
        }catch(\Throwable$e){
            $this->repository->rollback();
            if($this->repository->duplicate($e)==='command_key_digest'&&($winner=$this->repository->command($digest)))return $this->replayReassessCommand($winner,$caseId,$expected);
            throw $e;
        }
    }

    // ---------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------

    /** @return array{0:object,1:object,2:object,3:bool} */
    private function lockOccurrence(int $lessonId,int $scheduleVersionId,?int $auditActor=null,?array $capabilityAudit=null,?callable $occurrenceGuard=null):array{
        $hint=$this->lessons->lesson($lessonId);
        if(!$hint||(string)($hint->record_model??'')!=='canonical_term_lesson_v1')throw new \InvalidArgumentException('canonical_lesson_required');
        $enrolmentHint=$this->lessons->enrolment((int)$hint->enrolment_id);
        if(!$enrolmentHint)throw new \InvalidArgumentException('canonical_enrolment_required');
        $this->lessons->lockRoot($enrolmentHint);
        $this->lessons->enrolment((int)$hint->enrolment_id,true);
        $lesson=$this->lessons->lesson($lessonId,true);
        $versions=$this->schedules->versionsForLesson($lessonId,true);
        $version=null;
        foreach($versions as$candidate)if((int)$candidate->id===$scheduleVersionId)$version=$candidate;
        if(!$version)throw new \InvalidArgumentException('schedule_version_conflict');
        $latest=$versions?$versions[count($versions)-1]:null;
        if(!$latest||(int)$latest->id!==$scheduleVersionId)throw new \InvalidArgumentException('schedule_version_conflict');
        if((int)($hint->teacher_assignment_id??0)>0)$this->lessons->assignmentById((int)$hint->teacher_assignment_id,true);
        do_action('dzn_phase_2a2p_occurrence_locked',$lessonId,$scheduleVersionId);
        // Staff confirmation revalidates the exact applicable, ended canonical occurrence under
        // these occurrence locks, before the case or claim is written. Generic historical intake
        // passes no guard and keeps its existing behaviour.
        if($occurrenceGuard!==null)$occurrenceGuard($lesson,$version);
        // Policy rows are immutable authority: read without a lock so occurrences that share one
        // policy never serialise against each other.
        $policy=$this->repository->applicablePolicy((string)$version->starts_at_utc,false);
        if(!$policy){
            if($this->repository->latestPolicy())throw new \InvalidArgumentException('occurrence_before_cutover');
            throw new \InvalidArgumentException('cutover_policy_required');
        }
        $case=$this->repository->caseFor($lessonId,$scheduleVersionId,true);
        $created=false;
        if(!$case){
            // The admitted case freezes the rule version of the policy that covers its occurrence, so
            // an occurrence before the next cutover keeps the rule it was actually admitted under.
            $ruleVersion=(string)($policy->rule_version??'');
            // A policy row is immutable, so a build that cannot assess its version jams the case
            // forever. Fail with a mapped code that names the control instead of the rule's generic
            // exception, so the alert and the operator sentence can point at the cutover.
            if(CanonicalAttendanceRule::policy($ruleVersion)===null)
                throw new \InvalidArgumentException('attendance_rule_version_unknown');
            $window=CanonicalAttendanceRule::window((string)$version->starts_at_utc,(string)$version->ends_at_utc,$ruleVersion);
            $now=gmdate('Y-m-d H:i:s');
            $id=$this->repository->insertCase(array(
                'uid'=>Identifier::uid(),'lesson_id'=>$lessonId,'schedule_version_id'=>$scheduleVersionId,
                'enrolment_id'=>(int)$lesson->enrolment_id,'term_id'=>(int)$lesson->term_id,
                'student_id'=>(int)$lesson->student_id,'teacher_id'=>(int)$lesson->teacher_id,
                'teacher_assignment_id'=>(int)$lesson->teacher_assignment_id,
                'occurrence_start_utc'=>(string)$version->starts_at_utc,'occurrence_end_utc'=>(string)$version->ends_at_utc,
                'window_end_utc'=>(string)$window['window_end_utc'],'rule_version'=>$ruleVersion,
                'cutover_policy_id'=>(int)$policy->id,
                'state'=>'open','case_version'=>1,'latest_decision_id'=>null,
                'created_at'=>$now,'created_by'=>$this->actor($auditActor),'updated_at'=>$now,'updated_by'=>$this->actor($auditActor),
            ));
            $case=$this->repository->caseById($id,true);
            $created=true;
            do_action('dzn_phase_2a2p_after_case_insert',$lessonId,$scheduleVersionId);
        }
        do_action('dzn_phase_2a2p_occurrence_locks_held',$lessonId,$scheduleVersionId);
        if(!CanonicalAttendanceValidator::validForCase((int)$case->id,$this->repository,$this->lessons,$this->schedules,true,$capabilityAudit))throw new \InvalidArgumentException('canonical_attendance_integrity_conflict');
        return array($case,$lesson,$version,$created);
    }

    /**
     * Staff confirmation only: the exact applicable, ended canonical occurrence is revalidated
     * under the occurrence locks. A cancelled or released occurrence, a future occurrence and an
     * in-progress occurrence are refused before any case or claim is inserted.
     */
    private function assertOccurrenceNotSuspended(object $lesson,object $version):void{
        if(EmergencySuspensionService::occurrenceSuspended((int)($lesson->teacher_id??0),(string)($version->starts_at_utc??''),(string)($version->ends_at_utc??'')))throw new \InvalidArgumentException('lesson_suspended_under_bcp_001');
    }

    private function assertCaseNotSuspended(object $case):void{
        if(EmergencySuspensionService::occurrenceSuspended((int)($case->teacher_id??0),(string)($case->occurrence_start_utc??''),(string)($case->occurrence_end_utc??'')))throw new \InvalidArgumentException('lesson_suspended_under_bcp_001');
    }

    private function assertStaffConfirmationOccurrence(object $lesson,object $version):void{
        if((string)($lesson->record_model??'')!=='canonical_term_lesson_v1'||($lesson->archived_at??null)!==null)throw new \InvalidArgumentException('canonical_occurrence_required');
        if((int)($version->applicable_slot??0)!==1||($version->superseded_at??null)!==null)throw new \InvalidArgumentException('stale_schedule_version');
        $starts=(string)($version->starts_at_utc??'');$ends=(string)($version->ends_at_utc??'');
        if($starts===''||$ends==='')throw new \InvalidArgumentException('canonical_occurrence_required');
        $now=gmdate('Y-m-d H:i:s');
        if($starts>$now)throw new \InvalidArgumentException('occurrence_not_started');
        if($ends>$now)throw new \InvalidArgumentException('occurrence_not_ended');
        if((string)($lesson->lifecycle_state??'')==='cancelled')throw new \InvalidArgumentException('canonical_lesson_cancelled');
    }

    /**
     * A durable case is re-validated in full before any canonical consequence may be attempted.
     *
     * Lock order matches the shared Phase-P writer order (identity root -> Lesson -> schedule
     * versions -> Teacher assignment -> attendance case) so reassessment, adjudication and pending
     * reassessment cannot deadlock against provider intake or settlement acknowledgement, which
     * acquire the identity root first and the attendance case last.
     */
    private function hydrateDurableCase(int $caseId,string $operation):object{
        $hint=$this->repository->caseById($caseId);
        if(!$hint)throw new \InvalidArgumentException('canonical_attendance_case_required');
        $lessonHint=$this->lessons->lesson((int)$hint->lesson_id);
        if(!$lessonHint||(string)($lessonHint->record_model??'')!=='canonical_term_lesson_v1')throw new \InvalidArgumentException('canonical_lesson_required');
        $enrolmentHint=$this->lessons->enrolment((int)$lessonHint->enrolment_id);
        if(!$enrolmentHint)throw new \InvalidArgumentException('canonical_enrolment_required');
        $this->lessons->lockRoot($enrolmentHint);
        $this->lessons->enrolment((int)$lessonHint->enrolment_id,true);
        $this->lessons->lesson((int)$hint->lesson_id,true);
        $versions=$this->schedules->versionsForLesson((int)$hint->lesson_id,true);
        if((int)($hint->teacher_assignment_id??0)>0)$this->lessons->assignmentById((int)$hint->teacher_assignment_id,true);
        do_action('dzn_phase_2a2p_occurrence_locked',(int)$hint->lesson_id,(int)$hint->schedule_version_id);
        $case=$this->repository->caseById($caseId,true);
        if(!$case)throw new \InvalidArgumentException('canonical_attendance_case_required');
        if((int)$case->lesson_id!==(int)$hint->lesson_id||(int)$case->schedule_version_id!==(int)$hint->schedule_version_id)throw new \InvalidArgumentException('canonical_attendance_integrity_conflict');
        if(!CanonicalAttendanceValidator::validForCase($caseId,$this->repository,$this->lessons,$this->schedules,true))throw new \InvalidArgumentException('canonical_attendance_integrity_conflict');
        $latest=$versions?$versions[count($versions)-1]:null;
        if(!$latest||(int)$latest->id!==(int)$case->schedule_version_id)throw new \InvalidArgumentException('schedule_version_conflict');
        do_action('dzn_phase_2a2p_case_hydrated',$caseId,$operation);
        return $case;
    }

    /** Assess the evidence set and durably record the assessment (and anomaly) decisions. */
    private function assessAndDecide(object $case,?object $lesson):array{
        // Cases admitted under the retired identity rule keep their own frozen assessment so their
        // evidence, decisions and settlement stay internally consistent.
        if(CanonicalAttendanceRule::isLegacy((string)($case->rule_version??'')))return $this->assessLegacyAndDecide($case,$lesson);
        $lesson??=$this->lessons->lesson((int)$case->lesson_id,true);
        $evidence=$this->repository->evidenceForCase((int)$case->id,true);
        // The liaison/organizer is excluded once, at provider ingestion: its sessions never become
        // evidence. The stored evidence set is therefore the complete presence authority, so a later
        // liaison discovery can never reinterpret an already admitted occurrence. The scoped rule
        // assessment owns the provider_evidence_missing, participants_below_two,
        // presence_below_threshold and provider_conference_unverified anomaly classifications.
        $corroboratedLegacyScopes=$this->legacyScopeVerifier()->corroboratedScopes($case,$evidence);
        $assessment=CanonicalAttendanceRule::assessScopedPresence($evidence,(string)$case->occurrence_start_utc,(string)$case->occurrence_end_utc,$corroboratedLegacyScopes);
        $anomalies=(array)$assessment['anomalies'];
        if(in_array('provider_conference_unverified',$anomalies,true))$anomalies[]='provider_conference_unverified';
        $now=gmdate('Y-m-d H:i:s');
        $lessonState=(string)($lesson->lifecycle_state??'');
        $termClosed=$this->isAfterTermClosure((int)$case->term_id);
        $effective=(new CanonicalLessonDeliveryGuard())->effective((int)$case->lesson_id);
        if($lessonState==='cancelled')$anomalies[]='lesson_cancelled';
        if($effective&&(string)$effective->outcome_code!=='delivered')$anomalies[]='canonical_outcome_exists';
        if($termClosed)$anomalies[]='late_evidence';
        $eligible=$assessment['eligible']&&!$anomalies&&$lessonState!=='cancelled'&&!$termClosed
            &&(!$effective||(string)$effective->outcome_code==='delivered');
        $anomalies=array_values(array_unique($anomalies));
        $stateAfter=$eligible?'settlement_pending':'ready_for_review';
        $assessmentBasis='scoped_'.($eligible?'automatically_eligible':'review');
        $legacyCorroborationMarker=CanonicalAttendanceRule::legacyCorroborationMarker($evidence,$corroboratedLegacyScopes);
        if($legacyCorroborationMarker!==null)$assessmentBasis.='_l'.$legacyCorroborationMarker;
        $decisionId=$this->recordDecision($case,'assessment',$stateAfter,$assessment['seconds'],$assessmentBasis,array(),$now,$this->actor());
        if(!$eligible){
            foreach($anomalies as$code)$this->openAnomaly($case,$code,$now,$this->actor(),$decisionId);
            $decisionId=$this->recordDecision($case,'anomaly_opened','ready_for_review',$assessment['seconds'],'scoped_review',$anomalies,$now,$this->actor());
        }
        return array(
            'eligible'=>(bool)$eligible,'state'=>$stateAfter,'decision_id'=>$decisionId,
            'qualifying_overlap_seconds'=>(int)$assessment['seconds'],
            'threshold_seconds'=>CanonicalAttendanceRule::THRESHOLD_SECONDS,
            'rule_version'=>(string)($case->rule_version??CanonicalAttendanceRule::RULE_VERSION),
            'participants'=>(int)$assessment['participants'],
            'segments'=>$assessment['segments'],'excluded'=>$assessment['excluded'],
            'anomalies'=>$anomalies,'term_closed'=>$termClosed,
        );
    }

    /** Frozen v2 assessment: verified Teacher ∩ Student overlap with one hour of grace either side. */
    private function assessLegacyAndDecide(object $case,?object $lesson):array{
        $lesson??=$this->lessons->lesson((int)$case->lesson_id,true);
        $evidence=$this->repository->evidenceForCase((int)$case->id,true);
        // The frozen legacy scoped rule owns overlap_below_threshold, participation and
        // provider_conference_unverified classifications across verified provider scopes.
        $corroboratedLegacyScopes=$this->legacyScopeVerifier()->corroboratedScopes($case,$evidence);
        $assessment=CanonicalAttendanceRule::legacyScopedAssessment($evidence,(string)$case->occurrence_start_utc,(string)$case->occurrence_end_utc,(int)$case->teacher_id,(int)$case->student_id,$corroboratedLegacyScopes);
        $anomalies=(array)$assessment['anomalies'];
        $now=gmdate('Y-m-d H:i:s');
        $lessonState=(string)($lesson->lifecycle_state??'');
        $termClosed=$this->isAfterTermClosure((int)$case->term_id);
        $effective=(new CanonicalLessonDeliveryGuard())->effective((int)$case->lesson_id);
        if($lessonState==='cancelled')$anomalies[]='lesson_cancelled';
        if($effective&&(string)$effective->outcome_code!=='delivered')$anomalies[]='canonical_outcome_exists';
        if($termClosed)$anomalies[]='late_evidence';
        $eligible=$assessment['eligible']&&!$anomalies&&$lessonState!=='cancelled'&&!$termClosed
            &&(!$effective||(string)$effective->outcome_code==='delivered');
        $anomalies=array_values(array_unique($anomalies));
        $stateAfter=$eligible?'settlement_pending':'ready_for_review';
        $assessmentBasis='scoped_'.($eligible?'automatically_eligible':'review');
        $legacyCorroborationMarker=CanonicalAttendanceRule::legacyCorroborationMarker($evidence,$corroboratedLegacyScopes);
        if($legacyCorroborationMarker!==null)$assessmentBasis.='_l'.$legacyCorroborationMarker;
        $decisionId=$this->recordDecision($case,'assessment',$stateAfter,$assessment['seconds'],$assessmentBasis,array(),$now,$this->actor());
        if(!$eligible){
            foreach($anomalies as$code)$this->openAnomaly($case,$code,$now,$this->actor(),$decisionId);
            $decisionId=$this->recordDecision($case,'anomaly_opened','ready_for_review',$assessment['seconds'],'scoped_review',$anomalies,$now,$this->actor());
        }
        return array(
            'eligible'=>(bool)$eligible,'state'=>$stateAfter,'decision_id'=>$decisionId,
            'qualifying_overlap_seconds'=>(int)$assessment['seconds'],
            'threshold_seconds'=>CanonicalAttendanceRule::THRESHOLD_SECONDS,
            'rule_version'=>(string)($case->rule_version??CanonicalAttendanceRule::RULE_VERSION),
            'participants'=>0,
            'segments'=>$assessment['segments'],'excluded'=>$assessment['excluded'],
            'anomalies'=>$anomalies,'term_closed'=>$termClosed,
        );
    }

    /**
     * Explicit authorized settlement handoff for one durable settlement_pending case.
     *
     * The provider actor intentionally cannot complete a Lesson. A caller that holds both downstream
     * settlement capabilities (the dedicated settlement principal or an administrator) may converge
     * the already-admitted case without producing new evidence or a second canonical outcome.
     *
     * @return array{case_id:int,state:string,converged:bool,already_settled:bool,settlement:?array,decision_id:?int}
     */
    public function settlePending(int $caseId):array{
        if(!$this->canSettleDirectly())throw new \RuntimeException('Unauthorized');
        $case=$this->repository->caseById($caseId);
        if(!$case)throw new \InvalidArgumentException('canonical_attendance_case_required');
        $state=(string)$case->state;
        if($state==='settled')return array('case_id'=>$caseId,'state'=>'settled','converged'=>false,'already_settled'=>true,'settlement'=>null,'decision_id'=>null);
        if($state!=='settlement_pending')throw new \InvalidArgumentException('attendance_settlement_not_pending');
        if(EmergencySuspensionService::occurrenceSuspended((int)($case->teacher_id??0),(string)($case->occurrence_start_utc??''),(string)($case->occurrence_end_utc??''))){
            return array('case_id'=>$caseId,'state'=>$state,'converged'=>false,'already_settled'=>false,'settlement'=>null,'decision_id'=>null,'requires_review'=>true,'suspended'=>true);
        }
        $adminIntent=$this->isAdministrativeSettlementPending($caseId);
        $attemptedPinId=$adminIntent?$this->administrativePendingPinId($caseId):0;
        $automaticDecisionId=$adminIntent?0:(int)($case->latest_decision_id??0);
        if(!$adminIntent&&!$this->automaticPendingEligible($case)){
            $assessment=$this->reconcilePendingCaseAssessment($caseId,$automaticDecisionId);
            if((string)($assessment['state']??'')!=='settlement_pending'||!empty($assessment['requires_review'])){
                return array('case_id'=>$caseId,'state'=>(string)($assessment['state']??'ready_for_review'),'converged'=>false,'already_settled'=>false,'settlement'=>null,'decision_id'=>$assessment['decision_id']??null,'requires_review'=>true);
            }
            if((int)($assessment['decision_id']??0)>0)$automaticDecisionId=(int)$assessment['decision_id'];
        }
        try{
            $settlement=$this->settlement->settleDelivered($caseId,$adminIntent,$attemptedPinId>0?$attemptedPinId:null,$adminIntent?null:$automaticDecisionId);
            $decisionId=$this->recordSettlementResult($caseId,(int)$settlement['outcome_id'],$attemptedPinId,$adminIntent?0:$automaticDecisionId);
        }catch(\InvalidArgumentException $error){
            if($error instanceof CanonicalAttendanceSettlementPredecessorConflictException){
                $freshCase=$this->repository->caseById($caseId);
                return array('case_id'=>$caseId,'state'=>(string)($freshCase->state??$state),'converged'=>false,'already_settled'=>false,'settlement'=>null,'decision_id'=>null,'requires_review'=>true);
            }
            $message=$error->getMessage();
            if($message==='lesson_suspended_under_bcp_001'){
                return array('case_id'=>$caseId,'state'=>$state,'converged'=>false,'already_settled'=>false,'settlement'=>null,'decision_id'=>null,'requires_review'=>true,'suspended'=>true);
            }
            $refused=in_array($message,array('attendance_settlement_review_required','lesson_delivery_review_required'),true)
                ||($adminIntent&&$message==='attendance_settlement_not_pending');
            if($refused){
                if($adminIntent||$this->isAdministrativeSettlementPending($caseId)){
                    $freshCase=$this->repository->caseById($caseId);
                    $freshState=(string)($freshCase->state??$state);
                    if($message==='attendance_settlement_not_pending'&&$freshState==='settled'&&$attemptedPinId>0){
                        $converged=$this->settledPinConvergenceResult($caseId,$attemptedPinId);
                        if($converged!==null)return $converged;
                    }
                    // A pinned administrative intent whose exact outcome was superseded (or an
                    // unprovable legacy intent) refuses without mutating the newer disposition.
                    return array('case_id'=>$caseId,'state'=>$freshState,'converged'=>false,'already_settled'=>false,'settlement'=>null,'decision_id'=>null,'requires_review'=>true);
                }
                $assessment=$this->reconcilePendingCaseAssessment($caseId,$automaticDecisionId);
                return array('case_id'=>$caseId,'state'=>(string)($assessment['state']??'ready_for_review'),'converged'=>false,'already_settled'=>false,'settlement'=>null,'decision_id'=>$assessment['decision_id']??null,'requires_review'=>true);
            }
            throw $error;
        }
        return array('case_id'=>$caseId,'state'=>'settled','converged'=>true,'already_settled'=>false,'settlement'=>$settlement,'decision_id'=>$decisionId);
    }

    /**
     * Bounded recovery pass for stale settlement_pending cases on the current applicable schedule.
     * The caller must already hold the settlement authority (normally the dedicated system actor).
     *
     * @return array{examined:int,settled:int,skipped:int,failed:int}
     */
    public function reconcilePendingSettlements(int $limit=25):array{
        if(!$this->canSettleDirectly())throw new \RuntimeException('Unauthorized');
        $limit=max(1,min(100,$limit));
        $result=array('examined'=>0,'settled'=>0,'skipped'=>0,'failed'=>0);
        foreach($this->repository->pendingSettlementCases($limit) as$case){
            $result['examined']++;
            try{
                $one=$this->settlePending((int)$case->id);
                if(!empty($one['already_settled'])||!empty($one['requires_review']))$result['skipped']++;else $result['settled']++;
            }catch(\Throwable$error){
                if($error->getMessage()==='lesson_suspended_under_bcp_001'){$result['skipped']++;continue;}
                $fresh=$this->repository->caseById((int)$case->id);
                if($fresh&&(string)$fresh->state==='settled'){$result['skipped']++;continue;}
                $result['failed']++;
                if(function_exists('do_action'))do_action('dzn_canonical_attendance_settlement_recovery_failed',(int)$case->id,get_class($error),(string)$error->getMessage());
            }
        }
        return $result;
    }

    /** Attempted durable administrative settlement pin id, or 0 when none is pinned. */
    private function administrativePendingPinId(int $caseId):int{
        $latest=$this->repository->latestDecision($caseId);
        if(!$latest
            ||(string)$latest->decision_kind!=='settlement_requested'
            ||(string)$latest->state_after!=='settlement_pending'
            ||(string)($latest->decision_basis??'')!=='administrative_settle_delivered'
            ||(int)($latest->result_outcome_id??0)<1)return 0;
        return (int)$latest->id;
    }

    /** Return convergence only when the winning decision immediately follows the attempted pin and the outcome remains effective. */
    private function settledPinConvergenceResult(int $caseId,int $attemptedPinId):?array{
        if($attemptedPinId<1)return null;
        $case=$this->repository->caseById($caseId);
        if(!$case||(string)$case->state!=='settled')return null;
        $latest=$case->latest_decision_id===null?null:$this->repository->decision((int)$case->latest_decision_id);
        if(!$latest||(string)$latest->state_after!=='settled')return null;
        $outcomeId=(int)($latest->result_outcome_id??0);
        if($outcomeId<1)return null;
        $kind=(string)$latest->decision_kind;
        if($kind==='admin_adjudication'){
            if((string)($latest->decision_basis??'')!=='administrative_settle_delivered')return null;
        }elseif($kind!=='settlement_completed')return null;
        $pin=$this->repository->decision($attemptedPinId);
        if(!$pin||(int)$pin->case_id!==$caseId
            ||(string)$pin->decision_kind!=='settlement_requested'
            ||(string)$pin->state_after!=='settlement_pending'
            ||(string)($pin->decision_basis??'')!=='administrative_settle_delivered'
            ||(int)($pin->result_outcome_id??0)!==$outcomeId
            ||(int)$latest->decision_sequence!==(int)$pin->decision_sequence+1)return null;
        try{
            (new CanonicalLessonDeliveryService())->assertEffectiveDeliveredOutcome((int)$case->lesson_id,$outcomeId);
        }catch(\InvalidArgumentException $error){
            return null;
        }
        return array('case_id'=>$caseId,'state'=>'settled','converged'=>false,'already_settled'=>true,'settlement'=>null,'decision_id'=>(int)$latest->id);
    }

    /**
     * True when the pending settlement came from an explicit administrator adjudication intent.
     * Any pending administrative disposition blocks automatic recovery; pinned settle-delivered
     * intents may converge only their exact recorded outcome.
     */
    private function isAdministrativeSettlementPending(int $caseId):bool{
        $latest=$this->repository->latestDecision($caseId);
        if($latest===null||(string)($latest->state_after??'')!=='settlement_pending')return false;
        $kind=(string)($latest->decision_kind??'');
        if($kind==='admin_adjudication')return true;
        return $kind==='settlement_requested'
            &&in_array((string)($latest->decision_basis??''),array('administrative_settle_delivered','administrative_review_required','administrative_teacher_non_delivery'),true);
    }

    /**
     * Recheck automatic eligibility under the frozen rule's verified provider scope before recovery.
     * An already-recorded delivered outcome may converge completion without creating or undoing truth.
     */
    private function automaticPendingEligible(object $case):bool{
        $effective=(new CanonicalLessonDeliveryGuard())->effective((int)$case->lesson_id);
        if($effective!==null&&(string)$effective->outcome_code==='delivered')return true;
        $lesson=$this->lessons->lesson((int)$case->lesson_id);
        if(!$lesson||(string)($lesson->lifecycle_state??'')==='cancelled')return false;
        if($this->isAfterTermClosure((int)$case->term_id))return false;
        $evidence=$this->repository->evidenceForCase((int)$case->id);
        $corroboratedLegacyScopes=$this->legacyScopeVerifier()->corroboratedScopes($case,$evidence);
        $eligibility=CanonicalAttendanceRule::automaticEligibility($case,$evidence,$corroboratedLegacyScopes);
        return !empty($eligibility['eligible'])&&empty($eligibility['anomalies']);
    }

    /**
     * Record a fresh scoped assessment for a pending case whose evidence no longer proves automatic
     * eligibility, moving it to administrator review instead of settling on stale pooled evidence.
     */
    private function reconcilePendingCaseAssessment(int $caseId,?int $expectedDecisionId=null):array{
        $this->repository->begin();
        try{
            $fresh=$this->hydrateDurableCase($caseId,'settle_pending');
            if((string)$fresh->state!=='settlement_pending'){
                $this->repository->commit();
                return array('state'=>(string)$fresh->state,'eligible'=>false,'decision_id'=>null,'anomalies'=>array());
            }
            $latest=$this->repository->latestDecision($caseId,true);
            $latestId=$latest? (int)$latest->id:0;
            $kind=$latest? (string)($latest->decision_kind??''):'';
            $after=$latest? (string)($latest->state_after??''):'';
            $basis=$latest? (string)($latest->decision_basis??''):'';
            $adminPending=in_array($kind,array('admin_adjudication','settlement_requested'),true)
                &&$after==='settlement_pending'
                &&str_starts_with($basis,'administrative_');
            $expectedMismatch=$expectedDecisionId!==null&&$latestId!==(int)$expectedDecisionId;
            $nonAutomaticKind=!in_array($kind,array('assessment','anomaly_opened','late_evidence_review'),true);
            if($adminPending||$expectedMismatch||$nonAutomaticKind){
                // Recheck under the locked case/decision: an administrative pin or newer decision
                // displaced the automatic assessment, so fallback reassessment must not append
                // another assessment and overwrite that authority.
                $this->repository->commit();
                return array('state'=>'settlement_pending','eligible'=>false,'decision_id'=>null,'anomalies'=>array(),'requires_review'=>true,'superseded'=>true);
            }
            $lesson=$this->lessons->lesson((int)$fresh->lesson_id,true);
            $assessment=$this->assessAndDecide($fresh,$lesson);
            $this->repository->commit();
            return $assessment;
        }catch(\Throwable$error){
            $this->repository->rollback();
            throw $error;
        }
    }

    /** Only downstream settlement authorities may write Phase-O truth or complete a Lesson. */
    private function canSettleDirectly():bool{
        return current_user_can('dzn_manage_canonical_lesson_delivery')&&current_user_can('dzn_manage_canonical_lessons');
    }

    /** Run settlement outside the Phase-P transaction and durably record the converged result. */
    private function maybeSettle(object $case,array $assessment):?array{
        if(empty($assessment['eligible']))return null;
        if(!$this->canSettleDirectly())return null;
        $assessmentDecisionId=(int)($assessment['decision_id']??0);
        try{
            $settlement=$this->settlement->settleDelivered((int)$case->id,false,null,$assessmentDecisionId);
            $decisionId=$this->recordSettlementResult((int)$case->id,(int)$settlement['outcome_id'],0,$assessmentDecisionId);
        }catch(\InvalidArgumentException $error){
            if($error instanceof CanonicalAttendanceSettlementPredecessorConflictException)return null;
            if($error->getMessage()==='lesson_suspended_under_bcp_001')return null;
            if(in_array($error->getMessage(),array('attendance_settlement_review_required','lesson_delivery_review_required'),true)){
                $this->reconcilePendingCaseAssessment((int)$case->id,$assessmentDecisionId>0?$assessmentDecisionId:null);
                return null;
            }
            throw $error;
        }
        return array_merge($settlement,array('decision_id'=>$decisionId));
    }

    /**
     * P-5: an exact replay of the original ingest command resumes forward settlement when the durable
     * case state says settlement is still pending, so an interrupted ordinary settlement converges
     * without manual reassessment and without duplicating canonical authority. A caller without
     * settlement authority leaves the case pending for the explicit authorized handoff.
     */
    private function convergeSettlement(int $caseId,array $result):array{
        $fresh=$this->repository->caseById($caseId);
        if(!$fresh)throw new \InvalidArgumentException('canonical_attendance_case_required');
        if((string)$fresh->state!=='settlement_pending')return array_merge($result,array('state'=>(string)$fresh->state));
        if(EmergencySuspensionService::occurrenceSuspended((int)($fresh->teacher_id??0),(string)($fresh->occurrence_start_utc??''),(string)($fresh->occurrence_end_utc??''))){
            return array_merge($result,array('settlement'=>null,'state'=>'settlement_pending','settlement_pending'=>true,'requires_review'=>true,'suspended'=>true));
        }
        if(!$this->canSettleDirectly())return array_merge($result,array('settlement'=>null,'state'=>'settlement_pending','settlement_pending'=>true));
        $adminIntent=$this->isAdministrativeSettlementPending($caseId);
        $attemptedPinId=$adminIntent?$this->administrativePendingPinId($caseId):0;
        $automaticDecisionId=$adminIntent?0:(int)($fresh->latest_decision_id??0);
        if(!$adminIntent&&!$this->automaticPendingEligible($fresh)){
            $assessment=$this->reconcilePendingCaseAssessment($caseId,$automaticDecisionId);
            if((string)($assessment['state']??'')!=='settlement_pending'||!empty($assessment['requires_review'])){
                return array_merge($result,array('settlement'=>null,'decision_id'=>$assessment['decision_id']??null,'state'=>(string)($assessment['state']??'ready_for_review'),'converged'=>false,'requires_review'=>true));
            }
            if((int)($assessment['decision_id']??0)>0)$automaticDecisionId=(int)$assessment['decision_id'];
        }
        try{
            $settlement=$this->settlement->settleDelivered($caseId,$adminIntent,$attemptedPinId>0?$attemptedPinId:null,$adminIntent?null:$automaticDecisionId);
            $decisionId=$this->recordSettlementResult($caseId,(int)$settlement['outcome_id'],$attemptedPinId,$adminIntent?0:$automaticDecisionId);
        }catch(\InvalidArgumentException $error){
            if($error instanceof CanonicalAttendanceSettlementPredecessorConflictException){
                $freshCase=$this->repository->caseById($caseId);
                return array_merge($result,array('settlement'=>null,'decision_id'=>null,'state'=>(string)($freshCase->state??$fresh->state),'converged'=>false,'requires_review'=>true));
            }
            $message=$error->getMessage();
            if($message==='lesson_suspended_under_bcp_001'){
                return array_merge($result,array('settlement'=>null,'state'=>'settlement_pending','settlement_pending'=>true,'converged'=>false,'requires_review'=>true,'suspended'=>true));
            }
            $refused=in_array($message,array('attendance_settlement_review_required','lesson_delivery_review_required'),true)
                ||($adminIntent&&$message==='attendance_settlement_not_pending');
            if($refused){
                if($adminIntent||$this->isAdministrativeSettlementPending($caseId)){
                    $freshCase=$this->repository->caseById($caseId);
                    $freshState=(string)($freshCase->state??$fresh->state);
                    if($message==='attendance_settlement_not_pending'&&$freshState==='settled'&&$attemptedPinId>0){
                        $converged=$this->settledPinConvergenceResult($caseId,$attemptedPinId);
                        if($converged!==null)return array_merge($result,$converged);
                    }
                    return array_merge($result,array('settlement'=>null,'decision_id'=>null,'state'=>$freshState,'converged'=>false,'requires_review'=>true));
                }
                $assessment=$this->reconcilePendingCaseAssessment($caseId,$automaticDecisionId);
                return array_merge($result,array('settlement'=>null,'decision_id'=>$assessment['decision_id']??null,'state'=>(string)($assessment['state']??'ready_for_review'),'converged'=>false,'requires_review'=>true));
            }
            throw $error;
        }
        return array_merge($result,array('settlement'=>$settlement,'decision_id'=>$decisionId,'state'=>'settled','converged'=>true));
    }

    /**
     * Record the final settlement decision exactly once per case, bound to the exact attempted
     * authority (administrative pin id or automatic assessment decision id), and return the
     * recorded/validated winning decision. Zero is an explicit automatic authority, never wildcard.
     */
    private function recordSettlementResult(int $caseId,int $outcomeId,int $expectedPinDecisionId=0,int $expectedAutomaticDecisionId=0):int{
        $case=$this->repository->caseById($caseId);
        if(!$case)throw new \InvalidArgumentException('canonical_attendance_case_required');
        if($outcomeId<1)throw new \InvalidArgumentException('attendance_settlement_review_required');
        if($expectedPinDecisionId<0||$expectedAutomaticDecisionId<0)throw new \InvalidArgumentException('attendance_settlement_review_required');
        if($expectedPinDecisionId>0&&$expectedAutomaticDecisionId>0)throw new \InvalidArgumentException('attendance_settlement_review_required');
        do_action('dzn_phase_2a2p_before_settlement_acknowledgement',$caseId,$outcomeId);
        // Verify the exact delivered outcome and append the Phase-P settlement decision/command in
        // one transaction while the canonical delivery aggregate lock remains held. Lock order is
        // the established authority order shared with provider intake: identity root -> Enrolment
        // -> Term -> Lesson -> schedule versions -> attendance case. The case row is locked only
        // after the delivery aggregate, never before it, so concurrent provider intake and
        // acknowledgement cannot deadlock, while a correction or successor outcome still cannot
        // commit between delivery verification and acknowledgement.
        return (new CanonicalLessonDeliveryService())->withEffectiveDeliveredOutcome(
            (int)$case->lesson_id,
            $outcomeId,
            function() use($caseId,$outcomeId,$expectedPinDecisionId,$expectedAutomaticDecisionId):int{
                $fresh=$this->repository->caseById($caseId,true);
                if(!$fresh)throw new \InvalidArgumentException('canonical_attendance_case_required');
                return $this->recordSettlementResultWithinTransaction($caseId,$outcomeId,$fresh,$expectedPinDecisionId,$expectedAutomaticDecisionId);
            }
        );
    }

    /** Caller-owned transaction body for the final settlement decision and command. */
    private function recordSettlementResultWithinTransaction(int $caseId,int $outcomeId,object $fresh,int $expectedPinDecisionId=0,int $expectedAutomaticDecisionId=0):int{
        $overlap=(int)$this->repository->maxAssessmentOverlap($caseId);
        $digest=CanonicalAttendanceIdempotency::key('attendance-settlement-record-'.$fresh->uid);
        $existing=$this->repository->command($digest);
        $state=(string)$fresh->state;
        $latest=$this->repository->latestDecision($caseId,true);
        // An earlier settlement command is only reusable/reportable after this caller's exact
        // attempted authority is validated against the locked current disposition or winner.
        if($state==='settlement_pending'){
            $latestOk=false;
            if($expectedPinDecisionId>0){
                if($latest!==null){
                    $kind=(string)($latest->decision_kind??'');
                    $after=(string)($latest->state_after??'');
                    $basis=(string)($latest->decision_basis??'');
                    // Exact pinned administrative convergence only; never acknowledge a different
                    // pin, newer administrative intent or an automatic assessment.
                    $latestOk=$kind==='settlement_requested'
                        &&$after==='settlement_pending'
                        &&$basis==='administrative_settle_delivered'
                        &&(int)($latest->result_outcome_id??0)===$outcomeId
                        &&(int)$latest->id===$expectedPinDecisionId;
                }
            }elseif($latest===null){
                // Only an explicit no-decision legacy automatic attempt (attempted id 0) may bind
                // to an empty pending authority; any newer decision must match its exact id below.
                $latestOk=$expectedAutomaticDecisionId===0;
            }else{
                $kind=(string)($latest->decision_kind??'');
                $after=(string)($latest->state_after??'');
                // Bind to the exact attempted automatic assessment/anomaly decision; a newer
                // administrative pin/intent or newer assessment can never be adopted as wildcard.
                $latestOk=$expectedAutomaticDecisionId>0
                    &&(int)$latest->id===$expectedAutomaticDecisionId
                    &&in_array($kind,array('assessment','anomaly_opened','late_evidence_review'),true)
                    &&in_array($after,array('settlement_pending','ready_for_review','open'),true);
            }
            if(!$latestOk)throw new \InvalidArgumentException('attendance_settlement_review_required');
        }elseif($state==='settled'){
            if($expectedPinDecisionId>0){
                // A pinned caller may only converge the exact winning decision immediately following
                // its attempted pin; return that recorded result without appending another ack.
                $pin=$this->repository->decision($expectedPinDecisionId,true);
                $winner=($pin&&(int)$pin->case_id===$caseId&&$latest&&(int)$latest->case_id===$caseId
                    &&(int)$latest->decision_sequence===(int)$pin->decision_sequence+1
                    &&(int)($latest->result_outcome_id??0)===$outcomeId
                    &&(string)($latest->state_after??'')==='settled'
                    &&((string)($latest->decision_kind??'')==='admin_adjudication'
                        ?(string)($latest->decision_basis??'')==='administrative_settle_delivered'
                        :(string)($latest->decision_kind??'')==='settlement_completed')
                    &&(string)($pin->decision_kind??'')==='settlement_requested'
                    &&(string)($pin->state_after??'')==='settlement_pending'
                    &&(string)($pin->decision_basis??'')==='administrative_settle_delivered'
                    &&(int)($pin->result_outcome_id??0)===$outcomeId);
                if(!$winner)throw new \InvalidArgumentException('attendance_settlement_review_required');
                return (int)$latest->id;
            }
            if($expectedAutomaticDecisionId<=0)throw new \InvalidArgumentException('attendance_settlement_review_required');
            // Automatic convergence is binding only to the immediate settlement_completed winner
            // recorded for this exact attempted automatic decision and outcome.
            $attempt=$this->repository->decision($expectedAutomaticDecisionId,true);
            $winner=($attempt&&(int)$attempt->case_id===$caseId
                &&in_array((string)($attempt->decision_kind??''),array('assessment','anomaly_opened','late_evidence_review'),true)
                &&$latest&&(int)$latest->case_id===$caseId
                &&(int)$latest->decision_sequence===(int)$attempt->decision_sequence+1
                &&(string)($latest->decision_kind??'')==='settlement_completed'
                &&(string)($latest->state_after??'')==='settled'
                &&(string)($latest->decision_basis??'')==='accepted'
                &&(int)($latest->result_outcome_id??0)===$outcomeId);
            if(!$winner)throw new \InvalidArgumentException('attendance_settlement_review_required');
            return (int)$latest->id;
        }else{
            throw new \InvalidArgumentException('attendance_settlement_review_required');
        }
        $now=gmdate('Y-m-d H:i:s');
        $decisionId=$this->recordDecision($fresh,'settlement_completed','settled',$overlap,'accepted',array(),$now,$this->actor(),$outcomeId);
        if($existing)return $decisionId;
        do_action('dzn_phase_2a2p_after_settlement_result',$caseId,$decisionId);
        $this->insertCommand($digest,CanonicalAttendanceIdempotency::payload(array('case_id'=>$caseId,'outcome_id'=>$outcomeId)),'settlement_completed',array('case_id'=>$caseId),$fresh,null,'settled',$decisionId,$now,$this->actor());
        return $decisionId;
    }

    private function recordDecision(object $case,string $kind,string $stateAfter,?int $overlap,?string $basis,array $anomalies,string $now,int $actor,?int $outcomeId=null):int{
        $sequence=$this->repository->maxDecisionSequence((int)$case->id)+1;
        $ruleVersion=(string)($case->rule_version??CanonicalAttendanceRule::RULE_VERSION);
        $limits=CanonicalAttendanceRule::policy($ruleVersion)??CanonicalAttendanceRule::policy(CanonicalAttendanceRule::RULE_VERSION);
        $id=$this->repository->insertDecision(array(
            'uid'=>Identifier::uid(),'case_id'=>(int)$case->id,'decision_sequence'=>$sequence,
            'decision_kind'=>$kind,'state_after'=>$stateAfter,'rule_version'=>$ruleVersion,
            'threshold_seconds'=>(int)$limits['threshold_seconds'],'qualifying_overlap_seconds'=>$overlap,
            'decision_basis'=>$basis,'result_outcome_id'=>$outcomeId,
            'created_at'=>$now,'created_by'=>$actor,
        ));
        do_action('dzn_phase_2a2p_after_decision_insert',(int)$case->id,$id);
        foreach($anomalies as$code)$this->openAnomaly($case,$code,$now,$actor,$id);
        $this->repository->updateCaseState((int)$case->id,(int)$case->case_version,$stateAfter,$id,$now,$actor);
        $case->case_version=(int)$case->case_version+1;
        $case->state=$stateAfter;
        return $id;
    }

    private function openAnomaly(object $case,string $code,string $now,int $actor,?int $decisionId=null):int{
        return $this->repository->insertAnomaly(array(
            'uid'=>Identifier::uid(),'case_id'=>(int)$case->id,'code'=>$code,'decision_id'=>$decisionId,
            'raised_at'=>$now,'raised_by'=>$actor,
        ));
    }

    private function insertEvidence(object $case,object $lesson,array $intent,string $now,int $actor):int{
        $id=$this->repository->insertEvidence($this->evidenceBase($case,$lesson,$intent,$now,$actor));
        do_action('dzn_phase_2a2p_after_evidence_insert',(int)$case->id,$id);
        return $id;
    }

    private function evidenceBase(object $case,object $lesson,array $intent,string $now,int $actor):array{
        return array(
            'uid'=>Identifier::uid(),'case_id'=>(int)$case->id,'lesson_id'=>(int)$case->lesson_id,
            'schedule_version_id'=>(int)$case->schedule_version_id,
            'source_kind'=>$intent['source_kind'],'evidence_kind'=>$intent['evidence_kind'],
            'provider_code'=>$intent['provider_code'],'provider_account_digest'=>$intent['provider_account_digest'],
            'provider_session_digest'=>$intent['provider_session_digest'],'provider_event_key_digest'=>$intent['provider_event_key_digest'],
            'provider_payload_digest'=>$intent['provider_payload_digest'],
            'participant_role'=>$intent['participant_role'],'participant_identity_state'=>$intent['participant_identity_state'],
            'resolved_student_id'=>$intent['resolved_student_id'],'resolved_teacher_id'=>$intent['resolved_teacher_id'],
            'verification_state'=>$intent['verification_state'],
            'join_at_utc'=>$intent['join_at_utc'],'leave_at_utc'=>$intent['leave_at_utc'],
            'observed_at'=>$intent['observed_at'],'received_at'=>$now,
            'provenance_digest'=>$intent['provenance_digest'],'reason_code'=>$intent['reason_code'],
            'evidence_reference_digest'=>$intent['evidence_reference_digest'],
            'attribution'=>$intent['attribution']??null,
            'created_at'=>$now,'created_by'=>$actor,
        );
    }

    /**
     * Parse the immutable caller intent. No participant identity or verification state is accepted
     * from the caller: both are derived from the durable identity registry after the occurrence is
     * locked, so a caller can never assert its own resolution or verification.
     */
    private function providerIntent(array $input):array{
        $providerCode=(string)($input['provider_code']??'');
        if(!in_array($providerCode,self::PROVIDER_CODES,true))throw new \InvalidArgumentException('Controlled provider code required');
        $role=(string)($input['participant_role']??'');
        if(!in_array($role,CanonicalAttendanceValidator::PARTICIPANT_ROLES,true))throw new \InvalidArgumentException('Controlled participant role required');
        $account=trim((string)($input['provider_account_key']??''));
        if($account==='')throw new \InvalidArgumentException('Provider account identity required');
        $observed=(string)($input['observed_at']??'');
        if(!CanonicalAttendanceValidator::utc($observed)||$observed>gmdate('Y-m-d H:i:s'))throw new \InvalidArgumentException('Valid past-or-present UTC observed time required');
        $join=$input['join_at_utc']??null;$leave=$input['leave_at_utc']??null;
        if($join!==null&&!CanonicalAttendanceValidator::utc($join))throw new \InvalidArgumentException('Valid UTC join instant required');
        if($leave!==null&&!CanonicalAttendanceValidator::utc($leave))throw new \InvalidArgumentException('Valid UTC leave instant required');
        // The verified provider scope is distinct from per-event provenance. Meet carries the
        // authorized conference record reference; LiveKit carries a verified room-instance scope.
        // Automatic scope is accepted only when a trusted integration authority explicitly attests
        // that it verified the conference/room and applied organizer exclusion; generic provider-event
        // deliveries are admitted for administrator review only. A missing, unverified or malformed
        // scope never falls back to the per-event key or an arbitrary provenance digest.
        $provenanceReference=trim((string)($input['provenance_reference']??''));
        $scopeReference=trim((string)($input['provider_scope_key']??''));
        $scopeVerified=($input['provider_scope_verified']??false)===true;
        if(!$scopeVerified){
            $scopeReference='';
        }elseif($providerCode==='google_meet'){
            if($scopeReference===''&&preg_match('/^google-meet-conference:.+$/D',$provenanceReference))$scopeReference=$provenanceReference;
            if(preg_match('/^google-meet-conference:.+$/D',$scopeReference)!==1)$scopeReference='';
        }elseif($providerCode==='livekit'){
            if(preg_match('/^livekit-room-instance:.+:[a-f0-9]{64}$/D',$scopeReference)!==1)$scopeReference='';
        }
        $legacySessionDigest=$this->optionalDigest($input,'provider_session_key');
        $scopeDigest=$scopeReference!==''?CanonicalAttendanceIdempotency::providerScope($providerCode,$scopeReference):null;
        $sessionDigest=$scopeDigest;
        $rawEventKey=trim((string)($input['provider_event_key']??''));
        $legacyProvenanceDigest=($provenanceReference===''&&$rawEventKey!=='')?CanonicalAttendanceIdempotency::evidence($rawEventKey):null;
        return array(
            'source_kind'=>'provider','evidence_kind'=>'provider_interval',
            'provider_code'=>$providerCode,
            'provider_account_digest'=>CanonicalAttendanceIdempotency::evidence($account),
            'provider_session_digest'=>$sessionDigest,
            'provider_event_key_digest'=>CanonicalAttendanceIdempotency::providerEventKey($rawEventKey),
            'provider_payload_digest'=>CanonicalAttendanceIdempotency::providerPayload((string)($input['provider_payload_key']??'')),
            'participant_role'=>$role,
            'participant_identity_state'=>'unknown','resolved_student_id'=>null,'resolved_teacher_id'=>null,
            'verification_state'=>'unverified','identity_reason'=>'provider_identity_unmapped',
            'join_at_utc'=>$join,'leave_at_utc'=>$leave,'observed_at'=>$observed,
            'provenance_digest'=>$provenanceReference!==''?CanonicalAttendanceIdempotency::evidence($provenanceReference):null,
            'legacy_provenance_digest'=>$legacyProvenanceDigest,
            'legacy_session_digest'=>$legacySessionDigest,
            'reason_code'=>'provider_attendance_evidence',
            'evidence_reference_digest'=>CanonicalAttendanceIdempotency::evidence((string)($input['evidence_reference']??$input['provider_event_key']??'')),
        );
    }

    /**
     * P-1: derive the participant identity from the durable registry only.
     *
     * The caller's claim is irrelevant; the account digest decides. A verified mapping to the exact
     * expected canonical participant is the only way evidence can contribute qualifying attendance.
     */
    private function resolveIdentity(array $intent):array{
        // Presence evidence does not require a canonical identity. An unattributed participant is
        // retained with role `attendee` and never carries a resolved target.
        if((string)$intent['participant_role']==='attendee'){
            $intent['participant_identity_state']='unknown';
            $intent['verification_state']='unverified';
            $intent['identity_reason']='presence_rule_identity_not_required';
            $intent['resolved_student_id']=null;$intent['resolved_teacher_id']=null;
            return $intent;
        }
        // Registry rows are read without row locks: two occurrences that share one provider account
        // must never contend on the registry row, only on their own occurrence aggregate.
        $rows=$this->repository->mappingsForAccount((string)$intent['provider_code'],(string)$intent['provider_account_digest'],(string)$intent['participant_role'],false);
        $resolved=CanonicalAttendanceIdentityService::resolve($rows);
        $intent['identity_reason']=$resolved['reason'];
        if($resolved['state']==='resolved'){
            $intent['participant_identity_state']='resolved';
            $intent['verification_state']='verified';
            $participantId=(int)$resolved['participant_id'];
            if((string)$intent['participant_role']==='teacher')$intent['resolved_teacher_id']=$participantId;
            else $intent['resolved_student_id']=$participantId;
            return $intent;
        }
        $intent['participant_identity_state']=$resolved['state']==='ambiguous'?'ambiguous':'unknown';
        $intent['verification_state']='unverified';
        $intent['resolved_student_id']=null;$intent['resolved_teacher_id']=null;
        return $intent;
    }

    private function claimIntent(string $kind,array $input):array{
        $observed=(string)($input['observed_at']??gmdate('Y-m-d H:i:s'));
        if(!CanonicalAttendanceValidator::utc($observed))throw new \InvalidArgumentException('Valid UTC observed time required');
        $reason=Normalizer::text($input['reason_code']??'attendance_claim',64,true);
        if(!preg_match('/^[a-z0-9_]+$/D',(string)$reason))throw new \InvalidArgumentException('Controlled reason code required');
        return array(
            'source_kind'=>$kind==='delivery_claim'?'teacher':'student','evidence_kind'=>$kind,
            'provider_code'=>null,'provider_account_digest'=>null,'provider_session_digest'=>null,
            'provider_event_key_digest'=>null,'provider_payload_digest'=>null,
            // Human claims are attributed to an actor, not to a provider-resolved participant, so they
            // carry no participant identity claim of their own.
            'participant_role'=>null,'participant_identity_state'=>null,
            'resolved_student_id'=>null,'resolved_teacher_id'=>null,'verification_state'=>'unverified',
            'join_at_utc'=>null,'leave_at_utc'=>null,'observed_at'=>$observed,
            'provenance_digest'=>null,'reason_code'=>$reason,
            'evidence_reference_digest'=>CanonicalAttendanceIdempotency::evidence((string)($input['evidence_reference']??('claim-'.$kind))),
        );
    }

    /** Immutable command context: caller-supplied facts only, so an exact replay stays comparable. */
    private function evidenceFacts(object $case,array $intent):array{
        return array(
            'domain'=>'canonical_attendance_v1','operation'=>'ingest_provider_evidence',
            'case_id'=>(int)$case->id,'lesson_id'=>(int)$case->lesson_id,'schedule_version_id'=>(int)$case->schedule_version_id,
            'provider_code'=>(string)$intent['provider_code'],
            'provider_account_digest'=>(string)($intent['provider_account_digest']??''),
            'provider_event_key_digest'=>(string)($intent['provider_event_key_digest']??''),
            'provider_payload_digest'=>(string)($intent['provider_payload_digest']??''),
            'participant_role'=>(string)($intent['participant_role']??''),
            'join_at_utc'=>$intent['join_at_utc']??null,'leave_at_utc'=>$intent['leave_at_utc']??null,
            'observed_at'=>(string)($intent['observed_at']??''),
            'provenance_digest'=>(string)($intent['provenance_digest']??''),
        );
    }

    private function claimFacts(object $case,array $intent):array{
        return array('domain'=>'canonical_attendance_v1','operation'=>'submit_claim','case_id'=>(int)$case->id,'lesson_id'=>(int)$case->lesson_id,'schedule_version_id'=>(int)$case->schedule_version_id,'evidence_kind'=>$intent['evidence_kind'],'reason_code'=>$intent['reason_code'],'observed_at'=>$intent['observed_at'],'evidence_reference_digest'=>$intent['evidence_reference_digest']);
    }

    /** P-3/P-4: full immutable context equality for a replayed provider event. */
    private function sameEvidenceContext(object $existing,object $case,array $intent):bool{
        if((int)$existing->case_id!==(int)$case->id)return false;
        if((int)$existing->lesson_id!==(int)$case->lesson_id)return false;
        if((int)$existing->schedule_version_id!==(int)$case->schedule_version_id)return false;
        if((string)$existing->provider_code!==(string)$intent['provider_code'])return false;
        if((string)($existing->provider_account_digest??'')!==(string)($intent['provider_account_digest']??''))return false;
        if(!$this->sessionDigestMatches($existing,$intent))return false;
        if((string)($existing->participant_role??'')!==(string)($intent['participant_role']??''))return false;
        if(!hash_equals((string)$existing->provider_payload_digest,(string)$intent['provider_payload_digest']))return false;
        if(!$this->provenanceDigestMatches($existing,$intent))return false;
        if(!hash_equals((string)($existing->evidence_reference_digest??''),(string)($intent['evidence_reference_digest']??'')))return false;
        if((string)($existing->join_at_utc??'')!==(string)($intent['join_at_utc']??''))return false;
        $existingLeave=$existing->leave_at_utc===null?null:(string)$existing->leave_at_utc;
        $incomingLeave=$intent['leave_at_utc']===null?null:(string)$intent['leave_at_utc'];
        if($existingLeave!==$incomingLeave)return false;
        if((string)$existing->observed_at!==(string)$intent['observed_at'])return false;
        return true;
    }

    /**
     * Only the exact Meet presence-to-verified-participant transition may append role enrichment.
     *
     * The base row must be an unroled-attendee presence observation for this same occurrence and
     * provider; the incoming role must be teacher or student, resolved through the durable identity
     * registry to this occurrence's own Teacher or Student, with identical provider facts and
     * evidence reference. Every other provider or role change keeps the ordinary conflict contract.
     */
    private function isAuthorizedMeetRoleEnrichment(object $existing,object $case,array $intent):bool{
        if((string)($intent['provider_code']??'')!=='google_meet')return false;
        if((string)($existing->provider_code??'')!=='google_meet')return false;
        if((string)($existing->participant_role??'')!=='attendee')return false;
        if((string)($existing->participant_identity_state??'')!=='unknown')return false;
        if((string)($existing->verification_state??'')!=='unverified')return false;
        $role=(string)($intent['participant_role']??'');
        if(!in_array($role,array('teacher','student'),true))return false;
        if((string)($intent['participant_identity_state']??'')!=='resolved')return false;
        if((string)($intent['verification_state']??'')!=='verified')return false;
        $resolved=$role==='teacher'?(int)($intent['resolved_teacher_id']??0):(int)($intent['resolved_student_id']??0);
        $expected=$role==='teacher'?(int)($case->teacher_id??0):(int)($case->student_id??0);
        return $resolved>0&&$resolved===$expected;
    }

    /**
     * Equality of the provider-event facts excluding the locally derived participant role/identity.
     *
     * Enrichment may only append to the exact same occurrence, Lesson, schedule version, provider
     * account/session and interval. A base event presented against another occurrence or with any
     * changed provider fact remains a conflict, never a suffix by-pass.
     */
    private function sameRoleNeutralEvidenceContext(object $existing,object $case,array $intent):bool{
        if((int)$existing->case_id!==(int)$case->id)return false;
        if((int)$existing->lesson_id!==(int)$case->lesson_id)return false;
        if((int)$existing->schedule_version_id!==(int)$case->schedule_version_id)return false;
        if((string)$existing->provider_code!==(string)$intent['provider_code'])return false;
        if((string)($existing->provider_account_digest??'')!==(string)($intent['provider_account_digest']??''))return false;
        if(!$this->sessionDigestMatches($existing,$intent))return false;
        if(!hash_equals((string)$existing->provider_payload_digest,(string)$intent['provider_payload_digest']))return false;
        if(!$this->provenanceDigestMatches($existing,$intent))return false;
        if(!hash_equals((string)($existing->evidence_reference_digest??''),(string)($intent['evidence_reference_digest']??'')))return false;
        if((string)($existing->join_at_utc??'')!==(string)($intent['join_at_utc']??''))return false;
        $existingLeave=$existing->leave_at_utc===null?null:(string)$existing->leave_at_utc;
        $incomingLeave=$intent['leave_at_utc']===null?null:(string)$intent['leave_at_utc'];
        if($existingLeave!==$incomingLeave)return false;
        if((string)$existing->observed_at!==(string)$intent['observed_at'])return false;
        return true;
    }

    /**
     * Compare the stored provider scope/session digest while preserving exact pre-upgrade replay:
     * legacy Meet rows stored the participant session digest; legacy LiveKit rows had no room scope.
     */
    private function sessionDigestMatches(object $existing,array $intent):bool{
        $existingSession=trim((string)($existing->provider_session_digest??''));
        $incomingSession=trim((string)($intent['provider_session_digest']??''));
        if($existingSession===$incomingSession)return true;
        $provider=(string)($existing->provider_code??'');
        $legacySession=trim((string)($intent['legacy_session_digest']??''));
        if($provider==='google_meet'&&$existingSession!==''&&$legacySession!==''&&hash_equals($existingSession,$legacySession))return true;
        if($incomingSession===''&&$existingSession!==''&&$legacySession!==''&&hash_equals($existingSession,$legacySession))return true;
        if($provider==='livekit'&&$existingSession===''&&$incomingSession!=='')return true;
        return false;
    }

    /**
     * Compare immutable event provenance while accepting only the demonstrably historical
     * event-key fallback for an omitted-provenance retry. New events never hash their own key.
     */
    private function provenanceDigestMatches(object $existing,array $intent):bool{
        $existingDigest=trim((string)($existing->provenance_digest??''));
        $incomingDigest=trim((string)($intent['provenance_digest']??''));
        if($existingDigest===$incomingDigest)return true;
        $legacy=trim((string)($intent['legacy_provenance_digest']??''));
        return $incomingDigest===''&&$existingDigest!==''&&$legacy!==''&&hash_equals($existingDigest,$legacy);
    }

    /**
     * Exact replay payload candidates: the current payload, plus the historical event-key
     * provenance fallback only when the incoming event omitted provenance. Stored evidence and
     * commands are never rewritten by replay.
     *
     * @return array<int,string>
     */
    private function ingestReplayPayloads(object $case,array $intent):array{
        $payloads=array(CanonicalAttendanceIdempotency::payload($this->evidenceFacts($case,$intent)));
        $incoming=trim((string)($intent['provenance_digest']??''));
        $legacy=trim((string)($intent['legacy_provenance_digest']??''));
        if($incoming===''&&$legacy!==''){
            $alternate=$intent;$alternate['provenance_digest']=$legacy;
            $alternatePayload=CanonicalAttendanceIdempotency::payload($this->evidenceFacts($case,$alternate));
            if(!in_array($alternatePayload,$payloads,true))$payloads[]=$alternatePayload;
        }
        return $payloads;
    }

    private function matchingIngestReplayPayload(object $command,object $case,array $intent):?string{
        foreach($this->ingestReplayPayloads($case,$intent) as$expected)if(hash_equals((string)$command->command_payload_digest,$expected))return $expected;
        return null;
    }

    /**
     * P-4: a refused conflicting provider event must still leave durable, reviewable evidence of the
     * conflict. The original evidence row is never overwritten and no canonical truth is touched.
     */
    private function conflictKind(object $existing,object $case):string{
        if((int)$existing->lesson_id!==(int)$case->lesson_id)return 'cross_lesson';
        if((int)$existing->schedule_version_id!==(int)$case->schedule_version_id)return 'cross_schedule_version';
        if((int)$existing->case_id!==(int)$case->id)return 'cross_context';
        return 'changed_payload';
    }

    private function recordConflict(object $case,object $existing,array $intent,string $kind):void{
        global $wpdb;
        if(!in_array($kind,CanonicalAttendanceValidator::CONFLICT_KINDS,true))$kind='cross_context';
        $now=gmdate('Y-m-d H:i:s');
        try{
            $this->repository->insertConflict(array(
                'uid'=>Identifier::uid(),'case_id'=>(int)$case->id,'lesson_id'=>(int)$case->lesson_id,
                'schedule_version_id'=>(int)$case->schedule_version_id,
                'provider_code'=>(string)$intent['provider_code'],
                'provider_event_key_digest'=>(string)$intent['provider_event_key_digest'],
                'conflict_kind'=>$kind,'existing_evidence_id'=>(int)$existing->id,
                'incoming_payload_digest'=>(string)($intent['provider_payload_digest']??''),
                'incoming_reference_digest'=>(string)$intent['evidence_reference_digest'],
                'detected_at'=>$now,'created_at'=>$now,'created_by'=>$this->actor(),
            ));
        }catch(\Throwable$e){
            // The conflict receipt is not itself a reason to lose the conflict: it is retried below by
            // an anomaly, which carries the same classification without depending on the unique key.
            if($wpdb->last_error==='')throw $e;
        }
        $this->openAnomaly($case,'duplicate_event_conflict',$now,$this->actor());
    }

    private function authoriseOwnership(string $kind,object $case,bool $late):void{
        if($this->isAdministrator())return; // administrator-on-behalf is recorded in attribution
        if($late)throw new \InvalidArgumentException('late_evidence_administrator_required');
        $user=get_current_user_id();
        if($kind==='delivery_claim'){
            if(!$this->hasTeacherPrincipal((int)$case->teacher_id,$user))throw new \RuntimeException('Unauthorized');
            return;
        }
        if(!$this->hasStudentPrincipal((int)$case->student_id,$user))throw new \RuntimeException('Unauthorized');
    }

    private function hasTeacherPrincipal(int $teacherId,int $userId):bool{
        global $wpdb;
        $p=$wpdb->prefix.'dzn_';
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}teacher_principal_links WHERE teacher_id=%d AND wordpress_user_id=%d AND status='active' AND revoked_at IS NULL",$teacherId,$userId))===1;
    }

    private function hasStudentPrincipal(int $studentId,int $userId):bool{
        global $wpdb;
        $p=$wpdb->prefix.'dzn_';
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}student_principal_links WHERE student_id=%d AND wordpress_user_id=%d AND status='active' AND revoked_at IS NULL",$studentId,$userId))===1;
    }

    private function isAfterTermClosure(int $termId):bool{
        global $wpdb;
        $p=$wpdb->prefix.'dzn_';
        $state=(string)$wpdb->get_var($wpdb->prepare("SELECT lifecycle_state FROM {$p}terms WHERE id=%d",$termId));
        return !in_array($state,array('current'),true);
    }

    private function optionalDigest(array $input,string $field):?string{
        $value=$input[$field]??null;
        if($value===null||$value==='')return null;
        return CanonicalAttendanceIdempotency::evidence((string)$value);
    }

    private function insertCommand(string $digest,?string $payload,string $operation,array $facts,?object $case,?int $evidenceId,string $state,?int $decisionId,string $now,int $actor):int{
        return $this->repository->insertCommand(array(
            'uid'=>Identifier::uid(),'command_domain'=>'canonical_attendance_v1','operation'=>$operation,
            'command_key_digest'=>$digest,'command_payload_digest'=>$payload??CanonicalAttendanceIdempotency::payload($facts),
            'case_id'=>$case?(int)$case->id:null,'lesson_id'=>(int)($facts['lesson_id']??0)>0?(int)$facts['lesson_id']:null,
            'schedule_version_id'=>isset($facts['schedule_version_id'])?(int)$facts['schedule_version_id']:null,
            'subject_id'=>null,
            'expected_case_version'=>$facts['expected_case_version']??null,
            'result_evidence_id'=>$evidenceId,'result_decision_id'=>$decisionId,'result_state'=>$state,
            'created_at'=>$now,'created_by'=>$actor,
        ));
    }

    private function replayCommand(object $command,string $payload,string $operation):array{
        if(!hash_equals((string)$command->command_payload_digest,$payload))throw new IdempotencyConflictException('Idempotency conflict');
        if((string)$command->command_domain!=='canonical_attendance_v1'||(string)$command->operation!==$operation)throw new \RuntimeException('Contaminated canonical attendance command');
        return array(
            'case_id'=>$command->case_id===null?null:(int)$command->case_id,
            'operation'=>$operation,'idempotent'=>true,
            'evidence_id'=>$command->result_evidence_id===null?null:(int)$command->result_evidence_id,
            'decision_id'=>$command->result_decision_id===null?null:(int)$command->result_decision_id,
            'state'=>(string)$command->result_state,
        );
    }

    private function ingestReplay(string $digest,object $case,array $intent):?array{
        $winner=$this->repository->command($digest);
        if(!$winner)return null;
        if($this->matchingIngestReplayPayload($winner,$case,$intent)===null)throw new IdempotencyConflictException('Idempotency conflict');
        if((string)$winner->command_domain!=='canonical_attendance_v1'||(string)$winner->operation!=='ingest_provider_evidence')throw new \RuntimeException('Contaminated canonical attendance command');
        if((int)$winner->lesson_id!==(int)$case->lesson_id||$winner->schedule_version_id===null||(int)$winner->schedule_version_id!==(int)$case->schedule_version_id)throw new IdempotencyConflictException('Idempotency conflict');
        $fresh=$this->repository->caseById((int)$case->id,true);
        $converge=$fresh!==null&&(string)$fresh->state==='settlement_pending';
        return array('case_id'=>(int)$case->id,'operation'=>'ingest_provider_evidence','idempotent'=>true,'evidence_id'=>$winner->result_evidence_id===null?null:(int)$winner->result_evidence_id,'decision_id'=>$winner->result_decision_id===null?null:(int)$winner->result_decision_id,'state'=>$fresh===null?(string)$winner->result_state:(string)$fresh->state,'assessment'=>null,'settlement'=>null,'converge'=>$converge);
    }

    // ---------------------------------------------------------------------
    // Duplicate-key recovery: the expected payload and context are always compared, never assumed.
    // ---------------------------------------------------------------------

    private function replayIngestCommand(object $winner,int $lessonId,int $scheduleVersionId,array $intent):array{
        if((string)$winner->operation!=='ingest_provider_evidence'||$winner->case_id===null)throw new IdempotencyConflictException('Idempotency conflict');
        if((int)$winner->lesson_id!==$lessonId||(int)($winner->schedule_version_id??0)!==$scheduleVersionId)throw new IdempotencyConflictException('Idempotency conflict');
        $case=$this->repository->caseById((int)$winner->case_id);
        if(!$case)throw new IdempotencyConflictException('Idempotency conflict');
        $expected=CanonicalAttendanceIdempotency::payload($this->evidenceFacts($case,$intent));
        if(!hash_equals((string)$winner->command_payload_digest,$expected)){
            $alternate=$this->matchingIngestReplayPayload($winner,$case,$intent);
            if($alternate===null)throw new IdempotencyConflictException('Idempotency conflict');
            $expected=$alternate;
        }
        return $this->replayCommand($winner,$expected,'ingest_provider_evidence');
    }

    private function replayClaimCommand(object $winner,int $lessonId,int $scheduleVersionId,array $intent):array{
        if((string)$winner->operation!=='submit_claim'||$winner->case_id===null)throw new IdempotencyConflictException('Idempotency conflict');
        if((int)$winner->lesson_id!==$lessonId||(int)($winner->schedule_version_id??0)!==$scheduleVersionId)throw new IdempotencyConflictException('Idempotency conflict');
        $case=$this->repository->caseById((int)$winner->case_id);
        if(!$case)throw new IdempotencyConflictException('Idempotency conflict');
        $expected=CanonicalAttendanceIdempotency::payload($this->claimFacts($case,$intent));
        return $this->replayCommand($winner,$expected,'submit_claim');
    }

    private function replayAdjudicationCommand(object $winner,int $caseId,string $outcome,int $expected):array{
        $case=$this->repository->caseById($caseId);
        if(!$case)throw new IdempotencyConflictException('Idempotency conflict');
        $facts=array('case_id'=>$caseId,'adjudication'=>$outcome,'expected_case_version'=>$expected,'lesson_id'=>(int)$case->lesson_id);
        $payload=CanonicalAttendanceIdempotency::payload($facts);
        $this->validateAdjudicationCommand($winner,$payload,$caseId,$outcome,$expected,(int)$case->lesson_id);
        return $this->resumeAdjudicationCommand($winner,$caseId,$outcome,$expected,$facts,$payload,(string)$winner->command_key_digest,true);
    }

    private function replayReassessCommand(object $winner,int $caseId,int $expected):array{
        if((string)$winner->operation!=='reassess'||(int)($winner->case_id??0)!==$caseId)throw new IdempotencyConflictException('Idempotency conflict');
        $facts=array('case_id'=>$caseId,'operation'=>'reassess','expected_case_version'=>$expected);
        return $this->replayCommand($winner,CanonicalAttendanceIdempotency::payload($facts),'reassess');
    }

    private function requireCapability(string $capability):void{if(!current_user_can($capability))throw new \RuntimeException('Unauthorized');}
    private function isAdministrator():bool{return current_user_can(self::REVIEW_CAPABILITY);}
    private function actor(?int $anonymousActor=null):int{$id=get_current_user_id();if($id>0)return$id;if($anonymousActor===0)return 0;throw new \RuntimeException('Canonical attendance actor unavailable');}
}
