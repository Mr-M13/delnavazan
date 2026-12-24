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

use Delnavazan\Platform\Core\Application\Checkout\{CheckoutRequest, CheckoutSessionReferenceService, StudentCheckoutReturnReadService, StudentCommercialCheckoutReadService, StripeCheckoutReconciliationService};
use Delnavazan\Platform\Core\Application\PaymentExecution\{PaymentEventIntakeService, PaymentExecutionIdempotency, PaymentExecutionRule, PaymentExecutionSupport, PaymentProviderAccountService, PaymentProviderRegistry, PaymentSecretVault, StripeTestConfigurationService, StripeTestModeReadinessService};
use Delnavazan\Platform\Core\Application\Finance\Intro\{IntroCheckoutInitiationService,IntroPaymentService};
use Delnavazan\Platform\Core\Infrastructure\Migration\Migrator;
use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Integrations\Payment\Stripe\{StripeCheckoutAdapter, StripeVaultCheckoutCredentialSource, StripeWebhookRateLimit};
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
$dispute = $intake->receive('stripe', $selector, $disputeBody, $headersFor($disputeBody));
dzn_checkout_e2e_assert(($dispute['verification_state'] ?? null) === 'verified' && (int) ($dispute['status'] ?? 0) === 200, 'A verified dispute must be accepted');
dzn_checkout_e2e_assert((int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_payment_evidence WHERE evidence_kind='chargeback'") === $chargebackBefore + 1, 'A verified dispute must record one chargeback evidence row');
$disputeCase = $wpdb->get_row("SELECT * FROM {$p}refund_review_cases WHERE kind='chargeback' ORDER BY id DESC LIMIT 1");
dzn_checkout_e2e_assert($disputeCase !== null && (string) $disputeCase->state === 'review_required' && (int) $disputeCase->amount_minor === $refundAmount, 'A verified dispute must open and route one chargeback review case');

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
$introBody = (string) wp_json_encode(array(
    'id' => 'evt_IntroWebhook' . bin2hex(random_bytes(6)), 'type' => 'checkout.session.completed', 'created' => time(),
    'data' => array('object' => array(
        'object' => 'checkout.session', 'id' => $introSessionReference, 'livemode' => false, 'status' => 'complete', 'mode' => 'payment', 'payment_status' => 'paid',
        'amount_total' => 1000, 'currency' => 'aud',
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

/* -------------------------------------------------------------------------------------------------
 * Reconciliation round-trip: drive the real StripeCheckoutReconciliationService from a test-mode
 * Checkout through settlement and funding on the SAME attempt, then replay to prove it does not
 * settle or fund twice. A second (unsettled) scenario is used because the primary offer's single
 * obligation is already settled by the signed webhook above.
 * ------------------------------------------------------------------------------------------------- */
wp_set_current_user(1);
$reconcileScenario = dzn_r1_fix_scenario($fixture['sources'][1], 'checkout-e2e-reconcile', 2);
dzn_r1_fix_activate_enrolment((int) $reconcileScenario['enrolment_id'], 'checkout-e2e-reconcile');
$reconcileProductId = dzn_r1_fix_product($reconcileScenario['course_id'], 'AU', 25000, 'checkout-e2e-reconcile');
$reconcileOffer = dzn_r1_fix_offer($reconcileScenario, $reconcileProductId, 'full', 'checkout-e2e-reconcile');
$reconcileObligation = dzn_r1_fix_obligation($reconcileOffer, 1);
$reconcileObligationId = (int) $reconcileObligation['obligation_id'];
$reconcileStudentId = (int) $reconcileScenario['student_id'];
$reconcileObligationReference = (string) $reconcileOffer['offer_uid'] . ':1';

$reconcileAttemptUid = Identifier::uid();
$reconcileSessionReference = 'cs_test_' . bin2hex(random_bytes(16));
$reconcileRequest = new CheckoutRequest($reconcileStudentId, (int) $reconcileOffer['offer_id'], $reconcileObligationId, (int) $reconcileObligation['amount_minor'], (string) $reconcileOffer['currency'], $reconcileObligationReference, hash('sha256', 'checkout-e2e-reconcile:' . $reconcileAttemptUid), $reconcileAttemptUid);

$reconcileCreateHttp = static function (string $url, array $options) use ($reconcileSessionReference, $reconcileObligation, $reconcileOffer): array {
    $metadata = array();
    foreach ((array) ($options['body'] ?? array()) as $key => $value) {
        if (str_starts_with((string) $key, 'metadata[')) $metadata[substr((string) $key, 9, -1)] = (string) $value;
    }
    $session = array(
        'id' => $reconcileSessionReference, 'object' => 'checkout.session', 'mode' => 'payment', 'status' => 'open', 'livemode' => false,
        'url' => 'https://checkout.stripe.com/c/pay/' . $reconcileSessionReference, 'expires_at' => time() + 1800,
        'amount_total' => (int) $reconcileObligation['amount_minor'], 'currency' => strtolower((string) $reconcileOffer['currency']),
        'metadata' => $metadata,
    );
    return array('headers' => array(), 'body' => wp_json_encode($session), 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
};
$reconcileCreateAdapter = new StripeCheckoutAdapter(null, $reconcileCreateHttp);
$reconcileCreated = $reconcileCreateAdapter->create($reconcileRequest);
dzn_checkout_e2e_assert(($reconcileCreated['state'] ?? null) === 'open', 'reconciliation must first create its hosted test session');

$reconcileNow = gmdate('Y-m-d H:i:s');
dzn_checkout_e2e_assert($wpdb->insert($p . 'checkout_sessions', array(
    'uid' => $reconcileAttemptUid, 'student_id' => $reconcileStudentId, 'offer_id' => (int) $reconcileOffer['offer_id'], 'obligation_id' => $reconcileObligationId,
    'amount_minor' => (int) $reconcileObligation['amount_minor'], 'currency' => (string) $reconcileOffer['currency'], 'state' => 'open', 'active_slot' => 1,
    'request_key_digest' => hash('sha256', $reconcileRequest->idempotencyKey()), 'provider_key' => 'stripe',
    'provider_reference_digest' => PaymentExecutionIdempotency::reference($reconcileSessionReference), 'created_at' => $reconcileNow, 'created_by' => 1,
    'expires_at' => gmdate('Y-m-d H:i:s', time() + 1800), 'closed_at' => null, 'close_reason' => null,
)) === 1, 'reconciliation checkout attempt could not be persisted');
$reconcileSessionId = (int) $wpdb->insert_id;
(new CheckoutSessionReferenceService())->record($reconcileSessionId, $reconcileSessionReference, 'https://checkout.stripe.com/c/pay/' . $reconcileSessionReference, 1, $reconcileNow);

// Reconcile against a complete-and-paid Stripe retrieve plus a matching completion event.
$reconcileEventId = 'evt_' . bin2hex(random_bytes(16));
$reconcileCompleteSession = array(
    'id' => $reconcileSessionReference, 'object' => 'checkout.session', 'mode' => 'payment', 'status' => 'complete', 'livemode' => false,
    'payment_status' => 'paid',
    'amount_total' => (int) $reconcileObligation['amount_minor'], 'currency' => strtolower((string) $reconcileOffer['currency']),
    'created' => time(),
    'metadata' => array('obligation_reference' => $reconcileObligationReference, 'checkout_attempt_uid' => $reconcileAttemptUid, 'provider_account_reference' => $accountReference),
);
$reconcileCompleteEvent = array('id' => $reconcileEventId, 'type' => 'checkout.session.completed', 'livemode' => false, 'created' => time(), 'data' => array('object' => $reconcileCompleteSession));
$reconcileHttp = static function (string $url, array $options) use ($reconcileCompleteSession, $reconcileCompleteEvent): array {
    $body = str_contains($url, '/v1/events') ? wp_json_encode(array('data' => array($reconcileCompleteEvent), 'has_more' => false)) : wp_json_encode($reconcileCompleteSession);
    return array('headers' => array(), 'body' => $body, 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => null);
};
$reconcileStripe = new StripeCheckoutAdapter(null, $reconcileHttp);
$reconciled = (new StripeCheckoutReconciliationService(stripe: $reconcileStripe))->reconcile(array('attempt_uid' => $reconcileAttemptUid));
dzn_checkout_e2e_assert(($reconciled['state'] ?? null) === 'settled', 'reconciliation must settle the checkout: ' . (string) ($reconciled['reason_code'] ?? ''));
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", $reconcileObligationId)) === 1, 'reconciliation must settle the obligation exactly once');

// Replaying the SAME attempt must converge idempotently — no second settlement or funding.
$reconciledReplay = (new StripeCheckoutReconciliationService(stripe: $reconcileStripe))->reconcile(array('attempt_uid' => $reconcileAttemptUid));
dzn_checkout_e2e_assert(($reconciledReplay['state'] ?? null) === 'settled', 'reconciliation replay must settle: ' . (string) ($reconciledReplay['reason_code'] ?? ''));
dzn_checkout_e2e_assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}commercial_obligation_settlements WHERE obligation_id=%d", $reconcileObligationId)) === 1, 'reconciliation replay must not double-settle');

echo "stripe-checkout-test-mode-e2e-runtime: OK\n";
