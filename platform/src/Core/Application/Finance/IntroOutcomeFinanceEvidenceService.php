<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/**
 * Narrow Finance guard for withdrawing an introductory Lesson whose outcome is being corrected.
 *
 * Automatic completion may already have captured an immutable snapshot, payability derivation or
 * durable capture debt. Those uncompensated capture facts must not block a legitimate correction,
 * but a statement line, payability override, snapshot correction or monetary commitment remains a
 * genuine Finance boundary. The guard runs inside the correction transaction under the Teacher's
 * Finance root (acquired by the caller before its Lesson row lock): it verifies the evidence is
 * uncompensated, resolves any exact-Lesson capture/policy/rate refusal evidence with an audit event,
 * and records an audit event on the immutable snapshot. Every decisive read fails closed; a failed
 * lookup never proves the absence of a commitment and rolls the correction back. Finance history is
 * never deleted or rewritten except the open capture-evidence resolution declared here.
 */
final class IntroOutcomeFinanceEvidenceService {
    /** Refusal/debt reasons that are uncompensated capture evidence for one Lesson, never a commitment. */
    private const CAPTURE_EVIDENCE_REASONS=array(
        'snapshot_missing_for_lesson',
        'rate_missing_for_lesson',
        'ambiguous_teacher_rate',
        'teacher_rate_timeline_gap',
        'teacher_rate_timeline_overlap',
        'teacher_rate_state_not_resolvable',
        'rate_scope_violation',
        'finance_policy_unset',
        'finance_policy_value_type_invalid',
        'finance_policy_timeline_overlap',
        'finance_policy_key_not_allowed',
        'finance_policy_version_conflict',
        'finance_policy_effective_from_missing',
        'policy_effective_from_precedes_recorded_consumption',
        'finance_lesson_kind_not_allowed',
        'snapshot_lesson_not_finalised',
        'occurrence_anchor_missing',
        'command_replay_conflict',
    );
    private const LESSON_REFERENCE_TABLES=array(
        'finance_lesson_snapshots',
        'finance_snapshot_corrections',
        'finance_snapshot_commands',
        'finance_payability_evaluations',
        'finance_payability_overrides',
        'finance_payability_commands',
        'finance_statement_lines',
        'finance_reconciliation_findings',
        'finance_golden_hour_details',
        'finance_exceptions',
    );

    /** @return list<string> Finance tables that legitimately carry a Lesson reference. */
    public static function financeLessonReferenceTables(): array {
        return self::LESSON_REFERENCE_TABLES;
    }

    /**
     * @return array{snapshot_id:?int,closed_exception_ids:list<int>,evaluation_count:int,golden_count:int}
     * @throws \InvalidArgumentException `intro_correction_outside_scope` when genuine Finance commitments exist
     * @throws \RuntimeException `intro_correction_finance_evidence_failed` when a decisive read/update fails
     */
    public function assertUncompensatedAndAuditUnderTeacherRoot(int $lessonId,int $teacherId,int $actor,string $rawKey,string $now): array {
        if($lessonId<1||$teacherId<1)throw new \InvalidArgumentException('intro_correction_outside_scope');
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $outside=static function(): void { throw new \InvalidArgumentException('intro_correction_outside_scope'); };
        $failed=static function(): void { throw new \RuntimeException('intro_correction_finance_evidence_failed'); };
        $count=static function(string $table) use ($wpdb,$p,$lessonId,$failed): int {
            $wpdb->last_error='';
            $value=$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}{$table} WHERE lesson_id=%d",$lessonId));
            if($wpdb->last_error!==''||$value===null||$value===false||preg_match('/^[0-9]+$/D',(string)$value)!==1)$failed();
            return (int)$value;
        };
        $rows=static function(string $sql) use ($wpdb,$lessonId,$failed): array {
            $wpdb->last_error='';
            $result=$wpdb->get_results($wpdb->prepare($sql,$lessonId));
            if($wpdb->last_error!==''||!is_array($result))$failed();
            return $result;
        };
        $row=static function(string $sql) use ($wpdb,$lessonId,$failed): ?object {
            $wpdb->last_error='';
            $result=$wpdb->get_row($wpdb->prepare($sql,$lessonId));
            if($wpdb->last_error!==''||($result!==null&&!is_object($result)))$failed();
            return $result;
        };
        if($count('finance_statement_lines')>0)$outside();
        if($count('finance_payability_overrides')>0)$outside();
        if($count('finance_snapshot_corrections')>0)$outside();
        $snapshot=$row("SELECT id,teacher_id FROM {$p}finance_lesson_snapshots WHERE lesson_id=%d FOR UPDATE");
        if($snapshot!==null&&(int)($snapshot->teacher_id??0)!==$teacherId)$outside();
        $evaluations=$rows("SELECT id,disposition,override_id FROM {$p}finance_payability_evaluations WHERE lesson_id=%d FOR UPDATE");
        if($snapshot===null&&count($evaluations)>0)$outside();
        foreach($evaluations as $evaluation){
            if($evaluation->override_id!==null||(string)$evaluation->disposition!=='non_payable')$outside();
        }
        $golden=$rows("SELECT id,snapshot_correction_id,total_bonus_minor FROM {$p}finance_golden_hour_details WHERE lesson_id=%d FOR UPDATE");
        foreach($golden as $detail){
            if((int)($detail->snapshot_correction_id??0)!==0||(int)($detail->total_bonus_minor??0)!==0)$outside();
        }
        $exceptions=$rows("SELECT id,state,reason_code,teacher_id,statement_id,snapshot_id FROM {$p}finance_exceptions WHERE lesson_id=%d FOR UPDATE");
        foreach($exceptions as $exception){
            if(!in_array((string)$exception->reason_code,self::CAPTURE_EVIDENCE_REASONS,true))$outside();
            if($exception->teacher_id!==null&&(int)$exception->teacher_id!==$teacherId)$outside();
            if($exception->statement_id!==null||$exception->snapshot_id!==null)$outside();
        }
        $digest=FinanceSupport::key($rawKey);
        $closed=array();
        foreach($exceptions as $exception){
            if((string)$exception->state!=='open')continue;
            $wpdb->last_error='';
            $changed=$wpdb->query($wpdb->prepare(
                "UPDATE {$p}finance_exceptions SET state='resolved',open_fingerprint=NULL,resolved_at=%s,resolved_by=%d,resolution_note=%s,updated_at=%s,updated_by=%d WHERE id=%d AND state='open'",
                $now,$actor,'Intro outcome correction: withdrawn Lesson #'.$lessonId,$now,$actor,(int)$exception->id
            ));
            if($changed!==1||$wpdb->last_error!=='')$failed();
            FinanceSupport::audit('finance_exceptions',(int)$exception->id,'intro_outcome_correction',$actor,$digest,null,$now,'lesson='.$lessonId);
            $closed[]=(int)$exception->id;
        }
        if($snapshot!==null)FinanceSupport::audit('finance_lesson_snapshots',(int)$snapshot->id,'intro_outcome_correction',$actor,$digest,null,$now,'lesson='.$lessonId);
        return array(
            'snapshot_id'=>$snapshot===null?null:(int)$snapshot->id,
            'closed_exception_ids'=>$closed,
            'evaluation_count'=>count($evaluations),
            'golden_count'=>count($golden),
        );
    }
}
