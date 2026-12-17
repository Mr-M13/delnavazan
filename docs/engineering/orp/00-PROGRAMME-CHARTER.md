# DZN-ORP-001 — Programme Charter

**Programme:** Delnavazan Comprehensive Platform Audit & Operational Resilience Programme
**Identifier:** DZN-ORP-001
**Status:** Pending commencement — Phase 0 mobilisation in progress
**Charter date:** 2026-12-17
**Execution authority:** OpenCode (sole execution agent)
**Assurance authority:** Independent native `reviewer` subagent (GPT-6.2 Sol), read-only
**Business authority:** Academy Administrator (Hamed)
**Authoritative status register:** [`PROGRAMME-STATUS.md`](PROGRAMME-STATUS.md)

## 1. Purpose

DZN-ORP-001 establishes a time-boxed, evidence-led programme to audit, stabilise and make resilient
the entire Delnavazan production ecosystem: the WordPress platform plugin, theme, public site,
student and teacher portals, Academy dashboard, booking and enrolment engines, finance and
reconciliation flows, notification engine, classroom/Meet/recording pipeline, DelKook tuner,
Raspberry Pi and playback services, external integrations, hosting and deployment.

This is **not** a feature-development programme. The target operating outcome is that the
Academy Administrator can open Delnavazan in the morning, see that operations are normal, act only
on genuine business decisions, and close the dashboard without needing engineering intervention.
Success is measured against reliability, resilience, observability, consistency, security,
maintainability, self-management and recoverability objectives — not against defect or test counts.

## 2. Mandate

Establish and execute the programme across the production ecosystem in three stages:

- **Stage A — Discover and understand** (Phases 0–5): mobilisation and baseline, complete
  architecture/inventory, business rules/workflows/invariants, technical/data/security/
  infrastructure audit, independent functional/failure/recovery testing, findings and risk
  assessment. Stage A is read-only against production by default.
- **Stage B — Correct, protect and verify** (Phases 6–10): remediation and hardening, monitoring
  and observability, automated reconciliation and recovery, infrastructure resilience and disaster
  recovery, production validation and certification.
- **Ongoing assurance** (Phase 11): operational handover, routine assurance, continuous improvement
  and permanent change-governance requirements.

The programme operates within the current `AGENTS.md` contract and existing GitHub branch, CI,
environment and deployment safeguards. It does not override any safeguard without explicit
authorisation.

## 3. Scope

### In scope

- `platform/` WordPress plugin: Core, Admin, Integrations, Portals, Public, PWA, Tuner.
- `theme/` public site and user-facing frontend.
- `services/` playback gateway, recorder archiver, infrastructure services and tests.
- Booking, enrolment, post-intro conversion, direct enrolment, finance, notifications, classroom,
  Meet, recording/playback, reporting and administration surfaces.
- Production hosting, PHP workers, database, WordPress cron/background workers, external provider
  configuration (Stripe, Google, Meta/WhatsApp, SMS.ir, email/SMTP, storage), deployment and
  rollback workflows, backups and recovery arrangements.
- Existing engineering documentation, tests, corrective tooling and operational runbooks.

### Out of scope without separate approval

- New product features, speculative enhancements, wholesale rewrites or unnecessary microservices.
- Direct production database edits, destructive production operations, material financial
  corrections, entitlement changes or changes to live external provider accounts outside the
  authorised workflow-dispatch process.
- Legal advice: privacy obligations with legal uncertainty are referred for professional review.

## 4. Preconditions to commencement

Phase 0 is not complete and Stage A execution is not claimed as commenced until every precondition
below has recorded evidence. Current status is tracked in `PROGRAMME-STATUS.md`.

| # | Precondition | Current position | Evidence required |
|---|---|---|---|
| P0-1 | Approved pre-freeze corrective tasks complete | **Open / unverified.** Repository baseline shows unresolved items in the prior reliability register; PRs #1100 and #1129 were still open at baseline. | Administrator confirmation that agreed pre-freeze corrections are complete. |
| P0-2 | Operational notification delivery confirmed | **Partially verified.** Provider composition, catalogue, template readiness and retry contracts exist in the repository. Live provider hand-off and inbox placement are not provable from CI. | Operator test through the Notifications external-channel test panel and mailbox placement confirmation (see `docs/engineering/NOTIFICATION-DELIVERY-VERIFICATION-20261216.md`). |
| P0-3 | Simplified deployment workflow ready | **Implemented, under ORP review.** `deploy-production.yml`, RCA workflows and guarded rollback exist; recent production runs succeeded after documented retries. | Phase 0 review of deployment/rollback safety and administrator acceptance of the workflow. |
| P0-4 | Production baseline established | **Repository/GitHub baseline recorded.** Host, database, provider and runtime facts remain unverified (see `02-PLATFORM-INVENTORY.md`). | Completed baseline evidence including host/runtime configuration without credentials. |
| P0-5 | Formal feature-development freeze active | **Not active.** Requires administrator activation and a recorded freeze notice. | Freeze notice in `PROGRAMME-STATUS.md` with exceptions and approval authority. |
| P0-6 | `AGENTS.md` read and governance applied | **Complete.** AGENTS.md v3.2 read and acknowledged for branch `governance/orp-programme-20261217`. | Session acknowledgement in PR and handoff. |

Additional Phase 0 gate item: an isolated audit/staging environment with appropriately anonymised
production representative data (P0-7). No such environment is confirmed to exist; disposable
runtime stacks are CI-only. Until it exists, failure-injection, concurrency and restore tests stay
within disposable stacks or require a separately approved isolated environment.

## 5. Governance and responsibilities

| Activity | OpenCode (execution) | Independent reviewer (assurance) | Academy Administrator (business) |
|---|---|---|---|
| Platform discovery | Lead and document | Verify completeness and accuracy | Approve scope |
| Business-rule extraction | Document candidate rules from policy/config/code | Challenge assumptions and omissions | Resolve policy ambiguity and approve rules |
| Audit investigation | Lead investigation, run checks and retain sanitized reproducible evidence | Independently investigate and verify findings from code/worktree/evidence (reproduce where read-only tools allow; dynamic checks rely on challengeable reproducible evidence) | Receive material risks |
| Finding classification | Propose severity and classification | Verify severity, challenge completeness | Accept material/residual risk |
| Test creation | Implement and run | Challenge coverage and independently test | — |
| Remediation | Implement, test, document | Independently verify fixes and regression protection | Approve material exceptions |
| Production deployment | Execute via approved workflow | Verify readiness evidence | Authorise exceptional risks |
| Certification | Provide evidence for all criteria | Independent assessment against the 26 criteria | Final acceptance |
| Operational handover | Produce runbooks/handbook and monitor | Verify readiness | Own ongoing business operations |

### Authorisation gates

The programme has two principal administrator authorisation points:

1. Approval to commence the programme (including freeze activation and environment/scope approval).
2. Approval of the consolidated Stage A audit findings before general Stage B remediation.

In addition, explicit administrator approval is required for material financial corrections,
destructive production operations, ambiguous academy policy decisions, significant new scope and
unresolved critical risks. Emergency containment of an active production risk may proceed only
through the existing authorised incident/rollback process and is recorded retrospectively.

Outside those points, OpenCode proceeds automatically to the next approved phase when its gate
evidence is complete; it does not ask for routine progress confirmation.

## 6. Operating principles

- **Evidence over assertion.** A green test or workflow run is evidence only for what it actually
  exercised. Unverified areas are listed, never silently excluded.
- **Read-only production by default.** Checks, reports and diagnostic workflows are read-only;
  corrective actions use the enumerated protected workflows in `AGENTS.md` §2.
- **Systemic correction.** Fix root causes and shared authorities; do not patch symptoms or create
  parallel business logic.
- **Data and financial integrity first.** Transactions, idempotency, concurrency protection,
  durable failure state, bounded retries and post-recovery verification are mandatory for critical
  operations.
- **Safe recovery.** Automatic recovery is deterministic, bounded, auditable, tested and verified
  after execution. Ambiguous financial corrections, entitlement changes and destructive operations
  are never automatic.
- **Proportionate architecture.** No unnecessary infrastructure, parallel notification or booking
  engines, speculative layers or rewrites of functioning systems without demonstrated benefit.
- **Single source of truth.** Registers and traceability in `docs/engineering/orp/` are
  authoritative for this programme; existing docs remain authoritative for their own subjects and
  are cross-referenced rather than copied.

## 7. Sources of truth and document reconciliation

This programme directory is the authoritative record for DZN-ORP-001. Existing documents remain
authoritative where they already own a subject:

| Subject | Authoritative source | ORP relationship |
|---|---|---|
| Agent execution/review/release contract | `AGENTS.md` v3.2 (and `docs/engineering/RCA-RAPID-CHANGE-ARCHITECTURE.md`) | ORP operates within it; future governance updates amend those files through separate PRs. |
| Prior reliability/security requirement register | `docs/engineering/RELIABILITY-PROGRAMME-REGISTER-20261214.md` (v1.1) | Preserved as the prior programme's register. Existing IDs are cross-referenced as inherited seeds, not duplicated or silently closed. |
| Backup/restore procedure | `docs/BACKUP-ROLLBACK-RUNBOOK.md` | Referenced by the DR plan; ORP adds evidence tracking only. |
| Recording/Meet operations | `docs/MEET-RECORDING-RUNBOOK.md` | Referenced by incident/workflow docs. |
| Notification delivery implementation | `docs/engineering/NOTIFICATION-DELIVERY-VERIFICATION-20261216.md` | Evidence source for precondition P0-2; live placement remains operator evidence. |
| Configuration Centre | `docs/engineering/CONFIGURATION-CENTRE.md` | Referenced as RCA-1 authority. |
| Deployment mechanics | `deployment/README.md`, `docs/engineering/RCA-RAPID-CHANGE-ARCHITECTURE.md` | Referenced by deployment/DR/incident docs. |
| Academy dashboard architecture | `docs/engineering/ACADEMY-DASHBOARD-PHASE1-ARCHITECTURE-MAP-20261212.md` | Referenced while `03-ARCHITECTURE-MAP.md` records verified ownership. |

## 8. Programme-level risks

Programme delivery risks (stale assumptions, environment limitations, freeze pressure, reviewer
availability, scope creep, etc.) are tracked in `07-RISK-REGISTER.md`. Technical defects are tracked
in `08-AUDIT-FINDINGS.md`; remediation in `10-REMEDIATION-REGISTER.md`.

## 9. Completion

Completion occurs only when the 26 certification criteria in `14-ACCEPTANCE-CRITERIA.md` are
independently verified, the operational soak is completed, residual risks are documented and
accepted, and the Academy Administrator approves final certification. Certification does not mean
the platform is bug-free; it means the assurance criteria are satisfied and residual risks are
understood and accepted.

## 10. Approval record

| Role | Name | Decision | Date | Evidence |
|---|---|---|---|---|
| Academy Administrator | Hamed | Programme mandate issued; preconditions pending | 2026-12-17 | Programme request |
| Execution authority | OpenCode | Charter drafted; Phase 0 in progress | 2026-12-17 | This PR |
| Assurance authority | Independent reviewer | Pending review | — | — |
