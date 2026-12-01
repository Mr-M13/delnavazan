<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$translator = file_get_contents($root . '/src/Integrations/Payment/Stripe/StripeEventTranslator.php');
$intake = file_get_contents($root . '/src/Core/Application/PaymentExecution/PaymentEventIntakeService.php');
$sessions = file_get_contents($root . '/src/Core/Infrastructure/Repository/CheckoutSessionRepository.php');
foreach (array('checkout.session.completed', 'checkout.session.async_payment_succeeded', "'payment_status'", "'amount_total'", "'livemode'", 'StripeProviderMode::checkoutReference', 'checkoutSessionEventType') as $needle) {
    if (strpos($translator, $needle) === false) throw new RuntimeException('Stripe Checkout webhook translation contract missing ' . $needle);
}
foreach (array('byProviderReferenceDigest', 'provider_reference_digest', 'checkoutSessionAttribution', 'modeFromCheckoutReference', 'provider_mode', 'ambiguous_obligation_attribution') as $needle) {
    if (strpos($intake . $sessions, $needle) === false) throw new RuntimeException('Stripe Checkout webhook attribution contract missing ' . $needle);
}
if (strpos($intake, 'CommercialPaymentService') === false || strpos($intake, '$this->payments->ingest($input,$key)') === false) {
    throw new RuntimeException('Checkout webhook must continue through canonical CommercialPaymentService evidence intake');
}

// [H1-1]/[H1-2] The public boundary refuses non-POST, unsigned, unresolved and throttled traffic before
// the intake can write anything, while an attributable delivery still receives the exact raw body.
$controller = file_get_contents($root . '/src/Integrations/Payment/Stripe/StripeWebhookController.php');
$limiter = file_get_contents($root . '/src/Integrations/Payment/Stripe/StripeWebhookRateLimit.php');
$retention = file_get_contents($root . '/src/Core/Application/PaymentExecution/PaymentEventRetentionService.php');
$bootstrap = file_get_contents($root . '/delnavazan-platform.php');
$methodGate = strpos($controller, "!=='POST')");
$signatureGate = strpos($controller, "trim((string)(\$headers['stripe-signature']??''))===''");
$rateGate = strpos($controller, 'StripeWebhookRateLimit::consume');
$intakeCall = strpos($controller, '$intake->receive(');
if ($methodGate === false || $signatureGate === false || $rateGate === false || $intakeCall === false) {
    throw new RuntimeException('The webhook boundary gates are missing');
}
if (!($methodGate < $intakeCall) || !($signatureGate < $intakeCall) || !($rateGate < $intakeCall)) {
    throw new RuntimeException('Non-POST, unsigned and throttled deliveries must be refused before the intake writes evidence');
}
if (strpos($controller, "'method_not_allowed',405") === false) throw new RuntimeException('A non-POST delivery must be answered 405 without a receipt');
if (strpos($controller, "'rate_limited',429") === false) throw new RuntimeException('A throttled delivery must be answered 429 without evidence');
if (!str_contains($controller, 'Retry-After')) throw new RuntimeException('A throttled delivery must name the retry instant');
if (!str_contains($controller, "str_replace('_','-',strtolower((string)\$name))")) throw new RuntimeException('WordPress canonicalises inbound headers to underscores; the boundary must read both spellings');
if (!str_contains($limiter, 'MAX_BUCKETS') || !str_contains($limiter, 'hash(\'sha256\'')) throw new RuntimeException('The limiter must be bounded and store only keyed digests');
foreach (array(
    "if(PaymentExecutionRule::provider(\$providerKey)===null)return \$this->outcome('unsupported_payment_provider');",
    "if(!\$account)return \$this->outcome('webhook_account_unresolved');",
    "if(\$signature===null||trim(\$signature)==='')return \$this->outcome('signature_invalid');",
) as $needle) {
    if (!str_contains($intake, $needle)) throw new RuntimeException('An unattributable delivery must be refused without a receipt: ' . $needle);
}
if (substr_count($intake, 'recordReceipt(') < 4) throw new RuntimeException('Attributable deliveries must still be receipted');
if (!str_contains($controller, '$intake->receive($providerKey,$accountSelector,$rawBody,$headers,$meta)')) throw new RuntimeException('An attributable delivery must keep the exact raw body receipt');

// [H1-3] Retention rides an existing scheduled maintenance hook and may only touch intake plumbing.
if (!str_contains($retention, 'FinanceOutboxIntentDispositionService::HOOK')) throw new RuntimeException('Receipt retention must reuse the existing Finance maintenance pass');
if (!str_contains($bootstrap, 'PaymentEventRetentionService::register()')) throw new RuntimeException('Receipt retention must be registered');
foreach (array('commercial_payment_evidence', 'commercial_obligation_settlements', 'statement_events', 'audit_events', 'dzn_audit') as $forbidden) {
    if (str_contains($retention, $forbidden)) throw new RuntimeException('Retention must never touch authoritative evidence: ' . $forbidden);
}
if (!str_contains($retention, "claim_state='claimed'")) throw new RuntimeException('Retention must not delete an event with a live decision claim');
if (!str_contains($retention, 'PRUNABLE_DECISION_STATES=array(\'refused\',\'ignored\')')) throw new RuntimeException('Retention may only prune refused/ignored decisions');
echo "Stripe Checkout webhook correlation contract passed\n";
