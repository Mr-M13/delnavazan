# ATF-WP03 — Attendance Pipeline Evidence and Historical Recovery Analysis (2026-12-27)

**Status:** Working source and diagnostic evidence record under the active freeze. All 57 findings
remain OPEN/unwaived, all ATF items remain 0/52 operationally verified/closed, and no production
write, database edit, secret access or blind historical settlement was performed by this session.

**Companion records:** [`41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md`](41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md)
§5.8/§6.2, [`39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md`](39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md)
§2 (O-1/O-2), [`10-REMEDIATION-REGISTER.md`](10-REMEDIATION-REGISTER.md) (`ORP-REM-042`).

## 1. Verified production facts available to the session

Read-only production diagnostic run `52071429210` on deployed build **`main-353e7d5e4c98`**
(`353e7d5e4c98c2c6d23001c76bf86866c029506f`), schema 66, maintenance inactive (artifact
`production-release-diagnostic-353e7d5e4c98c2c6d23001c76bf86866c029506f`):

| Field | Observed value |
|---|---|
| Attendance provider-evidence actor | configured `true` (structural check observed) |
| Attendance settlement actor | configured `false` |
| `canonical_attendance_cases` state distribution | `adjudicated: 2`, `ready_for_review: 1`, `settled: 4`; **no `settlement_pending`, no `open`** (7 total) |
| Attendance conflicts | `0` |
| Canonical Lessons | `authorised: 55`, `completed: 23` |
| Payability | `pending_total: 0`, `presumed_completion_review: 0` |
| Finance exceptions | 7 open pre-existing lesson-less `snapshot_missing_for_lesson` rows (aggregate; prior ATF evidence IDs 12–18 are not re-identified by the diagnostic) |
| Notification/recording containment | rule-engine cutover off/absent; recording containment active (`provider_control_verified=false`) |

The diagnostic is aggregate-only and does not establish per-Lesson cause, per-Student identity,
per-provider session mapping, or a relationship between the 7 Finance exceptions and reported
incomplete classes. Those remain subject to O-1/O-2 read-only operator evidence.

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
4. **Manual states and status authority:** `AdminAttendanceConfirmationService` now exposes a
   controlled status selector (`delivered`, `student_no_show`, `interruption`,
   `teacher_non_delivery`, `review_required`, `record_no_change`, `reassess`) over the existing
   attendance/delivery/Lesson/Finance authorities (implementation under review; see §5). It does
   not write `completed` or Finance rows directly. The legacy `markAbsent()` command delegates to
   the same authority; the Active Enrolments split delivery form is removed in favour of the same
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
3. **A case exists but is not pending settlement.** The production distribution is 4 `settled`,
   2 `adjudicated`, 1 `ready_for_review`, 0 `settlement_pending`. The one `ready_for_review` case
   and two adjudicated cases require review/verification (and may correspond to reported
   incomplete classes or to historical exceptions), not blind settlement.
4. **Evidence exists on a superseded/historical schedule version.** A case bound to a revised
   schedule version is historical and excluded from the current-applicable pending counter.
5. **Settlement/finalisation happened partially or outside attendance.** Completed Lessons may
   lack an immutable Finance snapshot or payable evaluation (the 7 open
   `snapshot_missing_for_lesson` exceptions are the known aggregate case; their exact Lesson
   relation is unverified pending O-2). Presumed completion is deliberately pending-review rather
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

- **Source implementation (branch `fix/orp-atf-wp03-attendance-status-20261227`):** canonical
  attendance status selector in Academy Classes and Active Enrolments class detail; correction
  reason/evidence required; append-only administrator audit; delivered/no-show/interruption via
  canonical delivery/completion/Finance orchestration; non-delivery/review/no-change/reassess via
  Phase-P intake; obligation and completion-reconciliation protections; deterministic idempotent
  replay; runtime coverage for statuses, transitions, audit, Finance snapshot/payability/statement
  and replacement/obligation invariants. This is **implementation only** until merged, deployed,
  independently reviewed and operationally verified.
- **Independent review:** temporary DeepSeek independent-session review (never GPT-6.2 approval;
  consolidated GPT-6.2 review remains queued) required before merge per AGENTS.md §1.6.
- **CI/regression:** exact-head required GitHub checks required; local lint/contracts are not a
  substitute.
- **Deployment:** not yet deployed by this session; production currently serves
  `main-353e7d5e4c98`.
- **Operational verification / formal closure:** **not performed**; ATF-029/043/044 remain
  registered, findings remain OPEN/unwaived, and completion requires O-1/O-2 operator evidence,
  deployed-build read-only verification, review of actual completed Lessons end-to-end, and formal
  verification.
