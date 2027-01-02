# AGENTS.md — Delnavazan agent contract

Version 3.2 · effective 2026-11-16 · RCA Phase 1 addendum 2026-12-16 · dual-model review addendum 2026-12-17

This file is the single, shared contract for AI work in this repository. **OpenCode (DeepSeek) is
the sole execution agent**: it develops, reviews, merges and releases, and may run several sessions
in parallel. External agents — Codex, ChatGPT, GitHub Copilot, Claude and any future tool — are
**advisory only**: they may read the repository, plan and comment, but they never execute.

The retired two-agent prompts ("Prompt 1" for OpenCode, "Prompt 2" for Codex) are superseded. If an
old prompt, habit or default behaviour conflicts with this file, this file wins.

The project-level OpenCode `reviewer` subagent (§1.6) is an internal read-only OpenCode agent
within this sole execution authority, not one of the external advisory agents described above.

## 0. Session acknowledgement

At the **start of every primary execution session** (`build`), before any edit:

1. Read this file in full.
2. State in your first reply that you are the sole execution agent, name the session and the branch:
   - `Acknowledged AGENTS.md v3.2 — OpenCode: sole execution agent, session <id>, branch <branch>`
3. Confirm the branch you are on. If the branch does not match the rules below, stop and fix
   the branch before touching files.

The read-only `reviewer` subagent (§1.6) is not an execution session: it reads this contract for
the applicable review requirements, does not state execution acknowledgement, and never changes
branches. If it detects a branch or contract mismatch, it reports the mismatch as a finding or
`BLOCKED` in its review report.

Working directory or execution environment does not change these rules. They apply on the host and in GitHub Actions.

## 1. Roles

### 1.1 OpenCode — sole execution agent

OpenCode holds development, review, merge and release authority, and may run several sessions in
parallel (see §1.4). GitHub branch protections, required status checks, the protected `production`
environment and GitHub Actions remain the enforcement and execution authority; this file describes
how OpenCode must use them.

**Development**

- Work on short-lived feature branches from current `origin/main`; never push directly to main.
- One concern per PR. Keep diffs reviewable and inside the stated scope.
- Run the checks in §2 that apply to the diff before pushing.
- Open the pull request with the template: scope, checks and the environment that ran them, risk,
  rollback, the trusted RCA classification and justification (workflow artifact/comment), any
  controls changed, and the session that executed it.

**Review**

- Every change gets a recorded self-review before merge: read the full diff, confirm the scope is
  what the PR claims, confirm the checks are the ones the diff needs, and look specifically for
  authority, migration, payments, identity/privacy, concurrency, destructive-operation, calendar
  and production-surface risk.
- The self-review record lives in the PR body: what was verified, at which head SHA, and what was
  deliberately not verified and why.
- Comprehensive changes and debugging tasks also receive the independent native `reviewer` subagent
  verdict for the exact reviewed revision before merge (§1.6). The implementer addresses valid
  blocking findings, reruns affected checks and records the verdict, reviewed revision and finding
  disposition in the PR body beside the self-review record. Reviewer execution failures (model
  unavailable, authentication/API/transport error, timeout, or an empty/malformed/missing-verdict
  response) follow the bounded retry/fallback and completion threshold in §1.6; they are never
  approval. Comprehensive/debugging work can merge without `APPROVED` only through one of the two
  separate completion paths in §1.6, and the PR body must record the applicable evidence before
  merge. Under the bounded fallback/unavailability threshold (no usable verdict), record the
  attempted revision(s) for the exact candidate head SHA being completed (material revision changes
  cannot inherit prior fallback exhaustion or a prior five-cycle exception), invocation/child
  session identifiers or "no child ID received" with the native evidence resolving the original
  invocation's terminal state and child state, any stalled-invocation operator observation/recovery
  evidence, the bounded fallback outcome and error/unusable-output evidence, configuration and
  availability verification and single retry or documented no-retry reason, exact-head green
  required GitHub check evidence, resolved review threads, residual risk, and the explicit statement
  **no usable verdict; not approval**. Under the five-cycle exception, record the final substantive
  review attempt bound to the exact candidate head SHA, the five substantive cycles and their
  usable verdicts (including the final non-approval verdict), the unresolved findings with
  disposition, underlying cause and recommended follow-up, exact-head green required GitHub check
  evidence, resolved review threads, residual risk, and that the cycle limit was reached and the
  outcome is **not approval**; this path does not require fallback exhaustion or an unusable
  verdict. The attempted review must never be presented as approval or as a reviewer verdict. The
  handoff retains the same path-specific evidence (§4). Simple changes and minor
  fixes do not trigger the native reviewer; their self-review and mandatory CI are sufficient, and
  the PR records why the change is minor. The native review supplements the self-review and required
  CI; it never replaces them or GitHub protections.
- Advisory review from Codex, Copilot, ChatGPT or a human is welcome and should be recorded (§1.2),
  but it is evidence, not a gate. Do not block a release waiting on a reviewer that may not respond.

**Merge**

- Merge only when every required check is green for the exact head SHA on a strict up-to-date head
  and every review thread is resolved.
- Merge through the normal GitHub merge. The ruleset's administrator bypass is an emergency tool
  only; if it is used, record why in the PR and in the release report.
- Never merge around a failing, pending or skipped required check.

**Release**

- Dispatch only the canonical Deploy production workflow from `main` with the full current `main`
  SHA, and verify the exact SHA, run result, production smoke and deployment record before
  reporting success.
- Dispatch the host-tooling install only through
  `.github/workflows/install-production-host-tooling.yml`, from `main`, with the exact `main` SHA
  and the `INSTALL_HOST_TOOLING` token. It installs the reviewed backup/restore scripts, the
  read-only backup-health monitor and the pre-deployment cutover uploader, holds a host-local
  exclusive lock and performs one checked crontab read (distinguishing confirmed absence from
  read failure), preserves unrelated jobs, plans the missing daily full, hourly database-only and
  hourly health host cron lines, rechecks the crontab is unchanged immediately before one write,
  and verifies the read-back matches the full intended content before taking one rollback point.
  External crontab edits must not run concurrently with the install; it cannot restore, and restore
  stays an operator action (§2).
- Do not dispatch a second production deployment while one is queued or running. On failure,
  diagnose and use the documented guarded retry or rollback procedure. Production deploy, guarded
  automatic rollback and operator restore share the host mutation lock
  `$(dirname "$DZN_ROOT")/.dzn-production-mutation.lock` across mutation and maintenance so they
  cannot overlap or clear each other's maintenance state; keep the deployment lock and restore lock
  controls in place. A failed restore after database import has started writes a durable sibling
  recovery hold `.dzn-restore-recovery-required` for canonical production (non-canonical drills
  use a target-specific fixed-length SHA-256 canonical-root digest suffix published atomically
  without following marker symlinks, so they never alter the production hold); deploy
  and automatic rollback check the production hold under the shared lock and refuse until an
  operator verifies recovery and removes it (only a successful matching restore clears it).
- Do not access or disclose deployment secrets, and do not run direct production deploy scripts or
  production writes outside audited GitHub workflows.
- Corrective production commands are dispatched the same way: from `main`, in the protected
  `production` environment, bound to the exact source and deployed SHA, with a read-only report
  first, a verified database export, the report fingerprint and the command's confirm token. Only
  the commands enumerated in §2 may be dispatched. A session never runs one directly, never opens
  an interactive production shell, and reports every dispatched correction with its run URL and
  resulting audit event.
- A docs-only or test-only merge does not need a production dispatch; say explicitly in the handoff
  whether production was redeployed and which SHA it serves.

**Governance**

- Changes to `.github/workflows/**`, `deployment/**` or this file need their own PR, a written risk
  note, and a self-review that states exactly which controls change.
- Keep this file in sync with the live repository settings (§6). A control described here that is
  not actually enforced is a defect in this file.

### 1.2 External agents — advisory only

Codex, ChatGPT, GitHub Copilot, Claude and any other external tool are **advisory**. They may be
pointed at the repository to plan, review or audit, and may comment on pull requests and issues.

- They are never the executing identity: no write credentials, no branch pushes, no merges, no
  workflow dispatches, no production access.
- Their findings are advice. OpenCode re-verifies every accepted finding in the working tree and in
  CI before acting on it, and records where the advice came from.
- An advisory review never substitutes for the self-review record or for green required checks.
- Do not install or re-enable an agent's coding integration — for example the Copilot coding-agent
  environment or a Codex cloud workspace — without a governance PR that updates this section.

### 1.3 Enforced GitHub controls

These controls live in repository settings, so they hold even when a session misbehaves:

- **Ruleset `Protect main`** (active): blocks deletion and non-fast-forward pushes, requires a pull
  request, requires the mandatory status checks (`PHP source contracts`, `Stripe runtime E2E`,
  `Post-intro runtime lifecycle`, `OAuth scope MariaDB regression`, `Booking stress runtime and
  fairness`, and `RCA trusted guard`) on a strict up-to-date head, and requires review threads to be
  resolved. `RCA trusted guard` is emitted by the trusted `pull_request_target` workflow
  `.github/workflows/rca-guard.yml`, which checks out only the base commit and classifies the PR diff
  with the base-branch classifier; it prevents a PR from downgrading its own risk by editing the
  classifier or required workflow. GitHub restricts `pull_request_target` on public repositories by
  default; repository Actions policy `RCA trusted guard pull_request_target only` (id 34093) allows
  exactly that event only for `.github/workflows/rca-guard.yml`. Approval and code-owner
  requirements are off: the repository has one write identity, so an approval gate could only be
  satisfied through an administrator bypass, which enforces nothing. The review record is the PR
  self-review instead.
- **`production` environment**: deploys are restricted to `main` by an explicit branch policy, and
  administrators cannot bypass the environment. Required reviewers are off for the same reason as
  above; the dispatched SHA and the deployment record are the release evidence.
- **`admin` bypass** on the ruleset: retained for emergency recovery, audit-logged, and not part of
  the normal path. A merge that needs it is a signal to fix the branch, not to bypass again.

**Residual risk.** The gate is now "required checks + recorded self-review + audit log" rather than
second-person review. Anyone holding the owner token — or any session it runs — can change `main`
and production. Two controls restore a human gate without touching workflows: add required
reviewers to the `production` environment, or add a second GitHub identity with write access and
turn the ruleset approval requirement back on. Record whichever is in force here when it changes.

### 1.4 Multi-session operation

Several OpenCode sessions may work at once. Sessions are parallel lanes of the same authority, not
separate authorities, so they must not collide:

- One session owns one branch and one PR. Check `git ls-remote --heads origin` for an existing
  branch before starting; reuse or coordinate rather than duplicating work.
- Use a separate `git worktree` per concurrent session, and never edit another session's working
  tree, branches or uncommitted files.
- Name branches `<area>/<slug>-<yyyymmdd>` and state the session in the PR body
  (`Session: <short id or slug>`).
- Only one production deployment may be queued or running at a time across all sessions; check
  `gh run list --workflow deploy-production.yml` before dispatching.
- A session that finds unreviewed work from another session in its scope stops and reports it
  instead of overwriting it.
- Merge order follows readiness — green checks and a complete self-review — not the order branches
  were opened.

### 1.5 Rapid Change Architecture (RCA) and configuration-first operation

The full operating model is in `docs/engineering/RCA-RAPID-CHANGE-ARCHITECTURE.md`.

- **RCA-1 operational configuration:** a supported operational change (homepage/help text,
  announcements, visual tokens/logo/icon, policy wording, translation terms, navigation labels,
  dashboard density, reminder intervals, eligible feature flags, and the delegated notification
  copy and regional-price authorities) is performed through the unified **Academy Configuration
  Centre** inside the existing Delnavazan dashboard (`Delnavazan` → `Configuration Centre`,
  slug `dzn-configuration`), or through the authorised automation interface with the same
  validation, draft→preview→publish lifecycle, version history, concurrency checks and audit
  path. It needs no branch, PR or deployment and must never be done by direct production
  database editing. **Config-first:** when Hamed requests a supported operational change,
  execute the authorised config operation instead of starting a development workflow.
  - **Admin lifecycle:** only an Administrator with `dzn_view_configuration` may read, with
    `dzn_manage_configuration` to save/discard drafts and `dzn_publish_configuration` to
    publish/restore. Drafts are private and invisible to production; previews use proposed
    values; publishing validates every value atomically, rejects stale/draft-version conflicts,
    requires a reason, and requires explicit confirmation for sensitive values (pricing,
    contact/logo, and other flagged keys). Version history is append-only; restoring an old
    version creates a new audited version and never deletes history or changes completed
    transactions, accepted arrangements, invoices, payment plans or enrolments.
  - **Delegated authorities:** Notifications reuses `NotificationTemplateLibrary` and
    `NotificationCatalogue` (local copy edits never imply Meta approval; provider mappings and
    approval state stay in the existing notification centre), and Pricing reuses
    `RegionalPricingService` append-only effective rows prospectively. The Configuration Centre
    never creates a second notification or pricing store and never exposes secrets or
    unrestricted CSS/JS/PHP editors.
  - **Authorised automation:** authenticated REST routes under
    `delnavazan-platform/v1/configuration/*` (capability + logged-in permission callbacks;
    `dry_run`, `expected_versions`, `idempotency_key`, `confirm_sensitive`) and WP-CLI
    `wp dzn-config <catalogue|get|validate|draft|publish|history|restore|pricing|notification> --user=<administrator>`
    use the exact same service/delegates. Publishing requires a reason (and `--confirm-sensitive`
    where flagged), supports `--dry-run`, `--idempotency-key` and `--expected-versions`, and
    writes the central audit trail. Initial instructions: `docs/engineering/CONFIGURATION-CENTRE.md`.
  - **Schema/data:** additive migration `101_configuration_centre` (Schema 65) creates the four
    `dzn_configuration_{values,versions,drafts,commands}` tables and grants the three capabilities
    only to the Administrator role. Existing hardcoded defaults remain fallback values until an
    authorised value is published, so behaviour is unchanged by migration alone.
- **RCA-2 low-risk presentation:** only the narrow presentation allowlist in
  `deployment/qa/rca-classifier.sh` (safe CSS in `theme/assets/css/` or `platform/assets/css/`,
  and verified raster images in `theme/assets/images/` or `platform/assets/images/`). It uses the
  accelerated trusted pipeline: lightweight RCA-2 checks and targeted CSS contract, all gate
  required check names completing successfully, trusted default-branch auto-merge and canonical
  auto-deploy. No full AI review conversation is required; the deterministic review record is the
  PR classification artifact/comment.
- **RCA-3 core and protected changes:** everything outside the narrow allowlist, including
  business logic, booking, enrolment, payments, schemas/migrations, auth, permissions, financial
  calculation, attendance, APIs, notification delivery infrastructure, timezones, CI/CD,
  classifier rules, security, config publishing/validation, JavaScript, PHP, theme.json, tests,
  docs and governance files. It keeps the complete full PR runtime gate and safeguards.
- **Classification authority:** classification is deterministic in
  `deployment/qa/rca-classifier.sh`, reads changed files/content (including deletions, renames
  and mode/type changes), ignores PR labels/titles/agent declarations, applies mixed-highest, and
  fails closed to RCA-3 when uncertain or when the trusted base-branch classifier is unavailable.
  An RCA-2 may be escalated to RCA-3; there is no downgrade or agent override. Changes to
  `.github/workflows/**`, `deployment/**`, `platform/runtime/**`, `services/**`, `tools/**`,
  `docs/**`, `AGENTS.md`, tests, classifier rules, or required checks are always RCA-3.
- **Trusted acceleration workflows:** `.github/workflows/rca-guard.yml` (trusted
  `pull_request_target` base-only classifier guard), `.github/workflows/rca-auto-merge.yml`
  (default-branch `workflow_run` verification of exact-head required checks + scheduled regression
  health, normal GitHub merge for RCA-2 only, then dispatch of the canonical post-merge
  `PR runtime gate` on `main` with the verified pre-merge first-parent `base_sha` because
  `GITHUB_TOKEN` pushes do not trigger push workflows), `.github/workflows/rca-auto-deploy.yml`
  and the shared `deployment/qa/rca-auto-deploy-verify.sh` (default-branch verification for a
  main push or verified post-merge `workflow_dispatch` gate run: full classification artifact +
  deployed production baseline + first-parent provenance + RCA-2 reclassification since the last
  successful production deployment + validated-commit gate + no concurrent deploy check, then
  dispatch of canonical `deploy-production.yml`). Because a `GITHUB_TOKEN`-created
  `workflow_dispatch` gate run does not trigger a downstream `workflow_run` event, the trusted
  auto-merge job waits for its exact post-merge gate run and then invokes the same shared
  dispatcher under a global non-cancelling auto-merge concurrency group. Also
  `.github/workflows/scheduled-regression.yml` (weekly Monday 03:00 UTC full RCA-3 regression with
  durable report artifact and maintainer failure issue; blocks fast-track while unresolved). Both
  `rca-auto-merge.yml` and `rca-auto-deploy-verify.sh` require exactly one JSON top-level object whose
  `.workflow_runs` is an array (and its first entry an object when present), failing closed on empty,
  invalid, multi-document, missing, null, malformed or non-array metadata before evaluating regression
  health. A
  workflow_dispatch `base_sha` is accepted only on `refs/heads/main` and only for a prior
  first-parent main commit; any other dispatch fails closed as RCA-3.
- **Deployment reliability:** production deploys use the host lock, database-compatibility
  snapshot, cache flush, append-only deployment history, immutable release artifact, previous
  release backup, guarded automatic application rollback only when the database is proven
  unchanged, and failure notifications. Automatic rollback never restores a database or reverses
  a migration; schema-changing or unknown migrations remain in maintenance for operator restore per
  `docs/BACKUP-ROLLBACK-RUNBOOK.md`.

### 1.6 Dual-model implementation and independent native review

OpenCode uses one project-level persistent configuration for a two-model workflow built only from
native OpenCode agents and subagents. There is no external orchestrator, daemon, server or
application-code change.

- **Implementer / sole execution authority:** the default primary OpenCode agent is `build`, using
  `deepseek/deepseek-flash` (DeepSeek Flash). It owns investigation, requirement analysis, planning,
  implementation, migrations, tests, debugging, git operations, PR preparation, CI monitoring and
  authorised merges/releases. It must not treat its own self-review as the independent review.
- **Independent reviewer:** project subagent `reviewer` (`.opencode/agents/reviewer.md`) uses
  `openai/gpt-6.2-sol` (GPT-6.2 Sol) and runs with its own child session context via the native
  `subagent` tool. It is internal to OpenCode and read-only; it is not an external advisory agent
  under §1.2 and has no independent execution authority.
- **Configuration:** root `opencode.jsonc` sets the default model and default primary agent and
  approves delegation to `reviewer`; `.opencode/agents/reviewer.md` defines the reviewer model,
  system prompt and permission rules; `.opencode/commands/dual-review.md` provides the manual
  `/dual-review` entry point (using a unique name avoids the built-in `/review` command); versioned
  verification evidence lives in
  `docs/engineering/DUAL-MODEL-REVIEW-VERIFICATION-20261217.md`. Changes to these files are
  governance changes under §1.1.
- **Temporary reviewer substitution (Administrator authorisation 2026-12-24):** while the primary
  GPT-6.2 Sol reviewer is unavailable because of its weekly usage limit, the Academy Administrator
  authorised a separate fresh OpenCode session as the temporary independent reviewer. By subsequent
  Administrator instruction on 2026-12-24, all temporary reviews from that point until ChatGPT
  becomes available must use **DeepSeek V4.1 Flash 1214 max (`deepseek/deepseek-flash#max`) only**;
  earlier temporary `deepseek-v4-pro#max` verdicts remain recorded as temporary substitution.
  Project agent
  `deepseek-reviewer` (`.opencode/agents/deepseek-reviewer.md`, `mode: all`) implements the same deny-by-default
  read-only permissions, preflight/evidence requirements, review dimensions and response format as
  `reviewer`; root `opencode.jsonc` approves delegation to it. Temporary verdicts must be recorded
  explicitly as **DeepSeek independent-session review (temporary substitution)** with the exact
  model used, never as GPT-6.2 Sol approvals, and this authorisation does not waive findings,
  testing requirements, production safeguards or programme acceptance criteria. The primary
  `reviewer` configuration and GPT-6.2
  model remain unchanged and are primary again as soon as access returns; at that point conduct a
  consolidated cross-model review of high-risk changes and material decisions made during the
  temporary substitution, reusing existing evidence and resolving any substantive discrepancies.
  The authoritative authorisation, scope and return procedure is
  `docs/engineering/orp/22-TEMPORARY-DEEPSEEK-REVIEWER-AUTHORISATION.md`.
- **Enforced reviewer restrictions:** the reviewer's OpenCode permission array denies all actions by
  default, then allows only native `read`/`glob` with no shell commands at all. Native `read` is
  narrowed to explicit project surface files/directories (`AGENTS.md`, `README.md`,
  `opencode.jsonc`, `.tool-versions`, and files under `.github/`, `.opencode/`, `.devcontainer/`,
  `acceptance/`, `deployment/`, `docs/`, `legacy-review/`, `platform/`, `services/`, `theme/` and
  `tools/`); direct environment-file reads (`*.env`, `*.env.*`) are denied again by final denies and
  glob returns paths only. Native `grep` content search is deliberately not granted because it
  returns file contents across paths without enforceable exclusions. All shell commands — including
  `git`, `gh`, `pwd`, `ls` and repository scripts such as `tools/ci/check.sh` — are denied: Git can
  invoke configured clean/smudge filters, external diff/textconv helpers, an FSMonitor hook, a
  signature verifier (`gpg.program`), lazy fetch/transport or index/object writes even with limiting
  flags, and `gh` returns free-text bodies/commit messages or repository-discovery output that
  cannot be sanitized by the reviewer; `pwd`/`ls` are withheld as unnecessary when native `glob`
  lists allowed paths. Edits, external directories, Code Mode, subagents, web access, MCP tools,
  skills and questions are denied. **Verified runtime limitation:** OpenCode read-permission matching
  evaluates the requested lexical path and does not resolve symlink targets; a symlink inside an
  allowed directory can therefore read its target even if the target path would be denied. The
  reviewer must not be represented as a strict symlink/secret-exfiltration boundary. Before any
  native read, the parent must supply actual filesystem preflight evidence tied to the exact
  revision and config hashes: canonical worktree root path with no symlinked path components; a
  no-follow filesystem scans of the whole worktree (excluding only `.git`) showing zero symlinks of
  any kind and zero files/directories of other special types, including ignored and untracked
  entries, with each scan's exit status 0 and empty stderr diagnostics recorded (empty stdout alone
  is insufficient because a traversal error can produce empty stdout alongside stderr diagnostics);
  complete separate working-tree/staged/untracked/index status; and confirmation that the
  review scope contains no environment-file contents. An index-only Git mode `120000` check is
  insufficient because it misses working-tree replacements, ignored/untracked symlinks and
  symlinked directory components. The reviewed snapshot must remain stable during review. If this
  actual-filesystem preflight or sanitized evidence is missing or unsafe, or either scan did not
  complete with exit status 0 and empty stderr diagnostics, the reviewer performs no native reads
  and returns `BLOCKED` with the missing/unsafe evidence recorded in remaining risks.
  Because the reviewer has no shell, Git, GitHub CLI or content-search tool, it relies on native
  `read`/`glob` on verified allowed worktree files and parent-supplied, sanitized Git/CI evidence — a
  complete diff with environment-file contents excluded in readable chunks, complete
  working-tree/staged/untracked/index status, full whitespace results tied to the exact revision,
  commit-history/show metadata, PR/CI results and test results — and reports missing sanitization or
  evidence in remaining risks or `BLOCKED`. This is a procedural safeguard, not OpenCode path
  confinement. It cannot modify source, configuration or governance files, commit, push, merge,
  deploy, query or mutate production data, or alter its own configuration. Prompt rules supplement
  but never replace permissions.
- **Review trigger scope:** automatically invoke the independent native `reviewer` only for
  comprehensive changes and debugging tasks. Comprehensive changes include cross-cutting or
  multi-file behavioral changes, schema/migrations, student enrolment/intro lifecycle/booking/
  scheduling/teacher availability, payments/financial reconciliation/instalments, notifications,
  classroom/attendance/recording/playback, account permissions/auth, background jobs/external
  integrations, concurrency/transactions/idempotency/partial-failure recovery, and changes to CI,
  workflows, deployment, security, governance or OpenCode configuration. Debugging is in scope when
  investigating complex failures or incidents whose cause spans components or involves races, data
  integrity, payments, production incidents or unclear system behavior. Do not trigger the reviewer
  for simple changes or minor fixes: typo/spelling/copy-only corrections, comments,
  formatting/whitespace, trivial isolated one-line changes with unambiguous behavior covered by
  existing tests, or small documentation/config text edits that do not affect governance, security,
  runtime behavior or CI. For changes where review is not triggered, the implementer records in the
  PR that the change is simple/minor and relies on self-review plus mandatory CI. When uncertain
  whether a change is comprehensive, prefer review for anything touching a protected or high-risk
  domain.
- **Automatic review workflow:** for a comprehensive change or debugging task, after the implementer
  investigates the requirements and architecture, implements a meaningful unit of work and runs the
  applicable checks, it automatically invokes the `reviewer` through the native `subagent` tool (the
  operator can also invoke `/dual-review` manually). It provides the original requirements,
  governance constraints that apply, implementation scope, branch, exact revision identifier, changed
  files, a complete sanitized diff with environment-file contents excluded (in readable chunks when
  large), actual filesystem preflight evidence tied to the revision and config hashes (canonical
  root path with no symlinked components; no-follow whole-worktree scans excluding only `.git` with
  zero symlinks and zero other special file types, including ignored/untracked entries, and with
  captured exit status 0 and empty stderr diagnostics for each scan — empty stdout alone is
  insufficient because a traversal error can omit stdout while reporting errors on stderr; no
  environment-file contents in scope; stable snapshot during review), complete sanitized
  working-tree/staged/untracked/index status, full whitespace check results tied to the exact
  revision, sanitized commit-history/show metadata, PR/CI results, test/check results with
  environment, known limitations, and any previous findings with their disposition. It waits for the
  verdict within a bounded review window; it does not proceed to merge or the next phase on the
  assumption of approval, unless the cycle-limit/unavailability completion threshold below is met
  with green required GitHub checks. In later rounds it reuses the reviewer child session returned
  by the native tool where supported to preserve review context and reduce tokens.
- **Independent assessment:** the reviewer must inspect the actual repository implementation,
  parent-supplied sanitized diff, complete sanitized status and whitespace evidence, worktree files,
  tests and evidence rather than only the implementer's summary. It assesses (1) compliance with the
  original requirements, (2) functional correctness, (3) architectural consistency, (4) security
  vulnerabilities, (5) data integrity, (6) transaction boundaries/atomicity, (7) concurrency/races,
  (8) idempotency, (9) error handling/recovery, (10) regression risk, (11) backward compatibility,
  (12) test adequacy, (13) production readiness, (14) operational resilience and (15) unnecessary
  complexity/technical debt. It pays special attention to Delnavazan domains: student enrolment,
  introductory lesson lifecycle, booking/scheduling, teacher availability, payment/financial
  reconciliation, instalment schedules, notification delivery, classroom access, attendance,
  recording/playback, account permissions, background jobs, external integrations and recovery from
  partial failures.
- **Required reviewer response:** verdict (`APPROVED`, `CHANGES_REQUIRED` or `BLOCKED`); reviewed
  branch; exact commit SHA or verifiable identifier for uncommitted changes; scope reviewed;
  findings and severity (`P0` critical, `P1` high, `P2` medium, `P3` low, `ADVISORY` non-blocking);
  relevant file/line references; supporting evidence; required corrective actions; recommended
  implementation approach; required verification tests; remaining risks. `APPROVED` applies only to
  the exact implementation and revision reviewed; material changes after approval invalidate it and
  require another review. A missing/failed reviewer response is never approval.
- **Correction loop:** address all valid blocking findings, rerun affected tests/checks, update the
  review record and automatically resubmit the revised implementation to the reviewer; repeat until
  `APPROVED` or the completion threshold below applies. Where the reviewer offers multiple
  acceptable approaches, automatically use the reviewer's recommended approach unless it conflicts
  with architecture, security or business policy. If the implementer disagrees, it must provide
  technical evidence and request reconsideration; never silently dismiss, downgrade or bypass a
  finding. Escalate unresolved disagreements only when no technically justified resolution exists,
  preserving the work and findings for the administrator.
- **Reviewer execution failures and fallback:** distinguish a reviewer execution failure from a
  substantive `BLOCKED` verdict. An execution failure is a reviewer call that cannot start, reports
  model unavailable or authentication/API/transport failure, times out or fails to return within the
  bounded review window, or completes with an empty, malformed or missing-verdict/missing-required-
  fields response. Before delegating, the primary records an attempt identifier, the exact revision,
  the start time and the wait deadline/review window. The native `subagent` tool returns the child
  session ID when it returns; record that child session ID then. If the call fails, errors or times
  out before returning a child session ID, record "no child ID received" — this is **not** confirmed
  non-start, because the service may have created the child before the response was lost. The tool
  reports completion asynchronously, and the primary regains control as soon as it returns the child
  session ID; the primary must not block indefinitely, may do only non-overlapping work while
  waiting, and must not treat a pending call as approval. When no child ID was received, the primary
  must first use available native session evidence (the local OpenCode service session list/status
  API filtered by parent session, creation time and attempt title/prompt correlation, or any other
  supported native service query) to determine whether a child was created and whether it is still
  running. If such a child is found, apply the deadline/interrupt/confirm-stopped procedure below to
  close it. If the primary cannot establish that the original invocation can no longer create or
  start work, that no child was created, or that any created child has stopped, the child/attempt
  state is unknown: the primary must stop and notify the administrator, must not
  start a retry, must not continue to completion, and must not treat the attempt as closed. An empty
  child-session query alone cannot establish that the original invocation can no longer create or
  start work: after a transport failure a request can still be pending server-side. Closure requires
  native evidence that the original invocation can no longer create or start work (a correlated
  terminal response, confirmed cancellation/interruption or equivalent native evidence) together
  with either proof that no child exists (confirmed terminal non-start) or accounting for every
  plausible matching child and confirming it stopped/idle. Stopping one candidate while another
  remains unresolved, or an empty child lookup while the original request may still create or start
  a child, leaves the child/attempt state unknown and does not close the attempt.
  The installed OpenCode runtime has no automatic timeout on native
  subagent calls. If the native `subagent` invocation itself does not return control (no child
  session ID is returned) before the deadline, the primary is blocked inside that call and cannot
  invoke shell/API commands itself; the runtime does not automatically interrupt a blocked native
  invocation at the deadline. This stalled-invocation state is distinct from a running child with a
  known child ID. The operator/administrator must observe the stalled primary session through the
  native service/session status and stop or recover it via the existing native service, CLI or
  process interruption. Once control returns, the primary must use native session evidence to
  determine whether a child was created and apply the child interrupt/confirm-stopped procedure
  below to any child found. Until the invocation and any children are resolved as closed, the
  attempt remains unknown: do not retry, do not complete, and notify the administrator. Any late
  completion or verdict from a stalled, recovered, expired, interrupted or unknown-state attempt is
  disregarded/rejected and can never supply approval; never claim automatic timeout recovery for a
  blocked call. Record the observer/operator intervention and recovery evidence with the fallback
  record. The local OpenCode service API exposes `POST /api/session/<child-id>/interrupt`
  (`session.interrupt`, no request body, optional `resume` query) to stop a running session in the
  server process; if the deadline passes, the primary records the timeout as an execution failure,
  calls that existing API, records whether the response reported `interrupted: true` or `false`,
  and confirms the child stopped/idle through the session status/GET and/or the experimental wait
  endpoint, together with native evidence that the original invocation can no longer create or
  start work, before closing the attempt. Any completion or verdict arriving from an expired,
  interrupted or unknown-state attempt is disregarded/rejected and can never supply approval. If
  the primary cannot invoke the API or cannot confirm the child stopped or the original invocation
  can no longer create or start work, it records the limitation, treats the state as unknown, and
  stops and notifies the administrator rather than claiming timeout recovery or continuing to
  completion. Confirming an attempt closed clears only the
  attempt-closure gate and permits the bounded fallback decision below; it does not by itself
  authorize completion, which still requires the completion threshold below. After an execution
  failure attempt has been confirmed closed (native evidence proves the original invocation can no
  longer create or start work and either no child was created or every plausible matching child is
  accounted for and confirmed stopped/idle), the primary must apply one bounded fallback decision:
  after verifying configuration
  and availability, perform at most one fresh retry within a fresh bounded review window. Start a
  fresh child for an execution-failure retry unless native evidence can unambiguously correlate
  the result to the new invocation; ordinary correction-round reuse of a child with an accepted
  substantive verdict remains supported. Accept a reviewer verdict only when it is positively
  attributed to the current, unexpired invocation and the exact revision reviewed; separately
  matching child ID and revision across invocations is insufficient when the result could belong
  to an expired attempt. Record the attempt identifier, invocation/child session identifier or
  "no child ID received" with the native evidence resolving the original invocation's terminal
  state and child state, error or unusable-output evidence, the configuration and availability
  verification result, and either the single retry
  result or the documented reason no retry is appropriate, together with the outcome. If the
  single retry also yields no usable verdict, or no retry is appropriate for that documented
  reason, treat the reviewer as unavailable under the completion threshold below. A first
  execution error alone, or an unresolved unknown child state, without completing this bounded
  fallback decision, is not a completion condition. Execution failures never count as approval or
  as substantive review cycles in the five-cycle budget; do not retry indefinitely. A completed
  reviewer call that returns `BLOCKED` because required evidence is
  missing/unsafe or a decision is outside policy is a substantive verdict: it counts as a review
  cycle, and the primary must remedy the missing/unsafe evidence or stop and notify the
  administrator if required evidence cannot be obtained.
- **Cycle limit, stop conditions and completion threshold:** default maximum five review cycles per
  implementation phase. If five cycles pass without `APPROVED`, record the unresolved findings,
  their disposition, the underlying cause and recommended follow-up in the PR; the cycle limit is
  not approval. Completion and merge may nevertheless proceed only when the five-cycle exception is
  bound to a final substantive review attempt on the exact candidate head SHA being completed, every
  required GitHub check is green for that exact head SHA on a strict up-to-date head, and all review
  threads are resolved, with the unresolved findings and residual risk recorded in the handoff. If a
  material edit follows the fifth cycle, the cycle-limit exception cannot be carried forward to the
  new candidate head SHA; a new review attempt on that exact candidate SHA is required. Record the
  final attempted SHA and unresolved findings in the PR record before merge. If required GitHub checks
  are failing, skipped, unavailable or cannot be satisfied, stop and notify the administrator
  instead of proceeding. Likewise, only when the bounded fallback above establishes that the
  reviewer is unavailable for the exact candidate head SHA being completed (the permitted
  verification/retry ended without a usable verdict, or a documented reason explains why no retry
  was appropriate) and every attempt/fallback record's revision matches that exact candidate head
  SHA, record the failure honestly (never as approval) and complete only when every required GitHub
  check is green for that exact head under the same conditions; otherwise stop and notify the
  administrator. Bounded fallback exhaustion is revision-bound: a material revision change requires
  a new reviewer attempt and fresh bounded fallback on the new revision and cannot inherit prior
  fallback exhaustion or a prior no-verdict record. A first execution error alone without
  completing that bounded fallback decision is not a completion condition. Stop and notify
  the administrator instead of completing if there is a genuine architectural conflict,
  required evidence cannot be obtained, a destructive/production/sensitive operation needs
  approval, or a business decision is outside policy. Reviewer unavailability, an errored, empty,
  malformed or timed-out response, or incomplete review cycles are never approval.
- **Multi-phase work:** for an approved multi-phase plan, complete the current phase, run its
  relevant tests, obtain the reviewer's `APPROVED` verdict for comprehensive/debugging phases (or
  meet the cycle-limit/unavailability completion threshold above with green required GitHub checks),
  run the applicable repository checks, then automatically continue to the next authorised phase
  until the plan is complete. Do not stop between phases merely for confirmation and do not expand
  scope. Existing destructive/production/sensitive-operation approvals still apply.
- **Cost and review scope:** DeepSeek Flash remains the default for implementation and routine
  development; GPT-6.2 Sol is used only for independent technical review and verification of
  comprehensive changes and debugging. Do not trigger the reviewer for simple changes or minor
  fixes (see Review trigger scope), general questions, read-only investigations, status reporting,
  exploratory discussion or routine progress summaries. Batch related comprehensive changes into
  meaningful review units instead of reviewing each file separately. Review remains required for
  comprehensive application, security, domain, infrastructure or governance changes before
  completion, subject to the cycle-limit/unavailability completion threshold above.
- **Enforcement layers and limits:** native OpenCode behavior falls into three distinct layers, and
  they must not be conflated:
  1. **Configuration-selected:** project config `opencode.jsonc` selects the default primary agent
     (`build`) and model (`deepseek/deepseek-flash`); `.opencode/agents/reviewer.md` selects the
     reviewer subagent model (`openai/gpt-6.2-sol`), mode, system prompt and permission array;
     `.opencode/commands/dual-review.md` defines the manual entry point. Config persists across new
     sessions once merged to `main` and is loaded into new/child sessions. Model selection is not a
     security boundary: a session can run a CLI/config-overridden model (as the controlled
     unavailability test does), and governance edits can change future configuration.
  2. **Permission-enforced by the OpenCode runtime:** the reviewer's deny-by-default permission array
     enforces its read-only tool boundary — narrowed project-surface native `read`/`glob` only, no
     shell commands, direct environment-file read denials, external-directory denial, and denial of
     edits, Code Mode, subagents, web access, MCP tools, skills and questions. A configured denial is
     enforced by the runtime even if the model or prompt attempts otherwise, and saved approvals
     cannot override it. Runtime read matching is lexical and does not resolve symlink targets; that
     limitation is documented above and mitigated only by parent-supplied actual-filesystem
     preflight evidence (canonical root, no-follow whole-worktree symlink/special-type scans
     including ignored/untracked entries with captured exit status 0 and empty stderr diagnostics,
     no env contents, stable snapshot) and `BLOCKED` when missing or incomplete, not by permissions;
     this is a procedural safeguard, not path confinement. Permission enforcement cannot make the
     model obey review-quality, review-trigger, reviewer-failure-fallback or response-format rules.
  3. **Process-governed and independently enforced GitHub controls:** OpenCode does not automatically
     force the primary agent to decide the review scope, invoke the reviewer, provide any particular
     context, wait for its verdict, enforce the five-cycle limit, verify that approval matches the
     final revision, or block GitHub merge/deploy on the reviewer's verdict. Those remain mandatory
     process rules recorded in the PR review record and checked by the executing agent and human/
     audit review; under the completion threshold above, green required GitHub checks allow
     completion when the reviewer is unavailable or cycles are exhausted, with the unresolved risk
     recorded honestly. Separately, GitHub rulesets, required CI checks, the `production` environment
     and GitHub Actions enforce branch protection, merge and release policy independently of
     OpenCode.
  The native reviewer supplements and never replaces the recorded self-review, required CI, branch
  protections, the `production` environment or any other §1–§3 control.

## 2. Build and test rules

The repository is a PHP 8.3 WordPress plugin (`platform/`) and theme (`theme/`). CI runs on
Ubuntu 24.04 with PHP 8.3.

**There is no install step and no local production build.** The repository has no
`composer.json`, `package.json`, bundler or compiled-asset pipeline; theme assets are committed
as-is. Never invent or claim `composer install`, `npm ci`, `npm run lint`, `npm test` or
`npm run build`. The packaging step in `.github/workflows/deploy-production.yml` is a protected GitHub Actions release step, not a local build.

Before pushing, every session runs the checks that apply to its diff on **PHP 8.3 with the CI
extensions**. Native PHP 8.3 is acceptable when `tools/ci/check.sh doctor` matches; the container
is optional strict parity. Docker is required only for the runtime suites.

- **Toolchain:** `tools/ci/check.sh` wraps the checks. Native-first:
  - `tools/ci/check.sh lint` — `php -l` every tracked PHP file, then `git diff --check`.
  - `tools/ci/check.sh contracts platform/tests/<area>-contract.php` — affected contracts
    (and the matching `-unit.php`).
  - `tools/ci/check.sh doctor` — prove PHP version and extensions before claiming parity.
  RCA-specific executable checks wired into the `PHP source contracts` job (RCA-3/full path):
  `bash deployment/qa/rca-classifier-unit.sh`, `bash deployment/qa/rca-guard-unit.sh`,
  `php deployment/qa/production-rollback-decision-unit.php`,
  `bash deployment/qa/production-rollback-contract.sh`,
  `bash deployment/qa/scheduled-regression-contract.sh` and
  `bash deployment/qa/runner-connectivity-evidence-contract.sh`. RCA-2 PRs run the trusted base copy of
  `deployment/qa/rca-fast-checks.sh` in the required `PHP source contracts` job. The Academy
  Configuration Centre surface (draft→preview→publish lifecycle, validation, concurrency,
  history/restore, UI nonces/capabilities, REST/CLI automation, theme/portal/worker hooks,
  migration 101/Schema 65 and delegated notification/pricing authorities) is covered by
  `php platform/tests/configuration-centre-unit.php` and
  `php platform/tests/configuration-centre-contract.php` in the same job.
  `lint` covers worktree, index and committed whitespace; `all` is lint plus services and does
  not run platform contracts, which are targeted explicitly with `contracts`.
  For container parity, pass the same arguments to `tools/ci/run-in-container.sh`; its image tag
  is derived from `.devcontainer/Dockerfile`, so changes rebuild instead of reusing a stale image.
  `.tool-versions` pins PHP 8.3.
- **Whitespace:** `git diff --check`.
- **Source contracts:** `platform/tests/<area>-contract.php` and `-unit.php`. Add the extensions
  CI installs when a test needs them (`pdo_sqlite`, `sqlite3`, `curl`, `mbstring`). The contract
  list in `.github/workflows/pr-runtime-gate.yml` is the authoritative set. The notification
  remediation gate includes `php platform/tests/notification-template-readiness-contract.php`
  beside the notification management contracts. The admin-configurable notification rule engine
  surface is covered by `php platform/tests/notification-rule-engine-contract.php` and
  `php platform/tests/notification-rule-engine-unit.php`: persistent, versioned rules are built
  entirely from the Notifications page (rule builder, event registry viewer, delivery logs),
  conditions are a typed AND/OR tree with an allowlisted field/operator set (no PHP/SQL/JS is ever
  evaluated), scheduling supports immediate/delayed/reference-time modes with recipient-timezone
  quiet hours, delivery goes through the existing composite transport (portal, email, WhatsApp via
  the approved Meta template registry, SMS), duplicate publication is a no-op through the unique
  event outbox idempotency key, delivery re-evaluates conditions at claim time and suppresses
  obsolete deliveries when payments complete or bookings/lessons are cancelled, pending deliveries
  are recalculated when reference timestamps change (reschedule), retries use the shared
  NotificationRetry closure math, every configuration change is audited, and test delivery targets
  only the academy's own administrator contacts. Per-event cutover from the legacy producers is an
  admin-toggled, audited flag; the legacy producers skip their send when the engine owns the event
  (`engine_cutover`), so the two paths never double-deliver and rollback is removing the flag.
  The Meta WhatsApp booking-group surface is covered
  by `php platform/tests/whatsapp-booking-groups-contract.php` and
  `php platform/tests/whatsapp-booking-groups-unit.php`: the confirmed-intro action is emitted only
  after the booking transaction commits, the per-confirmation ledger is unique, retries are bounded,
  the group lifecycle webhook is signature-verified, and the invite/welcome delivery records its own
  state without claiming that Meta can add participants directly. The booking reliability gate also includes the
  host-only `php platform/tests/booking-allocation-workload-unit.php`,
  `php platform/tests/booking-engine-capacity-unit.php`,
  `php platform/tests/booking-engine-scenario-date-unit.php` and
  `bash platform/tests/booking-stress-runner-contract.sh`. The paid-intro Option B
  surface is covered by `php platform/tests/booking-payment-expiry-unit.php`
  (deadline math, expiry transition and slot release) and
  `php platform/tests/booking-payment-slot-security-contract.php` (paid-intro
  canonical visibility, unpaid non-blocking and conflict-at-payment). The
  post-intro attention surface is covered by
  `php platform/tests/post-intro-attention-unit.php`: the Overview card and the
  protected diagnostics page render one actionable list, and a non-delivered
  introduction or a preparation that already owns a canonical Term and Teacher
  Assignment is closed history rather than lingering work. The post-intro enrolment
  recovery surface is covered by
  `php platform/tests/post-intro-enrolment-recovery-contract.php` and
  `php platform/tests/post-intro-enrolment-recovery-unit.php`: the Academy case exposes one
  "Resume enrolment" action that inspects the delivered intro, slot and reservation, arrangement
  and enrolment, offer and checkout, notification, verified payment and activation, resumes from
  the first incomplete step (prepare/repair the continuation, resend a valid invitation, reopen an
  unpaid payment window, or resume activation), reuses every valid record, and reports which action
  was taken and what the Student can do next. Every attempt is appended to an immutable
  `post_intro_recovery_attempts` history (actor, time, step, stable reason code, safe explanation,
  affected references, recovery action and correlation id) shown on the Academy case and on the
  protected diagnostics page. ORP-FIN-006 partial-activation cancellation reconciliation is covered
  by `php platform/tests/orp-fin-006-partial-activation-contract.php` and the interruption,
  second-connection lock-release and ambiguous-Term scenarios in
  `platform/tests/post-intro-enrolment-automation-runtime.php` (required
  `Post-intro runtime lifecycle`): cancellation closes a provably partial `current` Enrolment (no
  Terms/Assignments/Lessons) through `CanonicalEnrolmentLifecycleService::closeWithinTransaction`
  and releases an unbound active capacity claim through
  `CommercialCapacityService::releaseClaimWithinTransaction` under the system actor inside the
  cancellation transaction while retaining the `booking_closed_after_payment` exception; ambiguous
  academic/capacity state is never silently closed and is surfaced in
  `partial_activation_reconciliation_required`. A delivered introduction is history: intro-reschedule commands refuse
  it with `intro_occurrence_history_locked`, the first regular class moves through its own
  "Move first class" action (explicit date, time and timezone; pre-activation it relocates the
  continuation hold with the agreed conflict policy, post-activation it revises the first canonical
  lesson — the introductory occurrence is never touched), and when legacy evidence cannot
  reconstruct the original occurrence the preparation refuses with
  `historical_occurrence_evidence_missing` and requires the controlled
  "Attest historical occurrence" administrator correction before it proceeds. The teacher portal
  keeps the recorded introductory results visible even when no outcome is awaiting confirmation.
  The delivered-by-default
  introductory completion is covered by
  `php platform/tests/intro-default-completion-contract.php`: an ended introduction
  is completed automatically ten minutes after its scheduled end when the Google
  Meet evidence does not qualify, the provider path is always attempted first, and an
  Administrator can re-organize a wrongly completed introduction without a second
  payment. The
  time-budgeted offer surface is covered by
  `php platform/tests/booking-offer-window-unit.php`
  (the 4h–24h formula, the T−12h terminal gate and the hold exception) and
  `php platform/tests/booking-sole-teacher-hold-unit.php` (extend-not-expire,
  one hold alert, terminal expiry and decline-is-not-a-hold). The Teacher
  booking-priority surface is covered by
  `php platform/tests/booking-priority-allocation-unit.php` (first offer,
  normal fall-through, ordering, cursor neutrality, the 8h/T−12h cap and the
  teacher-wide vs instrument-course scope). The re-offer lift is covered by
  `php platform/tests/booking-offer-reoffer-unit.php` (versioned offer/decline
  ledgers, same-set ban, new-set re-offer and sticky declines). The retired-URL
  surface is covered by
  `php platform/tests/seo-legacy-redirects-contract.php` and
  `php platform/tests/seo-legacy-redirects-unit.php`: every URL in
  `deployment/seo/production-seo-baseline.csv` must stay mapped to a live target, and a retired path
  must never be redirected while WordPress still serves it. The ORP-FIN-016 / ORP-REM-058 effective-dated Student+Teacher (+Course) remuneration agreement surface is covered by `php platform/tests/remuneration-agreement-contract.php` and `php platform/tests/remuneration-agreement-unit.php` in the `PHP source contracts` job: agreements are always scoped to one Student and one Teacher (optionally one Course, never teacher-wide), append-only/versioned and audited under `dzn_manage_teacher_rates`, may set an agreed base rate and/or suppress or override the golden-hour bonus for matching future Lessons, refuse backdating over a committed Lesson snapshot, record exact agreement provenance on the immutable golden-hour detail and preserve recorded treatment when a snapshot correction recalculates the bonus without rewriting historical paid snapshots or statements; Schema 68 / migration 105 adds the three agreement tables and additive golden-detail provenance columns, while the active DZN-BCP-001 emergency suspension guards stay unchanged. The `Finance runtime` job in `pr-runtime-gate.yml` also executes the disposable WordPress/MariaDB proof `platform/tests/remuneration-agreement-runtime.php` through `platform/runtime/bin/run-finance-runtime.sh` (command-insert/replay, overlap and backdate refusals, snapshotted agreed base and suppression/override with statement line total and correction preservation, close/withdraw including future-closure withdrawal ending future coverage while preserving historical coverage, and historical immutability). The FIN-014 / ORP-REM-056 statement lifecycle surface is covered by `php platform/tests/statement-lifecycle-unit.php` and `php platform/tests/statement-lifecycle-contract.php` in the `PHP source contracts` job: partial and overpayment statement payments, audited debit/credit adjustments, controlled unpaid issued reopening/reissue/supersession, immutable `finance_statement_versions` snapshots, per-event TOM-only cashbook posting and mandatory linked reversal, fail-closed non-TOM/cashbook failures and no `credit_applied`/`credit_refunded` events. The `Finance runtime` job also executes `platform/runtime/bin/run-finance-statement-lifecycle-runtime.sh` (Schema 69 / migration 106 including simulated pre-106 Schema 68 backfill and legacy command replay, partial/full payment replay, event-specific reversal and whole-statement terminal reversal, adjustment liability/credit transitions, rollback and refusal replay on cashbook failure, and a two-connection locking race). The virtual-route canonical is covered by
  `php platform/tests/seo-virtual-route-canonical-contract.php` and
  `php platform/tests/seo-virtual-route-canonical-unit.php`. The installable public app shell is
  covered by `php platform/tests/pwa-shell-contract.php` and
  `php platform/tests/pwa-shell-unit.php`: the manifest and root-scoped service worker stay
  same-origin, navigations and every authenticated route are network-only, uploaded learner
  material is never cached, and a new worker waits for the explicit reload hand-off. The public
  legal-policy surface is covered by `php platform/tests/legal-pages-contract.php` and
  `php platform/tests/legal-provider-disclosure-unit.php`: the reviewed policy sources and the
  Theme registry agree, a published privacy page never renders the retired notification provider's
  name, and the correction is limited to the exact reviewed phrases wherever they are rendered,
  including REST responses, feeds and excerpts.
  The Meta Pixel affirmative-consent corrective surface is covered by
  `php platform/tests/meta-pixel-unit.php`, `php platform/tests/meta-pixel-consent-contract.php`
  and `node platform/tests/meta-pixel-consent-unit.js` in the `PHP source contracts` job: PHP emits
  only a non-executable public pixel-id meta tag on eligible anonymous public pages and never the
  Meta loader/events; the theme banner and Cookie settings dialog provide accessible Accept,
  Reject, Withdraw and Close controls; absent/denied/withdrawn consent prevents loading
  `fbevents.js`, creating advertising cookies (`_fbp`/`_fbc`) or sending events; Accept loads the
  pixel without reloading an in-progress form; Withdraw clears Meta cookies, neutralizes the
  already-loaded helper and leaves booking/portal functionality intact; `window.dznMetaPixel.trackLead`
  sends only the fixed `Lead` payload (`content_name=intro_booking_request`) with the booking
  reference as `eventID`, with one-shot duplicate prevention; `booking.js` invokes it only after the authoritative
  successful public booking response. Privacy/cookie drafts require owner/legal review before
  manual publication; no server-side Conversions API implementation is permitted by this surface.
  The public pricing-region privacy surface is covered by
  `php platform/tests/pricing-region-privacy-contract.php` and
  `node platform/tests/pricing-region-lookup-unit.js` in the `PHP source contracts` job: the
  pricing authority, theme fallback and browser script expose no `detectUrl`/`ipwho.is`/`fetch`/
  `XMLHttpRequest`/geolocation external region lookup, and stored/manual/default region selection
  renders the authoritative regional price with zero network requests.
  The read-only People directory (Students/Teachers/Leads + owner contact import) is covered by
  `php platform/tests/people-directory-status-rules-unit.php`,
  `php platform/tests/people-directory-import-unit.php` and
  `php platform/tests/people-directory-read-service-contract.php`.
  The Teacher availability editor is covered by `php platform/tests/teacher-availability-planner-contract.php`,
  `php platform/tests/teacher-availability-planner-unit.php` (including `editorRanges` preservation of
  independent/adjacent periods) and `node platform/tests/teacher-availability-editor-ui-unit.js` in the
  `PHP source contracts` job: compact directly editable 24-hour HH:MM text fields (no clock dial or
  browser time picker), empty new periods with stable row identifiers, independent start/end editing
  and add/remove without mutating other periods, save-time validation preserving entered values,
  serialization of multiple same-day periods, and the no-JS guard that prevents an uninitialised
  planner form from wiping saved availability. The existing `teacher-availability-instrument-runtime`
  job retains the disposable MariaDB/WordPress persistence and coverage proof, extended for adjacent
  same-day periods, adding periods without changing earlier periods/other instruments and downstream
  coverage.
  The canonical attendance review queue presentation is covered by
  `php platform/tests/attendance-review-presentation-unit.php` and
  `php platform/tests/attendance-review-contract.php` in the `PHP source contracts` job: authoritative
  Lesson/exact-schedule-version occurrence identity, student/teacher Support View shortcuts,
  instrument/course/class-type/session and Academy-timezone scheduled-time display, plain-language
  review reasons distinguishing student absence requests/provider anomalies/teacher non-delivery/
  other, reliable teacher/student presence duration with explicit unavailable/unverified evidence,
  expandable technical details for internal IDs/UTC fields/blocker codes/audit history, lightweight
  search/filter without new infrastructure, reassessment-first canonical commands, and server/UI
  refusal of consequential commands where class identity is missing, historical or conflicting.
  The direct (no-intro) Term renewal surface is covered by
  `php platform/tests/direct-term-renewal-contract.php` and
  `php platform/tests/direct-term-renewal-unit.php`: an Administrator sends a payment link for an
  already-created canonical Term (operator-triggered, never automatic), the direct enrolment is
  born from a `direct_source` marker (`operator_term_renewal`) rather than an accepted service
  arrangement, and the canonical-enrolment/term/teacher-assignment validator relaxations are scoped
  to that marker (a non-direct enrolment still requires `accepted_service_arrangement_id >= 1`).
  It adds migrations 095 (`enrolments.direct_source` + `enrolment_direct_commands`) and 096
  (`direct_term_activation_jobs`), the capability `dzn_create_direct_enrolments`, a `direct_term`
  capacity-claim path (`establishDirectClaimFromTerm` over the Term's own schedule intervals), and
  the settlement dispatch `DirectTermSettlementHook` → `DirectTermActivationWorker` →
  `DirectTermActivationService` (claim → `bindEntitlementToExistingTerm` → `RecurringEnrolmentService::establish`
  with `collection_mode` `manual`). The automation actor is provisioned via
  `wp dzn-direct-term provision_actor` (WP-CLI), and the offer is issued through
  `DirectTermContinuationService::sendPaymentLink` from the Enrolment Desk. Failed or retryable
  direct-Term activation jobs are retried explicitly by an authorised administrator with
  `wp dzn-direct-term retry-job <job-id> --user=<administrator>` (report-only default;
  `--confirm=RETRY_DIRECT_TERM_JOB` requeues and executes the one job through
  `DirectTermActivationWorker`; it never edits the job directly and a missing actor leaves the job
  failed with `direct_term_automation_unconfigured`).
  The full operator-creation chain is `DirectTermProvisioningService::provision` (direct enrolment
  → canonical Term create/activate → teacher assignment → twelve canonical sessions → direct
  recurring pattern), and the historical-enrolment import routes a zero-completed, twelve-remaining
  import through that same authority while keeping the legacy import path for audit history. The
  Academy `Create direct renewal` quick action (and the Enrolment Workspace form) requires the offer
  capability and an operator agreement note, runs provisioning, and then issues the first offer and
  delivers the payment link through `DirectTermContinuationService::sendPaymentLink`; the Academy
  Enrolments row also exposes a capability-gated `Send payment link` action for an existing direct
  Term. The portal assignment projection supports a direct enrolment with no accepted arrangement
  (using the direct recurring pattern for its scheduling summary), and the fulfilment diagnosis
  resolves a direct Term's offer, pattern and funding from the Term rather than reporting a missing
  post-intro preparation. The two
  legacy write paths — Workspace `create_standard_class`'s `legacy_phase1` branch and
  `ScreenController`'s `create_term` — are **intentionally retained** (approved scope decision, not a
  restriction): they remain ordinary legacy creation paths because the `retire-imported-enrolment`
  corrective flow and the historical import audit depend on legacy records. New direct-renewal writes
  additionally route through the canonical authorities, but the legacy paths are not blocked.
  `sendPaymentLink` refuses unless the Term is the exact applicable unfunded Term with all twelve
  canonical sessions for the correct Teacher (`direct_term_not_fundable`,
  `direct_term_sessions_incomplete`, `direct_term_teacher_mismatch`), records the operator's note as
  audit evidence (`direct_term.payment_link_sent`), and delivers the link through the student
  notification + checkout flow (event key `direct_term.payment_link.student`) with the standard
  price for the Student's country, reporting the actual delivery state. Promotion preview/apply
  return a controlled refusal for `direct_term` offers (`promotion_unavailable_for_direct_term`).
  The operator chooses the payment plan (`full` or `two_instalments`) when creating the direct
  renewal or sending the link; the instalment deadline comes from `InstalmentDeadlinePolicy` over
  the direct pattern, and resending with a different plan supersedes an unpaid issued offer through
  the canonical `changePlan` authority instead of creating a second offer.
  The WordPress/MariaDB runtime suite `platform/runtime/bin/run-direct-term-runtime.sh` (a required
  check for this surface) drives `direct-term-renewal-fixture.php` then
  `direct-term-renewal-runtime.php` over a fresh disposable stack: operator creation, send and repeat
  send, Student checkout with a synthetic provider double, settlement replay (no duplicate records),
  capacity claim and funding, a concurrent schedule release, a partial import retry, and a successor
  Term that reuses the Enrolment's active pattern and recurring enrolment while generating its own
  lesson dates. Its CI job is the `direct-term-runtime` job in `.github/workflows/pr-runtime-gate.yml`.
  Legacy-classified introductory Lessons complete through `LessonService` and now invoke
  `LessonFinanceOrchestrationService::captureAfterCompletion(..., 'legacy_intro_completion')` after
  their completion transaction commits, using the current unsuperseded legacy schedule version and a
  durable legacy-completion proof when the actor lacks Finance authority. An authorised administrator
  with `dzn_manage_finance_statements` can report or backfill one finalised Lesson's missing immutable
  snapshot through `wp dzn-finance backfill-snapshot <lesson-id> --user=<administrator>` (report-only
  default; `--confirm=BACKFILL_FINANCE_SNAPSHOT` executes the canonical
  `LessonFinanceOrchestrationService::retryCapture()` seam, never a direct snapshot write).
  The read-only consolidated Financial management Finance tab (ORP-FIN-017 / ORP-REM-059) is
  covered by `php platform/tests/finance-management-view-unit.php` and
  `php platform/tests/finance-management-view-contract.php` in the `PHP source contracts` job:
  `FinanceManagementReadService` reuses existing authoritative finance reads/ledgers, keeps every
  currency separate, reports explicit unavailable/restricted/read-failed states for earned
  revenue, prepaid tuition, completeness of recorded operating expenses and profitability rather
  than inventing amounts, adds no migration or accounting authority, and the tab is read-only.
  The Finance introductory runtime (`platform/runtime/bin/run-finance-intro-context-runtime.sh`) and
  `php platform/tests/finance-administration-contract.php` cover legacy context, capture, idempotency,
  automatic completion capture and the report-first CLI guard.
  The operator-surface gate also runs
  `php platform/tests/operator-refusal-coverage-contract.php`, a ratchet that fails when a new
  snake_case domain refusal code has no operator sentence (its baseline is
  `platform/tests/fixtures/operator-refusal-unmapped.txt`; regenerate it only after mapping the new
  codes, with `DZN_REFUSAL_BASELINE_UPDATE=1`), and
  `php docs/audits/tools/method-call-check.php --root=platform/src`, which fails when a typed call
  site names a method its receiver class does not declare (the defect class behind the 2026-11-22
  `Enrollment`/`Enrolment` fatal). The same gate runs
  `php platform/tests/operator-clock-fixture-contract.php` (a ratchet over wall-clock-derived fixture
  lines; baseline `platform/tests/fixtures/operator-clock-fixtures.txt`, regenerate with
  `DZN_CLOCK_BASELINE_UPDATE=1` only after the list genuinely shrinks),
  `php platform/tests/permission-registry-unit.php` (a "View" permission may not grant a write
  capability) and `php platform/tests/delegated-access-unit.php` (role templates, least privilege,
  inheritance and denial overrides). The administrator Support View is covered by
  `php platform/tests/support-view-contract.php` and `php platform/tests/support-view-unit.php`:
  it is not a second rendering path or a transient, it is a bounded, owner-claimed, read-only
  sign-in. Only the administrator who claimed it (`dzn_support_view_owner_user_id`, on top of
  `manage_options`) may open it, it signs that browser in as the Student or Teacher for at most
  30 minutes with `wp_set_auth_cookie()`, and `SupportViewRequestGuard` then refuses every non-GET
  request, keeps the operator out of `wp-admin` and off every path outside the target portal, and
  restores the operator on Exit, on expiry or when the server-side record is gone. The owner may
  deliberately lift that boundary from the banner for troubleshooting: the mode lives in the
  server-side record, every write allowed in full access is audited first as `support_view.write`,
  the mode change is audited as `support_view.full_access` or `support_view.read_only`, and only
  `wp-admin/admin-post.php` becomes reachable so the portal's own forms can run.
  `support_view.started`, `support_view.screen`, `support_view.blocked`, `support_view.ended` and
  `support_view.expired` are audited, and the Student's or Teacher's own sessions are unaffected.
  Teacher-role integrity is covered by `php platform/tests/teacher-role-integrity-contract.php` in
  the `PHP source contracts` job: WordPress password recovery and account hooks never mutate roles,
  every `dzn_teacher` removal writer is allowlisted and audited (without replacing unrelated roles),
  the read-only release diagnostic reports the aggregate `teacher_role_integrity` section, and the
  Support View diagnostics surface aggregate Teacher-role drift with failure honesty, explicit
  audit-coverage limits and no names or contact data.
  The Overview is exactly two sections — the Needs Attention
  inbox and the Coverage Clock — and that shape is covered by
  `php platform/tests/admin-overview-completion-contract.php` (which also executes the
  behavioral diagnostics failure-honesty unit, including the Overview unavailable
  notification state, notification attention and structured-error rendering),
  `php platform/tests/admin-dashboard-ux-contract.php`,
  `php platform/tests/admin-dashboard-screen-unit.php` and the navigation contracts: classes,
  introductory bookings and money stay in their own workspaces instead of being repeated, and the
  introductory requests still inside a Teacher acceptance window are bundled into Needs Attention
  with the authoritative remaining time and the number of Teachers already offered. The attention
  inbox opens with the Academy snapshot moved from the former Academy tab: live introduction metrics
  (active, coordination needed, today's, completed, enrolled, conversion rate) and term metrics
  (active Terms, scheduled classes, renewals, closed/overdue) drawn from `AcademySnapshotReadService`
  as compact KPI tiles, with the service's honest `Unavailable` and read-health states rather than
  invented zeros. The retired generic WordPress dashboard widgets (`AdminDashboardController`) are
  deleted, so the academy's status no longer duplicates the console. The former Academy tab is now
  the **Enrolments** primary area, immediately after Overview, and is the one joined introduction
  and enrolment ledger: it places every introduction in exactly one section, removes a converted
  introduction from the introduction ledger so the Enrolments section owns it, and renders the
  Waiting list as the last ledger table on the page. The separate Enrolment tab and its
  `EnrolmentDeskController`, `EnrolmentDeskView` and `EnrolmentOverviewView` code are deleted; the
  Enrolment Workspace pointer and retired-route notices open the Enrolments tab instead, and the
  shared `EnrolmentDeskReadService` remains for Courses public-offer facts and compatibility. Applying
  an Enrolments change restores the scroll position and open disclosures from session state so the
  operator continues in the same option. Booked introductions expose three
  total-override commands — Cancel, Reschedule and Allocate — which write the normal cancellation,
  reschedule notification and Teacher-allocation records in the background and never hand the
  operator to another screen. That surface is covered by
  `php platform/tests/academy-tab-contract.php` and the retirement contract
  `php platform/tests/enrolment-desk-contract.php`. The Phase 3 introduction tables
  (Coordination, New introductions, Completed introductions) are covered by
  `php platform/tests/academy-intro-management-contract.php` and
  `php platform/tests/academy-intro-management-unit.php`; the atomic rebook is
  proved against the real schema by the disposable `Academy rebook runtime` job
  (`platform/runtime/bin/run-academy-rebook-runtime.sh`) in the PR runtime gate.
  The dashboard shell above it — the live
  Academy/Teacher clocks, the aggregate snapshot, the four quick-action dialogs and allowlisted
  sorting — is covered by `php platform/tests/academy-dashboard-shell-contract.php` and
  `php platform/tests/academy-dashboard-shell-unit.php`. The timezone conversion is covered by
  `node platform/tests/academy-timezone-unit.js`; the scroll/open-state restore is covered by
  `node platform/tests/academy-dashboard-phase6-ui-unit.js`; the snapshot SQL and the Create
  Term/Class replay paths run against MariaDB through
  `platform/runtime/bin/run-academy-snapshot-runtime.sh` in the `Academy snapshot runtime` job. The DelKook tuner Phase 1 audio proof runs in the
  `PHP source contracts` job with Node 24: `node --test platform/tests/tuner/*.test.mjs`,
  `node platform/tests/tuner/phase1-benchmark.mjs`, `php platform/tests/tuner-tuning-math-unit.php`,
  `php platform/tests/tuner-phase1-contract.php`, `php platform/tests/tuner-feature-flags-unit.php`,
  `php platform/tests/tuner-catalogue-unit.php`, `php platform/tests/tuner-pilot-unit.php`
  and `php platform/tests/tuner-pilot-contract.php`. The synthetic benchmark is not real Setar,
  teacher or device evidence; real recordings, teacher-approved presets/artwork/copy and physical
  device runs remain blocked and are tracked in `docs/engineering/DELKOOK-TUNER-PHASE1-AUDIO-PROOF-20261215.md`
  and `docs/engineering/DELKOOK-TUNER-PHASE2-SETAR-PILOT-20261215.md`. The Setar pilot route
  `/tuner/` is internal and default-off behind `DZN_TUNER_PILOT_ENABLED` (or application option
  `dzn_tuner_pilot_enabled` exact `"1"`); with the flag off there is no route, asset or navigation
  entry, and production stays disabled. The disposable manual browser harness is test-only under
  `platform/tests/tuner/harness.html` and is excluded from the deployment package. The Phase 4 enrolment and class-management surface is covered by
  `php platform/tests/academy-enrolment-contract.php` and
  `php platform/tests/academy-enrolment-unit.php`: one `<tr>` per class, current-Term-only detail
  with legacy readability, canonical-first next-class selection, legacy/canonical schedule dedupe
  by lesson id, stray unscheduled lessons as an integrity warning, the 12-session progress
  composition and its distinct completed/in-progress/awaiting/cancelled/absent/rescheduled/
  not-funded states, the renewal caption, class actions gated by the capability that executes
  them, attendance actions and the Awaiting outcome state gated on the occurrence end (reschedule
  timing stays start-based), and atomic class
  cancellation through `releaseWithinTransaction()` + `cancelWithinTransaction()` with
  server-side schedule-version validation and safe retry. Attendance confirmation refuses a blank
  staff reference, revalidates the exact applicable, ended canonical occurrence under the canonical
  occurrence locks before any case or claim exists, and defaults the observation instant to the
  occurrence end so a later-second retry sends the same canonical payload; an existing command is
  resolved under those locks as a replay before the state guard. Class evidence binds current
  attendance, Meet, recording and calendar evidence to the exact lesson and schedule version, labels
  historical evidence, binds playback status to the exact displayed recording, includes portal-only
  reschedule notices and surfaces the all-unscheduled warning in
  the enrolment row. `platform/runtime/bin/run-academy-enrolment-runtime.sh` runs the
  same surface against disposable MariaDB/WordPress inside the existing required
  `Post-intro runtime lifecycle` check, including blank-reference and in-progress refusals,
  later-second attendance replay, a two-connection cancellation-first race that leaves no case,
  evidence, decision or command, attendance-source/claim labelling, exact-version evidence,
  two recordings for one lesson, recording permission,
  cancellation-rollback and refused-reschedule evidence. The Phase 5 shared record diagnostics are
  covered by `php platform/tests/record-diagnostics-contract.php` and
  `php platform/tests/record-diagnostics-unit.php`: one strictly read-only Class/Term interface
  opened with the exact record, summary-then-lazy sections, per-section and related-navigation
  permissions, source-failure isolation as unavailable (never false empty or healthy), a
  signed/normalised Inspect context, a server-rebuilt Markdown report, historical expected-vs-actual
  evidence kept as recorded, and the synthetic Term #7 fixture. That fixture proves four lesson
  records with one applicable schedule version despite the canonical pointer being unset (the
  expected canonical shape, not a missing schedule), the session-2 request selecting canonical
  sequence 4, protected interval 2 occupying the session-4 date, the all-12-recurring-dates claim
  contradicted by the state, and the failed attempt, retry blocker, verified cleanup and recovery as
  separate facts: the incident snapshot has a verified cleanup and an unverified recovery, and a
  recovered variant verifies recovery only when current state proves it (recovery is never inferred
  from cleanup or from a claim).
  `platform/runtime/bin/run-record-diagnostics-runtime.sh` runs the same fixture and the Class
  delivery/attendance/notification reads against disposable MariaDB/WordPress inside the existing
  required `Post-intro runtime lifecycle` check, including a finance-restricted permission state
  and a term-only actor refused a class by constructed id. The Phase 6 integration and regression
  gate is covered by `php platform/tests/academy-dashboard-phase6-contract.php`,
  `php platform/tests/academy-dashboard-phase6-unit.php` and
  `node platform/tests/academy-dashboard-phase6-ui-unit.js` in the PR source-contracts job: every
  Academy action and Inspect entry/section/related/copy permission, Brisbane/Tehran/DST boundaries,
  read-health and failed-source honesty, no false attendance or notification delivery claims,
  route-capability-gated profile links, dialog focus/close, double-submit and restore reset, ARIA
  disclosure state, timezone conversion and in-page WhatsApp/copy composition. The end-to-end
  Phase 6 journey runs through
  `platform/runtime/bin/run-academy-dashboard-phase6-runtime.sh` against a fresh disposable
  MariaDB/WordPress stack inside the existing required `Post-intro runtime lifecycle` check
  (`DZN_RUNTIME_STATE_DIR=/tmp/dzn-academy-dashboard-phase6-runtime`,
  `DZN_COMPOSE_PROJECT=dzn-academy-dashboard-phase6-runtime`, `DZN_WP_PORT=18104`): empty state,
  idempotent create and Teacher allocation, Teacher outcome/preparation, administrator enrolment
  start, verified settlement and activation (Term plus twelve classes), Academy reads and snapshot
  conversion, idempotent staff attendance, renewal establish/open/guarantee/payment/collect,
  permission denial and exact-record Inspect/redaction. The Academy dashboard shell's
  clock is covered by `php platform/tests/admin-overview-dual-timezone-unit.php`: the saved Academy
  timezone policy is the dominant clock, the learner's own slot timezone is shown beneath it, and an
  unsaved or invalid policy never becomes the policy default. One resolver, `AcademyClock`, is the
  single Academy clock for the Overview rows and the coverage clock, so those two surfaces can never
  disagree;
  `php platform/tests/instrument-coverage-clock-contract.php` proves the coverage clock reads that
  resolver and swaps its instrument, week and focus selection in place instead of reloading the
  page. The booking-coordination case surface is covered by
  `php platform/tests/coordination-blocker-assessment-unit.php` (a booked introduction is never
  blocked by a proposal-funnel step it never used, and a preferred time that has already passed
  stops warning once the lesson is booked) and
  `php platform/tests/coordination-command-centre-contract.php` (the case read stays read-only and
  reuses the canonical occupancy and reschedule repositories). The waiting-list surface is covered
  by `php platform/tests/waiting-list-contract.php` and `php platform/tests/waiting-list-unit.php`:
  a coordination request retires to `resolution_state='waiting_list'` (keeping
  `lifecycle_status='submitted'`, so it leaves every allocation/matching/coordination surface
  without a guard edit) either manually by an Administrator or automatically on the terminal
  no-match referral (`terminal_offer_window_closed` — the other referrals
  (`no_viable_teacher`, `candidates_exhausted`, `teacher_became_unavailable`,
  `requested_time_inside_lead_time`, `legacy_delivery_requires_review`) keep the existing
  manual-coordination intake path and can still be retired manually), the
  `booking_request_waiting_entries` ledger (migration 099) records the retirement reason and the
  stable original weekday/time facts, a `booking.no_match.student` WhatsApp notice (template
  `dzn_no_teacher_match_v1`) is sent automatically three hours before the originally requested
  time (or immediately when retirement is later), reactivation writes a fresh requested time
  defaulting to the next occurrence of the original weekday and time and returns the request to
  `resolution_state='unresolved'`, and the confirm-booking action runs the same reactivation then
  hands off to `AdministratorBookingMatchService::confirm()` so the normal booking path takes over
  without any Teacher notification. When a request still needs coordination (an open referral or
  coordination case with no active offer, confirmation or accepted delivery, and at least one
  preference outside the T−12h claim window), `BookingCoordinationNotificationService` broadcasts
  `booking.coordination.teacher` once per request + Teacher to every active, ready, accepting/limited
  Teacher with effective eligibility for the requested instrument's introductory Course who has not
  declined that request. The notification opens through the Teacher portal inbox, email and the
  reviewed SMS.ir template (registry key `teacher_coord_request`, mapped in the catalogue and
  inventory), tells the Teacher a request is waiting without a matched
  Teacher, and encourages checking the account and accepting if able on the existing first-come,
  first-served Teacher claim authority. Broadcasts are scheduled from allocation referrals, opened
  coordination cases and the referral alert worker; waiting-list/terminal-retired, resolved, erased,
  offered or confirmed requests are skipped. Idempotency uses the portal dedupe row and the durable
  per-recipient `OperationalNotificationReceipt::claimForRecipient` lock. That surface is covered by
  `platform/tests/teacher-intro-opportunity-board-contract.php` (which runs
  `platform/tests/booking-coordination-notification-unit.php`),
  `platform/tests/notification-template-readiness-contract.php`,
  `platform/tests/notification-management-contract.php` (which also executes
  `platform/tests/diagnostic-registry-unit.php`), `platform/tests/notification-diagnostics-contract.php`
  (live `NotificationDiagnosticsReadService`/`DiagnosticRegistry`/`DiagnosticsController` path,
  aggregate-only boundary, failure-honesty execution and no duplicate notification projection in
  `IntegrationControlPlaneReadService`),
  `platform/tests/notification-dispatch-worker-contract.php` (which also executes
  `platform/tests/notification-dispatch-worker-recovery-unit.php`) and the regenerated
  `platform/docs/NOTIFICATION-TEMPLATE-INVENTORY.{json,md}`. The provider-integration isolated
  runtime test `php platform/tests/phase-2a2v-isolated-runtime.php` (272 assertions covering the
  rule, digest boundary, credential sealing, the translation-only Google adapter's actual
  `extendedProperties.private` request shape and deterministic adapters) also runs in the
  `PHP source contracts` job. The recording/consent pure units
  `php platform/tests/consent-lifecycle-worker-unit.php`,
  `php platform/tests/recording-control-plane-unit.php` and
  `php platform/tests/recording-playback-guard-unit.php` also run directly in the `PHP source
  contracts` job alongside `platform/tests/recording-archive-contract.php` and
  `platform/tests/recorder-router-service-contract.php` (the latter guards the separate
  loopback-bound `delnavazan-recorder-router.service`, `/metrics`/`/health`/`/status`/
  `/egress/template` endpoints, recorder environment alignment and the read-only host service
  inventory checklist).
- **Runtime suites:** `platform/runtime/bin/run-<suite>-runtime.sh`. These already drive Docker
  with the CI images `mariadb:11.4`, `wordpress:php8.3-apache` and `wordpress:cli-php8.3`.
  The `Finance runtime` job runs `platform/runtime/bin/run-finance-refund-concurrency.sh`, which
  also executes the `platform/tests/finance-financial-reconciliation-concurrency-*.php` two-process
  settlement-vs-refund and refund-vs-chargeback over-exposure races in addition to the existing
  manual refund concurrency proof.
  The booked slot conflict suite also proves that two valid reschedules send Calendar revisions
  in version order and that Teacher availability covers the introductory buffer.
  The `Academy snapshot runtime` job runs
  `platform/runtime/bin/run-academy-snapshot-runtime.sh` against disposable MariaDB/WordPress to
  execute the Academy snapshot SQL and verify the Create Term and Create Class replay paths.
  The required `Post-intro runtime lifecycle` job also runs
  `platform/runtime/bin/run-academy-enrolment-runtime.sh` against disposable MariaDB/WordPress to
  execute the current-Term class read, canonical-first next-class selection, exact-version
  attendance/Meet/recording/calendar evidence with historical labels, the 12-session progress
  composition, blank-reference and in-progress attendance refusals, later-second attendance
  replay without duplicate evidence, a two-connection cancellation-first confirmation that leaves
  no case/evidence/decision/command, absence/confirmation labelling, portal-only reschedule
  notices, playback status bound to the exact displayed recording across two recordings for one
  lesson, atomic class cancellation rollback/retry and a refused reschedule that leaves the
  original occurrence applicable. The same job also runs
  `platform/runtime/bin/run-record-diagnostics-runtime.sh` to prove the shared diagnostics
  permission states, fixture and redaction, and
  `platform/runtime/bin/run-academy-dashboard-phase6-runtime.sh` to execute the complete Phase 6
  synthetic Academy journey (empty state, create/allocate, outcome/preparation, enrolment start,
  verified settlement/activation, snapshot conversion, idempotent staff attendance, renewal
  establish/open/guarantee/payment/collect, permission denial and Inspect/redaction). The
  ORP-CLS-001 standard Meet attendance settlement regression is covered by
  `platform/runtime/bin/run-meet-attendance-settlement-runtime.sh`, which provisions a fresh
  disposable stack and executes `platform/tests/meet-attendance-settlement-runtime.php` inside the
  same required `Post-intro runtime lifecycle` check
  (`DZN_RUNTIME_STATE_DIR=/tmp/dzn-meet-attendance-settlement-runtime`,
  `DZN_COMPOSE_PROJECT=dzn-meet-attendance-settlement-runtime`, `DZN_WP_PORT=18105`): it proves
  provider-actor Meet ingestion hands eligible cases to the provisioned narrow
  `CanonicalAttendanceSettlementSystemActor` for delivered outcome and Lesson completion, same-actor
  provider replay remains `settlement_pending` without duplicates, the provider actor cannot settle
  or run recovery, pending cases remain visible in review while excluded from escalation and
  presumed completion, administrator reassessment and the settlement-actor reconciler converge
  idempotently, and the settlement actor fails closed on missing marker, wrong role, direct grant
  or allcaps tampering while `provision()` repairs it. Operator provisioning `wp dzn-meet
  provision_attendance_actor --user=<administrator_id>` explicitly provisions both the
  provider-evidence actor and the dedicated settlement actor; `wp dzn-meet settle_pending
  [--limit=<n>]` converges durable pending cases under the settlement actor, and `wp dzn-meet
  status` / Settings → Integrations report both actor states and the pending count. The
  ORP-DATA-001 migration-readiness regression is covered by
  `platform/runtime/bin/run-migrator-readiness-runtime.sh`, which provisions a fresh disposable stack
  and executes `platform/tests/migrator-readiness-runtime.php` inside the same required `Post-intro
  runtime lifecycle` check (`DZN_RUNTIME_STATE_DIR=/tmp/dzn-migrator-readiness-runtime`,
  `DZN_COMPOSE_PROJECT=dzn-migrator-readiness-runtime`, `DZN_WP_PORT=18106`): it proves the schema
  option advances only after every migration and dedicated verifier completes, a late failure leaves
  the option/markers unset for a fresh request to resume, verifier failure before marker write for
  041/093/096/099, damaged option-66 fast-path storage fails closed and a missing marker repairs it,
  the migration lock uses an atomic conditional insert with value-matched compare-and-delete, waits
  boundedly then fails closed without stealing a fresh/active lock, refreshes its ownership-checked
  lease, and reclaims stale locks; `platform/tests/migrator-readiness-lock-worker.php` runs
  two-process single-winner acquisition and stale-reclaim races plus bounded failure for an
  unremovable stale lock; `platform/tests/migrator-readiness-contract.php` guards the source
  ordering, atomic lock helpers and required-check wiring in `PHP source contracts`. The read-only
  production release diagnostic runtime proof is covered by
  `platform/runtime/bin/run-release-diagnostic-runtime.sh`, which provisions a fresh disposable stack
  and executes `platform/tests/production-release-diagnostic-runtime.php` inside the same required
  `Post-intro runtime lifecycle` check (`DZN_RUNTIME_STATE_DIR=/tmp/dzn-release-diagnostic-runtime`,
  `DZN_COMPOSE_PROJECT=dzn-release-diagnostic-runtime`, `DZN_WP_PORT=18107`): it runs the diagnostic
  payload under `wp --skip-plugins --skip-themes` against a stale schema option and partial markers,
  verifies the schema/bootstrap is not repaired or executed, compares database table checksums before
  and after each run to prove no writes, verifies empty option rows are reported present, proves
  missing finance/migration/attendance tables produce null/`read_failed` states with no raw database
  error text on stdout/stderr, and verifies configured and tampered attendance actors. It also proves
  malformed schema text is rejected as null/invalid, a stored `deferred` reconciliation command stays
  canonical, a failed WordPress role lookup is distinguished from zero drift, valid-shaped encrypted
  integration settings and an active Meet reference with fallback salt options removed never invoke
  the credential/reference decryption paths or write salts, an inconsistent booking confirmation is
  assessed with organizer OAuth health disabled rather than decrypting the Google secret, and the
  read-only `operational_verification` section reports sanitized Finance exception Lesson/period
  linkage (including finalised canonical/legacy candidate Lessons and all-period candidates),
  attendance-case delivery/completion/snapshot/payability linkage, direct-term activation job/actor/
  worker state, and (only when the protected diagnostic workflow's optional validated
  `student_reference` input `^DZN-STU-[0-9]{6}$` is supplied) that Student's payment/entitlement/
  lesson facts without names, contacts, secrets, provider references or free-text notes; it also
  reports sanitized per-exception Lesson/student/teacher/course references, remuneration rate
  resolution evidence, snapshot/capture evidence and related batch-run evidence, and when the
  optional validated `operator_user_id` input `^[1-9][0-9]{0,11}$` is supplied (or finance-capable
  accounts are discovered) emits only sanitized numeric account ids, role slugs, allowlisted
  capability booleans, delegated-role/Staff Access projections and truncation/read status — never
  login, email or display names; it also exposes a read-only `emergency_continuity` section for the
  DZN-BCP-001 suspension option state/start/audit/exemptions/upcoming protection/waiting-list/
  automation guard probes and, when the optional validated space-free `exposure_start_utc` input
  (`YYYY-MM-DDTHH:MM:SSZ`) is supplied, bounded pre-activation reconciliation facts with sanitized
  references/admin paths and safe action codes; the same
  fixture against a prior-plugin copy lacking the dedicated isolated booking method fails closed
  without invoking the decrypting path, a versionless legacy cron option is reported unparsed and
  left byte-for-byte unchanged (the runner installs a process-local WP-CLI `--exec` guard
  short-circuiting core scheduled-event/ready-cron reads and removing cron-scheduling init hooks
  before WordPress loads without changing `DISABLE_WP_CRON`), a version-2 cron fixture with invalid
  timestamps and unknown recurrence text fails closed with sanitized labels/no fabricated next run
  and unchanged storage, and a missing plugin root still reports hook observability unavailable.
  The same runtime proof seeds synthetic availability rules and canonical attendance cases and
  proves the sanitized aggregate-only `teacher_availability_integrity` section reports
  invalid/reversed/unaligned/exact overlap-pair/adjacent-pair/timezone-mismatch/legacy
  instrument-null counts without teacher identifiers or rule values, and proves
  `attendance_review_presentation` executes the deployed review read service read-only with
  identity/category/class-type/presence/rule counters, Support View controller availability/HTML
  presence (shortcut evaluation declared `requires_authenticated_administrator` in CLI) and
  technical-detail indicators, failing closed (`read_failed`, no rows, null profile-dependent
  metrics) when the attendance or availability rule table is missing; seeded names, references,
  times and claim codes never appear in output, database checksums remain unchanged and no names
  or personal data are emitted.
  The restore-point database fallback proof is covered by
  `platform/runtime/bin/run-restore-point-fallback-runtime.sh`, which provisions a fresh disposable
  stack and drives the real `restore-point.sh` direct dump/import fallback functions inside the same
  required `Post-intro runtime lifecycle` check (`DZN_RUNTIME_STATE_DIR=/tmp/dzn-restore-point-fallback-runtime`,
  `DZN_COMPOSE_PROJECT=dzn-restore-point-fallback-runtime`, `DZN_WP_PORT=18108`): with a WP-CLI
  wrapper that fails `db export`/`db import` like the hardened production CLI while returning the
  stack's database settings, it proves real `mariadb-dump` and `mariadb` clients invoked with
  `--no-defaults` and an explicit `--protocol=TCP` round-trip a probe table (including utf8mb4
  data) through a pre-restore safety copy and direct import into MariaDB 11.4, preserving argument
  order and endpoint with `MYSQL_PWD`-only credentials, sidecar/gzip integrity and no password in
  argv/logs. The runtime fixture establishes the same persistent root maintenance marker before
  calling the restored import path.
  The ORP-SEC-013 reschedule/replacement/calendar actor provisioning proof is covered by
  `platform/runtime/bin/run-reschedule-actor-provisioning-runtime.sh` in the same required
  `Post-intro runtime lifecycle` check (`DZN_RUNTIME_STATE_DIR=/tmp/dzn-reschedule-actor-provisioning-runtime`,
  `DZN_COMPOSE_PROJECT=dzn-reschedule-actor-provisioning-runtime`, `DZN_WP_PORT=18110`): against a
  fresh disposable WordPress/MariaDB stack it runs the provisioning payload with real users,
  capabilities, options, transactions, advisory locks and the three real actor guard classes; it
  proves fresh provisioning and subscriber-membership capability validation, idempotent read-only
  replay with no write queries, second-session advisory-lock refusal, proven connection termination
  (accepting terminal nonzero exit or controlled connection-loss refusal only, rejecting
  skipped/failed/unreached injections and forged success, with no partial users/bindings and clean
  retry convergence), rollback and retry convergence for
  creation/grant/marker/each option/commit/lock failures, refusal of subscriber role drift and
  unmarked/extra-capability reserved logins, and reuse of a marked least-privilege user.
  Running these suites inside the already-required
  `Post-intro runtime lifecycle` check makes it enforceable without changing the `Protect main`
  ruleset. No owner settings action is required, and no administrator bypass is used or needed.
  If a dedicated `Academy enrolment runtime` check is ever wanted, adding it to the ruleset is a
  separate owner action and must not be replaced by a bypass; this PR does not request it.
  The `booking-stress-runtime` job provisions a disposable stack with
  `platform/runtime/bin/reset-disposable.sh`, then runs
  `platform/runtime/bin/run-booking-engine-stress.sh`: scenarios A–G plus the 2–100 worker
  matrix, crash recovery, idempotent replay and partial-overlap contention. Its raw evidence is
  uploaded as the `booking-stress-evidence` workflow artifact and is never committed. The
  1,000-request measurement is scenario A's request volume, not a 1,000-worker burst; the
  harness spawns at most 100 concurrent processes.

- **Go-live data purge:** the one-shot pre-launch purge is
  `deployment/qa/purge-test-data.sh` (report, then execute with a pre-state fingerprint and a
  verified full database export). Its source contract
  `deployment/qa/purge-test-data-contract.sh` proves every schema table is classified as preserved
  configuration or purged user activity. The destructive mode is dispatched only through the
  protected, workflow-dispatch-only `purge-production-test-data.yml` from `main`, inside its
  `2026-11-23` window, with the pinned tool source SHA, the deployed build SHA, the report
  fingerprint and the confirm token. It requires the production-only
  `PURGE_ATTESTATION_TOKEN` secret and refuses a second run after the durable one-shot marker
  exists. A session never runs the execute mode directly.
- **Targeted test-account deletion:** the guarded single-account path is
  `deployment/qa/delete-test-student.sh` (report, then execute with a pre-state fingerprint and a
  verified full database export). The target is accepted only as the SHA-256 of the account email;
  the retained administrator hash and any administrator target are refused. The destructive mode
  is dispatched only through the protected, workflow-dispatch-only
  `delete-test-student.yml` from `main`, with the pinned tool source SHA, the deployed build SHA,
  the target email hash, the report fingerprint and the `DELETE_TEST_STUDENT` confirm token. It
  reuses the production-only `PURGE_ATTESTATION_TOKEN` secret and is serialized with production
  deploys. It deletes only rows reachable from the exact Student/booking/WP-user graph inside the
  reviewed purge table classification, preserves the catalogue/configuration counts, and verifies
  zero target rows remain. Its offline source contract,
  `bash deployment/qa/delete-test-student-contract.sh`, runs in the PR gate's production-tooling
  step. A session never runs the execute mode directly.
- **Duplicate-Student reconciliation:** duplicate identities created before the booking-adoption fix
  are consolidated by `deployment/qa/reconcile-duplicate-students.sh` (report, then execute with a
  pre-state fingerprint and a verified full database export). It finds groups by exact lowercased
  email and archives only a copy with no operational relations, no active portal principal and no
  WordPress user; every other group is reported for manual review. It never deletes a row.
  Execute mode is dispatched only through the protected, workflow-dispatch-only
  `reconcile-duplicate-students.yml` from `main`, with the pinned tool source SHA, the deployed
  build SHA, the report fingerprint and the `RECONCILE_DUPLICATES` confirm token. It reuses the
  production-only `PURGE_ATTESTATION_TOKEN` secret and is serialized with production deploys. Its
  offline source contract, `bash deployment/qa/reconcile-duplicate-students-contract.sh`, runs in
  the PR gate's production-tooling step. A session never runs execute mode directly.
- **Imported-enrolment retirement:** the historical-course import ("Import existing enrolment")
  has no compensating action in the admin UI — its lessons are created through the schedule
  authority and become `scheduled`, so the generic archive path refuses them and no legacy cancel
  action exists. The one guarded reversal is `deployment/qa/retire-imported-enrolment.sh` (report,
  then execute with a pre-state fingerprint and a verified full database export). It targets one
  Enrolment by its `ENR-…` reference, the owning Student's `DZN-STU-…` reference and that import's
  `DZN-TRM-…` Term reference, and it **archives in order**: the imported lessons, the Term, then the
  Enrolment. It never deletes rows. It refuses
  anything without `enrolment.historical_import` audit evidence, a Term whose `payment_state`
  recorded money, a lesson that already started, a lesson linked to a booking request, any row in
  another `dzn_` table that still references the Enrolment or its lessons, and any existing
  canonical Enrolment for the same Student/Course/Teacher. Execute mode is dispatched only through
  the protected, workflow-dispatch-only `retire-imported-enrolment.yml` from `main`, with the
  pinned tool source SHA, the deployed build SHA, the report fingerprint and the
  `RETIRE_IMPORTED_ENROLMENT` confirm token. It reuses the production-only
  `PURGE_ATTESTATION_TOKEN` secret, is serialized with production deploys, and verifies afterwards
  that the lessons are gone from the Student portal, the Teacher's slot is free again, the Student
  and catalogue are intact, and one audit event exists. Its offline source contract,
  `bash deployment/qa/retire-imported-enrolment-contract.sh`, and the pure decision unit harness,
  `php deployment/qa/retire-imported-enrolment-unit.php`, run in the PR gate's production-tooling
  step. A session never runs the execute mode directly.
- **Stray canonical-lesson removal:** when a paid post-intro term's activation failed after an
  operator manually issued standard lessons (the out-of-band lessons whose count-derived
  `canonical_sequence` made the activation loop diverge from the claim's `expected_session` — the
  root cause of the `protected_interval_mismatch`), those stray unscheduled lessons block the
  recovery re-run under the unique `term_canonical_sequence(term_id, canonical_sequence)` index. The
  one guarded reversal is `deployment/qa/remove-stray-canonical-lessons.sh` (report, then execute
  with a pre-state fingerprint and a verified full database export). It targets one Term by its
  `DZN-TRM-…` reference and removes only canonical `standard` lessons that are `authorised`, not
  archived, and have no schedule version; it refuses a non-canonical or ambiguous Term, a Term with
  no retained lesson, and any stray lesson with a downstream reference (a schedule version, delivery
  outcome, attendance case or reschedule proposal). It deletes the stray lessons together with their
  `dzn_canonical_lesson_lifecycle_events` and `dzn_canonical_lesson_commands` rows, and records one
  `post_intro.stray_lessons_removed` audit event. Execute mode is dispatched only through the
  protected, workflow-dispatch-only `remove-stray-canonical-lessons.yml` from `main`, with the
  pinned tool source SHA, the deployed build SHA, the report fingerprint and the
  `REMOVE_STRAY_LESSONS` confirm token. It reuses the production-only `PURGE_ATTESTATION_TOKEN`
  secret, is serialized with production deploys, and verifies afterwards that zero stray lessons
  remain, the retained lessons and Term are intact, and one audit event exists. Its offline source
  contract, `bash deployment/qa/remove-stray-canonical-lessons-contract.sh`, runs in the PR gate's
  production-tooling step. A session never runs the execute mode directly.
- **Introductory-enrolment removal:** an introductory Enrolment that should never have existed
  (for example one left `current` with no Term beside closed introductory requests) has no
  compensating action in the admin UI — the in-app close keeps the record visible and the
  retirement flow refuses non-legacy imports. The one guarded removal is
  `deployment/qa/remove-introductory-enrolment.sh` (report, then execute with a pre-state
  fingerprint and a verified full database export). It targets one Enrolment by its `ENR-…`
  reference (both dashed and undashed forms accepted) and that Student's closed introductory
  requests by their `REQ-…` references, and it **archives in order** any Terms and their lessons
  under the Enrolment, then **hard-deletes** the Enrolment, the named requests and every row
  reachable from them inside the reviewed purge table classification. It never touches the
  Student, their WordPress account, a Teacher, or money, provider, class and notification
  records, and it refuses anything not matching: an ambiguous or archived Enrolment, an
  unavailable Student, a request that is missing, ambiguous, already privacy-erased, not
  `closed` or owned by another Student, a Term whose `payment_state` recorded money (only
  `unknown`, `not_required`, `pending` and `not_applicable` are accepted), a lesson that already
  started or is linked to a request outside the named set, a lesson under another Enrolment
  linked to a named request — unless it has not started (a `draft` lesson with no schedule has
  never started) and nothing references it through `lesson_id` or `intro_lesson_id`, in which
  case it is archived and its request link cleared; the report names each referencing table so
  a surviving reference is diagnosable —
  a post-intro preparation bound to the named requests or the Enrolment that is not in a
  terminal state (`expired` or `exception`) or is referenced through `preparation_id` (otherwise
  it is removed), any downstream reference from the excluded tables, and an accepted service
  arrangement that is shared or still referenced. It records `enrolment.introductory_removal` and
  `booking_request.introductory_removal` audit events with the operator note. Execute mode is
  dispatched only through the protected, workflow-dispatch-only
  `remove-introductory-enrolment.yml` from `main`, with the pinned tool source SHA, the deployed
  build SHA, the report fingerprint, the `REMOVE_INTRO_ENROLMENT` confirm token and a 3–500
  character note. It reuses the production-only `PURGE_ATTESTATION_TOKEN` secret, is serialized
  with production deploys, and verifies afterwards that the Enrolment and requests are gone, no
  reachable row remains, the Terms and lessons are archived, and the Student, catalogue and
  administrators are intact. Its offline source contract,
  `bash deployment/qa/remove-introductory-enrolment-contract.sh`, and the pure decision unit
  harness, `php deployment/qa/remove-introductory-enrolment-unit.php`, run in the PR gate's
  production-tooling step. A session never runs the execute mode directly.
- **Administrator student-account reset:** the Students workspace profile exposes a
  `Reset student account` record action (`student-reset`, capability `dzn_manage_students`) that
  removes one Student's operational history inside the reviewed purge table classification:
  closed introductory requests, enrolments, proposals, coordination cases, teacher assignments,
  availability assents and terminal preparations are deleted, Terms and lessons are archived
  (never deleted), and an unshared, unreferenced accepted service arrangement is removed. It
  refuses anything outside that envelope (an open or privacy-erased request, a Term whose
  `payment_state` recorded money, a started or referenced lesson, a non-terminal or referenced
  post-intro preparation, a shared or referenced arrangement, or any downstream reference from
  excluded money/provider/class/notification tables). It never touches the Student row, the
  WordPress account, guardian grants, consents or profile preferences, runs in one transaction
  with `FOR UPDATE` re-checks, and records a `student.account_reset` audit event with the
  operator note. It is covered by `php platform/tests/student-account-reset-contract.php` and
  `php platform/tests/student-account-reset-unit.php` in the PHP source contracts job.
- **ENR11 wrong-Course repair:** the one-off correction for preparation
  `01M91W32C8G59SVZPXDH8813MT` (ENR11) is `deployment/qa/enr11-repair.sh` (report, then execute with
  a pre-state fingerprint and a verified full database export). It is pinned to that preparation,
  arrangement 13, enrolment 11, introductory Course 31 to standard Course 32, and it only succeeds
  when no offer, Term or lesson exists and the two Courses share an instrument. It updates the
  accepted arrangement and canonical enrolment through the deployed
  `AdministratorCourseRepairService`, records one `post_intro.course_repaired` audit event, and
  verifies the corrected lineage afterwards; it never deletes rows. Execute mode is dispatched only
  through the protected, workflow-dispatch-only `enr11-course-repair.yml` from `main`, with the
  pinned tool source SHA, the deployed build SHA, the report fingerprint and the
  `REPAIR_ENR11_COURSE` confirm token. It reuses the production-only `PURGE_ATTESTATION_TOKEN`
  secret and is serialized with production deploys. Its offline source contract,
  `bash deployment/qa/enr11-repair-contract.sh`, runs in the PR gate's production-tooling step. A
  session never runs the execute mode directly.
- **Mistaken no-show reversal:** the operator panel already owns this correction, but it sits inside
  one case page and a closed request can look terminal from the queue. When the mistake is certain,
  `deployment/qa/reverse-intro-no-show.sh` (report, then execute with a pre-state fingerprint and a
  verified full database export) performs the same reversal through the shipped
  `IntroNoShowReversalService`: the recorded outcome becomes `delivered`, a closure restores exactly
  the states it replaced, the coordination case reopens, and one audit event records the acting
  administrator and the note. It refuses everything the service refuses: a request that is not the
  named no-show, a closure that lost its previous state, a preparation that is no longer the
  non-delivered exception, an issued invitation, a lesson bound to an Enrolment or Term, or any
  downstream commercial artefact.
  Execute mode is dispatched only through the protected, workflow-dispatch-only
  `reverse-intro-no-show.yml` from `main`, with the pinned tool source SHA, the deployed build SHA,
  the request reference, the report fingerprint, the `REVERSE_INTRO_NO_SHOW` confirm token and a
  3–500 character correction note; the default mode is `report`. It reuses the production-only
  `PURGE_ATTESTATION_TOKEN` secret and is serialized with production deploys. Preparation resumes
  after the correction commits, so the platform's own continuation authority may queue the payment
  invitation, and an expired continuation window is reported rather than hidden. Report mode also
  returns the exact refusal guard breakdown — which of the preparation, lesson, invitation or
  downstream checks tripped, with the identifiers involved — so a stuck correction is diagnosable
  without a database shell — including, when a continuation is blocked, the exact weekly slot the
  Teacher's availability must cover. Its offline source
  contract, `bash deployment/qa/reverse-intro-no-show-contract.sh`, runs in the PR gate's
  production-tooling step. A session never runs execute mode directly.
- **Cancellation releases the continuation hold:** cancelling an introduction whose scheduled window
  already ended also releases its active Phase-Q continuation reservation (the operator-facing
  "place held" hold), so the Teacher's weekly slot stops blocking new bookings at that time. The
  release is a no-op for every cancellation without a continuation case or an active reservation,
  records the not-continuing decision and command evidence inside the same transaction, and never
  opens a case. It is covered by `php platform/tests/intro-cancellation-releases-hold-contract.php`
  (in the PR gate's PHP source contracts job) and by the ended-intro hold-release scenario at the
  end of `platform/tests/confirmed-intro-cancellation-runtime.php` (existing `Booking release
  runtime` job).
- **Continuation slot outside availability:** when an introduction was delivered at a time the Teacher
  had accepted outside their published availability, the post-intro preparation refuses with
  `teacher_unavailable` and leaves only that code and a Retry button. `deployment/qa/record-intro-continuation-override.sh`
  (report, then execute with a pre-state fingerprint and a verified full database export) records the
  same administrator-attested recurring-slot override the platform records when an Introduction is
  scheduled outside availability — using the confirmation's own stored time, timezone, Teacher and
  course — and then resumes the preparation. It refuses a missing request, confirmation or
  preparation, and a note shorter than three characters; it writes one idempotent override row keyed
  to the confirmation and returns early when published availability already covers the slot. Execute
  mode is dispatched only through the protected, workflow-dispatch-only
  `record-intro-continuation-override.yml` from `main`, with the pinned tool source SHA, the deployed
  build SHA, the request reference, the report fingerprint, the `RECORD_INTRO_OVERRIDE` confirm token
  and a 3–500 character note; it reuses the production-only `PURGE_ATTESTATION_TOKEN` secret and is
  serialized with production deploys. Report mode also shows the invitation's dispatch state —
  queued, handed off to the provider, or failed with a controlled error code — so delivery is
  verifiable without a database shell. The Post-intro automation page offers the same attested
  override beside a `teacher_unavailable` preparation, showing the weekly slot it must accept, so the
  repair does not require a dispatched command. Its offline source contract,
  `bash deployment/qa/record-intro-continuation-override-contract.sh`, runs in the PR gate's
  production-tooling step. A session never runs execute mode directly.
- **Intro pre-flight diagnostic:** a failed admin "Create intro" shows only an opaque
  `EWI-…` reference and the host keeps no readable PHP error log for it, so
  `deployment/qa/intro-preflight-diagnostic.sh` runs the same read-only pre-flight on the host
  and reports only safe machine refusal codes/counts for each check (never student
  location/timezone, teacher or course names, raw occupancy rows, preview payloads or free-text
  exception messages). It writes nothing, takes no backup, needs no confirm token and no
  attestation, and is dispatched only through the protected workflow-dispatch-only
  `diagnose-intro-preflight.yml` from `main`; that workflow writes the JSON only to its
  explicit-retention artifact and never tees raw output to Actions logs. Its offline source contract,
  `bash deployment/qa/intro-preflight-diagnostic-contract.sh`, runs in the PR gate's
  production-tooling step.
- **Post-intro enrolment read-only diagnosis:** a stuck post-intro enrolment recovery has no
  authorised read-only production path keyed by an Enrolment reference — the corrective report
  modes all require the booking-request reference (`REQ-…`), which an incident like "records
  removed, student still active" cannot supply. `deployment/qa/diagnose-post-intro-enrolment.sh`
  reports the recorded states for one Enrolment (by `ENR-…` reference), one booking request
  (by numeric id) or one post-intro activation job (by positive numeric `job_id`, resolved
  read-only to its preparation, booking request and enrolment) on the host, plus a bounded
  identifier/reference inventory of failed activation jobs: the historical lesson and schedule
  occurrence, the continuation hold, the offer, checkout, settlement and activation states, and
  the notification and audit trail. Free-text notes, exception/conflict/last-error details, summaries and feedback reasons
  are removed or redacted as `[redacted]`, and student city/country/timezone are not selected or
  emitted. It writes nothing, takes no backup, needs no confirm token and no attestation, and is
  dispatched only through the protected, workflow-dispatch-only
  `diagnose-post-intro-enrolment.yml` from `main` with the exact current `main` SHA and the
  deployed build SHA; that workflow writes the JSON only to its explicit-retention artifact and
  never tees raw output to Actions logs. Its offline source contract,
  `bash deployment/qa/diagnose-post-intro-enrolment-contract.sh`, runs in the PR gate's
  production-tooling step and proves the payload executes SELECT statements only.
- **Bounded SSH connection handling:** every production SSH workflow pins `StrictHostKeyChecking yes`,
  `BatchMode yes`, `ConnectTimeout 20`, `ServerAliveInterval 15` and `ServerAliveCountMax 3`;
  the read-only `production-release-diagnostic.sh` retries at most once only for recognised
  pre-connect transport failures (never authentication, host-key or remote-script failures),
  captures stdout so failed attempts emit no partial payload, and reports the attempt count;
  mutating deploy/corrective workflows never wrap the remote operation in a blind retry. Covered
  by `deployment/qa/production-release-diagnostic-contract.sh`.
- **Runner connectivity evidence (ORP-INFRA-007):** every production-SSH workflow runs the
  non-mutating `deployment/qa/runner-connectivity-evidence.py` before configuring SSH. It emits
  one sanitized `RUNNER_CONNECTIVITY_EVIDENCE={...}` JSON line containing bounded HTTPS public
  IPv4/IPv6 discovery (with fixed error codes), UTC timestamps, run/job/attempt metadata, target
  host/port, bounded DNS resolution, and one non-authenticated TCP/22 SSH-banner probe with
  duration, closed outcome, and `ok` / `confirmed_pre_connect` / `ambiguous_transport_failure`
  classification. It never invokes SSH authentication, prints raw banners/errors or secrets, or
  blocks an authorised operation (it always exits 0; the workflow step also guards with
  `|| true`). It adds no mutating retry and no SSH connection reuse. Covered offline by
  `bash deployment/qa/runner-connectivity-evidence-contract.sh` in the PR gate's
  production-tooling step; the contract also verifies all 24 production-SSH workflows wire the
  step before SSH configuration.
- **ubuntu-slim runner policy (ORP-INFRA-007):** the five protected read-only diagnostic SSH
  jobs (`diagnose-intro-preflight`, `diagnose-post-intro-enrolment`,
  `diagnose-production-google-oauth`, `diagnose-production-release`,
  `diagnose-production-static-serving`) and 17 compatible production-SSH jobs
  (`deactivate-production-maintenance/restore`, `delete-test-student/delete-student`,
  `dispatch-production-calendar-projections/dispatch`, `enr11-course-repair/repair`,
  `install-production-host-tooling/install`, `provision-production-legal-pages/provision`,
  `provision-production-projection-worker/provision`,
  `provision-production-reschedule-actors/provision`, `purge-production-test-data/purge`,
  `reconcile-duplicate-students/reconcile-students`,
  `record-intro-continuation-override/override-preparation`,
  `recover-production-calendar-job/recover`, `recover-sms-provider-error-114/sms-provider-error-114`,
  `remove-introductory-enrolment/remove-introductory-enrolment`,
  `remove-stray-canonical-lessons/remove-stray-lessons`, `retire-imported-enrolment/retire-enrolment`,
  `reverse-intro-no-show/reverse-no-show`) run on `ubuntu-slim` (1 CPU, 5 GB RAM, unprivileged,
  hard 15-minute job limit) with `environment: production`, explicit `timeout-minutes` ≤ 15, an
  explicit tooling-availability step, connectivity evidence before SSH, pinned SSH controls,
  `persist-credentials: false`, exact-revision validation, no privileged/container commands and no
  automatic remote retry loops; read-only diagnostics retain read-only/artifact restrictions and
  no confirm/attestation tokens. `deploy-production.yml` uses a reviewed split: `source-gate`
  (bounded `ubuntu-24.04` validation, exact main SHA and validated-commit gate), `deploy`
  (`ubuntu-slim`, timeout 14, transport and canonical mutation with the unreduced backup/off-site
  cutover/migration safeguards), `verify` (bounded `ubuntu-24.04`, timeout 35, unreduced smoke
  probes plus primary/independent confirmation decision), `recover` (`ubuntu-slim`, timeout 12,
  maintenance activation and guarded automatic application rollback/fail-closed activation when
  verification fails or its decision is unavailable), and `finalize` (`ubuntu-24.04`, timeout 10,
  unconditional deployment-record artifact assembly, verified stage-artifact digest handoff and
  upload-outcome enforcement, `always()` failure issue notification and final failure conclusion).
  Both slim deploy/recover jobs run from the exact trusted main SHA, carry
  `environment: production`, verify tools and connectivity evidence before pinned SSH, have no
  local PHP, no privileged/container tooling, no blind retry loops and no failure masking on the
  remote mutation; artifact-stage uploads after a completed deploy are non-fatal evidence steps so
  verification and recovery always run, while their outcomes must succeed before `finalize` can
  mark the release verified. Smoke/confirmation/rollback operations are not shortened;
  the split keeps the failure-path decision and rollback out of the hard-limited runner and
  preserves exact-revision and artifact-digest handoff. `ubuntu-slim` has no PHP, so PHP-dependent
  workflows keep their unchanged offline contracts/PHP unit checks in a bounded `ubuntu-24.04`
  `validate` job (or the existing `install-production-host-tooling/verify`/`source-gate` job)
  checking out trusted dispatched main (`github.sha`/`main`, never an input ref). The nine
  `source_sha`-input workflows whose PHP-dependent validation moved to a validate job also lock the
  exact wrapper/payload/guard/connectivity files executed by the slim job to trusted main through
  `deployment/qa/diagnostic-source-lock.sh`; `reconcile-duplicate-students` keeps its PHP-free
  contract in the slim job on the same `source_sha` checkout and needs no split or source lock. The
  four main-checkout split workflows check out trusted dispatched main in both jobs and require
  `git rev-parse HEAD == COMMIT_SHA` in the slim validation step. Slim jobs retain inline
  confirmation/regex/ancestry validation and execution from the reviewed source; slim jobs that
  accept `source_sha` check it out first and then run inline ancestry validation before any
  checked-out script execution, `bash -n`, connectivity evidence, SSH or secret use. Heavy CI,
  Docker runtime tests, build jobs and `publish-articles.yml` (observed 858 s of the 900 s limit)
  remain on `ubuntu-24.04`. The policy is enforced offline by
  `deployment/qa/runner-connectivity-evidence-contract.sh` in the PR gate's production-tooling
  step (including an offline source-lock mismatch/missing proof). Never globally replace runner
  labels, shorten backup/migration/verification/rollback operations to fit the hard limit, add
  blind retries, or weaken firewall/host-key/attestation controls.
- **Calendar recovery and static-serving diagnostics:** `production-calendar-job-recovery.php`
  emits safe machine error codes only (no character-filtered error hint text), and
  `production-static-serving-diagnostic.sh` emits only `.htaccess` directive names and
  DocumentRoot presence (never directive values, rule lines or DocumentRoot paths). Their
  workflow-dispatch-only outputs are written directly to artifacts (never teed to Actions logs)
  with explicit 7-day retention.
- **SMS Provider error 114 recovery and verification:** `deployment/qa/sms-provider-error-114-recovery.sh`
  (report, test, then recover with a report fingerprint and a verified full database export) identifies
  failed SMS notification rows and safely requeues only still-relevant notifications through audited
  queue state updates; obsolete booking requests, historical absence notices and expired records are
  skipped, the original failure is preserved in an audit event, and duplicate requeue is refused.
  Recovery is bound to the exact failed delivery, SMS channel, attempt identity, current corrected
  parameter contract (template/parameter validator shape) and authoritative locked state. Rows
  carrying an unknown/ambiguous/conflicting hand-off code are never requeued (shared ambiguity
  predicate at report selection and locked revalidation). Only exact new verified 114 evidence is accepted (`refused_mobile_failed_parameter_validation_114`
  for the SMS-only term-payment student queue and `refused_parameter_validation_114` for
  single-channel SMS rule deliveries); legacy `mobile_failed_parameter_validation_114` /
  `parameter_validation_114` and lookalike codes remain reportable for diagnosis but are refused for
  recovery. Successful recovery writes the distinct marker
  `requeued_after_verified_sms_114_refusal`; old marker-only rows require review.
  Rule-delivery recovery inspects the complete locked attempt history and refuses multi-channel
  deliveries, sibling channel evidence, unfinished/ambiguous attempts, missing sequences, any prior
  attempt without positive non-acceptance proof, newer acceptance, changed raw evidence/error
  tokens (canonical persisted tokens are compared without sanitization), or expiry (revalidated
  with a fresh clock after both row and attempt `FOR UPDATE` locks). Student 114 rows with
  populated `handed_off_at` acceptance evidence are refused. Locking-read failures abort and roll
  back the whole batch. The candidate scan is explicitly scoped per table with aligned SQL/PHP
  predicates, bound to the report fingerprint, and returns a structured failure for read errors
  or truncation that is ineligible to authorize recovery; no multi-channel rule is ever
  replayed to recover one leg. Published report/recovery output carries only a closed vocabulary of
  allowlisted labels, registered event/kind/channel values or redacted labels, IDs and digests
  (never raw stored error, attempt-outcome, provider reason or malformed identifier text), and any
  failed post-update audit verification read, count or exact expected-evidence check (including
  attempt identity, parameter-contract digest and backup checksum) aborts and rolls back before
  COMMIT. Mutating `test`
  and `recover` workflow dispatches require `source_sha` to equal exact current `origin/main` and the
  dispatched main SHA; only read-only `report` may inspect a reviewed main ancestor. The deployed
  build SHA remains bound as an ancestor and verified by the shared mutation guard.
  Test mode sends both corrected affected SMS templates to the approved configured academy test number
  and reports provider acceptance only (never delivery confirmation). Report mode writes nothing; test
  and recover are dispatched only through the protected, workflow-dispatch-only
  `.github/workflows/recover-sms-provider-error-114.yml` from `main`, with the reviewed source SHA,
  deployed build SHA, `RECOVER_SMS_ERROR_114` confirm token and production-only attestation secret, plus
  the fingerprint for recover. Its offline source contract,
  `bash deployment/qa/sms-provider-error-114-recovery-contract.sh`, runs in the PR gate's production
  tooling/production-contracts step, and the disposable MariaDB two-connection proof
  `platform/runtime/bin/run-sms-114-recovery-runtime.sh` runs in the required
  `Post-intro runtime lifecycle` check. A session never runs the script directly.
- **Backup and rollback tooling:** `deployment/qa/backup-point.sh` takes one verified production
  rollback point on the host — by default a format 1 full-site point (gzip + SHA-256 database
  export, a `public_html` archive without `wp-content/cache`, and a manifest recording the
  `main-<12 SHA>` build identity, `dzn_platform_schema_version`, duration and hashes) or with
  `--database-only` a format 2 database-only point under `db-points` with no file archive. Local
  fallback keeps the newest `DZN_BACKUP_KEEP=2`; remote points are uploaded payload-first with
  per-file remote SHA-256 verification and manifest-last completion, then subject to tiered
  retention (full daily 7 / weekly 4 / monthly 3 reuse; database hourly 24 / daily 7 reuse; at
  least two complete verified points). Retention inventories fail closed on listing/read errors,
  validate each point's manifest and sidecars, and before destructive enforcement re-verify every
  remote payload SHA-256; corrupt or partial inventories refuse pruning. Remote pruning is
  report-only by default (`DZN_BACKUP_PRUNE_ENABLED=0`) and only enabled after complete remote
  backups and retention safety are demonstrated.
  `deployment/qa/restore-point.sh --confirm RESTORE` restores the newest or a named format 1 full
  point under maintenance mode, refuses a corrupt archive, a missing token or a schema that does not
  pair with the deployed code, and prints the point's build identity to redeploy.
  `restore-point.sh --database-only --confirm RESTORE` restores a verified format 2 database-only
  point from `db-points/` when the live deployed build/schema pair matches the manifest; schema
  compatibility is exact and non-overridable (even `--force`; a schema mismatch needs a matching
  full rollback-point restore or separate guarded operator recovery), while a matching-schema build
  mismatch may still be accepted only for database-only recovery with `--force`. It uses the same
  maintenance barrier, pre-restore safety export, WP-CLI/direct import fallback and smoke checks
  while leaving application files unchanged. Both its pre-restore safety
  export and database import keep WP-CLI as primary and fall back to direct `mariadb-dump`/
  `mysqldump` and `mariadb`/`mysql` clients with the password only in `MYSQL_PWD` when the hardened
  production PHP CLI cannot run WP-CLI database commands. Isolated non-production drills require
  `--allow-alt-root` **and** `--config-override <absolute-php-file>`; the override and live
  alt-root `wp-config.php` must both use a narrow allowlisted literal define form with identical
  `DB_NAME`/`DB_USER`/`DB_PASSWORD`/`DB_HOST` values (exact PHP string-literal decoding; unsupported
  escapes refused) and a local DB transport that primary and direct clients interpret identically:
  `localhost`, `localhost:/absolute/socket`, `127.0.0.1[:port]` or `[::1][:port]` (direct TCP
  clients receive `--protocol=TCP`; socket uses `--socket` with no ambiguous host), enforced before
  any WordPress bootstrap or mutation. The validated override bytes are hash-bound to a private
  copy, atomically installed over a non-symlink live config for pre-swap operations (no-follow
  replacement), and staged as the restored `wp-config.php` (fresh salts/DB config); failed tree or
  config recovery preserves the original config/previous tree and target lock and reports the path.
  It is refused without `--allow-alt-root`, on the canonical production root, for
  relative/symlink/unreadable/invalid/ambiguous/conditional/duplicate/commented-only/disallowed
  config, when the override resolves inside the canonical production tree, or on a DB-target or
  local-transport mismatch. The archived `wp-config.php` is excluded during override extraction;
  a private ownership-checked restore lock keyed to the canonical target root (independent of
  backup storage) serializes mutations; file staging, regular archive root/config/plugin/theme
  checks, archive-vs-manifest strictly parsed unconditional single-declaration build/schema
  identity, and staged maintenance-barrier verification all complete before pre-restore
  export/import. The maintenance barrier is the WordPress root `.maintenance` file with a
  non-expiring operator-cleared `$upgrading = PHP_INT_MAX` value (matching WordPress's active
  rule while never time-expiring; verified at staging, immediately before the primary import,
  again before any direct fallback and once more at the direct client launch boundary after
  fallback connection discovery, before/after swap and around smoke; barrier loss stops the
  restore without retrying, reports possible partial database state, and failure recovery
  restores the persistent barrier until an operator verifies/clears it), not
  `wp-content/.maintenance`; `--dry-run` invokes no WP-CLI for drills; schema/build identity is
  parsed from plugin files without loading plugins and validates the canonical top-level bootstrap
  header (only the `defined('ABSPATH') || exit;` guard and complete literal `define` statements may
  precede the single target declaration; early-return/unreachable, inactive/control-scope, mixed,
  concatenated, duplicate and conflicting declarations rejected); direct fallback clients use
  `--no-defaults` and explicit `--protocol=TCP`/`SOCKET` with no implicit host/transport; and
  `backup-point.sh` verifies captured-archive plugin identity, plugin schema, theme asset and tar
  exit status. Non-canonical drills require an explicit http(s) loopback `DZN_RESTORE_SMOKE_URL`
  (curl bypasses proxy/curlrc). Its source contracts are
  `bash deployment/qa/backup-rollback-contract.sh` and
  `bash deployment/qa/restore-database-point-contract.sh` (format 2 database-only manifest check,
  dry-run, import, build mismatch, sidecar corruption and full/db separation), which run in the PR
  gate's production tooling step and are offline; the real-MariaDB proof runs via
  `platform/runtime/bin/run-restore-point-fallback-runtime.sh` in the required
  `Post-intro runtime lifecycle` check.
  `deployment/qa/backup-health.sh` is installed as `~/bin/dzn-backup-health.sh` and runs hourly at
  minute 47 read-only against host logs/local points and read-only `rclone about`/`lsf` metadata,
  emitting one sanitized `BACKUP_HEALTH=<json>` line and exiting non-zero on alerts for missed or
  stale schedules, failed/checksum/incomplete uploads, local fallback leftovers, insufficient
  recovery points, expired remote points or low Drive quota; its offline source contract
  `bash deployment/qa/backup-health-contract.sh` runs in the PR gate production-tooling step.
  Post-restoration external-provider reconciliation (Stripe, Google Calendar/Meet, Meta/WhatsApp,
  SMS.ir, email) is documented in `docs/BACKUP-ROLLBACK-RUNBOOK.md` and must never replay payments,
  refunds, messages or calendar events.
  `deployment/qa/upload-cutover-backup.sh` is installed as
  `~/bin/dzn-upload-cutover-backup.sh` and invoked by `production-deploy.sh` before any production
  mutation when `DZN_CUTOVER_OFFSITE_BACKUP=1` (canonical deploy workflow); it validates the four
  preflight payload files, requires crypt remote, verifies remote SHA-256 payload-first and
  manifest-last, aborts deploy before mutation on failure, preserves local backups and applies
  report-only latest-2 complete cutover retention under existing `<DZN_BACKUP_REMOTE>/cutover`
  (exact `DZN_BACKUP_PRUNE_ENABLED=1` enables purge after verified manifest and payload checks;
  incomplete/unrelated preserved). Current-point post-manifest listing/readback or retention
  inventory defects fail in both modes without `CUTOVER_OFFSITE=ok` or purge, removing the current
  run's unverified/invalidated completion manifest after publication (cleanup failure warns and
  still fails; ambiguous duplicate current paths, unproven manifest uniqueness (including a failed
  first post-publication listing), missing current manifests or failed current listings/uniqueness
  checks are never deleted and require operator verification); current-point presence/uniqueness/
  validity and flag are established before any historical scan. After a new point is verified, report-mode historical retention
  inventory/plan faults are emitted as `status=degraded mode=report` `CUTOVER_OFFSITE=ok` without
  purge (so deploy is not blocked by an older damaged point), while enforcement remains fail-closed
  without purging. A timestamp plan excluding the current verified point refuses enforcement without
  purge and degrades report mode while preserving that point without proposing its deletion. Its offline
  contract `bash deployment/qa/upload-cutover-backup-contract.sh` runs in the PR gate
  production-tooling step.
  The protected read-only release diagnostic reports metadata-only operational verification for
  the backup surface: installed four script presence/mode/bytes/SHA-256, full/DB/health cron line
  counts and expected schedules, health log sanitized summary and remote full/DB/cutover metadata
  inventories (no raw cron lines, paths, secrets or tokens). Its source contract is
  `bash deployment/qa/production-release-diagnostic-contract.sh` in the PR gate production-tooling
  step. Dispatch host-tooling install before the next canonical deploy after any cutover uploader
  update: deploy intentionally fails closed before mutation when the installed uploader is missing.
  Installing the tooling on the host and taking the first point is dispatched only through the
  protected, workflow-dispatch-only `.github/workflows/install-production-host-tooling.yml` from
  `main`, with the exact current `main` SHA, the literal `INSTALL_HOST_TOOLING` confirm token and
  the `production` environment. It creates `~/bin` (0700), copies the four reviewed scripts as
  `~/bin/dzn-backup-point.sh`, `~/bin/dzn-restore-point.sh`, `~/bin/dzn-backup-health.sh` and
  `~/bin/dzn-upload-cutover-backup.sh` (0700), performs one checked crontab read and fails closed on
  any read/ambiguity instead of treating it as empty, appends the daily 03:07 host-cron full line,
  the hourly `--database-only` cron line and the hourly minute-47 health cron line only when each
  marker is absent, writes once and verifies the read-back preserved unrelated jobs, then takes one
  full point with `DZN_BACKUP_REMOTE` empty (`OFFSITE=skipped`). Its
  source contract, `bash deployment/qa/install-host-tooling-contract.sh`, runs in the same PR gate
  step and is offline. A dispatch can copy four reviewed scripts, append the three idempotent cron
  lines and take a point; it cannot restore, delete, deploy, migrate, purge or read a credential. The
  installed cron then runs on the host, and the encrypted rclone remote stays an owner action.
  **Restore remains operator-only and never runs from CI.** The procedure is
  `docs/BACKUP-ROLLBACK-RUNBOOK.md`.
- **Meta WhatsApp template creation:** `.github/workflows/create-meta-whatsapp-templates.yml`
  creates the reviewed templates from `deployment/notifications/meta-whatsapp-templates.json` in
  the owner's Meta WhatsApp Business Account, so the platform can later map them via
  Integrations → WhatsApp → "Refresh approved Meta templates". The manifest is the closed contract
  for exactly the ten allowlisted events in `fa` and `en`, with the reviewed variable order,
  Utility/Marketing category, copy owner and review date; approval is never assumed. It is
  workflow_dispatch-only, runs in the protected `production` environment from `main`, and is bound
  to the exact current origin/main SHA plus the `CREATE_WA_TEMPLATES` confirm token; the default
  mode is `dry_run` (list + report only), and `apply` creates only the missing templates with ~2s
  pacing. The list reports each existing template's Meta category beside the reviewed category,
  flags mismatches, and names Delnavazan-prefixed templates outside the manifest without changing
  them. It uses only the `META_ACCESS_TOKEN` and `META_WABA_ID` secrets, never prints them, and
  fails closed if either is missing. It can list templates (GET) and create missing ones (POST); it
  cannot update, delete, send a message, deploy, migrate or purge. Its source contract,
  `bash deployment/notifications/meta-whatsapp-template-create-contract.sh`, runs in the PR gate's
  production-tooling step and is offline. Template deletion is deliberately not automated: a
  retired name is removed only through the reviewed operator process after its replacement is
  approved.
- **Article publishing:** `.github/workflows/publish-articles.yml` applies the reviewed article
  bodies and Rank Math SEO meta from `docs/articles/improved/*.md` (58 files, merged at #658) to
  the live WordPress posts they describe, from a runner over SSH + WP-CLI. It is
  workflow_dispatch-only, runs in the protected `production` environment from `main`, and is
  bound to the exact current origin/main SHA plus the `PUBLISH_ARTICLES` confirm token; the
  default mode is `dry_run` (locate + report only), and `publish` updates after writing a
  per-article pre-image backup. The runner-side parser
  `deployment/articles/publish-articles-plan.php` turns each article into a payload (slug from
  the exact URL path segment, SEO title/meta/focus keyword, tags, and the Markdown body converted
  to HTML with the honesty note, SEO block and header metadata excluded); the host-side processor
  `deployment/articles/publish-articles-host.php` locates each post BY SLUG (refusing when absent
  or ambiguous), and can update post_content, the Rank Math meta (`rank_math_title`,
  `rank_math_description`, `rank_math_focus_keyword`) and the post_tag terms of an existing post,
  then reads it back and proves the content hash. It can update the content + SEO meta of existing
  posts selected by slug and take pre-image backups; it cannot create a post, change a slug or a
  post status, delete anything, deploy, migrate or touch finance. It also verifies the live
  deployed build matches the exact current-main SHA, requires the protected
  `PURGE_ATTESTATION_TOKEN` secret as `DZN_MUTATION_ATTESTATION`, and in `publish` mode takes a
  verified full database export before writing in addition to per-article pre-images (`dry_run`
  skips the database export). Its source contract,
  `bash deployment/qa/publish-articles-contract.sh`, runs in the PR gate's production-tooling step
  and is offline; it also proves all 58 articles parse to a complete payload and that every
  workflow `run:` block parses with `bash -n`.
- **Production mutation safety guard:** calendar job recovery, calendar projection dispatch, legal
  draft provisioning, projection-worker provisioning and reschedule/replacement/calendar
  service-actor provisioning workflows pass `PURGE_ATTESTATION_TOKEN` as
  `DZN_MUTATION_ATTESTATION` and source `deployment/qa/production-mutation-guard.sh` on the host
  to validate the protected attestation digest, verify the deployed build identity from the plugin
  header without executing plugin code and fail closed on a deployed/database schema mismatch,
  then take a verified full database rollback point before mutation.
  `deactivate-production-maintenance.yml` is the documented emergency exception
  (availability-only flag change with no DB/content/code write; exact main/SHA/confirm and deploy
  concurrency still apply). Control matrix and residual rationale are in
  `docs/engineering/orp/20-PRODUCTION-WORKFLOW-SAFETY-CONTROLS.md`; offline verification is
  `bash deployment/qa/production-workflow-safety-contract.sh` and
  `bash deployment/qa/production-mutation-guard-unit.sh` in the PR gate's production-tooling step.
  `provision-production-reschedule-actors.yml` is operator-only for ORP-SEC-013 / ORP-REM-055: it
  creates or reuses three dedicated least-privilege subscriber service users (schedule-only,
  lesson+schedule, provider-integration-only) and rebinds the three actor options transactionally
  under an advisory lock on a non-reconnecting, verified-InnoDB connection without modifying
  existing accounts, refuses persistent external object-cache configurations before writes,
  transports the attestation token as opaque stdin data rather than SSH arguments, verifies the
  three real actor guards and publishes only closed-schema outcome/backup/refusal evidence gated on
  valid outcome plus exactly one backup proof; its source
  contract `bash deployment/qa/provision-production-reschedule-actors-contract.sh`, evidence
  validator/unit checks and offline behavioral unit
  `php deployment/qa/provision-production-reschedule-actors-unit.php` run in the PR gate's
  production-tooling step, and the legacy replacement-actor provisioning
  workflow/script/payload/contract are retired and removed. Sessions never dispatch it and never
  handle the attestation secret. No production dispatch or secret read is authorised for sessions.
- **Service tests:** `tools/ci/check.sh services` (runs `services/tests/run-all.sh` on PHP 8.3
  with `pdo_sqlite`, `sqlite3`, `curl`, `mbstring`). The Pi archive provisioning/forced-command
  fixture `services/tests/pi-archive-provisioning.php` runs in that suite: it exercises the
  repository-generated forced command (root/marker/rsync/log/helper bindings), no-follow
  directory/log/authorized_keys/.pub handling with symlink, dangling-symlink, wrong-mode,
  duplicate/missing managed-line rejection, every `dzn-archive-op` operation under a temporary
  root, rooted rsync delegation and the mode-0600 redacted helper operation log;
  `platform/tests/recording-archive-contract.php` guards the no-follow provisioning helper
  (`services/infra/pi-archive-provision.py`), helper/root/log source contracts in `PHP source
  contracts`.

Rules:

- State which environment ran the checks (native PHP 8.3 or the container image). Never claim
  container parity you did not verify.
- **Never** weaken, skip or delete a contract test to make a change pass. Fix the code or stop.
- The **PR runtime gate is authoritative**. A green local run never substitutes for green CI,
  and a pending or skipped required check is never treated as passing. On RCA-2 the five gate
  required checks still complete successfully through their explicit fast-path steps (never
  job-level skipped) and the trusted guard emits its independent classification; full heavy
  runtime jobs are skipped only when not required and the scheduled comprehensive regression proves
  them weekly.
- Tests and acceptance data use synthetic identities only. Never use real academy data,
  real student/teacher identities, or live payment details. Follow the pre-launch acceptance
  rules in `README.md`.
- Never commit secrets, tokens, keys or `.env` values. Document required variables without values.

### 2.2 Docker retirement

The local agent path does **not** require Docker: lint, source contracts and the recording
services run natively on PHP 8.3 (`tools/ci/check.sh lint|contracts|services|all`), and the
container is optional parity. The runtime suites (`platform/runtime/bin/run-*-runtime.sh`) are the
only remaining Docker dependency and are **CI-only for sessions**: the PR runtime gate runs them,
and a green native run never substitutes for green CI. Removing Docker from the repository
entirely means replacing that harness with a native MariaDB/WordPress setup, or deleting the
suites — both need governance review and a workflow change.

## 3. Change discipline

- One concern per PR; keep diffs reviewable and inside the stated scope.
- Preserve existing behaviour unless the PR explicitly changes it, and say so.
- Do not edit unrelated files, reformat untouched code, or bump dependencies opportunistically.
- Production is read-only for sessions by default. A session never runs a migration, charge,
  notification or calendar mutation against production, and never writes to the production database
  directly. The one exception is a corrective command enumerated in §2, dispatched through its
  protected, workflow-dispatch-only workflow from `main` with the exact source and deployed SHA, a
  read-only report, a verified database export, the report fingerprint and the confirm token. A
  session dispatches such a command; it never executes the script itself and never handles the
  attestation secret. Adding a new corrective command is a governance change (§1.1) with its own
  source contract.
- If a required check cannot be fixed inside the branch scope, stop and report the blocker.
  Never merge around a failing check.

## 4. Verification and handoff

- Each session reports PR URL, changed files, checks and the environment that ran them, risk,
  rollback and the self-review record. No local production build exists.
- OpenCode verifies required CI for the exact head SHA, merges through protections, dispatches the
  canonical workflow when the change needs to reach production, then confirms the deployed SHA,
  smoke results and release record.
- A pending, skipped or failed required check is not a pass. A successful workflow run alone is not
  evidence that production serves the expected commit.
- Never claim a merge, deploy, permission or Mac-level Docker audit without direct evidence.
- Advisory review, when used, is reported with its source and the SHA it was given.
- The handoff also records the native reviewer verdict and the exact revision reviewed for
  comprehensive/debugging changes, or why independent review was not triggered because the change is
  simple/minor (§1.6); how each blocking finding was disposed of; and whether production was
  redeployed and which SHA it serves. When comprehensive/debugging work completes under the bounded
  fallback/unavailability completion threshold with no usable reviewer verdict, the PR body must
  record before merge — and the handoff must repeat — the attempted revision(s), invocation/child
  session identifiers or "no child ID received" with the native evidence resolving the original
  invocation's terminal state and child state, the bounded fallback outcome and error/unusable-output
  evidence, configuration/availability verification and single retry or documented no-retry reason,
  exact-head green required GitHub check evidence, resolved review threads and residual risk, and
  must explicitly state **no usable verdict; not approval**. When it completes under the five-cycle
  exception, the handoff records the final substantive review attempt on the exact candidate head
  SHA, the usable non-approval verdict(s) and unresolved findings with disposition, exact-head green
  required GitHub check evidence, resolved review threads, residual risk, and that the cycle limit
  was reached; this separate path does not require fallback exhaustion or an unusable verdict and is
  not approval. Neither the PR body nor the handoff may present the attempted review as a reviewer
  verdict or present a usable non-approval verdict as no usable verdict.

## 5. Repository map

- `platform/` — canonical Delnavazan Platform plugin and backend/application services.
- `theme/` — Delnavazan WordPress theme and user-facing frontend.
- `deployment/` — guarded production release and read-only QA tooling (protected release path).
- `.devcontainer/` — PHP 8.3 CI-parity image for containerized agent sessions.
- `tools/ci/` — `check.sh` plus the `run-in-container.sh` wrapper for lint and contracts.
- `opencode.jsonc` — project-level OpenCode default model and primary agent configuration.
- `.opencode/` — project-level OpenCode `reviewer` subagent, permissions and manual review command.
- `legacy-review/` — migration notes; not active code.

`README.md` and `deployment/README.md` remain authoritative for product background and release
mechanics. This file is authoritative for **who may do what**.

## 6. Contract synchronization (execution-agent-owned)

Whenever OpenCode changes CI checks, build or test scripts, package-manager commands,
Node/PHP/runtime versions, Docker build requirements, or any workflow in
`.github/workflows/**`, it must review and update this `AGENTS.md` in the
**same commit** so every session receives the current commands and boundaries.

- Record the exact executable commands that match GitHub Actions; never prescribe
  `npm ci`, `npm run lint`, `npm run build`, or `npm test` unless the repository
  actually defines and uses those commands.
- If a workflow change introduces a new check, make it mandatory for the affected
  PRs and describe it here. Never treat a skipped or pending required check as passing.
- OpenCode must refresh from current `origin/main` and reread `AGENTS.md` before
  beginning each new feature branch or resuming work after a release change.
- This document describes agent responsibilities; GitHub branch protections,
  permissions, and environment rules must separately enforce release access.
