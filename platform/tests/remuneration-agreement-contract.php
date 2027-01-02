<?php
/**
 * Source contract for ORP-FIN-016 / ORP-REM-058 effective-dated Student+Teacher (+Course)
 * remuneration agreements and golden-hour exceptions.
 *
 * It proves Schema 68 / migration 105, the Student+Teacher scope-only authority, append-only
 * effective-dated history, capability gating, replay/audit evidence, snapshot/golden-hour/correction
 * integration with historical immutability, the administrator form, and preservation of the active
 * DZN-BCP-001 emergency suspension guards.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$plugin = $read('delnavazan-platform.php');
$migration = $read('src/Core/Infrastructure/Migration/Migrator.php');
$rule = $read('src/Core/Application/Finance/FinanceRule.php');
$service = $read('src/Core/Application/Finance/FinanceRemunerationAgreementService.php');
$repository = $read('src/Core/Infrastructure/Repository/FinanceRemunerationAgreementRepository.php');
$integrity = $read('src/Core/Application/Finance/Integrity/FinanceRemunerationAgreementIntegrity.php');
$goldenRule = $read('src/Core/Application/Finance/GoldenHourRule.php');
$golden = $read('src/Core/Application/Finance/GoldenHourPayService.php');
$snapshot = $read('src/Core/Application/Finance/LessonFinanceSnapshotService.php');
$correction = $read('src/Core/Application/Finance/FinanceCorrectionService.php');
$settings = $read('src/Core/Application/Finance/FinanceSettingsService.php');
$admin = $read('src/Admin/Controller/FinanceAdminController.php');
$readService = $read('src/Core/Application/Finance/Read/FinanceAdminReadService.php');
$planner = $read('tests/../src/Core/Application/TeacherDeliveryConfirmationService.php');
$fail = array();
$assert = static function (bool $condition, string $message) use (&$fail): void { if (!$condition) $fail[] = $message; };
$contains = static function (string $source, array $needles, string $message) use (&$fail): void {
    foreach ($needles as $needle) if (!str_contains($source, $needle)) { $fail[] = $message . ': missing ' . $needle; return; }
};

$assert(str_contains($plugin, "DZN_PLATFORM_SCHEMA_VERSION', '68'"), 'Schema 68 must be published.');
$contains($migration, array(
    "'105_remuneration_agreements'", 'install_remuneration_agreements', 'verify_remuneration_agreements_schema',
    'finance_remuneration_agreements', 'finance_remuneration_agreement_events', 'finance_remuneration_agreement_commands',
    'agreement_scope_slot', 'result_agreement_id', 'agreement_golden_hour_treatment', 'agreement_golden_hour_basis_points',
), 'Migration 105 must create the agreement tables and additive golden-detail provenance.');
$assert(str_contains($migration, "in_array( '105_remuneration_agreements', \$completed, true )"), 'Fast-path schema verification must require the 105 marker.');
$assert(str_contains($migration, "\$required[] = '105_remuneration_agreements';"), 'Migration 105 must be in the required verification ledger.');
$assert(str_contains($migration, "if(!in_array('105_remuneration_agreements',\$done,true))"), 'Migration 105 must be scheduled in the migration ledger.');
$assert(str_contains($migration, 'if($table!==\'finance_remuneration_agreements\'&&$wpdb->get_row("SHOW COLUMNS FROM {$physical} LIKE \'updated_at\'"))'), 'Agreement events and commands must remain immutable.');
$assert(str_contains($migration, 'scope_kind NOT IN (\'student_teacher\',\'student_teacher_course\')'), 'Verifier must reject a teacher-wide agreement row.');
$assert(str_contains($migration, 'dbDelta(self::dbdelta_sql($sql))'), 'Migration 105 must use the repository dbDelta normaliser.');
$assert(!str_contains($migration, 'finance_remuneration_agreement_commands (id bigint unsigned NOT NULL AUTO_INCREMENT,uid '), 'The agreement command table must match the peer command shape without a uid column.');
$assert(str_contains($service, "if(\$baseAmount===null||\$baseAmount<1)throw new FinanceRefusalException('finance_amount_not_exact'"), 'An agreed base rate must be a positive exact amount.');
$assert(str_contains($integrity, '(int)$amount<1'), 'Integrity must reject a zero or negative agreed base rate.');
$assert(str_contains($readService, "function activeStudents(") && str_contains($readService, "\$this->requireAny(array('dzn_view_finance_authority','dzn_manage_teacher_rates'));"), 'The Student selector must require finance view or teacher-rate authority only.');

$contains($rule, array(
    "REMUNERATION_AGREEMENT_SCOPE_KINDS=array('student_teacher','student_teacher_course')",
    "GOLDEN_HOUR_TREATMENTS=array('inherit','suppress','override')",
    'REMUNERATION_AGREEMENT_STATES=', 'REMUNERATION_AGREEMENT_EVENT_TYPES=',
    'function remunerationScopeValid(', "'finance_remuneration_agreements','finance_remuneration_agreement_events','finance_remuneration_agreement_commands'",
    "'finance_remuneration_agreement_commands'=>array('result_agreement_id')",
    "'record'=>array('result_agreement_id')", "'close'=>array('result_agreement_id')", "'withdraw'=>array('result_agreement_id')",
), 'FinanceRule must declare the Student-scoped vocabularies, tables and typed command results.');

$contains($integrity, array(
    'function validate(', 'function timeline(', 'function covers(', '$withdrawnAt=null',
    'rate_scope_violation', 'student_id', 'teacher_id', 'teacher_rate_timeline_overlap',
), 'Agreement integrity must validate Student+Teacher scope, intervals and half-open coverage.');
$assert(str_contains($service, 'withdrawnAt((int)$row->id)') && str_contains($repository, 'function withdrawnAt(') && str_contains($repository, 'manyChecked('), 'Withdrawal must end future resolution at the recorded withdrawal instant with a decisive read and without rewriting the closure.');
$assert(str_contains($service, '$eligible=array();') && strpos($service, '$eligible=array();') < strpos($service, '$winning=$course!==array()?$course:$student;'), 'Withdrawal eligibility must be resolved before course/Student specificity selection.');
$runScript = $read('runtime/bin/run-finance-runtime.sh');
$assert(str_contains($runScript, 'DZN_REMUNERATION_AGREEMENT_RUNTIME_TEST=agreement') && str_contains($runScript, 'remuneration-agreement-runtime.php'), 'The Finance runtime job must execute the remuneration-agreement runtime fixture.');
$assert(str_contains($integrity, "remunerationScopeValid(\$scope,\$courseId)"), 'Agreement integrity must use the Student-scoped scope rule.');

$contains($service, array(
    "private const CAPABILITY='dzn_manage_teacher_rates'",
    'public function record(', 'public function close(', 'public function withdraw(', 'public function resolveFor(', 'public function timeline(',
    'FinanceSupport::requireCapability(self::CAPABILITY)', 'FinanceSupport::lockTeacherRoot($teacherId,$actor)',
    'finance_remuneration_agreement_commands', 'FinanceSupport::runCommand(', 'FinanceSupport::assertReplayState(',
    'FinanceSupport::assertReplayResultShape(', 'FinanceSupport::replayResultRow(', 'FinanceSupport::assertReplayPayload(',
    'FinanceRemunerationAgreementIntegrity::validate(', 'FinanceRemunerationAgreementIntegrity::timeline(',
    "FinanceRefusalException('rate_effective_from_precedes_snapshot'", 'lockedSnapshots(', 'FinanceRule::utc($effectiveFrom)',
    "FinanceRule::REMUNERATION_AGREEMENT_SCOPE_KINDS", 'FinanceRule::remunerationScopeValid(',
    "insertEvent(\$agreementId,1,'recorded'", "'closed'", "'superseded'", "'withdrawn'",
    "FinanceSupport::audit('finance_remuneration_agreements'", 'FinanceSupport::evidence($input)',
    'FinanceRule::member($treatment,FinanceRule::GOLDEN_HOUR_TREATMENTS)',
    "throw new FinanceRefusalException('rate_scope_violation'",
), 'Agreement authority must be capability-gated, Student-scoped, evidence-backed, audited and replay-safe.');
$assert(str_contains($service, 'if($scopeKind===\'student_teacher\'||(int)$snapshot->course_id===$courseScopeId)') && str_contains($service, 'snapshot_instant_utc<$effectiveFrom'), 'Backdating over a locked Student snapshot must be refused.');
$assert(str_contains($service, 'if($studentId<1||$teacherId<1)') && str_contains($service, "'student_id'=>\$studentId,'teacher_id'=>\$teacherId"), 'Every resolution and write names both a real Student and a Teacher.');

$assert(str_contains($repository, 'finance_remuneration_agreements') && str_contains($repository, 'finance_remuneration_agreement_events') && str_contains($repository, 'finance_remuneration_agreement_commands'), 'Repository must own the three agreement tables.');
$assert(str_contains($repository, 'closeInterval(') && str_contains($repository, 'moveStatus(') && str_contains($repository, '$table=$this->declared('), 'Only the declared one-way closure/status statements may mutate an agreement row.');
$assert(!str_contains($repository, 'function delete') && !str_contains($repository, 'DELETE FROM') && !str_contains($repository, 'TRUNCATE'), 'Agreement history may never be deleted or truncated.');
$assert(!str_contains($repository, 'UPDATE {$this->p}finance_remuneration_agreement_events') && !str_contains($repository, 'UPDATE {$this->p}finance_remuneration_agreement_commands'), 'Agreement events and commands are append-only.');

$assert(str_contains($goldenRule, "OUTCOME_AGREEMENT_SUPPRESSED = 'agreement_suppressed'"), 'Golden-hour rule must declare the agreement-suppressed outcome.');
$contains($golden, array(
    'FinanceRemunerationAgreementService', 'resolveAgreement(', 'agreement_golden_hour_treatment', 'agreement_golden_hour_basis_points',
    'agreement_base_rate_amount_minor', 'agreement_version', "treatment === 'suppress'", "treatment === 'override'",
    'OUTCOME_AGREEMENT_SUPPRESSED', 'recordedCalculation', 'correctBase',
), 'Golden-hour pay must resolve the exact agreement, store provenance and honour recorded treatment on correction.');
$assert(str_contains($golden, "'agreement_id' => \$baseData['agreement_id'] ?? null") && str_contains($golden, "'agreement_golden_hour_treatment' => \$baseData['agreement_golden_hour_treatment'] ?? null"), 'A golden-hour correction must copy the recorded agreement provenance and treatment.');
$assert(!str_contains($golden, 'UPDATE ') && !str_contains($golden, 'INSERT INTO'), 'Golden-hour pay must stay append-only with no raw mutation SQL.');

$contains($snapshot, array(
    'FinanceRemunerationAgreementService', 'resolveFor((int)$context[\'student_id\'],(int)$context[\'teacher_id\'],(int)$context[\'course_id\'],$instant,true)',
    'base_rate_amount_minor', 'currency_mismatch_for_statement', 'captureForSnapshot(', '$agreement',
), 'Snapshot capture must resolve and apply the agreed base rate and pass the exact agreement to golden-hour capture.');
$assert(str_contains($snapshot, '$derivedAmount=(int)$agreement->base_rate_amount_minor') && str_contains($snapshot, "'rate_id'=>(int)\$rate->id"), 'Agreed base rate must restate the derived amount while keeping the canonical rate row reference.');
$assert(str_contains($correction, 'correctBase') && str_contains($correction, 'statement_supersession_required') && str_contains($correction, 'statement_reversal_required'), 'Corrections must preserve issued/paid statement guards and appended golden detail versions.');

$contains($settings, array(
    'function saveRemunerationAgreement(', 'function closeRemunerationAgreement(', 'function withdrawRemunerationAgreement(',
    'FinanceRemunerationAgreementService', 'PricingMoney::toMinor($baseText, self::TEACHER_CURRENCY)',
    'GoldenHourRule::percentageToBasisPoints($percentage)', 'MANAGE_TEACHER_RATE_CAPABILITY',
), 'Finance settings service must convert the administrator form and reuse the agreement authority.');
$contains($admin, array(
    "save_remuneration_agreement", "close_remuneration_agreement", "withdraw_remuneration_agreement",
    "renderRemunerationAgreements", "remuneration-agreements", "agreement_evidence_reference",
    "FinanceSettingsService::MANAGE_TEACHER_RATE_CAPABILITY", "saveRemunerationAgreement(",
    "closeRemunerationAgreement(", "withdrawRemunerationAgreement(", "AdminCommandInput::key(",
    "remuneration_agreement_saved", "remuneration_agreement_closed", "remuneration_agreement_withdrawn",
    "Student–Teacher remuneration agreements", "a teacher-wide exclusion is never allowed",
), 'Finance Settings must expose the agreement form, history and close/withdraw actions.');
$assert(str_contains($admin, "Student–Teacher remuneration agreements") && !str_contains($admin, 'golden_timezone'), 'The agreement form must keep the no-request-timezone rule.');
$assert(str_contains($readService, 'function activeStudents(') && str_contains($readService, "FROM {\$this->p}students WHERE archived_at IS NULL"), 'The administrator form must list live Students through the finance read service.');

// Active DZN-BCP-001 emergency suspension protections must stay intact; the agreement authority
// never bypasses them and never authorizes financial capture/completion of protected occurrences.
foreach (array(
    'src/Core/Application/EmergencySuspensionPolicy.php' => array("OPTION = 'dzn_bcp_001_suspension'", 'function occurrenceSuspended('),
    'src/Core/Application/EmergencySuspensionService.php' => array('class EmergencySuspensionService', 'function occurrenceSuspended('),
    'src/Core/Application/TeacherDeliveryConfirmationService.php' => array('EmergencySuspensionService::occurrenceSuspended(', 'lesson_suspended_under_bcp_001'),
    'src/Core/Application/CanonicalLessonCompletionPolicy.php' => array('EmergencySuspensionService::occurrenceSuspended(', 'bcp_suspension_active'),
    'src/Core/Application/CanonicalAttendanceSettlementService.php' => array('EmergencySuspensionService::occurrenceSuspended(', 'lesson_suspended_under_bcp_001'),
    'src/Core/Application/AdminAttendanceConfirmationService.php' => array('EmergencySuspensionService::occurrenceSuspended(', 'lesson_suspended_under_bcp_001'),
    'src/Core/Application/PostIntroPreparationService.php' => array('EmergencySuspensionService::occurrenceSuspended(', 'intro_suspended_under_bcp_001'),
) as $path => $needles) {
    $source = $read($path);
    foreach ($needles as $needle) $assert(str_contains($source, $needle), 'Active BCP-001 suspension guard must remain in ' . $path . ': ' . $needle);
}
foreach (array($service, $snapshot, $golden) as $source) {
    $assert(!str_contains($source, 'EmergencySuspensionService::start(') && !str_contains($source, 'EmergencySuspensionService::reopen('), 'The remuneration authority must never change or bypass the emergency suspension state.');
}

// Reviewed purge classification and append-only golden-detail columns.
$purge = $read('../deployment/qa/purge-test-data-tables.php');
foreach (array('finance_remuneration_agreement_commands', 'finance_remuneration_agreement_events', 'finance_remuneration_agreements') as $table) {
    $assert(str_contains($purge, "'" . $table . "'"), 'Purge classification must cover ' . $table);
}

if ($fail !== array()) {
    fwrite(STDERR, "Remuneration agreement contract failures:\n - " . implode("\n - ", $fail) . "\n");
    exit(1);
}
echo "PASS remuneration-agreement-contract\n";
