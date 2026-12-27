# DZN-ORP-001 — ATF-053 Post-Deploy Verification and Closure Evidence (2026-12-27)

**Status:** **ATF-053 OPERATIONALLY VERIFIED — CLOSED (2026-12-27).** The protected SMS template delivery test succeeded after the Administrator-approved Iranian test recipient was saved through the authorised Notifications administration form and SMS.ir templates `225445`/`249290` were corrected. Both notifications returned `provider_accepted: true`, `provider_code: 0`, empty failure/reason fields, with only the `NAME` parameter and no `DATE` parameter. The Administrator confirmed actual receipt of both test SMS messages on the approved Iranian handset. The post-success read-only recovery report returned 0 candidates and recovery was not dispatched. ATF register count moves to **1 / 58 operationally verified or closed**; all **57 ORP findings remain OPEN/unwaived** pending the separate formal finding-closure/cross-model review process. Freeze, recording containment and notification cutover-off remain unchanged.

**Authority:** OpenCode sole execution agent session `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`, branch `docs/orp-atf-053-final-verification-20261227` from current `origin/main` `cc9af6d42175bd59e5b5957c985f1a49319a9470`. Production remains `main-6ba8f804` (`6ba8f8042b5974a89022f192d638a4b9f32c4004`); no application source code, schema or deployment change was made. The only production state mutation was the authorised test-destination configuration save through the authenticated Notifications admin form (`admin_post_dzn_notification_test_save`, capability + nonce); no direct database edit, production shell, secret read, restore or expenditure was performed.

## 1. Final verification results against the requested checks

| # | Requested verification | Result | Evidence |
|---|---|---|---|
| 1 | Rerun protected SMS template delivery tests for both notifications | **PASSED** | Protected `test` run `52118646285` **SUCCESS** at 2026-12-27T13:54:14Z; artifact ID `17979133948`; artifact `sms114-test.json`. The approved Iranian test recipient was saved via Notifications → Test external channels before the run; destination evidence is masked as `1910`. |
| 2 | Verify provider acceptance and actual delivery | **PASSED — provider accepted both and Administrator confirmed actual handset receipt** | `booking.new.teacher` template ID `225445` and `attendance.absence_reported.teacher` template ID `249290`: route `template_endpoint`, `provider_accepted: true`, `provider_code: 0`, `permanent_failure: ""`, `reason: ""`, `delivery_confirmed: false` in workflow JSON (the workflow reports provider acceptance only). The Administrator then explicitly confirmed both test SMS messages were received on the approved Iranian handset. |
| 3 | Confirm errors 104 and 114 no longer occur | **PASSED — no 104, no 114** | Final test returned `provider_code: 0`, empty `permanent_failure` and empty `reason` for both templates. Earlier pre-fix attempts (`52111898517` code 104; earlier pre-connect SSH failures) are retained below as history. |
| 4 | Verify no DATE parameter is included | **PASSED** | `SmsIrTemplateRegistry` definitions for `teacher_new_booking` and `teacher_absence_notice` declare only the `name` variable; `parametersForEvent()` emits only `[{"name":"NAME","value":"…"}]`; the final test sends only the synthetic display-name values (`باران تست`) for `teacher`/`student` with no `date`. Local `SmsParameterValidator` and registry/catalogue contracts pass. |
| 5 | Run current production read-only diagnostic | **PASSED** | Protected `diagnose-production-release.yml` run `52111516570` **SUCCESS** on current main `c99f95dc`/payload build `main-6ba8f8042b59`; artifact `production-release-diagnostic-c99f95dcfc1df7eb0c026d77526c7774752dfd8c`, ID `17977196794` (5,668 bytes). No application change since that diagnostic; production build/schema/maintenance unchanged. |
| 6 | Reassess failed notification recovery candidates without resending obsolete notifications | **PASSED — 0 candidates; no recovery dispatch** | Post-success read-only report run `52118743085` **SUCCESS** at 2026-12-27T13:55:05Z; artifact ID `17979723313`; `ok=true`, `mutation_performed=false`, `sms_provider_error_114_candidates=[]`, `counts={candidates:0, relevant:0}`, fingerprint `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945`. Recovery mode was not dispatched; no obsolete/historical notification was resent. |
| 7 | Final verification handoff to ORP coordinator for ATF-053 closure assessment | **COMPLETE — ATF-053 VERIFIED/CLOSED; findings remain OPEN pending formal review** | This record; evidence handed to ORP coordinator. ATF-053 operational acceptance criteria are met. |

## 2. Authorised test-recipient configuration change

- The production test destination previously resolved to the Australian default fallback shown in the Notifications admin form. The Administrator approved an Iranian test number (masked suffix `1910`) for the protected SMS tests; the full destination is not repeated in this ORP record to preserve data minimisation.
- The change was made **only** through the authenticated Notifications → **Test external channels** admin form (`admin_post_dzn_notification_test_save`, capability and nonce protected), using the approved international/destination form. The form saved the destination option and displayed the normalised E.164 value; the final test artifact confirms the masked destination suffix `1910`. No phone number was added to application source code, hardcoded defaults, workflow inputs or configuration files.
- No application code, workflow, schema or production deployment change was required. The test run alone performed provider sends; the workflow reported `mutation_performed: false` for the payload state (the test SMS sends are provider side effects, not notification-row mutations).

## 3. Final successful template test evidence

- **Run:** `https://github.com/Mr-M13/delnavazan/actions/runs/52118646285` (dispatch head `cc9af6d4`, source checkout from current main, deployed build `6ba8f8042b5974a89022f192d638a4b9f32c4004`, mode `test`, `RECOVER_SMS_ERROR_114`).
- **Result (checked at 2026-12-27T13:54:14+00:00):**
  - `ok: true`, `mode: "test"`, `mutation_performed: false`, `provider_acceptance_only: true`, `destination_masked: "1910"`.
  - `booking.new.teacher`: `route=template_endpoint`, `template_id=225445`, `template_id_configured=true`, `provider_accepted=true`, `delivery_confirmed=false`, `permanent_failure=""`, `reason=""`, `provider_code=0`.
  - `attendance.absence_reported.teacher`: `route=template_endpoint`, `template_id=249290`, `template_id_configured=true`, `provider_accepted=true`, `delivery_confirmed=false`, `permanent_failure=""`, `reason=""`, `provider_code=0`.
- **Actual handset receipt:** after provider acceptance, the Administrator explicitly confirmed **both test SMS messages were received** on the approved Iranian handset. Provider acceptance alone was not treated as delivery; the handset confirmation is the separate operational delivery evidence.
- **No 104/114:** both results carry `provider_code: 0` and empty failure/reason. Local `SmsParameterValidator` passed; the adapter did not classify either result as parameter validation or 114.

## 4. Post-deploy diagnostic and recovery report

- **Read-only diagnostic `52111516570` (2026-12-27T12:54Z):** payload build `main-6ba8f8042b59`, schema `66` valid, WordPress 7.2, PHP CLI 8.1.34, maintenance inactive; 103 migration markers/093/099/101/103 true, lock absent, projection mismatch 0, role backfill missing 0; notification cutover off/absent (12 processed events, no rules/pending/overdue/retry deliveries); provider readiness partial isolated bootstrap (presence booleans only); recording containment active (`provider_control_verified=false`, upcoming 65 all disabled, active classrooms 25 configured / 69 disabled / 16 other / 0 failed, recent blocked 12 `meet_calendar_conference_mismatch`, space access converged 11, spaces created 12); organizer OAuth connected/verified/active+valid; attendance provider actor true / settlement actor false / pending 0, cases `adjudicated: 2`, `ready_for_review: 1`, `settled: 5`, conflicts 0; canonical Lessons `authorised: 55`, `completed: 23`; payability pending 0 / presumed 0; **7 open `finance_exceptions` (`snapshot_missing_for_lesson`)**; activation jobs 5 completed / 3 failed historical; reschedule calendar job 1 failed (recoverable, id 28/lesson 114/proposal 32); reschedule notifications cancelled 65 / failed 13 / sent 39; replacement proposals accepted 17 / cancelled 1 / pending 1; teacher role 11 active/11 present/0 missing; rollback compatibility 0/true; cron ok/49 valid/0 malformed.
- **Read-only recovery report `52118743085` (2026-12-27T13:55:05Z):** `ok=true`, `mutation_performed=false`, 0 candidates, 0 relevant, fingerprint `4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945`; no recovery dispatch; no obsolete booking-request or historical absence notification resent. The earlier report `52112144011` returned the same zero-candidate fingerprint.

## 5. Attempt history (retained for audit; superseded by final success)

- **Pre-connect failures:** runs `52111197241`, `52111325165`, `52111444689`, `52111595899` and report `52111717552` failed before remote execution (SSH timeout / key-exchange connection reset) with no mutation or test send. Final post-configuration run `52118524773` also hit a pre-connect SSH timeout and was retried; run `52118646285` connected and passed.
- **First connected template test `52111898517` (2026-12-27T12:57:33Z):** reached SMS.ir but returned `provider_code: 104`, `provider_accepted: false`, `delivery_confirmed: false` for both configured templates despite the NAME-only/no-DATE payload. This was reported as a provider-side blocker; no app defect was found. After the Administrator corrected/confirmed SMS.ir templates and the approved Iranian test recipient was saved, the final test `52118646285` passed. This final outcome supersedes the earlier interim status recorded during this verification effort.
- **Application payload source:** `SmsIrAdapter::deliverTemplate` sends `mobile`, `templateId` and `parameters` from `SmsIrTemplateRegistry::parametersForEvent`; both affected registry definitions declare only `name`, and no date variable exists. `SmsParameterValidator` enforces the 25-character Unicode limit and reserves error 114 classification; no 114 occurred in final testing.

## 6. ATF-053 acceptance disposition

**ATF-053 is operationally verified and closed** for the tested fix. Acceptance evidence:

- both exact Persian registry bodies match approved NAME-only configuration and contain no DATE variable;
- provider payload contains only NAME; missing DATE succeeds; long Persian/English names shorten safely; 25-character Unicode boundary validated;
- error 114 is permanent/non-retrying; final test returned no 104 or 114;
- failed SMS rows report with obsolete/historical skips and duplicate-safe audited recovery; final report has zero candidates and recovery was not dispatched;
- approved Iranian test number received both template messages, with provider acceptance (`provider_accepted: true`) distinguished from actual receipt (Administrator-confirmed handset receipt).

**Boundary:** ATF-053 closure does **not** close associated ORP findings `ORP-NOT-001–004`/`ORP-REM-015` or any other finding. All **57 ORP findings remain OPEN/unwaived** pending formal finding-closure/cross-model review. ATF count is **1 / 58** operationally verified or closed; all other 57 ATF items remain in their recorded states; ATF-054–058 remain registered under ATF-WP11 in record [`43`](43-ATF-054-058-NOTIFICATION-ADMIN-GAPS-20261227.md). Freeze ACTIVE; recording containment active; notification cutover off.

## 7. Operator priority handoff (from current diagnostic)

- **O-1 — attendance settlement actor:** still `provider_evidence_configured=true`, `settlement_configured=false`, `pending_settlements_count=0`; cases settled 5. Operator must run approved `wp dzn-meet provision_attendance_actor --settlement-only --user=<administrator_id>` only after read-only status confirms provider actor ready, then report status and request a fresh read-only diagnostic. No session direct production shell/DB edit was performed.
- **Actual Lesson completion verification:** aggregate `authorised: 55`, `completed: 23` is not per-Lesson end-to-end proof; operator/authorised verification remains pending. See record `42`.
- **O-2 — Finance exceptions:** 7 open legacy lesson-less `snapshot_missing_for_lesson` exceptions remain; Finance operator must review current rows and use idempotent Retry snapshot capture where eligible, with sanitized evidence; no direct DB edit.
- **DZN-STU-000035 / ATF-031:** payment eligibility/projection evidence remains pending Finance/operator read-only verification; aggregate diagnostic does not expose per-student facts.
- **Classroom access reliability:** organizer OAuth healthy, but provider/tenant verification and mandatory operational tests remain O-8 pending; recording containment remains active (`provider_control_verified=false`, upcoming 65 disabled, 12 recent blocked `meet_calendar_conference_mismatch`). No recording/cutover change was made.

## 8. Evidence index

- Final template test: run `52118646285`, artifact `17979133948` (`sms114-test.json`).
- Post-success report: run `52118743085`, artifact `17979723313` (`sms114-report.json`).
- Post-deploy diagnostic: run `52111516570`, artifact `17977196794` (`production-release-diagnostic.txt`).
- Earlier failed test: run `52111898517`, artifact `17976504351`; earlier report: `52112144011`, artifact `17977546393`.
- Source: `platform/src/Integrations/SmsIrAdapter.php`, `platform/src/Integrations/Notifications/SmsIrTemplateRegistry.php`, `platform/src/Integrations/Notifications/SmsParameterValidator.php`, `platform/src/Integrations/Notifications/PhoneNumberNormalizer.php`, `platform/src/Integrations/Notifications/NotificationTestDeliveryService.php`, `platform/src/Admin/Controller/NotificationManagementController.php` (`saveTestDestinations`), `deployment/qa/sms-provider-error-114-recovery.php`.
- Registers: ATF [`41`](41-ADMINISTRATOR-TESTING-AND-FEEDBACK-REGISTER-20261227.md), operator brief [`39`](39-OPERATOR-ACTIONS-ASSURANCE-AND-PHASE2-BRIEF-20261227.md), coordination [`43`](43-ATF-054-058-NOTIFICATION-ADMIN-GAPS-20261227.md), programme [`PROGRAMME-STATUS.md`](PROGRAMME-STATUS.md).
