<?php
namespace Delnavazan\Platform\Integrations\WhatsAppGroups;

/**
 * Pure rules for the Meta WhatsApp Groups booking integration.
 *
 * Meta creates the group asynchronously and reports the result in a group_lifecycle_update
 * webhook. Keeping the naming, retry and safety rules here makes them testable without a
 * provider, WordPress or a database.
 */
final class WhatsAppGroupPolicy {
    public const DESCRIPTION='Introductory lesson and communication.';
    public const STATE_PENDING='pending';
    public const STATE_CREATING='creating';
    public const STATE_AWAITING='awaiting_webhook';
    public const STATE_CREATED='created';
    public const STATE_RETRYABLE='retryable';
    public const STATE_FAILED='failed';
    public const MAX_ATTEMPTS=5;
    public const CLAIM_STALE_SECONDS=600;

    /**
     * Build `<Student> <honorific> <first name> – <instrument>`.
     *
     * The platform stores no gender or title column. An honorific is used only when the learner
     * already supplied one in their name; otherwise it is omitted rather than guessed.
     */
    public static function subject(string $firstName,string $fullName,string $instrument):string{
        $first=trim($firstName);
        $full=trim($fullName);
        if($first==='')$first=self::firstToken($full);
        if(self::isHonorific($first))$first=self::firstTokenAfterHonorific($full);
        $honorific=self::honorific($full);
        if($first==='')$learner='Student';
        else $learner=trim('Student '.($honorific!==''?$honorific.' ':'').$first);
        $instrument=trim($instrument);
        if($instrument==='')$instrument='Lesson';
        $subject=$learner.' – '.$instrument;
        return self::limit($subject,128);
    }

    public static function firstToken(string $value):string{
        $value=trim(preg_replace('/\s+/u',' ',$value)??'');
        if($value==='')return '';
        $parts=preg_split('/\s+/u',$value)?:array();
        return trim((string)($parts[0]??''));
    }

    public static function honorific(string $name):string{
        $name=trim($name);
        if($name==='')return '';
        if(preg_match('/^(?:mr|mrs|ms|miss|dr)\.?\s+/i',$name,$match)===1)return rtrim($match[0]);
        if(preg_match('/^(آقای|آقا|خانم|سرکار)\s+/u',$name,$match)===1)return $match[1];
        return '';
    }

    private static function isHonorific(string $value):bool{
        return preg_match('/^(?:mr|mrs|ms|miss|dr)\.?$/i',trim($value))===1
            ||in_array(trim($value),array('آقای','آقا','خانم','سرکار'),true);
    }

    private static function firstTokenAfterHonorific(string $value):string{
        $value=trim(preg_replace('/^(?:mr|mrs|ms|miss|dr)\.?\s+|^(?:آقای|آقا|خانم|سرکار)\s+/iu','',$value)??'');
        return self::firstToken($value);
    }

    public static function welcomeText(string $student,string $teacher,string $instrument,string $wallDate,string $wallTime,string $timezone,string $joinUri):string{
        $student=trim($student);$teacher=trim($teacher);$instrument=trim($instrument);
        $when=trim($wallDate.' '.substr(trim($wallTime),0,5));
        if($timezone!=='')$when=trim($when.' ('.$timezone.')');
        $lines=array('Welcome to the Delnavazan group for this introductory lesson.');
        if($student!==''&&$teacher!=='')$lines[]=$student.' and '.$teacher.' can use this group to coordinate the '.($instrument!==''?$instrument.' ':'').'introductory lesson.';
        elseif($teacher!=='')$lines[]=$teacher.' can use this group to coordinate the introductory lesson.';
        if($when!=='')$lines[]='Lesson time: '.$when.'.';
        if($joinUri!=='')$lines[]='Google Meet: '.$joinUri;
        $lines[]='Please keep personal and payment information out of the group.';
        return self::limit(implode("\n",$lines),4000);
    }

    /**
     * Positional body parameters for an approved welcome template:
     * student, teacher, lesson date/time with timezone, Google Meet URI.
     *
     * @return array<int,string>
     */
    public static function welcomeTemplateParameters(string $student,string $teacher,string $wallDate,string $wallTime,string $timezone,string $joinUri):array{
        $when=trim(trim($wallDate).' '.substr(trim($wallTime),0,5));
        if($timezone!=='')$when=trim($when.' ('.$timezone.')');
        return array(trim($student),trim($teacher),$when,trim($joinUri));
    }

    public static function retryableHttp(int $status):bool{
        return $status===0||$status===408||$status===409||$status===425||$status===429||$status>=500;
    }

    public static function retryDelay(int $attempt):int{
        return min(3600,60*(2**max(0,min(6,$attempt-1))));
    }

    public static function safeError(string $code):string{
        $code=strtolower(trim($code));
        $code=preg_replace('/[^a-z0-9_]+/','_',$code)??'provider_error';
        return substr(trim($code,'_')?:'provider_error',0,64);
    }

    /**
     * The only invite a portal may render: the canonical WhatsApp group link.
     *
     * The provider returns whatever it issues, so a stored value is validated again before it
     * becomes a link in the Student Portal. Anything other than an https chat.whatsapp.com
     * invite is refused rather than repaired: a wrong host must never become an open redirect
     * and a plain-http link must never leak the invite over an insecure connection.
     */
    public static function inviteUrl(string $invite):string{
        $invite=trim($invite);
        if($invite===''||strlen($invite)>512)return '';
        if(preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9_-]{8,64}$#',$invite)!==1)return '';
        return $invite;
    }

    private static function limit(string $value,int $maximum):string{
        return function_exists('mb_substr')?mb_substr($value,0,$maximum):substr($value,0,$maximum);
    }
}
