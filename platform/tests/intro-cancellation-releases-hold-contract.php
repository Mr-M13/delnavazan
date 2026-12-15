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
$commitAt = $releaseAt === false ? false : strpos($lifecycle, 'if (!$withinTransaction) $repository->commit();', $releaseAt);
$auditAt = strpos($lifecycle, "'intro-cancel:') . \$idempotencyKey, \$now);");
$expect($releaseAt !== false && $commitAt !== false && $auditAt !== false && $auditAt < $releaseAt && $releaseAt < $commitAt, 'The hold release must run after the audit event and before the cancellation commit');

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
