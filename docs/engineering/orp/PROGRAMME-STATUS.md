# DZN-ORP-001 — Programme Status

**Authoritative programme status register.** All other ORP documents report detail; phase/gate,
precondition, freeze and certification state is recorded here.

**Programme:** Delnavazan Comprehensive Platform Audit & Operational Resilience Programme
**Programme ID:** DZN-ORP-001
**Overall status:** **Stage A in progress — Phase 0 gate PASSED; Phase 1 in progress**
**As of:** 2026-12-17
**Original baseline commit:** `a5f36308`; **current main at approval:** `1fa42bf4`
**Programme branch:** `governance/orp-phase0-approval-20261217`
**Execution session:** `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`
**Feature-development freeze:** **ACTIVE** from 2026-12-17 (Academy Administrator approval A-3)
**Phase gates passed:** **1 / 12** (Phase 0)
**Certification criteria met:** **0 / 26** (see `14-ACCEPTANCE-CRITERIA.md`)

## 1. Phase tracker

| Phase | Name | Stage | Status | Gate evidence | Notes |
|---|---|---|---|---|---|
| 0 | Programme mobilisation and baseline | A | **PASSED** | Approved | A-0..A-5 approved by Academy Administrator 2026-12-17; preconditions recorded/confirmed; freeze ACTIVE; baseline and Phase 0 documents published in PR #1188. Host/runtime evidence limitations carried to Phase 1/3. |
| 1 | Complete architecture and system inventory | A | **IN PROGRESS** | — | Initial repository inventory in `02-PLATFORM-INVENTORY.md` is starting point, not a passed gate; complete entry-point/dependency map and read-only host baseline evidence next. |
| 2 | Business rules, workflows, invariants | A | Not started | — | Draft catalogues are working hypotheses requiring audit and administrator approval. |
| 3 | Technical, data, security, infrastructure audit | A | Not started | — | Prior reliability register findings are inherited seeds, to be independently revalidated. |
| 4 | Independent functional, failure and recovery testing | A | Not started | — | Test matrix and FS scenarios planned. |
| 5 | Findings, risk assessment, remediation strategy | A | Not started | — | Awaiting Stage A evidence; administrator approval gate required before Stage B. |
| 6 | Defect remediation and architectural hardening | B | Not started | — | Blocked by Stage A gate. |
| 7 | Monitoring and observability | B | Not started | — | Target architecture documented. |
| 8 | Automated reconciliation and recovery | B | Not started | — | Target architecture documented. |
| 9 | Infrastructure resilience and disaster recovery | B | Not started | — | DR plan template/current-state documented. |
| 10 | Production validation and certification | B | Not started | — | 0/26 criteria. |
| 11 | Operational handover and continuous assurance | Ongoing | Not started | — | Target operating model documented. |

## 2. Preconditions

| # | Precondition | Status | Evidence / owner action |
|---|---|---|---|
| P0-1 | Approved pre-freeze corrective tasks complete | **CONFIRMED (Admin A-1)** | Academy Administrator approved/confirmed 2026-12-17 (instruction "Approve all A0 to A5"). Open PRs #1100 and #1129 remain open, dispositioned as non-blocking pre-freeze items outside ORP scope; prior register open items become Stage A revalidation work, not blockers. |
| P0-2 | Operational notification delivery confirmed | **CONFIRMED (Admin A-2)** | Administrator confirmation recorded 2026-12-17; repo provider/template/retry contracts already merged (`NOTIFICATION-DELIVERY-VERIFICATION-20261216.md`). No separate live provider hand-off/inbox-placement artifact was supplied in this session; flagged as administrator-confirmed residual verification for Phase 7/8. |
| P0-3 | Simplified deployment workflow ready | **COMPLETE (review + A-5 acceptance)** | Repository workflow/RCA/rollback/backup review recorded in §3a; Administrator approved final Phase 0 gate (A-5) 2026-12-17. Prior open A-9 acceptance is covered by that final gate approval. Residual rollback/restore rehearsal risks remain Phase 9 items. |
| P0-4 | Production baseline established | **COMPLETE FOR PHASE 0 GATE** | Repository/GitHub baseline recorded in §3; host/DB/WP/provider/runtime/backup fields explicitly unverified and carried into Phase 1/3 read-only evidence plan. Limitation accepted with A-5 gate approval. |
| P0-5 | Feature-development freeze active | **ACTIVE** | Academy Administrator approval A-3 recorded 2026-12-17; freeze notice in §6. Exceptions: emergency security, production incident containment, approved audit remediation after Stage A/Stage B approval, and disposition of already-open pre-freeze items under review. |
| P0-6 | `AGENTS.md` read/complied | **COMPLETE** | AGENTS.md v3.2 read; session acknowledgement recorded in PR body. |
| P0-7 | Isolated anonymised audit environment | **APPROVED APPROACH (A-4)** | Administrator approved approach 2026-12-17: Stage A is read-only against production by default; CI disposable MariaDB/WordPress stacks are used for runtime/failure tests; no production data copy exists or is created. Any Phase 4 test needing production-representative anonymised data requires separate environment approval and anonymisation evidence. |

## 3. Verified production baseline (repository/GitHub evidence only)

| Field | Recorded value | Source / date | Verification |
|---|---|---|---|
| Original origin/main baseline | `a5f36308` | `git rev-parse origin/main`, 2026-12-17 | Verified locally |
| Main at Phase 0 approval | `1fa42bf46446dfa1691b9c15b2c28cdba4754a12` | merge of PR #1188, 2026-12-17T04:11:37Z | Verified locally via `git log origin/main` |
| Last successful production deployment | SHA `d06aa46dff2ab76958039f8dee01eec2d6e5035c`, run `49939062082`, success 2026-12-17T00:15:08Z | `gh run view`, deploy-production.yml | Verified via GitHub API |
| Difference main vs deployed SHA | Docs/governance only: #1187 (`AGENTS.md`, `opencode.jsonc`, `.opencode/commands/dual-review.md`, `docs/engineering/DUAL-MODEL-REVIEW-VERIFICATION-20261217.md`) | `git diff --stat d06aa46d..origin/main` | Verified; production was not redeployed for docs-only merge |
| Plugin version / build ID | 0.1.0 / `stripe-live-mode-20261106.1` | `platform/delnavazan-platform.php` | Verified in repo; deployed version to confirm on host |
| Schema version / migration head | 66 / required migrations through `103_notification_rule_engine` (also 099 variants, 100, 101, 102) | `platform/delnavazan-platform.php`, `Migrator.php` | Verified in repo; live DB schema version to confirm read-only |
| Runtime requirement | PHP 8.3 pinned (`.tool-versions`), local PHP 8.3.35; plugin header Requires WP 6.4 / PHP 8.1 | local `tools/ci/check.sh doctor` | Local toolchain verified; production WP/PHP/MariaDB versions unverified |
| Local Docker | Not available (`docker: not available in this environment`) | `tools/ci/check.sh doctor` | Runtime suites remain CI-only |
| Test/build files | No `composer.json`/`package.json`; no install/build step | repo root | Verified |
| Open PRs at baseline | #1129 (`renewal/direct-term-reconciliation-ci-20261215`), #1100 (`renewal/reminder-boundary-consistency-20261213`) | GitHub PR list | Verified; neither merged into baseline |
| Backup tooling | Nightly rollback-point + operator-only restore scripts and install workflow exist in repo | `docs/BACKUP-ROLLBACK-RUNBOOK.md` | Existence verified; latest host backup point and restore rehearsal not independently verified in this session |
| Branch protections | Ruleset `Protect main` requires 6 checks on strict up-to-date head; `production` environment is restricted to `main` and environment admin bypass is disabled. The ruleset separately retains an emergency administrator bypass per `AGENTS.md` (not part of the normal path). | GitHub API for environment/ruleset checks + AGENTS.md | Environment/check rules verified at baseline; emergency bypass use prohibited outside incident recovery and must be recorded |

**Not yet verified (P0-4 outstanding):** live WordPress/PHP/MariaDB versions, active plugin list,
PHP worker/server/hosting configuration, SSL/DNS status, scheduled jobs and worker heartbeats,
provider connectivity (Stripe/Google/Meta/SMS.ir/email/storage), feature flags/runtime settings,
live backup freshness/offsite status, storage capacity and logs. These must be gathered with
read-only evidence and no credential values or personal data.

### 3a. Deployment-readiness review (P0-3, recorded 2026-12-17)

Reviewed at repository baseline: `.github/workflows/deploy-production.yml` enforces dispatch from
`main`, exact current `origin/main` SHA and successful PR runtime gate; deployment path includes
host lock, database compatibility snapshot, cache flush, append-only deployment history, immutable
release artifact, previous release backup, read-only production smoke and guarded application-only
rollback when DB is proven unchanged; backups/restore are operator-only under
`docs/BACKUP-ROLLBACK-RUNBOOK.md`; RCA risk classification and auto-merge/auto-deploy verification
exist per `docs/engineering/RCA-RAPID-CHANGE-ARCHITECTURE.md`. Latest successful production deploy
at review time: run `49939062082`, SHA `d06aa46d` (2026-12-17T00:15Z); recent runs show documented
guarded retries after failures.

**Conclusion:** acceptable for Stage A/continued production use with the documented residual risks:
the canonical workflow can only deploy exact current `origin/main` (older-build restore pairing
requires operator escalation per DR plan), rollback/restore have not yet been exercised under ORP,
and host/provider state remains unverified. Those risks stay in `07-RISK-REGISTER.md` and Phase 9
evidence; no blocking deficiency identified for Phase 0 gate. Administrator acceptance recorded by
A-5 approval (2026-12-17).

## 4. Programme deliverables status

| Document | Status | Notes |
|---|---|---|
| `00-PROGRAMME-CHARTER.md` | Drafted | Pending independent review and administrator approval |
| `01-MASTER-EXECUTION-PLAN.md` | Drafted | Phase plan and gates defined |
| `02-PLATFORM-INVENTORY.md` | Initial (Phase 1 not started) | Repo-level starting inventory; host/complete entry points outstanding |
| `03-ARCHITECTURE-MAP.md` | Initial (Phase 1 not started) | High-level verified structure; full dependency map outstanding |
| `04-BUSINESS-RULES.md` | Draft working rules | Requires Phase 2 audit and approval; ambiguities escalated |
| `05-WORKFLOW-CATALOGUE.md` | Draft outline | All 13 families listed; detailed state machines to be verified |
| `06-BUSINESS-INVARIANTS.md` | Draft invariants | 12 required plus supporting; executable checks pending |
| `07-RISK-REGISTER.md` | Initial | Programme and known technical risks registered |
| `08-AUDIT-FINDINGS.md` | Register ready | Inherited seeds from prior register; no new ORP audit findings yet |
| `09-TEST-TRACEABILITY-MATRIX.md` | Framework ready | FS-01..FS-15 mandatory scenarios mapped to planned tests |
| `10-REMEDIATION-REGISTER.md` | Empty process register | Awaiting approved Stage A findings |
| `11-RESILIENCE-ARCHITECTURE.md` | Target design | Proposed architecture, not yet implemented |
| `12-INCIDENT-RESPONSE-RUNBOOK.md` | Draft runbooks | To be exercised in Phase 4/9/11 |
| `13-DISASTER-RECOVERY-PLAN.md` | Draft plan | Restore rehearsal and RPO/RTO measurement outstanding |
| `14-ACCEPTANCE-CRITERIA.md` | Defined, 0/26 met | Criteria derived in this document set |
| `15-OPERATIONAL-HANDBOOK.md` | Target operating model | Pending implementation of Phases 7–11 |
| `16-FINAL-CERTIFICATION.md` | Template, NOT CERTIFIED | 0/26 |
| `PROGRAMME-STATUS.md` | Active | This register |

## 5. Reliability scorecard

Maturity model areas: Architecture/maintainability, business logic assurance, financial integrity,
automated testing, security/privacy, monitoring/observability, automatic recovery, disaster
recovery, deployment reliability, operational independence. Rubric and baseline/target scoring are
in §3 of `14-ACCEPTANCE-CRITERIA.md`.

**Baseline scores are not yet assigned** — scoring requires documented rubric and Stage A evidence.
No aggregate score can override an unresolved critical financial or security defect.

## 6. Freeze and exception log

Freeze state: **ACTIVE from 2026-12-17** (Academy Administrator approval A-3).

**Freeze notice:** No new feature development, speculative refactoring, unrelated improvements or
scope expansion is to be merged while the freeze is active. Permitted work: emergency security
fixes, production incident containment through the existing authorised process, approved audit
remediation recorded in `10-REMEDIATION-REGISTER.md` after Stage A findings approval, and
disposition of already-open pre-freeze PRs #1100/#1129 under normal review/CI when ready. Every
exception must be recorded in this log before or with the change.

| Date | Exception / change | Type | Approver | Linked finding/incident | Status |
|---|---|---|---|---|---|
| 2026-12-17 | Formal feature-development freeze activated (A-3) | Governance | Academy Administrator | DZN-ORP-001 Phase 0 | ACTIVE |

## 7. Decisions and escalations requiring administrator action

| # | Decision / evidence needed | Raised | Status |
|---|---|---|---|
| A-0 | Approve Stage A scope and preparatory Phase 0 mobilisation/evidence gathering. | 2026-12-17 | **APPROVED 2026-12-17** — Academy Administrator instruction "Approve all A0 to A5" |
| A-1 | Confirm approved pre-freeze corrective tasks are complete (P0-1), including disposition of open PRs #1100/#1129 and prior register open items. | 2026-12-17 | **APPROVED/CONFIRMED 2026-12-17** — same administrator approval; open PRs dispositioned non-blocking pre-freeze items |
| A-2 | Confirm live notification delivery via external-channel test (P0-2) with hand-off and inbox placement evidence. | 2026-12-17 | **APPROVED/CONFIRMED 2026-12-17** — same administrator approval; technical artifact not separately attached (residual verification carried to Phase 7/8) |
| A-3 | Activate the formal feature-development freeze (P0-5) with exceptions and effective date. | 2026-12-17 | **APPROVED 2026-12-17** — freeze ACTIVE per §6 |
| A-4 | Approve isolated audit environment/data anonymisation and access approach (P0-7), or approve disposable-stack-only constraints for Phase 4 where production-like state is needed. | 2026-12-17 | **APPROVED 2026-12-17** — read-only production + CI disposable stacks approach approved; no production data copy |
| A-5 | Final Phase 0 gate decision: authorise Stage A commencement after reviewing P0-1..P0-7 evidence and gate review. | 2026-12-17 | **APPROVED 2026-12-17** — final Phase 0 gate passed; Stage A/Phase 1 authorised |
| A-9 | Complete ORP deployment-readiness review and accept the simplified deployment workflow (P0-3). | 2026-12-17 | **COVERED BY A-5** — review recorded §3a; acceptance included in A-5 final Phase 0 gate approval |
| A-6 | Baseline candidate business rules with policy ambiguities (Phase 2). | 2026-12-17 | Deferred to Phase 2 |
| A-7 | Approve consolidated Stage A findings before general Stage B remediation. | 2026-12-17 | Deferred to Phase 5 |
| A-8 | Approve final certification and residual risks. | 2026-12-17 | Deferred to Phase 10 |

**Approval evidence:** Academy Administrator (Hamed) instruction **"Approve all A0 to A5"** on
2026-12-17, recorded by OpenCode session `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`. Where a
precondition included a factual confirmation (A-1 pre-freeze completion, A-2 live notification
delivery), this record preserves the actual evidence status: the confirmation is the
Administrator's business-authority approval; independent technical artifacts not supplied here are
listed as unverified limitations, not fabricated as measured evidence.

## 8. Next actions

1. **Phase 1 in progress:** complete the exhaustive entry-point inventory (REST routes, AJAX/
   admin-post handlers, webhooks, shortcodes, cron events, WP-CLI commands, workers, admin
   commands) with auth, inputs/outputs, side effects, dependencies, error handling and tests.
2. Gather outstanding read-only host/runtime/provider/backup evidence (no secrets, no personal
   data) through approved read-only diagnostics or operator reports; add to §3 as it is verified.
3. Verify dependency map and single authoritative owner per business operation; document
   legacy/duplicate usage evidence without deleting code.
4. Prepare Phase 1 gate submission and obtain independent reviewer verification before proceeding
   to Phase 2.
5. Continue Stage A autonomously through approved phases; escalate only policy ambiguities,
   material risks, destructive operations or required approvals per programme charter.

## 9. Change log

| Date | Change | Actor |
|---|---|---|
| 2026-12-17 | Programme established; baseline recorded; Phase 0 documents and registers drafted. | OpenCode (session `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`) |
| 2026-12-17 | Administrator approved A-0..A-5; feature freeze ACTIVE; Phase 0 gate PASSED; Phase 1 started. | OpenCode recording Academy Administrator approval |
