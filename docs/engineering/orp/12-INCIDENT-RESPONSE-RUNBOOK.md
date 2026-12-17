# DZN-ORP-001 — Incident Response Runbook

**Phase:** 9 / 11 target operational runbook (draft; to be exercised and refined in Phase 4/9/11)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17

## 1. Principles and authority

- Protect students, teachers, money, data and trust first; restore service safely; preserve evidence.
- Production is **read-only for coding sessions** except through the authorised, protected workflows
  and corrective commands enumerated in `AGENTS.md` §2 and existing incident/deployment processes.
- Never run direct production database writes, shell commands or secret disclosure. Never paste
  secrets/PII into tickets, docs or logs.
- An active P0 may use the existing authorised incident/rollback/containment process as an exception
  to the feature freeze, with retrospective record in `10-REMEDIATION-REGISTER.md` §5 and a finding.
- Operator-only actions (database restore, credential rotation in provider dashboards, host access)
  require the Academy Administrator / authorised operator.

## 2. Roles

| Role | Responsibilities |
|---|---|
| Incident Lead | OpenCode session or operator coordinating triage, containment, communication, evidence and follow-up. |
| Academy Administrator | Business decisions, external communication approval, financial/entitlement corrections, risk acceptance. |
| Independent Reviewer | Post-incident technical review for high-severity incidents where applicable. |
| Provider/Operator contacts | Hosting, Google, Meta, Stripe, SMS/email provider support; host console actions. |

## 3. Severity

- **SEV-1 / Critical:** production outage, data loss/corruption, financial corruption/leak, serious
  security/privacy compromise, or platform-wide failure affecting students/teachers. Immediate
  containment; independent review.
- **SEV-2 / High:** major workflow failure (bookings, enrolment activation, payments, notifications,
  classroom/recording) with meaningful operational impact and workaround/limited blast radius.
- **SEV-3 / Moderate:** limited or recoverable degradation; correct operation for most users, manual
  workaround.
- **SEV-4 / Low:** minor/cosmetic, no data/financial/security impact; schedule normally under freeze
  exception only if urgent.

## 4. Standard lifecycle

### Detect
- Source: independent alert/probe, System Health dashboard, administrator report, provider
  notification, reconciliation exception, worker heartbeat miss, failed deployment/smoke.
- Record time detected, detector, symptoms, affected workflows/versions, initial severity.

### Contain
- Stop the harm with the least destructive reversible action:
  - Failed/mid-deployment: follow deploy workflow failure/rollback decision; keep maintenance on if
    schema/migration state uncertain; do not restore DB automatically.
  - Suspected compromise: revoke/rotate affected credential via provider dashboard (operator), disable
    exposed capability/route, preserve logs.
  - Payment/entitlement ambiguity: pause automatic correction/notification for affected workflow;
    do not grant/remove entitlement manually without approval.
  - Notification storm/failure: pause campaign/dispatch via supported control (cutover/rule state)
    without deleting outbox evidence.
- Record containment action, authoriser, time and effect.

### Diagnose
- Establish timeline, correlation IDs, affected records/entities (counts/references in sanitised
  form), whether external side effects occurred, whether data consistency holds.
- Use only read-only diagnostics: `diagnose-production-release`, `diagnose-production-google-oauth`,
  `diagnose-production-static-serving`, `intro-preflight-diagnostic`,
  `diagnose-post-intro-enrolment`, record Inspect diagnostics, read-only logs/health.
- Check recent deployments/RCA classification, configuration publishes (Configuration Centre
  history/audit), provider status, queue/worker state, DB locks/load (via approved read-only means).
- Separate facts from hypotheses; list unverified areas.

### Recover
- Choose safest recovery proportionate to state:
  - Retry/resume via existing idempotent worker/recovery authority.
  - Configuration rollback via Configuration Centre restore (new audited version).
  - App rollback via deploy workflow when DB state proven compatible/unchanged.
  - Operator restore from verified backup per `docs/BACKUP-ROLLBACK-RUNBOOK.md` when schema/data is
    corrupt/incompatible (under maintenance mode, `--confirm RESTORE`).
  - Guarded corrective workflow for enumerated corrections only, with report first, verified DB
    export, fingerprint, confirm token and audit; explicit Administrator approval for material
    financial/entitlement corrections.
- Every recovery action must be idempotent/bounded and verified; never mutate records repeatedly to
  make a symptom disappear.

### Verify
- Confirm final authoritative state and invariant: booking occupancy, payment vs entitlement,
  enrolment/lessons, notification delivery, recording availability, site smoke, health indicators.
- Take post-recovery backup point where data changed (if approved/available).
- Confirm no duplicate side effects and affected users/teachers can proceed.
- Record checks, commands/workflow URLs, timestamps and outcomes.

### Close and learn
- Record incident timeline, root cause, blast radius, financial/privacy/security impact, containment
  and recovery evidence, residual risk.
- Enter finding(s) in `08-AUDIT-FINDINGS.md`; add remediation/regression test requirement; update
  runbooks/monitoring; update `10-REMEDIATION-REGISTER.md` §5 for emergency containment.
- Obtain independent review for SEV-1/SEV-2 where appropriate.

## 5. Communication

- Use a single incident record (sanitised). Internal updates at discovery, containment, recovery,
  closure or at agreed intervals.
- External student/teacher/provider communication requires Administrator approval; be accurate about
  known facts, do not promise unverified restoration times.
- Never include credentials, full payment data, private recordings or unnecessary personal data.

## 6. Scenario runbooks

### IR-01 Site outage / public site or portal unavailable
- **Detect:** independent uptime alert, 5xx/timeout observation, admin report, failed smoke.
- **Contain:** determine scope (host, DNS/SSL, PHP fatal, plugin, DB, maintenance mode stuck). If
  maintenance mode is active from failed deploy, follow deploy/maintenance procedure; do not disable
  safeguards blindly.
- **Diagnose:** `diagnose-production-release`, read-only host/status evidence, recent deploy runs,
  PHP error/log evidence through approved read-only means, certificate/DNS expiry, DB availability.
- **Recover:** if recent deployment caused, apply guarded app rollback per deploy workflow if DB
  proven unchanged; if plugin/config regression, revert via reviewed hotfix/approved emergency
  process or config restore; if host/provider outage, engage provider/operator; if DB failure, follow
  IR-02/DR.
- **Verify:** read-only production smoke (`production-smoke.sh`), critical portals/admin load,
  scheduler/worker health, no data corruption.

### IR-02 Database corruption / failure
- **Detect:** DB connection errors, integrity alarms, restore needed after destructive event,
  unexplained data inconsistency, failed migration.
- **Contain:** stop writes/put under maintenance via approved process; preserve current DB snapshot/
  logs; do not run ad-hoc destructive queries.
- **Diagnose:** determine extent, most recent verified backup point and schema/build identity,
  whether corruption is logical (bad rows) vs infrastructure failure. Identify records
  affected/authoritative source (e.g., Stripe for payments).
- **Recover:** database restore is **operator-only** per `docs/BACKUP-ROLLBACK-RUNBOOK.md` /
  `13-DISASTER-RECOVERY-PLAN.md`; follow that runbook's authoritative steps and commands exactly
  (do not use an abbreviated command sequence here). Its non-negotiable gates include: no
  deployment **queued or running** and no other restore in progress; confirmed dry-run with recorded
  point build_id/schema_version; on schema mismatch, the canonical deploy workflow accepts only
  the **exact current `origin/main` SHA** with a successful PR runtime gate. If the recorded build
  is exactly current `origin/main`, redeploy it through the canonical workflow **before**
  restoring; if it is an older/prior build, the workflow will reject it — stop in maintenance and
  escalate for an explicitly authorised operator pairing/recovery path (never force an old SHA,
  bypass the source gate or restore first hoping to redeploy afterward). Restore under maintenance
  only after an authorised pairing path; never automatic DB restore. Logical data correction only
  through an approved reviewed corrective command/workflow with backup and audit where enumerated
  in `AGENTS.md` §2.
- **Verify:** DB integrity checks, schema version, app startup, critical workflow checks, smoke,
  reconciliation of data since last backup (payments/notifications/calendar) and remediation of
  gaps.

### IR-03 Payment discrepancy / lost or duplicate webhook / failed refund
- **Detect:** reconciliation exception, Stripe dashboard discrepancy (operator), student/admin
  report, duplicate charge/activation alarm, failed refund state.
- **Contain:** do not automatically alter entitlements or re-charge; pause affected automatic
  recovery/notification if loops possible; preserve provider event/payment IDs (sanitised).
- **Diagnose:** authoritative source is Stripe payment/refund records; compare internal
  payment/offer/instalment/refund/entitlement; check webhook receipt logs, idempotency keys,
  settlement/activation history, out-of-order events; verify whether provider actually captured/
  refunded. Never assume internal record correct.
- **Recover:** deterministic missing local projection of verified paid event may use tested resume/
  reconciliation path (Level 2) if unambiguous; amount mismatch, duplicate/over-refund, late payment
  after closure or entitlement correction requires **Administrator approval (Level 3)** and an
  authorised corrective workflow/service. Refund over-collection via provider action by authorised
  operator; record audit. Repeat webhook replay must be idempotent.
- **Verify:** authoritative vs internal reconciliation for all affected records, correct entitlement
  once, customer communication if approved, no duplicate notifications.

### IR-04 Notification delivery failure / provider outage / inaccurate status
- **Detect:** provider errors/outage, backlog/oldest pending alarm, bounce/complaint reports,
  admin/student report, receipt status anomaly.
- **Contain:** keep outbox/pending evidence; avoid duplicate sends by not manually re-triggering
  without idempotency; if rule/config error, pause affected event/rule via supported audited control.
- **Diagnose:** check internal outbox/claim status vs provider API status vs actual mailbox/device;
  distinguish internal dispatch, provider hand-off and inbox placement; verify recipient/template
  mapping/approval state (Meta approval not assumed). Use Notifications delivery logs/test panel
  (admin contacts only).
- **Recover:** apply the ordered decision rule in `11-RESILIENCE-ARCHITECTURE.md` §5: containment
  and current eligibility first (obsolete/cancelled/superseded or contained notifications are
  suppressed/escalated, never replayed even with dedupe proof), then allow bounded provider-aware
  retry only for confirmed non-delivery/transient failures before provider acceptance, or an
  unknown outcome satisfying every exact-request provider-idempotency condition (exact request
  guaranteed, guarantee verified valid at replay time, identical key/payload, verifiable provider
  result). A local outbox key/lease or generic provider claim is not proof; any unverified condition
  keeps the outcome unknown—durably record ambiguity/guard and escalate for Level 3 review, never
  blindly resend (prior `NOT-02` risk). Fix provider credentials/config through authorised
  settings/approved workflow (no secrets in tickets); use approved template recreation workflow for
  missing Meta templates; suppress obsolete reminders.
- **Verify:** new test/real delivery outcome accurate, backlog draining, no duplicate messages,
  admin visibility, SPF/DKIM/DMARC and mailbox placement evidence where email affected.

### IR-05 Classroom / Google Meet / Calendar failure
- **Detect:** student/teacher cannot join, Meet link missing, calendar projection failure, OAuth
  error, calendar worker alert.
- **Contain:** preserve confirmed booking; do not cancel/rebook en masse; communicate workaround
  (manual link/alternate arrangement) with approval.
- **Diagnose:** OAuth scope/credential status (`diagnose-production-google-oauth`), calendar job/
  projection state, Meet creation response/logs, schedule version, worker heartbeat. Check whether
  DB confirmation committed before external failure.
- **Recover:** sessions must **not** dispatch `recover-production-calendar-job` or re-run the
  production projection worker directly: that workflow is not an enumerated corrective command in
  `AGENTS.md` §2 and does not provide that contract's report/export/fingerprint/token flow, so
  workflow existence is not session authorisation. Escalate to the Academy Administrator/operator
  and use only an existing authorised incident/rollback path or a separately approved corrective
  procedure after any required governance change. If teacher/student impact requires reschedule,
  use the canonical reschedule authority with version checks (once that path is authorised for the
  actor).
- **Verify:** Meet link works, calendar event correct time/timezone/teacher, projections idempotent
  and latest schedule version, notifications accurate, no duplicate events.

### IR-06 Recording / storage failure
- **Detect:** missing/failed recording, upload/archive error, playback gateway failure, disk/storage
  alert, retention job failure.
- **Contain:** preserve original/local recording and logs; do not delete source until verified
  archive; disable playback only for affected scope if privacy/authorisation concern; stop retention
  purges for affected scope if safety uncertain.
- **Diagnose:** follow `docs/MEET-RECORDING-RUNBOOK.md`; check consent state, device/Pi recorder,
  upload/archiver service logs, storage capacity, playback gateway/stream access, retention policy
  state, exact recording version.
- **Recover:** apply the ordered decision rule in `11-RESILIENCE-ARCHITECTURE.md` §5: containment
  and current eligibility first (contained/consent-withdrawn/obsolete recording actions are not
  replayed), then retry archive/upload from preserved original only when confirmed not accepted or
  every exact-request provider-idempotency condition is proven; for unknown upload/archive outcomes
  verify original/archive state before any re-upload and escalate ambiguous cases (Level 3) rather
  than duplicating; restart service per operations procedure; restore missing file from verified
  backup/archive if available; if consent conflict or data loss, escalate to Administrator/privacy
  review.
- **Verify:** recording playable by authorised users only, checksum/archive verified, consent/
  retention correct, original safely cleaned only after verification, incident/finding recorded.

### IR-07 Compromised credentials / suspected unauthorised access
- **Detect:** security alert, anomalous admin/provider activity, leaked secret, unexpected config/
  financial/entitlement change, audit anomaly.
- **Contain:** immediately rotate/revoke compromised credential via provider/operator console and
  GitHub/host settings (never paste values); revoke sessions/tokens as supported; block offending
  account/route; preserve evidence/logs; consider pausing affected integration.
- **Diagnose:** determine credential type/scope, access window, actions taken, data exposed,
  financial impact, whether audit/wordpress activity shows unauthorised writes. Identify legal/
  privacy notification obligations for Administrator/professional advice.
- **Recover:** restore legitimate config/records through authorised correction with audit; patch
  root cause (permission, secret handling, dependency, leaked file); rotate related secrets as
  needed; increase monitoring temporarily.
- **Verify:** old credential invalid, new working securely (value not stored in docs), audit of
  changes, no anomalous access, affected users/regulator communication per Administrator/legal
  decision. SEV-1 requires independent review and findings.

### IR-08 Failed production deployment
- **Detect:** failed `deploy-production.yml` run, failed smoke/migration/identity check,
  post-deploy error alert.
- **Contain:** deployment workflow keeps maintenance on for migration/identity failure and preserves
  DB backup; do not dispatch a second deploy while one queued/running; do not bypass checks. Check
  host lock.
- **Diagnose:** inspect workflow logs/decision output (sanitised), migration compatibility snapshot,
  which step failed, whether DB schema changed, whether app files were rolled back, deployed vs
  source SHA.
- **Recover:** follow documented guarded retry or rollback procedure. If DB unchanged and
  application rollback safe, recover previous release/build via workflow as designed; if schema
  changed/unknown, remain in maintenance and plan operator restore or forward fix through reviewed
  deployment. Remember the canonical deploy workflow accepts only current `origin/main` with a
  successful PR gate: an older backup build cannot be dispatched through it, so schema-mismatched
  restore requires an authorised operator pairing/recovery escalation (never force an old SHA or
  bypass the gate); never automatic DB restore. For corrective production commands only enumerated
  workflows with exact SHA/report/export/fingerprint/token.
- **Verify:** site smoke read-only, maintenance off only when safe, deployed SHA matches intended,
  migration state healthy, critical workflow/health checks, deployment history updated; record
  release evidence.

### IR-09 Scheduled worker / cron stopped or backlog growing
- **Detect:** missed worker heartbeat, oldest pending/backlog alarm, stale leases, no reminders/
  activation/retention activity, admin report.
- **Contain:** identify whether single worker/queue or all background processing; prevent duplicate
  manual runs or conflicting leases.
- **Diagnose:** read-only worker status/logs, WP-Cron vs host cron/Pi units, DB queue state, last
  successful run, fatal errors/locks, server resource exhaustion.
- **Recover:** before restarting any worker that can reclaim stale work, apply the single ordered
  decision rule in `11-RESILIENCE-ARCHITECTURE.md` §5: (1) containment and current eligibility
  first—contained, obsolete/cancelled or superseded actions must not replay even with provider
  dedupe proof; (2) classify outcome (confirmed not applied / confirmed applied / unknown); (3)
  retry bounded pending work only where there is no external side effect, confirmed non-acceptance,
  or every exact-request provider-idempotency condition is proven and the action is still eligible.
  For any unknown outcome not meeting all conditions (or now contained/obsolete), install and
  verify the durable block/next-dispatch guard **before** worker restart/reclaim so blocked work
  cannot dispatch, then route to Level 3 review. Restart the worker through the approved operational
  procedure/operator action; clear stale leases only per documented safe mechanism; scale or fix
  resource/configuration issue.
- **Verify:** heartbeat resumes, backlog drains without duplicates, business invariants
  (activation/reminders/retention) catch up accurately, root cause finding/monitoring added.

### IR-10 Backup/restore event
- Triggered by DR exercise or real recovery need. Follow `13-DISASTER-RECOVERY-PLAN.md` and
  `docs/BACKUP-ROLLBACK-RUNBOOK.md`. Operator-only restore; record timings/evidence; verify with
  smoke/critical workflows/reconciliation.

## 7. Incident record template

```text
Incident ID:
Severity:
Detected at / by:
Status (detect/contain/diagnose/recover/verify/closed):
Affected systems, workflows, records (sanitised references/counts):
Source/deployed SHA/version:
Timeline (UTC): detection, containment, diagnosis, recovery, verification:
Root cause (established / hypotheses):
Business/financial/security/privacy impact:
Containment and authorisation:
Recovery action + workflow run URL/audit event:
Verification evidence:
Unverified areas / residual risk:
Follow-up finding IDs / remediation / regression tests:
Independent review:
Communication record:
```
