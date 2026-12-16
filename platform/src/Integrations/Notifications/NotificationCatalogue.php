<?php
namespace Delnavazan\Platform\Integrations\Notifications;

use Delnavazan\Platform\Core\Support\BrandIdentity;

require_once __DIR__ . '/../../Core/Support/BrandIdentity.php';

/**
 * The single Delnavazan notification definition catalogue.
 *
 * One entry describes one business event for one audience: who produces it, who receives it, which
 * channels are permitted, which variables the message may use, which delivery authority owns it and
 * what the reviewed Persian and English copy is. The catalogue is intentionally transport-neutral and
 * WordPress-free so it can be read by the dashboard, the template library, the copy resolver and the
 * withdrawal-free contract tests.
 *
 * It does not replace the canonical Phase 2A.2-S template/workflow authority: `authority => canonical`
 * entries map onto that model, while `dedicated` entries stay with the class that owns their one-time
 * secret or operational queue. The catalogue only describes them; it never sends.
 *
 * Editorial rules for every default below:
 * - Persian is the primary voice and «درود» replaces «سلام».
 * - English is a faithful translation with the same meaning, placeholders and instructions.
 * - Customer copy never contains event keys, internal codes or review notes.
 * - Every supported event/channel/language pair carries its own copy; nothing is shared generically.
 * - `review` records the approvals that are still outstanding. It is administration metadata and is
 *   never rendered into a message.
 */
final class NotificationCatalogue {
    public const VERSION='2026-12-16';
    public const PRIMARY_LOCALE='fa-IR';
    public const SUPPORTED_LOCALES=array('fa-IR','en');

    /**
     * Every notification exposes every supported delivery method. The administrator decides which
     * methods are on for an event; a method is never removed from the workspace because a copy or a
     * producer is not ready yet. Readiness reports what each route still needs, and the copy is
     * editable before the route is enabled.
     */
    public const CHANNELS=array('website','email','whatsapp','sms');

    /**
     * Delivery truth for the mobile methods: the event keys whose producer actually calls a mobile
     * transport today, and which mobile channels it calls. WhatsApp is a closed student/admin
     * reminder surface (see MetaWhatsAppTemplateRegistry); every teacher notice is SMS through SMS.ir.
     * Security/account one-time-code events are intentionally absent.
     *
     * Keep this list in step with the producers; the notification management contract proves every
     * mapped event exists and no security event is included.
     *
     * @var array<string,string[]>
     */
    public const MOBILE_PRODUCER_CHANNELS=array(
        'booking.submitted.admin'=>array('whatsapp'),
        'booking.confirmed.student'=>array('whatsapp'),
        'booking.intro_reminder.student'=>array('whatsapp'),
        'post_intro.invitation.student'=>array('whatsapp'),
        'post_intro.survey.student'=>array('whatsapp'),
        'lesson.reminder.student'=>array('whatsapp'),
        'booking.no_match.student'=>array('whatsapp'),
        'booking.waiting_list_match_found.student'=>array('whatsapp'),
        'renewal.reminder_14d.student'=>array('whatsapp'),
        'renewal.reminder_7d.student'=>array('whatsapp'),
        'renewal.reminder_due.student'=>array('whatsapp'),
        'renewal.term_lapsed.student'=>array('whatsapp'),
        'booking.cancelled.teacher'=>array('sms'),
        'booking.coordination.teacher'=>array('sms'),
        'booking.new.teacher'=>array('sms'),
        'reschedule.change.rejected.teacher'=>array('sms'),
        'reschedule.replacement.rejected.teacher'=>array('sms'),
        'attendance.absence_reported.teacher'=>array('sms'),
        'lesson.cancelled.teacher'=>array('sms'),
        'teacher.onboarding_invitation.teacher'=>array('sms'),
        'post_intro.term_payment.teacher'=>array('sms'),
    );

    /** @return string[] The mobile channels a real producer can send for this event. */
    public static function mobileProducerChannels(string $eventKey):array{
        return array_values((array)(self::MOBILE_PRODUCER_CHANNELS[$eventKey]??array()));
    }

    /** Whether a real producer sends this mobile method for this event today. */
    public static function producesMobileChannel(string $eventKey,string $channel):bool{
        return in_array($channel,self::mobileProducerChannels($eventKey),true);
    }

    /**
     * The closed WhatsApp allowlist: a real producer must exist *and* the reviewed Meta template
     * registry must own the event. This is the single gate the channel policy and readiness read.
     */
    public static function whatsappAllowed(string $eventKey):bool{
        return self::producesMobileChannel($eventKey,'whatsapp')&&MetaWhatsAppTemplateRegistry::allowlisted($eventKey);
    }

    /** One-time secrets that a derived copy must never carry into another channel. */
    private const SECRET_VARIABLES=array('claim_code','claim_url','invitation_code');

    /** Notification categories, their editorial tone and their channel policy class. */
    public const CATEGORIES=array(
        'security'=>array('label'=>'Security & Access','description'=>'Security and one-time messages; administrator-controlled but never marketing.','policy'=>'security'),
        'account'=>array('label'=>'Account','description'=>'Essential account messages a student or teacher needs in order to continue.','policy'=>'essential'),
        'booking'=>array('label'=>'Intro Lessons','description'=>'Intro lesson requests, confirmations, cancellations, reminders and enrolment follow-up.','policy'=>'operational'),
        'lesson'=>array('label'=>'Classes & Sessions','description'=>'Lesson changes, replacement sessions, absence and operational class notices.','policy'=>'operational'),
        'payment'=>array('label'=>'Payments & Renewals','description'=>'Financial and renewal messages; editorially approved like any other operational message.','policy'=>'financial'),
        'optional'=>array('label'=>'Optional Announcements','description'=>'Non-essential news and offers; marketing consent only.','policy'=>'marketing'),
    );

    /** Task groups organise the administration workspace; categories remain the stable consent and channel-policy boundary. */
    public const TASKS=array(
        'enrolment_booking'=>array('label'=>'Enrolment & Booking','description'=>'Intro lessons, offers, enrolment preparation and booking coordination.'),
        'classes_scheduling'=>array('label'=>'Classes & Scheduling','description'=>'Lessons, attendance, replacement sessions and timetable changes.'),
        'finance_payments'=>array('label'=>'Finance & Payments','description'=>'Payment outcomes, invoices and payment actions.'),
        'renewals'=>array('label'=>'Renewals','description'=>'Upcoming, completed and failed term renewals.'),
        'accounts_onboarding'=>array('label'=>'Accounts & Onboarding','description'=>'Account access, invitations, consent and new-account setup.'),
        'support'=>array('label'=>'Support','description'=>'Member help and non-routine assistance.'),
        'system'=>array('label'=>'System','description'=>'Internal checks and operational administration notices.'),
    );

    /** Delivery authorities. A message is never re-sent by a second authority. */
    public const AUTHORITIES=array(
        'canonical'=>'Canonical notification service (S)',
        'queue'=>'Event-owned delivery queue',
        'dedicated'=>'Dedicated secure delivery (one-time secret)',
    );

    /** Implementation truth: implemented is not the same as configured or provider-verified. */
    public const IMPLEMENTATION=array(
        'implemented'=>'Implemented',
        'declared'=>'Declared; no active producer',
        'partial'=>'Partial',
    );

    /** Outstanding approvals that keep a template review-only. Administration metadata, never copy. */
    public const REVIEW=array(
        'security'=>'Security review required',
        'dedicated_authority'=>'Owned by a dedicated secure authority',
        'provider_approval'=>'Provider template approval required',
    );

    /** @return array<string,array> */
    public static function events():array{
        static $events=null;
        if($events!==null)return $events;
        $events=array();
        foreach(self::studentEvents() as $event)$events[$event['key']]=$event;
        foreach(self::teacherEvents() as $event)$events[$event['key']]=$event;
        foreach(self::adminEvents() as $event)$events[$event['key']]=$event;
        foreach(self::renewalAutomationEvents() as $event)$events[$event['key']]=$event;
        foreach(self::paymentEvents() as $event)$events[$event['key']]=$event;
        ksort($events,SORT_STRING);
        return $events;
    }

    public static function get(string $key):?array{return self::events()[$key]??null;}
    /** @return string[] */
    public static function keys():array{return array_keys(self::events());}
    /** @return string[] */
    public static function variables(string $key):array{return array_values((array)(self::get($key)['variables']??array()));}
    public static function category(string $category):?array{return self::CATEGORIES[$category]??null;}
    public static function task(string $task):?array{return self::TASKS[$task]??null;}
    /** Stable business-work grouping for the administration projection; never a send policy. */
    public static function taskKey(string $eventKey):string{
        if(str_starts_with($eventKey,'booking.')||str_starts_with($eventKey,'post_intro.'))return 'enrolment_booking';
        if(str_starts_with($eventKey,'lesson.')||str_starts_with($eventKey,'attendance.')||str_starts_with($eventKey,'reschedule.'))return 'classes_scheduling';
        if(str_starts_with($eventKey,'renewal.'))return 'renewals';
        if(str_starts_with($eventKey,'payment.'))return 'finance_payments';
        if(str_starts_with($eventKey,'teacher.'))return 'accounts_onboarding';
        return 'support';
    }
    public static function taskForEvent(string $eventKey):?array{return self::task(self::taskKey($eventKey));}
    public static function templateKey(string $eventKey,string $channel,string $locale):string{
        $key=$eventKey.'.'.$channel.'.'.self::normaliseLocale($locale);
        if(strlen($key)>64)throw new \InvalidArgumentException('notification_template_key_too_long');
        return $key;
    }
    public static function normaliseLocale(string $locale):string{
        $locale=trim($locale);
        if($locale===''||$locale==='fa'||$locale==='fa_IR'||$locale==='fa-ir'||str_starts_with(strtolower($locale),'fa'))return self::PRIMARY_LOCALE;
        if(str_starts_with(strtolower($locale),'en'))return 'en';
        return self::PRIMARY_LOCALE;
    }
    /** @return array{subject:string,body:string}|null */
    public static function defaultCopy(string $eventKey,string $channel,string $locale):?array{
        $event=self::get($eventKey);
        if($event===null)return null;
        $locale=self::normaliseLocale($locale);
        $defaults=(array)($event['defaults']??array());
        if(isset($defaults[$locale][$channel]))return (array)$defaults[$locale][$channel];
        if(isset($defaults[self::PRIMARY_LOCALE][$channel]))return (array)$defaults[self::PRIMARY_LOCALE][$channel];
        return self::derivedCopy($eventKey,$channel,$locale);
    }

    /**
     * The copy authored in exactly this language, or null. The administration workflow uses this rather
     * than `defaultCopy` so a missing English translation is reported instead of silently rendering the
     * Persian wording to an English recipient.
     *
     * An event that does not carry an explicit default for a method still gets a derived, editable
     * default from its other authored copy in the same language. The derivation never invents facts:
     * it reuses the event's own copy, keeps the required placeholders and never carries a one-time
     * secret into another channel.
     *
     * @return array{subject:string,body:string}|null
     */
    public static function exactCopy(string $eventKey,string $channel,string $locale):?array{
        $event=self::get($eventKey);
        if($event===null)return null;
        $locale=self::normaliseLocale($locale);
        $copy=$event['defaults'][$locale][$channel]??null;
        if(is_array($copy))return (array)$copy;
        return self::derivedCopy($eventKey,$channel,$locale);
    }

    /**
     * Build a usable default for a method the event has no authored copy for. The source is the
     * event's own longest-form copy in the same language, in an order that keeps the derived message
     * short enough for the target channel. A security/dedicated event is stripped of every one-time
     * secret first, so a portal, WhatsApp or SMS copy can never expose the claim code or claim link.
     *
     * @return array{subject:string,body:string}|null
     */
    private static function derivedCopy(string $eventKey,string $channel,string $locale):?array{
        $event=self::get($eventKey);
        if($event===null)return null;
        $locale=self::normaliseLocale($locale);
        $defaults=(array)($event['defaults']??array());
        $sourceChannel=self::derivationSource($defaults,$locale,$channel);
        if($sourceChannel===null)return null;
        $source=(array)$defaults[$locale][$sourceChannel];
        $body=trim((string)($source['body']??''));
        if($body==='')return null;
        $subject=trim((string)($source['subject']??''));
        if($subject==='')$subject=(string)($event['label']??$eventKey);
        $secure=(string)($event['authority']??'')==='dedicated'||(string)($event['consent']??'')==='security'||false;
        if($secure)$body=self::withoutSecrets($body);
        $variables=(array)($event['variables']??array());
        $link=self::derivedLinkVariable($event,$secure);
        if($channel==='website'){
            // The inbox row is a short summary, not a copy of the email. Take the first paragraph,
            // drop a greeting/signature if the source was the email, and keep one safe destination.
            $summary=trim((string)preg_replace('/\s+/u',' ',$body));
            $summary=(string)preg_replace('/^(درود[^،]*،|Hello[^,]*,\s*)/u','',$summary);
            $summary=(string)preg_replace('/(با احترام، دلنوازان|Delnavazan)$/u','',$summary);
            $summary=trim($summary);
            if(mb_strlen($summary)>300)$summary=mb_substr($summary,0,300);
            $body=$summary;
            if($link!==null&&!str_contains($body,'{{'.$link.'}}'))$body.=' '.($locale==='en'?'Details':'جزئیات').': {{'.$link.'}}';
            return array('subject'=>mb_substr($subject,0,60),'body'=>$body);
        }
        if($channel==='sms'){
            // SMS is a short notification, never the email body. Use the state-specific opening of
            // the event's own copy (placeholders removed), then re-add only the required time and one
            // safe destination, so the message stays inside two UCS-2 segments and never collides
            // with a sibling state's SMS.
            $excerpt=trim((string)preg_replace('/\s+/u',' ',(string)preg_replace('/\{\{[^}]*\}\}/','',$body)));
            $parts=array(mb_substr($excerpt,0,80));
            if(in_array('when',$variables,true))$parts[]='{{when}}';
            if($link!==null)$parts[]='{{'.$link.'}}';
            return array('body'=>($locale==='en'?'Delnavazan: ':'دلنوازان: ').implode(' — ',array_filter($parts)));
        }
        if($channel==='whatsapp'){
            $body=trim((string)preg_replace('/\s+/u',' ',$body));
            if(mb_strlen($body)>600)$body=mb_substr($body,0,600);
            if($link!==null&&!str_contains($body,'{{'.$link.'}}'))$body.=' '.($locale==='en'?'Details':'جزئیات').': {{'.$link.'}}';
            return array('body'=>($locale==='en'?'Hello, ':'درود، ').$body);
        }
        if($channel==='email'){
            if($locale==='en'){
                if(preg_match('/^\s*Hello\b/i',$body)!==1)$body="Hello,\n\n".$body;
                $body.="\n\nDelnavazan";
            }else{
                if(str_starts_with(ltrim($body),'درود')!==true)$body="درود،\n\n".$body;
                $body.="\n\nبا احترام، دلنوازان";
            }
            if($link!==null&&!str_contains($body,'{{'.$link.'}}'))$body.=($locale==='en'?"\n\nDetails:\n": "\n\nجزئیات:\n").'{{'.$link.'}}';
        }
        if($channel==='email')$subject=mb_substr($subject,0,60);
        return array('subject'=>$subject,'body'=>$body);
    }

    /** @param array<string,array<string,array<string,string>>> $defaults */
    private static function derivationSource(array $defaults,string $locale,string $channel):?string{
        $order=match($channel){
            'website'=>array('email','whatsapp','sms'),
            'email'=>array('website','whatsapp','sms'),
            'whatsapp'=>array('website','sms','email'),
            'sms'=>array('website','whatsapp','email'),
            default=>array(),
        };
        foreach($order as $candidate){
            $copy=$defaults[$locale][$candidate]??null;
            if(is_array($copy)&&trim((string)($copy['body']??''))!=='')return $candidate;
        }
        return null;
    }

    /** The one destination a derived message may safely use; never a one-time claim link. */
    private static function derivedLinkVariable(array $event,bool $secure):?string{
        $variables=(array)($event['variables']??array());
        $order=$secure?array('portal_url','teacher_portal_url','payment_url','survey_url','join_url'):array('portal_url','teacher_portal_url','payment_url','survey_url','join_url','claim_url');
        foreach($order as $code)if(in_array($code,$variables,true))return $code;
        return null;
    }

    private static function withoutSecrets(string $body):string{
        foreach(self::SECRET_VARIABLES as $variable){
            $body=str_replace('{{'.$variable.'}}','',$body);
        }
        return trim((string)preg_replace('/[ \t]+\n/u',"\n",$body));
    }

    /**
     * The approvals still outstanding for an event. Empty means the copy is publishable through the
     * normal workflow; a non-empty list keeps it review-only and is shown to the administrator.
     *
     * @return string[]
     */
    public static function reviewFor(string $eventKey):array{
        $event=self::get($eventKey);
        return is_array($event['review']??null)?array_values($event['review']):array();
    }

    /** @return string[] Human-readable review reasons for one event. */
    public static function reviewReasons(string $eventKey):array{
        $out=array();
        foreach(self::reviewFor($eventKey) as $code)$out[]=(string)(self::REVIEW[$code]??$code);
        return $out;
    }

    /**
     * Coverage of the authored defaults. Pure catalogue maths: it proves every supported
     * event/channel/language pair has its own copy and never counts a Persian fallback as English.
     *
     * @return array{events:int,channel_pairs:int,required:int,present:int,missing:array<int,array>}
     */
    public static function coverage():array{
        $events=0;$pairs=0;$required=0;$present=0;$missing=array();
        foreach(self::events() as $eventKey=>$event){
            $events++;
            foreach((array)$event['channels'] as $channel){
                $pairs++;
                foreach(self::SUPPORTED_LOCALES as $locale){
                    $required++;
                    $copy=self::exactCopy($eventKey,(string)$channel,$locale);
                    if(is_array($copy)&&trim((string)($copy['body']??''))!==''){$present++;continue;}
                    $missing[]=array('event_key'=>$eventKey,'channel'=>(string)$channel,'locale'=>$locale,'template_key'=>self::templateKey($eventKey,(string)$channel,$locale));
                }
            }
        }
        return array('events'=>$events,'channel_pairs'=>$pairs,'required'=>$required,'present'=>$present,'missing'=>$missing);
    }

    /** The example values the dashboard previews with; never real recipient data. */
    public static function previewVariables(string $eventKey):array{
        $event=self::get($eventKey);
        $examples=array(
            'name'=>'باران','student'=>'باران','teacher'=>'استاد ندا','instrument'=>'تار','course'=>'تار','when'=>'شنبه ۱۰ آبان ۱۴۰۵، ساعت ۱۷:۰۰',
            'timezone'=>'Asia/Tehran','date'=>'شنبه ۱۰ آبان ۱۴۰۵، ساعت ۱۷:۰۰','join_url'=>'https://meet.example.invalid/abc-defg-hij','portal_url'=>'https://example.invalid/student-portal/',
            'teacher_portal_url'=>'https://example.invalid/teacher-portal/','claim_url'=>'https://example.invalid/claim/','claim_code'=>'[one-time code]',
            'invitation_code'=>'[one-time code]','payment_url'=>'https://example.invalid/pay/','amount'=>'۲٬۵۰۰٬۰۰۰ تومان','due_date'=>'۱۵ آبان ۱۴۰۵',
            'survey_url'=>'https://example.invalid/student-portal/?post_intro_survey=1#dzn-post-intro-survey',
            'absence_url'=>'https://example.invalid/teacher-portal/absence/',
            'attendance_review_url'=>'https://example.invalid/attendance-review/',
            'queue_url'=>'https://example.invalid/booking-queue/',
            'hold_status_note'=>'مهلت نگه‌داشتن این جایگاه در حال پایان است.',
            'paid_date'=>'۱۲ آبان ۱۴۰۵','previous_when'=>'شنبه ۱۰ آبان ۱۴۰۵، ساعت ۱۷:۰۰','new_when'=>'یکشنبه ۱۱ آبان ۱۴۰۵، ساعت ۱۸:۰۰','current_when'=>'شنبه ۱۰ آبان ۱۴۰۵، ساعت ۱۷:۰۰',
            'term'=>'ترم پاییز ۱۴۰۵','reason'=>'پرداخت ناموفق بود',
            'remaining_sessions'=>'۴','term_end_date'=>'۱۵ آذر ۱۴۰۵',
            'instalment_note'=>'ترم جاری شما دو قسطی است و ۲ از ۲ قسط پرداخت شده است. ترم بعد را می‌توانید یکجا یا در دو قسط پرداخت کنید.',
            'response_window'=>'۶ ساعت','response_deadline'=>'پنجشنبه ۶ آبان ۱۴۰۵، ساعت ۱۷:۰۰',
        );
        $out=array();
        foreach(self::variables($eventKey) as $variable)$out[$variable]=$examples[$variable]??'['.$variable.']';
        return $out;
    }
    /** Synthetic data must never be mistaken for a real message. */
    public static function previewNotice(string $locale=self::PRIMARY_LOCALE):string{
        if(self::normaliseLocale($locale)==='en')return 'Preview with synthetic data — no message is sent.';
        return 'پیش‌نمایش با داده‌های ساختگی — هیچ پیامی ارسال نمی‌شود.';
    }
    /**
     * Sensitive classification. This is a presentation and review signal only: every notification,
     * including security, account and payment notices, remains administrator-controlled.
     */
    public static function isMandatory(string $eventKey):bool{
        $event=self::get($eventKey);
        if($event===null)return true;
        $category=(string)($event['category']??'');
        return in_array($category,array('security','account','payment'),true)||!empty($event['mandatory_override']);
    }
    public static function categoryPolicy(string $eventKey):string{
        $event=self::get($eventKey);
        return (string)(self::CATEGORIES[(string)($event['category']??'')]['policy']??'operational');
    }

    // ------------------------------------------------------------------ student events

    private static function studentEvents():array{
        $out=array();
        $cancel=BrandIdentity::introCancellationLink();
        $out[]=self::event('booking.confirmed.student','Intro Lesson Confirmed','booking','student','BookingCalendarProjectionService','queue',array('email','website','whatsapp'),'operational',true,array('name','teacher','course','when','portal_url'),'booking.confirmed',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>"دلنوازان · کلاس آشنایی شما تأیید شد",'body'=> <<<'COPY'
درود {{name}}،

کلاس آشنایی «{{course}}» با {{teacher}} تأیید شد.

زمان کلاس: {{when}}

این کلاس در محیط کلاس آنلاین دلنوازان برگزار می‌شود. لطفاً کمی پیش از زمان کلاس وارد حساب کاربری خود شوید و از همان‌جا به کلاس بپیوندید.

برای مشاهده برنامه کلاس‌ها و ورود به کلاس، از دکمه زیر استفاده کنید.

[button url="{{portal_url}}" style="primary"]
ورود به حساب کاربری
[/button]

در صورت نیاز به لغو کلاس آشنایی، لطفاً از طریق واتساپ با ما در ارتباط باشید.

[button url="https://wa.me/61413413004?text=%D9%84%D8%BA%D9%88%20%DA%A9%D9%84%D8%A7%D8%B3%20%D8%A2%D8%B4%D9%86%D8%A7%DB%8C%DB%8C" style="whatsapp"]
درخواست لغو کلاس آشنایی
[/button]

با احترام،
آکادمی موسیقی دلنوازان
COPY
                ),
                'website'=>array('subject'=>"کلاس آشنایی تأیید شد",'body'=>"کلاس آشنایی «{{course}}» با {{teacher}} در {{when}} برگزار می‌شود. برای لغو کلاس آشنایی به واتساپ دلنوازان پیام دهید: https://wa.me/61413413004?text=%D9%84%D8%BA%D9%88%20%DA%A9%D9%84%D8%A7%D8%B3%20%D8%A2%D8%B4%D9%86%D8%A7%DB%8C%DB%8C"),
                'sms'=>array('body'=>'دلنوازان: کلاس آشنایی {{course}} با {{teacher}} در {{when}} تأیید شد. حساب: {{portal_url}}'),
                'whatsapp'=>array('body'=>"درود {{name}}،\n\nکلاس آشنایی «{{course}}» با {{teacher}} در {{when}} تأیید شد.\n\nاین کلاس در محیط کلاس آنلاین دلنوازان برگزار می‌شود.\nلینک حضور در کلاس ۳۰ دقیقه قبل از شروع کلاس در حساب کاریری شما در دسترس قرار خواهد گرفت.\nبعد از ورود منتظر استاد بمانید تا شما را به کلاس وارد کند.\n\nحساب کاربری شما  {{portal_url}}\n\nبرای لغو کلاس آشنایی، به واتساپ دلنوازان پیام دهید:\nhttps://wa.me/61413413004?text=%D9%84%D8%BA%D9%88%20%DA%A9%D9%84%D8%A7%D8%B3%20%D8%A2%D8%B4%D9%86%D8%A7%DB%8C%DB%8C"),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · your orientation class is confirmed','body'=>"Hello {{name}},\n\nYour orientation {{course}} class with {{teacher}} is confirmed.\n\nTime: {{when}}\n\nThis class takes place in the Delnavazan online classroom. Open your account a few minutes early and start the class from there. Please keep class access private.\n\nTo cancel the intro class, message Delnavazan on WhatsApp:\n{$cancel}\n\nOpen your account to see your class schedule:\n{{portal_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'Orientation class confirmed','body'=>'Your orientation {{course}} class with {{teacher}} is scheduled for {{when}}. To cancel the intro class, message Delnavazan on WhatsApp: '.$cancel),
                'sms'=>array('body'=>'Delnavazan: orientation {{course}} with {{teacher}} on {{when}} is confirmed. Account: {{portal_url}}'),
                'whatsapp'=>array('body'=>'Hello {{name}}, your orientation {{course}} class with {{teacher}} is confirmed for {{when}}. The class takes place in the Delnavazan online classroom — account: {{portal_url}} To cancel the intro class, use the “Cancel intro class” button. — Delnavazan'),
            ),
        ));
        $out[]=self::event('booking.rescheduled.student','Intro Lesson Rescheduled','booking','student','IntroLessonLifecycleService','queue',array('email','website','whatsapp'),'operational',true,array('name','teacher','course','when','portal_url'),'booking.rescheduled',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · زمان کلاس آشنایی تغییر کرد','body'=>"درود {{name}}،\n\nزمان کلاس آشنایی «{{course}}» با {{teacher}} به {{when}} تغییر کرد.\n\nجزئیات در حساب کاربری:\n{{portal_url}}\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'زمان کلاس آشنایی تغییر کرد','body'=>'زمان کلاس آشنایی «{{course}}» با {{teacher}} به {{when}} تغییر کرد.'),
                'whatsapp'=>array('body'=>'درود {{name}} عزیز،

 زمان کلاس آشنایی «{{course}}» با {{teacher}} به {{when}} تغییر کرد.

 جزئیات در حساب کاربری شماست: {{portal_url}}

— دلنوازان'),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · introductory lesson rescheduled','body'=>"Hello {{name}},\n\nYour introductory {{course}} lesson with {{teacher}} has been rescheduled to {{when}}.\n\nOpen your account:\n{{portal_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'Introductory lesson rescheduled','body'=>'Your {{course}} lesson with {{teacher}} is now at {{when}}.'),
                'whatsapp'=>array('body'=>'Hello {{name}}, your introductory {{course}} lesson with {{teacher}} has been rescheduled to {{when}}. Details in your account: {{portal_url}} — Delnavazan'),
            ),
        ));
        $out[]=self::event('post_intro.invitation.student','Enrolment Ready','booking','student','PostIntroPreparationService','queue',array('email','website'),'operational',true,array('name','teacher','course','portal_url'),'post_intro.invitation',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>"دلنوازان · ثبت‌نام شما آمادهٔ تکمیل است",'body'=>"درود {{name}}،\n\nخوشحالیم که جلسه آشنایی شما با استاد {{teacher}} برای کلاس «{{course}}» برگزار شد.\nاگر مایل به ادامه همکاری با همین استاد هستید، می‌توانید به‌راحتی ثبت‌نام خود را تکمیل کنید.\n\nاین جایگاه فقط حدود یک هفته برای شما نگه داشته می‌شود؛ اگر ثبت‌نام و پرداخت تکمیل نشود، جایگاه آزاد می‌شود و در دسترس هنرجویان دیگر قرار می‌گیرد.\n\nمراحل ثبت‌نام و شروع کلاس‌ها\n\n۱. ورود به حساب کاربری\nاز طریق لینک زیر وارد حساب کاربری خود شوید و به بخش پرداخت بروید:\n{{portal_url}}\n\n۲. انتخاب روش پرداخت\nشما می‌توانید هزینه دوره ۱۲ جلسه‌ای را به یکی از دو روش زیر پرداخت کنید:\nپرداخت کامل هزینه دوره ۱۲ جلسه‌ای\nپرداخت هزینه دوره در دو قسط\n\n۳. فعال شدن دوره و برنامه کلاس‌ها\nبلافاصله پس از تکمیل پرداخت، دوره جدید شما به‌صورت خودکار در حساب کاربری فعال می‌شود و فهرست ۱۲ جلسه در اختیارتان قرار می‌گیرد.\n\nبرنامه کلاس‌های شما\nکلاس‌های دوره جدید به‌صورت پیش‌فرض با همان مدرس، در همان روز و ساعت جلسه آشنایی برنامه‌ریزی می‌شوند.\nاگر بخواهید روز یا ساعت کلاس را تغییر دهید، می‌توانید مستقیماً با مدرس خود هماهنگ کنید.\n\nهمراه شما در طول دوره\nدر هر دوره ۱۲ جلسه‌ای، امکان استفاده از دو جلسه جبرانی را دارید.\nجلسات جبرانی استفاده‌نشده به دوره بعد منتقل نمی‌شوند.\n\nاگر درباره برنامه کلاس‌ها، ثبت‌نام، پرداخت یا هر موضوع دیگری سؤالی داشتید، می‌توانید مستقیماً با پشتیبانی دلنوازان در ارتباط باشید.\n\nبرای تکمیل ثبت‌نام و شروع دوره، از اینجا وارد حساب کاربری خود شوید:\n{{portal_url}}\n\nاگر در هر مرحله به راهنمایی نیاز داشتید یا سؤالی دارید، از طریق واتساپ با ما در ارتباط باشید. با خوشحالی کمکتان می‌کنیم.\nبا مهر،\nتیم دلنوازان"),
                'website'=>array('subject'=>"ثبت‌نام شما آمادهٔ تکمیل است",'body'=>"کلاس آشنایی «{{course}}» با {{teacher}} برگزار شد. این جایگاه فقط حدود یک هفته نگه داشته می‌شود؛ اگر ثبت‌نام و پرداخت تکمیل نشود، جایگاه آزاد می‌شود. برای تکمیل ثبت‌نام به حساب کاربری بروید."),
                'whatsapp'=>array('body'=>'درود {{name}}، جلسهٔ آشنایی «{{course}}» با {{teacher}} برگزار شد و جایگاه ثبت‌نام شما آماده است.

این جایگاه حدود یک هفته نگه داشته می‌شود. برای تکمیل ثبت‌نام و پرداخت وارد حساب کاربری شوید:
{{portal_url}}

برنامهٔ کلاس‌ها با همان مدرس و همان روز و ساعت جلسهٔ آشنایی تنظیم می‌شود. — دلنوازان'),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Your Delnavazan enrolment is ready','body'=>"Hello {{name}},\n\nYour introductory {{course}} lesson with {{teacher}} has been recorded as delivered. You can now complete payment and confirm your enrolment with the same Teacher.\n\nThis place is held for about one week only. If enrolment and payment are not completed, the place is released for other students.\n\nOpen your account:\n{{portal_url}}\n\nYour enrolment, weekly schedule and future lessons are activated automatically after the payment is verified, and no further Teacher approval is required.\n\nDelnavazan"),
                'website'=>array('subject'=>'Your enrolment is ready','body'=>'Your introductory {{course}} lesson with {{teacher}} has been recorded as delivered. This place is held for about one week only; if enrolment and payment are not completed, it is released for other students. Complete your enrolment in your account.'),
                'whatsapp'=>array('body'=>'Hello {{name}}, your enrolment in {{course}} with {{teacher}} is ready to complete. The place is held for about one week. Complete payment: {{portal_url}} — Delnavazan'),
            ),
        ));
        $out[]=self::event('post_intro.survey.student','Enrolment Follow-up','booking','student','PostIntroSurveyWorker','queue',array('email','website'),'operational',true,array('name','teacher','course','hold_status_note','survey_url','portal_url'),'post_intro.survey',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · فرصت ثبت‌نام شما','body'=>"درود {{name}}،\n\n{{hold_status_note}} ثبت‌نام کلاس «{{course}}» با {{teacher}} تکمیل نشده است.\n\nاگر تصمیم به ادامه نگرفته‌اید، لطفاً به ما بگویید چه چیزی مانع شد تا بتوانیم کمک کنیم. چند گزینهٔ پیشنهادی:\n- با این مدرس راحت نبودم و مایلم مدرس دیگری را امتحان کنم\n- زمان کلاس مناسب نبود\n- هزینه یا شرایط پرداخت مناسب نبود\n- دلیل دیگری داشتم\n\nمی‌توانید انتخاب کنید که با شما تماس بگیریم، فعلاً ادامه ندهید، یا فقط نظرتان را ثبت کنید.\n\nبرای ثبت پاسخ به حساب کاربری بروید:\n{{survey_url}}\n\nحساب کاربری:\n{{portal_url}}\n\nپاسخ شما فقط برای پیگیری و رفع نگرانی استفاده می‌شود.\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'چرا ثبت‌نام را ادامه ندادید؟','body'=>'{{hold_status_note}} اگر ادامه نمی‌دهید، دلیل را از حساب کاربری برای کلاس «{{course}}» با {{teacher}} ثبت کنید تا بتوانیم کمک کنیم.'),
                'whatsapp'=>array('body'=>"درود {{name}} عزیز،\n\nثبت‌نام شما در دوره «{{course}}» با استاد {{teacher}} هنوز تکمیل نشده است.\nبرای نهایی‌کردن ثبت‌نام، لطفا به حساب کاربری خود مراجعه کنید.\n\nپس از تکمیل ثبت نام، جلسات آموزشی شما به‌صورت خودکار در حساب کاربری‌تان ایجاد می‌شوند.\nاگر پرسشی دارید یا به راهنمایی نیاز دارید، خوشحال می‌شویم با ما در تماس باشید.\n\n{{survey_url}}\n\nبا مهر،\nتیم دلنوازان"),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · your enrolment follow-up','body'=>"Hello {{name}},\n\n{{hold_status_note}} Your {{course}} enrolment with {{teacher}} is not complete.\n\nIf you have decided not to continue, please tell us what got in the way so we can help. Suggested reasons:\n- I did not feel comfortable with this Teacher and would like to try another\n- The class time did not work\n- The price or payment terms did not work\n- Something else\n\nYou can ask us to contact you, say you do not want to continue for now, or simply record your feedback.\n\nAnswer in your account:\n{{survey_url}}\n\nStudent account:\n{{portal_url}}\n\nYour answer is used only to follow up and resolve your concern.\n\nDelnavazan"),
                'website'=>array('subject'=>'Why did you not continue?','body'=>'{{hold_status_note}} If you are not continuing, record the reason in your account for {{course}} with {{teacher}} so we can help.'),
                'whatsapp'=>array('body'=>"Hello {{name}},\n\nYour enrolment in the {{course}} course with teacher {{teacher}} is not complete yet.\nTo finish it, please open your account.\n\nAfter the enrolment is complete, your lessons are created automatically in your account.\nIf you have a question or need help, we are happy to hear from you.\n\n{{survey_url}}\n\nWith thanks,\nDelnavazan Team"),
            ),
        ));
        $out[]=self::event('renewal.reminder.student','Term Renewal Reminder','payment','student','RenewalReminderWorker','queue',array('email','website'),'financial',true,array('name','course','teacher','remaining_sessions','term_end_date','instalment_note','payment_url','portal_url'),'renewal.reminder',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · یادآوری تمدید ترم','body'=>"درود {{name}}،\n\nفقط {{remaining_sessions}} جلسه از ترم «{{course}}» با {{teacher}} باقی مانده است.\n\nبرای حفظ جایگاه کلاس، تمدید ترم را از بخش پرداخت حساب کاربری تکمیل کنید.\n\n{{instalment_note}}\n\nمهلت: {{term_end_date}}\n\nپرداخت و تمدید:\n{{payment_url}}\n\nحساب کاربری:\n{{portal_url}}\n\nاگر تا پایان ترم پرداخت را تکمیل نکنید یا با مدرس یا آکادمی هماهنگ نکنید، این جایگاه آزاد می‌شود و در دسترس هنرجویان دیگر قرار می‌گیرد.\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'یادآوری تمدید ترم','body'=>'فقط {{remaining_sessions}} جلسه از ترم «{{course}}» باقی مانده است. {{instalment_note}} برای حفظ جایگاه، از بخش پرداخت حساب کاربری تمدید کنید.'),
                'whatsapp'=>array('body'=>'درود {{name}}،

فقط {{remaining_sessions}} جلسه از ترم «{{course}}» با {{teacher}} باقی مانده است. برای حفظ جایگاه، تمدید را از بخش پرداخت حساب کاربری تکمیل کنید.

{{instalment_note}}

مهلت: {{term_end_date}} — پرداخت: {{payment_url}} — حساب: {{portal_url}} — دلنوازان'),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · term renewal reminder','body'=>"Hello {{name}},\n\nOnly {{remaining_sessions}} sessions remain in your {{course}} term with {{teacher}}.\n\nTo keep your place, complete the renewal from the payments section of your account.\n\n{{instalment_note}}\n\nDeadline: {{term_end_date}}\n\nPay and renew:\n{{payment_url}}\n\nStudent account:\n{{portal_url}}\n\nIf payment is not completed by the end of the term and you have not spoken with your Teacher or the academy, this place will be released for other students.\n\nDelnavazan"),
                'website'=>array('subject'=>'Term renewal reminder','body'=>'Only {{remaining_sessions}} sessions remain in your {{course}} term. {{instalment_note}} Renew from the payments section to keep your place.'),
                'whatsapp'=>array('body'=>'Hello {{name}}, only {{remaining_sessions}} sessions remain in your {{course}} term with {{teacher}}. To keep your place, complete the renewal from the payments section of your account. {{instalment_note}} Deadline: {{term_end_date}} — {{payment_url}} — Account: {{portal_url}} — Delnavazan'),
            ),
        ));
        $out[]=self::event('booking.intro_reminder.student','Intro Class Reminder','booking','student','IntroReminderWorker','queue',array('email','website','whatsapp'),'operational',true,array('name','course','teacher','instrument','when','timezone','teacher_time','term_schedule','portal_url'),'booking.intro_reminder',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>"دلنوازان · یادآوری کلاس آشنایی رایگان",'body'=>"درود {{name}}،\n\nیادآوری می‌کنیم که کلاس آشنایی رایگان «{{instrument}}» شما با {{teacher}} در زمان زیر برگزار می‌شود:\n\n{{when}} — بر اساس منطقهٔ زمانی شما: {{timezone}}\n\nزمان کلاس به وقت محلی مدرس: {{teacher_time}}\n\nبرای ورود به کلاس، با نام کاربری و رمز عبوری که هنگام ساخت حساب کاربری انتخاب کردید وارد شوید و دکمهٔ «ورود به کلاس» را بزنید. مدرس در زمان کلاس شما را به اتاق دعوت می‌کند.\n\nاین جلسه رایگان است و برای آشنایی با دوره برگزار می‌شود؛ سؤال‌هایتان دربارهٔ محتوا، تمرین و مسیر یادگیری را بپرسید تا با شناخت بهتری تصمیم بگیرید.\n\nاگر ساز ندارید، استاد شما می‌تواند برای خرید ساز و لوازم جانبی و کتاب‌ها شما را راهنمایی کند.\n\nبرای لغو کلاس آشنایی، به واتساپ دلنوازان پیام دهید:\nhttps://wa.me/61413413004?text=%D9%84%D8%BA%D9%88%20%DA%A9%D9%84%D8%A7%D8%B3%20%D8%A2%D8%B4%D9%86%D8%A7%DB%8C%DB%8C\n\nورود به حساب کاربری:\n{{portal_url}}\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>"یادآوری کلاس آشنایی رایگان",'body'=>"کلاس آشنایی رایگان {{instrument}} با {{teacher}} در {{when}} بر اساس منطقهٔ زمانی {{timezone}} برگزار می‌شود. برای ورود به کلاس از وبسایت دلنوازان با نام کاربری و رمز خود وارد شوید و دکمهٔ «ورود به کلاس» را بزنید؛ مدرس شما را وارد می‌کند.\n\nبرای لغو کلاس آشنایی به واتساپ دلنوازان پیام دهید: https://wa.me/61413413004?text=%D9%84%D8%BA%D9%88%20%DA%A9%D9%84%D8%A7%D8%B3%20%D8%A2%D8%B4%D9%86%D8%A7%DB%8C%DB%8C"),
                'whatsapp'=>array('body'=>"درود {{name}}، این یادآوری کلاس آشنایی {{course}} شما با استاد {{teacher}} است که برای {{when}} برنامه‌ریزی شده است.\nبرای دیدن جزئیات کلاس، حساب کاربری خود را باز کنید: {{portal_url}}\nاگر نمی‌توانید در کلاس شرکت کنید، دکمهٔ «لغو کلاس آشنایی» را بزنید.\nتیم دلنوازان"),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · free introductory class reminder','body'=>"Hello {{name}},\n\nThis is a reminder that your free introductory {{instrument}} class with {{teacher}} takes place at:\n\n{{when}} — based on your timezone: {{timezone}}\n\nTeacher local time: {{teacher_time}}\n\nTo join, sign in with the username and password you chose when you created your account, then use the Class button. Your Teacher will let you into the room when they are ready.\n\nThis session is free and is your chance to understand the course; ask about the content, practice and learning path so you can decide with confidence.\n\nTo cancel the intro class, message Delnavazan on WhatsApp:\n{$cancel}\n\nOpen your account:\n{{portal_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'Free introductory class reminder','body'=>'Your free introductory {{instrument}} class with {{teacher}} is at {{when}}, based on your timezone ({{timezone}}). Sign in to Delnavazan with your username and password and use the Class button; your Teacher will admit you. To cancel the intro class, message Delnavazan on WhatsApp: '.$cancel),
                'whatsapp'=>array('body'=>"Hello {{name}}, this is a reminder that your introductory {{course}} lesson with teacher {{teacher}} is scheduled for {{when}}.\nTo see the lesson details, open your account: {{portal_url}}\nIf you cannot attend, press the “Cancel intro lesson” button.\nDelnavazan Team"),
            ),
        ));
        $out[]=self::event('lesson.reminder.student','Class Reminder','lesson','student','LessonLifecycleNotificationService','queue',array('email','website','whatsapp','sms'),'operational',true,array('name','course','teacher','when','portal_url','absence_url'),'lesson.reminder',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>"دلنوازان · یادآوری کلاس",'body'=>"درود {{name}}،\n\nیادآوری می‌کنیم که کلاس «{{course}}» شما با {{teacher}} در {{when}} برگزار می‌شود.\n\nبرای ورود به کلاس به حساب کاربری بروید:\n{{portal_url}}\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>"یادآوری کلاس",'body'=>"کلاس «{{course}}» شما با {{teacher}} در {{when}} برگزار می‌شود."),
                'whatsapp'=>array('body'=>'درود {{name}} عزیز،

کلاس {{course}} شما با {{teacher}} در {{when}} برگزار می‌شود.
برای ورود به کلاس به حساب کاربری بروید: {{portal_url}}

 — دلنوازان'),
                'sms'=>array('body'=>'دلنوازان: یادآوری کلاس {{course}} با {{teacher}} در {{when}}. حساب: {{portal_url}}'),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · class reminder','body'=>"Hello {{name}},\n\nThis is a reminder that your {{course}} class with {{teacher}} takes place on {{when}}.\n\nBefore you join, turn off Studio sound or noise cancellation in Google Meet → Settings → Audio so the instrument is heard correctly. The setting is per Google account and per device.\n\nOpen your account for the details and to join the class:\n{{portal_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'Class reminder','body'=>'Your {{course}} class with {{teacher}} takes place on {{when}}.'),
                'whatsapp'=>array('body'=>'Hello {{name}}, your {{course}} class with {{teacher}} takes place on {{when}}. Join the class from your account: {{portal_url}} — Delnavazan'),
                'sms'=>array('body'=>'Delnavazan: class reminder {{course}} with {{teacher}} on {{when}}. Account: {{portal_url}}'),
            ),
        ));
        $out[]=self::event('lesson.cancelled.student','Class Cancelled','lesson','student','LessonLifecycleNotificationService','queue',array('email','website','whatsapp','sms'),'operational',true,array('name','course','teacher','when','portal_url'),'lesson.cancelled',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · کلاس لغو شد','body'=>"درود {{name}}،\n\nکلاس «{{course}}» شما با {{teacher}} در {{when}} لغو شد.\n\nاگر برای هماهنگی جلسهٔ جبرانی به کمک نیاز دارید، از حساب کاربری با ما در تماس باشید:\n{{portal_url}}\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'کلاس لغو شد','body'=>'کلاس «{{course}}» با {{teacher}} در {{when}} لغو شد.'),
                'whatsapp'=>array('body'=>'درود {{name}}،

کلاس «{{course}}» شما با {{teacher}} در {{when}} لغو شد.

اگر برای هماهنگی جلسهٔ جبرانی با استاد خود هماهنگی کنید.
{{portal_url}}

با احترام، دلنوازان'),
                'sms'=>array('body'=>'دلنوازان: کلاس {{course}} با {{teacher}} در {{when}} لغو شد. حساب: {{portal_url}}'),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · class cancelled','body'=>"Hello {{name}},\n\nYour {{course}} class with {{teacher}} on {{when}} has been cancelled.\n\nIf you need help arranging a replacement session, contact us through your account:\n{{portal_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'Class cancelled','body'=>'Your {{course}} class with {{teacher}} on {{when}} was cancelled.'),
                'whatsapp'=>array('body'=>'Hello {{name}}, your {{course}} class with {{teacher}} on {{when}} has been cancelled. Contact us from your account to arrange a replacement session: {{portal_url}} — Delnavazan'),
                'sms'=>array('body'=>'Delnavazan: class {{course}} with {{teacher}} on {{when}} was cancelled. Account: {{portal_url}}'),
            ),
        ));
        $out[]=self::event('booking.no_match.student','No Teacher Match','booking','student','BookingNoMatchWhatsAppWorker','queue',array('email','website','whatsapp'),'operational',true,array('name','course','when','portal_url'),'booking.no_match',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · هنوز مدرسی برای کلاس شما پیدا نشده','body'=>"درود {{name}}،\n\nبرای درخواست کلاس آشنایی «{{course}}» در {{when}} هنوز مدرس مناسبی پیدا نشده است.\n\nدرخواست شما حفظ شده و به محض پیدا شدن مدرس، برای هماهنگی با شما تماس می‌گیریم.\n\nجزئیات در حساب کاربری:\n{{portal_url}}\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'هنوز مدرسی برای کلاس شما پیدا نشده','body'=>'برای کلاس آشنایی «{{course}}» در {{when}} هنوز مدرس مناسبی پیدا نشده است. درخواست شما حفظ شده و به محض پیدا شدن مدرس با شما تماس می‌گیریم.'),
                'whatsapp'=>array('body'=>"درود {{name}} عزیز،\nبرای کلاس آشنایی «{{course}}» در {{when}} هنوز مدرس مناسبی پیدا نشده است.\nدرخواست شما حفظ شده و به محض پیدا شدن مدرس با شما هماهنگ می‌کنیم.\nجزئیات در حساب کاربری: {{portal_url}}\nدلنوازان"),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · no matching teacher yet','body'=>"Hello {{name}},\n\nWe could not find a teacher matching your {{course}} introduction request for {{when}} yet.\n\nYour request is kept, and we will contact you to arrange a time as soon as a teacher is available.\n\nDetails in your account:\n{{portal_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'No matching teacher yet','body'=>'We could not find a teacher matching your {{course}} request for {{when}} yet. Your request is kept and we will contact you as soon as a teacher is available.'),
                'whatsapp'=>array('body'=>'Hello {{name}}, we could not find a teacher matching your {{course}} introduction request for {{when}} yet. Your request is kept, and we will contact you as soon as a teacher is available. Details: {{portal_url}} — Delnavazan'),
            ),
        ));
        $out[]=self::event('booking.waiting_list_match_found.student','Waiting List Match Found','booking','student','AcademyTabView','queue',array('email','website','whatsapp'),'operational',true,array('name','course','teacher','when','portal_url'),'booking.waiting_list_match_found',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · مدرس برای کلاس شما پیدا شد','body'=>"درود {{name}}،\n\nمدرس مناسبی برای کلاس آشنایی «{{course}}» شما پیدا شد.\n\nپیشنهاد ما: {{when}} با {{teacher}}\n\nاگر زمان دیگری را ترجیح می‌دهید، به ما اطلاع دهید تا هماهنگ کنیم.\n\nجزئیات در حساب کاربری:\n{{portal_url}}\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'مدرس برای کلاس شما پیدا شد','body'=>'مدرس مناسبی برای کلاس «{{course}}» پیدا شد. پیشنهاد: {{when}} با {{teacher}}. اگر زمان دیگری ترجیح می‌دهید به ما اطلاع دهید.'),
                'whatsapp'=>array('body'=>"درود {{name}} عزیز،\nمدرس مناسبی برای کلاس آشنایی «{{course}}» شما پیدا شد.\nپیشنهاد ما: {{when}} با {{teacher}}.\nاگر زمان دیگری را ترجیح می‌دهید، به ما اطلاع دهید تا هماهنگ کنیم.\nجزئیات در حساب کاربری: {{portal_url}}\nدلنوازان"),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · a teacher is ready for you','body'=>"Hello {{name}},\n\nWe found a teacher for your {{course}} introduction class.\n\nProposed time: {{when}} with {{teacher}}\n\nIf you prefer a different time, let us know and we will arrange it.\n\nDetails in your account:\n{{portal_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'A teacher is ready for you','body'=>'We found a teacher for your {{course}} class. Proposed: {{when}} with {{teacher}}. If you prefer a different time, let us know.'),
                'whatsapp'=>array('body'=>'Hello {{name}}, we found a teacher for your {{course}} introduction class. Proposed: {{when}} with {{teacher}}. If you prefer a different time, let us know and we will arrange it. Details: {{portal_url}} — Delnavazan'),
            ),
        ));
        return $out;
    }

    // ------------------------------------------------------------------ teacher events

    private static function teacherEvents():array{
        $out=array();
        $out[]=self::event('attendance.absence_reported.teacher','Student Absence Notice','lesson','teacher','CanonicalAttendanceNotificationService','queue',array('email','website','sms'),'operational',true,array('teacher','student','course','when','timezone','teacher_portal_url','name','date'),'attendance.absence_reported.teacher',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · اطلاع غیبت هنرجو','body'=>"درود {{teacher}}،\n\n{{student}} برای جلسهٔ «{{course}}» در {{when}} ({{timezone}}) اطلاع غیبت فرستاده است.\n\nلطفاً با هنرجو هماهنگ کنید و در صورت توافق، زمان جایگزین همین جلسه را در پرتال مدرس ثبت کنید:\n{{teacher_portal_url}}\n\nاین درخواست در «کارهای مهم» پرتال مدرس نیز نمایش داده می‌شود.\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'اطلاع غیبت هنرجو','body'=>'{{student}} برای جلسهٔ «{{course}}» در {{when}} اطلاع غیبت فرستاده است.'),
                'sms'=>array('body'=>"دلنوازان:هنرجو {{name}} برای‌کلاس {{date}} اعلام غیبت کرده است\nDelnavazan.com"),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · student absence notice','body'=>"Hello {{teacher}},\n\n{{student}} reported an absence for the {{course}} session on {{when}} ({{timezone}}).\n\nPlease coordinate with the student and, if you both agree, record the replacement time for this session in the Teacher Portal:\n{{teacher_portal_url}}\n\nThis request also appears under priority tasks in the Teacher Portal.\n\nDelnavazan"),
                'website'=>array('subject'=>'Student absence notice','body'=>'{{student}} reported an absence for the {{course}} session on {{when}}.'),
                'sms'=>array('body'=>"Delnavazan: student {{name}} reported an absence for the {{date}} class\nDelnavazan.com"),
            ),
        ));
        $out[]=self::event('booking.coordination.teacher','Intro Request Needs a Teacher','booking','teacher','BookingCoordinationNotificationService','queue',array('email','website','sms'),'operational',true,array('teacher','instrument','course','when','teacher_portal_url'),'booking.coordination.teacher',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · درخواست بدون مدرس برای {{instrument}}','body'=>"درود {{teacher}}،\n\nدرخواست کلاس آشنایی «{{course}}» برای ساز {{instrument}} هنوز مدرس ندارد و در صف هماهنگی است.\n\nاگر تدریس {{instrument}} را بر عهده دارید، لطفاً حساب کاربری خود را بررسی کنید و در صورت امکان یکی از زمان‌های پیشنهادی هنرجو را بپذیرید. پذیرش به‌صورت «اولین پاسخ، اولین پذیرش» است؛ هر مدرسی که زودتر تأیید کند، کلاس را بر عهده می‌گیرد.\n\nنخستین زمان پیشنهادی هنرجو: {{when}}\n\nبرای بررسی و پذیرش به پرتال مدرس بروید:\n{{teacher_portal_url}}\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'درخواست بدون مدرس برای کلاس آشنایی','body'=>'درخواست کلاس آشنایی «{{course}}» برای ساز {{instrument}} هنوز مدرس ندارد. اگر می‌توانید تدریس کنید، حساب کاربری خود را بررسی کنید و در صورت امکان بپذیرید؛ پذیرش به‌صورت اولین پاسخ، اولین پذیرش است. نخستین زمان پیشنهادی: {{when}}'),
                'sms'=>array('body'=>"دلنوازان:درخواستی برای  دریافت شده که با برنامه هیچ یک از مدرسان همخوانی ندارد. شما می توانید با مراجعه به حساب‌ کاربری خود این‌درخواست را مشاهده و در صورت امکان قبول‌کنید. \nDelnavazan.com"),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · intro request needs a Teacher','body'=>"Hello {{teacher}},\n\nAn introductory {{course}} request for {{instrument}} still has no Teacher and needs coordination.\n\nIf you teach {{instrument}}, please check your account and accept one of the student requested times if you are able. Acceptance is first come, first served: the first Teacher who accepts takes the class.\n\nThe student first requested time: {{when}}\n\nReview and accept in the Teacher Portal:\n{{teacher_portal_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'Intro request needs a Teacher','body'=>'An introductory {{course}} request for {{instrument}} still has no Teacher. If you can teach it, check your account and accept if you are able; acceptance is first come, first served. First requested time: {{when}}'),
                'sms'=>array('body'=>"Delnavazan: A request was received that does not match any Teacher's schedule. You can view this request in your account and accept it if you are able. \nDelnavazan.com"),
            ),
        ));
        $out[]=self::event('booking.new.teacher','New Booking for Teacher','booking','teacher','BookingTeacherDeliveryService','queue',array('email','website','whatsapp','sms'),'operational',true,array('teacher','course','student','when','teacher_portal_url','response_window','response_deadline','name','date'),'booking.new.teacher',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · رزرو تازه برای کلاس شما','body'=>"درود {{teacher}}،\n\nرزرو تازه‌ای برای کلاس «{{course}}» با هنرجو {{student}} ثبت شد.\n\nزمان کلاس: {{when}}\n\nلطفاً حداکثر تا {{response_window}} (تا {{response_deadline}}) پاسخ دهید. اگر در این بازه پاسخی ثبت نشود، درخواست به مدرس در دسترس بعدی ارجاع می‌شود.\n\nبرای بررسی جزئیات به پرتال مدرس بروید:\n{{teacher_portal_url}}\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'رزرو تازه برای کلاس شما','body'=>'رزرو تازه‌ای برای کلاس «{{course}}» با هنرجو {{student}} در {{when}} ثبت شد. لطفاً تا {{response_window}} ({{response_deadline}}) پاسخ دهید؛ در غیر این صورت درخواست به مدرس در دسترس بعدی ارجاع می‌شود.'),
                'whatsapp'=>array('body'=>'درود {{teacher}} عزیز، رزرو تازه‌ای برای کلاس {{course}} با هنرجو {{student}} در {{when}} ثبت شد. مهلت پاسخ {{response_window}} است؛ در غیر این صورت درخواست به مدرس بعدی ارجاع می‌شود. پرتال مدرس: {{teacher_portal_url}} — دلنوازان'),
                'sms'=>array('body'=>"دلنوازان: {{name}} عزیز\nشما یک درخواست معارفه جدید برای {{date}} دارید. \ndelnavazan.com"),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · new booking for your class','body'=>"Hello {{teacher}},\n\nA new booking for your {{course}} class with the student {{student}} has been received.\n\nClass time: {{when}}\n\nPlease respond within {{response_window}} (by {{response_deadline}}). If no response is recorded in that window, the request is offered to the next available Teacher.\n\nReview the details in the Teacher Portal:\n{{teacher_portal_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'New booking for your class','body'=>'A new booking for your {{course}} class with the student {{student}} was received for {{when}}. Please respond within {{response_window}} ({{response_deadline}}); otherwise the request is offered to the next available Teacher.'),
                'whatsapp'=>array('body'=>'Hello {{teacher}}, a new booking for your {{course}} class with the student {{student}} was received for {{when}}. Please respond within {{response_window}}; otherwise the request is offered to the next Teacher. Teacher Portal: {{teacher_portal_url}} — Delnavazan'),
                'sms'=>array('body'=>"Delnavazan: Dear {{name}}, you have a new introductory request for {{date}}. \ndelnavazan.com"),
            ),
        ));
        $out[]=self::event('booking.cancelled.teacher','Intro Cancelled','booking','teacher','IntroLessonLifecycleService','queue',array('email','website'),'operational',true,array('teacher','student','course','when','teacher_portal_url'),'booking.cancelled.teacher',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · کلاس آشنایی لغو شد','body'=>"درود {{teacher}}،\n\nکلاس آشنایی «{{course}}» با {{student}} در {{when}} لغو شد. این لغو به معنی ثبت حضور یا پرداخت نیست.\n\nپرتال مدرس:\n{{teacher_portal_url}}\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'کلاس آشنایی لغو شد','body'=>'کلاس آشنایی «{{course}}» با {{student}} در {{when}} لغو شد.'),
                'sms'=>array('body'=>"دلنوازان: کلاس آشنایی {{course}} با {{student}} در {{when}} لغو شد."),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · introductory lesson cancelled','body'=>"Hello {{teacher}},\n\nThe introductory {{course}} lesson with {{student}} on {{when}} has been cancelled. No attendance or payment decision was inferred from this cancellation.\n\nTeacher Portal:\n{{teacher_portal_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'Introductory lesson cancelled','body'=>'The introductory {{course}} lesson with {{student}} on {{when}} was cancelled.'),
                'sms'=>array('body'=>'Delnavazan: introductory {{course}} lesson with {{student}} on {{when}} was cancelled.'),
            ),
        ));
        $out[]=self::event('lesson.cancelled.teacher','Class Cancelled','lesson','teacher','LessonLifecycleNotificationService','queue',array('email','website','sms'),'operational',true,array('teacher','course','student','when','teacher_portal_url'),'lesson.cancelled.teacher',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>"دلنوازان · کلاس لغو شد",'body'=>"درود {{teacher}}،\n\nکلاس «{{course}}» شما با {{student}} در {{when}} لغو شد.\nلطفاً برای هماهنگی جلسهٔ جبرانی با هنرجو خود هماهنگی کنید و کلاس جبرانی را اضافه کنید. هنرجو ۲ جلسه جبرانی در ترم دارد که تعداد جلسات استفاده‌شده در وبسایت مشخص شده است.\n{{teacher_portal_url}}\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>"کلاس لغو شد",'body'=>"کلاس «{{course}}» با هنرجو {{student}} در {{when}} لغو شد."),
                'sms'=>array('body'=>"دلنوازان: کلاس «{{course}}» شما با {{student}} در {{when}} لغو شد."),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · class cancelled','body'=>"Hello {{teacher}},\n\nYour {{course}} class with the student {{student}} on {{when}} has been cancelled.\n\nIf you need help arranging a replacement session, act from the Teacher Portal:\n{{teacher_portal_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'Class cancelled','body'=>'Your {{course}} class with {{student}} on {{when}} was cancelled.'),
                'sms'=>array('body'=>'Delnavazan: your {{course}} class with {{student}} on {{when}} was cancelled.'),
            ),
        ));
        $out[]=self::event('post_intro.term_payment.teacher','New Term Payment Completed · Teacher','booking','teacher','PostIntroActivationService','queue',array('sms'),'operational',true,array('name'),'post_intro.term_payment.teacher',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · پرداخت شهریه ترم جدید','body'=>"درود،\n\nهنرجو {{name}} شهریه ترم جدید را پرداخت و کلاس‌ها در حساب کاربری قرار گرفت.\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'پرداخت شهریه ترم جدید','body'=>'هنرجو {{name}} شهریه ترم جدید را پرداخت و کلاس‌ها در حساب کاربری قرار گرفت.'),
                'sms'=>array('body'=>"دلنوازان:هنرجو {{name}} شهریه ترم جدید را پرداخت و کلاس ها در‌حساب‌کاربری قرار گرفت. \nDelnavazan.com"),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · new term payment completed','body'=>"Hello,\n\nThe student {{name}} paid the new term tuition and the classes are now in the account.\n\nDelnavazan"),
                'website'=>array('subject'=>'New term payment completed','body'=>'The student {{name}} paid the new term tuition and the classes are now in the account.'),
                'sms'=>array('body'=>"Delnavazan: student {{name}} paid the new term tuition and the classes are in the account. \nDelnavazan.com"),
            ),
        ));
        $out[]=self::event('teacher.onboarding_invitation.teacher','Teacher Onboarding Invitation','account','teacher','TeacherInvitationDeliveryWorker','queue',array('sms'),'operational',true,array('name'),'teacher.onboarding_invitation.teacher',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · تکمیل حساب کاربری مدرس','body'=>"درود {{name}}،\n\nبرای تکمیل حساب کاربری خود و شروع همکاری با دلنوازان، رمز و لینک فرستاده‌شده به جیمیل خود را بررسی کنید و حساب کاربری خود را تکمیل کنید.\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'تکمیل حساب کاربری مدرس','body'=>'{{name}} برای تکمیل حساب کاربری خود و شروع همکاری با دلنوازان، رمز و لینک فرستاده‌شده به جیمیل خود را بررسی کنید.'),
                'sms'=>array('body'=>'درود {{name}} برای تکمیل حساب کاربری خود و شروع همکاری با دلنوازان با رمز و لینک فرستاده شده به جیمیل شما حساب کاربری خود را تکمیل کنید'),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · complete your Teacher account','body'=>"Hello {{name}},\n\nTo complete your account and start working with Delnavazan, check the password and link sent to your Gmail and finish setting up your account.\n\nDelnavazan"),
                'website'=>array('subject'=>'Complete your Teacher account','body'=>'Hello {{name}}, to complete your account and start working with Delnavazan, check the password and link sent to your Gmail.'),
                'sms'=>array('body'=>'Hello {{name}}, to complete your account and start working with Delnavazan, use the password and link sent to your Gmail to finish your account.'),
            ),
        ));
        self::appendRescheduleTeacher($out);
        return $out;
    }

    // ------------------------------------------------------------------ admin events

    private static function adminEvents():array{
        $out=array();
        $out[]=self::event('booking.referral.admin','Intro Booking Needs Coordination','booking','admin','BookingAllocationWorker','queue',array('website'),'operational',true,array(),'booking.referral.admin',array(
            self::PRIMARY_LOCALE=>array('website'=>array('subject'=>'درخواست آشنایی نیازمند هماهنگی است','body'=>'مدرس مناسبی برای درخواست پیدا نشد یا نوبت همهٔ مدرس‌ها پایان یافت. درخواست را در صف هماهنگی بررسی کنید.')),
            'en'=>array('website'=>array('subject'=>'Intro booking needs coordination','body'=>'No suitable Teacher was found for the request, or every Teacher turn has ended. Review the request in the coordination queue.')),
        ));
        $out[]=self::event('booking.submitted.admin','New Intro Booking Received','booking','admin','BookingRequestSubmissionService','queue',array('website'),'operational',true,array('booking_reference','learner_name','instrument','course','requested_time','queue_url'),'booking.submitted.admin',array(
            self::PRIMARY_LOCALE=>array(
                'website'=>array('subject'=>'درخواست کلاس آشنایی جدید ثبت شد','body'=>'درخواست {{booking_reference}} از {{learner_name}} برای {{instrument}} ({{course}}) با زمان پیشنهادی {{requested_time}} ثبت شد و در انتظار هماهنگی است. صف هماهنگی: {{queue_url}}'),
                'whatsapp'=>array('body'=>"درخواست کلاس آشنایی جدید — هنرجو {{learner_name}}، ساز {{instrument}}، زمان {{requested_time}}.  {{queue_url}} — دلنوازان"),
            ),
            'en'=>array(
                'website'=>array('subject'=>'New intro booking received','body'=>'Request {{booking_reference}} from {{learner_name}} for {{instrument}} ({{course}}) was submitted for {{requested_time}} and is awaiting coordination. Coordination queue: {{queue_url}}'),
                'whatsapp'=>array('body'=>"Hello Delnavazan admin, a new intro request: learner {{learner_name}}, instrument {{instrument}}, time {{requested_time}}. Coordination queue: {{queue_url}} — Delnavazan"),
            ),
        ));
        $out[]=self::event('attendance.absence_reported.admin','Student Absence Report','lesson','admin','CanonicalAttendanceNotificationService','queue',array('website','email'),'operational',true,array('student','teacher','course','when','timezone','claim_kind_label','allowance_state','attendance_review_url'),'attendance.absence_reported.admin',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · گزارش غیبت هنرجو','body'=>"درود،\n\n{{student}} برای جلسهٔ «{{course}}» با {{teacher}} در {{when}} ({{timezone}}) غیبت ثبت کرده است.\n\nنوع گزارش: {{claim_kind_label}}\nوضعیت سهمیهٔ جبرانی: {{allowance_state}}\n\nاین گزارش شاهدِ هنرجو است و به‌تنهایی حضور یا عدم حضور را قطعی نمی‌کند. برای بررسی پرونده و تصمیم دربارهٔ جلسهٔ جبرانی به صف بازبینی حضور بروید:\n{{attendance_review_url}}\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'گزارش غیبت هنرجو','body'=>'{{student}} برای جلسهٔ «{{course}}» با {{teacher}} در {{when}} غیبت ثبت کرده است. نوع گزارش: {{claim_kind_label}} · سهمیهٔ جبرانی: {{allowance_state}}'),
                'whatsapp'=>array('body'=>'درود، {{student}} برای جلسهٔ «{{course}}» با {{teacher}} در {{when}} غیبت ثبت کرد. نوع: {{claim_kind_label}} · سهمیه: {{allowance_state}}. بازبینی: {{attendance_review_url}} — دلنوازان'),
                'sms'=>array('body'=>'دلنوازان: {{student}} برای {{course}} در {{when}} غیبت ثبت کرد؛ {{claim_kind_label}}. بازبینی: {{attendance_review_url}}'),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Delnavazan · student absence report','body'=>"Hello,\n\n{{student}} reported an absence for the {{course}} session with {{teacher}} on {{when}} ({{timezone}}).\n\nReport type: {{claim_kind_label}}\nReplacement allowance: {{allowance_state}}\n\nThis report is the student's evidence and does not by itself settle attendance. Review the case and decide on a replacement session in the attendance review queue:\n{{attendance_review_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'Student absence report','body'=>'{{student}} reported an absence for the {{course}} session with {{teacher}} on {{when}}. Report type: {{claim_kind_label}} · Replacement allowance: {{allowance_state}}'),
                'whatsapp'=>array('body'=>'Hello, {{student}} reported an absence for the {{course}} session with {{teacher}} on {{when}}. Type: {{claim_kind_label}} · Allowance: {{allowance_state}}. Review: {{attendance_review_url}} — Delnavazan'),
                'sms'=>array('body'=>'Delnavazan: {{student}} reported an absence for {{course}} on {{when}}; {{claim_kind_label}}. Review: {{attendance_review_url}}'),
            ),
        ));
        return $out;
    }

    // ------------------------------------------------------------------ renewal automation events

    /**
     * The three renewal notices the dedicated RenewalAutomationNotificationService produces: one
     * event-driven notice after the authoritative R2 aggregate fact commits and the two
     * clock-driven notices through the bounded RenewalAutomationWorker scheduler. Each is a student,
     * financial, mandatory event delivered over email, website and WhatsApp; the WhatsApp leg is
     * bound to the closed provider-template registry (verified at dispatch, never free-form).
     */
    private static function renewalAutomationEvents():array{
        $definitions=array(
            'renewal.manual_payment_required.student'=>array('label'=>'Renewal Payment Required','intent'=>'MANUAL_RENEWAL_PAYMENT_REQUIRED',
                'fa_subject'=>'پرداخت تمدید ترم لازم است',
                'fa_email'=>"درود {{name}}،\n\nبرای ادامهٔ ترم «{{course}}»، پرداخت تمدید لازم است.\n\nمبلغ: {{amount}}\nمهلت: {{due_date}}\n\nپرداخت را از بخش پرداخت حساب کاربری انجام دهید:\n{{portal_url}}\n\nپس از تأیید پرداخت، ادامهٔ کلاس‌ها به‌صورت خودکار فعال می‌شود.\n\nبا احترام، دلنوازان",
                'fa_portal'=>'برای ادامهٔ ترم «{{course}}» پرداخت تمدید لازم است. مبلغ: {{amount}}، مهلت: {{due_date}}.',
                'fa_whatsapp'=>"درود {{name}} عزیز، \n\nبرای ادامهٔ ترم «{{course}}» پرداخت شهریه لازم است. \nمبلغ: {{amount}}، \nمهلت: {{due_date}}. \n\nپرداخت از حساب کاربری: {{portal_url}}\n\nدلنوازان",
                'en_subject'=>'Your term renewal payment is required',
                'en_email'=>"Hello {{name}},\n\nA renewal payment is required to continue the {{course}} term.\n\nAmount: {{amount}}\nDeadline: {{due_date}}\n\nPay from the payments section of your account:\n{{portal_url}}\n\nYour classes continue automatically after the payment is verified.\n\nDelnavazan",
                'en_portal'=>'A renewal payment is required to continue the {{course}} term. Amount: {{amount}}, deadline: {{due_date}}.',
                'en_whatsapp'=>"Hello {{name}}, a renewal payment is required to continue the {{course}} term. Amount: {{amount}}, deadline: {{due_date}}. Pay from your account: {{portal_url}} — Delnavazan"),
            'renewal.guarantee_deadline_approaching.student'=>array('label'=>'Renewal Deadline Approaching','intent'=>'GUARANTEE_DEADLINE_APPROACHING',
                'fa_subject'=>'مهلت تمدید ترم نزدیک است',
                'fa_email'=>"درود {{name}}،\n\nمهلت نگه‌داشتن جایگاه شما در ترم «{{course}}» در {{due_date}} به پایان می‌رسد.\n\nمبلغ تمدید: {{amount}}\n\nبرای حفظ جایگاه، پیش از این تاریخ پرداخت را از حساب کاربری تکمیل کنید:\n{{portal_url}}\n\nپس از پایان مهلت، جایگاه آزاد می‌شود و در دسترس هنرجویان دیگر قرار می‌گیرد.\n\nبا احترام، دلنوازان",
                'fa_portal'=>'مهلت نگه‌داشتن جایگاه شما در ترم «{{course}}» در {{due_date}} پایان می‌یابد.',
                'fa_whatsapp'=>"درود {{name}} عزیز،\n\nمهلت رزرو جایگاه شما برای ترم جدید «{{course}}» تا {{due_date}} است. مبلغ تمدید: {{amount}}\n\nبرای ادامهٔ کلاس‌ها با همان مدرس، پیش از پایان مهلت پرداخت را از حساب کاربری تکمیل کنید:\n{{portal_url}}\n\nدر صورت تمایل به تغییر روز یا ساعت کلاس، با مدرس خود هماهنگ کنید. — دلنوازان",
                'en_subject'=>'Your term renewal deadline is approaching',
                'en_email'=>"Hello {{name}},\n\nYour place in the {{course}} term is held until {{due_date}}.\n\nRenewal amount: {{amount}}\n\nTo keep your place, complete the payment in your account before that date:\n{{portal_url}}\n\nAfter the deadline the place is released for other students.\n\nDelnavazan",
                'en_portal'=>'Your place in the {{course}} term is held until {{due_date}}.',
                'en_whatsapp'=>"Hello {{name}}, your place in the {{course}} term is held until {{due_date}}. Renewal amount: {{amount}}. Pay from your account: {{portal_url}} — Delnavazan"),
            'renewal.term_lapsed.student'=>array('label'=>'Term Lapsed','intent'=>'TERM_LAPSED',
                'fa_subject'=>'دورهٔ شما به پایان رسید',
                'fa_email'=>"درود {{name}}،\n\nترم «{{course}}» به پایان رسید و تمدید آن تکمیل نشده است. جایگاه کلاس شما دیگر رزرو نیست و در دسترس هنرجویان دیگر قرار گرفته است.\n\nبرای شروع ترم تازه، از حساب کاربری اقدام کنید:\n{{portal_url}}\n\nاگر پیش از این پرداختی انجام داده‌اید و وضعیت آن در حساب کاربری به‌روز نیست، از راه‌های ارتباطی حساب کاربری با ما در تماس باشید.\n\nبا احترام، دلنوازان",
                'fa_portal'=>'ترم «{{course}}» به پایان رسید و تمدید آن تکمیل نشد. برای شروع ترم تازه از حساب کاربری اقدام کنید.',
                'fa_whatsapp'=>"درود {{name}} عزیز، ترم «{{course}}» به پایان رسید و تمدید آن تکمیل نشد. برای شروع ترم تازه از حساب کاربری اقدام کنید: {{portal_url}} — دلنوازان",
                'en_subject'=>'Your term has ended',
                'en_email'=>"Hello {{name}},\n\nYour {{course}} term has ended and the renewal was not completed. Your class place is no longer reserved and has been made available to other students.\n\nTo start a new term, act in your account:\n{{portal_url}}\n\nIf you already made a payment and its status is not reflected in your account, contact us through your account.\n\nDelnavazan",
                'en_portal'=>'Your {{course}} term has ended and the renewal was not completed. Start a new term from your account.',
                'en_whatsapp'=>"Hello {{name}}, your {{course}} term has ended and the renewal was not completed. Start a new term from your account: {{portal_url}} — Delnavazan"),
            'renewal.reminder_14d.student'=>array('label'=>'Renewal Reminder · Two Weeks','intent'=>'RENEWAL_REMINDER_14D',
                'fa_subject'=>'دو هفته تا پایان ترم شما',
                'fa_email'=>"درود {{name}}،\n\nدو هفته تا پایان ترم «{{course}}» باقی مانده است. تاریخ پایان: {{term_end_date}}.\n\nبرای ادامهٔ کلاس‌ها با همین مدرس، تمدید را از حساب کاربری تکمیل کنید:\n{{payment_url}}\n\nبا احترام، دلنوازان",
                'fa_portal'=>'دو هفته تا پایان ترم «{{course}}» باقی مانده است. پایان: {{term_end_date}}.',
                'fa_whatsapp'=>"درود {{name}} عزیز، دو هفته تا پایان ترم «{{course}}» باقی مانده است ({{term_end_date}}). برای ادامهٔ کلاس‌ها، تمدید را از حساب کاربری انجام دهید: {{payment_url}} — دلنوازان",
                'en_subject'=>'Two weeks left in your term',
                'en_email'=>"Hello {{name}},\n\nTwo weeks remain in your {{course}} term. Term end: {{term_end_date}}.\n\nTo continue with the same Teacher, complete the renewal in your account:\n{{payment_url}}\n\nDelnavazan",
                'en_portal'=>'Two weeks remain in your {{course}} term. Term end: {{term_end_date}}.',
                'en_whatsapp'=>"Hello {{name}}, two weeks remain in your {{course}} term ({{term_end_date}}). To continue your classes, renew in your account: {{payment_url}} — Delnavazan"),
            'renewal.reminder_7d.student'=>array('label'=>'Renewal Reminder · One Week','intent'=>'RENEWAL_REMINDER_7D',
                'fa_subject'=>'یک هفته تا پایان ترم شما',
                'fa_email'=>"درود {{name}}،\n\nیک هفته تا پایان ترم «{{course}}» باقی مانده است. تاریخ پایان: {{term_end_date}}.\n\nبرای ادامهٔ کلاس‌ها با همین مدرس، تمدید را از حساب کاربری تکمیل کنید:\n{{payment_url}}\n\nبا احترام، دلنوازان",
                'fa_portal'=>'یک هفته تا پایان ترم «{{course}}» باقی مانده است. پایان: {{term_end_date}}.',
                'fa_whatsapp'=>"درود {{name}} عزیز، یک هفته تا پایان ترم «{{course}}» باقی مانده است ({{term_end_date}}). برای ادامهٔ کلاس‌ها، تمدید را از حساب کاربری انجام دهید: {{payment_url}} — دلنوازان",
                'en_subject'=>'One week left in your term',
                'en_email'=>"Hello {{name}},\n\nOne week remains in your {{course}} term. Term end: {{term_end_date}}.\n\nTo continue with the same Teacher, complete the renewal in your account:\n{{payment_url}}\n\nDelnavazan",
                'en_portal'=>'One week remains in your {{course}} term. Term end: {{term_end_date}}.',
                'en_whatsapp'=>"Hello {{name}}, one week remains in your {{course}} term ({{term_end_date}}). To continue your classes, renew in your account: {{payment_url}} — Delnavazan"),
            'renewal.reminder_due.student'=>array('label'=>'Renewal Reminder · Due Today','intent'=>'RENEWAL_REMINDER_DUE',
                'fa_subject'=>'امروز آخرین روز ترم شماست',
                'fa_email'=>"درود {{name}}،\n\nامروز آخرین روز ترم «{{course}}» است ({{term_end_date}}).\n\nبرای ادامهٔ کلاس‌ها با همین مدرس، تمدید را امروز از حساب کاربری تکمیل کنید:\n{{payment_url}}\n\nبا احترام، دلنوازان",
                'fa_portal'=>'امروز آخرین روز ترم «{{course}}» است. برای ادامهٔ کلاس‌ها تمدید را تکمیل کنید.',
                'fa_whatsapp'=>"درود {{name}} عزیز، امروز آخرین روز ترم «{{course}}» است ({{term_end_date}}). برای ادامهٔ کلاس‌ها، تمدید را از حساب کاربری تکمیل کنید: {{payment_url}} — دلنوازان",
                'en_subject'=>'Your term ends today',
                'en_email'=>"Hello {{name}},\n\nToday is the last day of your {{course}} term ({{term_end_date}}).\n\nTo continue with the same Teacher, complete the renewal today in your account:\n{{payment_url}}\n\nDelnavazan",
                'en_portal'=>'Today is the last day of your {{course}} term. Complete the renewal to continue your classes.',
                'en_whatsapp'=>"Hello {{name}}, today is the last day of your {{course}} term ({{term_end_date}}). To continue your classes, renew in your account: {{payment_url}} — Delnavazan"),
        );
        $variables=array(
            'renewal.manual_payment_required.student'=>array('name','course','amount','due_date','portal_url'),
            'renewal.guarantee_deadline_approaching.student'=>array('name','course','due_date','amount','portal_url'),
            'renewal.term_lapsed.student'=>array('name','course','portal_url'),
            'renewal.reminder_14d.student'=>array('name','course','term_end_date','payment_url'),
            'renewal.reminder_7d.student'=>array('name','course','term_end_date','payment_url'),
            'renewal.reminder_due.student'=>array('name','course','term_end_date','payment_url'),
        );
        $out=array();
        foreach($definitions as $key=>$definition){
            $defaults=array();
            foreach(self::SUPPORTED_LOCALES as $locale){
                $prefix=$locale===self::PRIMARY_LOCALE?'fa_':'en_';
                $defaults[$locale]=array(
                    'email'=>array('subject'=>($locale===self::PRIMARY_LOCALE?'دلنوازان · ':'').(string)$definition[$prefix.'subject'],'body'=>(string)$definition[$prefix.'email']),
                    'website'=>array('subject'=>(string)$definition[$prefix.'subject'],'body'=>(string)$definition[$prefix.'portal']),
                    'whatsapp'=>array('body'=>(string)$definition[$prefix.'whatsapp']),
                );
            }
            $out[]=self::event($key,(string)$definition['label'],'payment','student','RenewalAutomationNotificationService','queue',array('email','website','whatsapp'),'financial',true,$variables[$key],strtolower(str_replace('.student','',$key)),$defaults);
        }
        return $out;
    }

    /** The direct-term payment link issued by the operator renewal flow. */
    private static function paymentEvents():array{
        $out=array();
        $out[]=self::event('direct_term.payment_link.student','Direct-Term Payment Link','payment','student','DirectTermContinuationService','queue',array('email','website'),'financial',true,array('term_reference','amount','portal_url'),'direct_term.payment_link',array(
            self::PRIMARY_LOCALE=>array(
                'email'=>array('subject'=>'دلنوازان · لینک پرداخت ترم','body'=>"درود،\n\nلینک پرداخت برای ترم «{{term_reference}}» شما آماده است.\n\nمبلغ: {{amount}}\n\nبرای تکمیل پرداخت از بخش پرداخت حساب کاربری استفاده کنید:\n{{portal_url}}\n\nبا احترام، دلنوازان"),
                'website'=>array('subject'=>'لینک پرداخت ترم','body'=>'لینک پرداخت ترم «{{term_reference}}» با مبلغ {{amount}} آماده است. برای تکمیل پرداخت به بخش پرداخت حساب کاربری بروید.'),
            ),
            'en'=>array(
                'email'=>array('subject'=>'Your term payment link','body'=>"Hello,\n\nYour payment link for the {{term_reference}} term is ready.\n\nAmount: {{amount}}\n\nComplete your payment from the payments section of your account:\n{{portal_url}}\n\nDelnavazan"),
                'website'=>array('subject'=>'Your term payment link','body'=>'Your {{term_reference}} payment link for {{amount}} is ready. Complete your payment from the payments section of your account.'),
            ),
        ));
        return $out;
    }

    // ------------------------------------------------------------------ reschedule families

    private static function appendRescheduleTeacher(array &$out):void{
        foreach(self::rescheduleKinds() as $kind=>$meta){
            $copy=self::rescheduleTeacherCopy($kind);
            $state='rejected';
            $variables=array('teacher','teacher_portal_url','course','student','when');
            $labelFa=$kind==='replacement'?'جلسهٔ جبرانی':'تغییر زمان کلاس';
            $labelEn=$kind==='replacement'?'replacement session':'lesson change';
            $faSms='دلنوازان: هنرجو زمان {{when}} را رد کرد و '.$labelFa.' لغو شد.';
            $enSms='Delnavazan: the student declined {{when}}; the '.$labelEn.' was withdrawn.';
            $out[]=self::event($meta['prefix'].'.'.$state.'.teacher',ucfirst($meta['label']).' · '.ucfirst($state).' · Teacher','lesson','teacher','LessonRescheduleService','queue',array('email','website','sms'),'operational',true,$variables,$meta['prefix'].'.'.$state,array(
                self::PRIMARY_LOCALE=>array(
                    'email'=>array('subject'=>$copy['fa_subject'],'body'=>$copy['fa_email']),
                    'website'=>array('subject'=>$meta['fa'],'body'=>$copy['fa_portal']),
                    'sms'=>array('body'=>$faSms),
                ),
                'en'=>array(
                    'email'=>array('subject'=>$copy['en_subject'],'body'=>$copy['en_email']),
                    'website'=>array('subject'=>$meta['label'],'body'=>$copy['en_portal']),
                    'sms'=>array('body'=>$enSms),
                ),
            ));
        }
    }

    /** @return array<string,string> */
    private static function rescheduleTeacherCopy(string $kind):array{
        $labelFa=$kind==='replacement'?'جلسهٔ جبرانی':'تغییر زمان کلاس';
        $labelEn=$kind==='replacement'?'replacement session':'lesson time change';
        return array(
            'fa_subject'=>'دلنوازان · '.$labelFa.' · هنرجو زمان پیشنهادی را رد کرد',
            'fa_email'=>"درود {{teacher}}،\n\nهنرجو زمان پیشنهادی ".$labelFa." را رد کرد. زمان فعلی کلاس بدون تغییر می‌ماند.\n\nزمان فعلی: {{when}}\n\nلطفاً با هنرجو هماهنگ کنید و زمان تازه‌ای پیشنهاد دهید:\n{{teacher_portal_url}}\n\nبا احترام، دلنوازان",
            'fa_portal'=>$labelFa.' — هنرجو زمان پیشنهادی را رد کرد. زمان فعلی {{when}} بدون تغییر می‌ماند.',
            'en_subject'=>'Delnavazan · '.$labelEn.' · time declined',
            'en_email'=>"Hello {{teacher}},\n\nThe student declined the proposed time for the ".$labelEn.". The current class time stays unchanged.\n\nCurrent time: {{when}}\n\nPlease coordinate with the student and propose a new time:\n{{teacher_portal_url}}\n\nDelnavazan",
            'en_portal'=>ucfirst($labelEn).' — the student declined the proposed time. The current time {{when}} is unchanged.',
        );
    }

    /** @return array<string,array{label:string,fa:string,prefix:string}> */
    private static function rescheduleKinds():array{
        return array(
            'change'=>array('label'=>'Lesson Change','fa'=>'تغییر زمان کلاس','prefix'=>'reschedule.change'),
            'replacement'=>array('label'=>'Replacement Session','fa'=>'جلسهٔ جبرانی','prefix'=>'reschedule.replacement'),
        );
    }

    // ------------------------------------------------------------------ shape

    private static function event(string $key,string $label,string $category,string $audience,string $producer,string $authority,array $channels,string $consent,bool $mandatory,array $variables,string $templateKey,array $defaults,array $review=array()):array{
        if(!isset(self::CATEGORIES[$category]))throw new \InvalidArgumentException('notification_category_invalid');
        if(!isset(self::AUTHORITIES[$authority]))throw new \InvalidArgumentException('notification_authority_invalid');
        foreach($variables as $variable)if(preg_match('/^[a-z][a-z0-9_]{0,63}$/',$variable)!==1)throw new \InvalidArgumentException('notification_variable_invalid');
        foreach($review as $code)if(!isset(self::REVIEW[$code]))throw new \InvalidArgumentException('notification_review_invalid');
        // Only methods with a real producer are offered. WhatsApp is additionally closed to the
        // reviewed Meta registry; the administrator still decides whether an offered route is on.
        $supported=array('website','email');
        foreach(self::mobileProducerChannels($key) as $method)$supported[]=$method;
        $channels=array_values(array_intersect(self::CHANNELS,array_values(array_unique($supported))));
        $whatsappAllowed=in_array('whatsapp',$channels,true);
        return array(
            'key'=>$key,'label'=>$label,'purpose'=>self::purpose($key,$label,$audience),'category'=>$category,'audience'=>$audience,'producer'=>$producer,
            'authority'=>$authority,'channels'=>$channels,'consent'=>$consent,'mandatory'=>$mandatory,
            'variables'=>array_values(array_unique($variables)),'template_key'=>$templateKey,
            'implementation'=>str_starts_with($producer,'canonical:')?'declared':'implemented',
            // `canonical:<INTENT>` names a finance intent, not a class, so nothing dispatches it yet.
            'producer_registered'=>!str_starts_with($producer,'canonical:'),
            'review'=>array_values(array_unique($review)),
            'defaults'=>$defaults,
            'provider_templates'=>array(
                'whatsapp'=>array(
                    'provider'=>MetaWhatsAppTemplateRegistry::PROVIDER,
                    'name'=>$whatsappAllowed?MetaWhatsAppTemplateRegistry::nameForEvent($key,self::PRIMARY_LOCALE):null,
                    'language'=>$whatsappAllowed?MetaWhatsAppTemplateRegistry::language(self::PRIMARY_LOCALE):null,
                    'state'=>$whatsappAllowed?'not_mapped':'unsupported',
                ),
                'sms'=>array('provider'=>'sms_ir','state'=>in_array('sms',$channels,true)?'configured_only':'unsupported'),
            ),
        );
    }

    private static function purpose(string $key,string $label,string $audience):string{
        if(str_starts_with($key,'reschedule.change.'))return 'Requests or records a lesson-time change and tells the recipient whether they must accept, decline or wait for the other party.';
        if(str_starts_with($key,'reschedule.replacement.'))return 'Coordinates a replacement session, including the proposed time, response deadline and resulting decision.';
        if(str_starts_with($key,'booking.hold.'))return 'Explains that the same request is held for the sole available Teacher and states the real response deadline.';
        if(str_starts_with($key,'booking.confirmed.'))return $audience==='teacher'?'Confirms the accepted introductory booking and gives the Teacher the student, time and portal details.':'Confirms the student’s introductory lesson and provides the time and account link.';
        if(str_starts_with($key,'booking.new.'))return 'Alerts the Teacher to a new student request and the deadline for responding.';
        if(str_starts_with($key,'booking.cancelled.'))return 'Explains that the introductory booking was cancelled or not accepted, and what the recipient should do next.';
        if(str_starts_with($key,'booking.rescheduled.'))return 'Confirms the new introductory lesson time and directs the recipient to the account for the latest details.';
        if(str_starts_with($key,'booking.referral.'))return 'Tells the operations team that a booking needs a human allocation decision.';
        if(str_starts_with($key,'booking.coordination.'))return 'Alerts every eligible Teacher for the requested instrument to a request that still has no matched Teacher, so they can review it in their account and accept it first come, first served.';
        if(str_starts_with($key,'booking.escalation.'))return 'Escalates a booking that has stayed unconfirmed beyond the operating threshold.';
        if(str_starts_with($key,'lesson.access.'))return $audience==='teacher'?'Tells the Teacher that their class access is ready and where to join it.':'Provides the authorised class access link and the essential lesson details for joining.';
        if(str_starts_with($key,'lesson.reminder.'))return $audience==='teacher'?'Reminds the Teacher that the class is about to start and where to join it.':'Reminds the student that the class is about to start and where to join it.';
        if(str_starts_with($key,'lesson.cancelled.'))return $audience==='teacher'?'Tells the Teacher that their class was cancelled and how a replacement session is arranged.':'Explains that the class was cancelled and how a replacement session is arranged.';
        if(str_starts_with($key,'attendance.'))return 'Records an attendance outcome and tells the recipient whether a follow-up or replacement action is required.';
        if(str_starts_with($key,'renewal.automatic_upcoming'))return 'Warns the student that an automatic renewal will be processed and how to change or stop it.';
        if(str_starts_with($key,'renewal.automatic_charged'))return 'Confirms that an automatic renewal was processed and points to the receipt.';
        if(str_starts_with($key,'renewal.automatic_failed'))return 'Explains that an automatic renewal did not complete and how to complete it before the deadline.';
        if(str_starts_with($key,'renewal.manual_payment_required'))return 'Requests the renewal payment that continues the term and states the amount and deadline.';
        if(str_starts_with($key,'renewal.guarantee_deadline'))return 'Warns that the held place expires and what happens after the deadline.';
        if(str_starts_with($key,'renewal.term_lapsed'))return 'States that the term ended without renewal and how to start a new term.';
        if(str_starts_with($key,'renewal.reminder'))return 'Reminds the student how many sessions remain and how to renew before the place is released.';
        if(str_starts_with($key,'post_intro.'))return 'Moves the student to the next post-introduction step and provides the account action needed to complete it.';
        if($audience==='admin')return 'Gives the operations team a decision or exception requiring review, with the event time and affected participant.';
        return 'Delivers the recorded '.$label.' notice and identifies the next action available to the recipient.';
    }
}
