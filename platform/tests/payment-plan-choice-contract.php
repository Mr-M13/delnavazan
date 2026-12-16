<?php
/**
 * Source contract for B2a: pre-offer plan choice, full-term default, instalment opt-in,
 * single-offer/immutable-plan rules, later-instalment fulfilment and the checkout prerequisite.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$contains = static function (string $source, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($source, $needle), $message . ': ' . $needle);
};
require_once $root . '/src/Core/Application/CanonicalContinuationValidator.php';
require_once $root . '/src/Core/Application/CanonicalContinuationRule.php';

$plugin = $read('delnavazan-platform.php');
$migration = $read('src/Core/Infrastructure/Migration/Migrator.php');
$offer = $read('src/Core/Application/CommercialOfferService.php');
$digest = $read('src/Core/Application/CommercialOfferQuoteDigest.php');
$quote = $read('src/Core/Application/PostIntroPlanQuoteService.php');
$continuation = $read('src/Core/Application/PostIntroContinuationService.php');
$readService = $read('src/Portals/PostIntroStudentReadService.php');
$controller = $read('src/Portals/PostIntroContinuationController.php');
$checkoutInit = $read('src/Core/Application/Checkout/StudentCheckoutInitiationService.php');
$checkoutRead = $read('src/Core/Application/Checkout/StudentCommercialCheckoutReadService.php');
$settlement = $read('src/Integrations/PostIntroSettlementHook.php');
$worker = $read('src/Integrations/PostIntroActivationWorker.php');
$activation = $read('src/Core/Application/PostIntroActivationService.php');
$fulfilment = $read('src/Core/Application/PostIntroFulfilmentReadService.php');
$paymentService = $read('src/Core/Application/CommercialPaymentService.php');
$theme = $read('../theme/template-parts/portal/post-intro.php');
$checkoutUi = $read('../theme/assets/js/checkout.js');
$payments = $read('../theme/template-parts/portal/payments.php');

$assert(str_contains($plugin, "DZN_PLATFORM_SCHEMA_VERSION', '65'"), 'The current additive schema must remain published');
$contains($migration, array(
    "'052_payment_plan_choice'", 'install_payment_plan_choice', 'verify_payment_plan_choice_schema',
    'post_intro_plan_choices', 'preparation_active', 'quote_digest', 'funding_target', 'funding_materialised',
), 'B2a migration must be additive and verifiable');
$assert(strpos($migration, 'DELETE FROM {$p}commercial_offers') === false, 'B2a must not delete existing offers');

// Quote is an owner-bound read and a stale guard, never an authority credential.
$contains($quote, array('forPreparation', 'student_id', 'resolvePrice', 'grantedFor', 'quote_token', 'CommercialOfferQuoteDigest::make'), 'quote must revalidate ownership and canonical pricing');
$contains($digest, array('stale-quote guard', 'never an authorisation credential', 'hash', 'VERSION'), 'quote digest must be a stale guard only');
$contains($offer, array("'expected_quote_digest'", "'quote_subject'", "plan_quote_stale", "commercial_offer_exists", 'offersForContinuation'), 'offer issuance must recheck the quote and refuse a second live offer');
$assert(strpos($offer, "expected_quote_digest' =>") === false, 'client cannot supply the digest as a trusted payload field');

// Full is the default; two instalments require an explicit opt-in and the selected offer is immutable.
$contains($continuation, array(
    "if (\$planKind === '') \$planKind = 'full'", "plan_unavailable", '$instalmentsOptIn',
    "plan_choice_conflict", 'activePlanChoice', 'insertPlanChoice', 'supersedeActivePlanChoice',
    "'plan_kind' => \$planKind", 'expected_quote_digest',
), 'continuation must default to full, require opt-in for two, and lock the offer plan');
$contains($continuation, array(
    'function liveOffer(',
    "in_array((string) \$offer->state, array('issued', 'accepted'), true)",
), 'only an issued or accepted snapshot may be re-adopted as the payable plan');
$assert(substr_count($continuation, '$this->liveOffer(') >= 2, 'both the Student and administrator continuation paths must ignore expired, withdrawn and superseded snapshots');
$contains($controller, array("'plan_kind'", "'quote_token'", "'instalments_opt_in'", "'plan_choice_conflict'", "'plan_quote_stale'"), 'controller must carry and safely report the plan choice');
$contains($readService, array('plan_options', 'quote_token', 'plan_locked', 'selected_plan_kind', 'term_label'), 'portal read must expose quoted options and the locked plan');
$contains($readService, array('if ($actionable && !$offer)', 'PostIntroPlanQuoteService'), 'the student read must quote the plan chooser before any offer exists');
$contains($readService, array("if (\$offer !== null && !in_array((string) \$offer->state, array('issued', 'accepted'), true)) \$offer = null;"), 'the student card must treat an expired, withdrawn or superseded pointer as history');
$contains($readService, array('$reservation = $this->repository->reservationForCase($caseId)', 'return (string) $reservation->expires_at;'), 'the advertised payment window must be the stored reservation expiry, so a re-opened hold is live');

// Full term is primary; instalments are a secondary explicit opt-in.
$contains($theme, array('پرداخت کامل ترم', 'پرداخت در دو قسط (اختیاری)', 'instalments_opt_in', 'name="plan_kind" value="full"', 'name="plan_kind" value="two_instalments"', 'quote_token'), 'theme must render full payment first and instalments as an opt-in');
$assert(strpos($theme, 'checked') === false || strpos($theme, 'plan_kind" value="two_instalments"') > strpos($theme, 'پرداخت کامل ترم'), 'instalments must not be preselected');

// Normal Checkout for tranche 2 waits for its predecessor; reconciliation is a separate seam.
$contains($checkoutInit, array("'checkout_prerequisite_pending'", 'obligation_sequence', 'prerequisites_satisfied', 'CommercialTermFundingService', "\$state === 'issued' && \$expired"), 'student Checkout must refuse an out-of-sequence instalment and bound only the initial issued window');
$contains($checkoutRead, array("\$offerState==='accepted'", 'offer_expires_at'), 'the portal read must keep an accepted commitment payable after the initial hold');
$contains($paymentService, array("(string)\$offer->state==='issued'&&\$offer->expires_at!==null", 'late_payment_after_offer_window'), 'later accepted-offer settlements must not be rejected by the initial hold');
$contains($checkoutRead, array('prerequisite_satisfied', 'prerequisite_pending', 'paid_prerequisite_pending', 'term_paid', 'outstanding_minor', 'term_sequence'), 'portal read must expose the prerequisite and term balance');
$assert(strpos($checkoutInit, '->ingest(') === false, 'Checkout initiation must not settle payment');
$assert(strpos($checkoutRead, '->ingest(') === false, 'Checkout read must not settle payment');

// Later settlement must converge, not be lost when a worker completes an earlier target.
$contains($settlement, array('effectiveSessions', 'funding_target', 'funding_materialised', 'state === \'running\'', 'additional_funding', 'activeJobForPurchase'), 'settlement hook must raise the target under the job lock');
$contains($worker, array('effectiveSessions', 'funding_materialised', 'additional_funding_pending', 'retryable', 'completed', '->job((int) $job->id, true)', 'funding_target'), 'worker must lock the job and requeue when more sessions became effective');
$contains($fulfilment, array('awaiting_next_instalment', 'next_instalment_due', 'effective_lesson_count'), 'the fulfilment projection must distinguish a half-funded two-instalment Term from a provisioning failure');
$contains($activation, array('effectiveSessions', 'commercial_funding_not_effective', '$count = min(52, $effectiveSessions)', 'new_lessons'), 'activation must materialise only the effective sessions');
$assert(!str_contains($activation, '$this->notify($preparation') && !str_contains($activation, 'post_intro_activated'), 'the retired post-intro activation notification must not be queued');

// Term-level wording, not an "instalment" label for a full payment.
$contains($checkoutUi, array('termLabel', 'term_paid', 'پرداخت ترم بعد', 'پرداخت کامل ترم', 'قسط '), 'student account must use term-level payment wording');
$contains($payments, array('وضعیت پرداخت ترم', 'data-dzn-student-checkout'), 'account summary must use term-level labels and the existing checkout root');
$assert(strpos($payments, 'data-checkout-list') !== false && strpos($payments, 'data-checkout-list') < strpos($payments, 'dzn-checkout__promotion'), 'the payment action must precede the discount field');
$contains($payments, array('<div class="dzn-checkout__promotion" data-promotion>', 'data-promotion-label', 'کد تخفیف'), 'the discount field must stay inside the checkout payment area rather than a separate collapsible section');
$assert(strpos($payments, '<details') === false, 'the discount field must not be a separate collapsed section');
$contains($checkoutUi, array('function stateBadge', "'در انتظار پرداخت'"), 'each instalment row must use one short state badge instead of repeating its title');
$assert(strpos($checkoutUi, 'innerHTML') === false, 'payment UI must not render untrusted HTML');

// No new checkout path and no live Stripe configuration change.
$controllerSources = $read('src/Portals/StudentCheckoutController.php');
$contains($controllerSources, array("'/student/commercial-checkout'", "'/student/checkout'"), 'the existing owner-bound Checkout routes must remain the only path');
$assert(substr_count($controllerSources, "'/student/checkout'") === 1, 'there must be one student Checkout command route');

// The Student plan card shows the live plan only: expired, withdrawn and superseded
// snapshots are history and must never appear as a second obligation set.
$commercialRead = $read('src/Core/Application/Checkout/StudentCommercialCheckoutReadService.php');
$contains($commercialRead, array("in_array((string)\$offer->state,array('issued','accepted'),true)"), 'the portal must list only live offers');
$assert(strpos($commercialRead, "'superseded')continue") === false, 'the portal must not rely on skipping only superseded snapshots');
// An issued offer past its window is a lapsed plan, not a debt: an unpaid one must not show
// instalments the Student cannot settle, which is what made the portal disagree with the
// Students directory's Payment column.
$contains($commercialRead, array(
    "\$offerExpired=\$offerState==='issued'",
    'if($offerExpired&&$paidObligations===0)continue;',
), 'an issued offer past its expiry must not present unpaid instalments as owed');

// The payment deadline is the canonical five-week window measured from the introduction boundary.
// A new offer must carry that deadline instead of the shorter slot hold, and live legacy holds are
// upgraded once, conditionally and with one audit record each; a released hold is never revived.
$rule = $read('src/Core/Application/CanonicalContinuationRule.php');
$contains($rule, array('public const HOLD_DAYS=35', 'public const PREVIOUS_HOLD_DAYS=30', 'function expiresAt', 'function acceptsFrozenExpiry'), 'the canonical window must stay five weeks with the old windows retained for frozen holds');
$contains($rule, array(
    "public const REOPEN_RULE_VERSION='canonical_continuation_reopen_v1'",
    'function reopenExpiresAt(string $now,int $days):string',
), 'an operator re-open must carry its own rule version and a fresh bounded window helper');
$assert(\Delnavazan\Platform\Core\Application\CanonicalContinuationRule::reopenExpiresAt('2026-12-11 10:00:00', 7) === '2026-12-18 10:00:00', 'the re-open expiry must be exactly the requested number of days from the re-open instant');
$contains($offer, array('CanonicalContinuationRule::expiresAt((string)$case->intro_ends_at_utc)'), 'a new offer must derive its deadline from the introduction boundary');
$contains($offer, array('max(CanonicalContinuationRule::expiresAt((string)$case->intro_ends_at_utc),(string)$reservation->expires_at)'), 'a re-opened live hold must carry its later window into the offer deadline');
$assert(strpos($offer, "'expires_at'=>(string)\$reservation->expires_at") === false, 'a new offer must not copy the slot hold as its payment deadline');
$contains($migration, array(
    "'092_canonical_continuation_five_week_window'",
    'install_canonical_continuation_five_week_window',
    'verify_canonical_continuation_five_week_window',
    'canonical_continuation.reservation_extended',
    "WHERE id=%d AND state='active' AND expires_at=%s",
    "o.state='issued' AND o.expires_at>%s",
), 'the legacy-window upgrade must extend only live holds and their live offers');
$contains($migration, array(
    "'continuation_reservation'",
    'canonical_continuation.reservation_window_verified',
    'canonical_continuation_five_week_window_verified',
), 'a partial extension must recover its audit evidence without repeating it');
$auditTypes = array();
preg_match_all("/'aggregate_type'\\s*=>\\s*'([^']+)'/", $migration, $auditTypes);
$assert($auditTypes[1] !== array(), 'the migration must keep its audited aggregate types discoverable');
foreach (array_unique($auditTypes[1]) as $auditType) {
    $assert(strlen($auditType) <= 32, 'platform_audit_events.aggregate_type is varchar(32), got ' . $auditType);
}

// One payment card per pending registration: one plan selector, one optional discount field,
// one summary and one primary action. The pending plan chooser and the commercial checkout list
// never render on the same screen, and home links to the payments screen instead of a second form.
$assert(substr_count($theme, 'name="plan_kind"') === 2, 'the plan selector must be the only plan choice');
$assert(substr_count($theme, 'name="promotion_code"') === 1, 'the card must render one discount field');
$assert(substr_count($theme, 'name="instalments_opt_in"') === 1, 'the card must carry the instalment opt-in once');
$assert(substr_count($theme, 'ادامه به پرداخت') === 1, 'the card must expose one primary payment action');
$assert(strpos($theme, 'class="dzn-post-intro__checkout-card"') !== false, 'plan, discount and action must live in one card');
$shell = $read('../theme/template-parts/portal/shell.php');
$assert(strpos($shell, "'intro' => \$payable_intro") !== false, 'the payments screen must pass the pending intro card into the payments component');
$assert(strpos($shell, 'dzn-post-intro__home-link') !== false && strpos($shell, 'رفتن به پرداخت') !== false, 'home must link to payments instead of rendering a second payment form');
$assert(strpos($payments, 'dzn-payments__intro-card') !== false, 'the payments screen must host the single intro card');
$assert(substr_count($payments, 'data-dzn-student-checkout') === 1, 'the intro card and the commercial checkout list must be mutually exclusive');

// 2026-12-11 payments-cosmetics: the card keeps only essential guidance. The removed captions
// stay gone, the class detail is the Student's own slot, the two-instalment option shows each
// tranche plus the total, an applied code is confirmed prominently with a remove control, and the
// payment-history section never renders beside an actionable intro card.
$assert(strpos($theme, 'پیش از پرداخت یا پذیرش') === false, 'the booking-time terms line must not repeat on the payment card');
$assert(strpos($theme, 'طرح پرداخت قبلی شما هنوز') === false, 'the unpaid-plan-change warning must be gone');
$assert(strpos($theme, 'dzn-post-intro__detail') !== false, 'the class detail must render the chosen slot as detail, not a helper caption');
$assert(strpos($theme, 'جمع = ') !== false, 'the two-instalment option must show the split total');
$assert(strpos($theme, 'کد تخفیف روی این طرح اعمال شده است.') !== false && strpos($theme, 'name="remove_promotion"') !== false, 'an applied code must be confirmed prominently with a remove control');
$assert(substr_count($payments, 'dzn-payments__history') === 2, 'payment history must not render while the intro card is active');
$assert(strpos($payments, 'لغو ترم، لغو اشتراک') === false, 'the cancellation disclaimer must be gone');

echo "Payment plan choice contract passed\n";
