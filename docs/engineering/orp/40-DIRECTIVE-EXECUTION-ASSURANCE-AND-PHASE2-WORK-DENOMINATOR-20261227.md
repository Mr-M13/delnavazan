# DZN-ORP-001 — 2026-12-27 Directive Execution, Policy Mapping, Restore/Recovery Assurance and Phase 2 Work Denominator

**Date:** 2026-12-27
**Status:** Execution record for the Academy Administrator's 2026-12-27 Recovery Assurance and
Administrator Decisions directive. Freeze remains **ACTIVE**; all **56 findings remain
OPEN/unwaived** (26 confirmed / 30 potential; 17 P1 / 33 P2 / 6 P3), plus **3 non-finding
advisories** in `08-AUDIT-FINDINGS.md` §3.1. No finding is closed, downgraded or waived. No
production database edit, interactive production shell, secret read, production restore, purchase
or expenditure was performed by the execution session. Production serves
**`main-c5b99bd6bfa0`** (`c5b99bd6bfa0273a8c9f18b9e5d8146ee1a8f32c`), schema `66`, maintenance inactive,
from canonical deploy run `52054815703`; read-only production diagnostic run `52055260794`
(`production-release-diagnostic-c5b99bd6bfa0273a8c9f18b9e5d8146ee1a8f32c`) supplies current aggregate evidence.

**Companion records:** [`39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md`](39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md),
[`37-PHASE2-AUDIT-COVERAGE-REGISTER-20261226.md`](37-PHASE2-AUDIT-COVERAGE-REGISTER-20261226.md),
[`08-AUDIT-FINDINGS.md`](08-AUDIT-FINDINGS.md), [`10-REMEDIATION-REGISTER.md`](10-REMEDIATION-REGISTER.md),
[`09-TEST-TRACEABILITY-MATRIX.md`](09-TEST-TRACEABILITY-MATRIX.md),
[`04-BUSINESS-RULES.md`](04-BUSINESS-RULES.md), [`PROGRAMME-STATUS.md`](PROGRAMME-STATUS.md),
[`docs/BACKUP-ROLLBACK-RUNBOOK.md`](../../BACKUP-ROLLBACK-RUNBOOK.md).

## 1. Directive execution summary

| Directive section | Outcome this pass | Evidence |
|---|---|---|
| §1 Restore compatibility (priority corrective authorisation) | **Implemented and verified at code/CI level.** `restore-point.sh` now keeps WP-CLI as primary and adds direct `mariadb-dump`/`mysqldump` export and `mariadb`/`mysql` import fallbacks (credentials only in `MYSQL_PWD`, manifest/SHA/gzip/tar/schema/maintenance/smoke ordering preserved, fail-closed with no partial files). Offline contract tests and a real-MariaDB 11.4 runtime scenario with a simulated `proc_open`-disabled WP-CLI wrapper pass in required CI. No production restore was executed. | PR #1399 merged `3bbd2b8e3e6703d92993d8bb057b12a80d848b98` (reviewed head `fb24ba972f7bea48ec8f15a5a7001be9e60c197e`); CI exact-head 27/27 SUCCESS including `Run disposable restore-point fallback runtime`; temporary DeepSeek independent-session review APPROVED exact (not GPT-6.2 approval) |
| §2 Isolated restoration rehearsal (Option B ≤US$25) | **Approved scope recorded; no provider, resource or expenditure committed.** Added drill-only `--config-override` to `restore-point.sh` so restored trees can use isolated credentials/fresh salts instead of production `wp-config.php`; confirmation package and rehearsal procedure in §3. Actual isolated restoration is **not executed**; recovery readiness remains **UNVERIFIED**. | PR #1400 merged `b813c15e86709e31a80ecd4c6f383ac310d84440` (reviewed head `e22f593f11992d95a0e57ab86af1ea7d01dd2a54`); exact-head CI 27/27 SUCCESS; temporary DeepSeek review APPROVED exact (not GPT-6.2 approval) |
| §3 ORP-FIN-006 / ORP-REM-039 | **Reproduced before correction and implemented.** Partial activation was reproduced first (CI failure at `FIN-006 Z1`: Enrolment `current` with zero Terms/Lessons/Assignments after cancellation). Cancellation now reconciles a provably partial Enrolment through canonical lifecycle/capacity authorities inside the cancellation transaction, preserves the Finance exception, and never silently closes ambiguous academic/capacity state; two-connection lock-release/interruption/ambiguity runtime scenarios and lock-order contract pass. Finding remains OPEN/unwaived pending verification/cross-model review. | PR #1401 merged `c87195f7c7da359865ceb128df7cfb902e732953` (reviewed head `844308756b19b9daedb9c87e580cd36bda83c47e`; reproduction commit `73d10741`); exact-head CI green; temporary DeepSeek review cycles 1 CHANGES_REQUIRED (P2 lock order) → cycle 2 APPROVED exact (not GPT-6.2 approval) |
| §4 Administrator policy direction Q-3/Q-4/Q-5/Q-6 | **Mapped against record `39` §8.2 exact options and recorded in §2 below.** Residual ambiguities (retention periods/minor age/storage region/AI scope; Q-5 SLAs/cadence/recipient authorisation) are escalated rather than inferred. Recording containment and rule-engine cutover-off remain active. | §2 below; `39` §8.2 updated |
| §5 Infrastructure reliability | **Bounded connection handling implemented.** All 23 production SSH workflows now pin `ConnectTimeout 20`, `ServerAliveInterval 15`, `ServerAliveCountMax 3` (without changing host-key/authentication/WAF/firewall/rollback controls); read-only release diagnostic retries at most once only on recognised pre-connect transport failures, emits no partial payload on failure, and never retries auth/host-key/remote failures. No blind deploy retry added. 403/SSH host-edge log evidence remains operator O-5; success-rate window tracking in §6. | PR #1402 merged `c5b99bd6bfa0273a8c9f18b9e5d8146ee1a8f32c` (reviewed head `5c4d21d2232a6b26cabce99151017cbc80f94abe`); exact-head CI green; temporary DeepSeek review APPROVED exact (advisories non-blocking; not GPT-6.2 approval) |
| §6 Operator actions | Session executed only authorised existing workflows (canonical deploy, read-only diagnostic, host-tooling install); all other prioritised actions are in the consolidated checklist §7 / `39` §2. No production shell/DB/secret/restore; no historical replay; no fabricated snapshots; Teacher role incident not attributed without evidence; valid multi-role configurations preserved. | §7; `39` §2 |
| §7 Independent verification | Provider runtime fixture failure recorded as corrected at isolated runtime/CI level (272 assertions in required CI); actual provider operational verification remains separate/pending O-8. Temporary DeepSeek reviews tracked by exact head; consolidated GPT-6.2 review remains queued until primary access returns. Green CI/deploy is not claimed as operational correctness. | §5; PR #1393 record |
| §8 Phase 2 progression | Clear remaining-work denominator and identification-vs-verification distinction recorded in §8; eligible work continued; formal Phase 2 gate remains **not submitted / not ready**; freeze ACTIVE; all findings OPEN/unwaived. | §8; `37` updated |

### 1.1 Production deployment and verification

- **Pre-deploy attempts (no remote mutation):** the first dispatch of canonical `Deploy production`
  for exact current `main` `c5b99bd6bfa0273a8c9f18b9e5d8146ee1a8f32c` (run `52053651544`) failed
  at the pre-deployment validated-commit gate because the post-merge `main` PR runtime gate run
  `52053639533` had not completed yet; the deploy job did not run and no production mutation
  occurred. After the post-merge gate succeeded, the first deploy attempt run `52054650060`
  failed at the first `scp` upload with a bounded 20-second SSH connect timeout (`ssh: connect to
  host cp119.hosting-cloud.net port 22: Connection timed out`); it failed before any remote
  command or mutation. A single explicit canonical re-dispatch (not a blind loop) run
  `52054815703` succeeded.
- **Final deploy record:** run `52054815703` SUCCESS for exact `main`
  `c5b99bd6bfa0273a8c9f18b9e5d8146ee1a8f32c`: before `main-52bedf21005e`, after
  **`main-c5b99bd6bfa0`**, schema **66** unchanged, migrations identical,
  `db_compatibility=unchanged`, primary smoke `RESULT: PASS`, maintenance `not_required`/inactive;
  deployment artifact `production-deployment-c5b99bd6bfa0273a8c9f18b9e5d8146ee1a8f32c` (ID
  `17953348436`), release artifact `production-release-c5b99bd6bfa0273a8c9f18b9e5d8146ee1a8f32c`
  (ID `17954186001`, SHA-256 `096a3e1cbdcd13c872cab0c556f6ec2cd09a9f88b2681d9a6ec13c40518b2ca3`);
  backup path
  `/home/delnavaz/backups/delnavazan-production-cutover/20261227T041057Z-2115941-c5b99bd6bfa0273a8c9f18b9e5d8146ee1a8f32c`;
  deployment record `status=deployed`, `target=https://delnavazan.com`.
- **Post-deploy read-only diagnostic run `52055260794` SUCCESS** (artifact
  `production-release-diagnostic-c5b99bd6bfa0273a8c9f18b9e5d8146ee1a8f32c`, ID `17954480625`):
  build `main-c5b99bd6bfa0`, schema `66` valid, maintenance inactive, WP 7.2, PHP CLI 8.1.34.
  Migration readiness: 103 markers incl. 093/099/101/103 true, lock absent, projection mismatch
  0, role backfill expected 10/missing 0, all reads ok. Finance: no refund/chargeback evidence,
  commercial exceptions, reconciliation-pending or legacy unmarked chargebacks; cursor
  present/valid; **7 open `finance_exceptions` (`snapshot_missing_for_lesson`)** (operator O-2).
  Attendance actors: provider-evidence configured `true`, settlement configured `false`, pending
  `0` (operator O-1). Historical exceptions unchanged: 3 failed activation jobs
  (`meet_calendar_conference_mismatch`, newest 2026-12-11), 1 failed reschedule calendar job
  id 28/proposal 32/lesson 114 (newest 2026-12-12), 13 failed reschedule notifications,
  attendance cases adjudicated 2 / ready_for_review 1 / settled 4, reschedule proposals accepted
  17 / cancelled 1 / pending 1. Notification containment: rule-engine cutover off/absent
  (0 definitions/versions/enabled events, 12 processed events, zero
  pending/overdue/retry/suppressed deliveries, empty canonical queue/outbox/attempt/delivery/
  suppression), worker heartbeats healthy, provider readiness `partial_isolated_bootstrap`.
  Recording containment active: `policy=consent_first`, `provider_control_verified=false`,
  upcoming 65 total / 0 configured / 65 disabled; active classrooms configured 25 / disabled 69 /
  other 16 / reconciliation_failed 0; recent events 12 blocked
  `meet_calendar_conference_mismatch`. Teacher role integrity: 11 active principals / 11 present
  / 0 missing (teacher-only 1, teacher+subscriber 9, teacher+other 1; 30-day audit reset 1,
  access_unlinked 1, claim_finalized 7, archived 2; native WP role audit unavailable). Rollback
  compatibility: `intro_obligation_mapping_count=0`, `pre_1390_code_compatible=true`, read ok.
  Cron: `read_status=ok`, 49 valid events, 0 malformed, 42 other hooks, 1 custom recurrence;
  runtime probe crontab 3 non-comment lines, 0 WP-CLI/0 wp-cron, web handler `lsphp`, PHP CLI
  8.1.34.
- **Host-tooling install run `52055322995` SUCCESS** (artifact
  `production-host-tooling-c5b99bd6bfa0273a8c9f18b9e5d8146ee1a8f32c`, ID `17954690106`):
  installed `dzn-backup-point.sh` (18,145 bytes) and `dzn-restore-point.sh` (29,179 bytes)
  matching the reviewed checkout, took rollback point `20261227T041441Z` for build
  `main-c5b99bd6bfa0` schema 66 with **`DB_EXPORT=direct-fallback`** (the direct-dump fallback was used/works because the host WP-CLI `db export` is unavailable; WP-CLI/`proc_open` confirmation remains O-5),
  `OFFSITE=skipped` (encrypted rclone remote remains an owner action). Revised restore-point
  fallback and drill-only config override are therefore installed on the host; isolated restore
  rehearsal remains unexecuted.

## 2. Administrator policy direction mapping (against record `39` §8.2 exact options)

All four directions map to the Option A (recommended) alternatives in record `39` §8.2. The
mapping below records what the Administrator stated, what is therefore decided, and any residual
ambiguity that is **not** inferred and remains escalated.

| Question | Record `39` exact options | Administrator direction | Mapping / decided outcome | Residual ambiguity escalated (not inferred) |
|---|---|---|---|---|
| **Q-3** Recording consent, retention, guardian/minor consent, AI processing and international storage | Option A (keep containment; affirmative per-category retention/guardian/AI/storage policy then enable consent-first); Option B (enable adults now under current controls; minors disabled; interim copy); Option C (disable/retire recording claims) | "Maintain affirmative, purpose-specific recording consent, enforceable withdrawal, current guardian authority and separate consent for optional AI/research processing. Retention periods, international storage and legal publication remain subject to applicable legal/privacy review. Maintain recording containment until provider controls are verified." | **Option A principles adopted.** Recording/transcription remains **disabled/contained** until provider controls are verified and legal/privacy review completes. Affirmative purpose-specific consent, enforceable withdrawal, current guardian authority and separate optional AI/research consent are required; optional AI/research cannot be bundled into core recording consent. | Exact legal retention periods (existing 10 vs 25-year conflict in `ORP-GOV-004`), minor age threshold/guardian verification mechanics, precise optional AI/research processing scope, approved storage region/provider and data-processing terms, and publication/legal approval of privacy/cookie/recording pages remain subject to applicable legal/privacy review; no periods/region/age are inferred here. |
| **Q-4** Which no-match referrals auto-retire to waiting list vs manual | Option A (keep current split: only `terminal_offer_window_closed` auto-retires; others manual); Option B (also auto-retire `no_viable_teacher`/`candidates_exhausted`); Option C (all manual) | "Approve retention of the current automatic retirement versus manual no-match referral split, subject to documented eligibility, auditability and protection against silent loss of student requests." | **Option A adopted** — retain current split: only `terminal_offer_window_closed` auto-retires to waiting list (idempotent ledger, no-match notice, reactivation with fresh requested time); `no_viable_teacher`, `candidates_exhausted`, `teacher_became_unavailable`, `requested_time_inside_lead_time` and `legacy_delivery_requires_review` stay manual. Eligibility/auditability/protection documented from existing code and waiting-list/booking contracts (`AGENTS.md` §2 waiting-list, `booking_request_waiting_entries` ledger, `booking.no_match.student` notice and reactivation path); no silent loss: manual exceptions remain visible in coordination intake. | No additional reason code is approved for auto-retirement. Any future addition requires explicit Administrator decision and evidence update. |
| **Q-5** Inbox placement and provider escalation expectations | Option A (tiered: provider webhooks/delivery state primary; critical notifications escalate on terminal failure/bounded retry exhaustion/unknown hand-off beyond window; non-critical daily aggregate; periodic controlled inbox placement test; no mass resends); Option B (manual inbox check before releases/critical sends); Option C (continuous mailbox probing) | "Approve tiered notification assurance using provider hand-off evidence, provider delivery webhooks where supported, bounded retries, visible unresolved failures and periodic controlled inbox-placement testing. Do not represent provider acceptance as confirmed delivery or inbox placement." | **Option A adopted** — tiered assurance using provider hand-off evidence, provider delivery-state webhooks where supported (separate from hand-off), bounded retries, visible unresolved failures, and periodic controlled inbox-placement testing with approved academy test destinations. Provider acceptance/hand-off is **never** represented as confirmed delivery or inbox placement. Rule-engine cutover remains **off** until verification criteria are met. | Exact failure thresholds/SLA windows, escalation owner(s), periodic inbox-test cadence, and the explicit allowlist of academy-owned test recipient(s) for O-8 are not specified in the direction; they must be confirmed/authorised before O-8 or cutover. Controlled failure/retry proof still requires a separately approved canonical-pipeline/provider-double path; test-panel direct retry is not a substitute. |
| **Q-6** Freeze exceptions/change classes mapped to RCA-1/2/3 | Option A (RCA-1 Configuration Centre allowed audited; RCA-2 corrective-only presentation via trusted fast-track; RCA-3 frozen for features with logged scoped Administrator exception for security/availability/data-integrity/financial/urgent corrective work); Option B (freeze everything incl. RCA-1/2 except emergency); Option C (RCA-1/2 freely, exceptions only RCA-3) | "Approve the proposed RCA-1/2/3 classification: RCA-1 permitted through existing authorised Configuration Centre mechanisms; RCA-2 limited to corrective work; RCA-3 requires explicit exception recording and applicable approval. Preserve all existing deployment, review and production safeguards." | **Option A mapping adopted.** RCA-1 operational config changes allowed only via existing authorised Configuration Centre (audited draft→preview→publish lifecycle/version history, no code deploy). RCA-2 limited to corrective presentation work within the existing narrow safe CSS/raster allowlist and trusted checks. RCA-3 requires explicit scoped Administrator exception recorded in the ORP record/PR alongside risk, tests, exact-head CI and review; feature development stays frozen. Existing deployment, review, production-environment, ruleset and rollback safeguards remain unchanged. | None beyond preserving existing safeguards; each RCA-3 exception must still be individually approved and recorded (the general mapping does not approve any specific RCA-3 change). |

Recording and notification containment remain active; no policy direction above enables production
recording or notification rule-engine cutover by itself.

## 3. Restore compatibility and isolated restoration rehearsal (Administrator Option B)

### 3.1 Restore compatibility remediation (PR #1399 and PR #1400)

- **PR #1399 — direct export/import fallback:** `deployment/qa/restore-point.sh` keeps WP-CLI
  `db export`/`db import -` primary; when the hardened production PHP CLI cannot run them
  (`proc_open` unavailable), it falls back to `mariadb-dump`/`mysqldump` and `mariadb`/`mysql`
  with WordPress DB settings and the password only in `MYSQL_PWD` (never argv/logs), prints
  `DB_EXPORT=direct-fallback`/`DB_IMPORT=direct-fallback`, removes partial export files on
  failure, and fails closed before application files move. Existing manifest/SHA-256/gzip/tar/
  schema pairing/maintenance/smoke ordering is unchanged. Offline contract tests prove exact dump
  bytes, safe argv/`MYSQL_PWD`, metadata/sidecar/manifest binding and both-import-path failure.
  The new real-MariaDB 11.4 runtime suite (`platform/runtime/bin/run-restore-point-fallback-runtime.sh`,
  port 18108 in `Post-intro runtime lifecycle`) drives the actual sourced restore-point functions
  through real `mariadb-dump`/`mariadb` clients with a simulated `proc_open`-disabled WP-CLI and
  proves pre-restore safety copy, drift, direct import, utf8mb4 row/schema restoration and no
  password leak; CI log observed `Restore-point database fallback runtime: PASS`. No production
  restore was executed.
- **PR #1400 — drill-only isolated config override:** `restore-point.sh --config-override
  <absolute-php-file>` requires `--allow-alt-root`, refuses the canonical production root,
  refuses relative/symlink/missing/unreadable/invalid-PHP overrides and overrides whose real path
  resolves inside the canonical production tree, re-validates and stages the override as
  `wp-config.php` mode `0600` (removing the archived production config first) before the restored
  tree moves into place. Production restore still uses the point's archived `wp-config.php`.
  Runbook §6 documents the required isolated environment (`WP_ENVIRONMENT_TYPE=production` only
  inside the disposable target, `DZN_BACKUP_ROOT`, non-production `DZN_BACKUP_WP_ROOT` ending in
  `/public_html` because the archive top-level directory and manifest `wordpress_root` are
  `public_html`, loopback `DZN_RESTORE_SMOKE_URL=http://127.0.0.1:<isolated-port>`, isolated DB
  credentials/fresh salts, same-user loopback web server for the `0600` override config, and the
  canonical-looking `~/domains/delnavazan.com/public_html` trap). Corrected executable procedure is
  in record `45` §4.5.
- **Operational prerequisite status:** the code is deployed (`main-c5b99bd6bfa0`, run
  `52054815703`) and the revised host tooling is installed (run `52055322995`, artifact ID
  `17954690106`; `dzn-backup-point.sh` 18,145 bytes / `dzn-restore-point.sh` 29,179 bytes; first
  point `20261227T041441Z` used `DB_EXPORT=direct-fallback`), per §1.1. The host still needs
  operator O-5 confirmation that `mariadb-dump`/`mysqldump`/`mariadb`/`mysql` exist and
  `proc_open` state is known; actual isolated restore remains unexecuted.

### 3.2 Isolated rehearsal confirmation package (Option B approved, ≤US$25; nothing committed)

**Status:** Administrator approved Option B (disposable isolated VM) with maximum proposed
expenditure **US$25**. No provider account, VM, network, disk, credential or expenditure has been
committed, and no restore has been executed. **Recovery readiness remains UNVERIFIED until the
actual isolated restoration succeeds and is recorded.**

**Provider/cost/isolation confirmation required before provisioning** (operator + Administrator
sign-off recorded in the ORP record; the session does not purchase):

| Confirmation field | Required acceptance value / check |
|---|---|
| Provider / region | Confirm actual provider and region now (shortlist: Hetzner Cloud / DigitalOcean / Vultr / Linode small Linux VM, or an owner-approved equivalent); record provider console/account owner and billing identity |
| Cost ceiling | Record actual hourly/one-off quote, currency, estimated max hours (rehearsal ≤8h), disk/egress/IP charges and a hard personal spend cap **≤ US$25**; confirm no auto-renewing/long-lived paid resources |
| Resources | 1 disposable Linux VM, **≥2 vCPU / 4 GB RAM / 40 GB SSD**, operator-only ingress (SSH key-only, no public HTTP or restrict to operator IP), destroyed after rehearsal; production-parity tooling: PHP CLI matching production 8.1.x (or record exact production parity), WP-CLI, MariaDB 11.4 server, `mariadb-dump`, `mariadb`/`mysql`, `gzip`, `tar`, `curl`, `php`, `sha256sum`, `bash` |
| Isolation controls | Default-deny egress firewall to **production database host/IP, all payment providers, notification destinations, Google/Meet/LiveKit/provider endpoints and other live services**; confirm DNS/IP route blocks and no AWS/GCP metadata access; provider doubles/disabled outbound only; allow package install only before the restore point is staged, then block egress before importing production material; record verification (`curl`/firewall/network checks) and no production call in logs |
| Credential removal/replacement | Use `--config-override` with **fresh isolated DB credentials, fresh salts, isolated `WP_HOME`/`WP_SITEURL` and loopback `DZN_RESTORE_SMOKE_URL`**; never place production `wp-config.php` credentials in the restored tree; existing encrypted provider settings must fail closed under fresh salts; record that production credentials were replaced where technically possible and any residual production secret is isolated and destroyed with the VM |
| Access / data handling | Restricted operator access only, no shared snapshots/console logs containing secrets, sanitized evidence only (no raw dumps/passwords/PII), encrypted point transfer, point directory mode 0700/files 0600 |
| Destruction | After evidence capture: power off, delete VM/disk/snapshots/IPs/temporary keys and point copy; verify provider console shows no remaining billable resource; record teardown date, operator and confirmation; remove local temporary copies |
| Procedure | Transfer one verified rollback point, validate manifest/sidecars/SHA/gzip/tar, run `restore-point.sh --dry-run --allow-alt-root --confirm RESTORE` then `--allow-alt-root --config-override <isolated-config> --confirm RESTORE` inside the isolated target only; verify `VERIFY=ok`/`RESTORE=ok`, schema markers, WordPress/portal/admin read paths, representative synthetic workflows, provider isolation, then record RTO (start restore → verified smoke) and RPO (point age/timestamp vs simulated incident) from actual timestamps |
| Claim gate | Do not state recovery readiness or RTO/RPO achieved until the actual isolated restore has completed and sanitized results are recorded; a PHP 8.3-only or stub rehearsal is not production-parity recovery evidence |

## 4. ORP-FIN-006 / ORP-REM-039 corrective remediation (PR #1401)

- **Reproduction first:** commit `73d10741` added the runtime interruption/lock-release scenarios
  with test-only observability hooks before the fix; required CI run `52048504594` failed at
  `FIN-006 Z1: cancellation after interrupted activation must close the provably partial Enrolment
  without Terms/Lessons: {"state":"current","terms":0,"lessons":0,"assignments":0,"close_events":0,"close_commands":0}`.
- **Correction (commit `ed76df03` + lock-order fix `84430875`):**
  `PostIntroPartialActivationReconciler` locks the Student–Course identity root before the
  Enrolment/artifacts in canonical global lock order; `IntroLessonLifecycleService` cancellation
  locks the linked Enrolment identity root after the Student scheduling root and before the
  Teacher scheduling root. Inside the caller-owned cancellation transaction, for a `current`
  canonical Enrolment matching the preparation Student/Course with **zero Terms, Lessons and
  Teacher Assignments** and a committed purchase/entitlement, it releases an active unbound
  capacity claim (`CommercialCapacityService::releaseClaimWithinTransaction`, reason
  `commitment_cancelled`) and closes the Enrolment (`CanonicalEnrolmentLifecycleService::closeWithinTransaction`)
  under `PostIntroSystemActor::run`. The existing `booking_closed_after_payment` exception is
  preserved with sanitized partial-activation detail; ambiguous academic/capacity/commitment
  states are **not** closed and additionally record `partial_activation_reconciliation_required`
  (visible operator/Finance exception). Unreadable/corrupt state fails closed and rolls back the
  cancellation.
- **Tests:** runtime Z1 (interruption after Enrolment commit, child exit 99 skips finally/releases
  MySQL booking lock, second-process cancellation blocks on lock then reconciles, replay and
  activation retry add no duplicates/Terms), Z2 (interruption after capacity handoff: active claim
  released + Enrolment closed), Z3 (interruption after Term funding: ambiguous state left intact,
  both exceptions visible, retry adds nothing); new
  `platform/tests/orp-fin-006-partial-activation-contract.php` in `PHP source contracts` asserts
  lock ordering and authority guards. Required CI rerun on `84430875` passed `Post-intro runtime
  lifecycle` (`Post-intro runtime: PASS`), `PHP source contracts`, `Booking release runtime`,
  `Academy rebook runtime` and `Finance runtime`.
- **Status:** PR #1401 merged `c87195f7` and deployed as part of §1.1; FIN-006 is reclassified
  **CONFIRMED_DEFECT** after runtime reproduction (totals now 26 confirmed / 30 potential; status
  remains OPEN/unwaived); temporary DeepSeek review
  cycle 1 CHANGES_REQUIRED (P2 lock-order inversion) corrected, cycle 2 APPROVED exact
  `84430875` (not GPT-6.2 approval). **`ORP-FIN-006` remains OPEN/unwaived** pending formal
  verification/cross-model review; `ORP-REM-039` status updated to
  `MERGED_PENDING_DEPLOY_VERIFICATION`/`IMPLEMENTED_CHECKS_GREEN` according to the remediation
  register lifecycle (not closed). This remediation does not choose or authorise any refund,
  credit, waiver or alternative-enrolment policy for closed-booking payments (Q-1 remains A-16.1).

## 5. Independent verification and provider runtime fixture correction

- **Original provider runtime fixture failure:** recorded as **corrected at the isolated runtime/CI
  level** by PR #1393 (merged `8d89d734b2e005871d58921e4895a1bd7329801a`): the stale
  `privateExtendedProperties` assertion was fixed to the real `extendedProperties.private` shape
  and the full `phase-2a2v-isolated-runtime.php` (**272 assertions**) now executes in the required
  `PHP source contracts` CI job. This is isolated-runtime/CI evidence only, not real provider
  verification.
- **Actual provider operational verification remains separate and pending:** O-8 controlled
  test recipient/provider verification (notifications and classroom read-back/OFF convergence),
  delivery-state reconciliation, failure/retry recovery and legal/Q-3 approval are not satisfied
  by the isolated test. Notification cutover stays off; recording containment stays active.
- **Consolidated GPT-6.2 review:** primary GPT-6.2 Sol access has not returned for the queued
  consolidated cross-model review of high-risk temporary-substitution decisions/changes; it remains
  queued. All temporary reviews this directive are recorded as DeepSeek independent-session review
  (temporary substitution; `deepseek/deepseek-flash#max`) on exact heads and are **never GPT-6.2
  approval**:

| PR | Exact reviewed head | Verdict | Merge/release evidence |
|---|---|---|---|
| #1399 restore fallback | `fb24ba972f7bea48ec8f15a5a7001be9e60c197e` | APPROVED cycle 2 (cycle 1 P1 wiring/assertion/P3 corrections) | merged `3bbd2b8e3e6703d92993d8bb057b12a80d848b98`; CI 27/27 SUCCESS; runtime proof PASS |
| #1400 drill config override | `e22f593f11992d95a0e57ab86af1ea7d01dd2a54` | APPROVED cycle 2 (cycle 1 P3 guard tests/archive symlink corrections; evidence refresh after stale binding block) | merged `b813c15e86709e31a80ecd4c6f383ac310d84440`; CI 27/27 SUCCESS |
| #1401 ORP-FIN-006 | `844308756b19b9daedb9c87e580cd36bda83c47e` | APPROVED cycle 2 (cycle 1 P2 lock order corrected) | merged `c87195f7c7da359865ceb128df7cfb902e732953`; exact-head CI green; reproduction run `52048504594` failed before fix |
| #1402 SSH bounded retry | `5c4d21d2232a6b26cabce99151017cbc80f94abe` | APPROVED cycle 1 (advisories non-blocking) | merged `c5b99bd6bfa0273a8c9f18b9e5d8146ee1a8f32c`; exact-head CI green |

- **Operational correctness caution:** green CI, merge and successful deployment do not by
  themselves establish operational correctness, policy compliance, provider delivery or recovery
  readiness; the operator actions, isolated rehearsal, formal verification and cross-model review
  remain required.

## 6. Infrastructure reliability (SSH timeouts, runner 403 and success-rate tracking)

- **Bounded SSH handling (PR #1402):** all 23 production SSH workflow configs add
  `ConnectTimeout 20`, `ServerAliveInterval 15`, `ServerAliveCountMax 3`, preserving
  `StrictHostKeyChecking yes`, `BatchMode yes`, pinned identity and known-hosts. The read-only
  `production-release-diagnostic.sh` retries **at most once** only on recognised pre-connect
  transport errors (connection timeout/refused/reset/no route/unreachable/kex/DNS), never on
  authentication/host-key/remote-script errors; stdout is buffered so failed attempts emit no
  partial payload; no retry was added to deploy or mutating corrective workflows. Automatic
  rollback safeguards are unchanged and were already proven in production on 2026-12-27.
- **Observed SSH issue (carried from `39` §6):** recent diagnostic window 39 runs had 8 pre-connect
  timeouts (20.5%); deploy recent 36-run window had 5 SSH timeouts (13.9%), 30 SUCCESS and 1
  runner-smoke failure; 2026-12-27 deploy run `52028396307` and diagnostic run `52029391379`
  timed out before remote mutation and recovered via bounded canonical re-dispatch. The initial deploy dispatch this pass (run `52053651544`) failed at the pre-deploy source gate
  because the post-merge gate was not yet complete (no remote SSH attempted); the next attempt
  (`52054650060`) hit a bounded 20-second SSH connect timeout at `scp` before any remote mutation,
  and one explicit canonical re-dispatch (`52054815703`) succeeded. No unlimited/automatic retry
  loop is used.
- **Runner-specific HTTP 403 investigation:** recurring pattern remains HTTP 403 on dynamic/PHP
  routes with static assets 200, `server: cloudflare`, `x-turbo-charged-by: LiteSpeed`,
  `cf-cache-status: DYNAMIC`, `cf-ray ...-IAD`, body `Forbidden`; two incidents observed
  (2026-12-25 and 2026-12-27 deploy run `52028821608`, which triggered the successful guarded
  automatic rollback to `main-18c6e0be30a0`; clean retry `52029809986` passed). No firewall, WAF,
  Cloudflare rule, IP allowlist or security control was weakened. **Evidence still required via
  O-5:** sanitized hosting-edge/Cloudflare Security Events/rate-limit/WAF logs for the exact
  incident timestamps and GitHub-hosted runner egress ranges, hosting firewall/fail2ban/IDS logs
  for `cp119.hosting-cloud.net:22`, and confirmation whether any edge/rate rule matches those
  ranges; add to O-5 report without disclosing infrastructure secrets.
- **Success-rate observation window:** track `deploy-production.yml` and
  `diagnose-production-release.yml` outcomes (SUCCESS / SSH pre-connect timeout / smoke-edge
  failure / other) over a consistent rolling 50-run or 30-day window in every ORP update; record
  run IDs and percentages. Current recorded rolling-window baseline remains `39` §6 (diagnostic
  39-run window 31 SUCCESS / 8 pre-connect timeouts = 20.5%; deploy 36-run window 30 SUCCESS /
  5 SSH timeouts = 13.9% / 1 smoke-edge failure). 2026-12-27 day-to-date incremental observation:
  deploy runs `52028396307` (SSH timeout), `52028821608` (runner-403 smoke failure, auto-rollback
  succeeded), `52029809986` (SUCCESS), `52053651544` (pre-deploy validated-commit gate failure,
  not SSH), `52054650060` (bounded 20s SSH timeout at scp before mutation), `52054815703`
  (SUCCESS) = 6 runs: 2 SUCCESS (33.3%), 2 SSH pre-connect timeouts (33.3%), 1 smoke-edge
  failure, 1 pre-deploy gate failure; diagnostic runs `52029391379` (SSH timeout),
  `52029741886` (SUCCESS), `52030146768` (SUCCESS), `52055260794` (SUCCESS) = 4 runs: 3 SUCCESS
  (75.0%), 1 SSH timeout (25.0%). Future updates must use the same rolling window definition and
  include the PR #1402 bounded-SSH rollout date/time so before/after rates are comparable.
- **2026-12-31 consolidated SSH connectivity investigation (record `56`; `ORP-INFRA-007` / `ORP-REM-052`):**
  failures persisted and worsened after the prior baseline. Since 2026-12-24: `deploy-production.yml`
  53 runs = 36 SUCCESS (67.9%), 12 timeouts + 1 `kex_exchange_identification: Connection reset by peer`
  transport failures (13/53 = 24.5%), 2 smoke-edge failures (12-25 `51731193524`, 12-27
  `52028821608`) and 2 pre-deploy gate failures (12-27 `52053651544`, `52102273302`);
  `diagnose-production-release.yml` 64 runs = 47 SUCCESS (73.4%), 17 timeouts (26.6%);
  `install-production-host-tooling.yml` 4 runs = 3 SUCCESS + 1 non-SSH cron-marker failure
  (`52929164612`, fixed by #1447, retry `52931161289` SUCCESS). Combined 30 transport failures of
  121 runs (24.8%). Last-50 windows: deploy 50 runs 34 SUCCESS (68.0%)/11 timeouts (22.0%);
  diagnostic 50 runs 37 SUCCESS (74.0%)/13 timeouts (26.0%). Failure dates: 12-24:10, 12-25:1,
  12-26:3, 12-27:2, 12-28:5 (4 timeout +1 reset), 12-31:8. On 2026-12-31 failures at 10:59, 11:02,
  11:09, 11:11, 12:17, 12:24 UTC interleaved with successes to the same host at 11:00:59-11:01:45,
  11:05:02-11:08:43, 12:19:48-12:23:35, 12:26:44-12:27:27 UTC. Local Mac TCP/22 probes succeeded 5/5
  (~0.14-0.20s; banner `SSH-2.0-OpenSSH_9.9`; single A record `103.119.110.199`, no IPv6 observed).
  All deploy failures were pre-mutation (exit 255, empty backup, smoke/maintenance/rollback skipped);
  retries succeeded in ~83-357s using unchanged pinned security. Underlying external cause is
  unverified (hypotheses: hosting edge/firewall/CSF/LFD/fail2ban/IDS selective drop or rate-limit of
  GitHub/Azure egress ranges on port 22; per-connection network path loss; shared-hosting SSH
  admission limits). Required O-5 evidence: sanitized port-22 firewall/IDS/fail2ban/sshd/network
  logs for 2026-12-24 13:00–2026-12-31 13:00 UTC (focus 2026-12-31 10:59, 11:02, 11:09, 11:11,
  12:17, 12:24 UTC) confirming whether GitHub Actions egress ranges were rate-limited/blocked, and
  GitHub status/support confirmation of any runner egress/network incident in those windows. No
  SSH security control was weakened and no automatic retry loop was added to mutating deploys;
  owner decision on narrowly scoped mitigation remains required.

## 7. Operator actions — consolidated checklist and execution status

**Executed by session this pass (authorised existing mechanisms only):** session dispatched only the
canonical `Deploy production` run `52054815703`, read-only `diagnose-production-release.yml` run
`52055260794` and authorised `install-production-host-tooling.yml` run `52055322995` (§1.1).
**Not executed by session:** no production shell, database edit, secret read, restore,
finance retry/resolve, historical replay, teacher role change or expenditure. All operator actions
remain under the single consolidated package in [`39` §2](39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md);
priority checklist with exact steps/expected outcomes:

| ID | Who | Exact steps (sanitized) | Expected outcome / verification |
|---|---|---|---|
| **O-1** | Administrator/operator (SSH `wp` only) | Read-only `wp dzn-meet status`; if provider-evidence actor `ready`, run `wp dzn-meet provision_attendance_actor --settlement-only --user=<administrator_id>`; if not ready run the full idempotent actor provision (without `--settlement-only`); re-run status; only if pending >0 after eligibility review run bounded `wp dzn-meet settle_pending --limit=25 --user=<administrator_id>` | Provider-evidence actor ingest-only `ready`, dedicated settlement actor `ready`, pending `0`; post-action read-only diagnostic `settlement_configured=true`, `provider_evidence_configured=true`, `pending_settlements_count=0`, actor probe observed. No blind settlement replay. |
| **O-2** | Administrator/operator (Finance workspace) | Open Finance → Finance reconciliation; review the 7 open `snapshot_missing_for_lesson` exceptions and named Lessons; use **Retry snapshot capture**; record controlled blocker sentence for remaining; do not use "Resolve without repair" unless explicitly authorised with reason/audit | Recovered captures succeed without fabricating/current-pricing substitution; sanitized report original 7/recovered/still pending/reason codes; Finance workspace shows no silent debt; no direct SQL. |
| **O-3** | Administrator/operator | Confirm historical 3 failed activation jobs (`meet_calendar_conference_mismatch`, newest 2026-12-11), 1 recoverable failed reschedule job id 28/proposal 32/lesson 114 (newest 2026-12-12), 13 failed reschedule notifications; review 1 `ready_for_review` attendance case and 1 pending reschedule proposal; retry only genuinely eligible active item through existing controlled authority | Sanitized counts/IDs; fresh diagnostic shows no new failures; no blind historical retries/mass resends/auto-settlement; audit rows for any retry. |
| **O-5** | Administrator/operator (read-only host/Pi access) | Collect one sanitized report with status/count fields only: services/Pi units, loopback bind/health/status, Pi forced-command/mount/log/disk; web PHP/FPM version/name, extensions/limits booleans, `proc_open` enabled/disabled boolean, DB client binary availability (`mariadb-dump mysqldump mysql mariadb` names/paths only), MariaDB version/engine/health, plugin/mu-plugin names-only counts, disk/log retention, DNS/SSL renewal booleans, cron source counts; backup newest point age/manifest/checksum/retention/offsite/rehearsal date; **plus Cloudflare L7/WAF/rate-limit/Security Event logs and hosting firewall/CSF/LFD/fail2ban/IDS/sshd/network logs for the SSH timeout/403 timestamps and GitHub runner ranges (specifically TCP/22 for 2026-12-24 13:00–2026-12-31 13:00 UTC, focus 2026-12-31 10:59, 11:02, 11:09, 11:11, 12:17, 12:24 UTC, confirming whether GitHub Actions egress ranges were rate-limited/blocked; plus GitHub status/support confirmation for runner egress in those windows)** (sanitized identifiers/counts, no secret values/raw lines) | One sanitized report proves host/Pi/service/PHP/MariaDB/cron/backup state, confirms/denies `proc_open`/DB-client hypothesis, and supplies 403/SSH edge evidence; no secret/PII/raw dump in report. |
| **O-9** | Administrator/operator (read-only) | Use read-only diagnostic aggregate `teacher_role_integrity` (currently 11 active/11 present/0 missing; role audit reset 1/access_unlinked 1/claim_finalized 7/archived 2; native WP role edit audit unavailable); inspect sanitized platform audit/onboarding/link history for the affected Teacher reference/time window around password recovery; provide sanitized host/PHP/WordPress audit-log evidence of role/user-meta changes if available; confirm restored access; do not assume password reset caused the downgrade; **preserve existing valid multi-role configurations unless an actual authority violation is established** | Evidence shows whether a platform lifecycle action explains role removal or whether native/external change occurred; cause documented without speculation; no role change beyond already verified manual restore. |
| **O-4** | Administrator/operator (browser) | Only if Support View active: use banner **Exit** (or sign out/in); confirm `dzn_support_view_session` cookie absent; never forge cookies/DB | No lingering switched target/auth; support audit ended/expired; owner normal wp-admin. |
| **O-6** | Administrator then operator | Complete §3.2 confirmation package (provider/quote ≤US$25/resources/isolation/credential override/destruction); confirm deployed + host tooling installed (§1.1); provision isolated VM with default-deny egress to production DB/providers; run dry-run then restore with `--allow-alt-root --config-override`; measure RTO/RPO; destroy and verify | Actual isolated restore `VERIFY=ok`/`RESTORE=ok`, schema/build match, representative synthetic workflows, isolation proven, sanitized RTO/RPO, destruction confirmation; **no recovery-readiness claim until this passes.** |
| **O-8** | Administrator authorisation then operator | Rule-engine cutover stays off; notification test panel only with approved academy-owned test recipients (invalid destinations rejected; direct channel hand-off only, no canonical outbox/recipient resolver; fresh-key retry may duplicate); obtain provider delivery-state separately from provider dashboard/webhooks; controlled failure/retry requires separately approved canonical-pipeline/provider-double path; classroom read-back/OFF convergence only after Q-3/legal with synthetic/approved test lesson | Sanitized hand-off history (`status`/`reason`/`provider_reference_present`), separate provider delivery evidence, controlled failure/retry outcome, classroom read-back booleans; containment/cutover unchanged unless criteria met. |
| **O-7** | OpenCode authorised read-only workflow | Dispatch read-only `diagnose-production-release.yml` from exact current `main`; inspect sanitized artifact (deployment build/schema/maintenance, migration/finance/attendance/notification/containment/teacher-role/rollback/cron aggregates); no production query/edit | Fresh read-only diagnostic evidence on current deployed SHA; ORP-DATA-001 formal verification evidence remains open pending cross-model/reviewer closure and runtime evidence. |
| **O-10** | Administrator | Decide any residual legal/privacy items from §2 and authorise/decline O-8 test recipients/cadence; record decisions | Decisions recorded; catalogues/containment updated; no inferred legal periods/age/region/SLA. |

## 8. Phase 2 progression — remaining-work denominator and gate status

**Denominator (identified vs verified):**

| Measure | Identified / baseline | Actually verified under ORP definition | Remaining work (not expanded into Phase 3+) |
|---|---:|---:|---|
| Business-rule domains | 6 (`04` §2–§7) | 1 domain deep-audited (payments/finance/enrolment incl. direct-term/instalment) + partial deep-audited slices in operational/change and identity/account-authority (see `37` §2) | Complete deep audit/traceability for booking/scheduling/intro lifecycle (offer expiry/decline/re-offer/priority/hold/waiting-list/DST), notifications provider handoff/delivery/retry/dead-letter/cutover, classroom/attendance/recording retention/legal hold/playback, account/identity Support View/session/delegated access/privileged correction/purge/delete/repair, configuration centre publish/restore/effective-date/delegates |
| Business rules | **45** identified (`04`) | **0 fully independently verified** as approved policy+executable checks; finance/enrolment and selected controls have implementation/runtime evidence only | Pair every BR with authoritative source, owner confirmation where ambiguous, executable checks and independent verification; approve catalogues |
| Workflow families / workflows | **13 families / 82 workflows** identified (`05`) | **0 workflow families fully verified**; several slices deep-audited (finance/refund/chargeback, direct-term renewal, post-intro/enrolment recovery) | Complete workflow-state/actor/transition traceability for remaining families; populate contradiction record; verify each workflow's failure/recovery behaviour |
| State machines | **7** defined (`05` §14.1–14.7) | **0 fully independently verified**; 2 deep-audited (direct-term; offer/checkout/payment/instalment); 5 partially covered | Confirm actors/transitions/owners for all 7; execute/model-check transitions and failure states; record evidence |
| Invariants | **30** identified (`06`) | **0 / 30** independently verified under ORP definition | Build executable invariant checks that fail on synthetic violations, run in isolated/CI, and obtain independent verification for each |
| Mandatory failure scenarios | **15** required (`09` §2) | **2/15 with evidence** (FS-02 implemented/deployed pending formal verification; FS-15 partial/containment+policies) + **FS-03 partial** added this pass (ORP-FIN-006 interruption/lock-release runtime evidence PR #1401, pending formal verification); FS-01/04–14 not executed as ORP scenarios | Execute remaining failure scenarios in disposable/isolated environment; record reproducible evidence and findings; do not count partial/isolated evidence as complete |
| Findings / advisories | **56** findings (26 confirmed / 30 potential; 17 P1 / 33 P2 / 6 P3) + **3** non-finding advisories (`08` §3.1) | All remain **OPEN/unwaived**; FIN-006 remediation PR #1401 merged/deployed pending formal verification; recovery/resilience tooling PRs #1399/#1400/#1402 merged/deployed | Complete formal verification/cross-model review and operator evidence; do not close findings on merge/deploy |

**Remaining-work discipline:** the above denominator separates *requirements identification* (the
draft `04`–`06` catalogues and counts) from *actual verification* (independent review, executable
checks, isolated/runtime evidence, policy approval). This pass did not expand Phase 2 into Phase
3/6 certification work; it added targeted assurance evidence in identity/operations, restore
recovery and FIN-006 partial-activation integrity, and kept remediation limited to authorised
defects. Formal Phase 2 gate remains **not submitted / not ready** pending: owner approval of
remaining draft catalogue/policy details, completion of the unreviewed domain/workflow/state-
machine traceability and executable invariant checks, independent reviewer verification of the
exact gate candidate (consolidated GPT-6.2 review when access returns; temporary DeepSeek is
never GPT approval), and resolution of escalated Q-3/Q-5 residual decisions.

## 9. Immediate next actions

1. Keep all authorised artifacts/records synchronized as operator evidence arrives; complete
   remaining operator checklist items O-1/O-2/O-3/O-5/O-9 and O-6/O-8 approvals; do not claim
   recovery readiness until O-6 succeeds.
2. Complete the Phase 2 remaining-work denominator in `37`/`09` (workflow traceability,
   state-machine actors, executable invariant checks) in parallel with policy/legal decisions;
   submit the formal Phase 2 gate only when actual approved acceptance requirements are satisfied.
3. When primary GPT-6.2 access returns, conduct the consolidated cross-model review of all
   temporary-substitution changes/decisions on exact revisions; keep all 56 findings OPEN/unwaived
   and freeze ACTIVE.

## 10. Administrator Testing and Feedback registration follow-up (2026-12-27)

Following this directive, the Academy Administrator supplied the Administrator Testing Feedback and
Operational Corrective Programme. Record [`41`](41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md)
registers ATF-001–052 (52/52 accounted for; 0/52 verified/closed), adds confirmed P1
**ORP-FIN-008** (ATF-002/003; remediation `ORP-REM-044` proposed) and updates findings totals to
**57 OPEN/unwaived (27 confirmed / 30 potential; 18 P1 / 33 P2 / 6 P3)** plus 3 advisories;
draft rules BR-018/BR-045/BR-056 (catalogue 48 rules) and open decisions Q-9/Q-10/Q-11 are added.
The denominator in §8 now also carries 52 ATF items with 0/52 verified/closed. Existing
production baseline, containment, freeze and Phase 2 gate status (not submitted/not ready) remain
unchanged; the ATF urgent queue is ATF-WP02 Finance exception recoverability, ATF-WP03 attendance
pipeline/manual correction, ATF-WP04 classroom/recording provider verification and ATF-031
DZN-STU-000035 read-only payment verification. **Follow-up execution (2026-12-27):** PR #1405 registered and merged the ATF register (`534e36c1`); PR #1406 implemented/deployed ORP-FIN-008/ORP-REM-044 (`353e7d5e4c98`, reviewed head `89c24b5a` temporary DeepSeek cycle 4 APPROVED; never GPT-6.2 approval), deployed via run `52070238723`; post-deploy read-only diagnostic run `52071429210` SUCCESS verified build/schema/maintenance and aggregates (still reporting an aggregate 7 open pre-existing lesson-less `snapshot_missing_for_lesson` exceptions; previously recorded production rows IDs 12–18 remain untouched/pending operator O-2 evidence; diagnostic did not verify remediation or closure). PR #1408 delivered the ATF-WP03 canonical attendance selector (`bd131d43` reviewed, temporary DeepSeek cycle 3 APPROVED, never GPT-6.2; CI 27/27; merged `fb578857dc1d`), deployed via canonical run `52097702545`; post-deploy read-only diagnostic run `52098069788` verified build `main-fb578857dc1d`/schema 66/maintenance inactive and still reports settlement actor false/pending 0, cases adjudicated 2/ready_for_review 1/settled 4, conflicts 0, Lessons authorised 55/completed 23, payability pending 0, and 7 open lesson-less `snapshot_missing_for_lesson` exceptions; ATF-029/043/044 remain pending O-1/O-2 and actual completed-Lesson verification. Findings remain OPEN/unwaived; ATF 0/52 operationally verified/closed; no restore/provider containment removal.

## Proposed successor programme — DZN-OAP-001 (not commenced during ORP freeze)

`DZN-OAP-001 — Operational Autonomy and Simplification Programme` is recorded as a **proposed successor programme** in record [`58`](58-DZN-OAP-001-OPERATIONAL-AUTONOMY-AND-SIMPLIFICATION-PROGRAMME-20261231.md). Its purpose is to eliminate routine administrator dependency by improving existing user journeys rather than adding unnecessary capabilities: Teacher-attested rescheduling where both parties have already agreed; context-aware student/teacher dashboards; prominent next-step actions from the current booking/enrolment state; simplified post-intro enrolment/payment journeys; direct intuitive classroom access; contextual teacher guidance; actionable errors and safe recovery; and privacy-preserving real-user observation/friction measurement. **No OAP implementation, branch, PR, migration, configuration or production change is authorised or commenced during the current ORP feature freeze.** Urgent operational incidents registered 2026-12-31 (ORP-ENR-010 failed rescheduling; ORP-SEC-012 recurring Teacher role downgrade; record `57`) remain part of active ORP work, not OAP.
