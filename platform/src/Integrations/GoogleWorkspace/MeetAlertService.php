<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Support\Identifier;

/**
 * The single operator alert channel for Google Meet health.
 *
 * Recording and attendance used to raise alerts through separate private helpers, so an attendance
 * failure — an unprovisioned evidence actor, an unresolved organizer account, a rejected intake —
 * stayed invisible while the integration screen reported a healthy connection. Both paths now share
 * one deduplicated channel: at most one open row per classroom and code, one administrator email,
 * and a durable `resolved` state once the condition clears.
 */
final class MeetAlertService {
    private GoogleWorkspaceRepository $repository;

    public function __construct(?GoogleWorkspaceRepository $repository=null){
        $this->repository=$repository??new GoogleWorkspaceRepository();
    }

    /** Record one open alert per classroom/code and notify the administrator once. */
    public function raise(int $classroomId,string $code,string $detail,?string $detailText=null):void{
        if($classroomId<1||$code==='')return;
        if($this->repository->openAlert($classroomId,$code))return;
        try{
            $this->repository->insertAlert(array(
                'uid'=>Identifier::uid(),'classroom_id'=>$classroomId,'alert_code'=>$code,
                'detail_code'=>$detail,'detail_text'=>$detailText!==null?substr($detailText,0,255):null,
                'state'=>'open','created_at'=>gmdate('Y-m-d H:i:s'),
                'acknowledged_at'=>null,'acknowledged_by'=>null,
            ));
            if(function_exists('do_action'))do_action('dzn_meet_recording_alert',$classroomId,$code,$detail,$detailText);
            $this->notify($classroomId,$code,$detail,$detailText);
        }catch(\Throwable){}
    }

    /** Close the open alert for this classroom/code once the condition no longer holds. */
    public function resolve(int $classroomId,string $code):void{
        if($classroomId<1||$code==='')return;
        try{
            $open=$this->repository->openAlert($classroomId,$code);
            if(!$open)return;
            $now=gmdate('Y-m-d H:i:s');
            // The schema keeps one row per (classroom, alert_code, state), so a previous resolved
            // row would collide with the transition of a later failure cycle. Keep the latest
            // resolution state and allow repeated failure/recovery cycles without stuck open alerts.
            $this->repository->pruneResolvedAlerts($classroomId,$code);
            $this->repository->updateAlert((int)$open->id,array(
                'state'=>'resolved','acknowledged_at'=>$now,'acknowledged_by'=>0,
            ),array('id'=>(int)$open->id));
        }catch(\Throwable){}
    }

    private function notify(int $classroomId,string $code,string $detail,?string $detailText):void{
        if(!function_exists('wp_mail')||!function_exists('get_option'))return;
        $to=(string)get_option('admin_email');
        if($to===''||!function_exists('is_email')||!is_email($to))return;
        wp_mail($to,'Delnavazan Meet alert','Classroom #'.$classroomId.' · '.$code.' · '.$detail.($detailText?' · '.$detailText:'').'\n\nOpen Settings → Integrations for the Meet health report.');
    }
}
