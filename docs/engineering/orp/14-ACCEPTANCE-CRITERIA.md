# DZN-ORP-001 — Acceptance Criteria and Certification Register

**Phase:** 10 certification criteria (defined; 0 / 26 met)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17

Final certification is a formal assurance statement: critical operations are reliable, failures are
detectable, recoverable failures are handled safely, unresolved failures are escalated and future
development is governed safely. It **does not** mean the platform is bug-free.

## 1. Certification register (0 / 26)

**Legend:** `MET`, `NOT_MET`, `IN_PROGRESS`, `NOT_VERIFIED`, `BLOCKED`. Independent reviewer must
verify each criterion from actual evidence, not only implementer summaries; the Academy
Administrator must approve final certification and residual risks.

### Defects and testing — 0 / 5

| ID | Criterion | Status | Required evidence |
|---|---|---|---|
| DT-01 | No unresolved confirmed P0 defect or risk remains at certification. | NOT_MET | Findings register shows zero open P0 with reviewer verification; any emergency residual escalated and not certifiable. |
| DT-02 | No unresolved confirmed P1 defect remains at certification. | NOT_MET | Findings register shows zero open confirmed P1, each closed by verified fix/regression. Any proposed non-P1 reclassification requires reviewer-verified evidence of actual lower severity (never a waiver for critical financial/security defects); P1 cannot be risk-accepted to bypass certification. |
| DT-03 | Critical workflows are independently verified (not only implementer tests/summary). | NOT_MET | Phase 4 evidence + reviewer independent inspection/reproduction of critical workflows. |
| DT-04 | Every confirmed critical defect has regression protection that fails before the fix and passes after. | NOT_MET | Remediation register with test names/results and reviewer verification. |
| DT-05 | Concurrency and failure-injection tests pass for all mandatory scenarios (FS-01..FS-15) with reproducible evidence. | NOT_MET | Phase 4 FS matrix results; no failing mandatory scenario left unaddressed. |

### Financial and data integrity — 0 / 4

| ID | Criterion | Status | Required evidence |
|---|---|---|---|
| FD-01 | No unexplained financial discrepancy exists; authoritative payments/refunds/instalments reconcile with internal records and entitlements. | NOT_MET | Financial audit + reconciliation report/exception register with all exceptions explained/resolved or accepted with Administrator approval (and no unresolved critical/financial P0/P1). |
| FD-02 | Duplicate/repeated/delayed payment and webhook handling is idempotent and verified (no duplicate financial records/outcomes). | NOT_MET | FS-02/FS-15 tests, finance audit evidence, reviewer verification. |
| FD-03 | Instalment totals, currency/rounding, discounts and refund calculations reconcile with agreed amounts and limits (no over-refund). | NOT_MET | Unit/property/calculation tests per currency/plan, refund concurrency, persisted-plan reconciliation evidence. |
| FD-04 | Every financial transaction is traceable to its authoritative payment record and resulting entitlement, including manual corrections with audit. | NOT_MET | Traceability sample/automated reconciliation + finance audit evidence; manual correction audit check. |

### Security and privacy — 0 / 3

| ID | Criterion | Status | Required evidence |
|---|---|---|---|
| SP-01 | Authentication, authorisation, nonce/capability, API, webhook signature/replay, secrets and dependency security findings in the approved scope are remediated/verified, with no unresolved critical/high security defect. | NOT_MET | Security audit report mapped to OWASP ASVS/Top 10 domains; findings closed/reviewer verified; secret scanning/supply-chain review evidence. |
| SP-02 | Recording/privacy consent, data minimisation, access control and log redaction are verified; no unauthorised data/recording access and no credential/PII leakage. | NOT_MET | Separate evidences: consent lifecycle + recording access authorisation tests, data-minimisation/privacy flow audit, and log redaction verification across logs/audit/exports. FS-10 upload-interruption preservation is NOT evidence for access/consent/redaction. |
| SP-03 | Australian/international student privacy obligations and retention/recording/AI processing are reviewed (with professional legal review where uncertain), with residual risk documented and accepted. | NOT_MET | Privacy audit evidence, legal-review referral outcome/assumptions, residual risk register accepted by Administrator. |

### Operational resilience — 0 / 5

| ID | Criterion | Status | Required evidence |
|---|---|---|---|
| OR-01 | Critical business invariants and incomplete operations are continuously monitored with meaningful health indicators and failure detection. | NOT_MET | Phase 7 monitoring evidence + System Health dashboard using real data; INV mapping; failure detection tests. |
| OR-02 | Reconciliation engine comparisons are implemented across all 8 domains and graduated recovery policies (Levels 1–4) are tested, including safe automatic recovery and escalation. | NOT_MET | Phase 8 reconciliation/recovery design + tests for each recoverable critical failure; Level 3/4 escalation checks. |
| OR-03 | Failed background operations/dead-letter register retains context, attempt history and recovery actions and remains visible until verified resolved. | NOT_MET | Phase 8 failed-operation register evidence + worker stop/backlog test (FS-08). |
| OR-04 | At least one availability/alerting mechanism independent of Delnavazan exists and escalation is tested; critical incident detection target verified/measured. | NOT_MET | Independent probe/alert configuration evidence + detection timing test and escalation exercise. |
| OR-05 | Operations Centre health dashboard and outcome monitoring (including notification dispatch vs inbox placement distinction) are operational, with SLO measurements tracking targets. | NOT_MET | Dashboard evidence, SLO report vs targets, notification delivery evidence (P0-2). |

### Infrastructure and deployment — 0 / 4

| ID | Criterion | Status | Required evidence |
|---|---|---|---|
| INF-01 | Production deployment remains safe and planned rollback is demonstrated (risk-based gate, migration compatibility, pre-deploy backup, post-deploy smoke, guarded app rollback/operator path). | NOT_MET | Phase 9 deployment rollback demonstration with workflow/run evidence and timings. |
| INF-02 | Backup coverage is verified for database, code, config, uploads, recordings/transcripts and operational docs; backup freshness is monitored and a restore into an isolated environment is demonstrated within validated RPO/RTO (or approved target). | NOT_MET | Phase 9 restore rehearsal evidence, backup manifest/freshness monitoring, RPO/RTO measurement, offsite/residual risk decision. |
| INF-03 | Single points of failure (host, Pi, workers, gateway/archiver, credentials, integrations, admin/GitHub identity) are addressed or proportionately monitored with documented recovery. | NOT_MET | Phase 9 SPOF analysis and recovery/monitoring evidence; accepted residual risks listed. |
| INF-04 | Hosting/runtime baseline (PHP workers, DB health, cron/workers, SSL/DNS, storage, logs, external connectivity) is documented and monitored, and simplified deployment retains safeguards without weakening checks. | NOT_MET | Phase 0/3/9 host evidence, monitoring evidence, deployment audit conclusion. |

### Handover — 0 / 5

| ID | Criterion | Status | Required evidence |
|---|---|---|---|
| HO-01 | Verified architecture/inventory, business rules, workflows and invariants are complete, approved and free of unresolved contradictions. | NOT_MET | Phase 1–2 gate approvals, reviewer verification, Administrator rule approvals; `02`–`06` complete. |
| HO-02 | Full requirements-to-test traceability matrix is populated with evidence for all critical rules/workflows/invariants and mandatory failure scenarios. | NOT_MET | `09-TEST-TRACEABILITY-MATRIX.md` complete; no critical requirement without verified test/reasoned limitation. |
| HO-03 | Incident-response runbooks, disaster-recovery plan and operational handbook are complete, exercised and agreed; routine assurance cadence is operational. | NOT_MET | Exercised runbooks/DR evidence; handbook approval; ongoing checks/reports live. |
| HO-04 | Approved monitored production soak of at least 7 days (preferably 14) has completed while serving real students/teachers with freeze active, covering outcomes/errors/recovery/performance/financial reconciliation. | NOT_MET | `16-FINAL-CERTIFICATION.md` soak report with dates, monitoring evidence, incidents during soak, outcomes and reviewer assessment. |
| HO-05 | Residual risks and independent final certification report are complete; permanent change-governance requirements are embedded; the certification decision packet is ready for the Academy Administrator. (Final certification approval is the Phase 10 decision taken after all 26 criteria are MET and the reviewer report is complete—it is not evidence required for HO-05 or to qualify for that same decision.) | NOT_MET | Complete `16-FINAL-CERTIFICATION.md` evidence packet, residual risk register, updated governance docs merged through their own PRs. The final approval itself is recorded in Phase 10 after 26/26 + independent verification, before the phase gate passes. |

## 2. Hard stops

Certification cannot be granted if any of the following is true, regardless of aggregate score:
- Any unresolved confirmed P0 critical defect/risk.
- Any unresolved confirmed P1 high defect/risk. P1 must be fixed and reviewer-verified; only reviewer-verified evidence of genuine lower severity can reclassify it, and critical financial/security defects are never waived. P2 residual risk acceptance with Administrator approval does not apply to P1.
- Required production smoke/checks failing, pending or skipped.
- Financial reconciliation has unexplained discrepancies or unresolved duplicate processing.
- Restore/rollback or mandatory failure-scenario evidence is missing/faked.
- Production soak not completed with real operation monitoring.
- Administrator has not approved final certification/residual risks.

## 3. Reliability scorecard maturity model

Score each of the 10 areas on a 0–5 level using evidence; aggregate never compensates for an
unresolved critical financial/security defect.

**Rubric levels:**
- **0 — Absent/unknown:** no documented control or evidence.
- **1 — Ad hoc:** informal/manual, undocumented, unverified.
- **2 — Defined:** documented approach/owners exist, limited evidence/coverage.
- **3 — Implemented:** controls exist for main paths, tested in places, gaps known.
- **4 — Verified:** consistent implementation, independent verification, measurable evidence and
  regression protection, monitoring in place, exceptions handled.
- **5 — Continuous assurance:** automated outcome monitoring/recovery, regular exercised DR/audits,
  evidence-driven improvement, resilience maintained through change governance.

| # | Area | Evidence basis | Baseline (0–5) | Target (0–5) |
|---|---|---|---|---|
| 1 | Architecture and maintainability | Verified inventory/dependency map, single business authorities, legacy bounded, complexity managed | TBD (Phase 1/3 evidence) | 4 |
| 2 | Business logic assurance | Approved rules/workflows/invariants, executable invariant checks, regression coverage | TBD | 4 |
| 3 | Financial integrity | Reconciliation, idempotent payments/webhooks/refunds, invariant/traceability evidence, no unresolved discrepancies | TBD | 5 |
| 4 | Automated testing | Traceability matrix, functional/failure/concurrency/integration/performance/soak/mutation/browser coverage with independent evidence | TBD | 4 |
| 5 | Security and privacy | OWASP/ASVS audit, authz, secrets, webhook, recording consent, PII redaction, dependency governance, legal referral | TBD | 5 |
| 6 | Monitoring and observability | Four layers, structured redacted logs/correlation, independent availability alerting, System Health dashboard using real data | TBD | 4 |
| 7 | Automated recovery | Reconciliation across 8 domains, Levels 1–4 tested, dead-letter register, safe verified repairs/escalation | TBD | 4 |
| 8 | Disaster recovery | Demonstrated restore/rollback, measured RTO/RPO, backup freshness/offsite/recordings strategy, SPOF treatment | TBD | 4 |
| 9 | Deployment reliability | Risk-based gates, migration safety, pre-deploy backup, post-deploy smoke, rollback demonstrated, fast RCA pipeline retained | TBD | 4 |
| 10 | Operational independence | Admin morning outcome, weekly report, routine checks, self-managing exceptions, minimal engineering intervention | TBD | 4 |

**Score recording rule:** The baseline score is assigned only after Stage A evidence using this
rubric; the target is confirmed after Phase 0 validation. Every score change must cite evidence in
`PROGRAMME-STATUS.md`. A high aggregate score never overrides a critical financial/security defect
or the hard stops in §2.

## 4. Certification procedure

1. Execution agent completes `16-FINAL-CERTIFICATION.md` with evidence for all 26 criteria and
   sanitized reproducible evidence for items outside the reviewer's read-only tool boundary.
2. Independent reviewer performs final audit against repository, tests, sanitized production/soak
   evidence and supplied artifacts; challenges/evaluates significant items within its tool limits
   and records criterion-level verification, any limitation and dissent. The reviewer cannot run
   shell commands or query production; dynamic checks remain the execution agent's/operator's
   reproducible evidence subject to reviewer challenge and any separately approved independent
   execution check.
3. Administrator reviews residual risks, unverified limitations and final report; approves or
   returns for remediation.
4. Only an explicit recorded approval with all 26 criteria MET and the independent reviewer report
   changes status to CERTIFIED. No criterion is "validly accepted" in place of being MET.
