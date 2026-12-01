<?php
$adapter=file_get_contents(dirname(__DIR__).'/src/Integrations/Payment/Stripe/StripeCheckoutAdapter.php');
$credentials=file_get_contents(dirname(__DIR__).'/src/Integrations/Payment/Stripe/StripeVaultCheckoutCredentialSource.php');
$request=file_get_contents(dirname(__DIR__).'/src/Core/Application/Checkout/CheckoutRequest.php');
$events=file_get_contents(dirname(__DIR__).'/src/Integrations/Payment/Stripe/StripeEventTranslator.php');
$readiness=file_get_contents(dirname(__DIR__).'/src/Core/Application/PaymentExecution/StripeTestModeReadinessService.php');
$controller=file_get_contents(dirname(__DIR__).'/src/Admin/Controller/IntegrationControlPlaneController.php');
 $configuration=file_get_contents(dirname(__DIR__).'/src/Core/Application/PaymentExecution/StripeTestConfigurationService.php');
 $vault=file_get_contents(dirname(__DIR__).'/src/Core/Application/PaymentExecution/PaymentSecretVault.php');
foreach(array('DZN_STRIPE_CHECKOUT_TEST_MODE_AUTHORIZED','PaymentSecretVault::testVaultActive','testEnvironmentAllowed') as $needle)
    if(strpos($adapter,$needle)===false)throw new RuntimeException('Stripe test activation contract missing '.$needle);
foreach(array('DZN_PRELAUNCH_PRODUCTION_TEST_MODE_ENABLED','DZN_STRIPE_CHECKOUT_TEST_MODE_AUTHORIZED','preLaunchProductionTestModeActive','PaymentSecretVault::testVaultActive') as $needle)
    if(strpos($configuration,$needle)===false)throw new RuntimeException('Stripe pre-launch production gate missing '.$needle);
if(strpos($vault,'DZN_PLATFORM_PAYMENT_TEST_VAULT')===false)throw new RuntimeException('Stripe disposable test-vault gate is missing');
foreach(array('(string)$account->mode===$mode','StripeProviderMode::apiKeyPattern','count($accounts)!==1',"activeSecret(StripeCheckoutAdapter::PROVIDER_KEY,'api_key'","activeSecret(StripeCheckoutAdapter::PROVIDER_KEY,'webhook_signing_secret'",'StripeProviderMode::webhookSecretPattern') as $needle)
    if(strpos($credentials,$needle)===false)throw new RuntimeException('Stripe test configuration contract missing '.$needle);
foreach(array('https://api.stripe.com/v1/checkout/sessions','Idempotency-Key','Authorization',"'redirection'=>0","'sslverify'=>true","'timeout'=>15",'wp_remote_post','131072','provider_request_rejected','provider_unavailable') as $needle)
    if(strpos($adapter,$needle)===false)throw new RuntimeException('Stripe Checkout request contract missing '.$needle);
foreach(array('livemode','status','amount_total','currency','checkout_attempt_uid','obligation_reference','checkout.stripe.com') as $needle)
    if(strpos($adapter,$needle)===false)throw new RuntimeException('Stripe Checkout response contract missing '.$needle);
foreach(array('metadata[obligation_reference]','metadata[checkout_attempt_uid]','metadata[provider_account_reference]','client_reference_id') as $needle)
    if(strpos($adapter,$needle)===false||strpos($request,'attemptUid')===false)throw new RuntimeException('Checkout correlation metadata missing '.$needle);
if(strpos($adapter,'CommercialPaymentService')!==false||strpos($adapter,'client_secret')!==false
    ||strpos($adapter,'liveModeActivationAllowed')===false||strpos($adapter,'StripeProviderMode::liveActive')===false)
    throw new RuntimeException('Checkout adapter must keep live mode behind the confirmed activation gate and cannot settle commercial truth');
if(strpos($events,"'payment_intent.succeeded'")===false||strpos($events,'obligation_reference')===false||strpos($events,'provider_account_reference')===false)
    throw new RuntimeException('Checkout PaymentIntent metadata must use the canonical evidence translator');
foreach(array('accountsForProvider','activeSecret','api_key','webhook_signing_secret','has_action','rest_api_init','DZN_STRIPE_CHECKOUT_TEST_MODE_AUTHORIZED','testVaultActive','DZN_PLATFORM_SCHEMA_VERSION','035_provider_reference_vault','036_checkout_session_authority','workerPrincipalId','StripeCheckoutReconciliationService','ciphertext','cipher_version','key_version') as $needle)
    if(strpos($readiness,$needle)===false)throw new RuntimeException('Stripe test-mode readiness check missing '.$needle);
foreach(array('Stripe test-mode readiness','StripeTestModeReadinessService','$readiness[\'ready\']','$readiness[\'checks\']') as $needle)
    if(strpos($controller,$needle)===false)throw new RuntimeException('Stripe readiness diagnostics presentation missing '.$needle);
foreach(array('sk_test_','whsec_','Authorization','return array(\'api_key\'','return array(\'webhook_signing_secret\'') as $needle)
    if(strpos($readiness,$needle)!==false)throw new RuntimeException('Stripe readiness diagnostics must never reveal or parse a secret value');

/*
 * Payment execution outcome authority.
 *
 * Regression — the execution seam recorded `completed` for every port outcome, so a decline, a rejected
 * request and a transient outage were all published as success and no command could ever be retried. The
 * recorded result must be derived from the provider-neutral outcome, only a confirmed acceptance may be
 * `completed`, and a non-terminal outcome must stay retryable under the same immutable command and the
 * same deterministically re-derivable provider idempotency key (never a second charge).
 */
$executionService=file_get_contents(dirname(__DIR__).'/src/Core/Application/PaymentExecution/PaymentExecutionService.php');
$executionRule=file_get_contents(dirname(__DIR__).'/src/Core/Application/PaymentExecution/PaymentExecutionRule.php');
$executionRepository=file_get_contents(dirname(__DIR__).'/src/Core/Infrastructure/Repository/PaymentExecutionRepository.php');
$executionRead=file_get_contents(dirname(__DIR__).'/src/Core/Application/PaymentExecution/PaymentExecutionReadService.php');
if(strpos($executionService,"'result_state'=>'completed'")!==false||strpos($executionService,'"result_state"=>"completed"')!==false)
    throw new RuntimeException('Payment execution must never record every provider outcome as completed');
foreach(array('resultStateForOutcome($outcome->outcomeState())','retryableOutcome($outcome->outcomeState())','releaseForRetry(','nextAttemptSequence(','$resultState===\'completed\'?$attemptId:null') as $needle)
    if(strpos($executionService,$needle)===false)throw new RuntimeException('Payment execution outcome mapping missing '.$needle);
if(strpos($executionService,'$resultState=PaymentExecutionRule::resultStateForOutcome')===false)
    throw new RuntimeException('The recorded result state must be derived from the outcome');
if(strpos($executionService,'if(!$retryable)$this->repository->insertResult(')===false)
    throw new RuntimeException('A non-terminal outcome must not write a terminal result row');
// A completed charge is never re-dispatched: redrive() answers from the recorded result first.
$recordedFirst=strpos($executionService,'if($result)return $this->view($command,$result);');
$dispatchAfter=strpos($executionService,'if($state===\'claimed\')return $this->dispatch($commandId);');
if($recordedFirst===false||$dispatchAfter===false||$recordedFirst>$dispatchAfter)
    throw new RuntimeException('A command with a recorded result must never be re-dispatched');
// The retry keeps the claim's live subject slot and its own generation token, so no opposing command can
// start and only the owner that recorded the attempt may release it.
$releaseStart=strpos($executionRepository,'function releaseForRetry(');
$releaseBody=substr($executionRepository,$releaseStart,strpos($executionRepository,'function noCallAbort(',$releaseStart)-$releaseStart);
foreach(array("dispatch_state='claimed'","dispatch_state='in_flight'",'claim_generation=%d','claim_token_digest=%s','active_claim_slot=1','lease_expires_at=NULL') as $needle)
    if(strpos($releaseBody,$needle)===false)throw new RuntimeException('The release-for-retry transition must keep its fence and live slot: '.$needle);
foreach(array('function updateCommand','function updateResult','function deleteResult','function updateAttempt') as $forbidden)
    if(strpos($executionRepository,$forbidden)!==false)throw new RuntimeException('Execution evidence must stay insert-only: '.$forbidden);
// The provider idempotency key is a function of the immutable command row alone, so re-dispatching that
// command can only re-send the same key and can never authorise a second charge.
if(strpos($executionService,"'dzn-phase2a2t-'.(string)\$command->uid")===false)
    throw new RuntimeException('The provider idempotency key must be re-derived from the immutable command alone');
foreach(array(
    "RESULT_STATES=array('completed','refused','conflicted','declined','requires_action','invalid_request')",
    "RETRYABLE_OUTCOMES=array('unavailable','not_attempted')",
    "'claimed|in_flight','claimed|released','in_flight|settled','in_flight|released','in_flight|claimed'",
) as $needle)
    if(strpos($executionRule,$needle)===false)throw new RuntimeException('Payment execution outcome vocabulary missing '.$needle);
// Only a confirmed acceptance maps to `completed`; every other outcome keeps its own state or stays open.
foreach(array("'accepted_by_provider'=>'completed'","'declined'=>'declined'","'requires_action'=>'requires_action'","'invalid_request'=>'invalid_request'") as $needle)
    if(strpos($executionRule,$needle)===false)throw new RuntimeException('Payment execution outcome mapping incomplete '.$needle);
// The operator surface reports every recorded result state and the retryable attempt, never a count-only
// view that could hide a failed provider call.
if(strpos($executionRead,'foreach(PaymentExecutionRule::RESULT_STATES as $state)$counts[$state]=0;')===false)
    throw new RuntimeException('The diagnostics must count every recorded result state');
foreach(array("'attempt_outcome'=>","'retryable'=>") as $needle)
    if(strpos($executionRead,$needle)===false)throw new RuntimeException('The diagnostics must expose the attempt outcome and its retryability');
echo "Stripe Checkout adapter source contract passed\n";
