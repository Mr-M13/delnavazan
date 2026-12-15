<?php
/**
 * Disposable MariaDB/WordPress regression for the Phase 5 Class/Term diagnostics.
 *
 * Run inside the offline runtime:
 *   DZN_RECORD_DIAGNOSTICS_RUNTIME=authority wp eval-file platform/tests/record-diagnostics-runtime.php
 *
 * Synthetic local data only. It inserts the synthetic Term #7 fixture, calls the real read
 * service and proves:
 *
 *  - the exact Term #7 record opens without a search;
 *  - four lesson records, one applicable schedule version, the unset canonical pointer and the
 *    wrong protected interval are read from real MariaDB rows;
 *  - the failed attempt, retry blocker, verified cleanup and unverified recovery are separate;
 *  - the all-12-recurring-dates claim is contradicted by the current state;
 *  - the Class report composes the real canonical delivery/attendance/notification reads;
 *  - a finance-restricted user gets a permission source state, never a healthy zero;
 *  - a term-only user cannot open a class by constructing the URL/id;
 *  - the timeline is paginated and the Markdown report is rebuilt server-side.
 */
if (getenv('DZN_RECORD_DIAGNOSTICS_RUNTIME') !== 'authority'
    || !defined('WP_CLI') || !WP_CLI
    || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Record diagnostics runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsReadService;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
$fixture = require __DIR__ . '/fixtures/term-7-diagnostics.php';

function dzn_diag_assert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function dzn_diag_insert(string $table, array $data): int {
    global $wpdb;
    $ok = $wpdb->insert($wpdb->prefix . 'dzn_' . $table, $data);
    if ($ok === false) throw new RuntimeException('Fixture insert failed for ' . $table . ': ' . $wpdb->last_error);
    return (int) $wpdb->insert_id;
}
function dzn_diag_source(array $report, string $key): array {
    foreach ((array) ($report['sources'] ?? array()) as $source) if ((string) ($source['key'] ?? '') === $key) return $source;
    return array();
}
function dzn_diag_finding(array $report, string $code): array {
    foreach ((array) ($report['findings'] ?? array()) as $finding) if ((string) ($finding['code'] ?? '') === $code) return $finding;
    return array();
}

wp_set_current_user(1);
$admin = get_user_by('id', 1);
if (!$admin instanceof WP_User) throw new RuntimeException('The disposable administrator is missing.');
foreach (array(
    'dzn_view_diagnostics', 'dzn_manage_terms', 'dzn_manage_canonical_terms', 'dzn_manage_lessons',
    'dzn_manage_canonical_lessons', 'dzn_manage_canonical_lesson_schedules', 'dzn_manage_canonical_lesson_delivery',
    'dzn_view_canonical_attendance_review', 'dzn_manage_canonical_attendance_review', 'dzn_view_notification_authority',
    'dzn_view_finance_authority', 'dzn_manage_enrolments', 'dzn_access_enrolment_workspace',
    'dzn_manage_students', 'dzn_manage_teachers', 'dzn_manage_courses',
) as $capability) $admin->add_cap($capability);
wp_set_current_user(0);
wp_set_current_user(1);

// ---------------------------------------------------------------------------
// Synthetic Term #7 fixture.
// ---------------------------------------------------------------------------
dzn_diag_insert('students', $fixture['student']);
dzn_diag_insert('teachers', $fixture['teacher']);
dzn_diag_insert('instruments', $fixture['instrument']);
dzn_diag_insert('courses', $fixture['course']);
dzn_diag_insert('enrolments', $fixture['enrolment']);
dzn_diag_insert('terms', $fixture['prior_term']);
dzn_diag_insert('terms', $fixture['term']);
dzn_diag_insert('teacher_assignments', $fixture['assignment']);
foreach ($fixture['lessons'] as $lesson) dzn_diag_insert('lessons', $lesson);
foreach ($fixture['lesson_lifecycle_events'] as $event) dzn_diag_insert('canonical_lesson_lifecycle_events', $event);
foreach ($fixture['schedule_versions'] as $version) dzn_diag_insert('canonical_lesson_schedule_versions', $version);
foreach ($fixture['schedule_events'] as $event) dzn_diag_insert('canonical_lesson_schedule_events', $event);
foreach ($fixture['prior_term_events'] as $event) dzn_diag_insert('term_lifecycle_events', $event);
foreach ($fixture['term_events'] as $event) dzn_diag_insert('term_lifecycle_events', $event);
dzn_diag_insert('commercial_capacity_claims', $fixture['capacity_claim']);
foreach ($fixture['capacity_intervals'] as $interval) dzn_diag_insert('commercial_capacity_claim_intervals', $interval);
foreach ($fixture['audit_events'] as $event) {
    dzn_diag_insert('platform_audit_events', array(
        'id' => (int) $event['id'],
        'aggregate_type' => (string) $event['aggregate_type'],
        'aggregate_id' => (int) $event['aggregate_id'],
        'event_type' => (string) $event['event'],
        'actor_type' => (string) $event['actor_type'],
        'actor_id' => (int) $event['actor_id'],
        'reason_code' => (string) ($event['reason'] ?? '') !== '' ? (string) $event['reason'] : null,
        'safe_detail' => (string) json_encode($event['detail'], JSON_UNESCAPED_SLASHES),
        'idempotency_key' => hash('sha256', 'term-7-audit-' . (int) $event['id']),
        'occurred_at' => (string) $event['occurred_at'],
    ));
}

$service = new RecordDiagnosticsReadService();
$term = $service->summary('term', 7, 'term');
dzn_diag_assert(($term['identity']['reference'] ?? '') === 'DZN-TRM-7', 'The exact Term #7 record must open');
dzn_diag_assert((int) ($term['identity']['sequence'] ?? 0) === 2, 'The Term sequence must be read from the exact record');
dzn_diag_assert((int) ($term['state']['lessons']['total'] ?? 0) === 4, 'Four lesson rows must be read from MariaDB');
dzn_diag_assert((int) ($term['state']['lessons']['scheduled'] ?? 0) === 1, 'Only one lesson must have an applicable canonical schedule version');
dzn_diag_assert((int) ($term['state']['schedule']['pointer_set'] ?? -1) === 0, 'The canonical current-version pointer must be unset');
dzn_diag_assert((int) ($term['state']['schedule']['pointer_expected_null'] ?? 0) === 4, 'The unset pointer must be the expected canonical shape');
dzn_diag_assert((int) ($term['state']['capacity']['interval_count'] ?? 0) === 12, 'Twelve protected intervals must be read');
dzn_diag_assert((int) ($term['state']['capacity']['mismatch_count'] ?? 0) === 1, 'Exactly one protected interval must be out of recurring order');
$mismatch = $term['state']['capacity']['mismatches'][0] ?? array();
dzn_diag_assert((int) ($mismatch['expected_session'] ?? 0) === 2 && (int) ($mismatch['occupies_session'] ?? 0) === 4, 'Interval 2 must occupy the session-4 date');
dzn_diag_assert(!empty($term['attempts']['failed']) && !empty($term['attempts']['retry_blocked']), 'The failed attempt and retry blocker must be separate facts');
dzn_diag_assert(!empty($term['attempts']['cleanup_verified']), 'The verified cleanup must be read');
dzn_diag_assert(empty($term['attempts']['recovery_verified']), 'Recovery must not be verified without recovery evidence and state proof');
dzn_diag_assert((int) ($term['attempts']['requested_session'] ?? 0) === 2 && (int) ($term['attempts']['selected_sequence'] ?? 0) === 4, 'The activation attempt must keep the historical session 2 against sequence 4');
dzn_diag_assert(($term['recurring_claim'] ?? null) === array('matched' => 12, 'expected' => 12), 'The all-12-recurring-dates claim must be read');
$claim = dzn_diag_finding($term, 'recurring_dates_claim_contradicted');
dzn_diag_assert(($claim['status'] ?? '') === 'confirmed', 'The all-dates claim must be contradicted by the real state');
dzn_diag_assert((dzn_diag_finding($term, 'canonical_pointer_expected_null')['status'] ?? '') === 'confirmed', 'The unset pointer must be a confirmed expected shape');
dzn_diag_assert((dzn_diag_finding($term, 'activation_selected_wrong_sequence')['status'] ?? '') === 'inferred', 'The selected-sequence mismatch must remain inferred');
dzn_diag_assert((dzn_diag_finding($term, 'recovery_not_inferred')['status'] ?? '') === 'unknown', 'Cleanup must not be promoted to recovery');
dzn_diag_assert((dzn_diag_finding($term, 'term_applicability_classification')['status'] ?? '') === 'confirmed', 'The Term applicability assessment must be read');
$summary = $term['findings_summary'] ?? array();
dzn_diag_assert((int) ($summary['confirmed'] ?? 0) > 0 && (int) ($summary['inferred'] ?? 0) > 0 && (int) ($summary['unknown'] ?? 0) > 0, 'All three finding states must be present');

$capacitySource = dzn_diag_source($term, 'commercial_capacity_claim_intervals');
dzn_diag_assert(($capacitySource['state'] ?? '') === 'available' && (int) ($capacitySource['records'] ?? 0) === 12, 'Protected capacity must be an available source with twelve rows');
$fundingSource = dzn_diag_source($term, 'commercial_term_funding_plans');
dzn_diag_assert(($fundingSource['state'] ?? '') === 'available' && (int) ($fundingSource['records'] ?? -1) === 0, 'No funding plan must be an available empty source, not unavailable');
$auditSource = dzn_diag_source($term, 'platform_audit_events');
dzn_diag_assert((int) ($auditSource['records'] ?? 0) === 5, 'The five audit events must be read');
$blockers = array_map(static fn(array $blocker): string => (string) ($blocker['code'] ?? ''), (array) ($term['state']['closure_blockers'] ?? array()));
dzn_diag_assert(in_array('authorised_canonical_lesson_exists', $blockers, true), 'Authorised lessons must be a closure blocker');
dzn_diag_assert(in_array('active_protected_capacity_exists', $blockers, true), 'Active protected capacity must be a closure blocker');

$timeline = $service->section('term', 7, 'timeline', 2, 2, 'term');
dzn_diag_assert((int) ($timeline['pagination']['total'] ?? 0) === 7, 'The merged Term + audit timeline must total seven events');
dzn_diag_assert((int) ($timeline['pagination']['page'] ?? 0) === 2 && (int) ($timeline['pagination']['per_page'] ?? 0) === 2, 'The timeline page must be bounded and explicit');
dzn_diag_assert(count((array) ($timeline['report']['timeline'] ?? array())) === 2, 'Page 2 must contain exactly two timeline rows');

$markdown = $service->markdown('term', 7, 'term');
foreach (array('DZN-TRM-7', 'Cleanup is not recovery', 'Recovery is not verified', 'All 12 recurring dates matched claim', 'Source freshness and availability') as $needle) {
    dzn_diag_assert(str_contains($markdown, $needle), 'The Markdown report must contain: ' . $needle);
}
dzn_diag_assert(!str_contains($markdown, 'synthetic.student@dzn.invalid'), 'The report must not leak the contact detail');

// ---------------------------------------------------------------------------
// Class diagnostics through the real canonical reads.
// ---------------------------------------------------------------------------
$class = $service->summary('lesson', 701, 'lesson');
dzn_diag_assert(($class['identity']['record_model'] ?? '') === 'canonical_term_lesson_v1', 'The exact class row must be canonical');
dzn_diag_assert(!empty($class['state']['schedule']['scheduled']), 'The class must read its applicable canonical schedule version');
dzn_diag_assert((int) ($class['state']['schedule']['applicable_version_id'] ?? 0) === 7101, 'The applicable version must be the fixture version');
dzn_diag_assert((dzn_diag_finding($class, 'canonical_pointer_expected_null')['status'] ?? '') === 'confirmed', 'The class pointer must be the expected canonical shape');
dzn_diag_assert((dzn_diag_finding($class, 'schedule_integrity_valid')['status'] ?? '') === 'confirmed', 'The real schedule validator must pass');
$classDetail = $service->section('lesson', 701, 'findings', 1, 25, 'lesson');
dzn_diag_assert((dzn_diag_finding($classDetail['report'], 'delivery_outcome')['status'] ?? '') === 'confirmed', 'The delivery read must be available and report no outcome');
dzn_diag_assert((dzn_diag_finding($classDetail['report'], 'attendance_case_not_recorded')['status'] ?? '') === 'unknown', 'No attendance case must be unknown evidence');
dzn_diag_assert((dzn_diag_finding($classDetail['report'], 'notification_state')['status'] ?? '') === 'confirmed', 'The notification read must be available');

// ---------------------------------------------------------------------------
// Direct id / section permission enforcement.
// ---------------------------------------------------------------------------
$limitedId = wp_create_user(
    'dzn_diag_limited_' . strtolower((string) substr(hash('sha256', 'term-7-limited'), 0, 8)),
    wp_generate_password(24),
    'diag-limited@dzn.invalid'
);
if (is_wp_error($limitedId)) throw new RuntimeException('Could not create the limited diagnostics actor.');
$limited = new WP_User((int) $limitedId);
$limited->set_role('subscriber');
foreach (array('dzn_view_diagnostics', 'dzn_manage_canonical_terms') as $capability) $limited->add_cap($capability);
wp_set_current_user((int) $limitedId);
$restricted = $service->summary('term', 7, 'term');
dzn_diag_assert((dzn_diag_source($restricted, 'commercial_capacity_claim_intervals')['state'] ?? '') === 'permission', 'A finance-restricted user must see a permission source state, not zero capacity');
dzn_diag_assert((dzn_diag_source($restricted, 'commercial_term_funding_plans')['state'] ?? '') === 'permission', 'A finance-restricted user must see a permission funding state');
dzn_diag_assert((dzn_diag_finding($restricted, 'capacity_permission')['status'] ?? '') === 'unknown', 'Restricted capacity must be unknown, not healthy');
dzn_diag_assert((dzn_diag_finding($restricted, 'funding_permission')['status'] ?? '') === 'unknown', 'Restricted funding must be unknown, not zero');
dzn_diag_assert(empty($restricted['state']['capacity']['permitted']), 'The restricted report must not claim capacity was assessed');
try {
    $service->summary('lesson', 701, 'lesson');
    throw new RuntimeException('A term-only actor opened a class by id');
} catch (RuntimeException $error) {
    dzn_diag_assert($error->getMessage() === 'Unauthorized', 'A term-only actor must be refused the class, not shown an empty report');
}
try {
    $service->summary('booking_request', 7, 'academy');
    throw new RuntimeException('An out-of-scope record type was opened');
} catch (InvalidArgumentException $error) {
    dzn_diag_assert($error->getMessage() === 'record_type_not_supported', 'Phase 6 record types must be refused');
}

dzn_diag_assert(in_array('Funding evidence', (array) ($restricted['omitted_sections'] ?? array()), true) && in_array('Protected capacity evidence', (array) ($restricted['omitted_sections'] ?? array()), true), 'A finance-restricted report must name its omitted sections');
$restrictedRelated = array();
foreach ((array) ($restricted['related'] ?? array()) as $related) $restrictedRelated[(string) ($related['kind'] ?? '')] = $related;
dzn_diag_assert(isset($restrictedRelated['student']) && $restrictedRelated['student']['permitted'] === false && $restrictedRelated['student']['url'] === '' && $restrictedRelated['student']['reason'] === 'dzn_manage_students', 'Related navigation must expose a restricted Student row without a link when the route capability is absent');
$restrictedMarkdown = $service->markdown('term', 7, 'term');
dzn_diag_assert(str_contains($restrictedMarkdown, '## Sections omitted') && str_contains($restrictedMarkdown, 'Funding evidence (permission required; not included)') && str_contains($restrictedMarkdown, 'Protected capacity evidence (permission required; not included)'), 'The copied report must name restricted finance sections as omitted');
dzn_diag_assert(!str_contains($restrictedMarkdown, 'synthetic.student@dzn.invalid'), 'The copied report must still redact contact details for a restricted actor');
try {
    $service->section('term', 7, 'not_a_section');
    throw new RuntimeException('An unsupported section was accepted');
} catch (InvalidArgumentException $error) {
    dzn_diag_assert($error->getMessage() === 'section_not_supported', 'An unsupported evidence section must be refused');
}

// A class-only record reader: can open Class 701, must not open Term 7, and receives explicit
// permission states for the restricted evidence sections and related links.
$classReaderId = wp_create_user(
    'dzn_diag_class_' . strtolower((string) substr(hash('sha256', 'term-7-class-reader'), 0, 8)),
    wp_generate_password(24),
    'diag-class@dzn.invalid'
);
if (is_wp_error($classReaderId)) throw new RuntimeException('Could not create the class-only diagnostics actor.');
$classReader = new WP_User((int) $classReaderId);
$classReader->set_role('subscriber');
foreach (array('dzn_view_diagnostics', 'dzn_manage_lessons') as $capability) $classReader->add_cap($capability);
wp_set_current_user((int) $classReaderId);
try {
    $service->summary('term', 7, 'term');
    throw new RuntimeException('A class-only actor opened a Term by constructed id');
} catch (RuntimeException $error) {
    dzn_diag_assert($error->getMessage() === 'Unauthorized', 'A class-only actor must be refused the Term, not shown an empty report');
}
$classOnly = $service->summary('lesson', 701, 'lesson');
$classRelated = array();
foreach ((array) ($classOnly['related'] ?? array()) as $related) $classRelated[(string) ($related['kind'] ?? '')] = $related;
dzn_diag_assert(isset($classRelated['student']) && $classRelated['student']['permitted'] === false && $classRelated['student']['url'] === '', 'A class-only actor must not receive a related Student link without the Student capability');
dzn_diag_assert(isset($classRelated['attendance']) && $classRelated['attendance']['permitted'] === false && $classRelated['attendance']['reason'] === 'dzn_manage_canonical_attendance_review', 'A class-only actor must not receive the Attendance review link without the attendance review capability');
dzn_diag_assert(isset($classRelated['notifications']) && $classRelated['notifications']['permitted'] === false, 'A class-only actor must not receive the notification register link without the notification capability');
$classOnlyDetail = $service->section('lesson', 701, 'findings', 1, 25, 'lesson');
$classSources = array();
foreach ((array) ($classOnlyDetail['report']['sources'] ?? array()) as $source) $classSources[(string) ($source['key'] ?? '')] = $source;
dzn_diag_assert(($classSources['canonical_attendance_cases']['state'] ?? '') === 'permission' && ($classSources['canonical_lesson_delivery_outcomes']['state'] ?? '') === 'permission' && ($classSources['lesson_reschedule_notifications']['state'] ?? '') === 'permission', 'Restricted class evidence sections must expose permission states, not empty healthy values');
$classOnlyMarkdown = $service->markdown('lesson', 701, 'lesson');
foreach (array('Attendance evidence', 'Delivery evidence', 'Notification evidence') as $omitted) {
    dzn_diag_assert(str_contains($classOnlyMarkdown, $omitted . ' (permission required; not included)'), 'The class-only copied report must name the omitted section: ' . $omitted);
}

// A canonical-lesson-only actor can inspect a Term but must not receive a link to the legacy
// Classes route, which still requires dzn_manage_lessons.
$canonicalReaderId = wp_create_user(
    'dzn_diag_canonical_' . strtolower((string) substr(hash('sha256', 'term-7-canonical-reader'), 0, 8)),
    wp_generate_password(24),
    'diag-canonical@dzn.invalid'
);
if (is_wp_error($canonicalReaderId)) throw new RuntimeException('Could not create the canonical-only diagnostics actor.');
$canonicalReader = new WP_User((int) $canonicalReaderId);
$canonicalReader->set_role('subscriber');
foreach (array('dzn_view_diagnostics', 'dzn_manage_canonical_terms', 'dzn_manage_canonical_lessons') as $capability) $canonicalReader->add_cap($capability);
wp_set_current_user((int) $canonicalReaderId);
$canonicalTerm = $service->summary('term', 7, 'term');
$canonicalLessons = array_values(array_filter((array) ($canonicalTerm['related'] ?? array()), static fn(array $row): bool => ($row['kind'] ?? '') === 'lesson'));
dzn_diag_assert(count($canonicalLessons) === 1 && $canonicalLessons[0]['permitted'] === false && $canonicalLessons[0]['url'] === '' && $canonicalLessons[0]['reason'] === 'dzn_manage_lessons', 'A canonical-lesson-only actor must not receive a dead link to the legacy Classes route');

// An actor without the base diagnostics capability is refused even with a record capability.
$noDiagnosticsId = wp_create_user(
    'dzn_diag_none_' . strtolower((string) substr(hash('sha256', 'term-7-no-diagnostics'), 0, 8)),
    wp_generate_password(24),
    'diag-none@dzn.invalid'
);
if (is_wp_error($noDiagnosticsId)) throw new RuntimeException('Could not create the no-diagnostics actor.');
$noDiagnostics = new WP_User((int) $noDiagnosticsId);
$noDiagnostics->set_role('subscriber');
$noDiagnostics->add_cap('dzn_manage_canonical_terms');
wp_set_current_user((int) $noDiagnosticsId);
try {
    $service->summary('term', 7, 'term');
    throw new RuntimeException('An actor without dzn_view_diagnostics opened a record');
} catch (RuntimeException $error) {
    dzn_diag_assert($error->getMessage() === 'Unauthorized', 'The base diagnostics capability must be required even when a record capability is held');
}

wp_set_current_user(1);
echo "Record diagnostics runtime passed\n";
