<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\Diagnostics\WorkerHealthService;
use Delnavazan\Platform\Core\Infrastructure\Repository\ProviderIntegrationRepository;

final class GoogleCalendarProjectionWorker {
    public const HOOK='dzn_google_calendar_projection_dispatch';
    public const SKIPPED_ACTION='dzn_google_calendar_projection_skipped';
    public const COMPLETED_ACTION='dzn_google_calendar_projection_completed';
    public static function register():void{
        add_filter('cron_schedules',static function(array $schedules):array{$schedules['dzn_five_minutes']=array('interval'=>300,'display'=>'Delnavazan every five minutes');return $schedules;});
        add_action(self::HOOK,array(__CLASS__,'run'));
        add_action('init',array(__CLASS__,'ensureScheduled'));
    }
    public static function ensureScheduled():void{
        if(!wp_next_scheduled(self::HOOK))wp_schedule_event(time()+60,'dzn_five_minutes',self::HOOK);
    }
    public static function run():void{
        if(!GoogleOAuthController::configured()){do_action(self::SKIPPED_ACTION,'oauth_not_configured');return;}
        if(ProviderProjectionWorkerContext::principalId()<1){do_action(self::SKIPPED_ACTION,'principal_unavailable');return;}
        WorkerHealthService::heartbeat(self::HOOK);
        (new ProviderProjectionWorkerContext())->run(static function():void{
            $repository=new ProviderIntegrationRepository();$service=new GoogleCalendarProjectionService();
            foreach($repository->pendingCalendarMappings(10) as $mapping){
                WorkerHealthService::heartbeat(self::HOOK);
                try{$service->dispatch((int)$mapping->id,'google-calendar-worker:'.(int)$mapping->id.':'.(int)$mapping->mapping_version);}
                catch(\Throwable $e){do_action('dzn_google_calendar_projection_dispatch_failed',(int)$mapping->id,get_class($e));}
            }
        });
        do_action(self::COMPLETED_ACTION);
    }
}
