<?php
namespace Delnavazan\Platform\Core\Application;

require_once __DIR__.'/NotificationHandoffAmbiguity.php';

use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;

/**
 * Narrow, policy-bounded administrative delivery actions for the post-intro decision period.
 *
 * It never creates a charge, invents a payment, or claims recipient delivery. Re-sending re-arms
 * the existing canonical booking notification only when the transport state permits it; reminders
 * are distinct queue rows and are refused after a verified payment or a Student decision.
 *
 * Each command runs in one transaction: the idempotency audit row, any notification insert and the
 * queue requeue commit or roll back together. A replay with the same key returns the recorded
 * stable result without touching the queue again.
 */
final class PostIntroNotificationAdministrationService {
    private const CAPABILITY = 'dzn_manage_post_intro_automation';
    private const REMINDER_INTERVAL_SECONDS = 86400;
    private const EVENT_RESEND = 'post_intro.payment_link_resend';
    private const EVENT_REMINDER = 'post_intro.payment_reminder';

    public function __construct(private ?PostIntroRepository $repository = null) {
        $this->repository ??= new PostIntroRepository();
    }

    /** @return array<string,mixed> */
    public function resendPaymentLink(int $bookingRequestId, string $idempotencyKey): array {
        $this->guard();
        $key = $this->idempotencyKey($idempotencyKey);
        $event = self::EVENT_RESEND;
        $this->repository->begin();
        try {
            $replay = $this->replay($bookingRequestId, $event, $key, false);
            if ($replay !== null) {
                $this->repository->commit();
                return $replay;
            }
            $this->eligiblePreparation($bookingRequestId, false, true);
            $replay = $this->replay($bookingRequestId, $event, $key, true);
            if ($replay !== null) {
                $this->repository->commit();
                return $replay;
            }
            $notification = $this->repository->notificationForBookingKind($bookingRequestId, 'post_intro_invitation', true);
            if (!$notification) throw new \InvalidArgumentException('No post-intro invitation notification exists to resend');
            $this->assertRequeueEligible($notification);
            $state = (string) $notification->state;
            if (in_array($state, array('queued', 'sending'), true)) {
                $message = 'The invitation is already queued; no second send was created.';
                $now = gmdate('Y-m-d H:i:s');
                $this->recordCommand($bookingRequestId, $event, $key, array(
                    'notification_id' => (int) $notification->id,
                    'prior_state' => $state,
                    'result_state' => 'already_queued',
                    'result_message' => $message,
                ), $now);
                $this->repository->commit();
                return array('state' => 'already_queued', 'message' => $message, 'notification_id' => (int) $notification->id);
            }
            if ($state === 'handed_off') {
                $handedOff = (string) ($notification->handed_off_at ?? '');
                if ($handedOff !== '' && strtotime($handedOff . ' UTC') > time() - self::REMINDER_INTERVAL_SECONDS) {
                    throw new \InvalidArgumentException('A link was sent less than 24 hours ago. Use Send reminder when a reminder is appropriate.');
                }
            } elseif (!in_array($state, array('failed', 'retryable'), true)) {
                throw new \InvalidArgumentException('The existing notification policy does not permit a resend in this state');
            }
            $now = gmdate('Y-m-d H:i:s');
            $notificationId = (int) $notification->id;
            $message = 'The payment link was queued again. Delivery is not confirmed until transport evidence exists.';
            $this->repository->requeueNotification($notificationId, $now);
            $this->recordCommand($bookingRequestId, $event, $key, array(
                'notification_id' => $notificationId,
                'prior_state' => $state,
                'result_state' => 'queued',
                'result_message' => $message,
            ), $now);
            $this->repository->commit();
            return array('state' => 'queued', 'message' => $message, 'notification_id' => $notificationId);
        } catch (\Throwable $error) {
            $this->repository->rollback();
            return $this->commandFailure($bookingRequestId, $event, $key, $error);
        }
    }

    /** @return array<string,mixed> */
    public function sendReminder(int $bookingRequestId, string $idempotencyKey): array {
        $this->guard();
        $key = $this->idempotencyKey($idempotencyKey);
        $event = self::EVENT_REMINDER;
        $this->repository->begin();
        try {
            $replay = $this->replay($bookingRequestId, $event, $key, false);
            if ($replay !== null) {
                $this->repository->commit();
                return $replay;
            }
            $this->eligiblePreparation($bookingRequestId, true, true);
            $replay = $this->replay($bookingRequestId, $event, $key, true);
            if ($replay !== null) {
                $this->repository->commit();
                return $replay;
            }
            $invitation = $this->repository->notificationForBookingKind($bookingRequestId, 'post_intro_invitation', true);
            $this->assertRequeueEligible($invitation);
            $existing = $this->repository->notificationForBookingKind($bookingRequestId, 'post_intro_reminder', true);
            $priorState = null;
            if ($existing) {
                $this->assertRequeueEligible($existing);
                $last = (string) $existing->updated_at;
                if ($last !== '' && strtotime($last . ' UTC') > time() - self::REMINDER_INTERVAL_SECONDS) {
                    throw new \InvalidArgumentException('A payment reminder was already created in the last 24 hours');
                }
                $state = (string) $existing->state;
                if (in_array($state, array('queued', 'sending', 'retryable'), true)) {
                    $message = 'A reminder is already queued; no duplicate was created.';
                    $now = gmdate('Y-m-d H:i:s');
                    $this->recordCommand($bookingRequestId, $event, $key, array(
                        'notification_id' => (int) $existing->id,
                        'prior_state' => $state,
                        'result_state' => 'already_queued',
                        'result_message' => $message,
                    ), $now);
                    $this->repository->commit();
                    return array('state' => 'already_queued', 'message' => $message, 'notification_id' => (int) $existing->id);
                }
                if (!in_array($state, array('failed', 'handed_off'), true)) {
                    throw new \InvalidArgumentException('The existing reminder policy does not permit a resend in this state');
                }
                $priorState = $state;
            }
            $confirmation = $this->repository->confirmationByBooking($bookingRequestId, true);
            if (!$confirmation) throw new \InvalidArgumentException('Confirmed introductory booking required');
            $now = gmdate('Y-m-d H:i:s');
            if (!$existing) {
                $this->repository->insertNotificationIfMissing((int) $confirmation->delivery_id, (int) $confirmation->id, 'post_intro_reminder', $now);
                $existing = $this->repository->notificationForBookingKind($bookingRequestId, 'post_intro_reminder', true);
                $priorState = 'missing';
            } else {
                $this->repository->requeueNotification((int) $existing->id, $now);
            }
            if (!$existing) throw new \RuntimeException('Reminder could not be queued');
            $notificationId = (int) $existing->id;
            $message = 'A reminder was queued. Delivery is not confirmed until transport evidence exists.';
            $this->recordCommand($bookingRequestId, $event, $key, array(
                'notification_id' => $notificationId,
                'prior_state' => $priorState,
                'result_state' => 'queued',
                'result_message' => $message,
            ), $now);
            $this->repository->commit();
            return array('state' => 'queued', 'message' => $message, 'notification_id' => $notificationId);
        } catch (\Throwable $error) {
            $this->repository->rollback();
            return $this->commandFailure($bookingRequestId, $event, $key, $error);
        }
    }

    private function idempotencyKey(string $idempotencyKey): string {
        $key = trim($idempotencyKey);
        if ($key === '') throw new \InvalidArgumentException('notification_action_idempotency_key_required');
        return $key;
    }

    /** @return array<string,mixed>|null stable prior command response, or null when no command exists. */
    private function replay(int $bookingRequestId, string $event, string $key, bool $lock): ?array {
        $row = $this->commandRow($event, $key, $lock);
        if ($row === null) return null;
        if ((int) $row->aggregate_id !== $bookingRequestId || (string) $row->event_type !== $event) {
            throw new \InvalidArgumentException('notification_action_idempotency_conflict');
        }
        $detail = json_decode((string) ($row->safe_detail ?? ''), true);
        $detail = is_array($detail) ? $detail : array();
        $notificationId = (int) ($detail['notification_id'] ?? 0);
        $state = (string) ($detail['result_state'] ?? '');
        if (!in_array($state, array('queued', 'already_queued'), true)) {
            return array(
                'state' => 'recorded',
                'message' => 'This action was recorded before transactional replay tracking was available; check the notification state before sending again.',
                'notification_id' => $notificationId,
                'replayed' => true,
                'legacy' => true,
            );
        }
        $message = trim((string) ($detail['result_message'] ?? ''));
        if ($message === '') $message = 'This action was already recorded; no duplicate notification was queued.';
        return array(
            'state' => $state,
            'message' => $message,
            'notification_id' => $notificationId,
            'replayed' => true,
        );
    }

    private function commandRow(string $event, string $key, bool $lock): ?object {
        global $wpdb;
        $digest = $this->digest($event, $key);
        $table = $wpdb->prefix . 'dzn_platform_audit_events';
        $sql = "SELECT id,aggregate_type,aggregate_id,event_type,safe_detail,idempotency_key FROM {$table} WHERE idempotency_key=%s LIMIT 1" . ($lock ? ' FOR UPDATE' : '');
        return $wpdb->get_row($wpdb->prepare($sql, $digest));
    }

    /** @param array<string,mixed> $detail */
    private function recordCommand(int $bookingRequestId, string $event, string $key, array $detail, string $now): void {
        global $wpdb;
        $digest = $this->digest($event, $key);
        $inserted = $wpdb->insert($wpdb->prefix . 'dzn_platform_audit_events', array(
            'aggregate_type' => 'booking_request',
            'aggregate_id' => $bookingRequestId,
            'event_type' => $event,
            'actor_type' => 'administrator',
            'actor_id' => (int) get_current_user_id(),
            'reason_code' => 'staff_delivery_action',
            'safe_detail' => wp_json_encode($detail),
            'idempotency_key' => $digest,
            'occurred_at' => $now,
        ));
        if ($inserted === false) {
            $lastError = (string) ($wpdb->last_error ?? '');
            $duplicate = stripos($lastError, 'duplicate') !== false
                || $this->commandRow($event, $key, false) !== null;
            if ($duplicate) throw new \RuntimeException('notification_action_duplicate_command');
            throw new \RuntimeException('Notification action audit could not be recorded');
        }
    }

    /** @return array<string,mixed> */
    private function commandFailure(int $bookingRequestId, string $event, string $key, \Throwable $error): array {
        if ($error->getMessage() === 'notification_action_duplicate_command') {
            $replay = $this->replay($bookingRequestId, $event, $key, false);
            if ($replay !== null) return $replay;
            throw new \InvalidArgumentException('notification_action_idempotency_conflict');
        }
        throw $error;
    }

    private function digest(string $event, string $key): string {
        return hash_hmac('sha256', $event . ':' . $key, wp_salt('dzn_platform_audit'));
    }

    private function eligiblePreparation(int $bookingRequestId, bool $allowExistingReminder, bool $lock = false): object {
        $prep = $this->repository->preparationByBooking($bookingRequestId, $lock);
        if (!$prep) throw new \InvalidArgumentException('No post-intro preparation exists for this request');
        if (!in_array((string) $prep->state, array('prepared', 'checkout_pending', 'payment_received'), true)) throw new \InvalidArgumentException('The continuation is not in an open decision or payment period');
        if ($prep->student_action_at !== null) throw new \InvalidArgumentException('The Student already made a decision; do not send another payment prompt');
        if ((int) ($prep->offer_id ?? 0) > 0) {
            $purchase = $this->repository->purchaseForOfferChecked((int) $prep->offer_id, $lock);
            if ($purchase) throw new \InvalidArgumentException('Verified payment already exists; no payment prompt is permitted');
        }
        if ((string) $prep->state === 'expired') throw new \InvalidArgumentException('The continuation reservation has expired');
        return $prep;
    }

    private function assertRequeueEligible(?object $notification): void {
        if ($notification === null) return;
        $code = $notification->last_error_code ?? null;
        $state = (string) ($notification->state ?? '');
        if (NotificationHandoffAmbiguity::isCode($code)) {
            throw new \InvalidArgumentException('notification_ambiguity_review_required');
        }
        if (in_array($state, array('failed', 'retryable'), true)
            && !NotificationHandoffAmbiguity::permitsManualRequeue($code, $state, (int) ($notification->attempt_count ?? 0))) {
            throw new \InvalidArgumentException('notification_ambiguity_review_required');
        }
        if ($state === 'handed_off' && !NotificationHandoffAmbiguity::hasPositiveHandoffEvidence($code)) {
            throw new \InvalidArgumentException('notification_ambiguity_review_required');
        }
    }

    private function guard(): void {
        if (!current_user_can(self::CAPABILITY)) throw new \RuntimeException('Unauthorized');
    }
}
