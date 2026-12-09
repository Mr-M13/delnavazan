<?php
$root=dirname(__DIR__);
$GLOBALS['dzn_options']=array();
function get_option(string $key,$default=false){return array_key_exists($key,$GLOBALS['dzn_options'])?$GLOBALS['dzn_options'][$key]:$default;}
function update_option(string $key,$value,bool $autoload=true):bool{$GLOBALS['dzn_options'][$key]=$value;return true;}
function delete_option(string $key):bool{unset($GLOBALS['dzn_options'][$key]);return true;}
function is_wp_error($value):bool{return false;}
function wp_remote_retrieve_response_code($value):int{return (int)$value['code'];}
function wp_remote_retrieve_body($value):string{return (string)$value['body'];}
require_once $root.'/src/Core/Application/NotificationSupport.php';
require_once $root.'/src/Core/Support/Identifier.php';
require_once $root.'/src/Integrations/Notifications/NotificationCatalogue.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppTemplateAuthority.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppConfiguration.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppTemplateDiscoveryService.php';
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateDiscoveryService;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;
final class DznMetaDiscoverySettings {
    public function value(string $provider,string $field):string{return match($field){'app_id'=>'123','business_account_id'=>'1421107699354690','phone_number_id'=>'987654321','access_token'=>'token','app_secret'=>'secret','verify_token'=>'verify','graph_api_version'=>'v23.0',default=>''};}
}
$templates=array();
foreach(MetaWhatsAppTemplateRegistry::definitions() as $definition){
    $body='';for($i=1;$i<=count($definition['variable_order']);$i++)$body.=' {{'.$i.'}}';
    $templates[]=array('name'=>$definition['name'],'language'=>$definition['language'],'category'=>$definition['category'],'status'=>$definition['event_key']==='post_intro.survey.student'?'PENDING':'APPROVED','components'=>array(array('type'=>'BODY','text'=>$body.' پایان')));
}
$templates[]=array('name'=>'dzn_unreviewed_announcement','language'=>'fa','category'=>'MARKETING','status'=>'APPROVED','components'=>array(array('type'=>'BODY','text'=>'{{1}}')));
$http=function(string $url,array $args)use($templates){if(!str_contains($url,'graph.facebook.com/v23.0/1421107699354690/message_templates'))throw new RuntimeException('discovery must call the Meta WABA template endpoint');return array('code'=>200,'body'=>json_encode(array('data'=>$templates)));};
$result=(new MetaWhatsAppTemplateDiscoveryService(new DznMetaDiscoverySettings(),$http))->refresh();
if($result['state']!=='refreshed'||$result['listed']!==20||$result['approved']!==18||$result['not_created']!==0)throw new RuntimeException('Meta discovery counts failed: '.json_encode($result));
$authority=new \Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateAuthority();
if($authority->resolve('lesson.reminder.student','fa-IR')['state']!==\Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateAuthority::MAPPED)throw new RuntimeException('approved Meta row did not map');
if($authority->resolve('post_intro.survey.student','fa-IR')['state']!==\Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateAuthority::NOT_APPROVED)throw new RuntimeException('pending Meta row must fail closed');
if($authority->resolve('booking.submitted.admin','en')['state']!==\Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateAuthority::MAPPED)throw new RuntimeException('English reviewed row did not map');
if(MetaWhatsAppTemplateDiscoveryService::parameterCount(array(array('type'=>'BODY','text'=>'سلام {{1}} {{2}} پایان')))!==2)throw new RuntimeException('body parameter count failed');
if(MetaWhatsAppTemplateDiscoveryService::parameterCount(array(array('type'=>'BODY','text'=>'بدون پارامتر')))!==0)throw new RuntimeException('static body must count zero parameters');
$missing=array_values(array_filter($templates,static fn(array $t):bool=>!str_starts_with((string)$t['name'],'dzn_class_reminder_student')));
$missingHttp=function(string $url,array $args)use($missing):array{return array('code'=>200,'body'=>json_encode(array('data'=>$missing)));};
$second=(new MetaWhatsAppTemplateDiscoveryService(new DznMetaDiscoverySettings(),$missingHttp))->refresh();
if($second['not_created']!==2)throw new RuntimeException('a reviewed template missing at Meta must be reported as not created');
echo "Meta WhatsApp template discovery unit passed\n";
