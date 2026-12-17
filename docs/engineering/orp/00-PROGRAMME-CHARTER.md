# DZN-ORP-001 — Programme Charter

**Programme:** Delnavazan Comprehensive Platform Audit & Operational Resilience Programme
**Identifier:** DZN-ORP-001
**Status:** Stage A in progress — Phase 0 gate PASSED and independently verified 2026-12-17; Phase 1 in progress; freeze ACTIVE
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

The Academy Administrator recorded decisions A-0..A-5 on 2026-12-17 ("Approve all A0 to A5"), then
approved numbered proposal items 1, 3 and 5, stated **"A2 is live"**, and authorised dispatch of
read-only diagnostic 4 ("Approve 1-3 and 5 / A2 is live / Dispatch diagnostic 4 and start the phase
1 please"). The numbered proposal and evidence mapping are quoted in `PROGRAMME-STATUS.md` §7.
On 2026-12-17 the Administrator additionally supplied a dated operator result: **"17 December
email WhatsApp and sms.ir checked and passed / Default academy email and number as recipient"**
and clarified **"All three received"** (email observed in Inbox not Spam; WhatsApp received;
SMS.ir received). For P0-4 the Administrator stated **"Accepting diagnostics baseline"**, confirmed **"Yes — approve
deferral"** for the named host fields, and confirmed **"Yes — defer all six"** for the remaining
plugin/dependency inventory, integration states, static-serving checks (ORP-OPS-001), feature-flag
audit, host cron/Pi/gateway inventory, and full DNS/SSL-renewal automation—all deferred to
Phase 1/3/9 read-only collection. Earlier reviewer "not verified" outcomes are retained as history
and addressed. **Independent reviewer `ORP-REV-20261217-12` APPROVED — Phase 0 gate verified for
exact revision `dd9e34dd`; PR #1190 merged as `4b16d2f7` after exact-head CI green; Phase 0 PASSED
and Phase 1 started 2026-12-17.** Authoritative detail: `PROGRAMME-STATUS.md` §2, §3b, §6–§8; summary:

| # | Precondition | Position | Basis / limitation |
|---|---|---|---|
| P0-1 | Approved pre-freeze corrective tasks complete | **MET** | A-1 confirmed via numbered proposal item 1; #1100/#1129 remain open under non-mutating review; merging needs explicit freeze exception. |
| P0-2 | Operational notification delivery confirmed | **MET** | Dated operator observation 2026-12-17: email Inbox (not Spam), WhatsApp received, SMS.ir received; default academy email/number recipient (values not recorded); one-time observation vs ongoing Phase 7/8 monitoring. |
| P0-3 | Simplified deployment workflow ready | **MET** | Readiness review §3a; A-9 explicitly approved via item 3; rollback/restore rehearsal residual risk carried Phase 9. |
| P0-4 | Production baseline established | **MET under explicitly approved gate-policy amendment A-11** | Read-only diagnostics runs 49982477241/49982486461/49982481802 + public checks recorded §3b; named remaining fields (web PHP/FPM, workers/limits/extensions, MariaDB version, disk, logs, backups/offsite/restore) plus six explicitly confirmed categories (full plugin/dependency list, remaining integration states, static-serving checks blocked by ORP-OPS-001, feature-flag audit, host cron/Pi/gateway inventory, full DNS/SSL-renewal automation) deferred to Phase 1/3/9 read-only collection via approved diagnostics/sanitized operator reports. Administrator's SSH/Mac/GitHub mention is not session permission for interactive production shell or secrets. |
| P0-5 | Formal feature-development freeze active | **MET** | Freeze ACTIVE from 2026-12-17; notice/exceptions in tracker §6. |
| P0-6 | `AGENTS.md` read and governance applied | **MET** | AGENTS.md v3.2 read and acknowledged. |
| P0-7 | Isolated audit environment | **MET under approved gate-policy change A-10; Phase 0 gate independently verified** | Numbered proposal item 5 explicitly proposed gate-policy change accepting read-only production + CI disposable stacks for Phase 0/4; Administrator approved item 5; reviewer `ORP-REV-20261217-12` APPROVED exact `dd9e34dd`, merged `4b16d2f7`. Phase 4 production-representative data still needs separate approval. |

Failure-injection, concurrency and restore tests stay within disposable stacks unless a separately
approved isolated environment exists; no destructive/exfiltration/live-charge/live-notification
testing against production is authorised. Gate evidence is independent of risk acceptance/policy
amendments; Phase 0 gate passed with independent verification, and each future phase gate requires
its own verified evidence submission.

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
| Academy Administrator | Hamed | Programme mandate; decisions A-0..A-5, confirmations A-1/A-2 live, A-9, gate-policy change A-10 recorded; freeze activated; diagnostics authorised; Phase 1 requested after gate verification | 2026-12-17 | Instructions "Approve all A0 to A5" and "Approve 1-3 and 5 / A2 is live / Dispatch diagnostic 4 and start the phase 1 please" |
| Execution authority | OpenCode | Recorded decisions/evidence; dispatched read-only diagnostics; Phase 0 recorded PASSED after verified verdict; Phase 1 started | 2026-12-17 | `PROGRAMME-STATUS.md`; PRs #1188–#1190 and Phase 1 PR |
| Assurance authority | Independent reviewer | PR documentation reviews; **Phase 0 gate verified (APPROVED) for exact `dd9e34dd`** (`ORP-REV-20261217-12`); Phase 1 gate verification future | 2026-12-17 | PR #1190 review record |
