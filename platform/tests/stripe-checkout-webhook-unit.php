<?php
declare(strict_types=1);

function wp_salt(string $scheme = 'auth'): string { return 'stripe-checkout-webhook-unit-test-salt-long-enough'; }
require_once __DIR__ . '/../src/Core/Application/PaymentExecution/PaymentExecutionIdempotency.php';
require_once __DIR__ . '/../src/Core/Application/PaymentExecution/ProviderVerificationContext.php';
require_once __DIR__ . '/../src/Core/Application/PaymentExecution/ProviderEventEnvelope.php';
require_once __DIR__ . '/../src/Core/Application/PaymentExecution/ProviderEventTranslator.php';
require_once __DIR__ . '/../src/Core/Application/PaymentExecution/SignatureVerdict.php';
require_once __DIR__ . '/../src/Core/Application/PaymentExecution/PaymentExecutionRule.php';
require_once __DIR__ . '/../src/Core/Application/PaymentExecution/StripeProviderMode.php';
require_once __DIR__ . '/../src/Integrations/Payment/Stripe/StripeSignatureVerifier.php';
require_once __DIR__ . '/../src/Integrations/Payment/Stripe/StripeEventTranslator.php';
require_once __DIR__ . '/../src/Integrations/Payment/Stripe/StripeWebhookRateLimit.php';

use Delnavazan\Platform\Integrations\Payment\Stripe\StripeWebhookRateLimit;

function checkout_webhook_assert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$verifier = (new ReflectionClass(\Delnavazan\Platform\Integrations\Payment\Stripe\StripeSignatureVerifier::class))->newInstanceWithoutConstructor();
$translator = new \Delnavazan\Platform\Integrations\Payment\Stripe\StripeEventTranslator($verifier);
$context = new \Delnavazan\Platform\Core\Application\PaymentExecution\ProviderVerificationContext('stripe', 7, 'test', 'key-v1');
$base = array(
    'id' => 'evt_checkout_123', 'type' => 'checkout.session.completed', 'created' => 1791000000,
    'data' => array('object' => array(
        'object' => 'checkout.session', 'id' => 'cs_test_Session123', 'livemode' => false, 'status' => 'complete',
        'mode' => 'payment', 'payment_status' => 'paid', 'amount_total' => 2800, 'currency' => 'eur',
        'metadata' => array('obligation_reference' => '01ABCDEFGHJKMNPQRSTVWXYZ12:1', 'provider_account_reference' => 'dzn-test-1'),
    )),
);
$envelopes = $translator->translate(json_encode($base), array(), $context, gmdate('Y-m-d H:i:s'));
checkout_webhook_assert(count($envelopes) === 1, 'Paid Checkout Session did not produce a normalized event');
$event = $envelopes[0];
checkout_webhook_assert($event->eventType() === 'payment_succeeded', 'Paid Checkout Session was not classified as success');
checkout_webhook_assert($event->providerObjectReference() === 'cs_test_Session123', 'Checkout Session identity was not retained for exact local correlation');
checkout_webhook_assert($event->amountMinor() === 2800 && $event->currency() === 'EUR', 'Checkout amount/currency were not carried as provider facts');
checkout_webhook_assert($event->obligationReference() === '01ABCDEFGHJKMNPQRSTVWXYZ12:1', 'Opaque obligation correlation metadata was not carried');

$base['data']['object']['payment_status'] = 'unpaid';
$unpaid = $translator->translate(json_encode($base), array(), $context, gmdate('Y-m-d H:i:s'));
checkout_webhook_assert(count($unpaid) === 1 && $unpaid[0]->eventType() === 'payment_requires_action', 'Unpaid Checkout completion must remain a non-settling attempt');

$base['type'] = 'checkout.session.async_payment_succeeded';
$base['data']['object']['payment_status'] = 'paid';
$asyncPaid = $translator->translate(json_encode($base), array(), $context, gmdate('Y-m-d H:i:s'));
checkout_webhook_assert(count($asyncPaid) === 1 && $asyncPaid[0]->eventType() === 'payment_succeeded', 'Verified asynchronous paid Checkout Session was not recognized');

$base['data']['object']['livemode'] = true;
checkout_webhook_assert($translator->translate(json_encode($base), array(), $context, gmdate('Y-m-d H:i:s')) === array(), 'Live-mode Checkout Session must not enter the test Checkout evidence path');
$base['data']['object']['livemode'] = false;
$base['data']['object']['id'] = 'cs_live_LiveSession123';
checkout_webhook_assert($translator->translate(json_encode($base), array(), $context, gmdate('Y-m-d H:i:s')) === array(), 'Live Checkout Session identity must not enter the test Checkout evidence path');

$liveContext = new \Delnavazan\Platform\Core\Application\PaymentExecution\ProviderVerificationContext('stripe', 8, 'live', 'key-v1');
$liveBase = $base;
$liveBase['id'] = 'evt_checkout_live_123';
$liveBase['livemode'] = true;
$liveBase['data']['object']['id'] = 'cs_live_LiveSession123';
$liveBase['data']['object']['livemode'] = true;
$liveBase['data']['object']['payment_status'] = 'paid';
$liveEnvelopes = $translator->translate(json_encode($liveBase), array(), $liveContext, gmdate('Y-m-d H:i:s'));
checkout_webhook_assert(count($liveEnvelopes) === 1 && $liveEnvelopes[0]->eventType() === 'payment_succeeded', 'Verified live Checkout Session did not produce a live payment event');
$liveBase['data']['object']['livemode'] = false;
checkout_webhook_assert($translator->translate(json_encode($liveBase), array(), $liveContext, gmdate('Y-m-d H:i:s')) === array(), 'A non-live object was accepted in the live evidence path');

// [H1-2] The public webhook boundary is admitted by a bounded fixed-window counter keyed by provider
// account and client address. A throttled delivery never reaches the intake, so no evidence row is
// created for it; the next window admits the retry.
$now = 1000;
$decision = StripeWebhookRateLimit::decide(array(), StripeWebhookRateLimit::key('stripe', 'acct-a', '203.0.113.9'), $now, 2, 60);
checkout_webhook_assert($decision['allowed'] === true && $decision['count'] === 1, 'The first delivery inside a window must be admitted');
$decision = StripeWebhookRateLimit::decide($decision['buckets'], StripeWebhookRateLimit::key('stripe', 'acct-a', '203.0.113.9'), $now, 2, 60);
checkout_webhook_assert($decision['allowed'] === true && $decision['count'] === 2, 'A delivery up to the limit must be admitted');
$decision = StripeWebhookRateLimit::decide($decision['buckets'], StripeWebhookRateLimit::key('stripe', 'acct-a', '203.0.113.9'), $now, 2, 60);
checkout_webhook_assert($decision['allowed'] === false && $decision['count'] === 2, 'A delivery over the limit must be refused');
checkout_webhook_assert($decision['retry_after'] === 20, 'A throttled delivery must name the end of its fixed window');
$decision = StripeWebhookRateLimit::decide($decision['buckets'], StripeWebhookRateLimit::key('stripe', 'acct-a', '203.0.113.9'), $now + 61, 2, 60);
checkout_webhook_assert($decision['allowed'] === true, 'The next fixed window must admit the retried delivery');
checkout_webhook_assert($decision['count'] === 1, 'An expired bucket must not carry its previous count');
$otherAddress = StripeWebhookRateLimit::decide($decision['buckets'], StripeWebhookRateLimit::key('stripe', 'acct-a', '198.51.100.4'), $now + 61, 2, 60);
checkout_webhook_assert($otherAddress['allowed'] === true && $otherAddress['count'] === 1, 'Each client address must be counted separately');
$otherAccount = StripeWebhookRateLimit::decide($otherAddress['buckets'], StripeWebhookRateLimit::key('stripe', 'acct-b', '198.51.100.4'), $now + 61, 2, 60);
checkout_webhook_assert($otherAccount['allowed'] === true && $otherAccount['count'] === 1, 'Each provider account must be counted separately');

$addressScopes = StripeWebhookRateLimit::scopes('stripe', 'acct-a', '203.0.113.9');
checkout_webhook_assert(count($addressScopes) === 2, 'A delivery with an address must be judged against the address and account scopes');
checkout_webhook_assert($addressScopes[0]['limit'] === StripeWebhookRateLimit::DEFAULT_LIMIT, 'The address scope must use the per-client allowance');
checkout_webhook_assert($addressScopes[1]['limit'] === StripeWebhookRateLimit::DEFAULT_ACCOUNT_LIMIT, 'The account scope must use the account ceiling');
checkout_webhook_assert($addressScopes[0]['key'] !== $addressScopes[1]['key'], 'The address and account scopes must not share a bucket');
$accountScopes = StripeWebhookRateLimit::scopes('stripe', 'acct-a', '');
checkout_webhook_assert(count($accountScopes) === 1 && $accountScopes[0]['limit'] === StripeWebhookRateLimit::DEFAULT_LIMIT, 'Without an address the account-only scope must apply the low allowance');
checkout_webhook_assert(strpos(StripeWebhookRateLimit::key('stripe', 'acct-a', '203.0.113.9'), '203.0.113.9') === false, 'The limiter must store a digest, never the client address');
checkout_webhook_assert(strpos(StripeWebhookRateLimit::key('stripe', 'acct-a', '203.0.113.9'), 'acct-a') === false, 'The limiter must store a digest, never the account reference');

$scopes = array(
    array('key' => StripeWebhookRateLimit::key('stripe', 'acct-a', '203.0.113.9'), 'limit' => 5, 'window' => 60),
    array('key' => StripeWebhookRateLimit::key('stripe', 'acct-a', ''), 'limit' => 1, 'window' => 60),
);
$first = StripeWebhookRateLimit::apply(array(), $scopes, $now);
checkout_webhook_assert($first['allowed'] === true, 'A delivery inside both scopes must be admitted');
$second = StripeWebhookRateLimit::apply($first['buckets'], $scopes, $now);
checkout_webhook_assert($second['allowed'] === false, 'The account ceiling must refuse a rotating address set');

$bounded = array();
for ($i = 0; $i < StripeWebhookRateLimit::MAX_BUCKETS + 50; $i++) {
    $result = StripeWebhookRateLimit::decide($bounded, StripeWebhookRateLimit::key('stripe', 'acct-a', '198.51.100.' . $i), $now, 5, 60);
    $bounded = $result['buckets'];
}
checkout_webhook_assert(count($bounded) <= StripeWebhookRateLimit::MAX_BUCKETS, 'The limiter map must stay bounded under a key flood');
checkout_webhook_assert(isset($bounded[StripeWebhookRateLimit::key('stripe', 'acct-a', '198.51.100.' . (StripeWebhookRateLimit::MAX_BUCKETS + 49))]), 'The key being judged must survive the bound');


// Refund and dispute lifecycle states are provider-authoritative: an absent refund status is
// pending (never success), and only a lost dispute is an accepted chargeback.
$refundBase = array(
    'id' => 'evt_refund_status_1', 'type' => 'refund.created', 'created' => 1791000100, 'livemode' => false,
    'data' => array('object' => array(
        'id' => 're_status_123', 'object' => 'refund', 'amount' => 1200, 'currency' => 'aud',
        'created' => 1791000090, 'charge' => 'ch_status_123',
    )),
);
$absentStatus = $translator->translate(json_encode($refundBase), array(), $context, gmdate('Y-m-d H:i:s'));
checkout_webhook_assert(count($absentStatus) === 1 && $absentStatus[0]->eventType() === 'refund_pending', 'A refund without a provider status must be pending, never success');
checkout_webhook_assert($absentStatus[0]->eventCreatedAt() === gmdate('Y-m-d H:i:s', 1791000100), 'The top-level provider event creation time must be retained for lifecycle ordering');
$refundBase['data']['object']['status'] = 'succeeded';
$succeededRefund = $translator->translate(json_encode($refundBase), array(), $context, gmdate('Y-m-d H:i:s'));
checkout_webhook_assert(count($succeededRefund) === 1 && $succeededRefund[0]->eventType() === 'refund_recorded', 'A succeeded refund must be money evidence');
$refundBase['data']['object']['status'] = 'failed';
$failedRefund = $translator->translate(json_encode($refundBase), array(), $context, gmdate('Y-m-d H:i:s'));
checkout_webhook_assert(count($failedRefund) === 1 && $failedRefund[0]->eventType() === 'refund_failed', 'A failed refund must be a non-money lifecycle fact');

$disputeBase = array(
    'id' => 'evt_dispute_status_1', 'type' => 'charge.dispute.updated', 'created' => 1791000200, 'livemode' => false,
    'data' => array('object' => array(
        'id' => 'dp_status_123', 'object' => 'dispute', 'amount' => 1200, 'currency' => 'aud',
        'created' => 1791000190, 'charge' => 'ch_status_123', 'status' => 'under_review',
    )),
);
$pendingDispute = $translator->translate(json_encode($disputeBase), array(), $context, gmdate('Y-m-d H:i:s'));
checkout_webhook_assert(count($pendingDispute) === 1 && $pendingDispute[0]->eventType() === 'chargeback_pending', 'An under-review dispute must be pending, never an accepted chargeback');
$disputeBase['data']['object']['status'] = 'lost';
$lostDispute = $translator->translate(json_encode($disputeBase), array(), $context, gmdate('Y-m-d H:i:s'));
checkout_webhook_assert(count($lostDispute) === 1 && $lostDispute[0]->eventType() === 'chargeback_recorded', 'A lost dispute is the accepted chargeback fact');
$disputeBase['data']['object']['status'] = 'won';
$wonDispute = $translator->translate(json_encode($disputeBase), array(), $context, gmdate('Y-m-d H:i:s'));
checkout_webhook_assert(count($wonDispute) === 1 && $wonDispute[0]->eventType() === 'chargeback_reversed', 'A won dispute is an authoritative reversal, not an accepted chargeback');

echo "Stripe Checkout webhook translation unit passed\n";
