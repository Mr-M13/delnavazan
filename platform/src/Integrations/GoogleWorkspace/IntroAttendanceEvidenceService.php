<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Application\CanonicalAttendanceRule;
use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalAttendanceRepository,PostIntroRepository};

/**
 * Single read-only interpretation of introductory Meet attendance.
 *
 * The occurrence is the confirmation, not the classroom. A reschedule reuses the same
 * confirmation and classroom row, so older conference records remain attached to the
 * classroom. A record is bound to the current occurrence only when its provider start falls
 * inside that occurrence's window and is strictly nearer the current start than every
 * previous start recorded by the reschedule authority; a tie is ambiguous and stays
 * unbound. Presence is measured separately inside each eligible conference and the
 * co-presence intervals are unioned across reconnects, so reconnects aggregate while
 * separate conferences can never pair one participant each.
 */
final class IntroAttendanceEvidenceService {
    public function __construct(
        private ?GoogleWorkspaceRepository $repository=null,
        private ?CanonicalAttendanceRepository $identities=null,
        private ?PostIntroRepository $postIntro=null
    ){
        $this->repository??=new GoogleWorkspaceRepository();
        $this->identities??=new CanonicalAttendanceRepository();
        $this->postIntro??=new PostIntroRepository();
    }

    /**
     * Resolve the current confirmation and occurrence-bound conference records for one booking
     * classroom. Any missing confirmation, erased/unconfirmed state, stale classroom schedule or
     * unreadable binding history returns null so callers never fall back to an older conference.
     *
     * @return array{confirmation:object,records:list<object>}|null
     */
    public function occurrenceForClassroom(object $classroom): ?array{
        $confirmationId=(int)($classroom->booking_confirmation_id??0);
        if((int)($classroom->lesson_id??0)>0||$confirmationId<1)return null;
        if((int)($classroom->active_slot??0)!==1)return null;
        if(!in_array((string)($classroom->classroom_state??''),array('ready','rescheduled'),true))return null;
        try{
            $confirmation=$this->postIntro->confirmationById($confirmationId);
            if(!$confirmation)return null;
            if((string)($confirmation->state??'')!=='confirmed')return null;
            if(($confirmation->privacy_erased_at??null)!==null)return null;
            if((string)($classroom->starts_at_utc??'')!==(string)($confirmation->starts_at_utc??'')
                ||(string)($classroom->ends_at_utc??'')!==(string)($confirmation->ends_at_utc??''))return null;
            $records=$this->recordsForOccurrence($classroom,$confirmation);
            return array('confirmation'=>$confirmation,'records'=>$records);
        }catch(\Throwable){
            return null;
        }
    }

    /**
     * Conference records bound to the confirmation's current occurrence.
     *
     * @return list<object>
     */
    public function recordsForOccurrence(object $classroom,object $confirmation):array{
        $history=$this->repository->introRescheduleHistory((int)($confirmation->booking_request_id??0));
        return self::bindConferenceRecords(
            $this->repository->conferenceRecordsForClassroom((int)$classroom->id),
            (string)$confirmation->starts_at_utc,
            (string)$confirmation->ends_at_utc,
            $history['starts'],
            (int)($confirmation->version??0),
            (bool)$history['recorded'],
            (bool)$history['complete'],
            (string)($classroom->space_name??'')
        );
    }

    /**
     * Bind provider conference records to one occurrence using the durable confirmation version
     * stamped when the record was first discovered.
     *
     * Without a reschedule every retained record remains available and presence is clipped by the
     * canonical occurrence window. After a reschedule only a record whose stamped
     * `confirmation_version` equals the current confirmation version is eligible; a legacy,
     * missing or stale stamp is ambiguous and stays unbound. A recorded reschedule with an
     * incomplete or unreadable history also binds nothing.
     *
     * @param list<object> $records
     * @param list<int> $previousStarts
     * @return list<object>
     */
    public static function bindConferenceRecords(array $records,string $startUtc,string $endUtc,array $previousStarts=array(),int $confirmationVersion=0,bool $rescheduleRecorded=false,bool $historyComplete=true,?string $expectedSpace=null):array{
        $start=(int)strtotime($startUtc.' UTC');
        $end=(int)strtotime($endUtc.' UTC');
        if($start<1||$end<=$start)return array();
        $expectedSpace=$expectedSpace===null?null:trim($expectedSpace);
        if($expectedSpace==='')return array();
        $previous=array();
        foreach($previousStarts as $candidate){
            $candidate=(int)$candidate;
            if($candidate>0)$previous[$candidate]=$candidate;
        }
        if($rescheduleRecorded&&(!$historyComplete||$previous===array()))return array();
        if($previous!==array()&&self::occurrenceWindowsOverlap($start,$end,$previous))return array();
        $bound=array();
        foreach($records as $record){
            if(trim((string)($record->start_time??''))===''||trim((string)($record->end_time??''))==='')continue;
            if($expectedSpace!==null){
                $recordSpace=trim((string)($record->space_name??''));
                if($recordSpace===''||!hash_equals($expectedSpace,$recordSpace))continue;
            }
            if($previous===array()){
                $bound[]=$record;
                continue;
            }
            if($confirmationVersion<1)continue;
            if((int)($record->confirmation_version??0)!==$confirmationVersion)continue;
            $bound[]=$record;
        }
        return $bound;
    }

    /**
     * Stamp a newly discovered record with the confirmation version only when attribution is
     * confident: the provider start is inside the current occurrence window, and after a
     * reschedule it is strictly nearer the current start than every recorded previous start.
     * A zero result means unbound and must be stored as NULL.
     *
     * @param list<int> $previousStarts
     */
    public static function stampOccurrenceVersion(object $classroom,string $recordStartUtc,array $previousStarts,int $confirmationVersion,bool $rescheduleRecorded=false,bool $historyComplete=true):int{
        if($confirmationVersion<1)return 0;
        $current=(int)strtotime((string)($classroom->starts_at_utc??'').' UTC');
        $end=(int)strtotime((string)($classroom->ends_at_utc??'').' UTC');
        $at=(int)strtotime($recordStartUtc.' UTC');
        if($current<1||$end<=$current||$at<1)return 0;
        if($at<$current-120||$at>$end+1800)return 0;
        $previous=array();
        foreach($previousStarts as $candidate){
            $candidate=(int)$candidate;
            if($candidate>0)$previous[$candidate]=$candidate;
        }
        if($rescheduleRecorded&&(!$historyComplete||$previous===array()))return 0;
        if($previous!==array()){
            if(self::occurrenceWindowsOverlap($current,$end,$previous))return 0;
            $nearest=PHP_INT_MAX;
            foreach($previous as $candidate)$nearest=min($nearest,abs($at-$candidate));
            if($nearest!==PHP_INT_MAX&&abs($at-$current)>=$nearest)return 0;
        }
        return $confirmationVersion;
    }

    /**
     * Two occurrences share a discovery window when either actual conference window could
     * contain the other's evidence. Such windows are ambiguous without a provider occurrence id.
     *
     * @param list<int> $previousStarts
     */
    private static function occurrenceWindowsOverlap(int $start,int $end,array $previousStarts):bool{
        $duration=$end-$start;
        $currentStart=$start-120;
        $currentEnd=$end+1800;
        foreach($previousStarts as $candidate){
            $candidate=(int)$candidate;
            if($candidate<1)continue;
            $previousStart=$candidate-120;
            $previousEnd=$candidate+$duration+1800;
            if($previousStart<=$currentEnd&&$previousEnd>=$currentStart)return true;
        }
        return false;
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
    public function assessmentForRecords(object $confirmation,array $records,array $liaisonDigests):array{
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
        // Exclusion is the exact map captured by the caller's single organizer-authority decision;
        // this method never rereads the registry and cannot diverge from the settlement guard.
        $assessment=self::assessmentForSessionsByConference(
            $sessionsByConference,
            (string)$confirmation->starts_at_utc,
            (string)$confirmation->ends_at_utc,
            $liaisonDigests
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
            "SELECT id,booking_request_id,starts_at_utc,ends_at_utc,state,version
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
        $histories=$this->rescheduleHistoriesByRequest(array_values($requestIds));
        $in=implode(',',array_fill(0,count($confirmationsById),'%d'));
        $classrooms=$wpdb->get_results($wpdb->prepare(
            "SELECT *
               FROM {$p}meet_classrooms
              WHERE booking_confirmation_id IN ({$in}) AND active_slot=1",
            ...array_keys($confirmationsById)
        ));
        if(!is_array($classrooms))$classrooms=array();
        $this->assertQueryClean($wpdb);

        $classroomsByConfirmation=array();
        $classroomIds=array();
        foreach($classrooms as $classroom){
            $confirmationId=(int)$classroom->booking_confirmation_id;
            if(!isset($confirmationsById[$confirmationId]))continue;
            $classroomsByConfirmation[$confirmationId]=$classroom;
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
        foreach($records as $record){
            if($record->start_time===null||$record->end_time===null)continue;
            $recordsByClassroom[(int)$record->classroom_id][]=$record;
        }

        $boundByConfirmation=array();
        $recordIds=array();
        foreach($confirmations as $confirmation){
            $confirmationId=(int)$confirmation->id;
            $classroom=$classroomsByConfirmation[$confirmationId]??null;
            if(!$classroom)continue;
            if((string)$classroom->starts_at_utc!==(string)$confirmation->starts_at_utc)continue;
            if((string)$classroom->ends_at_utc!==(string)$confirmation->ends_at_utc)continue;
            $history=$histories[(int)$confirmation->booking_request_id]??array('recorded'=>false,'complete'=>true,'starts'=>array());
            $bound=self::bindConferenceRecords(
                $recordsByClassroom[(int)$classroom->id]??array(),
                (string)$confirmation->starts_at_utc,
                (string)$confirmation->ends_at_utc,
                $history['starts'],
                (int)($confirmation->version??0),
                (bool)$history['recorded'],
                (bool)$history['complete'],
                (string)($classroom->space_name??'')
            );
            if($bound===array())continue;
            $boundByConfirmation[$confirmationId]=$bound;
            foreach($bound as $record)$recordIds[(int)$record->id]=(int)$record->id;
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

        $authority=new MeetOrganizerAuthority($this->repository,$this->identities);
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
            $organizerState=$authority->forOccurrence(
                (int)$classroom->id,
                (string)$confirmation->starts_at_utc,
                (string)$confirmation->ends_at_utc,
                CanonicalAttendanceRule::RULE_VERSION,
                MeetOrganizerAuthority::conferenceSpans($boundByConfirmation[$confirmationId]??array())
            );
            if(!empty($organizerState['defer']))continue;
            $liaison=$authority->liaisonMap($organizerState);

            $sessionsByConference=array();
            foreach(($boundByConfirmation[$confirmationId]??array()) as $record){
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
            if(!empty($assessment['eligible']))$eligible[$confirmationId]=true;
        }
        return $eligible;
    }

    /**
     * Reschedule history by booking request, including completeness of every audit row.
     *
     * @param list<int> $requestIds
     * @return array<int,array{recorded:bool,complete:bool,starts:list<int>}>
     */
    private function rescheduleHistoriesByRequest(array $requestIds):array{
        global $wpdb;
        $ids=array();
        foreach($requestIds as $id){ $id=(int)$id; if($id>0)$ids[$id]=$id; }
        if($ids===array()||!is_object($wpdb))return array();
        $p=$wpdb->prefix.'dzn_';
        $in=implode(',',array_fill(0,count($ids),'%d'));
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT aggregate_id,safe_detail
               FROM {$p}platform_audit_events
              WHERE aggregate_type='booking_request'
                AND event_type='booking_request.intro_rescheduled'
                AND aggregate_id IN ({$in})
              ORDER BY id",
            ...array_values($ids)
        ));
        if($wpdb->last_error!=='')return $this->unreadableHistories($ids);
        if(!is_array($rows))return $this->unreadableHistories($ids);
        $this->assertQueryClean($wpdb);
        $map=array();
        foreach($rows as $row){
            $requestId=(int)$row->aggregate_id;
            if(!isset($map[$requestId]))$map[$requestId]=array('recorded'=>true,'complete'=>true,'starts'=>array());
            $detail=json_decode((string)($row->safe_detail??''),true);
            if(!is_array($detail)){ $map[$requestId]['complete']=false; continue; }
            $value=trim((string)($detail['previous_starts_at_utc']??''));
            $timestamp=$value===''?false:strtotime($value.' UTC');
            if($timestamp===false){ $map[$requestId]['complete']=false; continue; }
            $map[$requestId]['starts'][(int)$timestamp]=(int)$timestamp;
        }
        foreach($map as $requestId=>$history){
            $starts=$history['starts'];
            ksort($starts);
            $map[$requestId]['starts']=array_values($starts);
            if($map[$requestId]['starts']===array())$map[$requestId]['complete']=false;
        }
        return $map;
    }

    /** A failed audit read is never "no reschedule"; it must disable every requested binding. */
    private function unreadableHistories(array $ids):array{
        $map=array();
        foreach($ids as $id)$map[(int)$id]=array('recorded'=>true,'complete'=>false,'starts'=>array());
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
