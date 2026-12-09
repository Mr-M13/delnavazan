<?php
namespace Delnavazan\Platform\Integrations\WhatsAppGroups;

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;

/**
 * Minimal Meta WhatsApp Cloud API client for the Groups surface.
 *
 * The existing Telnyx adapter is intentionally untouched: Telnyx exposes no WhatsApp group
 * creation API. Graph credentials are the same WABA fields, but group readiness is a separate
 * explicit switch because Groups requires an Official Business Account.
 */
final class WhatsAppGroupClient {
    public function __construct(private ?IntegrationSettingsService $settings=null){$this->settings??=new IntegrationSettingsService();}

    public function enabled():bool{return $this->value('groups_enabled')==='1';}

    public function configured():bool{
        try{return $this->enabled()&&$this->phoneNumberId()!==''&&$this->token()!=='';}
        catch(\Throwable){return false;}
    }

    /** @return array{ok:bool,request_id:string,group_id:string,invite_link:string,error:string,retryable:bool,http:int} */
    public function createGroup(string $subject,string $description):array{
        $response=$this->request('POST','/groups',array(
            'messaging_product'=>'whatsapp',
            'subject'=>$subject,
            'description'=>$description,
            'join_approval_mode'=>'auto_approve',
        ));
        if(!$response['ok'])return $response;
        $body=$response['body'];
        $response['request_id']=trim((string)($body['request_id']??''));
        $response['group_id']=trim((string)($body['group_id']??$body['id']??''));
        $response['invite_link']=trim((string)($body['invite_link']??''));
        return $response;
    }

    /** Send the approved group-invite template. The provider replaces group_id with the link. */
    public function invite(string $to,string $groupId,string $template,string $language):array{
        $template=trim($template);$language=trim($language);
        if($template===''||$language==='')return $this->failure(0,'invite_template_not_configured',false);
        return $this->request('POST','/messages',array(
            'messaging_product'=>'whatsapp',
            'to'=>$to,
            'type'=>'template',
            'template'=>array(
                'name'=>$template,
                'language'=>array('code'=>$language),
                'components'=>array(array(
                    'type'=>'body',
                    'parameters'=>array(array('type'=>'group_id','group_id'=>$groupId)),
                )),
            ),
        ));
    }

    /** A free-form group message; Meta may refuse it outside the customer-service window. */
    public function welcome(string $groupId,string $text):array{
        return $this->request('POST','/messages',array(
            'messaging_product'=>'whatsapp',
            'recipient_type'=>'group',
            'to'=>$groupId,
            'type'=>'text',
            'text'=>array('body'=>$text,'preview_url'=>false),
        ));
    }

    /** Approved fallback for a group welcome outside the free-form window. */
    public function welcomeTemplate(string $groupId,string $template,string $language,array $parameters=array()):array{
        $template=trim($template);$language=trim($language);
        if($template===''||$language==='')return $this->failure(0,'welcome_template_not_configured',false);
        $body=array('name'=>$template,'language'=>array('code'=>$language));
        if($parameters!==array()){
            $values=array();
            foreach($parameters as $value)$values[]=array('type'=>'text','text'=>(string)$value);
            $body['components']=array(array('type'=>'body','parameters'=>$values));
        }
        return $this->request('POST','/messages',array(
            'messaging_product'=>'whatsapp',
            'recipient_type'=>'group',
            'to'=>$groupId,
            'type'=>'template',
            'template'=>$body,
        ));
    }

    /** @return array{ok:bool,request_id:string,group_id:string,invite_link:string,error:string,retryable:bool,http:int,body:array} */
    private function request(string $method,string $path,array $payload):array{
        if(!$this->configured())return $this->failure(0,'groups_not_configured',false);
        $url='https://graph.facebook.com/'.$this->apiVersion().'/'.$this->phoneNumberId().$path;
        $response=wp_remote_request($url,array(
            'method'=>$method,
            'timeout'=>20,
            'redirection'=>0,
            'headers'=>array('Authorization'=>'Bearer '.$this->token(),'Content-Type'=>'application/json'),
            'body'=>wp_json_encode($payload,JSON_UNESCAPED_SLASHES),
        ));
        if(is_wp_error($response))return $this->failure(0,'transport_error',true);
        $http=(int)wp_remote_retrieve_response_code($response);
        $decoded=json_decode((string)wp_remote_retrieve_body($response),true);
        $body=is_array($decoded)?$decoded:array();
        if($http>=200&&$http<300)return array('ok'=>true,'request_id'=>'','group_id'=>'','invite_link'=>'','error'=>'','retryable'=>false,'http'=>$http,'body'=>$body);
        $error=is_array($body['error']??null)?$body['error']:array();
        $code=(string)($error['code']??$error['error_subcode']??('http_'.$http));
        return $this->failure($http,WhatsAppGroupPolicy::safeError('graph_'.$code),WhatsAppGroupPolicy::retryableHttp($http));
    }

    /** @return array{ok:bool,request_id:string,group_id:string,invite_link:string,error:string,retryable:bool,http:int,body:array} */
    private function failure(int $http,string $code,bool $retryable):array{
        return array('ok'=>false,'request_id'=>'','group_id'=>'','invite_link'=>'','error'=>$code,'retryable'=>$retryable,'http'=>$http,'body'=>array());
    }

    private function apiVersion():string{
        $version=trim($this->value('groups_api_version'));
        return preg_match('/^v[0-9]{1,3}\.[0-9]{1,2}$/D',$version)===1?$version:'v23.0';
    }
    private function phoneNumberId():string{return trim($this->value('phone_number_id'));}
    private function token():string{return trim($this->value('access_token'));}
    private function value(string $field):string{
        try{return trim($this->settings->value('whatsapp',$field));}catch(\Throwable){return '';}
    }
}
