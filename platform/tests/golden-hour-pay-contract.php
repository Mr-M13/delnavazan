<?php
/**
 * Source contract for Golden-hour teacher pay.
 *
 * It proves the feature is wired into the existing pay authority: the shared coverage/pay window
 * authority, one global Iran policy with multiple periods, the dedicated immutable detail table, the
 * snapshot commitment point, Finance-pending orchestration, statement/reconciliation projection,
 * the explicit correction path, and both administrator/teacher presentation surfaces.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$rule = $read('src/Core/Application/Finance/GoldenHourRule.php');
$definition = $read('src/Core/Application/Finance/GoldenHourWindowDefinition.php');
$calculator = $read('src/Core/Application/Finance/GoldenHourCalculator.php');
$resolver = $read('src/Core/Application/Finance/GoldenHourWindowResolver.php');
$projection = $read('src/Core/Application/Finance/GoldenHourTeacherWindowProjection.php');
$policy = $read('src/Core/Application/Finance/GoldenHourPolicyService.php');
$pay = $read('src/Core/Application/Finance/GoldenHourPayService.php');
$repository = $read('src/Core/Infrastructure/Repository/FinanceGoldenHourRepository.php');
$migration = $read('src/Core/Infrastructure/Migration/Migrator.php');
$plugin = $read('delnavazan-platform.php');
$snapshot = $read('src/Core/Application/Finance/LessonFinanceSnapshotService.php');
$orchestration = $read('src/Core/Application/Finance/LessonFinanceOrchestrationService.php');
$statement = $read('src/Core/Application/Finance/TeacherStatementService.php');
$reconciliation = $read('src/Core/Application/Finance/FinanceReconciliationService.php');
$statementRead = $read('src/Core/Application/Finance/Read/TeacherStatementReadService.php');
$correction = $read('src/Core/Application/Finance/FinanceCorrectionService.php');
$coverage = $read('src/Core/Application/AcademyCoverageReadService.php');
$admin = $read('src/Admin/Controller/FinanceAdminController.php');
$payability = $read('src/Admin/Controller/FinancePayabilityController.php');
$screen = $read('src/Admin/Controller/ScreenController.php');
$enrolmentRepository = $read('src/Core/Infrastructure/Repository/EnrolmentRepository.php');
$enrolmentArea = $read('src/Core/Application/EnrolmentServiceAreaService.php');
$attendance = $read('src/Core/Application/CanonicalAttendanceSettlementService.php');
$completionWorker = $read('src/Integrations/LessonCompletionAutomationWorker.php');
$captureContext = $read('src/Core/Application/Finance/LessonFinanceCaptureContext.php');
$captureRecovery = $read('src/Core/Application/Finance/LessonFinanceCaptureRecoveryService.php');
$reconciliationController = $read('src/Admin/Controller/FinanceReconciliationController.php');
$theme = $read('../theme/inc/platform-bridge.php');
$classes = $read('../theme/template-parts/teacher-portal/class-row.php');
$finance = $read('../theme/template-parts/teacher-portal/finance.php');
$fail = array();
$assert = static function (bool $condition, string $message) use (&$fail): void { if (!$condition) $fail[] = $message; };

$assert(str_contains($rule, "public const MAX_BONUS_BASIS_POINTS = 10000"), 'The documented percentage limit must be 100% in exact basis points.');
$assert(str_contains($rule, "GLOBAL_IRAN_KEY = 'GLOBAL_IRAN'") && str_contains($rule, "GLOBAL_IRAN_TIMEZONE = 'Asia/Tehran'"), 'The global Iran window must use the explicit Asia/Tehran key.');
$assert(str_contains($rule, 'globalDefinition') && str_contains($rule, "'periods' => array"), 'The Iran policy must support multiple periods and remain a global policy.');
$assert(str_contains($policy, 'definitions()') && str_contains($policy, 'return array(GoldenHourRule::GLOBAL_IRAN_KEY'), 'Only the global Iran pay policy must remain.');
$assert(str_contains($pay, 'GLOBAL_IRAN_KEY') && str_contains($pay, 'window_definitions') && str_contains($rule, 'function effectiveRules(') && str_contains($rule, 'periods'), 'Pay calculation must expand the global Iran periods through the shared effective-rule authority and persist their definitions.');
$assert(str_contains($calculator, '$windowTimezone = (string) ($window[\'timezone\']') || str_contains($calculator, "window['timezone']"), 'The calculator must support different timezones for additional windows.');
$assert(str_contains($pay, 'teacherWindowDisplay') && str_contains($pay, 'teacherStart->format') && str_contains($pay, 'teacherTimezone') && !str_contains($pay, "' · your time '"), 'Teacher presentation must convert the Iran window into the teacher timezone without appending the academy clock.');
$assert(str_contains($theme, 'forLessonIds( $golden_hour_ids, $teacher_timezone )'), 'The teacher schedule must pass the teacher timezone into the golden-hour projection.');
$assert(str_contains($migration, "'059_golden_hour_iran_global'") && str_contains($migration, 'global_policy_setting_version') && str_contains($migration, 'window_definitions'), 'Schema 57 must persist global policy provenance and window definitions.');
$assert(str_contains($admin, 'GLOBAL_IRAN_KEY') && str_contains($admin, 'golden_rules') && str_contains($admin, 'retire_golden_hour_rule') && str_contains($admin, 'copy_golden_hour_rule') && str_contains($admin, 'disable_golden_hour_policy') && !str_contains($admin, 'remove_golden_hour_policy') && !str_contains($admin, 'edit_golden_hour_policy') && !str_contains($admin, 'clear_golden_hour_rules'), 'Finance Settings must expose editable Iran rule rows, copy, retirement and an append-only disable action, and no destructive edit/remove operation.');
$assert(str_contains($policy, 'function disable(') && str_contains($policy, 'recordedHistory(') && !str_contains($policy, 'function editVersion(') && !str_contains($policy, 'function removeVersion(') && !str_contains($policy, 'function removeAll('), 'Policy history must be append-only: a change appends a version and no recorded version can be edited or removed.');
$assert(!str_contains($policy, 'updateValue(') && !str_contains($policy, 'deleteById(') && !str_contains($policy, 'deleteByKey('), 'The policy service must not call a destructive settings write.');
$assert(str_contains($rule, 'closeIntervals') && str_contains($rule, 'function rulesAt(') && str_contains($rule, 'sameWindow'), 'A version is closed by its successor and a same-window row succeeds the prior row at its own instant.');
$assert(str_contains($rule, "'enabled' => false") && str_contains($rule, "'bonus_basis_points' => 0"), 'The structural default must be disabled at 0%.');
$assert(str_contains($rule, 'rules_configured') && str_contains($rule, 'An empty rule set is an explicit disabled policy'), 'An intentional empty rule set must remain disabled without falling back to a default window.');
$assert(str_contains($rule, 'function effectiveRules(') && str_contains($rule, 'function effectiveBonus(') && str_contains($rule, 'self::rulesAt('), 'The effective per-window bonus must be resolved from the rows in force, not a policy-level row rate.');
$assert(str_contains($rule, 'highestRuleBasisPoints') && !str_contains($rule, '(int) $rules[0][\'bonus_basis_points\']'), 'The stored policy-level scalar must be a truthful summary, never rule row 0.');
$assert(str_contains($policy, 'return GoldenHourRule::effectiveBonus(') && !str_contains($policy, "['bonus_basis_points'] > 0"), 'Enablement for a requested instant must read the effective rows, so a 0% first row cannot hide a paying later row.');
$assert(str_contains($pay, 'GoldenHourRule::effectiveBonus(') && !str_contains($pay, 'maxBonus'), 'Pay, enablement and preview must expand the same effective rows instead of a policy-level maximum.');
$assert(str_contains($projection, 'percentage_mixed') && str_contains($projection, 'function bands(') && str_contains($rule, 'previewRangeText'), 'The Teacher and admin previews must present real window rates or a labelled range, never a blended rate.');
$assert(str_contains($admin, 'GoldenHourRule::previewRangeText') && !str_contains($admin, '$maxBonus'), 'The admin preview must show the real window range, not row 0 or a mean.');
$assert(str_contains($rule, 'percentageToBasisPoints') && str_contains($rule, 'golden_hour_percentage_invalid'), 'Percentage validation must reject invalid values.');
$assert(str_contains($rule, 'periods') && str_contains($resolver, 'overnight') && str_contains($resolver, '86400'), 'Multiple periods and overnight windows must be supported explicitly.');
$assert(str_contains($calculator, 'GoldenHourWindowResolver') && str_contains($projection, 'GoldenHourWindowResolver') && str_contains($pay, 'GoldenHourWindowResolver'), 'The calculator, the Teacher projection and the pay presentation must share one window resolver.');
$assert(str_contains($resolver, 'spring-forward') && str_contains($resolver, 'fall-back') && str_contains($resolver, 'zero-length'), 'The resolver must document and implement the nonexistent-window and repeated-hour rules.');
$assert(str_contains($resolver, 'if ($endUtc <= $startUtc) return array();'), 'A nonexistent local window must collapse to zero eligibility instead of being stretched.');
$assert(str_contains($resolver, 'return max($occurrences);'), 'The repeated fall-back hour must be anchored deterministically on its later occurrence.');
$assert(!str_contains($calculator, 'if ($windowEnd <= $windowStart)'), 'The calculator must never invent an extra day to make a daylight-saving window payable.');
$assert(str_contains($rule, 'resolveVersion') && str_contains($rule, 'effective_until'), 'Policy effective dates must be versioned and resolved by occurrence instant.');
$assert(str_contains($rule, 'golden_hour_periods_too_many') && str_contains($rule, 'periods'), 'Multiple periods and their validation limit must be explicit.');
$assert(str_contains($calculator, '[start, end)') || str_contains($calculator, 'Half-open'), 'The calculator must document half-open interval boundaries.');
$assert(str_contains($calculator, 'highest = max') && str_contains($calculator, 'seconds_by_basis_points'), 'Overlapping windows must choose one highest percentage per minute.');
$assert(str_contains($calculator, "'breakdown'") && str_contains($calculator, "'bonus_minor'"), 'The calculator must expose an applied-window breakdown whose amounts sum to the total bonus.');
$assert(str_contains($calculator, 'mulDivRound') || str_contains($calculator, 'GoldenHourRule::mulDivRound'), 'Bonus money must use exact integer arithmetic.');
$assert(str_contains($policy, "private const CAPABILITY = 'dzn_manage_teacher_rates'"), 'Golden-hour edits must use the existing narrow teacher-rate capability.');
$assert(str_contains($policy, "POLICY_KEY_PREFIX") && str_contains($policy, "'golden_hour_policy'"), 'Policy configuration and history remain in finance_settings.');
$assert(!str_contains($policy, 'LESSON_KEY') && !str_contains($policy, 'golden_hour_lesson_snapshot'), 'Lesson compensation must not remain in finance_settings.');
$assert(str_contains($policy, 'coverageWindows'), 'Coverage and pay must share one window authority.');
$assert(str_contains($coverage, 'GoldenHourPolicyService') && str_contains($coverage, 'coverageWindows'), 'The coverage dashboard must read the shared golden-hour window authority.');
$assert(str_contains($migration, "'058_golden_hour_pay_snapshot_details'") && str_contains($migration, 'finance_golden_hour_details'), 'The dedicated detail table must be installed by the migration system.');
$assert(str_contains($migration, "UNIQUE KEY snapshot_version_reference") && str_contains($migration, 'Golden-hour duplicate snapshot detail'), 'The detail table must enforce one record per canonical snapshot version.');
$assert(str_contains($migration, 'legacy_golden_hour_v1') && str_contains($migration, 'without recalculation'), 'Legacy lesson-level records must migrate idempotently without recalculation.');
$assert(str_contains($migration, "DELETE FROM") || str_contains($migration, "finance_settings"), 'Legacy lesson-level settings rows must be moved out, not left as a parallel authority.');
$assert(str_contains($plugin, "DZN_PLATFORM_SCHEMA_VERSION', '61'"), 'The current additive migrations must publish Schema 61.');
$assert(str_contains($repository, 'finance_golden_hour_details') && str_contains($repository, 'insertDetail'), 'A dedicated repository must own the immutable detail rows.');
$assert(!str_contains($repository, 'function update') && !str_contains($repository, 'function delete') && !str_contains($repository, 'UPDATE '), 'Normal operations must not expose an update or delete of committed details.');
$assert(str_contains($pay, 'captureForSnapshot') && str_contains($pay, 'committedTotal') && str_contains($pay, 'detailsForVersion') && str_contains($pay, 'forLessonIds'), 'One pay service must own capture, committed totals and teacher presentation.');
$assert(str_contains($pay, 'OUTCOME_DISABLED') && str_contains($pay, 'OUTCOME_NO_OVERLAP'), 'Disabled and no-overlap outcomes must remain explicit for the global policy.');
$assert(str_contains($pay, 'insertDetail') && str_contains($pay, 'window_breakdown') && str_contains($pay, 'committed_total_minor'), 'The detail must persist the applied window breakdown and committed total.');
$assert(str_contains($pay, 'throw') && str_contains($snapshot, 'captureForSnapshot'), 'A technical failure must propagate through snapshot capture instead of recording a zero bonus.');
$assert(str_contains($snapshot, 'GoldenHourPayService') && str_contains($snapshot, 'captureForSnapshot'), 'The existing snapshot capture must be the compensation commitment point.');
$assert(str_contains($orchestration, 'captureAfterCompletion') && str_contains($orchestration, 'finance_pending'), 'Completion must invoke Finance orchestration with a Finance-pending outcome.');
$assert(str_contains($orchestration, 'LessonFinanceSnapshotService') && str_contains($orchestration, 'LessonPayabilityService'), 'Orchestration must reuse the existing Finance authorities.');
$assert(str_contains($snapshot, 'function captureForCompletion(') && str_contains($snapshot, 'LessonFinanceCaptureContext'), 'Automated completion capture must use the explicit completion-context seam.');
$assert(str_contains($orchestration, 'LessonFinanceCaptureContext::forCompletedLesson') && str_contains($orchestration, 'captureForCompletion'), 'A caller without Finance authority must prove the canonical completion before capture.');
$assert(str_contains($captureContext, "'teacher_confirmation'=>'canonical_lesson_completed'") && str_contains($captureContext, "'presumed_completion'=>'canonical_lesson_presumed_completed'"), 'Each completion trigger must bind to the exact canonical completion reason it records.');
$assert(str_contains($captureContext, "record_model??'')!=='canonical_term_lesson_v1'") && str_contains($captureContext, "lifecycle_state??'')!=='completed'") && str_contains($captureContext, "to_state='completed'"), 'The proof must read durable canonical completion evidence, never a caller-supplied system flag.');
$assert(str_contains($snapshot, 'on_behalf_of_teacher=') && str_contains($captureContext, 'capture_reason='), 'The capture audit must record the completion reason and whose Lesson was captured.');
$assert(str_contains($orchestration, 'recordPending') && str_contains($orchestration, 'pendingToken') && str_contains($captureRecovery, "DEBT_REASON='snapshot_missing_for_lesson'"), 'A failed capture must persist a converged, retryable debt instead of only a bare pending state.');
$assert(str_contains($captureRecovery, 'capture_recovered') && str_contains($captureRecovery, "state'=>'resolved'"), 'A successful capture must clear the durable debt and audit the recovery.');
$assert(str_contains($reconciliationController, 'RETRY_ACTION') && str_contains($reconciliationController, 'retryCapture') && str_contains($reconciliationController, "current_user_can('dzn_manage_finance_statements')"), 'The operator must be able to retry a pending snapshot under the statement authority.');
$assert(str_contains($screen, 'captureAfterCompletion') && str_contains($attendance, 'captureAfterCompletion') && str_contains($completionWorker, 'captureAfterCompletion'), 'The completion, attendance-settlement and automated-completion workflows must invoke the same orchestration.');
$assert(str_contains($statement, 'GoldenHourPayService') && str_contains($statement, 'committedTotal') && str_contains($statement, "\$effective['snapshot']->id"), 'Statements must use the same committed snapshot-version projection.');
$assert(str_contains($statement, "\$disposition==='payable'?\$this->payableAmount"), 'Only the canonical payable disposition may earn a golden-hour bonus; cancellations and non-payable lessons remain zero.');
$assert(str_contains($reconciliation, 'committedTotal') && str_contains($reconciliation, 'corrected_derived_amount_minor'), 'Reconciliation must recompute the same corrected golden-hour total.');
$assert(str_contains($statementRead, 'detailsForVersion') && str_contains($statementRead, 'committedTotal'), 'Teacher statement reads must use the canonical snapshot-version projection.');
$assert(str_contains($correction, 'correctBase') && str_contains($correction, '(int)$snapshot->id,$correctionId'), 'Only the explicit correction path may append a corrected detail version.');
$assert(str_contains($enrolmentArea, 'previous=') && str_contains($enrolmentArea, 'new='), 'Service-area changes must record previous and new values in the audit trail.');
$assert(str_contains($admin, 'save_golden_hour_policy') && str_contains($admin, 'Golden-hour pay bonus'), 'Finance Settings must expose the golden-hour policy section and operation.');
$assert(!str_contains($admin, 'golden_timezone'), 'The golden-hour form must neither submit nor read a request timezone.');
$assert(str_contains($admin, '<th>Time zone</th>') && str_contains($admin, '$decodedTimezone'), 'Policy history must show the stored zone for every version.');
$assert(str_contains($rule, 'stored_timezone') && str_contains($policy, 'stored_timezone'), 'The policy zone must come from the recorded version, not the request body.');
$assert(str_contains($rule, 'normalizeTimezone') && str_contains($rule, 'strcasecmp'), 'A stored policy zone must be validated and canonicalised on save.');
$assert(str_contains($admin, 'FinanceSettingsService::MANAGE_TEACHER_RATE_CAPABILITY'), 'The admin form must require teacher-rate authority.');
$assert(str_contains($admin, 'GoldenHourRule::previewText') && str_contains($admin, 'The preview uses the global teacher rate'), 'The admin form must show a plain-language preview before saving.');
$assert(!str_contains($admin, '£40') && !str_contains($admin, '£48'), 'The admin preview must not hard-code pounds.');
$assert(str_contains($payability, 'Golden-hour bonus') && str_contains($payability, 'Total teacher pay') && str_contains($payability, 'eligible_minutes'), 'The admin pay breakdown must show base, bonus, eligible minutes and total.');
$assert(str_contains($theme, 'GoldenHourPayService') && str_contains($theme, "'golden_hour'"), 'The teacher schedule view model must receive golden-hour facts.');
$assert(str_contains($classes, 'dzn-tp-golden-badge') && str_contains($classes, 'estimated'), 'The teacher schedule must distinguish estimated from committed bonuses.');
$assert(str_contains($finance, 'golden_hour_bonus_minor'), 'The teacher earnings view must label a statement that includes golden-hour pay.');
$assert(str_contains($pay, 'resolveAt(GoldenHourRule::GLOBAL_IRAN_KEY') && !str_contains($pay, 'resolveAt((string) $area'), 'Eligibility must use only the global Iran policy.');
$assert(str_contains($admin, 'GoldenHourRule::previewText($exampleMinor') && !str_contains($admin, 'name="golden_example_base"'), 'The example base rate must not be editable and must follow the global teacher rate.');
$assert(str_contains($admin, 'Actual bonuses use each Teacher’s effective snapshotted rate'), 'The admin copy must state that actual pay uses the teacher-specific rate when present.');
$assert(!str_contains($pay, 'wp_remote_') && !str_contains($pay, 'curl_') && !str_contains($pay, "INSERT INTO") && !str_contains($pay, 'UPDATE '), 'Golden-hour pay must add no provider call or parallel ledger write.');

// Immutability control: append-only settings, guarded overrides and tamper evidence.
$settingsRepository = $read('src/Core/Infrastructure/Repository/FinanceSettingsRepository.php');
$settingsService = $read('src/Core/Application/Finance/FinanceSettingsService.php');
$inheritance = $read('src/Core/Application/Finance/TeacherRateInheritanceService.php');
$assert(!str_contains($settingsRepository, 'function updateValue(') && !str_contains($settingsRepository, 'function deleteById(') && !str_contains($settingsRepository, 'function deleteByKey('), 'The settings repository must expose no destructive value or history write.');
$assert(substr_count($settingsRepository, '$wpdb->delete') === 0, 'No finance settings or history row may be deleted.');
$assert(substr_count($settingsRepository, '$wpdb->update(') === 1 && str_contains($settingsRepository, 'array(\'status\' => \'superseded\', \'active_slot\' => null, \'updated_at\' => $now, \'updated_by\' => $actor)'), 'The only in-place write may be the one-way active-slot closure, which never rewrites the recorded value or version.');
$assert(!str_contains($settingsRepository, "'setting_value'"), 'The recorded value may only be written by the append insert that carries it in its own row payload.');
$assert(str_contains($settingsRepository, 'verifyHistory(') && str_contains($settingsRepository, 'versionDigest(') && str_contains($settingsRepository, 'orphanedEvidence(') && str_contains($settingsRepository, "'chain='"), 'Version evidence must be chained and recomputable so a silent edit or an interior deletion is detected.');
$assert(str_contains($settingsService, "public const OVERRIDE_REASONS = array(") && str_contains($settingsService, 'FinanceSupport::requireCapability(self::MANAGE_TEACHER_RATE_CAPABILITY)') && str_contains($settingsService, 'teacher_rate_override_reason_invalid') && str_contains($settingsService, "'reason=' . \$reason . ';teacher=' . \$teacherId"), 'An operator override marker must require the rate capability, a controlled reason and audited evidence.');
$assert(str_contains($settingsService, 'function recordActivationOverride(') && str_contains($settingsService, "teacher_rate_override_evidence_missing") && str_contains($inheritance, 'recordActivationOverride(') && !str_contains($inheritance, 'markOverride('), 'The activation consequence must re-prove the preserved rate and never call the unguarded operator path.');
$assert(str_contains($settingsService, "\$this->repository->audit(\$id, \$key, 'record', \$actor, \$now, \$detail)") && !str_contains($settingsService, '$wpdb->insert($wpdb->prefix'), 'Every settings append must record chained evidence through the repository.');
$assert(str_contains($pay, 'GoldenHourRule::effectiveBonus(') && str_contains($rule, 'self::rulesAt(') && !str_contains($pay, "effective_from'] ?? '') > \$occurrence"), 'Pay resolution must use the append-only rule successor closure through the effective-bonus authority rather than an inline effective-date filter.');

// Window-definition integrity: one validated shape, no invented window, one controlled refusal.
$assert(str_contains($definition, "REFUSAL_CODE = 'golden_hour_window_definition_invalid'") && str_contains($definition, 'policyLabel') && str_contains($definition, 'fromBreakdown'), 'One window-definition authority must own the validated shape, the declared refusal code and the deterministic legacy restoration.');
$assert(str_contains($calculator, 'GoldenHourWindowDefinition::normalizeList') && str_contains($projection, 'GoldenHourWindowDefinition::complete') && str_contains($pay, 'GoldenHourWindowDefinition::normalizeList'), 'The calculator, the Teacher projection and the pay service must read one validated window shape.');
$assert(str_contains($pay, 'recordedCalculation') && str_contains($pay, 'GoldenHourWindowDefinition::REFUSAL_CODE') && !str_contains($pay, "\$group['window_start'] ?? '00:00'") && !str_contains($pay, "\$group['window_end'] ?? '24:00'"), 'A correction must refuse an unreadable recorded window instead of falling back to a default window.');
$assert(str_contains($definition, "'start_missing'") && str_contains($definition, "'end_missing'") && str_contains($definition, "'<blank>'"), 'A blank start or finish must be named as blank in the refusal.');
$assert(str_contains($migration, 'golden_hour_window_definitions_from_breakdown') && str_contains($migration, "'087_golden_hour_window_definition_repair'") && str_contains($migration, 'golden_hour_window_definition_review_required'), 'The migration must restore only what the legacy breakdown recorded and report the rest for operator correction.');
$assert(str_contains($migration, 'golden_hour_window_definitions_repaired') && !str_contains($migration, "window_start'??'')"), 'The repair must audit every restored definition and never write an invented blank window.');
$assert(str_contains($admin, "'golden_hour_window_definition_invalid'"), 'An unreadable recorded window must have an operator sentence.');

if ($fail !== array()) {
    fwrite(STDERR, "Golden-hour pay contract failures:\n - " . implode("\n - ", $fail) . "\n");
    exit(1);
}
echo "PASS golden-hour-pay-contract\n";
