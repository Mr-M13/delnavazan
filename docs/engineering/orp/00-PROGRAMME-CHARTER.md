# DZN-ORP-001 — Programme Charter

**Programme:** Delnavazan Comprehensive Platform Audit & Operational Resilience Programme
**Identifier:** DZN-ORP-001
**Status:** Pending commencement — Phase 0 in progress; administrator decisions A-0..A-5 recorded; freeze ACTIVE; gate NOT yet passed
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

The Academy Administrator recorded decisions A-0..A-5 on 2026-12-17 (instruction "Approve all
A0 to A5"). **Phase 0 gate has NOT passed:** administrator decisions are recorded separately from
evidence status, gate disposition and independent verification. Authoritative current detail is
`PROGRAMME-STATUS.md` §2, §6–§8; summary as of 2026-12-17:

| # | Precondition | Position | Basis / limitation |
|---|---|---|---|
| P0-1 | Approved pre-freeze corrective tasks complete | **PENDING** | A-1 approval recorded as administrator decision; factual completion open (PRs #1100/#1129 still open; prior register items are seeds). |
| P0-2 | Operational notification delivery confirmed | **PENDING** | A-2 approval recorded; provider/template/retry contracts merged, but no live external-channel hand-off/inbox-placement artifact supplied. |
| P0-3 | Simplified deployment workflow ready | **PENDING** | Deployment-readiness review recorded in tracker §3a; **A-9 not approved**/not included in A0–A5 instruction; explicit acceptance or gate-policy change needed. |
| P0-4 | Production baseline established | **PENDING** | Repository/GitHub baseline recorded; host/DB/WP/provider/runtime/backup evidence remains unverified. |
| P0-5 | Formal feature-development freeze active | **MET** | A-3 approved; freeze ACTIVE from 2026-12-17; notice/exceptions in tracker §6. |
| P0-6 | `AGENTS.md` read and governance applied | **MET** | AGENTS.md v3.2 read and acknowledged. |
| P0-7 | Isolated audit environment | **PENDING** | A-4 approved read-only production + CI disposable-stack approach; environment not established and gate-policy change not yet explicitly decided. |

Failure-injection, concurrency and restore tests stay within disposable stacks unless a separately
approved isolated environment exists; no destructive/exfiltration/live-charge/live-notification
testing against production is authorised. Any change to the gate's requirements requires an
explicit recorded gate-policy decision and independent verification of the revised gate submission.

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
| Academy Administrator | Hamed | Programme mandate issued; decisions A-0..A-5 recorded; freeze activated; gate verification/A-9 still outstanding | 2026-12-17 | Programme request and instruction "Approve all A0 to A5" |
| Execution authority | OpenCode | Recorded decisions honestly; Phase 0 gate remains in progress pending evidence/verification | 2026-12-17 | `PROGRAMME-STATUS.md`; this PR |
| Assurance authority | Independent reviewer | PR documentation reviews completed (see PR records); Phase 0 gate verification pending | 2026-12-17 | PR #1188 review record and subsequent PRs |
