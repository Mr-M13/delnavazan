# DZN-ORP-001 — Disaster Recovery Plan

**Phase:** 9 — Infrastructure resilience and disaster recovery (draft; restoration not yet
demonstrated under ORP)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17
**Procedure reference:** `docs/BACKUP-ROLLBACK-RUNBOOK.md` (authoritative operational steps; not
duplicated here)

> **Current status:** The repository contains backup/restore script and workflow tooling, but the
> latest host backup point, offsite status, restore rehearsal and measured RTO/RPO are **not
> independently verified**. RPO/RTO below are targets pending Phase 9 evidence.

## 1. Objectives (proposed; validate in Phase 9)

| Objective | Proposed target | Current evidence / gap |
|---|---|---|
| Recovery Point Objective (RPO) | ≤ 1 hour (or Administrator-approved achievable target) | Nightly rollback point (03:07 UTC per runbook) does not alone meet a 1-hour RPO. Higher frequency/continuous backup would need cost-aware decision; otherwise explicitly approve a larger RPO and record residual risk. |
| Recovery Time Objective (RTO) | ≤ 2 hours for critical service | Unmeasured until restore rehearsal. |
| Backup retention | Newest 2 rollback points on host (`DZN_BACKUP_KEEP=2` default) plus offsite if configured | Host/offsite state unverified; recordings/transcripts strategy to confirm. |
| Restore validation | Quarterly exercise + after significant changes, recorded | Not yet exercised under ORP. |

## 2. Assets and backup coverage

| Asset | Current repository evidence | Coverage status | Required Phase 9 confirmation |
|---|---|---|---|
| MariaDB/WordPress database | `backup-point.sh`: gzip + SHA-256 DB export; manifest includes schema version/build ID | Implemented in tooling; freshness/host run UNVERIFIED | Latest point timestamp, checksum, schedule status; offsite copy; restore timing |
| Application code (plugin/theme/deployment scripts) | Immutable release artifact / previous release backup in deploy workflow; code also in GitHub main | Implemented in deploy tooling; deployed SHA known (`d06aa46d`) | Confirm previous release backup exists on host for current deploy; redeploy-from-main procedure |
| Configuration (WordPress options/plugin settings, Configuration Centre versions, integration config) | Included in DB export; config versions in DB append-only tables; secrets live in environment/GitHub/host, not in DB docs | Partial: DB config covered by DB backup; secret/config names documented, values must be recoverable from owner secret store | Confirm external secret recovery ownership/access (Stripe/Google/Meta/SMS/email/storage, GitHub deploy secrets) without copying values |
| `public_html` uploads/media | `public_html` archive excluding `wp-content/cache` per runbook | Implemented in tooling; size/duration UNVERIFIED | Confirm uploads included (outside cache) and archive restore verified |
| Recordings / transcripts | Separate services/playback gateway/LiveKit/Pi infrastructure and retention migration 102; runbook `docs/MEET-RECORDING-RUNBOOK.md` | UNVERIFIED — own storage/retention/backup strategy required | Document storage location, retention, backup/redundancy, restore path and privacy rules |
| Operational/engineering documentation | Repository docs + this ORP set | Git-backed; recoverable with repo | Confirm no critical operational knowledge exists only on host/chat |
| Raspberry Pi recorder / projection infrastructure | `services/infra` scripts/units in repo; device state on host/Pi | UNVERIFIED | Image/config backup/provisioning procedure; spare/recovery plan |
| Playback gateway / recorder-archiver services | Code in `services/`; deployment state on host | UNVERIFIED | Service units/config backup and restart/redeploy procedure |
| Host cron/tooling | `~/bin/dzn-backup-point.sh`, `dzn-restore-point.sh`, cron marker from install workflow | Tooling install recorded historically; current host state UNVERIFIED | Verify files/permissions/cron/logs via operator read-only check |

No secret values, tokens or personal data may be stored in this plan or its evidence.

## 3. Recovery strategies by failure scenario

### 3.1 Application/code regression with unchanged database → guarded app rollback
- Preferred when deploy failed before DB change or new code is incompatible with same schema and
  database is proven unchanged.
- Use the deploy workflow's guarded rollback decision/previous release backup; keep maintenance
  state until smoke passes; never automatic DB restore.
- Evidence required: deployed/rollback SHA, decision output, smoke result, deployment history entry.

### 3.2 Database loss/corruption/schema incompatibility → operator restore from verified point
- Authoritative step-by-step: `docs/BACKUP-ROLLBACK-RUNBOOK.md` (not duplicated). Summary:
  1. Academy Administrator/operator authorises maintenance and restore.
  2. Identify newest valid rollback point whose manifest build identity/schema pairs with deployed
     code (or redeploy matching build). Verify gzip and SHA-256.
  3. Put site in maintenance; run `restore-point.sh --confirm RESTORE` (newest or named point)
     using reviewed host tooling. Script refuses corrupt archive, missing token or non-pairing
     schema; it prints point build identity to redeploy.
  4. Redeploy matching build SHA through canonical deploy workflow if needed (not direct scripts).
  5. Verify DB integrity, app startup, critical workflows (login/portal, booking read, enrolment
     read, payment reconciliation read, notification queue state, Meet/calendar state) and remove
     maintenance only when safe.
  6. Reconcile data created after the backup point: Stripe payments/refunds and provider webhooks
     are authoritative external evidence; notifications/calendar/lessons may need bounded replay/
     recovery through reconciliation (never blind duplication). Record and resolve differences.
- Recovery is **operator-only** and never runs from CI. Sessions only dispatch approved read-only
  diagnostics/corrective workflows or coordinate.

### 3.3 Hosting outage / provider outage
- Engage hosting/provider support; verify DNS/SSL; if host is lost, provision recovery host or
  restore to approved environment using latest DB/public_html/artifacts and protocol configuration.
- Notify users via approved channel if prolonged.

### 3.4 Credential compromise / secret loss
- Revoke/rotate at provider/owner; restore access from owner secret store; redeploy config where
  needed; audit all activity since exposure; record privacy/legal assessment with Administrator.

### 3.5 Raspberry Pi / recording storage failure
- Preserve any local originals; replace/reprovision device from documented setup; restore archived
  recordings from archive/storage backup; if unrecoverable, disclose to affected users per
  Administrator/privacy decision and record finding. Retention jobs paused if storage state
  uncertain.

### 3.6 Deployment failure with schema migration
- Deploy workflow stops on migration/identity failure and keeps maintenance on; preserves DB backup.
  Do not automatically roll back DB. Decide: safe forward-fix deploy after reviewed correction, or
  operator restore to pre-migration point and redeploy matching prior build. Evidence: migration
  logs, compatibility snapshot, backup manifest, decision record.

## 4. Restore rehearsal plan (Phase 9 gate)

Goal: prove restorable backups, app startup, critical workflows and measure RTO. Must run in an
**isolated environment** with anonymised data, provider outbound disabled/doubles, maintenance and
no real charges/notifications/live calendar changes/private recordings.

1. Obtain/approve a recent verified backup point (DB export + public_html archive + manifest) and
   record timestamp, size range (not sensitive details), checksum verification result, build ID and
   schema version.
2. Provision isolated stack/host namespace (disposable MariaDB/WordPress or approved staging).
3. Verify checksum and restore database and files using the same reviewed procedure as production
   where feasible; record start/end UTC and restoration duration.
4. Start app/plugin at matching build/schema; run startup/migration check (must not mutate schema
   unexpectedly if already matching).
5. Execute representative critical workflow read/write checks with synthetic identities: admin
   login/Overview read, student/teacher portal read, booking slot-conflict read/creation, canonical
   enrolment/lesson/attendance read, notification queue test to admin-only synthetic contact,
   recording playback access with synthetic asset, provider doubles only.
6. Verify DB integrity/invariants (referential checks, schema version, key table row counts) and
   record any failures.
7. Measure total RTO from decision to verified service; compare with target; record gap and
   remediation.
8. Destroy/isolate sensitive copies and record sanitisation; no real data leaves approved
   environment.
9. Independent reviewer verifies evidence; DR gate passes only when restoration, deployment
   rollback and representative DR are demonstrated.

## 5. Backup operational verification checklist (host/operator evidence)

- Latest backup manifest exists at expected host location; timestamp within RPO expectation; size
  plausible.
- SHA-256 matches manifest; archive readable; build_id/schema_version recorded.
- Nightly cron/unit installed and running; logs show recent successful run; failure notification
  exists (or define one).
- Retention keeps newest 2 as intended without deleting only valid point prematurely.
- Offsite optional rclone remote configured/encrypted (owner action) or risk explicitly accepted in
  `16-FINAL-CERTIFICATION.md`.
- Host disk has headroom for backup + archive; recording storage separate if applicable.
- Restore script and `~/bin` permissions/cron verified; runbook current.

## 6. Roles and responsibilities

| Action | Execution | Authorisation/verification |
|---|---|---|
| Apply normal backup/restore tooling to host | Approved deploy/tooling workflow for install/backup; operator for restore | Academy Administrator / operator |
| Perform production restore | Operator only (never CI/session) | Academy Administrator approval + maintenance + verified backup |
| Dispatch read-only diagnostics/corrective workflows | OpenCode via approved workflows from main | Exact SHA/report/export/fingerprint/token, audit |
| Verify recovery evidence | OpenCode + independent reviewer | Test/evidence record in this document |
| Accept residual DR risk (e.g., RPO gap/offsite) | Academy Administrator | Recorded in `16-FINAL-CERTIFICATION.md` |

## 7. DR exercise history and evidence

| Date | Type (restore / rollback / provider / DR) | Environment | Backup point/revision | Start–end UTC | Measured RTO/RPO | Result | Evidence link | Reviewer |
|---|---|---|---|---|---|---|---|---|
| — | None completed under ORP | — | — | — | — | — | — | — |

## 8. Maintenance

Review this plan after any architecture/hosting change, incident, backup tooling change, or at least
quarterly. Update evidence and RPO/RTO with measured values. Keep links to authoritative runbooks
current; do not duplicate their procedures in a divergent way.
