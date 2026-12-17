# DZN-ORP-001 — Platform Inventory

**Phase:** 1 — Complete architecture and system inventory (not started; this is the Phase 0
starting inventory)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17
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

| Category | Known examples at baseline | Source to enumerate | Status |
|---|---|---|---|
| REST endpoints | `delnavazan-platform/v1/configuration/*`; plugin REST controllers across Public/Portals/Integrations | `register_rest_route` call sites | PARTIAL — exhaustive list pending |
| AJAX / admin-post actions | Admin dashboard actions (Enrolments, quick actions, Configuration Centre, Support View forms), portal forms | `wp_ajax_*`, `admin_post_*`, form handlers | PARTIAL |
| Webhooks | Stripe webhook, Meta WhatsApp group lifecycle webhook, recording/playback callbacks (if any) | Integration controllers and signature checks | PARTIAL |
| Shortcodes / blocks | Theme/plugin rendered surfaces | `add_shortcode`, block registration | PARTIAL |
| Scheduled tasks / cron | WordPress cron events, plugin workers (reminders, retention, settlement, notifications, diagnostics) | `wp_schedule_event`, scheduler classes, host crontab | PARTIAL / UNVERIFIED_HOST |
| WP-CLI commands | `wp dzn-config ...`, `wp dzn-direct-term provision_actor`; other `dzn-*` registrations | `WP_CLI::add_command` call sites | PARTIAL |
| Admin commands / record actions | Academy quick actions, enrolment actions, Inspect, Support View, student reset | Admin controllers/record actions | PARTIAL |
| Corrective workflow commands | Guarded report/execute scripts dispatched by `workflow_dispatch` workflows listed in `AGENTS.md` §2 | `deployment/qa/*.sh`, `.github/workflows/*` | VERIFIED_REPO (inventory of each command/contract in §4) |
| Background workers | Notification outbox dispatch, direct-term activation worker, calendar projection, recording archive, referral alerts, etc. | Worker classes and host worker units | PARTIAL |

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

## 5. Production host and runtime baseline (to complete in Phase 0/1)

| Field | Status | Required evidence |
|---|---|---|
| WordPress core version, PHP version, MariaDB/MySQL version | UNVERIFIED_HOST | Read-only report from approved diagnostic or operator |
| Active plugins and versions, theme version | UNVERIFIED_HOST | Read-only inventory without secrets |
| Plugin deployed build ID / schema version / migration state | UNVERIFIED_HOST (repo says schema 66, migration head 103) | Read-only option/migration status per `diagnose-production-release.yml` |
| Hosting plan, PHP worker count/limits, cron mode, disk quota | UNVERIFIED_HOST | Operator/host report |
| SSL certificate expiry, DNS configuration | UNVERIFIED_HOST | Read-only check |
| Scheduled jobs / worker units (cron, Pi, gateway) | UNVERIFIED_HOST | Service/cron status listing and heartbeat evidence |
| Backup points newest/older, restore rehearsal, offsite state | UNVERIFIED_HOST | `~/bin` tooling status, backup manifest listing, scheduler status; operator restore test in isolated env |
| External integration connectivity (Stripe/Google/Meta/SMS/email/storage) | UNVERIFIED_PROVIDER | Provider-safe read-only diagnostic or operator confirmation; never print secrets |
| Feature flags/runtime settings (e.g., `DZN_TUNER_PILOT_ENABLED`) | UNVERIFIED_HOST | Sanitised option listing for flags relevant to operations |
| Known incidents/unresolved defects | PARTIAL | Prior reliability register + GitHub issues/PRs + administrator input |

## 6. Legacy and duplicated functionality candidates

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
