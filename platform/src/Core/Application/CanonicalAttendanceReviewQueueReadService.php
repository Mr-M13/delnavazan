<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository;

/**
 * Plain-language, identity-safe presentation for canonical attendance review cases.
 *
 * Class identity is resolved through the exact Lesson, schedule version, occurrence
 * snapshot and authoritative Term/Enrolment/Teacher/Student/Course/Instrument rows.
 * Recurring weekly schedules are never consulted; a missing, superseded or conflicting
 * relationship marks the case unsafe for consequential manual adjudication.
 */
final class CanonicalAttendanceReviewQueueReadService {
    private const FINAL_REASONS=array('student_absence_request','provider_anomaly','teacher_non_delivery','other_review');
    private const CLASS_TYPES=array('','introductory','regular','replacement');
    private CanonicalAttendanceRepository $repository;
    private string $timezone;

    public function __construct(?CanonicalAttendanceRepository $repository=null,?string $timezone=null){
        $this->repository=$repository??new CanonicalAttendanceRepository();
        $candidate=$timezone!==null&&$timezone!==''?$timezone:AcademyClock::identifier();
        try{new \DateTimeZone($candidate);$this->timezone=$candidate;}catch(\Throwable){$this->timezone='UTC';}
    }

    public function timezone():string{return $this->timezone;}

    /** @param array<string,mixed> $filters */
    public function normalizeFilters(array $filters):array{
        $q=trim((string)($filters['q']??''));if(function_exists('mb_substr'))$q=mb_substr($q,0,100);else $q=substr($q,0,100);
        $reason=(string)($filters['reason']??'');if(!in_array($reason,array_merge(array(''),self::FINAL_REASONS),true))$reason='';
        $classType=(string)($filters['class_type']??'');if(!in_array($classType,self::CLASS_TYPES,true))$classType='';
        $date=trim((string)($filters['date']??''));$start='';$end='';
        if($date!==''&&preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)===1){
            $day=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,new \DateTimeZone($this->timezone));
            if($day&&$day->format('Y-m-d')===$date){
                $utc=new \DateTimeZone('UTC');
                $start=$day->setTimezone($utc)->format('Y-m-d H:i:s');
                $end=$day->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
            }else $date='';
        }else $date='';
        return array('q'=>$q,'reason'=>$reason,'class_type'=>$classType,'date'=>$date,'date_start_utc'=>$start,'date_end_utc'=>$end);
    }

    /**
     * @param array<string,mixed> $filters
     * @return array<int,array<string,mixed>>
     */
    public function queue(array $filters=array(),int $limit=100,string $returnUrl=''):array{
        $filters=$this->normalizeFilters($filters);
        $rows=$this->repository->reviewQueueDetailed($limit,$filters);
        $items=array();
        foreach($rows as $row){
            try{$item=$this->presentRow($row,$returnUrl);}catch(\Throwable $error){$item=$this->unavailableItem($row);}
            if($filters['reason']!==''&&!in_array($filters['reason'],$item['categories'],true))continue;
            $items[]=$item;
        }
        return $items;
    }

    /** Server-side identity gate before any review command is dispatched. */
    public function resolveForCommand(int $caseId):array{
        $row=$this->repository->reviewCaseDetailed($caseId);
        if(!$row)throw new \InvalidArgumentException('canonical_attendance_case_required');
        $item=$this->presentRow($row);
        if(empty($item['identity']['reliable']))throw new \InvalidArgumentException('attendance_identity_unverified');
        return $item;
    }

    public function presentRow(object $row,string $returnUrl=''):array{
        $caseId=(int)self::val($row,'id');
        return $this->present((array)$row,
            $this->repository->evidenceForCase($caseId),
            $this->repository->latestDecision($caseId),
            $this->repository->currentAnomaliesForCase($caseId),
            $this->repository->decisionsForCase($caseId),
            $returnUrl
        );
    }

    /**
     * Pure presentation from a joined case row and its evidence/decision rows.
     * @param array<string,mixed> $row
     * @param array<int,mixed> $evidence
     * @param array<int,mixed> $anomalies
     * @param array<int,mixed> $decisions
     */
    public function present(array $row,array $evidence,?object $latestDecision,array $anomalies,array $decisions,string $returnUrl=''):array{
        $caseId=(int)self::val($row,'id');$lessonId=(int)self::val($row,'lesson_id');$versionId=(int)self::val($row,'schedule_version_id');
        $studentId=(int)self::val($row,'student_id');$teacherId=(int)self::val($row,'teacher_id');
        $termId=(int)self::val($row,'term_id');$enrolmentId=(int)self::val($row,'enrolment_id');
        $startUtc=(string)self::val($row,'occurrence_start_utc');$endUtc=(string)self::val($row,'occurrence_end_utc');
        $issues=array();
        $lesson=$this->identityLesson($row,$studentId,$teacherId,$termId,$enrolmentId,$issues);
        $version=$this->identityVersion($row,$lessonId,$termId,$enrolmentId,$teacherId,$startUtc,$endUtc,$issues);
        $studentName=trim((string)self::val($row,'student_name'));$studentRef=trim((string)self::val($row,'student_reference'));
        if((int)self::val($row,'joined_student_id')<1)$issues[]='student_record_missing';
        elseif($studentName===''&&$studentRef==='')$issues[]='student_identity_unavailable';
        $teacherName=trim((string)self::val($row,'teacher_name'));if($teacherName==='')$teacherName=trim((string)self::val($row,'teacher_english_name'));if($teacherName==='')$teacherName=trim((string)self::val($row,'teacher_persian_name'));
        $teacherRef=trim((string)self::val($row,'teacher_reference'));
        if((int)self::val($row,'joined_teacher_id')<1)$issues[]='teacher_record_missing';
        elseif($teacherName===''&&$teacherRef==='')$issues[]='teacher_identity_unavailable';
        $courseName=$this->localised((string)self::val($row,'course_name_fa'),(string)self::val($row,'course_name_en'));
        if((int)self::val($row,'joined_course_id')<1||$courseName==='')$issues[]='course_identity_unavailable';
        $instrumentName=$this->localised((string)self::val($row,'instrument_name_fa'),(string)self::val($row,'instrument_name_en'));
        if((int)self::val($row,'joined_instrument_id')<1||$instrumentName==='')$issues[]='instrument_identity_unavailable';
        $class=$this->classIdentity($row,$issues);
        $scheduleAvailable=$version['authoritative'];
        $scheduledLocal=$scheduleAvailable?$this->localTime((string)self::val($row,'version_starts_at_utc')):null;
        $scheduledLabel=$scheduledLocal!==null?($this->timezone.' '.$scheduledLocal):'Unavailable — exact schedule relationship could not be verified';
        $identityReliable=empty($issues);
        $identityStatus=$identityReliable?'verified':(in_array('historical_schedule_version',$issues,true)?'historical':'unverified');

        $providerRows=array();$claims=array();$absenceRequests=array();
        $stats=array('teacher'=>$this->emptyRoleStats(),'student'=>$this->emptyRoleStats());
        $hasProvider=false;$hasTeacherClaim=false;
        foreach($evidence as $evidenceRow){
            $kind=(string)self::val($evidenceRow,'evidence_kind');
            if($kind==='provider_interval'){
                $hasProvider=true;
                $role=(string)self::val($evidenceRow,'participant_role');
                $verified=(string)self::val($evidenceRow,'verification_state')==='verified';
                $identityState=(string)self::val($evidenceRow,'participant_identity_state');
                $resolved=$role==='teacher'?(int)self::val($evidenceRow,'resolved_teacher_id'):($role==='student'?(int)self::val($evidenceRow,'resolved_student_id'):0);
                $expected=$role==='teacher'?$teacherId:($role==='student'?$studentId:0);
                $matches=$verified&&$identityState==='resolved'&&$resolved>0&&$resolved===$expected;
                $join=(string)self::val($evidenceRow,'join_at_utc');$leave=(string)self::val($evidenceRow,'leave_at_utc');
                $seconds=0;$open=$leave==='';$invalid=false;
                if($matches&&$role!=='other'){
                    if($join==='')$invalid=true;
                    elseif(!$open)$seconds=$this->overlapSeconds($join,$leave,$startUtc,$endUtc);
                }
                if(isset($stats[$role])){
                    $stats[$role]['any']++;
                    if($verified&&!$matches&&$identityState==='resolved')$stats[$role]['mismatch']++;
                    if(!$verified)$stats[$role]['unverified']++;
                    if($matches){
                        if($invalid)$stats[$role]['invalid']++;
                        elseif($open)$stats[$role]['open']++;
                        else{$stats[$role]['verified_intervals']++;$stats[$role]['verified_seconds']+=$seconds;}
                    }
                }
                $providerRows[]=array('evidence_id'=>(int)self::val($evidenceRow,'id'),'evidence_kind'=>$kind,'provider_code'=>(string)self::val($evidenceRow,'provider_code'),'participant_role'=>$role,'verification_state'=>(string)self::val($evidenceRow,'verification_state'),'participant_identity_state'=>$identityState,'resolved_participant_id'=>$resolved,'participant_matches_occurrence'=>$matches,'join_at_utc'=>$join,'leave_at_utc'=>$leave,'observed_at'=>(string)self::val($evidenceRow,'observed_at'),'reason_code'=>(string)self::val($evidenceRow,'reason_code'));
                continue;
            }
            $source=(string)self::val($evidenceRow,'source_kind');
            if($kind==='delivery_claim'||$source==='teacher')$hasTeacherClaim=true;
            $reasonCode=(string)self::val($evidenceRow,'reason_code');
            $received=(string)self::val($evidenceRow,'received_at');if($received==='')$received=(string)self::val($evidenceRow,'observed_at');
            $claim=array('evidence_id'=>(int)self::val($evidenceRow,'id'),'evidence_kind'=>$kind,'source_kind'=>$source,'reason_code'=>$reasonCode,'reason_label'=>$this->claimReasonLabel($reasonCode,$kind),'submitted_at_utc'=>$received,'submitted_local'=>$this->localTime($received),'verification_state'=>(string)self::val($evidenceRow,'verification_state'),'observed_at'=>(string)self::val($evidenceRow,'observed_at'));
            $claims[]=$claim;
            if($kind==='advance_absence_claim'||($source==='student'&&in_array($kind,array('attendance_claim','review_request'),true)))$absenceRequests[]=$claim;
        }
        $teacherPresence=$this->presenceSummary($stats['teacher']);
        $studentPresence=$this->presenceSummary($stats['student']);
        $codes=array();$anomalyReasons=array();
        foreach($anomalies as $anomalyRow){$code=(string)self::val($anomalyRow,'code');if($code==='')continue;$codes[]=$code;$anomalyReasons[]=$this->anomalyLabel($code);}
        $codes=array_values(array_unique($codes));$anomalyReasons=array_values(array_unique($anomalyReasons));
        $latest=null;$latestLabel='No review decision recorded yet.';
        if($latestDecision){$latest=$this->decisionRow($latestDecision);$latestLabel=$this->latestLabel($latestDecision);}
        $decisionHistory=array();foreach($decisions as $decision)$decisionHistory[]=$this->decisionRow($decision);
        $categories=array();
        if($absenceRequests)$categories[]='student_absence_request';
        $providerCodes=array('provider_evidence_missing','provider_evidence_incomplete','provider_identity_unmapped','participant_ambiguous','participant_identity_mismatch','teacher_participation_unproven','student_participation_unproven','provider_conference_unverified','provider_organizer_exclusion_unverified','participants_below_two','presence_below_threshold','overlap_below_threshold','open_interval','impossible_interval','invalid_interval');
        if($hasProvider||array_intersect($codes,$providerCodes))$categories[]='provider_anomaly';
        $basis=(string)self::val($latestDecision,'decision_basis');
        if($hasTeacherClaim||str_contains($basis,'teacher_non_delivery'))$categories[]='teacher_non_delivery';
        if(!$categories)$categories[]='other_review';
        $primary=$categories[0];
        $reasons=array();
        foreach($absenceRequests as $absence)$reasons[]='Student absence request: '.$absence['reason_label'];
        foreach($anomalyReasons as $reason)$reasons[]=$reason;
        if(!$reasons){
            if(!$hasProvider&&$claims===array())$reasons[]='No attendance evidence has been recorded yet.';
            else $reasons[]=$latestDecision?$latestLabel:'Attendance evidence requires administrator review.';
        }
        $reasons=array_values(array_unique($reasons));
        $ruleVersion=(string)self::val($row,'rule_version');$policy=CanonicalAttendanceRule::policy($ruleVersion);
        $requiredSeconds=isset($policy['threshold_seconds'])?(int)$policy['threshold_seconds']:null;
        $studentSupport=$studentId>0?$this->supportButton('student',$studentId,$returnUrl):'';
        $teacherSupport=$teacherId>0?$this->supportButton('teacher',$teacherId,$returnUrl):'';
        return array(
            'case_id'=>$caseId,'case_uid'=>(string)self::val($row,'uid'),'state'=>(string)self::val($row,'state'),'case_version'=>(int)self::val($row,'case_version'),
            'identity'=>array('reliable'=>$identityReliable,'status'=>$identityStatus,'issues'=>array_values(array_unique($issues)),'lesson_ok'=>$lesson,'version_authoritative'=>$scheduleAvailable),
            'student'=>array('id'=>$studentId,'name'=>$studentName!==''?$studentName:'Name unavailable','reference'=>$studentRef,'support_html'=>$studentSupport),
            'teacher'=>array('id'=>$teacherId,'name'=>$teacherName!==''?$teacherName:'Name unavailable','reference'=>$teacherRef,'support_html'=>$teacherSupport),
            'course'=>$courseName,'instrument'=>$instrumentName,
            'class_type'=>$class['type'],'class_type_label'=>$class['label'],'session_number'=>$class['session'],'term_total_sessions'=>$class['total'],'session_label'=>$class['session_label'],
            'scheduled_date_time'=>$scheduledLocal,'scheduled_timezone'=>$this->timezone,'scheduled_label'=>$scheduledLabel,
            'categories'=>$categories,'category'=>$primary,'category_label'=>$this->categoryLabel($primary),
            'reasons'=>$reasons,'latest_label'=>$latestLabel,
            'absence_requests'=>$absenceRequests,'claims'=>$claims,
            'teacher_presence'=>$teacherPresence,'student_presence'=>$studentPresence,'required_overlap_seconds'=>$requiredSeconds,'required_overlap_label'=>$requiredSeconds!==null?$this->duration($requiredSeconds):'Unavailable',
            'technical'=>array(
                'lesson_id'=>$lessonId,'lesson_uid'=>(string)self::val($row,'lesson_uid'),'lesson_reference'=>(string)self::val($row,'lesson_reference'),'lesson_type'=>(string)self::val($row,'lesson_type'),'lesson_model'=>(string)self::val($row,'lesson_record_model'),'lesson_sequence'=>$class['lesson_sequence'],'lesson_state'=>(string)self::val($row,'lesson_state'),'lesson_archived'=>(string)self::val($row,'lesson_archived_at'),
                'schedule_version_id'=>$versionId,'schedule_version_uid'=>(string)self::val($row,'version_uid'),'schedule_version_number'=>(int)self::val($row,'version_number'),'schedule_applicable_slot'=>self::val($row,'version_applicable_slot'),'schedule_superseded_at'=>self::val($row,'version_superseded_at'),
                'occurrence_start_utc'=>$startUtc,'occurrence_end_utc'=>$endUtc,'window_end_utc'=>(string)self::val($row,'window_end_utc'),
                'version_starts_at_utc'=>(string)self::val($row,'version_starts_at_utc'),'version_ends_at_utc'=>(string)self::val($row,'version_ends_at_utc'),'version_timezone'=>(string)self::val($row,'version_timezone'),
                'student_id'=>$studentId,'teacher_id'=>$teacherId,'term_id'=>$termId,'enrolment_id'=>$enrolmentId,'teacher_assignment_id'=>(int)self::val($row,'teacher_assignment_id'),
                'rule_version'=>$ruleVersion,'latest_decision'=>$latest,'anomaly_codes'=>$codes,'evidence'=>array_merge($claims,$providerRows),'provider_evidence'=>$providerRows,'decision_history'=>$decisionHistory,'identity_issues'=>$issues,
            ),
        );
    }

    private function identityLesson(array $row,int $studentId,int $teacherId,int $termId,int $enrolmentId,array &$issues):bool{
        if((int)self::val($row,'joined_lesson_id')<1||(int)self::val($row,'joined_lesson_id')!==(int)self::val($row,'lesson_id')){$issues[]='lesson_relationship_missing_or_conflicting';return false;}
        if((int)self::val($row,'lesson_student_id')!==$studentId||(int)self::val($row,'lesson_teacher_id')!==$teacherId||(int)self::val($row,'lesson_course_id')<1)$issues[]='lesson_identity_conflict';
        $model=(string)self::val($row,'lesson_record_model');$type=(string)self::val($row,'lesson_type');
        if($model==='canonical_term_lesson_v1'){
            if($termId<1||$enrolmentId<1||(int)self::val($row,'joined_term_id')!==$termId||(int)self::val($row,'joined_enrolment_id')!==$enrolmentId||(int)self::val($row,'lesson_term_id')!==$termId||(int)self::val($row,'lesson_enrolment_id')!==$enrolmentId||(int)self::val($row,'lesson_teacher_assignment_id')!==(int)self::val($row,'teacher_assignment_id'))$issues[]='lesson_term_enrolment_conflict';
        }elseif($type!=='introductory'){
            $issues[]='lesson_model_unverified';
        }
        if((string)self::val($row,'lesson_archived_at')!==''||(int)self::val($row,'lesson_archived_at')>0)$issues[]='lesson_archived';
        return true;
    }

    /** @return array{authoritative:bool} */
    private function identityVersion(array $row,int $lessonId,int $termId,int $enrolmentId,int $teacherId,string $startUtc,string $endUtc,array &$issues):array{
        if((int)self::val($row,'joined_version_id')<1){$issues[]='schedule_version_relationship_missing';return array('authoritative'=>false);}
        $authoritative=true;
        if((int)self::val($row,'joined_version_id')!==(int)self::val($row,'schedule_version_id')||(string)self::val($row,'version_starts_at_utc')!==$startUtc){$issues[]='schedule_version_relationship_conflict';$authoritative=false;}
        if((string)self::val($row,'version_ends_at_utc')!==$endUtc){$issues[]='schedule_version_time_conflict';$authoritative=false;}
        if($termId>0&&((int)self::val($row,'version_term_id')!==$termId||(int)self::val($row,'version_enrolment_id')!==$enrolmentId||(int)self::val($row,'version_teacher_id')!==$teacherId||(int)self::val($row,'version_teacher_assignment_id')!==(int)self::val($row,'teacher_assignment_id'))){$issues[]='schedule_version_identity_conflict';$authoritative=false;}
        if((int)self::val($row,'version_applicable_slot')!==1||self::val($row,'version_superseded_at')!==null&&(string)self::val($row,'version_superseded_at')!==''){$issues[]='historical_schedule_version';}
        if($authoritative){$s=(string)self::val($row,'version_starts_at_utc');$e=(string)self::val($row,'version_ends_at_utc');if($s===''||$e===''||$e<=$s){$issues[]='schedule_time_unavailable';$authoritative=false;}}
        return array('authoritative'=>$authoritative);
    }

    /** @return array{type:string,label:string,session:?int,total:?int,session_label:string,lesson_sequence:int} */
    private function classIdentity(array $row,array &$issues):array{
        $type=(string)self::val($row,'lesson_type');$model=(string)self::val($row,'lesson_record_model');$sequence=(int)self::val($row,'lesson_sequence');$total=(int)self::val($row,'term_lesson_allocation');
        if($type==='introductory')return array('type'=>'introductory','label'=>'Introductory lesson','session'=>null,'total'=>null,'session_label'=>'Not term-based','lesson_sequence'=>$sequence);
        if($type==='replacement'){
            if((int)self::val($row,'origin_lesson_id')<1||(string)self::val($row,'origin_type')!=='standard'||(int)self::val($row,'origin_sequence')<1)$issues[]='replacement_origin_unverified';
            if($total<1){$issues[]='term_total_unavailable';$total=0;}
            $originSequence=(int)self::val($row,'origin_sequence');
            return array('type'=>'replacement','label'=>'Replacement class','session'=>$originSequence>0?$originSequence:null,'total'=>$total>0?$total:null,'session_label'=>$originSequence>0&&$total>0?'Replacement for session '.$originSequence.' of '.$total:'Session number unavailable','lesson_sequence'=>$sequence);
        }
        if($type==='standard'&&$model==='canonical_term_lesson_v1'){
            if($total<1)$issues[]='term_total_unavailable';
            if($sequence<1)$issues[]='session_number_unavailable';
            return array('type'=>'regular','label'=>'Regular class','session'=>$sequence>0?$sequence:null,'total'=>$total>0?$total:null,'session_label'=>$sequence>0&&$total>0?'Session '.$sequence.' of '.$total:'Session number unavailable','lesson_sequence'=>$sequence);
        }
        $issues[]='class_type_unavailable';
        return array('type'=>'unknown','label'=>'Class type unavailable','session'=>null,'total'=>null,'session_label'=>'Unavailable','lesson_sequence'=>$sequence);
    }

    private function emptyRoleStats():array{return array('any'=>0,'verified_intervals'=>0,'verified_seconds'=>0,'open'=>0,'unverified'=>0,'mismatch'=>0,'invalid'=>0);}

    private function presenceSummary(array $stats):array{
        if($stats['verified_seconds']>0||$stats['verified_intervals']>0)return array('status'=>'verified','seconds'=>(int)$stats['verified_seconds'],'label'=>'Verified presence: '.$this->duration((int)$stats['verified_seconds']).' within the class window.');
        if($stats['any']===0)return array('status'=>'unavailable','seconds'=>null,'label'=>'Unavailable — no provider attendance evidence recorded.');
        $parts=array();
        if($stats['open']>0)$parts[]='an interval is still open';
        if($stats['unverified']>0)$parts[]='evidence is unverified';
        if($stats['mismatch']>0)$parts[]='participant identity is mismatched';
        if($stats['invalid']>0)$parts[]='interval times are invalid';
        if($parts===array()&&$stats['verified_intervals']>0)return array('status'=>'verified_zero','seconds'=>0,'label'=>'Verified presence recorded, but no overlap with the class time window.');
        return array('status'=>'unavailable','seconds'=>null,'label'=>'Unavailable — provider evidence is incomplete or unverified'.($parts!==array()?' ('.implode(', ',$parts).')':'').'.');
    }

    private function decisionRow(mixed $decision):array{
        return array('decision_id'=>(int)self::val($decision,'id'),'sequence'=>(int)self::val($decision,'decision_sequence'),'kind'=>(string)self::val($decision,'decision_kind'),'state_after'=>(string)self::val($decision,'state_after'),'basis'=>(string)self::val($decision,'decision_basis'),'rule_version'=>(string)self::val($decision,'rule_version'),'qualifying_overlap_seconds'=>self::val($decision,'qualifying_overlap_seconds')===null?null:(int)self::val($decision,'qualifying_overlap_seconds'),'created_at'=>(string)self::val($decision,'created_at'),'created_local'=>$this->localTime((string)self::val($decision,'created_at')));
    }

    private function latestLabel(object $decision):string{
        $kind=(string)self::val($decision,'decision_kind');$state=(string)self::val($decision,'state_after');$basis=(string)self::val($decision,'decision_basis');
        return match($kind){
            'assessment'=>$state==='settlement_pending'?'Latest assessment: eligible; settlement is pending.':'Latest assessment: administrator review required.',
            'anomaly_opened'=>'Latest assessment: blockers found; administrator review required.',
            'admin_adjudication'=>$state==='settlement_pending'?'Administrator outcome recorded; settlement is pending.':'Administrator outcome recorded ('.($basis!==''?str_replace('_',' ',$basis):$state).').',
            'settlement_completed'=>'Settlement completed.',
            default=>'Latest decision: '.($kind!==''?$kind:'recorded').' / '.$state.'.',
        };
    }

    public function categoryLabel(string $category):string{
        return match($category){
            'student_absence_request'=>'Student absence request / report',
            'provider_anomaly'=>'Provider attendance anomaly',
            'teacher_non_delivery'=>'Teacher non-delivery concern',
            default=>'Other review-required case',
        };
    }

    private function anomalyLabel(string $code):string{
        return match($code){
            'provider_evidence_missing','provider_evidence_incomplete'=>'No provider attendance evidence was recorded',
            'provider_conference_unverified'=>'Provider evidence could not be tied to the exact class conference',
            'provider_organizer_exclusion_unverified'=>'Provider evidence lacks a verified organizer exclusion',
            'provider_identity_unmapped','participant_ambiguous'=>'A provider participant could not be reliably matched to this class',
            'participant_identity_mismatch'=>'Provider participant identity does not match this class',
            'teacher_participation_unproven','student_participation_unproven'=>'Participation could not be verified for this class',
            'participants_below_two'=>'Fewer than two participants were seen',
            'presence_below_threshold','overlap_below_threshold'=>'Verified attendance duration was below the required threshold',
            'open_interval'=>'A participant attendance interval is still open',
            'impossible_interval','invalid_interval'=>'A participant attendance interval is invalid',
            'canonical_outcome_exists'=>'A different canonical attendance outcome already exists',
            'late_evidence'=>'Evidence arrived after the Term closed',
            'lesson_cancelled'=>'The lesson was cancelled',
            default=>'Attendance requires administrator review',
        };
    }

    private function claimReasonLabel(string $code,string $kind):string{
        return match($code){
            'student_advance_absence'=>'Student submitted an advance absence notice',
            'student_reports_missed_class'=>'Student reported that they missed the class',
            'student_disputes_class'=>'Student disputed the class attendance record',
            'public_capability_absence'=>'An absence was reported through the public capability',
            'teacher_delivery_claim','teacher_reports_delivered'=>'Teacher submitted a delivery confirmation',
            'teacher_reports_non_delivery'=>'Teacher reported that the class was not delivered',
            default=>match($kind){
                'advance_absence_claim'=>'Student submitted an advance absence notice',
                'attendance_claim'=>'Student submitted an attendance report',
                'delivery_claim'=>'Teacher submitted a delivery claim',
                'review_request'=>'A review request was submitted',
                default=>'A claim was submitted for review',
            },
        };
    }

    private function localised(string $fa,string $en):string{
        $fa=trim($fa);$en=trim($en);return $fa!==''?$fa:$en;
    }

    private function localTime(string $utc):?string{
        $utc=trim($utc);if($utc==='')return null;
        try{$d=new \DateTimeImmutable($utc,new \DateTimeZone('UTC'));return $d->setTimezone(new \DateTimeZone($this->timezone))->format('Y-m-d H:i');}catch(\Throwable){return null;}
    }

    private function overlapSeconds(string $join,string $leave,string $windowStart,string $windowEnd):int{
        try{
            $utc=new \DateTimeZone('UTC');
            $j=(new \DateTimeImmutable($join,$utc))->getTimestamp();$l=(new \DateTimeImmutable($leave,$utc))->getTimestamp();
            $ws=(new \DateTimeImmutable($windowStart,$utc))->getTimestamp();$we=(new \DateTimeImmutable($windowEnd,$utc))->getTimestamp();
            $from=max($j,$ws);$to=min($l,$we);return $to>$from?$to-$from:0;
        }catch(\Throwable){return 0;}
    }

    private function duration(int $seconds):string{
        $seconds=max(0,$seconds);$m=intdiv($seconds,60);$s=$seconds%60;return $m.'m '.$s.'s';
    }

    private function supportButton(string $kind,int $id,string $returnUrl):string{
        if(!class_exists('\\Delnavazan\\Platform\\Admin\\Controller\\SupportViewController'))return '';
        return \Delnavazan\Platform\Admin\Controller\SupportViewController::button($kind,$id,$returnUrl);
    }

    private function unavailableItem(object $row):array{
        return array('case_id'=>(int)self::val($row,'id'),'case_uid'=>(string)self::val($row,'uid'),'state'=>(string)self::val($row,'state'),'case_version'=>(int)self::val($row,'case_version'),
            'identity'=>array('reliable'=>false,'status'=>'unavailable','issues'=>array('review_row_unreadable'),'lesson_ok'=>false,'version_authoritative'=>false),
            'student'=>array('id'=>(int)self::val($row,'student_id'),'name'=>'Unavailable','reference'=>'','support_html'=>''),'teacher'=>array('id'=>(int)self::val($row,'teacher_id'),'name'=>'Unavailable','reference'=>'','support_html'=>''),
            'course'=>'Unavailable','instrument'=>'Unavailable','class_type'=>'unknown','class_type_label'=>'Class type unavailable','session_number'=>null,'term_total_sessions'=>null,'session_label'=>'Unavailable',
            'scheduled_date_time'=>null,'scheduled_timezone'=>$this->timezone,'scheduled_label'=>'Unavailable — this review case could not be read safely',
            'categories'=>array('other_review'),'category'=>'other_review','category_label'=>'Other review-required case','reasons'=>array('Attendance review case details are unavailable; do not adjudicate until the record can be read.'),
            'latest_label'=>'Unavailable','absence_requests'=>array(),'claims'=>array(),'teacher_presence'=>array('status'=>'unavailable','seconds'=>null,'label'=>'Unavailable'),'student_presence'=>array('status'=>'unavailable','seconds'=>null,'label'=>'Unavailable'),'required_overlap_seconds'=>null,'required_overlap_label'=>'Unavailable',
            'technical'=>array('case_id'=>(int)self::val($row,'id'),'identity_issues'=>array('review_row_unreadable'),'evidence'=>array(),'provider_evidence'=>array(),'decision_history'=>array()));
    }

    private static function val(mixed $row,string $key,mixed $default=null):mixed{
        if(is_array($row))return $row[$key]??$default;
        if(is_object($row))return property_exists($row,$key)?$row->{$key}:($row->{$key}??$default);
        return $default;
    }
}
