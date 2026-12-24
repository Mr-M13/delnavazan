# ORP-DEP-001 — Production state-changing workflow safety controls

**Status:** corrective source/tooling implementation recorded 2026-12-24 under Administrator A-13 ("Authorize scoped Stage B fixes"). This record is evidence for Phase 1 gate verification, not a finding closure, waiver or production-dispatch authorisation. `ORP-DEP-001` remains **OPEN** until independently reviewed and gate-verified; live GitHub environment/ruleset protection, secrets and host execution remain operator/WP-M1 read-only verification.

## 1. Implemented controls

All production state-changing workflows below remain `workflow_dispatch`-only from `main`, declare `environment: production`, validate the exact current `origin/main` SHA and an exact confirm token, and use a non-cancelling concurrency group. The narrower mutation wrappers now share `deployment/qa/production-mutation-guard.sh`:

- verifies the live deployed plugin build `DZN_PLATFORM_BUILD_ID` equals `main-<12sha>` of the requested current-main SHA before any write;
- requires the protected `PURGE_ATTESTATION_TOKEN` secret as `DZN_MUTATION_ATTESTATION` and compares only its SHA-256 to the existing reviewed attestation digest;
- takes one verified full database rollback point before mutation (WP-CLI export or direct `mariadb-dump`/`mysqldump` fallback using WordPress-stored credentials via `MYSQL_PWD`, gzip integrity, SHA-256 sidecar, `0600` permissions, minimum-size guard) under `$HOME/backups/<label>`.

| Workflow | Mutation surface | Build binding | Attestation | Verified DB export | Report/fingerprint and rationale |
|---|---|---|---|---|---|
| `recover-production-calendar-job.yml` | requeues one named failed calendar hand-off and dispatches it | yes | yes | yes | Single named failed job verified by payload state refusals (`job_not_failed`, `proposal_not_accepted`, `target_schedule_not_current`, `requeue_conflict`); operational report is produced by the existing read-only diagnostics. No generic multi-record report/fingerprint selector is added. |
| `dispatch-production-calendar-projections.yml` | runs the existing projection worker over pending mappings | yes | yes | yes | Payload reports pending-before/after and verified counts; no record-selection input exists. No separate report/fingerprint selector is added. |
| `provision-production-legal-pages.yml` | creates/refreshes five unpublished legal drafts via `LegalPageProvisioner` | yes | yes | yes | Narrow draft-only operation; payload cannot publish or change post status. No separate report/fingerprint selector is added. |
| `provision-production-projection-worker.yml` | creates one least-privilege projection worker user/option or reports already configured | yes | yes | yes | Single fixed principal; refuses invalid existing principal; prints booleans only. No separate report/fingerprint selector is added. |
| `provision-production-replacement-actor.yml` | grants one canonical lesson capability to the already configured reschedule actor and records it | yes | yes | yes | Single existing actor; payload refuses missing/inactive/overprivileged actors; prints booleans only. No separate report/fingerprint selector is added. |
| `publish-articles.yml` | updates existing posts selected by slug with reviewed content/SEO meta and per-article pre-images | yes | yes | yes for `publish`; skipped for `dry_run` | Default mode is `dry_run` (locate/report only). `publish` takes the verified full DB export before writing in addition to per-article pre-images. No separate fingerprint selector is added; dry-run report is the default. |
| `deactivate-production-maintenance.yml` | deactivates the `.maintenance` availability toggle after an incident | no (intentional exception) | no (intentional exception) | no (intentional exception) | **Documented emergency exception:** must restore availability even when the deployed build is older/different or the database is degraded after a failed release; it writes no database, content, user, option or code data beyond the maintenance flag, remains `main`/exact-SHA/confirm-bound, and shares the deploy concurrency group. This rationale does not close `ORP-DEP-001`; owner acceptance and independent gate review remain required. |
| `deploy-production.yml` | canonical release deployment | canonical deployment contract | n/a | existing preflight backup (uncompressed, success/non-empty check only per WP-D5; not upgraded by this PR) | Existing canonical release controls and guarded rollback remain authoritative; WP-D5 backup-verification/residual boundaries remain recorded and unwaived. |
| Existing 03n guarded corrective workflows | named corrective data mutations | yes | yes | yes | Existing report-default + fingerprint + verified export + attestation + build-binding sequence remains authoritative and unchanged. |

## 2. Verification

- Source contracts assert every wrapper requires `DZN_MUTATION_ATTESTATION`, bundles the shared guard, calls deployed-build verification, attestation verification and verified DB export before its mutation; workflows bind the protected secret. `deployment/qa/production-workflow-safety-contract.sh` runs in the PR production-tooling step.
- `publish-articles.yml` contract asserts the protected attestation secret plus build/export boundaries while retaining its narrow update-by-slug/dry-run/per-article pre-image guarantees.
- Offline contracts do not execute production SSH, export a real database, validate the real secret value or prove live GitHub environment/ruleset protection. Those remain operator/WP-M1/Phase 3/4/9 read-only evidence and are not claimed as verified.
- No production write, dispatch, deploy, secret read or database export was performed by the execution session.

## 3. Residuals and gate disposition

- `ORP-DEP-001` remains **OPEN** and gate-blocking pending independent review of the exact correction head and independent Phase 1 gate verification.
- Report-default/fingerprint is not uniform for the single-purpose provisioning/recovery workflows listed above; their payload-level refusal/verification, verified pre-mutation backup, protected attestation, deployed-build binding and explicit named scope are recorded here as the implementation rationale. If gate review requires uniform report/fingerprint for those operations, that is a remaining follow-up, not silently waived.
- Live environment protection, attestation secret presence/value matching, host backup export capability (`mariadb-dump`/`mysqldump`/WP-CLI) and restore rehearsal remain unverified until approved read-only operator/WP-M1 evidence exists.
- **Attestation digest rotation:** the guard verifies the protected token by comparing only its SHA-256 digest (`DZN_MUTATION_ATTESTATION_SHA256`), which is also embedded in the existing 03n corrective payloads. Rotating `PURGE_ATTESTATION_TOKEN` requires a reviewed code/governance change updating this digest and every embedded 03n digest together, plus a contract/test check and an approved production-environment secret update; no token rotation was performed or authorised by this correction. Until such a review ships the new digest, rotation would fail guarded workflows closed before mutation.
