<?php
namespace Delnavazan\Platform\Core\Application\Finance;

use Delnavazan\Platform\Core\Application\Finance\Integrity\{FinancePayabilityIntegrity,FinanceRateIntegrity,FinanceReconciliationGate,FinanceReconciliationIntegrity,FinanceSnapshotIntegrity,FinanceStatementIntegrity};
use Delnavazan\Platform\Core\Infrastructure\Repository\{FinancePayabilityRepository,FinanceReconciliationRepository,FinanceSnapshotRepository,FinanceStatementRepository,TeacherRateRepository};
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Reconciliation read models and runs (contract §11).
 *
 * Reconciliation is read-only, exact and finding-coded: a run appends a run record and findings, changes
 * no Finance fact, resolves no exception by itself and repairs nothing. Amounts are compared as exact
 * integers with no tolerance, and every difference carries one bounded finding code and one exact pair of
 * values.
 *
 * A *blocking* finding additionally records its own durable debt — one converged open
 * `finance_exceptions` row at the finding's location (`reconciliation_finding_open`) — so the operator
 * surface can show it and statement issuance refuses until that row is resolved. Recording the debt
 * repairs nothing: the finding history stays append-only, no amount moves, and only the reconciliation
 * resolution authority can close it.
 */
final class FinanceReconciliationService {
    private const CAPABILITY='dzn_manage_finance_statements';

    public function __construct(
        private ?FinanceReconciliationRepository $reconciliation=null,
        private ?FinanceStatementRepository $statements=null,
        private ?FinanceSnapshotRepository $snapshots=null,
        private ?FinancePayabilityRepository $evaluations=null,
        private ?TeacherRateRepository $rates=null,
        private ?TeacherStatementService $statementService=null,
        private ?FinanceFacts $facts=null,
        private ?GoldenHourPayService $goldenHour=null
    ){
        $this->reconciliation??=new FinanceReconciliationRepository();
        $this->statements??=new FinanceStatementRepository();
        $this->snapshots??=new FinanceSnapshotRepository();
        $this->evaluations??=new FinancePayabilityRepository();
        $this->rates??=new TeacherRateRepository();
        $this->facts??=new FinanceFacts();
        $this->statementService??=new TeacherStatementService();
        $this->goldenHour??=new GoldenHourPayService();
    }

    /** §11.2 `run`: append one run and one finding row per difference; never repair anything. */
    public function run(string $periodStartUtc,string $periodEndUtc,?int $teacherId,string $rawKey,array $input=array()):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $teacherId=$teacherId===null?null:FinanceSupport::positiveInt($teacherId,'Valid Teacher required');
        $payload=FinanceSupport::payload(array('start'=>$periodStartUtc,'end'=>$periodEndUtc,'teacher_id'=>$teacherId,'operation'=>'run'));
        $command=array('command_domain'=>FinanceRule::DOMAIN,'operation'=>'run','command_key_digest'=>$digest,'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'run_id'=>null,'exception_id'=>null,'result_state'=>FinanceRule::commandSuccessState('run'),'result_run_id'=>null,'result_exception_id'=>null,'reason_code'=>null,'created_at'=>$now,'created_by'=>$actor);
        // §15.1 role 3: a period-wide run has no Teacher of its own, so it takes the global policy root
        // shared; a Teacher-scoped run takes that Teacher's root and no policy root at all.
        $lock=$teacherId===null?static fn()=>FinanceSupport::lockPolicyRoot(false):static fn()=>FinanceSupport::lockTeacherRoot($teacherId,$actor);
        return FinanceSupport::runCommand($lock,'finance_reconciliation_commands',$command,function()use($periodStartUtc,$periodEndUtc,$teacherId,$actor,$now,$digest,$payload,$input,&$command){
            if($existing=$this->reconciliation->command($digest))return $this->replay($existing,$payload,'run');
            if(!FinanceRule::utc($periodStartUtc)||!FinanceRule::utc($periodEndUtc)||$periodEndUtc<=$periodStartUtc)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A reconciliation run needs a half-open UTC period',array('teacher_id'=>$teacherId));
            $scope=$teacherId===null?$this->scopeTeachers($periodStartUtc,$periodEndUtc):array($teacherId);
            try{
                $findings=array();
                foreach($scope as $scopedTeacher)foreach($this->findingsFor((int)$scopedTeacher,$periodStartUtc,$periodEndUtc,$input) as $finding)$findings[]=$finding;
            }catch(\Throwable$e){
                if((string)$e->getMessage()!=='upstream_aggregate_invalid')throw $e;
                $runId=$this->reconciliation->insertRun(array('uid'=>Identifier::uid(),'reference_code'=>null,'period_start_utc'=>$periodStartUtc,'period_end_utc'=>$periodEndUtc,'teacher_id'=>$teacherId,'rule_version'=>FinanceRule::RECONCILIATION_RULE_VERSION,'state'=>'failed','failure_reason_code'=>'upstream_aggregate_invalid','line_count'=>0,'matched_count'=>0,'mismatch_count'=>0,'unresolved_count'=>0,'findings_digest'=>FinanceReconciliationIntegrity::findingsDigest(array()),'created_at'=>$now,'created_by'=>$actor));
                $this->reconciliation->assignPublicHandle($runId);
                FinanceSupport::audit('finance_reconciliation_runs',$runId,'run',$actor,$digest,'upstream_aggregate_invalid',$now,null);
                $command['run_id']=$runId;$command['result_state']=FinanceRule::COMMAND_FAILED_STATE;$command['result_run_id']=$runId;$command['reason_code']='upstream_aggregate_invalid';
                $commandId=$this->reconciliation->insertCommand($command);
                return array('run_id'=>$runId,'state'=>'failed','failure_reason_code'=>'upstream_aggregate_invalid','findings'=>0,'command_id'=>$commandId);
            }
            $counters=FinanceReconciliationIntegrity::counters($scope,$findings);
            $mismatch=$counters['mismatch_count'];$blocking=$counters['unresolved_count'];
            $runId=$this->reconciliation->insertRun(array('uid'=>Identifier::uid(),'reference_code'=>null,'period_start_utc'=>$periodStartUtc,'period_end_utc'=>$periodEndUtc,'teacher_id'=>$teacherId,'rule_version'=>FinanceRule::RECONCILIATION_RULE_VERSION,'state'=>'completed','failure_reason_code'=>null,'line_count'=>$counters['line_count'],'matched_count'=>$counters['matched_count'],'mismatch_count'=>$counters['mismatch_count'],'unresolved_count'=>$counters['unresolved_count'],'findings_digest'=>FinanceReconciliationIntegrity::findingsDigest($findings),'created_at'=>$now,'created_by'=>$actor));
            $this->reconciliation->assignPublicHandle($runId);
            FinanceSupport::audit('finance_reconciliation_runs',$runId,'run',$actor,$digest,null,$now,null);
            $sequence=0;
            foreach($findings as $finding){
                $sequence++;
                $findingId=$this->reconciliation->insertFinding(array(
                    'run_id'=>$runId,'finding_sequence'=>$sequence,'finding_code'=>(string)$finding['finding_code'],'severity'=>(string)$finding['severity'],
                    'teacher_id'=>$finding['teacher_id']??null,'lesson_id'=>$finding['lesson_id']??null,'snapshot_id'=>$finding['snapshot_id']??null,
                    'evaluation_id'=>$finding['evaluation_id']??null,'statement_id'=>$finding['statement_id']??null,'line_id'=>$finding['line_id']??null,
                    'rate_id'=>$finding['rate_id']??null,'expected_digest'=>$finding['expected_digest']??null,'observed_digest'=>$finding['observed_digest']??null,
                    'expected_amount_minor'=>$finding['expected_amount_minor']??null,'observed_amount_minor'=>$finding['observed_amount_minor']??null,
                    'detected_at'=>$now,'created_at'=>$now,'created_by'=>$actor,
                ));
                FinanceSupport::audit('finance_reconciliation_findings',$findingId,'finding',$actor,$digest,(string)$finding['finding_code'],$now,null);
                // §11.1/§10.5 rule 9: a blocking finding is a durable debt, not a line in a report. It
                // converges on one open `finance_exceptions` row at its recorded location, so the operator
                // surface shows it, statement issuance refuses while it is open, and the one reconciliation
                // resolution authority closes it. The finding row itself is never rewritten.
                if((string)$finding['severity']==='blocking')FinanceSupport::exception(FinanceReconciliationGate::REASON,FinanceReconciliationGate::summary($finding),FinanceReconciliationGate::scope($finding),$actor,$now,(string)$finding['finding_code']);
            }
            // §17: a blocking finding raises the one reconciliation intent, once per run.
            if($blocking>0)FinanceSupport::outboxIntent('finance_reconciliation_runs',$runId,'FINANCE_RECONCILIATION_EXCEPTION_RAISED',$now);
            $command['run_id']=$runId;$command['result_run_id']=$runId;
            $commandId=$this->reconciliation->insertCommand($command);
            return array('run_id'=>$runId,'state'=>'completed','mismatch_count'=>$mismatch,'unresolved_count'=>$blocking,'findings'=>$mismatch,'command_id'=>$commandId);
        });
    }

    /** §11.2 `findings`: the recorded findings of one run, proved against the finding vocabulary. */
    public function findings(int $runId):array{
        FinanceSupport::requireCapability('dzn_view_finance_authority');
        $run=$this->reconciliation->runById($runId);
        if(!$run)throw new \InvalidArgumentException('finance_reconciliation_run_not_found');
        $findings=$this->reconciliation->findings($runId);
        FinanceReconciliationIntegrity::assertRun($run,$findings);
        $rows=array();
        foreach($findings as $finding)$rows[]=array('finding_sequence'=>(int)$finding->finding_sequence,'finding_code'=>(string)$finding->finding_code,'severity'=>(string)$finding->severity,'lesson_id'=>$finding->lesson_id===null?null:(int)$finding->lesson_id,'expected_amount_minor'=>$finding->expected_amount_minor===null?null:(int)$finding->expected_amount_minor,'observed_amount_minor'=>$finding->observed_amount_minor===null?null:(int)$finding->observed_amount_minor);
        return array('run_id'=>$runId,'state'=>(string)$run->state,'failure_reason_code'=>$run->failure_reason_code===null?null:(string)$run->failure_reason_code,'findings'=>$rows);
    }

    /**
     * §14.1 `resolveException`: move only a `finance_exceptions` row, under the root its own target scope
     * selects — a teacher-scoped exception under that Teacher's finance root, a teacher-less exception
     * (including a policy-command refusal) under the shared global policy root.
     */
    public function resolveException(int $exceptionId,array $input,string $rawKey):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $hint=$this->reconciliation->exceptionById($exceptionId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The exception does not exist');
        $teacherId=$hint->teacher_id===null?null:(int)$hint->teacher_id;
        $lessonlessSnapshot=(string)$hint->reason_code==='snapshot_missing_for_lesson'&&$hint->lesson_id===null;
        $evidenceBatchRunId=0;
        if($lessonlessSnapshot){
            $rawEvidence=$input['evidence_batch_run_id']??($input['reconciliation_run_id']??null);
            $rawText=is_int($rawEvidence)?(string)$rawEvidence:(is_string($rawEvidence)?$rawEvidence:'');
            if($rawText===''||preg_match('/^[1-9][0-9]{0,18}$/D',$rawText)!==1)throw new \InvalidArgumentException('finance_reconciliation_evidence_required');
            $parsedEvidence=filter_var($rawText,FILTER_VALIDATE_INT,array('options'=>array('min_range'=>1)));
            if(!is_int($parsedEvidence)||(string)$parsedEvidence!==$rawText)throw new \InvalidArgumentException('finance_reconciliation_evidence_required');
            $evidenceBatchRunId=$parsedEvidence;
        }
        $payloadFacts=array('exception_id'=>$exceptionId,'operation'=>'resolve_exception');
        if($lessonlessSnapshot)$payloadFacts['evidence_batch_run_id']=$evidenceBatchRunId;
        $payload=FinanceSupport::payload($payloadFacts);
        $command=array('command_domain'=>FinanceRule::DOMAIN,'operation'=>'resolve_exception','command_key_digest'=>$digest,'command_payload_digest'=>$payload,'teacher_id'=>$teacherId,'run_id'=>null,'exception_id'=>$exceptionId,'result_state'=>FinanceRule::commandSuccessState('resolve_exception'),'result_run_id'=>null,'result_exception_id'=>$exceptionId,'reason_code'=>null,'created_at'=>$now,'created_by'=>$actor);
        $lock=$teacherId===null?static fn()=>FinanceSupport::lockPolicyRoot(false):static fn()=>FinanceSupport::lockTeacherRoot($teacherId,$actor);
        return FinanceSupport::runCommand($lock,'finance_reconciliation_commands',$command,function()use($exceptionId,$input,$actor,$now,$payload,$digest,$evidenceBatchRunId,$lessonlessSnapshot,&$command){
            if($existing=$this->reconciliation->command($digest))return $this->replay($existing,$payload,'resolve_exception',$lessonlessSnapshot?$evidenceBatchRunId:0);
            $exception=$this->reconciliation->exceptionById($exceptionId,true);
            if(!$exception||(string)$exception->state!=='open')throw new FinanceRefusalException('finance_parent_not_live','Only an open exception may be resolved',array('teacher_id'=>$exception?(int)$exception->teacher_id:null));
            $propagationReason=(string)$exception->reason_code;
            if($propagationReason===\Delnavazan\Platform\Core\Application\Finance\DeliveryFinancePropagationService::FAILURE_REASON
                ||in_array($propagationReason,\Delnavazan\Platform\Core\Application\Finance\DeliveryFinancePropagationService::STATEMENT_BLOCKERS,true)){
                $guardScope=array();
                foreach(array('teacher_id','lesson_id','statement_id','snapshot_id') as $scopeField){
                    if($exception->{$scopeField}!==null&&(int)$exception->{$scopeField}>0)$guardScope[$scopeField]=(int)$exception->{$scopeField};
                }
                try{
                    if($propagationReason===\Delnavazan\Platform\Core\Application\Finance\DeliveryFinancePropagationService::FAILURE_REASON){
                        (new \Delnavazan\Platform\Core\Application\Finance\DeliveryFinancePropagationService())->assertRecovered((int)($exception->lesson_id??0));
                    }else{
                        (new \Delnavazan\Platform\Core\Application\Finance\DeliveryFinancePropagationService())->assertStatementBlockerRepaired((int)($exception->lesson_id??0),$propagationReason);
                    }
                }catch(\Throwable $guardError){
                    // Converge the refused resolution on the exact exception row being resolved instead
                    // of creating a second teacher-less exception with a different fingerprint. A
                    // declared integrity/read failure converts to a refusal; non-refusal persistence
                    // failures remain raw errors.
                    $guardRefusal=FinanceSupport::refusalFrom($guardError);
                    if($guardRefusal instanceof FinanceRefusalException){
                        throw new FinanceRefusalException($guardRefusal->reasonCode(),$guardRefusal->summary(),$guardScope,$guardRefusal);
                    }
                    throw $guardError;
                }
            }
            $note=(string)($input['resolution_note']??'');
            if(trim($note)==='')throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A resolution records a short bounded note');
            $resolutionNote=$note;$auditDetail=null;
            if((string)$exception->reason_code==='snapshot_missing_for_lesson'&&$exception->lesson_id===null){
                $teacherId=(int)($exception->teacher_id??0);
                if($teacherId<1||$evidenceBatchRunId<1)throw new \InvalidArgumentException('finance_reconciliation_evidence_required');
                $evidence=$this->buildLessonlessEvidenceForException($exception,$evidenceBatchRunId,$now,true);
                $evidenceDigest=(string)$evidence['evidence_digest'];
                $periodCount=count((array)$evidence['affected_periods']);
                // Durable untruncated evidence row carries the complete period/batch-run mapping and
                // preview counts; the bounded audit sentence and note only reference it.
                $evidencePayload=json_encode(array(
                    'exception_id'=>$exceptionId,'teacher_id'=>$teacherId,'batch_run_id'=>$evidenceBatchRunId,
                    'evidence_digest'=>$evidenceDigest,
                    'periods'=>array_map(static function(array $period):array{
                        $preview=(array)($period['preview']??array());
                        return array('period_start'=>(string)$period['period_start'],'period_end'=>(string)$period['period_end'],'batch_run_ids'=>array_map('intval',(array)$period['batch_run_ids']),'active_lessons'=>(int)($preview['active_lessons']??0),'archived_lessons'=>(int)($preview['archived_lessons']??0),'payable_lessons'=>(int)($preview['payable_lessons']??0),'non_payable_lessons'=>(int)($preview['non_payable_lessons']??0),'pending_lessons'=>(int)($preview['pending_lessons']??0));
                    },(array)$evidence['affected_periods']),
                ),JSON_UNESCAPED_SLASHES);
                if(!is_string($evidencePayload))throw new \RuntimeException('finance_reconciliation_evidence_unavailable');
                FinanceSupport::auditEvidence('finance_exceptions',$exceptionId,'lessonless_resolution_evidence',$actor,$digest,$now,$evidencePayload);
                $auditDetail='batch_run='.$evidenceBatchRunId.';periods='.$periodCount.';evidence_digest='.$evidenceDigest;
                $suffix=' [batch_run='.$evidenceBatchRunId.';periods='.$periodCount.';evidence='.substr($evidenceDigest,0,16).']';
                $resolutionNote=mb_substr(trim($note),0,max(0,190-mb_strlen($suffix))).$suffix;
            }
            if($this->reconciliation->resolveException($exceptionId,$actor,$now,mb_substr($resolutionNote,0,190))!==1)throw new FinanceRefusalException('finance_parent_not_live','The resolution lost its compare-and-swap',array('teacher_id'=>$exception->teacher_id===null?null:(int)$exception->teacher_id));
            FinanceSupport::audit('finance_exceptions',$exceptionId,'resolve_exception',$actor,$digest,null,$now,$auditDetail);
            $commandId=$this->reconciliation->insertCommand($command);
            return array('exception_id'=>$exceptionId,'state'=>'resolved','command_id'=>$commandId);
        });
    }

    /** Decode the authoritative historical period of a completed statement batch run snapshot. */
    public static function batchRunPeriod(?object $batch): ?array{
        if(!$batch)return null;
        $decoded=json_decode((string)($batch->result_json??''),true);
        if(!is_array($decoded))return null;
        $start=(string)($decoded['period_start']??'');$end=(string)($decoded['period_end']??'');
        if(!FinanceRule::utc($start)||!FinanceRule::utc($end)||$end<=$start)return null;
        return array($start,$end);
    }

    /**
     * Whether this completed batch run itself recorded a strict snapshot-missing gap for the Teacher.
     * A generic missing count without the explicit snapshot reason is never proof of a snapshot gap.
     */
    public static function batchRunRecordedSnapshotGap(?object $batch,int $teacherId): bool{
        if(!$batch||$teacherId<1)return false;
        $decoded=json_decode((string)($batch->result_json??''),true);
        if(!is_array($decoded))return false;
        foreach((array)($decoded['teachers']??array()) as $row){
            if(!is_array($row)||(int)($row['teacher_id']??0)!==$teacherId)continue;
            $reason=(string)($row['reason']??'');
            $missing=isset($row['missing_count'])&&is_numeric($row['missing_count'])?(int)$row['missing_count']:0;
            if($reason==='snapshot_missing_for_lesson'&&$missing>0)return true;
        }
        return false;
    }

    /**
     * Read-only CLI entry point using the exact-exception validator.
     *
     * @return array{teacher_id:int,batch_run_id:int,period_start:string,period_end:string,periods_label:string,evidence_digest:string,affected_periods:list<array<string,mixed>>}
     */
    public function lessonlessEvidence(int $exceptionId,int $batchRunId,string $now): array{
        if($exceptionId<1||$batchRunId<1)throw new \InvalidArgumentException('finance_reconciliation_evidence_required');
        $exception=$this->reconciliation->exceptionById($exceptionId);
        if(!$exception||(string)$exception->reason_code!=='snapshot_missing_for_lesson'||$exception->lesson_id!==null)throw new \InvalidArgumentException('finance_reconciliation_evidence_invalid');
        try{
            return FinanceIdempotency::withProvisionedSaltOnly(fn()=>$this->buildLessonlessEvidenceForException($exception,$batchRunId,$now,false));
        }catch(\RuntimeException $error){
            if(trim($error->getMessage())==='finance_reconciliation_evidence_unavailable')throw new \InvalidArgumentException('finance_reconciliation_evidence_unavailable');
            throw $error;
        }
    }

    /**
     * Authoritative lessonless resolution evidence bound to the exact exception, its complete
     * command-derived audit history, durable batch command identity and canonical period.
     *
     * `FinanceSupport::persistRefusalLocked()` audits each refused statement command against the
     * exact `finance_exceptions` row through `FinanceIdempotency::auditKey(command_key_digest,
     * 'finance_exceptions', exception_id)`. Those audit rows are the occurrence history of the exact
     * exception: their count, earliest and latest timestamps must cover `occurrence_count`,
     * `detected_at` and `last_seen_at`. Each linked refused draft command must match one completed
     * statement batch run by the durable batch command-key identity (`draft_only` historical key or
     * the fixed `manual_drafts` batch-run key) and by the canonical draft payload digest for that
     * run's exact period. Timestamp windows are not used as identity. Missing/malformed originating
     * commands, audit rows or batch results, ambiguous matches and unrelated runs fail closed.
     * Every mapped period must pass a live clean `previewPeriod`; the selected batch run must be one
     * of the exact exception's mapped originating runs.
     *
     * @return array{teacher_id:int,batch_run_id:int,period_start:string,period_end:string,periods_label:string,evidence_digest:string,affected_periods:list<array<string,mixed>>}
     */
    private function buildLessonlessEvidenceForException(object $exception,int $batchRunId,string $now,bool $lockBatch=false): array{
        if($batchRunId<1)throw new \InvalidArgumentException('finance_reconciliation_evidence_required');
        if((string)($exception->reason_code??'')!=='snapshot_missing_for_lesson'||($exception->lesson_id??null)!==null||($exception->statement_id??null)!==null||($exception->snapshot_id??null)!==null)throw new \InvalidArgumentException('finance_reconciliation_evidence_invalid');
        $exceptionId=(int)($exception->id??0);
        $teacherId=(int)($exception->teacher_id??0);
        $occurrenceCount=(int)($exception->occurrence_count??0);
        if($exceptionId<1||$teacherId<1||$occurrenceCount<1)throw new \InvalidArgumentException('finance_reconciliation_evidence_required');
        $detected=(string)($exception->detected_at??'');
        $lastSeen=(string)($exception->last_seen_at??$detected);
        if(!FinanceRule::utc($detected)||!FinanceRule::utc($lastSeen)||$lastSeen<$detected)throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
        $selected=$this->reconciliation->batchRunById($batchRunId,$lockBatch);
        $selectedPeriod=self::batchRunPeriod($selected);
        if(!$selected||(string)$selected->state!=='completed'||$selectedPeriod===null)throw new \InvalidArgumentException('finance_reconciliation_evidence_invalid');
        $completedAt=(string)($selected->completed_at??'');
        if(!FinanceRule::utc($completedAt)||$completedAt>$now||$selectedPeriod[1]>$now)throw new \InvalidArgumentException('finance_reconciliation_evidence_invalid');

        // Exact exception occurrence history: command-derived audit rows linked to this exception id.
        global $wpdb;$p=$wpdb->prefix.'dzn_';$wpdb->last_error='';
        $auditRows=$wpdb->get_results($wpdb->prepare(
            "SELECT id,actor_id,occurred_at,idempotency_key,reason_code,event_type,safe_detail FROM {$p}platform_audit_events WHERE aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='snapshot_missing_for_lesson' AND reason_code='snapshot_missing_for_lesson' ORDER BY occurred_at ASC,id ASC",
            $exceptionId
        ));
        if($wpdb->last_error!==''||!is_array($auditRows)||$auditRows===array())throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
        if(count($auditRows)!==$occurrenceCount)throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
        $auditsByKey=array();$firstAuditAt=null;$lastAuditAt=null;
        foreach($auditRows as $audit){
            if(!is_object($audit))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            $at=(string)($audit->occurred_at??'');$key=(string)($audit->idempotency_key??'');
            if(!FinanceRule::utc($at)||$at<$detected||$at>$lastSeen||preg_match('/^[a-f0-9]{64}$/D',$key)!==1||(int)($audit->actor_id??0)<1)throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            if((string)($audit->reason_code??'')!=='snapshot_missing_for_lesson'||(string)($audit->event_type??'')!=='snapshot_missing_for_lesson')throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            if(isset($auditsByKey[$key]))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            $auditsByKey[$key]=$audit;
            if($firstAuditAt===null||$at<$firstAuditAt)$firstAuditAt=$at;
            if($lastAuditAt===null||$at>$lastAuditAt)$lastAuditAt=$at;
        }
        if($firstAuditAt!==$detected||$lastAuditAt!==$lastSeen)throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');

        // Every audit occurrence must resolve to exactly one typed refused draft command in the exact
        // exception scope (no Lesson/statement/snapshot) whose audit key names this exception id.
        $wpdb->last_error='';
        $candidates=$wpdb->get_results($wpdb->prepare(
            "SELECT id,command_domain,operation,command_key_digest,command_payload_digest,teacher_id,statement_id,result_statement_id,result_state,reason_code,created_at,created_by FROM {$p}finance_statement_commands WHERE teacher_id=%d AND operation='draft' AND reason_code='snapshot_missing_for_lesson' AND result_state=%s AND statement_id IS NULL ORDER BY id ASC",
            $teacherId,FinanceRule::COMMAND_REFUSAL_STATE
        ));
        if($wpdb->last_error!==''||!is_array($candidates))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
        $candidatesByDigest=array();$standardKeys=array();
        foreach($candidates as $command){
            if(!is_object($command))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            $digest=(string)($command->command_key_digest??'');$payload=(string)($command->command_payload_digest??'');
            $at=(string)($command->created_at??'');$createdBy=(int)($command->created_by??0);
            if(preg_match('/^[a-f0-9]{64}$/D',$digest)!==1||preg_match('/^[a-f0-9]{64}$/D',$payload)!==1||!FinanceRule::utc($at)||$createdBy<1)throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            if((string)($command->command_domain??'')!==FinanceRule::DOMAIN||(string)($command->operation??'')!=='draft'||(int)($command->teacher_id??0)!==$teacherId||(string)($command->reason_code??'')!=='snapshot_missing_for_lesson'||(string)($command->result_state??'')!==FinanceRule::COMMAND_REFUSAL_STATE||$command->statement_id!==null||$command->result_statement_id!==null)throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            if(isset($candidatesByDigest[$digest]))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            $candidatesByDigest[$digest]=$command;
            $standardKeys[FinanceIdempotency::auditKey($digest,'finance_exceptions',$exceptionId)]=$digest;
        }
        // Every audit occurrence must resolve to a typed refused draft command in exact scope. The
        // first occurrence maps via the standard command-derived audit key; replay occurrences use a
        // separately attributable sequence-bound marker naming the same command digest.
        $mappedAuditRows=array();$commandsByDigest=array();$standardCommands=array();$standardMapped=0;
        foreach($auditsByKey as $auditKey=>$audit){
            $marker=trim((string)($audit->safe_detail??''));
            $isStandard=false;
            if(isset($standardKeys[$auditKey])){
                $digest=$standardKeys[$auditKey];
                $isStandard=true;
                $standardMapped++;
                $standardCommands[$digest]=true;
            }elseif(preg_match('/^cmd=([a-f0-9]{64});n=([1-9][0-9]{0,8})$/D',$marker,$matched)!==1){
                throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            }else{
                $digest=$matched[1];$sequence=(int)$matched[2];
                if(!isset($candidatesByDigest[$digest])||$sequence<2||$sequence>$occurrenceCount||!hash_equals(FinanceIdempotency::refusalOccurrenceKey($digest,'finance_exceptions',$exceptionId,$sequence),$auditKey))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            }
            if(!isset($candidatesByDigest[$digest])||!isset($standardCommands[$digest]))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            $command=$candidatesByDigest[$digest];
            // The standard first occurrence must name the original command creator; a separately
            // attributable replay occurrence records the actual authorized retrying actor.
            if($isStandard&&(int)$audit->actor_id!==(int)$command->created_by)throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            if(!$isStandard&&(int)$audit->actor_id<1)throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            if(isset($mappedAuditRows[$auditKey]))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            $mappedAuditRows[$auditKey]=true;
            $commandsByDigest[$digest]=$command;
        }
        if($standardMapped<1||count($mappedAuditRows)!==count($auditsByKey))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');

        // Durable command-to-batch identity and canonical period: the command key must name the exact
        // batch row and the payload digest must reproduce that batch's exact draft period.
        $commandRun=array();$runsById=array();$periods=array();
        foreach($this->reconciliation->completedBatchRuns() as $run){
            $runId=(int)($run->id??0);$mode=(string)($run->mode??'');$runKey=(string)($run->run_key??'');
            if($runId<1||$runKey===''||!in_array($mode,array('draft_only','manual_drafts'),true))continue;
            $rawKeys=array();
            if($mode==='draft_only')$rawKeys[]='scheduled-draft:'.$runKey.':'.$runId.':draft:'.$teacherId;
            if($mode==='manual_drafts')$rawKeys[]='manual-draft:'.$runKey.':draft:'.$teacherId;
            $matched=array();
            foreach($rawKeys as $rawKey){
                $candidateDigest=FinanceSupport::key($rawKey);
                if(isset($commandsByDigest[$candidateDigest]))$matched[$candidateDigest]=$commandsByDigest[$candidateDigest];
            }
            if($matched===array())continue;
            $period=self::batchRunPeriod($run);
            $decoded=json_decode((string)($run->result_json??''),true);
            if(!FinanceRule::utc((string)($run->started_at??''))||!FinanceRule::utc((string)($run->completed_at??''))||(string)$run->completed_at<$run->started_at||(string)$run->completed_at>$now)throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            if($period===null||$period[1]>$now||!is_array($decoded)||!isset($decoded['teachers'])||!is_array($decoded['teachers']))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            foreach((array)$decoded['teachers'] as $row){
                if(!is_array($row)||!isset($row['teacher_id'])||!is_numeric($row['teacher_id']))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            }
            if(!self::batchRunRecordedSnapshotGap($run,$teacherId))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
            $expectedPayload=FinanceSupport::payload(array('teacher_id'=>$teacherId,'start'=>$period[0],'end'=>$period[1],'operation'=>'draft'));
            foreach($matched as $commandDigest=>$command){
                if(!hash_equals((string)$command->command_payload_digest,$expectedPayload))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
                if(isset($commandRun[$commandDigest]))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
                $commandRun[$commandDigest]=$runId;
            }
            $runsById[$runId]=$run;
            $key=$period[0].'..'.$period[1];
            if(!isset($periods[$key]))$periods[$key]=array('start'=>$period[0],'end'=>$period[1],'batch_run_ids'=>array());
            $periods[$key]['batch_run_ids'][$runId]=true;
        }
        foreach($commandsByDigest as $commandDigest=>$command){
            if(!isset($commandRun[$commandDigest]))throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
        }
        if(!isset($runsById[(int)$selected->id]))throw new \InvalidArgumentException('finance_reconciliation_evidence_invalid');
        if($periods===array())throw new \InvalidArgumentException('finance_reconciliation_evidence_provenance_missing');
        ksort($periods);
        $evidencePeriods=array();$labels=array();
        foreach($periods as $candidate){
            try{$preview=$this->statementService->previewPeriod($teacherId,$candidate['start'],$candidate['end']);}
            catch(\Throwable $error){throw new \InvalidArgumentException('finance_reconciliation_evidence_unavailable');}
            $missing=array_values((array)($preview['missing']??array()));
            if(count($missing)>0||(int)($preview['pending_lessons']??0)>0){
                if(in_array('upstream_aggregate_invalid',$missing,true))throw new \InvalidArgumentException('finance_reconciliation_evidence_unavailable');
                throw new \InvalidArgumentException('finance_reconciliation_evidence_missing');
            }
            if((int)($preview['active_lessons']??0)<1)throw new \InvalidArgumentException('finance_reconciliation_evidence_empty');
            $runIds=array_keys($candidate['batch_run_ids']);sort($runIds,SORT_NUMERIC);
            $evidencePeriods[]=array('period_start'=>$candidate['start'],'period_end'=>$candidate['end'],'batch_run_ids'=>$runIds,'preview'=>$preview);
            $labels[]=$candidate['start'].'..'.$candidate['end'];
        }
        $digest=$this->lessonlessEvidenceDigest($exceptionId,$teacherId,$batchRunId,$evidencePeriods);
        return array(
            'teacher_id'=>$teacherId,'batch_run_id'=>$batchRunId,
            'period_start'=>$selectedPeriod[0],'period_end'=>$selectedPeriod[1],
            'periods_label'=>implode(',',$labels),'evidence_digest'=>$digest,
            'affected_periods'=>$evidencePeriods,
        );
    }

    /**
     * Canonical combined evidence digest over the exact exception, Teacher, selected originating
     * batch run and complete normalized period set (batch run ids + preview counts).
     */
    private function lessonlessEvidenceDigest(int $exceptionId,int $teacherId,int $selectedBatchRunId,array $periods): string{
        $digestParts=array('exception='.$exceptionId,'teacher='.$teacherId,'selected_batch_run='.$selectedBatchRunId);
        foreach($periods as $candidate){
            $preview=isset($candidate['preview'])&&is_array($candidate['preview'])?$candidate['preview']:$candidate;
            $runIds=array_map('intval',(array)($candidate['batch_run_ids']??array()));sort($runIds,SORT_NUMERIC);
            $digestParts[]='period='.(string)($candidate['period_start']??'').'..'.(string)($candidate['period_end']??'').'|runs='.implode(',',$runIds)
                .'|active='.(int)($preview['active_lessons']??0).'|archived='.(int)($preview['archived_lessons']??0)
                .'|payable='.(int)($preview['payable_lessons']??0).'|non_payable='.(int)($preview['non_payable_lessons']??0)
                .'|pending='.(int)($preview['pending_lessons']??0);
        }
        return hash('sha256',implode(';',$digestParts));
    }

    /** The Teachers that hold any Finance fact overlapping the period; a period-wide run's scope. */
    private function scopeTeachers(string $startUtc,string $endUtc):array{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $ids=array();
        foreach(array($p.'finance_lesson_snapshots',$p.'finance_statements') as $table){
            $column=$table===$p.'finance_lesson_snapshots'?'snapshot_instant_utc':'period_start_utc';
            $endColumn=$table===$p.'finance_lesson_snapshots'?'snapshot_instant_utc':'period_end_utc';
            foreach((array)$wpdb->get_col($wpdb->prepare("SELECT DISTINCT teacher_id FROM {$table} WHERE {$column}<%s AND {$endColumn}>=%s",$endUtc,$startUtc)) as $id)$ids[(int)$id]=true;
        }
        $ids=array_keys($ids);sort($ids,SORT_NUMERIC);
        return $ids;
    }

    /** §11.1: every declared difference of one Teacher's period, with its exact compared values. */
    private function findingsFor(int $teacherId,string $startUtc,string $endUtc,array $input):array{
        $findings=array();
        $period=$this->statementService->periodLessons($teacherId,$startUtc,$endUtc);
        $statements=array();
        foreach($this->statements->statementsFor($teacherId) as $statement)if((string)$statement->period_start_utc<$endUtc&&(string)$statement->period_end_utc>$startUtc)$statements[]=$statement;
        // Rate timeline: overlaps and gaps are reported per Teacher, never repaired.
        $teacherRates=$this->rates->ratesForTeacher($teacherId);
        try{FinanceRateIntegrity::timeline($teacherRates);}catch(\Throwable$e){$findings[]=array('finding_code'=>'teacher_rate_timeline_overlap','severity'=>'blocking','teacher_id'=>$teacherId);}
        $scopes=array();
        foreach($teacherRates as $rate)$scopes[(string)$rate->scope_kind.'|'.(int)$rate->course_scope_id][]=$rate;
        foreach($scopes as $rows){
            usort($rows,static fn($a,$b)=>strcmp((string)$a->effective_from,(string)$b->effective_from));
            for($index=1;$index<count($rows);$index++)if($rows[$index-1]->effective_until!==null&&(string)$rows[$index-1]->effective_until!==(string)$rows[$index]->effective_from)$findings[]=array('finding_code'=>'teacher_rate_timeline_gap','severity'=>'blocking','teacher_id'=>$teacherId,'rate_id'=>(int)$rows[$index]->id);
        }
        // §11.1: the open-ended tail. A per-scope next-interval comparison cannot see a timeline that
        // simply stops, so a Teacher whose last configured interval ended at or before the period is
        // reported too. The gap is reported, never repaired: no rate is invented for the period.
        $tail=FinanceRateIntegrity::uncoveredTail($teacherRates,$startUtc);
        if($tail['gap'])$findings[]=array('finding_code'=>'teacher_rate_timeline_gap','severity'=>'blocking','teacher_id'=>$teacherId,'rate_id'=>$tail['rate']===null?null:(int)$tail['rate']->id);
        foreach($period['active'] as $lessonId=>$context){
            $scope=array('teacher_id'=>$teacherId,'lesson_id'=>(int)$lessonId);
            $snapshot=$this->snapshots->byLesson((int)$lessonId);
            if(!$snapshot){$findings[]=$scope+array('finding_code'=>'snapshot_missing_for_lesson','severity'=>'blocking','observed_digest'=>FinanceIdempotency::evidence('anchor-'.(string)$context['occurrence_starts_at_utc']));continue;}
            $rate=$this->rates->byId((int)$snapshot->rate_id);
            if(!$rate||(int)$rate->rate_version!==(int)$snapshot->rate_version){$findings[]=$scope+array('finding_code'=>'rate_missing_for_snapshot','severity'=>'blocking','rate_id'=>$snapshot->rate_id===null?null:(int)$snapshot->rate_id);}
            try{FinanceSnapshotIntegrity::assertDigest($snapshot);}catch(\Throwable$e){$findings[]=$scope+array('finding_code'=>'snapshot_derivation_mismatch','severity'=>'blocking','snapshot_id'=>(int)$snapshot->id);}
            $correction=$this->snapshots->applicableCorrectionChecked((int)$snapshot->id);
            $evaluation=null;
            try{$evaluation=FinancePayabilityIntegrity::effective((int)$lessonId,$this->evaluations,$this->snapshots);}catch(\Throwable$e){$findings[]=$scope+array('finding_code'=>'payability_conflicts_with_delivery_fact','severity'=>'blocking','snapshot_id'=>(int)$snapshot->id);}
            if(!$evaluation)$findings[]=$scope+array('finding_code'=>'payability_pending','severity'=>'blocking','snapshot_id'=>(int)$snapshot->id);
            else{
                if((string)$evaluation->disposition==='pending')$findings[]=$scope+array('finding_code'=>'payability_pending','severity'=>'blocking','snapshot_id'=>(int)$snapshot->id,'evaluation_id'=>(int)$evaluation->id);
                if((string)$evaluation->disposition==='payable'&&$context['outcome']&&(string)($context['outcome']->remedy_class??'')==='academy_obligation')$findings[]=$scope+array('finding_code'=>'payability_conflicts_with_delivery_fact','severity'=>'blocking','evaluation_id'=>(int)$evaluation->id);
                if($evaluation->override_id!==null)$findings[]=$scope+array('finding_code'=>'override_applied','severity'=>'informational','evaluation_id'=>(int)$evaluation->id);
            }
            foreach($statements as $statement){
                $line=null;
                foreach($this->statements->lines((int)$statement->id) as $candidate)if((int)$candidate->lesson_id===(int)$lessonId)$line=$candidate;
                if((string)$statement->state==='issued'&&$line===null)$findings[]=array('finding_code'=>'lesson_missing_from_statement','severity'=>'blocking','teacher_id'=>$teacherId,'lesson_id'=>(int)$lessonId,'statement_id'=>(int)$statement->id);
                if($line===null)continue;
                $expected=$correction!==null?(int)$correction->corrected_derived_amount_minor:($snapshot->derived_amount_minor===null?0:(int)$snapshot->derived_amount_minor);
                $observed=(int)$line->line_amount_minor;
                $recomputed=(string)$line->disposition==='payable'
                    ?(int)$this->goldenHour->committedTotal((int)$lessonId,$expected,(string)$line->currency,(int)$snapshot->id,$correction===null?0:(int)$correction->id)['total_minor']
                    :0;
                if($recomputed!==$observed)$findings[]=array('finding_code'=>'line_amount_differs_from_recomputation','severity'=>'blocking','teacher_id'=>$teacherId,'lesson_id'=>(int)$lessonId,'statement_id'=>(int)$statement->id,'line_id'=>(int)$line->id,'expected_amount_minor'=>$recomputed,'observed_amount_minor'=>$observed);
                if($correction!==null&&(string)$statement->state==='issued')$findings[]=array('finding_code'=>'snapshot_corrected_after_issue','severity'=>'informational','teacher_id'=>$teacherId,'lesson_id'=>(int)$lessonId,'statement_id'=>(int)$statement->id,'line_id'=>(int)$line->id);
                $currentDelivery=$context['outcome']?(string)$context['outcome']->delivery_state:null;
                if((string)$statement->state==='issued'&&$currentDelivery!==($line->delivery_state===null?null:(string)$line->delivery_state))$findings[]=array('finding_code'=>'delivery_outcome_changed_after_issue','severity'=>'informational','teacher_id'=>$teacherId,'lesson_id'=>(int)$lessonId,'statement_id'=>(int)$statement->id,'line_id'=>(int)$line->id);
            }
        }
        // §10.4: a Lesson archived after issuance is reported, never silently removed from the issued set.
        foreach($period['archived'] as $lessonId)$findings[]=array('finding_code'=>'lesson_archived_after_issue','severity'=>'informational','teacher_id'=>$teacherId,'lesson_id'=>(int)$lessonId);
        // Statements: totals, derivation, currency, period overlap and a Lesson stated twice.
        $statedLesson=array();
        foreach($statements as $statement){
            try{FinanceStatementIntegrity::assertTotals((int)$statement->id,$this->statements,$this->snapshots,$this->evaluations);}
            catch(\Throwable$e){$code=(string)$e->getMessage();$findings[]=array('finding_code'=>FinanceRule::findingCode($code)?$code:'statement_derivation_mismatch','severity'=>'blocking','teacher_id'=>$teacherId,'statement_id'=>(int)$statement->id);}
            foreach($this->statements->lines((int)$statement->id) as $line){
                $lessonId=(int)$line->lesson_id;
                if(isset($statedLesson[$lessonId])&&$statedLesson[$lessonId]!==(int)$statement->id)$findings[]=array('finding_code'=>'lesson_stated_twice','severity'=>'blocking','teacher_id'=>$teacherId,'lesson_id'=>$lessonId,'statement_id'=>(int)$statement->id,'line_id'=>(int)$line->id);
                $statedLesson[$lessonId]=(int)$statement->id;
            }
            if((string)$statement->state==='issued'&&(int)$statement->pending_line_count>0)$findings[]=array('finding_code'=>'statement_totals_mismatch','severity'=>'blocking','teacher_id'=>$teacherId,'statement_id'=>(int)$statement->id);
        }
        foreach($statements as $left)foreach($statements as $right){
            if((int)$left->id>=(int)$right->id)continue;
            if(in_array((string)$left->state,array('draft','issued'),true)&&in_array((string)$right->state,array('draft','issued'),true)&&(string)$left->period_start_utc<(string)$right->period_end_utc&&(string)$right->period_start_utc<(string)$left->period_end_utc)$findings[]=array('finding_code'=>'statement_period_overlap','severity'=>'blocking','teacher_id'=>$teacherId,'statement_id'=>(int)$left->id);
        }
        // The controlled legacy comparison and the provider-evidence cross-check are visibility only.
        foreach((array)($input['legacy_comparison']??array()) as $comparison){
            $lessonId=(int)($comparison['lesson_id']??0);$legacy=FinanceSupport::amount($comparison['legacy_amount_minor']??null,'Exact integer legacy amount required');
            $snapshot=$lessonId>0?$this->snapshots->byLesson($lessonId):null;
            $platform=$snapshot===(null)?0:(int)$snapshot->derived_amount_minor;
            if($lessonId<1||$legacy!==$platform)$findings[]=array('finding_code'=>'legacy_flag_differs','severity'=>'informational','teacher_id'=>$teacherId,'lesson_id'=>$lessonId>0?$lessonId:null,'expected_amount_minor'=>$platform,'observed_amount_minor'=>$legacy);
        }
        foreach($this->unmatchedProviderEvidence($teacherId) as $evidenceId)$findings[]=array('finding_code'=>'provider_evidence_unmatched','severity'=>'informational','teacher_id'=>$teacherId,'observed_digest'=>FinanceIdempotency::evidence('provider-evidence-'.$evidenceId));
        return $findings;
    }

    /** §11.1 `providerEvidenceCrossCheck`: recorded evidence whose processing state is not `accepted`. */
    private function unmatchedProviderEvidence(int $teacherId):array{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        return array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT evidence.id FROM {$p}commercial_payment_evidence evidence WHERE evidence.processing_state<>'accepted' AND evidence.offer_id IN (SELECT offer.id FROM {$p}commercial_offers offer WHERE offer.teacher_id=%d) ORDER BY evidence.id LIMIT 50",$teacherId)));
    }
    /**
     * §15.3/§11.2/§14.1: an identical replay converges on the recorded result — and only after that row
     * has been re-loaded under the held root and re-proved.
     *
     * A replayed `run` must exist, still reproduce its recorded period and scope, still carry the state
     * its command row recorded, and still pass the §11.2 run/finding proof including the recomputed
     * findings digest. A replayed `resolve_exception` must name an exception that is still resolved and
     * still carries its resolution evidence. Both operations re-prove their exact typed result shape
     * first — a `run` records `result_run_id` alone and a `resolve_exception` records `result_exception_id`
     * alone — so a secondary typed result a corrupted command row smuggled onto the other operation fails
     * closed, and every required reference is cross-linked (the run selector names the run it recorded,
     * the exception selector names the exception a resolution recorded). A missing or mismatched result
     * fails closed (`upstream_aggregate_invalid` for a corrupt recorded shape, `command_replay_conflict`
     * for a result that no longer matches the command) and preserves the original command row.
     */
    private function replay(object $row,string $payload,string $operation,int $evidenceBatchRunId=0):array{
        if(!hash_equals((string)$row->command_payload_digest,$payload)||(string)$row->operation!==$operation)throw new FinanceRefusalException('command_replay_conflict','A materially different replay is refused and the original record is preserved');
        FinanceSupport::assertReplayState($row,$operation);
        FinanceSupport::assertReplayResultShape($row,'finance_reconciliation_commands',$operation);
        if($operation==='run'){
            $run=FinanceSupport::replayResultRow((int)$row->result_run_id,fn(int $id)=>$this->reconciliation->runById($id,true),array(
                'teacher_id'=>$row->teacher_id===null?null:(int)$row->teacher_id,
            ),'finance_reconciliation_runs');
            if($row->run_id===null||(int)$row->run_id!==(int)$run->id)throw new FinanceRefusalException('command_replay_conflict','The recorded run selector no longer names the run the command recorded as its result');
            if($row->exception_id!==null)throw new FinanceRefusalException('command_replay_conflict','The recorded run carries an exception selector its own operation never records');
            if((string)$run->state!==(string)$row->result_state)throw new FinanceRefusalException('command_replay_conflict','The recorded reconciliation run no longer carries the outcome state its command recorded');
            $findings=$this->reconciliation->findings((int)$run->id);
            FinanceReconciliationIntegrity::assertRun($run,$findings);
            $ordered=array();
            foreach($findings as $finding)$ordered[]=array(
                'finding_code'=>(string)$finding->finding_code,'severity'=>(string)$finding->severity,
                'lesson_id'=>$finding->lesson_id===null?null:(int)$finding->lesson_id,
                'expected_amount_minor'=>$finding->expected_amount_minor===null?null:(int)$finding->expected_amount_minor,
                'observed_amount_minor'=>$finding->observed_amount_minor===null?null:(int)$finding->observed_amount_minor,
                'expected_digest'=>$finding->expected_digest===null?null:(string)$finding->expected_digest,
                'observed_digest'=>$finding->observed_digest===null?null:(string)$finding->observed_digest,
            );
            if(!hash_equals((string)$run->findings_digest,FinanceReconciliationIntegrity::findingsDigest($ordered)))throw new FinanceRefusalException('upstream_aggregate_invalid','The replayed reconciliation run no longer reproduces its recorded findings digest');
            FinanceSupport::assertReplayPayload((string)$row->command_payload_digest,array('start'=>(string)$run->period_start_utc,'end'=>(string)$run->period_end_utc,'teacher_id'=>$run->teacher_id===null?null:(int)$run->teacher_id,'operation'=>'run'),'finance_reconciliation_runs');
            return array('run_id'=>(int)$run->id,'exception_id'=>null,'recorded'=>true,'idempotent'=>true,'command_id'=>(int)$row->id);
        }
        $exception=FinanceSupport::replayResultRow((int)$row->result_exception_id,fn(int $id)=>$this->reconciliation->exceptionById($id,true),array(
            'teacher_id'=>$row->teacher_id===null?null:(int)$row->teacher_id,
        ),'finance_exceptions');
        if($row->exception_id===null||(int)$row->exception_id!==(int)$exception->id)throw new FinanceRefusalException('command_replay_conflict','The recorded exception selector no longer names the exception the command recorded as its result');
        if($row->run_id!==null)throw new FinanceRefusalException('command_replay_conflict','The recorded resolution carries a run selector its own operation never records');
        if((string)$exception->state!=='resolved'||$exception->resolved_at===null||$exception->resolved_by===null)throw new FinanceRefusalException('command_replay_conflict','A replayed exception resolution names an exception that never recorded its resolution evidence');
        $replayFacts=array('exception_id'=>(int)$exception->id,'operation'=>'resolve_exception');
        if($evidenceBatchRunId>0)$replayFacts['evidence_batch_run_id']=$evidenceBatchRunId;
        FinanceSupport::assertReplayPayload((string)$row->command_payload_digest,$replayFacts,'finance_exceptions');
        if($evidenceBatchRunId>0){
            $batch=$this->reconciliation->batchRunById($evidenceBatchRunId,true);
            $period=self::batchRunPeriod($batch);
            if(!$batch||(string)$batch->state!=='completed'||$period===null||!self::batchRunRecordedSnapshotGap($batch,(int)($exception->teacher_id??0))||!str_contains((string)($exception->resolution_note??''),'batch_run='.$evidenceBatchRunId)){
                throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution no longer names its authoritative batch-run evidence');
            }
            global $wpdb;$p=$wpdb->prefix.'dzn_';$wpdb->last_error='';
            $teacherId=(int)($exception->teacher_id??0);
            if($teacherId<1)throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution no longer names a Teacher exception');
            // Load the exact command-bound durable evidence row, never a "latest" row.
            $evidenceKey=hash('sha256','evidence:'.FinanceIdempotency::auditKey((string)$row->command_key_digest,'finance_exceptions',(int)$exception->id));
            $evidenceDetail=$wpdb->get_var($wpdb->prepare("SELECT safe_detail FROM {$p}platform_audit_events WHERE idempotency_key=%s AND aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='lessonless_resolution_evidence'",$evidenceKey,(int)$exception->id));
            if($wpdb->last_error!==''||!is_string($evidenceDetail))throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution no longer has its command-bound durable period evidence record');
            $evidence=json_decode($evidenceDetail,true);
            if(!is_array($evidence)||json_last_error()!==JSON_ERROR_NONE)throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution durable period evidence is malformed');
            $digest=(string)($evidence['evidence_digest']??'');
            if((int)($evidence['exception_id']??0)!==(int)$exception->id||(int)($evidence['teacher_id']??0)!==$teacherId||(int)($evidence['batch_run_id']??0)!==$evidenceBatchRunId||preg_match('/^[a-f0-9]{64}$/D',$digest)!==1||!is_array($evidence['periods']??null)||$evidence['periods']===array()||!array_is_list($evidence['periods'])){
                throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution no longer matches its durable period evidence record');
            }
            $replayPeriods=array();$periodKeys=array();$selectedMapped=false;
            foreach((array)$evidence['periods'] as $storedPeriod){
                if(!is_array($storedPeriod))throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution period evidence is malformed');
                foreach(array('period_start','period_end','batch_run_ids','active_lessons','archived_lessons','payable_lessons','non_payable_lessons','pending_lessons') as $requiredKey){
                    if(!array_key_exists($requiredKey,$storedPeriod))throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution period evidence is incomplete');
                }
                $start=(string)$storedPeriod['period_start'];$end=(string)$storedPeriod['period_end'];
                if(!FinanceRule::utc($start)||!FinanceRule::utc($end)||$end<=$start)throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution period bounds are invalid');
                $runIds=$storedPeriod['batch_run_ids'];
                if(!is_array($runIds)||$runIds===array()||!array_is_list($runIds))throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution batch-run evidence is malformed');
                $normalisedRunIds=array();
                foreach($runIds as $runId){
                    if(!is_int($runId)||$runId<1)throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution batch-run id is invalid');
                    $normalisedRunIds[]=$runId;
                    if($runId===$evidenceBatchRunId)$selectedMapped=true;
                }
                $sortedRunIds=$normalisedRunIds;sort($sortedRunIds,SORT_NUMERIC);
                if($sortedRunIds!==$normalisedRunIds||count(array_unique($normalisedRunIds))!==count($normalisedRunIds))throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution batch-run set is not canonical');
                $counts=array();
                foreach(array('active_lessons','archived_lessons','payable_lessons','non_payable_lessons','pending_lessons') as $countKey){
                    if(!is_int($storedPeriod[$countKey])||$storedPeriod[$countKey]<0)throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution preview count is malformed');
                    $counts[$countKey]=$storedPeriod[$countKey];
                }
                if($counts['active_lessons']<1||$counts['pending_lessons']!==0||$counts['active_lessons']!==$counts['payable_lessons']+$counts['non_payable_lessons']+$counts['pending_lessons']){
                    throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution preview counts are not a clean evidence set');
                }
                $periodKey=$start.'..'.$end;
                if(isset($periodKeys[$periodKey]))throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution repeats a period');
                $periodKeys[$periodKey]=true;
                $replayPeriods[]=array('period_start'=>$start,'period_end'=>$end,'batch_run_ids'=>$normalisedRunIds,'preview'=>$counts);
            }
            $orderedPeriodKeys=array_keys($periodKeys);sort($orderedPeriodKeys,SORT_STRING);
            if($orderedPeriodKeys!==array_keys($periodKeys)||!$selectedMapped)throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution period set is not canonical');
            $recomputed=$this->lessonlessEvidenceDigest((int)$exception->id,$teacherId,$evidenceBatchRunId,$replayPeriods);
            if(!hash_equals($digest,$recomputed))throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution no longer reproduces its recorded period digest');
            $expectedAudit='batch_run='.$evidenceBatchRunId.';periods='.count($replayPeriods).';evidence_digest='.$digest;
            $auditKey=FinanceIdempotency::auditKey((string)$row->command_key_digest,'finance_exceptions',(int)$exception->id);
            $auditDetail=$wpdb->get_var($wpdb->prepare("SELECT safe_detail FROM {$p}platform_audit_events WHERE idempotency_key=%s AND aggregate_type='finance_exceptions' AND aggregate_id=%d AND event_type='resolve_exception'",$auditKey,(int)$exception->id));
            if($wpdb->last_error!==''||!is_string($auditDetail)||$auditDetail!==$expectedAudit)throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution no longer matches its bounded audit evidence');
            $note=(string)($exception->resolution_note??'');
            $suffix=' [batch_run='.$evidenceBatchRunId.';periods='.count($replayPeriods).';evidence='.substr($digest,0,16).']';
            if(!mb_check_encoding($note,'UTF-8')||mb_strlen($note)>190||!str_ends_with($note,$suffix))throw new FinanceRefusalException('command_replay_conflict','A replayed lessonless resolution note no longer matches its durable evidence digest');
        }
        return array('run_id'=>null,'exception_id'=>(int)$exception->id,'recorded'=>true,'idempotent'=>true,'command_id'=>(int)$row->id);
    }
}
