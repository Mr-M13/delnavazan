# DZN-ORP-001 — Audit Findings Register

**Phase:** 3–5 — Audit, testing and findings (register operational; no new ORP audit findings yet)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17

This register is the single authoritative record of findings for DZN-ORP-001. The prior
`docs/engineering/RELIABILITY-PROGRAMME-REGISTER-20261214.md` remains authoritative for its own
historical submission; items from it are listed below as **inherited seeds** to be independently
revalidated and, if still open, adopted under a new `ORP-*` ID with fresh evidence. They are not
silently closed or duplicated.

## 1. Classification and severity

Classification:
- **CONFIRMED_DEFECT** — demonstrated behaviour violating a rule/invariant or causing an evidenced
  failure, reproduced with evidence.
- **POTENTIAL_RISK** — plausible failure with supporting code/config evidence but not fully
  reproduced.
- **MAINTAINABILITY_CONCERN** — not currently a defect but increases defect/operational risk.
- **UNVERIFIED_AREA** — could not be tested/observed with available access/environment.
- **OBSERVATION** — informational, no action currently required.
- **NOT_A_DEFECT** — investigated and ruled out (record evidence for closure).

Severity:
- **P0 critical** — data loss/corruption, financial corruption, serious security compromise, or
  platform-wide outage risk. Immediate containment/remediation; blocks certification.
- **P1 high** — major workflow failure or significant financial/security exposure. Resolve before
  certification; blocks certification if unresolved.
- **P2 moderate** — limited impact, recoverable, or significant maintainability risk. Resolve or
  formally accept residual risk with Administrator approval.
- **P3 low** — minor usability/cosmetic/non-critical debt. Fix when justified or defer with record.

Status workflow: `OPEN` → `TRIAGED` → `CONFIRMED` / `POTENTIAL` / `MAINTAINABILITY` /
`UNVERIFIED` → `REMEDIATION_PLANNED` → `IN_REMEDIATION` → `FIXED_PENDING_VERIFICATION` →
`REVIEWER_VERIFIED` → `CLOSED`; alternatives: `RISK_ACCEPTED`, `DEFERRED`, `DUPLICATE`,
`NOT_A_DEFECT`.

## 2. Required finding fields

Each finding must record:

| Field | Content |
|---|---|
| ID | `ORP-<DOMAIN>-NNN` (domains: BKG, ENR, FIN, NOT, CLS, REC, SEC, OPS, INFRA, DEP, DATA, GOV, UX) |
| Title | Concise defect/risk statement |
| Subsystem | Component/workflow/rule/invariant IDs |
| Classification | Confirmed defect / potential risk / maintainability concern / unverified area |
| Severity | P0 / P1 / P2 / P3 |
| Status | Workflow status |
| Description | What is wrong or at risk |
| Evidence | Reproducible commands, file/line references, test output, API/read-only DB evidence, sanitised logs |
| Root cause | Established cause (or "not established" with hypotheses) |
| Business impact | Effect on students, teachers, finance, privacy, operations |
| Existing protection | Guards, tests, monitoring, manual controls already present |
| Proposed correction | Systemic fix, alternatives, scope, rollback |
| Regression test required | Test name/location/invariant assertion |
| Reviewer decision | Verified / challenged / reproduced / severity change with rationale |
| Resolution evidence | PR/hash, test run, CI run URL, verification date and reviewer verification |

Findings must never contain secrets, credential values or unnecessary personal data.

## 3. Current ORP findings

*No new ORP-confirmed audit findings have been entered yet. Stage A audit/testing has not commenced
beyond baseline documentation.*

| ID | Title | Subsystem | Classification | Severity | Status | Owner | Linked rules/invariants |
|---|---|---|---|---|---|---|---|
| — | — | — | — | — | — | — | — |

## 4. Inherited seeds from prior reliability register (to revalidate)

Source: `docs/engineering/RELIABILITY-PROGRAMME-REGISTER-20261214.md` (v1.1, 2026-12-16). Revalidate
under ORP against the current baseline before assigning ORP IDs or closing.

| Prior ID | Prior status | Description (summary) | Preliminary ORP domain | Revalidation action | ORP disposition |
|---|---|---|---|---|---|
| BASE-04 | Open/partial | Latest backup point freshness and restore rehearsal not independently verified. | OPS / INFRA | Check host backup status/manifests via approved read-only evidence; plan restore rehearsal in isolated env (Phase 9). | Pending (ORP-RISK-004) |
| OPS-01 | Unverified | Worker/background-job health and monitoring; detection if scheduled worker stops. | OPS | Inspect worker registrations, heartbeats, failure detection; FS-08. | Pending |
| OPS-02 | Unverified | Diagnostics visibility for worker failures. | OPS | Verify failure state/diagnostics visibility; failed-operation register requirement. | Pending |
| OPS-03 | Not started | Unified recovery workspace / failed-operation handling. | OPS | Phase 8 reconciliation/recovery design and implementation. | Pending |
| OPS-05 | Partial | Playback replay-marker concurrency/cleanup and separate gateway deployment. | REC / OPS | Code/runtime inspection of playback gateway and marker lifecycle; deployment review. | Pending |
| NOT-01 | Partial (partially resolved #1107) | Independent transport outcomes / durable allocation-SMS attempt; accepted vs delivered must be accurate. | NOT | Inspect current notification delivery/receipt path against claims; failure-injection test FS-06/FS-07. | Pending |
| NOT-02 | Open/partial | Live provider hand-off and mailbox placement evidence not provable from repo/CI. | NOT / OPS | Operator test via Notifications external-channel test panel; record evidence for P0-2; Phase 7 notification monitoring. | Pending |
| BK-02 | Partial | Booking idempotent retry corrective. | BKG | Inspect booking confirmation/payment retry path, concurrent retry and replay tests. | Pending |
| SEC-03 | Open/unverified | Page-level CSP requires browser-verified evidence. | SEC | Browser verification with security header evidence on real pages/portals; Phase 4 browser testing. | Pending |
| SEC-04 | Open | Host bind/proxy configuration concern. | INFRA / SEC | Host/proxy configuration review via approved read-only evidence. | Pending |
| SEC-07 | Open | GitHub Actions not pinned to commit SHAs (supply-chain hardening). | SEC / GOV | Supply-chain review; if approved, separate governance/workflow PR must keep AGENTS.md in sync. | Pending |
| STATE-01 | Confirmed defect (prior) | Four competing term-progress calculations causing architecture inconsistency/possible display/state errors. | ENR / DATA | Reproduce against current `main`; map all progress calculations and authoritative owner; if confirmed adopt ORP finding and remediate. | Pending revalidation |
| DEBT-01 | Open | Component provenance concern (prior register). | GOV / ARCH | Verify ownership/provenance evidence in Phase 1 inventory. | Pending |
| DEBT-02 | Open | Obsolete code concern (prior register). | ARCH / DEBT | Usage evidence before any removal; no automatic deletion. | Pending |
| REL-02 | Open | Failure-injection matrix missing. | TEST / OPS | Covered by Phase 4 mandatory FS-01..FS-15 in `09-TEST-TRACEABILITY-MATRIX.md`. | Pending |

## 5. Audit evidence index (to populate in Phase 3/4)

For each audit workstream record evidence location and explicit unverified list:

| Workstream | Evidence artifacts | Completed date | Reviewer | Explicitly unverified |
|---|---|---|---|---|
| Source code | — | — | — | — |
| Database/data | — | — | — | — |
| Financial | — | — | — | — |
| Security/privacy | — | — | — | — |
| Performance | — | — | — | — |
| Infrastructure/deployment | — | — | — | — |
| Functional/failure/recovery testing | — | — | — | — |
| Browser/device/accessibility | — | — | — | — |

## 6. Stage A executive summary (to complete before Stage B approval)

To be completed after Phase 5 review:
- Confirmed defects by severity and subsystem.
- Financial risks and security/privacy risks.
- Unverified areas and why.
- Root-cause themes and systemic corrections proposed.
- Estimated remediation effort and recommended priority order.
- Reviewer challenges and Administrator decision record.

**Status:** Not yet produced. Stage A has not concluded; Stage B remediation is not authorised.
