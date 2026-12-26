<?php
/**
 * Static and catalogue contract for the consent lifecycle implementation.
 *
 * This guard does not prove runtime behaviour. It proves the required authority is present, that
 * capture/export remain disabled, that no administrator write path creates consent, and that the
 * Settings → Policies surface is wired into the existing administration shell.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$migrator = $read('src/Core/Infrastructure/Migration/Migrator.php');
$authority = $read('src/Core/Application/RecordingDecisionAuthorityService.php');
$gate = $read('src/Core/Application/RecordingAuthorisationGate.php');
$dataset = $read('src/Core/Application/MlDatasetEligibilityService.php');
$withdrawal = $read('src/Core/Application/ConsentWithdrawalService.php');
$worker = $read('src/Core/Application/ConsentLifecycleWorker.php');
$readService = $read('src/Core/Application/ConsentOperationsReadService.php');
$controller = $read('src/Admin/Controller/PoliciesController.php');
$shell = $read('src/Admin/Controller/AdminShellController.php');
$menu = $read('src/Admin/Controller/Menu.php');
$plugin = $read('../platform/delnavazan-platform.php');
$student = $read('../theme/template-parts/portal/recording-choices.php');
$teacher = $read('../theme/template-parts/teacher-portal/recording-terms.php');
$livekit = $read('src/Integrations/LiveKit/LiveKitClassroomAuthorizer.php');
$fail = array();
$need = static function(bool $ok, string $message) use (&$fail): void { if (!$ok) $fail[] = $message; };

/* Migration and evidence model. */
foreach (array(
    '066_consent_lifecycle_authority', 'consent_purposes', 'consent_recording_authorisations',
    'consent_dataset_items', 'consent_processing_jobs', 'consent_processing_events',
    'guardian_authority_grant_id', 'consent_statement_digest', 'collection_channel', 'workflow_code',
    'scope_code', 'supersedes_decision_id', 'withdrawal_of_decision_id', 'effective_from', 'effective_until',
    'verify_consent_lifecycle_authority_schema',
) as $needle) $need($needle !== '' && str_contains($migrator, $needle), 'Migration/evidence missing: ' . $needle);
$need(str_contains($migrator, 'INSERT IGNORE INTO {$p}consent_purposes'), 'Purpose registry must be seeded without overwriting existing definitions');
$need(!str_contains($migrator, 'UPDATE {\$p}recording_decisions SET decision_code'), 'Migration must never backfill or rewrite a decision');

/* Authority: independent purposes and guardian self-service. */
foreach (array('TEACHER_RECORDING', 'TEACHER_RESEARCH', 'STUDENT_RECORDING', 'STUDENT_RESEARCH', 'PRIVACY_TERMS',
    'recordTeacherChoice', 'recordOwnStudentChoice', 'recordGuardianChoiceForResolvedStudent',
    'teacherConsentState', 'studentDecisionState', 'guardianAuthorityState') as $needle) {
    $need(str_contains($authority, $needle), 'Decision authority missing: ' . $needle);
}
$need(str_contains($authority, 'CAPTURE_ENABLED=false'), 'Capture must remain disabled');
$need(str_contains($authority, 'RESEARCH_EXPORT_ENABLED=false'), 'Research export must remain disabled');
$need(str_contains($authority, "g.authority_scope=%s AND g.state='active'"), 'Guardian authority must be revalidated from the canonical grant');
$need(str_contains($authority, "'guardian_authority_grant_id'=>\$grantId"), 'Guardian decisions must cite the authority grant');
$need(!preg_match('/\b(?:UPDATE|DELETE)\b[^;]*recording_decision/i', $authority), 'Decision evidence must stay append-only');
$need(!str_contains($authority, "\$_POST['student_id']") && !str_contains($authority, "\$_POST['teacher_id']"), 'The authority must not accept browser-supplied identity');

/* Gates. */
$need(str_contains($gate, 'assertCaptureAuthorised'), 'A capture caller must have an explicit fail-closed seam');
$need(str_contains($gate, 'assertProviderSupported'), 'A provider that cannot enforce consent must be refused');
$need(str_contains($gate, 'PROVIDER_GOOGLE_MEET'), 'Google Meet recording must be explicitly identified and disabled');
$need(str_contains($gate, 'recording_not_authorised:'), 'Refusal reason must be stable and non-sensitive');
$need(str_contains($gate, 'guardianGrantActive'), 'The gate must revalidate guardian authority');
$need(str_contains($livekit, 'recording_authorised'), 'LiveKit must expose the consent gate for recording');
$need(str_contains($livekit, 'livekit_recording_not_authorised'), 'LiveKit must refuse unauthorised recording');

/* Dataset manifest and withdrawal. */
foreach (array('source_recording_id', 'content_digest', 'consent_evidence_digest', 'eligibility_result',
    'processing_lineage', 'storage_reference', 'pseudonym_subject', 'exclusion_state', 'exportManifest') as $needle) {
    $need(str_contains($dataset, $needle), 'Dataset authority missing: ' . $needle);
}
$need(str_contains($dataset, 'assertEligible') && str_contains($dataset, 'ml_dataset_ingestion_refused'), 'Dataset ingestion must fail closed');
$need(str_contains($dataset, "current_user_can(self::EXPORT_CAPABILITY)") || str_contains($dataset, "current_user_can(self::EXPORT_CAPABILITY)&&"), 'Dataset export must be capability-gated');
$need(str_contains($withdrawal, 'queueJob'), 'Withdrawal must create durable downstream jobs');
$need(str_contains($withdrawal, 'dataset_exclusion') && str_contains($withdrawal, 'recording_disposition'), 'Withdrawal must cover dataset and recording dispositions');
$need(str_contains($worker, 'FOR UPDATE'), 'Worker claim must be serialised');
$need(str_contains($worker, 'max_attempts') && str_contains($worker, 'lease_token_digest'), 'Worker must have bounded retries and a lease');
$need(str_contains($worker, "state='running' AND lease_expires_at IS NOT NULL AND lease_expires_at<=%s"), 'Worker must reclaim expired running leases');
$need(str_contains($worker, "'lease_expired_attempts_exhausted'"), 'Worker must close exhausted expired leases as failed');
$need(str_contains($worker, "'state'=>'running','lease_token_digest'=>hash('sha256',\$leaseToken)"), 'Worker completion and failure updates must be fenced by the claimed lease token');
$need(str_contains($worker, "'lease_lost'") && str_contains($worker, "'consent_processing_job_persistence_failed'") && str_contains($worker, 'function begin():void') && str_contains($worker, 'function commit():void'), 'Worker must record lease-lost outcomes, check transaction begin/commit and fail closed on event persistence failure');
$need(str_contains($worker, 'function processClaimed') && str_contains($worker, 'function lockLease') && str_contains($worker, 'function completeLocked'), 'Worker must lock/verify the claimed lease before effects and complete in the same transaction');
$need(str_contains($worker, 'SELECT * FROM {$p}consent_processing_jobs WHERE id=%d LIMIT 1 FOR UPDATE'), 'Worker must lock the claimed job row before executing durable effects');
$need(str_contains($worker, 'if($job===false||$this->dbError())') && str_contains($worker, 'if($updated===false)throw new \RuntimeException(\'consent_processing_job_persistence_failed\')'), 'Worker must distinguish claim database read/write failures from an empty queue');
$need(str_contains($worker, 'if($workError===null){') && str_contains($worker, '$this->completeLocked('), 'Worker must surface completion persistence failures separately from execution failures');
$need(str_contains($worker, 'function withTransactionSession') && str_contains($worker, 'extends \\wpdb') && str_contains($worker, 'public function check_connection($allow_bail=true){return false;}'), 'Worker must run on one transaction-bound session with WordPress reconnect/replay disabled');
$need(str_contains($worker, 'no_capture_assets'), 'Worker must report truthful recording disposition when no asset exists');
$controlPlane = $read('src/Core/Application/Recording/RecordingControlPlane.php');
$need(str_contains($controlPlane, 'private function recordingRowsOrFail') && str_contains($controlPlane, '$result=$wpdb->query($preparedSql);') && str_contains($controlPlane, "if(\$result===false||(string)\$wpdb->last_error!=='')throw new \\RuntimeException('recording_persistence_failed')"), 'Recording disposition lookups must prove the SELECT succeeded instead of treating a read failure as no recordings');
$workerUnit = $read('tests/consent-lifecycle-worker-unit.php');
$need(str_contains($workerUnit, 'fail_recording_query') && str_contains($workerUnit, "last_error_code === 'recording_persistence_failed'"), 'Unit test must prove a failed disposition lookup retries and never commits no_capture_assets');
$runtime = $read('tests/recording-decision-behavior-runtime.php');
$helper = $read('tests/consent-worker-lease-race-helper.php');
$need(str_contains($runtime, 'consent-worker-lease-race-helper.php') && str_contains($runtime, 'proc_open') && str_contains($runtime, 'new owner dataset state') && str_contains($runtime, 'must not append evidence'), 'Runtime must prove a reclaimed worker cannot overwrite the new owner dataset state or append stale evidence');
$need(str_contains($helper, 'DZN_CONSENT_WORKER_RACE') && str_contains($helper, 'processClaimed'), 'Two-connection helper must use its own WP database connection and exercise the stale claimed attempt');
$dropHelper = $read('tests/consent-worker-connection-drop-helper.php');
$need(str_contains($runtime, 'consent-worker-connection-drop-helper.php') && str_contains($runtime, 'SHOW PROCESSLIST') && str_contains($runtime, "'KILL '") && str_contains($runtime, 'dropped worker session must leave no stray dataset write') && str_contains($runtime, 'dropped worker session must leave no stray job event'), 'Runtime must kill the worker connection after lease verification and prove no stray dataset write or event survives');
$need(str_contains($dropHelper, 'DZN_CONSENT_WORKER_FAULT') && str_contains($dropHelper, 'ConsentLifecycleWorker())->run(1)'), 'Connection-drop helper must execute the public worker pass on its own connection');
$unit = $read('tests/consent-lifecycle-worker-unit.php');
$need(str_contains($unit, 'fail_event_once') && str_contains($unit, 'event_insert_calls === 1'), 'Unit test must use a one-shot completion event fault and prove no failure transition is attempted');

/* Administration. */
$need(str_contains($plugin, 'PoliciesController::register()'), 'The plugin must register Policies');
$need(str_contains($menu, "'dzn-policies'"), 'Policies must be a registered Settings route');
$need(str_contains($shell, "'policy' => ['Policy'"), 'Policy must be a visible Settings section');
$need(str_contains($shell, "'dzn-policies' => 'settings'"), 'Policies must belong to the existing Settings shell');
$need(str_contains($shell, "'dzn-policies' => Menu::POLICY_ACCESS_CAP"), 'Policies route must be capability-gated');
$need(str_contains($menu, 'POLICY_ACCESS_CAP') && str_contains($menu, "'dzn_view_consent_evidence'"), 'Policies read-only access must map through the canonical composite capability');
$need(str_contains($controller, 'ConsentOperationsReadService'), 'Policies must read authoritative counts');
$need(str_contains($controller, 'dzn_recording_notice_command'), 'Publishing must reuse the canonical publication authority');
foreach (array('teachers_awaiting', 'students_awaiting', 'guardian_attention', 'recording_authorised_lessons',
    'ml_eligible_recordings', 'blocked_or_quarantined', 'pending_withdrawals', 'failed_jobs') as $needle) {
    $need(str_contains($readService, $needle), 'Indicator missing: ' . $needle);
}
$need(!str_contains($controller, 'wp_insert_post') && !str_contains($controller, 'recording_decisions'), 'Policies must not write a consent decision directly');
$need(str_contains($controller, 'check_admin_referer'), 'Every administrative action must verify a nonce');
$need(str_contains($controller, 'current_user_can(self::CAPABILITY)'), 'Every administrative action must re-check capability');
$need(!str_contains($controller, 'wp_remote_'), 'Policies must not bypass the canonical notification transport');
$need(!str_contains($controller, 'ConsentNotificationService') && !str_contains($controller, 'dzn_consent_reminder'), 'The retired consent reminder notification must not remain wired into Policies');
$need(!is_file($root . '/src/Core/Application/ConsentNotificationService.php'), 'The retired ConsentNotificationService must be removed');
$need(!str_contains($plugin, 'ConsentNotificationService::register'), 'The retired consent notification hooks must not be registered');

/* UI: unified single-line consent, guardian path, RTL. Backend purposes stay separate. */
$need(str_contains($student, 'dzn_unified_student_consent'), 'Student unified consent form is required');
$need(str_contains($student, 'unified_agree'), 'Student unified checkbox is required');
$need(str_contains($student, 'dzn_unified_student_withdraw'), 'Student withdraw-all control is required');
$need(str_contains($student, "\$policy_urls['privacy']") && str_contains($student, "\$policy_urls['recording_ai']"), 'Student policy hyperlinks are required');
$need(str_contains($student, "'guardian' === \$authority"), 'Minor students must see the guardian-authority state');
$need(str_contains($student, 'dir="rtl"') || str_contains($student, 'lang="fa"'), 'The public consent surface must remain RTL');
$need(!preg_match('/name="unified_agree"[^>]*checked/', $student), 'Optional research consent must not be pre-checked');
$need(str_contains($teacher, 'dzn_unified_teacher_consent'), 'Teacher unified consent form is required');
$need(str_contains($teacher, 'unified_agree'), 'Teacher unified checkbox is required');
$need(str_contains($teacher, 'required'), 'Teacher mandatory consent must require an affirmative action');
$need(str_contains($teacher, 'Privacy Policy'), 'Teacher policy hyperlinks are required');

/* Notification catalogue events. */
require_once $root . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $root . '/src/Integrations/Notifications/NotificationCatalogue.php';
$catalogue = \Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue::events();
foreach (array(
    'consent.teacher_required.teacher', 'consent.student_required.student', 'consent.guardian_required.guardian',
    'consent.recorded.student', 'consent.recorded.teacher', 'consent.policy_updated.student',
    'consent.policy_updated.teacher', 'consent.withdrawal_confirmed.student',
    'consent.withdrawal_confirmed.teacher', 'consent.admin_attention.admin',
) as $key) $need(!isset($catalogue[$key]), 'Retired consent notification must not remain in the catalogue: ' . $key);
foreach ($catalogue as $key => $event) {
    $need(!str_starts_with((string) $key, 'consent.'), 'Retired consent notification family must be removed: ' . $key);
}

if ($fail) {
    echo "Consent lifecycle contract failed:\n- " . implode("\n- ", $fail) . "\n";
    exit(1);
}
echo "Consent lifecycle contract passed\n";
