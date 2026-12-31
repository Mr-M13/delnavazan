# 48 — Sanitized Backup/DR Audit Results and Consolidated Implementation Plan

**Date:** 2026-12-31
**Status:** **PROPOSAL / AWAITING ADMINISTRATOR APPROVAL.** No backup configuration was modified, no backup file was deleted, no production data was transferred, no software was installed on production or the Mac, and no paid resource was provisioned. O-6 and ORP-DEP-003 remain **OPEN/unwaived**; recovery readiness remains **UNVERIFIED**.
**Authority inputs:** Administrator direction of 2026-12-31 on the existing paid Google Drive subscription, canonical encrypted rclone backups as primary governed recovery, conditional independent UpdraftPlus secondary path, no additional storage/cloud spend, database RPO target ≤1 hour subject to measured feasibility, initial RTO target ≤2 hours, and Mac-first US$0 isolated rehearsal. Record [`47`](47-REVISED-GOOGLE-DRIVE-BACKUP-AND-DR-STRATEGY-20261231.md) is the preceding audit/proposal; this record contains the actual sanitized production audit evidence and the single consolidated implementation plan requested after the read-only audit.
**Containment:** ORP feature freeze, recording containment and notification cutover OFF remain active; O-1 technical safety hold remains active; no finding is closed by this record.

## 1. Audit method and provenance

The backup/DR audit was completed **without manual production terminal commands** by extending the existing protected read-only diagnostic (PR #1440, merged as `1199887d471b891e6f41c6c2a5cca1a24894797b`; exact reviewed head `0bfd4e5cb63122849e859c90ed9939a5aacc2b19`; exact-head CI 27/27 checks green including disposable release diagnostic runtime; temporary independent-session review **APPROVED** exact head by `deepseek-reviewer` on `deepseek/deepseek-flash#max`, child `ses_d35695a0effe951FAH4DH0kjSS`, explicitly a temporary substitution and **not GPT-6.2 approval**; mandatory GPT-6.2 consolidated review remains pending in record `22` §6).

- **Protected read-only diagnostic run:** `52909779923` (workflow `Diagnose production release (read-only)`, dispatch from `main` at exact SHA `1199887d471b891e6f41c6c2a5cca1a24894797b`) — **SUCCESS**, artifact `18307820344` (`production-release-diagnostic-1199887d471b891e6f41c6c2a5cca1a24894797b`), created 2026-12-31T05:37:28Z.
- **Method:** existing protected SSH/WP-CLI read-only diagnostic plus the new sanitized `backup_recovery` payload section and `BACKUP_PROBE` host section. The host probe runs only reads/metadata commands and `rclone version --config /dev/null`; local `rclone.conf` is parsed line-by-line into booleans. No `rclone about/lsf/size/listremotes/config show` or other network/config-show command was run because rclone can expose tokens or persist a refreshed OAuth token into `rclone.conf`, which would violate the strictly read-only/no-configuration-change rule at this stage.
- **Production baseline preserved:** deployed payload build `main-b509dbf155e5`, schema `66` valid, maintenance `inactive`, WordPress `7.2`, CLI PHP `8.1.34`, web handler process name `lsphp`. No deployment of PR #1440 was needed (deployment/QA diagnostic + docs only); production code remains `main-b509dbf155e5`.
- **No production mutation:** no production backup/config/data was changed; no remote or provider mutation; no secret values were emitted; no operator-only production action was taken by the AI session.

## 2. Actual sanitized production audit results

### 2.1 UpdraftPlus

| Field | Sanitized result |
|---|---|
| Plugin installed / active | **false / false**; no UpdraftPlus plugin component detected (free, premium or add-on; component count 0) |
| Main settings / add-ons / licence options | absent; licence key/email/password presence false; status/expiry null |
| Schedule / retention / incremental | null (not configured) |
| Coverage | all coverage booleans null; additional-directory count 0; exclude-rule count 0; database exclusion setting false |
| Remote / encryption | no service labels; Google Drive selected false; folder set false; auth material false; encryption configured false; remote inventory not queried; account identity withheld |
| History | `updraft_backup_history` option key is present but contains **0 valid backup sets** and 0 malformed entries; latest backup null; no stored DB/files sizes or Google Drive backups in history |
| Local temporary backup directories | `wp-content/updraft`, `uploads/updraft`, `uploads/updraftplus` all absent (0 entries/bytes) |
| Backup/restore readiness | **No UpdraftPlus backup or restore path currently exists on production**; installation, licence, coverage, encryption, schedule, Drive integration and restore capability are **not verified because the plugin is not installed** |

**Disposition:** UpdraftPlus is not installed and has no configuration, backups or licence data to retain or retire. It currently contributes no recovery capability. Implementing it as the approved independent WordPress-native secondary path requires a fresh, explicitly approved installation/configuration using the free plugin only if Google Drive remote backup and backup encryption are available without purchase; if a paid add-on/licence is required, **stop and return for approval rather than purchasing anything**. No plugin is installed by this proposal.

### 2.2 Canonical host tooling

| Tool | Installed on production (sanitized) | Current reviewed `origin/main` | Finding |
|---|---|---|---|
| `~/bin/dzn-backup-point.sh` | present, mode `700`, 18,145 bytes, SHA-256 `32b0864edee62a09088e5f52cbf8c087d3ad4edc51779131fbf12eadc24ad930` | 26,291 bytes, SHA-256 `c43461ca7da7891657d162721debe2e9d842d2f533ac994301d4a73d1f95ac2c` | **Mismatch** |
| `~/bin/dzn-restore-point.sh` | present, mode `700`, 29,179 bytes, SHA-256 `7a072e0f435ff7ca11e659e1e655d0ae6cb799d3bd6f90a36d16093c33ec6218` | 61,549 bytes, SHA-256 `6c7e03099735b891d47fbf35b36aa2211f09768a5415036c4e4fe89b19a5ad88` | **Mismatch** |

The installed bytes match commit `e22f593f11992d95a0e57ab86af1ea7d01dd2a54` (2026-12-27, `fix(backup): harden isolated config override guards and tests`), which is **8 commits behind current reviewed `origin/main`** for these files, including the 2026-12-28 restore-safety hardening changes (maintenance barrier, isolated config parity, direct fallback transport, archive/config/header checks). Therefore the host's installed restore tool must **not** be treated as containing the latest reviewed restore-safety controls. Refreshing `~/bin` and the host tooling workflow is a Phase 1 prerequisite, performed only after approval through the protected install workflow/deployment path; immediate cleanup is to reinstall from exact reviewed `main` and verify installed SHA-256 bytes equal the reviewed files.

### 2.3 Rclone / encrypted Google Drive configuration (local metadata only)

- rclone binary available on PATH and in `$HOME/bin`; version `v1.76.0`.
- `~/.config/rclone/rclone.conf` present, mode `600`, 879 bytes, local parse status `parsed`.
- `gdrive` remote present, type `drive`, custom `client_id` configured (dedicated OAuth client present), token material present (value not read or emitted).
- `rclone-crypt` remote present, type `crypt`, `filename_encryption = standard`, `directory_name_encryption = true`, underlying remote references `gdrive:`.
- **Remote Google Drive quota, remote point count/size/list, sidecar presence and remote hash verification were deliberately not queried** (`not_queried_to_preserve_read_only`). They remain **not verified** until an approved measurement path is used. If Administrator approves protected post-approval rclone read-only queries, note that rclone may persist refreshed OAuth token metadata into the existing `rclone.conf` (normal token maintenance, not a backup-config/target change); otherwise owner-supplied Google Drive UI quota/folder-size evidence (no terminal) is required.

### 2.4 Host cron, logs and backup directories

- Crontab available and readable; **3 non-comment lines** (raw lines not emitted):
  - expected daily `dzn-backup-point.sh` cron marker: **1 line present**, exact 03:07 UTC-installed schedule line matches (`7 3 * * * ...`).
  - `DZN_BACKUP_REMOTE=rclone-crypt:delnavazan-rollback-points`: **1 canonical target env line present**.
  - expected `prune-production-backups.sh` cron marker: **0 lines detected** — the expected host cutover-prune cron was not confirmed by the sanitized probe. This must be investigated and corrected through approved host-tooling change before relying on automated cutover cleanup.
  - no `wp`/`wp-cron.php` cron worker lines were detected (`0/0`), consistent with existing WP-Cron architecture evidence.
- **Local rollback points:** root exists mode `700`; `points` directory exists; **0 local rollback points**, 4,096 bytes directory allocation; latest manifest status `no_local_point`. This is consistent with an active verified off-site push that removes the local point after upload.
- **`backup-point.log`:** present; `OFFSITE=ok` count **44**, `OFFSITE=skipped` count **6**, `OFFSITE=failed` count **0**; last entry timestamp **2026-12-30T16:07:36Z**, last offsite status **ok**. The latest logged point timestamp was about 13.5 hours before the 2026-12-31T05:37Z diagnostic; the next scheduled cron/actual host timezone and latest remote point cadence must be verified in the approved measurement phase. RPO currently depends on the installed nightly cron plus event-driven pre-deployment backups; actual remote point age is not yet verified.
- **`cron.log`:** present; `ROLLBACK_POINT=ok` count **39**; `OFFSITE=ok` count **78**; `OFFSITE=skipped` count **0**; `OFFSITE=failed` count **0**; `FAIL` marker count **6**; `WARN` count **0**. Raw log lines/failure text were not emitted. The 6 historical `FAIL` occurrences need sanitized follow-up classification before claiming a clean failure history; latest `backup-point.log` status is ok and offsite failed count is 0. No raw log content or secret is included here.
- **Pre-deployment cutover backup directory:** present, 10 top-level entries, **1 complete preflight**, latest complete preflight `20261230T145901Z-1137900-b509dbf155e5f453d1047f2304d5aac861423dd0` (the known backup created by canonical deploy `52775203710`), 55,418,880 bytes. No backups deleted. Incomplete/other entries remain; cutover prune cron is unconfirmed and must not be manually pruned by a session.
- **Softaculous directory:** present, 3 top-level entries, 125,321,216 bytes; runbook's expected newest-2 complete archives policy and the extra entry have not been independently verified; no files inspected/deleted.
- **Host storage:** total disk 2,998,848,266,240 bytes (~2.73 TiB), used 2,357,463,121,920 bytes (~2.15 TiB), available 489,069,162,496 bytes (~455 GiB / 489 GB); WordPress tree 372,658,176 bytes (~355 MiB); backups directory 184,905,728 bytes (~176 MiB). Host headroom is sufficient for measurement and staging a local point; compressed DB/full point sizes and backup duration/resource use still require measurement.

### 2.5 What remains explicitly unverified

- Actual compressed database size, full canonical point size, backup duration, server CPU/I/O impact and available Google Drive quota/capacity.
- Actual remote Google Drive point inventory, latest remote point timestamp/build/schema/checksums, sidecar completeness and remote content integrity.
- Owner account identity, 2FA state, folder sharing state and UpdraftPlus remote inventory (no plugin exists).
- Latest nightly cron execution timestamp/timezone; cause of 6 historical `FAIL` markers; missing cutover prune cron line.
- Actual isolated restore from an encrypted Google Drive point (canonical and UpdraftPlus), real RTO/RPO; O-6/ORP-DEP-003 remain **OPEN**.

## 3. Consolidated implementation plan (approval required before any action)

### Phase 0 — Approval and no-change gate (current state)

No production config change, backup deletion, data transfer, software installation on production/Mac, or paid resource provisioning until the Administrator records approval of this plan and its specific decisions (§4). Maintain freeze, recording containment, notification cutover OFF, O-1 hold, and O-6/ORP-DEP-003 open.

### Phase 1 — Host tooling, measurement, canonical backup hardening, and secondary UpdraftPlus (after approval)

All production code/config changes go through reviewed PRs, required CI, protected workflows and operator-only actions where applicable; no direct production shell edits by a session.

1. **Refresh production host tooling and close cron/prune gaps (protected workflow):**
   - Refresh `~/bin/dzn-backup-point.sh` and `~/bin/dzn-restore-point.sh` from exact reviewed `main` via the protected host-tooling install path; verify installed bytes/modes/SHA-256 match the reviewed files and current restore-safety controls.
   - Confirm/remediate the missing `prune-production-backups.sh` host cron marker through the reviewed host-tooling workflow (no silent cron replacement; append-only/exact-line verification and report-mode prune evidence first). Preserve all existing backups; do not delete manually.
   - Re-run protected read-only diagnostic after refresh to verify hashes/cron and classify the 6 historical `FAIL` log markers without printing raw secrets.
2. **Measure before enabling new schedules/retention (protected/read-only or approved measurement):**
   - Collect compressed DB size, full point size, backup wall-clock duration, CPU/I/O impact, and current Google Drive quota/usage/folder inventory using an approved token-safe method. If token-safe rclone querying is approved, only read-only metadata commands are permitted and any automatic OAuth token refresh metadata update in `rclone.conf` is disclosed; otherwise owner supplies Google Drive UI quota/capacity evidence.
   - Use measured sizes/capacity to finalize hourly DB retention (24) + daily/weekly/monthly full retention counts within existing paid Google Drive capacity. Stop and report before enabling if quota is insufficient; do not purchase storage.
3. **Canonical backup tooling hardening (reviewed PR + protected deployment/host tooling update):**
   - Keep `backup-point.sh` as the single scheduled full-site producer; add an approved **database-only point mode** (consistent transaction-safe DB export via existing WP-CLI/direct MariaDB fallback, gzip, SHA-256, build/schema-bound manifest, no file archive) for hourly DB points. Full-site daily points remain the governed full recovery points.
   - Schedule: hourly DB-only points retaining latest **24**; daily full-site point (existing 03:07 UTC cron or measured non-overlapping window) with tiered retention: **daily full 7 days**, **weekly full 4 weeks**, **monthly full 3 months** (reuse eligible daily full points for weekly/monthly buckets; cap retention by union, never duplicate full jobs); guarantee minimum **2 verified full points** and never prune the newest known-good/only verified point. Full schedule times chosen to avoid overlap by measured durations; hourly DB points use distinct namespace and non-overlapping window.
   - Add job serialization/overlap protection (lock preventing overlapping backup producers and unsafe pruning) and incomplete-upload safety (upload payload/sidecars first, verify remote size/hash/readback, write/verify manifest last; retention only considers complete verified manifests; stale incomplete dirs excluded from “known-good” and only cleaned by approved safe policy).
   - Strengthen remote integrity verification: require all five point files (`manifest.json`, `database.sql.gz`, `public_html.tar.gz`, and both `.sha256` sidecars), verify remote sizes and decrypted/remote content hashes against manifest/sidecars before reporting `OFFSITE=ok`; fail closed without pruning on mismatch. Never prune last known-good points; preserve existing local pre-deploy newest-1 policy.
   - Encrypt all off-site copies via existing `rclone-crypt` remote; keep crypt password/salt in owner password manager with an offline recovery copy; document key-loss consequences and rotation; never stage tokens or backup secrets in logs/temp on shared hosts.
   - Add encrypted **pre-deployment cutover off-site copy** of each complete pre-deployment DB/application backup to `canonical-cutover/` using the same encrypted remote, retaining latest **2** complete cutover copies off-site, while keeping existing local newest-1 cutover mechanism unchanged. Do this via reviewed deploy/host-tooling change; no duplicate scheduled jobs.
   - Document external-provider reconciliation after restoring any point: list Stripe payments/subscriptions/refunds/disputes, Google Calendar/Meet, Meta/WhatsApp, SMS.ir, email and other provider state after the restore point; reconcile from provider-authoritative reports and do not replay charges/messages; account for payments/notifications that occurred after the restored point.
4. **UpdraftPlus independent WordPress-native secondary path (operator action after approval, free plugin only):**
   - Install/configure UpdraftPlus only if approved and only if its free edition supports encrypted Google Drive backups with required coverage; if a paid add-on/licence is required, stop and return for decision—do not purchase.
   - Configure **weekly** encrypted full set (DB + required WordPress files/custom plugin/theme/uploads) to a dedicated/restricted existing Google Drive area; retain latest **2** complete encrypted sets; disable/clean local temporary backup retention per its own retention setting; schedule non-overlapping with canonical jobs; verify coverage of all WordPress DB tables/custom plugin/theme/uploads and check exclusions; verify at-rest encryption before any production data is uploaded.
   - Perform a separate isolated restore test from an actual encrypted UpdraftPlus backup; if installation/encryption/Google Drive/coverage cannot be verified, do not rely on it as a recovery path and report back before any alternative.
5. **Approved Google Drive structure/access:** existing paid subscription only; owner-restricted/2FA, no link sharing; layout `Delnavazan Backups/canonical-rollback/` (encrypted canonical points), `canonical-cutover/` (encrypted pre-deploy copies), `updraftplus/` (only when created/encrypted). Never place backups under `public_html` or sync production backups into consumer desktop sync folders. No new storage purchase.
6. **Re-verify read-only diagnostic and operational records:** run protected diagnostic, record sanitized results, update runbook/records; O-6 still pending actual isolated restore.

### Phase 2 — Mac-first isolated O-6 rehearsal (US$0 incremental paid infrastructure)

After Phase 1 tooling exists and approval covers Mac handling of production backup data/secrets:

1. Confirm measured compressed point size fits the existing Mac's ~83 GiB free disk with host/VM headroom; confirm production-parity architecture (Mac Apple M2 arm64, macOS 27.2.1, 8 CPU, 8 GiB RAM, FileVault On, virtualization supported; Homebrew/rclone/PHP 8.3.35 already present; Docker/Colima/Lima/QEMU/UTM/podman/MariaDB/WP-CLI absent—nothing installed yet). If insufficient, stop and report before proposing any paid infrastructure.
2. Install only free local virtualization tooling and create a disposable arm64 Linux VM (2 vCPU/4 GiB RAM/≤40 GiB disk; production-parity PHP 8.1.34, MariaDB 11.4, WP-CLI, gzip/tar/curl/sha256/MySQL clients) on existing Mac. FileVault On; no shared/synced folders containing production data; no iCloud/Google Drive sync mounts for live restore data; bound storage use.
3. Before introducing any production backup data, configure default-deny VM/host egress network isolation to production DB and all external providers (allow only local/operator access) and record isolation evidence. Stage an **actual encrypted Google Drive canonical backup point** (retrieved via approved owner-controlled read-only path; not only a local production copy) into the isolated VM, verify encrypted files/sidecars, decrypt only inside isolated environment using owner-held crypt credentials (never log secrets), and preserve SHA-256 verification.
4. Configure isolated DB and alt-root with a regular absolute config override containing fresh isolated DB credentials, fresh salts and loopback URL; no production `wp-config.php` as live config and no production DB/provider credentials active. Run reviewed `restore-point.sh --dry-run` then actual restore with exact pinned point, `--allow-alt-root`, config override, maintenance barrier; capture `VERIFY=ok`/`RESTORE=ok`, timestamps, logs and sanitized evidence.
5. Verify Delnavazan functionality: DB integrity/table counts/schema `66`/migration markers `103` consistent, plugin/theme/core/uploads presence and build/schema match, admin Overview/Enrolments/Students/Teachers/Finance/Notifications/Configuration Centre read views, student/teacher portal read views, enrolment/term/assignment/lesson invariants, Finance obligation/settlement/payment/refund/snapshot counts and preserved known open exceptions (15 at audit baseline; verify against restored point), notification cutover OFF, recording containment active, provider settings fail closed under fresh salts, default-deny egress logs confirm zero live provider calls, no duplicate canonical records created beyond expected restore.
6. Separately test UpdraftPlus restoration from an actual encrypted UpdraftPlus backup/downloaded files in the isolated environment if UpdraftPlus was implemented and its restore is supported; verify equivalent data/functionality checks and record result. If not installed/supported at rehearsal time, record as not applicable/pending rather than claiming success.
7. Measure actual **RTO** from incident/decision/restore start through verified loopback smoke (target ≤2 hours) and **RPO** from point creation/age to simulated incident (target ≤1 hour once hourly DB points active); record environment, operator, exact point hash, tooling revision, durations and gaps. Do not claim target met until measured.
8. Destroy VM, disks, snapshots, staged/decrypted copies, temporary keys/configs and any exported evidence containing production data; verify no copies remain in synced folders; record sanitized destruction confirmation and destruction evidence. Only after actual restoration evidence satisfies O-6/ORP-DEP-003 acceptance criteria should formal verification/closure be requested; until then both remain OPEN/unwaived.

### Phase 3 — Operational verification and rollout gate

- After Phase 1 implementation, monitor at least one scheduled hourly DB point, one daily full point, one cutover off-site copy (on next deploy), and one weekly UpdraftPlus set (if approved) through protected read-only diagnostics and remote integrity verification; verify retention/pruning keeps expected tiers and never removes last known-good points.
- Record RTO/RPO evidence and remaining risks; update runbook/ORP records; O-6/ORP-DEP-003 closure only on actual evidence and explicit verification. No production schedule/retention expansion until measured capacity and approval.

## 4. Decisions requested from Administrator before any action

Please approve or amend each item and record the decision:

1. **Consolidated plan approval** for Phases 1–3; no change/deletion/transfer/install/provision until this approval is recorded.
2. **Host tooling refresh + prune cron remediation:** approve protected reinstall of current reviewed `dzn-backup-point.sh`/`dzn-restore-point.sh` (installed hashes are stale from 2026-12-27), confirming the missing `prune-production-backups.sh` cron and fixing it append-only through reviewed host tooling after report; no manual production shell edits.
3. **Canonical backup schedule/retention design:** approve hourly DB-only latest 24, daily full 7 days, weekly full 4 weeks, monthly full 3 months (reusing eligible daily points; floor 2 verified full points; no duplicate full jobs), integrity/readback verification of all five files and sidecars, job locking, safe pruning, and encrypted pre-deployment off-site copy retaining latest 2 (while existing local cutover newest-1 remains). Confirm measured-size/capacity gate before enabling; no storage purchase.
4. **Google Drive capacity/remote inventory measurement method:** choose (a) protected read-only rclone metadata queries after approval, accepting that automatic OAuth token refresh may update token metadata in existing `rclone.conf` without changing targets/backup config, or (b) owner supplies Google Drive UI quota/folder-size evidence with no terminal use. Both avoid new storage and token exposure.
5. **UpdraftPlus path:** approve installing/configuring the free UpdraftPlus plugin as the independent WordPress-native secondary path **only if** free edition supports encrypted Google Drive backup/restore and required coverage; no purchase—if paid add-on/licence is required, return for approval. Weekly latest-2 sets, no duplicate daily full jobs; restore test mandatory.
6. **RPO/RTO and storage retention targets:** approve database RPO target ≤1 hour subject to measured feasibility, RTO target ≤2 hours to be measured, and retention counts above; note Google Drive quota unknown until measurement.
7. **Mac O-6 rehearsal:** approve using existing Mac (Apple M2, 8 CPU, 8 GiB RAM, ~83 GiB free, FileVault On) + free local virtualization/VM tooling, isolated VM with default-deny egress, handling one actual encrypted Google Drive production backup point with fresh isolated credentials/salts, sanitized evidence and complete destruction; **maximum spend US$0**, no paid cloud infrastructure provisioned. Real production data/secret handling acceptance explicitly recorded by this approval.
8. **External provider reconciliation:** approve documenting/executing post-restore reconciliation of Stripe, Google Calendar/Meet, Meta/WhatsApp, SMS.ir, email and other post-point provider transactions without replaying charges/messages.

## 5. Status

- Sanitized production audit evidence collected via protected read-only diagnostic `52909779923` (artifact `18307820344`) without manual terminal commands or production mutation.
- Plan and requested decisions are **PENDING**; no implementation action taken.
- O-6 / ORP-DEP-003 remain **OPEN/unwaived**; recovery readiness **UNVERIFIED**; no finding closed; feature freeze, recording containment, notification cutover OFF and O-1 hold unchanged.
