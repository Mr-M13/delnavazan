<?php
namespace Delnavazan\Platform\Integrations;

/** Authenticated Student boundary for opening a canonical term Lesson's secure Meet link. */
final class StudentClassJoinController {
    public static function register():void{add_action('admin_post_dzn_student_join_class',array(__CLASS__,'join'));}
    public static function join():never{
        if(!is_user_logged_in())auth_redirect();
        check_admin_referer('dzn_student_join_class');
        try{
            $target=(new StudentClassJoinService())->target((string)($_POST['lesson_uid']??''),(string)($_POST['schedule_version_uid']??''));
            try{GoogleWorkspace\MeetAttendanceClaimService::forLessonUid((string)($_POST['lesson_uid']??''),'student');}catch(\Throwable){}
            nocache_headers();header('Referrer-Policy: no-referrer');wp_redirect($target,302,'Delnavazan');exit;
        }catch(\Throwable){
            wp_safe_redirect(add_query_arg(array('join_status'=>self::failureStatus((string)($_POST['lesson_uid']??''),(string)($_POST['schedule_version_uid']??''))),home_url('/student-portal/')));exit;
        }
    }

    /** Explain a refused join with the classroom state instead of one generic error. */
    private static function failureStatus(string $lessonUid,string $scheduleUid):string{
        try{
            $readiness=(new GoogleWorkspace\MeetClassroomJoinService())->readinessForRow(array(
                'lesson_uid'=>$lessonUid,'schedule_version_uid'=>$scheduleUid,
            ),false);
        }catch(\Throwable){return 'join_unavailable';}
        $state=(string)($readiness['state']??'');
        if(in_array($state,array('missing','provisioning'),true))return 'classroom_preparing';
        if($state==='blocked')return 'cohost_blocked';
        return 'join_unavailable';
    }
}
