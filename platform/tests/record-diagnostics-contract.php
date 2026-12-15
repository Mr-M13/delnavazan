<?php
/**
 * Source contract for the Phase 5 shared Class/Term diagnostics.
 *
 * It proves the initial Phase 5 slice is strictly read-only, opens the exact record, enforces
 * permissions at the entry point, every section, related navigation and the Markdown report,
 * isolates failed sources as unavailable, keeps the Term #7 fixture facts separate, and does not
 * leak Phase 6 record types or a migration.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$require = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$service = $read('src/Core/Application/Diagnostics/RecordDiagnosticsReadService.php');
$audit = $read('src/Core/Application/Diagnostics/RecordAuditTimelineReadService.php');
$assessor = $read('src/Core/Application/Diagnostics/TermDiagnosticsAssessor.php');
$classAssessor = $read('src/Core/Application/Diagnostics/ClassDiagnosticsAssessor.php');
$report = $read('src/Core/Application/Diagnostics/RecordDiagnosticsReport.php');
$context = $read('src/Core/Application/Diagnostics/RecordDiagnosticsContext.php');
$redaction = $read('src/Core/Application/Diagnostics/RecordDiagnosticsRedaction.php');
$controller = $read('src/Admin/Controller/RecordDiagnosticsController.php');
$view = $read('src/Admin/View/RecordDiagnosticsView.php');
$academyController = $read('src/Admin/Controller/AcademyTabController.php');
$academyView = $read('src/Admin/View/AcademyTabView.php');
$screen = $read('src/Admin/Controller/ScreenController.php');
$bootstrap = $read('delnavazan-platform.php');
$workflow = $read('../.github/workflows/pr-runtime-gate.yml');
$fixture = require $root . '/tests/fixtures/term-7-diagnostics.php';
$unit = $read('tests/record-diagnostics-unit.php');
$runtime = $read('tests/record-diagnostics-runtime.php');

// ---------------------------------------------------------------------------
// 1. One reusable, strictly read-only interface for Class and Term.
// ---------------------------------------------------------------------------
$require(str_contains($service, "public const TYPES = array('lesson', 'term');"), 'Only Class (lesson) and Term are in scope for the initial Phase 5 slice');
$require(str_contains($service, 'public function summary(') && str_contains($service, 'public function section(') && str_contains($service, 'public function markdown('), 'The interface must expose a summary, lazy sections and a Markdown report');
$require(str_contains($service, "WHERE l.id=%d") && str_contains($service, "WHERE t.id=%d"), 'The exact record must be opened by primary key, not an id search');
$require(!preg_match('/\bLIKE\b/i', $service), 'The record entry point must not search by a pattern');
$require(str_contains($service, "public const BASE_CAP = 'dzn_view_diagnostics'"), 'The entry capability must be the diagnostics view capability');
$require(str_contains($service, 'public function canOpen(') && str_contains($service, 'public function assertCanOpen('), 'The record entry point must be capability-checked');
foreach (array('dzn_manage_lessons', 'dzn_manage_canonical_lessons', 'dzn_manage_canonical_lesson_schedules', 'dzn_manage_terms', 'dzn_manage_canonical_terms') as $cap) {
    $require(str_contains($service, $cap), 'The record entry point must accept only an authorised record reader: ' . $cap);
}
$require(str_contains($service, 'ATTENDANCE_CAP') && str_contains($service, 'DELIVERY_CAP') && str_contains($service, 'NOTIFICATION_CAP') && str_contains($service, 'FINANCE_CAP'), 'Each restricted evidence section must have its own capability');
$require(str_contains($service, "'state' => 'unavailable'"), 'A failed source must become an explicit unavailable state');
$require(str_contains($service, "'state' => 'permission'"), 'A missing permission must be an explicit permission state, not an empty source');
$require(str_contains($service, 'sourceFailure(') && str_contains($service, 'sourcePermission('), 'Source failure and permission must be recorded separately');
$require(str_contains($service, 'This is not a healthy empty result.'), 'The unavailable state must never read as healthy');
$require(str_contains($service, "if ((string) \$wpdb->last_error !== '') throw new \\RuntimeException('query_failed');"), 'A database read error must throw so the source can be labelled unavailable');

$writePattern = '/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b/i';
foreach (array('service' => $service, 'audit' => $audit, 'assessor' => $assessor, 'class assessor' => $classAssessor) as $name => $source) {
    $require(!preg_match($writePattern, $source), 'The ' . $name . ' must contain no write statement');
}
foreach (array('AcademyClassCommandService', 'AcademyIntroCommandService', 'AdminAttendanceConfirmationService', 'CanonicalAttendanceIntakeService', 'NotificationManualDeliveryService', 'CanonicalLessonScheduleService', 'CanonicalLessonAuthorityService', 'CommercialTermFundingService') as $forbidden) {
    $require(!str_contains($service, $forbidden), 'The diagnostics read must not call the write service: ' . $forbidden);
}
foreach (array('->reconcile(', '->retry(', '->dispatch(', '->refresh', '->recordAbsent', '->reopen', '->cancel(', '->reschedule(') as $forbiddenCall) {
    $require(!str_contains($service, $forbiddenCall), 'The diagnostics read must not perform: ' . $forbiddenCall);
}

// ---------------------------------------------------------------------------
// 2. Reuse existing audit/attendance/delivery/notification/term reads.
// ---------------------------------------------------------------------------
$require(str_contains($service, 'CanonicalAttendanceReadService') && str_contains($service, '->forOccurrence('), 'Attendance must compose the existing canonical attendance read');
$require(str_contains($service, 'CanonicalLessonDeliveryReadService') && str_contains($service, '->forLesson('), 'Delivery must compose the existing canonical delivery read');
$require(str_contains($service, 'NotificationDeliveryStatusReadService') && str_contains($service, '->forLesson('), 'Notifications must compose the existing delivery status read');
$require(str_contains($service, 'CommercialReadService') && str_contains($service, '->protectedCapacityForTerm(') && str_contains($service, '->forTerm('), 'Term funding and capacity must reuse the existing commercial reads');
$require(str_contains($service, 'TermApplicabilityAssessment') && str_contains($service, '->inspectForAuthority('), 'Term integrity must reuse the existing applicability assessment');
$require(str_contains($service, 'CanonicalLessonScheduleValidator::validForLesson('), 'Class schedule integrity must use the existing pure validator');
$require(str_contains($view, 'Cleanup verified') && str_contains($view, 'Recovery verified'), 'The page must show cleanup and recovery as separate attempt facts');
$require(str_contains($view, 'cleanup is not recovery'), 'The page must state that cleanup is not recovery');
$require(str_contains($service, 'canonical_schedule_validation'), 'The class report must include the existing schedule integrity gate');
$require(str_contains($service, 'RecordAuditTimelineReadService'), 'The timeline must reuse the shared audit reader');
$require(str_contains($audit, 'platform_audit_events') && str_contains($audit, 'ORDER BY e.occurred_at DESC'), 'The audit reader must read the append-only audit table newest first');
$require(str_contains($audit, 'LIMIT %d OFFSET %d'), 'The audit timeline must be paginated');
$require(str_contains($audit, 'RecordDiagnosticsRedaction::auditDetail'), 'The audit reader must apply the record redaction policy');
$require(str_contains($audit, "LEFT JOIN {\$wpdb->users} u ON e.actor_type IN ('administrator','user','staff') AND u.ID=e.actor_id"), 'The WP user join must be restricted to WP-user actor types');
$require(str_contains($audit, "LEFT JOIN {\$teachers} t ON e.actor_type='teacher' AND t.id=e.actor_id") && str_contains($audit, "LEFT JOIN {\$students} s ON e.actor_type IN ('student','student_reply') AND s.id=e.actor_id"), 'Principal actors must join the teacher/student tables, never wp_users');
$require(str_contains($audit, 'public static function actorLabel(') && str_contains($audit, 'self::actorLabel('), 'Principal actor names must resolve without borrowing a WP user display name');
$require(str_contains($unit, 'RecordDiagnosticsUnitWpdb') && str_contains($unit, 'Synthetic Teacher') && str_contains($unit, "actorLabel('teacher'"), 'The unit harness must include a principal actor case');
$require(str_contains($classAssessor, '$applicableCount') && str_contains($classAssessor, 'multiple_applicable_versions') && str_contains($classAssessor, "'applicable_count' =>") && str_contains($classAssessor, "'conflict' =>"), 'The Class assessor must independently count applicable versions and emit a conflict finding');
$require(str_contains($unit, 'multiple_applicable_versions') && str_contains($unit, '5511'), 'The unit harness must cover two applicable schedule versions');
$require(str_contains($service, 'private function sourceConflict(') && str_contains($service, "'state' => 'conflict'") && str_contains($service, 'integrity gate refused'), 'An integrity-gate refusal must be a distinct conflict source state, never available with rows');
$require(str_contains($service, "sourceConflict('canonical_lesson_delivery_outcomes'") && str_contains($service, "sourceConflict('canonical_attendance_cases'"), 'Delivery and attendance refusals must override the source state to conflict');
$require(str_contains($view, "refused by the integrity gate") && str_contains($view, "'conflict' => 0"), 'The source freshness card must report integrity conflicts');
$require(str_contains($service, "'evidence_at'") && str_contains($service, 'latestEvidenceTimestamp(') && str_contains($service, 'EVIDENCE_TIMESTAMPS'), 'Source data_as_of must include evidence_at and other evidence-bearing timestamps');
$require(str_contains($unit, 'latestEvidenceTimestamp('), 'The unit harness must cover evidence_at freshness');
$require(str_contains($controller, 'deliberately omits ctx verification'), 'The lazy section AJAX must document that ctx verification is deliberately omitted (capabilities are re-checked)');

// ---------------------------------------------------------------------------
// 3. The required report sections and evidence states.
// ---------------------------------------------------------------------------
foreach (array('findings', 'state', 'timeline', 'expected_actual', 'related', 'sources') as $section) {
    $require(str_contains($service, "'" . $section . "'") || str_contains($assessor, "'" . $section . "'") || str_contains($classAssessor, "'" . $section . "'"), 'The report must expose: ' . $section);
}
foreach (array('confirmed', 'inferred', 'unknown') as $status) {
    $require(str_contains($assessor, "STATUS_" . strtoupper($status)), 'The Term assessor must expose the ' . $status . ' status');
    $require(str_contains($classAssessor, "STATUS_" . strtoupper($status)), 'The Class assessor must expose the ' . $status . ' status');
}
$require(str_contains($view, 'Confirmed') && str_contains($view, 'Inferred') && str_contains($view, 'Unknown'), 'The view must render the three finding states');
$require(str_contains($view, 'Historical evidence, kept as recorded'), 'The view must label historical expected/actual evidence');
$require(str_contains($view, 'data-dzn-record-section') && str_contains($view, 'loadSection'), 'The evidence sections must load lazily');
$require(str_contains($view, 'data-dzn-record-page'), 'The timeline must expose pagination controls');
$require(str_contains($view, 'data-dzn-copy-report') && str_contains($view, 'Download Markdown report'), 'The report must be copyable and downloadable');
$require(str_contains($view, 'data-dzn-preview-report') && str_contains($view, 'id="dzn-record-preview"') && str_contains($view, 'readonly'), 'The page must render a read-only redacted Markdown preview and a preview refresh control');
$require(str_contains($view, 'Redacted Markdown report preview'), 'The in-page report preview must be labelled');
$require(str_contains($view, 'name="issue_description"') && str_contains($view, 'maxlength="'), 'The report form must provide a bounded operator-authored issue-description field');
$require(str_contains($view, 'RecordDiagnosticsRedaction::MAX_ISSUE_DESCRIPTION'), 'The issue-description bound must come from the redaction policy');
$require(str_contains($controller, "issue_description") && str_contains($controller, '->markdown($type, $id, $context[\'return\'], $issueDescription)'), 'The download/copy report must carry the issue description into the server-rebuilt Markdown');
$require(str_contains($controller, '$service->markdown($type, $id, $context[\'return\'])') && str_contains($controller, 'RecordDiagnosticsView::render($summary, $preview)'), 'The in-page preview must be rebuilt server-side under current permissions');
$require(str_contains($report, '## Issue description (operator-provided)') && str_contains($report, 'RecordDiagnosticsRedaction::issueDescription'), 'The Markdown report must carry the redacted issue description under its own section');
$require(str_contains($redaction, 'public static function issueDescription(') && str_contains($redaction, '[redacted email]') && str_contains($redaction, '[redacted number]') && str_contains($redaction, '[redacted link]'), 'The free-text issue description must apply the redaction policy on output');
$require(str_contains($view, 'This section could not load. It is reported as unavailable, not healthy.'), 'A failed lazy section must be labelled unavailable in the browser');
$require(str_contains($service, "'read_at' =>") && str_contains($service, "'data_as_of' =>"), 'Every source must carry read time and data freshness');
$require(str_contains($view, 'Data as of (UTC)') && str_contains($view, 'Read at (UTC)'), 'The view must render source freshness');

// ---------------------------------------------------------------------------
// 4. Permissions at every boundary.
// ---------------------------------------------------------------------------
$require(str_contains($controller, 'if (!current_user_can(self::CAP)) wp_die'), 'The initial request must enforce the diagnostics capability');
$require(str_contains($controller, "strtoupper((string) (\$_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST'"), 'Lazy section detail must be POST-only');
$require(str_contains($controller, 'check_admin_referer(self::ACTION_SECTION)'), 'Lazy section detail must verify its nonce');
$require(str_contains($controller, 'new RecordDiagnosticsReadService())->section('), 'Lazy detail must re-enter the permission-checked read service');
$require(str_contains($controller, 'check_admin_referer(self::ACTION_REPORT)'), 'The report download must verify its nonce');
$require(str_contains($controller, 'new RecordDiagnosticsReadService())->markdown('), 'The copied/downloaded report must be rebuilt server-side with current permissions');
$require(str_contains($controller, 'RecordDiagnosticsContext::verify('), 'A supplied Inspect context must be signature-checked');
$require(str_contains($controller, "'invalid_record_context' =>") && str_contains($controller, 'wp_die($sentence'), 'A tampered or expired context must fail closed');
$require(str_contains($controller, 'public static function inspectUrl(') && str_contains($controller, 'if (!$service->canOpen($aggregate)) return'), 'Inspect must not be rendered when the actor cannot open the record');
$require(str_contains($context, "wp_salt('dzn_record_diagnostics')") || str_contains($controller, "wp_salt('dzn_record_diagnostics')"), 'The record context must be signed with a WordPress secret');
$require(str_contains($context, "hash_hmac('sha256'"), 'The record context must use an HMAC');
$require(str_contains($context, "'user_id' => \$userId") && str_contains($context, "'issued_at' =>"), 'The context must bind the actor and issue time');
$require(str_contains($service, 'relatedRow(') && str_contains($service, 'current_user_can($capability)'), 'Related navigation must be capability-checked');
$require(str_contains($service, "'permitted' => \$permitted"), 'A related record must expose whether its link is permitted');
$require(str_contains($report, 'Restricted sections are named as omitted') || str_contains($view, 'Restricted sections are named as omitted'), 'A copied report must name restricted sections rather than silently omit them');
$require(str_contains($report, 'omitted_sections') && str_contains($service, 'omitted_sections'), 'The report must carry its omitted sections');

// ---------------------------------------------------------------------------
// 5. The Term #7 fixture and the four separate facts.
// ---------------------------------------------------------------------------
$require(count($fixture['lessons']) === 4, 'The fixture must hold four lesson records');
$require(count($fixture['schedule_versions']) === 1, 'Only one class may have a schedule version');
foreach ($fixture['lessons'] as $lesson) {
    $require($lesson['current_schedule_version_id'] === null, 'Every canonical lesson must have the unset pointer the incident reported');
    $require($lesson['record_model'] === 'canonical_term_lesson_v1', 'The fixture lessons must be canonical');
}
$require($fixture['expected']['requested_session'] === 2 && $fixture['expected']['selected_canonical_sequence'] === 4, 'The fixture must record the session-2 request against canonical sequence 4');
$interval2 = null;
$interval4 = null;
foreach ($fixture['capacity_intervals'] as $interval) {
    if ((int) $interval['expected_session'] === 2) $interval2 = $interval;
    if ((int) $interval['expected_session'] === 4) $interval4 = $interval;
}
$require($interval2 !== null && $interval4 !== null, 'The fixture must include protected intervals 2 and 4');
$require($interval2['starts_at_utc'] === $interval4['starts_at_utc'], 'The wrong interval 2 must occupy the session-4 recurring date');
$eventTypes = array_map(static fn(array $event): string => (string) $event['event'], $fixture['audit_events']);
foreach (array('term_activation_failed', 'term_activation_retry_blocked', 'term_cleanup_verified', 'term_recurring_dates_claimed') as $eventType) {
    $require(in_array($eventType, $eventTypes, true), 'The fixture must record: ' . $eventType);
}
$require(!in_array('term_recovery_verified', $eventTypes, true), 'The incident fixture must not carry a recovery event');
$require($fixture['expected']['cleanup_verified'] === true && $fixture['expected']['recovery_verified'] === false, 'The fixture must separate verified cleanup from unverified recovery');
$require(str_contains($assessor, 'recovery_not_inferred') && str_contains($assessor, 'Cleanup is not recovery'), 'The assessor must refuse to infer recovery from cleanup');
$require(str_contains($assessor, 'recovery_claim_unproven'), 'A recovery claim without current state must be refused');
$require(str_contains($assessor, 'stateProvesRecovery('), 'Recovery verification must require current state proof');
$require(str_contains($assessor, "'historical' => true"), 'The requested-session and interval rows must be historical evidence');
$require(str_contains($assessor, 'all_12_recurring_dates_matched') || str_contains($unit, 'all_12_recurring_dates_matched') || str_contains((string) json_encode($fixture['audit_events']), 'all_12_recurring_dates_matched'), 'The all-12-dates claim must be represented');
$require(str_contains($unit, 'recovery_verified') && str_contains($unit, 'cleanup_verified'), 'The unit harness must prove the cleanup/recovery separation');

// ---------------------------------------------------------------------------
// 6. Class diagnostics and historical evidence.
// ---------------------------------------------------------------------------
$require(str_contains($classAssessor, 'historical_schedule_versions'), 'The Class report must retain historical schedule versions');
$require(str_contains($classAssessor, "'historical' => !\$isCurrent"), 'Each schedule version must carry its own historical flag');
$require(str_contains($classAssessor, 'current_schedule_version_id'), 'The Class report must show the canonical pointer state');
$require(str_contains($view, 'A scheduled class is not proof of attendance.') || str_contains($classAssessor, 'A scheduled class is not proof of attendance.'), 'The Class report must not treat a schedule as delivery');
$require(str_contains($classAssessor, 'delivery_loaded') && str_contains($classAssessor, 'attendance_loaded') && str_contains($classAssessor, 'notifications_loaded'), 'A section that was not loaded must not be reported as unavailable');
$require(str_contains($classAssessor, "STATUS_UNKNOWN, 'warning', 'schedule_unavailable'"), 'An unread schedule integrity gate must be unknown, not valid');

// ---------------------------------------------------------------------------
// 7. Entry points: Academy class, Academy Term and the record pages.
// ---------------------------------------------------------------------------
$require(str_contains($academyView, "AcademyTabController::inspectUrl('lesson'"), 'The Academy class row must render a permission-checked Inspect link');
$require(str_contains($academyView, "AcademyTabController::inspectUrl('term'"), 'The Academy Term cell must render a permission-checked Inspect link');
$require(str_contains($screen, "RecordDiagnosticsController::recordLink(\$entity, \$id, \$entity)"), 'The Class and Term record pages must render an exact-record Inspect link');
$require(str_contains($academyController, "apply_filters('dzn_record_inspect_url'"), 'The Academy Inspect seam must remain a bounded filter');
$require(str_contains($bootstrap, 'RecordDiagnosticsController::register();'), 'The Inspect route must be registered');

// ---------------------------------------------------------------------------
// 8. Hidden route, report redaction and Phase 6 exclusion.
// ---------------------------------------------------------------------------
$require(str_contains($controller, 'add_submenu_page(null,'), 'Record diagnostics must stay a hidden contextual route, not a new primary menu area');
$require(str_contains($redaction, 'phone|email|whatsapp|contact') || str_contains($redaction, 'phone|email'), 'The report redaction must remove contact values');
$require(str_contains($redaction, 'payload|message_body') || str_contains($redaction, 'payload'), 'The report redaction must remove raw payloads and message bodies');
$require(str_contains($redaction, 'token|secret|password|credential'), 'The report redaction must remove credentials');
$require(!str_contains($controller, "booking_request") && !str_contains($service, "TYPE_BOOKING") && !str_contains($service, "'booking_request'"), 'Phase 6 record types must stay out of this PR');
$require(!str_contains($service, 'Migrator') && !str_contains($controller, 'Migration'), 'The initial Phase 5 slice must not add or invoke a migration');

// ---------------------------------------------------------------------------
// 9. Gate wiring.
// ---------------------------------------------------------------------------
$require(str_contains($workflow, 'php platform/tests/record-diagnostics-contract.php') && str_contains($workflow, 'php platform/tests/record-diagnostics-unit.php'), 'The source contract and unit harness must run in the PR gate');
$require(str_contains($workflow, 'run-record-diagnostics-runtime.sh'), 'The Term #7 runtime fixture must run in the disposable runtime gate');
$require(str_contains($runtime, 'DZN_RECORD_DIAGNOSTICS_RUNTIME') && str_contains($runtime, 'record_not_found') === false, 'The runtime harness must refuse to run outside its disposable local environment');
$require(str_contains($unit, 'Term #7') || str_contains($unit, 'Term 7'), 'The unit harness must name the Term #7 acceptance fixture');

echo "Record diagnostics contract passed\n";
