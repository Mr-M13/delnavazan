<?php
namespace Delnavazan\Platform\Integrations\Notifications;

use Delnavazan\Platform\Core\Application\NotificationSupport;

/**
 * Read-only Meta template discovery.
 *
 * This service lists the owner's WABA templates and records only the reviewed names, their Meta
 * status, category and positional body parameter count. It never creates, edits or deletes a provider
 * template, and it never treats a local entry as approval. The returned body is reduced to safe
 * evidence; the access token, recipient data and raw component text are never stored or logged.
 */
final class MetaWhatsAppTemplateDiscoveryService {
    public function __construct(private $settings,private $http=null,private ?MetaWhatsAppConfiguration $configuration=null){
        $this->configuration??=new MetaWhatsAppConfiguration($settings);
    }

    /** @return array{state:string,code:string,listed:int,approved:int,not_created:int,http:int,reason:string} */
    public function refresh():array{
        if(!$this->configuration->sendReady()||$this->configuration->wabaId()===''){
            return array('state'=>'failed','code'=>'meta_configuration_incomplete','listed'=>0,'approved'=>0,'not_created'=>0,'http'=>0,'reason'=>'Meta phone number, access token and business account are required.');
        }
        $url='https://graph.facebook.com/'.$this->configuration->apiVersion().'/'.rawurlencode($this->configuration->wabaId()).'/message_templates?fields=name,status,language,category,components&limit=200';
        $rows=array();$http=200;
        for($page=0;$page<20;$page++){
            $response=$this->get($url,array(
                'timeout'=>20,'redirection'=>0,
                'headers'=>array('Authorization'=>'Bearer '.$this->configuration->accessToken(),'Accept'=>'application/json'),
            ));
            if(is_wp_error($response))return array('state'=>'failed','code'=>'meta_transport_failed','listed'=>0,'approved'=>0,'not_created'=>0,'http'=>0,'reason'=>'The Meta template list could not be reached.');
            $http=(int)wp_remote_retrieve_response_code($response);
            $body=json_decode((string)wp_remote_retrieve_body($response),true);
            if($http<200||$http>=300||!is_array($body)){
                return array('state'=>'failed','code'=>'meta_http_'.$http,'listed'=>0,'approved'=>0,'not_created'=>0,'http'=>$http,'reason'=>'Meta refused the template list request.');
            }
            foreach((array)($body['data']??array()) as $row)if(is_array($row))$rows[]=$row;
            $after=(string)($body['paging']['cursors']['after']??'');
            if(empty($body['paging']['next'])||$after==='')break;
            $url='https://graph.facebook.com/'.$this->configuration->apiVersion().'/'.rawurlencode($this->configuration->wabaId()).'/message_templates?fields=name,status,language,category,components&limit=200&after='.rawurlencode($after);
        }
        $reviewed=array();
        foreach(MetaWhatsAppTemplateRegistry::definitions() as $definition){
            $reviewed[$definition['name'].'|'.$definition['language']]=$definition;
        }
        $evidence=array();$approved=0;$listed=0;
        foreach($rows as $row){
            if(!is_array($row))continue;
            $name=trim((string)($row['name']??''));$language=trim((string)($row['language']??''));
            if(!isset($reviewed[$name.'|'.$language]))continue;
            $listed++;
            $status=strtoupper(trim((string)($row['status']??'')));
            if($status==='APPROVED')$approved++;
            $evidence[$name.'|'.$language]=array(
                'status'=>$status,
                'parameter_count'=>self::parameterCount($row['components']??null),
                'category'=>(string)($row['category']??''),
                'verified_at'=>NotificationSupport::now(),
            );
        }
        (new MetaWhatsAppTemplateAuthority($this->settings))->store($evidence);
        $notCreated=max(0,count($reviewed)-$listed);
        return array('state'=>'refreshed','code'=>'meta_templates_refreshed','listed'=>$listed,'approved'=>$approved,'not_created'=>$notCreated,'http'=>$http,'reason'=>'');
    }

    /** The highest `{{n}}` placeholder in the BODY component; -1 when the body cannot be read. */
    public static function parameterCount($components):int{
        if(!is_array($components))return -1;
        foreach($components as $component){
            if(!is_array($component)||strtoupper((string)($component['type']??''))!=='BODY')continue;
            $text=(string)($component['text']??'');
            if($text==='')return -1;
            if(preg_match_all('/\{\{\s*([0-9]{1,3})\s*\}\}/',$text,$matches)===0)return 0;
            return max(array_map('intval',$matches[1]));
        }
        return -1;
    }

    private function get(string $url,array $args){return is_callable($this->http)?($this->http)($url,$args):wp_remote_get($url,$args);}
}
