<?php
namespace Delnavazan\Platform\Integrations\Notifications;

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Integrations\MetaWebhookChallenge;

/**
 * The public Meta WhatsApp Cloud API webhook.
 *
 * GET is the subscription handshake; POST is an HMAC-signed provider event over the exact raw body.
 * The separate `/provider-events/meta-groups` route remains untouched. No cookie, nonce or capability
 * is consulted: the provider signature is the entire trust decision.
 */
final class MetaWhatsAppWebhookController {
    public const ROUTE_NAMESPACE='delnavazan-platform/v1';
    public const ROUTE='/provider-events/meta';
    public static function register():void{
        register_rest_route(self::ROUTE_NAMESPACE,self::ROUTE,array(
            array('methods'=>'GET','permission_callback'=>'__return_true','callback'=>array(__CLASS__,'verify')),
            array('methods'=>'POST','permission_callback'=>'__return_true','callback'=>array(__CLASS__,'handle')),
        ));
    }
    public static function url():string{return function_exists('rest_url')?rest_url(self::ROUTE_NAMESPACE.self::ROUTE):'';}

    public static function verify(\WP_REST_Request $request){
        $mode=(string)$request->get_param('hub_mode');
        $token=(string)$request->get_param('hub_verify_token');
        $challenge=$request->get_param('hub_challenge');
        $settings=new IntegrationSettingsService();
        $expected=(new MetaWhatsAppConfiguration($settings))->verifyToken();
        if($mode!=='subscribe'||$expected===''||!hash_equals($expected,$token)||!MetaWebhookChallenge::valid($challenge)){
            return new \WP_REST_Response(array('status'=>'verification_failed'),403);
        }
        status_header(200);
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: text/plain; charset=utf-8');
        echo (string)$challenge;
        exit;
    }

    public static function handle(\WP_REST_Request $request){
        $rawBody=(string)$request->get_body();
        $headers=array();
        foreach((array)$request->get_headers() as $name=>$value)$headers[str_replace('_','-',strtolower((string)$name))]=is_array($value)?(string)reset($value):(string)$value;
        try{
            $settings=new IntegrationSettingsService();
            $result=MetaWhatsAppWebhookService::fromSettings($settings)->receive($rawBody,$headers,time());
            $status=(int)$result['http'];$outcome=(string)$result['outcome'];
        }catch(\Throwable $error){
            $status=500;$outcome='processing_failed';
        }
        $response=new \WP_REST_Response(array('status'=>$outcome),$status);
        $response->header('Cache-Control','no-store');
        return $response;
    }
}
