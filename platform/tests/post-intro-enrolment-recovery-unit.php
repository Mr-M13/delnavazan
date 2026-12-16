<?php
/**
 * Post-intro enrolment recovery, tested without WordPress or a database.
 *
 * The resume engine's durable decisions are pure: the step constants, the closed action
 * vocabulary, the refusal-code classifier, the safe operator detail, the per-action Student
 * and operator messages, and the historical-occurrence wall-clock projection. These fixtures
 * exercise exactly those decisions through the real classes, so a refactor that silences a
 * diagnosable code or changes which timezone renders a recovered occurrence fails here.
 */
namespace {
    require_once dirname(__DIR__) . '/src/Core/Application/PostIntroEnrolmentResumeService.php';
    require_once dirname(__DIR__) . '/src/Core/Application/ContinuationCapacityConflictException.php';
    require_once dirname(__DIR__) . '/src/Core/Application/PostIntroPreparationService.php';

    use Delnavazan\Platform\Core\Application\PostIntroEnrolmentResumeService;
    use Delnavazan\Platform\Core\Application\ContinuationCapacityConflictException;
    use Delnavazan\Platform\Core\Application\PostIntroPreparationService;

    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

    // 1. The six step constants keep their names: every attempt history row and audit event
    // depends on the step vocabulary staying stable.
    $steps = array(
        'STEP_INSPECT' => 'inspect',
        'STEP_PREPARATION' => 'preparation',
        'STEP_INVITATION' => 'invitation',
        'STEP_RESERVATION' => 'reservation',
        'STEP_CHECKOUT' => 'checkout',
        'STEP_ACTIVATION' => 'activation',
    );
    foreach ($steps as $constant => $value) {
        $assert(constant(PostIntroEnrolmentResumeService::class . '::' . $constant) === $value, 'The step constant ' . $constant . ' must keep its name');
    }

    $resumeReflection = new ReflectionClass(PostIntroEnrolmentResumeService::class);
    $resume = $resumeReflection->newInstanceWithoutConstructor();
    $invoke = static function (string $method, array $arguments = array()) use ($resumeReflection, $resume) {
        $reflection = $resumeReflection->getMethod($method);
        $reflection->setAccessible(true);
        return $reflection->invoke($resume, ...$arguments);
    };

    // 2. The controlled-code classifier only lets a snake_case machine code through; a human
    // sentence or an empty message becomes the stable generic code instead of leaking prose
    // into reason_code.
    $assert($invoke('controlledCode', array(new RuntimeException('post_intro_slot_unresolved'))) === 'post_intro_slot_unresolved', 'A machine code must pass through unchanged');
    $assert($invoke('controlledCode', array(new RuntimeException('teacher_unavailable'))) === 'teacher_unavailable', 'A known refusal code must pass through unchanged');
    $assert($invoke('controlledCode', array(new RuntimeException('Human sentence with spaces!'))) === 'post_intro_resume_failed', 'A human sentence must never reach the reason code column');
    $assert($invoke('controlledCode', array(new RuntimeException(''))) === 'post_intro_resume_failed', 'An empty message must become the generic code');
    $assert($invoke('controlledCode', array(new RuntimeException('has-hyphen'))) === 'post_intro_resume_failed', 'A non-snake token must become the generic code');

    // 3. The safe detail surfaces the structured conflict explanation when one exists and a
    // bounded, class-named message otherwise.
    $conflict = new ContinuationCapacityConflictException('teacher_slot_conflict', 'paid claim #12');
    $assert($invoke('safeDetail', array($conflict)) === 'paid claim #12', 'A structured conflict must keep its single-line detail');
    $assert($invoke('safeDetail', array(new RuntimeException('the slot is occupied'))) === 'the slot is occupied', 'A controlled message must stay intact');
    $assert($invoke('safeDetail', array(new RuntimeException(''))) === 'RuntimeException', 'An empty message must name the exception class instead of collapsing to nothing');

    // 4. Every recovery action owns a Student next step and an operator message; an unknown
    // action falls back instead of failing.
    $actions = array(
        'prepare_continuation', 'retry_preparation', 'repair_invitation', 'resend_invitation',
        'resolve_slot', 'reopen_payment_window', 'close_stale_checkout', 'resume_activation',
    );
    foreach ($actions as $action) {
        $step = $invoke('studentNextStep', array($action));
        $message = $invoke('actionMessage', array($action));
        $assert(is_string($step) && $step !== '', 'The action ' . $action . ' must explain the Student next step');
        $assert(is_string($message) && $message !== '', 'The action ' . $action . ' must explain itself to the operator');
        $assert($step !== $invoke('studentNextStep', array('unknown_action')), 'The action ' . $action . ' must not collapse into the fallback sentence');
        $assert($message !== $invoke('actionMessage', array('unknown_action')), 'The action ' . $action . ' must not collapse into the fallback message');
    }
    $assert($invoke('studentNextStep', array('unknown_action')) === 'The student can continue from their portal.', 'An unknown action must keep the safe Student fallback');
    $assert($invoke('actionMessage', array('unknown_action')) === 'The enrolment recovery completed.', 'An unknown action must keep the safe operator fallback');

    // 5. The historical-occurrence wall clock is projected into the recorded timezone; an
    // unprojectable timezone refuses with the named missing-evidence code.
    $preparationReflection = new ReflectionClass(PostIntroPreparationService::class);
    $preparation = $preparationReflection->newInstanceWithoutConstructor();
    $wallFacts = static function (string $startsAtUtc, string $endsAtUtc, string $timezone) use ($preparationReflection, $preparation): array {
        $method = $preparationReflection->getMethod('wallFactsFor');
        $method->setAccessible(true);
        return $method->invoke($preparation, $startsAtUtc, $endsAtUtc, $timezone);
    };
    $tehran = $wallFacts('2026-11-01 08:00:00', '2026-11-01 09:00:00', 'Asia/Tehran');
    $assert($tehran['starts_at_utc'] === '2026-11-01 08:00:00' && $tehran['ends_at_utc'] === '2026-11-01 09:00:00', 'The recovered UTC interval must stay authoritative');
    $assert($tehran['local_wall_date'] === '2026-11-01' && $tehran['local_wall_time'] === '11:30:00', 'Tehran must project the recovered instant to its own wall clock');
    $newYork = $wallFacts('2026-03-08 07:30:00', '2026-03-08 08:30:00', 'America/New_York');
    $assert($newYork['local_wall_date'] === '2026-03-08' && $newYork['local_wall_time'] === '03:30:00', 'A recovered instant inside a DST shift must project to the shifted wall clock');
    try {
        $wallFacts('2026-11-01 08:00:00', '2026-11-01 09:00:00', 'Not/A_Timezone');
        throw new RuntimeException('An unknown timezone must refuse the historical projection');
    } catch (ContinuationCapacityConflictException $exception) {
        $assert($exception->getMessage() === 'historical_occurrence_evidence_missing', 'The unprojectable timezone must name the missing-evidence refusal');
    }

    // 6. The weekly recurrence anchors on the next future occurrence of the recovered wall
    // clock, and rejects a wall time that does not exist on the target date (DST gap).
    $nextWeekly = static function (string $date, string $time, string $timezone) use ($preparationReflection, $preparation): array {
        $method = $preparationReflection->getMethod('nextWeeklyWallClock');
        $method->setAccessible(true);
        return $method->invoke($preparation, $date, $time, $timezone);
    };
    $anchor = new DateTimeImmutable('2027-06-07 10:00:00', new DateTimeZone('UTC'));
    $next = $nextWeekly($anchor->format('Y-m-d'), '10:00:00', 'UTC');
    $assert($next['date'] === $anchor->modify('+7 days')->format('Y-m-d') && $next['time'] === '10:00:00', 'The first regular slot must anchor on the next weekly occurrence');
    try {
        $nextWeekly('2027-03-07', '02:30:00', 'America/New_York');
        throw new RuntimeException('A wall time in a DST spring-forward gap must be rejected');
    } catch (RuntimeException $exception) {
        $assert($exception->getMessage() === 'continuation_slot_wall_clock_invalid', 'The DST gap must refuse with the wall-clock code instead of shifting the series');
    }

    echo "Post-intro enrolment recovery unit passed\n";
}
