<?php
declare(strict_types=1);

namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;

/**
 * Correct an accepted post-introductory lineage that was committed to the
 * introductory Course instead of the resolved standard Course.
 *
 * This is an operator repair, not a normal domain command: it only runs before
 * any Term, lesson or offer exists, it updates the operative arrangement and
 * enrolment in one transaction, and it records one audit event. The proposal
 * version is left untouched as historical issuance evidence; the arrangement
 * is the operative accepted commitment.
 */
final class AdministratorCourseRepairService
{
    private const CAPABILITIES = array(
        'dzn_manage_post_intro_automation',
        'dzn_finalize_service_arrangements',
        'dzn_convert_service_arrangements_to_enrolments',
    );

    private PostIntroRepository $repository;

    public function __construct(?PostIntroRepository $repository = null)
    {
        $this->repository = $repository ?? new PostIntroRepository();
    }

    /**
     * @return array{preparation_uid:string,arrangement_id:int,enrolment_id:int,course_id:int,changed:bool}
     */
    public function repair(string $preparationUid, int $administratorId, string $note, string $idempotencyKey): array
    {
        foreach (self::CAPABILITIES as $capability) {
            if (!current_user_can($capability)) {
                throw new \RuntimeException('course_repair_forbidden');
            }
        }
        if ($administratorId < 1 || $administratorId !== get_current_user_id()) {
            throw new \RuntimeException('course_repair_actor_required');
        }
        $note = trim($note);
        $noteLength = function_exists('mb_strlen') ? mb_strlen($note) : strlen($note);
        if ($noteLength < 1 || $noteLength > 1000) {
            throw new \InvalidArgumentException('course_repair_note_required');
        }
        $preparationUid = trim($preparationUid);
        if ($preparationUid === '') {
            throw new \InvalidArgumentException('course_repair_preparation_required');
        }
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw new \InvalidArgumentException('course_repair_idempotency_required');
        }

        $preparation = $this->repository->preparationByUid($preparationUid);
        if (!$preparation) {
            throw new \RuntimeException('course_repair_preparation_missing');
        }

        global $wpdb;
        $domain = $wpdb->prefix . 'dzn_';
        $auditTable = $wpdb->prefix . 'platform_audit_events';
        $now = gmdate('Y-m-d H:i:s');
        $auditKey = hash('sha256', 'administrator-course-repair:' . $idempotencyKey);

        $alreadyRecorded = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$auditTable} WHERE idempotency_key=%s",
            $auditKey
        ));
        if ($alreadyRecorded !== null) {
            return $this->result($preparation, false);
        }

        if (!in_array((string) $preparation->state, array('prepared', 'checkout_pending'), true)) {
            throw new \RuntimeException('course_repair_state_conflict');
        }
        if (!empty($preparation->offer_id)) {
            throw new \RuntimeException('course_repair_offer_exists');
        }
        $standardCourseId = (int) $preparation->standard_course_id;
        $familyId = (int) $preparation->proposal_family_id;
        if ($standardCourseId < 1) {
            throw new \RuntimeException('course_repair_standard_course_missing');
        }
        if ($familyId < 1) {
            throw new \RuntimeException('course_repair_family_missing');
        }

        $arrangement = $this->repository->arrangementForFamily($familyId);
        if (!$arrangement) {
            throw new \RuntimeException('course_repair_arrangement_missing');
        }
        $arrangementId = (int) $arrangement->id;
        $sourceCourseId = (int) $arrangement->course_id;
        if ($sourceCourseId === $standardCourseId) {
            return $this->result($preparation, false);
        }

        $enrolment = $this->repository->enrolmentForArrangement($arrangementId);
        if (!$enrolment) {
            throw new \RuntimeException('course_repair_enrolment_missing');
        }
        $enrolmentId = (int) $enrolment->id;
        if ((int) $enrolment->course_id !== $sourceCourseId) {
            throw new \RuntimeException('course_repair_lineage_conflict');
        }
        if ((int) $enrolment->student_id !== (int) $preparation->student_id
            || (int) $enrolment->teacher_id !== (int) $preparation->teacher_id) {
            throw new \RuntimeException('course_repair_identity_conflict');
        }

        $termCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$domain}terms WHERE enrolment_id=%d AND archived_at IS NULL",
            $enrolmentId
        ));
        $lessonCount = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$domain}lessons WHERE enrolment_id=%d AND archived_at IS NULL",
            $enrolmentId
        ));
        if ($termCount > 0 || $lessonCount > 0) {
            throw new \RuntimeException('course_repair_term_exists');
        }

        $sourceCourse = $wpdb->get_row($wpdb->prepare(
            "SELECT id,course_type,instrument_id,status FROM {$domain}courses WHERE id=%d",
            $sourceCourseId
        ));
        $targetCourse = $wpdb->get_row($wpdb->prepare(
            "SELECT id,course_type,instrument_id,status FROM {$domain}courses WHERE id=%d",
            $standardCourseId
        ));
        if (!$sourceCourse || !$targetCourse) {
            throw new \RuntimeException('course_repair_course_missing');
        }
        if ((string) $targetCourse->status !== 'active' || (string) $targetCourse->course_type !== 'standard') {
            throw new \RuntimeException('course_repair_target_not_standard');
        }
        if ((int) $sourceCourse->instrument_id !== (int) $targetCourse->instrument_id) {
            throw new \RuntimeException('course_repair_instrument_conflict');
        }

        $wpdb->query('START TRANSACTION');
        try {
            $arrangementChanged = $wpdb->query($wpdb->prepare(
                "UPDATE {$domain}accepted_service_arrangements SET course_id=%d WHERE id=%d AND course_id=%d",
                $standardCourseId,
                $arrangementId,
                $sourceCourseId
            ));
            $enrolmentChanged = $wpdb->query($wpdb->prepare(
                "UPDATE {$domain}enrolments SET course_id=%d,updated_at=%s,updated_by=%d WHERE id=%d AND course_id=%d",
                $standardCourseId,
                $now,
                $administratorId,
                $enrolmentId,
                $sourceCourseId
            ));
            if ($arrangementChanged !== 1 || $enrolmentChanged !== 1) {
                throw new \RuntimeException('course_repair_concurrent_change');
            }
            if (empty($preparation->arrangement_id) || empty($preparation->enrolment_id)) {
                $wpdb->update(
                    $domain . 'post_intro_preparations',
                    array(
                        'arrangement_id' => $arrangementId,
                        'enrolment_id' => $enrolmentId,
                        'updated_at' => $now,
                    ),
                    array('id' => (int) $preparation->id),
                    array('%d', '%d', '%s'),
                    array('%d')
                );
            }
            $audit = $wpdb->query($wpdb->prepare(
                "INSERT INTO {$auditTable} (aggregate_type,aggregate_id,event_type,actor_type,actor_id,reason_code,safe_detail,idempotency_key,occurred_at) VALUES ('booking_request',%d,'post_intro.course_repaired','administrator',%d,'administrator_course_repair',%s,%s,%s) ON DUPLICATE KEY UPDATE id=id",
                (int) $preparation->booking_request_id,
                $administratorId,
                (string) wp_json_encode(array(
                    'preparation_uid' => $preparationUid,
                    'arrangement_id' => $arrangementId,
                    'enrolment_id' => $enrolmentId,
                    'from_course_id' => $sourceCourseId,
                    'to_course_id' => $standardCourseId,
                    'note_digest' => hash('sha256', $note),
                )),
                $auditKey,
                $now
            ));
            if ($audit === false) {
                throw new \RuntimeException('course_repair_audit_failed');
            }
            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        return array(
            'preparation_uid' => $preparationUid,
            'arrangement_id' => $arrangementId,
            'enrolment_id' => $enrolmentId,
            'course_id' => $standardCourseId,
            'changed' => true,
        );
    }

    /**
     * @return array{preparation_uid:string,arrangement_id:int,enrolment_id:int,course_id:int,changed:bool}
     */
    private function result(object $preparation, bool $changed): array
    {
        return array(
            'preparation_uid' => (string) $preparation->uid,
            'arrangement_id' => (int) $preparation->arrangement_id,
            'enrolment_id' => (int) $preparation->enrolment_id,
            'course_id' => (int) $preparation->standard_course_id,
            'changed' => $changed,
        );
    }
}
