<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

use Delnavazan\Platform\Portals\PortalReadQuery;

use Delnavazan\Platform\Core\Application\LessonRescheduleService;
use Delnavazan\Platform\Core\Application\LessonRescheduleStore;
use Delnavazan\Platform\Core\Application\TermReplacementAllocationRule;

/**
 * Persistence boundary for teacher-initiated reschedule proposals.
 *
 * The proposal is an application-workflow fact. It never mutates canonical schedule authority;
 * only the canonical scheduling service may commit a student-accepted proposal.
 */
final class LessonRescheduleRepository implements LessonRescheduleStore {
    private string $p;
    public function __construct(){global $wpdb;$this->p=$wpdb->prefix.'dzn_';}
    public function begin():void{global $wpdb;if($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')===false||$wpdb->query('START TRANSACTION')===false)throw new \RuntimeException('Transaction start failed');}
    public function commit():void{global $wpdb;if($wpdb->query('COMMIT')===false)throw new \RuntimeException('Transaction commit failed');}
    public function rollback():void{global $wpdb;$wpdb->query('ROLLBACK');}

    public function proposalByUid(string $uid,bool $lock=false):?object{return $this->one("SELECT * FROM {$this->p}lesson_reschedule_proposals WHERE uid=%s LIMIT 1".($lock?' FOR UPDATE':''),$uid);}
    public function proposalByCommandDigest(string $digest):?object{return $this->one("SELECT * FROM {$this->p}lesson_reschedule_proposals WHERE command_key_digest=%s LIMIT 1",$digest);}
    public function proposalByDecisionDigest(string $digest):?object{return $this->one("SELECT * FROM {$this->p}lesson_reschedule_proposals WHERE decision_key_digest=%s LIMIT 1",$digest);}
    public function proposal(int $id,bool $lock=false):?object{return $this->one("SELECT * FROM {$this->p}lesson_reschedule_proposals WHERE id=%d LIMIT 1".($lock?' FOR UPDATE':''),$id);}
    public function pendingForStudent(int $studentId):array{
        $versions=$this->p.'canonical_lesson_schedule_versions';
        return $this->rows("SELECT r.* FROM {$this->p}lesson_reschedule_proposals r WHERE r.student_id=%d AND ".LessonRescheduleService::actionablePendingSqlCondition('r',$versions)." ORDER BY r.created_at,r.id",$studentId);
    }
    public function pendingForLesson(int $lessonId,bool $lock=false):?object{return $this->one("SELECT * FROM {$this->p}lesson_reschedule_proposals WHERE lesson_id=%d AND state='pending' ORDER BY id DESC LIMIT 1".($lock?' FOR UPDATE':''),$lessonId);}
    public function pendingForTeacher(int $teacherId):array{
        $versions=$this->p.'canonical_lesson_schedule_versions';
        return $this->rows("SELECT r.* FROM {$this->p}lesson_reschedule_proposals r WHERE r.teacher_id=%d AND ".LessonRescheduleService::actionablePendingSqlCondition('r',$versions)." ORDER BY r.created_at,r.id",$teacherId);
    }
    public function proposalRejectionCount(int $lessonId):int{return(int)$this->scalar("SELECT COUNT(*) FROM {$this->p}lesson_reschedule_proposals WHERE lesson_id=%d AND state='rejected'",$lessonId);}

    /**
     * The proposal kind is immutable workflow evidence, never caller input. A replacement proposal
     * is the only proposal whose original `proposed` event carries the replacement reason.
     */
    public function proposalKind(int $proposalId):string{
        $reason=(string)$this->scalar("SELECT reason_code FROM {$this->p}lesson_reschedule_events WHERE proposal_id=%d AND event_type='proposed' ORDER BY id ASC LIMIT 1",$proposalId);
        return $reason==='teacher_replacement_proposed'?'replacement':'reschedule';
    }

    /**
     * Facts required to decide whether a missed occurrence can consume one replacement entitlement.
     * The current applicable schedule version is the origin occurrence; the attendance case is
     * evidence only and never establishes entitlement by itself.
     */
    public function replacementFacts(int $lessonId,int $termId):array{
        $facts=array(
            'replacement_lesson_id'=>null,'replacement_allowance'=>0,'replacement_used'=>0,
            'attendance_case_id'=>null,'attendance_state'=>null,'attendance_reason'=>null,
            'attendance_schedule_version_id'=>null,'delivery_outcome'=>null,'replacement_proposal_state'=>null,
            'academy_obligation_id'=>null,
        );
        $allocation=$this->termReplacementAllocation($termId);
        $versionId=(int)$this->scalar("SELECT id FROM {$this->p}canonical_lesson_schedule_versions WHERE lesson_id=%d AND applicable_slot=1 LIMIT 1",$lessonId);
        $occurrenceKey=$lessonId.':'.$versionId;
        $facts['replacement_allowance']=$allocation['allowance'];
        $facts['replacement_used']=$allocation['used'];
        $facts['replacement_pending_allocated']=$allocation['pending'];
        $facts['replacement_available']=$allocation['available'];
        $facts['absence_eligible']=isset($allocation['eligible_occurrences'][$occurrenceKey]);
        $facts['absence_allocated']=in_array($occurrenceKey,$allocation['allocated_occurrence_keys'],true);
        $replacement=$this->one(
            "SELECT id FROM {$this->p}lessons WHERE canonical_replacement_origin_lesson_id=%d AND record_model='canonical_term_lesson_v1' AND archived_at IS NULL LIMIT 1",
            $lessonId
        );
        if($replacement)$facts['replacement_lesson_id']=(int)$replacement->id;
        $outcome=$this->one(
            "SELECT outcome_code FROM {$this->p}canonical_lesson_delivery_outcomes WHERE lesson_id=%d AND applicable_slot=1 LIMIT 1",
            $lessonId
        );
        if($outcome)$facts['delivery_outcome']=(string)$outcome->outcome_code;
        $obligation=$this->one("SELECT id FROM {$this->p}canonical_academy_obligations WHERE source_lesson_id=%d AND state='owed' LIMIT 1",$lessonId);
        if($obligation)$facts['academy_obligation_id']=(int)$obligation->id;
        $case=$this->one(
            "SELECT c.id,c.state,c.schedule_version_id,e.reason_code
             FROM {$this->p}canonical_attendance_cases c
             INNER JOIN (
                 SELECT case_id,MAX(id) evidence_id
                 FROM {$this->p}canonical_attendance_evidence
                 WHERE source_kind='student'
                 GROUP BY case_id
             ) latest ON latest.case_id=c.id
             INNER JOIN {$this->p}canonical_attendance_evidence e ON e.id=latest.evidence_id
             WHERE c.lesson_id=%d
             ORDER BY c.id DESC LIMIT 1",
            $lessonId
        );
        if($case){
            $facts['attendance_case_id']=(int)$case->id;
            $facts['attendance_state']=(string)$case->state;
            $facts['attendance_reason']=(string)$case->reason_code;
            $facts['attendance_schedule_version_id']=(int)$case->schedule_version_id;
        }
        $proposal=$this->one(
            "SELECT r.state
             FROM {$this->p}lesson_reschedule_proposals r
             INNER JOIN {$this->p}lesson_reschedule_events e ON e.proposal_id=r.id AND e.event_type='proposed' AND e.reason_code='teacher_replacement_proposed'
             WHERE r.lesson_id=%d AND r.state IN ('pending','committing','accepted')
             ORDER BY r.id DESC LIMIT 1",
            $lessonId
        );
        if($proposal)$facts['replacement_proposal_state']=(string)$proposal->state;
        return $facts;
    }

    /**
     * Term-level Student absence allocation.
     *
     * Every distinct Student absence occurrence (Lesson + canonical schedule version) is eligible
     * when its latest Student evidence is an advance notice or missed-class report and no
     * authoritative outcome or administrative closure has released it. A replacement Lesson
     * already issued consumes a slot directly; remaining slots are allocated to eligible
     * occurrences awaiting discussion/proposal/acceptance in first-entered order. This prevents
     * several pending reports from all appearing to own the same remaining slot, while
     * rejection/expiry of a proposed time keeps the allocation.
     *
     * @return array{allowance:int,used:int,pending:int,available:int,eligible_occurrences:array<string,array<string,mixed>>,allocated_occurrence_keys:array<int,string>}
     */
    public function termReplacementAllocation(int $termId):array{
        $term=$this->one("SELECT replacement_allowance FROM {$this->p}terms WHERE id=%d LIMIT 1",$termId);
        $allowance=$term?max(0,(int)$term->replacement_allowance):0;
        // A cancelled replacement Lesson does not consume the Student's bounded Term allowance:
        // the occurrence it was meant to remedy is unresolved again and must be re-allocated by the
        // canonical rule. A delivered/authorised replacement remains consumed.
        $replacementLessonCount=(int)$this->scalar(
            "SELECT COUNT(*) FROM {$this->p}lessons WHERE term_id=%d AND record_model='canonical_term_lesson_v1' AND lesson_type='replacement' AND lifecycle_state<>'cancelled' AND archived_at IS NULL",
            $termId
        );
        $eligible=array();
        $consumedAbsenceOccurrences=0;
        $rows=$this->rows(
            "SELECT c.id case_id,c.lesson_id,c.schedule_version_id,c.occurrence_start_utc,c.state case_state,c.created_at,e.reason_code,
                    (SELECT r.id FROM {$this->p}lessons r WHERE r.canonical_replacement_origin_lesson_id=c.lesson_id AND r.record_model='canonical_term_lesson_v1' AND r.lesson_type='replacement' AND r.archived_at IS NULL ORDER BY r.id ASC LIMIT 1) replacement_lesson_id,
                    (SELECT d.outcome_code FROM {$this->p}canonical_lesson_delivery_outcomes d WHERE d.lesson_id=c.lesson_id AND d.applicable_slot=1 LIMIT 1) delivery_outcome,
                    (SELECT dd.decision_basis FROM {$this->p}canonical_attendance_decisions dd WHERE dd.case_id=c.id ORDER BY dd.decision_sequence DESC,dd.id DESC LIMIT 1) latest_basis
             FROM {$this->p}canonical_attendance_cases c
             INNER JOIN {$this->p}lessons l ON l.id=c.lesson_id AND l.term_id=%d AND l.record_model='canonical_term_lesson_v1' AND l.archived_at IS NULL AND l.lifecycle_state<>'cancelled' AND l.lesson_type<>'owed_replacement'
             INNER JOIN (
                 SELECT case_id,MAX(id) evidence_id
                 FROM {$this->p}canonical_attendance_evidence
                 WHERE source_kind='student' AND reason_code IN ('student_advance_absence','student_reports_missed_class')
                 GROUP BY case_id
             ) latest ON latest.case_id=c.id
             INNER JOIN {$this->p}canonical_attendance_evidence e ON e.id=latest.evidence_id
             WHERE c.id=(
                 SELECT MAX(c2.id) FROM {$this->p}canonical_attendance_cases c2
                 INNER JOIN {$this->p}canonical_attendance_evidence e2 ON e2.case_id=c2.id AND e2.source_kind='student' AND e2.reason_code IN ('student_advance_absence','student_reports_missed_class')
                 WHERE c2.lesson_id=c.lesson_id AND c2.schedule_version_id=c.schedule_version_id
             )
             ORDER BY c.created_at ASC,c.id ASC",
            $termId
        );
        foreach($rows as$row){
            $state=(string)$row->case_state;
            $outcome=(string)($row->delivery_outcome??'');
            $basis=(string)($row->latest_basis??'');
            if(in_array($outcome,array('delivered','teacher_non_delivery','review_required','cancelled'),true))continue;
            if(in_array($state,array('settled','adjudicated'),true))continue;
            if($state==='closed_no_change'&&in_array($basis,array('administrative_no_change','administrative_settle_delivered','administrative_teacher_non_delivery','administrative_review_required'),true))continue;
            // An accepted absence-driven schedule revision closes the original occurrence as
            // superseded. It is a confirmed use of the allowance, not a still-pending allocation.
            if($row->replacement_lesson_id===null&&($state==='superseded'||($state==='closed_no_change'&&$basis==='superseded'))){
                $consumedAbsenceOccurrences++;
                continue;
            }
            $key=(int)$row->lesson_id.':'.(int)$row->schedule_version_id;
            if(isset($eligible[$key]))continue;
            $eligible[$key]=array(
                'occurrence_key'=>$key,'lesson_id'=>(int)$row->lesson_id,'schedule_version_id'=>(int)$row->schedule_version_id,
                'case_id'=>(int)$row->case_id,'occurrence_start_utc'=>(string)$row->occurrence_start_utc,
                'reason_code'=>(string)$row->reason_code,'case_state'=>$state,'created_at'=>(string)$row->created_at,
                'replacement_lesson_id'=>$row->replacement_lesson_id===null?null:(int)$row->replacement_lesson_id,
            );
        }
        $used=$replacementLessonCount+$consumedAbsenceOccurrences;
        $pending=array_filter($eligible,static fn(array $row):bool=>$row['replacement_lesson_id']===null);
        $orderedKeys=array_keys($pending);
        $allocation=TermReplacementAllocationRule::allocate($allowance,$used,$orderedKeys);
        return array(
            'allowance'=>$allowance,'used'=>$used,'pending'=>(int)$allocation['pending'],
            'available'=>(int)$allocation['available'],
            'eligible_occurrences'=>$eligible,'allocated_occurrence_keys'=>$allocation['allocated_occurrence_keys'],
        );
    }

    /** Allocation facts for one exact Lesson occurrence. */
    public function lessonAbsenceAllocation(int $lessonId,int $scheduleVersionId,int $termId):array{
        $allocation=$this->termReplacementAllocation($termId);
        $key=$lessonId.':'.$scheduleVersionId;
        return array(
            'eligible'=>isset($allocation['eligible_occurrences'][$key]),
            'allocated'=>in_array($key,$allocation['allocated_occurrence_keys'],true),
            'allowance'=>$allocation['allowance'],'used'=>$allocation['used'],
            'pending'=>$allocation['pending'],'available'=>$allocation['available'],
        );
    }

    /** One canonical Lesson and its current applicable schedule version, or null if not eligible. */
    public function lessonContext(int $lessonId):?object{
        return $this->one(
            "SELECT l.id lesson_id,l.uid lesson_uid,l.reference_code lesson_reference,l.booking_request_id,l.teacher_id,l.student_id,l.enrolment_id,l.term_id,l.teacher_assignment_id,l.lifecycle_state,l.record_model,l.lesson_type,
                    v.id schedule_version_id,v.uid schedule_version_uid,v.starts_at_utc,v.ends_at_utc,v.occupied_ends_at_utc,v.duration_minutes,v.buffer_minutes,v.schedule_timezone
             FROM {$this->p}lessons l
             INNER JOIN {$this->p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1
             WHERE l.id=%d AND l.record_model='canonical_term_lesson_v1' AND l.archived_at IS NULL LIMIT 1",
            $lessonId
        );
    }
    public function lessonContextByUid(string $lessonUid):?object{
        $id=(int)$this->scalar("SELECT id FROM {$this->p}lessons WHERE uid=%s AND archived_at IS NULL LIMIT 1",$lessonUid);
        return $id>0?$this->lessonContext($id):null;
    }
    public function lessonIdentity(int $lessonId):?object{
        return $this->one(
            "SELECT l.id,l.uid,l.teacher_id,l.student_id,l.enrolment_id,l.term_id,l.teacher_assignment_id,l.lifecycle_state,l.record_model
             FROM {$this->p}lessons l WHERE l.id=%d AND l.archived_at IS NULL LIMIT 1",
            $lessonId
        );
    }
    public function versionIdByUid(string $uid):int{return(int)$this->scalar("SELECT id FROM {$this->p}canonical_lesson_schedule_versions WHERE uid=%s LIMIT 1",$uid);}

    /** Confirmed booking classes are not canonical Lessons and cannot be rescheduled by this workflow. */
    public function bookingClassByUid(string $uid):?object{return $this->one("SELECT * FROM {$this->p}booking_request_confirmations WHERE uid=%s LIMIT 1",$uid);}

    public function insertProposal(array $data):int{return $this->insert('lesson_reschedule_proposals',$data,'Reschedule proposal persistence failed');}
    public function updateProposal(int $id,int $expectedVersion,array $data):int{
        global $wpdb;$data['version']=$expectedVersion+1;
        $changed=$wpdb->update($this->p.'lesson_reschedule_proposals',$data,array('id'=>$id,'version'=>$expectedVersion));
        if($changed!==1)throw new \RuntimeException('Stale reschedule proposal');
        return(int)$changed;
    }
    public function insertEvent(array $data):int{return $this->insert('lesson_reschedule_events',$data,'Reschedule event persistence failed');}
    public function eventsFor(int $proposalId):array{return $this->rows("SELECT * FROM {$this->p}lesson_reschedule_events WHERE proposal_id=%d ORDER BY event_sequence,id",$proposalId);}

    public function insertNotification(array $data):int{return $this->insert('lesson_reschedule_notifications',$data,'Reschedule notification persistence failed');}
    public function pendingNotifications(int $limit=20):array{global $wpdb;$limit=max(1,min(50,$limit));return(array)$wpdb->get_results("SELECT * FROM {$this->p}lesson_reschedule_notifications WHERE state IN ('queued','retry') AND (next_attempt_at IS NULL OR next_attempt_at<=UTC_TIMESTAMP()) ORDER BY id ASC LIMIT ".$limit);}
    public function notification(int $id,bool $lock=false):?object{return $this->one("SELECT * FROM {$this->p}lesson_reschedule_notifications WHERE id=%d".($lock?' FOR UPDATE':''),$id);}
    public function updateNotification(int $id,array $data):int{
        global $wpdb;$changed=$wpdb->update($this->p.'lesson_reschedule_notifications',$data,array('id'=>$id));
        if($changed===false)throw new \RuntimeException('Reschedule notification update failed');
        return(int)$changed;
    }

    public function insertCalendarJob(array $data):int{return $this->insert('lesson_reschedule_calendar_jobs',$data,'Reschedule calendar job persistence failed');}
    public function pendingCalendarJobs(int $limit=10):array{global $wpdb;$limit=max(1,min(50,$limit));return(array)$wpdb->get_results("SELECT * FROM {$this->p}lesson_reschedule_calendar_jobs WHERE state IN ('queued','retry') AND (next_attempt_at IS NULL OR next_attempt_at<=UTC_TIMESTAMP()) ORDER BY id ASC LIMIT ".$limit);}
    public function calendarJob(int $id,bool $lock=false):?object{return $this->one("SELECT * FROM {$this->p}lesson_reschedule_calendar_jobs WHERE id=%d".($lock?' FOR UPDATE':''),$id);}
    public function updateCalendarJob(int $id,array $data):int{
        global $wpdb;$changed=$wpdb->update($this->p.'lesson_reschedule_calendar_jobs',$data,array('id'=>$id));
        if($changed===false)throw new \RuntimeException('Reschedule calendar job update failed');
        return(int)$changed;
    }

    /** Acquire the canonical per-Student scheduling root before final conflict validation. */
    public function ensureAndLockStudentRoot(int $studentId,string $now,int $actor):void{
        (new CanonicalLessonScheduleRepository())->ensureAndLockStudentRoot($studentId,$now,$actor);
    }

    /**
     * Authoritative Student-occupancy check across canonical and legacy Lessons plus
     * confirmed/in-flight booking classes. [start,end) is the occupied interval.
     * The single overlap/business rule lives in StudentOccupancyQuery.
     *
     * `$excludeBookingRequestId` is the booking being moved: its own confirmation is
     * stored against one of its requested times, so without it a reschedule or an
     * occupancy read for that booking reports the booking as conflicting with itself.
     */
    public function studentConflict(int $studentId,string $startsAtUtc,string $endsAtUtc,int $excludeLessonId,int $excludeBookingRequestId=0):array{
        $rows=StudentOccupancyQuery::conflicts($studentId,array(array('starts_at_utc'=>$startsAtUtc,'occupied_ends_at_utc'=>$endsAtUtc)),array('exclude_lesson_id'=>$excludeLessonId,'exclude_booking_request_id'=>$excludeBookingRequestId));
        $conflicts=array();
        foreach($rows as$row)$conflicts[]=array(
            'lesson_id'=>(int)$row['conflict_id'],
            'starts_at_utc'=>(string)$row['starts_at_utc'],
            'ends_at_utc'=>(string)$row['occupied_ends_at_utc'],
            'source'=>(string)$row['source'],
        );
        return $conflicts;
    }

    public function duplicate(\Throwable $e):?string{
        if(!preg_match("/Duplicate entry .* for key ['`](?:[^'`.]+\\.)?([^'`]+)['`]/i",$e->getMessage(),$m))return null;
        $key=strtolower($m[1]);
        return in_array($key,array('command_key_digest','decision_key_digest','idempotency_key','proposal_id','proposal_sequence','lesson_pending'),true)?$key:null;
    }

    private function one(string $sql,...$args):?object{global $wpdb;$row=$wpdb->get_row($wpdb->prepare($sql,...$args));PortalReadQuery::assertClean();return$row;}
    private function rows(string $sql,...$args):array{global $wpdb;$rows=$wpdb->get_results($wpdb->prepare($sql,...$args));PortalReadQuery::assertClean();return is_array($rows)?$rows:array();}
    private function scalar(string $sql,...$args):mixed{global $wpdb;$value=$wpdb->get_var($wpdb->prepare($sql,...$args));PortalReadQuery::assertClean();return$value;}
    private function insert(string $table,array $data,string $message):int{
        global $wpdb;$old=$wpdb->suppress_errors(true);$ok=$wpdb->insert($this->p.$table,$data);$error=$wpdb->last_error;$wpdb->suppress_errors($old);
        if($ok===false)throw new \RuntimeException($message.': '.$error);
        return(int)$wpdb->insert_id;
    }
}
