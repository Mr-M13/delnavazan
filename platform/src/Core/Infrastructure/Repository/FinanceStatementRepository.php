<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

/** Persistence boundary for the Phase 2A.2-U teacher compensation statements. */
final class FinanceStatementRepository extends FinanceRepository {
    public function __construct(){parent::__construct();}

    /**
     * Issued (unpaid) statements with their Teacher, oldest period first.
     *
     * An issued statement is a recorded debt of the academy whether or not the Teacher is still
     * active: archiving a Teacher never cancels money the academy already owes. This read therefore
     * keeps every issued statement and returns the Teacher's status and archive instant so the
     * caller can mark an archived Teacher instead of silently dropping the row.
     * Read-only: the settlement itself stays in TeacherStatementPaymentService.
     *
     * @return list<object>
     */
    public function issuedWithTeacher(int $limit=40):array{
        $limit=max(1,min(200,$limit));
        return $this->many("SELECT statement.id statement_id,statement.teacher_id,statement.period_label,statement.period_start_utc,statement.period_end_utc,statement.period_timezone,statement.currency,statement.payable_amount_minor,statement.issued_at,teacher.display_name teacher_name,teacher.reference_code teacher_reference,teacher.phone teacher_phone,teacher.whatsapp_phone teacher_whatsapp,teacher.status teacher_status,teacher.archived_at teacher_archived_at FROM {$this->p}finance_statements statement INNER JOIN {$this->p}teachers teacher ON teacher.id=statement.teacher_id WHERE statement.state='issued' ORDER BY statement.period_end_utc ASC,teacher.display_name ASC,statement.id ASC LIMIT %d",$limit);
    }
    public function byId(int $id,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}finance_statements WHERE id=%d".($lock?' FOR UPDATE':''),$id);
    }
    public function statementsFor(int $teacherId,bool $lock=false):array{
        return $this->many("SELECT * FROM {$this->p}finance_statements WHERE teacher_id=%d ORDER BY period_start_utc,statement_version,id".($lock?' FOR UPDATE':''),$teacherId);
    }
    /** The live (`draft`/`issued`) statements of one Teacher. */
    public function liveStatements(int $teacherId,bool $lock=false):array{
        return $this->many("SELECT * FROM {$this->p}finance_statements WHERE teacher_id=%d AND state IN ('draft','issued','paid') ORDER BY period_start_utc".($lock?' FOR UPDATE':''),$teacherId);
    }
    /**
     * The one authoritative email-event read for a statement.
     *
     * The declared vocabulary decides what counts as an email fact; no caller may inline a literal type.
     * Returns the latest fact (queued, transport accepted or failed) so a reader never has to guess.
     */
    public function latestEmailEvent(int $statementId):?object{
        $types=FinanceRule::STATEMENT_EMAIL_EVENT_TYPES;
        return $this->one("SELECT event_type,occurred_at FROM {$this->p}finance_statement_events WHERE statement_id=%d AND event_type IN (".implode(',',array_fill(0,count($types),'%s')).") ORDER BY id DESC LIMIT 1",$statementId,...$types);
    }
    /** Whether any email fact (queued, transport accepted or failed) was recorded for this statement. */
    public function hasEmailEvent(int $statementId):bool{
        return $this->latestEmailEvent($statementId)!==null;
    }
    public function liveInPeriod(int $teacherId,string $startUtc,string $endUtc,int $excludeId=0,bool $lock=false):array{
        return $this->manyChecked("SELECT * FROM {$this->p}finance_statements WHERE teacher_id=%d AND state IN ('draft','issued','paid') AND id<>%d AND period_start_utc<%s AND period_end_utc>%s".($lock?' FOR UPDATE':''),$teacherId,$excludeId,$endUtc,$startUtc);
    }
    public function nextVersion(int $teacherId,string $startUtc,string $endUtc):int{
        return (int)$this->value("SELECT COALESCE(MAX(statement_version),0)+1 FROM {$this->p}finance_statements WHERE teacher_id=%d AND period_start_utc=%s AND period_end_utc=%s",$teacherId,$startUtc,$endUtc);
    }
    public function insertStatement(array $data):int{return $this->insert('finance_statements',$data,'Statement persistence failed');}
    /** Assign the stable public statement handle once, immediately after its first insert. */
    public function assignPublicHandle(int $statementId):void{
        $this->assignReference('finance_statements',$statementId,\Delnavazan\Platform\Core\Support\Identifier::reference('FINST',$statementId));
    }
    public function lines(int $statementId,bool $lock=false):array{
        return $this->many("SELECT * FROM {$this->p}finance_statement_lines WHERE statement_id=%d ORDER BY line_sequence,id".($lock?' FOR UPDATE':''),$statementId);
    }
    public function insertLine(array $data):int{return $this->insert('finance_statement_lines',$data,'Statement line persistence failed');}
    public function events(int $statementId,bool $lock=false):array{
        return $this->many("SELECT * FROM {$this->p}finance_statement_events WHERE statement_id=%d ORDER BY event_sequence,id".($lock?' FOR UPDATE':''),$statementId);
    }
    public function nextEventSequence(int $statementId):int{
        return (int)$this->value("SELECT COALESCE(MAX(event_sequence),0)+1 FROM {$this->p}finance_statement_events WHERE statement_id=%d",$statementId);
    }
    public function insertEvent(array $data):int{return $this->insert('finance_statement_events',$data,'Statement event persistence failed');}
    /** §10.5: the one conditional `draft → issued` transition, which stamps its issuance evidence once. */
    public function issue(int $statementId,int $actor,string $now):int{
        global $wpdb;$table=$this->declared('finance_statements');
        $changed=$wpdb->query($wpdb->prepare("UPDATE {$table} SET state='issued',issued_at=%s,issued_by=%d,updated_at=%s,updated_by=%d WHERE id=%d AND state='draft'",$now,$actor,$now,$actor,$statementId));
        if($changed===false)throw new \RuntimeException('Statement issuance failed: '.$wpdb->last_error);
        return (int)$changed;
    }
    /** §10.6: the one conditional `draft → withdrawn` transition. */
    public function withdraw(int $statementId,int $actor,string $now):int{
        global $wpdb;$table=$this->declared('finance_statements');
        $changed=$wpdb->query($wpdb->prepare("UPDATE {$table} SET state='withdrawn',updated_at=%s,updated_by=%d WHERE id=%d AND state='draft'",$now,$actor,$statementId));
        if($changed===false)throw new \RuntimeException('Statement withdrawal failed: '.$wpdb->last_error);
        return (int)$changed;
    }
    /** §10.6: the one conditional `issued → superseded` transition, naming its successor. */
    public function markPaid(int $statementId,int $actor,string $now):int{
        global $wpdb;$table=$this->declared('finance_statements');
        $changed=$wpdb->query($wpdb->prepare("UPDATE {$table} SET state='paid',updated_at=%s,updated_by=%d WHERE id=%d AND state='issued'",$now,$actor,$statementId));
        if($changed===false)throw new \RuntimeException('Statement payment persistence failed: '.$wpdb->last_error);
        return (int)$changed;
    }
    /** The append-only payment settlement event of one statement, if recorded. */
    public function paymentFor(int $statementId):?object{
        return $this->one("SELECT * FROM {$this->p}finance_statement_events WHERE statement_id=%d AND event_type='payment_recorded' ORDER BY event_sequence DESC,id DESC LIMIT 1",$statementId);
    }
    /** The append-only payment reversal event of one statement, if recorded. */
    public function reversalFor(int $statementId):?object{
        return $this->one("SELECT * FROM {$this->p}finance_statement_events WHERE statement_id=%d AND event_type='payment_reversed' ORDER BY event_sequence DESC,id DESC LIMIT 1",$statementId);
    }
    /** §10.6: the one conditional `paid → reversed` transition, which never rewrites its payment event. */
    public function reversePayment(int $statementId,int $actor,string $now):int{
        global $wpdb;$table=$this->declared('finance_statements');
        $changed=$wpdb->query($wpdb->prepare("UPDATE {$table} SET state='reversed',updated_at=%s,updated_by=%d WHERE id=%d AND state='paid'",$now,$actor,$statementId));
        if($changed===false)throw new \RuntimeException('Statement reversal persistence failed: '.$wpdb->last_error);
        return (int)$changed;
    }
    /** Statements in an authoritative state that already state this Lesson, for correction guards. */
    public function statementsForLesson(int $lessonId):array{
        return $this->manyChecked("SELECT DISTINCT statement.* FROM {$this->p}finance_statements statement INNER JOIN {$this->p}finance_statement_lines line ON line.statement_id=statement.id WHERE line.lesson_id=%d AND statement.state IN ('issued','paid') ORDER BY statement.id",$lessonId);
    }
    /** Superseded and reversed statements are historical evidence, not live payability blockers. */
    public function supersede(int $statementId,int $successorId,int $actor,string $now):int{
        global $wpdb;$table=$this->declared('finance_statements');
        $changed=$wpdb->query($wpdb->prepare("UPDATE {$table} SET state='superseded',superseded_at=%s,superseded_by_statement_id=%d,updated_at=%s,updated_by=%d WHERE id=%d AND state='issued'",$now,$successorId,$now,$actor,$statementId));
        if($changed===false)throw new \RuntimeException('Statement supersession failed: '.$wpdb->last_error);
        return (int)$changed;
    }
    public function command(string $digest):?object{return $this->one("SELECT * FROM {$this->p}finance_statement_commands WHERE command_key_digest=%s",$digest);}
    public function commandById(int $id):?object{return $this->one("SELECT * FROM {$this->p}finance_statement_commands WHERE id=%d",$id);}
    public function insertCommand(array $data):int{return $this->insert('finance_statement_commands',$data,'Statement command persistence failed');}
    /** Candidate Lessons of one Teacher with their recorded anchors; the period filter is applied in PHP. */
    public function candidateLessons(int $teacherId):array{
        return $this->manyChecked("SELECT lesson.id AS lesson_id,lesson.lesson_type,lesson.record_model,lesson.lifecycle_state,lesson.status AS legacy_status,lesson.archived_at,lesson.enrolment_id,lesson.term_id,lesson.course_id,lesson.teacher_assignment_id,outcome.occurrence_starts_at_utc AS outcome_starts,canonical_schedule.starts_at_utc AS canonical_starts,legacy_schedule.starts_at_utc AS legacy_starts FROM {$this->p}lessons lesson LEFT JOIN {$this->p}canonical_lesson_delivery_outcomes outcome ON outcome.lesson_id=lesson.id AND outcome.applicable_slot=1 LEFT JOIN {$this->p}canonical_lesson_schedule_versions canonical_schedule ON canonical_schedule.lesson_id=lesson.id AND canonical_schedule.applicable_slot=1 LEFT JOIN {$this->p}lesson_schedule_versions legacy_schedule ON legacy_schedule.lesson_id=lesson.id AND legacy_schedule.id=lesson.current_schedule_version_id AND legacy_schedule.superseded_at IS NULL WHERE lesson.teacher_id=%d AND lesson.activity_type<>'test' AND NOT EXISTS (SELECT 1 FROM {$this->p}commercial_term_funding_plans plan WHERE plan.term_id=lesson.term_id AND EXISTS (SELECT 1 FROM {$this->p}commercial_obligation_settlements settlement INNER JOIN {$this->p}commercial_offer_obligations obligation ON obligation.id=settlement.obligation_id WHERE obligation.offer_id=plan.offer_id AND settlement.provider_mode NOT IN ('live','manual','platform')))",$teacherId);
    }
    /**
     * Teachers with at least one candidate Lesson anchored inside the period.
     *
     * The batch generator uses this only to find the candidate set; it re-reads the authoritative
     * per-Teacher period set before drafting, so an archived-only Teacher is skipped rather than
     * treated as having worked.
     *
     * @return list<object>
     */
    public function teachersWithWork(string $startUtc, string $endUtc): array {
        return $this->manyChecked(
            "SELECT lesson.teacher_id,COUNT(*) lesson_count,
                    COALESCE(teacher.display_name,'') teacher_name,
                    COALESCE(teacher.reference_code,'') teacher_reference,
                    COALESCE(teacher.email,'') teacher_email,
                    COALESCE(teacher.locale,'') teacher_locale
             FROM {$this->p}lessons lesson
             LEFT JOIN {$this->p}canonical_lesson_delivery_outcomes outcome ON outcome.lesson_id=lesson.id AND outcome.applicable_slot=1
             LEFT JOIN {$this->p}canonical_lesson_schedule_versions canonical_schedule ON canonical_schedule.lesson_id=lesson.id AND canonical_schedule.applicable_slot=1
             LEFT JOIN {$this->p}lesson_schedule_versions legacy_schedule ON legacy_schedule.lesson_id=lesson.id AND legacy_schedule.id=lesson.current_schedule_version_id AND legacy_schedule.superseded_at IS NULL
             INNER JOIN {$this->p}teachers teacher ON teacher.id=lesson.teacher_id
             WHERE COALESCE(outcome.occurrence_starts_at_utc,canonical_schedule.starts_at_utc,legacy_schedule.starts_at_utc)>=%s
               AND COALESCE(outcome.occurrence_starts_at_utc,canonical_schedule.starts_at_utc,legacy_schedule.starts_at_utc)<%s
               AND lesson.activity_type<>'test'
               AND NOT EXISTS (SELECT 1 FROM {$this->p}commercial_term_funding_plans plan WHERE plan.term_id=lesson.term_id AND EXISTS (SELECT 1 FROM {$this->p}commercial_obligation_settlements settlement INNER JOIN {$this->p}commercial_offer_obligations obligation ON obligation.id=settlement.obligation_id WHERE obligation.offer_id=plan.offer_id AND settlement.provider_mode NOT IN ('live','manual','platform')))
               AND teacher.archived_at IS NULL
             GROUP BY lesson.teacher_id,teacher.display_name,teacher.reference_code,teacher.email,teacher.locale
             ORDER BY teacher.display_name,lesson.teacher_id",
            $startUtc,
            $endUtc
        );
    }

    /** Decisive count of open blocking Finance exceptions: read failure is never mistaken for zero. */
    public function openBlockingExceptionCount(): int {
        $value=$this->valueChecked("SELECT COUNT(*) FROM {$this->p}finance_exceptions WHERE state='open' AND severity='blocking'");
        if(!is_numeric($value)||preg_match('/^[0-9]+$/D',(string)$value)!==1)throw new \RuntimeException('upstream_aggregate_invalid');
        return (int)$value;
    }

    /** §10.5 rule 9: the open blocking exceptions of one Teacher within the period's scope. */
    public function blockingExceptions(int $teacherId,string $startUtc,string $endUtc):array{
        return $this->many("SELECT * FROM {$this->p}finance_exceptions WHERE state='open' AND severity='blocking' AND teacher_id=%d AND (statement_id IS NULL OR statement_id IN (SELECT id FROM {$this->p}finance_statements WHERE teacher_id=%d AND period_start_utc<%s AND period_end_utc>%s))",$teacherId,$teacherId,$endUtc,$startUtc);
    }
    /** §10.5 rule 11: live statements of one Teacher that already state any of these Lessons. */
    public function statedElsewhere(int $teacherId,array $lessonIds,int $excludeStatementId):array{
        $lessonIds=array_values(array_filter(array_map('intval',$lessonIds),static fn($id)=>$id>0));
        if($lessonIds===array())return array();
        $marks=implode(',',$lessonIds);
        return $this->many("SELECT DISTINCT line.lesson_id FROM {$this->p}finance_statement_lines line INNER JOIN {$this->p}finance_statements statement ON statement.id=line.statement_id WHERE statement.teacher_id=%d AND statement.state IN ('draft','issued','paid') AND statement.id<>%d AND line.lesson_id IN ({$marks})",$teacherId,$excludeStatementId);
    }
}
