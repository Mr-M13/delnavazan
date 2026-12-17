# DZN-ORP-001 — Master Execution Plan

**Status:** Pending commencement — Phase 0 in progress
**Tracking:** [`PROGRAMME-STATUS.md`](PROGRAMME-STATUS.md) is authoritative for phase, gate and
deliverable state.
**Companion documents:** `00-PROGRAMME-CHARTER.md`, `14-ACCEPTANCE-CRITERIA.md`.

## 1. Execution model

The programme has twelve phases across Stage A (Phases 0–5), Stage B (Phases 6–10) and Ongoing
assurance (Phase 11). Each phase has an explicit gate. A gate is passed only when the evidence
listed is attached or linked from the registers and the independent reviewer has verified the
gate submission (or the PR/audit record records a valid completion path from `AGENTS.md` §1.6).

- **Execution agent:** OpenCode investigates, implements, runs checks, records evidence and opens
  PRs from short-lived branches.
- **Independent reviewer:** read-only native `reviewer` subagent independently inspects the
  repository, diff, sanitized Git/CI evidence and gate evidence; it challenges completeness and
  reproduces significant findings.
- **Administrator:** approves commencement/preconditions, resolves policy ambiguity, accepts
  material residual risks and gives final certification acceptance.

Material edits invalidate prior review approval. Simple documentation corrections inside Phase 0
still follow repository review rules; governance/CI/deployment changes require their own PRs under
`AGENTS.md` §1.1.

## 2. Phase plan

### Phase 0 — Programme mobilisation and baseline

**Objective:** establish a trustworthy baseline, isolated analysis conditions and formal freeze.

Activities:
1. Confirm P0-1 pre-freeze corrections, P0-2 live notification delivery, P0-3 deployment workflow
   readiness.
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

**Gate evidence:** baseline fields populated with source and date; audit environment evidence;
scope approved; freeze notice recorded; preconditions marked complete.
**Current status:** In progress. Repository/GitHub baseline and document set drafted; host/runtime,
live notification delivery, anonymised environment and freeze activation remain outstanding.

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
**Deliverables:** `02-PLATFORM-INVENTORY.md`, `03-ARCHITECTURE-MAP.md` plus evidence annexes if
needed.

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

**Gate evidence:** all confirmed P0 and P1 findings resolved (or formally accepted residual risk
where policy permits, never for unresolved critical financial/security defects at certification) and
independently verified with regression protection.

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
- Enrolment: arrangements + eligible payments vs enrolment status.
- Scheduling: active enrolments vs expected lessons.
- Notifications: expected vs generated/delivered (with provider failure state).
- Attendance: classroom activity vs records.
- Recording: expected vs processing/storage.
- Background processing: pending operations vs worker activity.
- Data integrity: records vs business invariants.

Recovery levels:
1. **Level 1 — automatic retry:** transient connection/API timeouts/interrupted jobs.
2. **Level 2 — verified automatic repair:** deterministic missing records/incomplete operations
   with an unambiguous intended outcome.
3. **Level 3 — administrator approval:** financial discrepancies, conflicting business decisions,
   entitlement corrections.
4. **Level 4 — containment/engineering intervention:** potential corruption, security incidents,
   repeated recovery failures, uncertain state.

Required controls: standard recovery lifecycle; dead-letter/failed-operation register with context,
failure history, attempt count and recovery actions; verified precondition, authoritative source of
truth, idempotency/concurrency protection, bounded retries/timeouts, audit trail, post-recovery
validation and escalation when unverifiable.

Example failed-enrolment recovery: detect inconsistency → confirm payment against authoritative
record → verify arrangement eligibility → resume existing activation → generate missing lessons
without duplicates → verify final state → dispatch notifications; stop for administrator approval
on teacher conflict or ineligibility. Never blindly mutate records until the error disappears.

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

Activities:
1. Final independent audit against findings, rules, invariants, test matrix and resilience
   requirements — reviewer must not rely solely on coding-agent reports.
2. Controlled production verification: deployed versions, configuration, migrations, provider
   connectivity, scheduled workers, notification delivery and health indicators; use synthetic
   accounts/non-destructive tests only.
3. Operational soak for at least 7 days (preferably 14) while serving real students and teachers,
   monitoring outcomes, errors, recovery, performance and financial reconciliation; feature freeze
   remains.
4. Assess all 26 certification criteria in `14-ACCEPTANCE-CRITERIA.md`.
5. Administrator approves final certification and residual risks.

**Gate evidence:** independent certification report, green/acceptable criteria evidence, soak
report, residual risk register and administrator approval.
**Deliverable:** `16-FINAL-CERTIFICATION.md`.

### Phase 11 — Operational handover and continuous assurance

**Objective:** keep the benefits after the programme ends.

Activities:
- Put routine operating checks in place at defined intervals (1–5 min availability/worker
  heartbeat; 5–15 min critical invariants/incomplete operations; hourly reconciliation/queue/backup
  freshness; daily financial reconciliation and job verification; weekly reliability report;
  monthly dependency/access/performance review; quarterly restoration exercise; every deployment
  risk-based regression and production verification) and tune intervals against actual DB/API/cost
  load.
- Weekly concise administrator report with uptime, confirmed bookings, payment reconciliation,
  automatic recoveries, critical incidents, required admin actions, operational summary and
  engineering recommendation.
- Future changes classified: Class A configuration (validated/audited in dashboard; maps to
  existing RCA-1), Class B low risk (targeted tests/simplified deployment; RCA-2), Class C business
  logic (integration/regression tests), Class D critical finance/security/schema/migrations
  (independent review, stronger testing, rollback prep; RCA-3), Class E emergency (controlled
  emergency process plus retrospective).
- Update engineering instructions so future critical functionality includes rules, error handling,
  auditability, monitoring, recovery design and regression protection.

**Gate evidence:** operational handbook, reports/checks live and verified, governance updates
merged, administrator acceptance.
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
   and exact SHA/run IDs.
2. Reviewer inspects actual repository files and evidence, reproduces significant findings where
   possible, and reports verdict/findings.
3. OpenCode addresses valid blocking findings, reruns checks and updates records.
4. Gate is marked PASSED only when all gate evidence is present and any reviewer findings are
   disposed; otherwise it stays IN PROGRESS/BLOCKED with the reason recorded.
5. OpenCode proceeds to the next phase automatically when the gate is satisfied or an authorised
   approval point is reached.
