<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Portals\PortalNotificationInbox;

/**
 * Write-side seam for the portal inbox.
 *
 * Operational senders keep their own delivery authority and call this recorder after their business fact
 * has committed. Recording is idempotent per business event and always fail-soft: an inbox failure never
 * rolls back a lesson, booking, attendance or payment decision.
 */
final class PortalNotificationRecorder {
    public const RETENTION_HOOK = 'dzn_portal_notification_retention';

    public static function student(int $studentId,string $eventKey,string $sourceKind,int $sourceId,array $variables=array(),?string $linkUrl=null,bool $refreshExisting=false):?int{
        return self::record($eventKey,'student',$studentId,$sourceKind,$sourceId,$variables,$linkUrl,$refreshExisting);
    }
    public static function teacher(int $teacherId,string $eventKey,string $sourceKind,int $sourceId,array $variables=array(),?string $linkUrl=null):?int{
        return self::record($eventKey,'teacher',$teacherId,$sourceKind,$sourceId,$variables,$linkUrl);
    }
    /** Admin inbox rows are kept separate from the student/teacher inbox query by audience. */
    public static function admin(string $eventKey,string $sourceKind,int $sourceId,array $variables=array(),?string $linkUrl=null):?int{
        return self::record($eventKey,'admin',0,$sourceKind,$sourceId,$variables,$linkUrl);
    }
    /** A minor's verified guardian inbox. The recipient is the canonical grant holder. */
    public static function guardian(int $studentId,string $eventKey,string $sourceKind,int $sourceId,array $variables=array(),?string $linkUrl=null):?int{
        return self::record($eventKey,'guardian',$studentId,$sourceKind,$sourceId,$variables,$linkUrl);
    }

    public static function record(string $eventKey,string $audience,int $recipientId,string $sourceKind,int $sourceId,array $variables=array(),?string $linkUrl=null,bool $refreshExisting=false):?int{
        if(!isset($GLOBALS['wpdb'])||!is_object($GLOBALS['wpdb']))return null;
        try{
            return (new PortalNotificationInbox())->record($eventKey,$audience,$recipientId,$sourceKind,$sourceId,$variables,$linkUrl,$refreshExisting);
        }catch(\Throwable $error){
            if(function_exists('do_action'))do_action('dzn_portal_notification_record_failed',$eventKey,$audience,$recipientId,$error->getMessage());
            return null;
        }
    }

    /**
     * Hide superseded notices of one student event for the listed prior source ids.
     *
     * Returns the changed row count. With $throwOnFailure=false this remains fail-soft for
     * existing senders; an authoritative delivery caller may request the controlled
     * portal_notification_supersede_failed exception so a failed supersession is surfaced in its
     * delivery state/audit/operator summary instead of looking like a clean zero-row update.
     *
     * @param int[] $sourceIds
     */
    public static function expireStudentEventSources(string $eventKey,int $studentId,string $sourceKind,array $sourceIds,bool $throwOnFailure=false): int{
        if(!isset($GLOBALS['wpdb'])||!is_object($GLOBALS['wpdb'])){
            if($throwOnFailure)throw new \RuntimeException('portal_notification_supersede_failed');
            return 0;
        }
        try{
            return (new PortalNotificationInbox())->expireSources($eventKey,'student',$studentId,$sourceKind,$sourceIds);
        }catch(\Throwable $error){
            if(function_exists('do_action'))do_action('dzn_portal_notification_supersede_failed',$eventKey,$studentId,$error->getMessage());
            if($throwOnFailure)throw new \RuntimeException('portal_notification_supersede_failed');
            return 0;
        }
    }

    /** Producers outside this plugin can record an inbox message without touching the table. */
    public static function register():void{
        add_action('dzn_portal_notification_record',static function($eventKey,$audience,$recipientId,$sourceKind,$sourceId,$variables=array(),$linkUrl=null):void{
            if(!is_string($eventKey)||!is_string($audience)||!is_string($sourceKind))return;
            self::record($eventKey,$audience,(int)$recipientId,$sourceKind,(int)$sourceId,is_array($variables)?$variables:array(),is_string($linkUrl)?$linkUrl:null);
        },10,7);
        // Retention is enforced by the row expiry and a bounded daily sweep; neither touches the
        // authoritative class, booking, attendance or payment history.
        add_action(self::RETENTION_HOOK,static function():void{
            try{(new PortalNotificationInbox())->prune();}catch(\Throwable $error){do_action('dzn_portal_notification_retention_failed',$error->getMessage());}
        });
        add_action('init',static function():void{
            if(function_exists('wp_next_scheduled')&&!wp_next_scheduled(self::RETENTION_HOOK))wp_schedule_event(time()+3600,'daily',self::RETENTION_HOOK);
        });
    }
}
