<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository;
use Delnavazan\Platform\Integrations\GoogleWorkspace\{GoogleWorkspaceRepository,MeetOrganizerAuthority};

/**
 * Independently corroborate organizer exclusion for legacy Meet evidence scopes.
 *
 * Pre-upgrade Meet evidence rows carry a digest-shaped participant session and a conference
 * provenance digest, but neither proves that the organizer/liaison account was excluded when the
 * row was ingested. A legacy scope may contribute to automatic attendance only when the exact
 * canonical occurrence still has an active classroom and retained conference record for that
 * scope, durable space ownership bound to the organizer connection active over the occurrence, a
 * unique operator-verified liaison mapping, and no evidence row carrying that liaison account.
 *
 * Every read failure or ambiguity returns no corroborated scopes so the case remains in review.
 */
final class CanonicalAttendanceLegacyScopeVerifier {
    public function __construct(
        private ?GoogleWorkspaceRepository $repository=null,
        private ?CanonicalAttendanceRepository $identities=null,
        private ?MeetOrganizerAuthority $organizer=null
    ){
        $this->repository??=new GoogleWorkspaceRepository();
        $this->identities??=new CanonicalAttendanceRepository();
        $this->organizer??=new MeetOrganizerAuthority($this->repository,$this->identities);
    }

    /**
     * @param array<int,object> $evidence
     * @return array<string,true> corroborated legacy scope key => true
     */
    public function corroboratedScopes(object $case,array $evidence):array{
        try{
            $legacy=array();
            foreach($evidence as$row){
                if(is_object($row)&&CanonicalAttendanceRule::isLegacyMeetEvidence($row))$legacy[]=$row;
            }
            if($legacy===array())return array();
            $lessonId=(int)($case->lesson_id??0);
            $scheduleVersionId=(int)($case->schedule_version_id??0);
            $start=(string)($case->occurrence_start_utc??'');
            $end=(string)($case->occurrence_end_utc??'');
            $ruleVersion=(string)($case->rule_version??CanonicalAttendanceRule::RULE_VERSION);
            if($lessonId<1||$scheduleVersionId<1||CanonicalAttendanceRule::policy($ruleVersion)===null)return array();
            $classroom=$this->repository->activeClassroomForLesson($lessonId);
            if(!$classroom||(int)($classroom->active_slot??0)!==1)return array();
            if((int)($classroom->schedule_version_id??0)!==$scheduleVersionId)return array();
            if((string)($classroom->starts_at_utc??'')!==$start||(string)($classroom->ends_at_utc??'')!==$end)return array();
            if(!in_array((string)($classroom->classroom_state??''),array('ready','rescheduled'),true))return array();
            $records=$this->repository->conferenceRecordsForClassroom((int)$classroom->id);
            if($records===array())return array();
            $matchedRecordIds=array();
            $scopes=array();
            foreach($legacy as$row){
                $provenance=trim((string)($row->provenance_digest??''));
                $match=null;
                foreach($records as$record){
                    $recordId=(int)($record->id??0);
                    if($recordId<1)continue;
                    $expected=CanonicalAttendanceIdempotency::evidence('google-meet-conference:'.$recordId);
                    if(hash_equals(substr($expected,0,63),substr($provenance,0,63))){
                        if($match!==null&&$match!==$recordId)return array();
                        $match=$recordId;
                    }
                }
                if($match===null)return array();
                $scope=CanonicalAttendanceRule::providerScope($row);
                if($scope===null)return array();
                $matchedRecordIds[$match]=$match;
                $scopes[$scope]=true;
            }
            $matched=array_values(array_filter($records,static fn(object $record):bool=>isset($matchedRecordIds[(int)($record->id??0)])));
            if($matched===array())return array();
            $state=$this->organizer->forOccurrence(
                (int)$classroom->id,
                $start,
                $end,
                $ruleVersion,
                MeetOrganizerAuthority::conferenceSpans($matched)
            );
            if(!empty($state['defer']))return array();
            $authorized=array_map('intval',(array)($state['conference_record_ids']??array()));
            foreach(array_keys($matchedRecordIds)as$recordId){
                if(!in_array((int)$recordId,$authorized,true))return array();
            }
            $liaison=$this->organizer->liaisonMap($state);
            if($liaison===array())return array();
            foreach($evidence as$row){
                if(!is_object($row))continue;
                $digest=(string)($row->provider_account_digest??'');
                if($digest!==''&&isset($liaison[$digest]))return array();
            }
            return $scopes;
        }catch(\Throwable){
            return array();
        }
    }
}
