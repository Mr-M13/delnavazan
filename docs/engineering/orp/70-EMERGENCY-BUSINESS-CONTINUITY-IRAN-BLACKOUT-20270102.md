# Record 70 — Emergency business continuity incident DZN-BCP-001 (Iran internet blackout, 2 January 2027)

Status: **ACTIVE EMERGENCY — READ-ONLY ASSESSMENT AND OPERATOR PACKAGE**
Date: 2027-01-02 (UTC)
Scope: Iran near-total internet blackout affecting Delnavazan teachers/classes
Authority: OpenCode sole execution agent (`ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`), no production mutation without owner-authorised protected workflow

## 1. Executive status

- This record is the consolidated read-only impact assessment, existing-control feasibility, business-rule ambiguity list, safe immediate owner actions, containment, emergency corrective proposal (only if required), and controlled recovery/reopening procedure.
- No production write, no application/schema deploy, no bulk cancellation, no direct database edit, no notification cutover change was performed by this session.
- Production baseline verified by protected read-only diagnostic: build `main-a18f8ec88f57`, SHA `a18f8ec88f57743fea81912c675cc2b30da62bc0`, Schema 66 valid, WP 7.2, PHP 8.1.34, plugin active, maintenance inactive; **Schema 67 / migration 104 is NOT deployed** and PR #1489 functionality is **not assumed or relied on**.
- New read-only BCP counts came from protected `diagnose-production-release.yml` run `53228982005` at exact main `c4af74f2bb2d3da1ef429fa0dd70e7ff5a7fbccc` (PR #1493 diagnostic merged `c4af74f2bb2d3da1ef429fa0dd70e7ff5a7fbccc`). Artifact contains aggregate counts only (no names/contacts/free text/secrets).

## 2. Mandatory emergency operating policy used for this assessment

1. No affected student loses a paid session.
2. No affected student consumes a replacement allowance.
3. No penalty for students or teachers.
4. No undelivered class is falsely recorded delivered.
5. Previously earned teacher remuneration stays payable.
6. Affected introductory bookings remain valid.
7. Enrolment eligibility, promotional offers and payment deadlines remain protected.
8. Affected instalment/renewal requests are deferred.
9. Students retain account/support access.
10. No teacher is required to attempt unsafe or unauthorised connectivity arrangements.

Implementation stance: **existing functionality first**, no individual cancellation of hundreds of occurrences, no bulk database edit; do not create duplicate replacement obligations; do not misclassify interruption as student absence/teacher non-delivery; do not globally disable unrelated security/backup/reconciliation jobs; prefer safe reversible administration configuration; do not assume pending Schema 67 or PR #1489 exists in production. These are the owner's emergency policy requirements; production does not yet automatically enforce all of them (see §4–§5), so announcements/operator statements must not promise protections that depend on owner approval or undeployed code.

## 3. Exact production impact counts (`diagnose-production-release.yml` run `53228982005`)

Source artifact: `production-release-diagnostic-c4af74f2bb2d3da1ef429fa0dd70e7ff5a7fbccc/production-release-diagnostic.txt` (protected GitHub Actions artifact; generated `2027-01-02 01:23:53 UTC`). Read status null fields indicate a failed/absent table read and are never treated as zero.

> **Caveat:** country code `IR` and timezone `Asia/Tehran` are read-only proxies. They do not prove which person currently lacks connectivity. The final affected-teacher/student list must be confirmed by owner/operator per teacher/student report. All active students are included in impact assessment because students outside Iran may be taught by affected teachers in Iran.

### 3.0 Exact exposure highlights (operator summary)
- **14 active introductory confirmations are scheduled within the next 7 days — all 14 are `confirmed` (0 awaiting payment/provisioning), all with teachers in the `Asia/Tehran` proxy set; there are no upcoming intros in days 8–30.** Every one is exposed to `IntroCompletionDeadlineWorker` default-delivery 10 minutes after its scheduled end unless rescheduled/cancelled before that end or a deployed fix prevents it; rescheduling only moves the 10-minute default deadline to the new scheduled end and is not a permanent hold if the blackout continues.
- **8 canonical lessons are scheduled within 7 days, 16 within 14 days, 30 within 30 days** (all regular `standard`, 0 legacy/replacement/first-in-term; 6 teachers, all in `Asia/Tehran` proxy set). Every ended occurrence is exposed to `LessonCompletionAutomationWorker` presumed completion unless rescheduled/cancelled before the scheduled end or a deployed fix prevents it; pausing enrolment is ineffective (see §4/§5).
- **Deadline exposure:** 4 issued commercial offers (expiring ≤7d: 1; ≤14d: 4; ≤30d: 4; past expiry 0), 4 active continuation reservations (expiring ≤7d: 1; ≤14d: 4; ≤30d: 4; past expiry 0), **11 unsettled obligations** (AUD 1 / EUR 6 / GBP 3 / USD 1; overdue 0; due within 14 days 1; due within 30 days 7 — 6 in days 15–30, 4 not due within 30 days), no pending intro payment obligations or checkout sessions (0 rows), no cancelled/expired active items pending transition.
- **Request/waiting-list state:** 0 open unresolved intro requests, 3 requests preserved in `submitted/waiting_list`, 0 active allocation offers; no pending notification queue rows.
- **Renewal state:** 0 `recurring_enrolments` and 0 `renewal_cycles` currently exist. **Term-end renewal exposure is NOT measured:** `RenewalReminderWorker` selects canonical current Terms ending between now−2 days and now+17 days independently of `renewal_cycles`, and run `53228982005` did not count those Terms. Operator must perform a read-only check of current Terms ending in that 17-day window before assuming no renewal reminder exposure; future cycles and notification toggle asymmetry remain gaps (see §3.4/§4.1).

### 3.1 Students and teachers
| Student metric | Count |
|---|---|
| Active students (`status=active`, not archived) | 47 |
| Active students with active portal principal link | 47 |
| Active students with `country_code='IR'` | 0 |
| Active students with `timezone='Asia/Tehran'` | 0 |
| Active students with upcoming canonical lessons 7d / 14d / 30d | 8 / 8 / 8 |

Active students by country (sanitized; truncated=False): GB 7, DE 6, AU 5, AT 4, FR 3, SE 3, US 3, BE 2, DK 2, IT 2, NL 2, AE 1, CA 1, ES 1, GR 1, ID 1, KE 1, MY 1, NZ 1.

Active students by timezone (sanitized; truncated=False): Europe/London 7, Europe/Berlin 6, Europe/Vienna 4, Australia/Brisbane 3, Australia/Melbourne 3, Europe/Paris 3, Europe/Stockholm 3, Europe/Amsterdam 2, Europe/Brussels 2, Europe/Copenhagen 2, Europe/Rome 2, Africa/Nairobi 1, America/Chicago 1, America/Los_Angeles 1, America/New_York 1, Asia/Dubai 1, Asia/Kuala_Lumpur 1, Asia/Makassar 1, Europe/Athens 1, Europe/Madrid 1, Pacific/Auckland 1.

| Teacher metric | Count |
|---|---|
| Active teacher records (`status=active`, not archived) | 15 |
| Active teachers with active availability profile | 11 |
| Active teachers with `country_code='IR'` | 11 |
| Active teachers with `timezone='Asia/Tehran'` | 11 |
| Active teachers with upcoming canonical lessons 7d / 14d / 30d | 6 / 6 / 6 |
| Availability profile timezone counts | Asia/Tehran 11 (truncated=False) |

**Affected-teacher candidate set (country/timezone proxy):** active teacher IDs whose active availability profile timezone is `Asia/Tehran` = **11** (IDs 15, 16, 17, 19, 21, 23, 24, 27, 28, 29, 32). Four further active teacher records have no active availability profile and unknown timezone with zero upcoming lessons (IDs 25, 30, 31, 33) — operator must confirm whether they are operationally active; do not assume affected without confirmation. All 6 teachers with upcoming canonical lessons and all 7 teachers with upcoming intro confirmations are in the `Asia/Tehran` set.

Note: the earlier existing diagnostic reported `teacher_availability_integrity.active_teachers=11`; BCP counts active teacher records (15) and separately shows the 11 with active availability profiles / IR / Asia/Tehran, reconciling the two counts.

### 3.2 Scheduled regular classes and introductory/first classes (next 7/14/30 days, UTC)
| Window | Canonical total | Canonical intro/std/replacement/first-in-term | Legacy total | Active intro confirmations total (confirmed/awaiting_payment/pending_projection/awaiting_conference/retryable) |
|---|---|---|---|---|
| Next 7 days | 8 | 0/8/0/0 | 0 | 14 (14/0/0/0/0) |
| Next 14 days | 16 | 0/16/0/0 | 0 | 14 (14/0/0/0/0) |
| Next 30 days | 30 | 0/30/0/0 | 0 | 14 (14/0/0/0/0) |

**All 14 upcoming active intro confirmations fall inside the next 7 days** (14 confirmed, 0 awaiting payment/provisioning states); none are 8–30 days away. 8 canonical lessons (all standard) are within 7 days; 16 within 14 days; 30 within 30 days; all are scheduled regular `standard` lessons with 0 upcoming legacy lessons, 0 replacement lessons and 0 first-in-term lessons in these windows.

Intro confirmation states all-time: cancelled 9, confirmed 41. Intro request states all-time: closed/teacher_confirmed 41, closed/cancelled 8, closed/declined 4, submitted/waiting_list 3, closed/student_no_show 1. Open unresolved intro requests: **0**. Waiting-list requests (3) are preserved in `submitted/waiting_list`.

### Per-teacher upcoming load (all active teacher records; truncated flags all false)
| Teacher ID | Availability timezone | Canonical 7d/14d/30d | Active intro confirmations total (7d/14d/30d) | Legacy 7d/14d/30d |
|---|---|---|---|---|
| 15 | Asia/Tehran | 2/4/8 | 2 (2/2/2) | 0/0/0 |
| 16 | Asia/Tehran | 1/2/3 | 0 (0/0/0) | 0/0/0 |
| 17 | Asia/Tehran | 1/2/4 | 0 (0/0/0) | 0/0/0 |
| 19 | Asia/Tehran | 1/2/4 | 2 (2/2/2) | 0/0/0 |
| 21 | Asia/Tehran | 1/2/3 | 2 (2/2/2) | 0/0/0 |
| 23 | Asia/Tehran | 2/4/8 | 4 (4/4/4) | 0/0/0 |
| 24 | Asia/Tehran | 0/0/0 | 1 (1/1/1) | 0/0/0 |
| 25 | unknown | 0/0/0 | 0 (0/0/0) | 0/0/0 |
| 27 | Asia/Tehran | 0/0/0 | 0 (0/0/0) | 0/0/0 |
| 28 | Asia/Tehran | 0/0/0 | 1 (1/1/1) | 0/0/0 |
| 29 | Asia/Tehran | 0/0/0 | 2 (2/2/2) | 0/0/0 |
| 30 | unknown | 0/0/0 | 0 (0/0/0) | 0/0/0 |
| 31 | unknown | 0/0/0 | 0 (0/0/0) | 0/0/0 |
| 32 | Asia/Tehran | 0/0/0 | 0 (0/0/0) | 0/0/0 |
| 33 | unknown | 0/0/0 | 0 (0/0/0) | 0/0/0 |

Truncation flags: canonical=False, legacy=False, intro=False (bounded lists; none truncated).
- Canonical active lesson definition: `record_model=canonical_term_lesson_v1`, `lifecycle_state=authorised`, `archived_at IS NULL`, current `applicable_slot=1` non-superseded schedule version, start in window.
- Legacy active lesson definition: `record_model=legacy_phase1`, `status=scheduled`, `archived_at IS NULL`, current non-superseded legacy schedule version.
- Introductory active booking definition: `booking_request_confirmations.state IN ('confirmed','awaiting_payment','pending_projection','awaiting_conference','retryable')` (excludes `failed`/`cancelled`).
- Per-teacher breakdown is shown in the table above.

### 3.3 Pending enrolments, offers, payment deadlines and expiry processes
| Process / deadline | Count / state breakdown |
|---|---|
| Open unresolved intro requests / retention due within 7d / 14d / 30d (cumulative) | 0 / 0 / 0 / 0 |
| Booking allocation offers by state | accepted 43, declined 2, expired 1, superseded 3 |
| Active allocation offers total / due-or-overdue / due within 30d | 0 / 0 / 0 |
| Commercial offers by state | accepted 8, expired 1, issued 4, superseded 18 |
| Commercial offers issued expiring within 7d / 14d / 30d (cumulative) / past expiry | 1 / 4 / 4 / 0 |
| Continuation reservations by state | active 4, released 7 |
| Active continuation reservations expiring within 7d / 14d / 30d (cumulative) / past expiry | 1 / 4 / 4 / 0 |
| Intro payment obligations by state | none (0 rows) |
| Pending intro payment obligations past due / due within 7d / 14d / 30d (cumulative) | 0 / 0 / 0 / 0 |
| Intro checkout sessions by state | none (0 rows) |
| Commercial entitlements by state | issued 1, term_bound 7 |

### 3.4 Outstanding instalments, renewals and obligations
| Currency | Unsettled total | Overdue | Due within 7d (cumulative) | Due within 14d (cumulative) | Due within 30d (cumulative) | Amount minor units total |
|---|---|---|---|---|---|---|
| AUD | 1 | 0 | 0 | 0 | 0 | 25000 |
| EUR | 6 | 0 | 0 | 1 | 4 | 44250 |
| GBP | 3 | 0 | 0 | 0 | 2 | 22500 |
| USD | 1 | 0 | 0 | 0 | 1 | 12500 |

Total unsettled obligations: **11**; overdue **0**; due within 7d **0**; due within 14d **1**; due within 30d **7** (therefore 1 due in days 8–14 and 6 due in days 15–30; 4 are not due within 30 days). `amount_minor_total` is stored in each currency's minor units; do not convert/round or treat as payable actions here.

Recurring enrolments by state: none (0 rows). Renewal cycles by state: none (0 rows). Active non-terminal renewal charge/guarantee windows: none (0 rows).

**Renewal finding:** no `recurring_enrolments` or `renewal_cycles` rows exist in production at this snapshot (0/0). This does **not** prove no renewal-reminder exposure: `RenewalReminderWorker` selects canonical current Terms ending between now−2d and now+17d independently of renewal cycles; that Term-window count was **not measured** by run `53228982005`. Operator must perform a read-only check of current Terms ending in the next 17 days; future cycles also require owner-approved deadline policy.

### 3.5 Notification/automation queues and existing automation state
| Queue / table | States / total |
|---|---|
| booking_request_student_notifications | cancelled 15, failed 1, handed_off 142 |
| booking_allocation_notifications | cancelled 3, handed_off 35 |
| lesson_reschedule_notifications | cancelled 65, failed 13, sent 39 |
| notification_rule_events | processed 33 |
| notification_rule_deliveries | none |
| platform_outbox | delivered 33 |
| portal_notifications_total | 123 |

No pending, queued, scheduled, retryable or sending rows appear in any of these queues at snapshot time; counts are historical/terminal states. Reminder producers create future rows when workers run. Rule-engine cutover remains absent/0 enabled (keep OFF).
- Existing production diagnostic also reports notification rule-engine cutover option **absent/0 enabled events**; keep cutover **OFF**.
- Notification-specific canonical queue/delivery tables in the existing diagnostic had no active/pending rows; BCP counts show 33 processed rule events, 33 delivered `platform_outbox` rows, 123 `portal_notifications` total, and no pending/scheduled rows in the BCP queue tables (all counts are terminal/historical states). Provider message counts are historical (Meta WhatsApp sent 28; Telnyx delivered 44/sent 3/failed 3).
- Cron hooks observed scheduled in baseline: notification rule dispatch, lesson reschedule dispatch, Google Meet classroom worker, post-intro activation dispatch, notification dispatch, **lesson completion automation dispatch (every 5 min)**, Google Calendar projection dispatch. The diagnostic allowlist does not include `dzn_intro_completion_deadline` or `dzn_intro_payment_expiry_dispatch`; code registers them with unconditional `init` scheduling. Treat them as active for containment.

### 3.6 Other verified production baseline facts (existing diagnostic)
- Active teachers 11 (11 present teacher role/0 missing); teacher availability profiles 12 active; 93 active recurring rules; 18 configured instrument states.
- Canonical lessons: 50 authorised / 28 completed. Attendance cases: 6 settled, 1 ready_for_review, 4 adjudicated, conflicts 0; review queue 1 provider_anomaly case; absence claims 0.
- Attendance actors: provider-evidence configured **false**, settlement configured **false**, pending settlements 0; no automatic provider settlement is currently possible. However presumed lesson completion and intro default completion workers are separate and scheduled/registered (see §5).
- Post-intro preparations: 7 activated, 4 checkout_pending, 5 exception, 1 expired, 13 prepared; activation jobs 5 completed/3 failed (`meet_calendar_conference_mismatch`); plan choices 42; settlements 8; two-instalment offers 13 (accepted 4, issued 3, superseded 6).
- Finance exceptions: 15 open `snapshot_missing_for_lesson`; open commercial exceptions 0; reconciliation pending 0; refund/chargeback evidence counts 0.
- Meet: classroom enabled default true; auto-reconcile true; organizer OAuth connected/verified/active; upcoming probe 62 classrooms all recording-disabled; 25 active configured classrooms / 81 disabled / 16 other; meeting worker healthy/scheduled.
- Stripe: live mode active execution enabled in one live account row; top-level `execution_enabled` false; test account disabled. Do not dispatch payment execution or charge commands.

### 3.7 Actionable admin links
Base: `https://delnavazan.com/wp-admin/` (WordPress admin required; exact capabilities listed per action).

| Purpose | Link |
|---|---|
| Academy overview / Needs attention / Coverage clock | `admin.php?page=dzn-academy-dashboard` |
| Enrolments — intro ledger, booked intros dialogs, waiting list | `admin.php?page=dzn-academy` |
| Booking requests | `admin.php?page=dzn-booking-requests` (record: `&request_id=<id>`) |
| Booking coordination / class admin | `admin.php?page=dzn-booking-request-coordination` |
| Teachers workspace — status/intake, temporary unavailability, classes, finance | `admin.php?page=dzn-teachers-menu&id=<teacher_id>#teacher-status` |
| Students workspace — profile, intake, enrolments, lessons, actions | `admin.php?page=dzn-student&id=<student_id>` |
| Enrolment workspace — booking/class/term records | `admin.php?page=dzn-enrolment-workspace` (class: `&class_id=<lesson_id>`; booking: `&request_id=<id>`) |
| Class record | `admin.php?page=dzn-lesson&id=<lesson_id>` |
| Attendance review | `admin.php?page=dzn-attendance-review` |
| Attendance & post-intro workspace | `admin.php?page=dzn-attendance-workspace` |
| Post-intro automation — inspect | `admin.php?page=dzn-post-intro&post_intro_admin=inspect&enrolment_id=<id>` |
| Notifications — per-event/channel switches | `admin.php?page=dzn-notifications` (default events; deep link `&tab=templates&template=<event_key>`) |
| Configuration Centre — announcements | `admin.php?page=dzn-configuration&section=announcements` |
| Configuration Centre — content/notices/portal help | `admin.php?page=dzn-configuration&section=content` |
| Configuration Centre — features | `admin.php?page=dzn-configuration&section=features` |
| Configuration Centre — reminder timing | `admin.php?page=dzn-configuration&section=business_parameters` |
| Policy — booking horizon / academy clock / quiet hours | `admin.php?page=dzn-policies` (`#booking-horizon`, `#academy-clock`, `#quiet-hours`) |
| Teachers workspace — Availability section | `admin.php?page=dzn-teachers-menu&id=<teacher_id>#teacher-availability` (legacy `dzn-teacher-availability` screen is not registered) |
| Finance workspace | `admin.php?page=dzn-finance` |
| Communications/diagnostics | `admin.php?page=dzn-communications` |
| System health / diagnostics | `admin.php?page=dzn-system-health` |
| Integrations | `admin.php?page=dzn-integrations` |

## 4. Existing-control feasibility matrix (what can be done NOW without deployment)

| Area | Existing control (admin path) | What it actually does | Safe/reversible? | Limitation / gap for BCP-001 |
|---|---|---|---|---|
| Stop new booking assignment for a teacher | Teachers → Status & intake → **Change student intake** (`accepting/limited/paused`) | `accepting_state=paused` affects new matching/offers only; existing students remain. Capability `dzn_manage_teaching_eligibility`. | Yes; immediate; revert to previous state. | Does not cancel/hold existing lessons/intros; does not stop public request submission; does not stop automation. |
| Stop new booking availability for dated/open-ended period | Teachers → **Temporarily unavailable**: date range, blank end = open-ended until reactivated; "Review conflicts" then confirm | Writes blocked availability exceptions; blocks new eligible booking slots from effective date; does **not** cancel confirmed lessons; shows conflict list with links. Reactivate removes only future temporary blocks, preserves history. Capability `dzn_manage_teacher_availability`. | Yes; reversible per teacher. | Does not cancel/reschedule conflicting lessons; does not stop lesson/intro auto-completion; does not pause public intake; max bounded period has limit but open-ended allowed. |
| Pause one enrolment | Student workspace / teacher workspace **Pause** canonical enrolment (`dzn_manage_canonical_enrolment_lifecycle`) | Changes enrolment lifecycle `current→paused` with evidence/audit. | Reversible (`resume`). | Does **not** change future lesson schedules/status; completion automation selects authorised lessons regardless of paused enrolment; not a reliable interruption hold. |
| Reschedule/cancel one intro booking | Enrolments → booked introduction row → **Reschedule introduction** / **Cancel introduction** / **Allocate Teacher** / **Rebook introduction** | Reschedule moves confirmation (total-override attestation; normal reschedule notification/provider revision); cancel closes booking/cancels (irreversible from that page; notifications, provider retraction); rebook replaces introduction atomically (refuses if plan already holds money). | Reschedule/rebook safe per booking; cancel is not reversible from UI. | Per-record only; not feasible for hundreds; requires operator decisions; policy says keep intro bookings valid, so cancellation not preferred. |
| Reschedule/cancel one class | Enrolments class row **Change the class time** / **Cancel the class** (reason required; some reasons restore entitlement), class record | Canonical schedule revision/cancellation with audit. | Reversible via another reschedule where allowed; cancellation needs reason/care. | Per-class only; no bulk suspension; auto-completion can mark lessons before operator reaches them. |
| Wait-list preservation | Enrolments/Coordination → **Retire to waiting list**; waiting list table → **Confirm booking**; auto-retire only for `terminal_offer_window_closed` | Waiting list keeps `lifecycle_status=submitted`, `resolution_state=waiting_list`, durable waiting entry + original weekday/time facts; reactivation returns to unresolved. Requests retention 24 months. | Preserves request; admin can reactivate/confirm. | No global toggle to pause public intro intake; new requests still submit; teacher unavailability may cause coordination/no-match flows. |
| Public intake suspension | No global kill switch found. Policy **Introductory booking horizon** (`INTRO_BOOKING_HORIZON`) accepts whole weeks 1–104 only; public form still available; announcement/notice only. | Horizon controls how far ahead a requested date can be; 1 week does not block tomorrow..+7 days. | Config change reversible/prospective. | **Gap:** cannot pause intro intake while preserving waiting-list requests; announcement + teacher unavailability are soft controls only. |
| Website/student/teacher announcement | Configuration Centre → Announcements (`announcements.items`, up to 20; audience public/student/teacher/all; enabled, starts_at/ends_at, style notice/info/warning/maintenance); Content `content.home.notice_html`, `content.portal.student_help`, `content.portal.teacher_help`; feature flags `feature.public_announcements`, `feature.portal_student_announcements`, `feature.portal_teacher_announcements`, `feature.dashboard_instructions`; `content.admin.dashboard_instructions` | Publish immediate announcement banner and homepage notice/help text; admin dashboard notice. Draft→preview→publish, versioned/audited; restore previous version available. Capabilities `dzn_view_configuration`, `dzn_manage_configuration`, `dzn_publish_configuration`. | Safe, reversible, no deploy. | Presentation only; does not stop automation, deadlines or schedules; existing announcements max 20. |
| Class/intro/attendance/renewal notification suppression | Notifications → per-event master toggle and per-channel toggles (website/email/WhatsApp/SMS); policy SMS routing Iran/International Off. | Toggle effects differ by producer: portal inbox requires master event ON + website channel ON; WhatsApp/SMS policy requires master event ON + channel ON; several email senders check only the email channel switch and not the master event switch; `RenewalReminderWorker` checks portal first and skips email/WhatsApp when portal cannot record (master OFF or website channel OFF stops all). See §4.1 truth table. Preferences retained on re-enable; audited. | Reversible; global per event (all students/teachers), not per-recipient. | **Not a universal kill switch:** `RenewalReminderWorker` email is not stopped by email-channel OFF alone; `RenewalAutomationNotificationService` email needs email-channel OFF (master OFF alone leaves email); `CanonicalAttendanceNotificationService` absence emails and `AttendanceEscalationWorker` emails bypass toggles entirely; existing queued rows remain. Safe suppression recipe: turn OFF master event AND email channel (and WhatsApp/SMS if enabled), except direct-email bypasses. SMS routing Off is not recommended as first-line containment; verify security/OTP/account impact before considering it. |
| Notification rule engine | Cutover option absent/0 events | Legacy producers own events. Keep cutover OFF; existing rule-builder rules disabled/absent. | Current state. | Do not enable cutover during emergency; rules are not a containment mechanism. |
| Reminder timing | Configuration Centre → `business.reminder.intro_lead_minutes`, `business.reminder.lesson_lead_minutes` (5–10080 minutes) | Adjusts lead time for future reminder checks; existing queued not rewritten. | Reversible. | Min 5 min still sends 5 min before; not a pause; event toggle is the pause when effective. |
| Classroom/Meet behaviour | Integrations Google Workspace/Meet; recording disabled; auto-reconcile true. | Meet classroom worker can provision/reconcile; recording disabled; organizer OAuth active. | Leave operational controls intact. | **No switch to stop `IntroCompletionDeadlineWorker` default-delivery 10 min after intro end** (see §5). Do not disable unrelated integration controls casually; evidence needed. |
| Academic/teacher remuneration & finance | Finance workspace; monthly statement automation default-off; teacher rates/statements immutable history; payment receipts outbox. | Review-only; no new charges/refunds/statements; prior earned pay remains. | Read-only / no action. | No bulk block/defer UI for commercial offers/continuation reservations/intro payment due dates; individual `Resume enrolment` recovery exists after lapse. Do not edit DB. |
| Maintenance mode | WordPress maintenance mode / `deactivate-production-maintenance.yml` | Blocks public site/admin rendering; used for deploy recovery only. | Not recommended. | Would break student account/support/payment access and is not a business-suspension control. Do not activate. |

### 4.1 Existing notification event controls mapped to BCP-001
- **Preserve / do not suppress:** payment receipts and refund updates (FinanceNotificationService durable outbox, not catalogue-toggle-driven), security/account/support access messages, payment verification/reconciliation evidence, admin ability to operate (do not disable notification dispatch worker or Stripe webhook intake, backups, reconciliation).
- **Toggle truth table (source-verified; `RenewalReminderWorker` and `RenewalAutomationNotificationService` checked in current worktree and production build `main-a18f8ec88f57`):**

| Event / worker family | Master event OFF | Website channel OFF | Email channel OFF | WhatsApp channel OFF | Effective suppression |
|---|---|---|---|---|---|
| `renewal.reminder_14d/7d/due.student` (`RenewalReminderWorker`) | Stops portal + email + WhatsApp (portal recorder returns null → worker skips before email/WhatsApp) | Stops all (same portal-first skip) | **Email still sends**; portal/WhatsApp unaffected | Stops WhatsApp only | Master OFF stops all (or master OFF + email OFF); website OFF also stops all; **do not rely on email-channel OFF alone** |
| `renewal.guarantee_deadline_approaching.student`, `renewal.manual_payment_required.student`, `renewal.term_lapsed.student` (`RenewalAutomationNotificationService`) | Stops portal + WhatsApp; **email still sends** | Stops portal; email unaffected | Stops email; portal/WhatsApp unaffected | Stops WhatsApp | Full suppression requires master OFF **and** email channel OFF; email-channel OFF alone stops email only |
| `attendance.absence_reported.admin`, `attendance.absence_reported.teacher` (`CanonicalAttendanceNotificationService`) | Portal/SMS stop; **direct email still sends** | Portal stops; direct email still sends | No effect on direct email | n/a | Email cannot be suppressed via UI toggle |
| `AttendanceEscalationWorker` (teacher 24h/admin 48h) | **Direct email still sends** (no toggle consulted) | No effect | No effect | n/a | Cannot be suppressed via UI toggle |
| Other catalogue producers (lesson/intro reminders, booking allocation/coordination, etc.) | Portal/WhatsApp/SMS respect master; email senders that check only the email channel may still send | Portal stops; others depend on producer | Stops email where producer checks email channel; portal/WhatsApp/SMS unaffected | Stops WhatsApp where used | For reliable full suppression turn OFF master event **and** email channel (and WhatsApp/SMS if enabled); verify per event |

- **Candidates to suppress globally (reversible)** only if owner accepts temporary collateral for unaffected students/teachers:
  - `lesson.reminder.student`, `booking.intro_reminder.student` — class/intro reminders. Use master OFF + email channel OFF (and WhatsApp/SMS if enabled); verify producer behavior.
  - `booking.no_match.student`, `booking.waiting_list_match_found.student`, `booking.coordination.teacher`, `booking.new.teacher` — booking allocation/coordination churn. (Admin `booking.submitted.admin`/`booking.referral.admin` may be kept for visibility.)
  - `attendance.absence_reported.admin`, `attendance.absence_reported.teacher` — portal/SMS gated; **email direct bypass remains** (see §5).
  - `renewal.reminder.student`, `renewal.reminder_14d.student`, `renewal.reminder_7d.student`, `renewal.reminder_due.student`, `renewal.guarantee_deadline_approaching.student`, `renewal.manual_payment_required.student`, `renewal.term_lapsed.student` — use the truth table above: for `RenewalReminderWorker` events master OFF stops all (email-channel OFF alone fails); for `RenewalAutomationNotificationService` events use master OFF **and** email channel OFF.
  - `post_intro.invitation.student`, `post_intro.survey.student`, `post_intro.term_payment.teacher` — suppress continuation invitations/survey until recovery; does not undo wrong recorded outcomes (must fix records).
  - `booking.confirmed.student`, `booking.rescheduled.student`, `booking.cancelled.teacher`, `lesson.cancelled.student`, `lesson.cancelled.teacher` — review before toggling; needed if operator reschedules and wants to inform new time; do not leave false cancellations; choose manual/targeted communications instead if toggled.
  - `direct_term.payment_link.student` — payment link event; if suppressing, ensure payment deadlines/links are not being sent expired; preserve receipts and existing paid arrangements.
- Keep `NotificationRuleCutoverService` OFF (cutover option absent/0 enabled). Do not change notification template copy to imply cancellation/penalty; announce via Configuration Centre banner/homepage/portal help using owner-approved §9 copy.

## 5. Critical gaps requiring emergency corrective action (existing controls are NOT sufficient)

The following automated consequences are in shipped production code (`main-a18f8ec88f57`) and have **no safe admin toggle/global containment**:

1. **Intro default-completion (false delivered risk — P0/P1 emergency):** `IntroCompletionDeadlineWorker` (`dzn_intro_completion_deadline`, every 5 min, grace `PostIntroPreparationService::AUTOMATIC_COMPLETION_GRACE_SECONDS = 600`, no feature flag) evaluates ended booking classrooms with an active slot and a confirmed non-erased booking; it first tries Google Meet evidence; if evidence does not qualify, it records `delivered` by default (`recordAutomaticCompletion`), writes audit `intro_attendance.default_completed` and can trigger post-intro continuation preparation/payment invitation. Under blackout an intro that did not happen will be marked delivered ~10 minutes after scheduled end. Existing UI can only reschedule/cancel affected intro per booking before end (or correct afterwards via re-organise/rebook paths); no switch to pause worker.
2. **Canonical lesson presumed completion (paid-session consumption risk):** `LessonCompletionAutomationWorker` (`dzn_lesson_completion_automation_dispatch`, every 5 min, observed scheduled; no admin switch) presumes completion of ended `authorised` canonical lessons without a delivery outcome/settlement_pending case after their scheduled end. It records lifecycle `completed` with `canonical_lesson_presumed_completed` and captures a Finance snapshot (`presumed_completion`). It is explicitly **not** verified delivery (payability pending/presumed_completion_review, not payable), but it is a completed lesson in lifecycle/progress and can lock the occurrence against normal rescheduling, creating mass manual corrections and appearing to consume a paid session. No bulk admin control; only pre-end reschedule/cancellation or a deployed fix prevents it, and pausing an enrolment is ineffective (the worker and authority accept paused enrolments).
3. **Intro payment expiry / slot release:** `IntroPaymentExpiryWorker` (`dzn_intro_payment_expiry_dispatch`, every 2 min, no switch) expires pending intro payment obligations when `payment_due_at` lapses (`min(created_at + 7 days, class start)`), transitions confirmation `awaiting_payment→failed`, closes checkout/delivery, refers request `payment_deadline_lapsed` and releases the slot. No admin UI to extend `payment_due_at`; existing recovery reopens payment window per case after lapse but slot can be lost. Affected students must not lose intro slot/payment deadline.
4. **Renewal reminder toggle asymmetry, unmeasured 17-day Term window and no deferred deadlines:** `RenewalReminderWorker` selects canonical current Terms ending between now−2d and now+17d independently of `renewal_cycles`; that Term-window count was **not measured** by run `53228982005`. Its portal-first order means master event OFF or website channel OFF stops portal/email/WhatsApp, while email-channel OFF alone does **not** stop email. `RenewalAutomationNotificationService` email checks only the email channel switch (master OFF alone leaves email sending; master OFF + email OFF suppresses). Renewal cycles store `guarantee_deadline_at`/`automatic_charge_at` and existing cycles are not extended by changing versioned policies (policies snapshot at cycle open; no extend transition/UI). No shipped cron worker calls `CollectionIntentService::scheduleAutomaticCharge`/`PaymentExecutionService::submitCollection`; do not manually trigger payment execution during suspension. Affected Term/payment deadlines still need owner-approved deferral and accurate notices.
5. **Commercial offer / continuation reservation expiry:** issued commercial offers/expires_at and active continuation reservations/expires_at are enforced at checkout/payment/activation/resume (no expiry sweep worker found), so expired deadlines block payment/activation after blackout; existing `Resume enrolment`/`reopenContinuation` can reopen a payment window per case, but there is no bulk/affected-student deferral or preserved guarantee. Affected instalment/renewal/promo deadlines require deferral.
6. **Booking allocation churn / no global intake pause:** `BookingAllocationWorker` (`dzn_booking_allocation_dispatch`, every 2 min) expires offers per lead-time policy; terminal gate auto-retires request to waiting list (request preserved, no-match notice). Teacher unavailability/paused intake only changes candidate availability; public submission POST has no kill switch and remains open; new requests can arrive during blackout and allocate/coordinate/retire. Waiting list preserves requests; no duplicate replacement obligations should be created.
7. **Attendance absence/escalation email bypass and potential misclassification:** `CanonicalAttendanceNotificationService` absence-report emails bypass UI toggles (portal/SMS gated); `AttendanceEscalationWorker` emails teacher after 24h/admin after 48h with no toggle. Canonical provider-evidence/settlement system actors are unconfigured (false/false, pending 0), so no automatic provider adjudication; attendance review is manual. Instruct students/teachers not to file absence/non-delivery claims for suspended classes so replacement allowance isn't consumed or misattributed.
8. **No suspension-aware boundary/evidence/recovery primitive:** no explicit start/end suspension window for teacher/academy, no suspension label/evidence distinct from absence/non-delivery, no automatic exclusion of suspended occurrences from completion/expiry/reminder/attendance/finance automation, no idempotent bulk recovery/rescheduling tool, no deadline deferral/restoration audit, and no suspension-aware reopening gate. Deployment of any code fix is currently blocked by the deployment-runner decision (see §7).

Immediate practical consequence: existing UI can pause new bookings, publish notices, stop some notifications and individually move records, but **cannot safely contain automatic false intro completion, presumed lesson completion, intro payment expiry, renewal reminder toggle asymmetry/unmeasured Term exposure or bulk deadline/number-of-hundreds changes**. A narrowly scoped emergency corrective change is justified only with explicit owner approval as a feature-freeze exception (proposal in §8).

## 6. Immediate safe actions (owner/operator, no AI production writes)

Order of operations; record operator, time, scope and result for every action:

1. **Preserve baseline evidence:** save the new BCP diagnostic artifact and existing production diagnostic; do not change maintenance mode; do not delete data; do not enable notification rule cutover; do not disable backups/security/reconciliation/Stripe webhook intake.
2. **Publish owner-approved Persian emergency notice** (Configuration Centre → Announcements, Content, Portal help) with public/student/teacher audience and end date when incident closes. Use only §9 immediate factual copy (≤600-char banner, ≤2,000-byte HTML notice, ≤600-char portal help); do not promise automatic deadline/entitlement preservation until owner approves policy and controls exist; qualify support access and verify contact details before publishing.
3. **Contain new intro assignment for confirmed-affected teachers:** Teachers workspace → Status & intake → Student intake = Paused; review conflicts and apply Temporary unavailability open-ended (blank end = until reactivated) with reason; do not cancel existing lessons; do not require unsafe connectivity. Confirm per teacher (country/timezone is only a starting list).
4. **Do not bulk cancel or manually edit database.** For the **14 confirmed upcoming introductions (all within 7 days)** that would otherwise hit the 10-minute default completion before a code fix can deploy, inspect them immediately in Enrolments and consider existing per-booking **Reschedule introduction** (total-override, preserves validity, no new payment) where operationally feasible; record each new end (rescheduling only moves the 10-minute default deadline to the new scheduled end, not a permanent hold if the blackout continues); notify via controlled path; avoid `Cancel introduction` unless owner explicitly decides. Do not misclassify as no-show/absence.
5. **Notification containment:** toggle off only optional operational events listed in §4.1 where owner accepts global collateral, using the truth table there; for reliable UI suppression turn OFF master event **and** email channel (and WhatsApp/SMS if enabled), except absence/escalation direct-email bypasses; verify payment receipts, security/account/support messages still arrive; do not claim direct-email bypasses are contained. Do not enable rule cutover. Do not stop notification dispatch worker.
6. **Booking/website continuity:** keep public site and portal accessible (no maintenance mode); announcements explain temporary suspension; preserve existing requests/waiting list; do not delete teacher availability or historical bookings; do not change booking horizon expecting a pause (minimum 1 week; not a stop). Review incoming public requests; use coordination/waiting-list retirement only when appropriate and keep request records.
7. **Payment/renewal safety:** do not run payment execution/charge commands or refunds; preserve verified payment receipts and webhook intake; at snapshot there are 0 pending intro payment obligations/checkout sessions, 4 issued commercial offers and 4 active continuation reservations with expiry exposure (1/4/4 expiring within 7/14/30 days cumulative; see §3.3), and 11 unsettled obligations (7 due within 30 days: 1 within 14 days, 6 in days 15–30; 0 overdue); note these for owner deferral decision; also perform a read-only check of canonical current Terms ending within 17 days because `RenewalReminderWorker` exposure was not measured; do not tell students their deadline is cancelled unless policy approved; use existing `Resume enrolment` per case after connectivity returns if lapsed; keep paid/frozen offers/eligibility snapshots intact. Do not alter rates/statements; earned remuneration remains payable.
8. **Attendance/finance discipline:** do not mark affected classes delivered/absent/non-delivery; do not submit or adjudicate absence claims for suspended classes; monitor the Attendance review page (`admin.php?page=dzn-attendance-review`) and Finance exceptions; keep existing 15 open Finance exceptions and 1 review-queue case in normal controlled recovery, not mixed with blackout.
9. **Owner decision + emergency corrective proposal:** approve/decline §8; if approved, resolve deployment-runner path first (see §7) so a reviewed emergency code change can deploy; until then, continue manual containment per above and document residual risk.

## 7. Deployment-runner constraint (must not be bypassed)

- Production serves build `main-a18f8ec88f57` / schema 66. PR #1492 merged `1b898ec5a0951a66f3ec4453fad1191f70e495f8` migrated compatible production-SSH jobs to `ubuntu-slim`, but `deploy-production.yml` remains on `ubuntu-24.04` because its failure-path smoke/confirmation/rollback can exceed the 15-minute hard limit with inadequate margin; `publish-articles.yml` also remains on `ubuntu-24.04`.
- Schema 67 / migration 104 release is still blocked pending owner decision on deployment-runner path: reviewed split workflow (preserve unreduced smoke/rollback) vs previously documented fixed-egress/self-hosted path (no broad allowlist/firewall disable/new purchase) vs another owner-approved option.
- This emergency session did not bypass the blocker, did not dispatch deploy, and did not modify production. Any emergency corrective code requires owner feature-freeze exception + independent review + exact-head green CI + canonical deployment after runner path is resolved. Existing-admin-configuration containment is available immediately because it needs no deploy.

## 8. Narrowly scoped emergency corrective proposal (only if owner approves feature-freeze exception)

**Minimum viable suspension primitive** — reversible, audited, bounded, no unrelated changes, no duplicate obligations:

- Explicit suspension scope: subject type `teacher` (confirmed affected teacher ids) and/or `academy`, optional course/instrument filter only if owner requires; effective `start_utc`/`end_utc` or open-ended until operator end; required reason/evidence note; actor; immutable audit event for start/update/end; optimistic version/idempotency; no direct database edit; admin capability gated; optionally surfaced in support diagnostics read-only.
- **Suspension semantics (while active):**
  1. Exclude suspended teacher/academy occurrences from `LessonCompletionAutomationWorker` presumption and `IntroCompletionDeadlineWorker` automatic default-delivery; preserve `authorised`/scheduled lesson and `confirmed`/`awaiting_payment` intro confirmation; do not create delivered/no-show/teacher-non-delivery outcomes, continuation payment invitations, Finance presumed-completion snapshots, or replacement consumption. Record an explicit administrative-suspension evidence/audit fact (not student absence/teacher fault).
  2. Suspend `IntroPaymentExpiryWorker` expiry and defer `payment_due_at` (or preserve obligation/confirmation/slot without expiry) for affected confirmations/obligations until suspension end + operator-defined grace; preserve checkout/session linkage; on resume expose new deadline and resend valid link; no slot release during suspension; idempotent and reversible.
  3. Defer commercial offer/continuation reservation/intro payment/renewal/instalment deadlines for affected students: preserve existing frozen commercial/price/promo snapshots, prevent lapse/expiry consequences, record deferred-from/deferred-to evidence; do not change accepted prices/invoices; operator chooses new deadlines prospectively on resume; no automatic charge execution; no silent rewrite of historical policy rows.
  4. Make reminders/operational notices suspension-aware at both producer and delivery worker (including direct-email bypasses and channel-only switches): suppress lesson/intro reminders, renewal/deadline reminders, absence/escalation and post-intro payment invitations for suspended subjects during suspension; preserve account/security/support/payment receipts; keep notification rule cutover OFF; no stale queued send on resume.
  5. Booking/intake continuity: while active, provide an audited admin-controlled intake pause (public form shows notice and preserves submitted intent/wait-list capture; no new allocation/offer rotation/terminal retirement due to suspension; existing requests/waiting list preserved; no deletion of availability/history; no auto-reopen). If scope is teacher-only, allocation treats suspended teachers as temporarily unavailable without penalising request or offering/forcing unsafe commitment; no duplicate replacement.
  6. Attendance review/claim handling: do not automatically classify suspension as absence; block or flag claims created against suspended occurrences for operator review rather than consuming replacement allowance; preserve evidence; no auto-adjudication.
  7. Controlled resumption (no auto-reopen): explicit operator action per teacher/scope after verifying connectivity/availability; optionally structured resume checklist; resumption does not auto-reschedule series; existing canonical reschedule/rebook/class-change authorities reconstruct schedules without duplicates, prioritising prior intro/first classes and preserving student-teacher relationships; deadlines restored prospectively; no duplicate makeups; no replacement allowance consumption for academy-suspension makeups (policy configured/approved); audit all.
  8. Reconciliation/report: read-only summary of suspended occurrences, deferred deadlines, suppressed notifications (and any bypass/fallback), affected students/teachers, and recovery status; idempotent reconciliation verifies no false delivered/absent, no lost paid session, no duplicate obligation, previously earned remuneration untouched.
- **Explicitly out of scope:** unrelated security/backup/reconciliation/recording/Stripe webhook/account/support changes; global maintenance mode; broad firewall/runner changes; bulk cancellation; silent database edits; changing frozen accepted prices/invoices/completed transactions; enabling notification rule cutover; assuming Schema 67/PR #1489 exists in production; replacing canonical authorities or creating a second booking/finance/notification store.
- **Acceptance/verification before deployment:** source contracts + unit + disposable MariaDB runtime proving start/end audit, idempotent suspend/resume, exclusions for both completion workers/intro expiry/notification toggle asymmetry and direct-email paths/allocation/attendance claims, preserved entitlements/slot/prices/eligibility, no duplicate obligations, resumption reconstruction/no duplicates/no allowance consumption, notification receipts preserved, cutover off, read-only diagnostics; independent temporary review (or primary reviewer when available) APPROVED exact head; exact-head required CI; canonical deploy + post-deploy diagnostic; rollback flag/revert path with no schema/data loss (prefer no-schema additive option/flag if feasible).
- Owner decision needed: approve/decline; confirm whether suspension scope should include academy-wide or affected teachers only; confirm whether intake should pause globally; confirm deadline extension length/grace; confirm deployment-runner path so any approved change can actually deploy.

## 9. Emergency announcement copy (Persian — owner approval required before publishing)

**Field limits verified from `ConfigurationCentreController` and `ConfigurationValidator`:** announcements admin UI title input `maxlength=120` (server validator allows ≤160 characters); announcement message textarea `maxlength=600` (server validator allows ≤2,000 multibyte characters; keep ≤600 for admin-UI paste consistency and REST/CLI parity); `content.home.notice_html` max_length 2,000 **bytes** (`strlen`); `content.portal.student_help` / `content.portal.teacher_help` max_length 600 characters; announcement text is plain text (`strip_tags` must equal text; no markup). The immediate notice below was validated locally with `ConfigurationValidator::validate`: `announcements.items` OK (title 41 characters, message 542 characters / 994 UTF-8 bytes), `content.home.notice_html` OK (HTML 549 characters / 1,001 UTF-8 bytes), `content.portal.student_help` and `content.portal.teacher_help` OK (542 characters). **No unenforced guarantee** (deadline preservation, session credit, no-absence-immunity, payment-stop instruction) is included; owner approval is required before publishing, and post-approval commitments in §9.4 may only be published once the approved policy and deployed controls actually exist.

### 9.1 Immediate factual notice (owner-approved wording; use in announcements)
- Title (41 chars): `اطلاعیه مهم درباره کلاس‌ها و جلسات آشنایی`
- Audience: `all` (or separate `public`, `student`, `teacher` banners with the same text); style `warning` or `notice`; enabled; starts now UTC; ends when incident closes.
- Message (542 chars, 994 UTF-8 bytes; plain text, no markup):
  «درود بر هنرجویان و استادان دلنوازان. به دلیل اختلال گسترده اینترنت در ایران، برگزاری برخی کلاس‌ها و جلسات آشنایی در روزهای آینده ممکن است مختل شود. آکادمی وضعیت را بررسی می‌کند و جزئیات زمان‌بندی جدید، نحوهٔ جبران جلسات و هر تصمیم مربوط به مهلت‌ها پس از تأیید مدیر آکادمی اطلاع‌رسانی می‌شود. لطفاً برای کلاس‌های آسیب‌دیده درخواست غیبت یا عدم برگزاری ثبت نکنید و برای برگزاری کلاس از راه‌های ناامن اقدام نکنید. بخش پشتیبانی وب‌سایت در دسترس است؛ در صورت امکان از طریق اطلاعات تماس وب‌سایت با ما در ارتباط باشید. از صبر و همراهی شما سپاسگزاریم.»

### 9.2 Homepage notice HTML (`content.home.notice_html`, front page only)
- Exact HTML (549 chars / 1,001 UTF-8 bytes ≤ 2,000-byte limit; validated OK):
```html
<p>درود بر هنرجویان و استادان دلنوازان. به دلیل اختلال گسترده اینترنت در ایران، برگزاری برخی کلاس‌ها و جلسات آشنایی در روزهای آینده ممکن است مختل شود. آکادمی وضعیت را بررسی می‌کند و جزئیات زمان‌بندی جدید، نحوهٔ جبران جلسات و هر تصمیم مربوط به مهلت‌ها پس از تأیید مدیر آکادمی اطلاع‌رسانی می‌شود. لطفاً برای کلاس‌های آسیب‌دیده درخواست غیبت یا عدم برگزاری ثبت نکنید و برای برگزاری کلاس از راه‌های ناامن اقدام نکنید. بخش پشتیبانی وب‌سایت در دسترس است؛ در صورت امکان از طریق اطلاعات تماس وب‌سایت با ما در ارتباط باشید. از صبر و همراهی شما سپاسگزاریم.</p>
```

### 9.3 Portal help (`content.portal.student_help`, `content.portal.teacher_help`)
- Use the same §9.1 message text (542 chars ≤ 600-character limit; validated OK). Do not add promises of automatic deadline/entitlement protection.

### 9.4 Conditional post-owner-approval commitments (DO NOT publish until owner approves policy AND controls are deployed/verified)
- Only after the owner approves the §11 policies and the required emergency change is deployed and verified (or an existing control is proven), publish an approved update stating the actual handling, for example: whether affected sessions are held/rescheduled without penalty, how make-up sessions affect replacement allowance/term length, how payment/renewal/instalment/offer/reservation deadlines are deferred, and how previously earned teacher remuneration is preserved.
- Do not state "do not pay or renew", "deadlines are preserved", "no session is lost", "no replacement allowance is consumed" or "no absence is recorded" before a real control or owner-approved process exists; support access depends on each user's connectivity and can only be stated as availability of the website/contact channel.

### 9.5 Publishing controls
- Verify `feature.public_announcements`, `feature.portal_student_announcements`, `feature.portal_teacher_announcements` are enabled; verify footer contact email/phone displayed correctly; create draft, preview, then publish with a reason; restore previous version if needed. Announcement changes are config-only, no deploy.

## 10. Controlled reopening and recovery procedure (no automatic reopen)

1. **Owner/operator confirmation (not time-based):** verify stable connectivity for each teacher individually (portal/login, Google Meet/classroom access, availability) and confirm no brief-improvement auto-reopen; record who/when/evidence; keep waiting list and pending requests preserved.
2. **Reactivate teachers:** clear temporary unavailability via Teachers workspace **Reactivate availability** (removes only future blocks/history preserved); restore student intake to appropriate state (`accepting`/`limited`), preserve existing student-teacher relationships, review availability rules/booking priority; no unsafe connectivity requirement.
3. **Reschedule/reconstruct without duplicates:** prioritise affected previously booked intro classes/first educational classes; use canonical reschedule/rebook/class-change authorities (or suspension-aware recovery tool if approved) with idempotency; confirm no duplicate lessons/confirmations/calendar events/Meet classrooms/obligations; preserve original booking/termination evidence; do not create duplicate replacement obligations.
4. **Restore deadlines:** set/resend new payment/renewal/instalment deadlines prospectively with audit; restore offers/promotional eligibility/position; use existing `Resume enrolment`/`reopenContinuation` for lapsed cases where needed; verify intro payment due dates; preserve receipts and accepted snapshots; no penalties.
5. **Reconcile attendance/entitlements/finance:** inspect any default/presumed completions created during blackout; correct via canonical pathways without classifying as student absence/teacher fault; confirm no paid session lost and no replacement allowance consumed by academy interruption; reconcile lesson count/term progress, entitlements, obligations, payments, payability/snapshots; previously earned teacher remuneration remains payable; document any Finance exceptions/recovery action; do not misreport Finance exceptions as resolved.
6. **Resume notifications:** re-enable suppressed events only after deadlines/queues verified; clear/suppress stale queued messages; keep notification rule cutover OFF; verify account/security/payment receipts remain intact; send targeted reopening announcement with new schedule; monitor dispatch worker health.
7. **Close incident:** verify diagnostic read-only after recovery, record metrics/residual risks, update registers (DZN-BCP-001, ORP findings/remediation if applicable), confirm no production state left in unintended maintenance/suspension, obtain owner acceptance; maintain deployment-runner observation (ORP-INFRA-007/REM-052 still OPEN).

## 11. Emergency business-rule ambiguities and owner decisions required

1. Scope of affected population: confirm affected teachers individually (IR/timezone is proxy) and whether all their students count affected; any students/teachers outside Iran affected?
2. Global vs scoped suspension: academy-wide intake pause vs affected-teacher/course only; whether unaffected teachers/students continue normally.
3. Notification collateral: accept global event suppression for optional events while some senders bypass toggles; who approves copy and support contact; whether SMS routing Off is used (consider security/OTP impact).
4. Payment/renewal deadlines: deferral length/grace (7/14/30 days? until reopening + X?); treatment of lapsed/expired offers/reservations/obligations and already-initiated payments; no auto charge; promo/eligibility preservation; confirm handling for canonical current Terms ending within the unmeasured 17-day `RenewalReminderWorker` window.
5. Sessions/replacement allowance: how affected classes are made up without using the 2-per-term replacement allowance; extend term/end dates vs add academy-obligation makeups; how session count/progress/renumbering handled; priority of intros/first classes; teacher remuneration for makeups vs previously earned only.
6. Teacher pay policy: confirm previously earned stays payable; confirm no penalty/deduction; confirm whether any make-up or suspension period affects future rates/statements; no silent changes to rates.
7. Attendance classification: use administrative suspension evidence (not absence/non-delivery/no-show); how existing absence claims/default completions caused by blackout are corrected; owner approval for any emergency outcome/vocabulary if code needed.
8. Intro booking validity: how long valid/hold; priority rescheduling; communications; if student cannot continue, refund/credit policy remains owner decision (not decided by AI).
9. Emergency corrective change: approve/decline feature-freeze exception and scope; approve deployment-runner path; accept residual risk if code cannot deploy promptly; decide whether manual per-booking mitigation is acceptable for earliest intros/lessons.
10. Reopening authority: who declares per-teacher connectivity restored and reopening complete; evidence required; no auto-reopen after brief improvement.

## 12. Risks of no action / residual risks

- False `delivered` intro completions within 10 minutes after scheduled end: **14 confirmed intros are all within the next 7 days**, generating continuation payment invitations and corrupting conversion/attendance evidence; requires manual correction and risks charging/confusing affected students.
- Presumed completion of undelivered canonical lessons (**8 within 7 days / 16 within 14 days / 30 within 30 days**) marking sessions completed, creating Finance presumed-completion snapshots/payability reviews and consuming progress/paid-session appearance; manual corrections likely.
- Auto intro payment expiry releasing held intro slots; affected students lose intro slot/deadline; recovery per case may not restore capacity.
- Renewal reminder exposure: `renewal_cycles` = 0 does not prove no exposure because `RenewalReminderWorker` also selects current Terms ending in the unmeasured next-17-day window; wrong toggle choice can leave email sending (`RenewalReminderWorker` email-channel OFF alone fails; `RenewalAutomationNotificationService` master OFF alone fails), creating fear/penalty perception; offer/reservation deadlines lapse.
- Publishing announcement copy that promises protections the platform does not yet enforce (or telling students not to pay before owner approval) could cause loss of slots/deadlines; publish only owner-approved §9 immediate factual notice until policies and controls exist.
- Public intake remains open without global pause; requests may be offered/coordinated to unavailable teachers or auto-retired to waiting list; waiting list preserves records but student experience degrades; admin operational notice load.
- Panic absence claims could consume replacement allowance/misattribute interruption; attendance escalation emails bypass toggle.
- Any manual bulk cancellation/bulk DB edit risks irreversible loss of bookings/entitlements/finance evidence and violates governance; maintenance mode would cut off accounts/support/payments.
- Emergency code cannot deploy until deployment-runner decision resolves; delaying owner decision extends manual burden and false-completion exposure every 5 minutes.

## 13. Governance, constraints and verification

- AGENTS.md v3.2 rules followed: no direct production writes, no secret access, no branch protection bypass, no contract weakening; protected read-only diagnostic dispatched from main; temporary independent reviews recorded explicitly as **DeepSeek independent-session review (temporary substitution)** on `deepseek/deepseek-flash#max`, never GPT-6.2 Sol approval.
- Emergency diagnostic PR #1493 added SELECT-only `business_continuity_impact` counts and contract/unit coverage; exact head/review/CI/merge evidence is recorded in §14.
- No Schema 67 / PR #1489 assumption; no application/schema merge during freeze except this separately scoped read-only diagnostic/governance work; PR #1492 merged normally `1b898ec5` and remains workflow/docs-only (temporary review recorded in §14).
- Production remains `main-a18f8ec88f57` / SHA `a18f8ec88f57743fea81912c675cc2b30da62bc0` / schema 66 / maintenance inactive; all ORP holds remain active (freeze, O-1, recording containment, notification cutover OFF, report-only backup pruning, O-6, consolidated GPT-6.2 review no usable verdict/not approval).

## 14. Diagnostic/review evidence

- **PR #1493** https://github.com/Mr-M13/delnavazan/pull/1493 (read-only BCP diagnostic extension) merged normally at `c4af74f2bb2d3da1ef429fa0dd70e7ff5a7fbccc` (2027-01-02T01:22:45Z); exact reviewed head `94bdddb65b94c6f4c2babe7f33526c89d1373899`; **DeepSeek independent-session review (temporary substitution)** on `deepseek/deepseek-flash#max` round 2 APPROVED exact head (child `ses_d2c1246deffeHBn7Nb1a27M0EL`; not GPT-6.2 Sol approval); round-1 findings resolved; exact-head CI `53227855653` SUCCESS (all jobs including required checks), RCA trusted guard `53227851696` SUCCESS, CodeQL SUCCESS, review threads 0.
- **Protected read-only diagnostic dispatch:** workflow `diagnose-production-release.yml`, run `53228982005` https://github.com/Mr-M13/delnavazan/actions/runs/53228982005 SUCCESS on exact current main `c4af74f2bb2d3da1ef429fa0dd70e7ff5a7fbccc`; validate job 01:22:58–01:23:09Z SUCCESS; read-only production diagnostic job 01:23:30–01:24:18Z SUCCESS; artifact `production-release-diagnostic-c4af74f2bb2d3da1ef429fa0dd70e7ff5a7fbccc/production-release-diagnostic.txt`; BCP section generated `2027-01-02 01:23:53 UTC`, `read_only: true`; schema 66, build `main-a18f8ec88f57`, maintenance inactive.
- **PR #1492** https://github.com/Mr-M13/delnavazan/pull/1492 merged `1b898ec5a0951a66f3ec4453fad1191f70e495f8` at 2027-01-02T01:10:03Z (exact head `6885651404511c6d01d89878666e6d7c56dddadf`, **DeepSeek independent-session review (temporary substitution)** on `deepseek/deepseek-flash#max` round 2 APPROVED exact head, not GPT-6.2 Sol approval; CI `53226388341` SUCCESS); workflow/docs-only; `deploy-production.yml` remains on `ubuntu-24.04` pending owner deployment-runner decision, so Schema 67 release remains held.
- **Local checks (native PHP 8.3.35, macOS host):** `tools/ci/check.sh lint` OK (2026 tracked PHP files, whitespace clean); `bash deployment/qa/production-release-diagnostic-contract.sh` PASS (includes unit all modes incl. `bcp_failed_reads` and read-only forbidden-command scan); `php deployment/qa/production-release-diagnostic-unit.php` PASS; `git diff --check` clean; no local production build exists.
