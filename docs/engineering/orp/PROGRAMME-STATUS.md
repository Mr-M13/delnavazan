# DZN-ORP-001 — Programme Status

**Authoritative programme status register.** All other ORP documents report detail; phase/gate,
precondition, freeze and certification state is recorded here.

**Programme:** Delnavazan Comprehensive Platform Audit & Operational Resilience Programme
**Programme ID:** DZN-ORP-001
**Overall status:** **Pending commencement — Phase 0 mobilisation in progress**
**As of:** 2026-12-17
**Baseline commit (`origin/main`):** `a5f36308`
**Programme branch:** `governance/orp-programme-20261217`
**Execution session:** `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`
**Feature-development freeze:** **NOT ACTIVE** (pending administrator activation)
**Phase gates passed:** **0 / 12**
**Certification criteria met:** **0 / 26** (see `14-ACCEPTANCE-CRITERIA.md`)

## 1. Phase tracker

| Phase | Name | Stage | Status | Gate evidence | Notes |
|---|---|---|---|---|---|
| 0 | Programme mobilisation and baseline | A | **IN PROGRESS** | Partial | Charter, plan, baseline docs and registers drafted. P0-1..P0-5/P0-7 open. |
| 1 | Complete architecture and system inventory | A | Not started | — | Initial repository inventory in `02-PLATFORM-INVENTORY.md` is a starting point, not a passed gate. |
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
| P0-1 | Approved pre-freeze corrective tasks complete | **OPEN** | Pending PRs #1100, #1129 at baseline; prior reliability register has open/partial items. Administrator must confirm the agreed pre-freeze set. |
| P0-2 | Operational notification delivery confirmed | **PARTIAL** | Code/contracts merged (`NOTIFICATION-DELIVERY-VERIFICATION-20261216.md`). Operator must run the Notifications external-channel test and confirm provider hand-off and inbox/Spam placement. |
| P0-3 | Simplified deployment workflow ready | **PARTIAL** | Workflow and RCA tooling merged; recent `deploy-production.yml` runs succeeded (latest successful run 49939062082). ORP deployment review and admin acceptance pending. |
| P0-4 | Production baseline established | **PARTIAL** | Repository/GitHub baseline recorded in §3. Host, DB, WP, provider, runtime config and backup freshness unverified. |
| P0-5 | Feature-development freeze active | **NOT ACTIVE** | Requires administrator activation and freeze notice. |
| P0-6 | `AGENTS.md` read/complied | **COMPLETE** | AGENTS.md v3.2 read; session acknowledgement recorded in PR body. |
| P0-7 | Isolated anonymised audit environment | **OPEN** | No anonymised staging environment confirmed. CI disposable stacks exist for runtime suites only. |

## 3. Verified production baseline (repository/GitHub evidence only)

| Field | Recorded value | Source / date | Verification |
|---|---|---|---|
| Origin/main baseline | `a5f36308` | `git rev-parse origin/main`, 2026-12-17 | Verified locally |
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

Freeze state: **NOT ACTIVE**.

| Date | Exception / change | Type | Approver | Linked finding/incident | Status |
|---|---|---|---|---|---|
| — | — | — | — | — | — |

## 7. Decisions and escalations requiring administrator action

| # | Decision / evidence needed | Raised | Status |
|---|---|---|---|
| A-0 | Approve Stage A scope and preparatory Phase 0 mobilisation/evidence gathering. This initial scope approval precedes the final Phase 0 gate decision (A-5). | 2026-12-17 | Open |
| A-1 | Confirm approved pre-freeze corrective tasks are complete (P0-1), including disposition of open PRs #1100 and #1129 and prior register open items. | 2026-12-17 | Open |
| A-2 | Confirm live notification delivery via external-channel test (P0-2) with hand-off and inbox placement evidence. | 2026-12-17 | Open |
| A-3 | Activate the formal feature-development freeze (P0-5) with exceptions and effective date. | 2026-12-17 | Open |
| A-4 | Approve isolated audit environment/data anonymisation and access approach (P0-7), or approve disposable-stack-only constraints for Phase 4 where production-like state is needed. | 2026-12-17 | Open |
| A-5 | Final Phase 0 gate decision: authorise Stage A commencement after reviewing P0-1..P0-7 evidence and independent gate verification (initial scope approval was A-0 earlier; evidence gathering and gate verification precede this decision). | 2026-12-17 | Open |
| A-9 | Complete ORP deployment-readiness review and accept the simplified deployment workflow (P0-3) before Phase 0 gate approval. | 2026-12-17 | Open |
| A-6 | Baseline candidate business rules with policy ambiguities (Phase 2). | 2026-12-17 | Deferred to Phase 2 |
| A-7 | Approve consolidated Stage A findings before general Stage B remediation. | 2026-12-17 | Deferred to Phase 5 |
| A-8 | Approve final certification and residual risks. | 2026-12-17 | Deferred to Phase 10 |

## 8. Next actions

1. Administrator approves Stage A scope/preparatory mobilisation (A-0) and completes A-1..A-4
   (pre-freeze corrections confirmation, live notification evidence, freeze activation, isolated
   audit environment/access approach).
2. Complete the P0-3 ORP deployment-readiness review of the simplified deployment workflow and
   obtain administrator acceptance (A-9).
3. Gather outstanding P0-4 read-only host/runtime/provider/backup evidence (no secrets, no personal
   data) through approved read-only diagnostics or operator reports; establish/approve the isolated
   audit environment (P0-7).
4. Verify the Phase 0 gate against the completed P0-1..P0-7 evidence (including independent reviewer
   verification of gate evidence); only then request A-5 Phase 0 gate/Stage A commencement
   approval.
5. After Phase 0 gate passes, begin Phase 1 entry-point and dependency inventory and later request
   independent reviewer verification of the Phase 1 gate.

## 9. Change log

| Date | Change | Actor |
|---|---|---|
| 2026-12-17 | Programme established; baseline recorded; Phase 0 documents and registers drafted. | OpenCode (session `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`) |
