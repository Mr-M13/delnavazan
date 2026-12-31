# DZN-ORP-001 — Business Invariants Catalogue

**Phase:** 2 — Business rules, workflows and invariants (draft; executable checks pending)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17

An invariant is a condition that must always hold for consistent platform operation. Each invariant
must eventually have an executable check (CI test, runtime assertion, reconciliation scan or
monitor) and a remediation route. "Status" below is the current confidence — none is claimed as
fully verified under ORP yet.

## 1. Required invariant set

| ID | Invariant | Scope / authority | Why it matters | Planned executable check | Existing evidence / status |
|---|---|---|---|---|---|
| INV-001 | No overlapping compatible confirmed booking/class exists for the same Teacher (and any other incompatible resource). | Booking/scheduling occupancy authority | Double-booking destroys trust and operational capacity | Occupancy invariant query over confirmed bookings/schedule versions; concurrent booking stress/soak | Booking slot-conflict + stress suites exist (schedule-version/Calendar ordering); independent ORP check pending. Draft. |
| INV-002 | Every active enrolment has a valid Student, Teacher, Course/arrangement (or documented direct_source), term/pattern and funding state. | Enrolment/Term authority | Orphaned or contradictory enrolment leads to lost lessons/entitlement confusion | Schema/cross-table invariant scan + unit/contract checks for validators | Contract/runtime suites cover canonical enrolment; scan and independent verification pending. Draft. |
| INV-003 | Every financial transaction is traceable to an authoritative payment record (Stripe/payment authority) and its resulting entitlement; no unexplained financial discrepancy. | Finance/payment authority | Money and lesson entitlement must reconcile | Reconciliation query Stripe authoritative vs internal payment/offer/entitlement; exception register | Finance runtime suites exist; full reconciliation engine planned Phase 8; `ORP-FIN-002` remediation merged/deployed PR #1372 (`main-6e25a02ce8e9`/current `main-8f9d044a2447`) retains/reconciles out-of-order refund/chargeback evidence and `ORP-FIN-003` validates currency/set-off; formal/cross-model verification pending; extended diagnostic run `51915157135` saw no commercial refund/chargeback evidence/commercial exceptions/reconciliation-pending/legacy chargebacks and present/valid cursor, plus 7 open `finance_exceptions` (`snapshot_missing_for_lesson`) for Finance review (`36`); findings remain OPEN/unwaived. Draft. |
| INV-004 | An enrolment is not activated more than once for the same conversion authority (offer/checkout/order/term renewal). | Activation/settlement authority | Duplicate activation causes duplicate terms/lessons/charges | Idempotency keys/unique constraints + replay tests + scan for duplicate activation events | Settlement replay proven in direct-term runtime per AGENTS.md; verify intro path independently. Draft. |
| INV-005 | Every eligible active enrolment has the correct expected lesson schedule (canonical sessions/pattern, no missing or stray unscheduled lessons). | Scheduling/canonical lesson authority | Students/Teachers must see and attend the right classes | Expected-vs-actual lesson count/sequence/gap scan; diagnostic `diagnose-post-intro-enrolment` evidence | Post-intro/enrolment suites cover 12-session composition and stray warnings; production-like scan pending. Draft. |
| INV-006 | Instalment totals (and any agreed plan totals) reconcile with the agreed amount, including currency and rounding rules. | Finance/instalment policy | Over/under-charging and accounting drift | Calculation unit/property tests per currency/plan; persisted-plan sum check vs agreed amount | Instalment deadline policy exists; currency/rounding rules need explicit verification (BR-022); successor direct-Term two-instalment deadline candidate `ORP-ENR-004` (P1 confirmed source defect, runtime reproduction pending, `37` §3). Draft. |
| INV-007 | Refunds never exceed the refundable captured amount (cumulative refunds per payment ≤ captured amount minus non-refundable adjustments per policy). | Finance/refund authority | Prevents financial loss/over-refund | Provider+internal refund reconciliation; concurrency test for simultaneous refunds; invariant scan | Finance refund concurrency runtime exists per CI list; `ORP-FIN-003` remediation merged/deployed PR #1372 counts accepted chargebacks + completed refunds toward remaining exposure, excludes pending/failed/deferred/reversed facts, rejects currency mismatch without conversion and blocks duplicate reimbursement; formal/cross-model verification pending; 2026-12-26 direction mapped (`34` §2), residual fees/accounting/credit policy in `35` awaiting decision. Draft. |
| INV-008 | Cancelled classes do not receive inappropriate reminders or stale attendance claims/notifications. | Notification/class lifecycle authority | Confusing or false communications; attendance corruption | Suppression tests for cancelled/rescheduled classes; reminder query excludes cancelled occurrences | Notification rule engine suppression tests documented; verify all legacy producers and reminder paths. Draft. |
| INV-009 | Duplicate webhooks/events never produce duplicate outcomes (payments, activations, lessons, notifications, refunds). | Idempotency across event handlers | Provider retries are normal; duplicates corrupt state | Replay tests per webhook/event; unique key assertions; fault injection (duplicate/out-of-order) | Booking/settlement/notification idempotency tests exist in places; comprehensive matrix pending (FS-02); out-of-order refund/chargeback retention/reconciliation merged/deployed PR #1372 with duplicate/reordered/concurrency/interruption tests; formal/cross-model verification pending (`ORP-FIN-002`, record `36`). Draft. |
| INV-010 | Recording access, processing, retention and any AI use comply with consent and authorisation policy. | Recording/privacy authority | Privacy/legal harm, unauthorised access | Consent-state × recording/playback access tests; retention/delete checks; access audit verification | Consent lifecycle runtime + recording/playback tests exist; policy/legal review and full matrix pending (BR-004). Draft — policy ambiguity. |
| INV-011 | Privileged administrator corrections are authorised, carry reason/note and are audited; no silent mutation. | Admin correction/audit authority | Accountability and safe reversal/diagnosis | Audit-event assertions for each corrective action/workflow; capability enforcement tests | Many contracts assert audit events; central completeness scan pending; direct-Term resend/plan-switch audit identity candidate `ORP-ENR-006` (OPEN, `37` §3). Draft. |
| INV-012 | Failed background operations remain detectable until resolved (pending/retry/failed/dead-letter/exception visible). | Background processing/reconciliation | Silent failures become lost enrolments, payments, recordings or notifications | Failed-operation register/queue scan + worker heartbeat checks; tests that inject failure and assert visibility | Prior register OPS-01/02/03 unverified/partial; Phase 7/8 work. Draft. |

## 2. Supporting invariants (to validate and expand in Phase 2/3)

| ID | Invariant | Scope | Planned check | Status |
|---|---|---|---|---|
| INV-013 | A Teacher cannot be offered/claimed a request they have declined where sticky-decline rules forbid it; re-offer bans same-set declines and respects new-set rules. | Booking offers | Offer/decline ledger tests + occupancy scan | Draft |
| INV-014 | Only one Teacher confirmation can win for an introductory request; losing concurrent claims fail cleanly without orphaned Meet/Calendar events. | Booking confirmation | Two-connection concurrency tests + external side-effect checks | Draft |
| INV-015 | A continuation hold/reservation for an intro exists only while the applicable not-continuing/active state and schedule version permit; cancellation/expiry releases it. | Scheduling/holds | Hold-vs-occurrence scan and cancellation race tests | Draft |
| INV-016 | Delivered intro occurrences are immutable history: intro-reschedule commands cannot mutate them; first-class moves never touch the introductory occurrence. | Intro history | Refusal tests `intro_occurrence_history_locked`; history mutation scan | Draft |
| INV-017 | Every sent notification corresponds to an existing expected event/recipient and delivery state accurately reflects provider hand-off (no false delivered claim). | Notifications | Expected-vs-generated-vs-receipt reconciliation in Phase 8; delivery-state tests | Draft — direct-Term payment-link portal-only vs declared email+portal/UI "delivered" candidate `ORP-ENR-005` and resend audit accuracy `ORP-ENR-006` (OPEN, `37` §3) |
| INV-018 | Outbox event keys are unique and duplicate publication is a no-op; per-event cutover yields exactly one delivery path. | Notifications | Unique key constraints + cutover contract/integration tests | Draft |
| INV-019 | Test deliveries go only to the academy's own administrator contacts. | Notifications | Recipient allowlist test + production audit | Draft |
| INV-020 | Support View never permits unauthorised writes; reads are bounded/owned/expiring and writes in full-access mode are audited first. | Auth/support | Request guard tests, expiry/exit tests, write-audit checks | Draft — partial evidence: verified support-view unit/contract pass 2026-12-31 (guard action exemption, method override, expiry/exit, durable target/session containment, audit-first full-access writes); ORP-SEC-001/002 corrective merged/deployed; real WordPress HTTP/cookie runtime and independent verification pending (record 50) |
| INV-021 | Permission "View" never grants write capability; effective capability resolution matches role template/inheritance/denial rules. | Auth/permissions | Permission registry + delegated access unit tests; config scan | Draft |
| INV-022 | Configuration values are published atomically with version/concurrency checks, reason and audit; rollback/restore never alters historical transactions/enrolments. | Config centre | Publish race tests, validation failures, history/restore invariants | Draft |
| INV-023 | Regional price changes do not retroactively alter issued offers/invoices completed under prior effective rows (unless explicit correction authority). | Pricing | Effective-date/offer binding tests + scan | Draft — policy confirm |
| INV-024 | Attendance/outcome/recording/Meet evidence is bound to the exact lesson and schedule version; historical evidence is labelled and never overwritten as current. | Classroom evidence | Version-binding tests and evidence mutation checks | Draft |
| INV-025 | Archived/privacy-erased entities are excluded from active authority paths (not offered, booked, notified or schedule-projected). | Lifecycle/privacy | Lifecycle regression tests + invariant scan | Draft |
| INV-026 | Payment after booking closure never silently reactivates the booking or grants entitlement; an exception is logged and handled per approved policy (2026-12-26 direction: accurate record, visible exception, no automatic refund/credit; authorised disposition; `ORP-FIN-001` containment merged/deployed PR #1369 and included in current build `main-8f9d044a2447`; residual Q-1 per-scenario policy/SLA in `35` awaiting decision, record `36`). | Finance/booking policy | Failure-injection test FS-15 + exception scan | Draft — containment deployed; residual Q-1 policy pending |
| INV-027 | All externally visible provider mutations (Meet/Calendar/WhatsApp/Meta/SMS/email) have durable state and recoverable outcome; accepted local commit does not imply external success. | Integrations/durability | Failure injection with provider timeout/error + state assertions | Draft |
| INV-028 | A recording is not deleted/overwritten before verified archive/copy; interrupted upload preserves the original or produces a detectable failed operation. | Recording pipeline | Failure-injection upload interrupt + storage verification | Draft |
| INV-029 | Backup points are fresh, verified and known; production never reports "protected" without a measurable backup/restore status. | Backup/DR | Backup freshness check + restore rehearsal | Draft — currently unverified |
| INV-030 | Any invariant violation with financial/security/entitlement impact is surfaced to an administrator with affected entity context and safe next action; ambiguous cases are not auto-corrected. | Reconciliation/recovery | Reconciliation tests, dashboard/report verification, escalation test | Draft |

## 3. Invariant-to-reconciliation mapping (input to Phase 8)

| Reconciliation domain | Primary invariants | Phase 8 comparison |
|---|---|---|
| Financial | INV-003, INV-006, INV-007, INV-026 | Stripe vs internal payment/refund/instalment records; entitlement consistency |
| Enrolment | INV-002, INV-004, INV-005 | Post-intro: accepted arrangement + eligible verified payment vs enrolment/Term/lessons state. Direct-term: `direct_source=operator_term_renewal` + eligible verified payment vs the exact existing Term/12 canonical sessions/funding bind/recurring enrolment (settlement path never creates lessons) |
| Scheduling | INV-001, INV-005, INV-015, INV-016 | Active enrolments vs expected lessons; occupancy vs confirmed classes |
| Notifications | INV-008, INV-017, INV-018, INV-019 | Expected events/recipients vs generated/delivered/suppressed receipts |
| Attendance | INV-008, INV-024, INV-025 | Classroom activity/outcomes vs attendance records |
| Recording | INV-010, INV-028 | Expected recordings vs processing/archive/storage/retention state |
| Background processing | INV-012, INV-027 | Pending/incomplete operations vs worker activity/heartbeats |
| Data integrity | All above | General record scan for contradictory/orphan states |

## 4. Phase 2 completion checklist

- [ ] Every invariant is linked to at least one approved rule/workflow and covering test or planned
      executable check.
- [ ] Each invariant has a known authoritative source and remediation procedure (automatic levels
      1–2 vs escalated levels 3–4).
- [ ] Contradictions between implemented behaviour and intended rule are recorded as findings.
- [ ] No invariant is declared enforceable until its check fails on a synthetic violation and passes
      on valid state.

## 5. Administrator Testing and Feedback traceability (2026-12-27)

Record [`41`](41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md) maps ATF-001–058 to
existing invariants; **no invariant count or verification percentage increases** (still 0/30
independently verified). ATF-053 is operationally verified/closed (implemented by session
`ses_d4960ff8fffddWW9su8zO7TqEK` / PR #1409 and #1412, deployed `main-6ba8f804`, post-deploy
diagnostic `52111516570` SUCCESS, final protected test `52118646285` provider-accepted both
templates with `provider_code: 0`/no 104/114, Administrator confirmed both SMS received,
post-success report `52118743085` 0 candidates; record `44`) and ATF-054–058 notification admin
gaps are recorded in coordination record `43`.

- **INV-003/011/024/030:** ORP-FIN-008 (ATF-002/003) — Finance exception evidence must retain
  affected entity context and safe next action; statement-draft snapshot failure must not create a
  teacher-wide lesson-less dead end; operator recovery preserves audit/amount integrity/no
  fabricated evidence.
- **INV-004/008/024/027:** ATF-029/043/044 attendance settlement/manual correction — no duplicate
  settlement/remuneration/entitlement, completion/snapshot/statement convergence, preserved
  replacement eligibility and historical evidence binding.
- **INV-010/024/028:** ATF-045–052 classroom/recording — non-recording independent delivery where
  supported, recording only with verified consent/provider controls, failure must not block class
  delivery, attendance/settlement preserved; mandatory operational tests (ATF-051) required before
  closure. Recording containment remains active.
- **INV-002/003/004/006/023/030:** ATF-031 DZN-STU-000035 and ATF-035 discount — one authoritative
  payment/entitlement/funding projection; no currency conversion/invented totals; prospective
  audited promotion authority; no entitlement mutation without verified evidence.
- **INV-011/020/021/025:** ATF-001 identity/onboarding and ATF-040 rescheduling — least-privilege
  account separation/role preservation, audited privileged corrections, no silent destructive reset
  from label changes; Q-9 policy confirmation before acceptance semantics change.
- **INV-011/017/018/019/027:** ATF-018/025–027/034/041 notification states/templates — provider
  handoff/acceptance is not confirmed delivery; approved Persian templates only via canonical
  catalogue/transport; idempotent/audited sends; Q-5 residual thresholds/recipient remain.
- **INV-017/018/027:** ATF-053/054–058 notification reliability and administrative management —
  SMS template parameters must match provider limits (ATF-053 operationally verified/closed; deployed `main-6ba8f804`, post-deploy diagnostic `52111516570` SUCCESS, final protected test `52118646285` provider-accepted both templates with `provider_code: 0`/no 104/114, Administrator confirmed both SMS received, post-success report `52118743085` 0 candidates; record `44`); template/event
  administration must be concurrency-safe and auditable, test delivery must not silently use
  personal fallbacks or overclaim canonical-provider semantics, SMS template readiness/limits must
  be visible, and exact retry must revalidate recipient/consent/template/window with idempotent
  double-submit; no invariant verification percentage increases at registration.
