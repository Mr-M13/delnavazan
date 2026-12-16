<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

/**
 * Read-only recipient projection for an introductory request that needs coordination.
 *
 * A request qualifies only while it is submitted/unresolved, privacy-intact, has an open coordination
 * case, has at least one preference outside the T−12h claim window, and has no active offer,
 * confirmation or accepted/confirmed delivery. The recipient set is the same set of active, ready,
 * accepting Teachers eligible for the requested instrument's introductory Course that the Teacher
 * opportunity board shows; an actively declined Teacher is not re-notified for that request.
 */
final class BookingCoordinationNotificationRepository {
    private string $prefix;

    public function __construct() {
        global $wpdb;
        $this->prefix = $wpdb->prefix . 'dzn_';
    }

    /** @return array<string,mixed>|null */
    public function request(int $requestId, string $now): ?array {
        global $wpdb;
        if ($requestId < 1) return null;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT r.id,r.reference_code,r.lifecycle_status,r.resolution_state,r.privacy_erased_at,
                    r.student_id,r.selected_intro_course_id,r.requested_instrument_id,
                    COALESCE(NULLIF(i.name_fa,''),NULLIF(i.name_en,''),'') instrument_name,
                    COALESCE(NULLIF(c.name_fa,''),NULLIF(c.name_en,''),'') course_name,
                    EXISTS(SELECT 1 FROM {$this->prefix}coordination_cases cc
                            WHERE cc.booking_request_id=r.id
                              AND cc.state NOT IN ('withdrawn','declined','unable_to_arrange','abandoned','student_no_show')) has_open_case,
                    EXISTS(SELECT 1 FROM {$this->prefix}booking_request_requested_times rt
                            WHERE rt.booking_request_id=r.id
                              AND rt.starts_at_utc>DATE_ADD(%s,INTERVAL 43200 SECOND)) has_claimable_time,
                    NOT EXISTS(SELECT 1 FROM {$this->prefix}booking_allocation_offers offer
                                WHERE offer.booking_request_id=r.id AND offer.active_slot=1) no_active_offer,
                    NOT EXISTS(SELECT 1 FROM {$this->prefix}booking_request_confirmations confirmation
                                WHERE confirmation.booking_request_id=r.id AND confirmation.state<>'failed') no_confirmation,
                    NOT EXISTS(SELECT 1 FROM {$this->prefix}booking_request_teacher_deliveries delivery
                                WHERE delivery.booking_request_id=r.id AND delivery.state IN ('accepting','confirmed')) no_active_delivery
               FROM {$this->prefix}booking_requests r
               LEFT JOIN {$this->prefix}courses c ON c.id=r.selected_intro_course_id
               LEFT JOIN {$this->prefix}instruments i ON i.id=COALESCE(r.requested_instrument_id,c.instrument_id)
              WHERE r.id=%d LIMIT 1",
            $now,
            $requestId
        ), ARRAY_A);
        if ($wpdb->last_error !== '') throw new \RuntimeException('Booking coordination request unavailable');
        if (!is_array($row)) return null;
        return array(
            'id' => (int) $row['id'],
            'reference_code' => (string) ($row['reference_code'] ?? ''),
            'lifecycle_status' => (string) ($row['lifecycle_status'] ?? ''),
            'resolution_state' => (string) ($row['resolution_state'] ?? ''),
            'privacy_erased_at' => $row['privacy_erased_at'],
            'student_id' => (int) ($row['student_id'] ?? 0),
            'selected_intro_course_id' => (int) ($row['selected_intro_course_id'] ?? 0),
            'requested_instrument_id' => (int) ($row['requested_instrument_id'] ?? 0),
            'instrument_name' => trim((string) ($row['instrument_name'] ?? '')),
            'course_name' => trim((string) ($row['course_name'] ?? '')),
            'has_open_case' => (bool) (int) ($row['has_open_case'] ?? 0),
            'has_claimable_time' => (bool) (int) ($row['has_claimable_time'] ?? 0),
            'no_active_offer' => (bool) (int) ($row['no_active_offer'] ?? 0),
            'no_confirmation' => (bool) (int) ($row['no_confirmation'] ?? 0),
            'no_active_delivery' => (bool) (int) ($row['no_active_delivery'] ?? 0),
        );
    }

    /**
     * Every Teacher who teaches the requested instrument's introductory Course and can currently
     * accept an unmatched opportunity. Contact fields stay inside the server-side send path.
     *
     * @return list<array<string,mixed>>
     */
    public function eligibleTeachers(int $requestId, string $now): array {
        global $wpdb;
        if ($requestId < 1) return array();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT t.id teacher_id,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),NULLIF(t.persian_name,''),t.reference_code,'') teacher_name,
                    t.email teacher_email,t.phone teacher_phone,t.country_code teacher_country_code,
                    COALESCE(NULLIF(t.timezone,''),'UTC') teacher_timezone,
                    COALESCE(t.locale,'') teacher_locale
               FROM {$this->prefix}booking_requests r
               INNER JOIN {$this->prefix}courses c
                       ON c.id=r.selected_intro_course_id AND c.status='active' AND c.archived_at IS NULL
               INNER JOIN {$this->prefix}teacher_course_eligibilities e
                       ON e.course_id=r.selected_intro_course_id AND e.status='active'
                      AND (e.effective_from IS NULL OR e.effective_from<=%s)
                      AND (e.effective_until IS NULL OR e.effective_until>%s)
               INNER JOIN {$this->prefix}teachers t
                       ON t.id=e.teacher_id AND t.status='active' AND t.archived_at IS NULL
               INNER JOIN {$this->prefix}teacher_onboarding_states o
                       ON o.teacher_id=t.id AND o.state='active' AND o.readiness_state='ready'
               LEFT JOIN {$this->prefix}teacher_accepting_states a ON a.teacher_id=t.id
              WHERE r.id=%d
                AND r.lifecycle_status='submitted' AND r.resolution_state='unresolved' AND r.privacy_erased_at IS NULL
                AND r.student_id IS NOT NULL AND r.student_id>0 AND r.selected_intro_course_id IS NOT NULL
                AND COALESCE(a.state,'accepting') IN ('accepting','limited')
                AND EXISTS(SELECT 1 FROM {$this->prefix}coordination_cases cc
                            WHERE cc.booking_request_id=r.id
                              AND cc.state NOT IN ('withdrawn','declined','unable_to_arrange','abandoned','student_no_show'))
                AND EXISTS(SELECT 1 FROM {$this->prefix}booking_request_requested_times rt
                            WHERE rt.booking_request_id=r.id
                              AND rt.starts_at_utc>DATE_ADD(%s,INTERVAL 43200 SECOND))
                AND NOT EXISTS(SELECT 1 FROM {$this->prefix}booking_allocation_offers offer
                                WHERE offer.booking_request_id=r.id AND offer.active_slot=1)
                AND NOT EXISTS(SELECT 1 FROM {$this->prefix}booking_request_confirmations confirmation
                                WHERE confirmation.booking_request_id=r.id AND confirmation.state<>'failed')
                AND NOT EXISTS(SELECT 1 FROM {$this->prefix}booking_request_teacher_deliveries delivery
                                WHERE delivery.booking_request_id=r.id AND delivery.state IN ('accepting','confirmed'))
                AND NOT EXISTS(SELECT 1 FROM {$this->prefix}booking_request_teacher_declines declined
                                WHERE declined.booking_request_id=r.id AND declined.teacher_id=t.id AND declined.state='active'
                                  AND (declined.reason_code<>'times_unsuitable'
                                       OR declined.time_set_version>=COALESCE((SELECT MAX(dt.version) FROM {$this->prefix}booking_request_requested_times dt WHERE dt.booking_request_id=r.id),1)))
                AND NOT EXISTS(SELECT 1 FROM {$this->prefix}booking_allocation_offers prior
                                WHERE prior.booking_request_id=r.id AND prior.teacher_id=t.id
                                  AND prior.time_set_version=COALESCE((SELECT MAX(pt.version) FROM {$this->prefix}booking_request_requested_times pt WHERE pt.booking_request_id=r.id),1))
              ORDER BY t.id",
            $now, $now, $requestId, $now
        ), ARRAY_A);
        if ($wpdb->last_error !== '') throw new \RuntimeException('Booking coordination recipients unavailable');
        if (!is_array($rows)) return array();
        return array_map(static function (array $row): array {
            return array(
                'teacher_id' => (int) $row['teacher_id'],
                'teacher_name' => trim((string) ($row['teacher_name'] ?? '')),
                'teacher_email' => trim((string) ($row['teacher_email'] ?? '')),
                'teacher_phone' => trim((string) ($row['teacher_phone'] ?? '')),
                'teacher_country_code' => trim((string) ($row['teacher_country_code'] ?? '')),
                'teacher_timezone' => trim((string) ($row['teacher_timezone'] ?? '')),
                'teacher_locale' => trim((string) ($row['teacher_locale'] ?? '')),
            );
        }, array_values($rows));
    }

    /** The first Student preference still outside the T−12h claim window, matching the board. */
    public function nextClaimableTime(int $requestId, string $now): ?array {
        global $wpdb;
        if ($requestId < 1) return null;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id,sequence_number,local_date,local_start_time,timezone,starts_at_utc
               FROM {$this->prefix}booking_request_requested_times
              WHERE booking_request_id=%d
                AND starts_at_utc>DATE_ADD(%s,INTERVAL 43200 SECOND)
              ORDER BY sequence_number ASC,id ASC LIMIT 1",
            $requestId,
            $now
        ), ARRAY_A);
        if ($wpdb->last_error !== '') throw new \RuntimeException('Booking coordination requested time unavailable');
        return is_array($row) ? $row : null;
    }
}
