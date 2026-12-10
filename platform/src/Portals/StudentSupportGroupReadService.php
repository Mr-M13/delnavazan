<?php
namespace Delnavazan\Platform\Portals;

use Delnavazan\Platform\Integrations\WhatsAppGroups\WhatsAppGroupPolicy;

/**
 * Read-only projection of the Student's WhatsApp class group.
 *
 * The Academy (the business WhatsApp identity) creates one group per confirmed introductory
 * lesson and the provider records its invite link in the booking-group ledger. The Student Portal
 * may show that link, but only for a group whose confirmation belongs to the signed-in Student:
 * the ownership join is the query itself, never a caller-supplied identifier.
 *
 * Internal identifiers, phone numbers and provider error text never cross this boundary.
 */
final class StudentSupportGroupReadService {
    /** @return array{available:bool,invite_url:string,label:string,teacher_name:string,course_name:string} */
    public function forStudent(int $studentId): array {
        $empty = self::unavailable();
        if ($studentId < 1) return $empty;
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT g.invite_link,g.subject,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),NULLIF(t.persian_name,''),'') teacher_name,
                    COALESCE(NULLIF(co.name_en,''),NULLIF(co.name_fa,''),'') course_name
               FROM {$p}whatsapp_booking_groups g
               INNER JOIN {$p}booking_request_confirmations c ON c.id=g.confirmation_id AND c.state='confirmed'
               INNER JOIN {$p}booking_requests r ON r.id=c.booking_request_id
               LEFT JOIN {$p}teachers t ON t.id=c.teacher_id
               LEFT JOIN {$p}courses co ON co.id=r.selected_intro_course_id
              WHERE r.student_id=%d AND r.privacy_erased_at IS NULL
                AND g.state=%s AND g.invite_link<>''
              ORDER BY g.id DESC LIMIT 1",
            $studentId,
            WhatsAppGroupPolicy::STATE_CREATED
        ));
        // A failed SELECT must never become "this Student has no group".
        if ($wpdb->last_error !== '') throw new \RuntimeException('support_group_read_unavailable');
        if (!is_object($row)) return $empty;
        // A stored provider value is validated again: only the canonical invite becomes a link.
        $invite = WhatsAppGroupPolicy::inviteUrl((string) ($row->invite_link ?? ''));
        if ($invite === '') return $empty;
        return array(
            'available' => true,
            'invite_url' => $invite,
            'label' => (string) ($row->subject ?? ''),
            'teacher_name' => (string) ($row->teacher_name ?? ''),
            'course_name' => (string) ($row->course_name ?? ''),
        );
    }

    /** @return array{available:bool,invite_url:string,label:string,teacher_name:string,course_name:string} */
    public static function unavailable(): array {
        return array('available' => false, 'invite_url' => '', 'label' => '', 'teacher_name' => '', 'course_name' => '');
    }
}
