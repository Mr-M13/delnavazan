<?php
/** Consolidated Students workspace authority, safety and presentation contract. */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$has = static function (string $haystack, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($haystack, $needle), $message . ': ' . $needle);
};

$controller = $read('src/Admin/Controller/StudentWorkspaceController.php');
$service = $read('src/Core/Application/StudentAdministrationService.php');
$readService = $read('src/Core/Application/StudentWorkspaceReadService.php');
$repository = $read('src/Core/Infrastructure/Repository/StudentRepository.php');
$registry = $read('src/Admin/RecordAction/RecordActionRegistry.php');
$menu = $read('src/Admin/Controller/Menu.php');
$shell_controller = $read('src/Admin/Controller/AdminShellController.php');
$filtersSource = $read('src/Core/Application/StudentWorkspaceFilters.php');
$shell = $read('src/Admin/Controller/AdminShellController.php');

$assert(preg_match("/'students' => \\['Students', \\[/", $shell) === 1, 'Students must remain a first-class administration area.');
$assert(preg_match_all("/\\['Directory', 'dzn-student'/", $shell) === 1, 'Students must expose exactly one visible directory destination.');
$assert(str_contains($menu, "'Identity & authentication', 'dzn_view_student_acceptance_eligibility', 'dzn-student-identity-authority'"), 'The protected identity authority route must remain registered for specialist review.');
$assert(!str_contains($shell, 'Identity & accounts'), 'The specialist identity route must no longer be part of the ordinary Students navigation.');

$has($repository, array(
    'last_activity_at',
    'GREATEST(',
    'br.retention_due_at>UTC_TIMESTAMP()',
    'current_term_completed',
    'current_term_cancelled',
    'latest_instrument_name',
    'payment_outstanding_minor',
    'absence_count',
    'LIMIT %d OFFSET %d',
), 'The directory must rank recent activity from canonical timestamps and expose the required operational columns.');
$has($repository, array(
    'latest_request_resolution',
    "THEN 'declined'",
    "COALESCE({\$latestRequestResolution},'')<>'declined'",
), 'The directory must label a declined latest request separately and align the awaiting/introductory filters with the badge.');
$has($repository, array(
    'intro_instrument_name',
    'intro_course_name',
    'intro_teacher_name',
    'booking_request_confirmations bc ON bc.booking_request_id=br.id',
), 'An introductory request must supply Instrument and Teacher before an Enrolment exists, or every unconverted Student reports "No current course"/"Not assigned".');
$has($readService, array(
    'intro_instrument_name',
    'intro_teacher_name',
    "'intro' => \$intro ? array(",
), 'The directory and the profile must fall back to the live introductory relationship, not only to Enrolments.');
// The Payment column used to read commercial plans only, so a Student who owed just the
// introductory fee reported "No payment due" while the portal asked them to pay.
$has($repository, array(
    'intro_payment_obligations',
    'intro_payment_outstanding_minor',
    'intro_payment_currency',
    'intro_payment_due_at',
    "io.state='pending'",
    "ic.state='awaiting_payment'",
), 'The directory Payment column must include a pending introductory fee, not commercial plans only.');
$has($repository, array(
    'planOutstandingExists',
    'introOutstandingExists',
    '({$planOutstandingExists} OR {$introOutstandingExists})',
), 'The "payment due" filter must agree with the Payment column and count an owed introduction fee.');
$has($readService, array(
    "\$paymentPlan = 'introductory';",
    "'Intro due'",
    "'Intro overdue'",
), 'A pending introduction fee must render as its own due/overdue payment state.');
// A class row printed a UTC instant next to the schedule's local wall time ("14:00 · 17:30
// Asia/Tehran"). The label must come from the schedule's own wall clock.
$has($readService, array(
    'private function wallDate(string $date): string',
    "\$this->wallDate(\$wall_date) . ' · ' . substr(\$wall_time, 0, 5)",
    'private function zonedDateTime(string $utc, string $timezone',
), 'A class label must render the schedule\'s wall clock, not a UTC instant beside a local time.');
$assert(!str_contains($readService, "\$this->humanDate(\$start) . ' · '"), 'The class label must not mix a UTC clock with the local wall time.');
$has($filtersSource, array(
    "'declined'",
    "'declined' => 'Declined'",
), 'The directory status vocabulary must expose Declined.');
$has($controller, array(
    'latestRequestResolution',
    "'declined' => 'muted'",
), 'The profile badge must use the latest request resolution and a neutral declined tone.');

$has($readService, array(
    'current_identity_resolution_id IS NULL',
    'student_acceptance_authority_grants',
    'canonical_attendance_cases',
    'canonical_lesson_delivery_outcomes',
    'commercial_offers',
    'commercial_offer_obligations',
    'commercial_obligation_settlements',
    'commercial_payment_evidence',
    'commercial_promotion_redemptions',
    'renewal_cycles',
    'recording_decisions',
    'operational_exceptions',
    'notification_failed',
    'applyDirectoryNotificationCounts',
), 'Profile sections must be read from their canonical owners.');

$has($service, array(
    "require('dzn_manage_students')",
    "require('dzn_issue_student_account_claims')",
    "require('dzn_manage_student_acceptance_authority')",
    "require('dzn_manage_exceptions')",
    "require('dzn_manage_teacher_assignments')",
    'retrieve_password(',
    'student_identity_already_exists',
    'random_bytes(16)',
), 'Every Student mutation must enforce its narrow authority and preserve idempotency evidence.');
$assert(!str_contains($service, '$wpdb->update($this->p . \'student_principal_links\''), 'Student principal links must only be mutated by the canonical authority.');
$assert(!str_contains($service, '$wpdb->insert($this->p . \'student_acceptance_authority_grants\''), 'Guardian grants must only be mutated by the canonical authority.');

$has($registry, array(
    "'student-profile'",
    "'student-enrolment-transition'",
    "'student-term-transition'",
    "'student-lesson-reschedule'",
    "'student-attendance-review'",
    "'student-reschedule-decision'",
    "'student-resolve-booking-identity'",
    "'student-booking-identity-outcome'",
    "'student-archive'",
    "'student-restore'",
    "'student-send-password-reset'",
    "'student-issue-account-claim'",
    "'student-link-account'",
    "'student-supersede-account'",
    "'student-deactivate-account'",
    "'student-guardian-grant'",
    "'student-guardian-revoke'",
    "'student-guardian-supersede'",
    "'student-task-acknowledge'",
    "'student-task-resolve'",
    "'student-task-dismiss'",
    "'student-reassign-teacher'",
    "'record_capability' => 'dzn_manage_students'",
), 'Student actions must be contextual, re-checked against the Student record and handled through shared actions.');
foreach (array('Create distinct student unresolved','Record non-resolved review outcome','Classify access','Establish Student principal link','Revoke Student principal link','Atomically supersede Student principal link') as $forbidden) {
    $assert(!str_contains($controller, $forbidden), 'Raw technical control leaked into the ordinary Students workspace: ' . $forbidden);
}

$has($controller, array(
    'No checkout or payment evidence',
    'lesson_page',
    'Older lessons',
    'Start re-enrolment for this student',
    'This profile does not offer a notification retry button',
    'Distinct lifecycle meanings',
    'Archiving is refused while operational enrolments still depend on the record',
    'never delete a WordPress user',
), 'The presentation must distinguish payment, consent and lifecycle truth without overclaiming.');
$has($readService, array(
    'pendingBookingIdentityMatches',
    'enrolmentActionOptions',
    'termActionOptions',
    'lessonActionOptions',
    'attendanceCaseOptions',
    'rescheduleProposalOptions',
    'Checkout initiated — not paid',
    'SMS is available only for notification events where it is enabled',
    'A queued or handed-off message is not evidence of delivery',
    'No canonical storage or processing workflow exists in this release',
), 'Payment, consent, SMS and delivery reads must use evidence-backed wording.');

$assert(!str_contains($controller, 'wp_set_password'), 'The interface must never set a password.');
$assert(!str_contains($controller, 'api_key') && !str_contains($controller, 'access_token') && !str_contains($controller, 'secret_digest'), 'The interface must never expose provider secrets or token digests.');
$assert(!str_contains($controller, '$wpdb->'), 'The controller must not write or read canonical tables directly.');
$has($shell_controller, array('dzn_return_to', 'wp_validate_redirect', 'preserveReturnContext', 'Back to student profile'), 'Central workflows must carry a validated return destination back to the student profile.');
$assert(str_contains($filtersSource, "DEFAULT_STATUS = 'active'"), 'The first page must prioritise current active students.');

// Identity-anomaly accuracy: a shared family phone is not a duplicate, archived rows are not
// candidates, and legacy booking self-authentication is not unproven ownership.
$assert(str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Core/Application/StudentWorkspaceReadService.php'), "s.archived_at IS NULL AND s.status<>'archived'"), 'Archived records must not remain duplicate candidates.');
$assert(str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Core/Application/StudentWorkspaceReadService.php'), 'booking-account-'), 'Legacy booking principals must be recognised as booking self-authentication.');
$assert(str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Core/Application/StudentWorkspaceReadService.php'), 'A shared phone/WhatsApp alone is common'), 'Phone-only matches must not be treated as duplicate identities.');
$assert(str_contains($filtersSource, "'no_show'") && str_contains($filtersSource, "'Intro no-show'"), 'A closed Student no-show needs its own directory status instead of "Awaiting enrolment".');
$assert(str_contains($filtersSource, '$latestRequestResolution === \'student_no_show\'') && str_contains($filtersSource, 'if ($introActive) return') && strpos($filtersSource, '$latestRequestResolution === \'student_no_show\'') > strpos($filtersSource, 'if ($introActive) return'), 'The no-show label must follow the live intro and enrolment precedence.');
$assert(str_contains($repository, '({$latestRequestResolution})=\'student_no_show\' THEN \'no_show\'') && str_contains($repository, 'COALESCE({$latestRequestResolution},\'\')<>\'student_no_show\''), 'The directory SQL must classify and exclude a no-show the same way it does a decline.');
$assert(str_contains($controller, "'intro no-show' => 'muted'"), 'The no-show badge needs a status tone.');

echo "Student workspaces contract passed\n";
