<?php
/** Direct no-intro Term renewal authority source contract (operator-triggered "Send payment link"). */
$root=dirname(__DIR__);
$plugin=file_get_contents($root.'/delnavazan-platform.php');
$migration=file_get_contents($root.'/src/Core/Infrastructure/Migration/Migrator.php');
$rule=file_get_contents($root.'/src/Core/Application/CommercialRule.php');
$validator=file_get_contents($root.'/src/Core/Application/CanonicalEnrolmentLifecycleValidator.php');
$offer=file_get_contents($root.'/src/Core/Application/CommercialOfferService.php');
$capacity=file_get_contents($root.'/src/Core/Application/CommercialCapacityService.php');
$commitment=file_get_contents($root.'/src/Core/Application/CommercialCommitmentValidator.php');
$commandShape=file_get_contents($root.'/src/Core/Application/CommercialCommandShape.php');
$directEnrol=file_get_contents($root.'/src/Core/Application/DirectEnrolmentService.php');
$directActivation=file_get_contents($root.'/src/Core/Application/DirectTermActivationService.php');
$continuation=file_get_contents($root.'/src/Core/Application/DirectTermContinuationService.php');
$policy=file_get_contents($root.'/src/Core/Application/InstalmentDeadlinePolicy.php');
$settlementHook=file_get_contents($root.'/src/Integrations/DirectTermSettlementHook.php');
$worker=file_get_contents($root.'/src/Integrations/DirectTermActivationWorker.php');
$directCommand=file_get_contents($root.'/src/Admin/Cli/DirectTermCommand.php');
$systemActor=file_get_contents($root.'/src/Core/Application/DirectTermSystemActor.php');
$teacherAssignment=file_get_contents($root.'/src/Core/Application/TeacherAssignmentService.php');
$payment=file_get_contents($root.'/src/Core/Application/CommercialPaymentService.php');
$provision=file_get_contents($root.'/src/Core/Application/DirectTermProvisioningService.php');
$import=file_get_contents($root.'/src/Core/Application/HistoricalEnrolmentImportService.php');
$checkout=file_get_contents($root.'/src/Core/Application/Checkout/StudentCheckoutInitiationService.php');
$schedulesRepo=file_get_contents($root.'/src/Core/Infrastructure/Repository/CanonicalLessonScheduleRepository.php');
$lessonAuthority=file_get_contents($root.'/src/Core/Application/CanonicalLessonAuthorityService.php');
$portalOwner=file_get_contents($root.'/src/Core/Application/PortalOwnerReadPorts.php');
$studentPortal=file_get_contents($root.'/src/Core/Application/CanonicalStudentEnrolmentPortalReadPort.php');
$fulfilment=file_get_contents($root.'/src/Core/Application/PostIntroFulfilmentReadService.php');
$quick=file_get_contents($root.'/src/Core/Application/AcademyQuickActionService.php');
$academyController=file_get_contents($root.'/src/Admin/Controller/AcademyTabController.php');
$academyView=file_get_contents($root.'/src/Admin/View/AcademyTabView.php');
$academyRead=file_get_contents($root.'/src/Core/Application/AcademyTabReadService.php');
$workspaceController=file_get_contents($root.'/src/Admin/Controller/EnrolmentWorkspaceController.php');
$workspaceView=file_get_contents($root.'/src/Admin/View/EnrolmentWorkspaceView.php');

// The direct-Term surface is operator-triggered, not an automatic continuation: it issues a
// direct_term offer against an already-created canonical Term and lets the Student settle it.
if(!str_contains($directEnrol,'dzn_create_direct_enrolments'))throw new RuntimeException('The direct enrolment authority must be gated by its own capability');
if(!str_contains($directEnrol,"'operator_term_renewal'")&&!str_contains($directEnrol,'operator_term_renewal'))throw new RuntimeException('The direct source marker must be the fixed operator_term_renewal value');

// Migration identity: 095 (direct enrolment authority) and 096 (direct-term activation jobs) are
// registered at all four points and stay additive-only and provider-neutral.
foreach(array(
    '095_direct_enrolment_authority','install_direct_enrolment_authority','verify_direct_enrolment_authority_schema',
    'enrolment_direct_commands','direct_source',
    '096_direct_term_activation','install_direct_term_activation','verify_direct_term_activation_schema',
    'direct_term_activation_jobs','dzn_create_direct_enrolments',
) as $needle) if(!str_contains($migration,$needle))throw new RuntimeException('Missing direct-Term migration contract: '.$needle);
if(!str_contains($migration,"if(!in_array('095_direct_enrolment_authority',\$done,true)){")||!str_contains($migration,'self::install_direct_enrolment_authority();'))throw new RuntimeException('Migration 095 must be installed through its own install function');
if(!str_contains($migration,"if(!in_array('096_direct_term_activation',\$done,true)){")||!str_contains($migration,'self::install_direct_term_activation();'))throw new RuntimeException('Migration 096 must be installed through its own install function');
if(substr_count($migration,'self::verify_direct_enrolment_authority_schema();')<2)throw new RuntimeException('Migration 095 must invoke its schema verifier at install and on the verify chain');
if(substr_count($migration,'self::verify_direct_term_activation_schema();')<2)throw new RuntimeException('Migration 096 must invoke its schema verifier at install and on the verify chain');
$install095=substr($migration,strpos($migration,'private static function install_direct_enrolment_authority'),strpos($migration,'private static function verify_direct_enrolment_authority_schema')-strpos($migration,'private static function install_direct_enrolment_authority'));
if(str_contains($install095,'UPDATE ')||str_contains($install095,'INSERT INTO'))throw new RuntimeException('Migration 095 must be additive only');
$install096=substr($migration,strpos($migration,'private static function install_direct_term_activation'),strpos($migration,'private static function verify_direct_term_activation_schema')-strpos($migration,'private static function install_direct_term_activation'));
if(str_contains($install096,'UPDATE ')||str_contains($install096,'INSERT INTO'))throw new RuntimeException('Migration 096 must be additive only');
if(stripos($install095.$install096,'stripe')!==false||stripos($install095.$install096,'google')!==false||stripos($install095.$install096,'webhook')!==false)throw new RuntimeException('Direct-Term storage must stay provider-neutral');

// The validator relaxation is scoped to the explicit direct_source marker, never a bare NULL
// accepted_service_arrangement_id.
if(!str_contains($validator,'isDirect')||!str_contains($validator,'direct_source'))throw new RuntimeException('The canonical lifecycle validator must branch on the direct_source marker');
if(!str_contains($validator,'direct_term_enrolment_established')||!str_contains($validator,'direct_term_authority'))throw new RuntimeException('A direct enrolment must record its own first-event reason and evidence channel');
if(!str_contains($directEnrol,'accepted_service_arrangement_id'))throw new RuntimeException('The direct enrolment authority must persist the explicit arrangement-less canonical row');

// The direct offer, capacity claim and teacher assignment are all source_kind/assignment_origin distinct.
if(!str_contains($offer,"'direct_term'"))throw new RuntimeException('The direct offer must carry source_kind direct_term');
if(!str_contains($capacity,'establishDirectClaimFromTerm')||!str_contains($capacity,'direct_term_offer_required'))throw new RuntimeException('The direct capacity claim must reject a non-direct offer');
if(!str_contains($commitment,"'direct_term'"))throw new RuntimeException('The commitment validator must accept a direct_term claim with a null predecessor');
if(!str_contains($commandShape,'DIRECT_ESTABLISH')||!str_contains($commandShape,'establish_direct_protected_capacity'))throw new RuntimeException('The direct claim command must have its own command shape');
if(!str_contains($teacherAssignment,'direct_term_assignment'))throw new RuntimeException('The direct teacher assignment must carry its own assignment origin');

// The settlement hook fires only for direct_term offers, inside the payment transaction, and enqueues
// a durable job rather than activating inline.
if(!str_contains($payment,"dzn_direct_term_after_entitlement_issued")||!str_contains($payment,"source_kind==='direct_term'"))throw new RuntimeException('The settlement must dispatch the direct-Term hook only for direct_term offers');
if(!str_contains($settlementHook,'dzn_direct_term_after_entitlement_issued'))throw new RuntimeException('The direct settlement hook must register its dispatch');
if(!str_contains($settlementHook,'insertJob'))throw new RuntimeException('The direct settlement hook must enqueue a durable job, not activate inline');

// The activation chain is claim → bind → recurring, with a manual collection mode (operator-triggered).
if(!str_contains($directActivation,'establishDirectClaimFromTerm')||!str_contains($directActivation,'bindEntitlementToExistingTerm')||!str_contains($directActivation,'RecurringEnrolmentService'))throw new RuntimeException('The direct activation must chain claim → bind → recurring');
if(!str_contains($directActivation,"'manual'"))throw new RuntimeException('The direct renewal must default to a manual collection mode');

// The automation actor holds exactly the three authorities it needs and nothing operator-only.
foreach(array('dzn_manage_commercial_capacity','dzn_bind_commercial_term_funding','dzn_manage_recurring_enrolments') as $cap) if(!str_contains($systemActor,$cap))throw new RuntimeException('The direct-Term automation actor is missing a required capability: '.$cap);
if(!str_contains($systemActor,'FORBIDDEN_CAPABILITIES')||!str_contains($systemActor,"'dzn_manage_payment_execution'"))throw new RuntimeException('The direct-Term automation actor must forbid payment execution/providers');

// Registration: the hook, worker and CLI command are wired into the plugin bootstrap.
if(!str_contains($plugin,'DirectTermSettlementHook::register()')||!str_contains($plugin,'DirectTermActivationWorker::register()')||!str_contains($plugin,'DirectTermCommand::register()'))throw new RuntimeException('The direct-Term hook, worker and CLI command must be registered in the plugin bootstrap');
if(!str_contains($plugin,"defined( 'WP_CLI' )")||!str_contains($plugin,'DirectTermCommand::register()'))throw new RuntimeException('The direct-Term provisioning command must be WP-CLI only');
if(!str_contains($directCommand,"RETRY_CONFIRM = 'RETRY_DIRECT_TERM_JOB'")||!str_contains($directCommand,'function retry_job(')||!str_contains($directCommand,'DirectTermActivationWorker::requeue($jobId)')||!str_contains($directCommand,'DirectTermActivationWorker::runJob($jobId)'))throw new RuntimeException('The direct-Term operator retry command must requeue and execute one failed job through the existing worker');
if(!str_contains($directCommand,"current_user_can('manage_options')")||!str_contains($directCommand,'Invalid confirmation token')||!str_contains($directCommand,'No change made.')||!str_contains($directCommand,'DRY_RUN job='))throw new RuntimeException('The direct-Term retry command must be admin-only, report-first and refuse an invalid confirmation token');
if(preg_match('/\b(UPDATE|INSERT\s+INTO|DELETE\s+FROM)\b/i',$directCommand)===1)throw new RuntimeException('The direct-Term retry command must not write SQL directly; it delegates to the worker/activation authorities');

// The provisioning authority walks the full canonical chain at creation: establish enrolment →
// create Term → activate enrolment+Term → assign teacher → createStandard+schedule the 12 sessions →
// establish the recurring pattern. Every sub-key derives from the Term UID so retries converge.
if(!str_contains($provision,'DirectEnrolmentService')||!str_contains($provision,'CanonicalTermAuthorityService'))throw new RuntimeException('The provisioning authority must establish the enrolment and create the canonical Term');
if(!str_contains($provision,'CanonicalEnrolmentLifecycleService')||!str_contains($provision,'assignDirect')||!str_contains($provision,'createStandard')||!str_contains($provision,'establishDirect'))throw new RuntimeException('The provisioning authority must activate, assign, schedule and pattern at creation');
if(!str_contains($provision,"'direct-term-'")||!str_contains($provision,'->uid'))throw new RuntimeException('The provisioning keys must derive from the Term UID (stable across retries)');

// Fundable preflight: the Term must be the exact applicable, unfunded Term carrying all 12 canonical
// sessions for the correct Teacher before a payment link is offered (finding 3).
if(!str_contains($continuation,'assertFundable'))throw new RuntimeException('The operator payment-link flow must prove the Term fundable before offering checkout');
if(!str_contains($continuation,'fundingPlanForTerm')||!str_contains($continuation,'direct_term_not_fundable'))throw new RuntimeException('The fundable preflight must reject an already-funded Term');
if(!str_contains($continuation,'applicableVersionsForTerm')||!str_contains($continuation,'direct_term_sessions_incomplete'))throw new RuntimeException('The fundable preflight must require the full canonical session set');
if(!str_contains($continuation,'direct_term_teacher_mismatch'))throw new RuntimeException('The fundable preflight must require the correct Teacher');

// The operator note is retained as durable audit evidence and the link is delivered through the
// existing student notification surface with the actual delivery state reported back (finding 1).
if(!str_contains($continuation,'recordPaymentLinkAudit')||!str_contains($continuation,'direct_term.payment_link_sent'))throw new RuntimeException('The operator note must be retained as an audit event');
if(!str_contains($continuation,'notifyStudent'))throw new RuntimeException('The payment link must be delivered through the student notification surface');
$deliveryService=file_get_contents($root.'/src/Core/Application/DirectTermPaymentLinkDeliveryService.php');
if(!str_contains($deliveryService,'direct_term.payment_link.student'))throw new RuntimeException('The payment link must use the reviewed direct-Term notification event');
if(!str_contains($continuation,"'delivery'"))throw new RuntimeException('The payment-link flow must report the actual delivery state');

// Historic import routes a direct renewal (no completed classes, the standard allocation) through the
// provisioning authority; historical imports keep the legacy path for audit (finding 1).
if(!str_contains($import,'importDirectRenewal')||!str_contains($import,'DirectTermProvisioningService'))throw new RuntimeException('A direct-renewal import must route through the provisioning authority');

// --- Third-review regressions (structural proofs; the runtime harness exercises the count branch) ---

// Fix 1: the exact-session rule is scoped to source_kind direct_term, so the flexible q_succession
// path keeps its "never more than committed" guard and a partial claim is not rejected.
if(!str_contains($commitment,"source_kind==='direct_term'")||!str_contains($commitment,'interval_count!==(int)$claim->committed_sessions'))throw new RuntimeException('The commitment validator must scope exact session equality to direct_term claims');

// Fix 2: schedule revision/release is refused while a direct-term checkout session is still open.
$schedule=file_get_contents($root.'/src/Core/Application/CanonicalLessonScheduleService.php');
if(!str_contains($schedule,'assertDirectTermCheckoutClosed'))throw new RuntimeException('The schedule authority must gate revision/release on an open direct-term checkout');
if(!str_contains($schedule,'direct_term_checkout_open'))throw new RuntimeException('An open direct-term checkout must refuse a schedule change with a controlled code');

// Fix 4: a successor Term keys distinctly from its predecessor and reuses the already-active pattern.
if(!str_contains($provision,"'-term-'")||!str_contains($provision,'$latest->id'))throw new RuntimeException('A successor Term must use a key distinct from its predecessor');
if(!str_contains($provision,'patternForAnchorTerm')||!str_contains($provision,'activePatternFor'))throw new RuntimeException('The provisioning authority must reuse an already-active pattern for a successor Term');

// Fix 5: the active-legacy duplicate guard runs BEFORE the direct-renewal branch (a fresh legacy
// duplicate is refused, while a canonical retry is left free to reuse its own partial work).
if(strpos($import,'$this->assertNoDuplicate($data);')===false)throw new RuntimeException('The import must keep its active-legacy duplicate guard');
if(strpos($import,'$this->assertNoDuplicate($data);')>strpos($import,'$this->importDirectRenewal('))throw new RuntimeException('The active-legacy duplicate guard must run before the direct-renewal branch');

// --- Fourth-review regressions (structural proofs) ---

// P1-1: activation, lesson and schedule commands for a Term use a Term-scoped seed, so a successor
// Term never reuses its predecessor's keys (which embed a different Term identity in their payload).
if(!str_contains($provision,'$termSeed')||!str_contains($provision,'->uid'))throw new RuntimeException('The provisioning authority must scope activation/lesson/schedule keys to the Term UID');

// P1-2: the recurring pattern and recurring enrolment are per-Enrolment and reused for a successor
// Term instead of being re-established (which would collide or create a second recurring enrolment).
if(!str_contains($continuation,'patternForAnchorTerm')||!str_contains($continuation,'activePatternFor'))throw new RuntimeException('Send-payment-link must reuse an existing active pattern for a successor Term');
if(!str_contains($capacity,'activePatternFor'))throw new RuntimeException('The direct claim must fall back to the Enrolment active pattern for a successor Term');
if(!str_contains($directActivation,'byEnrolment'))throw new RuntimeException('The activation must reuse an existing recurring enrolment instead of establishing a second one');

// P1-3: schedule revision/release holds the commercial account root before reading checkout state
// (serializing against checkout initiation) and treats a completed-but-unsettled session as still live.
// The completed check must read the LATEST session (reconciliation clears active_slot on completion),
// and a settled-but-unfunded Term (pre-claim window) must stay frozen too.
if(!str_contains($schedule,'holdDirectTermCheckoutGuard')||!str_contains($schedule,'lockAccountRoot'))throw new RuntimeException('The schedule authority must serialize its checkout guard on the commercial account root');
if(!str_contains($schedule,'latestForObligation'))throw new RuntimeException('The schedule authority must read the latest checkout session (reconciliation clears active_slot on completion)');
if(!str_contains($schedule,'settlementForObligation')||!str_contains($schedule,"state==='completed'"))throw new RuntimeException('The schedule authority must refuse a completed-but-unsettled checkout session');
if(!str_contains($schedule,'fundingPlanForTerm'))throw new RuntimeException('The schedule authority must freeze a settled-but-unfunded Term (pre-claim window)');

// P1-successor-dates: a successor Term generates its lessons 2..12 from its own start (notBeforeUtc
// = the successor lesson-1 start), not the first Term's past anchor week.
if(!str_contains($provision,'firstApplicableVersionForTerm')||!str_contains($provision,'notBeforeUtc'))throw new RuntimeException('The provisioning authority must generate successor lessons from the successor own start, not the first Term anchor');

// P1-4: the direct enrolment authority refuses when an active legacy/imported enrolment already
// exists for the same Student, Course and Teacher (mirroring the import duplicate guard).
if(!str_contains($directEnrol,'activeLegacyEnrolment')||!str_contains($directEnrol,'active_legacy_enrolment_exists'))throw new RuntimeException('The direct enrolment authority must refuse a duplicate active legacy enrolment');

// P1-second-session: checkout refuses a new Stripe attempt while a paid completion (session state
// 'completed', cleared active slot, no settlement row yet) is awaiting reconciliation.
if(!str_contains($checkout,'checkout_payment_awaiting_settlement')||!str_contains($checkout,'latestForObligation'))throw new RuntimeException('Checkout must refuse a second session while a paid completion awaits settlement');

// P1-cancelled-lesson: the fundable session count excludes cancelled lessons, so checkout and the
// capacity claim cannot sell a cancelled session.
if(!str_contains($schedulesRepo,"lifecycle_state IN ('authorised','completed')"))throw new RuntimeException('The applicable-session count must exclude cancelled lessons');

// P1-cancel-guard: cancelling a lesson shrinks the fundable count, so the lesson cancellation
// authority must respect the same direct-term payment window a schedule release does, under the
// commercial account root (held before the enrolment-chain lock).
if(!str_contains($lessonAuthority,'assertDirectTermCancellationClosed')||!str_contains($lessonAuthority,'lockAccountRoot'))throw new RuntimeException('The lesson cancellation authority must serialize its payment-window guard on the commercial account root');
if(!str_contains($lessonAuthority,'direct_term_checkout_open'))throw new RuntimeException('The lesson cancellation authority must refuse cancellation with the same controlled code while payment is in flight');

// Direct enrolment portal visibility: the assignment projection must not require an accepted
// Service Arrangement for a direct (no-intro) enrolment; it derives the scheduling summary from
// the direct recurring pattern, so the Student schedule and term timeline show the 12 classes.
if(!str_contains($portalOwner,'isDirect($enrolment)')||!str_contains($portalOwner,'patternForAnchorTerm')||!str_contains($portalOwner,'(!$direct&&!$source)'))throw new RuntimeException('The assignment portal projection must support direct enrolments without an accepted arrangement');
if(!str_contains($studentPortal,'isDirect($enrolment)')||!str_contains($studentPortal,'patternForAnchorTerm'))throw new RuntimeException('The student enrolment portal projection must read the direct recurring pattern');

// Direct renewal creation issues and delivers the payment link through the existing continuation
// authority, records an agreement note, and exposes the same guarded action on existing direct rows.
if(!str_contains($quick,"'dzn_issue_commercial_offers'")||!str_contains($quick,'DirectTermContinuationService')||!str_contains($quick,'sendPaymentLink('))throw new RuntimeException('Create direct renewal must issue the offer and send the payment link');
if(!str_contains($academyController,"'note' => sanitize_textarea_field")||!str_contains($academyController,"'send_direct_payment_link'")||!str_contains($academyController,'sendPaymentLink('))throw new RuntimeException('The Academy controller must carry the note and dispatch the direct payment-link action');
if(!str_contains($academyView,'name="operation" value="send_direct_payment_link"')||!str_contains($academyView,'name="note"'))throw new RuntimeException('The Academy views must collect the agreement note and post the direct payment-link action');
if(!str_contains($academyRead,'e.direct_source')||!str_contains($academyRead,"'direct_source'"))throw new RuntimeException('The Academy enrolment row must expose the direct_source marker');
if(!str_contains($workspaceController,'sendPaymentLink(')||!str_contains($workspaceController,'dzn_issue_commercial_offers'))throw new RuntimeException('The workspace direct renewal must also issue and send the payment link');

// Payment-plan choice: the direct renewal forms offer full / two instalments, the operator flow
// passes plan_kind through, the service derives the instalment deadline from the direct pattern,
// and resending with another plan changes the unpaid direct offer through changePlan.
if(!str_contains($quick,'PLAN_KINDS')||!str_contains($quick,"'plan_kind'"))throw new RuntimeException('Create direct renewal must accept the direct payment plan');
if(!str_contains($academyView,"name=\"plan_kind\"")||!str_contains($academyView,"value=\"two_instalments\""))throw new RuntimeException('The Academy direct renewal and payment-link forms must offer the instalment plan');
if(!str_contains($workspaceView,'name="plan_kind"'))throw new RuntimeException('The Enrolment Workspace direct renewal forms must offer the instalment plan');
if(!str_contains($academyController,"'plan_kind' => sanitize_key")||!str_contains($workspaceController,"'plan_kind' => sanitize_key"))throw new RuntimeException('The controllers must pass the selected payment plan');
if(!str_contains($continuation,'InstalmentDeadlinePolicy')||!str_contains($continuation,'instalment_due_at')||!str_contains($continuation,'instalment_due_date_policy_version'))throw new RuntimeException('The direct payment-link flow must derive the instalment deadline from the direct pattern');
if(!str_contains($continuation,'->forTerm(')||!str_contains($policy,'public function forTerm(')||!str_contains($policy,'applicableVersionsForTerm'))throw new RuntimeException('Direct-Term instalment deadlines must resolve the Term own Lesson 7, not the reused pattern send-time cadence');
if(!str_contains($continuation,"'request_key'")||!str_contains($continuation,'direct_term_payment_already_accepted')||!str_contains($continuation,'direct_term.payment_link_delivery')||!str_contains($continuation,'new DirectTermPaymentLinkDeliveryService()'))throw new RuntimeException('Direct-Term sends must be request-idempotent, refuse accepted-offer resends and record delivery outcomes');
foreach(array("'generated'","'queued'","'dispatched'","'confirmed'",'NotificationChannelPolicy','DelnavazanEmailRenderer','operatorSummary','expireStudentEventSources') as $needle) if(!str_contains($deliveryService,$needle))throw new RuntimeException('Direct payment-link delivery must distinguish generated/queued/dispatched/confirmed and use approved portal+email channels: '.$needle);
$inbox=file_get_contents($root.'/src/Portals/PortalNotificationInbox.php');
$recorder=file_get_contents($root.'/src/Core/Application/PortalNotificationRecorder.php');
if(!str_contains($inbox,'refreshExisting')||!str_contains($inbox,'function expireSources')||!str_contains($recorder,'expireStudentEventSources'))throw new RuntimeException('Direct payment-link portal notices must refresh stale rows and expire superseded offers');
if(!str_contains($recorder,"bool \$throwOnFailure=false")||!str_contains($deliveryService,"'supersede_state'")||!str_contains($deliveryService,'earlier notices could not be superseded'))throw new RuntimeException('A failed portal supersede must be recorded/surfaced instead of reported as a clean generated portal state');
if(!str_contains($deliveryService,"SOURCE_KIND='direct_term_offer'")||!str_contains($deliveryService,"LEGACY_SOURCE_KIND='direct_term'")||!str_contains($deliveryService,'self::LEGACY_SOURCE_KIND,array($termId)'))throw new RuntimeException('Offer-scoped and legacy Term-id notice sources must use separate namespaces so cross-Term ids cannot expire another notice');
if(!str_contains($inbox,"'wp_user_id'=>(int)\$recipient['wp_user_id']")||!str_contains($inbox,"'button_parts'=>isset(\$rendered['button_parts'])"))throw new RuntimeException('A refreshed portal notice must rebind to the current resolved WordPress recipient and clear stale button parts');
if(!str_contains($academyController,"'request_key' => \$requestKey")||!str_contains($workspaceController,"'request_key' => 'direct-payment-link:'")||!str_contains($quick,"'request_key' => 'create-direct-renewal:'"))throw new RuntimeException('Every direct payment-link caller must supply a request key for audit/delivery idempotency');
if(!str_contains($continuation,'changePlan(')||!str_contains($continuation,'offersForTerm'))throw new RuntimeException('A different requested plan must change the live unpaid direct offer instead of issuing a second one');
if(!str_contains($offer,'$direct=(string)$offer->source_kind===\'direct_term\'')||!str_contains($offer,"'anchor_term_id'=>\$offer->anchor_term_id===null?null:(int)\$offer->anchor_term_id"))throw new RuntimeException('The canonical change-plan authority must support a direct-term offer and preserve its anchor Term');

// Direct-aware fulfilment diagnosis: a direct Term resolves its offer, pattern and funding from
// the Term instead of reporting a missing post-intro preparation and schedule blocker.
if(!str_contains($fulfilment,'offersForTerm')||!str_contains($fulfilment,'patternForAnchorTerm')||!str_contains($fulfilment,'fundingPlanForTerm'))throw new RuntimeException('Fulfilment diagnosis must resolve direct-Term offers, pattern and funding');
if(!str_contains($fulfilment,'$preparation === null && !$direct')||!str_contains($fulfilment,'$funded'))throw new RuntimeException('Fulfilment diagnosis must recognise a direct Term without a post-intro preparation');

echo "Direct no-intro Term renewal contract static test passed\n";
