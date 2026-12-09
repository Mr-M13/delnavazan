<?php
$options=array();
function get_option(string $key,$default=false){global $options;return $options[$key]??$default;}
function update_option(string $key,$value,bool $autoload=false):bool{global $options;$options[$key]=$value;return true;}
function sanitize_key(string $value):string{return strtolower(preg_replace('/[^a-z0-9_\-]/','',$value));}
require_once dirname(__DIR__).'/src/Core/Application/SmsProviderRoutingPolicy.php';
use Delnavazan\Platform\Core\Application\SmsProviderRoutingPolicy;
$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
foreach(array(
    array('iran'=>'sms_ir','international'=>'sms_ir'),
    array('iran'=>'off','international'=>'off'),
    array('iran'=>'sms_ir','international'=>'off'),
    array('iran'=>'off','international'=>'sms_ir'),
) as $choice){
    $saved=SmsProviderRoutingPolicy::save($choice);
    $assert($saved===$choice,'SMS routing save must preserve both selected groups.');
    $assert(SmsProviderRoutingPolicy::settings()===$choice,'SMS routing reload must return the saved policy.');
}
$assert(SmsProviderRoutingPolicy::select('+989121234567',array('iran'=>'sms_ir','international'=>'off'))==='sms_ir','Iranian numbers must use the Iran choice.');
$assert(SmsProviderRoutingPolicy::select('+61412345678',array('iran'=>'off','international'=>'sms_ir'))==='sms_ir','Other numbers must use the other-number choice.');
$assert(SmsProviderRoutingPolicy::select('+61412345678',array('iran'=>'sms_ir','international'=>'off'))==='off','Other numbers must honour an explicit Off choice.');
$failed=false;try{SmsProviderRoutingPolicy::save(array('iran'=>'telnyx','international'=>'sms_ir'));}catch(InvalidArgumentException){$failed=true;}
$assert($failed,'The retired Telnyx provider must be rejected.');
$failed=false;try{SmsProviderRoutingPolicy::save(array('iran'=>'invalid','international'=>'sms_ir'));}catch(InvalidArgumentException){$failed=true;}
$assert($failed,'Unknown SMS routing choices must be rejected.');
$GLOBALS['options'][SmsProviderRoutingPolicy::OPTION]=array('iran'=>'telnyx','international'=>'telnyx');
$legacy=SmsProviderRoutingPolicy::settings();
$assert($legacy===array('iran'=>'sms_ir','international'=>'sms_ir'),'A legacy Telnyx option must be ignored, not re-enabled.');
echo "SMS routing policy unit passed\n";
