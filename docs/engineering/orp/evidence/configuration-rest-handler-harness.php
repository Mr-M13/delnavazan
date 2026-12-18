<?php
/**
 * Sanitized diagnostic harness for ORP-GOV-001 / ORP-GOV-002 evidence.
 *
 * Scope: exercises exact ConfigurationRestController handler methods with
 * minimal WordPress stubs and a stub repository. It does not boot WordPress,
 * execute REST dispatch, or touch a database. Run on native PHP 8.3:
 *   php docs/engineering/orp/evidence/configuration-rest-handler-harness.php
 */

namespace {
    final class WP_Error {
        public function __construct(public string $code, public string $message, public array $data = array()) {}
    }
    final class WP_REST_Response {
        public function __construct(public mixed $data = null, public int $status = 200) {}
    }
    final class WP_REST_Request {
        public function __construct(private array $json = array()) {}
        public function get_json_params(): array { return $this->json; }
        public function get_params(): array { return $this->json; }
    }
    function is_user_logged_in(): bool { return true; }
    function current_user_can(string $capability): bool { return true; }
    function get_current_user_id(): int { return 7; }
    function sanitize_text_field(string $value): string { return trim($value); }
    function sanitize_key(string $value): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)); }
    function sanitize_textarea_field(string $value): string { return trim($value); }
    function register_rest_route(string $namespace, string $route, array $args = array()): void {}
    function get_post_type(int $id): string { return 'attachment'; }
    function wp_attachment_is_image(int $id): bool { return true; }
}

namespace Delnavazan\Platform\Core\Configuration {
    interface ConfigurationRepositoryInterface {
        public function activeRows(): array;
    }
    final class WordPressConfigurationRepository implements ConfigurationRepositoryInterface {
        public function activeRows(): array { return array(); }
        public function draft(string $id): ?array {
            return array('owner_id' => 7, 'status' => 'draft', 'base_versions' => array('site.contact_logo_id' => 1));
        }
    }
    require_once __DIR__ . '/../../../../platform/src/Core/Configuration/ConfigurationCatalogue.php';
    require_once __DIR__ . '/../../../../platform/src/Core/Configuration/ConfigurationService.php';
}

namespace Delnavazan\Platform\Integrations\Configuration {
    require_once __DIR__ . '/../../../../platform/src/Integrations/Configuration/ConfigurationRestController.php';

    function emit_error(string $label, \Throwable $error): void {
        $message = str_replace(realpath(__DIR__ . '/../../../..') . '/', '<repo>/', $error->getMessage());
        $message = str_replace(__DIR__ . '/', '<repo>/docs/engineering/orp/evidence/', $message);
        echo $label . ' EXCEPTION=' . get_class($error) . ' MESSAGE=' . $message . PHP_EOL;
    }
    function emit_wp_error(string $label, \WP_Error $error): void {
        $message = str_replace(realpath(__DIR__ . '/../../../..') . '/', '<repo>/', $error->message);
        echo $label . ' WP_Error code=' . $error->code . ' status=' . (int) ($error->data['status'] ?? 0) . ' message=' . $message . PHP_EOL;
    }

    try {
        ConfigurationRestController::values();
        echo "VALUES NO_EXCEPTION\n";
    } catch (\Throwable $error) {
        emit_error('VALUES', $error);
    }

    $validatePass = false;
    try {
        $result = ConfigurationRestController::validate(new \WP_REST_Request(array('values' => array('site.contact_logo_id' => 4))));
        if ($result instanceof \WP_Error) {
            emit_wp_error('VALIDATE', $result);
        } else {
            $validatePass = true;
            echo "VALIDATE RESPONSE status=" . $result->status . "\n";
        }
    } catch (\Throwable $error) {
        emit_error('VALIDATE', $error);
    }
    if (!$validatePass) { /* deterministic WP_Error path expected */ }

    try {
        $result = ConfigurationRestController::publish(new \WP_REST_Request(array(
            'draft_id' => 'draft-owned-1',
            'dry_run' => true,
            'reason' => 'evidence dry run',
        )));
        if ($result instanceof \WP_Error) {
            emit_wp_error('PUBLISH_DRAFT_DRY_RUN', $result);
        } else {
            echo "PUBLISH_DRAFT_DRY_RUN RESPONSE status=" . $result->status . "\n";
        }
    } catch (\Throwable $error) {
        emit_error('PUBLISH_DRAFT_DRY_RUN', $error);
    }
}
