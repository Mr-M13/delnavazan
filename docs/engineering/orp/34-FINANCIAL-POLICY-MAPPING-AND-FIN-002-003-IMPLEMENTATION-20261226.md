# DZN-ORP-001 — 2026-12-26 Financial Policy Direction, Q-Mapping and ORP-FIN-002/003 Remediation Record

**Status:** records the Academy Administrator's 2026-12-26 financial policy direction and the
controlled technical remediation implemented for `ORP-FIN-002` and `ORP-FIN-003` on branch
`fix/orp-fin-002-003-financial-reconciliation-20261226` (baseline `origin/main` `799d78d1`).
On 2026-12-26 the remediation merged through PR #1372 (reviewed head `4c065f2a4b7839fefdbf15d6bbe066ae6ee48b72`,
merge `6e25a02ce8e9e03e6ccd8fd30225e52c041a589c`) and deployed through canonical Deploy production run
`51897244844` (build `main-6e25a02ce8e9`, schema 66 unchanged, `db_compatibility=unchanged`, primary
smoke `RESULT: PASS`, maintenance inactive; read-only diagnostic run `51897579079` confirmed build,
schema, maintenance and recording containment). Independent review: primary GPT-6.2 Sol cycles 1–12
returned `BLOCKED`/`CHANGES_REQUIRED`; cycle 13 on the final head failed with `ChatGPT usage limit
reached` (no usable GPT verdict; not approval); the Administrator-authorised temporary DeepSeek
independent-session review (`deepseek/deepseek-flash#max`, child `ses_d4f6ba04affeM27I1kI2lunlnc`)
returned **APPROVED** exact `4c065f2a4b7839fefdbf15d6bbe066ae6ee48b72`, labelled **DeepSeek
independent-session review (temporary substitution)** and never GPT-6.2 Sol approval. This record
does **not** close, waive or downgrade any finding. All findings remain **OPEN/unwaived** pending
formal/cross-model verification. Freeze remains ACTIVE; no direct production database/config write,
secret read, direct production shell or branch-protection bypass was performed.

## 1. Administrator direction (2026-12-26)

1. **General financial event integrity:** every verified financial provider event must be durably
   recorded and traceable; no verified payment, refund or chargeback may be discarded solely for
   arriving out of sequence. Processing is idempotent, ambiguous outcomes remain visible for
   reconciliation/administrator resolution, no duplicate reimbursement is allowed, and the audit
   trail must be complete.
2. **Payments after booking closure:** record the payment accurately, never reactivate the booking or
   create an unintended enrolment, and create a visible financial exception requiring resolution.
   Refund, credit or alternative enrolment requires an authorised decision consistent with policy;
   no automatic refunds or credits.
3. **`ORP-FIN-002` remediation approved as priority:** retain verified refund/chargeback evidence
   before mapping/settlement, deterministically re-evaluate when the relationship is available,
   retain a visible unresolved exception when automatic reconciliation is unsafe or unsuccessful,
   extend the existing event/reconciliation architecture (no duplicate subsystem), with tests for
   refund before settlement, chargeback before settlement, delayed payment mapping, duplicate and
   reordered events, concurrent settlement/refund, worker interruption/retry, permanent mapping
   failure, audit evidence preservation and duplicate-consequence prevention.
4. **`ORP-FIN-003` direction approved:** accepted chargebacks and completed refunds both count toward
   the remaining refundable amount; prevent duplicate reimbursement; distinguish pending disputes,
   accepted chargebacks, reversed disputes, partial refunds and failed refunds by authoritative
   state; validate refund currency against the settled obligation with no silent conversion or
   assumed exchange rate; escalate inconsistent or ambiguous records; verify calculations against
   the existing ledger and Stripe lifecycle before implementation.
5. **Parallel operational verification requested:** prepare/execute authorised operator provisioning
   for both Meet attendance actors (`ORP-CLS-001`) and subsequent verification; authorised read-only
   production `093` drift diagnostic (`ORP-DATA-001`); host/Raspberry Pi/service inventory evidence
   (`ORP-INFRA-002/003`); establish a production-representative isolated test environment and prepare
   an authorised isolated backup-restoration rehearsal. No production mutation is authorised for
   this session.
6. **Independent review:** check whether GPT-6.2 reviewer access has returned; if available restore
   it as primary reviewer and begin risk-based consolidated cross-model review prioritising
   financial integrity, security, recording consent, transactional notification administration and
   deployment recovery, reusing existing evidence. If unavailable, the documented temporary DeepSeek
   independent-session substitution remains in force and is never presented as GPT-6.2 approval.

## 2. Q-1 / Q-2 / Q-7 / Q-8 mapping (against exact recorded questions)

The exact questions remain in `04-BUSINESS-RULES.md` §8. The direction above answers them only to
the extent stated; residual items below are **escalated, not assumed approved**.

| Question (exact wording retained in `04-BUSINESS-RULES.md`) | Disposition under 2026-12-26 direction | Residual ambiguity / escalation |
|---|---|---|
| **Q-1** — "Exact policy for a payment that arrives after booking/intro closure (auto-refund, credit, manual review, waiver) in each scenario." | **Policy direction received, not the full per-scenario matrix.** Payments after closure must be recorded accurately, never reactivate the booking or create entitlement, and produce a visible financial exception. Refund/credit/alternative enrolment requires an authorised decision consistent with policy; automatic refund/credit is prohibited. This aligns with deployed `ORP-FIN-001` containment (`payment_after_booking_closure` / `booking_closed_after_payment` exceptions). | Exact authorised role/workflow for each disposition (refund vs credit vs waiver vs alternative enrolment), customer-communication expectations, approval/SLA and treatment per closure scenario (cancel/no-show/expiry/rebook) remain unconfirmed; no automatic disposition is implemented. |
| **Q-2** — "Refund rules for partial payments, instalments, discounts and fees; rounding/currency rules per region." | **Partially answered.** Completed/partial refunds count once; pending and failed refunds are distinguished and excluded until succeeded; refund currency must exactly equal the settled obligation currency; mismatched currency is rejected and preserved with a visible exception (no conversion/assumed rate); inconsistent/over-exposure records are escalated. Partial refunds are accepted up to remaining exposure and accumulate once per provider refund reference. | Fee treatment (Stripe fees/refunds of fees), multi-currency/regional rounding rules, interaction with instalments/discounts/future credit allocation, and whether any post-closure alternative enrolment credit is allowed remain open; technical implementation does not convert currency or auto-credit. |
| **Q-7** — "Whether accepted chargebacks reduce the refundable captured balance or are handled as a separate manual finance decision (and how chargeback + refund totals reconcile)." | **Answered for technical balance set-off.** Accepted chargebacks and completed refunds both reduce remaining refundable exposure; pending disputes are not counted; reversed disputes restore the balance via evidence state `reversed`; rejected/failed/deferred facts never count; manual refunds, refund assessment and operator remaining-balance reads use the combined exposure; over-exposure facts are preserved/rejected with a visible exception. | Finance/accounting treatment of disputes/reversals beyond the captured obligation ledger (fee treatment, customer-account credits, any policy-specific manual disposition) remains an operational/finance decision; no automatic money movement or customer credit is implemented. |
| **Q-8** — "Whether verified pre-settlement refund/chargeback evidence is re-evaluated/applied automatically after later settlement or held as an open finance exception for manual resolution (without choosing Q-1/Q-2)." | **Answered for exact, safe automatic re-evaluation.** Verified refund/chargeback facts are retained as `deferred` evidence before settlement or `unmatched` evidence before mapping; when the exact relationship and settlement are available they are deterministically re-evaluated into accepted/rejected evidence and exactly one routed review case (no automatic refund/credit money movement). When attribution/mapping/settlement is ambiguous, absent, inconsistent or automatic reconciliation fails, the fact remains preserved with a visible unresolved exception and pending/refused decision state for retry/operator review. | Operator UI/procedure for permanently ambiguous/unmapped facts, manual repair path for unmatched financial evidence if mapping never resolves, and review SLA remain operational decisions; current implementation never guesses an attribution. Intro-obligation pre-payment refunds are deferred (`refund_awaiting_settlement`) and re-evaluated on later verified payment success (record §7); this does not choose Q-1/Q-2 disposition for other closure/fee cases. |

## 3. ORP-FIN-002 implementation (existing event/reconciliation architecture)

No schema migration was added; existing payment-event, commercial-evidence, exception, command and
refund-review tables are extended through controlled vocabulary and deterministic lifecycle
reconciliation.

- **Provider lifecycle translation (`StripeEventTranslator`)**: refund statuses map to
  `refund_recorded` (succeeded/legacy), `refund_pending` (pending/requires_action/processing) or
  `refund_failed` (failed/canceled); dispute statuses map to `chargeback_pending`
  (needs_response/under_review/warning states), `chargeback_recorded` (`lost`, accepted) or
  `chargeback_reversed` (`won`/`warning_closed`). Per-refund `re_…` and per-dispute `dp_…`
  evidence identity is preserved.
- **Durable lifecycle decisions**: `PaymentExecutionRule` adds the new event types, decision state
  `observed` (non-prunable), reasons `evidence_deferred`, `evidence_reconciled`, `evidence_rejected`
  and lifecycle reasons, and R2 reasons `financial_evidence_deferred` / `financial_evidence_rejected`.
  Pending/failed refunds, pending disputes and reversed disputes produce durable `observed` decisions
  (and visible exceptions for failed refunds/pending disputes/reversed disputes) without money
  consequence. Retention continues to prune only `refused`/`ignored` unlinked plumbing.
- **Retain before mapping/settlement**: verified refund/chargeback events whose object mapping is
  absent are submitted unattributed to R1 with digest-only related provider-object digests stored in
  the existing unmatched exception `safe_detail`; they are preserved as `unmatched` evidence with a
  visible exception and an owed `evidence_deferred` pending decision. If the canonical obligation is
  known but settlement is absent, R1 preserves `deferred` evidence (`reason_code=awaiting_settlement`)
  with a visible exception and the same pending decision. Neither state is counted in the refundable
  balance or opens a premature review case.
- **Deterministic re-evaluation**: a post-commit settlement seam
  (`dzn_phase_2a2r1_after_settlement_commit`, `DeferredFinancialReconciliationHook`) invokes
  `PaymentEventIntakeService::reconcileDeferredFinancialEvidence($obligationId)`. It reconciles
  obligation-linked deferred evidence and unmatched evidence whose digest-only related objects now
  resolve to exactly that obligation (never ambiguous/wrong obligation; active mappings only), under
  the Student commercial account-root lock and deterministic idempotent reconciliation commands.
  Redelivery/drain of the retained refund/chargeback event also re-enters the same R1 reconciliation
  path, so an interrupted hook/worker recovers without duplicate evidence or review cases. Pending
  deferred decisions are completed under the existing per-event decision claim (`evidence_reconciled`
  or `evidence_rejected`). The same matched related-object logic rejects a settlement of an unrelated
  obligation from absorbing unmatched evidence.
- **Visible unresolved outcomes**: over-refund, over-chargeback, currency mismatch, missing
  amount/currency, reversal-before-acceptance and mixed/unmapped facts remain preserved evidence rows
  with controlled exception reasons (`refund_exceeds_settlement`, `chargeback_exceeds_settlement`,
  `currency_mismatch`, `financial_evidence_amount_required`, `chargeback_reversed`,
  `unmatched_payment_evidence`, `refund_failed`, `chargeback_pending`, `chargeback_reversed`,
  `financial_reconciliation_pending`). Rejected evidence keeps its provider reference/amount/currency
  facts; no raw payload, raw provider reference or credential is stored.
- **Chargeback lifecycle state**: accepted chargeback evidence is `accepted`; an authoritative
  reversal transitions the same evidence row to `reversed` with reason `chargeback_reversed`
  (provider facts/history preserved; original review case remains auditable; the reversal exception
  and decision record the event). A reversal arriving before acceptance records the reversal marker
  exception so a later out-of-order acceptance is preserved as rejected `chargeback_reversed`, never
  re-consuming the balance. Dispute fact mismatch leaves a visible conflict exception without
  releasing exposure.
- **Audit/tests**: commercial evidence/reconciliation commands, exception rows, review cases and
  append-only event/decision rows preserve the trail. Added/updated proof:
  `finance-refund-batch-contract.php` (lifecycle translation, policy chargeback/currency/over-
  exposure pure cases), `stripe-live-mode-unit.php` (status mapping), `phase-2a2t-contract.php`
  (controlled vocabulary/reconciliation seam), `stripe-checkout-test-mode-e2e-runtime.php` (signed
  webhook scenarios: refund/chargeback before settlement, duplicate/reordered, delayed mapping,
  unrelated permanent failure, reversal, pending/failed refund lifecycle, interruption/retry,
  currency mismatch, over-exposure, manual-refund refusal and duplicate-consequence prevention),
  and `run-finance-refund-concurrency.sh` with
  `finance-financial-reconciliation-concurrency-*.php` (two-process settlement-vs-refund and
  refund-vs-chargeback over-exposure races).

## 4. ORP-FIN-003 implementation

- `RefundEvidencePolicy::assess()` now accounts for accepted chargebacks plus incoming exposure,
  validates exact currency equality without conversion, distinguishes `refund_exceeds_settlement`
  vs `chargeback_exceeds_settlement` and exposes `accepted_chargeback_minor`, `chargeback_minor`,
  `consumed_minor`, `remaining_minor`, `over_refund_minor` (backward-compatible three-argument form
  retained).
- `CommercialPaymentRepository` adds accepted chargeback total; `CommercialPaymentService` uses both
  accepted refund and accepted chargeback totals for refunds and chargebacks, rejects currency
  mismatches and missing amounts before acceptance, preserves evidence/exceptions, and uses the same
  policy on deferred reconciliation. Pending/failed/deferred/reversed/rejected facts never count.
- `ManualRefundService::refundBalance()` consumes completed refunds plus accepted chargebacks and
  reservations (`chargebackMinor`, `consumedMinor`, remaining and non-floored over-exposure);
  reservation creation uses the same combined exposure, so a manual refund cannot duplicate an
  accepted chargeback. `FinanceAdminReadService` remaining-balance reads and the refund workspace
  show chargeback exposure consistently; `StripeRefundAssessmentService` inherits the same balance.
- `RefundReviewReadService` accepts a `reversed` chargeback evidence state for its existing review
  case while preserving integrity checks; review cases never auto-resolve/resolve an academic
  consequence.
- Tests: `finance-refund-batch-contract.php` (chargeback set-off, exact remaining, over-refund
  refusal after chargeback, over-chargeback reason, currency mismatch without conversion, balance
  formula contract), runtime E2E scenarios above (manual refund blocked above remaining after
  chargeback; reversed dispute restores balance; partial/pending/failed refund behavior; currency),
  plus concurrency race (refund vs chargeback over-exposure leaves one accepted).

## 5. Residual risks and escalation (not waived)

- All findings remain OPEN/unwaived until exact-head CI and independent review (and formal/cross-model
  verification) complete.
- Q-1/Q-2/Q-7/Q-8 residual policy points in §2 require Administrator confirmation; this implementation
  does not choose auto-refund/credit/waiver or fee/rounding/accounting policy.
- Pre-payment refunds on the separate introductory-payment obligation path are retained in
  deferred/visible-exception state (`refund_awaiting_settlement`) and re-evaluated on a later
  verified payment success, consistent with §7; commercial payment obligations use the same
  deterministic re-evaluation architecture.
- Permanent ambiguous/unmapped financial evidence remains visible with an open exception; an
  operator-guided manual repair workflow for financial unmatched evidence (beyond existing success
  evidence repair) is not yet provided.
- Local verification is native PHP 8.3 only; MariaDB/WordPress runtime/concurrency suites run in CI
  and are authoritative. No production redeploy is implied by this record.

## 6. Outstanding operational verification requests (operator/administrator; not executed here)

All items below are **prepared requests only**; no session direct production access, secret read,
database write or workflow dispatch was performed.

1. **ORP-CLS-001 actor provisioning/verification (operator):** using the approved administrator
   procedure, provision both Meet attendance actors with
   `wp dzn-meet provision_attendance_actor --user=<administrator_id>`, then record sanitized
   read-only `wp dzn-meet status` / Settings → Integrations actor state and pending count (provider
   evidence actor and canonical settlement actor active, settlement pending count). No secret values
   and no booking/attendance mutation beyond the authorised provisioning command.
2. **ORP-DATA-001 read-only 093 drift diagnostic (operator/read-only):** capture sanitized read-only
   schema option (`dzn_platform_schema_version`), completed-migration markers (including
   `093_teacher_principal_role_backfill`), required migration/verifier presence and any 093-related
   projection/verifier drift, without running migrations or bootstrap writes; use the approved
   read-only release/operator path only. Record schema 66 and 093 marker/drift facts in a follow-up
   evidence note.
3. **ORP-INFRA-002/003 host/Pi/service inventory (operator/WP-M1):** collect the sanitized
   WP-M1 §3.2 checklist: recorder-router service installation/enablement/listening state,
   `delnavazan-playback`/`delnavazan-recorder`/Pi unit states, forced-command/root/marker/mount
   summary (no keys/authorized_keys contents), PostgreSQL/worker/service inventory, and live loopback
   router endpoint evidence; no restarts/edits.
4. **Production-representative isolated environment and restore rehearsal:** requires separate
   Administrator approval/resourcing for an isolated environment with synthetic/anonymised data,
   isolation gate, outbound disabled/provider doubles, and an operator-only restore rehearsal with
   measured RPO/RTO and destruction of copies; not executed by this session.

## 7. Independent review cycle 2 corrections (primary GPT-6.2 reviewer)

The primary `reviewer` subagent returned a substantive `CHANGES_REQUIRED` verdict on
`a0ed0f6910216388f9352409e9919c64e07dd00f` (child `ses_d5078288effe2B7JFJa76tuDS5`; cycle 1 was
`BLOCKED` only for missing reviewer configuration hashes in the preflight, supplied in cycle 2).
Corrections applied before the next exact-head review:

1. **Attribution safety:** unmatched financial evidence now records the verified
   `provider_account_id`, digest-only metadata obligation constraint and transition time in the
   existing exception `safe_detail` (deferred refund/chargeback facts also retain the obligation
   id/digest, account and transition metadata); recovery/acceptance scopes active mapping lookup to
   that exact verified provider account, re-validates account provider/mode (and digest when
   present), metadata constraints and mapping attribution inside the locked write transaction
   (`CommercialPaymentService::verifyRetainedAttribution`), requires deferred rows to keep their
   recorded obligation, and never attaches foreign-account or conflicting metadata facts (visible
   unmatched/conflict exception remains).
2. **Over-exposure:** verified refund/chargeback money beyond the settled amount is preserved in full
   as accepted evidence with its controlled over-exposure reason (`refund_exceeds_settlement` /
   `chargeback_exceeds_settlement`), counted in consumed exposure, leaving remaining refundable
   amount `0`, non-zero over-exposure and a visible exception; manual refunds/assessment and the
   Finance refund workspace refuse further reimbursement. The concurrency and signed-webhook tests
   assert this.
3. **Dispute ordering/serialization:** all chargeback/refund acceptance and reversal operations take
   a named provider-reference lifecycle lock before any transaction/account-root lock; reversal runs
   inside the fenced `decisionWorkUnit`; command replay validates payload/domain/operation; reversal
   markers retain account, amount, currency and provider event transition time and validate later
   contradictory/out-of-order events; accepted chargebacks carry a controlled authoritative marker;
   the reversal ordering test now uses earlier lost vs later won provider timestamps.
4. **Durable recovery:** provider-object mapping link (`link`/`linkVerifiedEvent`) fires the
   post-commit mapping hook that reconciles the mapped obligation; settlement/evidence replay also
   triggers reconciliation; the existing Finance maintenance hook runs a worker-principal recovery
   sweep over deferred, pending-decision and mapped-unmatched evidence (all pages, not only the
   oldest 500). The interruption test now recovers through the maintenance sweep without webhook
   redelivery; delayed mapping after settlement is reconciled when the mapping arrives.
5. **Verified-fact retention and intro scope:** financial intake catches invalid/unsupported
   amount/currency before evidence insertion and records a non-prunable `observed`
   `financial_evidence_unresolvable` decision plus visible exception with safe provider facts (no
   discard/pruning); intro pre-payment refunds are retained as deferred and reconciled once on later
   verified payment; accepted intro chargebacks/reversals count toward the intro refundable cap;
   legacy accepted chargeback rows without the authoritative marker are exposed as unresolved
   blocking exposure (including the Finance refund workspace/assessment and a proactive maintenance
   exception), block manual refunds pending finance review regardless of arithmetic remainder, and
   are never silently trusted; translator no longer treats an absent refund status as success
   (durable `refund_pending`); exact redelivery of pre-lifecycle dispute and non-succeeded refund
   events preserves immutable fact identity via legacy normalized-type equivalence.
6. **Governance/tests:** `AGENTS.md` §2 records the Finance runtime reconciliation concurrency races
   (same commit; controls changed recorded in the PR); runtime currency assertion corrected to
   canonical `USD`; new signed-webhook assertions cover foreign-account exclusion, delayed mapping
   after settlement, maintenance recovery, over-exposure manual-refund refusal, legacy chargeback
   rows, out-of-order reversal timestamps and unresolvable/incomplete financial events preserved as
   non-prunable observed decisions plus visible exceptions; each E2E scenario uses a distinct
   synthetic source/course product and the reconciliation concurrency fixture takes fresh sources
   after the manual-refund concurrency fixture with distinct lesson anchor sequences (so the shared Teacher's earlier past-slot schedule cannot collide), while the foreign-account fixture is suspended so readiness still observes exactly one active Stripe test account; `intro-payment-unit.php` covers deferred intro
   refunds and chargeback cap.

All findings remain OPEN/unwaived pending exact-head CI, independent review, merge/deploy and formal
verification.

## 8. Independent review cycle 4 corrections (primary GPT-6.2 reviewer)

Cycle 3 returned `BLOCKED` only for an incomplete special-file scan predicate (corrected preflight now
uses `! -type f ! -type d ! -type l` in addition to the p/s/b/c and symlink scans, all exit 0 with
empty stdout/stderr). Cycle 4 returned `CHANGES_REQUIRED` on `2f28dd92`; corrections applied before
the next exact-head review:

1. **Mapping before settlement converges:** when unmatched evidence (no obligation metadata) is
   attributed through a mapping before settlement, the deferred exception is created from the
   resolved obligation id/digest plus retained account/transition facts (`CommercialPaymentService::
   recordFinancialEvidenceException`/`metadataDetailJson`), so the deferred-state verification on
   later settlement succeeds. Signed E2E scenario I covers mapping-before-settlement without
   redelivery.
2. **Intro chargeback exposure is per dispute:** intro chargeback lifecycle events retain the
   validated `dp_…` dispute identity in a deterministic prefix of the existing event digest and
   transition time in the existing occurrence column (no schema change); intake passes
   `provider_transition_at`. Wrong-currency, wrong-amount, malformed or mismatched dispute
   transitions are rejected and recorded as visible operational exceptions; exposure is computed
   from the latest accepted transition per dispute, so duplicate loss/reversal deliveries cannot
   double count or erase another dispute's exposure. `intro-payment-unit.php` adds duplicate-loss,
   duplicate-reversal across two disputes, wrong-currency and wrong-amount reversal coverage.
3. **Manual refund consumption revalidation:** staff-recorded manual refund evidence never uses the
   verified-external-money over-exposure acceptance path. If a concurrent chargeback/refund consumes
   the reserved balance before evidence ingestion, the evidence is preserved as rejected with the
   controlled over-exposure reason, the reservation transitions to `evidence_failed`, no review case
   opens, and the operator receives `manual_refund_over_refund_detected`; unresolved legacy
   chargeback exposure similarly fails closed. A post-reservation seam supports deterministic E2E
   interleaving (scenario J).
4. **Missing first decision recovery:** financial R1 intake retains the verified event uid in
   exception safe_detail (digest-safe metadata). A bounded maintenance scan over verified events
   with no non-conflict decision recovers the event-to-evidence link and publishes the owed
   `evidence_deferred` decision (or ledger-final reconciled/refused decision), using the existing
   decision-claim authority. E2E scenario K forces loss after R1 commit before the decision append
   and proves recovery plus later settlement completion.
5. **Bounded maintenance and callback work:** settlement/mapping callbacks query only pending,
   deferred and mapping-scoped unmatched evidence for the target obligation (never the global
   backlog); maintenance uses fixed-size pages and durable cursors (option
   `dzn_financial_reconciliation_cursors`) across legacy chargebacks, orphan events, deferred
   obligations, pending evidence and unmatched evidence, and pending queries only consider each
   event's latest non-conflict decision. E2E scenario L inserts 510 permanent unmatched rows and
   proves bounded cursor progress reaches a later mapped refund.
6. **Legacy chargeback resolution:** a later verified lost-dispute event whose immutable provider
   facts match a quarantined pre-lifecycle accepted chargeback writes the authoritative accepted
   marker, resolves the legacy unresolved exception with an audit note, leaves the normal
   accepted-chargeback exception/review visible and counts as authoritative exposure. E2E scenario M
   covers resolution after proactive legacy exception surfacing.

All 372 PR `PHP source contracts` commands passed locally at this head on native PHP 8.3.35 plus
lint/method-call checks; exact-head CI/runtime suites and the next independent review remain required
before merge. All findings remain OPEN/unwaived pending exact-head verification, review, merge/deploy
and formal/cross-model verification.

## 9. Independent review cycle 5 corrections (primary GPT-6.2 reviewer)

Cycle 5 returned `CHANGES_REQUIRED` on `e4c8c3bf` with four findings; this correction round addresses
them before the next exact-head review:
1. **Account digest domain:** recovery compares the commercial evidence account digest only within
   its own verified domain by resolving the account's canonical reference and hashing it with
   `CommercialIdempotency::evidence`, never against the payment-execution reference digest column.
   Signed E2E scenarios C and I now carry an explicit correct `provider_account_reference` across
   both delayed ordering paths (settlement-before-mapping and mapping-before-settlement).
2. **Intro dispute ordering:** prior amount/currency validation ignores rejected observations;
   exposure is grouped per dispute by provider timestamp, and same-timestamp contradictory terminal
   states conservatively retain recorded-loss exposure regardless of delivery order while recording
   a visible `intro_payment_state_conflict` exception. Unit tests cover rejected wrong-currency
   reversal before valid loss and same-timestamp contradictions in both orders; signed E2E intro
   dispute cases cover the same paths through the webhook/intake boundary.
3. **Legacy promotion proof:** verified loss promotion now persists the verified provider account id,
   transition time and event uid in the existing accepted-chargeback exception audit record (even
   when an older deduplicated exception lacks proof), so reversal account/time ordering applies
   identically to promoted and new rows; signed E2E M now sends an older `won` reversal after
   promotion and proves the authoritative loss and exposure remain intact with a visible conflict.
4. **Delivery-to-outcome linkage:** every verified financial delivery with an event uid records a
   deterministic `record_event_evidence_link` command mapping event uid to the result evidence id
   inside the outcome transaction (accepted, deferred, rejected, unmatched and reused-evidence
   paths), independent of deduplicated exception text. Maintenance resolves the link from this
   command (with exception safe_detail fallback for earlier rows), and signed E2E K2 interrupts the
   decision append after a committed rejection and after an evidence-reuse delivery, proving
   maintenance publishes the owed refused/reconciled decisions without duplicate evidence or review.

Local checks at this correction head: targeted contracts/tests and lint/method-call checks pass on
native PHP 8.3.35; exact-head CI and next independent review remain required. All findings remain
OPEN/unwaived pending exact-head verification, review, merge/deploy and formal/cross-model
verification.

## 10. Independent review cycle 6 corrections (primary GPT-6.2 reviewer)

Cycle 6 returned `CHANGES_REQUIRED` on `4cbca982` with five findings; this correction round
addresses them:
1. **Conflicting deliveries:** `PaymentEventIntakeService::translate` now detects R1 conflict
   outcomes and records an explicit `conflicted` decision with reason `conflicting_provider_event`
   and no normal review consequence; reversal conflicts do the same. State/exposure of the recorded
   row is unchanged and the finance exception remains visible. Signed E2E K3 covers a materially
   conflicting refund delivery against accepted evidence.
2. **Intro unequal-amount ordering:** intro dispute validation no longer rejects a valid transition
   because an earlier plausible transition used another amount; exposure is resolved from the
   complete set of accepted terminal transitions. Exposure clears only when all terminal
   transitions agree on one amount and the latest authoritative timestamp is a reversal; amount
   disagreement or a recorded loss at the latest timestamp conservatively retains the largest
   recorded loss regardless of delivery order. Visible contradiction exceptions remain. Unit tests
   and signed E2E intro cases cover unequal-amount loss/reversal in both delivery orders.
3. **Commercial equal-timestamp contradiction:** `chargebackMarkerDecision` and
   `applyChargebackReversalLocked` now treat equal/unordered terminal timestamps as ambiguous
   conflicts; a later verified loss is accepted conservatively with visible
   `conflicting_payment_evidence` rather than rejected as already reversed, and an equal-time
   reversal after accepted loss conflicts without clearing accepted exposure. Signed E2E N3/N4 cover
   both orders on a settled obligation with manual-refund refusal above the reduced remaining
   balance.
4. **Distinct selector/account reference:** financial intake now passes the verified provider-domain
   account digest (`provider_account_verified_digest`) alongside the signed account reference;
   commercial ingest proves the raw reference against that digest and persists the binding on
   retained evidence metadata. Recovery re-proves the account row digest without assuming selector
   equals account reference. Signed E2E N5 registers an account with distinct selector/reference,
   receives a verified refund, links the mapping later and proves delayed acceptance, then suspends
   the fixture account before readiness checks.
5. **Committed reversal recovery:** maintenance detects orphan `chargeback_reversed` events and
   recovers the first decision from the deterministic `apply_chargeback_reversal` command (including
   reversal-before-loss with no evidence row), publishing observed/conflicted decisions through the
   existing claim authority. Signed E2E N1/N2 interrupt reversal decision append both with and
   without existing chargeback evidence.

Local contracts/lint/method checks pass on native PHP 8.3.35; exact-head CI and next independent
review remain required. All findings remain OPEN/unwaived pending exact-head verification, review,
merge/deploy and formal/cross-model verification.

## 11. Independent review cycle 7 corrections (primary GPT-6.2 reviewer)

Cycle 7 returned `CHANGES_REQUIRED` on `3d7e277a` with three findings; this correction round
addresses them:
1. **Commercial unequal-amount dispute ordering:** marker amount/currency/account disagreements are
   now treated as ambiguous conflicts rather than rejecting the later verified loss. The loss is
   conservatively accepted and counted against the refundable balance, while the opposite delivery
   order refuses the disagreeing reversal without clearing the accepted exposure; both orders leave
   identical refund eligibility and a visible `conflicting_payment_evidence` exception. Signed E2E
   scenario O delivers unequal-amount loss/reversal in both orders on a 25,000 settlement and
   proves identical `chargeback_minor`/`remaining_minor` and manual-refund refusal above the
   reduced remaining balance.
2. **Deferred mapping revalidation:** moving unmatched evidence to `deferred` now persists the exact
   active mapping ids that provisionally attributed it (`attribution_mapping_ids` in retained
   digest-only exception metadata). The final posting boundary re-locks those mapping ids for the
   account and requires every one to remain active for the same obligation (historical rows without
   ids fall back to re-proving retained related-object digests); a detached/corrected mapping leaves
   the evidence deferred, consumes no balance, opens no review case and records a visible
   `ambiguous_obligation_attribution` exception. Signed E2E P case detaches the mapping after
   deferred attribution and before settlement and proves no posting to the old obligation.
3. **Terminal conflict vs supplemental conflict:** a delivery's own terminal conflict now uses the
   distinct persisted reason `conflicting_provider_evidence` (added to the controlled decision
   vocabulary) and is a completed decision, while `conflicting_provider_event` remains only for a
   supplementary changed-body redelivery that never discharges the original event. Decision claims,
   replay convergence and maintenance orphan selection therefore treat terminal conflicts as final:
   replay appends no second decision, maintenance does not reclassify them as orphans, and the
   durable delivery link records result state `conflicted` so an interrupted conflict-decision append
   recovers exactly once. Reversal outcomes are normalized through one decoder
   (`CommercialPaymentService::chargebackReversalOutcome`) so a replayed stored `conflicted` reversal
   command publishes a terminal conflict, never an observed `chargeback_reversed`. Signed E2E K3 and
   Q cover interrupted refund conflict recovery/replay and interrupted reversal conflict replay with
   no false reversal, no duplicate consequence and unchanged exposure.

Local checks at this correction head: all 372 PR PHP source-contract commands, method-call check and
lint pass on native PHP 8.3.35; exact-head CI and next independent review remain required. All
findings remain OPEN/unwaived pending exact-head verification, review, merge/deploy and
formal/cross-model verification.

## 12. Independent review cycle 8 corrections (primary GPT-6.2 reviewer)

Cycle 8 returned `CHANGES_REQUIRED` on `9bbf9f28` with three findings; this correction round
addresses them:
1. **Direct deferred attribution proof:** all financial-deferred entry paths now preserve the
   attribution source (`metadata` or `mapping`), the digest-only `related_object_digests` named by
   the event, and the exact active `attribution_mapping_ids`. At the locked posting boundary,
   `verifyRetainedAttribution` rechecks those captured mapping ids for the single target obligation
   *and* reloads the current active mapping set for every related-object digest, requiring it to be
   non-empty and to resolve only to the target; mapping-sourced rows without captured ids fail
   closed. Detaching the original mapping or adding a contradictory mapping for another object named
   by the same event leaves the evidence deferred with a visible
   `ambiguous_obligation_attribution`, no review case and no balance consumption. Signed E2E P2/P3
   cases (inside the cycle-E fixture) cover an already-mapped direct deferred event whose mapping is
   detached before settlement and a new contradictory mapping added for another named object while
   the original mapping remains active; the existing unmatched-to-deferred P case remains covered.
2. **Reversal obligation binding:** reversal markers now persist the resolved `obligation_id`
   (resolving mapping attribution when the reversal names none and metadata names a different
   obligation only as a conflict), and `chargebackMarkerDecision` treats a marker obligation that
   differs from the later loss target as `ambiguous_chargeback_conflict`. A loss on obligation A and
   a reversal explicitly naming obligation B therefore retain the A loss in both delivery orders
   with a visible `conflicting_payment_evidence`; signed E2E O2 exercises both orders on obligations K
   and L and asserts identical retained loss exposure, manual-refund refusal and visible conflict.
3. **Legacy reversal proof:** an accepted pre-lifecycle chargeback row (`reason_code` null/empty)
   now requires retained account and transition proof before any reversal can release it; when the
   proof is absent the reversal is recorded as a conflict and moves no exposure, leaving the legacy
   row accepted and quarantined for unresolved-exposure review. After verified loss promotion writes
   account/transition proof, a later proven reversal releases the exposure exactly once and replay
   converges without a second reversal record. Signed E2E R covers an older unpromoted reversal
   (quarantined), verified loss promotion, the later proven reversal to `reversed`/restored balance,
   and replay idempotency.

Operator refusal coverage maps the new controlled input refusal
`commercial_attribution_source_invalid`. Local checks at this correction head: all 372 PR PHP
source-contract commands, method-call check and lint pass on native PHP 8.3.35; exact-head CI and
the next independent review remain required. All findings remain OPEN/unwaived pending exact-head
verification, review, merge/deploy and formal/cross-model verification.

## 13. Independent review cycle 9 corrections (primary GPT-6.2 reviewer)

Cycle 9 returned `CHANGES_REQUIRED` on `72282c99` with three findings; this correction round
addresses them:
1. **Reversal attribution contradictions:** reversal intake now applies the same attribution rules
   as losses even when obligation metadata resolves: `attributionFor` runs under the worker with
   the metadata obligation, and any `ambiguous_obligation_attribution` refusal (metadata A with an
   object mapped to B, or conflicting object mappings without metadata) records a visible
   `conflicting_payment_evidence` exception and terminal `conflicting_provider_evidence` decision
   without invoking the reversal authority or creating a marker. Unresolved relationships without
   contradiction still bind the marker only to resolved metadata/mapping attribution or remain
   unbound. Signed E2E S1-S4 cover metadata-target vs mapped-object contradiction and conflicting
   object mappings, both before and after an accepted loss, asserting no marker, unchanged/later
   accepted exposure, and visible conflict.
2. **Immediate posting mapping revalidation:** commercial ingest now locks and reproves every active
   mapping over the event's `related_object_digests` inside the posting transaction for refund and
   chargeback evidence (rejecting with preserved rejected evidence, terminal conflict and visible
   `ambiguous_obligation_attribution` when a mapping was detached after intake attribution). A new
   ids-only seam `dzn_phase_2a2t_after_attribution_before_posting` lets the signed E2E runtime run a
   real second-connection child (`stripe-checkout-mapping-detach-helper.php`) that commits the
   provider-object detach between intake attribution and posting; signed E2E U proves the raced
   refund is acknowledged, recorded rejected/conflicted, opens no review case and consumes no
   balance.
3. **Multiple reversal observations:** reversal observations are retained as append-only digest-only
   exception records (`reversal_observation`, provider reference digest, amount, currency, account,
   obligation, transition) under the existing audit authorities; `chargebackMarkerDecision` and
   reversal application resolve exposure from the complete observation set and provider ordering,
   not the first marker. Any conflicting observation (amount/currency/account/obligation) prevents
   reversal/suppression, restores previously reversed/rejected evidence to its prior state/reason
   with a visible conflict, and leaves a later loss conservatively counted. Lost/conflicting
   observations remain replay-idempotent. Signed E2E T replays a 6,000 loss with later 3,000 and
   6,000 reversal observations in four delivery orders and asserts identical conservative 6,000
   chargeback delta, identical remaining-balance delta, visible conflict, one evidence row and one
   review case.

Local checks at this correction head: all 372 PR PHP source-contract commands, method-call check and
lint pass on native PHP 8.3.35; exact-head CI and the next independent review remain required. All
findings remain OPEN/unwaived pending exact-head verification, review, merge/deploy and
formal/cross-model verification.

## 14. Independent review cycle 10 corrections (primary GPT-6.2 reviewer)

Cycle 10 returned `CHANGES_REQUIRED` on `b5b73c7d` with five findings; this correction round
addresses them with one central dispute-state rule shared by loss intake and reversal writes:
1. **Order-independent reversal authority:** reversal observations are resolved from the complete
   retained history and provider ordering. Stale observations older than the loss are historical
   and never undo a valid newer reversal; a second matching reversal no longer stores `reversed` as
   a restoration target. Contradictory observations restore counted loss accounting via
   re-evaluation rather than restoring an arbitrary observation snapshot. Signed E2E V1 covers two
   matching reversals followed by a contradiction (full 2,000 exposure restored, one review case);
   V2 covers stale and valid same-facts reversals in both delivery orders (valid newer reversal
   remains authoritative, visible conflict).
2. **Suppressed-loss restoration:** a loss suppressed by a marker now retains its digest-only
   obligation/account/transition/mapping metadata in its visible rejection exception;
   `restoreCountedChargebackEvidence` re-assesses it against the locked settlement when a reversal
   is contradicted, updates accepted/over-exposure accounting, and opens its routed review case
   post-commit. Signed E2E V3 covers matching reversal, suppressed older loss, then contradictory
   reversal on a settled obligation, asserting accepted 1,500 exposure and one review case.
3. **Complete observation history:** `CommercialCapacityRepository::reversalObservationHistory`
   reads `limit+1` rows, reports completeness and read success, and never maps failure to empty
   history. Both marker decisions and reversal writes fail closed on incomplete/failed history.
   Signed E2E V4 inserts 205 observations beyond the 200-row bound and proves the 2,200 loss is
   counted conservatively; V5 injects a failed history SELECT and proves the 1,600 loss is counted
   conservatively with a visible conflict.
4. **Reversal attribution write revalidation:** reversal intake passes digest-only related object
   digests, attribution source and account into the reversal write; the locked write re-locks and
   reproves provider mappings against the obligation (mapping-sourced attribution requires an
   active consistent mapping; metadata/unresolved allows no mapping but rejects any contradictory
   active mapping) and records a conflicted command/exception without changing exposure when it
   fails. Signed E2E W launches a second PHP/DB connection child detached from the reversal's
   mapping after attribution and before its write boundary and proves the accepted 2,400 loss is
   unchanged with visible conflict.
5. **Recoverable attribution conflicts:** static attribution-conflict reversals now persist a
   deterministic event-specific `apply_chargeback_reversal` command with result state `conflicted`
   (evidence id when a loss row exists, null before any loss) through
   `CommercialPaymentService::persistChargebackReversalConflict`. Maintenance recovers the terminal
   conflict decision from that command. Signed E2E X interrupts the decision append before and
   after loss existence, proves no redelivery is needed, exactly one terminal decision, and unchanged
   exposure.

Local checks at this correction head: all 372 PR PHP source-contract commands, method-call check and
lint pass on native PHP 8.3.35; exact-head CI and next independent review remain required. All
findings remain OPEN/unwaived pending exact-head verification, review, merge/deploy and
formal/cross-model verification.

## 15. Independent review cycle 11 corrections (primary GPT-6.2 reviewer)

Cycle 11 returned `CHANGES_REQUIRED` on `12ef2f50` with five findings; this correction round
addresses them:
1. **Dedicated loss-proof reader:** `retainedAttributionProofMetadata` scans bounded exception rows
   for the immutable loss attribution proof carrying the obligation id/digest, independent of newer
   reversal-observation rows; loss facts, verification and restoration all use this reader. Signed
   E2E V3 now includes an intervening second matching reversal before the contradiction and proves
   the suppressed 1,500 loss still restores with one review case.
2. **Loss-mapping revalidation before restoration:** `lossAttributionStillValid` re-locks the saved
   loss mapping ids and current related-object mapping set/account binding before restoration may
   post exposure; accepted financial evidence now also persists related-object digests, attribution
   source and captured mapping ids. Signed E2E Y1 detaches the suppressed loss mapping before a
   contradictory reversal and Y2 adds a contradictory mapping for another named loss object; both
   prove the loss remains rejected/uncounted with visible conflict and no review case.
3. **Unmatched reversal safety:** restoration accepts nullable offer/obligation objects and leaves
   unmatched evidence untouched without guessing an obligation; conflict observation/command are
   still persisted and the decision is recorded. Signed E2E Z delivers a reversal against existing
   unmatched evidence and proves verified acknowledgement, terminal conflict, persisted conflicted
   command linked to the evidence id, unchanged unmatched state and unchanged exposure.
4. **Durable restored-review retry:** `ensureChargebackReviewByEvidence` is called for every
   accepted chargeback outcome (fresh, conflict or command replay), persists a deterministic
   `financial_reconciliation_pending` marker with `restored_chargeback_review:true` and
   evidence/offer/obligation/purchase ids on failure, and resolves it on success. Bounded maintenance
   step 6 retries open markers, and reversal maintenance recovery also ensures the review. Signed
   E2E AA injects a routed-review failure after restoration commit, proves counted exposure with no
   review case plus an open pending marker, then proves maintenance creates exactly one review and
   resolves the marker.
5. **Committed reversal outcome replay:** `replayChargebackReversalCommand` loads the deterministic
   event command before intake recalculates mutable attribution; reversal intake replays a committed
   conflicted/reversed outcome (including static attribution conflicts and after-loss conflicts) so
   redelivery after mapping correction records the terminal conflict rather than throwing an
   idempotency conflict. Signed E2E AB/AB2 interrupt attribution-conflict appends before and after an
   accepted loss, correct the mapping, and redeliver before maintenance; both replay one terminal
   conflict with unchanged exposure and no duplicate command/decision.

Local checks at this correction head: all 372 PR PHP source-contract commands, method-call check and
lint pass on native PHP 8.3.35; exact-head CI and next independent review remain required. All
findings remain OPEN/unwaived pending exact-head verification, review, merge/deploy and
formal/cross-model verification.


## 16. Independent review cycle 12 corrections (primary GPT-6.2 reviewer)

Cycle 12 returned `CHANGES_REQUIRED` on `493ec074` with four findings; this correction round
addresses them:
1. **Proof retrieval independent of observation volume:** `CommercialCapacityRepository::attributionProofForEvidence`
   selects the latest non-observation proof row by evidence identity in SQL, excluding
   `reversal_observation` rows before applying the limit; the proof reader no longer scans a bounded
   page of newer reversal observations. Signed E2E AC inserts 120 newer matching reversal
   observations between suppression and contradiction and proves the original 1,500 loss still
   restores with exact exposure and one routed review.
2. **Original unmatched-loss facts for reversal authority:** the retained non-observation proof
   reader returns the unmatched loss's original verified account/transition facts.
   `reconcileFinancialEvidence` passes the mapping-proven target obligation to
   `chargebackMarkerDecision`, which reconstructs loss facts and compares the complete reversal
   history; `chargebackLossFacts` retains an optional target parameter for callers holding a
   stored/proven obligation, while the reversal path deliberately omits it for an unmatched row so
   reversal metadata alone cannot suppress an unattributed loss. Signed E2E AD delivers an
   unmatched older loss, a matching newer reversal bound to the obligation (kept visibly conflicted
   while the loss is unattributed), then the obligation mapping; reconciliation proves attribution
   and rejects the loss with no exposure and no review case.
3. **Mapping provenance persisted on immediate unmatched acceptance:** the direct
   `unmatched -> accepted` reconciliation path now captures the active mapping ids/source and
   persists them with the loss proof, and `lossAttributionStillValid` requires the saved mapping
   proof and active current mappings whenever related provider objects exist. Signed E2E AE accepts
   a loss directly from unmatched, reverses it, detaches its sole mapping and delivers a
   contradictory reversal; restoration is blocked with visible conflict, unchanged zero exposure
   and no duplicate review.
4. **Restoration review obligation committed atomically:** `restoreCountedChargebackEvidence` writes
   the deterministic `financial_reconciliation_pending` owed-review marker inside the restoration
   transaction before commit; the reversal wrapper fires a post-commit seam before draining it,
   reversal-command redelivery drains the marker before publishing its terminal decision, and
   maintenance step 6 continues to retry open markers idempotently. Signed E2E AF stops immediately
   after restoration commit, proves the accepted 1,200 loss, open marker and committed conflict
   command with no decision/review yet, then redelivers before maintenance and proves one terminal
   conflict, exactly one routed review, resolved marker and unchanged exposure.

Local checks at this correction head: all 372 PR PHP source-contract commands, method-call check and
lint pass on native PHP 8.3.35; exact-head CI and next independent review remain required. All
findings remain OPEN/unwaived pending exact-head verification, review, merge/deploy and
formal/cross-model verification.

## 17. Cycle 13 review, merge, deployment and diagnostic evidence (2026-12-26)

- **Exact reviewed head:** `4c065f2a4b7839fefdbf15d6bbe066ae6ee48b72` (`fix(orp): defer
  unmatched-loss suppression until mapping proof`), PR #1372, `45` files, `+6447/-173` vs
  `origin/main`.
- **Primary GPT-6.2 reviewer:** cycle 13 attempt `ORP-REV-20261226-FIN002003-13` on the exact head
  (child `ses_d5078288effe2B7JFJa76tuDS5`) returned execution failure `ChatGPT usage limit
  reached. Check ChatGPT Settings → Usage for details.` No retry was appropriate while the usage
  limit was active; the attempt is closed with **no usable verdict; not approval**.
- **Temporary independent review:** Administrator-authorised fresh read-only `deepseek-reviewer`
  session `ses_d4f6ba04affeM27I1kI2lunlnc` (`deepseek/deepseek-flash#max`), attempt
  `ORP-REV-20261226-FIN002003-13-TEMP`, returned **APPROVED** on exact head `4c065f2a...`, recorded
  only as **DeepSeek independent-session review (temporary substitution)**, never GPT-6.2 Sol
  approval. No blocking findings; all four cycle-12 findings verified fixed; three non-blocking
  advisories recorded (align `chargebackLossFacts`/record wording, align stale §2/§5 intro wording,
  optional unused `$detail`/`$afLink` cleanup) and not changed in the reviewed revision.
- **Exact-head CI:** PR runtime gate run `51895005737` SUCCESS 22/22 jobs (including `Stripe runtime
  E2E` scenarios AC–AF, `Finance runtime`, `Post-intro runtime lifecycle`), RCA trusted guard
  `51895003411` SUCCESS, Stripe Live Mode Guards `51895005749` SUCCESS, 28/28 PR checks; local
  native PHP 8.3.35: 372 contract commands, method-call check (26831 resolved) and lint clean.
- **Merge and post-merge main gate:** normal GitHub merge commit
  `6e25a02ce8e9e03e6ccd8fd30225e52c041a589c`; post-merge main `PR runtime gate` run `51896500188`
  SUCCESS 22/22; `Stripe Live Mode Guards` `51896500190` SUCCESS; `CodeQL` push `51896498839` SUCCESS.
- **Canonical deployment:** Deploy production run `51897244844` (dispatch from `main`, exact merge
  SHA) SUCCESS; before `main-fa3dc3aa8cc7`, after `main-6e25a02ce8e9`, schema 66 unchanged,
  migrations identical, `db_compatibility=unchanged`, primary smoke `RESULT: PASS`; backup
  `/home/delnavaz/backups/delnavazan-production-cutover/20261226T043448Z-4155592-6e25a02ce8e9e03e6ccd8fd30225e52c041a589c`;
  artifacts `production-deployment-6e25a02ce8e9e03e6ccd8fd30225e52c041a589c` and
  `production-release-6e25a02ce8e9e03e6ccd8fd30225e52c041a589c`.
- **Read-only diagnostic:** run `51897579079` SUCCESS; artifact
  `production-release-diagnostic-6e25a02ce8e9e03e6ccd8fd30225e52c041a589c` reports build
  `main-6e25a02ce8e9`, schema 66, maintenance inactive, plugin active, notification rule-engine
  cutover disabled/empty, recording containment unchanged (`policy=consent_first`,
  `provider_control_verified=false`, upcoming recordings disabled).
- **Status:** `ORP-FIN-002` and `ORP-FIN-003` remain **OPEN/unwaived** pending formal/cross-model
  verification; all 41 ORP findings remain OPEN/unwaived; freeze remains ACTIVE. Operational
  escalations in §6 and Q-1/Q-2/Q-7/Q-8 residuals in §2 remain open.
