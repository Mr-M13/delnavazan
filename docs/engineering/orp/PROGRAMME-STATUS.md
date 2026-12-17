# DZN-ORP-001 — Programme Status

**Authoritative programme status register.** All other ORP documents report detail; phase/gate,
precondition, freeze and certification state is recorded here.

**Programme:** Delnavazan Comprehensive Platform Audit & Operational Resilience Programme
**Programme ID:** DZN-ORP-001
**Overall status:** **Pending commencement — Phase 0 in progress; A-0..A-5 administrator decisions recorded; freeze ACTIVE; gate NOT yet passed**
**As of:** 2026-12-17
**Original baseline commit:** `a5f36308`; **main at approval time:** `1fa42bf4`
**Programme branch:** `governance/orp-phase0-approval-20261217`
**Execution session:** `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`
**Feature-development freeze:** **ACTIVE** from 2026-12-17 (Academy Administrator decision A-3)
**Phase gates passed:** **0 / 12**
**Certification criteria met:** **0 / 26** (see `14-ACCEPTANCE-CRITERIA.md`)

## 1. Phase tracker

| Phase | Name | Stage | Status | Gate evidence | Notes |
|---|---|---|---|---|---|
| 0 | Programme mobilisation and baseline | A | **IN PROGRESS** | Partial | Administrator decisions A-0..A-5 recorded 2026-12-17 (scope, freeze etc.); freeze ACTIVE; PR #1188 baseline/documents published. Gate NOT passed: P0-1/P0-2 factual evidence, P0-3 acceptance (A-9 not approved), P0-4 host/runtime baseline and P0-7 gate disposition remain outstanding; independent gate verification pending. |
| 1 | Complete architecture and system inventory | A | **Not started** | — | Awaits Phase 0 gate pass. Initial repository inventory in `02-PLATFORM-INVENTORY.md` is a starting snapshot, not started gate work. |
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

| # | Precondition | Administrator decision | Evidence status | Gate disposition |
|---|---|---|---|---|
| P0-1 | Approved pre-freeze corrective tasks complete | **A-1 approved as administrator decision** 2026-12-17 (instruction "Approve all A0 to A5"). | **Unverified / open factual item.** Open PRs #1100/#1129 remain open; prior register items remain seeds; no inspection/report confirms the agreed pre-freeze correction set is complete. | **PENDING.** Requires factual confirmation/evidence. Residual-risk acceptance may document exposure but cannot substitute for evidence unless an explicit recorded gate-policy change authorises deferral and the revised gate is independently verified. Approval wording alone does not mark this checkbox complete. |
| P0-2 | Operational notification delivery confirmed | **A-2 approved as administrator decision** 2026-12-17 (same instruction). | **Partial.** Provider/template/retry contracts merged (`NOTIFICATION-DELIVERY-VERIFICATION-20261216.md`), but no external-channel test artifact or live hand-off/inbox-placement evidence supplied. | **PENDING.** Run/record live external-channel evidence. Residual-risk acceptance may document exposure but cannot satisfy this evidence requirement unless an explicit recorded gate-policy change authorises deferral and the revised gate is independently verified. |
| P0-3 | Simplified deployment workflow ready | **A-9 NOT APPROVED / not included in A0–A5 instruction.** | **Partial.** Deployment-readiness review recorded §3a; workflow/RCA/rollback/backup tooling exist; rollback/restore not exercised under ORP. | **PENDING.** Needs explicit A-9 acceptance, or an explicit recorded gate-policy change amending the requirement with independent verification of the revised gate; not covered by A-5 by implication. |
| P0-4 | Production baseline established | No standalone approval requested; A-5 authorisation recorded. | **Partial.** Repository/GitHub baseline recorded §3; host/DB/WP/provider/runtime/backup fields remain `UNVERIFIED_HOST`/`UNVERIFIED_PROVIDER`. | **PENDING.** Requires recorded read-only host/runtime evidence, or an explicit recorded gate-policy change (independently verified) amending the requirement; risk acceptance alone cannot waive. |
| P0-5 | Feature-development freeze active | **A-3 approved** 2026-12-17; freeze ACTIVE. | **Complete.** Freeze notice/exception log in §6. | **MET.** Freeze active; merge exceptions require explicit scoped log entry. |
| P0-6 | `AGENTS.md` read/complied | — | **Complete.** AGENTS.md v3.2 read; session record. | **MET.** |
| P0-7 | Isolated anonymised audit environment | **A-4 approved approach** 2026-12-17: read-only production by default + CI disposable MariaDB/WordPress stacks; no production data copy. | **Approach approved; environment not established as a persistent anonymised replica.** | **PENDING gate-policy decision.** Either establish the environment or record an explicit administrator gate-policy change accepting disposable-stack-only constraints and independently verify the revised gate submission; approval of approach alone or risk acceptance does not change the existing gate requirement. |

**Gate summary:** administrator approvals A-0..A-5 are recorded separately from technical verification.
As of 2026-12-17 the Phase 0 gate remains **IN PROGRESS**, not passed; independent reviewer
verification of a completed gate submission has not occurred.

## 3. Verified production baseline (repository/GitHub evidence only)

| Field | Recorded value | Source / date | Verification |
|---|---|---|---|
| Original origin/main baseline | `a5f36308` | `git rev-parse origin/main`, 2026-12-17 | Verified locally |
| Main at Phase 0 approval | `1fa42bf46446dfa1691b9c15b2c28cdba4754a12` | merge of PR #1188, 2026-12-17T04:11:37Z | Verified locally via `git log origin/main` |
| Last successful production deployment | SHA `d06aa46dff2ab76958039f8dee01eec2d6e5035c`, run `49939062082`, success 2026-12-17T00:15:08Z | `gh run view`, deploy-production.yml | Verified via GitHub API |
| Original baseline vs deployed SHA (`d06aa46d..a5f36308`) | Docs/governance only: #1187 (`AGENTS.md`, `opencode.jsonc`, `.opencode/commands/dual-review.md`, `docs/engineering/DUAL-MODEL-REVIEW-VERIFICATION-20261217.md`) | `git diff --stat d06aa46d..a5f36308` | Verified at original baseline; production was not redeployed for docs-only merge |
| Main at approval vs deployed SHA (`d06aa46d..1fa42bf4`) | Docs/governance only: #1187 plus PR #1188 `docs/engineering/orp/**` programme documentation | `git diff --stat d06aa46d..1fa42bf4`; `gh run list --workflow deploy-production.yml` | Verified recorded evidence: last recorded successful production deployment is `d06aa46d` (run 49939062082); no deploy was dispatched for docs-only merges #1187/#1188. Live host deployed version still requires read-only confirmation; the diff alone does not prove current serving state. |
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

**Conclusion:** review finds no blocking technical deficiency in the documented deployment workflow
for Stage A, subject to documented residual risks: the canonical workflow can only deploy exact
current `origin/main` (older-build restore pairing requires operator escalation per DR plan),
rollback/restore have not yet been exercised under ORP, and host/provider state remains unverified.
Those risks stay in `07-RISK-REGISTER.md` and Phase 9 evidence. **Administrator acceptance (A-9)
is not recorded by the "Approve all A0 to A5" instruction and remains open.**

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
fixes, production incident containment through the existing authorised process, and approved audit
remediation recorded in `10-REMEDIATION-REGISTER.md` after Stage A findings approval. Already-open
PRs #1100/#1129 may receive non-mutating review or be closed without an exception, but **merging
either during the freeze requires its own explicit, scoped exception recorded in this log before
merge, in addition to normal review/CI**; readiness or "when ready" is not a freeze exception.
Every exception must be recorded in this log before or with the change.

| Date | Exception / change | Type | Approver | Linked finding/incident | Status |
|---|---|---|---|---|---|
| 2026-12-17 | Formal feature-development freeze activated (A-3) | Governance | Academy Administrator | DZN-ORP-001 Phase 0 | ACTIVE |

## 7. Decisions and escalations requiring administrator action

| # | Decision / evidence needed | Raised | Status |
|---|---|---|---|
| A-0 | Approve Stage A scope and preparatory Phase 0 mobilisation/evidence gathering. | 2026-12-17 | **APPROVED 2026-12-17** — Academy Administrator instruction "Approve all A0 to A5" (scope decision recorded) |
| A-1 | Confirm approved pre-freeze corrective tasks are complete (P0-1), including disposition of open PRs #1100/#1129 and prior register open items. | 2026-12-17 | **ADMINISTRATOR APPROVAL RECORDED 2026-12-17** as a decision; factual completion/evidence status NOT independently established (no specific confirmation or artifact beyond the approval instruction). P0-1 remains PENDING. |
| A-2 | Confirm live notification delivery via external-channel test (P0-2) with hand-off and inbox placement evidence. | 2026-12-17 | **ADMINISTRATOR APPROVAL RECORDED 2026-12-17** as a decision; no external-channel test or live hand-off/inbox-placement artifact supplied. P0-2 remains PENDING (live evidence needed; risk acceptance documents exposure only and cannot substitute unless an explicit recorded gate-policy change defers the requirement and the revised gate is independently verified). |
| A-3 | Activate the formal feature-development freeze (P0-5) with exceptions and effective date. | 2026-12-17 | **APPROVED 2026-12-17** — freeze ACTIVE per §6 |
| A-4 | Approve isolated audit environment/data anonymisation and access approach (P0-7), or approve disposable-stack-only constraints for Phase 4 where production-like state is needed. | 2026-12-17 | **APPROVED 2026-12-17** — read-only production + CI disposable-stack approach approved; does not by itself establish an anonymised environment or amend the existing gate requirement. |
| A-5 | Final Phase 0 gate decision: authorise Stage A commencement after reviewing P0-1..P0-7 evidence and gate review. | 2026-12-17 | **ADMINISTRATOR AUTHORISATION RECORDED 2026-12-17** — approval recorded, but Phase 0 gate remains **PENDING** until missing gate evidence/decisions are satisfied and gate submission independently verified. This record does not turn approval into a passed gate. |
| A-9 | Complete ORP deployment-readiness review and accept the simplified deployment workflow (P0-3). | 2026-12-17 | **NOT APPROVED / NOT INCLUDED** in "Approve all A0 to A5". Review recorded §3a; explicit acceptance or gate-policy change still needed. |
| A-6 | Baseline candidate business rules with policy ambiguities (Phase 2). | 2026-12-17 | Deferred to Phase 2 |
| A-7 | Approve consolidated Stage A findings before general Stage B remediation. | 2026-12-17 | Deferred to Phase 5 |
| A-8 | Approve final certification and residual risks. | 2026-12-17 | Deferred to Phase 10 |

**Approval evidence:** Academy Administrator (Hamed) instruction **"Approve all A0 to A5"** on
2026-12-17, recorded by OpenCode session `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`. This records
administrator decisions only. It does not establish that the A-1/A-2 factual tests occurred, does
not establish A-9 acceptance, does not change Phase 0 gate criteria by implication, and does not
substitute for independent gate verification. Those items remain open/pending exactly as recorded
in §2.

## 8. Next actions

1. Close Phase 0 gate evidence/decisions: obtain/record A-1 factual confirmation/evidence, A-2
   live external-channel artifact/evidence, A-9 deployment acceptance, and P0-4 read-only
   host/runtime/provider/backup evidence (no secrets, no personal data). Keep factual evidence,
   residual-risk acceptance and changes to gate requirements separate: risk acceptance documents
   exposure but does **not** satisfy a precondition unless an explicit recorded gate-policy change
   amends the requirement and the revised gate is independently verified. If the disposable-stack-
   only approach is intended to satisfy P0-7, record that explicit gate-policy decision; otherwise
   establish the approved isolated environment.
2. Submit completed Phase 0 gate evidence for independent reviewer verification; only after that
   verification and recorded gate disposition may Phase 1 start.
3. Then proceed with Phase 1 exhaustive entry-point/dependency inventory and host legacy evidence;
   prepare Phase 1 gate submission for independent verification.
4. Continue Stage A autonomously once the relevant gate passes; escalate policy ambiguities,
   material risks, destructive operations or required approvals per programme charter.

## 9. Change log

| Date | Change | Actor |
|---|---|---|
| 2026-12-17 | Programme established; baseline recorded; Phase 0 documents and registers drafted. | OpenCode (session `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`) |
| 2026-12-17 | Administrator decisions A-0..A-5 recorded; feature freeze ACTIVE; Phase 0 gate remains PENDING pending evidence/decisions and independent verification. | OpenCode recording Academy Administrator approval |
