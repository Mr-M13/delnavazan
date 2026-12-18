# DZN-ORP-001 — Admin-Post Action Evidence: Portal Actions Slice (Phase 1 working annex)

**Status:** Phase 1 IN PROGRESS — source-verified working evidence for six portal admin-post controllers and seven registered action hooks from source baseline `d111cfb3` (2026-12-19), added on branch `audit/orp-phase1-adminpost-portals-20261219`. This is not a complete admin-post inventory, gate submission or live WordPress/admin-request result.

**Purpose.** Record registration/hook names, effective auth/capability/nonce/method behavior, inputs and sanitisation, delegated ownership and side effects, output/redirect/error handling, tests executed vs referenced and open runtime verification for `PortalNotificationController`, `PortalCalendarExportController`, `PostIntroSurveyController`, `PostIntroTeacherOutcomeController`, `StudentReceiptController` and `TeacherInductionController`. The broader admin-post register remains `02a-ENTRY-POINT-REGISTER.md` §2; earlier slices are `02k`–`02r`.

## 1. Registration and hook map

| Controller | Source | Hook(s) | Handler(s) |
|---|---|---|---|
| `Portals/PortalNotificationController` | `platform/src/Portals/PortalNotificationController.php` (41 lines) | `admin_post_dzn_portal_notification_read`, `admin_post_dzn_portal_notification_read_all` | `read`, `readAll` |
| `Portals/PortalCalendarExportController` | `platform/src/Portals/PortalCalendarExportController.php` (54 lines) | `admin_post_dzn_portal_calendar_export`, `admin_post_nopriv_dzn_portal_calendar_export` | `download` |
| `Portals/PostIntroSurveyController` | `platform/src/Portals/PostIntroSurveyController.php` (51 lines) | `admin_post_dzn_post_intro_survey` | `handle` |
| `Portals/PostIntroTeacherOutcomeController` | `platform/src/Portals/PostIntroTeacherOutcomeController.php` (36 lines) | `admin_post_dzn_post_intro_outcome` | `handle` |
| `Portals/StudentReceiptController` | `platform/src/Portals/StudentReceiptController.php` (56 lines) | `admin_post_dzn_student_receipt` | `render` |
| `Portals/TeacherInductionController` | `platform/src/Portals/TeacherInductionController.php` (54 lines) | `admin_post_dzn_teacher_induction_complete` | `complete` |

All seven hooks are source-confirmed via `admin_post_` / `admin_post_nopriv_` registration in each controller; exact bootstrap registration line numbers were not re-verified in this slice and remain part of production route parity. No controller has an explicit HTTP method guard; nonce checks and authentication/authority branches are enforced as described below.

## 2. Controller boundaries

### `PortalNotificationController`

- `read`: `authorize('dzn_portal_notification_read')` requires a logged-in user (else `wp_die` Persian 403 message) and `check_admin_referer(action)`; reads scalar POST `notification` as int (default 0), calls `PortalNotificationInbox::markRead(get_current_user_id(), id)` and redirects via `back()`. `readAll` authorizes `dzn_portal_notification_read_all`, calls `markAllRead(user id)` and redirects. `back()` uses `wp_get_referer()`, falls back to `home_url('/student-portal/')`, validates with `wp_validate_redirect()` and `wp_safe_redirect()`, then exits.
- Presentation read-state only: no booking/lesson/payment/business approval changes, and no explicit ownership check in the controller beyond the current-user id; the inbox service owns owner-bound row behavior. Nonce is enforced, but no explicit POST method guard exists. Real inbox read-state persistence/ownership enforcement was not executed locally.

### `PortalCalendarExportController`

- Both authenticated and `nopriv` export hooks route to `download()`. Unauthenticated requests call `auth_redirect()` and exit. Reads sanitized GET `role` (`sanitize_key`), `source` (`sanitize_key`) and `event` (trimmed `sanitize_text_field`); derives the nonce action from `PortalCalendarExportService::nonceAction(role, source, event)` and verifies `_wpnonce` (throws `InvalidArgumentException('calendar_export_invalid_nonce')` on failure).
- Per-user rate limit uses transient key `dzn_calendar_export_rate_<user>`: count ≥30 throws `calendar_export_rate_limited` (redirect with `calendar_status=export_unavailable`), otherwise writes count+1 for one minute. This is a non-atomic get/set transient pattern.
- Reads portal data via `PortalAuthenticatedReadService`: `role === 'teacher'` uses `teacher()`, all other values use `student()`; `PortalCalendarExportService::export(read, role, source, event)` owns role/source/event validation and owner scoping. Response is read-only: `nocache_headers()`, `Content-Type: text/calendar; charset=utf-8`, attachment filename from service, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, echoes content and exits. Throwable redirects to teacher or student portal with `calendar_status=export_unavailable`.
- No explicit method check; GET nonce and service ownership checks apply. Real ICS output, nonce/rate-limit concurrency and live auth redirect were not executed locally.

### `PostIntroSurveyController`

- `handle()` checks `ACTION` nonce; reads POST `preparation_uid` (sanitized text), `feedback_reason` (`sanitize_key`), `continuation_choice` (`sanitize_key`), `feedback_comment` (`sanitize_textarea_field`). Requires a 26-character uppercase ULID regex for `preparation_uid` (else `post_intro_survey_unavailable`), then calls `PostIntroFeedbackService::submit(uid, reason, comment, choice)`.
- Redirects to `home_url('/student-portal/') . '#dzn-post-intro-survey'` with `post_intro_status=survey_recorded` (HTTP 303) or mapped error status: exact messages `post_intro_survey_unavailable`, `post_intro_survey_reason_required`, `post_intro_survey_choice_required`, `Unauthorized` → unavailable, `continuation_closed`/`teacher_match_suppressed` → unavailable, default `post_intro_unavailable`.
- Controller does not implement its own ownership or continuation decision; feedback storage and any explicit choice forwarding to canonical continuation authority belong to `PostIntroFeedbackService`. No explicit method check; nonce enforced; live student ownership/continuation/DB behavior unverified.

### `PostIntroTeacherOutcomeController`

- `handle()` checks `ACTION` nonce; resolves teacher principal through `PortalPrincipalResolver::resolve('teacher')` and requires `PrincipalInvitationRepository::hasActiveTeacherAuthority(current user id, principal id)` (else `InvalidArgumentException('teacher_onboarding_required')`). Reads sanitized text POST `confirmation_uid`, key POST `outcome`, textarea POST `note`; requires 26-character uppercase ULID (`intro_booking_not_found` otherwise); calls `PostIntroPreparationService::recordTeacherOutcome(uid, principal id, outcome, note)`.
- Redirects to `home_url('/teacher-portal/')` with `post_intro_outcome=recorded`, `window_expired` for `InvalidArgumentException('manual_attendance_window_expired')`, otherwise `unavailable` (303), exit. No explicit method check; nonce, active principal/authority gate and service ownership/outcome validation apply. Live authority/outcome state effects unverified.

### `StudentReceiptController`

- `render()` requires logged-in user (else `wp_die` 403), verifies GET `_wpnonce` against action `dzn_student_receipt` (403 on empty/invalid), validates GET `settlement_uid` as 26-character uppercase ULID (404 `Receipt unavailable` otherwise). Resolves student principal via `PortalPrincipalResolver::resolve('student')`, queries settlement via `CommercialPaymentRepository::settlementByUid(uid)` and reads a fixed projection from settlement/obligation/offer/evidence/student/course tables with `provider_mode IN ('live','manual','platform')`, accepted refund evidence sum, and `beneficiary_student_id === principal id`; missing or mismatched owner returns 404.
- Builds receipt array (receipt uid, paid/settled time, student/course/offer/instalment/method/currency/amount/refunded/remaining) and returns `StudentReceiptRenderer::render()` as `text/html; charset=UTF-8` with `nocache_headers()`, echo and exit; throwable returns 404 `Receipt unavailable`. No explicit method check; GET nonce and owner-bound query; read-only HTML response; direct SQL read and absence of additional HTML security headers observed. Live SQL/renderer/ownership behavior unverified.

### `TeacherInductionController`

- `complete()` requires logged-in user (403 `Access denied`) and `ACTION` nonce; `moduleId()` validates POST `module_id` against `TeacherInductionCurriculum::module()` (missing section redirects to guide URL with Persian missing-section notice, `dzn_error=1`). Calls `TeacherInductionService::completeForUser(stepId)`, maps `already_completed` to already-reviewed notice and success to recorded; throwable maps to Persian failure notice (`dzn_error=1`).
- Redirect helper adds `teacher-view=induction` to `home_url('/teacher-portal/')`, sets `dzn_notice`/`dzn_error`, calls `nocache_headers()`, uses `wp_safe_redirect()` and exits; if redirect cannot run, `wp_die` escaped notice with HTTP 400 on error else 200. No explicit method check; nonce and current-user service call; live persistence/notice redirect/IDs unverified.

## 3. Tests executed, warnings and open verification

Executed locally on native PHP 8.3.35 (all exit 0): `portal-calendar-export-contract.php` (`Portal calendar export contract passed`; emitted a PHP `file_get_contents` warning for missing `theme/template-parts/portal/upcoming-lesson.php` at line 4 before passing), `portal-calendar-export-controller-unit.php` (`Portal calendar export controller unit passed`), `post-intro-enrolment-automation-contract.php`, `student-payment-history-contract.php` (`student-payment-history-contract: OK`), `teacher-induction-contract.php` (`Teacher induction contract passed (0 failures).`). `tools/ci/check.sh lint` OK (`php -l 1951 tracked files; whitespace clean`); `git diff --check` clean. No live WordPress request, portal principal resolution, inbox read-state, calendar export/rate-limit, survey/teacher-outcome persistence, receipt SQL/rendering or induction redirect was executed locally.

Open verification: real WordPress admin-post/admin-post_nopriv dispatch and nonce handling for all seven hooks; portal principal/service ownership checks and persistence; GET vs POST method assumptions; calendar export transient rate-limit concurrency and ICS headers; receipt SQL projection/refund math/HTML headers; survey/outcome/induction service effects, permissions and redirects; production hook/menu registration parity. The PHP warning from the calendar export contract is recorded as a test-environment warning, not a failing test or confirmed production defect. No new runtime defect is claimed.

## 4. Ownership and coverage limits

Controller ownership: `PortalNotificationController` → `PortalNotificationInbox`; `PortalCalendarExportController` → `PortalCalendarExportService`, `PortalAuthenticatedReadService`, per-user transient rate limiter; `PostIntroSurveyController` → `PostIntroFeedbackService` and canonical continuation authority; `PostIntroTeacherOutcomeController` → `PortalPrincipalResolver`, `PrincipalInvitationRepository`, `PostIntroPreparationService`; `StudentReceiptController` → `PortalPrincipalResolver`, `CommercialPaymentRepository`, direct `$wpdb` read, `StudentReceiptRenderer`; `TeacherInductionController` → `TeacherInductionCurriculum`, `TeacherInductionService`. This entry covers six portal controllers/seven hooks of the 192 resolved source-declared admin-post/admin-post_nopriv action names in `02a-ENTRY-POINT-REGISTER.md` §2 (the count includes dormant declarations; not all are active routes); remaining handlers and full call-graph/dependency ownership remain Phase 1/3 work.
