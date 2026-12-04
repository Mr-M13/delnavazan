<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\LessonRescheduleRepository;

/**
 * Consequences of a recorded Student absence claim.
 *
 * Evidence is written by the attendance intake first; this service only decides whether the
 * occurrence still owns a Term replacement slot and tells the owning Teacher and the administrator.
 * A claim that the allowance can no longer fund is recorded as an excess exception instead of a
 * Teacher task, and every notice here is best-effort: a transport failure never reverses evidence.
 */
final class AttendanceAbsenceClaimRecorder {
    /**
     * @return array{excess:bool,allocation:array}
     */
    public function afterClaim(int $lesson,int $scheduleVersionId,string $claimKind,string $reasonCode):array{
        global $wpdb;
        $p=$wpdb->prefix.'dzn_';
        $termId=(int)$wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$p}lessons WHERE id=%d LIMIT 1",$lesson));
        $allocation=$termId>0?(new LessonRescheduleRepository())->lessonAbsenceAllocation($lesson,$scheduleVersionId,$termId):array('eligible'=>false,'allocated'=>false);
        $excess=!empty($allocation['eligible'])&&empty($allocation['allocated']);
        $notifications=new CanonicalAttendanceNotificationService();
        if(!$excess){
            // The Teacher owns the replacement conversation. Email is best-effort; the durable
            // pending task is the Teacher portal absence read.
            try{$notifications->notifyTeacher($lesson,$scheduleVersionId,$claimKind);}catch(\Throwable){}
        }else{
            $this->recordExcessException($lesson);
        }
        // The administrator sees every Student absence claim, including an excess claim that no
        // longer owns a replacement slot: whether the Academy still owes a replacement is an
        // operational decision, not the Teacher's conversation. Best-effort; the Attendance review
        // queue is the durable administrator surface.
        try{$notifications->notifyAdministrator($lesson,$scheduleVersionId,$claimKind,$reasonCode,$excess);}catch(\Throwable){}
        return array('excess'=>$excess,'allocation'=>$allocation);
    }

    /** Durable administrator visibility for an absence the Term allowance cannot fund. */
    private function recordExcessException(int $lesson):void{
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
}
