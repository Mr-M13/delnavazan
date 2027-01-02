<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\Checkout\StudentCheckoutInitiationService;
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;
use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Portals\PortalPrincipalResolver;
use Delnavazan\Platform\Portals\PortalRateLimiter;

/**
 * Student-owned "complete payment and confirm enrolment" action.
 *
 * The Student principal is only used for the authorities that actually belong to the Student
 * (the continuation decision and hosted Checkout). Canonical acceptance, conversion and
 * commercial issuance run under the dedicated automation principal, while the final acceptance
 * still names the real Student WordPress principal as the accepting person.
 *
 * An optional discount code is the Student's own commercial choice: it travels no further than the
 * canonical promotion authority, which re-reads the offer and supersedes it immutably before any
 * hosted Checkout session exists. No amount or discount is ever accepted from the browser.
 */
final class PostIntroContinuationService {
    public function __construct(private ?PostIntroRepository $repository = null) {
        $this->repository = $repository ?? new PostIntroRepository();
    }

    /** @return array{state:string,redirect_url:?string,message:string} */
    public function continue(string $preparationUid, bool $adultAttested, ?string $planKind = null, ?string $quoteToken = null, bool $instalmentsOptIn = false, ?string $promotionCode = null): array {
        $repository = $this->repository;
        global $wpdb;
        $preparation = $repository->preparationByUid($preparationUid);
        if (!$preparation) throw new \InvalidArgumentException('post_intro_invitation_not_found');
        $principal = (new PortalPrincipalResolver())->resolve('student');
        $studentId = (int) $principal['id'];
        if ((int) $preparation->student_id !== $studentId) throw new \RuntimeException('Unauthorized');
        $studentUserId = (int) get_current_user_id();
        if ($studentUserId < 1) throw new \RuntimeException('Unauthorized');
        // Serialize the Student action with booking cancellation, preparation completion and
        // activation for this Student, then re-read every closure-sensitive fact under the lock.
        PostIntroBookingLock::acquire($studentId);
        try {
            $preparation = $repository->preparationByUid($preparationUid);
            if (!$preparation || (int) $preparation->student_id !== $studentId) throw new \InvalidArgumentException('post_intro_invitation_not_found');
            if ($preparation->exception_code === 'continuation_reservation_expired' || $preparation->state === 'expired') {
                throw new \InvalidArgumentException('post_intro_invitation_expired');
            }
            if ($preparation->state === 'activated') return array('state' => 'activated', 'redirect_url' => null, 'message' => 'already_activated');
            if ($preparation->state === 'payment_received') return array('state' => 'payment_received', 'redirect_url' => null, 'message' => 'payment_received');
            $confirmation = $repository->confirmationByBooking((int) $preparation->booking_request_id);
            if (!$confirmation) throw new \InvalidArgumentException('post_intro_invitation_not_found');
            if ($confirmation->privacy_erased_at !== null) throw new \InvalidArgumentException('post_intro_invitation_not_found');

        $anyPattern = $repository->activePatternForAnyTeacher($studentId, (int) $preparation->standard_course_id);
        if ($anyPattern && (int) $anyPattern->teacher_id !== (int) $preparation->teacher_id) {
            throw new \RuntimeException('commercial_pattern_teacher_conflict');
        }

        if (!in_array((string) $preparation->state, array('prepared', 'checkout_pending'), true)) {
            throw new \InvalidArgumentException('post_intro_invitation_not_ready');
        }

        // The Student chooses before any offer exists. An existing live offer is immutable once
        // payment has started, but an unpaid issued offer may still be re-planned by its own
        // Student: the old snapshot is superseded and its Checkout link expired, never edited.
        $changePlan = false;
        $existingOffer = $this->liveOffer((int) ($preparation->offer_id ?? 0) > 0 ? $repository->offer((int) $preparation->offer_id) : null);
        if (!$existingOffer && (int) ($preparation->continuation_case_id ?? 0) > 0) {
            $existingOffer = $this->liveOffer($repository->offerByContinuationCase((int) $preparation->continuation_case_id));
        }
        // A window that closed before any payment can never be completed: the plan card keeps
        // advertising the snapshot, Checkout must refuse it, and the canonical read hides its
        // unpaid obligations, so the plan looks payable but cannot be paid. Expire that revision
        // and let the normal issuance path quote a fresh one instead of trapping the Student in a
        // plan that no longer exists.
        if ($existingOffer !== null && $this->offerWindowLapsed($existingOffer, $repository)) {
            $lapsedPlan = (string) $existingOffer->plan_kind;
            $preparation = $this->releaseLapsedOffer($existingOffer, $preparation);
            $existingOffer = null;
            if (trim((string) $planKind) === '') $planKind = $lapsedPlan;
            // The plan was already chosen when the lapsed revision was issued, so a two-instalment
            // plan is an existing fact rather than a new opt-in.
            if ($planKind === 'two_instalments') $instalmentsOptIn = true;
            $quoteToken = (string) (new PostIntroPlanQuoteService())->forPreparation($preparation, $studentId)['quote_token'];
        }
        if ($existingOffer) {
            $existingPlan = (string) $existingOffer->plan_kind;
            $requestedPlan = trim((string) $planKind);
            if ($requestedPlan === '') $requestedPlan = $existingPlan;
            if (!in_array($requestedPlan, CommercialRule::PLAN_KINDS, true)) {
                throw new \InvalidArgumentException('plan_unavailable');
            }
            if ($requestedPlan !== $existingPlan) {
                $this->assertPlanChangeable($existingOffer, $repository, $studentId);
                if ($requestedPlan === 'two_instalments' && !$instalmentsOptIn) {
                    throw new \InvalidArgumentException('plan_unavailable');
                }
                $changePlan = true;
            }
            $planKind = $requestedPlan;
            $quoteToken = '';
        } else {
            $planKind = trim((string) $planKind);
            if ($planKind === '') $planKind = 'full';
            if (!in_array($planKind, CommercialRule::PLAN_KINDS, true)) {
                throw new \InvalidArgumentException('plan_unavailable');
            }
            if ($planKind === 'two_instalments' && !$instalmentsOptIn) {
                throw new \InvalidArgumentException('plan_unavailable');
            }
            $quoteToken = trim((string) $quoteToken);
            if (!CommercialOfferQuoteDigest::valid($quoteToken)) {
                throw new \InvalidArgumentException('plan_quote_required');
            }
            $quote = (new PostIntroPlanQuoteService())->forPreparation($preparation, $studentId);
            if (!hash_equals((string) $quote['quote_token'], $quoteToken)) {
                throw new \InvalidArgumentException('plan_quote_stale');
            }
            $selectedOption = null;
            foreach ((array) ($quote['options'] ?? array()) as $option) {
                if ((string) ($option['plan_kind'] ?? '') === $planKind) { $selectedOption = $option; break; }
            }
            if ($selectedOption === null) throw new \InvalidArgumentException('plan_unavailable');

            $now = gmdate('Y-m-d H:i:s');
            $choice = $repository->activePlanChoice((int) $preparation->id);
            if ($choice && (string) $choice->plan_kind !== $planKind) {
                $repository->supersedeActivePlanChoice((int) $preparation->id);
                $choice = null;
            }
            if ($choice) {
                // A pre-offer change of mind is allowed; the offer remains the canonical fact.
                $repository->updatePlanChoice((int) $choice->id, array(
                    'quote_digest' => $quoteToken,
                    'quoted_amount_due_minor' => (int) $selectedOption['amount_minor'],
                    'currency' => (string) $quote['currency'],
                    'chosen_at' => $now,
                    'chosen_by' => $studentUserId,
                ));
            } else {
                try {
                    $repository->insertPlanChoice(array(
                        'uid' => Identifier::uid(),
                        'preparation_id' => (int) $preparation->id,
                        'active_slot' => 1,
                        'student_id' => $studentId,
                        'plan_kind' => $planKind,
                        'quote_digest' => $quoteToken,
                        'quoted_amount_due_minor' => (int) $selectedOption['amount_minor'],
                        'currency' => (string) $quote['currency'],
                        'instalment_due_at' => null,
                        'policy_version' => null,
                        'offer_id' => null,
                        'chosen_at' => $now,
                        'chosen_by' => $studentUserId,
                        'created_at' => $now,
                    ));
                } catch (\Throwable $choiceError) {
                    // Two concurrent submissions may race on the one active slot. The winner is
                    // authoritative; a different requested plan is a conflict, not a second offer.
                    $winner = $repository->activePlanChoice((int) $preparation->id);
                    if (!$winner) throw $choiceError;
                    if ((string) $winner->plan_kind !== $planKind) throw new \InvalidArgumentException('plan_choice_conflict');
                }
            }
        }

        $evidenceAt = $repository->claimStudentActionAt((int) $preparation->id, gmdate('Y-m-d H:i:s'));
        $preparation = $repository->preparation((int) $preparation->id) ?? $preparation;
        // A concurrent submission may have issued the offer between the pre-offer choice check and
        // this refreshed read. The persisted offer is canonical: never redirect a conflicting
        // request into another plan's Checkout.
        if ((int) ($preparation->offer_id ?? 0) > 0) {
            $persistedOffer = $repository->offer((int) $preparation->offer_id);
            // A change request may still be looking at the same (not yet superseded) snapshot.
            $sameOffer = $changePlan && $existingOffer !== null && (int) $persistedOffer?->id === (int) $existingOffer->id;
            if (!$persistedOffer || ((string) $persistedOffer->plan_kind !== $planKind && !$sameOffer)) {
                throw new \InvalidArgumentException('plan_choice_conflict');
            }
        }

        try {
            $this->assertAdultCapacity($preparation, $confirmation, $studentId, $adultAttested);

            $proposalUids = $repository->proposalUids((int) $preparation->proposal_version_id);
            if (!$proposalUids) throw new \RuntimeException('post_intro_proposal_missing');
            $subjectRef = 'booking_request:' . (int) $preparation->booking_request_id;

            if (!$preparation->provisional_event_id) {
                $event = PostIntroSystemActor::run(fn() => (new ProposalAcceptanceService())->record(
                    (string) $proposalUids->family_uid,
                    (string) $proposalUids->option_uid,
                    (int) $proposalUids->version_number,
                    $subjectRef,
                    'authenticated_platform',
                    $evidenceAt,
                    'post-intro-provisional-' . (string) $preparation->uid
                ));
                $preparation = $this->save((int) $preparation->id, array('provisional_event_id' => (int) $event['event_id']));
            }

            if (!$preparation->arrangement_id) {
                $existing = $repository->arrangementForFamily((int) $preparation->proposal_family_id);
                if ($existing) {
                    $preparation = $this->save((int) $preparation->id, array('arrangement_id' => (int) $existing->id));
                } else {
                    $provisional = $repository->provisionalEvent((int) $preparation->provisional_event_id);
                    if (!$provisional) throw new \RuntimeException('post_intro_provisional_acceptance_missing');
                    $accepted = PostIntroSystemActor::run(fn() => (new FinalAcceptanceService())->accept(
                        (int) $preparation->booking_request_id,
                        (int) $preparation->coordination_case_id,
                        (string) $proposalUids->family_uid,
                        (string) $proposalUids->option_uid,
                        (int) $proposalUids->version_number,
                        (string) $provisional->uid,
                        $studentId,
                        $studentUserId,
                        'affirmed',
                        'authenticated_platform',
                        $evidenceAt,
                        'post-intro-final-' . (string) $preparation->uid
                    ));
                    $preparation = $this->save((int) $preparation->id, array('arrangement_id' => (int) $accepted['arrangement_id']));
                }
            }

            // Refuse before any Enrolment conversion, continuation case, offer or Checkout when the
            // accepted arrangement belongs to a different Course than the one being sold.
            $arrangement = $repository->arrangement((int) $preparation->arrangement_id);
            PostIntroCourseContinuity::assertAligned((int) $preparation->standard_course_id, array(
                'arrangement' => $arrangement ? (int) $arrangement->course_id : 0,
            ));

            if (!$preparation->enrolment_id) {
                $existing = $repository->enrolmentForArrangement((int) $preparation->arrangement_id);
                if ($existing) {
                    $preparation = $this->save((int) $preparation->id, array('enrolment_id' => (int) $existing->id));
                } else {
                    $converted = PostIntroSystemActor::run(fn() => (new EnrolmentConversionService())->convert(
                        (int) $preparation->arrangement_id,
                        'post-intro-conversion-' . (string) $preparation->uid
                    ));
                    $preparation = $this->save((int) $preparation->id, array('enrolment_id' => (int) $converted['enrolment_id']));
                }
            }

            $enrolment = $repository->enrolment((int) $preparation->enrolment_id);
            PostIntroCourseContinuity::assertAligned((int) $preparation->standard_course_id, array(
                'enrolment' => $enrolment ? (int) $enrolment->course_id : 0,
            ));

            if (!$preparation->continuation_case_id) {
                $existing = $repository->continuationCaseForIntro((int) $preparation->intro_lesson_id);
                if ($existing) {
                    if ((int) $existing->course_id !== (int) $preparation->standard_course_id) throw new \RuntimeException('continuation_course_conflict');
                    $existingReservation = $repository->reservationForCase((int) $existing->id);
                    if (!$existingReservation) throw new \RuntimeException('continuation_reservation_required');
                    $preparation = $this->save((int) $preparation->id, array(
                        'continuation_case_id' => (int) $existing->id,
                        'reservation_id' => (int) $existingReservation->id,
                    ));
                } else {
                    $decision = (new CanonicalContinuationService())->continueWithTeacher(
                        (int) $preparation->intro_lesson_id,
                        array(
                            'ongoing_course_id' => (int) $preparation->standard_course_id,
                            'evidence_channel' => 'authenticated_platform',
                            'evidence_reference' => 'post-intro:' . (string) $preparation->uid,
                            'evidence_at' => $evidenceAt,
                        ),
                        'post-intro-continuation-' . (string) $preparation->uid
                    );
                    $reservation = $decision['reservation'] ?? null;
                    if (!is_array($reservation) || empty($reservation['reservation_id'])) throw new \RuntimeException('continuation_reservation_required');
                    $preparation = $this->save((int) $preparation->id, array(
                        'continuation_case_id' => (int) $decision['case_id'],
                        'reservation_id' => (int) $reservation['reservation_id'],
                    ));
                }
            }

            // A previous invocation may have committed the continuation case but terminated before
            // saving its reservation. Recover the durable reservation instead of failing forever.
            if ($preparation->continuation_case_id && !(int) $preparation->reservation_id) {
                $existingReservation = $repository->reservationForCase((int) $preparation->continuation_case_id);
                if (!$existingReservation) throw new \RuntimeException('continuation_reservation_required');
                $preparation = $this->save((int) $preparation->id, array('reservation_id' => (int) $existingReservation->id));
            }

            $reservation = $preparation->reservation_id ? $repository->reservationForCase((int) $preparation->continuation_case_id) : null;
            if (!$reservation) throw new \RuntimeException('continuation_reservation_required');
            if (!EmergencySuspensionService::proceedsToOffer((string) $reservation->state, (string) $reservation->expires_at, gmdate('Y-m-d H:i:s'))) {
                $this->expire($preparation);
                throw new \InvalidArgumentException('post_intro_invitation_expired');
            }

            if (!$preparation->pattern_id) {
                // Reuse only the exact pattern materialised from this continuation's slot
                // authority. A broad Student/Course/Teacher lookup can silently apply an old
                // pattern's recurrence to the newly held slot.
                $existing = $repository->patternForSlotAuthority((int) $preparation->slot_authority_id);
                if ($existing) {
                    $this->assertPatternIdentity($preparation, $existing);
                    $preparation = $this->save((int) $preparation->id, array('pattern_id' => (int) $existing->id));
                } else {
                    $any = $repository->activePatternForAnyTeacher($studentId, (int) $preparation->standard_course_id);
                    if ($any) {
                        if ((int) $any->teacher_id !== (int) $preparation->teacher_id) throw new \RuntimeException('commercial_pattern_teacher_conflict');
                        throw new \RuntimeException('commercial_pattern_exists');
                    }
                    $pattern = PostIntroSystemActor::run(fn() => (new CommercialPatternService())->establish(array(
                        'slot_authority_id' => (int) $preparation->slot_authority_id,
                        'course_id' => (int) $preparation->standard_course_id,
                        'evidence_channel' => 'authenticated_platform',
                        'evidence_reference' => 'post-intro:' . (string) $preparation->uid,
                        'evidence_at' => $evidenceAt,
                    ), 'post-intro-pattern-' . (string) $preparation->uid));
                    $preparation = $this->save((int) $preparation->id, array('pattern_id' => (int) $pattern['pattern_id']));
                }
            } else {
                $stored = $repository->pattern((int) $preparation->pattern_id);
                if (!$stored) throw new \RuntimeException('commercial_pattern_conflict');
                $this->assertPatternIdentity($preparation, $stored);
            }

            // A Student who started Checkout but never paid may switch plan. The commercial
            // authority supersedes the unpaid snapshot and expires its hosted link; the refreshed
            // preparation then points at the new payable revision.
            if ($changePlan && $existingOffer !== null) {
                $instalmentDueAt = null;
                $instalmentPolicyVersion = null;
                if ($planKind === 'two_instalments') {
                    $pattern = $repository->pattern((int) $preparation->pattern_id);
                    if (!$pattern) throw new \RuntimeException('commercial_pattern_conflict');
                    $deadline = (new InstalmentDeadlinePolicy())->forPattern($pattern, $evidenceAt);
                    $instalmentDueAt = $deadline['due_at'];
                    $instalmentPolicyVersion = $deadline['policy_version'];
                }
                (new CommercialOfferService())->changePlan(
                    (int) $existingOffer->id,
                    $planKind,
                    $studentId,
                    $instalmentDueAt,
                    $instalmentPolicyVersion
                );
                $preparation = $repository->preparation((int) $preparation->id) ?? $preparation;
                $live = $preparation->offer_id ? $repository->offer((int) $preparation->offer_id) : null;
                if (!$live || (string) $live->plan_kind !== $planKind) {
                    throw new \InvalidArgumentException('plan_choice_conflict');
                }
            }

            if (!$preparation->offer_id) {
                $existing = $repository->offerByContinuationCase((int) $preparation->continuation_case_id);
                // Only a live revision may be re-adopted; an expired or superseded latest row is history.
                if ($existing && !in_array((string) $existing->state, array('issued', 'accepted'), true)) $existing = null;
                if ($existing) {
                    if ((string) $existing->plan_kind !== $planKind) throw new \InvalidArgumentException('plan_choice_conflict');
                    $preparation = $this->save((int) $preparation->id, array('offer_id' => (int) $existing->id, 'offer_uid' => (string) $existing->uid));
                } else {
                    // B2b: the second-instalment deadline is derived only when an administrator
                    // has explicitly configured the approved policy. Unset remains no deadline.
                    $instalmentDueAt = null;
                    $instalmentPolicyVersion = null;
                    if ($planKind === 'two_instalments') {
                        $pattern = $repository->pattern((int) $preparation->pattern_id);
                        if (!$pattern) throw new \RuntimeException('commercial_pattern_conflict');
                        $deadline = (new InstalmentDeadlinePolicy())->forPattern($pattern, $evidenceAt);
                        $instalmentDueAt = $deadline['due_at'];
                        $instalmentPolicyVersion = $deadline['policy_version'];
                    }
                    try {
                        $offer = PostIntroSystemActor::run(fn() => (new CommercialOfferService())->issue(array(
                            'continuation_case_id' => (int) $preparation->continuation_case_id,
                            'product_id' => (int) $preparation->product_id,
                            'region_code' => (string) $preparation->region_code,
                            'plan_kind' => $planKind,
                            'instalment_due_at' => $instalmentDueAt,
                            'instalment_due_date_policy_version' => $instalmentPolicyVersion,
                            'quote_subject' => (string) $preparation->uid,
                            'expected_quote_digest' => $quoteToken,
                            'evidence_channel' => 'authenticated_platform',
                            'evidence_reference' => 'post-intro:' . (string) $preparation->uid,
                            'evidence_at' => $evidenceAt,
                        ), 'post-intro-offer-' . (string) $preparation->uid . '-' . $planKind));
                    } catch (\Throwable $offerError) {
                        if (trim($offerError->getMessage()) !== 'commercial_offer_exists') throw $offerError;
                        $existing = $repository->offerByContinuationCase((int) $preparation->continuation_case_id);
                        if ($existing && !in_array((string) $existing->state, array('issued', 'accepted'), true)) $existing = null;
                        if (!$existing || (string) $existing->plan_kind !== $planKind) throw new \InvalidArgumentException('plan_choice_conflict');
                        $offer = array('offer_id' => (int) $existing->id, 'offer_uid' => (string) $existing->uid);
                    }
                    $preparation = $this->save((int) $preparation->id, array(
                        'offer_id' => (int) $offer['offer_id'],
                        'offer_uid' => (string) $offer['offer_uid'],
                        'state' => 'checkout_pending',
                    ));
                }
            }

            $choice = $repository->activePlanChoice((int) $preparation->id);
            if ($choice && !(int) $choice->offer_id) {
                $changes = array('offer_id' => (int) $preparation->offer_id);
                if ($planKind === 'two_instalments') {
                    $deadline = $repository->instalmentDeadlineForOffer((int) $preparation->offer_id);
                    $changes['instalment_due_at'] = $deadline['due_at'];
                    $changes['policy_version'] = $deadline['policy_version'];
                }
                $repository->updatePlanChoice((int) $choice->id, $changes);
            }

            if (!in_array((string) $preparation->state, array('checkout_pending', 'payment_received', 'activated'), true)) {
                $preparation = $this->save((int) $preparation->id, array(
                    'state' => 'checkout_pending',
                    'exception_code' => null,
                    'exception_detail' => null,
                ));
            }

            $obligations = $repository->obligationsForOffer((int) $preparation->offer_id);
            $first = $this->firstObligation($obligations);

            // A Student-owned discount code is applied through the canonical promotion authority
            // before any hosted Checkout session exists. The browser supplies the code only; every
            // amount, currency and eligibility fact is re-read from the issued offer snapshot.
            $promotionCode = trim((string) $promotionCode);
            if ($promotionCode !== '') {
                // Same budget and surface as the Student promotion REST route: a code must never
                // become a cheap guessing oracle just because it is submitted from this form.
                if (!(new PortalRateLimiter())->allow('commercial_promotion_apply', (string) $studentUserId)) {
                    throw new \InvalidArgumentException('post_intro_promotion_rate_limited');
                }
                try {
                    (new CommercialOfferService())->applyPromotion((int) $first->id, $promotionCode, $studentId);
                } catch (\Throwable $promotionError) {
                    // The controlled status is the only thing that crosses the portal boundary; the
                    // original error is retained as the previous exception for local diagnosis.
                    throw new \InvalidArgumentException(self::promotionFailureStatus($promotionError), 0, $promotionError);
                }
                $preparation = $repository->preparation((int) $preparation->id) ?? $preparation;
                // A 100% code settles the zero-value offer through the internal path, so the
                // enrolment is already paid and must never open a provider Checkout.
                if ((string) $preparation->state === 'payment_received') return array('state' => 'payment_received', 'redirect_url' => null, 'message' => 'payment_received');
                if ((string) $preparation->state === 'activated') return array('state' => 'activated', 'redirect_url' => null, 'message' => 'already_activated');
                // Supersession repoints the preparation at the discounted revision; Checkout must
                // read the payable obligation from that revision, never the retired snapshot.
                $obligations = $repository->obligationsForOffer((int) $preparation->offer_id);
                $first = $this->firstObligation($obligations);
            }

            try {
                $checkout = (new StudentCheckoutInitiationService())->initiate(array('obligation_uid' => (string) $first->uid));
            } catch (\Throwable $checkoutError) {
                if (trim($checkoutError->getMessage()) === 'checkout_unavailable') {
                    return array('state' => 'checkout_pending', 'redirect_url' => null, 'message' => 'checkout_temporarily_unavailable');
                }
                throw $checkoutError;
            }
            if (!empty($checkout['redirect_url'])) {
                return array('state' => 'checkout_pending', 'redirect_url' => (string) $checkout['redirect_url'], 'message' => 'redirect');
            }
            if ((string) ($checkout['checkout_state'] ?? '') === 'unavailable') {
                // The provider explicitly has no usable session. Do not tell the Student that an
                // ambiguous payment is pending; surface the existing temporary-unavailability copy.
                return array('state' => 'checkout_pending', 'redirect_url' => null, 'message' => 'checkout_temporarily_unavailable');
            }
            return array('state' => 'checkout_pending', 'redirect_url' => null, 'message' => 'checkout_pending');
        } catch (\Throwable $error) {
            $message = trim($error->getMessage());
            if ($message === 'adult_attestation_required' || $message === 'guardian_required') throw $error;
            if ($message === 'post_intro_invitation_expired') {
                $this->expire($preparation);
                throw $error;
            }
            // A lapsed place hold is terminal by rule, not retryable: the hold's expiry is derived
            // from the introduction, so no second attempt can recreate capacity. Recording the
            // refusal and telling the Student to contact the academy is the only truthful answer;
            // "please try again" would loop her forever.
            if ($message === 'continuation_reservation_expired') {
                $this->expire($preparation);
                throw new \InvalidArgumentException('post_intro_invitation_expired');
            }
            if (in_array($message, array('plan_choice_conflict', 'plan_change_unavailable', 'plan_quote_stale', 'plan_quote_required', 'plan_unavailable', 'plan_selection_in_progress', 'instalment_due_date_policy_invalid', 'instalment_due_date_schedule_unavailable', 'post_intro_promotion_invalid', 'post_intro_promotion_already_applied', 'post_intro_promotion_offer_closed', 'post_intro_promotion_rate_limited', 'post_intro_promotion_unavailable', 'legacy_review_required', 'source_integrity_conflict', 'source_not_final'), true)) {
                throw $error;
            }
            // A committed idempotent command or a concurrent winner is not a review exception.
            // Leave the preparation actionable so the next Student action converges on the
            // durable result instead of poisoning the invitation until an admin intervenes.
            if ($this->concurrentReplay($error)) {
                $fresh = $this->repository->preparation((int) $preparation->id);
                if ($fresh && (string) $fresh->state === 'payment_received') return array('state' => 'payment_received', 'redirect_url' => null, 'message' => 'payment_received');
                if ($fresh && (string) $fresh->state === 'activated') return array('state' => 'activated', 'redirect_url' => null, 'message' => 'already_activated');
                if ($fresh && (int) $fresh->offer_id > 0) return array('state' => 'checkout_pending', 'redirect_url' => null, 'message' => 'checkout_pending');
                throw $error;
            }
            // A transient failure before verified payment must not strand the Student in a
            // non-actionable exception state. In particular, offer/obligation creation can fail
            // before Stripe is reached; keeping the preparation retryable is what lets the next
            // visit create the missing commercial record. Permanent, explicitly classified
            // workflow errors continue to use the protected exception state above.
            $retryable = !in_array($message, array(
                'commercial_pattern_teacher_conflict', 'commercial_pattern_conflict',
                'continuation_course_conflict', 'continuation_reservation_required',
                'post_intro_proposal_missing', 'post_intro_provisional_acceptance_missing',
                'commercial_obligation_missing', 'commercial_offer_exists',
            ), true);
            if ($retryable) {
                $retryState = (int) ($preparation->offer_id ?? 0) > 0 ? 'checkout_pending' : 'prepared';
                // The Student keeps the calm retry copy, but the refusal itself is not thrown away:
                // the reason travels with the answer as a short reference so the operator (and the
                // next investigation) learns which rule stopped it. A generic failure with no code
                // is what made this defect invisible from the screen for so long.
                $reasonCode = preg_match('/^[a-z0-9_]{1,64}$/D', trim($message)) === 1 ? trim($message) : 'post_intro_unclassified';
                $this->repository->updatePreparation((int) $preparation->id, array(
                    'state' => $retryState,
                    'exception_code' => null,
                    'exception_detail' => null,
                    'last_attempt_at' => gmdate('Y-m-d H:i:s'),
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ));
                $retryableStatus = 'post_intro_retryable';
                throw new \InvalidArgumentException($retryableStatus . ':' . $reasonCode);
            }
            $code = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'post_intro_continuation_failed';
            $this->repository->updatePreparation((int) $preparation->id, array(
                'state' => 'exception',
                'exception_code' => $code,
                'exception_detail' => $code,
                'last_attempt_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ));
            throw $error;
        }
        } finally {
            PostIntroBookingLock::release($studentId);
        }
    }

    /**
     * Administrator executes the continuation on behalf of the Student after an offline agreement.
     *
     * The Student portal is not required: the administrator is the recorded acceptance authority
     * (`administrator_attested`), while the offer, funding, activation and class creation remain
     * the normal commercial/continuation authorities. Payment may stay pending (the Student can
     * pay online later, or staff can settle it in Finance) or be recorded here from a verified
     * offline receipt. No classes exist until verified payment activates the Term.
     *
     * @param array{plan_kind?:string,payment_mode?:string,note?:string,receipt_reference?:string,received_on?:string} $input
     * @return array<string,mixed>
     */
    public function continueAsAdministrator(string $preparationUid, int $administratorUserId, array $input): array {
        foreach (array('dzn_manage_booking_request_coordination', 'dzn_manage_post_intro_automation', 'dzn_finalize_service_arrangements', 'dzn_convert_service_arrangements_to_enrolments', 'dzn_issue_commercial_offers') as $capability) {
            if (!current_user_can($capability)) throw new \RuntimeException('Unauthorized');
        }
        if ($administratorUserId < 1 || $administratorUserId !== (int) get_current_user_id()) throw new \RuntimeException('Administrator attestation actor is unavailable');
        $note = trim((string) ($input['note'] ?? ''));
        if ($note === '' || strlen($note) > 1000) throw new \InvalidArgumentException('Record the administrator agreement note');
        $planKind = trim((string) ($input['plan_kind'] ?? 'full'));
        if ($planKind === '') $planKind = 'full';
        if (!in_array($planKind, CommercialRule::PLAN_KINDS, true)) throw new \InvalidArgumentException('plan_unavailable');
        $paymentMode = (string) ($input['payment_mode'] ?? 'pending');
        if (!in_array($paymentMode, array('pending', 'offline_paid'), true)) throw new \InvalidArgumentException('payment_mode_invalid');
        if ($paymentMode === 'offline_paid' && !current_user_can('dzn_manage_payment_execution')) throw new \RuntimeException('Unauthorized');

        $repository = $this->repository;
        $preparation = $repository->preparationByUid($preparationUid);
        if (!$preparation) throw new \InvalidArgumentException('post_intro_invitation_not_found');
        $studentId = (int) ($preparation->student_id ?? 0);
        if ($studentId < 1) throw new \InvalidArgumentException('student_identity_unresolved');
        PostIntroBookingLock::acquire($studentId);
        try {
        $preparation = $repository->preparationByUid($preparationUid);
        if (!$preparation || (int) $preparation->student_id !== $studentId) throw new \InvalidArgumentException('post_intro_invitation_not_found');
        if ($preparation->exception_code === 'continuation_reservation_expired' || $preparation->state === 'expired') throw new \InvalidArgumentException('post_intro_invitation_expired');
        if ($preparation->state === 'activated') return array('state' => 'activated', 'message' => 'already_activated');
        if ($preparation->state === 'payment_received') return array('state' => 'payment_received', 'message' => 'payment_received');
        if (!in_array((string) $preparation->state, array('prepared', 'checkout_pending'), true)) throw new \InvalidArgumentException('post_intro_invitation_not_ready');
        $confirmation = $repository->confirmationByBooking((int) $preparation->booking_request_id);
        if (!$confirmation || $confirmation->privacy_erased_at !== null) throw new \InvalidArgumentException('post_intro_invitation_not_found');
        $anyPattern = $repository->activePatternForAnyTeacher($studentId, (int) $preparation->standard_course_id);
        if ($anyPattern && (int) $anyPattern->teacher_id !== (int) $preparation->teacher_id) throw new \RuntimeException('commercial_pattern_teacher_conflict');

        $existingOffer = $this->liveOffer((int) ($preparation->offer_id ?? 0) > 0 ? $repository->offer((int) $preparation->offer_id) : null);
        if (!$existingOffer && (int) ($preparation->continuation_case_id ?? 0) > 0) {
            $existingOffer = $this->liveOffer($repository->offerByContinuationCase((int) $preparation->continuation_case_id));
        }
        // See continue(): a lapsed unpaid snapshot is history, never a payable plan.
        if ($existingOffer !== null && $this->offerWindowLapsed($existingOffer, $repository)) {
            $preparation = $this->releaseLapsedOffer($existingOffer, $preparation);
            $existingOffer = null;
        }
        if ($existingOffer) {
            if ((string) $existingOffer->plan_kind !== $planKind) throw new \InvalidArgumentException('plan_choice_conflict');
        } else {
            $quote = (new PostIntroPlanQuoteService())->forPreparation($preparation, $studentId);
            $selectedOption = null;
            foreach ((array) ($quote['options'] ?? array()) as $option) {
                if ((string) ($option['plan_kind'] ?? '') === $planKind) { $selectedOption = $option; break; }
            }
            if ($selectedOption === null) throw new \InvalidArgumentException('plan_unavailable');
            $now = gmdate('Y-m-d H:i:s');
            $choice = $repository->activePlanChoice((int) $preparation->id);
            if ($choice && (string) $choice->plan_kind !== $planKind) {
                $repository->supersedeActivePlanChoice((int) $preparation->id);
                $choice = null;
            }
            if ($choice) {
                $repository->updatePlanChoice((int) $choice->id, array(
                    'quote_digest' => (string) $quote['quote_token'],
                    'quoted_amount_due_minor' => (int) $selectedOption['amount_minor'],
                    'currency' => (string) $quote['currency'],
                    'chosen_at' => $now,
                    'chosen_by' => $administratorUserId,
                ));
            } else {
                try {
                    $repository->insertPlanChoice(array(
                        'uid' => Identifier::uid(),
                        'preparation_id' => (int) $preparation->id,
                        'active_slot' => 1,
                        'student_id' => $studentId,
                        'plan_kind' => $planKind,
                        'quote_digest' => (string) $quote['quote_token'],
                        'quoted_amount_due_minor' => (int) $selectedOption['amount_minor'],
                        'currency' => (string) $quote['currency'],
                        'instalment_due_at' => null,
                        'policy_version' => null,
                        'offer_id' => null,
                        'chosen_at' => $now,
                        'chosen_by' => $administratorUserId,
                        'created_at' => $now,
                    ));
                } catch (\Throwable $choiceError) {
                    $winner = $repository->activePlanChoice((int) $preparation->id);
                    if (!$winner || (string) $winner->plan_kind !== $planKind) throw $choiceError;
                }
            }
        }

        // The strict route requires a Student/guardian principal. The administrator route only
        // needs a recorded adult/minor capacity; if the Student has none, the request's adult
        // self-attestation is the only automatic basis. Anything else stays blocked.
        $capacity = $repository->studentCapacity($studentId);
        if (!$capacity || !in_array((string) $capacity->classification, array('adult', 'minor'), true)) {
            if ((int) ($confirmation->adult_self_attested ?? 0) !== 1) throw new \InvalidArgumentException('student_acceptance_capacity_unresolved');
            (new StudentAcceptanceAuthorityService())->classify(
                $studentId,
                'adult',
                'human_review',
                'reviewer_attestation',
                gmdate('Y-m-d H:i:s'),
                $administratorUserId
            );
        }

        $evidenceAt = gmdate('Y-m-d H:i:s');
        $proposalUids = $repository->proposalUids((int) $preparation->proposal_version_id);
        if (!$proposalUids) throw new \RuntimeException('post_intro_proposal_missing');
        $subjectRef = 'booking_request:' . (int) $preparation->booking_request_id;

        if (!$preparation->provisional_event_id) {
            $event = (new ProposalAcceptanceService())->record(
                (string) $proposalUids->family_uid,
                (string) $proposalUids->option_uid,
                (int) $proposalUids->version_number,
                $subjectRef,
                'phone',
                $evidenceAt,
                'admin-continuation-provisional-' . (string) $preparation->uid
            );
            $preparation = $this->save((int) $preparation->id, array('provisional_event_id' => (int) $event['event_id']));
        }

        if (!$preparation->arrangement_id) {
            $existing = $repository->arrangementForFamily((int) $preparation->proposal_family_id);
            if ($existing) {
                $preparation = $this->save((int) $preparation->id, array('arrangement_id' => (int) $existing->id));
            } else {
                $provisional = $repository->provisionalEvent((int) $preparation->provisional_event_id);
                if (!$provisional) throw new \RuntimeException('post_intro_provisional_acceptance_missing');
                $accepted = (new FinalAcceptanceService())->acceptAttested(
                    (int) $preparation->booking_request_id,
                    (int) $preparation->coordination_case_id,
                    (string) $proposalUids->family_uid,
                    (string) $proposalUids->option_uid,
                    (int) $proposalUids->version_number,
                    (string) $provisional->uid,
                    $studentId,
                    $administratorUserId,
                    array('channel' => 'phone', 'confirmed_at' => $evidenceAt, 'note' => $note),
                    'admin-continuation-final-' . (string) $preparation->uid
                );
                $preparation = $this->save((int) $preparation->id, array('arrangement_id' => (int) $accepted['arrangement_id']));
            }
        }

        // The administrator route must apply the same Course continuity rule as the Student route:
        // a mismatched arrangement never becomes an Enrolment, offer or charge.
        $arrangement = $repository->arrangement((int) $preparation->arrangement_id);
        PostIntroCourseContinuity::assertAligned((int) $preparation->standard_course_id, array(
            'arrangement' => $arrangement ? (int) $arrangement->course_id : 0,
        ));

        if (!$preparation->enrolment_id) {
            $existing = $repository->enrolmentForArrangement((int) $preparation->arrangement_id);
            if ($existing) {
                $preparation = $this->save((int) $preparation->id, array('enrolment_id' => (int) $existing->id));
            } else {
                $converted = (new EnrolmentConversionService())->convert((int) $preparation->arrangement_id, 'admin-continuation-conversion-' . (string) $preparation->uid);
                $preparation = $this->save((int) $preparation->id, array('enrolment_id' => (int) $converted['enrolment_id']));
            }
        }

        $enrolment = $repository->enrolment((int) $preparation->enrolment_id);
        PostIntroCourseContinuity::assertAligned((int) $preparation->standard_course_id, array(
            'enrolment' => $enrolment ? (int) $enrolment->course_id : 0,
        ));

        if (!$preparation->continuation_case_id) {
            $existing = $repository->continuationCaseForIntro((int) $preparation->intro_lesson_id);
            if (!$existing) {
                (new CanonicalContinuationService())->continueAsAdministrator(
                    (int) $preparation->intro_lesson_id,
                    array(
                        'ongoing_course_id' => (int) $preparation->standard_course_id,
                        'evidence_channel' => 'staff_record',
                        'evidence_at' => gmdate('Y-m-d H:i:s'),
                        'evidence_reference' => 'admin-continuation:' . (string) $preparation->uid,
                    ),
                    'admin-continuation-case-' . (string) $preparation->uid
                );
                $existing = $repository->continuationCaseForIntro((int) $preparation->intro_lesson_id);
                if (!$existing) throw new \RuntimeException('continuation_case_missing');
            }
            $existingReservation = $repository->reservationForCase((int) $existing->id);
            if (!$existingReservation) throw new \RuntimeException('continuation_reservation_required');
            $preparation = $this->save((int) $preparation->id, array(
                'continuation_case_id' => (int) $existing->id,
                'reservation_id' => (int) $existingReservation->id,
            ));
        }
        if (!$preparation->reservation_id) {
            $existingReservation = $repository->reservationForCase((int) $preparation->continuation_case_id);
            if (!$existingReservation) throw new \RuntimeException('continuation_reservation_required');
            $preparation = $this->save((int) $preparation->id, array('reservation_id' => (int) $existingReservation->id));
        }
        $reservation = $repository->reservationForCase((int) $preparation->continuation_case_id);
        if (!$reservation || !EmergencySuspensionService::proceedsToOffer((string) $reservation->state, (string) $reservation->expires_at, gmdate('Y-m-d H:i:s'))) {
            $this->expire($preparation);
            throw new \InvalidArgumentException('post_intro_invitation_expired');
        }

        if (!$preparation->pattern_id) {
            $existing = $repository->patternForSlotAuthority((int) $preparation->slot_authority_id);
            if ($existing) {
                $this->assertPatternIdentity($preparation, $existing);
                $preparation = $this->save((int) $preparation->id, array('pattern_id' => (int) $existing->id));
            } else {
                $any = $repository->activePatternForAnyTeacher($studentId, (int) $preparation->standard_course_id);
                if ($any) throw new \RuntimeException('commercial_pattern_exists');
                $pattern = (new CommercialPatternService())->establish(array(
                    'slot_authority_id' => (int) $preparation->slot_authority_id,
                    'course_id' => (int) $preparation->standard_course_id,
                    'evidence_channel' => 'staff_record',
                    'evidence_reference' => 'admin-continuation:' . (string) $preparation->uid,
                    'evidence_at' => $evidenceAt,
                ), 'admin-continuation-pattern-' . (string) $preparation->uid);
                $preparation = $this->save((int) $preparation->id, array('pattern_id' => (int) $pattern['pattern_id']));
            }
        } else {
            $stored = $repository->pattern((int) $preparation->pattern_id);
            if (!$stored) throw new \RuntimeException('commercial_pattern_conflict');
            $this->assertPatternIdentity($preparation, $stored);
        }

        if (!$preparation->offer_id) {
            $existing = $repository->offerByContinuationCase((int) $preparation->continuation_case_id);
            // Only a live revision may be re-adopted; an expired or superseded latest row is history.
            if ($existing && !in_array((string) $existing->state, array('issued', 'accepted'), true)) $existing = null;
            if ($existing) {
                if ((string) $existing->plan_kind !== $planKind) throw new \InvalidArgumentException('plan_choice_conflict');
                $preparation = $this->save((int) $preparation->id, array('offer_id' => (int) $existing->id, 'offer_uid' => (string) $existing->uid));
            } else {
                $instalmentDueAt = null;
                $instalmentPolicyVersion = null;
                if ($planKind === 'two_instalments') {
                    $pattern = $repository->pattern((int) $preparation->pattern_id);
                    if (!$pattern) throw new \RuntimeException('commercial_pattern_conflict');
                    $deadline = (new InstalmentDeadlinePolicy())->forPattern($pattern, $evidenceAt);
                    $instalmentDueAt = $deadline['due_at'];
                    $instalmentPolicyVersion = $deadline['policy_version'];
                }
                $offer = (new CommercialOfferService())->issue(array(
                    'continuation_case_id' => (int) $preparation->continuation_case_id,
                    'product_id' => (int) $preparation->product_id,
                    'region_code' => (string) $preparation->region_code,
                    'plan_kind' => $planKind,
                    'instalment_due_at' => $instalmentDueAt,
                    'instalment_due_date_policy_version' => $instalmentPolicyVersion,
                    'quote_subject' => (string) $preparation->uid,
                    'evidence_channel' => 'staff_record',
                    'evidence_reference' => 'admin-continuation:' . (string) $preparation->uid,
                    'evidence_at' => $evidenceAt,
                ), 'admin-continuation-offer-' . (string) $preparation->uid . '-' . $planKind);
                $preparation = $this->save((int) $preparation->id, array(
                    'offer_id' => (int) $offer['offer_id'],
                    'offer_uid' => (string) $offer['offer_uid'],
                    'state' => 'checkout_pending',
                ));
            }
        }

        $choice = $repository->activePlanChoice((int) $preparation->id);
        if ($choice && !(int) $choice->offer_id) {
            $changes = array('offer_id' => (int) $preparation->offer_id);
            if ($planKind === 'two_instalments') {
                $deadline = $repository->instalmentDeadlineForOffer((int) $preparation->offer_id);
                $changes['instalment_due_at'] = $deadline['due_at'];
                $changes['policy_version'] = $deadline['policy_version'];
            }
            $repository->updatePlanChoice((int) $choice->id, $changes);
        }
        if (!in_array((string) $preparation->state, array('checkout_pending', 'payment_received', 'activated'), true)) {
            $preparation = $this->save((int) $preparation->id, array('state' => 'checkout_pending', 'exception_code' => null, 'exception_detail' => null));
        }

        $offer = $repository->offer((int) $preparation->offer_id);
        if (!$offer) throw new \RuntimeException('commercial_offer_required');
        if ($paymentMode === 'offline_paid') {
            $receipt = trim((string) ($input['receipt_reference'] ?? ''));
            if ($receipt === '') throw new \InvalidArgumentException('manual_payment_evidence_reference_required');
            $receivedOn = trim((string) ($input['received_on'] ?? ''));
            if ($receivedOn === '') $receivedOn = gmdate('Y-m-d');
            (new \Delnavazan\Platform\Core\Application\Finance\ManualPaymentSettlementService())->markStandardPaid(array(
                'offer_uid' => (string) $offer->uid,
                'obligation_sequence' => 1,
                'evidence_reference' => $receipt,
                'received_on' => $receivedOn,
            ), 'admin-continuation-payment-' . (string) $preparation->uid);
            return array(
                'state' => 'payment_received',
                'message' => 'Offline payment recorded. The activation job will create the Enrolment, Term and classes.',
                'offer_uid' => (string) $offer->uid,
                'enrolment_id' => (int) $preparation->enrolment_id,
            );
        }

        return array(
            'state' => 'checkout_pending',
            'message' => 'Agreement recorded and payment created. No classes exist until verified payment.',
            'offer_uid' => (string) $offer->uid,
            'enrolment_id' => (int) $preparation->enrolment_id,
        );
        } finally {
            PostIntroBookingLock::release($studentId);
        }
    }

    private function concurrentReplay(\Throwable $error): bool {
        if ($error instanceof IdempotencyConflictException) return false;
        $message = strtolower(trim($error->getMessage()));
        foreach (array('already accepted', 'duplicate', 'deadlock', 'lock wait timeout') as $needle) {
            if (str_contains($message, $needle)) return true;
        }
        return false;
    }

    /** The offer's first payable obligation, or a controlled integrity failure. */
    private function firstObligation(array $obligations): object {
        $first = null;
        foreach ($obligations as $obligation) {
            if ((int) $obligation->obligation_sequence === 1) { $first = $obligation; break; }
        }
        $first ??= $obligations[0] ?? null;
        if (!$first || trim((string) $first->uid) === '') throw new \RuntimeException('commercial_obligation_missing');
        return $first;
    }

    /**
     * Map the canonical promotion authority's controlled refusals to one safe Student status.
     *
     * The raw reason names codes, offers and internal facts the Student does not own, so it never
     * crosses the portal boundary. The preparation stays actionable: a wrong code is retryable and
     * must not consume the invitation or poison it into the administrator exception queue.
     */
    private static function promotionFailureStatus(\Throwable $error): string {
        $message = trim($error->getMessage());
        if ($message === 'promotion_already_applied') return 'post_intro_promotion_already_applied';
        if ($message === 'promotion_rate_limited') return 'post_intro_promotion_rate_limited';
        if (in_array($message, array(
            'post_intro_promotion_offer_closed',
            'promotion_offer_already_paid', 'promotion_offer_already_started',
            'promotion_offer_expired', 'promotion_offer_superseded', 'promotion_offer_unavailable',
        ), true)) {
            return 'post_intro_promotion_offer_closed';
        }
        if (in_array($message, array(
            'promotion_student_required', 'commercial_obligation_required',
            'promotion_obligation_unavailable', 'commercial_offer_integrity_conflict',
        ), true)) {
            return 'post_intro_promotion_unavailable';
        }
        return $error instanceof \InvalidArgumentException ? 'post_intro_promotion_invalid' : 'post_intro_promotion_unavailable';
    }

    private function assertPatternIdentity(object $preparation, object $pattern): void {
        if ((string) $pattern->state !== 'active'
            || (int) $pattern->student_id !== (int) $preparation->student_id
            || (int) $pattern->course_id !== (int) $preparation->standard_course_id
            || (int) $pattern->source_slot_authority_id !== (int) $preparation->slot_authority_id) {
            throw new \RuntimeException('commercial_pattern_conflict');
        }
        if ((int) $pattern->teacher_id !== (int) $preparation->teacher_id) throw new \RuntimeException('commercial_pattern_teacher_conflict');
    }

    /**
     * A plan may only be replaced while its offer is still genuinely unpaid.
     *
     * Once verified settlement accepts the offer, its pricing snapshot and obligation plan are
     * immutable; a purchase row (even before the webhook lands) is treated the same way.
     */
    private function assertPlanChangeable(object $offer, PostIntroRepository $repository, int $studentId): void {
        if ((int) $offer->beneficiary_student_id !== $studentId || (int) $offer->student_id !== $studentId) {
            throw new \InvalidArgumentException('plan_choice_conflict');
        }
        if ((string) $offer->state !== 'issued'
            || ($offer->expires_at !== null && EmergencySuspensionService::deadlinePassed((string) $offer->expires_at, gmdate('Y-m-d H:i:s')))
            || $repository->purchaseForOffer((int) $offer->id) !== null) {
            throw new \InvalidArgumentException('plan_change_unavailable');
        }
    }

    private function assertAdultCapacity(object $preparation, object $confirmation, int $studentId, bool $adultAttested): void {
        $capacity = $this->repository->studentCapacity($studentId);
        $classification = $capacity ? (string) $capacity->classification : 'unknown';
        if ($classification === 'minor') throw new \InvalidArgumentException('guardian_required');
        if ($classification === 'adult') return;
        $attested = $adultAttested || (int) ($confirmation->adult_self_attested ?? 0) === 1;
        if (!$attested) throw new \InvalidArgumentException('adult_attestation_required');
        PostIntroSystemActor::run(fn(int $actor) => (new StudentAcceptanceAuthorityService())->classify(
            $studentId,
            'adult',
            'self_attestation',
            'authenticated_platform',
            gmdate('Y-m-d H:i:s'),
            $actor
        ));
        $this->repository->snapshotAdultAttestation((int) $preparation->booking_request_id, true);
    }

    private function expire(object $preparation): void {
        $this->repository->updatePreparation((int) $preparation->id, array(
            'state' => 'expired',
            'exception_code' => 'continuation_reservation_expired',
            'exception_detail' => 'The first regular slot hold expired before payment was completed.',
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ));
    }

    /**
     * A lapsed unpaid snapshot is history, not a debt: its window closed before any payment, so
     * Checkout can never complete against it while the plan card keeps advertising it.
     */
    private function offerWindowLapsed(object $offer, PostIntroRepository $repository): bool {
        return (string) $offer->state === 'issued'
            && $offer->expires_at !== null
            && EmergencySuspensionService::deadlinePassed((string) $offer->expires_at, gmdate('Y-m-d H:i:s'))
            && $repository->purchaseForOffer((int) $offer->id) === null;
    }

    /**
     * Only an issued or accepted snapshot is the payable plan. An expired, withdrawn or superseded
     * row is history: re-adopting it would pin the Student's fresh re-opened window to a plan that
     * can no longer be paid or re-planned. The live successor (if any) is read by the caller.
     */
    private function liveOffer(?object $offer): ?object {
        return $offer !== null && in_array((string) $offer->state, array('issued', 'accepted'), true) ? $offer : null;
    }

    /** Expire a lapsed unpaid revision through the commercial authority and detach it. */
    private function releaseLapsedOffer(object $offer, object $preparation): object {
        PostIntroSystemActor::run(fn() => (new CommercialOfferService())->expire(
            (int) $offer->id,
            array(
                'reason_code' => 'offer_window_lapsed',
                'evidence_channel' => 'authenticated_platform',
                'evidence_reference' => 'post-intro:' . (string) $preparation->uid,
                'evidence_at' => gmdate('Y-m-d H:i:s'),
            ),
            'post-intro-offer-lapsed-' . (string) $preparation->uid
        ));
        return $this->save((int) $preparation->id, array(
            'offer_id' => null,
            'offer_uid' => null,
            'state' => 'prepared',
        ));
    }

    private function save(int $id, array $changes): object {
        $current = $this->repository->preparation($id);
        if (!$current) throw new \RuntimeException('post_intro_preparation_missing');
        // A terminal preparation closed by booking cancellation can never be moved back to a
        // live plan/checkout state by a delayed continuation action.
        if ((string) $current->state === 'expired' && (string) ($changes['state'] ?? '') !== 'expired') {
            throw new \InvalidArgumentException('post_intro_invitation_expired');
        }
        $changes['updated_at'] = gmdate('Y-m-d H:i:s');
        $this->repository->updatePreparation($id, $changes);
        $row = $this->repository->preparation($id);
        if (!$row) throw new \RuntimeException('post_intro_preparation_missing');
        return $row;
    }
}
