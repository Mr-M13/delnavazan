<?php
$root=dirname(__DIR__);
$GLOBALS['dzn_options']=array();
function get_option(string $key,$default=false){return array_key_exists($key,$GLOBALS['dzn_options'])?$GLOBALS['dzn_options'][$key]:$default;}
function update_option(string $key,$value,bool $autoload=true):bool{$GLOBALS['dzn_options'][$key]=$value;return true;}
function delete_option(string $key):bool{unset($GLOBALS['dzn_options'][$key]);return true;}
require_once $root.'/src/Integrations/Notifications/NotificationCatalogue.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $root.'/src/Integrations/Notifications/MetaWhatsAppTemplateAuthority.php';
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateAuthority;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;

$definitions=MetaWhatsAppTemplateRegistry::definitions();
if(count($definitions)!==24)throw new RuntimeException('the reviewed contract must hold twelve events in two locales');
$evidence=array();foreach($definitions as $d)$evidence[$d['name'].'|'.$d['language']]=array('status'=>'APPROVED','parameter_count'=>count($d['variable_order']),'category'=>$d['category'],'verified_at'=>'2026-12-10 00:00:00');
$authority=new MetaWhatsAppTemplateAuthority();$authority->store($evidence);
foreach(MetaWhatsAppTemplateRegistry::allowlist() as $eventKey){
    $resolved=$authority->resolve($eventKey,'fa-IR');
    if($resolved['state']!==MetaWhatsAppTemplateAuthority::MAPPED)throw new RuntimeException('approved allowlisted event did not map: '.$eventKey.': '.$resolved['reason']);
    if($resolved['variable_order']!==MetaWhatsAppTemplateRegistry::variableOrder($eventKey))throw new RuntimeException('resolved variable order drifted: '.$eventKey);
}
$pending=$evidence;$pending['dzn_class_reminder_v1|fa']['status']='PENDING';$authority->store($pending);
if($authority->resolve('lesson.reminder.student','fa-IR')['state']!==MetaWhatsAppTemplateAuthority::NOT_APPROVED)throw new RuntimeException('pending Meta template must fail closed');
$rejected=$evidence;$rejected['dzn_class_reminder_v1|fa']['status']='REJECTED';$authority->store($rejected);
if($authority->resolve('lesson.reminder.student','fa-IR')['state']!==MetaWhatsAppTemplateAuthority::NOT_APPROVED)throw new RuntimeException('rejected Meta template must fail closed');
$mismatch=$evidence;$mismatch['dzn_class_reminder_v1|fa']['parameter_count']=3;$authority->store($mismatch);
if($authority->resolve('lesson.reminder.student','fa-IR')['state']!==MetaWhatsAppTemplateAuthority::CONTRACT_MISMATCH)throw new RuntimeException('parameter count mismatch must fail closed');
$authority->store(array());
if($authority->resolve('lesson.reminder.student','fa-IR')['state']!==MetaWhatsAppTemplateAuthority::NOT_MAPPED)throw new RuntimeException('missing refresh evidence must stay unmapped');
if($authority->resolve('lesson.cancelled.student','fa-IR')['state']!==MetaWhatsAppTemplateAuthority::NOT_ALLOWLISTED)throw new RuntimeException('non-allowlisted event must never resolve');
if($authority->resolve('payment.failed.student','fa-IR')['state']!==MetaWhatsAppTemplateAuthority::NOT_ALLOWLISTED)throw new RuntimeException('removed payment events must never resolve on WhatsApp');
if(\Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue::get('payment.failed.student')!==null)throw new RuntimeException('payment failure event must be removed from the catalogue');
if($authority->resolve('booking.new.teacher','fa-IR')['state']!==MetaWhatsAppTemplateAuthority::NOT_ALLOWLISTED)throw new RuntimeException('teacher events must never resolve on WhatsApp');
$authority->store($evidence);
if($authority->resolve('lesson.reminder.student','en')['state']!==MetaWhatsAppTemplateAuthority::MAPPED)throw new RuntimeException('English reviewed template must map');
$transition=$evidence;
$transition['dzn_term_renewal_today_v1|fa']['category']='MARKETING';
$transition['dzn_term_renewal_today_v1|en']['category']='MARKETING';
$authority->store($transition);
if($authority->resolve('renewal.reminder_due.student','fa-IR')['state']!==MetaWhatsAppTemplateAuthority::MAPPED)throw new RuntimeException('the reviewed renewal-due transition must stay usable while category review is pending');
if($authority->resolve('renewal.reminder_due.student','en')['state']!==MetaWhatsAppTemplateAuthority::MAPPED)throw new RuntimeException('the reviewed English renewal-due transition must stay usable while category review is pending');
$strict=$evidence;$strict['dzn_class_reminder_v1|fa']['category']='MARKETING';$authority->store($strict);
if($authority->resolve('lesson.reminder.student','fa-IR')['state']!==MetaWhatsAppTemplateAuthority::CONTRACT_MISMATCH)throw new RuntimeException('Marketing must not be accepted for a non-transition event');
$foreign=$evidence;$foreign['dzn_term_renewal_today_v1|fa']['category']='AUTHENTICATION';$authority->store($foreign);
if($authority->resolve('renewal.reminder_due.student','fa-IR')['state']!==MetaWhatsAppTemplateAuthority::CONTRACT_MISMATCH)throw new RuntimeException('an unreviewed category must fail closed');
echo "Meta WhatsApp template authority unit passed\n";
