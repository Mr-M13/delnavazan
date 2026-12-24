<?php
/**
 * Synthetic execution coverage for the Configuration Centre REST handlers
 * (ORP-GOV-001 / ORP-GOV-002). Uses stubbed WordPress REST classes and an
 * in-memory repository; no WordPress, database or network access.
 */
namespace {
    if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');
    if (!class_exists('WP_Error')) {
        final class WP_Error {
            public function __construct(public string $code, public string $message, public array $data = array()) {}
        }
    }
    if (!class_exists('WP_REST_Response')) {
        final class WP_REST_Response {
            public function __construct(public mixed $data = null, public int $status = 200) {}
        }
    }
    if (!class_exists('WP_REST_Request')) {
        final class WP_REST_Request {
            public function __construct(private array $json = array()) {}
            public function get_json_params(): array { return $this->json; }
            public function get_params(): array { return $this->json; }
        }
    }
    $GLOBALS['dzn_rest_test_logged_in'] = true;
    $GLOBALS['dzn_rest_test_caps'] = null;
    if (!function_exists('is_user_logged_in')) { function is_user_logged_in(): bool { return (bool) ($GLOBALS['dzn_rest_test_logged_in'] ?? true); } }
    if (!function_exists('current_user_can')) { function current_user_can(string $capability): bool { $caps = $GLOBALS['dzn_rest_test_caps'] ?? null; return $caps === null ? true : in_array($capability, (array) $caps, true); } }
    if (!function_exists('get_current_user_id')) { function get_current_user_id(): int { return 7; } }
    if (!function_exists('sanitize_text_field')) { function sanitize_text_field(string $value): string { return trim($value); } }
    if (!function_exists('sanitize_key')) { function sanitize_key(string $value): string { return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)); } }
    if (!function_exists('sanitize_textarea_field')) { function sanitize_textarea_field(string $value): string { return trim($value); } }
    if (!function_exists('register_rest_route')) { function register_rest_route(string $namespace, string $route, array $args = array()): void { $GLOBALS['dzn_rest_routes'][$namespace][$route] = $args; } }
    if (!function_exists('get_post_type')) { function get_post_type(int $id): string { return 'attachment'; } }
    if (!function_exists('wp_attachment_is_image')) { function wp_attachment_is_image(int $id): bool { return true; } }
}

namespace Delnavazan\Platform\Core\Configuration {
    require_once __DIR__ . '/../src/Core/Configuration/ConfigurationCatalogue.php';
    require_once __DIR__ . '/../src/Core/Configuration/ConfigurationValidator.php';
    require_once __DIR__ . '/../src/Core/Configuration/ConfigurationRepositoryInterface.php';
    require_once __DIR__ . '/../src/Core/Configuration/ConfigurationService.php';

    if (!class_exists(__NAMESPACE__ . '\\WordPressConfigurationRepository')) {
        final class WordPressConfigurationRepository implements ConfigurationRepositoryInterface {
            public static array $active = array();
            public static array $drafts = array();
            public static array $versions = array();
            public function activeRows(): array { return self::$active; }
            public function draft(string $id): ?array { return self::$drafts[$id] ?? null; }
            public function ownerDraft(int $ownerId): ?array { return null; }
            public function saveDraft(string $id, int $ownerId, array $baseVersions, array $changes, string $reason, string $status, string $now): void { throw new \RuntimeException('unexpected_write'); }
            public function transaction(callable $callback) { throw new \RuntimeException('unexpected_write'); }
            public function lockKeys(array $keys): array { throw new \RuntimeException('unexpected_write'); }
            public function writeValues(int $actorId, string $batchId, string $reason, string $now, array $values, bool $force = false): array { throw new \RuntimeException('unexpected_write'); }
            public function command(string $idempotencyKey): ?array { return null; }
            public function saveCommand(string $idempotencyKey, string $operation, int $actorId, array $result, string $now, ?string $batchId): void { throw new \RuntimeException('unexpected_write'); }
            public function history(string $key, int $limit = 100): array { return array(); }
            public function version(string $key, int $version): ?array { return self::$versions[$key][$version] ?? null; }
            public function audit(string $event, string $key, int $actorId, ?string $batchId, string $reason, string $now): void { throw new \RuntimeException('unexpected_write'); }
        }
    }
}

namespace Delnavazan\Platform\Integrations\Configuration {
    require_once __DIR__ . '/../src/Integrations/Configuration/ConfigurationRestController.php';

    use Delnavazan\Platform\Core\Configuration\WordPressConfigurationRepository;
    use WP_Error;
    use WP_REST_Request;
    use WP_REST_Response;

    $assert = static function (bool $ok, string $message): void {
        if (!$ok) throw new \RuntimeException('Configuration REST controller unit failed: ' . $message);
    };

    WordPressConfigurationRepository::$active = array(
        'feature.public_announcements' => array('value' => false, 'version' => 2),
    );
    WordPressConfigurationRepository::$drafts = array(
        'draft-1' => array(
            'id' => 'draft-1', 'owner_id' => 7, 'status' => 'draft',
            'base_versions' => array('feature.public_announcements' => 2),
            'changes' => array('feature.public_announcements' => true), 'reason' => 'test',
        ),
    );
    WordPressConfigurationRepository::$versions = array(
        'feature.public_announcements' => array(1 => array('value' => false)),
    );

    ConfigurationRestController::register();
    $routes = $GLOBALS['dzn_rest_routes'][ConfigurationRestController::NAMESPACE] ?? array();
    $assert(count($routes) === 9, 'all configuration routes must be registered');
    $checkPermission = static function (string $route, string $capability) use ($assert, $routes): void {
        $callback = $routes[$route]['permission_callback'] ?? null;
        $assert(is_callable($callback), 'route permission callback missing: ' . $route);
        $GLOBALS['dzn_rest_test_caps'] = null;
        $GLOBALS['dzn_rest_test_logged_in'] = false;
        $assert($callback() === false, 'logged-out request must fail permission: ' . $route);
        $GLOBALS['dzn_rest_test_logged_in'] = true;
        $GLOBALS['dzn_rest_test_caps'] = array();
        $assert($callback() === false, 'missing capability must fail permission: ' . $route);
        $GLOBALS['dzn_rest_test_caps'] = array($capability);
        $assert($callback() === true, 'required capability must pass permission: ' . $route);
        $GLOBALS['dzn_rest_test_logged_in'] = true;
        $GLOBALS['dzn_rest_test_caps'] = null;
    };
    $checkPermission('/configuration/values', 'dzn_view_configuration');
    $checkPermission('/configuration/validate', 'dzn_manage_configuration');
    $checkPermission('/configuration/draft', 'dzn_manage_configuration');
    $checkPermission('/configuration/publish', 'dzn_publish_configuration');
    $checkPermission('/configuration/restore', 'dzn_publish_configuration');

    $values = ConfigurationRestController::values();
    $assert($values instanceof WP_REST_Response && $values->status === 200, 'GET values must return 200');
    $assert(($values->data['values']['feature.public_announcements']['version'] ?? null) === 2, 'values must carry active version');
    $assert(($values->data['values']['feature.public_announcements']['value'] ?? null) === false, 'values must carry active value');
    $assert(array_key_exists('feature.public_announcements', $values->data['all'] ?? array()), 'values must include all active values');

    $validated = ConfigurationRestController::validate(new WP_REST_Request(array(
        'values' => array('feature.public_announcements' => true),
    )));
    $assert($validated instanceof WP_REST_Response && $validated->status === 200, 'POST validate must accept request values');
    $assert(($validated->data['valid'] ?? false) === true && ($validated->data['values']['feature.public_announcements'] ?? null) === true, 'POST validate must return cleaned values');

    $unknown = ConfigurationRestController::validate(new WP_REST_Request(array(
        'values' => array('notifications.email_template' => 'x'),
    )));
    $assert($unknown instanceof WP_Error && $unknown->message === 'configuration_key_unknown', 'unknown key must map to safe machine code');

    foreach (array('missing' => array(), 'empty' => array('values' => array()), 'non_array' => array('values' => 'x')) as $label => $payload) {
        $rejected = ConfigurationRestController::validate(new WP_REST_Request($payload));
        $assert($rejected instanceof WP_Error && $rejected->message === 'configuration_changes_required', 'validate must reject ' . $label . ' values');
        $assert(($rejected->data['status'] ?? null) === 400, 'validate rejection status must be 400 for ' . $label);
    }

    $draftPreview = ConfigurationRestController::publish(new WP_REST_Request(array(
        'draft_id' => 'draft-1', 'dry_run' => true, 'reason' => 'preview',
    )));
    $assert($draftPreview instanceof WP_REST_Response && $draftPreview->status === 200, 'owned-draft dry-run must return 200');
    $assert(($draftPreview->data['dry_run'] ?? false) === true && ($draftPreview->data['draft_id'] ?? null) === 'draft-1', 'owned-draft dry-run must preview the draft');

    WordPressConfigurationRepository::$drafts['draft-1']['owner_id'] = 8;
    $wrongOwner = ConfigurationRestController::publish(new WP_REST_Request(array(
        'draft_id' => 'draft-1', 'dry_run' => true, 'reason' => 'preview wrong owner',
    )));
    $assert($wrongOwner instanceof WP_Error && $wrongOwner->message === 'draft_unavailable', 'other owner draft must be unavailable');
    WordPressConfigurationRepository::$drafts['draft-1']['owner_id'] = 7;
    WordPressConfigurationRepository::$drafts['draft-1']['status'] = 'published';
    $notDraft = ConfigurationRestController::publish(new WP_REST_Request(array(
        'draft_id' => 'draft-1', 'dry_run' => true, 'reason' => 'preview not draft',
    )));
    $assert($notDraft instanceof WP_Error && $notDraft->message === 'draft_unavailable', 'non-draft row must be unavailable');
    WordPressConfigurationRepository::$drafts['draft-1']['status'] = 'draft';

    $staleDraft = WordPressConfigurationRepository::$drafts['draft-1'];
    $staleDraft['base_versions'] = array('feature.public_announcements' => 1);
    WordPressConfigurationRepository::$drafts['draft-1'] = $staleDraft;
    $staleDraftResult = ConfigurationRestController::publish(new WP_REST_Request(array(
        'draft_id' => 'draft-1', 'dry_run' => true, 'reason' => 'preview stale',
    )));
    $assert($staleDraftResult instanceof WP_Error && $staleDraftResult->message === 'stale_configuration_version', 'stale draft dry-run must be rejected');
    WordPressConfigurationRepository::$drafts['draft-1'] = $staleDraft;
    WordPressConfigurationRepository::$drafts['draft-1']['base_versions'] = array('feature.public_announcements' => 2);

    $freshValues = ConfigurationRestController::publish(new WP_REST_Request(array(
        'values' => array('feature.public_announcements' => true),
        'expected_versions' => array('feature.public_announcements' => 2),
        'dry_run' => true, 'reason' => 'preview values',
    )));
    $assert($freshValues instanceof WP_REST_Response && $freshValues->status === 200, 'fresh values dry-run must return 200');

    $staleValues = ConfigurationRestController::publish(new WP_REST_Request(array(
        'values' => array('feature.public_announcements' => true),
        'expected_versions' => array('feature.public_announcements' => 1),
        'dry_run' => true, 'reason' => 'preview stale values',
    )));
    $assert($staleValues instanceof WP_Error && $staleValues->message === 'stale_configuration_version', 'stale values dry-run must be rejected');

    $restorePreview = ConfigurationRestController::restore(new WP_REST_Request(array(
        'config_key' => 'feature.public_announcements', 'version' => 1, 'dry_run' => true,
    )));
    $assert($restorePreview instanceof WP_REST_Response && $restorePreview->status === 200, 'restore dry-run must return 200');
    $assert(($restorePreview->data['preview']['dry_run'] ?? false) === true, 'restore dry-run must be a preview');

    $missingRestore = ConfigurationRestController::restore(new WP_REST_Request(array(
        'config_key' => 'feature.public_announcements', 'version' => 99, 'dry_run' => true,
    )));
    $assert($missingRestore instanceof WP_Error && $missingRestore->message === 'configuration_version_not_found', 'missing restore version must map to safe code');

    $failMethod = (new \ReflectionClass(ConfigurationRestController::class))->getMethod('fail');
    $failMethod->setAccessible(true);
    $safeError = $failMethod->invoke(null, new \TypeError('internal secret engine detail'));
    $assert($safeError instanceof WP_Error && $safeError->message === 'configuration_request_failed', 'raw engine errors must not be exposed');
    $assert($safeError->data['status'] === 400, 'safe error status must remain 400');
}
