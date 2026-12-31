# 49 — Backup/DR Operational Verification Evidence (2026-12-31)

**Date:** 2026-12-31
**Status:** Read-only operational evidence collected via the protected production diagnostic; no host/config/backup mutation from the diagnostic run (apart from normal scheduled cron execution and the disclosed authorised rclone OAuth token-refresh metadata maintenance), no application deployment, no additional spend. **O-6 / ORP-DEP-003 remain OPEN/unwaived**; recovery readiness remains **UNVERIFIED**; automated retention pruning remains **report-only default (`DZN_BACKUP_PRUNE_ENABLED=0`)**; feature freeze, recording containment, notification cutover OFF and O-1 technical safety hold remain in force.
**Related records:** [`47`](47-REVISED-GOOGLE-DRIVE-BACKUP-AND-DR-STRATEGY-20261231.md), [`48`](48-CONSOLIDATED-BACKUP-DR-IMPLEMENTATION-PLAN-20261231.md), [`22`](22-TEMPORARY-DEEPSEEK-REVIEWER-AUTHORISATION.md).

## 1. Evidence provenance

- Implementation baseline: PR #1448 merged as `cc689f50b7b425af284fe18fbb5fbdee17bb2aaa` (exact reviewed head `d9fb2407e8a4c5cba5c01def15d26c061e6493d2`; temporary independent-session `deepseek-reviewer` on `deepseek/deepseek-flash#max`, child `ses_d34c7d845ffexpx7fg4n3xs2TS`, **APPROVED** — temporary substitution, not GPT-6.2 approval; exact-head CI `52931624114` SUCCESS 27/27, RCA guard/CodeQL SUCCESS).
- Protected read-only diagnostic dispatch from exact `main` `cc689f50b7b425af284fe18fbb5fbdee17bb2aaa`:
  - First run `52934112484` (artifact not produced): **FAILED** before host contact — both SSH pre-connect attempts to `cp119.hosting-cloud.net:22` timed out (`WARN read-only diagnostic SSH pre-connect failure (attempt 1/2); retrying once`; `ssh: connect to host ... port 22: Connection timed out`; `FAIL read-only production diagnostic SSH failed after 2 attempt(s) (exit 255)`). This was a transport availability failure, not a diagnostic-script error; no host command ran.
  - Re-dispatched run `52934330861` (same exact `main` SHA): **SUCCESS** in 46 seconds; artifact `18316329526` (`production-release-diagnostic-cc689f50b7b425af284fe18fbb5fbdee17bb2aaa`, created 2026-12-31T08:50:12Z, expires 2027-03-31T08:49:25Z; 12,969 bytes compressed).
- Production application baseline unchanged: `main-b509dbf155e5`, schema `66` valid, maintenance `inactive`, WordPress `7.2`, CLI PHP `8.1.34`, web handler process `lsphp`. No production application deployment of the backup/DR PRs was performed.
- The diagnostic reports sanitized metadata/hashes/counts only; no secret, token, raw cron line, path, option value or backup content is included in this record. The remote metadata queries were the Administrator-approved token-safe read-only `rclone about/lsf/size/version` queries with normal OAuth token-refresh metadata maintenance authorised (the config file grew from 879 to 880 bytes, consistent with that disclosed token metadata maintenance); no remote destination, OAuth scope/permission or backup configuration change was requested.

## 2. Installed canonical host tooling

All four installed tools are present, mode `700`, and their installed bytes match the exact reviewed `main` scripts at `cc689f50`:

| Installed tool | Present / mode | Bytes | Installed SHA-256 | Matches `cc689f50` source |
|---|---|---|---|---|
| `~/bin/dzn-backup-point.sh` | true / 700 | 40,143 | `3eb949fd24a7bc957afbd0d2aa835fb8f7afd28e8355ab77653524fe90c7c3b6` | **yes** |
| `~/bin/dzn-restore-point.sh` | true / 700 | 68,726 | `5a92787722175b3354afea8c8f5c08e7553710bfa6f24857d0bdf314615b5e49` | **yes** |
| `~/bin/dzn-backup-health.sh` | true / 700 | 17,715 | `5ac54669d04e214b3dd5587c9584f2576f4249455593e9c3c88f83c1ee7b6cbc` | **yes** |
| `~/bin/dzn-upload-cutover-backup.sh` | true / 700 | 10,580 | `aa703c7a9790fec776922f5d69da2f01f4b7e7a13a9f6f530f24a3702e3c8c15` | **yes** |

## 3. Cron configuration

Sanitized cron probe: crontab command available and list succeeded; raw lines not emitted.

| Line / control | Count | Expected schedule confirmed |
|---|---|---|
| `dzn-backup-point.sh` full backup (daily 03:07 **host-cron time**) | 1 | **true** |
| `dzn-backup-point.sh --database-only` (hourly minute 23 **host-cron time**) | 1 | **true** |
| `dzn-backup-health.sh` (hourly minute 47 **host-cron time**) | 1 | **true** |
| legacy `prune-production-backups.sh` | **0** | not scheduled (standalone legacy prune remains disabled) |
| `backup-point.sh` cron lines total | 2 (full + database) | — |
| `DZN_BACKUP_REMOTE` env line | 1 | canonical target configured: **true** |

The diagnostic verifies the literal crontab lines (`7 3 * * *`, `23 * * * *`, `47 * * * *`); the **host cron timezone** determines the actual UTC execution times and must not be assumed UTC. Existing daily full points `20261229T160706Z` and `20261230T160706Z` and latest manifest `created 2026-12-30T16:07:36Z` show the 03:07 host-cron line fires around **16:07 UTC** (not 03:07 UTC). The hourly database and health runs were observed at UTC minutes 23 and 47 respectively (`20261231T082303Z` database point; health log `2026-12-31T08:47:02Z`).

## 4. Remote encrypted Google Drive state (read-only metadata)

- rclone `v1.76.0` available on PATH and in `$HOME/bin`; config present mode `600`; parsed summary confirms `gdrive` (type `drive`, custom client configured, token present) and `rclone-crypt` (type `crypt`, standard filename encryption, directory-name encryption true, references `gdrive`). Config metadata is 880 bytes versus 879 bytes at the earlier audit snapshot; exact diff not inspected, consistent with normal OAuth token-refresh metadata maintenance authorised under the approved token-safe metadata queries. Remote type, encryption and target-canonical booleans are unchanged.
- Drive quota: **ok** — total 2,199,023,255,552 bytes; used 4,263,076,722; free 2,192,487,337,789; trashed 3,989,554,412; other 2,272,841,041. Available capacity is far above the 5 GiB minimum threshold; the new points consume a negligible fraction of the paid subscription.
- **Full canonical points:** list status `ok`; **2 complete points**: `20261229T160706Z` and `20261230T160706Z` (latest `20261230T160706Z`). Latest listing parse `ok`; all five required files present: `manifest.json` 661 bytes, `database.sql.gz` 6,589,226 bytes, `public_html.tar.gz` 103,283,602 bytes, `database.sql.gz.sha256` 82 bytes, `public_html.tar.gz.sha256` 85 bytes (109,873,656 bytes total). Manifest parse `ok`, directory match true, created `2026-12-30T16:07:36Z`, build `main-b509dbf155e5`, schema `66`, environment `production`, `retention_keep` 2, database SHA-256 `4cf2391787516b03f5eb6025dbdc088fc86b64a24ab07a22ccd241439249fb64`, files SHA-256 `8c0ab41c12c599e7c6594e553fcb23afc99f488730d4a13fd0ca79d72ab6059b`. Remote size probe `ok`: 13 objects, 222,673,314 bytes.
- **Database-only canonical points:** list status `ok`; **1 complete point**: `20261231T082303Z`; latest required-file status `ok` / `latest_files_ok: true`. This is the first scheduled hourly database-only point after the minute-23 cron was installed and it uploaded successfully with the required format-2 files. No database point size/hash was exposed by this diagnostic extension.
- **Cutover off-site points:** list status `unavailable`, point count 0, latest null, latest-files `not_queried`. The `unavailable` status is honest; `point_count: 0` is the diagnostic default when the remote listing fails, so it is **not proof** that the prefix is empty. No complete remote cutover point was observed, and none is expected yet because no canonical deployment has run since the uploader/report-only cutover retention was installed. The next canonical production deployment will exercise this path and must be verified; the existing local cutover directory remains present (see §5).
- Remote pruning was **not** executed or enabled; the two existing full points and one new database point are preserved.

## 5. Local host state and logs

- Local backup points: root present mode `700`, points directory present; **2 local full points** (`20261231T060033Z`, `20261231T082740Z`), 219,922,432 bytes. Latest local manifest `20261231T082740Z` parse `ok`: created `2026-12-31T08:28:10Z`, build `main-b509dbf155e5`, schema `66`, environment `production`, database 6,636,116 bytes SHA-256 `be3b3505757b7932b425af15efadbc6710df30ed0f3da415abe7cecb43d3b142`, files 103,283,619 bytes SHA-256 `5fd82af924ab2c19a4bae5045592c2cb82303d59914e35c80758140dfe5b756f`; all five required local files present. These are the pre-remote fallback point and the install workflow's local-only rollback point created with `DZN_BACKUP_REMOTE=` (`OFFSITE=skipped`); by design the next successful full backup with the configured remote will remove the local point and prune local full points to zero. No local point was manually deleted.
- `backup-point.log`: present; `OFFSITE=ok` count 44, `OFFSITE=skipped` count 8, `OFFSITE=failed` count 0, rollback-point-ok markers 0 in this log summary; last entry timestamp `2026-12-31T08:28:10Z`, last offsite status `skipped` (install local-only point).
- `cron.log`: present; `ROLLBACK_POINT=ok` count 39, `OFFSITE=ok` count 78, `OFFSITE=skipped` count 0, `OFFSITE=failed` count 0, `WARN` count 0, `FAIL` count 6. All 6 historical FAIL markers classify to `wp_cli_or_tools_missing` only (root/build identity 0, database export 0, file archive integrity 0, offsite copy failure 0, lock/workspace 0, backup root/config 0, other 0); no new failure appeared during the install and first scheduled database backup.
- Local pre-deployment cutover backups: directory present, 10 entries, 1 complete preflight (latest `20261230T145901Z-1137900-b509dbf155e5f453d1047f2304d5aac861423dd0`), 55,418,880 bytes; legacy prune script present (4,967 bytes) and prune log present (39,068 bytes) but no prune cron line and no pruning enabled.
- UpdraftPlus local backup directories all absent (0 entries/bytes); plugin still not installed/active, consistent with the approved stop condition for the free-only secondary path.
- Host storage: total 2,998,848,266,240 bytes; used 2,358,835,056,640; available 487,697,227,776 (~454 GiB). WordPress tree 372,674,560 bytes; backups directory 404,844,544 bytes. Headroom is sufficient.

## 6. Health monitor execution and current transitional alerts

The newly installed hourly minute-47 health cron ran at **2026-12-31T08:47:02Z** and wrote a sanitized `health.log` (1,157 bytes; parse status `ok`). The log is honest and currently reports overall `status: alert` with three alerts:

1. `full_backup_skipped` — the latest full backup log entry is the install workflow's deliberate local-only rollback point `20261231T082740Z` at 08:28:10Z with `OFFSITE=skipped` (taken with `DZN_BACKUP_REMOTE=`). The next daily full run at 03:07 host-cron time (observed cadence around 16:07 UTC; next expected approximately 2026-12-31T16:07Z) runs with the configured canonical remote; if its upload/verification succeeds and records `OFFSITE=ok`, this alert is expected to clear. The existing latest remote full point (`20261230T160706Z`, created 2026-12-30T16:07:36Z) is about 16.7 hours old at the 08:47Z health check, under the 26-hour full-point age threshold, and should be replaced by the next ~16:07Z run before that threshold is crossed if the cron runs on schedule.
2. `insufficient_recovery_points` — remote full complete count is 2 (meets minimum 2) but remote database complete count is 1 (minimum is 2) because only the first hourly database-only point (`20261231T082303Z`) has run. The next hourly database cron at minute 23 host-cron time (observed UTC minute 23) is expected to add a second complete remote database point and clear this count deficit if it succeeds. Zero incomplete uploads were detected for either kind.
3. `local_full_points_present` — two local full points remain from before remote verification (`20261231T060033Z`) and the install local-only rollback point (`20261231T082740Z`). They are intentional preserved fallbacks, not remote failures; the next verified off-site full upload is expected to remove the local point and prune local full points to zero as designed.

Other health fields: full remote incomplete count 0; database remote incomplete count 0; quota status `ok`; quota free bytes 2,192,487,337,789. The health monitor's alert behaviour is accurate and exercises the installed script path; health is **not** claimed fully green until the scheduled runs replace these transitional states. Automated remote pruning remains disabled/report-only and is not part of clearing these alerts.

## 7. Boundaries, disposition and remaining verification

- **No production mutation** was performed by the AI session beyond the already-completed approved protected host-tooling install (run `52931161289`: four reviewed scripts, three cron lines, local rollback point) and normal scheduled cron execution; the diagnostic run itself made no host/config/backup changes apart from the disclosed authorised rclone OAuth token-refresh metadata maintenance in `rclone.conf` (879 → 880 bytes). No backup was deleted manually; no remote pruning was enabled; no paid resource was provisioned; no production application deployment occurred; no secret value was read or emitted.
- **UpdraftPlus secondary path remains stopped** because the free edition lacks at-rest encryption/add-on; no plugin was installed or uploaded. Canonical encrypted backup/DR remains the primary governed path.
- **O-6 Mac rehearsal remains BLOCKED** on an owner-held rclone crypt credential/transfer path for one verified encrypted Google Drive point; no secrets were accessed and no production data was introduced into the isolated VM. The disposable VM/temp resources were destroyed (`limactl stop/delete dzn-o6`, `~/.lima/dzn-o6` removed; temporary UpdraftPlus research copy removed). O-6 and ORP-DEP-003 remain **OPEN/unwaived**; actual restoration, RTO/RPO measurement and formal acceptance criteria are still pending.
- **Next operational evidence required** (all via protected workflows/read-only diagnostics, no direct production shell):
  1. Re-run the read-only diagnostic after the next hourly database cron runs to confirm the second complete remote database-only point appears and `insufficient_recovery_points` clears (or record any failure honestly).
  2. After the next daily 03:07 host-cron full backup (expected around 2026-12-31T16:07Z on the observed cadence), re-run the diagnostic to confirm the new remote full point is complete/verified, `OFFSITE=ok`, local full points are pruned to zero by the backup script, and `full_backup_skipped` / `local_full_points_present` clear if the run succeeds.
  3. On the next canonical production deployment, verify the encrypted pre-deployment cutover backup uploads to the remote `cutover/` prefix with manifest-last/verified complete files and report-only latest-2 retention; the current remote cutover listing is `unavailable` with no point observed (not proof of an empty prefix), no upload has run yet, and the local cutover backup is preserved.
  4. Keep `DZN_BACKUP_PRUNE_ENABLED=0`/report-only until complete remote full/database backups across the intended daily/hourly cadence and retention safety are demonstrated; then seek explicit acceptance before enabling automated pruning.
  5. Complete the mandatory GPT-6.2 consolidated cross-model review of temporary-substitution approvals (record `22` §6) when primary reviewer access returns.
- **No finding is closed** by this record; O-6/ORP-DEP-003 closure requires actual restoration evidence and formal acceptance, not merely backup upload/metadata verification.
