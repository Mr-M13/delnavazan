<?php
namespace Delnavazan\Platform\Integrations;

final class TeacherClassJoinController {
    public static function register():void{add_action('admin_post_dzn_teacher_join_class',array(__CLASS__,'join'));}
    public static function join():never{
        if(!is_user_logged_in())auth_redirect();
        check_admin_referer('dzn_teacher_join_class');
        try{
            $target=(new TeacherClassJoinService())->target((string)($_POST['lesson_uid']??''),(string)($_POST['schedule_version_uid']??''));
            try{GoogleWorkspace\MeetRecorderQueue::enqueueForLessonUid((string)($_POST['lesson_uid']??''));}catch(\Throwable){}
            try{GoogleWorkspace\MeetAttendanceClaimService::forLessonUid((string)($_POST['lesson_uid']??''),'teacher');}catch(\Throwable){}
            nocache_headers();header('Referrer-Policy: no-referrer');wp_redirect($target,302,'Delnavazan');exit;
        }catch(\Throwable){
            wp_safe_redirect(add_query_arg(array('teacher-view'=>'classes','class_status'=>self::failureStatus((string)($_POST['lesson_uid']??''),(string)($_POST['schedule_version_uid']??''))),home_url('/teacher-portal/')));exit;
        }
    }

    /**
     * Explain a refused join with the classroom state instead of one generic error: "not prepared
     * yet" and "co-host not confirmed" need different actions from the Teacher.
     */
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
