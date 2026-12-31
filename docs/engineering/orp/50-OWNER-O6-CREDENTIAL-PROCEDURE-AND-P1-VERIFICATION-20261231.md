# 50 — Owner-Only O-6 Credential Handoff Procedure and P1 Verification Update

**Date:** 2026-12-31
**Status:** Procedure and source/test verification evidence recorded; no production mutation, no deployment, no additional spend. **O-6 and ORP-DEP-003 remain OPEN/unwaived**; recovery readiness remains **UNVERIFIED**; feature freeze, recording containment, notification cutover OFF and O-1 technical safety hold remain active. No rclone credential was requested, supplied, read or handled by the AI session.

## 1. Owner-only O-6 credential handoff procedure

The concise owner-only procedure is recorded in `docs/BACKUP-ROLLBACK-RUNBOOK.md` §7 under
"Owner-only credential handoff for the isolated O-6 restore rehearsal". Its mandatory controls:

- **No secrets in AI or repositories:** rclone OAuth tokens, crypt password and salt never appear in OpenCode prompts/chat, AI-run shell commands, repository files, logs, diagnostic artifacts, shared/synced folders or the production host.
- **Owner-only staging:** the owner uses their own Terminal to copy only **encrypted ciphertext** from the existing encrypted Google Drive point to the isolated VM via the local Lima/SSH transfer path, using a temporary mode-`0600` gdrive-only config on the Mac and no shared mount; the Mac staging copy/config/cache are removed and verified gone before handoff.
- **Decrypt only inside the isolated VM:** the owner enters the crypt password and salt at rclone's hidden interactive prompts inside a fresh owner-only VM console (temporary `0700`/`0600` config pointing at staged ciphertext, exact original crypt settings), decrypts only the chosen point to a `0700` staged path, verifies the five required files and sidecar hashes, then deletes the temporary config/cache and confirms absence before notifying the authorised OpenCode session with the point name and path only.
- **Authorised rehearsal boundaries:** the session verifies no credential file exists in the VM/staging path and verifies manifest/sidecar/hash/build/schema identity before running the isolated restore with fresh isolated DB config, fresh salts, `--allow-alt-root`, `--config-override` and loopback smoke; no production DB connection or live provider call; RTO/RPO measured from sanitized timestamps; VM, disks, snapshots, staged/decrypted copies and temp configs destroyed with verified sanitized cleanup evidence. Flash-storage caveat: physical block erasure is not guaranteed; disposable VM disk/snapshot destruction is the containment boundary.
- **Authorization gate:** this record prepares the procedure only. Actual execution requires explicit Administrator authorization and the owner's separate credential entry; O-6/ORP-DEP-003 closure remains pending actual restoration evidence and formal acceptance.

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
