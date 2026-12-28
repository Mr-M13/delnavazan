<?php
namespace Delnavazan\Platform\Admin\Cli;

use Delnavazan\Platform\Integrations\GoogleWorkspace\{GoogleWorkspaceApiClient,GoogleWorkspaceClassroomRule,GoogleWorkspaceClassroomService,GoogleWorkspaceOAuthService,GoogleWorkspaceRepository,MeetAttendanceService,MeetRecordingService};
use Delnavazan\Platform\Core\Application\{CanonicalAttendanceIntakeService,CanonicalAttendanceRule,CanonicalAttendanceSettlementSystemActor,ProviderEvidenceSystemActor};
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository;

/** Operator commands for the Google Meet migration. No command deletes historical data. */
final class MeetMigrationCommand {
    public static function register():void{
        \WP_CLI::add_command('dzn-meet',__CLASS__);
    }

    /** Every mutating manual command must run as a real administrator. */
    private static function requireOperator():int{
        $id=(int)get_current_user_id();
        $manageOptions=function_exists('current_user_can')&&current_user_can('manage_options');
        $manageLessons=function_exists('current_user_can')&&(current_user_can('dzn_manage_lessons')||current_user_can('dzn_manage_provider_integrations'));
        if(!MeetCommandPolicy::operatorAllowed($id,$manageOptions,$manageLessons))\WP_CLI::error('Administrator authorization is required. Run with --user=<administrator_id>.');
        return $id;
    }

    /** Show credential-safe attendance actors, classroom and reconciliation counts. */
    public function status():void{
        // Credential-safe status: never read OAuth health, decrypt provider secrets, initialize
        // fallback salts or print the organizer address here. Use the protected read-only production
        // diagnostic for credential-safe organizer/presence observation.
        $repository=new GoogleWorkspaceRepository();
        $report=(new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomReconciler($repository))->report(200);
        \WP_CLI::log('Organizer: omitted (credential-safe status; use the protected read-only production diagnostic)');
        \WP_CLI::log('Ready classrooms: '.count(array_filter($repository->upcoming(200),static fn($row)=>in_array((string)$row->classroom_state,array('ready','rescheduled'),true))));
        \WP_CLI::log('Missing future lesson classrooms: '.(int)($report['counts']['missing_lesson_classrooms']??0));
        \WP_CLI::log('Missing future booking classrooms: '.(int)($report['counts']['missing_booking_classrooms']??0));
        \WP_CLI::log('Unconfirmed accepted bookings: '.(int)($report['counts']['unconfirmed_booking_projections']??0));
        \WP_CLI::log('Failed booking projections: '.(int)($report['counts']['failed_booking_projections']??0));
        \WP_CLI::log('Blocked/failed classrooms: '.(int)($report['counts']['blocked_or_failed_classrooms']??0));
        \WP_CLI::log('Automatic discovery: '.(!empty($report['automatic_reconciliation'])?$report['automatic_reconciliation']:'disabled'));
        \WP_CLI::log('Open Meet alerts: '.count($repository->alerts('open',200)));
        try{
            $liaisonRepository=new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository();
            $authority=new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority($repository,$liaisonRepository);
            $binding=$authority->currentBinding();
            $state=$authority->resolveAuthority();
            \WP_CLI::log('Organizer authority: '.(!empty($binding['ok'])?'ready':'unavailable'));
            \WP_CLI::log('Verified organizer liaisons: '.count($state['liaison']));
            \WP_CLI::log('Stale organizer liaisons: '.count($state['stale_digests']));
            \WP_CLI::log('Conflicting organizer liaisons: '.count($state['conflict_digests']));
            \WP_CLI::log('Legacy organizer liaisons pending retirement: '.count($liaisonRepository->activeLiaisonMappings('google_meet')));
        }catch(\Throwable){
            \WP_CLI::warning('Organizer liaison counts could not be read safely.');
        }
        \WP_CLI::log('Worker scheduled: '.(wp_next_scheduled(\Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceWorker::HOOK)?'yes':'no'));
        \WP_CLI::log('Booking projection worker scheduled: '.(wp_next_scheduled(\Delnavazan\Platform\Integrations\BookingCalendarProjectionWorker::HOOK)?'yes':'no'));
        \WP_CLI::log('Provider evidence actor: '.(ProviderEvidenceSystemActor::isConfigured()?'ready':'unconfigured'));
        \WP_CLI::log('Settlement actor: '.(CanonicalAttendanceSettlementSystemActor::isConfigured()?'ready':'unconfigured'));
        try{\WP_CLI::log('Pending settlements: '.(new CanonicalAttendanceRepository())->pendingSettlementCount());}catch(\Throwable){}
    }

    /**
     * Provision the narrow actors used to ingest verified Meet evidence and settle admitted cases.
     *
     * ## OPTIONS
     * [--settlement-only]
     * : Do not touch the provider-evidence actor; require it already configured and provision only
     * the missing dedicated settlement actor.
     */
    public function provision_attendance_actor(array $args,array $assoc):void{
        self::requireOperator();
        $settlementOnly=!empty($assoc['settlement-only']);
        if($settlementOnly&&!ProviderEvidenceSystemActor::isConfigured()){
            \WP_CLI::error('Provider evidence actor is not configured; run wp dzn-meet provision_attendance_actor --user=<administrator_id> without --settlement-only.');
        }
        try{
            $providerId=$settlementOnly?null:ProviderEvidenceSystemActor::provision();
            $settlementId=CanonicalAttendanceSettlementSystemActor::provision();
        }catch(\Throwable $error){
            $message=$error->getMessage();
            if(in_array($message,array('provider_evidence_system_actor_unauthorized','attendance_settlement_system_actor_unauthorized'),true))\WP_CLI::error('A real administrator is required. Re-run with --user=<administrator_id>.');
            if($message==='attendance_settlement_system_actor_conflict')\WP_CLI::error('The settlement actor login is already owned by another account; resolve the account conflict before provisioning.');
            if(in_array($message,array('attendance_settlement_system_actor_role_unavailable','attendance_settlement_system_actor_user_unavailable'),true))\WP_CLI::error('The settlement actor could not be provisioned; check WordPress role and user creation, then retry.');
            throw $error;
        }
        if($settlementOnly){
            \WP_CLI::success('Provider evidence actor remains ready. Settlement actor ready: '.$settlementId.'.');
            return;
        }
        \WP_CLI::success('Provider evidence actor ready: '.$providerId.'. Settlement actor ready: '.$settlementId.'.');
    }

    /**
     * Converge durable settlement_pending attendance cases under the narrow settlement actor.
     *
     * ## OPTIONS
     * [--limit=<n>]
     * : Maximum number of pending cases to examine. Default 25.
     */
    public function settle_pending(array $args,array $assoc):void{
        self::requireOperator();
        if(!CanonicalAttendanceSettlementSystemActor::isConfigured())\WP_CLI::error('Settlement actor is not provisioned. Run wp dzn-meet provision_attendance_actor --user=<administrator_id>.');
        $limit=isset($assoc['limit'])?max(1,min(100,(int)$assoc['limit'])):25;
        try{
            $result=CanonicalAttendanceSettlementSystemActor::run(fn()=>(new CanonicalAttendanceIntakeService())->reconcilePendingSettlements($limit));
        }catch(\Throwable $error){
            if(in_array($error->getMessage(),array('attendance_settlement_system_actor_unconfigured','attendance_settlement_system_actor_invalid','Unauthorized'),true))\WP_CLI::error($error->getMessage());
            throw $error;
        }
        $summary='Settlement recovery examined '.(int)$result['examined'].' · settled '.(int)$result['settled'].' · skipped '.(int)$result['skipped'].' · failed '.(int)$result['failed'].'.';
        if((int)$result['failed']>0)\WP_CLI::error($summary);
        \WP_CLI::success($summary);
    }

    /**
     * Provision future canonical lessons and confirmed intro bookings on the organizer account.
     *
     * This is an explicit recovery command. The dry run is the production approval gate; it makes no
     * provider call and changes no row.
     *
     * ## OPTIONS
     * [--limit=<n>]
     * : Total operation limit across all categories. Default 50.
     * [--dry-run]
     * : Report exact records and intended changes without calling Google or changing local state.
     * [--json]
     * : Emit the complete secret-free dry-run report as JSON.
     * [--plan=<digest>]
     * : Required for apply. The exact plan_digest printed by the reviewed dry run.
     */
    public function migrate(array $args,array $assoc):void{
        $limit=isset($assoc['limit'])?max(1,min(500,(int)$assoc['limit'])):50;
        $dry=!empty($assoc['dry-run']);
        self::requireOperator();
        $decision=MeetCommandPolicy::repair($dry,$assoc['plan']??null);
        if($decision['mode']==='rejected')\WP_CLI::error((string)$decision['message']);
        $reconciler=new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomReconciler();
        if($dry){
            $report=$reconciler->report($limit);
            if(!empty($assoc['json'])){\WP_CLI::log((string)wp_json_encode($report,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));return;}
            self::printReport($report);
            \WP_CLI::success('Dry run only. Approve plan '.$report['plan_digest'].' explicitly before applying.');
            return;
        }
        try{
            $result=$reconciler->run($limit,true,false,(string)$decision['plan']);
        }catch(\Throwable $error){
            if($error->getMessage()==='meet_reconciliation_plan_stale')\WP_CLI::error('The approved plan is stale. The current records no longer match the reviewed plan digest; generate a new dry run.');
            throw $error;
        }
        self::printActions($result['actions'],false);
        \WP_CLI::success('Plan '.$result['plan_id'].' · planned '.(int)$result['planned'].' · attempted '.(int)$result['attempted'].' · succeeded '.(int)$result['succeeded'].' · failed '.(int)$result['failed'].' · skipped '.(int)$result['skipped']);
    }

    /** Alias with an explicit name for the production reconciliation approval step. */
    public function repair(array $args,array $assoc):void{
        $this->migrate($args,$assoc);
    }

    /**
     * Retry one terminal booking projection without requiring the Teacher to accept again.
     *
     * ## OPTIONS
     * --confirmation_id=<id>
     * [--expected_version=<n>]
     * : Refuse the retry if the confirmation version changed after review.
     * [--reason=<text>]
     * : Audited administrator reason.
     *
     * ## EXAMPLES
     * wp dzn-meet retry-booking --confirmation_id=123 --expected_version=4 --reason="Organizer permission corrected" --user=1
     */
    public function retry_booking(array $args,array $assoc):void{
        self::requireOperator();
        $id=(int)($assoc['confirmation_id']??0);
        if($id<1)\WP_CLI::error('--confirmation_id is required.');
        $expected=isset($assoc['expected_version'])?max(1,(int)$assoc['expected_version']):null;
        $reason=trim((string)($assoc['reason']??'administrator_projection_retry'));
        try{
            $result=(new \Delnavazan\Platform\Integrations\BookingCalendarProjectionService())->retryFailed($id,$expected,$reason);
        }catch(\Throwable $error){
            if(trim($error->getMessage())==='Unauthorized')\WP_CLI::error('Administrator authorization is required. Re-run with --user=<administrator_id>.');
            throw $error;
        }
        \WP_CLI::success('Booking '.$id.' projection state: '.(string)($result['state']??'unknown').(!empty($result['failure_reason_code'])?' · '.$result['failure_reason_code']:''));
    }

    /**
     * Read-only discovery and explicitly authorised repair of inconsistent accepted bookings.
     *
     * The default is always a dry run. Apply requires one exact confirmation id, its reviewed
     * version and an audited reason. No command ever replays every failed booking.
     *
     * ## OPTIONS
     * [--confirmation_id=<id>]
     * : Assess one exact confirmation.
     * [--apply]
     * : Mutate only the explicitly selected confirmation. Requires --confirmation_id,
     * --expected_version and --reason.
     * [--expected_version=<n>]
     * : The confirmation version shown by the reviewed dry run.
     * [--reason=<text>]
     * : Required audited administrator reason for apply (12–255 characters).
     * [--limit=<n>]
     * : Discovery limit. Default 200.
     * [--json]
     * : Emit the secret-free report as JSON.
     *
     * ## EXAMPLES
     * wp dzn-meet booking-recovery --limit=200 --json --user=1
     * wp dzn-meet booking-recovery --confirmation_id=123 --apply --expected_version=4 --reason="Organizer permission corrected" --user=1
     */
    public function booking_recovery(array $args,array $assoc):void{
        self::requireOperator();
        $apply=!empty($assoc['apply']);
        $confirmationId=(int)($assoc['confirmation_id']??0);
        $expected=isset($assoc['expected_version'])?max(0,(int)$assoc['expected_version']):0;
        $reason=trim((string)($assoc['reason']??''));
        $audit=new \Delnavazan\Platform\Core\Application\BookingRecoveryAuditService();
        if(!$apply){
            $rows=$confirmationId>0?array_filter(array($audit->assess($confirmationId))):$audit->inconsistent(isset($assoc['limit'])?(int)$assoc['limit']:200);
            $report=array('dry_run'=>true,'records'=>array_values($rows));
            if(!empty($assoc['json'])){\WP_CLI::log((string)wp_json_encode($report,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));return;}
            if(!$report['records'])\WP_CLI::success('No inconsistent accepted booking records matched.');
            foreach($report['records'] as $row)\WP_CLI::log(
                'confirmation='.(int)$row['confirmation_id'].' · request='.(string)$row['booking_reference']
                .' · teacher='.(int)$row['teacher_id'].' · confirmation_state='.(string)$row['confirmation_state']
                .' · version='.(int)$row['confirmation_version'].' · delivery='.(string)$row['delivery_state']
                .' · offer='.($row['offer_state']??'none').' · active='.($row['offer_active_slot']??'null')
                .' · classroom='.($row['classroom_state']??'none').' · failure='.($row['failure_reason_code']??'none')
                .' · attempts='.(int)$row['attempt_count'].' · organizer='.(string)$row['organizer_state']
                .' · admin_retry='.(!empty($row['administrator_retry_eligible'])?'eligible':'not_eligible')
                .' · action='.(string)$row['recommended_action']
            );
            \WP_CLI::success('Dry run only. No booking, offer, classroom or notification was changed.');
            return;
        }
        if($confirmationId<1||$expected<1)\WP_CLI::error('--apply requires --confirmation_id and --expected_version from the reviewed dry run.');
        if(!\Delnavazan\Platform\Integrations\GoogleWorkspace\MeetClassroomRetryRule::reasonRequired((int)get_current_user_id(),$reason))\WP_CLI::error('--reason must be a documented administrator reason (12–255 characters).');
        $assessment=$audit->assess($confirmationId);
        if(!$assessment)\WP_CLI::error('The selected booking is not an inconsistent accepted booking.');
        if((int)$assessment['confirmation_version']!==$expected)\WP_CLI::error('The selected booking changed after review. Re-run the dry run; no change was made.');
        if(empty($assessment['administrator_retry_eligible']))\WP_CLI::error('The selected booking is not eligible for classroom retry: '.($assessment['recommended_action']??'manual_review').'. No change was made.');
        $result=(new \Delnavazan\Platform\Integrations\BookingCalendarProjectionService())->retryFailed($confirmationId,$expected,$reason);
        \WP_CLI::success('Booking '.$confirmationId.' projection state: '.(string)($result['state']??'unknown').'. Teacher acceptance was preserved and no new offer was created.');
    }

    /**
     * Run the classroom worker manually (safe, bounded and idempotent).
     *
     * Manual discovery is preview-only. Apply missing-row discovery through `repair`.
     *
     * ## OPTIONS
     * [--discover]
     * : Preview future lessons/bookings that have no classroom row (requires --dry-run).
     * [--dry-run]
     * : Print the planned actions only.
     * [--plan=<digest>]
     * : Required for a manual apply. Use the digest from a matching worker dry run.
     * [--limit=<n>]
     */
    public function worker(array $args,array $assoc):void{
        $limit=isset($assoc['limit'])?max(1,min(100,(int)$assoc['limit'])):25;
        $discover=!empty($assoc['discover']);
        $dry=!empty($assoc['dry-run']);
        self::requireOperator();
        $decision=MeetCommandPolicy::worker($dry,$discover,$assoc['plan']??null);
        if($decision['mode']==='rejected')\WP_CLI::error((string)$decision['message']);
        if($dry){
            $result=(new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomReconciler())->run($limit,$discover,true);
            self::printActions($result['actions'],true);
            if($discover)\WP_CLI::warning('To apply discovered rows, use wp dzn-meet repair --plan=<digest>; manual worker discovery cannot apply.');
            \WP_CLI::success('Plan '.$result['plan_id'].' · planned '.(int)$result['planned'].' · dry-run only.');
            return;
        }
        try{
            $result=(new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomReconciler())->run($limit,false,false,(string)$decision['plan']);
        }catch(\Throwable $error){
            if($error->getMessage()==='meet_reconciliation_plan_stale')\WP_CLI::error('The approved plan is stale. Generate a new dry run before retrying.');
            throw $error;
        }
        self::printActions($result['actions'],false);
        \WP_CLI::success('Plan '.$result['plan_id'].' · attempted '.(int)$result['attempted'].' · succeeded '.(int)$result['succeeded'].' · failed '.(int)$result['failed'].' · skipped '.(int)$result['skipped']);
    }

    /**
     * Move the co-host role to a replacement Teacher on an existing classroom.
     *
     * ## OPTIONS
     * --lesson_id=<id>
     * : Canonical Lesson id.
     * --teacher_id=<id>
     * : New canonical Teacher id.
     */
    public function replace_teacher(array $args,array $assoc):void{
        self::requireOperator();
        $lessonId=(int)($assoc['lesson_id']??0);$teacherId=(int)($assoc['teacher_id']??0);
        if($lessonId<1||$teacherId<1)\WP_CLI::error('--lesson_id and --teacher_id are required.');
        $result=(new GoogleWorkspaceClassroomService())->replaceTeacher($lessonId,$teacherId);
        \WP_CLI::success('Co-host updated for classroom '.(int)$result['classroom_id'].'.');
    }

    /**
     * Explicitly approve a documented co-host exception for one lesson.
     *
     * ## OPTIONS
     * --lesson_id=<id>
     * --reason=<text>
     * [--reason_code=<code>]
     *
     * ## EXAMPLES
     * wp dzn-meet approve-cohost-exception --lesson_id=456 --reason="Documented operational exception" --user=1
     */
    public function approve_cohost_exception(array $args,array $assoc):void{
        self::requireOperator();
        $lessonId=(int)($assoc['lesson_id']??0);$reason=trim((string)($assoc['reason']??''));$code=(string)($assoc['reason_code']??'operator_exception');
        if($lessonId<1||strlen($reason)<12)\WP_CLI::error('--lesson_id and a documented --reason (12+ chars) are required.');
        $result=(new GoogleWorkspaceClassroomService())->approveCoHostException($lessonId,(int)get_current_user_id(),$code,$reason);
        \WP_CLI::success('Co-host exception approved for classroom '.(int)$result['classroom_id'].'.');
    }

    /**
     * Explicitly retry one eligible lesson projection after its cause is corrected.
     *
     * ## OPTIONS
     * --lesson_id=<id>
     * --reason=<text>
     * : Required audited administrator reason (12–255 characters).
     * [--reason_code=<code>]
     *
     * ## EXAMPLES
     * wp dzn-meet retry-classroom --lesson_id=456 --reason="Workspace tenant co-host policy corrected" --user=1
     */
    public function retry_classroom(array $args,array $assoc):void{
        self::requireOperator();
        $lessonId=(int)($assoc['lesson_id']??0);
        $reason=trim((string)($assoc['reason']??''));
        $reasonCode=(string)($assoc['reason_code']??'manual_retry_authorized');
        if($lessonId<1||strlen($reason)<12)\WP_CLI::error('--lesson_id and an audited --reason (12+ chars) are required. Use --user=<administrator>.');
        try{
            $result=(new GoogleWorkspaceClassroomService())->retryClassroom($lessonId,(int)get_current_user_id(),$reason,$reasonCode);
        }catch(\Throwable $error){
            $message=trim($error->getMessage());
            if(in_array($message,array('meet_lesson_required','meet_lesson_archived','meet_lesson_not_authorised','meet_lesson_cancelled','meet_lesson_completed','schedule_version_unusable','lesson_ended','meet_classroom_schedule_stale','meet_classroom_history_not_retryable','meet_classroom_retry_conflict','meet_retry_busy','meet_retry_reason_required','Unauthorized'),true)){
                \WP_CLI::error($message);
            }
            throw $error;
        }
        \WP_CLI::success('Classroom '.(int)$result['classroom_id'].' retried for lesson '.$lessonId.' · state '.(string)$result['state'].' · reset '.($result['reset']?'yes':'no'));
    }

    /**
     * Record the next prospective canonical attendance cutover (owner policy activation).
     *
     * The presence rule starts applying to occurrences that begin at or after this instant. The
     * instant must still be in the future; an earlier class keeps the rule it was admitted under.
     *
     * ## OPTIONS
     * --at=<YYYY-MM-DD HH:MM:SS>  UTC activation instant, a few minutes in the future.
     *
     * ## EXAMPLES
     *     wp dzn-meet attendance_cutover --at="2026-11-26 12:00:00" --user=1
     */
    public function attendance_cutover(array $args,array $assoc):void{
        self::requireOperator();
        $at=trim((string)($assoc['at']??''));
        if($at==='') \WP_CLI::error('--at is required (UTC Y-m-d H:i:s).');
        try{
            $result=(new CanonicalAttendanceIntakeService())->recordCutoverPolicy($at,'attendance-cutover-'.$at);
        }catch(\Throwable $error){
            \WP_CLI::error($error->getMessage());
            return;
        }
        \WP_CLI::success('Attendance cutover recorded: policy #'.(int)($result['policy_id']??0).' from '.$at.' UTC under '.CanonicalAttendanceRule::RULE_VERSION.'.');
    }

    /** Reconcile ended classrooms' recordings and participant sessions. */
    public function reconcile(array $args,array $assoc):void{
        self::requireOperator();
        $limit=isset($assoc['limit'])?max(1,min(100,(int)$assoc['limit'])):20;
        $repository=new GoogleWorkspaceRepository();$ok=0;$failed=0;
        foreach($repository->dueReconciliation($limit) as $classroom){
            try{
                $result=(new MeetRecordingService($repository))->reconcileClassroom((int)$classroom->id);
                if(!empty($result['reconciled']))(new MeetAttendanceService($repository))->reconcileClassroom((int)$classroom->id);
                $ok++;
            }catch(\Throwable $error){\WP_CLI::warning('classroom '.(int)$classroom->id.': '.$error->getMessage());$failed++;}
        }
        \WP_CLI::success('Reconciled: '.$ok.' · failed: '.$failed);
    }

    /**
     * List the signed-in Meet accounts and participant sessions for one classroom.
     *
     * Signed-in participants expose only `users/{id}`. This read-only command prints the exact
     * account key needed by `map_account`; anonymous and phone guests are reported as unmappable.
     *
     * ## OPTIONS
     * --classroom_id=<id>
     * [--format=<table|json>]
     *
     * ## EXAMPLES
     * wp dzn-meet participant_accounts --classroom_id=123 --user=1
     * wp dzn-meet participant_accounts --classroom_id=123 --format=json --user=1
     */
    public function participant_accounts(array $args,array $assoc):void{
        self::requireOperator();
        $classroomId=(int)($assoc['classroom_id']??0);
        $format=(string)($assoc['format']??'table');
        if($classroomId<1)\WP_CLI::error('--classroom_id is required.');
        if(!in_array($format,array('table','json'),true))\WP_CLI::error('--format must be table or json.');
        $repository=new GoogleWorkspaceRepository();
        $classroom=$repository->classroom($classroomId);
        if(!$classroom)\WP_CLI::error('Classroom '.$classroomId.' was not found.');
        $record=$repository->conferenceRecordForClassroom($classroomId);
        if(!$record)\WP_CLI::error('No conference record is stored for classroom '.$classroomId.'. Reconcile the classroom first.');
        $api=new GoogleWorkspaceApiClient($repository);
        $participants=$api->listParticipants((string)$record->conference_record_name);
        if($participants['status']<200||$participants['status']>=300)\WP_CLI::error('Meet participants could not be read (HTTP '.(int)$participants['status'].').');
        $rows=array();
        foreach((array)($participants['body']['participants']??array()) as $participant){
            if(!is_array($participant))continue;
            $name=trim((string)($participant['name']??''));
            if($name==='')continue;
            $signed=$participant['signedinUser']??null;
            $anonymous=$participant['anonymousUser']??null;
            $phone=$participant['phoneUser']??null;
            $type='unknown';$account=null;$display='';
            if(is_array($signed)&&trim((string)($signed['user']??''))!==''){
                $type='signedin';$account=trim((string)$signed['user']);$display=trim((string)($signed['displayName']??''));
            }elseif(is_array($anonymous)){
                $type='anonymous';$display=trim((string)($anonymous['displayName']??''));
            }elseif(is_array($phone)){
                $type='phone';$display=trim((string)($phone['displayName']??''));
            }
            $sessions=array();
            $list=$api->listParticipantSessions($name);
            if($list['status']>=200&&$list['status']<300){
                foreach((array)($list['body']['participantSessions']??array()) as $session){
                    if(!is_array($session))continue;
                    $sessions[]=array(
                        'name'=>(string)($session['name']??''),
                        'join_at_utc'=>GoogleWorkspaceClassroomRule::fromRfc3339((string)($session['startTime']??'')),
                        'leave_at_utc'=>GoogleWorkspaceClassroomRule::fromRfc3339((string)($session['endTime']??'')),
                    );
                }
            }
            $rows[]=array('participant_name'=>$name,'type'=>$type,'account_key'=>$account,'display_name'=>$display,'sessions'=>$sessions);
        }
        if($format==='json'){
            \WP_CLI::line((string)wp_json_encode(array('classroom_id'=>$classroomId,'conference_record'=> (string)$record->conference_record_name,'participants'=>$rows),JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT));
            return;
        }
        if(!$rows){ \WP_CLI::log('No participant resource was returned for this conference record.'); return; }
        foreach($rows as $row){
            $sessions=array_map(static fn(array $session):string=>(string)$session['name'].'('.substr((string)$session['join_at_utc'],0,16).'→'.substr((string)$session['leave_at_utc'],0,16).')',$row['sessions']);
            \WP_CLI::log(
                'type='.$row['type']
                .' · account='.($row['account_key']!==null?$row['account_key']:'not map-able')
                .' · display='.($row['display_name']!==''?$row['display_name']:'—')
                .' · sessions='.(!$sessions?'none':implode(', ',$sessions))
            );
        }
        \WP_CLI::log('Map a signed-in account with: wp dzn-meet map_account --role=teacher|student --participant_id=<id> --account_key=<users/id> --user=<administrator_id>');
        \WP_CLI::log('After independently verifying the organizer account and current organizer OAuth identity, map it with: wp dzn-meet map_liaison --account_key=<users/id> --evidence_reference=<verification-reference> --user=<administrator_id>');
    }

    /**
     * Map a Meet participant account to a canonical Teacher or Student for attendance.
     *
     * Signed-in Meet participants expose `users/{id}`; use `participant_accounts` to read the exact
     * account key for one classroom, then map it to the canonical Teacher or Student.
     *
     * ## OPTIONS
     * --role=<teacher|student>
     * --participant_id=<id>
     * --account_key=<users/id>
     */
    public function map_account(array $args,array $assoc):void{
        self::requireOperator();
        $role=(string)($assoc['role']??'');$participantId=(int)($assoc['participant_id']??0);$account=trim((string)($assoc['account_key']??''));
        if(!in_array($role,array('teacher','student'),true)||$participantId<1||$account==='')\WP_CLI::error('--role, --participant_id and --account_key are required.');
        $result=(new \Delnavazan\Platform\Core\Application\CanonicalAttendanceIdentityService())->record(array(
            'provider_code'=>'google_meet','participant_role'=>$role,'participant_id'=>$participantId,
            'provider_account_key'=>$account,'provenance_reference'=>'operator-meet-account-mapping',
            'evidence_reference'=>'operator-meet-account-mapping-'.$participantId,
        ),'meet-account-map-'.$role.'-'.$participantId.'-'.hash('sha256',$account));
        \WP_CLI::success('Mapped Meet account to '.$role.' '.(int)$result['participant_id'].'.');
    }

    /**
     * Record one independently verified organizer/liaison Meet account (never a Teacher or Student).
     *
     * The mapping is bound to the current verified organizer OAuth connection identity digest;
     * changing the organizer identity makes the old binding stale rather than trusted. Read
     * `participant_accounts` and verify the organizer account through provider/OAuth evidence first.
     * The mapping is recorded by the authenticated administrator with participant_id 0; timing-based
     * attribution is never performed and conflicting/ambiguous bindings are refused.
     *
     * ## OPTIONS
     * --account_key=<users/id>
     * --evidence_reference=<verification-reference>
     */
    public function map_liaison(array $args,array $assoc):void{
        self::requireOperator();
        $account=trim((string)($assoc['account_key']??''));
        $evidence=trim((string)($assoc['evidence_reference']??''));
        if(preg_match('/^users\/[A-Za-z0-9._-]{1,128}$/D',$account)!==1)\WP_CLI::error('--account_key must be a signed-in Meet account key (users/<id>).');
        if(strlen($evidence)<3||strlen($evidence)>240||preg_match('/[\x00-\x1f\x7f]/',$evidence)===1)\WP_CLI::error('--evidence_reference must be a 3 to 240 character verification reference.');
        $repository=new GoogleWorkspaceRepository();
        $identities=new CanonicalAttendanceRepository();
        $authority=new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority($repository,$identities);
        $binding=$authority->currentBinding();
        if(empty($binding['ok']))\WP_CLI::error('Organizer OAuth connection identity is unavailable or unverified. Reconnect the organizer account before recording a liaison.');
        $state=$authority->resolveAuthority();
        if(!empty($state['defer'])){
            \WP_CLI::error('Organizer verification is blocked ('.(string)($state['reason']??'organizer_authority_unavailable').'). Resolve the existing liaison state with revoke_liaison or reconnect the organizer account before mapping.');
        }
        $accountDigest=\Delnavazan\Platform\Core\Application\CanonicalAttendanceIdempotency::evidence($account);
        try{$participants=$identities->verifiedParticipantDigests('google_meet',array($accountDigest));}
        catch(\Throwable){$participants=array();\WP_CLI::error('Participant identity registry could not be read safely.');}
        if($participants!==array())\WP_CLI::error('That account is already verified as a Teacher or Student; never map a participant account as organizer liaison.');
        if(!empty($state['current_digests'])&&!in_array($accountDigest,$state['current_digests'],true)){
            \WP_CLI::error('Another organizer liaison is already verified for the current organizer connection. Revoke it with revoke_liaison before mapping a replacement.');
        }
        try{
            $result=(new \Delnavazan\Platform\Core\Application\CanonicalAttendanceIdentityService($identities))->record(array(
                'provider_code'=>'google_meet','participant_role'=>'liaison','participant_id'=>0,
                'provider_account_key'=>$account,'state'=>'verified',
                'provenance_reference'=>'operator-meet-liaison-verification:'.$evidence,
                'evidence_reference'=>(string)$binding['binding_reference'],
            ),'meet-liaison-map-'.hash('sha256',$account.'|'.$evidence.'|'.(string)$binding['binding_reference']));
        }catch(\Throwable $error){
            \WP_CLI::error($error->getMessage());
        }
        $mappingId=(int)($result['mapping_id']??0);
        $stored=$mappingId>0?$identities->mapping($mappingId):null;
        $expectedDigest=\Delnavazan\Platform\Core\Application\CanonicalAttendanceIdempotency::evidence((string)$binding['binding_reference']);
        if(!$stored
            ||(string)($stored->provider_code??'')!=='google_meet'
            ||(string)($stored->participant_role??'')!=='liaison'
            ||(int)($stored->participant_id??-1)!==0
            ||(string)($stored->state??'')!=='verified'
            ||($stored->revoked_at??null)!==null
            ||(int)($stored->recorded_by??0)<1
            ||!hash_equals($accountDigest,(string)($stored->provider_account_digest??''))
            ||!hash_equals($expectedDigest,(string)($stored->evidence_reference_digest??''))){
            \WP_CLI::error('Organizer liaison mapping did not persist the current verified connection binding. No approval or current authority was established.');
        }
        \WP_CLI::success('Mapped verified Meet organizer liaison mapping '.$mappingId.' bound to the current verified organizer connection.');
    }

    /**
     * Revoke one mistaken organizer/liaison mapping by exact mapping id with explicit audit evidence.
     *
     * Validates the mapping target inside the locked identity command: a Teacher, Student or
     * other-provider mapping id is refused with no write. The supplied evidence reference is
     * stored in the same transaction's command payload and platform audit event.
     *
     * ## OPTIONS
     * --mapping_id=<id>
     * --evidence_reference=<revocation-reference>
     */
    public function revoke_liaison(array $args,array $assoc):void{
        self::requireOperator();
        $mappingRaw=(string)($assoc['mapping_id']??'');
        $evidence=trim((string)($assoc['evidence_reference']??''));
        if(preg_match('/^[1-9][0-9]{0,17}$/D',$mappingRaw)!==1)\WP_CLI::error('--mapping_id must be a positive mapping id.');
        $mappingId=(int)$mappingRaw;
        if(strlen($evidence)<3||strlen($evidence)>240||preg_match('/[\x00-\x1f\x7f]/',$evidence)===1)\WP_CLI::error('--evidence_reference must be a 3 to 240 character revocation reference.');
        try{
            $result=(new \Delnavazan\Platform\Core\Application\CanonicalAttendanceIdentityService())->revokeLiaison(
                $mappingId,'google_meet',$evidence,'meet-liaison-revoke-'.$mappingId.'-'.hash('sha256',$evidence)
            );
        }catch(\Throwable $error){
            \WP_CLI::error($error->getMessage());
        }
        \WP_CLI::success('Revoked Meet mapping '.(int)$result['mapping_id'].'.');
    }

    /**
     * Read-only sanitized organizer-verification checkpoint for O-1 operator release.
     *
     * Prints counts and opaque mapping ids only: current organizer authority readiness, verified
     * current-authority liaisons, stale liaisons (old organizer identity), conflicting liaisons
     * (also bound as Teacher/Student), ambiguity, legacy rows pending retirement, liaison-unresolved
     * sessions and open liaison alerts. No account keys, display names, emails or credentials are
     * printed.
     */
    public function liaison_status(array $args,array $assoc):void{
        self::requireOperator();
        global $wpdb;
        $repository=new GoogleWorkspaceRepository();
        $identities=new CanonicalAttendanceRepository();
        $authority=new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetOrganizerAuthority($repository,$identities);
        try{
            $binding=$authority->currentBinding();
            $state=$authority->resolveAuthority();
            $legacyRows=$identities->activeLiaisonMappings('google_meet');
        }catch(\Throwable){
            \WP_CLI::error('Organizer liaison registry could not be read safely.');
        }
        $p=$wpdb->prefix.'dzn_';
        $wpdb->last_error='';
        $unresolved=$wpdb->get_var("SELECT COUNT(*) FROM {$p}meet_participant_sessions WHERE mapping_state='liaison_unresolved'");
        if($wpdb->last_error!==''||$unresolved===null)\WP_CLI::error('Liaison-unresolved session count could not be read.');
        $wpdb->last_error='';
        $alerts=$wpdb->get_var("SELECT COUNT(*) FROM {$p}meet_recording_alerts WHERE alert_code='attendance_liaison_unresolved' AND state='open'");
        if($wpdb->last_error!==''||$alerts===null)\WP_CLI::error('Open liaison alert count could not be read.');
        \WP_CLI::log('Organizer authority: '.(!empty($binding['ok'])?'ready':'unavailable'));
        $verificationState='unverified';
        if(empty($binding['ok']))$verificationState='unavailable';
        elseif(!empty($state['defer'])||!empty($state['ambiguous'])||!empty($state['conflict_digests']))$verificationState='blocked:'.(string)($state['reason']??'organizer_liaison_ambiguous');
        elseif(!empty($state['stale_digests']))$verificationState='blocked:organizer_binding_stale';
        elseif(!empty($state['liaison']))$verificationState='verified';
        \WP_CLI::log('Organizer verification state: '.$verificationState);
        \WP_CLI::log('Verified organizer liaisons: '.count($state['liaison']));
        \WP_CLI::log('Stale organizer liaisons: '.count($state['stale_digests']));
        \WP_CLI::log('Conflicting organizer liaisons: '.count($state['conflict_digests']));
        \WP_CLI::log('Organizer liaison ambiguity: '.(!empty($state['ambiguous'])?'yes':'no'));
        \WP_CLI::log('Legacy organizer liaisons pending retirement: '.count($legacyRows));
        if(!empty($state['current_mapping_ids']))\WP_CLI::log('Verified organizer liaison mapping IDs: '.implode(',',array_map('intval',(array)$state['current_mapping_ids'])));
        if(!empty($state['stale_mapping_ids']))\WP_CLI::log('Stale organizer liaison mapping IDs: '.implode(',',array_map('intval',(array)$state['stale_mapping_ids'])));
        \WP_CLI::log('Liaison-unresolved sessions: '.(int)$unresolved);
        \WP_CLI::log('Open liaison alerts: '.(int)$alerts);
    }

    /** Print the exact secret-free reconciliation report. */
    private static function printReport(array $report):void{
        \WP_CLI::log('Generated: '.$report['generated_at'].' · automatic discovery: '.$report['automatic_reconciliation']);
        \WP_CLI::log('Plan: '.$report['plan_id'].' · digest: '.$report['plan_digest'].' · total operation limit: '.(int)$report['limit']);
        foreach($report['counts'] as $key=>$count)\WP_CLI::log('  '.$key.': '.(int)$count);
        foreach(array('missing_lesson_classrooms','missing_booking_classrooms','stale_lesson_classrooms','stale_booking_classrooms','teacher_mismatch_classrooms','retryable_classrooms','unconfirmed_booking_projections') as $section){
            if(empty($report[$section]))continue;
            \WP_CLI::log('['.$section.']');
            foreach($report[$section] as $row)self::printRow($row,true);
        }
        if(!empty($report['interventions'])){
            \WP_CLI::log('[administrator_interventions — never auto-executed]');
            foreach($report['interventions'] as $row)self::printRow($row,true);
        }
    }

    private static function printActions(array $actions,bool $dryRun):void{
        foreach($actions as $action)self::printRow($action,$dryRun);
    }

    private static function printRow(array $row,bool $dryRun):void{
        $context=is_array($row['context']??null)?$row['context']:array();
        $row=array_merge($context,$row);
        $parts=array();
        foreach(array('key','lesson_id','lesson_uid','schedule_version_id','confirmation_id','confirmation_uid','classroom_id','teacher_id','starts_at_utc','current_starts_at_utc','imminent_24h','classroom_state','cohost_state','current_state','expected_state','mode','operation','state','failure_reason_code','reason_code','result_state') as $field){
            if(array_key_exists($field,$row)&&$row[$field]!==null&&$row[$field]!=='')$parts[]=$field.'='.$row[$field];
        }
        \WP_CLI::log(($dryRun?'[dry-run] ':'').implode(' · ',$parts));
    }

    /** Print legacy Teacher grants without revoking them. */
    public function legacy_grants():void{
        self::requireOperator();
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $rows=$wpdb->get_results("SELECT c.id,c.teacher_id,c.connection_state,c.connected_at,t.email FROM {$p}integration_connections c INNER JOIN {$p}teachers t ON t.id=c.teacher_id WHERE c.provider_code='google_calendar' ORDER BY c.id");
        if(!$rows){\WP_CLI::log('No legacy Teacher Google grants recorded.');return;}
        foreach($rows as $row)\WP_CLI::log('connection '.(int)$row->id.' · teacher '.(int)$row->teacher_id.' · '.$row->email.' · '.$row->connection_state);
        \WP_CLI::warning('These grants are preserved. Revoke only after every event created under them has been migrated and confirmed.');
    }

    /**
     * Emergency full organizer rollback: disconnect locally, preserve every row and recording.
     *
     * Do not use this for one failed reconciliation batch. Pause automatic recovery with
     * `wp option update dzn_meet_auto_reconcile 0` first.
     */
    public function rollback():void{
        self::requireOperator();
        (new GoogleWorkspaceOAuthService())->disconnect(false);
        \WP_CLI::success('Organizer disconnected locally. Central rows, legacy grants and recordings were preserved. Theme/portal code must be redeployed to the archived LiveKit tag only after an explicit change window.');
    }
}
