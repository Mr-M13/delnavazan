# DZN-ORP-001 — Master Execution Plan

**Status:** Stage A in progress — Phase 0 gate PASSED/verified 2026-12-17; Phase 1 PASSED under A-14 Option 1 (temporary independent gate approval exact `bfc8e32f`, PR #1358 merged `6367adac`; not GPT-6.2 approval); Phase 2 IN PROGRESS from 2026-12-25; freeze ACTIVE
**Tracking:** [`PROGRAMME-STATUS.md`](PROGRAMME-STATUS.md) is authoritative for phase, gate and
deliverable state.
**Companion documents:** `00-PROGRAMME-CHARTER.md`, `14-ACCEPTANCE-CRITERIA.md`.

## 1. Execution model

The programme has twelve phases across Stage A (Phases 0–5), Stage B (Phases 6–10) and Ongoing
assurance (Phase 11). Each phase has an explicit gate. A gate is passed only when the evidence
listed is attached or linked from the registers and the independent reviewer has verified the
gate submission. The `AGENTS.md` §1.6 five-cycle/unavailability completion path governs PR merge; it
never substitutes for independent reviewer verification at a phase gate, Stage A approval or Phase
10 certification. If the reviewer is unavailable, the gate remains IN PROGRESS/BLOCKED and is
escalated to the Academy Administrator; it is not marked passed.

- **Execution agent:** OpenCode investigates, implements, runs checks, records evidence and opens
  PRs from short-lived branches. Where a gate requires dynamic reproduction, shell checks,
  generation of evidence artifacts, or production read-only queries, OpenCode retains the raw
  sanitized evidence and supplies reproducible commands/artifacts to the reviewer.
- **Independent reviewer:** read-only native `reviewer` subagent independently inspects the
  repository, diff, sanitized Git/CI evidence and gate evidence; it challenges completeness,
  evaluates evidence and reproduces what its read-only tools allow. It cannot run shell commands or
  query production, so independent verification is based on inspecting actual code/tests/worktree
  files plus parent-supplied sanitized, reproducible evidence—not on the implementer's summary
  alone. Where an item cannot be independently verified within the reviewer's tool boundary, that
  limitation is recorded and must be covered by a separately approved independent execution/
  operator check before certification.
- **Administrator:** approves commencement/preconditions, resolves policy ambiguity, accepts
  material residual risks and gives final certification acceptance.
- **Coordinated parallel execution (Phase 1 working model, 2026-12-23):** one master ORP
  coordinator session allocates subsystem work packages to at most four worker OpenCode sessions,
  each in a dedicated branch and git worktree; workers own package evidence/checkpoints and never
  edit shared programme documents, while the coordinator owns shared documents, review
  coordination, merge sequencing and gate progression. Detailed coverage assessment, work-package
  ownership, file ownership, context/handover and automatic-continuation rules are in
  [`17-PHASE1-COVERAGE-REGISTER.md`](17-PHASE1-COVERAGE-REGISTER.md); `AGENTS.md` §1.4 multi-session
  rules apply and existing governance requires no amendment. Worker activation requires a usable
  native `APPROVED` verdict on the exact final head of the methodology PR, all required exact-head
  checks green and normal merge; a §1.6 fallback/cycle-exception merge does not activate this model.

Material edits invalidate prior review approval. Simple documentation corrections inside Phase 0
still follow repository review rules; governance/CI/deployment changes require their own PRs under
`AGENTS.md` §1.1.

## 2. Phase plan

### Phase 0 — Programme mobilisation and baseline

**Objective:** establish a trustworthy baseline, isolated analysis conditions and formal freeze.

Activities:
0. Confirm Stage A scope and authorise preparatory evidence gathering (initial scope approval
   precedes the final Phase 0 gate decision; scope changes are recorded).
1. Confirm P0-1 pre-freeze corrections, P0-2 live notification delivery, P0-3 deployment workflow
   readiness (including ORP deployment review and administrator acceptance A-9).
2. Record production baseline:
   - Git commit and deployed plugin/build/schema versions; relationship between `main` and the
     deployed SHA.
   - WordPress/PHP/database versions, schema/migration head, active plugins and dependencies.
   - Hosting, server/PHP worker, SSL/DNS, storage, logging and backup/recovery configuration.
   - Scheduled jobs, cron/background workers, integration configuration names (never values or
     credentials), feature flags/runtime settings.
   - Existing CI results, known incidents, unresolved defects and open PRs.
3. Establish an isolated audit/staging environment using appropriately anonymised production data
   with outbound notifications, charges, live bookings and private recordings disabled.
4. Create and publish the `docs/engineering/orp/` document set.
5. Activate the feature-development freeze with exception rules.

**Gate evidence:** baseline recorded from repository/GitHub plus read-only diagnostics with
explicit remaining unverified limitations (`PROGRAMME-STATUS.md` §3/§3b); scope approved A-0;
freeze notice ACTIVE A-3; P0-1/P0-3/P0-5/P0-6 MET; P0-2 MET on dated operator observation (2026-12-17:
email Inbox not Spam, WhatsApp received, SMS.ir received; explicit "All three received"); P0-7 MET
under approved gate-policy change A-10; P0-4 MET under explicitly approved gate-policy amendment
A-11 (Administrator confirmed "Yes — approve deferral" for named host fields and "Yes — defer all
six" for full plugin/dependency list, remaining integration states, static-serving checks blocked
by ORP-OPS-001, feature-flag audit, host cron/Pi/gateway inventory and full DNS/SSL-renewal
automation: diagnostics baseline accepted; all listed fields deferred to Phase 1/3/9 read-only
collection via approved diagnostics/operator reports; SSH mention not session interactive shell
permission). Earlier reviewer verification returned **not verified** on `2e47989c`; corrections
recorded and revised gate resubmitted for independent verification. Evidence vs risk
acceptance/policy changes kept separate; no implicit waiver.
**Current status:** **PASSED** — reviewer `ORP-REV-20261217-12` approved exact `dd9e34dd` as
Phase 0 gate verified; PR #1190 merged `4b16d2f7` after exact-head CI green; Phase 1 started
2026-12-17. Deferred evidence remains tracked for Phase 1/3/9 and is not claimed verified.

### Phase 1 — Complete architecture and system inventory

**Objective:** replace conceptual architecture with a verified inventory and dependency map.

Activities:
- Complete component inventory (WordPress core, plugin subsystems, theme, booking, enrolment,
  finance, notification engine, classroom, recording/playback, DelKook, admin dashboard, portals,
  public site, Raspberry Pi/playback services, external services: Stripe, Google, Meta, SMS.ir,
  email, storage).
- Complete entry-point inventory: REST routes, AJAX actions, webhooks, shortcodes, scheduled
  tasks/cron, WP-CLI commands, background workers, admin commands and corrective workflows. For
  each: purpose, authentication/authorisation, inputs/outputs, side effects, dependencies, error
  handling and tests.
- Verify dependency map against code and configuration; replace conceptual arrows with verified
  relationships.
- Assign a single authoritative owner for every major business operation.
- Investigate legacy/duplicated functionality and document usage evidence; do not delete
  automatically.

**Gate evidence:** every discovered component has responsibility, entry points, dependencies,
authority and verification status; independent reviewer verifies completeness and flags omissions.
**Deliverables:** `02-PLATFORM-INVENTORY.md`, `03-ARCHITECTURE-MAP.md`, `02a-ENTRY-POINT-REGISTER.md`
(working annex), `17-PHASE1-COVERAGE-REGISTER.md` (authoritative coverage/work-package/parallel
methodology register) plus further evidence annexes/package documents if needed.
**Current status:** **Phase 1 PASSED under approved A-14 Option 1** — temporary independent gate review APPROVED exact `bfc8e32ff0e7552e2525a25785984ec67a35839f` (not GPT-6.2 approval), PR #1358 merged `6367adac8b688cf9c83fdff9f092cb8720a5fe84`; **Phase 2 started automatically 2026-12-25** (draft catalogues `04`–`06` audit underway; Phase 2 gate pending). Inventory/entry-point/dependency/authority evidence is recorded in `02`, `03`, `17` and work packages; runtime/external verification remains deferred under A-10/A-11; all 38 findings remain OPEN. `PROGRAMME-STATUS.md` is authoritative for current state.

### Phase 2 — Business rules, workflows and invariants

**Objective:** make the academy's business behaviour explicit, testable and approved.

Activities:
- Extract business rules (BR-*) from approved policies, code, configuration, tests and documented
  operational decisions; identify contradictions and undocumented assumptions.
- Build the complete workflow catalogue for all 13 families: Account management, Intro lessons,
  Post-intro conversion, Direct enrolment, Regular lessons, Payments, Refunds, Renewals, Teacher
  management, Notifications, Classroom, Recordings, Administration.
- Document state machines for complex entities; identify invalid/missing transitions, contradictory
  states and partially updated records.
- Define business invariants (INV-*) with an eventual executable check, starting from the 12
  required invariants.
- Administrator resolves policy ambiguity and approves critical workflow expectations.

**Gate evidence:** every critical workflow has approved rules, states/transitions, expected
outcomes and testable invariants.
**Deliverables:** `04-BUSINESS-RULES.md`, `05-WORKFLOW-CATALOGUE.md`,
`06-BUSINESS-INVARIANTS.md`.

### Phase 3 — Technical, data, security and infrastructure audit

**Objective:** evidence-based audit across code, data, finance, security/privacy, performance and
infrastructure.

Workstreams:
1. **Source-code audit:** business logic, error handling, races, transactions, idempotency,
   validation/auth, SQL/performance, unhandled exceptions/silent failures, hardcoded settings,
   deprecated dependencies, coupling, complexity, migrations. Classify confirmed defect, plausible
   risk, maintainability concern.
2. **Database audit (read-only by default):** schema, relationships/orphans, uniqueness, state
   consistency, financial integrity, scheduling, UTC/DST/timezone handling, historical retention
   and migration integrity, performance/locking/growth, recovery. Any corrective change is separate,
   reviewed, backed-up, tested and authorised.
3. **Financial audit:** trace currency, rounding, instalments, duplicate events, partial payments,
   discounts, failed refunds, manual corrections, delayed webhooks, payment status vs lesson
   entitlement. Investigate every discrepancy; never assume a record is correct.
4. **Security and privacy audit:** OWASP ASVS/Top 10 domains including authentication,
   authorisation, nonce/capability use, API exposure, webhook signature/replay, secrets,
   financial security, recording privacy, data minimisation, logging without credentials/PII and
   dependency risk. Cover Australian privacy and international student data; refer uncertain legal
   obligations to professional review.
5. **Performance audit:** baseline measurements of real workloads, queues, database and external
   calls; not assumed figures.
6. **Infrastructure and deployment audit:** hosting, PHP workers, database availability, SSL/DNS,
   background processing/WP cron, storage, logs, external bridges, deployment scripts, migration
   safety and rollback; verify the simplified deployment workflow retains safeguards and speed.

**Gate evidence:** each domain has evidence, findings and an explicit list of what could not be
verified. Findings enter `08-AUDIT-FINDINGS.md`; risks enter `07-RISK-REGISTER.md`.

### Phase 4 — Independent functional, failure and recovery testing

**Objective:** prove critical behaviour and failure handling in an isolated representative
environment.

Activities:
- Map existing tests to rules/workflows/transitions/security/invariants; identify untested critical
  paths and implementation-detail tests.
- Build and execute the test matrix: functional, integration, regression, concurrency, failure
  injection, security, performance and recovery.
- Execute all 15 mandatory failure scenarios (FS-01 to FS-15 in `09-TEST-TRACEABILITY-MATRIX.md`).
- Apply mutation testing where practical on critical calculations and state transitions.
- Run long-duration soak for leaks, queue buildup, stale reservations, resource exhaustion and
  time-dependent failures.
- Browser/device testing: desktop, mobile, installed PWA, Persian RTL and accessibility.
- Any failure found is recorded in the findings register.

**Gate evidence:** reproducible evidence for critical workflows and every mandatory failure
scenario; independent reviewer does not rely solely on the implementer's report.

### Phase 5 — Findings, risk assessment and remediation strategy

**Objective:** consolidate audit results into a challenged, prioritised, approved baseline.

Activities:
- Standardise every finding (ORP-<DOMAIN>-NNN) with subsystem, severity, status, description,
  evidence, root cause, business impact, existing protection, proposed correction, required
  regression test, reviewer decision and resolution evidence.
- Assign severity: P0 critical, P1 high, P2 moderate, P3 low, with definitions in
  `08-AUDIT-FINDINGS.md`.
- Perform root-cause analysis for systemic corrections.
- Independent reviewer challenges findings, checks completeness, reproduces significant defects and
  identifies unsupported conclusions.
- Produce executive report: confirmed defects, financial/security risks, unverified areas,
  estimated remediation effort and priorities.
- **Administrator approval gate** for consolidated Stage A findings before general Stage B
  remediation. Active production P0 risks may be contained earlier through the authorised incident
  process.

**Gate evidence:** administrator approval recorded; Stage A findings baseline frozen for Stage B
traceability.

### Phase 6 — Defect remediation and architectural hardening

**Objective:** correct confirmed critical/high findings with systemic, durable controls.

Activities:
- Controlled remediation lifecycle tracked in `10-REMEDIATION-REGISTER.md`.
- Transaction integrity and atomicity; durable workflow state, compensation and recovery for
  external services.
- Idempotency across Stripe webhooks, booking confirmation, enrolment activation, lesson
  generation, refunds, scheduled jobs and notification delivery.
- Durable event processing (for example transactional outbox) where justified by evidence.
- Standardised error handling: categories, structured logs, correlation IDs, retry policies and
  escalation.
- Architectural simplification only where it demonstrably improves reliability, security or
  maintainability; no wholesale rewrite.
- Each fix has a regression test and independent reviewer verification.

**Gate evidence:** all confirmed P0 and P1 findings resolved by verified root-cause fixes and
independently verified with regression protection. P0/P1 cannot be risk-accepted; only
reviewer-verified evidence of genuine lower severity can reclassify (never for critical financial/
security defects).

### Phase 7 — Monitoring and observability

**Objective:** make health, failures and business outcomes visible without engineering guesswork.

Activities:
- Implement four layers: metrics, logs, traces/correlation and business invariants.
- Centralised structured logging with correlation ID, timestamp, subsystem, operation, affected
  entity, outcome, error category, recovery status and redaction.
- Infrastructure monitoring: availability, server errors, DB health, resources, workers, cron,
  storage, SSL expiry and external connectivity; at least one alert/availability mechanism
  independent of Delnavazan.
- Business outcome monitoring: booking integrity, enrolment activation, lesson generation, payment
  reconciliation, instalment integrity, notification delivery (internal dispatch and separate
  inbox placement evidence), classroom availability, recording pipeline and scheduled-job
  heartbeat.
- Proposed SLO targets measured against actual data; distinguish targets from measurements.
- Build the System Health dashboard in the existing Delnavazan Operations Centre using real monitoring
  data: availability, critical incidents, financial integrity, automatic recovery, subsystem health
  (booking, enrolment, financial reconciliation, portals, classroom/attendance, email, WhatsApp,
  recording, scheduled jobs/queues, DB integrity, backup/recovery), recent incidents with details,
  affected records, error history, recovery attempts, safe admin actions, last integrity scan and
  last verified backup.

**Gate evidence:** critical subsystems have meaningful health indicators, failure detection and
tested escalation.

### Phase 8 — Automated reconciliation and recovery

**Objective:** detect and safely recover predictable failures without human tinkering.

Reconciliation domains:
- Financial: Stripe vs internal records.
- Enrolment: both authorities compared to enrolment/Term status — post-intro accepted arrangement +
  eligible payments vs enrolment/Term/lessons, and direct-term `direct_source=operator_term_renewal`
  + eligible payments vs the exact existing Term/12 canonical sessions/funding bind/recurring
  enrolment (no accepted arrangement required for that scoped marker; settlement path never creates
  lessons). See `11-RESILIENCE-ARCHITECTURE.md` §5.
- Scheduling: active enrolments vs expected lessons.
- Notifications: expected vs generated/delivered (with provider failure state).
- Attendance: classroom activity vs records.
- Recording: expected vs processing/storage.
- Background processing: pending operations vs worker activity.
- Data integrity: records vs business invariants.

**Single ordered decision rule precedes retry/recovery level** (full authoritative text and
exact-request provider-idempotency conditions in `11-RESILIENCE-ARCHITECTURE.md` §5). Apply in order:
1. **Containment and current eligibility first:** contained, obsolete/cancelled/superseded or
   otherwise no-longer-eligible external actions are never replayed or repaired, even with
   provider dedupe proof; suppress/record/escalate.
2. **Classify outcome:** confirmed not applied vs confirmed applied/known outcome vs unknown
   (timeout after dispatch, crash after provider acceptance, expired lease without provider proof).
   Unchanged intent, stale lease or local outbox key alone does not prove the external system did
   not act.
3. **Permitted action:** confirmed not applied → Level 1 retry; confirmed applied → reconcile/known
   result (Level 2 internal deterministic repair only); unknown → Level 1 automatic provider replay
   **only** when every condition of the exact-request provider-idempotency exception in `11` §5 is
   proven and recorded while the action remains eligible (exact request covered by provider-side
   idempotency/dedupe guarantee for that operation/resource/payload; guarantee verified available
   and still valid at replay time; identical key and semantically identical payload; verifiable
   provider post-replay state). Otherwise install and verify a durable block/next-dispatch guard
   **before any worker restart/reclaim** and route to Level 3 ambiguity review (or Level 4
   containment for corruption/security/repeated failure/uncontainable uncertainty). If any
   condition is unverified/unavailable, or a lease/local key is the only evidence, it remains
   unknown → Level 3.

Recovery levels:
1. **Level 1 — automatic retry:** transient connection/API failures confirmed not accepted by the
   external system, or an unknown outcome satisfying every condition of the ordered rule and
   exact-request provider-idempotency exception above (not barred by containment/eligibility), with
   unchanged intent and bounded backoff.
2. **Level 2 — verified automatic repair:** deterministic missing/incomplete internal operation
   with unambiguous authoritative outcome and no unknown external mutation replay.
3. **Level 3 — administrator approval / ambiguity review:** financial discrepancies, conflicting
   business decisions, entitlement corrections, unknown/ambiguous external outcomes and partial
   checkpoint decisions; durable ambiguity guard, evidence and explicit approval/note.
4. **Level 4 — containment/engineering intervention:** potential corruption, security incidents,
   repeated recovery failures, or uncertainty that cannot be safely constrained by a guard; stop
   automatic mutation, preserve evidence, contain affected workflow.

Required controls: standard recovery lifecycle; dead-letter/failed-operation register with context,
failure history, attempt count and recovery actions; verified precondition, authoritative source of
truth, idempotency/concurrency protection, bounded retries/timeouts, audit trail, post-recovery
validation and escalation when unverifiable.

Example failed-enrolment recovery: detect inconsistency → confirm payment against authoritative
record → identify the correct authority (post-intro accepted arrangement/continuation vs direct-term
`direct_source=operator_term_renewal` exact existing Term with 12 canonical sessions/teacher and
current funding/bind state) → verify applicable eligibility → resume/replay matching existing
settlement/activation checkpoints without duplicates (direct-term binds/reuses funding and recurring
enrolment and never creates lessons; missing academic records or conflicting bind escalate) →
generate missing post-intro lessons only through the owning academic path, or verify existing direct
Term lessons intact → verify final state → dispatch notifications. A verified payment must never
fall through to an unpaid invitation/payment-window step; direct-term never uses post-intro
continuation steps. Stop for administrator approval on teacher conflict, ineligibility, missing
academic records, conflicting bind or ambiguous payment. Never blindly mutate records until the
error disappears. See `11-RESILIENCE-ARCHITECTURE.md` §5 for the normative split.

**Gate evidence:** every identified recoverable critical failure has a tested recovery policy;
ambiguous/unsafe corrections escalate.
**Design record:** `11-RESILIENCE-ARCHITECTURE.md`.

### Phase 9 — Infrastructure resilience and disaster recovery

**Objective:** demonstrate recoverability, not just document it.

Activities:
- Define backup coverage for database, code, configuration, relevant uploads, integration
  configuration and operational docs; define recording/transcript storage and retention.
- Set and validate RPO/RTO (starting proposal: RPO ≤ 1 hour, RTO ≤ 2 hours; validate against
  hosting/backup reality).
- Test actual restoration into an isolated environment: DB integrity, app startup, critical
  workflows and measured restoration time.
- Deployment resilience: risk-based testing, migration compatibility, pre-deploy verification,
  post-deploy smoke and documented rollback; low-risk presentation stays fast while financial,
  security, DB and business-critical changes get stronger checks.
- Address unnecessary single points of failure proportionately (server, Raspberry Pi, workers,
  credentials, integrations, admin accounts) with monitoring/recovery where redundancy is
  disproportionate.
- Complete incident-response runbooks for site outage, DB corruption, payment discrepancies,
  notification failure, classroom failure, compromised credentials, failed deployment and storage
  failure.

**Gate evidence:** backup restoration, deployment rollback and representative disaster recovery
demonstrated with timings and evidence.
**Deliverables:** `12-INCIDENT-RESPONSE-RUNBOOK.md`, `13-DISASTER-RECOVERY-PLAN.md`.

### Phase 10 — Production validation and certification

**Objective:** independently prove the production ecosystem meets the assurance criteria.

**Certification prerequisites:** handover controls, runbooks, operational handbook, routine
checks/reports and permanent change-governance updates must already be implemented and evidenced
before certification (Phases 6–9 and their own authorised PRs). Phase 11 is ongoing operation after
certification, not the first implementation of HO-03/HO-05 controls; certification cannot pass
while those controls are merely planned for Phase 11.

Activities:
1. Final independent audit against findings, rules, invariants, test matrix and resilience
   requirements — reviewer must not rely solely on coding-agent reports; document any items outside
   the reviewer's tool boundary with separate independent execution/operator evidence.
2. Controlled production verification: deployed versions, configuration, migrations, provider
   connectivity, scheduled workers, notification delivery and health indicators; use synthetic
   accounts/non-destructive tests only.
3. Operational soak for at least 7 days (preferably 14) while serving real students and teachers,
   monitoring outcomes, errors, recovery, performance and financial reconciliation; feature freeze
   remains.
4. Assess all 26 certification criteria in `14-ACCEPTANCE-CRITERIA.md`; all 26 must be MET.
5. Administrator approves final certification and residual risks.

**Gate evidence:** independent certification report, 26/26 MET criteria evidence, soak report,
residual risk register and administrator approval.
**Deliverable:** `16-FINAL-CERTIFICATION.md`.

### Phase 11 — Operational handover and continuous assurance

**Objective:** keep the benefits after the programme ends.

**Entry condition:** certification (Phase 10) is complete and the handover controls/runbooks/
handbook/routine checks were already implemented and verified before certification.

Activities:
- Operate and maintain the routine checks implemented before certification at defined intervals
  (1–5 min availability/worker heartbeat; 5–15 min critical invariants/incomplete operations;
  hourly reconciliation/queue/backup freshness; daily financial reconciliation and job verification;
  weekly reliability report; monthly dependency/access/performance review; quarterly restoration
  exercise; every deployment risk-based regression and production verification) and tune intervals
  against measured DB/API/cost load.
- Produce the weekly concise administrator report with uptime, confirmed bookings, payment
  reconciliation, automatic recoveries, critical incidents, required admin actions, operational
  summary and engineering recommendation; review trends and recurring failures for continuous
  improvement.
- Operate future change classification: Class A configuration (validated/audited in dashboard;
  maps to existing RCA-1), Class B low risk (targeted tests/simplified deployment; RCA-2), Class C
  business logic (integration/regression tests), Class D critical finance/security/schema/
  migrations (independent review, stronger testing, rollback prep; RCA-3), Class E emergency
  (controlled emergency process plus retrospective).
- Keep engineering instructions current so future critical functionality includes rules, error
  handling, auditability, monitoring, recovery design and regression protection.

**Gate evidence for ongoing assurance:** operational handbook in force, first routine reports/checks
verified in operation, handover controls and governance updates already merged and verified before
certification, administrator acceptance of ongoing operation.
**Deliverable:** `15-OPERATIONAL-HANDBOOK.md`.

## 3. Timeline estimate

Planning estimate: **4–6 weeks** for a limited-findings baseline (for example 3–4 limited findings),
with 6–10+ weeks for significant systemic defects. This is an estimate, not a deadline. Phase 0
baseline reality (host access, environment setup, backup/restore evidence, pending preconditions)
may change it; the estimate is revised only with recorded evidence in `PROGRAMME-STATUS.md`.

## 4. Freeze policy

While the freeze is active:

- No feature development, speculative refactoring or unrelated improvements are merged.
- Permitted work: emergency security fixes, production incident containment, approved audit
  remediation from `10-REMEDIATION-REGISTER.md`, and the pre-freeze corrective tasks explicitly
  completed before activation.
- Exceptions are recorded in `PROGRAMME-STATUS.md` with approver, reason and linked finding/incident.
- Configuration-only fixes use existing RCA-1 audited authorities; no direct production DB edits.

## 5. Escalation

Escalate to the Academy Administrator when a decision requires business authority, material
financial correction, destructive or sensitive production operation, scope expansion, accepted
residual risk or unresolved critical finding. For technical disagreement with the reviewer, record
evidence and request reconsideration rather than silently overriding.

## 6. Gate review procedure

1. Execution agent populates the relevant documents and `PROGRAMME-STATUS.md` with evidence links
   and exact SHA/run IDs, including sanitized reproducible evidence for anything outside the
   reviewer's read-only tool boundary.
2. Reviewer inspects actual repository files and evidence, challenges completeness, evaluates/
   reproduces significant findings within its read-only tool limits, and reports verdict/findings.
   Missing dynamic verification is recorded as a limitation requiring approved independent
   execution/operator evidence, not assumed approved.
3. OpenCode addresses valid blocking findings, reruns checks and updates records.
4. Gate is marked PASSED only when the phase-specific gate evidence is present and verified and
   any reviewer findings are disposed; otherwise it stays IN PROGRESS/BLOCKED with the reason
   recorded. The 26-criterion certification register applies to Phase 10 only (26/26); earlier
   phase gates use their own evidence requirements. The `AGENTS.md` §1.6 PR merge completion paths
   do not pass a programme gate.
5. OpenCode proceeds to the next phase automatically when the gate is satisfied or an authorised
   approval point is reached; an unavailable reviewer blocks the gate and is escalated to the
   Academy Administrator.
