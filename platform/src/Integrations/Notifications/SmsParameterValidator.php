<?php
namespace Delnavazan\Platform\Integrations\Notifications;

/**
 * SMS.ir template parameters are limited to 25 Unicode characters per value.
 *
 * The validator runs before any provider request. It returns only safe machine codes, parameter
 * names and counts; values and provider messages are never copied into logs or diagnostics.
 */
final class SmsParameterValidator {
    public const MAX_PARAMETER_LENGTH=25;
    public const PROVIDER_ERROR_PARAMETER_LENGTH=114;

    /**
     * Shorten a recipient display name for an SMS parameter without changing stored identity.
     * Prefers whole words, falls back to a Unicode-safe prefix with an ellipsis.
     */
    public static function displayName(string $value):string{
        $value=self::clean($value);
        if(mb_strlen($value,'UTF-8')<=self::MAX_PARAMETER_LENGTH)return $value;
        $limit=self::MAX_PARAMETER_LENGTH-1;
        $words=preg_split('/\s+/u',$value,-1,PREG_SPLIT_NO_EMPTY);
        $out='';
        foreach((array)$words as $word){
            $candidate=$out===''?$word:$out.' '.$word;
            if(mb_strlen($candidate,'UTF-8')<=$limit){$out=$candidate;continue;}
            break;
        }
        if($out==='')$out=mb_substr($value,0,$limit,'UTF-8');
        $out=(string)preg_replace('/[\s\x{200C}\-_،,;]+$/u','',$out);
        if($out==='')$out=mb_substr($value,0,$limit,'UTF-8');
        return $out.'…';
    }

    /** Trim outer whitespace and collapse internal horizontal whitespace without altering letters. */
    public static function clean(string $value):string{
        $value=trim($value);
        $value=(string)preg_replace('/[ \t\x{00A0}]+/u',' ',$value);
        return trim($value);
    }

    /**
     * @param array<int,array{name:string,value:string}> $parameters
     * @return array{ok:bool,reason?:string,parameter?:string,length?:int}
     */
    public static function validateParameters(array $parameters):array{
        foreach($parameters as $index=>$parameter){
            $name=is_array($parameter)?(string)($parameter['name']??''):'';
            $value=is_array($parameter)?($parameter['value']??null):null;
            if(!is_string($value)&&!is_numeric($value))return array('ok'=>false,'reason'=>'parameter_invalid','parameter'=>$name);
            $value=(string)$value;
            if(!mb_check_encoding($value,'UTF-8'))return array('ok'=>false,'reason'=>'parameter_encoding_invalid','parameter'=>$name);
            if($value===''||trim($value)==='')return array('ok'=>false,'reason'=>'parameter_missing','parameter'=>$name);
            if(preg_match('/[\x00-\x1F\x7F]/u',$value)===1)return array('ok'=>false,'reason'=>'parameter_control_character','parameter'=>$name);
            $length=mb_strlen($value,'UTF-8');
            if($length>self::MAX_PARAMETER_LENGTH)return array('ok'=>false,'reason'=>'parameter_too_long','parameter'=>$name,'length'=>$length);
        }
        return array('ok'=>true);
    }

    /** @param array<string,mixed> $result */
    public static function isParameterValidationFailure(array $result):bool{
        if(!empty($result['acknowledged']))return false;
        if((string)($result['permanent_failure']??'')==='parameter_validation')return true;
        if((int)($result['provider_code']??0)===self::PROVIDER_ERROR_PARAMETER_LENGTH)return true;
        $reason=(string)($result['reason']??'');
        return $reason!==''&&str_contains($reason,'parameter_validation');
    }

    /** Safe diagnostic token for a validation failure; never contains the parameter value. */
    public static function diagnostic(array $result,string $prefix='sms_'):string{
        $reason=(string)($result['reason']??'parameter_validation');
        $reason=preg_replace('/[^a-z0-9_]+/','_',strtolower($reason))??'parameter_validation';
        $reason=trim($reason,'_');
        if((int)($result['provider_code']??0)===self::PROVIDER_ERROR_PARAMETER_LENGTH&&!str_contains($reason,'114'))$reason.='_114';
        return substr($prefix.$reason,0,64);
    }

    /** Extract SMS.ir error code 114 from structured JSON code fields only. */
    public static function providerStructuredErrorCode(mixed $decoded):int{
        if(!is_array($decoded))return 0;
        $code=0;
        foreach(array('errorCode','error_code','ErrorCode','resultCode','result_code','code','status') as $field){
            if(!array_key_exists($field,$decoded))continue;
            $value=$decoded[$field];
            if(is_int($value)||(is_string($value)&&ctype_digit(trim($value))))$code=(int)$value;
            elseif(is_numeric($value)&&(int)$value==$value)$code=(int)$value;
            if($code===self::PROVIDER_ERROR_PARAMETER_LENGTH)return $code;
        }
        return $code;
    }

    /** Extract SMS.ir error code 114 from any JSON response field without retaining provider text. */
    public static function providerErrorCode(mixed $decoded):int{
        if(!is_array($decoded))return 0;
        $structured=self::providerStructuredErrorCode($decoded);
        if($structured===self::PROVIDER_ERROR_PARAMETER_LENGTH)return $structured;
        foreach(array('message','Message','errorMessage','error_message','detail') as $field){
            if(!isset($decoded[$field])||!is_scalar($decoded[$field]))continue;
            $message=(string)$decoded[$field];
            if(preg_match('/(^|\D)114(\D|$)/u',$message)===1||str_contains($message,'طول رشته مقدار پارامتر'))return self::PROVIDER_ERROR_PARAMETER_LENGTH;
        }
        return $structured;
    }
}
