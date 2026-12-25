# Delnavazan Recorder / Archive Infrastructure

Four boundaries:

1. WordPress control plane (canonical lesson/consent authority, outbox, callback reconciliation).
2. `recorder-archiver` on OVH (Egress, private storage, verification, resumable transfer, deletion).
3. Pi archive (Tailscale-only, restricted account, dedicated root).
4. `playback-gateway` on OVH (short-lived grant validation, Range streaming, limits, audit).

## Host layout

```text
/srv/delnavazan-recordings/            0700  private media root
  tmp/<recording_uid>/<version>/       0700  Egress temporary output
  ready/<recording_uid>/<version>/     0700  verified source (same filesystem as tmp)
  recorder.sqlite                      0600  only when SQLite WAL is explicitly selected
/mnt/mbox/DelnavazanRecordings/        0700  dedicated archive root
  <lesson_uid>/<recording_uid>/<content_version>/<sha256>.mp4
  ...manifest.json                      immutable metadata manifest (written by archive tooling)
/mnt/mbox/.delnavazan-mount            0600  mount identity marker
/usr/local/lib/delnavazan/pi-archive-shell.py 0755  root-owned forced-command helper
/home/delnavazan-archive/.dzn-archive-shell.log 0600  operation labels only (no commands/payloads)
/etc/delnavazan/*.env                  0600  secrets, never web-readable
```

`tmp` and `ready` must be on the same filesystem. Finalisation is an atomic rename, file fsync and
parent-directory fsync. New jobs are refused below the configured absolute/percentage thresholds.

## Deploy checklist (staging only)

```bash
# 1. Install PostgreSQL (production requirement) or explicitly justify SQLite WAL.
# 2. Create the restricted archive account and verify the Pi mount.
#    Provide the archive public key at /home/delnavazan-archive/.ssh/authorized_keys.pub
#    or via DZN_ARCHIVE_SSH_PUBLIC_KEY. The script installs pi-archive-shell.py, writes the
#    forced-command authorized_keys entry (removing any retired rrsync line), and creates the
#    mode-0600 redacted operation log.
sudo services/infra/mbox-provision.sh
sudo services/infra/verify-mbox-mount.sh
# Validate an existing authorized_keys without changing host state:
sudo services/infra/mbox-provision.sh --validate-authorized-keys /home/delnavazan-archive/.ssh/authorized_keys
# Root-run directory/log/pubkey/authorized_keys/marker operations use the no-follow helper
# pi-archive-provision.py; symlinks, dangling symlinks and non-regular targets fail closed before
# any read or metadata change. The redacted operation log is append-only and operator-rotatable.

# 3. Install secrets with mode 0600 and owned by the service account.
install -m 0600 services/infra/recorder.env.example /etc/delnavazan/recorder.env
install -m 0600 services/infra/playback.env.example /etc/delnavazan/playback.env
# Replace every REPLACE_* value. Use different secrets for service callbacks, archive confirmation
# and playback grants.

# 4. Apply the service schema and start the worker, loopback router and playback services.
/usr/bin/php /opt/delnavazan-recorder/bin/recorder.php migrate
systemctl enable --now delnavazan-recorder.service delnavazan-recorder-router.service delnavazan-playback.service

# 5. Bind only to loopback/Tailscale as documented. Never add a Caddy/WordPress alias for either media root.
ss -lntp | grep -E '8091|8092'

# 6. Read-only host service inventory evidence (operator/WP-M1; do not open writable shells):
systemctl show -p LoadState,UnitFileState,ActiveState,SubState,Restart delnavazan-recorder.service delnavazan-recorder-router.service delnavazan-playback.service
```

## Pi mount identity

The recorder and gateway both require `/mnt/mbox/.delnavazan-mount` and a non-root mount source.
If the mount disappears they return a temporary-unavailability condition; they never write to the
Pi root filesystem and never restore a deleted VPS copy.

## Transfer sequence

1. Verified `ready` asset.
2. Mount identity + Tailscale connectivity.
3. rsync over restricted SSH through the installed `pi-archive-shell.py` forced command to a
   recording-specific `.part` file.
4. Resume safely with `--append-verify`.
5. Destination size + SHA-256.
6. `sync` file and parent directory.
7. Atomic rename to `<sha256>.mp4`.
8. Signed confirmation with source/destination size and digest, node identity, object key, receipt.
9. Persist on OVH and WordPress.
10. Queue VPS deletion.

An SSH/rsync exit code alone is not proof. A different existing object is quarantined and never
overwritten. Offline archive keeps the complete VPS copy and the queue entry.

## Deletion sequence

Deletion is derived only from the database identity:

```text
<srv-root>/ready/<recording_uid>/<content_version>/<sha256>.mp4
```

The worker re-verifies archive confirmation, legal hold, destination digest, source device/inode,
size and digest; rejects symlinks/traversal; opens the trusted directory, unlinks the basename,
flushes the directory and appends a receipt. Request-provided paths are ignored by design.

## Playback

WordPress issues a ≤300-second keyed grant bound to one principal, one recording/content version,
the gateway audience, issuer, not-before, expiry and jti. The gateway exchanges the fragment grant
for an opaque short-lived stream ticket, then serves `HEAD`/`GET` with byte ranges from the private
mount. It enforces global/user concurrency and optional bandwidth limits and logs
allow/refuse/start/complete/abort. There is no permanent public recording URL.

## Resource gate

```bash
sudo services/infra/resource-measure.sh --label baseline --seconds 120
sudo services/infra/resource-measure.sh --label live --seconds 120
```

Capture must remain disabled until a staging load test with one active two-person lesson measures
CPU steal, PSI/memory pressure, OOM events, disk latency, packet loss/RTT/jitter and media quality.
Default recommendation is a separate Egress worker; do not co-locate Egress on the 2-vCPU/4-GB VPS
without proven headroom.

## Tailscale / Pi

Apply only the reviewed ACL in `tailscale-acl.example.hujson` when Tailscale is available. The
supported staging fallback is a Pi-initiated reverse SSH tunnel to OVH loopback with a restricted
archive account (forced rsync/verify/commit/delete operations), a restricted playback account
(chrooted read-only SFTP) and read-only SSHFS. No public SSH/SMB/NFS/storage port, no home-router
port forwarding, no general Orchestra credential. Playback mounts the archive through a read-only
restricted identity; Pi is never exposed through Caddy or WordPress.

## Monitoring and emergency stop

WordPress Settings → Recordings shows recording/finalising/transfer/retry/verification/archive/
deletion states, consent blocks and storage warnings, plus retry/reconcile/legal-hold operations.
The recorder health callback carries storage free bytes/percent, archive mount identity/availability,
secure transport state, oldest queue age, Egress CPU/RAM, per-state queue depth and the emergency-stop
state. Prometheus text metrics are served at:

- recorder template/health router (`delnavazan-recorder-router.service`, fixed unit loopback
  `127.0.0.1:8091`): `http://127.0.0.1:8091/metrics`
- playback gateway: `http://127.0.0.1:8092/metrics`

The WordPress emergency stop is durable, refuses new capture and queues stops for active recordings.
Set `DZN_RECORDER_EMERGENCY_STOP_FILE=/run/delnavazan-recorder/emergency-stop` and create that file
for a host-local hard stop that works even when WordPress is unreachable.

## Deletion reconciliation

Queue claims return the post-claim CAS version, so a successful transfer/deletion cannot be left
`leased` by an off-by-one version update. If a worker crashes after unlinking the VPS copy, the
deletion job reconciles to `completed` only when durable evidence already proves deletion
(`delete_archive`, WordPress `archived_vps_deleted`, or a `source_deleted` outbox event). Any other
missing source fails closed and stays retryable.

## Rollback

1. Disable the staging capture constant/cohort and stop the recorder unit.
2. Leave all recording evidence, outbox rows, archive confirmations and media in place.
3. Do not delete VPS or Pi media; do not revoke shared credentials.
4. Revert the plugin/migration only through the normal additive migration rollback policy; never
   drop audit tables.
5. Playback can be disabled independently by rotating the playback key (which invalidates all
   outstanding grants) without touching archive data.
