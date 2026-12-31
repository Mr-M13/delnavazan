# DZN-ORP-001 — Disaster Recovery Plan

**Phase:** 9 — Infrastructure resilience and disaster recovery (draft; restoration not yet
demonstrated under ORP)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17
**Procedure reference:** `docs/BACKUP-ROLLBACK-RUNBOOK.md` (authoritative operational steps; not
duplicated here)


**2026-12-31 revised strategy proposal (pending approval):** record [`47`](47-REVISED-GOOGLE-DRIVE-BACKUP-AND-DR-STRATEGY-20261231.md) audits the existing canonical/rclone/UpdraftPlus coverage and proposes consolidation on the existing paid Google Drive subscription with canonical rclone-crypt primary backups, bounded retention, encrypted conditional UpdraftPlus secondary/retirement, and Mac-first isolated O-6 rehearsal (US$0 incremental paid infrastructure). No backup configuration, backup file, production data transfer or paid resource change is made by the proposal; this DR plan and existing controls remain in force until Administrator approval; O-6/ORP-DEP-003 remain OPEN/unwaived and recovery readiness UNVERIFIED.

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
- Authoritative step-by-step procedure and commands: `docs/BACKUP-ROLLBACK-RUNBOOK.md` (operating
  rules, restore preconditions, dry-run, restore, schema-mismatch branch, verification). **Do not
  use a shortened command sequence from this plan.** Follow that runbook exactly; non-negotiable
  gates that must be recorded in the change ticket/evidence:
  1. Academy Administrator/operator authorises maintenance and restore.
  2. Confirm **no deployment is queued or running and no other restore is in progress** before
     starting.
  3. Run the runbook's confirmed dry-run for the chosen point and record its `build_id` and
     `schema_version`; the dry-run verifies manifest, checksums, archive integrity and schema
     pairing without changing anything.
  4. **Schema-mismatch order and workflow limit:** if the point's schema does not pair with deployed
     code, follow the runbook's mismatch branch. The canonical `deploy-production.yml` accepts only
     the **exact current `origin/main` SHA** with a successful PR runtime gate — it cannot dispatch
     an arbitrary older backup build. Therefore:
     - if the recorded matching build is exactly current `origin/main`, redeploy it through the
       canonical workflow **before** restoring; or
     - if the recorded build is not current `origin/main` (older/prior build), **stop and remain in
       maintenance**, preserve current data/backups, and escalate to the Academy Administrator/
       operator for an explicitly authorised pairing/recovery path (for example a reviewed
       operator-approved recovery using matching artifacts, or a compatible point/forward-fix
       decision). Do not attempt to force the canonical workflow with an old SHA, do not bypass the
       deploy source gate, do not routinely use `--force`, and never restore first hoping to
       redeploy the prior build afterward. Restore only after an authorised pairing path is
       established.
  5. Run the restore exactly as the runbook specifies. The script refuses corrupt archives, missing
     tokens or non-pairing schema and leaves/re-enables maintenance on failure; never disable
     maintenance by hand.
  6. Verify DB integrity, app startup, critical workflows (login/portal, booking read, enrolment
     read, payment reconciliation read, notification queue state, Meet/calendar state) and remove
     maintenance only when safe per the runbook.
  7. Reconcile data created after the backup point: Stripe payments/refunds and provider webhooks
     are authoritative external evidence; notifications/calendar/lessons may need bounded safe
     recovery through reconciliation (never blind duplicate sends). Record and resolve differences.
- Recovery is **operator-only** and never runs from CI. Sessions do not run restore scripts or
  dispatch non-enumerated production recovery workflows; they may use approved read-only
  diagnostics, precede an authorised corrective workflow where enumerated in `AGENTS.md` §2, or
  coordinate with the operator/Administrator.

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
  operator restore to a compatible pre-migration point. Pairing rule: the canonical deploy workflow
  accepts only the exact current `origin/main` SHA with a successful PR runtime gate. If the
  matching prior build is not current `origin/main`, the canonical workflow will reject it — stop
  in maintenance and escalate for an explicitly authorised operator pairing/recovery decision
  rather than bypassing the gate or restoring then attempting an unauthorised old-build deploy.
  Evidence: migration logs, compatibility snapshot, backup manifest, pairing decision record.

## 4. Restore rehearsal plan (Phase 9 gate)

Goal: prove restorable backups, app startup, critical workflows and measure RTO. Must run in an
**isolated environment** with anonymised data, provider outbound disabled/doubles, maintenance and
no real charges/notifications/live calendar changes/private recordings.

**Mandatory isolation gate before import or startup:** backup archives contain `wp-config.php` with
live database credentials and salts (`docs/BACKUP-ROLLBACK-RUNBOOK.md`). Before importing,
extracting or starting any restored copy, verify and record that: (a) it runs in a disposable /
approved isolated environment with its own database credentials and `WP_ENVIRONMENT_TYPE=local` or
equivalent; (b) restored configuration cannot connect to the production database or production
services; (c) provider outbound (email/WhatsApp/SMS/Stripe/Google/calendar/recording) is disabled
or pointed only at local doubles; (d) restored credentials/secrets are replaced or neutralised and
the environment is not web-served publicly; (e) the restore is not run through the production
restore script on a non-production target where it correctly refuses. Never copy a production
`public_html` (with live `wp-config.php`) to a host directory and import/start it; use the
disposable stack procedure in `docs/BACKUP-ROLLBACK-RUNBOOK.md` §7 or an approved environment where
isolation is proven first. No production data is sent to real providers or left accessible after
the exercise.

1. Obtain/approve a recent verified backup point (DB export + `public_html` archive + manifest) and
   record timestamp, size range (not sensitive details), checksum verification result, build ID and
   schema version. Use the authoritative procedure in `docs/BACKUP-ROLLBACK-RUNBOOK.md` (do not
   invent an alternate restore path).
2. Provision the isolated stack/environment (disposable MariaDB/WordPress or approved staging) with
   its own credentials/database and outbound disabled; complete and record the isolation gate
   above.
3. Verify checksums and import the DB/files only into the proven isolated target; record start/end
   UTC and restoration duration.
4. Start app/plugin at matching build/schema; run startup/migration check (must not mutate schema
   unexpectedly if already matching).
5. Execute representative critical workflow read/write checks with synthetic identities:
   admin login/Overview read, student/teacher portal read, booking slot-conflict read/creation,
   canonical enrolment/lesson/attendance read, notification queue test to admin-only synthetic
   contact/outbound double, recording playback access with synthetic asset, provider doubles only.
6. Verify DB integrity/invariants (referential checks, schema version, key table row counts) and
   record any failures.
7. Measure total RTO from decision to verified service; compare with target; record gap and
   remediation.
8. Destroy/isolate sensitive copies and record sanitisation/outbound-disabled confirmation; no real
   data leaves the approved environment and no live provider call occurred.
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
