# DZN-ORP-001 — Business Rules Catalogue

**Phase:** 2 — Business rules, workflows and invariants (draft working catalogue; not yet approved)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17

> **Status note:** Rules below are extracted from repository documentation, governance,
> configuration authorities and tests as working statements to verify in Phase 2. They are **not
> approved academy policy** until traced to an authoritative source and, where ambiguous, confirmed
> by the Academy Administrator (Hamed). Where code and policy may disagree, the discrepancy becomes
> an audit finding rather than a silent interpretation.

## 1. Rule format

| Field | Meaning |
|---|---|
| ID | Stable `BR-NNN` identifier |
| Statement | Testable rule |
| Scope | Domain/subsystem |
| Source | Policy/doc/config/code/test reference |
| Exceptions | Documented or suspected exceptions |
| Enforcement | Authoritative component or manual control |
| Verification | Evidence/test/status |
| Owner decision | Needed when policy ambiguity exists |

## 2. Core booking and scheduling rules

| ID | Statement | Source (baseline) | Exceptions / open questions | Status |
|---|---|---|---|---|
| BR-001 | A Teacher cannot have conflicting confirmed classes/bookings; compatible confirmed occupancy must not overlap. | Mandate example; booking slot-conflict runtime suite; booking guards | Holding/reservation vs confirmed semantics; buffer/availability rules; timezone basis | Draft — verify |
| BR-002 | Dates and times are displayed in the applicable local timezone for the viewer/academy policy while stored instants remain absolute (UTC/server reference); a Student timezone change does not move the class time. | Mandate example; `AcademyClock`, dual-timezone unit, timezone unit tests | Academy dominant clock vs learner slot timezone; DST boundaries; Persian calendar display | Draft — verify |
| BR-010 | Only eligible active/ready/accepting (or limited) Teachers with effective eligibility for the requested instrument's introductory Course may receive/claim an introductory request. | AGENTS.md coordination notification description; allocation contracts | Eligibility overrides; instrument/course scope; teacher-wide vs course scope | Draft |
| BR-011 | The first valid Teacher claim/confirmation for a request wins; later concurrent claims must fail cleanly without double confirmation. | Booking stress/fairness suite; first-come-first-served claim authority | Race with offer expiry/T−12h gate | Draft |
| BR-012 | Teacher introductory offer windows use the documented 4h–24h formula with T−12h terminal gate and hold exception (distinct from the post-intro five-week payment window). | AGENTS.md `booking-offer-window-unit.php`; `post-intro-payment-window-unit.php` | Exact hold exception/cap semantics and frozen legacy expiry boundaries to verify | Draft |
| BR-013 | Teacher priority offers follow the documented first-offer/normal fall-through ordering and 8h/T−12h cap; re-offers are versioned and must not re-offer the same declined set, while new sets may be re-offered with sticky declines respected. | AGENTS.md priority/reoffer units | Sticky decline tenure | Draft |
| BR-014 | A sole-teacher hold is extended rather than expired prematurely, sends one hold alert, and terminal expiry/decline rules apply; a decline is not a hold. | AGENTS.md sole-teacher-hold unit | — | Draft |
| BR-015 | A terminal offer window or no-match referral may retire a request to waiting list; reactivation writes a fresh requested time for the next occurrence of the original weekday/time and returns it to unresolved. | AGENTS.md waiting-list rules | Which referrals auto-retire vs require manual intake | Draft |
| BR-016 | Booked introductions can be cancelled/rescheduled/allocated only through canonical authorities and within occurrence-history rules; a delivered introduction is history and cannot be rescheduled by intro-reschedule commands. | AGENTS.md post-intro rules; intro cancellation contract | Administrator "Attest historical occurrence" correction path | Draft |
| BR-017 | Cancelling an introduction whose scheduled window ended releases its active continuation hold (no-op without active case/reservation) without opening a case. | AGENTS.md cancellation releases hold | — | Draft |

## 3. Payments, finance and enrolment rules

| ID | Statement | Source (baseline) | Exceptions / open questions | Status |
|---|---|---|---|---|
| BR-003 | Eligible completed payments activate the agreed enrolment/term arrangement; activation occurs only after verified settlement and only once per conversion authority. Post-intro uses the accepted service arrangement/continuation authority; direct-term uses `direct_source=operator_term_renewal` and binds funding to the existing canonical Term without an accepted arrangement (never through post-intro invitation/preparation steps). | Mandate example; direct-term and post-intro settlement/activation docs | Manual collection mode, historical imports | Draft — verify |
| BR-006 | Repeated payment events/webhooks never create duplicate financial records or duplicate financial outcomes; verified refund/chargeback events are retained/traceable and reconciled deterministically when their relationship becomes available. | Mandate example; idempotency tests/contracts; prior register PAY/STATE items; 2026-12-26 direction (`34`) | Q-8 approved Option A with safeguards (A-16.4, record `38`): scoped corrective Finance workflow, no money movement, secondary independent authorisation for balance-affecting mappings, SLAs; implementation merged in PR #1388 `7e2be330` (reviewed head `5411ac76`, temporary DeepSeek review APPROVED exact, not GPT-6.2 approval), pending canonical deploy/verification; triage-only monitoring remains until verified | Draft — remediation merged/deployed PR #1372; Q-8 policy approved A-16.4; PR #1388 merged pending deploy/verification; findings OPEN pending formal/cross-model verification (FIN-004 PR #1389 `75f1945d`, FIN-005 PR #1390 `bb7e0aaa`, FIN-007 PR #1391 `dc55c4bd` merged pending deploy/verification; FIN-006 PROPOSED `ORP-REM-039`); extended diagnostic `51915157135` (`36`) |
| BR-020 | An expired or closed booking must not be silently reactivated by a delayed payment; payment after closure is handled as a financial exception under policy (refund/credit/manual decision), not automatic reinstatement. | Mandate example | Q-1 approved Option A (A-16.1, record `38`): staff-initiated full refund to original method default, no auto reactivation/credit/waiver, authorised decision/reason/audit, SLA 5 business days (1 business day duplicate/incorrect charge); `ORP-FIN-001` containment deployed PR #1369; new finance review findings ORP-FIN-004..007 OPEN | Draft — containment deployed; policy approved A-16.1 |
| BR-021 | Payment plan (`full` vs `two_instalments`) is chosen by the operator at direct-renewal creation or link send; resending with a different plan supersedes an unpaid issued offer through canonical `changePlan` instead of creating a second offer. A post-intro payment invitation window is five weeks (35 days) after the introductory occurrence boundary (frozen legacy 30-day/6-day expiries preserved), not the Teacher offer 4h–24h window. | AGENTS.md direct-term rules; `platform/tests/post-intro-payment-window-unit.php` | Paid offer plan changes; frozen legacy expiries; `ORP-ENR-004/006` remediation approved A-16.5 and merged in PR #1377 `18d6dadc` (reviewed head `5a52f8ee`, temporary DeepSeek review APPROVED exact, not GPT-6.2 approval); findings OPEN pending canonical deploy/formal verification | Draft — remediation merged PR #1377 pending deploy/verification |
| BR-022 | Instalment deadlines derive from `InstalmentDeadlinePolicy` over the direct pattern; instalment totals must reconcile with the agreed amount (including currency/rounding rules). | AGENTS.md; mandate INV-006 | Q-2 approved Option A (A-16.2, record `38`): gross paid minor-unit refunds, platform absorbs fees, instalments per paid amount, no conversion/credit; successor Term deadline `ORP-ENR-004` OPEN, remediation merged in PR #1377 `18d6dadc` (reviewed head `5a52f8ee`, temporary DeepSeek review APPROVED exact), pending canonical deploy/formal verification | Draft — policy approved A-16.2; remediation merged PR #1377 pending deploy/verification |
| BR-023 | Regional prices come from `RegionalPricingService` append-only effective rows for the Student's country; publishing changes is prospective and audited through Configuration Centre. | AGENTS.md pricing delegate | Grandfathering existing offers/invoices vs prospective changes | Draft |
| BR-024 | Refunds cannot exceed the refundable captured amount; completed refunds and accepted chargebacks both consume remaining refundable exposure; pending/failed/deferred/reversed facts never count; failed refunds/currency mismatches/ambiguous facts are visible and reconcilable; no silent currency conversion; manual financial corrections require Administrator authority and audit. | Mandate INV-007; finance services; 2026-12-26 direction (`34`) | Q-2/Q-7/Q-8 approved Option A (A-16.2/A-16.3/A-16.4, record `38`); remediation merged/deployed PR #1372; consolidated GPT-6.2 review found ORP-FIN-004..007 OPEN; FIN-004 PR #1389 `75f1945d`, FIN-005 PR #1390 `bb7e0aaa`, FIN-007 PR #1391 `dc55c4bd` merged pending deploy/verification, FIN-006 PROPOSED `ORP-REM-039`; formal verification pending | Draft — policies approved A-16.2/3/4; remediation deployed/merged pending verification; findings OPEN |
| BR-025 | Every financial transaction/event is traceable to its authoritative payment record and resulting entitlement; verified out-of-order refund/chargeback facts are retained with digest-only evidence and audit trail; discrepancies are investigated, never assumed correct. | Mandate INV-003; financial audit requirement; 2026-12-26 direction (`34`) | External provider records vs internal ledger; Q-8 approved Option A with safeguards (A-16.4, record `38`), implementation merged in PR #1388 `7e2be330` (reviewed head `5411ac76`, temporary DeepSeek review APPROVED exact), pending canonical deploy/verification; triage-only monitoring until verified; finance review findings ORP-FIN-004..007 OPEN (FIN-004 PR #1389 `75f1945d`, FIN-005 PR #1390 `bb7e0aaa`, FIN-007 PR #1391 `dc55c4bd` merged pending deploy; FIN-006 PROPOSED) | Draft — remediation merged/deployed PR #1372; policy approved A-16.4; PR #1388 merged pending deploy/verification; formal verification pending; extended diagnostic `51915157135` (`36`) |
| BR-026 | Promoting a direct-term (`direct_term`) offer is refused with controlled code `promotion_unavailable_for_direct_term`. | AGENTS.md direct-term rules | — | Draft |
| BR-027 | Sending a direct-term payment link requires the exact applicable unfunded Term with all twelve canonical sessions for the correct Teacher, records the operator note as `direct_term.payment_link_sent`, and delivers the link through the student notification/checkout flow reporting actual delivery state. | AGENTS.md direct-term rules | Remediation approved A-16.5 (record `38`); PR #1377 merged `18d6dadc` (reviewed head `5a52f8ee`, temporary DeepSeek review APPROVED exact, not GPT-6.2 approval) with approved website+email delivery, structured generated/queued/dispatched/confirmed status, offer-scoped portal notices/legacy namespace separation and per-request audit/idempotent retry; ORP-ENR-005/006 OPEN pending canonical deploy/formal verification | Draft — remediation merged PR #1377 pending deploy/verification |
| BR-028 | Direct enrolment is born from `direct_source=operator_term_renewal`; canonical validators relax accepted-arrangement requirement only for that marker. | AGENTS.md direct-term rules | Historical imports / legacy paths | Draft |
| BR-029 | The operator may issue direct-renewal payment links only on operator action, never automatically. | AGENTS.md direct-term rules | Resend/plan-switch audit identity and accepted-offer resend risk `ORP-ENR-006` (OPEN; remediation approved A-16.5 and merged in PR #1377 `18d6dadc`, reviewed head `5a52f8ee`, temporary DeepSeek review APPROVED exact, pending canonical deploy/formal verification) | Draft — remediation merged PR #1377 pending deploy/verification |

## 4. Notification rules

| ID | Statement | Source (baseline) | Exceptions / open questions | Status |
|---|---|---|---|---|
| BR-030 | Notifications are generated from the central catalogue/template library and delivered via the composite transport (portal, email, WhatsApp using approved Meta template registry, SMS); local copy edits never imply Meta approval. | AGENTS.md; notification verification/rule docs | Legacy producers when `engine_cutover` off | Draft |
| BR-031 | Per-event cutover to the notification rule engine is admin-toggled and audited; legacy producers skip send when engine owns event so no double delivery occurs; rollback removes the flag. | AGENTS.md notification rule engine | Cutover state per event on production UNVERIFIED | Draft |
| BR-032 | Delivery re-evaluates conditions at claim time; obsolete deliveries are suppressed when payments complete or bookings/lessons cancel; reschedule recalculates pending reference timestamps; retries use shared closure math. | AGENTS.md | — | Draft |
| BR-033 | Test delivery targets only the academy's own administrator contacts. | AGENTS.md | — | Draft |
| BR-034 | Accepted/handed-off notification state must accurately distinguish provider hand-off, uncertain, failed and retried delivery; internal dispatch success is not proof of email inbox placement. | Notification verification doc | Mailbox placement is external evidence | Draft |
| BR-035 | WhatsApp booking-group invite/welcome state records what was delivered without claiming Meta can add participants directly; confirmed-intro action is emitted only after booking transaction commit. | AGENTS.md WhatsApp groups | Provider group lifecycle webhook | Draft |
| BR-036 | Reminder intervals/notification copy are operational configuration via Configuration Centre; completed transactions/accepted arrangements/invoices/plans/enrolments are not altered by config restore. | AGENTS.md Configuration Centre | — | Draft |

## 5. Classroom, attendance, recording and consent rules

| ID | Statement | Source (baseline) | Exceptions / open questions | Status |
|---|---|---|---|---|
| BR-004 | Recording, processing and any AI use respect learner/teacher consent and retention policy; consent withdrawal/denial must prevent or stop processing as applicable. | Mandate example; consent lifecycle runtime; migration 102; recording runbook | Jurisdiction/age/guardian consent; AI processing current scope | Draft — policy/legal review needed |
| BR-040 | An ended introduction is completed automatically ten minutes after scheduled end when Google Meet evidence does not qualify; provider path is attempted first; an Administrator can re-organize a wrongly completed introduction without a second payment. | AGENTS.md intro-default-completion | — | Draft |
| BR-041 | Attendance confirmation refuses blank staff reference, revalidates the exact applicable ended canonical occurrence under locks before creating case/claim, and defaults observation instant to occurrence end so later-second retry sends same canonical payload; existing command replays under locks. | AGENTS.md academy-enrolment | — | Draft |
| BR-042 | Class actions (attendance, cancel, reschedule) require the capability that executes them; evidence binds to exact lesson and schedule version with historical labels. | AGENTS.md academy-enrolment | — | Draft |
| BR-043 | A cancelled/rescheduled class must not receive inappropriate reminders or stale attendance/evidence entitlement. | Mandate INV-008; notification suppression rules | Reschedule notifications portal-only vs external | Draft |
| BR-044 | Recording playback access is authorised to the right Student/Teacher/actor and bound to exact recording; retention and archival follow reviewed policy; upload interruption must not destroy the original before verified archive. | Mandate; recording docs; runtime suites | Storage/retention duration; export rights | Draft — verify |

## 6. Account, identity and administration rules

| ID | Statement | Source (baseline) | Exceptions / open questions | Status |
|---|---|---|---|---|
| BR-050 | Students, Teachers and Administrators receive capabilities per permission registry/role templates/delegated access least privilege; a "View" permission never grants a write capability. | AGENTS.md permission/delegated units | Custom overrides | Draft |
| BR-051 | Support View is a bounded, owner-claimed, read-only sign-in for at most 30 minutes; only the claiming admin may open it; non-GET requests are refused unless the owner deliberately lifts to audited full access; expiry/exit/record loss restores operator. | AGENTS.md support view | Full-access admin-post scope | Draft |
| BR-052 | Privileged administrator corrections (entitlement changes, historical attestations, resets, repairs) are capability-gated, reason/note-bearing and audited; material financial corrections require explicit Administrator approval. | Mandate INV-011; correction workflows | Emergency containment path | Draft |
| BR-053 | Student account reset removes only the defined operational history (archive Terms/lessons, never delete; no money/provider/class/notification records touched) in one transaction with lock rechecks and audit. | AGENTS.md student reset | — | Draft |
| BR-054 | Go-live/test-account destructive commands run only through protected workflow-dispatch from `main` with exact source/deployed SHA, read-only report, verified DB export, report fingerprint and confirm token; one-shot purge refuses second run. | AGENTS.md §2 | Administrator approval for execute | Draft |
| BR-055 | Feature flags such as the tuner pilot remain default-off in production and enable only through the documented exact option/env setting; default-off means no route/assets/navigation entry. | AGENTS.md tuner docs | — | Draft |

## 7. Operational configuration and change rules

| ID | Statement | Source (baseline) | Exceptions / open questions | Status |
|---|---|---|---|---|
| BR-060 | Supported operational changes (copy, announcements, visual tokens, policy wording, translation terms, navigation labels, dashboard density, reminder intervals, eligible flags, notification/pricing delegates) use Configuration Centre or authorised automation—never direct production DB editing. | AGENTS.md §1.5; Configuration Centre doc | Sensitive values require explicit confirmation + reason | Draft |
| BR-061 | Configuration publishing validates all values atomically, rejects stale/draft-version conflicts, requires reason, writes append-only version history and central audit; restore creates a new audited version. | AGENTS.md §1.5 | — | Draft |
| BR-062 | Low-risk presentation changes (narrow CSS/raster image allowlist) use RCA-2 accelerated pipeline; everything else including docs/governance/tests/JS/PHP is RCA-3 with full gate; no agent override or downgrade. | AGENTS.md §1.5; RCA doc | Classifier fail-closed | Draft |
| BR-063 | Production deploys dispatch only canonical `deploy-production.yml` from `main` with exact SHA; automatic rollback only when DB proven unchanged, never restores DB automatically; corrective production commands only enumerated workflows. | AGENTS.md §1/§3 | Operator restore under maintenance with `--confirm RESTORE` | Draft |

## 8. Policy ambiguities requiring Administrator confirmation (Phase 2 queue)

| # | Question | Related rules | Needed before |
|---|---|---|---|
| Q-1 | **APPROVED 2026-12-26 — Option A (A-16.1, `38` §1):** staff-initiated full refund to original payment method is default for verified payments after booking/intro closure; no automatic reactivation/alternative enrolment/credit/waiver; authorised refund decision/reason/audit; SLA 5 business days (1 business day duplicate/incorrect charge); exceptions separately approved. | BR-020, BR-024 | Resolved policy decision — implementation/verification continues |
| Q-2 | **APPROVED 2026-12-26 — Option A (A-16.2, `38` §1):** gross paid-amount refunds in original obligation currency/integer minor units; platform absorbs provider fees; discounts/completed refunds/accepted chargebacks/previously reimbursed accounted; each paid instalment refunded only within remaining refundable amount; cancel unpaid future instalments where refund terminates enrolment; no currency conversion/cross-course allocation/customer-credit ledger; future currency rules need explicit configuration. | BR-022, BR-024 | Resolved policy decision — implementation/verification continues |
| Q-3 | Recording consent, retention duration, guardian/minor consent and AI processing policy, including international data storage. | BR-004, BR-044 | Phase 2 / security-privacy audit; legal review if uncertain |
| Q-4 | Which no-match referrals auto-retire to waiting list vs stay manual (documented code list vs desired policy). | BR-015 | Phase 2 |
| Q-5 | Inbox placement / provider escalation expectations for email, WhatsApp and SMS failures. | BR-034 | Phase 0 live confirmation |
| Q-6 | Formal freeze exceptions and change classes effective mapping to existing RCA-1..3. | BR-060..063 | Phase 0 freeze activation |
| Q-7 | **APPROVED 2026-12-26 — Option A (A-16.3, `38` §1):** technical set-off in existing authoritative ledger (accepted chargebacks + completed refunds consume remaining refundable amount); no customer-credit ledger and no chargeback-fee pass-through; Finance owns external provider statement/cashbook reconciliation; diagnostic aggregates triage-only, not event matching/repair. | BR-024, BR-025 | Resolved policy decision |
| Q-8 | **APPROVED 2026-12-26 — Option A with safeguards (A-16.4, `38` §1):** narrowly scoped capability-gated corrective Finance workflow reusing existing reconciliation/financial authority; sanitized evidence, explicit mapping, validation, idempotency, complete audit; no money movement; secondary independent authorisation for balance/entitlement/obligation-affecting mappings, single authority for purely informational corrections; triage SLA 1 business day, escalation 3 business days, conflict/over-exposure 1 business day; scoped ORP corrective exception not general accounting platform; maintain triage-only monitoring until deployed and verified. | BR-024, BR-025 | Resolved policy decision — implementation/verification continues |

## 9. Reconciliation with prior sources

Existing reliability register requirements and AGENTS.md encode many rules implicitly. Phase 2 must
map each `BR-*` to source code paths, tests and authoritative owner, and record contradictions as
findings in `08-AUDIT-FINDINGS.md`. Rules here must not be treated as complete until the
requirement-to-test matrix (`09-TEST-TRACEABILITY-MATRIX.md`) covers every critical workflow and the
Administrator has resolved the open policy questions.
