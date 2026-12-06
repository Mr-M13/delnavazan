<?php
namespace Delnavazan\Platform\Integrations\Notifications;

/**
 * The SMS.ir templates used for event-owned SMS to Iranian (+98) destinations.
 *
 * SMS.ir is used for Iranian destinations only. It is never a fallback for another provider, and the
 * catalogue copy is never silently sent as free text: every event-owned SMS hand-off is mapped to one
 * of these exact reviewed bodies. Each Teacher notification has its own template so a cancellation,
 * an absence notice and a reschedule proposal never share the generic "check your account" wording.
 *
 * The body here is the reviewed default; the matching catalogue SMS copy must stay byte-equal after
 * converting `{{code}}` to `#CODE#`. The provider approval is external: when the template id is
 * configured the adapter uses the SMS.ir template endpoint, otherwise it sends the same body through
 * the bulk endpoint. This registry never sends a message by itself.
 */
final class SmsIrTemplateRegistry {
    /** Fallback template for events that have no dedicated provider body. */
    public const GENERIC='account_referral';

    /**
     * @return array<string,array{label:string,body:string,variables:string[],events:string[]|string}>
     */
    public static function definitions():array{
        return array(
            self::GENERIC=>array(
                'label'=>'Account referral',
                'body'=>'دلنوازان: #NAME# عزیز، لطفا به حساب کاربری خود مراجعه کنید.',
                'variables'=>array('name'),
                'events'=>'*',
            ),
            'teacher_new_booking'=>array(
                'label'=>'Teacher · new booking request',
                'body'=>'دلنوازان: درخواست تازه #COURSE# با #STUDENT# در #WHEN#. مهلت پاسخ #RESPONSE_WINDOW#. پرتال مدرس: #TEACHER_PORTAL_URL#',
                'variables'=>array('course','student','when','response_window','teacher_portal_url'),
                'events'=>array('booking.new.teacher'),
            ),
            'teacher_intro_cancelled'=>array(
                'label'=>'Teacher · introductory lesson cancelled',
                'body'=>'دلنوازان: کلاس آشنایی #COURSE# با #STUDENT# در #WHEN# لغو شد.',
                'variables'=>array('course','student','when'),
                'events'=>array('booking.cancelled.teacher'),
            ),
            'teacher_class_cancelled'=>array(
                'label'=>'Teacher · class cancelled',
                'body'=>'دلنوازان: کلاس «#COURSE#» شما با #STUDENT# در #WHEN# لغو شد.',
                'variables'=>array('course','student','when'),
                'events'=>array('lesson.cancelled.teacher'),
            ),
            'teacher_absence_notice'=>array(
                'label'=>'Teacher · student absence notice',
                'body'=>'دلنوازان: #STUDENT# برای کلاس «#COURSE#» در #WHEN# اطلاع غیبت فرستاده است.',
                'variables'=>array('student','course','when'),
                'events'=>array('attendance.absence_reported.teacher'),
            ),
            'teacher_change_proposed'=>array(
                'label'=>'Teacher · lesson change proposed',
                'body'=>'دلنوازان: تغییر زمان کلاس — درخواست ثبت شد. زمان پیشنهادی: #WHEN#. تا پاسخ هنرجو قطعی نیست. — #TEACHER_PORTAL_URL#',
                'variables'=>array('when','teacher_portal_url'),
                'events'=>array('reschedule.change.proposed.teacher'),
            ),
            'teacher_change_rejected'=>array(
                'label'=>'Teacher · lesson change declined',
                'body'=>'دلنوازان: هنرجو زمان #WHEN# را رد کرد و تغییر زمان کلاس لغو شد.',
                'variables'=>array('when'),
                'events'=>array('reschedule.change.rejected.teacher'),
            ),
            'teacher_replacement_proposed'=>array(
                'label'=>'Teacher · replacement session proposed',
                'body'=>'دلنوازان: جلسهٔ جبرانی — درخواست ثبت شد. زمان پیشنهادی: #WHEN#. تا پاسخ هنرجو قطعی نیست. — #TEACHER_PORTAL_URL#',
                'variables'=>array('when','teacher_portal_url'),
                'events'=>array('reschedule.replacement.proposed.teacher'),
            ),
            'teacher_replacement_accepted'=>array(
                'label'=>'Teacher · replacement session accepted',
                'body'=>'دلنوازان: هنرجو جلسهٔ جبرانی را برای #WHEN# پذیرفت. پرتال مدرس: #TEACHER_PORTAL_URL#',
                'variables'=>array('when','teacher_portal_url'),
                'events'=>array('reschedule.replacement.accepted.teacher'),
            ),
            'teacher_replacement_rejected'=>array(
                'label'=>'Teacher · replacement session declined',
                'body'=>'دلنوازان: هنرجو زمان #WHEN# را رد کرد و جلسهٔ جبرانی لغو شد.',
                'variables'=>array('when'),
                'events'=>array('reschedule.replacement.rejected.teacher'),
            ),
            'teacher_replacement_cancelled'=>array(
                'label'=>'Teacher · replacement session cancelled',
                'body'=>'دلنوازان: پیشنهاد جلسهٔ جبرانی توسط مدیر لغو شد. پرتال مدرس: #TEACHER_PORTAL_URL#',
                'variables'=>array('teacher_portal_url'),
                'events'=>array('reschedule.replacement.cancelled.teacher'),
            ),
        );
    }

    /** The approved template a local event must use. */
    public static function keyForEvent(string $eventKey):string{
        $eventKey=trim($eventKey);
        foreach(self::definitions() as $key=>$definition){
            if($definition['events']==='*')continue;
            if(in_array($eventKey,(array)$definition['events'],true))return $key;
        }
        return self::GENERIC;
    }

    /** The IntegrationSettingsService field that stores this template's provider id. */
    public static function settingsField(string $key):string{
        return 'template_'.trim($key).'_id';
    }

    /** @return array{key:string,label:string,body:string,variables:string[],events:string[]|string} */
    public static function forEvent(string $eventKey):array{
        $key=self::keyForEvent($eventKey);
        $definition=self::definitions()[$key];
        return array('key'=>$key,'label'=>$definition['label'],'body'=>$definition['body'],'variables'=>$definition['variables'],'events'=>$definition['events']);
    }

    /** The approved body with the event's variables rendered. */
    public static function renderForEvent(string $eventKey,array $variables):string{
        $definition=self::forEvent($eventKey);
        $values=self::values($variables);
        $replace=array();
        foreach($definition['variables'] as $code)$replace['#'.strtoupper($code).'#']=(string)($values[$code]??'');
        return trim(strtr($definition['body'],$replace));
    }

    /**
     * The provider template parameters, named after the uppercase placeholders in the approved body.
     *
     * @return array<int,array{name:string,value:string}>
     */
    public static function parametersForEvent(string $eventKey,array $variables):array{
        $definition=self::forEvent($eventKey);
        $values=self::values($variables);
        $out=array();
        foreach($definition['variables'] as $code)$out[]=array('name'=>strtoupper($code),'value'=>(string)($values[$code]??''));
        return $out;
    }

    /** @return array<string,string> */
    private static function values(array $variables):array{
        $out=array();
        foreach($variables as $code=>$value)if(is_scalar($value))$out[(string)$code]=trim((string)$value);
        $out['name']=self::name($variables);
        return $out;
    }

    /** The recipient's display name for a template's #NAME# slot. */
    private static function name(array $variables):string{
        foreach(array('name','teacher','student') as $code){
            if(isset($variables[$code])&&is_scalar($variables[$code])&&trim((string)$variables[$code])!=='')return trim((string)$variables[$code]);
        }
        return '';
    }
}
