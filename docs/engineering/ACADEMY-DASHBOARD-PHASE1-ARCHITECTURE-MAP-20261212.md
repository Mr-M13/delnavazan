# Academy Dashboard Redesign — Phase 1 architecture map

Status: revised after re-verification — awaiting review (docs only, not merged)
Branch: `academy/dashboard-phase1-20261212`
Base: `origin/main` @ `74202cf9`
Revision: 2026-12-12 — rebook safety, atomic class cancellation, duplicate-class causes,
unconfirmed coordination, and existing snapshot reads corrected against the code.
Session: academy-dashboard-phase1-20261212
Date: 2026-12-12

Phase 1 is read-only investigation. No production code is changed by this document.

## 1. Scope of Phase 1

Map the existing Academy tab, its backend services and commands, data relationships,
permissions, timezone handling, notification/audit evidence and diagnostics; record gaps;
propose the Phase 2–6 implementation plan.

## 2. Current Academy surface

| Concern | Current implementation | Path |
|---|---|---|
| Menu entry | Academy → `admin.php?page=dzn-academy`, cap `dzn_access_enrolment_workspace` | `platform/src/Admin/Controller/Menu.php:191` |
| Page controller | `AcademyTabController::screen()` / `handlePost()` | `platform/src/Admin/Controller/AcademyTabController.php` |
| Read model | `AcademyTabReadService::intros()` / `enrolments()` | `platform/src/Core/Application/AcademyTabReadService.php` |
| View | `AcademyTabView::render()` | `platform/src/Admin/View/AcademyTabView.php` |
| Behaviour | dialogs, toggles, WhatsApp compose | `platform/src/Admin/Assets/academy-tab.js` |
| Styles | `.dzn-academy*` | `platform/src/Admin/Assets/admin.css:5772` |
| Commands | `AcademyIntroCommandService`, `AcademyClassCommandService` | `platform/src/Core/Application/` |

Sections rendered today: New introductions, Completed introductions, Enrolments, and a
collapsed Not-converted introductions block. Header shows one timezone label only; there is
no live clock, no performance snapshot, no quick-action row, no sorting, no person links and
no Inspect entry point.

Already present: Academy clock resolver, three-zone timestamps per row (Teacher/Student/
Academy), intake date/time, lapsed badge, section counts, collapsed history, eleven in-page
dialogs, inline class expansion and total-override commands. Absent: clickable column
sorting, filters/search, pagination beyond the 300-row read limit, person profile links
(only `mailto:`), Inspect/diagnostics links, aggregate KPIs, live ticking clocks and
row links into the Enrolment workspace.

The Academy tab is not the only surface for the same work. Parallel screens duplicate parts
of it:

| Screen | Slug | Capability | Overlap |
|---|---|---|---|
| Class admin | `dzn-booking-request-coordination` | `dzn_manage_booking_request_coordination` | exceptional intro matching, agreements, proposals |
| Enrolment desk | `dzn-enrolment-desk` | `dzn_use_enrolment_desk` | per-person progression and next action |
| Enrolment workspace | `dzn-enrolment-workspace` | `dzn_access_enrolment_workspace` | booking case record and execute commands |
| Attendance review | `dzn-attendance-review` | `dzn_manage_canonical_attendance_review` | attendance adjudication |
| Classes | `dzn-lesson` | `dzn_manage_lessons` | class reschedule/cancel/absent |
| CRM | `dzn-people` | `dzn_view_people_directory` | person identity and profile link pattern |
| Overview | `dzn-academy-dashboard` | `dzn_view_booking_requests` | Needs Attention inbox and Coverage Clock |

Phase 2+ must not create a third copy of the same decision. The redesign should consolidate
into the Academy tab and link out to these surfaces, not duplicate their commands.

## 3. Backend services and commands

### 3.1 Intro commands

`AcademyIntroCommandService` is the front door for every introductory mutation; it delegates
to the lifecycle, match, payment, continuation and notification services rather than writing
tables itself.

| Operation | Method | Capability | Prerequisites / behaviour |
|---|---|---|---|
| Cancel | `cancel(request, confirmation, version)` | `dzn_manage_booking_request_coordination` | live confirmation, expected version; writes cancellation snapshot, retraction job, audit |
| Reschedule | `reschedule(request, confirmation, version, date, time, tz)` | three override caps | future instant, expected version; total administrator override |
| Allocate / reallocate Teacher | `allocate(request, teacherId, confirmation, expectedVersion)` | three override caps | **reallocation only**: requires an existing latest confirmation in `confirmed`, `awaiting_payment`, `pending_projection`, `retryable` or `awaiting_conference` (`intro_booking_confirmation_required` otherwise); rewrites confirmation, delivery, payment obligation and continuation case; post-commit Meet re-host |
| Manual match (unconfirmed request) | `AdministratorBookingMatchService::confirm(request, requestedTime, teacher, input, idempotencyKey, totalOverride)` | `dzn_manage_booking_request_coordination` + `dzn_manage_teacher_availability_assent` | submitted/unresolved request with a future requested time, resolved Student, active eligible Teacher; re-checks occupancy, continuation holds and availability unless total override; creates delivery and confirmation. This is the authority for coordinating a request that has no confirmation yet, not `allocate()` |
| Create intro | `create(student, course, teacher, date, time, tz, reason, agreementChannel, agreementReference, agreementAt, idempotencyKey)` | three override caps | staff reason ≥3 chars; full intake + manual match projection |
| Start enrolment | `startEnrolment(request, plan, note)` | five enrolment caps | preparation, invitation window; arrangement + offer |
| Resend payment link | `resendPaymentLink(request)` | post-intro automation | 24h resend guard, decision and payment checks |
| Decline continuation | `declineContinuation(request, note)` | `dzn_manage_canonical_continuation` | note 3–500 chars, resolvable intro lesson |
| Reopen payment window | `reopenContinuation(request, note, days)` | five enrolment caps | days 3–14, delivered outcome, issued offer, lapsed hold, no settlement |
| Rebook | `rebook(request, confirmation, version, teacher, date, time, tz)` | three override caps | intro not paid; **destructive-first**: cancels the live confirmation (or stops the continuation), expires the unpaid plan, then calls `create()` for the replacement and audits. No transaction spans these steps and there is no compensation |

`rebook()` (`AcademyIntroCommandService.php:562-653`) closes the original booking or
continuation and the unpaid commercial plan **before** attempting the replacement. If
`create()` then fails because the requested slot is invalid, occupied or concurrently
claimed, the original confirmation, continuation and payment link have already been
cancelled or expired. A preview cannot make this safe: the fix must make the whole
replacement atomic through the existing lifecycle/commercial authorities (or add an explicit
restore path), and a regression test must prove that a failed replacement leaves the
original confirmation, continuation and unpaid plan intact. Phase 3 must not ship the button
before that test exists.

`AcademyClassCommandService` owns standard-class mutations: `markAbsent` (cap
`dzn_manage_canonical_lesson_delivery`), `cancelClass` (`dzn_manage_canonical_lessons`, four
reason codes) and `rescheduleClass` (`dzn_manage_canonical_lesson_schedules`, expected
schedule version, future start, availability). All three delegate to the canonical
delivery/schedule authorities. `cancelClass()` is not atomic today: the schedule release
(`CanonicalLessonScheduleService::release`, cap `dzn_manage_canonical_lesson_schedules`) and
the lesson cancellation (`CanonicalLessonAuthorityService::cancel`, cap
`dzn_manage_canonical_lessons`) run in separate transactions, and a zero
`schedule_version_id` silently skips the release. A scheduled cancellation therefore needs
**both** capabilities server-side, while the Academy button checks only the lesson
capability. Phase 4 must plan one atomic cancellation through those existing authorities,
with server-side version validation and retry coverage.

### 3.2 Intro lifecycle path

Intake (`BookingRequestSubmissionService`) → offer rotation (`BookingAllocationService`) →
manual match (`AdministratorBookingMatchService`, which re-checks eligibility, occupancy,
holds and availability) → confirmation (`BookingTeacherResponseService`) → calendar/Meet
projection (`BookingCalendarProjectionService` → `GoogleWorkspaceClassroomService`) → paid
intro hold (`IntroPaymentService`, seven days or class start) → outcome and completion
(`PostIntroPreparationService`, automatic completion ten minutes after the end with the
provider path attempted first) → continuation preparation → student/admin decision and
commercial offer → activation (`PostIntroSettlementHook`, `PostIntroActivationWorker`) →
Term funding and enrolment.

### 3.3 Eligibility and availability

- Course eligibility: `TeachingEligibilityRepository::effectiveEligibility` (active
  eligibility window, active Teacher and Course, onboarding ready, accepting/limited).
- Published availability: `TeacherAvailabilityService::effective` plus `coverage()`.
- All hard constraints: `BookingAvailabilityAssessmentService::coverageState`,
  `BookingTeacherOccupancyReadService::overlapping`, canonical continuation holds.
- Lead time: `BookingLeadTimePolicy` (24h max, 4h min, T−12h terminal, 1h projection buffer).
- The frontend must never re-derive these; it calls the reads and command preview.

### 3.4 Notification evidence

Two layers exist and must not be conflated:

1. Booking transport evidence: `booking_request_student_notifications` (kinds `confirmed`,
   `rescheduled`, `cancelled`, `cancelled_teacher`, `intro_reminder`,
   `post_intro_invitation`, `post_intro_reminder`, `post_intro_activated`).
2. Canonical notification ledger: `notifications`, `notification_attempts`,
   `notification_events`, `notification_deliveries`, provider receipts in `telnyx_messages`.

`NotificationDeliveryStatusReadService::forBookingRequest()` returns `queued`,
`handed_off`, `delivery_confirmed`, `portal_recorded` or `failed`. The redesign must show
"confirmed" only for delivery evidence, not for queue or provider acceptance. The
completed-intro message is `post_intro_invitation`/`dzn_intro_completed_next_step_v1`.

### 3.5 Actual policy windows

| Policy | Actual value | Source |
|---|---|---|
| Completed-intro offer validity | 35 days (5 weeks) from occurrence end; legacy 30 / 6 days | `CanonicalContinuationRule.php:22-25,92-130` |
| Operator re-open window | 3–14 days | `CanonicalContinuationRule.php:101-104` |
| Paid-intro payment | 7 days or class start, whichever first | `IntroPaymentService.php:32,51-59` |
| Offer rotation | 24h max, 4h min, stop at T−12h | `BookingLeadTimePolicy.php:29-37` |
| Automatic completion | 10 minutes after end | `PostIntroPreparationService.php:32,304-313` |
| Intro reminder | 24h before start | `IntroReminderWorker.php:17` |

Golden hour is a canonical-lesson finance concern (`GoldenHourPolicyService`,
`finance_golden_hour_details`); intro pricing never reads it. A "golden hour" column on new
intros therefore needs a defined rule or must be omitted.

### 3.6 Existing snapshot and conversion reads

Two existing reads already cover much of the requested snapshot, and Phase 2 must start from
them rather than add a second interpretation:

- `EnrolmentWorkspaceReadService::enrolmentSnapshot(int $days = 90)`
  (`EnrolmentWorkspaceReadService.php:431`) returns `period`, `intros_total`, `intros_new`,
  `intros_new_aging`, `intros_new_urgent`, `intros_scheduled` (future confirmations),
  `intros_completed` (outcome recorded in the period), `intros_converted`, `intros_awaiting`,
  `intros_elapsed` (ended at least four hours ago with no outcome), `terms_active`,
  `terms_renewed` (sequence > 1) and `terms_ending`. It accepts any of
  `dzn_view_booking_requests`, `dzn_manage_booking_request_coordination`,
  `dzn_manage_lessons`, `dzn_manage_canonical_lessons`,
  `dzn_manage_canonical_lesson_schedules`, `dzn_manage_enrolments`, `dzn_manage_terms`,
  `dzn_manage_canonical_terms`, `dzn_manage_canonical_attendance_review`,
  `dzn_manage_post_intro_automation` or `dzn_use_enrolment_desk`; the intro conversion counts
  are zero when the caller lacks the booking caps.
- `EnrolmentWorkspaceReadService::conversionReport($fromDate, $toDate)` (`:843`) requires
  `dzn_view_booking_requests` or `dzn_manage_booking_request_coordination`. It cohorts
  `booking_requests.created_at` by **local-day boundaries** via `utcBoundary()` in
  `wp_timezone()` (from 00:00, to the next day 00:00), with a LIMIT of 2000. Its
  `denominator` is every request created in the cohort — including awaiting and excluded
  rows — and it returns `converted`, `awaiting`, `did_not_convert`, `excluded` and the first
  40 `rows`. `conversionClassification()` (`:1896`) excludes a non-delivered outcome and the
  `exception` preparation state, counts a linked enrolment as converted, and otherwise
  treats submitted requests as awaiting or did-not-convert according to the preparation
  state.

**Existing "Almost ending" is not "Needs renewal".** `terms_ending` is an active Term with
`remaining <= 2` (allocation minus completed standard lessons) **or** `ends_at` within 14
days. There is no three-week window and no final-week-plus-one-session rule. The snapshot may
display this existing rule as "Almost ending"; a separate "Needs renewal" metric requires the
owner decision in §11.1 and must not be presented as if the policy already exists.

`AcademyTabReadService::intros(300)` must **not** feed the snapshot. It applies the 300-row
limit before classification, merges awaiting rows and drops converted rows (`:75`), so its
counts describe a limited ledger, not the population. For any new conversion metric the
numerator, eligible denominator, date boundary (Academy or WordPress timezone), permission
and exclusions must be written down before implementation; until decision 7 in §11.1 is
made, the dashboard shows counts, not a rate.

### 3.7 Enrolment, Term and class lifecycle

There is no single "running enrolments" authority. `AcademyTabReadService::enrolments()` is
deliberately self-contained: it accepts canonical `current/paused` or legacy `active` and
picks the latest Term by `MAX(sequence_number)`, so it can show a closed or cancelled latest
Term as current. `EnrolmentDeskReadService::activeTerms()` is stricter (current Enrolment,
current applicable Term, legacy excluded). `EnrolmentWorkspaceReadService::enrolmentOptions()`
adds Teacher and remaining allocation. Phase 2 must pick one rule and reuse it rather than
add a fifth projection.

Term progress has four incompatible calculations today: Academy counts standard lessons by
`status='completed' OR lifecycle_state='completed'` plus non-cancelled replacements; the
Workspace counts only `lifecycle_state='completed'`; the Student profile uses
`COALESCE(lifecycle_state, status)`; lesson operations have their own count. None is
authoritative across `legacy_phase1` and canonical rows.

Term lifecycle is `CanonicalTermAuthorityService` (`create`, `activate`, `close`) plus
`CommercialTermFundingService` for the funding plan and effective sessions. The session
allocation is **12** and the replacement allowance **2**. There is no Term-level frozen
schedule object; `CommercialPatternService::intervalsFor()` plus the activation loop create
one immutable schedule version per Lesson from the authorised first slot. Closing a Term
refuses while protected capacity, authorised lessons or a future schedule remain.

Renewal is `RenewalCycleService` (`openCycle`, `activateManualGuarantee`, `requirePayment`,
`confirmCollection`, `bindNextTerm`, `lapse`, `close`) with states
`pending → guarantee_protected → payment_required → collected → term_bound → closed`. The
manual same-slot guarantee is **4 weeks** (`RecurringRule`). Reminder workers fire at
**14, 7 and 0 days** before Term end and 3 days before the payment deadline; instalment 2 is
due at **168 hours / Lesson 7**.

**The specification's renewal policy is not implemented.** There is no three-week
notification window and no "needs renewal = final week + one remaining session" rule. The
only existing "almost ending" rule is **≤2 classes or ≤14 days** in the enrolment workspace;
`enrolmentSnapshot()` exposes it as `terms_ending`. "Needs renewal" is not a stored state.
Phase 2 may display "Almost ending" from the existing rule, but a separate "Needs renewal"
metric needs the owner decision in §11.1: derive and document it, or approve the three-week
policy as a product change. It must not silently invent one.

Class identity is `lessons.id` plus the unique `(term_id, canonical_sequence)`. An occurrence
is `(lesson_id, canonical_lesson_schedule_versions.id)`; a reschedule supersedes the version
and inserts a new one, never changing the lesson. `CanonicalLessonScheduleReadService::forLesson()`
returns the active version, all versions and events.

### 3.8 Attendance, recording and absence

- Provider evidence: `CanonicalAttendanceIntakeService::ingestProviderEvidence()`.
- Student/Teacher claims: `submitClaim()` / `submitVerifiedReplyClaim()`; they are evidence,
  never settlement.
- Administrator confirmation: `AdminAttendanceConfirmationService::confirm()`.
- Delivery outcome: `CanonicalLessonDeliveryService` (`delivered`, `student_no_show`,
  `teacher_non_delivery`, `interruption`, `review_required`).
- Read: `CanonicalAttendanceReadService::forOccurrence()` returns case state, evidence,
  provider join/leave, claims, source and anomalies;
  `CanonicalLessonDeliveryReadService::forLesson()` distinguishes `delivery_truth` and
  `verified` vs `presumed` completion.
- Duration has no single field: schedule duration, attendance `qualifying_overlap_seconds`
  and recording `duration_ms` are different measures.
- Student absence requests enter through `StudentAbsenceController` → `submitClaim`; the
  admin review queue is `CanonicalAttendanceRepository::reviewQueue()` and the allocation
  rule is `LessonRescheduleRepository::termReplacementAllocation()`.
- Recording authority is append-only (`RecordingDecisionAuthorityService`,
  `RecordingConsentPolicy`); capture is LiveKit-only and fails closed. Per-class recording
  status is owner-scoped (`RecordingPlaybackGrantService`), while
  `RecordingOperationsReadService` is global-admin. There is no capability-checked
  per-class recording read with duration; Phase 4 must compose one and never use recordings
  to infer attendance.

### 3.9 Backend gaps for the requested frontend

1. No Academy command for administrative completion/outcome correction; those methods exist
   only on the post-intro and enrolment-workspace controllers.
2. No per-intro notification status in the read model; it needs a per-booking call to
   `NotificationDeliveryStatusReadService`.
3. No "eligible and available Teachers at time T for course X" read; only per-teacher
   preview plus a no-availability teacher list.
4. Provider projection retry exists but is not exposed to the Academy tab.
5. Intro create preview does not check the chosen Teacher's course eligibility; that is
   enforced later at match time.
6. No authoritative running-enrolment or term-progress read; four competing calculations.
7. No per-class attendance read combining status, source, join/leave and duration.
8. No capability-checked per-class recording read; consent and capture status are separate.
9. No read-only Term diagnostic (canonical sequence vs `expected_session` vs funding vs
   closure blockers).
10. No "Mark as Absence" administrator command for an upcoming class; absence is currently a
    Student/WhatsApp claim.
11. No command to extend a completed-intro offer expiry; the operator re-open window is
    payment-window only.
12. No simple "Create Class", "Create Term" or "Create Instrument" modal command. Class
    creation goes through the schedule/activation authority; Term creation requires a
    purchase/entitlement through `CommercialTermFundingService`; instrument creation must use
    the catalogue authority. These quick actions cannot be visual-only.
13. No atomic rebook. `rebook()` removes the original confirmation, continuation and unpaid
    plan before `create()` proves the replacement slot, with no transaction or restore path.
14. No atomic scheduled-class cancellation and no capability-consistent button.
    `cancelClass()` releases and cancels in separate transactions, accepts
    `schedule_version_id = 0`, and the UI checks only the lesson capability while the release
    also requires the schedule capability.

Offer/candidate history is **not** a gap: `EnrolmentWorkspaceReadService::bookingIntake()`
(`:170`) already returns `offers` from `BookingAllocationRepository::history()` (plus alerts
and an optional recovery preview), gated by `dzn_manage_booking_request_coordination`. Phase
3 reuses that read instead of writing another history projection.

## 4. Data relationships

All schema lives in `platform/src/Core/Infrastructure/Migration/Migrator.php` (migrations
001–092, plugin schema constant 61). There are **no declared SQL foreign keys** apart from
`student_principal_links.superseded_by_link_id`; every relationship is an indexed bigint by
convention. The duplicate-class investigation is therefore a read/render issue, not missing
row uniqueness: `canonical_lesson_schedule_versions` is unique on
`(lesson_id, applicable_slot)`, `canonical_lesson_delivery_outcomes` on
`(lesson_id, applicable_slot)`, and `canonical_attendance_cases` on
`(lesson_id, schedule_version_id)`. Valid canonical data yields at most one applicable
schedule version, outcome and case row per occurrence, so the joins do not multiply lessons.

Core chain:

```
booking_requests
  → requested_times, coordination_cases → candidates → proposal_families → options
  → versions → acceptance_events → accepted_service_arrangements
  → enrolments → teacher_assignments → terms → lessons
      → lesson_schedule_versions                  (legacy pointer)
      → canonical_lesson_schedule_versions        (canonical occurrence)
      → canonical_lesson_delivery_outcomes
      → canonical_attendance_cases → evidence / decisions

booking_requests
  → teacher_deliveries → booking_request_confirmations
  → cancellations, intro_payment_*, booking_request_intro_outcomes
  → post_intro_preparations → plan_choices, activation_jobs,
      commercial_offers → obligations → purchases → entitlements → term_funding_plans
```

Two schedule truths exist side by side: `lessons.current_schedule_version_id` points at the
legacy `lesson_schedule_versions`, while canonical lessons use
`canonical_lesson_schedule_versions`. `lessons.record_model` distinguishes
`legacy_phase1` from canonical. The Academy read service already joins both, with a
`UNION ALL` in `nextClasses()`. Any new query that picks one pointer will show a class as
unscheduled or duplicate it.

"Occurrence" means version row, not lesson row. The unique indexes above mean the canonical
joins return at most one applicable outcome and one case per occurrence. Duplicate-looking
rows come from rendering the same class twice (`classRow()`), from reading all Terms whose
`canonical_sequence` restarts at 1, or from the legacy/canonical `UNION ALL` when both
schedule truths exist — not from ordinary fan-out. A corrupt second applicable row or a
missing `superseded_at IS NULL` guard should fail an integrity check rather than multiply
the display.

A booked intro is a `booking_request_confirmations` row, not a `lessons` row. The intro
lesson links only through the unique `lessons.booking_request_id`; both may exist without
the other by design.

## 5. Permissions

Registry: `platform/src/Core/Application/PermissionRegistry.php`; delegation templates in
`AccessRoleService` and `StaffAccessService`; page gates in `Menu.php`. The Academy page
itself is gated by the composite `dzn_access_enrolment_workspace`; each command then checks
its own capability:

| Operation | Capability | Who holds it |
|---|---|---|
| Read intros | any of `dzn_view_booking_requests`, `dzn_manage_booking_request_coordination`, `dzn_use_enrolment_desk` | coordinator, finance, comms |
| Cancel intro | `dzn_manage_booking_request_coordination` | coordinator |
| Create / allocate / reschedule / rebook intro | + `dzn_manage_teacher_availability_assent`, `dzn_override_canonical_lesson_schedule_availability` | full admin only |
| Manual match an unconfirmed request | `dzn_manage_booking_request_coordination` + `dzn_manage_teacher_availability_assent` | role must hold both |
| Start enrolment / reopen | + post-intro, arrangement, conversion and commercial caps | full admin |
| Read enrolments | any of `dzn_manage_enrolments`, `dzn_manage_terms`, `dzn_manage_lessons`, `dzn_manage_canonical_lessons`, `dzn_use_enrolment_desk` | coordinator |
| Create / activate Term | `dzn_manage_canonical_terms` | full admin |
| Mark absent | `dzn_manage_canonical_lesson_delivery` | — |
| Cancel class (scheduled) | **both** `dzn_manage_canonical_lessons` and `dzn_manage_canonical_lesson_schedules` — the release checks the schedule cap | role must hold both |
| Reschedule class | `dzn_manage_canonical_lesson_schedules` | coordinator |
| View diagnostics | `dzn_view_diagnostics` | finance, comms, compliance, admin |
| Support view | `manage_options` + owner option | full admin only |

**Cancel-class mismatch.** `AcademyClassCommandService::cancelClass()` checks only
`dzn_manage_canonical_lessons`, but a non-zero schedule version then calls
`CanonicalLessonScheduleService::release()`, which independently requires
`dzn_manage_canonical_lesson_schedules`. The Academy read flag `can_cancel` and the view
button are based on the lesson capability alone (`AcademyTabReadService.php:790`,
`AcademyTabView.php:815`), so a lesson-only coordinator sees a button that fails with
`Unauthorized` during release after the controller has already accepted the request. Phase 4
must align the server check and the button on both capabilities and keep the two checks
inside one atomic operation.

Profile routes for person links:

- Student: `admin.php?page=dzn-student&id=<id>` (gate `dzn_manage_students`).
- Teacher: `admin.php?page=dzn-teachers-menu&id=<id>` (gate `dzn_access_teacher_operations`).
- Enrolment desk: `admin.php?page=dzn-enrolment-desk&request_id=<id>`.

Known permission defects that the redesign must not reintroduce: the built-in Academy
coordinator role lacks `dzn_use_enrolment_desk` (OPS-29), and a "View" permission must never
grant a write capability (`permission-registry-unit.php`).

## 6. Timezone handling

- `AcademyClock` resolves the Academy zone from the saved
  `dzn_booking_availability_policy.academy_timezone`; it reports whether a policy is
  actually recorded and falls back to `wp_timezone_string()` then `UTC`.
- The code default is `Asia/Tehran`, while the redesign asks for Brisbane as the primary
  Academy clock and Tehran as the Teacher clock. Brisbane is only authoritative when the
  saved policy says so; an unrecorded policy must not be presented as Brisbane.
- `AcademyTabView::timezones()` seeds a fixed suggestion list that includes `Asia/Sydney`
  but not `Australia/Brisbane`.

## 7. Notification and audit evidence

Audit is append-only in `platform_audit_events` (`aggregate_type`, `aggregate_id`,
`event_type`, actor, `idempotency_key` unique) with `safe_detail` JSON on many events.
Command services write audit rows inside or immediately after their transaction; a failed
command may therefore leave earlier committed audit rows, which the Diagnostics timeline must
show rather than assume a clean rollback.

Notification evidence has two layers (detail in §3.4): booking transport rows in
`booking_request_student_notifications`, and the canonical ledger in `notifications` /
`notification_attempts` / `notification_events` / `notification_deliveries` with provider
receipts in `telnyx_messages`. `NotificationDeliveryStatusReadService` is the authoritative
per-booking status read.

Operational exceptions are in `operational_exceptions` (fingerprint, severity, status); the
Diagnostics page can reuse them as finding sources.

## 8. Diagnostics today

`dzn-system-health` (`DiagnosticsController`) is **system-scoped**, not record-scoped. It
renders health cards, twelve category accordions backed by `DiagnosticRegistry` (44 checks,
lazy AJAX per category, 60-second summary transient, failed check becomes `unknown` never
healthy), notification attention classes, a notification register, recent structured errors,
a support bundle and recovery links. `DiagnosticsReadService::report()` has no record
parameter.

The support bundle is deliberately over-redacted for investigation: `SupportBundleService`
allowlists a narrow field set and recursively strips names, e-mail, phone, amounts, URLs,
payloads and secrets. A record diagnostics page can reuse its export plumbing but needs a
different, record-appropriate redaction policy.

### 8.1 Evidence that already exists per record

| Record | Today's entry | What it shows |
|---|---|---|
| Student | `page=dzn-student&id=N` | profile, account, enrolments, notifications; no audit reader |
| Teacher | `page=dzn-teachers-menu&id=N` | profile, availability, onboarding, eligibility, lessons; no audit reader |
| Intro | `page=dzn-enrolment-workspace&request_id=N` or coordination case | richest bundle: identity, capacity, proposals, arrangement, assignment, notifications, exceptions, timeline |
| Class | `page=dzn-enrolment-workspace&class_id=N` | schedule versions, attendance evidence, delivery, notifications, term, assignment history |
| Enrolment | `page=dzn-enrolment&id=N`; post-intro inspect | fulfilment, payment/settlement, checkout, activation job, term, lessons |
| Term | `page=dzn-term&id=N` | generic record only, no diagnostics |
| Course / instrument | `page=dzn-course&id=N`, `page=dzn-instrument&id=N` | generic record only |

There is no `dzn-class` or `dzn-terminology` route despite the spec's wording; the class page
is `dzn-lesson` and the class evidence lives in the enrolment workspace.

Reusable seams: `CoordinationWorkspaceReadService::auditEvents()` is the only multi-aggregate
record-scoped audit query; `EnrolmentWorkspaceReadService::classDetail()` and
`PostIntroRecoveryService::inspect()` are solid evidence collectors;
`NotificationDeliveryStatusReadService` already reads per booking, lesson and subject;
`RecordActionToken`/`RecordActionRequest`/`RecordActionResolver` provide signed record
context but the framework is mutation-only.

### 8.2 What is missing for record diagnostics

1. A `RecordDiagnosticsReadService::for(type, id)` that normalises audit, exceptions,
   outbox, notification, provider and finance evidence for student/teacher/course/intro/
   class/term. Nothing today accepts an arbitrary record type.
2. A generic audit reader over `platform_audit_events` and the domain `*_events` /
   `*_commands` tables. Current readers are bespoke.
3. A Markdown report builder and route. Existing exports are JSON, CSV, HTML or clipboard
   text; no Markdown generator exists.
4. A record-appropriate redaction policy (the support-bundle scrubber erases exactly the
   identifiers and amounts an investigation needs).
5. A read-only Inspect route. The RecordAction endpoint is POST-only and every handler
   mutates.

Evidence that is **not recorded at all today** and must be shown as "Not recorded for this
attempt" rather than inferred:

- Durable refusal of coordination transitions and RecordAction commands; validation
  failures roll back and only `error_log` remains.
- Nonce/CSRF failures (optional error-log JSON only).
- Email delivery confirmation (transport returns handoff only; no receipt table).
- Record-linked payment webhook refusals (`payment_provider_event_receipts` has no booking,
  lesson or obligation column; the refusal list is global).
- A shared correlation id across audit, notifications and outbox; only God Mode session
  events carry one.
- WhatsApp booking-group attempt history beyond counters and `last_error_code`.
- Generic command receipts for RecordAction; most handlers ignore the idempotency key.

Provider evidence must stay three-level: queued locally, accepted by the provider, confirmed
delivered/processed. Canonical notifications and Meta WhatsApp reach the third level;
SMS reaches provider state; email never passes acknowledgement; Google Calendar/Meet stops at
projection applied / classroom ready.

## 9. Known defects and gaps found during direct inspection

1. **Confirmed duplicate rendering in the Enrolment expansion.** `AcademyTabView::classRow()`
   opens a `<tr>` at line 800, emits the three cells, then opens a second `<tr>` at line 833
   and repeats the same cells plus the actions before closing at 838. The first row is never
   closed, so each class renders as two populated rows (the first without actions). This is
   invalid markup and a definite frontend bug; it is not duplicated database content.
2. **Distinct lessons numbered "Class 1" across Terms.** `canonical_sequence` restarts at 1
   for each Term, and `AcademyTabReadService::classesForEnrolments()` (`:723-795`) returns
   every Term's lessons for the enrolment with no current-Term filter. Two genuine lessons
   can therefore both read "Class 1" without any row duplication. Whether the expansion shows
   the current Term or all Terms is an open product decision (§11.1); legacy
   `legacy_phase1` rows must remain readable either way.
3. **SQL fan-out claim corrected.** The canonical joins are protected by unique indexes:
   `canonical_lesson_schedule_versions(lesson_id, applicable_slot)`,
   `canonical_lesson_delivery_outcomes(lesson_id, applicable_slot)` and
   `canonical_attendance_cases(lesson_id, schedule_version_id)`. Valid data therefore yields
   at most one applicable row each and does not multiply a lesson.
   `EnrolmentWorkspaceReadService::canonicalClassRows()` omits `superseded_at IS NULL`, which
   is an integrity guard to add, not evidence of normal fan-out. `nextClasses()` is a
   `UNION ALL` over the legacy and canonical schedule tables and can return a lesson twice
   only when both schedule truths have a current row; dedupe by `lesson_id`, preferring the
   canonical applicable version.
4. **Class cancellation is non-atomic and permission-inconsistent.**
   `AcademyClassCommandService::cancelClass()` releases the schedule through
   `CanonicalLessonScheduleService::release()` and cancels the lesson through
   `CanonicalLessonAuthorityService::cancel()` in separate transactions; a zero
   `schedule_version_id` silently skips the release and can leave a future schedule behind a
   cancelled lesson. The release also requires `dzn_manage_canonical_lesson_schedules` while
   the service, read flag and Academy button check only `dzn_manage_canonical_lessons`, so a
   lesson-only operator gets a visible button that fails mid-operation. Phase 4 must plan one
   atomic cancellation through these existing authorities, validate the schedule version
   server-side, cover retries, and require both capabilities up front.
5. **Rebook is destructive-first.** `AcademyIntroCommandService::rebook()` cancels the live
   confirmation (or stops the continuation), expires the unpaid plan, and only then calls
   `create()`. There is no spanning transaction and no restore. A failed replacement due to
   an invalid, occupied or concurrently claimed slot leaves the original confirmation,
   continuation and payment link gone. A regression test must prove the original survives a
   failed replacement; a preview is not sufficient.
6. **Term #7 cause is unverified.** The repository has no fixture that demonstrates the
   reported four-lessons/one-schedule/missing-pointer/session-2-vs-sequence-4 incident, and
   neither the rendering bug nor the multi-Term read is proof of it. Phase 5 must build the
   synthetic fixture and let it identify the cause before the document attributes one.
7. **Agreement evidence missing on rebooking paths.** `create_intro` captures
   `agreement_channel/reference/at`, but `allocate_intro`, `reschedule_intro` and
   `rebook_intro` do not. The spec requires evidence capture, not assumed agreement.
8. **No double-submit protection** beyond `create_intro`'s idempotency key.
9. **Sorting and person links are absent from `main`.** Open PR #1048 implements them for the
   current frontend; it is not merged and its branch predates later Academy changes.
10. **Academy clock is static and single-zone.** No Brisbane/Tehran live pair.
11. **No pagination or filtering.** `AcademyTabReadService` caps at 300 intro and 300
    enrolment rows and the view exposes no pager; a larger data set silently truncates.
12. **The existing contract locks the current surface.** `platform/tests/academy-tab-contract.php`
    asserts the clock card, three zones and specific dialogs. Phase 2 must update that
    contract in the same PR, not delete it.
13. **`dzn-post-intro` bypasses the menu table.** `PostIntroAdminController` registers its
    page directly instead of going through `Menu.php`; a navigation redesign must account
    for it.

## 9.1 Design constraints inherited from existing specs and audits

- `docs/ADMIN-CLASS-WORKFLOW-UX-SPEC.md`: one status vocabulary, one primary action per
  status, plain language, no dead ends, advanced work behind "More actions"; every action
  must check a capability, write an audit record and show a visible result.
- `docs/ENROLMENT-DESK-SPEC-2026-11-23.md`: one list, one detail, one next action; one row
  per progression; status is derived, not stored; existing services write, no new writes;
  invariants: payment before classes, first slot after the intro, occupancy, no false
  attendance.
- `docs/admin-dashboard-redesign-2026-10-29.md`: the dashboard is presentation-only and
  rollback-safe, with a shared palette/RTL CSS loaded only on `dzn-*` pages.
- `docs/audits/2026-11-24-operator-surfaces.md` lists defect classes the redesign must not
  reintroduce: raw stage keys shown as statuses, list/detail model drift, rendered buttons
  without a capability check, view permissions that grant writes, route/callback capability
  mismatch, blank unauthorised pages.
- `docs/audits/2026-11-30-legacy-surface-inventory.md`: two class control paths post the same
  operation with different authorities; legacy `legacy_phase1` rows must stay readable.
- `docs/engineering/task02-portal-read-investigation-20261115.md`: a failed read must surface
  `read_health`, never a false empty list. The new snapshot and Diagnostics page must follow
  the same rule.

## 10. Overlapping work in flight (multi-session rule)

- PR #1048 `feat/academy-sort-links-rebook-20261210` — sortable ledger, person links, Rebook.
- Branch `feat/academy-operations-context` (`8cb05dcb`), no PR.
- Branch `feat/guided-academy-workspace` (`96d17d4a`), no PR.

Phase 2+ must reuse, supersede or coordinate with these rather than silently overwrite them.

## 11. Gap analysis against the redesign specification

Legend: **Available** — backend read/command already exists and is authoritative;
**Compose** — data exists but no single read; a new read service is required; **Missing** —
no authoritative command/read exists and a product or architecture decision is needed.

| Spec area | Today | Gap / required decision |
|---|---|---|
| Live Brisbane/Tehran clocks (§5) | Static zone label; `AcademyClock` resolves the saved policy | **Compose**: live JS pair is new. Brisbane is only authoritative if the saved policy says `Australia/Brisbane`; code default is `Asia/Tehran`. Owner must confirm/set the production policy before Phase 2. |
| Intro snapshot (§6.1) | `enrolmentSnapshot()` already returns `intros_total/new/scheduled/completed/converted/awaiting`; `conversionReport()` returns a cohort denominator/converted/awaiting/excluded | **Compose, not a second read by default**: map the requested cards to `enrolmentSnapshot()` first and extend it only for counts it lacks. "Coordination needed" maps to the existing needs-teacher/awaiting-teacher stages, not "all incomplete". Do **not** derive KPIs from `intros(300)` (limit before classification, converted rows dropped). Conversion rate needs decision 7: numerator, eligible denominator, date boundary, capability and exclusions. |
| Term snapshot (§6.2) | `enrolmentSnapshot()` returns `terms_active`, `terms_renewed` and `terms_ending`; canonical lessons exist | **Compose**: map Active Terms and "Almost ending" to `terms_active`/`terms_ending` (existing rule: remaining ≤2 or ends within 14 days); scheduled standard classes exclude intro lessons; day boundaries in the Academy zone. **"Needs renewal" is not an existing policy** — keep it separate from "Almost ending" and require the owner decision in §11.1. |
| Quick actions (§7) | Create Intro command exists | **Partial**: Create Intro is available. Create Class, Create Term and Create Instrument have no direct modal command; they require the schedule/activation, commercial funding and catalogue authorities. Building new commands is a backend change needing approval; deferring them must be explicit. |
| Sorting (§8) | Fixed `usort` newest-first; no sort params | **Compose**: server-side allowlisted sort with `aria-sort`, stable across the full result set; pattern exists in `StudentWorkspaceController`. Requires pagination because the read caps at 300. |
| Coordination table (§9) | Intro rows expose student, intake, instrument, teacher, booked time, lapsed | **Compose**: three requested times (`booking_request_requested_times`), account activation, recording consent, course. `allocate()` is **reallocation** and needs an existing confirmation; an unconfirmed request uses `AdministratorBookingMatchService::confirm()` instead. Offer history reuses `EnrolmentWorkspaceReadService::bookingIntake()`, not a new read. Person links need exposed ids (PR #1048 pattern). |
| New Intros table (§10) | Rows and actions exist | **Compose**: Meet link state (Google projection), confirmed/reminder evidence, golden-hour rule. **Golden hour is not an intro concept today** — owner must define or the column is omitted. |
| Completed Intros table (§11) | Completed rows, enrol/rebook/decline/reopen exist; 35-day window | **Compose**: Term id, expiry days, payment-link state, pending amount/currency (intro obligations). **Extend expiry has no command.** "Not converted" needs an explicit mapping to the existing lifecycle. |
| Rebook safety (§10–§11) | `rebook()` cancels/stops/expires before `create()` | **Missing backend hardening**: make replacement atomic through the existing lifecycle/commercial authorities or provide a verified restore. Regression test must prove a failed invalid/occupied/concurrent replacement leaves the original confirmation, continuation and payment link intact. |
| Class cancellation (§13) | `cancelClass()` releases and cancels in separate transactions | **Missing backend hardening**: one atomic cancellation through `CanonicalLessonScheduleService`/`CanonicalLessonAuthorityService`, required server-side schedule version, retry coverage, both capabilities checked before the request starts. |
| Enrolment table (§12) | Rows show Term number and completed/total; no 12-session visual | **Compose**: one term-progress read; 12 canonical sessions with non-colour status indicators; renewal history. Correct the confirmed double-`<tr>` render; the current-Term scope is an open decision, not a proven duplicate cause. |
| Expandable classes (§13) | Class list exists but duplicates and lacks evidence | **Compose**: attendance status/source, join/leave, duration, recording state, absence request, Meet/notification. Fix `classRow()`'s double `<tr>`; keep the current-Term scope open; dedupe legacy/canonical by lesson only where both schedule truths exist. The Term #7 cause stays unverified until the synthetic fixture. |
| Inspect / shared diagnostics (§14–§22) | Only system-scoped `dzn-system-health`; no record route, report or read-only evidence model | **Missing**: `RecordDiagnosticsReadService`, generic audit reader, Markdown report, Inspect route, redaction policy, source-failure isolation. Term diagnostics is entirely new. |
| Term #7 acceptance (§23) | No fixture, no Term diagnostic; cause unverified | **Missing**: synthetic test fixture reproducing four lessons, one scheduled class, missing current-version pointer, session-2 activation against canonical sequence 4, wrong protected interval, 12 matching dates. The fixture must identify the cause before the report attributes one; cleanup and recovery are separate facts. |
| Permissions (§21) | Capabilities exist per command and record page | **Compose**: enforce on Inspect initial request, each evidence section, related navigation and report copy. Tests must cover direct URLs and constructed ids. |
| Timezone handling (§5, §17.6) | `AcademyClock`, `TeacherAvailabilityService` profile zone, confirmation `schedule_timezone` | **Available**: use IANA zones and `DateTimeZone`/`Intl`, never fixed offsets. Show Academy, Teacher (or Tehran reference) and UTC where evidence requires it. |
| Concurrency (§25.2) | Idempotency keys on some commands; version checks on confirmation/schedule; rebook and class cancellation are non-atomic | **Compose + backend hardening**: disable submit on first click, revalidate at execution, surface stale-version refusals, keep the existing command keys. Rebook needs an atomic replacement or restore; scheduled cancellation needs one atomic release+cancel with server-side version validation and retry coverage. |
| Notification evidence (§19) | Three-level evidence exists for canonical/Meta; SMS/email/Google stop earlier | **Available/Compose**: per-record status read; never claim delivery without evidence. |
| Read failure handling (§17.7) | `task02` requires `read_health`; current Academy catches can look empty | **Compose**: snapshot and diagnostics must distinguish zero from unavailable. |

### 11.1 Decisions required before Phase 2

1. **Academy timezone.** Confirm and save `Australia/Brisbane` in the production booking
   policy before the Brisbane clock ships, or accept that the dashboard shows the saved zone
   with a configuration warning. Do not hardcode Brisbane as the operational zone.
2. **Renewal policy.** "Almost ending" already exists as `terms_ending` (remaining ≤2 or ends
   within 14 days). Decide whether the new "Needs renewal" card displays that existing rule or
   introduces the three-week/final-week+one-session policy as a new product rule. The two
   labels must not be conflated, and a new rule must be documented and tested as a product
   change.
3. **Golden hour on intros.** Confirm the rule (e.g. the Teacher's local golden window at the
   confirmed time) or omit the column. Golden hour currently only affects canonical lesson
   finance.
4. **Quick actions.** Approve backend work for Create Class / Create Term / Create Instrument,
   or accept that Phase 2 ships Create Intro only and the other buttons are deferred.
5. **Extend expiry.** Approve a new authorised command (with audit and history) or drop the
   action from Phase 3.
6. **Term scope in the enrolment expansion.** Show the current Term only, or all Terms with a
   Term selector. Distinct per-Term "Class 1" rows are legitimate lessons; the scope is an
   open presentation decision, not the confirmed duplicate cause.
7. **Conversion metric.** Before showing a rate, define the numerator (converted records),
   eligible denominator (which completed-intro cohort, whether excluded records count), date
   boundary (Academy local day vs WordPress `wp_timezone()` vs UTC), required capability and
   exclusions. Reuse `conversionReport()` if its cohort is accepted; otherwise extend it, do
   not derive a second calculation from `intros()`.
8. **Atomic command hardening.** Approve the backend changes for atomic rebook (or verified
   restore) and atomic scheduled cancellation, including the regression tests in Phase 3/4.
   These are fixes inside existing authorities, not a new data model.

## 12. Proposed implementation plan (Phase 2–6)

Each phase is its own branch and pull request from current `origin/main`, with a recorded
self-review, the phase's contract/unit tests and green required CI before merge. Deployment
is a separate owner-approved step; a docs-only Phase 1 does not need a production dispatch.
Phase 2+ must coordinate with PR #1048 and the two unmerged Academy branches before branching.

### Phase 2 — Dashboard foundation

Deliverables:

- A new shell view (`AcademyShellView` or equivalent) replacing the header area only; the
  existing command controller and services stay authoritative.
- Live Brisbane/Tehran clocks from IANA zones, with the saved Academy policy as the source
  and an explicit warning when it is not Brisbane.
- Snapshot composition starting from `EnrolmentWorkspaceReadService::enrolmentSnapshot()`
  and `conversionReport()`, extending the existing read only for counts it does not return.
  Document the exact formula, source, date boundary and capability for each card in the view
  and in tests. Do not derive KPIs from `intros(300)`; no conversion rate until decision 7 is
  made. No writes.
- Server-side sorting and pagination infrastructure (allowlisted columns, `aria-sort`,
  stable order across the full set).
- Quick-action modal framework; Create Intro wired to the existing command. Other actions
  only if the owner approves their backend commands.
- New asset `academy-dashboard.js` + scoped CSS; no new global dependencies.

Tests: new `academy-dashboard-shell-contract.php` and `-unit.php`; update
`academy-tab-contract.php` for the new header while keeping its command/no-handoff
assertions; snapshot unit tests for empty, boundary and unavailable reads.

Risk: presentation-only, but the clock policy and snapshot formulas are operationally
visible. Rollback is a revert; no schema change.

### Phase 3 — Intro management

- Extend the read model (or add `AcademyIntroTableReadService`) with the three requested
  times, account state, consent, course, Meet state and notification evidence.
- Build the coordination, new and completed tables with server-side sorting, person links and
  Inspect hooks.
- Keep coordination authorities distinct: `allocate()` is reallocation and requires an
  existing confirmation; an unconfirmed request opens the manual-match flow backed by
  `AdministratorBookingMatchService::confirm()`. Do not route both through one command.
- Reuse `EnrolmentWorkspaceReadService::bookingIntake()` for offer/candidate history instead
  of adding a new history read.
- Wire reschedule/cancel/support view to the existing commands; add agreement evidence
  capture where the command requires it.
- **Rebook requires a backend fix before it ships.** Make the replacement atomic through the
  existing lifecycle/commercial authorities, or provide a verified restore of the original
  confirmation, continuation and unpaid plan. Add a regression test that forces an invalid,
  occupied and concurrently claimed replacement slot and proves the original booking,
  continuation and payment link are intact. A preview alone does not satisfy this.
- Completed actions: enrol, reissue/resend, rebook, not converted, send message. Extend expiry
  only after the decision in §11.1.
- Improve the `dzn_intro_completed_next_step_v1` copy through the existing template
  authority; no new transport.

Tests: table classification, notification evidence levels, permission-denied commands,
stale confirmation versions, duplicate submit, empty states, manual match vs reallocation, and
the failed-rebook preservation regression.

### Phase 4 — Enrolment and class management

- One term-progress read (decision in §11.1), 12-session indicators with text/ARIA status,
  renewal history caption.
- Fix the confirmed rendering bug in `classRow()` (one `<tr>`, one action cell) separately
  from the per-Term numbering question. Keep the current-Term scope open for the owner
  decision; if all Terms remain, group by Term so two legitimate "Class 1" rows are not read
  as duplicates, and preserve `legacy_phase1` readability.
- Dedupe canonical/legacy rows only where both schedule truths exist; do not collapse genuine
  separate lessons. Exclude stray unscheduled lessons from the session list or surface them
  as an integrity warning.
- Compose attendance source/join-leave/duration and a capability-checked recording status.
- Expandable class detail with absence, change time, change attendance and Meet/notification
  state; use `AdminAttendanceConfirmationService` for attendance changes.
- **Class cancellation needs one atomic operation.** Plan a single cancellation through
  `CanonicalLessonScheduleService::release()` and `CanonicalLessonAuthorityService::cancel()`
  with server-side schedule-version validation, retry coverage, and both capabilities checked
  up front. Remove the `schedule_version_id = 0` silent-skip path (require or derive the
  version) and align the read flag/button with the server.
- Dedupe `nextClasses()` only when a lesson has both legacy and canonical current rows.

Tests: one rendering row per class, distinct per-Term numbering, legacy/canonical parity,
failed cancellation retry with an active schedule, both-capability denial, attendance source,
recording permission, reschedule conflicts, past/future actions. The Term #7 cause stays
unverified until the Phase 5 fixture; do not encode a presumed cause as a regression.

### Phase 5 — Shared Diagnostics

Build in the spec's order: Class → Term first, then Intro, Student, Teacher, Course.

- `RecordDiagnosticsReadService` with per-source collectors, each isolated so one failed
  source becomes an explicit "unavailable" finding.
- Generic audit/timeline reader over `platform_audit_events` and domain events/commands;
  provider evidence at three levels; expected-vs-actual with historical values only.
- Read-only Inspect route with signed/normalised record context and a return link.
- Markdown report builder with preview, issue-description field, redaction policy and
  permission checks on every section and on copy.
- Term diagnostic: expected sessions vs actual lessons, canonical sequence vs
  `expected_session`, funding, schedule evidence, closure blockers, stray rows.
- Synthetic Term #7 fixture reproducing the acceptance incident and **establishing the cause**
  before the report names one; the report shows the failed attempt, cleanup and recovery as
  separate facts and must not infer recovery from cleanup.

Tests: five entry points, permission matrix (direct URL, related navigation, copy),
source-failure isolation, report snapshot, Term #7 fixture.

### Phase 6 — Integration and regression

- End-to-end Academy workflow: create → coordinate → deliver → complete → enrol → Term →
  class → attendance → renewal.
- Permission matrix for every action and Inspect entry; timezone boundary tests (Brisbane
  day vs Tehran day, DST); responsive/tablet layout; keyboard and focus behaviour.
- Full existing contract set plus the new phase contracts; verify no duplicate records, no
  false attendance, no notification over-claim.

### Review and release gates

| Phase | Merge gate | Production |
|---|---|---|
| 1 | docs-only PR, lint, self-review | no deploy |
| 2 | shell contract + updated Academy contract, CI green, owner review | deploy only with owner approval |
| 3 | intro table/command tests, CI green, owner review | owner approval |
| 4 | duplicate/attendance regression, CI green, owner review | owner approval |
| 5 | five diagnostics entry points + Term #7 fixture, CI green, owner review | owner approval |
| 6 | full regression evidence | owner approval |

No phase merges while a required check is pending or failing. The existing contract tests are
updated only where the redesign intentionally changes the surface; none are deleted or
weakened.

## 14. Phase 1 handoff

Per the specification's reporting requirement:

1. **Files changed** — this document only (`docs/engineering/ACADEMY-DASHBOARD-PHASE1-ARCHITECTURE-MAP-20261212.md`). No production code, schema, workflow or test changed.
2. **Backend services reused** — none executed; the map names the authorities Phase 2+ must
   reuse (`AcademyIntroCommandService`, `AcademyClassCommandService`,
   `TeachingEligibilityRepository`, `TeacherAvailabilityService`,
   `CanonicalTermAuthorityService`, `RenewalCycleService`, `CanonicalLessonScheduleService`,
   `CanonicalAttendanceIntakeService`, `AdminAttendanceConfirmationService`,
   `RecordingDecisionAuthorityService`, `NotificationDeliveryStatusReadService`,
   `AcademyClock`).
3. **Frontend components created** — none in Phase 1.
4. **Commands and operations tested** — none; Phase 1 made no writes.
5. **Tests executed** — `tools/ci/check.sh doctor` (OK, PHP 8.3.35, required extensions) and
   `tools/ci/check.sh lint` (OK, 1817 tracked PHP files, whitespace clean), native host, not
   container parity.
6. **Known limitations** — no production database or live configuration was read, so the
   saved Academy timezone and the live Term #7 incident were not inspected. The **cause of
   Term #7 remains unverified** until the synthetic fixture in Phase 5. Rebook is
   destructive-first and scheduled cancellation is split across transactions; both need the
   backend hardening and regression tests in Phase 3/4 before their buttons ship. Renewal,
   golden-hour and conversion definitions need the owner decisions in §11.1.
7. **Remaining work** — Phase 2 dashboard foundation, Phase 3 intro management, Phase 4
   enrolment/class management, Phase 5 shared diagnostics and Term #7 proof, Phase 6 full
   regression.

This revision re-verified every corrected finding against `origin/main` @ `74202cf9` on
2026-12-12. It remains docs-only: no production code, schema, workflow or test changed.

Production was **not** redeployed; `main` still serves `74202cf9`. Phase 1 needs review
before any merge; Phase 2 starts from a fresh `origin/main` only after that review.

## 13. Test gate and verification

The PR runtime gate is authoritative (`.github/workflows/pr-runtime-gate.yml`). The PHP job
lints every tracked PHP file, runs `git diff --check`, then roughly 300 source contracts,
CSS/nonce contracts, `method-call-check`, homepage and deployment-tooling checks. Academy
coverage already includes `academy-tab-contract.php`, `academy-pipeline-stage-unit.php`,
`intro-default-completion-contract.php`, `confirmed-intro-cancellation-contract.php`,
`post-intro-attention-unit.php`, `term-replacement-allocation-unit.php`,
`canonical-lesson-admin-permission-unit.php` and the reschedule/attendance contracts.

`academy-tab-contract.php` is a strong existing constraint: it asserts the Academy is the
second primary area, that no command hands off to another screen, the exact command names,
three-zone clocks, the eleven dialogs and the seven-stage bucket matrix. Phase 2 must update
this contract in the same PR as the new shell, never delete or weaken it.

Local commands, matching CI:

```bash
tools/ci/check.sh doctor
tools/ci/check.sh lint
tools/ci/check.sh contracts platform/tests/<area>-contract.php platform/tests/<area>-unit.php
tools/ci/check.sh services
```

`all` is lint plus services and does **not** run platform contracts. New tests follow
`<area>-contract.php` (static/source or acceptance) plus `<area>-unit.php` (pure stub
harness) and must be added to the gate's contract list. Every new snake_case refusal code
needs an operator sentence (`operator-refusal-coverage-contract.php`), and fixture-heavy
tests must not derive values from the wall clock.

Phase 1 verification so far, native PHP 8.3.35 on macOS (not container parity; Docker is not
available in this environment):

- `tools/ci/check.sh doctor` — OK, extensions `curl mbstring pdo_sqlite sqlite3 json openssl`.
- `tools/ci/check.sh lint` — OK, 1817 tracked PHP files, whitespace clean.

No runtime suite was run; those are CI-only for sessions.
