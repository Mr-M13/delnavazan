# DZN-ORP-001 — Operational Handbook

**Phase:** Operational handover — takes effect **before Phase 10 certification**; Phase 11 is
ongoing operation and continuous improvement (target operating model drafted; not yet in force)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17

> **Status note:** This handbook must be implemented, exercised, agreed and operating **before**
> Phase 10 certification (HO-03/HO-05) — the handover controls are delivered in Phases 6–9 and
> verified in Phase 10. Phase 11 begins after certification and keeps those controls operating and
> improving; it is not the first point at which the handbook takes effect. Existing authoritative
> operational instructions remain `docs/BACKUP-ROLLBACK-RUNBOOK.md`,
> `docs/MEET-RECORDING-RUNBOOK.md`, `README.md`, `deployment/README.md`,
> `docs/engineering/RCA-RAPID-CHANGE-ARCHITECTURE.md` and `AGENTS.md`; this handbook cross-references
> rather than replaces them.

## 1. Operating goal

The Academy Administrator opens Delnavazan in the morning, sees normal operation or a small set of
genuine business decisions/exceptions, acts on them with clear safe information, and closes the
dashboard without needing OpenCode for routine operation. Engineering intervention is reserved for
genuine incidents, changes and unresolved exceptions.

## 2. Operations Centre / System Health dashboard

Target location: existing Delnavazan dashboard (System Health section in Operations Centre), using
real platform monitoring data. Key panels:
- Overall platform availability and critical incident state.
- Financial integrity/reconciliation status, automatic recoveries (last 24h), unresolved exceptions.
- Subsystem health: booking, enrolment, financial reconciliation, student/teacher portals,
  classroom/attendance, email delivery, WhatsApp delivery, recording processing, scheduled
  jobs/queues, database integrity, backup/recovery.
- Recent incidents with affected records, error history, recovery attempts and safe admin actions
  (capability-gated, audited).
- Last integrity/reconciliation scan result; last verified backup time/result.
- Honest `Unavailable`/degraded source states, never synthetic green.

Until this is implemented, existing Overview Needs Attention/Coverage Clock and diagnostics remain
the available surfaces.

## 3. Routine assurance schedule (target after Phase 7/11)

| Interval | Check | What good looks like | Escalate when |
|---|---|---|---|
| Every 1–5 min | Availability, critical services, worker heartbeats | Independent probe up; worker heartbeats fresh | Missed threshold, 5xx, portal/admin unavailable |
| Every 5–15 min | Critical business invariants and incomplete operations | No new invariant violations; pending ops within budget | New financial/enrolment/booking/notification invariant breach or stalled pending ops |
| Hourly | Reconciliation summary, queue health, backup freshness | Queue oldest/depth normal; backup fresh per RPO | Backup older than target, queue backlog growing, reconciliation unresolved |
| Daily | Financial reconciliation vs Stripe, exception review, scheduled-job verification | No unexplained discrepancies; jobs actually ran; exceptions triaged | Unexplained payment/refund/instalment/entitlement delta; job missing |
| Weekly | Reliability report, recurring failures, resource trends | Report produced; trends stable; findings tracked | Repeat failure/incident or declining capacity/trend |
| Monthly | Dependency updates/security posture, access/capability review, performance trends | No unexpected access/dependency/security exposure; performance within baseline | New critical dependency exposure, stale/privileged access |
| Quarterly | Restoration exercise, resilience review, runbook/DR update | Restore from verified backup in isolated env verified/timed; plan updated | Restore failure/RTO miss or unreviewed SPOF |
| Every deployment | Risk-based regression checks + post-deploy read-only verification | Required CI green at exact head; smoke passes; deployed SHA verified | Any failed/pending check or smoke/rollback anomaly |

Tune intervals in Phase 7/11 against measured database/API/cost load rather than blindly tightening
all checks; higher-frequency financial/invariant checks are prioritised for critical workflows.

## 4. Weekly administrator report

Target concise report (from real monitoring/reconciliation data) containing:
- Uptime / availability summary and any critical incidents.
- Confirmed bookings summary/integrity status.
- Payment reconciliation status (including unresolved exceptions).
- Automatic recoveries performed (Level 1/2 counts and outcomes).
- Critical incidents/events and root-cause status.
- Required administrator actions (decisions/approvals awaiting Hamed).
- Operational summary and any items needing attention/engineering recommendation.
- Distinct notification dispatch health and inbox-placement notes if applicable.

The report must not fabricate zeros; unavailable data is labelled unavailable.

## 5. Change governance for future development

Every future change is classified and tested proportionately. The ORP classes map to existing RCA
where possible:

| Class | Scope | Required process | Existing mapping |
|---|---|---|---|
| A — Configuration | Supported operational settings (copy, policy wording, visual tokens, reminder intervals, eligible flags, delegated notification/pricing) | Configuration Centre or authorised automation; draft/validate/publish with reason/sensitive confirmation/audit; rollback via restore new version; no direct DB editing | RCA-1 |
| B — Low risk | Narrow presentation allowlist (safe CSS / verified raster images) | Targeted CSS/presentation contract, trusted guard classification, all required check names complete via fast path, canonical auto-deploy; no weakening of safeguards | RCA-2 |
| C — Business logic | Non-critical application logic outside critical finance/security/schema | Full PR gate, integration/regression tests for affected rules/workflows, traceability update | RCA-3 (standard) |
| D — Critical | Finance, security/auth, schema/migrations, booking/enrolment critical paths, notifications delivery infra, concurrency/idempotency/recovery, infrastructure/CI/deployment | Full PR gate, independent review for comprehensive change, stronger failure/concurrency/regression tests, rollback/backup preparation for data-affecting changes, migration compatibility, post-deploy verification | RCA-3 full + AGENTS.md §1.6 |
| E — Emergency | Active production outage/security/data risk | Controlled emergency process through existing authorised incident/deploy/rollback path; record exception, approval, actions and retrospective finding; no silent safeguard bypass | Existing incident/emergency process |

For every new critical feature or fix, require: authoritative owner/workflow/state rules, error
classification and structured logging/correlation, idempotency/concurrency safety, audit trail,
monitoring/health signal, recovery/escalation path, and regression protection. Update business
rules/invariants/traceability/runbooks in the same change where behaviour changes.

## 6. Deployment and rollback routine

- OpenCode works on a short-lived branch from current `origin/main`, one concern, runs applicable
  native checks with `AGENTS.md` §2 rules, self-reviews and for comprehensive changes obtains
  independent reviewer verdict for exact revision.
- Merge only when all required checks are green at strict up-to-date head and review threads
  resolved; docs-only no production dispatch (state production SHA).
- Production deploy only via canonical `deploy-production.yml` from `main` with exact SHA; check no
  deploy already queued/running; host lock/migration compatibility/db snapshot/cache flush/immutable
  release/previous backup; smoke read-only.
- If deploy/rollback issue: follow incident runbook IR-08 and `docs/BACKUP-ROLLBACK-RUNBOOK.md`;
  automatic rollback only when DB proven unchanged; schema-changing failure stays in maintenance
  for operator restore/reviewed forward fix; never dispatch overlapping deploys.

## 7. Backups and restoration routine

- Host tooling installed via protected `install-production-host-tooling.yml` from `main`;
  nightly rollback point includes DB export, public_html archive excluding cache and manifest with
  build/schema identity; keeps newest 2; optional encrypted offsite remote is owner action.
- Operator verifies backup freshness/checksum monthly and performs quarterly isolated restore
  exercise per `13-DISASTER-RECOVERY-PLAN.md`; records timings/evidence.
- Restore is operator-only under maintenance with `--confirm RESTORE`; never automatic from CI.
- If recordings/transcripts require separate backup, include them in the recovery exercise and
  retention review.

## 8. Incident and exception handling

- Use `12-INCIDENT-RESPONSE-RUNBOOK.md` for detect→contain→diagnose→recover→verify.
- Reconciliation exceptions appear with safe actions: Level 1/2 may have been handled
  automatically; Level 3 waits for Administrator approval with context/affected records/safe
  actions; Level 4 signals containment/engineering intervention.
- Financial corrections, entitlement changes and destructive operations are never automatic; use
  approved services/workflows with reason, backup/export where applicable, fingerprint/confirm
  token and audit.
- Weekly report flags persistent/recurring failures and recommended follow-up; deferred non-critical
  items live in `10-REMEDIATION-REGISTER.md` backlog.

## 9. Access, secrets and dependency housekeeping

- Review admin/GitHub/provider access at least monthly; least privilege; no shared credentials in
  docs; revoke stale accounts/tokens; Support View remains owner-claimed bounded read-only unless
  audited full access.
- Track external dependency/provider versions and GitHub Actions supply-chain posture (prior SEC-07
  candidate) through an approved separate governance/security PR; do not silently change controls
  during remediation.
- Keep provider template approvals/Meta mapping distinct from local copy; do not claim inbox
  placement from internal dispatch metrics.

## 10. Handover readiness criteria (must be satisfied before Phase 10 certification)

Operational handover is ready for certification only when:
- Monitoring/dashboard/reconciliation/recovery are live and verified with real data.
- Routine checks/reports are scheduled, owned and operating, with escalation tested.
- Runbooks, DR plan, backup/restore and rollback have been exercised and updated.
- This handbook is exercised and agreed, and the weekly report/admin workflow has been demonstrated.
- `14-ACCEPTANCE-CRITERIA.md` Handover 0/5 criteria are MET and the evidence packet is approved by
  the independent reviewer.
- Permanent change-governance requirements are merged through their own governance PRs with
  `AGENTS.md` kept in sync.

**Final certification decision (Phase 10, before Phase 11):** after all 26 criteria are MET and the
independent reviewer report is complete, the Academy Administrator records final certification
approval, which is the decision that lets the Phase 10 gate pass. **Phase 11 then begins:** the
routine checks/reports continue in operation, and periodic reviews maintain this handbook and all
ORP registers.
