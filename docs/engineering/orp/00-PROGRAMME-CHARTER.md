# DZN-ORP-001 — Programme Charter

**Programme:** Delnavazan Comprehensive Platform Audit & Operational Resilience Programme
**Identifier:** DZN-ORP-001
**Status:** Stage A in progress — Phase 0 gate PASSED 2026-12-17; Phase 1 in progress; freeze ACTIVE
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

Phase 0 gate **PASSED on 2026-12-17** after the Academy Administrator approved decisions A-0..A-5
(instruction "Approve all A0 to A5"). Detailed evidence and limitations are in
`PROGRAMME-STATUS.md` §2–§3a, §6–§8.

| # | Precondition | Position at gate | Evidence basis / limitation |
|---|---|---|---|
| P0-1 | Approved pre-freeze corrective tasks complete | **Confirmed (A-1)** | Administrator confirmation 2026-12-17. Open PRs #1100/#1129 remain open as non-blocking pre-freeze items; prior register items become Stage A revalidation. |
| P0-2 | Operational notification delivery confirmed | **Confirmed (A-2)** | Administrator confirmation 2026-12-17; provider/template/retry contracts previously merged. No separate live placement artifact attached; carried as residual verification to Phase 7/8. |
| P0-3 | Simplified deployment workflow ready | **Complete** | Deployment-readiness review recorded in `PROGRAMME-STATUS.md` §3a; acceptance covered by A-5. Rollback/restore rehearsal remains Phase 9 evidence. |
| P0-4 | Production baseline established | **Complete for gate** | Repository/GitHub baseline recorded; host/DB/WP/provider/runtime/backup fields explicitly unverified and carried into Phase 1/3 evidence gathering. |
| P0-5 | Formal feature-development freeze active | **Active** | Administrator approval A-3, 2026-12-17; freeze notice in `PROGRAMME-STATUS.md` §6. |
| P0-6 | `AGENTS.md` read and governance applied | **Complete** | AGENTS.md v3.2 read and acknowledged; session record in PR. |
| P0-7 | Isolated audit environment | **Approved approach (A-4)** | Read-only production default + CI disposable MariaDB/WordPress stacks; no production data copy. Any Phase 4 need for production-representative anonymised data requires separate environment approval/anonymisation evidence. |

Failure-injection, concurrency and restore tests stay within disposable stacks unless a separately
approved isolated environment exists; no destructive/exfiltration/live-charge/live-notification
testing against production is authorised.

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
| Academy Administrator | Hamed | Programme mandate issued; A-0..A-5 approved; freeze activated; Stage A authorised | 2026-12-17 | Programme request and instruction "Approve all A0 to A5" |
| Execution authority | OpenCode | Phase 0 gate recorded PASSED; Phase 1 started | 2026-12-17 | `PROGRAMME-STATUS.md`; this PR |
| Assurance authority | Independent reviewer | PR documentation reviews completed (see PR records); Phase 1 gate verification pending | 2026-12-17 | PR #1188 review record and subsequent PR |
