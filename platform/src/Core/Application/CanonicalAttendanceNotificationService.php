<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Integrations\Notifications\DelnavazanEmailRenderer;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationChannelPolicy;
use Delnavazan\Platform\Integrations\Notifications\NotificationCopyResolver;
use Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer;
use Delnavazan\Platform\Integrations\SmsIrAdapter;
use Delnavazan\Platform\Integrations\Notifications\SmsParameterValidator;

/**
 * Immediate Teacher and administrator notices for a Student-owned absence claim.
 *
 * Delivery is best-effort and happens after the attendance claim has committed. The durable pending
 * task is the Teacher portal read, not this email; a transport failure must never roll back evidence.
 * The administrator notice is operational awareness only: the claim remains evidence and the
 * Attendance review queue is where a human decides whether the occurrence is settled.
 */
final class CanonicalAttendanceNotificationService {
    public function notifyTeacher(int $lessonId,int $scheduleVersionId,string $claimKind):bool{
        if($lessonId<1||$scheduleVersionId<1)return false;
        if($claimKind==='attendance_claim')return true; // Missed Class Claim notice retired; portal task remains.
        if(class_exists('\Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCutoverService')
            &&\Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCutoverService::legacyGuard('attendance.absence_reported.teacher'))return true;
        $row=self::claimRow($lessonId,$scheduleVersionId);
        if(!$row)return false;
        $email=(string)apply_filters('dzn_attendance_notification_recipient',(string)($row->email??''),$lessonId,$scheduleVersionId);
        $emailValid=is_email($email);
        // The notice is addressed to the Teacher, so the Teacher's configured zone wins when it is valid;
        // the class schedule zone remains the fallback for an unset legacy profile.
        $timezone=trim((string)($row->teacher_timezone??''));
        if(!in_array($timezone,timezone_identifiers_list(),true))$timezone=trim((string)($row->schedule_timezone??'UTC'));
        try{$zone=new \DateTimeZone($timezone);}catch(\Throwable){$zone=new \DateTimeZone('UTC');}
        $when=wp_date('Y-m-d H:i',(int)strtotime((string)$row->starts_at_utc.' UTC'),$zone);
        $name=trim((string)$row->teacher_name);
        $past='attendance_claim'===$claimKind;
        $message=$past
            ? 'هنرجو '.$row->student_name.' اعلام کرده است که جلسهٔ «'.$row->course_name.'» در '.$when.' (' . $timezone . ') را از دست داده است. لطفاً برای جلسهٔ جبرانی با هنرجو هماهنگ کنید و زمان تازه را در پرتال مدرس ثبت کنید.'
            : 'هنرجو '.$row->student_name.' برای جلسهٔ «'.$row->course_name.'» در '.$when.' (' . $timezone . ') اطلاع غیبت فرستاده است. لطفاً با هنرجو هماهنگ کنید و در صورت توافق، زمان همین جلسه را در پرتال مدرس به زمان جایگزین تغییر دهید.';
        $subject='دلنوازان · اطلاع غیبت هنرجو';
        $body=\Delnavazan\Platform\Core\Support\BrandIdentity::GREETING.(''!==$name?' '.$name:'')."،\n\n".$message."\n\nاین درخواست در «کارهای مهم» پرتال مدرس نیز نمایش داده می‌شود.\n\nدلنوازان";
        $teacherId=(int)($row->teacher_id??0);
        $eventKey=$past?'attendance.missed_class_claim.teacher':'attendance.absence_reported.teacher';
        $portal=home_url('/teacher-portal/');
        $variables=array('teacher'=>$name,'student'=>trim((string)$row->student_name),'course'=>trim((string)$row->course_name),'when'=>$when,'timezone'=>$timezone,'teacher_portal_url'=>$portal,'lesson_id'=>$lessonId);
        $copy=array('subject'=>$subject,'body'=>$body);
        if(class_exists(NotificationCopyResolver::class)){
            $copy=NotificationCopyResolver::email($eventKey,NotificationCatalogue::PRIMARY_LOCALE,$variables,$copy);
            if($teacherId>0&&class_exists(PortalNotificationRecorder::class))PortalNotificationRecorder::teacher($teacherId,$eventKey,'attendance_notification',$lessonId,$variables,$portal);
        }
        $accepted=false;
        if($emailValid){
            try{
                $accepted=class_exists(DelnavazanEmailRenderer::class)
                    ?DelnavazanEmailRenderer::send($email,$copy['subject'],$copy['body'],array('locale'=>NotificationCatalogue::PRIMARY_LOCALE,'audience'=>'teacher','button_parts'=>$copy['button_parts']??null,'cta'=>array('url'=>(string)($copy['cta_url']??$portal),'label'=>'رفتن به پرتال مدرس')))
                    :(bool)wp_mail($email,$copy['subject'],$copy['body']);
            }catch(\Throwable){$accepted=false;}
        }
        self::sendSms($row,$eventKey,$variables);
        return $accepted;
    }

    /**
     * Administrator awareness for every Student-owned absence claim, including an excess claim that
     * no longer owns a replacement slot.
     *
     * The durable administrator surface is the Attendance review queue; this email and its admin
     * inbox row are best-effort and must never roll back the committed claim. Replacement
     * entitlement is stated, never recomputed here, so the message cannot become a second authority.
     */
    public function notifyAdministrator(int $lessonId,int $scheduleVersionId,string $claimKind,string $reasonCode,bool $excess=false):bool{
        if($lessonId<1||$scheduleVersionId<1)return false;
        if(class_exists('\Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCutoverService')
            &&\Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCutoverService::legacyGuard('attendance.absence_reported.admin'))return false;
        $row=self::claimRow($lessonId,$scheduleVersionId);
        if(!$row)return false;
        $reviewUrl=admin_url('admin.php?page=dzn-attendance-review');
        $timezone=trim((string)($row->schedule_timezone??'UTC'));
        if(!in_array($timezone,timezone_identifiers_list(),true))$timezone='UTC';
        try{$zone=new \DateTimeZone($timezone);}catch(\Throwable){$zone=new \DateTimeZone('UTC');}
        $when=wp_date('Y-m-d H:i',(int)strtotime((string)$row->starts_at_utc.' UTC'),$zone);
        $claimLabel=match($claimKind){
            'advance_absence_claim'=>'اعلام غیبت پیش از جلسه',
            'attendance_claim'=>$reasonCode==='student_disputes_class'?'اعتراض به برگزاری جلسه':'گزارش غیبت پس از شروع جلسه',
            default=>'گزارش هنرجو',
        };
        $allowance=$excess
            ?'سهمیهٔ جبرانی ترم تکمیل شده است؛ بدون تصمیم مدیر جایگزینی ثبت نمی‌شود'
            :'این جلسه در سهمیهٔ جبرانی ترم جای دارد';
        $eventKey='attendance.absence_reported.admin';
        $variables=array(
            'student'=>trim((string)$row->student_name),
            'teacher'=>trim((string)$row->teacher_name),
            'course'=>trim((string)$row->course_name),
            'when'=>$when,
            'timezone'=>$timezone,
            'claim_kind_label'=>$claimLabel,
            'allowance_state'=>$allowance,
            'attendance_review_url'=>$reviewUrl,
            'lesson_id'=>$lessonId,
        );
        if(class_exists(PortalNotificationRecorder::class)){
            PortalNotificationRecorder::admin($eventKey,'attendance_notification',$lessonId,$variables,$reviewUrl);
        }
        $subject='دلنوازان · گزارش غیبت هنرجو';
        $body='درود،'."\n\n".$variables['student'].' برای جلسهٔ «'.$variables['course'].'» با '.$variables['teacher'].' در '.$when.' ('.$timezone.') غیبت ثبت کرده است.'."\n\n"
            .'نوع گزارش: '.$claimLabel."\n".'وضعیت سهمیهٔ جبرانی: '.$allowance."\n\n"
            .'برای بررسی پرونده و تصمیم دربارهٔ جلسهٔ جبرانی به صف بازبینی حضور بروید:'."\n".$reviewUrl."\n\n".'با احترام، دلنوازان';
        $copy=array('subject'=>$subject,'body'=>$body);
        if(class_exists(NotificationCopyResolver::class)){
            $copy=NotificationCopyResolver::email($eventKey,NotificationCatalogue::PRIMARY_LOCALE,$variables,$copy);
        }
        $email=(string)apply_filters('dzn_absence_admin_recipient',(string)get_option('admin_email'),$lessonId,$scheduleVersionId,$claimKind,$excess);
        if(!is_email($email))return false;
        try{
            return class_exists(DelnavazanEmailRenderer::class)
                ?DelnavazanEmailRenderer::send($email,$copy['subject'],$copy['body'],array('locale'=>NotificationCatalogue::PRIMARY_LOCALE,'audience'=>'admin','button_parts'=>$copy['button_parts']??null,'cta'=>array('url'=>(string)($copy['cta_url']??$reviewUrl),'label'=>'بازبینی حضور و غیاب')))
                :(bool)wp_mail($email,$copy['subject'],$copy['body']);
        }catch(\Throwable){
            return false;
        }
    }

    /** The occurrence facts both notices read; one query, no second authority. */
    private static function claimRow(int $lessonId,int $scheduleVersionId):?object{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $row=$wpdb->get_row($wpdb->prepare(
            "SELECT t.id teacher_id,t.email,t.phone,t.country_code,t.timezone teacher_timezone,COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),t.persian_name,'') teacher_name,
                    COALESCE(NULLIF(s.display_name,''),NULLIF(s.reference_code,''),'هنرجو') student_name,
                    v.starts_at_utc,v.ends_at_utc,v.schedule_timezone,
                    COALESCE(NULLIF(i.name_fa,''),NULLIF(c.name_fa,''),NULLIF(c.name_en,''),'کلاس') course_name
             FROM {$p}lessons l
             INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.id=%d AND v.lesson_id=l.id
             INNER JOIN {$p}teachers t ON t.id=l.teacher_id AND t.archived_at IS NULL
             INNER JOIN {$p}students s ON s.id=l.student_id
             LEFT JOIN {$p}courses c ON c.id=l.course_id
             LEFT JOIN {$p}instruments i ON i.id=c.instrument_id
             WHERE l.id=%d AND l.archived_at IS NULL LIMIT 1",
            $scheduleVersionId,$lessonId
        ));
        return is_object($row)?$row:null;
    }

    /** Independent Teacher SMS leg; never changes the email/evidence outcome. */
    private static function sendSms(object $row,string $eventKey,array $variables):void{
        if(!class_exists(NotificationChannelPolicy::class)||!NotificationChannelPolicy::allows($eventKey,'sms'))return;
        $phone=trim((string)($row->phone??''));if($phone==='')return;
        $to=PhoneNumberNormalizer::toE164($phone,(string)($row->country_code??'IR'));if($to==='')return;
        if((new NotificationSuppressionGuard())->suppressed('teacher',(int)$row->teacher_id,$eventKey))return;
        $provider=SmsProviderRoutingPolicy::select($to);if($provider==='off')return;
        $settings=new IntegrationSettingsService();
        try{
            if(!$settings->verified('sms_ir'))return;
            $result=(new SmsIrAdapter($settings))->sendBookingNotification($to,(int)($variables['lesson_id']??0),'',$eventKey,$variables);
            if(empty($result['acknowledged'])){
                $reason=($result['permanent_failure']??'')==='parameter_validation'||(int)($result['provider_code']??0)===114
                    ?SmsParameterValidator::diagnostic((array)$result,'')
                    :'provider_not_acknowledged';
                do_action('dzn_attendance_notification_sms_failed',(int)$row->teacher_id,$reason);
            }
        }catch(\Throwable $error){do_action('dzn_attendance_notification_sms_failed',(int)$row->teacher_id,get_class($error));}
    }
}
