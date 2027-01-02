# ORP — Consolidated Finance Owner/Operator Action Package, Accounting Evidence Requirements and FIN-014 Technical Design (2027-01-02)

**Status:** OPEN — owner/operator action package and FIN-014 technical design for review. No finding is closed by this record.
**Date:** 2027-01-02
**Scope:** Consolidated Finance owner/operator actions; FIN-017 / ORP-REM-062 accounting evidence requirements; FIN-014 / ORP-REM-056 statement lifecycle technical design; FIN-016 / ORP-REM-058 production deployment and operational recovery evidence; Emergency Continuity verification status.
**Authority and holds:** Active DZN-BCP-001 emergency suspension and all existing holds remain in force: O-1 technical safety hold, recording containment, notification cutover OFF, report-only backup pruning, O-6, and the application/schema feature freeze except explicitly authorised ORP work. This record made no production role, financial-data, schema or content mutation. Production deployments and corrective commands remain limited to audited canonical workflows.

## 1. Current Finance release and recovery evidence

| Item | Verified state |
| --- | --- |
| PR #1500 / ORP-FIN-017 | Merged `98f5489d`; canonical deploy `53290083931` SUCCESS; diagnostic `53290879211`; Financial management tab read-only, schema 67; authenticated browser acceptance pending (`login/?reauth=1`) |
| PR #1503 / accounting coverage | Merged `b0eeb9d9`; record `71` and linked `ORP-REM-062`; accounting gaps explicitly OPEN |
| PR #1502 / ORP-FIN-016 | Merged `ae9cccd8ab357bc80c97c1823b09572513044924` after exact-head CI green and **DeepSeek independent-session review (temporary substitution)** on `deepseek/deepseek-flash#max` (attempt 6, child session `ses_d299fc55bffeLvLdWA06QLUAKm`, exact reviewed head `9610080a`; not GPT-6.2 Sol approval); schema 68 / migration `105_remuneration_agreements` added |
| Schema 68 deployment | Run `53300242757`: deploy job SUCCESS applied build `main-ae9cccd8ab35` and schema 68/migration 105 with verified backup/off-site cut-over; canonical verification failed because both smoke probes received HTTP 403 `Forbidden` from Cloudflare/LiteSpeed on all dynamic endpoints while static assets returned 200; auto-rollback skipped (`database_changed_or_unknown_requires_operator_restore`), maintenance enabled |
| Recovery | Canonical availability-only workflow `deactivate-production-maintenance.yml` run `53301584815` SUCCESS (`MAINTENANCE_BEFORE=active` → `MAINTENANCE_AFTER=inactive`); no data mutation |
| Post-recovery diagnostic | Run `53301360330` SUCCESS: build `main-ae9cccd8ab35`, schema 68 valid, plugin active, maintenance inactive; financial reads OK, 15 open `snapshot_missing_for_lesson` exceptions unchanged; notification cutover OFF; Teacher role 11/11/0; attendance 6 settled / 1 ready / 4 adjudicated / 0 conflicts; Cron 49 valid / 0 malformed |
| Emergency protection | Active suspension `BCP-20270102T081730Z-156c6b23`: canonical lessons 30/30 protected, legacy 0, intro confirmations 12/12 protected, 0 exemptions, waiting-list 3 entries preserved; pre-activation reconciliation `exposure_start_not_configured` pending owner actual incident onset |
| Smoke verification | Local `production-smoke.sh --confirm` CONFIRM PASS; full local smoke passes every check except `/enrol/ does not render any course choices`, which is the known expected result of active suspension intake pause and was also the primary-smoke failure in the previously verified deploy `53290083931` whose confirmation passed |
| Recording | GitHub issue `#1504` remains OPEN for owner/ops edge/WAF follow-up; canonical deploy run `53300242757` remains a failed-verification record even though production is operationally healthy and serving the deployed schema 68 build |

**Progress classification:** PR #1502 code is **implemented and merged** under independent **DeepSeek independent-session review (temporary substitution)** on `deepseek/deepseek-flash#max` (attempt 6, child session `ses_d299fc55bffeLvLdWA06QLUAKm`, exact reviewed head `9610080a`; not GPT-6.2 Sol approval); Schema 68 is **deployed and operationally verified via protected diagnostic, confirm smoke and local smoke**; canonical release record remains **failed verification due to edge HTTP 403** with **operational recovery completed**; ORP-FIN-016 remains **OPEN/unwaived** pending formal operational acceptance, edge follow-up and owner Teacher 17 facts; **ORP-REM-058 lifecycle status is `DEPLOYED_FINDINGS_OPEN_PENDING_OPERATIONAL_VERIFICATION`**.

## 2. Consolidated owner/operator action package

### 2.1 Nima least-privilege Finance access (ORP-SEC-014 / ORP-REM-060)

1. Owner supplies Nima's exact numeric WordPress user ID. Do not derive identity from names or existing administrator lists.
2. Remove the WordPress Administrator role from Nima.
3. Change Nima's WordPress baseline role in **WordPress Users → Edit User** to a non-administrator baseline role (for example `subscriber`; do not use Teacher or Student portal roles). Then assign only the narrow delegated role `statement_disbursement_officer` in **Settings → Roles** (`dzn-delegated-access`); AccessRoleService/StaffAccessService project delegated-role capabilities and do not change the WordPress base role (see record 65).
4. The deployed `statement_disbursement_officer` template projects exactly five capabilities: `dzn_view_payment_execution_authority`, `dzn_view_finance_authority`, `dzn_view_cash_ledger`, `dzn_manage_finance_statements`, `dzn_manage_teacher_statement_disbursements`. `dzn_view_commercial_authority` is **not** part of the template and must not be granted directly; leave all direct grants and denials empty.
5. No `manage_options`, broad `dzn_manage_payment_execution`, refund, rate-management (`dzn_manage_teacher_rates`) or unrelated administrator capability may be added. Agreement recording/updating requires `dzn_manage_teacher_rates`, which the narrow Nima role does not include; a qualified Finance administrator/operator must perform that work.
6. Verify using protected read-only diagnostics with `operator_user_id=<Nima numeric ID>`: expect `statement_disbursement_ready=true`, `broad_payment_execution=false`, `has_manage_options=false`, and prohibited capabilities false. Record before/after roles, capabilities and confirmation that no unrelated account changed. Reference record 65.
7. No AI or session performs the production role/user assignment.

### 2.2 Fifteen outstanding Finance snapshot exceptions (ORP-FIN-008 / ORP-FIN-013)

Current state (unchanged): 15 open `snapshot_missing_for_lesson` exceptions — 8 lesson-scoped + 7 lesson-less, all legacy `legacy_phase1` completed introductory lessons before the 2026-12-28 capture fix; no statements/snapshots/payability for those lessons; affected Teachers have active Teacher-scope rates (only Teacher 17 requires owner agreement facts).

**Authorised operator recovery procedure (no direct database edits, no WP-CLI reliance):**

1. Open Finance reconciliation as an authorised Finance administrator and confirm exactly 15 open `snapshot_missing_for_lesson` rows.
2. For each lesson-scoped row not attached to a Statement — `FINEX000027` (Teacher 15, Lesson 66), `FINEX000026` (Teacher 28, Lesson 138), `FINEX000025` (Teacher 21, Lesson 68), `FINEX000024` (Teacher 23, Lesson 83), `FINEX000023` (Teacher 19, Lesson 70), `FINEX000022` (Teacher 16, Lesson 87), `FINEX000021` (Teacher 29, Lesson 153), and `FINEX000020` (Teacher 17, Lesson 65) only after owner confirms the agreement evidence — use **Retry snapshot capture**. Never use Resolve without a successful repair.
3. After each successful capture, open Teacher payments for the affected Teacher and period (`1405-09`; Teacher 15 also `1405-08`), run the read-only period preview and draft/batch, and iterate Retry/new preview until zero missing/pending rows. Diagnostic `missing_count` may exceed listed candidates; the live preview is authoritative.
4. For lesson-less rows only after the period preview is clean, open the exception row, select the exact originating **completed** batch run — Teacher 15: run 10 for `1405-08`; the other recoverable Teachers: run 11 for `1405-09` — enter a factual note and submit Resolve. The server revalidates provenance and live preview; any refusal keeps the row open and must be reported.
5. Do not resolve `FINEX000013` or capture/issue Teacher 17 lessons until the owner supplies the historical agreement facts in §2.3.
6. After clean previews, issue statements only through normal Finance authority. Do not enable the monthly statement draft schedule (default-off) until snapshots/statements are validated and the owner explicitly approves controlled activation.
7. Verify after actions: only audited capture/resolve cleared the relevant open rows; snapshots and payability exist; preview totals match the recorded rates; no Teacher 17 statement contradicts the approved agreement; export closure evidence.

### 2.3 Teacher 17 Student–Teacher remuneration agreement evidence (ORP-FIN-016 / ORP-REM-058)

Owner must provide, without AI invention:
- Exact Student reference (likely `DZN-STU-000017`, confirm).
- Exact affected Lessons and periods (known open: Lesson 65 and Lesson 88; historical missing lessons 65/88; confirm any others).
- Agreed effective-from/effective-until dates.
- Agreed base rate amount and currency (and whether existing TOM rate applies).
- Golden-hour eligibility/treatment (suppress or override; any agreed basis points).
- The underlying agreement evidence (who/when/terms) and the approved accounting/remuneration treatment.
- Whether to defer capture or capture at the recorded rate pending later controlled amendment/reversal (do not apply speculative corrections).

The generic effective-dated Student+Teacher (+Course) agreement implementation is delivered by PR #1502 (Schema 68 / migration 105): exact Student+Teacher scope, optional Course, never teacher-wide; append-only versioned records; deterministic precedence; overlap/backdating refusal over committed snapshots; golden-hour suppress/override; historical snapshot/statement immutability; emergency suspension guards unchanged. After owner facts are supplied, an authorised Finance operator records the agreement through the deployed Finance remuneration-agreement control; historical corrections use append-only correction/supersede/reversal authority. Recording an agreement requires `dzn_manage_teacher_rates`, which the narrow `statement_disbursement_officer` template does not include; a qualified Finance administrator/operator holding that capability must record agreements.

### 2.4 Monthly statement readiness and controlled activation

1. Complete exception recovery in §2.2 and obtain clean previews for all affected Teachers/periods.
2. Owner confirms the review/issue workflow, approve the exact default-off schedule policy, and explicitly authorise activation.
3. Enable automation only through the authorised settings control after approval; never enable automatically or silently.
4. Verify generated drafts, period/timezone boundaries, currency, remuneration agreement effects (including Teacher 17 if approved), and statement totals before issuing/emailing.
5. Keep automatic external payments disabled; all payments remain operator-recorded with evidence and audit.

### 2.5 Accounting completeness policy decisions (FIN-017 / ORP-REM-062)

Keep currencies separate; preserve explicit **unavailable** states for earned tuition revenue, prepaid tuition liabilities for undelivered classes and actual profitability until authoritative evidence and accounting policies support accurate calculations. Do not use illustrative allocation estimates, unsupported currency conversion or profitability claims. Owner/Finance must provide or approve authoritative policy/evidence for each area:

| Area | Required authoritative policy / evidence |
| --- | --- |
| Tuition allocation to delivered educational sessions | Performance-obligation/session allocation method; which canonical lesson delivery/attendance facts prove delivery; allocation timing (occurrence date) and treatment of partial terms; discounts/free sessions; period boundaries and timezone; correction method |
| Undelivered prepaid teaching obligations | Deferred-tuition liability measurement method by session/currency; treatment of future, postponed, replaced and never-delivered sessions; refund/credit/expiry/forfeiture treatment; evidence and reconciliation to receipts |
| Discounts, refunds, free sessions and academy-owed replacements | Contra-revenue vs expense policy; tax treatment; approval evidence; cash vs accrual treatment; how academy-owed replacement sessions affect delivered/undelivered balances |
| Instalment arrangements and outstanding receivables | Gross vs net receivables; overdue/aged/bad-debt policy; allocation of partial payments to obligations; overpayment/credit presentation; refunds vs credits |
| Emergency suspension and postponed classes | Explicit no-revenue recognition for undelivered/postponed classes; treatment of grace/deferred deadlines; historical Teacher earned remuneration remains payable; reopening does not auto-reschedule or auto-recognise; treatment on later delivery/cancellation/refund |
| Teacher remuneration and recorded operating expenses | Accrual completeness and accrual-basis expense policy; currently recorded cashbook expenses are incomplete/recorded-transaction-date and include Teacher statement payments (not additive with remuneration); Student–Teacher agreement/bonus treatment; period cut-off |
| Payment processing fees and reversals | Gross vs net receipts presentation; fee recognition timing (including pending fees); chargeback/refund matching; reversal/correction period and evidence |
| Historical corrections and period boundaries | Closed-period locking; correction/restatement vs prior-period adjustment policy; audit trail/retention; immutability of recorded payments/statements; effective date vs recorded date |
| Currency separation | Recorded currency only; no summation across currencies; if consolidated reporting or FX conversion is wanted, owner must approve FX policy/source/rates and presentation; until then never convert or sum |

Unresolved decisions from the business-rules register also require owner confirmation: Q-10 (Overview finance summary definitions, balances, earnings vs liabilities, Teacher payment countdown and period/timezone semantics), Q-9 and Q-11 as applicable. Present these decisions in the consolidated owner package; do not implement unapproved accounting semantics.

### 2.6 Emergency Continuity pre-activation reconciliation and protection verification

- Menu accessibility correction is already delivered in main (PRs #1501 / #1499) with active suspension controls and public notices.
- Fresh post-Schema-68 diagnostic `53301360330` verifies active suspension `BCP-20270102T081730Z-156c6b23` protecting **30/30 canonical lessons** and **12/12 introductory confirmations** (0 exemptions, 0 outside suspension, 0 unknown), 0 legacy lessons pending, waiting-list 3 entries preserved, 16/16 automation guard markers present, 0 enabled notification cutover.
- Pre-activation exposure reconciliation remains `exposure_start_not_configured`: the protected read-only diagnostic requires the **actual incident onset UTC** (`YYYY-MM-DDTHH:MM:SSZ`, earlier than activation `2027-01-02 08:17:30 UTC`) as the optional `exposure_start_utc` input. Owner must supply the documented incident onset timestamp; do not invent it. Once supplied, dispatch the read-only diagnostic with `exposure_start_utc` and record the resulting pre-activation window evidence.
- Do not reopen teaching operations automatically; reopening remains an owner-controlled action with grace period and no automatic rescheduling.

### 2.7 Edge/WAF smoke failure follow-up (issue #1504)

Canonical deploy run `53300242757` verification failed because both primary and confirmation smoke probes from the GitHub runner received HTTP 403 `Forbidden` from Cloudflare/LiteSpeed on every dynamic endpoint while static assets returned 200; the deployed application and schema 68 were valid (diagnostic `53301360330`), and maintenance was deactivated by canonical run `53301584815`. Local confirm smoke passed; full local smoke passed every check except the known suspension-gated `/enrol/` course-choice check. Owner/ops should review Cloudflare/WAF/edge rules for GitHub Actions runner access so future canonical smoke verification can complete; retain issue `#1504` as the record of the failed run until resolved.

## 3. FIN-014 / ORP-REM-056 — Statement lifecycle technical design

**Owner-approved business-policy model (subject to this technical design review):** draft statements recalculable/regenerable; approved unpaid statements controllably reopened/amended; partial payments supported; historical payment records immutable; corrections preserve actual payments and original evidence; fully paid statements require audited adjustments or reversals rather than destructive reopening; underpayments remain explicit outstanding liabilities; overpayments explicit credits or recoverable balances; incorrect payment records require audited reversals and corrected entries; every payment/adjustment/reversal retains amount, currency, effective date, reference, actor, reason and audit history; prevent duplicate disbursements, duplicate adjustments and cross-currency settlement; no automatic external payments; no competing ledger or duplicate accounting authority.

### 3.1 Authority and invariants

- Reuse existing `finance_statements`, `finance_statement_lines`, `finance_statement_events`, `finance_statement_commands`, `FinanceRule`, `FinanceStatementRepository`, `FinanceStatementIntegrity`, and the existing TeacherStatement authorities. Do not create a second statement/payment ledger.
- Preserve existing capabilities: disbursement/payment/reversal commands require `TeacherStatementDisbursementAuthority::requireDisbursement()` (`dzn_manage_finance_statements` + `dzn_manage_teacher_statement_disbursements`); reopening/amendment/adjustment commands require the appropriate existing statement-management authority (`dzn_manage_finance_statements` or the explicit disbursement authority for payment corrections), with no new broad payment-execution or admin capability.
- All mutations run inside `FinanceSupport::runCommand` with lock policy (root then Teacher), idempotency command key replay validation, append-only event/command/audit rows, and no destructive update of historical payment events or line evidence.
- Statement currency is single (`FinanceRule::STATEMENT_CURRENCY_RULE`). Every payment, reversal and adjustment must carry the exact statement currency; mismatch is refused before any ledger write.
- No external payment initiation, Stripe/banking action, payout or automatic settlement is added. Recording remains operator-attested with evidence reference digest and reference label.

### 3.2 Balance identities, state×event transition matrix and lineage

Per statement currency only (no conversion, no cross-currency settlement), define signed adjustment types `debit` (increases amount owed) and `credit` (reduces amount owed):

- `payable_amount_minor`: recorded statement payable total for the current version.
- `adjustments_net_minor`: sum of recorded `adjustment_recorded` events (`debit` positive, `credit` negative).
- `effective_payable_minor = max(0, payable_amount_minor + adjustments_net_minor)`.
- `net_paid_minor = sum(recorded payment_recorded amounts) - sum(recorded payment_reversed amounts)`.
- `outstanding_minor = max(0, effective_payable_minor - net_paid_minor)`.
- `credit_minor = max(0, net_paid_minor - effective_payable_minor)`.

`credit_minor` is an explicit recoverable/overpaid balance shown on the statement. Applying a credit to another statement or refunding a credit (`credit_applied` / `credit_refunded`) is **out of FIN-014 scope and must not be implemented**; no such events are added, no auto-refund/auto-application occurs, and any future credit application/refund requires separate owner approval and audit design.

| Current state | Allowed events | Result / invariant |
| --- | --- | --- |
| `draft` | audited draft recalculation/regeneration; `issued`; `withdrawn` | Draft lines/totals may be recalculated/regenerated in place with command/audit evidence. No payment, reversal, adjustment or reopening events allowed. Issuing creates immutable version snapshot (§ lineage below). |
| `issued` (unpaid, `net_paid_minor = 0` and no payment events) | `payment_recorded` partial/full; `adjustment_recorded`; `statement_reopened`; supersession/withdrawal per existing authority | Partial payment keeps `issued` with explicit `outstanding_minor`; full payment transitions `issued -> paid`. `statement_reopened` only allowed with zero recorded payment events, reason/evidence and approval, transitions `issued -> draft`; the previously issued snapshot stays immutable and reissue creates a new version/statement superseding it. |
| `issued` (partially paid, payment events exist) | `payment_recorded` partial; `payment_reversed` referencing a specific payment event; `adjustment_recorded` | Recompute balances. Remains `issued` when `outstanding_minor > 0`; transitions to `paid` when `outstanding_minor = 0`. Reopening is forbidden once any payment event exists. |
| `paid` | `payment_reversed` referencing a specific payment event; `adjustment_recorded` audited | Never reopened to `draft` and never destructively edited. Recompute balances; if `outstanding_minor > 0` after a reversal/debit adjustment, transition `paid -> issued` with explicit outstanding liability; if credit remains, stay `paid` with `credit_minor > 0`. Terminal `reversed` is used only by the explicit whole-statement reversal path that voids the entitlement with reason/audit; partial payment reversal never enters terminal `reversed`. |
| `reversed`, `superseded`, `withdrawn` | none | Terminal historical states; no payment/adjustment/reopen events. Corrections use a new draft version/statement or existing explicit reversal/supersession authority, preserving prior snapshots. |

**Credit adjustments and zero outstanding:** A credit `adjustment_recorded` entry may not reduce `effective_payable_minor` below zero; it is capped at the current effective payable. `credit_minor` arises only when recorded net payments exceed effective payable. When a credit adjustment brings `outstanding_minor` to zero on an issued statement with no payment events, the statement transitions `issued -> paid` with audit evidence and `credit_minor = 0`. A debit adjustment, payment reversal or paid-statement adjustment that makes `outstanding_minor > 0` transitions `paid -> issued` (and a full reversal may instead be recorded through the existing whole-statement reversal path). `credit_applied`/`credit_refunded` events are out of scope for FIN-014; overpayment credit remains explicit, visible and recoverable, and is not automatically spent or refunded.

**Immutable version lineage:** Add `finance_statement_versions` (id, statement_id, version_number, state, payable_amount_minor, adjustments_net_minor, currency, lines snapshot/digest, source_version_id, event_id, created_at/by, immutable digest) written on issue and any supersession/version change. A reopened/amended statement is reissued as a new statement/version referencing its superseded version; prior versions and `finance_statement_events` are never rewritten. This extends the existing statement ledger; it is not a competing ledger.

**Event model:** Reuse `finance_statement_events`; add event types `statement_reopened` (`issued -> draft`, only unpaid with zero payment events), `adjustment_recorded` (immutable signed debit/credit with amount, currency, effective date, reference, actor, reason, evidence), and allow `payment_recorded` partial amounts with state remaining `issued` until fully paid. Existing `payment_reversed` events must reference the exact `payment_recorded` event (`reverses_event_id`) and never delete/rewrite the original payment. `credit_applied` / `credit_refunded` are not added.

### 3.3 Cashbook linkage and per-payment identity

- Every actual `payment_recorded` event posts its own cashbook expense for the event amount exactly once, in the same locked database transaction as the statement event/command/audit. Its unique cashbook source identity is tied to the payment event (`teacher_statement_payment:{payment_event_uid}`), **not** statement-level `statement:{id}` dedupe that would suppress later partial payments. Replays return the existing payment event/cashbook link and never post again.
- Every `payment_reversed` event requires a mandatory linked reversing/corrected cashbook entry for that exact original payment cashbook transaction in the same locked transaction (source identity tied to the reversal event/payment event), preserving append-only history; failure to write/verify the reversing entry rolls back the reversal.
- Teacher statement cashbook entries are TOM on the Iran cash account only; any non-TOM statement currency or missing/unknown account/cashbook configuration fails closed with an explicit refusal (`teacher_statement_cashbook_currency_unsupported` / controlled error) and never converts, substitutes currency, or silently skips posting. Existing `FinanceCashAutomationService`/cashbook authority is reused; no new cashbook or accounting ledger is added.
- Tests must prove partial postings (one entry per payment event), reversal/corrected entry, replay/no duplicate, cross-currency refusal, rollback on cashbook failure, and compatibility with existing full-payment/reversal flows.

### 3.4 Schema changes (migration 106 / Schema 69, coordinated after deployed Schema 68)

All schema changes are additive and must use migration number `106_` / Schema `69` in coordination with the single release authority after Schema 68 is deployed/verified:

- Add immutable `finance_statement_versions` (and optionally normalized version line snapshot rows if JSON is not acceptable under existing persistence rules) to preserve exact issued lines/payable/adjustment/currency/derivation digest lineage; retain existing supersession columns/references.
- Extend `finance_statement_events` fields/constraints as needed for safe reference labels (bounded non-secret), allocation/payment identity, effective date, actor, reason, adjustment type/amount/currency/evidence digest, reversal foreign key (`reverses_event_id`) uniqueness rules, idempotent command linkage and per-statement evidence-reference dedupe; extend command result states/views for partial payment/adjustment/reopen/reversal flows.
- Add links/unique constraints from payment/reversal events to their cashbook transaction/source identity (via existing source links or an explicit immutable event link table) so one event posts exactly once.
- Extend `FinanceRule::STATEMENT_STATES/EVENT_TYPES/COMMAND_RESULT_STATES`, `FinanceStatementIntegrity`, `Migrator` schema version/handlers/verifier/ledger, purge classification, God Mode/fixture schema expectations, operator refusal copy and AGENTS §2 contracts. Update `TeacherStatementPaymentService`, `TeacherStatementReversalService`, add a statement lifecycle/amendment service, extend `FinanceStatementRepository`, and update the Finance UI/read services for partial paid/outstanding/credit/adjustment/reopen/reissue presentation.
- Migration rollback: additive tables/columns remain valid if code is rolled back, but schema-changing deploy follows guarded rollback rules; backup/restore is operator-controlled.

### 3.5 Required verification before FIN-014 can merge

- Unit/contract tests: partial payment sequences; underpayment explicit outstanding liability; overpayment explicit credit; duplicate replay/no duplicate cashbook posting; cross-currency refusal; reversal of a wrong payment then corrected entry; paid-statement adjustment vs forbidden destructive reopening; draft recalculation/regeneration; issued-unpaid controlled reopen/amend/reissue preserving immutable prior versions/evidence; reversal of paid moving to issued with outstanding liability; adjustment debit/credit balance identities; audit fields/capability denials; no credit_applied/credit_refunded events.
- Disposable MariaDB/WordPress runtime proof with two-connection locking race, replay, transactional rollback/retry, cashbook posting/reversal consistency, and regression for existing full-payment/reversal/supersession flows.
- Exact-head CI green, independent review of exact head, canonical deployment gates and post-deploy verification; synthetic test data only; no production data mutation.

## 4. Formal progress classification

Progress is classified separately from formal finding closure; no finding is closed by this record.

| Workstream | Implementation | Deployment | Operational verification | Formal finding closure |
| --- | --- | --- | --- | --- |
| FIN-016 / ORP-REM-058 | Effective-dated Student+Teacher (+Course) remuneration agreements delivered by PR #1502 (merged `ae9cccd8ab357bc80c97c1823b09572513044924`, DeepSeek temporary-substitution review attempt 6 APPROVED exact `9610080a`, not GPT-6.2; exact-head CI and main gate `53298816039` green) | Canonical deploy run `53300242757` deploy job SUCCESS applied build `main-ae9cccd8ab35` and Schema 68 / migration `105_remuneration_agreements`; canonical verification record failed due Cloudflare/LiteSpeed edge HTTP 403 smoke response (`database_changed_or_unknown_requires_operator_restore`, auto rollback skipped); maintenance deactivation `53301584815` SUCCESS restored availability | Protected read-only diagnostic `53301360330` SUCCESS: Schema 68 valid, plugin active, build `main-ae9cccd8ab35`, maintenance inactive, finance reads OK with 15 unchanged exceptions, notification cutover OFF, Teacher role 11/11/0, attendance conflicts 0, Cron 49/0; emergency suspension active protecting 30/30 canonical lessons and 12/12 intro confirmations; local confirm smoke PASS; full local primary smoke passes every check except known suspension-gated `/enrol/` course choices; issue #1504 remains OPEN for edge/WAF follow-up | **NO — ORP-FIN-016 OPEN/unwaived**; ORP-REM-058 lifecycle `DEPLOYED_FINDINGS_OPEN_PENDING_OPERATIONAL_VERIFICATION`; Teacher 17 agreement facts, historical corrections and formal closure remain gated on owner evidence and operational/formal acceptance |
| FIN-017 / ORP-REM-059 / ORP-REM-062 | Read-only consolidated Financial management tab delivered by PR #1500 (merged `98f5489d`, review attempt 4 APPROVED exact `aded8064`, not GPT-6.2); accounting-coverage investigation record 71 and linked ORP-REM-062 delivered by PR #1503 (merged `b0eeb9d9`) | Canonical deploy run `53290083931` SUCCESS at Schema 67; production now serves Schema 68 build including the view | Diagnostic `53290879211` SUCCESS; structural/runtime/CI coverage proves currency separation, receipts/refunds/receivables, occurrence-date Teacher earned vs payment-date paid, monthly source labels, explicit `unavailable`/`restricted`/`read_failed` states and read-only GET tab; authenticated desktop/mobile browser acceptance remains pending owner/operator reauth (`login/?reauth=1`) | **NO — ORP-FIN-017 OPEN/unwaived**; ORP-REM-059 lifecycle `DEPLOYED_FINDINGS_OPEN_PENDING_OPERATIONAL_VERIFICATION`; earned tuition revenue, prepaid tuition liabilities and profitability remain explicit `unavailable` states; ORP-REM-062 PROPOSED pending owner accounting policies/evidence |
| FIN-014 / ORP-REM-056 | Technical design completed in §3 (owner-approved business-policy model; no implementation yet) | Not deployed | Not started | **NO — ORP-FIN-014 OPEN/unwaived**; ORP-REM-056 IN_PROGRESS |
| Emergency Continuity | Menu accessibility and public suspension notices delivered by PRs #1501 / #1499; active DZN-BCP-001 suspension remains authoritative | Existing deployment retained without reopening teaching operations | Diagnostic `53301360330`: suspension `BCP-20270102T081730Z-156c6b23` active, 30/30 canonical lessons and 12/12 intro confirmations protected, 0 exemptions, 0 legacy pending, waiting-list 3 entries preserved, 16/16 automation guard markers present, notification cutover OFF; pre-activation reconciliation `exposure_start_not_configured` pending owner actual incident onset UTC | Not closed/released; all holds remain active; pre-activation reconciliation pending owner-supplied `exposure_start_utc` |

Official programme totals remain **81 findings OPEN/unwaived = 49 confirmed / 32 potential; 29 P1 / 44 P2 / 8 P3**, 1 closed (`ORP-CLS-002`), 3 advisories, ATF **1/63**; O-1, freeze, recording containment, notification cutover OFF, report-only pruning and O-6 remain unchanged.

## 5. Owner/operator decisions required

1. **Nima least-privilege access:** supply Nima's numeric WordPress user ID; change baseline role to a non-administrator in **WordPress Users → Edit User** (e.g. `subscriber`, not Teacher/Student portal roles); assign only `statement_disbursement_officer` in **Settings → Roles** (`dzn-delegated-access`) with empty direct grants/denials; verify with protected read-only diagnostic `operator_user_id`.
2. **Teacher 17 agreement evidence:** Student reference, affected Lessons/periods, effective dates, agreed base rate/currency, golden-hour treatment, agreement evidence and capture-vs-defer decision (no speculative corrections).
3. **Finance exception recovery:** authorise the operator recovery workflow for the 15 open `snapshot_missing_for_lesson` exceptions (8 lesson-scoped retry/preview/batch; 7 lesson-less only after clean preview with exact originating batch run; Teacher 17 blocked on item 2) and keep the monthly statement schedule default-off pending explicit controlled activation approval.
4. **Accounting completeness policies:** owner/Finance confirmation of the authoritative policy/evidence for tuition allocation, earned tuition revenue, prepaid tuition liabilities, profitability, discounts/refunds/free sessions/academy-owed replacements, instalments/receivables, emergency suspension/postponed classes, Teacher remuneration/recorded operating expenses, payment fees/reversals, historical corrections/period boundaries, and strict currency separation/no conversion; plus unresolved business-rule decisions Q-10, Q-9 and Q-11. Preserve explicit `unavailable` states until approved.
5. **Emergency Continuity pre-activation reconciliation:** provide the actual incident onset UTC (`YYYY-MM-DDTHH:MM:SSZ`, earlier than suspension activation `2027-01-02 08:17:30 UTC`) as `exposure_start_utc` for the read-only diagnostic so the pre-activation window can be reconciled; do not reopen teaching operations automatically.
6. **Edge/WAF and browser follow-up:** owner/ops review Cloudflare/WAF/edge handling of GitHub runner smoke requests (issue #1504) and complete authenticated Administrator/Finance browser acceptance (desktop/mobile) for the Financial management tab after reauthentication.

No finding is closed by this record; all holds and the emergency suspension remain in place.
