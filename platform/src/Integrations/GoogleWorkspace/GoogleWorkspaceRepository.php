<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

/**
 * Persistence for the centralized Google Workspace classroom.
 *
 * Raw OAuth material is never written here; it is sealed by the integration secret service. Raw
 * Meet/Calendar references are sealed by the provider reference vault. This repository stores
 * digests for identity and command idempotency and only the minimum operational identifiers
 * (classroom row, event digest, recording resource name, Drive file id).
 */
final class GoogleWorkspaceRepository {
    private string $p;

    public function __construct(){global $wpdb;$this->p=$wpdb->prefix.'dzn_';}

    public function begin():void{global $wpdb;if($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')===false||$wpdb->query('START TRANSACTION')===false)throw new \RuntimeException('meet_transaction_start_failed');}
    public function commit():void{global $wpdb;if($wpdb->query('COMMIT')===false)throw new \RuntimeException('meet_transaction_commit_failed');}
    public function rollback():void{global $wpdb;$wpdb->query('ROLLBACK');}
    public function acquireLock(string $name,int $timeout=5):bool{global $wpdb;return (int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)',$name,$timeout))===1;}
    public function releaseLock(string $name):void{global $wpdb;$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));}

    // ---- Workspace connection ---------------------------------------------------------------
    public function activeConnection(bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_workspace_connections WHERE active_slot=1 AND connection_state IN ('connected','refresh_failed') ORDER BY id DESC LIMIT 1".($lock?' FOR UPDATE':''));
    }
    /**
     * Checked read of the active organizer connection for organizer-safety decisions.
     *
     * A failed query throws instead of returning null, so a database failure can never look like
     * an absent organizer authority.
     */
    public function organizerConnection():?object{
        global $wpdb;
        $wpdb->last_error='';
        $row=$wpdb->get_row("SELECT * FROM {$this->p}meet_workspace_connections WHERE active_slot=1 AND connection_state IN ('connected','refresh_failed') ORDER BY id DESC LIMIT 1");
        if($wpdb->last_error!=='')throw new \RuntimeException('meet_organizer_connection_read_failed');
        return $row?:null;
    }
    /**
     * Checked read of organizer connection lifecycles overlapping one occurrence window.
     *
     * Historical disconnected/revoked rows are included when their connected lifecycle overlapped
     * the occurrence, and authorizing rows with no connected instant are excluded. A failed query
     * throws so unreadable organizer history can never look like an occurrence without an organizer.
     *
     * @return array<int,object>
     */
    public function organizerConnectionsForOccurrence(string $startUtc,string $endUtc):array{
        global $wpdb;
        $wpdb->last_error='';
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}meet_workspace_connections WHERE connected_at IS NOT NULL AND connected_at<=%s AND (disconnected_at IS NULL OR disconnected_at>=%s) AND (revoked_at IS NULL OR revoked_at>=%s) ORDER BY id",
            $endUtc,$startUtc,$startUtc
        ));
        if($wpdb->last_error!==''||!is_array($rows))throw new \RuntimeException('meet_organizer_connection_read_failed');
        return $rows;
    }
    public function connection(int $id,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_workspace_connections WHERE id=%d".($lock?' FOR UPDATE':''),$id);
    }
    public function connectionByState(string $state):?object{
        return $this->row("SELECT * FROM {$this->p}meet_workspace_connections WHERE connection_state=%s ORDER BY id DESC LIMIT 1",$state);
    }
    public function insertConnection(array $data):int{return $this->insert('meet_workspace_connections',$data);}
    public function updateConnection(int $id,array $data,array $where):int{return $this->update('meet_workspace_connections',$data,array_merge(array('id'=>$id),$where));}

    public function credential(int $connectionId,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_workspace_credentials WHERE connection_id=%d AND state='active' ORDER BY credential_sequence DESC,id DESC LIMIT 1".($lock?' FOR UPDATE':''),$connectionId);
    }
    public function insertCredential(array $data):int{
        global $wpdb;
        $data['credential_sequence']=(int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(credential_sequence),0) FROM {$this->p}meet_workspace_credentials WHERE connection_id=%d",(int)$data['connection_id']))+1;
        return $this->insert('meet_workspace_credentials',$data);
    }
    public function updateCredential(int $id,array $data,array $where):int{return $this->update('meet_workspace_credentials',$data,array_merge(array('id'=>$id),$where));}

    // ---- Authorizations ---------------------------------------------------------------------
    public function authorizationByState(string $digest,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_workspace_authorizations WHERE state_digest=%s".($lock?' FOR UPDATE':''),$digest);
    }
    public function insertAuthorization(array $data):int{return $this->insert('meet_workspace_authorizations',$data);}
    public function updateAuthorization(int $id,array $data,array $where):int{return $this->update('meet_workspace_authorizations',$data,array_merge(array('id'=>$id),$where));}

    // ---- Classrooms -------------------------------------------------------------------------
    public function classroom(int $id,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_classrooms WHERE id=%d".($lock?' FOR UPDATE':''),$id);
    }
    public function classroomByUid(string $uid,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_classrooms WHERE uid=%s".($lock?' FOR UPDATE':''),$uid);
    }
    public function activeClassroomForLesson(int $lessonId,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_classrooms WHERE lesson_id=%d AND active_slot=1".($lock?' FOR UPDATE':''),$lessonId);
    }
    public function activeClassroomForBooking(int $confirmationId,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_classrooms WHERE booking_confirmation_id=%d AND active_slot=1".($lock?' FOR UPDATE':''),$confirmationId);
    }
    /** Latest history row, used only to report/recover a blocked projection without reviving history. */
    public function latestClassroomForLesson(int $lessonId):?object{
        return $this->row("SELECT * FROM {$this->p}meet_classrooms WHERE lesson_id=%d ORDER BY id DESC LIMIT 1",$lessonId);
    }
    public function latestClassroomForBooking(int $confirmationId):?object{
        return $this->row("SELECT * FROM {$this->p}meet_classrooms WHERE booking_confirmation_id=%d ORDER BY id DESC LIMIT 1",$confirmationId);
    }
    /** God Mode test sessions are classified by their own aggregate, never by a fabricated Lesson. */
    public function activeClassroomForTestSession(int $testSessionId,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_classrooms WHERE test_session_id=%d AND active_slot=1".($lock?' FOR UPDATE':''),$testSessionId);
    }
    public function latestClassroomForTestSession(int $testSessionId):?object{
        return $this->row("SELECT * FROM {$this->p}meet_classrooms WHERE test_session_id=%d ORDER BY id DESC LIMIT 1",$testSessionId);
    }
    public function insertClassroom(array $data):int{return $this->insert('meet_classrooms',$data);}
    public function updateClassroom(int $id,array $data,array $where):int{return $this->update('meet_classrooms',$data,array_merge(array('id'=>$id),$where));}
    /** Classrooms whose lesson has ended and which still need recording/attendance reconciliation. */
    public function dueReconciliation(int $limit=20):array{
        $limit=max(1,min(100,$limit));
        $now=time();
        // Poll for up to seven days after the lesson, at most every 30 minutes, so late recording
        // processing and pause/resume artifacts are still discovered without a permanent hot loop.
        return $this->rows("SELECT * FROM {$this->p}meet_classrooms WHERE classroom_state IN ('ready','rescheduled') AND ends_at_utc<=%s AND ends_at_utc>=%s AND updated_at<=%s ORDER BY ends_at_utc ASC LIMIT ".$limit,
            gmdate('Y-m-d H:i:s',$now),gmdate('Y-m-d H:i:s',$now-7*86400),gmdate('Y-m-d H:i:s',$now-1800));
    }
    /**
     * Booking classrooms whose introductory stage is due for the default completion decision.
     *
     * The owner-directed workflow treats an ended introduction as delivered by default: once the
     * assessment deadline has passed, a classroom with no recorded outcome is selected so the
     * continuation payment link always goes out, even when Google Meet produced no qualifying
     * participant evidence. A wrong completion is recoverable by scheduling a replacement
     * introduction, which carries no new payment. Only the current active slot of a confirmed,
     * non-erased booking is eligible, and only once the confirmation schedule still matches the
     * classroom it was created for.
     */
    public function dueIntroCompletions(string $dueBefore,string $oldest,string $eligibleFrom,int $limit=20,array $exclusion=array()):array{
        $limit=max(1,min(100,$limit));
        $exclusionSql=isset($exclusion['sql'])&&is_string($exclusion['sql'])?$exclusion['sql']:'';
        $args=array($dueBefore,$oldest,$eligibleFrom);
        if(!empty($exclusion['args'])&&is_array($exclusion['args']))$args=array_merge($args,$exclusion['args']);
        return $this->rows("SELECT m.*,c.uid AS confirmation_uid,c.booking_request_id AS request_id,c.id AS confirmation_id".
            " FROM {$this->p}meet_classrooms m".
            " INNER JOIN {$this->p}booking_request_confirmations c ON c.id=m.booking_confirmation_id".
            " INNER JOIN {$this->p}booking_requests r ON r.id=c.booking_request_id".
            " LEFT JOIN {$this->p}booking_request_intro_outcomes o ON o.booking_request_id=c.booking_request_id".
            " WHERE (m.lesson_id IS NULL OR m.lesson_id=0) AND m.active_slot=1 AND m.booking_confirmation_id IS NOT NULL".
            " AND m.classroom_state IN ('ready','rescheduled')".
            " AND c.state='confirmed' AND r.privacy_erased_at IS NULL AND r.student_id>0".
            " AND c.starts_at_utc=m.starts_at_utc AND c.ends_at_utc=m.ends_at_utc".
            " AND m.ends_at_utc<=%s AND m.ends_at_utc>=%s AND c.ends_at_utc>=%s".
            " AND o.id IS NULL".
            "{$exclusionSql} ORDER BY m.ends_at_utc ASC,m.id ASC LIMIT ".$limit,
            ...$args);
    }
    /** Future canonical classrooms for the pre-lesson configuration sync. */
    public function upcoming(int $limit=50):array{
        $limit=max(1,min(200,$limit));
        // Only the active classroom slot is upcoming. Inactive/blocked history rows share the
        // future lesson time; including them let 100 disabled history rows crowd out the real
        // active configured classrooms in the bounded worker convergence pass.
        return $this->rows("SELECT * FROM {$this->p}meet_classrooms WHERE active_slot=1 AND classroom_state IN ('provisioning','ready','rescheduled','failed','blocked') AND starts_at_utc>=%s AND (cohost_next_attempt_at IS NULL OR cohost_next_attempt_at<=%s) ORDER BY starts_at_utc ASC LIMIT ".$limit,gmdate('Y-m-d H:i:s',time()-3600),gmdate('Y-m-d H:i:s'));
    }

    /**
     * Future authorised term lessons whose current schedule has no active classroom.
     *
     * Discovery is deliberately date-bounded and read-only. It never selects a cancelled, completed
     * or archived lesson, and it cannot change canonical lesson or schedule state.
     */
    public function missingLessonClassrooms(int $limit=50):array{
        $limit=max(1,min(500,$limit));
        return $this->rows(
            "SELECT l.id AS lesson_id,l.uid AS lesson_uid,l.teacher_id,l.student_id,l.lifecycle_state,
                    v.id AS schedule_version_id,v.uid AS schedule_version_uid,
                    v.starts_at_utc,v.ends_at_utc,v.schedule_timezone
             FROM {$this->p}lessons l
             INNER JOIN {$this->p}canonical_lesson_schedule_versions v
                     ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL
             LEFT JOIN {$this->p}meet_classrooms c
                    ON c.lesson_id=l.id AND c.active_slot=1
             WHERE l.record_model='canonical_term_lesson_v1'
               AND l.lifecycle_state='authorised' AND l.archived_at IS NULL
               AND v.starts_at_utc>=%s
               AND c.id IS NULL
             ORDER BY v.starts_at_utc ASC,l.id ASC LIMIT ".$limit,
            gmdate('Y-m-d H:i:s')
        );
    }

    /** Future confirmed introductory bookings with no active organizer classroom. */
    public function missingBookingClassrooms(int $limit=50):array{
        $limit=max(1,min(500,$limit));
        return $this->rows(
            "SELECT c.id AS confirmation_id,c.uid AS confirmation_uid,c.teacher_id,c.booking_request_id,
                    c.version AS confirmation_version,c.starts_at_utc,c.ends_at_utc,
                    c.schedule_timezone,c.state AS confirmation_state
             FROM {$this->p}booking_request_confirmations c
             LEFT JOIN {$this->p}meet_classrooms m
                    ON m.booking_confirmation_id=c.id AND m.active_slot=1
             WHERE c.state='confirmed' AND c.starts_at_utc>=%s AND m.id IS NULL
             ORDER BY c.starts_at_utc ASC,c.id ASC LIMIT ".$limit,
            gmdate('Y-m-d H:i:s')
        );
    }

    /** Active booking classrooms whose confirmation instant no longer matches the provider event. */
    public function staleBookingClassrooms(int $limit=50):array{
        $limit=max(1,min(500,$limit));
        return $this->rows(
            "SELECT m.*,c.uid AS confirmation_uid,c.state AS confirmation_state,
                    c.version AS confirmation_version,c.teacher_id AS confirmation_teacher_id,
                    c.starts_at_utc AS current_starts_at_utc,c.ends_at_utc AS current_ends_at_utc,
                    c.schedule_timezone AS current_schedule_timezone
             FROM {$this->p}meet_classrooms m
             INNER JOIN {$this->p}booking_request_confirmations c ON c.id=m.booking_confirmation_id
             WHERE m.active_slot=1 AND m.booking_confirmation_id IS NOT NULL
               AND c.state='confirmed'
               AND c.starts_at_utc>=%s
               AND (m.starts_at_utc<>c.starts_at_utc OR m.ends_at_utc<>c.ends_at_utc)
             ORDER BY c.starts_at_utc ASC,m.id ASC LIMIT ".$limit,
            gmdate('Y-m-d H:i:s')
        );
    }

    /** Active lesson classrooms whose current schedule version is newer than the provider projection. */
    public function staleLessonClassrooms(int $limit=50):array{
        $limit=max(1,min(500,$limit));
        return $this->rows(
            "SELECT c.*,l.uid AS lesson_uid,v.id AS current_schedule_version_id,
                    v.uid AS current_schedule_version_uid,v.starts_at_utc AS current_starts_at_utc,
                    v.ends_at_utc AS current_ends_at_utc,v.schedule_timezone AS current_schedule_timezone
             FROM {$this->p}meet_classrooms c
             INNER JOIN {$this->p}lessons l ON l.id=c.lesson_id
             INNER JOIN {$this->p}canonical_lesson_schedule_versions v
                     ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL
             WHERE c.active_slot=1 AND c.lesson_id IS NOT NULL
               AND c.schedule_version_id<>v.id
               AND l.record_model='canonical_term_lesson_v1'
               AND l.lifecycle_state='authorised' AND l.archived_at IS NULL
               AND v.starts_at_utc>=%s
             ORDER BY v.starts_at_utc ASC,c.id ASC LIMIT ".$limit,
            gmdate('Y-m-d H:i:s')
        );
    }

    /** Active classrooms still bound to a former Teacher after a canonical assignment change. */
    public function teacherMismatchClassrooms(int $limit=50):array{
        $limit=max(1,min(500,$limit));
        return $this->rows(
            "SELECT c.*,l.uid AS lesson_uid,l.teacher_id AS current_teacher_id
             FROM {$this->p}meet_classrooms c
             INNER JOIN {$this->p}lessons l ON l.id=c.lesson_id
             INNER JOIN {$this->p}canonical_lesson_schedule_versions v
                     ON v.id=c.schedule_version_id AND v.lesson_id=l.id
             WHERE c.active_slot=1 AND c.lesson_id IS NOT NULL AND c.teacher_id<>l.teacher_id
               AND l.record_model='canonical_term_lesson_v1'
               AND l.lifecycle_state='authorised' AND l.archived_at IS NULL
               AND v.starts_at_utc>=%s
             ORDER BY v.starts_at_utc ASC,c.id ASC LIMIT ".$limit,
            gmdate('Y-m-d H:i:s')
        );
    }

    /** Existing provider projections that may be retried automatically under the bounded retry rule. */
    public function retryableClassrooms(int $limit=50):array{
        $limit=max(1,min(500,$limit));
        $now=gmdate('Y-m-d H:i:s');
        return $this->rows(
            "SELECT c.*,b.version AS booking_confirmation_version,b.state AS booking_confirmation_state,
                    b.teacher_id AS confirmation_teacher_id
             FROM {$this->p}meet_classrooms c
             LEFT JOIN {$this->p}booking_request_confirmations b ON b.id=c.booking_confirmation_id
             WHERE c.starts_at_utc>=%s
               AND c.classroom_state IN ('provisioning','failed','blocked','ready','rescheduled')
               AND c.cohost_state<>'blocked'
               AND (c.failure_reason_code IS NULL
                    OR c.failure_reason_code NOT IN ('meet_calendar_projection_refused','meet_space_create_refused','meet_space_create_ambiguous','meet_space_lookup_refused','meet_space_config_refused','meet_space_identity_mismatch','meet_calendar_conference_mismatch','meet_classroom_reference_missing','meet_cohost_assignment_blocked','meet_cohost_assignment_refused','meet_cohost_calendar_space_unsupported'))
             ORDER BY c.starts_at_utc ASC,c.id ASC LIMIT ".$limit,
            $now
        );
    }

    /** Confirmations that accepted a booking but have not completed provider projection. */
    public function unconfirmedBookingProjections(int $limit=50):array{
        $limit=max(1,min(500,$limit));
        return $this->rows(
            "SELECT c.id AS confirmation_id,c.uid AS confirmation_uid,c.teacher_id,c.booking_request_id,
                    c.version AS confirmation_version,c.state,c.failure_reason_code,c.attempt_count,c.next_attempt_at,
                    c.starts_at_utc,c.ends_at_utc,c.schedule_timezone
             FROM {$this->p}booking_request_confirmations c
             WHERE c.state IN ('pending_projection','retryable','awaiting_conference')
               AND c.starts_at_utc>=%s
               AND (c.next_attempt_at IS NULL OR c.next_attempt_at<=UTC_TIMESTAMP())
             ORDER BY c.starts_at_utc ASC,c.id ASC LIMIT ".$limit,
            gmdate('Y-m-d H:i:s')
        );
    }

    /** Terminal booking projection failures requiring an explicit administrator retry. */
    public function failedBookingProjections(int $limit=50):array{
        $limit=max(1,min(500,$limit));
        return $this->rows(
            "SELECT c.id AS confirmation_id,c.uid AS confirmation_uid,c.teacher_id,c.booking_request_id,
                    c.version AS confirmation_version,c.failure_reason_code,c.attempt_count,
                    c.starts_at_utc,c.ends_at_utc,c.schedule_timezone
             FROM {$this->p}booking_request_confirmations c
             WHERE c.state='failed' AND c.starts_at_utc>=%s
             ORDER BY c.starts_at_utc ASC,c.id ASC LIMIT ".$limit,
            gmdate('Y-m-d H:i:s')
        );
    }

    // ---- Sealed references ------------------------------------------------------------------
    /**
     * Checked read of one classroom for organizer/space ownership decisions.
     */
    public function classroomChecked(int $classroomId):?object{
        global $wpdb;
        $wpdb->last_error='';
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}meet_classrooms WHERE id=%d",$classroomId));
        if($wpdb->last_error!=='')throw new \RuntimeException('meet_classroom_read_failed');
        return $row?:null;
    }
    /**
     * Checked read of every sealed classroom reference (active and retired) for space ownership.
     *
     * @return list<object>
     */
    public function referencesForClassroom(int $classroomId):array{
        global $wpdb;
        $wpdb->last_error='';
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}meet_classroom_references WHERE classroom_id=%d ORDER BY id",
            $classroomId
        ));
        if($wpdb->last_error!==''||!is_array($rows))throw new \RuntimeException('meet_classroom_reference_read_failed');
        return $rows;
    }
    /**
     * Checked read of the active sealed reference carrying the durable organizer-space binding.
     */
    public function referenceChecked(int $classroomId):?object{
        global $wpdb;
        $wpdb->last_error='';
        $row=$wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}meet_classroom_references WHERE classroom_id=%d AND active_slot=1 ORDER BY id DESC LIMIT 1",
            $classroomId
        ));
        if($wpdb->last_error!=='')throw new \RuntimeException('meet_classroom_reference_read_failed');
        return $row?:null;
    }
    public function reference(int $classroomId,bool $lock=false):?object{
        // The opened reference is the one that produces the join link, so it must be deterministic.
        // Retiring a previous row and inserting its replacement is not atomic; without an order an
        // interrupted replacement can hand back either space.
        return $this->row("SELECT * FROM {$this->p}meet_classroom_references WHERE classroom_id=%d AND active_slot=1 ORDER BY id DESC LIMIT 1".($lock?' FOR UPDATE':''),$classroomId);
    }
    public function insertReference(array $data):int{return $this->insert('meet_classroom_references',$data);}
    public function retireReference(int $id,int $actor,string $now):int{
        return $this->update('meet_classroom_references',array('state'=>'retired','active_slot'=>null,'retired_at'=>$now,'retired_by'=>$actor),array('id'=>$id,'state'=>'active'));
    }

    // ---- Append-only command/audit events ---------------------------------------------------
    public function eventByDigest(string $digest):?object{
        return $this->row("SELECT * FROM {$this->p}meet_classroom_events WHERE command_digest=%s",$digest);
    }
    public function insertEvent(array $data):int{return $this->insert('meet_classroom_events',$data);}
    /** Whether a classroom already recorded one of the given audit result states. */
    public function classroomEventExists(int $classroomId,array $resultStates):bool{
        $states=array_values(array_filter(array_map('strval',$resultStates),static fn(string $state):bool=>$state!==''));
        if($states===array()||$classroomId<1)return false;
        global $wpdb;
        $placeholders=implode(',',array_fill(0,count($states),'%s'));
        $args=array_merge(array("SELECT COUNT(*) FROM {$this->p}meet_classroom_events WHERE classroom_id=%d AND result_state IN ($placeholders) LIMIT 1",$classroomId),$states);
        return (int)$wpdb->get_var($wpdb->prepare(...$args))>0;
    }
    public function events(int $classroomId):array{
        return $this->rows("SELECT * FROM {$this->p}meet_classroom_events WHERE classroom_id=%d ORDER BY id",$classroomId);
    }

    // ---- Conference records and recordings --------------------------------------------------
    public function conferenceRecordByName(string $name,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_conference_records WHERE conference_record_name=%s".($lock?' FOR UPDATE':''),$name);
    }
    public function conferenceRecordById(int $id,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_conference_records WHERE id=%d".($lock?' FOR UPDATE':''),$id);
    }
    public function classroomEventById(int $id,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_classroom_events WHERE id=%d".($lock?' FOR UPDATE':''),$id);
    }
    public function conferenceRecordForClassroom(int $classroomId,?string $startedAfter=null):?object{
        $suffix=$startedAfter===null?'':" AND start_time>=%s";
        $args=array($classroomId);
        if($startedAfter!==null)$args[]=$startedAfter;
        return $this->row("SELECT * FROM {$this->p}meet_conference_records WHERE classroom_id=%d".$suffix." ORDER BY id DESC LIMIT 1",...$args);
    }
    /** @return list<object> every retained conference record for one classroom, oldest first. */
    public function conferenceRecordsForClassroom(int $classroomId):array{
        return $this->rows("SELECT * FROM {$this->p}meet_conference_records WHERE classroom_id=%d ORDER BY start_time,id",$classroomId);
    }
    public function insertConferenceRecord(array $data):int{return $this->insert('meet_conference_records',$data);}
    public function updateConferenceRecord(int $id,array $data,array $where):int{return $this->update('meet_conference_records',$data,array_merge(array('id'=>$id),$where));}
    public function confirmationVersion(int $id):int{global $wpdb;return (int)$wpdb->get_var($wpdb->prepare("SELECT version FROM {$this->p}booking_request_confirmations WHERE id=%d",$id));}

    public function recording(string $name,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_recording_artifacts WHERE recording_name=%s".($lock?' FOR UPDATE':''),$name);
    }
    public function recordingsForClassroom(int $classroomId):array{
        return $this->rows("SELECT * FROM {$this->p}meet_recording_artifacts WHERE classroom_id=%d ORDER BY id",$classroomId);
    }
    public function insertRecording(array $data):int{return $this->insert('meet_recording_artifacts',$data);}
    public function updateRecording(int $id,array $data,array $where):int{return $this->update('meet_recording_artifacts',$data,array_merge(array('id'=>$id),$where));}
    public function verifiedRecordingForLesson(int $lessonId):?object{
        return $this->row("SELECT r.* FROM {$this->p}meet_recording_artifacts r INNER JOIN {$this->p}meet_classrooms c ON c.id=r.classroom_id WHERE c.lesson_id=%d AND c.active_slot=1 AND r.drive_file_id IS NOT NULL AND r.playback_verified_at IS NOT NULL AND r.privacy_state='verified_private' ORDER BY r.id DESC LIMIT 1",$lessonId);
    }
    /** Latest artifact regardless of privacy state, for an audited access decision. */
    public function recordingForLesson(int $lessonId):?object{
        return $this->row("SELECT r.* FROM {$this->p}meet_recording_artifacts r INNER JOIN {$this->p}meet_classrooms c ON c.id=r.classroom_id WHERE c.lesson_id=%d AND c.active_slot=1 AND r.drive_file_id IS NOT NULL ORDER BY r.id DESC LIMIT 1",$lessonId);
    }

    /** Verified private artifacts due for retention processing, oldest first. */
    public function dueRecordingRetentionArtifacts(int $limit=20):array{
        $limit=max(1,min(100,$limit));
        $now=gmdate('Y-m-d H:i:s');
        return $this->rows("SELECT a.*,c.lesson_id,c.booking_confirmation_id,c.student_id,c.teacher_id,c.organizer_email,c.classroom_kind,r.conference_record_name FROM {$this->p}meet_recording_artifacts a INNER JOIN {$this->p}meet_classrooms c ON c.id=a.classroom_id LEFT JOIN {$this->p}meet_conference_records r ON r.id=a.conference_record_id LEFT JOIN {$this->p}meet_recording_processing p ON p.artifact_id=a.id WHERE a.state IN ('ENDED','FILE_GENERATED') AND a.drive_file_id IS NOT NULL AND a.file_verified_at IS NOT NULL AND a.playback_verified_at IS NOT NULL AND a.privacy_state='verified_private' AND (p.id IS NULL OR (p.state NOT IN ('completed','deleted_short','needs_review','failed') AND (p.next_attempt_at IS NULL OR p.next_attempt_at<=%s))) ORDER BY a.end_time ASC,a.id ASC LIMIT ".$limit,$now);
    }
    public function recordingArtifact(int $id,bool $lock=false):?object{
        return $this->row("SELECT a.*,c.lesson_id,c.booking_confirmation_id,c.student_id,c.teacher_id,c.organizer_email,c.classroom_kind,r.conference_record_name FROM {$this->p}meet_recording_artifacts a INNER JOIN {$this->p}meet_classrooms c ON c.id=a.classroom_id LEFT JOIN {$this->p}meet_conference_records r ON r.id=a.conference_record_id WHERE a.id=%d".($lock?' FOR UPDATE':''),$id);
    }
    public function recordingNamingContext(int $lessonId):?object{
        return $this->row("SELECT l.id,l.uid,l.lesson_type,l.student_id,l.teacher_id,l.course_id,l.term_id,c.uid course_uid,c.name_fa course_name_fa,c.name_en course_name_en,i.id instrument_id,i.uid instrument_uid,i.slug instrument_slug,i.name_fa instrument_name_fa,i.name_en instrument_name_en,t.sequence_number term_sequence_number,COALESCE(l.canonical_sequence,l.sequence_number) lesson_sequence_number FROM {$this->p}lessons l LEFT JOIN {$this->p}courses c ON c.id=l.course_id LEFT JOIN {$this->p}instruments i ON i.id=c.instrument_id LEFT JOIN {$this->p}terms t ON t.id=l.term_id WHERE l.id=%d",$lessonId);
    }
    public function recordingProcessing(int $artifactId,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_recording_processing WHERE artifact_id=%d".($lock?' FOR UPDATE':''),$artifactId);
    }
    public function recordingProcessingForArtifact(int $artifactId):?object{
        return $this->row("SELECT * FROM {$this->p}meet_recording_processing WHERE artifact_id=%d",$artifactId);
    }
    public function recordingProcessingByUid(string $uid):?object{
        return $this->row("SELECT * FROM {$this->p}meet_recording_processing WHERE uid=%s",$uid);
    }
    public function insertRecordingProcessing(array $data):int{return $this->insert('meet_recording_processing',$data);}
    public function updateRecordingProcessing(int $id,array $data,array $where=array()):int{return $this->update('meet_recording_processing',$data,array_merge(array('id'=>$id),$where));}
    public function recordingArchiveConfirmation(int $processingId):?object{
        return $this->row("SELECT * FROM {$this->p}meet_recording_archive_confirmations WHERE processing_id=%d",$processingId);
    }
    public function insertRecordingArchiveConfirmation(array $data):int{return $this->insert('meet_recording_archive_confirmations',$data);}
    public function insertRecordingProcessingEvent(array $data):int{return $this->insert('meet_recording_processing_events',$data);}
    public function recordingProcessingEvents(int $artifactId):array{
        return $this->rows("SELECT * FROM {$this->p}meet_recording_processing_events WHERE artifact_id=%d ORDER BY id",$artifactId);
    }
    public function recordingProcessingForLesson(int $lessonId):?object{
        return $this->row("SELECT p.* FROM {$this->p}meet_recording_processing p INNER JOIN {$this->p}meet_recording_artifacts r ON r.id=p.artifact_id INNER JOIN {$this->p}meet_classrooms c ON c.id=r.classroom_id WHERE c.lesson_id=%d AND c.active_slot=1 ORDER BY p.id DESC LIMIT 1",$lessonId);
    }

    /** Classrooms blocked, failed or awaiting co-host recovery, for Settings → Integrations. */
    public function blockedClassrooms(int $limit=25):array{
        $limit=max(1,min(500,$limit));
        return $this->rows("SELECT * FROM {$this->p}meet_classrooms WHERE classroom_state IN ('blocked','failed') OR (classroom_state='provisioning' AND failure_reason_code IS NOT NULL) OR cohost_state IN ('pending','retryable','blocked') ORDER BY id DESC LIMIT ".$limit);
    }

    /** Append one recording access decision. Never updated or deleted. */
    public function insertAccessEvent(array $data):int{return $this->insert('meet_recording_access_events',$data);}
    public function accessEvents(int $lessonId,string $actorRole,int $limit=50):array{
        $limit=max(1,min(200,$limit));
        return $this->rows("SELECT * FROM {$this->p}meet_recording_access_events WHERE lesson_id=%d AND actor_role=%s ORDER BY id DESC LIMIT ".$limit,$lessonId,$actorRole);
    }

    // ---- Participant sessions ----------------------------------------------------------------
    public function participantSession(string $name,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}meet_participant_sessions WHERE participant_session_name=%s".($lock?' FOR UPDATE':''),$name);
    }
    public function insertParticipantSession(array $data):int{return $this->insert('meet_participant_sessions',$data);}
    public function updateParticipantSession(int $id,array $data,array $where):int{return $this->update('meet_participant_sessions',$data,array_merge(array('id'=>$id),$where));}

    /**
     * Timestamp the recording companion reported it had joined a classroom, if it ever did.
     *
     * Absence (null) is distinct from a read failure: a failed query throws so organizer safety
     * never mistakes an unreadable history for proof that no companion joined.
     */
    public function recorderJoinedAt(int $classroomId):?string{
        global $wpdb;
        $wpdb->last_error='';
        $value=$wpdb->get_var($wpdb->prepare("SELECT created_at FROM {$this->p}meet_classroom_events WHERE classroom_id=%d AND operation='recorder_join' AND result_state='joined' ORDER BY id DESC LIMIT 1",$classroomId));
        if($wpdb->last_error!=='')throw new \RuntimeException('meet_recorder_status_read_failed');
        return $value===null?null:(string)$value;
    }
    public function participantSessionsForClassroom(int $classroomId):array{
        return $this->rows("SELECT * FROM {$this->p}meet_participant_sessions WHERE classroom_id=%d ORDER BY join_at_utc,id",$classroomId);
    }
    /**
     * A verified canonical participant mapping for a Meet account, only when exactly one
     * role/participant is bound. Multiple verified rows are ambiguous and must not settle attendance.
     */
    public function verifiedAttendanceMapping(string $accountDigest):?object{
        $rows=$this->rows("SELECT * FROM {$this->p}canonical_attendance_participant_mappings WHERE provider_code='google_meet' AND provider_account_digest=%s AND state='verified' ORDER BY id",$accountDigest);
        if(count($rows)!==1)return null;
        return $rows[0];
    }
    public function participantSessionNames(int $classroomId):array{
        global $wpdb;
        $names=$wpdb->get_col($wpdb->prepare("SELECT participant_session_name FROM {$this->p}meet_participant_sessions WHERE classroom_id=%d",$classroomId));
        return is_array($names)?$names:array();
    }

    // ---- Alerts -----------------------------------------------------------------------------
    public function openAlert(int $classroomId,string $code):?object{
        return $this->row("SELECT * FROM {$this->p}meet_recording_alerts WHERE classroom_id=%d AND alert_code=%s AND state='open'",$classroomId,$code);
    }
    public function insertAlert(array $data):int{return $this->insert('meet_recording_alerts',$data);}
    /**
     * Atomically close one open alert, keeping exactly the latest resolved row.
     *
     * The open row is locked before the prior resolved row is pruned, so two concurrent resolvers
     * serialize: the second finds no open row and performs no delete. Any failed transition rolls
     * back the prune, preserving the previous resolution record and the open state.
     */
    public function resolveAlert(int $classroomId,string $code,string $now):bool{
        if($classroomId<1||$code==='')return false;
        global $wpdb;
        $this->begin();
        try{
            $open=$this->row("SELECT * FROM {$this->p}meet_recording_alerts WHERE classroom_id=%d AND alert_code=%s AND state='open' ORDER BY id ASC LIMIT 1 FOR UPDATE",$classroomId,$code);
            if(!$open){$this->commit();return true;}
            $deleted=$wpdb->query($wpdb->prepare("DELETE FROM {$this->p}meet_recording_alerts WHERE classroom_id=%d AND alert_code=%s AND state='resolved'",$classroomId,$code));
            if($deleted===false)throw new \RuntimeException('meet_persistence_failed:meet_recording_alerts');
            $changed=$this->update('meet_recording_alerts',array(
                'state'=>'resolved','acknowledged_at'=>$now,'acknowledged_by'=>0,
            ),array('id'=>(int)$open->id,'state'=>'open'));
            if($changed!==1)throw new \RuntimeException('meet_persistence_failed:meet_recording_alerts');
            $this->commit();
            return true;
        }catch(\Throwable){
            $this->rollback();
            return false;
        }
    }
    public function updateAlert(int $id,array $data,array $where):int{return $this->update('meet_recording_alerts',$data,array_merge(array('id'=>$id),$where));}
    public function alerts(string $state='open',int $limit=50):array{
        $limit=max(1,min(200,$limit));
        return $this->rows("SELECT * FROM {$this->p}meet_recording_alerts WHERE state=%s ORDER BY id DESC LIMIT ".$limit,$state);
    }

    // ---- Canonical lookups ------------------------------------------------------------------
    public function lessonWithParticipants(int $lessonId,bool $lock=false):?object{
        return $this->row("SELECT l.*,t.display_name AS teacher_name,t.email AS teacher_email,t.timezone AS teacher_timezone,s.display_name AS student_name,s.email AS student_email,s.timezone AS student_timezone,COALESCE(NULLIF(c.name_fa,''),c.name_en) AS course_name FROM {$this->p}lessons l INNER JOIN {$this->p}teachers t ON t.id=l.teacher_id INNER JOIN {$this->p}students s ON s.id=l.student_id LEFT JOIN {$this->p}courses c ON c.id=l.course_id WHERE l.id=%d AND l.archived_at IS NULL".($lock?' FOR UPDATE':''),$lessonId);
    }
    public function scheduleVersion(int $id,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}canonical_lesson_schedule_versions WHERE id=%d".($lock?' FOR UPDATE':''),$id);
    }
    public function currentScheduleVersion(int $lessonId,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}canonical_lesson_schedule_versions WHERE lesson_id=%d AND applicable_slot=1 AND superseded_at IS NULL".($lock?' FOR UPDATE':''),$lessonId);
    }
    public function bookingConfirmation(int $id,bool $lock=false):?object{
        return $this->row("SELECT c.*,t.display_name AS teacher_name,t.email AS teacher_email,COALESCE(NULLIF(s.full_name,''),'') AS student_name,s.email AS student_email FROM {$this->p}booking_request_confirmations c INNER JOIN {$this->p}teachers t ON t.id=c.teacher_id LEFT JOIN {$this->p}booking_request_contact_snapshots s ON s.booking_request_id=c.booking_request_id AND s.snapshot_sequence=1 WHERE c.id=%d".($lock?' FOR UPDATE':''),$id);
    }
    public function bookingRequest(int $id,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}booking_requests WHERE id=%d".($lock?' FOR UPDATE':''),$id);
    }
    public function bookingConfirmationRow(int $id,bool $lock=false):?object{
        return $this->row("SELECT * FROM {$this->p}booking_request_confirmations WHERE id=%d".($lock?' FOR UPDATE':''),$id);
    }
    /** Whether this booking request has ever been rescheduled, so an occurrence binding is required. */
    public function introRescheduleExists(int $requestId):bool{
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rescheduled' LIMIT 1",$requestId))>0;
    }
    /**
     * Previous occurrence starts recorded by the reschedule authority. The audit row keeps the
     * pre-reschedule start, which is the durable discriminator between the old and replacement
     * conference records that share one classroom.
     *
     * @return list<int>
     */
    public function introRescheduleStarts(int $requestId):array{
        return $this->introRescheduleHistory($requestId)['starts'];
    }
    /**
     * Reschedule history with completeness. A recorded reschedule whose previous start is
     * missing or unparseable can never bind provider evidence confidently.
     *
     * @return array{recorded:bool,complete:bool,starts:list<int>}
     */
    public function introRescheduleHistory(int $requestId):array{
        global $wpdb;
        $out=array('recorded'=>false,'complete'=>true,'starts'=>array());
        if($requestId<1)return $out;
        $rows=$wpdb->get_col($wpdb->prepare("SELECT safe_detail FROM {$this->p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rescheduled' ORDER BY id",$requestId));
        if($wpdb->last_error!=='')return array('recorded'=>true,'complete'=>false,'starts'=>array());
        $rows=is_array($rows)?$rows:array();
        $out['recorded']=$rows!==array();
        $starts=array();
        foreach($rows as $json){
            $detail=json_decode((string)$json,true);
            if(!is_array($detail)){$out['complete']=false;continue;}
            $value=trim((string)($detail['previous_starts_at_utc']??''));
            $timestamp=$value===''?false:strtotime($value.' UTC');
            if($timestamp===false){$out['complete']=false;continue;}
            $starts[(int)$timestamp]=(int)$timestamp;
        }
        ksort($starts);
        $out['starts']=array_values($starts);
        if($out['recorded']&&$out['starts']===array())$out['complete']=false;
        return $out;
    }
    public function studentEmail(int $studentId):string{
        global $wpdb;
        return (string)$wpdb->get_var($wpdb->prepare("SELECT email FROM {$this->p}students WHERE id=%d",$studentId));
    }
    public function teacherEmail(int $teacherId):string{
        global $wpdb;
        return (string)$wpdb->get_var($wpdb->prepare("SELECT email FROM {$this->p}teachers WHERE id=%d",$teacherId));
    }
    public function teacherPrincipalUser(int $teacherId):int{
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare("SELECT wordpress_user_id FROM {$this->p}teacher_principal_links WHERE teacher_id=%d AND status='active' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",$teacherId));
    }
    public function studentPrincipalUser(int $studentId):int{
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare("SELECT wordpress_user_id FROM {$this->p}student_principal_links WHERE student_id=%d AND status='active' AND active_slot=1 AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",$studentId));
    }

    // ---- Primitives --------------------------------------------------------------------------
    private function insert(string $table,array $data):int{
        global $wpdb;
        if($wpdb->insert($this->p.$table,$data)===false)throw new \RuntimeException('meet_persistence_failed:'.$table);
        $id=(int)$wpdb->insert_id;
        if($id<1)throw new \RuntimeException('meet_persistence_failed:'.$table);
        return $id;
    }
    private function update(string $table,array $data,array $where):int{
        global $wpdb;
        $result=$wpdb->update($this->p.$table,$data,$where);
        if($result===false)throw new \RuntimeException('meet_persistence_failed:'.$table);
        return (int)$result;
    }
    private function row(string $sql,mixed ...$args):?object{
        global $wpdb;
        $prepared=$args?$wpdb->prepare($sql,...$args):$sql;
        return $wpdb->get_row($prepared)?:null;
    }
    private function rows(string $sql,mixed ...$args):array{
        global $wpdb;
        $prepared=$args?$wpdb->prepare($sql,...$args):$sql;
        return $wpdb->get_results($prepared)?:array();
    }
}
