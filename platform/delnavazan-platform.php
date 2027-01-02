<?php
/**
 * Plugin Name: Delnavazan Platform
 * Description: Canonical Core foundation for Delnavazan. No Amelia or provider integration.
 * Version: 0.1.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 */
defined( 'ABSPATH' ) || exit;
define( 'DZN_PLATFORM_VERSION', '0.1.0' );
define( 'DZN_PLATFORM_SCHEMA_VERSION', '68' );
// Package-stamped runtime-validation identity. This is deliberately explicit
// because production packages do not include Git metadata.
define( 'DZN_PLATFORM_BUILD_ID', 'stripe-live-mode-20261106.1' );
// Temporary Phase 1F beta diagnostic. Define as false before loading the
// plugin to disable it; remove after the nonce failure is understood.
defined( 'DZN_PLATFORM_PHASE_1F_NONCE_DIAGNOSTICS' ) || define( 'DZN_PLATFORM_PHASE_1F_NONCE_DIAGNOSTICS', false );
define( 'DZN_PLATFORM_FILE', __FILE__ );
define( 'DZN_PLATFORM_DIR', plugin_dir_path( __FILE__ ) );

spl_autoload_register( static function ( $class ) {
	$prefix = 'Delnavazan\\Platform\\';
	if ( ! str_starts_with( $class, $prefix ) ) { return; }
	$file = DZN_PLATFORM_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	if ( is_readable( $file ) ) { require $file; return; }
	// Portal read-model types share one historical source file.
	if ( str_starts_with( $class, 'Delnavazan\\Platform\\Portals\\Portal' ) && is_readable( DZN_PLATFORM_DIR . 'src/Portals/PortalReadModels.php' ) ) { require_once DZN_PLATFORM_DIR . 'src/Portals/PortalReadModels.php'; }
} );

Delnavazan\Platform\Core\Support\CustomizerPreviewGuard::register();
Delnavazan\Platform\Admin\Diagnostic\NonceLifecycleDiagnostic::register();
register_activation_hook( __FILE__, array( 'Delnavazan\\Platform\\Core\\Infrastructure\\Migration\\Migrator', 'on_activation' ) );
register_deactivation_hook( __FILE__, array( 'Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\GoogleWorkspaceWorker', 'deactivate' ) );
add_action( 'plugins_loaded', static function () {
	// Phase 2A.2-T provider seam wiring. The registry is process-local and must be populated before
	// any REST webhook delivery is dispatched; without it every Stripe event fails closed with
	// `unsupported_payment_provider` before a receipt can be recorded. Registration is idempotent
	// (one adapter per provider key) and never authorises live execution: live charging remains
	// closed by PaymentExecutionRule::LIVE_EXECUTION_PROVIDERS, which is empty in this build.
	if ( class_exists( 'Delnavazan\\Platform\\Core\\Application\\PaymentExecution\\PaymentProviderRegistry' ) ) {
		$dzn_payment_registry = 'Delnavazan\\Platform\\Core\\Application\\PaymentExecution\\PaymentProviderRegistry';
		if ( ! $dzn_payment_registry::hasTranslator( 'stripe' )
			&& class_exists( 'Delnavazan\\Platform\\Integrations\\Payment\\Stripe\\StripeEventTranslator' ) ) {
			$dzn_payment_registry::registerTranslator( new Delnavazan\Platform\Integrations\Payment\Stripe\StripeEventTranslator() );
		}
		if ( ! $dzn_payment_registry::hasExecutionPort( 'stripe' )
			&& class_exists( 'Delnavazan\\Platform\\Integrations\\Payment\\Stripe\\StripePaymentAdapter' ) ) {
			$dzn_payment_registry::registerExecutionPort( new Delnavazan\Platform\Integrations\Payment\Stripe\StripePaymentAdapter() );
		}
		if ( ! $dzn_payment_registry::hasFeeReader( 'stripe' )
			&& class_exists( 'Delnavazan\\Platform\\Integrations\\Payment\\Stripe\\StripeFeeReader' ) ) {
			$dzn_payment_registry::registerFeeReader( new Delnavazan\Platform\Integrations\Payment\Stripe\StripeFeeReader() );
		}
	}
	// Full schema verification is intentionally expensive and belongs to the
	// activation/upgrade boundary, not the request hot path. maybe_upgrade()
	// remains the strict fail-closed verifier when explicitly invoked.
	if ( (string) get_option( 'dzn_platform_schema_version' ) !== (string) DZN_PLATFORM_SCHEMA_VERSION ) {
		Delnavazan\Platform\Core\Infrastructure\Migration\Migrator::maybe_upgrade();
	}
	Delnavazan\Platform\Core\Application\GodMode\GodModeAuthority::bootstrap();
	Delnavazan\Platform\Pwa\PwaShell::register();
	Delnavazan\Platform\Public\ResearchNameSuggestionController::register();
	Delnavazan\Platform\Admin\Controller\Menu::register();
	Delnavazan\Platform\Admin\Controller\GodModeController::register();
	Delnavazan\Platform\Admin\Controller\SupportViewController::register();
	Delnavazan\Platform\Portals\SupportViewRequestGuard::register();
	Delnavazan\Platform\Admin\Controller\GodModeTeacherController::register();
	Delnavazan\Platform\Admin\Controller\CommunicationsTemplateController::register();
	Delnavazan\Platform\Admin\Controller\NotificationManagementController::register();
	Delnavazan\Platform\Portals\PortalNotificationController::register();
	Delnavazan\Platform\Core\Application\Finance\FinanceCashAutomationListener::register();
	Delnavazan\Platform\Core\Application\PortalNotificationRecorder::register();
	Delnavazan\Platform\Core\Application\TeacherRoleAuthority::register();
	Delnavazan\Platform\Core\Application\Recording\RecordingInvalidationListener::register();
	Delnavazan\Platform\Core\Application\Recording\RecordingWithdrawalListener::register();
	Delnavazan\Platform\Core\Application\Recording\RecordingReconciliationWorker::register();
	// The admin-editable copy store is the canonical copy source once a template version is published.
	// Registering definitions never installs a transport binding, so delivery stays behind its own gate.
	add_filter( 'dzn_notification_copy_definitions', static function ( $definitions ) {
		$definitions = is_array( $definitions ) ? $definitions : array();
		try {
			$stored = ( new Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary() )->copyDefinitions();
		} catch ( \Throwable $error ) {
			$stored = array();
		}
		return array_merge( $definitions, $stored );
	} );
	// Meta WhatsApp Cloud API and SMS.ir are offered to the existing router only when their sender,
	// credential and verified-evidence configuration are all present.
	// credentials and required verification/configuration are present. The binding performs no network request.
	add_filter( 'dzn_notification_transport_bindings', array( 'Delnavazan\\Platform\\Integrations\\Notifications\\NotificationProviderBindings', 'filter' ) );
	Delnavazan\Platform\Admin\Controller\OperationalCashbookController::register();
	Delnavazan\Platform\Admin\Controller\IntegrationControlPlaneController::register();
	Delnavazan\Platform\Integrations\WordPressMailSettings::register();
	// Delnavazan's operational overview lives in the capability-filtered Academy
	// console. Do not duplicate a stale snapshot on WordPress's generic dashboard.
	Delnavazan\Platform\Admin\Controller\AdminShellController::register();
	Delnavazan\Platform\Admin\Controller\EnrolmentWorkspaceController::register();
	Delnavazan\Platform\Admin\Controller\AcademyTabController::register();
	Delnavazan\Platform\Admin\Controller\TeacherAvailabilityBatchController::register();
	Delnavazan\Platform\Admin\RecordAction\RecordActionController::register();
	Delnavazan\Platform\Admin\Controller\StaffAccessController::register();
	Delnavazan\Platform\Admin\Controller\DelegatedAccessController::register();
	Delnavazan\Platform\Admin\Controller\GeneralSettingsController::register();
	Delnavazan\Platform\Admin\Controller\PwaSettingsController::register();
	Delnavazan\Platform\Admin\Controller\CourseSettingsController::register();
	Delnavazan\Platform\Admin\Controller\DiagnosticsController::register();
	Delnavazan\Platform\Admin\Controller\RecordDiagnosticsController::register();
	Delnavazan\Platform\Admin\Controller\LegalPagesController::register();
	Delnavazan\Platform\Admin\Controller\RecordingNoticeAdminController::register();
	Delnavazan\Platform\Admin\Controller\PoliciesController::register();
	Delnavazan\Platform\Admin\Controller\ConfigurationCentreController::register();
	Delnavazan\Platform\Admin\Controller\EmergencyContinuityController::register();
	Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::register();
	// Retired LiveKit recording operations no longer register an administration route. The
	// control-plane service and RecordingOperationsReadService remain available to the existing
	// archive/legal-hold authorities; no Settings tab or emergency-stop UI is exposed.
	Delnavazan\Platform\Core\Application\ConsentLifecycleWorker::register();
	Delnavazan\Platform\Core\Application\AttendanceEscalationWorker::register();
	Delnavazan\Platform\Admin\Controller\PaymentExecutionController::register();
	Delnavazan\Platform\Admin\Controller\FinanceAdminController::register();
	Delnavazan\Platform\Admin\Controller\CommercialCatalogueController::register();
	Delnavazan\Platform\Admin\Controller\AcademyCoverageController::register();
	Delnavazan\Platform\Admin\Controller\FinancePolicyController::register();
	Delnavazan\Platform\Admin\Controller\FinanceRateController::register();
	Delnavazan\Platform\Admin\Controller\FinancePayabilityController::register();
	Delnavazan\Platform\Admin\Controller\FinanceStatementController::register();
	Delnavazan\Platform\Admin\Controller\FinanceReconciliationController::register();
	Delnavazan\Platform\Admin\Controller\CoreDatasetReadinessController::register();
	Delnavazan\Platform\Admin\Controller\PortalCapabilityController::register();
	Delnavazan\Platform\Admin\Controller\RescheduleReviewController::register();
	Delnavazan\Platform\Admin\Controller\AcademyClassOperationsController::register();
	Delnavazan\Platform\Portals\StudentProfileController::register();
	Delnavazan\Platform\Portals\RecordingDecisionController::register();
	Delnavazan\Platform\Portals\TeacherOnboardingController::register();
	Delnavazan\Platform\Portals\OwnerFollowupPaymentController::register();
	Delnavazan\Platform\Portals\TeacherInductionController::register();
	Delnavazan\Platform\Portals\TeacherAvailabilitySelfServiceController::register();
	Delnavazan\Platform\Portals\TeacherInvitationController::register();
	Delnavazan\Platform\Portals\StudentAccountClaimController::register();
	Delnavazan\Platform\Core\Application\TeacherInvitationDeliveryWorker::register();
	Delnavazan\Platform\Integrations\Notifications\NotificationWorkerBootstrap::register();
	Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleDispatchWorker::register();
	Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleBootstrap::register();
	Delnavazan\Platform\Portals\TeacherDeliveryClaimController::register();
	Delnavazan\Platform\Portals\TeacherClassNoteController::register();
	Delnavazan\Platform\Portals\StudentAbsenceController::register();
	Delnavazan\Platform\Portals\PortalCalendarExportController::register();
	Delnavazan\Platform\Portals\StudentReceiptController::register();
	Delnavazan\Platform\Integrations\GoogleOAuthController::register();
	Delnavazan\Platform\Portals\TeacherBookingResponseController::register();
	Delnavazan\Platform\Portals\TeacherBookingClaimController::register();
	Delnavazan\Platform\Portals\LessonRescheduleController::register();
	Delnavazan\Platform\Portals\IntroLessonLifecycleController::register();
	Delnavazan\Platform\Integrations\LessonRescheduleWorker::register();
	Delnavazan\Platform\Integrations\BookingCalendarProjectionWorker::register();
	Delnavazan\Platform\Integrations\WhatsAppGroups\WhatsAppBookingGroupWorker::register();
	Delnavazan\Platform\Integrations\ChatGptAdsConversionWorker::register();
	Delnavazan\Platform\Integrations\MetaPixel::register();
	Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::register();
	Delnavazan\Platform\Integrations\BookingAllocationWorker::register();
	Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::register();
	Delnavazan\Platform\Core\Application\BookingCoordinationNotificationService::register();
	Delnavazan\Platform\Integrations\IntroPaymentExpiryWorker::register();
	Delnavazan\Platform\Integrations\BookingCancellationRetractionWorker::register();
	Delnavazan\Platform\Integrations\TeacherClassJoinController::register();
	Delnavazan\Platform\Integrations\StudentClassJoinController::register();
	Delnavazan\Platform\Integrations\BookingClassJoinController::register();
	// Google Meet is the primary classroom. LiveKit remains archived in source and is no longer
	// registered on any active route.
	Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceOAuthController::register();
	Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceWorker::register();
	Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomLifecycleListener::register();
	Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecordingPlaybackController::register();
	Delnavazan\Platform\Integrations\GoogleWorkspace\MeetAdministratorJoinController::register();
	Delnavazan\Platform\Integrations\GoogleWorkspace\MeetRecorderController::register();
	Delnavazan\Platform\Integrations\GoogleCalendarProjectionWorker::register();
	Delnavazan\Platform\Integrations\PostIntroSettlementHook::register();
	Delnavazan\Platform\Integrations\DeferredFinancialReconciliationHook::register();
	Delnavazan\Platform\Integrations\PostIntroActivationWorker::register();
	Delnavazan\Platform\Integrations\DirectTermSettlementHook::register();
	Delnavazan\Platform\Integrations\DirectTermActivationWorker::register();
	Delnavazan\Platform\Integrations\LessonCompletionAutomationWorker::register();
	Delnavazan\Platform\Integrations\IntroCompletionDeadlineWorker::register();
	Delnavazan\Platform\Core\Application\LessonLifecycleNotificationService::register();
	Delnavazan\Platform\Integrations\LessonReminderWorker::register();
	Delnavazan\Platform\Integrations\IntroReminderWorker::register();
	Delnavazan\Platform\Integrations\BookingNoMatchWhatsAppWorker::register();
	Delnavazan\Platform\Integrations\RenewalReminderWorker::register();
	Delnavazan\Platform\Integrations\PostIntroSurveyWorker::register();
	Delnavazan\Platform\Integrations\TeacherStatementEmailWorker::register();
	Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementScheduleService::register();
	Delnavazan\Platform\Core\Application\Finance\FinanceNotificationService::register();
	Delnavazan\Platform\Core\Application\FinanceOutboxIntentDispositionService::register();
	Delnavazan\Platform\Core\Application\PaymentExecution\PaymentEventRetentionService::register();
	Delnavazan\Platform\Core\Application\RenewalAutomationNotificationService::register();
	Delnavazan\Platform\Core\Application\AdminIntroWhatsAppNotifier::register();
	Delnavazan\Platform\Core\Application\IntroCancellationRedirect::register();
	Delnavazan\Platform\Integrations\RenewalAutomationWorker::register();
	Delnavazan\Platform\Portals\PostIntroContinuationController::register();
	Delnavazan\Platform\Portals\PostIntroSurveyController::register();
	Delnavazan\Platform\Portals\PostIntroTeacherOutcomeController::register();
	Delnavazan\Platform\Admin\Controller\PostIntroAdminController::register();
	Delnavazan\Platform\Admin\Controller\PeopleDirectoryController::register();
	if ( defined( 'WP_CLI' ) && WP_CLI ) { Delnavazan\Platform\Admin\Cli\ConfigurationCommand::register(); Delnavazan\Platform\Admin\Cli\PostIntroRecoveryCommand::register(); Delnavazan\Platform\Admin\Cli\LegalPagesCommand::register(); Delnavazan\Platform\Admin\Cli\MeetMigrationCommand::register(); Delnavazan\Platform\Admin\Cli\DirectTermCommand::register(); Delnavazan\Platform\Admin\Cli\FinanceRecoveryCommand::register(); }
	Delnavazan\Platform\Core\Application\Diagnostics\WorkerHealthService::register();
	Delnavazan\Platform\Portals\PortalOwnerPorts::configureCapability(new Delnavazan\Platform\Core\Application\CanonicalLessonPortalCapabilityOwner());
	require_once DZN_PLATFORM_DIR . 'src/Core/Application/PortalOwnerReadPorts.php';
	Delnavazan\Platform\Portals\PortalOwnerPorts::configureReadPorts(new Delnavazan\Platform\Core\Application\CanonicalTeacherAssignmentPortalReadPort(),new Delnavazan\Platform\Core\Application\CanonicalLessonSchedulePortalReadPortImpl(),new Delnavazan\Platform\Core\Application\CanonicalLessonDeliveryPortalReadPortImpl(),new Delnavazan\Platform\Core\Application\CanonicalAttendancePortalReadPortImpl());
} );
add_action( 'rest_api_init', array( 'Delnavazan\\Platform\\Integrations\\Configuration\\ConfigurationRestController', 'register' ) );
add_action( 'rest_api_init', array( 'Delnavazan\\Platform\\Public\\BookingRequestRestController', 'register' ) );
add_action( 'rest_api_init', array( 'Delnavazan\\Platform\\Public\\BookingOptionsRestController', 'register' ) );
add_action( 'rest_api_init', array( 'Delnavazan\\Platform\\Public\\BookingAvailabilityPreviewRestController', 'register' ) );
add_action( 'rest_api_init', array( 'Delnavazan\\Platform\\Public\\BookingDayAvailabilityRestController', 'register' ) );
add_action( 'rest_api_init', array( 'Delnavazan\\Platform\\Integrations\\Payment\\Stripe\\StripeWebhookController', 'register' ) );
add_action( 'rest_api_init', array( 'Delnavazan\\Platform\\Integrations\\Notifications\\MetaWhatsAppWebhookController', 'register' ) );
add_action( 'rest_api_init', array( 'Delnavazan\\Platform\\Integrations\\WhatsAppGroups\\MetaGroupsWebhookController', 'register' ) );
add_action( 'rest_api_init', array( 'Delnavazan\\Platform\\Portals\\PortalPublicActionController', 'register' ) );
// Retired LiveKit REST endpoints (token + webhook) are intentionally not registered.
add_action( 'rest_api_init', array( 'Delnavazan\\Platform\\Core\\Application\\Recording\\RecordingServiceRestController', 'register' ) );

add_action( 'dzn_teacher_activated', static function ( int $teacherId ): void {
	try {
		( new Delnavazan\Platform\Core\Application\Finance\TeacherRateInheritanceService() )->applyForTeacher( $teacherId );
	} catch ( \Throwable $error ) {
		do_action( 'dzn_teacher_rate_inheritance_failed', $teacherId, get_class( $error ) );
	}
}, 10, 1 );
add_action( 'rest_api_init', array( 'Delnavazan\\Platform\\Portals\\StudentCheckoutController', 'register' ) );
add_action( 'rest_api_init', array( 'Delnavazan\\Platform\\Public\\CommercialPromotionRestController', 'register' ) );
// Editorial SEO meta (Rank Math) is not REST-registered upstream; without this the article
// pipeline creates posts with an empty SEO title/description. Registered on `init` so the post
// types exist, and authorised per object by `edit_post`.
add_action( 'init', array( 'Delnavazan\\Platform\\Integrations\\Content\\RankMathRestMeta', 'register' ), 20 );
