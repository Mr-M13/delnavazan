<?php
/**
 * Source contract for ORP-FIN-006 / ORP-REM-039: cancellation after a partially committed
 * post-intro activation must reconcile a provably partial Enrolment through the canonical
 * lifecycle/capacity authorities inside the cancellation transaction, preserve the Finance
 * exception, and never silently close an ambiguous Enrolment that already has academic records.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$expect = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$cancellation = $read('src/Core/Application/PostIntroCancellationService.php');
$reconciler = $read('src/Core/Application/PostIntroPartialActivationReconciler.php');
$lifecycle = $read('src/Core/Application/CanonicalEnrolmentLifecycleService.php');
$capacity = $read('src/Core/Application/CommercialCapacityService.php');
$repository = $read('src/Core/Infrastructure/Repository/PostIntroRepository.php');
$activation = $read('src/Core/Application/PostIntroActivationService.php');
$introLifecycle = $read('src/Core/Application/IntroLessonLifecycleService.php');
$rule = $read('src/Core/Application/CommercialRule.php');
$copy = $read('src/Admin/OperatorRefusalCopy.php');
$runtime = $read('tests/post-intro-enrolment-automation-runtime.php');
$helper = $read('tests/post-intro-booking-race-helper.php');

// 1. Cancellation reconciles before recording the Finance exception, inside the same transaction.
$reconcileAt = strpos($cancellation, 'reconcileWithinCancellationTransaction(');
$exceptionAt = strpos($cancellation, "'booking_closed_after_payment'");
$expect($reconcileAt !== false && $exceptionAt !== false && $reconcileAt < $exceptionAt,
    'Cancellation must reconcile partial activation before recording the booking_closed_after_payment exception');
$moneyStart = strpos($cancellation, 'public function closeForCancelledBookingWithinTransaction(');
$moneyEnd = strpos($cancellation, 'private function partialActivationDetail(', $moneyStart + 10);
$moneyBody = ($moneyStart !== false && $moneyEnd !== false) ? substr($cancellation, $moneyStart, $moneyEnd - $moneyStart) : '';
$expect($moneyBody !== '' && !str_contains($moneyBody, '->commit(') && !str_contains($moneyBody, '->rollback(') && !str_contains($moneyBody, '->begin('),
    'Partial-activation reconciliation must stay inside the caller-owned cancellation transaction');
$expect(str_contains($cancellation, "'booking_closed_after_payment'")
    && str_contains($cancellation, "'partial_activation_reconciliation_required'")
    && str_contains($cancellation, 'partialActivationDetail($partialActivation)')
    && str_contains($cancellation, "=== 'ambiguous'"),
    'Cancellation must preserve the Finance exception and expose ambiguous partial activation in a distinct visible exception');
$expect(str_contains($cancellation, "partial_activation=' . \$clean(\$result['state']") || str_contains($cancellation, "partial_activation="),
    'Finance exception detail must carry the partial activation outcome');

// 2. Reconciler uses canonical authorities under the system actor and never writes canonical tables directly.
$identityLockAt = strpos($reconciler, '->lockRoot(');
$enrolmentLockAt = strpos($reconciler, 'enrolmentForUpdate(');
$artifactLockAt = strpos($reconciler, 'partialActivationArtifacts(');
$expect($identityLockAt !== false && $enrolmentLockAt !== false && $artifactLockAt !== false && $identityLockAt < $enrolmentLockAt && $enrolmentLockAt < $artifactLockAt,
    'Reconciler must lock the Student–Course identity root before the Enrolment row and academic artifacts (canonical lock order)');
$expect(str_contains($reconciler, 'enrolmentForUpdate(') && str_contains($reconciler, 'partialActivationArtifacts(')
    && str_contains($reconciler, 'partialActivationArtifacts') && str_contains($reconciler, 'purchaseForOfferChecked(')
    && str_contains($reconciler, 'entitlementForPurchaseChecked(') && str_contains($reconciler, 'claimForEntitlement('),
    'Reconciler must use checked locking reads for the Enrolment, academic artifacts and commitment');
$expect(str_contains($reconciler, "'academic_records_present'") && str_contains($reconciler, "'enrolment_lineage_conflict'")
    && str_contains($reconciler, "'capacity_claim_mismatch'") && str_contains($reconciler, "'capacity_claim_bound_to_term'")
    && str_contains($reconciler, "'capacity_claim_state_conflict'") && str_contains($reconciler, "'commitment_missing'"),
    'Reconciler must classify ambiguous lineage/artifact/capacity states instead of closing silently');
$expect(str_contains($reconciler, 'PostIntroSystemActor::run') && str_contains($reconciler, 'releaseClaimWithinTransaction(')
    && str_contains($reconciler, "'commitment_cancelled'") && str_contains($reconciler, 'closeWithinTransaction('),
    'Reconciler must release unbound capacity and close the Enrolment through canonical authorities as the system actor');
$expect(!str_contains($reconciler, '->commit(') && !str_contains($reconciler, '->rollback(') && !str_contains($reconciler, '->begin(')
    && !preg_match('/\b(UPDATE|DELETE|INSERT|TRUNCATE)\b/i', $reconciler),
    'Reconciler must not open transactions or write canonical tables directly');
$expect(str_contains($reconciler, "partial_activation_state_unreadable") && str_contains($reconciler, "partial_activation_claim_release_failed")
    && str_contains($reconciler, "partial_activation_reconciliation_failed"),
    'Reconciler must fail closed on unreadable state or failed canonical reconciliation');

// 3. Canonical Enrolment lifecycle close supports a caller-owned transaction without weakening guards.
$expect(str_contains($lifecycle, 'public function closeWithinTransaction(') && str_contains($lifecycle, 'bool$withinCallerTransaction=false')
    && str_contains($lifecycle, 'if(!$withinCallerTransaction)$this->repository->begin()')
    && str_contains($lifecycle, 'if(!$withinCallerTransaction)$this->repository->commit()')
    && str_contains($lifecycle, 'if(!$withinCallerTransaction){'),
    'Canonical Enrolment lifecycle must expose a transaction-aware close without changing standalone semantics');
$expect(str_contains($lifecycle, 'if($operation===\'close\')$this->guardClosure($id)')
    && str_contains($lifecycle, 'function guardClosure(int$id):void') && str_contains($lifecycle, 'applicable_term_exists')
    && str_contains($lifecycle, 'authorised_canonical_lesson_exists') && str_contains($lifecycle, 'applicable_teacher_assignment_exists'),
    'Canonical Enrolment close guards must remain authoritative');

// 4. Canonical capacity release supports a caller-owned transaction while keeping replay/integrity checks.
$expect(str_contains($capacity, 'public function releaseClaimWithinTransaction(') && str_contains($capacity, 'releaseClaimInternal(int $claimId,array $input,string $key,bool $withinCallerTransaction)')
    && str_contains($capacity, 'if($withinCallerTransaction)return $work();')
    && str_contains($capacity, "release_protected_capacity") && str_contains($capacity, 'commercial_capacity_integrity_conflict'),
    'Capacity release must expose a transaction-aware release without bypassing validation or replay');
$releaseStart = strpos($capacity, 'private function releaseClaimInternal(');
$releaseEnd = strpos($capacity, 'private function replayAfterRollback(', $releaseStart + 10);
$releaseBody = ($releaseStart !== false && $releaseEnd !== false) ? substr($capacity, $releaseStart, $releaseEnd - $releaseStart) : '';
$expect($releaseBody !== '' && str_contains($releaseBody, 'if($withinCallerTransaction)return $work();')
    && str_contains($releaseBody, '$this->authority->begin();') && str_contains($releaseBody, '$this->authority->rollback();'),
    'Capacity transaction ownership must be conditional on the caller flag');

// 4b. Cancellation locks the linked Enrolment identity root before the Teacher scheduling root.
$studentRootAt = strpos($introLifecycle, 'ensureAndLockStudentRoot($rootStudentId, $rootNow, $rootActor)');
$identityCancelAt = strpos($introLifecycle, '->lockRoot((object) array(');
$teacherRootAt = strpos($introLifecycle, 'ensureAndLockTeacherRoot($rootTeacherId, $rootNow, $rootActor)');
$expect($studentRootAt !== false && $identityCancelAt !== false && $teacherRootAt !== false
    && $studentRootAt < $identityCancelAt && $identityCancelAt < $teacherRootAt,
    'Cancellation must acquire Student scheduling root → Enrolment identity root → Teacher scheduling root');
$expect(str_contains($introLifecycle, 'preparationByBooking($requestId)')
    && str_contains($introLifecycle, 'lastReadFailed()') && str_contains($introLifecycle, 'enrolment_id ?? 0) > 0')
    && str_contains($introLifecycle, 'standard_course_id ?? 0) > 0'),
    'Cancellation identity-root lookup must fail closed and require a linked Enrolment/standard Course');

// 5. Repository reads fail closed and lock the exact rows used by classification.
$expect(str_contains($repository, 'public function partialActivationArtifacts(int $enrolmentId): array')
    && str_contains($repository, 'FOR UPDATE') && str_contains($repository, 'partial_activation_state_unreadable')
    && str_contains($repository, 'public function entitlementForPurchaseChecked(')
    && str_contains($repository, 'post_intro_entitlement_lookup_failed'),
    'Repository partial-activation reads must lock rows and distinguish read failures');

// 6. Visible exception vocabulary and operator copy; no finding closure/waiver is introduced here.
$expect(str_contains($rule, "'partial_activation_reconciliation_required'")
    && str_contains($copy, "'partial_activation_reconciliation_required'")
    && str_contains($copy, "'partial_activation_state_unreadable'")
    && str_contains($copy, "'partial_activation_reconciliation_failed'")
    && str_contains($copy, "'partial_activation_claim_release_failed'")
    && str_contains($copy, "'post_intro_entitlement_lookup_failed'"),
    'Partial-activation reconciliation must use controlled visible reason/refusal copy');

// 7. Interruption observability and regression-test hooks are present; the runtime test names all three scenarios.
$expect(str_contains($activation, "do_action('dzn_post_intro_enrolment_activation_committed'")
    && str_contains($activation, "do_action('dzn_post_intro_capacity_handoff_committed'")
    && str_contains($activation, "do_action('dzn_post_intro_term_funding_bound'"),
    'Activation must retain interruption hooks after each committed authority boundary');
$expect(str_contains($helper, "activate_interrupt") && str_contains($helper, "DZN_BOOKING_RACE_INTERRUPT_HOOK")
    && str_contains($helper, "exit(99)") && str_contains($helper, "elseif (\$action === 'cancel')"),
    'Race helper must support abrupt post-commit interruption and second-connection cancellation');
$expect(str_contains($runtime, 'FIN-006 Z1:') && str_contains($runtime, 'FIN-006 Z2:') && str_contains($runtime, 'FIN-006 Z3:')
    && str_contains($runtime, 'must wait on the Student booking lock')
    && str_contains($runtime, 'must not silently close an Enrolment whose academic consequences are ambiguous'),
    'Runtime regression must cover interruption/lock release, handoff-claim release, and ambiguous Term state');

echo "ORP-FIN-006 partial activation contract passed\n";
