<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationChannelPolicy;
use Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppConfiguration;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;

/**
 * Automatic WhatsApp notice when no Teacher could be matched for an introductory request.
 *
 * When a coordination request retires to the waiting list (manually, or automatically on a
 * terminal no-match referral), the student must be told that no matching Teacher was found. The
 * notice is due three hours before the originally requested time — or immediately when the
 * retirement happens later than that. This recurring sweep reads the waiting-list ledger and sends
 * each due notice exactly once through the same reviewed-template, idempotent Meta adapter the
 * other student events use.
 *
 * Waiting-list requests carry no Teacher delivery, so this worker cannot reuse the
 * booking_request_student_notifications queue; it sends through MetaWhatsAppAdapter::sendEventOnce
 * and records the one-shot marker on the waiting entry itself.
 */
final class BookingNoMatchWhatsAppWorker {
    public const HOOK='dzn_booking_no_match_dispatch';
    public const EVENT_KEY='booking.no_match.student';
    private const BATCH=50;
    private const LEAD_SECONDS=10800; // T-3h

    public static function register():void{
        add_action(self::HOOK,array(__CLASS__,'runScheduled'));
        add_action('init',array(__CLASS__,'ensureScheduled'));
    }

    public static function ensureScheduled():void{
        if(!wp_next_scheduled(self::HOOK))wp_schedule_event(time()+300,'dzn_two_minutes',self::HOOK);
    }

    /** Argument-free WordPress cron callback. */
    public static function runScheduled():void{
        self::run();
    }

    /** @return array{examined:int,sent:int,skipped:int,errors:int} */
    public static function run(?callable $sender=null):array{
        $result=array('examined'=>0,'sent'=>0,'skipped'=>0,'errors'=>0);
        global $wpdb;
        if(!is_object($wpdb)){
            $result['errors']++;
            do_action('dzn_booking_no_match_failed',0,'database_unavailable');
            return $result;
        }
        $p=$wpdb->prefix.'dzn_';
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT id,booking_request_id,retired_reason_code,no_match_notify_at
               FROM {$p}booking_request_waiting_entries
              WHERE state='waiting'
                AND no_match_notified_at IS NULL
                AND no_match_notify_at IS NOT NULL
                AND no_match_notify_at<=UTC_TIMESTAMP()
              ORDER BY no_match_notify_at ASC,id ASC LIMIT %d",
            self::BATCH
        ));
        if(!is_array($rows)||($wpdb->last_error??'')!==''){
            $result['errors']++;
            do_action('dzn_booking_no_match_failed',0,'waiting_query_failed');
            return $result;
        }
        $now=gmdate('Y-m-d H:i:s');
        foreach($rows as $row){
            $result['examined']++;
            $requestId=(int)$row->booking_request_id;
            if(class_exists('Delnavazan\\Platform\\Integrations\\Notifications\\Rules\\NotificationRuleCutoverService')
                && \Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCutoverService::legacyGuard(self::EVENT_KEY)){
                // The configurable engine owns this event: publish instead of the legacy WhatsApp leg.
                try{
                    $facts=self::requestFacts($requestId);
                    if($facts!==null){
                        \Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleEventPublisher::dispatch(
                            self::EVENT_KEY,'booking_request',$requestId,$facts,'no_match:'.$requestId,false
                        );
                    }
                }catch(\Throwable $error){
                    do_action('dzn_booking_no_match_failed',$requestId,'publish_failed');
                }
                $outcome=array('mark'=>true,'state'=>'engine_cutover');
            }else{
                $outcome=$sender!==null?$sender($requestId):self::sendForRequest($requestId);
            }
            if($outcome['mark']){
                $updated=$wpdb->update(
                    $p.'booking_request_waiting_entries',
                    array('no_match_notified_at'=>$now,'updated_at'=>$now),
                    array('id'=>(int)$row->id,'state'=>'waiting','no_match_notified_at'=>null)
                );
                if($updated===false||($wpdb->last_error??'')!==''){
                    $result['errors']++;
                    do_action('dzn_booking_no_match_failed',$requestId,'marker_write_failed');
                    continue;
                }
            }
            if($outcome['state']==='sent'){$result['sent']++;}
            elseif($outcome['state']==='retryable'){$result['errors']++;do_action('dzn_booking_no_match_failed',$requestId,'transport_retryable');}
            elseif($outcome['state']==='lookup_failed'){$result['errors']++;do_action('dzn_booking_no_match_failed',$requestId,'request_lookup_failed');}
            else{$result['skipped']++;}
        }
        return $result;
    }

    /** @return array{mark:bool,state:string} */
    private static function sendForRequest(int $requestId):array{
        if($requestId<1)return array('mark'=>false,'state'=>'invalid_request');
        if(!NotificationCatalogue::producesMobileChannel(self::EVENT_KEY,'whatsapp'))return array('mark'=>false,'state'=>'no_producer');
        if(class_exists('Delnavazan\\Platform\\Integrations\\Notifications\\Rules\\NotificationRuleCutoverService')
            && \Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCutoverService::legacyGuard(self::EVENT_KEY)){
            return array('mark'=>false,'state'=>'engine_cutover');
        }
        if(!NotificationChannelPolicy::allows(self::EVENT_KEY,'whatsapp'))return array('mark'=>false,'state'=>'channel_disabled');
        $settings=new IntegrationSettingsService();
        if(!(new MetaWhatsAppConfiguration($settings))->sendReady())return array('mark'=>false,'state'=>'provider_not_configured');
        $lookup=self::request($requestId);
        if($lookup['state']==='failed')return array('mark'=>false,'state'=>'lookup_failed');
        if($lookup['state']==='missing')return array('mark'=>true,'state'=>'request_unavailable');
        $row=$lookup['row'];
        $to=PhoneNumberNormalizer::toE164(self::recipient($row));
        if($to==='')return array('mark'=>true,'state'=>'no_contact');
        $variables=self::variables($row);
        $parameters=array();
        foreach(MetaWhatsAppTemplateRegistry::variableOrder(self::EVENT_KEY) as $code){
            if(!array_key_exists($code,$variables))return array('mark'=>false,'state'=>'variable_contract_mismatch');
            $parameters[$code]=trim((string)$variables[$code]);
        }
        try{
            $result=(new MetaWhatsAppAdapter($settings))->sendEventOnce($to,self::EVENT_KEY,$parameters,'dzn-no-match:'.$requestId);
        }catch(\Throwable $error){
            do_action('dzn_booking_no_match_failed',$requestId,get_class($error));
            return array('mark'=>false,'state'=>'retryable');
        }
        if(!empty($result['acknowledged']))return array('mark'=>true,'state'=>'sent');
        $failure=(string)($result['permanent_failure']??'');
        if($failure==='contact_unusable')return array('mark'=>true,'state'=>'contact_unusable');
        $reason=(string)($result['reason']??'');
        if(in_array($reason,array('template_not_mapped','template_not_approved','template_not_reviewed','variable_contract_mismatch','meta_configuration_incomplete','sender_not_configured'),true)){
            return array('mark'=>true,'state'=>$reason);
        }
        return array('mark'=>false,'state'=>'retryable');
    }

    /** @return array{state:string,row:?array<string,mixed>} */
    private static function request(int $requestId):array{
        global $wpdb;
        if(!is_object($wpdb))return array('state'=>'failed','row'=>null);
        $p=$wpdb->prefix.'dzn_';
        if(isset($wpdb->last_error))$wpdb->last_error='';
        $row=$wpdb->get_row($wpdb->prepare(
            "SELECT r.id,r.reference_code,r.privacy_erased_at,s.full_name,s.mobile,s.whatsapp_same_as_mobile,s.whatsapp_number,
                    COALESCE(NULLIF(c.name_fa,''),NULLIF(c.name_en,''),'') course,
                    rt.local_date,rt.local_start_time,rt.timezone
               FROM {$p}booking_requests r
               INNER JOIN {$p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
               INNER JOIN {$p}booking_request_requested_times rt ON rt.booking_request_id=r.id AND rt.sequence_number=1
               LEFT JOIN {$p}courses c ON c.id=r.selected_intro_course_id
              WHERE r.id=%d AND r.privacy_erased_at IS NULL LIMIT 1",
            $requestId
        ),ARRAY_A);
        if((string)($wpdb->last_error??'')!=='')return array('state'=>'failed','row'=>null);
        if($row===null)return array('state'=>'missing','row'=>null);
        if(!is_array($row))return array('state'=>'failed','row'=>null);
        return array('state'=>'found','row'=>$row);
    }

    /** @param array<string,mixed> $row */
    private static function recipient(array $row):string{
        $sameAsMobile=!empty($row['whatsapp_same_as_mobile']);
        $number=$sameAsMobile?(string)($row['mobile']??''):(string)($row['whatsapp_number']??'');
        if(trim($number)==='')$number=(string)($row['mobile']??'');
        return trim($number);
    }

    /** @param array<string,mixed> $row @return array<string,string> */
    private static function variables(array $row):array{
        $date=trim((string)($row['local_date']??''));
        $time=substr(trim((string)($row['local_start_time']??'')),0,5);
        $when=trim($date.' '.$time);
        $timezone=trim((string)($row['timezone']??''));
        if($when!==''&&$timezone!=='')$when.=' · '.$timezone;
        $portal=function_exists('home_url')?home_url('/student-portal/'):'';
        return array(
            'name'=>(string)($row['full_name']??''),
            'course'=>(string)($row['course']??''),
            'when'=>$when,
            'portal_url'=>$portal,
        );
    }

    /** Rule-engine facts for the waiting-list no-match event, or null when the request is gone. */
    /** @return array<string,mixed>|null */
    private static function requestFacts(int $requestId):?array{
        global $wpdb;
        if(!is_object($wpdb))return null;
        $p=$wpdb->prefix.'dzn_';
        if(isset($wpdb->last_error))$wpdb->last_error='';
        $row=$wpdb->get_row($wpdb->prepare(
            "SELECT r.student_id,s.full_name,COALESCE(NULLIF(c.name_fa,''),NULLIF(c.name_en,''),'') course,
                    rt.local_date,rt.local_start_time,rt.timezone
               FROM {$p}booking_requests r
               INNER JOIN {$p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
               INNER JOIN {$p}booking_request_requested_times rt ON rt.booking_request_id=r.id AND rt.sequence_number=1
               LEFT JOIN {$p}courses c ON c.id=r.selected_intro_course_id
              WHERE r.id=%d AND r.privacy_erased_at IS NULL LIMIT 1",
            $requestId
        ),ARRAY_A);
        if(!is_array($row))return null;
        $when=trim((string)($row['local_date']??'').' '.substr(trim((string)($row['local_start_time']??'')),0,5));
        $requestedAt='';
        if(class_exists('Delnavazan\\Platform\\Core\\Application\\NotificationSupport')){
            $requestedAt=(string)(\Delnavazan\Platform\Core\Application\NotificationSupport::localToUtc(
                trim((string)($row['timezone']??''))===''?'UTC':(string)$row['timezone'],
                (string)($row['local_date']??''),(string)($row['local_start_time']??'')
            )??'');
        }
        return array(
            'student_id'=>(int)$row['student_id'],
            'requested_at'=>$requestedAt,
            'course'=>(string)($row['course']??''),
            'name'=>(string)($row['full_name']??''),
            'when'=>$when,
            'portal_url'=>function_exists('home_url')?home_url('/student-portal/'):'',
        );
    }
}
