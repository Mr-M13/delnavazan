# Enrolment Desk — administration redesign

Status: accepted in part · 2026-11-23 · owner review required for the remaining phases
(2026-12-01: the Desk list page now carries the snapshot, the public offer and the class finder,
and it is the one Enrolment page — §3.1, §8)

## 1. Why

A single returning Student, one agreed weekly slot, one payment link, took an
operator, two engineers and most of a night. Nothing was broken in the domain:
the booking was confirmed, the money rules held, and the audit trail is intact.
The cost came from the **admin surface**.

One journey is currently spread across five screens and roughly ten objects:

```
booking request → coordination case → candidate → availability assent
→ proposal family → option → version → provisional acceptance
→ final acceptance → arrangement → enrolment conversion → term
→ slot authority → pattern → offer → purchase → entitlement
→ post-intro preparation → activation job → lessons → attendance → finance
```

Every one of those objects is legitimate. None of them is a decision the person
enrolling a Student should have to make.

Evidence from the live case (2026-11-22/23):

| What the operator saw | What it meant |
|---|---|
| "No Teacher candidate has been considered" | the advisory candidate list is a coordination artefact |
| "Service arrangements awaiting acceptance" | the term agreement does not exist yet; the intro was already confirmed |
| "2 open blockers" | a failed intake notification and a missing candidate, neither blocking the intro |
| `EWI-…` with no readable log | an unmapped PHP `Error` hiding a one-letter method-name typo |
| "Create intro" refused at 18:45 | the picker only offered `:00`/`:30` |

## 1.1 Related documents and status

`docs/ADMIN-CLASS-WORKFLOW-AUDIT-2026-11-19.md` and
`docs/ADMIN-CLASS-WORKFLOW-UX-SPEC.md` already established the same principles — one
status, one primary action, plain language, no dead ends — for the **class** workflow.
This document extends them to the **enrolment** journey and supersedes the
enrolment-specific parts of the older spec: the status vocabulary, the single next
action, and the coordination wizard as a required stop.

Where the two disagree about enrolment, this document wins. The 2026-11-19 UX spec
stays authoritative for class-delivery detail, and §6 here only adds the weekly
attendance list on top of it. There is no third UX specification.

## 2. Goals

1. One list, one detail page, one next action per person.
2. Status expressed in the operator's language, derived from the records.
3. Every refusal is a sentence that names the control, with the reference only
   as a secondary detail.
4. No screen requires the operator to understand coordination cases, proposals,
   acceptances or capacity claims.
5. Nothing is weakened: payment-before-classes, capacity, identity, finance and
   attendance evidence keep their current authorities and contracts.

### Non-goals

- No rewrite of the domain services, schema or contracts.
- No deletion of audit records (coordination cases, arrangements, acceptances
  stay; they stop being *screens*).
- No change to the student/teacher portals in this phase.
- No new payment, notification or calendar provider paths.

## 3. The Desk

### 3.1 List

One row per person — and one row per progression: an introduction that converts and the term
it produced are the same row (§3.3). Newest activity first. Columns: person, instrument, status,
next action, owner, last activity.

The list page is the whole Enrolment page (§8): the derived snapshot sits directly above the
queue, the public offer and the class finder sit collapsed below it, and one action bar carries
the create and open buttons — Class admin, intro, standard class, term, instrument — each gated by
the capability that owns it. Nothing on this page writes: every button opens the surface that
already owns the command.

The class finder answers "where is this class" without making the operator guess which half of the
record holds it. The retired queue could only show the open records or the closed ones; the finder
replaces that split with one window: any time, past, today, upcoming, or a date range, plus a text
search across Student, Teacher, instrument, term and reference, and an explicit order. A window is
decided by the class's own Academy-local date, never by the server's timezone, and a class with no
schedule yet appears only under "any time". The result is read as evidence — date, Student,
Teacher, instrument, Term, status and attendance — and its one action opens Class admin, which
owns every class command. A window search never filters or pushes down the live queue above it.

The public offer is judged, not just listed. Each instrument row carries four facts, and every one
of them is the number an existing authority already owns, never a second definition:

| Fact | Definition | Source |
|---|---|---|
| Active Teachers | Teachers the coverage atlas would offer this instrument now | `InstrumentCoverageClockReadService` |
| Active Students | Students with a current enrolment and a current applicable term | same rule as the queue's Active term |
| Bookable hours | Share of the 15-minute week grid at least one eligible Teacher can actually teach, over the next four weeks | `InstrumentCoverageMetrics` |
| Intro → term | Requests created in the last 90 days that produced an Enrolment | `conversionReport()` |

A percentage is rounded once from a real denominator; when there is nothing to divide by the chip
reads `—` rather than `0%`, and a failed coverage read says so instead of inventing a number.

```
Learner                    Instrument   Status                Next action              Updated
بهجت السادات اردستانی      دف           Intro booked (24 Nov) Record outcome            2h
رضا محمدی                  تنبک         Waiting for payment   Resend payment link       1d
سارا کریمی                 دف           Active term (7/12)    —                        3d
```

Statuses, in plain language, derived (never stored as a free field):

| Status | Derived from |
|---|---|
| New request | request submitted, no confirmation |
| Needs a Teacher | request open, no viable candidate/agreement |
| Intro booked | confirmation state `confirmed`, occurrence in the future |
| Outcome due | confirmation ended, no outcome |
| Waiting for payment | prepared/checkout_pending, no settled payment |
| Active term | enrolment current, term funded, lessons scheduled |
| Paused / Finished | enrolment paused/completed, term closed |

### 3.2 Detail: one vertical flow

Finished steps collapse to a single read-only line. Only the current step has
controls, and it always shows **what happens next**.

```
بهجت السادات اردستانی · دف · Veghel NL                         [ Intro booked ]
──────────────────────────────────────────────────────────────────────────────
1  Contact & identity          ✓ verified · sadat.sa1973@gmail.com  (+1616121505)
2  Teacher & schedule          ✓ ادیب رحمانی · Tue 18:45 Europe/Berlin
3  Price & plan                ✓ Full term · EUR 0 outstanding (no intro fee)
4  Payment                     ○ nothing due until the term is confirmed
5  Term                        ○ starts Tue 1 Dec 18:45 · 12 sessions

Next: the intro is on 24 Nov 21:15 Tehran. After it ends, record the outcome.
      [ Record outcome ]   [ Reschedule ]   [ Cancel ]
──────────────────────────────────────────────────────────────────────────────
Needs attention
  ! Student notification "requested" failed (invitation_stale)   [ Retry ]  [ Ignore ]
```

Step 2 when nothing is agreed yet:

```
2  Teacher & schedule
   Teacher      [ ادیب رحمانی ▾ ]        eligibility and availability checked on save
   Weekly slot  [ Tue ▾ ] [ 18:45 ▾ ] [ Europe/Berlin ▾ ]
   ☐ Hold an introductory lesson first
        off by default when the Student has any prior enrolment (returning Student);
        the operator can tick it, the Desk never adds an intro on its own
   [ Confirm booking ]   — one click; the refusal, if any, appears here in one line
```

Step 4:

```
4  Payment
   Amount   EUR 360 · Full term
   [ Send payment link ]    [ Record offline payment ]
                            (payment-execution capability; delegates with that
                             authority included, every entry audited)
   Status   link sent 23 Nov 04:12 · opened? unknown · paid? no
```

### 3.3 One progression, never two records

The journey is `booking request → confirmation → introduction → offering → payment →
enrolment → term`. When an introduction converts, the confirmation row **keeps** its
`confirmed` state and the new term is a separate row, so a naive list shows the same person
twice: an intro with no term facts and a term with no intro.

The Desk treats them as one record:

- Rows that share a request or an enrolment are merged into one row before paging, so a
  converted intro never produces a second row. The live term wins the status, the schedule
  and the Teacher; the intro keeps the link and is named in the row (`From intro BR-…`).
- Two genuinely different progressions (two instruments, or a new request after an earlier
  enrolment) stay two rows, because those are two journeys, not a duplicate.
- The person page shows the progression as one line (`Intro BR-… · Tue 18:45 · Teacher →
  Active term ENR-… · 7/12`) and the Term step reads the enrolment from the preparation, so a
  live term is never described as "not created yet".

## 4. Object mapping (step → authority)

The Desk is a projection and a command surface. Every action calls an existing
service; no new writes.

| Step | Action | Service |
|---|---|---|
| 1 | intake (student self-service) | `BookingRequestSubmissionService::submitPublic()` |
| 2 | create booking | `AdministratorIntroBookingService::create()` |
| 2 | confirm agreement offline | `AdministratorAgreementService::execute()` |
| 2 | skip the introduction | `SkipIntroBookingService::skip()` |
| 2 | record intro as completed without a class | `PostIntroPreparationService::recordAdministrativeCompletion()` |
| 4 | issue offer + checkout | `PostIntroContinuationService::continueAsAdministrator()` |
| 4 | offline settlement | `ManualPaymentSettlementService::markStandardPaid()` |
| 5 | activation on verified payment | `PostIntroActivationService::activate()` |
| 5 | term/lesson creation | canonical lesson + schedule authorities |
| — | attendance | `CanonicalLessonDeliveryService::record()` |

The coordination case, candidate, assent, proposal, acceptance, arrangement and
conversion records are still produced by those services. The Desk never asks the
operator to visit them; they appear as timeline lines:

```
23 Nov 03:10  Request received
23 Nov 03:11  Intro confirmed · ادیب رحمانی · Tue 24 Nov 18:45
23 Nov 04:12  Payment link queued (email)
```

## 5. Exceptions, not blockers

Anything needing a human becomes one card inside the person's page, with one
sentence and one action. The card names the object that failed, the consequence,
and the single permitted action. No counts of "open blockers"; no separate
coordination queue.

Categories kept: failed notification, real Teacher/Student collision, missing
provider projection, payment mismatch, capacity hold expiry, identity ambiguity.

## 6. Class admin

One list for the working week:

```
Tue 24 Nov  18:45  بهجت السادات اردستانی · ادیب رحمانی    [ Delivered ] [ No-show ] [ Cancel ]
Tue 24 Nov  19:30  رضا محمدی · سارا کریمی                  [ Delivered ] [ No-show ] [ Cancel ]
```

Attendance records feed finance through the existing delivery authority. A
class detail page stays available from the row, but is not a required stop.

## 7. Invariants this design must not disturb

- **Payment before classes**: no lesson exists for an unfunded term.
- **`first_regular_slot_not_after_introduction`**: the term cannot take the
  intro's instant; the Desk must never imply otherwise (show it in the copy).
- **Teacher/Student occupancy**: including committed confirmations; a real
  collision always refuses.
- **No false attendance**: delivered requires the delivery authority's evidence.
  An unattended class is a no-show/absence, never "attended".
- **Audit**: every command keeps its existing idempotency key and audit event.
- **Capabilities**: step 4 offline settlement requires the finance capability;
  coordination commands keep their current capability guards.

## 8. Screens to hide (after parity, never before)

Hidden = removed from the menu and the nav, **not deleted**. A capability-gated
direct URL keeps them reachable for one release.

| Menu entry | Slug | Folded into | Phase |
|---|---|---|---|
| Class admin (coordination) | `dzn-booking-request-coordination` | Desk timeline + exceptions | 3 |
| Booking requests | `dzn-booking-requests` | Desk list | 3 |
| Bookings and enrolments | `dzn-enrolment-workspace` | Desk | 3 |
| Attendance and post-intro | `dzn-attendance-workspace` | Desk exceptions + Class admin | 3 |

**Enrolments (`dzn-enrolment`) is retired to the Desk** (owner decision, 2026-12-01): the list is
the Desk list, one row per progression. The route, the `?id=` record view and the POST handler stay
reachable so an old link still lands on the record it names; the screen states that the list moved
and offers the Desk instead of rendering a second list. **Terms (`dzn-term`) keeps its page**: the
Desk's Create-term button opens it, because term creation and the advance term views are still the
authoritative ones.

**`dzn-enrolment-workspace` ("Bookings and enrolments") becomes create-only**: it keeps its route,
its create dialogs and its POST handler, and it points at the Desk for everything an operator reads
or acts on. The per-request case page and the per-class page stay as the detail surfaces the Desk
links into.

Kept unchanged: Students, CRM, Teachers, Courses, Instruments, Terms (advanced
views), Finance, Notifications, Integrations, Settings, Exceptions, Diagnostics.

## 9. Rollout

| Phase | Deliverable | Exit criteria |
|---|---|---|
| 1 | This spec | owner approval |
| 2 | Desk list + detail, steps 1–4, capability `dzn_use_enrolment_desk` | a new request can reach "waiting for payment" in ≤5 actions, with no coordination screen |
| 3 | Step 5 (activation) + hide the five screens behind a flag | one week side-by-side with no fallback use; flag flipped per role |
| 4 | Class admin attendance list | weekly attendance recorded without opening a class page |

Rollback: the flag stays a setting; flipping it restores the current menus. The
`AGENTS.md` sync is required in the phase that changes menus, per §6.

## 10. Acceptance criteria

- From "New request", an operator reaches "Waiting for payment" without leaving
  the Desk and without opening a coordination case.
- Every refusal names the control in one sentence; the `EWI-` reference appears
  only as a secondary detail.
- The Desk writes nothing directly: each command goes through the service listed
  in §4, proven by a source contract that asserts the call, not the SQL.
- Payment gate proven: no lesson row exists before settlement; the Desk shows
  "no class until paid" in the step, not only in a flash message.
- Attendance cannot be recorded as delivered without the delivery authority.
- Contract coverage for: list status derivation, step gating, command mapping,
  exception cards, and the hidden-screen capability gate.

## 11. Decisions (owner, 2026-11-23)

Resolved. These are binding for the implementation.

1. **Returning Students get no intro by default.** For a Student with any prior
   enrolment (any record, archived or not), the "Hold an introductory lesson
   first" control is **off**. The operator can still tick it deliberately. The
   Desk never creates an intro without that explicit tick, and never infers one.
2. **Offline payment** may be recorded by an administrator or a delegate holding
   the payment-execution authority. The Desk keeps the existing capability check
   (no new bypass), attributes the entry to the acting user, and requires the
   receipt reference and received date that `ManualPaymentSettlementService`
   already demands.
3. **Coordination evidence is a timeline.** No drawer, no case screen. Proposal,
   acceptance and arrangement events appear as read-only timeline lines on the
   person's page, with the audit detail available only through the existing
   diagnostics surface.
4. **The Desk gets its own capability**, `dzn_use_enrolment_desk`, granted to the
   current coordination role and available to delegates. Step guards keep their
   existing capabilities: offline payment still needs payment execution, and
   lifecycle commands keep their own authorities.
5. **Terms and Enrolments stay in the menu** for finance and reporting (see §8).

## 12. Effort

| Phase | Estimate |
|---|---|
| 1 spec | 0.5 day |
| 2 list + detail + steps 1–4 | 3–4 days |
| 3 step 5 + screen hiding | 2 days |
| 4 class attendance list | 2 days |

Assumes no schema change. The only schema ever needed here would be a status
cache, and the spec deliberately avoids one.
