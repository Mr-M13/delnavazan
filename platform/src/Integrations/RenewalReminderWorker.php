<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\Diagnostics\WorkerHealthService;
use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Core\Application\NotificationSuppressionGuard;
use Delnavazan\Platform\Core\Application\OperationalNotificationReceipt;
use Delnavazan\Platform\Core\Application\PortalNotificationRecorder;
use Delnavazan\Platform\Core\Support\CalendarPreference;
use Delnavazan\Platform\Integrations\Notifications\DelnavazanEmailRenderer;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppConfiguration;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationChannelPolicy;
use Delnavazan\Platform\Integrations\Notifications\NotificationCopyResolver;
use Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCutoverService;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleEventPublisher;

/**
 * Date-authoritative Term renewal reminders at 14, 7 and 0 days before the Term end.
 *
 * The Term end is the canonical Term end, or the last canonical lesson's occupied end (instructional
 * end plus buffer) when the Term itself has no explicit end, matching the renewal boundary. The day
 * count is evaluated in the Student's own timezone, so a reminder lands on
 * the intended local calendar day rather than on a UTC boundary. Each interval is a distinct event
 * and is claimed once per Term; the portal inbox row is the durable visible record.
 *
 * Email and the portal inbox are attempted for every interval. WhatsApp is a separate, allowlisted
 * leg: when its channel is not enabled or Meta is not ready, the reminder still exists in the portal
 * and by email. A provider failure is fail-soft and never triggers another provider or a business
 * change. `renewal.term_lapsed.student` stays with the renewal automation and is not emitted here.
 */
final class RenewalReminderWorker {
    public const HOOK='dzn_renewal_reminder_dispatch';
    public const SOURCE_KIND='renewal_reminder';
    public const COMPLETED_ACTION='dzn_renewal_reminder_completed';
    private const BATCH=200;
    private const INTERVALS=array(14=>'renewal.reminder_14d.student',7=>'renewal.reminder_7d.student',0=>'renewal.reminder_due.student');

    public static function register():void{
        add_action(self::HOOK,array(__CLASS__,'run'));
        add_action('init',array(__CLASS__,'ensureScheduled'));
    }
    public static function ensureScheduled():void{
        if(!self::schedulingEnabled())return;
        if(!wp_next_scheduled(self::HOOK))wp_schedule_event(time()+300,'daily',self::HOOK);
    }

    /** @return array{examined:int,sent:int,skipped:int,errors:int} */
    public static function run():array{
        global $wpdb;
        $result=array('examined'=>0,'sent'=>0,'skipped'=>0,'errors'=>0);
        if(!is_object($wpdb)){
            do_action('dzn_renewal_reminder_failed',0,'renewal_storage_unavailable','');
            return $result;
        }
        if(\Delnavazan\Platform\Core\Application\EmergencySuspensionService::notificationsPaused(gmdate('Y-m-d H:i:s')))return $result;
        $prefix=$wpdb->prefix.'dzn_';
        $from=gmdate('Y-m-d H:i:s',time()-2*86400);
        $to=gmdate('Y-m-d H:i:s',time()+17*86400);
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT * FROM (
                SELECT term.id term_id,enrolment.student_id,
                       student.display_name,student.email,student.locale,student.calendar_preference,student.timezone,
                       student.phone student_phone,student.whatsapp_phone student_whatsapp,student.country_code student_country_code,
                       course.name_fa course_name_fa,course.name_en course_name_en,
                       (SELECT offer.plan_kind FROM {$prefix}commercial_term_funding_plans plan
                          JOIN {$prefix}commercial_offers offer ON offer.id=plan.offer_id
                         WHERE plan.term_id=term.id ORDER BY plan.id DESC LIMIT 1) plan_kind,
                       (SELECT COUNT(*) FROM {$prefix}commercial_term_funding_plans plan
                          JOIN {$prefix}commercial_offers offer ON offer.id=plan.offer_id
                          JOIN {$prefix}commercial_offer_obligations obligation ON obligation.offer_id=offer.id
                         WHERE plan.term_id=term.id) total_instalments,
                       (SELECT COUNT(*) FROM {$prefix}commercial_term_funding_plans plan
                          JOIN {$prefix}commercial_offers offer ON offer.id=plan.offer_id
                          JOIN {$prefix}commercial_offer_obligations obligation ON obligation.offer_id=offer.id
                          JOIN {$prefix}commercial_obligation_settlements settlement ON settlement.obligation_id=obligation.id
                         WHERE plan.term_id=term.id) paid_instalments,
                       COALESCE(term.ends_at,(
                          SELECT MAX(version.occupied_ends_at_utc) FROM {$prefix}lessons last_lesson
                          JOIN {$prefix}canonical_lesson_schedule_versions version
                            ON version.lesson_id=last_lesson.id AND version.applicable_slot=1
                          WHERE last_lesson.term_id=term.id AND last_lesson.archived_at IS NULL AND last_lesson.activity_type<>'test'
                       )) term_end_utc
                  FROM {$prefix}terms term
                  JOIN {$prefix}enrolments enrolment ON enrolment.id=term.enrolment_id
                  JOIN {$prefix}students student ON student.id=enrolment.student_id
                  JOIN {$prefix}courses course ON course.id=enrolment.course_id
                 WHERE term.record_model='canonical_enrolment_term_v1' AND term.archived_at IS NULL AND term.activity_type<>'test' AND enrolment.activity_type<>'test'
                   AND term.lifecycle_state='current' AND term.applicable_slot=1
                   AND enrolment.archived_at IS NULL AND enrolment.lifecycle_state IN ('current','authorised')
                   AND student.status='active' AND student.archived_at IS NULL
                   AND NOT EXISTS (
                       SELECT 1 FROM {$prefix}terms successor
                        WHERE successor.enrolment_id=term.enrolment_id
                          AND successor.sequence_number>term.sequence_number
                          AND successor.archived_at IS NULL
                   )
                   AND NOT EXISTS (
                       SELECT 1 FROM {$prefix}renewal_cycles cycle
                        JOIN {$prefix}recurring_enrolments recurring ON recurring.id=cycle.recurring_enrolment_id
                        WHERE recurring.enrolment_id=enrolment.id
                          AND cycle.state IN ('collected','term_bound','closed')
                   )
            ) candidate
             WHERE term_end_utc IS NOT NULL AND term_end_utc BETWEEN %s AND %s
             ORDER BY term_end_utc ASC,term_id ASC
             LIMIT %d",
            $from,$to,self::BATCH
        ));
        if(!is_array($rows)){
            do_action('dzn_renewal_reminder_failed',0,'renewal_storage_unavailable','');
            return $result;
        }
        foreach($rows as $row){
            WorkerHealthService::heartbeat(self::HOOK);
            $result['examined']++;
            try{
                $interval=self::intervalForTerm((string)($row->term_end_utc??''),(string)($row->timezone??''));
                if($interval===null){$result['skipped']++;continue;}
                $eventKey=$interval['event_key'];
                if(class_exists(NotificationRuleCutoverService::class)&&NotificationRuleCutoverService::legacyGuard($eventKey)){
                    self::publishRuleEvent($eventKey,$row);
                    $result['skipped']++;
                    continue;
                }
                if(self::alreadyRecorded($eventKey,(int)$row->term_id)){$result['skipped']++;continue;}
                if(!OperationalNotificationReceipt::claim($eventKey,(int)$row->term_id,'student','all')){$result['skipped']++;continue;}
                $variables=self::variables($row,$interval['event_key']);
                $portalId=PortalNotificationRecorder::student(
                    (int)$row->student_id,$eventKey,self::SOURCE_KIND,(int)$row->term_id,
                    $variables,(string)$variables['payment_url']
                );
                if(!$portalId){$result['skipped']++;continue;}
                self::sendEmail($row,$variables,$eventKey);
                self::sendWhatsApp($row,$variables,$eventKey,(int)$portalId);
                $result['sent']++;
            }catch(\Throwable $error){
                $result['errors']++;
                do_action('dzn_renewal_reminder_failed',(int)$row->term_id,get_class($error),(string)$error->getMessage());
            }
        }
        do_action(self::COMPLETED_ACTION,$result);
        return $result;
    }

    /**
     * The exact local calendar interval for one Term, or null when today is not a reminder day.
     *
     * @return array{days:int,event_key:string}|null
     */
    public static function intervalForTerm(string $termEndUtc,string $timezone,?string $today=null):?array{
        $termEndUtc=trim($termEndUtc);
        if($termEndUtc==='')return null;
        try{$utc=new \DateTimeZone('UTC');$end=new \DateTimeImmutable($termEndUtc,$utc);}catch(\Throwable){return null;}
        try{$zone=new \DateTimeZone($timezone!==''?$timezone:'UTC');}catch(\Throwable){$zone=$utc;}
        $endLocal=$end->setTimezone($zone);
        $now=$today!==null&&preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/',$today)===1
            ?new \DateTimeImmutable($today.' 00:00:00',$zone)
            :new \DateTimeImmutable('now',$zone);
        $endDay=new \DateTimeImmutable($endLocal->format('Y-m-d').' 00:00:00',$utc);
        $nowDay=new \DateTimeImmutable($now->format('Y-m-d').' 00:00:00',$utc);
        $days=(int)$nowDay->diff($endDay)->format('%r%a');
        if(!isset(self::INTERVALS[$days]))return null;
        return array('days'=>$days,'event_key'=>self::INTERVALS[$days]);
    }
    /** @return array<int,string> */
    public static function intervals():array{return self::INTERVALS;}

    private static function alreadyRecorded(string $eventKey,int $termId):bool{
        global $wpdb;
        $value=$wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}dzn_portal_notifications
              WHERE event_key=%s AND audience='student' AND source_kind=%s AND source_id=%d LIMIT 1",
            $eventKey,self::SOURCE_KIND,$termId
        ));
        return $value!==null&&$value!==false;
    }

    /** Rule-engine publication when the engine owns this event; the engine dedupes by outbox key. */
    private static function publishRuleEvent(string $eventKey, object $row): void {
        try {
            $variables = self::variables($row, $eventKey);
            NotificationRuleEventPublisher::dispatch($eventKey, 'renewal_term', (int) $row->term_id, array(
                'student_id' => (int) ($row->student_id ?? 0),
                'term_end_at' => (string) ($row->term_end_utc ?? ''),
                'course' => (string) $variables['course'],
                'name' => (string) $variables['name'],
                'term_end_date' => (string) $variables['term_end_date'],
                'payment_url' => (string) $variables['payment_url'],
                'portal_url' => home_url('/student-portal/'),
            ), 'renewal_reminder:' . (int) $row->term_id . ':' . $eventKey);
        } catch (\Throwable $error) {
            do_action('dzn_renewal_reminder_failed', (int) ($row->term_id ?? 0), get_class($error), (string) $error->getMessage());
        }
    }

    private static function variables(object $row,string $eventKey):array{
        $locale=NotificationCatalogue::normaliseLocale((string)($row->locale??''));
        $name=trim((string)($row->display_name??''));
        $course=trim((string)($row->course_name_fa??''));
        if($course==='')$course=trim((string)($row->course_name_en??''));
        $termEnd=self::formatDate((string)($row->term_end_utc??''),(string)($row->timezone??''),(string)($row->calendar_preference??''));
        $portalUrl=home_url('/student-portal/');
        $paymentUrl=add_query_arg('portal-view','payments',$portalUrl);
        return array(
            'name'=>$name,
            'course'=>$course,
            'term_end_date'=>$termEnd!==''?$termEnd:($locale==='fa-IR'?'پایان ترم':'end of term'),
            'payment_url'=>$paymentUrl,
        );
    }

    /** Independent student WhatsApp leg; the email/portal result never changes it. */
    private static function sendWhatsApp(object $row,array $variables,string $eventKey,int $notificationId):void{
        if(!class_exists(NotificationChannelPolicy::class)||!NotificationChannelPolicy::allows($eventKey,'whatsapp'))return;
        $settings=new IntegrationSettingsService();
        if(!(new MetaWhatsAppConfiguration($settings))->sendReady())return;
        $contact=PhoneNumberNormalizer::pair((string)($row->student_phone??''),(string)($row->student_whatsapp??''));
        $to=PhoneNumberNormalizer::toE164($contact['whatsapp'],(string)($row->student_country_code?:'IR'));
        if($to==='')return;
        if((new NotificationSuppressionGuard())->suppressed('student',(int)$row->student_id,$eventKey))return;
        $parameters=array();
        foreach(MetaWhatsAppTemplateRegistry::variableOrder($eventKey) as $code){
            if(!array_key_exists($code,$variables))return;
            $parameters[$code]=(string)$variables[$code];
        }
        try{
            (new MetaWhatsAppAdapter($settings))->sendBookingNotification($to,$notificationId,$eventKey,$parameters,'renewal_term');
        }catch(\Throwable $error){
            do_action('dzn_renewal_reminder_whatsapp_failed',(int)$row->term_id,get_class($error));
        }
    }

    private static function sendEmail(object $row,array $variables,string $eventKey):void{
        $email=trim((string)($row->email??''));
        if($email===''||(function_exists('is_email')&&!is_email($email)))return;
        $copy=self::emailCopy($eventKey);
        if(class_exists(NotificationCopyResolver::class)){
            $copy=NotificationCopyResolver::email($eventKey,NotificationCatalogue::PRIMARY_LOCALE,$variables,$copy);
        }
        $arguments=array(
            'locale'=>NotificationCatalogue::normaliseLocale((string)($row->locale??'')),
            'button_parts'=>$copy['button_parts']??null,
            'cta'=>array('url'=>(string)$variables['payment_url'],'label'=>'پرداخت و تمدید'),
        );
        try{
            if(class_exists(DelnavazanEmailRenderer::class)){
                DelnavazanEmailRenderer::send($email,(string)$copy['subject'],(string)$copy['body'],$arguments);
            }else{
                wp_mail($email,(string)$copy['subject'],(string)$copy['body']);
            }
        }catch(\Throwable $error){
            do_action('dzn_renewal_reminder_email_failed',(int)($row->term_id??0),get_class($error));
        }
    }

    /** @return array{subject:string,body:string} */
    private static function emailCopy(string $eventKey):array{
        $when=match($eventKey){
            'renewal.reminder_14d.student'=>'دو هفته',
            'renewal.reminder_7d.student'=>'یک هفته',
            default=>'امروز',
        };
        $body="درود {{name}}،\n\n";
        if($eventKey==='renewal.reminder_due.student')$body.="امروز آخرین روز ترم «{{course}}» است.\n\n";
        else $body.="فقط {$when} تا پایان ترم «{{course}}» باقی مانده است.\n\n";
        $body.="برای حفظ جایگاه کلاس، تمدید ترم را از بخش پرداخت حساب کاربری تکمیل کنید.\n\n";
        $body.="پایان ترم: {{term_end_date}}\n\nپرداخت و تمدید:\n{{payment_url}}\n\n";
        $body.="اگر تا پایان ترم پرداخت را تکمیل نکنید یا با مدرس یا آکادمی هماهنگ نکنید، این جایگاه آزاد می‌شود و در دسترس هنرجویان دیگر قرار می‌گیرد.\n\nبا احترام، دلنوازان";
        return array('subject'=>'دلنوازان · یادآوری تمدید ترم','body'=>$body);
    }

    private static function formatDate(string $utc,string $timezone,string $calendar):string{
        $timestamp=strtotime(trim($utc).' UTC');
        if(!$timestamp)return '';
        try{$zone=new \DateTimeZone($timezone!==''?$timezone:'UTC');}catch(\Throwable){$zone=new \DateTimeZone('UTC');}
        $calendar=CalendarPreference::resolve($calendar);
        if($calendar==='persian'&&class_exists('IntlCalendar')){
            try{
                $persian=\IntlCalendar::createInstance($zone,'@calendar=persian');
                $persian->setTime($timestamp*1000);
                $months=array(1=>'فروردین',2=>'اردیبهشت',3=>'خرداد',4=>'تیر',5=>'مرداد',6=>'شهریور',7=>'مهر',8=>'آبان',9=>'آذر',10=>'دی',11=>'بهمن',12=>'اسفند');
                $month=(int)$persian->get(\IntlCalendar::FIELD_MONTH)+1;
                return self::digits((int)$persian->get(\IntlCalendar::FIELD_DAY_OF_MONTH)).' '.($months[$month]??'').' '.self::digits((int)$persian->get(\IntlCalendar::FIELD_YEAR));
            }catch(\Throwable){}
        }
        if(function_exists('wp_date'))return (string)wp_date('j F Y',$timestamp,$zone);
        return gmdate('j F Y',$timestamp);
    }
    private static function digits(int $value):string{
        return strtr((string)$value,array('0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹'));
    }
    public static function schedulingEnabled():bool{
        if(!function_exists('wp_get_environment_type')||!function_exists('apply_filters'))return false;
        $default=in_array(wp_get_environment_type(),array('staging','production'),true);
        return (bool)apply_filters('dzn_renewal_reminder_scheduling_enabled',$default);
    }
}
