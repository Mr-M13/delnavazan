<?php
/**
 * Source contract for the DZN-BCP-001 emergency suspension authority and worker wiring.
 */
$root = dirname(__DIR__);
$read = static function (string $relative) use ($root): string {
    $path = $root . '/' . $relative;
    if (!is_file($path)) throw new RuntimeException('Missing source file: ' . $relative);
    return (string) file_get_contents($path);
};
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('Emergency continuity contract failed: ' . $message);
};
$contains = static function (string $source, array $needles, string $message) use ($assert): void {
    foreach ($needles as $needle) $assert(str_contains($source, $needle), $message . ' Missing: ' . $needle);
};

$policy = $read('src/Core/Application/EmergencySuspensionPolicy.php');
$service = $read('src/Core/Application/EmergencySuspensionService.php');
$controller = $read('src/Admin/Controller/EmergencyContinuityController.php');
$bootstrap = $read('delnavazan-platform.php');
$contains($policy, array("OPTION = 'dzn_bcp_001_suspension'", 'MIN_GRACE_DAYS = 7', 'occurrenceSuspended(', 'deadlinePassed(', 'deadlinesDeferred(', 'sqlProtectedExclusion('), 'policy authority');
$contains($service, array('start(int $actor', 'exemptTeacher(int $actor, int $teacherId', 'removeExemption(', 'reopen(int $actor', 'bcp_suspension.started', 'bcp_suspension.teacher_exempted', 'bcp_suspension.teacher_exemption_removed', 'bcp_suspension.reopened', 'dzn_platform_audit_events', 'MIN_GRACE_DAYS'), 'service authority and audit');
$assert(!str_contains($policy, 'wp_') && !str_contains($policy, 'get_option'), 'policy must remain WordPress-free');
$contains($controller, array("PAGE = 'dzn-emergency-continuity'", "CAPABILITY = 'manage_options'", 'ACTION_START', 'ACTION_EXEMPT', 'ACTION_UNEXEMPT', 'ACTION_REOPEN', 'check_admin_referer(', 'EmergencySuspensionService::start(', 'EmergencySuspensionService::exemptTeacher(', 'EmergencySuspensionService::removeExemption(', 'EmergencySuspensionService::reopen('), 'administrator page/actions');
$contains($bootstrap, array('EmergencyContinuityController::register();'), 'controller registered');

$lessonRepo = $read('src/Core/Infrastructure/Repository/CanonicalLessonAuthorityRepository.php');
$lessonWorker = $read('src/Integrations/LessonCompletionAutomationWorker.php');
$lessonPolicy = $read('src/Core/Application/CanonicalLessonCompletionPolicy.php');
$contains($lessonRepo, array('array $exclusion=array()', '$exclusionSql', '...$args'), 'canonical lesson query exclusion/args');
$contains($lessonWorker, array('EmergencySuspensionService::sqlProtectedExclusion', 'bcp_suspension_active'), 'lesson completion worker exclusion/skip');
$contains($lessonPolicy, array('EmergencySuspensionService::occurrenceSuspended', 'bcp_suspension_active'), 'central presumption guard');

$introWorker = $read('src/Integrations/IntroCompletionDeadlineWorker.php');
$introRepo = $read('src/Integrations/GoogleWorkspace/GoogleWorkspaceRepository.php');
$meetIntro = $read('src/Integrations/GoogleWorkspace/MeetIntroAttendanceService.php');
$prep = $read('src/Core/Application/PostIntroPreparationService.php');
$contains($introRepo, array('array $exclusion=array()', '$exclusionSql', '...$args'), 'intro completion query exclusion');
$contains($introWorker, array('EmergencySuspensionService::sqlProtectedExclusion', "state'=>'bcp_suspension_active'"), 'intro completion worker guard');
$contains($meetIntro, array('EmergencySuspensionService::occurrenceSuspended', "state'=>'bcp_suspension_active'"), 'intro provider settlement guard');
$contains($prep, array('EmergencySuspensionService::occurrenceSuspended', 'intro_suspended_under_bcp_001'), 'automatic intro completion guard');

$introExpiry = $read('src/Integrations/IntroPaymentExpiryWorker.php');
$introPay = $read('src/Core/Application/Finance/Intro/IntroPaymentService.php');
$introCheckout = $read('src/Core/Application/Finance/Intro/IntroCheckoutInitiationService.php');
$contains($introExpiry, array('EmergencySuspensionService::deadlinesDeferred'), 'intro payment expiry paused');
$contains($introPay, array('EmergencySuspensionService::deadlinePassed'), 'intro expiry service deferral');
$contains($introCheckout, array('EmergencySuspensionService::deadlinePassed'), 'intro checkout deferral');

$checkoutInit = $read('src/Core/Application/Checkout/StudentCheckoutInitiationService.php');
$checkoutRead = $read('src/Core/Application/Checkout/StudentCommercialCheckoutReadService.php');
$checkoutReturn = $read('src/Core/Application/Checkout/StudentCheckoutReturnReadService.php');
$commercialPayment = $read('src/Core/Application/CommercialPaymentService.php');
$offerService = $read('src/Core/Application/CommercialOfferService.php');
$continuation = $read('src/Core/Application/PostIntroContinuationService.php');
$activation = $read('src/Core/Application/PostIntroActivationService.php');
$capacity = $read('src/Core/Application/CommercialCapacityService.php');
$resume = $read('src/Core/Application/PostIntroEnrolmentResumeService.php');
$continuationService = $read('src/Core/Application/CanonicalContinuationService.php');
foreach (array($checkoutInit => 'checkout initiation', $checkoutRead => 'checkout read', $checkoutReturn => 'checkout return', $commercialPayment => 'commercial payment', $offerService => 'offer service', $activation => 'post-intro activation', $capacity => 'commercial capacity', $resume => 'resume service', $continuationService => 'continuation service') as $source => $label) {
    $contains($source, array('EmergencySuspensionService::'), $label . ' deadline deferral');
}
$contains($continuation, array('EmergencySuspensionService::proceedsToOffer', 'EmergencySuspensionService::deadlinePassed'), 'continuation deadline deferral');

$bookingController = $read('src/Public/BookingRequestRestController.php');
$allocationWorker = $read('src/Integrations/BookingAllocationWorker.php');
$contains($bookingController, array('EmergencySuspensionService::intakePaused', 'booking_intake_suspended'), 'public intake suspension');
$contains($allocationWorker, array('EmergencySuspensionService::isActive'), 'allocation worker pause');

$lessonReminder = $read('src/Integrations/LessonReminderWorker.php');
$introReminder = $read('src/Integrations/IntroReminderWorker.php');
$attendanceEscalation = $read('src/Core/Application/AttendanceEscalationWorker.php');
$attendanceIntake = $read('src/Core/Application/CanonicalAttendanceIntakeService.php');
$renewalReminder = $read('src/Integrations/RenewalReminderWorker.php');
$renewalAutomation = $read('src/Integrations/RenewalAutomationWorker.php');
$contains($lessonReminder, array('EmergencySuspensionService::sqlProtectedExclusion'), 'lesson reminder exclusion');
$contains($introReminder, array('EmergencySuspensionService::sqlProtectedExclusion'), 'intro reminder exclusion');
$contains($attendanceEscalation, array('EmergencySuspensionService::sqlProtectedExclusion'), 'attendance escalation exclusion');
$contains($attendanceIntake, array('assertOccurrenceNotSuspended(', 'lesson_suspended_under_bcp_001', 'submitClaim(', 'submitVerifiedReplyClaim(', 'submitCapabilityClaim(', 'assertCapabilityClaimAdmissible('), 'attendance intake suspension guard');
$contains($renewalReminder, array('EmergencySuspensionService::notificationsPaused'), 'renewal reminder pause');
$contains($renewalAutomation, array('EmergencySuspensionService::notificationsPaused'), 'renewal automation pause');

require __DIR__ . '/emergency-continuity-unit.php';
echo "Emergency continuity contract passed\n";
