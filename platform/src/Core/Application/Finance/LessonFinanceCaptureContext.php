<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/**
 * Explicit system-context proof for an automated per-Lesson Finance snapshot capture.
 *
 * A completion that the canonical lifecycle already accepted must be able to capture its immutable
 * Finance snapshot without the acting Teacher or automation principal ever holding a Finance
 * capability. This class is the one narrow, auditable seam that proves that context from durable
 * canonical facts rather than from a caller-supplied "system" flag:
 *
 *  - the Lesson is a canonical Term Lesson in the `completed` lifecycle state and is not archived,
 *    with its latest lifecycle completion event carrying a completion reason acceptable for the
 *    requested trigger; or, only for the explicit `legacy_intro_completion` seam, it is a durable
 *    `legacy_phase1` completed introductory Lesson with no Term and a current unsuperseded legacy
 *    schedule version;
 *  - the proof is bound to exactly one Lesson and therefore to exactly one Teacher.
 *
 * The proof grants no user capability and creates no second completion authority. A caller that
 * does not hold `dzn_manage_finance_statements` can only reach capture through this proof, and only
 * for a completion the lifecycle already recorded.
 */
final class LessonFinanceCaptureContext {
    /**
     * The completion seams that may capture under an automated identity, mapped to the exact
     * canonical lifecycle reason each seam records when it completes the Lesson itself.
     * `operator_backfill` accepts either recorded completion reason because it is an explicit human
     * Finance retry, never an unattended trigger. A late seam also accepts a completion the interim
     * automation already presumed; see {@see self::LATE_COMPLETION_TRIGGERS}.
     */
    public const TRIGGERS=array(
        'teacher_confirmation'=>'canonical_lesson_completed',
        'attendance_settlement'=>'canonical_lesson_completed',
        'presumed_completion'=>'canonical_lesson_presumed_completed',
        'administrator_completion'=>'canonical_lesson_completed',
        'operator_completion'=>'canonical_lesson_completed',
        'legacy_intro_completion'=>'legacy_intro_completed',
        'operator_backfill'=>null,
    );

    /**
     * Seams that can act on a Lesson the interim presumed-completion automation already moved to
     * `completed`: Teacher confirmation and attendance settlement still record their delivered
     * outcome, and an administrator can still finalise the Lesson. Their capture must accept the
     * presumed completion as canonical evidence instead of recording a false capture debt.
     */
    private const LATE_COMPLETION_TRIGGERS=array('teacher_confirmation','attendance_settlement','administrator_completion','operator_completion');

    private const COMPLETION_REASONS=array('canonical_lesson_completed','canonical_lesson_presumed_completed');

    private function __construct(
        public readonly int $lessonId,
        public readonly string $trigger,
        public readonly string $completionReason,
        public readonly int $teacherId
    ){}

    /**
     * Build the proof from durable canonical completion evidence, or refuse.
     *
     * @throws FinanceRefusalException when the Lesson is not a completed canonical Lesson or its
     *         recorded completion reason is not acceptable for the requested trigger.
     */
    public static function forCompletedLesson(int $lessonId,string $trigger):self{
        if($lessonId<1)throw new FinanceRefusalException('finance_parent_not_live','A canonical Lesson is required');
        if(!array_key_exists($trigger,self::TRIGGERS))throw new \InvalidArgumentException('finance_vocabulary_member_not_allowed');
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $lesson=$wpdb->get_row($wpdb->prepare("SELECT id,record_model,lesson_type,term_id,lifecycle_state,status,archived_at,completed_at,teacher_id FROM {$p}lessons WHERE id=%d",$lessonId));
        if($lesson&&$trigger==='legacy_intro_completion'){
            if((string)($lesson->record_model??'')!=='legacy_phase1'||(string)($lesson->lesson_type??'')!=='introductory'||$lesson->term_id!==null||(string)($lesson->status??'')!=='completed'||$lesson->archived_at!==null||$lesson->completed_at===null)throw new FinanceRefusalException('snapshot_lesson_not_finalised','Only a completed legacy introductory Lesson may be captured by this seam',array('lesson_id'=>$lessonId));
            $scheduleId=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}lesson_schedule_versions WHERE lesson_id=%d AND id=(SELECT current_schedule_version_id FROM {$p}lessons WHERE id=%d) AND superseded_at IS NULL LIMIT 1",$lessonId,$lessonId));
            if($scheduleId<1)throw new FinanceRefusalException('occurrence_anchor_missing','The legacy introductory Lesson has no current occurrence',array('lesson_id'=>$lessonId));
            return new self($lessonId,$trigger,'legacy_intro_completed',(int)$lesson->teacher_id);
        }
        if(!$lesson||(string)($lesson->record_model??'')!=='canonical_term_lesson_v1')throw new FinanceRefusalException('finance_parent_not_live','The canonical Lesson does not exist',array('lesson_id'=>$lessonId));
        if((string)($lesson->lifecycle_state??'')!=='completed'||$lesson->archived_at!==null)throw new FinanceRefusalException('snapshot_lesson_not_finalised','Only a completed canonical Lesson may be captured by the automated seam',array('lesson_id'=>$lessonId));
        $reason=(string)$wpdb->get_var($wpdb->prepare("SELECT reason_code FROM {$p}canonical_lesson_lifecycle_events WHERE lesson_id=%d AND to_state='completed' ORDER BY event_sequence DESC,id DESC LIMIT 1",$lessonId));
        if(!self::acceptsCompletionReason($trigger,$reason))throw new FinanceRefusalException('snapshot_lesson_not_finalised','The Lesson completion evidence does not match the requested capture reason',array('lesson_id'=>$lessonId));
        return new self($lessonId,$trigger,$reason,(int)$lesson->teacher_id);
    }

    /**
     * Whether a recorded completion reason is acceptable proof for the requested capture seam.
     *
     * A late seam can act after the interim presumed-completion automation already moved the Lesson
     * to `completed`. Such a seam records its own delivered outcome but does not append a second
     * lifecycle completion, so the latest lifecycle reason stays the presumed one. That is valid
     * canonical completion evidence, and refusing it would create a false Finance capture debt.
     */
    public static function acceptsCompletionReason(string $trigger,string $reason):bool{
        if(!array_key_exists($trigger,self::TRIGGERS))return false;
        $expected=self::TRIGGERS[$trigger];
        $allowed=($expected===null||in_array($trigger,self::LATE_COMPLETION_TRIGGERS,true))?self::COMPLETION_REASONS:array($expected);
        return in_array($reason,$allowed,true);
    }

    /** A proof is bound to exactly one Lesson; a substituted Lesson is refused. */
    public function assertFor(int $lessonId):void{
        if($this->lessonId!==$lessonId)throw new FinanceRefusalException('finance_vocabulary_member_not_allowed','A completion capture proof is bound to exactly one Lesson',array('lesson_id'=>$lessonId));
    }

    /** The bounded audit detail recorded with the snapshot: which completion reason it serves. */
    public function auditDetail():string{
        return substr('capture_reason='.$this->trigger.';completion_reason='.$this->completionReason,0,190);
    }
}
