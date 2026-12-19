# DZN-ORP-001 — Architecture Map

**Phase:** 1 IN PROGRESS from 2026-12-17 — Complete architecture and system inventory (initial
baseline understanding recorded; full verified map/dependency ownership pending)
**Baseline:** original `origin/main` `a5f36308`; live baseline diagnostics from main `b5bd4484`,
2026-12-17

This map records the architecture that repository documentation and code structure support today.
It is explicitly **not yet a fully verified dependency map**: Phase 1 must replace
"documented/partial" edges with evidence from call graphs, registrations and runtime config. Where a
conceptual claim has not been re-verified under ORP it is labelled `PARTIAL`.

Related authoritative documents (not duplicated here):
- [`02a-ENTRY-POINT-REGISTER.md`](02a-ENTRY-POINT-REGISTER.md) — Phase 1 working extraction of REST/admin-post/WP-CLI/webhook/worker entry points (in progress).
- [`03a-OWNERSHIP-AND-LEGACY-EVIDENCE.md`](03a-OWNERSHIP-AND-LEGACY-EVIDENCE.md) — Phase 1 working source-verified ownership classes and legacy/duplicate usage evidence (in progress).
- [`03b-DEPENDENCY-EVIDENCE-DIRECT-TERM.md`](03b-DEPENDENCY-EVIDENCE-DIRECT-TERM.md) — Phase 1 working source-verified dependency evidence for the direct-Term payment settlement → activation job → leased worker → capacity/funding/recurring chain (in progress).
- [`03c-DEPENDENCY-EVIDENCE-NOTIFICATION-CUTOVER.md`](03c-DEPENDENCY-EVIDENCE-NOTIFICATION-CUTOVER.md) — Phase 1 working source-verified dependency evidence for notification rule-engine cutover/outbox/publisher/guard paths and findings ORP-NOT-001/002.
- [`03d-DEPENDENCY-EVIDENCE-CONFIG-CENTRE.md`](03d-DEPENDENCY-EVIDENCE-CONFIG-CENTRE.md) — Phase 1 working source-verified dependency evidence for Configuration Centre publishing and runtime consumers.
- [`03e-DEPENDENCY-EVIDENCE-BOOKING-INTRO.md`](03e-DEPENDENCY-EVIDENCE-BOOKING-INTRO.md) — Phase 1 working source-verified dependency evidence for the booking-intro preparation → Student/admin continuation → non-settling hosted-checkout creation (separate from webhook intake and direct reconciliation/manual/zero-value settlement paths) → settlement hook → leased activation worker → academic activation chain, with recovery paths and explicit source-boundary caveats.
- [`03f-DEPENDENCY-EVIDENCE-RECORDING.md`](03f-DEPENDENCY-EVIDENCE-RECORDING.md) — Phase 1 working source-verified dependency evidence for two separate paths: (A) registered Meet capture configuration/companion → `GoogleWorkspaceWorker` reconciliation/Drive retention/Mbox → Meet playback, and (B) retained LiveKit control-plane/recorder-archiver → archive/deletion → signed playback gateway, with registered/dormant/configuration-dependent labels, local checks and runtime caveats.
- [`03g-DEPENDENCY-EVIDENCE-IDENTITY-SUPPORT.md`](03g-DEPENDENCY-EVIDENCE-IDENTITY-SUPPORT.md) — Phase 1 working source-verified dependency evidence for the capability catalogue, delegated-access role/assignment authority, and owner-claimed Support View session/request-guard/principal-resolution/audit chain (in progress).
- [`03h-DEPENDENCY-EVIDENCE-SCHEDULING-PROGRESS.md`](03h-DEPENDENCY-EVIDENCE-SCHEDULING-PROGRESS.md) — Phase 1 working source-verified dependency evidence for canonical Term/Lesson/Schedule write authorities, the capability-separated schedule read seam, in-repo callers and competing Term-progress projections (`ORP-ENR-002` unchanged); records Term/Lesson capability and replay/convergence boundaries, Academy shared-transaction-by-design release/cancel vs separate cancellation path with a source-level conditional `RecordingInvalidationListener` shared-connection transaction caveat, in-transaction hook contracts distinguishing synchronous recording/outbox listeners, deferred cron listeners and an unregistered LiveKit source declaration, and the four source-identified progress surfaces plus retained compatibility projection.
- [`03i-DEPENDENCY-EVIDENCE-ATTENDANCE-DELIVERY.md`](03i-DEPENDENCY-EVIDENCE-ATTENDANCE-DELIVERY.md) — Phase 1 working source-verified dependency evidence for registered Meet worker/portal/admin/review/claims/public REST/CLI/intro-deadline entry points, Phase P intake/review (v3 cumulative presence rule vs retained legacy v1/v2 identity rules; claim authority boundaries: ordinary signed-in claims gate on owning principal or attendance-review authority with named claim capabilities only conditional on logged-out callers, while verified replies rely on upstream actor switch plus Student binding/finality/window/late checks), Phase O lesson-delivery authority (lifecycle completion including registered presumption worker cross-linked to `02e` §2.5, effective Phase O outcome and verified attendance are separate facts), staged non-nested settlement, escalation and read/seams, with pending-state/replay/recovery and actor capability nuance including source-observed `ORP-CLS-001` pending runtime fixture.
- `docs/engineering/ACADEMY-DASHBOARD-PHASE1-ARCHITECTURE-MAP-20261212.md` — dashboard detail.
- `docs/engineering/RCA-RAPID-CHANGE-ARCHITECTURE.md` — change/deploy operating model.
- `docs/engineering/CONFIGURATION-CENTRE.md` — operational config architecture.
- `docs/engineering/NOTIFICATION-RULE-ENGINE.md` — notification rule engine design.
- `docs/BACKUP-ROLLBACK-RUNBOOK.md` — deployment/backup/restore mechanics.

## 1. High-level system context

```mermaid
flowchart TB
  subgraph Public["Public internet"]
    Visitor[Visitor / Student / Teacher browser & PWA]
  end
  subgraph Host["Production host (cp119.hosting-cloud.net) — UNVERIFIED details"]
    WP[WordPress core]
    Platform[Delnavazan Platform plugin]
    Theme[Delnavazan theme]
    DB[(MariaDB/MySQL)]
    Cron[WP-Cron / scheduled tasks]
  end
  subgraph External["External integrations"]
    Stripe[Stripe payments & webhooks]
    Google[Google OAuth / Calendar / Meet]
    Meta[Meta WhatsApp]
    SMS[SMS.ir]
    Mail[Email host/SMTP]
    LiveKit[LiveKit / recording]
  end
  subgraph Services["Services & devices"]
    Pi[Raspberry Pi / recorder infrastructure]
    Gateway[services/playback-gateway]
    Archiver[services/recorder-archiver]
  end
  subgraph CI["GitHub"]
    Actions[GitHub Actions: PR runtime gate, deploy-production, RCA, diagnostics, corrective workflows]
    Protected[production environment + Protect main ruleset]
  end
  Visitor --> WP
  WP --> Theme
  WP --> Platform
  Platform --> DB
  Platform --> Cron
  Platform <--> Stripe
  Platform <--> Google
  Platform --> Meta
  Platform --> SMS
  Platform --> Mail
  Platform --> LiveKit
  LiveKit <--> Pi
  Gateway --> LiveKit
  Archiver --> LiveKit
  Actions --> Protected
  Protected -->|SSH deploy exact main SHA| Host
```

All host, provider, Pi and storage edges are based on repository documentation/configuration
references and are `UNVERIFIED_HOST`/`UNVERIFIED_PROVIDER` until Phase 1 confirms live wiring.

## 2. Code-level structure

| Layer | Location | Role | Verification |
|---|---|---|---|
| Plugin entry/bootstrap | `platform/delnavazan-platform.php`, `platform/src/Core/Application/**` | Plugin metadata, constants, bootstrap, DI/container, hooks | VERIFIED_REPO (entry constants); wiring PARTIAL |
| Core infrastructure | `platform/src/Core/Infrastructure/**` | Migrations (`Migrator`), persistence/repositories, locks, scheduler, logging/audit, encryption/own support utilities | PARTIAL |
| Domain/application services | `platform/src/Core/Application/**`, feature directories | Booking, enrolment, finance, notification, classroom, recording, configuration, snapshot/reporting | PARTIAL |
| Admin surface | `platform/src/Admin/**` | Dashboard controllers/views, record actions, diagnostics, CLI (`Admin/Cli`) | PARTIAL |
| Portals | `platform/src/Portals/**` | Student/Teacher account surfaces | PARTIAL |
| Public / PWA | `platform/src/Public/**`, `platform/src/Pwa/**` | Public endpoints/rendering, PWA shell | PARTIAL |
| Integrations | `platform/src/Integrations/**` (`Payment`, `Notifications`, `GoogleWorkspace`, `LiveKit`, `WhatsAppGroups`, `Configuration`, `Content`) | External providers and delegated authorities | PARTIAL |
| Tuner | `platform/src/Tuner/**` | Internal DelKook tuner pilot (default-off) | VERIFIED_REPO |
| Theme | `theme/` | Public site, portal/admin presentation assets, CSS/images/JS | PARTIAL |
| Services | `services/playback-gateway`, `services/recorder-archiver`, `services/infra` | Separate runtime processes/units for playback, archiving and device infrastructure | PARTIAL |
| Deployment/QA | `deployment/**`, `tools/ci/**`, `.github/workflows/**` | Guarded deploy, RCA classification, QA/corrective commands, CI runners | VERIFIED_REPO |

## 3. Architectural ownership (single authoritative owner per major operation)

The mandate requires each major business operation to have one authoritative owner. The table below
captures the owners evidenced by repository documentation/governance at baseline; Phase 1/2 must
verify each against code and resolve any competing implementations.

| Business operation | Authoritative owner evidenced at baseline | Competing/legacy paths to verify | Verification |
|---|---|---|---|
| Booking request intake & lifecycle | Booking engine domain services (allocation, offer, confirmation, reschedule, cancellation) | Legacy/import paths; public form handlers | PARTIAL |
| Teacher matching/offers/waiting list | Booking allocation/offer authority + `booking_request_waiting_entries` (migration 099) | Earlier matching paths if any | PARTIAL |
| Intro delivery/outcome | Intro lifecycle services (outcome confirmation, default completion, no-show reversal) | Manual/admin override paths | PARTIAL |
| Post-intro preparation & conversion | Post-intro preparation/continuation authority (`post_intro_recovery_attempts`, offers, checkout, provider-event settlement, activation job/worker) | Legacy direct lesson creation | PARTIAL — source-verified preparation/continuation → hosted-checkout creation (does not settle) → webhook intake boundary or direct checkout-reconciliation/manual/zero-value path → `CommercialPaymentService` settlement/unmatched repair → settlement hook job → leased activation worker → academic activation/scheduling call graph (Student/admin/recovery branches) in [03e](03e-DEPENDENCY-EVIDENCE-BOOKING-INTRO.md); workflow runtime/DB/provider/worker parity and recovery checks still open |
| Direct-term enrolment | `DirectTermProvisioningService`, `DirectTermContinuationService`, `DirectTermActivationService`/worker, `RecurringEnrolmentService` | Two intentionally retained legacy write paths (`create_standard_class` legacy branch; `ScreenController::create_term`) | PARTIAL — direct-term payment settlement → activation call graph source-verified in [03b](03b-DEPENDENCY-EVIDENCE-DIRECT-TERM.md); retained legacy paths still open |
| Canonical Term/lesson scheduling & progress | Canonical Term/Lesson/Schedule authorities (`CanonicalTermAuthorityService`, `CanonicalLessonAuthorityService`, `CanonicalLessonScheduleService`) with capability-separated `CanonicalLessonScheduleReadService`, command-key replay/matching-intent convergence, Academy cancellation designed to share the caller transaction across release/cancel vs retained separate release/cancel with a source-level conditional `RecordingInvalidationListener` shared-connection transaction caveat, and in-transaction `dzn_phase_2a2m_*`/`dzn_phase_2a2n_*` hooks with synchronous recording/outbox listeners vs deferred cron listeners and an unregistered LiveKit source declaration | Four source-identified Term-progress surfaces plus one retained Enrolment Desk compatibility projection (Academy `AcademyTermProgress`/`AcademyTabReadService`, Enrolment workspace, Student admin profile/directory, Student portal theme builder, retained compatibility; inherited prior register STATE-01 label carried as `ORP-ENR-002` P2 POTENTIAL_RISK pending same-Term runtime fixture) | PARTIAL — write/read authority chain, hook/listener boundaries and projection formulas re-checked at `eaf8d111` in [03h](03h-DEPENDENCY-EVIDENCE-SCHEDULING-PROGRESS.md); no same-Term runtime fixture, live DB/lock/concurrency or browser parity yet; source-only evidence makes no new confirmed-defect determination |
| Teacher assignment & availability | Teacher assignment/availability services; continuation hold/reservation | Direct override admin correction path | PARTIAL |
| Payments, offers, instalments, refunds | Payment/Stripe integration + finance services; `RegionalPricingService` append-only regional pricing; `InstalmentDeadlinePolicy`; `DirectTermSettlementHook` | Manual payment/exception/correction services; legacy price settings fallback | PARTIAL |
| Notifications | `NotificationCatalogue` + `NotificationTemplateLibrary` + notification rule engine/outbox + S-engine `CompositeNotificationTransport`/rule-engine direct channel adapters; provider mappings/approval remain in notification centre | Guarded legacy producers skip send when `engine_cutover` owns event; the separate reschedule-notice path (`LessonRescheduleNotificationService`) has no cutover guard or rule publisher; admin cutover form key sanitization and publisher coverage gaps open | PARTIAL — source-verified cutover/outbox/publisher/guard seams and separate dispatch paths at `4418150b` in [03c](03c-DEPENDENCY-EVIDENCE-NOTIFICATION-CUTOVER.md); runtime/provider parity and `ORP-NOT-001`/`ORP-NOT-002` open |
| Classroom/Meet/Calendar | Google Workspace integration/class delivery + calendar projection/worker | None known; verify callbacks | PARTIAL |
| Attendance & class delivery evidence | Phase P `CanonicalAttendanceIntakeService` (provider/claim/verified-reply/public-capability intake with distinct gates: provider capability; ordinary signed-in claim by owning principal or attendance-review authority with named claim capabilities only conditional on logged-out callers; verified reply via upstream actor switch plus Student binding/finality/window/late checks; public capability via Phase W redemption then separate evidence/`submitted` command; immutable cutover policy, occurrence/schedule/aggregate locks, v3 cumulative presence window assessment vs retained legacy v1/v2 identity rules, evidence/decisions/anomalies/commands) and review capability; Phase O `CanonicalLessonDeliveryService` (append-only delivered/student_no_show/teacher_non_delivery/interruption/review_required outcomes, supersession, academy obligations, completion/reconciliation guards, payability rederive) with `CanonicalAttendanceSettlementService` staged non-nested settlement (`delivery` then Lesson completion then best-effort finance capture); lifecycle completion (explicit or registered `LessonCompletionAutomationWorker::runLesson` → `CanonicalLessonAuthorityService::presume`, `02e` §2.5), effective Phase O outcome and verified attendance are separate facts (completed Lesson can be reconciled/disputed while preserving completion history); registered Meet worker/GoogleWorkspace reconciliation, public absence REST, operator `wp dzn-meet` cutover/reconcile CLI, portal/admin review/claims, separate Teacher confirmation Phase O path, `IntroCompletionDeadlineWorker` earlier ten-minute assessment/delivered-by-default fallback distinct from intro 30-minute post-window, escalation worker, narrow system actors and read/portal seams | Retained/unregistered LiveKit attendance source; standard Meet provider ingestion actor lacks delivery/completion capabilities (`ORP-CLS-001` P1 POTENTIAL_RISK, runtime reproduction pending): exact provider-command replay attempts convergence under the same actor (not an authorized repair), review capability admits commands but downstream delivery/completion writes need their own authorities, `settlement_pending` blocks presumptive completion, is excluded from scheduled escalation and refused by Teacher confirmation, but can appear in filtered manual review queue; legacy v1/v2 rules retained for admitted cases | PARTIAL — source-verified in [03i](03i-DEPENDENCY-EVIDENCE-ATTENDANCE-DELIVERY.md) at `5133a6c4`; runtime/DB/Meet API/cron/concurrency/actor-provisioning parity open |
| Recording/retention/playback | Two separate source-traced paths: (A) registered Meet path — `GoogleWorkspaceWorker` (registered five-minute cron) → `MeetRecordingService`/`MeetRecordingRetentionService` → Drive/`MeetRecordingMboxArchive` → registered `MeetRecordingPlaybackController`/`MeetRecordingAccessService`; `MeetRecorderController` (registered, token-configuration-dependent) is a separate best-effort companion. (B) retained LiveKit path — consent/decision/notice and `RecordingAuthorisationGate` (collects Student/guardian facts but policy enforces teacher facts and Student existence only) → `RecordingControlPlane` lifecycle/signature/durable commands/events/listeners/reconciliation/REST service routes → `services/recorder-archiver` (archive transport selected as local or rsync by config) → archive confirmation/deletion → `RecordingPlaybackGrantService`/REST → `services/playback-gateway`. `RecordingOperationsController` route and `LiveKitWebhookController` capture request source are dormant/unregistered bootstrap paths. | Meet playback's `consent_current` input is lesson recording eligibility (true for found unarchived lesson under recording-required policy), not affirmative Student consent; the retained LiveKit gate collects Student/guardian facts but its policy does not enforce them; control-plane enqueues unsigned command records signed at claim, worker verifies at pull before inbox; capture temp promotion happens in finalisation; archive confirmation signature has no inode; withdrawal `delete_archive=true` request vs recorder `handleWithdrawal` deletion task `delete_archive=false` and consent job `no_capture_assets` do not prove archive erasure; legacy Meet controller source-observed unused `$isAdmin`/audit-failure swallow; withdrawal multi-step control-plane updates are not one transaction | PARTIAL — two-path call graphs, registration labels and gaps recorded in [03f](03f-DEPENDENCY-EVIDENCE-RECORDING.md) at `c94bec15`; runtime/DB/provider/tailnet/FFmpeg/Mbox/cron parity open |
| Operational configuration | Configuration Centre (`dzn-configuration`): admin-post/REST/WP-CLI entry surfaces → `ConfigurationService`/repository, delegated notification/pricing authorities, read-only `ConfigurationRuntime` consumers, `delnavazan-platform/v1/configuration/*`, `wp dzn-config`, migration 101 | Hardcoded defaults remain fallbacks only; no direct DB edits | PARTIAL — publishing entry surfaces → generic service/repository/version/audit path and separate runtime consumer chain source-verified in [03d](03d-DEPENDENCY-EVIDENCE-CONFIG-CENTRE.md) at `83051e29`; `ORP-GOV-001`/`002` confirmed defects, `ORP-GOV-003` potential risk and runtime/DB parity open |
| Regional pricing | `RegionalPricingService` append-only effective rows, exposed through Configuration Centre pricing delegate | Hardcoded defaults fallback | PARTIAL — delegated pricing path and `ORP-GOV-003` potential-risk dry-run/live scope gap recorded in [03d](03d-DEPENDENCY-EVIDENCE-CONFIG-CENTRE.md) |
| Identity, permissions, support access | WordPress roles + `PermissionRegistry`/delegated access; Support View with owner claim/capability + request guard | Support View full-access admin-post exception (guard records best-effort write-attempt audit before path admission; admin-post dispatch, method/nonce/capability checks remain separate; context expiry does not revoke separate WordPress auth cookie) | PARTIAL — source-verified `PermissionRegistry` vocabulary, `AccessRoleService`/`StaffAccessService` delegated capability grant/sync and attempted restore-on-failure ownership (syncCapabilities audit-failure catch attempts managed capabilities only; legacy apply catch also attempts staff-grant metadata; saveAssignment separately attempts assignment metadata; none verifies persisted restored state) vs separate post-mutation role/assignment audit and up-to-1,000-user role-change reprojection, and `SupportViewController`/`SupportViewSessionService`/`SupportViewRequestGuard`/`SupportViewPrincipalResolver` owner-claim/session/guard-bypass/principal/best-effort audit call graph in [03g](03g-DEPENDENCY-EVIDENCE-IDENTITY-SUPPORT.md) at `68e39c81`; live cookie/nonce/DB/concurrency/audit-schema/runtime parity open |
| Admin dashboard/Overview/Enrolments | Academy read services (`AcademySnapshotReadService`, `EnrolmentDeskReadService` compatibility) + dashboard views | Deleted retired controllers/views per AGENTS.md | PARTIAL |
| Auditing/privileged corrections | Central audit trail + guarded corrective workflows with report/export/fingerprint/confirm token/audit event | Direct host shell prohibited | PARTIAL |
| Backup/recovery | Host tooling `backup-point.sh`/`restore-point.sh` per runbook; deploy app-only rollback | No automatic DB restore; no verified restore rehearsal yet | PARTIAL / gap |
| Change/deployment | `Protect main` ruleset + RCA guard + `deploy-production.yml` + `production` environment | Admin bypass emergency-only | VERIFIED_GITHUB |

## 4. Key dependency relationships (to verify)

- **Booking → Finance → Enrolment:** confirmed intro/payment events must feed settlement and
  activation through idempotent, durable pathways; `DirectTermSettlementHook` → worker → activation
  service is the documented direct-term chain. Direct-term chain call graph (operator provisioning/payment link → checkout/guard → `CommercialPaymentService` settlement transaction → atomic hook job row → leased `DirectTermActivationWorker` → `DirectTermActivationService` under `DirectTermSystemActor` → direct capacity claim → funding bind → recurring enrolment) is **VERIFIED_REPO** in [03b-DEPENDENCY-EVIDENCE-DIRECT-TERM.md](03b-DEPENDENCY-EVIDENCE-DIRECT-TERM.md); the booking-intro Student/admin preparation, continuation, quote/plan choice, acceptance/arrangement/enrolment/reservation/pattern/offer and hosted-checkout creation (which never settles; provider session success records `open`, ambiguous exception/local-recording failure `pending`) are separate from webhook `PaymentEventIntakeService::receive()` (early no-write refusals vs three independent refused-receipt branches for precheck, inactive account and refused signature; verified receipt/event recording is followed by a separate guarded commercial-submission decision over event type/attribution/worker authority/staleness that may refuse or ignore, then conditional ingest inside a worker work unit requires accepted processing before consequences; ingestion-time alignment is a separate operator-recovery action, `PostIntroRecoveryService` :63–72) and separate direct `StripeCheckoutReconciliationService` (`repairUnmatchedEvidence()`/`ingest()`), manual-payment and zero-value entry paths converging on `CommercialPaymentService` settlement authority; duplicate convergence is not new settlement; `dzn_phase_2a2r1_after_settlement` fires inside `settleAcceptedEvidence()` at `:240` after settlement/purchase/fact writes and before entitlement/offer/commands (`:138` is `after_evidence_insert` before settlement), inserting the settlement-hook job; leased `PostIntroActivationWorker` then runs `PostIntroActivationService` durable academic activation/scheduling before provider calendar projection, with worker convergence/publication and separate recovery branches traced in [03e-DEPENDENCY-EVIDENCE-BOOKING-INTRO.md](03e-DEPENDENCY-EVIDENCE-BOOKING-INTRO.md); this call graph is **VERIFIED_REPO** for source paths, including admin `continueAsAdministrator` (phone/staff-record acceptance and optional offline manual settlement requiring payment execution plus ingestion authority) and `PostIntroRecoveryService` vs checkpoint-driven `PostIntroEnrolmentResumeService` (may perform successive repairs in one invocation; if an eligible lapsed paid-hold repair returns a result, that invocation returns the repair outcome without activating; otherwise it delegates activation recovery; not one-action guarantee), while live runtime/DB/provider/worker/concurrency parity for both intro and direct-term paths remains `PARTIAL`.
- **Enrolment → Scheduling → Classroom/Calendar:** active enrolment owns a Term, canonical lessons
  and recurring pattern; schedule versions bind attendance/Meet/recording/calendar evidence. The canonical write/read authority chain (Term/Lesson/Schedule services plus capability-separated schedule read seam, command-key replay/matching-intent convergence, capability scoping, caller-owned transaction variants and shared-transaction-by-design Academy release/cancel vs separate cancellation path (with conditional `RecordingInvalidationListener` shared-connection transaction caveat), occupancy/availability/direct-Term guards, in-transaction hooks distinguishing synchronous recording/outbox listeners, deferred cron listeners and an unregistered LiveKit source declaration, and in-repo callers) is source-verified at `eaf8d111` in [03h-DEPENDENCY-EVIDENCE-SCHEDULING-PROGRESS.md](03h-DEPENDENCY-EVIDENCE-SCHEDULING-PROGRESS.md), together with the four source-identified Term-progress surfaces plus retained Enrolment Desk compatibility projection for inherited `STATE-01` / `ORP-ENR-002` P2 potential risk; downstream classroom/calendar/attendance/provider effects and live runtime/DB/lock/concurrency/same-Term parity remain `PARTIAL`. The attendance/class-delivery chain (Phase P provider/claim/verified-reply/public-capability intake and review with v3 cumulative presence rule vs retained legacy identity rules and distinct claim authority gates: ordinary signed-in claims by owning principal or review authority with named claim capabilities only conditional on logged-out callers; verified replies via upstream actor switch plus Student binding/finality/window/late checks; public capability via Phase W redemption then separate Phase P evidence/command write → Phase O canonical delivery outcomes/obligations → staged Lesson completion settlement; lifecycle completion including registered `LessonCompletionAutomationWorker::runLesson` → `CanonicalLessonAuthorityService::presume` (`02e` §2.5), effective Phase O outcome and verified attendance are separate facts, so a completed Lesson can be disputed/reconciled while preserving completion history; registered Meet worker/GoogleWorkspace reconciliation, public absence REST, operator `wp dzn-meet` cutover/reconcile CLI, portal/admin review/claims, separate Teacher confirmation Phase O path, `IntroCompletionDeadlineWorker` ten-minute assessment/delivered-by-default path distinct from intro 30-minute post-window, narrow system actors, escalation and read/portal seams) is source-verified in [03i](03i-DEPENDENCY-EVIDENCE-ATTENDANCE-DELIVERY.md) at `5133a6c4`, including the source-observed actor capability mismatch/recovery concern `ORP-CLS-001` (exact provider-command replay tries convergence under the same insufficient actor and is not an authorized repair; review capability commands still need Phase O/Lesson authorities for downstream writes; `settlement_pending` blocks interim presumed completion, is excluded from scheduled escalation and refused by Teacher confirmation, but remains selectable in the filtered manual review queue; future fixtures must separately prove same-actor replay remains pending vs authorized recovery converges without duplicate writes) pending a disposable runtime fixture; live DB/Meet/cron/concurrency/provider/browser parity remains `PARTIAL`.
- **Notifications:** two separate dispatch paths share adapters and retry math but not one state
  machine or composite transport: (1) the S-engine `NotificationDispatchWorker` /
  `NotificationDispatchService` uses `CompositeNotificationTransport` via `NotificationRuntimeFactory`;
  (2) the rule-engine path is producer/listener → `NotificationRuleEventPublisher` outbox →
  `NotificationRuleEngine`, which calls channel adapters directly (`PortalNotificationRecorder`,
  `DelnavazanEmailRenderer`, `MetaWhatsAppAdapter`, `SmsIrAdapter`). Legacy producers also include
  direct paths such as `LessonRescheduleNotificationService` for Teacher rejection notices. Cutover
  flags are intended to prevent double delivery, but the admin form sanitizes dotted keys and
  publisher/guard coverage gaps remain. Source-verified call graph and gaps are in
  [03c-DEPENDENCY-EVIDENCE-NOTIFICATION-CUTOVER.md](03c-DEPENDENCY-EVIDENCE-NOTIFICATION-CUTOVER.md);
  runtime/provider parity remains open. `PARTIAL`.
- **Recording (two separate paths):** (A) registered Meet path: `GoogleWorkspaceWorker` (five-minute cron) → `MeetRecordingService::reconcileClassroom` and `MeetRecordingRetentionService::processDue` → Drive/`MeetRecordingMboxArchive` → registered `MeetRecordingPlaybackController`/`MeetRecordingAccessService`; `MeetRecorderController` (registered, configuration-dependent token) queues organizer joins, and Meet playback's `consent_current` input is `lessonRecordingEligibility()` eligibility rather than affirmative Student consent. (B) retained LiveKit path: consent/notice and `RecordingAuthorisationGate` (collects Student/guardian facts but policy enforces teacher facts and Student existence only) → `RecordingControlPlane` lifecycle/signature/unsigned command enqueue + claim-time signing/listeners/reconciliation/REST service routes → `services/recorder-archiver` (local or rsync archive transport selected by config) → archive confirmation/deletion → `RecordingPlaybackGrantService`/REST → `services/playback-gateway`; the capture request caller is dormant/unregistered `LiveKitWebhookController` source, and `RecordingOperationsController` is retired/unregistered bootstrap source. Withdrawal policy intent, queued commands/jobs and execution are distinct (recorder `handleWithdrawal` uses `delete_archive=false`; consent `recording_disposition` job returns `no_capture_assets`). Source call graphs, registration labels and caveats are in [03f-DEPENDENCY-EVIDENCE-RECORDING.md](03f-DEPENDENCY-EVIDENCE-RECORDING.md) at `c94bec15`; runtime/tailnet/provider/FFmpeg/Mbox/cron parity remains open. `PARTIAL`.
- **Config publishing:** three publishing entry surfaces (`ConfigurationCentreController` admin-post,
  `ConfigurationRestController`, `ConfigurationCommand`) → `ConfigurationService` →
  `WordPressConfigurationRepository` (migration 101 versions/commands/drafts/values, key locks,
  idempotency, audit) → published values/defaults; separate read-only `ConfigurationRuntime`
  consumers read those values. Delegated notification (`NotificationTemplateLibrary` →
  `NotificationTemplateService` transactions plus copy-option write) and pricing
  (`RegionalPricingService`, including product-price synchronization) use their authorities directly
  with Configuration audit after the delegated write. Source-verified call graph, persistence
  boundaries and open `ORP-GOV-001`/`002` confirmed and `ORP-GOV-003` potential-risk mapping are in
  [03d-DEPENDENCY-EVIDENCE-CONFIG-CENTRE.md](03d-DEPENDENCY-EVIDENCE-CONFIG-CENTRE.md); previews are
  non-mutating in generic service paths, while known REST dry-run defects, composite audit
  atomicity and live runtime/DB parity remain open. `VERIFIED_REPO` for source chain; remediation
  and runtime parity `PARTIAL`.
- **Identity / delegated access / Support View:** WordPress roles + `PermissionRegistry` capability vocabulary → `AccessRoleService`/`StaffAccessService` delegated role/assignment authority and `syncCapabilities()` (managed-cap filters exclude `manage_options`, self/admin protection, verification, attempted restoration in catch without verifying persisted restored state (syncCapabilities restores managed capabilities only; apply also attempts staff-grant metadata; saveAssignment separately attempts assignment metadata), while role option changes persist before `resyncRoleAssignments()` loops up to 1,000 users and `AccessRoleService` audit runs separately after mutation/sync). `SupportViewController` owner-claim start/exit/mode admin-post handlers (no explicit method guard; nonce and stored-operator capability checks; separate `DelegatedAccessController` explicit POST guard recorded in [02l](02l-ADMINPOST-EVIDENCE-AUTHORITY.md)); `SupportViewSessionService` owner claim, 1,800-second transient context, separate `expires_at + 300` HMAC switch cookie and WordPress auth session cookie, actor restoration and best-effort audit (context expiry alone does not revoke the auth cookie; `end(null)` clears cookie only); `SupportViewRequestGuard` returns early for WP-CLI/cron and `dzn_support_view_*` actions as a guard bypass only (does not dispatch handlers); its method rule allows `GET`/`HEAD`/`OPTIONS` to continue to path admission, denies other methods in read-only after best-effort blocked-attempt recording, and in full mode records a best-effort write attempt before path admission rather than proving side effects; signed switch-cookie expiry is browser metadata/integrity-checked without time comparison while stored context `expires_at` is time-checked; `SupportViewPrincipalResolver` active-principal/link validation. Source call graph in [03g-DEPENDENCY-EVIDENCE-IDENTITY-SUPPORT.md](03g-DEPENDENCY-EVIDENCE-IDENTITY-SUPPORT.md) at `68e39c81`; live WordPress cookie/nonce/DB/concurrency/audit-schema/runtime parity remains open. `VERIFIED_REPO` for source chain; runtime parity `PARTIAL`.
- **Deployment:** PR runtime gate + trusted RCA guard classification → merge → canonical deploy
  workflow with host lock, DB compatibility snapshot, cache flush, append-only deployment history,
  immutable artifact, previous release backup and guarded app-only rollback. `VERIFIED_GITHUB`.

## 5. Known architectural concerns carried into ORP

These are prior-register observations to revalidate in Phase 1/3 (not new ORP findings yet):

1. **Term progress single authority (prior `STATE-01` / current `ORP-ENR-002` P2 POTENTIAL_RISK):** four source-identified Term-progress surfaces plus one retained Enrolment Desk compatibility projection were reported in the prior architecture map and re-checked at `eaf8d111` in [03h](03h-DEPENDENCY-EVIDENCE-SCHEDULING-PROGRESS.md) (Academy, Enrolment workspace, Student admin, Student portal theme plus retained compatibility); the inherited prior-register STATE-01 label carries forward as `ORP-ENR-002` pending same-Term runtime reproduction, and this source-only evidence does not upgrade it to a confirmed defect.
2. **Legacy retained paths:** intentional legacy creation paths remain for import/retirement
   support; must be bounded and monitored so new flows do not use them.
3. **Notification dual-path cutover:** legacy producers (including the separate S-engine composite
   transport and direct legacy producer paths) and the rule engine with direct channel adapters
   coexist behind per-event `engine_cutover` flags; the admin cutover form currently strips dotted
   event keys, and service-level publisher/guard coverage gaps remain if the option is set another
   way. Source call-graph evidence and findings (`ORP-NOT-001`, `ORP-NOT-002`) are recorded in
   [03c-DEPENDENCY-EVIDENCE-NOTIFICATION-CUTOVER.md](03c-DEPENDENCY-EVIDENCE-NOTIFICATION-CUTOVER.md);
   runtime verification remains open.
4. **Background processing ownership:** mix of WordPress cron, plugin workers, host cron (backups)
   and Pi/services workers; verify heartbeat, failure detection and recovery ownership (prior
   `OPS-01/02/03`).
5. **Recording/playback service split and retired entry points:** two separate source-traced paths — registered Meet worker/retention/Mbox/Meet playback plus configuration-dependent companion, and retained LiveKit control-plane/recorder-archiver/signed playback gateway with dormant unregistered capture operations source — plus host/Tailscale/device transports; verify registration/configuration, local vs rsync archive transport, withdrawal/archive-erasure policy vs execution, access control and failure recovery (prior `OPS-05`; source labels in [03f](03f-DEPENDENCY-EVIDENCE-RECORDING.md)).
6. **Attendance/delivery automatic-settlement actor boundary:** Phase P intake/review and Phase O delivery/Lesson completion are separate authorities with staged non-nested settlement, and lifecycle completion (including registered `LessonCompletionAutomationWorker::runLesson` → `CanonicalLessonAuthorityService::presume`, `02e` §2.5), effective Phase O outcome and verified attendance are separate facts; active standard Meet ingestion runs as `ProviderEvidenceSystemActor`, while settlement requires delivery/completion capabilities absent from that strict role; exact provider-command replay attempts convergence under the same role (not an authorized repair), no dedicated automatic settlement worker was found, review capability admits commands but their downstream writes require the relevant Phase O/Lesson authorities, and `settlement_pending` blocks interim presumed completion, is excluded from scheduled escalation and refused by Teacher confirmation while remaining visible to the filtered manual review queue — recorded as `ORP-CLS-001` P1 POTENTIAL_RISK pending runtime reproduction in [03i](03i-DEPENDENCY-EVIDENCE-ATTENDANCE-DELIVERY.md).
7. **Staging gap:** disposable runtime stacks are CI-only; no anonymised persistent environment
   confirmed for failure-injection/soak/DR exercises.

## 6. Verification plan for Phase 1 gate

For each component and operation, record in the inventory: authority class/method, entry points,
dependency edges (with code/config references), tests covering it and verification status. The
reviewer must compare the map against actual call sites and flag any component, route, worker,
service or provider that is undocumented or unverified. `03-ARCHITECTURE-MAP.md` is only gate-ready
when the conceptual arrows are replaced by verified relationships and all major operations have a
single named authority.
