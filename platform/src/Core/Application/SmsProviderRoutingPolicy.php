<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Administrator-controlled SMS provider preference; never an automatic failure fallback.
 *
 * SMS.ir is the only SMS provider. A legacy saved `telnyx` value is ignored rather than honoured, so
 * an old option cannot re-enable a retired transport.
 */
final class SmsProviderRoutingPolicy {
 public const OPTION='dzn_sms_provider_routing';
 public static function defaults():array{return array('iran'=>'sms_ir','international'=>'sms_ir');}
 public static function settings():array{
  $saved=function_exists('get_option')?get_option(self::OPTION,array()):array();
  $saved=is_array($saved)?$saved:array();$out=self::defaults();
  foreach($out as $region=>$default)if(in_array($saved[$region]??null,array('sms_ir','off'),true))$out[$region]=$saved[$region];
  return $out;
 }
 public static function select(string $number,?array $settings=null):string{
  $settings=$settings??self::settings();
  $valid=static fn($value):string=>in_array($value,array('sms_ir','off'),true)?(string)$value:'sms_ir';
  return preg_match('/^\+989[0-9]{9}$/',$number)===1?$valid($settings['iran']??'sms_ir'):$valid($settings['international']??'sms_ir');
 }
 public static function save(array $input):array{
  $validated=array();
  foreach(array('iran','international') as $region){
   $value=sanitize_key((string)($input[$region]??''));
   if(!in_array($value,array('sms_ir','off'),true))throw new \InvalidArgumentException('sms_routing_invalid');
   $validated[$region]=$value;
  }
  if(function_exists('update_option'))update_option(self::OPTION,$validated,false);
  return $validated;
 }
}
