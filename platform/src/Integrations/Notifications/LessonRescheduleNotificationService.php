<?php
namespace Delnavazan\Platform\Integrations\Notifications;

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Core\Application\LessonRescheduleStore;
use Delnavazan\Platform\Core\Application\NotificationSupport;
use Delnavazan\Platform\Core\Application\PortalNotificationRecorder;
use Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationSuppressionRepository;
use Delnavazan\Platform\Integrations\SmsIrAdapter;
use Delnavazan\Platform\Integrations\TelnyxSmsAdapter;
use Delnavazan\Platform\Integrations\TelnyxWhatsAppAdapter;

/**
 * Recoverable, idempotent reschedule notifications.
 *
 * A notification row is created in the same transaction as the proposal/decision that caused it.
 * Dispatch only transitions an existing row; a repeated worker run converges on `sent` and never
 * emits a second message for the same idempotency key.
 */
final class LessonRescheduleNotificationService {
    private const MAX_ATTEMPTS=6;
    /** @var callable(string,string,string):bool */
    private $transport;
    /** @var callable(object,string):?array */
    private $recipient;
    /** @var callable():int */
    private $clock;
    /** @var callable(string,int,string,array):array */
    private $whatsappSender;
    /** @var callable(string):bool */
    private $whatsappAllowed;
    /** @var callable():bool */
    private $whatsappReady;
    /** @var callable(int,string):bool */
    private $suppressed;
    /** @var callable(string,int,string,array):array */
    private $smsSender;
    /** @var callable(string):bool */
    private $smsAllowed;

    public function __construct(
        private ?LessonRescheduleStore $store=null,
        ?callable $transport=null,
        ?callable $recipient=null,
        ?callable $clock=null,
        ?callable $whatsappSender=null,
        ?callable $whatsappAllowed=null,
        ?callable $whatsappReady=null,
        ?callable $suppressed=null,
        ?callable $smsSender=null,
        ?callable $smsAllowed=null
    ){
        $this->store??=new LessonRescheduleRepository();
        $this->transport=$transport??static function(string $email,string $subject,string $body,string $audience=''):bool{
            if(class_exists(DelnavazanEmailRenderer::class))return DelnavazanEmailRenderer::send($email,$subject,$body,array('locale'=>NotificationCatalogue::PRIMARY_LOCALE,'audience'=>$audience));
            return (bool)wp_mail($email,$subject,$body);
        };
        $this->recipient=$recipient??array(__CLASS__,'defaultRecipient');
        $this->clock=$clock??static fn():int=>time();
        $this->whatsappSender=$whatsappSender??static function(string $to,int $notificationId,string $eventKey,array $parameters):array{
            return (new TelnyxWhatsAppAdapter(new IntegrationSettingsService()))->sendBookingNotification($to,$notificationId,$eventKey,$parameters,'reschedule_notification');
        };
        $this->whatsappAllowed=$whatsappAllowed??static fn(string $eventKey):bool=>NotificationChannelPolicy::allows($eventKey,'whatsapp');
        $this->whatsappReady=$whatsappReady??static function():bool{return (new TelnyxConfiguration(new IntegrationSettingsService()))->whatsappReady();};
        $this->suppressed=$suppressed??static function(int $studentId,string $eventKey):bool{
            $lookup=new StudentNotificationContactLookup();
            return (new NotificationSuppressionRepository())->active($lookup->recipientDigest($studentId),$eventKey,NotificationSupport::now(),true)!==null;
        };
        $this->smsSender=$smsSender??static function(string $to,int $notificationId,string $eventKey,array $parameters):array{
            $settings=new IntegrationSettingsService();
            $provider=SmsProviderRoutingPolicy::select($to);
            if($provider==='off')return array('acknowledged'=>false,'permanent_failure'=>'send_refused');
            if($provider==='sms_ir')return (new SmsIrAdapter($settings))->sendBookingNotification($to,$notificationId,'',$eventKey,$parameters);
            return (new TelnyxSmsAdapter($settings))->sendBookingNotification($to,$notificationId,'Delnavazan: a class time change is waiting in your Teacher Portal.','reschedule_notification');
        };
        $this->smsAllowed=$smsAllowed??static fn(string $eventKey):bool=>NotificationChannelPolicy::allows($eventKey,'sms');
    }

    public function dispatchPending(int $limit=20):array{
        $sent=0;$failed=0;$skipped=0;
        foreach($this->store->pendingNotifications($limit) as $row){
            $this->store->begin();
            try{
                $locked=$this->store->notification((int)$row->id,true);
                if(!$locked||!in_array((string)$locked->state,array('queued','retry'),true)){$this->store->commit();$skipped++;continue;}
                $proposal=$this->store->proposal((int)$locked->proposal_id);
                if(!$proposal)throw new \RuntimeException('reschedule_proposal_not_found');
                // A retired catalogue event never reaches a recipient; legacy queued rows are closed.
                if(NotificationCatalogue::get($this->eventKey($proposal,(string)$locked->event_type,(string)$locked->audience))===null){
                    $now=gmdate('Y-m-d H:i:s',(int)($this->clock)());
                    $this->store->updateNotification((int)$locked->id,array('state'=>'cancelled','last_error_code'=>'event_retired','updated_at'=>$now));
                    $this->store->commit();$skipped++;continue;
                }
                $recipient=($this->recipient)($proposal,(string)$locked->audience);
                $channel=(string)($locked->channel??'email');
                if(!$recipient||($channel==='email'&&empty($recipient['email'])))throw new \RuntimeException('reschedule_recipient_unresolved');
                if($channel==='whatsapp'&&empty($recipient['whatsapp'])&&empty($recipient['phone']))throw new \RuntimeException('reschedule_recipient_unresolved');
                if($channel==='sms'&&empty($recipient['phone']))throw new \RuntimeException('reschedule_recipient_unresolved');
                $rendered=$this->render($proposal,(string)$locked->event_type,(string)$locked->audience,(string)($recipient['name']??''),$recipient);
                $this->recordInbox($proposal,(string)$locked->event_type,(string)$locked->audience,$rendered['variables']);
                $ok=match($channel){
                    'whatsapp'=>$this->sendWhatsApp($locked,$proposal,$rendered,$recipient),
                    'sms'=>$this->sendSms($locked,$proposal,$rendered,$recipient),
                    default=>(bool)($this->transport)((string)$recipient['email'],$rendered['subject'],$rendered['body'],(string)$locked->audience),
                };
                $now=gmdate('Y-m-d H:i:s',(int)($this->clock)());
                if($ok){
                    $this->store->updateNotification((int)$locked->id,array('state'=>'sent','attempt_count'=>(int)$locked->attempt_count+1,'sent_at'=>$now,'last_error_code'=>null,'updated_at'=>$now));
                    $sent++;
                }else{
                    $attempt=(int)$locked->attempt_count+1;
                    $state=$attempt>=self::MAX_ATTEMPTS?'failed':'retry';
                    $this->store->updateNotification((int)$locked->id,array('state'=>$state,'attempt_count'=>$attempt,'next_attempt_at'=>gmdate('Y-m-d H:i:s',(int)($this->clock)()+min(3600,60*(2**min(5,$attempt)))),'last_error_code'=>'transport_failed','updated_at'=>$now));
                    $failed++;
                }
                $this->store->commit();
            }catch(\Throwable $e){
                $this->store->rollback();
                $failed++;
            }
        }
        return array('sent'=>$sent,'failed'=>$failed,'skipped'=>$skipped);
    }

    /** Independent WhatsApp leg for a student reschedule row. */
    private function sendWhatsApp(object $locked,object $proposal,array $rendered,array $recipient):bool{
        $eventKey=(string)$rendered['event_key'];
        if(!($this->whatsappAllowed)($eventKey))return false;
        if(!($this->whatsappReady)())return false;
        $contact=PhoneNumberNormalizer::pair((string)($recipient['phone']??''),(string)($recipient['whatsapp']??''));
        $to=PhoneNumberNormalizer::toE164($contact['whatsapp'],(string)($recipient['country']??'IR'));
        if($to==='')return false;
        if(($this->suppressed)((int)$proposal->student_id,$eventKey))return false;
        // Hand the rendered variables to the adapter; it validates the approved provider template's
        // exact variable order. The catalogue variable list is broader than some event states.
        $parameters=(array)$rendered['variables'];
        foreach($parameters as $value)if(is_array($value)||is_object($value))return false;
        try{$result=($this->whatsappSender)($to,(int)$locked->id,$eventKey,$parameters);}
        catch(\Throwable $error){return false;}
        return !empty($result['acknowledged']);
    }

    /** Independent Teacher SMS leg for a reschedule row. */
    private function sendSms(object $locked,object $proposal,array $rendered,array $recipient):bool{
        $eventKey=(string)$rendered['event_key'];
        if(!($this->smsAllowed)($eventKey))return false;
        $to=PhoneNumberNormalizer::toE164((string)($recipient['phone']??''),(string)($recipient['country']??'IR'));
        if($to==='')return false;
        if(($this->suppressed)((int)$proposal->teacher_id,$eventKey))return false;
        $parameters=(array)$rendered['variables'];
        foreach($parameters as $value)if(is_array($value)||is_object($value))return false;
        try{$result=($this->smsSender)($to,(int)$locked->id,$eventKey,$parameters);}
        catch(\Throwable $error){return false;}
        return !empty($result['acknowledged']);
    }

    private function render(object $proposal,string $eventType,string $audience,string $name,array $recipient=array()):array{
        // The recipient's canonical profile timezone/calendar wins; the teacher's schedule
        // timezone is only the fallback for an administrative recipient or a malformed profile.
        $timezone=(string)($recipient['timezone']??'');
        if(!in_array($timezone,timezone_identifiers_list(),true))$timezone=(string)$proposal->schedule_timezone;
        $calendar=in_array((string)($recipient['calendar']??''),array('gregorian','persian'),true)?(string)$recipient['calendar']:'persian';
        $when=$this->format((string)$proposal->proposed_starts_at_utc,$timezone,$calendar);
        $kind='reschedule';
        try{$kind=$this->store->proposalKind((int)($proposal->id??0));}catch(\Throwable){}
        $replacement=$kind==='replacement';
        $subject=$replacement?'دلنوازان · جلسهٔ جبرانی':'دلنوازان · تغییر زمان کلاس';
        if('admin'===$audience){
            $messages=$replacement?array(
                'proposed'=>'درخواست جلسهٔ جبرانی از سوی مدرس برای یک جلسهٔ ازدست‌رفته ثبت شد. زمان پیشنهادی: '.$when.' ('.$timezone.'). این پیشنهاد تا پاسخ هنرجو قطعی نیست.',
                'accepted'=>'هنرجو جلسهٔ جبرانی را پذیرفت و جلسهٔ جبرانی قطعی شد. زمان: '.$when.' ('.$timezone.').',
                'rejected'=>'هنرجو پیشنهاد جلسهٔ جبرانی را رد کرد. جلسهٔ اصلی بدون تغییر باقی ماند.',
                'failed'=>'جلسهٔ جبرانی ثبت نشد و پیشنهاد بسته شد؛ مورد برای بررسی در صف مدیر قرار گرفت.',
                'cancelled'=>'درخواست جلسهٔ جبرانی توسط مدیر لغو شد.',
            ):array(
                'proposed'=>'درخواست تغییر زمان کلاس از سوی مدرس ثبت شد. زمان پیشنهادی: '.$when.' ('.$timezone.'). این پیشنهاد تا پاسخ هنرجو قطعی نیست و در حساب کاربری هنرجو برای پذیرش نمایش داده می‌شود.',
                'accepted'=>'هنرجو زمان جدید کلاس را پذیرفت و تغییر زمان قطعی شد. زمان: '.$when.' ('.$timezone.').',
                'rejected'=>'هنرجو پیشنهاد تغییر زمان کلاس را رد کرد. زمان فعلی کلاس بدون تغییر باقی ماند.',
                'failed'=>'تغییر زمان کلاس ثبت نشد و پیشنهاد بسته شد. زمان فعلی بدون تغییر باقی می‌ماند؛ در صورت نیاز کلاس را از صفحهٔ کلاس‌ها دستی تغییر دهید.',
                'cancelled'=>'درخواست تغییر زمان توسط مدیر لغو شد. زمان فعلی کلاس بدون تغییر باقی می‌ماند.',
            );
        }else{
            $messages=$replacement?array(
                'proposed'=>'برای جلسهٔ ازدست‌رفتهٔ شما یک زمان جلسهٔ جبرانی پیشنهاد شد. زمان: '.$when.' ('.$timezone.'). لطفاً در حساب کاربری خود آن را بپذیرید یا رد کنید.',
                'accepted'=>'جلسهٔ جبرانی شما تأیید شد. زمان: '.$when.' ('.$timezone.').',
                'rejected'=>'پیشنهاد جلسهٔ جبرانی رد شد. جلسهٔ اصلی بدون تغییر باقی می‌ماند.',
                'failed'=>'جلسهٔ جبرانی ثبت نشد؛ لطفاً زمان تازه‌ای پیشنهاد کنید یا با پشتیبانی تماس بگیرید.',
                'cancelled'=>'درخواست جلسهٔ جبرانی توسط مدیر لغو شد.',
            ):array(
                'proposed'=>'درخواست تغییر زمان کلاس برای شما ثبت شد. زمان پیشنهادی: '.$when.' ('.$timezone.'). لطفاً در حساب کاربری خود آن را بپذیرید یا رد کنید.',
                'accepted'=>'زمان جدید کلاس تأیید شد. زمان: '.$when.' ('.$timezone.').',
                'rejected'=>'پیشنهاد تغییر زمان کلاس رد شد. زمان فعلی کلاس بدون تغییر باقی می‌ماند.',
                'failed'=>'تغییر زمان کلاس ثبت نشد و پیشنهاد بسته شد. زمان فعلی کلاس بدون تغییر باقی می‌ماند؛ لطفاً زمان تازه‌ای پیشنهاد کنید.',
                'cancelled'=>'درخواست تغییر زمان کلاس توسط مدیر لغو شد. زمان فعلی بدون تغییر باقی می‌ماند.',
            );
        }
        $body=\Delnavazan\Platform\Core\Support\BrandIdentity::GREETING.(''!==trim($name)?' '.trim($name):'')."،\n\n".($messages[$eventType]??$messages['failed'])."\n\nدلنوازان";
        $portal='admin'===$audience?'':(function_exists('home_url')?home_url('student'===$audience?'/student-portal/':'/teacher-portal/'):'');
        $variables=array('name'=>trim($name),'teacher'=>trim($name),'student'=>trim($name),'when'=>$when,'timezone'=>$timezone,'portal_url'=>$portal,'teacher_portal_url'=>$portal);
        $eventKey=$this->eventKey($proposal,$eventType,$audience);
        $copy=array('subject'=>$subject,'body'=>$body,'source'=>'fallback');
        if(class_exists(NotificationCopyResolver::class))$copy=NotificationCopyResolver::email($eventKey,NotificationCatalogue::PRIMARY_LOCALE,$variables,$copy);
        return array('subject'=>$copy['subject'],'body'=>$copy['body'],'variables'=>$variables,'event_key'=>$eventKey,'source'=>$copy['source']);
    }

    /**
     * The event key follows the same catalogue identity the dashboard edits. Recording the inbox entry
     * here is idempotent per proposal state and never changes the email hand-off result.
     */
    private function recordInbox(object $proposal,string $eventType,string $audience,array $variables):void{
        if(!in_array($audience,array('student','teacher'),true)||!class_exists(PortalNotificationRecorder::class))return;
        $eventKey=$this->eventKey($proposal,$eventType,$audience);
        $link=(string)($audience==='student'?($variables['portal_url']??''):($variables['teacher_portal_url']??''));
        if('student'===$audience)PortalNotificationRecorder::student((int)$proposal->student_id,$eventKey,'lesson_reschedule',(int)$proposal->id,$variables,$link);
        else PortalNotificationRecorder::teacher((int)$proposal->teacher_id,$eventKey,'lesson_reschedule',(int)$proposal->id,$variables,$link);
    }

    /** @return string Stable catalogue identity for one proposal, state and audience. */
    private function eventKey(object $proposal,string $eventType,string $audience):string{
        $kind='reschedule';
        try{$kind=$this->store->proposalKind((int)($proposal->id??0));}catch(\Throwable){}
        return 'reschedule.'.($kind==='replacement'?'replacement':'change').'.'.$eventType.'.'.$audience;
    }

    private function format(string $utc,string $timezone,string $calendar='persian'):string{
        $timestamp=strtotime($utc.' UTC');
        if(!$timestamp)return $utc;
        if($calendar==='gregorian')return wp_date('Y-m-d H:i',$timestamp,new \DateTimeZone($timezone));
        if(class_exists('IntlCalendar')){
            try{
                $zone=new \DateTimeZone($timezone);
                $calendar=\IntlCalendar::createInstance($zone,'@calendar=persian');
                $calendar->setTime($timestamp*1000);
                $months=array(1=>'فروردین',2=>'اردیبهشت',3=>'خرداد',4=>'تیر',5=>'مرداد',6=>'شهریور',7=>'مهر',8=>'آبان',9=>'آذر',10=>'دی',11=>'بهمن',12=>'اسفند');
                $weekdays=array(1=>'یکشنبه',2=>'دوشنبه',3=>'سه‌شنبه',4=>'چهارشنبه',5=>'پنجشنبه',6=>'جمعه',7=>'شنبه');
                $digits=static fn($v):string=>strtr((string)$v,array('0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹'));
                $month=(int)$calendar->get(\IntlCalendar::FIELD_MONTH)+1;$weekday=(int)$calendar->get(\IntlCalendar::FIELD_DAY_OF_WEEK);
                return ($weekdays[$weekday]??'').' '.$digits((int)$calendar->get(\IntlCalendar::FIELD_DAY_OF_MONTH)).' '.($months[$month]??'').' '.$digits((int)$calendar->get(\IntlCalendar::FIELD_YEAR)).'، '.$digits(sprintf('%02d:%02d',(int)$calendar->get(\IntlCalendar::FIELD_HOUR_OF_DAY),(int)$calendar->get(\IntlCalendar::FIELD_MINUTE)));
            }catch(\Throwable){}
        }
        return wp_date('Y-m-d H:i',$timestamp,new \DateTimeZone($timezone));
    }

    /** Default recipient lookup stays on the owning domain row; no contact data enters the job. */
    public static function defaultRecipient(object $proposal,string $audience):?array{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        if('admin'===$audience){
            $email=trim((string)apply_filters('dzn_reschedule_admin_recipient',(string)get_option('admin_email'),$proposal));
            if(!is_email($email))return null;
            return array('email'=>$email,'name'=>'مدیر دلنوازان');
        }
        if('student'===$audience){
            $row=$wpdb->get_row($wpdb->prepare("SELECT email,display_name name,timezone,calendar_preference,phone,whatsapp_phone,country_code FROM {$p}students WHERE id=%d AND status='active' AND archived_at IS NULL LIMIT 1",(int)$proposal->student_id));
        }else{
            $row=$wpdb->get_row($wpdb->prepare("SELECT email,COALESCE(NULLIF(display_name,''),NULLIF(english_name,''),persian_name) name,timezone,calendar_preference,phone,country_code FROM {$p}teachers WHERE id=%d AND status='active' AND archived_at IS NULL LIMIT 1",(int)$proposal->teacher_id));
        }
        if(!$row)return null;
        $email=trim((string)($row->email??''));
        $phone=trim((string)($row->phone??''));
        $whatsapp=trim((string)($row->whatsapp_phone??''));
        if($audience==='student'&&$email===''&&$phone===''&&$whatsapp==='')return null;
        if($audience!=='student'&&$audience!=='teacher'&&$email==='')return null;
        return array('email'=>$email,'name'=>(string)($row->name??''),'timezone'=>(string)($row->timezone??''),'calendar'=>(string)($row->calendar_preference??''),
            'phone'=>$phone,'whatsapp'=>$whatsapp,'country'=>(string)($row->country_code??''));
    }
}
