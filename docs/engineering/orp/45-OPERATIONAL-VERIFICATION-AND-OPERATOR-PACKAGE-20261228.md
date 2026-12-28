# 45 — DZN-ORP-001 Operational Verification Follow-up, Finance/Direct-Term Corrections and Operator Package (2026-12-28)

**Status (updated 2026-12-28 02:56 UTC):** Operational verification follow-up record. The feature-development freeze remains **ACTIVE**, recording containment and notification rule-engine cutover remain unchanged (cutover off), and all ORP findings remain **OPEN/unwaived** pending formal finding-closure and consolidated cross-model review. Production now serves **`main-5e8d111e8939`** (`5e8d111e8939e96f62098b11ecc80dbd20070a4f`, schema 66, maintenance inactive) from canonical deploy run `52212284036`; post-deploy read-only diagnostic `52212892845` verified it. Corrective code #1417/#1418 is deployed, but O-1/O-2/ATF-031 remain **pending operator execution and end-to-end evidence**; this record does **not** claim recovery readiness, provider readiness, finding closure or operational closure of ATF-031/O-1/O-2.

**Session:** `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`

## 0. 2026-12-28 operational milestone update

- **SSH recovery and canonical deployment:** after three pre-remote transport failures (`52207914522` reset, `52208068494`/`52208469653` connect timeouts), local DNS resolved `cp119.hosting-cloud.net` to `103.119.110.199` and a local TCP probe of port 22 succeeded at `2026-12-28T02:47:56Z`. A single read-only diagnostic from GitHub Actions, run `52212142293` (`2026-12-28T02:48:11Z`–`02:48:38Z`, exact main `5e8d111e`), succeeded against production build `main-6ba8f8042b59` (schema 66, maintenance inactive) and confirmed GitHub-runner SSH connectivity. Canonical `Deploy production` run `52212284036` (`2026-12-28T02:49:22Z`–`02:52:52Z`, exact main `5e8d111e8939e96f62098b11ecc80dbd20070a4f`) then **SUCCEEDED**: before `main-6ba8f8042b59` → after **`main-5e8d111e8939`**, schema 66 unchanged, `db_compatibility=unchanged`, primary smoke `RESULT: PASS`, maintenance `not_required`/inactive, deployment record `status=deployed`, backup `20261228T025201Z-1744131-5e8d111e8939e96f62098b11ecc80dbd20070a4f`. See §3 for full verification and §3.1 for the consolidated historical SSH failure analysis.
- **Post-deploy read-only diagnostic:** run `52212892845` **SUCCESS** (artifact `production-release-diagnostic-5e8d111e8939e96f62098b11ecc80dbd20070a4f`, artifact ID `18016299396`) verified build `main-5e8d111e8939`, schema `66` valid, maintenance inactive, WP 7.2, PHP CLI 8.1.34. New corrective CLIs from #1417/#1418 are now deployed; operator execution has not yet occurred.
- **Fresh production state (run `52212892845`):**
  - Finance: **15 open `snapshot_missing_for_lesson` exceptions** = 7 legacy lessonless rows (`FINEX000012`–`FINEX000018`) + 8 lesson-scoped rows created by draft batch run 12 at `2026-12-28 00:43:06 UTC` (`FINEX000020`–`FINEX000027`; details §4.2). Resolved rows remain 5 (IDs 9–11 capture-audited, IDs 8/19 manual without capture audit). Canonical completed Lesson 42 still lacks a snapshot. See updated operator package §4.2.
  - Attendance O-1: provider-evidence actor configured **true**, settlement actor configured **false**, pending settlements **0**; 9 attendance cases (5 settled, 2 `ready_for_review`, 2 adjudicated); 25 canonical completed Lessons, 24 snapshots, missing snapshot Lesson 42. O-1 remains operator action.
  - ATF-031: direct-Term job `id=1` remains `failed` (`direct_term_automation_unconfigured`, attempt_count 1), actor option `false`, worker scheduled `true`; DZN-STU-000035 still has accepted live EUR 75 first instalment, issued Entitlement 11 unbound, no funding plan. See §4.3.
  - Classroom/recording containment remains active (`policy=consent_first`, `provider_control_verified=false`, 25 configured / 71 disabled / 16 other / 0 reconciliation_failed; upcoming 63 all recording disabled; 12 recent blocked `meet_calendar_conference_mismatch` events). Notification rule-engine cutover remains off/absent. O-5/O-6/classroom provider actions remain operator/provider-gated.
  - ATF remains **1/58 verified/closed** (ATF-053 only); all 57 ORP findings remain OPEN/unwaived; freeze/containment/cutover unchanged.

## 1. Read-only production evidence at first field investigation (run `52196088059`)

Protected read-only diagnostic run `52196088059` SUCCESS on exact `main` `1338d4cab26cf82668c0f86292245df3697cb105` (artifact `production-release-diagnostic-1338d4cab26cf82668c0f86292245df3697cb105`), evaluated against production build **`main-6ba8f8042b59`** (`6ba8f8042b5974a89022f192d638a4b9f32c4004`, schema **66** valid, maintenance **inactive**, WP-Cron read status `ok`). The earlier read-only dispatch `52195911778` failed before production access on SSH pre-connect timeout (no remote mutation). Evidence was collected in the workspace temp directory and is not committed (contains sanitized IDs/states only; no names, contacts, secrets or provider references).

### 1.1 O-2 / ATF-002–004 Finance exception and legacy Introductory Lesson evidence

- Open `snapshot_missing_for_lesson` exceptions: **7** (`FINEX000012`–`FINEX000018`, IDs 12–18), all `lesson_id=null`, `statement_id=null`, `created_by=1`, summary `Snapshot missing for lesson (finance refusal)`:
  - ID 12, Teacher 15, detected `2026-12-16 02:44:08`, last seen `2026-12-22 02:44:07`, occurrence count 2.
  - IDs 13–18, Teachers 17, 29, 16, 19, 23, 21 respectively, detected/last seen `2026-12-22 02:44:07`, occurrence count 1.
- Last statement batch runs: ID 11 `persian_month:1405-09` (2026-11-21 20:30:00 → 2026-12-21 20:30:00 UTC), draft-only, completed `2026-12-22 02:44:07`; ID 10 `persian_month:1405-08` (2026-10-22 20:30:00 → 2026-11-21 20:30:00 UTC), completed `2026-12-16 02:44:08`.
- Corrected candidate query proves **19 finalised `legacy_phase1` introductory Lessons** lack `finance_lesson_snapshots` and payability evaluations:

| Teacher | Lesson IDs (all legacy introductory, completed, no Term/Enrolment) | Matched batch period |
|---|---|---|
| 15 | 40, 66, 85, 91, 124, 140 | ID 10 (1405-08) for ID 12; all-finalised list shows 6 |
| 16 | 87 | ID 11 (1405-09) |
| 17 | 65, 88 | ID 11 |
| 19 | 70, 89 | ID 11 |
| 21 | 68, 69, 84, 125 | ID 11 |
| 23 | 83, 86, 155 | ID 11 (155 completed 2026-12-27, after run 11) |
| 29 | 153 | ID 11 |

- Lesson 155 (`completed_at` `2026-12-27 15:26:25`) proves the legacy completion gap was still active after PR #1406. All 19 Lessons have `payability_present=false`; none is a canonical Term Lesson. Historical batch missing counts also included non-snapshot missing facts and the now-resolved Teacher 28 row.
- Resolved snapshot exceptions total **5**: IDs 9, 10, 11 are lesson-scoped (Lessons 123, 122, 90) with `capture_recovered` audit; IDs 8 (Teacher 15, resolved `2026-12-01 14:41:27`) and 19 (Teacher 28, resolved `2026-12-25 13:27:50`) are lessonless manual resolutions without capture audit. Repair-vs-closure for IDs 8/19 cannot be proven from those rows alone (ATF-004 remains open).
- **Later batch refresh (2026-12-28 00:43:06 UTC):** draft batch run 12 (`manual_drafts`, `1405-09`, `2026-11-21 20:30:00` → `2026-12-21 20:30:00`) created 8 new lesson-scoped open exceptions (`FINEX000020`–`FINEX000027`) for Lessons 65, 153, 87, 70, 83, 68, 138 and 66 respectively. Post-deploy diagnostic `52212892845` therefore reports **15 open exceptions** (8 with Lesson, 7 lessonless). Details and operator handling are in §4.2.
- Root causes proven from source: `LessonService::completeLegacyIntroductory()` never called Finance orchestration; `LessonFinanceOrchestrationService::applicableVersion()` considered only canonical schedule versions although legacy introductory Lessons have only `lesson_schedule_versions`; `LessonFinanceCaptureContext` had no durable legacy-completion proof; the snapshot audit closure omitted `$auditDetail`.

### 1.2 ATF-031 / DZN-STU-000035 evidence

- `operational_verification.direct_term_verification`: `activation_jobs` contains one failed job: `id=1`, `purchase_id=11`, `term_id=13`, `offer_id=36`, `entitlement_id=11`, `state=failed`, `attempt_count=1`, `next_attempt_at=null`, `last_error_code=direct_term_automation_unconfigured`, created `2026-12-16 05:51:19`, updated `05:51:23`; `activation_job_states={"failed":1}`; `actor_option_configured=false`; `worker_scheduled=true`; read statuses `jobs=ok`, `cron=ok`.
- DZN-STU-000035 (student id 35, Enrolment 19 `ENR000019` current, course 32, teacher 23, Term 13 `DZN-TRM-000013`, 12 standard Lessons 141–152: 2 completed, 10 authorised):
  - Accepted live Stripe payment evidence 11: EUR 75 (7500 minor), obligation 49 sequence 1 sessions 1–6, settled `2026-12-16 05:51:19`, provider occurred `05:51:17`, provider mode live; Offer 36 accepted `two_instalments` EUR 150 (base/amount due 15000, discount 0, committed sessions 12, `source_kind=direct_term`), superseding full Offer 35; second obligation 50 (sequence 2, sessions 7–12, EUR 75) unsettled due `2027-01-24 13:00:00`; Purchase 11 accepted, total 15000.
  - Entitlement 11 `issued` session_count 12 but `term_id=null`, `enrolment_id=null`, `bound_at=null`; **no funding plan**; no promotions; no commercial exceptions or payment commands; accepted service arrangements 0 (direct enrolment).
  - Checkout session 36 remains `open` although it expired `2026-12-17 05:50:45` (no closed_at/close_reason); session 35 is `failed` with `close_reason=offer_superseded`.
- Conclusion: the live first instalment was accepted but direct-term activation never completed because the automation actor was unconfigured. Provisioning the actor alone does not retry the failed job: `DirectTermActivationWorker::runJob()/requeue()` had no production caller or WP-CLI surface (dependency evidence `03b`). This is the ATF-031 / ORP-ENR-004/005/006 corrective path; no payment/entitlement mutation may bypass the canonical activation authority.

### 1.3 Attendance, classroom/recording and notification observations

- Attendance pipeline unchanged from record `42`: `attendance_actors` provider-evidence configured **true**, settlement configured **false**, pending settlements **0**; 9 cases (5 settled, 2 ready_for_review, 2 adjudicated), 9 completed-Lesson cases with snapshot, 8 payability evaluations, 5 settled cases with completion+snapshot+payability, conflicts 0; 25 canonical Lessons completed, 24 with snapshots, 1 completed without snapshot = Lesson 42 (Teacher 15, Term 4, standard, completed_at null); 0 past-ended authorised Lessons without attendance case; 0 statement lines for the completed cases. O-1 settlement actor provisioning and actual new completion verification remain operator actions.
- Classroom/recording containment remains active: configured 25, disabled 70, other 16, reconciliation_failed 0; upcoming window 62 all `recording_state=disabled` (52 lesson + 10 booking, all classroom ready, cohost due/verified, active reference); recent events `space_access_converged` 9, `space_created` 12, `blocked` 12 with `meet_calendar_conference_mismatch`; organizer OAuth connected/verified and worker heartbeat recent; `provider_control_verified=false` (consent-first policy; no provider read-back proof). No recording was enabled. Classroom T1–T5 provider/console verification and ORP-CLS-003 live proof remain operator/provider actions; containment stays active.
- Notification rule engine: `cutover_enabled_count=0`, `cutover_enabled_events=[]`, `cutover_option_present=false`; SMS Error 114 hotfix/ATF-053 remains closed per record `44`; wider notification assurance remains ORP-NOT-001–004 / ATF-WP11.

## 2. Corrective code merged and independent review

| PR | Branch / merged SHA | Scope and verification | Independent review |
|---|---|---|---|
| #1415 | `ed2c8c00db42709847b4eddb4b96917a5ecabc21` | Read-only diagnostic `operational_verification` expansion and chunked transport; exact main gate green | Temporary DeepSeek independent review APPROVED exact `d61f9218`; never GPT-6.2 approval |
| #1416 | `1338d4cab26cf82668c0f86292245df3697cb105` | Candidate missing-snapshot query mirror (canonical + legacy finalised Lessons, legacy schedule anchor, funding-plan exclusion), direct-term verification fields, invalid-reference hardening, SMS 114 time-relative test fixture; exact PR gate run `52194151916` SUCCESS | Temporary DeepSeek independent review APPROVED exact `fe0bcaa9`, child `ses_d45f0d0faffedDIor0xcZu7gvh`; never GPT-6.2 approval |
| #1417 | `bb1f8ac70501326a46b3049b95c248c7734100b2` | Legacy introductory Finance capture: post-commit capture in `LessonService`, legacy schedule anchor fallback, durable legacy proof trigger, existing-snapshot convergence key, truthful replay disposition, `wp dzn-finance backfill-snapshot <lesson-id>` report-first/confirm CLI with policy/rate/payability preflight, `$auditDetail` closure fix, Phase 6 fixture prerequisites; exact PR gate run `52203520245` SUCCESS, main gate `52204977200` SUCCESS | Round 1 `3829c3cc` CHANGES_REQUIRED (2 P2 + 1 P3); round 2 exact `13ef48d6` **APPROVED** (temporary DeepSeek child `ses_d45c8b8eeffe4MJY2sGIRY5ggB`; two non-blocking advisories: convergence revalidation edge for archived Teacher/Course/withdrawn policy; preflight success-branch test depth); never GPT-6.2 approval |
| #1418 | `392908a66ffb03d33977a6f21cd9946e508c4b75` | `wp dzn-direct-term retry-job <job-id>` report-first admin command with `--confirm=RETRY_DIRECT_TERM_JOB`, requeue+runJob through existing worker/canonical activation, sanitized errors, unit/contract and disposable runtime failure→retry scenario; exact PR gate run `52205464015` SUCCESS, main gate `52206723234` SUCCESS | Temporary DeepSeek independent review **APPROVED** exact `e2dafb5b`, child `ses_d459dbc82ffeR1zNdw02L2VjR2`; advisories only (docblock wording, strict id digits, optional states tests, no extra operator audit event); never GPT-6.2 approval |

Neither PR changes schema/migrations or weakens freeze/containment/cutover controls. Both fixes are now deployed in `main-5e8d111e8939` (§0/§3) but findings remain OPEN/unwaived pending operator execution and formal/cross-model verification. `AGENTS.md` §2 was synchronized in each PR.

## 3. Production deployment state and SSH connectivity

### 3.1 Current production deployment (verified)

- **Target / deployed SHA:** `5e8d111e8939e96f62098b11ecc80dbd20070a4f` (includes #1417, #1418 and #1422 plus prior main); **build `main-5e8d111e8939`**; schema **66** unchanged; maintenance **inactive**.
- **Prior production build:** `main-6ba8f8042b59` (`6ba8f8042b5974a89022f192d638a4b9f32c4004`), schema 66, maintenance inactive, deployed by run `52106420796`.
- **Blocked attempts earlier on 2026-12-28 (all pre-remote):**
  - Run `52207914522` FAILED before remote execution: `kex_exchange_identification: read: Connection reset by peer` / `Connection reset by 103.119.110.199 port 22` / `scp: Connection closed` (exit 255).
  - Run `52208068494` FAILED before remote execution: `ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out` / `scp: Connection closed` (exit 255).
  - Run `52208469653` FAILED before remote execution: `ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out` / `scp: Connection closed` (exit 255).
  - No maintenance activation, file swap, migration or database change occurred on any of those three failures. Retries stopped after three transport failures; no blind retry loop was used.
- **Recovery evidence before dispatch:** local DNS returned `103.119.110.199` and a local TCP connect probe to port 22 succeeded at `2026-12-28T02:47:56Z`; then protected read-only diagnostic run `52212142293` from GitHub Actions (`2026-12-28T02:48:11Z`–`02:48:38Z`, exact main `5e8d111e`) **SUCCEEDED** against pre-deploy production `main-6ba8f8042b59` (schema 66, maintenance inactive; artifact `production-release-diagnostic-5e8d111e8939e96f62098b11ecc80dbd20070a4f`). That was the reasonable indication of restored GitHub-runner SSH connectivity before one canonical deployment dispatch.
- **Canonical deployment run `52212284036` SUCCESS** (`2026-12-28T02:49:22Z`–`02:52:52Z`, target `https://delnavazan.com`):
  - source gate verified exact current main; before `main-6ba8f8042b59` → after `main-5e8d111e8939`; schema `66` → `66`, all 103 migrations unchanged; `db_compatibility=unchanged`; deployment record `status=deployed`.
  - `production-verification.json`: `{"status":"passed","primary_smoke":"success","confirmation_smoke":"skipped","maintenance_mode":"not_required"}`; smoke `RESULT: PASS` including dynamic/static/legal/portal/route-safety probes.
  - release archive SHA-256 `85d45e2c189135553477831a6cb22788828b700d2c62bfa36d8e3fa0ec8a1571`; release artifact `production-release-5e8d111e8939e96f62098b11ecc80dbd20070a4f` (artifact ID `18016068431`); deployment artifact `production-deployment-5e8d111e8939e96f62098b11ecc80dbd20070a4f` (artifact ID `18017575356`).
  - backup `/home/delnavaz/backups/delnavazan-production-cutover/20261228T025201Z-1744131-5e8d111e8939e96f62098b11ecc80dbd20070a4f`; previous release backup `.../application-files.tar.gz`. Prior cutover backup `20261227T121211Z-1823602-6ba8f8042b5974a89022f192d638a4b9f32c4004` pruned by host retention.
- **Post-deploy read-only diagnostic run `52212892845` SUCCESS** (`2026-12-28T02:54:29Z`; artifact `production-release-diagnostic-5e8d111e8939e96f62098b11ecc80dbd20070a4f`, artifact ID `18016299396`): build **`main-5e8d111e8939`**, schema `66` valid, maintenance **inactive**, plugin active, WP 7.2, PHP CLI 8.1.34. Fresh state: 15 open Finance snapshot exceptions (7 lessonless + 8 lesson-scoped; §4.2); O-1 settlement actor false/pending 0; ATF-031 job 1 failed/actor unconfigured/worker scheduled; classroom containment active; notification cutover off/absent. Corrective CLIs from #1417/#1418 are now deployed, but operator execution is still required; findings remain OPEN/unwaived.

### 3.2 Historical deployment and diagnostic SSH failure consolidation

Full history was fetched at 2026-12-28 ~02:50–02:56 UTC: **811 `Deploy production` runs** (`2026-10-05T22:36:18Z` → `2026-12-28T02:49:22Z`) and **97 read-only diagnostic runs** (95 fetched through run `52196088059`, plus recovery diagnostics `52212142293` and `52212892845`). All 261 failed deploy logs and all 15 failed diagnostic logs were inspected and classified from their actual output.

| Workflow | Total runs | Success | Failure | Cancelled | Failure breakdown |
|---|---:|---:|---:|---:|---|
| `Deploy production` | 811 | 539 | 261 | 11 | **Pre-connect SSH 97** (95 connect timeout, 1 kex reset, 1 scp Connection closed); **remote execution 29** (19 post-commit smoke failure, 10 remote deployment failure); **pre-deploy gate/config/tooling 135** (92 no successful main PR gate run, 31 requested SHA not current main, 4 invalid SHA input, 1 missing SSH secret, 7 source-gate CI/tooling failure) |
| `Diagnose production release (read-only)` | 97 | 82 | 15 | 0 | **Pre-connect SSH timeout 13**; **source-gate SHA not current main 2**; remote execution failure 0 |

- **Pre-connect SSH failures across history: 110** (108 `ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out`, 1 `kex_exchange_identification: read: Connection reset by peer`/`Connection reset by 103.119.110.199 port 22` on 2026-12-28 run `52207914522`, 1 `scp: Connection closed` without an SSH error line on 2026-10-06 run `37412875527`). **Zero SSH authentication or host-key failures** were found (the one apparent `Permission denied` match was a local runner `/tmp` cleanup message, not SSH). No DNS resolution failure appeared in any log.
- **Recent deploy history:** the latest 100 deploy runs (`2026-12-15T17:43:16Z`–`2026-12-28T02:49:22Z`) contain 55 success, 43 failure and 2 cancelled; the 43 failures are 28 pre-connect SSH (27 timeout + 1 reset, including the three 2026-12-28 blocked attempts), 4 post-commit smoke failures and 11 pre-deploy gate/config failures. SSH failures cluster on 2026-12-24 (5), 2026-12-26 (1), 2026-12-27 (1) and 2026-12-28 (3) for deploys, plus diagnostic timeouts across the same dates, with successful deployments/diagnostics interleaved on each date. October–December 2026 overall deploy SSH failures: 12 in October, 31 in November, 54 in December.
- **Remote execution failures are separate from SSH connectivity:** 10 deploy runs reached the host and failed in the remote deployment step (e.g. migration verification/operation failures, `proc_open()` disabled WP-CLI on 2026-11-22 runs `44985657316`/`44991643560`, uploaded package checksum mismatch `41272628967`, `Maintenance mode already activated` `39195567493`), and 19 deploy runs committed then failed post-commit smoke (including HTTP 403 Cloudflare/edge responses and older smoke expectation failures). Diagnostic workflow had **zero** remote execution failures; all 15 failures were either pre-connect timeout (13) or stale-SHA validation (2).
- **Actionable hosting-side evidence (if SSH timeouts recur):**
  - Destination: `cp119.hosting-cloud.net` → `103.119.110.199`, TCP port 22. Error pattern is predominantly TCP connect timeout before banner/authentication; one banner-stage reset (`kex_exchange_identification`) and one `scp: Connection closed` occurred. This is consistent with intermittent host/edge firewall, connection rate-limit, fail2ban/CSF/cpHulk/Imunify/WAF, sshd accept-queue/`MaxStartups`/`PerSourceMaxStartups` throttling, or network path packet loss rather than an SSH key/config defect.
  - Give the hosting provider the exact failure timestamps/run IDs, destination IP/port and error lines from this record and the workflow logs; ask them to inspect host/provider firewall and IDS logs around those timestamps for dropped or rate-limited port-22 connections, check provider DDoS/edge filtering and network path health, and (with owner authorisation) capture the source IP of a failed GitHub Actions connection on recurrence. GitHub publishes hosted-runner egress ranges via `https://api.github.com/meta` (`actions`), but do not broad-allowlist or weaken SSH/host-key/firewall controls.
  - Evidence of host reachability: local TCP port-22 connect succeeded at `02:47:56Z`; GitHub-runner diagnostic `52212142293` succeeded at `02:48:11Z`, deploy `52212284036` succeeded at `02:49:22Z`, and post-deploy diagnostic `52212892845` succeeded at `02:54:29Z`. The issue is intermittent, not a persistent outage.
  - Operational rule: do not repeatedly dispatch deployments on failure. A single read-only diagnostic (already bounded to one pre-connect retry) is the connectivity probe; dispatch canonical deploy only after a successful diagnostic and while no other deploy is queued/running. Existing hardened SSH options (`StrictHostKeyChecking yes`, `BatchMode yes`, `ConnectTimeout 20`, `ServerAliveInterval 15`, `ServerAliveCountMax 3`) remain unchanged.

## 4. Consolidated operator package (executable; operator actions only — now available on deployed `main-5e8d111e8939`)

These commands are operator Host/WP-CLI or provider-console actions. The AI session never executes them against production. Run with the real administrator account (`--user=<administrator-id>`; production diagnostics show administrator id `1`; substitute the actual id if different) and preserve evidence without pasting secrets/PII. Post-deploy diagnostic `52212892845` confirms build `main-5e8d111e8939` is live; no protected workflow or admin-UI action exists for O-1 actor provisioning, O-2 snapshot backfill or ATF-031 job retry — the deployed authorities are WP-CLI commands (`MeetMigrationCommand`, `FinanceRecoveryCommand`, `DirectTermCommand`), with Finance workspace Retry/Resolve for Finance exceptions. Those remain genuine operator actions.

### 4.1 O-1 — provision settlement actor and verify actual completion

1. Read-only status:
   `wp dzn-meet status --user=<administrator-id>`
   Record provider-evidence actor, settlement actor and pending-settlement count. Fresh post-deploy evidence (`52212892845`, build `main-5e8d111e8939`): provider true, settlement false, pending 0. O-1 is WP-CLI-only (no protected workflow or admin-screen mutation path; Integration Control Plane only displays the command notice).
2. Provision the dedicated settlement actor (approved mechanism):
   `wp dzn-meet provision_attendance_actor --settlement-only --user=<administrator-id>`
3. Re-run `wp dzn-meet status --user=<administrator-id>`; confirm settlement actor configured/ready and provider-evidence actor unchanged. Do not widen any actor role/capability directly.
4. Run the read-only diagnostic or `wp dzn-meet settle_pending` only after verifying the actor status; inspect a real provider-evidenced completed class (or an operator-approved synthetic/real class where evidence qualifies) through delivery → attendance decision → Lesson completion → Finance snapshot → payability → statement line; record sanitized case/Lesson IDs and outcomes. If pending remains 0, check whether cases are `ready_for_review` (manual review required) or no qualifying provider evidence exists—never replay history blindly.

### 4.2 O-2 — recover legacy Introductory snapshots and resolve the open Finance snapshot exceptions

Run now on deployed build `main-5e8d111e8939` (post-deploy diagnostic `52212892845`).

**Exception set at post-deploy diagnostic `52212892845` (15 open rows):**

- 7 legacy lessonless rows `FINEX000012`–`FINEX000018` (IDs 12–18), `lesson_id=null`, Teachers 15/17/29/16/19/23/21, from batch runs 10/11; these cannot use Retry snapshot capture.
- 8 lesson-scoped rows `FINEX000020`–`FINEX000027` created by draft batch run 12 (`2026-12-28 00:43:06 UTC`): `FINEX000020` Teacher 17 Lesson 65; `FINEX000021` Teacher 29 Lesson 153; `FINEX000022` Teacher 16 Lesson 87; `FINEX000023` Teacher 19 Lesson 70; `FINEX000024` Teacher 23 Lesson 83; `FINEX000025` Teacher 21 Lesson 68; `FINEX000026` Teacher 28 Lesson 138; `FINEX000027` Teacher 15 Lesson 66. The seven Lesson IDs 65/66/68/70/83/87/153 are within the 19 legacy set below; a successful capture for a Lesson clears its matching lesson-scoped open debt row through `LessonFinanceCaptureRecoveryService` recovery (`capture_recovered` audit). `FINEX000026` (Lesson 138, not in the legacy 19 list) clears the same way only if Lesson 138 is finalised and capture succeeds. Never use Retry on the 7 lessonless rows; if a lesson-scoped row remains open after successful capture or Lesson 138 is not eligible, stop and escalate through Finance Reconciliation.

1. For each Lesson ID below, first run the read-only report (no mutation):
   `wp dzn-finance backfill-snapshot <lesson-id> --user=<administrator-id>`
   - 15: `40 66 85 91 124 140`
   - 16: `87`
   - 17: `65 88`
   - 19: `70 89`
   - 21: `68 69 84 125`
   - 23: `83 86 155`
   - 29: `153`
   Check the report line contains `preflight=ok`, `intro_policy=ok`, `rate=ok` and `finalised=true` (the actual format is `preflight=ok intro_policy=ok rate=ok payability=<disposition> finalised=true`; check fields individually). These Lessons are introductory, so `intro_policy=ok` is required. If `preflight=unavailable`, `intro_policy=unset`, `rate=gap`, or `finalised=false`, **stop for that Lesson** and record the code; do not edit DB or backdate `INTRO_PAYABILITY_POLICY` (the authorised policy service refuses backdating with `finance_policy_timeline_overlap`), and escalate as a separate approved correction if an old occurrence predates the seeded policy/rate coverage.
2. For every Lesson whose preflight is `ok`, execute:
   `wp dzn-finance backfill-snapshot <lesson-id> --user=<administrator-id> --confirm=BACKFILL_FINANCE_SNAPSHOT`
   Expect success `Immutable Finance snapshot #<id> captured ... payability=non_payable` (or the actual effective disposition). A refused attempt leaves durable exception evidence; fix rate/policy first, then retry once the prerequisite is satisfied. Re-running is idempotent and converges payability without duplicate snapshots and resolves the matching lesson-scoped open debt.
3. **Lesson 42** (canonical standard Lesson, Teacher 15, Term 4, `completed_at=null`) and **Lesson 138** (Teacher 28, `FINEX000026`, finalisation/kind to be read from its report) are separate from the legacy 19: run read-only report `wp dzn-finance backfill-snapshot 42 --user=<administrator-id>` and `wp dzn-finance backfill-snapshot 138 --user=<administrator-id>`. Only if the report shows `preflight=ok`, `rate=ok`, applicable policy check (`intro_policy=not_required` unless the facts report introductory; `intro_policy=ok` if introductory) and `finalised=true` may you execute the confirm token for that Lesson; otherwise stop and escalate the completion/finalisation/linkage anomaly through record diagnostics/Finance without direct DB edits. Do not assume Lesson 138's kind or finalisation.
4. Open **Delnavazan → Finance → Reconciliation** and resolve the 7 legacy teacher-only exceptions (`FINEX000012`–`FINEX000018`) only when **all affected Lessons** — the 19 legacy Lessons above, Lesson 42 if it is affected/applicable, and Lesson 138 — have snapshots. If any affected Lesson still lacks a snapshot — whether capturable-but-uncaptured or blocked by a policy/rate/completion gap — leave the 7 legacy exceptions open and escalate through record diagnostics/Finance; do not resolve them. When all affected Lessons are captured, resolve the 7 rows with a short note recording the captured Lesson snapshot IDs and that the teacher-only rows are pre-fix legacy evidence. Rows 8/19 remain prior manual resolutions without capture audit (record ATF-004 status; if Teacher 28 still has a missing snapshot, use the Lesson 138 report/Finance preview; do not assume).
5. Verify: Finance Reconciliation open `snapshot_missing_for_lesson` = 0; each of the 19 Lessons (and Lesson 42/Lesson 138 if captured) has exactly one snapshot; completed Legacy Lessons have payability evaluations; then generate/preview draft statements for Teachers 15/16/17/19/21/23/29 (and Teacher 28) and issue only after the normal review. Do not fabricate snapshots/rates/policies or use direct SQL.

### 4.3 ATF-031 / DZN-STU-000035 — direct-Term actor and failed job retry

Run now on deployed build `main-5e8d111e8939` (post-deploy diagnostic `52212892845` confirms job 1 still failed, actor unconfigured, worker scheduled; `retry-job` CLI is now deployed).

1. Provision the narrow direct-Term automation actor (idempotent):
   `wp dzn-direct-term provision-actor --user=<administrator-id>`
2. Confirm actor and worker:
   `wp dzn-direct-term status --user=<administrator-id>`
   Expect `Actor configured: ready` and `Activation worker scheduled: yes` (production diagnostic showed worker scheduled `true`, actor unconfigured).
3. Report the failed job first (no mutation):
   `wp dzn-direct-term retry-job 1 --user=<administrator-id>`
   Expect `DRY_RUN job=1 ... state=failed ... last_error_code=direct_term_automation_unconfigured` and `Actor configured: ready.` and `No change made.` If the actor still reads unconfigured, stop; do not confirm.
4. Execute the guarded retry:
   `wp dzn-direct-term retry-job 1 --user=<administrator-id> --confirm=RETRY_DIRECT_TERM_JOB`
   Expect `Direct-Term activation job 1 completed (attempts=1).` If it reports `did not complete (state=..., error=...)`, stop and record the exact sanitized state/code; do not loop blindly. The command never edits jobs directly; it requeues and runs only job 1 through the existing worker/canonical activation authority.
5. Verify through a fresh read-only diagnostic on the deployed `main` SHA with `student_reference=DZN-STU-000035` (after deployment): job 1 `state=completed`; `direct_term_verification.activation_jobs` not failed; `actor_option_configured=true`; `student_payment_verification` funding_plans non-empty, entitlement 11 has `term_id=13`/`enrolment_id=19`/`bound_at` set, and Term 13 funding reflects the accepted EUR 75 first instalment / EUR 75 outstanding due 2027-01-24. Verify the recurring enrolment and that Student/Finance/Enrolment Workspace/portal projections agree through the workspace reads (the diagnostic payload does not emit recurring-enrolment/pattern rows). Do not mutate payments/entitlements directly; if activation refuses, preserve the controlled code and evidence.

### 4.4 Classroom/recording and provider verification

Recording containment remains active (post-deploy diagnostic `52212892845`: `policy=consent_first`, `provider_control_verified=false`, 25 configured / 71 disabled / 16 other / 0 reconciliation_failed, upcoming 63 all recording disabled = 52 lesson + 11 booking, 12 recent blocked `meet_calendar_conference_mismatch` latest `2026-12-28 02:53:58`, organizer OAuth connected/verified/credential active+valid). Operator/provider actions:
1. Keep recording disabled (do not enable recording on any class) until consent-first eligibility and provider control/withdrawal are proven.
2. Provider console: verify the organizer OAuth identity, Meet space join/co-host behavior, and read-back/withdrawal capabilities for the academy account; record sanitized account/tenant evidence (no credentials).
3. Investigate the 12 recent `blocked` `meet_calendar_conference_mismatch` events against the affected Lessons/confirmations; verify calendar conference reference binding and provider read-back; record results.
4. Verify T1–T5 classroom journeys per records `42`/`39` (join readiness, cohost/door coverage, companion/Pi health alerting, admin recording-state visibility, provider withdrawal/read-back) on representative real classes; do not treat the synthetic CI Phase 6 proof as live provider evidence. ORP-CLS-003 remains open.

### 4.5 O-6 — isolated restore rehearsal (Option B ≤ US$25; not yet executed)

Corrected facts: the backup archive top-level directory is **`public_html`**; `restore-point.sh` extracts the archive under `$stage/$(basename "$DZN_ROOT")` and requires `wp-config.php` and `wp-load.php` in that directory (it does not compare manifest.wordpress_root). Therefore the isolated WordPress root must end in `/public_html`; `/srv/dzn-isolated/wordpress` is wrong. The point's archived production `wp-config.php` contains live production credentials; use the drill-only `--config-override` (PR #1400) always with `--allow-alt-root`.

1. Record Administrator/provider confirmation of the record `40` §3.2 package (provider/region, quote/cap ≤US$25, resource isolation, credential handling, destruction) and provision the disposable VM only after sign-off.
2. Before staging production backup material, install production-parity PHP 8.1.x (or recorded parity), WP-CLI, MariaDB 11.4, `mariadb-dump`, `mariadb`/`mysql`, gzip, tar, curl, sha256sum; verify default-deny egress to production DB and all providers; record checks.
3. Stage one verified point (first available `20261227T041441Z`, build `main-c5b99bd6bfa0`, schema 66) under `/srv/dzn-isolated/backups/points/<UTC>/`; create isolated live alt-root at `/srv/dzn-isolated/site/public_html` whose `wp-config.php` targets the isolated DB with fresh salts and `wp_get_environment_type() === 'production'`; create `/srv/dzn-isolated/site/isolated-wp-config.php` as an absolute regular non-symlink readable PHP file pointing at isolated DB, fresh salts, isolated `WP_HOME`/`WP_SITEURL` (never production secrets). Ensure the web server process runs as the same user as the tree owner (staged config is mode `0600`).
4. Inside the isolated VM only:
```sh
export WP_ENVIRONMENT_TYPE=production
export DZN_BACKUP_ROOT=/srv/dzn-isolated/backups
export DZN_BACKUP_WP_ROOT=/srv/dzn-isolated/site/public_html
export DZN_RESTORE_SMOKE_URL=http://127.0.0.1:8080
bash deployment/qa/restore-point.sh --dry-run --allow-alt-root --config-override /srv/dzn-isolated/site/isolated-wp-config.php --confirm RESTORE
bash deployment/qa/restore-point.sh --allow-alt-root --config-override /srv/dzn-isolated/site/isolated-wp-config.php --confirm RESTORE
```
5. Verify on the isolated host: `VERIFY=ok` and `RESTORE=ok`; manifest schema 66 matches deployed code schema constant and restored schema option; WordPress boots at the loopback URL; admin/teacher/student read paths work with synthetic/restored synthetic fixtures; provider calls are blocked or doubled (no external mail/SMS/WhatsApp/Stripe/Google/Meet calls; inspect logs/network); encryption/provider settings fail closed under fresh salts; recording containment/cutover defaults remain safe; verify actual DB client/`proc_open` parity (O-5). Do not use `https://delnavazan.com` or production URL for isolated checks. `restore-point.sh` pairs schema, not build freshness, so use matching code/build or an operator-approved `--force` procedure; do not run `--force` routinely.
6. Measure RTO (restore start → verified isolated smoke) and RPO (point age vs simulated incident) from actual timestamps; record sanitized results. Then power off/delete VM, disk, snapshots, temporary SSH keys and point copies; confirm provider console shows no billable resources and record teardown. Recovery readiness remains **UNVERIFIED** until this passes.

## 5. Documentation corrections applied with this record

- `docs/BACKUP-ROLLBACK-RUNBOOK.md` §6: corrected isolated `DZN_BACKUP_WP_ROOT` to end in `/public_html`, added `--config-override`, loopback smoke and isolated verification guidance (not production URL), and clarified schema pairing.
- `docs/engineering/orp/39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md`: replaced stale "no supported config-override hook" text with the merged PR #1400 control and corrected isolated commands/path; cross-references record `45`.
- `docs/engineering/orp/40-DIRECTIVE-EXECUTION-ASSURANCE-AND-PHASE2-WORK-DENOMINATOR-20261227.md`: corrected isolated root/smoke prerequisites and record `45` cross-reference.
- `docs/engineering/orp/41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md`, `37-PHASE2-AUDIT-COVERAGE-REGISTER-20261226.md`, `42-ATF-WP03-ATTENDANCE-PIPELINE-EVIDENCE-20261227.md`, `PROGRAMME-STATUS.md`: linked this record and updated corrective/deployment state while keeping all findings OPEN and ATF status unchanged (1/58 verified/closed) pending operator actions and formal/cross-model review.
- **2026-12-28 milestone sync:** record `45` (this record), `39` §6, `37`, `41`, `42` and `PROGRAMME-STATUS.md` now record successful canonical deployment `52212284036` of `5e8d111e8939e96f62098b11ecc80dbd20070a4f` (production `main-5e8d111e8939`, schema 66, maintenance inactive), post-deploy diagnostic `52212892845`, the consolidated historical SSH failure analysis (§3.2), and the refreshed 15-open-exception operator package (§4.2). No new overlapping operator-instruction document was created; record `45` remains the single authoritative operator package.

## 6. Remaining blockers and finding status

- No ORP finding is closed/waived/downgraded by this record. Consolidated GPT-6.2 cross-model review of temporary DeepSeek substitution reviews remains queued.
- **Deployment complete:** production serves `main-5e8d111e8939` (`5e8d111e8939e96f62098b11ecc80dbd20070a4f`), schema 66, maintenance inactive, from canonical deploy run `52212284036`; post-deploy diagnostic `52212892845` succeeded. #1417/#1418 are deployed but not operationally resolved until operator verification.
- **O-1 pending operator:** settlement actor is still unconfigured (`provider_evidence_configured=true`, `settlement_configured=false`, pending 0); provisioning is WP-CLI-only (`wp dzn-meet provision_attendance_actor --settlement-only --user=<administrator-id>`) with no protected workflow/UI action. Actual completed-Lesson end-to-end verification (delivery → completion → snapshot/payability → statement) remains pending operator.
- **O-2 pending operator:** 15 open `snapshot_missing_for_lesson` exceptions (7 legacy lessonless FINEX000012–18 + 8 lesson-scoped FINEX000020–27 including Lesson 138), plus 19 legacy Introductory Lessons and Lesson 42; run report-first preflight and guarded `wp dzn-finance backfill-snapshot` via §4.2, then resolve legacy rows only when all affected Lessons have snapshots; any policy/rate/completion gap must remain open and be escalated (no fabricated rates/policy or DB edits).
- **ATF-031 pending operator:** job 1 remains failed (`direct_term_automation_unconfigured`), actor option false, worker scheduled; provision actor then report/confirm `wp dzn-direct-term retry-job 1` via §4.3 and verify DZN-STU-000035 funding plan/entitlement/workspace projections. DZN-STU-000035 projections remain divergent until activation succeeds.
- **SSH connectivity:** historically intermittent pre-connect failures (110 total across all 811 deploy + 97 diagnostic runs: 108 connect timeouts, 1 kex reset, 1 scp closed; zero auth/host-key failures); latest pre-deploy diagnostic, canonical deployment and post-deploy diagnostic all succeeded on 2026-12-28. If timeouts recur, use the single read-only diagnostic probe and hosting-side evidence actions in §3.2; do not weaken SSH/firewall controls or blind-retry deployments.
- Classroom/recording provider proof (ORP-CLS-003, provider read-back/withdrawal), O-5 host DB-client/`proc_open` parity, and O-6 isolated restore rehearsal remain operator/provider actions; containment active, recovery readiness and provider readiness not claimed.
