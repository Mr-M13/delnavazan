<?php
/**
 * Notification diagnostics contract (live path).
 *
 * Replaces the stale retired-UI assertion with coverage of the canonical
 * NotificationDiagnosticsReadService -> DiagnosticRegistry / DiagnosticsController
 * path, the aggregate-only privacy boundary, and removal of the duplicate
 * notification projection from IntegrationControlPlaneReadService. The existing
 * diagnostics failure-honesty unit is executed in this process to verify
 * unavailable-vs-empty honesty for the real readers and rendered screens.
 */
error_reporting(E_ALL);

$root = dirname(__DIR__);
$readPath = $root . '/src/Core/Application/NotificationDiagnosticsReadService.php';
$registryPath = $root . '/src/Core/Application/Diagnostics/DiagnosticRegistry.php';
$controllerPath = $root . '/src/Admin/Controller/DiagnosticsController.php';
$managementPath = $root . '/src/Admin/Controller/NotificationManagementController.php';
$integrationPath = $root . '/src/Core/Application/IntegrationControlPlaneReadService.php';
$files = array(
    'read' => $readPath,
    'registry' => $registryPath,
    'controller' => $controllerPath,
    'management' => $managementPath,
    'integration' => $integrationPath,
);
$sources = array();
foreach ($files as $name => $path) {
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Notification diagnostics contract source missing: ' . $name);
    }
    $contents = file_get_contents($path);
    if (!is_string($contents) || $contents === '') {
        throw new RuntimeException('Notification diagnostics contract source unreadable or empty: ' . $name);
    }
    $sources[$name] = $contents;
}
$failures = array();
$check = static function (string $name, bool $ok) use (&$failures): void {
    if (!$ok) $failures[] = $name;
};
$contains = static function (string $source, string $needle): bool {
    return strpos($source, $needle) !== false;
};

/* Canonical aggregate read path and vocabulary. */
$read = $sources['read'];
foreach (array(
    'final class NotificationDiagnosticsReadService',
    'NotificationSupport::requireCapability(NotificationRule::READ_CAPABILITY)',
    'countsByState',
    'unregistered_intent',
    'unroutable_intent',
    'orchestration_backlog',
    'stuck_lease',
    'expired_lease',
    'orphan_outbox_row',
    'retry_exhausted',
    'retry_window_exhausted',
    'countQuery',
) as $needle) {
    $check('canonical notification diagnostics read retains ' . $needle, $contains($read, $needle));
}
foreach (array('recipient_contact_envelope', 'provider_event_reference_digest', 'contact_envelope', 'contact_digest', 'recipient_digest', 'access_token', 'app_secret') as $needle) {
    $check('notification diagnostics read selects no sensitive field ' . $needle, !$contains($read, $needle));
}

/* Live consumers: registry, controller and legacy redirect. */
$registry = $sources['registry'];
$controller = $sources['controller'];
$management = $sources['management'];
foreach (array('NotificationDiagnosticsReadService', 'checkNotificationQueue', 'checkNotificationFailures', 'checkNotificationSms') as $needle) {
    $check('diagnostic registry uses live notification diagnostics ' . $needle, $contains($registry, $needle));
}
foreach (array(
    'NotificationDiagnosticsReadService',
    'Notification delivery attention',
    'Notification delivery diagnostics are unavailable.',
    'renderNotificationAttention',
) as $needle) {
    $check('diagnostics controller retains live notification surface ' . $needle, $contains($controller, $needle));
}
$check('notification attention invokes live report', $contains($controller, '(new NotificationDiagnosticsReadService())->report();'));
$check('notification attention catches read failure', $contains($controller, 'catch (\\Throwable)'));
$check('notification attention reports unavailable on failure', $contains($controller, 'Notification delivery diagnostics are unavailable.'));
$check('diagnostic registry isolates notification read failure', $contains($registry, 'diagnostic_check_failed') || $contains($registry, 'catch (\\Throwable'));
foreach (array('Delivery diagnostics have moved', 'dzn-system-health', 'component=notifications', 'Open Diagnostics') as $needle) {
    $check('notification management redirects to live diagnostics ' . $needle, $contains($management, $needle));
}

/* Dispose duplicate notification projection from integration control-plane. */
$integration = $sources['integration'];
foreach (array('dzn_notifications', 'dzn_notification_deliveries', 'NotificationRuntimeFactory', '$notificationStates', 'delivery_states') as $needle) {
    $check('integration control-plane no longer duplicates notification projection ' . $needle, !$contains($integration, $needle));
}
foreach (array('recipient_contact_envelope', 'provider_event_reference_digest') as $needle) {
    $check('integration control-plane exposes no sensitive notification field ' . $needle, !$contains($integration, $needle));
}

if ($failures !== array()) {
    throw new RuntimeException('Notification diagnostics contract failed: ' . implode('; ', $failures));
}

/* Execute the existing live-reader/renderer failure-honesty unit in this process. */
ob_start();
require __DIR__ . '/diagnostics-read-service-unit.php';
$honestyOutput = (string) ob_get_clean();
if (strpos($honestyOutput, 'DiagnosticsReadService failure honesty unit passed') === false) {
    throw new RuntimeException('Notification diagnostics behavior unit did not report pass: ' . trim($honestyOutput));
}
echo "notification-diagnostics-contract: OK\n";
