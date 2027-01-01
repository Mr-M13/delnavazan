# 56 — Deployment SSH Pre-Connect Connectivity Failure Investigation (2026-12-31)

**Date:** 2026-12-31
**Status:** Investigation and consolidated evidence record. Repeated pre-mutation SSH transport failures from GitHub-hosted runners to `cp119.hosting-cloud.net:22` remain an **unresolved infrastructure reliability concern**. No repository SSH security control was weakened, no automated retry loop was added to mutating workflows, and no production mutation occurred on failed attempts. The underlying external network/firewall cause cannot be determined from repository/GitHub-run logs alone and requires owner/hosting-provider evidence (O-5). Individual failure-notification issues were closed only as superseded by successful retries; systemic tracking is added as `ORP-INFRA-007` / `ORP-REM-052`.

## 1. Symptom and classification

- **Symptom:** GitHub Actions jobs on canonical `deploy-production.yml` and protected `diagnose-production-release.yml` fail at the first SSH/scp connect with `ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out` (and once `kex_exchange_identification: read: Connection reset by peer`), before any remote command runs. Deploy attempts exit 255 with `status=failed`, empty backup path and all smoke/maintenance/rollback steps skipped (pre-mutation); diagnostic attempts report `FAIL read-only production diagnostic SSH failed after 2 attempt(s) (exit 255)` with no host command executed.
- **Not authentication/key/host-key issue:** retries immediately succeed using the same pinned key, `StrictHostKeyChecking yes`, `BatchMode yes`, known-hosts pin and ConnectTimeout; no host-key mismatch, permission denied, or remote-script error occurred.
- **Not host-wide outage:** successful connections to the same host occurred between failures (e.g. on 2026-12-31: deploy fail 10:59:12→10:59:56, diagnostic success 11:00:59→11:01:45, deploy fail 11:02:09→11:02:54, deploy success 11:05:02→11:08:43; deploy fail 12:17:03→12:17:54, deploy success 12:19:48→12:23:35, diagnostic fail 12:24:12→12:25:13, diagnostic success 12:26:44→12:27:27).
- **Not local-Mac reachability:** from this Mac, TCP connect probes to `103.119.110.199:22` succeeded 5/5 in ~0.14–0.20s and returned banner `SSH-2.0-OpenSSH_9.9`; DNS resolves a single IPv4 A record (`103.119.110.199`, no alternate host observed).

## 2. Consolidated run evidence (2026-12-24 through 2026-12-31, UTC)

Source: GitHub Actions workflow-run API and failed-step logs for `deploy-production.yml`, `diagnose-production-release.yml`, `install-production-host-tooling.yml` (rolling window definition from record `40` §6; temp JSON snapshot saved during investigation).

| Workflow | Runs since 2026-12-24 | Success | SSH pre-connect timeout | Other |
|---|---:|---:|---:|---|
| `deploy-production.yml` | 53 | 36 (67.9%) | 12 (22.6%) + 1 connection-reset transport failure (1.9%) = **13 transport failures (24.5%)** | 2 smoke-edge HTTP403 failures (12-25 `51731193524`, 12-27 `52028821608`), 2 pre-deploy gate failures (12-27 `52053651544`, `52102273302`) |
| `diagnose-production-release.yml` | 64 | 47 (73.4%) | **17 (26.6%)** | 0 |
| `install-production-host-tooling.yml` | 4 | 3 | 0 | 1 cron-marker installer failure (`52929164612`, fixed by #1447; retry `52931161289` success) |

- **Combined since 2026-12-24:** 121 workflow runs, 30 transport pre-connect failures (29 timeouts + 1 reset) = 24.8% of runs; all deploy transport failures were pre-mutation and every canonical deploy was completed by a later successful re-dispatch.
- **Last-50 windows (same source):** deploy 50 runs: 34 success (68.0%), 11 SSH timeouts (22.0%, plus reset if in window); diagnostic 50 runs: 37 success (74.0%), 13 SSH timeouts (26.0%). These are materially worse than the earlier record-39/40 baseline (deploy 13.9%, diagnostic 20.5%), confirming a recurring/persistent reliability concern rather than a one-off.
- **Failures by date (timeouts + reset):** 2026-12-24: 10; 12-25: 1; 12-26: 3; 12-27: 2; 12-28: 5 (4 timeout + 1 reset); 12-31: 8 = 29 timeouts + 1 reset = **30 transport failures**.
- **Failure/distribution:** failures occur at all hours (00,02,03,04,06,08,10,11,12,13,14,15,17,19,20,23 UTC), so no single scheduled cron time explains them; 2026-12-31 had 8 failures interleaved with successes, and each run used a distinct ephemeral GitHub-hosted runner ID (`GitHub Actions 1000088xxx`), consistent with per-connection/egress or edge-admission behavior rather than one bad runner.
- **Retry behavior:** canonical deploys intentionally use one remote attempt; after a failure the session re-dispatched a fresh canonical workflow once the failure was confirmed pre-mutation. Successful retry gaps were typically ~83–357s (e.g. 2026-12-31: 52952334395 fail → 52952765349 fail → 52953166274 success; 52963063615 fail → 52963442985 success; diagnostic 52964067840 fail → 52964423044 success). No blind retry loop was added to a mutating workflow; the read-only diagnostic retains its single bounded pre-connect retry only.
- **Failure notifications:** #1453 (`52952334395`), #1454 (`52952765349`), #1457 (`52963063615`) closed only after documenting the successful retry runs (`52953166274`, `52963442985`) and confirming no mutation on the failed attempts; older historical failure issues remain as historical records.

## 3. Investigation findings and limits

- **What is proven:** the failures are real TCP/transport-level connect failures from GitHub-hosted runner egress to `103.119.110.199:22`, not application, credential, host-key or remote-command defects; they occur intermittently and randomly across runs while other connections to the same host succeed; retries succeed without any config/security change; the host is reachable from the local Mac network.
- **What cannot be proven from repository/GitHub run logs:** the exact upstream cause. GitHub logs do not expose each runner's egress IP, and the repository has no access to the hosting provider's firewall/IDS/sshd logs. Hypotheses consistent with the evidence are:
  1. Intermittent hosting-provider edge/firewall/brute-force/rate-limit protection selecting or dropping some new TCP/22 connections from GitHub/Azure egress ranges (CSF/LFD/fail2ban/IDS or upstream DDoS filtering), producing TCP connect timeouts and occasional reset at SSH banner.
  2. Per-connection network path loss/blackholing between some GitHub-hosted runner egress addresses and the hosting network.
  3. Shared-hosting SSH admission capacity/connection-limiting (`MaxStartups`/backlog/provider network) or upstream provider packet filtering.
  - A global GitHub Actions outage or host-wide sshd outage is not supported by interleaved successes and 5/5 local reachability; still require provider/status confirmation for exact timestamps.
- **No security weakening:** all 23 production SSH workflows keep `StrictHostKeyChecking yes`, pinned known-hosts/identity, `BatchMode yes`, ConnectTimeout 20, ServerAliveInterval 15/CountMax 3; no allowlisting of broad IP ranges, disabling of firewall/fail2ban, host-key relaxation, password auth, or automatic deploy retry loop was introduced.
- **Owner/hosting evidence required (O-5, read-only, no secrets):**
  - From hosting provider/DirectAdmin/network administrator: sanitized SSH/firewall/IDS/fail2ban/CSF/LFD logs for TCP port 22 covering 2026-12-24 13:00–2026-12-31 13:00 UTC with focus on the failing clusters and 2026-12-31 times (10:59, 11:02, 11:09, 11:11, 12:17, 12:24 UTC) and whether any rule rate-limited/blocked GitHub Actions egress ranges or temporarily dropped connections; sshd logs showing no auth attempt vs accepted connection for those timestamps; confirmation of current source-connection limits.
  - From GitHub support/status: confirmation of any GitHub-hosted runner egress network incident or egress filtering in the same windows; if available, runner egress IPs for the failed run IDs to correlate with host logs.
- **Recommended owner decision (not implemented):** after host evidence identifies the blocking layer, consider a narrowly-scoped provider-approved allowlist for GitHub egress ranges on port 22 (explicitly approved by Administrator; least privilege) or a provider-supported deployment path/self-hosted runner with fixed egress; do not whitelist broadly, disable protections, or add unrestricted retries. Keep manual canonical re-dispatch for mutating deploys until resolved.

## 4. Disposition

- Registered `ORP-INFRA-007` (P2 CONFIRMED_DEFECT external infrastructure reliability; root cause unverified, O-5 owner/hosting evidence required) with remediation `ORP-REM-052` IN_PROGRESS; record `40` §6/O-5 updated with this consolidated evidence and exact log requests. No finding closure/downgrade; O-1 hold, freeze, recording containment, notification cutover OFF and O-6/ORP-DEP-003 OPEN unchanged.


## Update — 2027-01-01 observability and first actual runner-IP evidence

PR #1477 merged the owner-approved non-mutating runner connectivity evidence step across all 24 production-SSH workflows (`deployment/qa/runner-connectivity-evidence.py`, offline contract wired into `PHP source contracts`). Two spaced read-only diagnostics after merge captured: (1) successful run `53120792066` at `2027-01-01T09:42:53.236Z` from runner IPv4 `4.155.199.81` to `103.119.110.199:22` (DNS 62 ms, TCP/22 SSH-2 probe 323 ms, `ok`); (2) failed run `53122137408` at `2027-01-01T09:55:10.987Z` from runner IPv4 `3.41.210.70` to the same destination (DNS 23 ms, TCP/22 probe timed out 5002 ms `confirmed_pre_connect`, both SSH attempts timed out exit 255). Historical runs before PR #1477 still lack recoverable runner IPs and GitHub `/meta` ranges are not substituted. See record `63` and the provider-ready follow-up prepared for DreamIT Host; ORP-INFRA-007 / ORP-REM-052 remain OPEN pending provider resolution/acceptance.
