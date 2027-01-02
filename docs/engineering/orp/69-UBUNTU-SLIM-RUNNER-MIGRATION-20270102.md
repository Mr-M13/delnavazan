# 69 — ORP-INFRA-007 Provider-Confirmed Root Cause and ubuntu-slim Runner Migration (2027-01-02)

**Authority:** DZN-ORP-001 owner directive 2027-01-02; AGENTS.md v3.2. **No production mutation was performed by this record or its implementation PR.** ORP-INFRA-007 / ORP-REM-052 remains **OPEN** pending mitigation and operational verification.

## 1. Provider-confirmed root cause (correlated incident)

DreamIT Host confirmed through server-side firewall and SSH logs:

- Runner IP **`3.41.210.70`** reached `cp119.hosting-cloud.net` and was **dropped by the provider firewall at 09:56:00 UTC on 1 January 2027** because that address was **individually blocklisted**.
- Runner IP **`4.155.199.81`** reached SSH at **09:42:53 UTC** and successfully authenticated at **09:42:55 UTC**.
- The provider found no evidence connecting the blocked address's previous abusive activity to Delnavazan.
- Approximately half of GitHub's published AWS runner addresses are reportedly blocklisted, compared with approximately 0.02% of its other runner addresses (predominantly Azure).
- The provider recommends **`ubuntu-slim`** for SSH-related jobs, retaining public-IP evidence collection and existing SSH security controls.
- The provider no longer requires the connection-count inventory.

**Classification change:** the correlated incident root cause is now **provider-confirmed firewall blocklisting of the GitHub AWS-hosted runner IP**, replacing the earlier suspected source-address filtering classification in record `64` §4. This does **not** claim that every historical transport failure has been individually attributed: runs before PR #1477 have no recoverable runner public IP, and the provider's confirmation correlates the specific observed firewall-blocked address and timestamp. **ORP-INFRA-007 remains OPEN** until the mitigation is implemented, validated and shown to reduce failures operationally.

## 2. ubuntu-slim compatibility baseline

GitHub `ubuntu-slim` (image from `actions/runner-images`, checked 2027-01-02):

- **Capacity/limits:** 1 CPU, 5 GB RAM, unprivileged container environment, **hard 15-minute job limit**.
- **Available tooling verified from the image definition:** Ubuntu 24.04, Bash, Git, Python 3.12, Node.js 24, jq 1.7, curl, OpenSSH client (`ssh`, `ssh-keygen`), `tar`, `base64`, `grep`, `sed`, `awk`, coreutils/`install`/`mktemp`, `rsync`, `shellcheck`.
- **Not available:** **PHP** (no PHP package in the slim image) and no local Docker daemon (Docker client is present but the runner is container-based/unprivileged). JavaScript actions (`actions/checkout`, `actions/upload-artifact`) are supported.
- **Tooling consequence:** all 24 production-SSH jobs themselves perform only lightweight transport orchestration (bash, git, python3, jq, curl, ssh/scp, tar/base64, coreutils). Heavy packaging, database work, migrations, backups, smoke tests and application execution already run either on the host over SSH or in the separate `pr-runtime-gate` heavy jobs (which remain on `ubuntu-24.04`). However, **19 of 24 production-SSH workflows run an offline source contract in their validation step that invokes local PHP** (`php -l` or PHP unit probes). Those workflows cannot move their SSH job to `ubuntu-slim` by changing only the runner label; they need the existing offline PHP contract kept in a bounded `ubuntu-24.04` validation job (or an equivalent reviewed separation) while the `ubuntu-slim` job retains source/exact-revision and SSH controls. The five PHP-free workflows are `deactivate-production-maintenance`, `deploy-production`, `diagnose-production-google-oauth`, `diagnose-production-static-serving` and `reconcile-duplicate-students`.

## 3. All 24 production-SSH workflows — exact SSH/SCP/rsync jobs and compatibility assessment

Every job below is the workflow's sole SSH/SCP/rsync job unless noted. Non-SSH jobs (`deploy-production/source-gate`, `install-production-host-tooling/verify`, `publish-articles/verify`) remain on `ubuntu-24.04`. No production workflow uses `rsync`; every job uses at most one concurrent SSH/SCP connection (some jobs make multiple sequential calls, as detailed in record `64` §2 and the table). Observed durations are job wall-clock from GitHub API for the last ≤10 completed workflow runs sampled on 2027-01-02 (`success max / any max`, seconds); they are observations, not worst-case bounds.

### 3a. Protected read-only diagnostic workflows (Phase 1 migration)

| Workflow | SSH job | Connection profile | Observed duration (s, success/any) | Local runner needs / validation | Disposition |
|---|---|---|---|---:|---|
| `diagnose-intro-preflight.yml` | `diagnose` | 1 SSH call; wrapper uploads payload to `mktemp`, WP-CLI eval-file read-only | 20 / 146 | bash, git, python3, jq, curl, ssh, tar, base64; offline contract needs **PHP** | **Migrate `diagnose` to `ubuntu-slim`**; contract retained in `validate` job on `ubuntu-24.04`; slim job keeps exact source/target validation, `bash -n`, connectivity/SSH/artifact controls |
| `diagnose-post-intro-enrolment.yml` | `diagnose` | 1 SSH call; WP-CLI read-only report to artifact | 14 / 147 | same as above; offline contract needs **PHP** | **Migrate `diagnose` to `ubuntu-slim`**; contract in `validate` job on `ubuntu-24.04` |
| `diagnose-production-google-oauth.yml` | `diagnose` | 1 SSH call; read-only WP eval; pre-existing pipe-to-`tee` to runner temp file and sanitized Actions log; artifact upload (no explicit `retention-days`, default retention) | 14 / 14 | PHP-free offline contract (`bash`/`grep` only); local pipefail/`tee` | **Migrate `diagnose` to `ubuntu-slim`**; single slim job retains full validation/controls and pre-existing tee/default retention |
| `diagnose-production-release.yml` | `diagnose` | 1 read-only SSH invocation (bounded: max 2 attempts only for recognised pre-connect failure) + backup/release metadata SELECT probes; pre-existing pipe-to-`tee` to runner temp file and sanitized Actions log; artifact upload (no explicit `retention-days`, default retention) | 43 / 64 | python3, curl, ssh, base64, mktemp; offline contract + PHP unit needs **PHP** | **Migrate `diagnose` to `ubuntu-slim`**; contract in `validate` job on `ubuntu-24.04`; slim job retains exact-main validation, `bash -n`, connectivity probe, pinned SSH and pre-existing tee/default retention |
| `diagnose-production-static-serving.yml` | `diagnose` | 1 SSH call; read-only path/URL metadata only | — / 13 (all sampled runs failed validation) | `bash -n` plus local public HTTPS `curl` checks; PHP-free | **Migrate `diagnose` to `ubuntu-slim`**; single slim job retains validation/controls |

All five Phase 1 slim jobs keep: `environment: production`; workflow-dispatch-only main restriction; exact `commit_sha`/`source_sha` validation; SSH key authentication; `StrictHostKeyChecking yes`, `BatchMode yes`, `ConnectTimeout 20`, `ServerAliveInterval 15`, `ServerAliveCountMax 3`; sanitised `RUNNER_CONNECTIVITY_EVIDENCE` step before SSH; read-only commands; artifact upload with explicit retention for `intro-preflight` (30 days), `post-intro-enrolment` (30 days) and `static-serving` (7 days), and the **pre-existing** default retention for `google-oauth` and `production-release`; artifact-only output with no `| tee` for `intro-preflight`, `post-intro-enrolment` and `static-serving`, while `google-oauth` and `production-release` retain their **pre-existing** `| tee` sending sanitized diagnostic output to both the runner temp file/artifact and the Actions log (no new log-tee behavior was added by this PR); no confirm token, attestation secret or mutation guard bypass; `timeout-minutes` ≤ 15; and an explicit tooling-availability step (`bash git python3 jq curl ssh ssh-keygen install tar base64 grep sed awk tail mktemp tr tee cat rm sleep wc date cut head`). No Docker, sudo, apt or PHP is invoked in the slim job.

### 3b. Mutating, provisioning, corrective and article workflows (Phase 2 — not migrated by the Phase 1 PR)

| Workflow | SSH/SCP job(s) | Connection profile (record 64 §2) | Observed duration (s, success/any) | Validation / runner sensitivity and termination risk | Preliminary disposition |
|---|---|---|---:|---:|---|
| `deactivate-production-maintenance.yml` | `restore` | 1 SSH call; maintenance deactivation only | 22 / 22 | PHP-free validation; single availability-only remote command; runner termination before/after command can at worst leave maintenance unchanged/changed, no DB/content write | **Migrated** to `ubuntu-slim` (record 69 §6; timeout 10; see §6.1 worst-case bound) |
| `delete-test-student.yml` | `delete-student` | report 1 SSH; execute 2 sequential | 27 / 27 | Contract needs PHP (split validate job); execute mode includes verified full DB export before deletion; termination during remote command can leave operation incomplete (guards/backup remain), no blind retry | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound) |
| `deploy-production.yml` | `deploy` (`source-gate` has no SSH) | 1 `scp` + 1 `ssh`; failure path up to 4–5 sequential (maintenance activate, smoke decision, guarded rollback) | **312 / 312** | PHP-free local validation; local git archive/tar/python3 packaging, scp, remote backup/migration/deploy/smoke/auto-rollback; **no explicit job timeout**; runner termination at 15-min hard limit could interrupt remote mutation/smoke/rollback mid-flight; observed success has ~9.8 min margin but backup/migration/rollback worst case is not bounded | **Phase 2 HELD**; **Phase 3 split implemented** (record 69 §7): `deploy`/`recover` on `ubuntu-slim`, `source-gate`/`verify`/`finalize` on `ubuntu-24.04`, no operation shortened; do not shorten backup/migration/smoke/rollback to fit |
| `dispatch-production-calendar-projections.yml` | `dispatch` | 1 SSH call; mutation guard + backup + dispatch | 13 / 13 | Contract needs PHP (split validate job); remote mutation with guard; termination risk mid-dispatch, no retry | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound) |
| `enr11-course-repair.yml` | `repair` | report 1 SSH; execute 2 sequential | 21 / 151 | Contract needs PHP (split validate job); execute includes verified DB export + repair; termination mid-execute can leave partial state (guarded; no retry) | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound) |
| `install-production-host-tooling.yml` | `install` (`verify` has no SSH) | up to 11 sequential SSH upload/install/cron commands + first backup point | 77 / 77 | Contract needs PHP (`backup-rollback-contract.sh`) in `verify`; install includes host crontab write + full backup point (potential duration depends on DB size); termination mid-install can leave partial host installation/cron (read-back verified on rerun, no retry) | **Migrated** to `ubuntu-slim` with existing `verify` job on `ubuntu-24.04` (record 69 §6; timeout 14; see §6.1 worst-case bound) |
| `provision-production-legal-pages.yml` | `provision` | 1 SSH call; mutation guard + backup + provisioning | 13 / 142 | Contract needs PHP (split validate job); termination mid-provision can leave partial state (guarded; operator recovery) | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound) |
| `provision-production-projection-worker.yml` | `provision` | 1 SSH call; mutation guard + backup + worker activation | 9 / 9 | Contract needs PHP (split validate job); same termination profile | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound) |
| `provision-production-reschedule-actors.yml` | `provision` | 1 SSH call; mutation guard + transactional actor provisioning | — / 13 (sampled failures) | Direct PHP syntax/unit checks + PHP contract in job (split validate job); owner-only action; termination mid-transaction relies on DB rollback/advisory lock; no retry | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound); owner-only provisioning action still required; ORP-SEC-013 remains OPEN |
| `publish-articles.yml` | `run` (`verify` has no SSH) | up to 8 sequential SSH upload/check/verify/backup/processor/pull commands | **858 / 858** | Local PHP plan/host syntax validation and payload generation; observed success already **14m18s of the 15m hard limit** (≈42s margin); full DB export + per-article updates | **HELD — incompatible** with ubuntu-slim hard limit; keep on `ubuntu-24.04` (separate preparation/transport redesign out of scope) |
| `purge-production-test-data.yml` | `purge` | up to 2 report SSH; 3 sequential execute; verified full DB export before deletion | 44 / 44 | Contract needs PHP (split validate job); one-shot destructive mode with full DB export; termination mid-execute relies on export/guards, no retry | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound; execute window is past) |
| `reconcile-duplicate-students.yml` | `reconcile-students` | report 1 SSH; execute 2 sequential; verified DB export | 18 / 18 | PHP-free contract; execute includes export + archive; termination mid-execute guarded/no retry | **Migrated** to `ubuntu-slim` (record 69 §6; timeout 12; see §6.1 worst-case bound) |
| `record-intro-continuation-override.yml` | `override-preparation` | report 1 SSH; execute 2 sequential; verified DB export | 27 / 27 | Contract needs PHP (split validate job); termination mid-execute guarded/no retry | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound) |
| `recover-production-calendar-job.yml` | `recover` | 1 SSH call; mutation guard + backup + recovery | 11 / 12 | Contract needs PHP (split validate job); termination mid-recovery guarded/no retry | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound) |
| `recover-sms-provider-error-114.yml` | `sms-provider-error-114` | 1 mode-exclusive SSH step (report/test/recover; mutating test/recover) | 18 / 36 | Contract needs PHP (split validate job); mode-exclusive provider/local SMS path; termination mid-test/recover no retry; provider acceptance is external | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound) |
| `remove-introductory-enrolment.yml` | `remove-introductory-enrolment` | report 1 SSH; execute 2 sequential; verified DB export | 14 / 151 | Contract needs PHP (split validate job); destructive execute with archival/hard-delete; termination mid-execute relies on transaction/export, no retry | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound) |
| `remove-stray-canonical-lessons.yml` | `remove-stray-lessons` | report 1 SSH; execute 2 sequential; verified DB export | 21 / 21 | Contract needs PHP (split validate job); terminal execute with transaction/export | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound) |
| `retire-imported-enrolment.yml` | `retire-enrolment` | report 1 SSH; execute 2 sequential; verified DB export | 19 / 19 | Contract needs PHP (split validate job); archival-only execute with export | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound) |
| `reverse-intro-no-show.yml` | `reverse-no-show` | report 1 SSH; execute 2 sequential; verified DB export | 24 / 150 | Contract needs PHP (split validate job); execute reversal with export | **Migrated** to `ubuntu-slim` with `validate` job (record 69 §6; timeout 12; see §6.1 worst-case bound) |

**Cross-cutting assessment:**

- **CPU/RAM/disk:** All runner-side work is text/SSH transport; none of the 24 jobs builds assets, runs PHPUnit, runs Docker runtime tests or stores large datasets locally. The slimmest 1 CPU / 5 GB RAM / limited disk is ample for transport, except where a workflow writes temporary payload/export files locally (small). Heavy preparation/CI remains on `ubuntu-24.04` and is not moved.
- **Privileged operations/Docker:** No production-SSH job requires local root, Docker daemon or privileged operations; all privileged production actions happen on the host under the existing restricted DirectAdmin SSH user, pinned host key, mutation guards and attestations.
- **Backup/migration/rollback/smoke:** the heavy remote operations run over SSH inside the deploy/install/corrective scripts and are not shortened or removed. The deploy job (including full backup, migration, smoke, auto-rollback path) and `install-production-host-tooling` first backup point are the consequential jobs needing explicit worst-case duration evidence before any migration; `publish-articles` is already over the safe margin.
- **Runner termination during remote execution:** for read-only diagnostics, termination cannot mutate production and only loses the diagnostic attempt/artifact. For mutating jobs, a hard-limit termination would kill the SSH client and may interrupt the remote shell/child mid-mutation; existing host locks, mutation guards, durable backups and no-blind-retry rules remain, but there is no automatic resumption. Therefore only read-only diagnostics migrate in Phase 1; mutating migrations follow the separate gate and per-job worst-case review, and no job's safety operations may be shortened to fit 15 minutes.

## 4. Phase 1 implementation (this PR — workflow-only + docs/contracts)

- **Modified workflows (5):** `diagnose-intro-preflight.yml`, `diagnose-post-intro-enrolment.yml`, `diagnose-production-google-oauth.yml`, `diagnose-production-release.yml`, `diagnose-production-static-serving.yml`.
  - SSH `diagnose` job: `runs-on: ubuntu-slim`; `timeout-minutes: 15` (intro/post-intro retained) or `10` (google/release/static); explicit tooling check; all protected-environment, exact-revision, pinned-SSH, connectivity-evidence, read-only and artifact controls retained (including pre-existing `| tee`/default retention on `google-oauth` and `production-release`).
  - Three PHP-dependent diagnostics (`intro-preflight`, `post-intro-enrolment`, `production-release`): existing offline validation/contract moved unchanged into a `validate` job on `ubuntu-24.04` (`timeout-minutes: 10`); `diagnose` has `needs: validate` and still verifies main/exact revision and `bash -n` before touching SSH. For `intro-preflight` and `post-intro-enrolment`, the `validate` job checks out trusted dispatched main (`${{ github.sha }}`) rather than `inputs.source_sha`, removing the new CodeQL untrusted-checkout/cache-poisoning finding while retaining exact `source_sha`/`commit_sha` ancestry validation. To preserve exact-source contract coverage, after ancestry validation the validate job requires the slim-executed diagnostic wrapper/payload/connectivity files at `source_sha` to be byte-identical to trusted main through `deployment/qa/diagnostic-source-lock.sh` (`git cat-file -e` + `git diff --quiet "$SOURCE_SHA" HEAD -- <paths>`, failing closed on mismatch; offline mismatch/missing proof in the runner-policy contract) before running the unchanged contract. The slim `diagnose` job checks out the exact reviewed `source_sha` first and then runs inline ancestry validation before any checked-out script execution, `bash -n`, connectivity evidence, SSH or secret use. This keeps `ubuntu-slim` free of unsupported local PHP while preserving every validation check.
  - Two PHP-free diagnostics (`google-oauth`, `static-serving`): single `ubuntu-slim` job with full existing validation.
- **Contract:** `deployment/qa/runner-connectivity-evidence-contract.sh` now enforces the runner policy: only the five read-only diagnostic `diagnose` jobs may use `ubuntu-slim` in Phase 1; each must have `environment: production`, timeout ≤ 15, tooling check (including `tr tee cat rm sleep`), connectivity evidence before SSH, pinned-SSH settings, `persist-credentials: false`, main-only dispatch, exact-revision validation (`git rev-parse HEAD` or `git merge-base --is-ancestor`), local `bash -n`, artifact upload, no confirm/attestation token and no privileged/container commands; PHP-dependent contracts must stay in a bounded (`timeout-minutes` ≤ 15) `ubuntu-24.04` `validate` job with checkout `persist-credentials: false`, main-only/exact-revision validation and `diagnose` depending on it; all other production-SSH jobs must remain `ubuntu-24.04` in this phase.
- **No workflow change to mutating jobs, `pr-runtime-gate.yml`, Docker runtime jobs or `deploy-production.yml` in Phase 1.**

## 5. Phase 1 validation gate (pending after merge)

After PR #1490 merged (`7724dc454ceadce75c5f963889df6ffa83c16190` at 2027-01-02T00:05:18Z), five spaced, bounded read-only diagnostic runs were dispatched from `main` under existing governance (no artificial high-volume probing), each with fresh runners, using `diagnose-production-release.yml` with exact `commit_sha=7724dc454ceadce75c5f963889df6ffa83c16190`. All five **succeeded on `ubuntu-slim`**:

| Run | Created (UTC) | Validate job (s) | `ubuntu-slim` diagnose job (s) | Runner public IPv4 | TCP/22 probe (ms) | Authenticated SSH / diagnostic | Artifact validity |
|---|---|---:|---:|---|---:|---|---|
| `53220478935` | 2027-01-02T00:05:31Z | 12 | 55 | `4.236.9.239` | `ok_ssh2_banner` 293 ms (`ok`) | SSH succeeded; read-only diagnostic exit 0 | Artifact `production-release-diagnostic-7724dc45…` present (21,194 bytes); `read_only: true`; schema 66 valid, build `main-a18f8ec88f57`, maintenance inactive |
| `53220992651` | 2027-01-02T00:10:15Z | 9 | 45 | `20.112.163.63` | `ok_ssh2_banner` 369 ms (`ok`) | SSH succeeded; diagnostic exit 0 | Artifact valid; `read_only: true`; schema 66 valid, build `main-a18f8ec88f57`, maintenance inactive |
| `53221451500` | 2027-01-02T00:14:26Z | 11 | 61 | `20.14.21.157` | `ok_ssh2_banner` 321 ms (`ok`) | SSH succeeded; diagnostic exit 0 | Artifact valid; `read_only: true`; schema 66 valid, build `main-a18f8ec88f57`, maintenance inactive |
| `53221932209` | 2027-01-02T00:18:48Z | 15 | 43 | `20.83.128.97` | `ok_ssh2_banner` 389 ms (`ok`) | SSH succeeded; diagnostic exit 0 | Artifact valid; `read_only: true`; schema 66 valid, build `main-a18f8ec88f57`, maintenance inactive |
| `53222378596` | 2027-01-02T00:22:51Z | 11 | 55 | `64.236.227.64` | `ok_ssh2_banner` 374 ms (`ok`) | SSH succeeded; diagnostic exit 0 | Artifact valid; `read_only: true`; schema 66 valid, build `main-a18f8ec88f57`, maintenance inactive |

All five runs resolved `cp119.hosting-cloud.net` → `103.119.110.199` (IPv4), had no proxy environment, IPv6 discovery unavailable (`discovery_request_failed`), total run durations 110 s / 64 s / 83 s / 66 s / 79 s, and the tooling-availability step passed in every `ubuntu-slim` job. The five successes satisfy the **initial rollout gate (5/5; 100% on this sample)**, not proof of long-term reliability. No failure occurred in this gate. Continue tracking normal authorised workflow connectivity over 7–14 days with representative samples targeting ≥99% success, separately counting confirmed pre-connect failures from ambiguous remote execution failures; keep ORP-INFRA-007 OPEN until mitigation effectiveness is demonstrated. The previous pre-slim baseline comparison on 2027-01-01 was one success (`4.155.199.81`, 09:42:53Z/09:42:55Z) and one failed run (`3.41.210.70`, TCP timeout, provider-confirmed firewall blocklisting at 09:56:00Z).

## 6. Phase 2 — coordinated compatible production-SSH migration

After the five-run gate passed, Phase 2 implemented the coordinated migration of **17 compatible production SSH/SCP jobs** to `ubuntu-slim` (heavy CI/Docker/runtime jobs remain on their existing `ubuntu-24.04` runners):

- **Single slim jobs with PHP-free validation:**
  - `deactivate-production-maintenance.yml` (`restore`) — timeout 10;
  - `install-production-host-tooling.yml` (`install`, existing `verify` job remains on `ubuntu-24.04`) — timeout 14;
  - `reconcile-duplicate-students.yml` (`reconcile-students`) — timeout 12, existing PHP-free contract retained in the slim job.
- **PHP-dependent workflows with a bounded `ubuntu-24.04` `validate` job + `ubuntu-slim` SSH job (timeout 12):** `delete-test-student`, `dispatch-production-calendar-projections`, `enr11-course-repair`, `provision-production-legal-pages`, `provision-production-projection-worker`, `provision-production-reschedule-actors`, `purge-production-test-data`, `record-intro-continuation-override`, `recover-production-calendar-job`, `recover-sms-provider-error-114`, `remove-introductory-enrolment`, `remove-stray-canonical-lessons`, `retire-imported-enrolment`, `reverse-intro-no-show`. Each `validate` job checks out trusted dispatched main (`${{ github.sha }}`), has `timeout-minutes: 10`, runs the unchanged offline contract/PHP unit checks, and has no input-ref checkout (CodeQL safe); the nine `source_sha`-input workflows in this PHP-dependent set (`delete-test-student`, `enr11-course-repair`, `purge-production-test-data`, `record-intro-continuation-override`, `recover-sms-provider-error-114`, `remove-introductory-enrolment`, `remove-stray-canonical-lessons`, `retire-imported-enrolment`, `reverse-intro-no-show`) additionally require the exact wrapper/payload/guard/connectivity files executed by the slim job at `source_sha` to be byte-identical to trusted main through `deployment/qa/diagnostic-source-lock.sh` before the contract runs; `reconcile-duplicate-students` (also `source_sha`-input) keeps its **PHP-free contract inside the slim job on the same `source_sha` checkout**, so it needs no validation split or source lock and validates the exact executed checkout directly. In the four main-checkout split workflows (`dispatch-production-calendar-projections`, `provision-production-legal-pages`, `provision-production-projection-worker`, `recover-production-calendar-job`), both validate and slim jobs check out trusted dispatched main (`${{ github.sha }}`) and the slim validation step now requires `git rev-parse HEAD == COMMIT_SHA` (in addition to `origin/main == COMMIT_SHA`), closing any validate-vs-executed revision gap. The slim job keeps all confirmation/regex/ancestry validation, tooling precheck, connectivity evidence before SSH, pinned SSH controls, read-only/mutation safeguards, artifacts and no local PHP.
- **Runner-termination and ambiguous remote-execution handling:** all migrated slim mutating jobs have explicit `timeout-minutes` 10–14 (before the hard 15-minute runner limit), keep their existing single remote attempt (no blind retry loop; policy contract rejects `retry`, `continue-on-error`, generic loop/retry constructs and unexpected `for`/`while`/`until` loops in migrated slim jobs, allowing only the tooling-availability loop and the install workflow's script-install/host-cron loops), and preserve host mutation locks, `production-mutation-guard` attestation checks, verified pre-mutation backups/exports, idempotency and operator recovery procedures. Runner termination leaves durable locks/backups/guards and never triggers automatic re-execution; no backup, export, migration, verification or rollback operation was shortened or removed. No behavioral simulation of runner termination mid-mutation was added; coverage relies on the static no-retry/no-continue-on-error policy assertions, existing ambiguous-transport/unit tests and these documented residual risks.
- **Held on `ubuntu-24.04`:**
  - `publish-articles.yml` (`run`) — observed 858s success against the 900s hard limit (~42s margin) and local PHP plan/host validation; **incompatible** with `ubuntu-slim`.
  - `deploy-production.yml` (`deploy`) — local tools are compatible and observed deploy job max 312s over 28 successful runs (deploy step 281s + smoke 17s), but its failure path (full smoke with ~29 HTTP probes and per-probe retry budgets up to 50s, confirmation probe, maintenance activation and guarded automatic rollback) can exceed the 15-minute hard limit with inadequate margin; the job currently has no explicit timeout and remote backup/offsite upload/deployment duration can vary. This Phase 2 hold is superseded by the owner-approved reviewed split in §7, which keeps unreduced smoke/confirmation on `ubuntu-24.04` and moves only bounded transport/rollback SSH jobs to `ubuntu-slim`.

### 6.1 Per-job worst-case duration assessment

Bound basis: current production compressed database export ~6.7 MB and public_html archive ~103 MB (five-run backup probe artifact), observed durations from §3b (last ≤10 completed runs each), runner-side overhead bounded by checkout/tooling/connectivity-evidence step (2-minute step timeout; observed 1–5 s)/validation/SSH configuration/artifact upload (~≤90 s combined worst-case), and fail-closed single-attempt scripts (a failed SSH connection aborts rather than retrying; no retry loops). Estimates assume up to 3× observed remote work plus one ConnectTimeout=20 s allowance and the ~90 s runner overhead; no operation was shortened.

| Workflow / job | Observed success / any max (s) | Remote-work bound assumed | Total worst-case bound | Job timeout | Margin to timeout |
|---|---|---:|---:|---:|---:|
| `deactivate-production-maintenance` / `restore` | 22 / 22 | single WP-CLI maintenance toggle, 3×22 s + 20 s | ≤2 min | 10 min | ≥8 min |
| `delete-test-student` / `delete-student` | 27 / 27 | report/execute sequential calls + verified full DB export (~6.7 MB gz) + delete, 3×27 s + 2×20 s | ≤4 min | 12 min | ≥8 min |
| `dispatch-production-calendar-projections` / `dispatch` | 13 / 13 | 1 SSH call: mutation guard + local backup point + dispatch, 3×13 s + 20 s | ≤2.5 min | 12 min | ≥9.5 min |
| `enr11-course-repair` / `repair` | 21 / 151 (any max from pre-mitigation transport timeout) | report/execute + verified DB export + repair, 3×21 s + 2×20 s | ≤3.5 min | 12 min | ≥8.5 min |
| `install-production-host-tooling` / `install` | 77 / 77 | first full backup point (DB ~6.7 MB gz + tree ~373 MB → ~103 MB archive + hashes) + up to 11 sequential bounded calls; 3×77 s + 11×20 s theoretical connect allowance + overhead | ≤9 min | 14 min | ≥5 min |
| `provision-production-legal-pages` / `provision` | 13 / 142 | 1 SSH: mutation guard + backup + legal draft provisioning, 3×13 s + 20 s | ≤2.5 min | 12 min | ≥9.5 min |
| `provision-production-projection-worker` / `provision` | 9 / 9 | 1 SSH: mutation guard + backup + worker activation, 3×9 s + 20 s | ≤2 min | 12 min | ≥10 min |
| `provision-production-reschedule-actors` / `provision` | — / 13 (sample failures) | 1 SSH: mutation guard + advisory-locked transactional actor provisioning, assumed ≤60 s remote + 20 s | ≤2 min | 12 min | ≥10 min |
| `purge-production-test-data` / `purge` | 44 / 44 | up to 3 sequential SSH + verified full DB export + purge (execute window already past), 3×44 s + 3×20 s | ≤4.7 min | 12 min | ≥7.3 min |
| `reconcile-duplicate-students` / `reconcile-students` | 18 / 18 | report/execute + verified DB export + archive, 3×18 s + 2×20 s | ≤3 min | 12 min | ≥9 min |
| `record-intro-continuation-override` / `override-preparation` | 27 / 27 | report/execute + verified DB export + override, 3×27 s + 2×20 s | ≤3.6 min | 12 min | ≥8.4 min |
| `recover-production-calendar-job` / `recover` | 11 / 12 | 1 SSH: mutation guard + backup + recovery, 3×12 s + 20 s | ≤2 min | 12 min | ≥10 min |
| `recover-sms-provider-error-114` / `sms-provider-error-114` | 18 / 36 | 1 mode-exclusive SSH: host WP-CLI + bounded provider transport/test or recover, 3×36 s + 20 s | ≤4 min | 12 min | ≥8 min |
| `remove-introductory-enrolment` / `remove-introductory-enrolment` | 14 / 151 (any max pre-mitigation transport timeout) | report/execute + verified DB export + archival/hard-delete, 3×14 s + 3×20 s | ≤3.5 min | 12 min | ≥8.5 min |
| `remove-stray-canonical-lessons` / `remove-stray-lessons` | 21 / 21 | report/execute + verified DB export + removal, 3×21 s + 2×20 s | ≤3.5 min | 12 min | ≥8.5 min |
| `retire-imported-enrolment` / `retire-enrolment` | 19 / 19 | report/execute + verified DB export + archival, 3×19 s + 2×20 s | ≤3.5 min | 12 min | ≥8.5 min |
| `reverse-intro-no-show` / `reverse-no-show` | 24 / 150 (any max pre-mitigation transport timeout) | report/execute + verified DB export + reversal, 3×24 s + 2×20 s | ≤3.5 min | 12 min | ≥8.5 min |

All 17 Phase 2 migrated jobs therefore fit within their explicit 10–14-minute job timeouts (and the 15-minute hard limit) with at least ~5 minutes margin (install) and ~7–10 minutes for the others under this conservative bound; full backup/export/install verification commands remain unshortened. The only remaining held job is `publish-articles` (858 s observed of 900 s); `deploy-production` is migrated through the reviewed split in §7 (Phase 2 hold superseded).

`deployment/qa/runner-connectivity-evidence-contract.sh` invokes `deployment/qa/runner-workflow-policy-check.py`, which enforces the Phase 1 + Phase 2 + Phase 3 approved `ubuntu-slim` job set, validate/source-lock controls, tooling/SSH/connectivity/no-local-PHP/no-privileged-tooling/timeout/anchor/no-retry/no-continue-on-error assertions, approves only `deploy-production/deploy` and `deploy-production/recover` on `ubuntu-slim` with dedicated split-job checks, holds `publish-articles` on `ubuntu-24.04`, and which the contract exercises with ten negative self-tests (publish-article slim label, deploy source-gate slim label, deploy timeout removal, deploy mutation continue-on-error injection, deploy recover fail-closed condition removal, retry/loop injection, timeout removal, source-lock removal, leaked validate contract, missing HEAD==COMMIT_SHA) on a temporary workflow copy; the contract also verifies both split deploy/recover SSH jobs carry their own connectivity evidence before SSH and non-SSH jobs do not, and proves the source-lock helper accepts matching bytes and rejects mismatch/missing files offline. All existing protections remain: no firewall bypass, no broad allowlist, no host-key weakening, no password authentication, no blind mutating retries, no mutation-guard/attestation bypass and no new infrastructure purchase.

## 7. Phase 3 — reviewed `deploy-production` split workflow

Owner-approved deployment-runner resolution (owner directive 2027-01-02): implement the reviewed split
workflow using `ubuntu-slim` where technically safe without purchasing infrastructure, weakening
production safeguards, shortening backup/migration/smoke/rollback verification, adding blind retries
or bypassing the `production` environment/ruleset.

- **Jobs and runner placement:**
  - `source-gate` (`ubuntu-24.04`, timeout 10): trusted dispatched main checkout (`github.sha`,
    `persist-credentials: false`), requires `refs/heads/main`, exact requested `commit_sha` equals
    both checked-out `HEAD` and fetched current `origin/main`, runs `validated-commit-gate.sh`, the
    existing PHP-free production deployment smoke/source contracts and shell syntax validation.
  - `deploy` (`ubuntu-slim`, timeout 14, `environment: production`, `needs: source-gate`):
    tooling-availability check (no local PHP, including scp/find/xargs/cp/mkdir/chmod/sha256sum),
    exact-main checkout/validation, connectivity evidence before pinned SSH,
    `deployment/production-deploy.sh "$TARGET" "$COMMIT_SHA"` with the unchanged preflight backup,
    encrypted cut-over off-site upload, shared host mutation lock, maintenance window, migration,
    identity/theme verification and cache flush; extracts and records the machine-readable
    deployment record output (`backup_path_sha256`, `db_compatibility`, `committed`, `status`,
    `sha`, `deployment_record_sha256`; the secret-derived backup path itself is never exported as a
    GitHub job output because the runner drops outputs containing secret values); uploads the
    immutable release package and deploy-stage evidence as
    non-fatal post-mutation artifact steps (`upload_deploy_stage`/`upload_release_package` outcomes
    exported as job outputs and required `success` in `finalize`) so smoke/recovery always run after
    a committed deploy. No `continue-on-error` exists on the deploy mutation step itself; no local
    PHP, no retry loop, no privileged/container tooling.
  - `verify` (`ubuntu-24.04`, timeout 35, `needs: deploy`): trusted exact-main checkout validation,
    requires committed `status=deployed` matching exact SHA/DB compatibility, runs the unreduced
    `production-smoke.sh` probes, conditional independent confirmation probe, maintenance/release
    decision, downloads and verifies the deploy-stage artifact SHA-256 digest and record fields
    (`handoff_status=verified|invalid|unavailable`, where unavailable means the stage artifact could
    not be downloaded/read), and uploads verify-stage evidence as a non-fatal artifact step
    (`upload_verify_stage` outcome required `success` in `finalize`); smoke/decision steps use
    `continue-on-error` only to reach the decision and recorded outcomes, never to mask failures.
  - `recover` (`ubuntu-slim`, timeout 12, `environment: production`, `needs: [deploy, verify]`,
    conditional): runs after a committed deploy whenever verification did not reach a passing
    outcome (`needs.verify.result != 'success'`, or decision outcome not `success`, or maintenance
    required). Exact-main checkout validation, tooling/connectivity evidence before pinned SSH
    (connectivity/SSH-config steps run with `always()` so a failed nonessential/validation step
    cannot skip maintenance activation), activates maintenance after a confirmed failure, runs the
    guarded `production-rollback-decision.sh` + `production-auto-rollback.sh` application rollback
    only after exact-revision validation, SSH configuration and deploy-stage artifact download
    succeeded (the backup path is read from that artifact after verifying the recorded digest, never
    from a secret-derived job output), fails closed for any
    recover trigger without a confirmed maintenance decision (activating maintenance and writing
    `smoke_decision_unavailable` or `verification_unavailable`), concludes the workflow as failed
    in every recover trigger (even when app rollback completed), and uploads rollback-stage
    evidence; no local PHP/retry/privileged tooling and no `continue-on-error` in the slim job.
  - `finalize` (`ubuntu-24.04`, timeout 10, `needs: [source-gate, deploy, verify, recover]`, runs
    when source-gate succeeded): downloads stage artifacts without gating safety, assembles the
    machine-readable `production-deployment-<sha>` record/log/rollback/verification files, verifies
    the assembled deployment/verification JSON for a successful deploy, uploads the record
    unconditionally (`if: always()`, no `hashFiles` conditional), computes the release outcome with
    `always()` and safe default `false` requiring every job result, verified digest handoff,
    successful decision, and successful deploy-stage/release-package/verify-stage/final-record
    artifact upload outcomes, notifies maintainers with an `always()` failure-issue step on any
    failure/unverified handoff, and fails the workflow with an `always()` fail-release step.
- **Worst-case bound and residual risk:** observed deploy step max 281 s / job max 312 s over 28
  successful runs; the slim `deploy` job's remote work is now only transport + canonical deploy
  (smoke, confirmation, decision, maintenance activation and guarded rollback moved out of the
  hard-limited job). Conservative bound: 2× observed remote work (562 s) plus ~90 s runner overhead
  and 20 s connect allowance ≈ 11.2 min, under the explicit 14-minute timeout (hard limit 15 min)
  with ≈2.8 min margin. Failure-path smoke (worst-case per-probe retry budgets) and confirmation run
  on the non-hard-limited `ubuntu-24.04` `verify` job (explicit 35-minute bound). The `recover` slim
  job (maintenance activation plus unchanged guarded application rollback, conservative ≤4 min
  remote + 20 s connect + ≤90 s runner overhead ≈ ≤5.7 min) has an explicit 12-minute timeout with
  ≥6 min margin; no backup/migration/rollback operation was shortened. Residual risk remains runner
  termination at the 14-minute deploy or 12-minute recover timeout under exceptional remote
  duration; it cannot shorten or remove backups/migrations, and durable host mutation
  lock/maintenance/backup plus guarded operator restoration runbook remain. **Post-commit
  deploy-timeout path:** if the deploy job is cancelled/timed out after the remote script committed
  but before GitHub finalizes its job outputs/result (including during the non-fatal artifact
  upload steps), `verify`/`recover` can be skipped because the committed outputs are unavailable;
  the host lock/maintenance/backup/deployment record remain durable and an operator must verify with
  the protected read-only diagnostic/runbook (no automatic retry). This residual is bounded by the
  observed 281 s deploy step versus the 14-minute timeout and is documented rather than masked. If
  the deploy job succeeds but `verify` fails/cancels before producing a passing decision, `recover`
  now runs fail-closed and activates maintenance regardless of whether a smoke outcome was
  recorded. No automatic retry/requeue was added.
- **Contracts and policy:** `deployment/qa/production-deployment-contract.sh` and
  `deployment/qa/production-rollback-contract.sh` extended to assert the split jobs, needs graph,
  exact-revision/verified artifact handoff, recover/fail-closed semantics, unconditional record
  artifact upload and preserved rollback decision/notification/SSH/backup controls;
  `deployment/qa/runner-workflow-policy-check.py` approves only `deploy-production/deploy` and
  `deploy-production/recover` on `ubuntu-slim` with dedicated split-job checks (source-gate/verify/
  finalize remain `ubuntu-24.04`, PHP-free validation, tooling/connectivity before SSH, no local PHP,
  no retry/loop, no privileged tooling, bounded timeouts, no `continue-on-error` except the two
  non-fatal artifact uploads after deploy, recover trigger includes verify failure and fail-closed
  maintenance activation); `deployment/qa/runner-connectivity-evidence-contract.sh` now verifies both
  split SSH jobs carry their own connectivity evidence before SSH and non-SSH jobs do not, plus 10
  policy negative self-tests. `AGENTS.md` runner policy updated in the same change.
  `publish-articles.yml` remains held on `ubuntu-24.04` (858 s of 900 s). No production deploy or
  mutation was performed by the implementation PR; Schema 67 deployment still requires the normal
  exact-main canonical dispatch and post-deploy verification. ORP-INFRA-007 remains OPEN pending
  operational verification over the 7–14 day window.
- **Operational validation of the split and evidence-handoff correction:** The first canonical
  split run `53262264397` dispatched from exact main `906ee2b94e9bd202b32d688eb2ddba968def9c04`
  succeeded on `ubuntu-slim` `deploy` (build `main-906ee2b94e9b`, schema 66→67 with migration
  `104_canonical_attendance_correction_authority`, encrypted cut-over backup verified), `verify`
  smoke `RESULT: PASS` (primary only; confirmation skipped), and `recover` skipped, but the
  workflow failed at `finalize` because GitHub Actions skipped the `backup` job output (the backup
  path contains the masked `PRODUCTION_BACKUP_DIR` secret value), so the verify handoff digest/field
  check failed on the empty expected backup. Production deployment itself committed and smoke
  passed; the fix replaces the secret-derived output with `backup_path_sha256` for handoff and has
  recover derive the backup path from the digest-verified deploy-stage artifact. A fresh canonical
  dispatch from the merged correction head is required to produce the green deployment record.

## 8. Open obligations preserved

ORP-INFRA-007 / ORP-REM-052 remain **OPEN** pending mitigation and operational verification (including the first canonical deployment through the Phase 3 split and post-deploy read-only verification); all findings remain OPEN/unwaived unless formally closed. Feature-freeze boundaries, application merge hold pending Schema 67 deployment (record `68`), O-1, recording containment, notification cutover OFF, report-only backup pruning, O-6 restoration obligations and consolidated GPT-6.2 review requirements remain unchanged. PR #1489 reviewed exact head `8d38c3d36585655f153c6596f936ff2607ef64b8` remains accepted and held pending the Schema 67 release deployment.
