<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

require_once __DIR__ . '/NotificationEventRegistry.php';
require_once __DIR__ . '/NotificationConditionEvaluator.php';
require_once __DIR__ . '/NotificationRuleScheduler.php';
require_once __DIR__ . '/NotificationRuleDeliveryRepository.php';

/**
 * Business-state reconciliation for the rule engine.
 *
 * Every published event re-validates the pending deliveries that share its subject. Payments,
 * activations, reschedules and cancellations are the compensating events that make a queued
 * notification obsolete; this service applies the declarative reconciliation map so an obsolete
 * delivery is suppressed (or its reference instant recalculated) instead of being sent stale.
 */
final class NotificationRuleReconciliationService {
    /**
     * Declarative map: published event key => actions applied to pending deliveries of the
     * event's own recipient.
     *  - re_evaluate: merge the new facts into the delivery's stored snapshot and re-run its rule
     *    conditions; a now-false rule suppresses the delivery.
     *  - recalc_reference: when the delivery's schedule is reference-based and its reference field
     *    is among the new facts, recompute scheduled_for.
     *  - cancel_fact: pending deliveries whose stored facts carry a matching value for the named
     *    fact key are cancelled (lesson/booking no longer exists).
     */
    private const MAP = array(
        'payment.completed' => array('re_evaluate' => true, 'merge' => array('payment_state' => 'paid')),
        'payment.failed' => array('re_evaluate' => true, 'merge' => array('payment_state' => 'unpaid')),
        'enrolment.activated' => array('re_evaluate' => true, 'merge' => array('payment_state' => 'paid')),
        'enrolment.created' => array('re_evaluate' => true),
        'booking.rescheduled.student' => array('re_evaluate' => true, 'recalc_reference' => true),
        'lesson.rescheduled' => array('re_evaluate' => true, 'recalc_reference' => true),
        'lesson.cancelled.student' => array('cancel_fact' => 'lesson_id', 're_evaluate' => true),
        'lesson.cancelled.teacher' => array('cancel_fact' => 'lesson_id', 're_evaluate' => true),
        'booking.cancelled.teacher' => array('cancel_fact' => 'booking_id', 're_evaluate' => true),
        'term.expired' => array('re_evaluate' => true),
        'renewal.charged' => array('re_evaluate' => true),
    );

    public function __construct(
        private NotificationRuleDeliveryRepository $deliveries = new NotificationRuleDeliveryRepository(),
        private NotificationRuleRepository $rules = new NotificationRuleRepository()
    ) {
    }

    /**
     * Apply reconciliation for one published event. Runs per-affected-delivery transactions so a
     * single contention never blocks the whole batch. @return int number of deliveries changed.
     */
    public function reconcile(string $eventKey, array $facts): int {
        $actions = self::MAP[$eventKey] ?? null;
        if ($actions === null) return 0;
        $contract = NotificationEventRegistry::contract($eventKey);
        if ($contract === null) return 0;
        $audience = (string) $contract['audience'];
        $recipientKinds = array('student' => 'student', 'teacher' => 'teacher', 'admin' => 'admin');
        $recipientKind = $recipientKinds[$audience] ?? 'student';
        $recipientId = (int) ($facts[$audience . '_id'] ?? 0);
        if ($recipientId < 1) return 0;

        $changed = 0;
        $pending = $this->deliveries->pendingForRecipient($recipientKind, $recipientId);
        foreach ($pending as $delivery) {
            if ($this->applyToDelivery($delivery, $actions, $facts, $eventKey)) $changed++;
        }
        return $changed;
    }

    private function applyToDelivery(object $delivery, array $actions, array $facts, string $triggeringEventKey): bool {
        $deliveryId = (int) $delivery->id;
        try {
            $this->deliveries->begin();
            $row = $this->deliveries->delivery($deliveryId, true);
            if ($row === null || !in_array((string) $row->state, array('scheduled', 'queued'), true)) {
                $this->deliveries->commit();
                return false;
            }
            $stored = $this->decodeFacts((string) $row->facts_snapshot);
            $version = $this->rules->version((int) $row->version_id);

            if (!empty($actions['cancel_fact'])) {
                $factKey = (string) $actions['cancel_fact'];
                if (array_key_exists($factKey, $facts) && array_key_exists($factKey, $stored) && (string) $stored[$factKey] === (string) $facts[$factKey]) {
                    $now = gmdate('Y-m-d H:i:s');
                    $this->deliveries->updateDeliveryState($deliveryId, (int) $row->delivery_version, 'cancelled', array('last_error_code' => $this->reasonOf($factKey)), $now);
                    $this->deliveries->insertLog(array('delivery_id' => $deliveryId, 'event_key' => (string) $row->event_key, 'level' => 'info', 'code' => 'cancelled', 'detail' => 'obsolete after ' . $this->reasonOf($factKey), 'created_at' => $now));
                    $this->deliveries->commit();
                    return true;
                }
            }

            $changed = false;
            if (!empty($actions['re_evaluate']) && $version !== null) {
                $merged = array_merge($stored, $facts, (array) ($actions['merge'] ?? array()));
                $tree = $this->decodeJson((string) $version->condition_tree);
                $fields = NotificationEventRegistry::conditionFields((string) $row->event_key);
                if (!NotificationConditionEvaluator::evaluate($tree, $fields, $merged)) {
                    $now = gmdate('Y-m-d H:i:s');
                    $this->deliveries->updateDeliveryState($deliveryId, (int) $row->delivery_version, 'suppressed', array('last_error_code' => 'obsolete_after_' . $triggeringEventKey), $now);
                    $this->deliveries->insertLog(array('delivery_id' => $deliveryId, 'event_key' => (string) $row->event_key, 'level' => 'info', 'code' => 'suppressed', 'detail' => 'conditions no longer satisfied', 'created_at' => $now));
                    $this->deliveries->commit();
                    return true;
                }
                $changed = true;
            }

            if (!empty($actions['recalc_reference']) && $version !== null) {
                $schedule = $this->decodeJson((string) $version->schedule_config);
                $referenceField = (string) ($schedule['reference_field'] ?? '');
                if (($schedule['mode'] ?? '') === 'reference' && $referenceField !== '' && array_key_exists($referenceField, $facts) && array_key_exists($referenceField, $stored) && (string) $facts[$referenceField] !== (string) $stored[$referenceField]) {
                    $merged = array_merge($stored, $facts, (array) ($actions['merge'] ?? array()));
                    $resolved = NotificationRuleScheduler::resolve($schedule, $merged, (string) $row->observed_at, (string) ($row->timezone ?: 'UTC'));
                    if ($resolved['ok'] && !empty($resolved['scheduled_for']) && $resolved['scheduled_for'] !== (string) $row->scheduled_for) {
                        $this->deliveries->updateDelivery((int) $row->id, array('scheduled_for' => $resolved['scheduled_for'], 'facts_snapshot' => $this->encodeFacts($merged)));
                        $this->deliveries->insertLog(array('delivery_id' => $deliveryId, 'event_key' => (string) $row->event_key, 'level' => 'info', 'code' => 'rescheduled', 'detail' => $referenceField . ' changed', 'created_at' => gmdate('Y-m-d H:i:s')));
                        $changed = true;
                    }
                }
            }
            $this->deliveries->commit();
            return $changed;
        } catch (\Throwable $e) {
            $this->deliveries->rollback();
            return false;
        }
    }

    private function reasonOf(string $factKey): string {
        return $factKey === 'lesson_id' ? 'lesson_cancelled' : 'booking_cancelled';
    }

    private function decodeFacts(string $json): array {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : array();
    }
    private function decodeJson(string $json): array {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : array();
    }
    private function encodeFacts(array $facts): string {
        return (string) json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
