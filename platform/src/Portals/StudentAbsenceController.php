<?php
namespace Delnavazan\Platform\Portals;

use Delnavazan\Platform\Core\Application\CanonicalAttendanceIntakeService;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceNotificationService;
use Delnavazan\Platform\Core\Application\ExceptionService;
use Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository;

/**
 * Student-owned attendance reports.
 *
 * Both actions create Phase-P evidence only: an advance absence notice, or a post-class report that
 * the lesson was missed or is disputed. They never settle attendance or complete/cancel a Lesson.
 * The idempotency key and the occurrence-anchored observation instant are deterministic, so a
 * repeated submission (double click, retry, browser refresh) converges on the first report.
 */
final class StudentAbsenceController {
    public const ACTION_ADVANCE='dzn_student_report_absence';
    public const ACTION_ISSUE='dzn_student_report_lesson_issue';

    public static function register():void{
        add_action('admin_post_'.self::ACTION_ADVANCE,array(__CLASS__,'submit'));
        add_action('admin_post_'.self::ACTION_ISSUE,array(__CLASS__,'submitIssue'));
    }

    public static function submit():never{
        self::handle(self::ACTION_ADVANCE,'advance_absence_claim','student_advance_absence','absence_recorded','absence_unavailable');
    }

    public static function submitIssue():never{
        $reason=sanitize_key((string)($_POST['issue_reason']??'student_reports_missed_class'));
        if(!in_array($reason,array('student_reports_missed_class','student_disputes_class'),true))self::back('issue_unavailable');
        self::handle(self::ACTION_ISSUE,'attendance_claim',$reason,'lesson_issue_recorded','issue_unavailable');
    }

    private static function handle(string $nonceAction,string $claimKind,string $reasonCode,string $success,string $failure):never{
        if(!is_user_logged_in())auth_redirect();
        $nonce=sanitize_text_field((string)($_POST['_wpnonce']??''));
        if(!wp_verify_nonce($nonce,$nonceAction))wp_die('Forbidden',403);
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST')self::back($failure);
        $lessonUid=trim((string)($_POST['lesson_uid']??''));
        $scheduleUid=trim((string)($_POST['schedule_version_uid']??''));
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $lesson=max(0,(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}lessons WHERE uid=%s AND archived_at IS NULL LIMIT 1",$lessonUid)));
        $schedule=$wpdb->get_row($wpdb->prepare("SELECT id,starts_at_utc,ends_at_utc FROM {$p}canonical_lesson_schedule_versions WHERE uid=%s AND lesson_id=%d AND applicable_slot=1 LIMIT 1",$scheduleUid,$lesson));
        try{
            if($lesson<1||!$schedule)throw new \InvalidArgumentException('portal_object_not_portal_visible');
            // A notice submitted after the occurrence began is still the Student's own report that
            // they missed the class. It becomes a post-occurrence attendance claim instead of a
            // prospective advance notice, so the same form works before and after the class.
            $startTs=strtotime((string)$schedule->starts_at_utc.' UTC');
            $anchoredAt=$claimKind==='advance_absence_claim'?(string)$schedule->starts_at_utc:(string)$schedule->ends_at_utc;
            if($claimKind==='advance_absence_claim' && $startTs && $startTs<=time()){
                $claimKind='attendance_claim';
                $reasonCode='student_reports_missed_class';
                $anchoredAt=gmdate('Y-m-d H:i:s');
            }
            (new CanonicalAttendanceIntakeService())->submitClaim($lesson,(int)$schedule->id,array(
                'claim_kind'=>$claimKind,
                'reason_code'=>$reasonCode,
                'observed_at'=>$anchoredAt,
                'evidence_reference'=>'authenticated-student:'.get_current_user_id().':'.$lesson.':'.(int)$schedule->id.':'.$reasonCode,
            ),'student-claim:'.get_current_user_id().':'.$lesson.':'.(int)$schedule->id.':'.$reasonCode);
            // Attendance evidence is recorded even when the Term allowance is exhausted. The
            // allocation decides whether this occurrence owns a replacement slot; an excess report
            // must not create a Teacher task or a replacement-request notification.
            $termId=(int)$wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$p}lessons WHERE id=%d LIMIT 1",$lesson));
            $allocation=$termId>0?(new LessonRescheduleRepository())->lessonAbsenceAllocation($lesson,(int)$schedule->id,$termId):array('eligible'=>false,'allocated'=>false);
            $excess=!empty($allocation['eligible'])&&empty($allocation['allocated']);
            $notifications=new CanonicalAttendanceNotificationService();
            if(!$excess){
                // The Teacher owns the replacement conversation. Email is best-effort; the durable
                // pending task is the Teacher portal absence read.
                try{$notifications->notifyTeacher($lesson,(int)$schedule->id,$claimKind);}catch(\Throwable){}
            }else{
                self::recordExcessException($lesson);
            }
            // The administrator sees every Student absence claim, including an excess claim that no
            // longer owns a replacement slot: whether the Academy still owes a replacement is an
            // operational decision, not the Teacher's conversation. Best-effort; the Attendance
            // review queue is the durable administrator surface.
            try{$notifications->notifyAdministrator($lesson,(int)$schedule->id,$claimKind,$reasonCode,$excess);}catch(\Throwable){}
            self::back($excess?'absence_recorded_no_replacement':$success);
        }catch(\Throwable){self::back($failure);}
    }

    /** Durable administrator visibility for an absence the Term allowance cannot fund. */
    private static function recordExcessException(int $lesson):void{
        if(!class_exists(ExceptionService::class)||!isset($GLOBALS['wpdb']))return;
        try{
            (new ExceptionService())->recordTrusted(array(
                'exception_type'=>'lesson_replacement_exception','severity'=>'warning',
                'entity_type'=>'lesson','entity_id'=>$lesson,
                'fingerprint_key'=>'replacement_entitlement_exhausted:'.$lesson,
                'summary'=>'A Student absence was recorded after the Term replacement allowance was fully allocated; no replacement task was created.',
                'error_code'=>'replacement_entitlement_exhausted','retry_available'=>false,
            ));
        }catch(\Throwable){
            // The absence evidence is already durable; exception visibility must not reverse it.
        }
    }

    private static function back(string $status):never{
        wp_safe_redirect(add_query_arg(array('portal-view'=>'home','absence_status'=>$status),home_url('/student-portal/')));exit;
    }
}
