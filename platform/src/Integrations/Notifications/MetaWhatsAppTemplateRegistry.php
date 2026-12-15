<?php
namespace Delnavazan\Platform\Integrations\Notifications;

/**
 * The closed Meta WhatsApp Cloud API template contract.
 *
 * Only the twelve reviewed notification events below may ever be sent over WhatsApp. Teacher notices and
 * every payment/refund event are deliberately absent: WhatsApp is a student/admin reminder channel,
 * never a fallback for SMS or email. The provider template name, locale and positional body order are
 * part of the contract; the adapter fails closed when any of them is missing.
 */
final class MetaWhatsAppTemplateRegistry {
    public const PROVIDER='meta_whatsapp_cloud';
    public const LANGUAGES=array('fa-IR'=>'fa','en'=>'en');

    /**
     * Reviewed event contract. `name` is the exact reviewed Meta template name and is reused for
     * each language pair. `variable_order` is the exact positional order of the approved body.
     *
     * `accepted_categories` is an explicit transition exception. Meta can reclassify an approved
     * template while a category appeal is pending; the four affected messages stay usable only
     * because their reviewed contract names both categories. Every other event remains strict.
     *
     * @var array<string,array{audience:string,name:string,category:string,accepted_categories?:string[],variable_order:string[]}>
     */
    private const EVENTS=array(
        'booking.confirmed.student'=>array('category'=>'UTILITY','audience'=>'student','name'=>'dzn_intro_confirmed_v1','variable_order'=>array('name','course','teacher','when','portal_url')),
        'booking.intro_reminder.student'=>array('category'=>'UTILITY','audience'=>'student','name'=>'dzn_intro_reminder_24h_v1','variable_order'=>array('name','course','teacher','when','portal_url')),
        'post_intro.invitation.student'=>array('category'=>'UTILITY','accepted_categories'=>array('UTILITY','MARKETING'),'audience'=>'student','name'=>'dzn_intro_completed_next_step_v1','variable_order'=>array('name','course','teacher','portal_url')),
        'post_intro.survey.student'=>array('category'=>'UTILITY','accepted_categories'=>array('UTILITY','MARKETING'),'audience'=>'student','name'=>'dzn_intro_waiting_conversion_v1','variable_order'=>array('name','course','teacher','portal_url')),
        'lesson.reminder.student'=>array('category'=>'UTILITY','audience'=>'student','name'=>'dzn_class_reminder_v1','variable_order'=>array('name','course','teacher','when','portal_url')),
        'renewal.reminder_14d.student'=>array('category'=>'UTILITY','audience'=>'student','name'=>'dzn_term_renewal_14_days_v1','variable_order'=>array('name','course','term_end_date','payment_url')),
        'renewal.reminder_7d.student'=>array('category'=>'UTILITY','audience'=>'student','name'=>'dzn_term_renewal_7_days_v1','variable_order'=>array('name','course','term_end_date','payment_url')),
        'renewal.reminder_due.student'=>array('category'=>'UTILITY','accepted_categories'=>array('UTILITY','MARKETING'),'audience'=>'student','name'=>'dzn_term_renewal_today_v1','variable_order'=>array('name','course','payment_url')),
        'renewal.term_lapsed.student'=>array('category'=>'UTILITY','audience'=>'student','name'=>'dzn_term_expired_v1','variable_order'=>array('name','course','portal_url')),
        'booking.submitted.admin'=>array('category'=>'UTILITY','audience'=>'admin','name'=>'dzn_admin_new_intro_v1','variable_order'=>array('learner_name','course','requested_time','booking_reference','queue_url')),
        'booking.no_match.student'=>array('category'=>'UTILITY','audience'=>'student','name'=>'dzn_no_teacher_match_v1','variable_order'=>array('name','course','when','portal_url')),
        'booking.waiting_list_match_found.student'=>array('category'=>'UTILITY','audience'=>'student','name'=>'dzn_teacher_match_found_v1','variable_order'=>array('name','course','teacher','when','portal_url')),
    );

    /** @return string[] */
    public static function allowlist():array{return array_keys(self::EVENTS);}
    public static function allowlisted(string $eventKey):bool{return isset(self::EVENTS[trim($eventKey)]);}
    /** @return array{audience:string,name:string,category:string,variable_order:string[]}|null */
    public static function definition(string $eventKey):?array{return self::EVENTS[trim($eventKey)]??null;}

    /** The reviewed provider template name for one event and locale, or null when not allowlisted. */
    public static function nameForEvent(string $eventKey,string $locale):?string{
        $definition=self::definition($eventKey);$language=self::language($locale);
        if($definition===null||$language===null)return null;
        return $definition['name'];
    }
    /** @return string[] */
    public static function variableOrder(string $eventKey):array{return self::definition($eventKey)['variable_order']??array();}
    public static function audience(string $eventKey):?string{return self::definition($eventKey)['audience']??null;}
    public static function category(string $eventKey):?string{return self::definition($eventKey)['category']??null;}
    /** Meta's own language code, not the WordPress locale. */
    public static function language(string $locale):?string{
        $locale=NotificationCatalogue::normaliseLocale($locale);
        return self::LANGUAGES[$locale]??null;
    }
    /** @return array<string,string> */
    public static function languages():array{return self::LANGUAGES;}

    /** Every reviewed name/template contract, used by the approval refresh and deployment manifest. */
    /** @return array<int,array{event_key:string,audience:string,category:string,name:string,locale:string,language:string,variable_order:string[]}> */
    public static function definitions():array{
        $out=array();
        foreach(self::EVENTS as $eventKey=>$definition){
            foreach(self::LANGUAGES as $locale=>$language){
                $out[]=array(
                    'event_key'=>$eventKey,'audience'=>$definition['audience'],'category'=>$definition['category'],
                    'name'=>$definition['name'],'locale'=>$locale,'language'=>$language,
                    'variable_order'=>array_values($definition['variable_order']),
                );
            }
        }
        return $out;
    }

    /** Synthetic values for an explicit operator test; never real recipient data. */
    public static function sampleParameters():array{
        return array(
            'name'=>'باران','learner_name'=>'باران','student'=>'باران','teacher'=>'ندا','course'=>'تار','instrument'=>'تار',
            'when'=>'شنبه ۱۰ آبان ۱۴۰۵، ساعت ۱۷:۰۰ به وقت تهران',
            'requested_time'=>'شنبه ۱۰ آبان ۱۴۰۵، ساعت ۱۷:۰۰ به وقت تهران',
            'term_end_date'=>'۱۵ آذر ۱۴۰۵',
            'portal_url'=>'https://example.invalid/student-portal/',
            'payment_url'=>'https://example.invalid/student-portal/renewal/',
            'survey_url'=>'https://example.invalid/student-portal/follow-up/',
            'queue_url'=>'https://example.invalid/wp-admin/admin.php?page=dzn-academy',
            'amount'=>'۲٬۵۰۰٬۰۰۰ تومان','due_date'=>'۱۵ آذر ۱۴۰۵','paid_date'=>'۱۲ آذر ۱۴۰۵',
        );
    }
}
