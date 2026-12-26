# DZN-ORP-001 — Financial Policy Decision Brief: Residual Q-1, Q-2, Q-7 and Q-8

**Date:** 2026-12-26
**Status:** **Administrator decisions recorded 2026-12-26 (A-16.1–A-16.4, Option A for Q-1/Q-2/Q-7/Q-8)** in [`38-ADMINISTRATOR-DECISIONS-AND-CONSOLIDATED-OPERATOR-PACKAGE-20261226.md`](38-ADMINISTRATOR-DECISIONS-AND-CONSOLIDATED-OPERATOR-PACKAGE-20261226.md). This brief originally extracted the residual ambiguities recorded in
[`34-FINANCIAL-POLICY-MAPPING-AND-FIN-002-003-IMPLEMENTATION-20261226.md`](34-FINANCIAL-POLICY-MAPPING-AND-FIN-002-003-IMPLEMENTATION-20261226.md) §2 and presented options; the approved decisions below are policy direction only. All findings remain OPEN/unwaived.

## 1. Previously approved financial integrity principles (not reopened here)

The Academy Administrator's 2026-12-26 direction already settled these principles (record `34` §1):

1. Every verified provider payment, refund or chargeback event is durably recorded and traceable; no verified financial fact is discarded only because it arrived out of order.
2. Processing is idempotent; ambiguous outcomes remain visible for reconciliation/administrator resolution; duplicate reimbursement is prohibited; the audit trail is complete.
3. Payment after booking/intro closure never silently reactivates the booking or creates an unintended enrolment/entitlement; it is recorded accurately and produces a visible financial exception. No automatic refund, credit or alternative enrolment is performed without authority.
4. Accepted chargebacks and completed refunds both count toward the refundable captured balance; pending/failed/deferred/reversed facts do not count; refund currency must exactly match the settled obligation currency with no assumed conversion or exchange rate; inconsistent or over-exposed records are escalated.
5. Exact, safe pre-settlement/pre-mapping refund/chargeback evidence is retained and deterministically re-evaluated when settlement/mapping is available, using the existing event/R1/R2 architecture (no duplicate financial subsystem); unsafe or unresolved facts remain visible exceptions and never guess an attribution.
6. No production financial correction, refund, credit or adjustment is performed without applicable authority, audit and (where required) verified backup/export controls.

The questions below are **commercial/operational policy choices** left open by that direction. They do not reopen the integrity principles above.

**Current production evidence (read-only, 2026-12-26):** extended diagnostic run `51915157135` on build `main-8f9d044a2447` recorded no `commercial_payment_evidence` refund/chargeback rows, zero unmatched/deferred/rejected/reversed evidence, zero reconciliation-pending exceptions, zero legacy unmarked accepted chargebacks, empty open commercial exceptions/reconciliation command lists, and a present/valid reconciliation cursor; all financial operational reads returned `ok`. It also observed 7 open `finance_exceptions` with reason `snapshot_missing_for_lesson` (lesson-finance snapshot capture debt, not a refund/chargeback discrepancy; Finance review requested, see [`36`](36-FIN-001-003-CONSOLIDATED-VERIFICATION-AND-PR-1372-RETROSPECTIVE-20261226.md) §5.5). This evidence does not choose or approve any option below.

## 2. Q-1 — Who decides what happens to money paid after booking/intro closure?

**Exact residual ambiguity from record `34` §2:** "Exact authorised role/workflow for each disposition (refund vs credit vs waiver vs alternative enrolment), customer-communication expectations, approval/SLA and treatment per closure scenario (cancel/no-show/expiry/rebook) remain unconfirmed; no automatic disposition is implemented."

**Plain-language example:** A Student pays a $250 instalment after their introductory request was cancelled or marked no-show (or after a delivered-intro continuation was closed). The payment is safely recorded and appears as `payment_after_booking_closure`/`booking_closed_after_payment`, and the booking stays closed. Staff must decide whether to refund the card, hold a credit, waive the charge, or enrol the Student in an alternative class. Today the system provides no single approved workflow/SLA for that decision.

**Options:**

| Option | What it means in practice | Consequences / trade-offs |
|---|---|---|
| **A. Staff-initiated full refund by original payment method, no automatic credit (recommended)** | Finance/Administrator reviews the exception, chooses refund, records reason/note and performs the approved provider refund manually or through a future audited refund action. No account credit unless the Student requests it. | Simple, follows card-scheme expectations, avoids storing/using credit balances, leaves the booking closed. Requires staff action within an agreed SLA and customer communication. |
| **B. Student chooses refund or account credit** | Staff contacts the Student; Student elects refund to original method or credit toward another course. Credit use would need its own expiry/refund/accounting policy. | More flexible for retention but adds customer-contact workflow, credit ledger/expiry/accounting and policy complexity; not currently modelled as a customer credit ledger. |
| **C. Case-by-case waiver or alternative enrolment** | Administrator/Finance may waive the charge or move the payment to an alternative booking/enrolment after review. | Highest flexibility, highest inconsistency/fraud/accounting risk unless a documented approval matrix and reason codes are required. |
| **D. Automatic refund on any closure payment** | System immediately refunds the provider payment when a closed booking receives a late payment. | Fastest customer outcome but requires high-confidence provider refund automation, reversal/failure handling and authority; current direction prohibits automatic refund/credit. |

**Recommended decision (for Administrator approval, not assumed):** Option **A** as the default for all closure scenarios (cancel/no-show/expiry/rebook): staff-initiated refund to the original payment method, no automatic credit/waiver, with an explicit SLA (proposed: decision within 5 business days; urgent duplicate/incorrect charge within 1 business day). Require a reason/note and audit for every disposition; allow credit or alternative enrolment only as a separately approved exception. Also confirm whether the same rule covers all four closure scenarios and who may approve exceptions (proposed: Finance refund-review capability (`dzn_manage_refund_reviews`) or designated Administrator).

## 3. Q-2 — Fees, rounding, instalments, discounts and credit allocation

**Exact residual ambiguity from record `34` §2:** "Fee treatment (Stripe fees/refunds of fees), multi-currency/regional rounding rules, interaction with instalments/discounts/future credit allocation, and whether any post-closure alternative enrolment credit is allowed remain open; technical implementation does not convert currency or auto-credit."

**Plain-language example:** A $250 course is paid in two $125 instalments. Stripe keeps a processing fee; the Student later cancels and asks for a partial refund of $100. The system can only refund the exact paid currency/amount up to the captured exposure. It does not currently decide whether the $100 is gross (Student receives $100) or net of a non-refundable fee, how a discount is attributed across instalments, or how cents are rounded for a future non-AUD currency.

**Options:**

| Option | What it means | Consequences / trade-offs |
|---|---|---|
| **A. Refund gross paid amount; platform absorbs provider fee (recommended)** | Refund up to the exact amount actually paid in minor units; do not deduct Stripe fees unless a separate written fee policy exists. | Predictable Student outcome, simpler reconciliation and dispute handling; platform bears fees. Provider fee/reporting remains in the ledger. |
| **B. Deduct a disclosed non-refundable fee** | Refund gross less a fee defined by policy/region/plan. | Needs explicit disclosure/consent, tax/accounting treatment and refund calculation tests per region; easily becomes a complaint/dispute source. |
| **C. Fee handling decided case-by-case** | Staff decide fee deduction on each refund. | Flexible but inconsistent; requires strong policy/approval and audit. |

**Recommended decisions (for Administrator approval, not assumed):**
- **Fees:** Option A — refund gross paid amount in minor units; platform absorbs provider fees; no automatic fee deduction.
- **Rounding/currency:** calculate only in the obligation/charge currency's minor units; no currency conversion or assumed exchange rate; reject mismatched currency for manual resolution (already approved integrity principle). If a future currency has different minor-unit or rounding rules, require an explicit configured rule before enablement.
- **Instalments:** each paid obligation is refunded only up to its own paid amount; unpaid/future obligations are cancelled/not collected; discounts are applied to the obligation snapshot first, and refunds never exceed the amount actually paid for that obligation.
- **Future credit allocation:** no account-credit ledger or automatic cross-course allocation unless separately designed/approved; any credit is an explicit exception under Q-1.

## 4. Q-7 — Accounting treatment beyond the captured obligation ledger

**Exact residual ambiguity from record `34` §2:** "Finance/accounting treatment of disputes/reversals beyond the captured obligation ledger (fee treatment, customer-account credits, any policy-specific manual disposition) remains an operational/finance decision; no automatic money movement or customer credit is implemented."

**Plain-language example:** A $125 chargeback is accepted (so the refundable balance drops by $125), then later reversed (so eligibility returns). Finance must know how to treat that sequence in the cashbook/management accounts, whether any chargeback fee is passed to the Student, and whether the Student receives an account credit or simply regains the ability to pay/refund. The technical ledger already applies the set-off; it does not make accounting-policy choices.

**Options:**

| Option | What it means | Consequences / trade-offs |
|---|---|---|
| **A. Keep technical set-off only; no customer credit or fee pass-through; finance reconciles externally (recommended)** | System enforces exposure/refund limits; Finance reconciles Stripe/chargeback statements and cashbook separately; no automatic customer-account credit. | Clear separation of technical authority and accounting; minimal new money-movement risk; Finance retains manual reconciliation responsibility. |
| **B. Record chargeback fee/penalty as a Student charge** | Pass provider dispute fee to Student as an invoice/charge. | Requires policy/legal review and payment collection workflow; not currently authorised. |
| **C. Issue customer-account credit on reversal/accepted chargeback** | Add credit to Student account for future purchases. | Needs credit ledger, expiry, tax/accounting and refundability rules; higher complexity and risk. |

**Recommended decision (for Administrator approval, not assumed):** Option **A** — keep the approved technical set-off and restoration rules; do not add automatic customer-account credits or chargeback fee pass-through; Finance remains responsible for reconciling provider statements/cashbook against internal ledgers outside the platform. The read-only diagnostic aggregates expose only counts and allowlisted category labels for triage/visibility; they contain no event identifiers and cannot match individual statement entries or act as a reconciliation or repair tool. If Finance later wants fee pass-through or credits, approve a separate policy + design.

## 5. Q-8 — Operator workflow/SLA for permanently ambiguous or unmapped financial facts

**Exact residual ambiguity from record `34` §2:** "Operator UI/procedure for permanently ambiguous/unmapped facts, manual repair path for unmatched financial evidence if mapping never resolves, and review SLA remain operational decisions; current implementation never guesses an attribution. Intro-obligation pre-payment refunds are deferred (`refund_awaiting_settlement`) and re-evaluated on later verified payment success (record §7); this does not choose Q-1/Q-2 disposition for other closure/fee cases."

**Plain-language example:** Stripe sends a verified refund `re_…` or dispute `dp_…` for an old payment, but no local object mapping points to the right obligation, or a chargeback amount conflicts with the recorded payment. The system preserves the fact as `unmatched`/`rejected`/conflict evidence and shows an open exception; it will not guess. Currently no general manual repair path exists beyond existing success-evidence repair (`34` §5); staff need a documented way to triage/escalate the sanitized exception now, and a future approved workflow to inspect/attach/close it with an audit trail.

**Options:**

| Option | What it means | Consequences / trade-offs |
|---|---|---|
| **A. Guided capability-gated Finance repair workflow + SLA (recommended future scope)** | Finance page shows sanitized financial exceptions; authorised staff can add a verified provider-object mapping or attach an unmatched fact to an obligation with reason/note/audit; no automatic money movement. | Safe, usable and auditable; requires a scoped implementation change, permissions, tests and review. Avoids direct database/CLI manipulation. |
| **B. Interim triage-only operator procedure using existing tools (recommended interim measure)** | Monitor the read-only diagnostic aggregates for backlog/exception categories and escalate for manual Finance review; no general manual repair path or approved CLI command exists for permanently unmapped/conflicting financial facts beyond existing success-evidence repair (`34` §5). Any actual repair requires a separately scoped, authorised corrective implementation with audit; direct DB/CLI edits are not authorised. | Lowest build cost now, but does not resolve permanently unmapped facts; aggregate diagnostics do not identify individual events/amounts; escalations may remain open until Option A or another scoped correction is approved. |
| **C. Leave exceptions indefinitely visible without repair path** | Monitor counts only; manual provider-side/accounting handling outside the platform. | Preserves evidence but leaves student/payment state unresolved and risks backlog; not acceptable for financial completion. |

**Recommended decision (for Administrator approval, not assumed):** Approve Option **A** as a future scoped enhancement (not in this freeze/docs package): a capability-gated Finance "Financial exceptions" view with sanitized evidence details and audited manual mapping/attachment actions (no money movement, no automatic refund), plus an interim Option B procedure limited to monitoring/triage/escalation and SLA until a scoped repair workflow exists. Proposed SLA: initial triage within 1 business day; unresolved ambiguous/unmapped exception escalated to Administrator within 3 business days; conflict/over-exposure review within 1 business day. Confirm who may resolve (proposed: Finance/Administrator role with explicit capability) and whether a second approval is required for over-exposure.

## 6. Decision record template (Administrator)

No option below is approved until the Administrator records the decision (for example in `PROGRAMME-STATUS.md` §7 or a new decision row):

| Question | Administrator decision | Date | Scope/notes |
|---|---|---|---|
| Q-1 closure disposition/role/SLA | **APPROVED Option A (A-16.1)** | 2026-12-26 | Staff-initiated full refund to original payment method as default for verified closure payments; no automatic reactivation/alternative enrolment/credit/waiver; authorised refund decision, reason/note, audit & financial evidence; SLA 5 business days (1 business day duplicate/incorrect charge); exceptions separately approved. Implemented operational policy in record `38` §1; technical safeguards remain and findings OPEN. |
| Q-2 fees/rounding/instalments/credit | **APPROVED Option A (A-16.2)** | 2026-12-26 | Gross paid-amount refunds in original obligation currency/integer minor units; platform absorbs provider fees; count discounts/completed refunds/accepted chargebacks/previously reimbursed; refund each paid instalment only within remaining refundable amount; cancel unpaid future instalments where refund terminates enrolment; no currency conversion/cross-course allocation/customer-credit ledger; future currency rules require explicit configuration. |
| Q-7 accounting/fee/credit treatment | **APPROVED Option A (A-16.3)** | 2026-12-26 | Technical set-off in existing authoritative ledger; no customer-credit ledger or chargeback-fee pass-through; Finance owns external provider statement/cashbook reconciliation; diagnostic aggregates triage-only. |
| Q-8 operator workflow/SLA | **APPROVED Option A with safeguards (A-16.4)** | 2026-12-26 | Narrow capability-gated corrective Finance workflow reusing existing reconciliation/financial authority; sanitized evidence, explicit mapping, validation, idempotency, complete audit; no money movement; secondary independent authorisation for mappings that may alter refundable balances/entitlements/obligations, single authority for purely informational corrections; SLAs triage 1 business day, escalation 3 business days, conflict/over-exposure 1 business day; scoped ORP corrective exception not general accounting platform; maintain triage-only monitoring until implemented. |

Q-1/Q-2/Q-7/Q-8 decisions are recorded; existing technical safeguards and visible-exception/no-auto-refund behavior remain in force. Q-3/Q-4/Q-5/Q-6 remain open. Findings remain OPEN/unwaived.
