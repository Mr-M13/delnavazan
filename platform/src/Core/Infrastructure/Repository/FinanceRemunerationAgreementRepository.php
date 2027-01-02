<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

/** Persistence boundary for effective-dated Student+Teacher (+Course) remuneration agreements. */
final class FinanceRemunerationAgreementRepository extends FinanceRepository {
    public function __construct(){parent::__construct();}
    public function byId(int $id,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}finance_remuneration_agreements WHERE id=%d".($lock?' FOR UPDATE':''),$id);
    }
    public function liveForScope(int $studentId,int $teacherId,string $scopeKind,int $courseScopeId,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}finance_remuneration_agreements WHERE student_id=%d AND teacher_id=%d AND scope_kind=%s AND course_scope_id=%d AND active_slot=1".($lock?' FOR UPDATE':''),$studentId,$teacherId,$scopeKind,$courseScopeId);
    }
    public function covering(int $studentId,int $teacherId,int $courseId,string $instantUtc,bool $lock=false):array{
        return $this->many("SELECT * FROM {$this->p}finance_remuneration_agreements WHERE student_id=%d AND teacher_id=%d AND (scope_kind='student_teacher' OR (scope_kind='student_teacher_course' AND course_scope_id=%d)) AND effective_from<=%s AND (effective_until IS NULL OR effective_until>%s) ORDER BY id ASC".($lock?' FOR UPDATE':''),$studentId,$teacherId,$courseId,$instantUtc,$instantUtc);
    }
    public function agreementsForTeacher(int $teacherId):array{
        return $this->many("SELECT * FROM {$this->p}finance_remuneration_agreements WHERE teacher_id=%d ORDER BY student_id,scope_kind,course_scope_id,effective_from,id",$teacherId);
    }
    public function agreementsForScope(int $studentId,int $teacherId,string $scopeKind,int $courseScopeId):array{
        return $this->many("SELECT * FROM {$this->p}finance_remuneration_agreements WHERE student_id=%d AND teacher_id=%d AND scope_kind=%s AND course_scope_id=%d ORDER BY effective_from,id",$studentId,$teacherId,$scopeKind,$courseScopeId);
    }
    public function maxVersion(int $studentId,int $teacherId,string $scopeKind,int $courseScopeId):int{
        return (int)$this->value("SELECT COALESCE(MAX(agreement_version),0) FROM {$this->p}finance_remuneration_agreements WHERE student_id=%d AND teacher_id=%d AND scope_kind=%s AND course_scope_id=%d",$studentId,$teacherId,$scopeKind,$courseScopeId);
    }
    public function insertAgreement(array $data):int{return $this->insert('finance_remuneration_agreements',$data,'Remuneration agreement persistence failed');}
    public function insertEvent(array $data):int{return $this->insert('finance_remuneration_agreement_events',$data,'Remuneration agreement event persistence failed');}
    public function events(int $agreementId,bool $lock=false):array{
        return $this->many("SELECT * FROM {$this->p}finance_remuneration_agreement_events WHERE agreement_id=%d ORDER BY event_sequence,id".($lock?' FOR UPDATE':''),$agreementId);
    }
    public function eventCount(int $agreementId):int{return (int)$this->value("SELECT COUNT(*) FROM {$this->p}finance_remuneration_agreement_events WHERE agreement_id=%d",$agreementId);}
    /** The recorded withdrawal instant of an agreement version, used to end future coverage without rewriting the interval. */
    public function withdrawnAt(int $agreementId):?string{
        $rows=$this->manyChecked("SELECT occurred_at FROM {$this->p}finance_remuneration_agreement_events WHERE agreement_id=%d AND event_type='withdrawn' ORDER BY event_sequence DESC,id DESC LIMIT 1",$agreementId);
        return $rows===array()?null:(string)$rows[0]->occurred_at;
    }
    /** Only the one-way closure edge is mutable; a recorded amount, treatment or start is never rewritten. */
    public function closeInterval(int $agreementId,string $effectiveUntil,string $now):int{
        global $wpdb;$table=$this->declared('finance_remuneration_agreements');
        $changed=$wpdb->query($wpdb->prepare("UPDATE {$table} SET effective_until=%s,updated_at=%s WHERE id=%d AND effective_until IS NULL",$effectiveUntil,$now,$agreementId));
        if($changed===false)throw new \RuntimeException('Remuneration agreement interval closure failed: '.$wpdb->last_error);
        return (int)$changed;
    }
    public function moveStatus(int $agreementId,string $fromStatus,string $toStatus,string $now):int{
        global $wpdb;$table=$this->declared('finance_remuneration_agreements');
        $changed=$wpdb->query($wpdb->prepare("UPDATE {$table} SET status=%s,active_slot=NULL,updated_at=%s WHERE id=%d AND status=%s",$toStatus,$now,$agreementId,$fromStatus));
        if($changed===false)throw new \RuntimeException('Remuneration agreement status move failed: '.$wpdb->last_error);
        return (int)$changed;
    }
    /** Locked Lesson snapshots for one Student+Teacher, used for the consumption admissibility guard. */
    public function lockedSnapshots(int $teacherId,int $studentId):array{
        return $this->many("SELECT DISTINCT s.snapshot_instant_utc,s.course_id FROM {$this->p}finance_lesson_snapshots s INNER JOIN {$this->p}lessons l ON l.id=s.lesson_id WHERE s.teacher_id=%d AND l.student_id=%d ORDER BY s.snapshot_instant_utc",$teacherId,$studentId);
    }
    public function command(string $digest):?object{return $this->one("SELECT * FROM {$this->p}finance_remuneration_agreement_commands WHERE command_key_digest=%s",$digest);}
    public function commandById(int $id):?object{return $this->one("SELECT * FROM {$this->p}finance_remuneration_agreement_commands WHERE id=%d",$id);}
    public function insertCommand(array $data):int{return $this->insert('finance_remuneration_agreement_commands',$data,'Remuneration agreement command persistence failed');}
}
