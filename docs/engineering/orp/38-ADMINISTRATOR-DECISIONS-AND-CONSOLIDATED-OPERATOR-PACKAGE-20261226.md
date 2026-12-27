# DZN-ORP-001 — Administrator Decisions (2026-12-26 Follow-up), Consolidated Review Outcome and Operator Action Package

**Date:** 2026-12-26
> **Superseding note (2026-12-27):** This record preserves the A-16 decision history. The current
> consolidated operator package, backup/restore assurance, remaining financial assessments, SSH
> reliability report, Teacher role incident coverage, notification/classroom tracker and
> Q-3/Q-4/Q-5/Q-6 decision brief are in
> [`39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md`](39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md).
> Production now serves `main-52bedf21005e` (run `52029809986`; diagnostic `52030146768`), not
> `main-8f9d044a2447`; the §3/§4 items below remain historical detail and are consolidated/updated
> in `39`.

**Status:** Decision record **A-16** and consolidated operator/Administrator action package. Freeze
remains ACTIVE; **all 56 findings remain OPEN/unwaived**; no finding is closed, downgraded or
waived; production remains build `main-8f9d044a2447` (schema 66) until the merged remediation batch
(code PRs #1377–#1386 and #1388–#1391 through `dc55c4bd`) and this docs package are deployed through the canonical
protected workflow. This record does not itself authorise direct
production database edits, interactive production shell, secret access or untracked expenditure.

## 1. Administrator decisions (A-16, 2026-12-26)

The Academy Administrator recorded the following decisions following the plain-language brief in
[`35`](35-FINANCIAL-POLICY-DECISION-BRIEF-20261226.md), the consolidated evidence in
[`36`](36-FIN-001-003-CONSOLIDATED-VERIFICATION-AND-PR-1372-RETROSPECTIVE-20261226.md) and the
Phase 2 coverage register in [`37`](37-PHASE2-AUDIT-COVERAGE-REGISTER-20261226.md).

| Ref | Decision | Recorded scope / safeguards |
|---|---|---|
| **A-16.1 Q-1** | **APPROVED — Option A.** | Staff-initiated full refund to the original payment method is the default disposition for verified payments after booking/introduction closure (cancel/no-show/expiry/rebook). No automatic reactivation, alternative enrolment, account credit or waiver. Require an authorised refund decision, reason/note, complete audit and financial evidence. SLA: decision within **5 business days**; **1 business day** for duplicate/incorrect charge. Credit or alternative enrolment only by separately approved exception. |
| **A-16.2 Q-2** | **APPROVED — Option A.** | Refund the gross amount actually paid in the obligation currency's exact minor units; Delnavazan absorbs provider fees; no automatic fee deduction. Account for discounts, completed refunds, accepted chargebacks and previously reimbursed amounts; never exceed captured/remaining refundable exposure. Refund each paid instalment only within its paid/remaining amount; cancel unpaid future instalments when the refund terminates the enrolment. No currency conversion, no assumed exchange rate, no cross-course allocation and no customer-credit ledger. Future currency minor-unit/rounding rules require explicit configuration before enablement. |
| **A-16.3 Q-7** | **APPROVED — Option A.** | Keep the technical set-off in the existing authoritative payment/obligation ledger. No customer-account credits and no chargeback-fee pass-through. Finance remains responsible for external provider statement/cashbook reconciliation. Diagnostic aggregates remain triage-only counts/labels and are not event matching, reconciliation or repair authority. |
| **A-16.4 Q-8** | **APPROVED — Option A with safeguards.** | Approve a narrowly scoped, capability-gated **corrective Finance workflow** for ambiguous/unmatched financial evidence. It must reuse the existing reconciliation/financial authority; expose only sanitized evidence; require explicit operator mapping; validate target/amount/currency/provenance; be idempotent; and write complete audit evidence. It performs **no money movement** (no provider charge/refund). Mappings that could alter refundable balances, entitlements or obligations require **secondary independent authorisation** by a distinct authorised actor; purely informational triage corrections may use a single Finance authority. Approved triage/escalation SLAs: initial triage **1 business day**, escalate unresolved ambiguous/unmapped to Administrator **3 business days**, conflict/over-exposure review **1 business day**. This is an ORP corrective exception, not a general accounting platform. Until the workflow is deployed and verified, maintain **triage-only monitoring/escalation**; do not edit the database directly. |
| **A-16.5** | **APPROVED — ORP-ENR-004/005/006 remediation.** | Remediate ORP-ENR-004 (verify successor-Term instalment deadlines against the authoritative lesson schedule/payment rules), ORP-ENR-005 (align payment-link delivery with approved channel policy; UI status distinguishes generated/queued/dispatched/confirmed) and ORP-ENR-006 (preserve pre-fix reproduction evidence; correct stale notice/audit dedupe/idempotency while preserving financial integrity and audit; no unrelated features). Implemented and merged in PR #1377 (`18d6dadc`, reviewed head `5a52f8ee`; temporary DeepSeek independent-session review APPROVED exact, not GPT-6.2 approval; CI 27/27); finding remains OPEN/unwaived pending canonical deploy/formal verification. |
| **A-16.6** | **APPROVED — Production operational exceptions investigation and one operator package.** | Investigate and reconcile the 7 open `snapshot_missing_for_lesson` Finance exceptions through the existing authorised Finance workspace; establish affected lessons/cause/financial implications and recovery evidence without fabricating snapshots or substituting current pricing. Also investigate 13 failed reschedule notifications, 1 failed calendar reschedule job, 3 failed post-intro activation jobs and the outstanding `ready_for_review` attendance case; distinguish historical vs active and reuse existing post-intro reconciliation evidence (record 24). Deliver one consolidated operator action package (this record §3), no direct database edits or unauthorised shell. |
| **A-16.7** | **APPROVED — Attendance actor provisioning procedure.** | Verify provider-evidence actor remains configured and provision only the missing dedicated settlement actor through the approved mechanism. Verify both actors, authority separation and pending count. Do not replay/settle historical cases without eligibility/duplicate-settlement checks. Run the read-only release diagnostic after provisioning. Narrow CLI option `--settlement-only` merged in PR #1386 (`5098b68e`, reviewed head `c86d56af`; temporary DeepSeek independent-session review APPROVED exact, not GPT-6.2 approval; CI 27/27); operator runs it after canonical deploy. |
| **A-16.8** | **APPROVED — GPT-6.2 primary reviewer restored; consolidated cross-model review; remediate findings.** | Restore primary GPT-6.2 Sol `reviewer` (not temporary DeepSeek substitution) and conduct the consolidated cross-model review prioritising PR #1372, PR #1369, security containment/session authority, recording consent/playback authority, transactional notification administration and deployment/rollback safety. Retain exact revision/PR traceability; do not repeat completed evidence unnecessarily; record and remediate substantive findings. Finance consolidated review retry outcome and controls review findings are recorded in §2. |
| **A-16.9** | **APPROVED — Production-representative isolated test environment and operator-controlled restore rehearsal.** | Prepare requirements, cost/access request, isolation controls, sensitive-data handling and restore procedure before execution. Block real notifications, live payment and external production changes. Never restore over production. Escalate expenditure/access for Administrator authorisation before committing resources. Complete outstanding sanitized host/Pi/service/web PHP/MariaDB/cron/backup inventory. Plan/cost request in §4; no resources, credentials or expenditure committed. |
| **A-16.10** | **APPROVED — Cron diagnostic follow-up and ORP-DATA-001 formal fault-injection/independent verification.** | Safely distinguish valid third-party cron hooks/custom recurrences from genuinely malformed cron data; never modify production cron to satisfy validation; maintain fail-closed output. Diagnostic refinement merged in PR #1385 (`c8108082`, reviewed head `68dc669d`; temporary DeepSeek independent-session review APPROVED exact, not GPT-6.2 approval; CI 27/27), pending deploy/operator read-only diagnostic. Migration lease-fencing PR #1383 merged `6ac29c04` (reviewed head `f97b4c61`, temporary DeepSeek review APPROVED exact); ORP-DATA-001 remains OPEN/unwaived pending canonical deploy, production read-only diagnostic evidence and formal independent fault-injection verification. |
| **A-16.11** | **APPROVED — Continue Phase 2 audit and coverage.** | Continue auditing remaining domains; maintain coverage register with measurable denominators, completed scope, unreviewed workflows, unresolved invariants and gate requirements. Do not make every corrective implementation a prerequisite for Phase 2 closure unless governance requires it. Submit Phase 2 gate only when actual acceptance requirements are satisfied; continue to the next authorised phase after valid independent approval. Maintain freeze, safeguards, review and OPEN findings. |

## 2. Consolidated review outcomes and newly recorded findings

### 2.1 Primary GPT-6.2 controls cross-model review

The controls review session (`ses_d4e916792ffetrkOHieQlpugbj`) on exact revision
`60dc8d7f1b140eabb3d8321872ce713895792f7e` returned **CHANGES_REQUIRED** with eight substantive
source-proven findings. All eight are now recorded in `08-AUDIT-FINDINGS.md` and
`10-REMEDIATION-REGISTER.md`; remediation PRs merged and awaiting canonical deploy/formal verification:

| Finding | Severity | Issue | Remediation branch / PR |
|---|---|---|---|
| `ORP-SEC-008` | P1 | Support View containment lost when target session remains valid but switch/target transients and cookie are missing; switched target session can act as ordinary login | PR #1378 merged `b0059482` (with ORP-SEC-009; reviewed head `3fcec6cf`, temporary DeepSeek review APPROVED exact); close active Support Views before deploy |
| `ORP-SEC-009` | P2 | Support View full-access writes/elevation persisted before mandatory audit; audit failure swallowed | PR #1378 merged `b0059482` (reviewed head `3fcec6cf`; temporary DeepSeek review APPROVED exact) |
| `ORP-SEC-010` | P2 | Meta Pixel withdrawal neutralized local `fbq`/cleared cookies but did not instruct loaded provider to revoke, remove loader for in-flight load, lock global against late execution, or propagate to other open documents; Node harness did not execute provider script | PR #1384 merged `6f275d4c` (reviewed head `8020a613`; temporary DeepSeek review APPROVED exact); real-provider/browser verification pending deploy |
| `ORP-REC-005` | P2 | Recording disposition lookup cast DB failure to empty list; worker could commit `completed/no_capture_assets` | PR #1379 merged `8d457579` (reviewed head `9514d306`; temporary DeepSeek review APPROVED exact) |
| `ORP-CLS-003` | P2 | Google Meet capture convergence returned `already_disabled`/advanced guard timestamp without current provider read-back; withdrawal reused it, allowing stale local state to hide provider ON | PR #1381 merged `9a0957f9` (reviewed head `a97411da`; temporary DeepSeek review APPROVED exact); real-provider shape verification pending deploy |
| `ORP-NOT-004` | P2 | `PostIntroRepository::purchaseForOffer()` could not distinguish DB error from no purchase; post-intro resend/reminder payment guard could queue a prompt/audit on failed read | PR #1380 merged `c3d02730` (reviewed head `93c0916f`; temporary DeepSeek review APPROVED exact) |
| `ORP-DEP-002` | P2 | Auto-rollback checked live build/DB markers before host lock and did not revalidate before swap | PR #1382 merged `5765c75b` (reviewed head `ae3268da`; temporary DeepSeek review APPROVED exact) |
| `ORP-DATA-003` | P2 | Migrator option lease reclaim could overlap an active runner after lease expiry; marker/schema publication not fenced | PR #1383 merged `6ac29c04` (reviewed head `f97b4c61`; temporary DeepSeek review APPROVED exact); formal ORP-DATA-001 verification pending deploy |

### 2.2 Primary GPT-6.2 consolidated finance review

Prior attempt `ses_d4e916794ffexjKBLUzWRkTHE5` initially returned `BLOCKED` for missing inline
preflight; the resubmission ended as an execution failure (`provider.chatgpt-limit`, ChatGPT usage
limit), session GET outcome `failed`, idle, message `msg_2b171ae41001J7HmvEtf2343Sv`; **no usable
verdict; not approval**. The attempt was confirmed closed and one fresh bounded retry
(`finance-consolidated-review-retry-1-20261226`, child `ses_d4e6f8586ffeYqX2OEwNu2Zs67`) was run
after configuration/availability check and inline actual-filesystem preflight. Its first response
was evidence-gate `BLOCKED`; resubmission with inline preflight returned **CHANGES_REQUIRED** on
exact revision `60dc8d7f1b140eabb3d8321872ce713895792f7e` with four source-based findings. These
are now recorded as:

| Finding | Severity | Issue | Remediation |
|---|---|---|---|
| `ORP-FIN-004` | P1 | Failed exposure aggregate/event-history reads cast to zero/empty and can be used by commercial reconciliation, manual refund balance and intro refund ceiling to accept evidence against overstated balance | `ORP-REM-037` PR #1389 merged `75f1945d` (reviewed head `456db882`; temporary DeepSeek review APPROVED exact): checked reads fail closed; intro unit and Stripe runtime V6/V7 fault injection; deploy/formal verification pending |
| `ORP-FIN-005` | P1 | Intro refund/dispute events without intro metadata on the object do not attribute via related Charge/PaymentIntent object mappings to the intro obligation; loss/reversal not reflected in exposure | `ORP-REM-038` PR #1390 merged `bb7e0aaa` (reviewed head `789c6a70`; temporary DeepSeek review APPROVED exact after P1/P2/P3 corrections): related-object attribution/refusals, commercial-only fallback, worker-principal sanitized refusal exceptions; deploy/formal verification pending |
| `ORP-FIN-006` | P1 (POTENTIAL_RISK) | Cancellation after enrolment activation commit but before capacity handoff/Term creation can leave `current` enrolment with no Term and no retry; cancellation only records finance exception | Proposed `ORP-REM-039`: reconcile provably partial activation through existing enrolment/cancellation authorities or refuse closure with recoverable state; two-connection/retry runtime test |
| `ORP-FIN-007` | P2 | Late capture/paid-before-closure exception persistence failure swallowed; terminal refusal can hide captured money from retry | `ORP-REM-040` PR #1391 merged `dc55c4bd` (reviewed head `2cccfc6a`; temporary DeepSeek review APPROVED exact after correction cycles): failures propagate/retry across paid/refunded, fail-closed reads, atomic manual-settlement closed-confirmation exception/rollback; deploy/formal verification pending |

### 2.3 Existing direct-term findings and remediation status

`ORP-ENR-004/005/006` remain OPEN/unwaived. Pre-fix reproduction for ORP-ENR-006 was captured before
implementation (same portal notice id/body reused across `$100/$200/$300` changes; expired row not
refreshed; same-plan repeat/new-note audit collapsed to one row; `full→two_instalments→full` reused
old full offer/note). PR #1377 merged `18d6dadc` (reviewed head `5a52f8ee`; temporary DeepSeek
independent-session review APPROVED exact, not GPT-6.2 approval; CI 27/27) with the approved
corrections (Term-own Lesson 7 deadline, website+email delivery with structured status, offer-scoped
portal notices/legacy namespace separation, per-request audit/idempotent retry, failed supersede
visibility); canonical deploy/formal verification pending.

## 3. Consolidated operator action package (single list)

Execute through normal approved operator access only. Do not print secrets, payment details,
personal data or raw provider payloads; report sanitized booleans/counts/status lines only. Do not
use direct SQL/options edits. Items are ordered by operational value; all remain pending unless
separately evidenced in the programme record.

1. **Deploy reviewed fixes first (session action, not operator):** the approved remediation PRs
   (#1377–#1386 and #1388–#1391) merged through `dc55c4bd`; after merging this docs package, dispatch canonical
   `deploy-production.yml` from final `main` with the exact full `main` SHA, confirm
   smoke/schema/maintenance/deployment record, then dispatch the authorised read-only
   `diagnose-production-release.yml`. Do not deploy unreviewed branches and never queue a
   second production deployment concurrently.
2. **Finance exceptions — 7 open `snapshot_missing_for_lesson` (run `51915157135`):** open
   **Finance → Finance reconciliation** (`dzn-finance-reconciliation`). Review the 7 open exceptions
   and each named Lesson; use **Retry snapshot capture** (existing idempotent canonical retry; never
   fabricates a snapshot and preserves the immutable snapshot/exception authority). Record which
   capture succeeded and which remain blocked with the controlled blocker sentence; do not use
   "Resolve without repair" to hide a capture debt unless explicitly authorised with reason and
   audit, and do not substitute current pricing. Report sanitized counts: original 7, recovered,
   still pending, reasons. If any remain, include affected Lesson IDs/references only in the
   approved operator channel and schedule Finance review within approved Q-8 triage SLA.
3. **Operational exception records — confirm history vs active:** using the authorised read-only
   diagnostic and existing Finance/Enrolment/Attendance workspaces, confirm the disposition of the
   already-recorded evidence for:
   - 3 failed post-intro activation jobs with `meet_calendar_conference_mismatch` — historical
     reconciliation accepted in record `24`; verify no new failures and do not retry blindly;
   - 1 recoverable failed reschedule calendar job id 28 / lesson 114 / proposal 32 (working IDs
     from prior read-only diagnostics; confirm against current read-only diagnostic before action)
     — use existing controlled reschedule reprojection/retry only if still active and eligible;
     preserve audit;
   - 13 failed reschedule notifications — inspect via existing notification workspace/read-only
     diagnostic; distinguish historical terminal failures from retryable/pending and do not
     mass-resend without recipient/consent eligibility;
   - 1 `ready_for_review` attendance case — review in Attendance workspace for eligibility/outcome;
     do not auto-settle; preserve current provider/pending evidence;
   - 2 pending reschedule proposals — leave under normal workflow unless expired/cancelled.
   No direct database edits or shell scripts.
4. **ORP-CLS-001 attendance actors (after PR #1386 deploy):**
   1. Run read-only `wp dzn-meet status`; record only `Provider evidence actor: ready|unconfigured`,
      `Settlement actor: ready|unconfigured`, `Pending settlements: <n>`.
   2. Confirm provider-evidence actor is `ready`. If it is not ready, do **not** run
      `--settlement-only`; record the unexpected state, then run the full idempotent command
      `wp dzn-meet provision_attendance_actor --user=<administrator_id>` which provisions/repairs
      both actors.
   3. Provision only the missing settlement actor with
      `wp dzn-meet provision_attendance_actor --settlement-only --user=<administrator_id>`
      (fails closed without mutating anything if provider-evidence actor is unconfigured; does not
      touch the provider-evidence actor).
   4. Run read-only `wp dzn-meet status` again; record both actor states, authority separation
      (provider actor remains ingest-only, settlement actor narrow dedicated role) and pending count.
   5. If `Pending settlements: <n>` is `0`, do nothing further. If greater than zero, do **not**
      replay blindly: use existing bounded `wp dzn-meet settle_pending --limit=25 --user=<administrator_id>`
      only after confirming the command's canonical eligibility/duplicate-settlement checks cover
      the pending cases; capture examined/settled/skipped/failed counts and escalate failures.
   6. Report completion so the session/operator can re-run the authorised read-only release
      diagnostic for updated actor/pending evidence.
5. **ORP-DATA-001 production read-only check:** after deployment of reviewed migration/diagnostic
   updates, dispatch the authorised read-only `diagnose-production-release.yml` and record schema
   option/markers/lock/projection/role counts and cron classification only. Do not run migrations,
   direct queries or manual option edits in production. Formal fault-injection/independent
   verification evidence remains required for finding closure.
6. **Host/Pi/service/web PHP/MariaDB/cron/backup sanitized inventory (single report):**
   - services: `delnavazan-playback-gateway`, `delnavazan-recorder-router`/recorder-archiver and
     `tools/pi/meet-recorder` companion unit names + `is-enabled`/`is-active`/listening boolean
     state; loopback-only 127.0.0.1:8091 confirmation; read-only loopback health/status key presence.
   - Pi archive: forced-command/helper path/owner/mode, `authorized_keys` option shape and
     root/marker values (never key material), mount presence/identity, log file mode/rotation,
     disk free space.
   - web/PHP/MariaDB: web PHP/FPM version and execution path, PHP extensions/limits, MariaDB
     version/health/engine, active plugin/mu-plugin names-only list, disk/log retention, DNS/SSL
     renewal automation, worker launch/cron source (`crontab`/systemd/WP-Cron) summary counts only.
   - backup: newest backup point identity/age, manifest/schema/build identity match, retention
     contents, offsite remote configured/verified boolean, last restore rehearsal date (currently
     none); never copy database exports or secrets into reports/tickets/chat.
7. **Isolated production-representative environment and restore rehearsal:** review requirements
   and cost/access request in §4; Administrator must authorise resources/expenditure/credentials
   before provisioning. Then execute operator-controlled rehearsal in the isolated target only.
8. **Policy/legal/operator evidence still open:** owner/legal review and publication decision for
   privacy/cookie drafts (`ORP-GOV-006`), temporary disable/CAPI/Events Manager evidence
   (`ORP-DATA-002`), controlled notification test-recipient verification only if separately
   authorised, and remaining Q-3/Q-4/Q-5/Q-6 policy decisions.

## 4. Isolated production-representative environment and restore rehearsal plan/cost request

**Status:** plan prepared; **no resource, credential, environment or expenditure committed**.
Administrator approval of scope, provider, budget and access is required before any provisioning.

### 4.1 Requirements and isolation controls

- Separate disposable/isolated target environment (separate host or dedicated container/hosting
  project, separate database, separate domain/credentials) distinct from production web/DB and
  production provider accounts; no shared production DB user or secret.
- Prefer synthetic fixtures; if a production-representative copy is required for restore/browser/
  role verification, use the operator's verified encrypted backup transfer with least-privilege
  access, no public exposure, restricted operator access, short retention and destruction after the
  rehearsal. No real notifications, emails, WhatsApp/SMS, payment charges/refunds, calendar/Meet
  invitations, webhooks to production providers or external mutation. Outbound network disabled or
  provider doubles used; WordPress CRON disabled/explicitly controlled; secrets replaced with
  isolated test credentials or absent.
- Restore must target only the isolated environment. Never point `restore-point.sh` or any restore
  tooling at production; never run destructive purge/delete/corrective scripts against production
  from this work.
- Maintain maintenance/access controls in the isolated target, record sanitized evidence, and
  destroy the isolated copy + temporary credentials after verification.

### 4.2 Cost/access request (Administrator decision required)

Requested authorisation: select an isolated hosting approach (e.g., disposable cloud VM/container
project or dedicated staging host) with an explicit monthly/hourly budget ceiling, provision
least-privilege test credentials and a temporary domain/TLS if browser verification is needed, and
authorise transfer of one operator-controlled verified backup point into the isolated environment
only. The session must not purchase resources or request credentials/secrets outside approved tooling. A
minimal disposable compose/VM using repository images is preferable to a paid production clone if
representative enough; proposed ceiling: keep cost to the smallest available on-demand instance for
a short rehearsal window, with exact quote/approval before launch. No production environment change
is required for the rehearsal.

### 4.3 Restore rehearsal procedure (after authorisation)

1. Identify newest verified production backup point (from backup inventory; do not copy raw data
   into chat). Verify archive checksums/manifest/build identity/schema option before transfer.
2. Provision isolated stack with no production provider credentials and outbound notifications/
   payments disabled; record exact image/plugin build SHA.
3. Transfer/decrypt only into isolated host; prepare the isolated backup root
   `DZN_BACKUP_ROOT/points/<point>/` with verified manifest/sidecars/archives and an isolated
   WordPress root (`DZN_BACKUP_WP_ROOT`) with `wp`, `php`, `gzip`, `tar`, `curl` and a SHA-256 utility (`sha256sum` or `shasum`) available. The
   script requires `wp_get_environment_type()` to return `production`; set
   `WP_ENVIRONMENT_TYPE=production` **only inside the disposable isolated target**, never on the
   production host. Safe drill invocation (run `--dry-run` first; never default the smoke URL to
   production):

   ```bash
   # Inside the isolated target only — never on production.
   export WP_ENVIRONMENT_TYPE=production
   export DZN_BACKUP_ROOT=/srv/dzn-isolated/backups
   export DZN_BACKUP_WP_ROOT=/srv/dzn-isolated/wordpress
   export DZN_RESTORE_SMOKE_URL=http://127.0.0.1:8080
   bash deployment/qa/restore-point.sh --dry-run --allow-alt-root --confirm RESTORE
   bash deployment/qa/restore-point.sh --allow-alt-root --confirm RESTORE
   ```

   `--allow-alt-root` is mandatory for the non-canonical isolated root; `DZN_RESTORE_SMOKE_URL`
   must point at the isolated host only (never the default `https://delnavazan.com`); the script
   logs to the isolated `DZN_BACKUP_ROOT/restore.log`. Never point it at production or run restore
   from CI. Keep maintenance mode active during restore.
4. Verify app/schema version, WP load, login/identity, representative admin/teacher/student read
   paths, payment/webhook refusal boundaries with provider doubles, no external email/SMS/WhatsApp/
   Stripe/Calendar/Meet call, and smoke-equivalent checks; measure RPO/RTO and record sanitized
   results.
5. Verify rollback/safe teardown of isolated stack, remove temporary credentials/data, destroy
   isolated environment, and record date/build/RPO/RTO/results in the programme record.

## 5. Cron diagnostic follow-up and ORP-DATA-001 verification plan

- PR #1385 merged `c8108082` (reviewed head `68dc669d`; temporary DeepSeek independent-session review APPROVED exact, not GPT-6.2 approval; CI 27/27) refines read-only release-diagnostic cron classification: valid structurally shaped
  third-party hooks and custom recurrences are distinguished from truly malformed cron data, raw
  untracked hook/recurrence text is never emitted, and malformed data still fails closed
  (`cron_read_status=malformed`, `cron_hooks=[]`, no fabricated schedule). It adds sanitized
  `cron_diagnostics` counts/categories and disposable runtime fixtures proving third-party valid
  data reads `ok` while malformed fixtures remain fail-closed/read-only.
- After reviewed deployment, dispatch read-only diagnostic and record classification only; never
  modify production cron to satisfy validation. If malformed categories remain non-zero, report
  sanitized category counts for operator investigation without dumping cron option contents.
- ORP-DATA-001 formal fault injection/independent verification still requires canonical deploy of
  merged PR #1383 (`6ac29c04`, reviewed head `f97b4c61`, temporary DeepSeek review APPROVED exact;
  CI 27/27), disposable runtime evidence (active runner lease expiry blocked by session advisory
  lock; stolen-token fenced marker/schema), independent verification of the exact deployed revision,
  production read-only diagnostic evidence, and finding closure only after applicable verification;
  all remain OPEN/unwaived pending those steps.

## 6. Current status

- All 56 findings OPEN/unwaived (26 confirmed defects / 30 potential risks; 17 P1 / 33 P2 / 6 P3).
- Decision approvals above are policy/product direction, not finding closure or gate pass.
- Code remediation PRs #1377–#1386 and #1388–#1391 (ENR, Support View, Recording, Meta withdrawal, Meet convergence, Notification lookup, Rollback race, Migrator fencing, Cron diagnostic, Attendance settlement-only CLI, Q-8 Finance workflow, FIN-004/005/007) merged through `dc55c4bd` after exact-head CI green and temporary DeepSeek independent-session reviews APPROVED exact reviewed heads (not GPT-6.2 approval); all findings remain OPEN/unwaived pending canonical deploy and formal verification. [2026-12-26 historical snapshot; subsequently updated] ORP-FIN-006/`ORP-REM-039` was remediated by PR #1401 merged/deployed per record `40` §4 (`ORP-REM-039` MERGED_PENDING_DEPLOY_VERIFICATION; finding reclassified CONFIRMED_DEFECT, OPEN/unwaived pending formal verification).
- Production remains `main-8f9d044a2447` (schema 66) until canonical deploy of final `main` including this docs package; no production mutation/deploy/secret read was performed by this docs package. Freeze ACTIVE; Phase 2 IN PROGRESS; Phase 2 gate not submitted; [2026-12-26 historical snapshot] Q-3/Q-4/Q-5/Q-6 were subsequently mapped Option A on 2026-12-27 in record `40` §2 with residual Q-3 legal/retention specifics and Q-5 thresholds/cadence/test-recipient escalated.

---

**Post-registration update (2026-12-27):** this record preserves the 2026-12-26 A-16 decision and operator-package history above (including its then-current 56 findings / 26 confirmed / 30 potential counts). The 2026-12-27 Administrator Testing and Feedback register [`41`](41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md) added **ORP-FIN-008** (P1 confirmed source-proven; ATF-002/003; remediation `ORP-REM-044` proposed), so current totals are **57 findings OPEN/unwaived = 27 confirmed / 30 potential; 18 P1 / 33 P2 / 6 P3** plus 3 non-finding advisories; draft rules BR-018/BR-045/BR-056 and open decisions Q-9/Q-10/Q-11 are recorded there and in `04` §8. Existing findings remain OPEN/unwaived; freeze ACTIVE; current operator package is `39`, ATF queue is `41`/`40` §10.
