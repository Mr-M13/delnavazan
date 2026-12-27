# DZN-ORP-001 — Workflow Catalogue

**Phase:** 2 — Business rules, workflows and invariants (draft structure; detailed transitions and
expected outcomes to be verified in Phase 2)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17

This catalogue covers all 13 required workflow families. Each workflow must be completed in Phase 2
with: actors, trigger, preconditions, authoritative owner, normative states/transitions, side
effects, notifications, expected outcomes, invalid/missing transitions, contradictory or
partially-updated states, and covering tests. Rules are referenced as `BR-*` from
`04-BUSINESS-RULES.md`; planned invariants as `INV-*` from `06-BUSINESS-INVARIANTS.md`.

**Status legend:** `DRAFT` = name/outline derived from docs and mandate; `VERIFY` = code/tests must
be inspected and state transitions confirmed against implementation.

## 1. Account management (WF-ACC)

| ID | Workflow | Actors / trigger | Authority / evidence | Key states & outcomes | Status |
|---|---|---|---|---|---|
| WF-ACC-01 | Public account/booking lead creation / student adoption | Visitor/Student; booking request submission | Booking intake + duplicate identity adoption rules | New contact/account → booking request; duplicate identity prevention/reconciliation | DRAFT |
| WF-ACC-02 | Portal authentication & session access | Student/Teacher; login/reset | WordPress auth + portal routing | Authenticated portal session; failed auth handling | DRAFT |
| WF-ACC-03 | Administrator Support View | Admin; claim target Student/Teacher | `SupportViewRequestGuard`, owner claim, max 30 min, audited writes if full-access | Read-only support session → exit/expiry/record-loss restore; full-access toggle audited | DRAFT |
| WF-ACC-04 | Role / capability / delegated access management | Admin; permission changes | Permission registry/role templates, least privilege, denial overrides | Effective capabilities change; audits | DRAFT |
| WF-ACC-05 | Student account reset | Admin (`dzn_manage_students`) with note | Transaction + row locks; reviewed purge classification | Operational history removed/archived; Student/user/consents preserved; `student.account_reset` audit | DRAFT |
| WF-ACC-06 | Privacy/consent management & data erasure | Student/guardian/admin | Consent lifecycle runtime; privacy-erasure state | Consent recorded/withdrawn; erased requests excluded from certain workflows | DRAFT |
| WF-ACC-07 | Test account deletion (guarded) | Operator via protected workflow | `delete-test-student.sh`, hashed email, confirm token, backup export | Report → execute → verified zero target rows | DRAFT |

## 2. Introductory lessons (WF-INT)

| ID | Workflow | Actors / trigger | Authority / evidence | Key states & outcomes | Status |
|---|---|---|---|---|---|
| WF-INT-01 | Intro request intake & coordination | Student/Admin; new request | Booking request lifecycle, waiting list migration 099 | Submitted/unresolved → coordination/offer/confirm/waiting list/closed | DRAFT |
| WF-INT-02 | Teacher allocation / offer / claim | Allocation engine/Teacher/Admin | Priority offers, offer windows, first-come claim, sole-teacher hold | Offered → accepted/declined/expired; confirm one Teacher only | DRAFT |
| WF-INT-03 | Confirm introduction | Teacher/Admin/Student payment as applicable | Atomic booking confirmation; Calendar/Meet provisioning; post-commit WhatsApp group action | Confirmed occurrence with teacher/student/time/timezone; notifications | DRAFT |
| WF-INT-04 | Reschedule / cancel introduction | Admin/Teacher/Student per policy | Occurrence history lock after delivery; cancellation releases continuation hold | Rescheduled/cancelled occurrence; reschedule notifications/calendar revisions; hold release | DRAFT |
| WF-INT-05 | Intro delivery outcome | Teacher/Admin/system; post-lesson | Delivered-by-default ten minutes after end if Meet evidence doesn't qualify; provider path first | delivered / no-show / awaiting outcome → post-intro preparation or closure | DRAFT |
| WF-INT-06 | Wrongly completed intro re-organisation / no-show reversal | Admin | `IntroNoShowReversalService` / guarded workflow | Restores prior closure states, reopens case, audits; no second payment | DRAFT |
| WF-INT-07 | Historical occurrence attestation | Admin | Controlled admin correction when legacy evidence missing | Evidence attested; preparation can proceed; audit | DRAFT |
| WF-INT-08 | No-match / waiting-list retirement & reactivation | System/Admin | Terminal no-match referral, notice 3h before or immediately | waiting_list resolution state; notice; reactivation fresh requested time → unresolved → confirm | DRAFT |

## 3. Post-intro conversion (WF-PIC)

| ID | Workflow | Actors / trigger | Authority / evidence | Key states & outcomes | Status |
|---|---|---|---|---|---|
| WF-PIC-01 | Post-intro preparation | System/Admin after delivered intro | Continuation slot/hold/override authority | Prepared continuation; may refuse `teacher_unavailable`, `historical_occurrence_evidence_missing`, etc. | DRAFT |
| WF-PIC-02 | Continuation hold / availability override | System/Admin | Phase-Q reservation; attested override row keyed to confirmation | Slot held/relocated/released; availability conflict handled | DRAFT |
| WF-PIC-03 | Offer/payment invitation delivery | System/Admin; expire/reopen window | Offer/checkout state, **five-week (35-day) post-intro payment window** after the introductory occurrence boundary (`CanonicalContinuationRule::HOLD_DAYS=35`; frozen prior 30-day and legacy 6-day expiries preserved), supersession/expiry rules, notification delivery. Do not confuse with the 4h–24h/T−12h Teacher introductory-offer window (WF-INT-02). | Issued → viewed → paid/expired/superseded; delivery state recorded | DRAFT |
| WF-PIC-04 | Payment checkout & settlement | Student; Stripe checkout/webhook | Finance/checkout authority; verified settlement; `intro_payment_unreconciled` exception internally | Settlement verified → activation dispatch; duplicates replay-safe | DRAFT |
| WF-PIC-05 | Enrolment activation | Settlement worker | Activation claim → canonical enrolment/Term/teacher assignment/12 lessons; idempotent | Active enrolment with valid Term/teacher/pattern; or safe failure state | DRAFT |
| WF-PIC-06 | Resume enrolment / recovery | Admin/system | Single "Resume enrolment" action, immutable `post_intro_recovery_attempts` history | Resumes from first incomplete step; reuses valid records; reports action + next student step | DRAFT |
| WF-PIC-07 | First-class move ("Move first class") | Admin | Explicit date/time/timezone; pre-activation relocates hold, post-activation revises first canonical lesson | Intro occurrence never touched; new first class recorded | DRAFT |
| WF-PIC-08 | Move intro/continuation slot outside availability | Admin | Attested override with note/reason | Preparation resumes with recorded override; audit | DRAFT |
| WF-PIC-09 | Wrong-Course repair (ENR11 one-off) | Admin via guarded workflow | Pinned preparation/arrangement/enrolment/courses; no offer/Term/lesson exists | Corrected arrangement/enrolment lineage; audit | DRAFT |

## 4. Direct enrolment / direct renewal (WF-DIR)

| ID | Workflow | Actors / trigger | Authority / evidence | Key states & outcomes | Status |
|---|---|---|---|---|---|
| WF-DIR-01 | Direct renewal provisioning | Admin with offer capability + agreement note | `DirectTermProvisioningService`: direct enrolment → Term create/activate → teacher assignment → 12 sessions → direct recurring pattern; successor Term reuses existing pattern/recurring enrolment | Canonical direct Term ready for funding; successor two-instalment deadline candidate `ORP-ENR-004` (OPEN, `37` §3) | DRAFT — ORP-ENR-004 OPEN |
| WF-DIR-02 | Direct payment link issue / resend | Admin (operator-triggered only) | `DirectTermContinuationService::sendPaymentLink`; exact unfunded Term/12 sessions/teacher; plan full or two_instalments; candidates `ORP-ENR-005` (portal-only delivery vs declared email+portal/UI delivered claim) and `ORP-ENR-006` (resend/plan-switch audit dedupe, accepted-offer resend) | Offer issued, notification/checkout payment link request recorded with truthful delivery/audit state; resends supersede unpaid offers via `changePlan`; candidate gaps OPEN | DRAFT — ORP-ENR-005/006 OPEN |
| WF-DIR-03 | Direct settlement & activation | Payment settlement event | `DirectTermSettlementHook` → `DirectTermActivationWorker` → `DirectTermActivationService` claim → bind → recurring establish (manual collection) | Term funded/entitled exactly once; replay no duplicates | DRAFT |
| WF-DIR-04 | Historical enrolment import | Admin | Zero-completed/12-remaining import routed through direct authority or legacy import path for audit | Imported term/lessons/enrolment; `enrolment.historical_import` audit | DRAFT |
| WF-DIR-05 | Retire imported enrolment | Operator via guarded workflow | Exact refs + audit evidence + safety exclusions; archives in order lessons→Term→enrolment | No row deleted; slot freed; verified audit/student/catalogue intact | DRAFT |

## 5. Regular lessons and scheduling (WF-LES)

| ID | Workflow | Actors / trigger | Authority / evidence | Key states & outcomes | Status |
|---|---|---|---|---|---|
| WF-LES-01 | Term and canonical lesson generation | Enrolment activation/renewal | Canonical lesson lifecycle, `term_canonical_sequence`, schedule authority | 12 canonical sessions with schedule versions/pattern | DRAFT |
| WF-LES-02 | Schedule view / next class selection | Student/Teacher/Admin read | Canonical-first next-class selection; legacy/canonical dedupe by lesson id; stray unscheduled warning | Correct current-Term class list and progress composition | DRAFT |
| WF-LES-03 | Class reschedule | Admin/Teacher/Student per policy | Atomic release/reschedule, schedule-version validation, Calendar revision ordering | New occurrence, version increment, calendar revisions in order; failure preserves original | DRAFT |
| WF-LES-04 | Class cancellation | Admin/Teacher per policy | `releaseWithinTransaction()` + `cancelWithinTransaction()`, server-side schedule-version validation | Cancelled occurrence, slot released, no inappropriate reminders/attendance | DRAFT |
| WF-LES-05 | Term renewal (direct vs post-intro) | Admin/System | Direct renewal flows above; recurring enrolment pattern reuse for successor Terms | Successor Term reuses active pattern/recurring enrolment with new lesson dates | DRAFT |
| WF-LES-06 | Stray canonical-lesson removal | Operator via guarded workflow | Refuses non-canonical/ambiguous/retained-lesson/downstream refs; deletes stray lessons + lifecycle/commands; audit | Zero stray lessons; retained lessons/Term intact; one audit event | DRAFT |
| WF-LES-07 | Introductory-enrolment removal | Operator via guarded workflow | Exact enrolment/request refs, no money/started lessons/downstream refs; archives Terms/lessons then hard-deletes reachable intro rows; audit | Enrolment/requests gone; no reachable rows; student/catalogue/admin intact | DRAFT |

## 6. Payments (WF-PAY)

| ID | Workflow | Actors / trigger | Authority / evidence | Key states & outcomes | Status |
|---|---|---|---|---|---|
| WF-PAY-01 | Standard intro/direct checkout | Student; checkout session | Stripe integration; pricing authority; offer binding | Checkout completed or expired; payment linked to offer/authority | DRAFT |
| WF-PAY-02 | Stripe webhook processing | Stripe → platform endpoint | Signature verification, replay protection/idempotency, payment state transitions, durable lifecycle observations | Authoritative payment record once; settlement/activation events; out-of-order refund/chargeback retained/deferred/reconciled/deferred-state audited (`ORP-FIN-002` remediation merged/deployed PR #1372; formal/cross-model verification pending, record `36`) | DRAFT — remediation deployed, finding OPEN |
| WF-PAY-03 | Instalment collection/schedule | Student/System; due date | Instalment deadline policy; collection mode manual/automatic as configured | Instalments due/paid/overdue per arrangement; totals reconcile | DRAFT |
| WF-PAY-04 | Manual payment recording/correction | Admin | Finance exception/manual payment service with audit and authority | Corrected financial record only through approved service; exception state | DRAFT |
| WF-PAY-05 | Discounts/promotions | Admin/Student | Promotion preview/apply authority; direct_term promotion refused | Applied promotion reflected in agreed amount; audit | DRAFT |
| WF-PAY-06 | Finance statements/email | Admin/System | Finance statement email runtime | Statement delivered with accurate totals; delivery state | DRAFT |

## 7. Refunds (WF-REF)

| ID | Workflow | Actors / trigger | Authority / evidence | Key states & outcomes | Status |
|---|---|---|---|---|---|
| WF-REF-01 | Refund request/decision | Admin/Student per policy | Refund authority, refundable captured amount limit including accepted chargebacks, operator note/audit | Approved/refused refund recorded; no over-refund/duplicate reimbursement; `ORP-FIN-003` remediation merged/deployed PR #1372 (formal/cross-model verification pending, record `36`) | DRAFT — remediation deployed, finding OPEN |
| WF-REF-02 | Provider refund execution | System/Admin | Stripe refund call + state tracking; concurrency safe; pending/failed/succeeded lifecycle states | Refund succeeded/pending/failed visible/distinct; retries idempotent; out-of-order intake retained/reconciled (`ORP-FIN-002` remediation merged/deployed PR #1372; formal/cross-model verification pending, record `36`) | DRAFT — remediation deployed, finding OPEN |
| WF-REF-03 | Unreconciled/duplicate payment exception | System/Admin | Exception service (`intro_payment_unreconciled` internal, commercial exceptions); deterministic reconciliation + visible unresolved exception | Exception detected, visible, resolved via approved authority; retained/deferred/unmatched refund/chargeback evidence reconciled when exact mapping/settlement available; permanent ambiguous facts remain visible (`ORP-FIN-002` remediation merged/deployed PR #1372; Q-8 operator UI/SLA in `35` awaiting decision, record `36`) | DRAFT — remediation deployed, residual policy pending |
| WF-REF-04 | Delayed payment after closure | Provider/Admin | 2026-12-26 direction: record accurately, never reactivate/create unintended enrolment, visible exception; no automatic refund/credit; authorised disposition per policy; containment merged/deployed PR #1369 (`ORP-FIN-001`) | Financial exception detected; owner decision; no silent reactivation/duplicate; residual disposition/SLA policy confirmation (`34` §2, `35` §2 awaiting decision) | DRAFT — containment deployed, residual Q-1 policy pending |

## 8. Renewals (WF-REN)

| ID | Workflow | Actors / trigger | Authority / evidence | Status |
|---|---|---|---|---|
| WF-REN-01 | Renewal eligibility/reminder | System; upcoming term end | Renewal reminder boundary from occupied lesson end (open PR #1100 at baseline) | DRAFT |
| WF-REN-02 | Post-intro renewal conversion | Admin/System/Student | Offer, payment, settlement, recurring enrolment establishment | DRAFT |
| WF-REN-03 | Direct renewal | Admin/Student | Direct-term chain (WF-DIR-01..03) | DRAFT |
| WF-REN-04 | Historical import renewal | Admin | Historical import authority (WF-DIR-04) | DRAFT |

## 9. Teacher management (WF-TCH)

| ID | Workflow | Actors / trigger | Authority / evidence | Status |
|---|---|---|---|---|
| WF-TCH-01 | Teacher onboarding, readiness & eligibility | Admin | Teacher profile, readiness, accepting/limited state, instrument/course eligibility | DRAFT |
| WF-TCH-02 | Availability publication and exceptions | Teacher/Admin | Weekly availability, buffers, override attestation, effective eligibility | DRAFT |
| WF-TCH-03 | Teacher assignment/continuation hold | System/Admin | Canonical teacher assignment, capacity claims/holds | DRAFT |
| WF-TCH-04 | Teacher outcome confirmation / class evidence | Teacher/Admin | Canonical occurrence outcome, Meet/attendance evidence | DRAFT |
| WF-TCH-05 | Teacher portal opportunity board | Teacher read/claim | Opportunity board + first-come claim authority + coordination broadcast | DRAFT |

## 10. Notifications (WF-NOT)

| ID | Workflow | Actors / trigger | Authority / evidence | Status |
|---|---|---|---|---|
| WF-NOT-01 | Event publication to notification rule engine | Domain producer | Unique outbox idempotency key, typed rule conditions, cutover flag | DRAFT |
| WF-NOT-02 | Rule configuration/publish | Admin in Notifications page | Versioned rules, allowlisted condition tree, audit, dry/test delivery to admin contacts | DRAFT |
| WF-NOT-03 | Delivery via composite transport | Worker/system | Portal, Email (host mail/SMTP), WhatsApp approved Meta template, SMS.ir; retry closure math | DRAFT |
| WF-NOT-04 | Delivery state, retry & failure visibility | Admin/system | bounded test history (25 rows: handed_off/uncertain/failed with retry_of), logs | DRAFT |
| WF-NOT-05 | WhatsApp booking-group lifecycle | System/Meta webhook | Post-commit confirmed-intro action, unique ledger, bounded retries, signature-verified webhook, invite/welcome state | DRAFT |
| WF-NOT-06 | Template governance / Meta creation | Owner/operator via workflow | Manifest of 10 allowlisted events fa/en; dry-run/apply missing only; ~2s pacing; approval never assumed; no deletion automation | DRAFT |
| WF-NOT-07 | Booking coordination broadcast | System | One per request+teacher, active/ready/eligible/no-decline, skip resolved/offered/waiting, durable receipt lock | DRAFT |

## 11. Classroom (WF-CLS)

| ID | Workflow | Actors / trigger | Authority / evidence | Status |
|---|---|---|---|---|
| WF-CLS-01 | Class access / Meet link availability | Student/Teacher; around class time | Google Meet/Calendar integration; portal projection | DRAFT |
| WF-CLS-02 | Calendar projection / recovery | System/worker/Admin | Calendar projection dispatcher/worker, recovery workflow | DRAFT |
| WF-CLS-03 | Attendance confirmation | Teacher/Admin | Canonical occurrence locks, exact-version evidence, replay semantics | DRAFT |
| WF-CLS-04 | Class evidence & record diagnostics | Admin (permission-gated) | Record diagnostics read-only interface, signed Inspect context, source-failure isolation, Markdown report | DRAFT |
| WF-CLS-05 | Attendance absence / reschedule notice | Teacher/Admin | Absence/confirmation labels; portal-only reschedule notices | DRAFT |

## 12. Recordings (WF-REC)

| ID | Workflow | Actors / trigger | Authority / evidence | Status |
|---|---|---|---|---|
| WF-REC-01 | Recording consent / start | Teacher/Student/recording pipeline | Consent lifecycle; provider recording; Meet evidence | DRAFT |
| WF-REC-02 | Upload / archive | Device/service → recorder-archiver → storage | Original retained until verified archive; interruption recoverable | DRAFT |
| WF-REC-03 | Playback access | Authorised Student/Teacher/Admin | Playback gateway, exact displayed recording binding, permission check, replay markers | DRAFT |
| WF-REC-04 | Retention / deletion / legal hold | System/Admin | Migration 102 retention policy, archival, consent withdrawal | DRAFT |
| WF-REC-05 | Recording failure/incident | Admin/system | Runbook `docs/MEET-RECORDING-RUNBOOK.md` | DRAFT |

## 13. Administration (WF-ADM)

| ID | Workflow | Actors / trigger | Authority / evidence | Status |
|---|---|---|---|---|
| WF-ADM-01 | Overview / Needs Attention & Coverage Clock | Admin read | `AcademyClock`, `AcademySnapshotReadService`, attention inbox, read-health states | DRAFT |
| WF-ADM-02 | Enrolments ledger operations | Admin; quick actions | Academy Enrolments tab, quick actions dialogs, scroll/disclosure restore, capability gating | DRAFT |
| WF-ADM-03 | Configuration Centre lifecycle | Admin with config capabilities | Draft → preview → publish/restore; validation, stale conflict, reason, sensitive confirm, audit; REST/CLI delegates | DRAFT |
| WF-ADM-04 | Operational config automation (REST/CLI) | Authorised automation | Same service as UI; `dry_run`, `expected_versions`, `idempotency_key`, `confirm_sensitive` | DRAFT |
| WF-ADM-05 | Guarded production corrective command | Operator via protected workflow | Report → verified DB export → fingerprint → confirm token → execute → audit | DRAFT |
| WF-ADM-06 | Diagnostic read-only workflows | Admin/operator | Release, OAuth, static serving, intro preflight, post-intro enrolment diagnoses; hardened extended release diagnostic (PR #1375 reviewed/approved exact `659a1c6d`, merged/deployed `main-8f9d044a2447`, production run `51915157135`) | Sanitized aggregate migration/finance/attendance evidence with isolated bootstrap/no decrypt/no writes; `ORP-DATA-001`/`ORP-CLS-001`/FIN assurance evidence only (findings OPEN; record `36`) | DRAFT — hardened extended diagnostic deployed/operated |
| WF-ADM-07 | Deployment and rollback | OpenCode/GitHub Actions | PR gate, RCA, deploy-production, maintenance deactivation | DRAFT |
| WF-ADM-08 | Backup and restore | Host cron/operator | Nightly point, keep 2, optional offsite; operator restore under maintenance | DRAFT |
| WF-ADM-09 | Publish articles / legal pages | Operator via protected workflow | Dry-run/publish, slug-bound, pre-image backups, no create/delete | DRAFT |
| WF-ADM-10 | Purge go-live test data (one-shot) | Operator via protected workflow | Documented window (`2026-11-23`), report/export/fingerprint/token, one-shot marker | DRAFT |

## 14. State machines to verify in Phase 2

The following are the critical complex entities. Exact enum values must be confirmed from schema and
code in Phase 2 before transitions are declared normative.

### 14.1 Booking request / intro lifecycle (expected shape)

```text
submitted/unresolved
  -> coordinating/offered (teacher offers; hold/priority rules)
  -> confirmed (one teacher; Meet/calendar created)
  -> awaiting outcome -> delivered | no_show
  -> post-intro preparation (if delivered) -> closed
  -> waiting_list (retirement) -> reactivation -> unresolved
  -> cancelled (release hold/calendar) / expired
```

**Transitions to verify:** offer expiry vs confirmation race; decline→re-offer same/new set; hold
extension/expiry; cancellation after window ended; delivered intro reschedule refusal; no-show
reversal; privacy-erased requests; waiting-list notice timing. **Suspected risky conditions:**
partially updated booking/Meet/calendar records if external call fails after DB commit; delayed
payment after closure; conflicting confirmed occupancy.

### 14.2 Post-intro preparation and conversion

```text
prepared/ready -> slot held -> offer/checkout issued -> viewed
  -> paid (settlement verified) -> activation pending -> active enrolment/term
  -> expired -> (reopen/reissue if permitted)
  -> exception (teacher_unavailable, historical_occurrence_evidence_missing,
     activation failure, payment unreconciled)
  -> resume recovery (attempts appended) -> ready/active or exception
```

**Transitions to verify:** resume from each incomplete step; recovery reuse/no duplicates; first
class move pre/post activation; recovery never claiming success without final-state proof.

### 14.3 Direct-term enrolment

```text
direct enrolment (direct_source=operator_term_renewal)
  -> canonical Term created/activated -> teacher assignment -> 12 canonical sessions
  -> direct recurring pattern -> offer issued (full | two_instalments)
  -> [resend different plan -> supersede unpaid offer via changePlan]
  -> paid/settled -> activation worker claim -> bind entitlement -> recurring establish
  -> funded/active term
```

**Transitions to verify:** unpaid supersede; offer paid near deadline; duplicate settlement replay;
teacher mismatch/sessions incomplete/fundability refusals; concurrent schedule release; historical
import routing.

### 14.4 Enrolment / Term / canonical lessons

```text
prospective -> active/current -> completed/closed/archived
canonical lesson: draft/authorised -> scheduled (version) -> delivered/cancelled/absent/rescheduled
```

**Transitions to verify:** exactly-once activation per conversion authority; stray unscheduled
lessons; all-unscheduled integrity warning; cancellation rollback/retry; schedule-version checks;
term renewal pattern reuse without changing old lessons.

### 14.5 Offer / checkout / payment / instalment

```text
offer (issued/live/superseded/expired) -> checkout (pending/completed/expired)
payment (pending/succeeded/partially_refunded/refunded/failed/disputed)
instalment plan (due/paid/overdue/...) -> refund request -> refund state
```

**Transitions to verify:** duplicate/out-of-order webhooks; expired booking payment; partial
payments; failed refunds; manual corrections; delayed webhooks; currency rounding; provider state
vs internal record mismatch.

### 14.6 Recording lifecycle (verify against migration 102 and services)

```text
consent pending/granted/denied/withdrawn -> recording expected/in_progress
  -> uploaded/archiving/archived/playback-available
  -> retention-expired/deleted or legal hold
failure: upload interrupted / archive failed / provider unavailable (original retained)
```

**Transitions to verify:** consent withdrawal mid-recording; archive verification before original
cleanup; playback authorization/version binding; retention purge; recording service outage.

### 14.7 Notification delivery

```text
event published -> outbox row (unique key) -> pending/conditions reevaluated
  -> claimed/inflight -> handed_off | uncertain | failed (bounded retry) -> delivered/abandoned?
  -> suppressed (obsolete conditions/transaction completed/cancelled)
```

**Transitions to verify:** provider accepted but delivery failed; portal/email/WhatsApp/SMS
independent outcomes; cutover single-delivery guarantee; admin test only to admin contacts.

## 15. Phase 2 completion checklist

- [ ] Every workflow has verified actors, triggers, states, transitions, outcomes and owner.
- [ ] Every invalid/missing transition, contradictory state or partial-update risk is recorded in
      `08-AUDIT-FINDINGS.md` or explicitly ruled out.
- [ ] Every critical workflow is linked to approved business rules and testable invariants.
- [ ] Administrator resolves policy questions in `04-BUSINESS-RULES.md` §8.
- [ ] Independent reviewer verifies completeness and challenges assumptions.

## 16. Administrator Testing and Feedback workflow notes (2026-12-27)

Record [`41`](41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md) registers ATF-001–058
against existing workflow families; no new workflow IDs or count increase are created at
registration (13 families / 82 workflows). ATF-053 implementation was externally assigned to session
`ses_d4960ff8fffddWW9su8zO7TqEK` / PR #1409 and PR #1412, merged/deployed to `main-6ba8f804` via
run `52106420796`; post-deploy diagnostic `52111516570` SUCCESS; final protected test `52118646285`
returned `provider_accepted=true` / `provider_code=0` for both templates (no 104/114) after the
approved Iranian test recipient was saved through the authorised Notifications admin form and the
Administrator confirmed both SMS received; post-success report `52118743085` found 0 candidates;
ATF-053 is operationally verified/closed (ATF 1/58; record `44`); ATF-054–058 notification
administrative management gaps are recorded in coordination record `43`. Pending changes:

- **WF-INT-04 / WF-LES rescheduling (ATF-040/041/042):** proposed removal of second online Student
  acceptance is governed by open **Q-9** and draft **BR-018**; current `decideForStudent()` pending
  semantics remain in force until Administrator confirmation. Notifications/affected parties,
  calendar update/recovery, conflict/timezone/audit and replacement eligibility must remain.
- **WF-CLS / WF-REC classroom pathways (ATF-045–052):** draft **BR-045** requires provider/tenant
  evidence and mandatory operational tests; recording containment and consent safeguards remain
  active; no workflow/capture enablement by registration.
- **WF-ACC-01/02/04/05 onboarding (ATF-001):** draft **BR-056** separates profile, WP account,
  portal access, booking/enrolment and financial obligations; profile-only plus account-onboarding
  invitation/link reuse existing claim/principal authorities.
- **WF-PAY/WF-ADM Finance exception recovery (ATF-002–004 / ORP-FIN-008):** statement-draft
  snapshot refusal must preserve exact Lesson scope and operator repair guidance; no snapshot
  fabrication or silent closure.
- **WF-REN/PIC/WF-NOT waiting list (ATF-027/034/035):** Q-11 discount authority must be enforceable
  before sending the approved invitation; Q-5 delivery assurance remains.
- **WF-NOT notification administration (ATF-054–058 / ATF-053 coordination):** notification template
  bulk lifecycle reachability, admin concurrency/sensitive-event guard consistency, test-delivery
  safety, SMS.ir template readiness/contract visibility and exact notification retry revalidation
  are registered administrative-management gaps; no provider/cutover change is authorised by
  registration and ATF-053 is operationally verified/closed (PR #1409/#1412, deployed `main-6ba8f804`,
  post-deploy diagnostic `52111516570` SUCCESS, final protected test `52118646285` provider-accepted
  both templates with `provider_code: 0`/no 104/114, Administrator confirmed both SMS received,
  post-success report `52118743085` 0 candidates; record `44`).
