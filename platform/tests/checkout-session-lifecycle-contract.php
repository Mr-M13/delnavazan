<?php
$service=file_get_contents(dirname(__DIR__).'/src/Core/Application/Checkout/StudentCheckoutInitiationService.php');
$repository=file_get_contents(dirname(__DIR__).'/src/Core/Infrastructure/Repository/CheckoutSessionRepository.php');
$schema=file_get_contents(dirname(__DIR__).'/src/Core/Infrastructure/Migration/Migrator.php');
$adapter=file_get_contents(dirname(__DIR__).'/src/Integrations/Payment/Stripe/StripeCheckoutAdapter.php');
foreach(array('providerIdempotencyKey','active->uid','same durable attempt','Provider outcome is ambiguous','recordOpen','PaymentExecutionIdempotency::reference','safeStripeUrl','PROVIDER_IDEMPOTENCY_REPLAY_SECONDS','Commercial facts changed after the attempt was made') as $needle)
    if(strpos($service,$needle)===false)throw new RuntimeException('Checkout lifecycle retry contract missing '.$needle);
foreach(array("array('creating','open')", "'state'=>'open'", "'provider_reference_digest'=>\$providerReferenceDigest", "'active_slot'=>1", "array('completed','expired','failed')") as $needle)
    if(strpos($repository,$needle)===false)throw new RuntimeException('Checkout lifecycle persistence contract missing '.$needle);
foreach(array('provider_reference_digest','active_slot','obligation_active') as $needle)
    if(strpos($schema,$needle)===false)throw new RuntimeException('Checkout lifecycle must use existing authority schema: '.$needle);
if(strpos($repository,'provider_reference')===false||strpos($repository,'providerReferenceDigest')===false)
    throw new RuntimeException('Raw provider session identifiers must not be persisted');
if(strpos($adapter,"'state'=>'failed'")===false||strpos($adapter,'DZN_STRIPE_CHECKOUT_TEST_MODE_AUTHORIZED')===false||strpos($adapter,'PaymentSecretVault::testVaultActive')===false)
    throw new RuntimeException('Stripe Checkout must fail closed unless explicitly activated for test mode');
if(strpos($service,"'checkout_state' => 'pending'")===false)
    throw new RuntimeException('Ambiguous provider outcomes must remain pending');
$intro=file_get_contents(dirname(__DIR__).'/src/Core/Application/Finance/Intro/IntroCheckoutInitiationService.php');
$port=file_get_contents(dirname(__DIR__).'/src/Core/Application/Checkout/CheckoutSessionPort.php');
$readiness=file_get_contents(dirname(__DIR__).'/src/Core/Application/PaymentExecution/StripeLiveReadinessService.php');
if(strpos($port,"'checkout_provider_unconfigured','checkout_live_readiness_stale','provider_request_rejected'")===false)
    throw new RuntimeException('The checkout port must declare which refusals prove no session exists');
foreach(array($service,$intro) as $initiation)
    if(strpos($initiation,'CheckoutSessionPort::DEFINITIVE_REFUSALS')===false
        ||strpos($initiation,"'checkout_state' => 'unavailable'")===false)
        throw new RuntimeException('A definitive provider refusal must be reported as unavailable, never as an ambiguous pending payment');
if(strpos($readiness,'function liveChargingReady')===false||strpos($readiness,'function evaluate')===false)
    throw new RuntimeException('Live Checkout must re-check readiness instead of trusting a stale activation');
if(strpos($adapter,"StripeProviderMode::LIVE&&!StripeLiveReadinessService::liveChargingReady()")===false
    ||strpos($adapter,"unavailable('checkout_live_readiness_stale')")===false)
    throw new RuntimeException('A live Checkout session must fail closed when live readiness no longer holds');
foreach(array('creationLapsed','provider_creation_lapsed') as $needle)
    if(strpos($service,$needle)===false)throw new RuntimeException('A stale creating attempt must be closed and replaced instead of blocking payment: '.$needle);
echo "Checkout session lifecycle source contract passed\n";
