# ATF-WP03 — Attendance Pipeline Evidence and Historical Recovery Analysis (2026-12-27)

**2026-12-28 operational-verification update:** production now serves **`main-5e8d111e8939`** (`5e8d111e8939e96f62098b11ecc80dbd20070a4f`, schema 66, maintenance inactive) from canonical deploy run `52212284036` SUCCESS (primary smoke PASS; post-deploy diagnostic `52212892845` SUCCESS). Diagnostic confirms provider-evidence actor true / settlement actor false / pending 0, cases settled 5 / ready_for_review 2 / adjudicated 2, conflicts 0, 9 attendance cases on completed Lessons with 9 snapshots and 8 payability facts, 25 canonical Lessons completed (24 with snapshots; missing snapshot Lesson 42), and 0 past-ended authorised Lessons without attendance case; Finance now reports 15 open snapshot exceptions (7 lessonless + 8 lesson-scoped, record `45` §4.2). O-1 settlement actor provisioning and actual new end-to-end completion verification remain operator actions (WP-CLI only; no protected workflow/UI path); all findings remain OPEN/unwaived. Finance O-2 evidence and the authoritative operator package are in [`45`](45-OPERATIONAL-VERIFICATION-AND-OPERATOR-PACKAGE-20261228.md).

**Status:** ATF-WP03 implementation, review, deployment and post-deploy read-only diagnostic evidence
record under the active freeze. PR #1408 is merged and deployed (`main-fb578857dc1d`) after exact-head
required CI 27/27 and temporary DeepSeek independent-session review APPROVED exact `bd131d43` (never
GPT-6.2 approval; consolidated GPT-6.2 cross-model review queued). ATF-029/043/044 remain **not
operationally verified or closed** pending operator O-1/O-2 evidence, verification of actual completed
Lessons end-to-end and formal/cross-model verification; all 57 findings remain OPEN/unwaived and all
ATF items are 1/58 operationally verified/closed (ATF-053 verified/closed; ATF-054–058 notification admin gaps registered subsequently; see coordination record [`43`](43-ATF-054-058-NOTIFICATION-ADMIN-GAPS-20261227.md)). No direct production database edit, interactive
production shell, secret access or blind historical settlement was performed by this session;
production changes were only the reviewed canonical deployment. **Post-deploy verification update (record [`44`](44-ATF-053-VERIFICATION-AND-OPERATOR-HANDOFF-20261227.md) initial; refreshed by record [`45`](45-OPERATIONAL-VERIFICATION-AND-OPERATOR-PACKAGE-20261228.md)):** production now serves **`main-5e8d111e8939`** via canonical deploy run `52212284036` SUCCESS (before `main-6ba8f8042b59`, schema 66/migrations 103 unchanged, primary smoke PASS, maintenance inactive; record `45` §3). Post-deploy read-only diagnostic run **`52212892845` SUCCESS** on 2026-12-28 (artifact `production-release-diagnostic-5e8d111e8939e96f62098b11ecc80dbd20070a4f`, ID `18016299396`; payload build `main-5e8d111e8939`) reports schema 66 valid, maintenance inactive, provider-evidence attendance actor true / settlement actor false / pending 0, attendance cases `settled: 5`, `ready_for_review: 2`, `adjudicated: 2`, conflicts 0, canonical Lessons completed **25** with **24** snapshots (missing snapshot Lesson 42), payability pending 0 / presumed 0, **15 open Finance snapshot exceptions** (7 lessonless + 8 lesson-scoped created by batch run 12), and recording containment active (upcoming 63 all disabled; active classrooms 25 configured / 71 disabled / 16 other / 0 reconciliation_failed; 12 recent blocked `meet_calendar_conference_mismatch`). Prior baseline diagnostic `52111516570` on `main-6ba8f804` (deploy `52106420796`) is historical. No per-Lesson completion or selector usage is verified by the aggregate diagnostic; operator O-1/O-2 and actual completed-Lesson verification remain pending. **ATF-053 final verification (record `44`):** protected test `52118646285` passed provider acceptance for both SMS templates (`provider_code: 0`, no 104/114) after the approved Iranian test recipient was configured through the authorised Notifications admin form and the Administrator confirmed both SMS received; post-success report `52118743085` found 0 candidates; ATF-053 is operationally verified/closed (ATF 1/58), while all 57 ORP findings remain OPEN/unwaived.

**Companion records:** [`41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md`](41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md)
§5.8/§6.2, [`39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md`](39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md)
§2 (O-1/O-2), [`10-REMEDIATION-REGISTER.md`](10-REMEDIATION-REGISTER.md) (`ORP-REM-042`).

## 1. Verified production facts available to the session

Post-deploy read-only production diagnostic run `52098069788` (2026-12-27) on deployed build
**`main-fb578857dc1d`** (`fb578857dc1d2d4ae3b10f169b33a66744612ccf`), schema 66, maintenance inactive
(artifact `production-release-diagnostic-fb578857dc1d2d4ae3b10f169b33a66744612ccf`, ID `17971965974`). Rows below preserve this historical 2026-12-27 baseline except the Finance-exceptions and Notification/recording containment rows, which explicitly cite post-deploy diagnostic `52212892845` (2026-12-28) on `main-5e8d111e8939`:

| Field | Observed value |
|---|---|
| Deployment build / runtime | `main-fb578857dc1d`; schema `66` valid; maintenance `inactive`; WP `7.2`; PHP CLI `8.1.34` |
| Attendance provider-evidence actor | configured `true` (structural check observed) |
| Attendance settlement actor | configured `false` |
| `canonical_attendance_cases` state distribution | `adjudicated: 2`, `ready_for_review: 1`, `settled: 4`; **no `settlement_pending`, no `open`** (7 total) |
| Attendance conflicts | `0` |
| Canonical Lessons | `authorised: 55`, `completed: 23` |
| Payability | `pending_total: 0`, `presumed_completion_review: 0` |
| Finance exceptions | Post-deploy diagnostic `52212892845` reports **15 open `snapshot_missing_for_lesson` rows** = 7 lessonless FINEX000012–18 + 8 lesson-scoped FINEX000020–27 created by batch run 12 (including Teacher 28 Lesson 138); 5 resolved rows (record `45` §4.2) |
| Notification/recording containment | Post-deploy `52212892845`: rule-engine cutover off/absent (17 processed events, no pending/overdue/retry deliveries); recording containment active (`policy=consent_first`, `provider_control_verified=false`, upcoming 63 total / 0 configured / 63 disabled, active classrooms configured 25 / disabled 71 / other 16 / reconciliation_failed 0, 12 recent blocked `meet_calendar_conference_mismatch`) |
| Migration/rollback/cron | 103 migration markers, lock absent, projection mismatch 0; rollback compatibility 0/true; cron `read_status=ok`, 49 valid events, 0 malformed |
| Teacher role integrity | 11 active principals / 11 present / 0 missing; native WordPress role edit audit unavailable |

The prior read-only diagnostic run `52071429210` on `main-353e7d5e4c98` reported the same aggregate
attendance/payability/Finance-exception counts. Both diagnostics are aggregate-only and do not
establish per-Lesson cause, per-Student identity, per-provider session mapping, selector usage on
actual classes, or a relationship between the 7 Finance exceptions and reported incomplete classes.
Those remain subject to O-1/O-2 read-only operator evidence.

## 2. Source-backed pipeline mapping

1. **Provider discovery:** `MeetAttendanceService::reconcileClassroom()` requires a classroom row,
   a conference record, and a successful provider participant listing; it lists participant
   sessions and calls `maybeIngest()` per session. Missing conference record, provider API failure,
   liaison-required-without-liaison, or provider-evidence actor unconfigured defers the session
   (`deferred`) and can raise alerts (`attendance_liaison_unresolved`, `attendance_actor_unconfigured`,
   `attendance_intake_failed`). Deferred sessions do not create an attendance case.
2. **Case admission and assessment:** `CanonicalAttendanceIntakeService::ingestProviderEvidence()`
   validates the prospective cutover policy and occurrence, records digest-only evidence, and
   assesses under the case's frozen rule. Current v3 (`canonical_attendance_presence_v3`) requires
   at least **2** non-liaison participants simultaneously present for at least **1200 seconds**
   inside `[scheduled_start − 1800s, scheduled_end + 1800s)`. Open/invalid/impossible intervals,
   provider evidence missing, participants below two, presence below threshold, lesson cancelled,
   an existing different outcome, or late evidence (Term closed) yield `ready_for_review`, not
   `settlement_pending`.
3. **Eligible evidence:** when assessment is eligible and the provider-evidence actor is the
   current actor, Phase P commits `settlement_pending` and cannot settle because
   `ProviderEvidenceSystemActor` deliberately lacks delivery/completion capabilities.
   `MeetAttendanceService::settlePending()` hands the durable case to
   `CanonicalAttendanceSettlementSystemActor`; if that actor is unconfigured it raises
   `attendance_settlement_actor_unconfigured`, marks the participant session deferred, and leaves
   the case in `settlement_pending`. The dedicated actor then invokes
   `CanonicalAttendanceIntakeService::settlePending()` → `CanonicalAttendanceSettlementService::settleDelivered()`,
   which records delivered via `CanonicalLessonDeliveryService`, completes via
   `CanonicalLessonAuthorityService`, and invokes
   `LessonFinanceOrchestrationService::captureAfterCompletion(..., 'attendance_settlement')`.
4. **Manual states and status authority:** `AdminAttendanceConfirmationService` exposes a
   controlled status selector (`delivered`, `student_no_show`, `interruption`,
   `teacher_non_delivery`, `review_required`, `record_no_change`, `reassess`) over the existing
   attendance/delivery/Lesson/Finance authorities (implemented/deployed in PR #1408; see §5). It
   does not write `completed` or Finance rows directly. The legacy `markAbsent()` command delegates
   to the same authority; the Active Enrolments split delivery form is removed in favour of the same
   selector. Duplicate settlement/completion/snapshot/obligation creation is prevented by the
   canonical idempotency keys and append-only outcome/decision chains; `teacher_non_delivery`
   creates an academy obligation and cannot be removed by the selector.

## 3. Why "pending settlements = 0" does not prove complete delivery

`pendingSettlementCount()` and the diagnostic `attendance_actors.pending_settlements_count` are a
narrow counter of attendance cases in `settlement_pending` (the repository counter additionally
requires a current applicable, unsuperseded schedule version; the release diagnostic counts the
state directly). A zero value is compatible with all of the following:

1. **The class has not occurred yet.** The 55 `authorised` Lessons include future scheduled
   occurrences with no attendance due.
2. **No eligible Meet evidence was ever admitted.** The class may have ended with no attendance
   case at all because: no conference record/provider conversation was available; provider
   reconciliation did not run or failed; the organizer/liaison account was unresolved; the
   provider-evidence actor was historically unconfigured; participant sessions remained open or
   below the v3 two-participant/1200-second threshold; or the occurrence predates the applicable
   cutover policy.
3. **A case exists but is not pending settlement.** At diagnostic `52098069788` the production
   distribution was 4 `settled`, 2 `adjudicated`, 1 `ready_for_review`, 0 `settlement_pending`;
   prior diagnostic `52111516570` reported 5 `settled`, 2 `adjudicated`, 1 `ready_for_review` (post-deploy `52212892845` now reports 5 `settled`, 2 `adjudicated`, 2 `ready_for_review`),
   0 `settlement_pending`. The two `ready_for_review` cases (post-deploy `52212892845`; prior `52111516570` had one) and two adjudicated cases require
   review/verification (and may correspond to reported incomplete classes or to historical
   exceptions), not blind settlement.
4. **Evidence exists on a superseded/historical schedule version.** A case bound to a revised
   schedule version is historical and excluded from the current-applicable pending counter.
5. **Settlement/finalisation happened partially or outside attendance.** Completed Lessons may
   lack an immutable Finance snapshot or payable evaluation (post-deploy diagnostic `52212892845`
   reports **15 open** `snapshot_missing_for_lesson` exceptions = 7 lessonless FINEX000012–18 +
   8 lesson-scoped FINEX000020–27 created by batch run 12 including Teacher 28 Lesson 138;
   record `45` §4.2 supersedes the earlier unverified relation with 19 legacy Introductory Lessons,
   canonical Lesson 42 and Lesson 138). Presumed completion is deliberately pending-review rather
   than payable; production currently reports `presumed_completion_review: 0`.

Therefore the missing settlement actor remains a real operational gap (O-1) and must be provisioned
through the approved mechanism, but it does not by itself explain the reported incomplete classes:
the historical classification requires per-Lesson evidence from the operator.

## 4. Required O-1 / O-2 read-only evidence package

All fields are aggregate counts/booleans or authorized workspace states only; no names, contact
details, raw provider payloads, credentials or direct database edits.

### 4.1 O-1 actor readiness and pipeline classification

1. Run read-only `wp dzn-meet status` and record only: Provider evidence actor, Settlement actor,
   Pending settlements, Open Meet alerts count, Organizer liaisons count, and worker scheduled
   boolean. Then follow the existing O-1 procedure in record `39` §2: if the provider-evidence
   actor is ready, provision with `wp dzn-meet provision_attendance_actor --settlement-only
   --user=<administrator_id>`; re-run status. Do not run `wp dzn-meet settle_pending` unless the
   fresh status shows pending > 0 and eligibility/duplicate checks are complete.
2. After provisioning, provide the fresh read-only release diagnostic aggregate and the
   `attendance_cases` state distribution (`open`, `ready_for_review`, `settlement_pending`,
   `settled`, `adjudicated`, `closed_no_change`) plus conflicts count.
3. For canonical **standard** Lessons only, provide sanitized counts split by:
   - lifecycle state (`authorised`, `completed`, `cancelled`) × whether the applicable schedule
     ended before now × whether an applicable attendance case exists × whether an applicable
     delivery outcome exists × whether a Finance snapshot/payability evaluation exists;
   - past-ended `authorised` Lessons with no attendance case, broken out by whether a Meet
     classroom/conference record exists, and participant-session mapping-state counts
     (`verified_ingested`, `observed_ingested`, `verified_intake_deferred`,
     `settlement_pending`, `liaison_unresolved`, `intake_failed`, `deferred`, `observed`).
4. For every attendance case: sanitized state, rule version, latest assessment anomaly codes,
   case→Lesson schedule applicability, effective delivery outcome, Lesson lifecycle state,
   and whether a Finance snapshot/payability evaluation/statement line exists. No free-text notes
   or raw evidence references.
5. Classify every affected historical Lesson into: future/not due; occurred-no-evidence; occurred
   `ready_for_review`; occurred `adjudicated`; occurred `settled` but downstream mismatch; or
   Finance-exception-linked only where O-2 establishes the exact Lesson. Recover only classes with
   valid provider/staff evidence through the canonical attendance status selector or the
   dedicated settlement actor after eligibility checks; never bulk replay or fabricate evidence.

### 4.2 O-2 Finance exception linkage

Record for rows 12–18 (and prior resolved rows): reference code, safe detail, timestamps,
teacher/lesson/statement IDs, resolution history, related Finance commands/audits/snapshots/
statements, and whether any affected Lesson corresponds to O-1's affected historical Lessons. Do
not resolve or dismiss exceptions to clear warnings; no snapshot is fabricated.

## 5. Implementation status and acceptance layers

- **Source implementation (PR #1408, merged `fb578857dc1d2d4ae3b10f169b33a66744612ccf`):**
  canonical attendance status selector in Academy Classes and Active Enrolments class detail;
  current canonical state displayed; correction reason/evidence required; append-only
  administrator audit with verbatim validated reason, HMAC reference digest and surfaced
  `attendance_status_audit_failed` on insert failure; delivered/no-show/interruption via canonical
  delivery/completion/Finance orchestration; non-delivery/review/no-change/reassess via Phase-P
  intake; academy obligation and completion-reconciliation protections; deterministic idempotent
  replay with prior-outcome-bound settlement keys and no-op convergence on matching outcomes;
  bounded fresh-version retry when closing an existing attendance case with honest
  `case_close_pending`/`dzn_attendance_case_close_pending` reporting if still stale; legacy
  `markAbsent()`/`class_delivery`/`class_attendance` delegate to the unified authority; Classes tab
  includes completed ended Lessons with cancelled-label precedence; dialog selector resets on open.
  Contract, UI-unit and runtime coverage exercises statuses, transitions, audit failure/replay,
  Finance snapshot/payability/statement, replacement/obligation invariants, role permissions and
  concurrency. Residual reviewer advisories (non-blocking): dead final-state guard after
  `submitClaim()`, non-stale case-close failure after canonical writes remains a partial-success
  edge, and a ~61-second runtime fixture wait.
- **Independent review:** temporary DeepSeek independent-session review on
  `deepseek/deepseek-flash#max` (child `ses_d497dd48fffe58NgWcotGbzbDd`; never GPT-6.2 approval)
  returned CHANGES_REQUIRED on cycles 1–2 (`d60f3bea`, `f19327f5`) and **APPROVED** exact head
  `bd131d43205c9ae8638ce6deea1be9790a26e108` on cycle 3 with advisories only. Approval applies only
  to exact `bd131d43`; consolidated GPT-6.2 cross-model review remains queued.
- **CI/regression:** exact-head PR runtime gate run `52081151906` **27/27 SUCCESS** for `bd131d43`
  including `PHP source contracts` and `Post-intro runtime lifecycle`; post-merge `main` PR runtime
  gate run `52082509157` SUCCESS for `fb578857`. Local gate checks ran natively on PHP 8.3.35
  (Docker unavailable) and are recorded in PR #1408; they do not substitute for CI.
- **Deployment:** canonical `Deploy production` run `52097702545` SUCCESS for exact `main`
  `fb578857dc1d2d4ae3b10f169b33a66744612ccf`: before `main-353e7d5e4c98`, after
  **`main-fb578857dc1d`**, schema 66 unchanged, 103 migrations unchanged,
  `db_compatibility=unchanged`, primary smoke PASS, confirmation skipped, maintenance
  `not_required`/inactive; deployment artifact
  `production-deployment-fb578857dc1d2d4ae3b10f169b33a66744612ccf` (ID `17971581650`) and release
  artifact `production-release-fb578857dc1d2d4ae3b10f169b33a66744612ccf` (ID `17971192792`);
  archive SHA-256 `fa18c53c753495e7e06ac77985df4ff76a08d400e73cbf75a2bf7628296b198b`; backup
  `/home/delnavaz/backups/delnavazan-production-cutover/20261227T105442Z-551999-fb578857dc1d2d4ae3b10f169b33a66744612ccf`.
- **Post-deploy read-only diagnostic:** run `52098069788` SUCCESS on exact `main-fb578857dc1d`;
  aggregate facts in §1. It verifies build/schema/maintenance and aggregate state only; it does not
  verify remediation/selector usage or finding closure.
- **Operational verification / formal closure:** **not performed**; ATF-029/043/044 remain
  registered/not operationally verified, ORP-CLS-001 and all 57 findings remain OPEN/unwaived, and
  completion requires O-1 actor provisioning/readiness, O-2 Finance exception evidence, review of
  actual completed Lessons end-to-end (delivery → completion → Finance snapshot/payability →
  statement), and formal/cross-model verification.
