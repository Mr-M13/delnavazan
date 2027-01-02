# 64 — DreamIT Host Connection Inventory and Observed Runner Evidence (2027-01-01)

**Purpose:** owner-forwardable, sanitized connection inventory and observed runner-IP evidence for DreamIT Host's technical infrastructure investigation (`ORP-INFRA-007` / `ORP-REM-052`). No secrets, keys, customer data or raw SSH output are included. Findings remain OPEN.

## 1. Observed actual runner IP comparison

Public runner egress addresses are observed through the non-mutating `RUNNER_CONNECTIVITY_EVIDENCE` step merged in PR #1477 (all 24 production-SSH workflows). Each sample records the actual runner public IPv4/IPv6 at execution time, UTC timestamps, run/attempt id, target DNS, and one separate unauthenticated TCP/22 banner probe.

| Outcome | Run / UTC | Runner public IPv4 | Target and result |
|---|---|---|---|
| **Failed** read-only diagnostic `53122137408` | `2027-01-01T09:55:10.987Z`–`09:56:01.252Z` | **`3.41.210.70`** | `cp119.hosting-cloud.net` → `103.119.110.199:22`; DNS 23 ms; TCP/22 probe timed out after 5002 ms (`connect_timeout`, `confirmed_pre_connect`); both diagnostic SSH attempts timed out (`exit 255`). Read-only; no mutation. |
| **Successful** read-only diagnostic `53120792066` | `2027-01-01T09:42:53.236Z`–`09:42:53.734Z` | **`4.155.199.81`** | DNS 62 ms; TCP/22 probe received SSH-2 banner in 323 ms (`ok_ssh2_banner`, `ok`); diagnostic SSH succeeded. |
| **Successful passive sample** read-only diagnostic `53130740014` (necessary Finance/Nima evidence run; not connectivity sampling) | `2027-01-01T11:16:37.552Z`–`11:16:38.096Z` | **`52.157.32.193`** | DNS 140 ms; TCP/22 probe received SSH-2 banner in 287 ms (`ok_ssh2_banner`, `ok`); diagnostic SSH succeeded. |

IPv6 was unavailable on these GitHub-hosted runners (`discovery_request_failed`); proxy environment absent. GitHub-hosted runner pools are ephemeral/shared, so these are actual observed addresses at those execution times, not a claim that one address explains every historical failure.

**Historical limitation:** GitHub Actions standard logs/API metadata/artifacts do not retain hosted-runner public egress IPs. Historical failed/successful runs before PR #1477 (including `53089721990`, `53089897543`, `53092013917`, `53099026800`, `53104654015`, `53106873819`, `53102925736`, `53118614187`) have no recoverable runner source IP. GitHub `/meta` `actions` CIDRs are published pool ranges, not actual runner IPs, and must not be substituted. Available historical facts remain exact UTC timestamps, run/job/attempt IDs, destination `103.119.110.199:22`, sanitized timeout errors, and empty-backup/no-mutation records.

**Sampling posture:** while DreamIT Host investigates, no connectivity-only diagnostic sampling is being dispatched and no mutating provisioning workflow is used as a connectivity test. Future samples will be collected passively during necessary authorised workflows. The earlier PR #1477 authoritative reviewed/CI-tested exact head is `45421aa64811d17738b52672ac159b71efa6c8f3` (CI `53119309308` 27/27; merged `1d2b89973ecb885a238025a6418539714ba2408c`); this exact SHA is preserved in records `63` and `PROGRAMME-STATUS.md`.

## 2. Connection inventory per production-SSH workflow

No workflow uses `rsync`; no SSH connection reuse/`ControlMaster` multiplexing is configured; connections within a job are sequential with maximum one concurrent connection. All mutating workflows use a single remote attempt (no automatic retry). Each instrumented job now runs one additional sequential non-authenticated TCP/22 probe plus two bounded HTTPS public-IP lookups before its SSH operation (PR #1477).

| Workflow | Existing SSH/SCP connections per run (excluding new probe) | Maximum concurrency | Retry policy |
|---|---:|---:|---|
| `deploy-production.yml` | 2 normal (1 `scp` + 1 `ssh`); failure path up to 4–5 sequential (maintenance/rollback/fail-closed SSH) | 1 | single remote attempt; no automatic retry |
| `diagnose-production-release.yml` | 1 per attempt | 1 | max 2 SSH attempts only after confirmed pre-connect failure, 5s bounded retry |
| `diagnose-intro-preflight.yml` | 1 | 1 | single attempt |
| `diagnose-post-intro-enrolment.yml` | 1 | 1 | single attempt |
| `diagnose-production-google-oauth.yml` | 1 | 1 | single attempt |
| `diagnose-production-static-serving.yml` | 1 | 1 | single attempt |
| `provision-production-reschedule-actors.yml` | 1 | 1 | single attempt; mutating |
| `provision-production-legal-pages.yml` | 1 | 1 | single attempt; mutating |
| `provision-production-projection-worker.yml` | 1 | 1 | single attempt; mutating |
| `dispatch-production-calendar-projections.yml` | 1 | 1 | single attempt; mutating |
| `recover-production-calendar-job.yml` | 1 | 1 | single attempt; mutating |
| `deactivate-production-maintenance.yml` | 1 | 1 | single attempt; availability-only mutation |
| `recover-sms-provider-error-114.yml` | 1 (mode-exclusive step) | 1 | single attempt; mutating modes |
| `install-production-host-tooling.yml` | up to 11 sequential (dirs 1 + 4 scripts × upload/install + cron 1 + first backup point 1) | 1 | single attempt per command |
| `publish-articles.yml` | up to 8 sequential (workdir + 2 files × upload/check + verify/backup + processor + pull result) | 1 | single attempt per command |
| `delete-test-student.yml` | 1 report; 2 sequential for execute | 1 | single attempt per command |
| `enr11-course-repair.yml` | 1 report; 2 sequential for execute | 1 | single attempt per command |
| `purge-production-test-data.yml` | up to 2 report (marker + report); 3 sequential for execute | 1 | single attempt per command |
| `reconcile-duplicate-students.yml` | 1 report; 2 sequential for execute | 1 | single attempt per command |
| `record-intro-continuation-override.yml` | 1 report; 2 sequential for execute | 1 | single attempt per command |
| `remove-introductory-enrolment.yml` | 1 report; 2 sequential for execute | 1 | single attempt per command |
| `remove-stray-canonical-lessons.yml` | 1 report; 2 sequential for execute | 1 | single attempt per command |
| `retire-imported-enrolment.yml` | 1 report; 2 sequential for execute | 1 | single attempt per command |
| `reverse-intro-no-show.yml` | 1 report; 2 sequential for execute | 1 | single attempt per command |

**Concurrency between workflows:** some deploy/corrective/provisioning workflows share the non-cancelling `delnavazan-production-deploy` concurrency group; several diagnostics/other workflows use separate groups and can overlap across workflows. No workflow job opens concurrent SSH connections.

## 4. 2027-01-01 canonical deployment blocker — three failed pre-connect attempts (update 2027-01-02)

The pending release of merged PR #1484 (main `100e24eab71fa9ff3b574cda4fc284d748f55493`, migration 104 / Schema 67) was attempted three times through the canonical guarded `deploy-production.yml` workflow from `main`. All three attempt steps failed before TCP establishment/authentication with SSH `Connection timed out` after `ConnectTimeout 20` and `scp: Connection closed`, exit 255. `source-gate` passed in each run; no remote command or production mutation occurred and no backup/deployment record was produced. Production remains on the previous successfully deployed `main-a18f8ec88f57` / schema 66.

| Run / UTC creation | Deploy SSH timeout UTC | Observed runner public IPv4 | Connectivity evidence / probe UTC | Result |
|---|---|---|---|---|
| `53157932039` · `2027-01-01T15:20:52Z` | `15:21:52.978Z` | `3.41.210.122` | captured `15:21:25.856Z`–`15:21:30.923Z`; probe started `15:21:25.918Z`, finished `15:21:30.923Z`, 5005 ms `connect_timeout`, `confirmed_pre_connect` | FAIL exit 255; no mutation |
| `53158125079` · `2027-01-01T15:22:29Z` | `15:23:29.501Z` | `3.42.157.25` | captured `15:23:02.096Z`–`15:23:07.241Z`; probe started `15:23:02.236Z`, finished `15:23:07.240Z`, 5004 ms `connect_timeout`, `confirmed_pre_connect` | FAIL exit 255; no mutation |
| `53158322580` · `2027-01-01T15:24:09Z` | `15:25:06.257Z` | `3.42.157.138` | captured `15:24:38.757Z`–`15:24:43.912Z`; probe started `15:24:38.907Z`, finished `15:24:43.912Z`, 5005 ms `connect_timeout`, `confirmed_pre_connect` | FAIL exit 255; no mutation |

All three samples resolved `cp119.hosting-cloud.net` to `103.119.110.199` (IPv4; DNS 13–21 ms), IPv6 discovery unavailable, proxy environment absent. Exact failure text in each deploy log: `ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out` / `scp: Connection closed`.

### Provider-confirmed root cause (2027-01-02 update)

DreamIT Host confirmed the root cause through server-side firewall and SSH logs (record [`69`](69-UBUNTU-SLIM-RUNNER-MIGRATION-20270102.md)):

- Runner IP **`3.41.210.70`** reached `cp119` but was **dropped by the firewall at 09:56:00 UTC on 1 January 2027** because it was individually blocklisted.
- Runner IP **`4.155.199.81`** reached SSH at 09:42:53 UTC and successfully authenticated at 09:42:55 UTC.
- The provider found no evidence connecting the blocked address's previous abusive activity to Delnavazan.
- Approximately half of GitHub's published AWS runner addresses are reportedly blocklisted, compared with approximately 0.02% of its other runner addresses (predominantly Azure).
- The provider recommends `ubuntu-slim` for SSH-related jobs, retaining public-IP evidence collection and existing SSH security controls. The provider no longer requires the connection-count inventory.

**Classification:** the correlated incident root cause is **provider-confirmed firewall blocklisting of the GitHub AWS-hosted runner IP**, replacing the earlier observation-only source-address pattern below. This does not claim every historical transport failure has been individually attributed (pre-PR #1477 runs lack recoverable runner public IPs). Broad allowlisting of GitHub `/meta` CIDRs or disabling provider protections remains unacceptable.

Historical observations preserved: pre-connect failures include runner addresses `3.41.210.122` (15:21Z), `3.42.157.25` (15:23Z), `3.42.157.138` (15:24Z), `3.41.210.70` (09:55Z), `3.42.157.175` (13:46Z) and `20.64.67.80` (13:46Z); successful observed connections include `4.155.199.81` (09:42Z) and `52.157.32.193` (11:16Z).

- **Mitigation status:** owner-approved narrow runner migration under ORP-INFRA-007 (record `69`) implements protected read-only diagnostics on `ubuntu-slim` first, followed by a five-run validation gate and then compatible production-SSH jobs. No fourth deployment attempt is dispatched until the deployment runner is reviewed, CI-tested and operationally validated. Do not dispatch connectivity-only sampling; collect samples passively only during necessary authorised workflows.

## 5. Forwardable owner message

A concise copy-paste message with the three observed samples and the grouped connection counts is preserved at `.opencode/DREAMIT-HOST-FORWARD-MESSAGE-20270101.md` (owner artifact; not committed). This record is the durable sanitized evidence reference.
