<?php
namespace Delnavazan\Platform\Integrations\Notifications;

use Delnavazan\Platform\Core\Application\AttendanceAbsenceClaimRecorder;
use Delnavazan\Platform\Core\Application\AttendanceReplySystemActor;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceIntakeService;
use Delnavazan\Platform\Core\Application\IntroLessonLifecycleService;

/**
 * Inbound WhatsApp absence replies.
 *
 * A Student may answer the class reminder with «نمیام». The message is recorded as exactly the
 * evidence a signed-in Student would file: it never settles attendance, never adjudicates and never
 * creates a replacement. The sender is resolved through the durable notification phone projection and
 * the reply is bound to the one occurrence that Student was reminded about; a phone shared by several
 * Students or an unclear occurrence is refused instead of guessed. An introductory booking has no
 * Term replacement entitlement, so there the same reply cancels the confirmed introduction instead,
 * through the reviewed cancellation authority and with the same verified-sender binding. Recording
 * requires the owner to provision {@see AttendanceReplySystemActor}; until then the reply is ignored
 * as unavailable.
 */
final class WhatsAppAbsenceReplyService implements InboundWhatsAppReplyHandler {
    // An advance notice is useful up to a day ahead; a late report is still evidence for a few hours
    // after the occurrence. Anything further away cannot be bound to one occurrence with confidence.
    private const HORIZON_BEFORE_SECONDS=21600;
    private const HORIZON_AFTER_SECONDS=93600;
    private const MAX_LENGTH=280;
    private const REMINDER_EVENT='lesson.reminder.student';
    private const PHRASES=array(
        'نمیام','نمیایم','نیومدم','نیامدم','غیرحاضر','غایب','غیبت می‌کنم','غیبت می کنم','شرکت نمی‌کنم','شرکت نمی کنم',
        'حاضر نمی‌شوم','حاضر نمی شوم','حاضر نمی‌شم','نمی روم','نمیروم','نمیتونم بیام','نمی‌توانم بیایم','نمی توانم بیایم',
        "can't attend",'cannot attend','cant attend','can not attend','not attending','unable to attend',
        "won't attend",'will not attend','wont attend','absent today','i am absent',"i'm absent",'im absent',
    );
    // ZWNJ is normalised to a space, so the joined spelling of the same phrase needs its own needles.
    private const COMPACT_PHRASES=array('نمیام','نمیایم','نیومدم','غیبتمیکنم','شرکتنمیکنم','حاضرنمیشوم','حاضرنمیشم','نمیتونمبیام','نمیتوانمبیایم');

    public function __construct(private ?StudentNotificationContactLookup $contacts=null){
        $this->contacts??=new StudentNotificationContactLookup();
    }

    /** Whether the message reads as "I will not attend" in Persian or English. */
    public static function isAbsenceReply(string $text):bool{
        $normalised=self::normalise($text);
        if($normalised===null)return false;
        foreach(self::PHRASES as $phrase)if(str_contains($normalised,$phrase))return true;
        $compact=str_replace(' ','',$normalised);
        foreach(self::COMPACT_PHRASES as $phrase)if(str_contains($compact,$phrase))return true;
        return false;
    }

    /**
     * The reminder's own quick reply: «لغو کلاس آشنایی».
     *
     * It cancels the confirmed introduction and nothing else. It is deliberately separate from the
     * enrolled-lesson absence phrases so a Term Student cannot record a class absence by pressing
     * the introduction's cancellation button.
     */
    public static function isIntroCancellationReply(string $text):bool{
        $normalised=self::normalise($text);
        return $normalised!==null&&str_contains($normalised,'لغو کلاس');
    }

    /** The shared phrase normaliser, or null when the message is empty or too long to interpret. */
    private static function normalise(string $text):?string{
        $text=trim($text);
        if($text===''||mb_strlen($text)>self::MAX_LENGTH)return null;
        $normalised=str_replace(
            array("\u{200c}","\u{200e}","\u{200f}","\u{064a}","\u{0643}","\u{0622}","\u{2019}","\u{2018}"),
            array(' ','','','ی','ک','ا',"'","'"),
            $text
        );
        return mb_strtolower((string)preg_replace('/\s+/u',' ',trim($normalised)));
    }

    /** @return array{outcome:string,detail:?string} */
    public function handle(string $phone,string $text,string $occurredAt,string $eventDigest):array{
        $cancellation=self::isIntroCancellationReply($text);
        if(!$cancellation&&!self::isAbsenceReply($text))return array('outcome'=>'ignored_inbound','detail'=>null);
        $digest=trim($eventDigest);
        if($digest==='')return array('outcome'=>'whatsapp_absence_unavailable','detail'=>'reply_event_required');
        try{$studentIds=$this->studentIds($phone);}
        catch(\Throwable){return array('outcome'=>'whatsapp_absence_unavailable','detail'=>'sender_lookup_failed');}
        if($studentIds===array())return array('outcome'=>'whatsapp_absence_sender_unresolved','detail'=>null);
        try{$occurrence=$cancellation?array('state'=>'unresolved'):$this->occurrence($studentIds);}
        catch(\Throwable){return array('outcome'=>'whatsapp_absence_unavailable','detail'=>'occurrence_lookup_failed');}
        if($occurrence['state']==='unresolved'){
            try{$intro=$this->introOccurrence($studentIds);}
            catch(\Throwable){return array('outcome'=>'whatsapp_absence_unavailable','detail'=>'intro_lookup_failed');}
            // An introduction that already began is a no-show, and a no-show is an administrator
            // attestation, so a reply can never close it retrospectively.
            if($intro['state']==='started')return array('outcome'=>'whatsapp_absence_intro_started','detail'=>null);
            if($intro['state']==='ambiguous')return array('outcome'=>'whatsapp_absence_intro_ambiguous','detail'=>null);
            if($intro['state']==='resolved')return $this->cancelIntro($intro,$digest);
            return array('outcome'=>'whatsapp_absence_lesson_unresolved','detail'=>null);
        }
        if($occurrence['state']==='ambiguous')return array('outcome'=>'whatsapp_absence_lesson_ambiguous','detail'=>null);
        $lessonId=(int)$occurrence['lesson_id'];
        $scheduleId=(int)$occurrence['schedule_version_id'];
        $studentId=(int)$occurrence['student_id'];
        $starts=(string)$occurrence['starts_at_utc'];
        $startTs=strtotime($starts.' UTC');
        // Same classification the portal form applies: after the occurrence began the report is a
        // missed-class claim, before it a prospective advance notice. A start time that cannot be
        // parsed is treated as already started, which is the stricter reading.
        $started=$startTs===false||$startTs<=time();
        $kind=$started?'attendance_claim':'advance_absence_claim';
        $reason=$started?'student_reports_missed_class':'student_advance_absence';
        $observed=$starts;
        // The provider instant is stable across retries, so a redelivered message converges on the
        // same command payload instead of conflicting with the first observation.
        $providerInstant=trim($occurredAt);
        if($started&&preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',$providerInstant))$observed=$providerInstant;
        try{
            AttendanceReplySystemActor::run(static function()use($lessonId,$scheduleId,$studentId,$kind,$reason,$observed,$digest):void{
                (new CanonicalAttendanceIntakeService())->submitVerifiedReplyClaim($lessonId,$scheduleId,$studentId,$kind,array(
                    'claim_kind'=>$kind,
                    'reason_code'=>$reason,
                    'observed_at'=>$observed,
                    'evidence_reference'=>'whatsapp-absence-reply:'.$digest,
                ),'whatsapp-claim:'.$digest);
            });
        }catch(\RuntimeException $error){
            if(str_starts_with($error->getMessage(),'absence_reply_system_actor_'))return array('outcome'=>'whatsapp_absence_unavailable','detail'=>$error->getMessage());
            throw $error;
        }catch(\InvalidArgumentException $error){
            return array('outcome'=>'whatsapp_absence_not_recorded','detail'=>substr($error->getMessage(),0,64));
        }
        try{(new AttendanceAbsenceClaimRecorder())->afterClaim($lessonId,$scheduleId,$kind,$reason);}
        catch(\Throwable){/* evidence is durable; the notices are best-effort */}
        do_action('dzn_whatsapp_absence_reply_recorded',$lessonId,$scheduleId,$studentId,$kind);
        return array('outcome'=>'whatsapp_absence_recorded','detail'=>$kind);
    }

    /** @return int[] */
    private function studentIds(string $phone):array{
        $ids=array();
        foreach($this->contacts->studentIdsForPhone($phone) as $id)if((int)$id>0)$ids[]=(int)$id;
        return array_values(array_unique($ids));
    }

    /** @return array{state:string,lesson_id?:int,schedule_version_id?:int,student_id?:int,starts_at_utc?:string} */
    private function occurrence(array $studentIds):array{
        global $wpdb;
        if(!is_object($wpdb))return array('state'=>'unresolved');
        $p=$wpdb->prefix.'dzn_';
        $now=time();
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT v.lesson_id,l.student_id,v.id schedule_version_id,v.starts_at_utc
               FROM {$p}canonical_lesson_schedule_versions v
               INNER JOIN {$p}lessons l ON l.id=v.lesson_id
              WHERE v.applicable_slot=1
                AND l.lifecycle_state='authorised'
                AND l.archived_at IS NULL
                AND l.activity_type<>'test'
                AND l.student_id IN (".implode(',',array_map('intval',$studentIds)).")
                AND v.starts_at_utc>=%s AND v.starts_at_utc<=%s
              ORDER BY v.starts_at_utc ASC",
            gmdate('Y-m-d H:i:s',$now-self::HORIZON_BEFORE_SECONDS),
            gmdate('Y-m-d H:i:s',$now+self::HORIZON_AFTER_SECONDS)
        ));
        if(!is_array($rows)||$rows===array())return array('state'=>'unresolved');
        $rows=array_values($rows);
        if(count($rows)>1)$rows=$this->reminded($rows,$p);
        if(count($rows)!==1)return array('state'=>'ambiguous');
        $row=$rows[0];
        return array(
            'state'=>'resolved','lesson_id'=>(int)$row->lesson_id,'schedule_version_id'=>(int)$row->schedule_version_id,
            'student_id'=>(int)$row->student_id,'starts_at_utc'=>(string)$row->starts_at_utc,
        );
    }

    /**
     * The Student's confirmed introduction close enough to the reply to be the one meant.
     *
     * Only a future start can be cancelled by a reply; a started introduction is reported back as a
     * no-show candidate for the administrator instead of being closed here.
     *
     * @return array{state:string,booking_request_id?:int,student_id?:int,starts_at_utc?:string}
     */
    private function introOccurrence(array $studentIds):array{
        global $wpdb;
        if(!is_object($wpdb))return array('state'=>'unresolved');
        $p=$wpdb->prefix.'dzn_';
        $now=time();
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT c.id confirmation_id,c.booking_request_id,r.student_id,c.starts_at_utc
               FROM {$p}booking_request_confirmations c
               INNER JOIN {$p}booking_requests r ON r.id=c.booking_request_id
              WHERE c.state='confirmed'
                AND r.privacy_erased_at IS NULL
                AND r.student_id IN (".implode(',',array_map('intval',$studentIds)).")
                AND c.starts_at_utc>=%s AND c.starts_at_utc<=%s
              ORDER BY c.starts_at_utc ASC",
            gmdate('Y-m-d H:i:s',$now-self::HORIZON_BEFORE_SECONDS),
            gmdate('Y-m-d H:i:s',$now+self::HORIZON_AFTER_SECONDS)
        ));
        if(!is_array($rows)||$rows===array())return array('state'=>'unresolved');
        $rows=array_values($rows);
        if(count($rows)>1)$rows=$this->introReminded($rows,$p);
        if(count($rows)!==1)return array('state'=>'ambiguous');
        $row=$rows[0];
        $startTs=strtotime((string)$row->starts_at_utc.' UTC');
        if($startTs===false||$startTs<=$now)return array('state'=>'started');
        return array(
            'state'=>'resolved','booking_request_id'=>(int)$row->booking_request_id,
            'student_id'=>(int)$row->student_id,'starts_at_utc'=>(string)$row->starts_at_utc,
        );
    }

    /** Narrow several confirmed introductions to the one whose reminder this Student received. */
    private function introReminded(array $rows,string $p):array{
        global $wpdb;
        $confirmations=array();
        foreach($rows as $row)$confirmations[]=(int)$row->confirmation_id;
        $recorded=$wpdb->get_results($wpdb->prepare(
            "SELECT confirmation_id FROM {$p}booking_request_student_notifications
              WHERE notification_kind='intro_reminder' AND confirmation_id IN (".implode(',',array_unique($confirmations)).")"
        ));
        if(!is_array($recorded)||$recorded===array())return $rows;
        $reminded=array();
        foreach($recorded as $row)$reminded[(int)$row->confirmation_id]=true;
        $matched=array();
        foreach($rows as $row)if(isset($reminded[(int)$row->confirmation_id]))$matched[]=$row;
        return $matched===array()?$rows:$matched;
    }

    /**
     * Cancel the introduction through the reviewed cancellation authority, inside the same
     * least-privilege system principal the claim path uses. The cancellation queues the reviewed
     * Student and Teacher notices and the provider retraction; nothing is inferred about payment.
     *
     * @return array{outcome:string,detail:?string}
     */
    private function cancelIntro(array $intro,string $digest):array{
        $requestId=(int)$intro['booking_request_id'];
        $studentId=(int)$intro['student_id'];
        try{
            AttendanceReplySystemActor::run(static function()use($requestId,$studentId,$digest):void{
                (new IntroLessonLifecycleService())->cancelFromVerifiedReply(
                    $requestId,$studentId,'student_requested','whatsapp-intro-absence:'.$digest,
                    'Cancelled from a verified WhatsApp absence reply.'
                );
            });
        }catch(\RuntimeException $error){
            if(str_starts_with($error->getMessage(),'absence_reply_system_actor_'))return array('outcome'=>'whatsapp_absence_unavailable','detail'=>$error->getMessage());
            throw $error;
        }catch(\InvalidArgumentException $error){
            return array('outcome'=>'whatsapp_absence_intro_not_cancelled','detail'=>substr($error->getMessage(),0,64));
        }
        do_action('dzn_whatsapp_intro_absence_cancelled',$requestId,$studentId);
        return array('outcome'=>'whatsapp_absence_intro_cancelled','detail'=>'student_requested');
    }

    /**
     * An unclear set is narrowed to the occurrence this Student actually received a reminder for.
     * When that does not leave exactly one candidate the caller refuses rather than guessing.
     */
    private function reminded(array $rows,string $p):array{
        global $wpdb;
        $lessons=array();$students=array();
        foreach($rows as $row){$lessons[]=(int)$row->lesson_id;$students[]=(int)$row->student_id;}
        $recorded=$wpdb->get_results($wpdb->prepare(
            "SELECT source_id,recipient_id FROM {$p}portal_notifications
              WHERE event_key=%s AND audience='student' AND source_kind='lesson_lifecycle'
                AND recipient_id IN (".implode(',',array_unique($students)).")
                AND source_id IN (".implode(',',array_unique($lessons)).")",
            self::REMINDER_EVENT
        ));
        if(!is_array($recorded)||$recorded===array())return $rows;
        $reminded=array();
        foreach($recorded as $row)$reminded[(int)$row->source_id.':'.(int)$row->recipient_id]=true;
        $matched=array();
        foreach($rows as $row)if(isset($reminded[(int)$row->lesson_id.':'.(int)$row->student_id]))$matched[]=$row;
        return $matched===array()?$rows:$matched;
    }
}
