# 63 — Observability, Deferred-Provisioning Evidence and Finance Deployments Status (2027-01-01)

**Date:** 1 January 2027
**Authority:** Hamed — Programme Owner
**Programme:** DZN-ORP-001
**Status:** Reporting record only; no finding is closed or waived by this document. All earlier holds remain active (freeze, O-1 automatic-settlement hold, recording containment, notification rule-engine cutover OFF, report-only backup pruning, O-6/ORP-DEP-003 OPEN).

## 1. Current revision and production baseline

- **Current verified `main`:** `1d2b89973ecb885a238025a6418539714ba2408c` (PR #1477, workflow/tooling-only; post-merge `PR runtime gate` run `53120774198` SUCCESS).
- **Production serves:** build **`main-2073f5105d11`**, SHA **`2073f5105d11282c9281457fabe8f74adaf925e8`** (PR #1476 deploy), schema **66**, maintenance inactive. Production was not redeployed for PR #1477 because it changes only `.github/workflows/**`, `deployment/qa/**` and `AGENTS.md`; workflow definitions are active from `main`.
- **Latest canonical deploy (PR #1476):** run `53117910633` SUCCESS; before `main-159b8bb4f686` → after `main-2073f5105d11`; schema 66, migrations unchanged, `db_compatibility=unchanged`, primary smoke PASS, maintenance not required; backup `/home/delnavaz/backups/delnavazan-production-cutover/20270101T091642Z-605838-2073f5105d11282c9281457fabe8f74adaf925e8`; deployment record artifact `production-deployment-2073f5105d11282c9281457fabe8f74adaf925e8`.
- **Latest successful read-only diagnostic:** run `53120792066` SUCCESS, artifact `18393124054` — build `main-2073f5105d11`, schema 66 valid, maintenance inactive, 15 open `snapshot_missing_for_lesson` Finance exceptions, actors still pre-provisioning baseline, Teacher role 11/11 present/0 missing, notification cutover absent/0.

## 2. Finance / attendance PR status since the earlier baseline

| PR | Scope | Merge / deploy | Review / checks | Finding status |
|---|---|---|---|---|
| #1471 | ORP-FIN-015 reconciliation presentation | merged `b95e11107bdd36ffe25041a2e4c603bb5c4d5673`; deploy `53102403073` SUCCESS build `main-b95e11107bdd`; backup `20270101T064648Z-2343353-b95e11107bdd…`; diagnostic `53103064345` SUCCESS | exact-head gate `53101200141` SUCCESS | ORP-FIN-015 remains OPEN pending operator use/acceptance |
| #1472 | ORP-FIN-015 follow-up advisories | merged `b797259004669e2d9f3ca794501eea0314bbe388`; deploy `53104806469` SUCCESS build `main-b79725900466`; backup `20270101T070952Z-2697945-b7972590…`; diagnostic `53105338675` SUCCESS | temporary DeepSeek APPROVED exact `988346cb`; prior deploy `53104654015` failed pre-connect with empty backup | ORP-FIN-015 remains OPEN |
| #1473 | ORP-INFRA-007 sanitized transport classification | merged `159b8bb4f686d006fe86df508569b0020d4ca6d0`; deploy `53107019912` SUCCESS build `main-159b8bb4f686`; backup `20270101T073106Z-3063148-159b8bb4…`; diagnostic `53107613138` SUCCESS | temporary DeepSeek APPROVED exact `49892197`; prior deploy `53106873819` failed pre-connect empty backup | ORP-INFRA-007/REM-052 remain OPEN |
| #1476 | ORP-SEC-014 dedicated least-privilege teacher-statement disbursement authority | merged `2073f5105d11282c9281457fabe8f74adaf925e8`; deploy `53117910633` SUCCESS build `main-2073f5105d11`; diagnostic `53120792066` SUCCESS; earlier diagnostic `53118614187` failed pre-connect before observability | exact-head CI `53115470436` 28/28 SUCCESS; post-merge gate `53116804768` SUCCESS; temporary DeepSeek (not GPT-6.2) APPROVED exact final head `8a85fd61381e50ce6d7cdb06dec507b4dd75ee77` (prior `3ebafb17`/`d6ccb8ae` superseded) | ORP-SEC-014 remains OPEN pending operator audit/assignment and permission acceptance |
| #1477 | ORP-INFRA-007 non-mutating runner connectivity evidence | merged `1d2b89973ecb885a238025a6418539714ba2408c`; workflow/tooling-only; no application redeploy; post-merge gate `53120774198` SUCCESS | exact-head CI `53119309308` 27/27 SUCCESS; trusted RCA-3 artifact `rca-classification-53119309308-1`; temporary DeepSeek (not GPT-6.2) APPROVED exact `45421aa64811d17738b52672ac159b71efa6c8f3` | ORP-INFRA-007/REM-052 remain OPEN |

### ORP-SEC-014 implementation notes (PR #1476)

- New capability `dzn_manage_teacher_statement_disbursements`; `TeacherStatementDisbursementAuthority` requires statement management (`dzn_manage_finance_statements`) plus this dedicated capability, not broad `dzn_manage_payment_execution`.
- `Migrator::ensure_capabilities()` grants it to Administrator, strips it from Teacher/Student and throws fail-closed if the grant/least-privilege check fails; the canonical deploy runs `Migrator::maybe_upgrade()` and succeeded, providing the server-side fail-closed check result. No schema bump (schema remains 66).
- Added dedicated narrow role template `statement_disbursement_officer` containing finance read/reporting/statement permissions plus `finance.statements.disburse` only; excludes broad payment execution, refunds, rate/finance-policy/cash-ledger management, teacher/student writes and `manage_options`. The operator must assign this narrow template (not broad `finance_officer`, which retains pre-existing rate/policy/ledger powers and now also carries statement disbursement) to Nima only after authorised account audit. No production user/role assignment was made by AI.
- Recording an externally paid teacher statement remains distinct from initiating a payment/transfer; no funds movement, Stripe refund or provider secret access was added. Existing custom roles/assigned users with only the old statement+payment-execution combination fail closed until explicitly granted the new capability.

## 3. ORP-INFRA-007 observability implementation (PR #1477)

- Added `deployment/qa/runner-connectivity-evidence.py`: bounded, sanitized, non-mutating snapshot with UTC timestamps, run/job/attempt metadata, target host/port, bounded DNS, validated public IPv4/IPv6 discovery through fixed HTTPS echo endpoints (no GitHub CIDR substitution), proxy-presence boolean only, and one separate non-authenticated TCP/22 SSH-banner probe with duration, closed outcome, prefix class only and `ok` / `confirmed_pre_connect` / `ambiguous_transport_failure` classification. Failures are recorded as closed outcomes and never block (script exits 0; workflow step guarded with `|| true`). No raw SSH banners, errors, credentials, tokens or environment values are emitted.
- Added one `Collect runner connectivity evidence` step to all 24 production-SSH workflows immediately before SSH configuration (deploy, diagnostics, provisioning, maintenance, host tooling, corrective report/execute). Adds one sequential probe connection and two bounded HTTPS lookups per instrumented job run; no concurrent connections, no SSH reuse/multiplexing, no mutating retries.
- Added offline `deployment/qa/runner-connectivity-evidence-contract.sh` wired into the `PHP source contracts` production-tooling step; it verifies all 24 workflow wirings/order and success/ambiguous/pre-connect/failure/invalid-IP/missing-curl/leakage/DNS-failure behavior; `AGENTS.md` §2/§6 synchronized in the same PR.
- Known limitation (review advisory): workflows that intentionally check out an older permitted ancestor `source_sha` predating PR #1477 will not contain the script; `|| true` keeps them non-blocking and those older-source runs emit no evidence line. Current-main/exact-main dispatches are covered.

### Connection inventory and retry/reuse position

- No workflow uses `rsync`; no SSH `ControlMaster`/connection reuse exists; connections within a job are sequential (maximum one concurrent). Deployment normal path is 2 connections (`scp` + `ssh`) plus failure-path maintenance/rollback SSH; read-only release diagnostic is 1 SSH attempt plus at most 1 retry only on confirmed pre-connect failure; provisioning/mutation workflows have a single remote attempt with no automatic retry; host-tooling install has up to 11 sequential SSH steps; publish-articles up to 8; corrective report/execute flows 1–3 sequential depending on mode. Each instrumented job now adds one pre-auth TCP/22 probe (and two HTTPS lookups).
- Retry policy remains: read-only operations may retry at most once on confirmed pre-connect failure with bounded delay; mutating deploy/provisioning/corrective workflows never automatically retry and retain the rule that exit 255 alone does not prove no mutation. No automatic mutating retry was added.
- SSH multiplexing is not implemented; recommendation remains to evaluate consolidating multi-step host-tooling/publish workflows only after provider analysis, keeping independent connections for deploy/diagnostic/provisioning/mutation paths where failure isolation and evidence matter, with separate safety/governance review before any multiplexing.

### First observed runner IP/connectivity comparison (bounded read-only sampling)

Two spaced, non-mutating read-only diagnostics were dispatched from exact main after PR #1477:

| Outcome | Run / UTC | Runner public IPv4 | Target / DNS | Probe / SSH outcome |
|---|---|---|---|---|
| Success | `53120792066`, captured `2027-01-01T09:42:53.236Z`–`09:42:53.734Z`, SHA `1d2b8997…` | `4.155.199.81` (IPv6 unavailable `discovery_request_failed`, proxy env absent) | `cp119.hosting-cloud.net` → `103.119.110.199` (62 ms) | TCP/22 probe received SSH-2 banner in 323 ms, `ok_ssh2_banner`/`ok`; diagnostic SSH succeeded |
| Failure | `53122137408`, captured `2027-01-01T09:55:10.987Z`–`09:55:16.057Z`, SHA `1d2b8997…` | `3.41.210.70` (IPv6 unavailable, proxy env absent) | `cp119.hosting-cloud.net` → `103.119.110.199` (23 ms) | TCP/22 probe timed out after 5002 ms, `connect_timeout`/`confirmed_pre_connect`; diagnostic SSH attempt 1 warning `09:55:36.218Z`, attempt 2 timeout `09:56:01.252Z`, exit 255 |

The failure run did not mutate anything (read-only diagnostic) and captured the actual runner IP for a natural failure matching the historical TCP/22 pre-connect signature. Historical failed runs before PR #1477 remain without recoverable runner IPs; GitHub `/meta` action CIDRs are not actual runner IPs and must not be substituted. Provider-ready follow-up text (including answers to the provider's four questions) is prepared separately for the owner to send; no mutating workflow was used as a connectivity test.

## 4. Preserved open items

- ORP-INFRA-007 / ORP-REM-052 remain OPEN; provider response/root-cause resolution or owner-approved alternative and operational acceptance are still required.
- ORP-SEC-013 / ORP-REM-055 remain OPEN; deferred actor provisioning is not a waiver and requires provider resolution/approved alternative, exact alignment, preflight diagnostic and an owner-dispatched protected workflow. No AI dispatch was made.
- ORP-FIN-008/013 15 open Finance exceptions remain open; operator production Retry/Resolve actions are required and AI performed none. Owner facts for Teacher 17 (ORP-FIN-016) remain required. ORP-FIN-014/015/017 and ORP-CLS-008 remain OPEN pending the coordinated implementation/owner decisions and operational acceptance.
- ORP-SEC-012, ORP-ENR-010, O-1, recording containment, notification cutover OFF, report-only backup pruning, O-6/ORP-DEP-003 and all other open findings are unchanged.
