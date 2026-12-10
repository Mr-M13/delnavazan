<?php
declare(strict_types=1);

namespace Delnavazan\Platform\Core\Application;

/**
 * Retire one historical (pre-canonical, imported) enrolment that still blocks a canonical
 * conversion for the same Student and Course.
 *
 * The row is never deleted: it is archived and one audit event names the administrator, the
 * Student, the Course and the reason. Only a row that is genuinely history is accepted — one that
 * still owns a live lesson, an accepted arrangement, or canonical lineage is refused here and is
 * retired through the reviewed imported-enrolment procedure instead.
 */
final class HistoricalEnrolmentRetirementService {
    private string $p;

    public function __construct() {
        global $wpdb;
        $this->p = $wpdb->prefix . 'dzn_';
    }

    /**
     * @return array{enrolment_id:int,reference:string,state:string,already_retired:bool}
     */
    public function retire(int $enrolmentId, string $note, string $idempotencyKey = ''): array {
        if (!current_user_can('dzn_manage_lessons')) throw new \RuntimeException('Unauthorized');
        $actor = get_current_user_id();
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        if ($enrolmentId < 1) throw new \InvalidArgumentException('historical_enrolment_required');
        $note = trim($note);
        $length = function_exists('mb_strlen') ? mb_strlen($note) : strlen($note);
        if ($length < 3 || $length > 500) throw new \InvalidArgumentException('historical_enrolment_note_required');

        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}enrolments WHERE id=%d", $enrolmentId));
        if (!$row || (string) $row->record_model !== 'legacy_phase1') throw new \InvalidArgumentException('historical_enrolment_required');
        $reference = trim((string) ($row->reference_code ?? ''));
        if ($reference === '') $reference = 'enrolment #' . $enrolmentId;

        if ($row->archived_at !== null) {
            return array('enrolment_id' => $enrolmentId, 'reference' => $reference, 'state' => 'retired', 'already_retired' => true);
        }
        // Canonical lineage, an accepted arrangement or a live allocation mean this is not imported
        // history; only the reviewed imported-enrolment procedure may touch such a record.
        if ($row->accepted_service_arrangement_id !== null || $row->lifecycle_state !== null || ($row->applicable_slot ?? null) !== null) {
            throw new \InvalidArgumentException('historical_enrolment_has_lineage');
        }
        $liveLessons = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->p}lessons WHERE enrolment_id=%d AND archived_at IS NULL", $enrolmentId));
        if ($liveLessons > 0) throw new \InvalidArgumentException('historical_enrolment_has_lessons');

        $now = gmdate('Y-m-d H:i:s');
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') $idempotencyKey = wp_generate_uuid4();
        // Evidence first: an archived row must never exist without the audit event that explains it.
        $audit = $wpdb->insert($this->p . 'platform_audit_events', array(
            'aggregate_type' => 'enrolment',
            'aggregate_id' => $enrolmentId,
            'event_type' => 'enrolment.historical_retired',
            'actor_type' => 'administrator',
            'actor_id' => $actor,
            'reason_code' => 'historical_retirement',
            'safe_detail' => wp_json_encode(array(
                'enrolment_id' => $enrolmentId,
                'student_id' => (int) $row->student_id,
                'course_id' => (int) $row->course_id,
                'teacher_id' => (int) ($row->teacher_id ?? 0),
                'note' => $note,
            )),
            'idempotency_key' => hash_hmac('sha256', 'historical-enrolment-retirement:' . $enrolmentId . ':' . $idempotencyKey, wp_salt('dzn_platform_audit')),
            'occurred_at' => $now,
        ));
        if ($audit === false) throw new \RuntimeException('historical_enrolment_audit_failed');
        if ($wpdb->update($this->p . 'enrolments', array('archived_at' => $now, 'updated_at' => $now), array('id' => $enrolmentId)) === false) {
            throw new \RuntimeException('historical_enrolment_archive_failed');
        }

        return array('enrolment_id' => $enrolmentId, 'reference' => $reference, 'state' => 'retired', 'already_retired' => false);
    }
}
