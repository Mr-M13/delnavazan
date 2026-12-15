<?php
namespace Delnavazan\Platform\Core\Application;

/** Digest-only identity for one direct (no-intro) canonical enrolment command. */
final class DirectEnrolmentIdempotency {
    public static function keyDigest(string $raw): string {
        $raw = trim($raw);
        if (strlen($raw) < 24 || strlen($raw) > 255 || !preg_match('/^[A-Za-z0-9._~-]+$/D', $raw)) {
            throw new \InvalidArgumentException('Valid Direct enrolment idempotency key required');
        }
        return hash_hmac('sha256', $raw, wp_salt('dzn_direct_enrolment'));
    }

    public static function payloadDigest(int $studentId, int $courseId, int $teacherId, string $directSource): string {
        return hash('sha256', wp_json_encode(array(
            'student_id' => $studentId,
            'course_id' => $courseId,
            'teacher_id' => $teacherId,
            'direct_source' => $directSource,
            'operation' => 'establish_direct_canonical_enrolment_v1',
        ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
