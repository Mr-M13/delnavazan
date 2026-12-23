# DZN-ORP-001 — Risk Register

**Phase:** Cross-programme
**Baseline:** `origin/main` `a5f36308`, 2026-12-17

This register holds programme-delivery and operational-assurance risks. Technical defects and
confirmed/potential product risks discovered by audit belong in `08-AUDIT-FINDINGS.md` and are
cross-referenced; they are not duplicated here as separate findings.

**Scoring:** Likelihood and Impact are High / Medium / Low. Owner is the accountable role.
Status values: OPEN, MITIGATING, ACCEPTED, CLOSED, MONITORING.

## 1. Programme and assurance delivery risks

| ID | Risk | Likelihood | Impact | Current mitigation / treatment | Owner | Status |
|---|---|---|---|---|---|---|
| ORP-RISK-001 | Preconditions are not fully evidenced/decided, so the programme could start without a verified gate or baseline. | High | High | **CLOSED 2026-12-17:** Reviewer `ORP-REV-20261217-12` approved exact `dd9e34dd` as Phase 0 gate verified; PR #1190 merged `4b16d2f7` after exact-head CI green; Phase 0 PASSED; freeze ACTIVE; P0-2 operator observation recorded, P0-7 under A-10 and P0-4 under A-11 explicitly deferred fields tracked for Phase 1/3/9. Residual deferred evidence/technical risks remain in other risk rows/findings (ORP-INFRA-001, ORP-ENR-001, ORP-RISK-004). | Academy Administrator / Execution Lead | CLOSED |
| ORP-RISK-002 | No anonymised production-representative staging environment exists; testing production could expose real data or send real communications/charges. | High | High | Default read-only production; use CI disposable stacks for existing runtime suites; P0-7 approval required; no destructive tests outside isolated env; any future environment must anonymise data and disable outbound providers. | Execution Lead / Administrator | OPEN |
| ORP-RISK-003 | Host, database, worker, provider and backup state cannot be fully verified from repository alone, leaving unverified areas. | High | Medium | Read-only diagnostics 2026-12-17 verified live build/WP/PHP/schema/plugin/cron/provider basics; remaining unverified limitations (workers/disk/MariaDB version/static serving/backups/Meta/SMS/email) explicitly listed `PROGRAMME-STATUS.md` §3b and carried Phase 1/3/9; labels maintained, never claim verification without evidence. | Execution Lead | MITIGATING |
| ORP-RISK-004 | Backup freshness/offsite/restore are unverified under ORP (prior BASE-04; restore operator-only; rehearsal evidence not yet verified in an isolated env). A real disaster could exceed RPO/RTO. | Medium | High | DR plan; Phase 9 restore rehearsal with isolation gate; check latest point; define recording/offsite coverage; until demonstrated, RPO/RTO is a target not a guarantee. | Execution Lead / Operator | OPEN |
| ORP-RISK-005 | Scope creep or premature feature delivery during freeze weakens programme focus and risks production stability. | Medium | Medium | Formal freeze **ACTIVE from 2026-12-17**; exception log in `PROGRAMME-STATUS.md` §6; one concern per PR; remediation traceable to findings; configuration-first uses RCA-1. | Execution Lead / Administrator | MITIGATING |
| ORP-RISK-006 | Open pre-freeze PRs (#1100, #1129 at baseline) or parallel sessions collide with ORP branch/worktree. | Medium | Medium | Multi-session rules; separate worktree/branch; check remote branches; merge readiness order; no edits to other sessions' trees. | Execution Lead | OPEN |
| ORP-RISK-007 | Independent reviewer unavailable/execution failure at a gate or correction cycle delays assurance. | Medium | Medium | AGENTS.md §1.6 bounded fallback/retry and recorded evidence; never treat failure as approval; keep revision-bound records; notify admin if unresolved unknown state. | Execution Lead | MONITORING |
| ORP-RISK-008 | Audit evidence is overwhelming/incomplete (large repo ~950 source PHP, ~810 tests, 30 workflows); critical path or component is missed. | Medium | High | Use requirement-to-test traceability, mandatory FS scenarios, reviewer challenges completeness; do not silently exclude difficult components; cross-domain sampling plus systematic grep/registration inventory. | Execution Lead / Reviewer | OPEN |
| ORP-RISK-009 | Running full production-like failure/soak tests conflicts with real students/teachers and live providers. | Medium | High | Isolated environments with provider doubles/synthetic data; production soak in Phase 10 only under approved monitored conditions with non-destructive verification. | Execution Lead / Administrator | OPEN |
| ORP-RISK-010 | External provider limitations (Stripe/Google/Meta/SMS/email/storage) prevent deterministic failure injection or timing checks. | Medium | Medium | Provider doubles/simulators in disposable stacks; test-mode providers where available; clearly label limitations as unverified areas. | Execution Lead | OPEN |
| ORP-RISK-011 | Single-owner/key-person dependency (one GitHub write identity, one administrator) creates operational single point of failure. | Medium | High | Documented residual risk in AGENTS.md; Phase 9 single-point-of-failure analysis; recommend proportionate redundancy/backup access without over-engineering. | Administrator | OPEN |
| ORP-RISK-012 | Feature freeze blocks urgent fixes if exception process is unclear, or becomes a backdoor for unapproved changes. | Low | High | Define emergency process (existing incident/rollback); record every exception with approver, reason, linked finding/incident; retrospective review. | Administrator / Execution Lead | OPEN |
| ORP-RISK-013 | ORP documentation drifts from actual state or duplicates existing docs, creating conflicting sources of truth. | Medium | Medium | `PROGRAMME-STATUS.md` authoritative for programme state; charter §7 reconciliation table; existing docs linked not copied; gate updates require dated evidence. | Execution Lead | MITIGATING |
| ORP-RISK-014 | Timeline estimate (4–6 weeks) is invalidated by baseline realities, environment setup or systemic findings. | Medium | Low | Estimate explicitly non-binding; revise only with documented evidence; prioritise P0/P1 and Stage A gates. | Execution Lead | MONITORING |
| ORP-RISK-015 | Long-duration soak/freeze (7–14 days) conflicts with business needs or loses stakeholder engagement. | Medium | Medium | Plan soak during stable period after remediation; weekly concise admin report; explicit exit criteria; administrator owns freeze duration. | Administrator | OPEN |
| ORP-RISK-016 | PII/credentials leak into audit evidence, logs or docs during investigation. | Low | Critical | Never copy credential values/PII; sanitise diffs/reports; redaction in structured logs (Phase 7); environment-file contents excluded from reviewer; targeted account operations use hashes/tokens. | Execution Lead / Reviewer | MITIGATING |
| ORP-RISK-017 | Automatic recovery or reconciliation introduces wrong changes if deterministic rules are wrong. | Medium | Critical | Levels 3–4 escalation for financial/ambiguous/entitlement; verified preconditions, authoritative source, idempotency/concurrency locks, bounded retries, audit and post-recovery validation; never mutate blindly until error disappears. | Execution Lead | OPEN (design) |
| ORP-RISK-018 | Security/privacy legal obligations (Australian/international student data, recordings, minors, AI) are misjudged by engineering. | Medium | High | Phase 3 security/privacy audit maps OWASP/ASVS and data flows; uncertain legal questions referred to professional review; document residual risk for Administrator. | Administrator / Execution Lead | OPEN |

## 2. Inherited operational/technical risks (referenced from prior register; to be revalidated)

The prior `RELIABILITY-PROGRAMME-REGISTER-20261214.md` remains the source for these items. They are
listed here only to give the programme visibility; classification and evidence will be owned by
`08-AUDIT-FINDINGS.md` once revalidated.

| Prior ID | Prior status | Short description | ORP route |
|---|---|---|---|
| BASE-04 | Open/partial | Backup newest point and restore rehearsal not evidenced | Phase 0 baseline + Phase 9 DR; ORP-RISK-004 |
| NOT-01 | Open/partial | Independent per-transport outcomes; retry state aggregate | Phase 3 notification audit + Phase 6 idempotency/durability |
| NOT-02 | Open/partial | Durable allocation-SMS dispatch attempt / ambiguity guard; crash-after-acceptance duplicate risk | Phase 3 notification audit + Phase 6 ambiguity-safe delivery/durability; live mailbox placement stays P0-2 |
| BK-02 | Partial | Atomic class cancellation and idempotent replay (corrective pending CI/review at prior baseline) | Phase 3 booking/class cancellation audit + Phase 6 |
| BK-04 | Partial | Acceptance survives provisioning failure; end-to-end runtime proof missing | Phase 3 booking/provisioning audit + Phase 4 failure injection |
| BK-06 | Partial | Duplicate provider event prevention (Meet/classroom revision fence) not directly read | Phase 3 classroom integration audit + Phase 4 |
| PAY-01 | Partial | Stripe webhook verification/mode separation/dedupe; out-of-order replay not directly read | Phase 3 financial audit + Phase 4 FS-02 |
| PAY-02 | Partial | Idempotent activation under repeated concurrent activation not runtime-proven | Phase 3 financial/enrolment audit + Phase 4 FS-02/FS-03 |
| OPS-01 / OPS-02 | Unverified | Worker health and diagnostics; monitoring of stopped workers | Phase 7 monitoring + Phase 8 reconciliation; FS-08 |
| OPS-03 | Not started | Unified recovery workspace / failed-operation visibility | Phase 8 failed-operation register + dashboard |
| OPS-05 | Partial | Playback replay-marker concurrency/cleanup and separate gateway deployment | Phase 1/3 recording audit + Phase 9 infrastructure review |
| SEC-03 | Open/unverified | Page-level CSP browser verification | Phase 3 security audit + Phase 4 browser testing |
| SEC-04 | Open | Host bind/proxy configuration | Phase 3 infrastructure/host audit |
| SEC-07 | Open | GitHub Actions SHA pinning supply-chain hardening | Phase 3 security/infrastructure audit + governance PR if approved |
| STATE-01 | Confirmed defect (prior) | Four competing term-progress calculations | Phase 1/3 independently revalidate; remediation under Phase 6 if confirmed |
| DEBT-01 / DEBT-02 | Open | Component provenance/obsolete code concerns | Phase 1 legacy/duplicate usage evidence |
| REL-02 | Open | Failure-injection matrix lacking | Phase 4 `09-TEST-TRACEABILITY-MATRIX.md` FS-01..FS-15 |

## 3. Risk review cadence

- Review at every phase gate and before Stage B approval.
- Add new risks when audit/testing reveals uncertainty, production constraint or dependency risk.
- Close only with evidence; accepted risks require Administrator approval and are copied to the
  residual risk register in `16-FINAL-CERTIFICATION.md`.

## 4. Audit finding links (existing risks only; no duplicate risk entries)

Technical defects and product risks remain authoritative in `08-AUDIT-FINDINGS.md`; they are
associated with the existing programme risks below without creating duplicate risk rows. Status of
each finding is maintained in that register.

| Existing programme risk | Associated open findings | Relationship |
|---|---|---|
| `ORP-RISK-018` | `ORP-SEC-005` (confirmed P1); `ORP-GOV-006` (confirmed P2) | Meta Pixel loaded/tracked before affirmative consent and published legal notices contradicted live behaviour; privacy/legal obligations must be met and drafts require owner/legal review before publication. |
| `ORP-RISK-013` | `ORP-GOV-006` (confirmed P2); `ORP-DATA-002` (potential P2) | Published/source policy wording drifted from live behaviour; external Meta Events Manager CAPI claim lacks repository evidence and requires authoritative source reconciliation/documentation. |
| `ORP-RISK-003` | `ORP-DATA-002` (potential P2); `ORP-OPS-002` (potential P3); `ORP-SEC-005` (confirmed P1) | Host/plugin/Meta external state and provider delivery cannot be fully verified from repository alone; requires authorised read-only operator/Meta evidence and post-deployment verification. |
| `ORP-RISK-010` | `ORP-DATA-002` (potential P2); `ORP-OPS-002` (potential P3) | External Meta provider/admin limits prevent deterministic attribution/CAPI-source verification; Events Manager/browser evidence and operator access required. |
| `ORP-RISK-008` | `ORP-GOV-007` (potential P2) | Meta Pixel tests/CI were not wired into required checks, leaving a coverage blind spot that could allow regressions to pass. |
