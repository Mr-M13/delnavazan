# DZN-ORP-001 — ATF-053–058 Notification Administration Registration and Coordination (2026-12-27)

**Status:** Working ORP coordination and source-evidence record under the active feature freeze. All
57 ORP findings remain **OPEN/unwaived**; ATF items are **1 / 58 operationally verified or closed** after final ATF-053 verification (ATF-053 verified/closed; remaining 57 ATF items registered/open). No notification source, workflow, deployment, provider
call, production mutation, secret access or direct production database edit was performed by this
docs session. ATF-053 implementation was owned by a separate OpenCode session; this record does not duplicate
its investigation, implementation or deployment. ATF-053 final operational verification is
complete (record `44`): protected test `52118646285` provider-accepted both templates
(`provider_code: 0`, no 104/114), Administrator confirmed both SMS received, and post-success report
`52118743085` found 0 candidates.

**Companion records:** [`41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md`](41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md),
[`39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md`](39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md),
[`08-AUDIT-FINDINGS.md`](08-AUDIT-FINDINGS.md), [`10-REMEDIATION-REGISTER.md`](10-REMEDIATION-REGISTER.md),
[`37-PHASE2-AUDIT-COVERAGE-REGISTER-20261226.md`](37-PHASE2-AUDIT-COVERAGE-REGISTER-20261226.md),
[`09-TEST-TRACEABILITY-MATRIX.md`](09-TEST-TRACEABILITY-MATRIX.md) and
[`PROGRAMME-STATUS.md`](PROGRAMME-STATUS.md).

## 1. ATF-053 external assignment and coordination

- **ATF-053 — urgent SMS Provider Error 114 hotfix (assignment-period snapshot):** externally assigned to OpenCode session
  `ses_d4960ff8fffddWW9su8zO7TqEK`, branch `fix/sms-provider-error-114-20261227`, PR #1409
  (“Hotfix: SMS provider error 114 parameter limit and SMS recovery”). Status at assignment:
  **EXTERNALLY ASSIGNED — IN PROGRESS**; ownership covered implementation, independent review,
  exact-head CI, canonical deployment, guarded production report/test/recovery dispatch and
  operational/provider verification. **Current status: OPERATIONALLY VERIFIED — CLOSED (record
  `44`; see final closure update below).**
- **Earlier monitoring snapshot (before post-deploy verification; current status in record `44`):** implementation and review completed on PR #1409
  (`c61a3905b20e1f038318d21741c77acdd342a8cc`, reviewed head
  `da0f0861b20a87bc872c54c5d682fff1ca8bba79`; fifth temporary DeepSeek independent-session review
  `deepseek/deepseek-flash#max`, child `ses_d48da0da2ffe9K4c3lzxOEodwV`, **APPROVED** exact head,
  never GPT-6.2 approval; exact-head PR runtime gate `52101454454` 27/27 SUCCESS, post-merge main
  gate `52102251282` SUCCESS). The external session then merged PR #1412
  (`6ba8f8042b5974a89022f192d638a4b9f32c4004`, reviewed head `2b75d0add593bfdcfc1e78d4a1f684426225bf97`;
  exact-head CI 27/27 `52104510118`; post-merge main gate `52105409516` SUCCESS) to encode the recovery
  workflow SSH operands after the earlier report invocations failed pre-remote.
- **Deployment (2026-12-27):** canonical `Deploy production` run `52106420796` **SUCCESS** for exact
  `6ba8f8042b5974a89022f192d638a4b9f32c4004`: before `main-c61a3905b20e`, after
  **`main-6ba8f804`**, schema 66 unchanged, migrations 103 unchanged, `db_compatibility=unchanged`,
  primary smoke `RESULT: PASS`, confirmation skipped, maintenance `not_required`/inactive; deployment
  artifact `production-deployment-6ba8f8042b5974a89022f192d638a4b9f32c4004` (ID `17974643151`),
  release artifact `production-release-6ba8f8042b5974a89022f192d638a4b9f32c4004` (ID `17975087547`),
  archive SHA-256 `1bf275c54e27f5843a0f3114077a18c267fac3ad530e1073525b7a3d51cd7ae2`, backup
  `/home/delnavaz/backups/delnavazan-production-cutover/20261227T121211Z-1823602-6ba8f8042b5974a89022f192d638a4b9f32c4004`.
  Earlier deploy runs: `52102273302` failed at the pre-deploy `Require successful PR runtime gate for
  exact SHA` step while the post-merge gate was queued (deploy job skipped, no remote mutation);
  `52103390171` succeeded to `main-c61a3905b20e` (before `main-fb578857dc1d`, schema 66/migrations 103
  unchanged, smoke PASS, maintenance inactive; backup
  `20261227T114539Z-1419092-c61a3905b20e1f038318d21741c77acdd342a8cc`; artifacts `17972729726`/`17972609919`).
- **Guarded report/test/recovery evidence:** early report attempts `52103759031` and `52103888354`
  failed pre-remote (SSH port-22 timeout; runner shell `$7: unbound variable`), and `52106769245`
  on `main-6ba8f804` failed with another pre-remote SSH timeout (exit 255); template-test and recovery
  steps were skipped, evidence was uploaded, and no mutation occurred. After PR #1412, read-only report
  run `52106912083` **SUCCESS** on exact `6ba8f8042b5974a89022f192d638a4b9f32c4004` (`ok=true`,
  `mutation_performed=false`, candidates 0, relevant 0, fingerprint
  `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945`; artifact
  `production-sms-error-114-6ba8f8042b5974a89022f192d638a4b9f32c4004`, ID `17975049177`, 343 bytes).
  Recovery mode was not dispatched because zero eligible rows existed; no obsolete or historical
  notification was resent. Template verification test run `52107009454` failed its assertion because
  SMS.ir rejected both configured templates with `provider_code=104` at route `template_endpoint`:
  `booking.new.teacher` template ID `225445` and `attendance.absence_reported.teacher` template ID
  `249290`, both `provider_accepted=false`, `delivery_confirmed=false`, `permanent_failure=send_refused`
  (artifact ID `17974348986`, 410 bytes). Provider acceptance and actual delivery are **not confirmed**;
  administrator SMS.ir template correction/re-approval remains the external blocker. The latest
  read-only production diagnostic remains run `52098069788` on previous build `main-fb578857dc1d`;
  no post-deploy diagnostic for `main-6ba8f804` was observed at this snapshot. Production serves
  `main-6ba8f804`; at this earlier snapshot ATF-053 remained externally owned/in progress and
  **0/58** ATF items were operationally verified/closed. No ATF-053 operational closure or finding
  closure was claimed at that snapshot; see the final closure update below.
- **Post-deploy verification update (record [`44`](44-ATF-053-VERIFICATION-AND-OPERATOR-HANDOFF-20261227.md)):**
  post-deploy read-only diagnostic run `52111516570` SUCCESS on current build `main-6ba8f804`
  (schema 66 valid, maintenance inactive, 7 Finance exceptions, attendance settlement actor false/
  pending 0, classroom containment active). After the Administrator confirmed SMS.ir templates
  `225445`/`249290` were corrected, protected test run `52111898517` reached production but SMS.ir
  still returned `provider_code=104` / `provider_accepted=false` / `delivery_confirmed=false` for
  both NAME-only template-endpoint requests; no `DATE` parameter is present in the application
  payload and error 114 was not returned. Read-only report run `52112144011` SUCCESS found 0
  failed/retryable candidates (fingerprint
  `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945`), so recovery was not
  dispatched and no obsolete notification was resent. At that snapshot ATF-053 remained externally
  owned/in progress and not closed, with provider acceptance/actual delivery blocked pending SMS.ir
  template/account correction; this is superseded by the final closure update. **Final closure update (record `44`):** after the approved Iranian
  test recipient was saved through the authorised Notifications admin form, final protected test run
  `52118646285` SUCCESS at 2026-12-27T13:54:14Z returned `provider_accepted=true` / `provider_code=0`
  for both templates `225445`/`249290` (no 104/114; only NAME/no DATE), and the Administrator
  confirmed both test SMS received on the approved handset; post-success report `52118743085`
  SUCCESS at 13:55:05Z found 0 candidates; **ATF-053 is operationally verified/closed (ATF 1/58)**
  while all 57 ORP findings remain OPEN/unwaived pending formal finding-closure review.
- **No duplication:** this docs session has not edited notification source, controllers, workers,
  adapters, tests, recovery scripts, workflows, `AGENTS.md`, `platform/docs/NOTIFICATION-TEMPLATE-INVENTORY.*`
  or `platform/docs/SMS-IR-PROVIDER-READINESS.md`. It only records the external assignment and
  coordinates shared ORP docs (`08` and `41`) with PR #1409/current `main` before merging this docs
  work.
- **Deployment sequencing:** PR #1409 owns the SMS hotfix deploy and guarded production
  report/test/recovery workflow dispatch. This record’s docs PR is docs-only and requires no
  production dispatch. No second production deployment may be queued or run concurrently; production
  remains on the latest canonical deployed SHA until the hotfix session completes its authorised
  sequence and reports exact run/deploy/recovery evidence.

## 2. ATF-054–058 — notification engine administrative management gaps

These five items register source-observed administrative management gaps in the notification engine
work surfaces. They are associated with existing notification findings `ORP-NOT-001–004` and
`ORP-REM-015`; **no new ORP finding is counted** at registration, no finding is closed or waived, and
no live provider/runtime behaviour is claimed. Classifications are management-gap triage, not
operational closure.

| ID | Reported gap / intended behaviour | Source evidence | Classification / impact | Related ORP / rules | Dependencies and next step | Phase | Acceptance criteria and verification evidence | Status |
|---|---|---|---|---|---|---|---|---|
| **ATF-054** | Notification template **bulk preparation/approval/publish workflow is not reachable from the admin UI**. Intended: authorised administrators can run the existing bulk draft→approval→publish workflow with capability/nonce gates, visible step results, blocked-copy explanations and audit/history, without publishing or enabling channels implicitly. | `NotificationManagementController::register()` registers 18 individual hooks but not the public bulk handlers (`prepareCatalogueDrafts`, `approveOperationalDrafts`, `approveAllDraftsOnce`, `publishReviewedDrafts`) at `NotificationManagementController.php:44-64,1056-1151`; `lastWorkflowResult()` is written by `rememberWorkflowResult()` but never rendered; bulk library methods exist and are tested at `NotificationTemplateLibrary.php` and `notification-management-unit.php:708,828,869-887`; no `admin_post_dzn_notification_prepare_drafts`/`publish_drafts` registration found in source. | **Functional gap**, P2 (operators cannot use the intended bulk workflow from UI; dormant helper surface can drift; more manual per-template work and inconsistent readiness). | ATF-WP11; `ORP-NOT-001–004`, `ORP-REM-015`; Q-5; BR-030/034; WF-NOT; WP-C2 notification admin evidence `02ad`. | Add visible admin actions/forms wired to existing handlers/library methods with capability/nonce checks, review/publish gates and result/blocked-list display; preserve immutable versions, no implicit channel enable/send, no secret/PII exposure; UI/RTL/mobile/accessibility and contract/runtime tests. | **B — 2/6** | Admin can trigger the three bulk steps and see outcomes/blocked reasons; every write is cap/nonce gated and audited; draft/approval policy and immutable version rules unchanged; no channel enabled or message sent by template workflow; tests cover permissions, stale/blocked cases, idempotent repeat, read failure and UI; no dormant/unregistered duplicate path. | REGISTERED — source gap confirmed |
| **ATF-055** | **Notification template/event/channel administration lacks transactional concurrency protection, and sensitive-event disable policy is contradictory**. Intended: concurrent admin edits/approvals/publish/toggles cannot silently overwrite each other; sensitive (security/account/payment) notifications require an explicit, consistent policy — either server-side refusal or clearly approved warning-only behaviour — with audit and no accidental outage. | `NotificationTemplateLibrary.php:145-154,925-932` mutates non-autoloaded options via read-modify-write (`option()`/`putOption()`) and audit is a separate option write; no transaction/row lock/revision token found in the library. Library docblock at `:908-911` says disabling mandatory events “is refused”, but `saveEventEnabled()` stores `$enabled` and returns the mandatory flag; controller renders the Disable button for every event with a warning only (`NotificationManagementController.php:363-377,582-612,1210-1228`); unit test `notification-management-unit.php:524-528` expects a sensitive notification can be disabled as warning-only, contradicting the docblock. | **Potential defect**, P2 (source-proven option race and policy/behaviour contradiction; concurrent operators can lose an edit/audit entry; an administrator can disable mandatory security/payment notifications; runtime/DB race not reproduced). | ATF-WP11; `ORP-NOT-001–004`, `ORP-REM-015`; Q-5; BR-030/034; INV-017/018; `02ad` source observations. | Resolve sensitive-event policy explicitly with Administrator (refuse server-side vs warning-only with stronger confirmation) and make docblock/tests/UI agree; add transactional/locked or compare-and-set/versioned option persistence or dedicated storage for template/draft/approval/audit/event/channel writes; preserve atomic audit; concurrency fixtures; no silent overwrite. | **B — 2/6** | Two concurrent admin writes cannot lose an update/audit silently; stale/conflicting writes fail closed with clear message; sensitive-event disable behaviour matches approved policy in service, UI, audit and tests; mandatory event cannot be disabled accidentally/bypassing UI if refusal policy is chosen; no regression to immutable versions or publish gates. | REGISTERED — potential defect/policy decision required |
| **ATF-056** | **Test-delivery panel semantics, fallback destinations and retry safety**. Intended: test delivery uses only explicitly configured academy-owned test destinations (never personal hardcoded fallbacks), states truthfully whether it exercises direct provider handoff or canonical queue/copy/consent, labels handoff vs delivery, and retries only eligible failed/uncertain attempts with clear duplicate warning/idempotency and audit. | `NotificationTestDeliveryService.php:20-35` falls back to hardcoded personal email/phone constants when saved destination is missing/invalid; `send()` (`:48-168`) calls provider bindings directly, bypassing canonical dispatch eligibility/consent/suppression/published template snapshots and recording history only in an option; `retry()` (`:171-187`) accepts any matching history row (including `handed_off`) and generates a fresh random idempotency key; UI copy says “through the production notification pipeline” and offers Retry on every history row (`NotificationManagementController.php:438-487`); no central audit found. | **Potential defect**, P2 (unexpected personal-contact fallback; misleading canonical-pipeline claim; retry of an already handed-off test can duplicate a message; history lacks central audit; provider delivery not executed). | ATF-WP11; `ORP-NOT-001–004`, `ORP-REM-015`; Q-5/O-8; BR-030/034; WP-C2 source observation. | Remove personal/static fallback or require explicit saved approved test destination; make UI/service copy distinguish direct test transport from canonical queue where applicable and never claim delivery; restrict retry to failed/uncertain with bounded/idempotent semantics and duplicate warning; central audit/privacy-safe history; tests for empty/invalid destination, handed-off retry refusal, uncertain duplicate warning, provider-double failure, audit; authorised O-8 provider verification. | **B — 2/6/7** | No hardcoded personal fallback is used; missing/invalid test destination blocks with clear setup instruction; UI truthfully labels transport and handoff vs delivery; retry eligibility enforced server-side with idempotency/duplicate warning/audit; history has no sensitive exposure; tests cover states/failures; any real provider test only after O-8 authorisation. | REGISTERED — potential defect; O-8 required for live provider test |
| **ATF-057** | **SMS.ir approved-template administrative readiness and contract visibility**. Intended: administrators can see per-event approved SMS body, configured provider template ID, required parameters/variable order and provider-limit validation/compatibility, obtain clear readiness/blocked guidance and safe refresh/validation where provider supports it; local copy never rewrites provider wording. | Notification editor SMS panel is read-only and only displays fixed registry body plus configured ID (`NotificationManagementController.php:968-991`); provider refresh action calls only `MetaWhatsAppTemplateDiscoveryService` (`:1185-1208`), with no SMS.ir provider validation/refresh. SMS templates/parameter mappings are hardcoded in `SmsIrTemplateRegistry.php:22-113`; Integration settings accepts template IDs (`IntegrationSettingsService.php:93`; `IntegrationControlPlaneController.php:516-523`) without an admin contract/limit check in the notification workspace. ATF-053 error 114 shows the operational cost of an unverified parameter contract. | **Functional gap**, P2 (admins cannot verify SMS template readiness or parameter/length limits in the notification workspace; provider template mismatch can surface only as send failures; ties directly to ATF-053). | ATF-WP11 + ATF-WP06 (ATF-053); `ORP-NOT-001–004`, `ORP-REM-015`; Q-5/O-8; BR-030/034; `platform/docs/SMS-IR-PROVIDER-READINESS.md`. | Reuse `SmsIrTemplateRegistry`/`SmsParameterValidator`/Integration settings as authority; show exact provider ID/body/required parameters/limits and validation state per event; block/explain missing or invalid mapping; expose provider refresh/validation only if supported, otherwise explicitly mark external; never edit provider wording locally; tests/UI; coordinate with ATF-053 evidence and provider confirmation without duplicating it. | **B — 2/6/7** | Notification workspace shows truthful SMS.ir template ID/body/variables/parameter-limit validation and readiness; missing/invalid config is plainly blocked with next action; long/unsupported parameters flagged before send; external provider approval not fabricated; no local rewrite of approved provider wording; provider-double/UI/RTL tests; any live verification via O-8/ATF-053 evidence. | REGISTERED — source gap confirmed; coordinate ATF-053 |
| **ATF-058** | **Exact notification retry/repair administration lacks full binding/eligibility evidence and request idempotency**. Intended: one bounded retry of an existing failed/expired notification shows safe preview/status, proves recipient/subject/template binding and current consent/eligibility/window before queuing, uses a stable request idempotency key so double-submit cannot duplicate commands, and explains refusals honestly. | `NotificationManualDeliveryService.php:10-16,33-78,81-155` claims exact recipient/subject binding but validates only allowed aggregate/id, notification/outbox failed/expired state and outbox expiry; it does not re-verify stored recipient digest, consent, template binding or payload digest, and subject allowlist at `:20` excludes e.g. renewal/collection/refund-review aggregates as noted in `03u`/`02q`. `DiagnosticsController.php:395-423` creates a fresh `wp_generate_uuid4()` per HTTP request (so duplicate submissions use distinct keys), has no preview/expected-state call, and its confirm/comment says recipient/template are re-checked; retry UI lives in System Health notification register (`DiagnosticsController.php:217-244`) while `NotificationManagementController.php:1733-1743` retains unused `manualRetryError` copy; `CoordinationCaseController.php:248` also uses fresh UUID command keys. | **Potential defect**, P2 (operator can queue retry after consent/recipient/template changed; duplicate HTTP submits can create multiple command rows if state requeues; UI claims stronger checks than service performs; administrative retry path fragmented; runtime/provider effect not executed). | ATF-WP11; `ORP-NOT-001–004`, `ORP-REM-015`; Q-5; BR-030/034; INV-017/018; `02q`/`03u` source evidence. | Add server-side revalidation of recipient binding/consent/template/window/payload digest using canonical read authorities; stable idempotency key derived per rendered form/action (not fresh UUID per request) with expected version; expose safe preview/eligibility and accurate refusals; align UI copy with actual checks; unify or clearly document retry location; tests for double-submit, stale state, changed consent/recipient/template, excluded subject aggregates and transaction rollback; no blind resend. | **B — 2/6** | Retry preview shows exact safe notification/recipient-binding/template/window eligibility; service revalidates binding/consent/template/window under lock; double-submit replays one command, not duplicates; stale/ineligible state refuses clearly; allowed subject policy documented and tested; UI copy matches behaviour; no notification content/contact leakage; tests/contracts pass. | REGISTERED — potential defect; source review required before implementation |

## 3. Coordination and shared-file boundaries

- **Shared files with PR #1409:** `docs/engineering/orp/08-AUDIT-FINDINGS.md` and
  `docs/engineering/orp/41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md` are modified by
  PR #1409 for ATF-053. This session does not edit PR #1409's branch/worktree; its own docs branch
  is reconciled with `origin/main` after PR #1409 merges, preserving the ATF-053 registration and
  adding ATF-054–058/count/status synchronization without overlapping notification source files.
- **Notification shared files reserved for the SMS hotfix session until its PR/deploy completes:**
  `platform/src/Integrations/Notifications/**`, `platform/src/Core/Application/Notification*`,
  `platform/src/Integrations/Booking*Notification*`, `platform/src/Integrations/SmsIrAdapter.php`,
  `platform/tests/sms-*`, `platform/tests/notification-*`, `deployment/qa/sms-provider-error-114-*`,
  `.github/workflows/recover-sms-provider-error-114.yml`, `.github/workflows/pr-runtime-gate.yml`,
  `AGENTS.md`, `platform/docs/NOTIFICATION-TEMPLATE-INVENTORY.{json,md}`,
  `platform/docs/SMS-IR-PROVIDER-READINESS.md`, and workflow safety docs.
- **Sequencing:** no ORP docs deployment is dispatched. ATF-053 implementation/deployment remains
  owned by session `ses_d4960ff8fffddWW9su8zO7TqEK`; observe its final review/CI/deploy/report-test-recovery
  and post-deploy diagnostic/operational evidence; final verification is now recorded in record
  `44` and the ORP registers. Production serves `main-6ba8f804` from deploy `52106420796`; the final
  protected test `52118646285` provider-accepted both templates (`provider_code: 0`, no 104/114),
  the Administrator confirmed both SMS received, and the post-success report found 0 candidates.
  No further SMS hotfix session action is required; do not run a parallel production deployment or
  duplicate provider verification.

## 4. Verification layers and closure boundary

Registration and source evidence are not operational verification. ATF-054–058 remain
`REGISTERED`; all five need implementation/decision where applicable, independent review,
exact-head CI, deployment where code changes, and operational verification. ATF-053 is now
operationally verified/closed (record `44`); its verification does not close associated ORP
findings by itself. All 57 findings remain OPEN/unwaived; ATF is **1 / 58** operationally verified or closed (ATF-053 verified/closed); freeze
remains ACTIVE; recording containment remains active; notification rule-engine cutover remains off.
