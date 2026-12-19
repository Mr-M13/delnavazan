# DZN-ORP-001 — Audit Findings Register

**Phase:** 3–5 — Audit, testing and findings (register operational; initial Phase 0 diagnostic findings recorded)
**Baseline:** `origin/main` `a5f36308`; live diagnostic evidence from main `b5bd4484`, 2026-12-17

This register is the single authoritative record of findings for DZN-ORP-001. The prior
`docs/engineering/RELIABILITY-PROGRAMME-REGISTER-20261214.md` remains authoritative for its own
historical submission; items from it are listed below as **inherited seeds** to be independently
revalidated and, if still open, adopted under a new `ORP-*` ID with fresh evidence. They are not
silently closed or duplicated.

## 1. Classification and severity

Classification:
- **CONFIRMED_DEFECT** — demonstrated behaviour violating a rule/invariant or causing an evidenced
  failure, reproduced with evidence.
- **POTENTIAL_RISK** — plausible failure with supporting code/config evidence but not fully
  reproduced.
- **MAINTAINABILITY_CONCERN** — not currently a defect but increases defect/operational risk.
- **UNVERIFIED_AREA** — could not be tested/observed with available access/environment.
- **OBSERVATION** — informational, no action currently required.
- **NOT_A_DEFECT** — investigated and ruled out (record evidence for closure).

Severity:
- **P0 critical** — data loss/corruption, financial corruption, serious security compromise, or
  platform-wide outage risk. Immediate containment/remediation; blocks certification.
- **P1 high** — major workflow failure or significant financial/security exposure. Resolve before
  certification; blocks certification if unresolved.
- **P2 moderate** — limited impact, recoverable, or significant maintainability risk. Resolve or
  formally accept residual risk with Administrator approval.
- **P3 low** — minor usability/cosmetic/non-critical debt. Fix when justified or defer with record.

Status workflow: `OPEN` → `TRIAGED` → `CONFIRMED` / `POTENTIAL` / `MAINTAINABILITY` /
`UNVERIFIED` → `REMEDIATION_PLANNED` → `IN_REMEDIATION` → `FIXED_PENDING_VERIFICATION` →
`REVIEWER_VERIFIED` → `CLOSED`; alternatives: `RISK_ACCEPTED`, `DEFERRED`, `DUPLICATE`,
`NOT_A_DEFECT`.

**Merge is not verification:** a merged PR moves remediation merge status (`MERGED`/`DEPLOYED`) but
does not close the finding or advance it to `REVIEWER_VERIFIED`/`CLOSED`. A merged fix awaiting
independent verification remains `FIXED_PENDING_VERIFICATION`; §1.6 PR merge completion paths never
close a finding or pass a Phase 6 gate.

## 2. Required finding fields

Each finding must record:

| Field | Content |
|---|---|
| ID | `ORP-<DOMAIN>-NNN` (domains: BKG, ENR, FIN, NOT, CLS, REC, SEC, OPS, INFRA, DEP, DATA, GOV, UX) |
| Title | Concise defect/risk statement |
| Subsystem | Component/workflow/rule/invariant IDs |
| Classification | Confirmed defect / potential risk / maintainability concern / unverified area |
| Severity | P0 / P1 / P2 / P3 |
| Status | Workflow status |
| Description | What is wrong or at risk |
| Evidence | Reproducible commands, file/line references, test output, API/read-only DB evidence, sanitised logs |
| Root cause | Established cause (or "not established" with hypotheses) |
| Business impact | Effect on students, teachers, finance, privacy, operations |
| Existing protection | Guards, tests, monitoring, manual controls already present |
| Proposed correction | Systemic fix, alternatives, scope, rollback |
| Regression test required | Test name/location/invariant assertion |
| Reviewer decision | Verified / challenged / reproduced / severity change with rationale |
| Resolution evidence | PR/hash, test run, CI run URL, verification date and reviewer verification |

Findings must never contain secrets, credential values or unnecessary personal data.

## 3. Current ORP findings

Findings recorded from Phase 0 read-only diagnostic evidence (2026-12-17). They remain open for
Phase 3/4/8 investigation and approved Phase 6 remediation; no automatic production correction is
authorised.

| ID | Title | Subsystem | Classification | Severity | Status | Owner | Linked rules/invariants |
|---|---|---|---|---|---|---|---|
| ORP-OPS-001 | Static-serving diagnostic aborts on `.htaccess` awk regex error | Operations tooling / deployment diagnostics | CONFIRMED_DEFECT | P3 | OPEN | Execution Lead | ORP acceptance infra/deployment evidence; diagnostic contract test |
| ORP-INFRA-001 | Production-host WP-CLI runs PHP 8.1.34 while repository/CI pin PHP 8.3.35; PHP 8.1 is past upstream security support; web PHP/FPM version unverified | Infrastructure / runtime compatibility | POTENTIAL_RISK | P2 | OPEN | Execution Lead | Security/maintainability; Phase 3/9 compatibility and upgrade path |
| ORP-ENR-001 | Failed post-intro activation jobs with `meet_calendar_conference_mismatch` include a bounded sample with `checkpoint=paid`; related exception/failed-notification aggregates need financial/entitlement reconciliation | Enrolment / finance recovery | POTENTIAL_RISK | P1 | OPEN | Execution Lead | INV-002/INV-004/INV-005/INV-012/INV-030; FS-03/FS-09; Phase 3/8 |
| ORP-ENR-002 | Competing term-progress read projections/formulas found in source, including Student portal theme and active administration views; runtime same-Term reproduction pending | Enrolment / data consistency (source discrepancy revalidates concern in prior STATE-01/PAY-04) | POTENTIAL_RISK | P2 | OPEN | Execution Lead | Proposed progress-read consistency check (not INV-024); synthetic same-Term reproduction then equivalence tests; Phase 2/3 |
| ORP-GOV-001 | Configuration Centre REST `GET /configuration/values` raises `ArgumentCountError` by calling `currentWithVersion()` without key; `POST /configuration/validate` passes `self::values()` instead of request values to `validateValues(array)` and always fails with internal PHP message | Configuration Centre REST automation / API | CONFIRMED_DEFECT | P2 | OPEN | Execution Lead | Configuration Centre REST handler tests for `/values` and `/validate`; safe error-message mapping; triage Phase 1/3/4/8; remediation only via approved Stage B |
| ORP-GOV-002 | Configuration Centre REST publish dry-run with owned `draft_id` calls `previewDraft(string)` where array required (TypeError → 400 exposing internal message); preview/restore freshness calls pass bare version maps and discard results, so dry-runs do not enforce stale-version checks | Configuration Centre REST automation / API | CONFIRMED_DEFECT | P2 | OPEN | Execution Lead | REST dry-run handler tests (draft-backed and values-backed) + freshness-check tests; triage Phase 1/3/4/8; remediation only via approved Stage B |
| ORP-GOV-003 | Configuration Centre REST pricing dry-run `previewBundle` ignores `onlyRegions` and evaluates all configured regions (with stored-price fallbacks), while live publish writes only submitted regions — dry-run and live scopes differ | Configuration Centre REST automation / pricing | POTENTIAL_RISK | P3 | OPEN | Execution Lead | Pricing dry-run/live scope equivalence fixture; runtime/business impact verification; triage Phase 1/3/4/8; remediation only via approved Stage B |
| ORP-NOT-001 | Notification rule-engine cutover UI displays ownership toggles for every registry event but standard POST `sanitize_key()` strips dotted keys and the service rejects them; if the flag is set through another path, guarded events can suppress legacy delivery with no engine publisher call site (and no active-rule requirement), and several catalogue/lifecycle events have no publisher call site | Notifications / rule-engine cutover | POTENTIAL_RISK | P1 | OPEN | Execution Lead | Phase 1/3/4/8 verification of effective admin write path, publisher/guard parity and cutover preconditions; remediation only via approved Stage B |
| ORP-NOT-002 | `dzn_booking_confirmed` rule-bridge listener treats emitted `delivery_id` as `student_id` (third facts arg absent), causing wrong recipient resolution and empty declared copy variables when rule engine owns `booking.confirmed.student`; outbox subject uses the emitted confirmation id (not itself proven invalid; same shape as the reschedule publisher); downstream website/email/SMS/WhatsApp outcomes are source-derived, not harness-tested | Notifications / rule-engine publisher bridge | CONFIRMED_DEFECT | P1 | OPEN | Execution Lead | Isolated outbox harness reproduction; add argument-contract/regression and downstream channel tests plus runtime verification; remediation only via approved Stage B |
| ORP-CLS-001 | Active Google Meet standard-lesson attendance ingestion runs under `ProviderEvidenceSystemActor`, which lacks the lesson-delivery/lesson-completion capabilities required by `CanonicalAttendanceSettlementService` after Phase P approval commits; source-observed capability mismatch, runtime reproduction pending | Attendance / automatic delivery settlement and system-actor capabilities | POTENTIAL_RISK | P1 | OPEN | Execution Lead | Standard-Meet automated settlement actor/least-privilege fixture and stale `settlement_pending` recovery; Phase 1/3/4/8; remediation only via approved Stage B |

### 3.1 Finding details (initial evidence)

**ORP-OPS-001 — Static-serving diagnostic tool defect (P3, confirmed)**
- **Evidence:** run `49982481802` log: `awk: cmd. line:1: error: Unmatched ( or \(` while processing
  `deployment/qa/production-static-serving-diagnostic.sh` `.htaccess` rule extraction; workflow
  exited 1 after partial path/theme metadata. Source: the awk ERE has an **unclosed group** in its
  directive-matching pattern (missing closing `)`), not an unescaped literal `(`.
- **Impact:** diagnostic cannot verify rewrite rules/vhost/public theme assets; P0-4 baseline static
  serving remains partially unverified. No production mutation.
- **Proposed correction:** close/repair the ERE group or replace awk with a simpler field parser;
  add regression assertion in the diagnostic contract test. Phase 6 remediation after Stage A
  approval (non-production tooling; could be justified as separate approved corrective if needed).
- **Regression test required:** diagnostic script/contract test exercising a representative
  `.htaccess` containing rewrite/IfModule directives without awk error.

**ORP-INFRA-001 — Production-host WP-CLI PHP version drift / unsupported PHP 8.1 (P2, potential risk)**
- **Evidence:** release diagnostic run `49982477241` executes via WP-CLI on the host and reports
  `php_version: 8.1.34` — that is the **WP-CLI process PHP runtime**, not a measured web-serving PHP/FPM
  version. `.tool-versions` pins PHP `8.3`; local/CI PHP is `8.3.35`. PHP 8.1 reached end of upstream
  security support on 2025-12-31 (external lifecycle fact — confirm provider/current policy in Phase 3).
- **Impact:** host tooling/CLI jobs use an unsupported PHP runtime and differ from tested PHP 8.3 CI;
  **web-serving PHP/FPM version is unverified**, so no conclusion is drawn yet about web exposure or
  upgrade path. Extensions/performance/compatibility not audited; not proven to cause a failure.
- **Proposed correction:** Phase 3/9 audit both CLI and web PHP/FPM versions, extensions/runtime needs,
  provider supported PHP options and upgrade path to supported PHP 8.2/8.3+; test via CI/isolated
  stack and deploy through canonical workflow with rollback plan. No direct host change.
- **Regression test required:** PHP version compatibility/runtime suite under target production
  PHP (both CLI and web/FPM) after approved upgrade; job/extensions checklist.

**ORP-GOV-001 — Configuration Centre REST `/values` and `/validate` handlers fail (P2, confirmed; isolated handler reproduction)**
- **Evidence (source review and isolated PHP 8.3.35 invocation on 2026-12-18 at `294e6021`; mapping in `02b-ENTRY-POINT-EVIDENCE.md` §2.8):** `platform/src/Integrations/Configuration/ConfigurationRestController.php:109–112` `values()` calls `$service->currentWithVersion()` with zero arguments while `ConfigurationService::currentWithVersion(string $key)` (`platform/src/Core/Configuration/ConfigurationService.php:38`) requires a key; `values()` has no try/catch. An isolated reflection harness with stubbed WordPress REST classes and `$wpdb` reproduced uncaught `ArgumentCountError: Too few arguments to function ...currentWithVersion(), 0 passed ... line 111 and exactly 1 expected`. `ConfigurationRestController.php:114–121` `validate()` calls `self::service()->validateValues(self::values(self::body($request)))`; in the same harness it returned `WP_Error('configuration_rejected', message, ['status'=>400])` containing that internal PHP error because `values()` fails first and also returns a `WP_REST_Response` object rather than the typed `array` accepted by `validateValues(array $values)` (`ConfigurationService.php:68`). Full WordPress REST dispatch was not executed; existing `configuration-centre-unit.php` and `configuration-centre-contract.php` pass because they call the service/check source strings rather than invoking these controller methods.
- **Harness / reproducible command:** `php docs/engineering/orp/evidence/configuration-rest-handler-harness.php` (sanitized, isolated PHP 8.3.35 process with stubbed WordPress REST classes/repository; invokes the real controller handlers without network or production access). Outputs: `VALUES EXCEPTION=ArgumentCountError MESSAGE=Too few arguments to function Delnavazan\Platform\Core\Configuration\ConfigurationService::currentWithVersion(), 0 passed in <repo>/platform/src/Integrations/Configuration/ConfigurationRestController.php on line 111 and exactly 1 expected`; `VALIDATE WP_Error code=configuration_rejected status=400 message=<same message>`; `PUBLISH_DRAFT_DRY_RUN WP_Error code=configuration_rejected status=400 message=Delnavazan\Platform\Core\Configuration\ConfigurationService::previewDraft(): Argument #1 ($draft) must be of type array, string given, called in <repo>/platform/src/Integrations/Configuration/ConfigurationRestController.php on line 88`.
- **Impact:** REST automation cannot read active configuration values via `GET /configuration/values`, and `POST /configuration/validate` never validates caller-proposed values (always 400 with an internal PHP error message), breaking config-first automation validation/preview over REST; admin UI/CLI paths are separate and not assessed in this finding.
- **Proposed correction:** build `/values` payload from an appropriate service API (for example active values with their versions) without calling `currentWithVersion` without a key; have `/validate` extract and validate request `values` through `payloadValues($body)` and map malformed input to safe bounded error codes rather than raw exception messages; do not change other handler semantics without separate review.
- **Regression test required:** REST handler invocation tests for `values()` and `validate()` (valid payload, invalid/unknown key, missing values, permission failure) asserting intended 200 response shapes and safe error responses; add canonical service/repository integration coverage if available and keep existing unit/contract suite green.

**ORP-GOV-002 — Configuration Centre REST draft-backed publish dry-run fails and dry-run freshness checks are ineffective (P2, confirmed; isolated handler reproduction)**
- **Evidence (source review and isolated PHP 8.3.35 harness on 2026-12-18 at `294e6021`; mapping in `02b-ENTRY-POINT-EVIDENCE.md` §2.8):** `ConfigurationRestController::publish()` with non-empty `draft_id` and `dry_run` calls `preview($draftId, ...)` (`:82–88`), which calls `$service->previewDraft($draftId)` with a string while `ConfigurationService::previewDraft(array $draft)` (`ConfigurationService.php:129`) requires an array; the resulting `TypeError` is caught by the publish handler and returned as HTTP 400 `WP_Error configuration_rejected` exposing the internal message (harness `PUBLISH_DRAFT_DRY_RUN` output above; full WP dispatch unverified). Separately, all three preview/restore freshness calls (`ConfigurationRestController.php:87,91,179`) pass bare version maps (`base_versions`, `expected`, `[key=>current_version]`) to `validateDraftFreshness(array $draft)`, whose implementation checks only the nested `base_versions` key (`ConfigurationService.php:232–237`) and returns true; the boolean return values are also discarded, so dry-run preview/restore do not implement the stale-version check described. Live `publish`/`publishDraft`/`restore` still perform transactional stale-version checks when expected keys are present. Existing unit/contract tests do not invoke the controller.
- **Impact:** Owned-draft save-then-preview over REST fails with 400/internal PHP error instead of returning a preview; values-mode preview and restore dry-run can present stale-version results without rejecting them, while live publication would reject/act transactionally. Browser/UI/CLI impact unverified.
- **Proposed correction:** load the owner-bound draft array before calling `previewDraft(array)`; call freshness validation with the expected nested input shape and reject stale dry-runs with a bounded reason; sanitize handler error responses so internal PHP messages are not exposed.
- **Regression test required:** REST handler tests for owned-draft dry-run success/failure, values dry-run stale `expected_versions`, restore dry-run freshness, and safe error mapping; harness invocation kept reproducible.

**ORP-GOV-003 — Configuration Centre pricing dry-run scope differs from live publish (P3, potential risk; source-proven)**
- **Evidence (source review 2026-12-18 at `294e6021`):** `ConfigurationRestController::pricing()` passes `$codes` (submitted region keys) as second argument to `RegionalPricingService::previewBundle(array $input, ?array $onlyRegions=null)` for dry-run (`ConfigurationRestController.php:206–218`), but `previewBundle` (`RegionalPricingService.php:187–236`) never references `$onlyRegions`; it loops all `RegionalPricingRule::REGIONS`, and for regions omitted from input it falls back to recorded current standard prices/current rows (e.g. checks effective time/changed state). Live `pricing` loops only submitted `$regions` keys and calls `saveRegion` for those. Thus dry-run may report changes or rejection for an omitted configured region that live publish would not touch.
- **Impact (qualified):** Operators using REST dry-run preview for a subset of regions may see extra changes or errors from other regions, reducing trust in preview and potentially masking the actual submitted scope; no runtime/business-impact fixture executed yet and no data mutation occurs in dry-run. Admin UI/CLI usage separate and unverified.
- **Proposed correction:** scope `previewBundle` explicitly to `$onlyRegions` when provided (only those regions in preview); add parity test comparing dry-run preview scope with live submitted-region loop.
- **Regression test required:** pricing preview/live scope parity fixture with at least one configured omitted region and one submitted region; assert omitted region data cannot cause dry-run changes/rejections and submitted region behavior matches `saveRegion`.


**ORP-NOT-001 — Rule-engine cutover can suppress legacy delivery with no publisher (P1, potential risk; source-proven)**
- **Evidence (source review 2026-12-19 at `4418150b`; dependency annex `03c-DEPENDENCY-EVIDENCE-NOTIFICATION-CUTOVER.md`):** `NotificationRuleCutoverService::set()` validates only that `NotificationEventRegistry::has($eventKey)` and writes option `dzn_notification_rule_cutover`; `NotificationRuleAdminController::renderCutoverPanel()` (`NotificationRuleAdminController.php:168–189`) displays a cutover toggle for every registry event and `setCutover()` (`:648–661`) does not require an active rule or a publisher call site. However `setCutover()` applies `sanitize_key()` to the posted dotted event key (`:651`); WordPress strips dots (e.g. `booking.new.teacher` becomes `bookingnewteacher`) and `NotificationRuleCutoverService::set()` rejects the result with `unknown_notification_event` (`NotificationRuleCutoverService.php:34–40`), so the standard admin UI is not a demonstrated effective write path for these dotted keys (prior annex `02o-ADMINPOST-EVIDENCE-RULES.md:27,39`). If the flag is set through another path, several guarded events have no `NotificationRuleEventPublisher::dispatch` caller found in repository source: `booking.new.teacher` (`BookingAllocationNotificationWorker.php:25` cancels legacy rows; `BookingStudentNotificationWorker.php:28,67–71` cancels legacy rows), `booking.intro_reminder.student` (`BookingStudentNotificationWorker.php:31,67–71` cancels legacy rows; legacy producer `IntroReminderWorker`), `booking.submitted.admin` (`AdminIntroWhatsAppNotifier.php:37–40` skips; `BookingRequestSubmissionService.php:127–137` suppresses portal notification), `attendance.absence_reported.teacher` and `attendance.absence_reported.admin` (`CanonicalAttendanceNotificationService.php:23–24,73–74` skips). Related catalogue entries with no paired publisher/guard include `booking.referral.admin` (direct PortalNotificationRecorder in `BookingAllocationWorker.php:33`), `direct_term.payment_link.student` (`DirectTermContinuationService.php:298–313` direct portal record), `booking.waiting_list_match_found.student`, `renewal.reminder.student`, and registry-only lifecycle events (`NotificationEventRegistry.php:170–219`) have no publisher call site; generic action `dzn_notification_rule_publish` has a listener (`NotificationRuleBootstrap.php:26–30`) but no `do_action` caller in repository source. Separately, the two Teacher reschedule-rejection events do have active legacy producers (`LessonRescheduleService.php:530–548` queues email/SMS rows; `LessonRescheduleNotificationService.php:65–100,151–163` derives `reschedule.<change|replacement>.rejected.teacher` dynamically and dispatches without a cutover guard or rule publisher), so they are legacy-only unpaired events rather than events lacking a producer.
- **Impact (qualified):** the displayed admin cutover control cannot be shown to set dotted event keys because of key sanitization, so no active admin misconfiguration is demonstrated. If an administrator or other code path sets the option for a guard-only event, legacy delivery can stop while no rule event is emitted (silent notification loss for teacher booking offers, intro reminders, admin new-request alerts, attendance absence notices); rules authored for registry-only events cannot fire from repository producers. Current production cutover map was not read; no live suppression or runtime reproduction was performed. Classification is potential risk, not confirmed production defect.
- **Existing protection:** cutover defaults off (empty option = legacy ownership); the standard admin POST currently rejects dotted keys (blocking accidental toggle through that form, but also making the control ineffective); legacy producers remain until toggled; admin capability `dzn_manage_notification_rules`/`manage_options` + nonce `dzn_rule_cutover` + audit attempt; rule engine tests cover separate rule lifecycle/conditions/cutover basic behavior (`notification-rule-engine-contract.php`, `notification-rule-engine-unit.php`).
- **Proposed correction:** preserve dotted event keys in the admin handler (or use an allowlisted key encoding) and require publisher/guard parity and active-rule preconditions before enabling cutover (disable or warn/label events without a publisher, require active rule or explicit acknowledgement), add a per-event source/publisher coverage check and runtime cutover/rollback tests; decide whether unpaired catalogue/lifecycle events are intentionally future placeholders or need producers. Do not change production config in Phase 1.
- **Regression test required:** contract test enumerating registry/catalogue events vs publisher call sites and guard call sites; admin cutover handler tests refusing/warning when no publisher or active rule; synthetic cutover flip for guarded event proving one engine path (or explicit refusal) and no silent legacy suppression.

**ORP-NOT-002 — `dzn_booking_confirmed` rule-bridge arguments mis-map delivery id to student id (P1, confirmed defect; isolated harness)**
- **Evidence (source review and isolated PHP 8.3.35 harness on 2026-12-19 at `4418150b`; annex `03c-DEPENDENCY-EVIDENCE-NOTIFICATION-CUTOVER.md` §3):** `BookingCalendarProjectionService::confirm()` (`BookingCalendarProjectionService.php:308–337`) emits `do_action('dzn_booking_confirmed', (int) $delivery->id, (int) $row->id)` after commit with no third facts argument; `WhatsAppBookingGroupWorker::onConfirmed(int $deliveryId, int $confirmationId)` (`WhatsAppBookingGroupWorker.php:18,23–28`) confirms those arguments are delivery id and confirmation id. `NotificationRuleBootstrap` (`NotificationRuleBootstrap.php:20–23`) names them `(int $studentId, int $bookingId, array $facts = array())` and dispatches `'booking.confirmed.student'` with `'student_id' => $studentId` and `'booking_id' => $bookingId`. Sanitized harness `docs/engineering/orp/evidence/notification-rule-booking-confirmed-harness.php` invokes the listener with `(7, 9)` using stubbed hooks/fake `$wpdb` (no WordPress/DB/network) and captures outbox row: `EMITTED_ARGS: delivery_id=7 confirmation_id=9`, `EVENT_KEY: booking.confirmed.student`, `SUBJECT_KIND: booking`, `SUBJECT_ID: 9`, `FACTS_PAYLOAD: {"student_id":7}`. `NotificationRuleEventPublisher::normaliseFacts()` drops undeclared `booking_id`; `NotificationRuleEngine::recipientIdFor()` (`NotificationRuleEngine.php:146–148`) resolves Student recipient from `facts['student_id']` (= 7), and `createDelivery()` (`:151–218`) resolves the Student contact for that numeric id. `NotificationRuleEngine::variablesFor()` (`:582–589`) fills every declared variable with `(string) ($facts[$code] ?? '')`, so missing facts become empty strings; `NotificationRuleCopyRenderer.php:46–66` checks placeholder allowlisting and `array_key_exists`, not nonempty values. Source-derived downstream outcomes (not exercised by the harness): `website` handoff (`NotificationRuleEngine.php:342–352`) records a portal entry for the resolved Student using those filled variables; `email` can reach `DelnavazanEmailRenderer::send()` (`:354–360`) with incomplete/empty placeholder copy when contact email and rendering pass; `sms` uses rendered copy or falls back to the shipped SMS template mapping, with `SmsIrAdapter::sendBookingNotification()` returning `sms_template_not_mapped` when unmapped (`SmsIrAdapter.php:30–36`); `whatsapp` constructs `new MetaWhatsAppAdapter()` without its required `$settings` argument (`NotificationRuleEngine.php:362–369`; `MetaWhatsAppAdapter.php:23–39`), throwing a `Throwable` caught and recorded as per-channel `handoff_error` (`NotificationRuleEngine.php:316–324`).
- **Impact (qualified):** the isolated harness confirms only the malformed outbox event: `student_id` receives the emitted delivery id (7) and subject is `booking:9` using the confirmation id. The harness does not establish that the confirmation id is invalid as subject id; the related reschedule publisher also uses `('booking', $confirmationId)` (`NotificationRulePublisherListeners.php:107–109`). The recipient defect stands independently: in source, when `booking.confirmed.student` is cut over to the rule engine with an active rule, the engine can target a different Student whose numeric id equals the delivery id (wrong-recipient/portal privacy risk) or skip when unresolvable; absent declared copy facts are replaced with empty strings rather than rejected, so channel behavior depends on the source-derived paths above (website record with incomplete fields; possible email hand-off with incomplete copy; SMS mapping refusal when unmapped; WhatsApp adapter-construction failure caught as `handoff_error`). Full WordPress runtime/id mapping/channel execution/production cutover state was not exercised.
- **Existing protection:** cutover defaults off and the legacy confirmation queue remains the normal path; the displayed admin cutover form rejects dotted keys; engine delivery creation checks recipient resolvability/opt-in; missing declared facts are not a fail-closed protection (they become empty strings) and channel outcomes remain source-derived and untested; isolated harness is sanitized with synthetic ids and no production data.
- **Proposed correction:** make the bridge listener accept the emitter contract `(int $deliveryId, int $confirmationId)` (or change emitter/hook contract consistently), load/re-read the confirmation/delivery/student/course facts in the listener (or pass explicit facts from the emitter), set `student_id` from the actual Student and align subject identity with the authoritative booking contract, validate required copy variables are nonempty before channel handoff, construct `MetaWhatsAppAdapter` with the production settings authority, and add tests for the actual hook arguments and downstream channel outcomes; do not change production config in Phase 1.
- **Regression test required:** hook-contract test invoking `BookingCalendarProjectionService` confirmation emission/listener bridge with distinct synthetic delivery/confirmation/student ids and asserting outbox subject kind/id, normalized `student_id` and complete variable facts; engine expansion/channel tests asserting recipient id resolves to the actual Student, incomplete declared copy variables are refused or handled explicitly, and website/email/SMS/WhatsApp outcomes match the intended authority without `handoff_error`.

**ORP-CLS-001 — Standard Meet automatic attendance settlement runs without required delivery/completion capabilities (P1, potential risk; source-observed)**
- **Evidence (source review 2026-12-19 at `5133a6c4`; dependency annex `03i-DEPENDENCY-EVIDENCE-ATTENDANCE-DELIVERY.md` §5):** `MeetAttendanceService::reconcileClassroom`/`maybeIngest` (`platform/src/Integrations/GoogleWorkspace/MeetAttendanceService.php:194–255`) ingests standard-lesson participant sessions by wrapping `CanonicalAttendanceIntakeService::ingestProviderEvidence` in `ProviderEvidenceSystemActor::run`. `ProviderEvidenceSystemActor` (`platform/src/Core/Application/ProviderEvidenceSystemActor.php:13–93`) strictly provisions/validates a role whose only capabilities are `read`, `dzn_ingest_canonical_attendance_evidence` and `dzn_manage_canonical_attendance_identity`, rejecting any extra capability and administrator/provider-integration caps. After the intake transaction commits, `ingestProviderEvidence` calls `maybeSettle` (`CanonicalAttendanceIntakeService.php:136–137,586–597`) under that same current user; `CanonicalAttendanceSettlementService::settleDelivered` (`CanonicalAttendanceSettlementService.php:47–110`) delegates to `CanonicalLessonDeliveryService::record` (capability check `dzn_manage_canonical_lesson_delivery`) and `CanonicalLessonAuthorityService::complete` (capability `dzn_manage_canonical_lessons`), neither of which the provider actor holds. `CanonicalAttendanceSettlementSystemActor` exists with a narrow settlement capability set, but repository search at this baseline finds it referenced only by the archived/unregistered `LiveKitAttendanceIntegration` (`:497,506`) and no active bootstrap/worker registration that settles `settlement_pending` automatically; the Meet intro path is separate (`MeetIntroAttendanceService` calls `PostIntroPreparationService::recordProviderDelivered` under `ProviderEvidenceSystemActor`, not Phase P/O). `MeetAttendanceService` catches all Throwables from ingestion and marks the session `intake_failed` with alert `attendance_intake_failed`.
- **Impact (qualified):** for standard lessons where Meet presence reaches eligibility automatically, source behaviour suggests the Phase P case can commit evidence/assessment as `settlement_pending` and then fail `Unauthorized` during settlement under the provider actor; `TeacherDeliveryConfirmationService` refuses `settlement_pending` (`attendance_settlement_in_progress`) while awaiting admin review/reassess (which runs under a reviewer actor and can settle). This is a source-verified capability boundary mismatch, not a reproduced runtime incident; actual actor provisioning, error surfaced, `settlement_pending` state and operational recovery require a disposable MariaDB/Meet fixture and are untested locally. Intro auto-delivery follows a different path and is not this defect.
- **Existing protection:** Phase P records evidence/assessment atomically before external settlement; the failed settlement throws after commit and does not mark a false delivered outcome; teacher/admin manual paths remain; `AttendanceReviewController` reassess and admin adjudication can settle eligible cases under review capability. However no automatic retry/settlement worker for the standard Meet path was found, so eligible cases may remain stuck until manual review.
- **Proposed correction:** execute Phase P→O/lesson settlement under the dedicated least-privilege settlement authority (or an explicit authorized handoff from intake) rather than widening `ProviderEvidenceSystemActor`; ensure provisioning/health reporting exercises the settlement actor; add recovery/reconciliation for stale `settlement_pending` cases and preserve idempotent keys. No production or source change in this Phase 1 docs PR.
- **Regression test required:** disposable MariaDB/WordPress runtime test driving standard-lesson Meet provider reconciliation through provider ingestion into Phase O delivery and Lesson completion under the provisioned actors (asserting delivered outcome/completed Lesson/settled case); negative capability test proving provider actor cannot perform settlement directly; failure-injection test for settlement failure leaving/repairing `settlement_pending` via admin reassess or reconciler.

**ORP-ENR-002 — Competing term-progress read projections/formulas found in source (P2, potential risk; runtime reproduction pending)**
- **Evidence (source review 2026-12-18 at `66f295f1`; source call graph in `03a-OWNERSHIP-AND-LEGACY-EVIDENCE.md` §2.1; no same-Term runtime fixture/browser reproduction yet):**
  - Academy Enrolments tab: `dzn-academy` → `AcademyTabController::screen` → `AcademyTabReadService::enrolments` → `AcademyTermProgress::compose` (`AcademyTermProgress.php:64–69`; rendered at `AcademyTabView.php:1742,1852–1885`). Uses Term `lesson_allocation`, falling back to 12 when allocation is missing **or <1** for the slot grid; completed comes from lesson state/legacy status; funding affects slot presentation, not the factual completed count; imported completions contribute to separate `class_completed` (`AcademyTabReadService.php:253–258`), not composed `term_progress`; the separate Class column renders `class_completed / class_total` with raw Term `lesson_allocation` as `class_total` (`AcademyTabReadService.php:253`, `AcademyTabView.php:1742`).
  - Enrolment workspace class detail: `dzn-enrolment-workspace&class_id=N` → `EnrolmentWorkspaceReadService::composeClassRow` → `termProgress`/`remainingClasses` (`:2117–2131`; rendered at `EnrolmentWorkspaceView.php:1074–1075,1260–1261`). `completedStandardCount` (`:2158–2164`) counts only completed non-archived `standard` lessons with `lifecycle_state='completed'` (no legacy status fallback) and does not merge imports or compute remaining; `termProgress`/`remainingClasses` merge that count with historical import completed via `importCompletedCount` (`:2151–2156`) and `remainingClasses` returns `max(0, allocation - completed)`.
  - Student administration profile/terms: active `dzn-student` screen → `StudentWorkspaceReadService::summary/terms` (`:379–381,450–456,510–517,993`; rendered at `StudentWorkspaceController.php:431–435,447`). This is an **administration** read service (not the Student portal): SQL counts use `COALESCE(lifecycle_state,status)` and `remaining = max(0, allocation - completed - cancelled)`; directory/term-history labels are presentation forms and are not treated as a separate entitlement formula.
  - Actual Student portal (theme): `theme/inc/platform-bridge.php:619` `dzn_theme_platform_student_term_progress` (called from `:805`, `:1719`, `:1764`) filters lessons by UID + term reference, excludes replacements, counts delivery summaries in `completed`/`delivered`, counts cancelled separately, fixes the total to 12 (`CanonicalTermAuthorityService::SESSION_ALLOCATION`), and computes `remaining = max(0, 12 - completed - cancelled)` with payment-obligation funding. This is a distinct Student-facing source formula, not the administration read service.
  - Retained Enrolment Desk projection: `EnrolmentDeskReadService::termFacts` (`:432–503`, reachable from `person()`) counts SQL completed without `archived_at IS NULL`, computes `remaining = max(0, allocation - completed)`, and has no imports/funding. A source caller search found only `CourseSettingsController.php:24–25` constructing the reader and calling `instrumentStats()`, not `person()`; treat this projection as retained compatibility/tests rather than a confirmed active operator UI route.
- **Impact (qualified):** source call paths show distinct progress formulae on active administration views (Enrolments tab, workspace class detail, Student admin profile) and the Student portal theme; runtime same-Term outputs, active UI/human impact and expected business semantics for cancelled, legacy, imported and funded facts remain unverified until a synthetic same-Term fixture is executed through named readers. Classification is **potential risk**, not yet a reproduced confirmed defect; the prior `STATE-01`/`PAY-04` concern remains open.
- **Proposed correction:** use the source call graph to define academic allocation, completed, remaining and funded coverage separately, then choose one canonical projection for equivalent facts while preserving unlike presentation fields as needed. Do not delete legacy readers before replacement/testing.
- **Regression test required:** first run a synthetic same-Term fixture through the source-identified active readers and record values/expected rule (to determine confirmed vs not-a-defect), including the Student portal theme builder; after semantics are agreed, add cross-surface equivalence tests comparing equivalent facts across standard/legacy/imported/cancelled/replacement terms, with funding presentation checked separately.

**ORP-ENR-001 — Failed post-intro activation jobs need reconciliation (P1, potential risk)**
- **Evidence:** read-only release diagnostic run `49982477241` reports post-intro activation jobs
  grouped by state: completed `5`, failed `3` (`last_error_code=meet_calendar_conference_mismatch`,
  oldest `2026-11-21 01:09:00`, newest `2026-12-11 16:15:56`). The bounded recent-job sample shows
  failed id **6** and id **7** with `checkpoint=paid` and attempt_count 1; the **third failed job's
  checkpoint is not identified** in the output. Separately, aggregate preparation states include
  `exception: 3`, `checkout_pending: 4`, `expired: 1`; reschedule calendar job failed `1`;
  notifications sent `39` / cancelled `65` / failed `13`; canonical lessons authorised `64` /
  completed `14`. These aggregates are not linked to individual activation jobs. No personal data
  recorded.
- **Impact:** possible verified-payment students without completed Term/lesson activation or
  unresolved recovery exceptions (two known sampled paid checkpoints plus one failed job of unknown
  checkpoint); financial/entitlement reconciliation must determine per job whether each is already
  safely recovered/escalated or a live discrepancy. Do not link unrelated counts to a job or assume
  records correct.
- **Proposed investigation/correction:** authorised read-only inspection per affected job via
  `diagnose-post-intro-enrolment`/record diagnostics (no PII in docs), verify payment against
  authoritative Stripe/internal settlement and activation authority; confirm whether recovery/
  admin action is required; design Phase 8 reconciliation and any authorised Level 3 correction.
  Never automatically mutate funding/entitlement until verified.
- **Regression test required:** Phase 8 reconciliation test for paid-checkpoint activation failure
  and safe resume/escalation (FS-03/FS-09), plus test that reconciliation detects this state.

## 4. Inherited seeds from prior reliability register (to revalidate)

Source: `docs/engineering/RELIABILITY-PROGRAMME-REGISTER-20261214.md` (v1.1, 2026-12-16). Revalidate
under ORP against the current baseline before assigning ORP IDs or closing.

| Prior ID | Prior status | Description (summary) | Preliminary ORP domain | Revalidation action | ORP disposition |
|---|---|---|---|---|---|
| BASE-04 | Open/partial | Latest backup point freshness and restore rehearsal not independently verified (prior register recorded install workflow success 2026-11-22; no CI-visible proof of newest point; restore not rehearsed/evidenced). | OPS / INFRA | Check host backup status/manifests via approved read-only evidence; plan restore rehearsal in proven isolated env (Phase 9). | Pending (ORP-RISK-004) |
| PAY-01 | Partial | Stripe webhook verification, live/test mode separation, dedupe; out-of-order replay not directly read. | FIN | Inspect Stripe runtime/settlement code/tests; FS-02 repeated/out-of-order webhook; verify mode separation. | Pending |
| PAY-02 | Partial | Idempotent activation (`PostIntroActivationService`, `insertNotificationIfMissing`, canonical lesson sequence); repeated activation under concurrency not runtime-proven at prior baseline. | FIN / ENR | Inspect activation authorities/idempotency constraints; FS-02/FS-03 concurrency and replay tests. | Pending |
| PAY-04 | Duplication/open (linked STATE-01) | Canonical entitlement projection: incompatible Term-progress calculations; which read each surface uses not fully mapped. | FIN / ENR / DATA | Source mapping recorded under **ORP-ENR-002** (P2 potential risk, 2026-12-18); runtime reproduction and remediation/regression pending. | Source-mapped — ORP-ENR-002 pending reproduction |
| BK-04 | Partial | Acceptance survives provisioning failure: durable in confirmation row (#550); end-to-end runtime proof not evidenced. | BKG / OPS | Inspect confirmation persistence and runtime proof/suite coverage; failure injection FS-03/FS-09. | Pending |
| BK-06 | Partial | Duplicate provider event prevention: `GoogleMeetClassroomAuthority`/provider revision fence; no direct read at prior baseline. | BKG / CLS | Inspect code/tests and failure injection for duplicate/out-of-order provider events (FS-05/FS-09). | Pending |
| OPS-01 | Unverified | Worker/background-job health and monitoring; detection if scheduled worker stops. | OPS | Inspect worker registrations, heartbeats, failure detection; FS-08. | Pending |
| OPS-02 | Unverified | Diagnostics visibility for worker failures. | OPS | Verify failure state/diagnostics visibility; failed-operation register requirement. | Pending |
| OPS-03 | Not started | Unified recovery workspace / failed-operation handling. | OPS | Phase 8 reconciliation/recovery design and implementation. | Pending |
| OPS-05 | Partial | Playback replay-marker concurrency/cleanup and separate gateway deployment. | REC / OPS | Code/runtime inspection of playback gateway and marker lifecycle; deployment review. | Pending |
| NOT-01 | Partial (partially resolved #1107) | Independent transport outcomes (email/WhatsApp/SMS/portal): per-transport retry state is still aggregate; no provider sandbox on host. | NOT | Inspect current notification transport/receipt path; failure-injection FS-06/FS-07 distinguishing confirmed non-delivery from unknown hand-off. | Pending |
| NOT-02 | Open/partial | Durable dispatch attempt before provider call / ambiguity guard: allocation worker has lease but no durable attempt id, ambiguous SMS outcome can be stored on retryable row with no next-dispatch guard; crash-after-acceptance for SMS leg. Live mailbox placement is tracked under P0-2, not this ID. | NOT | Inspect notification delivery/receipt code, durable attempt/ambiguity guard; test unknown hand-off must not blindly resend (FS-07). | Pending |
| BK-02 | Partial (corrective pending at baseline) | Atomic class cancellation and idempotent replay: #1108 implements release/cancel transaction, stale-version refusal, replay-safe evidence handling; corrective code still needs required CI/independent review at prior baseline. | BKG / LES | Inspect current cancellation transaction/replay code and runtime tests; verify same-key replay across start boundary, changed-payload refusal, two-connection conflict. | Pending |
| SEC-03 | Open/unverified | Page-level CSP requires browser-verified evidence. | SEC | Browser verification with security header evidence on real pages/portals; Phase 4 browser testing. | Pending |
| SEC-04 | Open | Host bind/proxy configuration concern. | INFRA / SEC | Host/proxy configuration review via approved read-only evidence. | Pending |
| SEC-07 | Open | GitHub Actions not pinned to commit SHAs (supply-chain hardening). | SEC / GOV | Supply-chain review; if approved, separate governance/workflow PR must keep AGENTS.md in sync. | Pending |
| STATE-01 | Confirmed defect (prior) | Four competing term-progress calculations causing architecture inconsistency/possible display/state errors. | ENR / DATA | Source formulas/projections mapped 2026-12-18 under **ORP-ENR-002** (P2 potential risk, pending same-Term runtime reproduction/active-surface confirmation and remediation). Prior confirmed status retained in its source register; ORP does not upgrade to confirmed until reproduced. | Source-mapped — ORP-ENR-002 pending reproduction |
| DEBT-01 | Open | Component provenance concern (prior register). | GOV / ARCH | Verify ownership/provenance evidence in Phase 1 inventory. | Pending |
| DEBT-02 | Open | Obsolete code concern (prior register). | ARCH / DEBT | Usage evidence before any removal; no automatic deletion. | Pending |
| REL-02 | Open | Failure-injection matrix missing. | TEST / OPS | Covered by Phase 4 mandatory FS-01..FS-15 in `09-TEST-TRACEABILITY-MATRIX.md`. | Pending |

## 5. Audit evidence index (to populate in Phase 3/4)

For each audit workstream record evidence location and explicit unverified list:

| Workstream | Evidence artifacts | Completed date | Reviewer | Explicitly unverified |
|---|---|---|---|---|
| Source code | — | — | — | — |
| Database/data | — | — | — | — |
| Financial | — | — | — | — |
| Security/privacy | — | — | — | — |
| Performance | — | — | — | — |
| Infrastructure/deployment | — | — | — | — |
| Functional/failure/recovery testing | — | — | — | — |
| Browser/device/accessibility | — | — | — | — |

## 6. Stage A executive summary (to complete before Stage B approval)

To be completed after Phase 5 review:
- Confirmed defects by severity and subsystem.
- Financial risks and security/privacy risks.
- Unverified areas and why.
- Root-cause themes and systemic corrections proposed.
- Estimated remediation effort and recommended priority order.
- Reviewer challenges and Administrator decision record.

**Status:** Not yet produced. Stage A has not concluded; Stage B remediation is not authorised.
