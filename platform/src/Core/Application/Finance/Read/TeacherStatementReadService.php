<?php
namespace Delnavazan\Platform\Core\Application\Finance\Read;

use Delnavazan\Platform\Core\Application\Finance\Integrity\{FinancePayabilityIntegrity,FinanceSnapshotIntegrity,FinanceStatementIntegrity};
use Delnavazan\Platform\Core\Application\Finance\{FinanceRule,FinanceSupport};
use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceStatementLedger;
use Delnavazan\Platform\Core\Infrastructure\Repository\{FinancePayabilityRepository,FinanceSnapshotRepository,FinanceStatementRepository};
use Delnavazan\Platform\Portals\PortalPrincipalResolver;

/**
 * Capability-protected, PII-minimised read seam for teacher compensation statements (§11.1, §14.1).
 *
 * This is also the Phase-S hydration surface of §17: an issued/superseded statement intent names its
 * declared aggregate, and Phase S reads the permitted Finance facts for that aggregate here — never from
 * the outbox row itself.
 */
final class TeacherStatementReadService {
    private const CAPABILITY='dzn_view_finance_authority';

    public function __construct(
        private ?FinanceStatementRepository $statements=null,
        private ?FinanceSnapshotRepository $snapshots=null,
        private ?FinancePayabilityRepository $evaluations=null,
        private ?\Delnavazan\Platform\Core\Application\Finance\GoldenHourPayService $goldenHour=null,
        private ?PortalPrincipalResolver $principals=null
    ){
        $this->statements??=new FinanceStatementRepository();
        $this->snapshots??=new FinanceSnapshotRepository();
        $this->evaluations??=new FinancePayabilityRepository();
        $this->goldenHour??=new \Delnavazan\Platform\Core\Application\Finance\GoldenHourPayService();
        $this->principals??=new PortalPrincipalResolver();
    }

    /** One statement's recorded identity, period, totals and issuance evidence. */
    public function statement(int $statementId):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $statement=$this->statements->byId($statementId);
        if(!$statement)throw new \InvalidArgumentException('finance_statement_not_found');
        FinanceStatementIntegrity::assertTotals($statementId,$this->statements,$this->snapshots,$this->evaluations);
        FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
        return $this->shape($statement);
    }
    /**
     * The recorded lesson lines of one of this Teacher's own statements, formatted for presentation.
     *
     * Ownership is enforced by the authenticated teacher principal and again inside the SQL query, so a
     * statement id belonging to another Teacher can never be read, and a line that names another Teacher
     * is refused as an ownership conflict before any amount is hydrated. Amounts are the immutable values
     * recorded at draft time; the golden-hour detail is read from the recorded snapshot version and is
     * never recalculated from the current rate or policy. The method fails closed when the line set is
     * incomplete, when a recorded golden-hour total no longer matches its line, or when the payable lines
     * do not reconcile to the statement's recorded total, so an incomplete or misleading financial
     * document is never produced.
     */
    public function statementLines(int $statementId,bool $persian=false):array{
        $statement=$this->statements->byId($statementId);
        if(!$statement)throw new \InvalidArgumentException('finance_statement_not_found');
        $principal=$this->principals->resolve('teacher');
        $teacherId=(int)$principal['id'];
        if(!(new \Delnavazan\Platform\Core\Infrastructure\Repository\PrincipalInvitationRepository())->hasActiveTeacherAuthority($this->principals->wordpressUserId(),$teacherId)||(int)$statement->teacher_id!==$teacherId)throw new \InvalidArgumentException('finance_statement_not_found');
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $teacher=$wpdb->get_row($wpdb->prepare("SELECT id,archived_at FROM {$p}teachers WHERE id=%d",$teacherId));
        if(!$teacher||$teacher->archived_at!==null)throw new \InvalidArgumentException('finance_statement_not_found');
        // §10.2: every recorded line must belong to the statement's own Teacher. The count is read with
        // no amount column, so a tampered statement is diagnosed as an ownership conflict without
        // exposing another Teacher's pay, and it is refused before any line is hydrated.
        $foreignLines=(int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$p}finance_statement_lines WHERE statement_id=%d AND teacher_id<>%d",
            $statementId,
            $teacherId
        ));
        if($foreignLines>0)throw new \RuntimeException('statement_owner_mismatch');
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT line.*,COALESCE(NULLIF(course.name_en,''),course.name_fa) course_name
             FROM {$p}finance_statement_lines line
             INNER JOIN {$p}finance_statements statement ON statement.id=line.statement_id
             LEFT JOIN {$p}courses course ON course.id=line.course_id
             WHERE line.statement_id=%d AND line.teacher_id=%d AND statement.teacher_id=%d ORDER BY line.line_sequence",
            $statementId,
            $teacherId,
            $teacherId
        ))?:array();
        // Fail closed on an incomplete statement: the stored lines must equal the recorded count.
        if(count($rows)!==(int)$statement->total_line_count)throw new \RuntimeException('statement_lines_incomplete');
        $format=static fn(int $minor,string $currency):string=>\Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney::format($minor,$currency,$persian);
        $out=array();$payableSum=0;
        foreach($rows as $row){
            $lineAmount=(int)$row->line_amount_minor;
            $currency=(string)$row->currency;
            $disposition=(string)$row->disposition;
            $base=0;$bonus=0;
            if($disposition==='payable'){
                // A broken golden-hour lookup throws (fail closed); it is never silently treated as zero.
                $detail=$this->goldenHour->detailsForVersion((int)$row->snapshot_id,$row->snapshot_correction_id===null?0:(int)$row->snapshot_correction_id);
                if($detail!==null){
                    $base=(int)($detail['base_amount_minor']??0);
                    $bonus=(int)($detail['total_bonus_minor']??0);
                    $total=(int)($detail['committed_total_minor']??($base+$bonus));
                    // The immutable recorded golden-hour total must still equal the recorded line amount.
                    if($base+$bonus!==$total||$total!==$lineAmount)throw new \RuntimeException('statement_line_bonus_mismatch');
                }else{
                    // No bonus detail was committed for this snapshot: the line amount is the base pay.
                    $base=$lineAmount;$bonus=0;
                }
                $payableSum+=$lineAmount;
            }
            $out[]=array(
                'lesson_id'=>(string)$row->lesson_id,
                'lesson_date'=>(string)$row->occurrence_starts_at_utc,
                'course'=>(string)($row->course_name??''),
                'duration_minutes'=>(int)$row->duration_minutes,
                'rate_amount_minor'=>(int)$row->rate_amount_minor,
                'rate_amount'=>$format((int)$row->rate_amount_minor,$currency),
                'base_amount_minor'=>$base,
                'base_amount'=>$format($base,$currency),
                'bonus_amount_minor'=>$bonus,
                'bonus_amount'=>$format($bonus,$currency),
                'disposition'=>$disposition,
                'basis_code'=>(string)$row->basis_code,
                'basis'=>(string)$row->basis_code,
                'line_amount_minor'=>$lineAmount,
                'amount'=>$format($lineAmount,$currency),
                'amount_minor'=>(string)$lineAmount,
                'status'=>$disposition,
                'currency'=>$currency,
            );
        }
        // The displayed lines must reconcile exactly to the statement's recorded payable total.
        if($payableSum!==(int)$statement->payable_amount_minor)throw new \RuntimeException('statement_totals_mismatch');
        return $out;
    }
    /** Every statement of one Teacher, newest first. */
    public function statements(int $teacherId):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $rows=array();
        foreach($this->statements->statementsFor($teacherId) as $statement)$rows[]=$this->shape($statement);
        return $rows;
    }
    /** Current authenticated ready Teacher's own statements; no caller-supplied teacher ID. */
    public function ownStatements():array{
        $teacherId=$this->ownTeacherId();
        $rows=array();foreach($this->statements->statementsFor($teacherId) as $statement){FinanceStatementIntegrity::assertTotals((int)$statement->id,$this->statements,$this->snapshots,$this->evaluations);FinanceStatementIntegrity::assertLifecycle((int)$statement->id,$this->statements);$rows[]=$this->shape($statement);}return $rows;
    }
    /**
     * One statement of the current authenticated ready Teacher, by id, without finance-admin authority.
     *
     * Ownership is resolved from the authenticated Teacher principal and enforced again against the
     * statement's recorded `teacher_id`, so another Teacher's statement is indistinguishable from an
     * unknown id. The administrator seam (`statement()`) is unchanged and still requires
     * `dzn_view_finance_authority`; this path never widens a capability.
     */
    public function ownStatement(int $statementId):array{
        $teacherId=$this->ownTeacherId();
        $statement=$this->statements->byId($statementId);
        if(!$statement||(int)$statement->teacher_id!==$teacherId)throw new \InvalidArgumentException('finance_statement_not_found');
        FinanceStatementIntegrity::assertTotals($statementId,$this->statements,$this->snapshots,$this->evaluations);
        FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
        return $this->shape($statement);
    }
    /** The authenticated Teacher principal that holds active teacher authority on this request. */
    private function ownTeacherId():int{
        $principal=$this->principals->resolve('teacher');
        $teacherId=(int)$principal['id'];
        if(!(new \Delnavazan\Platform\Core\Infrastructure\Repository\PrincipalInvitationRepository())->hasActiveTeacherAuthority($this->principals->wordpressUserId(),$teacherId))throw new \InvalidArgumentException('teacher_onboarding_required');
        return $teacherId;
    }
    /** Whether that WordPress user holds active Teacher authority for that Teacher; no statement is read. */
    public function hasOwnTeacherAuthority(int $userId,int $teacherId):bool{
        return $userId>0&&$teacherId>0&&(new \Delnavazan\Platform\Core\Infrastructure\Repository\PrincipalInvitationRepository())->hasActiveTeacherAuthority($userId,$teacherId);
    }
    /** Delivery identity of the authenticated Teacher for their own statement email; no caller-supplied id. */
    public function ownTeacherIdentity():array{
        return $this->identity($this->ownTeacherId());
    }
    /**
     * §11.1 `statementReconciliation`: do this statement's lines still equal a fresh derivation from the
     * canonical facts, and do its totals equal its lines? Read-only, exact, no repair.
     */
    public function statementReconciliation(int $statementId):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $statement=$this->statements->byId($statementId);
        if(!$statement)throw new \InvalidArgumentException('finance_statement_not_found');
        $recomputed=FinanceStatementIntegrity::assertTotals($statementId,$this->statements,$this->snapshots,$this->evaluations);
        FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
        $differences=array();
        foreach($this->statements->lines($statementId) as $line){
            $effective=FinanceSnapshotIntegrity::effective((int)$line->lesson_id,$this->snapshots);
            $evaluation=FinancePayabilityIntegrity::effective((int)$line->lesson_id,$this->evaluations,$this->snapshots);
            if(!$evaluation)continue;
            $expected=(string)$evaluation->disposition==='payable'
                ?$this->goldenHour->committedTotal((int)$line->lesson_id,(int)$effective['amount_minor'],(string)$effective['currency'],(int)$effective['snapshot']->id,$effective['correction']===null?0:(int)$effective['correction']->id)['total_minor']
                :0;
            if($expected!==(int)$line->line_amount_minor)$differences[]=array('lesson_id'=>(int)$line->lesson_id,'expected_amount_minor'=>$expected,'observed_amount_minor'=>(int)$line->line_amount_minor);
        }
        $labels=$this->lessonLabels(array_column($differences,'lesson_id'));
        foreach($differences as &$difference){
            $label=$labels[(int)$difference['lesson_id']]??null;
            $difference['lesson_label']=(string)($label['label']??'Class record');
            $difference['lesson_reference']=(string)($label['reference']??'');
            $difference['student_name']=(string)($label['student']??'');
            $difference['course_name']=(string)($label['course']??'');
        }
        unset($difference);
        return array('statement_id'=>$statementId,'currency'=>(string)$statement->currency,'recorded_totals'=>$recomputed,'derived_differences'=>$differences,'reconciled'=>$differences===array());
    }

    /**
     * Identity-only ownership diagnosis for one Teacher's statements: which recorded lines name a
     * Teacher other than the statement's own.
     *
     * This is the administrator's read seam for a statement that fails `assertTotals()`. It returns no
     * amount, rate or lesson label, so the conflict is visible without exposing compensation, and it
     * never repairs or rewrites anything.
     *
     * @return list<array{statement_id:int,statement_version:int,period_start_utc:string,period_end_utc:string,statement_teacher_id:int,mismatched_line_count:int,mismatched_line_sequences:list<int>,mismatched_line_teacher_ids:list<int>}>
     */
    public function ownershipMismatches(int $teacherId):array{
        FinanceSupport::requireCapability(self::CAPABILITY);
        $out=array();
        foreach($this->statements->statementsFor($teacherId) as $statement){
            $diagnostic=FinanceStatementIntegrity::ownershipDiagnostic($statement,$this->statements->lines((int)$statement->id));
            if(!$diagnostic['mismatched'])continue;
            $out[]=array(
                'statement_id'=>(int)$statement->id,
                'statement_version'=>(int)$statement->statement_version,
                'period_start_utc'=>(string)$statement->period_start_utc,
                'period_end_utc'=>(string)$statement->period_end_utc,
                'statement_teacher_id'=>$diagnostic['statement_teacher_id'],
                'mismatched_line_count'=>count($diagnostic['line_sequences']),
                'mismatched_line_sequences'=>$diagnostic['line_sequences'],
                'mismatched_line_teacher_ids'=>$diagnostic['line_teacher_ids'],
            );
        }
        return $out;
    }

    /** @param list<int> $lessonIds @return array<int,array{label:string,reference:string,student:string,course:string}> */
    private function lessonLabels(array $lessonIds):array{
        $lessonIds=array_values(array_unique(array_filter(array_map('intval',$lessonIds),static fn(int $id):bool=>$id>0)));
        if($lessonIds===array())return array();
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $marks=implode(',',$lessonIds);
        $rows=$wpdb->get_results("SELECT lesson.id,lesson.reference_code,COALESCE(NULLIF(student.display_name,''),'') AS student_name,COALESCE(NULLIF(course.name_en,''),NULLIF(course.name_fa,''),'') AS course_name FROM {$p}lessons lesson LEFT JOIN {$p}students student ON student.id=lesson.student_id LEFT JOIN {$p}courses course ON course.id=lesson.course_id WHERE lesson.id IN ({$marks})")?:array();
        $labels=array();
        foreach($rows as $row){
            $student=trim((string)$row->student_name);
            $course=trim((string)$row->course_name);
            $reference=trim((string)($row->reference_code??''));
            $parts=array_values(array_filter(array($student,$course),static fn(string $part):bool=>$part!==''));
            $label=$reference!==''?$reference:($parts!==array()?implode(' · ',$parts):'Class record');
            $labels[(int)$row->id]=array('label'=>$label,'reference'=>$reference,'student'=>$student,'course'=>$course);
        }
        return $labels;
    }
    /** PII-minimised delivery contact identity of one Teacher. */
    private function identity(int $teacherId):array{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $row=$wpdb->get_row($wpdb->prepare("SELECT display_name,reference_code,email,locale,timezone,calendar_preference FROM {$p}teachers WHERE id=%d AND status='active' AND archived_at IS NULL",$teacherId));
        if(!$row)throw new \InvalidArgumentException('teacher_onboarding_required');
        return array(
            'name'=>(string)($row->display_name??''),'reference'=>(string)($row->reference_code??''),
            'email'=>(string)($row->email??''),'locale'=>(string)($row->locale??''),
            'timezone'=>(string)($row->timezone??''),'calendar_preference'=>(string)($row->calendar_preference??''),
        );
    }
    private function shape(object $statement):array{
        $golden=$this->goldenBonus((int)$statement->id);
        $statementId=(int)$statement->id;
        FinanceStatementIntegrity::assertTotals($statementId,$this->statements,$this->snapshots,$this->evaluations);
        FinanceStatementIntegrity::assertLifecycle($statementId,$this->statements);
        $events=$this->statements->events($statementId);
        $balances=FinanceStatementLedger::balances($statement,$events);
        $payment=$this->statements->paymentFor($statementId);
        $reversal=$this->statements->reversalFor($statementId);
        $paymentAmount=$payment===null?null:(property_exists($payment,'amount_minor')&&$payment->amount_minor!==null?(int)$payment->amount_minor:(int)$statement->payable_amount_minor);
        $paymentCurrency=$payment===null?null:(property_exists($payment,'currency')&&$payment->currency!==null?(string)$payment->currency:(string)$statement->currency);
        $reversalAmount=$reversal===null?null:(property_exists($reversal,'amount_minor')&&$reversal->amount_minor!==null?(int)$reversal->amount_minor:$paymentAmount);
        $reversalCurrency=$reversal===null?null:(property_exists($reversal,'currency')&&$reversal->currency!==null?(string)$reversal->currency:$paymentCurrency);
        $state=(string)$statement->state;
        if($state==='reversed')$paymentState='reversed';
        elseif($balances['outstanding_minor']===0&&($balances['net_paid_minor']>0||$state==='paid'||$balances['adjustment_count']>0))$paymentState='paid';
        elseif($balances['net_paid_minor']>0)$paymentState='partially_paid';
        else $paymentState='unpaid';
        $paymentEvents=array();$reversedBy=array();
        foreach($events as$event)if((string)$event->event_type==='payment_reversed'&&$event->reverses_event_id!==null)$reversedBy[(int)$event->reverses_event_id]=(int)$event->id;
        foreach($events as$event){
            if((string)$event->event_type!=='payment_recorded')continue;
            $link=$this->statements->cashLinkForEvent((int)$event->id);
            $paymentEvents[]=array(
                'event_id'=>(int)$event->id,'event_uid'=>$event->event_uid===null?null:(string)$event->event_uid,
                'amount_minor'=>(int)($event->amount_minor??$statement->payable_amount_minor),
                'currency'=>(string)($event->currency??$statement->currency),
                'paid_at'=>(string)$event->occurred_at,'evidence_at'=>$event->evidence_at===null?null:(string)$event->evidence_at,
                'method_code'=>$event->method_code===null?null:(string)$event->method_code,
                'account_label'=>$event->account_label===null?null:(string)$event->account_label,
                'note'=>$event->note===null?null:(string)$event->note,
                'reference_label'=>$event->reference_label===null?null:(string)$event->reference_label,
                'reason_code'=>(string)$event->reason_code,
                'reversed'=>isset($reversedBy[(int)$event->id]),
                'reversed_by_event_id'=>$reversedBy[(int)$event->id]??null,
                'cash_transaction_id'=>$link?(int)$link->cash_transaction_id:null,
            );
        }
        $adjustments=array();
        foreach($events as$event){
            if((string)$event->event_type!=='adjustment_recorded')continue;
            $adjustments[]=array(
                'event_id'=>(int)$event->id,'event_uid'=>$event->event_uid===null?null:(string)$event->event_uid,
                'adjustment_type'=>(string)$event->adjustment_type,'amount_minor'=>(int)$event->amount_minor,
                'currency'=>(string)$event->currency,'effective_date'=>$event->adjustment_effective_date===null?null:(string)$event->adjustment_effective_date,
                'reference_label'=>$event->reference_label===null?null:(string)$event->reference_label,
                'note'=>$event->note===null?null:(string)$event->note,
                'reason_code'=>(string)$event->reason_code,'evidence_channel'=>$event->evidence_channel===null?null:(string)$event->evidence_channel,
                'evidence_reference_digest'=>$event->evidence_reference_digest===null?null:(string)$event->evidence_reference_digest,
                'occurred_at'=>(string)$event->occurred_at,'recorded_at'=>(string)$event->recorded_at,'recorded_by'=>(int)$event->recorded_by,
            );
        }
        $versions=array();
        foreach($this->statements->versions($statementId) as$version)$versions[]=array(
            'version_id'=>(int)$version->id,'version_number'=>(int)$version->version_number,'state'=>(string)$version->state,
            'currency'=>(string)$version->currency,'payable_amount_minor'=>(int)$version->payable_amount_minor,
            'adjustments_net_minor'=>(int)$version->adjustments_net_minor,'net_paid_minor'=>(int)$version->net_paid_minor,
            'effective_payable_minor'=>(int)$version->effective_payable_minor,'outstanding_minor'=>(int)$version->outstanding_minor,
            'credit_minor'=>(int)$version->credit_minor,'source_version_id'=>$version->source_version_id===null?null:(int)$version->source_version_id,
            'event_id'=>(int)$version->event_id,'created_at'=>(string)$version->created_at,'version_digest'=>(string)$version->version_digest,
        );
        return array(
            'statement_id'=>$statementId,
            'teacher_id'=>(int)$statement->teacher_id,
            'period_start_utc'=>(string)$statement->period_start_utc,
            'period_end_utc'=>(string)$statement->period_end_utc,
            'period_timezone'=>$statement->period_timezone===null?null:(string)$statement->period_timezone,
            'period_label'=>$statement->period_label===null?null:(string)$statement->period_label,
            'currency'=>(string)$statement->currency,
            'state'=>$state,
            'payment_state'=>$paymentState,
            'payment_recorded'=>$payment!==null,
            'paid_at'=>$payment===null?null:(string)$payment->occurred_at,
            'payment_evidence_at'=>$payment===null?null:($payment->evidence_at===null?null:(string)$payment->evidence_at),
            'payment_amount_minor'=>$paymentAmount,
            'payment_currency'=>$paymentCurrency,
            'payment_method_code'=>$payment===null?null:(property_exists($payment,'method_code')&&$payment->method_code!==null?(string)$payment->method_code:null),
            'payment_account_label'=>$payment===null?null:(property_exists($payment,'account_label')&&$payment->account_label!==null?(string)$payment->account_label:null),
            'payment_note'=>$payment===null?null:(property_exists($payment,'note')&&$payment->note!==null?(string)$payment->note:null),
            'reversed_at'=>$reversal===null?null:(string)$reversal->occurred_at,
            'reversal_amount_minor'=>$reversalAmount,
            'reversal_currency'=>$reversalCurrency,
            'reversal_method_code'=>$reversal===null?null:(property_exists($reversal,'method_code')&&$reversal->method_code!==null?(string)$reversal->method_code:null),
            'reversal_account_label'=>$reversal===null?null:(property_exists($reversal,'account_label')&&$reversal->account_label!==null?(string)$reversal->account_label:null),
            'reversal_note'=>$reversal===null?null:(property_exists($reversal,'note')&&$reversal->note!==null?(string)$reversal->note:null),
            'reversal_reason_code'=>$reversal===null?null:($reversal->reason_code===null?null:(string)$reversal->reason_code),
            'reverses_event_id'=>$reversal===null?null:(property_exists($reversal,'reverses_event_id')&&$reversal->reverses_event_id!==null?(int)$reversal->reverses_event_id:null),
            'statement_version'=>(int)$statement->statement_version,
            'timezone_policy_version'=>$statement->timezone_policy_version===null?null:(int)$statement->timezone_policy_version,
            'total_line_count'=>(int)$statement->total_line_count,
            'payable_line_count'=>(int)$statement->payable_line_count,
            'payable_amount_minor'=>(int)$statement->payable_amount_minor,
            'golden_hour_bonus_minor'=>$golden['bonus_minor'],
            'golden_hour_lesson_count'=>$golden['lesson_count'],
            'non_payable_line_count'=>(int)$statement->non_payable_line_count,
            'pending_line_count'=>(int)$statement->pending_line_count,
            'excluded_archived_count'=>(int)$statement->excluded_archived_count,
            'issued_at'=>$statement->issued_at===null?null:(string)$statement->issued_at,
            'issued_by'=>$statement->issued_by===null?null:(int)$statement->issued_by,
            'superseded_by_statement_id'=>$statement->superseded_by_statement_id===null?null:(int)$statement->superseded_by_statement_id,
            'adjustments_net_minor'=>(int)$balances['adjustments_net_minor'],
            'net_paid_minor'=>(int)$balances['net_paid_minor'],
            'effective_payable_minor'=>(int)$balances['effective_payable_minor'],
            'outstanding_minor'=>(int)$balances['outstanding_minor'],
            'credit_minor'=>(int)$balances['credit_minor'],
            'payment_count'=>(int)$balances['payment_count'],
            'reversal_count'=>(int)$balances['reversal_count'],
            'adjustment_count'=>(int)$balances['adjustment_count'],
            'payment_events'=>$paymentEvents,
            'adjustments'=>$adjustments,
            'versions'=>$versions,
        );
    }

    /** @return array{bonus_minor:int,lesson_count:int} */
    private function goldenBonus(int $statementId):array{
        $bonus=0;$lessons=array();
        foreach($this->statements->lines($statementId) as $line){
            if((string)$line->disposition!=='payable')continue;
            $details=$this->goldenHour->detailsForVersion((int)$line->snapshot_id,$line->snapshot_correction_id===null?0:(int)$line->snapshot_correction_id);
            if($details===null)continue;
            $amount=(int)($details['total_bonus_minor']??0);
            if($amount<=0)continue;
            $bonus+=$amount;$lessons[(int)$line->lesson_id]=true;
        }
        return array('bonus_minor'=>$bonus,'lesson_count'=>count($lessons));
    }
}
