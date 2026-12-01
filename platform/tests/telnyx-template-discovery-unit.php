<?php
$root=dirname(__DIR__);
$GLOBALS['wpdb']=(object)array('prefix'=>'wp_');
function is_wp_error($value):bool{return false;}
function wp_remote_retrieve_response_code($value):int{return (int)$value['code'];}
function wp_remote_retrieve_body($value):string{return (string)$value['body'];}
require_once $root.'/src/Core/Application/NotificationSupport.php';
require_once $root.'/src/Core/Support/Identifier.php';
require_once $root.'/src/Core/Infrastructure/Repository/NotificationProviderRepository.php';
require_once $root.'/src/Integrations/Notifications/NotificationCatalogue.php';
require_once $root.'/src/Integrations/Notifications/TelnyxTemplateRegistry.php';
require_once $root.'/src/Integrations/Notifications/TelnyxTemplateDiscoveryService.php';
use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationProviderRepository;
use Delnavazan\Platform\Integrations\Notifications\TelnyxTemplateDiscoveryService;
class DznDiscoverySettings {public function value(string $provider,string $field):string{return $provider==='sms'&&$field==='api_key'?'test-key':($provider==='whatsapp'&&$field==='waba_id'?'1421107699354690':'');}}
$pages=array(
    1=>array('data'=>array(array('id'=>'uuid-1','template_id'=>'meta-1','name'=>'delnavazan_class_cancelled_v2_fa','language'=>'fa','category'=>'UTILITY','status'=>'APPROVED','components'=>array(array('type'=>'BODY','text'=>'سلام {{1}} {{2}} {{3}} {{4}} {{5}}')))),'meta'=>array('total_pages'=>2)),
    2=>array('data'=>array(array('id'=>'uuid-2','template_id'=>'meta-2','name'=>'dzn_unmapped_template','language'=>'fa','category'=>'UTILITY','status'=>'PENDING','components'=>array(array('type'=>'BODY','text'=>'x'))),array('id'=>'uuid-3','template_id'=>'meta-3','name'=>'delnavazan_payment_due_v2_fa','language'=>'fa','category'=>'UTILITY','status'=>'APPROVED','components'=>array(array('type'=>'BODY','text'=>'{{1}} {{2}} {{3}} {{4}} {{5}}')))),'meta'=>array('total_pages'=>2)),
);
$http=function(string $url,array $args)use($pages){preg_match('/page\[number\]=(\d+)/',$url,$m);$page=(int)($m[1]??1);return array('code'=>200,'body'=>json_encode($pages[$page]??array('data'=>array(),'meta'=>array('total_pages'=>2))));};
$service=new TelnyxTemplateDiscoveryService(new DznDiscoverySettings(),$http);
$result=$service->discover();
if(!$result['ok']||count($result['templates'])!==3)throw new RuntimeException('template discovery pagination failed');
$approved=$result['templates'][0];$unmapped=$result['templates'][1];
if($approved['event_key']!=='lesson.cancelled.student'||!$approved['variable_contract_matches']||$approved['status']!=='APPROVED')throw new RuntimeException('approved template mapping failed');
if($approved['template_text']!=='سلام {{1}} {{2}} {{3}} {{4}} {{5}}')throw new RuntimeException('approved provider template text must be captured');
if($unmapped['event_key']!==null||$unmapped['status']!=='PENDING')throw new RuntimeException('unknown template must stay unmapped');
if($unmapped['template_text']!=='x')throw new RuntimeException('unmapped provider template text must be captured');
$payment=$result['templates'][2];if($payment['event_key']!=='renewal.manual_payment_required.student'||!$payment['variable_contract_matches'])throw new RuntimeException('a provider template whose variables are in the catalogue must map');
$missing=new TelnyxTemplateDiscoveryService(new DznDiscoverySettings(),$http);
$reflection=new ReflectionMethod($missing,'waba');
if($reflection->invoke($missing)!=='1421107699354690')throw new RuntimeException('WABA resolution failed');

/* Sync is the write path. A stored record the provider no longer returns (a retired template that
 * the reviewed prune workflow deleted at Telnyx) must lose its event claim, otherwise it keeps
 * competing for that event and the event reads as ambiguous forever. */
final class DznDiscoveryRepository extends NotificationProviderRepository {
    /** @var array<int,array> */public array $upserts=array();
    /** @var int[] */public array $cleared=array();
    /** @param object[] $stored */
    public function __construct(private array $stored){}
    public function upsertTemplate(array $data):void{$this->upserts[]=$data;}
    public function templates(string $provider='telnyx'):array{return $this->stored;}
    public function clearTemplateMapping(int $id,string $now):void{$this->cleared[]=$id;}
}
$stored=array(
    (object)array('id'=>41,'provider'=>'telnyx','template_name'=>'delnavazan_intro_confirmed_v2_fa','language'=>'fa','status'=>'APPROVED','category'=>'UTILITY','event_key'=>'booking.confirmed.student','audience'=>'student','variable_order'=>'name,course,teacher,when,portal_url'),
    (object)array('id'=>42,'provider'=>'telnyx','template_name'=>'dzn_unmapped_template','language'=>'fa','status'=>'PENDING','category'=>'UTILITY','event_key'=>'','audience'=>'','variable_order'=>''),
    (object)array('id'=>43,'provider'=>'telnyx','template_name'=>'delnavazan_class_cancelled_v2_fa','language'=>'fa','status'=>'APPROVED','category'=>'UTILITY','event_key'=>'lesson.cancelled.student','audience'=>'student','variable_order'=>'name,course,teacher,when,portal_url'),
);
$repository=new DznDiscoveryRepository($stored);
$syncResult=(new TelnyxTemplateDiscoveryService(new DznDiscoverySettings(),$http,$repository))->sync();
if(!$syncResult['ok']||$syncResult['discovered']!==3||$syncResult['mapped']!==2)throw new RuntimeException('provider sync did not record the discovered catalogue');
if(count($repository->upserts)!==3)throw new RuntimeException('provider sync must persist every discovered template');
if($repository->cleared!==array(41))throw new RuntimeException('only a record missing from the provider may lose its event claim');
/* A response without pagination metadata cannot prove the catalogue is complete, so it must not
 * unlink anything: a partial page would otherwise drop the event claim of a real template. */
$partial=function(string $url,array $args):array{return array('code'=>200,'body'=>json_encode(array('data'=>array(array('id'=>'uuid-9','template_id'=>'meta-9','name'=>'dzn_unmapped_template','language'=>'fa','category'=>'UTILITY','status'=>'PENDING','components'=>array(array('type'=>'BODY','text'=>'x')))))));};
$guarded=new DznDiscoveryRepository($stored);
$guardedResult=(new TelnyxTemplateDiscoveryService(new DznDiscoverySettings(),$partial,$guarded))->sync();
if(!$guardedResult['ok']||(int)$guardedResult['cleared']!==0||$guarded->cleared!==array())throw new RuntimeException('a discovery without pagination metadata must not unlink stored records');
echo "Telnyx template discovery unit passed\n";
