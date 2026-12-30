<?php
require_once dirname(__DIR__).'/src/Core/Application/NotificationTransportPort.php';
require_once dirname(__DIR__).'/src/Core/Application/NotificationCopyPort.php';
require_once dirname(__DIR__).'/src/Core/Application/NotificationTransportRouter.php';
require_once dirname(__DIR__).'/src/Integrations/Notifications/CompositeNotificationTransport.php';
use Delnavazan\Platform\Core\Application\NotificationTransportPort;use Delnavazan\Platform\Core\Application\NotificationCopyPort;use Delnavazan\Platform\Core\Application\NotificationTransportRouter;use Delnavazan\Platform\Integrations\Notifications\CompositeNotificationTransport;
final class P implements NotificationTransportPort{public array $seen=array();public function __construct(private array $r){}public function handoff(array $c):array{$this->seen[]=$c;return $this->r;}}
final class C implements NotificationCopyPort{public function render(int $v,string $ch,string $l,array $p):?array{return array('subject'=>'s','body'=>($ch==='sms'?'sms ':'wa ').($p['name']??''));}}
$wa=new P(array('acknowledged'=>false,'permanent_failure'=>'contact_unusable','provider_attempted'=>true));
$sms=new P(array('acknowledged'=>true,'permanent_failure'=>null));
$bindings=array(array('channel'=>'whatsapp','configured'=>true,'port'=>$wa),array('channel'=>'sms','configured'=>true,'port'=>$sms));
$t=new CompositeNotificationTransport(new NotificationTransportRouter($bindings),new C(),fn($c)=>array('route'=>'mobile','locale'=>'fa-IR','whatsapp_eligible'=>true,'sms_eligible'=>true,'whatsapp'=>'+1','sms'=>'+1'));
$r=$t->handoff(array('template_version_id'=>7,'parameters'=>array('name'=>'ندا'),'notification_key_digest'=>'x','attempt_sequence'=>1,'audience'=>'student','variable_codes'=>array('name')));
if(empty($r['acknowledged'])||count($wa->seen)!==1||count($sms->seen)!==1)throw new RuntimeException('Independent SMS must be handed off even when WhatsApp fails');
if(($sms->seen[0]['body']??'')!=='sms ندا')throw new RuntimeException('Copy must render the SMS channel');
$retry=new P(array('acknowledged'=>false,'permanent_failure'=>null,'ambiguous'=>true));$sms2=new P(array('acknowledged'=>true,'permanent_failure'=>null));
$t3=new CompositeNotificationTransport(new NotificationTransportRouter(array(array('channel'=>'whatsapp','configured'=>true,'port'=>$retry),array('channel'=>'sms','configured'=>true,'port'=>$sms2))),new C(),fn($c)=>array('route'=>'mobile','locale'=>'fa-IR','whatsapp_eligible'=>true,'sms_eligible'=>true,'whatsapp'=>'+1','sms'=>'+1'));
$r3=$t3->handoff(array('template_version_id'=>7,'parameters'=>array('name'=>'ندا')));
if(!array_key_exists('permanent_failure',$r3)||$r3['permanent_failure']!==null||count($sms2->seen)!==1)throw new RuntimeException('Independent SMS must not wait for WhatsApp retry state');
$waSafe=new P(array('acknowledged'=>true,'permanent_failure'=>null));
$safe=new CompositeNotificationTransport(new NotificationTransportRouter(array(array('channel'=>'whatsapp','configured'=>true,'port'=>$waSafe))),new C(),fn($c)=>array('route'=>'mobile','locale'=>'fa-IR','whatsapp_eligible'=>true,'whatsapp'=>'+61400123456'));
$safe->handoff(array('template_version_id'=>7,'parameters'=>array('name'=>'ندا'),'channel'=>'sms','to'=>'+19999999999','subject'=>'unsafe subject','body'=>'unsafe body'));
if(($waSafe->seen[0]['channel']??'')!=='whatsapp'||($waSafe->seen[0]['to']??'')!=='+61400123456'||($waSafe->seen[0]['subject']??'')!=='s'||($waSafe->seen[0]['body']??'')!=='wa ندا')throw new RuntimeException('Resolved channel, recipient, and rendered copy must override untrusted handoff fields');
// ORP-NOT-005: unknown/ambiguous outcomes never become retryable; accepted siblings stay accepted.
$waNoId=new P(array('acknowledged'=>false,'permanent_failure'=>null,'ambiguous'=>true,'provider_outcome'=>'provider_acknowledgement_unconfirmed'));
$onlyWa=new CompositeNotificationTransport(new NotificationTransportRouter(array(array('channel'=>'whatsapp','configured'=>true,'port'=>$waNoId))),new C(),fn($c)=>array('route'=>'mobile','locale'=>'fa-IR','whatsapp_eligible'=>true,'whatsapp'=>'+61400123456'));
$noIdResult=$onlyWa->handoff(array('template_version_id'=>7,'parameters'=>array('name'=>'ندا')));
if(($noIdResult['acknowledged']??true)!==false||(!array_key_exists('permanent_failure',$noIdResult)||$noIdResult['permanent_failure']!==null)||empty($noIdResult['ambiguous'])||empty($noIdResult['channels']['whatsapp']['ambiguous']))throw new RuntimeException('A WhatsApp-only ambiguous response must preserve explicit ambiguity, not become a refusal or retry');
$waAmbiguous=new P(array('acknowledged'=>false,'permanent_failure'=>null,'ambiguous'=>true));
$waSafeAck=new P(array('acknowledged'=>true,'permanent_failure'=>null));
$mixed=new CompositeNotificationTransport(new NotificationTransportRouter(array(array('channel'=>'whatsapp','configured'=>true,'port'=>$waAmbiguous),array('channel'=>'sms','configured'=>true,'port'=>$waSafeAck))),new C(),fn($c)=>array('route'=>'mobile','locale'=>'fa-IR','whatsapp_eligible'=>true,'sms_eligible'=>true,'whatsapp'=>'+1','sms'=>'+1'));
$mixedResult=$mixed->handoff(array('template_version_id'=>7,'parameters'=>array('name'=>'ندا')));
if(empty($mixedResult['acknowledged'])||(!array_key_exists('permanent_failure',$mixedResult)||$mixedResult['permanent_failure']!==null)||empty($mixedResult['ambiguous'])||empty($mixedResult['channels']['whatsapp']['ambiguous'])||empty($mixedResult['channels']['sms']['acknowledged']))throw new RuntimeException('Accepted sibling plus ambiguous leg must stay acknowledged with preserved ambiguity and accepted-channel evidence');
$confirmed=new P(array('acknowledged'=>false,'permanent_failure'=>'send_refused'));
$confirmedT=new CompositeNotificationTransport(new NotificationTransportRouter(array(array('channel'=>'whatsapp','configured'=>true,'port'=>$confirmed))),new C(),fn($c)=>array('route'=>'mobile','locale'=>'fa-IR','whatsapp_eligible'=>true,'whatsapp'=>'+61400123456'));
$confirmedResult=$confirmedT->handoff(array('template_version_id'=>7,'parameters'=>array('name'=>'ندا')));
if(($confirmedResult['permanent_failure']??'')!=='send_refused'||!empty($confirmedResult['ambiguous'])||!empty($confirmedResult['retryable']))throw new RuntimeException('A confirmed refusal must remain terminal refusal');
$preSend=new P(array('acknowledged'=>false,'permanent_failure'=>null,'pre_send_retryable'=>true));
$preSendT=new CompositeNotificationTransport(new NotificationTransportRouter(array(array('channel'=>'whatsapp','configured'=>true,'port'=>$preSend))),new C(),fn($c)=>array('route'=>'mobile','locale'=>'fa-IR','whatsapp_eligible'=>true,'whatsapp'=>'+61400123456'));
$preSendResult=$preSendT->handoff(array('template_version_id'=>7,'parameters'=>array('name'=>'ندا')));
if(!empty($preSendResult['acknowledged'])||(!array_key_exists('permanent_failure',$preSendResult)||$preSendResult['permanent_failure']!==null)||!empty($preSendResult['ambiguous'])||empty($preSendResult['retryable']))throw new RuntimeException('An explicit proven pre-send retry may remain retryable');
echo "Composite notification transport contract passed\n";
