<?php
namespace Delnavazan\Platform\Integrations\WhatsAppGroups;

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Integrations\MetaWebhookChallenge;

/**
 * Verified Meta WhatsApp webhook for group lifecycle events.
 *
 * Meta signs the exact body with the app secret. The endpoint never trusts the payload as booking
 * data: it only matches request_id/group_id to the durable confirmation ledger.
 */
final class MetaGroupsWebhookController {
    public const ROUTE_NAMESPACE='delnavazan-platform/v1';
    public const ROUTE='/provider-events/meta-groups';

    public static function register():void{
        register_rest_route(self::ROUTE_NAMESPACE,self::ROUTE,array(
            array('methods'=>'GET','permission_callback'=>'__return_true','callback'=>array(__CLASS__,'verify')),
            array('methods'=>'POST','permission_callback'=>'__return_true','callback'=>array(__CLASS__,'handle')),
        ));
    }

    public static function url():string{
        return function_exists('rest_url')?rest_url(self::ROUTE_NAMESPACE.self::ROUTE):'';
    }

    public static function verify(\WP_REST_Request $request){
        $mode=(string)$request->get_param('hub_mode');
        $token=(string)$request->get_param('hub_verify_token');
        $challenge=$request->get_param('hub_challenge');
        $expected=self::setting('verify_token');
        if($mode!=='subscribe'||$expected===''||!hash_equals($expected,$token)||!MetaWebhookChallenge::valid($challenge))return new \WP_REST_Response(array('status'=>'forbidden'),403);
        // Meta expects the challenge as raw text, not as a JSON string. Returning it through the
        // REST serializer would emit `"<challenge>"` with JSON quotes and fail verification.
        if(!headers_sent()){
            status_header(200);
            header('X-Content-Type-Options: nosniff');
            header('Content-Type: text/plain; charset=utf-8');
            echo (string)$challenge;
            exit;
        }
        return new \WP_REST_Response((string)$challenge,200);
    }

    public static function handle(\WP_REST_Request $request){
        $raw=(string)$request->get_body();
        $headers=(array)$request->get_headers();$signature='';
        foreach($headers as $name=>$value){
            if(strtolower(str_replace('_','-',(string)$name))==='x-hub-signature-256')$signature=is_array($value)?(string)reset($value):(string)$value;
        }
        $secret=self::setting('app_secret');
        if($secret===''||!str_starts_with($signature,'sha256=')||!hash_equals('sha256='.hash_hmac('sha256',$raw,$secret),$signature)){
            return self::response('signature_rejected',401);
        }
        $payload=json_decode($raw,true);
        if(!is_array($payload)||(string)($payload['object']??'')!=='whatsapp_business_account')return self::response('payload_rejected',400);
        $service=new WhatsAppBookingGroupService();$applied=0;
        try{
            foreach((array)($payload['entry']??array()) as $entry){
                foreach((array)($entry['changes']??array()) as $change){
                    if((string)($change['field']??'')!=='group_lifecycle_update')continue;
                    foreach((array)($change['value']['groups']??array()) as $group){
                        if(!is_array($group))continue;
                        $service->applyLifecycle($group);$applied++;
                    }
                }
            }
        }catch(\Throwable){return self::response('processing_failed',500);}
        return self::response('processed',200,array('groups'=>$applied));
    }

    private static function response(string $status,int $http,array $extra=array()):\WP_REST_Response{
        $response=new \WP_REST_Response(array('status'=>$status)+$extra,$http);
        $response->header('Cache-Control','no-store');
        return $response;
    }
    private static function setting(string $field):string{
        try{return trim((new IntegrationSettingsService())->value('whatsapp',$field));}catch(\Throwable){return '';}
    }
}
