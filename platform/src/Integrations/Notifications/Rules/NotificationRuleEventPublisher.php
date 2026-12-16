<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

use Delnavazan\Platform\Core\Application\NotificationSupport;

require_once __DIR__ . '/../../../Core/Application/NotificationSupport.php';
require_once __DIR__ . '/NotificationEventRegistry.php';
require_once __DIR__ . '/NotificationRuleDeliveryRepository.php';

/**
 * The inbound seam of the rule engine: a durable outbox for published domain events.
 *
 * Domain services publish AFTER their transaction commits (or pass withinTransaction=true when the
 * call already sits inside the aggregate transaction, which is safe because the outbox row commits
 * atomically with the business state). The unique idempotency key is the only duplicate arbiter, so
 * a repeated publication is a no-op, never a second delivery.
 */
final class NotificationRuleEventPublisher {
    public function __construct(private NotificationRuleDeliveryRepository $repository = new NotificationRuleDeliveryRepository()) {
    }

    /**
     * Publish one domain event into the rule-engine outbox.
     *
     * @param array $payload flat map: typed facts for conditions plus variable values for copy.
     * @return int outbox row id (0 when the event is unknown or the publication was a duplicate)
     */
    public function publish(string $eventKey, string $subjectKind, int $subjectId, array $payload, string $idempotencyKey, bool $withinTransaction = false): int {
        if (!NotificationEventRegistry::has($eventKey)) return 0;
        $facts = $this->normaliseFacts($eventKey, $payload);
        $now = gmdate('Y-m-d H:i:s');
        $key = hash_hmac('sha256', 'rule_event:' . $idempotencyKey, NotificationSupport::salt());
        try {
            return $this->repository->insertEvent(array(
                'uid' => NotificationSupport::uid(),
                'event_key' => $eventKey,
                'subject_kind' => $subjectKind,
                'subject_id' => $subjectId,
                'payload' => (string) json_encode(array('facts' => $facts), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'idempotency_key' => $key,
                'state' => 'pending',
                'observed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ));
        } catch (\Throwable $e) {
            if (($this->repository->duplicate($e)) === 'idempotency_key') return 0;
            throw $e;
        }
    }

    /** In-transaction publication: the caller's transaction owns atomicity. */
    public function publishWithinTransaction(string $eventKey, string $subjectKind, int $subjectId, array $payload, string $idempotencyKey): int {
        return $this->publish($eventKey, $subjectKind, $subjectId, $payload, $idempotencyKey, true);
    }

    /** Static convenience wrapper for one-line call sites. */
    public static function dispatch(string $eventKey, string $subjectKind, int $subjectId, array $payload, string $idempotencyKey, bool $withinTransaction = false): int {
        return (new self())->publish($eventKey, $subjectKind, $subjectId, $payload, $idempotencyKey, $withinTransaction);
    }

    /**
     * Keep the facts the event contract declares for conditions, plus the variable values copy needs.
     * Condition evaluation allowlists fact names separately, so a publisher typo can never smuggle an
     * untyped field into condition evaluation; copy reads only event-declared variable codes.
     */
    private function normaliseFacts(string $eventKey, array $payload): array {
        $contract = NotificationEventRegistry::contract($eventKey);
        $allowed = array();
        foreach ((array) ($contract['condition_fields'] ?? array()) as $name => $_) $allowed[$name] = true;
        foreach ((array) ($contract['variables'] ?? array()) as $name) $allowed[$name] = true;
        $facts = array();
        foreach ($payload as $key => $value) {
            if (is_string($key) && isset($allowed[$key])) $facts[$key] = $value;
        }
        return $facts;
    }
}
