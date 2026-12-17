# DZN-ORP-001 — Remediation Register

**Phase:** 6 — Defect remediation and architectural hardening (not started; awaiting approved Stage A
findings)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17

This register is the authoritative record of approved remediation work. No remediation is
authorised until consolidated Stage A findings are approved by the Academy Administrator (except
emergency containment through the existing authorised incident process, recorded in §5).

## 1. Rules

- Every remediation item traces to exactly one or more approved findings in `08-AUDIT-FINDINGS.md`,
  a verified resilience requirement, or a documented operational necessity.
- One concern per PR; minimal, reviewable diff; no unrelated features, speculative refactors,
  formatting churn or wholesale rewrite.
- Prefer systemic root-cause correction over symptom patching; identify the single authoritative
  owner for the corrected behaviour.
- Critical operations require transaction integrity/atomicity, idempotency, concurrency protection,
  durable workflow state, structured error handling with correlation, bounded retries and
  post-recovery verification as applicable.
- Every remediation includes a regression test that fails before the fix (where feasible) and
  passes after; the independent reviewer verifies the fix and regression protection for
  comprehensive/high-risk changes per `AGENTS.md` §1.6.
- Required checks and production safety are never bypassed. Database or data corrections are
  separate, backed up, reviewed, tested and authorised.
- Deferred non-critical improvements stay in the backlog with a finding/risk reference; they are
  not silently dropped.

## 2. Remediation lifecycle

**Assurance status** (separate from merge state):
`PROPOSED` → `APPROVED_FOR_STAGE_B` → `IN_PROGRESS` → `IMPLEMENTED_CHECKS_GREEN` →
`REVIEWER_VERIFIED` → `CLOSED`; alternatives: `DEFERRED_BACKLOG`, `RISK_ACCEPTED_BY_ADMIN`,
`DUPLICATE`, `ROLLED_BACK`.

**Merge status** (tracked separately): `NOT_OPENED`, `DRAFT_PR`, `OPEN_PR`, `MERGED`, `DEPLOYED`
(plus production SHA/verification where applicable). A merged PR only updates merge status; it
does **not** advance assurance to `REVIEWER_VERIFIED` or `CLOSED`, close the finding, or pass a
Phase 6 gate. An `AGENTS.md` §1.6 PR merge completion path is never remediation closure or
independent verification. A merged fix without independent verification stays
`IMPLEMENTED_CHECKS_GREEN` (finding `FIXED_PENDING_VERIFICATION`) until the independent reviewer
verifies that exact fix and regression protection.

A remediation is `CLOSED` only with: merged PR URL and head SHA (merge status `MERGED`/`DEPLOYED`),
required checks green at that exact SHA, **independent reviewer `APPROVED`/verified evidence for
the exact fix revision**, regression test location/result, deployment state (production SHA if
deployed or docs-only no deploy), post-deploy verification where applicable, and finding
resolution evidence. If the reviewer is unavailable, the remediation stays open pending
independent verification; it is not closed by merge exception.

## 3. Remediation item template

| Field | Content |
|---|---|
| Remediation ID | `ORP-REM-NNN` |
| Finding(s) | `ORP-*-NNN` IDs |
| Approved scope | Exact change boundary and what is excluded |
| Root-cause fix | Systemic correction and authoritative owner |
| Risk / rollback | Production/security/data impact, rollback plan, migration compatibility |
| Regression test | Test file/case(s) and expected failure-before/pass-after evidence |
| Reviewer | Verdict, reviewed revision, findings disposition |
| Checks | Commands and environment; CI run URL and exact SHA |
| Deployment | Production SHA / not deployed reason / post-deploy smoke |
| Assurance status | Lifecycle state (`PROPOSED` … `CLOSED`) |
| Merge status | `NOT_OPENED` / `DRAFT_PR` / `OPEN_PR` / `MERGED` / `DEPLOYED` (separate from assurance) |
| Evidence links | PR, commits, runs, artifacts, audit events |

## 4. Active remediation items

*None. Stage A has not concluded and Stage B remediation is not authorised.*

| ID | Finding(s) | Title | Priority | Status | Owner | PR / SHA | Notes |
|---|---|---|---|---|---|---|---|
| — | — | — | — | — | — | — | — |

## 5. Emergency containment log

Active production P0 risks may be contained earlier through the existing authorised incident /
rollback / guarded corrective process with explicit approval as required. Record every action here
and create the corresponding finding/incident evidence.

| Date | Incident/finding | Containment action | Authorisation | Workflow run / audit event | Outcome |
|---|---|---|---|---|---|
| — | — | — | — | — | — |

## 6. Deferred backlog

Non-critical improvements identified during audit that are not required for certification are
recorded here with rationale and risk acceptance/owner.

| ID | Finding/requirement | Reason deferred | Risk accepted by | Review trigger |
|---|---|---|---|---|
| — | — | — | — | — |

## 7. Stage B entry condition

- [ ] Stage A consolidated findings and executive report completed (`08-AUDIT-FINDINGS.md` §6).
- [ ] Independent reviewer challenged completeness and reproduced significant findings.
- [ ] Administrator approved the consolidated findings and remediation scope.
- [ ] Feature freeze remains active with exception process.
- [ ] Isolated test/changes environment and rollback/backup path ready for any data-affecting
      correction.
