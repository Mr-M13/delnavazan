<?php
namespace Delnavazan\Platform\Integrations\Notifications;

require_once __DIR__.'/SmsParameterValidator.php';

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Core\Application\LessonRescheduleStore;
use Delnavazan\Platform\Core\Application\NotificationSupport;
use Delnavazan\Platform\Core\Application\PortalNotificationRecorder;
use Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationSuppressionRepository;
use Delnavazan\Platform\Core\Support\CalendarPreference;
use Delnavazan\Platform\Integrations\SmsIrAdapter;

/**
 * Recoverable, idempotent Teacher declined-notice delivery.
 *
 * Only the two retained Teacher rejection notices are dispatched (lesson change and replacement
 * session). A notification row is created in the same transaction as the decision that caused it.
 * Dispatch only transitions an existing row; legacy queued rows for retired reschedule events are
 * closed with `event_retired` and never handed to a transport.
 */
final class LessonRescheduleNotificationService {
    private const MAX_ATTEMPTS=6;
    /** @var callable(string,string,string,string):bool */
    private $transport;
    /** @var callable(object,string):?array */
    private $recipient;
    /** @var callable():int */
    private $clock;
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
        ?callable $suppressed=null,
        ?callable $smsSender=null,
        ?callable $smsAllowed=null
    ){
        $this->store??=new LessonRescheduleRepository();
        $this->transport=$transport??static function(string $email,string $subject,string $body,string $audience='',?array $buttonParts=null):bool{
            if(class_exists(DelnavazanEmailRenderer::class))return DelnavazanEmailRenderer::send($email,$subject,$body,array('locale'=>NotificationCatalogue::PRIMARY_LOCALE,'audience'=>$audience,'button_parts'=>$buttonParts));
            return (bool)wp_mail($email,$subject,$body);
        };
        $this->recipient=$recipient??array(__CLASS__,'defaultRecipient');
        $this->clock=$clock??static fn():int=>time();
        $this->suppressed=$suppressed??static function(int $teacherId,string $eventKey):bool{
            $lookup=new StudentNotificationContactLookup();
            return (new NotificationSuppressionRepository())->active($lookup->recipientDigest($teacherId),$eventKey,NotificationSupport::now(),true)!==null;
        };
        $this->smsSender=$smsSender??static function(string $to,int $notificationId,string $eventKey,array $parameters):array{
            $settings=new IntegrationSettingsService();
            $provider=SmsProviderRoutingPolicy::select($to);
            if($provider==='off')return array('acknowledged'=>false,'permanent_failure'=>'send_refused');
            return (new SmsIrAdapter($settings))->sendBookingNotification($to,$notificationId,'',$eventKey,$parameters);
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
                if($channel==='sms'&&empty($recipient['phone']))throw new \RuntimeException('reschedule_recipient_unresolved');
                $rendered=$this->render($proposal,(string)$locked->event_type,(string)$locked->audience,(string)($recipient['name']??''),$recipient);
                $this->recordInbox($proposal,(string)$locked->event_type,(string)$locked->audience,$rendered['variables']);
                $delivery=match($channel){
                    'sms'=>$this->sendSms($locked,$proposal,$rendered,$recipient),
                    default=>array('ok'=>(bool)($this->transport)((string)$recipient['email'],$rendered['subject'],$rendered['body'],(string)$locked->audience,$rendered['button_parts']??null),'terminal'=>false,'code'=>'transport_failed'),
                };
                $ok=(bool)($delivery['ok']??false);
                $now=gmdate('Y-m-d H:i:s',(int)($this->clock)());
                if($ok){
                    $this->store->updateNotification((int)$locked->id,array('state'=>'sent','attempt_count'=>(int)$locked->attempt_count+1,'sent_at'=>$now,'last_error_code'=>null,'updated_at'=>$now));
                    $sent++;
                }else{
                    $attempt=(int)$locked->attempt_count+1;
                    $state=!empty($delivery['terminal'])?'failed':($attempt>=self::MAX_ATTEMPTS?'failed':'retry');
                    $code=(string)($delivery['code']??'transport_failed');
                    $this->store->updateNotification((int)$locked->id,array('state'=>$state,'attempt_count'=>$attempt,'next_attempt_at'=>$state==='failed'?null:gmdate('Y-m-d H:i:s',(int)($this->clock)()+min(3600,60*(2**min(5,$attempt)))),'last_error_code'=>$code,'updated_at'=>$now));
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

    /** Independent Teacher SMS leg for a reschedule rejected row. */
    private function sendSms(object $locked,object $proposal,array $rendered,array $recipient):array{
        $eventKey=(string)$rendered['event_key'];
        if(!($this->smsAllowed)($eventKey))return array('ok'=>false,'terminal'=>false,'code'=>'transport_failed');
        $to=PhoneNumberNormalizer::toE164((string)($recipient['phone']??''),(string)($recipient['country']??'IR'));
        if($to==='')return array('ok'=>false,'terminal'=>false,'code'=>'transport_failed');
        if(($this->suppressed)((int)$proposal->teacher_id,$eventKey))return array('ok'=>false,'terminal'=>false,'code'=>'transport_failed');
        $parameters=(array)$rendered['variables'];
        foreach($parameters as $value)if(is_array($value)||is_object($value))return array('ok'=>false,'terminal'=>false,'code'=>'transport_failed');
        try{$result=($this->smsSender)($to,(int)$locked->id,$eventKey,$parameters);}
        catch(\Throwable $error){return array('ok'=>false,'terminal'=>false,'code'=>'transport_failed');}
        if(!empty($result['acknowledged']))return array('ok'=>true,'terminal'=>false,'code'=>'');
        if(SmsParameterValidator::isParameterValidationFailure((array)$result)){
            return array('ok'=>false,'terminal'=>true,'code'=>SmsParameterValidator::diagnostic((array)$result,''));
        }
        return array('ok'=>false,'terminal'=>false,'code'=>'transport_failed');
    }

    private function render(object $proposal,string $eventType,string $audience,string $name,array $recipient=array()):array{
        // The recipient's canonical profile timezone/calendar wins; the teacher's schedule
        // timezone is only the fallback for a malformed profile.
        $timezone=(string)($recipient['timezone']??'');
        if(!in_array($timezone,timezone_identifiers_list(),true))$timezone=(string)$proposal->schedule_timezone;
        $calendar=CalendarPreference::resolve($recipient['calendar']??'');
        $when=$this->format((string)$proposal->proposed_starts_at_utc,$timezone,$calendar);
        $kind='reschedule';
        try{$kind=$this->store->proposalKind((int)($proposal->id??0));}catch(\Throwable){}
        $replacement=$kind==='replacement';
        $subject=$replacement?'دلنوازان · جلسهٔ جبرانی':'دلنوازان · تغییر زمان کلاس';
        $body=\Delnavazan\Platform\Core\Support\BrandIdentity::GREETING.(''!==trim($name)?' '.trim($name):'')."،\n\n"
            .($replacement
                ?'پیشنهاد جلسهٔ جبرانی رد شد. جلسهٔ اصلی بدون تغییر باقی می‌ماند.'
                :'پیشنهاد تغییر زمان کلاس رد شد. زمان فعلی کلاس بدون تغییر باقی می‌ماند.')
            ."\n\nدلنوازان";
        $portal=function_exists('home_url')?home_url('/teacher-portal/'):'';
        $variables=array('name'=>trim($name),'teacher'=>trim($name),'student'=>trim($name),'when'=>$when,'timezone'=>$timezone,'portal_url'=>$portal,'teacher_portal_url'=>$portal);
        $eventKey=$this->eventKey($proposal,$eventType,$audience);
        $copy=array('subject'=>$subject,'body'=>$body,'source'=>'fallback');
        if(class_exists(NotificationCopyResolver::class))$copy=NotificationCopyResolver::email($eventKey,NotificationCatalogue::PRIMARY_LOCALE,$variables,$copy);
        return $copy+array('variables'=>$variables,'event_key'=>$eventKey);
    }

    /**
     * The event key follows the same catalogue identity the dashboard edits. Recording the inbox entry
     * here is idempotent per proposal state and never changes the email hand-off result.
     */
    private function recordInbox(object $proposal,string $eventType,string $audience,array $variables):void{
        if($audience!=='teacher'||!class_exists(PortalNotificationRecorder::class))return;
        $eventKey=$this->eventKey($proposal,$eventType,$audience);
        $link=(string)($variables['teacher_portal_url']??'');
        PortalNotificationRecorder::teacher((int)$proposal->teacher_id,$eventKey,'lesson_reschedule',(int)$proposal->id,$variables,$link);
    }

    /** @return string Stable catalogue identity for one proposal, state and audience. */
    private function eventKey(object $proposal,string $eventType,string $audience):string{
        $kind='reschedule';
        try{$kind=$this->store->proposalKind((int)($proposal->id??0));}catch(\Throwable){}
        return 'reschedule.'.($kind==='replacement'?'replacement':'change').'.'.$eventType.'.'.$audience;
    }

    private function format(string $utc,string $timezone,string $calendar='gregorian'):string{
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
        if($audience!=='teacher')return null;
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $row=$wpdb->get_row($wpdb->prepare("SELECT email,COALESCE(NULLIF(display_name,''),NULLIF(english_name,''),persian_name) name,timezone,calendar_preference,phone,country_code FROM {$p}teachers WHERE id=%d AND status='active' AND archived_at IS NULL LIMIT 1",(int)$proposal->teacher_id));
        if(!$row)return null;
        return array('email'=>trim((string)($row->email??'')),'name'=>(string)($row->name??''),'timezone'=>(string)($row->timezone??''),'calendar'=>(string)($row->calendar_preference??''),
            'phone'=>trim((string)($row->phone??'')),'country'=>(string)($row->country_code??''));
    }
}
