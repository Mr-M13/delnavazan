<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/**
 * Durable, retryable evidence for an automated Finance snapshot capture that did not complete.
 *
 * A completion never waits on Finance and Finance never reverses a completion. The previous seam
 * returned a bare `finance_pending` and the caller swallowed it, so a capture that could not run —
 * for example because the acting identity held no Finance capability — left no operator-visible
 * record and no path back. This class writes exactly one converged `finance_exceptions` debt per
 * Lesson, and clears it when a later capture succeeds.
 *
 * The debt uses the existing blocking reason `snapshot_missing_for_lesson`: the observable condition
 * is that a completed Lesson still has no snapshot. The exact capture trigger and cause are carried
 * in the bounded safe detail, never an amount or personal data. Repeated failures converge on the
 * same row and increment its occurrence count; a successful capture resolves it and audits the
 * recovery. Clearing is idempotent and cannot double-count a snapshot.
 */
final class LessonFinanceCaptureRecoveryService {
    public const DEBT_REASON='snapshot_missing_for_lesson';

    /**
     * Ensure one open debt row exists for this Lesson and return its id.
     *
     * @param string $rawKey the deterministic capture key of the attempt, used only as the audit digest.
     */
    public function recordPending(int $lessonId,string $trigger,string $cause,int $actor,string $rawKey):int{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $teacherId=$this->teacherId($lessonId);
        if($teacherId<1)throw new \RuntimeException('finance_capture_debt_lesson_unavailable');
        $digest=FinanceSupport::key($rawKey===''?'lesson-finance-capture-debt:'.$lessonId.':'.$trigger:$rawKey);
        $occurredAt=FinanceSupport::now();
        try{
            FinanceSupport::begin();
            FinanceSupport::lockTeacherRoot($teacherId,$actor);
            // Known absence is proved under the same Teacher root every capture writer takes. The
            // locked Lesson's own Teacher must agree with the hint; a Lesson debt never falls back
            // to the shared policy root. A withdrawn introductory Lesson is not a new debt target,
            // and an existing snapshot is historical evidence that can never be recorded as missing.
            $wpdb->last_error='';
            $lesson=$wpdb->get_row($wpdb->prepare("SELECT id,teacher_id,lesson_type,record_model,status,archived_at FROM {$p}lessons WHERE id=%d FOR UPDATE",$lessonId));
            if($wpdb->last_error!==''||!is_object($lesson))throw new \RuntimeException('finance_capture_debt_lesson_unavailable');
            if((int)($lesson->teacher_id??0)!==$teacherId)throw new \RuntimeException('finance_capture_debt_teacher_mismatch');
            if((string)($lesson->lesson_type??'')==='introductory'&&((string)($lesson->status??'')==='cancelled'||(string)($lesson->status??'')==='archived'||$lesson->archived_at!==null)){
                FinanceSupport::commit();
                return 0;
            }
            $wpdb->last_error='';
            $snapshot=$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d LIMIT 1",$lessonId));
            if($wpdb->last_error!==''||$snapshot===false)throw new \RuntimeException('finance_capture_debt_snapshot_read_failed');
            if($snapshot!==null&&(string)$snapshot!==''){FinanceSupport::commit();return 0;}
            $id=FinanceSupport::exception(self::DEBT_REASON,
                'Lesson finance snapshot is pending after '.$trigger.' ('.$cause.')',
                array('teacher_id'=>$teacherId,'lesson_id'=>$lessonId),
                $actor,$occurredAt,'capture_reason='.$trigger.';cause='.$cause);
            FinanceSupport::audit('finance_exceptions',$id,'capture_pending',$actor,$digest,self::DEBT_REASON,$occurredAt,null);
            FinanceSupport::commit();
            return $id;
        }catch(\Throwable $error){
            FinanceSupport::rollback();
            throw $error;
        }
    }

    /**
     * Resolve the open capture debt of this Lesson after a successful capture.
     *
     * @return int|null the resolved exception id, or null when no debt was open.
     */
    public function recover(int $lessonId,int $teacherId,string $trigger,string $digest,int $actor):?int{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $fingerprint=FinanceIdempotency::fingerprint(self::DEBT_REASON,array(
            'teacher_id'=>$teacherId>0?$teacherId:null,'lesson_id'=>$lessonId,'statement_id'=>null,'snapshot_id'=>null,
        ));
        $occurredAt=FinanceSupport::now();
        try{
            FinanceSupport::begin();
            if($teacherId>0)FinanceSupport::lockTeacherRoot($teacherId,$actor);else FinanceSupport::lockPolicyRoot(false);
            $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_exceptions WHERE fingerprint=%s AND state='open' FOR UPDATE",$fingerprint));
            if(!$row){
                FinanceSupport::commit();
                return null;
            }
            $changed=$wpdb->update($p.'finance_exceptions',array(
                'state'=>'resolved','open_fingerprint'=>null,'resolved_at'=>$occurredAt,'resolved_by'=>$actor,
                'resolution_note'=>substr('Snapshot captured by '.$trigger,0,190),
                'updated_at'=>$occurredAt,'updated_by'=>$actor,
            ),array('id'=>(int)$row->id,'state'=>'open'));
            if($changed===false)throw new \RuntimeException('Finance exception recovery failed: '.$wpdb->last_error);
            if($changed===1)FinanceSupport::audit('finance_exceptions',(int)$row->id,'capture_recovered',$actor,$digest,null,$occurredAt,null);
            FinanceSupport::commit();
            return (int)$row->id;
        }catch(\Throwable $error){
            FinanceSupport::rollback();
            throw $error;
        }
    }

    /**
     * A retry token that changes only while a debt is open.
     *
     * A refused capture records a terminal refused command for its deterministic key; retrying the
     * exact same key would replay that refusal forever even after the underlying rate or policy was
     * fixed. While a debt is open, the next attempt uses this token in its key. Once a capture
     * succeeds the debt is resolved, the token disappears and the deterministic base key converges
     * forever on the one immutable snapshot.
     */
    public function pendingToken(int $lessonId):?string{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $row=$wpdb->get_row($wpdb->prepare("SELECT id,occurrence_count FROM {$p}finance_exceptions WHERE reason_code=%s AND lesson_id=%d AND state='open' ORDER BY id DESC LIMIT 1",self::DEBT_REASON,$lessonId));
        return $row?((int)$row->id).':'.(int)$row->occurrence_count:null;
    }

    private function teacherId(int $lessonId):int{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $wpdb->last_error='';
        $value=$wpdb->get_var($wpdb->prepare("SELECT teacher_id FROM {$p}lessons WHERE id=%d",$lessonId));
        if($wpdb->last_error!==''||$value===null||$value===false||preg_match('/^[0-9]+$/D',(string)$value)!==1)return 0;
        return (int)$value;
    }
}
