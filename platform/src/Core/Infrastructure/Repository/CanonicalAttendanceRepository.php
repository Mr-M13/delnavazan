<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

/**
 * Persistence boundary for canonical attendance intake, evidence and review decisions.
 *
 * This repository never writes Phase-O, Lesson lifecycle, obligation or replacement storage: it owns
 * intake cases, append-only evidence, append-only decisions/anomalies, digest-only command evidence
 * and the durable prospective-cutover policy row. Canonical delivery truth stays in Phase O.
 */
final class CanonicalAttendanceRepository {
    private string $p;
    public function __construct(){global $wpdb;$this->p=$wpdb->prefix.'dzn_';}
    public function begin():void{global $wpdb;if($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')===false||$wpdb->query('START TRANSACTION')===false)throw new \RuntimeException('Transaction start failed');}
    public function commit():void{global $wpdb;if($wpdb->query('COMMIT')===false)throw new \RuntimeException('Transaction commit failed');}
    public function rollback():void{global $wpdb;$wpdb->query('ROLLBACK');}

    /** One review aggregate per exact Lesson + canonical schedule version occurrence. */
    public function caseFor(int $lessonId,int $scheduleVersionId,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d".($lock?' FOR UPDATE':''),$lessonId,$scheduleVersionId);
    }
    /**
     * Checked read of the frozen case for one occurrence.
     *
     * A failed query throws instead of returning null, so organizer/policy resolution can never
     * mistake an unreadable case for "no case yet" and fall back to a different rule.
     */
    public function caseForChecked(int $lessonId,int $scheduleVersionId):?object{
        global $wpdb;
        $wpdb->last_error='';
        $row=$wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}canonical_attendance_cases WHERE lesson_id=%d AND schedule_version_id=%d",
            $lessonId,$scheduleVersionId
        ));
        if($wpdb->last_error!=='')throw new \RuntimeException('canonical_attendance_case_read_failed');
        return $row?:null;
    }
    public function caseById(int $caseId,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}canonical_attendance_cases WHERE id=%d".($lock?' FOR UPDATE':''),$caseId);
    }
    /** @return array<int,object> every durable conflict receipt recorded for one Lesson */
    public function conflictsForLesson(int $lessonId,bool $lock=false):array{
        global $wpdb;$suffix=$lock?' FOR UPDATE':'';
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}canonical_attendance_conflicts WHERE lesson_id=%d ORDER BY id{$suffix}",$lessonId))?:array();
    }
    public function casesForLesson(int $lessonId,bool $lock=false):array{
        global $wpdb;$suffix=$lock?' FOR UPDATE':'';
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}canonical_attendance_cases WHERE lesson_id=%d ORDER BY id{$suffix}",$lessonId))?:array();
    }
    public function casesForTerm(int $termId,bool $lock=false):array{
        global $wpdb;$suffix=$lock?' FOR UPDATE':'';
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}canonical_attendance_cases WHERE term_id=%d ORDER BY id{$suffix}",$termId))?:array();
    }
    /** Cases whose source Lesson belongs to the Term or Enrolment, unioned with the stored selector. */
    public function casesForEnrolment(int $enrolmentId,bool $lock=false):array{
        global $wpdb;$suffix=$lock?' FOR UPDATE':'';
        $sql="SELECT c.* FROM {$this->p}canonical_attendance_cases c WHERE c.enrolment_id=%d OR c.lesson_id IN (SELECT l.id FROM {$this->p}lessons l WHERE l.enrolment_id=%d AND l.record_model='canonical_term_lesson_v1') ORDER BY c.id{$suffix}";
        return $wpdb->get_results($wpdb->prepare($sql,$enrolmentId,$enrolmentId))?:array();
    }
    /**
     * Operator review queue: unresolved/reviewable cases only, oldest occurrence first.
     *
     * A case is bound to the exact schedule version that admitted it. Once a later revision
     * supersedes that version, the occurrence is historical: its evidence is retained, but it is
     * never presented as a current review item. This is the same schedule discipline the protected
     * occurrence read enforces.
     */
    /** Joined review-queue projection with authoritative class identity inputs. */
    private function reviewSelectSql():string{
        return "SELECT c.*,
            l.id joined_lesson_id,l.uid lesson_uid,l.reference_code lesson_reference,l.lesson_type,l.canonical_sequence lesson_sequence,
            l.record_model lesson_record_model,l.lifecycle_state lesson_state,l.archived_at lesson_archived_at,
            l.student_id lesson_student_id,l.teacher_id lesson_teacher_id,l.course_id lesson_course_id,
            l.enrolment_id lesson_enrolment_id,l.term_id lesson_term_id,l.teacher_assignment_id lesson_teacher_assignment_id,
            l.canonical_replacement_origin_lesson_id replacement_origin_lesson_id,
            v.id joined_version_id,v.uid version_uid,v.version_number,v.starts_at_utc version_starts_at_utc,v.ends_at_utc version_ends_at_utc,
            v.schedule_timezone version_timezone,v.local_wall_date version_local_date,v.local_wall_time version_local_time,
            v.applicable_slot version_applicable_slot,v.superseded_at version_superseded_at,
            v.enrolment_id version_enrolment_id,v.term_id version_term_id,v.teacher_id version_teacher_id,
            v.teacher_assignment_id version_teacher_assignment_id,
            s.id joined_student_id,s.display_name student_name,s.reference_code student_reference,s.uid student_uid,s.status student_status,
            t.id joined_teacher_id,t.display_name teacher_name,t.english_name teacher_english_name,t.persian_name teacher_persian_name,
            t.reference_code teacher_reference,t.uid teacher_uid,t.status teacher_status,
            co.id joined_course_id,co.uid course_uid,co.name_fa course_name_fa,co.name_en course_name_en,
            ins.id joined_instrument_id,ins.uid instrument_uid,ins.name_fa instrument_name_fa,ins.name_en instrument_name_en,
            term.id joined_term_id,term.uid term_uid,term.reference_code term_reference,term.sequence_number term_sequence,
            term.lesson_allocation term_lesson_allocation,term.lifecycle_state term_state,term.enrolment_id term_enrolment_id,
            en.id joined_enrolment_id,en.uid enrolment_uid,en.reference_code enrolment_reference,en.lifecycle_state enrolment_state,en.student_id enrolment_student_id,en.course_id enrolment_course_id,
            ta.id current_assignment_id,ta.enrolment_id current_assignment_enrolment_id,ta.teacher_id current_assignment_teacher_id,
            origin.id origin_lesson_id,origin.canonical_sequence origin_sequence,origin.lesson_type origin_type,
            origin.term_id origin_term_id,origin.enrolment_id origin_enrolment_id,origin.student_id origin_student_id,
            origin.teacher_id origin_teacher_id,origin.teacher_assignment_id origin_teacher_assignment_id,
            oa.id origin_assignment_id,oa.enrolment_id origin_assignment_enrolment_id,oa.teacher_id origin_assignment_teacher_id
            FROM {$this->p}canonical_attendance_cases c
            LEFT JOIN {$this->p}lessons l ON l.id=c.lesson_id
            LEFT JOIN {$this->p}canonical_lesson_schedule_versions v ON v.id=c.schedule_version_id AND v.lesson_id=c.lesson_id
            LEFT JOIN {$this->p}students s ON s.id=c.student_id
            LEFT JOIN {$this->p}teachers t ON t.id=c.teacher_id
            LEFT JOIN {$this->p}courses co ON co.id=l.course_id
            LEFT JOIN {$this->p}instruments ins ON ins.id=co.instrument_id
            LEFT JOIN {$this->p}terms term ON term.id=c.term_id
            LEFT JOIN {$this->p}enrolments en ON en.id=c.enrolment_id
            LEFT JOIN {$this->p}teacher_assignments ta ON ta.id=l.teacher_assignment_id
            LEFT JOIN {$this->p}lessons origin ON origin.id=l.canonical_replacement_origin_lesson_id
            LEFT JOIN {$this->p}teacher_assignments oa ON oa.id=origin.teacher_assignment_id";
    }

    /**
     * Current review queue with authoritative joins and lightweight SQL filters.
     * The controller remains read-only; no command/authority write occurs here.
     *
     * @param array{q?:string,class_type?:string,date_start_utc?:string,date_end_utc?:string} $filters
     * @return array<int,object>
     */
    public function reviewQueueDetailed(int $limit=100,array $filters=array()):array{
        global $wpdb;$limit=max(1,min(250,$limit));
        $where=array(
            "c.state IN ('open','ready_for_review','settlement_pending')",
            "(v.id IS NULL OR (v.applicable_slot=1 AND v.superseded_at IS NULL))",
            "NOT EXISTS (SELECT 1 FROM {$this->p}lesson_reschedule_proposals rp WHERE rp.lesson_id=c.lesson_id AND rp.created_at>=c.created_at AND ".\Delnavazan\Platform\Core\Application\LessonRescheduleService::activeResolutionSqlCondition('rp',$this->p.'canonical_lesson_schedule_versions').")",
        );
        $params=array();
        $q=trim((string)($filters['q']??''));
        if($q!==''){
            $like='%'.$wpdb->esc_like($q).'%';
            $where[]="(s.display_name LIKE %s OR s.reference_code LIKE %s OR s.uid LIKE %s OR t.display_name LIKE %s OR t.english_name LIKE %s OR t.persian_name LIKE %s OR t.reference_code LIKE %s OR t.uid LIKE %s)";
            array_push($params,$like,$like,$like,$like,$like,$like,$like,$like);
        }
        $type=(string)($filters['class_type']??'');
        if($type==='introductory')$where[]="l.lesson_type='introductory'";
        elseif($type==='replacement')$where[]="(l.lesson_type='replacement' OR l.lesson_type='owed_replacement')";
        elseif($type==='regular')$where[]="(l.lesson_type='standard' AND l.record_model='canonical_term_lesson_v1')";
        $start=trim((string)($filters['date_start_utc']??''));$end=trim((string)($filters['date_end_utc']??''));
        if($start!==''&&$end!==''){$where[]="v.starts_at_utc>=%s AND v.starts_at_utc<%s";$params[]=$start;$params[]=$end;}
        $sql=$this->reviewSelectSql().' WHERE '.implode(' AND ',$where)." ORDER BY c.occurrence_start_utc ASC,c.id ASC LIMIT {$limit}";
        if($params)$sql=$wpdb->prepare($sql,...$params);
        $rows=$wpdb->get_results($sql);
        if($wpdb->last_error!=='')throw new \RuntimeException('canonical_attendance_review_queue_read_failed');
        return is_array($rows)?$rows:array();
    }

    /** Joined case projection for server-side identity validation before a review command. */
    public function reviewCaseDetailed(int $caseId):?object{
        global $wpdb;
        $sql=$wpdb->prepare($this->reviewSelectSql().' WHERE c.id=%d LIMIT 1',$caseId);
        $row=$wpdb->get_row($sql);
        if($wpdb->last_error!=='')throw new \RuntimeException('canonical_attendance_review_case_read_failed');
        return $row?:null;
    }

    public function reviewQueue(int $limit=100):array{
        global $wpdb;$limit=max(1,min(250,$limit));
        // A pending or accepted replacement proposal is an in-progress party-led resolution. It is
        // deliberately not an administrator review item; three rejections/exhaustion remain visible.
        return $wpdb->get_results("SELECT c.* FROM {$this->p}canonical_attendance_cases c LEFT JOIN {$this->p}canonical_lesson_schedule_versions v ON v.id=c.schedule_version_id AND v.lesson_id=c.lesson_id WHERE c.state IN ('open','ready_for_review','settlement_pending') AND (v.id IS NULL OR (v.applicable_slot=1 AND v.superseded_at IS NULL)) AND NOT EXISTS (SELECT 1 FROM {$this->p}lesson_reschedule_proposals rp WHERE rp.lesson_id=c.lesson_id AND rp.created_at>=c.created_at AND ".\Delnavazan\Platform\Core\Application\LessonRescheduleService::activeResolutionSqlCondition('rp',$this->p.'canonical_lesson_schedule_versions').") ORDER BY c.occurrence_start_utc ASC,c.id ASC LIMIT {$limit}")?:array();
    }
    /** Current applicable settlement_pending cases, oldest occurrence first, for bounded recovery. */
    public function pendingSettlementCases(int $limit=25):array{
        global $wpdb;$limit=max(1,min(100,$limit));
        return $wpdb->get_results("SELECT c.* FROM {$this->p}canonical_attendance_cases c INNER JOIN {$this->p}canonical_lesson_schedule_versions v ON v.id=c.schedule_version_id AND v.lesson_id=c.lesson_id WHERE c.state='settlement_pending' AND v.applicable_slot=1 AND v.superseded_at IS NULL ORDER BY c.occurrence_start_utc ASC,c.id ASC LIMIT {$limit}")?:array();
    }
    /** Count current applicable settlement_pending cases for operator health reporting. */
    public function pendingSettlementCount():int{
        global $wpdb;
        return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->p}canonical_attendance_cases c INNER JOIN {$this->p}canonical_lesson_schedule_versions v ON v.id=c.schedule_version_id AND v.lesson_id=c.lesson_id WHERE c.state='settlement_pending' AND v.applicable_slot=1 AND v.superseded_at IS NULL");
    }
    public function insertCase(array $data):int{return $this->insert('canonical_attendance_cases',$data,'Canonical attendance case persistence failed');}
    public function updateCaseState(int $caseId,int $expectedVersion,string $state,?int $latestDecisionId,string $now,int $actor):void{
        global $wpdb;
        $changed=$wpdb->update($this->p.'canonical_attendance_cases',array(
            'state'=>$state,'case_version'=>$expectedVersion+1,'latest_decision_id'=>$latestDecisionId,'updated_at'=>$now,'updated_by'=>$actor,
        ),array('id'=>$caseId,'case_version'=>$expectedVersion));
        if($changed!==1)throw new \RuntimeException('Stale canonical attendance case');
    }

    public function evidenceForCase(int $caseId,bool $lock=false):array{
        $suffix=$lock?' FOR UPDATE':'';
        return $this->rowsChecked('canonical_attendance_evidence_read_failed',"SELECT * FROM {$this->p}canonical_attendance_evidence WHERE case_id=%d ORDER BY id{$suffix}",$caseId);
    }
    public function evidenceByEventKey(string $eventKeyDigest,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}canonical_attendance_evidence WHERE provider_event_key_digest=%s".($lock?' FOR UPDATE':''),$eventKeyDigest);
    }
    public function evidence(int $evidenceId,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}canonical_attendance_evidence WHERE id=%d".($lock?' FOR UPDATE':''),$evidenceId);
    }
    public function insertEvidence(array $data):int{return $this->insert('canonical_attendance_evidence',$data,'Canonical attendance evidence persistence failed');}

    public function decisionsForCase(int $caseId,bool $lock=false):array{
        $suffix=$lock?' FOR UPDATE':'';
        return $this->rowsChecked('canonical_attendance_decision_read_failed',"SELECT * FROM {$this->p}canonical_attendance_decisions WHERE case_id=%d ORDER BY decision_sequence,id{$suffix}",$caseId);
    }
    public function decision(int $decisionId,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}canonical_attendance_decisions WHERE id=%d".($lock?' FOR UPDATE':''),$decisionId);
    }
    public function latestDecision(int $caseId,bool $lock=false):?object{
        return $this->rowChecked('canonical_attendance_decision_read_failed',"SELECT * FROM {$this->p}canonical_attendance_decisions WHERE case_id=%d ORDER BY decision_sequence DESC,id DESC LIMIT 1".($lock?' FOR UPDATE':''),$caseId);
    }
    public function maxDecisionSequence(int $caseId):int{
        global $wpdb;return(int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(decision_sequence),0) FROM {$this->p}canonical_attendance_decisions WHERE case_id=%d",$caseId));
    }
    /** The highest recorded assessment overlap for one case; used for the final settlement record only. */
    public function maxAssessmentOverlap(int $caseId):int{
        global $wpdb;return(int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(qualifying_overlap_seconds),0) FROM {$this->p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment'",$caseId));
    }
    public function insertDecision(array $data):int{return $this->insert('canonical_attendance_decisions',$data,'Canonical attendance decision persistence failed');}

    public function anomaliesForCase(int $caseId):array{
        return $this->rowsChecked('canonical_attendance_anomaly_read_failed',"SELECT * FROM {$this->p}canonical_attendance_case_anomalies WHERE case_id=%d ORDER BY id",$caseId);
    }

    /**
     * Only the anomalies raised by the case's latest assessment.
     *
     * Anomaly rows are append-only history: a later eligible assessment does not delete the blockers
     * recorded by an earlier one. The administrator review screen must show what the current
     * assessment still raises, otherwise a settled or auto-eligible case displays stale blockers as
     * if they were live. Once an administrator adjudicates, the earlier assessment is history too.
     *
     * @return array<int,object>
     */
    public function currentAnomaliesForCase(int $caseId):array{
        $latest=$this->latestDecision($caseId);
        if(!$latest||!in_array((string)$latest->decision_kind,array('assessment','anomaly_opened'),true))return array();
        $assessmentId=(int)$this->varChecked('canonical_attendance_decision_read_failed',"SELECT id FROM {$this->p}canonical_attendance_decisions WHERE case_id=%d AND decision_kind='assessment' ORDER BY decision_sequence DESC,id DESC LIMIT 1",$caseId);
        if($assessmentId<1)return array();
        return $this->rowsChecked('canonical_attendance_anomaly_read_failed',"SELECT * FROM {$this->p}canonical_attendance_case_anomalies WHERE case_id=%d AND decision_id=%d ORDER BY id",$caseId,$assessmentId);
    }
    public function insertAnomaly(array $data):int{return $this->insert('canonical_attendance_case_anomalies',$data,'Canonical attendance anomaly persistence failed');}

    public function command(string $digest):?object{
        return $this->one("SELECT * FROM {$this->p}canonical_attendance_commands WHERE command_key_digest=%s",$digest);
    }
    public function insertCommand(array $data):int{return $this->insert('canonical_attendance_commands',$data,'Canonical attendance command persistence failed');}

    /**
     * Durable prospective cutover policy. No production cutover is performed by migration.
     *
     * Applicability is deterministic from the occurrence instant: the applicable policy for an
     * occurrence is the most recently activated policy whose cutover instant has already passed for
     * that occurrence. A later policy can never reinterpret an earlier admitted occurrence, because
     * every case stores the exact policy row that admitted it.
     */
    public function policy(int $policyId,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}canonical_attendance_cutover_policies WHERE id=%d".($lock?' FOR UPDATE':''),$policyId);
    }
    /** One immutable cutover policy per exact cutover instant. */
    public function policyForInstant(string $cutoverUtc,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}canonical_attendance_cutover_policies WHERE cutover_utc=%s".($lock?' FOR UPDATE':''),$cutoverUtc);
    }
    /** @return array<int,object> policies whose cutover has passed for this occurrence, newest cutover first. */
    public function policiesAtOrBefore(string $occurrenceStartUtc,bool $lock=false):array{
        global $wpdb;$suffix=$lock?' FOR UPDATE':'';
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}canonical_attendance_cutover_policies WHERE cutover_utc<=%s ORDER BY cutover_utc DESC{$suffix}",$occurrenceStartUtc))?:array();
    }
    public function applicablePolicy(string $occurrenceStartUtc,bool $lock=false):?object{
        $rows=$this->policiesAtOrBefore($occurrenceStartUtc,$lock);
        if(!$rows)return null;
        // No database-insertion-id tie-breaker is ever permitted: if corrupted/legacy data contains
        // several policies at the same newest cutover instant, applicability is ambiguous and must
        // fail closed rather than silently pick one by id.
        $max=(string)$rows[0]->cutover_utc;
        $matching=array();
        foreach($rows as$row)if((string)$row->cutover_utc===$max)$matching[]=$row;
        if(count($matching)>1)throw new \RuntimeException('cutover_policy_ambiguous');
        return $matching[0];
    }
    public function latestPolicy():?object{
        return $this->one("SELECT * FROM {$this->p}canonical_attendance_cutover_policies ORDER BY cutover_utc DESC LIMIT 1");
    }
    public function insertCutoverPolicy(array $data):int{return $this->insert('canonical_attendance_cutover_policies',$data,'Canonical attendance cutover policy persistence failed');}

    /** Durable provider-neutral participant identity registry: the only provider identity authority. */
    public function mapping(int $mappingId,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}canonical_attendance_participant_mappings WHERE id=%d".($lock?' FOR UPDATE':''),$mappingId);
    }
    /** @return array<int,object> every mapping row recorded for one provider account and role */
    public function mappingsForAccount(string $providerCode,string $accountDigest,string $role,bool $lock=false):array{
        global $wpdb;$suffix=$lock?' FOR UPDATE':'';
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}canonical_attendance_participant_mappings WHERE provider_code=%s AND provider_account_digest=%s AND participant_role=%s ORDER BY id{$suffix}",$providerCode,$accountDigest,$role))?:array();
    }
    /** @param array<int,string> $digests @return array<int,object> */
    public function mappingsForDigests(array $digests,bool $lock=false):array{
        global $wpdb;$digests=array_values(array_unique(array_filter($digests,static fn($d)=>is_string($d)&&$d!=='')));
        if(!$digests)return array();
        $suffix=$lock?' FOR UPDATE':'';
        $in=implode(',',array_fill(0,count($digests),'%s'));
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}canonical_attendance_participant_mappings WHERE provider_account_digest IN ({$in}) ORDER BY id{$suffix}",...$digests))?:array();
    }
    public function insertMapping(array $data):int{return $this->insert('canonical_attendance_participant_mappings',$data,'Canonical attendance participant mapping persistence failed');}
    /** Verified independently provisioned organizer/liaison provider accounts, excluded from presence.
     *
     * Legacy timing-correlated liaison rows were inserted by the system with recorded_by=0 and are
     * no longer trusted; only a mapping intentionally recorded by an authenticated authority
     * (recorded_by>0) can exclude a provider account from presence counting.
     *
     * @return array<int,string>
     */
    /** All independently recorded verified liaison rows, including stale bindings for conflict checks. */
    public function verifiedLiaisonMappings(string $providerCode='google_meet'):array{
        global $wpdb;
        $wpdb->last_error='';
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}canonical_attendance_participant_mappings WHERE provider_code=%s AND participant_role='liaison' AND state='verified' AND revoked_at IS NULL AND recorded_by>0 ORDER BY id",$providerCode));
        if($wpdb->last_error!==''||!is_array($rows))throw new \RuntimeException('canonical_attendance_liaison_read_failed');
        return $rows;
    }
    /** @param array<int,string> $digests @return array<int,string> verified Teacher/Student digests among the set */
    public function verifiedParticipantDigests(string $providerCode,array $digests):array{
        global $wpdb;
        $digests=array_values(array_unique(array_filter(array_map('strval',$digests),static fn($d)=>$d!=='')));
        if(!$digests)return array();
        $in=implode(',',array_fill(0,count($digests),'%s'));
        $wpdb->last_error='';
        $rows=$wpdb->get_col($wpdb->prepare("SELECT DISTINCT provider_account_digest FROM {$this->p}canonical_attendance_participant_mappings WHERE provider_code=%s AND participant_role IN ('teacher','student') AND state='verified' AND revoked_at IS NULL AND provider_account_digest IN ({$in})",$providerCode,...$digests));
        if($wpdb->last_error!==''||!is_array($rows))throw new \RuntimeException('canonical_attendance_participant_read_failed');
        return array_values(array_unique(array_map('strval',$rows)));
    }
    /** Append the explicit operator revocation evidence for one liaison mapping (same transaction). */
    public function insertLiaisonRevocationAudit(int $mappingId,string $providerCode,string $evidenceReference,int $actor,string $idempotencyKey,string $now):void{
        global $wpdb;
        $detail=array('mapping_id'=>$mappingId,'provider_code'=>$providerCode,'participant_role'=>'liaison','participant_id'=>0,'evidence_reference'=>$evidenceReference);
        $encoded=function_exists('wp_json_encode')?wp_json_encode($detail,JSON_UNESCAPED_SLASHES):json_encode($detail,JSON_UNESCAPED_SLASHES);
        $wpdb->last_error='';
        $inserted=$wpdb->insert($this->p.'platform_audit_events',array(
            'aggregate_type'=>'canonical_attendance_mapping','aggregate_id'=>$mappingId,
            'event_type'=>'canonical_attendance.liaison_revoked','actor_type'=>'user','actor_id'=>$actor,
            'reason_code'=>'operator_liaison_revocation','safe_detail'=>is_string($encoded)?$encoded:null,
            'idempotency_key'=>$idempotencyKey,'occurred_at'=>$now,
        ));
        if($inserted!==1||$wpdb->last_error!=='')throw new \RuntimeException('canonical_attendance_mapping_audit_failed');
    }
    /** @return array<int,object> legacy system-created liaison rows to retire (never independently verified ones). */
    public function activeLiaisonMappings(string $providerCode='google_meet'):array{
        global $wpdb;
        $wpdb->last_error='';
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}canonical_attendance_participant_mappings WHERE provider_code=%s AND participant_role='liaison' AND state='verified' AND revoked_at IS NULL AND recorded_by=0 ORDER BY id",$providerCode));
        if($wpdb->last_error!==''||!is_array($rows))throw new \RuntimeException('canonical_attendance_liaison_read_failed');
        return $rows;
    }
    /**
     * Retire one exact legacy timing-derived liaison row with a conditional system-only update.
     *
     * The predicate rechecks recorded_by=0, role, state, revocation and the exact row version, so
     * a concurrent independently verified or newer row can never be revoked by a stale digest.
     */
    public function revokeLegacyLiaisonMapping(int $mappingId,int $expectedVersion,string $now):void{
        global $wpdb;
        $wpdb->last_error='';
        $changed=$wpdb->query($wpdb->prepare(
            "UPDATE {$this->p}canonical_attendance_participant_mappings SET state='revoked',revoked_at=%s,mapping_version=mapping_version+1,updated_at=%s,updated_by=0 WHERE id=%d AND mapping_version=%d AND participant_role='liaison' AND state='verified' AND revoked_at IS NULL AND recorded_by=0",
            $now,$now,$mappingId,$expectedVersion
        ));
        if($wpdb->last_error!=='')throw new \RuntimeException('legacy_liaison_mapping_update_failed');
        if($changed!==1)throw new \RuntimeException('legacy_liaison_mapping_stale');
    }

    /**
     * Conflict receipts attached to a case that is still open.
     *
     * The conflict ledger is append-only and has no resolution column, so the owning case state is
     * the only resolution signal. Querying a `resolved_at` column here made the attendance health
     * check fail permanently with `diagnostic_query_failed`.
     */
    public function unresolvedConflictCount():int{
        global $wpdb;
        $value=$wpdb->get_var("SELECT COUNT(*) FROM {$this->p}canonical_attendance_conflicts c INNER JOIN {$this->p}canonical_attendance_cases k ON k.id=c.case_id WHERE k.state NOT IN ('confirmed','resolved','closed','cancelled')");
        if($wpdb->last_error!=='')throw new \RuntimeException('attendance_conflict_query_failed');
        return (int)$value;
    }
    public function updateMappingState(int $mappingId,int $expectedVersion,string $state,?string $revokedAt,string $now,int $actor):void{
        global $wpdb;
        $changed=$wpdb->update($this->p.'canonical_attendance_participant_mappings',array(
            'state'=>$state,'revoked_at'=>$revokedAt,'mapping_version'=>$expectedVersion+1,'updated_at'=>$now,'updated_by'=>$actor,
        ),array('id'=>$mappingId,'mapping_version'=>$expectedVersion));
        if($changed!==1)throw new \RuntimeException('Stale canonical attendance participant mapping');
    }
    /**
     * Record or refresh an authoritative mapping through the identity service.
     *
     * Unlike a state-only transition this also refreshes provenance/evidence digests and
     * recorded_by/recorded_at, so an authenticated operator explicitly upgrading a legacy
     * system-created row establishes the recorded_by>0 trust required for organizer liaison
     * exclusion. Version-conditioned update preserves concurrent-writer serialization.
     */
    public function updateMappingVerification(int $mappingId,int $expectedVersion,string $state,?string $revokedAt,string $provenanceDigest,string $evidenceReferenceDigest,string $now,int $actor):void{
        global $wpdb;
        $changed=$wpdb->update($this->p.'canonical_attendance_participant_mappings',array(
            'state'=>$state,'revoked_at'=>$revokedAt,'provenance_digest'=>$provenanceDigest,
            'evidence_reference_digest'=>$evidenceReferenceDigest,'verified_at'=>$now,'recorded_at'=>$now,
            'recorded_by'=>$actor,'mapping_version'=>$expectedVersion+1,'updated_at'=>$now,'updated_by'=>$actor,
        ),array('id'=>$mappingId,'mapping_version'=>$expectedVersion));
        if($changed!==1)throw new \RuntimeException('Stale canonical attendance participant mapping');
    }

    /** Append-only durable conflict receipts: changed or cross-context provider events under one key. */
    public function insertConflict(array $data):int{return $this->insert('canonical_attendance_conflicts',$data,'Canonical attendance conflict persistence failed');}
    public function conflictsForCase(int $caseId):array{
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}canonical_attendance_conflicts WHERE case_id=%d ORDER BY id",$caseId))?:array();
    }
    public function conflictForEventKey(string $eventKeyDigest,int $caseId):?object{
        return $this->one("SELECT * FROM {$this->p}canonical_attendance_conflicts WHERE provider_event_key_digest=%s AND case_id=%d ORDER BY id LIMIT 1",$eventKeyDigest,$caseId);
    }

    public function duplicate(\Throwable $e):?string{
        if(!preg_match("/Duplicate entry .* for key ['`](?:[^'`.]+\\.)?([^'`]+)['`]/i",$e->getMessage(),$m))return null;
        $key=strtolower($m[1]);
        return in_array($key,array('command_key_digest','provider_event_key_digest','case_occurrence','decision_sequence','uid','cutover_instant','provider_identity'),true)?$key:null;
    }
    /** Read-only transaction-state diagnostic: zero means no transaction is open on this connection. */
    public function openTransactions():int{
        global $wpdb;
        $value=$wpdb->get_var('SELECT @@in_transaction');
        return $value===null?-1:(int)$value;
    }
    private function one(string $sql,...$args):?object{global $wpdb;return $wpdb->get_row($wpdb->prepare($sql,...$args));}
    /** Checked array read: a SQL error throws instead of masquerading as an empty result. */
    private function rowsChecked(string $errorCode,string $sql,...$args):array{
        global $wpdb;
        $wpdb->last_error='';
        $statement=$args?$wpdb->prepare($sql,...$args):$sql;
        $rows=$wpdb->get_results($statement);
        if($wpdb->last_error!==''||!is_array($rows))throw new \RuntimeException($errorCode);
        return $rows;
    }
    /** Checked single-row read: null is only a genuine no-row result. */
    private function rowChecked(string $errorCode,string $sql,...$args):?object{
        global $wpdb;
        $wpdb->last_error='';
        $statement=$args?$wpdb->prepare($sql,...$args):$sql;
        $row=$wpdb->get_row($statement);
        if($wpdb->last_error!=='')throw new \RuntimeException($errorCode);
        return $row?:null;
    }
    /** Checked scalar read: SQL failure throws, null is only a genuine SQL NULL result. */
    private function varChecked(string $errorCode,string $sql,...$args):mixed{
        global $wpdb;
        $wpdb->last_error='';
        $statement=$args?$wpdb->prepare($sql,...$args):$sql;
        $value=$wpdb->get_var($statement);
        if($wpdb->last_error!=='')throw new \RuntimeException($errorCode);
        return $value;
    }
    private function insert(string $table,array $data,string $message):int{
        global $wpdb;
        $old=$wpdb->suppress_errors(true);
        $ok=$wpdb->insert($this->p.$table,$data);
        $error=$wpdb->last_error;
        $wpdb->suppress_errors($old);
        if($ok===false)throw new \RuntimeException($message.': '.$error);
        return(int)$wpdb->insert_id;
    }
}
