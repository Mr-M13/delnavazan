<?php
/**
 * Offline Stripe Checkout test-mode E2E proof. Synthetic local data only.
 *
 * This creates no Checkout Session at Stripe and makes no HTTP request. It proves the production
 * plugin bootstrap registers the provider seam, the dashboard credential-save/activation path works
 * against the real vault, the repaired legacy account reference matches signed webhooks, the canonical
 * evidence/settlement path settles exactly once, replay converges, and the student-owned return read
 * reflects durable database state.
 */
if (getenv('DZN_STRIPE_CHECKOUT_E2E_TEST') !== 'authority' || !defined('WP_CLI') || !WP_CLI
    || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Stripe Checkout test-mode E2E runtime refused.\n");
    exit(1);
}

require __DIR__ . '/phase-2a2r1-fixture.php';

use Delnavazan\Platform\Core\Application\Checkout\{CheckoutRequest, StudentCheckoutReturnReadService, StudentCommercialCheckoutReadService};
use Delnavazan\Platform\Core\Application\PaymentExecution\{PaymentEventIntakeService, PaymentExecutionIdempotency, PaymentExecutionRule, PaymentExecutionSupport, PaymentProviderAccountService, PaymentProviderObjectService, PaymentProviderRegistry, PaymentSecretVault, StripeTestConfigurationService, StripeTestModeReadinessService};
use Delnavazan\Platform\Core\Application\Finance\Intro\{IntroCheckoutInitiationService,IntroPaymentService};
use Delnavazan\Platform\Core\Infrastructure\Migration\Migrator;
use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Integrations\Payment\Stripe\{StripeCheckoutAdapter, StripeVaultCheckoutCredentialSource, StripeWebhookRateLimit};
use Delnavazan\Platform\Core\Application\Finance\ManualRefundService;
use Delnavazan\Platform\Integrations\DeferredFinancialReconciliationHook;
use Delnavazan\Platform\Core\Application\PaymentExecution\PaymentEventRetentionService;

function dzn_checkout_e2e_assert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function dzn_checkout_e2e_key(string $label): string {
    return 'dzn-checkout-e2e-' . $label . '-' . wp_generate_uuid4();
}
function dzn_checkout_e2e_evidence(string $label): array {
    return array('evidence_channel' => 'staff_record', 'evidence_reference' => 'checkout-e2e-' . $label . '-' . wp_generate_uuid4(), 'evidence_at' => gmdate('Y-m-d H:i:s'));
}

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$fixture = get_option('dzn_phase_2a2j_fixture');
dzn_checkout_e2e_assert(is_array($fixture) && count($fixture['sources'] ?? array()) >= 1, 'Phase-J principal fixture required');

dzn_r1_fix_reset(array(
    'commercial_commands', 'commercial_capacity_claim_intervals', 'commercial_capacity_claims', 'commercial_recurring_patterns',
    'commercial_obligation_settlements', 'commercial_payment_facts', 'commercial_payment_evidence', 'commercial_term_funding_plans',
    'commercial_entitlements', 'commercial_purchases', 'commercial_offer_obligations', 'commercial_offer_policies',
    'commercial_offer_adjustments', 'commercial_offers', 'commercial_promotion_redemptions', 'commercial_account_adjustment_events',
    'commercial_account_adjustments', 'commercial_promotions', 'commercial_prices', 'commercial_products', 'commercial_policies',
    'commercial_account_roots', 'commercial_exceptions', 'canonical_continuation_commands', 'canonical_continuation_interventions',
    'canonical_continuation_reservations', 'canonical_continuation_decisions', 'canonical_continuation_cases',
    'canonical_continuation_slot_authorities',
));
foreach (array(
    'checkout_sessions', 'payment_provider_secret_events', 'payment_provider_event_decisions',
    'payment_provider_event_decision_claims', 'payment_provider_events', 'payment_provider_event_receipts',
    'payment_execution_dispatches', 'payment_execution_results', 'payment_execution_attempts', 'payment_execution_commands',
    'payment_provider_secrets', 'payment_provider_object_commands', 'payment_provider_object_events', 'payment_provider_objects',
    'payment_provider_account_commands', 'payment_provider_account_events', 'payment_provider_accounts',
) as $table) {
    dzn_checkout_e2e_assert($wpdb->query("DELETE FROM {$p}{$table}") !== false, 'Failed to reset disposable checkout E2E storage: ' . $table);
}

// The production bootstrap — not this test — must wire the provider seam before any webhook delivery.
dzn_checkout_e2e_assert(PaymentProviderRegistry::hasTranslator('stripe'), 'The production bootstrap did not register the Stripe provider-event translator');
dzn_checkout_e2e_assert(PaymentProviderRegistry::hasExecutionPort('stripe'), 'The production bootstrap did not register the Stripe payment-execution port');
dzn_checkout_e2e_assert(!PaymentExecutionRule::liveExecutionAuthorised('stripe'), 'Registering the execution port must not authorise live Stripe execution');

wp_set_current_user(1);
dzn_r1_fix_availability($fixture['teachers'] ?? array());
$scenario = dzn_r1_fix_scenario($fixture['sources'][0], 'checkout-e2e', 1);
$productId = dzn_r1_fix_product((int) $scenario['course_id'], 'AU', 25000, 'checkout-e2e');
dzn_r1_fix_activate_enrolment((int) $scenario['enrolment_id'], 'checkout-e2e');
dzn_r1_fix_pattern($scenario, 'checkout-e2e');
$offer = dzn_r1_fix_offer($scenario, $productId, 'two_instalments', 'checkout-e2e');
dzn_r1_fix_settle($offer, 1, 'checkout-e2e-first');
$obligation = dzn_r1_fix_obligation($offer, 2);
$obligationId = (int) $obligation['obligation_id'];
$studentId = (int) $wpdb->get_var($wpdb->prepare("SELECT beneficiary_student_id FROM {$p}commercial_offers WHERE id=%d", (int) $offer['offer_id']));
$studentPrincipal = (int) $wpdb->get_var($wpdb->prepare("SELECT wordpress_user_id FROM {$p}student_principal_links WHERE student_id=%d AND status='active' AND active_slot=1 LIMIT 1", $studentId));
dzn_checkout_e2e_assert($studentId > 0 && $studentPrincipal > 0, 'A linked Student principal is required');

// The worker is separate from the Student and contains exactly the bounded payment capabilities.
$worker = wp_insert_user(array('user_login' => 'dzn-checkout-e2e-worker-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(24), 'role' => PaymentExecutionSupport::WORKER_ROLE));
dzn_checkout_e2e_assert((int) $worker > 0, 'Disposable payment worker could not be created');
update_option(PaymentExecutionSupport::WORKER_PRINCIPAL_OPTION, (int) $worker, false);

if (!defined('DZN_PLATFORM_PAYMENT_TEST_VAULT')) define('DZN_PLATFORM_PAYMENT_TEST_VAULT', true);
if (!defined('DZN_STRIPE_CHECKOUT_TEST_MODE_AUTHORIZED')) define('DZN_STRIPE_CHECKOUT_TEST_MODE_AUTHORIZED', true);

/* -------------------------------------------------------------------------------------------------
 * Existing-data compatibility: a legacy dashboard account stored the digest of
 * `delnavazan-stripe-test` while Checkout metadata carried `stripe_test`. Migration 047 must repair
 * exactly that row in place, without duplicating it, before the dashboard is used again.
 * ------------------------------------------------------------------------------------------------- */
$legacyDigest = PaymentExecutionIdempotency::reference('delnavazan-stripe-test');
$canonicalDigest = PaymentExecutionIdempotency::reference(StripeTestConfigurationService::TEST_ACCOUNT_REFERENCE);
$now = gmdate('Y-m-d H:i:s');
dzn_checkout_e2e_assert($wpdb->insert($p . 'payment_provider_accounts', array(
    'uid' => Identifier::uid(), 'reference_code' => StripeTestConfigurationService::TEST_ACCOUNT_REFERENCE,
    'provider_key' => 'stripe', 'mode' => 'test', 'account_reference_digest' => $legacyDigest,
    'state' => 'active', 'execution_state' => 'disabled', 'credential_state' => 'configured',
    'account_version' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1,
)) === 1, 'Legacy Stripe account could not be staged');
$legacyAccountId = (int) $wpdb->insert_id;

update_option('dzn_platform_schema_version', '46', false);
$completed = (array) get_option('dzn_platform_completed_migrations', array());
$completed = array_values(array_filter($completed, static fn($migration): bool => $migration !== '047_stripe_canonical_account_reference'));
update_option('dzn_platform_completed_migrations', $completed, false);
Migrator::maybe_upgrade();

$repaired = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}payment_provider_accounts WHERE id=%d", $legacyAccountId));
dzn_checkout_e2e_assert($repaired !== null, 'The repaired Stripe account disappeared');
dzn_checkout_e2e_assert(hash_equals($canonicalDigest, (string) $repaired->account_reference_digest), 'Migration 047 did not repair the legacy account reference digest');
dzn_checkout_e2e_assert(PaymentProviderAccountService::canonicalReference($repaired) === StripeTestConfigurationService::TEST_ACCOUNT_REFERENCE, 'The repaired account is not canonically correlatable');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_accounts WHERE provider_key='stripe' AND mode='test' AND reference_code=%s", StripeTestConfigurationService::TEST_ACCOUNT_REFERENCE)) === 1, 'Migration 047 must repair in place, never duplicate the account');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_accounts WHERE account_reference_digest=%s", $legacyDigest)) === 0, 'The legacy authority digest must not survive the repair');

/* -------------------------------------------------------------------------------------------------
 * Dashboard credential save through the real production services (no injected substitutes).
 * ------------------------------------------------------------------------------------------------- */
$publishable = 'pk_test_' . str_repeat('P', 24);
$apiKey = 'sk_test_' . str_repeat('A', 24);
$signingSecret = 'whsec_' . str_repeat('B', 32);
$configuration = new StripeTestConfigurationService();
$saved = $configuration->save(array('publishable_key' => $publishable, 'secret_key' => $apiKey, 'webhook_signing_secret' => $signingSecret));
$accountId = (int) $saved['account_id'];
dzn_checkout_e2e_assert($accountId === $legacyAccountId, 'The dashboard save must reuse the repaired account');
dzn_checkout_e2e_assert(($configuration->savedState()['account_reference'] ?? null) === StripeTestConfigurationService::TEST_ACCOUNT_REFERENCE, 'The saved account must expose the canonical reference');

// Persistence without exposure: neither secret may appear in any stored row, and ciphertext must exist.
$storedRows = array_merge(
    $wpdb->get_results("SELECT * FROM {$p}payment_provider_accounts") ?: array(),
    $wpdb->get_results("SELECT * FROM {$p}payment_provider_secrets") ?: array(),
    $wpdb->get_results("SELECT * FROM {$p}payment_provider_secret_events") ?: array()
);
$dump = (string) wp_json_encode($storedRows);
dzn_checkout_e2e_assert(strpos($dump, $apiKey) === false && strpos($dump, $signingSecret) === false, 'A Stripe test secret leaked into durable storage');
$sealed = $wpdb->get_results("SELECT * FROM {$p}payment_provider_secrets") ?: array();
$sealedClasses = array();
foreach ($sealed as $row) {
    dzn_checkout_e2e_assert(trim((string) $row->ciphertext) !== '' && trim((string) $row->nonce) !== '', 'A sealed test credential record is incomplete');
    $sealedClasses[] = (string) $row->secret_class;
}
sort($sealedClasses);
dzn_checkout_e2e_assert($sealedClasses === array('api_key', 'webhook_signing_secret'), 'Both sealed test credentials must be present exactly once');
dzn_checkout_e2e_assert((string) get_option('dzn_stripe_test_publishable_key') === $publishable, 'The publishable test key was not persisted');

// Test Connection is answered locally through WordPress's pre_http_request short-circuit; no network call.
$balanceResponse = array('object' => 'balance', 'livemode' => false, 'available' => array(), 'pending' => array());
$httpFilter = static function ($pre, $args, $url) use ($balanceResponse) {
    if (strpos((string) $url, '/v1/balance') === false) return $pre;
    return array('headers' => array(), 'body' => wp_json_encode($balanceResponse), 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
};
add_filter('pre_http_request', $httpFilter, 10, 3);
$connection = $configuration->testConnection();
remove_filter('pre_http_request', $httpFilter, 10);
dzn_checkout_e2e_assert(($connection['state'] ?? null) === 'success', 'Test Connection must succeed against the local sandbox-balance fixture: ' . (string) ($connection['code'] ?? ''));
$validatedCredentials = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_secret_events WHERE audit_type='validated' AND reason_code='explicit_test_connection_validation'");
dzn_checkout_e2e_assert($validatedCredentials === 2, 'Explicit Test Connection must record non-sensitive validation evidence for both sealed credentials');

$beforeActivation = (new StripeTestModeReadinessService())->read();
dzn_checkout_e2e_assert($beforeActivation['ready'] === true, 'Configuration readiness must be provable before activation');
dzn_checkout_e2e_assert($beforeActivation['checkout_ready'] === false, 'Checkout must stay unavailable before deliberate activation');
dzn_checkout_e2e_assert($beforeActivation['settlement_verified'] === false, 'Unsettled configuration must never claim end-to-end settlement');
foreach (array('translator_registered', 'execution_port_registered', 'test_vault', 'test_account', 'account_reference_binding', 'credentials_stored', 'webhook_endpoint', 'checkout_enabled') as $check) {
    dzn_checkout_e2e_assert(isset($beforeActivation['checks'][$check]), 'Readiness check missing: ' . $check);
}
dzn_checkout_e2e_assert($beforeActivation['checks']['translator_registered']['state'] === 'ready', 'Readiness must observe the bootstrap translator');
dzn_checkout_e2e_assert($beforeActivation['checks']['credentials_stored']['state'] === 'ready', 'Readiness must report sealed credential records without decrypting them');
dzn_checkout_e2e_assert($beforeActivation['checks']['checkout_enabled']['state'] === 'blocked', 'Readiness must report Checkout as not enabled before activation');

// An authenticated operator without payment-provider authority cannot configure or inspect Stripe.
wp_set_current_user($studentPrincipal);
$planRead = (new StudentCommercialCheckoutReadService())->read();
$planRows = array_values(array_filter($planRead['obligations'], static fn(array $row): bool => (string) ($row['offer_uid'] ?? '') === (string) $offer['offer_uid']));
dzn_checkout_e2e_assert(count($planRows) === 2, 'The Student plan projection must expose both ordered obligations');
dzn_checkout_e2e_assert($planRows[0]['plan_kind'] === 'two_instalments', 'The Student plan must preserve the canonical plan kind');
dzn_checkout_e2e_assert((int) $planRows[0]['committed_sessions'] === 12, 'The Student plan must expose the twelve-session commitment');
dzn_checkout_e2e_assert((int) $planRows[0]['offer_amount_due_minor'] === (int) $offer['amount_due_minor'], 'The plan total must be the stored offer total');
dzn_checkout_e2e_assert((int) $planRows[0]['sessions_from'] === 1 && (int) $planRows[0]['sessions_to'] === 6 && (int) $planRows[1]['sessions_from'] === 7 && (int) $planRows[1]['sessions_to'] === 12, 'Each instalment must expose its exact Lesson range');
dzn_checkout_e2e_assert($planRows[0]['payment_state'] === 'paid' && $planRows[1]['payment_state'] === 'required', 'The Student plan must reflect settled and outstanding tranches truthfully');
dzn_checkout_e2e_assert(!array_key_exists('id', $planRows[0]) && !array_key_exists('offer_id', $planRows[0]), 'The Student plan projection must not expose internal row identifiers');
foreach (array(static fn() => $configuration->save(array()), static fn() => (new StripeTestModeReadinessService())->read()) as $unauthorised) {
    try { $unauthorised(); throw new RuntimeException('Unauthorised Stripe access was not refused'); }
    catch (RuntimeException $error) { dzn_checkout_e2e_assert($error->getMessage() === 'Unauthorized', 'Unauthorised Stripe access must fail closed'); }
}
wp_set_current_user(1);

// The activation transition previously failed because it supplied no evidence reference.
$activated = $configuration->activateTestCheckout();
dzn_checkout_e2e_assert(($activated['execution_state'] ?? null) === 'enabled', 'Deliberate test Checkout activation must succeed with authenticated evidence');
$afterActivation = (new StripeTestModeReadinessService())->read();
dzn_checkout_e2e_assert($afterActivation['checkout_ready'] === true, 'Checkout must report ready after deliberate activation');

$credentials = (new StripeVaultCheckoutCredentialSource())->credentials();
dzn_checkout_e2e_assert(is_array($credentials), 'The real vault credential source must resolve the activated account');
dzn_checkout_e2e_assert(hash_equals($apiKey, (string) $credentials['api_key']), 'The vault must return the stored test API key');
dzn_checkout_e2e_assert(hash_equals(StripeTestConfigurationService::TEST_ACCOUNT_REFERENCE, (string) $credentials['account_reference']), 'The credential source must return the canonical account reference');
$accountReference = (string) $credentials['account_reference'];
$selector = $accountReference;

/* -------------------------------------------------------------------------------------------------
 * Hosted Checkout creation through the real adapter, with a local synthetic Stripe response.
 * ------------------------------------------------------------------------------------------------- */
$attemptUid = Identifier::uid();
$obligationReference = (string) $offer['offer_uid'] . ':2';
$request = new CheckoutRequest($studentId, (int) $offer['offer_id'], $obligationId, (int) $obligation['amount_minor'], (string) $offer['currency'], $obligationReference, hash('sha256', 'checkout-e2e:' . $attemptUid), $attemptUid);
$successUrl = home_url('/student-portal/?portal-view=account&checkout=return&attempt=' . rawurlencode($attemptUid));
$cancelUrl = home_url('/student-portal/?portal-view=account&checkout=cancel&attempt=' . rawurlencode($attemptUid));
$expectedFields = StripeCheckoutAdapter::providerFields($request, $successUrl, $cancelUrl, $accountReference);

$capturedBody = array();
$capturedAuthorization = '';
$capturedIdempotency = '';
$sessionReference = 'cs_test_' . bin2hex(random_bytes(16));
$expiresAt = time() + 1800;
$http = static function (string $url, array $options) use (&$capturedBody, &$capturedAuthorization, &$capturedIdempotency, $sessionReference, $expiresAt, $obligation, $offer): array {
    $capturedBody = (array) ($options['body'] ?? array());
    $capturedAuthorization = (string) ($options['headers']['Authorization'] ?? '');
    $capturedIdempotency = (string) ($options['headers']['Idempotency-Key'] ?? '');
    $metadata = array();
    foreach ($capturedBody as $key => $value) {
        if (str_starts_with((string) $key, 'metadata[')) $metadata[substr((string) $key, 9, -1)] = (string) $value;
    }
    $session = array(
        'id' => $sessionReference, 'object' => 'checkout.session', 'mode' => 'payment', 'status' => 'open', 'livemode' => false,
        'url' => 'https://checkout.stripe.com/c/pay/' . $sessionReference, 'expires_at' => $expiresAt,
        'amount_total' => (int) $obligation['amount_minor'], 'currency' => strtolower((string) $offer['currency']),
        'metadata' => $metadata,
    );
    return array('headers' => array(), 'body' => wp_json_encode($session), 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
};
$adapter = new StripeCheckoutAdapter(null, $http);
$created = $adapter->create($request);
dzn_checkout_e2e_assert(($created['state'] ?? null) === 'open', 'The real adapter must create the hosted test session: ' . (string) ($created['reason_code'] ?? ''));
dzn_checkout_e2e_assert(hash_equals($sessionReference, (string) $created['provider_reference']), 'The adapter must return the synthetic provider reference');
dzn_checkout_e2e_assert(str_starts_with($capturedAuthorization, 'Basic '), 'The adapter must authenticate with the stored test key');
dzn_checkout_e2e_assert(hash_equals($request->idempotencyKey(), $capturedIdempotency), 'The adapter must send the command idempotency key');
foreach (array('metadata[obligation_reference]', 'metadata[checkout_attempt_uid]', 'metadata[provider_account_reference]', 'client_reference_id') as $key) {
    dzn_checkout_e2e_assert(hash_equals((string) $expectedFields[$key], (string) ($capturedBody[$key] ?? '')), 'Checkout command correlation is incomplete: ' . $key);
}
dzn_checkout_e2e_assert(hash_equals($accountReference, (string) ($capturedBody['metadata[provider_account_reference]'] ?? '')), 'Checkout metadata must carry the canonical account reference');

// Model the locally persisted result of the guarded creation response; no provider call is made here.
$now = gmdate('Y-m-d H:i:s');
dzn_checkout_e2e_assert($wpdb->insert($p . 'checkout_sessions', array(
    'uid' => $attemptUid, 'student_id' => $studentId, 'offer_id' => (int) $offer['offer_id'], 'obligation_id' => $obligationId,
    'amount_minor' => (int) $obligation['amount_minor'], 'currency' => (string) $offer['currency'], 'state' => 'open', 'active_slot' => 1,
    'request_key_digest' => hash('sha256', $request->idempotencyKey()), 'provider_key' => 'stripe',
    'provider_reference_digest' => PaymentExecutionIdempotency::reference($sessionReference), 'created_at' => $now, 'created_by' => 1,
    'expires_at' => gmdate('Y-m-d H:i:s', $expiresAt), 'closed_at' => null, 'close_reason' => null,
)) === 1, 'Checkout attempt could not be persisted');

$settlementsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", $obligationId));
$priorUser = (int) get_current_user_id();
wp_set_current_user($studentPrincipal);
$beforeWebhook = (new StudentCheckoutReturnReadService())->read(array('attempt_uid' => $attemptUid));
wp_set_current_user($priorUser);
dzn_checkout_e2e_assert(($beforeWebhook['payment_state'] ?? null) === 'processing' && ($beforeWebhook['checkout_state'] ?? null) === 'open', 'Checkout return must report an accepted offer’s unpaid attempt as processing');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", $obligationId)) === $settlementsBefore, 'Checkout return must not settle payment');

$paymentIntentReference = 'pi_' . bin2hex(random_bytes(12));
$bodyFor = static function (string $eventId, string $reference, string $providerAccountReference) use ($sessionReference, $obligation, $offer, $attemptUid, $paymentIntentReference): string {
    return (string) wp_json_encode(array(
        'id' => $eventId, 'type' => 'checkout.session.completed', 'created' => time(),
        'data' => array('object' => array(
            'object' => 'checkout.session', 'id' => $sessionReference, 'livemode' => false, 'status' => 'complete', 'mode' => 'payment', 'payment_status' => 'paid',
            'payment_intent' => $paymentIntentReference,
            'amount_total' => (int) $obligation['amount_minor'], 'currency' => strtolower((string) $offer['currency']),
            'metadata' => array('obligation_reference' => $reference, 'checkout_attempt_uid' => $attemptUid, 'provider_account_reference' => $providerAccountReference),
        )),
    ));
};
$headersFor = static function (string $body) use ($signingSecret): array {
    $timestamp = time();
    return array('stripe-signature' => 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $signingSecret));
};
$intake = new PaymentEventIntakeService();

// A forged body with an otherwise exact Checkout correlation has no authority.
$receiptsBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_receipts");
$validBody = $bodyFor('evt_' . bin2hex(random_bytes(12)), $obligationReference, $accountReference);
$forged = $intake->receive('stripe', $selector, $validBody, array('stripe-signature' => 't=' . time() . ',v1=' . str_repeat('0', 64)));
dzn_checkout_e2e_assert(($forged['verification_state'] ?? null) === 'refused' && ($forged['reason_code'] ?? null) === 'signature_invalid', 'An unverified Checkout webhook must be refused');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_receipts") === $receiptsBefore + 1, 'A refused webhook must still be receipted for observability');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", $obligationId)) === $settlementsBefore, 'An unverified Checkout webhook must settle nothing');

// A correctly signed event for a different account reference still has no account authority.
$accountMismatchBody = $bodyFor('evt_' . bin2hex(random_bytes(12)), $obligationReference, 'stripe_not_this_account');
$accountMismatch = $intake->receive('stripe', $selector, $accountMismatchBody, $headersFor($accountMismatchBody));
dzn_checkout_e2e_assert(($accountMismatch['verification_state'] ?? null) === 'verified', 'An account-mismatched event should be signature-verified first');
$accountMismatchDecision = (string) $wpdb->get_var("SELECT reason_code FROM {$p}payment_provider_event_decisions ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert($accountMismatchDecision === 'unmapped_provider_account', 'A Checkout event naming another account must be refused');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", $obligationId)) === $settlementsBefore, 'An account-mismatched Checkout webhook must settle nothing');

// The exact local session may settle only its own canonical obligation, never metadata for another one.
$mismatchBody = $bodyFor('evt_' . bin2hex(random_bytes(12)), (string) $offer['offer_uid'] . ':1', $accountReference);
$mismatched = $intake->receive('stripe', $selector, $mismatchBody, $headersFor($mismatchBody));
dzn_checkout_e2e_assert(($mismatched['verification_state'] ?? null) === 'verified', 'A mismatched Checkout webhook should be signature-verified before attribution refusal');
$mismatchDecision = (string) $wpdb->get_var("SELECT reason_code FROM {$p}payment_provider_event_decisions ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert($mismatchDecision === 'ambiguous_obligation_attribution', 'A Checkout Session must not settle a different obligation');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", $obligationId)) === $settlementsBefore, 'A mismatched Checkout webhook must settle nothing');

$verified = $intake->receive('stripe', $selector, $validBody, $headersFor($validBody));
dzn_checkout_e2e_assert(($verified['verification_state'] ?? null) === 'verified' && (int) ($verified['status'] ?? 0) === 200, 'The locally signed Checkout webhook must verify');
$settlementsAfter = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", $obligationId));
dzn_checkout_e2e_assert($settlementsAfter === $settlementsBefore + 1, 'The verified Checkout webhook must settle through canonical payment authority exactly once');

// Settlement must leave the student holding a valid R1 entitlement, and receipts must stay secret-free.
$entitlementId = dzn_r1_fix_entitlement((int) $offer['offer_id']);
$entitlement = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_entitlements WHERE id=%d", $entitlementId));
dzn_checkout_e2e_assert($entitlement !== null && (int) $entitlement->beneficiary_student_id === $studentId, 'The settled payment must leave the paying student entitlement valid');
dzn_checkout_e2e_assert(in_array((string) $entitlement->state, array('issued', 'term_bound'), true), 'The student entitlement must stay usable after settlement');
$receiptDump = (string) wp_json_encode($wpdb->get_results("SELECT * FROM {$p}payment_provider_event_receipts") ?: array());
dzn_checkout_e2e_assert(strpos($receiptDump, $apiKey) === false && strpos($receiptDump, $signingSecret) === false, 'Webhook receipts must never contain a credential value');

// A verified refund must be attributed through the mapped PaymentIntent, recorded once per
// refund id, and surfaced as a routed review case; a dispute must do the same as a chargeback.
$refundAmount = intdiv((int) $obligation['amount_minor'], 2);
dzn_checkout_e2e_assert($refundAmount > 0, 'Refund proof requires a positive obligation amount');
$chargeReference = 'ch_' . bin2hex(random_bytes(12));
$refundReference = 're_' . bin2hex(random_bytes(12));
$refundCreated = time() - 30;
$refundObject = array(
    'id' => $refundReference, 'object' => 'refund', 'amount' => $refundAmount,
    'currency' => strtolower((string) $offer['currency']), 'status' => 'succeeded',
    'created' => $refundCreated, 'payment_intent' => $paymentIntentReference, 'charge' => $chargeReference,
);
$chargeBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.refunded', 'created' => $refundCreated + 5, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $chargeReference, 'object' => 'charge', 'livemode' => false,
        'amount' => (int) $obligation['amount_minor'], 'amount_refunded' => $refundAmount,
        'currency' => strtolower((string) $offer['currency']), 'created' => $refundCreated - 60,
        'payment_intent' => $paymentIntentReference, 'refunds' => array('data' => array($refundObject)),
    )),
));
$refundEvidenceBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE evidence_kind='refund'");
$refundCasesBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE kind='refund'");
$chargeRefund = $intake->receive('stripe', $selector, $chargeBody, $headersFor($chargeBody));
dzn_checkout_e2e_assert(($chargeRefund['verification_state'] ?? null) === 'verified' && (int) ($chargeRefund['status'] ?? 0) === 200, 'A verified charge.refunded event must be accepted');
$refundEvidenceAfter = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE evidence_kind='refund'");
dzn_checkout_e2e_assert($refundEvidenceAfter === $refundEvidenceBefore + 1, 'A verified refund must record exactly one refund evidence row');
$refundRow = $wpdb->get_row("SELECT * FROM {$p}commercial_payment_evidence WHERE evidence_kind='refund' ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert($refundRow !== null && (string) $refundRow->processing_state === 'accepted' && (int) $refundRow->amount_minor === $refundAmount, 'The refund evidence must be accepted at the per-refund amount');
$refundCase = $wpdb->get_row("SELECT * FROM {$p}refund_review_cases WHERE kind='refund' ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert($refundCase !== null && (string) $refundCase->state === 'review_required' && $refundCase->academic_consequence === null, 'A verified refund must open and route one review case');
$mappedIntents = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_objects WHERE canonical_kind='obligation' AND canonical_id=%d AND object_kind='intent' AND state='linked'", $obligationId));
dzn_checkout_e2e_assert($mappedIntents === 1, 'The Checkout event must record the PaymentIntent mapping');
$refundCreatedBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => $refundCreated + 6, 'livemode' => false,
    'data' => array('object' => $refundObject),
));
$refundCreatedResult = $intake->receive('stripe', $selector, $refundCreatedBody, $headersFor($refundCreatedBody));
dzn_checkout_e2e_assert(($refundCreatedResult['verification_state'] ?? null) === 'verified' && (int) ($refundCreatedResult['status'] ?? 0) === 200, 'A duplicate refund.created event must be acknowledged');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE evidence_kind='refund'") === $refundEvidenceAfter, 'refund.created must converge on the charge.refunded evidence, not double count it');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE kind='refund'") === $refundCasesBefore + 1, 'refund.created must not create a second review case');
$disputeReference = 'dp_' . bin2hex(random_bytes(12));
$disputeBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.created', 'created' => $refundCreated + 7, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $disputeReference, 'object' => 'dispute', 'amount' => $refundAmount,
        'currency' => strtolower((string) $offer['currency']), 'status' => 'needs_response',
        'created' => $refundCreated, 'charge' => $chargeReference, 'payment_intent' => $paymentIntentReference,
    )),
));
$chargebackBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE evidence_kind='chargeback'");
$disputeCasesBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE kind='chargeback'");
$dispute = $intake->receive('stripe', $selector, $disputeBody, $headersFor($disputeBody));
dzn_checkout_e2e_assert(($dispute['verification_state'] ?? null) === 'verified' && (int) ($dispute['status'] ?? 0) === 200, 'A verified pending dispute must be accepted as a durable lifecycle fact');
$disputeEventId = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$pendingDisputeDecision = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d ORDER BY decision_sequence DESC LIMIT 1", $disputeEventId));
dzn_checkout_e2e_assert($pendingDisputeDecision !== null && (string) $pendingDisputeDecision->decision_state === 'observed' && (string) $pendingDisputeDecision->reason_code === 'chargeback_pending', 'A pending dispute must be recorded as an observed pending lifecycle decision');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE evidence_kind='chargeback'") === $chargebackBefore, 'A pending dispute must not create accepted chargeback evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE kind='chargeback'") === $disputeCasesBefore, 'A pending dispute must not open an accepted-chargeback review case');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='chargeback_pending' AND state='open' AND obligation_id=%d", $obligationId)) === 1, 'A pending dispute must leave one visible open exception');

$disputeLost = array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $refundCreated + 8, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $disputeReference, 'object' => 'dispute', 'amount' => $refundAmount,
        'currency' => strtolower((string) $offer['currency']), 'status' => 'lost',
        'created' => $refundCreated, 'charge' => $chargeReference, 'payment_intent' => $paymentIntentReference,
    )),
);
$disputeLostBody = (string) wp_json_encode($disputeLost);
$disputeLostResult = $intake->receive('stripe', $selector, $disputeLostBody, $headersFor($disputeLostBody));
dzn_checkout_e2e_assert(($disputeLostResult['verification_state'] ?? null) === 'verified' && (int) ($disputeLostResult['status'] ?? 0) === 200, 'A lost dispute must be accepted as authoritative chargeback evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE evidence_kind='chargeback'") === $chargebackBefore + 1, 'A lost dispute must record one accepted chargeback evidence row');
$disputeCase = $wpdb->get_row("SELECT * FROM {$p}refund_review_cases WHERE kind='chargeback' ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert($disputeCase !== null && (string) $disputeCase->state === 'review_required' && (int) $disputeCase->amount_minor === $refundAmount, 'A lost dispute must open and route one chargeback review case');
$chargebackEvidenceRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='chargeback' ORDER BY id DESC LIMIT 1", $obligationId));
dzn_checkout_e2e_assert($chargebackEvidenceRow !== null && (string) $chargebackEvidenceRow->processing_state === 'accepted', 'The accepted chargeback must consume refundable exposure');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='chargeback_pending' AND state='resolved' AND obligation_id=%d", $obligationId)) >= 1, 'Accepting the chargeback must resolve the pending-dispute exception');
$disputeWon = array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $refundCreated + 9, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $disputeReference, 'object' => 'dispute', 'amount' => $refundAmount,
        'currency' => strtolower((string) $offer['currency']), 'status' => 'won',
        'created' => $refundCreated, 'charge' => $chargeReference, 'payment_intent' => $paymentIntentReference,
    )),
);
$disputeWonBody = (string) wp_json_encode($disputeWon);
$disputeWonResult = $intake->receive('stripe', $selector, $disputeWonBody, $headersFor($disputeWonBody));
dzn_checkout_e2e_assert(($disputeWonResult['verification_state'] ?? null) === 'verified' && (int) ($disputeWonResult['status'] ?? 0) === 200, 'A won dispute reversal must be acknowledged');
$reversedChargeback = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $chargebackEvidenceRow->id));
dzn_checkout_e2e_assert($reversedChargeback !== null && (string) $reversedChargeback->processing_state === 'reversed' && (string) $reversedChargeback->reason_code === 'chargeback_reversed', 'A won dispute must reverse the accepted chargeback without deleting its history');
$reversedBalance = (new ManualRefundService())->refundBalance($obligationId);
dzn_checkout_e2e_assert((int) $reversedBalance['chargeback_minor'] === 0 && (int) $reversedBalance['refunded_minor'] === $refundAmount && (int) $reversedBalance['remaining_minor'] === (int) $obligation['amount_minor'] - $refundAmount, 'A reversed dispute must stop consuming the remaining refundable amount while completed refunds still count');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='chargeback_reversed' AND obligation_id=%d", $obligationId)) === 1, 'A reversed dispute must leave one visible reversal exception');

/* -------------------------------------------------------------------------------------------------
 * ORP-FIN-002 / ORP-FIN-003: retained out-of-order refund/chargeback evidence, deferred
 * re-evaluation, failed/pending refunds, currency validation, accepted-chargeback set-off and
 * duplicate-consequence prevention.
 * ------------------------------------------------------------------------------------------------- */
wp_set_current_user(1);
$latestDecisionForEvent = static function (int $eventId) use ($wpdb, $p): ?object {
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d AND reason_code<>'conflicting_provider_event' ORDER BY decision_sequence DESC,id DESC LIMIT 1", $eventId));
};
$scenarioSequence = 0;
$scenarioSourceOffset = 1;
$newFinancialOffer = static function (string $label) use (&$scenarioSequence, &$scenarioSourceOffset, $fixture): array {
    $scenarioSequence++;
    $sources = array_values($fixture['sources']);
    $sourceIndex = $scenarioSourceOffset % max(1, count($sources));
    $scenarioSourceOffset++;
    $source = $sources[$sourceIndex] ?? $sources[0];
    $scenario = dzn_r1_fix_scenario($source, 'fin002-' . $label, $scenarioSequence + 1);
    dzn_r1_fix_activate_enrolment((int) $scenario['enrolment_id'], 'fin002-' . $label);
    dzn_r1_fix_pattern($scenario, 'fin002-' . $label);
    $scenarioProductId = dzn_r1_fix_product((int) $scenario['course_id'], 'AU', 25000, 'fin002-' . $label);
    $offer = dzn_r1_fix_offer($scenario, $scenarioProductId, 'full', 'fin002-' . $label);
    return array('scenario' => $scenario, 'offer' => $offer, 'obligation' => dzn_r1_fix_obligation($offer, 1));
};
$linkObject = static function (int $obligationId, string $kind, string $reference, string $label) use ($accountId): void {
    wp_set_current_user(1);
    (new PaymentProviderObjectService())->link(array(
        'provider_account_id' => $accountId, 'object_kind' => $kind, 'canonical_kind' => 'obligation', 'canonical_id' => $obligationId,
        'object_reference' => $reference, 'evidence_channel' => 'staff_record',
        'evidence_reference' => 'fin002-link-' . $label . '-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
    ), 'fin002-link-' . $label . '-' . bin2hex(random_bytes(6)));
};

// A. Refund before settlement, with exact object mapping: deferred, re-evaluated after settlement,
//    one review case and no duplicate consequence on replay/reordered delivery.
$finA = $newFinancialOffer('pre-settlement-refund');
$offerA = $finA['offer'];
$obligationAId = (int) $finA['obligation']['obligation_id'];
$chargeA = 'ch_' . bin2hex(random_bytes(12));
$linkObject($obligationAId, 'charge', $chargeA, 'pre-refund');
$refundA = 're_' . bin2hex(random_bytes(12));
$refundAObject = array(
    'id' => $refundA, 'object' => 'refund', 'amount' => 5000, 'currency' => strtolower((string) $offerA['currency']),
    'status' => 'succeeded', 'created' => time() - 10, 'charge' => $chargeA,
);
$refundABody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 5, 'livemode' => false,
    'data' => array('object' => $refundAObject),
));
$refundAResult = $intake->receive('stripe', $selector, $refundABody, $headersFor($refundABody));
dzn_checkout_e2e_assert(($refundAResult['verification_state'] ?? null) === 'verified' && (int) ($refundAResult['status'] ?? 0) === 200, 'A verified refund before settlement must be acknowledged, not discarded');
$eventAId = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$deferredRefundA = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund' ORDER BY id DESC LIMIT 1", $obligationAId));
dzn_checkout_e2e_assert($deferredRefundA !== null && (string) $deferredRefundA->processing_state === 'deferred' && (string) $deferredRefundA->reason_code === 'awaiting_settlement' && (int) $deferredRefundA->amount_minor === 5000, 'A refund before settlement must be retained as deferred evidence');
$deferredDecisionA = $latestDecisionForEvent($eventAId);
dzn_checkout_e2e_assert($deferredDecisionA !== null && (string) $deferredDecisionA->decision_state === 'translated' && (string) $deferredDecisionA->reason_code === 'evidence_deferred' && (string) $deferredDecisionA->r2_consequence_state === 'pending' && (int) $deferredDecisionA->commercial_evidence_id === (int) $deferredRefundA->id, 'A refund before settlement must leave an owed deferred decision linked to its evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $deferredRefundA->id)) === 0, 'A deferred refund must not open a review case before settlement');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='refund_evidence_received' AND state='open' AND evidence_id=%d", (int) $deferredRefundA->id)) === 1, 'A deferred refund must remain visible in the commercial exception queue');
$evidenceCountA = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund'", $obligationAId));
$intake->receive('stripe', $selector, $refundABody, $headersFor($refundABody));
$reorderedA = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.updated', 'created' => time() - 3, 'livemode' => false,
    'data' => array('object' => $refundAObject),
));
$intake->receive('stripe', $selector, $reorderedA, $headersFor($reorderedA));
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund'", $obligationAId)) === $evidenceCountA, 'Duplicate and reordered refund deliveries before settlement must not duplicate evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $deferredRefundA->id)) === 0, 'Duplicate/reordered deferred refund events must not open a premature review case');
dzn_r1_fix_settle($offerA, 1, 'fin002-pre-refund-settle');
$acceptedRefundA = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $deferredRefundA->id));
dzn_checkout_e2e_assert($acceptedRefundA !== null && (string) $acceptedRefundA->processing_state === 'accepted' && $acceptedRefundA->reason_code === null, 'Settlement must deterministically re-evaluate the deferred refund into accepted evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='refund' AND state='review_required'", (int) $deferredRefundA->id)) === 1, 'The reconciled refund must open exactly one routed review case');
$reconciledDecisionA = $latestDecisionForEvent($eventAId);
dzn_checkout_e2e_assert($reconciledDecisionA !== null && (string) $reconciledDecisionA->decision_state === 'translated' && (string) $reconciledDecisionA->reason_code === 'evidence_reconciled' && (string) $reconciledDecisionA->r2_consequence_state === 'applied', 'The deferred event decision must converge to an applied reconciled decision');
$balanceA = (new ManualRefundService())->refundBalance($obligationAId);
dzn_checkout_e2e_assert((int) $balanceA['settled_minor'] === 25000 && (int) $balanceA['refunded_minor'] === 5000 && (int) $balanceA['remaining_minor'] === 20000, 'The reconciled refund must consume exactly its partial amount from the refundable balance');
$intake->receive('stripe', $selector, $refundABody, $headersFor($refundABody));
(new PaymentEventIntakeService())->reconcileDeferredFinancialEvidence($obligationAId);
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund'", $obligationAId)) === 1 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $deferredRefundA->id)) === 1, 'Replaying or re-reconciling accepted refund evidence must never duplicate evidence or review consequences');

// Currency mismatch and over-refund facts are preserved as rejected evidence, never converted or counted.
$mismatchRefund = 're_' . bin2hex(random_bytes(12));
$mismatchBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 2, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $mismatchRefund, 'object' => 'refund', 'amount' => 1000, 'currency' => 'usd', 'status' => 'succeeded',
        'created' => time() - 4, 'charge' => $chargeA,
    )),
));
$intake->receive('stripe', $selector, $mismatchBody, $headersFor($mismatchBody));
$mismatchRow = $wpdb->get_row("SELECT * FROM {$p}commercial_payment_evidence WHERE evidence_kind='refund' AND obligation_id=" . $obligationAId . " ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert($mismatchRow !== null && (string) $mismatchRow->processing_state === 'rejected' && (string) $mismatchRow->reason_code === 'currency_mismatch' && (string) $mismatchRow->currency === 'USD', 'A refund in another currency must be preserved as rejected evidence without conversion');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='currency_mismatch' AND evidence_id=%d", (int) $mismatchRow->id)) === 1, 'A currency-mismatched refund must be escalated as a visible exception');
$balanceA = (new ManualRefundService())->refundBalance($obligationAId);
dzn_checkout_e2e_assert((int) $balanceA['remaining_minor'] === 20000 && (int) $balanceA['refunded_minor'] === 5000, 'A rejected currency-mismatched refund must not change the refundable balance');
$exactRemainingRefund = 're_' . bin2hex(random_bytes(12));
$exactBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 1, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $exactRemainingRefund, 'object' => 'refund', 'amount' => 20000, 'currency' => strtolower((string) $offerA['currency']),
        'status' => 'succeeded', 'created' => time() - 3, 'charge' => $chargeA,
    )),
));
$intake->receive('stripe', $selector, $exactBody, $headersFor($exactBody));
$overRefund = 're_' . bin2hex(random_bytes(12));
$overBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time(), 'livemode' => false,
    'data' => array('object' => array(
        'id' => $overRefund, 'object' => 'refund', 'amount' => 100, 'currency' => strtolower((string) $offerA['currency']),
        'status' => 'succeeded', 'created' => time() - 2, 'charge' => $chargeA,
    )),
));
$intake->receive('stripe', $selector, $overBody, $headersFor($overBody));
$overRow = $wpdb->get_row("SELECT * FROM {$p}commercial_payment_evidence WHERE evidence_kind='refund' AND obligation_id=" . $obligationAId . " ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert($overRow !== null && (string) $overRow->processing_state === 'accepted' && (string) $overRow->reason_code === 'refund_exceeds_settlement', 'A verified refund beyond the captured exposure must be preserved in full with an over-exposure reason rather than authorizing further reimbursement');
$balanceA = (new ManualRefundService())->refundBalance($obligationAId);
dzn_checkout_e2e_assert((int) $balanceA['refunded_minor'] === 25100 && (int) $balanceA['remaining_minor'] === 0 && (int) $balanceA['over_refund_minor'] === 100, 'Verified over-exposure must be visible and block any positive refundable remainder');
$manualRefusal = '';
try {
    (new ManualRefundService())->record(array(
        'offer_uid' => (string) $offerA['offer_uid'], 'obligation_sequence' => 1, 'amount' => '1.00',
        'evidence_reference' => 'FIN002-MANUAL-AFTER-EXPOSURE', 'refunded_on' => gmdate('Y-m-d'),
    ), dzn_checkout_e2e_key('fin002-manual-exhausted'));
} catch (\InvalidArgumentException $error) {
    $manualRefusal = $error->getMessage();
}
dzn_checkout_e2e_assert($manualRefusal === 'manual_refund_over_refund_detected', 'A fully consumed/over-exposed obligation must refuse another manual refund and surface the over-exposure exception');

// B. Chargeback before settlement: deferred -> accepted after settlement -> reversed by authoritative state.
// Capture one reference instant so every provider object/event timestamp in this scenario is
// deterministic regardless of wall-clock second boundaries between deliveries.
$disputeBClock = time();
$finB = $newFinancialOffer('pre-settlement-chargeback');
$offerB = $finB['offer'];
$obligationBId = (int) $finB['obligation']['obligation_id'];
$chargeB = 'ch_' . bin2hex(random_bytes(12));
$linkObject($obligationBId, 'charge', $chargeB, 'pre-chargeback');
$disputeB = 'dp_' . bin2hex(random_bytes(12));
$disputeBObject = array(
    'id' => $disputeB, 'object' => 'dispute', 'amount' => 6000, 'currency' => strtolower((string) $offerB['currency']),
    'status' => 'needs_response', 'created' => $disputeBClock - 10, 'charge' => $chargeB,
);
$disputeBPendingBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.created', 'created' => $disputeBClock - 9, 'livemode' => false,
    'data' => array('object' => $disputeBObject),
));
$intake->receive('stripe', $selector, $disputeBPendingBody, $headersFor($disputeBPendingBody));
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='chargeback_pending' AND state='open' AND obligation_id=%d", $obligationBId)) === 1, 'A pre-settlement pending dispute must be visible without counting money');
$disputeBLostObject = array_merge($disputeBObject, array('status' => 'lost'));
$disputeBLostBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $disputeBClock - 8, 'livemode' => false,
    'data' => array('object' => $disputeBLostObject),
));
$intake->receive('stripe', $selector, $disputeBLostBody, $headersFor($disputeBLostBody));
$eventBId = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$deferredChargebackB = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='chargeback' ORDER BY id DESC LIMIT 1", $obligationBId));
dzn_checkout_e2e_assert($deferredChargebackB !== null && (string) $deferredChargebackB->processing_state === 'deferred' && (string) $deferredChargebackB->reason_code === 'awaiting_settlement' && (int) $deferredChargebackB->amount_minor === 6000, 'An accepted chargeback before settlement must be retained as deferred evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='chargeback_pending' AND state='resolved' AND obligation_id=%d", $obligationBId)) === 1, 'A lost dispute must resolve the pending-dispute exception even before settlement');
$decisionB = $latestDecisionForEvent($eventBId);
dzn_checkout_e2e_assert($decisionB !== null && (string) $decisionB->reason_code === 'evidence_deferred' && (string) $decisionB->r2_consequence_state === 'pending', 'A pre-settlement chargeback must leave an owed deferred decision');
dzn_r1_fix_settle($offerB, 1, 'fin002-pre-chargeback-settle');
$acceptedChargebackB = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $deferredChargebackB->id));
dzn_checkout_e2e_assert($acceptedChargebackB !== null && (string) $acceptedChargebackB->processing_state === 'accepted', 'Settlement must re-evaluate the deferred chargeback into accepted evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback' AND state='review_required'", (int) $deferredChargebackB->id)) === 1, 'The reconciled chargeback must open exactly one routed review case');
$balanceB = (new ManualRefundService())->refundBalance($obligationBId);
dzn_checkout_e2e_assert((int) $balanceB['chargeback_minor'] === 6000 && (int) $balanceB['remaining_minor'] === 19000, 'An accepted chargeback must count toward the remaining refundable amount');
$manualRefusalB = '';
try {
    (new ManualRefundService())->record(array(
        'offer_uid' => (string) $offerB['offer_uid'], 'obligation_sequence' => 1, 'amount' => '200.00',
        'evidence_reference' => 'FIN002-MANUAL-AFTER-CHARGEBACK', 'refunded_on' => gmdate('Y-m-d'),
    ), dzn_checkout_e2e_key('fin002-manual-after-chargeback'));
} catch (\InvalidArgumentException $error) {
    $manualRefusalB = $error->getMessage();
}
dzn_checkout_e2e_assert($manualRefusalB === 'manual_refund_exceeds_remaining', 'A manual refund above the remaining balance after an accepted chargeback must fail closed');
$disputeBWonBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $disputeBClock - 7, 'livemode' => false,
    'data' => array('object' => array_merge($disputeBObject, array('status' => 'won'))),
));
$intake->receive('stripe', $selector, $disputeBWonBody, $headersFor($disputeBWonBody));
$reversedB = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $deferredChargebackB->id));
dzn_checkout_e2e_assert($reversedB !== null && (string) $reversedB->processing_state === 'reversed' && (string) $reversedB->reason_code === 'chargeback_reversed', 'A won dispute must reverse the accepted chargeback evidence');
$balanceB = (new ManualRefundService())->refundBalance($obligationBId);
dzn_checkout_e2e_assert((int) $balanceB['chargeback_minor'] === 0 && (int) $balanceB['remaining_minor'] === 25000, 'A reversed dispute must restore the remaining refundable amount');
// A reversal that arrives before any accepted chargeback blocks a later out-of-order loss.
$disputeB2 = 'dp_' . bin2hex(random_bytes(12));
$disputeB2Base = array('id' => $disputeB2, 'object' => 'dispute', 'amount' => 3000, 'currency' => strtolower((string) $offerB['currency']), 'created' => $disputeBClock - 6, 'charge' => $chargeB);
// The won reversal is the later provider event (created -3) delivered first; the earlier lost
// event (created -4) arrives later out of order and must not override the authoritative reversal.
$wonFirstBody = (string) wp_json_encode(array('id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $disputeBClock - 3, 'livemode' => false, 'data' => array('object' => array_merge($disputeB2Base, array('status' => 'won')))));
$intake->receive('stripe', $selector, $wonFirstBody, $headersFor($wonFirstBody));
$lostSecondBody = (string) wp_json_encode(array('id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $disputeBClock - 4, 'livemode' => false, 'data' => array('object' => array_merge($disputeB2Base, array('status' => 'lost')))));
$intake->receive('stripe', $selector, $lostSecondBody, $headersFor($lostSecondBody));
$blockedChargeback = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='chargeback' ORDER BY id DESC LIMIT 1", $obligationBId));
dzn_checkout_e2e_assert($blockedChargeback !== null && (string) $blockedChargeback->processing_state === 'rejected' && (string) $blockedChargeback->reason_code === 'chargeback_reversed', 'An out-of-order accepted chargeback after a reversal marker must be preserved as rejected evidence');
$balanceB = (new ManualRefundService())->refundBalance($obligationBId);
dzn_checkout_e2e_assert((int) $balanceB['remaining_minor'] === 25000, 'A blocked out-of-order chargeback must not consume the refundable balance');

// Pending/failed refund states are durable and visible; a later succeeded update creates the money fact once.
$refundLifecycleB = 're_' . bin2hex(random_bytes(12));
$refundLifecycleObject = array('id' => $refundLifecycleB, 'object' => 'refund', 'amount' => 1000, 'currency' => strtolower((string) $offerB['currency']), 'status' => 'pending', 'created' => time() - 12, 'charge' => $chargeB);
$pendingBodyB = (string) wp_json_encode(array('id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 11, 'livemode' => false, 'data' => array('object' => $refundLifecycleObject)));
$intake->receive('stripe', $selector, $pendingBodyB, $headersFor($pendingBodyB));
$pendingEventB = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$pendingDecisionB = $latestDecisionForEvent($pendingEventB);
dzn_checkout_e2e_assert($pendingDecisionB !== null && (string) $pendingDecisionB->decision_state === 'observed' && (string) $pendingDecisionB->reason_code === 'refund_pending', 'A pending refund must be a durable observed lifecycle fact');
$failedBodyB = (string) wp_json_encode(array('id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.updated', 'created' => time() - 10, 'livemode' => false, 'data' => array('object' => array_merge($refundLifecycleObject, array('status' => 'failed')))));
$intake->receive('stripe', $selector, $failedBodyB, $headersFor($failedBodyB));
$failedEventB = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$failedDecisionB = $latestDecisionForEvent($failedEventB);
dzn_checkout_e2e_assert($failedDecisionB !== null && (string) $failedDecisionB->decision_state === 'observed' && (string) $failedDecisionB->reason_code === 'refund_failed', 'A failed refund must be a durable observed lifecycle fact');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='refund_failed' AND state='open' AND obligation_id=%d", $obligationBId)) === 1, 'A failed refund must be visible as an open exception');
$balanceB = (new ManualRefundService())->refundBalance($obligationBId);
dzn_checkout_e2e_assert((int) $balanceB['refunded_minor'] === 0, 'Pending and failed refunds must not reduce the refundable balance');
$succeededLifecycleBody = (string) wp_json_encode(array('id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.updated', 'created' => time() - 9, 'livemode' => false, 'data' => array('object' => array_merge($refundLifecycleObject, array('status' => 'succeeded')))));
$intake->receive('stripe', $selector, $succeededLifecycleBody, $headersFor($succeededLifecycleBody));
$lifecycleEvidenceB = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund' ORDER BY id DESC LIMIT 1", $obligationBId));
dzn_checkout_e2e_assert($lifecycleEvidenceB !== null && (string) $lifecycleEvidenceB->processing_state === 'accepted' && (int) $lifecycleEvidenceB->amount_minor === 1000, 'A succeeded refund update must record the money fact once');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='refund_failed' AND state='resolved' AND obligation_id=%d", $obligationBId)) === 1, 'A later succeeded refund must resolve the superseded failed-refund exception');
$balanceB = (new ManualRefundService())->refundBalance($obligationBId);
dzn_checkout_e2e_assert((int) $balanceB['refunded_minor'] === 1000 && (int) $balanceB['remaining_minor'] === 24000, 'Only the succeeded refund must count toward the remaining refundable amount');

// C. Delayed payment mapping: an unmapped verified refund is retained, never attached to an unrelated
//    settled obligation, then reconciled deterministically when its object mapping and settlement exist.
$finC = $newFinancialOffer('delayed-mapping');
$offerC = $finC['offer'];
$obligationCId = (int) $finC['obligation']['obligation_id'];
$finD = $newFinancialOffer('unrelated-settled');
$offerD = $finD['offer'];
$obligationDId = (int) $finD['obligation']['obligation_id'];
$chargeC = 'ch_' . bin2hex(random_bytes(12));
$intentC = 'pi_' . bin2hex(random_bytes(12));
$refundC = 're_' . bin2hex(random_bytes(12));
$refundCObject = array(
    'id' => $refundC, 'object' => 'refund', 'amount' => 7000, 'currency' => strtolower((string) $offerC['currency']),
    'status' => 'succeeded', 'created' => time() - 20, 'charge' => $chargeC, 'payment_intent' => $intentC,
    'metadata' => array('provider_account_reference' => $accountReference),
);
$refundCBody = (string) wp_json_encode(array('id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 19, 'livemode' => false, 'data' => array('object' => $refundCObject)));
$intake->receive('stripe', $selector, $refundCBody, $headersFor($refundCBody));
$eventCId = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$unmatchedC = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='refund' AND offer_id IS NULL ORDER BY id DESC LIMIT 1"));
dzn_checkout_e2e_assert($unmatchedC !== null && (string) $unmatchedC->processing_state === 'unmatched' && (string) $unmatchedC->reason_code === 'unmatched_payment_evidence', 'An unmapped verified refund must be retained as unmatched financial evidence');
$unmatchedExceptionC = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE evidence_id=%d AND reason_code='unmatched_payment_evidence' ORDER BY id DESC LIMIT 1", (int) $unmatchedC->id));
$unmatchedDetail = $unmatchedExceptionC ? json_decode((string) $unmatchedExceptionC->safe_detail, true) : null;
dzn_checkout_e2e_assert(is_array($unmatchedDetail) && !empty($unmatchedDetail['deferred_financial_evidence']) && in_array(PaymentExecutionIdempotency::reference($chargeC), (array) ($unmatchedDetail['related_object_digests'] ?? array()), true), 'Unmatched financial evidence must retain digest-only related provider object references');
$decisionC = $latestDecisionForEvent($eventCId);
dzn_checkout_e2e_assert($decisionC !== null && (string) $decisionC->reason_code === 'evidence_deferred' && (string) $decisionC->r2_consequence_state === 'pending', 'An unmapped refund event must remain visibly deferred');
dzn_r1_fix_settle($offerD, 1, 'fin002-unrelated-settle');
$stillUnmatchedC = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $unmatchedC->id));
dzn_checkout_e2e_assert($stillUnmatchedC !== null && (string) $stillUnmatchedC->processing_state === 'unmatched' && $stillUnmatchedC->obligation_id === null, 'A settlement of an unrelated obligation must never attach unmatched refund evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $unmatchedC->id)) === 0, 'Permanent mapping failure must remain an open unmatched exception without a false review case');
wp_set_current_user(1);
dzn_r1_fix_settle($offerC, 1, 'fin002-delayed-settle');
$afterSettleC = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $unmatchedC->id));
dzn_checkout_e2e_assert($afterSettleC !== null && (string) $afterSettleC->processing_state === 'unmatched', 'A settlement without the delayed mapping must leave unmatched evidence preserved, not guessed');
$linkObject($obligationCId, 'intent', $intentC, 'delayed-intent');
$reconciledC = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $unmatchedC->id));
dzn_checkout_e2e_assert($reconciledC !== null && (string) $reconciledC->processing_state === 'accepted' && (int) $reconciledC->obligation_id === $obligationCId && (int) $reconciledC->offer_id === (int) $offerC['offer_id'], 'Delayed payment mapping plus settlement must deterministically attribute and accept the retained refund');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='refund'", (int) $unmatchedC->id)) === 1, 'The reconciled delayed-mapping refund must open one routed review case');
$resolvedUnmatchedC = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE id=%d", (int) $unmatchedExceptionC->id));
dzn_checkout_e2e_assert($resolvedUnmatchedC !== null && (string) $resolvedUnmatchedC->state === 'resolved', 'The original unmatched exception must be resolved only after exact attribution');
$reconciledDecisionC = $latestDecisionForEvent($eventCId);
dzn_checkout_e2e_assert($reconciledDecisionC !== null && (string) $reconciledDecisionC->reason_code === 'evidence_reconciled' && (int) $reconciledDecisionC->obligation_id === $obligationCId, 'The unmapped refund event decision must converge after delayed reconciliation');
dzn_checkout_e2e_assert((new ManualRefundService())->refundBalance($obligationCId)['remaining_minor'] === 18000, 'The delayed-mapping refund must consume its exact amount from the settled obligation');
dzn_checkout_e2e_assert((new ManualRefundService())->refundBalance($obligationDId)['remaining_minor'] === 25000, 'The unrelated settled obligation must remain untouched');

// E. Worker interruption/retry: if settlement reconciliation does not run, redelivery completes the
//    deferred evidence and consequence exactly once.
$finE = $newFinancialOffer('worker-retry');
$offerE = $finE['offer'];
$obligationEId = (int) $finE['obligation']['obligation_id'];
$chargeE = 'ch_' . bin2hex(random_bytes(12));
$linkObject($obligationEId, 'charge', $chargeE, 'worker-retry');
// P. Deferred evidence whose mapping was detached before settlement must not post against the
//    old obligation or open a review case; the visible attribution exception remains.
$detachedIntentE = 'pi_' . bin2hex(random_bytes(12));
$detachedChargeE = 'ch_' . bin2hex(random_bytes(12));
$detachedRefundE = 're_' . bin2hex(random_bytes(12));
$detachedRefundEBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 22, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $detachedRefundE, 'object' => 'refund', 'amount' => 6000, 'currency' => strtolower((string) $offerE['currency']),
        'status' => 'succeeded', 'created' => time() - 23, 'charge' => $detachedChargeE, 'payment_intent' => $detachedIntentE,
        'metadata' => array('provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $detachedRefundEBody, $headersFor($detachedRefundEBody));
$unmatchedDetachedE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='refund' AND evidence_reference_digest=%s", \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $detachedRefundE)));
dzn_checkout_e2e_assert($unmatchedDetachedE !== null && (string) $unmatchedDetachedE->processing_state === 'unmatched', 'The detached-mapping fixture refund must first be retained unmatched');
wp_set_current_user(1);
$detachLinkE = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationEId,
    'object_reference' => $detachedIntentE, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-detached-link-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-detached-link'));
$deferredDetachedE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $unmatchedDetachedE->id));
dzn_checkout_e2e_assert($deferredDetachedE !== null && (string) $deferredDetachedE->processing_state === 'deferred' && (int) $deferredDetachedE->obligation_id === $obligationEId, 'The mapped refund before settlement must become deferred with its mapping proof');
$deferredDetailE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE evidence_id=%d AND reason_code='refund_evidence_received' ORDER BY id DESC LIMIT 1", (int) $unmatchedDetachedE->id));
$deferredMetaE = $deferredDetailE ? json_decode((string) $deferredDetailE->safe_detail, true) : null;
dzn_checkout_e2e_assert(is_array($deferredMetaE) && in_array((int) $detachLinkE['provider_object_id'], array_map('intval', (array) ($deferredMetaE['attribution_mapping_ids'] ?? array())), true), 'The deferred exception must persist the exact mapping identity that provisionally attributed it');
wp_set_current_user(1);
$detachedE = (new PaymentProviderObjectService())->detach((int) $detachLinkE['provider_object_id'], dzn_checkout_e2e_evidence('fin002-detached-mapping'), dzn_checkout_e2e_key('fin002-detached-mapping'));
dzn_checkout_e2e_assert((string) ($detachedE['state'] ?? '') === 'detached', 'The provisional mapping must detach before settlement');
// P2. An event that was already mapped at intake takes the direct-to-deferred path; its mapping
//     proof must still be persisted so detaching the mapping before settlement blocks posting.
$directIntentE = 'pi_' . bin2hex(random_bytes(12));
$directChargeE = 'ch_' . bin2hex(random_bytes(12));
$directRefundE = 're_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
$directLinkE = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationEId,
    'object_reference' => $directIntentE, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-direct-link-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-direct-link'));
$directRefundEBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 21, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $directRefundE, 'object' => 'refund', 'amount' => 5000, 'currency' => strtolower((string) $offerE['currency']),
        'status' => 'succeeded', 'created' => time() - 22, 'charge' => $directChargeE, 'payment_intent' => $directIntentE,
        'metadata' => array('provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $directRefundEBody, $headersFor($directRefundEBody));
$directEvidenceE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='refund' AND evidence_reference_digest=%s", \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $directRefundE)));
dzn_checkout_e2e_assert($directEvidenceE !== null && (string) $directEvidenceE->processing_state === 'deferred' && (int) $directEvidenceE->obligation_id === $obligationEId, 'An already-mapped event before settlement must take the direct deferred path');
$directDetailE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE evidence_id=%d AND reason_code='refund_evidence_received' ORDER BY id DESC LIMIT 1", (int) $directEvidenceE->id));
$directMetaE = $directDetailE ? json_decode((string) $directDetailE->safe_detail, true) : null;
dzn_checkout_e2e_assert(is_array($directMetaE) && ($directMetaE['attribution_source'] ?? null) === 'mapping' && in_array((int) $directLinkE['provider_object_id'], array_map('intval', (array) ($directMetaE['attribution_mapping_ids'] ?? array())), true) && in_array(PaymentExecutionIdempotency::reference($directIntentE), (array) ($directMetaE['related_object_digests'] ?? array()), true), 'Direct deferred evidence must persist its mapping source, mapping identity and related-object digests');
wp_set_current_user(1);
$directDetachedE = (new PaymentProviderObjectService())->detach((int) $directLinkE['provider_object_id'], dzn_checkout_e2e_evidence('fin002-direct-detach'), dzn_checkout_e2e_key('fin002-direct-detach'));
dzn_checkout_e2e_assert((string) ($directDetachedE['state'] ?? '') === 'detached', 'The direct-path mapping must detach before settlement');
// P3. A new contradictory mapping for another object named by the same event blocks posting while
//     the original mapping remains active.
$conflictIntentE = 'pi_' . bin2hex(random_bytes(12));
$conflictRefundE = 're_' . bin2hex(random_bytes(12));
$conflictRefundEBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 20, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $conflictRefundE, 'object' => 'refund', 'amount' => 5500, 'currency' => strtolower((string) $offerE['currency']),
        'status' => 'succeeded', 'created' => time() - 21, 'charge' => $chargeE, 'payment_intent' => $conflictIntentE,
        'metadata' => array('provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $conflictRefundEBody, $headersFor($conflictRefundEBody));
$conflictEvidenceE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='refund' AND evidence_reference_digest=%s", \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $conflictRefundE)));
dzn_checkout_e2e_assert($conflictEvidenceE !== null && (string) $conflictEvidenceE->processing_state === 'deferred' && (int) $conflictEvidenceE->obligation_id === $obligationEId, 'The contradictory-mapping fixture must first be deferred through its active original mapping');
$conflictDetailE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE evidence_id=%d AND reason_code='refund_evidence_received' ORDER BY id DESC LIMIT 1", (int) $conflictEvidenceE->id));
$conflictMetaE = $conflictDetailE ? json_decode((string) $conflictDetailE->safe_detail, true) : null;
dzn_checkout_e2e_assert(is_array($conflictMetaE) && in_array(PaymentExecutionIdempotency::reference($conflictIntentE), (array) ($conflictMetaE['related_object_digests'] ?? array()), true) && in_array(PaymentExecutionIdempotency::reference($chargeE), (array) ($conflictMetaE['related_object_digests'] ?? array()), true), 'Direct deferred proof must retain every related provider-object digest named by the event');
wp_set_current_user(1);
$contradictLinkE = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationBId,
    'object_reference' => $conflictIntentE, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-contradict-link-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-contradict-link'));
dzn_checkout_e2e_assert((string) ($contradictLinkE['state'] ?? '') === 'linked', 'The contradictory mapping for the other named object must be created while the original mapping stays active');
$refundE = 're_' . bin2hex(random_bytes(12));
$refundEObject = array('id' => $refundE, 'object' => 'refund', 'amount' => 4000, 'currency' => strtolower((string) $offerE['currency']), 'status' => 'succeeded', 'created' => time() - 18, 'charge' => $chargeE);
$refundEBody = (string) wp_json_encode(array('id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 17, 'livemode' => false, 'data' => array('object' => $refundEObject)));
$intake->receive('stripe', $selector, $refundEBody, $headersFor($refundEBody));
$deferredE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund' ORDER BY id DESC LIMIT 1", $obligationEId));
dzn_checkout_e2e_assert($deferredE !== null && (string) $deferredE->processing_state === 'deferred', 'The retry scenario requires deferred refund evidence');
remove_action(DeferredFinancialReconciliationHook::HOOK, array(DeferredFinancialReconciliationHook::class, 'handle'), 10);
dzn_r1_fix_settle($offerE, 1, 'fin002-worker-retry-settle');
add_action(DeferredFinancialReconciliationHook::HOOK, array(DeferredFinancialReconciliationHook::class, 'handle'), 10, 1);
$interruptedE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $deferredE->id));
dzn_checkout_e2e_assert($interruptedE !== null && (string) $interruptedE->processing_state === 'deferred', 'A skipped reconciliation hook must leave the retained evidence visible as deferred after settlement');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $deferredE->id)) === 0, 'An interrupted reconciliation must not fabricate a review case');
DeferredFinancialReconciliationHook::runMaintenance();
$recoveredE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $deferredE->id));
dzn_checkout_e2e_assert($recoveredE !== null && (string) $recoveredE->processing_state === 'accepted', 'The Finance maintenance sweep must recover the interrupted reconciliation without requiring webhook redelivery');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $deferredE->id)) === 1, 'Retry recovery must open the review case exactly once');
$balanceE = (new ManualRefundService())->refundBalance($obligationEId);
dzn_checkout_e2e_assert((int) $balanceE['refunded_minor'] === 4000 && (int) $balanceE['remaining_minor'] === 21000, 'Retry recovery must count the refund exactly once');
$afterDetachE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $unmatchedDetachedE->id));
dzn_checkout_e2e_assert($afterDetachE !== null && (string) $afterDetachE->processing_state === 'deferred', 'A deferred fact whose mapping was detached before settlement must not post as accepted');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $unmatchedDetachedE->id)) === 0, 'A detached-mapping deferred fact must not open a review case');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='ambiguous_obligation_attribution' AND evidence_id=%d AND state='open'", (int) $unmatchedDetachedE->id)) >= 1, 'A detached-mapping deferred fact must remain visibly blocked for attribution review');
dzn_checkout_e2e_assert((int) $balanceE['refunded_minor'] === 4000 && (int) $balanceE['remaining_minor'] === 21000, 'The detached-mapping deferred fact must not consume the old obligation balance');
$afterDirectE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $directEvidenceE->id));
dzn_checkout_e2e_assert($afterDirectE !== null && (string) $afterDirectE->processing_state === 'deferred', 'Direct deferred evidence whose mapping was detached before settlement must not post as accepted');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $directEvidenceE->id)) === 0, 'Direct detached-mapping deferred evidence must not open a review case');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='ambiguous_obligation_attribution' AND evidence_id=%d AND state='open'", (int) $directEvidenceE->id)) >= 1, 'Direct detached-mapping deferred evidence must remain visibly blocked for attribution review');
$afterConflictE = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $conflictEvidenceE->id));
dzn_checkout_e2e_assert($afterConflictE !== null && (string) $afterConflictE->processing_state === 'deferred', 'A contradictory new mapping for another related object must block posting while the original mapping remains active');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $conflictEvidenceE->id)) === 0, 'Contradictory mapping deferred evidence must not open a review case');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='ambiguous_obligation_attribution' AND evidence_id=%d AND state='open'", (int) $conflictEvidenceE->id)) >= 1, 'Contradictory mapping deferred evidence must remain visibly blocked for attribution review');
dzn_checkout_e2e_assert((int) (new ManualRefundService())->refundBalance($obligationEId)['remaining_minor'] === 21000, 'Neither direct detached nor contradictory mapping evidence may consume the old obligation balance');

// F. Foreign-account mapping cannot attribute evidence from the verified account; delayed linkage
//    after settlement is recovered by the mapping hook/maintenance path.
$finF = $newFinancialOffer('foreign-account');
$offerF = $finF['offer'];
$obligationFId = (int) $finF['obligation']['obligation_id'];
wp_set_current_user(1);
$foreignAccount = (new PaymentProviderAccountService())->register(array(
    'provider_key' => 'stripe', 'mode' => 'test', 'reference_code' => 'foreign-' . bin2hex(random_bytes(4)),
    'account_reference' => 'acct-foreign-' . bin2hex(random_bytes(5)), 'execution_state' => 'disabled', 'credential_state' => 'configured',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fin002-foreign-account-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-foreign-account'));
$foreignAccountId = (int) $foreignAccount['provider_account_id'];
$foreignSuspended = (new PaymentProviderAccountService())->suspend($foreignAccountId, dzn_checkout_e2e_evidence('fin002-foreign-account-suspend'), dzn_checkout_e2e_key('fin002-foreign-account-suspend'));
dzn_checkout_e2e_assert((string)($foreignSuspended['state'] ?? '') === 'suspended', 'The foreign-account fixture must be suspended and never remain a second active Stripe test account');
$intentF = 'pi_' . bin2hex(random_bytes(12));
$chargeF = 'ch_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
(new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $foreignAccountId, 'object_kind' => 'intent', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationFId,
    'object_reference' => $intentF, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-foreign-link-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-foreign-link'));
dzn_r1_fix_settle($offerF, 1, 'fin002-foreign-settle');
$refundF = 're_' . bin2hex(random_bytes(12));
$refundFBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time(), 'livemode' => false,
    'data' => array('object' => array(
        'id' => $refundF, 'object' => 'refund', 'amount' => 2500, 'currency' => strtolower((string) $offerF['currency']),
        'status' => 'succeeded', 'created' => time() - 2, 'charge' => $chargeF, 'payment_intent' => $intentF,
    )),
));
$intake->receive('stripe', $selector, $refundFBody, $headersFor($refundFBody));
$unmatchedF = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_reference_digest IS NULL AND provider_key='stripe' AND evidence_kind='refund' AND processing_state='unmatched' ORDER BY id DESC LIMIT 1"));
dzn_checkout_e2e_assert($unmatchedF !== null, 'A refund supported only by a foreign-account mapping must remain unmatched evidence');
$unmatchedExceptionF = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE evidence_id=%d AND reason_code='unmatched_payment_evidence' ORDER BY id DESC LIMIT 1", (int) $unmatchedF->id));
$unmatchedDetailF = $unmatchedExceptionF ? json_decode((string) $unmatchedExceptionF->safe_detail, true) : null;
dzn_checkout_e2e_assert(is_array($unmatchedDetailF) && (int) ($unmatchedDetailF['provider_account_id'] ?? 0) === $accountId, 'Unmatched financial evidence must bind its recovery to the verified provider account');
DeferredFinancialReconciliationHook::runMaintenance();
$stillUnmatchedF = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $unmatchedF->id));
dzn_checkout_e2e_assert($stillUnmatchedF !== null && (string) $stillUnmatchedF->processing_state === 'unmatched' && $stillUnmatchedF->obligation_id === null, 'A foreign-account mapping must never debit the target obligation even during recovery');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund' AND processing_state='accepted'", $obligationFId)) === 0, 'No accepted refund may exist for a foreign-account-only mapping');

// G. Legacy accepted chargeback rows without the authoritative lifecycle marker remain visible as
//    unresolved exposure and block manual refunds rather than being silently trusted or ignored.
$legacyPurchaseId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_purchases WHERE offer_id=%d", (int) $offerF['offer_id']));
$legacyObligation = $wpdb->get_row($wpdb->prepare("SELECT obligation_reference_digest FROM {$p}commercial_offer_obligations WHERE id=%d", $obligationFId));
$wpdb->insert($p . 'commercial_payment_evidence', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'provider_key' => 'stripe', 'provider_account_digest' => null, 'provider_mode' => 'test',
    'evidence_reference_digest' => hash('sha256', 'legacy-chargeback-' . bin2hex(random_bytes(8))),
    'evidence_fact_digest' => hash('sha256', 'legacy-chargeback-fact-' . bin2hex(random_bytes(8))),
    'evidence_kind' => 'chargeback', 'amount_minor' => 25000, 'currency' => (string) $offerF['currency'],
    'obligation_reference_digest' => (string) $legacyObligation->obligation_reference_digest,
    'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'ingested_at' => gmdate('Y-m-d H:i:s'),
    'processing_state' => 'accepted', 'reason_code' => null, 'offer_id' => (int) $offerF['offer_id'],
    'purchase_id' => $legacyPurchaseId, 'obligation_id' => $obligationFId, 'created_at' => gmdate('Y-m-d H:i:s'), 'created_by' => 1,
));
$legacyBalanceF = (new ManualRefundService())->refundBalance($obligationFId);
dzn_checkout_e2e_assert((int) $legacyBalanceF['unresolved_chargeback_minor'] === 25000 && (int) $legacyBalanceF['remaining_minor'] === 0, 'A legacy accepted chargeback row must be surfaced as unresolved blocking exposure');
$legacyRefusal = '';
try {
    (new ManualRefundService())->record(array(
        'offer_uid' => (string) $offerF['offer_uid'], 'obligation_sequence' => 1, 'amount' => '1.00',
        'evidence_reference' => 'FIN002-MANUAL-LEGACY-CHARGEBACK', 'refunded_on' => gmdate('Y-m-d'),
    ), dzn_checkout_e2e_key('fin002-manual-legacy-chargeback'));
} catch (\InvalidArgumentException $error) {
    $legacyRefusal = $error->getMessage();
}
dzn_checkout_e2e_assert($legacyRefusal === 'manual_refund_unresolved_chargeback_review_required', 'A legacy accepted chargeback without lifecycle proof must block manual refunds for finance review');

// H. A verified financial event whose amount/currency cannot enter exact evidence is retained as
//    a non-prunable observed decision plus visible exception, never discarded or pruned.
$unresolvableRefund = 're_' . bin2hex(random_bytes(12));
$unresolvableBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time(), 'livemode' => false,
    'data' => array('object' => array(
        'id' => $unresolvableRefund, 'object' => 'refund', 'amount' => 1000, 'currency' => 'zzz',
        'status' => 'succeeded', 'created' => time() - 2, 'charge' => $chargeA,
    )),
));
$unresolvableResult = $intake->receive('stripe', $selector, $unresolvableBody, $headersFor($unresolvableBody));
dzn_checkout_e2e_assert(($unresolvableResult['verification_state'] ?? null) === 'verified' && (int) ($unresolvableResult['status'] ?? 0) === 200, 'A verified financial event with an unsupported currency must be acknowledged and retained');
$unresolvableEventId = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$unresolvableDecision = $latestDecisionForEvent($unresolvableEventId);
dzn_checkout_e2e_assert($unresolvableDecision !== null && (string) $unresolvableDecision->decision_state === 'observed' && (string) $unresolvableDecision->reason_code === 'financial_evidence_unresolvable', 'An unresolvable financial fact must be a durable observed decision rather than a prunable refusal');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_reference_digest=%s", PaymentExecutionIdempotency::reference($unresolvableRefund))) === 0, 'An unsupported-currency fact must not create invalid R1 evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='financial_evidence_unresolvable' AND state='open' AND obligation_id=%d", $obligationAId)) === 1, 'An unresolvable financial fact must remain visible to finance');
$incompleteRefund = 're_' . bin2hex(random_bytes(12));
$incompleteBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time(), 'livemode' => false,
    'data' => array('object' => array(
        'id' => $incompleteRefund, 'object' => 'refund', 'amount' => 1000, 'status' => 'succeeded',
        'created' => time() - 2, 'charge' => $chargeA,
    )),
));
$incompleteResult = $intake->receive('stripe', $selector, $incompleteBody, $headersFor($incompleteBody));
dzn_checkout_e2e_assert(($incompleteResult['verification_state'] ?? null) === 'verified', 'A financial event missing its currency pair must be acknowledged and retained');
$incompleteEventId = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$incompleteDecision = $latestDecisionForEvent($incompleteEventId);
dzn_checkout_e2e_assert($incompleteDecision !== null && (string) $incompleteDecision->decision_state === 'observed' && (string) $incompleteDecision->reason_code === 'financial_evidence_unresolvable', 'An incomplete amount/currency pair must remain a durable observed unresolvable fact');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='financial_evidence_unresolvable' AND state='open' AND obligation_id=%d", $obligationAId)) >= 1, 'An incomplete amount/currency pair must remain visible to finance');

// I. Mapping before settlement must converge: unmatched evidence attributed to an obligation
//    without settlement becomes deferred with its attribution metadata, and later settlement accepts it.
$finI = $newFinancialOffer('mapping-before-settlement');
$offerI = $finI['offer'];
$obligationIId = (int) $finI['obligation']['obligation_id'];
$chargeI = 'ch_' . bin2hex(random_bytes(12));
$refundI = 're_' . bin2hex(random_bytes(12));
$refundICreated = time() - 20;
$refundIBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 19, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $refundI, 'object' => 'refund', 'amount' => 7000, 'currency' => strtolower((string) $offerI['currency']),
        'status' => 'succeeded', 'created' => $refundICreated, 'charge' => $chargeI,
        'metadata' => array('provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $refundIBody, $headersFor($refundIBody));
$eventIId = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$unmatchedI = $wpdb->get_row("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='refund' AND processing_state='unmatched' AND obligation_id IS NULL ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert($unmatchedI !== null, 'The mapping-before-settlement refund must first be retained as unmatched evidence');
$linkObject($obligationIId, 'charge', $chargeI, 'mapping-before-settlement');
$deferredI = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $unmatchedI->id));
dzn_checkout_e2e_assert($deferredI !== null && (string) $deferredI->processing_state === 'deferred' && (int) $deferredI->obligation_id === $obligationIId, 'Mapping before settlement must move unmatched evidence to deferred for the exact obligation');
$deferredExceptionI = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE evidence_id=%d AND reason_code='refund_evidence_received' ORDER BY id DESC LIMIT 1", (int) $unmatchedI->id));
$deferredDetailI = $deferredExceptionI ? json_decode((string) $deferredExceptionI->safe_detail, true) : null;
$obligationIDigest = (string) $wpdb->get_var($wpdb->prepare("SELECT obligation_reference_digest FROM {$p}commercial_offer_obligations WHERE id=%d", $obligationIId));
dzn_checkout_e2e_assert(is_array($deferredDetailI) && (int) ($deferredDetailI['metadata_obligation_id'] ?? 0) === $obligationIId && hash_equals($obligationIDigest, (string) ($deferredDetailI['metadata_obligation_digest'] ?? '')), 'The deferred exception must retain the newly proven obligation attribution; otherwise later verification strands the fact');
dzn_r1_fix_settle($offerI, 1, 'fin002-mapping-before-settle');
$acceptedI = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $unmatchedI->id));
dzn_checkout_e2e_assert($acceptedI !== null && (string) $acceptedI->processing_state === 'accepted', 'Settlement after mapping-before-deferred must accept the retained refund');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='refund' AND state='review_required'", (int) $unmatchedI->id)) === 1, 'Mapping-before-settlement recovery must open exactly one routed review case');
$decisionI = $latestDecisionForEvent($eventIId);
dzn_checkout_e2e_assert($decisionI !== null && (string) $decisionI->reason_code === 'evidence_reconciled' && (string) $decisionI->r2_consequence_state === 'applied', 'The mapping-before-settlement event decision must converge to applied');
dzn_checkout_e2e_assert((new ManualRefundService())->refundBalance($obligationIId)['remaining_minor'] === 18000, 'The recovered refund must consume its exact amount');

// J. A manual reservation whose balance is consumed by a later verified chargeback must fail
//    closed at evidence consumption; the verified-external-money over-exposure exception never
//    applies to a normal staff-recorded manual refund.
$finJ = $newFinancialOffer('manual-reservation-race');
$offerJ = $finJ['offer'];
$obligationJId = (int) $finJ['obligation']['obligation_id'];
dzn_r1_fix_settle($offerJ, 1, 'fin002-manual-race-settle');
$raceChargebackRef = 'dp_' . bin2hex(random_bytes(12));
$raceInjected = false;
$raceHook = static function (int $reservationId) use (&$raceInjected, $offerJ, $raceChargebackRef): void {
    if ($raceInjected) return;
    $raceInjected = true;
    wp_set_current_user(1);
    (new \Delnavazan\Platform\Core\Application\CommercialPaymentService())->ingest(array(
        'provider_key' => 'stripe', 'provider_mode' => 'live', 'provider_reference' => $raceChargebackRef,
        'evidence_kind' => 'chargeback', 'amount_minor' => '18000', 'currency' => 'AUD',
        'obligation_reference' => (string) $offerJ['offer_uid'] . ':1',
        'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'evidence_channel' => 'staff_record',
        'evidence_reference' => 'fin002-manual-race-chargeback', 'evidence_at' => gmdate('Y-m-d H:i:s'),
    ), dzn_checkout_e2e_key('fin002-manual-race-chargeback'));
};
add_action('dzn_manual_refund_after_reservation', $raceHook, 10, 1);
$manualRaceRefusal = '';
try {
    (new ManualRefundService())->record(array(
        'offer_uid' => (string) $offerJ['offer_uid'], 'obligation_sequence' => 1, 'amount' => '100.00',
        'evidence_reference' => 'FIN002-MANUAL-RACE', 'refunded_on' => gmdate('Y-m-d'),
    ), dzn_checkout_e2e_key('fin002-manual-race'));
} catch (\InvalidArgumentException $error) {
    $manualRaceRefusal = $error->getMessage();
}
remove_action('dzn_manual_refund_after_reservation', $raceHook, 10);
dzn_checkout_e2e_assert($raceInjected && $manualRaceRefusal === 'manual_refund_over_refund_detected', 'A reserved manual refund overtaken by a verified chargeback must fail closed as over-refund, got: ' . $manualRaceRefusal);
$manualRaceEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND provider_key='manual' ORDER BY id DESC LIMIT 1", $obligationJId));
dzn_checkout_e2e_assert($manualRaceEvidence !== null && (string) $manualRaceEvidence->processing_state === 'rejected' && (string) $manualRaceEvidence->reason_code === 'refund_exceeds_settlement', 'The overtaken staff-recorded manual refund must be preserved as rejected evidence, never accepted over-exposure');
$manualRaceReservation = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_manual_refund_reservations WHERE obligation_id=%d ORDER BY id DESC LIMIT 1", $obligationJId));
dzn_checkout_e2e_assert($manualRaceReservation !== null && (string) $manualRaceReservation->state === 'evidence_failed' && (string) $manualRaceReservation->failure_reason_code === 'refund_exceeds_settlement', 'The overtaken manual reservation must fail in the evidence phase');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $manualRaceEvidence->id)) === 0, 'A rejected manual over-exposure fact must not open a refund review case');
$balanceJ = (new ManualRefundService())->refundBalance($obligationJId);
dzn_checkout_e2e_assert((int) $balanceJ['chargeback_minor'] === 18000 && (int) $balanceJ['remaining_minor'] === 7000, 'The verified chargeback must set the exact remaining refundable balance');

// K. If R1 commits evidence and the worker loses its event claim before publishing the first
//    decision, maintenance recovers the link through retained event_uid metadata and publishes it.
$finK = $newFinancialOffer('missing-first-decision');
$offerK = $finK['offer'];
$obligationKId = (int) $finK['obligation']['obligation_id'];
$chargeK = 'ch_' . bin2hex(random_bytes(12));
$linkObject($obligationKId, 'charge', $chargeK, 'missing-first-decision');
$shouldThrowDecision = true;
$decisionLossHook = static function (int $eventId, int $generation) use (&$shouldThrowDecision): void {
    if (!$shouldThrowDecision) return;
    $shouldThrowDecision = false;
    throw new \RuntimeException('simulated_decision_append_loss');
};
add_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10, 2);
$refundK = 're_' . bin2hex(random_bytes(12));
$refundKBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 16, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $refundK, 'object' => 'refund', 'amount' => 5000, 'currency' => strtolower((string) $offerK['currency']),
        'status' => 'succeeded', 'created' => time() - 17, 'charge' => $chargeK,
    )),
));
$lossCaught = '';
try {
    $intake->receive('stripe', $selector, $refundKBody, $headersFor($refundKBody));
} catch (\Throwable $error) {
    $lossCaught = $error->getMessage();
}
remove_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10);
dzn_checkout_e2e_assert($lossCaught === 'simulated_decision_append_loss', 'The simulated lost-decision boundary must stop before publishing a decision');
$eventKId = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $eventKId)) === 0, 'The interrupted event must have committed evidence but no first decision');
$evidenceK = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund' ORDER BY id DESC LIMIT 1", $obligationKId));
dzn_checkout_e2e_assert($evidenceK !== null && (string) $evidenceK->processing_state === 'deferred', 'The interrupted financial event must leave its deferred evidence durably committed');
DeferredFinancialReconciliationHook::runMaintenance();
$recoveredFirstDecisionK = $latestDecisionForEvent($eventKId);
dzn_checkout_e2e_assert($recoveredFirstDecisionK !== null && (string) $recoveredFirstDecisionK->decision_state === 'translated' && (string) $recoveredFirstDecisionK->reason_code === 'evidence_deferred' && (string) $recoveredFirstDecisionK->r2_consequence_state === 'pending' && (int) $recoveredFirstDecisionK->commercial_evidence_id === (int) $evidenceK->id, 'Maintenance must recover and publish the missing first deferred decision from durable evidence linkage');
dzn_r1_fix_settle($offerK, 1, 'fin002-missing-decision-settle');
$acceptedK = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $evidenceK->id));
dzn_checkout_e2e_assert($acceptedK !== null && (string) $acceptedK->processing_state === 'accepted', 'Settlement must reconcile the recovered deferred evidence');
$decisionK = $latestDecisionForEvent($eventKId);
dzn_checkout_e2e_assert($decisionK !== null && (string) $decisionK->reason_code === 'evidence_reconciled' && (string) $decisionK->r2_consequence_state === 'applied', 'The recovered pending decision must complete after settlement');
dzn_checkout_e2e_assert((new ManualRefundService())->refundBalance($obligationKId)['remaining_minor'] === 20000, 'The recovered interrupted refund must consume exactly once');

// K2. Interrupted decision append after a committed rejection and after evidence reuse must
//     also be recoverable through the durable delivery link.
$shouldThrowDecision = true;
add_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10, 2);
$rejectRefundK2 = 're_' . bin2hex(random_bytes(12));
$rejectBodyK2 = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 12, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $rejectRefundK2, 'object' => 'refund', 'amount' => 1000, 'currency' => 'usd', 'status' => 'succeeded',
        'created' => time() - 13, 'charge' => $chargeI,
        'metadata' => array('obligation_reference' => (string) $offerI['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$rejectLossCaught = '';
try {
    $intake->receive('stripe', $selector, $rejectBodyK2, $headersFor($rejectBodyK2));
} catch (\Throwable $error) {
    $rejectLossCaught = $error->getMessage();
}
remove_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10);
dzn_checkout_e2e_assert($rejectLossCaught === 'simulated_decision_append_loss', 'The rejection boundary must stop before publishing its decision');
$rejectEventK2 = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $rejectEventK2)) === 0, 'The rejected delivery must commit its evidence outcome with no first decision');
$rejectEvidenceK2 = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund' AND processing_state='rejected' AND reason_code='currency_mismatch' ORDER BY id DESC LIMIT 1", $obligationIId));
dzn_checkout_e2e_assert($rejectEvidenceK2 !== null && (string) $rejectEvidenceK2->reason_code === 'currency_mismatch', 'The rejected delivery must preserve rejected evidence');
DeferredFinancialReconciliationHook::runMaintenance();
$recoveredRejectDecisionK2 = $latestDecisionForEvent($rejectEventK2);
dzn_checkout_e2e_assert($recoveredRejectDecisionK2 !== null && (string) $recoveredRejectDecisionK2->decision_state === 'refused' && (string) $recoveredRejectDecisionK2->reason_code === 'evidence_rejected', 'Maintenance must recover a missing decision for committed rejected evidence');
$evidenceIReuseBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund'", $obligationIId));
$reviewIReuseBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE obligation_id=%d AND kind='refund'", $obligationIId));
$shouldThrowDecision = true;
add_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10, 2);
$reuseBodyI = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 2, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $refundI, 'object' => 'refund', 'amount' => 7000, 'currency' => strtolower((string) $offerI['currency']),
        'status' => 'succeeded', 'created' => $refundICreated, 'charge' => $chargeI,
        'metadata' => array('provider_account_reference' => $accountReference),
    )),
));
$reuseLossCaught = '';
try {
    $intake->receive('stripe', $selector, $reuseBodyI, $headersFor($reuseBodyI));
} catch (\Throwable $error) {
    $reuseLossCaught = $error->getMessage();
}
remove_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10);
dzn_checkout_e2e_assert($reuseLossCaught === 'simulated_decision_append_loss', 'The evidence-reuse delivery must stop before publishing its decision');
$reuseEventI = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $reuseEventI)) === 0, 'The evidence-reuse delivery must have no first decision');
DeferredFinancialReconciliationHook::runMaintenance();
$recoveredReuseDecisionI = $latestDecisionForEvent($reuseEventI);
dzn_checkout_e2e_assert($recoveredReuseDecisionI !== null && (string) $recoveredReuseDecisionI->decision_state === 'translated' && (string) $recoveredReuseDecisionI->reason_code === 'evidence_reconciled' && (int) $recoveredReuseDecisionI->commercial_evidence_id === (int) $acceptedI->id, 'Maintenance must recover a missing decision for a reused-evidence delivery');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund'", $obligationIId)) === $evidenceIReuseBefore && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE obligation_id=%d AND kind='refund'", $obligationIId)) === $reviewIReuseBefore, 'Recovering the reused-evidence delivery must not duplicate evidence or review cases');

// K3. A materially conflicting second delivery against accepted evidence must record an explicit
//     conflict decision and never invoke the normal review consequence or change exposure.
$evidenceIBeforeConflict = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund'", $obligationIId));
$reviewIBeforeConflict = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE obligation_id=%d AND kind='refund'", $obligationIId));
$conflictBodyI = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 1, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $refundI, 'object' => 'refund', 'amount' => 8000, 'currency' => strtolower((string) $offerI['currency']),
        'status' => 'succeeded', 'created' => $refundICreated, 'charge' => $chargeI,
        'metadata' => array('provider_account_reference' => $accountReference),
    )),
));
$shouldThrowDecision = true;
add_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10, 2);
$conflictCaughtI = '';
try { $intake->receive('stripe', $selector, $conflictBodyI, $headersFor($conflictBodyI)); } catch (\Throwable $error) { $conflictCaughtI = $error->getMessage(); }
remove_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10);
dzn_checkout_e2e_assert($conflictCaughtI === 'simulated_decision_append_loss', 'The terminal conflict decision append must stop at the simulated loss boundary');
$conflictEventI = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$conflictEventRowI = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}payment_provider_events WHERE id=%d", $conflictEventI));
dzn_checkout_e2e_assert($conflictEventRowI !== null && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $conflictEventI)) === 0, 'The interrupted terminal-conflict event must have no decision yet');
$conflictLinkI = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_commands WHERE command_key_digest=%s AND operation='record_event_evidence_link'", \Delnavazan\Platform\Core\Application\CommercialIdempotency::key('dzn_financial_event_link:' . (string) $conflictEventRowI->uid)));
dzn_checkout_e2e_assert($conflictLinkI !== null && (string) $conflictLinkI->result_state === 'conflicted' && (int) $conflictLinkI->result_id === (int) $acceptedI->id, 'The terminal conflict delivery link must persist its conflicted outcome and evidence identity');
DeferredFinancialReconciliationHook::runMaintenance();
$conflictDecisionI = $latestDecisionForEvent($conflictEventI);
dzn_checkout_e2e_assert($conflictDecisionI !== null && (string) $conflictDecisionI->decision_state === 'conflicted' && (string) $conflictDecisionI->reason_code === 'conflicting_provider_evidence' && (string) $conflictDecisionI->r2_consequence_state === 'not_applicable', 'A conflicting delivery must record an explicit terminal conflicted decision with no normal consequence, got: ' . (string) ($conflictDecisionI->decision_state ?? '') . '/' . (string) ($conflictDecisionI->reason_code ?? ''));
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $conflictEventI)) === 1, 'The terminal conflict delivery must have exactly one decision row');
DeferredFinancialReconciliationHook::runMaintenance();
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $conflictEventI)) === 1, 'A completed terminal conflict must never be reclassified as an orphan or append again');
$conflictReplayI = $intake->receive('stripe', $selector, $conflictBodyI, $headersFor($conflictBodyI));
dzn_checkout_e2e_assert(($conflictReplayI['verification_state'] ?? null) === 'verified', 'Replaying an identical terminal conflict delivery must be acknowledged');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $conflictEventI)) === 1, 'Replaying an identical terminal conflict must converge on the single terminal decision');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='refund'", $obligationIId)) === $evidenceIBeforeConflict, 'A conflicting delivery must not create or rewrite commercial evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE obligation_id=%d AND kind='refund'", $obligationIId)) === $reviewIBeforeConflict, 'A conflicting delivery must not open a review case consequence');
$evidenceAfterConflictI = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $acceptedI->id));
dzn_checkout_e2e_assert($evidenceAfterConflictI !== null && (string) $evidenceAfterConflictI->processing_state === 'accepted' && (int) $evidenceAfterConflictI->amount_minor === 7000, 'The recorded evidence must remain unchanged after a conflicting delivery');
dzn_checkout_e2e_assert((new ManualRefundService())->refundBalance($obligationIId)['remaining_minor'] === 18000, 'The recorded exposure must remain unchanged after a conflicting delivery');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $obligationIId)) >= 1, 'A conflicting delivery must leave a visible finance exception');

// L. More than 500 permanent unmatched rows must not starve a later mapped row: the bounded
//    maintenance sweep advances its durable cursor and reaches later work without unbounded scans.
$finL = $newFinancialOffer('bounded-backlog');
$offerL = $finL['offer'];
$obligationLId = (int) $finL['obligation']['obligation_id'];
dzn_r1_fix_settle($offerL, 1, 'fin002-bounded-settle');
$dummyNow = gmdate('Y-m-d H:i:s');
for ($dummyIndex = 0; $dummyIndex < 510; $dummyIndex++) {
    $wpdb->insert($p . 'commercial_payment_evidence', array(
        'uid' => Identifier::uid(), 'reference_code' => null, 'provider_key' => 'stripe', 'provider_account_digest' => null, 'provider_mode' => 'test',
        'evidence_reference_digest' => hash('sha256', 'fin002-backlog-ref-' . $dummyIndex . '-' . bin2hex(random_bytes(4))),
        'evidence_fact_digest' => hash('sha256', 'fin002-backlog-fact-' . $dummyIndex . '-' . bin2hex(random_bytes(4))),
        'evidence_kind' => 'refund', 'amount_minor' => 1000, 'currency' => 'AUD', 'obligation_reference_digest' => null,
        'provider_occurred_at' => $dummyNow, 'ingested_at' => $dummyNow, 'processing_state' => 'unmatched',
        'reason_code' => 'unmatched_payment_evidence', 'offer_id' => null, 'purchase_id' => null, 'obligation_id' => null,
        'created_at' => $dummyNow, 'created_by' => 1,
    ));
}
$chargeL = 'ch_' . bin2hex(random_bytes(12));
$refundL = 're_' . bin2hex(random_bytes(12));
$refundLBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 14, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $refundL, 'object' => 'refund', 'amount' => 5000, 'currency' => strtolower((string) $offerL['currency']),
        'status' => 'succeeded', 'created' => time() - 15, 'charge' => $chargeL,
    )),
));
$intake->receive('stripe', $selector, $refundLBody, $headersFor($refundLBody));
$unmatchedL = $wpdb->get_row("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='refund' AND processing_state='unmatched' AND obligation_id IS NULL ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert($unmatchedL !== null, 'The bounded-backlog refund must be retained as unmatched before its mapping arrives');
remove_action(DeferredFinancialReconciliationHook::OBJECT_LINK_HOOK, array(DeferredFinancialReconciliationHook::class, 'handleObjectLink'), 10);
$linkObject($obligationLId, 'charge', $chargeL, 'bounded-backlog');
add_action(DeferredFinancialReconciliationHook::OBJECT_LINK_HOOK, array(DeferredFinancialReconciliationHook::class, 'handleObjectLink'), 10, 2);
$stillUnmatchedL = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $unmatchedL->id));
dzn_checkout_e2e_assert($stillUnmatchedL !== null && (string) $stillUnmatchedL->processing_state === 'unmatched', 'With the mapping callback suppressed the later row must remain queued for maintenance progress proof');
for ($sweepRun = 0; $sweepRun < 11; $sweepRun++) DeferredFinancialReconciliationHook::runMaintenance();
$reconciledL = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $unmatchedL->id));
dzn_checkout_e2e_assert($reconciledL !== null && (string) $reconciledL->processing_state === 'accepted' && (int) $reconciledL->obligation_id === $obligationLId, 'Eleven bounded maintenance passes must progress past 510 permanent unmatched rows and reconcile the later mapped refund');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND state='review_required'", (int) $unmatchedL->id)) === 1, 'The later reconciled refund must open exactly one review case');
dzn_checkout_e2e_assert((new ManualRefundService())->refundBalance($obligationLId)['remaining_minor'] === 20000, 'The later bounded-progress refund must consume its exact amount');

// M. A later verified lost-dispute event resolves a quarantined legacy accepted chargeback
//    through an audited marker transition and resolves the legacy exception.
$finM = $newFinancialOffer('legacy-resolution');
$offerM = $finM['offer'];
$obligationMId = (int) $finM['obligation']['obligation_id'];
dzn_r1_fix_settle($offerM, 1, 'fin002-legacy-resolve-settle');
$chargeM = 'ch_' . bin2hex(random_bytes(12));
$linkObject($obligationMId, 'charge', $chargeM, 'legacy-resolution');
$disputeM = 'dp_' . bin2hex(random_bytes(12));
$legacyEpochM = time() - 45;
$legacyAtM = gmdate('Y-m-d H:i:s', $legacyEpochM);
$legacyProviderDigestM = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $disputeM);
$legacyObligationDigestM = \Delnavazan\Platform\Core\Application\CommercialIdempotency::obligationReference((string) $offerM['offer_uid'] . ':1');
$legacyPurchaseM = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_purchases WHERE offer_id=%d", (int) $offerM['offer_id']));
$legacyFactM = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerFact(array(
    'provider_key' => 'stripe', 'provider_reference_digest' => $legacyProviderDigestM, 'evidence_kind' => 'chargeback',
    'amount_minor' => 5000, 'currency' => 'AUD', 'obligation_reference_digest' => $legacyObligationDigestM,
    'provider_occurred_at' => $legacyAtM, 'provider_account_digest' => null,
    'offer_id' => (int) $offerM['offer_id'], 'obligation_id' => $obligationMId,
));
$wpdb->insert($p . 'commercial_payment_evidence', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'provider_key' => 'stripe', 'provider_account_digest' => null, 'provider_mode' => 'test',
    'evidence_reference_digest' => $legacyProviderDigestM, 'evidence_fact_digest' => $legacyFactM,
    'evidence_kind' => 'chargeback', 'amount_minor' => 5000, 'currency' => 'AUD',
    'obligation_reference_digest' => $legacyObligationDigestM, 'provider_occurred_at' => $legacyAtM, 'ingested_at' => $legacyAtM,
    'processing_state' => 'accepted', 'reason_code' => null, 'offer_id' => (int) $offerM['offer_id'],
    'purchase_id' => $legacyPurchaseM, 'obligation_id' => $obligationMId, 'created_at' => $legacyAtM, 'created_by' => 1,
));
$legacyEvidenceM = $wpdb->get_row("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_reference_digest=" . "'" . $legacyProviderDigestM . "'");
dzn_checkout_e2e_assert($legacyEvidenceM !== null, 'The legacy chargeback fixture must exist');
DeferredFinancialReconciliationHook::runMaintenance();
$legacyExceptionM = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE evidence_id=%d AND reason_code='legacy_chargeback_state_unresolved' ORDER BY id DESC LIMIT 1", (int) $legacyEvidenceM->id));
dzn_checkout_e2e_assert($legacyExceptionM !== null && (string) $legacyExceptionM->state === 'open', 'Maintenance must proactively surface the legacy chargeback as an unresolved exception');
dzn_checkout_e2e_assert((int) (new ManualRefundService())->refundBalance($obligationMId)['unresolved_chargeback_minor'] === 5000, 'The legacy chargeback must be surfaced as unresolved exposure before resolution');
$legacyLostBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => time() - 5, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $disputeM, 'object' => 'dispute', 'amount' => 5000, 'currency' => 'aud', 'status' => 'lost',
        'created' => $legacyEpochM, 'charge' => $chargeM,
    )),
));
$legacyLostResult = $intake->receive('stripe', $selector, $legacyLostBody, $headersFor($legacyLostBody));
dzn_checkout_e2e_assert(($legacyLostResult['verification_state'] ?? null) === 'verified' && (int) ($legacyLostResult['status'] ?? 0) === 200, 'The verified lost-dispute event must resolve the legacy chargeback');
$resolvedLegacyM = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $legacyEvidenceM->id));
dzn_checkout_e2e_assert($resolvedLegacyM !== null && (string) $resolvedLegacyM->processing_state === 'accepted' && (string) $resolvedLegacyM->reason_code === 'chargeback_authoritative_lost', 'Verified loss must set the authoritative accepted-chargeback marker on the legacy row');
$resolvedLegacyExceptionM = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE id=%d", (int) $legacyExceptionM->id));
dzn_checkout_e2e_assert($resolvedLegacyExceptionM !== null && (string) $resolvedLegacyExceptionM->state === 'resolved', 'The legacy unresolved exception must be resolved by the authoritative transition, preserving history');
$balanceM = (new ManualRefundService())->refundBalance($obligationMId);
dzn_checkout_e2e_assert((int) $balanceM['unresolved_chargeback_minor'] === 0 && (int) $balanceM['chargeback_minor'] === 5000 && (int) $balanceM['remaining_minor'] === 20000, 'The resolved legacy chargeback must count as authoritative exposure without blocking refunds as unresolved');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback' AND state='review_required'", (int) $legacyEvidenceM->id)) === 1, 'The resolved legacy chargeback must have one routed review case');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE evidence_id=%d AND reason_code='chargeback_evidence_received' AND state='open'", (int) $legacyEvidenceM->id)) === 1, 'The authoritative transition must leave the normal accepted-chargeback exception visible');
$staleWonBodyM = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => time() - 60, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $disputeM, 'object' => 'dispute', 'amount' => 5000, 'currency' => 'aud', 'status' => 'won',
        'created' => $legacyEpochM, 'charge' => $chargeM,
    )),
));
$staleWonResultM = $intake->receive('stripe', $selector, $staleWonBodyM, $headersFor($staleWonBodyM));
dzn_checkout_e2e_assert(($staleWonResultM['verification_state'] ?? null) === 'verified' && (int) ($staleWonResultM['status'] ?? 0) === 200, 'The stale reversal delivery must be receipted and decided safely');
$afterStaleM = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $legacyEvidenceM->id));
dzn_checkout_e2e_assert($afterStaleM !== null && (string) $afterStaleM->processing_state === 'accepted' && (string) $afterStaleM->reason_code === 'chargeback_authoritative_lost', 'An older reversal after legacy promotion must not clear the authoritative accepted chargeback');
$balanceAfterStaleM = (new ManualRefundService())->refundBalance($obligationMId);
dzn_checkout_e2e_assert((int) $balanceAfterStaleM['chargeback_minor'] === 5000 && (int) $balanceAfterStaleM['unresolved_chargeback_minor'] === 0 && (int) $balanceAfterStaleM['remaining_minor'] === 20000, 'The promoted legacy loss must keep consuming exposure against a stale reversal');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $obligationMId)) >= 1, 'The stale reversal contradiction must be visible as a conflicting payment exception');

// N. Equal-timestamp commercial dispute contradictions conserve exposure in both delivery orders,
//    committed reversals recover their decision without redelivery (with and without a loss row),
//    and a registered account with distinct selector/reference recovers delayed attribution.
$reversalDecisionLossHook = static function (int $eventId, int $generation) use (&$shouldThrowDecision): void {
    if (!$shouldThrowDecision) return;
    $shouldThrowDecision = false;
    throw new \RuntimeException('simulated_reversal_decision_append_loss');
};
// N1. Existing loss then interrupted reversal decision append.
$revRecLoss = 'dp_' . bin2hex(random_bytes(12));
$revRecObjEpoch = time() - 100;
$revRecLossEventEpoch = time() - 90;
$revRecWonEventEpoch = time() - 80;
$revRecLossBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $revRecLossEventEpoch, 'livemode' => false,
    'data' => array('object' => array('id' => $revRecLoss, 'object' => 'dispute', 'amount' => 2000, 'currency' => 'aud', 'status' => 'lost', 'created' => $revRecObjEpoch, 'charge' => $chargeB)),
));
$intake->receive('stripe', $selector, $revRecLossBody, $headersFor($revRecLossBody));
$revRecEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind='chargeback' AND processing_state='accepted' ORDER BY id DESC LIMIT 1", $obligationBId));
dzn_checkout_e2e_assert($revRecEvidence !== null && (int) $revRecEvidence->amount_minor === 2000, 'The reversal-recovery fixture loss must be accepted');
$shouldThrowDecision = true;
add_action('dzn_phase_2a2t_before_provider_event_decision_append', $reversalDecisionLossHook, 10, 2);
$revRecWonBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $revRecWonEventEpoch, 'livemode' => false,
    'data' => array('object' => array('id' => $revRecLoss, 'object' => 'dispute', 'amount' => 2000, 'currency' => 'aud', 'status' => 'won', 'created' => $revRecObjEpoch, 'charge' => $chargeB)),
));
$revRecCaught = '';
try { $intake->receive('stripe', $selector, $revRecWonBody, $headersFor($revRecWonBody)); } catch (\Throwable $error) { $revRecCaught = $error->getMessage(); }
remove_action('dzn_phase_2a2t_before_provider_event_decision_append', $reversalDecisionLossHook, 10);
dzn_checkout_e2e_assert($revRecCaught === 'simulated_reversal_decision_append_loss', 'The reversal decision append loss boundary must stop before publishing a decision');
$revRecEventId = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$revRecAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $revRecEvidence->id));
dzn_checkout_e2e_assert($revRecAfter !== null && (string) $revRecAfter->processing_state === 'reversed', 'The committed reversal must update the chargeback evidence before the interrupted decision');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $revRecEventId)) === 0, 'The interrupted reversal event must have no first decision');
$revRecCommand = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_commands WHERE command_key_digest=%s AND operation='apply_chargeback_reversal'", \Delnavazan\Platform\Core\Application\CommercialIdempotency::key('dzn_phase_2a2t_chargeback_reversal:' . $revRecEventId)));
dzn_checkout_e2e_assert($revRecCommand !== null && (string) $revRecCommand->result_state === 'reversed', 'The deterministic reversal command must persist the committed outcome');
DeferredFinancialReconciliationHook::runMaintenance();
$revRecDecision = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d ORDER BY decision_sequence DESC,id DESC LIMIT 1", $revRecEventId));
dzn_checkout_e2e_assert($revRecDecision !== null && (string) $revRecDecision->decision_state === 'observed' && (string) $revRecDecision->reason_code === 'chargeback_reversed' && (int) $revRecDecision->commercial_evidence_id === (int) $revRecEvidence->id, 'Maintenance must recover a committed reversal decision from its deterministic command with an existing chargeback row');
$balanceAfterRevRec = (new ManualRefundService())->refundBalance($obligationBId);
dzn_checkout_e2e_assert((int) $balanceAfterRevRec['chargeback_minor'] === 0 && (int) $balanceAfterRevRec['refunded_minor'] === 1000 && (int) $balanceAfterRevRec['remaining_minor'] === 24000, 'Recovered reversal must restore the refundable balance');

// N2. Reversal before any loss: no evidence row exists, but the committed command recovers its decision.
$revNoLoss = 'dp_' . bin2hex(random_bytes(12));
$revNoLossBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => time() - 70, 'livemode' => false,
    'data' => array('object' => array('id' => $revNoLoss, 'object' => 'dispute', 'amount' => 1500, 'currency' => 'aud', 'status' => 'won', 'created' => time() - 75, 'charge' => $chargeB)),
));
$shouldThrowDecision = true;
add_action('dzn_phase_2a2t_before_provider_event_decision_append', $reversalDecisionLossHook, 10, 2);
$revNoLossCaught = '';
try { $intake->receive('stripe', $selector, $revNoLossBody, $headersFor($revNoLossBody)); } catch (\Throwable $error) { $revNoLossCaught = $error->getMessage(); }
remove_action('dzn_phase_2a2t_before_provider_event_decision_append', $reversalDecisionLossHook, 10);
dzn_checkout_e2e_assert($revNoLossCaught === 'simulated_reversal_decision_append_loss', 'The reversal-before-loss append loss boundary must stop before publishing');
$revNoLossEventId = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $revNoLoss))) === 0, 'A reversal before loss must not fabricate chargeback evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $revNoLossEventId)) === 0, 'The interrupted reversal-before-loss event must have no first decision');
DeferredFinancialReconciliationHook::runMaintenance();
$revNoLossDecision = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d ORDER BY decision_sequence DESC,id DESC LIMIT 1", $revNoLossEventId));
dzn_checkout_e2e_assert($revNoLossDecision !== null && (string) $revNoLossDecision->decision_state === 'observed' && (string) $revNoLossDecision->reason_code === 'chargeback_reversed', 'Maintenance must recover a committed reversal-before-loss decision without an evidence row');

// N3/N4. Equal-timestamp commercial loss/reversal contradictions in both delivery orders keep exposure.
$eqObjEpoch = time() - 60;
$eqEventEpoch = time() - 55;
$eqLossFirst = 'dp_' . bin2hex(random_bytes(12));
$eqLossBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $eqEventEpoch, 'livemode' => false,
    'data' => array('object' => array('id' => $eqLossFirst, 'object' => 'dispute', 'amount' => 3000, 'currency' => 'aud', 'status' => 'lost', 'created' => $eqObjEpoch, 'charge' => $chargeB)),
));
$intake->receive('stripe', $selector, $eqLossBody, $headersFor($eqLossBody));
$eqWonBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $eqEventEpoch, 'livemode' => false,
    'data' => array('object' => array('id' => $eqLossFirst, 'object' => 'dispute', 'amount' => 3000, 'currency' => 'aud', 'status' => 'won', 'created' => $eqObjEpoch, 'charge' => $chargeB)),
));
$intake->receive('stripe', $selector, $eqWonBody, $headersFor($eqWonBody));
$eqLossFirstEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $eqLossFirst)));
dzn_checkout_e2e_assert($eqLossFirstEvidence !== null && (string) $eqLossFirstEvidence->processing_state === 'accepted' && (string) $eqLossFirstEvidence->reason_code === 'chargeback_authoritative_lost', 'A same-timestamp reversal after an accepted loss must not clear the accepted exposure');
$balanceEqLossFirst = (new ManualRefundService())->refundBalance($obligationBId);
dzn_checkout_e2e_assert((int) $balanceEqLossFirst['chargeback_minor'] === 3000 && (int) $balanceEqLossFirst['remaining_minor'] === 21000, 'Equal-timestamp loss-first contradiction must preserve exposure and reduce the refundable balance');
$eqManualRefusal1 = '';
try { (new ManualRefundService())->record(array('offer_uid' => (string) $offerB['offer_uid'], 'obligation_sequence' => 1, 'amount' => '210.01', 'evidence_reference' => 'FIN002-EQ-LOSS-FIRST', 'refunded_on' => gmdate('Y-m-d')), dzn_checkout_e2e_key('fin002-eq-loss-first')); } catch (\InvalidArgumentException $error) { $eqManualRefusal1 = $error->getMessage(); }
dzn_checkout_e2e_assert($eqManualRefusal1 === 'manual_refund_exceeds_remaining', 'The preserved equal-timestamp exposure must refuse a manual refund above the reduced remaining balance');
$eqRevFirst = 'dp_' . bin2hex(random_bytes(12));
$eqWonFirstBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $eqEventEpoch, 'livemode' => false,
    'data' => array('object' => array('id' => $eqRevFirst, 'object' => 'dispute', 'amount' => 3000, 'currency' => 'aud', 'status' => 'won', 'created' => $eqObjEpoch, 'charge' => $chargeB)),
));
$intake->receive('stripe', $selector, $eqWonFirstBody, $headersFor($eqWonFirstBody));
$eqLostSecondBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $eqEventEpoch, 'livemode' => false,
    'data' => array('object' => array('id' => $eqRevFirst, 'object' => 'dispute', 'amount' => 3000, 'currency' => 'aud', 'status' => 'lost', 'created' => $eqObjEpoch, 'charge' => $chargeB)),
));
$intake->receive('stripe', $selector, $eqLostSecondBody, $headersFor($eqLostSecondBody));
$eqRevFirstEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $eqRevFirst)));
dzn_checkout_e2e_assert($eqRevFirstEvidence !== null && (string) $eqRevFirstEvidence->processing_state === 'accepted' && (string) $eqRevFirstEvidence->reason_code === 'chargeback_authoritative_lost', 'A same-timestamp loss after a reversal marker must be accepted conservatively with exposure retained instead of rejected as already reversed');
$balanceEqRevFirst = (new ManualRefundService())->refundBalance($obligationBId);
dzn_checkout_e2e_assert((int) $balanceEqRevFirst['chargeback_minor'] === 6000 && (int) $balanceEqRevFirst['remaining_minor'] === 18000, 'Equal-timestamp reversal-first contradiction must preserve exposure independently of delivery order');
$eqManualRefusal2 = '';
try { (new ManualRefundService())->record(array('offer_uid' => (string) $offerB['offer_uid'], 'obligation_sequence' => 1, 'amount' => '180.01', 'evidence_reference' => 'FIN002-EQ-REV-FIRST', 'refunded_on' => gmdate('Y-m-d')), dzn_checkout_e2e_key('fin002-eq-rev-first')); } catch (\InvalidArgumentException $error) { $eqManualRefusal2 = $error->getMessage(); }
dzn_checkout_e2e_assert($eqManualRefusal2 === 'manual_refund_exceeds_remaining', 'The reversal-first equal-timestamp exposure must refuse a manual refund above the reduced remaining balance');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $obligationBId)) >= 2, 'Both equal-timestamp commercial contradictions must remain visibly in conflict review');

// N5. A registered account whose selector differs from its account reference recovers delayed
//     attribution using the verified account binding digest persisted at intake.
wp_set_current_user(1);
$distinctSelector = 'distinct-' . bin2hex(random_bytes(4));
$distinctAccountReference = 'acct-distinct-' . bin2hex(random_bytes(6));
$distinctAccount = (new PaymentProviderAccountService())->register(array(
    'provider_key' => 'stripe', 'mode' => 'test', 'reference_code' => $distinctSelector,
    'account_reference' => $distinctAccountReference, 'execution_state' => 'disabled', 'credential_state' => 'configured',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'fin002-distinct-account-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-distinct-account'));
$distinctAccountId = (int) $distinctAccount['provider_account_id'];
$distinctSecret = 'whsec_' . bin2hex(random_bytes(16));
$distinctStored = (new PaymentSecretVault())->storeStripeTestConfiguration($distinctAccountId, 'webhook_signing_secret', $distinctSecret, array('nonce' => wp_generate_uuid4()), dzn_checkout_e2e_key('fin002-distinct-secret'));
dzn_checkout_e2e_assert(($distinctStored['stored'] ?? false) === true, 'The distinct-selector account webhook signing secret must be stored');
$distinctHeaders = static function (string $body) use ($distinctSecret): array {
    $timestamp = time();
    return array('stripe-signature' => 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $distinctSecret));
};
$distinctCharge = 'ch_' . bin2hex(random_bytes(12));
$distinctRefund = 're_' . bin2hex(random_bytes(12));
$distinctRefundBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 6, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $distinctRefund, 'object' => 'refund', 'amount' => 2500, 'currency' => strtolower((string) $offerL['currency']),
        'status' => 'succeeded', 'created' => time() - 7, 'charge' => $distinctCharge,
        'metadata' => array('provider_account_reference' => $distinctAccountReference),
    )),
));
$distinctResult = $intake->receive('stripe', $distinctSelector, $distinctRefundBody, $distinctHeaders($distinctRefundBody));
dzn_checkout_e2e_assert(($distinctResult['verification_state'] ?? null) === 'verified' && (int) ($distinctResult['status'] ?? 0) === 200, 'A signed event for a registered account with a distinct selector and reference must verify');
$distinctUnmatched = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='refund' AND evidence_reference_digest=%s", \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $distinctRefund)));
dzn_checkout_e2e_assert($distinctUnmatched !== null && (string) $distinctUnmatched->processing_state === 'unmatched', 'The distinct-account refund must first be retained unmatched');
wp_set_current_user(1);
(new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $distinctAccountId, 'object_kind' => 'charge', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationLId,
    'object_reference' => $distinctCharge, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-distinct-link-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-distinct-link'));
$distinctReconciled = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $distinctUnmatched->id));
dzn_checkout_e2e_assert($distinctReconciled !== null && (string) $distinctReconciled->processing_state === 'accepted' && (int) $distinctReconciled->obligation_id === $obligationLId, 'Delayed attribution must recover under the verified account binding even when selector differs from account reference');
dzn_checkout_e2e_assert((new ManualRefundService())->refundBalance($obligationLId)['remaining_minor'] === 17500, 'The distinct-account reconciled refund must consume its exact amount');
$distinctSuspended = (new PaymentProviderAccountService())->suspend($distinctAccountId, dzn_checkout_e2e_evidence('fin002-distinct-suspend'), dzn_checkout_e2e_key('fin002-distinct-suspend'));
dzn_checkout_e2e_assert((string) ($distinctSuspended['state'] ?? '') === 'suspended', 'The distinct-account fixture must be suspended before readiness observes active test accounts');

// O. Unequal-amount commercial loss/reversal contradictions retain identical refundable exposure
//    in both delivery orders (distinct transition times exercise the marker amount-mismatch path).
//    Reuses settled obligations C and I, which each have the same accepted 7,000 refund.
$unequalCommBase = time() - 300;
$commLossObj = $unequalCommBase - 20;
$commLossEvent = $unequalCommBase - 10;
$commRevObj = $unequalCommBase - 5;
$commRevEvent = $unequalCommBase - 1;
$unequalCommercialBalances = array();
foreach (array(
    'rev-first' => array('offer' => $offerI, 'obligationId' => $obligationIId, 'charge' => $chargeI, 'paymentIntent' => null, 'first' => 'won', 'firstAmount' => 3000, 'firstObj' => $commRevObj, 'firstEvent' => $commRevEvent, 'second' => 'lost', 'secondAmount' => 6000, 'secondObj' => $commLossObj, 'secondEvent' => $commLossEvent),
    'loss-first' => array('offer' => $offerC, 'obligationId' => $obligationCId, 'charge' => $chargeC, 'paymentIntent' => $intentC, 'first' => 'lost', 'firstAmount' => 6000, 'firstObj' => $commLossObj, 'firstEvent' => $commLossEvent, 'second' => 'won', 'secondAmount' => 3000, 'secondObj' => $commRevObj, 'secondEvent' => $commRevEvent),
) as $commOrder => $commPlan) {
    $offerO = $commPlan['offer'];
    $obligationOId = (int) $commPlan['obligationId'];
    $chargeO = (string) $commPlan['charge'];
    $paymentIntentO = $commPlan['paymentIntent'];
    $disputeO = 'dp_' . bin2hex(random_bytes(12));
    $sendCommDispute = static function (string $status, int $amount, int $objCreated, int $eventCreated) use ($intake, $selector, $headersFor, $disputeO, $chargeO, $paymentIntentO, $offerO, $accountReference): array {
        $disputeObject = array(
            'id' => $disputeO, 'object' => 'dispute', 'amount' => $amount, 'currency' => strtolower((string) $offerO['currency']),
            'status' => $status, 'created' => $objCreated, 'charge' => $chargeO,
            'metadata' => array('obligation_reference' => (string) $offerO['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
        );
        if ($paymentIntentO !== null) $disputeObject['payment_intent'] = $paymentIntentO;
        $body = (string) wp_json_encode(array(
            'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $eventCreated, 'livemode' => false,
            'data' => array('object' => $disputeObject),
        ));
        return $intake->receive('stripe', $selector, $body, $headersFor($body));
    };
    $commFirst = $sendCommDispute((string) $commPlan['first'], (int) $commPlan['firstAmount'], (int) $commPlan['firstObj'], (int) $commPlan['firstEvent']);
    $commSecond = $sendCommDispute((string) $commPlan['second'], (int) $commPlan['secondAmount'], (int) $commPlan['secondObj'], (int) $commPlan['secondEvent']);
    dzn_checkout_e2e_assert(($commFirst['verification_state'] ?? null) === 'verified' && ($commSecond['verification_state'] ?? null) === 'verified', 'Both unequal-amount commercial dispute deliveries must be acknowledged: ' . $commOrder);
    $balanceO = (new ManualRefundService())->refundBalance($obligationOId);
    dzn_checkout_e2e_assert((int) $balanceO['chargeback_minor'] === 6000 && (int) $balanceO['remaining_minor'] === 12000, 'Commercial unequal-amount loss/reversal must expose the 6000 loss independent of delivery order: ' . $commOrder . ' got ' . (int) $balanceO['chargeback_minor'] . '/' . (int) $balanceO['remaining_minor']);
    $commManualRefusal = '';
    try { (new ManualRefundService())->record(array('offer_uid' => (string) $offerO['offer_uid'], 'obligation_sequence' => 1, 'amount' => '120.01', 'evidence_reference' => 'FIN002-COMM-UNEQUAL-' . strtoupper($commOrder), 'refunded_on' => gmdate('Y-m-d')), dzn_checkout_e2e_key('fin002-comm-unequal-' . $commOrder)); } catch (\InvalidArgumentException $error) { $commManualRefusal = $error->getMessage(); }
    dzn_checkout_e2e_assert($commManualRefusal === 'manual_refund_exceeds_remaining', 'The unresolved unequal-amount commercial exposure must refuse a manual refund above the reduced balance: ' . $commOrder);
    dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $obligationOId)) >= 1, 'The unequal-amount commercial contradiction must remain visibly in conflict review: ' . $commOrder);
    $unequalCommercialBalances[$commOrder] = array((int) $balanceO['chargeback_minor'], (int) $balanceO['remaining_minor']);
}
dzn_checkout_e2e_assert($unequalCommercialBalances['rev-first'] === $unequalCommercialBalances['loss-first'], 'Commercial refund eligibility must be identical for unequal-amount loss/reversal in both delivery orders');

// O2. A reversal naming a different obligation must not suppress a loss on the original
//     obligation in either delivery order; both orders retain the same loss exposure and conflict.
$mismatchBase = time() - 240;
$mismatchLossObj = $mismatchBase - 20;
$mismatchLossEvent = $mismatchBase - 15;
$mismatchRevObj = $mismatchBase - 5;
$mismatchRevEvent = $mismatchBase - 1;
$mismatchBalances = array();
foreach (array(
    'loss-first' => array('lossOffer' => $offerK, 'lossObligationId' => $obligationKId, 'lossCharge' => $chargeK, 'revOffer' => $offerL, 'revObligationId' => $obligationLId),
    'reversal-first' => array('lossOffer' => $offerL, 'lossObligationId' => $obligationLId, 'lossCharge' => $chargeL, 'revOffer' => $offerK, 'revObligationId' => $obligationKId),
) as $mismatchOrder => $mismatchPlan) {
    $beforeMismatch = (new ManualRefundService())->refundBalance((int) $mismatchPlan['lossObligationId']);
    $beforeRemaining = (int) $beforeMismatch['remaining_minor'];
    $mismatchDispute = 'dp_' . bin2hex(random_bytes(12));
    $lossBody = (string) wp_json_encode(array(
        'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $mismatchLossEvent, 'livemode' => false,
        'data' => array('object' => array(
            'id' => $mismatchDispute, 'object' => 'dispute', 'amount' => 2000, 'currency' => strtolower((string) $mismatchPlan['lossOffer']['currency']),
            'status' => 'lost', 'created' => $mismatchLossObj, 'charge' => $mismatchPlan['lossCharge'],
            'metadata' => array('obligation_reference' => (string) $mismatchPlan['lossOffer']['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
        )),
    ));
    $revBody = (string) wp_json_encode(array(
        'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $mismatchRevEvent, 'livemode' => false,
        'data' => array('object' => array(
            'id' => $mismatchDispute, 'object' => 'dispute', 'amount' => 2000, 'currency' => strtolower((string) $mismatchPlan['revOffer']['currency']),
            'status' => 'won', 'created' => $mismatchRevObj, 'charge' => $mismatchPlan['lossCharge'],
            'metadata' => array('obligation_reference' => (string) $mismatchPlan['revOffer']['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
        )),
    ));
    if ($mismatchOrder === 'loss-first') {
        $firstMismatch = $intake->receive('stripe', $selector, $lossBody, $headersFor($lossBody));
        $secondMismatch = $intake->receive('stripe', $selector, $revBody, $headersFor($revBody));
    } else {
        $firstMismatch = $intake->receive('stripe', $selector, $revBody, $headersFor($revBody));
        $secondMismatch = $intake->receive('stripe', $selector, $lossBody, $headersFor($lossBody));
    }
    dzn_checkout_e2e_assert(($firstMismatch['verification_state'] ?? null) === 'verified' && ($secondMismatch['verification_state'] ?? null) === 'verified', 'Both conflicting-obligation dispute deliveries must be acknowledged: ' . $mismatchOrder);
    $afterMismatch = (new ManualRefundService())->refundBalance((int) $mismatchPlan['lossObligationId']);
    dzn_checkout_e2e_assert((int) $afterMismatch['chargeback_minor'] === 2000 && (int) $afterMismatch['remaining_minor'] === $beforeRemaining - 2000, 'A reversal naming another obligation must retain the loss exposure independent of delivery order: ' . $mismatchOrder . ' got ' . (int) $afterMismatch['chargeback_minor'] . '/' . (int) $afterMismatch['remaining_minor']);
    $mismatchManualRefusal = '';
    $mismatchAttempt = number_format((((int) $afterMismatch['remaining_minor']) + 1) / 100, 2, '.', '');
    try { (new ManualRefundService())->record(array('offer_uid' => (string) $mismatchPlan['lossOffer']['offer_uid'], 'obligation_sequence' => 1, 'amount' => $mismatchAttempt, 'evidence_reference' => 'FIN002-MISMATCH-' . strtoupper($mismatchOrder), 'refunded_on' => gmdate('Y-m-d')), dzn_checkout_e2e_key('fin002-mismatch-' . $mismatchOrder)); } catch (\InvalidArgumentException $error) { $mismatchManualRefusal = $error->getMessage(); }
    dzn_checkout_e2e_assert($mismatchManualRefusal === 'manual_refund_exceeds_remaining', 'The retained mismatched-obligation loss exposure must refuse a manual refund above the reduced balance: ' . $mismatchOrder);
    dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND state='open' AND obligation_id IN (%d,%d)", (int) $mismatchPlan['lossObligationId'], (int) $mismatchPlan['revObligationId'])) >= 1, 'The conflicting-obligation dispute must remain visibly in conflict review: ' . $mismatchOrder);
    $mismatchBalances[$mismatchOrder] = array((int) $afterMismatch['chargeback_minor'], $beforeRemaining - (int) $afterMismatch['remaining_minor']);
}
dzn_checkout_e2e_assert($mismatchBalances['loss-first'] === $mismatchBalances['reversal-first'], 'A reversal naming another obligation must leave the same retained exposure in both delivery orders');

// Q. An interrupted reversal conflict replays its stored conflicted command through the shared
//    outcome decoder and must never publish a false observed reversal. Reuses obligation B.
$revConflictLossQ = 'dp_' . bin2hex(random_bytes(12));
$revConflictBaseQ = array(
    'id' => $revConflictLossQ, 'object' => 'dispute', 'amount' => 3000, 'currency' => strtolower((string) $offerB['currency']),
    'created' => time() - 180, 'charge' => $chargeB,
    'metadata' => array('obligation_reference' => (string) $offerB['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
);
$lossQBody = (string) wp_json_encode(array('id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => time() - 175, 'livemode' => false, 'data' => array('object' => array_merge($revConflictBaseQ, array('status' => 'lost')))));
$intake->receive('stripe', $selector, $lossQBody, $headersFor($lossQBody));
$lossEvidenceQ = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $revConflictLossQ)));
dzn_checkout_e2e_assert($lossEvidenceQ !== null && (string) $lossEvidenceQ->processing_state === 'accepted' && (int) $lossEvidenceQ->amount_minor === 3000, 'The reversal-conflict fixture loss must be accepted');
$balanceBeforeQ = (new ManualRefundService())->refundBalance($obligationBId);
dzn_checkout_e2e_assert((int) $balanceBeforeQ['chargeback_minor'] === 9000 && (int) $balanceBeforeQ['remaining_minor'] === 15000, 'The reversal-conflict fixture loss must add to the existing accepted chargeback exposure');
$conflictWonQBody = (string) wp_json_encode(array('id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => time() - 160, 'livemode' => false, 'data' => array('object' => array_merge($revConflictBaseQ, array('amount' => 4000, 'created' => time() - 165, 'status' => 'won')))));
$shouldThrowDecision = true;
add_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10, 2);
$conflictReversalCaughtQ = '';
try { $intake->receive('stripe', $selector, $conflictWonQBody, $headersFor($conflictWonQBody)); } catch (\Throwable $error) { $conflictReversalCaughtQ = $error->getMessage(); }
remove_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10);
dzn_checkout_e2e_assert($conflictReversalCaughtQ === 'simulated_decision_append_loss', 'The reversal-conflict decision append must stop at the simulated loss boundary');
$conflictReversalEventQ = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$conflictReversalCommandQ = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_commands WHERE command_key_digest=%s AND operation='apply_chargeback_reversal'", \Delnavazan\Platform\Core\Application\CommercialIdempotency::key('dzn_phase_2a2t_chargeback_reversal:' . $conflictReversalEventQ)));
dzn_checkout_e2e_assert($conflictReversalCommandQ !== null && (string) $conflictReversalCommandQ->result_state === 'conflicted', 'The conflicting reversal must persist its conflicted command outcome');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $conflictReversalEventQ)) === 0, 'The interrupted reversal-conflict event must have no decision yet');
dzn_checkout_e2e_assert((int) (new ManualRefundService())->refundBalance($obligationBId)['remaining_minor'] === 15000, 'The interrupted conflicting reversal must not clear the accepted loss exposure');
$replayReversalQ = $intake->receive('stripe', $selector, $conflictWonQBody, $headersFor($conflictWonQBody));
dzn_checkout_e2e_assert(($replayReversalQ['verification_state'] ?? null) === 'verified', 'Replaying the interrupted reversal-conflict delivery must converge');
$decisionReversalQ = $latestDecisionForEvent($conflictReversalEventQ);
dzn_checkout_e2e_assert($decisionReversalQ !== null && (string) $decisionReversalQ->decision_state === 'conflicted' && (string) $decisionReversalQ->reason_code === 'conflicting_provider_evidence', 'Replaying a persisted conflicted reversal must publish a terminal conflict, never an observed reversal');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $conflictReversalEventQ)) === 1, 'The replayed reversal conflict must have exactly one terminal decision');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d AND reason_code='chargeback_reversed'", $conflictReversalEventQ)) === 0, 'A conflicted reversal command replay must never publish observed chargeback_reversed');
$lossEvidenceAfterQ = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $lossEvidenceQ->id));
dzn_checkout_e2e_assert($lossEvidenceAfterQ !== null && (string) $lossEvidenceAfterQ->processing_state === 'accepted' && (int) $lossEvidenceAfterQ->amount_minor === 3000, 'The accepted loss must stay counted after the conflicting reversal replay');
dzn_checkout_e2e_assert((int) (new ManualRefundService())->refundBalance($obligationBId)['remaining_minor'] === 15000, 'The conflicting reversal replay must not clear the accepted loss exposure');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $lossEvidenceQ->id)) === 1, 'The conflicting reversal replay must not duplicate the loss review case');

// R. A pre-lifecycle accepted chargeback without account/time proof must stay quarantined when
//    a reversal arrives; after verified loss promotion, a fully proven later reversal releases it
//    exactly once. Reuses clean settled obligation D.
$legacyDisputeD = 'dp_' . bin2hex(random_bytes(12));
$legacyChargeD = 'ch_' . bin2hex(random_bytes(12));
$linkObject($obligationDId, 'charge', $legacyChargeD, 'legacy-unpromoted');
$legacyEpochD = time() - 200;
$legacyAtD = gmdate('Y-m-d H:i:s', $legacyEpochD);
$legacyProviderDigestD = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $legacyDisputeD);
$legacyObligationDigestD = \Delnavazan\Platform\Core\Application\CommercialIdempotency::obligationReference((string) $offerD['offer_uid'] . ':1');
$legacyPurchaseD = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_purchases WHERE offer_id=%d", (int) $offerD['offer_id']));
$legacyFactD = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerFact(array(
    'provider_key' => 'stripe', 'provider_reference_digest' => $legacyProviderDigestD, 'evidence_kind' => 'chargeback',
    'amount_minor' => 5000, 'currency' => 'AUD', 'obligation_reference_digest' => $legacyObligationDigestD,
    'provider_occurred_at' => $legacyAtD, 'provider_account_digest' => null,
    'offer_id' => (int) $offerD['offer_id'], 'obligation_id' => $obligationDId,
));
$wpdb->insert($p . 'commercial_payment_evidence', array(
    'uid' => Identifier::uid(), 'reference_code' => null, 'provider_key' => 'stripe', 'provider_account_digest' => null, 'provider_mode' => 'test',
    'evidence_reference_digest' => $legacyProviderDigestD, 'evidence_fact_digest' => $legacyFactD,
    'evidence_kind' => 'chargeback', 'amount_minor' => 5000, 'currency' => 'AUD',
    'obligation_reference_digest' => $legacyObligationDigestD, 'provider_occurred_at' => $legacyAtD, 'ingested_at' => $legacyAtD,
    'processing_state' => 'accepted', 'reason_code' => null, 'offer_id' => (int) $offerD['offer_id'],
    'purchase_id' => $legacyPurchaseD, 'obligation_id' => $obligationDId, 'created_at' => $legacyAtD, 'created_by' => 1,
));
$legacyEvidenceD = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_reference_digest=%s", $legacyProviderDigestD));
dzn_checkout_e2e_assert($legacyEvidenceD !== null, 'The unpromoted legacy chargeback fixture must exist');
$balanceLegacyD = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $balanceLegacyD['unresolved_chargeback_minor'] === 5000 && (int) $balanceLegacyD['remaining_minor'] === 20000, 'The unpromoted legacy chargeback must be quarantined as unresolved exposure');
$olderReversalDBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $legacyEpochD - 10, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $legacyDisputeD, 'object' => 'dispute', 'amount' => 5000, 'currency' => 'aud', 'status' => 'won',
        'created' => $legacyEpochD, 'charge' => $legacyChargeD,
        'metadata' => array('obligation_reference' => (string) $offerD['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$olderReversalDResult = $intake->receive('stripe', $selector, $olderReversalDBody, $headersFor($olderReversalDBody));
dzn_checkout_e2e_assert(($olderReversalDResult['verification_state'] ?? null) === 'verified' && (int) ($olderReversalDResult['status'] ?? 0) === 200, 'An older reversal naming an unpromoted legacy chargeback must be acknowledged safely');
$afterOlderReversalD = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $legacyEvidenceD->id));
dzn_checkout_e2e_assert($afterOlderReversalD !== null && (string) $afterOlderReversalD->processing_state === 'accepted' && $afterOlderReversalD->reason_code === null, 'A reversal without account/transition proof must not release an unpromoted legacy chargeback');
$balanceAfterOlderD = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $balanceAfterOlderD['unresolved_chargeback_minor'] === 5000 && (int) $balanceAfterOlderD['chargeback_minor'] === 0 && (int) $balanceAfterOlderD['remaining_minor'] === 20000, 'The unpromoted legacy exposure must remain quarantined after an unproven reversal');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $obligationDId)) >= 1, 'An unproven reversal against a legacy chargeback must leave a visible conflict');
$promotionDBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => time() - 100, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $legacyDisputeD, 'object' => 'dispute', 'amount' => 5000, 'currency' => 'aud', 'status' => 'lost',
        'created' => $legacyEpochD, 'charge' => $legacyChargeD,
    )),
));
$promotionDResult = $intake->receive('stripe', $selector, $promotionDBody, $headersFor($promotionDBody));
dzn_checkout_e2e_assert(($promotionDResult['verification_state'] ?? null) === 'verified' && (int) ($promotionDResult['status'] ?? 0) === 200, 'The verified loss promotion for the legacy chargeback must be acknowledged');
$promotedLegacyD = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $legacyEvidenceD->id));
dzn_checkout_e2e_assert($promotedLegacyD !== null && (string) $promotedLegacyD->processing_state === 'accepted' && (string) $promotedLegacyD->reason_code === 'chargeback_authoritative_lost', 'The verified loss must promote the legacy chargeback with account and transition proof');
$balancePromotedD = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $balancePromotedD['unresolved_chargeback_minor'] === 0 && (int) $balancePromotedD['chargeback_minor'] === 5000 && (int) $balancePromotedD['remaining_minor'] === 20000, 'The promoted legacy chargeback must count as authoritative exposure');
$laterReversalDBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => time() - 10, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $legacyDisputeD, 'object' => 'dispute', 'amount' => 5000, 'currency' => 'aud', 'status' => 'won',
        'created' => $legacyEpochD, 'charge' => $legacyChargeD,
        'metadata' => array('obligation_reference' => (string) $offerD['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$laterReversalDResult = $intake->receive('stripe', $selector, $laterReversalDBody, $headersFor($laterReversalDBody));
dzn_checkout_e2e_assert(($laterReversalDResult['verification_state'] ?? null) === 'verified' && (int) ($laterReversalDResult['status'] ?? 0) === 200, 'A fully proven later reversal must be acknowledged');
$laterReversalEventD = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$releasedLegacyD = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $legacyEvidenceD->id));
dzn_checkout_e2e_assert($releasedLegacyD !== null && (string) $releasedLegacyD->processing_state === 'reversed' && (string) $releasedLegacyD->reason_code === 'chargeback_reversed', 'A fully proven later reversal must release the promoted legacy chargeback');
$balanceReleasedD = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $balanceReleasedD['unresolved_chargeback_minor'] === 0 && (int) $balanceReleasedD['chargeback_minor'] === 0 && (int) $balanceReleasedD['remaining_minor'] === 25000, 'The proven later reversal must restore the legacy obligation balance');
$reviewCountLegacyD = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $legacyEvidenceD->id));
$reversalExceptionCountD = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE evidence_id=%d AND reason_code='chargeback_reversed'", (int) $legacyEvidenceD->id));
dzn_checkout_e2e_assert($reversalExceptionCountD === 1, 'The proven later reversal must leave exactly one visible reversal record');
$replayLaterReversalD = $intake->receive('stripe', $selector, $laterReversalDBody, $headersFor($laterReversalDBody));
dzn_checkout_e2e_assert(($replayLaterReversalD['verification_state'] ?? null) === 'verified', 'Replaying the proven later reversal must converge');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $laterReversalEventD)) === 1, 'Replaying the proven later reversal must keep one terminal decision');
$releasedReplayLegacyD = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $legacyEvidenceD->id));
dzn_checkout_e2e_assert($releasedReplayLegacyD !== null && (string) $releasedReplayLegacyD->processing_state === 'reversed', 'Replaying the later reversal must not alter the released legacy row');
dzn_checkout_e2e_assert((int) (new ManualRefundService())->refundBalance($obligationDId)['remaining_minor'] === 25000, 'Replaying the later reversal must release the exposure exactly once');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $legacyEvidenceD->id)) === $reviewCountLegacyD, 'Replaying the later reversal must not duplicate the legacy review case');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE evidence_id=%d AND reason_code='chargeback_reversed'", (int) $legacyEvidenceD->id)) === 1, 'Replaying the later reversal must not write a second reversal record');

// S. Contradictory reversal attribution (metadata target vs mapped object, or conflicting object
//    mappings) must not create markers or release exposure, both before and after a loss.
$openConflictForDigest = static function (string $digest, ?int $obligationId = null) use ($wpdb, $p): int {
    $needle = '"provider_reference_digest":"' . $digest . '"';
    if ($obligationId === null) {
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND state='open' AND INSTR(safe_detail,%s)>0", $needle));
    }
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND state='open' AND obligation_id=%d AND INSTR(safe_detail,%s)>0", $obligationId, $needle));
};
$reversalObservationRowsForDigest = static function (string $digest) use ($wpdb, $p): int {
    $needle = '"provider_reference_digest":"' . $digest . '"';
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='chargeback_reversed' AND INSTR(safe_detail,%s)>0", $needle));
};
$attributionBase = time() - 600;
// S1. Metadata names K, provider object chargeL is mapped to L; reversal arrives before any loss.
$s1Dispute = 'dp_' . bin2hex(random_bytes(12));
$s1Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $s1Dispute);
$s1Before = (new ManualRefundService())->refundBalance($obligationKId);
$s1ReversalBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $attributionBase - 10, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $s1Dispute, 'object' => 'dispute', 'amount' => 2500, 'currency' => strtolower((string) $offerK['currency']),
        'status' => 'won', 'created' => $attributionBase - 20, 'charge' => $chargeL,
        'metadata' => array('obligation_reference' => (string) $offerK['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $s1ReversalBody, $headersFor($s1ReversalBody));
$s1ReversalEvent = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$s1Decision = $latestDecisionForEvent($s1ReversalEvent);
dzn_checkout_e2e_assert($s1Decision !== null && (string) $s1Decision->decision_state === 'conflicted' && (string) $s1Decision->reason_code === 'conflicting_provider_evidence', 'A reversal naming K with an object mapped to L must record a terminal conflict');
dzn_checkout_e2e_assert($openConflictForDigest($s1Digest, $obligationKId) >= 1, 'Contradictory metadata/mapping reversal must leave a visible conflict');
dzn_checkout_e2e_assert($reversalObservationRowsForDigest($s1Digest) === 0, 'Contradictory reversal attribution must not create an authoritative reversal marker');
$s1LossBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $attributionBase - 40, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $s1Dispute, 'object' => 'dispute', 'amount' => 2500, 'currency' => strtolower((string) $offerK['currency']),
        'status' => 'lost', 'created' => $attributionBase - 50, 'charge' => $chargeK,
        'metadata' => array('obligation_reference' => (string) $offerK['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $s1LossBody, $headersFor($s1LossBody));
$s1After = (new ManualRefundService())->refundBalance($obligationKId);
dzn_checkout_e2e_assert((int) $s1After['chargeback_minor'] === (int) $s1Before['chargeback_minor'] + 2500 && (int) $s1After['remaining_minor'] === (int) $s1Before['remaining_minor'] - 2500, 'A contradictory reversal before loss must not suppress the later loss on K');
// S2. Accepted loss on I, then a reversal naming I with chargeB mapped to B.
$s2Dispute = 'dp_' . bin2hex(random_bytes(12));
$s2Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $s2Dispute);
$s2LossBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $attributionBase - 70, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $s2Dispute, 'object' => 'dispute', 'amount' => 1500, 'currency' => strtolower((string) $offerI['currency']),
        'status' => 'lost', 'created' => $attributionBase - 80, 'charge' => $chargeI,
        'metadata' => array('obligation_reference' => (string) $offerI['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $s2LossBody, $headersFor($s2LossBody));
$s2EvidenceBefore = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $s2Digest));
dzn_checkout_e2e_assert($s2EvidenceBefore !== null && (string) $s2EvidenceBefore->processing_state === 'accepted', 'The S2 loss on I must be accepted before the contradictory reversal');
$s2BalanceBefore = (new ManualRefundService())->refundBalance($obligationIId);
$s2ReversalBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $attributionBase - 55, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $s2Dispute, 'object' => 'dispute', 'amount' => 1500, 'currency' => strtolower((string) $offerI['currency']),
        'status' => 'won', 'created' => $attributionBase - 65, 'charge' => $chargeB,
        'metadata' => array('obligation_reference' => (string) $offerI['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $s2ReversalBody, $headersFor($s2ReversalBody));
$s2Event = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$s2Decision = $latestDecisionForEvent($s2Event);
dzn_checkout_e2e_assert($s2Decision !== null && (string) $s2Decision->decision_state === 'conflicted' && (string) $s2Decision->reason_code === 'conflicting_provider_evidence', 'A reversal naming I with an object mapped to B must record a terminal conflict after loss');
$s2EvidenceAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $s2EvidenceBefore->id));
dzn_checkout_e2e_assert($s2EvidenceAfter !== null && (string) $s2EvidenceAfter->processing_state === 'accepted', 'Contradictory reversal attribution must not clear the accepted loss on I');
$s2BalanceAfter = (new ManualRefundService())->refundBalance($obligationIId);
dzn_checkout_e2e_assert((int) $s2BalanceAfter['chargeback_minor'] === (int) $s2BalanceBefore['chargeback_minor'] && (int) $s2BalanceAfter['remaining_minor'] === (int) $s2BalanceBefore['remaining_minor'], 'Contradictory reversal attribution must leave the accepted loss balance unchanged');
dzn_checkout_e2e_assert($openConflictForDigest($s2Digest, $obligationIId) >= 1 && $reversalObservationRowsForDigest($s2Digest) === 0, 'Contradictory post-loss reversal must leave a visible conflict and no marker');
// S3/S4. Conflicting object mappings without metadata, before and after loss.
$conflictIntentL = 'pi_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
$conflictLinkL = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationLId,
    'object_reference' => $conflictIntentL, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-conflict-attribution-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-conflict-attribution'));
dzn_checkout_e2e_assert((string) ($conflictLinkL['state'] ?? '') === 'linked', 'The second conflicting attribution mapping must link for the S3/S4 fixtures');
$s3Dispute = 'dp_' . bin2hex(random_bytes(12));
$s3Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $s3Dispute);
$s3Before = (new ManualRefundService())->refundBalance($obligationEId);
$s3ReversalBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $attributionBase - 110, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $s3Dispute, 'object' => 'dispute', 'amount' => 1700, 'currency' => strtolower((string) $offerE['currency']),
        'status' => 'won', 'created' => $attributionBase - 120, 'charge' => $chargeE, 'payment_intent' => $conflictIntentL,
        'metadata' => array('provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $s3ReversalBody, $headersFor($s3ReversalBody));
$s3Event = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$s3Decision = $latestDecisionForEvent($s3Event);
dzn_checkout_e2e_assert($s3Decision !== null && (string) $s3Decision->decision_state === 'conflicted' && (string) $s3Decision->reason_code === 'conflicting_provider_evidence', 'A reversal with conflicting object mappings and no metadata must record a terminal conflict');
dzn_checkout_e2e_assert($openConflictForDigest($s3Digest) >= 1 && $reversalObservationRowsForDigest($s3Digest) === 0, 'Conflicting object mappings before loss must leave a visible conflict and no marker');
$s3LossBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $attributionBase - 140, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $s3Dispute, 'object' => 'dispute', 'amount' => 1700, 'currency' => strtolower((string) $offerE['currency']),
        'status' => 'lost', 'created' => $attributionBase - 150, 'charge' => $chargeE,
        'metadata' => array('obligation_reference' => (string) $offerE['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $s3LossBody, $headersFor($s3LossBody));
$s3After = (new ManualRefundService())->refundBalance($obligationEId);
dzn_checkout_e2e_assert((int) $s3After['chargeback_minor'] === (int) $s3Before['chargeback_minor'] + 1700 && (int) $s3After['remaining_minor'] === (int) $s3Before['remaining_minor'] - 1700, 'A conflicting-mapping reversal before loss must not suppress the later loss on E');
$s4Dispute = 'dp_' . bin2hex(random_bytes(12));
$s4Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $s4Dispute);
$s4LossBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $attributionBase - 170, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $s4Dispute, 'object' => 'dispute', 'amount' => 1800, 'currency' => strtolower((string) $offerM['currency']),
        'status' => 'lost', 'created' => $attributionBase - 180, 'charge' => $chargeM,
        'metadata' => array('obligation_reference' => (string) $offerM['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $s4LossBody, $headersFor($s4LossBody));
$s4EvidenceBefore = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $s4Digest));
dzn_checkout_e2e_assert($s4EvidenceBefore !== null && (string) $s4EvidenceBefore->processing_state === 'accepted', 'The S4 loss on M must be accepted before the conflicting reversal');
$s4BalanceBefore = (new ManualRefundService())->refundBalance($obligationMId);
$s4ReversalBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $attributionBase - 155, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $s4Dispute, 'object' => 'dispute', 'amount' => 1800, 'currency' => strtolower((string) $offerM['currency']),
        'status' => 'won', 'created' => $attributionBase - 165, 'charge' => $chargeM, 'payment_intent' => $conflictIntentL,
        'metadata' => array('provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $s4ReversalBody, $headersFor($s4ReversalBody));
$s4Event = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$s4Decision = $latestDecisionForEvent($s4Event);
dzn_checkout_e2e_assert($s4Decision !== null && (string) $s4Decision->decision_state === 'conflicted' && (string) $s4Decision->reason_code === 'conflicting_provider_evidence', 'A reversal with conflicting object mappings after loss must record a terminal conflict');
$s4EvidenceAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $s4EvidenceBefore->id));
dzn_checkout_e2e_assert($s4EvidenceAfter !== null && (string) $s4EvidenceAfter->processing_state === 'accepted', 'Conflicting-mapping reversal after loss must not clear the accepted loss on M');
$s4BalanceAfter = (new ManualRefundService())->refundBalance($obligationMId);
dzn_checkout_e2e_assert((int) $s4BalanceAfter['chargeback_minor'] === (int) $s4BalanceBefore['chargeback_minor'] && (int) $s4BalanceAfter['remaining_minor'] === (int) $s4BalanceBefore['remaining_minor'], 'Conflicting-mapping reversal after loss must leave the balance unchanged');
dzn_checkout_e2e_assert($openConflictForDigest($s4Digest, $obligationMId) >= 1 && $reversalObservationRowsForDigest($s4Digest) === 0, 'Conflicting-mapping post-loss reversal must leave a visible conflict and no marker');

// T. A 6,000 loss with later 3,000 and 6,000 reversal observations converges to identical
//    conservative exposure in every delivery order, with visible conflict and no duplicate consequence.
$multiBase = time() - 900;
$multiLossObj = $multiBase - 60;
$multiLossEvent = $multiBase - 50;
$multiRev3000Obj = $multiBase - 30;
$multiRev3000Event = $multiBase - 20;
$multiRev6000Obj = $multiBase - 25;
$multiRev6000Event = $multiBase - 10;
$multiPlans = array(
    'rev3000-rev6000-loss' => array(
        'offer' => $offerC, 'obligationId' => $obligationCId, 'charge' => $chargeC, 'intent' => $intentC,
        'order' => array(
            array('status' => 'won', 'amount' => 3000, 'obj' => $multiRev3000Obj, 'event' => $multiRev3000Event),
            array('status' => 'won', 'amount' => 6000, 'obj' => $multiRev6000Obj, 'event' => $multiRev6000Event),
            array('status' => 'lost', 'amount' => 6000, 'obj' => $multiLossObj, 'event' => $multiLossEvent),
        ),
    ),
    'rev6000-rev3000-loss' => array(
        'offer' => $offerI, 'obligationId' => $obligationIId, 'charge' => $chargeI, 'intent' => null,
        'order' => array(
            array('status' => 'won', 'amount' => 6000, 'obj' => $multiRev6000Obj, 'event' => $multiRev6000Event),
            array('status' => 'won', 'amount' => 3000, 'obj' => $multiRev3000Obj, 'event' => $multiRev3000Event),
            array('status' => 'lost', 'amount' => 6000, 'obj' => $multiLossObj, 'event' => $multiLossEvent),
        ),
    ),
    'loss-rev6000-rev3000' => array(
        'offer' => $offerK, 'obligationId' => $obligationKId, 'charge' => $chargeK, 'intent' => null,
        'order' => array(
            array('status' => 'lost', 'amount' => 6000, 'obj' => $multiLossObj, 'event' => $multiLossEvent),
            array('status' => 'won', 'amount' => 6000, 'obj' => $multiRev6000Obj, 'event' => $multiRev6000Event),
            array('status' => 'won', 'amount' => 3000, 'obj' => $multiRev3000Obj, 'event' => $multiRev3000Event),
        ),
    ),
    'loss-rev3000-rev6000' => array(
        'offer' => $offerL, 'obligationId' => $obligationLId, 'charge' => $chargeL, 'intent' => null,
        'order' => array(
            array('status' => 'lost', 'amount' => 6000, 'obj' => $multiLossObj, 'event' => $multiLossEvent),
            array('status' => 'won', 'amount' => 3000, 'obj' => $multiRev3000Obj, 'event' => $multiRev3000Event),
            array('status' => 'won', 'amount' => 6000, 'obj' => $multiRev6000Obj, 'event' => $multiRev6000Event),
        ),
    ),
);
$multiDeltas = array();
foreach ($multiPlans as $multiLabel => $multiPlan) {
    $multiOffer = $multiPlan['offer'];
    $multiObligationId = (int) $multiPlan['obligationId'];
    $multiCharge = (string) $multiPlan['charge'];
    $multiIntent = $multiPlan['intent'];
    $multiDispute = 'dp_' . bin2hex(random_bytes(12));
    $multiDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $multiDispute);
    $multiBefore = (new ManualRefundService())->refundBalance($multiObligationId);
    $multiConflictBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $multiObligationId));
    foreach ($multiPlan['order'] as $multiStep) {
        $multiObject = array(
            'id' => $multiDispute, 'object' => 'dispute', 'amount' => (int) $multiStep['amount'],
            'currency' => strtolower((string) $multiOffer['currency']), 'status' => $multiStep['status'],
            'created' => (int) $multiStep['obj'], 'charge' => $multiCharge,
            'metadata' => array('obligation_reference' => (string) $multiOffer['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
        );
        if ($multiIntent !== null) $multiObject['payment_intent'] = $multiIntent;
        $multiBody = (string) wp_json_encode(array(
            'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed',
            'created' => (int) $multiStep['event'], 'livemode' => false, 'data' => array('object' => $multiObject),
        ));
        $multiResult = $intake->receive('stripe', $selector, $multiBody, $headersFor($multiBody));
        dzn_checkout_e2e_assert(($multiResult['verification_state'] ?? null) === 'verified', 'Every multi-reversal delivery must be acknowledged: ' . $multiLabel);
    }
    $multiAfter = (new ManualRefundService())->refundBalance($multiObligationId);
    $multiEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $multiDigest));
    dzn_checkout_e2e_assert($multiEvidence !== null && (string) $multiEvidence->processing_state === 'accepted' && (int) $multiEvidence->amount_minor === 6000, 'Multiple conflicting reversal observations must conservatively retain the 6,000 loss exposure: ' . $multiLabel);
    dzn_checkout_e2e_assert((int) $multiAfter['chargeback_minor'] === (int) $multiBefore['chargeback_minor'] + 6000 && (int) $multiAfter['remaining_minor'] === (int) $multiBefore['remaining_minor'] - 6000, 'Multi-reversal exposure delta must be identical conservative 6,000: ' . $multiLabel . ' got ' . (int)$multiAfter['chargeback_minor'] . '/' . (int)$multiAfter['remaining_minor']);
    dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $multiDigest)) === 1, 'Multiple reversal observations must not duplicate the loss evidence row: ' . $multiLabel);
    dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $multiEvidence->id)) === 1, 'Multiple reversal observations must leave exactly one chargeback review case: ' . $multiLabel);
    $multiConflictAfter = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $multiObligationId));
    dzn_checkout_e2e_assert($multiConflictAfter > $multiConflictBefore, 'Multiple conflicting reversal observations must leave a visible conflict: ' . $multiLabel);
    $multiDeltas[$multiLabel] = array((int) $multiAfter['chargeback_minor'] - (int) $multiBefore['chargeback_minor'], (int) $multiBefore['remaining_minor'] - (int) $multiAfter['remaining_minor']);
}
foreach ($multiDeltas as $multiLabel => $multiDelta) {
    dzn_checkout_e2e_assert($multiDelta === array(6000, 6000), 'Each multi-reversal delivery order must converge on the same conservative exposure delta: ' . $multiLabel);
}

// U. A second database connection commits detaching the mapping after intake attribution but
//    before immediate posting; the posting transaction must reject the stale attribution.
$raceIntentD = 'pi_' . bin2hex(random_bytes(12));
$raceChargeD = 'ch_' . bin2hex(random_bytes(12));
$raceRefundD = 're_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
$raceLinkD = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationDId,
    'object_reference' => $raceIntentD, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-race-link-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-race-link'));
dzn_checkout_e2e_assert((string) ($raceLinkD['state'] ?? '') === 'linked', 'The immediate-posting race mapping must link');
dzn_checkout_e2e_assert(function_exists('proc_open'), 'The immediate-posting detach race requires proc_open');
$raceDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-stripe-detach-race-' . bin2hex(random_bytes(6));
dzn_checkout_e2e_assert(mkdir($raceDir, 0700, true), 'The detach-race fixture directory must be creatable');
$raceDone = $raceDir . '/done';
$raceError = $raceDir . '/error';
$raceEnv = getenv();
if (!is_array($raceEnv)) $raceEnv = array();
$raceEnv = array_merge($raceEnv, array(
    'DZN_STRIPE_MAPPING_DETACH' => 'authority',
    'DZN_WP_ROOT' => ABSPATH,
    'DZN_CHILD_OBJECT_ID' => (string) $raceLinkD['provider_object_id'],
    'DZN_CHILD_KEY' => 'stripe-e2e-detach-race-' . bin2hex(random_bytes(6)),
    'DZN_CHILD_DONE' => $raceDone,
    'DZN_CHILD_ERROR' => $raceError,
));
$raceProcess = null;
$racePipes = array();
$raceHook = static function (int $eventId, ?int $obligationId) use (&$raceProcess, &$racePipes, $raceEnv, $raceDone, $raceDir, $obligationDId): void {
    if ($raceProcess !== null || $obligationId !== $obligationDId) return;
    $raceProcess = proc_open(array(PHP_BINARY, __DIR__ . '/stripe-checkout-mapping-detach-helper.php'), array(
        1 => array('pipe', 'w'), 2 => array('pipe', 'w'),
    ), $racePipes, null, $raceEnv);
    if (!is_resource($raceProcess)) throw new RuntimeException('The detach-race helper process must start');
    $deadline = microtime(true) + 20.0;
    while (!is_file($raceDone) && microtime(true) < $deadline) usleep(20000);
    if (!is_file($raceDone)) throw new RuntimeException('The detach-race helper must commit detachment before posting');
};
add_action('dzn_phase_2a2t_after_attribution_before_posting', $raceHook, 10, 2);
$raceBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 5, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $raceRefundD, 'object' => 'refund', 'amount' => 2000, 'currency' => strtolower((string) $offerD['currency']),
        'status' => 'succeeded', 'created' => time() - 6, 'charge' => $raceChargeD, 'payment_intent' => $raceIntentD,
        'metadata' => array('provider_account_reference' => $accountReference),
    )),
));
$raceCaught = '';
$raceResult = null;
try {
    $raceResult = $intake->receive('stripe', $selector, $raceBody, $headersFor($raceBody));
} catch (\Throwable $error) {
    $raceCaught = $error->getMessage();
}
remove_action('dzn_phase_2a2t_after_attribution_before_posting', $raceHook, 10);
$raceExit = -1;
$raceStderr = '';
if (is_resource($raceProcess)) {
    stream_get_contents($racePipes[1]);
    $raceStderr = trim((string) stream_get_contents($racePipes[2]));
    fclose($racePipes[1]);
    fclose($racePipes[2]);
    $raceExit = proc_close($raceProcess);
}
$raceChildError = is_file($raceError) ? trim((string) file_get_contents($raceError)) : '';
@unlink($raceDone);
@unlink($raceError);
@rmdir($raceDir);
dzn_checkout_e2e_assert($raceCaught === '' && $raceExit === 0 && $raceChildError === '', 'The second-connection detach helper must commit cleanly: ' . $raceCaught . ' ' . $raceChildError . ' ' . $raceStderr);
dzn_checkout_e2e_assert(($raceResult['verification_state'] ?? null) === 'verified', 'The raced signed refund delivery must still be acknowledged');
$raceEventId = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$raceDecision = $latestDecisionForEvent($raceEventId);
dzn_checkout_e2e_assert($raceDecision !== null && (string) $raceDecision->decision_state === 'conflicted' && (string) $raceDecision->reason_code === 'conflicting_provider_evidence', 'The raced delivery must record a terminal conflict because its mapping detached before posting');
$raceDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $raceRefundD);
$raceEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='refund' AND evidence_reference_digest=%s", $raceDigest));
dzn_checkout_e2e_assert($raceEvidence !== null && (string) $raceEvidence->processing_state === 'rejected' && (string) $raceEvidence->reason_code === 'ambiguous_obligation_attribution', 'Immediate posting after mapping detachment must reject without accepting the refund');
dzn_checkout_e2e_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}payment_provider_objects WHERE id=%d", (int) $raceLinkD['provider_object_id'])) === 'detached', 'The second connection must have committed the mapping detach');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $raceEvidence->id)) === 0, 'The raced rejected evidence must not open a refund review case');
$raceBalance = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $raceBalance['refunded_minor'] === 0 && (int) $raceBalance['remaining_minor'] === 25000, 'The raced rejected refund must not consume the old obligation balance');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='ambiguous_obligation_attribution' AND evidence_id=%d AND state='open'", (int) $raceEvidence->id)) >= 1, 'The raced rejected evidence must remain visibly blocked for attribution review');

// V. Central reversal-state resolution: matching reversals then contradiction, stale vs valid
//    reversal ordering, suppressed-loss restoration, observation overflow and failed history read.
$vBase = time() - 1200;
// V1. Two matching reversals followed by a contradiction restore counted exposure.
$v1Dispute = 'dp_' . bin2hex(random_bytes(12));
$v1Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $v1Dispute);
$v1Before = (new ManualRefundService())->refundBalance($obligationDId);
$v1ConflictBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $obligationDId));
$sendDclosed = static function (string $dispute, string $status, int $amount, int $objCreated, int $eventCreated, bool $metadata = true) use ($intake, $selector, $headersFor, $offerD, $legacyChargeD, $accountReference): array {
    $object = array(
        'id' => $dispute, 'object' => 'dispute', 'amount' => $amount, 'currency' => strtolower((string) $offerD['currency']),
        'status' => $status, 'created' => $objCreated, 'charge' => $legacyChargeD,
    );
    if ($metadata) $object['metadata'] = array('obligation_reference' => (string) $offerD['offer_uid'] . ':1', 'provider_account_reference' => $accountReference);
    $body = (string) wp_json_encode(array('id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $eventCreated, 'livemode' => false, 'data' => array('object' => $object)));
    return $intake->receive('stripe', $selector, $body, $headersFor($body));
};
$sendDclosed($v1Dispute, 'lost', 2000, $vBase - 100, $vBase - 50);
$v1LossEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $v1Digest));
dzn_checkout_e2e_assert($v1LossEvidence !== null && (string) $v1LossEvidence->processing_state === 'accepted', 'V1 loss must first be accepted');
$v1Rev1 = $sendDclosed($v1Dispute, 'won', 2000, $vBase - 100, $vBase - 30);
$v1Rev1Event = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$v1Rev1Decision = $latestDecisionForEvent($v1Rev1Event);
dzn_checkout_e2e_assert(($v1Rev1['verification_state'] ?? null) === 'verified' && $v1Rev1Decision !== null && (string) $v1Rev1Decision->reason_code === 'chargeback_reversed', 'The first matching reversal must be observed reversed');
$v1Rev2 = $sendDclosed($v1Dispute, 'won', 2000, $vBase - 100, $vBase - 20);
$v1Rev2Event = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$v1Rev2Decision = $latestDecisionForEvent($v1Rev2Event);
dzn_checkout_e2e_assert(($v1Rev2['verification_state'] ?? null) === 'verified' && $v1Rev2Decision !== null && (string) $v1Rev2Decision->reason_code === 'chargeback_reversed', 'The second consistent reversal must remain observed reversed');
$v1Rev3 = $sendDclosed($v1Dispute, 'won', 1000, $vBase - 100, $vBase - 10);
$v1Rev3Event = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$v1Rev3Decision = $latestDecisionForEvent($v1Rev3Event);
dzn_checkout_e2e_assert(($v1Rev3['verification_state'] ?? null) === 'verified' && $v1Rev3Decision !== null && (string) $v1Rev3Decision->decision_state === 'conflicted' && (string) $v1Rev3Decision->reason_code === 'conflicting_provider_evidence', 'A contradiction after multiple matching reversals must record a terminal conflict');
$v1Evidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $v1LossEvidence->id));
dzn_checkout_e2e_assert($v1Evidence !== null && (string) $v1Evidence->processing_state === 'accepted', 'A contradiction after multiple matching reversals must restore the accepted loss');
$v1After = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $v1After['chargeback_minor'] === (int) $v1Before['chargeback_minor'] + 2000 && (int) $v1After['remaining_minor'] === (int) $v1Before['remaining_minor'] - 2000, 'Two matching reversals plus contradiction must conservatively count the full 2,000 loss');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $v1Evidence->id)) === 1, 'Restored V1 loss must have exactly one review case');
// V2. Stale and valid same-facts reversals in both delivery orders.
foreach (array(
    'stale-first' => array(array('status' => 'lost', 'obj' => $vBase - 200, 'event' => $vBase - 150), array('status' => 'won', 'obj' => $vBase - 200, 'event' => $vBase - 180), array('status' => 'won', 'obj' => $vBase - 200, 'event' => $vBase - 120)),
    'valid-first' => array(array('status' => 'lost', 'obj' => $vBase - 200, 'event' => $vBase - 150), array('status' => 'won', 'obj' => $vBase - 200, 'event' => $vBase - 120), array('status' => 'won', 'obj' => $vBase - 200, 'event' => $vBase - 180)),
) as $v2Label => $v2Steps) {
    $v2Dispute = 'dp_' . bin2hex(random_bytes(12));
    $v2Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $v2Dispute);
    $v2Before = (new ManualRefundService())->refundBalance($obligationDId);
    $v2ConflictBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $obligationDId));
    foreach ($v2Steps as $v2Step) {
        $v2Result = $sendDclosed($v2Dispute, (string) $v2Step['status'], 1800, (int) $v2Step['obj'], (int) $v2Step['event']);
        dzn_checkout_e2e_assert(($v2Result['verification_state'] ?? null) === 'verified', 'Every stale/valid reversal delivery must be acknowledged: ' . $v2Label);
    }
    $v2Evidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $v2Digest));
    dzn_checkout_e2e_assert($v2Evidence !== null && (string) $v2Evidence->processing_state === 'reversed', 'A valid newer reversal must remain authoritative regardless of stale reversal order: ' . $v2Label);
    $v2After = (new ManualRefundService())->refundBalance($obligationDId);
    dzn_checkout_e2e_assert((int) $v2After['chargeback_minor'] === (int) $v2Before['chargeback_minor'] && (int) $v2After['remaining_minor'] === (int) $v2Before['remaining_minor'], 'A stale same-facts reversal must not undo a valid newer reversal: ' . $v2Label);
    dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $obligationDId)) > $v2ConflictBefore, 'Stale reversal history must leave a visible conflict: ' . $v2Label);
}
// V3. Matching reversal -> suppressed loss -> contradictory reversal on a settled obligation.
$v3Dispute = 'dp_' . bin2hex(random_bytes(12));
$v3Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $v3Dispute);
$v3Before = (new ManualRefundService())->refundBalance($obligationDId);
$sendDclosed($v3Dispute, 'won', 1500, $vBase - 300, $vBase - 270);
$sendDclosed($v3Dispute, 'lost', 1500, $vBase - 300, $vBase - 290);
$v3Suppressed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $v3Digest));
dzn_checkout_e2e_assert($v3Suppressed !== null && (string) $v3Suppressed->processing_state === 'rejected' && (string) $v3Suppressed->reason_code === 'chargeback_reversed', 'A matching reversal delivered first must suppress the later older loss');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $v3Suppressed->id)) === 0, 'The suppressed loss must not open a review case while the reversal is authoritative');
$v3SecondMatch = $sendDclosed($v3Dispute, 'won', 1500, $vBase - 300, $vBase - 260);
$v3SecondEvent = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$v3SecondDecision = $latestDecisionForEvent($v3SecondEvent);
dzn_checkout_e2e_assert(($v3SecondMatch['verification_state'] ?? null) === 'verified' && $v3SecondDecision !== null && (string) $v3SecondDecision->reason_code === 'chargeback_reversed', 'The intervening second matching reversal must remain observed reversed');
$v3StillSuppressed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $v3Suppressed->id));
dzn_checkout_e2e_assert($v3StillSuppressed !== null && (string) $v3StillSuppressed->processing_state === 'rejected' && (string) $v3StillSuppressed->reason_code === 'chargeback_reversed', 'The second matching reversal must keep the suppressed loss uncounted');
$v3BeforeContradiction = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $v3BeforeContradiction['chargeback_minor'] === (int) $v3Before['chargeback_minor'], 'The second matching reversal must not consume exposure');
$sendDclosed($v3Dispute, 'won', 3000, $vBase - 300, $vBase - 250);
$v3ContradictionEvent = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$v3ContradictionDecision = $latestDecisionForEvent($v3ContradictionEvent);
dzn_checkout_e2e_assert($v3ContradictionDecision !== null && (string) $v3ContradictionDecision->decision_state === 'conflicted' && (string) $v3ContradictionDecision->reason_code === 'conflicting_provider_evidence', 'A reversal contradicting the marker must record a terminal conflict');
$v3Evidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $v3Suppressed->id));
dzn_checkout_e2e_assert($v3Evidence !== null && (string) $v3Evidence->processing_state === 'accepted' && (int) $v3Evidence->amount_minor === 1500, 'A contradictory reversal must restore the previously suppressed 1,500 loss');
$v3After = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $v3After['chargeback_minor'] === (int) $v3Before['chargeback_minor'] + 1500 && (int) $v3After['remaining_minor'] === (int) $v3Before['remaining_minor'] - 1500, 'Suppressed-loss restoration must consume the exact 1,500 settled balance');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $v3Evidence->id)) === 1, 'Restored suppressed loss must open exactly one routed review case');
// V4. A contradiction beyond the observation query limit fails closed and counts the loss.
$v4Dispute = 'dp_' . bin2hex(random_bytes(12));
$v4Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $v4Dispute);
$v4Now = gmdate('Y-m-d H:i:s');
for ($v4Index = 0; $v4Index < 205; $v4Index++) {
    $v4Detail = wp_json_encode(array(
        'provider_reference_digest' => $v4Digest, 'reversal_observation' => true,
        'amount_minor' => 2200, 'currency' => strtoupper((string) $offerD['currency']),
        'provider_account_id' => $accountId, 'obligation_id' => $obligationDId,
        'transition_at' => gmdate('Y-m-d H:i:s', time() - 5),
    ));
    $v4Inserted = $wpdb->insert($p . 'commercial_exceptions', array(
        'uid' => Identifier::uid(), 'reference_code' => null, 'reason_code' => 'chargeback_reversed', 'severity' => 'warning', 'state' => 'open',
        'fingerprint' => hash('sha256', 'fin002-overflow-observation-' . $v4Index . '-' . bin2hex(random_bytes(4))),
        'summary' => 'Synthetic overflow reversal observation', 'safe_detail' => $v4Detail,
        'offer_id' => (int) $offerD['offer_id'], 'obligation_id' => $obligationDId,
        'detected_at' => $v4Now, 'last_seen_at' => $v4Now, 'occurrence_count' => 1, 'created_at' => $v4Now, 'created_by' => 1,
    ));
    dzn_checkout_e2e_assert($v4Inserted !== false, 'The overflow reversal observation fixture must persist');
}
$v4Before = (new ManualRefundService())->refundBalance($obligationDId);
$sendDclosed($v4Dispute, 'lost', 2200, $vBase - 400, $vBase - 320);
$v4Evidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $v4Digest));
dzn_checkout_e2e_assert($v4Evidence !== null && (string) $v4Evidence->processing_state === 'accepted' && (int) $v4Evidence->amount_minor === 2200, 'An incomplete reversal history must fail closed and count the 2,200 loss');
$v4After = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $v4After['chargeback_minor'] === (int) $v4Before['chargeback_minor'] + 2200 && (int) $v4After['remaining_minor'] === (int) $v4Before['remaining_minor'] - 2200, 'Incomplete reversal history must conservatively consume the loss');
// V5. A failed reversal-history read fails closed and counts the loss.
$v5Dispute = 'dp_' . bin2hex(random_bytes(12));
$v5Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $v5Dispute);
$v5Before = (new ManualRefundService())->refundBalance($obligationDId);
$v5ConflictBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $obligationDId));
$v5FailFilter = static function (string $query) use ($wpdb, $p, $v5Digest): string {
    if (stripos(ltrim($query), 'SELECT') === 0 && str_contains($query, 'FROM ' . $p . 'commercial_exceptions') && str_contains($query, $v5Digest) && str_contains($query, 'reversal_observation')) {
        return 'SELECT * FROM ' . $p . 'dzn_missing_reversal_history_table';
    }
    return $query;
};
add_filter('query', $v5FailFilter, 10, 1);
$v5Suppressed = $wpdb->suppress_errors(true);
try {
    $v5Result = $sendDclosed($v5Dispute, 'lost', 1600, $vBase - 500, $vBase - 430);
} finally {
    $wpdb->suppress_errors($v5Suppressed);
    remove_filter('query', $v5FailFilter, 10);
}
dzn_checkout_e2e_assert(($v5Result['verification_state'] ?? null) === 'verified', 'A failed reversal-history read must still acknowledge the verified loss');
$v5Evidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $v5Digest));
dzn_checkout_e2e_assert($v5Evidence !== null && (string) $v5Evidence->processing_state === 'accepted' && (int) $v5Evidence->amount_minor === 1600, 'A failed reversal-history read must fail closed and count the 1,600 loss');
$v5After = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $v5After['chargeback_minor'] === (int) $v5Before['chargeback_minor'] + 1600 && (int) $v5After['remaining_minor'] === (int) $v5Before['remaining_minor'] - 1600, 'A failed reversal-history read must conservatively consume the loss');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $obligationDId)) > $v5ConflictBefore, 'A failed reversal-history read must leave a visible conflict');

// V6/V7. Failed exposure/reservation aggregate reads must fail closed, not look like zero
//      accepted refunds/chargebacks or zero reserved refunds. Prior accepted refund and chargeback
//      exposure exists on obligation D before the injected read failure.
$v6SeedRefund = 're_' . bin2hex(random_bytes(12));
$v6SeedBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 8, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $v6SeedRefund, 'object' => 'refund', 'amount' => 500, 'currency' => strtolower((string) $offerD['currency']),
        'status' => 'succeeded', 'created' => time() - 9, 'charge' => $legacyChargeD,
    )),
));
$intake->receive('stripe', $selector, $v6SeedBody, $headersFor($v6SeedBody));
$v6SeedRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='refund' AND evidence_reference_digest=%s", \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $v6SeedRefund)));
dzn_checkout_e2e_assert($v6SeedRow !== null && (string) $v6SeedRow->processing_state === 'accepted' && (int) $v6SeedRow->amount_minor === 500, 'The exposure-read failure fixture must persist prior accepted refund exposure');
$v6EvidenceBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind IN ('refund','chargeback')", $obligationDId));
$v6ReservationsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_manual_refund_reservations WHERE obligation_id=%d", $obligationDId));
$v6FailFilter = static function (string $query) use ($p, $obligationDId): string {
    if (stripos(ltrim($query), 'SELECT') === 0
        && str_contains($query, "FROM {$p}commercial_payment_evidence")
        && str_contains($query, 'SUM(amount_minor)')
        && preg_match('/obligation_id=' . $obligationDId . '(?:\b|$)/', $query) === 1) {
        return str_replace('SUM(amount_minor)', 'SUM(no_such_exposure_column)', $query);
    }
    return $query;
};
$v6Refund = 're_' . bin2hex(random_bytes(12));
$v6RefundBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 4, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $v6Refund, 'object' => 'refund', 'amount' => 1000, 'currency' => strtolower((string) $offerD['currency']),
        'status' => 'succeeded', 'created' => time() - 5, 'charge' => $legacyChargeD,
    )),
));
$v6BalanceFailure = null;
$v6ManualFailure = null;
$v6IntakeFailure = null;
$v6Suppressed = $wpdb->suppress_errors(true);
add_filter('query', $v6FailFilter, 10, 1);
try {
    try { (new ManualRefundService())->refundBalance($obligationDId); } catch (\RuntimeException $error) { $v6BalanceFailure = $error->getMessage(); }
    try {
        (new ManualRefundService())->record(array(
            'offer_uid' => (string) $offerD['offer_uid'], 'obligation_sequence' => 1, 'amount' => '1.00',
            'evidence_reference' => 'FIN004-EXPOSURE-FAILURE', 'refunded_on' => gmdate('Y-m-d'),
        ), dzn_checkout_e2e_key('fin004-exposure-failure'));
    } catch (\RuntimeException $error) { $v6ManualFailure = $error->getMessage(); }
    try { $intake->receive('stripe', $selector, $v6RefundBody, $headersFor($v6RefundBody)); }
    catch (\RuntimeException $error) { $v6IntakeFailure = $error->getMessage(); }
} finally {
    remove_filter('query', $v6FailFilter, 10);
    $wpdb->suppress_errors($v6Suppressed);
}
dzn_checkout_e2e_assert($v6BalanceFailure === 'financial_exposure_read_failed', 'A failed refund/chargeback exposure aggregate read must fail closed in refundBalance');
dzn_checkout_e2e_assert($v6ManualFailure === 'financial_exposure_read_failed', 'A manual refund with failed exposure aggregate read must fail closed');
dzn_checkout_e2e_assert($v6IntakeFailure === 'financial_exposure_read_failed', 'A verified refund intake with failed exposure aggregate read must fail closed');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind IN ('refund','chargeback')", $obligationDId)) === $v6EvidenceBefore,
    'A failed exposure aggregate read must not accept or insert the refund evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_manual_refund_reservations WHERE obligation_id=%d", $obligationDId)) === $v6ReservationsBefore,
    'A failed exposure aggregate read must not reserve manual refund balance');
// Once the read failure clears, the verified refund redelivery converges exactly once.
$intake->receive('stripe', $selector, $v6RefundBody, $headersFor($v6RefundBody));
$v6Accepted = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='refund' AND evidence_reference_digest=%s", \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $v6Refund)));
dzn_checkout_e2e_assert($v6Accepted !== null && (string) $v6Accepted->processing_state === 'accepted' && (int) $v6Accepted->amount_minor === 1000,
    'After an exposure-read failure clears, redelivery must recover exactly one accepted refund');
$v7ReservationsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_manual_refund_reservations WHERE obligation_id=%d", $obligationDId));
$v7EvidenceBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind IN ('refund','chargeback')", $obligationDId));
$v7FailFilter = static function (string $query) use ($p, $obligationDId): string {
    if (stripos(ltrim($query), 'SELECT') === 0
        && str_contains($query, "FROM {$p}finance_manual_refund_reservations")
        && str_contains($query, 'SUM(amount_minor)')
        && preg_match('/obligation_id=' . $obligationDId . '(?:\b|$)/', $query) === 1) {
        return str_replace('SUM(amount_minor)', 'SUM(no_such_reservation_column)', $query);
    }
    return $query;
};
$v7Failure = null;
$v7Suppressed = $wpdb->suppress_errors(true);
add_filter('query', $v7FailFilter, 10, 1);
try {
    try {
        (new ManualRefundService())->record(array(
            'offer_uid' => (string) $offerD['offer_uid'], 'obligation_sequence' => 1, 'amount' => '1.00',
            'evidence_reference' => 'FIN004-RESERVED-FAILURE', 'refunded_on' => gmdate('Y-m-d'),
        ), dzn_checkout_e2e_key('fin004-reserved-failure'));
    } catch (\RuntimeException $error) { $v7Failure = $error->getMessage(); }
} finally {
    remove_filter('query', $v7FailFilter, 10);
    $wpdb->suppress_errors($v7Suppressed);
}
dzn_checkout_e2e_assert($v7Failure === 'financial_exposure_read_failed', 'A failed reservation-balance read must fail closed in manual refunds');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_manual_refund_reservations WHERE obligation_id=%d", $obligationDId)) === $v7ReservationsBefore
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE obligation_id=%d AND evidence_kind IN ('refund','chargeback')", $obligationDId)) === $v7EvidenceBefore,
    'A failed reservation-balance read must not reserve balance or record refund evidence');

// W. A second connection detaches the reversal's provider mapping after reversal attribution
//    but before its write boundary; the write must fail closed without releasing exposure.
$wBase = time() - 1500;
$wDispute = 'dp_' . bin2hex(random_bytes(12));
$wDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $wDispute);
$wIntentD = 'pi_' . bin2hex(random_bytes(12));
$wChargeD = 'ch_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
$wLink = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationDId,
    'object_reference' => $wIntentD, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-race-reversal-link-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-race-reversal-link'));
dzn_checkout_e2e_assert((string) ($wLink['state'] ?? '') === 'linked', 'The reversal-race mapping must link');
$wLossBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $wBase - 50, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $wDispute, 'object' => 'dispute', 'amount' => 2400, 'currency' => strtolower((string) $offerD['currency']),
        'status' => 'lost', 'created' => $wBase - 100, 'charge' => $wChargeD, 'payment_intent' => $wIntentD,
        'metadata' => array('obligation_reference' => (string) $offerD['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$intake->receive('stripe', $selector, $wLossBody, $headersFor($wLossBody));
$wEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $wDigest));
dzn_checkout_e2e_assert($wEvidence !== null && (string) $wEvidence->processing_state === 'accepted', 'The reversal-race loss must first be accepted');
$wBalanceBefore = (new ManualRefundService())->refundBalance($obligationDId);
$wDir = rtrim(sys_get_temp_dir(), '/') . '/dzn-stripe-reversal-race-' . bin2hex(random_bytes(6));
dzn_checkout_e2e_assert(mkdir($wDir, 0700, true), 'The reversal-race fixture directory must be creatable');
$wDone = $wDir . '/done';
$wError = $wDir . '/error';
$wEnv = getenv();
if (!is_array($wEnv)) $wEnv = array();
$wEnv = array_merge($wEnv, array(
    'DZN_STRIPE_MAPPING_DETACH' => 'authority', 'DZN_WP_ROOT' => ABSPATH,
    'DZN_CHILD_OBJECT_ID' => (string) $wLink['provider_object_id'],
    'DZN_CHILD_KEY' => 'stripe-e2e-reversal-detach-' . bin2hex(random_bytes(6)),
    'DZN_CHILD_DONE' => $wDone, 'DZN_CHILD_ERROR' => $wError,
));
$wProcess = null;
$wPipes = array();
$wHook = static function (int $eventId, ?int $obligationId) use (&$wProcess, &$wPipes, $wEnv, $wDone, $obligationDId): void {
    if ($wProcess !== null || $obligationId !== $obligationDId) return;
    $wProcess = proc_open(array(PHP_BINARY, __DIR__ . '/stripe-checkout-mapping-detach-helper.php'), array(
        1 => array('pipe', 'w'), 2 => array('pipe', 'w'),
    ), $wPipes, null, $wEnv);
    if (!is_resource($wProcess)) throw new RuntimeException('The reversal-race detach helper process must start');
    $deadline = microtime(true) + 20.0;
    while (!is_file($wDone) && microtime(true) < $deadline) usleep(20000);
    if (!is_file($wDone)) throw new RuntimeException('The reversal-race detach helper must commit detachment before the write boundary');
};
add_action('dzn_phase_2a2t_after_reversal_attribution_before_write', $wHook, 10, 2);
$wReversalBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $wBase - 10, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $wDispute, 'object' => 'dispute', 'amount' => 2400, 'currency' => strtolower((string) $offerD['currency']),
        'status' => 'won', 'created' => $wBase - 100, 'charge' => $wChargeD, 'payment_intent' => $wIntentD,
    )),
));
$wCaught = '';
$wResult = null;
try {
    $wResult = $intake->receive('stripe', $selector, $wReversalBody, $headersFor($wReversalBody));
} catch (\Throwable $error) {
    $wCaught = $error->getMessage();
}
remove_action('dzn_phase_2a2t_after_reversal_attribution_before_write', $wHook, 10);
$wExit = -1;
$wStderr = '';
if (is_resource($wProcess)) {
    stream_get_contents($wPipes[1]);
    $wStderr = trim((string) stream_get_contents($wPipes[2]));
    fclose($wPipes[1]);
    fclose($wPipes[2]);
    $wExit = proc_close($wProcess);
}
$wChildError = is_file($wError) ? trim((string) file_get_contents($wError)) : '';
@unlink($wDone); @unlink($wError); @rmdir($wDir);
dzn_checkout_e2e_assert($wCaught === '' && $wExit === 0 && $wChildError === '', 'The reversal-race detach helper must commit cleanly: ' . $wCaught . ' ' . $wChildError . ' ' . $wStderr);
dzn_checkout_e2e_assert(($wResult['verification_state'] ?? null) === 'verified', 'The raced reversal delivery must be acknowledged');
$wEventId = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$wDecision = $latestDecisionForEvent($wEventId);
dzn_checkout_e2e_assert($wDecision !== null && (string) $wDecision->decision_state === 'conflicted' && (string) $wDecision->reason_code === 'conflicting_provider_evidence', 'A reversal whose mapping detached before its write boundary must record a terminal conflict');
$wEvidenceAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $wEvidence->id));
dzn_checkout_e2e_assert($wEvidenceAfter !== null && (string) $wEvidenceAfter->processing_state === 'accepted', 'The raced reversal must not clear the accepted loss');
$wBalanceAfter = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $wBalanceAfter['chargeback_minor'] === (int) $wBalanceBefore['chargeback_minor'] && (int) $wBalanceAfter['remaining_minor'] === (int) $wBalanceBefore['remaining_minor'], 'The raced reversal must leave the accepted exposure unchanged');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open' AND INSTR(safe_detail,%s)>0", $obligationDId, '"provider_reference_digest":"' . $wDigest . '"')) >= 1, 'The raced reversal must leave a visible attribution conflict');
dzn_checkout_e2e_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}payment_provider_objects WHERE id=%d", (int) $wLink['provider_object_id'])) === 'detached', 'The second connection must have committed the reversal mapping detach');

// X. Interrupted attribution-conflict decisions recover through maintenance with and without
//    an existing evidence row.
$xBase = time() - 1800;
$x1Dispute = 'dp_' . bin2hex(random_bytes(12));
$x1Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $x1Dispute);
$x1Before = (new ManualRefundService())->refundBalance($obligationDId);
$shouldThrowDecision = true;
add_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10, 2);
$x1ReversalBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $xBase - 10, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $x1Dispute, 'object' => 'dispute', 'amount' => 1100, 'currency' => strtolower((string) $offerD['currency']),
        'status' => 'won', 'created' => $xBase - 20, 'charge' => $chargeK,
        'metadata' => array('obligation_reference' => (string) $offerD['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$x1Caught = '';
try { $intake->receive('stripe', $selector, $x1ReversalBody, $headersFor($x1ReversalBody)); } catch (\Throwable $error) { $x1Caught = $error->getMessage(); }
remove_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10);
dzn_checkout_e2e_assert($x1Caught === 'simulated_decision_append_loss', 'The before-loss attribution-conflict append must stop at the simulated boundary');
$x1Event = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $x1Event)) === 0, 'The interrupted before-loss conflict event must have no decision yet');
$x1Command = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_commands WHERE command_key_digest=%s AND operation='apply_chargeback_reversal'", \Delnavazan\Platform\Core\Application\CommercialIdempotency::key('dzn_phase_2a2t_chargeback_reversal:' . $x1Event)));
dzn_checkout_e2e_assert($x1Command !== null && (string) $x1Command->result_state === 'conflicted' && $x1Command->result_id === null, 'The before-loss attribution conflict must persist a recoverable conflicted reversal command');
DeferredFinancialReconciliationHook::runMaintenance();
$x1Decision = $latestDecisionForEvent($x1Event);
dzn_checkout_e2e_assert($x1Decision !== null && (string) $x1Decision->decision_state === 'conflicted' && (string) $x1Decision->reason_code === 'conflicting_provider_evidence', 'Maintenance must recover the before-loss attribution-conflict decision from its command');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $x1Event)) === 1, 'The recovered before-loss conflict must have exactly one terminal decision');
DeferredFinancialReconciliationHook::runMaintenance();
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $x1Event)) === 1, 'A completed before-loss conflict must not recover a duplicate decision');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $x1Digest)) === 0, 'A before-loss attribution-conflict reversal must not create loss evidence');
$x1After = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $x1After['remaining_minor'] === (int) $x1Before['remaining_minor'], 'The before-loss attribution conflict must not change exposure');
$x2Dispute = 'dp_' . bin2hex(random_bytes(12));
$x2Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $x2Dispute);
$sendDclosed($x2Dispute, 'lost', 1100, $xBase - 100, $xBase - 80);
$x2Evidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $x2Digest));
dzn_checkout_e2e_assert($x2Evidence !== null && (string) $x2Evidence->processing_state === 'accepted', 'The after-loss attribution-conflict fixture loss must be accepted');
$x2Before = (new ManualRefundService())->refundBalance($obligationDId);
$shouldThrowDecision = true;
add_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10, 2);
$x2ReversalBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $xBase - 60, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $x2Dispute, 'object' => 'dispute', 'amount' => 1100, 'currency' => strtolower((string) $offerD['currency']),
        'status' => 'won', 'created' => $xBase - 100, 'charge' => $chargeK,
        'metadata' => array('obligation_reference' => (string) $offerD['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$x2Caught = '';
try { $intake->receive('stripe', $selector, $x2ReversalBody, $headersFor($x2ReversalBody)); } catch (\Throwable $error) { $x2Caught = $error->getMessage(); }
remove_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10);
dzn_checkout_e2e_assert($x2Caught === 'simulated_decision_append_loss', 'The after-loss attribution-conflict append must stop at the simulated boundary');
$x2Event = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $x2Event)) === 0, 'The interrupted after-loss conflict event must have no decision yet');
$x2Command = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_commands WHERE command_key_digest=%s AND operation='apply_chargeback_reversal'", \Delnavazan\Platform\Core\Application\CommercialIdempotency::key('dzn_phase_2a2t_chargeback_reversal:' . $x2Event)));
dzn_checkout_e2e_assert($x2Command !== null && (string) $x2Command->result_state === 'conflicted' && (int) $x2Command->result_id === (int) $x2Evidence->id, 'The after-loss attribution conflict must persist its evidence-linked conflicted command');
DeferredFinancialReconciliationHook::runMaintenance();
$x2Decision = $latestDecisionForEvent($x2Event);
dzn_checkout_e2e_assert($x2Decision !== null && (string) $x2Decision->decision_state === 'conflicted' && (string) $x2Decision->reason_code === 'conflicting_provider_evidence' && (int) $x2Decision->commercial_evidence_id === (int) $x2Evidence->id, 'Maintenance must recover the after-loss attribution-conflict decision and evidence link');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $x2Event)) === 1, 'The recovered after-loss conflict must have exactly one terminal decision');
$x2EvidenceAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $x2Evidence->id));
dzn_checkout_e2e_assert($x2EvidenceAfter !== null && (string) $x2EvidenceAfter->processing_state === 'accepted', 'The after-loss conflict must keep the accepted loss unchanged');
$x2After = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $x2After['remaining_minor'] === (int) $x2Before['remaining_minor'], 'The after-loss attribution conflict must not change exposure');

// Y. Restoration must read loss proof independently of newer reversal-observation rows and must
//    revalidate the loss's saved mapping proof before posting exposure.
$yBase = time() - 2100;
$yLossMappingBody = static function (string $dispute, string $chargeRef, string $intentRef, string $status, int $amount, int $objCreated, int $eventCreated) use ($intake, $selector, $headersFor, $offerD, $accountReference): array {
    $body = (string) wp_json_encode(array(
        'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $eventCreated, 'livemode' => false,
        'data' => array('object' => array(
            'id' => $dispute, 'object' => 'dispute', 'amount' => $amount, 'currency' => strtolower((string) $offerD['currency']),
            'status' => $status, 'created' => $objCreated, 'charge' => $chargeRef, 'payment_intent' => $intentRef,
            'metadata' => array('provider_account_reference' => $accountReference),
        )),
    ));
    return $intake->receive('stripe', $selector, $body, $headersFor($body));
};
$yIntentD = 'pi_' . bin2hex(random_bytes(12));
$yChargeD = 'ch_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
$yLink = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationDId,
    'object_reference' => $yIntentD, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-restore-loss-map-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-restore-loss-map'));
$yDispute = 'dp_' . bin2hex(random_bytes(12));
$yDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $yDispute);
$sendDclosed($yDispute, 'won', 1500, $yBase - 300, $yBase - 180);
$yLossMappingBody($yDispute, $yChargeD, $yIntentD, 'lost', 1500, $yBase - 300, $yBase - 200);
$ySuppressed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $yDigest));
dzn_checkout_e2e_assert($ySuppressed !== null && (string) $ySuppressed->processing_state === 'rejected' && (string) $ySuppressed->reason_code === 'chargeback_reversed', 'Y1 mapping-derived loss must be suppressed by the matching reversal');
$yBefore = (new ManualRefundService())->refundBalance($obligationDId);
wp_set_current_user(1);
$yDetach = (new PaymentProviderObjectService())->detach((int) $yLink['provider_object_id'], dzn_checkout_e2e_evidence('fin002-restore-loss-detach'), dzn_checkout_e2e_key('fin002-restore-loss-detach'));
dzn_checkout_e2e_assert((string) ($yDetach['state'] ?? '') === 'detached', 'The suppressed loss mapping must detach before contradiction');
$sendDclosed($yDispute, 'won', 3000, $yBase - 300, $yBase - 160);
$yEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $ySuppressed->id));
dzn_checkout_e2e_assert($yEvidence !== null && (string) $yEvidence->processing_state === 'rejected' && (string) $yEvidence->reason_code === 'chargeback_reversed', 'Restoration must not post a suppressed loss whose saved mapping proof detached');
$yAfter = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $yAfter['chargeback_minor'] === (int) $yBefore['chargeback_minor'] && (int) $yAfter['remaining_minor'] === (int) $yBefore['remaining_minor'], 'A detached loss mapping must leave the suppressed exposure uncounted');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $ySuppressed->id)) === 0, 'A suppressed loss blocked by its detached mapping must not open a review case');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $obligationDId)) >= 1, 'The blocked restoration must remain visibly in conflict review');
$y2IntentD = 'pi_' . bin2hex(random_bytes(12));
$y2ChargeD = 'ch_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
$y2Link = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationDId,
    'object_reference' => $y2IntentD, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-restore-loss-contradict-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-restore-loss-contradict'));
$y2Dispute = 'dp_' . bin2hex(random_bytes(12));
$y2Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $y2Dispute);
$sendDclosed($y2Dispute, 'won', 1600, $yBase - 400, $yBase - 370);
$yLossMappingBody($y2Dispute, $y2ChargeD, $y2IntentD, 'lost', 1600, $yBase - 400, $yBase - 390);
$y2Suppressed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $y2Digest));
dzn_checkout_e2e_assert($y2Suppressed !== null && (string) $y2Suppressed->processing_state === 'rejected' && (string) $y2Suppressed->reason_code === 'chargeback_reversed', 'Y2 mapping-derived loss must be suppressed by the matching reversal');
$y2Before = (new ManualRefundService())->refundBalance($obligationDId);
wp_set_current_user(1);
$y2Contradict = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'payment_method', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationBId,
    'object_reference' => $y2ChargeD, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-restore-loss-contradict-charge-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-restore-loss-contradict-charge'));
dzn_checkout_e2e_assert((string) ($y2Contradict['state'] ?? '') === 'linked', 'The contradictory mapping for the suppressed loss object must commit');
$sendDclosed($y2Dispute, 'won', 3000, $yBase - 400, $yBase - 350);
$y2Evidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $y2Suppressed->id));
dzn_checkout_e2e_assert($y2Evidence !== null && (string) $y2Evidence->processing_state === 'rejected' && (string) $y2Evidence->reason_code === 'chargeback_reversed', 'Restoration must not post a suppressed loss whose object now has a contradictory mapping');
$y2After = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $y2After['chargeback_minor'] === (int) $y2Before['chargeback_minor'] && (int) $y2After['remaining_minor'] === (int) $y2Before['remaining_minor'], 'A contradicted loss mapping must leave the suppressed exposure uncounted');
wp_set_current_user(1);
(new PaymentProviderObjectService())->detach((int) $y2Link['provider_object_id'], dzn_checkout_e2e_evidence('fin002-y2-detach-intent'), dzn_checkout_e2e_key('fin002-y2-detach-intent'));
(new PaymentProviderObjectService())->detach((int) $y2Contradict['provider_object_id'], dzn_checkout_e2e_evidence('fin002-y2-detach-charge'), dzn_checkout_e2e_key('fin002-y2-detach-charge'));

// Z. A reversal against an existing unmatched loss must persist its conflict command/decision
//    without throwing and without guessing an obligation.
$zBase = time() - 2300;
$zDispute = 'dp_' . bin2hex(random_bytes(12));
$zCharge = 'ch_' . bin2hex(random_bytes(12));
$zDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $zDispute);
$zLossBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $zBase - 80, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $zDispute, 'object' => 'dispute', 'amount' => 1300, 'currency' => strtolower((string) $offerD['currency']),
        'status' => 'lost', 'created' => $zBase - 100, 'charge' => $zCharge,
    )),
));
$intake->receive('stripe', $selector, $zLossBody, $headersFor($zLossBody));
$zUnmatched = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $zDigest));
dzn_checkout_e2e_assert($zUnmatched !== null && (string) $zUnmatched->processing_state === 'unmatched' && $zUnmatched->obligation_id === null, 'The Z loss must be retained unmatched with no obligation');
$zBefore = (new ManualRefundService())->refundBalance($obligationDId);
$zReversalBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $zBase - 10, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $zDispute, 'object' => 'dispute', 'amount' => 1300, 'currency' => strtolower((string) $offerD['currency']),
        'status' => 'won', 'created' => $zBase - 100, 'charge' => $zCharge,
    )),
));
$zResult = $intake->receive('stripe', $selector, $zReversalBody, $headersFor($zReversalBody));
dzn_checkout_e2e_assert(($zResult['verification_state'] ?? null) === 'verified', 'A reversal against unmatched evidence must be acknowledged without throwing');
$zEvent = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$zDecision = $latestDecisionForEvent($zEvent);
dzn_checkout_e2e_assert($zDecision !== null && (string) $zDecision->decision_state === 'conflicted' && (string) $zDecision->reason_code === 'conflicting_provider_evidence', 'A reversal against unmatched evidence must record a terminal conflict');
$zCommand = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_commands WHERE command_key_digest=%s AND operation='apply_chargeback_reversal'", \Delnavazan\Platform\Core\Application\CommercialIdempotency::key('dzn_phase_2a2t_chargeback_reversal:' . $zEvent)));
dzn_checkout_e2e_assert($zCommand !== null && (string) $zCommand->result_state === 'conflicted' && (int) $zCommand->result_id === (int) $zUnmatched->id, 'The unmatched reversal conflict must persist its command and evidence id');
$zEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $zUnmatched->id));
dzn_checkout_e2e_assert($zEvidence !== null && (string) $zEvidence->processing_state === 'unmatched' && $zEvidence->obligation_id === null, 'An unmatched loss must remain durable and unposted after a reversal');
$zAfter = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $zAfter['chargeback_minor'] === (int) $zBefore['chargeback_minor'] && (int) $zAfter['remaining_minor'] === (int) $zBefore['remaining_minor'], 'An unmatched reversal conflict must not guess an obligation or consume exposure');

// AA. A restoration review failure is durably retried by maintenance without losing exposure.
$aaBase = time() - 2500;
$aaDispute = 'dp_' . bin2hex(random_bytes(12));
$aaDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $aaDispute);
$sendDclosed($aaDispute, 'won', 1200, $aaBase - 200, $aaBase - 130);
$sendDclosed($aaDispute, 'lost', 1200, $aaBase - 200, $aaBase - 150);
$aaSuppressed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $aaDigest));
dzn_checkout_e2e_assert($aaSuppressed !== null && (string) $aaSuppressed->processing_state === 'rejected' && (string) $aaSuppressed->reason_code === 'chargeback_reversed', 'The AA loss must be suppressed before restoration');
$aaBefore = (new ManualRefundService())->refundBalance($obligationDId);
$aaFail = true;
$aaReviewHook = static function (string $eventType, int $reviewId) use (&$aaFail): void {
    if ($aaFail && $eventType === 'route_for_review') {
        $aaFail = false;
        throw new RuntimeException('simulated_restored_review_failure');
    }
};
add_action('dzn_phase_2a2r2_after_refund_review_event_insert', $aaReviewHook, 10, 2);
$sendDclosed($aaDispute, 'won', 3000, $aaBase - 200, $aaBase - 100);
remove_action('dzn_phase_2a2r2_after_refund_review_event_insert', $aaReviewHook, 10);
$aaEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $aaSuppressed->id));
dzn_checkout_e2e_assert($aaEvidence !== null && (string) $aaEvidence->processing_state === 'accepted' && (int) $aaEvidence->amount_minor === 1200, 'Restoration must count the loss even when review creation fails');
$aaAfter = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $aaAfter['chargeback_minor'] === (int) $aaBefore['chargeback_minor'] + 1200 && (int) $aaAfter['remaining_minor'] === (int) $aaBefore['remaining_minor'] - 1200, 'Failed review creation must not lose the restored 1,200 exposure');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $aaEvidence->id)) === 0, 'The injected review failure must leave no review case yet');
$aaPending = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE evidence_id=%d AND reason_code='financial_reconciliation_pending' AND state='open' ORDER BY id DESC LIMIT 1", (int) $aaEvidence->id));
dzn_checkout_e2e_assert($aaPending !== null && str_contains((string) $aaPending->safe_detail, '"restored_chargeback_review":true'), 'A failed restoration review must persist a retryable pending marker');
DeferredFinancialReconciliationHook::runMaintenance();
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $aaEvidence->id)) === 1, 'Maintenance must retry and create the restored routed review case');
$aaResolved = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE id=%d", (int) $aaPending->id));
dzn_checkout_e2e_assert($aaResolved !== null && (string) $aaResolved->state === 'resolved', 'Successful review retry must resolve the pending marker');

// AB. Redelivery after mapping correction replays the committed attribution conflict instead of
//     recalculating attribution and throwing an idempotency conflict.
$abBase = time() - 2700;
$abIntentB = 'pi_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
$abLinkB = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationIId,
    'object_reference' => $abIntentB, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-conflict-redelivery-b-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-conflict-redelivery-b'));
$abDispute = 'dp_' . bin2hex(random_bytes(12));
$abDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $abDispute);
$abReversalBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $abBase - 10, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $abDispute, 'object' => 'dispute', 'amount' => 1400, 'currency' => strtolower((string) $offerD['currency']),
        'status' => 'won', 'created' => $abBase - 20, 'charge' => $legacyChargeD, 'payment_intent' => $abIntentB,
        'metadata' => array('obligation_reference' => (string) $offerD['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$shouldThrowDecision = true;
add_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10, 2);
$abCaught = '';
try { $intake->receive('stripe', $selector, $abReversalBody, $headersFor($abReversalBody)); } catch (\Throwable $error) { $abCaught = $error->getMessage(); }
remove_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10);
dzn_checkout_e2e_assert($abCaught === 'simulated_decision_append_loss', 'The attribution-conflict append must stop at the simulated boundary before redelivery');
$abEvent = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $abEvent)) === 0, 'The interrupted attribution-conflict event must have no decision before redelivery');
$abBefore = (new ManualRefundService())->refundBalance($obligationDId);
wp_set_current_user(1);
$abDetach = (new PaymentProviderObjectService())->detach((int) $abLinkB['provider_object_id'], dzn_checkout_e2e_evidence('fin002-conflict-redelivery-detach'), dzn_checkout_e2e_key('fin002-conflict-redelivery-detach'));
dzn_checkout_e2e_assert((string) ($abDetach['state'] ?? '') === 'detached', 'The conflicting mapping must be corrected by detaching it before redelivery');
$abRedeliver = $intake->receive('stripe', $selector, $abReversalBody, $headersFor($abReversalBody));
dzn_checkout_e2e_assert(($abRedeliver['verification_state'] ?? null) === 'verified', 'Redelivery after mapping correction must be acknowledged without an idempotency conflict');
$abDecision = $latestDecisionForEvent($abEvent);
dzn_checkout_e2e_assert($abDecision !== null && (string) $abDecision->decision_state === 'conflicted' && (string) $abDecision->reason_code === 'conflicting_provider_evidence', 'Redelivery must replay the committed terminal attribution conflict');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $abEvent)) === 1, 'Redelivery must leave exactly one terminal conflict decision');
$abCommand = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_commands WHERE command_key_digest=%s AND operation='apply_chargeback_reversal'", \Delnavazan\Platform\Core\Application\CommercialIdempotency::key('dzn_phase_2a2t_chargeback_reversal:' . $abEvent)));
dzn_checkout_e2e_assert($abCommand !== null && (string) $abCommand->result_state === 'conflicted', 'Redelivery must retain the committed conflict outcome without recalculating attribution');
$abAfter = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $abAfter['remaining_minor'] === (int) $abBefore['remaining_minor'], 'The replayed attribution conflict must not alter exposure');
// AB2. Same replay transition after an accepted loss exists.
$ab2IntentB = 'pi_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
$ab2LinkB = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'obligation', 'canonical_id' => $obligationIId,
    'object_reference' => $ab2IntentB, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-conflict-redelivery2-b-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-conflict-redelivery2-b'));
$ab2Dispute = 'dp_' . bin2hex(random_bytes(12));
$ab2Digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $ab2Dispute);
$sendDclosed($ab2Dispute, 'lost', 1450, $abBase - 200, $abBase - 180);
$ab2Evidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $ab2Digest));
dzn_checkout_e2e_assert($ab2Evidence !== null && (string) $ab2Evidence->processing_state === 'accepted', 'The AB2 loss must be accepted before the conflict reversal');
$ab2ReversalBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $abBase - 150, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $ab2Dispute, 'object' => 'dispute', 'amount' => 1450, 'currency' => strtolower((string) $offerD['currency']),
        'status' => 'won', 'created' => $abBase - 200, 'charge' => $legacyChargeD, 'payment_intent' => $ab2IntentB,
        'metadata' => array('obligation_reference' => (string) $offerD['offer_uid'] . ':1', 'provider_account_reference' => $accountReference),
    )),
));
$shouldThrowDecision = true;
add_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10, 2);
$ab2Caught = '';
try { $intake->receive('stripe', $selector, $ab2ReversalBody, $headersFor($ab2ReversalBody)); } catch (\Throwable $error) { $ab2Caught = $error->getMessage(); }
remove_action('dzn_phase_2a2t_before_provider_event_decision_append', $decisionLossHook, 10);
dzn_checkout_e2e_assert($ab2Caught === 'simulated_decision_append_loss', 'The after-loss attribution-conflict append must stop at the simulated boundary');
$ab2Event = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $ab2Event)) === 0, 'The interrupted after-loss conflict event must have no decision before redelivery');
$ab2Before = (new ManualRefundService())->refundBalance($obligationDId);
wp_set_current_user(1);
$ab2Detach = (new PaymentProviderObjectService())->detach((int) $ab2LinkB['provider_object_id'], dzn_checkout_e2e_evidence('fin002-conflict-redelivery2-detach'), dzn_checkout_e2e_key('fin002-conflict-redelivery2-detach'));
dzn_checkout_e2e_assert((string) ($ab2Detach['state'] ?? '') === 'detached', 'The AB2 conflicting mapping must be corrected by detaching it before redelivery');
$ab2Redeliver = $intake->receive('stripe', $selector, $ab2ReversalBody, $headersFor($ab2ReversalBody));
dzn_checkout_e2e_assert(($ab2Redeliver['verification_state'] ?? null) === 'verified', 'After-loss redelivery after mapping correction must be acknowledged');
$ab2Decision = $latestDecisionForEvent($ab2Event);
dzn_checkout_e2e_assert($ab2Decision !== null && (string) $ab2Decision->decision_state === 'conflicted' && (int) $ab2Decision->commercial_evidence_id === (int) $ab2Evidence->id, 'After-loss redelivery must replay the committed conflict decision linked to the loss');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $ab2Event)) === 1, 'After-loss redelivery must leave exactly one terminal conflict decision');
$ab2EvidenceAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $ab2Evidence->id));
dzn_checkout_e2e_assert($ab2EvidenceAfter !== null && (string) $ab2EvidenceAfter->processing_state === 'accepted', 'After-loss redelivery conflict replay must not clear the accepted loss');
$ab2After = (new ManualRefundService())->refundBalance($obligationDId);
dzn_checkout_e2e_assert((int) $ab2After['remaining_minor'] === (int) $ab2Before['remaining_minor'], 'After-loss redelivery conflict replay must leave exposure unchanged');

// AC. Loss proof remains retrievable after 120 newer matching reversal observations and restores
//     on a contradiction; the bounded reversal-history read is still complete.
$finDisputeEnvelope = static function (string $dispute, string $chargeRef, ?string $intentRef, string $status, int $amount, string $currency, int $objCreated, int $eventCreated, ?array $metadata = null): string {
    $object = array(
        'id' => $dispute, 'object' => 'dispute', 'amount' => $amount, 'currency' => strtolower($currency),
        'status' => $status, 'created' => $objCreated, 'charge' => $chargeRef,
    );
    if ($intentRef !== null) $object['payment_intent'] = $intentRef;
    if ($metadata !== null) $object['metadata'] = $metadata;
    return (string) wp_json_encode(array(
        'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $eventCreated,
        'livemode' => false, 'data' => array('object' => $object),
    ));
};
$acOffer = $offerC;
$acObligationId = $obligationCId;
$acCharge = 'ch_' . bin2hex(random_bytes(12));
$acIntent = 'pi_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
$acLink = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'charge', 'canonical_kind' => 'obligation', 'canonical_id' => $acObligationId,
    'object_reference' => $acCharge, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-history-proof-link-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-history-proof-link'));
dzn_checkout_e2e_assert((string) ($acLink['state'] ?? '') === 'linked', 'AC loss mapping must link');
$acDispute = 'dp_' . bin2hex(random_bytes(12));
$acDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $acDispute);
$acBase = time() - 2900;
$acMetadata = array('obligation_reference' => (string) $acOffer['offer_uid'] . ':1', 'provider_account_reference' => $accountReference);
$acReversalBody = $finDisputeEnvelope($acDispute, $acCharge, $acIntent, 'won', 1500, (string) $acOffer['currency'], $acBase - 100, $acBase - 70, $acMetadata);
$acReversalAck = $intake->receive('stripe', $selector, $acReversalBody, $headersFor($acReversalBody));
dzn_checkout_e2e_assert(($acReversalAck['verification_state'] ?? null) === 'verified', 'AC matching reversal must be acknowledged');
$acLossBody = $finDisputeEnvelope($acDispute, $acCharge, $acIntent, 'lost', 1500, (string) $acOffer['currency'], $acBase - 100, $acBase - 90, $acMetadata);
$acLossAck = $intake->receive('stripe', $selector, $acLossBody, $headersFor($acLossBody));
dzn_checkout_e2e_assert(($acLossAck['verification_state'] ?? null) === 'verified', 'AC older loss must be acknowledged');
$acSuppressed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $acDigest));
dzn_checkout_e2e_assert($acSuppressed !== null && (string) $acSuppressed->processing_state === 'rejected' && (string) $acSuppressed->reason_code === 'chargeback_reversed', 'AC loss must be suppressed by the matching newer reversal');
$acNow = gmdate('Y-m-d H:i:s');
for ($acIndex = 0; $acIndex < 120; $acIndex++) {
    $acDetail = wp_json_encode(array(
        'provider_reference_digest' => $acDigest, 'reversal_observation' => true,
        'amount_minor' => 1500, 'currency' => strtoupper((string) $acOffer['currency']),
        'provider_account_id' => $accountId, 'obligation_id' => $acObligationId,
        'transition_at' => gmdate('Y-m-d H:i:s', $acBase - 65),
    ));
    $acInserted = $wpdb->insert($p . 'commercial_exceptions', array(
        'uid' => Identifier::uid(), 'reference_code' => null, 'reason_code' => 'chargeback_reversed', 'severity' => 'warning', 'state' => 'open',
        'fingerprint' => hash('sha256', 'fin002-proof-observation-' . $acIndex . '-' . bin2hex(random_bytes(4))),
        'summary' => 'Synthetic proof-volume reversal observation', 'safe_detail' => $acDetail,
        'offer_id' => (int) $acOffer['offer_id'], 'obligation_id' => $acObligationId, 'evidence_id' => (int) $acSuppressed->id,
        'detected_at' => $acNow, 'last_seen_at' => $acNow, 'occurrence_count' => 1, 'created_at' => $acNow, 'created_by' => 1,
    ));
    dzn_checkout_e2e_assert($acInserted !== false, 'AC reversal observation fixture must persist');
}
$acBefore = (new ManualRefundService())->refundBalance($acObligationId);
$acContradictionBody = $finDisputeEnvelope($acDispute, $acCharge, $acIntent, 'won', 3000, (string) $acOffer['currency'], $acBase - 100, $acBase - 50, $acMetadata);
$acContradictionAck = $intake->receive('stripe', $selector, $acContradictionBody, $headersFor($acContradictionBody));
dzn_checkout_e2e_assert(($acContradictionAck['verification_state'] ?? null) === 'verified', 'AC contradiction must be acknowledged');
$acEvent = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$acDecision = $latestDecisionForEvent($acEvent);
dzn_checkout_e2e_assert($acDecision !== null && (string) $acDecision->decision_state === 'conflicted' && (string) $acDecision->reason_code === 'conflicting_provider_evidence', 'AC contradiction must record one terminal conflict');
$acEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $acSuppressed->id));
dzn_checkout_e2e_assert($acEvidence !== null && (string) $acEvidence->processing_state === 'accepted' && (int) $acEvidence->amount_minor === 1500, 'AC loss proof must remain readable after 120 newer reversal observations and restore the 1,500 loss');
$acAfter = (new ManualRefundService())->refundBalance($acObligationId);
dzn_checkout_e2e_assert((int) $acAfter['chargeback_minor'] === (int) $acBefore['chargeback_minor'] + 1500 && (int) $acAfter['remaining_minor'] === (int) $acBefore['remaining_minor'] - 1500, 'AC restored exposure must be exactly 1,500');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $acEvidence->id)) === 1, 'AC restored loss must open exactly one routed review case');
wp_set_current_user(1);
$acDetach = (new PaymentProviderObjectService())->detach((int) $acLink['provider_object_id'], dzn_checkout_e2e_evidence('fin002-history-proof-detach'), dzn_checkout_e2e_key('fin002-history-proof-detach'));
dzn_checkout_e2e_assert((string) ($acDetach['state'] ?? '') === 'detached', 'AC mapping cleanup must detach after proof');

// AD. An unmatched older loss, a matching newer reversal bound to the obligation, then the
//     obligation mapping must suppress the loss without counting exposure.
$adOffer = $offerK;
$adObligationId = $obligationKId;
$adCharge = 'ch_' . bin2hex(random_bytes(12));
$adIntent = 'pi_' . bin2hex(random_bytes(12));
$adDispute = 'dp_' . bin2hex(random_bytes(12));
$adDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $adDispute);
$adBase = time() - 3100;
$adAccountOnly = array('provider_account_reference' => $accountReference);
$adLossBody = $finDisputeEnvelope($adDispute, $adCharge, $adIntent, 'lost', 1500, (string) $adOffer['currency'], $adBase - 100, $adBase - 90, $adAccountOnly);
$adLossAck = $intake->receive('stripe', $selector, $adLossBody, $headersFor($adLossBody));
dzn_checkout_e2e_assert(($adLossAck['verification_state'] ?? null) === 'verified', 'AD unmatched loss must be acknowledged');
$adUnmatched = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $adDigest));
dzn_checkout_e2e_assert($adUnmatched !== null && (string) $adUnmatched->processing_state === 'unmatched' && $adUnmatched->obligation_id === null, 'AD initial loss must remain unmatched without an obligation id');
$adBefore = (new ManualRefundService())->refundBalance($adObligationId);
$adMetadata = array('obligation_reference' => (string) $adOffer['offer_uid'] . ':1', 'provider_account_reference' => $accountReference);
$adReversalBody = $finDisputeEnvelope($adDispute, $adCharge, $adIntent, 'won', 1500, (string) $adOffer['currency'], $adBase - 100, $adBase - 70, $adMetadata);
$adReversalAck = $intake->receive('stripe', $selector, $adReversalBody, $headersFor($adReversalBody));
dzn_checkout_e2e_assert(($adReversalAck['verification_state'] ?? null) === 'verified', 'AD matching newer reversal must be acknowledged');
$adReversalEvent = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$adReversalDecision = $latestDecisionForEvent($adReversalEvent);
dzn_checkout_e2e_assert($adReversalDecision !== null && (string) $adReversalDecision->decision_state === 'conflicted' && (string) $adReversalDecision->reason_code === 'conflicting_provider_evidence', 'AD reversal against an unattributed older loss must stay visibly conflicted until the mapping proves attribution');
$adStillUnmatched = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $adUnmatched->id));
dzn_checkout_e2e_assert($adStillUnmatched !== null && (string) $adStillUnmatched->processing_state === 'unmatched' && $adStillUnmatched->obligation_id === null, 'AD older loss must remain unmatched until the mapping proves the obligation');
$linkObject($adObligationId, 'intent', $adIntent, 'unmatched-later-reversal');
$adEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $adUnmatched->id));
dzn_checkout_e2e_assert($adEvidence !== null && (string) $adEvidence->processing_state === 'rejected' && (string) $adEvidence->reason_code === 'chargeback_reversed' && (int) $adEvidence->obligation_id === $adObligationId, 'AD reconciliation after the obligation mapping proves attribution must reject the older unmatched loss');
$adAfter = (new ManualRefundService())->refundBalance($adObligationId);
dzn_checkout_e2e_assert((int) $adAfter['chargeback_minor'] === (int) $adBefore['chargeback_minor'] && (int) $adAfter['remaining_minor'] === (int) $adBefore['remaining_minor'], 'AD older unmatched loss must never count against the mapped obligation');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d", (int) $adUnmatched->id)) === 0, 'AD suppressed unmatched loss must not open a review case');

// AE. A loss accepted directly from unmatched captures mapping provenance; after a valid reversal
//     and mapping detach, a contradictory reversal cannot restore against the stale obligation.
$aeOffer = $offerI;
$aeObligationId = $obligationIId;
$aeCharge = 'ch_' . bin2hex(random_bytes(12));
$aeIntent = 'pi_' . bin2hex(random_bytes(12));
$aeDispute = 'dp_' . bin2hex(random_bytes(12));
$aeDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $aeDispute);
$aeBase = time() - 3300;
$aeLossBody = $finDisputeEnvelope($aeDispute, $aeCharge, $aeIntent, 'lost', 1600, (string) $aeOffer['currency'], $aeBase - 100, $aeBase - 90, array('provider_account_reference' => $accountReference));
$aeLossAck = $intake->receive('stripe', $selector, $aeLossBody, $headersFor($aeLossBody));
dzn_checkout_e2e_assert(($aeLossAck['verification_state'] ?? null) === 'verified', 'AE unmatched loss must be acknowledged');
$aeUnmatched = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $aeDigest));
dzn_checkout_e2e_assert($aeUnmatched !== null && (string) $aeUnmatched->processing_state === 'unmatched', 'AE initial loss must be unmatched');
$aeBefore = (new ManualRefundService())->refundBalance($aeObligationId);
wp_set_current_user(1);
$aeLink = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'obligation', 'canonical_id' => $aeObligationId,
    'object_reference' => $aeIntent, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-unmatched-accepted-map-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-unmatched-accepted-map'));
dzn_checkout_e2e_assert((string) ($aeLink['state'] ?? '') === 'linked', 'AE mapping must link');
$aeAccepted = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $aeUnmatched->id));
dzn_checkout_e2e_assert($aeAccepted !== null && (string) $aeAccepted->processing_state === 'accepted' && (int) $aeAccepted->obligation_id === $aeObligationId, 'AE mapping must reconcile and accept the retained loss directly from unmatched');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $aeAccepted->id)) === 1, 'AE accepted reconciled loss must open one routed review case');
$aeAcceptedBalance = (new ManualRefundService())->refundBalance($aeObligationId);
dzn_checkout_e2e_assert((int) $aeAcceptedBalance['chargeback_minor'] === (int) $aeBefore['chargeback_minor'] + 1600 && (int) $aeAcceptedBalance['remaining_minor'] === (int) $aeBefore['remaining_minor'] - 1600, 'AE accepted reconciled loss must consume exactly 1,600');
$aeReversalBody = $finDisputeEnvelope($aeDispute, $aeCharge, $aeIntent, 'won', 1600, (string) $aeOffer['currency'], $aeBase - 100, $aeBase - 70, array('provider_account_reference' => $accountReference));
$aeReversalAck = $intake->receive('stripe', $selector, $aeReversalBody, $headersFor($aeReversalBody));
dzn_checkout_e2e_assert(($aeReversalAck['verification_state'] ?? null) === 'verified', 'AE matching reversal must be acknowledged');
$aeReversed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $aeUnmatched->id));
dzn_checkout_e2e_assert($aeReversed !== null && (string) $aeReversed->processing_state === 'reversed', 'AE matching newer reversal must reverse the accepted loss');
$aeReversedBalance = (new ManualRefundService())->refundBalance($aeObligationId);
dzn_checkout_e2e_assert((int) $aeReversedBalance['chargeback_minor'] === (int) $aeBefore['chargeback_minor'] && (int) $aeReversedBalance['remaining_minor'] === (int) $aeBefore['remaining_minor'], 'AE reversed loss must release exposure');
wp_set_current_user(1);
$aeDetach = (new PaymentProviderObjectService())->detach((int) $aeLink['provider_object_id'], dzn_checkout_e2e_evidence('fin002-unmatched-accepted-detach'), dzn_checkout_e2e_key('fin002-unmatched-accepted-detach'));
dzn_checkout_e2e_assert((string) ($aeDetach['state'] ?? '') === 'detached', 'AE sole loss mapping must detach before contradiction');
$aeContradictionBody = $finDisputeEnvelope($aeDispute, $aeCharge, $aeIntent, 'won', 3000, (string) $aeOffer['currency'], $aeBase - 100, $aeBase - 50, array('provider_account_reference' => $accountReference));
$aeContradictionAck = $intake->receive('stripe', $selector, $aeContradictionBody, $headersFor($aeContradictionBody));
dzn_checkout_e2e_assert(($aeContradictionAck['verification_state'] ?? null) === 'verified', 'AE contradictory reversal must be acknowledged');
$aeContradictionEvent = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
$aeContradictionDecision = $latestDecisionForEvent($aeContradictionEvent);
dzn_checkout_e2e_assert($aeContradictionDecision !== null && (string) $aeContradictionDecision->decision_state === 'conflicted' && (string) $aeContradictionDecision->reason_code === 'conflicting_provider_evidence', 'AE contradictory reversal must record a terminal conflict');
$aeEvidenceAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $aeUnmatched->id));
dzn_checkout_e2e_assert($aeEvidenceAfter !== null && (string) $aeEvidenceAfter->processing_state === 'reversed' && (string) $aeEvidenceAfter->reason_code === 'chargeback_reversed', 'AE restoration must be blocked after the sole saved mapping detached');
$aeAfter = (new ManualRefundService())->refundBalance($aeObligationId);
dzn_checkout_e2e_assert((int) $aeAfter['chargeback_minor'] === (int) $aeBefore['chargeback_minor'] && (int) $aeAfter['remaining_minor'] === (int) $aeBefore['remaining_minor'], 'AE blocked restoration must leave exposure uncounted');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $aeUnmatched->id)) === 1, 'AE blocked restoration must not create a duplicate review case');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='conflicting_payment_evidence' AND obligation_id=%d AND state='open'", $aeObligationId)) >= 1, 'AE blocked restoration must remain visibly in conflict review');

// AF. A stop immediately after restoration commit leaves the review obligation durably owed;
//     redelivery replays the committed terminal conflict and drains exactly one routed review.
$afOffer = $offerC;
$afObligationId = $obligationCId;
$afCharge = 'ch_' . bin2hex(random_bytes(12));
$afIntent = 'pi_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
$afLink = (new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'charge', 'canonical_kind' => 'obligation', 'canonical_id' => $afObligationId,
    'object_reference' => $afCharge, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'fin002-restore-commit-link-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('fin002-restore-commit-link'));
dzn_checkout_e2e_assert((string) ($afLink['state'] ?? '') === 'linked', 'AF loss mapping must link');
$afDispute = 'dp_' . bin2hex(random_bytes(12));
$afDigest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $afDispute);
$afBase = time() - 3500;
$afMetadata = array('obligation_reference' => (string) $afOffer['offer_uid'] . ':1', 'provider_account_reference' => $accountReference);
$afReversalBody = $finDisputeEnvelope($afDispute, $afCharge, $afIntent, 'won', 1200, (string) $afOffer['currency'], $afBase - 100, $afBase - 70, $afMetadata);
$afReversalAck = $intake->receive('stripe', $selector, $afReversalBody, $headersFor($afReversalBody));
dzn_checkout_e2e_assert(($afReversalAck['verification_state'] ?? null) === 'verified', 'AF matching reversal must be acknowledged');
$afLossBody = $finDisputeEnvelope($afDispute, $afCharge, $afIntent, 'lost', 1200, (string) $afOffer['currency'], $afBase - 100, $afBase - 90, $afMetadata);
$afLossAck = $intake->receive('stripe', $selector, $afLossBody, $headersFor($afLossBody));
dzn_checkout_e2e_assert(($afLossAck['verification_state'] ?? null) === 'verified', 'AF suppressed loss must be acknowledged');
$afSuppressed = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_kind='chargeback' AND evidence_reference_digest=%s", $afDigest));
dzn_checkout_e2e_assert($afSuppressed !== null && (string) $afSuppressed->processing_state === 'rejected' && (string) $afSuppressed->reason_code === 'chargeback_reversed', 'AF loss must be suppressed before restoration');
$afBefore = (new ManualRefundService())->refundBalance($afObligationId);
$afFail = true;
$afCommitHook = static function (int $evidenceId, string $state) use (&$afFail, $afSuppressed): void {
    if ($afFail && $evidenceId === (int) $afSuppressed->id) {
        $afFail = false;
        throw new RuntimeException('simulated_restoration_commit_crash');
    }
};
$afContradictionBody = $finDisputeEnvelope($afDispute, $afCharge, $afIntent, 'won', 3000, (string) $afOffer['currency'], $afBase - 100, $afBase - 50, $afMetadata);
add_action('dzn_phase_2a2t_after_chargeback_reversal_commit', $afCommitHook, 10, 2);
$afCaught = '';
try {
    $intake->receive('stripe', $selector, $afContradictionBody, $headersFor($afContradictionBody));
} catch (\Throwable $error) {
    $afCaught = $error->getMessage();
} finally {
    remove_action('dzn_phase_2a2t_after_chargeback_reversal_commit', $afCommitHook, 10);
}
dzn_checkout_e2e_assert($afCaught === 'simulated_restoration_commit_crash', 'AF hook must simulate a stop immediately after restoration commit');
$afEvent = (int) $wpdb->get_var("SELECT id FROM {$p}payment_provider_events ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $afEvent)) === 0, 'AF interrupted restoration must have no decision before redelivery');
$afEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $afSuppressed->id));
dzn_checkout_e2e_assert($afEvidence !== null && (string) $afEvidence->processing_state === 'accepted' && (int) $afEvidence->amount_minor === 1200, 'AF restoration commit must count the 1,200 loss');
$afAfterCommit = (new ManualRefundService())->refundBalance($afObligationId);
dzn_checkout_e2e_assert((int) $afAfterCommit['chargeback_minor'] === (int) $afBefore['chargeback_minor'] + 1200 && (int) $afAfterCommit['remaining_minor'] === (int) $afBefore['remaining_minor'] - 1200, 'AF restoration commit must consume exactly 1,200');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $afEvidence->id)) === 0, 'AF committed restoration must not yet have a review case before the owed review is drained');
$afMarker = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE evidence_id=%d AND reason_code='financial_reconciliation_pending' AND state='open' ORDER BY id DESC LIMIT 1", (int) $afEvidence->id));
dzn_checkout_e2e_assert($afMarker !== null && str_contains((string) $afMarker->safe_detail, '"restored_chargeback_review":true'), 'AF restoration transaction must commit the durable owed-review marker');
$afCommand = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_commands WHERE command_key_digest=%s AND operation='apply_chargeback_reversal'", \Delnavazan\Platform\Core\Application\CommercialIdempotency::key('dzn_phase_2a2t_chargeback_reversal:' . $afEvent)));
dzn_checkout_e2e_assert($afCommand !== null && (string) $afCommand->result_state === 'conflicted' && (int) $afCommand->result_id === (int) $afEvidence->id, 'AF restoration must commit its conflicted reversal command and evidence link');
$afRedelivery = $intake->receive('stripe', $selector, $afContradictionBody, $headersFor($afContradictionBody));
dzn_checkout_e2e_assert(($afRedelivery['verification_state'] ?? null) === 'verified', 'AF redelivery after restoration commit must be acknowledged');
$afDecision = $latestDecisionForEvent($afEvent);
dzn_checkout_e2e_assert($afDecision !== null && (string) $afDecision->decision_state === 'conflicted' && (string) $afDecision->reason_code === 'conflicting_provider_evidence' && (int) $afDecision->commercial_evidence_id === (int) $afEvidence->id, 'AF redelivery must replay one terminal conflict linked to the restored loss');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", $afEvent)) === 1, 'AF redelivery must publish exactly one decision');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE evidence_id=%d AND kind='chargeback'", (int) $afEvidence->id)) === 1, 'AF redelivery must drain exactly one restored routed review case');
$afMarkerAfter = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_exceptions WHERE id=%d", (int) $afMarker->id));
dzn_checkout_e2e_assert($afMarkerAfter !== null && (string) $afMarkerAfter->state === 'resolved', 'AF drained restored review must resolve its owed-review marker');
$afFinalEvidence = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}commercial_payment_evidence WHERE id=%d", (int) $afEvidence->id));
dzn_checkout_e2e_assert($afFinalEvidence !== null && (string) $afFinalEvidence->processing_state === 'accepted', 'AF redelivery must keep the restored loss accepted');
$afAfter = (new ManualRefundService())->refundBalance($afObligationId);
dzn_checkout_e2e_assert((int) $afAfter['chargeback_minor'] === (int) $afAfterCommit['chargeback_minor'] && (int) $afAfter['remaining_minor'] === (int) $afAfterCommit['remaining_minor'], 'AF redelivery must not count restored exposure twice');

// An identical duplicate verified webhook must converge on the existing event and settlement.
$eventsBeforeReplay = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_events");
$replayed = $intake->receive('stripe', $selector, $validBody, $headersFor($validBody));
dzn_checkout_e2e_assert(($replayed['verification_state'] ?? null) === 'verified', 'Duplicate verified webhook must be acknowledged');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_events") === $eventsBeforeReplay, 'A duplicate verified webhook must not create another provider event');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", $obligationId)) === $settlementsAfter, 'A duplicate verified webhook must not create another canonical settlement');

$afterWebhook = (new StripeTestModeReadinessService())->read();
dzn_checkout_e2e_assert($afterWebhook['settlement_verified'] === true, 'Readiness must report verified settlement after the durable settlement exists');
dzn_checkout_e2e_assert($afterWebhook['checkout_ready'] === true, 'Checkout must remain ready after settlement');

wp_set_current_user($studentPrincipal);
$studentRead = (new StudentCheckoutReturnReadService())->read(array('attempt_uid' => $attemptUid));
wp_set_current_user($priorUser);
dzn_checkout_e2e_assert(($studentRead['payment_state'] ?? null) === 'paid' && ($studentRead['checkout_state'] ?? null) === 'completed', 'Student return read must report only the canonical settled payment state');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", $obligationId)) === $settlementsAfter, 'Student payment read must not mutate canonical settlement');

/* -------------------------------------------------------------------------------------------------
 * Paid introductory payment: the same verified Stripe webhook, account binding, signature and
 * event idempotency route a DZN-INTRO obligation without entering the post-intro R1 authority.
 * ------------------------------------------------------------------------------------------------- */
$offersBeforeIntro = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_offers");
$introSuffix = bin2hex(random_bytes(5));
$introCourseId = (int) ($scenario['course_id'] ?? 0);
dzn_checkout_e2e_assert($introCourseId > 0, 'Intro webhook proof requires a Course');
$introNow = gmdate('Y-m-d H:i:s');
$wpdb->insert($p . 'booking_requests', array('uid' => Identifier::uid(), 'reference_code' => null, 'student_id' => $studentId, 'requested_instrument_id' => (int) $wpdb->get_var($wpdb->prepare("SELECT instrument_id FROM {$p}courses WHERE id=%d", $introCourseId)), 'selected_intro_course_id' => $introCourseId, 'lifecycle_status' => 'submitted', 'resolution_state' => 'unresolved', 'retention_due_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'version' => 1, 'created_at' => $introNow, 'updated_at' => $introNow, 'created_by' => 1, 'updated_by' => 1));
$introRequestId = (int) $wpdb->insert_id;
$wpdb->insert($p . 'booking_request_contact_snapshots', array('booking_request_id' => $introRequestId, 'snapshot_sequence' => 1, 'full_name' => 'Stripe intro student', 'email' => 'stripe-intro-' . $introSuffix . '@example.invalid', 'mobile' => '+61400000000', 'country' => 'AU', 'city' => 'Sydney', 'timezone' => 'Australia/Sydney', 'communication_language' => 'en', 'whatsapp_same_as_mobile' => 1, 'whatsapp_number' => '+61400000000', 'privacy_notice_version' => '1', 'privacy_notice_accepted' => 1, 'privacy_notice_accepted_at' => $introNow, 'submission_source' => 'runtime', 'created_at' => $introNow));
$wpdb->insert($p . 'booking_request_teacher_deliveries', array('uid' => Identifier::uid(), 'booking_request_id' => $introRequestId, 'requested_time_id' => 0, 'teacher_id' => (int) ($fixture['teachers'][0] ?? 1), 'state' => 'accepting', 'match_strength' => 'strong', 'created_at' => $introNow, 'updated_at' => $introNow));
$introDeliveryId = (int) $wpdb->insert_id;
$wpdb->insert($p . 'booking_request_confirmations', array('uid' => Identifier::uid(), 'delivery_id' => $introDeliveryId, 'booking_request_id' => $introRequestId, 'requested_time_id' => 0, 'teacher_id' => (int) ($fixture['teachers'][0] ?? 1), 'connection_id' => 0, 'state' => 'awaiting_payment', 'version' => 1, 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 86400), 'ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 88200), 'schedule_timezone' => 'Australia/Sydney', 'local_wall_date' => gmdate('Y-m-d', time() + 86400), 'local_wall_time' => '10:00:00', 'provider_code' => 'google_calendar', 'provider_event_digest' => null, 'failure_reason_code' => null, 'attempt_count' => 0, 'next_attempt_at' => $introNow, 'confirmed_at' => null, 'created_at' => $introNow, 'created_by' => 1, 'updated_at' => $introNow, 'updated_by' => 1));
$introConfirmationId = (int) $wpdb->insert_id;
$introObligation = (new IntroPaymentService())->ensureObligation(array('booking_request_id' => $introRequestId, 'confirmation_id' => $introConfirmationId, 'student_id' => $studentId, 'teacher_id' => (int) ($fixture['teachers'][0] ?? 1), 'course_id' => $introCourseId, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 1000), 'stripe-intro-webhook-' . $introSuffix);
$introAttempt = '';
$introSessionReference = '';
$introHttp = static function (string $url, array $options) use (&$introAttempt, &$introSessionReference, $introObligation, $accountReference): array {
    $metadata = array();
    foreach ((array) ($options['body'] ?? array()) as $key => $value) {
        if (str_starts_with((string) $key, 'metadata[')) $metadata[substr((string) $key, 9, -1)] = (string) $value;
    }
    $introAttempt = (string) ($metadata['checkout_attempt_uid'] ?? '');
    $introSessionReference = 'cs_test_' . $introAttempt;
    return array('headers' => array(), 'body' => wp_json_encode(array(
        'id' => $introSessionReference, 'object' => 'checkout.session', 'mode' => 'payment', 'status' => 'open', 'livemode' => false,
        'url' => 'https://checkout.stripe.com/c/pay/' . $introSessionReference, 'expires_at' => time() + 1800,
        'amount_total' => 1000, 'currency' => 'aud', 'metadata' => $metadata,
    )), 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
};
$introAdapter = new StripeCheckoutAdapter(null, $introHttp);
$introCheckout = new IntroCheckoutInitiationService(null, $introAdapter);
wp_set_current_user($studentPrincipal);
$introOpen = $introCheckout->initiate(array('intro_obligation_uid' => (string) $introObligation['uid']));
wp_set_current_user(1);
dzn_checkout_e2e_assert(($introOpen['checkout_state'] ?? null) === 'open' && $introAttempt !== '' && $introSessionReference !== '', 'The real Stripe adapter must create a paid intro Checkout attempt');

// A provider call that never reported back leaves the attempt in `creating` with the active slot
// held and no redirect URL. Inside the creation window a retry must replay the same durable
// attempt; once that window lapses the attempt must be closed, its slot released and replaced so
// the Student can start a payable attempt again.
$introAttempts = static function () use ($wpdb, $p, $introObligation): array {
    return $wpdb->get_results($wpdb->prepare("SELECT uid,state,active_slot,close_reason FROM {$p}intro_checkout_sessions WHERE intro_obligation_id=%d ORDER BY id", (int) $introObligation['obligation_id'])) ?: array();
};
$introStage = static function (array $changes) use ($wpdb, $p, $introObligation): void {
    dzn_checkout_e2e_assert($wpdb->update($p . 'intro_checkout_sessions', $changes, array('intro_obligation_id' => (int) $introObligation['obligation_id'], 'active_slot' => 1)) === 1, 'The active intro attempt could not be staged');
};
$introFirstAttempt = $introAttempt;
$introStage(array('state' => 'creating', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 240), 'closed_at' => null, 'close_reason' => null));
wp_set_current_user($studentPrincipal);
$introReplay = $introCheckout->initiate(array('intro_obligation_uid' => (string) $introObligation['uid']));
wp_set_current_user(1);
dzn_checkout_e2e_assert(($introReplay['checkout_state'] ?? null) === 'open' && $introAttempt === $introFirstAttempt, 'A fresh creating attempt must replay its own durable attempt');
dzn_checkout_e2e_assert(count($introAttempts()) === 1, 'A fresh creating attempt must not create a second provider session');

$introStage(array('state' => 'creating', 'expires_at' => gmdate('Y-m-d H:i:s', time() - 60), 'created_at' => gmdate('Y-m-d H:i:s', time() - 360), 'closed_at' => null, 'close_reason' => null));
wp_set_current_user($studentPrincipal);
$introReplaced = $introCheckout->initiate(array('intro_obligation_uid' => (string) $introObligation['uid']));
wp_set_current_user(1);
$introRows = $introAttempts();
dzn_checkout_e2e_assert(($introReplaced['checkout_state'] ?? null) === 'open' && count($introRows) === 2, 'A stale creating attempt must be replaced with one new payable attempt');
dzn_checkout_e2e_assert((string) $introRows[0]->state === 'expired' && $introRows[0]->active_slot === null && (string) $introRows[0]->close_reason === 'provider_creation_lapsed', 'The stale creating attempt must be closed as creation-lapsed and release the active slot');
dzn_checkout_e2e_assert((string) $introRows[1]->state === 'open' && (int) $introRows[1]->active_slot === 1 && (string) $introRows[1]->uid === $introAttempt && $introAttempt !== $introFirstAttempt, 'The replacement attempt must own the new provider session');

$introStage(array('state' => 'open', 'expires_at' => gmdate('Y-m-d H:i:s', time() - 60)));
wp_set_current_user($studentPrincipal);
$introExpired = $introCheckout->initiate(array('intro_obligation_uid' => (string) $introObligation['uid']));
wp_set_current_user(1);
$introRows = $introAttempts();
dzn_checkout_e2e_assert(($introExpired['checkout_state'] ?? null) === 'open' && count($introRows) === 3, 'A lapsed open attempt must be replaced with one new payable attempt');
dzn_checkout_e2e_assert((string) $introRows[1]->state === 'expired' && (string) $introRows[1]->close_reason === 'provider_session_expired', 'An open attempt must keep expiring on the existing provider-session window');
dzn_checkout_e2e_assert((string) $introRows[2]->state === 'open' && (string) $introRows[2]->uid === $introAttempt && $introAttempt !== (string) $introRows[1]->uid, 'The replacement attempt must own the new provider session');
$introIntentReference = 'pi_' . bin2hex(random_bytes(12));
$introChargeReference = 'ch_' . bin2hex(random_bytes(12));
$introBody = (string) wp_json_encode(array(
    'id' => 'evt_IntroWebhook' . bin2hex(random_bytes(6)), 'type' => 'checkout.session.completed', 'created' => time(),
    'data' => array('object' => array(
        'object' => 'checkout.session', 'id' => $introSessionReference, 'livemode' => false, 'status' => 'complete', 'mode' => 'payment', 'payment_status' => 'paid',
        'amount_total' => 1000, 'currency' => 'aud', 'payment_intent' => $introIntentReference, 'charge' => $introChargeReference,
        'metadata' => array('obligation_reference' => (string) $introObligation['reference'], 'checkout_attempt_uid' => $introAttempt, 'provider_account_reference' => $accountReference),
    )),
));
$introVerified = $intake->receive('stripe', $selector, $introBody, $headersFor($introBody));
dzn_checkout_e2e_assert(($introVerified['verification_state'] ?? null) === 'verified', 'Signed intro webhook must verify');
$introPaid = $wpdb->get_row($wpdb->prepare("SELECT state,paid_at FROM {$p}intro_payment_obligations WHERE id=%d", (int) $introObligation['obligation_id']));
dzn_checkout_e2e_assert($introPaid && (string) $introPaid->state === 'paid' && $introPaid->paid_at !== null, 'Signed intro webhook must settle only the intro obligation');
$introEvents = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $introObligation['obligation_id']));
$introReplay = $intake->receive('stripe', $selector, $introBody, $headersFor($introBody));
dzn_checkout_e2e_assert(($introReplay['verification_state'] ?? null) === 'verified', 'Duplicate intro webhook must be acknowledged');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $introObligation['obligation_id'])) === $introEvents && $introEvents === 1, 'Duplicate intro webhook must not create duplicate payment evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_offers") === $offersBeforeIntro, 'Intro webhook must not create a commercial offer');
$introMappings = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$p}payment_provider_objects WHERE payment_provider_account_id=%d AND canonical_kind='intro_obligation' AND canonical_id=%d AND state='linked' AND active_slot=1 ORDER BY id", $accountId, (int) $introObligation['obligation_id']));
dzn_checkout_e2e_assert(count($introMappings) === 2, 'A verified introductory payment must map its related PaymentIntent and Charge to the introductory obligation');
$introRelatedRefund = 're_' . bin2hex(random_bytes(12));
$introRelatedRefundBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time() - 4, 'livemode' => false,
    'data' => array('object' => array(
        'id' => $introRelatedRefund, 'object' => 'refund', 'amount' => 400, 'currency' => 'aud', 'status' => 'succeeded',
        'created' => time() - 5, 'charge' => $introChargeReference, 'payment_intent' => $introIntentReference,
        'metadata' => array(),
    )),
));
$introRelatedRefundResult = $intake->receive('stripe', $selector, $introRelatedRefundBody, $headersFor($introRelatedRefundBody));
dzn_checkout_e2e_assert(($introRelatedRefundResult['verification_state'] ?? null) === 'verified' && (int) ($introRelatedRefundResult['status'] ?? 0) === 200, 'A related-object-only refund for an introductory payment must be acknowledged');
$introRefundRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}intro_payment_obligations WHERE id=%d", (int) $introObligation['obligation_id']));
dzn_checkout_e2e_assert($introRefundRow !== null && (int) $introRefundRow->refunded_amount_minor === 400 && (string) $introRefundRow->state === 'paid', 'Related-object-only intro refund must reduce only the mapped introductory obligation');
$introRefundEvent = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}intro_payment_events WHERE intro_obligation_id=%d ORDER BY id DESC LIMIT 1", (int) $introObligation['obligation_id']));
dzn_checkout_e2e_assert($introRefundEvent !== null && (string) $introRefundEvent->event_kind === 'refund_recorded' && (string) $introRefundEvent->result_state === 'accepted', 'Related-object-only intro refund must be recorded on the introductory event history');
$introEventsAfterRefund = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $introObligation['obligation_id']));
$intake->receive('stripe', $selector, $introRelatedRefundBody, $headersFor($introRelatedRefundBody));
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $introObligation['obligation_id'])) === $introEventsAfterRefund, 'Replayed related-object-only intro refund must remain idempotent');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_reference_digest=%s", \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $introRelatedRefund))) === 0, 'Intro-related refund must never create commercial payment evidence');

// Related-object-only intro dispute, reversal and replay, plus conflict/ambiguity refusals.
$makeUnpaidIntroForMapping = static function (string $label, int $amount = 10000) use ($wpdb, $p, $studentId, $introCourseId, $fixture, $introNow): array {
    $suffix = bin2hex(random_bytes(5));
    $wpdb->insert($p . 'booking_requests', array('uid' => Identifier::uid(), 'reference_code' => null, 'student_id' => $studentId, 'requested_instrument_id' => (int) $wpdb->get_var($wpdb->prepare("SELECT instrument_id FROM {$p}courses WHERE id=%d", $introCourseId)), 'selected_intro_course_id' => $introCourseId, 'lifecycle_status' => 'submitted', 'resolution_state' => 'unresolved', 'retention_due_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'version' => 1, 'created_at' => $introNow, 'updated_at' => $introNow, 'created_by' => 1, 'updated_by' => 1));
    $requestId = (int) $wpdb->insert_id;
    $wpdb->insert($p . 'booking_request_contact_snapshots', array('booking_request_id' => $requestId, 'snapshot_sequence' => 1, 'full_name' => 'Stripe intro mapping student', 'email' => 'stripe-intro-map-' . $suffix . '@example.invalid', 'mobile' => '+61400000000', 'country' => 'AU', 'city' => 'Sydney', 'timezone' => 'Australia/Sydney', 'communication_language' => 'en', 'whatsapp_same_as_mobile' => 1, 'whatsapp_number' => '+61400000000', 'privacy_notice_version' => '1', 'privacy_notice_accepted' => 1, 'privacy_notice_accepted_at' => $introNow, 'submission_source' => 'runtime', 'created_at' => $introNow));
    $requestedTimeId = 910000000 + random_int(1, 89999999);
    $wpdb->insert($p . 'booking_request_teacher_deliveries', array('uid' => Identifier::uid(), 'booking_request_id' => $requestId, 'requested_time_id' => $requestedTimeId, 'teacher_id' => (int) ($fixture['teachers'][0] ?? 1), 'state' => 'accepting', 'match_strength' => 'strong', 'created_at' => $introNow, 'updated_at' => $introNow));
    $deliveryId = (int) $wpdb->insert_id;
    $wpdb->insert($p . 'booking_request_confirmations', array('uid' => Identifier::uid(), 'delivery_id' => $deliveryId, 'booking_request_id' => $requestId, 'requested_time_id' => 0, 'teacher_id' => (int) ($fixture['teachers'][0] ?? 1), 'connection_id' => 0, 'state' => 'awaiting_payment', 'version' => 1, 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 86400), 'ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 88200), 'schedule_timezone' => 'Australia/Sydney', 'local_wall_date' => gmdate('Y-m-d', time() + 86400), 'local_wall_time' => '10:00:00', 'provider_code' => 'google_calendar', 'provider_event_digest' => null, 'failure_reason_code' => null, 'attempt_count' => 0, 'next_attempt_at' => $introNow, 'confirmed_at' => null, 'created_at' => $introNow, 'created_by' => 1, 'updated_at' => $introNow, 'updated_by' => 1));
    $confirmationId = (int) $wpdb->insert_id;
    $obligation = (new IntroPaymentService())->ensureObligation(array('booking_request_id' => $requestId, 'confirmation_id' => $confirmationId, 'student_id' => $studentId, 'teacher_id' => (int) ($fixture['teachers'][0] ?? 1), 'course_id' => $introCourseId, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => $amount), 'stripe-intro-map-' . $label . '-' . $suffix);
    return array('obligation_id' => (int) $obligation['obligation_id'], 'reference' => (string) $obligation['reference'], 'amount' => $amount);
};
$sendMappedIntroPayment = static function (array $obligation, string $intent, string $charge) use ($intake, $selector, $headersFor, $accountReference): array {
    $attempt = 'intro' . bin2hex(random_bytes(10));
    $session = 'cs_test_' . $attempt;
    $body = (string) wp_json_encode(array(
        'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'checkout.session.completed', 'created' => time(), 'livemode' => false,
        'data' => array('object' => array(
            'object' => 'checkout.session', 'id' => $session, 'livemode' => false, 'status' => 'complete', 'mode' => 'payment', 'payment_status' => 'paid',
            'amount_total' => (int) $obligation['amount'], 'currency' => 'aud',
            'payment_intent' => $intent, 'charge' => $charge,
            'metadata' => array('obligation_reference' => (string) $obligation['reference'], 'checkout_attempt_uid' => $attempt, 'provider_account_reference' => $accountReference),
        )),
    ));
    return $intake->receive('stripe', $selector, $body, $headersFor($body));
};
$sendRelatedIntroEvent = static function (string $type, array $object, int $created, ?string $eventId = null) use ($intake, $selector, $headersFor): array {
    $body = (string) wp_json_encode(array('id' => $eventId ?? ('evt_' . bin2hex(random_bytes(12))), 'type' => $type, 'created' => $created, 'livemode' => false, 'data' => array('object' => $object)));
    return $intake->receive('stripe', $selector, $body, $headersFor($body));
};
$mappedIntroA = $makeUnpaidIntroForMapping('mapped-a', 10000);
$intentA = 'pi_' . bin2hex(random_bytes(12));
$chargeA = 'ch_' . bin2hex(random_bytes(12));
$mappedPaymentA = $sendMappedIntroPayment($mappedIntroA, $intentA, $chargeA);
dzn_checkout_e2e_assert(($mappedPaymentA['verification_state'] ?? null) === 'verified', 'Mapped intro A payment must verify');
$mappingRowsA = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_objects WHERE payment_provider_account_id=%d AND canonical_kind='intro_obligation' AND canonical_id=%d AND state='linked' AND active_slot=1", $accountId, (int) $mappedIntroA['obligation_id']));
dzn_checkout_e2e_assert($mappingRowsA === 2, 'Mapped intro A must own active PaymentIntent and Charge mappings');
$disputeRelated = 'dp_' . bin2hex(random_bytes(12));
$relatedLossEventId = 'evt_' . bin2hex(random_bytes(12));
$relatedLossAt = gmdate('Y-m-d H:i:s', time() - 80);
$relatedLoss = $sendRelatedIntroEvent('charge.dispute.closed', array('id' => $disputeRelated, 'object' => 'dispute', 'amount' => 3000, 'currency' => 'aud', 'status' => 'lost', 'created' => time() - 90, 'charge' => $chargeA, 'payment_intent' => $intentA, 'metadata' => array()), time() - 85, $relatedLossEventId);
dzn_checkout_e2e_assert(($relatedLoss['verification_state'] ?? null) === 'verified' && (int) ($relatedLoss['status'] ?? 0) === 200, 'Related-object-only intro dispute must be acknowledged');
$mappedLossEvent = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}intro_payment_events WHERE intro_obligation_id=%d ORDER BY id DESC LIMIT 1", (int) $mappedIntroA['obligation_id']));
dzn_checkout_e2e_assert($mappedLossEvent !== null && (string) $mappedLossEvent->event_kind === 'chargeback_recorded' && (string) $mappedLossEvent->result_state === 'accepted', 'Related-object-only lost dispute must record on the intro obligation');
$mappedEventsAfterLoss = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $mappedIntroA['obligation_id']));
$sendRelatedIntroEvent('charge.dispute.closed', array('id' => $disputeRelated, 'object' => 'dispute', 'amount' => 3000, 'currency' => 'aud', 'status' => 'lost', 'created' => time() - 90, 'charge' => $chargeA, 'payment_intent' => $intentA, 'metadata' => array()), time() - 85, $relatedLossEventId);
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $mappedIntroA['obligation_id'])) === $mappedEventsAfterLoss, 'Replayed related-object-only lost dispute must be idempotent');
$relatedWon = $sendRelatedIntroEvent('charge.dispute.closed', array('id' => $disputeRelated, 'object' => 'dispute', 'amount' => 3000, 'currency' => 'aud', 'status' => 'won', 'created' => time() - 90, 'charge' => $chargeA, 'payment_intent' => $intentA, 'metadata' => array()), time() - 70);
dzn_checkout_e2e_assert(($relatedWon['verification_state'] ?? null) === 'verified' && (int) ($relatedWon['status'] ?? 0) === 200, 'Related-object-only intro reversal must be acknowledged');
$mappedReversalEvent = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}intro_payment_events WHERE intro_obligation_id=%d ORDER BY id DESC LIMIT 1", (int) $mappedIntroA['obligation_id']));
dzn_checkout_e2e_assert($mappedReversalEvent !== null && (string) $mappedReversalEvent->event_kind === 'chargeback_reversed' && (string) $mappedReversalEvent->result_state === 'accepted', 'Related-object-only dispute reversal must record on the intro obligation');
$relatedRefundFull = 're_' . bin2hex(random_bytes(12));
$relatedRefundFullEventId = 'evt_' . bin2hex(random_bytes(12));
$relatedRefundFullResult = $sendRelatedIntroEvent('refund.created', array('id' => $relatedRefundFull, 'object' => 'refund', 'amount' => 10000, 'currency' => 'aud', 'status' => 'succeeded', 'created' => time() - 60, 'charge' => $chargeA, 'payment_intent' => $intentA, 'metadata' => array()), time() - 55, $relatedRefundFullEventId);
dzn_checkout_e2e_assert(($relatedRefundFullResult['verification_state'] ?? null) === 'verified', 'Related-object-only full refund after reversal must verify');
$mappedAfterRefund = $wpdb->get_row($wpdb->prepare("SELECT state,refunded_amount_minor FROM {$p}intro_payment_obligations WHERE id=%d", (int) $mappedIntroA['obligation_id']));
dzn_checkout_e2e_assert($mappedAfterRefund !== null && (string) $mappedAfterRefund->state === 'refunded' && (int) $mappedAfterRefund->refunded_amount_minor === 10000, 'A reversal clearing dispute exposure must allow the related-only full refund on the intro obligation');
$mappedEventsAfterRefund = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $mappedIntroA['obligation_id']));
$sendRelatedIntroEvent('refund.created', array('id' => $relatedRefundFull, 'object' => 'refund', 'amount' => 10000, 'currency' => 'aud', 'status' => 'succeeded', 'created' => time() - 60, 'charge' => $chargeA, 'payment_intent' => $intentA, 'metadata' => array()), time() - 55, $relatedRefundFullEventId);
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $mappedIntroA['obligation_id'])) === $mappedEventsAfterRefund, 'Replayed related-only full refund must remain idempotent');

// Ambiguous related objects mapped to two different introductory obligations must refuse without moving either.
$mappedIntroB = $makeUnpaidIntroForMapping('mapped-b', 10000);
$intentB = 'pi_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
(new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'intro_obligation', 'canonical_id' => (int) $mappedIntroB['obligation_id'],
    'object_reference' => $intentB, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'intro-map-b-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('intro-map-b'));
$ambiguousRefund = 're_' . bin2hex(random_bytes(12));
$ambiguousResult = $sendRelatedIntroEvent('refund.created', array('id' => $ambiguousRefund, 'object' => 'refund', 'amount' => 1000, 'currency' => 'aud', 'status' => 'succeeded', 'created' => time() - 30, 'charge' => $chargeA, 'payment_intent' => $intentB, 'metadata' => array()), time() - 25);
dzn_checkout_e2e_assert(($ambiguousResult['verification_state'] ?? null) === 'verified' && (int) ($ambiguousResult['status'] ?? 0) === 200, 'Ambiguous related-object refund must be acknowledged safely');
$ambiguousDecision = $wpdb->get_row("SELECT * FROM {$p}payment_provider_event_decisions ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert($ambiguousDecision !== null && (string) $ambiguousDecision->reason_code === 'ambiguous_obligation_attribution', 'Conflicting intro mappings across related objects must refuse as ambiguous');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id IN (%d,%d)", (int) $mappedIntroA['obligation_id'], (int) $mappedIntroB['obligation_id'])) === $mappedEventsAfterRefund, 'Ambiguous intro refund must not append events to either obligation');

// A related intro mapping on another provider account must refuse rather than fall into commercial unmatched intake.
wp_set_current_user(1);
$foreignIntroRef = 'ch_foreign_intro_' . bin2hex(random_bytes(8));
(new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $foreignAccountId, 'object_kind' => 'charge', 'canonical_kind' => 'intro_obligation', 'canonical_id' => (int) $mappedIntroB['obligation_id'],
    'object_reference' => $foreignIntroRef, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'intro-foreign-map-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('intro-foreign-map'));
$foreignIntroRefund = 're_' . bin2hex(random_bytes(12));
$foreignIntroResult = $sendRelatedIntroEvent('refund.created', array('id' => $foreignIntroRefund, 'object' => 'refund', 'amount' => 500, 'currency' => 'aud', 'status' => 'succeeded', 'created' => time() - 20, 'charge' => $foreignIntroRef, 'metadata' => array()), time() - 15);
$foreignIntroDecision = $wpdb->get_row("SELECT * FROM {$p}payment_provider_event_decisions ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert(($foreignIntroResult['verification_state'] ?? null) === 'verified' && $foreignIntroDecision !== null && (string) $foreignIntroDecision->reason_code === 'ambiguous_obligation_attribution', 'A foreign-account intro mapping must refuse attribution rather than fall into commercial intake');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_reference_digest=%s", \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $foreignIntroRefund))) === 0, 'Foreign-account intro mapping refusal must not create commercial evidence');

// A wrong livemode/mode event must never append to the intro obligation even with valid related mappings.
$mappedEventsBeforeMode = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $mappedIntroA['obligation_id']));
$wrongModeBody = (string) wp_json_encode(array(
    'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'refund.created', 'created' => time(), 'livemode' => true,
    'data' => array('object' => array(
        'id' => 're_' . bin2hex(random_bytes(12)), 'object' => 'refund', 'amount' => 100, 'currency' => 'aud', 'status' => 'succeeded',
        'created' => time() - 2, 'charge' => $chargeA, 'payment_intent' => $intentA,
    )),
));
$wrongModeResult = $intake->receive('stripe', $selector, $wrongModeBody, $headersFor($wrongModeBody));
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $mappedIntroA['obligation_id'])) === $mappedEventsBeforeMode, 'A wrong-mode related-object refund must not append to the intro obligation');

// Refused verified intro facts must leave a durable fingerprint-keyed operator exception and never
// create commercial evidence or intro events. Cover mixed mappings, metadata conflict, missing
// accepted payment history, lifecycle refusal, and a non-intro-only mapping passing to commercial.
$commercialEvidenceFor = static function (string $providerReference) use ($wpdb, $p): int {
    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE provider_key='stripe' AND evidence_reference_digest=%s",
        \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $providerReference)
    ));
};
$openExceptionFor = static function (string $refundReference) use ($wpdb, $p): int {
    $digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $refundReference);
    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}commercial_exceptions WHERE reason_code='ambiguous_obligation_attribution' AND state='open' AND INSTR(safe_detail,%s)>0",
        $digest
    ));
};
$assertRefusedFact = static function (string $label, array $result, string $refundReference, string $expectedReason, array $rawReferences = array()) use ($wpdb, $p, $commercialEvidenceFor, $openExceptionFor): void {
    dzn_checkout_e2e_assert(($result['verification_state'] ?? null) === 'verified' && (int) ($result['status'] ?? 0) === 200, $label . ' must be acknowledged safely');
    $decision = $wpdb->get_row("SELECT * FROM {$p}payment_provider_event_decisions ORDER BY id DESC LIMIT 1");
    dzn_checkout_e2e_assert($decision !== null && (string) $decision->decision_state === 'refused' && (string) $decision->reason_code === $expectedReason, $label . ' must refuse with ' . $expectedReason);
    dzn_checkout_e2e_assert($commercialEvidenceFor($refundReference) === 0, $label . ' must not create commercial payment evidence');
    dzn_checkout_e2e_assert($openExceptionFor($refundReference) === 1, $label . ' must leave exactly one fingerprint-keyed open operator exception');
    $digest = \Delnavazan\Platform\Core\Application\CommercialIdempotency::providerReference('stripe', $refundReference);
    $safeDetail = (string) $wpdb->get_var($wpdb->prepare(
        "SELECT safe_detail FROM {$p}commercial_exceptions WHERE reason_code='ambiguous_obligation_attribution' AND state='open' AND INSTR(safe_detail,%s)>0 ORDER BY id DESC LIMIT 1",
        $digest
    ));
    dzn_checkout_e2e_assert($safeDetail !== '' && str_contains($safeDetail, $digest) && !str_contains($safeDetail, $refundReference), $label . ' exception must keep the digest and omit the raw refund reference');
    dzn_checkout_e2e_assert(preg_match('/(?:re|ch|pi|cs)_[A-Za-z0-9]/', $safeDetail) !== 1, $label . ' exception safe_detail must omit raw provider object references');
    foreach ($rawReferences as $rawReference) dzn_checkout_e2e_assert(!str_contains($safeDetail, (string) $rawReference), $label . ' exception safe_detail must omit raw provider/account references');
};
$mixedIntent = 'pi_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
(new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'intent', 'canonical_kind' => 'student', 'canonical_id' => (int) $studentId,
    'object_reference' => $mixedIntent, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'mixed-intro-student-map-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('mixed-intro-student-map'));
$introEventCountBeforeRefusals = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}intro_payment_events");
$mixedRefund = 're_' . bin2hex(random_bytes(12));
$mixedResult = $sendRelatedIntroEvent('refund.created', array('id' => $mixedRefund, 'object' => 'refund', 'amount' => 1000, 'currency' => 'aud', 'status' => 'succeeded', 'created' => time() - 18, 'charge' => $chargeA, 'payment_intent' => $mixedIntent, 'metadata' => array()), time() - 17);
$assertRefusedFact('Mixed intro/commercial same-account refund', $mixedResult, $mixedRefund, 'ambiguous_obligation_attribution', array($mixedRefund, $chargeA, $mixedIntent, $accountReference));

$metaConflictRefund = 're_' . bin2hex(random_bytes(12));
$metaConflictResult = $sendRelatedIntroEvent('refund.created', array('id' => $metaConflictRefund, 'object' => 'refund', 'amount' => 900, 'currency' => 'aud', 'status' => 'succeeded', 'created' => time() - 16, 'charge' => $chargeA, 'payment_intent' => $intentA, 'metadata' => array('obligation_reference' => 'commercial-metadata-other')), time() - 15);
$assertRefusedFact('Metadata-conflicting intro refund', $metaConflictResult, $metaConflictRefund, 'ambiguous_obligation_attribution', array($metaConflictRefund, $chargeA, $intentA, $accountReference));

$mappedIntroC = $makeUnpaidIntroForMapping('mapped-c', 10000);
$chargeC = 'ch_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
(new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'charge', 'canonical_kind' => 'intro_obligation', 'canonical_id' => (int) $mappedIntroC['obligation_id'],
    'object_reference' => $chargeC, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'intro-historyless-map-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('intro-historyless-map'));
$historylessRefund = 're_' . bin2hex(random_bytes(12));
$historylessResult = $sendRelatedIntroEvent('refund.created', array('id' => $historylessRefund, 'object' => 'refund', 'amount' => 800, 'currency' => 'aud', 'status' => 'succeeded', 'created' => time() - 14, 'charge' => $chargeC, 'metadata' => array()), time() - 13);
$assertRefusedFact('Intro mapping without accepted payment history', $historylessResult, $historylessRefund, 'unmapped_provider_account', array($historylessRefund, $chargeC, $accountReference));
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $mappedIntroC['obligation_id'])) === 0, 'Historyless intro mapping refusal must not append intro events');

$mixedLifecycleRefund = 're_' . bin2hex(random_bytes(12));
$mixedLifecycleResult = $sendRelatedIntroEvent('refund.updated', array('id' => $mixedLifecycleRefund, 'object' => 'refund', 'amount' => 1000, 'currency' => 'aud', 'status' => 'failed', 'created' => time() - 12, 'charge' => $chargeA, 'payment_intent' => $mixedIntent, 'metadata' => array()), time() - 11);
$assertRefusedFact('Mixed intro/commercial lifecycle refusal', $mixedLifecycleResult, $mixedLifecycleRefund, 'ambiguous_obligation_attribution', array($mixedLifecycleRefund, $chargeA, $mixedIntent, $accountReference));

// The public webhook path has no logged-in WordPress user. Refusal exceptions must still be written
// under the bounded worker principal, for both verified financial and lifecycle facts.
wp_set_current_user(0);
$anonymousFinancialRefund = 're_' . bin2hex(random_bytes(12));
$anonymousFinancialResult = $sendRelatedIntroEvent('refund.created', array('id' => $anonymousFinancialRefund, 'object' => 'refund', 'amount' => 600, 'currency' => 'aud', 'status' => 'succeeded', 'created' => time() - 9, 'charge' => $chargeA, 'payment_intent' => $mixedIntent, 'metadata' => array()), time() - 8);
dzn_checkout_e2e_assert(get_current_user_id() === 0, 'Anonymous financial refusal must restore the unauthenticated webhook context');
$assertRefusedFact('Anonymous verified intro financial refusal', $anonymousFinancialResult, $anonymousFinancialRefund, 'ambiguous_obligation_attribution', array($anonymousFinancialRefund, $chargeA, $mixedIntent, $accountReference));
$anonymousLifecycleRefund = 're_' . bin2hex(random_bytes(12));
$anonymousLifecycleResult = $sendRelatedIntroEvent('refund.updated', array('id' => $anonymousLifecycleRefund, 'object' => 'refund', 'amount' => 600, 'currency' => 'aud', 'status' => 'failed', 'created' => time() - 8, 'charge' => $chargeA, 'payment_intent' => $mixedIntent, 'metadata' => array()), time() - 7);
dzn_checkout_e2e_assert(get_current_user_id() === 0, 'Anonymous lifecycle refusal must restore the unauthenticated webhook context');
$assertRefusedFact('Anonymous verified intro lifecycle refusal', $anonymousLifecycleResult, $anonymousLifecycleRefund, 'ambiguous_obligation_attribution', array($anonymousLifecycleRefund, $chargeA, $mixedIntent, $accountReference));
wp_set_current_user(1);

dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}intro_payment_events") === $introEventCountBeforeRefusals, 'Refused verified intro facts must not append any intro payment event');

// A commercial-only non-intro canonical mapping must no longer be caught by the intro resolver:
// commercial attribution/retention proceeds unchanged with no intro event.
$commercialOnlyCharge = 'ch_' . bin2hex(random_bytes(12));
wp_set_current_user(1);
(new PaymentProviderObjectService())->link(array(
    'provider_account_id' => $accountId, 'object_kind' => 'charge', 'canonical_kind' => 'student', 'canonical_id' => (int) $studentId,
    'object_reference' => $commercialOnlyCharge, 'evidence_channel' => 'staff_record',
    'evidence_reference' => 'commercial-only-student-map-' . bin2hex(random_bytes(4)), 'evidence_at' => gmdate('Y-m-d H:i:s'),
), dzn_checkout_e2e_key('commercial-only-student-map'));
$commercialOnlyRefund = 're_' . bin2hex(random_bytes(12));
$commercialOnlyResult = $sendRelatedIntroEvent('refund.created', array('id' => $commercialOnlyRefund, 'object' => 'refund', 'amount' => 700, 'currency' => 'aud', 'status' => 'succeeded', 'created' => time() - 10, 'charge' => $commercialOnlyCharge, 'metadata' => array()), time() - 9);
$commercialOnlyDecision = $wpdb->get_row("SELECT * FROM {$p}payment_provider_event_decisions ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert(($commercialOnlyResult['verification_state'] ?? null) === 'verified' && $commercialOnlyDecision !== null, 'Commercial-only non-intro mapping refund must be acknowledged');
dzn_checkout_e2e_assert((string) $commercialOnlyDecision->reason_code !== 'ambiguous_obligation_attribution' && (string) $commercialOnlyDecision->decision_state === 'translated' && (string) $commercialOnlyDecision->reason_code === 'evidence_deferred', 'Commercial-only non-intro mapping must retain unmatched commercial evidence instead of intro refusal');
dzn_checkout_e2e_assert($commercialEvidenceFor($commercialOnlyRefund) === 1, 'Commercial-only non-intro mapping refund must create one retained commercial evidence row');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}intro_payment_events") === $introEventCountBeforeRefusals, 'Commercial-only refund must not append an intro payment event');

// Signed intro dispute lifecycle: wrong-currency reversal before a valid loss, and contradictory
// same-timestamp terminal transitions in both delivery orders, keep exposure deterministic.
$makeIntroLifecycleObligation = static function (string $label) use ($wpdb, $p, $studentId, $introCourseId, $fixture, $introNow): array {
    $suffix = bin2hex(random_bytes(5));
    $wpdb->insert($p . 'booking_requests', array('uid' => Identifier::uid(), 'reference_code' => null, 'student_id' => $studentId, 'requested_instrument_id' => (int) $wpdb->get_var($wpdb->prepare("SELECT instrument_id FROM {$p}courses WHERE id=%d", $introCourseId)), 'selected_intro_course_id' => $introCourseId, 'lifecycle_status' => 'submitted', 'resolution_state' => 'unresolved', 'retention_due_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'version' => 1, 'created_at' => $introNow, 'updated_at' => $introNow, 'created_by' => 1, 'updated_by' => 1));
    $requestId = (int) $wpdb->insert_id;
    $wpdb->insert($p . 'booking_request_contact_snapshots', array('booking_request_id' => $requestId, 'snapshot_sequence' => 1, 'full_name' => 'Stripe intro lifecycle student', 'email' => 'stripe-intro-life-' . $suffix . '@example.invalid', 'mobile' => '+61400000000', 'country' => 'AU', 'city' => 'Sydney', 'timezone' => 'Australia/Sydney', 'communication_language' => 'en', 'whatsapp_same_as_mobile' => 1, 'whatsapp_number' => '+61400000000', 'privacy_notice_version' => '1', 'privacy_notice_accepted' => 1, 'privacy_notice_accepted_at' => $introNow, 'submission_source' => 'runtime', 'created_at' => $introNow));
    $requestedTimeId = 900000000 + random_int(1, 99999999);
    $wpdb->insert($p . 'booking_request_teacher_deliveries', array('uid' => Identifier::uid(), 'booking_request_id' => $requestId, 'requested_time_id' => $requestedTimeId, 'teacher_id' => (int) ($fixture['teachers'][0] ?? 1), 'state' => 'accepting', 'match_strength' => 'strong', 'created_at' => $introNow, 'updated_at' => $introNow));
    $deliveryId = (int) $wpdb->insert_id;
    dzn_checkout_e2e_assert($deliveryId > 0, 'The intro lifecycle delivery fixture must be persisted');
    $wpdb->insert($p . 'booking_request_confirmations', array('uid' => Identifier::uid(), 'delivery_id' => $deliveryId, 'booking_request_id' => $requestId, 'requested_time_id' => 0, 'teacher_id' => (int) ($fixture['teachers'][0] ?? 1), 'connection_id' => 0, 'state' => 'awaiting_payment', 'version' => 1, 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 86400), 'ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 88200), 'schedule_timezone' => 'Australia/Sydney', 'local_wall_date' => gmdate('Y-m-d', time() + 86400), 'local_wall_time' => '10:00:00', 'provider_code' => 'google_calendar', 'provider_event_digest' => null, 'failure_reason_code' => null, 'attempt_count' => 0, 'next_attempt_at' => $introNow, 'confirmed_at' => null, 'created_at' => $introNow, 'created_by' => 1, 'updated_at' => $introNow, 'updated_by' => 1));
    $confirmationId = (int) $wpdb->insert_id;
    dzn_checkout_e2e_assert($confirmationId > 0, 'The intro lifecycle confirmation fixture must be persisted');
    $obligation = (new IntroPaymentService())->ensureObligation(array('booking_request_id' => $requestId, 'confirmation_id' => $confirmationId, 'student_id' => $studentId, 'teacher_id' => (int) ($fixture['teachers'][0] ?? 1), 'course_id' => $introCourseId, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => 10000), 'stripe-intro-lifecycle-' . $label . '-' . $suffix);
    $paid = (new IntroPaymentService())->recordProviderEvent(array(
        'reference' => (string) $obligation['reference'], 'provider_key' => 'stripe',
        'event_reference' => 'evt_Paid' . substr(hash('sha256', $label . $suffix), 0, 20),
        'event_kind' => 'payment_succeeded', 'amount_minor' => 10000, 'currency' => 'AUD',
        'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'test',
    ));
    dzn_checkout_e2e_assert($paid['accepted'] === true, 'The intro lifecycle obligation must settle before dispute events');
    return array('obligation_id' => (int) $obligation['obligation_id'], 'reference' => (string) $obligation['reference']);
};
$sendSignedIntroDispute = static function (string $reference, string $disputeId, string $status, int $amount, string $currency, int $objectCreated, int $eventCreated) use ($intake, $selector, $headersFor, $accountReference): array {
    $body = (string) wp_json_encode(array(
        'id' => 'evt_' . bin2hex(random_bytes(12)), 'type' => 'charge.dispute.closed', 'created' => $eventCreated, 'livemode' => false,
        'data' => array('object' => array(
            'id' => $disputeId, 'object' => 'dispute', 'amount' => $amount, 'currency' => $currency, 'status' => $status,
            'created' => $objectCreated, 'charge' => 'ch_' . bin2hex(random_bytes(12)),
            'metadata' => array('obligation_reference' => $reference, 'provider_account_reference' => $accountReference),
        )),
    ));
    return $intake->receive('stripe', $selector, $body, $headersFor($body));
};
$sendIntroRefund = static function (string $reference, string $refundId, int $amount, string $currency): array {
    return (new IntroPaymentService())->recordProviderEvent(array(
        'reference' => $reference, 'provider_key' => 'stripe', 'event_reference' => 'evt_Refund' . substr(hash('sha256', $refundId), 0, 20),
        'refund_reference' => $refundId, 'event_kind' => 'refund_recorded', 'amount_minor' => $amount,
        'currency' => $currency, 'provider_occurred_at' => gmdate('Y-m-d H:i:s'), 'provider_mode' => 'test',
    ));
};
$introLifeA = $makeIntroLifecycleObligation('wrong-currency-first');
$introLifeAId = $introLifeA['obligation_id'];
$badRevA = $sendSignedIntroDispute($introLifeA['reference'], 'dp_' . bin2hex(random_bytes(12)), 'won', 3000, 'usd', time() - 200, time() - 190);
dzn_checkout_e2e_assert(($badRevA['verification_state'] ?? null) === 'verified' && (int) ($badRevA['status'] ?? 0) === 200, 'The wrong-currency intro reversal webhook must be acknowledged safely');
$badRevEventA = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}intro_payment_events WHERE intro_obligation_id=%d ORDER BY id DESC LIMIT 1", $introLifeAId));
dzn_checkout_e2e_assert($badRevEventA !== null && (string) $badRevEventA->result_state === 'rejected' && (string) $badRevEventA->reason_code === 'intro_payment_currency_mismatch', 'A wrong-currency intro reversal observation must be stored rejected and visible');
$disputeA = 'dp_' . bin2hex(random_bytes(12));
$validLossA = $sendSignedIntroDispute($introLifeA['reference'], $disputeA, 'lost', 3000, 'aud', time() - 180, time() - 170);
dzn_checkout_e2e_assert(($validLossA['verification_state'] ?? null) === 'verified' && (int) ($validLossA['status'] ?? 0) === 200, 'The valid intro loss after a rejected reversal must be acknowledged');
$validLossEventA = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}intro_payment_events WHERE intro_obligation_id=%d ORDER BY id DESC LIMIT 1", $introLifeAId));
dzn_checkout_e2e_assert($validLossEventA !== null && (string) $validLossEventA->result_state === 'accepted' && (string) $validLossEventA->event_kind === 'chargeback_recorded', 'A valid intro loss must remain accepted after an earlier rejected observation');
$overIntroLifeA = $sendIntroRefund($introLifeA['reference'], 're_' . bin2hex(random_bytes(10)), 7001, 'AUD');
dzn_checkout_e2e_assert($overIntroLifeA['accepted'] === false && $overIntroLifeA['reason'] === 'intro_payment_refund_exceeds_amount', 'The rejected observation must not erase the valid loss exposure');
$okIntroLifeA = $sendIntroRefund($introLifeA['reference'], 're_' . bin2hex(random_bytes(10)), 7000, 'AUD');
dzn_checkout_e2e_assert($okIntroLifeA['accepted'] === true, 'A refund within the valid intro loss exposure must remain possible');
$sameTime = time() - 120;
foreach (array('loss-first', 'reversal-first') as $contradictionOrder) {
    $introLife = $makeIntroLifecycleObligation($contradictionOrder);
    $lifeId = $introLife['obligation_id'];
    $disputeId = 'dp_' . bin2hex(random_bytes(12));
    $firstStatus = $contradictionOrder === 'loss-first' ? 'lost' : 'won';
    $secondStatus = $contradictionOrder === 'loss-first' ? 'won' : 'lost';
    $first = $sendSignedIntroDispute($introLife['reference'], $disputeId, $firstStatus, 3000, 'aud', $sameTime, $sameTime);
    $second = $sendSignedIntroDispute($introLife['reference'], $disputeId, $secondStatus, 3000, 'aud', $sameTime, $sameTime);
    dzn_checkout_e2e_assert(($first['verification_state'] ?? null) === 'verified' && ($second['verification_state'] ?? null) === 'verified', 'Both same-timestamp contradictory intro terminal transitions must be acknowledged');
    dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d AND result_state='accepted' AND event_kind IN ('chargeback_recorded','chargeback_reversed')", $lifeId)) === 2, 'Both contradictory same-timestamp terminal transitions must remain visible durable facts');
    $overIntroLife = $sendIntroRefund($introLife['reference'], 're_' . bin2hex(random_bytes(10)), 7001, 'AUD');
    dzn_checkout_e2e_assert($overIntroLife['accepted'] === false && $overIntroLife['reason'] === 'intro_payment_refund_exceeds_amount', 'A same-timestamp contradiction must conservatively retain loss exposure in order: ' . $contradictionOrder);
    $okIntroLife = $sendIntroRefund($introLife['reference'], 're_' . bin2hex(random_bytes(10)), 7000, 'AUD');
    dzn_checkout_e2e_assert($okIntroLife['accepted'] === true, 'A refund within remaining exposure must succeed for same-timestamp contradiction order: ' . $contradictionOrder);
}

$unequalBase = time() - 400;
$unequalLossObj = $unequalBase - 20;
$unequalLossEvent = $unequalBase - 10;
$unequalRevObj = $unequalBase - 40;
$unequalRevEvent = $unequalBase - 30;
foreach (array('rev-first' => array('first' => 'won', 'firstAmount' => 3000, 'firstObj' => $unequalRevObj, 'firstEvent' => $unequalRevEvent, 'second' => 'lost', 'secondAmount' => 6000, 'secondObj' => $unequalLossObj, 'secondEvent' => $unequalLossEvent),
               'loss-first' => array('first' => 'lost', 'firstAmount' => 6000, 'firstObj' => $unequalLossObj, 'firstEvent' => $unequalLossEvent, 'second' => 'won', 'secondAmount' => 3000, 'secondObj' => $unequalRevObj, 'secondEvent' => $unequalRevEvent)) as $orderLabel => $plan) {
    $introUnequal = $makeIntroLifecycleObligation('unequal-' . $orderLabel);
    $disputeUnequal = 'dp_' . bin2hex(random_bytes(12));
    $firstRes = $sendSignedIntroDispute($introUnequal['reference'], $disputeUnequal, (string) $plan['first'], (int) $plan['firstAmount'], 'aud', (int) $plan['firstObj'], (int) $plan['firstEvent']);
    $secondRes = $sendSignedIntroDispute($introUnequal['reference'], $disputeUnequal, (string) $plan['second'], (int) $plan['secondAmount'], 'aud', (int) $plan['secondObj'], (int) $plan['secondEvent']);
    dzn_checkout_e2e_assert(($firstRes['verification_state'] ?? null) === 'verified' && ($secondRes['verification_state'] ?? null) === 'verified', 'Both unequal-amount intro dispute deliveries must be acknowledged');
    $overUnequal = $sendIntroRefund($introUnequal['reference'], 're_' . bin2hex(random_bytes(10)), 4001, 'AUD');
    dzn_checkout_e2e_assert($overUnequal['accepted'] === false && $overUnequal['reason'] === 'intro_payment_refund_exceeds_amount', 'Unequal-amount intro loss/reversal must conservatively expose the 6000 loss independent of delivery order: ' . $orderLabel);
    $okUnequal = $sendIntroRefund($introUnequal['reference'], 're_' . bin2hex(random_bytes(10)), 4000, 'AUD');
    dzn_checkout_e2e_assert($okUnequal['accepted'] === true, 'A refund within the conservatively exposed unequal-amount loss must be accepted: ' . $orderLabel);
}

/* -------------------------------------------------------------------------------------------------
 * [H1-1]/[H1-2]/[H1-3] Webhook receipt hygiene on the real registered route.
 * ------------------------------------------------------------------------------------------------- */
$webhookPath = '/delnavazan-platform/v1/payment-provider-events/stripe/' . $selector;
$receiptsBeforeHygiene = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_receipts");
$eventsBeforeHygiene = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_events");
$decisionsBeforeHygiene = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions");

// A non-POST probe and an unsigned POST never reach the intake, so they write no receipt.
$getRequest = new \WP_REST_Request('GET', $webhookPath);
$getRequest->set_header('content-type', 'application/json');
$getRequest->set_body((string) wp_json_encode(array('id' => 'evt_hygiene_get', 'type' => 'payment_intent.succeeded')));
$getResponse = rest_do_request($getRequest);
dzn_checkout_e2e_assert($getResponse->get_status() === 405, 'A GET probe must be refused with the controlled 405');
$optionsRequest = new \WP_REST_Request('OPTIONS', $webhookPath);
$optionsRequest->set_header('content-type', 'application/json');
$optionsRequest->set_body((string) wp_json_encode(array('id' => 'evt_hygiene_options', 'type' => 'payment_intent.succeeded')));
$optionsResponse = apply_filters('rest_pre_dispatch', null, rest_get_server(), $optionsRequest);
dzn_checkout_e2e_assert($optionsResponse instanceof \WP_REST_Response && $optionsResponse->get_status() === 405, 'An OPTIONS probe must be refused with the controlled 405');
$unsignedRequest = new \WP_REST_Request('POST', $webhookPath);
$unsignedRequest->set_header('content-type', 'application/json');
$unsignedRequest->set_body((string) wp_json_encode(array('id' => 'evt_hygiene_unsigned', 'type' => 'payment_intent.succeeded')));
$unsignedResponse = rest_do_request($unsignedRequest);
dzn_checkout_e2e_assert($unsignedResponse->get_status() === 400, 'An unsigned POST must be refused before the intake');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_receipts") === $receiptsBeforeHygiene, 'GET, OPTIONS and unsigned POST must write no receipt');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_events") === $eventsBeforeHygiene, 'GET, OPTIONS and unsigned POST must write no event');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions") === $decisionsBeforeHygiene, 'GET, OPTIONS and unsigned POST must write no decision');

// A throttled delivery creates no receipt, event, decision, claim or attempt.
$addressLimit = static fn(): int => 2;
$accountLimit = static fn(): int => 2;
add_filter('dzn_payment_webhook_rate_limit', $addressLimit);
add_filter('dzn_payment_webhook_account_rate_limit', $accountLimit);
dzn_checkout_e2e_assert(StripeWebhookRateLimit::limit() === 2 && StripeWebhookRateLimit::accountLimit() === 2, 'The webhook limiter window must be configurable');
StripeWebhookRateLimit::reset();
// A body this suite already processed is replayed so the attributable deliveries converge and cannot
// create new authority while the limiter is being proved.
$signedRequest = static function () use ($webhookPath, $accountMismatchBody, $headersFor): \WP_REST_Response {
    $request = new \WP_REST_Request('POST', $webhookPath);
    $request->set_header('content-type', 'application/json');
    $request->set_header('stripe-signature', (string) ($headersFor($accountMismatchBody)['stripe-signature'] ?? ''));
    $request->set_body($accountMismatchBody);
    return rest_do_request($request);
};
$firstAdmitted = $signedRequest();
$secondAdmitted = $signedRequest();
dzn_checkout_e2e_assert($firstAdmitted->get_status() === 200 && $secondAdmitted->get_status() === 200, 'An attributable delivery inside the window must still verify through the controller: ' . $firstAdmitted->get_status() . '/' . $secondAdmitted->get_status());
$receiptsBeforeThrottle = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_receipts");
$eventsBeforeThrottle = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_events");
$decisionsBeforeThrottle = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions");
$claimsBeforeThrottle = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_decision_claims");
$attemptsBeforeThrottle = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_execution_attempts");
$throttled = $signedRequest();
dzn_checkout_e2e_assert($throttled->get_status() === 429, 'A delivery over the fixed window must be throttled with 429');
$throttledHeaders = $throttled->get_headers();
dzn_checkout_e2e_assert(isset($throttledHeaders['Retry-After']) && (int) $throttledHeaders['Retry-After'] > 0, 'A throttled delivery must name its retry instant');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_receipts") === $receiptsBeforeThrottle, 'A throttled delivery must write no receipt');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_events") === $eventsBeforeThrottle, 'A throttled delivery must write no event');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions") === $decisionsBeforeThrottle, 'A throttled delivery must write no decision');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_decision_claims") === $claimsBeforeThrottle, 'A throttled delivery must write no claim');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_execution_attempts") === $attemptsBeforeThrottle, 'A throttled delivery must write no attempt');
remove_filter('dzn_payment_webhook_rate_limit', $addressLimit);
remove_filter('dzn_payment_webhook_account_rate_limit', $accountLimit);
StripeWebhookRateLimit::reset();

// Retention deletes only old non-authoritative plumbing; authority, recent rows and accepted evidence stay.
$hygieneNow = PaymentExecutionSupport::now();
$hygieneOld = gmdate('Y-m-d H:i:s', strtotime($hygieneNow . ' UTC') - (PaymentEventRetentionService::DEFAULT_RETENTION_DAYS + 10) * 86400);
$hygieneUid = static fn(): string => Identifier::uid();
$hygieneInsert = static function (string $table, array $row) use ($wpdb, $p): int {
    return $wpdb->insert($p . $table, $row) === false ? 0 : (int) $wpdb->insert_id;
};
$hygieneReceipt = static function (string $state, string $receivedAt) use ($hygieneInsert, $hygieneUid): int {
    return $hygieneInsert('payment_provider_event_receipts', array('uid' => $hygieneUid(), 'provider_key' => 'stripe', 'payment_provider_account_id' => null, 'request_digest' => hash('sha256', $hygieneUid()), 'verification_state' => $state, 'body_bytes' => 2, 'received_at' => $receivedAt, 'created_at' => $receivedAt));
};
$hygieneEvent = static function (int $receiptId, string $receivedAt) use ($hygieneInsert, $hygieneUid, $accountId): int {
    return $hygieneInsert('payment_provider_events', array('uid' => $hygieneUid(), 'receipt_id' => $receiptId, 'provider_key' => 'stripe', 'payment_provider_account_id' => $accountId, 'event_reference_digest' => hash('sha256', $hygieneUid()), 'event_fact_digest' => hash('sha256', $hygieneUid()), 'event_type' => 'payment_succeeded', 'raw_type_digest' => hash('sha256', $hygieneUid()), 'payload_digest' => hash('sha256', $hygieneUid()), 'received_at' => $receivedAt, 'created_at' => $receivedAt));
};
$hygieneDecision = static function (int $eventId, string $state, string $at) use ($hygieneInsert, $hygieneUid): int {
    return $hygieneInsert('payment_provider_event_decisions', array('uid' => $hygieneUid(), 'provider_event_id' => $eventId, 'decision_sequence' => 1, 'decision_state' => $state, 'decided_at' => $at, 'recorded_at' => $at, 'created_at' => $at));
};
$hygieneClaim = static function (int $eventId, string $at) use ($hygieneInsert, $hygieneUid): int {
    return $hygieneInsert('payment_provider_event_decision_claims', array('uid' => $hygieneUid(), 'provider_event_id' => $eventId, 'claim_state' => 'settled', 'claim_generation' => 1, 'claim_token_digest' => hash('sha256', $hygieneUid()), 'claimed_at' => $at, 'settled_at' => $at, 'active_claim_slot' => null, 'lease_expires_at' => null, 'created_at' => $at, 'updated_at' => $at));
};
$oldUnusedReceipt = $hygieneReceipt('refused', $hygieneOld);
$oldPlumbingReceipt = $hygieneReceipt('verified', $hygieneOld);
$oldPlumbingEvent = $hygieneEvent($oldPlumbingReceipt, $hygieneOld);
$hygieneClaim($oldPlumbingEvent, $hygieneOld);
$hygieneDecision($oldPlumbingEvent, 'refused', $hygieneOld);
$oldAuthorityReceipt = $hygieneReceipt('verified', $hygieneOld);
$oldAuthorityEvent = $hygieneEvent($oldAuthorityReceipt, $hygieneOld);
$hygieneDecision($oldAuthorityEvent, 'translated', $hygieneOld);
$oldLinkedReceipt = $hygieneReceipt('verified', $hygieneOld);
$oldLinkedEvent = $hygieneEvent($oldLinkedReceipt, $hygieneOld);
$hygieneDecision($oldLinkedEvent, 'refused', $hygieneOld);
$wpdb->update($p . 'payment_provider_event_decisions', array('obligation_id' => $obligationId), array('provider_event_id' => $oldLinkedEvent));
$recentReceipt = $hygieneReceipt('refused', $hygieneNow);
$evidenceBeforePrune = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_payment_evidence");
$settlementsBeforePrune = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements");
$retention = new PaymentEventRetentionService();
$firstPrune = $retention->prune($hygieneNow);
$secondPrune = $retention->prune($hygieneNow);
dzn_checkout_e2e_assert($firstPrune['events'] >= 1 && $firstPrune['decisions'] >= 1 && $firstPrune['claims'] >= 1, 'Retention must delete an old non-authoritative event, its prunable decision and its terminal claim');
dzn_checkout_e2e_assert($firstPrune['receipts'] >= 1 && $secondPrune['receipts'] >= 1, 'Retention must delete old unowned receipts');
$hygieneCount = static fn(string $table, int $id): int => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}{$table} WHERE id=%d", $id));
dzn_checkout_e2e_assert($hygieneCount('payment_provider_event_receipts', $oldUnusedReceipt) === 0, 'An old unowned receipt must be pruned');
dzn_checkout_e2e_assert($hygieneCount('payment_provider_event_receipts', $oldPlumbingReceipt) === 0, 'An old plumbing receipt must be pruned once its event is pruned');
dzn_checkout_e2e_assert($hygieneCount('payment_provider_events', $oldPlumbingEvent) === 0, 'An old non-authoritative event must be pruned');
dzn_checkout_e2e_assert($hygieneCount('payment_provider_events', $oldAuthorityEvent) === 1, 'An event with a translated decision must be retained');
dzn_checkout_e2e_assert($hygieneCount('payment_provider_events', $oldLinkedEvent) === 1, 'A refused decision linked to an obligation is authority and must be retained');
dzn_checkout_e2e_assert($hygieneCount('payment_provider_event_receipts', $recentReceipt) === 1, 'A receipt inside the retention window must be retained');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_payment_evidence") === $evidenceBeforePrune, 'Retention must never delete accepted payment evidence');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements") === $settlementsBeforePrune, 'Retention must never delete a settlement');

// FIN-007: intro payment-unreconciled exception persistence failure must not become a terminal
// refusal hiding captured money; redelivery retries and creates exactly one visible exception.
$fin007Now = gmdate('Y-m-d H:i:s');
$makeFin007Intro = static function (string $label, int $amount = 4000) use ($wpdb, $p, $studentId, $introCourseId, $fixture, $fin007Now): array {
    $suffix = bin2hex(random_bytes(5));
    $wpdb->insert($p . 'booking_requests', array('uid' => Identifier::uid(), 'reference_code' => null, 'student_id' => $studentId, 'requested_instrument_id' => (int) $wpdb->get_var($wpdb->prepare("SELECT instrument_id FROM {$p}courses WHERE id=%d", $introCourseId)), 'selected_intro_course_id' => $introCourseId, 'lifecycle_status' => 'submitted', 'resolution_state' => 'unresolved', 'retention_due_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'version' => 1, 'created_at' => $fin007Now, 'updated_at' => $fin007Now, 'created_by' => 1, 'updated_by' => 1));
    $requestId = (int) $wpdb->insert_id;
    dzn_checkout_e2e_assert($requestId > 0, 'FIN-007 booking request fixture must persist: ' . $label);
    $wpdb->insert($p . 'booking_request_contact_snapshots', array('booking_request_id' => $requestId, 'snapshot_sequence' => 1, 'full_name' => 'FIN-007 intro student', 'email' => 'fin007-' . $suffix . '@example.invalid', 'mobile' => '+61400000000', 'country' => 'AU', 'city' => 'Sydney', 'timezone' => 'Australia/Sydney', 'communication_language' => 'en', 'whatsapp_same_as_mobile' => 1, 'whatsapp_number' => '+61400000000', 'privacy_notice_version' => '1', 'privacy_notice_accepted' => 1, 'privacy_notice_accepted_at' => $fin007Now, 'submission_source' => 'runtime', 'created_at' => $fin007Now));
    $requestedTimeId = 950000000 + random_int(1, 39999999);
    $wpdb->insert($p . 'booking_request_teacher_deliveries', array('uid' => Identifier::uid(), 'booking_request_id' => $requestId, 'requested_time_id' => $requestedTimeId, 'teacher_id' => (int) ($fixture['teachers'][0] ?? 1), 'state' => 'accepting', 'match_strength' => 'strong', 'created_at' => $fin007Now, 'updated_at' => $fin007Now));
    $deliveryId = (int) $wpdb->insert_id;
    $wpdb->insert($p . 'booking_request_confirmations', array('uid' => Identifier::uid(), 'delivery_id' => $deliveryId, 'booking_request_id' => $requestId, 'requested_time_id' => 0, 'teacher_id' => (int) ($fixture['teachers'][0] ?? 1), 'connection_id' => 0, 'state' => 'awaiting_payment', 'version' => 1, 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 86400), 'ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 88200), 'schedule_timezone' => 'Australia/Sydney', 'local_wall_date' => gmdate('Y-m-d', time() + 86400), 'local_wall_time' => '10:00:00', 'provider_code' => 'google_calendar', 'provider_event_digest' => null, 'failure_reason_code' => null, 'attempt_count' => 0, 'next_attempt_at' => $fin007Now, 'confirmed_at' => null, 'created_at' => $fin007Now, 'created_by' => 1, 'updated_at' => $fin007Now, 'updated_by' => 1));
    $confirmationId = (int) $wpdb->insert_id;
    dzn_checkout_e2e_assert($confirmationId > 0, 'FIN-007 confirmation fixture must persist: ' . $label);
    $obligation = (new IntroPaymentService())->ensureObligation(array('booking_request_id' => $requestId, 'confirmation_id' => $confirmationId, 'student_id' => $studentId, 'teacher_id' => (int) ($fixture['teachers'][0] ?? 1), 'course_id' => $introCourseId, 'region_code' => 'AU', 'currency' => 'AUD', 'amount_minor' => $amount), 'fin007-' . $label . '-' . $suffix);
    return array('obligation_id' => (int) $obligation['obligation_id'], 'reference' => (string) $obligation['reference'], 'request_id' => $requestId, 'confirmation_id' => $confirmationId, 'amount' => $amount);
};
$fin007Trigger = static function () use ($wpdb, $p): void {
    $wpdb->query('DROP TRIGGER IF EXISTS dzn_e2e_fail_intro_exception');
    $old = $wpdb->suppress_errors(true);
    $made = $wpdb->query("CREATE TRIGGER dzn_e2e_fail_intro_exception BEFORE INSERT ON {$p}operational_exceptions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected_intro_exception_failure'");
    $wpdb->suppress_errors($old);
    dzn_checkout_e2e_assert($made !== false, 'FIN-007 operational-exception failure trigger must install');
};
$fin007DropTrigger = static function () use ($wpdb): void { $wpdb->query('DROP TRIGGER IF EXISTS dzn_e2e_fail_intro_exception'); };

// A late capture on a cancelled intro is rejected; its finance exception write fails once, then redelivery recovers.
$fin007Late = $makeFin007Intro('late-capture', 4000);
(new IntroPaymentService())->closeForBookingClosureWithinTransaction((int) $fin007Late['request_id'], 'intro_booking_cancelled', $fin007Now);
$fin007LateEventId = 'evt_Fin007Late' . bin2hex(random_bytes(8));
$fin007LateBody = (string) wp_json_encode(array(
    'id' => $fin007LateEventId, 'type' => 'checkout.session.completed', 'created' => time(), 'livemode' => false,
    'data' => array('object' => array(
        'object' => 'checkout.session', 'id' => 'cs_test_fin007' . bin2hex(random_bytes(8)), 'livemode' => false, 'status' => 'complete', 'mode' => 'payment', 'payment_status' => 'paid',
        'amount_total' => 4000, 'currency' => 'aud',
        'metadata' => array('obligation_reference' => (string) $fin007Late['reference'], 'checkout_attempt_uid' => 'fin007' . bin2hex(random_bytes(8)), 'provider_account_reference' => $accountReference),
    )),
));
$fin007Trigger();
$fin007Suppress = $wpdb->suppress_errors(true);
$fin007FirstFailure = null;
try { $intake->receive('stripe', $selector, $fin007LateBody, $headersFor($fin007LateBody)); }
catch (\RuntimeException $error) { $fin007FirstFailure = $error->getMessage(); }
finally { $wpdb->suppress_errors($fin007Suppress); $fin007DropTrigger(); }
dzn_checkout_e2e_assert($fin007FirstFailure === 'intro_payment_unreconciled_exception_failed', 'A failed late-capture finance exception write must fail the delivery instead of returning a terminal refusal');
$fin007LateObligation = $wpdb->get_row($wpdb->prepare("SELECT state FROM {$p}intro_payment_obligations WHERE id=%d", (int) $fin007Late['obligation_id']));
dzn_checkout_e2e_assert($fin007LateObligation !== null && (string) $fin007LateObligation->state === 'cancelled', 'A failed late-capture exception must never reactivate or settle the cancelled obligation');
$fin007LateEvents = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d AND result_state='rejected'", (int) $fin007Late['obligation_id']));
$fin007LateEventRow = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$p}payment_provider_events WHERE provider_key='stripe' AND event_reference_digest=%s", PaymentExecutionIdempotency::eventReference($fin007LateEventId)));
dzn_checkout_e2e_assert($fin007LateEvents === 1 && $fin007LateEventRow !== null, 'The rejected late-capture fact and owed decision event must remain recorded');
$fin007LateDecisions = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payment_provider_event_decisions WHERE provider_event_id=%d", (int) $fin007LateEventRow->id));
dzn_checkout_e2e_assert($fin007LateDecisions === 0, 'A failed finance exception must not leave a terminal decision that blocks redelivery recovery');
$fin007Recovery = $intake->receive('stripe', $selector, $fin007LateBody, $headersFor($fin007LateBody));
dzn_checkout_e2e_assert(($fin007Recovery['verification_state'] ?? null) === 'verified' && (int) ($fin007Recovery['status'] ?? 0) === 200, 'Redelivery after exception write recovery must verify and converge');
$fin007ExceptionCount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}operational_exceptions WHERE entity_type='booking_request' AND entity_id=%d AND error_code='intro_payment_state_conflict' AND status='open'", (int) $fin007Late['request_id']));
dzn_checkout_e2e_assert($fin007ExceptionCount === 1, 'Recovered late-capture redelivery must create exactly one open finance exception');
$fin007LateEventsAfter = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $fin007Late['obligation_id']));
$intake->receive('stripe', $selector, $fin007LateBody, $headersFor($fin007LateBody));
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $fin007Late['obligation_id'])) === $fin007LateEventsAfter
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}operational_exceptions WHERE entity_type='booking_request' AND entity_id=%d AND error_code='intro_payment_state_conflict' AND status='open'", (int) $fin007Late['request_id'])) === 1,
    'Further redelivery must converge on one rejected event and one open finance exception');

// Paid-before-closure exception persistence failure propagates; retrying the closure records one exception without rewriting paid history.
$fin007Paid = $makeFin007Intro('paid-before-closure', 4000);
$fin007PaidResult = (new IntroPaymentService())->recordProviderEvent(array(
    'reference' => (string) $fin007Paid['reference'], 'provider_key' => 'stripe',
    'event_reference' => 'evt_Fin007Paid' . bin2hex(random_bytes(8)), 'event_kind' => 'payment_succeeded',
    'amount_minor' => 4000, 'currency' => 'AUD', 'provider_occurred_at' => $fin007Now, 'provider_mode' => 'test',
));
dzn_checkout_e2e_assert(($fin007PaidResult['accepted'] ?? false) === true, 'FIN-007 paid-before-closure fixture must settle the intro obligation');
$fin007Trigger();
$fin007ClosureFailure = null;
$fin007Suppress = $wpdb->suppress_errors(true);
try { (new IntroPaymentService())->closeForBookingClosureWithinTransaction((int) $fin007Paid['request_id'], 'intro_booking_cancelled', $fin007Now); }
catch (\RuntimeException $error) { $fin007ClosureFailure = $error->getMessage(); }
finally { $wpdb->suppress_errors($fin007Suppress); $fin007DropTrigger(); }
dzn_checkout_e2e_assert($fin007ClosureFailure === 'intro_payment_unreconciled_exception_failed', 'A paid-before-closure exception persistence failure must propagate');
dzn_checkout_e2e_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}intro_payment_obligations WHERE id=%d", (int) $fin007Paid['obligation_id'])) === 'paid', 'Failed closure exception must keep paid financial history unchanged');
$fin007Closed = (new IntroPaymentService())->closeForBookingClosureWithinTransaction((int) $fin007Paid['request_id'], 'intro_booking_cancelled', $fin007Now);
dzn_checkout_e2e_assert(($fin007Closed['paid'] ?? false) === true && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}operational_exceptions WHERE entity_type='booking_request' AND entity_id=%d AND error_code='intro_payment_state_conflict' AND status='open'", (int) $fin007Paid['request_id'])) === 1,
    'Retried paid-before-closure must record exactly one finance exception and keep the paid obligation');

// Deferred refund exception persistence failure also propagates and recovers idempotently.
$fin007Deferred = $makeFin007Intro('deferred-refund', 4000);
$fin007DeferredEventId = 'evt_Fin007Deferred' . bin2hex(random_bytes(8));
$fin007DeferredPayload = array(
    'reference' => (string) $fin007Deferred['reference'], 'provider_key' => 'stripe', 'event_reference' => $fin007DeferredEventId,
    'refund_reference' => 're_Fin007Deferred' . bin2hex(random_bytes(8)), 'event_kind' => 'refund_recorded',
    'amount_minor' => 1000, 'currency' => 'AUD', 'provider_occurred_at' => $fin007Now, 'provider_mode' => 'test',
);
$fin007Trigger();
$fin007DeferredFailure = null;
$fin007Suppress = $wpdb->suppress_errors(true);
try { (new IntroPaymentService())->recordProviderEvent($fin007DeferredPayload); }
catch (\RuntimeException $error) { $fin007DeferredFailure = $error->getMessage(); }
finally { $wpdb->suppress_errors($fin007Suppress); $fin007DropTrigger(); }
dzn_checkout_e2e_assert($fin007DeferredFailure === 'intro_payment_unreconciled_exception_failed', 'A deferred-refund exception persistence failure must propagate');
$fin007DeferredRetry = (new IntroPaymentService())->recordProviderEvent($fin007DeferredPayload);
dzn_checkout_e2e_assert(($fin007DeferredRetry['idempotent'] ?? false) === true && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}operational_exceptions WHERE entity_type='booking_request' AND entity_id=%d AND error_code='intro_payment_refund_awaiting_settlement' AND status='open'", (int) $fin007Deferred['request_id'])) === 1,
    'Deferred refund retry must converge on one resting finance exception');

// FIN-007 follow-up: multiple rejected deferred-refund reconciliations are committed with the
// payment; a failed exception write must retry every rejected row on redelivery.
$fin007Multi = $makeFin007Intro('deferred-reconcile-multi', 4000);
$wpdb->update($p . 'booking_request_confirmations', array('state' => 'confirmed'), array('id' => (int) $fin007Multi['confirmation_id']));
for ($multiIndex = 1; $multiIndex <= 3; $multiIndex++) {
    $multiDeferredPayload = array(
        'reference' => (string) $fin007Multi['reference'], 'provider_key' => 'stripe',
        'event_reference' => 'evt_Fin007MultiDeferred' . $multiIndex . bin2hex(random_bytes(6)),
        'refund_reference' => 're_Fin007MultiRefund' . $multiIndex . bin2hex(random_bytes(6)),
        'event_kind' => 'refund_recorded', 'amount_minor' => 3000, 'currency' => 'AUD',
        'provider_occurred_at' => $fin007Now, 'provider_mode' => 'test',
    );
    $multiDeferred = (new IntroPaymentService())->recordProviderEvent($multiDeferredPayload);
    dzn_checkout_e2e_assert(($multiDeferred['accepted'] ?? false) === true && ($multiDeferred['reason'] ?? null) === 'refund_awaiting_settlement',
        'Each FIN-007 pre-settlement refund must remain deferred');
}
$fin007MultiPaidPayload = array(
    'reference' => (string) $fin007Multi['reference'], 'provider_key' => 'stripe',
    'event_reference' => 'evt_Fin007MultiPaid' . bin2hex(random_bytes(8)),
    'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD',
    'provider_occurred_at' => $fin007Now, 'provider_mode' => 'test',
);
$fin007Trigger();
$fin007MultiFailure = null;
$fin007Suppress = $wpdb->suppress_errors(true);
try { (new IntroPaymentService())->recordProviderEvent($fin007MultiPaidPayload); }
catch (\RuntimeException $error) { $fin007MultiFailure = $error->getMessage(); }
finally { $wpdb->suppress_errors($fin007Suppress); $fin007DropTrigger(); }
dzn_checkout_e2e_assert($fin007MultiFailure === 'intro_payment_unreconciled_exception_failed', 'A failed deferred-reconciliation exception write must fail the payment decision');
$fin007MultiObligation = $wpdb->get_row($wpdb->prepare("SELECT state,refunded_amount_minor FROM {$p}intro_payment_obligations WHERE id=%d", (int) $fin007Multi['obligation_id']));
dzn_checkout_e2e_assert($fin007MultiObligation !== null && (string) $fin007MultiObligation->state === 'paid' && (int) $fin007MultiObligation->refunded_amount_minor === 3000,
    'The accepted payment and first reconciled refund must remain committed after the exception failure');
$fin007MultiRejected = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d AND event_kind='refund_recorded' AND result_state='rejected'", (int) $fin007Multi['obligation_id']));
dzn_checkout_e2e_assert($fin007MultiRejected === 2, 'Both rejected deferred-refund reconciliation facts must remain recorded');
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}operational_exceptions WHERE entity_type='booking_request' AND entity_id=%d AND error_code='intro_payment_refund_exceeds_amount' AND status='open'", (int) $fin007Multi['request_id'])) === 0,
    'A failed reconciliation exception write must leave no claimed open exception');
$fin007MultiEventsBeforeRetry = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $fin007Multi['obligation_id']));
$fin007MultiRetry = (new IntroPaymentService())->recordProviderEvent($fin007MultiPaidPayload);
dzn_checkout_e2e_assert(($fin007MultiRetry['idempotent'] ?? false) === true
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $fin007Multi['obligation_id'])) === $fin007MultiEventsBeforeRetry
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}operational_exceptions WHERE entity_type='booking_request' AND entity_id=%d AND error_code='intro_payment_refund_exceeds_amount' AND status='open'", (int) $fin007Multi['request_id'])) === 1,
    'Payment redelivery must retry every rejected reconciliation row and converge on one open exception');

// FIN-007 follow-up: if the obligation becomes refunded before payment redelivery, redelivery
// must still retry the committed rejected reconciliation exception instead of skipping it.
$fin007Refunded = $makeFin007Intro('deferred-reconcile-refunded', 4000);
$wpdb->update($p . 'booking_request_confirmations', array('state' => 'confirmed'), array('id' => (int) $fin007Refunded['confirmation_id']));
foreach (array(1, 2) as $refundedIndex) {
    $refundedDeferred = (new IntroPaymentService())->recordProviderEvent(array(
        'reference' => (string) $fin007Refunded['reference'], 'provider_key' => 'stripe',
        'event_reference' => 'evt_Fin007RefundedDeferred' . $refundedIndex . bin2hex(random_bytes(6)),
        'refund_reference' => 're_Fin007RefundedDeferred' . $refundedIndex . bin2hex(random_bytes(6)),
        'event_kind' => 'refund_recorded', 'amount_minor' => 3000, 'currency' => 'AUD',
        'provider_occurred_at' => $fin007Now, 'provider_mode' => 'test',
    ));
    dzn_checkout_e2e_assert(($refundedDeferred['accepted'] ?? false) === true && ($refundedDeferred['reason'] ?? null) === 'refund_awaiting_settlement',
        'Each refunded-state FIN-007 pre-settlement refund must remain deferred');
}
$fin007RefundedPaidPayload = array(
    'reference' => (string) $fin007Refunded['reference'], 'provider_key' => 'stripe',
    'event_reference' => 'evt_Fin007RefundedPaid' . bin2hex(random_bytes(8)),
    'event_kind' => 'payment_succeeded', 'amount_minor' => 4000, 'currency' => 'AUD',
    'provider_occurred_at' => $fin007Now, 'provider_mode' => 'test',
);
$fin007Trigger();
$fin007RefundedFailure = null;
$fin007Suppress = $wpdb->suppress_errors(true);
try { (new IntroPaymentService())->recordProviderEvent($fin007RefundedPaidPayload); }
catch (\RuntimeException $error) { $fin007RefundedFailure = $error->getMessage(); }
finally { $wpdb->suppress_errors($fin007Suppress); $fin007DropTrigger(); }
dzn_checkout_e2e_assert($fin007RefundedFailure === 'intro_payment_unreconciled_exception_failed', 'The refunded-state reconciliation fixture must fail its exception write after commit');
$fin007Remaining = (new IntroPaymentService())->recordProviderEvent(array(
    'reference' => (string) $fin007Refunded['reference'], 'provider_key' => 'stripe',
    'event_reference' => 'evt_Fin007RefundedRemaining' . bin2hex(random_bytes(8)),
    'refund_reference' => 're_Fin007RefundedRemaining' . bin2hex(random_bytes(8)),
    'event_kind' => 'refund_recorded', 'amount_minor' => 1000, 'currency' => 'AUD',
    'provider_occurred_at' => $fin007Now, 'provider_mode' => 'test',
));
dzn_checkout_e2e_assert(($fin007Remaining['accepted'] ?? false) === true
    && (string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}intro_payment_obligations WHERE id=%d", (int) $fin007Refunded['obligation_id'])) === 'refunded',
    'The remaining accepted refund must move the obligation to refunded before payment redelivery');
$fin007RefundedEventsBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $fin007Refunded['obligation_id']));
$fin007RefundedRetry = (new IntroPaymentService())->recordProviderEvent($fin007RefundedPaidPayload);
dzn_checkout_e2e_assert(($fin007RefundedRetry['idempotent'] ?? false) === true
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $fin007Refunded['obligation_id'])) === $fin007RefundedEventsBefore
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}operational_exceptions WHERE entity_type='booking_request' AND entity_id=%d AND error_code='intro_payment_refund_exceeds_amount' AND status='open'", (int) $fin007Refunded['request_id'])) === 1,
    'Payment redelivery in refunded state must retry the rejected reconciliation exception with no new events');

// FIN-007 follow-up: manual settlement on a cancelled confirmation records the captured-payment
// exception atomically; a failed exception write rolls back payment/command so retry converges.
$fin007Manual = $makeFin007Intro('manual-closed', 4000);
$wpdb->update($p . 'booking_request_confirmations', array('state' => 'cancelled', 'failure_reason_code' => 'cancelled_before_manual'), array('id' => (int) $fin007Manual['confirmation_id']));
$fin007ManualUid = (string) $wpdb->get_var($wpdb->prepare("SELECT uid FROM {$p}intro_payment_obligations WHERE id=%d", (int) $fin007Manual['obligation_id']));
$fin007ManualKey = 'fin007-manual-' . bin2hex(random_bytes(8));
$fin007ManualKeyDigest = hash('sha256', 'dzn-intro-manual-settlement:' . $fin007ManualKey);
$fin007Trigger();
$fin007ManualFailure = null;
$fin007Suppress = $wpdb->suppress_errors(true);
try { (new IntroPaymentService())->recordManualSettlement($fin007ManualUid, array('evidence_reference' => 'fin007-manual-closed-evidence', 'provider_occurred_at' => $fin007Now), $fin007ManualKey); }
catch (\RuntimeException $error) { $fin007ManualFailure = $error->getMessage(); }
finally { $wpdb->suppress_errors($fin007Suppress); $fin007DropTrigger(); }
dzn_checkout_e2e_assert($fin007ManualFailure === 'intro_payment_unreconciled_exception_failed', 'A failed captured-on-closed-booking exception write must propagate from manual settlement');
dzn_checkout_e2e_assert((string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}intro_payment_obligations WHERE id=%d", (int) $fin007Manual['obligation_id'])) === 'pending'
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $fin007Manual['obligation_id'])) === 0
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_commands WHERE command_key_digest=%s", $fin007ManualKeyDigest)) === 0
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}operational_exceptions WHERE entity_type='booking_request' AND entity_id=%d AND error_code='intro_payment_state_conflict' AND status='open'", (int) $fin007Manual['request_id'])) === 0,
    'Failed manual-settlement exception write must roll back the paid obligation, event and command');
$fin007ManualRetry = (new IntroPaymentService())->recordManualSettlement($fin007ManualUid, array('evidence_reference' => 'fin007-manual-closed-evidence', 'provider_occurred_at' => $fin007Now), $fin007ManualKey);
dzn_checkout_e2e_assert(($fin007ManualRetry['accepted'] ?? false) === true && ($fin007ManualRetry['manual'] ?? false) === true
    && (string) $wpdb->get_var($wpdb->prepare("SELECT state FROM {$p}intro_payment_obligations WHERE id=%d", (int) $fin007Manual['obligation_id'])) === 'paid'
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}operational_exceptions WHERE entity_type='booking_request' AND entity_id=%d AND error_code='intro_payment_state_conflict' AND status='open'", (int) $fin007Manual['request_id'])) === 1,
    'Retried manual settlement on a cancelled confirmation must commit paid evidence with exactly one open finance exception');
$fin007ManualReplay = (new IntroPaymentService())->recordManualSettlement($fin007ManualUid, array('evidence_reference' => 'fin007-manual-closed-evidence', 'provider_occurred_at' => $fin007Now), $fin007ManualKey);
dzn_checkout_e2e_assert(($fin007ManualReplay['idempotent'] ?? false) === true && ($fin007ManualReplay['accepted'] ?? false) === true
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}intro_payment_events WHERE intro_obligation_id=%d", (int) $fin007Manual['obligation_id'])) === 1
    && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}operational_exceptions WHERE entity_type='booking_request' AND entity_id=%d AND error_code='intro_payment_state_conflict' AND status='open'", (int) $fin007Manual['request_id'])) === 1,
    'Replayed manual settlement must remain idempotent with one event and one open finance exception');

echo "stripe-checkout-test-mode-e2e-runtime: OK\n";
