<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/**
 * §7.1/§7.4 interval admissibility: one pure, strict half-open proof for every Teacher-rate edge.
 *
 * A recorded rate occupies `[effective_from, effective_until)` and `NULL` is open-ended. Two
 * intervals only conflict when they share an instant, so a candidate that begins exactly at a
 * neighbour's end — or ends exactly at its start — composes with it instead of being refused, while a
 * candidate that reaches one second inside a neighbour is a genuine overlap and is refused.
 *
 * The rule answers the three questions the rate registry asks, without touching storage:
 * `overlaps()` for a closure/withdrawal bound, `conflicts()` for a recording whose start truncates the
 * scope's live row, and `rewritesLockedInstant()` for the §7.4 consumption guard. The proof is pure so
 * the edges are executable in a source contract without WordPress or a database.
 */
final class TeacherRateIntervalRule {
    /** The declared open-ended sentinel; identical to the resolver's containment bound. */
    public const OPEN_END='9999-12-31 23:59:59';

    /** The stored interval's exclusive end, read as the declared sentinel when it is still open. */
    public static function endOf(object $rate):string{
        return $rate->effective_until===null?self::OPEN_END:(string)$rate->effective_until;
    }

    /**
     * Strict half-open intersection of `[start,end)` with one stored interval: they share an instant
     * only when both `start < stored end` and `stored start < end` hold. `null` means open-ended.
     */
    public static function overlaps(string $start,?string $end,object $stored):bool{
        return $start<self::endOf($stored)&&(string)$stored->effective_from<($end??self::OPEN_END);
    }

    /**
     * The scope's single live row when the recording command takes its slot: it is open-ended and the
     * command closes it at `start` inside the same transaction, so it is judged as if already
     * truncated to `[stored start, start)`. A live row that already ended before `start` — an explicit
     * closure that left a gap — is not truncated at all, and must not be closed a second time.
     */
    public static function yieldsSlotAt(object $stored,string $start):bool{
        return (int)($stored->active_slot??0)===1&&$stored->effective_until===null&&$start>(string)$stored->effective_from;
    }

    /** Would a candidate `[start,end)` conflict with one stored interval, once that truncation is allowed for? */
    public static function conflicts(string $start,?string $end,object $stored):bool{
        return !self::yieldsSlotAt($stored,$start)&&self::overlaps($start,$end,$stored);
    }

    /**
     * §7.4 consumption guard: does an interval beginning at `start` rewrite authority a committed
     * snapshot already locked?
     *
     * A snapshot locks the interval that resolved at its own instant, not the Teacher's whole history.
     * The candidate therefore rewrites a locked instant only when it actually covers that instant
     * (`instant >= start`, the candidate being open-ended) **and** it outranks what won there: a course
     * scope outranks the teacher scope, so a new course rate rewrites a teacher-wide lock and a new
     * teacher rate never rewrites a course lock. A snapshot whose recorded rate was explicitly
     * corrected locks the corrected scope. A backdated interval that intersects none of those locked
     * instants is admissible and is audited like any other record.
     */
    public static function rewritesLockedInstant(array $locked,string $scopeKind,int $courseScopeId,string $start):bool{
        foreach($locked as $snapshot){
            if((string)$snapshot->snapshot_instant_utc<$start)continue;
            $recorded=(string)$snapshot->scope_kind;
            if($scopeKind==='teacher_course'){
                if($recorded==='teacher_course'&&(int)$snapshot->course_scope_id!==$courseScopeId)continue;
                return true;
            }
            if($recorded==='teacher')return true;
        }
        return false;
    }
}
