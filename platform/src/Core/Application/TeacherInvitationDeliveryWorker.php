<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\PrincipalInvitationRepository;
use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Integrations\SmsIrAdapter;
use Delnavazan\Platform\Integrations\Notifications\DelnavazanEmailRenderer;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer;
use Delnavazan\Platform\Integrations\Notifications\TeacherInvitationPresentation;

/**
 * Bounded legacy invitation-delivery worker. Invitation delivery deliberately remains outside
 * NotificationService: the one-time secret is created only at this transport boundary.
 *
 * The email leg is primary and terminal for the invitation outbox and is the only leg that carries the
 * one-time code or the claim URL. The separate SMS leg is notification-only and never contains a secret.
 */
final class TeacherInvitationDeliveryWorker {
    public const HOOK='dzn_teacher_invitation_delivery_dispatch';
    public const SMS_EVENT='teacher.onboarding_invitation.teacher';

    public static function register():void{
        add_filter('cron_schedules',array(__CLASS__,'schedules'));
        add_action(self::HOOK,array(__CLASS__,'run'));
        if(!wp_next_scheduled(self::HOOK))wp_schedule_event(time()+60,'five_minutes',self::HOOK);
    }
    public static function schedules(array $schedules):array{
        $schedules['five_minutes']??=array('interval'=>300,'display'=>'Every five minutes');
        return $schedules;
    }
    public static function run():void{
        $environment=wp_get_environment_type();
        if(!in_array($environment,array('staging','production'),true))return;
        $rows=(new PrincipalInvitationRepository())->pendingDeliveryRows(10);
        foreach($rows as $row)self::deliver((int)$row->generation_id);
    }
    /** Explicitly dispatch a just-issued invitation where the live transport is allowed.
     * Returns an honest state: mail acceptance is not recipient delivery. */
    public static function dispatchNow(int $generationId):string{
        if(!in_array(wp_get_environment_type(),array('staging','production'),true))return 'queued';
        return self::deliver($generationId);
    }
    private static function deliver(int $generationId,?string $claimUrlOverride=null):string{
        $repository=new PrincipalInvitationRepository();
        if(!apply_filters('dzn_teacher_invitation_email_transport_configured',false)){
            return self::failPendingBeforePreparation($repository,$generationId,'email_transport_not_configured');
        }
        $service=new PrincipalInvitationService();
        try { $claimUrl=$claimUrlOverride??NotificationActionLinkPolicy::currentTeacherInvitation(); }
        catch (\Throwable) { return self::failPendingBeforePreparation($repository,$generationId,'notification_action_link_unavailable'); }
        try{$payload=$service->prepareDelivery($generationId);}
        catch(\Throwable $e){
            // Preparation is atomic and fail-closed. A dispatcher that did not prepare
            // the generation must only close a still-pending row; an already-prepared
            // or terminal row owned by another dispatcher is a no-op, never a transport
            // failure. No transport context is logged because it can be sensitive.
            return self::failPendingBeforePreparation($repository,$generationId,'delivery_preparation_failed');
        }
        $sent=false;$transportThrew=false;
        try{
            $copy=TeacherInvitationPresentation::values();
            $subject=TeacherInvitationPresentation::render($copy['subject'],$claimUrl,(string)$payload['secret']);
            $message=TeacherInvitationPresentation::render($copy['body'],$claimUrl,(string)$payload['secret']);
            $sent=DelnavazanEmailRenderer::send((string)$payload['recipient'],$subject,$message,array(
                'locale'=>'fa-IR',
                'audience'=>'teacher',
                'cta'=>array('label'=>'باز کردن صفحهٔ دعوت','url'=>$claimUrl),
                'footer_note'=>'این دعوت‌نامه فقط برای شما صادر شده است. کد یک‌بارمصرف را با دیگران به اشتراک نگذارید.',
            ));
            unset($message);
        }catch(\Throwable $e){$transportThrew=true;}
        // Provider handoff is complete. Persist the known result with bounded lock-contention
        // retries and never resend the one-time secret when only persistence failed.
        $outcome=$sent?array('status'=>'delivered','reason'=>null):array('status'=>'failed','reason'=>$transportThrew?'mail_transport_exception':'mail_transport_rejected');
        $recorded=self::recordKnownDeliveryOutcome($repository,$generationId,$outcome);
        if($recorded==='recorded')self::attemptSms((int)$payload['teacher_id'],(int)$payload['invitation_id'],$generationId,$repository);
        unset($payload['secret']);
        if(!$sent)return 'failed';
        return $recorded==='recorded'?'accepted_by_transport':'accepted_by_transport_outcome_unrecorded';
    }
    private static function failPendingBeforePreparation(PrincipalInvitationRepository $repository,int $generationId,string $reason):string{
        try{return $repository->failPendingDelivery($generationId,$reason)?'failed':'not_prepared';}catch(\Throwable $error){return 'dispatch_state_unverified';}
    }
    private static function recordKnownDeliveryOutcome(PrincipalInvitationRepository $repository,int $generationId,array $outcome):string{
        for($attempt=0;$attempt<2;$attempt++){
            try{
                $repository->finishPreparedDelivery($generationId,(string)$outcome['status'],$outcome['reason']);
                return 'recorded';
            }catch(\Throwable $error){
                if($attempt===0)usleep(250000);
            }
        }
        return 'unrecorded';
    }

    private static function smsSkipReason(?string $phone,?string $countryCode,bool $smsIrConfigured):?string{
        $phone=trim((string)$phone);
        if($phone==='')return 'no_phone';
        $countryCode=strtoupper(trim((string)$countryCode));
        try{$e164=PhoneNumberNormalizer::toE164($phone,$countryCode);}catch(\Throwable){return 'invalid_number';}
        if(!preg_match('/^\+[1-9][0-9]{7,14}$/',$e164))return 'invalid_number';
        if(!str_starts_with($e164,'+98')&&$countryCode!=='IR')return 'non_iranian';
        if(!$smsIrConfigured)return 'sms_ir_not_configured';
        return null;
    }

    private static function smsBody():string{
        try{
            $copy=NotificationCatalogue::exactCopy(self::SMS_EVENT,'sms',NotificationCatalogue::PRIMARY_LOCALE);
            return trim((string)($copy['body']??''));
        }catch(\Throwable){return '';}
    }

    private static function attemptSms(int $teacherId,int $invitationId,int $generationId,PrincipalInvitationRepository $repository):void{
        try{
            $settings=new IntegrationSettingsService();
            $configured=$settings->verified('sms_ir');
            $contact=$repository->teacherContactForId($teacherId);
            $phone=trim((string)($contact->phone??''));
            $country=trim((string)($contact->country_code??''));
            $skip=self::smsSkipReason($phone,$country,$configured);
            if($skip!==null){
                $repository->recordSmsDelivery($invitationId,$generationId,'skipped',$skip);
                return;
            }
            $body=self::smsBody();
            if($body===''){
                $repository->recordSmsDelivery($invitationId,$generationId,'skipped','notification_copy_missing');
                return;
            }
            $to=PhoneNumberNormalizer::toE164($phone,$country);
            $result=(new SmsIrAdapter($settings))->sendBookingNotification(
                $to,
                $generationId,
                '',
                self::SMS_EVENT,
                array('name'=>(string)($contact->teacher_name??''))
            );
            if(!empty($result['acknowledged'])){
                $repository->recordSmsDelivery($invitationId,$generationId,'accepted');
            }elseif(!empty($result['permanent_failure'])){
                $repository->recordSmsDelivery($invitationId,$generationId,'refused',(string)$result['permanent_failure']);
            }elseif((string)($result['reason']??'')==='sms_ir_not_configured'){
                $repository->recordSmsDelivery($invitationId,$generationId,'skipped','sms_ir_not_configured');
            }else{
                $repository->recordSmsDelivery($invitationId,$generationId,'failed',(string)($result['reason']??'sms_send_failed'));
            }
        }catch(\Throwable){
            try{$repository->recordSmsDelivery($invitationId,$generationId,'failed','sms_transport_exception');}catch(\Throwable){}
        }
    }
}
