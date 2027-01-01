# 62 — Owner Action Report: Reschedule Actor Provisioning and Finance/Attendance Decisions (2027-01-01)

**For:** Hamed — Programme Owner
**Authority:** DZN-ORP-001; AGENTS.md v3.2
**No secrets are requested or included here. AI sessions must not dispatch operator-only workflows or handle attestation tokens.**

**Revision-status notice (2027-01-01, see record 63):** the expected revision shown in §A is historical (report time). Current verified production is build `main-2073f5105d11` (SHA `2073f5105d11282c9281457fabe8f74adaf925e8`) and current `main` is `1d2b89973ecb885a238025a6418539714ba2408c`; re-establish exact current-main/deployed alignment under governance before any later authorised dispatch. All operator and owner decision items in this report remain open.

## A. Operator-only reschedule actor provisioning (PR #1468)

Before executing, verify that the target SHA is still current authorised `main` and deployed production:
- Expected current `main`/deployed revision at report time: `d5e6521fe2bfda9678074eecb226738e7f31da25` → build `main-d5e6521fe2bf`.
- If `main` or production has advanced, re-establish revision alignment under governance and use the then-current exact `main` SHA; do not dispatch against stale authority.
- Workflow: https://github.com/Mr-M13/delnavazan/actions/workflows/provision-production-reschedule-actors.yml
- Branch: `main`
- Inputs:
  - `commit_sha`: `d5e6521fe2bfda9678074eecb226738e7f31da25` (or current exact main SHA after alignment)
  - `confirm`: `PROVISION_RESCHEDULE_ACTORS`
- Run from the protected `production` environment. The workflow obtains the protected attestation secret internally; do not paste, share or record any token. If GitHub refuses the run, confirm your account has access to the protected environment rather than weakening protections.
- After authorised execution, run the protected read-only production release diagnostic (`diagnose-production-release.yml`, from `main`, exact current main SHA). Verify: build/schema/maintenance, all three actors least-privilege (schedule-only, lesson+schedule, provider-integration-only; no `manage_options`), actor guards, canonical capabilities, reschedule acceptance readiness, no unexpected account/role/option changes. ORP-SEC-013 stays OPEN until verification and closure criteria are satisfied.

## B. Finance reconciliation backlog and monthly statement schedule

Revalidated production evidence (diagnostic `53091151072`, build `main-d5e6521fe2bf`): 15 open blocking `snapshot_missing_for_lesson` exceptions; exact list in record `61` §3. Batch runs 11/12 for Persian month `1405-09` failed all 8 teachers because legacy completed introductory Lessons (completed before the 2026-12-28 legacy-capture fix) have no Finance snapshot.

Recommended safe sequence (operator-only; AI does not execute writes):
1. In **Finance → Finance reconciliation**, review open exceptions and their grouped teacher/period context. Use **Retry snapshot capture** only on open lesson-scoped `snapshot_missing_for_lesson` exceptions not attached to a Statement; never use Resolve without repair to hide missing evidence. Some teachers have more than one missing legacy introductory Lesson, so re-run the month preview/batch after each successful capture and repeat for any newly surfaced lesson-scoped exception.
2. After all missing Lessons capture successfully, re-run the Persian-month `1405-09` preview/batch in **Finance → Teacher payments** and confirm drafts are generated without snapshot/payability blockers.
3. Resolve the seven lesson-less exceptions (`FINEX000012`–`FINEX000018`) only through the authorized evidence rule (completed statement batch run plus fresh per-Teacher/per-period preview with zero missing facts; `FinanceReconciliationService` revalidates live). Keep ambiguous cases open and record their evidence.
4. **Decision needed:** whether to enable the default-off Persian-month draft-only schedule (`Finance → Teacher payments → Persian-month draft-only schedule`) after the backlog clears. It never issues or emails statements automatically; enabling records the acting operator as scheduler actor. Confirm who should hold `dzn_manage_finance_statements`/`dzn_manage_view` capabilities for that action.

## C. Business decisions / scope approvals requested

1. **Teacher statement partial payments and amendments (ORP-FIN-014 / ORP-REM-056):** approve a scoped design for actual amount paid, payment date/reference, partial payment, remaining balance, payment discrepancy visibility, authorised corrections/adjustments and controlled amendment/reopening of draft/issued/unpaid/paid statements, preserving append-only payment evidence and audit history. Confirm whether a paid statement amendment must always use reversal + replacement or also a controlled adjustment instrument; confirm currencies and rounding rules.
2. **Legacy Student–Teacher remuneration agreement (ORP-FIN-016 / ORP-REM-058):** provide the affected Student reference, Teacher ID 17’s affected Lessons/statement period(s), the historical agreed base amount/currency and bonus treatment, and source agreement evidence. Approve (or reject) the smallest safe proposal for an effective-dated, audited Student+Teacher (+Course) remuneration exception that can suppress the golden-hour bonus and/or set the agreed base without any blanket teacher-wide exclusion or rewrite of historical payments.
3. **Attendance correction capabilities and financial propagation (ORP-CLS-008 / ORP-REM-061):** confirm the approved outcome vocabulary for the owner-requested “Cancelled” scenario (map to existing `teacher_non_delivery`/academy non-delivery or add a distinct controlled cancellation outcome), whether academy-owed occurrences may issue replacement Lessons directly and how, and approve the controlled workflow to supersede issued statements or reverse paid statements with explicit financial consequences and audit history. Also confirm visibility needs on completed introductory, Student history, Teacher history and statement lesson details.
4. **Financial management view and Nima permissions (ORP-FIN-017 / ORP-REM-059 and ORP-SEC-014 / ORP-REM-060):** approve a tightly scoped financial management view defining authoritative sources and accounting distinctions (cash collected by currency, receivables, earned revenue, prepaid tuition, teacher liabilities/payments/balances, refunds/fees, operating expenses, monthly performance, reconciliation status) without cross-currency summation or unverified profitability; approve a dedicated least-privilege teacher-statement disbursement capability for Nima instead of granting broad `dzn_manage_payment_execution`; audit Nima’s actual current WordPress/delegated role assignments and report effective capabilities.
5. **Finance reconciliation interface (ORP-FIN-015 / ORP-REM-057):** no new authority requested; corrective presentation/workflow work proceeds within existing Finance rules, including plain-language grouped rows and removing routine dependence on WP-CLI. Confirm any wording/business-priority preferences.

## D. Existing urgent operational verification after prerequisites

- **ORP-ENR-010 (rescheduling):** after A completes, run a real synthetic/operator-approved acceptance scenario covering Teacher proposal, Student notification delivery, visible Student acceptance, expiry/supersession/retry refusal, calendar sync and attendance/finance implications. Deployment + actor provisioning alone is not closure.
- **ORP-SEC-012 (Teacher role downgrade):** provide sanitized operator/host evidence for password reset/account recovery, profile updates, auth sync, effective capabilities, active Teacher account consistency, suspension/revocation and drift detection/recovery. Source controls are deployed but exact cause remains unconfirmed and native role-edit audit is unavailable.
- **Other preserved owner items:** O-2 evidence, ATF-031 direct-Term automation, ORP-INFRA-007/O-5 hosting network logs, staging readiness, O-6/ORP-DEP-003 isolated restore with measured RTO/RPO, and outstanding formal acceptance tests remain open. Automated remote backup pruning stays disabled/report-only; recording containment and notification cutover remain OFF; O-1 hold remains active.
