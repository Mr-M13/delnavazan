<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\ProviderReferenceVault;
use Delnavazan\Platform\Core\Infrastructure\Repository\ProviderIntegrationRepository;
use Delnavazan\Platform\Portals\{ParticipantJoinWindow,PortalAccessPolicy,PortalPrincipalResolver};

/**
 * Student-owned secure entry to a canonical term Lesson's provider event.
 *
 * This mirrors the Teacher join boundary: ownership is re-proved, the exact current schedule
 * version is required, the join window is enforced, and only a verified Google Calendar mapping
 * with an active vaulted reference may be opened. No raw provider reference is sent to the browser
 * until after the authenticated POST.
 */
final class StudentClassJoinService {
    public function __construct(private ?ProviderIntegrationRepository $repository=null,private ?ProviderReferenceVault $vault=null){
        $this->repository??=new ProviderIntegrationRepository();$this->vault??=new ProviderReferenceVault();
    }
    public function target(string $lessonUid,string $scheduleUid):string{
        $lessonUid=trim($lessonUid);$scheduleUid=trim($scheduleUid);
        if($lessonUid===''||$scheduleUid==='')throw new \InvalidArgumentException('portal_object_not_portal_visible');
        if(class_exists('Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\MeetClassroomJoinService')){
            $centralService=new \Delnavazan\Platform\Integrations\GoogleWorkspace\MeetClassroomJoinService();
            // The resolver repairs a missing or stale central classroom at the moment of need and
            // fails closed when it still cannot be prepared. A host-gated Calendar space must never
            // be served instead: the participant would wait behind an admit button nobody can press.
            $central=$centralService->resolveForLesson($lessonUid,$scheduleUid,'student');
            if($central!==null)return $central;
        }
        $principal=(new PortalPrincipalResolver())->resolve('student');
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $lesson=$wpdb->get_row($wpdb->prepare("SELECT id,record_model,lifecycle_state FROM {$p}lessons WHERE uid=%s AND archived_at IS NULL LIMIT 1",$lessonUid));
        $schedule=$wpdb->get_row($wpdb->prepare("SELECT id,lesson_id,starts_at_utc,ends_at_utc,applicable_slot FROM {$p}canonical_lesson_schedule_versions WHERE uid=%s LIMIT 1",$scheduleUid));
        if(!$lesson||!$schedule||(int)$schedule->lesson_id!==(int)$lesson->id||(int)$schedule->applicable_slot!==1)throw new \InvalidArgumentException('portal_object_not_portal_visible');
        // A cancelled, completed, or legacy occurrence must not open its old Meet reference.
        if((string)($lesson->record_model??'')!=='canonical_term_lesson_v1'||(string)($lesson->lifecycle_state??'')!=='authorised')throw new \InvalidArgumentException('portal_object_not_portal_visible');
        PortalAccessPolicy::assertObject('student_portal','lesson',(int)$lesson->id,$principal);
        $start=strtotime((string)$schedule->starts_at_utc.' UTC');$end=strtotime((string)$schedule->ends_at_utc.' UTC');$now=time();
        if(!$start||!$end||!ParticipantJoinWindow::contains($start,$end,$now))throw new \InvalidArgumentException('portal_action_outside_window');
        $mapping=$this->repository->activeCalendarMapping((int)$lesson->id,(int)$schedule->id,false);
        if(!$mapping||(string)$mapping->provider_code!=='google_calendar'||(string)$mapping->projection_state!=='verified')throw new \InvalidArgumentException('portal_capability_unknown');
        $secret=$this->repository->projectionSecret('calendar_event',(int)$mapping->id,false);
        if(!$secret||(string)$secret->state!=='active')throw new \InvalidArgumentException('portal_capability_unknown');
        $references=$this->vault->open('calendar_event',(int)$mapping->id,$secret);
        $uri=trim((string)($references['join_uri_reference']??''));
        if($uri==='')throw new \InvalidArgumentException('portal_capability_unknown');
        return $uri;
    }
}
