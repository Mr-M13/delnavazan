# 50 — Owner-Only O-6 Credential Handoff Procedure and P1 Verification Update

**Date:** 2026-12-31
**Status:** Procedure and source/test verification evidence recorded; no production mutation, no deployment, no additional spend. **O-6 and ORP-DEP-003 remain OPEN/unwaived**; recovery readiness remains **UNVERIFIED**; feature freeze, recording containment, notification cutover OFF and O-1 technical safety hold remain active. No rclone credential was requested, supplied, read or handled by the AI session.

## 1. Owner-only O-6 credential handoff procedure

The concise owner-only procedure is recorded in `docs/BACKUP-ROLLBACK-RUNBOOK.md` §7 under
"Owner-only credential handoff for the isolated O-6 restore rehearsal" (related records: `22`,
`47`, `48`, `49`). Its mandatory controls:

- **Explicit authorization gate:** do not execute the procedure until the Administrator records explicit authorization for the O-6 rehearsal; this record prepares the procedure only. Actual execution requires the owner's separate credential entry.
- **No secrets in AI or repositories:** rclone OAuth tokens, crypt password and salt never appear in OpenCode prompts/chat, AI-run shell commands, repository files, logs, diagnostic artifacts, shared/synced folders or the production host.
- **Owner-only ciphertext staging with read-only scope:** the owner uses their own Terminal with a temporary mode-`0600` gdrive-only config (`--config <temp>/rclone.conf`, `scope = drive.readonly`, interactive OAuth, default config untouched) to copy the **entire raw ciphertext tree** beneath the production crypt remote's configured underlying `remote` base into a private `0700` Mac staging directory, then transfers it as `/staging/cipher` into the isolated VM via the local Lima/SSH transfer path (no shared mount). Copying the raw parent tree avoids needing crypt credentials on the Mac to map opaque encrypted directory names. The entire Mac temp directory (ciphertext copy, config, cache) is deleted and verified gone before handoff.
- **Owner selects/decrypts inside the isolated VM only:** in a VM console (`limactl shell <vm>`), temporary config directory `$HOME/.config/rclone-o6` (`0700`) and config (`0600`) are used via `--config`; a local crypt remote points at `/staging/cipher` with exact original crypt settings; the owner enters crypt password/salt only at hidden interactive prompts (or under `stty -echo` / `stty echo`), lists the crypt-relative backup path, selects exactly `POINT_UTC` and decrypts only that point to `/srv/dzn-isolated/backups/points/<POINT_UTC>`. The five required files are present and both sidecars verify with `sha256sum -c` from inside that point directory. The temporary config/cache paths are deleted, verified absent, console scrollback cleared, and only the point name/path are given to the authorised session.
- **Authorised rehearsal boundaries:** the owner names exact deleted temp paths; the session checks existence/metadata only (never contents) that `$HOME/.config/rclone-o6`, `$HOME/.config/rclone`, `$HOME/.cache/rclone` and staging credential paths are absent inside the VM, verifies staged manifest/sidecars/hashes/build/schema, then runs the isolated restore with `DZN_BACKUP_ROOT=/srv/dzn-isolated/backups`, `DZN_BACKUP_WP_ROOT=/srv/dzn-isolated/site/public_html`, fresh isolated DB config/salts, `--allow-alt-root`, `--config-override /srv/dzn-isolated/site/isolated-wp-config.php` and loopback smoke (§6), measuring RTO/RPO from sanitized timestamps. No production DB connection or live provider call; VM, disks, snapshots, `/staging/cipher`, staged/decrypted copies and temp configs destroyed with verified sanitized cleanup evidence. Flash-storage caveat: physical block erasure is not guaranteed; disposable VM disk/snapshot destruction is the containment boundary.

## 2. P1 verification update — ORP-SEC-001 and ORP-SEC-002

The 2026-12-31 verification pass found that both P1 findings remain **OPEN/unwaived** but the earlier "no corrective merged" evidence wording was stale. Verified on current `origin/main` `5d91c51c` and deployed production baseline `main-b509dbf155e5`:

| Finding | Verified merged/deployed corrective (ancestor of `b509dbf155e5`) | Native check evidence (2026-12-31; native macOS PHP 8.3.35, not container parity) | Remaining closure gates |
|---|---|---|---|
| **ORP-SEC-001** (Support View action-name exemption bypass) | PR #1350 merged `4dcd9810ce8e84a324d8673e60b52c1c1e53caf8` (commit `c5caaf19`) scopes exemption to exact POST `admin-post.php` command; further guard hardening PR #1351 `0b09016f` and PR #1378 `b0059482` (`3fcec6cf`) | `php platform/tests/support-view-contract.php` PASS; `php platform/tests/support-view-unit.php` PASS — covers exemption only on exact POST admin-post route, unrelated action/route refusal, admin-post GET refusal, GET+POST method override refusal, read-only/full-access boundaries | Real WordPress HTTP request/guard matrix across routes/methods/action collisions and full-access mode; formal/cross-model review; finding remains **OPEN/unwaived** |
| **ORP-SEC-002** (expired/absent Support View context and switch-cookie containment/recovery) | PR #1351 merged `0b09016f` (commits `002493c8`, `e394ccaa`, `e9ffd18a`) contains stale target sessions and requires server-side evidence; PR #1378 merged `b0059482` (commits `c6988add`, `e93a3919`, `3fcec6cf`) binds target session durably, fails closed on audit/store errors and preserves deny barrier | Same native checks PASS — cover missing/expired transient context, deleted/expired switch cookie, cookie-only recovery refusal, target session/token destruction, unrelated user preservation, durable deny marker cleanup, revocation-failure containment, Exit/grace recovery paths | Real WordPress cookie/session/transient expiry/Exit/recovery HTTP runtime matrix; formal/cross-model review; finding remains **OPEN/unwaived** |

Corrections applied to the programme registers in this change: `08-AUDIT-FINDINGS.md` rows
ORP-SEC-001/002 now record the merged/deployed corrective and remaining runtime/formal gates;
`37-PHASE2-AUDIT-COVERAGE-REGISTER-20261226.md` §9.2 rows updated accordingly;
`06-BUSINESS-INVARIANTS.md` INV-020 evidence updated with the passing unit/contract checks while
remaining **Draft / partial evidence** (not counted as independently verified; invariant totals
remain 0/30).

## 3. Disposition

- No ORP finding is closed, waived or downgraded by this record; O-6/ORP-DEP-003 remain OPEN/unwaived; P1 ledger remains 22 OPEN P1 findings.
- No production redeploy is needed (docs/evidence only); production continues to serve `main-b509dbf155e5`, schema 66, maintenance inactive.
- Mandatory GPT-6.2 consolidated cross-model review of temporary-substitution approvals remains pending in record `22` §6.
