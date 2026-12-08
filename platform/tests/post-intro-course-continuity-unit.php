<?php
/** Pure unit coverage for the post-introductory Course continuity guard. */
namespace {
    require_once dirname(__DIR__) . '/src/Core/Application/PostIntroCourseContinuity.php';

    use Delnavazan\Platform\Core\Application\PostIntroCourseContinuity;

    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
    $refused = static function (callable $fn): bool {
        try {
            $fn();
            return false;
        } catch (RuntimeException $error) {
            return $error->getMessage() === PostIntroCourseContinuity::CONFLICT;
        }
    };

    // Every committed record names the resolved standard Course: the continuation may proceed.
    PostIntroCourseContinuity::assertAligned(32, array(
        'proposal_version' => 32,
        'arrangement' => 32,
        'enrolment' => 32,
        'offer' => 32,
    ));
    $assert(true, 'aligned Courses must pass');

    // A record that does not exist yet is not a conflict; the guard judges committed Courses only.
    PostIntroCourseContinuity::assertAligned(32, array('arrangement' => 0, 'enrolment' => null, 'offer' => ''));
    $assert(true, 'not-yet-created records must pass');

    // The exact ENR11 defect: a standard Course 32 continuation reused an introductory Course 31
    // proposal/arrangement, so the offer could be paid while its Term could never be funded.
    $assert($refused(fn() => PostIntroCourseContinuity::assertAligned(32, array('proposal_version' => 31))), 'a proposal for another Course must be refused');
    $assert($refused(fn() => PostIntroCourseContinuity::assertAligned(32, array('arrangement' => 31))), 'an arrangement for another Course must be refused');
    $assert($refused(fn() => PostIntroCourseContinuity::assertAligned(32, array('enrolment' => 31))), 'an enrolment for another Course must be refused');
    $assert($refused(fn() => PostIntroCourseContinuity::assertAligned(32, array('offer' => 31))), 'an offer for another Course must be refused');

    // One mismatched committed record refuses the whole commitment.
    $assert($refused(fn() => PostIntroCourseContinuity::assertAligned(32, array('arrangement' => 32, 'enrolment' => 31))), 'one mismatched record must refuse the commitment');

    // A preparation with no resolved standard Course cannot prove continuity.
    $assert($refused(fn() => PostIntroCourseContinuity::assertAligned(0, array('arrangement' => 32))), 'an unresolved standard Course must fail closed');

    $assert(PostIntroCourseContinuity::CONFLICT === 'continuation_course_conflict', 'the refusal code is an operator-facing contract');
}
