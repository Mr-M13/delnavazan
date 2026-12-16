<?php
$root=dirname(__DIR__);
$repo=dirname($root);
$read=static fn(string $path):string=>(string)file_get_contents($path);
$fail=static function(string $name,bool $ok):void{if(!$ok)throw new RuntimeException('Meta WhatsApp integration contract failed: '.$name);};

$plugin=$read($root.'/delnavazan-platform.php');
$bindings=$read($root.'/src/Integrations/Notifications/NotificationProviderBindings.php');
$router=$read($root.'/src/Core/Application/NotificationTransportRouter.php');
$routing=$read($root.'/src/Core/Application/SmsProviderRoutingPolicy.php');
$catalogue=$read($root.'/src/Integrations/Notifications/NotificationCatalogue.php');
$policy=$read($root.'/src/Integrations/Notifications/NotificationChannelPolicy.php');
$registry=$read($root.'/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php');
$authority=$read($root.'/src/Integrations/Notifications/MetaWhatsAppTemplateAuthority.php');
$configuration=$read($root.'/src/Integrations/Notifications/MetaWhatsAppConfiguration.php');
$adapter=$read($root.'/src/Integrations/MetaWhatsAppAdapter.php');
$webhook=$read($root.'/src/Integrations/Notifications/MetaWhatsAppWebhookController.php');
$service=$read($root.'/src/Integrations/Notifications/MetaWhatsAppWebhookService.php');
$event=$read($root.'/src/Integrations/Notifications/MetaWhatsAppWebhookEvent.php');
$signature=$read($root.'/src/Integrations/Notifications/MetaWhatsAppWebhookSignature.php');
$settings=$read($root.'/src/Core/Application/IntegrationSettingsService.php');
$repository=$read($root.'/src/Core/Infrastructure/Repository/NotificationProviderRepository.php');
$renewal=$read($root.'/src/Integrations/RenewalReminderWorker.php');
$allocation=$read($root.'/src/Integrations/BookingAllocationNotificationWorker.php');
$attendance=$read($root.'/src/Core/Application/CanonicalAttendanceNotificationService.php');
$lifecycle=$read($root.'/src/Core/Application/LessonLifecycleNotificationService.php');
$admin=$read($root.'/src/Admin/Controller/IntegrationControlPlaneController.php');
$notificationAdmin=$read($root.'/src/Admin/Controller/NotificationManagementController.php');
$groups=$read($root.'/src/Integrations/WhatsAppGroups/MetaGroupsWebhookController.php');
$migration=$read($root.'/src/Core/Infrastructure/Migration/Migrator.php');

$fail('the Meta message webhook is registered',str_contains($plugin,'MetaWhatsAppWebhookController')&&str_contains($plugin,"'register'"));
$fail('the separate Meta groups webhook remains registered',str_contains($plugin,'MetaGroupsWebhookController')&&str_contains($plugin,"'register'"));
$fail('the retired Telnyx webhook is not registered',!str_contains($plugin,'TelnyxWebhookController'));
$fail('bindings contain only SMS.ir and Meta WhatsApp',!str_contains($bindings,'Telnyx')&&str_contains($bindings,"'provider'=>'sms_ir'")&&str_contains($bindings,"'provider'=>'meta'")&&str_contains($bindings,'MetaWhatsAppConfiguration'));
$fail('the canonical router resolves SMS default to SMS.ir',str_contains($router,"'sms_ir'")&&!str_contains($router,'telnyx'));
$fail('SMS routing is SMS.ir or Off only',str_contains($routing,"'iran'=>'sms_ir'")&&str_contains($routing,"'international'=>'sms_ir'")&&!str_contains($routing,"'telnyx'=>")&&str_contains($routing,"array('sms_ir','off')"));
$fail('the catalogue owns a closed WhatsApp allowlist',str_contains($catalogue,'function whatsappAllowed')&&str_contains($catalogue,'MetaWhatsAppTemplateRegistry::allowlisted'));
$fail('channel policy refuses WhatsApp outside the allowlist',str_contains($policy,'whatsappAllowed')&&str_contains($policy,"'whatsapp'"));
$fail('the Meta registry is exactly the reviewed twelve events',str_contains($registry,'private const EVENTS=array(')&&substr_count($registry,".student'=>array(")>=11&&str_contains($registry,"'booking.submitted.admin'=>array("));
$fail('the Meta registry has positional variable orders',str_contains($registry,'variable_order')&&str_contains($registry,'function definitions'));
$fail('Meta approval is external evidence, not a local mapping',str_contains($authority,'OPTION=')&&str_contains($authority,'MAPPED')&&str_contains($authority,"'APPROVED'")&&str_contains($authority,'CONTRACT_MISMATCH'));
$fail('Meta configuration is Meta-only and version-safe',str_contains($configuration,'graph_api_version')&&str_contains($configuration,'preg_match')&&!str_contains($configuration,'telnyx')&&!str_contains($configuration,'TELNYX'));
$fail('the adapter uses the Cloud API message endpoint',str_contains($adapter,'https://graph.facebook.com/')&&str_contains($adapter,'/messages')&&str_contains($adapter,'Authorization'));
$fail('the adapter sends approved template components only',str_contains($adapter,'messaging_product')&&str_contains($adapter,"'type'=>'template'")&&str_contains($adapter,"'type'=>'body'")&&str_contains($adapter,"'type'=>'text'"));
$fail('the adapter enforces the allowlist and approval state',str_contains($adapter,'MetaWhatsAppTemplateRegistry::allowlisted')&&str_contains($adapter,'MetaWhatsAppTemplateAuthority::MAPPED'));
$fail('the adapter never falls back to another channel',!str_contains($adapter,'SmsIrAdapter')&&!str_contains($adapter,'DelnavazanEmailRenderer'));
$fail('provider failures are bounded and redacted',str_contains($adapter,'providerError')&&str_contains($adapter,"'[email]'")&&str_contains($adapter,"'[number]'")&&str_contains($adapter,'permanentFailure'));
$fail('the webhook checks the raw-body Meta signature',str_contains($signature,'x-hub-signature-256')&&str_contains($signature,'hash_hmac')&&str_contains($signature,'hash_equals'));
$fail('the webhook subscription handshake uses the stored verify token',str_contains($webhook,'hub_mode')&&str_contains($webhook,'hub_verify_token')&&str_contains($webhook,'hash_equals')&&str_contains($webhook,'hub_challenge'));
$fail('both Meta verification handshakes bound the echoed challenge',str_contains($webhook,'MetaWebhookChallenge::valid')&&str_contains($groups,'MetaWebhookChallenge::valid')&&strpos($webhook,'MetaWebhookChallenge::valid')<strpos($webhook,'echo (string)$challenge')&&strpos($groups,'MetaWebhookChallenge::valid')<strpos($groups,'echo (string)$challenge'));
$fail('both Meta verification handshakes emit nosniff',str_contains($webhook,'X-Content-Type-Options: nosniff')&&str_contains($groups,'X-Content-Type-Options: nosniff'));
$fail('the webhook route is separate from the groups route',str_contains($webhook,"'/provider-events/meta'")&&str_contains($groups,"'/provider-events/meta-groups'"));
$fail('the webhook verifies before parsing',strpos($service,'signature->verify')<strpos($service,'normalise'));
$fail('the webhook is idempotent by event digest',str_contains($service,'event_reference_digest')&&str_contains($service,'incrementReplay')&&str_contains($service,'terminal'));
$fail('delivery facts use the existing monotonic evidence service',str_contains($service,'NotificationDeliveryEvidenceService')&&str_contains($service,'provider_fact_digest')&&str_contains($service,'delivery_regression'));
$fail('inbound STOP is purpose-wide provider suppression',str_contains($service,"'purpose'=>'*'")&&str_contains($service,'provider_stop')&&str_contains($service,'suppressFromVerifiedProvider'));
$fail('non-STOP inbound text is offered to the absence handler',str_contains($service,'InboundWhatsAppReplyHandler')&&str_contains($service,'WhatsAppAbsenceReplyService'));
$fail('the webhook never sends a message',!str_contains($service,'wp_remote_post')&&!str_contains($webhook,'wp_remote_post'));
$fail('the Meta event parser handles message and status batches',str_contains($event,"'messages'")&&str_contains($event,"'statuses'")&&str_contains($event,"'whatsapp_business_account'"));
$fail('the Meta event parser recognises STOP in both languages',str_contains($event,'STOP')&&str_contains($event,'لغو')&&str_contains($event,'توقف'));
$fail('Meta settings are encrypted-at-rest and Meta-only',str_contains($settings,"'whatsapp'=>array(")&&str_contains($settings,"'access_token'=>'secret'")&&str_contains($settings,"'app_secret'=>'secret'")&&str_contains($settings,"'verify_token'=>'secret'")&&str_contains($settings,"'graph_api_version'=>'text'")&&!str_contains($settings,"'sms'=>array(\n            'messaging_profile_id'"));
$fail('provider evidence is provider-tagged and history-preserving',str_contains($repository,"provider")&&str_contains($repository,"'meta'")&&str_contains($migration,'telnyx_messages')&&!str_contains($migration,'DROP TABLE'));
$fail('renewal reminders are date-based at 14, 7 and 0 days',str_contains($renewal,"14=>'renewal.reminder_14d.student'")&&str_contains($renewal,"7=>'renewal.reminder_7d.student'")&&str_contains($renewal,"0=>'renewal.reminder_due.student'")&&str_contains($renewal,'intervalForTerm'));
$fail('renewal WhatsApp uses the Meta adapter',str_contains($renewal,'MetaWhatsAppAdapter')&&str_contains($renewal,'MetaWhatsAppConfiguration')&&!str_contains($renewal,'Telnyx'));
$fail('the retired payment/refund notification service is removed and unregistered', !is_file($root.'/src/Core/Application/PaymentRefundNotificationService.php') && !str_contains($plugin,'PaymentRefundNotificationService'));
$fail('teacher SMS producers use SMS.ir only',!str_contains($allocation,'Telnyx')&&!str_contains($attendance,'Telnyx')&&str_contains($allocation,'SmsIrAdapter')&&str_contains($attendance,'SmsIrAdapter'));
$fail('lesson lifecycle teacher SMS uses SMS.ir only',!str_contains($lifecycle,'Telnyx')&&str_contains($lifecycle,'SmsIrAdapter'));
$fail('admin exposes Meta refresh and no Telnyx actions',str_contains($admin,'MetaWhatsAppTemplateDiscoveryService')&&str_contains($admin,'dzn_meta_whatsapp_template_refresh')&&!str_contains($admin,'Telnyx'));
$fail('notification admin exposes Meta provider evidence only',str_contains($notificationAdmin,'MetaWhatsAppTemplateAuthority')&&!str_contains($notificationAdmin,'Telnyx'));

require_once $root.'/src/Integrations/Notifications/NotificationCatalogue.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $root.'/src/Integrations/MetaWebhookChallenge.php';
use Delnavazan\Platform\Integrations\MetaWebhookChallenge;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
$fail('the webhook challenge accepts a provider numeric token',MetaWebhookChallenge::valid('1158201444'));
$fail('the webhook challenge accepts a token at the byte cap',MetaWebhookChallenge::valid(str_repeat('a',256)));
$fail('the webhook challenge rejects empty, overlong, control, invalid UTF-8 and non-string values',!MetaWebhookChallenge::valid('')&&!MetaWebhookChallenge::valid(str_repeat('a',257))&&!MetaWebhookChallenge::valid("a\nb")&&!MetaWebhookChallenge::valid("\xC3\x28")&&!MetaWebhookChallenge::valid(null)&&!MetaWebhookChallenge::valid(array('x')));
$allow=MetaWhatsAppTemplateRegistry::allowlist();
if(count($allow)!==12)throw new RuntimeException('Meta WhatsApp integration contract failed: the allowlist must contain exactly twelve events');
foreach(array('booking.confirmed.student','booking.intro_reminder.student','post_intro.invitation.student','post_intro.survey.student','lesson.reminder.student','renewal.reminder_14d.student','renewal.reminder_7d.student','renewal.reminder_due.student','renewal.term_lapsed.student','booking.submitted.admin','booking.no_match.student','booking.waiting_list_match_found.student') as $eventKey){
    if(!in_array($eventKey,$allow,true))throw new RuntimeException('Meta WhatsApp integration contract failed: missing allowlisted event '.$eventKey);
    $declared=NotificationCatalogue::variables($eventKey);
    $order=MetaWhatsAppTemplateRegistry::variableOrder($eventKey);
    if($order===array()||array_diff($order,$declared)!==array())throw new RuntimeException('Meta WhatsApp integration contract failed: registry variable order is not declared for '.$eventKey);
}
foreach(array('payment.failed.student','payment.recovered.student','refund.review_required.student','refund.resolved.student','post_intro.activated.student') as $eventKey){
    if(NotificationCatalogue::get($eventKey)!==null)throw new RuntimeException('Meta WhatsApp integration contract failed: retired event is still in the catalogue: '.$eventKey);
    if(NotificationCatalogue::producesMobileChannel($eventKey,'whatsapp'))throw new RuntimeException('Meta WhatsApp integration contract failed: retired event still produces WhatsApp: '.$eventKey);
}
foreach(array('booking.new.teacher','lesson.cancelled.teacher','booking.cancelled.teacher','reschedule.change.rejected.teacher','reschedule.replacement.rejected.teacher','attendance.absence_reported.teacher') as $eventKey){
    if(MetaWhatsAppTemplateRegistry::allowlisted($eventKey))throw new RuntimeException('Meta WhatsApp integration contract failed: disallowed event is on the WhatsApp allowlist: '.$eventKey);
    if(NotificationCatalogue::get($eventKey)===null)throw new RuntimeException('Meta WhatsApp integration contract failed: retained event missing from catalogue: '.$eventKey);
    if(NotificationCatalogue::whatsappAllowed($eventKey))throw new RuntimeException('Meta WhatsApp integration contract failed: retained teacher event must not allow WhatsApp: '.$eventKey);
    if(NotificationCatalogue::producesMobileChannel($eventKey,'whatsapp'))throw new RuntimeException('Meta WhatsApp integration contract failed: retained teacher event must not produce WhatsApp: '.$eventKey);
}
if(!NotificationCatalogue::producesMobileChannel('renewal.reminder_due.student','whatsapp'))throw new RuntimeException('Meta WhatsApp integration contract failed: due-today renewal has no WhatsApp producer');

$manifest=json_decode((string)file_get_contents($repo.'/deployment/notifications/meta-whatsapp-templates.json'),true);
$fail('the reviewed Meta template manifest exists',is_array($manifest)&&is_array($manifest['templates']??null));
$fail('manifest provider is Meta Cloud API',(string)($manifest['provider']??'')==='meta_whatsapp_cloud');
$fail('manifest graph version is pinned',(string)($manifest['graph_api_version']??'')==='v23.0');
$fail('manifest contains every reviewed locale contract',count((array)$manifest['templates'])===24);
$seen=array();
foreach((array)$manifest['templates'] as $template){
    $name=(string)($template['name']??'');$eventKey=(string)($template['event_key']??'');$locale=(string)($template['locale']??'');$language=(string)($template['language']??'');
    $fail('manifest template name/event/locale are complete: '.$name,$name!==''&&$eventKey!==''&&$locale!==''&&$language!=='');
    if(isset($seen[$name.'|'.$language]))throw new RuntimeException('Meta WhatsApp integration contract failed: duplicate manifest name/language '.$name.' '.$language);
    $seen[$name.'|'.$language]=$eventKey;
    if($name!==MetaWhatsAppTemplateRegistry::nameForEvent($eventKey,$locale))throw new RuntimeException('Meta WhatsApp integration contract failed: manifest/registry name mismatch for '.$name);
    if($language!==MetaWhatsAppTemplateRegistry::language($locale))throw new RuntimeException('Meta WhatsApp integration contract failed: manifest/registry language mismatch for '.$name);
    if(!in_array($eventKey,$allow,true))throw new RuntimeException('Meta WhatsApp integration contract failed: manifest event is not allowlisted: '.$eventKey);
    if((string)($template['review_state']??'')!=='reviewed'||(string)($template['copy_owner']??'')===''||(string)($template['reviewed_at']??'')==='')throw new RuntimeException('Meta WhatsApp integration contract failed: manifest copy review is incomplete for '.$name);
    $variables=array_values((array)($template['variable_order']??array()));
    if($variables!==MetaWhatsAppTemplateRegistry::variableOrder($eventKey))throw new RuntimeException('Meta WhatsApp integration contract failed: manifest variable order differs from the registry for '.$name);
    $samples=(array)($template['samples']??array());
    $sampleKeys=array_keys($samples);sort($sampleKeys);$sorted=$variables;sort($sorted);
    if($sampleKeys!==$sorted)throw new RuntimeException('Meta WhatsApp integration contract failed: manifest samples do not match variables for '.$name);
    $body=(string)($template['body']??'');
    if(preg_match('/\{\{[a-z]/',$body)===1)throw new RuntimeException('Meta WhatsApp integration contract failed: manifest body contains a named placeholder for '.$name);
    preg_match_all('/\{\{([0-9]+)\}\}/',$body,$matches);
    $positions=array_map('intval',$matches[1]);
    sort($positions);
    if($positions!==range(1,count($variables)))throw new RuntimeException('Meta WhatsApp integration contract failed: manifest body positions are not 1..n for '.$name);
    if(preg_match('/^\s*\{\{[0-9]+\}\}/',$body)===1||preg_match('/\{\{[0-9]+\}\}\s*$/',$body)===1)throw new RuntimeException('Meta WhatsApp integration contract failed: manifest body must begin and end with static text for '.$name);
    $category=strtoupper((string)($template['category']??''));
    if(!in_array($category,array('UTILITY','MARKETING'),true))throw new RuntimeException('Meta WhatsApp integration contract failed: invalid category for '.$name);
    $expectedCopy=$body;
    foreach($variables as $index=>$variable)$expectedCopy=str_replace('{{'.($index+1).'}}','{{'.$variable.'}}',$expectedCopy);
    $copy=NotificationCatalogue::exactCopy($eventKey,'whatsapp',$locale);
    if(!is_array($copy)||(string)($copy['body']??'')!==$expectedCopy)throw new RuntimeException('Meta WhatsApp integration contract failed: website catalogue copy differs from reviewed manifest for '.$name);
}
foreach(MetaWhatsAppTemplateRegistry::definitions() as $definition){
    if(!isset($seen[$definition['name'].'|'.$definition['language']]))throw new RuntimeException('Meta WhatsApp integration contract failed: registry contract missing from manifest: '.$definition['name'].' '.$definition['language']);
}
foreach(array(
    'Core/Application/AdminIntroWhatsAppNotifier.php',
    'Integrations/BookingNoMatchWhatsAppWorker.php',
    'Integrations/BookingNotificationMobileDispatcher.php',
    'Core/Application/LessonLifecycleNotificationService.php',
    'Core/Application/RenewalAutomationNotificationService.php',
    'Integrations/RenewalReminderWorker.php',
    'Integrations/IntegrationTestRunner.php',
    'Admin/Controller/NotificationManagementController.php',
) as $sourceFile){
    $source=$read($root.'/src/'.$sourceFile);
    $fail('outbound WhatsApp path uses send-ready configuration: '.$sourceFile,str_contains($source,'->sendReady()')&&!str_contains($source,'MetaWhatsAppConfiguration($settings))->ready()')&&!str_contains($source,'MetaWhatsAppConfiguration(new IntegrationSettingsService()))->ready()'));
}
foreach(array(
    'Core/Application/AdminIntroWhatsAppNotifier.php',
    'Integrations/BookingNoMatchWhatsAppWorker.php',
    'Integrations/BookingNotificationMobileDispatcher.php',
    'Core/Application/LessonLifecycleNotificationService.php',
    'Core/Application/RenewalAutomationNotificationService.php',
    'Integrations/RenewalReminderWorker.php',
) as $parameterFile){
    $source=$read($root.'/src/'.$parameterFile);
    $fail('WhatsApp parameters follow the approved Meta variable order: '.$parameterFile,str_contains($source,'MetaWhatsAppTemplateRegistry::variableOrder('));
}
echo "Meta WhatsApp Cloud API integration contract passed\n";
