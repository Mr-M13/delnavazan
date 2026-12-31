# Production backup and rollback runbook

**Status: installable through one audited dispatch. `install-production-host-tooling.yml` installs
the host tooling and takes the first rollback point; the rclone remote and every restore remain owner
actions. Nothing here deploys, migrates or changes site data by itself.**

Owner decision recorded for 2026-11-16 (no staging environment exists):

- A nightly rollback point plus one before every `wp-admin` update is enough protection for the
  production site.
- **Local fallback keeps two points.** `DZN_BACKUP_KEEP=2` remains the local fallback limit in
  `deployment/qa/backup-point.sh`; remote off-site retention uses the tiered policy below
  (report-only by default until complete remote backups and retention safety are demonstrated).
- Off-site copies are optional, encrypted, and pushed with rclone only when
  `DZN_BACKUP_REMOTE` is set.
- Full database restore is one operator command with an exact confirmation token; CI never
  restores a database. The release workflow has a narrowly guarded **application-only** automatic
  rollback for a post-deploy smoke failure: it runs only when the deployment committed, the smoke
  failure was confirmed, and the database schema/completed-migrations snapshot proves the database
  is completely unchanged. It restores only the previous plugin/theme files, never a database and
  never a migration; schema-changing or unknown compatibility leaves maintenance enabled for the
  operator procedure below. See §2.1.

Agents prepare and review this tooling. The guarded install is a release-coordinator dispatch, never
an agent-side production write, and no agent restores a point or runs the drill against production
(`AGENTS.md` §2, §3). Offline source contracts prove the guards in the PR gate:
`deployment/qa/backup-rollback-contract.sh` for the tools,
`deployment/qa/install-host-tooling-contract.sh` for the install workflow,
`deployment/qa/backup-health-contract.sh` for the read-only health monitor,
`deployment/qa/upload-cutover-backup-contract.sh` for the encrypted cutover off-site uploader and
`deployment/qa/restore-database-point-contract.sh` for verified database-only restore.

## 1. What the tooling is

| File | Runs where | Purpose |
| --- | --- | --- |
| `deployment/qa/backup-point.sh` | production host (cron or SSH) | take one verified full or database-only point, verify its upload to the encrypted remote, apply report-only tier retention by default and remove the verified local point |
| `deployment/qa/restore-point.sh` | production host (operator) | restore the newest or a named point, fail closed |
| `deployment/qa/backup-health.sh` | production host (cron) | read-only backup health JSON report and alert exit status |
| `deployment/qa/upload-cutover-backup.sh` | production deploy pre-mutation (installed in `~/bin`) | verify and upload encrypted pre-deployment cutover backup to the existing remote `cutover/` area; report-only latest-2 retention |
| `.github/workflows/install-production-host-tooling.yml` | GitHub Actions (`production`) | install all four host scripts, append the daily full, hourly database-only and hourly health cron lines, take the first point |
| `deployment/qa/backup-rollback-contract.sh` | CI and any workstation | source contract: no network, no real WP-CLI |
| `deployment/qa/install-host-tooling-contract.sh` | CI and any workstation | source contract for the install workflow: no network |
| `deployment/qa/restore-database-point-contract.sh` | CI and any workstation | source contract for format 2 database-only restore behavior: no network |
| `deployment/qa/backup-health-contract.sh` | CI and any workstation | source contract for the read-only health monitor: no network |
| `deployment/qa/upload-cutover-backup-contract.sh` | CI and any workstation | source contract for the encrypted cutover off-site uploader: no network |
| `docs/BACKUP-ROLLBACK-RUNBOOK.md` | — | this document |

A point is a directory under `$DZN_BACKUP_ROOT/points/<UTC-of-take>/`:

```
database.sql.gz          full WordPress database export, --add-drop-table
database.sql.gz.sha256   "<sha256>  database.sql.gz"
public_html.tar.gz       the whole WordPress tree, minus wp-content/cache
public_html.tar.gz.sha256
manifest.json            point, created_utc, build_id (main-<12 SHA>),
                         schema_version (dzn_platform_schema_version), sizes and SHA-256s
```

`$DZN_BACKUP_ROOT` defaults to `$HOME/backups/delnavazan-rollback-points` and is created `0700`;
every file is `0600`. **The archives contain `wp-config.php`, so they contain the live database
credentials and salts.** Never place the backup root under `public_html`, never unpack a point
into a web-served directory, and only push to an encrypted rclone remote.

`wp-content/cache` is excluded on purpose: it is regenerated, and it is the one directory that
changes constantly. Uploads and everything else are inside the archive.

## 2. Operating rules

1. **Take a point before every `wp-admin` core, plugin or theme update**, on the host, and keep
   the output. `wp-admin` updates are not deployed by the release workflow, so they have no other
   rollback path.
2. **Take a point after every production deploy** that changed the site, before touching any data
   in `wp-admin`. The deploy workflow already keeps a cutover backup and uploads a verified
   encrypted copy to the existing remote `cutover/` area before production mutation; the local
   copy is pruned by `deployment/qa/prune-production-backups.sh` and is not the one-step points
   below.
3. **Never restore without reading the point first.** Run `--dry-run`; it verifies the manifest,
   both checksums, gzip/tar integrity and the schema pairing, and changes nothing.
4. **Read the recorded build identity and schema pairing.** A point belongs to the code that
   produced it. The tool checks the point's schema against the deployed code's schema constant (not
   build freshness). Database-only restore requires an exact schema match and `--force` cannot
   override a schema mismatch: redeploy matching code first, or use the matching full rollback point
   (or a separate guarded operator recovery). Full restore may accept a schema mismatch only through
   the documented `--force` recovery exception because it replaces both code and database; it prints
   the `main-<12 SHA>` to redeploy.
5. **Production is closed while a restore runs.** The tool enables maintenance mode itself,
   preserves an existing maintenance window, and only deactivates it after the restore verifies.
   If any step fails it leaves or re-enables maintenance mode; do not disable it by hand.
6. **One restore at a time, and no deploy at the same time.** Both share the same site.
7. A point is only worth what its last verification proved: run the monthly verification in §7.

### 2.1 Guarded automatic application rollback and deployment lock

Every production deploy, guarded automatic rollback and operator restore share a host mutation lock
at the sibling of the canonical production root
(`$(dirname "$DZN_ROOT")/.dzn-production-mutation.lock`, i.e.
`$HOME/domains/delnavazan.com/.dzn-production-mutation.lock`), held across the entire backup/mutation
and maintenance window so one path cannot import, swap code or clear another path's maintenance
state. Deploy and guarded automatic rollback additionally keep the deployment lock at
`$PRODUCTION_BACKUP_DIR/.deployment.lock` (atomic `mkdir`, mode 0700) after the backup root is
present; restore additionally keeps its private target-root restore lock. Each lock directory
contains an `owner` token file written by the acquiring process;
cleanup removes the lock only when that token still matches, so a run whose ownership changed warns
and preserves the current lock. If the lock exists, a deploy/rollback refuses to start; this is a
second layer behind the workflow's non-cancelling concurrency group. Locks can remain after an
abrupt host/runner termination **or deliberately**: restore preserves its private target-root
restore lock and the shared production mutation lock when a failed swap/config recovery is
uncertain until an operator verifies recovery. In addition, any failed restore after database import
has started writes a durable sibling restore recovery hold
(`$(dirname "$DZN_ROOT")/.dzn-restore-recovery-required`, i.e.
`$HOME/domains/delnavazan.com/.dzn-restore-recovery-required` for canonical production; non-canonical
drills use a target-specific fixed-length SHA-256 digest suffix of their canonical root path
(`.dzn-restore-recovery-required-<sha256>`) and publish the hold by atomic replacement from a private
same-directory file, never following an existing marker symlink, so a sibling drill can never create,
clear or alter the production hold or another drill's hold). Deploy and automatic rollback check
that production hold under the shared mutation lock and refuse before backup, prune or maintenance changes;
neither ordinary deploy nor rollback removes it. A successful restore clears the hold after its
verification, otherwise the operator must verify the database/site, leave maintenance active as
required, and explicitly remove the hold only after confirming recovery. Before removing any stale `.deployment.lock`,
`.dzn-restore-*.lock` or sibling `.dzn-production-mutation.lock`, prove no deployment workflow is
queued/running (`gh run list --workflow deploy-production.yml`), no deploy, automatic-rollback or
operator restore process is alive on the host, and no active restore/uncertain-maintenance recovery
is pending (check maintenance mode and recovery messages). If a restore deliberately preserved
locks, complete its operator recovery/verification first and do not clear `.maintenance` or remove
the lock merely to restart. Only after those proofs remove the owned owner file and lock directory
(e.g. `rm -f "$PRODUCTION_BACKUP_DIR/.deployment.lock/owner" && rmdir "$PRODUCTION_BACKUP_DIR/.deployment.lock"`,
and the corresponding `owner`/directory for the restore/shared locks). Never remove a lock during
an active deploy, rollback or restore. **Rollout:** an older installed `~/bin/dzn-restore-point.sh`
does not know the shared mutation lock; dispatch the canonical host-tooling install from `main` to
refresh the installed restore script before relying on shared-lock serialization for operator restore.

On a confirmed post-deploy smoke failure, `.github/workflows/deploy-production.yml` runs
`deployment/qa/production-rollback-decision.sh`. Only when the deployment committed, the primary
smoke failed, the independent confirmation did not pass, and recorded database compatibility is
`unchanged` does it invoke `deployment/qa/production-auto-rollback.sh`. That script first acquires
the host lock (recording a per-run owner token with cleanup on exit), then verifies the backup's
build identity/deployment record and that the live build and database schema/completed-migrations
snapshot still equal the pre-deploy snapshot. It stages/lints the archived previous plugin/theme
files, then revalidates the live build and database snapshot again immediately before maintenance
activation and the live swap so a concurrent deployment cannot be overwritten. It leaves
maintenance enabled, atomically restores only the previous plugin/theme directories, verifies the
restored build, flushes cache and appends an `auto_rolled_back` record to
`$PRODUCTION_BACKUP_DIR/deployment-history.jsonl`. It never reads `database.sql`, never runs
migrations, and never deactivates maintenance if verification fails.
For any migrated/unknown database state, or if automatic application rollback fails, follow the
operator restore procedure in this runbook; never restore a database blindly across schema-changing
migrations. Every deploy and rollback appends a record to `deployment-history.jsonl` (mode 0600)
and the workflow uploads the deployment record, automatic-rollback record and logs as artifacts.

**`intro_obligation` provider-object mapping guard (2026-12-27).** Releases before PR #1390 reject
rows in `dzn_payment_provider_objects` whose `canonical_kind` is `intro_obligation` as corrupt
(`payment_provider_object_corrupt`) during reads such as `PaymentProviderReadService::objects()`.
Before either automatic rollback path restores previous application files, it checks whether the
previous release's `PaymentExecutionRule.php` names `'intro_obligation'`. If it does not, the rollback
queries the live database for `intro_obligation` mapping rows with a fail-closed PHP check
(`$wpdb->suppress_errors(true)`, reset `$wpdb->last_error`, require non-null numeric count, sentinel
`read_failed` otherwise) and refuses with `forward-fix required` when any rows exist **or when the
count cannot be read**. `production-auto-rollback.sh` activates/preserves maintenance mode before
running the guard and only then mutates files; `production-deploy.sh`'s failure handler also
preserves maintenance mode and, if a partial swap left a live plugin/theme directory missing,
completes the staged new-release files in place (never restoring pre-#1390 files) so the canonical
forward-fix deploy can pass preflight. It never restores old code over incompatible rows; code revert
alone is not a recovery procedure. The read-only production diagnostic reports
`rollback_compatibility.intro_obligation_mapping_count` and `pre_1390_code_compatible` so an operator
can check before choosing a rollback path.

Recovery when the guard refuses:

1. Keep maintenance mode active and do not delete mapping rows or restore an older database blindly.
2. **Forward-fix (preferred):** merge/deploy a reviewed `main` release that supports the
   `intro_obligation` canonical kind via the canonical `Deploy production` workflow; the live
   plugin/theme tree is complete (staged new files were preserved/completed on a partial-swap
   refusal) and the pre-existing rows become readable again; smoke and build identity are verified.
   Stale `*.dzn-previous-*` directories or the uploaded deploy archive left beside the site after a
   failed deploy refusal are preserved as recovery evidence and may be removed by the operator only
   after the verified forward-fix deploy succeeds and the backup path in the failure message is
   retained. On a normal refusal where the staged new-release files were completed into the live
   tree, the uploaded deploy archive and staging directory are cleaned automatically; if forward
   completion could not be completed, the failure message names and preserves the staged directory
   and uploaded archive for manual recovery.
3. If an operator restore to a pre-#1390 point is unavoidable, use only the full paired restore in
   §6 (`restore-point.sh --dry-run` then `--confirm RESTORE`) from a point taken before the mapping
   rows existed, accepting the documented data-loss window; never mix pre-#1390 code with a database
   that still contains `intro_obligation` rows.

The guard and its helper extraction/behavioral cases are tested offline in
`deployment/qa/production-rollback-contract.sh`: new/old release rule detection, 0/3-row counts,
unreadable/invalid count sentinels, refusal message, maintenance active and no live file swap/history
on refusal, old-release zero-row rollback success, and `production-deploy.sh` `on_exit` behavioral
cases (partial-swap forward completion, fail-closed unreadable count, zero-row restore, compatible
previous release skipping the count query).

## 3. Install on the host

Installing is an audited workflow dispatch, so it needs no operator workstation and no local
checkout. From `main`, with the exact current `main` SHA:

```sh
gh workflow run install-production-host-tooling.yml \
  --ref main \
  -f commit_sha="$(git rev-parse origin/main)" \
  -f confirm=INSTALL_HOST_TOOLING
gh run watch
```

The workflow refuses to run unless all of these hold:

- it is dispatched from `main` and runs in the protected `production` environment;
- `commit_sha` is one full 40-character SHA that is still the exact current `origin/main`;
- `confirm` is the literal `INSTALL_HOST_TOOLING`;
- the checkout is the run's own commit, proven equal to `commit_sha` and still the exact current
  `origin/main` — no rolling branch ref and no dispatch input selects a ref.

It then installs, over SSH with only the three protected production secrets, and nothing else:

1. `~/bin` and the default rollback-point root, both `0700`;
2. `deployment/qa/backup-point.sh` as `~/bin/dzn-backup-point.sh`,
   `deployment/qa/restore-point.sh` as `~/bin/dzn-restore-point.sh`,
   `deployment/qa/backup-health.sh` as `~/bin/dzn-backup-health.sh` and
   `deployment/qa/upload-cutover-backup.sh` as `~/bin/dzn-upload-cutover-backup.sh`, all `0700`,
   each written to a sibling temporary file and moved into place so host cron never sees a partial
   script, then proven complete (byte count) and syntactically whole (`bash -n`);
3. an exclusive host-local install lock and one checked `crontab -l` read (failed/ambiguous reads
   fail closed and are never treated as empty), then the daily full 03:07 host-cron line, the
   hourly database-only cron line and the hourly health cron line below — **each appended only when
   its marker is absent**, preserving unrelated lines; the crontab is re-read immediately before one
   write and the read-back is compared with the full intended content so order, multiplicity and
   existing jobs are preserved and exactly one of each marker exists. Do not run an external
   crontab editor concurrently with the host-tooling install; an edit before the write fails closed
   without overwriting;
4. one rollback point with the tool it just installed.

Host cron: the daily full line (the workflow schedules it at 03:07 host-cron time; the host's cron
timezone determines the actual UTC point timestamps, which must be verified from the logs), the
hourly database-only line and the hourly health line below. The workflow installs the full line
exactly as:

```cron
7 3 * * * /bin/bash "$HOME/bin/dzn-backup-point.sh" >> "$HOME/backups/delnavazan-rollback-points/cron.log" 2>&1
```

The first point is taken with `DZN_BACKUP_REMOTE` deliberately empty, so the script prints
`OFFSITE=skipped` and exits 0 and no off-site credential is needed. Add the off-site copy in §4 to
the host crontab as its own environment line when rclone is configured:

```cron
DZN_BACKUP_REMOTE=rclone-crypt:delnavazan-rollback-points
```

Leave that line out to stay local-only. With it set, the point is pushed and every payload file is
verified against its local SHA-256 on the encrypted remote before the manifest is uploaded last as
the completion marker; the verified local point is then removed so the host keeps no nightly
rollback points. Remote tier pruning is report-only by default (`DZN_BACKUP_PRUNE_ENABLED=0`) and
only runs after complete remote backups and retention safety have been demonstrated and the setting
is explicitly enabled. A failed push prints `OFFSITE=failed`, keeps the local point and exits
non-zero and therefore mails cron, because a silent off-site gap defeats the copy. Setting up rclone
stays an **owner action**: neither the workflow nor an agent configures a remote or stores a crypt
password.

Prove the line actually reached cron — a missing or misspelled one fails **silently**:

```sh
crontab -l | grep -F 'DZN_BACKUP_REMOTE'
tail -20 "$HOME/backups/delnavazan-rollback-points/backup-point.log"
```

Without it, every nightly run still prints `OFFSITE=skipped`, exits 0 and looks healthy while the
only copy stays on the host. The first run after adding the line must report `OFFSITE=ok`; a
`skipped` in the log is a defect, not a preference.

Re-dispatching the workflow is safe by design: the script copies are rewritten from the pinned SHA,
each cron line is left alone because its marker is present, and the run takes another full point
with off-site copy deliberately disabled for that install step. Do not dispatch it while a deploy
is running — both share the `delnavazan-production-deploy` concurrency group, so GitHub serializes
them, but a queued deploy is a reason to wait.

### Schedule, database-only points and tiered retention

The protected host-tooling workflow maintains three append-only cron entries (all inherit the
existing `DZN_BACKUP_REMOTE` environment line; none enables pruning):

```cron
7 3 * * * /bin/bash "$HOME/bin/dzn-backup-point.sh" >> "$HOME/backups/delnavazan-rollback-points/cron.log" 2>&1
23 * * * * /bin/bash "$HOME/bin/dzn-backup-point.sh" --database-only >> "$HOME/backups/delnavazan-rollback-points/database-cron.log" 2>&1
47 * * * * /bin/bash "$HOME/bin/dzn-backup-health.sh" >> "$HOME/backups/delnavazan-rollback-points/health.log" 2>&1
```

- **Full points** remain format 1 at `points/<stamp>` and remote `<DZN_BACKUP_REMOTE>/<stamp>`, now
  including `point_kind`, `started_utc`, `completed_utc`, `duration_ms`, `retention_policy` and the
  existing manifest/sidecar hashes. Daily full retention keeps the newest point per UTC date for 7
  days, the newest per ISO week for 4 weeks and the newest per calendar month for 3 months; weekly
  and monthly retention reuse eligible daily points. At least two complete verified points are
  always retained.
- **Database-only points** (`--database-only`) are format 2 at `db-points/<stamp>` and remote
  `<DZN_BACKUP_REMOTE>/db/<stamp>` with `point_kind: database`, the database file/sidecar/SHA-256
  and duration metadata. The hourly schedule retains the newest 24 complete database points plus
  the newest point per UTC date for 7 days (reusing hourly points for daily database retention).
- **Atomic completion and verified retention:** payload files are uploaded and checked remotely
  before `manifest.json` is uploaded last and verified. Retention validates every candidate point's
  manifest and sidecars (format/kind, point name, hashes and metadata); before destructive pruning
  (`DZN_BACKUP_PRUNE_ENABLED=1`) it also re-proves every remote payload SHA-256. Legacy valid
  format-1 full points without the newer `point_kind` field remain accepted. Uploads without a
  completion manifest that are missing required files are unfinished and never pruned; a
  manifest-bearing point missing any required payload or sidecar is treated as damaged and fails
  the inventory closed. Any listing, read, manifest, sidecar, duplicate-detection, keep-plan or
  payload failure refuses the retention plan and prevents unsafe purge. Duplicate point directory
  names or duplicate filenames inside a point are rejected as ambiguous (never deduplicated).
  A keep plan must be a unique subset of verified points and keep at least two distinct points
  whenever two or more are available. Report-only mode (default) validates manifests/sidecars and
  never deletes.
- **Pruning safety:** `DZN_BACKUP_PRUNE_ENABLED` defaults to `0` (report-only retention plan).
  Setting it to exact `1` enables deletion of complete remote points outside the tier plan; the
  script refuses an empty/unavailable retention plan, never prunes incomplete timestamps, and
  always keeps at least two complete points. Database-only format 2 points are restored with
  `restore-point.sh --database-only` only when the live deployed build/schema pair matches the
  manifest (see §6); format 1 full points restore both database and files.
- **Observability:** full points log to `backup-point.log`; database points log to
  `database-point.log`; cron stdout is captured in `cron.log`, `database-cron.log` and
  `health.log`. Each run records `DURATION_MS`, compressed sizes and remote verification markers for
  measurement and backup-health monitoring.

### Backup health monitoring

`deployment/qa/backup-health.sh` is installed as `~/bin/dzn-backup-health.sh` and runs from the
hourly minute-47 cron line above. It is **read-only**: it reads the host logs and local point
directories and issues only read-only `rclone about`/`lsf` metadata calls; it never writes or deletes
backups, changes backup configuration/cron/WordPress, or prints raw log lines, tokens or credentials.
(As with any rclone call, a metadata call may persist refreshed OAuth token metadata in the existing
`rclone.conf`; that is normal token maintenance and does not change backup targets or configuration.)
It emits one sanitized `BACKUP_HEALTH=<json>` line and exits `0` only when healthy. Alerts detect
missing or stale full/database runs (missed schedule), skipped/failed runs, specific
checksum-mismatch/incomplete-upload/manifest/upload/rclone/overwrite/retention-plan failures, local
fallback points left behind while a remote is configured, unreadable age timestamps (fail closed),
missing/unreadable remote inventory, fewer than the configured minimum complete full/database points,
expired latest remote points and Google Drive quota headroom below threshold or unreadable quota.
Thresholds/defaults are documented in the script header: `DZN_HEALTH_FULL_MAX_AGE_HOURS=26`,
`DZN_HEALTH_DB_MAX_AGE_HOURS=2`, `DZN_HEALTH_MIN_FREE_BYTES=5368709120` (5 GiB),
`DZN_HEALTH_MIN_FULL_POINTS=2`, `DZN_HEALTH_MIN_DB_POINTS=2`; quota defaults to the crypt remote
name with a `gdrive:` metadata fallback and can be pinned with `DZN_HEALTH_QUOTA_REMOTE` (when
pinned, no fallback is attempted). Local-only/remote-unconfigured mode intentionally alerts
`remote_not_configured`. Early `backup-point.sh` failures before the off-site push are detected by
schedule freshness (age threshold) until the next successful point; inspect `cron.log` for the
underlying error. Inspect the latest `health.log` line or run `bash "$HOME/bin/dzn-backup-health.sh"`
by hand; a non-zero exit is an alert. Monitoring does not remediate automatically and does not
enable pruning.

**Restore remains operator-only and never runs from CI.** The workflow copies
`restore-point.sh` to the host so the operator can use it by hand; it never invokes it, never opens a
second maintenance window, and never imports a database. A workflow run can only copy four reviewed
scripts, append the three idempotent cron lines and take a point — it cannot restore, delete, deploy,
migrate, purge or read a credential.

Every run appends one PII-free line to `$HOME/backups/delnavazan-rollback-points/backup-point.log`
and, on restore, `restore.log`.

## 4. Off-site copy with rclone (optional)

The copy must be encrypted at rest and readable only by the owner. Use a `crypt` remote over the
storage provider, with the rclone configuration **outside** the repository and outside
`public_html` (default `$HOME/.config/rclone/rclone.conf`, mode `0600`).

**Credential rules.** The rclone token is a bearer credential for the owner's whole Google Drive
(`scope drive`), so it is handled like the archives themselves:

- Never pass a token on a command line. `--drive-token`, `rclone config create <remote> drive
  token '<json>'` and every variant put the refresh token in the process list, where any process
  running as the same user — and the provider's own diagnostics — can read it. It happened on this
  host on 16 November 2026, and the exposure outlived the process by two days.
- Never stage a token in a file to feed a command, and never leave one in `/tmp`. The only place a
  token belongs is `rclone.conf`, mode `0600`.
- Authorise interactively, and paste nothing into a shell variable, a log or a ticket.
- A token that has been visible in a process list, a temp file, a shell history, a log or a support
  diagnostic is exposed: rotate it (below) instead of waiting for evidence of use.

1. Install rclone on the host (static binary in `$HOME/bin` is enough; no root needed).
2. **Create your own Google OAuth client.** rclone's shared client is being retired during 2026,
   and a dedicated client keeps the backup credential separate from the platform's
   Calendar/Meet client, so revoking one never touches the other. In the owner's Google Cloud
   project:

   1. create a project, then enable the **Google Drive API** in it;
   2. Google Auth Platform → *Get started* → user type **External**, then in *Data access* add
      `.../auth/drive`;
   3. in *Audience*, publish the app (**In production**). An app left in **Testing** gets its
      refresh token expired by Google after **7 days**, which silently breaks the nightly copy;
      publishing keeps it unverified, which only adds a warning screen at consent time;
   4. in *Clients*, create an OAuth client of type **Desktop app** and record its client ID and
      secret.

   The client secret for a desktop app is not confidential (Google ships it inside installed
   apps); the refresh token is, and it never goes on a command line — see the credential rules
   above.

3. Create the storage remote against that client:

   ```sh
   rclone config create gdrive drive scope drive \
     client_id <id>.apps.googleusercontent.com \
     client_secret <secret>
   rclone config reconnect gdrive:
   rclone mkdir gdrive:delnavazan-rollback
   ```

   `reconnect` prints an authorisation URL; complete it in a browser as the owner. On a headless
   host, answer `n` to *"Use web browser to automatically authenticate"* and paste the block
   printed by `rclone authorize "drive" --drive-client-id <id>.apps.googleusercontent.com
   --drive-client-secret <secret>` — the client flags are required, or the token is minted for
   rclone's shared client and the host rejects it. A token issued under a different client fails
   with `unauthorized_client`, which means the pair does not match.

   Switching an existing remote from the shared client leaves the old grant behind: revoke the
   stale `rclone` entry in the account's third-party access list after the new client works, so
   only the app you control remains. No client secret is stored in this repository and none may
   be committed.

4. Create the encrypted layer on top of it:

   ```sh
   rclone config create rclone-crypt crypt \
     remote gdrive:delnavazan-rollback \
     filename_encryption standard \
     directory_name_encryption true
   ```

   Store the generated crypt password and salt in the owner's password manager. **Losing them
   loses every off-site point**, because the remote contains no plaintext names or contents.

5. Point the tooling at it and verify. The path segment is a label of your choosing, but it must be
   **identical** to the `DZN_BACKUP_REMOTE` value in the cron line from §3, or the nightly push and
   the verification below look at different directories:

   ```sh
   export DZN_BACKUP_REMOTE=rclone-crypt:delnavazan-rollback-points
   rclone lsd rclone-crypt:          # empty but reachable
   rclone lsf "rclone-crypt:delnavazan-rollback-points/<UTC>"
   # must list manifest.json, database.sql.gz, public_html.tar.gz and both .sha256 sidecars
   ```

The push uploads payload files first, verifies their remote SHA-256 values, uploads
`manifest.json` last and verifies it and the complete five-file listing. Remote tiered retention
is report-only by default (`DZN_BACKUP_PRUNE_ENABLED=0`); when explicitly enabled it keeps the
approved tiers with at least two complete points and only purges complete timestamp directories
(`YYYYMMDDTHHMMSSZ`) outside the plan. Incomplete points and unrelated content are never deleted.
Remote database-only points live under `<DZN_BACKUP_REMOTE>/db/<stamp>` and encrypted pre-deployment
cutover copies under `<DZN_BACKUP_REMOTE>/cutover/<backup-name>` (existing remote root subpaths; no
new remote account, destination or OAuth scope). The read-only production diagnostic reports
installed script hashes, full/DB/health cron counts and expected schedules, health log sanitized
summary and remote full/DB/cutover metadata inventories for operational verification without raw
paths, cron lines, secrets or tokens.

### Encrypted pre-deployment cutover off-site copy

Canonical deploy workflow passes `DZN_CUTOVER_OFFSITE_BACKUP=1` to `production-deploy.sh`. After
the complete local preflight backup (`database.sql`, `application-files.tar.gz`, `before.json`,
`deployment.json`) is created and before any production mutation, the deploy runs the installed
`~/bin/dzn-upload-cutover-backup.sh <backup-directory>`. The uploader:

- validates the absolute backup directory/name and four non-empty regular files (no symlinks);
- requires an encrypted `rclone-crypt:` target and refuses an existing remote point or a non-3
  `rclone lsf` error before any copy;
- uploads payload files first to `<DZN_BACKUP_REMOTE>/cutover/<backup-name>` with `copyto`,
  verifies every remote payload SHA-256 via `rclone cat`, uploads `manifest.json` last and verifies
  it (removing it on mismatch); a configured remote failure aborts deploy before any production
  change and leaves the local cutover backup in place;
- never deletes local backups and applies remote cutover retention report-only by default
  (`DZN_BACKUP_PRUNE_ENABLED=0`, emitting `CUTOVER_PLANNED_REMOTE_PRUNE` names); exact `1` keeps the
  newest 2 complete cutover copies and purges only older complete timestamp directories, never
  incomplete or unrelated remote content. Any failed post-manifest listing/readback or
  current-point inventory defect fails the upload in both modes, never emits `CUTOVER_OFFSITE=ok`
  and never purges; failures after manifest publication remove the current run's unverified/
  invalidated completion manifest, warning explicitly if cleanup fails while still failing the
  upload; ambiguous duplicate current directory/manifest paths, unproven manifest uniqueness
  (including a failed first post-publication listing), missing current manifests or failed
  current-point listings/uniqueness checks are never deleted and require operator verification. Historical points are scanned only after current-point
  presence, uniqueness and validity are established and its verification flag is set. A verified new point is not blocked by historical retention inventory/plan faults in
  report mode: the uploader emits a `WARN`, reports `CUTOVER_RETENTION ... status=degraded mode=report`
  and `CUTOVER_OFFSITE=ok` without purging so deploy may proceed; enforcement
  (`DZN_BACKUP_PRUNE_ENABLED=1`) remains fail-closed on any inventory/plan fault and never purges on
  failure. The timestamp keep plan must include the current verified point: if ordering would exclude
  it, enforcement refuses without purging and reports the ordering anomaly, while report mode
  degrades and preserves the point without proposing its deletion. `dzn-upload-cutover-backup.sh` is installed by the
  same protected host-tooling workflow; no new remote account, destination or OAuth scope is added.

### Host storage growth

The host is not the archive. When `DZN_BACKUP_REMOTE` is configured it keeps **no** nightly
rollback points; the tiered durable points live on the encrypted remote. It keeps only:

- `~/backups/delnavazan-rollback-points/points` — empty after a verified full push
  (`LOCAL_POINT=removed`); two local points remain only when no remote is configured or a push
  fails;
- `~/backups/delnavazan-rollback-points/db-points` — empty after a verified database-only push;
  the newest two local database points remain only when no remote is configured or a push fails;
- `~/backups/delnavazan-rollback-points/database-point.log`, `database-cron.log` and `health.log` —
  database-only run/cron logs and the hourly read-only backup-health report;
- `~/backups/delnavazan-production-cutover` — the newest **1** complete deploy preflight
  directory for the immediate rollback of the current release. Older complete preflight
  directories are removed whole, including their `database.sql`, `before.json` and
  `deployment.json`; the deployment record is preserved in the workflow artifact and run log.
  The encrypted remote keeps the newest **2** complete verified cutover copies under `cutover/`
  (report-only retention by default), preserving the local backup on upload failure;
- `~/softaculous_backups` — the newest **2** complete archives.

The checked-in `deployment/qa/prune-production-backups.sh` now follows the same single-preflight
policy. Run it over SSH in report mode first, then confirm:

```sh
ssh "$PRODUCTION_SSH_USER@cp119.hosting-cloud.net" 'bash -s' < deployment/qa/prune-production-backups.sh
ssh "$PRODUCTION_SSH_USER@cp119.hosting-cloud.net" 'bash -s -- --confirm' < deployment/qa/prune-production-backups.sh
```

`--confirm` deletes only complete preflight directories (non-empty `database.sql` plus a deploy
manifest); incomplete directories are never removed. The deploy script embeds the same keep=1
whole-directory preflight prune under `.deployment.lock` before and after deployment (without the
standalone script's Softaculous pass). The legacy standalone prune cron
(`prune-production-backups.sh --confirm`) is **not confirmed on the host** (the 2026-12-31 read-only
audit found no matching crontab marker, an outdated script copy and a historical prune log); do not
install or enable standalone pruning until complete remote backups and retention safety have been
demonstrated.

The durable copy is the encrypted rclone remote in §4. A local point that exists only under
`~/backups` is not an off-site backup.

**Install-before-next-deploy ordering:** after any host-tooling change that updates the
pre-deployment cutover uploader, dispatch `install-production-host-tooling.yml` from the new `main`
SHA before the next canonical deploy. The deploy intentionally fails closed before any production
mutation if `~/bin/dzn-upload-cutover-backup.sh` is missing; the existing local newest-1 cutover
backup remains preserved. The encrypted cutover copies live under the existing
`<DZN_BACKUP_REMOTE>/cutover` subpath (implementation clarification of the plan's
`canonical-cutover/` layout wording, with no new remote/OAuth scope).

### Rotating an exposed rclone credential

rclone authorises through a Google OAuth client that is separate from the `Delnavazan` client the
platform uses for Calendar/Meet. With the dedicated client from §4 step 2 the entry carries your
app's name (for example `Delnavazan Backup`); an older install shows it as `rclone`
(`https://rclone.org`). Either way, revoking the backup grant does not interrupt lesson
provisioning, and revoking the platform grant does not break backups — check which entry you are
removing before you remove it.

1. Google Account → Security → Third-party access → the rclone app → **Remove all access**. This is
   the only step that invalidates an already-issued refresh token; deleting files or config does
   not.
2. Delete every staged copy and check the history:
   `rm -f /tmp/drive-token.json` and `grep -n 'drive-token\|refresh_token' ~/.bash_history`.
3. Re-authorise without a token on the command line: `rclone config reconnect gdrive:` on the host,
   falling back to `rclone authorize "drive"` on a workstation as described in §4 step 3.
4. Prove the remote and the tooling before trusting the night's run: `rclone lsf rclone-crypt:`
   lists the points directory, and `bash "$HOME/bin/dzn-backup-point.sh"` ends with `OFFSITE=ok`.
   Existing Drive content is untouched by a revoke — only access to it is replaced.
5. Ask the provider to purge the exposed value from any diagnostic that captured it, and record the
   rotation in the change ticket.

## 5. Taking a point by hand

```sh
export PRODUCTION_SSH_USER=<protected-production-ssh-user>
ssh "${PRODUCTION_SSH_USER}@cp119.hosting-cloud.net" 'bash -s' \
  < deployment/qa/backup-point.sh
```

Expected output:

```
LOCAL_POINT=/home/<user>/backups/delnavazan-rollback-points/points/20261116T031700Z
POINT_KIND=full
BUILD=main-<12 hex>
SCHEMA=<n>
DB_SHA256=<64 hex>
FILES_SHA256=<64 hex>
KB=<db>/<files>
DURATION_MS=<milliseconds>
POINT=<remote>/20261116T031700Z   # with a configured remote; LOCAL_POINT=removed
OFFSITE=ok
ROLLBACK_POINT=ok
```

The tool refuses, changing nothing, when the WordPress root is not a production installation,
when WP-CLI is missing, when the deployed build identity is not `main-<12 hex>`, when the schema
option is not numeric, or when either archive fails gzip, tar or SHA-256 verification. A failed
full run leaves no half-written point. `--database-only` produces a verified format 2
database-only point under `db-points`/`db/` with no file archive; restore it with
`restore-point.sh --database-only` against the matching deployed build/schema after the same
maintenance, safety-export, import and smoke guards described in §6.

## 6. Restore procedure

The durable points are on the encrypted remote. Fetch the chosen point to the host first; the
restore tool reads a local point directory:

```sh
POINT_UTC=<UTC-of-the-chosen-point>
rclone copy "rclone-crypt:delnavazan-rollback-points/$POINT_UTC" \
  "$HOME/backups/delnavazan-rollback-points/points/$POINT_UTC"
```

Then run `restore-point.sh --point "$POINT_UTC" --confirm RESTORE`. The restore's pre-restore
database safety copy is local and temporary; move it to the encrypted remote or remove it after a
verified restore.

Preconditions:

- [ ] The bad change is identified, and a point taken **before** it exists.
- [ ] `--dry-run` passed for the intended point.
- [ ] The point's `build_id` and `schema_version` are recorded in the change ticket.
- [ ] No deployment is queued or running, and no other restore is in progress.
- [ ] The owner accepts that the site is closed during the restore.

Verify without changing anything:

```sh
ssh "${PRODUCTION_SSH_USER}@cp119.hosting-cloud.net" 'bash -s' -- \
  --point 20261116T031700Z --dry-run --confirm RESTORE \
  < deployment/qa/restore-point.sh
```

Restore (omit `--point` for the newest complete point):

```sh
ssh "${PRODUCTION_SSH_USER}@cp119.hosting-cloud.net" 'bash -s' -- \
  --point 20261116T031700Z --confirm RESTORE \
  < deployment/qa/restore-point.sh
```

What it does, in order:

1. verifies the manifest, both sidecar checksums, both gzip streams and the tar listing, and
   compares the archive sizes with the manifest — a corrupt point aborts before anything changes;
2. reads `wp_get_environment_type()` and refuses unless it is `production`;
3. compares the point's schema with the deployed `DZN_PLATFORM_SCHEMA_VERSION` and refuses when
   they differ unless `--force`, printing the point's `main-<12 SHA>` to redeploy;
4. preserves an existing maintenance window, or enables one;
5. exports the **current** database to `$DZN_BACKUP_ROOT/pre-restore/` as a verified safety copy
   (kept newest two) and prints its path and SHA-256. WP-CLI `db export` is tried first; when the
   hardened host PHP CLI cannot run it, the script falls back to `mariadb-dump` (or `mysqldump`)
   with the WordPress database settings and the password only in `MYSQL_PWD`, and prints
   `DB_EXPORT=direct-fallback`. If neither path succeeds, the restore stops before touching the
   database or files and maintenance stays active;
6. imports the point's database (WP-CLI `db import -` first, then a direct `mariadb`/`mysql` client
   fallback with the same `MYSQL_PWD` credential handling and `DB_IMPORT=direct-fallback`), then
   proves the restored `dzn_platform_schema_version` equals the manifest and that WordPress is
   installed — **before** any file is touched;
7. extracts the file archive into a staging directory beside `public_html`, checks it is a
   complete WordPress tree, moves the live tree to `public_html.dzn-pre-restore-<UTC>` and moves
   the restored tree into place;
8. flushes the object cache and proves the restored `DZN_PLATFORM_BUILD_ID` equals the manifest;
9. runs a read-only static HTTP probe (no auth, no cookies) that still answers 200 while
   maintenance mode is on, because the web server serves it without PHP;
10. deactivates maintenance mode and runs a read-only homepage smoke (HTTP 200, no auth).

### Database-only restore

A format 2 database-only point lives under `$DZN_BACKUP_ROOT/db-points/<UTC>` (fetch the remote
`<DZN_BACKUP_REMOTE>/db/<UTC>` point into that directory first). Restore only the database with:

```sh
bash deployment/qa/restore-point.sh --database-only --point <UTC> --dry-run --confirm RESTORE
bash deployment/qa/restore-point.sh --database-only --point <UTC> --confirm RESTORE
```

`restore-point.sh --database-only` verifies the format 2 manifest/point kind, the single database
sidecar/checksum, gzip integrity and a `CREATE TABLE` sanity probe; it requires the live deployed
schema to match the manifest exactly. Schema compatibility is non-overridable: even `--force`
refuses an older, newer or unreadable deployed schema before any mutation, because database-only
restore keeps the live code. A schema mismatch needs a matching full rollback-point restore (which
replaces code and database together) or a separate guarded operator recovery. A matching-schema
build label mismatch may be accepted with `--force` only for database-only recovery. The restore
requires production environment and a live theme static probe, then applies the same maintenance
barrier, verified pre-restore safety export, WP-CLI/direct fallback import, cache flush and
static/homepage smoke as a full restore. After import the script proves the unchanged live tree
still reports the deployed build and prints `BUILD=live ... (forced database point build ...
mismatch accepted; application files unchanged)` only for an accepted build-label mismatch, never
claiming files were restored. No file archive is extracted: live application files stay unchanged
(`FILES=unchanged`, `RESTORE=ok mode=database-only`). If a full-site rollback is required, use a
matching format 1 full point instead. Omitted `--point` selects the newest complete database point
under `db-points/`;
`--allow-alt-root`/`--config-override` isolated-drill rules in this section apply equally (the
override and live config must target the same fresh isolated database, and `--database-only` never
replaces the live `wp-config.php` or other application files).

Maintenance mode answers every anonymous PHP request with HTTP 503, so the homepage check can
only run after deactivation. If it fails, maintenance is re-activated immediately, the run fails,
and the site stays closed.

The direct fallback needs `mariadb-dump` or `mysqldump` for export and `mariadb` or `mysql` for
import on the host. Both the offline `deployment/qa/backup-rollback-contract.sh` (WP-CLI export and
import failure, safe argv/`MYSQL_PWD`, exact bytes, sidecar/manifest, fail-closed ordering) and the
real-MariaDB `platform/runtime/bin/run-restore-point-fallback-runtime.sh` (MariaDB 11.4 with a
`proc_open`-disabled WP-CLI wrapper, the persistent maintenance marker established in its scratch
root, and direct clients invoked with `--no-defaults` plus an explicit protocol, preserving
argument order and endpoint) prove the fallback paths. The offline checks do not replace
the isolated production-parity restore rehearsal (§7 and the operator package); recovery readiness
is not claimed until that rehearsal succeeds.

**Isolated drill config override:** a restored point contains the production `wp-config.php` (live
credentials and salts) and the database may contain encrypted provider settings. Isolated drills on
a non-canonical root **require** `--allow-alt-root` together with
`--config-override /absolute/path/to/isolated-wp-config.php`; omitting the override is refused. The
override config and the live alt-root `wp-config.php` must both use a narrow allowlisted literal
define form (only literal `define()` statements for DB/salt/WP_DEBUG/WP_HOME/WP_SITEURL/
WP_ENVIRONMENT_TYPE settings, optional `$table_prefix` string and the standard
`require_once ABSPATH . 'wp-settings.php'`; comments are ignored and conditional, duplicate,
dynamic, non-literal, disallowed routing settings such as `WP_CONTENT_DIR` or alternate-routing
configuration is refused) defining identical `DB_NAME`, `DB_USER`, `DB_PASSWORD` and `DB_HOST`
values (exact PHP string-literal decoding; unsupported escapes refused), and `DB_HOST` must use a
local transport interpreted identically by WordPress and direct clients: `localhost`,
`localhost:/absolute/socket`, `127.0.0.1[:port]` or `[::1][:port]` (direct TCP clients receive
`--protocol=TCP`; socket uses `--socket` with no ambiguous host). The live `wp-config.php` must be a
regular non-symlink file inside the root.
This check runs before any WordPress bootstrap or mutation; a private copy of the exact validated
override bytes is hash-bound and atomically installed over the live drill config for pre-swap
operations (never replacing a symlink), and staged as restored `wp-config.php` (mode `0600`,
archived config excluded during extraction). Recovery is no-follow atomic replacement; if a
failed swap/tree move-back or config restore cannot restore the original live tree/config, the
original config/previous tree and target lock are preserved and their paths reported for the
operator before any cleanup. A mismatch or unsafe config is refused before maintenance, export or
import so a drill cannot reach a remote/production database. The override must point at the isolated database, use
fresh salts and isolated `WP_HOME`/`WP_SITEURL` and the isolated site URL, and must never contain
production secrets. Existing encrypted provider settings then fail closed under the fresh salts.
A private ownership-checked restore lock keyed to the target root parent (independent of backup
storage) serializes restores, and the shared production mutation lock serializes the full restore
mutation/maintenance window against deployment and automatic rollback. File staging, archive regular-member/plugin-identity checks and
staged maintenance-barrier activation/verification all complete before the pre-restore
export/import. The authoritative barrier is the WordPress root `.maintenance` file (not
`wp-content/.maintenance`) with `$upgrading = PHP_INT_MAX`, an operator-cleared barrier that
cannot expire with time under WordPress's `$upgrading > time()-600` rule; the script verifies it at
staging, immediately before the primary database import, before any direct fallback and again at
the direct client launch boundary after fallback connection discovery, before/after swap and
around smoke (stale/replaced markers are replaced), and stops without retrying if it is lost,
reporting possible partial database state when a client already ran. It
only removes the barrier after verified deactivation, and failure recovery restores the persistent
barrier and leaves the site closed until an operator verifies and clears it, with failures reported
honestly and centralized recovery. Direct fallback clients use
`--no-defaults` and explicit `--protocol=TCP`/`SOCKET`, so client option-file defaults cannot
redirect the validated connection. `--dry-run` for drills invokes no WP-CLI; restore verifies
strictly parsed archived plugin build/schema declarations against the manifest before any mutation
by validating the canonical top-level bootstrap header: only the `defined('ABSPATH') || exit;`
guard and complete literal defines may precede the single target declaration; early-return or
otherwise unreachable, inactive/control-scope, nonliteral, concatenated, duplicate and conflicting
declarations are rejected.

To run the isolated drill, export before invoking the restore tool:
`WP_ENVIRONMENT_TYPE=production` (required explicitly for drills and set only inside the isolated
target), `DZN_BACKUP_ROOT=/srv/dzn-isolated/backups`,
`DZN_BACKUP_WP_ROOT=/srv/dzn-isolated/site/public_html` (a non-production path whose final
component must be `public_html` because the archive top-level directory is `public_html` and
`restore-point.sh` extracts/requires `$stage/$(basename "$DZN_ROOT")/wp-config.php`,
`wp-load.php`, the platform plugin identity file and a regular theme static asset; a root at
`~/domains/delnavazan.com/public_html`, even on the isolated VM, is treated as canonical production
and refuses `--config-override`) and
`DZN_RESTORE_SMOKE_URL=http://127.0.0.1:<isolated-port>` (explicit loopback http(s) origin only;
uppercase loopback hosts are accepted; production hosts, credentials, query/fragment and non-root
paths are refused for non-canonical drills; curl bypasses proxy/curlrc and uses `--proto
'=http,https'`). The live alt-root
`wp-config.php` before the restore must target the isolated local database with fresh salts and
narrow literal DB defines matching the override, contain matching WordPress core and the
Delnavazan plugin/theme build code (schema/build constants are read from the plugin file without
loading plugins), and report `wp_get_environment_type() === 'production'`; the override config does
the same for the restored tree and is always supplied with `--allow-alt-root` and `--confirm
RESTORE`. `--dry-run`/restore verify regular archive members and archived plugin build/schema
against the manifest before any mutation; keep it as the first step:

```sh
bash deployment/qa/restore-point.sh --dry-run --allow-alt-root \
  --config-override /srv/dzn-isolated/site/isolated-wp-config.php --confirm RESTORE
bash deployment/qa/restore-point.sh --allow-alt-root \
  --config-override /srv/dzn-isolated/site/isolated-wp-config.php --confirm RESTORE
```

Ensure the loopback web server runs as the same user as the isolated tree owner because the staged
override config is mode `0600`. Verify egress is default-deny to production DB/providers before
staging the point. This is a drill-only control; the normal production restore still uses the
point's `wp-config.php` and `https://delnavazan.com` smoke target.

Expected output ends with:

```
RESTORE=ok point=<UTC> build=main-<12 hex> schema=<n> previous_tree=/home/<user>/domains/delnavazan.com/public_html.dzn-pre-restore-<UTC>
```

Then verify by hand. For a **production** restore, verify at `https://delnavazan.com`; for an
**isolated drill**, perform every check against the isolated loopback URL (`DZN_RESTORE_SMOKE_URL`)
and isolated host only, never against production:

1. The target smoke URL answers 200 and the homepage renders the expected theme.
2. `wp option get dzn_platform_schema_version` equals the manifest value.
3. Bookings, the catalogue and one Teacher/Student portal page load (synthetic/isolated data for
   a drill).
4. No `Briefly unavailable` page and no PHP error marker anywhere.
5. Only then delete the previous tree `public_html.dzn-pre-restore-<UTC>` on the restored target (it
   doubles the site's disk use) and record the restore in the change ticket. For an isolated drill,
   destroy the entire isolated VM/disk/key/copies per the approved teardown procedure instead of
   keeping the restored tree.

If the restore itself must be undone, use the pre-restore export and the previous tree printed in
the output — that is exactly why they exist. The pre-restore export is a full, verified database
copy; import it with `wp db import` under maintenance mode, and move the previous tree back.

Schema mismatch: the tool refuses when the point's database is older or newer than the deployed
code expects. **Do not reach for `--force` first.** Redeploy the recorded build with the canonical
workflow, then restore; that keeps code and database paired and lets the forward-only migrator run
once, deliberately. `--force` exists for the case where the deployed code cannot even load (its
schema constant is unreadable), which is a recovery situation, not a routine one.

## 7. Monthly restore drill

Cheap, every month, on the host — verification only, nothing is written:

```sh
ssh "${PRODUCTION_SSH_USER}@cp119.hosting-cloud.net" 'bash -s' -- \
  --dry-run --confirm RESTORE < deployment/qa/restore-point.sh
```

Quarterly, prove a point actually imports, in the disposable runtime stack (operator action; the
Docker runtime suites are CI-only for agents):

```sh
# 1. Bring up a disposable MariaDB + WordPress stack.
platform/runtime/bin/reset-disposable.sh

# 2. Import the point's database into that stack, never into the host database.
set -a; . platform/runtime/bin/common.sh; set +a
gzip -dc "$HOME/backups/delnavazan-rollback-points/points/<UTC>/database.sql.gz" \
  | dzn_wp --skip-plugins --skip-themes db import -

# 3. Prove the restore landed.
dzn_wp --skip-plugins --skip-themes core is-installed
dzn_wp option get dzn_platform_schema_version      # must equal the manifest value

# 4. Optionally unpack the files over the disposable root and confirm the theme loads.
tar -C "$DZN_WP_DIR" --strip-components=1 -xzf "$HOME/backups/delnavazan-rollback-points/points/<UTC>/public_html.tar.gz"
```

The disposable stack sets `WP_ENVIRONMENT_TYPE=local` and its own database, so `restore-point.sh`
correctly refuses there; the drill uses the artifacts directly, which is the part that needs
proving. Finish with `platform/runtime/bin/destroy.sh YES`.

For a full restore-point isolation rehearsal (disposable isolated VM, separate WordPress root,
blocked production/provider egress, fresh isolated salts/DB config), use `--allow-alt-root` with
`--config-override /absolute/path/to/isolated-wp-config.php` as described in §6; never run the
rehearsal against production or without network isolation/destruction controls.

Never rehearse by copying `public_html` on the host and importing into it: the copy's
`wp-config.php` points at the **production** database. A throwaway host directory is only safe
with an edited `wp-config.php` targeting a scratch database and a different `$table_prefix`.

### Owner-only credential handoff for the isolated O-6 restore rehearsal

Do not execute this procedure until the Administrator records explicit authorization for the O-6
rehearsal; this subsection defines only the owner-only credential handoff. The owner executes every
credential entry outside OpenCode. Never paste an rclone OAuth token, crypt password or salt into
an OpenCode prompt/chat, an AI-run shell, a repository file, a log, a diagnostic artifact, a
shared/synced folder or the production host. The session must never ask for or read these values;
it receives only the point name and staged path after owner cleanup.

1. **Owner preconditions and isolation.** Create a fresh disposable Linux VM on the existing Mac
   (FileVault On; no shared/synced folders; bounded disk; PHP 8.1/MariaDB 11.4/WP-CLI installed).
   Before any backup data is introduced, configure default-deny VM egress allowing only
   loopback/local console access, and record sanitized isolation evidence (external HTTP/DNS/TCP
   blocked). Choose one complete canonical full point (`POINT_UTC`; the point name is not secret).

2. **Owner stages only ciphertext (no crypt secret on the Mac).**
   - With `umask 077`, create a temporary owner-only staging directory on the Mac (mode `0700`) and
     a temporary gdrive-only rclone config inside it (`--config <temp>/rclone.conf`, mode `0600`)
     using `scope = drive.readonly` and interactive OAuth authorisation. Do not use or modify the
     default `~/.config/rclone/rclone.conf`, and never pass tokens in flags, environment variables
     or shell history. If the owner's OAuth client cannot issue a read-only Drive scope, stop and
     fix the owner-only client/scope before copying; do not silently use a full-scope token.
   - The encrypted points are stored beneath the production crypt remote's configured underlying
     `remote` base (the path in the owner's records before the crypt layer; never copy the
     production `rclone.conf`). With `directory_name_encryption=true`, every directory component
     below that base is opaque and cannot be mapped to `POINT_UTC` without crypt credentials.
     Copy the **entire raw ciphertext tree beneath that crypt remote base** from `gdrive:` (for
     example `rclone --config <temp>/rclone.conf copy "gdrive:<crypt-base>" <temp>/cipher`) into
     the private staging directory; copy no unrelated Drive content. If that base is not a
     dedicated backup folder, stop and refine the owner-only procedure before copying. Transfer
     `<temp>/cipher` into the isolated VM as `/staging/cipher` over the local Lima/SSH file-transfer
     path (`limactl copy` or a tar stream; no shared mount). Delete the entire Mac `<temp>`
     directory (ciphertext copy, config, cache) and verify the path is gone before handoff.

3. **Owner selects and decrypts only the chosen point inside the VM.** In a VM console opened from
   the owner's own Terminal (`limactl shell <vm>`), create a temporary owner-only config directory
   (`$HOME/.config/rclone-o6`, mode `0700`) and file (`rclone.conf`, mode `0600`); use
   `--config "$HOME/.config/rclone-o6/rclone.conf"` on every command so the default config is
   untouched. Add a local crypt remote (for example `o6-crypt`) with `remote = /staging/cipher`,
   using the exact original crypt settings (`filename_encryption=standard`,
   `directory_name_encryption=true`, default encoding). Enter the crypt password and salt only at
   rclone's hidden interactive prompts; confirm the installed rclone hides input (or wrap the
   prompts with `stty -echo` / `stty echo`) and never pass them as flags, environment variables or
   shell variables. List `o6-crypt:delnavazan-rollback-points` (or the crypt-relative path holding
   the points), select exactly `POINT_UTC`, and decrypt only that point directly into the isolated
   restore backup root:
   `install -d -m 700 /srv/dzn-isolated/backups/points/<POINT_UTC>` followed by
   `rclone --config "$HOME/.config/rclone-o6/rclone.conf" copy "o6-crypt:delnavazan-rollback-points/<POINT_UTC>" /srv/dzn-isolated/backups/points/<POINT_UTC>`.
   Confirm the five required files (`manifest.json`, `database.sql.gz`, `public_html.tar.gz` and
   both `.sha256` sidecars) exist; run `sha256sum -c database.sql.gz.sha256` and
   `sha256sum -c public_html.tar.gz.sha256` with working directory
   `/srv/dzn-isolated/backups/points/<POINT_UTC>`; check manifest point/build/schema identity
   without printing unrelated content. Immediately remove the temporary config directory
   (`rm -rf "$HOME/.config/rclone-o6"`), `$HOME/.cache/rclone` and any other temporary rclone
   files, verify those exact paths no longer exist, clear the owner console scrollback/history of
   transient output, and record sanitized confirmation. Only then notify the authorised session
   with `POINT_UTC` and the staged path only.

4. **Authorised session handoff and destruction.** The owner names the exact deleted temporary
   config/cache paths; the session verifies existence/metadata only (never file contents) that
   `$HOME/.config/rclone-o6`, `$HOME/.config/rclone`, `$HOME/.cache/rclone` and staging credential
   paths are absent inside the VM, and verifies the staged
   `/srv/dzn-isolated/backups/points/<POINT_UTC>` manifest/sidecars/hashes/build/schema. Run the
   isolated restore with `DZN_BACKUP_ROOT=/srv/dzn-isolated/backups`,
   `DZN_BACKUP_WP_ROOT=/srv/dzn-isolated/site/public_html`, fresh isolated DB config/salts,
   `--allow-alt-root`, `--config-override /srv/dzn-isolated/site/isolated-wp-config.php` and
   explicit loopback smoke as in §6, measuring RTO/RPO from sanitized timestamps. No production DB
   connection or live provider call is allowed. After evidence capture and verification, destroy
   the VM, disks, snapshots, `/staging/cipher`, staged/decrypted point copies and temporary
   configs; verify no copies remain on the Mac or in synced folders and record sanitized
   destruction evidence. O-6/ORP-DEP-003 remain OPEN/unwaived until restoration evidence and formal
   acceptance are recorded.

Flash-storage note: file deletion inside a disposable VM cannot guarantee physical erasure of
every flash block; destruction of the disposable VM disk and any host snapshot/copy is the
containment boundary, and the disk must never be reused for another purpose.

## 8. Rolling back schema migrations (code + database pairing)

- The Platform migrator is forward-only and records `dzn_platform_schema_version` plus the
  completed migration list. A point captures both the database and the code that produced it, so
  restoring a point restores a consistent pair.
- Restoring an older point therefore also rolls the schema back to the older value. The next
  deploy of `main` runs `Migrator::maybe_upgrade()` again and re-applies every migration after
  that value. That is safe because migrations are idempotent and verified, but it is a deliberate
  step: expect the deploy to take longer and re-check the diagnostics afterwards.
- Never restore only the database against newer code, and never point newer code at an old
  database outside that migration path. The schema guard makes that mistake impossible for
  database-only restore even with `--force`; full restore requires the matching archived code or
  the documented explicit `--force` recovery exception.
- A point does not revert provider-side state. Google Calendar/Meet events, LiveKit rooms and
  Stripe objects created after the point still exist; reconcile them separately, exactly as the
  go-live purge runbook does.

### Post-restoration external-provider reconciliation

A restore returns Delnavazan's local database and files to the point's state; it does not roll back
external providers. After any restore, the operator must reconcile provider-authoritative state
read-only and **never replay payments, refunds, messages or calendar events** from the restored
copy:

1. **Stripe (payments/subscriptions/refunds/disputes):** compare the restored checkout, payment,
   refund, subscription, obligation and settlement records with the Stripe dashboard/export for the
   period after the point timestamp. Treat Stripe as the money authority for charges, refunds and
   disputes; do not re-charge, re-refund, resend payment links or replay webhooks. Record any
   provider event absent from the restored database for a controlled correction/operator review.
2. **Google Calendar/Meet:** list events changed or created after the point and compare with the
   restored lesson/class records. Do not recreate, resend or delete events automatically; reconcile
   missing/duplicate events through the normal audited platform paths or operator action after
   review.
3. **Meta/WhatsApp, SMS.ir and email:** review provider delivery logs for messages sent after the
   point; the restored database may show a reminder/notification as pending or unsent. Never resend
   or replay messages from the restored snapshot; suppress duplicate sends and reconcile delivery
   state from provider logs before any operator-authorised follow-up.
4. **Other integrations (LiveKit, recording storage, Google OAuth):** verify current provider
   resources/credentials fail closed until re-authorised; recording containment and notification
   cutover remain OFF unless separately approved. Do not replay provider mutations.
5. **Record evidence:** capture sanitized reconciliation counts, discrepancies, timestamps and the
   operator decision/audit reference; keep the restore point and pre-restore export until the
   reconciliation is signed off. Never print secrets or provider tokens in the record.

This reconciliation is documented for operator execution after a restore; the AI session does not
run production provider queries or mutations. See §8 for the database/code pairing rule and §9 for
non-goals.

## 9. Non-goals

- Not a replacement for the hosting provider's own backups or a disaster-recovery plan: a host
  loss takes the local points with it, which is why the encrypted off-site copy exists.
- No provider-side restore (Google, LiveKit, Stripe, Meta or SMS.ir).
- No deployment, migration, purge or data edit: the restore only puts back a known point.
- No automatic restore on a failed deploy. A failed deploy keeps its own guarded path in
  `deployment/README.md`; a human decides when a rollback point is the right answer.
- No unattended restore, no restore from CI, no restore token stored anywhere in the repository.
- No secrets in the scripts or in the repository: `rclone` configuration stays on the host,
  outside `public_html`, and the archives are treated as secret material.
- `wp-content/cache` is not preserved; it is rebuilt by WordPress.
