# DZN-ORP-001 — Operator Action Package, Backup/Restore Assurance, Remaining Financial Assessments and Phase 2 Decision Brief (2026-12-27)

**Date:** 2026-12-27
**Status:** Working assurance record and single consolidated operator action package under the
2026-12-27 Administrator rebalancing directive. Freeze remains **ACTIVE**; all **57 findings remain
OPEN/unwaived** (27 confirmed / 30 potential; 18 P1 / 33 P2 / 6 P3), plus **3 non-finding advisories**
registered in `08-AUDIT-FINDINGS.md` §3.1. No finding is closed, downgraded or waived. No production
database edits, interactive production shell, secret access, restoration, purchase or expenditure was
performed by this work. At the first-pass baseline below, production served **`main-52bedf21005e`** (SHA
`52bedf21005e20b2bda87849845437a57d63305c`, schema 66, maintenance inactive) from canonical deploy
run `52029809986`; read-only production diagnostic run `52030146768` succeeded on that exact build
and verified the new `teacher_role_integrity` and `rollback_compatibility` sections. A transient
runner-specific Cloudflare 403 during the first smoke attempt (run `52028821608`) triggered the
automatic rollback (which succeeded, restoring `main-18c6e0be30a0` with maintenance deactivated);
the clean canonical retry passed (§1.1).

**2026-12-27 second directive update (record [`40`](40-DIRECTIVE-EXECUTION-ASSURANCE-AND-PHASE2-WORK-DENOMINATOR-20261227.md)):** the Administrator's Recovery Assurance and Administrator Decisions directive authorised/recorded restore-point compatibility remediation (PR #1399 direct fallback + real-MariaDB runtime proof; PR #1400 drill-only isolated config override), Option B isolated-VM restore rehearsal (≤US$25; confirmation package and no committed resources/recovery-readiness claim in record `40` §3.2), ORP-FIN-006/ORP-REM-039 remediation (PR #1401; reproduced before fix, runtime Z1/Z2/Z3 and lock-order contract green), Q-3/Q-4/Q-5/Q-6 Option A mapping with residual legal/SLA specifics escalated (record `40` §2), bounded SSH handling + single read-only diagnostic retry (PR #1402), and temporary DeepSeek independent-session reviews on exact heads (#1399/#1400/#1401 had cycle corrections then APPROVED; #1402 APPROVED cycle 1; never GPT-6.2 approval). Production then served `main-c5b99bd6bfa0` (canonical deploy `52054815703`, read-only diagnostic `52055260794`).

**2026-12-27 ATF corrective update (record [`41`](41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md), verification record [`44`](44-ATF-053-VERIFICATION-AND-OPERATOR-HANDOFF-20261227.md)):** PR #1405 registered ATF-001–052; PR #1406 delivered ORP-FIN-008/ORP-REM-044; PR #1408 delivered the ATF-WP03 canonical attendance selector. Post-deploy read-only diagnostic run `52111516570` **SUCCESS** on current build `main-6ba8f804` supplies the current aggregate evidence (provider-evidence attendance actor true / settlement actor **false** / pending 0, attendance cases adjudicated 2 / ready_for_review 1 / settled 5, conflicts 0, canonical Lessons authorised 55 / completed 23, payability pending 0 / presumed 0, 7 open lesson-less `snapshot_missing_for_lesson` Finance exceptions, notification cutover off/absent, recording containment active, teacher role 11/11/0, rollback compatibility 0/true, cron ok). Production serves **`main-6ba8f804`** (`6ba8f8042b5974a89022f192d638a4b9f32c4004`), schema `66`, maintenance inactive, from external ATF-053 canonical deploy run `52106420796` SUCCESS (before `main-c61a3905b20e`; schema/migrations unchanged, primary smoke PASS); prior deploy `52103390171` delivered `main-c61a3905b20e`. ATF-053 PR #1409/#1412 implementation/deployment complete; final protected test `52118646285` returned provider acceptance (`provider_code: 0`, no 104/114) for both configured templates `225445`/`249290` after the approved Iranian test recipient was saved through the authorised Notifications admin form; the Administrator confirmed actual receipt of both SMS; post-success report `52118743085` SUCCESS with 0 candidates (recovery not dispatched). **ATF-053 is OPERATIONALLY VERIFIED — CLOSED** (ATF 1/58; record [`44`](44-ATF-053-VERIFICATION-AND-OPERATOR-HANDOFF-20261227.md)); all 57 findings remain OPEN/unwaived plus 3 advisories pending formal finding-closure/cross-model review; ATF-001–058 registered, with ATF-054–058 notification engine administrative management gaps in record [`43`](43-ATF-054-058-NOTIFICATION-ADMIN-GAPS-20261227.md); freeze ACTIVE; isolated restore not executed; consolidated GPT-6.2 review queued. Operator actions O-1 (settlement actor provisioning), O-2 (Finance exception evidence), ATF-031 DZN-STU-000035 read-only payment verification and O-8/classroom reliability verification remain pending. **Diagnostic note:** the latest aggregate diagnostic is now `52111516570` on current `main-6ba8f804`; older rows citing `52098069788` describe the previous-build snapshot.

**2026-12-28 operational milestone update (record [`45`](45-OPERATIONAL-VERIFICATION-AND-OPERATOR-PACKAGE-20261228.md)):** production now serves **`main-5e8d111e8939`** (`5e8d111e8939e96f62098b11ecc80dbd20070a4f`, schema 66, maintenance inactive) from canonical `Deploy production` run `52212284036` SUCCESS (primary smoke PASS, deployment record `status=deployed`, `db_compatibility=unchanged`); post-deploy read-only diagnostic `52212892845` SUCCESS verified build `main-5e8d111e8939`, schema 66, maintenance inactive, provider-evidence attendance actor true/settlement actor false/pending 0, ATF-031 job 1 failed/actor unconfigured/worker scheduled, **15 open Finance snapshot exceptions** (7 lessonless `FINEX000012`–`FINEX000018` + 8 lesson-scoped `FINEX000020`–`FINEX000027` created by batch run 12, including Teacher 28 Lesson 138), classroom containment active and notification cutover off. Corrective PRs #1417/#1418 are now deployed but O-1/O-2/ATF-031 remain **pending operator execution and verification**; record `45` remains the single authoritative operator package (updated §4.2). Historical SSH failure analysis is consolidated in record `45` §3.2 / §6 below. All 57 findings remain OPEN/unwaived; ATF 1/58 verified/closed unchanged; freeze, recording containment and cutover-off unchanged.

**Companion registers:** [`37-PHASE2-AUDIT-COVERAGE-REGISTER-20261226.md`](37-PHASE2-AUDIT-COVERAGE-REGISTER-20261226.md),
[`08-AUDIT-FINDINGS.md`](08-AUDIT-FINDINGS.md), [`10-REMEDIATION-REGISTER.md`](10-REMEDIATION-REGISTER.md),
[`38-ADMINISTRATOR-DECISIONS-AND-CONSOLIDATED-OPERATOR-PACKAGE-20261226.md`](38-ADMINISTRATOR-DECISIONS-AND-CONSOLIDATED-OPERATOR-PACKAGE-20261226.md)
(decision history; its §3/§4 operator package is consolidated and updated here),
[`docs/BACKUP-ROLLBACK-RUNBOOK.md`](../../BACKUP-ROLLBACK-RUNBOOK.md).

## 1. Current verified baseline (2026-12-27)

| Field | Verified value | Evidence |
|---|---|---|
| Production deployment | **`main-5e8d111e8939`** (`5e8d111e8939e96f62098b11ecc80dbd20070a4f`), schema 66, maintenance inactive | Canonical `Deploy production` run `52212284036` SUCCESS; before `main-6ba8f8042b59`; schema 66/migrations 103 unchanged; `db_compatibility=unchanged`; primary smoke `RESULT: PASS`/confirmation skipped; `production-verification.json` `status=passed`/`maintenance_mode=not_required`; deployment artifact `production-deployment-5e8d111e8939e96f62098b11ecc80dbd20070a4f` (ID `18017575356`) / release artifact `production-release-5e8d111e8939e96f62098b11ecc80dbd20070a4f` (ID `18016068431`); archive SHA-256 `85d45e2c189135553477831a6cb22788828b700d2c62bfa36d8e3fa0ec8a1571`; backup `/home/delnavaz/backups/delnavazan-production-cutover/20261228T025201Z-1744131-5e8d111e8939e96f62098b11ecc80dbd20070a4f`; post-deploy diagnostic `52212892845` SUCCESS (artifact ID `18016299396`); prior `main-6ba8f804` deploy `52106420796`, `main-c61a3905b20e` deploy `52103390171`, `main-fb578857dc1d` deploy `52097702545`, `main-353e7d5e4c98` deploy `52070238723`, `main-c5b99bd6bfa0` deploy `52054815703`, `main-52bedf21005e` deploy `52029809986` remain history (§1.1) |
| Read-only diagnostic | Latest run **`52111516570`** SUCCESS on current main `c99f95dc` / payload build `main-6ba8f804` (artifact `production-release-diagnostic-c99f95dcfc1df7eb0c026d77526c7774752dfd8c`, ID `17977196794`); prior run `52098069788` on previous build `main-fb578857dc1d` (artifact `production-release-diagnostic-fb578857dc1d2d4ae3b10f169b33a66744612ccf`, ID `17971965974`); earlier `52071429210` (`main-353e7d5e4c98`), `52055260794` (`main-c5b99bd6bfa0`), `52030146768` (`main-52bedf21005e`) also succeeded | Latest diagnostic build `main-6ba8f8042b59`, schema 66 valid, WP 7.2, PHP CLI 8.1.34, maintenance inactive; `teacher_role_integrity`: 11 active principals / 11 present / 0 missing; `rollback_compatibility`: `intro_obligation_mapping_count=0`, `pre_1390_code_compatible=true`; attendance provider actor true / settlement false / pending 0; cases adjudicated 2 / ready_for_review 1 / settled 5; 7 open Finance exceptions; classroom containment active (upcoming 65 disabled, active 25 configured / 69 disabled / 16 other / 0 failed); notification cutover off; cron ok/49 valid/0 malformed |
| Migration readiness | Schema option `66` valid; 103 migration markers (incl. 093/099/101/103); lock absent; projection mismatch 0; role backfill expected 10 / missing 0; all reads ok | Diagnostic run `52098069788` |
| Finance operational | No refund/chargeback evidence or commercial exceptions; no reconciliation-pending/legacy chargebacks; reconciliation cursor present/valid; **7 open `finance_exceptions` (`snapshot_missing_for_lesson`)** | Diagnostic run `52111516570` on `main-6ba8f804` (same 7-exception aggregate as prior run `52098069788`; PR #1406 lesson-scoped fix deployed `main-353e7d5e4c98` and included in current build); operator action O-2 |
| Attendance actors | Provider-evidence actor configured **true**; settlement actor configured **false**; `settlement_pending` 0; structural actor probe/read ok; cases adjudicated 2 / ready_for_review 1 / settled 5; conflicts 0; canonical Lessons authorised 55 / completed 23; payability pending 0 / presumed 0 | Diagnostic run `52111516570` on `main-6ba8f804`; ATF-WP03 selector PR #1408 deployed; operator actions O-1/O-2 plus actual completed-Lesson verification remain pending |
| Historical operational exceptions | 3 failed post-intro activation jobs (`meet_calendar_conference_mismatch`; newest 2026-12-11); 1 failed reschedule calendar job id 28 / proposal 32 / lesson 114 (recoverable true, attempt 6, newest 2026-12-12); 13 failed reschedule notifications (historical); attendance cases `ready_for_review` 1, `adjudicated` 2, `settled` 5; reschedule proposals accepted 17 / cancelled 1 / pending 1 | Diagnostic run `52111516570` on `main-6ba8f804`; operator action O-3 |
| Notification/classroom containment | Run `52111516570` on `main-6ba8f804` (superseded by diagnostic `52196088059`/record `45` for current counts; containment remains active): rule-engine cutover off/absent (0 enabled events, 0 rules; 12 processed events; zero pending/overdue/retry deliveries/backlog); recording containment active (`policy=consent_first`, `provider_control_verified=false`, upcoming 65 total / 0 configured / 65 disabled; active classrooms configured 25 / disabled 69 / other 16 / reconciliation_failed 0; recent blocked 12 `meet_calendar_conference_mismatch`, space access converged 11, space created 12); organizer OAuth connected/verified/credential active+valid; Meet worker last success 12:49:18 UTC | Run `52111516570` / latest diagnostic `52196088059` (record `45`); verification remains open (§7) and O-8 provider/tenant evidence remains pending |
| Cron/runtime probe | `cron_read_status=ok`, 49 valid events, 0 malformed, 42 other hooks, 1 custom recurrence; runtime probe crontab list succeeded, 3 non-comment lines, 0 WP-CLI/0 wp-cron lines; web handler process name `lsphp` only | Run `52098069788`; host web PHP/FPM version and execution path remain unverified (operator inventory O-5) |
| Current open findings/advisories | 57 findings OPEN/unwaived; 3 advisories OPEN in `08` §3.1 (non-finding) | Registers `08`/`10`/`37` |

New change PRs from this directive (independent temporary DeepSeek review required before merge;
exact-head CI required; not GPT-6.2 approval):

| PR | Branch / reviewed head | Scope | Status |
|---|---|---|---|
| #1392 | `fix/orp-teacher-role-integrity-20261227` / `b39748ca09645786594183e66f556b6b3dd90636` | Read-only `teacher_role_integrity` release diagnostic section, Support View `Teacher access \| Teacher role integrity` row, `teacher-role-integrity-contract.php` in CI, AGENTS §2 | **Merged `4047559a3fd3482e1081220f5f35e2569cd90c10`**; CI 27/27; temporary DeepSeek independent review **APPROVED** exact (child `ses_d4b632167ffeXeDpV516o8GfT9`; never GPT-6.2 approval) |
| #1393 | `fix/orp-provider-runtime-fixture-20261227` / `77cb447dc6fb91ab41b64ff2aeb01b2eb4a1055a` (merge revision `ac62f4dbf458d3df3e7fd1c3cfa60c4312f402e0`) | Fix stale provider-isolated fixture to actual `extendedProperties.private` shape; run `phase-2a2v-isolated-runtime.php` (272 assertions) in `PHP source contracts`; AGENTS §2 | **Merged `8d89d734b2e005871d58921e4895a1bd7329801a`**; CI 27/27; temporary DeepSeek review **APPROVED** both `77cb447d` and clean merge `ac62f4db` (child `ses_d4b62e3f8ffexTb2cjntFk9p7K`; never GPT-6.2 approval) |
| #1394 | `fix/orp-intro-mapping-rollback-guard-20261227` / `24d528321a05d67f071148efc3b352ebbaa90065` | Fail-closed `intro_obligation` rollback guard in both automatic rollback paths (maintenance activated/preserved before guard; staged new-release forward completion/preservation on deploy-on_exit refusal); read-only `rollback_compatibility` diagnostic; contract/behavior tests + runbook forward-fix procedure | **Merged `7fe8a7e5d35eaaedba7784ae5fc2838b605b6a13`**; CI 27/27; temporary DeepSeek review cycles 1–3 CHANGES_REQUIRED corrected (`f025fd2d`, `9c6ed331`), **APPROVED** `63176714` and clean merge `24d52832` (child `ses_d4b62e3f7ffeWUU5LoFxyEVA0w`; never GPT-6.2 approval) |
| #1395 | `fix/orp-backup-direct-dump-verification-20261227` / `2294039d963601f65fda925f7ac00b9b64eae511` (content commit `aaa3526e`) | Executable offline verification of `wp db export` failure → `mariadb-dump` fallback byte exactness, credential safety, manifest/sidecar and restore consumption; deploy preflight fallback helper test | **Merged `52bedf21005e20b2bda87849845437a57d63305c`**; CI 27/27; temporary DeepSeek review cycle 1 CHANGES_REQUIRED (evidence/body only), cycle 2 **APPROVED** `6cd58079`, refreshed **APPROVED** clean merge `2294039d` (child `ses_d4b57b517ffelWjciziRRQ0Z45`; never GPT-6.2 approval) |
| #1399 | `fix/orp-restore-point-fallback-20261227` / `fb24ba972f7bea48ec8f15a5a7001be9e60c197e` | Direct `mariadb-dump`/`mariadb` export/import fallback in `restore-point.sh` with `MYSQL_PWD`-only credentials; offline byte-exact/fail-closed contract + real-MariaDB 11.4 runtime proof (port 18108) in `Post-intro runtime lifecycle` | **Merged `3bbd2b8e3e6703d92993d8bb057b12a80d848b98`**; CI 27/27 SUCCESS including `Run disposable restore-point fallback runtime` (`PASS`); temporary DeepSeek review cycles 1 CHANGES_REQUIRED (runtime path/log/leak assertions) → cycle 2 **APPROVED** exact (never GPT-6.2 approval) |
| #1400 | `fix/orp-restore-isolated-config-20261227` / `e22f593f11992d95a0e57ab86af1ea7d01dd2a54` | Drill-only `--config-override` for `restore-point.sh` (absolute regular non-symlink PHP; requires `--allow-alt-root`; refused on canonical production root or source inside canonical tree; staged mode 0600 after removing archived config); refusal/acceptance contract tests; runbook/AGENTS | **Merged `b813c15e86709e31a80ecd4c6f383ac310d84440`**; CI 27/27 SUCCESS; temporary DeepSeek review cycle 1 CHANGES_REQUIRED (P3 guard/archive symlink tests) → cycle 2 BLOCKED only stale evidence binding → refreshed evidence **APPROVED** exact `e22f593f` (never GPT-6.2 approval) |
| #1401 | `fix/orp-fin-006-partial-activation-20261227` / `844308756b19b9daedb9c87e580cd36bda83c47e` | ORP-FIN-006/ORP-REM-039 remediation: reproduce before fix (`73d10741`, CI failure `52048504594`), canonical `closeWithinTransaction`/`releaseClaimWithinTransaction`, `PostIntroPartialActivationReconciler` (identity-root-first lock order), cancellation reconciliation/Finance visibility exception, runtime Z1/Z2/Z3 interruption/lock-release/ambiguity scenarios, contract in `PHP source contracts` | **Merged `c87195f7c7da359865ceb128df7cfb902e732953`**; exact-head CI green incl. `Post-intro runtime lifecycle` PASS; temporary DeepSeek review cycle 1 CHANGES_REQUIRED (P2 lock order) → cycle 2 **APPROVED** exact `84430875` (never GPT-6.2 approval); finding remains OPEN/unwaived pending formal verification |
| #1402 | `fix/orp-ssh-resilience-20261227` / `5c4d21d2232a6b26cabce99151017cbc80f94abe` | All 23 production SSH workflows add `ConnectTimeout 20`/`ServerAliveInterval 15`/`ServerAliveCountMax 3`; read-only release diagnostic retries at most once only on pre-connect transport failures with buffered stdout (no partial payload) and no retry for auth/host/remote failures; contract static+behavioral tests; AGENTS §2 | **Merged `c5b99bd6bfa0273a8c9f18b9e5d8146ee1a8f32c`**; exact-head CI green; temporary DeepSeek review **APPROVED** exact (advisories non-blocking; never GPT-6.2 approval) |

### 1.1 Production deployment verification and transient runner-403 incident (2026-12-27)

- **Attempt 1 — SSH timeout:** canonical deploy run `52028396307` failed before any remote mutation
  with `ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out` (issue #1396
  closed). No production change; canonical re-dispatch performed.
- **Attempt 2 — runner smoke 403, guarded rollback succeeded:** run `52028821608` deployed
  `main-52bedf21005e` (schema 66 unchanged, `db_compatibility=unchanged`, deployment record/artifact
  preserved) and the deployment script committed successfully. The runner smoke then received
  **HTTP 403** on every dynamic/PHP route (`/`, `/enrol/`, legal pages, `/wp-json/`,
  `/booking/`, `/login/`, `/wp-login.php`, `/wp-admin/`) with `server: cloudflare`,
  `x-turbo-charged-by: LiteSpeed`, `cf-cache-status: DYNAMIC`, `cf-ray ...-IAD`, `body_marker:
  Forbidden`, while theme CSS/JS static assets returned HTTP 200 — the same runner-specific edge
  403 pattern recorded in incident `32` on 2026-12-25 (not a PHP fatal or maintenance response).
  Maintenance was activated after confirmed smoke failure, and **`production-auto-rollback.sh`
  SUCCEEDED**: `auto_rollback.log` record `status=auto_rolled_back`, `restored_build=
  main-18c6e0be30a0`, `database_restore=not_performed_database_unchanged`, `maintenance_mode=
  deactivated` (PR #1394's guard allowed rollback because previous build `18c6e0be30a0` declares
  `'intro_obligation'`; no files/DB were mixed). Issue #1397 was closed with this outcome.
- **Post-rollback verification:** local read-only full `production-smoke.sh` from coordinator host
  returned `RESULT: PASS` (all static/dynamic routes 200/301/302); read-only diagnostic run
  `52029741886` SUCCESS confirmed build `main-18c6e0be30a0`, schema 66, maintenance inactive, and
  observed `rollback_compatibility.intro_obligation_mapping_count=0` /
  `pre_1390_code_compatible=true`. No database restore or migration occurred.
- **Attempt 3 — clean canonical retry succeeded:** run `52029809986` SUCCESS for exact `main`
  `52bedf21005e20b2bda87849845437a57d63305c`: before `main-18c6e0be30a0`, after
  `main-52bedf21005e`, schema 66 unchanged, migrations identical, `db_compatibility=unchanged`,
  primary smoke `RESULT: PASS`, maintenance `not_required`/inactive, backup path
  `/home/delnavaz/backups/delnavazan-production-cutover/20261227T001406Z-2297850-52bedf21005e20b2bda87849845437a57d63305c`,
  artifacts `production-deployment-52bedf21005e20b2bda87849845437a57d63305c` (ID `17944072268`) /
  `production-release-52bedf21005e20b2bda87849845437a57d63305c` (ID `17944072277`).
- **Post-deploy diagnostic:** run `52030146768` SUCCESS on exact main diagnostics code
  `52bedf21005e`; artifact `production-release-diagnostic-52bedf21005e20b2bda87849845437a57d63305c`
  confirmed production build `main-52bedf21005e`, schema 66 valid, maintenance inactive,
  `teacher_role_integrity` 11/11 present/0 missing (buckets and audit counts in §1), and
  `rollback_compatibility` 0 rows/`pre_1390_code_compatible=true`. The runner-403 cause remains
  transient/unconfirmed (consistent with edge/WAF blocking a specific GitHub runner address); host
  WAF/edge logs requested via O-5; no firewall/security control was changed, and no blind retry loop
  was used (one bounded manual canonical retry after confirmed rollback and healthy smoke).

## 2. Consolidated operator action package (single list)

All actions below are ordered by operational value. **Distinguish who executes:**

- **OpenCode-existing workflow only (session executable, already authorised):** canonical
  `deploy-production.yml` from exact `main` and read-only `diagnose-production-release.yml` from
  exact `main`. No session runs interactive production shell, direct SQL, secret read or any other
  production write. Do not dispatch a second deploy while one is queued/running.
- **Administrator/operator action (required):** O-1 through O-5, O-9 and decisions in §8. Use normal
  approved operator access; never print secrets, tokens, raw SQL dumps, contact details, payment
  details or raw provider payloads. Report sanitized counts/booleans/status lines only.
- **Separate approval required before starting:** O-6 (isolated environment/expenditure/transfer),
  O-7 (formal verification evidence access) and O-8 (controlled provider test recipient).

| ID | Action | Executor | Prerequisites | Exact procedure | Expected result | Verification | Rollback implications |
|---|---|---|---|---|---|---|---|
| **O-1** | Provision missing Meet attendance settlement actor (ORP-CLS-001) | Administrator/operator (SSH `wp` only) | Production build includes PR #1386 `--settlement-only` and PR #1408 ATF-WP03 selector (current deployed `main-5e8d111e8939`); provider-evidence actor is configured true and settlement actor still false per post-deploy diagnostic `52212892845` (pending 0); WP-CLI-only — no protected workflow or admin-screen mutation path | 1) Run read-only `wp dzn-meet status` and record only `Provider evidence actor`, `Settlement actor`, `Pending settlements`. 2) If provider actor is `ready`, run `wp dzn-meet provision_attendance_actor --settlement-only --user=<administrator_id>`. If provider actor is not ready, do **not** use `--settlement-only`; record state and run the full idempotent `wp dzn-meet provision_attendance_actor --user=<administrator_id>` instead. 3) Re-run `wp dzn-meet status`. 4) If pending > 0, do not replay blindly; only after confirming canonical eligibility/duplicate-settlement checks run bounded `wp dzn-meet settle_pending --limit=25 --user=<administrator_id>` and report examined/settled/skipped/failed counts. 5) Report completion for read-only diagnostic re-check. | Dedicated settlement actor `ready`; provider-evidence actor remains ingest-only `ready`; authority separation preserved; pending count `0` (no historical cases settled blindly) | Read-only `wp dzn-meet status` shows both actors ready and pending `0`; post-action read-only release diagnostic shows `settlement_configured=true`, `provider_evidence_configured=true`, `pending_settlements_count=0`, actor probe observed | Provisioning is idempotent/narrow (adds dedicated system role only); no case settlement unless explicitly run with eligibility checks; no database rollback needed; if unexpected failure, stop and report, do not force role/caps manually |
| **O-2** | Recover 19 legacy completed Introductory Lessons plus Lesson 42/Lesson 138 and the 15 open `snapshot_missing_for_lesson` exceptions | Administrator/operator (WP-CLI + Finance workspace) | Post-deploy diagnostic `52212892845` on `main-5e8d111e8939`: 15 open = 7 lessonless `FINEX000012`–`FINEX000018` + 8 lesson-scoped `FINEX000020`–`FINEX000027` from batch run 12 (Lessons 65,66,68,70,83,87,153,138; Teacher 28 Lesson 138); 19 legacy Lesson IDs 40,65,66,68,69,70,83,84,85,86,87,88,89,91,124,125,140,153,155; Lesson 42 canonical missing snapshot; deployed build includes PR #1417 `wp dzn-finance backfill-snapshot` | **Follow record `45` §4.2:** report-first `wp dzn-finance backfill-snapshot <lesson>`; require fields `preflight=ok`, `intro_policy=ok` (or `not_required` only if facts report non-intro), `rate=ok`, `finalised=true` (format includes `payability=<disposition>`); then confirm `--confirm=BACKFILL_FINANCE_SNAPSHOT`; run report/confirm for 19 legacy Lessons, Lesson 42 and Lesson 138 only when finalised/preflight passes; successful capture auto-clears matching lesson-scoped rows; resolve legacy 7 lessonless rows only when ALL affected Lessons (19 legacy + Lesson 42 if applicable + Lesson 138) have snapshots; if any affected Lesson remains without snapshot, leave 7 rows open and escalate; never fabricate snapshot/current pricing or edit DB | All affected Lesson snapshots/payability captured or formally blocked; all 15 open exceptions resolved or escalated with audit; statements draft/issue correctly; no silent debt | Record `45` §4.2 verification: Finance Reconciliation open `snapshot_missing_for_lesson` = 0 or formally escalated; one snapshot per captured Lesson; payability evaluations present; draft statements reviewed before issue; no direct SQL | Idempotent retry/audit preserves snapshot authority; stop and escalate any policy/rate/completion gap or if capture fails/remains pending |
| **O-3** | Confirm/dispose historical vs active operational exceptions | Administrator/operator (read-only diagnostic + Finance/Enrolment/Attendance workspaces) | Latest diagnostic `52111516570` on `main-6ba8f804`; existing workspaces | Using only read-only diagnostic/workspaces: (a) 3 failed post-intro activation jobs `meet_calendar_conference_mismatch` — historical reconciliation accepted in record `24`; confirm no new failures (newest 2026-12-11) and do not retry blindly; (b) 1 failed reschedule calendar job id 28 / proposal 32 / lesson 114 — diagnostic shows `recoverable=true`, `to_applicable=true`; use existing controlled reschedule reprojection/retry only if still active/eligible after fresh read, preserve audit; (c) 13 failed reschedule notifications — inspect notification/delivery evidence; distinguish historical terminal failures from retryable/pending; do not mass-resend without recipient/consent/eligibility; (d) 1 `ready_for_review` attendance case — review in Attendance workspace for eligibility/outcome; do not auto-settle; preserve provider/pending evidence; (e) 1 pending reschedule proposal — leave under normal workflow unless expired/cancelled. | Historical items confirmed as history with no new failures; only genuinely eligible active item retried through existing authority; no blind retries/mass resends/auto-settlement | Sanitized counts/IDs in approved operator channel; fresh read-only diagnostic shows no new failures and pending proposal/attendance states unchanged or legitimately resolved; audit rows exist for any retry | All actions are existing canonical idempotent/audited operations; no DB edits; if a retry fails, stop and report; reverting a legitimate retry follows normal cancellation/proposal workflow, never direct SQL |
| **O-4** | Terminate/restart any active Support View session | Administrator/operator (browser; owns admin account) | PR #1378 durable Support View binding is deployed in current production; before any future production deploy close active views | If an administrator has Support View open: use the **Exit** action in the Support View banner on the same browser/account (owner must be the claiming administrator). The fixed `end()` path clears the switch cookie, target transient/marker and durable target binding, destroys the switched target session and restores the operator session (or clears authentication if restoration cannot be verified). If the banner/context is gone or expired: sign out of WordPress and sign in again as the administrator; confirm the `dzn_support_view_session` browser cookie is absent. Do not forge cookies, edit options/DB or reuse a target session as a normal login. Keep Support View closed during deployments and incident review unless specifically required and owner-controlled. | No lingering switched target session or switch cookie; operator session restored or explicit re-login; support view audit trail records `support_view.ended`/`support_view.expired` | Owner can access wp-admin normally; no `dzn_support_view_session` cookie; no target session active; optionally verify sanitized audit event presence via existing audit/diagnostic surface (no DB edits) | Exit is the intended rollback/termination path and already destroys target auth; clearing cookies/re-login is standard fallback; no data or role change involved |
| **O-5** | Single sanitized host/Pi/service/web PHP/MariaDB/backup inventory | Administrator/operator (read-only host/Pi access) | Operator access; no production shell opened by session; never dump secrets/database exports | Collect **one sanitized report** with only status/count fields below (no values/config/keys): **5a Services/Pi:** `systemctl show -p LoadState,UnitFileState,ActiveState,SubState,Restart delnavazan-playback-gateway delnavazan-recorder-router delnavazan-recorder delnavazan-playback` (or actual unit names); confirm loopback bind `127.0.0.1:8091` boolean; read-only loopback `/health` and `/status` key presence; Pi archive forced-command/helper path/owner/mode, managed `authorized_keys` option shape/root/marker presence (never key material), mount presence/identity, log mode/rotation, disk free. **5b Web/PHP/MariaDB/cron:** web PHP/FPM version + execution path/name, PHP extensions/limits key booleans, `proc_open` available boolean (`wp --path=... --skip-plugins --skip-themes eval 'echo function_exists("proc_open") ? "proc_open=enabled" : "proc_open=disabled";'`) to confirm WP-CLI `db export` fallback cause hypothesis, DB client binary availability booleans (`command -v mariadb-dump mysqldump mysql mariadb`, names/paths only, no credentials) because `restore-point.sh` uses WP-CLI `db export`/`wp db import -` as primary with direct `mariadb-dump`/`mysqldump`/`mariadb`/`mysql` fallbacks (PR #1399), MariaDB version/health/engine, active plugin/mu-plugin names-only list count/source, disk/log retention, DNS/SSL renewal automation booleans, worker launch/cron source summary counts (`crontab -l` count only; no raw secret lines). **5c Backup:** newest rollback point name/age, manifest build/schema pairing, checksum/sidecar presence booleans, local point retention count, offsite `DZN_BACKUP_REMOTE` configured/verified boolean, last restore rehearsal date (currently none). | One sanitized report proving host/Pi/service/PHP/MariaDB/cron/backup current state; resolves evidence gaps for ORP-INFRA-002/003, ORP-INFRA-001, ORP-INFRA-005, WP-M1 and `proc_open` diagnosis | Report contains only allowlisted counts/booleans/versions, no PII/secrets/raw config/dumps; operators record report date and exact host/service names; session stores summary in ORP register only | Read-only inventory: no host mutation, no rollback needed; never copy database exports/secrets/keys into report/tickets/chat |
| **O-6** | Isolated production-representative restore rehearsal | Administrator authorisation then operator | Approval of provider/budget/access in §3.3; verified encrypted backup point transfer; isolated target only; **first-pass note:** the original restore-point WP-CLI dependency blocker is resolved at code/host-install level by PRs #1399/#1400 and host-tooling install run `52055322995` (direct dump/import fallback + drill-only config override installed; see §3.1 and record `40` §3.1); isolated rehearsal still required. The backup contains production `wp-config.php`/salts and possibly encrypted provider settings; treat isolated target as live-secret material, restrict access, block egress to production DB/provider IPs, neutralise test settings where supported, destroy after. | Follow §3.3: provision isolated stack with the credential/network isolation controls, transfer/verify one point, run `restore-point.sh --dry-run --allow-alt-root --confirm RESTORE` then restore inside isolated target only, verify DB/app/schema/migrations/config/representative synthetic workflows/RTO/RPO, record sanitized evidence, destroy target/credentials/data. Never run against production. | Actual isolated restoration proves recovery readiness only if production-parity restore path and isolation are proven; RTO/RPO measured; no production impact; sanitized report recorded | Restore output `VERIFY=ok`/`RESTORE=ok`, schema/build match, table/CREATE TABLE checks, synthetic workflow and provider-isolation checks, timings, teardown confirmation; verify client binaries/`proc_open` parity first | Isolated target is disposable; destruction is cleanup, not rollback of production. **No recovery-readiness claim until this succeeds; restore direct fallback/config override are merged/deployed/installed (§3.1), O-5 client/`proc_open` confirmation and Option B rehearsal remain required.** |
| **O-7** | ORP-DATA-001 formal verification evidence | OpenCode workflow + Administrator/operator read-only diagnostic | Code PRs merged/deployed; fresh read-only diagnostic; independent verification | Session dispatches only authorised read-only diagnostic after deploy and records migration/lock/marker/cron counts; run existing disposable runtime suites in CI; complete independent verification of exact deployed revision (temporary review until GPT-6.2 access returns); do not run migrations or direct queries/options edits in production | Formal verification evidence for migration readiness/lock/fencing; finding remains OPEN until verified | Diagnostic JSON, CI runtime jobs, independent verdict exact SHA; no raw cron option text | No mutation; rollback none; stop if malformed cron or lock drift appears (report, do not edit production cron/options) |
| **O-8** | Controlled provider verification for notifications/classroom recording | Administrator authorisation then operator | Rule-engine cutover remains off; recording containment active; explicit allowlist of academy-owned test recipients only (never students/teachers); no live learner recording until legal/Q-3 (see §8) | **Notifications test panel (after authorisation):** open **Notifications → test delivery** (`dzn_notification_test_save`/`dzn_notification_test`/`dzn_notification_test_retry`); save only approved academy-owned test email/phone destinations (validation rejects invalid values before any attempt/history row); send one test per channel (Email, SMS, WhatsApp) to the saved destination directly via channel adapters; confirm only the intended test destination received hand-off; record provider hand-off state/reason and `provider_reference_present` from test history; provider delivery-state confirmation must be obtained separately from provider dashboard/webhooks (test panel bypasses canonical queue/outbox/retry and creates no canonical outbox/delivery rows). **Do not** use test-panel retry as bounded canonical retry: it uses a fresh idempotency key and warns an uncertain attempt may create a second message; use only with explicit approval. **Controlled failure/retry proof** requires a separately approved canonical-pipeline/provider-double test path or approved provider sandbox rejection for an academy-owned test destination — never temporarily disable a production provider channel or use an invalid destination.  **Classroom capture:** after Q-3/legal approval and with a synthetic/approved test lesson or workspace (no real learner recording), verify current provider read-back/OFF convergence and post-PATCH read-back via existing controlled surfaces, keeping containment active until evidence passes. | Test-panel hand-off evidence for approved test destinations; separate provider delivery-state evidence; separately approved controlled failure/retry recovery evidence; classroom provider-control verification evidence; cutover/containment policy updates only if acceptance criteria met | Sanitized notification test history (`status`/`reason`/`provider_reference_present`), provider receipt/status evidence, controlled failure/retry outcome, no unintended recipients, exact build SHA; classroom read-back booleans; audit event evidence | Cutover remains off/recording stays disabled as rollback containment; any provider-side test setting reverted through existing admin settings, never direct DB; if failure recovery cannot be demonstrated through an approved path, stop and retain containment |
| **O-9** | Teacher role incident audit evidence (Masoud Fatolahi) | Administrator/operator (read-only) | Post-deploy read-only diagnostic with PR #1392 `teacher_role_integrity`; access to platform audit/onboarding/link history and sanitized host/WP audit logs | 1) After canonical deploy, dispatch authorised read-only release diagnostic and record aggregate `teacher_role_integrity` counts (active principals, role present/missing, buckets, 30-day role lifecycle audit event counts). 2) Inspect platform audit/onboarding/link history for the affected Teacher reference/time window (sanitized): `teacher_principal.claim_finalized/admin_linked/offboarded`, `teacher_onboarding.reset/access_unlinked`, `teacher.archived/restored`; check whether any occurred around password recovery. 3) Where available, provide sanitized host/PHP/WordPress audit-log evidence of role/user-meta changes in the window (never passwords/keys/contact values). 4) Confirm restored role and account access; do not assume password reset caused the downgrade without evidence. | Evidence shows whether a platform lifecycle action explains role removal or whether native/external role change occurred; incident cause documented without speculation; role-drift diagnostics operational | Diagnostic aggregate counts + sanitized audit timeline/outcome; no names/emails in report; finding/advisory updated honestly | Read-only investigation; no DB/role change needed beyond already verified manual restore; if audit logs absent, record as unproven rather than infer cause |
| **O-10** | Policy/legal/owner decisions | Administrator | Brief §8 and existing `28`/`30`/`35`; **second-directive update:** Q-3/Q-4/Q-5/Q-6 directions mapped Option A (record `40` §2) — residual Q-3 retention/age/storage region/AI scope/legal publication and Q-5 thresholds/SLA/escalation owner/cadence/O-8 test recipients escalated | Confirm/escalate residual Q-3 legal/privacy specifics and Q-5 thresholds/cadence/escalation owner/O-8 test recipients; confirm owner/legal review/publication for privacy/cookie drafts (`ORP-GOV-006`) and Meta CAPI/Events Manager provenance evidence (`ORP-DATA-002`) | Decisions recorded; catalogues/containment updated; residual ambiguity explicitly resolved, not inferred | Decision record/record `39`/`40`/`PROGRAMME-STATUS`; legal copy only published after approval; no policy direction enables recording/cutover by itself | Policy decisions are not destructive; recording/notification containment stays active until approved/enabled through normal audited workflows |

**Second-directive update to O-5:** the sanitized host/Pi/service/PHP/MariaDB/backup inventory must also include sanitized Cloudflare L7/WAF/Security-Events/rate-limit logs and hosting firewall/fail2ban/IDS logs covering the observed SSH port-22 timeout window and runner-specific HTTP 403 incident timestamps/runner egress ranges (identifiers/counts only; never rule contents, secrets or raw request bodies). See record `40` §6/§7.

**ATF feedback updates (2026-12-27, record [`41`](41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md)):** O-1 now explicitly covers ATF-043/029/044 attendance pipeline, settlement-only actor provisioning and the reported zero-pending-vs-incomplete-lessons investigation; O-2 expands to record exact exception detail for IDs 12–18 (reference_code, safe_detail, summary, fingerprint, dates, occurrence, teacher/lesson/statement links, resolved history) plus whether previous resolved rows had snapshot capture or only closure, affected Lessons/finalisation/snapshots, and any evidenced relation to seven paid/enrolled students — no dismissal to clear warnings; O-5/O-8 additionally cover real Google Workspace/Meet co-host/organiser/access/recording capability evidence and the mandatory operational test matrix (ATF-045–052), retaining recording containment; O-9 retains Teacher-to-Subscriber incident audit without assuming password reset caused downgrade; O-10 adds **Q-9 reschedule acceptance**, **Q-10 Overview finance summary accounting semantics** and **Q-11 waiting-list 10% first-Term discount mechanics** as open decisions before policy-dependent implementation. ATF-031 DZN-STU-000035 read-only payment verification is added to Finance operator evidence. Registration adds **ORP-FIN-008** (P1 confirmed source-proven; ATF-002/003; `ORP-REM-044` proposed), updates current totals to **57 findings OPEN/unwaived (27 confirmed/30 potential; 18 P1/33 P2/6 P3)** plus 3 advisories, adds draft rules BR-018/BR-045/BR-056 (catalogue 48 rules) and keeps ATF verified/closed (initial registration 52 items later extended to **58** items, **1/58** verified/closed (ATF-053 verified/closed): PR #1409/#1412 deployed `main-6ba8f804`, post-deploy diagnostic `52111516570` SUCCESS, final protected test `52118646285` provider-accepted both templates with `provider_code: 0`/no 104/114, Administrator confirmed both SMS received, post-success report `52118743085` 0 candidates; ATF-054–058 gaps in record [`43`](43-ATF-054-058-NOTIFICATION-ADMIN-GAPS-20261227.md); see verification record [`44`](44-ATF-053-VERIFICATION-AND-OPERATOR-HANDOFF-20261227.md)). No new production shell/DB edit/secret read/restore/expenditure authority is granted.

**Minimal operator effort:** O-1/O-2/O-3/O-5/O-9 are the high-value actions; O-4 is only required if
a Support View is open; O-6/O-8 wait on separate approval; O-7 is primarily session/CI evidence
with a read-only operator diagnostic re-check.

## 3. Backup and restore assurance

### 3.1 WP-CLI `db export` failure and direct-dump fallback investigation

- Production deploy runs `51969220424` and `52029809986` logged **`WP-CLI db export was
  unavailable; the preflight backup used the direct dump fallback.`** The deploy script suppresses `wp db export` stderr, so
  the exact production host error was not captured; source/host runtime evidence points to
  WP-CLI's `db export` invoking `mysqldump` through Symfony Process, which requires `proc_open()`
  and can fail on hardened PHP CLI builds where `proc_open` is disabled. The host `proc_open`
  availability boolean is requested in O-5 to confirm or rule out this hypothesis; it is not yet
  independently observed on production.
- The fallback implementation in `production-deploy.sh` and `backup-point.sh` keeps WP-CLI as
  primary, then selects `mariadb-dump` (preferred) or `mysqldump`, reads WordPress DB credentials
  via `wp config get`, passes the password only through `MYSQL_PWD` (never argv/logs), and invokes
  `--add-drop-table --single-transaction --quick --default-character-set=utf8mb4` with explicit
  host/port/socket when present, then `--user=<user> <database>`. The backup pipeline enforces
  non-empty output, gzip integrity, SHA-256 sidecar + manifest binding, compressed size floor
  (`>=1024` bytes), and at least one `CREATE TABLE` statement.
- **Restore-point compatibility blocker resolved at code level (2026-12-27 second directive):** PR #1399 adds direct `mariadb-dump`/`mysqldump` export and `mariadb`/`mysql` import fallbacks to `restore-point.sh` (password only in `MYSQL_PWD`, fail-closed with no partial files, manifest/SHA/gzip/tar/schema/maintenance/smoke ordering unchanged), verified by `backup-rollback-contract.sh` offline byte-exact/fail-closed tests and a real MariaDB 11.4 runtime suite (`platform/runtime/bin/run-restore-point-fallback-runtime.sh`, port 18108) with simulated `proc_open`-disabled WP-CLI; required CI observed `Restore-point database fallback runtime: PASS`. PR #1400 adds the drill-only `--config-override` (isolated fresh DB credentials/fresh salts staged as wp-config before tree swap; requires `--allow-alt-root`; refused on canonical production root/source) so the isolated rehearsal does not put production credentials in the restored tree. Both PRs are merged/deployed per record `40` §1.1 and the revised tooling has been installed on the host by authorised run `52055322995` (artifact ID `17954690106`; `dzn-backup-point.sh` 18,145 bytes / `dzn-restore-point.sh` 29,179 bytes; first point `20261227T041441Z` used `DB_EXPORT=direct-fallback`); O-5 DB-client/`proc_open` inventory remains required to confirm exact host availability. Actual isolated restore is still not executed and recovery readiness remains **UNVERIFIED** until Option B rehearsal succeeds (record `40` §3.2).
- **Executable verification added (PR #1395):** `deployment/qa/backup-rollback-contract.sh` now
  simulates WP-CLI `db export` failure and a deterministic `mariadb-dump` double that rejects a
  wrong `MYSQL_PWD` or password in argv. It proves for both `backup-point.sh` and extracted
  `production-deploy.sh::export_database()`: fallback is selected after WP-CLI failure; required
  flags/host/port/user/database are passed; no password leaks; decompressed `database.sql.gz`
  bytes and SHA-256 exactly match the dump (including final row, no truncation); sidecar and
  manifest bind the archive; `ROLLBACK_POINT=ok`/`DB_EXPORT=direct-fallback` and documented deploy
  notice appear. It also copies the fallback point into a fresh fixture and proves
  `restore-point.sh --confirm RESTORE` accepts it and `db import -` receives exactly the fallback
  dump byte count.
- **Verified vs not verified:** offline byte-exact integrity, manifest/sidecar proof, gzip/SHA
  checks and restore-pipeline consumption are proven. An actual MariaDB server import into an
  isolated environment (DDL/DML parity, triggers, table data completeness, WordPress runtime boot
  against restored DB) is **not yet executed**; recovery readiness remains **UNVERIFIED** until the
  isolated restore rehearsal in §3.3 succeeds. No claim of full recovery readiness is made here.

### 3.2 `intro_obligation` rollback compatibility guard (PR #1394)

- PR #1390 introduced `intro_obligation` rows in `dzn_payment_provider_objects` for verified intro
  payment/refund attribution. Pre-#1390 releases do not include `'intro_obligation'` in
  `PaymentExecutionRule::CANONICAL_KINDS` and reject such rows as `payment_provider_object_corrupt`
  in read paths (e.g., `PaymentProviderReadService::objects()`). Plain code revert over a database
  containing those rows is therefore **not safe**.
- PR #1394 guards both automatic rollback paths (`production-deploy.sh` failed-deploy restore and
  `production-auto-rollback.sh`): if the previous release's `PaymentExecutionRule.php` lacks
  `'intro_obligation'`, the scripts query `COUNT(*)` in `dzn_payment_provider_objects WHERE
  canonical_kind='intro_obligation'` via `wp --skip-plugins --skip-themes eval` and refuse rollback
  with `forward-fix required` when any rows exist **or when the count cannot be read** (invalid
  output/failed query fails closed). Auto-rollback refusal leaves maintenance mode active, does not swap files, does not append rollback history and releases the lock. The deploy `on_exit` refusal never restores previous-release files; on a partial swap it completes staged new-release files into missing live paths for forward-fix (or preserves staged/upload recovery sources with an explicit failure message when completion cannot finish), keeps maintenance active, appends no rollback history and releases the lock.
- The read-only production diagnostic adds `rollback_compatibility`
  (`intro_obligation_mapping_count`, `pre_1390_code_compatible`, guard description, fail-closed
  `read_status`) so an operator/session can inspect compatibility before choosing a rollback path.
- **Tested recovery procedure (documented in `docs/BACKUP-ROLLBACK-RUNBOOK.md` §2.1):** keep
  maintenance active; do not delete mapping rows or restore a database blindly; forward-fix by
  deploying reviewed `main` that retains `intro_obligation` support through canonical `Deploy
  production` (preferred). Only if a pre-#1390 restore is unavoidable, use the full paired restore
  procedure from a pre-mapping point (`restore-point.sh --dry-run`, then `--confirm RESTORE`),
  accepting the documented data-loss window; never mix pre-#1390 code with a database containing
  `intro_obligation` rows. PR #1394's contract tests extract and execute the helper functions
  (new/old release detection, 0/3 counts, unreadable/invalid count) and run disposable end-to-end
  auto-rollback refusal scenarios.
- **Operational verification:** PR #1394 is deployed in `main-52bedf21005e`; diagnostic run
  `52030146768` observed `rollback_compatibility` `intro_obligation_mapping_count=0`,
  `pre_1390_code_compatible=true`, read ok. During the 2026-12-27 runner-403 incident (§1.1), the
  deployed automatic rollback path ran against production: previous build `main-18c6e0be30a0` (which
  supports `intro_obligation`) passed the compatibility guard and auto-rollback succeeded,
  restoring the previous build, keeping database unchanged and deactivating maintenance.

### 3.3 Isolated production-representative environment and restore rehearsal proposal

**Status (2026-12-27 second directive):** **Option B (disposable isolated VM) approved with a
maximum proposed expenditure of US$25.** No provider, resource, credential, environment, transfer
or expenditure has been committed yet; the provider/cost/resources/isolation/credential-removal/
destruction confirmation package is in record `40` §3.2 and must be signed off before provisioning.
Never restore over production; restore stays operator-only.

**Resource requirements and credential/isolation reality (all options):** Linux host/container
with production-parity PHP/WP-CLI (production CLI is PHP 8.1.34; repo images use PHP 8.3 — record
which is used and test the production-parity path), MariaDB 11.4, `wp`, `gzip`, `tar`, `curl`, PHP
CLI, SHA-256 utility, DB client binaries (`mariadb`/`mysql`/`mariadb-dump`/`mysqldump` — verify
presence because `restore-point.sh` uses WP-CLI `db export`/`wp db import -` as primary with direct `mariadb-dump`/`mysqldump`/`mariadb`/`mysql` fallbacks (PR #1399); verify binaries for production-parity/fallback testing),
~2 vCPU / 4 GB RAM / 40 GB free disk (2× site tree + DB pre-restore export headroom), loopback HTTP
port for smoke; optional temporary HTTPS domain only if browser TLS verification is needed. **The
rollback point's `public_html.tar.gz` contains production `wp-config.php` (live DB credentials and
salts), and the DB dump may contain encrypted provider settings.** The isolated target must therefore
be treated as containing live secret material: restrict operator access, never expose publicly,
block all egress (firewall/network policy) to the production DB host and production provider
endpoints, use provider doubles/disabled outbound for provider checks, and destroy the target and
temporary copies after rehearsal. The drill-only **`--config-override`** control is now merged
(PR #1400): it requires `--allow-alt-root`, refuses the canonical production root and overrides
inside the production tree, and stages the isolated absolute regular non-symlink PHP config mode
`0600` before the tree moves, so the restored tree never uses production `wp-config.php`
credentials. The archive top-level directory is `public_html`, so the isolated
`DZN_BACKUP_WP_ROOT` **must end in `/public_html`** (for example
`/srv/dzn-isolated/site/public_html`); `/srv/dzn-isolated/wordpress` fails the archive tree
check (`restore-point.sh` extracts under `$stage/$(basename "$DZN_ROOT")` and requires
`wp-config.php`/`wp-load.php` there, not a manifest comparison). The live alt-root config must target the isolated DB with fresh salts;
run the loopback web server as the same user as the tree owner (staged config is `0600`); prove
default-deny egress before staging the point. `WP_ENVIRONMENT_TYPE=production` is set **only
inside the disposable target** because `restore-point.sh` requires it; `--allow-alt-root` is
mandatory for non-canonical root; `DZN_RESTORE_SMOKE_URL` must point only to the isolated loopback
target (never production).

**Options / cost envelope (planning estimates only; actual quote and Administrator approval required
before provisioning):**

| Option | Resources | Estimated cost | Pros / caveats | Recommendation |
|---|---|---|---|---|
| **A — Operator workstation disposable Docker/Colima stack** | Existing workstation + repo Docker images (`mariadb:11.4`, `wordpress:php8.3-apache`, `wordpress:cli-php8.3`), ~15 GB disk; local-only network | **US$0** incremental cloud spend (uses operator machine/electricity/disk) | Lowest cost; requires Docker/Colima; restored point contains live production `wp-config.php` credentials/salts and possibly provider settings, so workstation handling needs explicit Administrator acceptance and strict egress blocking/destruction, or a reviewed config-override capability; not separate-host network isolation proof | **Only with explicit Administrator live-secret handling acceptance**; otherwise prefer Option B/C |
| **B — Small disposable cloud VM** | 1 small Linux VM (2 vCPU/4 GB/40 GB SSD), Docker containers, operator-only ingress/firewall, destroyed after rehearsal | Planning ceiling **≤ US$25 one-off** (typical small VM compute ~US$0.05–0.15/hr × 4–8 h plus disk/IP/egress; provider rates vary) | Independent host/network isolation; requires approval, temporary credentials/account and teardown; exact quote needed before spend | Use if Option A unavailable; cap spend at approved ceiling, no long-lived resources |
| **C — Existing isolated staging project/host** | Owner-provided separate hosting project/account with separate DB/domain | Negotiated/zero incremental if already owned | No new purchase, but must prove no shared production DB/secrets/provider accounts; may require temporary DNS/TLS | Acceptable only if isolation is evidenced |

**Procedure (after approval; isolated target only):**

1. Select one verified production rollback point via operator read-only backup inventory (never copy
   raw export into chat); record point name/build/schema and verify manifest/sidecars/SHA/gzip/tar
   before transfer. Transfer encrypted archive(s) only to the isolated target.
2. Provision isolated stack with production-parity WP/WP-CLI/DB versions, isolated DB/user, full
   egress block to production DB/provider endpoints (or reviewed config-override capability), and
   provider doubles/disabled outbound; record exact image/build SHAs, DB-client/`proc_open` parity,
   credential/secret containment and provider-isolation configuration. Document that the point
   contains production `wp-config.php`/provider settings and how access/destruction is controlled.
3. Place the point under isolated `DZN_BACKUP_ROOT/points/<UTC>/` with manifest/sidecars/archives;
   prepare isolated `DZN_BACKUP_WP_ROOT=/srv/dzn-isolated/site/public_html` (must end in
   `/public_html` because the backup archive top-level directory is `public_html` and restore-point extracts/requires `$stage/$(basename "$DZN_ROOT")` with `wp-config.php`/`wp-load.php`, not a manifest comparison; see record `45` §4.5) and the isolated absolute regular
   non-symlink config at `/srv/dzn-isolated/site/isolated-wp-config.php`. Inside the isolated
   target only:
   ```
   export WP_ENVIRONMENT_TYPE=production
   export DZN_BACKUP_ROOT=/srv/dzn-isolated/backups
   export DZN_BACKUP_WP_ROOT=/srv/dzn-isolated/site/public_html
   export DZN_RESTORE_SMOKE_URL=http://127.0.0.1:8080
   bash deployment/qa/restore-point.sh --dry-run --allow-alt-root --config-override /srv/dzn-isolated/site/isolated-wp-config.php --confirm RESTORE
   bash deployment/qa/restore-point.sh --allow-alt-root --config-override /srv/dzn-isolated/site/isolated-wp-config.php --confirm RESTORE
   ```
   Never run these against the production host/root or with the production smoke URL. The
   runbook §6 and record `45` carry the same corrected executable procedure.
4. Verify: `VERIFY=ok`/`RESTORE=ok` (or record the exact `restore-point.sh` failure and stop);
   manifest build/schema equals restored app/schema option and completed-migration markers; DB
   import succeeded with expected table count/CREATE TABLE check; WordPress boots and site/portal
   read paths work; representative synthetic admin/teacher/student accounts (or restored synthetic
   fixtures) can authenticate and exercise representative read/workflow paths; payment/webhook/
   provider interactions refuse or hit provider doubles only; no external
   email/SMS/WhatsApp/Stripe/Google/Meet/LiveKit call (verify logs/outbox/network); confirm actual
   credential/network isolation controls (not assumed); recording containment/cutover defaults
   remain safe. Also prove the production-parity WP-CLI `db export`/`db import` path or restore
   fallback works — a PHP 8.3-only rehearsal that hides the production PHP 8.1/proc_open limitation
   is not recovery-readiness evidence.
5. Measure and record **RPO** (point creation time vs simulated incident time; newest backup age)
   and **RTO** (start of restore to verified smoke) with timestamps for pre-restore export, DB
   import, file swap, cache flush, smoke and verification.
6. Capture sanitized evidence only (point metadata/checksums, restore output lines, smoke booleans,
   table counts, timings, provider-isolation checks; no raw data/passwords). Tear down isolated
   target, remove temporary credentials/data, confirm destruction, and have operator record
   date/build/RPO/RTO/results. Recovery readiness becomes evidenced only after this succeeds; until
   then it remains **UNVERIFIED**.

## 4. Financial and remaining findings assessment

### 4.1 `ORP-FIN-006` / `ORP-REM-039` severity and exposure assessment

- **Path confirmed by source:** `PostIntroActivationService::activate()` holds the per-Student
  `PostIntroBookingLock` (MySQL `GET_LOCK`) across its closure. Inside that closure,
  `CanonicalEnrolmentLifecycleService::activate()` commits the Enrolment state change to `current`
  in its own transaction (`CanonicalEnrolmentLifecycleRepository::commit()`), then activation calls
  `CommercialCapacityService::handoffFromEntitlement()` and Term funding/binding/lesson creation in
  later authorities/transactions. If the process dies/loses its MySQL connection/fatals after the
  Enrolment activation commit but before capacity handoff/Term creation, the booking lock releases.
  A cancellation then acquires the Student lock, closes the continuation/preparation and records a
  `booking_closed_after_payment` finance exception, while the Enrolment remains `current` with no
  Term. A later activation retry exits early at the closed-continuation guard
  (`continuation_closed`), so normal retry cannot repair the stranded `current` Enrolment.
- **Exposure assessment:** likelihood is **low** in normal operation — the activation closure is
  local DB work with no external provider call, is serialized by the Student lock, and provider
  calendar projection runs after the canonical work. It requires an abrupt crash/connection
  loss/fatal/timeout precisely between separate committed authorities. Impact if it occurs is
  **high** (captured money, an active `current` Enrolment without Term/lessons, no normal retry,
  learner/financial mismatch needing operator/finance repair). Production diagnostic run
  `52030146768` shows 3 `preparation_states.exception`, 3 failed activation jobs (all
  `meet_calendar_conference_mismatch`, newest 2026-12-11 — a provider/projection failure class, not
  proof of FIN-006 stranding), 7 activated preparations and no stranded-enrolment evidence captured;
  absence of evidence does not close the path.
- **Recommendation (first-pass assessment; subsequently implemented by PR #1401 — see Remediation update below, finding reclassified CONFIRMED_DEFECT, `ORP-REM-039` MERGED_PENDING_DEPLOY_VERIFICATION):** keep `ORP-FIN-006` **P1 / OPEN** (potential risk at first-pass assessment) and `ORP-REM-039`
  **PROPOSED**; implement a scoped follow-up with a two-connection/lock-release runtime test:
  cancellation (or a recovery seam invoked on closure/retry) must detect a provably partial
  activation (`current` Enrolment with this case/preparation, no applicable Term/assignment/lessons)
  and either close the Enrolment through `CanonicalEnrolmentLifecycleService::close()` under the
  system actor while retaining the Finance exception/recovery path, or refuse closure in a
  recoverable state until activation reconciliation completes. Reject any path that creates a Term
  after booking cancellation or silently drops the payment exception. Verify no stranded current
  Enrolment, no duplicate enrolment/Term/lessons, and finance exception preserved on retry.

- **Remediation update (2026-12-27 second directive):** PR #1401 reproduced the failure before
  fixing it (CI run `52048504594` failed `FIN-006 Z1` leaving Enrolment `current` with zero
  Terms/Lessons/Assignments/close events) and implemented cancellation-time reconciliation through
  canonical authorities (`closeWithinTransaction`, `releaseClaimWithinTransaction`, new
  `PostIntroPartialActivationReconciler` with identity-root-first canonical lock order;
  `IntroLessonLifecycleService` locks linked identity root before Teacher root). A provably partial
  `current` Enrolment (zero Terms/Lessons/Assignments, matching Student/Course, committed
  purchase/entitlement) is closed with any active unbound capacity claim released inside the
  cancellation transaction under the system actor; Finance `booking_closed_after_payment` stays
  visible with `partial_activation=` detail; ambiguous academic/capacity state is never silently
  closed and adds `partial_activation_reconciliation_required`. Runtime Z1/Z2/Z3 (interruption,
  second-connection lock release, replay/retry, handoff claim release, ambiguous Term state) and
  contract pass exact-head CI; temporary DeepSeek review cycle 2 APPROVED `84430875` (not GPT-6.2
  approval). **Finding remains OPEN/unwaived** pending formal/cross-model verification;
  `ORP-REM-039` is `MERGED_PENDING_DEPLOY_VERIFICATION` with remediation deployed in
  `main-c5b99bd6bfa0` (record `40` §4).

### 4.2 PR #1391 `ExceptionService` persistence advisories (registered, not expanded)

Registered as non-finding advisories in `08-AUDIT-FINDINGS.md` §3.1 (57 findings unchanged):

- **`ORP-FIN-ADV-001` (P3/ADVISORY)** — `IntroPaymentService::recordLifecycleProviderEvent()` still
  swallows `ExceptionService::recordTrusted()` failure after commit. Evidence row is already
  committed (`intro_payment_events` observed/accepted), no money state mutation, and provider
  redelivery retries the same fingerprinted exception write via the existing-event branch. Residual
  risk is operator visibility if no redelivery occurs.
- **`ORP-FIN-ADV-002` (P3/ADVISORY)** — `recordChargebackContradiction()` still swallows exception
  persistence failure and is not recomputed on existing-event replay, so a transient failure can
  leave contradictory same-dispute evidence rows without the operator-facing finance exception.
  Evidence rows are durable; no money movement occurs on this path.
- **Disposition:** do not expand PR #1391 corrective scope; keep both advisories OPEN and schedule a
  small follow-up under Finance-exception durability (shared retryable post-commit exception path +
  replays + unit fault injection) when prioritizing Phase 2 coverage allows.

### 4.3 Production financial state

Diagnostic run `52030146768` (build `main-52bedf21005e`) observed zero refund/chargeback evidence,
zero commercial exceptions/reconciliation-pending/legacy unmarked chargebacks, valid reconciliation
cursor keys (`legacy`, `orphan`, `deferred`, `pending`, `unmatched`, `restored_review`), and the 7
`snapshot_missing_for_lesson` Finance exceptions (operator action O-2; same aggregate counts as
run `51970710420`). `ORP-FIN-004/005/007` remediations are deployed in `main-52bedf21005e`; findings
remain OPEN pending formal/cross-model verification. At the first-pass baseline `ORP-FIN-006` was the only proposed finance remediation (`ORP-REM-039`); it was subsequently remediated by PR #1401 merged/deployed per record `40` §4 (finding reclassified CONFIRMED_DEFECT, remains OPEN/unwaived pending formal verification).

## 5. Teacher role integrity investigation (Masoud Fatolahi incident)

- **Incident report:** Administrator reported password recovery followed by
  «اطلاعات مدرس در دسترس نیست»; WordPress role observed as `subscriber`; manual Teacher role
  restore fixed access; cause unknown. No assumption is made that password recovery caused the
  downgrade.
- **Source mapping completed (read-only):** repository password reset route (`theme/inc/routes.php`)
  calls only WordPress `retrieve_password()`, `check_password_reset_key()`, `reset_password()` and
  contains no role/capability/user-meta mutation; no `after_password_reset`/`profile_update`/
  role-hook in `platform/src` or `theme/inc` mutates roles. Platform `dzn_teacher` role removals
  are allowlisted to `TeacherOnboardingLifecycleService::removeTeacherSpecificAccess()` (onboarding
  reset/unlink, audited `teacher_onboarding.*`), `PrincipalInvitationService::offboard()`
  (audited `teacher_principal.offboarded`) and `TeacherLifecycleService::archive()` (audited
  `teacher.archived`); all remove the role after commit and leave unrelated roles untouched
  (`subscriber` remains if present). Role grants happen post-commit in
  `PrincipalInvitationService::linkExistingPrincipal()` and the invitation claim controller (their
  link/claim audit events exist), and in migration 093 backfill (fail-closed verification/marker
  only, no audit event); none records the `add_role` outcome itself, so a post-commit failure could
  leave an active principal link with only the default `subscriber` role. Native WordPress role edits, external plugins/WP-CLI/profile hooks are
  not audited by the repository.
- **Conclusion so far:** existing platform audit evidence can show whether a lifecycle action
  (`reset`, `offboard`, `archive`, link/claim) occurred near the incident; it cannot prove the
  password reset caused the downgrade. The incident cause remains unconfirmed pending operator
  audit evidence (O-9).
- **Implemented coverage (PR #1392):** sanitized aggregate `teacher_role_integrity` in the
  read-only production diagnostic (active Teacher principal count, present/missing `dzn_teacher`
  counts, role-state buckets incl. `missing_teacher_role_subscriber`, 30-day role lifecycle audit
  event counts, explicit `native_wordpress_role_edit_audit=unavailable` scope, fail-closed
  `read_status`); Support View `Teacher access | Teacher role integrity` aggregate row with no
  names/contact data and failure honesty; `teacher-role-integrity-contract.php` in `PHP source
  contracts` locking password-reset role immutability, hook absence, removal allowlist/audit
  obligations and diagnostic/Support View fields; release-diagnostic unit/contract and diagnostics
  unit coverage extended. Advisory `ORP-SEC-ADV-001` records the investigation and post-commit
  role-grant audit gap (non-finding).
- **Post-deploy production observation (diagnostic run `52030146768`, build
  `main-52bedf21005e`):** 11 active Teacher principals, `dzn_teacher` present 11 / missing 0
  (teacher-only 1, teacher+subscriber 9, teacher+other 1, missing-subscriber 0); 30-day platform
  role lifecycle events: `teacher_onboarding.reset` 1 and `teacher_onboarding.access_unlinked` 1
  (newest 2026-12-05), `teacher_principal.claim_finalized` 7 (newest 2026-12-14),
  `teacher.archived` 2 (newest 2026-12-02). No currently missing Teacher role, but aggregate counts
  cannot identify the historical cause or actor for the incident; per-record audit/host log evidence
  remains O-9. Diagnostic also states `native_wordpress_role_edit_audit=unavailable`.

## 6. SSH reliability investigation

**2026-12-28 full-history consolidation (authoritative tables/details in record `45` §3.2):**

- **Deploy history:** 811 `Deploy production` runs (`2026-10-05` → `2026-12-28`): 539 success, 261 failure, 11 cancelled. The 261 failures classify as **97 pre-connect SSH** (95 `ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out`, 1 `kex_exchange_identification` reset on run `52207914522`, 1 `scp: Connection closed` without SSH error on run `37412875527`), **29 remote execution failures** (19 post-commit smoke failures; 10 remote deployment-step failures such as migration verification, `proc_open()`-disabled WP-CLI on 2026-11-22, package checksum mismatch, maintenance already active), and **135 pre-deploy gate/config/tooling failures** (92 no successful main PR gate, 31 SHA not current main, 4 invalid SHA input, 1 missing SSH secret, 7 source-gate CI/tooling). No SSH authentication or host-key failures were found.
- **Diagnostic history:** 97 runs = 82 success, 15 failure: 13 pre-connect port-22 timeouts + 2 stale-SHA validation failures; **zero** remote execution failures.
- **Failure pattern/destination:** all logs resolve `cp119.hosting-cloud.net` to `103.119.110.199`; unique SSH error lines are the connect timeout, one banner-stage reset (`Connection reset by 103.119.110.199 port 22`), and the single `scp: Connection closed`. Predominantly TCP connect timeout before auth/banner, with successful runs interleaved before/after; consistent with intermittent host/edge firewall, connection rate limiting (fail2ban/CSF/cpHulk/Imunify/WAF), sshd accept-queue limits or network-path loss, not SSH key/host-key/config defect. Host-side logs are required to confirm.
- **2026-12-28 recovery:** blocked deploy attempts `52207914522` (02:13Z reset), `52208068494` (02:15Z timeout) and `52208469653` (02:18Z timeout) all failed pre-remote with no production mutation. After local TCP port-22 connect succeeded at `02:47:56Z`, read-only diagnostic `52212142293` succeeded from GitHub Actions (`02:48:11Z`–`02:48:38Z`), canonical deploy `52212284036` succeeded (`02:49:22Z`–`02:52:52Z`), and post-deploy diagnostic `52212892845` succeeded (`02:54:29Z`). Deploy is now **main-5e8d111e8939**; no production blocker remains.
- **Operating rule/actionable hosting escalation:** do not blind-retry deployments. Use one bounded read-only diagnostic probe (existing single pre-connect retry) to test GitHub-runner connectivity, and dispatch canonical deploy only after a successful diagnostic and when no deploy is queued/running. If timeouts recur, provide hosting provider exact timestamps/run IDs, `cp119.hosting-cloud.net` (`103.119.110.199`) port 22, and error lines from record `45` §3.2, and request firewall/IDS/rate-limit/sshd accept-queue/network-path inspection plus source-IP capture for a failed GitHub Actions connection; GitHub publishes hosted-runner egress ranges via `api.github.com/meta` (`actions`), but do not broad-allowlist or weaken `StrictHostKeyChecking yes`/`BatchMode yes`/firewall controls. Existing `ConnectTimeout 20`/`ServerAliveInterval 15`/`ServerAliveCountMax 3` remain unchanged.

## 7. Notification and classroom operational verification tracker

| Area | Latest evidence (diagnostic run `52098069788` on previous build `main-fb578857dc1d`; prior run `52055260794`/`52030146768` values noted as historical) | Still required before verification/cutover | Status |
|---|---|---|---|
| Notification rule engine | Cutover option absent/off (`cutover_enabled_count=0`, 0 rule definitions/versions); 12 rule events processed (prior run 11); zero pending/overdue/retry/suppressed deliveries; canonical queue/outbox/attempt/delivery/suppression empty; both dispatch workers scheduled/healthy with recent successes | Controlled provider test to explicitly authorised academy test recipients only; recipient-resolution proof; actual handoff/provider receipt vs delivered-state reconciliation; terminal failure/recovery/retry scenario; inspect logs; then Administrator decision on cutover (currently off) | **CONTAINMENT ACTIVE**; healthy heartbeats/empty queues are not verification proof |
| Notification transports/providers | Diagnostic provider readiness is `partial_isolated_bootstrap` by design (credential decryption not executed in isolated diagnostic); configuration presence booleans true for SMS.ir/WhatsApp/Google; historic provider message/webhook aggregates only (Meta sent 11; Telnyx historic delivered/failed/sent) | O-8 controlled test with allowlisted recipients and sanitized receipt/status output; confirm no unintended student/teacher sends; failure/retry recovery | **PENDING AUTHORISATION** |
| Provider integration isolated runtime test | PR #1393 merged `8d89d734`, deployed in `main-fb578857dc1d`; fixes stale `privateExtendedProperties` assertion and runs full `phase-2a2v-isolated-runtime.php` (272 assertions) in required `PHP source contracts`; CI 27/27 | Keep CI coverage; no real provider call claimed by this test | **FIXED/DEPLOYED** |
| Classroom recording containment | `policy=consent_first`, `provider_control_verified=false`; upcoming 65 lessons/bookings all `disabled` (0 configured; prior run 64); active classrooms 25 configured / 69 disabled / 16 other / 0 reconciliation_failed (prior run 68 disabled); recent events 12 blocked `meet_calendar_conference_mismatch`, 12 spaces created, 10 access converged | Real-provider read-back/OFF convergence verification (ORP-CLS-003) after approved test scenario; retention/legal Q-3 decision; keep containment active until verified | **CONTAINMENT ACTIVE** |
| Meet attendance actors | Provider-evidence actor configured true; settlement actor false; pending settlements 0; structural check observed | Operator action O-1 then read-only diagnostic re-check | **PENDING OPERATOR** |
| Meet capture legacy failures | 3 failed activation jobs and 1 failed calendar job are historical `meet_calendar_conference_mismatch` (newest Dec 11/12); no new failures observed | O-3 confirm history vs active; controlled eligible retry only | **HISTORICAL / PENDING OPERATOR CONFIRMATION** |

**Controlled notification verification acceptance checklist (O-8, after authorisation):** (1) saved
destinations contain only approved academy-owned test contacts; invalid destinations are rejected
before any test attempt/history row and cannot be used as a failure injection; (2) test-panel sends
use the saved destination directly via channel adapters (no recipient resolver and no canonical
outbox/delivery row), and test history records hand-off state/reason plus
`provider_reference_present` only; (3) provider-side delivery-state evidence
(`delivered`/`failed`/unknown) must be obtained from provider dashboard/webhooks separately from
test-panel history; (4) controlled failure/retry recovery cannot be demonstrated by the test panel
alone (retry uses a fresh key and may duplicate on uncertain hand-off; disabling a provider affects
legacy sends) and requires a separately approved canonical-pipeline/provider-double test path; (5)
test history/audit/log evidence is sanitized (no bodies/contact values); (6) rule-engine cutover
remains off/default and recording containment active throughout. Passing test-panel sends prove only
hand-off for those test sends; wider operational verification/cutover remains an explicit
Administrator decision and failure-recovery proof remains blocked until an approved controlled path
exists.

## 8. Phase 2 coverage progress and plain-language policy decisions

### 8.1 Measurable coverage update (detail in `37`)

- Catalogue baseline remains **6 domains / 48 business rules / 13 workflow families / 82 workflows /
  7 state machines / 30 invariants / 15 mandatory failure scenarios**. Invariants independently
  verified against ORP definition remain **0/30**; failure scenarios with evidence remain **2/15** (FS-02 implemented/deployed pending formal verification; FS-15 partial; others not yet executed as ORP scenarios; FS-03 has partial runtime evidence from PR #1401). Findings remain **57 OPEN/unwaived**; advisories **3**.
- **New Phase 2/assurance coverage added this pass:** (1) identity/account authority slice: Teacher
  role lifecycle writer inventory, password-reset immutability contract, Support View + release
  diagnostic role-drift observability (PR #1392; incident remains under investigation); (2)
  finance/enrolment: FIN-006 partial-activation/cancellation exposure assessment and tested rollback
  compatibility guard for `intro_obligation` mappings (PR #1394); (3) operational/change assurance:
  direct-dump fallback executable integrity/restore-consumption tests (PR #1395), SSH timeout
  frequency/impact/recovery analysis, isolated restore rehearsal resource/cost proposal; (4)
  notification/classroom verification tracker and provider isolated runtime fixture resolution
  (PR #1393). This is measurable progress in assurance and identity/operations slices, but does not
  complete the remaining unreviewed rule/workflow families or close findings.
- **Remaining Phase 2 work (not yet deep-audited/verified):** booking/scheduling offer-expiry/
  decline/re-offer/priority/hold/waiting-list/DST seams; remaining direct-term/instalment/legacy
  import/promotion/cashbook/statement reconciliation flows and provider-side Stripe reconciliation;
  notification provider handoff/delivery/retry/dead-letter/cutover conditions; classroom/attendance
  full state machine, default completion/reorganization, recording retention/legal hold/playback
  authorization; account/identity Support View/session containment, delegated access, privileged
  correction audit, purge/delete/repair workflow authorization; configuration centre publish/
  restore/effective-date/delegates; RCA/deploy/rollback/backup host verification; remaining
  state machines (5 partial, 0 fully independently verified) and invariant executable checks;
  Q-3/Q-4/Q-5/Q-6 decisions below; formal Phase 2 gate not yet submittable.

- **2026-12-27 second directive update:** restore compatibility (PR #1399/#1400), ORP-FIN-006
  remediation+runtime evidence (PR #1401), bounded SSH/read-only retry (PR #1402), policy Q-3..Q-6
  directions mapped Option A with residual legal/SLA specifics escalated, and the clear
  remaining-work denominator (record `40` §8) are added. Invariants independently verified remain
  **0/30**; failure scenarios **2/15 with evidence** (FS-02 implemented/deployed pending formal verification; FS-15 partial) + **FS-03 partial** (PR #1401 runtime evidence);
  all 57 findings OPEN/unwaived + 3 advisories; actual isolated restore rehearsal (Option B
  approved ≤US$25) is **not executed**; formal Phase 2 gate remains not submitted/not ready.

### 8.2 Q-3 / Q-4 / Q-5 / Q-6 plain-language decision brief (Administrator)

**Q-3 — Recording consent, retention, guardian/minor consent, AI processing and international storage.**
Plain language: What may we record/keep/analyse, for how long, where, and what consent is required
for adults vs minors? Current technical containment keeps recording/transcription disabled
(`provider_control_verified=false`, upcoming 65 all disabled in current run `52055260794`; prior run 64); legal drafts are unpublished and
retention copy conflicts (10 vs 25 years; `ORP-GOV-004`).
- **Option A (recommended):** Keep recording/transcription disabled until owner/legal approves a
  single retention schedule per category (recording, transcript, metadata, legal hold, backups),
  guardian consent + age threshold/verification for minors, and clear AI-processing disclosure
  (no undisclosed AI analysis beyond core transcription); store only in approved region/provider
  with data-processing terms and no international transfer without explicit policy disclosure;
  publish consistent privacy/cookie/recording pages first. After approval, enable only explicit
  consent-first recordings (adults; minors per approved guardian rule) with automatic retention
  deletion and auditable withdrawal.
- **Option B:** Enable recording now under existing consent-first technical controls for adults
  only, while disabling minors/guardian playback until separately approved; publish interim copy
  after legal review and adopt retention schedule later. Faster feature availability but carries
  unresolved legal/retention and AI/international-storage risk.
- **Option C:** Keep recordings disabled indefinitely and remove/retire recording feature claims
  from public copy/portals until a future policy decision. Lowest legal risk, simplest operation,
  but abandons planned recording functionality.
- **Decision needed:** Choose A/B/C and provide legal-approved retention periods, minor age/guardian
  rule, AI-processing scope and storage region(s).
- **2026-12-27 Administrator direction (mapped Option A principles, record `40` §2):** maintain
  affirmative purpose-specific recording consent, enforceable withdrawal, current guardian
  authority and separate optional AI/research consent; retention periods, international storage and
  legal publication remain subject to applicable legal/privacy review; keep recording containment
  active until provider controls are verified. Residual specifics (period durations, minor age/
  guardian verification, storage region, AI scope, publication) are escalated, not inferred.

**Q-4 — Which no-match referrals auto-retire to waiting list vs remain manual.**
Plain language: When no Teacher can be offered, should the request automatically move to the
waiting list or wait for staff to handle it? Current code auto-retires only
`terminal_offer_window_closed` (sends the no-match WhatsApp notice ~3h before requested time, idempotent
ledger, reactivation via fresh requested time); `no_viable_teacher`, `candidates_exhausted`,
`teacher_became_unavailable`, `requested_time_inside_lead_time` and
`legacy_delivery_requires_review` stay manual.
- **Option A (recommended):** Keep the current split — only time-window exhaustion auto-retires;
  all other no-match reasons stay manual so staff can resolve eligibility/data/teacher issues and
  avoid silently parking requests waiting for human intervention.
- **Option B:** Auto-retire all `no_viable_teacher`/`candidates_exhausted` too (leaving only data/
  legacy issues manual), with reason-specific notice copy; reduces manual queue but risks hiding
  fixable supply/eligibility issues.
- **Option C:** Make all no-match referrals manual, including terminal window closure; maximum staff
  control but risks missed student notice/timing unless staff SLA is guaranteed.
- **Decision needed:** Confirm which referral reason codes (if any) should be added to/removed from
  auto-retire.
- **2026-12-27 Administrator direction (Option A, record `40` §2):** retain the current automatic
  retirement vs manual no-match referral split, subject to documented eligibility, auditability and
  protection against silent loss of student requests; no additional reason code is approved for
  auto-retirement.

**Q-5 — Inbox placement and provider escalation expectations for email, WhatsApp and SMS failures.**
Plain language: When a message fails or lands in spam, how quickly must it be noticed, who escalates
and what evidence counts? Existing evidence is a one-time 2026-12-17 operator observation (email
inbox not spam, WhatsApp received, SMS.ir received) plus provider webhook/delivery history
(Telnyx historic delivered/failed, Meta sent); no continuous mailbox monitoring exists.
- **Option A (recommended):** Tiered operational expectation: provider/delivery-state webhooks are
  the primary signal; booking/payment/teacher-critical notifications escalate after a terminal
  failure or bounded retry exhaustion (existing retry policy) and when handoff stays unknown beyond
  the delivery window; non-critical/reminder failures appear in a daily aggregate; operator performs
  a periodic (e.g., monthly) inbox-placement spot check to the approved academy test address and
  reports provider dashboard/health status; no mass resends — recover through bounded retry/
  authorised resend to eligible recipients only.
- **Option B:** Manual inbox check only before major releases/critical sends; simpler but delays
  failure discovery and can miss student-facing failures between checks.
- **Option C:** Build continuous mailbox/inbox-placement monitoring (dedicated mailbox integration
  with automated provider probing); strongest assurance but adds cost/credentials/maintenance and
  provider-side complexity.
- **Decision needed:** Choose A/B/C; define failure thresholds/SLA, escalation owner and periodic
  inbox-check cadence; authorise O-8 test recipient(s).
- **2026-12-27 Administrator direction (mapped Option A, record `40` §2):** tiered notification
  assurance using provider hand-off evidence, provider delivery webhooks where supported, bounded
  retries, visible unresolved failures and periodic controlled inbox-placement testing; never
  represent provider acceptance as confirmed delivery or inbox placement. Exact thresholds/SLA,
  escalation owner, test cadence and approved O-8 test recipient(s) remain escalated/authorisation
  dependent.

**Q-6 — Freeze exceptions and change classes mapped to RCA-1/RCA-2/RCA-3.**
Plain language: While the audit freeze is active, which changes are allowed without a special
exception and which need explicit Administrator approval? Current repository policy: RCA-1
operational config via Configuration Centre (no code deploy), RCA-2 narrow safe CSS/raster
presentation allowlist (trusted fast-track), RCA-3 everything else with full gate/review.
- **Option A (recommended):** Keep RCA-1/RCA-2/RCA-3 definitions authoritative and map freeze as:
  RCA-1 operational configuration changes via Configuration Centre are allowed (audited
  draft→preview→publish, no code deploy); RCA-2 presentation allowlist is allowed only for
  correcting existing visual defects (no new feature behaviour; still through trusted fast-track
  checks); RCA-3 is frozen for feature development and requires a logged scoped Administrator
  exception for security, availability, data-integrity, financial or urgent corrective defects
  (risk, tests, rollback and exact-head CI/review recorded).
- **Option B:** Freeze everything including RCA-1/RCA-2 except emergency security/availability
  incidents requiring an exception; maximum caution but delays safe operational/config corrections.
- **Option C:** Allow RCA-1 and RCA-2 freely during freeze and require exceptions only for RCA-3;
  reduces friction for presentation/config changes but allows visible UI/config churn during audit.
- **Decision needed:** Choose A/B/C and confirm the RCA-1/RCA-2/RCA-3 mapping and exception
  record location.
- **2026-12-27 Administrator direction (Option A, record `40` §2):** RCA-1 permitted through
  existing authorised Configuration Centre mechanisms; RCA-2 limited to corrective work within the
  narrow allowlist; RCA-3 requires explicit exception recording and applicable approval; all
  existing deployment, review and production safeguards preserved. Exceptions are recorded in the
  ORP record/PR with risk, tests, exact-head CI and review; each RCA-3 exception still requires
  individual approval.

### 8.3 Formal Phase 2 gate readiness

**Not ready / not submitted.** Gate requires approved `04`–`06` catalogues, resolved Q-3/Q-4/Q-5/Q-6
decisions, populated traceability/contradiction record, all state-machine executions/invariants with
executable checks, and independent reviewer verification for the exact candidate revision (primary
GPT-6.2 when access returns; temporary DeepSeek substitution never labelled GPT approval).
Remaining scope/state machines/invariants/policy decisions are listed in §8.1; no false gate pass
is submitted.

**2026-12-27 second-directive denominator update:** Q-3/Q-4/Q-5/Q-6 directions are mapped Option A
with residual Q-3 legal/retention specifics and Q-5 thresholds/cadence/test-recipient escalated
(record `40` §2); the clear remaining-work denominator and identification-vs-verification split is
recorded in record `40` §8 and `37` §7 (48 rules, 13 families/82 workflows, 7 state machines,
30 invariants with **0/30** independently verified, 15 failure scenarios with **2/15 with evidence** (FS-02 implemented/deployed pending formal verification; FS-15 partial) + **FS-03 partial**). Formal Phase 2 gate remains **not submitted / not ready**.

## 9. Independent assurance and review status

- Primary GPT-6.2 Sol reviewer remains unavailable/queued for consolidated cross-model review of
  high-risk temporary-substitution changes when access returns (prioritise financial/security/
  consent/migration/rollback/transactional items and the exact revisions listed in prior records).
- Temporary substitution authorisation remains active (`deepseek/deepseek-flash#max`,
  `deepseek-reviewer`); its verdicts are recorded as **DeepSeek independent-session review
  (temporary substitution)** with exact head SHA and are **never GPT-6.2 approval**.
- New PRs review/merge record (temporary DeepSeek independent-session reviews; never GPT-6.2
  approval; exact reviewed heads):
  - #1392 exact `b39748ca09645786594183e66f556b6b3dd90636`: **APPROVED** (child
    `ses_d4b632167ffeXeDpV516o8GfT9`; advisories: contract spacing/out-of-tree hardening,
    read-only assertion scope, positive runtime/audit fixture coverage, active-principal edge query
    alignment, duplicated allowlist intentional, PR record/CI updated); merged `4047559a`.
  - #1393 exact `77cb447dc6fb91ab41b64ff2aeb01b2eb4a1055a`, refreshed exact clean merge
    `ac62f4dbf458d3df3e7fd1c3cfa60c4312f402e0`: **APPROVED** both (child
    `ses_d4b62e3f8ffexTb2cjntFk9p7K`; advisories: PR-body record, hardcoded 272 assertion count,
    pre-existing source-read note, exact-head required checks); merged `8d89d734`.
  - #1394 exact `9fa866fd` → `f025fd2d` (CHANGES_REQUIRED fail-closed count/maintenance/partial-swap
    fixes) → `9c6ed331` (CHANGES_REQUIRED forward-completion preservation honesty fix) →
    **APPROVED** `631767149763113d369eb92c29bbe0d103e98fd4` and **APPROVED** refreshed exact clean
    merge `24d528321a05d67f071148efc3b352ebbaa90065` (child `ses_d4b62e3f7ffeWUU5LoFxyEVA0w`;
    advisories: mixed-version message wording, recursive mode normalization, runbook wording,
    literal grep heuristic, eval not executed offline); merged `7fe8a7e5`.
  - #1395 exact `6cd58079818d5961d0fe343089842278c4c84576`: **APPROVED** cycle 2; refreshed
    **APPROVED** clean merge `2294039d963601f65fda925f7ac00b9b64eae511` (child
    `ses_d4b57b517ffelWjciziRRQ0Z45`; cycle 1 evidence/PR-record CHANGES_REQUIRED resolved with no
    code defect; advisories: stdin hash wording, `sha256sum`/`seq` portability, deploy WP-CLI-first
    assertion, optional failure-path/socket coverage); merged `52bedf21005e`; deployed in
    `main-52bedf21005e` and verified by diagnostic run `52030146768`.
  - #1399 exact `fb24ba972f7bea48ec8f15a5a7001be9e60c197e`: cycle 1 CHANGES_REQUIRED (runtime script path/log and leak assertions) corrected in `fb24ba97`; cycle 2 **APPROVED** exact (temporary DeepSeek substitution, child `ses_d4ab0499affeTijx7OvjdQMytC`; never GPT-6.2 approval); merged `3bbd2b8e`; CI 27/27 incl. real-MariaDB runtime PASS.
  - #1400 exact `e22f593f11992d95a0e57ab86af1ea7d01dd2a54`: cycle 1 CHANGES_REQUIRED (negative guard tests/archive symlink/TOCTOU/runbook preconditions) corrected in `e22f593f`; cycle 2 BLOCKED solely on stale evidence binding (parallel evidence write race), refreshed evidence **APPROVED** exact (child `ses_d4a9eeac0ffeOoxQAXGYtwKVSd`; never GPT-6.2 approval); merged `b813c15e`.
  - #1401 exact `844308756b19b9daedb9c87e580cd36bda83c47e`: reproduction `73d10741`/CI failure `52048504594` before fix; cycle 1 CHANGES_REQUIRED P2 canonical lock-order inversion corrected in `84430875`; cycle 2 **APPROVED** exact (child `ses_d4a76c7eeffeijjT1L2EKKgk4p`; never GPT-6.2 approval); merged `c87195f7`; finding remains OPEN/unwaived pending formal verification.
  - #1402 exact `5c4d21d2232a6b26cabce99151017cbc80f94abe`: **APPROVED** cycle 1, no blocking findings, advisories non-blocking (child `ses_d4a61aa79ffeQwTKcZipoTfL8q`; never GPT-6.2 approval); merged `c5b99bd6`; bounded SSH options/read-only retry.
- All 2026-12-27 second-directive code/test PRs (#1399–#1402) and ATF corrective PRs #1405/#1406/#1408 are merged and deployed; latest diagnostic `52111516570` is on current `main-6ba8f804`; prior diagnostic `52098069788` was on previous build `main-fb578857dc1d` (deploy `52097702545`); production moved to `main-6ba8f804` via external ATF-053 deploy `52106420796`; original provider runtime fixture failure corrected at isolated CI level (PR #1393 272 assertions), actual provider operational verification remains separate/pending O-8; ATF-WP03 selector is deployed but ATF-029/043/044 remain pending O-1/O-2 and actual completed-Lesson verification; consolidated GPT-6.2 review remains queued.
- The first-pass code/test PRs #1392–#1395 were merged and deployed in `main-52bedf21005e` after clean canonical deploy run `52029809986` (earlier runner-403 rollback incident recorded in §1.1; issue #1397 closed); second-directive PRs #1399–#1402 are now merged and deployed in `main-c5b99bd6bfa0` per record `40` §1.1. Docs-only changes do not require a production redeploy.
- Review outcomes/advisories are recorded honestly; failure/unavailability/timeout is never
  approval; exact-head required checks and resolved review threads remain mandatory merge gates.

## 10. Immediate next actions

**Current status (2026-12-27 after ATF corrective deployments + external ATF-053 deployment + verification):** production serves **`main-6ba8f804`** (`6ba8f8042b5974a89022f192d638a4b9f32c4004`; external ATF-053 canonical deploy run `52106420796` SUCCESS, before `main-c61a3905b20e`, schema 66/migrations 103 unchanged, primary smoke PASS, maintenance inactive; artifact IDs `17974643151`/`17975087547`, backup `20261227T121211Z-1823602-6ba8f8042b5974a89022f192d638a4b9f32c4004`). Post-deploy read-only diagnostic run `52111516570` SUCCESS verifies current build `main-6ba8f804` (schema 66 valid, maintenance inactive, settlement actor false/pending 0, cases settled 5, 7 open Finance exceptions, classroom containment active; see record [`44`](44-ATF-053-VERIFICATION-AND-OPERATOR-HANDOFF-20261227.md)). PR #1409/#1412 are merged/deployed; final protected test `52118646285` returned provider acceptance (`provider_code: 0`, no 104/114) for both templates `225445`/`249290` after the approved Iranian test recipient was saved through the authorised Notifications admin form; Administrator confirmed both SMS received; post-success report `52118743085` SUCCESS with 0 candidates (recovery not dispatched); **ATF-053 is OPERATIONALLY VERIFIED — CLOSED** (ATF 1/58; record `44`). ATF corrective PRs #1405 (register), #1406 (ORP-FIN-008/ORP-REM-044) and #1408 (ATF-WP03 canonical attendance selector; reviewed exact `bd131d43` temporary DeepSeek cycle 3 APPROVED, never GPT-6.2; CI 27/27) are merged/deployed; all 57 findings remain OPEN/unwaived, ATF is 1/58 operationally verified/closed (ATF-053 verified/closed; ATF-054–058 notification admin gaps in record [`43`](43-ATF-054-058-NOTIFICATION-ADMIN-GAPS-20261227.md)), recording containment and notification cutover-off remain active; O-1 settlement-only attendance actor provisioning, actual completed-Lesson verification, O-2 Finance exception evidence, ATF-031 DZN-STU-000035 read-only payment eligibility and O-8/classroom provider verification remain pending; formal Phase 2 gate not ready/not submitted. **Historical second-directive status:** PRs #1399–#1402 merged/deployed in `main-c5b99bd6bfa0` (canonical deploy `52054815703`, diagnostic `52055260794`, host-tooling install `52055322995` installed `dzn-backup-point.sh` 18,145 bytes/`dzn-restore-point.sh` 29,179 bytes and took point `20261227T041441Z` with `DB_EXPORT=direct-fallback`/`OFFSITE=skipped`); Option B approved ≤US$25 but restore not executed; historical first-pass list follows:

1. **Completed:** temporary DeepSeek reviews obtained and #1392–#1395 merged sequentially after
   exact-head CI green (temporary substitution, never GPT-6.2 approval); canonical `Deploy
   production` run `52029809986` deployed `main-52bedf21005e`; read-only diagnostic run `52030146768`
   verified `teacher_role_integrity` (11/11/0) and `rollback_compatibility` (0/true). Runner-403
   rollback incident recorded in §1.1; issues #1396/#1397 closed. This docs/assurance PR is
   docs-only (no production redeploy required); production remains `main-52bedf21005e`.
2. Deliver this single operator package (§2) to the Administrator; prioritise O-1, O-2, O-3, O-5,
   O-9; O-4 only if Support View active; O-6/O-8/O-10 require decisions/approval; no OpenCode direct
   production mutation. O-9 now has post-deploy aggregate Teacher-role evidence (11 present/0
   missing); per-record audit/host-log evidence remains requested to explain the historical incident
   without speculation.
3. Keep registers synchronized as operator evidence arrives; keep all 57 findings OPEN/unwaived
   plus 3 advisories and freeze ACTIVE; complete consolidated GPT-6.2 cross-model review when access
   returns.
4. Continue Phase 2 audit/coverage toward remaining domain/workflow/state-machine/invariant gaps and
   present Q-3/Q-4/Q-5/Q-6 decisions; submit formal Phase 2 gate only when acceptance criteria and
   independent verification are satisfied, then proceed to Phase 3 per valid approval.
