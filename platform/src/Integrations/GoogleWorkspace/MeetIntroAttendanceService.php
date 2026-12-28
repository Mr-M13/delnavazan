<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Application\{CanonicalAttendanceIdentityService,CanonicalAttendanceRule,PostIntroPreparationService,ProviderEvidenceSystemActor};
use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalAttendanceRepository,PostIntroRepository};

/**
 * Automatic introductory attendance from durable Google Meet participant sessions.
 *
 * A booking-linked introductory Lesson is created only after an outcome is recorded, so the
 * ordinary Phase-P path can never see the occurrence. This adapter therefore re-assesses the
 * durable participant sessions against the same locked `CanonicalAttendanceRule` used for
 * standard classes: presence, not identity — two or more participants other than the
 * organizer/liaison present together for the threshold inside the class window. A verified
 * mapping only labels a participant; it is not required for the class to count as delivered.
 *
 * The caller never supplies an assessment: the service re-reads the classroom, confirmation,
 * sessions and identity registry, normally waits until the post-class window has closed, and never
 * replaces an existing manual outcome. It creates no canonical Phase-P case or Phase-O outcome.
 */
final class MeetIntroAttendanceService {
    private const PROVIDER='google_meet';
    private const LOCK_PREFIX='dzn_intro_attendance_settle_';

    public function __construct(
        private ?GoogleWorkspaceRepository $repository=null,
        private ?PostIntroRepository $postIntro=null,
        private ?CanonicalAttendanceRepository $identities=null,
        private ?PostIntroPreparationService $preparation=null,
        private ?MeetAlertService $alerts=null,
        private ?IntroAttendanceEvidenceService $evidence=null
    ){
        $this->repository??=new GoogleWorkspaceRepository();
        $this->postIntro??=new PostIntroRepository();
        $this->identities??=new CanonicalAttendanceRepository();
        $this->preparation??=new PostIntroPreparationService();
        $this->alerts??=new MeetAlertService($this->repository);
        $this->evidence??=new IntroAttendanceEvidenceService($this->repository,$this->identities);
    }

    /**
     * Evaluate one booking classroom and record the delivered outcome when the evidence qualifies.
     *
     * The automatic-completion deadline passes `$assessBeforeWindowEnd = true`: the owner policy
     * records a delivered outcome ten minutes after the class ends regardless of attendance, so the
     * evidence that is already durable is assessed first and the caller falls back to the default
     * completion instead of waiting for the 30-minute post-class window to close.
     *
     * @return array<string,mixed>
     */
    public function settleClassroom(int $classroomId,?string $now=null,bool $assessBeforeWindowEnd=false):array{
        if($classroomId<1)throw new \InvalidArgumentException('meet_classroom_required');
        $now??=gmdate('Y-m-d H:i:s');
        $lock=self::LOCK_PREFIX.$classroomId;
        if(!$this->repository->acquireLock($lock,5))return array('state'=>'locked','retry'=>true);
        try{
            $classroom=$this->repository->classroom($classroomId);
            if(!$classroom)return array('state'=>'classroom_missing','retry'=>false);
            $confirmationId=(int)($classroom->booking_confirmation_id??0);
            if((int)$classroom->lesson_id>0||$confirmationId<1)return array('state'=>'not_booking_classroom','retry'=>false);
            $confirmation=$this->postIntro->confirmationById($confirmationId);
            if(!$confirmation)return array('state'=>'confirmation_missing','retry'=>false);
            if((string)$confirmation->state!=='confirmed')return array('state'=>'confirmation_not_confirmed','retry'=>false);
            if($confirmation->privacy_erased_at!==null)return array('state'=>'privacy_erased','retry'=>false);
            if((int)($classroom->active_slot??0)!==1)return array('state'=>'classroom_inactive','retry'=>false);
            if(!in_array((string)($classroom->classroom_state??''),array('ready','rescheduled'),true))return array('state'=>'classroom_not_reconcilable','retry'=>false);
            if((string)$classroom->starts_at_utc!==(string)$confirmation->starts_at_utc||(string)$classroom->ends_at_utc!==(string)$confirmation->ends_at_utc){
                return array('state'=>'classroom_schedule_stale','retry'=>false);
            }
            $records=$this->evidence->recordsForOccurrence($classroom,$confirmation);
            if($records===array())return array('state'=>'conference_record_required','retry'=>false);
            $existing=$this->postIntro->outcomeByBooking((int)$confirmation->booking_request_id);
            if($existing){
                $this->clearAlerts((int)$classroom->id);
                return array('state'=>'already_recorded','outcome'=>(string)$existing->outcome,'retry'=>false);
            }

            // Do not decide before the 15-minute post-class window closes: a late qualifying join
            // must be part of the same assessment, exactly as it is for a standard occurrence.
            $window=CanonicalAttendanceRule::window((string)$confirmation->starts_at_utc,(string)$confirmation->ends_at_utc);
            if((string)$window['window_end_utc']>$now&&!$assessBeforeWindowEnd)return array('state'=>'window_open','window_end_utc'=>(string)$window['window_end_utc'],'retry'=>true);

            // The organizer/liaison must be independently attributable before presence is counted:
            // with a confirmed companion join and no verified liaison the organizer could be
            // mistaken for a second participant. Defer on an unresolved companion or on any failed
            // organizer/companion read rather than treating failure as absence.
            $organizerReason=null;
            try{$liaison=$this->identities->liaisonDigests(self::PROVIDER);}
            catch(\Throwable){$liaison=array();$organizerReason='liaison_registry_unavailable';}
            if($organizerReason===null&&$liaison===array()){
                try{$companionJoined=$this->repository->recorderJoinedAt((int)$classroom->id)!==null;}
                catch(\Throwable){$companionJoined=false;$organizerReason='recorder_state_unavailable';}
                if($organizerReason===null&&$companionJoined)$organizerReason='recorder_join_without_liaison';
            }
            if($organizerReason!==null){
                $this->alerts->raise(
                    (int)$classroom->id,
                    'attendance_liaison_unresolved',
                    $organizerReason,
                    $organizerReason==='recorder_join_without_liaison'
                        ?'The recording companion joined but no independently verified organizer account exists, so introductory presence cannot be counted.'
                        :'Organizer or companion state could not be read safely, so introductory presence cannot be counted.'
                );
                return array('state'=>'liaison_unresolved','retry'=>true,'reason'=>$organizerReason);
            }
            try{$assessment=$this->assess($confirmation,$records);}
            catch(\RuntimeException $error){
                if($error->getMessage()!=='canonical_attendance_liaison_read_failed')throw $error;
                $this->alerts->raise(
                    (int)$classroom->id,
                    'attendance_liaison_unresolved',
                    'liaison_registry_unavailable',
                    'Organizer or companion state could not be read safely, so introductory presence cannot be counted.'
                );
                return array('state'=>'liaison_unresolved','retry'=>true,'reason'=>'liaison_registry_unavailable');
            }
            if(empty($assessment['eligible']))return array('state'=>'not_eligible','retry'=>false,'assessment'=>$assessment);
            if(!ProviderEvidenceSystemActor::isConfigured()){
                $this->alerts->raise(
                    (int)$classroom->id,
                    'attendance_actor_unconfigured',
                    'provider_evidence_system_actor_missing',
                    'Provision the provider evidence system actor (wp dzn-meet provision) so introductory attendance can be recorded automatically.'
                );
                return array('state'=>'actor_unconfigured','retry'=>true,'assessment'=>$assessment);
            }

            $evidence=array(
                'provider_code'=>self::PROVIDER,
                'rule_version'=>CanonicalAttendanceRule::RULE_VERSION,
                'threshold_seconds'=>CanonicalAttendanceRule::THRESHOLD_SECONDS,
                'qualifying_seconds'=>(int)$assessment['seconds'],
                'occurrence_start_utc'=>(string)$confirmation->starts_at_utc,
                'occurrence_end_utc'=>(string)$confirmation->ends_at_utc,
                'participant_roles'=>array('teacher','student'),
                'classroom_id'=>(int)$classroom->id,
                'conference_record_id'=>(int)($assessment['primary_record_id']??0),
                'session_count'=>(int)($assessment['session_count']??0),
                'segments'=>(array)($assessment['segments']??array()),
            );
            $auditActor=0;
            try{
                $recorded=ProviderEvidenceSystemActor::run(function(int $providerActorId) use ($confirmation,$evidence,&$auditActor){
                    $auditActor=$providerActorId;
                    return $this->preparation->recordProviderDelivered(
                        (string)$confirmation->uid,
                        $evidence,
                        'intro-attendance-auto-'.(string)$confirmation->uid
                    );
                });
            }catch(\Throwable $error){
                do_action('dzn_intro_attendance_auto_failed',(int)$classroom->id,get_class($error),(string)$error->getMessage());
                $this->alerts->raise((int)$classroom->id,'attendance_intake_failed',get_class($error),$error->getMessage());
                return array('state'=>'settlement_failed','retry'=>true,'assessment'=>$assessment,'error'=>get_class($error));
            }
            $this->auditDelivered($confirmation,$classroom,$assessment,$evidence,$auditActor);
            $this->clearAlerts((int)$classroom->id);
            return array(
                'state'=>'delivered','retry'=>false,
                'outcome_id'=>(int)($recorded['outcome_id']??0),
                'created'=>!empty($recorded['created']),
                'assessment'=>$assessment,
            );
        }finally{
            $this->repository->releaseLock($lock);
        }
    }

    /** Clear the two advisories this adapter raises once the outcome is recorded. */
    private function clearAlerts(int $classroomId):void{
        $this->alerts->resolve($classroomId,'attendance_liaison_unresolved');
        $this->alerts->resolve($classroomId,'attendance_actor_unconfigured');
        $this->alerts->resolve($classroomId,'attendance_intake_failed');
    }

    /**
     * Presence-based introductory assessment: two or more participants other than the
     * organizer/liaison, simultaneously present for the locked threshold inside the class window.
     * Identity is not required; it only labels a participant when a verified mapping exists.
     * The occurrence-bound records and reconnect-aware presence come from the shared evidence
     * service, so automatic settlement and the Academy snapshot cannot disagree.
     *
     * @param list<object> $records
     */
    private function assess(object $confirmation,array $records):array{
        $assessed=$this->evidence->assessmentForRecords($confirmation,$records);
        $assessment=$assessed['assessment'];
        $anomalies=array();
        if($assessment['participants']<CanonicalAttendanceRule::MIN_PARTICIPANTS)$anomalies[]='participants_below_two';
        elseif($assessment['seconds']<CanonicalAttendanceRule::THRESHOLD_SECONDS)$anomalies[]='presence_below_threshold';
        foreach($assessment['excluded'] as$excluded){
            $reason=(string)($excluded['reason']??'');
            if(in_array($reason,array(CanonicalAttendanceRule::EXCLUDED_IMPOSSIBLE_INTERVAL,CanonicalAttendanceRule::EXCLUDED_OPEN_INTERVAL,CanonicalAttendanceRule::EXCLUDED_INVALID_INTERVAL),true))$anomalies[]=$reason;
        }
        $assessment['session_count']=$assessed['session_count'];
        $assessment['primary_record_id']=$assessed['primary_record_id'];
        $assessment['anomalies']=array_values(array_unique($anomalies));
        return $assessment;
    }

    /** Best-effort audit; the recorded outcome remains the authoritative fact. */
    private function auditDelivered(object $confirmation,object $classroom,array $assessment,array $evidence,int $actorId):void{
        global $wpdb;
        if(!isset($wpdb)||!is_object($wpdb))return;
        $table=$wpdb->prefix.'dzn_platform_audit_events';
        $key=hash('sha256','intro-attendance-auto|'.(string)$confirmation->uid);
        if((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE idempotency_key=%s",$key))>0)return;
        $detail=function_exists('wp_json_encode')?wp_json_encode(array(
            'resource'=>'booking_request',
            'booking_request_id'=>(int)$confirmation->booking_request_id,
            'confirmation_id'=>(int)$confirmation->id,
            'classroom_id'=>(int)$classroom->id,
            'conference_record_id'=>(int)($evidence['conference_record_id']??0),
            'provider_code'=>self::PROVIDER,
            'rule_version'=>CanonicalAttendanceRule::RULE_VERSION,
            'threshold_seconds'=>CanonicalAttendanceRule::THRESHOLD_SECONDS,
            'qualifying_seconds'=>(int)$assessment['seconds'],
            'session_count'=>(int)($assessment['session_count']??0),
            'segments'=>(array)($assessment['segments']??array()),
            'participant_roles'=>array('teacher','student'),
        ),JSON_UNESCAPED_SLASHES):null;
        $ok=$wpdb->insert($table,array(
            'aggregate_type'=>'booking_request',
            'aggregate_id'=>(int)$confirmation->booking_request_id,
            'event_type'=>'intro_attendance.auto_delivered',
            'actor_type'=>'system','actor_id'=>$actorId>0?$actorId:null,
            'reason_code'=>'provider_evidence_delivered',
            'safe_detail'=>is_string($detail)?$detail:null,
            'idempotency_key'=>$key,
            'occurred_at'=>gmdate('Y-m-d H:i:s'),
        ));
        if($ok===false)do_action('dzn_intro_attendance_audit_failed',(int)$classroom->id);
    }
}
