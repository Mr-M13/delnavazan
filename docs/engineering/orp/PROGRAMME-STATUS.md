# DZN-ORP-001 — Programme Status

**Authoritative programme status register.** All other ORP documents report detail; phase/gate,
precondition, freeze and certification state is recorded here.

**Programme:** Delnavazan Comprehensive Platform Audit & Operational Resilience Programme
**Programme ID:** DZN-ORP-001
**Overall status:** **Phase 0 gate evidence complete — awaiting independent verification; P0-2 operator result + P0-4 gate-policy amendment A-11 recorded; freeze ACTIVE**
**As of:** 2026-12-17
**Original baseline commit:** `a5f36308`; **main at diagnostics:** `b5bd4484`
**Programme branch:** `governance/orp-phase0-gate-20261217`
**Execution session:** `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`
**Feature-development freeze:** **ACTIVE** from 2026-12-17 (Academy Administrator decision A-3)
**Phase gates passed:** **0 / 12** (Phase 0 gate verification pending)
**Certification criteria met:** **0 / 26** (see `14-ACCEPTANCE-CRITERIA.md`)

## 1. Phase tracker

| Phase | Name | Stage | Status | Gate evidence | Notes |
|---|---|---|---|---|---|
| 0 | Programme mobilisation and baseline | A | **IN PROGRESS — evidence complete, verification pending** | Submitted | Decisions/confirmations A-0..A-5, A-9, gate-policy changes A-10 (P0-7) and A-11 (P0-4 deferral of remaining fields), P0-2 dated operator result, read-only diagnostics and new findings ORP-OPS-001/INFRA-001/ENR-001 recorded; freeze ACTIVE. P0-1..P0-7 now recorded MET under recorded evidence/approved amendments; **independent reviewer verification of revised gate submission pending** (first submission not verified at `2e47989c`). |
| 1 | Complete architecture and system inventory | A | **Queued — starts immediately after Phase 0 gate verification** | — | Initial repository snapshot and candidate entry-point scan in `02-PLATFORM-INVENTORY.md`; exhaustive Phase 1 work begins after verified gate pass. |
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
| P0-1 | Approved pre-freeze corrective tasks complete | **A-1 CONFIRMED 2026-12-17** — Administrator approved numbered proposal item 1 ("Approve 1-3 and 5"). | **Confirmed by Academy Administrator:** pre-freeze corrective set complete. Numbered proposal defined open PRs #1100/#1129 as remaining open under review/closure; merging during freeze requires explicit scoped logged exception (none granted). | **MET** on Administrator confirmation of proposal item 1; open PRs tracked under freeze. |
| P0-2 | Operational notification delivery confirmed | **A-2 confirmed 2026-12-17:** live attestation ("A2 is live"), dated operator result ("17 December email WhatsApp and sms.ir checked and passed; Default academy email and number as recipient") and explicit observation clarification **"All three received"**. | **Dated sanitized operator observation recorded:** on 2026-12-17, email was observed in the **Inbox (not Spam)**, WhatsApp message was **received**, and SMS.ir message was **received**, all to default academy email/number recipients (contact values not recorded; no PII). This is a one-time operator-reported observation, not continuous verification; ongoing inbox-placement/delivery monitoring remains Phase 7/8. | **MET** on dated operator observation covering all three external channels. |
| P0-3 | Simplified deployment workflow ready | **A-9 APPROVED 2026-12-17** — Administrator approved numbered proposal item 3 ("Approve 1-3 and 5"). | **Complete.** Proposal item 3 asked for explicit acceptance of deployment workflow after readiness review, noting residual risks (rollback/restore not exercised under ORP; older-build restore needs operator escalation). Review recorded §3a. | **MET.** |
| P0-4 | Production baseline established | Dispatch authorised 2026-12-17 from exact main `b5bd4484`; diagnostics collected. **A-11 gate-policy amendment explicitly approved and scope extended by Administrator 2026-12-17** — Administrator initially replied "Accepting diagnostics baseline"; answered **"Yes — approve deferral"** to the named-fields question; and answered **"Yes — defer all six"** to the explicit follow-up list: (a) full active plugin/external dependency list, (b) remaining integration connectivity/approval state beyond tested email/WhatsApp/SMS.ir paths, (c) static-serving `.htaccess`/vhost/public-asset checks blocked by ORP-OPS-001, (d) full feature-flag/runtime-settings audit, (e) host cron/Pi/gateway service inventory, (f) full DNS records/SSL renewal automation. | **Baseline accepted and all listed remaining fields explicitly approved for deferral under A-11:** release diagnostic success (run 49982477241), Google OAuth success (run 49982486461), public HTTP/SSL/DNS checks; static-serving run 49982481802 failure ORP-OPS-001. All remaining fields explicitly listed §3b (named host fields + six categories) deferred to Phase 1/3/9 read-only collection via approved diagnostics and sanitized operator reports. Administrator mentioned SSH/Mac/GitHub availability; **this is not session permission to open an interactive production shell or read secrets** — sessions use approved read-only diagnostics/workflows and operator-provided sanitized evidence only (AGENTS.md §1/§3). | **MET under explicitly approved gate-policy amendment A-11 (named fields + six categories)**, subject to independent verification of revised gate. |
| P0-5 | Feature-development freeze active | **A-3 approved** 2026-12-17; freeze ACTIVE. | **Complete.** Freeze notice/exception log in §6. | **MET.** |
| P0-6 | `AGENTS.md` read/complied | — | **Complete.** AGENTS.md v3.2 read; session record. | **MET.** |
| P0-7 | Isolated anonymised audit environment | **A-4 approved approach; A-10 gate-policy change APPROVED 2026-12-17** — Administrator approved numbered proposal item 5, whose text was: "either establish the isolated anonymised environment, or explicitly approve a gate-policy change accepting read-only production + CI disposable stacks for Phase 0/4 (this requires independent review of the revised gate)". | **Gate policy explicitly amended by Administrator (A-10):** read-only production + CI disposable stacks accepted for Phase 0/4 in place of persistent anonymised replica; no production data copy; Phase 4 tests needing production-representative data still require separate environment approval/anonymisation evidence. | **MET under approved gate-policy change A-10**, subject to independent verification of revised gate. |

**Gate summary:** P0-1, P0-2 (dated operator result), P0-3, P0-5, P0-6, P0-7 (under approved
A-10 gate-policy change) and P0-4 (under approved A-11 gate-policy amendment accepting diagnostics
baseline and deferring remaining host fields to Phase 1/3/9) are recorded MET. The earlier
"evidence complete" claim was corrected after first independent verification returned **not
verified** (`2e47989c`) due P0-2/P0-4; those two gaps are now addressed by the dated operator
result and A-11. The revised gate submission is submitted for independent verification; Phase 0
is NOT recorded PASSED and Phase 1 does not start until that verification verdict is recorded.

## 3. Verified production baseline (repository/GitHub + read-only diagnostics)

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

**Live production baseline established 2026-12-17 via read-only diagnostics (runs 49982477241,
49982486461, 49982481802; dispatched from main `b5bd4484`):**

| Field | Verified value | Source / limitation |
|---|---|---|
| Live deployed build identity | `main-d06aa46dff2a`; plugin version `0.1.0`; plugin active; maintenance inactive | Release diagnostic run 49982477241 (`RELEASE_DIAGNOSTIC`) |
| Live WordPress / PHP / schema | WordPress `7.2`; **production-host WP-CLI PHP `8.1.34`** (web PHP/FPM version NOT measured); schema `66`; `completed_052=true` | Release diagnostic run 49982477241; diagnostic executes via WP-CLI (`PHP_VERSION` of CLI process). Web-serving PHP version unverified; runtime/version/security risk remains ORP-INFRA-001 |
| Runtime settings/cron | `DISABLE_WP_CRON` false; `dzn_google_meet_classroom_worker` scheduled (`dzn_five_minutes`, next 2026-12-17 05:18:49 UTC), `dzn_post_intro_activation_dispatch`, `dzn_lesson_reschedule_dispatch`, `dzn_lesson_completion_automation_dispatch`, `dzn_google_calendar_projection_dispatch` scheduled; `projection_worker_ready=true` | Release diagnostic run 49982477241 |
| Provider configuration (presence/state only) | Google OAuth configured; Meet organizer OAuth `connection_state=connected`, `credential_state=active`, `credential_expiration=valid`, no failure code; Stripe account `mode=live` active/enabled and `mode=test` disabled, `secret_present=true`, `webhook_present=true`, `test_environment_allowed=false`, `test_activation_allowed=false` | Release diagnostic run 49982477241 + OAuth diagnostic run 49982486461; no secret values printed |
| Google OAuth diagnostic | `settings_ready=true`, `transport_configured=true`, `provider_reachability=oauth_configuration_and_google_reachable`; `integration_connections`/`integration_oauth_authorizations` counts empty in that diagnostic (Meet workspace connection confirmed separately above) | Run 49982486461 |
| Operational state signals (sanitised counts, no PII) | Post-intro activation jobs grouped by state: completed 5, failed 3 (`meet_calendar_conference_mismatch`, oldest 2026-11-21, newest 2026-12-11); bounded recent-job sample shows failed id 6 and id 7 with `checkpoint=paid` (the third failed job's checkpoint is NOT identified in the output); calendar jobs completed 14, failed 1 (`meet_calendar_conference_mismatch`, 2026-12-12); notifications sent 39 / cancelled 65 / failed 13; preparation states activated 7, checkout_pending 4, exception 3, expired 1, prepared 6; canonical lessons authorised 64, completed 14; attendance conflicts 0; payability pending 0; two-instalment offers accepted 4/issued 3/superseded 6; settlements 8; instalment policy active v5 (weeks, configured) | Release diagnostic run 49982477241; aggregate/sample counts do NOT link errors to individual jobs or prove entitlement discrepancies; ORP-ENR-001/Phase 3/8 reconciliation — counts alone do not establish health |
| Public HTTP/SSL/DNS | `https://delnavazan.com/` HTTP/2 200 (Cloudflare front, LiteSpeed origin); TLS cert Let's Encrypt CN=delnavazan.com valid 2026-11-26 → 2027-02-24; A records Cloudflare `172.67.162.68` and `104.21.73.116` | Public read-only checks `curl -I`, `openssl s_client`, `dig` 2026-12-17T05:18Z |
| Host path/theme metadata | WP root/home/theme directories real and not symlinks; theme CSS/JS files present with recorded SHA-256; `.htaccess` exists mode 644 | Partial output from run 49982481802 before diagnostic tool failed (ORP-OPS-001); HTTP asset checks not reached |
| Notification operator result | 2026-12-17: email observed in Inbox (not Spam), WhatsApp received, SMS.ir received; default academy email/number used as recipient (values not recorded); explicit observation confirmation "All three received" | Administrator-supplied sanitized one-time operator observation; no recipient details recorded; ongoing Phase 7/8 delivery/inbox monitoring continues |

**Remaining unverified host/runtime areas after diagnostics — all explicitly deferred under approved A-11 (named host fields + six confirmed categories) to Phase 1/3/9 read-only collection; not Phase 0 gate blockers:**
**web-serving PHP/FPM version**, full active plugin/version list/external dependencies, PHP
extensions/worker count/limits/FPM configuration, MariaDB server version and health, disk/storage/
capacity, host PHP error logs, ongoing per-provider notification placement/monitoring (one-time
operator observation recorded §3/§7; Phase 7/8 ongoing), Meta WhatsApp/SMS.ir/email/storage live
connectivity/approval state beyond tested channels, backup point freshness/offsite/rclone/restore
status, full DNS record set/Cloudflare config and SSL renewal automation, static `.htaccess`/vhost/
rewrite and public asset HTTP results blocked by ORP-OPS-001, full feature-flag/runtime-settings
audit, and host cron/Pi/gateway service inventory. **Access boundary:** Administrator noted
SSH/Mac/GitHub availability, but sessions do not open interactive production shells, access
deployment secrets or write production; collect via approved read-only diagnostics/workflows and
sanitized operator reports. No secrets, tokens, credential values or personal data were recorded.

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
rollback/restore have not yet been exercised under ORP, and host/provider state remains partially
unverified as listed §3b. Those risks stay in `07-RISK-REGISTER.md` and Phase 9 evidence.
**Administrator acceptance A-9 was explicitly recorded 2026-12-17** ("Approve 1-3 and 5", item 3)
with the residual risks above acknowledged.

### 3b. Read-only diagnostic runs dispatched for P0-4 (2026-12-17)

Dispatched from exact `origin/main` `b5bd44848a3a5c25cd6e7f2f57ebe0ed3296f096`; no production
write, charge, notification or mutation; logs were reviewed and sanitised (no secrets printed by
the tooling; GitHub masks host/path identifiers).

| Run | Workflow | Result | Evidence / limitation |
|---|---|---|---|
| 49982477241 | `diagnose-production-release.yml` | **success** (artifact `production-release-diagnostic-b5bd...`) | Live build/schema/WP/PHP/plugin/cron/provider-state/operational-counts baseline recorded in §3 table. Script performs SELECT/read operations only. |
| 49982486461 | `diagnose-production-google-oauth.yml` | **success** | Settings/transport configured; Google reachable via provider test runner; no secret/credential values in output. |
| 49982481802 | `diagnose-production-static-serving.yml` | **failure** | Diagnostic tool defect ORP-OPS-001: `awk` regex unmatched `(` aborted `.htaccess` rule extraction after partial metadata; `.htaccess`, vhost and HTTP asset checks unverified. No production mutation. |

## 4. Programme deliverables status

| Document | Status | Notes |
|---|---|---|
| `00-PROGRAMME-CHARTER.md` | Drafted | Pending independent review and administrator approval |
| `01-MASTER-EXECUTION-PLAN.md` | Drafted | Phase plan and gates defined |
| `02-PLATFORM-INVENTORY.md` | Initial + candidate scan | Live baseline recorded; Phase 1 exhaustive entry-point/dependency inventory queued after gate verification |
| `03-ARCHITECTURE-MAP.md` | Initial (Phase 1 not started) | High-level verified structure; full dependency map outstanding |
| `04-BUSINESS-RULES.md` | Draft working rules | Requires Phase 2 audit and approval; ambiguities escalated |
| `05-WORKFLOW-CATALOGUE.md` | Draft outline | All 13 families listed; detailed state machines to be verified |
| `06-BUSINESS-INVARIANTS.md` | Draft invariants | 12 required plus supporting; executable checks pending |
| `07-RISK-REGISTER.md` | Initial | Programme and known technical risks registered |
| `08-AUDIT-FINDINGS.md` | Register operational | Inherited seeds plus ORP-OPS-001 (P3 confirmed), ORP-INFRA-001 (P2 potential), ORP-ENR-001 (P1 potential) recorded from Phase 0 diagnostics |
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
| A-1 | Confirm approved pre-freeze corrective tasks are complete (P0-1), including disposition of open PRs #1100/#1129 and prior register open items. | 2026-12-17 | **CONFIRMED 2026-12-17** — Administrator approved numbered proposal item 1 ("Approve 1-3 and 5"): pre-freeze corrective set complete; #1100/#1129 remain open under non-mutating review/closure; merging during freeze requires explicit scoped logged exception (none granted). P0-1 MET. |
| A-2 | Confirm live notification delivery via external-channel test (P0-2) with hand-off and inbox placement evidence. | 2026-12-17 | **CONFIRMED RECEIVED 2026-12-17 — P0-2 MET.** Administrator live attestation "A2 is live", dated operator result **"17 December email WhatsApp and sms.ir checked and passed / Default academy email and number as recipient"**, and explicit observation **"All three received"** (email Inbox not Spam; WhatsApp received; SMS.ir received). No contact values/PII recorded; one-time observation distinguished from ongoing Phase 7/8 monitoring. |
| A-3 | Activate the formal feature-development freeze (P0-5) with exceptions and effective date. | 2026-12-17 | **APPROVED 2026-12-17** — freeze ACTIVE per §6 |
| A-4 | Approve isolated audit environment/data anonymisation and access approach (P0-7), or approve disposable-stack-only constraints for Phase 4 where production-like state is needed. | 2026-12-17 | **APPROVED 2026-12-17** — read-only production + CI disposable-stack approach approved; P0-7 gate policy explicitly amended by A-10 (see quoted item 5). |
| A-5 | Final Phase 0 gate decision: authorise Stage A commencement after reviewing P0-1..P0-7 evidence and gate review. | 2026-12-17 | **AUTHORISED 2026-12-17; current packet awaiting independent verification.** P0-1/P0-2/P0-3/P0-5/P0-6 MET with recorded evidence/operator observation; P0-7 MET under A-10; P0-4 MET under A-11 with named host fields and six additional categories explicitly deferred to Phase 1/3/9 read-only collection. Prior "not verified" reviewer outcomes on `2e47989c` and `c76653ef`/`8d3a587a` are retained in the history below as resolved corrections, not current evidence gaps. Phase 0 not PASSED yet; Phase 1 queued pending verified verdict on this revised packet. |
| A-9 | Complete ORP deployment-readiness review and accept the simplified deployment workflow (P0-3). | 2026-12-17 | **APPROVED 2026-12-17** — Administrator approved numbered proposal item 3 ("Approve 1-3 and 5"): explicit deployment workflow acceptance after ORP review, including residual risks (rollback/restore not exercised under ORP; older-build restore needs operator escalation). P0-3 MET. |
| A-10 | Approve explicit gate-policy change for P0-7: accept read-only production + CI disposable-stack constraints in place of a persistent anonymised replica for Phase 0/4 (production-representative data tests still need separate approval). | 2026-12-17 | **APPROVED 2026-12-17** — Administrator approved numbered proposal item 5 whose quoted text explicitly proposed a **gate-policy change** accepting this approach ("either establish the isolated anonymised environment, or explicitly approve a gate-policy change accepting read-only production + CI disposable stacks for Phase 0/4 (this requires independent review of the revised gate)"). P0-7 MET under A-10; Phase 4 production-representative data use still requires separate approval; revised gate still requires independent verification. |
| A-11 | Approve explicit P0-4 gate-policy amendment: accept recorded diagnostics baseline and defer remaining unverified host fields to Phase 1/3/9 read-only collection. | 2026-12-17 | **APPROVED 2026-12-17, scope extended 2026-12-17.** Named host fields (web PHP/FPM, workers/extensions/limits, MariaDB version/health, disk/storage, host logs, backups/offsite/restore) explicitly deferred via Administrator confirmations **"Yes — approve deferral"** to the quoted question. Six additional categories explicitly deferred via **"Yes — defer all six"** to: (a) full active plugin/external dependency list, (b) remaining integration connectivity/approval state beyond tested email/WhatsApp/SMS.ir, (c) static-serving `.htaccess`/vhost/public-asset checks blocked by ORP-OPS-001, (d) full feature-flag/runtime-settings audit, (e) host cron/Pi/gateway service inventory, (f) full DNS records/SSL renewal automation. **Access boundary:** SSH/Mac/GitHub mention is not new session permission for interactive production shell/secrets; sessions use approved read-only diagnostics/workflows and sanitized operator reports only. Revised gate requires independent verification. |
| A-6 | Baseline candidate business rules with policy ambiguities (Phase 2). | 2026-12-17 | Deferred to Phase 2 |
| A-7 | Approve consolidated Stage A findings before general Stage B remediation. | 2026-12-17 | Deferred to Phase 5 |
| A-8 | Approve final certification and residual risks. | 2026-12-17 | Deferred to Phase 10 |

**Approval evidence (with sanitized numbered proposal text):** Academy Administrator (Hamed)
instructions on 2026-12-17, recorded by OpenCode session
`ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`:
1. **"Approve all A0 to A5"** — decisions A-0..A-5 recorded (subject to later factual confirmations).
2. The sanitized numbered proposal put to the Administrator was:
   1. "A-1 factual confirmation: confirm the pre-freeze corrective set is complete and how you want open PRs #1100 and #1129 disposed. They can remain open under review or be closed; merging them during the freeze needs an explicit scoped logged exception."
   2. "A-2 live notification evidence: confirm the result of the external-channel test (provider hand-off and mailbox/Spam placement), or provide/authorise an operator test artifact."
   3. "A-9 deployment acceptance: explicitly accept the simplified deployment workflow after the ORP readiness review (residual risks: rollback/restore not exercised under ORP; older-build restore needs operator escalation)."
   4. "P0-4 host/runtime baseline: approve/arrange read-only collection of host/runtime/provider/backup state (no secrets or PII), or tell me to dispatch the existing read-only diagnostics from main."
   5. "P0-7 environment decision: either establish the isolated anonymised environment, or explicitly approve a gate-policy change accepting read-only production + CI disposable stacks for Phase 0/4 (this requires independent review of the revised gate)."
   6. "Then the independent reviewer verifies the completed Phase 0 gate submission."
3. The Administrator replied: **"Approve 1-3 and 5 / A2 is live / Dispatch diagnostic 4 and start the phase 1 please"**.
   - Item 1 → A-1 confirmed; open PRs remain open under non-mutating review; no freeze merge exception granted.
   - Item 2 → live attestation **"A2 is live"** recorded, but channel/hand-off/mailbox test evidence still absent → P0-2 PENDING.
   - Item 3 → A-9 explicit acceptance → P0-3 MET.
   - Item 4 → dispatch authorised (not acceptance of incomplete results) → read-only diagnostics run §3b; P0-4 remains PARTIAL/PENDING on listed gaps.
   - Item 5 → A-10 explicit gate-policy change approved → P0-7 MET under amended policy, still subject to independent verification of revised gate.
4. On 2026-12-17 the Administrator also supplied the operator result and P0-4 acceptance:
   **"17 December email WhatsApp and sms.ir checked and passed / Default academy email and number as
   recipient / P0-4 you should be able to access that through available tools such as SSH and Mac
   and GitHub / Accepting diagnostics baseline"**. In answer to the sanitized A-11 deferral
   question ("Do you explicitly approve the P0-4 gate-policy amendment deferring the remaining
   unverified host fields (web PHP/FPM version, PHP workers/extensions/limits, MariaDB version/
   health, disk/storage, host logs, backup freshness/offsite/restore) to Phase 1/3/9 read-only
   collection, while accepting the recorded read-only diagnostics baseline as Phase 0 P0-4
   evidence?"), the Administrator explicitly answered **"Yes — approve deferral"**. On the same
   date, clarifying the A-2 observation, the Administrator answered **"All three received"** —
   email observed in Inbox (not Spam), WhatsApp received, SMS.ir received, using default academy
   email/number recipients (contact values not recorded). One-time operator observation is
   recorded separately from ongoing Phase 7/8 monitoring; SSH mention does not grant sessions an
   interactive production shell.
5. On the same date, to confirm the full scope of A-11 after reviewer feedback, the Administrator
   was asked: "Do you also explicitly defer these remaining unverified Phase 0 baseline items to
   read-only collection in Phase 1/3/9: (a) full active plugin/external dependency list, (b)
   remaining integration connectivity/approval state beyond the tested email/WhatsApp/SMS.ir
   paths, (c) static-serving .htaccess/vhost/public asset checks blocked by the ORP-OPS-001 tool
   bug, (d) full feature-flag/runtime-settings audit, (e) host cron/Pi/gateway service inventory,
   and (f) full DNS records/SSL renewal automation (basic HTTPS/DNS/cert check already recorded)?"
   The Administrator answered **"Yes — defer all six"**. A-11 scope now explicitly covers the
   named host fields plus all six categories.
6. Gate evidence is kept separate from risk acceptance and from policy amendments. Prior reviewer
   outcomes (`2e47989c` not verified; later corrections requested for A-11 scope/channel
   observations) are retained as history and addressed by the quoted confirmations. The revised
   gate is resubmitted for independent verification. Phase 0 stays IN PROGRESS; Phase 1 does not
   start until the revised gate is independently verified.

## 8. Next actions

1. Independent reviewer verifies the revised Phase 0 gate submission: P0-1/P0-2/P0-3/P0-5/P0-6 MET,
   P0-7 under A-10, P0-4 under A-11 (baseline accepted; remaining fields deferred Phase 1/3/9);
   numbered proposal quoted, dated operator result recorded, diagnostics/findings wording corrected.
   Only after verified approval record Phase 0 **PASSED** and start Phase 1.
2. **Phase 1 start (immediately after gate verification):** complete exhaustive entry-point
   inventory (REST routes, admin-post handlers, webhooks, shortcodes, cron events, WP-CLI commands,
   workers, admin commands) with auth, inputs/outputs, side effects, dependencies, error handling,
   tests; verify dependency map and single authoritative owner per operation; document
   legacy/duplicate usage evidence.
3. Collect deferred baseline fields read-only during Phase 1/3/9 via **approved read-only
   diagnostics/workflows and sanitized operator reports** (Administrator noted SSH/Mac/GitHub
   availability, but sessions do not open interactive production shells, access deployment secrets
   or write production; operator handles direct host access): web PHP/FPM version, worker limits/
   extensions, MariaDB version/health, disk/storage, logs, backup freshness/offsite/restore, static
   serving rules/HTTP assets after ORP-OPS-001 tool fix.
4. Triage findings ORP-OPS-001 (static diagnostic tool defect), ORP-INFRA-001 (production-host
   WP-CLI PHP 8.1.34 vs PHP 8.3 CI/local; web PHP unverified) and ORP-ENR-001 (failed activation
   jobs needing reconciliation) in Phase 3/4/8; remediation only through approved Stage B process.
5. Continue Stage A autonomously once the relevant gate passes; escalate policy ambiguities,
   material risks, destructive operations or required approvals per programme charter.

## 9. Change log

| Date | Change | Actor |
|---|---|---|
| 2026-12-17 | Programme established; baseline recorded; Phase 0 documents and registers drafted. | OpenCode (session `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`) |
| 2026-12-17 | Administrator decisions A-0..A-5 recorded; feature freeze ACTIVE; Phase 0 gate remains PENDING pending evidence/decisions and independent verification. | OpenCode recording Academy Administrator approval |
| 2026-12-17 | Administrator confirmed items 1/3/5, stated A-2 live, authorised diagnostics and Phase 1; diagnostics run (success/failure ORP-OPS-001). Reviewer returned Phase 0 **not verified** on `2e47989c`; corrected record: P0-2 and P0-4 remain PENDING, P0-1/P0-3/P0-5/P0-6/P0-7(A-10) MET, numbered proposal quoted, diagnostics/findings wording corrected. | OpenCode recording approvals, diagnostic evidence and reviewer verdict |
| 2026-12-17 | Administrator supplied dated operator result (email/WhatsApp/SMS.ir passed 17 Dec, default academy contacts), clarified "All three received" (email Inbox not Spam, WhatsApp received, SMS.ir received), and explicitly approved "Yes — approve deferral" for P0-4 gate-policy amendment A-11 accepting diagnostics baseline with remaining fields deferred to Phase 1/3/9; SSH boundary clarified (no session interactive shell); P0-2/P0-4 recorded MET under observation/A-11; revised gate resubmitted for independent verification. | OpenCode recording Administrator evidence/approval |
| 2026-12-17 | A-11 scope explicitly extended by Administrator **"Yes — defer all six"** for plugin/dependency inventory, remaining integrations, static-serving checks, feature-flag audit, host cron/Pi/gateway inventory and full DNS/SSL-renewal automation; A-5 current-state row corrected; gate packet resubmitted for independent verification. | OpenCode recording Administrator deferral confirmation |
