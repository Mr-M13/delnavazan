<?php
namespace Delnavazan\Platform\Core\Application;

/** One durable-outbox relevance rule shared by the worker and authorised recovery. */
final class BookingNotificationRelevance {
    public static function isStillRelevant(object $row): bool {
        $kind = (string) ($row->notification_kind ?? '');
        $delivery = (string) ($row->delivery_state ?? '');
        $lifecycle = (string) ($row->lifecycle_status ?? '');
        $resolution = (string) ($row->resolution_state ?? '');
        $confirmation = (string) ($row->confirmation_state ?? '');
        if (in_array($kind, array('requested_student', 'payment_lapsed', 'payment_lapsed_teacher', 'payment_conflict', 'terminal', 'hold_teacher', 'rescheduled_teacher'), true)) return false;
        if ($kind === 'requested_teacher') return $delivery === 'pending_request' && $lifecycle === 'submitted' && $resolution === 'unresolved';
        if (in_array($kind, array('cancelled', 'cancelled_teacher'), true)) return $delivery === 'cancelled' && $lifecycle === 'closed' && $resolution === 'cancelled' && $confirmation === 'cancelled';
        // Legacy decline rows are still delivered as the single Intro Cancelled notice.
        if ($kind === 'declined') return $delivery === 'declined' && $lifecycle === 'closed' && $resolution === 'teacher_declined';
        if ($kind === 'intro_reminder') return $delivery === 'confirmed' && $lifecycle === 'closed' && $resolution === 'teacher_confirmed' && $confirmation === 'confirmed';
        if ($kind === 'confirmed') return in_array($confirmation, array('confirmed', 'awaiting_payment'), true);
        return true;
    }
}
