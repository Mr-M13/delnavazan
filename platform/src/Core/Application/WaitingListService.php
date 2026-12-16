<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Core\Infrastructure\Repository\TeacherAvailabilityAssentRepository;

/**
 * The waiting list is a durable resting state for an introductory booking request that could not
 * be matched to a Teacher.
 *
 * Retirement is either manual (an Administrator moves a coordination request out of the queue) or
 * automatic (a terminal no-match referral fires during allocation). A retired request keeps its
 * `submitted` lifecycle but moves to `resolution_state='waiting_list'`, which removes it from every
 * allocation, matching and coordination surface without touching their guards. A companion row in
 * `booking_request_waiting_entries` records the retirement reason, the original weekday/time facts
 * (kept stable across re-retirement) and the T-3h deadline for the no-match WhatsApp notice.
 *
 * Reactivation writes a fresh requested time — defaulting to the next occurrence of the original
 * weekday and time — and returns the request to `resolution_state='unresolved'` so the normal
 * manual-match path can confirm it. Confirming a reactivated waiting-list request is a deliberate
 * two-step flow: reactivate first, then AdministratorBookingMatchService::confirm.
 */
final class WaitingListService {
    private const CAPABILITY = 'dzn_manage_booking_request_coordination';
    private const NO_MATCH_LEAD_SECONDS = 10800; // T-3h

    /**
     * Manual retirement, invoked by an Administrator from the Enrolments tab.
     *
     * @return array<string,mixed>
     */
    public function retire(int $requestId, string $reasonCode, string $commandKey): array {
        if (!current_user_can(self::CAPABILITY)) throw new \RuntimeException('Unauthorized');
        $actor = (int) get_current_user_id();
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        if ($requestId < 1) throw new \InvalidArgumentException('Booking request identity required');
        $reasonCode = trim($reasonCode);
        if ($reasonCode === '' || strlen($reasonCode) > 64) throw new \InvalidArgumentException('Record a retirement reason');
        $commandKey = trim($commandKey);
        if ($commandKey === '' || strlen($commandKey) > 191) throw new \InvalidArgumentException('Booking retirement command required');
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        $keyDigest = hash_hmac('sha256', 'waiting-list-retire-key:' . $commandKey, wp_salt('dzn_booking_waiting_list'));
        $auditDigest = hash('sha256', 'waiting-list-retire-audit:' . $keyDigest);
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false || $wpdb->query('START TRANSACTION') === false) throw new \RuntimeException('Retire transaction start failed');
        try {
            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}dzn_platform_audit_events WHERE idempotency_key=%s LIMIT 1", $auditDigest))) {
                $wpdb->query('COMMIT');
                return array('request_id' => $requestId, 'state' => 'waiting_list', 'idempotent' => true);
            }
            $result = $this->retireCore($requestId, $reasonCode, $actor, $now, $auditDigest, 'administrator');
            $wpdb->query('COMMIT');
            return $result;
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }
    }

    /**
     * Automatic retirement on a terminal no-match referral.
     *
     * Runs inside the allocation's ambient transaction: it never opens its own transaction (nested
     * START TRANSACTION would implicitly commit the outer one) and never throws, so a waiting-list
     * failure can never roll back a completed allocation decision.
     */
    public function retireAutomatically(int $requestId, string $reasonCode, string $now): void {
        if ($requestId < 1) return;
        $reasonCode = trim($reasonCode);
        if ($reasonCode === '') $reasonCode = 'no_viable_teacher';
        global $wpdb;
        if (!is_object($wpdb)) return;
        try {
            $p = $wpdb->prefix . 'dzn_';
            $request = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_requests WHERE id=%d FOR UPDATE", $requestId));
            if (!$request || $request->privacy_erased_at !== null) return;
            if ((string) $request->lifecycle_status !== 'submitted' || !in_array((string) $request->resolution_state, array('unresolved', 'waiting_list'), true)) return;
            $live = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}booking_request_confirmations WHERE booking_request_id=%d AND state NOT IN ('failed','cancelled') ORDER BY id DESC LIMIT 1", $requestId));
            if ($live) return;
            // One audit per version cycle: reactivation bumps the version, so a subsequent terminal
            // referral after reactivation retires again rather than hitting the old idempotency key.
            $auditDigest = hash('sha256', 'waiting-list-auto:' . $requestId . ':' . (int) $request->version);
            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}platform_audit_events WHERE idempotency_key=%s LIMIT 1", $auditDigest))) return;
            $this->retireCore($requestId, $reasonCode, 0, $now, $auditDigest, 'system');
        } catch (\Throwable $error) {
            if (function_exists('do_action')) do_action('dzn_booking_waiting_list_retire_failed', $requestId, get_class($error));
        }
    }

    /**
     * Reactivate a waiting-list request, writing a fresh requested time (default: next occurrence
     * of the original weekday and time) and returning the request to 'unresolved'.
     *
     * @return array<string,mixed> includes requested_time_id for the caller to confirm.
     */
    public function reactivate(int $requestId, string $commandKey, ?string $localDate = null, ?string $localStartTime = null): array {
        if (!current_user_can(self::CAPABILITY)) throw new \RuntimeException('Unauthorized');
        $actor = (int) get_current_user_id();
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        if ($requestId < 1) throw new \InvalidArgumentException('Booking request identity required');
        $commandKey = trim($commandKey);
        if ($commandKey === '' || strlen($commandKey) > 191) throw new \InvalidArgumentException('Booking reactivation command required');
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $now = gmdate('Y-m-d H:i:s');
        $keyDigest = hash_hmac('sha256', 'waiting-list-reactivate-key:' . $commandKey, wp_salt('dzn_booking_waiting_list'));
        $auditDigest = hash('sha256', 'waiting-list-reactivate-audit:' . $keyDigest);
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false || $wpdb->query('START TRANSACTION') === false) throw new \RuntimeException('Reactivation transaction start failed');
        try {
            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}platform_audit_events WHERE idempotency_key=%s LIMIT 1", $auditDigest))) {
                $wpdb->query('COMMIT');
                return array('request_id' => $requestId, 'state' => 'unresolved', 'idempotent' => true);
            }
            $request = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_requests WHERE id=%d FOR UPDATE", $requestId));
            if (!$request) throw new \InvalidArgumentException('Booking request not found');
            if ($request->privacy_erased_at !== null) throw new \InvalidArgumentException('Booking request is no longer pending');
            if ((string) $request->lifecycle_status !== 'submitted' || (string) $request->resolution_state !== 'waiting_list') throw new \InvalidArgumentException('Booking request is not on the waiting list');
            $entry = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_request_waiting_entries WHERE booking_request_id=%d", $requestId));
            if (!$entry) throw new \InvalidArgumentException('Waiting list entry missing');

            $timezone = (string) $entry->original_timezone;
            if ($timezone === '') throw new \InvalidArgumentException('Waiting list entry has no timezone');
            $date = ($localDate !== null && trim($localDate) !== '') ? trim($localDate) : self::nextOccurrenceDate((string) $entry->original_local_date, (string) $entry->original_local_start_time, $timezone);
            $startTime = ($localStartTime !== null && trim($localStartTime) !== '') ? trim($localStartTime) : (string) $entry->original_local_start_time;
            $duration = (int) $entry->original_duration_minutes;
            if ($duration < 1) $duration = 30;
            $buffer = (int) $entry->original_buffer_minutes;
            if ($buffer < 0) $buffer = 15;

            $normalized = RequestedTimeNormalizer::normalize(array('local_date' => $date, 'local_start_time' => $startTime, 'timezone' => $timezone), $duration, $buffer);
            $nextSequence = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(MAX(sequence_number),0)+1 FROM {$p}booking_request_requested_times WHERE booking_request_id=%d", $requestId));
            $timeData = $normalized + array('booking_request_id' => $requestId, 'sequence_number' => $nextSequence, 'version' => 1, 'created_at' => $now);
            if ($wpdb->insert($p . 'booking_request_requested_times', $timeData) === false) throw new \RuntimeException('Requested time persistence failed');
            $newTimeId = (int) $wpdb->insert_id;

            if ($wpdb->update("{$p}booking_requests", array('resolution_state' => 'unresolved', 'version' => (int) $request->version + 1, 'updated_at' => $now, 'updated_by' => $actor), array('id' => $requestId)) === false) throw new \RuntimeException('Booking request reactivation failed');
            if ($wpdb->update("{$p}booking_request_waiting_entries", array('state' => 'reactivated', 'reactivated_at' => $now, 'reactivated_by' => $actor, 'updated_at' => $now), array('booking_request_id' => $requestId)) === false) throw new \RuntimeException('Waiting list reactivation failed');

            if ($wpdb->insert("{$p}platform_audit_events", array(
                'aggregate_type' => 'booking_request',
                'aggregate_id' => $requestId,
                'event_type' => 'booking_request.waiting_list_reactivated',
                'actor_type' => 'administrator',
                'actor_id' => $actor,
                'reason_code' => 'reactivated',
                'safe_detail' => (string) wp_json_encode(array('requested_time_id' => $newTimeId, 'local_date' => $date, 'local_start_time' => $startTime, 'timezone' => $timezone)),
                'idempotency_key' => $auditDigest,
                'occurred_at' => $now,
            )) === false) throw new \RuntimeException('Waiting list reactivation audit failed');

            $wpdb->query('COMMIT');
            return array('request_id' => $requestId, 'state' => 'unresolved', 'idempotent' => false, 'requested_time_id' => $newTimeId, 'local_date' => $date, 'local_start_time' => $startTime, 'timezone' => $timezone, 'starts_at_utc' => $normalized['starts_at_utc']);
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }
    }

    /** Mark a waiting-list entry as booked once its reactivated request is confirmed. */
    public function markBooked(int $requestId, string $now): void {
        global $wpdb;
        if (!is_object($wpdb) || $requestId < 1) return;
        $p = $wpdb->prefix . 'dzn_';
        $wpdb->update("{$p}booking_request_waiting_entries", array('state' => 'booked', 'updated_at' => $now), array('booking_request_id' => $requestId));
    }

    /**
     * Shared retirement write path. Requires the caller to hold the request row lock (manual retire
     * opens its own transaction; automatic retire runs inside the allocation transaction).
     *
     * @return array<string,mixed>
     */
    private function retireCore(int $requestId, string $reasonCode, int $actor, string $now, string $auditDigest, string $actorType): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $request = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}booking_requests WHERE id=%d FOR UPDATE", $requestId));
        if (!$request) throw new \InvalidArgumentException('Booking request not found');
        if ($request->privacy_erased_at !== null) throw new \InvalidArgumentException('Booking request is no longer pending');
        if ((string) $request->lifecycle_status !== 'submitted' || !in_array((string) $request->resolution_state, array('unresolved', 'waiting_list'), true)) {
            throw new \InvalidArgumentException('Booking request is no longer pending');
        }
        $live = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}booking_request_confirmations WHERE booking_request_id=%d AND state NOT IN ('failed','cancelled') ORDER BY id DESC LIMIT 1", $requestId));
        if ($live) throw new \InvalidArgumentException('A live intro confirmation exists; cancel the class instead of retiring the request.');

        if ($wpdb->update("{$p}booking_requests", array(
            'resolution_state' => 'waiting_list',
            'version' => (int) $request->version + 1,
            'updated_at' => $now,
            'updated_by' => $actor,
        ), array('id' => $requestId)) === false) throw new \RuntimeException('Waiting list retirement failed');

        if ($wpdb->query($wpdb->prepare("UPDATE {$p}booking_allocation_offers SET state='superseded',active_slot=NULL,responded_at=%s,reason_code='waiting_list_retired' WHERE booking_request_id=%d AND active_slot=1", $now, $requestId)) === false) throw new \RuntimeException('Booking offer retirement failed');
        if ($wpdb->query($wpdb->prepare("UPDATE {$p}booking_allocation_notifications n INNER JOIN {$p}booking_allocation_offers o ON o.id=n.offer_id SET n.state='cancelled',n.next_attempt_at=NULL,n.lease_expires_at=NULL,n.last_error_code='waiting_list_retired',n.updated_at=%s WHERE o.booking_request_id=%d AND n.state IN ('queued','retryable','sending')", $now, $requestId)) === false) throw new \RuntimeException('Booking notification cancellation failed');
        if ($wpdb->query($wpdb->prepare("UPDATE {$p}booking_request_teacher_declines SET state='superseded',updated_at=%s WHERE booking_request_id=%d AND state='active'", $now, $requestId)) === false) throw new \RuntimeException('Booking Teacher decline retirement failed');

        $case = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}coordination_cases WHERE booking_request_id=%d ORDER BY id DESC LIMIT 1 FOR UPDATE", $requestId));
        if ($case && !in_array((string) $case->state, array('withdrawn', 'declined', 'unable_to_arrange', 'abandoned'), true)) {
            $data = array('state' => 'unable_to_arrange', 'state_reason_code' => 'waiting_list_retired', 'version' => (int) $case->version + 1, 'updated_at' => $now, 'updated_by' => $actor, 'closed_at' => $now, 'closed_by' => $actor);
            if ($wpdb->update("{$p}coordination_cases", $data, array('id' => (int) $case->id, 'version' => (int) $case->version)) !== 1) throw new \RuntimeException('Coordination Case changed concurrently');
            $key = static fn(string $scope): string => 'waiting-list:' . $scope;
            (new TeacherAvailabilityAssentRepository())->invalidateRecordedForCaseRetirement((int) $case->id, $actor, $now, $key);
            if ($wpdb->insert("{$p}platform_audit_events", array(
                'aggregate_type' => 'coordination_case',
                'aggregate_id' => (int) $case->id,
                'event_type' => 'coordination_case.state_changed',
                'actor_type' => $actorType,
                'actor_id' => $actor,
                'reason_code' => 'waiting_list_retired',
                'safe_detail' => 'from=' . (string) $case->state . ';to=unable_to_arrange;version=' . (int) $data['version'],
                'idempotency_key' => hash('sha256', 'waiting-list-case:' . $auditDigest . ':' . (int) $case->id),
                'occurred_at' => $now,
            )) === false) throw new \RuntimeException('Coordination case retirement audit failed');
        }

        $firstTime = $wpdb->get_row($wpdb->prepare("SELECT id,local_date,local_start_time,timezone,starts_at_utc,instructional_duration_minutes,buffer_minutes FROM {$p}booking_request_requested_times WHERE booking_request_id=%d ORDER BY sequence_number,id LIMIT 1", $requestId));
        $notifyAt = $firstTime && !empty($firstTime->starts_at_utc) ? self::noMatchNotifyAt((string) $firstTime->starts_at_utc, $now) : $now;

        $entryData = array(
            'retired_reason_code' => $reasonCode,
            'retired_by' => $actor > 0 ? $actor : null,
            'retired_at' => $now,
            'original_requested_time_id' => $firstTime ? (int) $firstTime->id : null,
            'original_local_date' => $firstTime ? (string) $firstTime->local_date : null,
            'original_local_start_time' => $firstTime ? (string) $firstTime->local_start_time : null,
            'original_timezone' => $firstTime ? (string) $firstTime->timezone : null,
            'original_duration_minutes' => $firstTime ? (int) $firstTime->instructional_duration_minutes : null,
            'original_buffer_minutes' => $firstTime ? (int) $firstTime->buffer_minutes : null,
            'no_match_notify_at' => $notifyAt,
            'no_match_notified_at' => null,
            'reactivated_at' => null,
            'reactivated_by' => null,
            'state' => 'waiting',
            'updated_at' => $now,
        );
        $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}booking_request_waiting_entries WHERE booking_request_id=%d", $requestId));
        if ($existing) {
            if ($wpdb->update("{$p}booking_request_waiting_entries", $entryData, array('booking_request_id' => $requestId)) === false) throw new \RuntimeException('Waiting list entry persistence failed');
        } else {
            $entryData['uid'] = Identifier::uid();
            $entryData['booking_request_id'] = $requestId;
            $entryData['created_at'] = $now;
            if ($wpdb->insert("{$p}booking_request_waiting_entries", $entryData) === false) throw new \RuntimeException('Waiting list entry persistence failed');
        }

        if ($wpdb->insert("{$p}platform_audit_events", array(
            'aggregate_type' => 'booking_request',
            'aggregate_id' => $requestId,
            'event_type' => 'booking_request.waiting_list_retired',
            'actor_type' => $actorType,
            'actor_id' => $actor,
            'reason_code' => $reasonCode,
            'safe_detail' => (string) wp_json_encode(array('reason_code' => $reasonCode, 'no_match_notify_at' => $notifyAt)),
            'idempotency_key' => $auditDigest,
            'occurred_at' => $now,
        )) === false) throw new \RuntimeException('Waiting list retirement audit failed');

        return array('request_id' => $requestId, 'state' => 'waiting_list', 'idempotent' => false);
    }

    /**
     * The no-match WhatsApp deadline is three hours before the originally requested start — or
     * immediately when the retirement already happened later than that.
     */
    public static function noMatchNotifyAt(string $startsAtUtc, string $now): string {
        $startsTs = strtotime($startsAtUtc . ' UTC');
        if ($startsTs === false) return $now;
        $deadline = gmdate('Y-m-d H:i:s', $startsTs - self::NO_MATCH_LEAD_SECONDS);
        return $deadline > $now ? $deadline : $now;
    }

    /** Next strictly-future calendar date sharing the original weekday, in the original timezone. */
    public static function nextOccurrenceDate(string $localDate, string $localStartTime, string $timezone): string {
        $time = trim($localStartTime);
        if ($time === '') $time = '00:00:00';
        if (preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $time)) $time .= ':00';
        try {
            $tz = new \DateTimeZone($timezone);
        } catch (\Throwable $e) {
            $tz = new \DateTimeZone('UTC');
        }
        try {
            $orig = new \DateTimeImmutable($localDate . ' ' . $time, $tz);
        } catch (\Throwable $e) {
            $orig = new \DateTimeImmutable('now', $tz);
        }
        $weekday = (int) $orig->format('N');
        $candidate = new \DateTimeImmutable('tomorrow', $tz);
        while ((int) $candidate->format('N') !== $weekday) {
            $candidate = $candidate->modify('+1 day');
        }
        return $candidate->format('Y-m-d');
    }
}
