<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\EmergencySuspensionService;
use Delnavazan\Platform\Core\Application\PostIntroPreparationService;
use Delnavazan\Platform\Core\Application\PostIntroSystemActor;
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;
use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository;
use Delnavazan\Platform\Integrations\GoogleWorkspace\MeetAlertService;
use Delnavazan\Platform\Integrations\GoogleWorkspace\MeetIntroAttendanceService;

/**
 * Delivered-by-default completion for an ended introductory class.
 *
 * The owner-directed workflow treats an introductory class that has ended as delivered: ten
 * minutes after the scheduled end this worker first asks the durable Google Meet evidence whether
 * the class really happened, and when the evidence does not qualify it records the delivered
 * outcome automatically so the continuation payment link is never held by an integration stall.
 * A mistaken completion is recoverable without a second payment — an Administrator schedules a
 * replacement introduction for the same Student, course and Teacher, and that path never creates a
 * payment.
 *
 * The worker never touches a classroom without an active slot on a confirmed, non-erased booking,
 * never replaces an existing intro outcome, and never completes an occurrence that has not ended.
 */
final class IntroCompletionDeadlineWorker {
    public const HOOK='dzn_intro_completion_deadline';
    /** The owner policy: the payment link waits at most this long past the scheduled end. */
    public const GRACE_SECONDS=PostIntroPreparationService::AUTOMATIC_COMPLETION_GRACE_SECONDS;
    private const BATCH=20;
    private const LOOKBACK_DAYS=7;

    public static function register():void{
        add_filter('cron_schedules',static function(array $schedules):array{
            $schedules['dzn_five_minutes']??=array('interval'=>300,'display'=>'Delnavazan every five minutes');
            return $schedules;
        });
        add_action(self::HOOK,array(__CLASS__,'run'));
        add_action('init',array(__CLASS__,'ensureScheduled'));
    }

    public static function ensureScheduled():void{
        if(!wp_next_scheduled(self::HOOK))wp_schedule_event(time()+120,'dzn_five_minutes',self::HOOK);
    }

    /**
     * @return array{examined:int,delivered:int,defaulted:int,skipped:int,errors:int}
     */
    public static function run():array{
        $now=gmdate('Y-m-d H:i:s');
        $stamp=(int)strtotime($now.' UTC');
        $exclusion=EmergencySuspensionService::sqlProtectedExclusion('c.teacher_id','m.starts_at_utc','m.ends_at_utc');
        $rows=(new GoogleWorkspaceRepository())->dueIntroCompletions(
            gmdate('Y-m-d H:i:s',$stamp-self::GRACE_SECONDS),
            gmdate('Y-m-d H:i:s',$stamp-self::LOOKBACK_DAYS*86400),
            PostIntroPreparationService::ELIGIBLE_FROM,
            self::BATCH,
            $exclusion
        );
        $result=array('examined'=>count($rows),'delivered'=>0,'defaulted'=>0,'skipped'=>0,'errors'=>0);
        foreach($rows as $row){
            try{
                $outcome=self::runClassroom((int)$row->id,$now);
                $state=(string)($outcome['state']??'');
                if($state==='delivered')$result['delivered']++;
                elseif($state==='defaulted')$result['defaulted']++;
                else $result['skipped']++;
            }catch(\Throwable $error){
                $result['errors']++;
                do_action('dzn_intro_completion_deadline_failed',(int)$row->id,get_class($error),(string)$error->getMessage());
            }
        }
        return $result;
    }

    /**
     * Evaluate one booking classroom at the automatic-completion deadline.
     *
     * @return array<string,mixed>
     */
    public static function runClassroom(int $classroomId,?string $now=null):array{
        $now??=gmdate('Y-m-d H:i:s');
        $stamp=(int)strtotime($now.' UTC');
        $repository=new GoogleWorkspaceRepository();
        $classroom=$repository->classroom($classroomId);
        if(!$classroom)return array('classroom_id'=>$classroomId,'state'=>'classroom_missing');
        if((int)$classroom->lesson_id>0||(int)($classroom->booking_confirmation_id??0)<1)return array('classroom_id'=>$classroomId,'state'=>'not_booking_classroom');
        if((int)($classroom->active_slot??0)!==1)return array('classroom_id'=>$classroomId,'state'=>'classroom_inactive');
        if(!in_array((string)($classroom->classroom_state??''),array('ready','rescheduled'),true))return array('classroom_id'=>$classroomId,'state'=>'classroom_not_reconcilable');
        $ends=(int)strtotime((string)$classroom->ends_at_utc.' UTC');
        if($ends===false||$ends+self::GRACE_SECONDS>$stamp)return array('classroom_id'=>$classroomId,'state'=>'deadline_not_reached');
        if($ends<$stamp-self::LOOKBACK_DAYS*86400)return array('classroom_id'=>$classroomId,'state'=>'outside_lookback');

        $postIntro=new PostIntroRepository();
        $confirmation=$postIntro->confirmationById((int)$classroom->booking_confirmation_id);
        if(!$confirmation)return array('classroom_id'=>$classroomId,'state'=>'confirmation_missing');
        if((string)$confirmation->state!=='confirmed')return array('classroom_id'=>$classroomId,'state'=>'confirmation_not_confirmed');
        if($confirmation->privacy_erased_at!==null)return array('classroom_id'=>$classroomId,'state'=>'privacy_erased');
        if((string)$classroom->starts_at_utc!==(string)$confirmation->starts_at_utc||(string)$classroom->ends_at_utc!==(string)$confirmation->ends_at_utc){
            return array('classroom_id'=>$classroomId,'state'=>'classroom_schedule_stale');
        }
        if((string)$confirmation->ends_at_utc<PostIntroPreparationService::ELIGIBLE_FROM)return array('classroom_id'=>$classroomId,'state'=>'outside_eligible_from');
        $existing=$postIntro->outcomeByBooking((int)$confirmation->booking_request_id);
        if($existing)return array('classroom_id'=>$classroomId,'state'=>'already_recorded','outcome'=>(string)$existing->outcome);
        if(EmergencySuspensionService::occurrenceSuspended((int)($confirmation->teacher_id??0),(string)$confirmation->starts_at_utc,(string)$confirmation->ends_at_utc)){
            return array('classroom_id'=>$classroomId,'state'=>'bcp_suspension_active');
        }

        // Evidence first: a class the provider can prove is recorded as provider-delivered so the
        // attendance ledger keeps its attribution. The deadline overrides only the "wait longer"
        // part of the assessment, never a contradicting fact.
        $evidence=(new MeetIntroAttendanceService($repository))->settleClassroom($classroomId,$now,true);
        if((string)($evidence['state']??'')==='delivered'){
            return array('classroom_id'=>$classroomId,'state'=>'delivered','outcome_id'=>(int)($evidence['outcome_id']??0));
        }

        $actorId=0;
        try{
            $recorded=PostIntroSystemActor::run(static function(int $systemActorId)use($confirmation,&$actorId):array{
                $actorId=$systemActorId;
                return (new PostIntroPreparationService())->recordAutomaticCompletion(
                    (string)$confirmation->uid,
                    'intro-automatic-completion-'.(string)$confirmation->uid
                );
            });
        }catch(\InvalidArgumentException $error){
            if($error->getMessage()==='intro_suspended_under_bcp_001')return array('classroom_id'=>$classroomId,'state'=>'bcp_suspension_active');
            throw $error;
        }
        self::auditDefaulted($confirmation,$classroom,$evidence,$actorId);
        $preparation=$postIntro->preparationByBooking((int)$confirmation->booking_request_id);
        $preparationState=$preparation?(string)$preparation->state:'';
        if($preparationState==='exception')self::alertStalled($classroom,$preparation);
        return array(
            'classroom_id'=>$classroomId,'state'=>'defaulted',
            'outcome_id'=>(int)($recorded['outcome_id']??0),
            'evidence_state'=>(string)($evidence['state']??''),
            'anomalies'=>array_values((array)($evidence['assessment']['anomalies']??array())),
            'preparation_state'=>$preparationState,
        );
    }

    /** Best-effort audit; the recorded outcome remains the authoritative fact. */
    private static function auditDefaulted(object $confirmation,object $classroom,array $evidence,int $actorId):void{
        global $wpdb;
        if(!isset($wpdb)||!is_object($wpdb))return;
        $table=$wpdb->prefix.'dzn_platform_audit_events';
        $key=hash('sha256','intro-automatic-completion|'.(string)$confirmation->uid);
        if((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE idempotency_key=%s",$key))>0)return;
        $detail=function_exists('wp_json_encode')?wp_json_encode(array(
            'resource'=>'booking_request',
            'booking_request_id'=>(int)$confirmation->booking_request_id,
            'confirmation_id'=>(int)$confirmation->id,
            'classroom_id'=>(int)$classroom->id,
            'grace_seconds'=>self::GRACE_SECONDS,
            'policy'=>'delivered_by_default_after_grace',
            'evidence_state'=>(string)($evidence['state']??''),
            'anomalies'=>array_values((array)($evidence['assessment']['anomalies']??array())),
        ),JSON_UNESCAPED_SLASHES):null;
        $ok=$wpdb->insert($table,array(
            'aggregate_type'=>'booking_request',
            'aggregate_id'=>(int)$confirmation->booking_request_id,
            'event_type'=>'intro_attendance.default_completed',
            'actor_type'=>'system','actor_id'=>$actorId>0?$actorId:null,
            'reason_code'=>'attendance_evidence_unavailable',
            'safe_detail'=>is_string($detail)?$detail:null,
            'idempotency_key'=>$key,
            'occurred_at'=>gmdate('Y-m-d H:i:s'),
        ));
        if($ok===false)do_action('dzn_intro_completion_deadline_audit_failed',(int)$classroom->id);
    }

    /** A delivered outcome whose continuation preparation failed must not fail silently. */
    private static function alertStalled(object $classroom,object $preparation):void{
        try{
            (new MeetAlertService())->raise(
                (int)$classroom->id,
                'intro_preparation_stalled',
                (string)($preparation->exception_code??'post_intro_preparation_failed'),
                'The introductory class was completed by default but the continuation invitation could not be prepared. Retry it from the Enrolment workspace.'
            );
        }catch(\Throwable){}
    }
}
