<?php
/** Pure unit coverage for the paid-intro payment obligation and provider-event rules. */
namespace Delnavazan\Platform\Integrations {
    final class BookingCalendarProjectionService {
        public array $dispatched = array();
        public function dispatch(int $confirmationId): array { $this->dispatched[] = $confirmationId; return array('confirmation_id' => $confirmationId, 'state' => 'retryable'); }
    }
}
namespace Delnavazan\Platform\Core\Application {
    final class ExceptionService {
        public static bool $fail = false;
        public static array $records = [];
        public function recordTrusted(array $input): int {
            if (self::$fail) throw new \RuntimeException('simulated_exception_persistence_failure');
            $key = implode('|', array(
                (string) ($input['exception_type'] ?? ''),
                (string) ($input['entity_type'] ?? ''),
                (string) ($input['entity_id'] ?? ''),
                (string) ($input['fingerprint_key'] ?? ''),
            ));
            if (!isset(self::$records[$key])) self::$records[$key] = array('input' => $input, 'count' => 0);
            self::$records[$key]['count']++;
            return count(self::$records);
        }
    }
    final class PortalNotificationRecorder {
        public static array $alerts = array();
        public static function admin(string $eventKey, string $sourceKind, int $sourceId, array $variables = array(), ?string $linkUrl = null): ?int {
            $key = $eventKey . '|' . $sourceKind . '|' . $sourceId;
            if (isset(self::$alerts[$key])) return null;
            self::$alerts[$key] = array('event_key' => $eventKey, 'source_kind' => $sourceKind, 'source_id' => $sourceId, 'variables' => $variables, 'link' => $linkUrl);
            return count(self::$alerts);
        }
    }
}
namespace {
    function get_current_user_id(): int { return 1; }
    function current_user_can(string $capability): bool { return in_array($capability, array('dzn_manage_payment_execution','dzn_view_payment_execution_authority','dzn_ingest_commercial_payment_evidence'), true); }
    function wp_salt(string $scheme = 'auth'): string { return 'intro-payment-unit-test-key-material'; }
    function wp_json_encode($value, int $flags = 0) { return json_encode($value, $flags); }
    function do_action(string $hook, ...$args): void { $GLOBALS['intro_unit_hooks'][] = array($hook, $args); }

    require_once dirname(__DIR__) . '/src/Core/Support/Identifier.php';
    require_once dirname(__DIR__) . '/src/Core/Application/PaymentProvenance.php';
    require_once dirname(__DIR__) . '/src/Core/Application/PaymentExecution/PaymentExecutionIdempotency.php';
    require_once dirname(__DIR__) . '/src/Core/Application/PaymentExecution/PaymentExecutionSupport.php';
    require_once dirname(__DIR__) . '/src/Core/Application/PaymentExecution/StripeProviderMode.php';
    require_once dirname(__DIR__) . '/src/Core/Application/ProviderReferenceVault.php';
    require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/IntroPaymentRepository.php';
    require_once dirname(__DIR__) . '/src/Core/Application/Finance/Intro/IntroPaymentService.php';
    require_once dirname(__DIR__) . '/src/Core/Application/Finance/Intro/IntroCheckoutReconciliationService.php';

    class IntroPaymentFakeRepository extends \Delnavazan\Platform\Core\Infrastructure\Repository\IntroPaymentRepository {
        public array $obligations = array();
        public array $events = array();
        public array $commands = array();
        public array $auditRows = array();
        public int $nextId = 1;
        public function __construct() {}
        public function begin(): void {}
        public function commit(): void {}
        public function rollback(): void {}
        public function auditByDigest(string $digest): ?object { foreach ($this->auditRows as $row) if (hash_equals((string) ($row['idempotency_key'] ?? ''), $digest)) return (object) $row; return null; }
        public function insertAudit(array $data): int { $this->auditRows[] = $data; return count($this->auditRows); }
        public function obligationByBookingRequest(int $bookingRequestId, bool $lock = false): ?object { foreach ($this->obligations as $row) if ((int) $row->booking_request_id === $bookingRequestId) return $row; return null; }
        public function obligationByReference(string $digest, bool $lock = false): ?object { foreach ($this->obligations as $row) if (hash_equals((string) $row->reference_digest, $digest)) return $row; return null; }
        public function obligationByUid(string $uid, bool $lock = false): ?object { foreach ($this->obligations as $row) if ((string) $row->uid === $uid) return $row; return null; }
        public function obligation(int $id, bool $lock = false): ?object { return $this->obligations[$id] ?? null; }
        public function insertObligation(array $data): int { $id = $this->nextId++; $data['id'] = $id; $this->obligations[$id] = (object) $data; return $id; }
        public function updateObligation(int $id, int $expectedVersion, array $changes): void { $row = $this->obligations[$id] ?? null; if (!$row || (int) $row->version !== $expectedVersion) throw new RuntimeException('version mismatch'); foreach ($changes as $key => $value) $row->{$key} = $value; $row->version = $expectedVersion + 1; }
        public function command(string $digest): ?object { return $this->commands[$digest] ?? null; }
        public function insertCommand(array $data): int { $this->commands[$data['command_key_digest']] = (object) $data; return count($this->commands); }
        public function eventFor(string $providerKey, string $eventReferenceDigest): ?object { foreach ($this->events as $row) if ((string) $row->provider_key === $providerKey && hash_equals((string) $row->provider_event_reference_digest, $eventReferenceDigest)) return $row; return null; }
        public function insertEvent(array $data): int { $id = $this->nextId++; $data['id'] = $id; $this->events[$id] = (object) $data; return $id; }
        public bool $failHistoryRead = false;
        public bool $readFailed = false;
        public function lastReadFailed(): bool { return $this->readFailed; }
        public function eventsFor(int $obligationId): array { if ($this->failHistoryRead) throw new RuntimeException('intro_payment_history_read_failed'); $rows = array(); foreach ($this->events as $row) if ((int) ($row->intro_obligation_id ?? 0) === $obligationId) $rows[] = $row; return $rows; }
        public function activeSession(int $obligationId, bool $lock = false): ?object { return null; }
        public function closeSession(int $id, string $state, string $reason, string $at): void {}
        public array $confirmations = array();
        public function confirmation(int $id, bool $lock = false): ?object { return $this->confirmations[$id] ?? null; }
    }

    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
    $repository = new IntroPaymentFakeRepository();
    $operatorRecords = array();
    $service = new \Delnavazan\Platform\Core\Application\Finance\Intro\IntroPaymentService(
        $repository,
        null,
        null,
        static function (int $requestId, string $reason, string $detail, int $obligationId) use (&$operatorRecords): void {
            $operatorRecords[] = array('request_id' => $requestId, 'reason' => $reason, 'detail' => $detail, 'obligation_id' => $obligationId);
        }
    );
    $context = array('booking_request_id' => 11, 'confirmation_id' => 22, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000);
    $created = $service->ensureObligation($context, 'intro-unit-create');
    $assert($created['created'] === true && $created['amount_minor'] === 4000 && $created['state'] === 'pending', 'Paid intro must create one pending obligation.');
    $again = $service->ensureObligation($context, 'intro-unit-create-2');
    $assert($again['created'] === false && $again['obligation_id'] === $created['obligation_id'], 'Duplicate obligation creation must converge.');
    $assert(count($repository->obligations) === 1, 'Duplicate booking/confirmation must not create a second obligation.');
    $reference = (string) $repository->obligations[$created['obligation_id']]->reference_code;
    $assert($service->isIntroReference($reference), 'The generated intro reference must be recognised by webhook intake.');

    $mismatch = $service->recordProviderEvent(array('reference' => $reference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroMismatch1', 'event_kind' => 'payment_succeeded', 'amount_minor' => 1, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($mismatch['accepted'] === false && $mismatch['reason'] === 'intro_payment_amount_mismatch', 'A wrong amount must be rejected, never mark paid.');
    $assert((string) $repository->obligations[$created['obligation_id']]->state === 'pending', 'Rejected amount must leave the obligation pending.');
    $assert(count($operatorRecords) === 1 && $operatorRecords[0]['reason'] === 'intro_payment_amount_mismatch' && $operatorRecords[0]['request_id'] === 11 && $operatorRecords[0]['obligation_id'] === $created['obligation_id'], 'A captured amount mismatch must leave one operator-visible record naming the obligation and the reason.');
    $assert(str_contains($operatorRecords[0]['detail'], 'kind=payment_succeeded') && str_contains($operatorRecords[0]['detail'], 'amount_minor=1'), 'The operator record must carry the fact that was refused, never a bare count.');

    $failed = $service->recordProviderEvent(array('reference' => $reference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroFailed1', 'event_kind' => 'payment_failed', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($failed['accepted'] === true, 'A verified failed payment event is recorded.');
    $assert((string) $repository->obligations[$created['obligation_id']]->failure_reason_code === 'payment_failed', 'Failed payment must be visible without marking paid.');
    $assert((string) $repository->obligations[$created['obligation_id']]->state === 'pending', 'Failed payment must remain retryable.');
    $duplicate = $service->recordProviderEvent(array('reference' => $reference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroFailed1', 'event_kind' => 'payment_failed', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($duplicate['idempotent'] === true && count($repository->events) === 2, 'A duplicate webhook event must not append another event.');

    // A verified payment after the obligation closed is rejected, but finance must see the
    // internal operational exception. The retired admin catalogue event must not be emitted.
    $repository->obligations[$created['obligation_id']]->state = 'expired';
    $afterExpiry = $service->recordProviderEvent(array('reference' => $reference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroAfterExpiry1', 'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($afterExpiry['accepted'] === false && $afterExpiry['reason'] === 'intro_payment_state_conflict', 'A payment after expiry must be rejected without moving the obligation.');
    $assert((string) $repository->obligations[$created['obligation_id']]->state === 'expired', 'The closed obligation must stay closed.');
    $assert(\Delnavazan\Platform\Core\Application\PortalNotificationRecorder::$alerts === array(), 'A captured payment after closure must not emit the removed notification-catalogue event.');
    $assert(end($operatorRecords)['reason'] === 'intro_payment_state_conflict' && end($operatorRecords)['request_id'] === 11 && end($operatorRecords)['obligation_id'] === $created['obligation_id'], 'The rejected captured payment must leave an internal finance exception identifying the request and obligation.');
    $replay = $service->recordProviderEvent(array('reference' => $reference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroAfterExpiry1', 'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($replay['idempotent'] === true && \Delnavazan\Platform\Core\Application\PortalNotificationRecorder::$alerts === array(), 'A webhook retry must remain idempotent and must not emit a catalogue notification.');
    $assert(end($operatorRecords)['reason'] === 'intro_payment_state_conflict', 'The rejected captured payment must also leave an operator exception, on the retry as on the first delivery.');

    // ---------------------------------------------------------------- cumulative refunds
    $second = $service->ensureObligation(array('booking_request_id' => 12, 'confirmation_id' => 23, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000), 'intro-unit-refund');
    $refundReference = (string) $repository->obligations[$second['obligation_id']]->reference_code;
    $paid = $service->recordProviderEvent(array('reference' => $refundReference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroPaid2', 'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($paid['accepted'] === true && (string) $repository->obligations[$second['obligation_id']]->state === 'paid', 'A verified success must settle the obligation before any refund is judged.');

    $partial = $service->recordProviderEvent(array('reference' => $refundReference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund2A', 'refund_reference' => 're_IntroRefund2A', 'event_kind' => 'refund_recorded', 'amount_minor' => 1000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($partial['accepted'] === true, 'A partial refund is accepted evidence.');
    $assert((string) $repository->obligations[$second['obligation_id']]->state === 'paid', 'A partial refund must not claim the payment was fully refunded.');
    $assert((int) $repository->obligations[$second['obligation_id']]->refunded_amount_minor === 1000, 'A partial refund must record its cumulative refunded amount.');
    $assert($repository->obligations[$second['obligation_id']]->refunded_at === null, 'A partial refund must not stamp a full refund instant.');

    $partialDelivery = $service->recordProviderEvent(array('reference' => $refundReference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund2A2', 'refund_reference' => 're_IntroRefund2A', 'event_kind' => 'refund_recorded', 'amount_minor' => 1000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($partialDelivery['idempotent'] === true, 'The second delivery of one refund object must be idempotent even when its event id differs.');
    $assert((int) $repository->obligations[$second['obligation_id']]->refunded_amount_minor === 1000, 'A re-delivered refund object must never be counted twice.');

    $more = $service->recordProviderEvent(array('reference' => $refundReference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund2B', 'refund_reference' => 're_IntroRefund2B', 'event_kind' => 'refund_recorded', 'amount_minor' => 1500, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($more['accepted'] === true && (int) $repository->obligations[$second['obligation_id']]->refunded_amount_minor === 2500, 'Successive partial refunds must accumulate.');

    $over = $service->recordProviderEvent(array('reference' => $refundReference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund2C', 'refund_reference' => 're_IntroRefund2C', 'event_kind' => 'refund_recorded', 'amount_minor' => 1600, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($over['accepted'] === false && $over['reason'] === 'intro_payment_refund_exceeds_amount', 'A refund above the remaining captured amount must be refused.');
    $assert((int) $repository->obligations[$second['obligation_id']]->refunded_amount_minor === 2500 && (string) $repository->obligations[$second['obligation_id']]->state === 'paid', 'A refused over-refund must leave the recorded amount and state untouched.');
    $assert(end($operatorRecords)['reason'] === 'intro_payment_refund_exceeds_amount', 'A refused refund must reach the operator, not only the evidence table.');

    // A failed event against a paid obligation is a conflict, never an accepted fact.
    $failedAgainstPaid = $service->recordProviderEvent(array('reference' => $refundReference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroFailed2', 'event_kind' => 'payment_failed', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($failedAgainstPaid['accepted'] === false && $failedAgainstPaid['reason'] === 'intro_payment_state_conflict', 'A failed event against a paid obligation must be refused.');
    $assert((string) $repository->obligations[$second['obligation_id']]->state === 'paid' && $repository->obligations[$second['obligation_id']]->failure_reason_code === null, 'The paid obligation must not be rewritten by a failed event.');
    $assert(end($operatorRecords)['reason'] === 'intro_payment_state_conflict' && str_contains(end($operatorRecords)['detail'], 'kind=payment_failed'), 'A failed-versus-paid conflict must be visible to the operator.');

    $full = $service->recordProviderEvent(array('reference' => $refundReference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund2D', 'refund_reference' => 're_IntroRefund2D', 'event_kind' => 'refund_recorded', 'amount_minor' => 1500, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($full['accepted'] === true && (string) $repository->obligations[$second['obligation_id']]->state === 'refunded', 'Refunds that cover the captured amount must close the obligation as refunded.');
    $assert((int) $repository->obligations[$second['obligation_id']]->refunded_amount_minor === 4000 && $repository->obligations[$second['obligation_id']]->refunded_at !== null, 'A fully refunded obligation must record its full amount and the refund instant.');

    // ---------------------------------------------------------------- out-of-order refund and chargeback exposure
    $third = $service->ensureObligation(array('booking_request_id' => 1013, 'confirmation_id' => 1024, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 3000), 'intro-unit-deferred-refund');
    $thirdRef = (string) $repository->obligations[$third['obligation_id']]->reference_code;
    $earlyRefund = $service->recordProviderEvent(array('reference' => $thirdRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroEarlyRefund1', 'refund_reference' => 're_IntroEarlyRefund1', 'event_kind' => 'refund_recorded', 'amount_minor' => 1000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($earlyRefund['accepted'] === true && $earlyRefund['reason'] === 'refund_awaiting_settlement', 'A verified refund before payment must be retained as deferred evidence');
    $assert((string) $repository->obligations[$third['obligation_id']]->state === 'pending' && (int) ($repository->obligations[$third['obligation_id']]->refunded_amount_minor ?? 0) === 0, 'A deferred refund must not move an unpaid obligation');
    $thirdPaid = $service->recordProviderEvent(array('reference' => $thirdRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroPaid3', 'event_kind' => 'payment_succeeded', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($thirdPaid['accepted'] === true && (string) $repository->obligations[$third['obligation_id']]->state === 'paid', 'Payment success must settle the obligation before applying the retained refund');
    $assert((int) $repository->obligations[$third['obligation_id']]->refunded_amount_minor === 1000, 'The retained refund must be re-evaluated exactly once after settlement');
    $deferredEvents = 0; $reconciledEvents = 0;
    foreach ($repository->eventsFor($third['obligation_id']) as $event) {
        if ((string) $event->result_state === 'deferred') $deferredEvents++;
        if ((string) $event->result_state === 'accepted' && (string) $event->reason_code === 'reconciled_after_settlement') $reconciledEvents++;
    }
    $assert($deferredEvents === 1 && $reconciledEvents === 1, 'The deferred refund must stay traceable and converge once after payment');
    $fourth = $service->ensureObligation(array('booking_request_id' => 1014, 'confirmation_id' => 1025, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000), 'intro-unit-chargeback-cap');
    $fourthRef = (string) $repository->obligations[$fourth['obligation_id']]->reference_code;
    $assert($service->recordProviderEvent(array('reference' => $fourthRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroPaid4', 'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'))['accepted'] === true, 'The fourth intro obligation must settle first');
    $cbTime = gmdate('Y-m-d H:i:s', time() - 20);
    $cb = $service->recordProviderEvent(array('reference' => $fourthRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroChargeback4', 'refund_reference' => 'dp_IntroChargeback4', 'event_kind' => 'chargeback_recorded', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => $cbTime, 'provider_transition_at' => $cbTime, 'provider_mode' => 'live'));
    $assert($cb['accepted'] === true, 'An accepted intro chargeback must be recorded as an authoritative exposure fact');
    $overIntroRefund = $service->recordProviderEvent(array('reference' => $fourthRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund4Over', 'refund_reference' => 're_IntroRefund4Over', 'event_kind' => 'refund_recorded', 'amount_minor' => 1500, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($overIntroRefund['accepted'] === false && $overIntroRefund['reason'] === 'intro_payment_refund_exceeds_amount', 'A refund above the remaining intro exposure after an accepted chargeback must be refused');
    $okIntroRefund = $service->recordProviderEvent(array('reference' => $fourthRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund4Ok', 'refund_reference' => 're_IntroRefund4Ok', 'event_kind' => 'refund_recorded', 'amount_minor' => 1000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($okIntroRefund['accepted'] === true && (int) $repository->obligations[$fourth['obligation_id']]->refunded_amount_minor === 1000, 'A refund within the remaining intro exposure after chargeback must still be accepted');

    // ---------------------------------------------------------------- per-dispute lifecycle exposure
    $paidTenThousand = static function (array $context, string $key) use ($service, $assert): array {
        $created = $service->ensureObligation($context, $key);
        $reference = (string) $created['reference'];
        $paid = $service->recordProviderEvent(array('reference' => $reference, 'provider_key' => 'stripe', 'event_reference' => 'evt_Paid' . substr(hash('sha256', $key), 0, 20), 'event_kind' => 'payment_succeeded', 'amount_minor' => 10000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
        $assert($paid['accepted'] === true, 'A ten-thousand intro obligation must settle: ' . $key);
        return array('id' => (int) $created['obligation_id'], 'ref' => $reference);
    };
    // Duplicate loss deliveries for one dispute count once.
    $fifth = $paidTenThousand(array('booking_request_id' => 1015, 'confirmation_id' => 1026, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 10000), 'intro-unit-dispute-dup-loss');
    $lossTime = gmdate('Y-m-d H:i:s', time() - 120);
    $lossDupTime = gmdate('Y-m-d H:i:s', time() - 110);
    $lossOne = $service->recordProviderEvent(array('reference' => $fifth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroLoss5A', 'refund_reference' => 'dp_IntroDispute5', 'event_kind' => 'chargeback_recorded', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => $lossTime, 'provider_transition_at' => $lossTime, 'provider_mode' => 'live'));
    $lossTwo = $service->recordProviderEvent(array('reference' => $fifth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroLoss5B', 'refund_reference' => 'dp_IntroDispute5', 'event_kind' => 'chargeback_recorded', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => $lossTime, 'provider_transition_at' => $lossDupTime, 'provider_mode' => 'live'));
    $assert($lossOne['accepted'] === true && $lossTwo['accepted'] === true, 'Duplicate loss deliveries for the same dispute must remain durable and accepted.');
    $refundSixThousand = $service->recordProviderEvent(array('reference' => $fifth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund5', 'refund_reference' => 're_IntroRefund5', 'event_kind' => 'refund_recorded', 'amount_minor' => 6000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($refundSixThousand['accepted'] === true && (int) $repository->obligations[$fifth['id']]->refunded_amount_minor === 6000, 'Duplicate loss events for one dispute must count that dispute exposure once (4000), leaving 6000 refundable.');
    // Duplicate reversal events for one dispute do not erase another dispute's exposure.
    $sixth = $paidTenThousand(array('booking_request_id' => 1016, 'confirmation_id' => 1027, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 10000), 'intro-unit-dispute-two-groups');
    $service->recordProviderEvent(array('reference' => $sixth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroLoss6A', 'refund_reference' => 'dp_IntroDispute6A', 'event_kind' => 'chargeback_recorded', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s', time() - 200), 'provider_transition_at' => gmdate('Y-m-d H:i:s', time() - 200), 'provider_mode' => 'live'));
    $service->recordProviderEvent(array('reference' => $sixth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroLoss6B', 'refund_reference' => 'dp_IntroDispute6B', 'event_kind' => 'chargeback_recorded', 'amount_minor' => 2000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s', time() - 190), 'provider_transition_at' => gmdate('Y-m-d H:i:s', time() - 190), 'provider_mode' => 'live'));
    $rev6A1 = $service->recordProviderEvent(array('reference' => $sixth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRev6A1', 'refund_reference' => 'dp_IntroDispute6A', 'event_kind' => 'chargeback_reversed', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s', time() - 180), 'provider_transition_at' => gmdate('Y-m-d H:i:s', time() - 180), 'provider_mode' => 'live'));
    $rev6A2 = $service->recordProviderEvent(array('reference' => $sixth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRev6A2', 'refund_reference' => 'dp_IntroDispute6A', 'event_kind' => 'chargeback_reversed', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s', time() - 170), 'provider_transition_at' => gmdate('Y-m-d H:i:s', time() - 170), 'provider_mode' => 'live'));
    $assert($rev6A1['accepted'] === true && $rev6A2['accepted'] === true, 'Reversal deliveries for one dispute must be recorded durably.');
    $refundEightThousand = $service->recordProviderEvent(array('reference' => $sixth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund6', 'refund_reference' => 're_IntroRefund6', 'event_kind' => 'refund_recorded', 'amount_minor' => 8000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($refundEightThousand['accepted'] === true, 'Duplicate reversal deliveries must not erase exposure from another dispute (2000 remains, leaving 8000 refundable).');
    // Wrong-currency or wrong-amount reversal deliveries are rejected and leave exposure intact.
    $seventh = $paidTenThousand(array('booking_request_id' => 1017, 'confirmation_id' => 1028, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 10000), 'intro-unit-dispute-reversal-validation');
    $service->recordProviderEvent(array('reference' => $seventh['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroLoss7', 'refund_reference' => 'dp_IntroDispute7', 'event_kind' => 'chargeback_recorded', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s', time() - 100), 'provider_transition_at' => gmdate('Y-m-d H:i:s', time() - 100), 'provider_mode' => 'live'));
    $wrongCurrencyReverse = $service->recordProviderEvent(array('reference' => $seventh['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRev7Currency', 'refund_reference' => 'dp_IntroDispute7', 'event_kind' => 'chargeback_reversed', 'amount_minor' => 3000, 'currency' => 'USD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s', time() - 90), 'provider_transition_at' => gmdate('Y-m-d H:i:s', time() - 90), 'provider_mode' => 'live'));
    $assert($wrongCurrencyReverse['accepted'] === false && $wrongCurrencyReverse['reason'] === 'intro_payment_currency_mismatch', 'A wrong-currency reversal must be rejected, never applied to the exposure arithmetic.');
    $wrongAmountReverse = $service->recordProviderEvent(array('reference' => $seventh['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRev7Amount', 'refund_reference' => 'dp_IntroDispute7', 'event_kind' => 'chargeback_reversed', 'amount_minor' => 2500, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s', time() - 80), 'provider_transition_at' => gmdate('Y-m-d H:i:s', time() - 80), 'provider_mode' => 'live'));
    $assert($wrongAmountReverse['accepted'] === true, 'A differing-amount reversal remains a visible provider transition; exposure is resolved conservatively across transitions.');
    $overAfterBadReversals = $service->recordProviderEvent(array('reference' => $seventh['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund7Over', 'refund_reference' => 're_IntroRefund7Over', 'event_kind' => 'refund_recorded', 'amount_minor' => 7001, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($overAfterBadReversals['accepted'] === false && $overAfterBadReversals['reason'] === 'intro_payment_refund_exceeds_amount', 'Rejected reversals must not reduce the 3000 dispute exposure.');
    $okAfterBadReversals = $service->recordProviderEvent(array('reference' => $seventh['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund7Ok', 'refund_reference' => 're_IntroRefund7Ok', 'event_kind' => 'refund_recorded', 'amount_minor' => 7000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($okAfterBadReversals['accepted'] === true && (int) $repository->obligations[$seventh['id']]->refunded_amount_minor === 7000, 'A refund within the remaining exposure after rejected reversals must still be accepted.');
    // Unequal-amount loss/reversal pairs retain the largest recorded loss regardless of delivery order.
    $tLoss = gmdate('Y-m-d H:i:s', time() - 110);
    $tRev = gmdate('Y-m-d H:i:s', time() - 105);
    $eleventh = $paidTenThousand(array('booking_request_id' => 1021, 'confirmation_id' => 1032, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 10000), 'intro-unit-unequal-reversal-first');
    $uRev1 = $service->recordProviderEvent(array('reference' => $eleventh['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroUnequal11Rev', 'refund_reference' => 'dp_IntroDispute11', 'event_kind' => 'chargeback_reversed', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => $tRev, 'provider_transition_at' => $tRev, 'provider_mode' => 'live'));
    $uLoss1 = $service->recordProviderEvent(array('reference' => $eleventh['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroUnequal11Loss', 'refund_reference' => 'dp_IntroDispute11', 'event_kind' => 'chargeback_recorded', 'amount_minor' => 6000, 'currency' => 'AUD', 'provider_occurred_at' => $tLoss, 'provider_transition_at' => $tLoss, 'provider_mode' => 'live'));
    $assert($uRev1['accepted'] === true && $uLoss1['accepted'] === true, 'Unequal-amount intro dispute transitions must both be recorded.');
    $uOver1 = $service->recordProviderEvent(array('reference' => $eleventh['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroUnequal11Over', 'refund_reference' => 're_IntroUnequal11Over', 'event_kind' => 'refund_recorded', 'amount_minor' => 4001, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($uOver1['accepted'] === false && $uOver1['reason'] === 'intro_payment_refund_exceeds_amount', 'Unequal-amount reversal-first must conservatively expose the 6000 recorded loss.');
    $uOk1 = $service->recordProviderEvent(array('reference' => $eleventh['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroUnequal11Ok', 'refund_reference' => 're_IntroUnequal11Ok', 'event_kind' => 'refund_recorded', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($uOk1['accepted'] === true, 'A refund within the conservatively exposed 6000 must be accepted.');
    $twelfth = $paidTenThousand(array('booking_request_id' => 1022, 'confirmation_id' => 1033, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 10000), 'intro-unit-unequal-loss-first');
    $uLoss2 = $service->recordProviderEvent(array('reference' => $twelfth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroUnequal12Loss', 'refund_reference' => 'dp_IntroDispute12', 'event_kind' => 'chargeback_recorded', 'amount_minor' => 6000, 'currency' => 'AUD', 'provider_occurred_at' => $tLoss, 'provider_transition_at' => $tLoss, 'provider_mode' => 'live'));
    $uRev2 = $service->recordProviderEvent(array('reference' => $twelfth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroUnequal12Rev', 'refund_reference' => 'dp_IntroDispute12', 'event_kind' => 'chargeback_reversed', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => $tRev, 'provider_transition_at' => $tRev, 'provider_mode' => 'live'));
    $assert($uLoss2['accepted'] === true && $uRev2['accepted'] === true, 'Unequal-amount loss-first transitions must both be recorded.');
    $uOver2 = $service->recordProviderEvent(array('reference' => $twelfth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroUnequal12Over', 'refund_reference' => 're_IntroUnequal12Over', 'event_kind' => 'refund_recorded', 'amount_minor' => 4001, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($uOver2['accepted'] === false && $uOver2['reason'] === 'intro_payment_refund_exceeds_amount', 'Unequal-amount loss-first must conservatively expose the 6000 recorded loss independent of order.');
    $uOk2 = $service->recordProviderEvent(array('reference' => $twelfth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroUnequal12Ok', 'refund_reference' => 're_IntroUnequal12Ok', 'event_kind' => 'refund_recorded', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($uOk2['accepted'] === true, 'A refund within remaining exposure must be accepted for loss-first unequal amounts.');

    // An invalid rejected reversal must not constrain a later valid loss for the same dispute.
    $eighth = $paidTenThousand(array('booking_request_id' => 1018, 'confirmation_id' => 1029, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 10000), 'intro-unit-rejected-reversal-first');
    $badFirstReversal = $service->recordProviderEvent(array('reference' => $eighth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroBadRev8', 'refund_reference' => 'dp_IntroDispute8', 'event_kind' => 'chargeback_reversed', 'amount_minor' => 3000, 'currency' => 'USD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s', time() - 150), 'provider_transition_at' => gmdate('Y-m-d H:i:s', time() - 150), 'provider_mode' => 'live'));
    $assert($badFirstReversal['accepted'] === false && $badFirstReversal['reason'] === 'intro_payment_currency_mismatch', 'An invalid reversal observation must be rejected.');
    $validLossAfterBad = $service->recordProviderEvent(array('reference' => $eighth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroLoss8', 'refund_reference' => 'dp_IntroDispute8', 'event_kind' => 'chargeback_recorded', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s', time() - 140), 'provider_transition_at' => gmdate('Y-m-d H:i:s', time() - 140), 'provider_mode' => 'live'));
    $assert($validLossAfterBad['accepted'] === true, 'A rejected earlier dispute observation must not reject a later valid loss.');
    $overAfterBad = $service->recordProviderEvent(array('reference' => $eighth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund8Over', 'refund_reference' => 're_IntroRefund8Over', 'event_kind' => 'refund_recorded', 'amount_minor' => 7001, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($overAfterBad['accepted'] === false && $overAfterBad['reason'] === 'intro_payment_refund_exceeds_amount', 'The valid loss after a rejected observation must still count toward exposure.');
    // Contradictory same-timestamp terminal transitions are order-independent and conservatively keep exposure.
    $contradictionTime = gmdate('Y-m-d H:i:s', time() - 60);
    $ninth = $paidTenThousand(array('booking_request_id' => 1019, 'confirmation_id' => 1030, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 10000), 'intro-unit-same-time-loss-first');
    $lossFirst = $service->recordProviderEvent(array('reference' => $ninth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroSameTime9Loss', 'refund_reference' => 'dp_IntroDispute9', 'event_kind' => 'chargeback_recorded', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => $contradictionTime, 'provider_transition_at' => $contradictionTime, 'provider_mode' => 'live'));
    $revSecond = $service->recordProviderEvent(array('reference' => $ninth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroSameTime9Rev', 'refund_reference' => 'dp_IntroDispute9', 'event_kind' => 'chargeback_reversed', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => $contradictionTime, 'provider_transition_at' => $contradictionTime, 'provider_mode' => 'live'));
    $assert($lossFirst['accepted'] === true && $revSecond['accepted'] === true, 'Same-timestamp contradictory terminal transitions must both remain visible for review.');
    $overContradiction9 = $service->recordProviderEvent(array('reference' => $ninth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund9Over', 'refund_reference' => 're_IntroRefund9Over', 'event_kind' => 'refund_recorded', 'amount_minor' => 7001, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($overContradiction9['accepted'] === false && $overContradiction9['reason'] === 'intro_payment_refund_exceeds_amount', 'Loss-then-reversal same-time contradiction must conservatively retain exposure.');
    $tenth = $paidTenThousand(array('booking_request_id' => 1020, 'confirmation_id' => 1031, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 10000), 'intro-unit-same-time-reversal-first');
    $revFirst = $service->recordProviderEvent(array('reference' => $tenth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroSameTime10Rev', 'refund_reference' => 'dp_IntroDispute10', 'event_kind' => 'chargeback_reversed', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => $contradictionTime, 'provider_transition_at' => $contradictionTime, 'provider_mode' => 'live'));
    $lossSecond = $service->recordProviderEvent(array('reference' => $tenth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroSameTime10Loss', 'refund_reference' => 'dp_IntroDispute10', 'event_kind' => 'chargeback_recorded', 'amount_minor' => 3000, 'currency' => 'AUD', 'provider_occurred_at' => $contradictionTime, 'provider_transition_at' => $contradictionTime, 'provider_mode' => 'live'));
    $assert($revFirst['accepted'] === true && $lossSecond['accepted'] === true, 'Same-timestamp contradiction in reverse delivery order must both remain visible.');
    $overContradiction10 = $service->recordProviderEvent(array('reference' => $tenth['ref'], 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroRefund10Over', 'refund_reference' => 're_IntroRefund10Over', 'event_kind' => 'refund_recorded', 'amount_minor' => 7001, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($overContradiction10['accepted'] === false && $overContradiction10['reason'] === 'intro_payment_refund_exceeds_amount', 'Reversal-then-loss same-time contradiction must conservatively retain exposure independent of delivery order.');
    $contradictionRecords = array_values(array_filter($operatorRecords, static fn(array $row): bool => $row['reason'] === 'intro_payment_state_conflict' && str_contains($row['detail'], 'chargeback_contradiction')));
    $assert(count($contradictionRecords) >= 2, 'Contradictory same-time dispute transitions must be visible to finance review.');

    // ---------------------------------------------------------------- lost-webhook recovery
    require_once dirname(__DIR__) . '/src/Core/Infrastructure/Repository/ProviderIntegrationRepository.php';

    final class IntroReconciliationFakeRepository extends IntroPaymentFakeRepository {
        public array $sessions = array();
        public array $audits = array();
        public array $closedSessions = array();
        public function sessionsForObligation(int $obligationId, int $limit = 5): array {
            $rows = array();
            foreach ($this->sessions as $row) if ((int) $row->intro_obligation_id === $obligationId) $rows[] = $row;
            return array_reverse($rows);
        }
        public function closeSession(int $id, string $state, string $reason, string $at): void { $this->closedSessions[] = array($id, $state, $reason); }
        public function auditByDigest(string $digest): ?object { foreach ($this->audits as $audit) if (hash_equals((string) $audit['idempotency_key'], $digest)) return (object) $audit; return null; }
        public function insertAudit(array $data): int { $this->audits[] = $data; return count($this->audits); }
    }
    final class IntroReconciliationFakeStripe {
        public int $retrieveCalls = 0;
        public array $retrieveResult = array();
        public array $eventResult = array();
        public function retrieve(string $providerReference): array { $this->retrieveCalls++; return $this->retrieveResult; }
        public function completionEvent(string $providerReference, int $sessionCreatedAt): array { return $this->eventResult; }
    }
    final class IntroReconciliationFakeReferences {
        public array $rows = array();
        public function projectionSecret(string $kind, int $mappingId, bool $lock = false): ?object { return $this->rows[$kind . ':' . $mappingId] ?? null; }
    }

    $recoveryRepository = new IntroReconciliationFakeRepository();
    $recoveryStripe = new IntroReconciliationFakeStripe();
    $recoveryReferences = new IntroReconciliationFakeReferences();
    $vault = new \Delnavazan\Platform\Core\Application\ProviderReferenceVault();
    $recoveryAlerts = array();
    $recoveryPayments = new \Delnavazan\Platform\Core\Application\Finance\Intro\IntroPaymentService(
        $recoveryRepository,
        null,
        null,
        static function (int $requestId, string $reason, string $detail, int $obligationId) use (&$recoveryAlerts): void { $recoveryAlerts[] = $reason; }
    );
    $reconciler = new \Delnavazan\Platform\Core\Application\Finance\Intro\IntroCheckoutReconciliationService(
        $recoveryRepository, $recoveryStripe, $vault, $recoveryReferences, $recoveryPayments
    );

    $recoveryUid = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
    $recoveryReference = 'DZN-INTRO-' . $recoveryUid;
    $recoveryRepository->obligations[1] = (object) array(
        'id' => 1, 'uid' => $recoveryUid, 'reference_code' => $recoveryReference,
        'reference_digest' => $service->referenceDigest($recoveryReference),
        'booking_request_id' => 21, 'confirmation_id' => 31, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55,
        'amount_minor' => 4000, 'currency' => 'AUD', 'state' => 'pending', 'version' => 1,
        'refunded_amount_minor' => 0, 'payment_due_at' => '2099-01-01 00:00:00',
    );
    $sealed = $vault->seal('intro_checkout_session', 901, array(
        'provider_object_reference' => 'cs_test_IntroRecovery1',
        'checkout_uri_reference' => 'https://checkout.stripe.com/c/pay/cs_test_IntroRecovery1',
    ));
    $recoveryReferences->rows['intro_checkout_session:901'] = (object) array_merge(array('state' => 'active'), $sealed);
    $recoveryRepository->sessions[901] = (object) array(
        'id' => 901, 'uid' => $recoveryUid, 'intro_obligation_id' => 1, 'student_id' => 33,
        'amount_minor' => 4000, 'currency' => 'AUD', 'state' => 'open', 'active_slot' => 1,
        'provider_key' => 'stripe', 'provider_mode' => 'test',
        'provider_reference_digest' => \Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::reference('cs_test_IntroRecovery1'),
    );
    $providerFacts = array(
        'state' => 'complete', 'payment_state' => 'paid', 'mode' => 'test',
        'provider_reference' => 'cs_test_IntroRecovery1', 'amount_minor' => 4000, 'currency' => 'AUD',
        'obligation_reference' => $recoveryReference, 'attempt_uid' => $recoveryUid,
        'account_reference' => 'stripe_test', 'session_created_at' => time() - 60, 'reason_code' => null,
    );
    $recoveryStripe->retrieveResult = $providerFacts;
    $recoveryStripe->eventResult = array(
        'state' => 'found', 'mode' => 'test', 'provider_reference' => 'evt_IntroRecovered1',
        'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live', 'amount_minor' => 4000, 'currency' => 'AUD',
        'obligation_reference' => $recoveryReference, 'attempt_uid' => $recoveryUid,
        'account_reference' => 'stripe_test', 'reason_code' => null,
    );
    $settled = $reconciler->reconcile(array('intro_obligation_uid' => $recoveryUid));
    $assert($settled['state'] === 'settled' && $settled['reason_code'] === null, 'A paid session must be recovered as settled.');
    $assert((string) $recoveryRepository->obligations[1]->state === 'paid', 'Recovery must settle through the existing paid transition.');
    $recoveryEvents = array_values(array_filter($recoveryRepository->events, static fn($row) => (string) $row->event_kind === 'payment_succeeded'));
    $assert(count($recoveryEvents) === 1, 'Recovery must record exactly one provider success event.');
    $assert(count($recoveryRepository->audits) === 1 && $recoveryRepository->audits[0]['event_type'] === 'intro_payment_reconciled', 'Recovery must record one append-only decision event.');

    // The same recovery, replayed after the state is lost, must converge on the same event identity.
    $recoveryRepository->obligations[1]->state = 'pending';
    $replayed = $reconciler->reconcile(array('intro_obligation_uid' => $recoveryUid));
    $assert($replayed['state'] === 'already_settled', 'A replayed recovery must report the settlement it already holds.');
    $assert(count($recoveryRepository->events) === 1, 'A replayed recovery must not record a second provider event.');
    $assert(count($recoveryRepository->audits) === 2 && str_contains((string) end($recoveryRepository->audits)['safe_detail'], 'already_settled'), 'Each distinct recovery decision is an append-only audit fact, never a rewritten one.');

    // A locally open attempt that Stripe reports as expired is released without touching the payment.
    $recoveryRepository->obligations[2] = (object) array(
        'id' => 2, 'uid' => '01ARZ3NDEKTSV4RRFFQ69G5FAW', 'reference_code' => 'DZN-INTRO-01ARZ3NDEKTSV4RRFFQ69G5FAW',
        'reference_digest' => $service->referenceDigest('DZN-INTRO-01ARZ3NDEKTSV4RRFFQ69G5FAW'),
        'booking_request_id' => 22, 'confirmation_id' => 32, 'student_id' => 34, 'teacher_id' => 45, 'course_id' => 56,
        'amount_minor' => 4000, 'currency' => 'AUD', 'state' => 'pending', 'version' => 1,
        'refunded_amount_minor' => 0, 'payment_due_at' => '2099-01-01 00:00:00',
    );
    $sealedExpired = $vault->seal('intro_checkout_session', 902, array(
        'provider_object_reference' => 'cs_test_IntroRecovery2',
        'checkout_uri_reference' => 'https://checkout.stripe.com/c/pay/cs_test_IntroRecovery2',
    ));
    $recoveryReferences->rows['intro_checkout_session:902'] = (object) array_merge(array('state' => 'active'), $sealedExpired);
    $recoveryRepository->sessions[902] = (object) array(
        'id' => 902, 'uid' => '01ARZ3NDEKTSV4RRFFQ69G5FAW', 'intro_obligation_id' => 2, 'student_id' => 34,
        'amount_minor' => 4000, 'currency' => 'AUD', 'state' => 'open', 'active_slot' => 1,
        'provider_key' => 'stripe', 'provider_mode' => 'test',
        'provider_reference_digest' => \Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::reference('cs_test_IntroRecovery2'),
    );
    $recoveryStripe->retrieveResult = array('state' => 'expired', 'payment_state' => 'unpaid', 'mode' => 'test',
        'provider_reference' => 'cs_test_IntroRecovery2', 'amount_minor' => 4000, 'currency' => 'AUD',
        'obligation_reference' => 'DZN-INTRO-01ARZ3NDEKTSV4RRFFQ69G5FAW', 'attempt_uid' => '01ARZ3NDEKTSV4RRFFQ69G5FAW',
        'account_reference' => 'stripe_test', 'session_created_at' => time() - 60, 'reason_code' => null);
    $expired = $reconciler->reconcile(array('intro_obligation_uid' => '01ARZ3NDEKTSV4RRFFQ69G5FAW'));
    $assert($expired['state'] === 'expired' && $expired['reason_code'] === 'provider_session_expired', 'An attempt Stripe already expired must be released as expired.');
    $assert($recoveryRepository->closedSessions === array(array(902, 'expired', 'provider_session_expired')), 'Only the local attempt is closed; no payment is settled.');
    $assert((string) $recoveryRepository->obligations[2]->state === 'pending', 'Releasing an expired attempt must leave the obligation and its deadline intact.');

    // Provider facts that do not match the local attempt are refused, never settled.
    $recoveryRepository->obligations[3] = (object) array(
        'id' => 3, 'uid' => '01ARZ3NDEKTSV4RRFFQ69G5FAX', 'reference_code' => 'DZN-INTRO-01ARZ3NDEKTSV4RRFFQ69G5FAX',
        'reference_digest' => $service->referenceDigest('DZN-INTRO-01ARZ3NDEKTSV4RRFFQ69G5FAX'),
        'booking_request_id' => 23, 'confirmation_id' => 33, 'student_id' => 35, 'teacher_id' => 46, 'course_id' => 57,
        'amount_minor' => 4000, 'currency' => 'AUD', 'state' => 'pending', 'version' => 1,
        'refunded_amount_minor' => 0, 'payment_due_at' => '2099-01-01 00:00:00',
    );
    $sealedMismatch = $vault->seal('intro_checkout_session', 903, array(
        'provider_object_reference' => 'cs_test_IntroRecovery3',
        'checkout_uri_reference' => 'https://checkout.stripe.com/c/pay/cs_test_IntroRecovery3',
    ));
    $recoveryReferences->rows['intro_checkout_session:903'] = (object) array_merge(array('state' => 'active'), $sealedMismatch);
    $recoveryRepository->sessions[903] = (object) array(
        'id' => 903, 'uid' => '01ARZ3NDEKTSV4RRFFQ69G5FAX', 'intro_obligation_id' => 3, 'student_id' => 35,
        'amount_minor' => 4000, 'currency' => 'AUD', 'state' => 'open', 'active_slot' => 1,
        'provider_key' => 'stripe', 'provider_mode' => 'test',
        'provider_reference_digest' => \Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::reference('cs_test_IntroRecovery3'),
    );
    $recoveryStripe->retrieveResult = array_merge($providerFacts, array(
        'provider_reference' => 'cs_test_IntroRecovery3', 'amount_minor' => 3900,
        'obligation_reference' => 'DZN-INTRO-01ARZ3NDEKTSV4RRFFQ69G5FAX', 'attempt_uid' => '01ARZ3NDEKTSV4RRFFQ69G5FAX',
    ));
    $refused = $reconciler->reconcile(array('intro_obligation_uid' => '01ARZ3NDEKTSV4RRFFQ69G5FAX'));
    $assert($refused['state'] === 'unresolved' && $refused['reason_code'] === 'provider_amount_mismatch', 'A provider amount that disagrees with the obligation must be refused.');
    $assert((string) $recoveryRepository->obligations[3]->state === 'pending' && count($recoveryRepository->events) === 1, 'A refused recovery must settle nothing.');

    $badReference = 'DZN-INTRO-NOTVALID';
    $assert(!$service->isIntroReference($badReference), 'Malformed intro references must not enter the intro decision path.');

    // ------------------------------------------------- quote → obligation → checkout stays one price
    // A quote names the effective-dated price row, its declared effective instant and the contact
    // snapshot it came from. The obligation records that source once, at creation.
    $sourced = $service->ensureObligation(array(
        'booking_request_id' => 13, 'confirmation_id' => 24, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55,
        'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000,
        'regional_price_id' => 11, 'price_effective_from' => '2026-01-01 00:00:00',
        'contact_snapshot_id' => 904, 'priced_at' => '2026-06-15 12:00:00',
    ), 'intro-unit-sourced');
    $assert($sourced['created'] === true && $sourced['amount_minor'] === 4000, 'A priced quote must create one obligation at the quoted amount.');
    $sourceAudit = null;
    foreach ($repository->auditRows as $row) if ((string) ($row['event_type'] ?? '') === 'intro_payment_priced' && (int) ($row['aggregate_id'] ?? 0) === $sourced['obligation_id']) { $sourceAudit = $row; break; }
    $assert($sourceAudit !== null, 'Creating a paid intro must record the price version it was quoted from.');
    $sourceDetail = json_decode((string) $sourceAudit['safe_detail'], true);
    $assert((string) $sourceAudit['aggregate_type'] === 'intro_payment_obligation' && (int) $sourceAudit['aggregate_id'] === $sourced['obligation_id'], 'The pricing-source evidence must be attached to the obligation it priced.');
    $assert((int) $sourceDetail['regional_price_id'] === 11 && (string) $sourceDetail['price_effective_from'] === '2026-01-01 00:00:00'
        && (int) $sourceDetail['contact_snapshot_id'] === 904 && (int) $sourceDetail['amount_minor'] === 4000 && (string) $sourceDetail['region_code'] === 'AU',
        'The pricing-source evidence must name the selected price row, its effective instant, the contact snapshot and the amount.');
    // A re-quote that names the same price converges instead of writing a second opinion.
    $requoted = $service->ensureObligation(array(
        'booking_request_id' => 13, 'confirmation_id' => 24, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55,
        'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000,
        'regional_price_id' => 11, 'price_effective_from' => '2026-01-01 00:00:00',
        'contact_snapshot_id' => 904, 'priced_at' => '2026-06-16 12:00:00',
    ), 'intro-unit-sourced-again');
    $assert($requoted['created'] === false && $requoted['obligation_id'] === $sourced['obligation_id'], 'A re-quote at the same amount must converge on the recorded obligation.');

    // A later quote — here a backdated price row that declares itself effective before the first
    // quote — resolves a different amount, and the recorded obligation must refuse it rather than
    // silently re-price an accepted purchase.
    $repriced = false;
    try {
        $service->ensureObligation(array_merge($context, array('amount_minor' => 7000, 'regional_price_id' => 21, 'price_effective_from' => '2026-06-01 00:00:00')), 'intro-unit-repriced');
    } catch (InvalidArgumentException $error) {
        $repriced = $error->getMessage() === 'intro_payment_conflict';
    }
    $assert($repriced, 'A backdated or later price change must be refused for an existing obligation, never applied silently.');
    $held = $repository->obligations[$created['obligation_id']];
    $assert((int) $held->amount_minor === 4000 && (string) $held->currency === 'AUD' && (string) $held->region_code === 'AU', 'The recorded obligation must keep the amount, currency and region it was quoted at.');

    // Checkout builds its provider request from that recorded obligation, so the amount quoted at
    // acceptance is exactly the amount charged, whatever the regional authority says afterwards.
    require_once dirname(__DIR__) . '/src/Core/Application/Checkout/CheckoutRequest.php';
    require_once dirname(__DIR__) . '/src/Core/Application/Finance/Intro/IntroCheckoutInitiationService.php';
    $checkoutClass = new \ReflectionClass(\Delnavazan\Platform\Core\Application\Finance\Intro\IntroCheckoutInitiationService::class);
    $checkoutRequest = $checkoutClass->getMethod('request')->invoke(
        $checkoutClass->newInstanceWithoutConstructor(),
        33,
        $repository->obligations[$sourced['obligation_id']],
        'intro-checkout-idempotency-material',
        '01ARZ3NDEKTSV4RRFFQ69G5FAV'
    );
    $assert($checkoutRequest instanceof \Delnavazan\Platform\Core\Application\Checkout\CheckoutRequest, 'Checkout must build one provider-neutral request.');
    $assert($checkoutRequest->amountMinor() === 4000 && $checkoutRequest->currency() === 'AUD' && $checkoutRequest->obligationId() === $sourced['obligation_id'], 'The checkout amount and currency must come from the recorded obligation, never from a re-resolved price.');

    // ------------------------------------------------- provenance: test, live, manual and unproven
    // A test-mode payment is a real fact, but it is marked as test so no live total can consume it.
    $testMode = $service->ensureObligation(array('booking_request_id' => 14, 'confirmation_id' => 25, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000), 'intro-unit-test-mode');
    $testReference = (string) $repository->obligations[$testMode['obligation_id']]->reference_code;
    $testEvent = $service->recordProviderEvent(array('reference' => $testReference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroTestMode1', 'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'test'));
    $assert($testEvent['accepted'] === true, 'A verified test-mode payment must still settle through the existing pre-launch path.');
    $testRows = array_values(array_filter($repository->events, static fn($row) => (string) $row->provider_event_reference_digest === \Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::eventReference('evt_IntroTestMode1')));
    $assert(count($testRows) === 1 && (string) $testRows[0]->provider_mode === 'test', 'Intro payment evidence must record its proven test mode.');
    $assert((string) $repository->obligations[$testMode['obligation_id']]->provider_mode === 'test', 'A test-mode intro payment fact must carry the test marker.');

    $liveMode = $service->ensureObligation(array('booking_request_id' => 15, 'confirmation_id' => 26, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000), 'intro-unit-live-mode');
    $liveReference = (string) $repository->obligations[$liveMode['obligation_id']]->reference_code;
    $liveEvent = $service->recordProviderEvent(array('reference' => $liveReference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroLiveMode1', 'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live'));
    $assert($liveEvent['accepted'] === true, 'A verified live payment must settle.');
    $assert((string) $repository->obligations[$liveMode['obligation_id']]->provider_mode === 'live', 'A live intro payment fact must be marked live.');

    // An unproven mode fails closed and writes nothing, instead of being guessed as live.
    $unproven = $service->ensureObligation(array('booking_request_id' => 16, 'confirmation_id' => 27, 'student_id' => 33, 'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000), 'intro-unit-unproven-mode');
    $unprovenReference = (string) $repository->obligations[$unproven['obligation_id']]->reference_code;
    $eventsBefore = count($repository->events);
    $refusedMode = false;
    try {
        $service->recordProviderEvent(array('reference' => $unprovenReference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroUnproven1', 'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s')));
    } catch (InvalidArgumentException $error) {
        $refusedMode = $error->getMessage() === 'Controlled provider mode required';
    }
    $assert($refusedMode && count($repository->events) === $eventsBefore, 'Missing provider provenance must fail closed, not label the fact live.');
    $invalidMode = false;
    try {
        $service->recordProviderEvent(array('reference' => $unprovenReference, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroUnproven2', 'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'sandbox'));
    } catch (InvalidArgumentException $error) {
        $invalidMode = $error->getMessage() === 'Controlled provider mode required';
    }
    $assert($invalidMode && count($repository->events) === $eventsBefore, 'An uncontrolled provider mode must be refused.');
    $assert((string) $repository->obligations[$unproven['obligation_id']]->state === 'pending', 'A refused unproven mode must leave the obligation pending.');

    // Staff-recorded offline money is explicit `manual`, never an unproven guess.
    $manual = $service->recordManualSettlement((string) $repository->obligations[$unproven['obligation_id']]->uid, array('evidence_reference' => 'bank-transfer-synthetic-1', 'provider_occurred_at' => gmdate('Y-m-d H:i:s')), 'intro-unit-manual-command');
    $assert($manual['accepted'] === true && $manual['manual'] === true, 'A manual intro settlement must keep working.');
    $assert((string) $repository->obligations[$unproven['obligation_id']]->provider_mode === 'manual', 'A manual intro settlement must be marked manual, not live or test.');
    $manualRows = array_values(array_filter($repository->events, static fn($row) => (string) $row->provider_key === 'manual'));
    $assert(count($manualRows) === 1 && (string) $manualRows[0]->provider_mode === 'manual', 'Manual intro evidence must record its explicit provenance.');

    // ------------------------------------------------- booking closure cancels unpaid payment
    final class IntroBookingClosureFakeRepository extends IntroPaymentFakeRepository {
        public ?object $activeSessionRow = null;
        public array $closedSessions = array();
        public function activeSession(int $obligationId, bool $lock = false): ?object {
            return $this->activeSessionRow && (int) $this->activeSessionRow->intro_obligation_id === $obligationId ? $this->activeSessionRow : null;
        }
        public function closeSession(int $id, string $state, string $reason, string $at): void {
            $this->closedSessions[] = array($id, $state, $reason, $at);
            if ($this->activeSessionRow && (int) $this->activeSessionRow->id === $id) $this->activeSessionRow = null;
        }
    }
    $closureRepository = new IntroBookingClosureFakeRepository();
    $closureOperatorRecords = array();
    $closurePayments = new \Delnavazan\Platform\Core\Application\Finance\Intro\IntroPaymentService(
        $closureRepository,
        null,
        null,
        static function (int $requestId, string $reason, string $detail, int $obligationId) use (&$closureOperatorRecords): void {
            $closureOperatorRecords[] = array('request_id' => $requestId, 'reason' => $reason, 'detail' => $detail, 'obligation_id' => $obligationId);
        }
    );
    $closureCreated = $closurePayments->ensureObligation(array(
        'booking_request_id' => 41, 'confirmation_id' => 51, 'student_id' => 61,
        'teacher_id' => 71, 'course_id' => 81, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000,
    ), 'intro-unit-closure');
    $closureRepository->activeSessionRow = (object) array(
        'id' => 711, 'intro_obligation_id' => (int) $closureCreated['obligation_id'],
        'state' => 'open', 'active_slot' => 1,
    );
    $closed = $closurePayments->closeForBookingClosureWithinTransaction(41, 'intro_booking_cancelled', '2026-12-25 10:00:00');
    $assert($closed['state'] === 'cancelled' && $closed['previous_state'] === 'pending' && $closed['paid'] === false && $closed['session_closed'] === true,
        'Cancelling a booking must cancel its pending intro obligation and close its active Checkout attempt.');
    $assert((string) $closureRepository->obligations[$closureCreated['obligation_id']]->state === 'cancelled'
        && (string) $closureRepository->obligations[$closureCreated['obligation_id']]->failure_reason_code === 'intro_booking_cancelled',
        'The cancelled obligation must carry the stable closure reason.');
    $assert($closureRepository->closedSessions === array(array(711, 'expired', 'intro_booking_cancelled', '2026-12-25 10:00:00')),
        'The local intro Checkout attempt must close with the supported expired terminal state.');
    $closureAudits = array_values(array_filter($closureRepository->auditRows, static fn($row) => (string) ($row['event_type'] ?? '') === 'intro_payment_cancelled'));
    $assert(count($closureAudits) === 1, 'Cancelling the unpaid obligation must append one cancellation audit event.');
    $replayedClosure = $closurePayments->closeForBookingClosureWithinTransaction(41, 'intro_booking_cancelled', '2026-12-25 10:00:01');
    $assert($replayedClosure['state'] === 'cancelled' && $replayedClosure['session_closed'] === false && count($closureRepository->closedSessions) === 1,
        'A repeated closure must be idempotent and must not close another session.');
    $reclassifiedClosure = $closurePayments->closeForBookingClosureWithinTransaction(41, 'intro_booking_no_show', '2026-12-25 10:00:02');
    $assert($reclassifiedClosure['state'] === 'cancelled'
        && (string) $closureRepository->obligations[$closureCreated['obligation_id']]->state === 'cancelled'
        && (string) $closureRepository->obligations[$closureCreated['obligation_id']]->failure_reason_code === 'intro_booking_no_show',
        'No-show reclassification must update the closed obligation reason.');
    $closurePayments->closeForBookingClosureWithinTransaction(41, 'intro_booking_cancelled', '2026-12-25 10:00:03');
    $assert((string) $closureRepository->obligations[$closureCreated['obligation_id']]->failure_reason_code === 'intro_booking_no_show',
        'A later cancellation replay must not downgrade the recorded no-show closure reason.');
    $late = $closurePayments->recordProviderEvent(array(
        'reference' => (string) $closureCreated['reference'], 'provider_key' => 'stripe',
        'event_reference' => 'evt_IntroAfterBookingClosure1', 'event_kind' => 'payment_succeeded',
        'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live',
    ));
    $assert($late['accepted'] === false && $late['reason'] === 'intro_payment_state_conflict',
        'A late verified payment after the booking closure must be rejected by the existing state gate.');
    $assert((string) $closureRepository->obligations[$closureCreated['obligation_id']]->state === 'cancelled',
        'The late captured payment must not rewrite the cancelled obligation as paid.');
    $assert(count($closureOperatorRecords) === 1 && $closureOperatorRecords[0]['reason'] === 'intro_payment_state_conflict'
        && $closureOperatorRecords[0]['request_id'] === 41 && $closureOperatorRecords[0]['obligation_id'] === $closureCreated['obligation_id'],
        'The late captured payment must leave the internal finance exception identifying the cancelled obligation.');
    $manualRefused = false;
    try {
        $closurePayments->recordManualSettlement((string) $closureRepository->obligations[$closureCreated['obligation_id']]->uid,
            array('evidence_reference' => 'manual-after-closure', 'provider_occurred_at' => gmdate('Y-m-d H:i:s')), 'intro-unit-closure-manual');
    } catch (InvalidArgumentException $error) {
        $manualRefused = $error->getMessage() === 'intro_payment_state_conflict';
    }
    $assert($manualRefused, 'Manual settlement must refuse a cancelled intro obligation.');
    $paidRow = (object) array(
        'id' => 9001, 'uid' => '01ARZ3NDEKTSV4RRFFQ69G5FZZ', 'reference_code' => 'DZN-INTRO-01ARZ3NDEKTSV4RRFFQ69G5FZZ',
        'reference_digest' => $closurePayments->referenceDigest('DZN-INTRO-01ARZ3NDEKTSV4RRFFQ69G5FZZ'),
        'booking_request_id' => 42, 'confirmation_id' => 52, 'student_id' => 62, 'teacher_id' => 72, 'course_id' => 82,
        'amount_minor' => 4000, 'currency' => 'AUD', 'state' => 'paid', 'paid_at' => '2026-12-25 09:00:00',
        'refunded_at' => null, 'refunded_amount_minor' => 0, 'version' => 1,
    );
    $closureRepository->obligations[9001] = $paidRow;
    $paidClosure = $closurePayments->closeForBookingClosureWithinTransaction(42, 'intro_booking_cancelled', '2026-12-25 10:00:00');
    $assert($paidClosure['state'] === 'paid' && $paidClosure['paid'] === true && $paidClosure['session_closed'] === false,
        'A captured payment is financial history and must never be rewritten by a booking closure.');
    $assert((string) $closureRepository->obligations[9001]->state === 'paid', 'The paid obligation must remain paid.');
    $assert(end($closureOperatorRecords)['reason'] === 'intro_payment_state_conflict'
        && str_contains((string) end($closureOperatorRecords)['detail'], 'closure=booking_closed_after_payment'),
        'Closing a booking with a captured payment must record the operator-visible closure conflict.');

    // A failed intro event-history read must fail closed: it cannot look like zero chargeback
    // exposure while deciding whether the next refund exceeds the captured amount.
    $historyFailure = $service->ensureObligation(array(
        'booking_request_id' => 313, 'confirmation_id' => 323, 'student_id' => 33,
        'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000,
    ), 'intro-unit-history-failure');
    $historyFailureId = (int) $historyFailure['obligation_id'];
    $historyFailureRef = (string) $repository->obligations[$historyFailureId]->reference_code;
    $historyPaid = $service->recordProviderEvent(array(
        'reference' => $historyFailureRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroHistoryFailurePaid',
        'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD',
        'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live',
    ));
    $assert($historyPaid['accepted'] === true && (string) $repository->obligations[$historyFailureId]->state === 'paid',
        'The intro history failure fixture must first record a paid obligation.');
    $historyLossAt = gmdate('Y-m-d H:i:s', time() - 30);
    $historyLoss = $service->recordProviderEvent(array(
        'reference' => $historyFailureRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroHistoryFailureLoss',
        'refund_reference' => 'dp_IntroHistoryFailure', 'event_kind' => 'chargeback_recorded',
        'amount_minor' => 3000, 'currency' => 'AUD',
        'provider_occurred_at' => $historyLossAt, 'provider_transition_at' => $historyLossAt, 'provider_mode' => 'live',
    ));
    $assert($historyLoss['accepted'] === true, 'The intro history failure fixture must record accepted chargeback exposure.');
    $eventsBeforeFailure = count($repository->events);
    $repository->failHistoryRead = true;
    $historyFailureReason = null;
    try {
        $service->recordProviderEvent(array(
            'reference' => $historyFailureRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroHistoryFailureOverRefund',
            'refund_reference' => 're_IntroHistoryFailureOverRefund', 'event_kind' => 'refund_recorded',
            'amount_minor' => 2000, 'currency' => 'AUD',
            'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live',
        ));
    } catch (RuntimeException $error) {
        $historyFailureReason = $error->getMessage();
    } finally {
        $repository->failHistoryRead = false;
    }
    $assert($historyFailureReason === 'intro_payment_history_read_failed',
        'A failed intro event-history read must throw the controlled read failure instead of assuming zero exposure.');
    $assert(count($repository->events) === $eventsBeforeFailure
        && (int) ($repository->obligations[$historyFailureId]->refunded_amount_minor ?? 0) === 0
        && (string) $repository->obligations[$historyFailureId]->state === 'paid',
        'A failed intro event-history read must not accept a refund that would exceed the real remaining exposure.');

    // FIN-007: a committed rejected capture must not hide its finance exception behind a terminal
    // decision when the exception write fails; replay retries and creates exactly one open record.
    $durableService = new \Delnavazan\Platform\Core\Application\Finance\Intro\IntroPaymentService($repository);
    $lateClosure = $durableService->ensureObligation(array(
        'booking_request_id' => 701, 'confirmation_id' => 702, 'student_id' => 33,
        'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000,
    ), 'intro-unit-durable-rejected');
    $lateClosureId = (int) $lateClosure['obligation_id'];
    $lateClosureRef = (string) $repository->obligations[$lateClosureId]->reference_code;
    $repository->obligations[$lateClosureId]->state = 'expired';
    $latePayload = array(
        'reference' => $lateClosureRef, 'provider_key' => 'stripe',
        'event_reference' => 'evt_IntroDurableRejected1', 'event_kind' => 'payment_succeeded',
        'amount_minor' => 4000, 'currency' => 'AUD',
        'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live',
    );
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = true;
    \Delnavazan\Platform\Core\Application\ExceptionService::$records = array();
    $GLOBALS['intro_unit_hooks'] = array();
    $lateFailure = null;
    try { $durableService->recordProviderEvent($latePayload); }
    catch (RuntimeException $error) { $lateFailure = $error->getMessage(); }
    $assert($lateFailure === 'intro_payment_unreconciled_exception_failed', 'A rejected capture whose finance exception write fails must fail the delivery decision.');
    $failureHooks = array_values(array_filter($GLOBALS['intro_unit_hooks'] ?? array(), static fn(array $hook): bool => $hook[0] === 'dzn_intro_payment_unreconciled_exception_failed'));
    $assert(count($failureHooks) === 1 && $failureHooks[0][1][0] === $lateClosureId && $failureHooks[0][1][1] === 'RuntimeException',
        'The observation hook must fire with the obligation and the injected RuntimeException class before propagation.');
    $rejectedEvents = array_values(array_filter($repository->events, static fn($row) => (int) ($row->intro_obligation_id ?? 0) === $lateClosureId && (string) $row->result_state === 'rejected'));
    $assert(count($rejectedEvents) === 1 && count(\Delnavazan\Platform\Core\Application\ExceptionService::$records) === 0
        && (string) $repository->obligations[$lateClosureId]->state === 'expired',
        'The committed rejected fact must remain recorded without a terminal decision hiding the missing exception.');
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = false;
    $lateRetry = $durableService->recordProviderEvent($latePayload);
    $assert($lateRetry['accepted'] === false && $lateRetry['reason'] === 'intro_payment_state_conflict' && ($lateRetry['idempotent'] ?? false) === true,
        'Provider redelivery must converge on the recorded rejected fact after the exception write recovers.');
    $assert(count(\Delnavazan\Platform\Core\Application\ExceptionService::$records) === 1
        && count(array_filter($repository->events, static fn($row) => (int) ($row->intro_obligation_id ?? 0) === $lateClosureId)) === 1,
        'Recovered rejected capture must create exactly one open finance exception and no duplicate payment event.');
    $durableService->recordProviderEvent($latePayload);
    $assert(count(\Delnavazan\Platform\Core\Application\ExceptionService::$records) === 1
        && (int) array_values(\Delnavazan\Platform\Core\Application\ExceptionService::$records)[0]['count'] === 2,
        'A further redelivery must reuse the same fingerprinted finance exception row.');

    // FIN-007: closing/confirming around an already captured payment must not swallow the finance
    // exception failure; retrying the closure records exactly one exception without rewriting payment history.
    $paidClosureObligation = $durableService->ensureObligation(array(
        'booking_request_id' => 711, 'confirmation_id' => 712, 'student_id' => 33,
        'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000,
    ), 'intro-unit-durable-paid');
    $paidClosureId = (int) $paidClosureObligation['obligation_id'];
    $paidClosureRef = (string) $repository->obligations[$paidClosureId]->reference_code;
    \Delnavazan\Platform\Core\Application\ExceptionService::$records = array();
    $paidForClosure = $durableService->recordProviderEvent(array(
        'reference' => $paidClosureRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroDurablePaid1',
        'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD',
        'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live',
    ));
    $assert($paidForClosure['accepted'] === true && (string) $repository->obligations[$paidClosureId]->state === 'paid', 'Paid-before-closure fixture must capture the obligation.');
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = true;
    $closureFailure = null;
    try { $durableService->closeForBookingClosureWithinTransaction(711, 'intro_booking_cancelled', gmdate('Y-m-d H:i:s')); }
    catch (RuntimeException $error) { $closureFailure = $error->getMessage(); }
    $assert($closureFailure === 'intro_payment_unreconciled_exception_failed' && (string) $repository->obligations[$paidClosureId]->state === 'paid'
        && count(\Delnavazan\Platform\Core\Application\ExceptionService::$records) === 0,
        'Paid-before-closure exception persistence failure must propagate and keep paid history intact.');
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = false;
    $closedPaid = $durableService->closeForBookingClosureWithinTransaction(711, 'intro_booking_cancelled', gmdate('Y-m-d H:i:s'));
    $assert($closedPaid['paid'] === true && (string) $repository->obligations[$paidClosureId]->state === 'paid'
        && count(\Delnavazan\Platform\Core\Application\ExceptionService::$records) === 1,
        'Retried paid-before-closure must record exactly one finance exception without changing paid state.');

    // FIN-007: a deferred refund exception write failure is retryable rather than terminal.
    $deferredObligation = $durableService->ensureObligation(array(
        'booking_request_id' => 721, 'confirmation_id' => 722, 'student_id' => 33,
        'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000,
    ), 'intro-unit-durable-deferred');
    $deferredId = (int) $deferredObligation['obligation_id'];
    $deferredRef = (string) $repository->obligations[$deferredId]->reference_code;
    \Delnavazan\Platform\Core\Application\ExceptionService::$records = array();
    $deferredPayload = array(
        'reference' => $deferredRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroDurableDeferred1',
        'refund_reference' => 're_IntroDurableDeferred1', 'event_kind' => 'refund_recorded',
        'amount_minor' => 1000, 'currency' => 'AUD',
        'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live',
    );
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = true;
    $deferredFailure = null;
    try { $durableService->recordProviderEvent($deferredPayload); }
    catch (RuntimeException $error) { $deferredFailure = $error->getMessage(); }
    $assert($deferredFailure === 'intro_payment_unreconciled_exception_failed' && count(\Delnavazan\Platform\Core\Application\ExceptionService::$records) === 0,
        'Deferred refund exception failure must propagate instead of being swallowed after commit.');
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = false;
    $deferredRetry = $durableService->recordProviderEvent($deferredPayload);
    $assert(($deferredRetry['idempotent'] ?? false) === true && $deferredRetry['reason'] === 'refund_awaiting_settlement'
        && count(\Delnavazan\Platform\Core\Application\ExceptionService::$records) === 1,
        'Deferred refund redelivery must retry and create exactly one finance exception.');

    // FIN-007 follow-up: a payment success that rejects multiple deferred refunds leaves every
    // rejected reconciliation row committed; a failed exception write must retry all of them on
    // redelivery instead of permanently skipping later rows.
    $multiObligation = $durableService->ensureObligation(array(
        'booking_request_id' => 731, 'confirmation_id' => 732, 'student_id' => 33,
        'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000,
    ), 'intro-unit-durable-multi-reconcile');
    $multiId = (int) $multiObligation['obligation_id'];
    $multiRef = (string) $repository->obligations[$multiId]->reference_code;
    \Delnavazan\Platform\Core\Application\ExceptionService::$records = array();
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = false;
    foreach (array(1, 2, 3) as $index) {
        $deferredResult = $durableService->recordProviderEvent(array(
            'reference' => $multiRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroDurableMultiRefund' . $index,
            'refund_reference' => 're_IntroDurableMultiRefund' . $index, 'event_kind' => 'refund_recorded',
            'amount_minor' => 3000, 'currency' => 'AUD',
            'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live',
        ));
        $assert($deferredResult['accepted'] === true && $deferredResult['reason'] === 'refund_awaiting_settlement',
            'Each pre-settlement refund must be stored as a deferred fact.');
    }
    \Delnavazan\Platform\Core\Application\ExceptionService::$records = array();
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = true;
    $multiPaidPayload = array(
        'reference' => $multiRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroDurableMultiPaid1',
        'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD',
        'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live',
    );
    $multiFailure = null;
    try { $durableService->recordProviderEvent($multiPaidPayload); }
    catch (RuntimeException $error) { $multiFailure = $error->getMessage(); }
    $assert($multiFailure === 'intro_payment_unreconciled_exception_failed', 'A failed reconciliation exception write must fail the payment delivery decision.');
    $multiRejected = array_values(array_filter($repository->events, static fn($row) => (int) ($row->intro_obligation_id ?? 0) === $multiId && (string) $row->result_state === 'rejected' && (string) $row->event_kind === 'refund_recorded'));
    $assert(count($multiRejected) === 2 && (string) $repository->obligations[$multiId]->state === 'paid'
        && (int) $repository->obligations[$multiId]->refunded_amount_minor === 3000
        && count(\Delnavazan\Platform\Core\Application\ExceptionService::$records) === 0,
        'The accepted payment and both rejected reconciliation rows must remain committed without hiding the missing exception.');
    $multiEventsBeforeRetry = count($repository->events);
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = false;
    $multiRetry = $durableService->recordProviderEvent($multiPaidPayload);
    $assert(($multiRetry['idempotent'] ?? false) === true && count($repository->events) === $multiEventsBeforeRetry,
        'Redelivery must retry rejected reconciliation exceptions without appending another payment event.');
    $multiRecord = array_values(\Delnavazan\Platform\Core\Application\ExceptionService::$records);
    $assert(count($multiRecord) === 1 && (int) $multiRecord[0]['count'] === 2,
        'Redelivery must attempt every rejected reconciliation row and converge on one fingerprinted exception.');
    $repository->readFailed = true;
    $readFailure = null;
    try { $durableService->retryRejectedRefundReconciliationExceptions($multiId); }
    catch (RuntimeException $error) { $readFailure = $error->getMessage(); }
    finally { $repository->readFailed = false; }
    $assert($readFailure === 'intro_payment_unreconciled_exception_failed', 'A failed obligation read during reconciliation exception retry must fail closed.');
    $repository->failHistoryRead = true;
    $historyFailure = null;
    try { $durableService->retryRejectedRefundReconciliationExceptions($multiId); }
    catch (RuntimeException $error) { $historyFailure = $error->getMessage(); }
    finally { $repository->failHistoryRead = false; }
    $assert($historyFailure === 'intro_payment_unreconciled_exception_failed', 'A failed event-history read during reconciliation exception retry must fail closed.');

    // A later accepted full refund moves the obligation to `refunded`; payment redelivery must
    // still retry the rejected reconciliation exception instead of silently skipping it.
    $refundedObligation = $durableService->ensureObligation(array(
        'booking_request_id' => 761, 'confirmation_id' => 762, 'student_id' => 33,
        'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000,
    ), 'intro-unit-durable-refunded-retry');
    $refundedId = (int) $refundedObligation['obligation_id'];
    $refundedRef = (string) $repository->obligations[$refundedId]->reference_code;
    \Delnavazan\Platform\Core\Application\ExceptionService::$records = array();
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = false;
    foreach (array(1, 2) as $index) {
        $deferredRefunded = $durableService->recordProviderEvent(array(
            'reference' => $refundedRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroDurableRefundedDeferred' . $index,
            'refund_reference' => 're_IntroDurableRefundedDeferred' . $index, 'event_kind' => 'refund_recorded',
            'amount_minor' => 3000, 'currency' => 'AUD',
            'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live',
        ));
        $assert($deferredRefunded['accepted'] === true && $deferredRefunded['reason'] === 'refund_awaiting_settlement',
            'The refunded-redelivery fixture must defer both pre-settlement refunds.');
    }
    \Delnavazan\Platform\Core\Application\ExceptionService::$records = array();
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = true;
    $refundedPaidPayload = array(
        'reference' => $refundedRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroDurableRefundedPaid1',
        'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD',
        'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live',
    );
    $refundedFailure = null;
    try { $durableService->recordProviderEvent($refundedPaidPayload); }
    catch (RuntimeException $error) { $refundedFailure = $error->getMessage(); }
    $assert($refundedFailure === 'intro_payment_unreconciled_exception_failed'
        && (string) $repository->obligations[$refundedId]->state === 'paid'
        && (int) $repository->obligations[$refundedId]->refunded_amount_minor === 3000,
        'The payment with one rejected deferred refund must commit before its exception failure.');
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = false;
    \Delnavazan\Platform\Core\Application\ExceptionService::$records = array();
    $remainingRefund = $durableService->recordProviderEvent(array(
        'reference' => $refundedRef, 'provider_key' => 'stripe', 'event_reference' => 'evt_IntroDurableRefundedRemaining1',
        'refund_reference' => 're_IntroDurableRefundedRemaining1', 'event_kind' => 'refund_recorded',
        'amount_minor' => 1000, 'currency' => 'AUD',
        'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'live',
    ));
    $assert($remainingRefund['accepted'] === true && (string) $repository->obligations[$refundedId]->state === 'refunded'
        && (int) $repository->obligations[$refundedId]->refunded_amount_minor === 4000,
        'The remaining accepted refund must move the obligation to refunded before payment redelivery.');
    $refundedEventsBefore = count($repository->events);
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = true;
    $refundedRetryFailure = null;
    try { $durableService->recordProviderEvent($refundedPaidPayload); }
    catch (RuntimeException $error) { $refundedRetryFailure = $error->getMessage(); }
    $assert($refundedRetryFailure === 'intro_payment_unreconciled_exception_failed' && count($repository->events) === $refundedEventsBefore,
        'Payment redelivery in refunded state must retry the rejected reconciliation exception and fail closed on write failure.');
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = false;
    $refundedRetry = $durableService->recordProviderEvent($refundedPaidPayload);
    $refundedRecord = array_values(\Delnavazan\Platform\Core\Application\ExceptionService::$records);
    $assert(($refundedRetry['idempotent'] ?? false) === true && (string) $repository->obligations[$refundedId]->state === 'refunded'
        && count($repository->events) === $refundedEventsBefore && count($refundedRecord) === 1 && (int) $refundedRecord[0]['count'] === 1,
        'Recovered payment redelivery in refunded state must record exactly one rejected-reconciliation exception without new events.');

    // FIN-007 follow-up: manual settlement on an already-cancelled confirmation records the
    // captured-payment exception atomically; a failed exception write is retryable and converges.
    $manualClosedObligation = $durableService->ensureObligation(array(
        'booking_request_id' => 741, 'confirmation_id' => 742, 'student_id' => 33,
        'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000,
    ), 'intro-unit-manual-closed');
    $manualClosedId = (int) $manualClosedObligation['obligation_id'];
    $repository->confirmations[742] = (object) array('id' => 742, 'booking_request_id' => 741, 'state' => 'cancelled', 'version' => 1);
    \Delnavazan\Platform\Core\Application\ExceptionService::$records = array();
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = false;
    $manualClosed = $durableService->recordManualSettlement((string) $repository->obligations[$manualClosedId]->uid, array(
        'evidence_reference' => 'manual-cancelled-synthetic-1', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'),
    ), 'intro-unit-manual-cancelled-success');
    $manualClosedRecord = array_values(\Delnavazan\Platform\Core\Application\ExceptionService::$records);
    $assert(($manualClosed['accepted'] ?? false) === true && ($manualClosed['projection_pending'] ?? true) === false
        && (string) $repository->obligations[$manualClosedId]->state === 'paid'
        && count($manualClosedRecord) === 1 && ($manualClosedRecord[0]['input']['error_code'] ?? '') === 'intro_payment_state_conflict'
        && (int) $manualClosedRecord[0]['count'] === 1,
        'Manual settlement on a cancelled confirmation must record exactly one captured-payment exception without projection.');

    $manualRetryObligation = $durableService->ensureObligation(array(
        'booking_request_id' => 751, 'confirmation_id' => 752, 'student_id' => 33,
        'teacher_id' => 44, 'course_id' => 55, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 4000,
    ), 'intro-unit-manual-closed-retry');
    $manualRetryId = (int) $manualRetryObligation['obligation_id'];
    $manualRetryUid = (string) $repository->obligations[$manualRetryId]->uid;
    $repository->confirmations[752] = (object) array('id' => 752, 'booking_request_id' => 751, 'state' => 'cancelled', 'version' => 1);
    \Delnavazan\Platform\Core\Application\ExceptionService::$records = array();
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = true;
    $manualFailure = null;
    try {
        $durableService->recordManualSettlement($manualRetryUid, array(
            'evidence_reference' => 'manual-cancelled-synthetic-2', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'),
        ), 'intro-unit-manual-cancelled-failure');
    } catch (RuntimeException $error) { $manualFailure = $error->getMessage(); }
    $assert($manualFailure === 'intro_payment_unreconciled_exception_failed'
        && count(\Delnavazan\Platform\Core\Application\ExceptionService::$records) === 0,
        'A failed captured-on-closed-booking exception write must propagate from manual settlement.');
    $manualReplayFailure = null;
    try {
        $durableService->recordManualSettlement($manualRetryUid, array(
            'evidence_reference' => 'manual-cancelled-synthetic-2', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'),
        ), 'intro-unit-manual-cancelled-failure');
    } catch (RuntimeException $error) { $manualReplayFailure = $error->getMessage(); }
    $assert($manualReplayFailure === 'intro_payment_unreconciled_exception_failed'
        && count(\Delnavazan\Platform\Core\Application\ExceptionService::$records) === 0,
        'Replaying a committed manual settlement while the closed-confirmation exception still fails must propagate the controlled error.');
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = false;
    $manualReplay = $durableService->recordManualSettlement($manualRetryUid, array(
        'evidence_reference' => 'manual-cancelled-synthetic-2', 'provider_occurred_at' => gmdate('Y-m-d H:i:s'),
    ), 'intro-unit-manual-cancelled-failure');
    $manualRetryRecord = array_values(\Delnavazan\Platform\Core\Application\ExceptionService::$records);
    $assert(($manualReplay['idempotent'] ?? false) === true && ($manualReplay['accepted'] ?? false) === true
        && count($manualRetryRecord) === 1 && (int) $manualRetryRecord[0]['count'] === 1,
        'Replaying a failed manual settlement must retry and record exactly one captured-payment exception.');

    // FIN-007 follow-up: checkout reconciliation retries rejected refund-reconciliation exceptions
    // for paid and refunded obligations instead of hiding them behind already-settled/unresolved.
    $reconcileRetryUid = '01ARZ3NDEKTSV4RRFFQ69G5FAY';
    $reconcileRetryRef = 'DZN-INTRO-' . $reconcileRetryUid;
    $recoveryRepository->obligations[4] = (object) array(
        'id' => 4, 'uid' => $reconcileRetryUid, 'reference_code' => $reconcileRetryRef,
        'reference_digest' => $recoveryPayments->referenceDigest($reconcileRetryRef),
        'booking_request_id' => 24, 'confirmation_id' => 34, 'student_id' => 36, 'teacher_id' => 47, 'course_id' => 58,
        'amount_minor' => 4000, 'currency' => 'AUD', 'state' => 'paid', 'version' => 1,
        'refunded_amount_minor' => 3000, 'payment_due_at' => '2099-01-01 00:00:00',
    );
    $reconcileDeferredUid = '01ARZ3NDEKTSV4RRFFQ69G5FAZ';
    $reconcileDigest = \Delnavazan\Platform\Core\Application\PaymentExecution\PaymentExecutionIdempotency::eventReference('intro_refund_reconcile:' . $reconcileDeferredUid);
    $recoveryRepository->events[] = (object) array(
        'id' => 9101, 'uid' => $reconcileDeferredUid, 'intro_obligation_id' => 4,
        'provider_key' => 'stripe', 'provider_mode' => 'test', 'event_kind' => 'refund_recorded',
        'result_state' => 'deferred', 'reason_code' => 'refund_awaiting_settlement',
        'amount_minor' => 3000, 'currency' => 'AUD', 'provider_event_reference_digest' => 'deferred-digest',
    );
    $recoveryRepository->events[] = (object) array(
        'id' => 9102, 'uid' => '01ARZ3NDEKTSV4RRFFQ69G5FB0', 'intro_obligation_id' => 4,
        'provider_key' => 'stripe', 'provider_mode' => 'test', 'event_kind' => 'refund_recorded',
        'result_state' => 'rejected', 'reason_code' => 'intro_payment_refund_exceeds_amount',
        'amount_minor' => 3000, 'currency' => 'AUD', 'provider_event_reference_digest' => $reconcileDigest,
    );
    $reconcileRetryPayments = new \Delnavazan\Platform\Core\Application\Finance\Intro\IntroPaymentService($recoveryRepository);
    $reconcileRetryReconciler = new \Delnavazan\Platform\Core\Application\Finance\Intro\IntroCheckoutReconciliationService(
        $recoveryRepository, $recoveryStripe, $vault, $recoveryReferences, $reconcileRetryPayments
    );
    \Delnavazan\Platform\Core\Application\ExceptionService::$records = array();
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = true;
    $reconcilePaidFailure = null;
    try { $reconcileRetryReconciler->reconcile(array('intro_obligation_uid' => $reconcileRetryUid)); }
    catch (RuntimeException $error) { $reconcilePaidFailure = $error->getMessage(); }
    $assert($reconcilePaidFailure === 'intro_payment_unreconciled_exception_failed'
        && count(\Delnavazan\Platform\Core\Application\ExceptionService::$records) === 0,
        'Already-settled checkout reconciliation must retry the rejected-reconciliation exception fail closed.');
    \Delnavazan\Platform\Core\Application\ExceptionService::$fail = false;
    $reconcilePaidRetry = $reconcileRetryReconciler->reconcile(array('intro_obligation_uid' => $reconcileRetryUid));
    $reconcilePaidRecords = array_values(\Delnavazan\Platform\Core\Application\ExceptionService::$records);
    $assert($reconcilePaidRetry['state'] === 'already_settled' && count($reconcilePaidRecords) === 1
        && (int) $reconcilePaidRecords[0]['count'] === 1,
        'Retried checkout reconciliation on a paid obligation must record the exception and report already_settled.');
    $recoveryRepository->obligations[4]->state = 'refunded';
    $reconcileRefundedRetry = $reconcileRetryReconciler->reconcile(array('intro_obligation_uid' => $reconcileRetryUid));
    $reconcileRefundedRecords = array_values(\Delnavazan\Platform\Core\Application\ExceptionService::$records);
    $assert($reconcileRefundedRetry['state'] === 'unresolved' && $reconcileRefundedRetry['reason_code'] === 'intro_payment_state_conflict'
        && count($reconcileRefundedRecords) === 1 && (int) $reconcileRefundedRecords[0]['count'] === 2,
        'Checkout reconciliation on a refunded obligation must retry the rejected-reconciliation exception before reporting state conflict.');

    echo "intro-payment-unit: OK\n";
}
