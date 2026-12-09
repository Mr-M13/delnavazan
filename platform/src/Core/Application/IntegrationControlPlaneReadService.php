<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\NotificationTransportPort;
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationProviderRepository;
use Delnavazan\Platform\Integrations\GoogleOAuthController;
use Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceOAuthService;
use Delnavazan\Platform\Integrations\Notifications\NotificationRuntimeFactory;
use Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppConfiguration;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateAuthority;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppWebhookController;

/** Secret-free, read-only status projection for the operator integrations control plane. */
final class IntegrationControlPlaneReadService {
    public const READ_CAPABILITY='dzn_view_diagnostics';

    /** @return array<string,mixed> */
    public function report():array{
        if(!current_user_can('manage_options')&&!current_user_can(self::READ_CAPABILITY))throw new \RuntimeException('Unauthorized');
        $bindings=apply_filters('dzn_notification_transport_bindings',array());
        $configuredChannels=array();
        if(is_array($bindings))foreach($bindings as $binding){
            if(!is_array($binding)||empty($binding['configured'])||!isset($binding['channel'],$binding['port']))continue;
            $port=$binding['port'];$channel=(string)$binding['channel'];
            $valid=in_array($channel,array('email','whatsapp','sms'),true)&&$port instanceof NotificationTransportPort;
            if($valid)$configuredChannels[$channel]=true;
        }
        $copy=apply_filters('dzn_notification_copy_definitions',array());
        $notificationRuntime=NotificationRuntimeFactory::configured();
        $settings=new IntegrationSettingsService();
        $meta=new MetaWhatsAppConfiguration($settings);
        $authority=new MetaWhatsAppTemplateAuthority($settings);
        $provider=new NotificationProviderRepository();
        $providerTemplates=self::templateSnapshot($authority);
        $providerEvents=array();$providerRecent=array();$providerMessages=array();$legacyEvents=array();$legacyMessages=array();
        try{$providerEvents=$provider->eventOutcomeCounts('meta');$providerRecent=$provider->recentEvents('meta',10);$providerMessages=$provider->messageCounts('meta');}catch(\Throwable){}
        try{$legacyEvents=$provider->eventOutcomeCounts('telnyx');$legacyMessages=$provider->messageCounts('telnyx');}catch(\Throwable){}
        $notificationLibrary=new NotificationTemplateLibrary();
        $enabledEvents=function(string $channel)use($notificationLibrary):array{
            $out=array();
            foreach(\Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue::events() as $eventKey=>$event){
                if(in_array($channel,(array)($event['channels']??array()),true)&&$notificationLibrary->channelPermitted((string)$eventKey,$channel))$out[]=(string)$eventKey;
            }
            return $out;
        };
        $dispatchActor=(int)get_option(NotificationSystemActor::USER_OPTION,0);
        $dispatchActorValid=$dispatchActor>0&&($user=get_user_by('id',$dispatchActor)) instanceof \WP_User&&user_can($user,NotificationSystemActor::CAPABILITY);
        $googleConfigured=GoogleOAuthController::configured();
        $googleRedirectUri=GoogleWorkspaceOAuthService::callbackUrl();
        if(!is_string($googleRedirectUri)||!str_starts_with($googleRedirectUri,'https://'))$googleRedirectUri='';
        $invitationTransportConfigured=(bool)apply_filters('dzn_teacher_invitation_email_transport_configured',false);

        global $wpdb;
        // Platform tables live beneath the dzn_ namespace. Omitting it makes
        // WordPress query a non-existent wp_platform_outbox table, which turns
        // this read-only diagnostics screen into a blank fatal page.
        $outboxTable=$wpdb->prefix.'dzn_platform_outbox';
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT status,COUNT(*) AS total FROM {$outboxTable} WHERE event_type=%s GROUP BY status",
            'teacher_invitation.delivery_requested'
        ));
        if(!is_array($rows))throw new \RuntimeException('integration_control_plane_read_unavailable');
        $invitationDelivery=array('pending'=>0,'prepared'=>0,'delivered'=>0,'failed'=>0);
        foreach((array)$rows as $row){$state=(string)$row->status;if(array_key_exists($state,$invitationDelivery))$invitationDelivery[$state]=(int)$row->total;}

        $googleProjectionStates=$this->countStates($wpdb->prefix.'dzn_provider_calendar_event_mappings','projection_state');
        $notificationStates=$this->countStates($wpdb->prefix.'dzn_notifications','state');
        $deliveryStates=$this->countStates($wpdb->prefix.'dzn_notification_deliveries','delivery_state');
        return array(
            'email'=>array(
                'invitation_transport'=>function_exists('wp_mail')&&$invitationTransportConfigured?'configured_unverified':'not_configured',
                'invitation_delivery_verified'=>false,
                'notification_binding'=>isset($configuredChannels['email'])?'configured':'not_configured',
                'invitation_outbox'=>$invitationDelivery,
            ),
            'notifications'=>array(
                'runtime'=>$notificationRuntime?'configured':'not_configured',
                'states'=>$notificationStates,
                'delivery_states'=>$deliveryStates,
                'copy_definitions'=>is_array($copy)&&$copy!==array()?'configured':'not_configured',
                'channels'=>array(
                    'email'=>isset($configuredChannels['email'])?'configured':'not_configured',
                    'whatsapp'=>isset($configuredChannels['whatsapp'])?'configured':'not_configured',
                    'sms'=>isset($configuredChannels['sms'])?'configured':'not_configured',
                    'sms_ir'=>(new IntegrationSettingsService())->ready('sms_ir')?'configured':'not_configured',
                ),
            ),
            'google_calendar'=>array(
                'capability'=>'Delnavazan-owned Google Workspace classroom (organizer creates the Meet space)',
                'oauth_client'=> $googleConfigured?'configured':'not_configured',
                'configuration_source'=>'Admin-managed encrypted OAuth client settings, or deployment constants',
                'authorized_redirect_uri'=>$googleRedirectUri!==''?$googleRedirectUri:'unavailable: HTTPS site URL required',
                'test_connection'=>'not_run',
                'organizer_classroom'=>(new GoogleWorkspaceOAuthService())->health(),
                'recording_alerts'=>(new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository())->alerts('open',10),
                'blocked_classrooms'=>(new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository())->blockedClassrooms(10),
                'projection_states'=>$googleProjectionStates,
            ),
            'stripe'=>array(
                'status'=>'see Payment Execution readiness',
                'production_activation'=>'disabled by this control plane',
            ),
            'meta_whatsapp'=>array(
                'configuration'=>array(
                    'app_id_present'=>$meta->appId()!=='',
                    'business_account_present'=>$meta->wabaId()!=='',
                    'phone_number_present'=>$meta->phoneNumberId()!=='',
                    'access_token_present'=>$meta->accessToken()!=='',
                    'app_secret_present'=>$meta->appSecret()!=='',
                    'verify_token_present'=>$meta->verifyToken()!=='',
                    'graph_api_version'=>$meta->apiVersion(),
                    'ready'=>$meta->ready()?'configured':'not_configured',
                ),
                'templates'=>$providerTemplates['counts'],
                'template_inventory'=>$providerTemplates['templates'],
                'webhook'=>array(
                    'url'=>MetaWhatsAppWebhookController::url(),
                    'signature'=>$meta->webhookReady()?'configured':'not_configured',
                    'receipts'=>$providerEvents,
                    'recent_receipts'=>$providerRecent,
                ),
                'messages'=>$providerMessages,
                'historical_telnyx'=>array(
                    'label'=>'Retained historical evidence only; no live sending path or credentials',
                    'receipts'=>$legacyEvents,
                    'messages'=>$legacyMessages,
                ),
            ),
            'sms'=>array(
                'provider'=>'sms_ir',
                'binding'=>$settings->ready('sms_ir')?'configured':'not_configured',
                'verified'=>$settings->verified('sms_ir')?'verified':'unverified',
                'teacher_route'=>'sms_ir',
            ),
            'routing'=>array(
                'copy_definitions'=>is_array($copy)&&$copy!==array()?'configured':'not_configured',
                'dispatch_actor'=>$dispatchActorValid?'configured':'not_configured',
                'student_route_filter'=>has_filter('dzn_notification_student_route')?'configured':'not_configured',
                'student_consent_filter'=>has_filter('dzn_notification_student_opted_in')?'configured':'not_configured',
                'student_guardian_filter'=>has_filter('dzn_notification_student_guardian_authority')?'configured':'not_configured',
                'whatsapp_allowlist'=>MetaWhatsAppTemplateRegistry::allowlist(),
                'whatsapp_enabled_events'=>$enabledEvents('whatsapp'),
                'sms_enabled_events'=>$enabledEvents('sms'),
            ),
            'meta_pixel'=>\Delnavazan\Platform\Integrations\MetaPixel::status(),
            'generated_at'=>current_time('mysql',true),
        );
    }
    /** @return array{counts:array<string,int>,templates:array<int,array<string,mixed>>} */
    private static function templateSnapshot(MetaWhatsAppTemplateAuthority $authority):array{
        $counts=array('approved'=>0,'pending'=>0,'rejected'=>0,'not_created'=>0,'contract_mismatch'=>0,'mapped'=>0);
        $templates=array();
        foreach(MetaWhatsAppTemplateRegistry::definitions() as $definition){
            $resolved=$authority->resolve($definition['event_key'],$definition['locale']);
            if($resolved['state']===MetaWhatsAppTemplateAuthority::MAPPED){$counts['approved']++;$counts['mapped']++;}
            elseif($resolved['state']===MetaWhatsAppTemplateAuthority::NOT_CREATED)$counts['not_created']++;
            elseif($resolved['state']===MetaWhatsAppTemplateAuthority::CONTRACT_MISMATCH)$counts['contract_mismatch']++;
            elseif($resolved['state']===MetaWhatsAppTemplateAuthority::REJECTED)$counts['rejected']++;
            else $counts['pending']++;
            $templates[]=array('event_key'=>$definition['event_key'],'name'=>$definition['name'],'language'=>$definition['language'],'state'=>$resolved['state'],'reason'=>$resolved['reason']);
        }
        return array('counts'=>$counts,'templates'=>$templates);
    }
    /** Safe aggregate only: no recipients, content, provider reference, or credential values. */
    private function countStates(string $table,string $column):array{global $wpdb;$rows=$wpdb->get_results("SELECT {$column} AS state,COUNT(*) AS total FROM {$table} GROUP BY {$column}");if(!is_array($rows))throw new \RuntimeException('integration_control_plane_read_unavailable');$out=array();foreach($rows as $row)$out[(string)$row->state]=(int)$row->total;return $out;}
}
