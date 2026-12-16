<?php
/**
 * Source contract for the Academy dashboard shell (Phase 2).
 *
 * Proves the shell is presentation-only: the clocks use the saved Academy policy and
 * a fixed IANA Teacher reference, the snapshot is composed from aggregate reads (not
 * the capped intro ledger), the renewal bands stop at 28/7/0, the conversion rate
 * excludes automatic completion, administrative completion without occurrence-bound
 * canonical attendance evidence, rebooked/closed occurrences and legacy-only links,
 * the four quick actions are
 * in-page dialogs over the existing authorities, and the sort surface is allowlisted
 * with aria-sort. No schema and no view-level write.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$require = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$view = $read('src/Admin/View/AcademyTabView.php');
$overview = $read('src/Admin/Controller/AcademyOperationsController.php');
$controller = $read('src/Admin/Controller/AcademyTabController.php');
$service = $read('src/Core/Application/AcademyTabReadService.php');
$snapshot = $read('src/Core/Application/AcademySnapshotReadService.php');
$evidence = $read('src/Integrations/GoogleWorkspace/IntroAttendanceEvidenceService.php');
$sort = $read('src/Core/Application/AcademyTableSort.php');
$quick = $read('src/Core/Application/AcademyQuickActionService.php');
$standard = $read('src/Core/Application/CanonicalStandardClassCreationService.php');
$workspace = $read('src/Admin/Controller/EnrolmentWorkspaceController.php');
$enrolmentRead = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
$js = $read('src/Admin/Assets/academy-tab.js');
$css = $read('src/Admin/Assets/admin.css');
$existingContract = $read('tests/academy-tab-contract.php');
$runtimeTest = $read('tests/academy-snapshot-runtime.php');
$timezoneTest = (string) file_get_contents(dirname(__DIR__, 2) . '/platform/tests/academy-timezone-unit.js');
$runtimeScript = (string) file_get_contents(dirname(__DIR__, 2) . '/platform/runtime/bin/run-academy-snapshot-runtime.sh');
$workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/pr-runtime-gate.yml');
$agents = (string) file_get_contents(dirname(__DIR__, 2) . '/AGENTS.md');

// The shell header: eyebrow, h1, lede and exactly two live clock cards, Brisbane first.
$require(str_contains($view, 'dzn-academy__eyebrow') && str_contains($view, 'Enrolment operations'), 'The shell must keep its eyebrow');
$require(str_contains($view, '<h1>Enrolments</h1>'), 'The shell must keep its Enrolments heading');
$require(str_contains($view, 'dzn-academy__lede'), 'The shell must keep its lede');
$require(str_contains($snapshot, 'public const TEACHER_ZONE = \'Asia/Tehran\''), 'The Teacher clock must be an IANA zone, not an offset');
$require(str_contains($snapshot, 'public const EXPECTED_ACADEMY_ZONE = \'Australia/Brisbane\''), 'Brisbane must be the named expected Academy policy');
$require(str_contains($snapshot, 'AcademyClock::identifier()'), 'The Academy clock must come from the saved AcademyClock policy');
$require(str_contains($snapshot, 'new \DateTimeZone($zone)'), 'Clock zones must be constructed as IANA DateTimeZones');
$require(str_contains($snapshot, 'function clockCards(') && str_contains($snapshot, 'function dayBounds('), 'The snapshot must own the clock and local-day reads');
$require(str_contains($view, 'data-dzn-academy-clock="'), 'Each clock card must expose its key to JS');
$require(str_contains($view, 'data-zone="'), 'Each clock card must carry its IANA zone');
$require(str_contains($view, '<time') && str_contains($view, 'aria-label="'), 'The clocks must be server-rendered time elements with accessible labels');
$require(str_contains($js, 'data-dzn-academy-clock') && str_contains($js, 'Intl.DateTimeFormat') && str_contains($js, 'setInterval(tickClocks, 1000)'), 'The clocks must tick every second from the browser using Intl');
$require(str_contains($snapshot, 'The saved Academy timezone policy is missing or invalid'), 'An unrecorded policy must warn instead of silently presenting a default');
$require(str_contains($snapshot, 'The saved Academy timezone is ') && str_contains($snapshot, 'self::EXPECTED_ACADEMY_ZONE'), 'A non-Brisbane policy must warn explicitly');

// Snapshot: aggregate reads only, with the approved intro and Term formulas.
$require(str_contains($snapshot, 'function snapshot(') && str_contains($snapshot, 'function emptySnapshot('), 'The snapshot must be a dedicated read service');
$require(!str_contains($snapshot, 'AcademyTabReadService'), 'The snapshot must never be derived from the capped intro ledger');
$require(!str_contains($snapshot, 'conversionReport'), 'The snapshot must not reuse the date-cohort conversion report');
$require(str_contains($snapshot, 'booking_request_intro_outcomes'), 'The snapshot must read the authoritative intro outcome');
$require(str_contains($snapshot, 'COUNT(DISTINCT r.id)'), 'The conversion unit must be one distinct intro, not a joined row');
$denominatorStart = strpos($snapshot, '$denominator = $this->scalar(');
$denominatorEnd = strpos($snapshot, '$numerator = $this->scalar(', $denominatorStart);
$denominatorSql = $denominatorStart !== false && $denominatorEnd !== false ? substr($snapshot, $denominatorStart, $denominatorEnd - $denominatorStart) : '';
$require($denominatorSql !== '' && str_contains($denominatorSql, 'COUNT(DISTINCT r.id)'), 'The denominator must count distinct intro requests');
$require($denominatorSql !== '' && !str_contains($denominatorSql, 'post_intro_preparations'), 'The denominator must not require a preparation row directly');
$require($denominatorSql !== '' && str_contains($denominatorSql, "legacyEnrolmentLinkExists('o')") && str_contains($denominatorSql, "canonicalPaidEnrolmentExists('o')"), 'The denominator must keep unpaid canonical intros but exclude ineligible legacy rows');
$require($denominatorSql !== '' && str_contains($denominatorSql, 'NOT (" . $this->legacyEnrolmentLinkExists'), 'The denominator must negate the whole legacy predicate, not only its first link');
$require($denominatorSql !== '' && str_contains($denominatorSql, "o.outcome='delivered'") && str_contains($denominatorSql, "o.source<>'automatic_completion'"), 'The denominator must keep delivered non-automatic evidence');
$require($denominatorSql !== '' && str_contains($denominatorSql, 'administrativeAttendance'), 'Administrator completion must require canonical attendance evidence in the denominator');
$require($denominatorSql !== '' && str_contains($denominatorSql, "closedIntroOccurrenceExists('o')"), 'A delivered outcome followed by cancellation or no-show must leave the denominator');
$numeratorStart = $denominatorEnd;
$numeratorEnd = strpos($snapshot, '// Enrolled is the commercial count', $numeratorStart);
$numeratorSql = $numeratorStart !== false && $numeratorEnd !== false ? substr($snapshot, $numeratorStart, $numeratorEnd - $numeratorStart) : '';
$require($numeratorSql !== '' && str_contains($numeratorSql, "canonicalPaidEnrolmentExists('o')"), 'The numerator must require the same-intro paid canonical lineage');
$require($numeratorSql !== '' && !str_contains($numeratorSql, 'post_intro_preparations'), 'The numerator must use the lineage helper rather than an arbitrary prep join');
$require($numeratorSql !== '' && str_contains($numeratorSql, 'administrativeAttendance'), 'Administrator completion must require canonical attendance evidence in the numerator');
$require($numeratorSql !== '' && str_contains($numeratorSql, "closedIntroOccurrenceExists('o')"), 'A delivered outcome followed by cancellation or no-show must leave the numerator');
$require(str_contains($snapshot, 'function administrativeAttendanceGuard(') && str_contains($snapshot, 'function administrativeAttendanceConfirmationIds(') && str_contains($snapshot, 'new IntroAttendanceEvidenceService()'), 'Administrator completion must be resolved through the canonical attendance evidence service');
$require(!str_contains($snapshot, 'meet_participant_sessions') && !str_contains($snapshot, 'TIMESTAMPDIFF'), 'The snapshot must not reinterpret Meet presence in SQL');
$require(str_contains($evidence, 'function recordsForOccurrence(') && str_contains($evidence, 'conferenceRecordsForClassroom'), 'The evidence service must read conference records for the occurrence');
$require(str_contains($evidence, 'introRescheduleHistory') && str_contains($evidence, 'bindConferenceRecords') && str_contains($evidence, 'rescheduleRecorded') && str_contains($evidence, 'historyComplete') && str_contains($evidence, 'confirmation_version') && str_contains($evidence, 'stampOccurrenceVersion'), 'Rescheduled provider evidence must bind through the durable confirmation-version stamp');
$require(str_contains($evidence, 'function presenceForSessions(') && str_contains($evidence, 'CanonicalAttendanceRule::presence(') && str_contains($evidence, 'participant_account_digest'), 'Presence must use the canonical reconnect-aware rule');
$require(str_contains($evidence, 'function assessmentForSessionsByConference(') && str_contains($evidence, 'function mergeIntervals('), 'Co-presence must be measured per conference and unioned across reconnects');
$require(str_contains($snapshot, 'function closedIntroOccurrenceExists(') && str_contains($snapshot, "cc.state='cancelled'") && str_contains($snapshot, "'student_no_show'"), 'Cancellation and no-show closure must be read from the current confirmation and request state');
$require(str_contains($snapshot, 'function canonicalPaidEnrolmentExists(') && str_contains($snapshot, 'pcc.enrolment_id=pe.id') && str_contains($snapshot, 'pcl.booking_request_id={$outcomeAlias}.booking_request_id'), 'The paid lineage must verify the case-owned canonical Enrolment and the same intro Lesson');
$require(str_contains($snapshot, "pp.state IN ('payment_received','activated')") && str_contains($snapshot, "pe.record_model='canonical_student_course_v1'"), 'The paid lineage must require received payment and a canonical Enrolment');
$require(str_contains($snapshot, 'function legacyEnrolmentLinkExists(') && str_contains($snapshot, "COALESCE(le.record_model,'legacy_phase1')='legacy_phase1'"), 'Ineligible legacy rows must be identified from the linked Enrolment record model');
$require($denominatorSql !== '' && $numeratorSql !== ''
    && str_contains($denominatorSql, "o.outcome='delivered'") && str_contains($numeratorSql, "o.outcome='delivered'")
    && str_contains($denominatorSql, "o.source<>'automatic_completion'") && str_contains($numeratorSql, "o.source<>'automatic_completion'")
    && str_contains($denominatorSql, 'administrativeAttendance') && str_contains($numeratorSql, 'administrativeAttendance')
    && str_contains($denominatorSql, "closedIntroOccurrenceExists('o')") && str_contains($numeratorSql, "closedIntroOccurrenceExists('o')")
    && str_contains($denominatorSql, "supersededOccurrenceExists('o')") && str_contains($numeratorSql, "supersededOccurrenceExists('o')"),
    'The numerator and denominator must share the same all-time distinct-intro population');
$require(str_contains($snapshot, "o.outcome='delivered'"), 'Only delivered introductions carry attendance evidence');
$require(str_contains($snapshot, "o.source<>'automatic_completion'"), 'Automatic completion alone must be excluded');
$require(str_contains($snapshot, 'booking_request.intro_rebooked'), 'A superseded rebooked introduction must be excluded');
$require(str_contains($snapshot, 'scc.intro_ends_at_utc<>sc.ends_at_utc') && str_contains($snapshot, 'po.occurred_at<>pc.ends_at_utc'), 'Superseded occurrences must be compared by occurrence identity and evidence end');
$require(!str_contains($snapshot, 'booking_request.intro_rescheduled') && str_contains($evidence, 'booking_request.intro_rescheduled') && str_contains($evidence, 'introRescheduleHistory') && str_contains($evidence, 'bindConferenceRecords') && str_contains($evidence, 'confirmation_version') && str_contains($evidence, 'rescheduleRecorded') && !str_contains($evidence, 'closest'), 'Rescheduled provider evidence must bind through the recorded previous start and durable confirmation version, never ad-hoc nearest matching');
$require(str_contains($snapshot, "pe.record_model='canonical_student_course_v1'"), 'Only a canonical enrolment is conversion evidence');
$require(str_contains($snapshot, 'booking_allocation_offers') && str_contains($snapshot, 'accepted_service_arrangements'), 'Coordination must use the authoritative awaiting predicate');
$require(str_contains($snapshot, "po.state='pending' AND po.active_slot=1"), 'Only a live pending offer counts as awaiting the Teacher');
$require(str_contains($snapshot, 'cc.booking_request_id=r.id') && str_contains($snapshot, 'r.student_id IS NOT NULL'), 'A missing acceptance must require a resolved Student');
$require(str_contains($snapshot, 'booking_request_confirmations ac') && str_contains($snapshot, 'ac.booking_request_id=r.id'), 'Coordination must exclude any request that already has a confirmation');
$require(str_contains($snapshot, 'function liveIntroRequestSql(') && str_contains($snapshot, "resolution_state='teacher_confirmed'"), 'Active and Today must include normal closed/teacher_confirmed bookings');
$require(str_contains($snapshot, "c.id=(SELECT MAX(c2.id) FROM") && str_contains($snapshot, "'active' => \$coordination + \$confirmed"), 'Active Intros must sum the disjoint coordination and confirmed groups');
$require(str_contains($snapshot, 'canonical_continuation_cases ccc') && str_contains($snapshot, 'ccl.booking_request_id={$alias}.id'), 'Continuation cases must link through the introductory Lesson booking request');
$require(!str_contains($snapshot, 'ccc.booking_request_id'), 'The continuation case has no booking_request_id column');
$require(str_contains($snapshot, "t.lifecycle_state IN ('current','authorised')") || str_contains($snapshot, "lifecycle_state IN ('current','authorised')"), 'Active Terms must be current or authorised');
$require(str_contains($snapshot, "t.record_model='canonical_enrolment_term_v1'") && str_contains($snapshot, "t.status IN ('active','current')"), 'Active Terms must cover canonical and legacy rows');
$require(str_contains($snapshot, 'COALESCE(t.ends_at,(') && str_contains($snapshot, 'MAX(csv.ends_at_utc)') && str_contains($snapshot, 'effective_ends_at'), 'Renewal must use the existing schedule-derived Term end fallback');
$require(str_contains($overview, 'Closed / overdue'), 'Closed/overdue Terms must be shown separately');
$require(str_contains($snapshot, "l.lesson_type='standard'"), 'Scheduled classes must exclude introductory lessons');
$require(str_contains($snapshot, 'canonical_lesson_schedule_versions csv') && str_contains($snapshot, 'lesson_schedule_versions lsv'), 'Scheduled classes must count both canonical and legacy schedule truths');
$require(str_contains($snapshot, 'csv.applicable_slot=1 AND csv.superseded_at IS NULL'), 'Canonical scheduled classes must use the non-superseded applicable version');
$require(str_contains($snapshot, 'lsv.id=l.current_schedule_version_id AND lsv.superseded_at IS NULL'), 'Legacy scheduled classes must use the current non-superseded version pointer');
$require(str_contains($snapshot, 'COUNT(DISTINCT CASE WHEN') && str_contains($snapshot, 'NOT EXISTS'), 'Scheduled classes must count distinct lessons with canonical preference, never double count');
$require(str_contains($snapshot, 'CanonicalContinuationRule::HOLD_DAYS') && str_contains($snapshot, 'DATE_ADD'), 'The completed window must use the canonical 35-day rule');
$require(str_contains($snapshot, "COALESCE(cc.current_decision,'')<>'not_continuing'"), 'A declined continuation must not appear as completed');
$completedStart = strpos($snapshot, '$completed = $this->scalar(');
$completedEnd = strpos($snapshot, '// The denominator is every delivered', $completedStart);
$completedSql = $completedStart !== false && $completedEnd !== false ? substr($snapshot, $completedStart, $completedEnd - $completedStart) : '';
$require($completedSql !== '' && str_contains($completedSql, 'post_intro_preparations') && str_contains($completedSql, "p.state IN ('prepared','checkout_pending','payment_received','pending','preparing','exception')"), 'Completed Intros must stay preparation-active');
$require($completedSql !== '' && str_contains($completedSql, "convertedEnrolmentExists('r')"), 'Completed Intros must exclude converted introductions');
$require(str_contains($snapshot, 'function renewalLabelForDays(') && str_contains($snapshot, 'function renewalState('), 'Renewal labels must be a pure Brisbane-calendar derivation');
$require(str_contains($snapshot, '$days <= 7') && str_contains($snapshot, '$days <= 28') && str_contains($snapshot, '$days < 0'), 'Renewal labels must stop at the 0/7/28 boundaries');
$require(str_contains($snapshot, 'if ($now >= $end)') && str_contains($snapshot, "'label' => 'Closed / overdue'"), 'A Term must close at its exact effective end instant');
$require(str_contains($snapshot, "'read_health'") && str_contains($snapshot, "'degraded'"), 'A failed read must surface read_health instead of zero');
$require(str_contains($snapshot, 'function termEnrolmentOptions(') && str_contains($snapshot, 'function classEnrolmentOptions('), 'The quick actions must load their own option lists');
$require(!str_contains($snapshot, '->query(') && !str_contains($snapshot, '->insert(') && !str_contains($snapshot, '->update('), 'The snapshot and its option reads must never write');
$require(!preg_match('/\b(INSERT\s+INTO|UPDATE\s+\S+\s+SET|DELETE\s+FROM|CREATE\s+TABLE|ALTER\s+TABLE)\b/i', $snapshot), 'The snapshot service must contain no schema or mutation SQL');

// Overview snapshot surface (moved off the Academy tab): two tinted cards, all requested labels
// and honest unavailable values.
$require(str_contains($overview, 'dzn-academy-snapshot__card--intro'), 'The intro snapshot needs its light maroon card');
$require(str_contains($overview, 'dzn-academy-snapshot__card--terms'), 'The Term snapshot needs its light teal card');
foreach (array('Active Intros', 'Coordination needed', "Today's Intros", 'Completed Intros', 'Enrolled', 'Not converted', 'Conversion rate', 'Active Terms', 'Scheduled Classes', 'Needs renewal (ending)', 'Almost ending', 'Closed / overdue') as $label) {
    $require(str_contains($overview, $label), 'Missing snapshot label: ' . $label);
}
$require(str_contains($overview, 'dzn-academy-metric__unavailable') && str_contains($overview, 'Unavailable'), 'A null metric must render Unavailable, never zero');
$require(str_contains($overview, 'dzn-academy-snapshot__health'), 'A degraded snapshot must say so');
$require(str_contains($overview, 'Today: ') && str_contains($overview, 'Next 7 days: '), 'Scheduled classes must show Today and Next 7 days separately');
$require(!str_contains($view, 'dzn-academy-snapshot__card--intro') && !str_contains($view, 'Academy snapshot'), 'The Academy tab must no longer render the Academy snapshot');

// Four quick actions, each an in-page dialog over the existing authorities.
foreach (array('create', 'create-class', 'create-direct-renewal', 'create-instrument') as $open) {
    $require(str_contains($view, "'" . $open . "'"), 'Missing quick action: ' . $open);
}
$require(str_contains($view, 'data-dzn-academy-open="'), 'Quick actions must open through the shared in-page dialog attribute');
foreach (array('dzn-academy-create', 'dzn-academy-create-class', 'dzn-academy-create-direct-renewal', 'dzn-academy-create-instrument') as $dialog) {
    $require(str_contains($view, '<dialog id="' . $dialog . '"'), 'Missing in-page dialog: ' . $dialog);
}
$require(str_contains($view, 'name="operation" value="create_class"') && str_contains($view, 'name="operation" value="create_direct_renewal"') && str_contains($view, 'name="operation" value="create_instrument"'), 'Each quick action must post its own operation');
$require(str_contains($view, 'name="term_assignment"') && str_contains($view, 'data-dzn-academy-class-enrolment'), 'Create class must use the composite term_assignment option');
$require(str_contains($view, 'name="student_id"') && str_contains($view, 'name="course_id"') && str_contains($view, 'name="teacher_id"') && str_contains($view, 'name="local_wall_date"') && str_contains($view, 'name="local_wall_time"') && str_contains($view, 'name="schedule_timezone"'), 'Create direct renewal must collect the Student, Course, Teacher and first class slot');
$require(str_contains($view, 'name="name_fa"') && str_contains($view, 'name="name_en"') && str_contains($view, 'name="standard_duration_minutes"'), 'Create instrument must collect the catalogue inputs');
$require(substr_count($view, 'name="idempotency_key"') >= 4, 'Every quick action must carry an idempotency key');
$require(str_contains($view, 'dzn-academy-required'), 'Required fields must be visibly marked');
$require(str_contains($view, 'wp_nonce_field(AcademyTabController::ACTION'), 'Every quick-action form must carry the controller nonce');
$require(!str_contains($view, 'window.open') && !str_contains($js, 'window.open'), 'Quick actions must never open a new window');
$require(substr_count($view, 'target="_blank"') === 2 && substr_count($view, 'target="_blank" rel="noopener noreferrer"') === 2, 'Only the WhatsApp dialog and direct Student WhatsApp link may leave the page, and both must be isolated from the opener');
$require(!str_contains($quick, 'LessonService'), 'Create class must not fall back to the legacy LessonService alone');
$require(str_contains($quick, 'CanonicalStandardClassCreationService') && str_contains($quick, 'CanonicalTermAuthorityService') && str_contains($quick, 'CatalogueService'), 'The quick actions must reuse the existing authorities');
$require(str_contains($standard, 'CanonicalLessonAuthorityService') && str_contains($standard, 'CanonicalLessonScheduleService'), 'Create class must go through the canonical Lesson and schedule authorities');
$require(str_contains($standard, 'schedule_error'), 'A schedule refusal after Lesson creation must be reported as a partial success');
$require(str_contains($standard, 'function scheduleRefusalSentence('), 'A schedule refusal must carry a precise, non-leaking operator sentence');
$require(str_contains($workspace, 'scheduleRefusalSentence'), 'The Enrolment workspace must report the same partial-success sentence');
$require(str_contains($controller, 'create_class') && str_contains($controller, 'create_direct_renewal') && str_contains($controller, 'create_instrument'), 'The controller must dispatch all three new quick actions');
$require(str_contains($quick, 'DirectTermProvisioningService') && str_contains($quick, 'canCreateDirectRenewal(') && str_contains($quick, 'dzn_create_direct_enrolments'), 'Create direct renewal must provision through the direct-term authority and check its capabilities');
$require(str_contains($view, 'name="note"') && str_contains($view, 'required maxlength="1000"'), 'Create direct renewal must record the operator agreement note');
$require(str_contains($quick, 'DirectTermContinuationService') && str_contains($quick, 'sendPaymentLink('), 'Create direct renewal must issue the offer and deliver the payment link');
$require(str_contains($quick, "'dzn_issue_commercial_offers'"), 'Create direct renewal must require the offer capability before sending the payment link');
$require(str_contains($view, 'name="operation" value="send_direct_payment_link"') && str_contains($controller, 'send_direct_payment_link') && str_contains($controller, 'sendPaymentLink('), 'The Academy enrolment row must offer a guarded Send payment link action');
$require(str_contains($view, 'name="plan_kind"') && str_contains($view, 'value="two_instalments"'), 'Create direct renewal and the row payment-link action must offer the two-instalment payment plan');
$require(str_contains($controller, 'idempotency_key') && str_contains($controller, 'wp_safe_redirect'), 'New POST operations must carry an idempotency key and a safe redirect');
$require(str_contains($quick, 'dzn_manage_canonical_lessons') && str_contains($quick, 'dzn_manage_canonical_lesson_schedules') && str_contains($quick, 'dzn_manage_canonical_terms'), 'The quick actions must check their server-side capabilities');
$require(str_contains($quick, 'dzn_manage_courses') && str_contains($quick, 'dzn_manage_teaching_eligibility') && str_contains($quick, 'dzn_manage_commercial_catalogue'), 'Create instrument must check its three capabilities');
$require(str_contains($view, 'The eligible enrolment list could not be read'), 'A failed option read must not look like an empty eligible list');
$require(str_contains($quick, 'applicable_term_exists') || str_contains($controller, "'applicable_term_exists'"), 'Create Term must refuse an already-applicable Term with an operator sentence');
$require(str_contains($controller, "The form expired. Reload the Enrolments tab and try again."), 'A missing idempotency key must be refused safely');
$require(str_contains($workspace, 'create_standard_class') && str_contains($workspace, 'CanonicalStandardClassCreationService'), 'The Enrolment workspace must reuse the shared canonical class flow');
$require(str_contains($quick, 'ORDER BY sequence_number DESC,id DESC LIMIT 1'), 'Create Term must derive the latest Term server-side');
$require(str_contains($quick, "in_array(\$expectedState, array('closed', 'cancelled'), true)"), 'Create Term must refuse an applicable latest Term');
$require(str_contains($quick, "'academy-create-term:' . \$enrolmentId . ':' . \$reference"), 'Create Term must bind its evidence reference to the enrolment');
$require(str_contains($quick, 'mb_strlen($reference) < 3') && str_contains($quick, "'evidence_channel' => 'staff_record'"), 'Create Term must validate and record attested evidence');
$require(str_contains($view, 'name="evidence_at"') && substr_count($view, 'name="evidence_at"') >= 1, 'Create Class must carry a stable evidence instant');
$require(str_contains($quick, 'existingTermCreation(') && str_contains($quick, 'commandForDigest(') && str_contains($quick, 'CanonicalTermIdempotency::keyDigest('), 'Create Term must resolve a lost-response retry from the durable command');
$require(str_contains($quick, 'CanonicalTermIdempotency::payloadDigest(') && str_contains($quick, 'hash_equals('), 'A Term retry must validate the stored command payload, not the key alone');
$require(str_contains($quick, 'Idempotency conflict') && str_contains($quick, 'function evidenceAt('), 'Create Term must reject a contaminated command and validate evidence');
$require(str_contains($standard, "\$scheduleInput['evidence_at'] = \$evidenceAt") && str_contains($standard, "'evidence_at' => \$evidenceAt"), 'Create Class must use the same evidence instant for Lesson and schedule commands');
$require(str_contains($standard, "\$idempotencyKey . '-schedule'"), 'Create Class must keep a stable schedule command key');
$require(str_contains($js, 'name="evidence_at"') && str_contains($js, 'evidence.value'), 'The dialog script must refresh key and evidence together');
$require(!str_contains($view, 'name="introductory_lesson_billing"'), 'The ineffective Free/Paid instrument selector must be gone');
$require(str_contains($view, 'Finance → Settings'), 'Instrument creation must point introductory pricing to Finance → Settings');
$require(str_contains($js, 'convertWallClock') && str_contains($js, 'module.exports') && str_contains($js, 'convertWallClock(dateField.value, timeField.value, previousZone, zone)'), 'Create Class must convert or clear the prefilled wall clock when the zone changes');
$require(str_contains($timezoneTest, 'Brisbane') && str_contains($timezoneTest, 'Tehran') && str_contains($timezoneTest, '21:30'), 'The JS unit must cover Brisbane-to-Tehran across midnight');

// Sorting: allowlisted keys, server-side comparators, aria-sort and stable order.
$require(str_contains($sort, 'INTRO_COLUMNS') && str_contains($sort, 'ENROLMENT_COLUMNS'), 'The sort surface must have a closed allowlist per table');
$require(str_contains($sort, 'function normalise(') && str_contains($sort, 'function nextDirection('), 'The sort surface must normalise key and direction');
$require(str_contains($sort, 'usort(') && str_contains($sort, '<=>'), 'The sort must be stable and server-side');
$require(str_contains($service, "public function intros(int \$limit = 300, string \$sort = '', string \$direction = 'asc', string \$coordinationSort = '', string \$coordinationDirection = 'asc')"), 'The intro ledger must accept an allowlisted sort for the confirmed and coordination tables');
$require(str_contains($sort, 'COORDINATION_COLUMNS'), 'The coordination table must have its own closed sort allowlist');
$require(str_contains($service, "public function enrolments(int \$limit = 300, string \$sort = '', string \$direction = 'asc')"), 'The enrolment ledger must accept an allowlisted sort');
$require(str_contains($service, 'AcademyTableSort::sort') && !str_contains($service, '$_GET'), 'The read service must sort through the allowlist, never request input or SQL');
$require(str_contains($controller, 'intro_sort') && str_contains($controller, 'coordination_sort') && str_contains($controller, 'enrolment_sort'), 'The controller must read the allowlisted sort parameters');
$require(str_contains($view, 'aria-sort='), 'Sortable headers must expose aria-sort');
$require(str_contains($view, 'ascending') && str_contains($view, 'descending') && str_contains($view, "'none'"), 'aria-sort must distinguish ascending, descending and unsorted');
$require(str_contains($view, 'self::sortHead(\'intro\', \'student\'') && str_contains($view, 'self::sortHead(\'enrolment\', \'student\''), 'Both ledgers must use the shared sortable header');
$require(str_contains($existingContract, 'Missing Academy sortable column') && str_contains($existingContract, 'Academy headers must expose their sort state'), 'The existing Academy contract must be updated, not deleted, for the shell surface');

// JS: double-submit guard and dialog behaviour stay intact.
$require(str_contains($js, 'data-dzn-academy-submitting') && str_contains($js, 'event.preventDefault()') && str_contains($js, 'button.disabled = true'), 'Quick-action forms must disable their submit button once');
$require(str_contains($js, 'showModal()') && str_contains($js, 'data-dzn-academy-open'), 'The existing in-page dialog behaviour must stay');
$require(str_contains($js, 'data-dzn-academy-toggle') && str_contains($js, 'navigator.clipboard'), 'The existing toggle and copy behaviour must stay');
$require(str_contains($js, 'create-class') && str_contains($js, 'create-direct-renewal') && str_contains($js, 'create-instrument'), 'The script must handle the new dialogs');

// CSS: scoped tints, focus visibility and responsive blocks.
$require(str_contains($css, '.dzn-academy-snapshot__card--intro') && str_contains($css, '#fbf1f2'), 'The intro snapshot must use a light maroon tint');
$require(str_contains($css, '.dzn-academy-snapshot__card--terms') && str_contains($css, '#edf8f5'), 'The Term snapshot must use a light teal tint');
$require(str_contains($css, ':focus-visible'), 'The Academy shell must keep keyboard focus visible');
$require(str_contains($css, '.dzn-academy-clock--academy') && str_contains($css, '.dzn-academy-clock--teacher'), 'Both clock cards need their own scoped style');
$require(str_contains($css, '.dzn-academy-quick__row') && str_contains($css, '.dzn-academy-sort'), 'Quick actions and sortable headers need their scoped styles');
$require(str_contains($view, 'Create Enrolment') && !str_contains($view, 'Create direct renewal'), 'The direct-renewal quick action must be labelled Create Enrolment without changing its operation');
$require(str_contains($view, 'name="operation" value="create_direct_renewal"') && str_contains($view, 'id="dzn-academy-create-direct-renewal"'), 'Creating an Enrolment must keep the original operation, dialog and field contract');
$require(str_contains($view, 'dzn-academy-status-icon') && str_contains($view, 'data-dzn-tip'), 'Account and recording-consent states must render as compact icons with explanatory tooltips');
$require(str_contains($css, '.dzn-academy-status-icon') && str_contains($css, '[data-dzn-tip]:hover::after') && str_contains($css, '[data-dzn-tip]:focus-visible::after'), 'The Academy status icons need scoped styles and keyboard-visible tooltips');
foreach (array('positive', 'danger', 'warning', 'info', 'neutral') as $tone) {
    $require(str_contains($css, '.dzn-academy-button--' . $tone), 'Missing semantic Academy action-button tone: ' . $tone);
}
$require(str_contains($css, '.dzn-academy-quick__row .button') && str_contains($css, '.dzn-academy-dialog__actions .button') && str_contains($css, '.dzn-academy-actions'), 'Quick, row and dialog action buttons need consistent shared dimensions and spacing');
$require(str_contains($view, 'aria-label="\' . esc_attr($tooltip)') && str_contains($view, 'screen-reader-text'), 'Compact status icons must keep accessible labels for assistive technology');

// No schema and no view-level writes.
$require(!preg_match('/\b(CREATE\s+TABLE|ALTER\s+TABLE|dropDelta|dbDelta)\b/i', $quick . $standard . $snapshot), 'The shell must not change the schema');
$require(!str_contains($view, '$wpdb'), 'The view must never query the database directly');
$require(!preg_match('/\b(INSERT\s+INTO|UPDATE\s+\S+\s+SET|DELETE\s+FROM)\b/i', $view), 'The view must not contain mutation SQL');

// Existing reads and rules stay untouched.
$require(str_contains($enrolmentRead, 'function conversionReport('), 'The separate conversion report must stay');
$require(str_contains($enrolmentRead, '$remaining <= 2') && str_contains($enrolmentRead, '+14 days'), 'The existing terms_ending rule must stay untouched');
$require(str_contains($existingContract, "public const PAGE = 'dzn-academy'") || str_contains($controller, "public const PAGE = 'dzn-academy'"), 'The Academy page slug must stay');

// The new tests are part of the authoritative gate, and AGENTS §6 records the same gate.
$require(str_contains($workflow, 'php platform/tests/academy-dashboard-shell-contract.php'), 'The shell contract must run in the PR runtime gate');
$require(str_contains($workflow, 'php platform/tests/academy-dashboard-shell-unit.php'), 'The shell unit must run in the PR runtime gate');
$require(str_contains($workflow, 'node platform/tests/academy-timezone-unit.js'), 'The timezone unit must run in the PR runtime gate');
$require(str_contains($workflow, 'academy-snapshot-runtime:') && str_contains($workflow, 'platform/runtime/bin/run-academy-snapshot-runtime.sh'), 'The MariaDB snapshot runtime must run in the PR runtime gate');
$require(str_contains($runtimeScript, 'run-fresh-install.sh') && str_contains($runtimeScript, 'academy-snapshot-runtime.php'), 'The runtime script must provision and execute the snapshot regression');
$require(str_contains($runtimeTest, 'DZN_ACADEMY_SNAPSHOT_RUNTIME') && str_contains($runtimeTest, 'Academy snapshot runtime: PASS'), 'The runtime regression must guard its environment and report success');
$require(str_contains($runtimeTest, 'scheduled_today') && str_contains($runtimeTest, 'conversion') && str_contains($runtimeTest, 'class replay') && str_contains($runtimeTest, 'Term replay'), 'The runtime regression must verify snapshot counts and both replay paths');
$require(str_contains($runtimeTest, 'the first Term creation must commit through the authority') && str_contains($runtimeTest, 'a changed Term evidence reference must be refused') && str_contains($runtimeTest, 'a changed Term evidence instant must be refused'), 'The runtime regression must prove real-authority Term replay and changed-payload refusal');
$require(str_contains($runtimeTest, 'enrolment_identity_roots') && str_contains($runtimeTest, 'accepted_service_arrangements'), 'The runtime fixture must supply the identity root and canonical arrangement required by the authorities');
$require(str_contains($runtimeTest, 'dzn_snapshot_meet_attendance') && str_contains($runtimeTest, 'meet_participant_sessions') && str_contains($runtimeTest, 'administrator_completion'), 'The runtime must prove administrator completion needs independent Meet attendance evidence');
$require(str_contains($runtimeTest, 'reconnectSegments') && str_contains($runtimeTest, 'ten-minute reconnect segments'), 'The runtime must prove reconnect segments total the canonical threshold');
$require(str_contains($runtimeTest, 'oldSessionsStart') && str_contains($runtimeTest, 'replacementStart') && str_contains($runtimeTest, 'booking_request.intro_rescheduled') && str_contains($runtimeTest, 'confirmation_version'), 'The runtime must prove rescheduled provider evidence binds only through the durable confirmation version');
$require(str_contains($runtimeTest, 'classroom30') && str_contains($runtimeTest, "array('teacher')") && str_contains($runtimeTest, "array('student')"), 'The runtime must prove separate solo conferences do not combine');
$require(str_contains($runtimeTest, 'settleOldClassroom') && str_contains($runtimeTest, 'settleReplacementClassroom') && str_contains($runtimeTest, 'settleSplitClassroom'), 'The runtime must prove automatic settlement uses the same occurrence-bound evidence');
$require(str_contains($runtimeTest, 'dzn_snapshot_cancellation') && str_contains($runtimeTest, 'booking_request_cancellations') && str_contains($runtimeTest, 'followed by cancellation'), 'The runtime must prove a delivered outcome followed by cancellation leaves both counts');
$require(str_contains($runtimeTest, 'legacy link through the continuation case alone'), 'The runtime must prove a case-only legacy link is excluded');
$require(str_contains($agents, 'academy-dashboard-shell-contract.php') && str_contains($agents, 'academy-dashboard-shell-unit.php'), 'AGENTS §6 must record the new gate entries');
$require(str_contains($agents, 'academy-timezone-unit.js') && str_contains($agents, 'Academy snapshot runtime'), 'AGENTS §6 must record the timezone unit and runtime job');

echo "Academy dashboard shell contract passed\n";
