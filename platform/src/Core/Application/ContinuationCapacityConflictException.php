<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * A capacity or availability conflict whose bare code doubles as the machine-readable refusal
 * token (`teacher_slot_conflict` / `teacher_unavailable`), while `detail()` carries a single-line,
 * human-readable explanation of exactly what occupies — or fails to cover — the weekly slot.
 *
 * The class extends \InvalidArgumentException so every existing `catch (\InvalidArgumentException
 * $e)` site that compares `$e->getMessage() === 'teacher_slot_conflict'` keeps working unchanged;
 * the structured operator explanation is purely additive.
 */
final class ContinuationCapacityConflictException extends \InvalidArgumentException {
    /** Kept well under the `post_intro_preparations.exception_detail` varchar(500) bound. */
    private const MAX_DETAIL = 480;

    private string $detail;

    public function __construct(string $code, string $detail) {
        parent::__construct($code);
        $this->detail = mb_substr($detail, 0, self::MAX_DETAIL);
    }

    /** Human-readable, single-line explanation for the operator (no newlines). */
    public function detail(): string {
        return $this->detail;
    }
}
