<?php
namespace Delnavazan\Platform\Integrations;

require_once dirname(__DIR__).'/Core/Application/NotificationHandoffAmbiguity.php';

use Delnavazan\Platform\Core\Application\BookingNotificationRecipient;
use Delnavazan\Platform\Core\Application\NotificationHandoffAmbiguity;
use Delnavazan\Platform\Core\Application\BookingNotificationRelevance;
use Delnavazan\Platform\Core\Support\BrandIdentity;
use Delnavazan\Platform\Core\Support\CalendarPreference;

require_once __DIR__ . '/PostIntroSurveyWorker.php';
use Delnavazan\Platform\Core\Application\CanonicalContinuationRule;
use Delnavazan\Platform\Core\Application\PortalNotificationRecorder;
use Delnavazan\Platform\Integrations\Notifications\DelnavazanEmailRenderer;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationCopyResolver;
use Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary;
use Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository;

/** Durable, leased, at-least-once mail hand-off for confirmed, rescheduled or cancelled introductory requests. */
final class BookingStudentNotificationWorker {
    public const HOOK='dzn_booking_student_notification_dispatch';
    private const MAX_ATTEMPTS=3;
    private const LEASE_SECONDS=600;

    /** The catalogue event key a durable row maps to, or null for retired kinds (callers handle those first). */
    public static function eventKeyFor(object $row):string{
        $kind=(string)$row->notification_kind;
        $eventKey='booking.'.$kind.'.student';
        if($kind==='requested_teacher')$eventKey='booking.new.teacher';
        if($kind==='cancelled_teacher')$eventKey='booking.cancelled.teacher';
        if($kind==='rescheduled')$eventKey='booking.rescheduled.student';
        if($kind==='intro_reminder')$eventKey='booking.intro_reminder.student';
        if($kind==='post_intro_invitation'||$kind==='post_intro_reminder')$eventKey='post_intro.invitation.student';
        if($kind===PostIntroSurveyWorker::NOTIFICATION_KIND)$eventKey=PostIntroSurveyWorker::EVENT_KEY;
        if($kind==='term_payment_teacher')$eventKey='post_intro.term_payment.teacher';
        return $eventKey;
    }
    public static function register():void{add_action(self::HOOK,array(__CLASS__,'run'));add_action('init',array(__CLASS__,'ensureScheduled'));}
    public static function ensureScheduled():void{if(!wp_next_scheduled(self::HOOK))wp_schedule_event(time()+90,'dzn_two_minutes',self::HOOK);}
    public static function run():void{$repository=new BookingTeacherResponseRepository();foreach($repository->queuedNotifications(10)as $row){try{self::dispatch((int)$row->id,$repository);}catch(\Throwable $error){do_action('dzn_booking_student_notification_failed',(int)$row->id,get_class($error));}}}

    public static function dispatch(int $notificationId,?BookingTeacherResponseRepository $repository=null):array{
        $repository??=new BookingTeacherResponseRepository();$repository->begin();
        try{
            $row=$repository->notificationPayload($notificationId,true);if(!$row)throw new \InvalidArgumentException('Booking notification is not dispatchable');$now=gmdate('Y-m-d H:i:s');$state=(string)$row->state;
            // Retired intro notices may still have rows queued from before the change. They are
            // closed without transport rather than falling through to an unrelated template.
            if(in_array((string)$row->notification_kind,array('requested_student','payment_lapsed','payment_lapsed_teacher','payment_conflict','terminal','hold_teacher','rescheduled_teacher','cancelled','declined','post_intro_activated'),true)){
                $repository->updateNotification($notificationId,$state,array('state'=>'cancelled','next_attempt_at'=>null,'lease_token_digest'=>null,'lease_expires_at'=>null,'last_error_code'=>'event_retired','updated_at'=>$now));
                $repository->commit();
                return array('notification_id'=>$notificationId,'state'=>'cancelled','recipient_delivery_confirmed'=>false);
            }
            $stale=$state==='sending'&&$row->lease_expires_at!==null&&strtotime((string)$row->lease_expires_at.' UTC')<=time();
            $due=in_array($state,array('queued','retryable'),true)&&($row->next_attempt_at===null||strtotime((string)$row->next_attempt_at.' UTC')<=time());
            if(!$due&&!$stale)throw new \InvalidArgumentException('Booking notification is not dispatchable');
            if((string)$row->notification_kind===PostIntroSurveyWorker::NOTIFICATION_KIND&&!PostIntroSurveyWorker::eligibleForDispatch($row)){
                $repository->updateNotification($notificationId,$state,array('state'=>'cancelled','next_attempt_at'=>null,'lease_token_digest'=>null,'lease_expires_at'=>null,'last_error_code'=>'survey_not_eligible','updated_at'=>$now),$stale?(string)$row->lease_token_digest:null);
                $repository->commit();
                return array('notification_id'=>$notificationId,'state'=>'cancelled','recipient_delivery_confirmed'=>false);
            }
            if(!BookingNotificationRelevance::isStillRelevant($row)){
                $repository->updateNotification($notificationId,$state,array('state'=>'failed','next_attempt_at'=>null,'lease_token_digest'=>null,'lease_expires_at'=>null,'last_error_code'=>'invitation_stale','updated_at'=>$now));
                $repository->commit();
                return array('notification_id'=>$notificationId,'state'=>'failed','recipient_delivery_confirmed'=>false);
            }
            // Cutover: when the configurable rule engine owns this event the legacy producer stands
            // down without consuming the lease, so a later rollback can resume the same durable row.
            if(class_exists('Delnavazan\\Platform\\Integrations\\Notifications\\Rules\\NotificationRuleCutoverService')
                && \Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCutoverService::legacyGuard(self::eventKeyFor($row))){
                $repository->updateNotification($notificationId,$state,array('state'=>'cancelled','next_attempt_at'=>null,'lease_token_digest'=>null,'lease_expires_at'=>null,'last_error_code'=>'engine_cutover','updated_at'=>$now));
                $repository->commit();
                return array('notification_id'=>$notificationId,'state'=>'cancelled','recipient_delivery_confirmed'=>false);
            }
            // A previously attempted Student retry is safe only with explicit positive evidence:
            // a new pre-send-only retry marker or the governed operator SMS-114 requeue marker.
            // Legacy rows without per-channel history are preserved for ambiguity review instead
            // of replaying an email whose prior outcome was never recorded.
            if(!$stale&&$state==='retryable'){
                $lastCode=(string)($row->last_error_code??'');
                if(!NotificationHandoffAmbiguity::hasPositiveRetryEvidence($lastCode)){
                    $blocked=NotificationHandoffAmbiguity::isCode($lastCode)?$lastCode:NotificationHandoffAmbiguity::combine('handoff_outcome_unknown',$lastCode);
                    $repository->updateNotification($notificationId,'retryable',array('state'=>'failed','next_attempt_at'=>null,'lease_token_digest'=>null,'lease_expires_at'=>null,'last_error_code'=>$blocked,'updated_at'=>$now));
                    $repository->commit();return array('notification_id'=>$notificationId,'state'=>'failed','recipient_delivery_confirmed'=>false);
                }
            }
            // An expired sending lease proves only that the worker stopped before recording the
            // result. The provider may already have accepted the email or mobile hand-off, and
            // neither channel offers a verified exact-request provider idempotency guarantee.
            // Block the row for explicit review before contact validation can overwrite the
            // unknown outcome (resilience §5).
            if($stale){$staleError=NotificationHandoffAmbiguity::combine('handoff_outcome_unknown',(string)($row->last_error_code??''));$repository->updateNotification($notificationId,'sending',array('state'=>'failed','next_attempt_at'=>null,'lease_token_digest'=>null,'lease_expires_at'=>null,'last_error_code'=>$staleError,'updated_at'=>$now),(string)$row->lease_token_digest);$repository->commit();return array('notification_id'=>$notificationId,'state'=>'failed','recipient_delivery_confirmed'=>false);}
            $smsOnly=(string)$row->notification_kind==='term_payment_teacher';
            if(!$smsOnly&&!is_email(self::recipientEmail($row))){$contactError=NotificationHandoffAmbiguity::combine(NotificationHandoffAmbiguity::PRE_SEND_RETRY_CODE,'contact_unusable');$repository->updateNotification($notificationId,$state,array('state'=>'failed','attempt_count'=>(int)$row->attempt_count+1,'next_attempt_at'=>null,'lease_token_digest'=>null,'lease_expires_at'=>null,'last_error_code'=>$contactError,'updated_at'=>$now));$repository->commit();return array('notification_id'=>$notificationId,'state'=>'failed','recipient_delivery_confirmed'=>false);}
            $lease=bin2hex(random_bytes(32));$leaseDigest=hash('sha256',$lease);$attempt=(int)$row->attempt_count+1;
            $repository->updateNotification($notificationId,$state,array('state'=>'sending','attempt_count'=>$attempt,'next_attempt_at'=>null,'lease_token_digest'=>$leaseDigest,'lease_expires_at'=>gmdate('Y-m-d H:i:s',time()+self::LEASE_SECONDS),'last_error_code'=>null,'updated_at'=>$now));$repository->commit();
        }catch(\Throwable $error){$repository->rollback();throw $error;}
        $mobile=array('state'=>'skipped','reason'=>'not_attempted');
        $emailSuppressed=false;
        $emailUnknown=false;
        $accepted=false;
        try{
            [$subject,$body,$variables]=self::message($row);
            $eventKey=self::eventKeyFor($row);
            if(!$smsOnly){
                $copy=array('subject'=>$subject,'body'=>$body);
                if(class_exists(NotificationCopyResolver::class)){
                    $copy=NotificationCopyResolver::email($eventKey,NotificationCatalogue::PRIMARY_LOCALE,$variables,$copy);
                }
                if($eventKey==='booking.new.teacher'&&!str_contains((string)$copy['body'],'مهلت پاسخ')){
                    $deadline="\n\n".'لطفاً حداکثر تا '.$variables['response_window'].' ('.$variables['response_deadline'].') پاسخ دهید. اگر در این بازه پاسخی ثبت نشود، درخواست به مدرس در دسترس بعدی ارجاع می‌شود.';
                    $copy['body']=rtrim((string)$copy['body']).$deadline;
                    if (isset($copy['button_parts'])) $copy['button_parts'][]=$deadline;
                }
                // The portal is an independent first-party notice.  A missing or invalid editable
                // email template must not hide the operational booking alert from the Teacher.
                self::recordInbox($row,$eventKey,$variables);
                // The admin switch is an event/channel authority, not presentation state. Portal and
                // mobile delivery remain independent, but a disabled email must never reach wp_mail.
                if(!(new NotificationTemplateLibrary())->eventChannelEnabled($eventKey,'email')){
                    $emailSuppressed=true;
                }else{
                    $audience=str_ends_with((string)$eventKey,'.teacher')?'teacher':'student';
                    try{
                        $accepted=class_exists(DelnavazanEmailRenderer::class)
                            ?DelnavazanEmailRenderer::send(self::recipientEmail($row),$copy['subject'],$copy['body'],array('locale'=>NotificationCatalogue::PRIMARY_LOCALE,'audience'=>$audience,'button_parts'=>$copy['button_parts']??null,'cta'=>array('url'=>(string)($copy['cta_url']??''),'label'=>self::portalLabel($row))),self::headers($row))
                            :wp_mail(self::recipientEmail($row),$copy['subject'],$copy['body'],self::headers($row));
                        if(!$accepted){$accepted=false;$emailUnknown=true;}
                    }catch(\Throwable){$accepted=false;$emailUnknown=true;}
                }
            }
            // The sms-only term-payment notice has no email or portal leg; every other row keeps
            // the existing email plus mobile hand-off.
            $mobile=self::mobile($row,$eventKey,$variables);
        }catch(\Throwable){
            // A later failure must never erase a known email acceptance. If the exception happened
            // before the mobile leg, keep the delivery non-retryable and visible for review.
            if(!$accepted)$emailUnknown=!$smsOnly;
            $mobile=array('state'=>'unknown','reason'=>'provider_outcome_unknown');
        }
        $repository->begin();
        try{
            $locked=$repository->notificationPayload($notificationId,true);if(!$locked||(string)$locked->state!=='sending'||!hash_equals($leaseDigest,(string)$locked->lease_token_digest))throw new \RuntimeException('Booking notification lease changed concurrently');$now=gmdate('Y-m-d H:i:s');
            $clear=array('lease_token_digest'=>null,'lease_expires_at'=>null,'updated_at'=>$now);
            // Email/portal hand-off remains independent from mobile delivery, but a mobile refusal must
            // stay visible on the durable queue row. Previously the worker discarded this result and
            // an email success made an unmapped WhatsApp event indistinguishable from a fully-routed
            // notification.
            $mobileDiagnostic=self::mobileDiagnostic($mobile);
            // The email switch is authority for the email channel only. An accepted mobile
            // hand-off is a transport acceptance in its own right, so it must never be recorded
            // as cancelled because email is disabled, and it must not be retried because email
            // was refused.
            $mobileAccepted=(string)($mobile['state']??'')==='accepted';
            $mobileUnknown=(string)($mobile['state']??'')==='unknown';
            $mobileParameterValidation=(string)($mobile['state']??'')==='failed'&&(
                str_contains((string)$mobileDiagnostic,'parameter_validation')
                || array_filter((array)($mobile['channels']??array()),static fn($channel):bool=>is_array($channel)&&(int)($channel['provider_code']??0)===114)!==array()
            );
            if($smsOnly){
                if($mobileAccepted){$state='handed_off';$handoffError=$mobileDiagnostic?:NotificationHandoffAmbiguity::POSITIVE_HANDOFF_CODE;$repository->updateNotification($notificationId,'sending',$clear+array('state'=>$state,'handed_off_at'=>$now,'last_error_code'=>$handoffError),$leaseDigest);}
                elseif($mobileUnknown){$state='failed';$repository->updateNotification($notificationId,'sending',$clear+array('state'=>$state,'next_attempt_at'=>null,'last_error_code'=>$mobileDiagnostic?:'mobile_unknown'),$leaseDigest);}
                elseif((string)($mobile['state']??'')==='skipped'){$state='cancelled';$repository->updateNotification($notificationId,'sending',$clear+array('state'=>$state,'next_attempt_at'=>null,'last_error_code'=>$mobileDiagnostic?:'mobile_skipped'),$leaseDigest);}
                elseif((string)($mobile['state']??'')==='retryable'){$state='failed';$repository->updateNotification($notificationId,'sending',$clear+array('state'=>$state,'next_attempt_at'=>null,'last_error_code'=>$mobileDiagnostic?:'mobile_retryable'),$leaseDigest);}
                else{$state='failed';$error=($mobileParameterValidation&&$mobileDiagnostic)?('refused_'.$mobileDiagnostic):($mobileDiagnostic?:'send_refused');$repository->updateNotification($notificationId,'sending',$clear+array('state'=>$state,'next_attempt_at'=>null,'last_error_code'=>$error),$leaseDigest);}
                $repository->commit();return array('notification_id'=>$notificationId,'state'=>$state,'transport_accepted'=>$mobileAccepted,'recipient_delivery_confirmed'=>false,'mobile'=>$mobile);
            }
            if($accepted||$mobileAccepted){$state='handed_off';$error=$emailUnknown?'email_outcome_unknown':$mobileDiagnostic;if(!$emailUnknown){if($error===null||$error==='')$error=NotificationHandoffAmbiguity::POSITIVE_HANDOFF_CODE;elseif(!NotificationHandoffAmbiguity::isCode($error))$error=NotificationHandoffAmbiguity::positiveHandoffCode($error);}$repository->updateNotification($notificationId,'sending',$clear+array('state'=>$state,'handed_off_at'=>$now,'last_error_code'=>$error),$leaseDigest);}
            elseif($mobileParameterValidation){$state='failed';$error=$mobileDiagnostic?:'send_refused';if($emailUnknown)$error=NotificationHandoffAmbiguity::combine('email_outcome_unknown',$error);$repository->updateNotification($notificationId,'sending',$clear+array('state'=>$state,'next_attempt_at'=>null,'last_error_code'=>$error),$leaseDigest);}
            elseif($emailUnknown){$state='failed';$repository->updateNotification($notificationId,'sending',$clear+array('state'=>$state,'next_attempt_at'=>null,'last_error_code'=>'email_outcome_unknown'),$leaseDigest);}
            elseif($mobileUnknown){$state='failed';$repository->updateNotification($notificationId,'sending',$clear+array('state'=>$state,'next_attempt_at'=>null,'last_error_code'=>$mobileDiagnostic?:'mobile_unknown'),$leaseDigest);}
            elseif($emailSuppressed){$state='cancelled';$repository->updateNotification($notificationId,'sending',$clear+array('state'=>$state,'next_attempt_at'=>null,'last_error_code'=>'email_disabled_by_administrator'),$leaseDigest);}
            elseif((int)$locked->attempt_count>=self::MAX_ATTEMPTS){$state='failed';$repository->updateNotification($notificationId,'sending',$clear+array('state'=>$state,'next_attempt_at'=>null,'last_error_code'=>$mobileDiagnostic?:'send_refused'),$leaseDigest);}
            else{$state='retryable';$retryCode=NotificationHandoffAmbiguity::combine(NotificationHandoffAmbiguity::PRE_SEND_RETRY_CODE,$mobileDiagnostic);$repository->updateNotification($notificationId,'sending',$clear+array('state'=>$state,'next_attempt_at'=>gmdate('Y-m-d H:i:s',time()+300),'last_error_code'=>$retryCode),$leaseDigest);}
            $repository->commit();return array('notification_id'=>$notificationId,'state'=>$state,'transport_accepted'=>$accepted||$mobileAccepted,'recipient_delivery_confirmed'=>false,'mobile'=>$mobile);
        }catch(\Throwable $error){$repository->rollback();throw $error;}
    }

    /** The student inbox is recorded even when the mail transport refuses the hand-off. */
    private static function recordInbox(object $row,string $eventKey,array $variables):void{
        if(!class_exists(PortalNotificationRecorder::class))return;
        if(str_ends_with((string)$row->notification_kind,'_teacher')){
            PortalNotificationRecorder::teacher((int)$row->teacher_id,$eventKey,'booking_notification',(int)$row->id,$variables,(string)($variables['teacher_portal_url']??''));
            return;
        }
        $studentId=(int)($row->student_id??0);
        if($studentId<1)return;
        if($eventKey===PostIntroSurveyWorker::EVENT_KEY){
            $preparationId=(int)($row->preparation_id??0);
            if($preparationId<1)return;
            PortalNotificationRecorder::student($studentId,$eventKey,'post_intro_survey',$preparationId,$variables,(string)($variables['survey_url']??''));
            return;
        }
        PortalNotificationRecorder::student($studentId,$eventKey,'booking_notification',(int)$row->id,$variables,(string)($variables['portal_url']??''));
    }

    /** Mobile is fail-soft: it can never roll back the durable booking or the email hand-off. */
    private static function mobile(object $row,string $eventKey,array $variables):array{
        if(!class_exists(BookingNotificationMobileDispatcher::class))return array('state'=>'skipped','reason'=>'runtime_unavailable');
        try{return (new BookingNotificationMobileDispatcher())->dispatch($row,$eventKey,$variables);}
        catch(\Throwable $error){
            try{do_action('dzn_booking_mobile_notification_failed',(int)$row->id,get_class($error));}catch(\Throwable){}
            return array('state'=>'unknown','reason'=>'provider_outcome_unknown');
        }
    }

    /** A bounded, contact-free mobile outcome for the existing booking queue diagnostic field. */
    private static function mobileDiagnostic(array $mobile):?string{
        if((string)($mobile['state']??'')==='accepted'){
            return !empty($mobile['receipt_persistence_failed'])?'mobile_receipt_persistence_failed':null;
        }
        $reason=(string)($mobile['reason']??'');
        if($reason==='')$reason=(string)($mobile['state']??'unknown');
        // Preserve the ambiguous channel name so the queue row keeps the unknown outcome after
        // another transport accepted or when the row is blocked for review.
        if((string)($mobile['state']??'')==='unknown'){
            foreach((array)($mobile['channels']??array()) as $channel=>$result){
                if(is_array($result)){
                    $reason='unknown_'.preg_replace('/[^a-z0-9_]+/','_',strtolower((string)$channel));
                    break;
                }
            }
        }
        // Prefer the provider's own refusal code over the generic dispatcher state so the queue row
        // explains why the hand-off failed instead of only that it failed.
        if((string)($mobile['state']??'')!=='unknown'){
            foreach((array)($mobile['channels']??array()) as $result){
                if(!is_array($result))continue;
                $failure=trim((string)($result['permanent_failure']??''));
                $code=trim((string)($result['provider_code']??''));
                $selected=$failure!==''?$failure:($code!==''?$code:'');
                if($selected==='')continue;
                if($code!==''&&$code!==$selected)$selected.='_'.$code;
                $reason=$reason.'_'.$selected;
                break;
            }
        }
        $reason=preg_replace('/[^a-z0-9_]+/','_',strtolower($reason))??'unknown';
        return substr('mobile_'.trim($reason,'_'),0,64);
    }

    private static function headers(object $row):array{
        $host=strtolower((string)wp_parse_url(home_url('/'),PHP_URL_HOST));
        if(!preg_match('/^[a-z0-9.-]+$/D',$host))$host='delnavazan.invalid';
        $identity='booking-'.strtolower((string)$row->uid).'@'.$host;
        return array('Content-Type: text/plain; charset=UTF-8','Message-ID: <'.$identity.'>','X-Delnavazan-Notification-ID: '.(string)$row->uid);
    }

    private static function recipientEmail(object $row):string{return BookingNotificationRecipient::email($row);}
    private static function portalLabel(object $row):string{return (string)(str_ends_with((string)$row->notification_kind,'_teacher')?'رفتن به پرتال مدرس':'رفتن به حساب کاربری');}

    private static function message(object $row):array{
        $name=trim((string)$row->full_name);$teacher=trim((string)$row->teacher_name);$course=trim((string)$row->course_name);
        $portal=home_url('/student-portal/');$teacherPortal=home_url('/teacher-portal/');
        $base=array('name'=>$name,'teacher'=>$teacher,'course'=>$course,'portal_url'=>$portal,'teacher_portal_url'=>$teacherPortal,'student'=>$name);
        if((string)$row->notification_kind===PostIntroSurveyWorker::NOTIFICATION_KIND){
            $course=trim((string)($row->preparation_course_name??$course));
            $survey=add_query_arg('post_intro_survey','1',$portal).'#dzn-post-intro-survey';
            $holdNote='مهلت نگه‌داشتن این جایگاه در حال پایان است.';
            try{if(strtotime(CanonicalContinuationRule::expiresAt((string)$row->ends_at_utc).' UTC')<=time())$holdNote='مهلت نگه‌داشتن این جایگاه به پایان رسیده است.';}catch(\Throwable){}
            $variables=array('name'=>$name,'teacher'=>$teacher,'course'=>$course,'hold_status_note'=>$holdNote,'survey_url'=>$survey,'portal_url'=>$portal);
            return array('دلنوازان · فرصت ثبت‌نام شما',"درود {$name}،\n\n{$holdNote} ثبت‌نام کلاس «{$course}» با {$teacher} تکمیل نشده است.\n\nاگر تصمیم به ادامه نگرفته‌اید، لطفاً به ما بگویید چه چیزی مانع شد تا بتوانیم کمک کنیم.\n\nبرای ثبت پاسخ به حساب کاربری بروید:\n{$survey}\n\nبا احترام، دلنوازان",$variables);
        }
        if((string)$row->notification_kind==='requested_teacher'){
            $timezone=in_array((string)$row->teacher_timezone,timezone_identifiers_list(),true)?(string)$row->teacher_timezone:(string)$row->schedule_timezone;
            $when=self::formatWhen((string)$row->starts_at_utc,(string)$row->ends_at_utc,$timezone,'gregorian');
            $createdAt=trim((string)($row->delivery_created_at??($row->created_at??'')));
            $deadlineUtc=trim((string)($row->offer_deadline_at??''));
            if($deadlineUtc==='')$deadlineUtc=$createdAt!==''?gmdate('Y-m-d H:i:s',strtotime($createdAt.' UTC')+86400):gmdate('Y-m-d H:i:s',time()+86400);
            [$windowHours,$windowLabel]=self::responseWindow($row);
            $deadline=self::formatInstant($deadlineUtc,$timezone);
            return array('New Delnavazan booking request',"Hello {$teacher},\n\nA new introductory {$course} booking request from {$name} was received for {$when}.\n\nPlease respond within {$windowHours} hours, by {$deadline}. If no response is received, the request will be offered to the next available Teacher.\n\nReview it in your Teacher Portal: {$teacherPortal}\n\nDelnavazan",$base+array('when'=>$when,'response_window'=>$windowLabel,'response_deadline'=>$deadline));
        }
        if((string)$row->notification_kind==='cancelled_teacher'){
            $timezone=in_array((string)$row->teacher_timezone,timezone_identifiers_list(),true)?(string)$row->teacher_timezone:(string)$row->schedule_timezone;
            $when=self::formatWhen((string)$row->starts_at_utc,(string)$row->ends_at_utc,$timezone,'gregorian');
            return array('Delnavazan introductory lesson cancelled',"Hello {$teacher},\n\nThe introductory {$course} lesson with {$name} for {$when} has been cancelled. No attendance or payment decision was inferred from this cancellation.\n\nOpen your Teacher Portal: {$teacherPortal}\n\nDelnavazan",$base+array('when'=>$when));
        }
        if((string)$row->notification_kind==='rescheduled'){
            $timezone=in_array((string)$row->student_timezone,timezone_identifiers_list(),true)?(string)$row->student_timezone:(string)$row->schedule_timezone;
            $when=self::formatWhen((string)$row->starts_at_utc,(string)$row->ends_at_utc,$timezone,self::calendarPreference($row));
            return array('Delnavazan introductory lesson rescheduled',"Hello {$name},\n\nYour introductory {$course} lesson with {$teacher} has been rescheduled to {$when}.\n\nOpen your account: {$portal}\n\nDelnavazan",$base+array('when'=>$when));
        }
        if((string)$row->notification_kind==='intro_reminder'){
            $timezone=in_array((string)$row->student_timezone,timezone_identifiers_list(),true)?(string)$row->student_timezone:(string)$row->schedule_timezone;
            $teacherTimezone=in_array((string)$row->teacher_timezone,timezone_identifiers_list(),true)?(string)$row->teacher_timezone:(string)$row->schedule_timezone;
            $calendar=self::calendarPreference($row);
            $when=self::formatWhen((string)$row->starts_at_utc,(string)$row->ends_at_utc,$timezone,$calendar);
            $teacherTime=self::formatWhen((string)$row->starts_at_utc,(string)$row->ends_at_utc,$teacherTimezone,$calendar);
            $termSchedule=self::weeklySlot((string)$row->starts_at_utc,$timezone,$calendar);
            $instrument=trim((string)($row->instrument_name??''));
            if($instrument==='')$instrument=$course;
            $variables=$base+array('instrument'=>$instrument,'when'=>$when,'timezone'=>$timezone,'teacher_time'=>$teacherTime,'term_schedule'=>$termSchedule);
            $cancel=BrandIdentity::introCancellationLink();
            return array('دلنوازان · یادآوری کلاس آشنایی رایگان',"درود {$name}،

یادآوری می‌کنیم که کلاس آشنایی رایگان «{$instrument}» شما با {$teacher} در زمان زیر برگزار می‌شود:

{$when} — به وقت {$timezone}

زمان کلاس به وقت محلی مدرس: {$teacherTime}

برنامهٔ هفتگی ترم: {$termSchedule}. این برنامه بر اساس زمان انتخابی شماست؛ اگر زمان دیگری مدنظر دارید، پیش از شروع ترم آن را در حساب کاربری تأیید یا اصلاح کنید.

برای ورود به کلاس، با نام کاربری و رمز عبوری که هنگام ساخت حساب کاربری انتخاب کردید وارد شوید و دکمهٔ «کلاس» را بزنید. مدرس در زمان کلاس شما را به اتاق راه می‌دهد.

این جلسه رایگان است و برای آشنایی با دوره برگزار می‌شود؛ سؤال‌هایتان دربارهٔ محتوا، تمرین و مسیر یادگیری را بپرسید تا با شناخت بهتری تصمیم بگیرید.

برای لغو کلاس آشنایی، به واتساپ دلنوازان پیام دهید:
{$cancel}

ورود به حساب کاربری:
{$portal}

با احترام، دلنوازان",$variables);
        }
        if((string)$row->notification_kind==='term_payment_teacher')return array('دلنوازان · پرداخت شهریه ترم جدید',"درود،\n\nهنرجو {$name} شهریه ترم جدید را پرداخت و کلاس‌ها در حساب کاربری قرار گرفت.\n\nدلنوازان",$base);
        if((string)$row->notification_kind==='post_intro_invitation')return array('Your Delnavazan enrolment is ready',"Hello {$name},\n\n{$teacher} confirmed that your introductory {$course} lesson was delivered. You can now complete payment and confirm your enrolment with the same Teacher.\n\nOpen your account: {$portal}\n\nYour enrolment, weekly schedule and future lessons are activated automatically after the payment is verified. No further Teacher approval is required.\n\nDelnavazan",$base);
        if((string)$row->notification_kind==='post_intro_reminder')return array('Reminder: complete your Delnavazan enrolment',"Hello {$name},\n\nThis is a reminder that your introductory {$course} lesson with {$teacher} is complete and your continuation decision and payment are still outstanding. The available reservation expires at the deadline shown in your account.\n\nOpen your account: {$portal}\n\nIf you have already paid, no further action is required and the payment evidence will be reviewed.\n\nDelnavazan",$base);
        if((string)$row->notification_kind!=='confirmed'||(int)$row->confirmation_record_id<1)throw new \RuntimeException('Booking confirmation notification incomplete');
        $timezone=in_array((string)$row->student_timezone,timezone_identifiers_list(),true)?(string)$row->student_timezone:(string)$row->schedule_timezone;
        $when=self::formatWhen((string)$row->starts_at_utc,(string)$row->ends_at_utc,$timezone,self::calendarPreference($row));
        $cancel=BrandIdentity::introCancellationLink();
        return array('دلنوازان · کلاس آشنایی شما تأیید شد',"درود {$name}،\n\nکلاس آشنایی «{$course}» با {$teacher} تأیید شد.\n\nزمان کلاس: {$when}\n\nاین کلاس در محیط کلاس آنلاین دلنوازان برگزار می‌شود. کمی پیش از زمان کلاس وارد حساب کاربری خود شوید و کلاس را از همان‌جا آغاز کنید. دسترسی کلاس را در اختیار دیگران قرار ندهید.\n\nبرای لغو کلاس آشنایی، به واتساپ دلنوازان پیام دهید:\n{$cancel}\n\nبرای دیدن برنامهٔ کلاس‌ها وارد حساب کاربری خود شوید:\n{$portal}\n\nبا احترام، دلنوازان",$base+array('when'=>$when));
    }

    /**
     * The Student sees the Persian calendar only when they explicitly selected it. `auto`, a blank
     * value or a missing Student row follows the portal's Gregorian presentation; the recipient's
     * locale never changes the calendar.
     */
    private static function calendarPreference(object $row):string{
        return CalendarPreference::resolve($row->student_calendar??'');
    }

    private static function formatWhen(string $startsAtUtc,string $endsAtUtc,string $timezone,string $calendar):string{
        try{$zone=new \DateTimeZone($timezone);}catch(\Throwable){$zone=new \DateTimeZone('UTC');$timezone='UTC';}
        try{
            $start=(new \DateTimeImmutable($startsAtUtc,new \DateTimeZone('UTC')))->setTimezone($zone);
            $end=(new \DateTimeImmutable($endsAtUtc,new \DateTimeZone('UTC')))->setTimezone($zone);
        }catch(\Throwable){return trim($startsAtUtc.' '.$timezone);}
        if($calendar==='persian'&&class_exists('IntlCalendar')){
            try{
                $persian=\IntlCalendar::createInstance($zone,'@calendar=persian');
                $persian->setTime($start->getTimestamp()*1000);
                $months=array(1=>'فروردین',2=>'اردیبهشت',3=>'خرداد',4=>'تیر',5=>'مرداد',6=>'شهریور',7=>'مهر',8=>'آبان',9=>'آذر',10=>'دی',11=>'بهمن',12=>'اسفند');
                $weekdays=array(1=>'یکشنبه',2=>'دوشنبه',3=>'سه‌شنبه',4=>'چهارشنبه',5=>'پنجشنبه',6=>'جمعه',7=>'شنبه');
                $digits=static fn($value):string=>strtr((string)$value,array('0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹'));
                $month=(int)$persian->get(\IntlCalendar::FIELD_MONTH)+1;
                $weekday=(int)$persian->get(\IntlCalendar::FIELD_DAY_OF_WEEK);
                return ($weekdays[$weekday]??'').' '.$digits((int)$persian->get(\IntlCalendar::FIELD_DAY_OF_MONTH)).' '.($months[$month]??'').' '.$digits((int)$persian->get(\IntlCalendar::FIELD_YEAR)).'، ساعت '.$digits($start->format('H:i')).' تا '.$digits($end->format('H:i')).' به وقت '.$timezone;
            }catch(\Throwable){}
        }
        return $start->format('l j F Y, H:i').'–'.$end->format('H:i').' '.$timezone;
    }

    /** The weekly term slot implied by the confirmed intro start, in the student's timezone. */
    private static function weeklySlot(string $utc,string $timezone,string $calendar):string{
        try{$zone=new \DateTimeZone($timezone);$start=(new \DateTimeImmutable($utc,new \DateTimeZone('UTC')))->setTimezone($zone);}catch(\Throwable){return trim($utc.' '.$timezone);}
        if($calendar==='persian'){
            $weekdays=array('Sunday'=>'یکشنبه','Monday'=>'دوشنبه','Tuesday'=>'سه‌شنبه','Wednesday'=>'چهارشنبه','Thursday'=>'پنجشنبه','Friday'=>'جمعه','Saturday'=>'شنبه');
            $digits=static fn(string $value):string=>strtr($value,array('0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹'));
            return ($weekdays[$start->format('l')]??$start->format('l')).'‌ها ساعت '.$digits($start->format('H:i')).' ('.$timezone.')';
        }
        return $start->format('l H:i').' '.$timezone;
    }

    private static function formatInstant(string $utc,string $timezone):string{
        try{
            $zone=new \DateTimeZone($timezone);
            $at=(new \DateTimeImmutable($utc,new \DateTimeZone('UTC')))->setTimezone($zone);
            return $at->format('l j F Y, H:i').' '.$timezone;
        }catch(\Throwable){return trim($utc.' '.$timezone);}
    }

    /** @return array{0:int,1:string} The real offer window in hours and a Persian label. */
    private static function responseWindow(object $row):array{
        $deadline=trim((string)($row->offer_deadline_at??''));
        $offered=trim((string)($row->offer_offered_at??''));
        $hours=0;
        if($deadline!==''&&$offered!=='')$hours=(int)round((strtotime($deadline.' UTC')-strtotime($offered.' UTC'))/3600);
        if($hours<1)$hours=24;
        $digits=static fn(string $value):string=>strtr($value,array('0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹'));
        return array($hours,$digits((string)$hours).' ساعت');
    }
}
