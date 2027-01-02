<?php
namespace Delnavazan\Platform\Portals;

use Delnavazan\Platform\Core\Application\CanonicalAttendanceIntakeService;

/**
 * Teacher-owned delivery reports. A delivered report and an issue report are both Phase-P evidence;
 * neither is canonical attendance truth. An administrator reviews the exact case before any Phase-O
 * outcome or lifecycle correction is recorded. Repeated submissions are idempotent.
 */
final class TeacherDeliveryClaimController {
    public const ACTION_ISSUE='dzn_teacher_report_delivery_issue';
    public const ACTION_DELIVERED='dzn_teacher_report_delivery';

    public static function register():void{
        add_action('admin_post_'.self::ACTION_ISSUE,array(__CLASS__,'submit'));
        add_action('admin_post_'.self::ACTION_DELIVERED,array(__CLASS__,'submitDelivered'));
    }

    public static function submit():never{self::handle(self::ACTION_ISSUE,'teacher_delivery_issue','delivery_issue_recorded');}
    public static function submitDelivered():never{
        if(!is_user_logged_in())auth_redirect();
        $nonce=sanitize_text_field((string)($_POST['_wpnonce']??''));
        if(!wp_verify_nonce($nonce,'dzn_teacher_report_delivery'))wp_die('Forbidden',403);
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST')self::back('completion_unavailable');
        $lessonUid=trim((string)($_POST['lesson_uid']??''));
        $scheduleUid=trim((string)($_POST['schedule_version_uid']??''));
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $lesson=max(0,(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}lessons WHERE uid=%s AND archived_at IS NULL LIMIT 1",$lessonUid)));
        if($lesson<1||$scheduleUid==='')self::back('completion_unavailable');
        try{
            $result=(new \Delnavazan\Platform\Core\Application\TeacherDeliveryConfirmationService())->confirm(
                $lesson,
                $scheduleUid,
                'teacher-confirmation:'.get_current_user_id().':'.$lesson.':'.$scheduleUid
            );
            if(!empty($result['already_completed']))self::back(!empty($result['already_automatic'])?'class_auto_recorded':'class_already_recorded');
            self::back('class_completed');
        }catch(\InvalidArgumentException $error){
            self::back(self::deliveryError((string)$error->getMessage()));
        }catch(\Throwable){
            self::back('completion_unavailable');
        }
    }

    /** Map a controlled refusal to the Teacher-facing status without leaking internals. */
    private static function deliveryError(string $reason):string{
        return match($reason){
            'occurrence_not_ended'=>'completion_too_early',
            'manual_attendance_window_expired'=>'manual_window_expired',
            'attendance_settlement_in_progress'=>'attendance_settlement_in_progress',
            'attendance_conflict_review_required'=>'attendance_conflict_review_required',
            'attendance_outcome_final','lesson_cancelled','schedule_version_conflict','portal_object_not_owned'=>'completion_not_allowed',
            'lesson_suspended_under_bcp_001'=>'completion_suspended_emergency',
            default=>'completion_unavailable',
        };
    }

    private static function handle(string $nonceAction,string $reasonCode,string $success):never{
        if(!is_user_logged_in())auth_redirect();
        $nonce=sanitize_text_field((string)($_POST['_wpnonce']??''));
        if(!wp_verify_nonce($nonce,$nonceAction))wp_die('Forbidden',403);
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST')self::back('delivery_issue_unavailable');
        $lessonUid=trim((string)($_POST['lesson_uid']??''));
        $scheduleUid=trim((string)($_POST['schedule_version_uid']??''));
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $lesson=max(0,(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}lessons WHERE uid=%s AND archived_at IS NULL LIMIT 1",$lessonUid)));
        $schedule=$wpdb->get_row($wpdb->prepare("SELECT id,starts_at_utc FROM {$p}canonical_lesson_schedule_versions WHERE uid=%s AND lesson_id=%d AND applicable_slot=1 LIMIT 1",$scheduleUid,$lesson));
        try{
            if($lesson<1||!$schedule)throw new \InvalidArgumentException('portal_object_not_portal_visible');
            (new CanonicalAttendanceIntakeService())->submitClaim($lesson,(int)$schedule->id,array(
                'claim_kind'=>'delivery_claim',
                'reason_code'=>$reasonCode,
                // The occurrence anchor keeps an exact replay stable; the recorded receipt time is
                // still captured separately by canonical intake.
                'observed_at'=>(string)$schedule->starts_at_utc,
                'evidence_reference'=>'authenticated-teacher:'.get_current_user_id().':'.$lesson.':'.(int)$schedule->id.':'.$reasonCode,
            ),'teacher-claim:'.get_current_user_id().':'.$lesson.':'.(int)$schedule->id.':'.$reasonCode);
            self::back($success);
        }catch(\Throwable){self::back('delivery_issue_unavailable');}
    }

    private static function back(string $status):never{
        wp_safe_redirect(add_query_arg(array('teacher-view'=>'classes','class_status'=>$status),home_url('/teacher-portal/')));exit;
    }
}
