<?php
/** Source contract for the cancellation-releases-hold seam: cancelling an ended introduction releases its Phase-Q continuation hold. */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$lifecycle = $read('src/Core/Application/IntroLessonLifecycleService.php');
$continuation = $read('src/Core/Application/CanonicalContinuationService.php');
$validator = $read('src/Core/Application/CanonicalContinuationValidator.php');
$expect = static function(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

// The cancellation closure must release the hold inside the main fresh-cancellation path, after the
// audit event and before the commit, so the booking aggregate and the continuation aggregate move
// together or roll back together.
$expect(str_contains($lifecycle, 'private function releaseContinuationHoldForCancelledBooking('), 'The cancellation closure must own a release-hold helper');
$releaseAt = strpos($lifecycle, '$this->releaseContinuationHoldForCancelledBooking($requestId, $actorType, $actorId, $idempotencyKey);');
$moneyAt = strpos($lifecycle, '$this->closeCancelledBookingMoneyState($requestId, $noShow, $actorType, $actorId, $idempotencyKey, $now);');
$commitAt = $moneyAt === false ? false : strpos($lifecycle, 'if (!$withinTransaction) $repository->commit();', $moneyAt);
$auditAt = strpos($lifecycle, "'intro-cancel:') . \$idempotencyKey, \$now);");
$expect($releaseAt !== false && $moneyAt !== false && $commitAt !== false && $auditAt !== false && $auditAt < $releaseAt && $releaseAt < $moneyAt && $moneyAt < $commitAt, 'The hold release and money-state closure must run after the audit event and before the cancellation commit');
$accountRootAt = strpos($lifecycle, '(new CommercialAuthorityRepository())->lockAccountRoot($rootStudentId, $rootActor);');
$studentRootAt = strpos($lifecycle, '$schedules->ensureAndLockStudentRoot($rootStudentId, $rootNow, $rootActor);');
$expect($accountRootAt !== false && $studentRootAt !== false && $accountRootAt < $studentRootAt, 'Cancellation must take the commercial account root before the scheduling chain');
$expect(str_contains($lifecycle, '(new IntroPaymentService())->closeForBookingClosureWithinTransaction($requestId, $reason, $now);') && str_contains($lifecycle, '(new PostIntroCancellationService())->closeForCancelledBookingWithinTransaction('), 'Cancellation must close the pending intro payment obligation and the continuation commercial state inside the transaction');
$moneyStart = strpos($lifecycle, 'private function closeCancelledBookingMoneyState(');
$moneyEnd = strpos($lifecycle, 'public function', $moneyStart + 10);
$moneyBody = ($moneyStart !== false && $moneyEnd !== false) ? substr($lifecycle, $moneyStart, $moneyEnd - $moneyStart) : '';
$expect($moneyBody !== '' && str_contains($moneyBody, 'closeForBookingClosureWithinTransaction(') && str_contains($moneyBody, 'closeForCancelledBookingWithinTransaction('), 'The closure must close both payment surfaces for the booking');
$expect(!str_contains($moneyBody, '->commit(') && !str_contains($moneyBody, '->rollback('), 'The money closure must stay inside the caller-owned cancellation transaction');
$payment = $read('src/Core/Application/Finance/Intro/IntroPaymentService.php');
$postIntroCancellation = $read('src/Core/Application/PostIntroCancellationService.php');
$activation = $read('src/Core/Application/PostIntroActivationService.php');
$settlementHook = $read('src/Integrations/PostIntroSettlementHook.php');
$commercialPayment = $read('src/Core/Application/CommercialPaymentService.php');
$expect(str_contains($payment, 'public function closeForBookingClosureWithinTransaction(') && str_contains($payment, 'STATE_CANCELLED') && str_contains($payment, "closeSession((int) \$session->id, 'expired'") && str_contains($payment, "intro_payment_cancelled"), 'The intro payment authority must close disputed unpaid obligations and Checkout attempts inside the booking closure');
$expect(str_contains($postIntroCancellation, 'public function closeForCancelledBookingWithinTransaction(') && str_contains($postIntroCancellation, 'expireWithinTransaction(') && str_contains($postIntroCancellation, 'closeActiveCheckoutSessions(') && str_contains($postIntroCancellation, "=== 'issued'") && str_contains($postIntroCancellation, "=== 'accepted'"), 'The post-intro cancellation seam must expire issued offers, close Checkout attempts and preserve accepted purchases');
$expect(str_contains($postIntroCancellation, "'booking_closed_after_payment'") && str_contains($postIntroCancellation, "'preparing', 'prepared', 'checkout_pending', 'expired', 'exception'") && str_contains($postIntroCancellation, "'intro_student_no_show'") && str_contains($postIntroCancellation, 'cancelQueuedInvitation('), 'The closure must include preparing/prepared continuations, suppress queued invitations, preserve no-show reversal compatibility and route payments to finance');
$expect(str_contains($commercialPayment, "'payment_after_booking_closure'") && str_contains($settlementHook, "'payment_after_booking_closure'") && str_contains($activation, "throw new \\RuntimeException('continuation_closed')"), 'Late payments on a closed continuation must be refused and activation must fail closed');
$closureRule = $read('src/Core/Application/PostIntroContinuationClosure.php');
$bookingLock = $read('src/Core/Application/PostIntroBookingLock.php');
$continuationService = $read('src/Core/Application/PostIntroContinuationService.php');
$preparationService = $read('src/Core/Application/PostIntroPreparationService.php');
$capacityService = $read('src/Core/Application/CommercialCapacityService.php');
$fundingService = $read('src/Core/Application/CommercialTermFundingService.php');
$expect(str_contains($closureRule, 'DECISION_CONTINUE') && !str_contains($closureRule, "state==='released'") && str_contains($commercialPayment, 'PostIntroContinuationClosure::forOffer(') && str_contains($settlementHook, 'PostIntroContinuationClosure::isClosed(') && str_contains($activation, 'PostIntroContinuationClosure::isClosed('), 'Continuation closure must be decided by the terminal decision, never by the normal post-handoff released reservation state');
$expect(str_contains($bookingLock, 'GET_LOCK') && str_contains($bookingLock, 'RELEASE_LOCK') && str_contains($activation, 'PostIntroBookingLock::acquire(') && str_contains($activation, 'PostIntroBookingLock::release(') && str_contains($activation, 'claimForEntitlement('), 'Activation must serialize on the Student booking lock and permit post-handoff retry only with an active successor claim');
$expect(str_contains($continuationService, 'PostIntroBookingLock::acquire(') && str_contains($preparationService, 'PostIntroBookingLock::acquire(') && str_contains($continuationService, "state === 'expired'") && str_contains($preparationService, "state !== 'confirmed'"), 'Continuation and preparation mutations must serialize with cancellation and revalidate terminal state');
$expect(str_contains($capacityService, 'PostIntroContinuationClosure::forOffer(') && str_contains($fundingService, 'PostIntroContinuationClosure::forOffer(') && str_contains($settlementHook, "if (\$sourceKind === 'direct_term') return false;") && str_contains($commercialPayment, 'if($this->continuationClosed($offer))throw new \\InvalidArgumentException(\'payment_after_booking_closure\');'), 'Downstream capacity, Term funding and every settlement path must re-assert closure through the shared predicate, including legacy continuation offers');
$expect(str_contains($continuation, 'lockIntroStudent('), 'Continuation decision/decline commands must serialize on the same Student booking lock');
$expect(str_contains($preparationService, 'private function bookingClosureReason(') && str_contains($preparationService, 'PostIntroCancellationService::REASON_NO_SHOW') && str_contains($payment, "\$reason === 'intro_booking_no_show'") && str_contains($postIntroCancellation, '!$noShow && in_array($existingExceptionCode'), 'Preparation and payment closure must preserve no-show reasons and update them on reclassification');
$expect(str_contains($preparationService, 'public function recordAdministrativeCompletion(') && str_contains($preparationService, 'PostIntroBookingLock::acquire($lockStudentId)') && str_contains($preparationService, 'public function correctOutcome('), 'Administrative completion and outcome correction must serialize on the Student booking lock');
$zeroGuardAt = strpos($commercialPayment, 'if($this->continuationClosed($offer))throw new \\InvalidArgumentException(\'payment_after_booking_closure\');');
$zeroStateAt = strpos($commercialPayment, "if((string)\$offer->state!=='issued')throw new \\InvalidArgumentException('commercial_zero_value_offer_not_payable');");
$expect($zeroGuardAt !== false && $zeroStateAt !== false && $zeroGuardAt < $zeroStateAt, 'Zero-value settlement must report closure before the generic expired-offer state');
$expect(str_contains($commercialPayment, 'openExceptionForEvidence') && str_contains($commercialPayment, 'Provider evidence rejected because the continuation was already closed') && str_contains($commercialPayment, "'repaired'=>false"), 'A rejected unmatched-evidence repair must resolve the original unmatched exception and replay deterministically');
$expect(str_contains($continuationService, "'post_intro_promotion_offer_closed'") && str_contains($closureRule, "sourceKind === 'direct_term'"), 'Closed promotion offers must map to the controlled closed status and legacy continuation offers must fail closed');
$activationGuardAt = strpos($activation, "throw new \\RuntimeException('continuation_closed')");
$activationMutationAt = strpos($activation, 'CanonicalEnrolmentLifecycleService');
$expect($activationGuardAt !== false && $activationMutationAt !== false && $activationGuardAt < $activationMutationAt, 'Activation must refuse a closed continuation before any Enrolment or Term mutation');

// The lookup is the same introduced-lesson query the Academy rebook uses: the unarchived
// introductory lesson this booking produced, latest first, and nothing else.
$expect(str_contains($lifecycle, "lesson_type='introductory'") && str_contains($lifecycle, 'archived_at IS NULL'), 'The hold release must find the booking\'s own unarchived introductory lesson');
$expect(str_contains($lifecycle, "ORDER BY id DESC LIMIT 1"), 'The hold release must resolve at most one introductory lesson per booking');
$expect(str_contains($lifecycle, "if (\$introLessonId < 1) return;"), 'A booking with no introduced lesson must leave the release as a no-op');
$expect(str_contains($lifecycle, "releaseHoldForCancelledBookingWithinTransaction(\$introLessonId, \$actorType, \$actorId, 'intro-cancel-release-hold:' . \$idempotencyKey)"), 'The cancellation must hand its verified actor and idempotency key to the continuation release seam');

// The seam itself lives on the continuation authority as a transaction-owner method: it never
// begins, commits or rolls back, and every absence is a no-op return.
$expect(str_contains($continuation, 'public function releaseHoldForCancelledBookingWithinTransaction(int $introLessonId,string $actorType,int $actorId,string $key):array'), 'The continuation service must expose the transaction-owner release seam');
$expect(str_contains($continuation, 'public static function cancellationAttribution(string $actorType):array'), 'The cancellation actor attribution must be a pure, testable mapping');
$expect(str_contains($continuation, 'private function replayBookingCancellationRelease(object $command,string $payload):array'), 'The release seam must replay through the command table');
$expect(str_contains($continuation, "'no_continuation_case'") && str_contains($continuation, "'no_active_reservation'"), 'Absent cases and inactive reservations must be honest no-op reasons');
$expect(str_contains($continuation, "(string)\$reservation->state!=='active'"), 'Only an active reservation may be released');
$expect(str_contains($continuation, 'Introductory lesson required') && str_contains($continuation, 'Continuation actor unavailable'), 'The seam must fail closed on a missing lesson or actor');
$expect(str_contains($continuation, "CanonicalContinuationRule::DECISION_NOT_CONTINUING"), 'The release must record the not-continuing decision');
$expect(str_contains($continuation, '$this->recordDecision(') && str_contains($continuation, '$this->releaseReservation(') && str_contains($continuation, '$this->writeCommand($this->commandRow('), 'The release must record the decision, release the reservation and write the command');
$expect(str_contains($continuation, "'booking_cancellation_release'") && str_contains($continuation, "'recorded'"), 'The release command must use its own operation and recorded state');

// The actor attribution must map the booking authority onto the continuation aggregate's
// controlled vocabulary; unknown actors fail closed.
$expect(str_contains($continuation, "'administrator'") && str_contains($continuation, "'teacher_principal'") && str_contains($continuation, "'adult_principal'") && str_contains($continuation, "'staff_record'") && str_contains($continuation, "'authenticated_platform'") && str_contains($continuation, "'message_reference'"), 'The attribution must cover administrator, teacher and student (portal or verified reply) channels');
$expect(str_contains($continuation, 'Unsupported continuation cancellation actor'), 'Unknown cancellation actors must fail closed');

// The seam must never open a continuation case or hydrate a lesson: a cancellation may only
// release what the case already owns.
$methodStart = strpos($continuation, 'public function releaseHoldForCancelledBookingWithinTransaction(');
$methodEnd = strpos($continuation, 'public function', $methodStart + 10);
$methodBody = ($methodStart !== false && $methodEnd !== false) ? substr($continuation, $methodStart, $methodEnd - $methodStart) : '';
$expect($methodBody !== '', 'The release seam body must be extractable');
$expect(str_contains($methodBody, 'existingCase(') && str_contains($methodBody, 'reservationForCase('), 'The seam must read the existing case and its reservation');
$expect(!str_contains($methodBody, 'openCase(') && !str_contains($methodBody, 'hydrateIntro('), 'The seam must never open a continuation case or hydrate a lesson');
$expect(str_contains($methodBody, "trim(\$guard->getMessage())!=='canonical_continuation_integrity_conflict'"), 'Only the aggregate-integrity conflict may be tolerated; every other failure propagates');

// The recorded decision must stay inside the validator's controlled vocabulary so the released
// aggregate validates: source in the three allowed values and basis in the actor bases.
$expect(str_contains($validator, "array('student','teacher','administrator')"), 'Decision sources must remain the closed set the validator enforces');
$expect(str_contains($validator, "array('adult_principal','guardian_representative','teacher_principal','administrator')"), 'Actor bases must remain the closed set the validator enforces');

// The released reservation keeps the aggregate valid because the owner decision is the original
// holding decision, not the release: the release must never rewrite the owner.
$expect(!str_contains($methodBody, 'setReservationState'), 'The seam must reuse the authority release, not touch the reservation row directly');

echo "Intro cancellation releases continuation hold contract passed\n";
