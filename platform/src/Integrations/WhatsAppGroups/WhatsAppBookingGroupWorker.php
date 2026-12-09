<?php
namespace Delnavazan\Platform\Integrations\WhatsAppGroups;

/**
 * Durable retry/dispatch lane for WhatsApp booking groups.
 *
 * The booking hook only writes the ledger row and schedules this worker; provider latency never
 * extends the booking confirmation transaction.
 */
final class WhatsAppBookingGroupWorker {
    public const HOOK='dzn_whatsapp_booking_group_dispatch';

    public static function register():void{
        add_filter('cron_schedules',static function(array $schedules):array{
            $schedules['dzn_two_minutes']??=array('interval'=>120,'display'=>'Delnavazan every two minutes');
            return $schedules;
        });
        add_action('dzn_booking_confirmed',array(__CLASS__,'onConfirmed'),10,2);
        add_action(self::HOOK,array(__CLASS__,'run'),10,1);
        add_action('init',array(__CLASS__,'ensureScheduled'));
    }

    public static function onConfirmed(int $deliveryId,int $confirmationId):void{
        try{
            $result=(new WhatsAppBookingGroupService())->enqueue($deliveryId,$confirmationId);
            if(isset($result['id'])&&(int)$result['id']>0)self::schedule((int)$result['id']);
        }catch(\Throwable $error){do_action('dzn_whatsapp_booking_group_failed',$confirmationId,get_class($error));}
    }

    public static function schedule(int $id):void{
        if($id<1||!function_exists('wp_schedule_single_event'))return;
        if(function_exists('wp_next_scheduled')&&wp_next_scheduled(self::HOOK,array($id)))return;
        wp_schedule_single_event(time()+5,self::HOOK,array($id));
    }

    public static function ensureScheduled():void{
        if(function_exists('wp_next_scheduled')&&!wp_next_scheduled(self::HOOK))wp_schedule_event(time()+120,'dzn_two_minutes',self::HOOK);
    }

    public static function run(int $id=0):void{
        $repository=new WhatsAppBookingGroupRepository();$service=new WhatsAppBookingGroupService();
        $rows=$id>0?array_filter(array($repository->byId($id))):$repository->due(10);
        foreach($rows as $row){
            try{$service->process((int)$row->id);}
            catch(\Throwable $error){do_action('dzn_whatsapp_booking_group_failed',(int)$row->id,get_class($error));}
        }
    }
}
