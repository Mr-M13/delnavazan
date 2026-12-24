<?php
/**
 * Source contract for the unified notification management surface.
 *
 * Proves the security boundary and the architectural invariants that cannot be exercised without a
 * WordPress request: capability and nonce checks on every mutation, escaped output, the immutable
 * versioned template authority, contact-free inbox storage and ownership-scoped read state.
 */
$root = dirname(__DIR__);
$controller = (string) file_get_contents($root . '/src/Admin/Controller/NotificationManagementController.php');
$integration = (string) file_get_contents($root . '/src/Admin/Controller/IntegrationControlPlaneController.php');
$library = (string) file_get_contents($root . '/src/Integrations/Notifications/NotificationTemplateLibrary.php');
$catalogue = (string) file_get_contents($root . '/src/Integrations/Notifications/NotificationCatalogue.php');
$authority = (string) file_get_contents($root . '/src/Integrations/Notifications/MetaWhatsAppTemplateAuthority.php');
$adapter = (string) file_get_contents($root . '/src/Integrations/MetaWhatsAppAdapter.php');
$inbox = (string) file_get_contents($root . '/src/Portals/PortalNotificationInbox.php');
$migration = (string) file_get_contents($root . '/src/Core/Infrastructure/Migration/Migrator.php');
$studentShell = (string) file_get_contents($root . '/../theme/template-parts/portal/shell.php');
$teacherShell = (string) file_get_contents($root . '/../theme/template-parts/teacher-portal/shell.php');
$studentInbox = (string) file_get_contents($root . '/../theme/template-parts/portal/notifications.php');
$submission = (string) file_get_contents($root . '/src/Core/Application/BookingRequestSubmissionService.php');
$fail = static function (string $name, bool $ok): void { if (!$ok) throw new RuntimeException('Notification management contract failed: ' . $name); };

/* 1. Every mutation is capability- and nonce-gated and every redirect is same-site. */
foreach (array(
    'dzn_notification_copy_save_draft', 'dzn_notification_copy_publish', 'dzn_notification_copy_discard',
    'dzn_notification_copy_restore', 'dzn_notification_copy_restore_default',
    'dzn_notification_event_toggle', 'dzn_notification_event_channel_toggle', 'dzn_notification_inbox_prune',
    'dzn_notification_recover_leases', 'dzn_notification_disable_blocked_mobile',
    'dzn_notification_enable_ready_mobile',
    'dzn_notification_approve_draft', 'dzn_notification_revoke_approval',
    'dzn_notification_test_save', 'dzn_notification_test', 'dzn_notification_test_retry',
) as $action) {
    $fail('registered action ' . $action, str_contains($controller, "admin_post_" . $action));}
$fail('editing uses the canonical template capability', str_contains($controller, "CAP_EDIT='dzn_manage_notification_templates'"));
$fail('the bespoke manual-send surface is removed', !str_contains($controller, 'dzn_notification_manual_send') && !str_contains($controller, 'renderManualSend') && !is_file($root . '/src/Integrations/Notifications/NotificationManualSendService.php'));
$fail('the dashboard no longer exposes the copy-draft publication ceremony', !str_contains($controller, 'Copy and publication workflow') && !str_contains($controller, 'Prepare drafts') && !str_contains($controller, 'One-time catalogue approval'));
$fail('the mobile delivery actions live in Integrations', str_contains($integration, 'dzn_notification_enable_ready_mobile') && str_contains($integration, 'dzn_notification_disable_blocked_mobile') && !str_contains($controller, 'Enable ready WhatsApp'));
$fail('channel toggles have an AJAX no-reload path', str_contains($controller, 'admin_post_dzn_notification_channel_toggle_ajax') && str_contains($controller, 'ajaxToggleEventChannel') && str_contains($controller, 'admin_post_dzn_notification_event_channel_toggle'));
$fail('the AJAX channel toggle reuses capability, nonce and the audited save path', str_contains($controller, "wp_verify_nonce(isset(\$_POST['_wpnonce'])?(string)wp_unslash(\$_POST['_wpnonce']):'','dzn_notification_event_channel_toggle')") && str_contains($controller, 'wp_send_json_success(self::applyChannelToggle') && str_contains($controller, 'saveEventChannel($eventKey,$channel,$enabled)'));
$fail('the channel toggle is progressive enhancement, not a replacement', str_contains($controller, 'liveToggleScript') && str_contains($controller, 'dzn_notification_channel_toggle') && str_contains($controller, 'preventDefault') && str_contains($controller, 'new FormData(form)') && str_contains($controller, 'dzn-notif-live-status') && !str_contains($controller, 'location.reload'));
$fail('every handler checks a nonce', substr_count($controller, 'check_admin_referer(') >= 2);
$fail('redirects are validated', str_contains($controller, 'wp_safe_redirect'));
$fail('no eval or request superglobal', !str_contains($controller, 'eval(') && !str_contains($controller, '$_REQUEST'));
$fail('no unfiltered HTML authority', !str_contains($controller, 'unfiltered_html'));
$fail('output is escaped', str_contains($controller, 'esc_html(') && str_contains($controller, 'esc_attr(') && str_contains($controller, 'esc_url('));
$fail('the retired safe inbox test is removed', !str_contains($controller, 'dzn_notification_inbox_test') && !str_contains($controller, 'system.inbox_check.admin') && !str_contains($controller, 'PortalNotificationRecorder'));
$fail('notifications are grouped by recipient Student, Teacher and Admin', str_contains($controller, 'grouped by recipient: Student, Teacher and Admin') && str_contains($controller, "'student'=>'Student','teacher'=>'Teacher','admin'=>'Admin'") && str_contains($controller, 'dzn-notif-recipient') && !str_contains($controller, 'grouped by task'));
$fail('external channel test controls are capability and nonce gated', str_contains($controller, 'private static function renderTestPanel') && str_contains($controller, "array('email'=>'Email','sms'=>'SMS','whatsapp'=>'WhatsApp')") && str_contains($controller, 'dzn_notification_test_save') && str_contains($controller, 'dzn_notification_test_retry') && str_contains($controller, "check_admin_referer('dzn_notification_test')") && str_contains($controller, "check_admin_referer('dzn_notification_test_save')") && str_contains($controller, "check_admin_referer('dzn_notification_test_retry')") && substr_count($controller, 'self::authorizeEdit();') >= 4);
$testServicePath = $root . '/src/Integrations/Notifications/NotificationTestDeliveryService.php';
$testService = is_file($testServicePath) ? (string) file_get_contents($testServicePath) : '';
$fail('test destinations default to the approved operator contacts', str_contains($testService, "DEFAULT_EMAIL='hamed.moqadasi@yahoo.com'") && str_contains($testService, "DEFAULT_PHONE='+61481122452'") && str_contains($testService, 'saveDestinations(') && str_contains($testService, 'OPTION_DESTINATIONS'));
$fail('test notifications use production provider composition, not test-only senders', $testService !== '' && str_contains($testService, 'NotificationProviderBindings::bindings') && str_contains($testService, 'WordPressEmailTransport') && str_contains($testService, 'MetaWhatsAppAdapter') && str_contains($testService, 'sendEventOnce') && str_contains($testService, 'NotificationCopyResolver') && !str_contains($testService, 'sendTest(') && !str_contains($testService, 'wp_mail('));
$fail('test failures and retries are recorded explicitly', str_contains($testService, "status='handed_off'") && str_contains($testService, "status='uncertain'") && str_contains($testService, "status='failed'") && str_contains($testService, 'function retry(') && str_contains($testService, "'retry_of'=>") && str_contains($testService, "mailbox delivery is not confirmed"));
$mailSettings = (string) file_get_contents($root . '/src/Integrations/WordPressMailSettings.php');
$rendererSource = (string) file_get_contents($root . '/src/Integrations/Notifications/DelnavazanEmailRenderer.php');
$fail('email transport binding is available when WordPress mail is ready', str_contains($mailSettings, "\$s->ready('email')"));
$fail('production email carries standard deliverability headers', str_contains($rendererSource, "Reply-To: ") && str_contains($rendererSource, "Auto-Submitted: auto-generated") && str_contains($rendererSource, "X-Auto-Response-Suppress: All"));
$fail('the retired Intro Payment Captured After Closure event is removed from the catalogue', !str_contains($catalogue, 'booking.payment_unreconciled.admin') && !str_contains($catalogue, 'Intro Payment Captured After Closure'));

/* 1b. The preview regression is fixed at the call site, not hidden behind a suppression. */
$fail('preview passes the locale into the primary action helper', str_contains($library, '$this->ctaFor($eventKey,$body,$variables,(string)(NotificationCatalogue::get($eventKey)[\'audience\']??\'student\'),$locale)'));
$fail('preview masks one-time secrets', str_contains($library, "foreach(array('claim_code','invitation_code') as \$secret)") && str_contains($library, "'[one-time code]'"));
$fail('preview test covers all four channels', is_file($root . '/tests/notification-preview-unit.php') && str_contains((string) file_get_contents($root . '/tests/notification-preview-unit.php'), "\$channelsSeen['website']"));
$fail('delivery status test exists', is_file($root . '/tests/notification-delivery-status-unit.php'));

/* 1c. Notifications opens on the single event catalogue; old tabs stay aliases or redirect to Diagnostics. */
$fail('events is the default workspace', str_contains($controller, "'events'=>'Events'") || str_contains($controller, "sanitize_key(wp_unslash((string)\$_GET['tab'])):'events'"));
$fail('legacy tab URLs are mapped', str_contains($controller, "'rules'=>'events'") && str_contains($controller, "'templates'=>'events'"));
$fail('legacy diagnostics redirects centrally', str_contains($controller, "page=dzn-system-health&component=notifications"));
$diagnostics = (string) file_get_contents($root . '/src/Admin/Controller/DiagnosticsController.php');
$overview = (string) file_get_contents($root . '/src/Admin/Controller/AcademyOperationsController.php');
$fail('the notifications component is honoured', str_contains($diagnostics, "\$component === 'notifications'") && str_contains($diagnostics, 'renderNotificationAttention()'));
$fail('the failure card explains every actionable class', str_contains($diagnostics, "'retry_exhausted'") && str_contains($diagnostics, "'stuck_lease'") && str_contains($diagnostics, "'orphan_outbox_row'") && str_contains($diagnostics, "'unregistered_intent'"));
$fail('the register links each failure to its owning record', str_contains($diagnostics, 'private static function notificationRecordUrl') && str_contains($diagnostics, "page=dzn-booking-request-coordination&booking_request_id=") && str_contains($diagnostics, "page=dzn-lesson&id="));
$fail('the retry stays bound to one exact notification', str_contains($diagnostics, 'from its owning record or from the row below') && str_contains($diagnostics, "ACTION_RETRY = 'dzn_notification_retry_exact'") && str_contains($diagnostics, 'NotificationManualDeliveryService') && str_contains($diagnostics, "current_user_can('dzn_operate_notification_dispatch')") && str_contains($diagnostics, 'check_admin_referer(self::ACTION_RETRY)') && str_contains($diagnostics, "'diagnostics-retry:' . \$notificationId"));
$fail('the retry surface accepts no recipient or template', !str_contains($diagnostics, 'name="recipient"') && !str_contains($diagnostics, 'name="template') && !str_contains($diagnostics, 'dzn_notification_manual_retry'));
$fail('the Overview card opens Diagnostics instead of the retired stub', str_contains($overview, 'notificationAttention(') && str_contains($overview, "'dzn-system-health'") && str_contains($overview, "'dzn-notifications'") && !str_contains($overview, 'dzn-communications'));
$fail('an unconfigured event route is not counted as a delivery failure', !str_contains(preg_replace('/\/\*\*.*?\*\//s', '', $overview), "(int) (\$report['unroutable_intent']"));
$fail('the shared outbox is scoped to notification aggregates', str_contains((string) file_get_contents($root . '/src/Core/Application/NotificationRule.php'), 'OUTBOX_AGGREGATES') && str_contains((string) file_get_contents($root . '/src/Core/Application/NotificationDiagnosticsReadService.php'), 'OUTBOX_AGGREGATES') && str_contains((string) file_get_contents($root . '/src/Core/Application/NotificationDiagnosticsReadService.php'), "notification_id IS NOT NULL AND status='leased'"));
$fail('one event table uses combined search and compact filters', str_contains($controller, 'name="search"') && str_contains($controller, 'name="category"') && str_contains($controller, 'name="recipient"') && str_contains($controller, 'name="status"'));
$fail('all four delivery methods are rendered together', str_contains($controller, "array('website','email','whatsapp','sms')"));
$fail('effective status replaces legacy readiness columns', str_contains($controller, 'name="status"') && str_contains($controller, 'dzn-notif-grid-cards') && !str_contains($controller, '<th>Template readiness</th>') && !str_contains($controller, '<th>Latest delivery</th>'));
$fail('the editor opens in the workspace without leaving it', str_contains($controller, 'self::renderEvents();') && str_contains($controller, 'id="dzn-notif-drawer"') && str_contains($controller, 'self::renderEditor(new NotificationTemplateLibrary()'));
$fail('table filters survive editor navigation', str_contains($controller, 'private static function editorUrl') && str_contains($controller, 'filter_context'));
$fail('the template editor opens as a drawer that preserves the list position', str_contains($controller, 'class="dzn-notif-drawer"') && str_contains($controller, 'dzn-notif-drawer-close') && str_contains($controller, '#event-') && str_contains($controller, 'scroll-margin-top'));
$fail('reschedule families are genuinely collapsible', str_contains($controller, '<details><summary><strong>') && str_contains($controller, 'private static function eventFamily'));
$fail('purpose copy is event-specific or family-specific', str_contains($catalogue, 'private static function purpose') && !str_contains($catalogue, 'This message tells the recipient what happened'));
$fail('global channel policy editor is removed', !str_contains($controller, 'dzn_notification_channel_policy') && !str_contains($library, 'OPTION_CHANNEL_POLICY'));
$fail('the retired category override is deleted during admin upgrade', str_contains($library, 'retireLegacyCategoryPolicy') && str_contains($library, "delete_option(\$key)"));
$fail('generic notification resend surface is removed', !str_contains($controller, 'dzn_notification_manual_retry') && !str_contains($controller, 'Review a specific notification for resend'));
$fail('provider mapping lives with the WhatsApp template editor', str_contains($controller, 'private static function renderProviderMapping') && str_contains($controller, "if(\$channel!=='whatsapp')return;"));
$fail('admin and transport share one Meta provider mapping authority', str_contains($library, 'MetaWhatsAppTemplateAuthority') && str_contains($adapter, 'MetaWhatsAppTemplateAuthority') && str_contains($authority, 'parameter_count') && str_contains($authority, 'CONTRACT_MISMATCH'));
$fail('only a registry-owned provider record may claim an event', str_contains($authority, 'MetaWhatsAppTemplateRegistry::definition') && str_contains($authority, 'MetaWhatsAppTemplateRegistry::nameForEvent'));
$fail('discovered mappings do not expose a duplicate manual editor', str_contains($controller, "(\$mapping['source']??'')==='discovery'") && str_contains($controller, 'verified Meta template discovery record'));
$fail('retired providers are not presented as implemented', !str_contains($controller, 'Twilio') && !str_contains($controller, 'Telnyx') && !str_contains((string) file_get_contents($root . '/src/Admin/Controller/IntegrationControlPlaneController.php'), 'Telnyx'));

/* 1d. Booking and class records show the shared delivery status vocabulary. */
$fail('booking records show notification status', str_contains((string) file_get_contents($root . '/src/Admin/Controller/BookingRequestController.php'), "renderRecordStatus('booking_request'"));
$fail('class records show notification status', str_contains((string) file_get_contents($root . '/src/Admin/Controller/ScreenController.php'), "renderRecordStatus('lesson'"));
$fail('the status reader keeps hand-off separate from confirmation', str_contains((string) file_get_contents($root . '/src/Core/Application/NotificationDeliveryStatusReadService.php'), 'HANDED_OFF') && str_contains((string) file_get_contents($root . '/src/Core/Application/NotificationDeliveryStatusReadService.php'), 'DELIVERY_CONFIRMED'));

/* 2. Publishing keeps the immutable canonical model and never rewrites a stored version body. */
$fail('publish uses the canonical service', str_contains($library, 'NotificationTemplateService') && str_contains($library, 'registerVersion(') && str_contains($library, 'activateVersion('));
$fail('version body is immutable', str_contains($library, 'A template version is immutable') && str_contains($library, 'if(isset($bodies[$versionId]))return;'));
$fail('copy is keyed by version id', str_contains($library, 'template_version_id') && str_contains($library, 'OPTION_COPY_VERSIONS'));
$fail('no provider credential is stored', !str_contains($library, 'api_key') && !str_contains($library, 'access_token') && !str_contains($library, 'client_secret'));

/* 3. The catalogue is a single definition source with categories, authorities and channel policy. */
foreach (array('CATEGORIES', 'TASKS', 'taskKey', 'AUTHORITIES', 'IMPLEMENTATION', 'variables', 'defaultCopy', 'templateKey', 'isMandatory') as $needle) {
    $fail('catalogue exposes ' . $needle, str_contains($catalogue, $needle));
}
$fail('removed one-time secret events are absent', !str_contains($catalogue, "'account.claim_issued.student'") && !str_contains($catalogue, "'teacher.invitation_issued.teacher'"));
$fail('account-claim mobile routes are administrator-controlled and audited', !str_contains($library, 'notification_channel_secure_route') && str_contains($library, "audit(\$enabled?'enable_channel':'disable_channel'"));
$fail('the Meta template category must match the reviewed event contract', str_contains($authority, "Meta reports the template category") && str_contains($authority, "\$definition['category']") && str_contains((string) file_get_contents($root . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php'), "'post_intro.survey.student'=>array('category'=>'UTILITY'") && str_contains((string) file_get_contents($root . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php'), "'lesson.reminder.student'=>array('category'=>'UTILITY'"));
$fail('new intro bookings record an admin inbox alert', str_contains($catalogue, "'booking.submitted.admin'") && str_contains($submission, "PortalNotificationRecorder::admin('booking.submitted.admin'"));

/* 3b. Mobile activation is limited to methods a real producer sends. */
$fail('catalogue declares the mobile producer map', str_contains($catalogue, 'MOBILE_PRODUCER_CHANNELS') && str_contains($catalogue, 'producesMobileChannel'));
$fail('bulk mobile activation uses the producer map', str_contains($controller, 'producesMobileChannel') && !str_contains($controller, "(string)(\$event['category']??'')!=='operational'"));
$fail('a method without a producer is not switchable', str_contains($controller, "'no_producer'") && str_contains($controller, 'has no sender for that mobile method'));
$fail('WhatsApp readiness ignores events with no producer', str_contains((string) file_get_contents($root . '/src/Integrations/Notifications/WhatsAppProviderReadinessReadService.php'), "producesMobileChannel(\$eventKey,'whatsapp')"));
require_once $root . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $root . '/src/Integrations/Notifications/NotificationCatalogue.php';
$catalogueClass = 'Delnavazan\\Platform\\Integrations\\Notifications\\NotificationCatalogue';
$mobileMap = $catalogueClass::MOBILE_PRODUCER_CHANNELS;
$fail('mobile producer map is not empty', $mobileMap !== array());
foreach ($mobileMap as $mobileEvent => $mobileChannels) {
    $fail('mobile producer event exists: ' . $mobileEvent, $catalogueClass::get($mobileEvent) !== null);
    foreach ($mobileChannels as $mobileChannel) {
        $fail('mobile producer channel is known: ' . $mobileEvent, in_array($mobileChannel, array('whatsapp', 'sms'), true));
    }
}
$fail('the confirmed booking has a WhatsApp producer', $catalogueClass::producesMobileChannel('booking.confirmed.student', 'whatsapp'));
$fail('student booking is WhatsApp-only', $catalogueClass::producesMobileChannel('booking.confirmed.student', 'whatsapp') && !$catalogueClass::producesMobileChannel('booking.confirmed.student', 'sms'));
$fail('removed student reschedule has no catalogue event or WhatsApp producer', $catalogueClass::get('reschedule.change.proposed.student') === null && !$catalogueClass::producesMobileChannel('reschedule.change.proposed.student', 'whatsapp'));
$fail('removed student intro cancellation has no catalogue event or WhatsApp producer', $catalogueClass::get('booking.cancelled.student') === null && !$catalogueClass::producesMobileChannel('booking.cancelled.student', 'whatsapp'));
$fail('the retired session-count renewal reminder has no WhatsApp producer', !$catalogueClass::producesMobileChannel('renewal.reminder.student', 'whatsapp'));
$fail('the feedback survey has a WhatsApp producer', $catalogueClass::producesMobileChannel('post_intro.survey.student', 'whatsapp'));
$fail('teacher new intro uses SMS', $catalogueClass::producesMobileChannel('booking.new.teacher', 'sms'));
$fail('coordination Teacher broadcast uses SMS and never WhatsApp', $catalogueClass::producesMobileChannel('booking.coordination.teacher', 'sms') && !$catalogueClass::producesMobileChannel('booking.coordination.teacher', 'whatsapp'));
$fail('coordination Teacher broadcast is declared in the catalogue', $catalogueClass::get('booking.coordination.teacher') !== null);
$fail('the remaining teacher lifecycle notices use SMS', $catalogueClass::producesMobileChannel('reschedule.change.rejected.teacher', 'sms') && $catalogueClass::producesMobileChannel('reschedule.replacement.rejected.teacher', 'sms') && $catalogueClass::producesMobileChannel('attendance.absence_reported.teacher', 'sms'));
$fail('teacher lifecycle notices never use WhatsApp', !$catalogueClass::producesMobileChannel('attendance.absence_reported.teacher', 'whatsapp') && !$catalogueClass::producesMobileChannel('reschedule.change.rejected.teacher', 'whatsapp') && !$catalogueClass::producesMobileChannel('reschedule.replacement.rejected.teacher', 'whatsapp'));
$fail('the intro class reminder is a student WhatsApp event', $catalogueClass::producesMobileChannel('booking.intro_reminder.student', 'whatsapp') && !$catalogueClass::producesMobileChannel('booking.intro_reminder.student', 'sms'));
$fail('the intro reminder appears in the Intro Lessons filter', $catalogueClass::taskKey('booking.intro_reminder.student') === 'enrolment_booking' && (string)($catalogueClass::get('booking.intro_reminder.student')['category']??'') === 'booking');
$fail('the intro reminder is one-shot and bounded to the next 24 hours', str_contains((string) file_get_contents($root . '/src/Integrations/IntroReminderWorker.php'), 'DATE_ADD(UTC_TIMESTAMP(),INTERVAL %d SECOND)') && str_contains((string) file_get_contents($root . '/src/Integrations/IntroReminderWorker.php'), 'NOT EXISTS (SELECT 1 FROM') && str_contains((string) file_get_contents($root . '/src/Core/Application/BookingNotificationRelevance.php'), "kind === 'intro_reminder'"));
$fail('the intro reminder scheduler is registered and runs one day before the class', str_contains((string) file_get_contents($root . '/delnavazan-platform.php'), 'IntroReminderWorker::register') && str_contains((string) file_get_contents($root . '/src/Integrations/IntroReminderWorker.php'), 'LEAD_SECONDS=86400') && str_contains((string) file_get_contents($root . '/src/Integrations/IntroReminderWorker.php'), "KIND='intro_reminder'"));
$fail('the renewal date notices have WhatsApp producers', $catalogueClass::producesMobileChannel('renewal.reminder_14d.student', 'whatsapp') && $catalogueClass::producesMobileChannel('renewal.reminder_7d.student', 'whatsapp') && $catalogueClass::producesMobileChannel('renewal.reminder_due.student', 'whatsapp'));
$fail('the manual-payment and guarantee renewal notices are not WhatsApp', !$catalogueClass::producesMobileChannel('renewal.manual_payment_required.student', 'whatsapp') && !$catalogueClass::producesMobileChannel('renewal.guarantee_deadline_approaching.student', 'whatsapp'));
$fail('the teacher cancellation is SMS-only', $catalogueClass::producesMobileChannel('booking.cancelled.teacher', 'sms') && !$catalogueClass::producesMobileChannel('booking.cancelled.teacher', 'whatsapp'));
$fail('the retained teacher intro cancellation is labelled without the lesson/decline split', $catalogueClass::get('booking.cancelled.student') === null && (string)($catalogueClass::get('booking.cancelled.teacher')['label']??'') === 'Intro Cancelled');
$fail('the retired intro notifications are gone', $catalogueClass::get('booking.declined.student') === null && $catalogueClass::get('booking.payment_lapsed.student') === null && $catalogueClass::get('booking.payment_lapsed.teacher') === null && $catalogueClass::get('booking.payment_conflict.student') === null && $catalogueClass::get('booking.payment_conflict.admin') === null && $catalogueClass::get('booking.terminal.student') === null && $catalogueClass::get('booking.requested.student') === null && $catalogueClass::get('booking.expired.teacher') === null && $catalogueClass::get('booking.hold.teacher') === null && $catalogueClass::get('booking.rescheduled.teacher') === null);
$fail('one-time account codes have no mobile producer', !$catalogueClass::producesMobileChannel('account.claim_issued.student', 'whatsapp') && !$catalogueClass::producesMobileChannel('account.claim_issued.student', 'sms'));
$fail('removed consent notices have no catalogue event or mobile producer', $catalogueClass::get('consent.student_required.student') === null && !$catalogueClass::producesMobileChannel('consent.student_required.student', 'whatsapp'));
$fail('only the new intro admin event has a mobile producer', (static function () use ($mobileMap): bool {
    $admin = array();
    foreach ($mobileMap as $eventKey => $channels) if (str_ends_with((string) $eventKey, '.admin')) $admin[$eventKey] = $channels;
    return array_keys($admin) === array('booking.submitted.admin') && in_array('whatsapp', $admin['booking.submitted.admin'], true);
})());
$notifier = (string) file_get_contents($root . '/src/Core/Application/AdminIntroWhatsAppNotifier.php');
$fail('admin WhatsApp is limited to the new intro event', str_contains($notifier, "EVENT_KEY='booking.submitted.admin'") && !str_contains($notifier, 'booking.escalation') && !str_contains($notifier, 'booking.referral'));
$fail('admin WhatsApp uses the operations number and a collision-free event send', str_contains($notifier, "'admin_whatsapp_number'") && str_contains($notifier, 'sendEventOnce') && str_contains($notifier, "'dzn-admin-intro:'") && str_contains($notifier, 'NotificationChannelPolicy::allows'));
$adapterSource=(string)file_get_contents($root.'/src/Integrations/MetaWhatsAppAdapter.php');
$eventSend=substr($adapterSource,(int)strpos($adapterSource,'function sendEventOnce'),(int)strpos($adapterSource,'public function sendManual')-(int)strpos($adapterSource,'function sendEventOnce'));
$fail('the admin event send never reuses a numeric booking-notification id', $eventSend!=='' && str_contains($eventSend,'event_once_') && str_contains($eventSend,'sendManual') && str_contains($eventSend,'idempotencyKey') && str_contains($eventSend,'eventMapping'));
$fail('admin WhatsApp is scheduled after the intake commit', str_contains((string) file_get_contents($root . '/src/Core/Application/BookingRequestSubmissionService.php'), 'AdminIntroWhatsAppNotifier::schedule') && str_contains((string) file_get_contents($root . '/src/Core/Application/BookingStudentAccountService.php'), 'AdminIntroWhatsAppNotifier::schedule'));
$receipt = (string) file_get_contents($root . '/src/Core/Application/OperationalNotificationReceipt.php');
$fail('operational receipts use the unique audit key', str_contains($receipt, 'platform_audit_events') && str_contains($receipt, 'idempotency_key') && str_contains($receipt, 'return $ok!==false;'));
$fail('lesson and renewal sends claim a durable receipt', str_contains((string) file_get_contents($root . '/src/Core/Application/LessonLifecycleNotificationService.php'), "OperationalNotificationReceipt::claim(") && str_contains((string) file_get_contents($root . '/src/Core/Application/RenewalAutomationNotificationService.php'), "OperationalNotificationReceipt::claim(") && !is_file($root . '/src/Core/Application/PaymentRefundNotificationService.php'));
$fail('mobile methods without a producer are not offered', str_contains($library, 'producesMobileChannel($eventKey,$channel)') && !str_contains($library, 'return $event!==null&&in_array($channel,(array)$event[\'channels\'],true);'));
$fail('the card renders only offered methods', str_contains($controller, "foreach((array)\$row['offered'] as \$channel)"));
$fail('the editor hides an unoffered method', str_contains($controller, 'if(!$library->channelOffered($eventKey,$channel))continue;'));
$fail('blocked-mobile cleanup is registered and gated', str_contains($controller, 'disableBlockedMobile') && str_contains($controller, 'dzn_notification_disable_blocked_mobile') && str_contains($controller, 'check_admin_referer(\'dzn_notification_disable_blocked_mobile\')'));
$fail('blocked-mobile cleanup only disables what cannot send', str_contains($controller, 'producesMobileChannel($eventKey,$channel)&&self::channelBlocker($library,$eventKey,$channel)===null') && str_contains($controller, 'saveEventChannel($eventKey,$channel,false)'));
$fail('WhatsApp readiness uses the Meta event transport', str_contains($controller, 'new MetaWhatsAppConfiguration($settings)') && str_contains($controller, '->sendReady()'));
$testRunner = (string) file_get_contents($root . '/src/Integrations/IntegrationTestRunner.php');
$fail('the WhatsApp test requires Meta event readiness', str_contains($testRunner, 'meta_whatsapp_configuration_incomplete') && str_contains($testRunner, 'test_template_not_approved'));
$fail('the WhatsApp test uses the approved Meta transport only', str_contains($testRunner, 'MetaWhatsAppTemplateAuthority') && !str_contains($testRunner, 'Telnyx'));

/* 4. Inbox storage is contact-free and read state is scoped to the linked WordPress user. */
$fail('migration creates the inbox table', str_contains($migration, 'portal_notifications') && str_contains($migration, 'UNIQUE KEY dedupe_key'));
$fail('inbox never stores contact or provider data', str_contains($migration, "'email','phone','whatsapp','secret','token','payload','provider'"));
$fail('mark read is owner-scoped in SQL', str_contains($inbox, 'WHERE id=%d AND wp_user_id=%d'));
$fail('inbox query is user-scoped', str_contains($inbox, 'WHERE wp_user_id=%d'));
$fail('dedupe is a keyed digest', str_contains($inbox, 'hash_hmac(') && str_contains($inbox, 'dedupe_key'));

/* 5. Both portals notify, but only the Teacher keeps an owned list behind a bell;
   the Student reads the single dismissible banner, and a read action is never a business approval. */
$fail('student shell surfaces notices through the banner, not a bell', ! str_contains($studentShell, 'dzn-appbar__bell') && str_contains($studentShell, "dzn_theme_portal_component( 'notification-banner'"));
$fail('teacher shell has a bell', str_contains($teacherShell, 'dzn-tp-appbar__bell') && str_contains($teacherShell, 'dzn-tp-appbar__badge'));
$fail('student inbox has read state and nonce', str_contains($studentInbox, 'dzn_portal_notification_read') && str_contains($studentInbox, 'dzn_theme_nonce_field'));
preg_match_all('/name="action" value="([^"]*)"/', $studentInbox, $studentInboxActions);
$fail('student inbox never approves a business action', array() !== $studentInboxActions[1] && array_diff($studentInboxActions[1], array('dzn_portal_notification_read', 'dzn_portal_notification_read_all')) === array());

/* The required source gate also executes the permission-scoped diagnostics cache unit. */
(static function (): void { require __DIR__ . '/diagnostic-registry-unit.php'; })();

echo "Notification management contract passed\n";
