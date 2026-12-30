<?php
namespace Delnavazan\Platform\Integrations;

require_once dirname(__DIR__).'/Core/Application/NotificationHandoffAmbiguity.php';

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Core\Application\NotificationHandoffAmbiguity;
use Delnavazan\Platform\Core\Application\NotificationSuppressionGuard;
use Delnavazan\Platform\Core\Application\PortalNotificationRecorder;
use Delnavazan\Platform\Core\Application\SmsProviderRoutingPolicy;
use Delnavazan\Platform\Integrations\Notifications\NotificationChannelPolicy;
use Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer;
use Delnavazan\Platform\Core\Infrastructure\Repository\BookingAllocationRepository;
use Delnavazan\Platform\Integrations\Notifications\DelnavazanEmailRenderer;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationCopyResolver;
use Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary;

/** An offer survives mail failure; a unique obligation retries transport refusal. */
final class BookingAllocationNotificationWorker {
    public const HOOK='dzn_booking_allocation_notification_dispatch';
    public static function register():void{add_action(self::HOOK,array(__CLASS__,'run'));add_action('init',array(__CLASS__,'ensureScheduled'));}
    public static function ensureScheduled():void{if(!wp_next_scheduled(self::HOOK))wp_schedule_event(time()+90,'dzn_two_minutes',self::HOOK);}
    public static function run():void{$repo=new BookingAllocationRepository();foreach($repo->dueNotifications(gmdate('Y-m-d H:i:s')) as $id)try{self::dispatch((int)$id,$repo);}catch(\Throwable $error){do_action('dzn_booking_allocation_notification_failed',(int)$id,get_class($error));}}
    public static function dispatch(int $id,?BookingAllocationRepository $repo=null):void{
        $repo??=new BookingAllocationRepository();$now=gmdate('Y-m-d H:i:s');
        if(class_exists('\Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCutoverService')
            &&\Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCutoverService::legacyGuard('booking.new.teacher')){
            // The rule engine owns this event. Retire the legacy row the same way the
            // not-active path does, so it can never be retried by a legacy process.
            $repo->begin();
            try{
                $row=$repo->notification($id,true);
                if($row&&in_array($row->state,array('queued','retryable','sending'),true)){
                    $repo->updateNotification($id,(string)$row->state,array('state'=>'cancelled','next_attempt_at'=>null,'last_error_code'=>'engine_cutover','updated_at'=>$now));
                }
                $repo->commit();
            }catch(\Throwable $error){$repo->rollback();}
            return;
        }
        $repo->begin();
        try{
            $row=$repo->notification($id,true);
            if(!$row||!in_array($row->state,array('queued','retryable','sending'),true)){$repo->commit();return;}
            $active=$row->offer_state==='pending'&&(int)$row->active_slot===1&&(string)$row->deadline_at>$now&&$row->lifecycle_status==='submitted'&&$row->resolution_state==='unresolved'&&$row->privacy_erased_at===null;
            if(!$active){$repo->updateNotification($id,(string)$row->state,array('state'=>'cancelled','next_attempt_at'=>null,'updated_at'=>$now));$repo->commit();return;}
            // A legacy allocation retry has no per-channel proof that email was unaccepted;
            // allow retry only with the explicit new pre-send/confirmed marker.
            if((string)$row->state==='retryable'){
                $lastCode=(string)($row->last_error_code??'');
                if(!NotificationHandoffAmbiguity::hasPositiveRetryEvidence($lastCode)){
                    $blocked=NotificationHandoffAmbiguity::isCode($lastCode)?$lastCode:NotificationHandoffAmbiguity::combine('handoff_outcome_unknown',$lastCode);
                    $repo->updateNotification($id,'retryable',array('state'=>'failed','last_error_code'=>$blocked,'next_attempt_at'=>null,'lease_expires_at'=>null,'updated_at'=>$now));
                    $repo->commit();return;
                }
            }
            if($row->state==='sending'){
                // A previous process may have handed mail to the provider. Never
                // blindly resend an outcome-unknown message.
                $repo->updateNotification($id,'sending',array('state'=>'failed','last_error_code'=>'handoff_unknown','next_attempt_at'=>null,'updated_at'=>$now));$repo->commit();return;
            }
            $repo->updateNotification($id,(string)$row->state,array('state'=>'sending','attempt_count'=>(int)$row->attempt_count+1,'next_attempt_at'=>null,'lease_expires_at'=>gmdate('Y-m-d H:i:s',time()+600),'updated_at'=>$now));
            $repo->commit();
        }catch(\Throwable $error){$repo->rollback();throw $error;}
        $portal=home_url('/teacher-portal/');$zone=(string)($row->teacher_timezone?:'UTC');
        try{$when=(new \DateTimeImmutable((string)$row->starts_at_utc,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i').' '.$zone;}
        catch(\Throwable){$when=(string)$row->starts_at_utc.' UTC';}
        try{$deadlineLocal=(new \DateTimeImmutable((string)$row->deadline_at,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i').' '.$zone;}
        catch(\Throwable){$deadlineLocal=(string)$row->deadline_at.' UTC';}
        // The offer's real window is the distance between its honest offered_at and
        // its (possibly extended) deadline. Never promise a fixed 24 hours.
        $windowHours=0;
        $offeredAt=trim((string)($row->offered_at??''));
        if($offeredAt!==''){$windowHours=(int)round((strtotime((string)$row->deadline_at.' UTC')-strtotime($offeredAt.' UTC'))/3600);}
        $windowHours=max(1,$windowHours);
        $digits=static fn(string $value):string=>strtr($value,array('0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹'));
        $responseWindow=$digits((string)$windowHours).' ساعت';
        $variables=array('teacher'=>(string)$row->teacher_name,'course'=>(string)$row->course_name,'student'=>(string)$row->full_name,'when'=>$when,'teacher_portal_url'=>$portal,'response_window'=>$responseWindow,'response_deadline'=>$deadlineLocal);
        PortalNotificationRecorder::teacher((int)$row->teacher_id,'booking.new.teacher','booking_offer',(int)$row->offer_id,$variables,$portal);
        $user=$row->wordpress_user_id?get_userdata((int)$row->wordpress_user_id):null;
        $accepted=false;
        $emailUnknown=false;
        $suppressed=false;
        $emailAttempted=false;
        if($user&&is_email((string)$user->user_email)){
            $fallback=array('subject'=>'دلنوازان · درخواست تازهٔ کلاس آشنایی','body'=>"درود {$row->teacher_name}،\n\nدرخواست تازه‌ای برای کلاس «{$row->course_name}» با هنرجو {$row->full_name} در {$when} ثبت شد.\nمهلت پاسخ {$responseWindow} است (تا {$deadlineLocal}). اگر در این بازه پاسخی ثبت نشود، درخواست به مدرس در دسترس بعدی ارجاع می‌شود.\n\n{$portal}\n\nدلنوازان");
            $copy=NotificationCopyResolver::email('booking.new.teacher',NotificationCatalogue::PRIMARY_LOCALE,$variables,$fallback);
            if(!str_contains((string)$copy['body'],'مهلت پاسخ')){
                $deadline="\n\n".'لطفاً حداکثر تا '.$variables['response_window'].' ('.$variables['response_deadline'].') پاسخ دهید. اگر در این بازه پاسخی ثبت نشود، درخواست به مدرس در دسترس بعدی ارجاع می‌شود.';
                $copy['body']=rtrim((string)$copy['body']).$deadline;
                if(isset($copy['button_parts']))$copy['button_parts'][]=$deadline;
            }
            $host=strtolower((string)wp_parse_url(home_url('/'),PHP_URL_HOST));
            if(!preg_match('/^[a-z0-9.-]+$/D',$host))$host='delnavazan.invalid';
            $headers=array('Message-ID: <booking-offer-'.(int)$row->offer_id.'@'.$host.'>','X-Delnavazan-Offer-ID: '.(int)$row->offer_id);
            if(!(new NotificationTemplateLibrary())->eventChannelEnabled('booking.new.teacher','email')){$suppressed=true;}
            else{$emailAttempted=true;try{$accepted=DelnavazanEmailRenderer::send((string)$user->user_email,$copy['subject'],$copy['body'],array('locale'=>NotificationCatalogue::PRIMARY_LOCALE,'audience'=>'teacher','button_parts'=>$copy['button_parts']??null,'cta'=>array('url'=>$portal,'label'=>'پرتال مدرس')),$headers);if(!$accepted){$accepted=false;$emailUnknown=true;}}
            catch(\Throwable){$accepted=false;$emailUnknown=true;}}
        }
        $sms=self::sms($row,$variables);
        $repo->begin();
        try{
            $locked=$repo->notification($id,true);
            if(!$locked||$locked->state!=='sending')throw new \RuntimeException('Offer notification lease changed');
            $now=gmdate('Y-m-d H:i:s');$attempt=(int)$locked->attempt_count;
            $smsAccepted=(string)($sms['state']??'')==='accepted';
            $smsUnknown=(string)($sms['state']??'')==='unknown';
            $smsParameterValidation=(string)($sms['state']??'')==='failed'&&str_contains((string)($sms['diagnostic']??''),'parameter_validation');
            if($accepted||$smsAccepted){
                // One accepted transport is a hand-off. The email switch is channel authority for
                // email only, so a suppressed or refused email must never cancel an accepted SMS,
                // and the accepted leg must not be retried for the other transport's failure.
                $state='handed_off';$error=null;
                if($emailUnknown){$error='email_outcome_unknown';}
                elseif($accepted){
                    // Only a genuine SMS failure stays visible; a channel that is simply not
                    // allowed or has no usable number is not a delivery error.
                    $error=in_array((string)($sms['state']??''),array('failed','unknown','retryable'),true)?($sms['diagnostic']??null):null;
                }elseif($emailAttempted){$error='send_refused';}
                if($error===null||$error==='')$error=NotificationHandoffAmbiguity::POSITIVE_HANDOFF_CODE;
                $data=array('state'=>$state,'handed_off_at'=>$now,'last_error_code'=>$error,'next_attempt_at'=>null);
            }elseif($smsParameterValidation){
                $error=($sms['diagnostic']??null)?:'sms_parameter_validation';
                if($emailUnknown)$error=NotificationHandoffAmbiguity::combine('email_outcome_unknown',$error);
                $data=array('state'=>'failed','last_error_code'=>$error,'next_attempt_at'=>null);
            }elseif($emailUnknown||$smsUnknown){
                // An ambiguous hand-off outcome cannot be proven unaccepted and neither email nor
                // SMS.ir has an exact-request provider idempotency guarantee, so never queue a retry.
                $error=$emailUnknown?'email_outcome_unknown':(($sms['diagnostic']??null)?:'sms_outcome_unknown');
                $data=array('state'=>'failed','last_error_code'=>$error,'next_attempt_at'=>null);
            }
            elseif($suppressed){$data=array('state'=>'cancelled','last_error_code'=>'email_disabled_by_administrator','next_attempt_at'=>null);}
            elseif((string)($sms['state']??'')==='retryable'){$data=array('state'=>'failed','last_error_code'=>NotificationHandoffAmbiguity::combine('sms_outcome_unknown',(string)($sms['diagnostic']??'')),'next_attempt_at'=>null);}
            elseif($attempt>=3){$data=array('state'=>'failed','last_error_code'=>($sms['diagnostic']??null)?:'send_refused','next_attempt_at'=>null);}
            else{$data=array('state'=>'retryable','last_error_code'=>NotificationHandoffAmbiguity::combine(NotificationHandoffAmbiguity::PRE_SEND_RETRY_CODE,(string)($sms['diagnostic']??'')),'next_attempt_at'=>gmdate('Y-m-d H:i:s',time()+300));}
            $repo->updateNotification($id,'sending',$data+array('lease_expires_at'=>null,'updated_at'=>$now));$repo->commit();
        }catch(\Throwable $error){$repo->rollback();throw $error;}
    }

    /** Teacher SMS.ir leg for a new intro request; fail-soft, independent of email and returns its own outcome. */
    private static function sms(object $row,array $variables):array{
        if(!class_exists(NotificationChannelPolicy::class))return array('state'=>'skipped','diagnostic'=>'sms_runtime_unavailable');
        if(!NotificationChannelPolicy::allows('booking.new.teacher','sms'))return array('state'=>'skipped','diagnostic'=>'sms_channel_disabled');
        $phone=trim((string)($row->teacher_phone??''));
        if($phone==='')return array('state'=>'skipped','diagnostic'=>'sms_contact_unusable');
        $e164=PhoneNumberNormalizer::toE164($phone,(string)($row->teacher_country_code??'IR'));
        if($e164==='')return array('state'=>'skipped','diagnostic'=>'sms_contact_unusable');
        if((new NotificationSuppressionGuard())->suppressed('teacher',(int)$row->teacher_id,'booking.new.teacher'))return array('state'=>'suppressed','diagnostic'=>'sms_suppressed');
        $provider=SmsProviderRoutingPolicy::select($e164);
        if($provider==='off')return array('state'=>'skipped','diagnostic'=>'sms_provider_disabled');
        $settings=new IntegrationSettingsService();
        try{
            if(!$settings->verified('sms_ir'))return array('state'=>'skipped','diagnostic'=>'sms_provider_unverified');
            $result=(new SmsIrAdapter($settings))->sendBookingNotification($e164,(int)$row->id,'','booking.new.teacher',$variables);
            if(!empty($result['acknowledged']))return array('state'=>'accepted','diagnostic'=>null);
            if(!empty($result['ambiguous']))return array('state'=>'unknown','diagnostic'=>'sms_outcome_unknown');
            $reason=trim((string)($result['permanent_failure']??''));
            if($reason==='')$reason=trim((string)($result['code']??''));
            if($reason!==''){
                $reason=preg_replace('/[^a-z0-9_]+/','_',strtolower($reason))??'failed';
                return array('state'=>'failed','diagnostic'=>substr('sms_'.trim($reason,'_'),0,64));
            }
            return array('state'=>'retryable','diagnostic'=>'sms_retryable');
        }catch(\Throwable $error){
            try{do_action('dzn_booking_allocation_sms_failed',(int)$row->id,get_class($error));}catch(\Throwable){}
            return array('state'=>'unknown','diagnostic'=>'sms_outcome_unknown');
        }
    }
}
