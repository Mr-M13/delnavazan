<?php
namespace Delnavazan\Platform\Integrations\Notifications;

require_once __DIR__.'/SmsParameterValidator.php';

/**
 * The SMS.ir templates used for event-owned SMS to Iranian (+98) destinations.
 *
 * SMS.ir is used for Iranian destinations only. It is never a fallback for another provider, and the
 * catalogue copy is never silently sent as free text: every event-owned SMS hand-off is mapped to one
 * of these exact reviewed bodies. Each Teacher notification has its own template so a cancellation,
 * an absence notice, an onboarding invitation and a new-term payment notice never share generic
 * "check your account" wording.
 *
 * The body here is the reviewed default; the matching catalogue SMS copy must stay byte-equal after
 * converting `{{code}}` to `#CODE#`. The provider approval is external: when the template id is
 * configured the adapter uses the SMS.ir template endpoint, otherwise it sends the same body through
 * the bulk endpoint. This registry never sends a message by itself.
 */
final class SmsIrTemplateRegistry {
    /**
     * @return array<string,array{label:string,body:string,variables:string[],sources?:array<string,string>,events:string[]}>
     */
    public static function definitions():array{
        return array(
            'teacher_new_booking'=>array(
                'label'=>'Teacher · new booking request',
                'body'=>"دلنوازان: #NAME# عزیز\nشما یک درخواست معارفه جدید دارید.\nDelnavazan.com",
                'variables'=>array('name'),
                'sources'=>array('name'=>'teacher'),
                'events'=>array('booking.new.teacher'),
            ),
            'teacher_coord_request'=>array(
                'label'=>'Teacher · intro request needs a Teacher',
                'body'=>"دلنوازان:درخواستی برای  دریافت شده که با برنامه هیچ یک از مدرسان همخوانی ندارد. شما می توانید با مراجعه به حساب‌ کاربری خود این‌درخواست را مشاهده و در صورت امکان قبول‌کنید. \nDelnavazan.com",
                'variables'=>array(),
                'events'=>array('booking.coordination.teacher'),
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
                'body'=>"دلنوازان: هنرجو #NAME# برای کلاس پیش رو اعلام غیبت کرده است.\nاطلاعات بیشتر در حساب کاربری\nDelnavazan.com",
                'variables'=>array('name'),
                'sources'=>array('name'=>'student'),
                'events'=>array('attendance.absence_reported.teacher'),
            ),
            'teacher_change_rejected'=>array(
                'label'=>'Teacher · lesson change declined',
                'body'=>'دلنوازان: هنرجو زمان #WHEN# را رد کرد و تغییر زمان کلاس لغو شد.',
                'variables'=>array('when'),
                'events'=>array('reschedule.change.rejected.teacher'),
            ),
            'teacher_replacement_rejected'=>array(
                'label'=>'Teacher · replacement session declined',
                'body'=>'دلنوازان: هنرجو زمان #WHEN# را رد کرد و جلسهٔ جبرانی لغو شد.',
                'variables'=>array('when'),
                'events'=>array('reschedule.replacement.rejected.teacher'),
            ),
            'teacher_onboarding_invitation'=>array(
                'label'=>'Teacher · onboarding invitation',
                'body'=>'درود #NAME# برای تکمیل حساب کاربری خود و شروع همکاری با دلنوازان با رمز و لینک فرستاده شده به جیمیل شما حساب کاربری خود را تکمیل کنید',
                'variables'=>array('name'),
                'events'=>array('teacher.onboarding_invitation.teacher'),
            ),
            'teacher_term_payment'=>array(
                'label'=>'Teacher · new term payment completed',
                'body'=>"دلنوازان:هنرجو #NAME# شهریه ترم جدید را پرداخت و کلاس ها در‌حساب‌کاربری قرار گرفت. \nDelnavazan.com",
                'variables'=>array('name'),
                'sources'=>array('name'=>'student'),
                'events'=>array('post_intro.term_payment.teacher'),
            ),
        );
    }

    /**
     * The approved template key for an event, or an empty string when the event has no template.
     * Unmapped event-owned SMS fails closed; it never falls back to generic free text.
     */
    public static function keyForEvent(string $eventKey):string{
        $eventKey=trim($eventKey);
        foreach(self::definitions() as $key=>$definition){
            if(in_array($eventKey,(array)$definition['events'],true))return $key;
        }
        return '';
    }

    /** The IntegrationSettingsService field that stores this template's provider id. */
    public static function settingsField(string $key):string{
        return 'template_'.trim($key).'_id';
    }

    /** @return array{key:string,label:string,body:string,variables:string[],sources:array<string,string>,events:string[]} */
    public static function forEvent(string $eventKey):array{
        $key=self::keyForEvent($eventKey);
        if($key==='')throw new \InvalidArgumentException('sms_ir_template_unmapped');
        $definition=self::definitions()[$key];
        return array(
            'key'=>$key,
            'label'=>$definition['label'],
            'body'=>$definition['body'],
            'variables'=>$definition['variables'],
            'sources'=>(array)($definition['sources']??array()),
            'events'=>$definition['events'],
        );
    }

    /** The approved body with the event's variables rendered. */
    public static function renderForEvent(string $eventKey,array $variables):string{
        $definition=self::forEvent($eventKey);
        $values=self::values($variables,$definition);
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
        $values=self::values($variables,$definition);
        $out=array();
        foreach($definition['variables'] as $code)$out[]=array('name'=>strtoupper($code),'value'=>(string)($values[$code]??''));
        return $out;
    }

    /** @return array<string,string> */
    private static function values(array $variables,array $definition=array()):array{
        $out=array();
        foreach($variables as $code=>$value)if(is_scalar($value))$out[(string)$code]=trim((string)$value);
        $out['name']=self::name($variables);
        foreach((array)($definition['sources']??array()) as $code=>$source){
            if(isset($variables[$source])&&is_scalar($variables[$source]))$out[(string)$code]=trim((string)$variables[$source]);
        }
        if(isset($out['name']))$out['name']=SmsParameterValidator::displayName((string)$out['name']);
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
