<?php
/**
 * Source contract for No-reservation (Option B) and the payment-secured slot.
 *
 * An unpaid introductory acceptance reserves nothing. Capacity is rechecked and
 * secured only when the verified payment lands; a lost race fails the
 * confirmation, keeps the obligation paid as a credit and opens coordination.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$expect = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $haystack, array $needles, string $message) use ($expect): void {
    foreach ($needles as $needle) $expect(str_contains($haystack, $needle), $message . ' Missing: ' . $needle);
};

$occupancyQuery = $read('src/Core/Infrastructure/Repository/TeacherBookingOccupancyQuery.php');
$canonical = $read('src/Core/Application/CanonicalTeacherOccupancyReadService.php');
$bookingOccupancy = $read('src/Core/Application/BookingTeacherOccupancyReadService.php');
$allocation = $read('src/Core/Application/BookingAllocationService.php');
$response = $read('src/Core/Application/BookingTeacherResponseService.php');
$payment = $read('src/Core/Application/Finance/Intro/IntroPaymentService.php');
$checkout = $read('src/Core/Application/Finance/Intro/IntroCheckoutInitiationService.php');
$repo = $read('src/Core/Infrastructure/Repository/IntroPaymentRepository.php');
$worker = $read('src/Integrations/IntroPaymentExpiryWorker.php');
$plugin = $read('delnavazan-platform.php');
$migration = $read('src/Core/Infrastructure/Migration/Migrator.php');
$catalogue = $read('src/Integrations/Notifications/NotificationCatalogue.php');
$studentWorker = $read('src/Integrations/BookingStudentNotificationWorker.php');
$portal = $read('src/Portals/PortalAuthenticatedReadService.php');
$view = (string) file_get_contents(dirname($root) . '/theme/template-parts/portal/booking-requests.php');

// 1. Unpaid intros reserve nothing; offers still reserve briefly.
$contains($occupancyQuery, array("c.state NOT IN ('failed','cancelled','awaiting_payment')", "o.state='pending'"), 'An unpaid acceptance must not reserve Teacher capacity while a pending offer still does.');
$contains($canonical, array('TeacherBookingOccupancyQuery::committedConfirmationConflicts'), 'Committed confirmations must re-enter canonical capacity through the committed-only query.');
$contains($occupancyQuery, array("c.state IN ('pending_projection','awaiting_conference','retryable','confirmed')"), 'Only committed confirmations may re-enter canonical capacity.');
$expect(!str_contains($canonical, 'TeacherBookingOccupancyQuery::conflicts('), 'The canonical seam must never append pending offers.');
$contains($canonical, array('$excludeBookingRequestId'), 'The canonical seam must pass through the request exclusion.');
$contains($bookingOccupancy, array('$this->canonical->inRange($teacherId,$fromUtc,$untilUtc,$excludeLessonId,$excludeBookingRequestId)', '$unique['), 'The booking occupancy seam must include committed confirmations without double counting.');

// 2. Retirement happens at slot-securing, not at an unpaid acceptance.
$contains($response, array('acceptedLocked($delivery,$now,!$paid)', 'acceptedLocked($locked,$now,!$paid)', 'administratorAcceptedLocked($delivery,$now,!$paid)', "'starts_at_utc'=>(string)\$delivery->starts_at_utc"), 'Only a committed winner may retire competing offers, and acceptance must supply the class start for the payment deadline.');
$contains($allocation, array('if($slotSecured)$this->retireCompetingOffers', 'public function assertPaidSlotAvailable(', 'public function retireOverlappingOffers(', 'CanonicalTeacherOccupancyReadService())->overlapping($teacherId,$start,$end,0,$requestId)', 'return null;'), 'Payment must recheck committed capacity before retiring offers.');

// 3. The payment path secures or fails safely; the money is never lost.
$contains($payment, array(
    'assertPaidSlotAvailable(',
    'retireOverlappingOffers(',
    "'slot_taken_after_payment'",
    "'payment_slot_conflict'",
    "'intro_payment_unreconciled'",
    "'intro_payment_state_conflict'",
), 'Payment settlement must recheck the slot, fail the confirmation on conflict and open coordination.');
$expect(!str_contains($payment, 'notifyUnreconciledPayment') && !str_contains($payment, 'booking.payment_unreconciled.admin'), 'The captured-payment path must not emit the removed notification-catalogue event.');
$expect(str_contains($payment, "if ((string) \$existing->result_state === 'rejected')") && str_contains($payment, "if (\$resultState === 'rejected') \$this->recordRejectedProviderEvent"), 'The internal financial exception must be recorded on first settlement and on an idempotent webhook retry.');
$expect(!preg_match('/slot_taken_after_payment.*STATE_REFUNDED/s', $payment), 'A lost payment race must keep the obligation paid as a credit, never refund it.');
$contains($payment, array('public static function paymentDueAt', 'PAYMENT_DEADLINE_SECONDS', "'payment_due_at' => \$paymentDueAt"), 'Every obligation must be created with min(created_at + 7 days, class start).');
$contains($repo, array('payment_due_at<=%s', 'state=\'pending\''), 'The expiry pass must select only past-due pending obligations.');
$contains($checkout, array('payment_due_at', 'checkout_unavailable'), 'A lapsed payment gate must not open a new checkout session.');

// 4. The expiry worker is registered on the existing two-minute cron.
$contains($worker, array("'dzn_two_minutes'", 'dueObligations', 'expireLapsedObligation'), 'The expiry worker must follow the bounded scheduled-pass pattern.');
$contains($plugin, array('IntroPaymentExpiryWorker::register()'), 'The expiry worker must be registered.');
$contains($migration, array('080_intro_payment_expiry', 'payment_due_at datetime NULL', 'verify_intro_payment_expiry_schema'), 'The deadline column must be migrated and verified.');
$contains($migration, array("WHERE state='pending' AND payment_due_at IS NULL"), 'Pre-migration pending obligations must be backfilled, never left without a deadline.');

// 5. Internal finance exception detection remains, while the retired catalogue notices must
//    never be queued or advertised again.
$expect(!str_contains($catalogue, "self::event('booking.payment_unreconciled.admin'"), 'The removed Intro Payment Captured After Closure event must not remain in the catalogue.');
$expect(!str_contains($catalogue, 'Intro Payment Captured After Closure') && !str_contains($catalogue, 'payment recorded after obligation closed'), 'The removed closure event copy must not remain in the catalogue.');
foreach (array('booking.payment_lapsed.student','booking.payment_lapsed.teacher','booking.payment_conflict.student','booking.payment_conflict.admin') as $retiredEvent) {
    $expect(!str_contains($catalogue, "self::event('" . $retiredEvent . "'"), 'The retired intro notice must not return: ' . $retiredEvent . '.');
}
$expect(!str_contains($payment, 'queueBookingNotification'), 'Lapsed and slot-conflict payments must not queue student or Teacher notices.');
$expect(!str_contains($payment, 'notifyPaymentConflict'), 'The retired slot-conflict admin notice must not be produced.');
$expect(str_contains($payment, "'intro_payment_slot_conflict'") && str_contains($payment, "'payment_deadline_lapsed'"), 'The finance state transition and audit must remain intact.');

// 6. The Student portal exposes the deadline and the lapsed label.
$contains($portal, array('intro.payment_due_at', "'payment_due_at'"), 'The portal read model must expose the payment deadline.');
$contains($view, array('payment_deadline_lapsed', 'مهلت پرداخت گذشته'), 'The Student portal must show that the payment deadline lapsed.');

// 7. Student occupancy is deliberately untouched: a Student's own unpaid intro still blocks them.
$studentOccupancy = $read('src/Core/Infrastructure/Repository/StudentOccupancyQuery.php');
$contains($studentOccupancy, array("'pending_projection','awaiting_conference','retryable','awaiting_payment','confirmed'"), 'Student occupancy keeps the unpaid intro self-scoped.');

// 8. Refunds are cumulative, never terminal on the first partial refund, and every captured-but-
//    refused event is visible to an operator instead of only to the evidence table.
$expect(str_contains($payment, "'refunded_amount_minor' => \$refundedAmount"), 'A refund must record the cumulative refunded amount.');
$expect(str_contains($payment, '$refundedAmount >= (int) $obligation->amount_minor'), 'Only refunds that cover the captured amount may close the obligation as refunded.');
$refundBranch = substr($payment, (int) strpos($payment, '$refundedAmount = (int)'));
$guardPosition = strpos($refundBranch, 'if ($refundedAmount >= (int) $obligation->amount_minor)');
$fullStatePosition = strpos($refundBranch, "\$changes['state'] = self::STATE_REFUNDED");
$expect($guardPosition !== false && $fullStatePosition !== false && $fullStatePosition > $guardPosition, 'A partial refund must not be recorded as a full refund; the state change belongs inside the full-amount guard.');
$contains($payment, array("'intro_payment_refund_exceeds_amount'", '(int) $obligation->amount_minor - (int) ($obligation->refunded_amount_minor ?? 0)'), 'A refund above the remaining captured amount must be refused, never accepted.');
$expect(str_contains($payment, "\$reason === null && \$kind === 'payment_failed'"), 'The failed-event state gate must sit outside the captured-amount branch.');
$contains($payment, array('recordRejectedProviderEvent(', "'intro_payment_unreconciled'", 'recordTrusted(', "'error_code' => \$reason"), 'Every rejected provider event must leave an operator-visible exception record.');
$contains($migration, array('086_intro_payment_reconciliation', 'refunded_amount_minor bigint unsigned NOT NULL DEFAULT 0', 'refunded_amount_minor=amount_minor', 'verify_intro_payment_reconciliation_schema'), 'The refunded amount must be migrated additively and backfilled.');
$expect(str_contains($migration, "\$required[] = '086_intro_payment_reconciliation';"), 'The refunded-amount migration must join the required ledger.');

// 9. A lost webhook is recoverable from the locally owned attempt only, without moving money.
$reconciliation = $read('src/Core/Application/Finance/Intro/IntroCheckoutReconciliationService.php');
$controllerSource = $read('src/Admin/Controller/PaymentExecutionController.php');
$contains($reconciliation, array(
    "CAPABILITY = 'dzn_manage_payment_execution'",
    'array_keys($input) !== array(\'intro_obligation_uid\')',
    'sessionsForObligation(',
    'PaymentExecutionIdempotency::reference($providerReference)',
    'stripe->retrieve($providerReference)',
    'completionEvent(',
    'correlationProblem(',
    'eventProblem(',
    'recordProviderEvent(',
    "'intro_payment_reconciled'",
), 'Recovery must prove the local attempt against Stripe and settle through the existing intro payment authority.');
$expect(!str_contains($reconciliation, 'v1/refunds') && !str_contains($reconciliation, 'StripePaymentAdapter') && !str_contains($reconciliation, '->create('), 'Recovery must never refund, charge or create a provider object.');
$expect(str_contains($reconciliation, "'provider_session_expired'"), 'An attempt Stripe already expired may only be closed locally for a retry.');
$expect(str_contains($controllerSource, "'/admin/payment-execution/intro-payment-reconcile'") && str_contains($controllerSource, 'IntroCheckoutReconciliationService'), 'Recovery must be reachable only through the nonce- and capability-gated admin REST route.');
$contains($repo, array('sessionsForObligation('), 'Recovery reads a bounded set of locally recorded attempts.');

echo "Booking payment slot security contract passed\n";
