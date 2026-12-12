<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Application\CanonicalAttendanceRule;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository;

/**
 * Single read-only interpretation of introductory Meet attendance.
 *
 * The occurrence is the confirmation, not the classroom. A reschedule reuses the same
 * confirmation and classroom row, and older conference records remain attached to the
 * classroom. `IntroLessonLifecycleService` is the sole writer of confirmation times and
 * audits every reschedule before the replacement starts, so the latest audited reschedule
 * is the occurrence-version boundary: a conference record that started before it cannot
 * represent the replacement occurrence. Presence is then assessed by the locked
 * CanonicalAttendanceRule, so reconnects union per participant instead of requiring one
 * uninterrupted pair.
 */
final class IntroAttendanceEvidenceService {
    public function __construct(
        private ?GoogleWorkspaceRepository $repository=null,
        private ?CanonicalAttendanceRepository $identities=null
    ){
        $this->repository??=new GoogleWorkspaceRepository();
        $this->identities??=new CanonicalAttendanceRepository();
    }

    /**
     * Conference records that can represent the occurrence currently held by the confirmation.
     *
     * A record with no provider start/end cannot be bound to an occurrence. Records that
     * started before the latest audited reschedule, or closer to the start it replaced,
     * belong to the superseded occurrence.
     *
     * @return list<object>
     */
    public function recordsForOccurrence(object $classroom,object $confirmation):array{
        $occurrence=$this->latestRescheduleOccurrence((int)($confirmation->booking_request_id??0));
        $records=array();
        foreach($this->repository->conferenceRecordsForClassroom((int)$classroom->id) as $record){
            if($this->recordBelongs($record,(string)$confirmation->starts_at_utc,$occurrence))$records[]=$record;
        }
        return $records;
    }

    /**
     * Canonical presence assessment for one occurrence across all bound conference records.
     *
     * @param list<object> $records
     * @return array{assessment:array,record_ids:list<int>,primary_record_id:int,session_count:int}
     */
    public function assessmentForRecords(object $confirmation,array $records):array{
        $recordIds=array();
        foreach($records as $record){
            $id=(int)($record->id??0);
            if($id>0)$recordIds[]=$id;
        }
        $sessions=$this->sessionsForRecords($recordIds);
        $assessment=self::presenceForSessions(
            $sessions,
            (string)$confirmation->starts_at_utc,
            (string)$confirmation->ends_at_utc,
            $this->liaisonDigests()
        );
        return array(
            'assessment'=>$assessment,
            'record_ids'=>$recordIds,
            'primary_record_id'=>$recordIds===array()?0:(int)end($recordIds),
            'session_count'=>count($sessions),
        );
    }

    /**
     * Canonical presence across sessions, preserving reconnects.
     *
     * @param list<object> $sessions
     * @param array<string,mixed> $liaisonDigests
     * @return array<string,mixed>
     */
    public static function presenceForSessions(array $sessions,string $startUtc,string $endUtc,array $liaisonDigests=array()):array{
        $participants=array();
        foreach($sessions as $session){
            $join=trim((string)($session->join_at_utc??''));
            if($join==='')continue;
            $digest=(string)($session->participant_account_digest??'');
            if($digest!==''&&isset($liaisonDigests[$digest]))continue;
            $leave=trim((string)($session->leave_at_utc??''));
            $key=$digest!==''?$digest:'session:'.(string)($session->participant_session_name??$session->id??'');
            $participants[$key][]=array('join_at_utc'=>$join,'leave_at_utc'=>$leave!==''?$leave:null);
        }
        return CanonicalAttendanceRule::presence($participants,$startUtc,$endUtc);
    }

    /**
     * The exact confirmations whose administrative completion has qualifying attendance.
     *
     * @param list<int> $confirmationIds
     * @return array<int,bool> keyed by confirmation id
     */
    public function eligibleConfirmationIds(array $confirmationIds):array{
        global $wpdb;
        $ids=array();
        foreach($confirmationIds as $id){
            $id=(int)$id;
            if($id>0)$ids[$id]=$id;
        }
        if($ids===array()||!is_object($wpdb))return array();

        $p=$wpdb->prefix.'dzn_';
        $in=implode(',',array_fill(0,count($ids),'%d'));
        $confirmations=$wpdb->get_results($wpdb->prepare(
            "SELECT id,booking_request_id,starts_at_utc,ends_at_utc,state
               FROM {$p}booking_request_confirmations
              WHERE id IN ({$in})",
            ...array_values($ids)
        ));
        if(!is_array($confirmations)||$confirmations===array())return array();
        $this->assertQueryClean($wpdb);

        $confirmationIds=array();
        $requestIds=array();
        foreach($confirmations as $confirmation){
            $confirmationIds[(int)$confirmation->id]=(int)$confirmation->id;
            $requestIds[(int)$confirmation->booking_request_id]=(int)$confirmation->booking_request_id;
        }
        $in=implode(',',array_fill(0,count($confirmationIds),'%d'));
        $classrooms=$wpdb->get_results($wpdb->prepare(
            "SELECT *
               FROM {$p}meet_classrooms
              WHERE booking_confirmation_id IN ({$in}) AND active_slot=1",
            ...array_values($confirmationIds)
        ));
        if(!is_array($classrooms))$classrooms=array();
        $this->assertQueryClean($wpdb);

        $classroomsByConfirmation=array();
        $classroomIds=array();
        foreach($classrooms as $classroom){
            $classroomsByConfirmation[(int)$classroom->booking_confirmation_id]=$classroom;
            $classroomIds[(int)$classroom->id]=(int)$classroom->id;
        }

        $records=array();
        if($classroomIds!==array()){
            $in=implode(',',array_fill(0,count($classroomIds),'%d'));
            $records=$wpdb->get_results($wpdb->prepare(
                "SELECT *
                   FROM {$p}meet_conference_records
                  WHERE classroom_id IN ({$in})
                  ORDER BY start_time,id",
                ...array_values($classroomIds)
            ));
            if(!is_array($records))$records=array();
            $this->assertQueryClean($wpdb);
        }

        $occurrences=$this->rescheduleOccurrences(array_values($requestIds));
        $occurrenceByClassroom=array();
        foreach($confirmations as $confirmation){
            $classroom=$classroomsByConfirmation[(int)$confirmation->id]??null;
            if(!$classroom)continue;
            $occurrenceByClassroom[(int)$classroom->id]=array(
                'start'=>(string)$confirmation->starts_at_utc,
                'occurrence'=>$occurrences[(int)$confirmation->booking_request_id]??null,
            );
        }
        $recordsByClassroom=array();
        $recordIds=array();
        foreach($records as $record){
            $binding=$occurrenceByClassroom[(int)$record->classroom_id]??null;
            if($binding===null||!$this->recordBelongs($record,$binding['start'],$binding['occurrence']))continue;
            $recordsByClassroom[(int)$record->classroom_id][]=$record;
            $recordIds[(int)$record->id]=(int)$record->id;
        }

        $sessions=array();
        if($recordIds!==array()){
            $in=implode(',',array_fill(0,count($recordIds),'%d'));
            $sessions=$wpdb->get_results($wpdb->prepare(
                "SELECT *
                   FROM {$p}meet_participant_sessions
                  WHERE conference_record_id IN ({$in})
                  ORDER BY join_at_utc,id",
                ...array_values($recordIds)
            ));
            if(!is_array($sessions))$sessions=array();
            $this->assertQueryClean($wpdb);
        }
        $sessionsByRecord=array();
        foreach($sessions as $session){
            $sessionsByRecord[(int)$session->conference_record_id][]=$session;
        }

        $liaison=$this->liaisonDigests();
        $eligible=array();
        foreach($confirmations as $confirmation){
            $confirmationId=(int)$confirmation->id;
            if((string)$confirmation->state!=='confirmed')continue;
            $classroom=$classroomsByConfirmation[$confirmationId]??null;
            if(!$classroom)continue;
            if((int)($classroom->lesson_id??0)>0)continue;
            if((string)($classroom->classroom_kind??'')!=='booking_confirmation')continue;
            if((int)($classroom->active_slot??0)!==1)continue;
            if(!in_array((string)($classroom->classroom_state??''),array('ready','rescheduled'),true))continue;
            if((string)$classroom->starts_at_utc!==(string)$confirmation->starts_at_utc)continue;
            if((string)$classroom->ends_at_utc!==(string)$confirmation->ends_at_utc)continue;

            $occurrenceSessions=array();
            foreach(($recordsByClassroom[(int)$classroom->id]??array()) as $record){
                foreach(($sessionsByRecord[(int)$record->id]??array()) as $session)$occurrenceSessions[]=$session;
            }
            if($occurrenceSessions===array())continue;
            $assessment=self::presenceForSessions(
                $occurrenceSessions,
                (string)$confirmation->starts_at_utc,
                (string)$confirmation->ends_at_utc,
                $liaison
            );
            if(!empty($assessment['eligible']))$eligible[$confirmationId]=true;
        }
        return $eligible;
    }

    /** @return array<string,mixed> */
    private function liaisonDigests():array{
        $digests=$this->identities->liaisonDigests('google_meet');
        $map=array();
        foreach($digests as $digest)$map[(string)$digest]=true;
        return $map;
    }

    /**
     * Whether one conference record can represent the occurrence held by the confirmation.
     *
     * The record must have provider start/end facts, must not have started before the
     * latest audited reschedule, and its start must be closer to the current confirmation
     * start than to the immediately previous start that the reschedule replaced. The last
     * comparison is what rejects an old conference that happened after the reschedule was
     * recorded but before the replacement.
     *
     * @param array{at:string,previous_start:?string,start:?string}|null $occurrence
     */
    private function recordBelongs(object $record,string $confirmationStart,?array $occurrence):bool{
        if($record->start_time===null||$record->end_time===null)return false;
        if($occurrence===null)return true;
        $recordStart=(string)$record->start_time;
        if($recordStart<$occurrence['at'])return false;
        $previous=$occurrence['previous_start']??null;
        if($previous===null||$previous==='')return true;
        $recordTs=strtotime($recordStart.' UTC');
        $currentTs=strtotime($confirmationStart.' UTC');
        $previousTs=strtotime($previous.' UTC');
        if($recordTs===false||$currentTs===false||$previousTs===false)return false;
        return abs($recordTs-$currentTs)<abs($recordTs-$previousTs);
    }

    private function latestRescheduleOccurrence(int $requestId):?array{
        if($requestId<1)return null;
        $occurrences=$this->rescheduleOccurrences(array($requestId));
        return $occurrences[$requestId]??null;
    }

    /**
     * @param list<int> $requestIds
     * @return array<int,array{at:string,previous_start:?string,start:?string}>
     */
    private function rescheduleOccurrences(array $requestIds):array{
        global $wpdb;
        $ids=array();
        foreach($requestIds as $id){
            $id=(int)$id;
            if($id>0)$ids[$id]=$id;
        }
        if($ids===array()||!is_object($wpdb))return array();
        $p=$wpdb->prefix.'dzn_';
        $in=implode(',',array_fill(0,count($ids),'%d'));
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT ae.aggregate_id,ae.occurred_at,ae.safe_detail
               FROM {$p}platform_audit_events ae
               INNER JOIN (
                   SELECT aggregate_id,MAX(id) id
                     FROM {$p}platform_audit_events
                    WHERE aggregate_type='booking_request'
                      AND event_type='booking_request.intro_rescheduled'
                      AND aggregate_id IN ({$in})
                    GROUP BY aggregate_id
               ) latest ON latest.id=ae.id",
            ...array_values($ids)
        ));
        if(!is_array($rows))return array();
        $this->assertQueryClean($wpdb);
        $map=array();
        foreach($rows as $row){
            $detail=json_decode((string)($row->safe_detail??''),true);
            $previous=is_array($detail)?trim((string)($detail['previous_starts_at_utc']??'')):'';
            $start=is_array($detail)?trim((string)($detail['starts_at_utc']??'')):'';
            $map[(int)$row->aggregate_id]=array(
                'at'=>(string)$row->occurred_at,
                'previous_start'=>$previous!==''?$previous:null,
                'start'=>$start!==''?$start:null,
            );
        }
        return $map;
    }

    /** @param list<int> $recordIds @return list<object> */
    private function sessionsForRecords(array $recordIds):array{
        global $wpdb;
        $ids=array();
        foreach($recordIds as $id){
            $id=(int)$id;
            if($id>0)$ids[$id]=$id;
        }
        if($ids===array()||!is_object($wpdb))return array();
        $p=$wpdb->prefix.'dzn_';
        $in=implode(',',array_fill(0,count($ids),'%d'));
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT *
               FROM {$p}meet_participant_sessions
              WHERE conference_record_id IN ({$in})
              ORDER BY join_at_utc,id",
            ...array_values($ids)
        ));
        if(!is_array($rows))return array();
        $this->assertQueryClean($wpdb);
        return $rows;
    }

    private function assertQueryClean(object $wpdb):void{
        if((string)($wpdb->last_error??'')!=='')throw new \RuntimeException('Intro attendance evidence could not be read.');
    }
}
