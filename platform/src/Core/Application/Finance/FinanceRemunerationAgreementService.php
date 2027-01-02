<?php
namespace Delnavazan\Platform\Core\Application\Finance;

use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceRemunerationAgreementIntegrity;
use Delnavazan\Platform\Core\Infrastructure\Repository\FinanceRemunerationAgreementRepository;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * ORP-FIN-016 / ORP-REM-058: effective-dated, audited Student+Teacher (+Course) remuneration agreements.
 *
 * An agreement may set an agreed base rate and/or suppress or override the golden-hour bonus for one
 * exact Student and Teacher (optionally one Course). It is never teacher-wide: every row carries a real
 * Student and the scope vocabulary admits only `student_teacher` and `student_teacher_course`. Recorded
 * agreements are append-only history; a successor closes and supersedes its predecessor atomically, and
 * a backdated agreement may never rewrite an instant a committed Lesson snapshot already locked. No
 * snapshot, statement or paid remuneration row is ever mutated by this authority.
 */
final class FinanceRemunerationAgreementService {
    private const CAPABILITY='dzn_manage_teacher_rates';

    public function __construct(private ?FinanceRemunerationAgreementRepository $agreements=null,private ?FinanceFacts $facts=null){
        $this->agreements??=new FinanceRemunerationAgreementRepository();
        $this->facts??=new FinanceFacts();
    }

    /** Record one effective-dated agreement version for an exact Student+Teacher (+Course) scope. */
    public function record(int $studentId,int $teacherId,array $input,string $rawKey):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $scopeKind=(string)($input['scope_kind']??'');
        $courseScopeId=(int)($input['course_scope_id']??0);
        if($scopeKind==='')$scopeKind=$courseScopeId>0?'student_teacher_course':'student_teacher';
        $rawAmount=$input['base_rate_amount_minor']??null;
        $hasBase=$rawAmount!==null&&$rawAmount!=='';
        try{$baseAmount=$hasBase?FinanceSupport::amount($rawAmount,'Exact integer base-rate amount required'):null;}
        catch(\InvalidArgumentException){throw new FinanceRefusalException('finance_amount_not_exact','An agreed base rate must be a positive exact amount',array('teacher_id'=>$teacherId));}
        $rawCurrency=trim((string)($input['base_rate_currency']??''));
        $baseCurrency=$rawCurrency===''?null:strtoupper($rawCurrency);
        $treatment=(string)($input['golden_hour_treatment']??'inherit');
        $rawPoints=$input['golden_hour_basis_points']??null;
        $points=$rawPoints===null||$rawPoints===''?null:(
            is_int($rawPoints)?$rawPoints:(
                is_string($rawPoints)&&preg_match('/^\d{1,5}$/D',trim($rawPoints))===1?(int)trim($rawPoints):$rawPoints
            )
        );
        $effectiveFrom=trim((string)($input['effective_from']??''));
        $payload=FinanceSupport::payload(self::recordFacts($studentId,$teacherId,$scopeKind,$courseScopeId,$baseAmount,$baseCurrency,$treatment,$points,$effectiveFrom));
        $command=array('command_domain'=>FinanceRule::DOMAIN,'operation'=>'record','command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>$studentId,'teacher_id'=>$teacherId,'agreement_id'=>null,'scope_kind'=>$scopeKind,'course_scope_id'=>$courseScopeId,'result_state'=>FinanceRule::commandSuccessState('record'),'result_agreement_id'=>null,'reason_code'=>null,'created_at'=>$now,'created_by'=>$actor);
        $lock=static fn()=>FinanceSupport::lockTeacherRoot($teacherId,$actor);
        return FinanceSupport::runCommand($lock,'finance_remuneration_agreement_commands',$command,function()use($studentId,$teacherId,$scopeKind,$courseScopeId,$hasBase,$baseAmount,$baseCurrency,$treatment,$points,$effectiveFrom,$input,$actor,$now,$payload,$digest,&$command){
            if($studentId<1||$teacherId<1)throw new FinanceRefusalException('finance_parent_not_live','A remuneration agreement names an existing Student and Teacher',array('teacher_id'=>$teacherId));
            if(!FinanceRule::member($scopeKind,FinanceRule::REMUNERATION_AGREEMENT_SCOPE_KINDS))throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A remuneration agreement scope is one of the declared Student-scoped kinds',array('teacher_id'=>$teacherId));
            if(!FinanceRule::remunerationScopeValid($scopeKind,$courseScopeId))throw new FinanceRefusalException('rate_scope_violation','A remuneration agreement is scoped to a Student and Teacher, optionally one Course; a teacher-wide exclusion is never allowed',array('teacher_id'=>$teacherId));
            $this->facts->teacher($teacherId,true);
            $student=$this->facts->student($studentId,true);
            if(!$student||($student->archived_at??null)!==null||(string)($student->status??'')==='archived')throw new FinanceRefusalException('finance_parent_not_live','The Student for this remuneration agreement is not live',array('teacher_id'=>$teacherId));
            if($scopeKind==='student_teacher_course')$this->facts->course($courseScopeId);
            if(!FinanceRule::member($treatment,FinanceRule::GOLDEN_HOUR_TREATMENTS))throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','The golden-hour treatment is inherit, suppress or override',array('teacher_id'=>$teacherId));
            if($effectiveFrom===''||!FinanceRule::utc($effectiveFrom))throw new FinanceRefusalException('finance_policy_effective_from_missing','An agreement always records its effective instant',array('teacher_id'=>$teacherId));
            if($hasBase){
                if($baseAmount===null||$baseAmount<1)throw new FinanceRefusalException('finance_amount_not_exact','An agreed base rate must be a positive exact amount',array('teacher_id'=>$teacherId));
                if($baseCurrency===null||preg_match('/^[A-Z]{3}$/D',(string)$baseCurrency)!==1)throw new FinanceRefusalException('finance_amount_not_exact','An explicit ISO-4217 currency is required with an agreed base rate',array('teacher_id'=>$teacherId));
            }elseif($baseCurrency!==null)throw new FinanceRefusalException('finance_amount_not_exact','An agreed base-rate amount is required with its currency',array('teacher_id'=>$teacherId));
            if($treatment==='override'){
                if(!is_int($points)||$points<0||$points>10000)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A golden-hour override records exact basis points from 0 to 10000',array('teacher_id'=>$teacherId));
            }elseif($points!==null)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','Golden-hour basis points belong only to an override treatment',array('teacher_id'=>$teacherId));
            if($existing=$this->agreements->command($digest))return $this->replay($existing,$payload,'record');
            $this->assertIntervalFree($studentId,$teacherId,$scopeKind,$courseScopeId,$effectiveFrom);
            foreach($this->agreements->lockedSnapshots($teacherId,$studentId) as $snapshot){
                if((string)$snapshot->snapshot_instant_utc<$effectiveFrom)continue;
                if($scopeKind==='student_teacher'||(int)$snapshot->course_id===$courseScopeId)throw new FinanceRefusalException('rate_effective_from_precedes_snapshot','An agreement is never recorded over an instant a committed Lesson snapshot has already locked',array('teacher_id'=>$teacherId));
            }
            $proof=FinanceSupport::evidence($input);
            $predecessor=$this->agreements->liveForScope($studentId,$teacherId,$scopeKind,$courseScopeId,true);
            $version=$this->agreements->maxVersion($studentId,$teacherId,$scopeKind,$courseScopeId)+1;
            $moved=null;
            if($predecessor){
                $moved=(int)$predecessor->id;
                $predecessorEnd=$predecessor->effective_until===null?null:(string)$predecessor->effective_until;
                if($predecessorEnd!==null&&$predecessorEnd>$effectiveFrom)throw new FinanceRefusalException('teacher_rate_timeline_overlap','Two intervals of one remuneration agreement scope may not overlap',array('teacher_id'=>$teacherId));
                $sequence=$this->agreements->eventCount($moved)+1;
                if($predecessorEnd===null){
                    if($this->agreements->closeInterval($moved,$effectiveFrom,$now)!==1)throw new FinanceRefusalException('teacher_rate_state_not_resolvable','The successor could not close its predecessor\'s open interval',array('teacher_id'=>$teacherId));
                    $this->insertEvent($moved,$sequence,'closed','active','active',$effectiveFrom,'operator_decision',$proof,$now,$actor);
                    $sequence++;
                }
                if($this->agreements->moveStatus($moved,'active','superseded',$now)!==1)throw new FinanceRefusalException('teacher_rate_state_not_resolvable','The supersession lost its compare-and-swap against the predecessor\'s live status',array('teacher_id'=>$teacherId));
                $this->insertEvent($moved,$sequence,'superseded','active','superseded',$predecessorEnd??$effectiveFrom,'operator_decision',$proof,$now,$actor);
                FinanceSupport::audit('finance_remuneration_agreements',$moved,'supersede',$actor,$digest,null,$now,null);
            }
            $agreementId=$this->agreements->insertAgreement(array(
                'uid'=>Identifier::uid(),'reference_code'=>null,'student_id'=>$studentId,'teacher_id'=>$teacherId,
                'scope_kind'=>$scopeKind,'course_scope_id'=>$courseScopeId,
                'base_rate_amount_minor'=>$baseAmount,'base_rate_currency'=>$baseCurrency,
                'golden_hour_treatment'=>$treatment,'golden_hour_basis_points'=>$points,
                'effective_from'=>$effectiveFrom,'effective_until'=>null,'status'=>'active','reason_code'=>null,
                'evidence_channel'=>$proof['channel'],'evidence_reference_digest'=>$proof['digest'],'evidence_at'=>$proof['at'],
                'agreement_version'=>$version,'active_slot'=>1,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,'updated_at'=>$now,
            ));
            $this->insertEvent($agreementId,1,'recorded',null,'active',null,'operator_decision',$proof,$now,$actor);
            FinanceSupport::audit('finance_remuneration_agreements',$agreementId,'record',$actor,$digest,null,$now,null);
            $command['result_agreement_id']=$agreementId;
            $commandId=$this->agreements->insertCommand($command);
            return array('agreement_id'=>$agreementId,'student_id'=>$studentId,'teacher_id'=>$teacherId,'agreement_version'=>$version,'scope_kind'=>$scopeKind,'course_scope_id'=>$courseScopeId,'base_rate_amount_minor'=>$baseAmount,'base_rate_currency'=>$baseCurrency,'golden_hour_treatment'=>$treatment,'golden_hour_basis_points'=>$points,'effective_from'=>$effectiveFrom,'superseded_agreement_id'=>$moved,'recorded'=>true,'command_id'=>$commandId);
        });
    }

    /** Close the exclusive end of one agreement interval once; historical rows are never rewritten. */
    public function close(int $agreementId,string $effectiveUntil,array $input,string $rawKey):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $hint=$this->agreements->byId($agreementId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The remuneration agreement row does not exist');
        $studentId=(int)$hint->student_id;$teacherId=(int)$hint->teacher_id;
        $effectiveUntil=trim($effectiveUntil);
        $payload=FinanceSupport::payload(array('agreement_id'=>$agreementId,'effective_until'=>$effectiveUntil,'operation'=>'close'));
        $command=array('command_domain'=>FinanceRule::DOMAIN,'operation'=>'close','command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>$studentId,'teacher_id'=>$teacherId,'agreement_id'=>$agreementId,'scope_kind'=>(string)$hint->scope_kind,'course_scope_id'=>(int)$hint->course_scope_id,'result_state'=>FinanceRule::commandSuccessState('close'),'result_agreement_id'=>$agreementId,'reason_code'=>null,'created_at'=>$now,'created_by'=>$actor);
        $lock=static fn()=>FinanceSupport::lockTeacherRoot($teacherId,$actor);
        return FinanceSupport::runCommand($lock,'finance_remuneration_agreement_commands',$command,function()use($agreementId,$effectiveUntil,$actor,$now,$payload,$digest,$input,&$command){
            if($existing=$this->agreements->command($digest))return $this->replay($existing,$payload,'close');
            $row=$this->agreements->byId($agreementId,true);
            if(!$row||$row->effective_until!==null)throw new FinanceRefusalException('teacher_rate_state_not_resolvable','An agreement interval is only ever closed once');
            if(!FinanceRule::utc($effectiveUntil)||$effectiveUntil<=(string)$row->effective_from)throw new FinanceRefusalException('teacher_rate_timeline_overlap','A closure must be strictly later than the agreement interval start');
            $this->assertNoLockedCoverageLoss($row,$effectiveUntil);
            $this->assertBoundFree((int)$row->student_id,(int)$row->teacher_id,(string)$row->scope_kind,(int)$row->course_scope_id,(string)$row->effective_from,$effectiveUntil,$agreementId);
            $proof=FinanceSupport::evidence($input);
            if($this->agreements->closeInterval($agreementId,$effectiveUntil,$now)!==1)throw new FinanceRefusalException('teacher_rate_state_not_resolvable','The closure lost its compare-and-swap');
            $this->insertEvent($agreementId,$this->agreements->eventCount($agreementId)+1,'closed',(string)$row->status,(string)$row->status,$effectiveUntil,'operator_decision',$proof,$now,$actor);
            FinanceSupport::audit('finance_remuneration_agreements',$agreementId,'close',$actor,$digest,null,$now,null);
            $commandId=$this->agreements->insertCommand($command);
            return array('agreement_id'=>$agreementId,'effective_until'=>$effectiveUntil,'closed'=>true,'command_id'=>$commandId);
        });
    }

    /** Retract an agreement version; historical snapshots and recorded golden details stay untouched. */
    public function withdraw(int $agreementId,array $input,string $rawKey):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $actor=FinanceSupport::actor();$now=FinanceSupport::now();$digest=FinanceSupport::key($rawKey);
        $hint=$this->agreements->byId($agreementId);
        if(!$hint)throw new FinanceRefusalException('finance_parent_not_live','The remuneration agreement row does not exist');
        $studentId=(int)$hint->student_id;$teacherId=(int)$hint->teacher_id;
        $reason=FinanceSupport::operatorReason($input);
        $payload=FinanceSupport::payload(array('agreement_id'=>$agreementId,'reason'=>$reason,'operation'=>'withdraw'));
        $command=array('command_domain'=>FinanceRule::DOMAIN,'operation'=>'withdraw','command_key_digest'=>$digest,'command_payload_digest'=>$payload,'student_id'=>$studentId,'teacher_id'=>$teacherId,'agreement_id'=>$agreementId,'scope_kind'=>(string)$hint->scope_kind,'course_scope_id'=>(int)$hint->course_scope_id,'result_state'=>FinanceRule::commandSuccessState('withdraw'),'result_agreement_id'=>$agreementId,'reason_code'=>$reason,'created_at'=>$now,'created_by'=>$actor);
        $lock=static fn()=>FinanceSupport::lockTeacherRoot($teacherId,$actor);
        return FinanceSupport::runCommand($lock,'finance_remuneration_agreement_commands',$command,function()use($agreementId,$actor,$now,$payload,$digest,$input,&$command,$reason){
            if($existing=$this->agreements->command($digest))return $this->replay($existing,$payload,'withdraw');
            $row=$this->agreements->byId($agreementId,true);
            if(!$row||(string)$row->status!=='active'||(int)$row->active_slot!==1)throw new FinanceRefusalException('teacher_rate_state_not_resolvable','Only the active agreement version may be withdrawn');
            $proof=FinanceSupport::evidence($input);
            $closeAt=$row->effective_until===null?max($now,(string)$row->effective_from):(string)$row->effective_until;
            if($row->effective_until===null){
                $this->assertNoLockedCoverageLoss($row,$closeAt);
                $this->assertBoundFree((int)$row->student_id,(int)$row->teacher_id,(string)$row->scope_kind,(int)$row->course_scope_id,(string)$row->effective_from,$closeAt,$agreementId);
                if($this->agreements->closeInterval($agreementId,$closeAt,$now)!==1)throw new FinanceRefusalException('teacher_rate_state_not_resolvable','The retraction closure lost its compare-and-swap');
            }
            $cutoff=min($closeAt,max($now,(string)$row->effective_from));
            $from=(string)$row->status;
            if($this->agreements->moveStatus($agreementId,$from,'withdrawn',$now)!==1)throw new FinanceRefusalException('teacher_rate_state_not_resolvable','The withdrawal lost its compare-and-swap');
            $this->insertEvent($agreementId,$this->agreements->eventCount($agreementId)+1,'withdrawn',$from,'withdrawn',$cutoff,$reason,$proof,$now,$actor);
            FinanceSupport::audit('finance_remuneration_agreements',$agreementId,'withdraw',$actor,$digest,$reason,$now,null);
            $commandId=$this->agreements->insertCommand($command);
            return array('agreement_id'=>$agreementId,'withdrawn'=>true,'command_id'=>$commandId);
        });
    }

    /**
     * Resolve the one agreement covering a Student+Teacher (+Course) instant.
     *
     * A course-scoped exception outranks a Student+Teacher scope; no agreement is a normal fallback to
     * the canonical teacher rate and global golden-hour policy, never a gap or a fabricated amount.
     *
     * @return array{resolved:bool,agreement:?object,reason:?string}
     */
    public function resolveFor(int $studentId,int $teacherId,int $courseId,string $instantUtc,bool $lock=false):array{
        if(!FinanceRule::utc($instantUtc))throw new \InvalidArgumentException('Valid UTC instant required');
        if($studentId<1||$teacherId<1)return array('resolved'=>false,'agreement'=>null,'reason'=>null);
        $rows=$this->agreements->covering($studentId,$teacherId,$courseId,$instantUtc,$lock);
        foreach($rows as $row)FinanceRemunerationAgreementIntegrity::validate($row);
        // A withdrawal ends future resolution at its recorded withdrawal instant while preserving the
        // historical coverage before it. The agreement row's closed interval is never rewritten; the
        // appended withdrawn event is the authority for the end of withdrawn coverage. Eligibility is
        // resolved before specificity so a withdrawn course exception cannot shadow an active
        // Student+Teacher agreement at the same instant.
        $eligible=array();
        foreach($rows as $row){
            if((string)$row->status==='withdrawn'){
                $withdrawnAt=$this->agreements->withdrawnAt((int)$row->id);
                if($withdrawnAt===null||!FinanceRemunerationAgreementIntegrity::covers($row,$instantUtc,$withdrawnAt))continue;
            }
            $eligible[]=$row;
        }
        $course=array_values(array_filter($eligible,static fn($row)=>(string)$row->scope_kind==='student_teacher_course'&&(int)$row->course_scope_id===$courseId));
        $student=array_values(array_filter($eligible,static fn($row)=>(string)$row->scope_kind==='student_teacher'));
        $winning=$course!==array()?$course:$student;
        if($winning===array())return array('resolved'=>false,'agreement'=>null,'reason'=>null);
        if(count($winning)>1)throw new FinanceRefusalException('ambiguous_teacher_rate','Two eligible remuneration agreements cover one instant at the winning specificity',array('teacher_id'=>$teacherId));
        return array('resolved'=>true,'agreement'=>$winning[0],'reason'=>null);
    }

    /** Read-only timeline of every agreement version recorded for one Teacher. */
    public function timeline(int $teacherId):array{
        if(!current_user_can('dzn_view_finance_authority')&&!current_user_can(self::CAPABILITY))throw new \RuntimeException('Unauthorized');
        $rows=$this->agreements->agreementsForTeacher($teacherId);
        FinanceRemunerationAgreementIntegrity::timeline($rows);
        $out=array();
        foreach($rows as $row)$out[]=array(
            'agreement_id'=>(int)$row->id,'agreement_version'=>(int)$row->agreement_version,
            'student_id'=>(int)$row->student_id,'teacher_id'=>(int)$row->teacher_id,
            'scope_kind'=>(string)$row->scope_kind,'course_scope_id'=>(int)$row->course_scope_id,
            'base_rate_amount_minor'=>$row->base_rate_amount_minor===null?null:(int)$row->base_rate_amount_minor,
            'base_rate_currency'=>$row->base_rate_currency===null?null:(string)$row->base_rate_currency,
            'golden_hour_treatment'=>(string)$row->golden_hour_treatment,
            'golden_hour_basis_points'=>$row->golden_hour_basis_points===null?null:(int)$row->golden_hour_basis_points,
            'effective_from'=>(string)$row->effective_from,
            'effective_until'=>$row->effective_until===null?null:(string)$row->effective_until,
            'status'=>(string)$row->status,'active_slot'=>$row->active_slot===null?null:(int)$row->active_slot,
        );
        return array('teacher_id'=>$teacherId,'agreements'=>$out);
    }

    private function insertEvent(int $agreementId,int $sequence,string $eventType,?string $fromStatus,string $toStatus,?string $effectiveUntil,string $reasonCode,array $proof,string $now,int $actor):void{
        $this->agreements->insertEvent(array(
            'uid'=>Identifier::uid(),'agreement_id'=>$agreementId,'event_sequence'=>$sequence,'event_type'=>$eventType,
            'from_status'=>$fromStatus,'to_status'=>$toStatus,'effective_until'=>$effectiveUntil,'reason_code'=>$reasonCode,
            'evidence_channel'=>$proof['channel'],'evidence_reference_digest'=>$proof['digest'],'evidence_at'=>$proof['at'],
            'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor,
        ));
    }

    private static function recordFacts(int $studentId,int $teacherId,string $scopeKind,int $courseScopeId,?int $baseAmount,?string $baseCurrency,string $treatment,mixed $points,string $effectiveFrom):array{
        return array('student_id'=>$studentId,'teacher_id'=>$teacherId,'scope_kind'=>$scopeKind,'course_scope_id'=>$courseScopeId,'base_rate_amount_minor'=>$baseAmount,'base_rate_currency'=>$baseCurrency,'golden_hour_treatment'=>$treatment,'golden_hour_basis_points'=>$points,'effective_from'=>$effectiveFrom);
    }

    private function replay(object $row,string $payload,string $operation):array{
        if(!hash_equals((string)$row->command_payload_digest,$payload)||(string)$row->operation!==$operation)throw new FinanceRefusalException('command_replay_conflict','A materially different replay is refused and the original record is preserved');
        FinanceSupport::assertReplayState($row,$operation);
        FinanceSupport::assertReplayResultShape($row,'finance_remuneration_agreement_commands',$operation);
        $agreement=FinanceSupport::replayResultRow((int)$row->result_agreement_id,fn(int $id)=>$this->agreements->byId($id,true),array(
            'student_id'=>(int)$row->student_id,'teacher_id'=>(int)$row->teacher_id,
            'scope_kind'=>(string)$row->scope_kind,'course_scope_id'=>(int)$row->course_scope_id,
        ),'finance_remuneration_agreements');
        FinanceRemunerationAgreementIntegrity::validate($agreement);
        if($operation==='record')FinanceSupport::assertReplayPayload((string)$row->command_payload_digest,self::recordFacts(
            (int)$agreement->student_id,(int)$agreement->teacher_id,(string)$agreement->scope_kind,(int)$agreement->course_scope_id,
            $agreement->base_rate_amount_minor===null?null:(int)$agreement->base_rate_amount_minor,
            $agreement->base_rate_currency===null?null:(string)$agreement->base_rate_currency,
            (string)$agreement->golden_hour_treatment,
            $agreement->golden_hour_basis_points===null?null:(int)$agreement->golden_hour_basis_points,
            (string)$agreement->effective_from
        ),'finance_remuneration_agreements');
        if($operation==='close'){
            if($agreement->effective_until===null)throw new FinanceRefusalException('command_replay_conflict','A replayed agreement closure names an interval that is still open');
            FinanceSupport::assertReplayPayload((string)$row->command_payload_digest,array('agreement_id'=>(int)$agreement->id,'effective_until'=>(string)$agreement->effective_until,'operation'=>'close'),'finance_remuneration_agreements');
        }
        if($operation==='withdraw'){
            if((string)$agreement->status!=='withdrawn')throw new FinanceRefusalException('command_replay_conflict','A replayed agreement withdrawal names an agreement that is not withdrawn');
            FinanceSupport::assertReplayPayload((string)$row->command_payload_digest,array('agreement_id'=>(int)$agreement->id,'reason'=>(string)$row->reason_code,'operation'=>'withdraw'),'finance_remuneration_agreements');
        }
        return array('agreement_id'=>(int)$agreement->id,'result_state'=>(string)$row->result_state,'recorded'=>true,'idempotent'=>true,'command_id'=>(int)$row->id);
    }

    /** A closure or withdrawal may never stop covering an instant a committed Lesson snapshot already locked. */
    private function assertNoLockedCoverageLoss(object $row,string $newEnd):void{
        $start=(string)$row->effective_from;
        $oldEnd=$row->effective_until===null?null:(string)$row->effective_until;
        $scopeMatches=(string)$row->scope_kind==='student_teacher';
        foreach($this->agreements->lockedSnapshots((int)$row->teacher_id,(int)$row->student_id) as $snapshot){
            $instant=(string)$snapshot->snapshot_instant_utc;
            if($instant<$start)continue;
            if($oldEnd!==null&&$instant>=$oldEnd)continue;
            if(!$scopeMatches&&(int)$snapshot->course_id!==(int)$row->course_scope_id)continue;
            if($instant>=$newEnd)throw new FinanceRefusalException('rate_effective_from_precedes_snapshot','An agreement closure is never recorded over an instant a committed Lesson snapshot already locked',array('teacher_id'=>(int)$row->teacher_id));
        }
    }

    private function assertIntervalFree(int $studentId,int $teacherId,string $scopeKind,int $courseScopeId,string $effectiveFrom):void{
        foreach($this->agreements->agreementsForScope($studentId,$teacherId,$scopeKind,$courseScopeId) as $row){
            if(TeacherRateIntervalRule::conflicts($effectiveFrom,null,$row))throw new FinanceRefusalException('teacher_rate_timeline_overlap','Two intervals of one remuneration agreement scope may not overlap',array('teacher_id'=>$teacherId));
        }
    }

    private function assertBoundFree(int $studentId,int $teacherId,string $scopeKind,int $courseScopeId,string $rowStart,string $bound,int $ignoreAgreementId):void{
        foreach($this->agreements->agreementsForScope($studentId,$teacherId,$scopeKind,$courseScopeId) as $row){
            if((int)$row->id===$ignoreAgreementId)continue;
            if(TeacherRateIntervalRule::overlaps($rowStart,$bound,$row))throw new FinanceRefusalException('teacher_rate_timeline_overlap','Two intervals of one remuneration agreement scope may not overlap',array('teacher_id'=>$teacherId));
        }
    }
}
