<?php
namespace Delnavazan\Platform\Core\Application\Finance;

use Delnavazan\Platform\Core\Application\Finance\Integrity\{FinancePayabilityIntegrity,FinanceReconciliationGate,FinanceSnapshotIntegrity,FinanceStatementIntegrity};
use Delnavazan\Platform\Core\Application\Finance\Statements\StatementPeriod;
use Delnavazan\Platform\Core\Infrastructure\Repository\{FinancePayabilityRepository,FinanceReconciliationRepository,FinanceSnapshotRepository,FinanceStatementRepository};
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Teacher compensation statement authority (contract §10).
 *
 * A statement is identified by Teacher + half-open period + version, its lines are immutable from the
 * moment they are written, its totals are recomputed and compared exactly, and its issuance gate is
 * fail-closed. `draft`/`issue` hold the global policy serialisation root and then the Teacher root in the
 * fixed order of §15.2, so a policy mutation and a draft are totally ordered and a draft can never
 * record a mixture of two policy states.
 */
final class TeacherStatementService {
    private const CAPABILITY='dzn_manage_finance_statements';

    public function __construct(
        private ?FinanceStatementRepository $statements=null,
        private ?FinanceSnapshotRepository $snapshots=null,
        private ?FinancePayabilityRepository $evaluations=null,
        private ?FinanceFacts $facts=null,
        private ?FinancePolicyService $policies=null,
        private ?GoldenHourPayService $goldenHour=null,
        private ?FinanceReconciliationRepository $reconciliation=null,
        private ?LessonPayabilityService $payability=null
    ){
        $this->statements??=new FinanceStatementRepository();
        $this->snapshots??=new FinanceSnapshotRepository();
        $this->evaluations??=new FinancePayabilityRepository();
        $this->facts??=new FinanceFacts();
        $this->policies??=new FinancePolicyService();
        $this->goldenHour??=new GoldenHourPayService();
        $this->reconciliation??=new FinanceReconciliationRepository();
        $this->payability??=new LessonPayabilityService($this->evaluations,$this->snapshots,$this->facts,$this->policies,$this->statements);
    }

    /**
     * The one missing-snapshot refusal for a statement command, scoped to the exact Lesson.
     *
     * A period-wide missing-snapshot failure must never be recorded as a teacher-only debt: the
     * operator Retry path needs the Lesson identity to capture the exact missing immutable snapshot,
     * and the resulting exception fingerprint must match LessonFinanceCaptureRecoveryService::recover()
     * so a successful capture clears this debt. A statement-issue refusal additionally names the
     * statement it blocked. No snapshot, rate, amount or pricing is derived or fabricated here.
     */
    public static function snapshotMissingRefusal(int $teacherId,int $lessonId,?int $statementId=null,?string $summary=null):FinanceRefusalException{
        $scope=array('teacher_id'=>$teacherId,'lesson_id'=>$lessonId);
        if($statementId!==null&&$statementId>0)$scope['statement_id']=$statementId;
        return new FinanceRefusalException('snapshot_missing_for_lesson',$summary??'A Lesson of the period has no Finance snapshot',$scope);
    }

    /**
     * §10.2 `draft`: one immutable line per Lesson, recorded totals and the timezone triple.
     *
     * `$periodBinding` is the binding the caller resolved when it constructed the period
     * (`timezone` + `timezone_policy_version`, or both null while the policy is unset). It is
     * carried, never re-resolved: a statement keeps the zone its period was constructed with even
     * after a later policy version is recorded. A caller that passes no binding is telling this
     * seam the period was constructed elsewhere without one, so the policy is read exactly once,
     * here, and then carried.
     *
     * @param array{timezone:?string,timezone_policy_version:?int}|null $periodBinding
     */
    public function draft(int $teacherId,string $periodStartUtc,string $periodEndUtc,string $rawKey,?array $periodBinding=null):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $binding=StatementPeriod::bindingOf($periodBinding)??$this->periodBinding($now);
        $payload=FinanceSupport::payload(array('teacher_id'=>$teacherId,'start'=>$periodStartUtc,'end'=>$periodEndUtc,'operation'=>'draft'));
        $command=array('command_domain'=>FinanceRule::DOMAIN,'operation'=>'draft','command_key_digest'=>$digest,'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'statement_id'=>null,'result_state'=>FinanceRule::commandSuccessState('draft'),'result_statement_id'=>null,'reason_code'=>null,'created_at'=>$now,'created_by'=>$actor);
        $lock=static fn()=>FinanceSupport::lockPolicyRootThenTeacher($teacherId,$actor);
        return FinanceSupport::runCommand($lock,'finance_statement_commands',$command,function()use($teacherId,$periodStartUtc,$periodEndUtc,$binding,$actor,$now,$digest,$payload,&$command){
            if($existing=$this->statements->command($digest))return $this->replay($existing,$payload,'draft',array('period_start'=>$periodStartUtc,'period_end'=>$periodEndUtc));
            if(!FinanceRule::periodValid($periodStartUtc,$periodEndUtc))throw new FinanceRefusalException('statement_period_too_long','A statement period is a half-open UTC range of at most '.FinanceRule::MAX_STATEMENT_PERIOD_DAYS.' days',array('teacher_id'=>$teacherId));
            $built=$this->buildDraft($teacherId,$periodStartUtc,$periodEndUtc,null,$actor,$now,$digest,$binding);
            $command['statement_id']=$built['statement_id'];$command['result_statement_id']=$built['statement_id'];
            $commandId=$this->statements->insertCommand($command);
            return $built+array('command_id'=>$commandId);
        });
    }

    /** §10.3: recompute and compare every total and the derivation digest from the stored lines. */
    public function assertTotals(int $statementId):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        return FinanceStatementIntegrity::assertTotals($statementId,$this->statements,$this->snapshots,$this->evaluations);
    }

    /** §10.5 `issue`: the fail-closed issuance gate, then the one conditional `draft → issued` move. */
    public function issue(int $statementId,string $rawKey):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $hint=$this->statements->byId($statementId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $teacherId=(int)$hint->teacher_id;
        $payload=FinanceSupport::payload(array('statement_id'=>$statementId,'operation'=>'issue'));
        $command=array('command_domain'=>FinanceRule::DOMAIN,'operation'=>'issue','command_key_digest'=>$digest,'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'statement_id'=>$statementId,'result_state'=>FinanceRule::commandSuccessState('issue'),'result_statement_id'=>$statementId,'reason_code'=>null,'created_at'=>$now,'created_by'=>$actor);
        $lock=static fn()=>FinanceSupport::lockPolicyRootThenTeacher($teacherId,$actor);
        return FinanceSupport::runCommand($lock,'finance_statement_commands',$command,function()use($statementId,$actor,$now,$payload,$digest,&$command){
            if($existing=$this->statements->command($digest))return $this->replay($existing,$payload,'issue',array('statement_id'=>$statementId));
            $statement=$this->statements->byId($statementId,true);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            $scope=array('teacher_id'=>(int)$statement->teacher_id,'statement_id'=>$statementId);
            // Gate 1–2: the statement is a draft and its recorded totals still equal a fresh derivation.
            if((string)$statement->state!=='draft')throw new FinanceRefusalException('statement_state_transition_conflict','Only a draft statement can be issued (current state: '.(string)$statement->state.')',$scope);
            FinanceStatementIntegrity::assertTotals($statementId,$this->statements,$this->snapshots,$this->evaluations);
            FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
            // Gate 3: the period has elapsed.
            if((string)$statement->period_end_utc>$now)throw new FinanceRefusalException('statement_period_not_elapsed','A statement covers an interval that has already happened',$scope);
            // Gate 8: the recorded timezone triple is fully recorded and still in force.
            $triple=FinanceStatementIntegrity::assertTimezoneTriple($statement);
            if($triple==='unset')throw new FinanceRefusalException('policy_unset_for_statement_period','The statement timezone policy was not recorded at drafting time',$scope);
            $recorded=$this->policies->versionRow('FINANCE_STATEMENT_TIMEZONE',(int)$statement->timezone_policy_version);
            if(!$recorded||(string)$recorded->policy_value!==(string)$statement->period_timezone||!in_array((string)$recorded->status,array('active','superseded'),true))throw new FinanceRefusalException('policy_unset_for_statement_period','The recorded timezone version was retracted or no longer resolves',$scope);
            // Gate 4–6: every non-archived member of the period's set is finalised, snapshotted and stated.
            $set=$this->periodLessons((int)$statement->teacher_id,(string)$statement->period_start_utc,(string)$statement->period_end_utc);
            $lines=$this->statements->lines($statementId,true);
            $stated=array();
            foreach($lines as $line)$stated[(int)$line->lesson_id]=$line;
            if((int)$statement->excluded_archived_count!==count($set['archived']))throw new FinanceRefusalException('statement_derivation_mismatch','The recorded archive exclusion count no longer matches the period',$scope);
            foreach(array_keys($set['active']) as $lessonId){
                if(!isset($stated[$lessonId]))throw self::snapshotMissingRefusal((int)$statement->teacher_id,(int)$lessonId,$statementId,'Every Lesson of the period must be stated or counted as an archive exclusion');
            }
            // Gate 6: every stored line is compared with the *current* effective snapshot and payability
            // evaluation — correction identity, disposition, basis, rate pair, currency and the exact
            // recomputed amount — so a draft a later correction, override or re-derivation has out-covered
            // is refused rather than issued with stale lines and totals (§10.5, §15.5).
            foreach($stated as $lessonId=>$line){
                $this->assertLineFresh($line,FinanceSnapshotIntegrity::effective($lessonId,$this->snapshots),FinancePayabilityIntegrity::effective($lessonId,$this->evaluations,$this->snapshots),$scope);
            }
            // Gate 5: no pending line.
            if((int)$statement->pending_line_count>0)throw new FinanceRefusalException('payability_pending','A pending payability blocks statement issuance',$scope);
            // Gate 9: no open blocking exception for this Teacher and period, and no open blocking
            // reconciliation finding whose own run covers it. Both debts are closed through the one
            // reconciliation resolution authority: a resolved finding no longer blocks, and an
            // informational finding never does (§10.5 rule 9, §11.1).
            foreach($this->statements->blockingExceptions((int)$statement->teacher_id,(string)$statement->period_start_utc,(string)$statement->period_end_utc) as $exception)throw new FinanceRefusalException((string)$exception->reason_code,'An open blocking exception blocks statement issuance',$scope);
            $findings=$this->reconciliation->openBlockingFindings((int)$statement->teacher_id,(string)$statement->period_start_utc,(string)$statement->period_end_utc);
            if($findings!==array()){
                $resolutions=$this->reconciliation->findingResolutions(array_map(static fn($finding)=>FinanceReconciliationGate::fingerprint($finding),$findings));
                foreach(FinanceReconciliationGate::openBlocking($findings,$resolutions) as $finding)throw new FinanceRefusalException(FinanceReconciliationGate::REASON,'An unresolved reconciliation finding blocks statement issuance',$scope);
            }
            // Gates 10–11: no other live statement overlaps the period or states one of its Lessons.
            if($this->statements->liveInPeriod((int)$statement->teacher_id,(string)$statement->period_start_utc,(string)$statement->period_end_utc,$statementId,true)!==array())throw new FinanceRefusalException('statement_period_overlap','Two live statements of one Teacher may not overlap in time',$scope);
            if($this->statements->statedElsewhere((int)$statement->teacher_id,array_keys($stated),$statementId)!==array())throw new FinanceRefusalException('lesson_stated_twice','A live statement of this Teacher already states one of these Lessons',$scope);
            if($this->statements->issue($statementId,$actor,$now)!==1)throw new FinanceRefusalException('statement_state_transition_conflict','The issuance lost its compare-and-swap against the current state',$scope);
            FinanceSupport::audit('finance_statements',$statementId,'issue',$actor,$digest,null,$now,null);
            $issueEventId=$this->statements->insertEvent(array('statement_id'=>$statementId,'event_sequence'=>$this->statements->nextEventSequence($statementId),'event_uid'=>Identifier::uid(),'event_type'=>'issued','from_state'=>'draft','to_state'=>'issued','superseded_by_statement_id'=>null,'reason_code'=>'operator_decision','evidence_channel'=>'authenticated_platform','evidence_reference_digest'=>FinanceIdempotency::evidence('finance-issue-'.$digest),'evidence_at'=>$now,'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor));
            $predecessorVersionId=null;
            if($statement->superseded_statement_id!==null){$predecessorVersion=$this->statements->latestVersion((int)$statement->superseded_statement_id);if($predecessorVersion)$predecessorVersionId=(int)$predecessorVersion->id;}
            $this->statements->appendVersion($statementId,$issueEventId,$actor,$now,$predecessorVersionId);
            FinanceSupport::outboxIntent('finance_statements',$statementId,'TEACHER_STATEMENT_ISSUED',$now);
            $commandId=$this->statements->insertCommand($command);
            return array('statement_id'=>$statementId,'state'=>'issued','issued_at'=>$now,'issued_by'=>$actor,'command_id'=>$commandId);
        });
    }

    /** §10.6: the terminal `draft → withdrawn` move; lines are retained and never re-used. */
    public function withdraw(int $statementId,array $input,string $rawKey):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $hint=$this->statements->byId($statementId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $teacherId=(int)$hint->teacher_id;
        $reason=FinanceSupport::operatorReason($input);
        $payload=FinanceSupport::payload(array('statement_id'=>$statementId,'reason'=>$reason,'operation'=>'withdraw'));
        $command=array('command_domain'=>FinanceRule::DOMAIN,'operation'=>'withdraw','command_key_digest'=>$digest,'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'statement_id'=>$statementId,'result_state'=>FinanceRule::commandSuccessState('withdraw'),'result_statement_id'=>$statementId,'reason_code'=>$reason,'created_at'=>$now,'created_by'=>$actor);
        $lock=static fn()=>FinanceSupport::lockTeacherRoot($teacherId,$actor);
        return FinanceSupport::runCommand($lock,'finance_statement_commands',$command,function()use($statementId,$actor,$now,$digest,$payload,$reason,&$command){
            if($existing=$this->statements->command($digest))return $this->replay($existing,$payload,'withdraw');
            $statement=$this->statements->byId($statementId,true);
            if(!$statement)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            $scope=array('teacher_id'=>(int)$statement->teacher_id,'statement_id'=>$statementId);
            if((string)$statement->state!=='draft')throw new FinanceRefusalException('statement_state_transition_conflict','Only a draft statement can be withdrawn (current state: '.(string)$statement->state.')',$scope);
            $proof=FinanceSupport::evidence($input);
            if($this->statements->withdraw($statementId,$actor,$now)!==1)throw new FinanceRefusalException('statement_state_transition_conflict','The withdrawal lost its compare-and-swap against the current state',$scope);
            $withdrawEventId=$this->statements->insertEvent(array('statement_id'=>$statementId,'event_sequence'=>$this->statements->nextEventSequence($statementId),'event_uid'=>Identifier::uid(),'event_type'=>'withdrawn','from_state'=>'draft','to_state'=>'withdrawn','superseded_by_statement_id'=>null,'reason_code'=>$reason,'evidence_channel'=>$proof['channel'],'evidence_reference_digest'=>$proof['digest'],'evidence_at'=>$proof['at'],'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor));
            if($this->statements->latestVersion($statementId)!==null)$this->statements->appendVersion($statementId,$withdrawEventId,$actor,$now);
            FinanceSupport::audit('finance_statements',$statementId,'withdraw',$actor,$digest,$reason,$now,null);
            $commandId=$this->statements->insertCommand($command);
            return array('statement_id'=>$statementId,'state'=>'withdrawn','command_id'=>$commandId);
        });
    }

    /**
     * FIN-014 controlled draft regeneration: create a fresh draft from current facts and withdraw
     * the previous draft in one locked command, preserving every prior draft line and audit record.
     *
     * The old draft is never rewritten or deleted; its immutable lines stay historical evidence and
     * the fresh draft names it as its predecessor so version lineage remains explicit.
     */
    public function regenerateDraft(int $statementId,string $rawKey):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $hint=$this->statements->byId($statementId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $teacherId=(int)$hint->teacher_id;
        $payload=FinanceSupport::payload(array('statement_id'=>$statementId,'operation'=>'regenerate_draft'));
        $command=array('command_domain'=>FinanceRule::DOMAIN,'operation'=>'regenerate_draft','command_key_digest'=>$digest,'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'statement_id'=>$statementId,'result_state'=>FinanceRule::commandSuccessState('regenerate_draft'),'result_statement_id'=>null,'reason_code'=>'operator_decision','created_at'=>$now,'created_by'=>$actor);
        $lock=static fn()=>FinanceSupport::lockPolicyRootThenTeacher($teacherId,$actor);
        return FinanceSupport::runCommand($lock,'finance_statement_commands',$command,function()use($statementId,$teacherId,$actor,$now,$digest,$payload,$hint,&$command){
            if($existing=$this->statements->command($digest)){
                if(!hash_equals((string)$existing->command_payload_digest,$payload))throw new FinanceRefusalException('command_replay_conflict','The replay payload differs from the recorded draft regeneration command');
                FinanceSupport::assertReplayState($existing,'regenerate_draft');
                FinanceSupport::assertReplayResultShape($existing,'finance_statement_commands','regenerate_draft');
                $newStatement=FinanceSupport::replayResultRow((int)$existing->result_statement_id,fn(int $id)=>$this->statements->byId($id,true),array('teacher_id'=>$teacherId,'state'=>'draft','superseded_statement_id'=>$statementId,'period_start_utc'=>(string)$hint->period_start_utc,'period_end_utc'=>(string)$hint->period_end_utc),'finance_statements');
                $oldStatement=$this->statements->byId($statementId,true);
                if(!$oldStatement||(string)$oldStatement->state!=='withdrawn')throw new FinanceRefusalException('command_replay_conflict','A replayed draft regeneration no longer names a withdrawn predecessor');
                return array('statement_id'=>(int)$newStatement->id,'teacher_id'=>(int)$newStatement->teacher_id,'statement_version'=>(int)$newStatement->statement_version,'currency'=>(string)$newStatement->currency,'state'=>'draft','regenerated_from_statement_id'=>$statementId,'idempotent'=>true,'command_id'=>(int)$existing->id);
            }
            $predecessor=$this->statements->byId($statementId,true);
            if(!$predecessor)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            $scope=array('teacher_id'=>(int)$predecessor->teacher_id,'statement_id'=>$statementId);
            if((string)$predecessor->state!=='draft')throw new FinanceRefusalException('statement_state_transition_conflict','Only a draft statement can be regenerated (current state: '.(string)$predecessor->state.')',$scope);
            if($this->statements->hasPaymentEvents($statementId)||$this->statements->hasAdjustmentEvents($statementId))throw new FinanceRefusalException('statement_state_transition_conflict','A draft statement with recorded settlement events cannot be regenerated',$scope);
            FinanceStatementIntegrity::assertTotals($statementId,$this->statements,$this->snapshots,$this->evaluations);
            FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
            $binding=$this->supersessionBinding($predecessor,$now);
            $built=$this->buildDraft((int)$predecessor->teacher_id,(string)$predecessor->period_start_utc,(string)$predecessor->period_end_utc,$statementId,$actor,$now,$digest,$binding);
            if($this->statements->withdraw($statementId,$actor,$now)!==1)throw new FinanceRefusalException('statement_state_transition_conflict','The draft regeneration lost its compare-and-swap against the predecessor state',$scope);
            $withdrawEventId=$this->statements->insertEvent(array('statement_id'=>$statementId,'event_sequence'=>$this->statements->nextEventSequence($statementId),'event_uid'=>Identifier::uid(),'command_key_digest'=>$digest,'event_type'=>'withdrawn','from_state'=>'draft','to_state'=>'withdrawn','superseded_by_statement_id'=>null,'reason_code'=>'operator_decision','evidence_channel'=>'authenticated_platform','evidence_reference_digest'=>FinanceIdempotency::evidence('finance-regenerate-'.$digest),'evidence_at'=>$now,'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor));
            if($this->statements->latestVersion($statementId)!==null)$this->statements->appendVersion($statementId,$withdrawEventId,$actor,$now);
            FinanceSupport::audit('finance_statements',$statementId,'regenerate_draft',$actor,$digest,'operator_decision',$now,null);
            $command['result_statement_id']=(int)$built['statement_id'];
            $commandId=$this->statements->insertCommand($command);
            return $built+array('regenerated_from_statement_id'=>$statementId,'command_id'=>$commandId);
        });
    }

    /** §10.6 `supersede`: a new draft version plus one conditional `issued → superseded` move. */
    public function supersede(int $statementId,array $input,string $rawKey):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $hint=$this->statements->byId($statementId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
        $teacherId=(int)$hint->teacher_id;
        $reason=FinanceSupport::operatorReason($input);
        $payload=FinanceSupport::payload(array('statement_id'=>$statementId,'reason'=>$reason,'operation'=>'supersede'));
        $command=array('command_domain'=>FinanceRule::DOMAIN,'operation'=>'supersede','command_key_digest'=>$digest,'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'statement_id'=>$statementId,'result_state'=>FinanceRule::commandSuccessState('supersede'),'result_statement_id'=>null,'reason_code'=>$reason,'created_at'=>$now,'created_by'=>$actor);
        $lock=static fn()=>FinanceSupport::lockPolicyRootThenTeacher($teacherId,$actor);
        return FinanceSupport::runCommand($lock,'finance_statement_commands',$command,function()use($statementId,$actor,$now,$digest,$payload,$reason,&$command){
            if($existing=$this->statements->command($digest))return $this->replay($existing,$payload,'supersede',array('statement_id'=>$statementId));
            $predecessor=$this->statements->byId($statementId,true);
            if(!$predecessor)throw new FinanceRefusalException('finance_parent_not_live','The statement does not exist');
            $scope=array('teacher_id'=>(int)$predecessor->teacher_id,'statement_id'=>$statementId);
            $predecessorState=(string)$predecessor->state;
            $reopenedDraft=$predecessorState==='draft'&&$this->statements->hasEventType($statementId,'statement_reopened');
            if($predecessorState!=='issued'&&!$reopenedDraft)throw new FinanceRefusalException('statement_state_transition_conflict','Only an issued statement or a controllably reopened draft can be superseded (current state: '.$predecessorState.')',$scope);
            if($this->statements->hasPaymentEvents($statementId))throw new FinanceRefusalException('statement_state_transition_conflict','A statement with recorded payments cannot be superseded; reverse the exact payment event instead',$scope);
            if($this->statements->hasAdjustmentEvents($statementId))throw new FinanceRefusalException('statement_state_transition_conflict','A statement with recorded adjustments cannot be superseded; preserve the adjustment evidence through the controlled lifecycle instead',$scope);
            FinanceStatementIntegrity::assertTotals($statementId,$this->statements,$this->snapshots,$this->evaluations);
            FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
            // A committed attendance/delivery correction may have left an effective payability
            // evaluation naming the previous outcome because the issued statement guard blocked
            // its re-derivation. Superseding is the controlled lifecycle step that releases that
            // guard, so re-derive those exact Lessons inside this transaction (exempting only the
            // statement being superseded) before the replacement draft is built from fresh facts.
            foreach($this->statements->lines($statementId,true) as $line){
                $lineLessonId=(int)$line->lesson_id;
                $effectiveEvaluation=FinancePayabilityIntegrity::effective($lineLessonId,$this->evaluations,$this->snapshots);
                if(!$effectiveEvaluation)continue;
                $lineContext=$this->facts->context($lineLessonId);
                $lineOutcome=$lineContext['outcome']??null;
                if(!$lineOutcome)continue;
                if((int)($effectiveEvaluation->delivery_outcome_id??0)===(int)$lineOutcome->id)continue;
                $this->payability->rederiveAfterDeliveryChangeWithinTransaction($lineLessonId,(int)$lineOutcome->id,$statementId);
            }
            $built=$this->buildDraft((int)$predecessor->teacher_id,(string)$predecessor->period_start_utc,(string)$predecessor->period_end_utc,$statementId,$actor,$now,$digest,$this->supersessionBinding($predecessor,$now));
            $superseded=(int)$built['statement_id'];
            if($predecessorState==='issued'){
                $moved=$this->statements->supersede($statementId,$superseded,$actor,$now);
            }else{
                $lastIssuedEvent=null;
                foreach($this->statements->events($statementId,true) as $eventRow)if((string)$eventRow->event_type==='issued')$lastIssuedEvent=$eventRow;
                if(!$lastIssuedEvent)throw new FinanceRefusalException('statement_derivation_mismatch','A reopened draft has no recorded issuance evidence to preserve',$scope);
                $moved=$this->statements->supersedeReopened($statementId,$superseded,$actor,$now,(string)$lastIssuedEvent->occurred_at,(int)$lastIssuedEvent->recorded_by);
            }
            if($moved!==1)throw new FinanceRefusalException('statement_state_transition_conflict','The supersession lost its compare-and-swap against the current state',$scope);
            $supersedeEventId=$this->statements->insertEvent(array('statement_id'=>$statementId,'event_sequence'=>$this->statements->nextEventSequence($statementId),'event_uid'=>Identifier::uid(),'event_type'=>'superseded','from_state'=>$predecessorState,'to_state'=>'superseded','superseded_by_statement_id'=>$superseded,'reason_code'=>$reason,'evidence_channel'=>'authenticated_platform','evidence_reference_digest'=>FinanceIdempotency::evidence('finance-supersede-'.$digest),'evidence_at'=>$now,'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor));
            $this->statements->appendVersion($statementId,$supersedeEventId,$actor,$now);
            FinanceSupport::audit('finance_statements',$statementId,'supersede',$actor,$digest,$reason,$now,null);
            FinanceSupport::outboxIntent('finance_statements',$statementId,'TEACHER_STATEMENT_SUPERSEDED',$now);
            $command['result_statement_id']=(int)$built['statement_id'];
            $commandId=$this->statements->insertCommand($command);
            return $built+array('superseded_statement_id'=>$statementId,'command_id'=>$commandId);
        });
    }

    /**
     * §10.2/§10.6: build one draft statement for a period inside the caller's transaction.
     *
     * The period's finance-relevant Lesson set comes from canonical occurrences; archived members are
     * excluded with a counted exclusion; every remaining member must be finalised and snapshotted, and one
     * immutable line is appended per Lesson in the deterministic order (`occurrence_starts_at_utc`, then
     * `lesson_id`).
     */
    private function buildDraft(int $teacherId,string $startUtc,string $endUtc,?int $predecessorId,int $actor,string $now,string $commandDigest,array $binding):array{
        $this->facts->teacher($teacherId,true);
        if(!FinanceRule::periodValid($startUtc,$endUtc))throw new FinanceRefusalException('statement_period_too_long','A statement period is a half-open UTC range of at most '.FinanceRule::MAX_STATEMENT_PERIOD_DAYS.' days',array('teacher_id'=>$teacherId));
        if($endUtc>$now)throw new FinanceRefusalException('statement_period_not_elapsed','A statement covers an interval that has already happened',array('teacher_id'=>$teacherId));
        if($this->statements->liveInPeriod($teacherId,$startUtc,$endUtc,$predecessorId??0,true)!==array())throw new FinanceRefusalException('statement_period_overlap','Two live statements of one Teacher may not overlap in time',array('teacher_id'=>$teacherId));
        // The period's timezone binding was resolved when the period was constructed; it is carried,
        // never re-read from the current policy, so a later policy version cannot change this period.
        $binding=StatementPeriod::bindingOf($binding)??$this->periodBinding($now);
        $periodZone=$binding['timezone'];
        $periodLabel=$periodZone===null?null:StatementPeriod::label($startUtc,$endUtc,$periodZone);
        $timezoneVersion=$binding['timezone_policy_version'];
        $set=$this->periodLessons($teacherId,$startUtc,$endUtc);
        $lines=array();
        foreach($set['active'] as $lessonId=>$context){
            if(!$context['finalised'])throw new FinanceRefusalException('lesson_not_finalised_in_period','A Lesson of the period is not finalised',array('teacher_id'=>$teacherId,'lesson_id'=>(int)$lessonId));
            try{
                $effective=FinanceSnapshotIntegrity::effective($lessonId,$this->snapshots);
            }catch(\RuntimeException $error){
                if($error->getMessage()==='snapshot_missing_for_lesson')throw self::snapshotMissingRefusal((int)$teacherId,(int)$lessonId);
                throw $error;
            }
            $evaluation=FinancePayabilityIntegrity::effective($lessonId,$this->evaluations,$this->snapshots);
            if(!$evaluation)throw new FinanceRefusalException('payability_pending','A Lesson of the period has no effective payability evaluation yet',array('teacher_id'=>$teacherId,'lesson_id'=>$lessonId));
            $disposition=(string)$evaluation->disposition;
            $lineAmount=$disposition==='payable'?$this->payableAmount($lessonId,(int)$effective['amount_minor'],(string)$effective['currency'],(int)$effective['snapshot']->id,$effective['correction']===null?0:(int)$effective['correction']->id):0;
            $lineValues=array('lesson_id'=>$lessonId,'disposition'=>$disposition,'basis_code'=>(string)$evaluation->basis_code,'snapshot_id'=>(int)$effective['snapshot']->id,'snapshot_correction_id'=>$effective['correction']===null?null:(int)$effective['correction']->id,'payability_evaluation_id'=>(int)$evaluation->id,'rate_id'=>$effective['rate_id'],'rate_version'=>$effective['rate_version'],'line_amount_minor'=>$lineAmount,'currency'=>(string)$effective['currency']);
            $lines[]=array('values'=>$lineValues,'digest'=>FinanceStatementIntegrity::lineDigest((object)array_merge($lineValues,array())),'context'=>$context,'effective'=>$effective,'evaluation'=>$evaluation,'amount'=>$lineAmount,'disposition'=>$disposition);
        }
        usort($lines,static function(array $a,array $b):int{
            $left=(string)$a['context']['occurrence_starts_at_utc'];$right=(string)$b['context']['occurrence_starts_at_utc'];
            return $left===$right?((int)$a['values']['lesson_id']<=>(int)$b['values']['lesson_id']):strcmp($left,$right);
        });
        $currencies=array();
        foreach($lines as $index=>$line){
            $currencies[(string)$line['values']['currency']]=true;
            $lines[$index]['values']['currency']=(string)$line['values']['currency'];
        }
        if(count($currencies)>1)throw new FinanceRefusalException('currency_mismatch_for_statement','A statement is single-currency; no conversion exists in this phase',array('teacher_id'=>$teacherId));
        if($currencies===array())throw new FinanceRefusalException('statement_derivation_mismatch','A period with no finance-relevant Lesson carries no derivable statement currency',array('teacher_id'=>$teacherId));
        $currency=(string)array_key_first($currencies);
        $payableAmount=0;$pending=0;$nonPayable=0;$payable=0;
        foreach($lines as $index=>$line){
            $line['values']['line_sequence']=$index+1;
            if($line['disposition']==='payable'){$payable++;$payableAmount+=(int)$line['amount'];}
            elseif($line['disposition']==='pending')$pending++;
            else $nonPayable++;
            $lines[$index]['values']=$line['values'];
        }
        $totals=array('total_line_count'=>count($lines),'payable_line_count'=>$payable,'payable_amount_minor'=>$payableAmount,'non_payable_line_count'=>$nonPayable,'pending_line_count'=>$pending,'excluded_archived_count'=>count($set['archived']));
        $version=$this->statements->nextVersion($teacherId,$startUtc,$endUtc);
        $statementRow=array(
            'uid'=>Identifier::uid(),'reference_code'=>null,'teacher_id'=>$teacherId,'period_start_utc'=>$startUtc,'period_end_utc'=>$endUtc,
            'period_timezone'=>$periodZone,'period_label'=>$periodLabel,'currency'=>$currency,'state'=>'draft','statement_version'=>$version,
            'superseded_statement_id'=>$predecessorId,'superseded_at'=>null,'superseded_by_statement_id'=>null,
            'timezone_policy_version'=>$timezoneVersion,'rule_version'=>FinanceRule::STATEMENT_RULE_VERSION,
            'total_line_count'=>$totals['total_line_count'],'payable_line_count'=>$payable,'payable_amount_minor'=>$payableAmount,
            'non_payable_line_count'=>$nonPayable,'pending_line_count'=>$pending,'excluded_archived_count'=>$totals['excluded_archived_count'],
            'issued_at'=>null,'issued_by'=>null,'created_at'=>$now,'created_by'=>$actor,'updated_at'=>$now,'updated_by'=>$actor,
        );
        $statementRow['derivation_digest']=$this->statementDigest($statementRow,$lines);
        $statementId=$this->statements->insertStatement($statementRow);
        $this->statements->assignPublicHandle($statementId);
        FinanceSupport::audit('finance_statements',$statementId,$predecessorId===null?'draft':'supersede',$actor,$commandDigest,null,$now,null);
        foreach($lines as $line){
            $lineId=$this->statements->insertLine(array(
                'statement_id'=>$statementId,'line_sequence'=>(int)$line['values']['line_sequence'],'lesson_id'=>(int)$line['values']['lesson_id'],
                'snapshot_id'=>(int)$line['values']['snapshot_id'],'snapshot_correction_id'=>$line['values']['snapshot_correction_id'],
                'payability_evaluation_id'=>(int)$line['values']['payability_evaluation_id'],'teacher_id'=>(int)$line['context']['teacher_id'],
                'course_id'=>(int)$line['context']['course_id'],'lesson_kind'=>(string)$line['context']['kind'],
                'occurrence_starts_at_utc'=>(string)$line['context']['occurrence_starts_at_utc'],'occurrence_ends_at_utc'=>(string)$line['context']['occurrence_ends_at_utc'],
                'duration_minutes'=>(int)$line['context']['duration_minutes'],
                'delivery_state'=>$line['evaluation']->delivery_state===null?null:(string)$line['evaluation']->delivery_state,
                'attendance_state'=>$line['evaluation']->attendance_state===null?null:(string)$line['evaluation']->attendance_state,
                'remedy_class'=>$line['evaluation']->remedy_class===null?null:(string)$line['evaluation']->remedy_class,
                'disposition'=>$line['disposition'],'basis_code'=>(string)$line['evaluation']->basis_code,
                'rate_id'=>(int)$line['values']['rate_id'],'rate_version'=>(int)$line['values']['rate_version'],
                'compensation_basis'=>(string)$line['effective']['compensation_basis'],'rate_amount_minor'=>(int)$line['effective']['snapshot']->rate_amount_minor,
                'currency'=>(string)$line['values']['currency'],'line_amount_minor'=>(int)$line['amount'],
                'derivation_digest'=>(string)$line['digest'],'created_at'=>$now,'created_by'=>$actor,
            ));
            FinanceSupport::audit('finance_statement_lines',$lineId,'drafted',$actor,$commandDigest,null,$now,null);
        }
        $this->statements->insertEvent(array('statement_id'=>$statementId,'event_sequence'=>1,'event_uid'=>Identifier::uid(),'event_type'=>'drafted','from_state'=>null,'to_state'=>'draft','superseded_by_statement_id'=>null,'reason_code'=>'operator_decision','evidence_channel'=>'authenticated_platform','evidence_reference_digest'=>FinanceIdempotency::evidence('finance-draft-'.$commandDigest),'evidence_at'=>$now,'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor));
        return array('statement_id'=>$statementId,'teacher_id'=>$teacherId,'statement_version'=>$version,'currency'=>$currency,'totals'=>$totals,'timezone_recorded'=>$periodZone!==null,'state'=>'draft');
    }

    /** The statement's derivation digest, computed by the one integrity formula the read seam re-proves. */
    private function statementDigest(array $statementRow,array $lines):string{
        $ordered=array();
        foreach($lines as $line)$ordered[]=(object)array(
            'line_sequence'=>(int)$line['values']['line_sequence'],
            'lesson_id'=>(int)$line['values']['lesson_id'],
            'teacher_id'=>(int)$line['context']['teacher_id'],
            'derivation_digest'=>(string)$line['digest'],
        );
        return FinanceStatementIntegrity::derivationDigest((object)$statementRow,$ordered);
    }
    /** The period's finance-relevant Lesson set, split into the stated set and the counted archive exclusions. */
    public function periodLessons(int $teacherId,string $startUtc,string $endUtc):array{
        $active=array();$archived=array();
        foreach($this->statements->candidateLessons($teacherId) as $candidate){
            $anchor=$candidate->outcome_starts??($candidate->canonical_starts??$candidate->legacy_starts);
            if($anchor===null||(string)$anchor<$startUtc||(string)$anchor>=$endUtc)continue;
            $lessonId=(int)$candidate->lesson_id;
            // §10.4: an archived member is excluded from a *new* draft and counted, never silently removed —
            // and an archived, never-captured Lesson is simply counted out, so it is not even hydrated.
            if($candidate->archived_at!==null){$archived[]=$lessonId;continue;}
            $context=$this->hydrate($lessonId);
            if($context['archived'])$archived[]=$lessonId;else $active[$lessonId]=$context;
        }
        ksort($active,SORT_NUMERIC);sort($archived,SORT_NUMERIC);
        return array('active'=>$active,'archived'=>$archived);
    }
    /**
     * Read-only preview of one Teacher's period before drafting.
     *
     * This reuses the same canonical period set, effective snapshot, payability evaluation and
     * golden-hour amount as `draft()`. It never writes a statement and never hides a missing fact:
     * each unresolved Lesson is reported in `missing` so the administrator can fix it first.
     *
     * @return array<string,mixed>
     */
    public function previewPeriod(int $teacherId,string $startUtc,string $endUtc):array{
        // Read-only preview. The caller (batch service) owns the view capability; no statement
        // or financial fact is written here.
        $set=$this->periodLessons($teacherId,$startUtc,$endUtc);
        $out=array(
            'teacher_id'=>$teacherId,'period_start_utc'=>$startUtc,'period_end_utc'=>$endUtc,
            'active_lessons'=>count($set['active']),'archived_lessons'=>count($set['archived']),
            'payable_lessons'=>0,'non_payable_lessons'=>0,'pending_lessons'=>0,
            'payable_amount_minor'=>0,'base_amount_minor'=>0,'bonus_minor'=>0,'currency'=>null,
            'rates'=>array(),'missing'=>array(),'lines'=>array(),
        );
        foreach($set['active'] as $lessonId=>$context){
            $lessonId=(int)$lessonId;
            try{
                if(!$context['finalised']){
                    $out['missing'][$lessonId]='lesson_not_finalised_in_period';
                    continue;
                }
                $effective=FinanceSnapshotIntegrity::effective($lessonId,$this->snapshots);
                $evaluation=FinancePayabilityIntegrity::effective($lessonId,$this->evaluations,$this->snapshots);
                if(!$evaluation){
                    $out['missing'][$lessonId]='payability_pending';
                    $out['pending_lessons']++;
                    continue;
                }
                $disposition=(string)$evaluation->disposition;
                $currency=(string)$effective['currency'];
                if($out['currency']===null)$out['currency']=$currency;
                elseif($out['currency']!==$currency){$out['missing'][$lessonId]='statement_currency_mismatch';continue;}
                $rateKey=(int)$effective['rate_id'].':'.(int)$effective['rate_version'];
                if(!isset($out['rates'][$rateKey]))$out['rates'][$rateKey]=array('rate_id'=>(int)$effective['rate_id'],'rate_version'=>(int)$effective['rate_version'],'amount_minor'=>(int)$effective['amount_minor'],'currency'=>$currency,'scope_kind'=>(string)$effective['scope_kind'],'compensation_basis'=>(string)$effective['compensation_basis'],'lessons'=>0);
                $out['rates'][$rateKey]['lessons']++;
                $base=(int)$effective['amount_minor'];
                $amount=0;
                if($disposition==='payable'){
                    $amount=$this->payableAmount($lessonId,$base,$currency,(int)$effective['snapshot']->id,$effective['correction']===null?0:(int)$effective['correction']->id);
                    $out['payable_lessons']++;
                    $out['payable_amount_minor']+=$amount;
                    $out['base_amount_minor']+=$base;
                    $out['bonus_minor']+=max(0,$amount-$base);
                }elseif($disposition==='pending'){
                    $out['pending_lessons']++;
                    $out['missing'][$lessonId]='payability_pending';
                }else{
                    $out['non_payable_lessons']++;
                }
                $out['lines'][]=array(
                    'lesson_id'=>$lessonId,
                    'occurrence_starts_at_utc'=>(string)$context['occurrence_starts_at_utc'],
                    'duration_minutes'=>(int)$context['duration_minutes'],
                    'disposition'=>$disposition,
                    'basis_code'=>(string)$evaluation->basis_code,
                    'rate_id'=>(int)$effective['rate_id'],
                    'rate_version'=>(int)$effective['rate_version'],
                    'base_amount_minor'=>$base,
                    'bonus_minor'=>max(0,$amount-$base),
                    'amount_minor'=>$amount,
                    'currency'=>$currency,
                );
            }catch(\Throwable $error){
                $refusal=FinanceSupport::refusalFrom($error);
                $out['missing'][$lessonId]=trim((string)$refusal->getMessage())!==''?trim((string)$refusal->getMessage()):'payability_pending';
            }
        }
        $out['rates']=array_values($out['rates']);
        return $out;
    }

    /** Hydrate one Lesson context and require it to be finalised (a drafting/issuance requirement). */
    private function contextOf(int $lessonId):array{
        $context=$this->hydrate($lessonId);
        if(!$context['finalised'])throw new FinanceRefusalException('lesson_not_finalised_in_period','A Lesson of the period is not finalised',array('teacher_id'=>(int)$context['teacher_id'],'lesson_id'=>$lessonId));
        return $context;
    }
    /** Hydrate one Lesson context, converting a fail-closed upstream defect into its durable refusal. */
    private function hydrate(int $lessonId):array{
        try{
            $context=$this->facts->context($lessonId,true);
        }catch(\Throwable$e){
            throw FinanceSupport::refusalFrom($e);
        }
        return $context;
    }
    /**
     * §10.5 rule 6: a stated line is compared, field by field, with the Lesson's *current* effective
     * snapshot and payability evaluation.
     *
     * The line records the snapshot, the applicable snapshot correction, the payability evaluation, the
     * disposition, the basis, the rate pair, the currency and the amount it was derived from. When any of
     * them has moved since the draft was written — a correction, an override, a re-derivation — the
     * recalled amount no longer equals the recorded one and the draft is refused: it is withdrawn and
     * re-drafted through §10.6 rather than issued on stale lines and totals.
     */
    private function assertLineFresh(object $line,array $effective,?object $evaluation,array $scope):void{
        if(!$evaluation)throw new FinanceRefusalException('payability_pending','A Lesson of the period has no effective payability evaluation',$scope);
        $disposition=(string)$evaluation->disposition;
        if($disposition==='pending')throw new FinanceRefusalException('payability_pending','A pending payability blocks statement issuance',$scope);
        $correctionId=$effective['correction']===null?null:(int)$effective['correction']->id;
        $lineCorrection=$line->snapshot_correction_id===null?null:(int)$line->snapshot_correction_id;
        $recomputed=$disposition==='payable'?$this->payableAmount((int)$line->lesson_id,(int)$effective['amount_minor'],(string)$effective['currency'],(int)$effective['snapshot']->id,$effective['correction']===null?0:(int)$effective['correction']->id):0;
        if((int)$line->snapshot_id!==(int)$effective['snapshot']->id
            ||$lineCorrection!==$correctionId
            ||(int)$line->payability_evaluation_id!==(int)$evaluation->id
            ||$disposition!==(string)$line->disposition
            ||(string)$evaluation->basis_code!==(string)$line->basis_code
            ||(int)$line->rate_id!==(int)$effective['rate_id']
            ||(int)$line->rate_version!==(int)$effective['rate_version']
            ||(string)$line->compensation_basis!==(string)$effective['compensation_basis']
            ||(string)$line->currency!==(string)$effective['currency']
            ||(int)$line->line_amount_minor!==$recomputed)
            throw new FinanceRefusalException('statement_derivation_mismatch','A draft line no longer matches the current effective snapshot and payability evaluation, so the draft is withdrawn and re-drafted',$scope);
        if($recomputed<0)throw new FinanceRefusalException('finance_amount_not_exact','A statement line amount must be an exact integer',$scope);
    }
    /** The one payable amount: the snapshotted base plus its committed golden-hour bonus, if any. */
    private function payableAmount(int $lessonId,int $baseAmountMinor,string $currency,int $snapshotId,int $correctionId=0):int{
        return (int)$this->goldenHour->committedTotal($lessonId,$baseAmountMinor,$currency,$snapshotId,$correctionId)['total_minor'];
    }
    /** The statement timezone policy, read once for a period constructed without a binding. */
    private function periodBinding(string $now):array{
        return StatementPeriod::resolve($this->policies,$now);
    }
    /**
     * A supersession is the next version of the *same* period, so it inherits that period's recorded
     * binding instead of re-reading the current policy: recording a later policy version must never
     * relabel or re-zone an existing period.
     *
     * The one exception is a retracted (withdrawn) policy version, which can never be issued again.
     * The period's own row keeps its meaning regardless; the successor is the live version of the
     * period and must be issuable, so it binds the current policy. Leaving it on the withdrawn
     * version would make the period permanently unissuable with no recovery path.
     */
    private function supersessionBinding(object $predecessor,string $now):array{
        $zone=$predecessor->period_timezone===null?null:(string)$predecessor->period_timezone;
        $version=$predecessor->timezone_policy_version===null?null:(int)$predecessor->timezone_policy_version;
        if($zone===null||$version===null)return $this->periodBinding($now);
        $recorded=$this->policies->versionRow(FinanceRule::UNSET_POLICY_KEY,$version);
        if($recorded&&(string)$recorded->policy_value===$zone&&in_array((string)$recorded->status,array('active','superseded'),true))return StatementPeriod::binding($zone,$version);
        return $this->periodBinding($now);
    }
    /**
     * Reconstruct the exact scope of a refused snapshot-missing statement command on replay.
     *
     * A refused draft/issue/supersede command previously replayed through an empty-scope refusal,
     * which created a second teacher-only blocking exception no capture retry could ever clear. The
     * original lesson-scoped exception is authoritative evidence; when absent, the period/statement
     * is re-derived from canonical facts to identify the exact Lesson. If no Lesson can be proved,
     * fail closed without recording a synthetic teacher-only debt.
     *
     * @param array<string,mixed> $context
     * @return array<string,int>
     */
    private function replayRefusalScope(object $row,string $reason,string $operation,array $context=array()):array{
        if($reason!=='snapshot_missing_for_lesson')return array();
        $teacherId=(int)($row->teacher_id??0);
        $statementId=isset($row->statement_id)&&$row->statement_id!==null?(int)$row->statement_id:(int)($context['statement_id']??0);
        if($teacherId<1)throw new \RuntimeException('finance refusal replay scope unavailable');
        $canonicalDerivable=false;
        try{
            if($operation==='draft'&&isset($context['period_start'],$context['period_end'])){
                $set=$this->periodLessons($teacherId,(string)$context['period_start'],(string)$context['period_end']);
                if($set['active']!==array()){
                    $canonicalDerivable=true;
                    foreach(array_keys($set['active']) as $lessonId){
                        if($this->snapshots->byLesson((int)$lessonId)===null)return self::snapshotMissingRefusal($teacherId,(int)$lessonId)->scope();
                    }
                }
            }elseif($operation==='issue'&&$statementId>0){
                $statement=$this->statements->byId($statementId,true);
                if($statement){
                    $set=$this->periodLessons((int)$statement->teacher_id,(string)$statement->period_start_utc,(string)$statement->period_end_utc);
                    if($set['active']!==array()){
                        $canonicalDerivable=true;
                        $stated=array();
                        foreach($this->statements->lines($statementId,true) as $line)$stated[(int)$line->lesson_id]=true;
                        foreach(array_keys($set['active']) as $lessonId){
                            if(!isset($stated[$lessonId]))return self::snapshotMissingRefusal((int)$statement->teacher_id,(int)$lessonId,$statementId,'Every Lesson of the period must be stated or counted as an archive exclusion')->scope();
                        }
                    }
                }
            }elseif($operation==='supersede'&&$statementId>0){
                $predecessor=$this->statements->byId($statementId,true);
                if($predecessor){
                    $set=$this->periodLessons((int)$predecessor->teacher_id,(string)$predecessor->period_start_utc,(string)$predecessor->period_end_utc);
                    if($set['active']!==array()){
                        $canonicalDerivable=true;
                        foreach(array_keys($set['active']) as $lessonId){
                            if($this->snapshots->byLesson((int)$lessonId)===null)return self::snapshotMissingRefusal((int)$predecessor->teacher_id,(int)$lessonId)->scope();
                        }
                    }
                }
            }
        }catch(\Throwable $error){
            // Canonical evidence unavailable: fall through only to an existing OPEN lesson-scoped debt.
            $canonicalDerivable=false;
        }
        if($canonicalDerivable)throw new \RuntimeException('finance refusal replay scope unavailable');
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        if($statementId>0){
            $found=$wpdb->get_row($wpdb->prepare("SELECT teacher_id,lesson_id FROM {$p}finance_exceptions WHERE reason_code=%s AND teacher_id=%d AND lesson_id IS NOT NULL AND statement_id=%d AND state='open' ORDER BY id DESC LIMIT 1",'snapshot_missing_for_lesson',$teacherId,$statementId));
            if($found)return array('teacher_id'=>(int)$found->teacher_id,'lesson_id'=>(int)$found->lesson_id,'statement_id'=>$statementId);
        }
        $found=$wpdb->get_row($wpdb->prepare("SELECT teacher_id,lesson_id FROM {$p}finance_exceptions WHERE reason_code=%s AND teacher_id=%d AND lesson_id IS NOT NULL AND state='open' ORDER BY id DESC LIMIT 1",'snapshot_missing_for_lesson',$teacherId));
        if($found){
            $scope=array('teacher_id'=>(int)$found->teacher_id,'lesson_id'=>(int)$found->lesson_id);
            if($operation==='issue'&&$statementId>0)$scope['statement_id']=$statementId;
            return $scope;
        }
        throw new \RuntimeException('finance refusal replay scope unavailable');
    }

    /**
     * §15.3/§10.3: an identical statement replay converges on the recorded statement — and only after
     * that row has been re-loaded under the held root and re-proved.
     *
     * The statement must exist, still name the command's own Teacher, and still pass the §10.3 recorded
     * totals, line-set and derivation proof together with the §10.1 timezone-triple proof. Each operation
     * additionally re-proves its own recorded outcome: `draft` the exact drafted period, `issue` the
     * one-time issuance evidence, `withdraw` the terminal withdrawn state, `supersede` the predecessor's
     * recorded move to the successor the replay names. The command's exact typed result shape is re-proved
     * first: every statement operation records `result_statement_id` and nothing else. A missing,
     * mismatched or corrupt result fails closed
     * (`statement_derivation_mismatch`/`statement_totals_mismatch` for a corrupt recorded shape,
     * `command_replay_conflict` for a result that no longer matches the command).
     */
    private function replay(object $row,string $payload,string $operation,array $context=array()):array{
        if(!hash_equals((string)$row->command_payload_digest,$payload)||(string)$row->operation!==$operation)throw new FinanceRefusalException('command_replay_conflict','A materially different replay is refused and the original record is preserved');
        FinanceSupport::assertReplayState($row,$operation,fn(string $reason,object $existing):array=>$this->replayRefusalScope($row,$reason,$operation,$context));
        FinanceSupport::assertReplayResultShape($row,'finance_statement_commands',$operation);
        $statement=FinanceSupport::replayResultRow((int)$row->result_statement_id,fn(int $id)=>$this->statements->byId($id,true),array('teacher_id'=>(int)$row->teacher_id),'finance_statements');
        FinanceStatementIntegrity::assertTotals((int)$statement->id,$this->statements,$this->snapshots,$this->evaluations);
        FinanceStatementIntegrity::assertTimezoneTriple($statement);
        if($operation==='draft')FinanceSupport::assertReplayPayload((string)$row->command_payload_digest,array('teacher_id'=>(int)$statement->teacher_id,'start'=>(string)$statement->period_start_utc,'end'=>(string)$statement->period_end_utc,'operation'=>'draft'),'finance_statements');
        if($operation==='issue'){
            if(!in_array((string)$statement->state,array('issued','superseded'),true)||$statement->issued_at===null||$statement->issued_by===null)throw new FinanceRefusalException('command_replay_conflict','A replayed issuance names a statement that never recorded its issuance evidence');
            FinanceSupport::assertReplayPayload((string)$row->command_payload_digest,array('statement_id'=>(int)$statement->id,'operation'=>'issue'),'finance_statements');
        }
        if($operation==='withdraw'){
            if((string)$statement->state!=='withdrawn')throw new FinanceRefusalException('command_replay_conflict','A replayed statement withdrawal names a statement that is not withdrawn');
            FinanceSupport::assertReplayPayload((string)$row->command_payload_digest,array('statement_id'=>(int)$statement->id,'reason'=>(string)$row->reason_code,'operation'=>'withdraw'),'finance_statements');
        }
        if($operation==='supersede'){
            $predecessor=$this->statements->byId((int)$row->statement_id,true);
            if(!$predecessor||(string)$predecessor->state!=='superseded'||(int)$predecessor->superseded_by_statement_id!==(int)$statement->id)throw new FinanceRefusalException('command_replay_conflict','A replayed statement supersession no longer names a predecessor that recorded its successor');
            if((string)$predecessor->period_start_utc!==(string)$statement->period_start_utc||(string)$predecessor->period_end_utc!==(string)$statement->period_end_utc)throw new FinanceRefusalException('command_replay_conflict','A replayed statement supersession names a successor of another period');
            FinanceSupport::assertReplayPayload((string)$row->command_payload_digest,array('statement_id'=>(int)$predecessor->id,'reason'=>(string)$row->reason_code,'operation'=>'supersede'),'finance_statements');
        }
        return array('statement_id'=>(int)$statement->id,'recorded'=>true,'idempotent'=>true,'command_id'=>(int)$row->id);
    }
}
