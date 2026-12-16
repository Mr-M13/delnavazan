<?php
/**
 * Source contract for the Academy atomic rebook seams.
 *
 * The MariaDB runtime proves the behaviour. This contract proves the composition cannot silently
 * regress to the old destructive-first order or to an inner transaction that would commit the
 * caller's work early.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$require = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$rebook = $read('src/Core/Application/AcademyIntroCommandService.php');
$intro = $read('src/Core/Application/AdministratorIntroBookingService.php');
$match = $read('src/Core/Application/AdministratorBookingMatchService.php');
$response = $read('src/Core/Application/BookingTeacherResponseService.php');
$cancel = $read('src/Core/Application/IntroLessonLifecycleService.php');
$continuation = $read('src/Core/Application/CanonicalContinuationService.php');
$offer = $read('src/Core/Application/CommercialOfferService.php');
$identity = $read('src/Core/Application/StudentIdentityResolutionService.php');
$introPayment = $read('src/Core/Application/Finance/Intro/IntroPaymentService.php');
$postIntro = $read('src/Core/Infrastructure/Repository/PostIntroRepository.php');
$checkoutPreflight = $read('src/Core/Application/Finance/Intro/IntroCheckoutRebookPreflight.php');

// The caller owns the whole replacement and the seams must not start/commit their own work.
foreach (array(
    array($intro, 'public function createWithinTransaction(', 'createWithinTransaction'),
    array($match, 'public function confirmWithinTransaction(', 'confirmWithinTransaction'),
    array($response, 'public function administratorConfirmDeliveryWithinTransaction(', 'administratorConfirmDeliveryWithinTransaction'),
    array($cancel, 'public function cancelWithinTransaction(', 'cancelWithinTransaction'),
    array($continuation, 'public function stopContinuationAsAdministratorWithinTransaction(', 'stopContinuationAsAdministratorWithinTransaction'),
    array($offer, 'public function expireWithinTransaction(', 'expireWithinTransaction'),
    array($identity, 'public function resolveExistingWithinTransaction(', 'resolveExistingWithinTransaction'),
    array($introPayment, 'public function closeForRebookWithinTransaction(', 'closeForRebookWithinTransaction'),
) as [$source, $needle, $label]) {
    $require(str_contains($source, $needle), 'Missing transactional seam: ' . $label);
}

$require(str_contains($introPayment, "closeSession((int) \$session->id, 'expired'"), 'An active Checkout session must use the supported expired terminal transition');
$require(!str_contains($introPayment, "closeActiveSession((int) \$obligation->id, 'cancelled'"), 'Rebook must not invent an unsupported Checkout terminal state');
$require(str_contains($introPayment, 'obligationByBookingRequest($bookingRequestId, true)'), 'Paid vs pending must be decided under the payment row lock');
$require(str_contains($introPayment, 'STATE_PAID') && str_contains($introPayment, 'STATE_REFUNDED') && str_contains($introPayment, 'intro_rebook_payment_exists'), 'A paid or refunded original must refuse rebook');
$require(str_contains($introPayment, "'intro_payment_state_conflict'") && str_contains($introPayment, 'recordRejectedProviderEvent(') && !str_contains($introPayment, 'notifyUnreconciledPayment('), 'A late capture against a closed original must keep the internal financial exception path without the retired catalogue event');
$require(str_contains($checkoutPreflight, '->retrieve(') && !str_contains($checkoutPreflight, 'recorded_expiry_passed') && !str_contains($checkoutPreflight, 'expires_at'), 'An open Checkout must be proved not payable by the provider; a local timestamp is not evidence');
$require(str_contains($checkoutPreflight, "providerState === 'expired' && \$paymentState === 'unpaid'"), 'Only positive provider evidence that the exact session is expired and unpaid may qualify');
$require(str_contains($checkoutPreflight, "providerState === 'not_found'") && str_contains($checkoutPreflight, 'provider_session_not_found'), 'A 404 for a previously issued Checkout must fail closed instead of proving terminal-unpaid');
$require(str_contains($checkoutPreflight, "state === 'creating'") && str_contains($checkoutPreflight, 'checkout_creation_in_flight'), 'An unresolved creating attempt must refuse rebook');
$require(str_contains($checkoutPreflight, 'intro_rebook_checkout_active') && str_contains($checkoutPreflight, 'intro_rebook_checkout_unverified') && str_contains($checkoutPreflight, 'intro_rebook_payment_exists'), 'An open, unprovable or already-paid Checkout must refuse rebook');
$require(!str_contains($checkoutPreflight, '->expire('), 'Rebook must never expire the original Checkout at the provider');
$require(str_contains($checkoutPreflight, 'checkoutAttemptsForObligation(') && str_contains($checkoutPreflight, 'checkoutHistoryDigest(') && str_contains($checkoutPreflight, 'proveAttempt('), 'Rebook must prove every historical Checkout attempt terminal and unpaid, not only the active row');
$require(str_contains($introPayment, 'checkoutAttemptsForObligation(') && str_contains($introPayment, 'intro_rebook_checkout_history_changed'), 'The obligation lock must re-verify the whole attempt history before closing anything');
$require(str_contains($introPayment, '$checkoutProof') && str_contains($introPayment, 'intro_rebook_checkout_active'), 'The payment close must accept only the preflight proof and refuse a changed session');

$responseMethod = strpos($response, 'private function administratorConfirmDeliveryInternal(');
$require($responseMethod !== false, 'The administrator confirmation must have one shared internal body');
$responseBody = substr($response, $responseMethod);
$require(str_contains($responseBody, 'if(!$withinTransaction)$this->repository->begin();'), 'The confirmation seam must skip its own begin when the caller owns the transaction');
$require(str_contains($responseBody, 'if(!$withinTransaction)$this->repository->commit();'), 'The confirmation seam must skip its own commit when the caller owns the transaction');
$require(str_contains($responseBody, 'if(!$withinTransaction)$this->repository->rollback();'), 'The confirmation seam must skip its own rollback when the caller owns the transaction');
$require(str_contains($responseBody, 'projection_deferred'), 'The confirmation seam must defer provider projection until after commit');
$require(str_contains($responseBody, 'ensureAndLockTeacherRoot(') && str_contains($responseBody, 'CanonicalContinuationCapacityAuthority::assertNoActiveHold(') && str_contains($responseBody, 'CommercialCapacityAuthority::assertNoConflictingClaim('), 'Continuation holds and commercial claims must be rechecked under the shared Teacher root lock');
$require(str_contains($responseBody, 'studentOccupancyConflicts('), 'Student occupancy must be rechecked under the shared Student root lock');
$require(str_contains($response, 'public function resumeProjection('), 'A deferred projection must have one post-commit entry point');

$introMethod = strpos($intro, 'private function createInternal(');
$require($introMethod !== false, 'The administrator intro creation must have one shared internal body');
$introBody = substr($intro, $introMethod);
$require(str_contains($introBody, 'submitWithinTransaction('), 'The transactional creation must reuse the intake within-transaction seam');
$require(str_contains($introBody, 'confirmWithinTransaction('), 'The transactional creation must reuse the matching within-transaction seam');
$require(str_contains($introBody, 'resolveExistingWithinTransaction('), 'The transactional creation must resolve identity inside the same transaction');
$require(!str_contains($introBody, 'discardCreatedRequest(') || str_contains($introBody, '!$withinTransaction && empty($submission'), 'A transactional creation must roll back instead of compensating');

$rebookMethod = strpos($rebook, 'public function rebook(');
$require($rebookMethod !== false, 'The rebook command must exist');
$rebookBody = substr($rebook, $rebookMethod);
$require(str_contains($rebookBody, 'SELECT GET_LOCK'), 'Rebook must serialize the same request');
$require(str_contains($rebookBody, "START TRANSACTION") && str_contains($rebookBody, "COMMIT") && str_contains($rebookBody, "ROLLBACK"), 'Rebook must own one transaction');
$require(str_contains($rebookBody, 'cancelWithinTransaction('), 'The original confirmation must close inside the transaction');
$require(str_contains($rebookBody, 'stopContinuationAsAdministratorWithinTransaction('), 'The continuation must close inside the transaction');
$require(str_contains($rebookBody, 'expireWithinTransaction('), 'The unpaid plan must close inside the transaction');
$require(str_contains($rebookBody, 'checkoutPreflight->resolve(') && str_contains($rebookBody, 'before the transaction starts'), 'The Checkout proof must be read before the rebook transaction starts');
$require(str_contains($rebookBody, 'ensureAndLockTeacherRoot(') && str_contains($rebookBody, 'dzn_academy_rebook_transaction_started'), 'The target Teacher root must be acquired before the original rows for deterministic contention');
$require(str_contains($rebookBody, 'rootTeacherIds') && str_contains($rebookBody, 'sort($rootTeacherIds, SORT_NUMERIC)') && str_contains($rebookBody, 'dzn_academy_rebook_teacher_lock_waiting'), 'Rebook must acquire the original and target Teacher roots in one deterministic order');
$require(str_contains($rebookBody, 'dzn_academy_rebook_root_waiting'), 'A same-original rebook must expose the Student-root wait used by the deterministic cancellation race');
$require(str_contains($rebookBody, 'originalRow(') && str_contains($rebookBody, 'intro_rebook_read_failed'), 'Original-side reads must distinguish SQL failure from an empty result');
$cancelLockPos = strpos($cancel, 'ensureAndLockTeacherRoot(');
$cancelRowPos = strpos($cancel, 'requestForUpdate(');
$require($cancelLockPos !== false && $cancelRowPos !== false && $cancelLockPos < $cancelRowPos, 'Cancellation must take the Student and Teacher roots before the original request row');
$require(str_contains($cancel, 'ensureAndLockStudentRoot(') && str_contains($cancel, 'dzn_intro_cancellation_teacher_root_held'), 'Cancellation must use the same Student-then-Teacher root order and expose the held Teacher root');
$require(str_contains($rebookBody, 'closeForRebookWithinTransaction('), 'The original intro payment link must close inside the transaction');
$require(str_contains($rebookBody, 'createWithinTransaction('), 'The replacement must be created inside the transaction');
$require(str_contains($rebookBody, 'replayRebook('), 'A duplicate retry must replay the committed replacement');
$require(str_contains($rebookBody, 'intro_rebook_already_replaced'), 'A different second replacement for the same original must be refused');
$require(str_contains($rebookBody, 'assertLiveClosure(') && str_contains($rebookBody, 'assertContinuationClosure('), 'Original-side closure must be verified before commit');
$require(str_contains($rebookBody, 'intro_rebook_original_closure_failed') && str_contains($rebookBody, 'intro_rebook_hold_still_active'), 'A refused or incomplete original closure must roll back the replacement');
$require(str_contains($rebookBody, 'aggregate_conflict') && str_contains($rebookBody, 'intro_rebook_continuation_integrity_conflict'), 'A continuation integrity refusal must roll back the replacement, never commit over an override');
$require(str_contains($rebookBody, 'if (!$updated) throw new \\RuntimeException(\'intro_rebook_preparation_close_failed\')'), 'A failed preparation update must not be ignored');
$require(str_contains($postIntro, 'public function updatePreparation(int $id, array $changes): bool'), 'The preparation authority must expose its write result for checked callers');
$require(str_contains($rebookBody, 'updatePreparation(') && str_contains($rebookBody, 'intro_rebook_preparation_close_failed'), 'Preparation writes must use the existing repository and be read back');
$require(!str_contains($rebookBody, '$wpdb->update($this->p . \'post_intro_preparations\''), 'Rebook must not write the preparation table directly');
$require(str_contains($rebookBody, 'assertContinuationRebookable('), 'A completed rebook must require the continuation authority');
$createAt = strpos($rebookBody, 'createWithinTransaction(');
$createEnd = $createAt === false ? false : strpos($rebookBody, ');', $createAt);
$require($createAt !== false && $createEnd !== false, 'The replacement creation call must be bounded');
$createCall = $createEnd === false ? '' : substr($rebookBody, $createAt, $createEnd - $createAt + 2);
$require(str_contains($createCall, "'teacher_agreed_outside_preference'") && preg_match('/,\s*false\s*\\)\s*;?$/', trim($createCall)), 'Rebook must keep the availability-preference override separate from capacity, never a blanket total override');
$require(str_contains($rebookBody, 'replacementProjectionDecision(') && str_contains($rebookBody, "'awaiting_payment'"), 'The replacement projection must follow the actual confirmation state');
$require(str_contains($rebookBody, "'projection_state'") && str_contains($rebookBody, "'projection_failure_code'"), 'Rebook must report the actual projection state, including retryable');
$require(str_contains($rebookBody, 'resumeProjection('), 'The provider projection must run after commit');
$require(!str_contains($rebookBody, '->cancel('), 'Rebook must not use the non-transactional cancellation seam');
$require(!str_contains($rebookBody, '->create('), 'Rebook must not use the non-transactional creation seam');
$require(!str_contains($rebookBody, 'closeUnpaidPlan('), 'Rebook must not use the non-transactional plan close');
$require(!str_contains($rebookBody, 'DELETE FROM'), 'Rebook must never delete the previous introduction');

// The old destructive-first implementation had a non-transactional cancel before create();
// the new body must keep both inside the transaction and roll back on every failure.
$require(str_contains($rebookBody, 'catch (\\Throwable $error)') && str_contains($rebookBody, '$wpdb->query(\'ROLLBACK\')'), 'Every replacement failure must roll back the whole transaction');

echo "Academy rebook contract passed\n";
