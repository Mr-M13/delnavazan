<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\PrincipalInvitationRepository;
use Delnavazan\Platform\Portals\PortalPrincipalResolver;

/**
 * Teacher-owned rejected reschedule proposals that still need a new time.
 *
 * Only the latest proposal per lesson is surfaced. A newer pending proposal already means the
 * Teacher acted; after three rejections the case is escalated to the administrator queue.
 */
final class TeacherRescheduleAttentionReadService {
    private PortalPrincipalResolver $principals;

    public function __construct(?PortalPrincipalResolver $principals=null){
        $this->principals=$principals??new PortalPrincipalResolver();
    }

    public function own():array{
        $principal=$this->principals->resolve('teacher');
        $teacherId=(int)$principal['id'];
        if(!(new PrincipalInvitationRepository())->hasActiveTeacherAuthority($this->principals->wordpressUserId(),$teacherId))throw new \InvalidArgumentException('teacher_onboarding_required');
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT r.id proposal_id,r.uid proposal_uid,r.lesson_id,r.student_id,r.proposed_starts_at_utc,r.proposed_ends_at_utc,r.schedule_timezone,r.decided_at,r.expires_at,r.state proposal_state,r.failure_code,
                    (SELECT COUNT(*) FROM {$p}lesson_reschedule_proposals x WHERE x.lesson_id=r.lesson_id AND x.state='rejected') rejection_count,
                    l.uid lesson_uid,l.lifecycle_state,
                    v.uid schedule_version_uid,v.starts_at_utc current_start_utc,v.ends_at_utc current_end_utc,
                    COALESCE(NULLIF(s.display_name,''),NULLIF(s.reference_code,''),'هنرجو') student_name,
                    COALESCE(NULLIF(i.name_fa,''),NULLIF(c.name_fa,''),NULLIF(c.name_en,''),'') course_name,
                    (SELECT e.reason_code FROM {$p}lesson_reschedule_events e WHERE e.proposal_id=r.id AND e.event_type='proposed' ORDER BY e.id ASC LIMIT 1) proposal_reason,
                    (SELECT COUNT(*) FROM {$p}canonical_lesson_schedule_versions pv WHERE pv.id=r.schedule_version_id AND pv.lesson_id=r.lesson_id AND pv.applicable_slot=1 AND pv.superseded_at IS NULL) proposal_version_applicable,
                    (SELECT d.outcome_code FROM {$p}canonical_lesson_delivery_outcomes d WHERE d.lesson_id=l.id AND d.applicable_slot=1 LIMIT 1) delivery_outcome
             FROM {$p}lesson_reschedule_proposals r
             INNER JOIN {$p}lessons l ON l.id=r.lesson_id AND l.archived_at IS NULL
             INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1
             INNER JOIN {$p}students s ON s.id=r.student_id
             LEFT JOIN {$p}courses c ON c.id=l.course_id
             LEFT JOIN {$p}instruments i ON i.id=c.instrument_id
             WHERE r.teacher_id=%d AND (r.state IN ('rejected','failed') OR (r.state='pending' AND (".LessonRescheduleService::expiredSqlCondition('r')." OR NOT EXISTS (SELECT 1 FROM {$p}canonical_lesson_schedule_versions pv WHERE pv.id=r.schedule_version_id AND pv.lesson_id=r.lesson_id AND pv.applicable_slot=1 AND pv.superseded_at IS NULL))))
               AND NOT EXISTS (SELECT 1 FROM {$p}lesson_reschedule_proposals newer WHERE newer.lesson_id=r.lesson_id AND newer.id>r.id)
             ORDER BY COALESCE(r.decided_at,r.expires_at) DESC,r.id DESC LIMIT 20",
            $teacherId
        ));
        if($wpdb->last_error!=='')throw new \RuntimeException('teacher_reschedule_attention_unavailable');
        $now=time();
        $result=array();
        foreach((array)$rows as $row){
            $lifecycle=(string)$row->lifecycle_state;
            $outcome=(string)($row->delivery_outcome??'');
            $ended=strtotime((string)$row->current_end_utc.' UTC')<=$now;
            $kind=(string)($row->proposal_reason??'')==='teacher_replacement_proposed'?'replacement':($lifecycle==='completed'||$ended?'replacement':'reschedule');
            $state=(string)$row->proposal_state;
            $staleVersion=$state==='pending'&&(int)($row->proposal_version_applicable??0)===0;
            $expired=$state==='pending'&&!$staleVersion&&LessonRescheduleService::proposalExpired((string)$row->proposed_starts_at_utc,$row->expires_at===null?null:(string)$row->expires_at,$now);
            $result[]=array(
                'proposal_id'=>(int)$row->proposal_id,
                'proposal_uid'=>(string)$row->proposal_uid,
                'lesson_id'=>(int)$row->lesson_id,
                'lesson_uid'=>(string)$row->lesson_uid,
                'schedule_version_uid'=>(string)$row->schedule_version_uid,
                'current_start_utc'=>(string)$row->current_start_utc,
                'current_end_utc'=>(string)$row->current_end_utc,
                'proposed_starts_at_utc'=>(string)$row->proposed_starts_at_utc,
                'schedule_timezone'=>(string)$row->schedule_timezone,
                'decided_at'=>(string)($row->decided_at??''),
                'expires_at'=>(string)($row->expires_at??''),
                'proposal_state'=>($staleVersion?'failed':($expired?'expired':$state)),
                'failure_code'=>$staleVersion?'stale_schedule_version':($expired?'proposal_expired':($row->failure_code===null?null:(string)$row->failure_code)),
                'request_kind'=>$kind,
                'rejection_count'=>(int)$row->rejection_count,
                'lifecycle_state'=>$lifecycle,
                'student'=>(string)$row->student_name,
                'course'=>(string)$row->course_name,
                'has_outcome'=>$outcome!=='',
                'delivery_outcome'=>$outcome,
            );
        }
        return $result;
    }

    /**
     * Pending Teacher proposals awaiting the Student's decision. This is a read-only status view;
     * the Teacher cannot silently replace a proposal while the Student is deciding.
     */
    public function ownPending():array{
        $principal=$this->principals->resolve('teacher');
        $teacherId=(int)$principal['id'];
        if(!(new PrincipalInvitationRepository())->hasActiveTeacherAuthority($this->principals->wordpressUserId(),$teacherId))throw new \InvalidArgumentException('teacher_onboarding_required');
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT r.id proposal_id,r.uid proposal_uid,r.lesson_id,r.proposed_starts_at_utc,r.proposed_ends_at_utc,r.schedule_timezone,r.expires_at,r.created_at,
                    l.uid lesson_uid,l.lifecycle_state,
                    v.uid schedule_version_uid,v.starts_at_utc current_start_utc,v.ends_at_utc current_end_utc,
                    COALESCE(NULLIF(s.display_name,''),NULLIF(s.reference_code,''),'هنرجو') student_name,
                    COALESCE(NULLIF(i.name_fa,''),NULLIF(c.name_fa,''),NULLIF(c.name_en,''),'') course_name,
                    (SELECT e.reason_code FROM {$p}lesson_reschedule_events e WHERE e.proposal_id=r.id AND e.event_type='proposed' ORDER BY e.id ASC LIMIT 1) proposal_reason,
                    (SELECT d.outcome_code FROM {$p}canonical_lesson_delivery_outcomes d WHERE d.lesson_id=l.id AND d.applicable_slot=1 LIMIT 1) delivery_outcome
             FROM {$p}lesson_reschedule_proposals r
             INNER JOIN {$p}lessons l ON l.id=r.lesson_id AND l.archived_at IS NULL
             INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1
             INNER JOIN {$p}students s ON s.id=r.student_id
             LEFT JOIN {$p}courses c ON c.id=l.course_id
             LEFT JOIN {$p}instruments i ON i.id=c.instrument_id
             WHERE r.teacher_id=%d AND r.state='pending' AND ".LessonRescheduleService::pendingSqlCondition('r')."
               AND EXISTS (SELECT 1 FROM {$p}canonical_lesson_schedule_versions pv WHERE pv.id=r.schedule_version_id AND pv.lesson_id=r.lesson_id AND pv.applicable_slot=1 AND pv.superseded_at IS NULL)
             ORDER BY r.proposed_starts_at_utc,r.id LIMIT 20",
            $teacherId
        ));
        if($wpdb->last_error!=='')throw new \RuntimeException('teacher_pending_reschedule_unavailable');
        $result=array();
        foreach((array)$rows as$row){
            $kind=(string)($row->proposal_reason??'')==='teacher_replacement_proposed'?'replacement':'reschedule';
            $result[]=array(
                'proposal_id'=>(int)$row->proposal_id,'proposal_uid'=>(string)$row->proposal_uid,
                'lesson_id'=>(int)$row->lesson_id,'lesson_uid'=>(string)$row->lesson_uid,
                'schedule_version_uid'=>(string)$row->schedule_version_uid,
                'current_start_utc'=>(string)$row->current_start_utc,'current_end_utc'=>(string)$row->current_end_utc,
                'proposed_starts_at_utc'=>(string)$row->proposed_starts_at_utc,'proposed_ends_at_utc'=>(string)$row->proposed_ends_at_utc,
                'schedule_timezone'=>(string)$row->schedule_timezone,'expires_at'=>(string)$row->expires_at,
                'request_kind'=>$kind,'student'=>(string)$row->student_name,'course'=>(string)$row->course_name,
                'lifecycle_state'=>(string)$row->lifecycle_state,
                'has_outcome'=>(string)($row->delivery_outcome??'')!=='',
            );
        }
        return $result;
    }
}
