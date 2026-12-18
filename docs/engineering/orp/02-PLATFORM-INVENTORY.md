# DZN-ORP-001 — Platform Inventory

**Phase:** 1 IN PROGRESS from 2026-12-17 (Phase 0 passed/verified; initial repo inventory, live
baseline and candidate entry-point scan recorded; exhaustive enumeration and verification underway)
**Baseline:** original `origin/main` `a5f36308`; live baseline diagnostics from main `b5bd4484`,
2026-12-17
**Verification legend:** `VERIFIED_REPO` = confirmed in repository at baseline; `PARTIAL` =
repository evidence exists but wiring/completeness needs Phase 1 enumeration; `UNVERIFIED_HOST` =
production/host fact not independently verified; `UNVERIFIED_PROVIDER` = provider account/state not
independently verified.

This document does not copy secrets, credentials, account identifiers or personal data. Production
host and provider fields are recorded by name only and must be populated with read-only evidence
during Phase 0/1 without credential values.

## 1. Programme-level components

| ID | Component | Location | Responsibility | Verification | Notes |
|---|---|---|---|---|---|
| C-01 | WordPress core | Hosted WordPress | CMS, users, roles, options, cron, REST foundation | UNVERIFIED_HOST | Version/active plugins to be captured read-only. |
| C-02 | Delnavazan Platform plugin | `platform/` (`platform/delnavazan-platform.php`) | Canonical domain/backend, workflows, APIs, admin, integrations | VERIFIED_REPO | Version 0.1.0; schema 66; migration head `103_notification_rule_engine`; build ID `stripe-live-mode-20261106.1`. |
| C-03 | Core/Application/Infrastructure | `platform/src/Core/**` | Container/bootstrap, migrations, persistence, scheduling, configuration, support services | PARTIAL | Migration runner `Core/Infrastructure/Migration/Migrator.php`. Full service map pending Phase 1. |
| C-04 | Admin dashboard / Academy console | `platform/src/Admin/**`, `theme/` views | Overview, Enrolments ledger, Operations/System Health target, Configuration Centre, diagnostics, record actions | PARTIAL | Overview = Needs Attention + Coverage Clock; Academy/Enrolments joined ledger documented in `AGENTS.md`. |
| C-05 | Student and Teacher portals | `platform/src/Portals/**` | Portal authentication views, bookings/enrolments, classroom, notifications, tuner pilot | PARTIAL | Routes/capability enforcement to be enumerated. |
| C-06 | Public site and PWA | `theme/`, `platform/src/Public/**`, `platform/src/Pwa/**` | Marketing/legal/policy pages, SEO redirects, installable app shell, service worker | PARTIAL | Public legal-policy and PWA shell contracts exist in CI. |
| C-07 | Booking engine | `platform/src/**` (booking domain) | Intro requests, teacher allocation/offers, confirmation, reschedules, cancellation, waiting list | PARTIAL | Extensive runtime/stress suites; class names and entry points to enumerate. |
| C-08 | Enrolment engine | `platform/src/**` (enrolment domain) | Post-intro conversion, direct-renewal enrolment, terms, canonical lessons, progress, attendance | PARTIAL | Direct-term and post-intro authorities documented in `AGENTS.md`. |
| C-09 | Finance engine | `platform/src/Integrations/Payment/**` + finance domain services | Checkout, Stripe payments/webhooks, offers, instalments, refunds, statements, financial exceptions | PARTIAL | Dedicated finance runtime suites exist; reconciliation depth pending Phase 3. |
| C-10 | Notification engine | `platform/src/Integrations/Notifications/**` | Catalogue/templates, rules, composite transport (portal, email, WhatsApp, SMS), retries, delivery evidence | PARTIAL | Rule engine, booking groups and provider bindings documented; live delivery unverified. |
| C-11 | Classroom / Meet integration | `platform/src/Integrations/GoogleWorkspace/**` + classroom domain | Google Meet links, calendar projections, attendance evidence, class delivery | PARTIAL | Consent lifecycle runtime and recording/attendance contracts exist. |
| C-12 | Recording / playback pipeline | `platform/src/Integrations/LiveKit/**`, `services/playback-gateway/`, `services/recorder-archiver/`, `platform/src/Core/**` recording services | Recording consent/retention, upload/archival, playback gateway and access control | PARTIAL | Runbook `docs/MEET-RECORDING-RUNBOOK.md`; migration `102_meet_recording_retention`. |
| C-13 | DelKook tuner | `platform/src/Tuner/**`, `theme/` assets | Internal Setar tuner pilot behind `DZN_TUNER_PILOT_ENABLED` / `dzn_tuner_pilot_enabled` | VERIFIED_REPO (default-off) | Synthetic benchmark only; real device/recording evidence remains blocked per tuner docs. |
| C-14 | WhatsApp booking groups | `platform/src/Integrations/WhatsAppGroups/**` | Group creation/invite lifecycle webhook for confirmed introductions | PARTIAL | Contracts exist; live provider state unverified. |
| C-15 | Configuration Centre | `platform/src/Integrations/Configuration/**`, `platform/src/Core/Configuration/**` | RCA-1 operational config: draft→preview→publish, history/restore, audit; notification/pricing delegates | PARTIAL | Migration 101; docs/engineering/CONFIGURATION-CENTRE.md; REST `delnavazan-platform/v1/configuration/*`, WP-CLI `wp dzn-config`. |
| C-16 | Playback gateway service | `services/playback-gateway/` | Separate gateway for recording playback | PARTIAL | Deployment/runtime details pending infrastructure audit. |
| C-17 | Recorder/archiver service | `services/recorder-archiver/` | Recording archive processing | PARTIAL | " |
| C-18 | Infrastructure services | `services/infra/` | Raspberry Pi/recording/projection support scripts and units | PARTIAL | Host deployment state UNVERIFIED_HOST. |
| C-19 | Background workers / scheduled jobs | WordPress cron + plugin workers + optional workers | Settlement/activation, reminders, reconciliation, recording retention, notification delivery, diagnostics | PARTIAL | Worker names/heartbeats to enumerate in Phase 1. |
| C-20 | Deployment and corrective tooling | `deployment/**`, `.github/workflows/**`, `tools/ci/**` | Guarded deploy, RCA pipeline, backup/restore, QA/corrective commands, CI contracts | VERIFIED_REPO | 30 workflow files; no local build. |
| C-21 | Operational and engineering docs | `docs/**`, `README.md`, `AGENTS.md` | Runbooks, architecture, audits, policies, governance | VERIFIED_REPO | Prior reliability register at `docs/engineering/RELIABILITY-PROGRAMME-REGISTER-20261214.md`. |

Repository size at baseline (measured for orientation only, not a completeness metric):
`platform/` ~950 PHP files under `platform/src`; `platform/tests/` ~810 top-level files;
`theme/` ~225 files; `services/` ~68 files; 30 workflows in `.github/workflows/`.

## 2. External services and integrations

| ID | Dependency | Used for | Configuration source | Verification |
|---|---|---|---|---|
| X-01 | Stripe | Card/checkout payments, refunds, webhooks, reconciliation | Plugin settings / environment secrets (names only; never values) | UNVERIFIED_PROVIDER; test doubles/synthetic provider in runtime suites |
| X-02 | Google Workspace (OAuth, Calendar, Meet) | Calendar projections, Meet links, class/recording evidence | OAuth credentials/settings (names only) | UNVERIFIED_PROVIDER |
| X-03 | Meta WhatsApp Business Cloud API | Reviewed template messages, booking groups, webhooks | Meta access token/WABA ID secret names per workflow; template registry | UNVERIFIED_PROVIDER; template approval not assumed |
| X-04 | SMS.ir | Reviewed SMS templates | Provider binding/settings | UNVERIFIED_PROVIDER |
| X-05 | Email transport (host mail or SMTP) | Transactional and admin email | WordPress mail settings / SMTP config (no values) | UNVERIFIED_PROVIDER; SPF/DKIM/DMARC guidance in notification verification doc |
| X-06 | LiveKit / recording infrastructure | Recording/playback media path | Service config/env names | UNVERIFIED_HOST |
| X-07 | Hosting: `cp119.hosting-cloud.net` (per README) | Web host, PHP/MariaDB, SSH deploy target, backups | GitHub `production` environment secrets | UNVERIFIED_HOST (not accessed this session) |
| X-08 | GitHub Actions / protected environment | CI, deploy, corrective workflows, backup install | Repository settings/ruleset | VERIFIED_GITHUB (ruleset, environment, recent runs) |
| X-09 | Optional encrypted rclone remote | Offsite backup copy | Host cron env (owner action) | UNVERIFIED_HOST; latest install recorded OFFSITE=skipped in tooling |

No credential values, tokens, private keys, host passwords or personal data may be recorded in this
inventory.

## 3. Entry-point inventory (starting set)

Phase 1 must produce the exhaustive list with auth, inputs/outputs, side effects, dependencies,
error handling and tests. Categories to enumerate:

**Phase 1 extraction progress (2026-12-17; detailed slices 2026-12-18):** detailed working register in
[`02a-ENTRY-POINT-REGISTER.md`](02a-ENTRY-POINT-REGISTER.md); per-entry-point evidence slices for
the four public booking REST routes, the two authenticated commercial-promotion REST routes, the
two authenticated payment-execution reconciliation REST routes, the five authenticated Student
checkout REST routes, the nine Configuration Centre REST routes (including confirmed `ORP-GOV-001`/`ORP-GOV-002` and potential risk `ORP-GOV-003`; isolated handler harness in `docs/engineering/orp/evidence/configuration-rest-handler-harness.php`; outputs captured in `08-AUDIT-FINDINGS.md`) and the three public portal action REST routes (`/portal/join`, `/portal/absence`, `/portal/absence/confirm`; controller option gate, fixed surface buckets, message-classified refusal evidence transaction, handle/token digest+binding validation, join root/capability locks and raw-hash AES unseal, non-mutating GET renderer with handler admission/refusal writes, consumed replay guards/reduced response and canonical attendance replay, claim/lease/outcome flow; local Phase-W tests and baseline-reproduced unrelated remediation-contract failure recorded) and the five Recording service REST routes (`/recordings/playback`, `/recording-service/pull`, `/recording-service/callback`, `/recording-service/health`, `/recording-service/deletion-authorisation`; signed-envelope trust boundary, per-user playback rate/nonce and signed grant/access audit, command lease transaction, callback transitions/idempotency/archive confirmation/source deletion/partial transactions, health option write, signed deletion authorisation, local archive/policy/eligibility test results and runtime open verification) and the two Meet recorder companion REST routes (`/meet/recorder/next`, `/meet/recorder/result`; bearer-token authorization/fail-closed config, fixed one-minute 120 bucket, MySQL advisory-lock queue prune/claim/vault join URI, result validation with complete boolean ignored and normal-return 200, best-effort event audit, producers include shared resolver for both Teacher and Student; local reconciliation/classroom source contracts passed), and the three active webhook ingress controller groups (`StripeWebhookController` provider/account and bare-provider shapes: raw body read by controller, provider/account resolved before signature verification, receipt stores keyed selector/payload/signature/source digests + `body_bytes` (never raw body), bounded best-effort fixed-window plain-SHA-256 scope-hash option counter (non-atomic read/modify/write, unchecked `update_option`), unique event/fact-digest claims, separate intro authority outside commercial fenced R1/R2 work units; `MetaWhatsAppWebhookController` GET challenge + POST HMAC over exact raw body, event-row keyed-digest intake (deduplicates identity only; terminal replay vs nonterminal re-entry, not guaranteed once-only processing), STOP suppression, delivery evidence, delegated absence handler that may submit canonical attendance claim or cancel eligible intro with reviewed notices/provider retraction; `MetaGroupsWebhookController` GET challenge + POST HMAC/lifecycle ledger where `groups` counts handled entries, errors guarded against overwriting created rows, admin alert is non-atomic check/send/marker-on-success; source-verified, runtime suites open). LiveKit webhook/token/administrator controllers remain archived/unregistered source per retirement contracts (see 02a/02b), not active routes; `LiveKitAdministratorClassroomController.register()` only source-declares admin-post `dzn_admin_classroom_meet` and REST `/admin/classroom/meet-link`, while `EnrolmentWorkspaceView` renders both an admin-post form and REST copy-link button (neither proves active registration/runtime defect); `livekit-portal-integration-contract.php` fails on unchanged baseline portal-availability assertion (not claimed pass) are in
[`02b-ENTRY-POINT-EVIDENCE.md`](02b-ENTRY-POINT-EVIDENCE.md). Direct scan found **39**
`register_rest_route` calls across **17** files; **42** `wp_schedule_event`/`wp_schedule_single_event`
calls; **5** WP-CLI roots (`dzn-config` 9 subcommands, `dzn-meet` 16, `dzn-legal` 2,
`dzn-direct-term` 2, `dzn-post-intro` 2 observed); **0** `add_shortcode`/`register_block_type`
occurrences in `platform/src`+`theme`; **0** `wp_ajax_` registrations in `platform/src`. WP-CLI command-root mapping for the five `wp dzn-*` roots is in [`02c-WPCLI-EVIDENCE.md`](02c-WPCLI-EVIDENCE.md). Detailed worker evidence for five scheduled hooks (NotificationWorkerBootstrap, NotificationRuleDispatchWorker, BookingCalendarProjectionWorker, GoogleCalendarProjectionWorker, WhatsAppBookingGroupWorker) is in [02d-WORKER-EVIDENCE.md](02d-WORKER-EVIDENCE.md). Detailed worker evidence for six further activation/expiry/lesson-automation hooks (DirectTermActivationWorker, PostIntroActivationWorker, IntroPaymentExpiryWorker, LessonRescheduleWorker, LessonCompletionAutomationWorker, IntroCompletionDeadlineWorker) is in [02e-WORKER-EVIDENCE-ACTIVATION.md](02e-WORKER-EVIDENCE-ACTIVATION.md) (11 of 37 hooks detailed across 02d/02e). Detailed worker evidence for six further booking/recording/reminder hooks (BookingAllocationWorker, BookingAllocationNotificationWorker, BookingCancellationRetractionWorker, RecordingReconciliationWorker, IntroReminderWorker, LessonReminderWorker) is in [02f-WORKER-EVIDENCE-BOOKING.md](02f-WORKER-EVIDENCE-BOOKING.md) (17 of 37 hooks detailed across 02d/02e/02f). Detailed worker evidence for five further workspace/attendance/consent/invitation/ads hooks (GoogleWorkspaceWorker, AttendanceEscalationWorker, ConsentLifecycleWorker, TeacherInvitationDeliveryWorker, ChatGptAdsConversionWorker) is in [02g-WORKER-EVIDENCE-WORKSPACE.md](02g-WORKER-EVIDENCE-WORKSPACE.md) (22 of 37 hooks detailed across 02d/02e/02f/02g). Detailed worker evidence for six further finance/notification hooks (PortalNotificationRecorder, TeacherStatementEmailWorker, AdminIntroWhatsAppNotifier, FinanceOutboxIntentDispositionService, FinanceNotificationService, TeacherStatementScheduleService) is in [02h-WORKER-EVIDENCE-FINANCE.md](02h-WORKER-EVIDENCE-FINANCE.md) (28 of 37 hooks detailed across 02d/02e/02f/02g/02h). Detailed worker evidence for five further lifecycle/survey/renewal hooks (BookingNoMatchWhatsAppWorker, BookingStudentNotificationWorker, retired/unregistered LiveKitAttendanceReconciliationWorker, PostIntroSurveyWorker, RenewalAutomationWorker) is in [02i-WORKER-EVIDENCE-LIFECYCLE.md](02i-WORKER-EVIDENCE-LIFECYCLE.md) (33 of 37 hooks detailed across 02d/02e/02f/02g/02h/02i, including one retired/unregistered LiveKit hook). Detailed worker evidence for the final four notification/renewal hooks (BookingCoordinationNotificationService, LessonLifecycleNotificationService, RenewalAutomationNotificationService, RenewalReminderWorker) is in [02j-WORKER-EVIDENCE-NOTIFICATION.md](02j-WORKER-EVIDENCE-NOTIFICATION.md) (37 of 37 hooks detailed across 02d-02j, including the retired/unregistered LiveKit hook caveat). Detailed finance admin-post action evidence for four controllers/seven hooks (FinanceStatementController, FinanceReconciliationController, FinancePayabilityController, OwnerFollowupPaymentController) is in [02k-ADMINPOST-EVIDENCE-FINANCE.md](02k-ADMINPOST-EVIDENCE-FINANCE.md). Detailed authority admin-post action evidence for four controllers/nine hooks (DelegatedAccessController, SupportViewController, PortalCapabilityController, LegalPagesController) is in [02l-ADMINPOST-EVIDENCE-AUTHORITY.md](02l-ADMINPOST-EVIDENCE-AUTHORITY.md).
**Admin-post extraction now resolves 192 distinct action names across 61 source files** (literal
registrations, class-constant concatenations and loop groups): this is a working extraction, with
handler auth/capability/nonce/side-effect/test/owner mapping still pending and not a claim of
Phase 1 gate completeness. Worker hook constants extracted with class names corrected in annex §4.
Counts are not yet auth/side-effect/test verified; Phase 1 continues.

| Category | Known examples / initial evidence | Source to enumerate | Status |
|---|---|---|---|
| REST endpoints | 39 registrations/17 files with methods/auth/trust-boundary notes now recorded in annex §1: `configuration/*` (9, VIEW/MANAGE/PUBLISH caps), `student/*checkout*` (5, logged-in + REST nonce), `portal/*` (3 public callback with option gate+token+rate), recording/playback + signed recorder-service (5), `admin/payment-execution/*reconcile` (2, `dzn_manage_payment_execution`+nonce), bearer-token Meet recorder (2), active Stripe/Meta/MetaGroups webhook signature ingress source-verified (runtime pending), dormant/unregistered LiveKit source routes recorded in 02a/02b, promotion (logged-in+nonce), booking routes (public/CSRF) | `02a-ENTRY-POINT-REGISTER.md` §1 | PARTIAL — inputs/outputs/side-effects/tests mapping underway |
| AJAX / admin-post actions | Working annex resolves 192 distinct action names across 61 controller files (literal + class-constant + loop registrations), listed by controller; no `wp_ajax_` in `platform/src`; handler auth/side-effects/tests/owner mapping pending | Working table in annex §2 — per-handler verification pending | PARTIAL |
| Webhooks / signed service boundaries | Provider webhook ingress: Stripe payment-provider events, Meta WhatsApp `/provider-events/meta`, Meta groups `/provider-events/meta-groups`. LiveKit webhook/token/admin controllers are archived/unregistered source (retirement contracts; not active ingress). Separate trust boundaries: signed recorder-service operations (`/recording-service/{pull,callback,health,deletion-authorisation}`), bearer-authenticated operator companion (`/meet/recorder/{next,result}`), logged-in playback grant | Annex §1/§5; signature/replay verification pending | PARTIAL |
| Shortcodes / blocks | No `add_shortcode`/`register_block_type` found in candidate scan; confirm no other rendering entrypoints | Annex §5 | PARTIAL — verify none missed |
| Scheduled tasks / cron | 42 `wp_schedule_event`/`wp_schedule_single_event` call sites; 37 worker hook constants with source-extracted recurrence in annex §4: 14 `dzn_two_minutes`, 7 `dzn_five_minutes`, 2 `five_minutes` (custom slug 300s default), 6 `hourly` (2 also have additional one-shot enqueue triggers: finance notification, teacher statement email), 4 `daily`, 4 source-confirmed one-shot triggers; 5 live hooks confirmed via release diag (`dzn_google_meet_classroom_worker` every 5m, post-intro activation, lesson reschedule, lesson completion automation, calendar projection); WP-Cron enabled; full production scheduled-hook parity + host/Pi cron pending | Annex §4; [02d-WORKER-EVIDENCE.md](02d-WORKER-EVIDENCE.md) and [02e-WORKER-EVIDENCE-ACTIVATION.md](02e-WORKER-EVIDENCE-ACTIVATION.md) and [02f-WORKER-EVIDENCE-BOOKING.md](02f-WORKER-EVIDENCE-BOOKING.md) (17 of 37 hooks across 02d/02e/02f); [02g-WORKER-EVIDENCE-WORKSPACE.md](02g-WORKER-EVIDENCE-WORKSPACE.md) (five further hooks; 22 of 37 total; [02h-WORKER-EVIDENCE-FINANCE.md](02h-WORKER-EVIDENCE-FINANCE.md) (six further hooks; 28 of 37 total)); approved read-only diagnostics/operator reports | PARTIAL |
| WP-CLI commands | Five source-verified command roots (01/02a/02b; detailed per-subcommand authority, inputs, writes and outputs in [02c-WPCLI-EVIDENCE.md](02c-WPCLI-EVIDENCE.md)): `dzn-config` (9; VIEW/MANAGE/PUBLISH + CLI handler upfront pricing `dzn_manage_commercial_catalogue`/`manage_options` and notification `dzn_manage_notification_templates` before either mode; `get` sanitized selected key/empty positional beats --key, only empty selected key calls no-arg currentWithVersion source observation; `draft --draft-id` unmatched ID creates fresh generated draft, owner/status guard only existing row; `publish --draft-id` requires existing owned status draft else draft_unavailable and blank reason falls back to saved draft reason; notification preview+publish hard-wired email; live notification library has separate registerTemplate/registerVersion/storeVersionBody/activateVersion/draft cleanup/library audit writes, already-active idempotent returns after attempted body store, CLI Configuration audit separate with caller idempotency key only there; pricing previewBundle ignores onlyRegions, live saveRegion own tx writes selected region, calls syncProducts even changed:false, regional audit before commit, separate Configuration audit), `dzn-meet` (16; subcommand/delegate authority caps; booking_recovery dry-run reader caps/provider-integrations-only gap; reconciler per-op revalidation/no batch rollback/provider/classroom/booking writes/nonthrowing retryable counted succeeded; replace_teacher provider co-host before Calendar/local convergence; non-2xx Calendar PATCH calls recordProviderFailure before throwing (local provisioning/blocked transition, active_slot 1/null, recording disabled, audit/alert attempt) while replacement co-host stays and ready/cleanup unreached; cleanup removeOtherCoHosts best-effort unchecked responses/no old-cohost access verification; classroom teacher_id update separate from canonical lesson assignment; booking confirmation commits before try/catch-swallowed hook, WhatsAppGroupWorker local ledger/schedule and NotificationRuleBootstrap outbox argument observation, dispatch/confirm confirmed replays no notice/action; rollback disconnect(false) disconnected not revoked, clears active_slot/sets updated_by actor, separate quarantine/update/audit no revoke; cutover hyphen key, map identity cap, participant API credential writes/sessions output; outputs JSON digest branch/--discover warning/full plan digest vs short plan id), `dzn-legal` (provision/status no guard; status preserved not content; page then metadata separate non-atomic; legacy adoption defaults on/--no-adopt-legacy disables; already_current metadata/slug; future->draft; trash lookup caveat), `dzn-direct-term` (provision_actor/status; helper/delegate guard mismatch; status option-only; separate non-atomic role/user/meta/option writes), `dzn-post-intro` (2; inspect/recover service caps; missing-job hook can update funding target/preparation payment_received outside settlement tx; completed-with-failed/retryable job no projection retry; worker claims job before PostIntroSystemActor fail-closed, durable academic writes/preparation activated/conditional Teacher payment notice before projection, nonthrowing failed/retryable job result; attempts enrolment.activated publication after both completed and retryable/additional_funding_pending branches, helper skip/catch failure, not completion/funding/outbox/delivery proof; return shapes {state,status} vs {state,job,status}) Attempt-92 boundaries: shared WP-CLI bootstrap caveat (schema upgrade and GodModeAuthority::bootstrap conditional option/capability/authorization writes before five roots register; handler read-only/dry-run labels exclude startup writes); restore uses positional key/version or --key/--version with omitted version default; notification live library rechecks login/current-user capability/positive actor separately from CLI upfront gate, CLI reason correlation is part of content key, existing draft activates as-is (no re-registration), only missing/non-draft non-active-return version registers fresh :republish:; Meet worker repair-preview discovery-enabled digest is not interchangeable with ordinary worker apply discovery-disabled digest and worker dry-run prints only short plan_id; PostIntro inspect appends latest five webhook refusals/recovery actions/optional schedule diagnostic and runJob can mark failed/exceptional before throwing post_intro_attempt_limit_reached.| [02c-WPCLI-EVIDENCE.md](02c-WPCLI-EVIDENCE.md) | Source mapping complete; 8 local source tests passed, related service-level runtime suites not run; live WP-CLI dispatch/bootstrap/args/effective privileges/DB/provider/worker/audit/concurrency/access-removal/delivery/production parity pending |
| Admin commands / record actions | `admin_post_dzn_record_action` plus quick actions/enrolment actions/Settings/Support View/student reset/guarded workflows | Annex §2; controllers | PARTIAL |
| Corrective workflow commands | Guarded report/execute scripts dispatched by `workflow_dispatch` workflows listed in `AGENTS.md` §2 | `deployment/qa/*.sh`, `.github/workflows/*` | VERIFIED_REPO (inventory of each command/contract in §4) |
| Background workers | Worker hook constants extracted annex §4 (notifications, direct-term activation, calendar/Meet projection, recording reconciliation, renewal/reminders, attendance, finance outbox, etc.) | Annex §4; host worker units pending | PARTIAL |

## 4. Deployment, operations and corrective surfaces (repository-verified)

- **30 workflows** under `.github/workflows/`, including: `pr-runtime-gate.yml`,
  `deploy-production.yml`, `scheduled-regression.yml`, `rca-guard.yml`, `rca-auto-merge.yml`,
  `rca-auto-deploy.yml`, read-only diagnostics (`diagnose-intro-preflight`,
  `diagnose-post-intro-enrolment`, `diagnose-production-google-oauth`,
  `diagnose-production-release`, `diagnose-production-static-serving`), guarded corrective
  workflows (purge test data, delete test student, duplicate students, retire imported enrolment,
  remove stray canonical lessons, remove introductory enrolment, ENR11 repair, reverse intro
  no-show, record intro continuation override, calendar projection/recovery), host tooling install,
  provider/provisioning and publishing workflows (Meta templates, Stripe live-mode, legal pages,
  replacement actor, projection worker, articles), and maintenance deactivation.
- **Enumerated corrective tooling per `AGENTS.md` §2:** purge test data, targeted test-account
  deletion, duplicate-student reconciliation, imported-enrolment retirement, stray canonical-lesson
  removal, introductory-enrolment removal, administrator student-account reset, ENR11 wrong-Course
  repair, mistaken no-show reversal, continuation-slot override, intro pre-flight diagnostic,
  post-intro enrolment read-only diagnosis, backup/rollback point + restore, Meta template creation,
  article publishing.
- **Required CI checks** (ruleset `Protect main`): `PHP source contracts`, `Stripe runtime E2E`,
  `Post-intro runtime lifecycle`, `OAuth scope MariaDB regression`, `Booking stress runtime and
  fairness`, `RCA trusted guard`. Strict up-to-date head; review threads resolved.
- **Authorisation note:** workflow existence in this inventory does **not** make a workflow a
  session-authorised corrective command. Sessions may dispatch only the corrective commands
  enumerated in `AGENTS.md` §2 with their exact contract. Other production recovery workflows (for
  example `recover-production-calendar-job`, whose inputs do not implement the enumerated
  report/export/fingerprint/token contract) require an authorised operator/incident path or a
  separate approved governance change before session dispatch.

## 5. Production host and runtime baseline (verified 2026-12-17 where stated)

Detailed evidence and limitations: `PROGRAMME-STATUS.md` §3 and §3b (read-only diagnostic runs
49982477241 success, 49982486461 success, 49982481802 failed due ORP-OPS-001). No secrets/PII.

| Field | Status | Evidence / remaining limitation |
|---|---|---|
| WordPress core / PHP / schema | **VERIFIED (CLI only for PHP):** WP `7.2`, **production-host WP-CLI PHP `8.1.34`**, schema `66`, `completed_052=true`; web-serving PHP/FPM version NOT measured | Release diagnostic run 49982477241 executes via WP-CLI; its PHP_VERSION is the CLI process, not proven web runtime. Host WP-CLI differs from local/CI PHP 8.3.35 → ORP-INFRA-001. MariaDB server version not reported. |
| Plugin deployed build / active state | **VERIFIED** build `main-d06aa46dff2a`, plugin version `0.1.0`, plugin active, maintenance inactive, stylesheet present | Release diagnostic run 49982477241; full active-plugin list not output. |
| Hosting plan / PHP workers / limits / cron mode / disk | **PARTIAL / UNVERIFIED** | WP-Cron enabled, LiteSpeed/Cloudflare visible; worker count/limits, PHP extensions/FPM config, disk quota, host logs still require operator/host report. |
| SSL / DNS / public HTTP | **VERIFIED (basic)** | HTTPS 200 (Cloudflare/LiteSpeed) and Let's Encrypt cert valid 2026-11-26→2027-02-24; A records Cloudflare `172.67.162.68`/`104.21.73.116`; renewal automation/full DNS unverified. |
| Static serving / `.htaccess` / vhost paths | **PARTIAL** | Path/theme metadata partial via run 49982481802 (real non-symlink paths, theme asset SHA-256); diagnostic tool failed at `.htaccess` awk regex (ORP-OPS-001), so rules/vhost/HTTP assets unverified. |
| Scheduled jobs / workers (live) | **VERIFIED for 5 WP-Cron hooks** | Release diagnostic: Meet classroom worker scheduled `dzn_five_minutes` (next 2026-12-17 05:18:49 UTC), post-intro activation, lesson reschedule, lesson completion automation, calendar projection dispatch scheduled; projection worker ready; host cron/Pi/gateway services still unverified. |
| Backup points / restore / offsite | **UNVERIFIED_HOST** | Tooling documented in backup runbook; latest host backup point, cron run, rclone offsite and restore rehearsal not verified (ORP-RISK-004; Phase 9). |
| External integration connectivity (presence/state) | **PARTIAL** | Google OAuth configured and provider reachable; Meet organizer OAuth connected/active/valid; Stripe live account active/enabled with secret/webhook present and test disabled. Operator observation 2026-12-17: email Inbox (not Spam), WhatsApp received, SMS.ir received using default academy contacts (values not recorded). Storage/Meta template approval/other live checks remain unverified; ongoing monitoring Phase 7/8. |
| Feature flags/runtime settings | **PARTIAL** | Meet classroom flags/cron and Stripe mode observed; tune pilot/full option list not yet enumerated. |
| Known incidents/unresolved defects | **PARTIAL** | Prior register seeds + live diagnostic signals: failed activation jobs/notifications (ORP-ENR-001); historical GitHub incidents/open PRs #1100/#1129. |
| Operational data signals (sanitised counts) | **OBSERVED** | Activation jobs grouped by state: completed 5 / failed 3 (`meet_calendar_conference_mismatch`); bounded recent-job sample identifies `checkpoint=paid` for failed ids 6 and 7 only (third failed job's checkpoint not shown); calendar jobs completed 14 / failed 1; notifications sent 39/cancelled 65/failed 13; preparation activated 7/checkout_pending 4/exception 3/expired 1/prepared 6; canonical lessons authorised 64/completed 14; attendance conflicts 0; payability pending 0; settlements 8; instalment policy active v5. Aggregates/samples are not linked per job; investigate under ORP-ENR-001/Phase 3/8; counts do not prove health. |

## 6. Legacy and duplicated functionality candidates

Detailed source/usage evidence is in [`03a-OWNERSHIP-AND-LEGACY-EVIDENCE.md`](03a-OWNERSHIP-AND-LEGACY-EVIDENCE.md).
Per mandate, legacy/duplicated code is investigated with usage evidence and not deleted
automatically. Initial candidates from repository documentation and prior register:

- Two intentionally retained legacy creation paths (`create_standard_class` `legacy_phase1` branch
  and `ScreenController::create_term`) used by imported-enrolment/historical import flows — verify
  actual reachability and ownership in Phase 1.
- Prior register `STATE-01` records four competing term-progress calculations; to be revalidated
  and consolidated through an authoritative owner.
- Prior register `DEBT-01`/`DEBT-02` record component provenance/obsolete code concerns.
- Public/portal scheduling projections that may duplicate canonical reads (prior register phase
  notes); prove via call/instrumentation evidence.

## 7. Phase 1 completion checklist

- [ ] Enumerate every REST route, AJAX/admin-post handler, webhook, shortcode, cron event, WP-CLI
      command, worker and admin command with the required fields.
- [ ] Populate every host/provider baseline field with dated, sanitised evidence.
- [ ] Draw verified dependency map and assign authoritative owner for each major operation.
- [ ] Document legacy/duplicate usage evidence for each candidate.
- [ ] Independent reviewer verifies completeness, including components not easy to test.
