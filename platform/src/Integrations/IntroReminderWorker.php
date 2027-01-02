<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Support\Identifier;

/**
 * One-day-before reminder for a confirmed free introductory class.
 *
 * The scheduler only creates the durable booking-notification row; BookingStudentNotificationWorker
 * performs the email/portal/WhatsApp hand-off. The unique (delivery_id, notification_kind) key makes
 * the reminder one-shot even when the scheduler runs repeatedly or concurrently.
 */
final class IntroReminderWorker {
    public const HOOK='dzn_intro_reminder_dispatch';
    public const KIND='intro_reminder';
    private const BATCH=50;
    private const LEAD_SECONDS=86400;

    public static function register():void{
        add_action(self::HOOK,array(__CLASS__,'run'));
        add_action('init',array(__CLASS__,'ensureScheduled'));
    }

    public static function ensureScheduled():void{
        if(!wp_next_scheduled(self::HOOK))wp_schedule_event(time()+300,'dzn_two_minutes',self::HOOK);
    }

    /** @return array{examined:int,queued:int,skipped:int,errors:int} */
    public static function run():array{
        $result=array('examined'=>0,'queued'=>0,'skipped'=>0,'errors'=>0);
        global $wpdb;
        if(!is_object($wpdb))return $result;
        $p=$wpdb->prefix.'dzn_';
        $leadSeconds=\Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::reminderLeadSeconds('intro',self::LEAD_SECONDS);
        $exclusion=\Delnavazan\Platform\Core\Application\EmergencySuspensionService::sqlProtectedExclusion('c.teacher_id','c.starts_at_utc','c.ends_at_utc');
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT c.id confirmation_id,c.delivery_id,c.booking_request_id
               FROM {$p}booking_request_confirmations c
               INNER JOIN {$p}booking_requests r ON r.id=c.booking_request_id
              WHERE c.state='confirmed'
                AND c.starts_at_utc>UTC_TIMESTAMP()
                AND c.starts_at_utc<=DATE_ADD(UTC_TIMESTAMP(),INTERVAL %d SECOND)
                AND r.lifecycle_status='closed'
                AND r.resolution_state='teacher_confirmed'
                AND r.privacy_erased_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM {$p}booking_request_student_notifications n WHERE n.delivery_id=c.delivery_id AND n.notification_kind=%s)
                {$exclusion['sql']}
              ORDER BY c.starts_at_utc ASC LIMIT %d",
            ...array_merge(array($leadSeconds,self::KIND),$exclusion['args'],array(self::BATCH))
        ));
        if(!is_array($rows))return $result;
        $now=gmdate('Y-m-d H:i:s');
        foreach($rows as $row){
            $result['examined']++;
            $inserted=$wpdb->insert($p.'booking_request_student_notifications',array(
                'uid'=>Identifier::uid(),
                'delivery_id'=>(int)$row->delivery_id,
                'confirmation_id'=>(int)$row->confirmation_id,
                'notification_kind'=>self::KIND,
                'state'=>'queued',
                'attempt_count'=>0,
                'next_attempt_at'=>$now,
                'lease_token_digest'=>null,
                'lease_expires_at'=>null,
                'last_error_code'=>null,
                'handed_off_at'=>null,
                'created_at'=>$now,
                'updated_at'=>$now,
            ));
            if($inserted===false){
                if(str_contains(strtolower((string)$wpdb->last_error),'duplicate')){$result['skipped']++;continue;}
                $result['errors']++;
                do_action('dzn_intro_reminder_failed',(int)$row->confirmation_id,(string)$wpdb->last_error);
                continue;
            }
            $result['queued']++;
        }
        return $result;
    }
}
