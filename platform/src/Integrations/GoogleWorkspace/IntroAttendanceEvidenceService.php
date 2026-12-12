<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Application\CanonicalAttendanceRule;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository;

/**
 * Single read-only interpretation of introductory Meet attendance.
 *
 * The occurrence is the confirmation, not the classroom. A reschedule reuses the same
 * confirmation and classroom row, and older conference records remain attached to the
 * classroom. The platform cannot prove which conference belongs to a replacement
 * occurrence from provider data alone, so a booking with any reschedule event fails
 * closed for provider evidence. An unrescheduled booking has exactly one occurrence, so
 * its single confirmation identity/version/start/end is sufficient. Presence is measured
 * separately inside each eligible conference and the co-presence intervals are unioned
 * across reconnects, so reconnects aggregate while separate conferences can never pair
 * one participant each.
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
     * Conference records eligible for the confirmation's occurrence.
     *
     * A rescheduled booking fails closed because provider data cannot prove which
     * conference belongs to the replacement. An unrescheduled booking has one occurrence,
     * so every retained record with provider start/end facts belongs to it.
     *
     * @return list<object>
     */
    public function recordsForOccurrence(object $classroom,object $confirmation):array{
        if($this->repository->introRescheduleExists((int)($confirmation->booking_request_id??0)))return array();
        $records=array();
        foreach($this->repository->conferenceRecordsForClassroom((int)$classroom->id) as $record){
            if($record->start_time===null||$record->end_time===null)continue;
            $records[]=$record;
        }
        return $records;
    }

    /**
     * Canonical presence for one occurrence across its bound conferences.
     *
     * Co-presence is measured separately inside each conference, then the qualifying
     * co-presence intervals are unioned across reconnects. A teacher alone in one
     * conference and a student alone in another can never be combined into attendance.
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
        $sessionsByConference=array();
        foreach($sessions as $session){
            $sessionsByConference[(int)($session->conference_record_id??0)][]=$session;
        }
        $assessment=self::assessmentForSessionsByConference(
            $sessionsByConference,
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
     * Canonical presence across sessions of one conference, preserving reconnects.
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
     * Aggregate per-conference co-presence without allowing separate conferences to pair participants.
     *
     * @param array<int,list<object>> $sessionsByConference
     * @param array<string,mixed> $liaisonDigests
     * @return array<string,mixed>
     */
    public static function assessmentForSessionsByConference(array $sessionsByConference,string $startUtc,string $endUtc,array $liaisonDigests=array()):array{
        $segments=array();
        $excluded=array();
        $participants=0;
        foreach($sessionsByConference as $sessions){
            if($sessions===array())continue;
            $assessment=self::presenceForSessions($sessions,$startUtc,$endUtc,$liaisonDigests);
            $participants=max($participants,(int)$assessment['participants']);
            foreach((array)$assessment['segments'] as $segment){
                if(is_array($segment))$segments[]=$segment;
            }
            foreach((array)$assessment['excluded'] as $row){
                if(is_array($row))$excluded[]=$row;
            }
        }
        $merged=self::mergeIntervals($segments);
        $seconds=0;
        foreach($merged as $interval)$seconds+=$interval['end_ts']-$interval['start_ts'];
        $minimum=CanonicalAttendanceRule::MIN_PARTICIPANTS;
        return array(
            'seconds'=>$seconds,
            'threshold_seconds'=>CanonicalAttendanceRule::THRESHOLD_SECONDS,
            'min_participants'=>$minimum,
            'participants'=>$participants,
            'eligible'=>$participants>=$minimum&&$seconds>=CanonicalAttendanceRule::THRESHOLD_SECONDS,
            'segments'=>array_map(static fn(array $interval):array=>array(
                'start_utc'=>gmdate('Y-m-d H:i:s',$interval['start_ts']),
                'end_utc'=>gmdate('Y-m-d H:i:s',$interval['end_ts']),
            ),$merged),
            'excluded'=>$excluded,
            'window'=>CanonicalAttendanceRule::window($startUtc,$endUtc),
        );
    }

    /**
     * @param list<array{start_utc:string,end_utc:string}> $segments
     * @return list<array{start_ts:int,end_ts:int}>
     */
    private static function mergeIntervals(array $segments):array{
        $intervals=array();
        foreach($segments as $segment){
            $start=strtotime((string)($segment['start_utc']??'').' UTC');
            $end=strtotime((string)($segment['end_utc']??'').' UTC');
            if($start===false||$end===false||$end<=$start)continue;
            $intervals[]=array('start_ts'=>$start,'end_ts'=>$end);
        }
        if($intervals===array())return array();
        usort($intervals,static fn(array $a,array $b):int=>$a['start_ts']<=>$b['start_ts']);
        $merged=array();
        foreach($intervals as $interval){
            $last=count($merged)-1;
            if($last>=0&&$interval['start_ts']<=$merged[$last]['end_ts']){
                if($interval['end_ts']>$merged[$last]['end_ts'])$merged[$last]['end_ts']=$interval['end_ts'];
                continue;
            }
            $merged[]=$interval;
        }
        return $merged;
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

        $confirmationsById=array();
        $requestIds=array();
        foreach($confirmations as $confirmation){
            $confirmationsById[(int)$confirmation->id]=$confirmation;
            $requestIds[(int)$confirmation->booking_request_id]=(int)$confirmation->booking_request_id;
        }
        $rescheduled=$this->rescheduledRequestIds(array_values($requestIds));
        $in=implode(',',array_fill(0,count($confirmationsById),'%d'));
        $classrooms=$wpdb->get_results($wpdb->prepare(
            "SELECT *
               FROM {$p}meet_classrooms
              WHERE booking_confirmation_id IN ({$in}) AND active_slot=1",
            ...array_values($confirmationsById)
        ));
        if(!is_array($classrooms))$classrooms=array();
        $this->assertQueryClean($wpdb);

        $classroomsByConfirmation=array();
        $confirmationByClassroom=array();
        $classroomIds=array();
        foreach($classrooms as $classroom){
            $confirmationId=(int)$classroom->booking_confirmation_id;
            if(!isset($confirmationsById[$confirmationId]))continue;
            $classroomsByConfirmation[$confirmationId]=$classroom;
            $confirmationByClassroom[(int)$classroom->id]=$confirmationsById[$confirmationId];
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

        $recordsByClassroom=array();
        $recordIds=array();
        foreach($records as $record){
            $confirmation=$confirmationByClassroom[(int)$record->classroom_id]??null;
            if(!$confirmation)continue;
            if(isset($rescheduled[(int)$confirmation->booking_request_id]))continue;
            if($record->start_time===null||$record->end_time===null)continue;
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
            if(isset($rescheduled[(int)$confirmation->booking_request_id]))continue;
            $classroom=$classroomsByConfirmation[$confirmationId]??null;
            if(!$classroom)continue;
            if((int)($classroom->lesson_id??0)>0)continue;
            if((string)($classroom->classroom_kind??'')!=='booking_confirmation')continue;
            if((int)($classroom->active_slot??0)!==1)continue;
            if(!in_array((string)($classroom->classroom_state??''),array('ready','rescheduled'),true))continue;
            if((string)$classroom->starts_at_utc!==(string)$confirmation->starts_at_utc)continue;
            if((string)$classroom->ends_at_utc!==(string)$confirmation->ends_at_utc)continue;

            $sessionsByConference=array();
            foreach(($recordsByClassroom[(int)$classroom->id]??array()) as $record){
                $recordId=(int)$record->id;
                $sessionsByConference[$recordId]=$sessionsByRecord[$recordId]??array();
            }
            if($sessionsByConference===array())continue;
            $assessment=self::assessmentForSessionsByConference(
                $sessionsByConference,
                (string)$confirmation->starts_at_utc,
                (string)$confirmation->ends_at_utc,
                $liaison
            );
            fwrite(STDERR, 'SVC conf=' . $confirmationId . ' req=' . (int)$confirmation->booking_request_id . ' class=' . (int)$classroom->id . ' records=' . count($sessionsByConference) . ' eligible=' . (int)($assessment['eligible'] ?? 0) . ' seconds=' . (int)($assessment['seconds'] ?? 0) . ' participants=' . (int)($assessment['participants'] ?? 0) . "\n");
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
     * Booking requests with any reschedule event, where provider occurrence identity is unproven.
     *
     * @param list<int> $requestIds
     * @return array<int,bool>
     */
    private function rescheduledRequestIds(array $requestIds):array{
        global $wpdb;
        $ids=array();
        foreach($requestIds as $id){
            $id=(int)$id;
            if($id>0)$ids[$id]=$id;
        }
        if($ids===array()||!is_object($wpdb))return array();
        $p=$wpdb->prefix.'dzn_';
        $in=implode(',',array_fill(0,count($ids),'%d'));
        $rows=$wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT aggregate_id
               FROM {$p}platform_audit_events
              WHERE aggregate_type='booking_request'
                AND event_type='booking_request.intro_rescheduled'
                AND aggregate_id IN ({$in})",
            ...array_values($ids)
        ));
        if(!is_array($rows))return array();
        $this->assertQueryClean($wpdb);
        $map=array();
        foreach($rows as $id)$map[(int)$id]=true;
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
