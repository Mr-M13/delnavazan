<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\BookingAllocationService;
use Delnavazan\Platform\Core\Application\PortalNotificationRecorder;
use Delnavazan\Platform\Core\Infrastructure\Repository\BookingAllocationRepository;

/** Bounded, repeatable timeout, sole-Teacher hold and terminal-escalation pass. */
final class BookingAllocationWorker {
    public const HOOK='dzn_booking_allocation_dispatch';
    public static function register():void{
        add_action(self::HOOK,array(__CLASS__,'run'));
        add_action('init',array(__CLASS__,'ensureScheduled'));
    }
    public static function ensureScheduled():void{
        if(!wp_next_scheduled(self::HOOK))wp_schedule_event(time()+60,'dzn_two_minutes',self::HOOK);
    }
    public static function run():void{
        if(\Delnavazan\Platform\Core\Application\EmergencySuspensionService::isActive())return;
        $now=gmdate('Y-m-d H:i:s');$repo=new BookingAllocationRepository();$service=new BookingAllocationService($repo);
        foreach($repo->dueRequests($now,25) as $requestId){
            try{$service->process((int)$requestId,$now);}
            catch(\Throwable $error){do_action('dzn_booking_allocation_failed',(int)$requestId,get_class($error));}
        }
        foreach($repo->unnotifiedAlerts(25) as $alert){
            // A referral needs academy coordination. The sole-Teacher hold and the terminal
            // escalation remain operational alert rows for the queue, but no longer create an
            // Admin notification. Mark every row notified so the pass stays bounded.
            if((string)$alert->kind==='referral'){
                if(class_exists(\Delnavazan\Platform\Core\Application\BookingCoordinationNotificationService::class)){
                    \Delnavazan\Platform\Core\Application\BookingCoordinationNotificationService::schedule((int)$alert->booking_request_id);
                }
                $link=admin_url('admin.php?page=dzn-booking-requests&request_id='.(int)$alert->booking_request_id);
                if(PortalNotificationRecorder::admin('booking.referral.admin','booking_allocation_alert',(int)$alert->id,array(),$link)===null)continue;
            }
            try{$repo->markAlertNotified((int)$alert->id,$now);}catch(\Throwable $error){do_action('dzn_booking_allocation_notification_failed',(int)$alert->id,get_class($error));}
        }
        foreach($repo->unnotifiedExpirations(25) as $offer){
            try{$repo->markExpiryNotified((int)$offer->id,$now);}catch(\Throwable $error){do_action('dzn_booking_allocation_notification_failed',(int)$offer->id,get_class($error));}
        }
    }
}
