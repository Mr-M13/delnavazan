<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

/** Persistence boundary for the Phase 2A.2-U reconciliation runs, findings, exceptions and commands. */
final class FinanceReconciliationRepository extends FinanceRepository {
    public function __construct(){parent::__construct();}

    public function insertRun(array $data):int{return $this->insert('finance_reconciliation_runs',$data,'Reconciliation run persistence failed');}
    /** The run's stable public handle, assigned once after its insert (declared `reference_code`). */
    public function assignPublicHandle(int $runId):void{$this->assignReference('finance_reconciliation_runs',$runId,\Delnavazan\Platform\Core\Support\Identifier::reference('FINR',$runId));}
    public function runById(int $id,bool $lock=false):?object{return $this->one("SELECT * FROM {$this->p}finance_reconciliation_runs WHERE id=%d".($lock?' FOR UPDATE':''),$id);}
    public function batchRunById(int $id,bool $lock=false):?object{return $this->one("SELECT * FROM {$this->p}finance_statement_batch_runs WHERE id=%d".($lock?' FOR UPDATE':''),$id);}
    /** @return list<object> All completed statement batch runs, oldest first, for period provenance. */
    public function completedBatchRuns():array{return $this->many("SELECT * FROM {$this->p}finance_statement_batch_runs WHERE state='completed' ORDER BY id ASC");}
    public function runs(?int $teacherId=null,?string $startUtc=null,?string $endUtc=null):array{
        if($teacherId!==null)return $this->many("SELECT * FROM {$this->p}finance_reconciliation_runs WHERE teacher_id=%d ORDER BY id DESC",$teacherId);
        if($startUtc!==null&&$endUtc!==null)return $this->many("SELECT * FROM {$this->p}finance_reconciliation_runs WHERE period_start_utc<%s AND period_end_utc>%s ORDER BY id DESC",$endUtc,$startUtc);
        return $this->many("SELECT * FROM {$this->p}finance_reconciliation_runs ORDER BY id DESC");
    }
    public function insertFinding(array $data):int{return $this->insert('finance_reconciliation_findings',$data,'Reconciliation finding persistence failed');}
    public function findings(int $runId):array{
        return $this->many("SELECT * FROM {$this->p}finance_reconciliation_findings WHERE run_id=%d ORDER BY finding_sequence,id",$runId);
    }
    public function findingsForTeacher(int $teacherId):array{
        return $this->many("SELECT finding.* FROM {$this->p}finance_reconciliation_findings finding INNER JOIN {$this->p}finance_reconciliation_runs run ON run.id=finding.run_id WHERE finding.teacher_id=%d OR run.teacher_id=%d ORDER BY finding.id DESC LIMIT 200",$teacherId,$teacherId);
    }
    /**
     * §10.5 rule 9/§11.1: the blocking findings of one Teacher whose own run covers a period.
     *
     * A finding belongs to the period its run compared, so a run that compared another period never
     * blocks this one. Only a `completed` run is evidence; a failed run records its failure instead.
     * The severity filter is applied here so an informational finding can never reach the gate.
     */
    public function openBlockingFindings(int $teacherId,string $startUtc,string $endUtc):array{
        return $this->many("SELECT finding.id,finding.finding_code,finding.severity,finding.teacher_id,finding.lesson_id,finding.statement_id,finding.snapshot_id,finding.detected_at,run.id AS run_id,run.period_start_utc,run.period_end_utc FROM {$this->p}finance_reconciliation_findings finding INNER JOIN {$this->p}finance_reconciliation_runs run ON run.id=finding.run_id WHERE run.state='completed' AND finding.severity='blocking' AND COALESCE(finding.teacher_id,run.teacher_id)=%d AND run.period_start_utc<%s AND run.period_end_utc>%s ORDER BY finding.id",$teacherId,$endUtc,$startUtc);
    }
    /**
     * §11.1/§14.1: the latest resolution instant recorded at each finding location.
     *
     * Resolution is append-only history: the finding rows are never rewritten, so a location is closed
     * by the newest `resolved_at` an exception at that location records. A location with no row at all
     * is absent from the map and stays open, which is what keeps an unrecorded resolution from passing
     * the gate.
     *
     * @param array<int,string> $fingerprints
     * @return array<string,string> fingerprint => resolution instant
     */
    public function findingResolutions(array $fingerprints):array{
        $fingerprints=array_values(array_unique(array_filter($fingerprints,'is_string')));
        if($fingerprints===array())return array();
        $marks=implode(',',array_fill(0,count($fingerprints),'%s'));
        $rows=$this->many("SELECT fingerprint,MAX(resolved_at) AS resolved_at FROM {$this->p}finance_exceptions WHERE fingerprint IN ({$marks}) AND resolved_at IS NOT NULL GROUP BY fingerprint",...$fingerprints);
        $resolutions=array();
        foreach($rows as $row)$resolutions[(string)$row->fingerprint]=(string)$row->resolved_at;
        return $resolutions;
    }
    public function exceptionById(int $id,bool $lock=false):?object{
        return $this->one("SELECT * FROM {$this->p}finance_exceptions WHERE id=%d".($lock?' FOR UPDATE':''),$id);
    }
    /** Decisive existence read of one open exception for a reason + Lesson, used before recording fallbacks. */
    public function openExceptionForLesson(string $reasonCode,int $lessonId):?object{
        return $this->oneChecked("SELECT * FROM {$this->p}finance_exceptions WHERE state='open' AND reason_code=%s AND lesson_id=%d ORDER BY id DESC LIMIT 1",$reasonCode,$lessonId);
    }
    public function exceptions(?int $teacherId=null,bool $lock=false):array{
        if($teacherId===null)return $this->many("SELECT * FROM {$this->p}finance_exceptions ORDER BY id DESC LIMIT 200".($lock?' FOR UPDATE':''));
        return $this->many("SELECT * FROM {$this->p}finance_exceptions WHERE teacher_id=%d ORDER BY id DESC LIMIT 200".($lock?' FOR UPDATE':''),$teacherId);
    }
    /** §11.2/§14.1: the one declared transition `finance_exceptions` performs. */
    public function resolveException(int $id,int $actor,string $now,string $note):int{
        global $wpdb;$table=$this->declared('finance_exceptions');
        $changed=$wpdb->query($wpdb->prepare("UPDATE {$table} SET state='resolved',open_fingerprint=NULL,resolved_at=%s,resolved_by=%d,resolution_note=%s,updated_at=%s,updated_by=%d WHERE id=%d AND state='open'",$now,$actor,$note,$now,$actor,$id));
        if($changed===false)throw new \RuntimeException('Exception resolution failed: '.$wpdb->last_error);
        return (int)$changed;
    }
    public function command(string $digest):?object{return $this->one("SELECT * FROM {$this->p}finance_reconciliation_commands WHERE command_key_digest=%s",$digest);}
    public function commandById(int $id):?object{return $this->one("SELECT * FROM {$this->p}finance_reconciliation_commands WHERE id=%d",$id);}
    public function insertCommand(array $data):int{return $this->insert('finance_reconciliation_commands',$data,'Reconciliation command persistence failed');}
    /** §11.1 `snapshotDebt`: the captured-or-missing state of one Lesson set, keyed by lesson id. */
    public function snapshotByLesson(int $lessonId):?object{
        return $this->one("SELECT * FROM {$this->p}finance_lesson_snapshots WHERE lesson_id=%d",$lessonId);
    }
    public function statementLines(int $statementId):array{
        return $this->many("SELECT * FROM {$this->p}finance_statement_lines WHERE statement_id=%d ORDER BY line_sequence",$statementId);
    }
}
