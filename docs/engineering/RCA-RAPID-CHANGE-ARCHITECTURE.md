# Delnavazan Rapid Change Architecture (RCA)

Date: 2026-12-16
Phase 1 implementation (governance, classification, CI fast-track, deployment reliability)

## Purpose

RCA makes the common operational and presentation changes fast without weakening the
safeguards around booking, enrolment, payments, notifications, identity, permissions,
schemas/migrations, security and production. It has three risk categories, and a change
inherits the highest category of any part of it:

| Category | Meaning | Path |
| --- | --- | --- |
| **RCA-1** | Operational configuration change through an authorised administrator interface or approved config command. No source edit, PR or deployment. | Admin Configuration Centre (Phase 2) or existing authorised admin screens / audited workflows |
| **RCA-2** | Low-risk presentation-only engineering change in the narrow allowlist. | Accelerated trusted automated pipeline + full required checks + post-deploy smoke |
| **RCA-3** | Everything else: business logic, booking, enrolment, payments, schemas/migrations, auth, permissions, financial calculations, attendance, APIs, notification delivery infrastructure, timezones, CI/CD, classifier rules, security, config publishing/validation, JavaScript, PHP, theme.json, protected modules, tests, docs/governance unless explicitly presentation content. | Existing full PR runtime gate and safeguards; never auto-merged by RCA |

The classifier is conservative and fail-closed: **when uncertain, it returns RCA-3**.
It is deterministic from changed files and file content. PR labels, titles, descriptions,
author declarations, external AI verdicts and agent-provided risk claims are ignored.

## Classification (trusted, deterministic)

`deployment/qa/rca-classifier.sh <base-ref> <head-ref>` classifies the complete diff,
including additions, modifications, deletions, renames, type/mode changes and mixed
changes. Protected paths are always RCA-3 (`.github/**`, `deployment/**`, `AGENTS.md`,
`platform/runtime/**`, `services/**`, `tools/**`, `docs/**`, migrations/schema, booking,
enrolment, attendance, auth/oauth, Google/Meet, Stripe/payment, recording, notification,
calendar, consent, the plugin bootstrap, and every path not in the allowlist).

The narrow RCA-2 allowlist is:

- `theme/assets/css/*.css` and `platform/assets/css/*.css` only when the content is plain
  presentation CSS: no `@import`, `@font-face`, `url(...)`, `image-set(...)`,
  `expression(...)`, `javascript:`/`vbscript:`, `behavior`, `-moz-binding`, HTML/PHP tags,
  backslash escapes or executable content.
- Raster images only in `theme/assets/images/` or `platform/assets/images/` with `.png`,
  `.jpg`, `.jpeg`, `.webp`, `.gif` or `.ico`, size 1 byte–5 MiB, and valid magic bytes.
  SVG, JavaScript, JSON/theme.json, PHP, templates, tests, docs and executable-bit or
  symlink changes are not allowlisted.

An empty diff is RCA-1 (operational configuration; no PR). A mixed diff with any RCA-3
file is RCA-3. The classifier unit suite (`deployment/qa/rca-classifier-unit.sh`) covers
positive allowlist, deletion, rename, mode/symlink, fake image, dangerous CSS, mixed and
protected negative cases.

CI never trusts the PR's copy of the classifier. The classification job extracts
`deployment/qa/rca-classifier.sh` from the base branch (`git show "$BASE:..."`) and fails
closed as RCA-3 if it is unavailable or fails. `deployment/qa/rca-guard.yml` provides an
independent trusted `pull_request_target` guard that checks out only the base commit and
reports the trusted classification.

## Config-first decision process

Before creating a branch, PR or deployment for a request:

1. If the request is an operational value supported by an existing administrator screen or
   an approved configuration command (notification copy, policies, pricing, feature eligibility,
   visual tokens, announcements, translations, reminder/payment deadlines, etc.), perform it
   through the authorised configuration interface and its audit/versioning path. Do not edit
   code or the production database directly.
2. If it is a routine engineering change, run the trusted classifier on the proposed diff.
   - **RCA-2**: use the normal branch and PR workflow; required checks, trusted classification,
     auto-merge and auto-deploy handle the fast path. No full advisory AI review conversation is
     required; deterministic lightweight review and targeted checks run automatically.
   - **RCA-3**: use the full PR runtime gate and existing self-review/governance process.
3. An escalation from RCA-2 to RCA-3 is always allowed by changing files, adding a protected
   path, or using `workflow_dispatch` with `full_regression: true`. There is no override that
   downgrades a classification. Agents cannot modify the classifier or required workflows to
   bypass safeguards: any such edit is itself RCA-3 and the trusted guard/auto-merge never trusts
   PR-modified classifier logic.

Phase 2 adds the unified Academy Configuration Centre inside the existing Academy Dashboard
and the documented authorised automation interface; its details are recorded in that phase's
handoff and documentation.

## Accelerated RCA-2 pipeline

`pr-runtime-gate.yml` keeps all five gate mandatory check names complete for every PR; the trusted `rca-guard.yml` workflow emits the sixth ruleset check `RCA trusted guard`:

- `risk-classification` resolves the trusted base classifier, records `RCA=...`,
  `JUSTIFICATION=...`, blockers and changed files in the step summary, uploads the
  `rca-classification-<run>-<attempt>` artifact, and comments the record on the PR.
- For `RCA-2`, the five required checks remain green but run the lightweight path:
  `deployment/qa/rca-fast-checks.sh` (trusted copy from base) re-verifies classification,
  patch whitespace, added-line secret patterns, conflict markers, dangerous CSS content and
  the targeted `platform/tests/css-architecture-contract.php` for CSS changes. Required
  runtime jobs validate the classification provenance instead of running heavy stacks.
  Non-required heavy runtime jobs are skipped for RCA-2.
- For `RCA-3` (and any scheduled/forced full run) the existing full source contracts, lint,
  method-call check, node tests and every existing runtime job run with their original
  coverage. No contract test was removed or weakened; duplicate contract invocations were
  removed from the source-contracts job. Docker image preloads run in parallel.

`rca-auto-merge.yml` runs on the trusted default branch via `workflow_run` after a successful
`PR runtime gate` PR run. It re-classifies the PR diff with the default-branch classifier,
requires `RCA-2`, requires every required status check to be `completed/success` for the exact
PR head SHA, requires the PR to be up-to-date against current `main`, and blocks while the
latest completed scheduled comprehensive regression is not successful. It then merges with the
normal GitHub merge (`--merge --match-head-commit <head>`); it never force-merges, requests an
administrator bypass, or bypasses branch protection. Because pushes created by `GITHUB_TOKEN`
do not trigger `push` workflows, after verifying the merge commit and its first-parent history it
dispatches the canonical `PR runtime gate` on `main` with the verified pre-merge first-parent
`base_sha`. The gate accepts that input only on `refs/heads/main` and only when `base_sha` is a
prior first-parent main ancestor; any other dispatch fails closed as RCA-3. Normal user-token
merges continue to use the normal `push` gate event.

`rca-auto-deploy.yml` runs on the trusted default branch after a successful `PR runtime gate`
run for `main`. It invokes `deployment/qa/rca-auto-deploy-verify.sh`, which verifies the triggering
run's canonical workflow path, event, main branch, exact SHA and success, requires the merged
commit to be current `origin/main` (a concurrent main advance fails closed rather than silently
skipping post-merge validation), validates the classification artifact and its base as a
first-parent ancestor of the exact commit, and establishes the last successfully deployed
production baseline from canonical `deploy-production.yml` history. The latest completed
production deployment must be successful, the artifact base must descend from that deployed
baseline, and the trusted classifier must classify the complete range from the last deployed
production commit to the exact head as `RCA-2`. This prevents a later low-risk merge from
auto-deploying an earlier unvalidated core commit that happens to sit before its merge base
(any core change since the last production deployment blocks fast-track until a reviewed
deployment). It then runs `deployment/qa/validated-commit-gate.sh` for the exact SHA (which
proves a canonical main `push` or `workflow_dispatch` `PR runtime gate` success for that SHA;
baseline and artifact provenance are verified by auto-deploy), refuses if a production deployment
is already queued or running, and dispatches the canonical `deploy-production.yml` workflow for
the exact SHA. It never runs deploy scripts directly.
Because a `workflow_dispatch` gate run created by `GITHUB_TOKEN` does not produce a downstream
`workflow_run` event when it completes, the trusted auto-merge job itself waits for its exact
post-merge gate run, requires success, and then invokes the same shared
`deployment/qa/rca-auto-deploy-verify.sh` dispatcher. Auto-merge jobs are serialized through one
non-cancelling `rca-auto-merge-main` concurrency group.

`rca-guard.yml` uses `pull_request_target`, which GitHub restricts on public repositories by
default. Repository Actions policy `RCA trusted guard pull_request_target only` (id 34093) allows
that event only for `.github/workflows/rca-guard.yml`; it does not grant any extra workflow
permissions.

## Scheduled comprehensive regression

`.github/workflows/scheduled-regression.yml` runs weekly at Monday 03:00 UTC
(low-activity window) and can be dispatched manually. It calls the reusable
`pr-runtime-gate.yml` with `full_regression: true`, which forces RCA-3 and runs the complete
platform regression (including components not exercised by the lightweight path). It:

- records the run result, SHA, URL and timestamp in the step summary and the
  `scheduled-regression-report` artifact (retained 90 days);
- writes the repository variable `RCA_LAST_SUCCESSFUL_REGRESSION` on success (best-effort;
  workflow history and artifact remain durable records) and closes older failure issues;
- creates an assigned maintainer issue with the run URL and artifact details on failure;
- causes trusted auto-merge/auto-deploy to block while the latest completed scheduled
  regression is not successful.

It is not a substitute for pre-deploy checks; it supplements them.

## Production deployment reliability

`deployment/production-deploy.sh` and `deploy-production.yml` retain the existing exact-SHA
validation, preflight database export, maintenance mode, staged package syntax/checksum
verification, atomic directory swaps, pre-commit trap rollback, migration and identity
verification. Phase 1 adds:

- **Host-level lock**: `.deployment.lock` under the private backup root via atomic `mkdir`
  in both deploy and guarded rollback; a concurrent deploy fails closed.
- **Database compatibility record**: before/after schema and complete
  `dzn_platform_completed_migrations` snapshot; `db_compatibility` is `unchanged` only when both
  are identical, otherwise `migrated`.
- **Cache invalidation**: WordPress `cache flush` after verified deploy and after rollback;
  build identity remains the version ID.
- **Audit history and previous release**: append-only `deployment-history.jsonl` outside
  `public_html`; the newest complete backup (with `application-files.tar.gz`, `database.sql`
  and `before.json`) remains the previous-release rollback point; the verified release
  tarball, checksum and manifest are uploaded as `production-release-<sha>` for 90 days.
- **Guarded automatic application rollback**: after a confirmed post-deploy smoke failure,
  `production-rollback-decision.sh` permits file rollback only when the deployment committed and
  `db_compatibility == unchanged`. `production-auto-rollback.sh` re-proves schema/migrations
  equality with the pre-deploy snapshot, verifies the live build is the failed deployment and
  backup build matches `before.json`, restores only application files atomically under
  maintenance, verifies the restored build, flushes caches, records `auto_rolled_back` and
  deactivates maintenance. **It never restores a database and never reverses a migration.**
  Schema-changing or failed/unknown migrations stay in maintenance for operator restore per
  `docs/BACKUP-ROLLBACK-RUNBOOK.md`. Restore-point remains operator-only and never runs in CI.
- **Failure notifications**: failed deployment runs create a maintainer issue containing the
  run URL, deployment/release artifacts and rollback record.

## Baseline and measured timing

Baseline before Phase 1 (2026-12-15/16): PR runtime gate 306–559 s total across 22 jobs
(required runtime jobs individually 111–324 s; heavy Docker pulls repeated in 18 jobs);
production deploy 141–144 s.

Measured after Phase 1/2 (2026-12-16, same GitHub-hosted runner pool):
- **Full RCA-3 coverage is preserved, not shortened.** The full PR gate on `b2522c16` (PR #1165) took 7 m 46 s (466 s) including the Finance runtime (7 m 14 s) and all required jobs; the Phase 2 Configuration Centre PR runs the same full gate. Removing duplicate source-contract commands and parallelising Docker pulls keeps full-suite wall time in the existing 5–9 minute range.
- **RCA-2 fast PR gate:** 48 s on `f6dbd2fd` (PR #1164) and 83 s on `0e5096cc` (PR #1169), versus 306–559 s baseline; 16 non-required heavy runtime jobs are skipped and the five required checks complete through explicit fast-path verification steps, while `RCA trusted guard` independently classifies the base-branch diff.
- **End-to-end accelerated path:** on PR #1169 the PR gate ran 03:58:12–03:59:35 UTC (83 s); trusted auto-merge ran 03:59:37–04:00:55 (merged 03:59:50); the post-merge `PR runtime gate` on main took 53 s (03:59:53–04:00:46); the canonical production deploy was dispatched at 04:00:52 and completed at 04:03:35 (163 s), including smoke and deployment record. Total from PR gate start to production success was about 5 m 23 s; the bot-driven merge plus post-merge gate plus deploy added about 3 m 45 s beyond the PR gate.
- **Production deploy reliability overhead:** the Phase 1 deploy script deployed `df21ec9a` in 163 s (2 m 43 s) versus 141–144 s baseline, adding the host lock, migration-compatibility snapshot, cache flush, deployment history, immutable release artifact and smoke evidence record.

## Rollback of Phase 1 itself

Reverting the Phase 1 commit/PR restores the prior workflows and deployment script via the
normal GitHub merge path; no production database change is required. If a production deploy
fails, use the guarded automatic rollback where database compatibility is unchanged, otherwise
keep maintenance enabled and follow `docs/BACKUP-ROLLBACK-RUNBOOK.md` through the existing
operator restore procedure.
