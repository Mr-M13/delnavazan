<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Guards the one Course a post-introductory continuation may commit.
 *
 * The introductory lesson belongs to an introductory Course, while the continuation is prepared,
 * sold and activated against the resolved standard Course. A proposal, arrangement or enrolment
 * captured for a different Course must never be reused: committing it would accept money for one
 * Course and then fail to bind the Term, leaving the Student paid but unscheduled.
 *
 * This is a pure, fail-closed decision helper so the preparation, both continuation entry points
 * and activation apply exactly the same rule.
 */
final class PostIntroCourseContinuity {
    public const CONFLICT = 'continuation_course_conflict';

    /**
     * @param array<string,int|string|null> $courses label => Course already committed on that record
     */
    public static function assertAligned(int $standardCourseId, array $courses): void {
        if ($standardCourseId < 1) throw new \RuntimeException(self::CONFLICT);
        foreach ($courses as $courseId) {
            // A record that does not exist yet has no Course to conflict with; the guard judges
            // only Courses that are already committed.
            if ($courseId === null || (int) $courseId < 1) continue;
            if ((int) $courseId !== $standardCourseId) throw new \RuntimeException(self::CONFLICT);
        }
    }
}
