<?php
/**
 * Source contract for monthly statement batching, branded statement email and administrator-only
 * manual refunds.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($source, $needle), $message . ': ' . $needle);
};

$finance = $read('src/Admin/Controller/FinanceAdminController.php');
$batch = $read('src/Core/Application/Finance/Statements/TeacherStatementBatchService.php');
$email = $read('src/Core/Application/Finance/Statements/TeacherStatementEmailService.php');
$emailRenderer = $read('src/Core/Application/Finance/Statements/TeacherStatementEmailRenderer.php');
$templateRule = $read('src/Core/Application/Finance/Statements/StatementTemplateRule.php');
$refund = $read('src/Core/Application/Finance/ManualRefundService.php');
$refundPolicy = $read('src/Core/Application/Finance/RefundEvidencePolicy.php');
$refundAssessment = $read('src/Core/Application/Finance/Reporting/StripeRefundAssessmentService.php');
$commercialPayment = $read('src/Core/Application/CommercialPaymentService.php');
$commercialPaymentRepository = $read('src/Core/Infrastructure/Repository/CommercialPaymentRepository.php');
$commercialRule = $read('src/Core/Application/CommercialRule.php');
$refundReview = $read('src/Core/Application/RefundReviewService.php');
$repository = $read('src/Core/Infrastructure/Repository/FinanceStatementRepository.php');
$rule = $read('src/Core/Application/Finance/FinanceRule.php');
$staff = $read('src/Admin/Controller/StaffAccessController.php');
$readService = $read('src/Core/Application/Finance/Read/FinanceAdminReadService.php');

$contains($batch, array(
    'preview(', 'run(', 'teachersWithWork(', 'periodLessons(', 'draft(', 'issue(',
    "':draft:'", "':issue:'", 'statement_batch_month_invalid', 'statement_period_not_elapsed',
    'statement_already_issued', 'One Teacher', 'Email', 'draft_state', 'issue_state', 'email_state', 'enqueue(',
), 'The batch must use the recorded statement authority per Teacher and report isolated results');
$contains($repository, array('teachersWithWork', 'hasEmailEvent', 'canonical_lesson_delivery_outcomes', 'canonical_lesson_schedule_versions'), 'The batch candidate read must use canonical occurrence anchors');

// The declared vocabulary and the written ledger are one fact: every email event carries its real state.
$contains($rule, array(
    "STATEMENT_EVENT_TYPES=array('drafted','issued','payment_recorded','payment_reversed','statement_reopened','adjustment_recorded','superseded','withdrawn','email_queued','email_transport_accepted','email_failed')",
    "STATEMENT_EMAIL_EVENT_TYPES=array('email_queued','email_transport_accepted','email_failed')",
), 'The declared statement-event vocabulary must include the email facts the ledger actually records');
$assert(!str_contains($repository, "event_type='emailed'") && !str_contains($readService, "'emailed'"), 'No statement-email query may name an event type the ledger never writes');
$contains($repository, array('latestEmailEvent', 'FinanceRule::STATEMENT_EMAIL_EVENT_TYPES'), 'The repository must expose the one declared email-event read');
$contains($readService, array('latestEmailEvent'), 'The finance read must delegate to the single email-event query');
$contains($email, array('statement_not_issued', '$observedState', "'from_state' => \$statementState", "'to_state' => \$statementState"), 'The email service must re-check the statement before sending and anchor its event to the observed state');
$assert(!str_contains($email, "'from_state' => 'issued'"), 'A statement-email event must never claim issued → issued unconditionally');

$contains($email, array('TeacherStatementEmailService', 'TeacherStatementEmailRenderer', 'enqueue(', 'processDue(', 'statement_not_issued', 'transport_accepted', 'retryable', 'lease_expires_at', 'delivered_at'), 'Statement email must be issued-only, branded and recorded');
$contains($emailRenderer, array(
    'CommunicationDesignTokens', 'DelnavazanEmailRenderer::renderTrustedHtml', 'BrandIdentity',
    'teacher statement', 'Golden hour', 'Total payable', 'sendRendered',
), 'The email must use the shared Delnavazan shell, palette and typography');
$assert(!str_contains($emailRenderer, 'fonts.googleapis') && !str_contains($emailRenderer, '@import'), 'Statement email must not rely on remote fonts or CSS');
$contains($templateRule, array(
    "DEFAULT_CSS", "#FBF8F2", "#104A4D", "#A33E48", "#D4AB4F", "Vazirmatn, Tahoma, Arial, sans-serif",
    'duration_minutes', 'base_amount', 'bonus_amount', 'صورت‌حساب حقوق مدرس', 'ریز حقوق جلسات',
), 'The web statement template must share the same brand and pay-detail language');
$contains($finance, array(
    'handleStatementBatch', 'handleStatementEmail', 'renderStatementBatch', 'renderRefundWorkspace',
    "add_action('admin_post_dzn_finance_statement_batch'", "add_action('admin_post_dzn_finance_statement_email'",
    "add_action('admin_post_dzn_finance_refund'", "add_action('admin_post_dzn_finance_refund_review'",
    "check_admin_referer('dzn_finance_statement_batch')", "check_admin_referer('dzn_finance_statement_email')",
    "check_admin_referer('dzn_finance_refund')", "check_admin_referer('dzn_finance_refund_review')",
    'Generate monthly statements', 'Queue statement email', 'Record refund', 'Refund review cases',
), 'Finance must expose batching, email and refund actions behind their own nonces');

$contains($refund, array(
    "MANAGE_CAPABILITY = 'dzn_manage_refund_reviews'",
    "PROVIDER_KEY = 'manual'",
    "'evidence_kind' => 'refund'",
    'RefundReviewService', 'recordRefundEvidence', 'refundedMinor',
    'manual_refund_exceeds_remaining', 'manual_refund_already_complete', 'manual_refund_before_settlement',
    'manual_refund_settlement_required', 'manual_refund_amount_required',
    'ManualRefundReservationRepository', 'request_key_digest', 'evidence_key_digest', 'payload_digest',
    'lockAccountRoot', 'sumReserved', 'dzn_manual_refund_before_review', 'existingForEvidence',
    'manual_refund_request_conflict', 'evidence_recorded', 'review_open', 'release(',
), 'Manual refunds must reserve the balance atomically, persist idempotency fingerprints and recover evidence-to-review failures');
$contains($refund, array(
    'RELEASE_REASON_CODES', "'abandoned_before_evidence'", "'duplicate_request'", "'operator_recorded_error'", "'superseded_by_replacement'",
    'acceptedRefundEvidence', 'evidenceByProviderReference', 'evidenceProviderReference', 'recoverAcceptedEvidence',
    'reviewInput', 'routeReview', 'reviewRouteReference',
    'manual_refund_evidence_already_accepted', 'manual_refund_evidence_review_failed',
    'refund_evidence_already_accepted', 'manual_refund_release_reason_invalid',
), 'A manual refund release must use a controlled reason, prove accepted evidence is absent by its deterministic reference and route recovered evidence into an alerted review');
$assert(str_contains($refund, 'in_array($reasonCode, self::RELEASE_REASON_CODES, true)'), 'The release reason must be validated against the declared vocabulary');
$assert(!str_contains($refund, "'/^[a-z0-9_]{3,64}$/D', \$reasonCode"), 'The release reason must never be free-text matched');
$assert(str_contains($refund, 'routeReview(self::reviewRouteReference($reservation), $reviewId)'), 'A manual refund review case must be routed to review_required, never left silently open');
$assert(str_contains($refund, "routeReview('refund-legacy-review:'"), 'The legacy refund recovery path must not leave an unnotified open review case');

$contains($refundPolicy, array(
    "OVER_REFUND_REASON = 'refund_exceeds_settlement'", "'countable_minor'", "'over_refund_minor'", "'remaining_minor'",
), 'The refund rule must name the over-refund and return an explicit, non-floored balance');
$contains($commercialPayment, array(
    'RefundEvidencePolicy::assess', 'acceptedRefundTotalForObligation', 'acceptedChargebackTotalForObligation', 'RefundEvidencePolicy::OVER_REFUND_REASON',
    "'processing_state'=>'rejected'",
), 'Provider refund ingestion must cap a refund at the settled amount, count accepted chargebacks and preserve an over-refund as rejected evidence');
$contains($commercialPaymentRepository, array(
    'acceptedRefundTotalForObligation', 'acceptedChargebackTotalForObligation', "evidence_kind='refund'", "evidence_kind='chargeback'", "processing_state='accepted'",
), 'Accepted refund and chargeback totals must count only their accepted evidence');
$contains($commercialPaymentRepository, array('exposureSum', 'financial_exposure_read_failed', 'get_var', "(string)(\$wpdb->last_error??'')!==''"), 'Accepted exposure aggregates must fail closed on failed database reads instead of coercing to zero');
$contains($read('src/Core/Infrastructure/Repository/IntroPaymentRepository.php'), array('intro_payment_history_read_failed', "!is_array(\$rows)"), 'Intro event-history reads must fail closed instead of coercing to an empty array');
$contains($read('src/Core/Infrastructure/Repository/ManualRefundReservationRepository.php'), array('sumReserved', 'financial_exposure_read_failed', '!is_numeric($value)'), 'Reserved manual-refund balance reads must fail closed instead of coercing to zero');
$assert(str_contains($read('src/Core/Application/Finance/ManualRefundService.php'), 'return $this->payments->acceptedRefundTotalForObligation($obligationId);'), 'Manual refund balance reads must reuse the checked payment repository aggregates');
$contains($commercialRule, array("'refund_exceeds_settlement'"), 'An over-refund must use the controlled commercial exception vocabulary');
$contains($refund, array(
    'refundBalance(', 'over_refund_minor', 'recordOverRefundException', "'manual_refund_over_refund_detected'",
    'RefundEvidencePolicy::OVER_REFUND_REASON',
), 'A manual refund must refuse an over-refund explicitly and route it to a commercial exception');
$assert(str_contains($refund, "'over_refund_minor' => max(0, \$consumed - \$settled)"), 'The over-refund balance must count accepted refunds and chargebacks only, never a concurrent reservation');
$assert(str_contains($refund, "'remaining_minor' => max(0, \$available)"), 'The remaining balance must still subtract outstanding reservations');
$contains($refund, array('chargebackMinor(', 'consumedMinor('), 'The refundable balance must include accepted chargebacks in consumed exposure');
$contains($refundAssessment, array(
    'refundBalance(', 'over_refund_minor', "'over_refund_detected'", 'unresolved_chargeback_minor', "'unresolved_chargeback_review_required'",
), 'The Stripe refund assessment must report an over-refund/unresolved legacy chargeback instead of a silent zero balance');
$contains($finance, array("'manual_refund_over_refund_detected'"), 'The operator must read an explicit over-refund sentence');
$contains($refundReview, array('REFUND_REVIEW_REQUIRED', "'review_required'", 'route_for_review'), 'The provider refund path must keep publishing the review-required intent A1 introduced');
$contains($finance, array('releaseReasonChoices', 'ManualRefundService::RELEASE_REASON_CODES', 'manual_refund_evidence_already_accepted'), 'The release form must offer the controlled reasons and explain the accepted-evidence refusal');
$assert(!str_contains($finance, 'value="operator_released"'), 'The release form must never post a free-text release reason');
$contains($read('src/Core/Infrastructure/Migration/Migrator.php'), array('060_manual_refund_reservations','finance_manual_refund_reservations','finance_manual_refund_events'), 'Schema 060 must persist the refund reservation and append-only event history');
$contains($read('src/Core/Infrastructure/Migration/Migrator.php'), array('061_statement_email_outbox','finance_statement_email_intents','finance_statement_email_attempts'), 'Schema 061 must persist durable statement-email intents and attempts');
$contains($repository, array('teachersWithWork', 'hasEmailEvent'), 'The batch candidate read must remain present');
$contains($refundReview, array("resolution_note'=>\$note === '' ? null : \$note"), 'A manual refund note must be retained on the review case');
$assert(!str_contains($staff, 'dzn_manage_refund_reviews'), 'Refund authority must remain administrator-only, not part of the Finance staff bundle');
$contains($readService, array('refundReviews', 'refunded_minor', 'dzn_view_recurring_authority', 'dzn_view_payment_execution_authority'), 'Refund reads must require the refund/recurring view authority and the canonical payment-execution view authority');
$contains($finance, array('current_user_can(ManualPaymentSettlementService::VIEW_CAPABILITY)', "current_user_can('dzn_view_recurring_authority')"), 'The refund workspace must not render for an operator holding only one of the two read authorities');

/*
 * A recorded refund review may never stay silent. A case is created *for review* — one
 * `opened` → `review_required` history and exactly one REFUND_REVIEW_REQUIRED intent, for the
 * provider path and the human/API path alike — while resolve and dismiss stay human-only.
 */
$reviewRead = $read('src/Core/Application/RefundReviewReadService.php');
$assert(substr_count($refundReview, "'REFUND_REVIEW_REQUIRED',\$actor") === 1, 'A refund review case must publish the review-required intent from exactly one statement');
$contains($refundReview, array(
    "\$state='review_required';",
    "'reason_code'=>\$system?'provider_evidence_received':'recorded_for_review'",
    "\$notified=\$this->publishReviewRequired(\$id,\$actor)",
    "\$this->republishReviewRequired(\$id,\$actor)",
    "dzn_phase_2a2r2_refund_review_notification_deferred",
), 'A recorded refund review must be created for review, publish one intent and retry a failed intent without losing the case');
$assert(str_contains($refundReview, "if(\$operation==='route_for_review')\$notified=\$this->publishReviewRequired(\$caseId,\$actor)"), 'Routing a legacy open case must publish through the same guarded statement');
$contains($refundReview, array(
    "\$this->transition(\$caseId,array('open'),'review_required','route_for_review'",
    "array('open','review_required'),'dismissed','dismiss'",
    "if(!\$case||(string)\$case->state!=='review_required')throw new \\InvalidArgumentException('invalid_refund_review_state');",
), 'Route, resolve and dismiss must stay capability-protected transitions over the recorded states');
$contains($reviewRead, array(
    'notificationGaps', 'platform_outbox', "state IN ('open','review_required')",
    "event_type='REFUND_REVIEW_REQUIRED'", 'LIMIT',
), 'An unresolved review case with no review-required intent must be counted by one bounded read');
$contains($finance, array('notificationGaps(', 'Review alerts missing'), 'The bounded notification-gap count must be visible in the operator refund workspace');

/*
 * Provider refund behaviour: one refund is one money fact, and a refund can never silently exceed
 * the settled amount. These are pure unit checks: the rule and the translator write nothing.
 */
if (!function_exists('wp_salt')) {
    function wp_salt(string $scheme = 'auth'): string { return 'finance-refund-batch-contract-key-material'; }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($value, int $flags = 0) { return json_encode($value, $flags); }
}
require_once $root . '/src/Core/Application/PaymentExecution/ProviderEventTranslator.php';
require_once $root . '/src/Core/Application/PaymentExecution/ProviderEventEnvelope.php';
require_once $root . '/src/Core/Application/PaymentExecution/ProviderVerificationContext.php';
require_once $root . '/src/Core/Application/PaymentExecution/PaymentExecutionIdempotency.php';
require_once $root . '/src/Core/Application/PaymentExecution/StripeProviderMode.php';
require_once $root . '/src/Core/Application/CommercialIdempotency.php';
require_once $root . '/src/Core/Application/Finance/RefundEvidencePolicy.php';
require_once $root . '/src/Integrations/Payment/Stripe/StripeEventTranslator.php';

$policyClass = 'Delnavazan\\Platform\\Core\\Application\\Finance\\RefundEvidencePolicy';
$idempotencyClass = 'Delnavazan\\Platform\\Core\\Application\\CommercialIdempotency';
$translatorClass = 'Delnavazan\\Platform\\Integrations\\Payment\\Stripe\\StripeEventTranslator';
$contextClass = 'Delnavazan\\Platform\\Core\\Application\\PaymentExecution\\ProviderVerificationContext';
$context = new $contextClass('stripe', 1, 'test', 'v1');
// The translator's verify() path is not exercised here, so the instance is built without the
// signature verifier (which would need the secret vault). Translation itself is pure.
$translator = (new ReflectionClass($translatorClass))->newInstanceWithoutConstructor();
$translate = static function (string $json) use ($translator, $context): object {
    $events = $translator->translate($json, array(), $context, '2026-12-01 00:00:00');
    $assertLocal = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
    $assertLocal(is_array($events) && count($events) === 1, 'Expected exactly one translated refund envelope');
    return $events[0];
};
$refundBody = static function (string $type, string $eventId, array $refund): string {
    $object = $type === 'charge.refunded'
        ? array(
            'id' => 'ch_test_refund_cap', 'object' => 'charge', 'amount' => 10000,
            'amount_refunded' => (int) $refund['amount'], 'currency' => 'AUD', 'created' => 1700000000,
            'refunds' => array('data' => array($refund)), 'metadata' => array(),
        )
        : $refund;
    return (string) json_encode(array('id' => $eventId, 'type' => $type, 'livemode' => false, 'data' => array('object' => $object)), JSON_UNESCAPED_SLASHES);
};
$refundFact = static function ($envelope) use ($idempotencyClass): array {
    $reference = (string) ($envelope->evidenceReference() ?? $envelope->eventReference());
    $providerDigest = $idempotencyClass::providerReference($envelope->providerKey(), $reference);
    $obligationReference = $envelope->obligationReference();
    $accountReference = $envelope->providerAccountReference();
    return array(
        'reference' => $providerDigest,
        'fact' => $idempotencyClass::providerFact(array(
            'provider_key' => $envelope->providerKey(), 'provider_reference_digest' => $providerDigest,
            'evidence_kind' => 'refund', 'amount_minor' => $envelope->amountMinor(), 'currency' => $envelope->currency(),
            'obligation_reference_digest' => $obligationReference === null ? null : $idempotencyClass::obligationReference($obligationReference),
            'provider_occurred_at' => $envelope->providerOccurredAt(),
            'provider_account_digest' => $accountReference === null ? null : $idempotencyClass::evidence($accountReference),
            'offer_id' => null, 'obligation_id' => null,
        )),
    );
};

$succeeded = array('id' => 're_test_cap', 'object' => 'refund', 'amount' => 4000, 'currency' => 'AUD', 'status' => 'succeeded', 'created' => 1700000000, 'charge' => 'ch_test_refund_cap');
$chargeEvent = $translate($refundBody('charge.refunded', 'evt_charge_refunded', $succeeded));
$createdEvent = $translate($refundBody('refund.created', 'evt_refund_created', $succeeded));
$updatedEvent = $translate($refundBody('refund.updated', 'evt_refund_updated', $succeeded));
$assert($chargeEvent->eventType() === 'refund_recorded' && $createdEvent->eventType() === 'refund_recorded' && $updatedEvent->eventType() === 'refund_recorded', 'Every succeeded refund delivery must be recordable refund evidence');
$assert($chargeEvent->evidenceReference() === 're_test_cap' && $createdEvent->evidenceReference() === 're_test_cap' && $updatedEvent->evidenceReference() === 're_test_cap', 'charge.refunded, refund.created and refund.updated for one refund must share its re_ identity');
$chargeFact = $refundFact($chargeEvent);
$createdFact = $refundFact($createdEvent);
$updatedFact = $refundFact($updatedEvent);
$assert($chargeFact['reference'] === $createdFact['reference'] && $chargeFact['reference'] === $updatedFact['reference'], 'One refund must have exactly one provider evidence reference');
$assert($chargeFact['fact'] === $createdFact['fact'] && $chargeFact['fact'] === $updatedFact['fact'], 'Redelivering one refund must not produce a second immutable fact');
$uniqueRefunds = array($chargeFact['reference'] => $chargeFact['fact']);
foreach (array($createdFact, $updatedFact) as $duplicate) $uniqueRefunds[$duplicate['reference']] = $duplicate['fact'];
$assert(count($uniqueRefunds) === 1, 'Duplicate charge.refunded/refund.created/refund.updated deliveries must count as one refund');
$assert($chargeEvent->amountMinor() === 4000, 'A duplicate refund delivery must not add a second refund amount');

$pending = array_merge($succeeded, array('status' => 'pending'));
$pendingEvent = $translate($refundBody('refund.created', 'evt_refund_pending', $pending));
$assert($pendingEvent->eventType() === 'refund_pending', 'A pending refund must be recorded as a durable non-money lifecycle fact');
$assert($pendingEvent->evidenceReference() === 're_test_cap', 'A pending refund keeps its own identity until the status update');
$failed = array_merge($succeeded, array('status' => 'failed'));
$failedEvent = $translate($refundBody('refund.updated', 'evt_refund_failed', $failed));
$assert($failedEvent->eventType() === 'refund_failed', 'A failed refund must be recorded as a durable failed lifecycle fact');
$assert($failedEvent->amountMinor() === 4000 && $failedEvent->currency() === 'AUD', 'A failed refund keeps its provider amount and currency');
$succeededUpdate = $translate($refundBody('refund.updated', 'evt_refund_succeeded', array_merge($pending, array('status' => 'succeeded'))));
$assert($succeededUpdate->eventType() === 'refund_recorded', 'refund.updated must record the money once it succeeds');
$assert($refundFact($succeededUpdate)['fact'] === $chargeFact['fact'], 'A status-only refund.updated must not change the refund amount identity');

$disputeBase = array('id' => 'dp_test_cap', 'object' => 'dispute', 'amount' => 4000, 'currency' => 'aud', 'created' => 1700000000, 'charge' => 'ch_test_refund_cap');
$disputeBodyFor = static fn(string $eventId, array $dispute): string => (string) json_encode(array('id' => $eventId, 'type' => 'charge.dispute.updated', 'livemode' => false, 'data' => array('object' => $dispute)), JSON_UNESCAPED_SLASHES);
$pendingDispute = $translate($disputeBodyFor('evt_dispute_pending', array_merge($disputeBase, array('status' => 'needs_response'))));
$assert($pendingDispute->eventType() === 'chargeback_pending', 'A pending dispute must not be counted as an accepted chargeback');
$acceptedDispute = $translate($disputeBodyFor('evt_dispute_lost', array_merge($disputeBase, array('status' => 'lost'))));
$assert($acceptedDispute->eventType() === 'chargeback_recorded', 'A lost dispute is an accepted chargeback');
$assert($acceptedDispute->evidenceReference() === 'dp_test_cap' && $acceptedDispute->amountMinor() === 4000, 'A dispute keeps its provider identity and amount');
$reversedDispute = $translate($disputeBodyFor('evt_dispute_won', array_merge($disputeBase, array('status' => 'won'))));
$assert($reversedDispute->eventType() === 'chargeback_reversed', 'A won dispute is a reversed dispute, not an accepted chargeback');

$exactRefund = $policyClass::assess(10000, 0, 10000);
$assert($exactRefund['accepted'] === true && $exactRefund['countable_minor'] === 10000 && $exactRefund['remaining_minor'] === 0, 'An exact refund must pass and exhaust the balance');
$partialRefund = $policyClass::assess(10000, 4000, 6000);
$assert($partialRefund['accepted'] === true && $partialRefund['remaining_minor'] === 0, 'A refund of exactly the remaining balance must pass');
$overRefund = $policyClass::assess(10000, 0, 12000);
$assert($overRefund['accepted'] === false && $overRefund['reason_code'] === 'refund_exceeds_settlement', 'An over-refund must be flagged with a controlled reason');
$assert($overRefund['countable_minor'] === 0 && $overRefund['remaining_minor'] === 10000 && $overRefund['over_refund_minor'] === 2000, 'A rejected over-refund must be preserved but excluded from the total');
$afterExhaustion = $policyClass::assess(10000, (int) $exactRefund['countable_minor'], 5000);
$assert($afterExhaustion['accepted'] === false && $afterExhaustion['refunded_minor'] === 10000, 'A second refund after exhaustion must not be subtracted twice');
$legacyOver = $policyClass::assess(10000, 12000, 0);
$assert($legacyOver['over_refund_minor'] === 2000 && $legacyOver['remaining_minor'] === 0, 'An existing over-refund must be reported, never floored away');
$chargebackAccepted = $policyClass::assess(10000, 0, 3000, 0, 'AUD', 'AUD', 'chargeback');
$assert($chargebackAccepted['accepted'] === true && $chargebackAccepted['chargeback_minor'] === 3000 && $chargebackAccepted['remaining_minor'] === 7000, 'An accepted chargeback must consume the refundable balance');
$setOff = $policyClass::assess(10000, 4000, 2000, 3000, 'AUD', 'AUD', 'refund');
$assert($setOff['accepted'] === true && $setOff['consumed_minor'] === 9000 && $setOff['remaining_minor'] === 1000, 'Completed refunds and accepted chargebacks must both count toward remaining refundable amount');
$postChargebackRefund = $policyClass::assess(10000, 0, 3000, 8000, 'AUD', 'AUD', 'refund');
$assert($postChargebackRefund['accepted'] === false && $postChargebackRefund['reason_code'] === 'refund_exceeds_settlement' && $postChargebackRefund['countable_minor'] === 0 && $postChargebackRefund['remaining_minor'] === 2000, 'A refund after an accepted chargeback must not over-refund the captured amount');
$overChargeback = $policyClass::assess(10000, 0, 0, 12000, 'AUD', 'AUD', 'chargeback');
$assert($overChargeback['accepted'] === false && $overChargeback['reason_code'] === 'chargeback_exceeds_settlement', 'An over-exposure chargeback must carry its own controlled reason');
$currencyMismatch = $policyClass::assess(10000, 0, 1000, 0, 'AUD', 'USD', 'refund');
$assert($currencyMismatch['accepted'] === false && $currencyMismatch['reason_code'] === 'currency_mismatch' && $currencyMismatch['countable_minor'] === 0 && $currencyMismatch['remaining_minor'] === 10000, 'A mismatched refund currency must be refused without conversion or balance change');


$correction = $read('src/Core/Application/Finance/FinancialEvidenceCorrectionService.php');
$reconciliationController = $read('src/Admin/Controller/FinanceReconciliationController.php');
$contains($correction, array(
    "EVENT_NOTE = 'finance.evidence_correction.info'",
    "EVENT_PROPOSED = 'finance.evidence_correction.mapping_proposed'",
    "EVENT_APPROVED = 'finance.evidence_correction.mapping_approved'",
    "APPROVER_CAPABILITY = 'dzn_manage_payment_providers'",
    'financial_correction_secondary_authorisation_required',
    "PaymentExecutionIdempotency::reference(\$reference)",
    "new PaymentProviderObjectService()",
    'recordTriageNote(',
    'proposeMapping(',
    'approveMapping(',
    'idempotency_key',
    'safe_detail',
    'provider_statement_checked',
    'escalated_to_administrator',
    'evidence_reference_digest',
    'approvalDigest(',
    'financial_correction_approval_audit_pending',
    'financial_correction_obligation_mismatch',
    'financial_correction_currency_mismatch',
    'mappingByReference(',
    'activeMappingForCanonical(',
    'assertAccountMatchesEvidence(',
    'assertEvidenceMatchesObligation(',
    'auditRowMatches(',
), 'Q-8 corrective service must be scoped, schema-correct, recoverable, audited, idempotent and reuse provider-object authority');
$assert(!str_contains($correction, 'provider_reference_digest'), 'The correction service must use the canonical commercial_payment_evidence.evidence_reference_digest column');
$assert(str_contains($correction, "if ((int) \$proposal->actor_id === \$actor) throw new \\RuntimeException('financial_correction_secondary_authorisation_required')"), 'A proposer must not be able to approve their own balance-affecting mapping');
$assert(!str_contains($correction, 'wp_remote_') && !str_contains($correction, 'StripeRefund') && !str_contains($correction, 'refund('), 'Q-8 workflow must perform no provider money movement');
$assert(str_contains($correction, "hash_equals((string) (\$detail['object_reference_digest'] ?? ''), PaymentExecutionIdempotency::reference(\$reference))"), 'Approver must re-enter the exact provider reference digest from the approved proposal');
$assert(str_contains($correction, "'object_reference_digest' => \$referenceDigest") && !preg_match('/[\'\"]safe_detail[\'\"]\s*=>[^\n]*\$reference\b/', $correction), 'Audit detail may store only the provider object digest, never the raw provider reference');
$assert(str_contains($correction, 'self::approvalDigest($proposalId)') && str_contains($correction, "saltedDigest('approve-proposal:' . \$proposalId, 'proposal-approval')"), 'Approval audit identity must be deterministic per proposal so concurrent approvers cannot create duplicate approval events');
$contains($reconciliationController, array(
    'FinancialEvidenceCorrectionService',
    'handleEvidenceNote',
    'handleEvidenceProposeMapping',
    'handleEvidenceApproveMapping',
    'EVIDENCE_APPROVE_ACTION',
    'check_admin_referer(self::EVIDENCE_NOTE_ACTION)',
    'check_admin_referer(self::EVIDENCE_PROPOSE_ACTION)',
    'check_admin_referer(self::EVIDENCE_APPROVE_ACTION)',
    'Proposer cannot self-approve',
    'No provider money movement was performed',
    'financial_correction_approval_audit_pending',
    'financial_correction_obligation_mismatch',
    'financial_correction_currency_mismatch',
    'Triage note',
    'esc_html',
    'esc_attr',
    'esc_url',
), 'Finance reconciliation must expose capability-gated sanitized Q-8 triage/propose/secondary-approval actions with truthful failure messages and escaped output');
$handlers = $reconciliationController;
$assert(strpos($handlers, 'if(!FinancialEvidenceCorrectionService::canInitiate())wp_die') !== false && strpos($handlers, 'if(!FinancialEvidenceCorrectionService::canApprove())wp_die') !== false, 'Q-8 controller handlers must enforce initiate/approve capabilities before processing');
$assert(strpos($handlers, 'check_admin_referer(self::EVIDENCE_NOTE_ACTION)') !== false && strpos($handlers, 'check_admin_referer(self::EVIDENCE_PROPOSE_ACTION)') !== false && strpos($handlers, 'check_admin_referer(self::EVIDENCE_APPROVE_ACTION)') !== false, 'Each Q-8 controller handler must verify its own nonce');
$contains($read('runtime/bin/run-finance-refund-concurrency.sh'), array('DZN_FINANCIAL_EVIDENCE_CORRECTION_TEST=runtime', 'financial-evidence-correction-runtime.php'), 'The Finance runtime suite must execute the real-schema Q-8 correction workflow through the actual provider-object link and audit tables');
require __DIR__ . '/financial-evidence-correction-unit.php';

echo "finance-refund-batch-contract: OK\n";
