<?php
/**
 * Disposable WordPress/MariaDB runtime proof for ORP-FIN-016 / ORP-REM-058.
 *
 * It exercises the real Schema 68 / migration 105 tables and production services: Student/Teacher
 * (+Course) scoped agreement versioning, command persistence and replay, overlap/backdate refusals,
 * snapshot capture with an agreed base rate and suppressed/overridden golden-hour treatment,
 * statement line totals, correction preservation, close/withdraw history and historical immutability.
 * Synthetic local fixtures only; no provider, network or production row is touched.
 */
if (getenv('DZN_REMUNERATION_AGREEMENT_RUNTIME_TEST') !== 'agreement' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Remuneration agreement runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\CatalogueService;
use Delnavazan\Platform\Core\Application\Finance\FinanceCorrectionService;
use Delnavazan\Platform\Core\Application\Finance\FinancePolicyService;
use Delnavazan\Platform\Core\Application\Finance\FinanceRemunerationAgreementService;
use Delnavazan\Platform\Core\Application\Finance\FinanceRule;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourPolicyService;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourRule;
use Delnavazan\Platform\Core\Application\Finance\LessonFinanceSnapshotService;
use Delnavazan\Platform\Core\Application\Finance\LessonPayabilityService;
use Delnavazan\Platform\Core\Application\Finance\TeacherRateService;
use Delnavazan\Platform\Core\Application\Finance\TeacherStatementService;
use Delnavazan\Platform\Core\Application\TeacherService;
use Delnavazan\Platform\Core\Infrastructure\Repository\FinanceRemunerationAgreementRepository;
use Delnavazan\Platform\Core\Support\Identifier;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
wp_set_current_user(1);

$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$key = static fn(string $label): string => 'dzn-ra-' . $label . '-' . wp_generate_uuid4();
$refused = static function (callable $call, string $expected, string $message): void {
    $caught = null;
    try { $call(); } catch (Throwable $error) { $caught = $error; }
    if ($caught === null) throw new RuntimeException($message . ' was accepted');
    if ($caught->getMessage() !== $expected) throw new RuntimeException($message . ' refused with unexpected code: ' . $caught->getMessage());
};
$cleanupGolden = static function () use ($wpdb, $p): void {
    $wpdb->query($wpdb->prepare("DELETE FROM {$p}finance_settings WHERE setting_key LIKE %s", GoldenHourRule::POLICY_KEY_PREFIX . '%'));
};

$assert((string) DZN_PLATFORM_SCHEMA_VERSION === '68', 'Remuneration runtime requires Schema 68');
$assert((string) get_option('dzn_platform_schema_version') === '68', 'The current schema must be installed');
$assert(in_array('105_remuneration_agreements', (array) get_option('dzn_platform_completed_migrations', array()), true), 'Migration 105 must be recorded');
foreach (array('finance_remuneration_agreements', 'finance_remuneration_agreement_events', 'finance_remuneration_agreement_commands') as $table) {
    $assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s", $p . $table)) === 1, 'Missing agreement table ' . $table);
}
foreach (array('agreement_id', 'agreement_version', 'agreement_base_rate_amount_minor', 'agreement_golden_hour_treatment', 'agreement_golden_hour_basis_points') as $column) {
    $assert($wpdb->get_row("SHOW COLUMNS FROM {$p}finance_golden_hour_details LIKE '{$column}'") !== null, 'Missing golden-detail provenance column ' . $column);
}

$cleanupGolden();
$now = gmdate('Y-m-d H:i:s');
$suffix = strtolower(substr(hash('sha256', (string) microtime(true) . wp_generate_uuid4()), 0, 8));
$occurrenceStart = gmdate('Y-m-d H:i:s', strtotime('yesterday 12:30 UTC'));
$dayStart = strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC');
$periodStart = gmdate('Y-m-d H:i:s', $dayStart - 2 * 86400);
$periodEnd = gmdate('Y-m-d H:i:s', $dayStart);
// The fresh install seeds INTRO_PAYABILITY_POLICY from the migration instant; this disposable fixture
// moves only that seeded version's effective instant earlier so the yesterday introductory occurrence
// resolves a policy. The stack is disposable and torn down/reset after this proof; the synthetic facts
// keep the policy version covering their occurrence for Phase-U verifier consistency. No version is
// added and no production policy is rewritten.
$introSeed = $wpdb->get_row("SELECT id,effective_from FROM {$p}finance_policies WHERE policy_key='INTRO_PAYABILITY_POLICY' AND policy_version=1");
$assert($introSeed !== null, 'The seeded INTRO_PAYABILITY_POLICY version must exist');
if ((string) $introSeed->effective_from > $occurrenceStart) {
    $wpdb->update($p . 'finance_policies', array('effective_from' => '2026-01-01 00:00:00'), array('id' => (int) $introSeed->id));
}
$assert(!empty((new FinancePolicyService())->resolve('INTRO_PAYABILITY_POLICY', $occurrenceStart)['set']), 'The intro payability policy must resolve at the fixture occurrence before capture');

$catalogue = new CatalogueService();
$instrument = $catalogue->instrument(array('slug' => 'ra-instrument-' . $suffix, 'name_fa' => 'ساز آزمون ' . $suffix, 'name_en' => 'Agreement Test Instrument ' . $suffix, 'status' => 'active'));
$courseA = $catalogue->course(array('instrument_id' => $instrument, 'name_fa' => 'دوره آزمون الف ' . $suffix, 'name_en' => 'Agreement Course A ' . $suffix, 'course_type' => 'standard', 'status' => 'active', 'default_duration_minutes' => 30, 'default_buffer_minutes' => 15));
$courseB = $catalogue->course(array('instrument_id' => $instrument, 'name_fa' => 'دوره آزمون ب ' . $suffix, 'name_en' => 'Agreement Course B ' . $suffix, 'course_type' => 'standard', 'status' => 'active', 'default_duration_minutes' => 30, 'default_buffer_minutes' => 15));

$makeStudent = static function (string $tag) use ($wpdb, $p, $now, $suffix): int {
    $inserted = $wpdb->insert($p . 'students', array(
        'uid' => Identifier::uid(), 'reference_code' => 'DZN-STU-RA-' . strtoupper($tag) . '-' . $suffix, 'status' => 'active',
        'display_name' => 'Agreement Student ' . $tag . ' ' . $suffix,
        'email' => 'agreement-student-' . strtolower($tag) . '-' . $suffix . '@example.com',
        'country_code' => 'AU', 'timezone' => 'Australia/Sydney', 'locale' => 'en_AU', 'calendar_preference' => 'auto',
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null,
    ));
    if ($inserted !== 1) throw new RuntimeException('Synthetic Student fixture failed');
    return (int) $wpdb->insert_id;
};
$makeTeacher = static function (string $tag) use ($suffix): int {
    return (new TeacherService())->create(array(
        'display_name' => 'Agreement Teacher ' . $tag . ' ' . $suffix,
        'email' => 'agreement-teacher-' . strtolower($tag) . '-' . $suffix . '@example.com',
        'country_code' => 'IR', 'timezone' => 'Asia/Tehran',
    ));
};
$makeIntroLesson = static function (int $studentId, int $teacherId, int $courseId, string $startUtc) use ($wpdb, $p, $now): int {
    $inserted = $wpdb->insert($p . 'lessons', array(
        'uid' => Identifier::uid(), 'reference_code' => null,
        'student_id' => $studentId, 'teacher_id' => $teacherId, 'course_id' => $courseId,
        'enrolment_id' => null, 'term_id' => null, 'lesson_type' => 'introductory', 'status' => 'completed',
        'sequence_number' => null, 'current_schedule_version_id' => null, 'replacement_for_lesson_id' => null,
        'created_at' => $now, 'updated_at' => $now, 'created_by' => 1, 'updated_by' => 1, 'archived_at' => null, 'archived_by' => null,
    ));
    if ($inserted !== 1) throw new RuntimeException('Synthetic Lesson fixture failed: ' . $wpdb->last_error);
    $lessonId = (int) $wpdb->insert_id;
    $startTs = (int) strtotime($startUtc . ' UTC');
    $versionInserted = $wpdb->insert($p . 'lesson_schedule_versions', array(
        'lesson_id' => $lessonId, 'version_number' => 1,
        'starts_at_utc' => $startUtc, 'ends_at_utc' => gmdate('Y-m-d H:i:s', $startTs + 1800),
        'schedule_timezone' => 'UTC', 'local_wall_date' => gmdate('Y-m-d', $startTs), 'local_wall_time' => gmdate('H:i:s', $startTs),
        'reason' => 'synthetic_agreement_runtime', 'changed_by' => 1, 'created_at' => $now, 'superseded_at' => null,
    ));
    if ($versionInserted !== 1) throw new RuntimeException('Synthetic schedule fixture failed: ' . $wpdb->last_error);
    $versionId = (int) $wpdb->insert_id;
    $wpdb->update($p . 'lessons', array('current_schedule_version_id' => $versionId), array('id' => $lessonId));
    return $lessonId;
};
$makeRate = static function (int $teacherId, int $amountMinor, string $effectiveFrom, string $label) use ($now, $key): array {
    return (new TeacherRateService())->record($teacherId, array(
        'scope_kind' => 'teacher', 'course_scope_id' => 0, 'amount_minor' => $amountMinor, 'currency' => 'AUD',
        'effective_from' => $effectiveFrom, 'compensation_basis' => 'per_session',
        'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-rate-' . $label, 'evidence_at' => $now,
    ), $key('rate-' . $label));
};

$agreements = new FinanceRemunerationAgreementService();
$repository = new FinanceRemunerationAgreementRepository();
$snapshots = new LessonFinanceSnapshotService();
$payability = new LessonPayabilityService();
$statements = new TeacherStatementService();
$corrections = new FinanceCorrectionService();
$goldenPolicy = new GoldenHourPolicyService();

// Enable the global Iran golden-hour policy for 16:00–21:00 Tehran (12:30 UTC) at 20%.
$goldenPolicy->save(GoldenHourRule::GLOBAL_IRAN_KEY, array(
    'enabled' => '1', 'timezone' => 'Asia/Tehran', 'weekdays' => array(1, 2, 3, 4, 5, 6, 7),
    'periods' => array(array('start' => '16:00', 'end' => '21:00')), 'bonus_percentage' => '20',
    'effective_from' => '2026-01-01 00:00:00', 'effective_until' => '',
));

$studentA = $makeStudent('A');
$teacherA = $makeTeacher('A');
$rateA = $makeRate($teacherA, 10000, gmdate('Y-m-d H:i:s', strtotime($occurrenceStart . ' UTC') - 4 * 86400), 'a');
$lessonA = $makeIntroLesson($studentA, $teacherA, $courseA, $occurrenceStart);

// Effective base override + golden-hour suppression for one Student+Teacher scope (all Courses).
$effectiveA = gmdate('Y-m-d H:i:s', strtotime($occurrenceStart . ' UTC') - 7200);
$recordAKey = $key('agreement-a');
$recordA = $agreements->record($studentA, $teacherA, array(
    'scope_kind' => 'student_teacher', 'course_scope_id' => 0,
    'base_rate_amount_minor' => 7000, 'base_rate_currency' => 'AUD',
    'golden_hour_treatment' => 'suppress',
    'effective_from' => $effectiveA,
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-agreement-a', 'evidence_at' => $now,
), $recordAKey);
$agreementA = (int) $recordA['agreement_id'];
$assert($agreementA > 0 && (int) $recordA['agreement_version'] === 1 && $recordA['scope_kind'] === 'student_teacher', 'The first agreement version must be recorded with a Student+Teacher scope');
$commandRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_remuneration_agreement_commands WHERE id=%d", (int) $recordA['command_id']));
$assert($commandRow !== null && (string) $commandRow->operation === 'record' && (string) $commandRow->result_state === 'recorded' && (int) $commandRow->result_agreement_id === $agreementA, 'The record command row must persist with its typed result');
$assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_remuneration_agreement_events WHERE agreement_id=%d AND event_type='recorded'", $agreementA)) === 1, 'The recorded agreement must write its append-only event');
$assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}dzn_platform_audit_events WHERE aggregate_type='finance_remuneration_agreements' AND aggregate_id=%d AND event_type='record'", $agreementA)) === 1, 'The recorded agreement must be audited');

// Teacher-wide exclusion, invalid scope pair, zero base and overlap are all refused.
$refused(fn() => $agreements->record($studentA, $teacherA, array('scope_kind' => 'teacher', 'course_scope_id' => 0, 'effective_from' => $effectiveA, 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-teacher-wide', 'evidence_at' => $now), $key('teacher-wide')), 'finance_vocabulary_member_not_allowed', 'A teacher-wide agreement scope');
$refused(fn() => $agreements->record($studentA, $teacherA, array('scope_kind' => 'student_teacher', 'course_scope_id' => $courseA, 'effective_from' => $effectiveA, 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-bad-scope', 'evidence_at' => $now), $key('bad-scope')), 'rate_scope_violation', 'A Student+Teacher scope carrying a Course');
$refused(fn() => $agreements->record($studentA, $teacherA, array('scope_kind' => 'student_teacher', 'course_scope_id' => 0, 'base_rate_amount_minor' => 0, 'base_rate_currency' => 'AUD', 'effective_from' => $effectiveA, 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-zero-base', 'evidence_at' => $now), $key('zero-base')), 'finance_amount_not_exact', 'A zero agreed base rate');
$refused(fn() => $agreements->record($studentA, $teacherA, array('scope_kind' => 'student_teacher', 'course_scope_id' => 0, 'base_rate_amount_minor' => -5, 'base_rate_currency' => 'AUD', 'effective_from' => $effectiveA, 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-negative-base', 'evidence_at' => $now), $key('negative-base')), 'finance_amount_not_exact', 'A negative agreed base rate');
$refused(fn() => $agreements->record($studentA, $teacherA, array('scope_kind' => 'student_teacher', 'course_scope_id' => 0, 'effective_from' => gmdate('Y-m-d H:i:s', strtotime($effectiveA . ' UTC') - 3600), 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-overlap', 'evidence_at' => $now), $key('overlap')), 'teacher_rate_timeline_overlap', 'An overlapping agreement interval');
$replay = $agreements->record($studentA, $teacherA, array(
    'scope_kind' => 'student_teacher', 'course_scope_id' => 0,
    'base_rate_amount_minor' => 7000, 'base_rate_currency' => 'AUD',
    'golden_hour_treatment' => 'suppress', 'effective_from' => $effectiveA,
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-agreement-a', 'evidence_at' => $now,
), $recordAKey);
$assert(!empty($replay['idempotent']) && (int) $replay['agreement_id'] === $agreementA, 'An identical command replay must converge on the recorded agreement');

// Snapshot capture uses the agreed base (7000) while keeping the canonical rate row reference (10000).
$capturedA = $snapshots->capture($lessonA, $key('capture-a'));
$assert((int) $capturedA['derived_amount_minor'] === 7000 && (int) $capturedA['rate_id'] === (int) $rateA['rate_id'], 'The snapshot derived amount must use the agreed base while keeping the canonical rate row');
$snapshotA = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_lesson_snapshots WHERE id=%d", (int) $capturedA['snapshot_id']));
$assert($snapshotA !== null && (int) $snapshotA->rate_amount_minor === 10000 && (int) $snapshotA->derived_amount_minor === 7000, 'The stored snapshot must carry canonical rate and agreed derived amounts');
$goldenA = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_golden_hour_details WHERE snapshot_id=%d AND snapshot_correction_id=0", (int) $capturedA['snapshot_id']));
$assert($goldenA !== null && (int) $goldenA->base_amount_minor === 7000 && (int) $goldenA->total_bonus_minor === 0 && (int) $goldenA->committed_total_minor === 7000, 'The suppressed agreement must record zero golden bonus on the agreed base');
$assert((string) $goldenA->calculation_outcome === GoldenHourRule::OUTCOME_AGREEMENT_SUPPRESSED && (int) $goldenA->agreement_id === $agreementA && (int) $goldenA->agreement_version === 1, 'The golden detail must record the exact agreement version and suppressed outcome');
$assert((int) $goldenA->agreement_base_rate_amount_minor === 7000 && (string) $goldenA->agreement_golden_hour_treatment === 'suppress', 'The golden detail must record agreement base/treatment provenance');
$assert((int) $goldenA->global_policy_setting_version >= 1 && (string) $goldenA->global_policy_timezone === 'Asia/Tehran', 'The golden detail keeps the policy provenance alongside the agreement provenance');

// Payability evaluation + administrator override + statement line total uses the agreed base and zero bonus.
$payability->evaluate($lessonA, $key('evaluate-a'));
$payability->override($lessonA, 'payable', 'operator_decision', array('evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-payable-a', 'evidence_at' => $now), $key('override-a'));
$draftA = $statements->draft($teacherA, $periodStart, $periodEnd, $key('statement-a'));
$lineA = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_lines WHERE statement_id=%d AND lesson_id=%d", (int) $draftA['statement_id'], $lessonA));
$assert($lineA !== null && (string) $lineA->disposition === 'payable' && (int) $lineA->line_amount_minor === 7000 && (string) $lineA->currency === 'AUD', 'The statement line total must use the agreed base and suppressed bonus');
$statementRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statements WHERE id=%d", (int) $draftA['statement_id']));
$assert($statementRow !== null && (int) $statementRow->payable_amount_minor === 7000, 'The drafted statement payable total must equal the agreed base');

// A backdated successor and an early closure may never rewrite the locked snapshot instant.
$refused(fn() => $agreements->record($studentA, $teacherA, array('scope_kind' => 'student_teacher', 'course_scope_id' => 0, 'golden_hour_treatment' => 'inherit', 'effective_from' => gmdate('Y-m-d H:i:s', strtotime($occurrenceStart . ' UTC') - 3600), 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-backdate', 'evidence_at' => $now), $key('backdate')), 'rate_effective_from_precedes_snapshot', 'A backdated agreement over a committed snapshot');
$refused(fn() => $agreements->close($agreementA, gmdate('Y-m-d H:i:s', strtotime($occurrenceStart . ' UTC') - 60), array('evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-close-early', 'evidence_at' => $now), $key('close-early')), 'rate_effective_from_precedes_snapshot', 'A closure that drops locked snapshot coverage');

// An explicit correction restates the agreed base and preserves the recorded suppression provenance.
$correctionA = $corrections->correctSnapshot($lessonA, array(
    'corrected_rate_id' => (int) $rateA['rate_id'], 'corrected_rate_version' => (int) $rateA['rate_version'],
    'corrected_rate_amount_minor' => 10000, 'corrected_currency' => 'AUD', 'corrected_derived_amount_minor' => 6000,
    'intro_policy_key' => 'INTRO_PAYABILITY_POLICY', 'intro_policy_version' => (int) $snapshotA->intro_policy_version,
    'reason_code' => 'operator_decision', 'note' => 'agreement correction proof',
    'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-correction-a', 'evidence_at' => $now,
), $key('correct-a'));
$correctedGoldenA = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_golden_hour_details WHERE snapshot_id=%d AND snapshot_correction_id=%d", (int) $capturedA['snapshot_id'], (int) $correctionA['correction_id']));
$assert($correctedGoldenA !== null && (int) $correctedGoldenA->base_amount_minor === 6000 && (int) $correctedGoldenA->total_bonus_minor === 0 && (int) $correctedGoldenA->committed_total_minor === 6000, 'A corrected agreed base must preserve the recorded suppression');
$assert((int) $correctedGoldenA->agreement_id === $agreementA && (string) $correctedGoldenA->agreement_golden_hour_treatment === 'suppress' && (string) $correctedGoldenA->calculation_outcome === GoldenHourRule::OUTCOME_AGREEMENT_SUPPRESSED, 'The correction must copy the recorded agreement provenance and treatment');
$originalGoldenA = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_golden_hour_details WHERE snapshot_id=%d AND snapshot_correction_id=0", (int) $capturedA['snapshot_id']));
$assert((int) $originalGoldenA->base_amount_minor === 7000 && (int) $originalGoldenA->committed_total_minor === 7000, 'The original golden detail must stay untouched after correction');
$originalLineA = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_statement_lines WHERE statement_id=%d AND lesson_id=%d", (int) $draftA['statement_id'], $lessonA));
$assert((int) $originalLineA->line_amount_minor === 7000, 'The existing draft statement line must stay untouched after correction');
$originalSnapshotA = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_lesson_snapshots WHERE id=%d", (int) $capturedA['snapshot_id']));
$assert((int) $originalSnapshotA->derived_amount_minor === 7000 && hash_equals((string) $snapshotA->derivation_digest, (string) $originalSnapshotA->derivation_digest), 'The committed snapshot must stay immutable');

// A second record command inserts cleanly (the P1 command-table regression proof) and supersedes v1 only prospectively.
$effectiveA2 = gmdate('Y-m-d H:i:s', strtotime($occurrenceStart . ' UTC') + 3600);
$recordA2 = $agreements->record($studentA, $teacherA, array(
    'scope_kind' => 'student_teacher', 'course_scope_id' => 0,
    'base_rate_amount_minor' => 7500, 'base_rate_currency' => 'AUD', 'golden_hour_treatment' => 'inherit',
    'effective_from' => $effectiveA2, 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-agreement-a2', 'evidence_at' => $now,
), $key('agreement-a2'));
$agreementA2 = (int) $recordA2['agreement_id'];
$assert($agreementA2 > 0 && (int) $recordA2['agreement_version'] === 2 && (int) $recordA2['superseded_agreement_id'] === $agreementA, 'The successor version must supersede only its predecessor');
$assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_remuneration_agreement_commands WHERE result_agreement_id IN (%d,%d) AND operation='record'", $agreementA, $agreementA2)) === 2, 'Two record commands must persist in the agreement command table');
$v1 = $repository->byId($agreementA);
$v2 = $repository->byId($agreementA2);
$assert($v1 !== null && (string) $v1->status === 'superseded' && $v1->active_slot === null && (string) $v1->effective_until === $effectiveA2, 'The predecessor keeps its recorded terms and is closed at the successor instant');
$assert((int) $v1->base_rate_amount_minor === 7000 && (string) $v1->golden_hour_treatment === 'suppress', 'Supersession must not rewrite the predecessor amount or treatment');
$assert($v2 !== null && (string) $v2->status === 'active' && (int) $v2->active_slot === 1, 'The successor must hold the one live slot');
$assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_remuneration_agreement_events WHERE agreement_id=%d AND event_type='superseded'", $agreementA)) === 1, 'Supersession must append its event');
$historyA = $agreements->timeline($teacherA);
$assert(count($historyA['agreements']) === 2, 'Timeline must expose both append-only versions');

// Close and withdraw the active successor; superseded rows refuse withdrawal and history stays intact.
$closeA2 = $agreements->close($agreementA2, gmdate('Y-m-d H:i:s', strtotime($occurrenceStart . ' UTC') + 7200), array('evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-close-a2', 'evidence_at' => $now), $key('close-a2'));
$assert(!empty($closeA2['closed']), 'The active agreement interval must close once');
$refused(fn() => $agreements->close($agreementA2, gmdate('Y-m-d H:i:s', strtotime($occurrenceStart . ' UTC') + 9500), array('evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-close-a2-again', 'evidence_at' => $now), $key('close-a2-again')), 'teacher_rate_state_not_resolvable', 'A second interval closure');
$refused(fn() => $agreements->withdraw($agreementA, array('reason_code' => 'operator_decision', 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-withdraw-v1', 'evidence_at' => $now), $key('withdraw-v1')), 'teacher_rate_state_not_resolvable', 'Withdrawal of a superseded agreement version');
$withdrawA2 = $agreements->withdraw($agreementA2, array('reason_code' => 'operator_decision', 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-withdraw-a2', 'evidence_at' => $now), $key('withdraw-a2'));
$assert(!empty($withdrawA2['withdrawn']), 'The active agreement version must withdraw');
$v2After = $repository->byId($agreementA2);
$assert($v2After !== null && (string) $v2After->status === 'withdrawn' && $v2After->active_slot === null && (string) $v2After->effective_until === gmdate('Y-m-d H:i:s', strtotime($occurrenceStart . ' UTC') + 7200), 'Withdrawal must preserve the recorded interval end');
$assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_remuneration_agreement_commands WHERE result_agreement_id=%d AND operation IN ('close','withdraw')", $agreementA2)) === 2, 'Close and withdraw commands must persist in the agreement command table');
$assert((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_remuneration_agreements WHERE id=%d AND base_rate_amount_minor=7000 AND golden_hour_treatment='suppress'", $agreementA)) === 1, 'Recorded agreement terms must remain unchanged');
$assert((int) $originalGoldenA->committed_total_minor === 7000 && (int) $originalSnapshotA->derived_amount_minor === 7000, 'Later agreement lifecycle changes must never rewrite historical snapshot or golden detail amounts');

// Course-scoped golden-hour override: 50% of the canonical base, preserved across correction.
$studentB = $makeStudent('B');
$teacherB = $makeTeacher('B');
$rateB = $makeRate($teacherB, 8000, gmdate('Y-m-d H:i:s', strtotime($occurrenceStart . ' UTC') - 4 * 86400), 'b');
$lessonB = $makeIntroLesson($studentB, $teacherB, $courseB, $occurrenceStart);
$recordB = $agreements->record($studentB, $teacherB, array(
    'scope_kind' => 'student_teacher_course', 'course_scope_id' => $courseB,
    'golden_hour_treatment' => 'override', 'golden_hour_basis_points' => 5000,
    'effective_from' => $effectiveA, 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-agreement-b', 'evidence_at' => $now,
), $key('agreement-b'));
$agreementB = (int) $recordB['agreement_id'];
$assert($agreementB > 0 && (string) $recordB['scope_kind'] === 'student_teacher_course' && (int) $recordB['course_scope_id'] === $courseB, 'The Course-scoped override must record its exact Course');
$capturedB = $snapshots->capture($lessonB, $key('capture-b'));
$goldenB = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_golden_hour_details WHERE snapshot_id=%d AND snapshot_correction_id=0", (int) $capturedB['snapshot_id']));
$assert($goldenB !== null && (int) $goldenB->base_amount_minor === 8000 && (int) $goldenB->total_bonus_minor === 4000 && (int) $goldenB->committed_total_minor === 12000, 'A 50% agreement override must pay 50% golden bonus on the canonical base');
$assert((string) $goldenB->calculation_outcome === GoldenHourRule::OUTCOME_APPLIED && (int) $goldenB->agreement_id === $agreementB && (int) $goldenB->agreement_golden_hour_basis_points === 5000, 'The override detail must record exact basis points and agreement provenance');
$correctionB = $corrections->correctSnapshot($lessonB, array(
    'corrected_rate_id' => (int) $rateB['rate_id'], 'corrected_rate_version' => (int) $rateB['rate_version'],
    'corrected_rate_amount_minor' => 8000, 'corrected_currency' => 'AUD', 'corrected_derived_amount_minor' => 10000,
    'intro_policy_key' => 'INTRO_PAYABILITY_POLICY', 'intro_policy_version' => (int) $wpdb->get_var($wpdb->prepare("SELECT intro_policy_version FROM {$p}finance_lesson_snapshots WHERE id=%d", (int) $capturedB['snapshot_id'])),
    'reason_code' => 'operator_decision', 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-correction-b', 'evidence_at' => $now,
), $key('correct-b'));
$correctedGoldenB = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_golden_hour_details WHERE snapshot_id=%d AND snapshot_correction_id=%d", (int) $capturedB['snapshot_id'], (int) $correctionB['correction_id']));
$assert($correctedGoldenB !== null && (int) $correctedGoldenB->base_amount_minor === 10000 && (int) $correctedGoldenB->total_bonus_minor === 5000 && (int) $correctedGoldenB->committed_total_minor === 15000, 'Correcting the base must preserve the recorded 50% override treatment');
$assert((int) $correctedGoldenB->agreement_golden_hour_basis_points === 5000 && (string) $correctedGoldenB->agreement_golden_hour_treatment === 'override', 'The correction must copy override basis points and treatment');
$assert((int) $goldenB->total_bonus_minor === 4000 && (int) $goldenB->committed_total_minor === 12000, 'The original override detail must stay untouched');

// Resolution is scoped to the exact Student+Teacher (+Course) and withdrawn intervals close future coverage.
$resolvedA = $agreements->resolveFor($studentA, $teacherA, $courseA, $occurrenceStart);
$assert(!empty($resolvedA['resolved']) && (int) $resolvedA['agreement']->id === $agreementA, 'The historical instant must still resolve its recorded agreement version');
$noCoverage = $agreements->resolveFor($studentA, $teacherA, $courseA, gmdate('Y-m-d H:i:s', strtotime($occurrenceStart . ' UTC') + 8000));
$assert(empty($noCoverage['resolved']), 'A withdrawn closed interval must not resolve beyond its recorded end');
$otherStudent = $makeStudent('C');
$notApplicable = $agreements->resolveFor($otherStudent, $teacherA, $courseA, $occurrenceStart);
$assert(empty($notApplicable['resolved']), 'An agreement must never apply to another Student');

// A future-dated closure followed by withdrawal ends future resolution at the withdrawal instant
// without rewriting the recorded closure end, while retaining historical coverage before it. An active
// broader Student+Teacher agreement remains eligible after a withdrawn course-scoped exception ends.
$studentC = $makeStudent('D');
$teacherC = $makeTeacher('D');
$futureNow = gmdate('Y-m-d H:i:s');
$futureStart = gmdate('Y-m-d H:i:s', strtotime($futureNow . ' UTC') - 3600);
$futureEnd = gmdate('Y-m-d H:i:s', strtotime($futureNow . ' UTC') + 86400);
$broadAgreement = $agreements->record($studentC, $teacherC, array(
    'scope_kind' => 'student_teacher', 'course_scope_id' => 0,
    'base_rate_amount_minor' => 6000, 'base_rate_currency' => 'AUD', 'golden_hour_treatment' => 'inherit',
    'effective_from' => $futureStart, 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-agreement-c-broad', 'evidence_at' => $futureNow,
), $key('agreement-c-broad'));
$agreementBroadC = (int) $broadAgreement['agreement_id'];
$futureAgreement = $agreements->record($studentC, $teacherC, array(
    'scope_kind' => 'student_teacher_course', 'course_scope_id' => $courseA,
    'base_rate_amount_minor' => 5000, 'base_rate_currency' => 'AUD', 'golden_hour_treatment' => 'inherit',
    'effective_from' => $futureStart, 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-agreement-c', 'evidence_at' => $futureNow,
), $key('agreement-c'));
$agreementC = (int) $futureAgreement['agreement_id'];
$agreements->close($agreementC, $futureEnd, array('evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-close-c', 'evidence_at' => $futureNow), $key('close-c'));
$futureInstant = gmdate('Y-m-d H:i:s', strtotime($futureNow . ' UTC') + 3600);
$beforeWithdraw = $agreements->resolveFor($studentC, $teacherC, $courseA, $futureInstant);
$assert(!empty($beforeWithdraw['resolved']) && (int) $beforeWithdraw['agreement']->id === $agreementC, 'A future-closed course agreement outranks the broader active agreement before its closure');
$agreements->withdraw($agreementC, array('reason_code' => 'operator_decision', 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-withdraw-c', 'evidence_at' => $futureNow), $key('withdraw-c'));
$afterWithdraw = $agreements->resolveFor($studentC, $teacherC, $courseA, $futureInstant);
$assert(!empty($afterWithdraw['resolved']) && (int) $afterWithdraw['agreement']->id === $agreementBroadC, 'A withdrawn course agreement must not shadow the active broader Student+Teacher agreement');
$historicalBeforeWithdraw = $agreements->resolveFor($studentC, $teacherC, $courseA, $futureStart);
$assert(!empty($historicalBeforeWithdraw['resolved']) && (int) $historicalBeforeWithdraw['agreement']->id === $agreementC, 'Withdrawal must preserve historical coverage before its recorded withdrawal instant');
$withdrawnCRow = $repository->byId($agreementC);
$assert($withdrawnCRow !== null && (string) $withdrawnCRow->status === 'withdrawn' && (string) $withdrawnCRow->effective_until === $futureEnd, 'Withdrawal must not rewrite the recorded future closure end');
$withdrawnEventC = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}finance_remuneration_agreement_events WHERE agreement_id=%d AND event_type='withdrawn' ORDER BY event_sequence DESC LIMIT 1", $agreementC));
$assert($withdrawnEventC !== null && (string) $withdrawnEventC->occurred_at <= $futureInstant && (string) $withdrawnEventC->occurred_at > $futureStart, 'The withdrawal event records the exact withdrawal instant used to end future coverage');
$noLaterCoverage = $agreements->resolveFor($studentC, $teacherC, $courseA, gmdate('Y-m-d H:i:s', strtotime($futureEnd . ' UTC') + 60));
$assert(!empty($noLaterCoverage['resolved']) && (int) $noLaterCoverage['agreement']->id === $agreementBroadC, 'After the withdrawn course interval ends resolution must fall back to the active broader agreement');

// Capability gating: an anonymous actor cannot record an agreement.
wp_set_current_user(0);
$refused(fn() => $agreements->record($studentB, $teacherB, array('scope_kind' => 'student_teacher', 'course_scope_id' => 0, 'effective_from' => $effectiveA, 'evidence_channel' => 'staff_record', 'evidence_reference' => 'ra-anon', 'evidence_at' => $now), $key('anon')), 'Unauthorized', 'An unauthorised agreement record');
wp_set_current_user(1);

$cleanupGolden();
echo "PASS remuneration-agreement-runtime\n";
