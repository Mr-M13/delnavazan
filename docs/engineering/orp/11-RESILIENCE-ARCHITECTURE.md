# DZN-ORP-001 — Resilience Architecture

**Phases:** 7–9 target architecture (proposed; implementation pending evidence and approved
remediation)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17

This document defines the target resilience architecture for Delnavazan, proportionate to a small
academy and built on existing platform components. It is a design and verification blueprint, not a
claim that these controls are already implemented. Each section notes current evidence/gaps.

## 1. Design principles

1. **Systemic integrity:** critical operations use database transactions for local atomicity and
   durable workflow state/outbox/compensation for external side effects.
2. **Idempotency by design:** every externally retried or duplicate-capable operation has a stable
   idempotency key and replay-safe handler.
3. **Monitor outcomes, not only infrastructure:** business invariants and incomplete operations are
   first-class health signals.
4. **Safe autonomous recovery:** only deterministic, verified, bounded recovery runs automatically;
   ambiguous financial, entitlement or conflicting business cases escalate.
5. **Proportionate operations:** reuse WordPress/plugin services, cron/workers, MariaDB, existing
   dashboard and GitHub workflows; avoid unnecessary microservices, duplicate engines or expensive
   monitoring stacks.
6. **Auditable by default:** every automatic and administrator recovery leaves immutable evidence.

## 2. Transactional and durable operation model

| Concern | Target pattern | Current evidence / gap |
|---|---|---|
| Local multi-row writes (booking confirmation, enrolment activation, payment recording, config publish, cancellations/reschedules) | Single DB transaction with row/index locks and invariant re-check; commit only complete logical state; reject stale versions | Many existing services/contracts use transactions/locks; Phase 3 audit must verify every critical path and boundary, especially external calls inside transactions. |
| External side effects (Meet/Calendar, Meta, Stripe refunds/checkout, SMS/email, archive upload) | Commit local intent + durable outbox/worker state; perform external call with idempotency key; record accepted/uncertain/failed outcome; retry/compensate via bounded policy | Notification outbox, direct-term activation worker, calendar projection, delivery receipts exist in parts; prior register NOT-01/OPS gaps; full coverage pending audit. |
| Crash/restart | Worker claims with lease/lock; stale lease recovery; state remains resumable; no duplicate outcomes. Expiry of a lease does **not** prove an external call did not happen. Apply the §5 single ordered decision rule before reclaiming work: containment/current eligibility first, then outcome classification, then permitted replay/repair; any unknown outcome not meeting all exact-request replay conditions gets a durable block/next-dispatch guard **installed and verified before any worker restart/reclaim**, then Level 3 review. The exact-request exception never overrides containment or a now-obsolete action. | Some workers have claims/unique ledgers (e.g., direct_term_activation_jobs, per-confirmation group ledger, receipt locks); enumerate all workers in Phase 1/3 and test FS-03/FS-08. |
| Partial failure | Explicit error state persisted; incomplete operation visible; safe retry/resume; compensation where needed | Recovery attempts already exist for post-intro; unified failed-operation register/reconciliation is target Phase 8. |
| External call timeouts | Explicit connect/read timeouts, retry budgets/backoff, circuit/rate awareness for provider errors | Verify each integration in Phase 3; FS-12 test. |

## 3. Idempotency matrix (target coverage)

| Operation | Idempotency key / guard | Expected duplicate behaviour | Verification |
|---|---|---|---|
| Stripe webhook processing | Provider event ID + payment/intent linkage; persisted processed-event record | No-op/replay; no duplicate payment/refund/settlement event | FS-02, unit/integration tests |
| Booking confirmation / Teacher claim | Request ID + teacher/claim guard + unique occurrence/occupancy constraints + transaction | One winner/confirmation; loser clean refusal; no duplicate Meet/Calendar | FS-04, concurrency tests |
| Post-intro / direct enrolment activation | Checkout/offer/conversion authority + activation job/claim; unique term/enrolment/lesson constraints | No second activation/term/lessons | FS-03, replay tests |
| Canonical lesson generation | Term + `canonical_sequence` uniqueness + schedule authority | No duplicate sequence; stray lessons detectable/recoverable | Phase 3/4 |
| Refund execution | Refund request ID + provider idempotency key + amount guard | No over-refund/duplicate provider refund | FS-02, refund concurrency |
| Scheduled jobs/reminders | Event/job key + due-time/reference check; claim lock | One logical dispatch; reschedule recompute; obsolete suppressed | Phase 3/4 |
| Notification delivery | Outbox unique event key + recipient claim/receipt lock + durable dispatch attempt/ambiguity guard | No double delivery; follow §5 ordered rule: retry confirmed pre-acceptance non-delivery, or unknown hand-off only when every exact-request condition is proven and action still eligible; otherwise guard blocks dispatch before worker reclaim/restart and Escalates Level 3 | Notification tests; prior NOT-02 risk |
| Admin commands/config publish | Idempotency key + expected version + capability/nonce | Double submit → one outcome/audit | FS-13, config tests |
| Calendar projections | Schedule version/event key + ordered revision | No duplicate/out-of-order stale revisions | Phase 3/4 |
| Playback marker writes | Recording/user/version guard | No lost/corrupted markers under concurrency | Prior OPS-05; Phase 4 |

## 4. Standard error handling and logging

Target error model:
- **Classification:** validation/refusal (user-actionable, no retry), transient dependency
  (retryable only after external outcome classification per §5: confirmed pre-acceptance failure or
  the exact-request verified provider-idempotency rule), permanent provider/config error (no blind
  retry; escalate), conflict/concurrency (re-evaluate state), integrity/invariant violation
  (contain, level 4), security/authz refusal (audit, never retry automatically). Unknown external
  outcomes are never classified retryable by the error category alone.
- **Structured log fields:** timestamp UTC, correlation ID, subsystem, operation, affected entity
  type/reference (no unnecessary PII), outcome, error category/code, retry/attempt count, recovery
  status. Redaction of secrets/tokens/payment data/recording URLs/personal data.
- **Retries:** bounded attempts, exponential backoff with jitter where appropriate, provider-aware
  limits; dedupe/idempotency keys are not retry authority by themselves—every retry must pass the
  §5 outcome/retry rule; exhaustion moves operation to failed/dead-letter state visible to
  administrators.
- **Correlation:** propagate correlation ID from webhook/request through workers, external calls and
  audit events so an incident can be reconstructed.

Current state: migration/workers/exceptions exist; Phase 3 audit must identify silent catches,
inconsistent logging and missing correlation. Phase 6 implements standard helpers; Phase 7
operationalises them.

## 5. Reconciliation engine (Phase 8 target)

A scheduled reconciliation service compares authoritative sources and records discrepancies as
structured findings; it never assumes internal records are correct.

| Domain | Comparison | Automatic level guidance |
|---|---|---|
| Financial | Stripe authoritative payments/refunds/payouts vs internal payment/offer/instalment/refund records and entitlement | Deterministic missing local projection of verified provider payment/refund may be Level 2 after strict checks; amount/currency/status mismatch → Level 3; unknown/ambiguous external outcome → apply §5 ordered decision rule (Level 3 ambiguity unless every exact-request replay condition is proven and action remains eligible); potential corruption → Level 4 containment. |
| Enrolment | Post-intro: accepted arrangement + eligible verified payment vs enrolment/Term/status. Direct-term: `direct_source=operator_term_renewal` + eligible verified payment vs the exact existing Term (which may already be funded after a partial bind), 12 canonical sessions, teacher and recurring/settlement state (no accepted arrangement required for that scoped marker). | Missing deterministic records with unambiguous authority and valid eligibility may resume/replay existing activation checkpoints (Level 2) using the applicable authority: post-intro continuation/activation or direct-term settlement/activation service (claim → idempotent bind/reuse of matching funding → establish/reuse recurring enrolment). The settlement path does not create lessons; missing academic records or a conflicting bind → Level 3. Verify payment, reuse matching committed steps, no duplicate funding/entitlement, verify final state, notify. Paid recovery must never fall through to an unpaid invitation/collection path. Teacher conflict/ineligibility → Level 3. |
| Scheduling | Active enrolments vs expected lessons/pattern; occupancy vs confirmed classes | Missing lesson generation from valid authority may be Level 2 (idempotent) only on the owning academic/schedule path, not through the direct-term settlement path; overlap/conflict → Level 3/4 containment. |
| Notifications | Expected domain events/recipients vs outbox/generated/receipt state | Apply §5 ordered rule: Level 1 retry only for confirmed non-delivery/transient failure before provider acceptance, or unknown outcome satisfying every exact-request condition while action still eligible. Hand-off accepted/unknown/ambiguous not meeting all conditions (or now obsolete/contained) → durable guard before worker reclaim/restart + Level 3 review; never blind resend (local outbox key is not provider dedupe; see prior NOT-02). |
| Attendance | Classroom activity/outcome evidence vs attendance records | Deterministic projection from canonical evidence Level 2; contradictions Level 3. |
| Recording | Expected recording/consent/retention vs processing/archive/storage state | Apply §5 ordered rule: retry Level 1 only when upload/archive did not accept or every exact-request condition is proven and action still eligible; unknown upload/archive without proof requires verification from preserved original/archive evidence + Level 3 review—never blind duplicate upload; containment/obsolete retention action suppresses replay; deterministic internal archive reprocessing preserving original Level 2; missing/lost/corrupt recording or privacy conflict Level 3/4. |
| Background processing | Pending/incomplete operations vs worker activity/heartbeats/leases | Apply §5 ordered rule; stale lease alone is not retry authority: Level 1 only for work proven to have no external side effect, confirmed non-acceptance, or every exact-request condition proven while action still eligible; unknown external side effect or repeated failure → guard installed before worker restart + durable ambiguity/dead-letter + Level 3 review or Level 4 containment as below. |
| Data integrity | Records vs business invariants (overlaps, orphans, duplicate activations, entitlement mismatches, orphaned bookings) | Read-only detection always; repair only deterministic Level 2 with explicit rule; structural/financial/security issues Level 3/4. |

### Recovery levels

**Single ordered decision rule — sole authority for every retry/repair decision in ORP docs.**
Apply these steps in order before every automatic retry, repair, worker reclaim or replay; other
documents reference this rule rather than restating a conflicting version:

1. **Containment and current eligibility first (hard gate).** If the workflow/entity is contained
   (potential corruption, security incident, repeated recovery failure, Level 4), or a business
   state change makes the original external action obsolete/cancelled/superseded, or the operation
   is otherwise no longer current/eligible, **do not replay or repair that external action**.
   Suppress/record/escalate as appropriate. Provider-idempotency proof never overrides containment
   or obsolescence.
2. **Classify the external outcome.** Determine whether it is: (a) **confirmed not applied** (for
   example connection refused before send, provider definitive rejection), (b) **confirmed
   applied/known outcome**, or (c) **unknown** (timeout after dispatch, crash after provider
   acceptance, expired lease with no provider proof, accepted-then-ambiguous). Unchanged local
   intent, an expired lease or a local idempotency/outbox key does not by itself prove the provider
   did not act.
3. **Choose the permitted action.**
   - **Confirmed not applied + still eligible:** bounded Level 1 automatic retry.
   - **Confirmed applied/known outcome + still eligible:** reconcile/project the known result; use
     Level 2 verified automatic internal repair only where deterministic with no unknown external
     mutation replay.
   - **Unknown + still eligible/not contained:** automatic provider-backed replay at Level 1 is
     allowed **only if every exact-request provider-idempotency condition below is proven and
     recorded**. Otherwise install and verify a durable block/next-dispatch guard **before any
     worker restart/reclaim**, and route to Level 3 ambiguity review.
   - **Unknown/obsolete/contained:** never automatically replay; suppress or escalate; Level 4
     containment when corruption/security/repeated failure/uncontainable uncertainty applies.

**Exact-request provider-idempotency conditions (all required, checked after steps 1–2):** (1) the
operation is still current/eligible, not contained and not made obsolete by a business-state change;
(2) the exact external request is bound to a provider-side idempotency/deduplication guarantee that
covers that exact operation, endpoint resource and payload; (3) that guarantee is verified
available and still valid for the replay instant (not expired, not merely a generic provider
feature statement, not inferred from a local key); (4) the replay sends the identical idempotency
key and semantically identical request; and (5) the provider's post-replay result/state can be read
and verified, with a mismatch or rejected duplicate escalated rather than retried again. If any
condition is unverified or unavailable, the outcome remains unknown and goes to Level 3—never
Level 1. An expired lease, outbox row, event ID or local dedupe key never qualifies. The same
ordered rule applies uniformly to notifications, recordings, calendar projections, refunds and
other external mutations.

- **Level 1 — automatic retry:** transient connection/API failures confirmed not to have been
  accepted by the external system, or an unknown outcome meeting every condition of the exact-request
  provider-idempotency rule above (and not barred by step 1 containment/eligibility); unchanged
  intent, bounded retries/backoff.
- **Level 2 — verified automatic repair:** deterministic missing record/incomplete internal
  operation where an authoritative source/checkpoint makes the intended outcome unambiguous and no
  unknown external mutation is replayed; strict preconditions, idempotency, concurrency lock, audit,
  post-recovery validation.
- **Level 3 — administrator approval / ambiguity review:** financial discrepancies, conflicting
  decisions, entitlement corrections, unknown/ambiguous external outcomes not meeting all
  exact-request conditions, and partial checkpoint recovery needing a decision. Dashboard/exceptions
  queue presents evidence, durable ambiguity guard and safe actions; requires explicit approval and
  note; no automatic replay while unresolved.
- **Level 4 — containment/engineering intervention:** potential corruption, security incident,
  repeated recovery failure, or uncertainty that cannot be safely constrained by a durable
  ambiguity guard. Stop automatic mutation; preserve evidence; contain affected workflow.

### Safe recovery lifecycle

1. Detect comparison discrepancy with context and severity.
2. Apply the single ordered decision rule above **before** choosing a level or touching work:
   containment/current eligibility first; then classify external outcome; then select permitted
   action. For unknown outcomes not meeting every exact-request condition (or now obsolete/
   contained), install and verify the durable block/next-dispatch guard before any worker restart
   or work reclaim, then escalate (Level 3 ambiguity or Level 4 containment as applicable).
3. Verify preconditions and authoritative truth as of a bounded time.
4. Acquire concurrency/idempotency lock; re-check state inside lock.
5. Execute bounded retry or repair with correlation ID and audit event only when the ordered rule
   and level authorise it; otherwise retain durable ambiguity/block state and escalate.
6. Validate expected final state/invariants after execution; do not trust "no exception" alone.
7. On success clear/reconcile discrepancy; on failure increment attempt count, retain context, route
   to dead-letter/exception queue and escalate.
8. Never loop indefinitely; repeated failures escalate automatically (Level 4).

### Dead-letter / failed-operation register

Every non-complete durable operation is visible with: operation ID/type, correlation ID, affected
entity references, authoritative source, first/last failure time, error category/code, attempt
count, last attempt result, recovery state, safe actions available, and audit history. Operations
remain detectable until verified resolved or explicitly dismissed with reason.

### Example: failed enrolment recovery (normative example)

Trigger: verified payment exists for a delivered intro or direct-term renewal, but
enrolment/Term/lessons are missing or incomplete. The applicable authority depends on the origin:

- **Post-intro:** accepted service arrangement + delivered intro/continuation authority. The
  resend-valid-invitation or reopen-unpaid-window step is allowed only when **no verified payment
  exists**; once payment is verified, recovery must resume payment settlement/activation, not an
  unpaid invitation window.
- **Direct-term:** `direct_source=operator_term_renewal` (no accepted arrangement) + the exact
  existing canonical Term with 12 canonical sessions for the correct Teacher and a direct recurring
  pattern. The settlement/activation service claim → `bindEntitlementToExistingTerm` (idempotent
  funding bind) → establish/reuse recurring enrolment (manual collection as applicable). It **does
  not create lessons**. A crash after a matching funding bind can leave the Term already funded and
  still require recovery; recovery replays or reuses the matching committed checkpoints and
  completes/reuses recurring enrolment. Missing academic records or a conflicting/duplicate bind
  escalate to Level 3; never regenerate lessons through the settlement path, and never use
  post-intro preparation or an unpaid payment link.

Steps:
1. Detect inconsistency via reconciliation (or administrator "Resume enrolment" for post-intro).
2. Confirm payment against authoritative provider/internal verified settlement record; never trust a
   browser return alone. Identify the conversion/settlement authority (post-intro vs direct-term).
3. Verify applicable eligibility: for post-intro, accepted arrangement/country/price/teacher/slot;
   for direct-term, direct marker, exact existing Term, 12 canonical sessions, teacher match,
   existing recurring pattern and current funding/bind state (do not require "unfunded" if a prior
   matching bind committed); in both cases absence of conflicting active enrolment/duplicate
   activation/conflicting funding bind.
4. Resume from the first incomplete checkpoint using the matching existing authority, replaying or
   reusing matching committed steps. Do not reopen an unpaid payment window or issue a second offer
   after verified payment; do not use post-intro continuation steps for direct-term. For direct-term,
   do not invoke lesson generation from the settlement path; any missing academic records escalate.
5. For post-intro, generate missing canonical lessons only through the owning academic/schedule
   path with unique sequence/constraints. For direct-term, complete/reuse the funding bind and
   recurring enrolment only; verify the Term's existing 12 canonical lessons are intact (if missing,
   escalate rather than generating through settlement).
6. Verify final state: post-intro funded active Term with 12 canonical lessons/pattern and correct
   teacher assignment; direct-term Term funded/bound exactly once, recurring enrolment established/
   reused, 12 canonical lessons intact, no duplicate activation/charges.
7. Dispatch required notifications only after commit; record delivery outcome.
8. If teacher conflict, ineligible arrangement, missing academic records, plan/price mismatch,
   conflicting bind or ambiguous payment, stop at Level 3 for administrator decision—never blindly
   change records until the error disappears.
9. Append immutable attempt/history and audit evidence with actor/correlation.

## 6. Monitoring and observability (Phase 7 target)

Four layers:
1. **Metrics:** availability/HTTP errors, request latency, DB health/connections/slow queries, PHP
   workers/resources, cron/worker heartbeat/lag, queue depth/oldest pending, storage, SSL expiry,
   provider latency/error rates.
2. **Logs:** structured, redacted, correlated, retained sufficiently for diagnosis; no secrets or
   unnecessary personal data.
3. **Traces/correlation:** request → transaction → outbox/worker → external call → audit/outcome.
4. **Business invariants/outcomes:** booking integrity, enrolment activation, lesson generation,
   payment reconciliation, instalment integrity, notification dispatch, classroom availability,
   recording pipeline, scheduled-job heartbeat.

At least one availability/alerting mechanism must be **independent of Delnavazan** so a site or
worker outage can still alert the administrator/operator (for example external uptime check on
public/synthetic health endpoint plus independent notification channel; exact mechanism to be chosen
proportionately in Phase 7). Email inbox placement is tracked separately from internal dispatch.

### Proposed SLO targets (targets, not current measurements)

| SLO | Proposed target | Measurement source (Phase 7 design) |
|---|---|---|
| Public availability | 99.9% monthly | External uptime probe |
| Financial integrity | No unexplained financial discrepancies | Daily reconciliation report/exception register |
| Duplicate financial processing | Zero | Idempotency/audit/reconciliation checks |
| Unauthorised data access | Zero | Access audit/permission tests/incident register |
| Conflicting confirmed bookings | Zero | Occupancy invariant scan |
| Eligible activation | 99.9% within 5 minutes of verified settlement | Activation timestamps/outbox lag |
| Notification dispatch | 99% within 5 minutes of intended dispatch | Outbox/receipt timestamps; inbox placement separate |
| Critical incident detection | Within 5 minutes | Probe/alert latency measurement |
| Backup RPO | 1 hour or better (validate against actual nightly schedule; likely requires more frequent DB backup than nightly for this target) | Backup manifest timestamps; Phase 9 decision if target changes or backup frequency increases |
| Critical recovery | Within 2 hours (RTO target) | Restore/recovery rehearsal measurement |

> Note: the current host backup tooling is a nightly rollback point plus manual points. A 1-hour
> RPO target is not met by nightly-only backups unless the actual arrangement provides more frequent
> verified copies; Phase 9 must either establish an achievable RPO (with Administrator approval) or
> implement more frequent incremental/log backup proportionate to cost. This is an explicit target
> validation item, not a claim.

### System Health dashboard (Delnavazan Operations Centre)

Target in existing dashboard (not a new external product):
- Overall platform availability and critical incidents.
- Financial integrity status and automatic recovery counts.
- Subsystem health: booking, enrolment, financial reconciliation, student portal, teacher portal,
  classroom/attendance, email delivery, WhatsApp delivery, recording processing, scheduled
  jobs/queues, database integrity, backup/recovery.
- Recent incidents: summary, affected records, error history, recovery attempts, safe admin actions
  (capability-gated).
- Last integrity scan time/result; last verified backup time/result.
- Honest unavailable/failed-source states—never invented "green".

## 7. Infrastructure resilience and DR (Phase 9 target)

- Back up database, application code, configuration, relevant uploads, integration configuration
  (without exposing secrets in docs) and operational docs; recordings/transcripts get their own
  storage/retention/backup strategy.
- Demonstrate restore into isolated environment with measured time; retain evidence in
  `13-DISASTER-RECOVERY-PLAN.md`.
- Deployment resilience: risk-based PR gate, migration compatibility checks, host lock, pre-deploy
  backup, post-deploy read-only smoke, guarded app-only rollback when DB unchanged, operator restore
  only for schema-changing failure. Low-risk presentation changes remain fast (RCA-2) without
  weakening safeguards.
- Single points of failure: host, DB, Pi/recorder, playback gateway, archiver, credentials, provider
  accounts, single admin/GitHub identity. For each: monitor + documented recovery; add redundancy
  only where proportionate and evidenced.

## 8. Current-state gap summary (to be validated by audits)

| Capability | Status at baseline (documented) |
|---|---|
| Guarded deploy + app-only rollback + DB backup on deploy | Implemented in repo/CI; rollback demonstrated in workflow logic, not yet exercised end-to-end under ORP |
| Nightly host rollback point | Implemented/in repo; host state and latest point unverified; restore rehearsal not evidenced under ORP |
| Transactional booking/settlement notification pieces | Partial; coverage/root causes pending audit |
| Post-intro/admin resume recovery | Exists for post-intro with immutable attempts; not yet unified across all domains |
| Reconciliation engine across 8 domains | Not yet built |
| Unified failed-operation/dead-letter register | Not yet built (prior OPS-03) |
| Central structured logging/correlation/redaction | Partial; standard pending Phase 6/7 |
| Independent availability alerting | Not verified/pending Phase 7 |
| System Health dashboard | Target Phase 7; current Overview has Needs Attention/Coverage Clock and snapshot, not full health |
| SLO measurement | Targets defined; measurement not yet built |
| Restoration demonstration | Outstanding Phase 9 |

## 9. Anti-goals

No unnecessary microservices, no replacement of MariaDB/WordPress without evidence, no second
notification engine, no parallel booking/enrolment implementation, no enterprise monitoring suite
without justification, no new generic abstraction layers unless they directly reduce a confirmed
defect class.
