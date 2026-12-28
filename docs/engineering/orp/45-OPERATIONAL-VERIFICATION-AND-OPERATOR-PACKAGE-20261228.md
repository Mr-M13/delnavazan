# 45 — DZN-ORP-001 Operational Verification Follow-up, Finance/Direct-Term Corrections and Operator Package (2026-12-28)

**Status:** Operational verification follow-up record. The feature-development freeze remains **ACTIVE**, recording containment and notification rule-engine cutover remain unchanged (cutover off), and all ORP findings remain **OPEN/unwaived** pending formal finding-closure and consolidated cross-model review. This record captures read-only production evidence, merged corrective code, the current deployment state, and the single consolidated operator package. It does **not** claim recovery readiness, provider readiness, finding closure or operational closure of ATF-031/O-1/O-2.

**Session:** `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`

## 1. Read-only production evidence (run `52196088059`)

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

Neither PR changes schema/migrations or weakens freeze/containment/cutover controls. Both fixes require canonical production deployment to become available on the host. `AGENTS.md` §2 was synchronized in each PR.

## 3. Production deployment state

- Prior production build before this record: `main-6ba8f8042b59`, schema 66, maintenance inactive, deployed by run `52106420796`.
- Deployment target at the time of the blocked attempts: `392908a66ffb03d33977a6f21cd9946e508c4b75` (includes #1417 and #1418). After this docs-only record merges, `origin/main` advances; re-dispatch must always use the exact then-current `origin/main` SHA (which includes #1417/#1418 plus this record).
- Deploy attempts on 2026-12-28:
  - Run `52207914522` FAILED at transport before remote deployment output: `kex_exchange_identification: read: Connection reset by peer` / `scp: Connection closed` (exit 255).
  - Run `52208068494` FAILED at transport before remote deployment output: `ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out` / `scp: Connection closed` (exit 255).
  - Run `52208469653` FAILED at transport before remote deployment output after a short interval: `ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out` / `scp: Connection closed` (exit 255).
- All three failures occurred before the remote deployment step; no maintenance activation or production file/database change occurred. Production remains `main-6ba8f8042b59`, schema 66, maintenance inactive. Deployment is **BLOCKED on host SSH reachability**; retries stopped after three transport failures and the Administrator/operator must confirm host/network reachability and re-dispatch canonical `Deploy production` from `main` at the exact then-current `origin/main` SHA (which will include #1417/#1418 and this docs record; `392908a6` was current main only while these attempts ran) (no blind retry loop). Record the successful deploy run/SHA/smoke/deployment record here when completed; do not use the new CLI commands before that deploy succeeds.

## 4. Consolidated operator package (executable; operator actions only)

These commands are operator Host/WP-CLI or provider-console actions. The AI session never executes them against production. Run with the real administrator account (`--user=<administrator-id>`; production diagnostics show administrator id `1`; substitute the actual id if different) and preserve evidence without pasting secrets/PII.

### 4.1 O-1 — provision settlement actor and verify actual completion

1. Read-only status:
   `wp dzn-meet status --user=<administrator-id>`
   Record provider-evidence actor, settlement actor and pending-settlement count. Current evidence: provider true, settlement false, pending 0.
2. Provision the dedicated settlement actor (approved mechanism):
   `wp dzn-meet provision_attendance_actor --settlement-only --user=<administrator-id>`
3. Re-run `wp dzn-meet status --user=<administrator-id>`; confirm settlement actor configured/ready and provider-evidence actor unchanged. Do not widen any actor role/capability directly.
4. Run the read-only diagnostic or `wp dzn-meet settle_pending` only after verifying the actor status; inspect a real provider-evidenced completed class (or an operator-approved synthetic/real class where evidence qualifies) through delivery → attendance decision → Lesson completion → Finance snapshot → payability → statement line; record sanitized case/Lesson IDs and outcomes. If pending remains 0, check whether cases are `ready_for_review` (manual review required) or no qualifying provider evidence exists—never replay history blindly.

### 4.2 O-2 — recover the 19 legacy Introductory snapshots and 7 legacy exceptions

Run this **after** §3 deployment succeeds.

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
   Expect success `Immutable Finance snapshot #<id> captured ... payability=non_payable` (or the actual effective disposition). A refused attempt leaves durable exception evidence; fix rate/policy first, then retry once the prerequisite is satisfied. Re-running is idempotent and converges payability without duplicate snapshots.
3. Lesson 42 is a separate canonical completed Lesson anomaly (Teacher 15, Term 4, standard, `completed_at=null`) with no snapshot in the diagnostic. Also run the read-only report `wp dzn-finance backfill-snapshot 42 --user=<administrator-id>`; only if it reports `preflight=ok` with `finalised=true`, `rate=ok` (and applicable policy check) may you execute the confirm token; otherwise stop and escalate the canonical completion timestamp/linkage anomaly through record diagnostics/Finance without direct DB edits.
4. Open **Delnavazan → Finance → Reconciliation** and resolve the 7 legacy teacher-only exceptions (`FINEX000012`–`FINEX000018`) only when all affected Lessons (the 19 legacy Lessons above and Lesson 42 if applicable) have snapshots. If any affected Lesson still lacks a snapshot — whether capturable-but-uncaptured or blocked by a policy/rate/completion gap — leave the 7 legacy exceptions open and escalate through record diagnostics/Finance; do not resolve them. When all affected Lessons are captured, resolve the 7 rows with a short note recording the captured Lesson snapshot IDs and that the teacher-only rows are pre-fix legacy evidence. Rows 8/19 remain prior manual resolutions without capture audit (record ATF-004 status; if Teacher 28 still has a missing snapshot, run the report for the affected Lesson after identifying it from Finance preview; do not assume).
5. Verify: Finance Reconciliation open `snapshot_missing_for_lesson` = 0; each of the 19 Lessons (and Lesson 42 if captured) has exactly one snapshot; completed Legacy Lessons have payability evaluations; then generate/preview draft statements for Teachers 15/16/17/19/21/23/29 (and Teacher 28 if relevant) and issue only after the normal review. Do not fabricate snapshots/rates/policies or use direct SQL.

### 4.3 ATF-031 / DZN-STU-000035 — direct-Term actor and failed job retry

Run after §3 deployment succeeds.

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

Recording containment remains active (all upcoming classrooms disabled, provider control not verified). Operator/provider actions:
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

## 6. Remaining blockers and finding status

- No ORP finding is closed/waived/downgraded by this record. Consolidated GPT-6.2 cross-model review of temporary DeepSeek substitution reviews remains queued.
- O-1 settlement actor provisioning and actual completed-Lesson end-to-end verification pending operator.
- O-2 19 legacy snapshot captures and 7 legacy exception resolutions pending operator after deployment; any policy/rate gap must be recorded/fail closed.
- ATF-031 direct-Term actor provisioning + job 1 retry pending operator after deployment; DZN-STU-000035 projections remain divergent until activation succeeds.
- Production deploy target `392908a6` blocked by three SSH transport failures as of this record; production remains `main-6ba8f8042b59` schema 66 maintenance inactive; confirm host reachability with the provider/administrator before re-dispatching at the exact then-current `origin/main` SHA.
- Classroom/recording provider proof (ORP-CLS-003), O-5 host DB-client parity, and O-6 isolated restore rehearsal remain operator/provider actions; recovery readiness not claimed.
