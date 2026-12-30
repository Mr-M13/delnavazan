<?php
/**
 * Static contract for the LiveKit → Google Meet migration.
 *
 * This test proves the shipped source surface: no active LiveKit route, one organizer-owned Meet
 * workflow, official API seams (Calendar/Meet/Drive), Student opt-out-aware recording and no Teacher Google
 * authorization requirement in onboarding or the Teacher portal.
 */
$root = dirname(__DIR__, 2);
$read = static function (string $relative) use ($root): string {
    $path = $root . '/' . $relative;
    if (!is_file($path)) throw new RuntimeException('Missing source file: ' . $relative);
    return (string) file_get_contents($path);
};
$check = static function (string $label, bool $condition): void {
    if (!$condition) throw new RuntimeException('Google Meet classroom contract failed: ' . $label);
};

$plugin = $read('platform/delnavazan-platform.php');
$check('organizer OAuth controller is registered', str_contains($plugin, 'GoogleWorkspaceOAuthController::register'));
$check('classroom worker is registered', str_contains($plugin, 'GoogleWorkspaceWorker::register'));
$check('recording playback controller is registered', str_contains($plugin, 'MeetRecordingPlaybackController::register'));
$check('LiveKit launch controller is retired from active routes', !str_contains($plugin, 'LiveKitLaunchController::register'));
$check('LiveKit token REST endpoint is retired', !str_contains($plugin, "LiveKitTokenRestController', 'register'"));
$check('LiveKit webhook REST endpoint is retired', !str_contains($plugin, "LiveKitWebhookController', 'register'"));
$check('LiveKit revocation listener is retired', !str_contains($plugin, 'LiveKitRoomRevocationListener::register'));
$check('migration command is registered', str_contains($plugin, 'MeetMigrationCommand::register'));

$rule = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomRule.php');
foreach (array(
    'https://www.googleapis.com/auth/calendar.events',
    'https://www.googleapis.com/auth/meetings.space.created',
    'https://www.googleapis.com/auth/meetings.space.settings',
    'https://www.googleapis.com/auth/meetings.space.readonly',
    'https://www.googleapis.com/auth/drive',
    'openid',
    'email',
) as $scope) $check('least-privilege scope present: ' . $scope, str_contains($rule, $scope));
$check('Drive write scope is limited to the organizer retention workflow', str_contains($rule, "'https://www.googleapis.com/auth/drive'") && !str_contains($rule, 'auth/drive.file'));
$check('organizer defaults to classroom@delnavazan.com', str_contains($rule, "ORGANIZER_EMAIL_DEFAULT='classroom@delnavazan.com'"));
$check('scope comparison canonicalises Google identity aliases', str_contains($rule, 'SCOPE_EQUIVALENTS') && str_contains($rule, 'userinfo.email'));

$oauthService = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceOAuthService.php');
$oauthController = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceOAuthController.php');
$integrationSettings = $read('platform/src/Core/Application/IntegrationSettingsService.php');
$check('Meet OAuth uses the organizer callback action', str_contains($oauthService, "CALLBACK_ACTION='dzn_meet_oauth_callback'"));
$check('Meet OAuth callback action is registered', str_contains($oauthController, 'admin_post_dzn_meet_oauth_callback'));
$check('Meet redirect is pinned to the organizer callback', str_contains($oauthService, 'meet_oauth_redirect_mismatch') && str_contains($oauthService, 'hash_equals($expected,$configured)'));
$check('expired access tokens are renewed without re-consent', str_contains($oauthService, 'refreshIfDue') && str_contains($oauthService, "'renewal_pending'") && str_contains($oauthService, "'reauthorization_required'"));
$check('Readiness resolves an empty Meet callback to the central callback', str_contains($integrationSettings, '$redirect=$central') && str_contains($integrationSettings, 'action=dzn_meet_oauth_callback'));
$check('Readiness never accepts the legacy teacher callback', !str_contains($integrationSettings, 'dzn_google_oauth_callback'));

$service = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomService.php');
$api = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceApiClient.php');
$check('Calendar event id is deterministic', str_contains($service, 'GoogleWorkspaceClassroomRule::eventId($identity)'));
$check('new provisioning creates an app-owned Meet space', str_contains($service, '$this->api->createSpace()'));
$check('Calendar event attaches the existing app space', str_contains($service, "'entryPoints'=>array(array(") && str_contains($service, "'conferenceId'=>\$meetingCode"));
$check('new provisioning never asks Calendar to create a second conference', !str_contains($service, "'conferenceData'=>array('createRequest'"));
$check('space provenance and organizer identity are sealed', str_contains($service, 'space_origin') && str_contains($service, 'space_organizer'));
$check('legacy Calendar-created spaces are replaced on the same event', str_contains($service, 'replaceLegacyCalendarSpace') && str_contains($service, 'replacement_event_reference') && str_contains($service, 'legacy_space_replaced'));
$check('member operations use the exact app space name', str_contains($service, 'MeetCoHostRule::canManageMembers') && str_contains($service, "spaceName(\$name)"));
$check('the Teacher is the only participant added to the organizer Calendar event by default', str_contains($service, 'calendarAttendees()?$this->attendanceEmails($facts):$this->doorEmails($facts)') && str_contains($service, 'if($attendance!==array())$body[\'attendees\']=$attendance;'));
$check('existing Calendar events converge to the Teacher only', str_contains($service, 'detachCalendarAttendees') && str_contains($service, "'calendar_attendees_teacher_only'") && str_contains($service, "\$this->doorEmails("));
$check('Calendar projections do not send Google invitation or update emails', str_contains($api, 'sendUpdates=none') && !str_contains($api, 'sendUpdates=all'));
$check('Calendar events disable Google reminder emails', str_contains($service, "'reminders'=>array('useDefault'=>false)") && substr_count($service, "'reminders'=>array('useDefault'=>false)") >= 5);
$check('existing events converge to no reminders through an audited one-shot patch', str_contains($service, 'suppressEventReminders') && str_contains($service, "'reminders_suppressed'") && str_contains($service, "'reminders_failed'"));
$check('reminder suppression is never hot-retried after a permanent refusal', str_contains($service, 'MeetProvisioningRule::isRetryableResponse') && str_contains($service, 'meet_reminders_suppression_retryable'));
$check('Teacher is assigned COHOST', str_contains($service, "createMember(\$space,\$email,'COHOST')"));
$check('co-host refusal reports the exact provider response', str_contains($service, "'meet_cohost_assignment_refused'") && str_contains($service, "'response'=>\$response"));
$check('co-host membership is explicitly verified', str_contains($service, 'verifyCoHostMember') && str_contains($service, "'cohost_verified'"));
$check('failed co-host assignment blocks readiness', str_contains($service, "MeetCoHostRule::BLOCKED") && str_contains($service, "'classroom_state'=>\$retryable?'provisioning':'blocked'"));
$check('every space config patch names its update mask', substr_count($service, "'config.accessType,config.moderation") >= 3);
$check('moderation comes from the documented rule, never an inline literal', !str_contains($service, "'fallback_mode'=>'participant_with_moderation_off'") && !str_contains($service, "'moderation'=>'OFF'") && !str_contains($service, "'moderation'=>'ON'") && str_contains($service, 'GoogleWorkspaceClassroomRule::moderation()') && str_contains($service, 'syncSpaceAccess'));
require_once dirname(__DIR__) . '/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomRule.php';
$check('spaces default to join-without-waiting-room', \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomRule::moderation() === 'OFF');
$check('the runbook explains the waiting-room default and how to restore it', str_contains($read('docs/MEET-RECORDING-RUNBOOK.md'), 'DZN_MEET_SPACE_MODERATION') && str_contains($read('docs/MEET-RECORDING-RUNBOOK.md'), 'Waiting room and join policy'));
$check('temporary co-host failures retry with bounded backoff', str_contains($service, 'MeetCoHostRule::retryDelaySeconds'));
$check('administrator exception is explicit and audited', str_contains($service, 'approveCoHostException') && str_contains($service, 'cohost_exception_reason'));
$check('organizer absence is supported by OPEN access', str_contains($rule, "return in_array(\$configured,array('OPEN','TRUSTED','RESTRICTED'),true)?\$configured:'OPEN';"));
$check('Meet capture is fail-closed until provider consent controls are verified', str_contains($service, 'captureEligibility()') && str_contains($service, "'recording_provider_not_consent_enforced'") && str_contains($service, "'eligible'=>false"));
$check('recording auto-generation is explicitly ON or OFF', str_contains($service, "'autoRecordingGeneration'=>\$recordingOn?'ON':'OFF'"));
$check('recording and transcription are forcibly OFF in the convergence path', str_contains($service, "'autoRecordingGeneration'=>'OFF'") && str_contains($service, "'autoTranscriptionGeneration'=>'OFF'"));
$check('booking and test classrooms also use the fail-closed capture eligibility', substr_count($service, '$this->captureEligibility()') >= 4);
$check('capture convergence digest is deterministic and bound to stable eligibility facts', str_contains($service, 'captureEligibilityDigest') && substr_count($service, 'self::captureEligibilityDigest(') >= 2 && str_contains($service, "'eligible'=>!empty(\$eligibility['eligible'])" ) && !preg_match('/function captureEligibilityDigest.*?evaluated_at.*?\}/s', $service));
$workerSource = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceWorker.php');
$check('worker applies the hourly recording guard to both lesson and booking classrooms', str_contains($workerSource, '$recordingGuardCurrent') && str_contains($workerSource, 'recording_consent_at') && substr_count($workerSource, '$recordingGuardCurrent') >= 3);
$check('worker capture convergence covers more than the first 25 upcoming classrooms', str_contains($workerSource, 'upcoming(100)'));
$repository = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceRepository.php');
$check('upcoming classroom selection is restricted to the active slot', (bool) preg_match('/function upcoming.*?return \$this->rows\("SELECT \* FROM \{\$this->p\}meet_classrooms WHERE active_slot=1 AND classroom_state IN/s', $repository));
$check('capture withdrawal selection is restricted to the active slot', substr_count($service, "WHERE m.active_slot=1 AND m.classroom_state IN ('provisioning','ready','rescheduled','failed','blocked')") >= 2);
$check('capture convergence can resolve a space-only app-owned reference', str_contains($service, '$references=$this->openSpaceReference($classroom);'));
$check('capture convergence raises a visible alert when no reference opens', str_contains($service, 'recording_reference_unavailable'));
$check('rescheduling keeps the active slot for the existing classroom', !str_contains($service, "'active_slot'=>in_array(\$state,array('ready','rescheduled'),true)?1:null"));
$check('capture convergence is not gated on co-host readiness for non-cancelled classrooms', str_contains($service, "\$classroom->classroom_state??''),array('cancelled','retired')") && str_contains($service, "classroom_inactive") && str_contains($service, "'failed','blocked'"));
$decision = $read('platform/src/Core/Application/RecordingDecisionAuthorityService.php');
$consentPolicy = $read('platform/src/Core/Application/RecordingConsentPolicy.php');
$check('Meet eligibility consumes the consent-first gate', str_contains($decision, 'playbackConsent(') && !str_contains($decision, "'lesson_recording_required'"));
$check('consent-first policy denies missing or declined Student/guardian recording consent', str_contains($consentPolicy, "'student_recording_missing'") && str_contains($consentPolicy, "'student_recording_declined'") && str_contains($consentPolicy, "'guardian_recording_declined'"));
$check('research use stays an independent opt-in', str_contains($decision, 'researchUseAllowed') && str_contains($decision, 'ConsentPurposeRegistry::STUDENT_RESEARCH'));
$check('reschedule reuses the existing event', str_contains($service, 'updateCalendarEvent'));
$check('cancellation preserves the classroom row', str_contains($service, "'classroom_state'=>'cancelled'"));
$check('teacher replacement removes other co-hosts', str_contains($service, 'removeOtherCoHosts'));

$recording = $read('platform/src/Integrations/GoogleWorkspace/MeetRecordingService.php');
$check('conference records are read through the official API', str_contains($recording, 'listConferenceRecords'));
$check('recordings are read through the official API', str_contains($recording, 'listRecordings') && str_contains($read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceApiClient.php'), 'recordings?'));
$check('Drive file id is persisted for playback', str_contains($recording, "'drive_file_id'=>\$fileId"));
$check('recording playability is verified with a byte-range probe', str_contains($recording, 'driveProbe'));
$check('Drive permissions are fetched explicitly', str_contains($recording, 'driveFilePermissions'));
$check('missing permissions data is not treated as private', str_contains($recording, 'drive_permissions_missing') && str_contains($recording, 'MeetRecordingPrivacyRule'));
$check('public and broad sharing are denied and alerted', str_contains($recording, 'recording_privacy_public') || str_contains($recording, 'recording_privacy_not_private'));
$check('missing recording raises an administrator alert', str_contains($recording, 'recording_missing'));
$check('unexpected recording end raises an administrator alert', str_contains($recording, 'recording_ended_unexpectedly'));
$check('a recording stopped while participants remained raises an administrator alert', str_contains($recording, 'recording_stopped_while_participants_remained') && str_contains($recording, 'participantSessionsForClassroom') && str_contains($recording, 'TRUNCATION_GRACE_SECONDS'));
$check('truncated recordings are marked in the artifact evidence', str_contains($recording, "'failure_reason_code'=>'recording_ended_early'"));
// Every repository method the recording service calls must exist. A typo here is fatal in
// production reconciliation and string-only source checks cannot catch it.
$recordingRepository = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceRepository.php');
preg_match_all('/\$this->repository->([A-Za-z_][A-Za-z0-9_]*)\(/', $recording, $repositoryCalls);
preg_match_all('/function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $recordingRepository, $repositoryMethods);
$declaredRepositoryMethods = array();
foreach ($repositoryMethods[1] as $declaredMethod) $declaredRepositoryMethods[$declaredMethod] = true;
$missingRepositoryMethods = array();
foreach (array_unique($repositoryCalls[1]) as $repositoryCall) {
    if (!isset($declaredRepositoryMethods[$repositoryCall])) $missingRepositoryMethods[] = $repositoryCall;
}
$check('recording service repository calls resolve to real methods' . ($missingRepositoryMethods !== array() ? ': missing ' . implode(',', $missingRepositoryMethods) : ''), $missingRepositoryMethods === array());
$runbook = $read('docs/MEET-RECORDING-RUNBOOK.md');
$check('the Meet recording runbook documents provider-side causes and platform alerts', str_contains($runbook, 'recording_stopped_while_participants_remained') && str_contains($runbook, 'Let users record their meetings') && str_contains($runbook, 'recording_missing'));
$check('the Meet recording runbook documents the web-join requirement and the confirmed case', str_contains($runbook, 'Failed to initialise') && str_contains($runbook, 'joined from a **phone**') && str_contains($runbook, 'Meet quality tool'));
$check('the Meet recording runbook documents the mobile recording matrix', str_contains($runbook, 'Android Meet app') && str_contains($runbook, 'iPhone / iPad') && str_contains($runbook, 'Start recording') && str_contains($runbook, 'non-moderated meetings'));

$playback = $read('platform/src/Integrations/GoogleWorkspace/MeetRecordingPlaybackController.php');
$check('playback is authenticated', str_contains($playback, 'is_user_logged_in()'));
$check('playback is nonce-protected', str_contains($playback, "check_admin_referer('dzn_meet_recording_play')"));
$check('playback never returns a Drive URL or token to the browser', !str_contains($playback, 'webViewLink') && !str_contains($playback, 'exportUri'));
$check('playback uses the audited access service', str_contains($playback, 'MeetRecordingAccessService') && str_contains($playback, 'access_purpose'));

$attendance = $read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceService.php');
$check('participant sessions are read from Meet', str_contains($attendance, 'listParticipantSessions'));
$check('anonymous guests are retained as unverified evidence', str_contains($attendance, "'type'=>'anonymous'"));
$check('every signed-in or guest session reaches canonical intake without an identity mapping', str_contains($attendance, "'attendee'") && str_contains($attendance, 'MeetOrganizerAuthority'));
$check('the organizer/liaison account is never admitted as evidence', str_contains($attendance, "'mapping_state'=>'liaison'") && str_contains($attendance, 'learnLiaison'));
$intakeService = $read('platform/src/Core/Application/CanonicalAttendanceIntakeService.php');
$cli = $read('platform/src/Admin/Cli/MeetMigrationCommand.php');
$attendanceRepository = $read('platform/src/Core/Infrastructure/Repository/CanonicalAttendanceRepository.php');
$introEvidence = $read('platform/src/Integrations/GoogleWorkspace/IntroAttendanceEvidenceService.php');
$check('attendance learns organizer fail-closed, upserts discovered sessions, then correlates claims before ingestion', str_contains($attendance, '$discovered[]=array(\'row\'=>$row,\'shape\'=>$shape)') && strpos($attendance, '$row=$this->upsertSession') !== false && strpos($attendance, '$row=$this->upsertSession') < strpos($attendance, '$this->learnLiaison($classroom)') && strpos($attendance, '$this->learnLiaison($classroom)') < strpos($attendance, '->autoMap($classroom,$organizerState)') && strpos($attendance, '->autoMap($classroom,$organizerState)') < strpos($attendance, '$this->maybeIngest'));
$check('organizer attribution never uses timing alone, resolves frozen policy before correlation and retires legacy liaison bindings atomically and truthfully', str_contains($attendance, "activeLiaisonMappings('google_meet')") && str_contains($attendance, 'revokeLegacyLiaisonMapping') && str_contains($attendance, 'legacy_liaison_attribution_retired') && str_contains($attendance, 'MeetOrganizerAuthority') && str_contains($attendance, 'canonicalRuleVersion') && str_contains($attendance, 'CanonicalAttendanceRule::RULE_VERSION') && str_contains($attendance, 'legacy_liaison_retirement_failed') && str_contains($attendance, "'blocked'=>true") && str_contains($attendance, '$this->identities->begin()') && str_contains($attendance, '$this->identities->rollback()') && !str_contains($attendance, 'recorder_join_correlation'));
$check('organizer-safety reads distinguish absence from failure and bind to the current organizer connection', str_contains($repository, 'meet_recorder_status_read_failed') && str_contains($repository, 'meet_organizer_connection_read_failed') && str_contains($attendanceRepository, 'canonical_attendance_liaison_read_failed') && str_contains($attendanceRepository, 'verifiedLiaisonMappings') && str_contains($attendanceRepository, 'verifiedParticipantDigests') && str_contains($attendanceRepository, 'revokeLegacyLiaisonMapping') && str_contains($attendanceRepository, 'recorded_by=0') && str_contains($attendanceRepository, 'last_error') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetOrganizerAuthority.php'), 'organizer_binding_stale') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetOrganizerAuthority.php'), 'organizer_liaison_participant_conflict') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetOrganizerAuthority.php'), 'organizer_liaison_ambiguous'));
$check('attendance keeps the pre-upgrade unsuffixed identity and canonical intake appends role enrichment only for v3', str_contains($attendance, '$eventKey=\'meet-session:\'') && str_contains($intakeService, "\$rawEventKey.':role:'.\$role") && str_contains($intakeService, 'sameRoleNeutralEvidenceContext'));
$check('role enrichment is validated inside the occurrence transaction against base ownership, Meet transition and frozen policy', str_contains($intakeService, '$existingBase=$this->repository->evidenceByEventKey') && str_contains($intakeService, "CanonicalAttendanceRule::isLegacy((string)(\$case->rule_version??''))") && str_contains($intakeService, "'legacy_identity_frozen'=>true") && str_contains($intakeService, 'sameRoleNeutralEvidenceContext($existingBase,$case,$intent)') && str_contains($intakeService, 'isAuthorizedMeetRoleEnrichment($existingBase,$case,$intent)') && str_contains($intakeService, "recordConflict(\$case,\$existingBase,") && str_contains($intakeService, "provider_code']??'')!=='google_meet'") && str_contains($intakeService, '(string)($existing->participant_role??\'\')!==\'attendee\''));
$check('only a verified Meet attendee-to-occurrence-participant transition may enrich the base event identity', str_contains($intakeService, 'isAuthorizedMeetRoleEnrichment') && str_contains($intakeService, "participant_identity_state']??'')!=='resolved'") && str_contains($intakeService, "verification_state']??'')!=='verified'") && str_contains($intakeService, '$resolved===$expected') && str_contains($intakeService, 'evidence_reference_digest'));
$identityService = $read('platform/src/Core/Application/CanonicalAttendanceIdentityService.php');
$organizerAuthority = $read('platform/src/Integrations/GoogleWorkspace/MeetOrganizerAuthority.php');
$check('organizer liaison verification has a supported identity and CLI path bound to the current connection while legacy participant receipts retain their payload', str_contains($identityService, 'MAPPING_ROLES') && str_contains($identityService, 'Organizer liaison must not name a canonical participant') && str_contains($identityService, 'function revokeLiaison') && str_contains($identityService, 'organizer_liaison_mapping_required') && str_contains($identityService, 'evidence_reference_digest') && str_contains($identityService, "if(\$role==='liaison')") && str_contains($attendanceRepository, 'caseForChecked') && str_contains($attendanceRepository, 'updateMappingVerification') && str_contains($attendanceRepository, 'insertLiaisonRevocationAudit') && str_contains($organizerAuthority, 'bindingReference') && str_contains($organizerAuthority, 'canonicalRuleVersion') && str_contains($organizerAuthority, 'forOccurrence') && str_contains($organizerAuthority, 'conferenceSpans') && str_contains($organizerAuthority, 'CanonicalAttendanceRule::window') && str_contains($organizerAuthority, 'window_start_utc') && str_contains($organizerAuthority, 'attendance_policy_unavailable') && str_contains($repository, 'organizerConnectionsForOccurrence') && str_contains($cli, 'map_liaison') && str_contains($cli, 'liaison_status') && str_contains($cli, 'revoke_liaison') && str_contains($cli, "(string)\$binding['binding_reference']") && str_contains($cli, 'did not persist the current verified connection binding'));
$check('organizer history reads distinguish absence from failure, bind conference spans and keep legacy summaries off v3 confirmation', str_contains($introEvidence, 'forOccurrence') && str_contains($introEvidence, 'conferenceSpans') && str_contains($organizerAuthority, 'forOccurrence') && str_contains($repository, "operation='recorder_join'") && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceSummaryService.php'), 'forOccurrence') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceSummaryService.php'), 'conferenceSpans') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceSummaryService.php'), 'organizer_state_unavailable') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceSummaryService.php'), 'canonical_assessment_required'));
$check('attendance surfaces frozen legacy sessions without false intake alerts', str_contains($attendance, "!empty(\$result['legacy_identity_frozen'])") && str_contains($attendance, "'legacy_identity_frozen'"));
$check('conference reconciliation refuses a record owned by another classroom', str_contains($attendance, 'conference_record_classroom_mismatch') && str_contains($attendance, '(int)$record->classroom_id!==$classroomId'));
$claimService = $read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceClaimService.php');
$check('claim correlation excludes the trusted occurrence-authority liaison, restricts evidence to the verified window and refuses unresolved organizer attribution', str_contains($claimService, 'autoMap(object $classroom,?array $organizerState=null)') && str_contains($claimService, '$this->organizer->forOccurrence(') && str_contains($claimService, '$this->organizer->liaisonMap($organizerState)') && str_contains($claimService, 'sessionOverlapsWindow') && str_contains($claimService, 'window_start_utc') && str_contains($claimService, 'refuses every claim binding'));
$classroomService = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomService.php');
$summaryService = $read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceSummaryService.php');
$check('organizer attribution requires durable provisioned space ownership and confines claims and summaries to authorized conferences', str_contains($read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomRule.php'), "ORGANIZER_SPACE_OWNERSHIP_UNVERIFIED='organizer_space_ownership_unverified'") && str_contains($organizerAuthority, 'ORGANIZER_SPACE_OWNERSHIP_UNVERIFIED') && str_contains($organizerAuthority, 'spaceOwnership') && str_contains($organizerAuthority, "'space_organizer_binding'") && str_contains($organizerAuthority, 'conference_record_ids') && str_contains($organizerAuthority, 'organizer_conference_space_unverified') && str_contains($organizerAuthority, 'organizer_liaison_unverified') && str_contains($classroomService, 'responseOrganizerBinding') && str_contains($classroomService, "'space_organizer_binding'") && str_contains($classroomService, 'organizer_binding_reference') && str_contains($classroomService, "'space_ownership'") && str_contains($classroomService, "'attendance_authority'") && !str_contains($classroomService, "attendance_authority']='verified'") && str_contains($read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceApiClient.php'), "organizer_binding_reference") && str_contains($claimService, 'authorizedConferenceIds') && str_contains($claimService, 'conference_record_ids') && str_contains($summaryService, 'assessmentForSessionsByConference') && str_contains($summaryService, 'authorizedConferenceIds') && str_contains($introEvidence, 'expectedSpace'));
$intakeService = $read('platform/src/Core/Application/CanonicalAttendanceIntakeService.php');
$check('canonical v3 assessment measures co-presence within each verified conference and requires a trusted organizer liaison', str_contains($intakeService, 'assessScopedPresence') && str_contains($intakeService, 'provider_conference_unverified') && str_contains($intakeService, 'provenance_digest') && str_contains($read('platform/src/Core/Application/CanonicalAttendanceValidator.php'), 'provider_conference_unverified') && str_contains($organizerAuthority, 'Absence of a companion event never proves the organizer is absent'));
$ruleSource=$read('platform/src/Core/Application/CanonicalAttendanceRule.php');
$settlementSource=$read('platform/src/Core/Application/CanonicalAttendanceSettlementService.php');
$deliverySource=$read('platform/src/Core/Application/CanonicalLessonDeliveryService.php');
$lessonAuthoritySource=$read('platform/src/Core/Application/CanonicalLessonAuthorityService.php');
$check('verified provider scope is separate from per-event provenance for Meet conference records and LiveKit room instances', str_contains($ruleSource, 'public static function providerScope') && str_contains($ruleSource, 'assessScopedPresence') && str_contains($ruleSource, 'legacyScopedAssessment') && str_contains($ruleSource, 'automaticEligibility') && str_contains($intakeService, 'provider_scope_key') && str_contains($intakeService, 'google-meet-conference:') && str_contains($intakeService, 'livekit-room-instance:') && str_contains($intakeService, "\$scopeVerified=(\$input['provider_scope_verified']??false)===true") && str_contains($attendance, "'provider_scope_key'=>'google-meet-conference:'") && str_contains($attendance, "'provider_scope_verified'=>true") && !str_contains($read('platform/src/Core/Application/ProviderEventIngestService.php'), "\$facts['provenance_reference']??\$eventKey") && str_contains($read('platform/src/Integrations/LiveKit/LiveKitAttendanceIntegration.php'), 'livekit-room-instance:') && str_contains($read('platform/src/Integrations/LiveKit/LiveKitAttendanceIntegration.php'), 'verifiedScope') && str_contains($read('platform/src/Integrations/LiveKit/LiveKitAttendanceIntegration.php'), "'provider_scope_verified'=>true"));
$check('automatic pending settlement rechecks current scoped eligibility while preserving adjudicated and partially completed truth', str_contains($intakeService, 'automaticPendingEligible') && str_contains($intakeService, 'reconcilePendingCaseAssessment') && str_contains($intakeService, 'isAdministrativeSettlementPending') && str_contains($settlementSource, 'automaticSettlementGate') && str_contains($settlementSource, 'attendance_settlement_review_required') && str_contains($settlementSource, 'isAdministrativeSettlementIntent') && str_contains($read('platform/src/Core/Application/CanonicalAttendanceReadService.php'), 'legacyScopedAssessment') && str_contains($read('platform/src/Core/Application/CanonicalAttendanceReadService.php'), 'assessScopedPresence'));
$providerIngestSource=$read('platform/src/Core/Application/ProviderEventIngestService.php');
$idempotencySource=$read('platform/src/Core/Application/CanonicalAttendanceIdempotency.php');
$readServiceSource=$read('platform/src/Core/Application/CanonicalAttendanceReadService.php');
$legacyVerifierSource = $read('platform/src/Core/Application/CanonicalAttendanceLegacyScopeVerifier.php');
$check('mixed legacy and marked Meet evidence normalizes to one keyed conference scope while marked scope stays authoritative', str_contains($idempotencySource, "\$providerCode==='google_meet'") && str_contains($idempotencySource, 'self::evidence($reference)') && str_contains($ruleSource, "if(\$validScope(\$session))return \$provider.':'.substr(\$session,1);") && str_contains($ruleSource, "return 'google_meet:'.substr(\$provenance,0,63);"));
$check('legacy Meet evidence requires independently corroborated organizer exclusion before it can contribute automatically', str_contains($ruleSource, 'isLegacyMeetEvidence') && str_contains($ruleSource, 'provider_organizer_exclusion_unverified') && str_contains($ruleSource, 'corroboratedLegacyScopes') && str_contains($legacyVerifierSource, 'corroboratedScopes') && str_contains($legacyVerifierSource, 'activeClassroomForLesson') && str_contains($legacyVerifierSource, 'conferenceRecordsForClassroom') && str_contains($legacyVerifierSource, 'forOccurrence') && str_contains($legacyVerifierSource, 'liaisonMap') && str_contains($intakeService, 'CanonicalAttendanceLegacyScopeVerifier') && str_contains($settlementSource, 'CanonicalAttendanceLegacyScopeVerifier') && str_contains($read('platform/src/Core/Application/CanonicalAttendanceValidator.php'), 'provider_organizer_exclusion_unverified'));
$check('booking claims and summaries reuse current confirmation occurrence binding and revalidate atomically before durable mapping', str_contains($introEvidence, 'function occurrenceForClassroom') && str_contains($attendance, 'booking_occurrence_unavailable') && str_contains($attendance, 'conference_record_not_occurrence_bound') && str_contains($attendance, 'occurrenceForClassroom') && str_contains($claimService, 'occurrenceForClassroom') && str_contains($claimService, 'claimBindingDetail') && str_contains($claimService, 'parseClaimBindingDetail') && str_contains($claimService, 'bindBooking') && str_contains($claimService, 'bookingConfirmationRow($confirmationId,true)') && str_contains($claimService, 'classroomEventById($claimId,true)') && str_contains($claimService, 'participantSession') && str_contains($summaryService, 'occurrenceForClassroom') && str_contains($summaryService, 'occurrence_binding_unavailable') && str_contains($summaryService, 'boundConferenceIds'));
$check('completion-only recovery pins the observed delivered outcome and settlement acknowledgement holds the canonical lock through the decision and command', str_contains($settlementSource, 'deliveredOutcomeId') && str_contains($settlementSource, 'assertEffectiveDeliveredOutcome') && str_contains($settlementSource, 'completeDelivered') && str_contains($settlementSource, 'settledOutcomeId') && str_contains($settlementSource, 'dzn_phase_2a2p_before_settlement_state_recheck') && str_contains($intakeService, 'recordSettlementResult') && str_contains($intakeService, 'withEffectiveDeliveredOutcome') && str_contains($intakeService, 'recordSettlementResultWithinTransaction') && str_contains($intakeService, 'dzn_phase_2a2p_before_settlement_acknowledgement') && str_contains($intakeService, 'dzn_phase_2a2p_occurrence_locked') && str_contains($intakeService, 'dzn_phase_2a2p_before_adjudication_finalization') && str_contains($intakeService, 'schedule versions -> attendance case') && str_contains($read('platform/src/Core/Application/CanonicalLessonDeliveryService.php'), 'public function assertEffectiveDeliveredOutcome(int $lessonId,int $expectedOutcomeId):int') && str_contains($read('platform/src/Core/Application/CanonicalLessonDeliveryService.php'), 'public function withEffectiveDeliveredOutcome(int $lessonId,int $expectedOutcomeId,callable $work):mixed') && str_contains($read('platform/src/Core/Application/CanonicalLessonDeliveryService.php'), 'root -> Lesson/schedule -> attendance case') && str_contains($intakeService, "caseById(\$caseId,true)") && str_contains($intakeService, "private function hydrateDurableCase") && str_contains($intakeService, 'identity root -> Lesson -> schedule'));
$check('administrative settlement intent is outcome-pinned before delegation and stale, unpinned or superseded intents cannot rebase delivery truth', str_contains($deliverySource, 'public function resolveDeliveredOutcomeForIntent(int $lessonId,int $expectedPredecessorId,array $input,string $rawKey,callable $validateIntent,callable $pinOutcome,?callable $validateSameIntentWinner=null):array') && str_contains($deliverySource, "if(!\$effective||\$effectiveId!==\$expectedPredecessorId)throw new \\InvalidArgumentException('stale_delivery_outcome');") && str_contains($deliverySource, '$validateIntent($effective,$lesson);') && str_contains($deliverySource, '$pinOutcome((int)$outcomeId,$predecessorId,$created);') && str_contains($deliverySource, 'if($beforeMutation!==null)$beforeMutation(CanonicalLessonDeliveryValidator::effective($outcomes),$lesson);') && str_contains($intakeService, 'resolveDeliveredOutcomeForIntent(') && str_contains($settlementSource, 'administrativeSettlementIntentOutcome') && str_contains($settlementSource, "if(\$pinnedAdminOutcomeId<1)throw new \\InvalidArgumentException('attendance_settlement_review_required');") && str_contains($settlementSource, "elseif(\$state==='settlement_pending'&&\$adminIntent)") && str_contains($intakeService, "'settlement_requested','settlement_pending',null,'administrative_settle_delivered'") && str_contains($intakeService, "if((string)\$hydrated->state!=='settlement_pending'||(int)\$hydrated->latest_decision_id!==\$intentDecisionId)") && str_contains($intakeService, "if((string)\$hydrated->state!=='settlement_pending'||(int)\$hydrated->latest_decision_id!==\$pinDecisionId)") && str_contains($intakeService, "if((string)\$case->state!=='settlement_pending'||(int)\$case->latest_decision_id!==\$intentDecisionId)") && str_contains($intakeService, 'recordSettlementResultWithinTransaction') && str_contains($intakeService, 'recordSettlementResult(int $caseId,int $outcomeId,int $expectedPinDecisionId=0,int $expectedAutomaticDecisionId=0)') && str_contains($intakeService, '&&(int)$latest->id===$expectedPinDecisionId;') && !str_contains($intakeService, "if(\$existing&&\$state==='settled')return (int)\$existing->result_decision_id;") && str_contains($intakeService, "||(\$adminIntent&&\$message==='attendance_settlement_not_pending')"));
$check('adjudication command identity is persisted with the initial intent and exact replay resumes or refuses without fresh authority', str_contains($intakeService, "'adjudicate',\$facts,\$case,null,'settlement_pending',\$intentDecision") && str_contains($intakeService, 'dzn_phase_2a2p_after_adjudication_intent') && str_contains($intakeService, 'dzn_phase_2a2p_before_delivery_intent_resolution') && str_contains($intakeService, 'private function resumeAdjudicationCommand') && str_contains($intakeService, 'private function continueAdministrativeSettleDelivered') && str_contains($intakeService, 'private function finalizeAdministrativeSettleDelivered') && str_contains($intakeService, 'private function continueAdministrativeNonDelivery') && str_contains($intakeService, 'private function replayAdjudicationCommand') && str_contains($intakeService, 'validateAdjudicationCommand') && str_contains($intakeService, "if(\$error->getMessage()==='stale_delivery_outcome')throw new \\InvalidArgumentException('attendance_settlement_review_required');") && !str_contains($intakeService, "insertCommand(\$digest,\$payload,'adjudicate',\$facts,\$hydrated") && !str_contains($intakeService, "insertCommand(\$digest,\$payload,'adjudicate',\$facts,\$case,null,'settled'"));
$check('administrative finalization revalidates its original intent under the canonical lock before appending settled truth', str_contains($intakeService, 'before_adjudication_finalization') && str_contains($intakeService, 'withEffectiveDeliveredOutcome') && str_contains($intakeService, "if((string)\$hydrated->state!=='settlement_pending'||(int)\$hydrated->latest_decision_id!==\$pinDecisionId)") && str_contains($settlementSource, 'assertEffectiveDeliveredOutcome($lessonId,$settledOutcomeId)'));
$check('review and non-delivery adjudications bind their exact predecessor, atomically pin the published outcome and revalidate at finalization', str_contains($deliverySource, 'public function resolveAdjudicatedOutcomeForIntent(int $lessonId,string $outcomeCode,int $expectedPredecessorId,array $input,string $rawKey,callable $validateIntent,callable $pinOutcome):array') && str_contains($deliverySource, 'public function withEffectiveOutcome(int $lessonId,int $expectedOutcomeId,string $expectedOutcomeCode,callable $work):mixed') && str_contains($intakeService, 'resolveAdjudicatedOutcomeForIntent(') && str_contains($intakeService, "withEffectiveOutcome((int)\$case->lesson_id,\$pinnedOutcomeId,\$outcomeCode,function()") && str_contains($intakeService, "'settlement_requested','settlement_pending',null,'administrative_'.\$outcome") && str_contains($intakeService, "'admin_adjudication',\$state,null,'administrative_'.\$outcome,array(),\$now,\$actor,\$pinnedOutcomeId)") && str_contains($intakeService, 'recordedAdministrativeNonDeliveryResult') && !str_contains($intakeService, 'publishPhaseOutcome'));
$check('the exact pending settlement pin is revalidated inside the guarded Lesson completion transaction before lifecycle evidence or Finance capture', str_contains($settlementSource, 'assertAdministrativePinAuthoritative') && str_contains($settlementSource, 'dzn_phase_2a2p_before_lesson_completion') && str_contains($settlementSource, '$deliveredOutcomeId,$completionGuard);') && str_contains($settlementSource, '// Revalidate again before Finance orchestration') && str_contains($settlementSource, 'assertAdministrativePinAuthoritative($caseId,$adminPinDecisionId,$deliveredOutcomeId,false);') && str_contains($lessonAuthoritySource, 'public function completeDelivered(int $lessonId,string $expectedState,array $evidence,string $key,int $expectedOutcomeId,?callable $attendanceGuard=null):array') && str_contains($lessonAuthoritySource, 'if($attendanceGuard!==null)$attendanceGuard($id,$lesson,$history);') && str_contains($settlementSource, "array('administrative_settle_delivered','administrative_review_required','administrative_teacher_non_delivery')"));
$check('automatic settlement carries assessment identity and exact predecessor into mutation and exact same-pin concurrent winner converges without repeated Finance', str_contains($settlementSource, 'predecessor_outcome_id') && str_contains($settlementSource, 'resolveDeliveredOutcomeForIntent(') && str_contains($settlementSource, 'assertAutomaticAssessmentAuthoritative') && str_contains($settlementSource, 'dzn_phase_2a2p_before_completion_check') && str_contains($settlementSource, 'isExactSettledConvergence') && str_contains($settlementSource, 'convergedSettlementResult') && str_contains($settlementSource, '$enteredSettled&&$lessonWasCompleted') && str_contains($intakeService, 'settledPinConvergenceResult') && str_contains($deliverySource, 'stale_delivery_outcome'));
$check('automatic fallback reassessment revalidates latest decision under lock and convergence/acknowledgement bind the attempted pin', str_contains($intakeService, 'private function reconcilePendingCaseAssessment') && str_contains($intakeService, '$adminPending||$expectedMismatch||$nonAutomaticKind') && str_contains($intakeService, 'private function administrativePendingPinId') && str_contains($intakeService, '&&(int)$latest->decision_sequence===(int)$pin->decision_sequence+1') && str_contains($intakeService, 'expectedPinDecisionId') && str_contains($settlementSource, '||(int)$latest->decision_sequence!==(int)$pin->decision_sequence+1)return false;') && str_contains($settlementSource, '?int $expectedPinDecisionId=null,?int $expectedAutomaticDecisionId=null') && str_contains($settlementSource, '$attemptedPin!==null?true:$this->isAdministrativeSettlementIntent($latestDecision)') && str_contains($settlementSource, 'private function exactAutomaticSettlementOutcome') && str_contains($settlementSource, 'if($expectedAutomaticDecisionId!==null&&$adminIntent)') && str_contains($settlementSource, '$this->exactAutomaticSettlementOutcome($caseId,(int)$expectedAutomaticDecisionId,false)') && str_contains($intakeService, '&&$expectedAutomaticDecisionId>0') && str_contains($intakeService, "&&in_array(\$kind,array('assessment','anomaly_opened','late_evidence_review'),true)") && str_contains($intakeService, '&&(int)$latest->decision_sequence===(int)$attempt->decision_sequence+1') && str_contains($intakeService, 'settleDelivered((int)$case->id,false,null,$assessmentDecisionId)') && str_contains($intakeService, "recordSettlementResult((int)\$case->id,(int)\$settlement['outcome_id'],0,\$assessmentDecisionId)"));
$check('concurrent automatic settlement proves exact attempted-assessment delivery ownership before converging or refusing', str_contains($deliverySource, '?callable $validateSameIntentWinner=null') && str_contains($deliverySource, "'operation'=>'converge_same_intent'") && str_contains($deliverySource, '(string)($winnerCommand->command_domain??\'\')!==self::DOMAIN') && str_contains($deliverySource, '(int)($winnerCommand->result_outcome_id??0)!==$effectiveId') && str_contains($deliverySource, "hash_equals((string)(\$winnerCommand->evidence_reference_digest??''),(string)\$intent['evidence_reference_digest'])") && str_contains($settlementSource, "'attendance-settlement-outcome-'.\$uid.'-d'.\$automaticDecisionId") && str_contains($settlementSource, "'attendance-settlement-correct-'.\$uid.'-'.\$automaticPredecessorId.'-d'.\$automaticDecisionId") && str_contains($settlementSource, 'private function assertAutomaticAssessmentPendingOrExactWinner') && str_contains($settlementSource, 'if($expectedAutomaticDecisionId!==null)throw new CanonicalAttendanceSettlementPredecessorConflictException') && str_contains($settlementSource, 'CanonicalAttendanceSettlementPredecessorConflictException') && str_contains($intakeService, 'if($error instanceof CanonicalAttendanceSettlementPredecessorConflictException)') && str_contains($intakeService, 'private function reconcilePendingCaseAssessment') && str_contains($read('platform/src/Core/Application/CanonicalAttendanceSettlementPredecessorConflictException.php'), 'extends \\InvalidArgumentException'));
$check('automatic correction and completion races prove exact same-assessment winner and shared evidence time', str_contains($deliverySource, 'private function sameIntentWinnerCommandMatches') && str_contains($deliverySource, "if((string)(\$winnerCommand->operation??'')!=='correct_outcome'") && str_contains($deliverySource, '||(int)$winnerCommand->supersedes_outcome_id!==$expectedPredecessorId') && str_contains($deliverySource, '||(int)($winnerCommand->expected_outcome_id??0)!==$expectedPredecessorId)return false;') && str_contains($deliverySource, '&&($predecessor->applicable_slot??null)===null') && str_contains($deliverySource, '&&(int)($predecessor->superseded_by_outcome_id??0)===$effectiveId;') && str_contains($deliverySource, 'public function deliveredOutcomeEvidenceTime(int $lessonId,int $expectedOutcomeId):string') && str_contains($settlementSource, "'evidence_at'=>\$this->delivery->deliveredOutcomeEvidenceTime(\$lessonId,\$deliveredOutcomeId)"));
$check('legacy-backed scoped assessment readback separates decision-time corroboration from live changes while preserving tamper refusal', str_contains($ruleSource, 'legacyCorroborationMarker') && str_contains($ruleSource, 'legacyCorroborationScopes') && str_contains($ruleSource, 'dechex(hexdec') && str_contains($intakeService, 'legacyCorroborationMarker') && str_contains($intakeService, "_l'.") && str_contains($readServiceSource, 'legacy_corroboration_status') && str_contains($readServiceSource, 'legacy_corroboration_changed') && str_contains($readServiceSource, 'legacy_corroboration_decision_proven') && str_contains($readServiceSource, 'legacy_meet_evidence') && str_contains($readServiceSource, 'canonical_attendance_integrity_conflict') && str_contains($readServiceSource, 'legacyCompatible') && str_contains($readServiceSource, 'if($recordedOverlap!==(int)$decisionAssessment'));
$check('booking join authorization carries its exact classroom, confirmation version and sealed reference projection into claim persistence', str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetClassroomJoinService.php'), 'public function authorisedBookingJoin') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetClassroomJoinService.php'), "'confirmation_version'=>\$confirmationVersion") && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetClassroomJoinService.php'), "'reference_id'=>\$opened['reference_id']") && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetClassroomJoinService.php'), 'openVerifiedClassroomReference') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetClassroomJoinService.php'), 'dzn_meet_booking_join_before_reference_open') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetClassroomJoinService.php'), "if((string)(\$classroom->starts_at_utc??'')!==(string)\$row->starts_at_utc") && str_contains($read('platform/src/Integrations/BookingClassJoinService.php'), 'public function resolveTarget') && str_contains($read('platform/src/Integrations/BookingClassJoinService.php'), 'authorisedBookingJoin($confirmationUid,$role)') && str_contains($read('platform/src/Integrations/BookingClassJoinService.php'), "'reference_id'=>(int)\$central['reference_id']") && str_contains($read('platform/src/Integrations/BookingClassJoinController.php'), 'resolveTarget(') && str_contains($read('platform/src/Integrations/BookingClassJoinController.php'), 'MeetAttendanceClaimService::forAuthorizedBookingJoin') && !str_contains($read('platform/src/Integrations/BookingClassJoinController.php'), 'forBookingUid') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceClaimService.php'), 'public static function forAuthorizedBookingJoin') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceClaimService.php'), 'recordAuthorizedBooking') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceClaimService.php'), 'authorizedBookingBindingCurrent') && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceClaimService.php'), "(int)(\$reference->id??0)!==\$referenceId") && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceClaimService.php'), "parseClaimBindingDetail((string)(\$claim->provider_detail??''))") && str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceClaimService.php'), "claimBindingDetail(\$bookingConfirmationVersion,\$bookingReferenceId)") && !str_contains($read('platform/src/Integrations/GoogleWorkspace/MeetAttendanceClaimService.php'), 'public static function forBookingUid'));
$check('provider receipt context binds verified scope while generic deliveries stay review-only and legacy receipts corroborate immutable evidence', str_contains($providerIngestSource, "\$context['provider_scope_key']") && str_contains($providerIngestSource, "\$context['provenance_reference']") && str_contains($providerIngestSource, 'contextFacts($facts,$lessonId,$scheduleVersionId,false)') && str_contains($providerIngestSource, "'provider_scope_verified'=>false") && str_contains($providerIngestSource, "'provider_scope_key'=>''") && str_contains($providerIngestSource, 'legacyProviderEventProof') && str_contains($providerIngestSource, 'legacy_handoff_evidence_unverified') && str_contains($providerIngestSource, 'deferredLegacyReceipt'));
$check('historical attendance read compatibility binds to stored assessment format metadata, not raw evidence rows', str_contains($readServiceSource, "array('automatically_eligible','review')") && str_contains($readServiceSource, "array('scoped_automatically_eligible','scoped_review')") && str_contains($readServiceSource, "'/^scoped_(?:automatically_eligible|review)_l([a-f0-9]{16})$/D'") && str_contains($readServiceSource, 'if($latestAssessmentDecision!==null&&!$historicalAssessmentFormat&&!$unmarkedScopedAssessment&&!$markedAssessmentFormat)') && str_contains($readServiceSource, 'if(!$reassessmentMatchesRecorded&&!$historicalAssessmentFormat&&!$legacyMeetEvidence)') && str_contains($readServiceSource, "if(\$recordedOverlap!==(int)\$decisionAssessment['seconds'])throw new \\InvalidArgumentException('canonical_attendance_integrity_conflict')") && str_contains($intakeService, "scoped_'.(\$eligible?'automatically_eligible':'review')"));
$check('attendance never writes completion directly', !str_contains($attendance, 'completed_at') && !str_contains($attendance, 'lifecycle_state'));
$diagnostics = $read('platform/src/Core/Application/Diagnostics/DiagnosticRegistry.php');
$check('attendance health never queries a resolution column the append-only conflict ledger does not have', !str_contains($diagnostics, 'canonical_attendance_conflicts WHERE resolved_at') && str_contains($diagnostics, 'unresolvedConflictCount'));
$check('unresolved conflicts are counted through the owning case state', str_contains($attendanceRepository, 'function unresolvedConflictCount') && str_contains($attendanceRepository, "k.state NOT IN ('confirmed','resolved','closed','cancelled')"));
$check('unattended Meet ingestion uses the narrow provider-evidence actor', str_contains($attendance, 'ProviderEvidenceSystemActor::run') && !str_contains($attendance, "current_user_can('dzn_ingest_canonical_attendance_evidence')"));
$check('signed-in Meet accounts use the canonical identity-registry digest', str_contains($attendance, 'CanonicalAttendanceIdempotency::evidence($account)') && !str_contains($attendance, "hash('sha256','dzn-meet-account:"));
$check('booking classrooms enter the introductory settlement adapter', str_contains($attendance, 'booking_confirmation_id') && str_contains($attendance, 'MeetIntroAttendanceService') && str_contains($attendance, 'settleClassroom'));
$introAttendance = $read('platform/src/Integrations/GoogleWorkspace/MeetIntroAttendanceService.php');
$check('introductory settlement reuses the locked attendance rule', str_contains($introAttendance, 'IntroAttendanceEvidenceService') && str_contains($introEvidence, 'CanonicalAttendanceRule::presence') && str_contains($introAttendance, 'CanonicalAttendanceRule::THRESHOLD_SECONDS') && str_contains($introAttendance, 'CanonicalAttendanceRule::window'));
$check('introductory settlement re-reads durable sessions and uses one captured occurrence organizer exclusion decision', str_contains($introEvidence, 'meet_participant_sessions') && str_contains($introEvidence, 'assessmentForRecords(object $confirmation,array $records,array $liaisonDigests)') && str_contains($introEvidence, 'never rereads the registry') && str_contains($introEvidence, 'CanonicalAttendanceRule::presence') && str_contains($introAttendance, '$this->organizer->forOccurrence(') && str_contains($introAttendance, '$this->organizer->liaisonMap($organizerState)') && str_contains($introAttendance, "do_action('dzn_meet_intro_organizer_state_resolved'") && !str_contains($introEvidence, '->liaisonDigests('));
$check('introductory settlement binds rescheduled provider evidence to the current occurrence', str_contains($introEvidence, 'conferenceRecordsForClassroom') && str_contains($introEvidence, 'introRescheduleHistory') && str_contains($introEvidence, 'bindConferenceRecords') && str_contains($introEvidence, 'confirmation_version') && str_contains($introEvidence, 'historyComplete') && str_contains($introEvidence, 'stampOccurrenceVersion') && str_contains($introEvidence, 'assessmentForSessionsByConference'));
$check('introductory settlement waits for the post-class window', str_contains($introAttendance, "array('state'=>'window_open'") && str_contains($introAttendance, 'window_end_utc'));
$check('introductory settlement requires the reconciled conference record', str_contains($introAttendance, "array('state'=>'conference_record_required'"));
$check('introductory settlement rejects an inactive or non-reconcilable classroom', str_contains($introAttendance, "array('state'=>'classroom_not_reconcilable'"));
$check('introductory settlement never replaces a manual outcome', str_contains($introAttendance, "array('state'=>'already_recorded'"));
$check('introductory settlement records only through the provider actor and prep service', str_contains($introAttendance, 'ProviderEvidenceSystemActor::run') && str_contains($introAttendance, 'recordProviderDelivered'));
$check('introductory settlement leaves an idempotent audit event', str_contains($introAttendance, "event_type'=>'intro_attendance.auto_delivered'") && str_contains($introAttendance, "reason_code'=>'provider_evidence_delivered'"));
$recordingService = $read('platform/src/Integrations/GoogleWorkspace/MeetRecordingService.php');
$check('booking classrooms reconcile their official conference record', str_contains($recordingService, 'booking_confirmation_id') && str_contains($recordingService, 'classroom_without_lesson'));
$postIntro = $read('platform/src/Core/Application/PostIntroPreparationService.php');
$check('post-intro exposes one provider-delivered seam', str_contains($postIntro, 'public function recordProviderDelivered') && str_contains($postIntro, "SOURCE_PROVIDER = 'provider_evidence'"));
$check('provider-delivered validates the rule, threshold, occurrence and both participants', str_contains($postIntro, 'CanonicalAttendanceRule::RULE_VERSION') && str_contains($postIntro, 'THRESHOLD_SECONDS') && str_contains($postIntro, 'intro_attendance_occurrence_mismatch') && str_contains($postIntro, 'intro_attendance_participant_roles_required'));
$integrationSettings = $read('platform/src/Admin/Controller/IntegrationControlPlaneController.php');
$check('Google settings surface automatic-attendance readiness and mapping recovery', str_contains($integrationSettings, 'Automatic attendance:') && str_contains($integrationSettings, 'provision_attendance_actor') && str_contains($integrationSettings, 'map_account'));
$providerActor = $read('platform/src/Core/Application/ProviderEvidenceSystemActor.php');
$settlementActor = $read('platform/src/Core/Application/CanonicalAttendanceSettlementSystemActor.php');
$check('provider-evidence actor is explicitly provisioned and least-privileged', str_contains($providerActor, 'public static function provision') && str_contains($providerActor, "ROLE='dzn_provider_evidence'") && str_contains($providerActor, 'provider_evidence_system_actor_unauthorized'));
$check('provider-evidence actor never gains lesson settlement capabilities', !str_contains($providerActor, 'dzn_manage_canonical_lesson_delivery') && !str_contains($providerActor, 'dzn_manage_canonical_lessons'));
$settlementCaps = substr($settlementActor, strpos($settlementActor, 'CAPABILITIES=array('), strpos($settlementActor, 'FORBIDDEN_CAPABILITIES') - strpos($settlementActor, 'CAPABILITIES=array('));
$check('settlement actor is explicitly provisioned and least-privileged', str_contains($settlementActor, 'public static function provision') && str_contains($settlementActor, "ROLE='dzn_attendance_settlement'") && str_contains($settlementActor, 'attendance_settlement_system_actor_unauthorized') && !str_contains($settlementCaps, 'dzn_manage_canonical_attendance_review'));
$settlementUserId = substr($settlementActor, strpos($settlementActor, 'private static function userId'));
$check('settlement actor fails closed on marker, role, direct-grant and allcap tampering', str_contains($settlementUserId, "get_user_meta(\$userId,self::USER_MARKER,true)!=='1'") && str_contains($settlementUserId, '$roles!==array(self::ROLE)') && str_contains($settlementUserId, '$user->caps') && str_contains($settlementUserId, '$user->allcaps') && str_contains($settlementUserId, 'FORBIDDEN_CAPABILITIES'));
$check('Meet settlement is handed off to the narrow settlement actor after Phase-P admission', str_contains($attendance, 'CanonicalAttendanceSettlementSystemActor::run') && str_contains($attendance, 'settlePending(') && str_contains($attendance, 'attendance_settlement_actor_unconfigured') && str_contains($attendance, "'mapping_state'=>'settlement_pending'"));
$check('Meet CLI exposes explicit attendance actor provisioning and settlement recovery', str_contains($cli, 'provision_attendance_actor') && str_contains($cli, 'Provider evidence actor') && str_contains($cli, 'CanonicalAttendanceSettlementSystemActor::provision') && str_contains($cli, 'settle_pending'));
$statusStart = strpos($cli, 'public function status():void');
$statusEnd = strpos($cli, 'public function provision_attendance_actor');
$statusBody = $statusStart !== false && $statusEnd !== false ? substr($cli, $statusStart, $statusEnd - $statusStart) : '';
$check('Meet CLI status is credential-safe and never reads OAuth health or prints the organizer email', $statusBody !== '' && !str_contains($statusBody, 'GoogleWorkspaceOAuthService') && !str_contains($statusBody, '->health()') && !str_contains($statusBody, 'organizer_email') && str_contains($statusBody, 'Provider evidence actor') && str_contains($statusBody, 'Settlement actor'));
$check('Meet CLI can provision only the missing settlement actor while verifying the provider actor remains configured', str_contains($cli, "[--settlement-only]") && str_contains($cli, "\$settlementOnly=!empty(\$assoc['settlement-only'])") && str_contains($cli, 'ProviderEvidenceSystemActor::isConfigured()') && str_contains($cli, 'Provider evidence actor remains ready') && str_contains($cli, "\$providerId=\$settlementOnly?null:ProviderEvidenceSystemActor::provision()"));
$check('Google settings health reports settlement actor readiness and pending settlements', str_contains($integrationSettings, 'settlement actor ready') && str_contains($integrationSettings, 'Pending settlements:') && str_contains($integrationSettings, 'pendingSettlementCount'));
$check('the workspace worker converges stale settlement_pending cases under the settlement actor', str_contains($workerSource, 'CanonicalAttendanceSettlementSystemActor::run') && str_contains($workerSource, 'reconcilePendingSettlements') && str_contains($workerSource, 'dzn_meet_attendance_settlement_skipped'));
$check('Meet CLI exposes a read-only signed-in participant account listing', str_contains($cli, 'participant_accounts') && str_contains($cli, 'listParticipants') && str_contains($cli, "type='signedin'"));
$alertService = $read('platform/src/Integrations/GoogleWorkspace/MeetAlertService.php');
$check('recording failure alerts remain administrator-only', str_contains($alertService, "get_option('admin_email')") && !str_contains($alertService, 'NotificationCatalogue') && !str_contains($alertService, 'PortalNotificationRecorder') && str_contains($recordingService, 'new MeetAlertService('));
$check('alert resolution is atomic and serialized: locks the open row, prunes previous resolved rows, conditions transition on open state and rolls back on failure', str_contains($alertService, 'resolveAlert($classroomId,$code') && str_contains($repository, 'function resolveAlert') && str_contains($repository, "state='open' ORDER BY id ASC LIMIT 1 FOR UPDATE") && str_contains($repository, "state='resolved'") && str_contains($repository, "array('id'=>(int)\$open->id,'state'=>'open')") && str_contains($repository, '$this->rollback();'));

$migration = $read('platform/src/Core/Infrastructure/Migration/Migrator.php');
$check('migration 068 is wired', str_contains($migration, '068_google_meet_classroom_authority'));
$check('migration 073 creates the private Teacher lesson-note store', str_contains($migration, '073_teacher_lesson_notes') && str_contains($migration, 'teacher_lesson_notes'));
foreach (array('meet_workspace_connections','meet_workspace_credentials','meet_workspace_authorizations','meet_classrooms','meet_classroom_references','meet_classroom_events','meet_conference_records','meet_recording_artifacts','meet_recording_access_events','meet_participant_sessions','meet_recording_alerts') as $table) {
    $check('migration creates ' . $table, str_contains($migration, $table));
}
$check('Meet storage rejects plaintext provider secrets', str_contains($migration, "Meet classroom storage must not persist plaintext provider secrets"));
$check('Meet evidence is append-only', str_contains($migration, "Meet classroom evidence must be append-only"));
$check('recording privacy state is persisted', str_contains($migration, 'privacy_state varchar(24)') && str_contains($migration, 'privacy_checked_at'));
$check('co-host readiness state is persisted', str_contains($migration, 'cohost_state varchar(24)') && str_contains($migration, 'cohost_exception_reason'));
$check('recording access audit is persisted', str_contains($migration, 'meet_recording_access_events'));
$check('playback policy has no broad administrator bypass', !str_contains($playback, 'manage_options') || str_contains($playback, 'MeetRecordingAccessService'));

$onboarding = $read('theme/template-parts/teacher-portal/onboarding.php');
$check('Teacher onboarding no longer requests Google authorization', !str_contains($onboarding, 'dzn_google_connect') && !str_contains($onboarding, 'google_action_url') && !str_contains($onboarding, 'اتصال Google Calendar'));
$check('Teacher onboarding states the classroom is centrally managed', str_contains($onboarding, 'به‌صورت متمرکز توسط دلنوازان'));
$account = $read('theme/template-parts/teacher-portal/account.php');
$check('Teacher settings no longer render the Google connection card', !str_contains($account, 'google-settings') && !str_contains($account, 'google_action_url'));
$attention = $read('theme/template-parts/teacher-portal/attention.php');
$check('Teacher acceptance copy no longer claims a personal Google event is required', !str_contains($attention, 'رویداد Google Calendar و پیوند Meet ساخته می‌شود'));

$teacherOnboarding = $read('platform/src/Core/Application/TeacherOnboardingService.php');
$check('Teacher activation does not require a Google grant', str_contains($teacherOnboarding, "'ready_for_activation' => \$profile && \$availability"));
$check('Teacher progress reports a centrally managed classroom', str_contains($teacherOnboarding, "'google_state' => 'managed_centrally'"));
$workspace = $read('platform/src/Core/Application/TeacherOnboardingWorkspaceReadService.php');
$check('Admin blockers no longer require a Teacher Google account', !str_contains($workspace, 'Google Calendar account is not connected'));

$actions = $read('theme/template-parts/components/classroom-actions.php');
$check('Teacher portal action opens the branded entry page', str_contains($actions, "home_url( '/music-classroom/' )") && str_contains($actions, "'Android' ) !== false ? '_self' : '_blank'"));
$check('Teacher portal action is labelled Google Meet', str_contains($actions, 'ورود به کلاس Google Meet'));
$check('Student portal action posts straight to the authenticated join controller', str_contains($actions, "'student' === \$role") && str_contains($actions, 'dzn_student_join_class') && str_contains($actions, 'dzn_student_join_booking_class'));
$check('Student join is one navigation instead of a branded intermediate window', str_contains($actions, '<form class="dzn-classroom-actions__form" method="post"'));
$check('portal classroom action contains no LiveKit action', !str_contains($actions, 'livekit'));
$check('portal classroom action never renders a Meet URL', !str_contains($actions, 'meet.google.com'));

$routes = $read('theme/inc/routes.php');
$check('classroom route renders the Meet entry template', str_contains($routes, "template-parts/classroom/meet"));
$check('classroom route no longer loads the LiveKit SDK', !str_contains($routes, 'livekit-client.umd.min.js'));
$meetTemplate = $read('theme/template-parts/classroom/meet.php');
$check('branded entry page shows teacher and student names', str_contains($meetTemplate, '$teacher_name') && str_contains($meetTemplate, '$student_name'));
$check('branded entry page shows scheduled lesson information', str_contains($meetTemplate, '$date_label') && str_contains($meetTemplate, '$time_label'));
$check('branded entry page gives Teachers entry troubleshooting guidance', str_contains($meetTemplate, 'اگر ورود به کلاس مشکل داشت') && str_contains($meetTemplate, 'واتس‌اپ'));
$check('branded entry page gives Teachers sound troubleshooting guidance', str_contains($meetTemplate, 'اگر صدا مشکل داشت') && str_contains($meetTemplate, 'Noise suppression'));
$check('branded entry page requires Teachers to confirm completion', str_contains($meetTemplate, 'پس از پایان کلاس') && str_contains($meetTemplate, 'تأیید برگزاری و حضور'));
$check('branded entry page states automated Meet capture is disabled pending consent controls', str_contains($meetTemplate, 'ضبط خودکار کلاس تا زمان تأیید کامل کنترل‌های رضایت و توقف ضبط غیرفعال است') && str_contains($meetTemplate, 'کلاس‌ها عادی برگزار می‌شوند'));
$check('branded entry page does not instruct Teachers to start manual recording', !str_contains($meetTemplate, 'شروع ضبط') && !str_contains($meetTemplate, 'Recording ←'));
$check('branded entry page posts to the authenticated join controller', str_contains($meetTemplate, 'wp_create_nonce') && str_contains($meetTemplate, 'admin-post.php'));
$check('Teacher pre-class page reads the canonical briefing service', str_contains($meetTemplate, 'TeacherClassroomBriefingReadService'));
$check('Teacher pre-class page shows the previous private note and term timeline', str_contains($meetTemplate, 'یادداشت جلسهٔ گذشته') && str_contains($meetTemplate, 'خط زمانی ترم هنرجو'));
$check('Teacher finish page saves a private note through the nonce controller', str_contains($meetTemplate, 'dzn_teacher_save_class_note') && str_contains($meetTemplate, 'note_text'));
$check('Teacher finish page confirms attendance through the existing delivery authority', str_contains($meetTemplate, "\$completion['action_url']") && str_contains($meetTemplate, 'تأیید برگزاری و حضور'));
$check('Student page never renders the Teacher note form', str_contains($meetTemplate, "'teacher' === \$role"));
$briefingService = $read('platform/src/Core/Application/TeacherClassroomBriefingReadService.php');
$check('Briefing delegates attendance confirmation to the canonical delivery action', str_contains($briefingService, 'dzn_teacher_report_delivery'));
$check('Briefing declares the unresolved attendance case states', str_contains($briefingService, "UNRESOLVED_ATTENDANCE=array('open','ready_for_review','settlement_pending')"));
if (!function_exists('add_query_arg')) {
    function add_query_arg(string $key = '', mixed $value = '', string $url = ''): string { return $url !== '' ? $url : 'https://example.test/'; }
}
if (!function_exists('home_url')) {
    function home_url(string $path = ''): string { return 'https://example.test' . $path; }
}
$wpdb = new class {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public function prepare(string $sql, mixed ...$args): string { return $sql; }
    public function get_results(string $sql, mixed $mode = null): array { return array(); }
};
require_once $root . '/platform/src/Core/Application/TeacherClassroomBriefingReadService.php';
$briefingReflection = new ReflectionClass(\Delnavazan\Platform\Core\Application\TeacherClassroomBriefingReadService::class);
$briefingProbe = $briefingReflection->newInstanceWithoutConstructor();
$attentionMethod = $briefingReflection->getMethod('attention');
$attentionMethod->setAccessible(true);
$briefingNow = time();
$briefingTimeline = array(
    array(
        'lesson_id' => 1, 'lesson_uid' => '01ARZ3NDEKTSV4RRFFQ69G5FAA', 'reference_code' => 'LESSON-OPEN',
        'sequence' => 1, 'lesson_kind' => 'regular', 'lifecycle_state' => 'authorised',
        'starts_at_utc' => gmdate('Y-m-d H:i:s', $briefingNow - 7200), 'ends_at_utc' => gmdate('Y-m-d H:i:s', $briefingNow - 5400),
        'schedule_timezone' => 'UTC', 'delivery_outcome' => '', 'attendance_state' => 'open', 'is_current' => false,
    ),
    array(
        'lesson_id' => 2, 'lesson_uid' => '01ARZ3NDEKTSV4RRFFQ69G5FAB', 'reference_code' => 'LESSON-EMPTY',
        'sequence' => 2, 'lesson_kind' => 'regular', 'lifecycle_state' => 'authorised',
        'starts_at_utc' => gmdate('Y-m-d H:i:s', $briefingNow - 3600), 'ends_at_utc' => gmdate('Y-m-d H:i:s', $briefingNow - 1800),
        'schedule_timezone' => 'UTC', 'delivery_outcome' => '', 'attendance_state' => '', 'is_current' => false,
    ),
);
$briefingItems = $attentionMethod->invoke($briefingProbe, 1, 1, 1, $briefingTimeline, '');
$briefingRefs = array_column($briefingItems, 'lesson_reference');
$check('Briefing does not throw on the ended-lesson timeline branch', is_array($briefingItems));
$check('Briefing surfaces an ended lesson with no delivery outcome as unconfirmed', in_array('LESSON-EMPTY', $briefingRefs, true));
$check('Briefing does not duplicate a lesson that already has an unresolved attendance case', !in_array('LESSON-OPEN', $briefingRefs, true));

foreach (array('puppeteer','selenium','playwright','chrome-devtools','javascript:') as $forbidden) {
    $check('no browser automation or UI injection: ' . $forbidden, !str_contains(strtolower($service), $forbidden) && !str_contains(strtolower($recording), $forbidden));
}

foreach (array('LiveKitClassroomAuthorizer.php','LiveKitLaunchController.php','LiveKitJwtIssuer.php') as $archived) {
    $check('archived LiveKit source remains: ' . $archived, is_file($root . '/platform/src/Integrations/LiveKit/' . $archived));
}

// Studio sound / noise cancellation is a per-account, per-device Meet setting. The Meet API v2
// SpaceConfig has no audio field and the Admin console has no policy, so the classroom page is the
// only place the participant can act. Keep the pre-join card, in front of the join control.
$classroom = $read('theme/template-parts/classroom/meet.php');
$check('the classroom page carries the pre-join sound check', str_contains($classroom, 'dzn-meet-entry__sound-check'));
$check('the sound check names Studio sound', str_contains($classroom, 'Studio sound'));
$check('the sound check names noise cancellation', str_contains($classroom, 'Noise cancellation') || str_contains($classroom, 'حذف نویز'));
$check('the sound check gives the Meet settings path', str_contains($classroom, 'Settings') && str_contains($classroom, 'Audio'));
$check('the sound check says the academy cannot switch it off remotely', str_contains($classroom, 'نمی‌تواند آن را از راه دور'));
$check('the sound check says the setting is per account and per device', str_contains($classroom, 'هر حساب و هر دستگاه'));
$soundAt = strpos($classroom, 'dzn-meet-entry__sound-check');
$joinAt = strpos($classroom, 'data-dzn-meet-join');
$check('the sound check appears before the join control', $soundAt !== false && $joinAt !== false && $soundAt < $joinAt);
$runbook = $read('docs/MEET-RECORDING-RUNBOOK.md');
$check('the runbook records that the Meet API has no audio field', str_contains($runbook, 'SpaceConfig') && str_contains($runbook, 'no audio, noise-cancellation or Studio sound field'));
$check('the runbook records the per-device caveat', str_contains($runbook, 'per account *and* per device'));

// A participant must never be handed a host-gated Calendar space when the central classroom is
// unusable: that link opens Google's own waiting room, and only a human on the organizer account
// can admit from it. The join resolver repairs the classroom at the moment of need (a reschedule
// hook or a co-host assignment may have failed out of band) and then fails closed.
$joinResolver = $read('platform/src/Integrations/GoogleWorkspace/MeetClassroomJoinService.php');
$check('the join resolver proves the participant before any repair', str_contains($joinResolver, 'authorisedLessonContext'));
$check('the join resolver repairs a missing or stale classroom at join time', str_contains($joinResolver, 'repairLessonClassroom') && str_contains($joinResolver, 'ensureForLesson'));
$check('a join-time repair only runs when the central organizer is configured', str_contains($joinResolver, 'GoogleWorkspaceClassroomService::configured()'));
$check('an unusable central classroom fails closed instead of falling back', str_contains($joinResolver, "throw new \\InvalidArgumentException('portal_capability_unknown')"));
$check('a failed join-time repair raises one operator alert per classroom', str_contains($joinResolver, 'meet_classroom_not_ready_at_join') && str_contains($joinResolver, 'meet_classroom_missing_at_join'));
$check('a successful join clears the stale join alerts', str_contains($joinResolver, 'clearJoinAlerts'));
$teacherJoin = $read('platform/src/Integrations/TeacherClassJoinService.php');
$studentJoin = $read('platform/src/Integrations/StudentClassJoinService.php');
$check('the Teacher join uses the repairing resolver', str_contains($teacherJoin, "resolveForLesson(\$lessonUid,\$scheduleUid,'teacher')"));
$check('the Student join uses the repairing resolver', str_contains($studentJoin, "resolveForLesson(\$lessonUid,\$scheduleUid,'student')"));
$check('the Teacher join never serves a legacy link on top of a central row', !str_contains($teacherJoin, "hasActiveClassroomForLessonUid(\$lessonUid))throw"));
$check('the Student join never serves a legacy link on top of a central row', !str_contains($studentJoin, "hasActiveClassroomForLessonUid(\$lessonUid))throw"));
$teacherController = $read('platform/src/Integrations/TeacherClassJoinController.php');
$studentController = $read('platform/src/Integrations/StudentClassJoinController.php');
$check('the Teacher portal explains a classroom that is not prepared', str_contains($teacherController, "'classroom_preparing'"));
$check('the Student portal explains a classroom that is not prepared', str_contains($studentController, "'classroom_preparing'"));
$check('both portals distinguish an unconfirmed co-host', str_contains($teacherController, "'cohost_blocked'") && str_contains($studentController, "'cohost_blocked'"));
$check('the Teacher portal has copy for the preparing state', str_contains($read('theme/inc/teacher-portal.php'), "'classroom_preparing'"));
$check('the Student schedule has copy for the preparing state', str_contains($read('theme/template-parts/portal/schedule.php'), "'classroom_preparing'"));
$check('a rescheduled class re-asserts its join policy', str_contains($read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomService.php'), 'syncSpaceAccess((int)$classroom->id)'));

// A space whose policy gates entry strands the participant in Google's own lobby, and a 200 on the
// PATCH is not proof that Google applied the policy. The space is therefore patched with an explicit
// entry point, read back, and reported as gated when it still is — at the hourly convergence and at
// the moment a participant presses Join.
$classroomRule = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomRule.php');
$classroomService = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceClassroomService.php');
$check('the space entry point defaults to open', str_contains($classroomRule, 'function entryPointAccess') && str_contains($classroomRule, 'DZN_MEET_ENTRY_POINT_ACCESS'));
$check('the space policy is patched with the entry point', str_contains($classroomService, "'entryPointAccess'=>\$entryPoint") && str_contains($classroomService, 'config.accessType,config.moderation,config.entryPointAccess'));
$check('an unsupported entry-point field degrades to the stable fields', str_contains($classroomService, "'entry_point_access_unsupported'"));
$check('the space policy is proved by reading it back', str_contains($classroomService, 'effectiveSpacePolicy') && str_contains($classroomService, 'getSpace('));
$check('a gated space is recorded as gated instead of converged', str_contains($classroomService, "'space_access_gated'"));
$check('a Join converges the space policy before serving the link', str_contains($joinResolver, 'convergeSpacePolicy'));
$check('a gated space at Join raises one operator alert', str_contains($joinResolver, 'meet_space_gated_at_join') && str_contains($joinResolver, 'spacePolicyDetail'));

// A stored "verified" is a verdict about one space, and the sealed reference is what produces the
// link. A classroom re-pointed at a different space (a failed legacy replacement, a resumed pending
// reference) must never serve that verdict to the new space: the class would wait at a door nobody
// inside can open, which is exactly the reported "everyone is waiting for the host" class.
$cohostRule = $read('platform/src/Integrations/GoogleWorkspace/MeetCoHostRule.php');
$repository = $read('platform/src/Integrations/GoogleWorkspace/GoogleWorkspaceRepository.php');
$check('a ready verdict is bound to the space it was proved for', str_contains($cohostRule, 'function spaceMatches') && str_contains($cohostRule, '($classroom->space_name'));
$check('the join resolver refuses a classroom whose reference opens another space', str_contains($joinResolver, 'MeetCoHostRule::spaceMatches($classroom,$references)'));
$check('the readiness row never reports a mismatched space as ready', str_contains($joinResolver, "'classroom_space_mismatch'"));
$check('the portal keeps the Join action so a mismatched space is repaired inline', str_contains($joinResolver, "==='classroom_space_mismatch'"));
$check('a ready row is not reused across a space change on lesson, booking and test paths', substr_count($classroomService, 'MeetCoHostRule::spaceMatches($existing,$references)') >= 3 && substr_count($classroomService, 'MeetCoHostRule::spaceMatches(') >= 5);
$check('test-session join URI also refuses a mismatched space', str_contains($classroomService, 'if($uri===null||!MeetCoHostRule::spaceMatches($classroom,$uri))throw new \\RuntimeException(\'meet_classroom_unavailable\')'));
$check('the active reference is read deterministically', str_contains($repository, 'FROM {$this->p}meet_classroom_references WHERE classroom_id=%d AND active_slot=1 ORDER BY id DESC'));
$check('the door is proved from the live member list', str_contains($classroomService, 'function proveDoor') && str_contains($classroomService, 'memberHoldsDoor'));
$check('a gated space without a co-host restores the membership', str_contains($classroomService, 'cohost_restored_at_join'));
$check('a gated space with nobody behind the door raises its own alert', str_contains($joinResolver, 'meet_space_door_unheld'));
$check('the organizer is requested from the join resolver for both roles', str_contains($joinResolver, 'MeetRecorderQueue::requestForLessonId'));
// Google starts a scheduled meeting for its organizer or for an invitee. A space COHOST can only
// admit people into a meeting that is already running, so a class whose only privileged account is
// the co-host cannot open while the organizer is away. The Teacher is therefore always an invitee,
// added silently; the Student still stays out so the Meet link cannot bypass the portal window.
$check('the Teacher is always an invitee so a class opens without the organizer', str_contains($classroomService, '$this->doorEmails($facts)') && str_contains($classroomService, 'private function doorEmails'));
$check('the Student is not invited unless the operator opts in', str_contains($classroomService, 'calendarAttendees()?$this->attendanceEmails($facts)'));
$check('attendance convergence keeps the Teacher instead of stripping everyone', str_contains($classroomService, "'calendar_attendees_teacher_only'") && str_contains($classroomService, 'array(\'teacher_email\'=>$this->teacherEmailForClassroom($classroom))'));

$check('capture convergence verifies current provider OFF bound to the exact space before the already-disabled short-circuit', str_contains($classroomService, 'readProviderCapturePolicy') && str_contains($classroomService, "\$lookup=\$this->readProviderCapturePolicy(\$references,null);") && str_contains($classroomService, "if(\$alreadyDisabled&&!\$forceProviderRecheck&&\$lookup['verified']&&\$lookup['off']&&!\$lookup['contradictory'])") && str_contains($classroomService, "'provider_verified'=>true"));
$check('capture convergence refreshes the hourly guard only after provider verification', str_contains($classroomService, "if(\$alreadyDisabled&&!\$forceProviderRecheck&&\$lookup['verified']&&\$lookup['off']&&!\$lookup['contradictory'])") && strpos($classroomService, "if(\$alreadyDisabled&&!\$forceProviderRecheck&&\$lookup['verified']") < strpos($classroomService, "\$this->repository->updateClassroom(\$classroomId,array('recording_consent_at'"));
$check('withdrawal forces a fresh provider capture recheck', str_contains($classroomService, 'function syncRecordingConfiguration(int $classroomId,bool $forceProviderRecheck=false)') && str_contains($classroomService, 'syncRecordingConfiguration((int)$id,true)'));
$check('capture convergence verifies provider read-back after a 2xx OFF patch on the exact space and rejects contradictory/unverified responses', str_contains($classroomService, '$applied=$this->readProviderCapturePolicy(array(),$space)') && str_contains($classroomService, "if(\$applied['contradictory']||(\$applied['verified']&&!\$applied['off']))") && str_contains($classroomService, 'provider_config_not_applied') && str_contains($classroomService, 'provider_readback_unverified'));

$check('withdrawal counts provider capture failures and emits the failure signal', str_contains($classroomService, "elseif(in_array((string)(\$result['reason']??''),array('meet_recording_config_failed','reference_unavailable'),true))\$failed++;") && str_contains($read('platform/src/Core/Application/Recording/RecordingWithdrawalListener.php'), 'meet_capture_withdrawal_failed'));

echo "Google Meet classroom contract passed\n";
