# Academy Dashboard Redesign — Phase 1 architecture map

Status: investigation complete — awaiting review (docs only, not merged)
Branch: `academy/dashboard-phase1-20261212`
Base: `origin/main` @ `74202cf9`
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
| Allocate Teacher | `allocate(request, teacherId, confirmation, expectedVersion)` | three override caps | active Teacher resolved Student; rewrites confirmation, delivery, payment obligation and continuation case; post-commit Meet re-host |
| Create intro | `create(student, course, teacher, date, time, tz, reason, agreementChannel, agreementReference, agreementAt, idempotencyKey)` | three override caps | staff reason ≥3 chars; full intake + manual match projection |
| Start enrolment | `startEnrolment(request, plan, note)` | five enrolment caps | preparation, invitation window; arrangement + offer |
| Resend payment link | `resendPaymentLink(request)` | post-intro automation | 24h resend guard, decision and payment checks |
| Decline continuation | `declineContinuation(request, note)` | `dzn_manage_canonical_continuation` | note 3–500 chars, resolvable intro lesson |
| Reopen payment window | `reopenContinuation(request, note, days)` | five enrolment caps | days 3–14, delivered outcome, issued offer, lapsed hold, no settlement |
| Rebook | `rebook(request, confirmation, version, teacher, date, time, tz)` | three override caps | intro not paid; supersede confirmation, close unpaid plan, create replacement, audit |

`AcademyClassCommandService` owns standard-class mutations: `markAbsent` (cap
`dzn_manage_canonical_lesson_delivery`), `cancelClass` (`dzn_manage_canonical_lessons`, four
reason codes) and `rescheduleClass` (`dzn_manage_canonical_lesson_schedules`, expected
schedule version, future start, availability). All three delegate to the canonical
delivery/schedule authorities.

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
only existing "almost ending" rule is **≤2 classes or ≤14 days** in the enrolment workspace.
"Needs renewal" is not a stored state. Phase 2 must either derive both metrics from existing
renewal-cycle states and the ≤2/≤14 rule, with the formula documented, or the owner must
approve a new renewal policy as a product change. It must not silently invent one.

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
4. Offer/candidate history for one intro is not exposed by any read service.
5. Provider projection retry exists but is not exposed to the Academy tab.
6. Intro create preview does not check the chosen Teacher's course eligibility; that is
   enforced later at match time.
7. No authoritative running-enrolment or term-progress read; four competing calculations.
8. No per-class attendance read combining status, source, join/leave and duration.
9. No capability-checked per-class recording read; consent and capture status are separate.
10. No read-only Term diagnostic (canonical sequence vs `expected_session` vs funding vs
    closure blockers).
11. No "Mark as Absence" administrator command for an upcoming class; absence is currently a
    Student/WhatsApp claim.
12. No command to extend a completed-intro offer expiry; the operator re-open window is
    payment-window only.
13. No simple "Create Class", "Create Term" or "Create Instrument" modal command. Class
    creation goes through the schedule/activation authority; Term creation requires a
    purchase/entitlement through `CommercialTermFundingService`; instrument creation must use
    the catalogue authority. These quick actions cannot be visual-only.

## 4. Data relationships

All schema lives in `platform/src/Core/Infrastructure/Migration/Migrator.php` (migrations
001–092, plugin schema constant 61). There are **no declared SQL foreign keys** apart from
`student_principal_links.superseded_by_link_id`; every relationship is an indexed bigint by
convention. This matters for the duplicate-class investigation: nothing at the database level
prevents two applicable rows for one lesson.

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

"Occurrence" means version row, not lesson row. `canonical_lesson_delivery_outcomes` is
unique on `(lesson_id, applicable_slot)`, `canonical_attendance_cases` on
`(lesson_id, schedule_version_id)`. Counting lessons plus outcomes plus cases naively
double-counts one class.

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
| Start enrolment / reopen | + post-intro, arrangement, conversion and commercial caps | full admin |
| Read enrolments | any of `dzn_manage_enrolments`, `dzn_manage_terms`, `dzn_manage_lessons`, `dzn_manage_canonical_lessons`, `dzn_use_enrolment_desk` | coordinator |
| Create / activate Term | `dzn_manage_canonical_terms` | full admin |
| Mark absent | `dzn_manage_canonical_lesson_delivery` | — |
| Cancel class | `dzn_manage_canonical_lessons` | coordinator |
| Reschedule class | `dzn_manage_canonical_lesson_schedules` | coordinator |
| View diagnostics | `dzn_view_diagnostics` | finance, comms, compliance, admin |
| Support view | `manage_options` + owner option | full admin only |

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

1. **Duplicate class rows in the Enrolment expansion.** Two independent causes:
   (a) `AcademyTabView::classRow()` opens a `<tr>`, emits cells, then opens a second `<tr>`
   and repeats the same cells before closing — invalid markup, an extra empty row per class;
   (b) `AcademyTabReadService::classesForEnrolments()` returns **every Term's lessons** for the
   enrolment, with no current-Term filter, so "class 1" repeats once per Term. It also reads
   legacy and canonical lessons without de-duplicating, and includes stray `authorised`
   lessons that have no schedule at all. None of this is duplicated database content.
2. **Possible SQL fan-out.** The same query joins `applicable_slot = 1` schedule versions,
   delivery outcomes and attendance cases without `DISTINCT` or an integrity guard. A second
   applicable version or a corrupt row multiplies the lesson in the result instead of failing
   closed. `EnrolmentWorkspaceReadService::canonicalClassRows()` is weaker still: it omits
   `superseded_at IS NULL`.
3. **`nextClasses()` can return the same lesson twice.** It is a `UNION ALL` over the legacy
   and canonical schedule tables; a lesson carrying both current rows appears twice. Dedupe
   by `lesson_id` and prefer the canonical applicable version.
4. **`AcademyClassCommandService::cancelClass()` accepts `schedule_version_id = 0`** and then
   silently skips the schedule release, leaving an active future schedule behind a cancelled
   lesson. The UI always sends the id, but the service should require it or derive the
   current version.
5. **Agreement evidence missing on rebooking paths.** `create_intro` captures
   `agreement_channel/reference/at`, but `allocate_intro`, `reschedule_intro` and
   `rebook_intro` do not. The spec requires evidence capture, not assumed agreement.
6. **No double-submit protection** beyond `create_intro`'s idempotency key.
7. **Sorting and person links are absent from `main`.** Open PR #1048 implements them for the
   current frontend; it is not merged and its branch predates later Academy changes.
8. **Academy clock is static and single-zone.** No Brisbane/Tehran live pair.
9. **No pagination or filtering.** `AcademyTabReadService` caps at 300 intro and 300
   enrolment rows and the view exposes no pager; a larger data set silently truncates.
10. **The existing contract locks the current surface.** `platform/tests/academy-tab-contract.php`
    asserts the clock card, three zones and specific dialogs. Phase 2 must update that
    contract in the same PR, not delete it.
11. **`dzn-post-intro` bypasses the menu table.** `PostIntroAdminController` registers its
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
| Intro snapshot (§6.1) | `intros()` classification and counts; five-week window in `CanonicalContinuationRule` | **Compose**: one snapshot read with documented formulas. "Coordination needed" maps to `needs_teacher`/`awaiting_teacher` stages, not "all incomplete". Conversion rate denominator = completed intros inside the offer window, excluding erased records. |
| Term snapshot (§6.2) | Term rows and canonical lessons exist; no aggregate read | **Compose**: active Terms from `lifecycle_state='current'`; scheduled standard classes excluding intro lessons; day boundaries in the Academy zone. **Needs renewal / almost ending have no existing policy** — see §3.7. Owner decision required. |
| Quick actions (§7) | Create Intro command exists | **Partial**: Create Intro is available. Create Class, Create Term and Create Instrument have no direct modal command; they require the schedule/activation, commercial funding and catalogue authorities. Building new commands is a backend change needing approval; deferring them must be explicit. |
| Sorting (§8) | Fixed `usort` newest-first; no sort params | **Compose**: server-side allowlisted sort with `aria-sort`, stable across the full result set; pattern exists in `StudentWorkspaceController`. Requires pagination because the read caps at 300. |
| Coordination table (§9) | Intro rows expose student, intake, instrument, teacher, booked time, lapsed | **Compose**: three requested times (`booking_request_requested_times`), account activation, recording consent, course. Actions allocate/reschedule/rebook/cancel exist. Person links need exposed ids (PR #1048 pattern). |
| New Intros table (§10) | Rows and actions exist | **Compose**: Meet link state (Google projection), confirmed/reminder evidence, golden-hour rule. **Golden hour is not an intro concept today** — owner must define or the column is omitted. |
| Completed Intros table (§11) | Completed rows, enrol/rebook/decline/reopen exist; 35-day window | **Compose**: Term id, expiry days, payment-link state, pending amount/currency (intro obligations). **Extend expiry has no command.** "Not converted" needs an explicit mapping to the existing lifecycle. |
| Enrolment table (§12) | Rows show Term number and completed/total; no 12-session visual | **Compose**: one term-progress read; 12 canonical sessions with non-colour status indicators; renewal history. Fix the current-Term scope and duplicate causes first. |
| Expandable classes (§13) | Class list exists but duplicates and lacks evidence | **Compose**: attendance status/source, join/leave, duration, recording state, absence request, Meet/notification. Fix the `<tr>` bug, current-Term filter, legacy/canonical dedupe, stray lessons and fan-out. |
| Inspect / shared diagnostics (§14–§22) | Only system-scoped `dzn-system-health`; no record route, report or read-only evidence model | **Missing**: `RecordDiagnosticsReadService`, generic audit reader, Markdown report, Inspect route, redaction policy, source-failure isolation. Term diagnostics is entirely new. |
| Term #7 acceptance (§23) | No fixture, no Term diagnostic | **Missing**: synthetic test fixture reproducing four lessons, one scheduled class, missing current-version pointer, session-2 activation against canonical sequence 4, wrong protected interval, 12 matching dates. |
| Permissions (§21) | Capabilities exist per command and record page | **Compose**: enforce on Inspect initial request, each evidence section, related navigation and report copy. Tests must cover direct URLs and constructed ids. |
| Timezone handling (§5, §17.6) | `AcademyClock`, `TeacherAvailabilityService` profile zone, confirmation `schedule_timezone` | **Available**: use IANA zones and `DateTimeZone`/`Intl`, never fixed offsets. Show Academy, Teacher (or Tehran reference) and UTC where evidence requires it. |
| Concurrency (§25.2) | Idempotency keys on some commands; version checks on confirmation/schedule | **Compose**: disable submit on first click, revalidate at execution, surface stale-version refusals, keep the existing command keys. No new concurrency mechanism. |
| Notification evidence (§19) | Three-level evidence exists for canonical/Meta; SMS/email/Google stop earlier | **Available/Compose**: per-record status read; never claim delivery without evidence. |
| Read failure handling (§17.7) | `task02` requires `read_health`; current Academy catches can look empty | **Compose**: snapshot and diagnostics must distinguish zero from unavailable. |

### 11.1 Decisions required before Phase 2

1. **Academy timezone.** Confirm and save `Australia/Brisbane` in the production booking
   policy before the Brisbane clock ships, or accept that the dashboard shows the saved zone
   with a configuration warning. Do not hardcode Brisbane as the operational zone.
2. **Renewal policy.** Either define "Needs renewal" and "Almost ending" from the existing
   renewal-cycle states plus the ≤2-class/≤14-day rule, with the formula documented in the
   snapshot, or approve the three-week/final-week+one-session rule as a new product policy.
3. **Golden hour on intros.** Confirm the rule (e.g. the Teacher's local golden window at the
   confirmed time) or omit the column. Golden hour currently only affects canonical lesson
   finance.
4. **Quick actions.** Approve backend work for Create Class / Create Term / Create Instrument,
   or accept that Phase 2 ships Create Intro only and the other buttons are deferred.
5. **Extend expiry.** Approve a new authorised command (with audit and history) or drop the
   action from Phase 3.
6. **Term scope in the enrolment expansion.** Show the current Term only, or all Terms with
   a Term selector. The current "all Terms" query is the main duplicate cause.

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
- `AcademySnapshotReadService` for the two snapshot rows, with the exact formulas documented
  in the view and in tests. No writes.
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
- Wire allocate/reschedule/rebook/cancel/support view to the existing commands; add agreement
  evidence capture where the command requires it.
- Completed actions: enrol, reissue/resend, rebook, not converted, send message. Extend expiry
  only after the decision in §11.1.
- Improve the `dzn_intro_completed_next_step_v1` copy through the existing template
  authority; no new transport.

Tests: table classification, notification evidence levels, permission-denied commands,
stale confirmation versions, duplicate submit, empty states.

### Phase 4 — Enrolment and class management

- One term-progress read (decision in §11.1), 12-session indicators with text/ARIA status,
  renewal history caption.
- Fix the class query: current-Term scope, canonical/legacy dedupe by lesson id, exclude
  stray unscheduled lessons from the session list (or show them as an integrity warning),
  and fix `classRow()`'s double `<tr>`.
- Compose attendance source/join-leave/duration and a capability-checked recording status.
- Expandable class detail with absence, change time, change attendance and Meet/notification
  state; use `AdminAttendanceConfirmationService` for attendance changes.
- Require `schedule_version_id` in `cancelClass()` (or derive it) and dedupe `nextClasses()`.

Tests: duplicate regression (one row per canonical session), legacy/canonical parity,
attendance source, recording permission, reschedule conflicts, past/future actions.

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
- Synthetic Term #7 fixture proving the acceptance incident; report shows failed attempt,
  cleanup and recovery as separate facts.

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
   saved Academy timezone and the live Term #7 incident were not inspected. Term #7 must be
   recreated as a synthetic fixture in Phase 5. Renewal and golden-hour definitions need the
   owner decisions in §11.1.
7. **Remaining work** — Phase 2 dashboard foundation, Phase 3 intro management, Phase 4
   enrolment/class management, Phase 5 shared diagnostics and Term #7 proof, Phase 6 full
   regression.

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
