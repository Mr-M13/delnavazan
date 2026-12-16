<?php
namespace Delnavazan\Platform\Integrations\Configuration;

use Delnavazan\Platform\Core\Configuration\ConfigurationCatalogue;
use Delnavazan\Platform\Core\Configuration\ConfigurationService;
use Delnavazan\Platform\Core\Configuration\WordPressConfigurationRepository;
use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingService;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/** Authenticated automation interface. It calls the same validation/publication services as the admin UI. */
final class ConfigurationRestController {
    public const NAMESPACE = 'delnavazan-platform/v1';
    public static function register(): void {
        register_rest_route(self::NAMESPACE, '/configuration/catalogue', array('methods' => 'GET', 'callback' => array(__CLASS__, 'catalogue'), 'permission_callback' => self::can(ConfigurationService::VIEW_CAPABILITY)));
        register_rest_route(self::NAMESPACE, '/configuration/values', array('methods' => 'GET', 'callback' => array(__CLASS__, 'values'), 'permission_callback' => self::can(ConfigurationService::VIEW_CAPABILITY)));
        register_rest_route(self::NAMESPACE, '/configuration/validate', array('methods' => 'POST', 'callback' => array(__CLASS__, 'validate'), 'permission_callback' => self::can(ConfigurationService::MANAGE_CAPABILITY)));
        register_rest_route(self::NAMESPACE, '/configuration/draft', array('methods' => 'POST', 'callback' => array(__CLASS__, 'draft'), 'permission_callback' => self::can(ConfigurationService::MANAGE_CAPABILITY)));
        register_rest_route(self::NAMESPACE, '/configuration/publish', array('methods' => 'POST', 'callback' => array(__CLASS__, 'publish'), 'permission_callback' => self::can(ConfigurationService::PUBLISH_CAPABILITY)));
        register_rest_route(self::NAMESPACE, '/configuration/history', array('methods' => 'GET', 'callback' => array(__CLASS__, 'history'), 'permission_callback' => self::can(ConfigurationService::VIEW_CAPABILITY)));
        register_rest_route(self::NAMESPACE, '/configuration/restore', array('methods' => 'POST', 'callback' => array(__CLASS__, 'restore'), 'permission_callback' => self::can(ConfigurationService::PUBLISH_CAPABILITY)));
        register_rest_route(self::NAMESPACE, '/configuration/pricing', array('methods' => 'POST', 'callback' => array(__CLASS__, 'pricing'), 'permission_callback' => self::can(ConfigurationService::PUBLISH_CAPABILITY)));
        register_rest_route(self::NAMESPACE, '/configuration/notification', array('methods' => 'POST', 'callback' => array(__CLASS__, 'notification'), 'permission_callback' => self::can(ConfigurationService::PUBLISH_CAPABILITY)));
    }
    private static function can(string $capability): callable {
        return static function () use ($capability): bool { return is_user_logged_in() && current_user_can($capability); };
    }
    private static function service(): ConfigurationService {
        return new ConfigurationService(new WordPressConfigurationRepository(), static function (int $id): bool {
            return wp_attachment_is_image($id) && get_post_type($id) === 'attachment';
        });
    }
    private static function ok(array $data, int $status = 200): WP_REST_Response { return new WP_REST_Response($data, $status); }
    private static function fail(\Throwable $error, int $status = 400): WP_Error { return new WP_Error('configuration_rejected', $error->getMessage(), array('status' => $status)); }
    public static function catalogue(): WP_REST_Response { return self::ok(array('version' => ConfigurationCatalogue::VERSION, 'sections' => ConfigurationCatalogue::sections(), 'definitions' => ConfigurationCatalogue::all())); }
    public static function values(): WP_REST_Response {
        $service = self::service();
        return self::ok(array('values' => $service->allActive(), 'versions' => $service->activeVersions()));
    }
    public static function validate(WP_REST_Request $request) {
        try { $body = (array) $request->get_json_params(); return self::ok(self::service()->previewValues((array) ($body['values'] ?? array()))); }
        catch (\Throwable $error) { return self::fail($error); }
    }
    public static function draft(WP_REST_Request $request) {
        try {
            $body = (array) $request->get_json_params();
            $draft = self::service()->saveDraft(isset($body['draft_id']) ? sanitize_text_field((string) $body['draft_id']) : null, get_current_user_id(), (array) ($body['values'] ?? array()), sanitize_text_field((string) ($body['reason'] ?? '')));
            return self::ok(array('draft' => $draft, 'preview' => self::service()->previewDraft($draft)), 201);
        } catch (\Throwable $error) { return self::fail($error); }
    }
    public static function publish(WP_REST_Request $request) {
        try {
            $body = (array) $request->get_json_params();
            $service = self::service();
            $values = (array) ($body['values'] ?? array());
            if (!empty($body['dry_run'])) return self::ok(array('dry_run' => true, 'preview' => $service->previewValues($values)));
            if (!empty($body['draft_id'])) {
                $result = $service->publishDraft(sanitize_text_field((string) $body['draft_id']), get_current_user_id(), sanitize_text_field((string) ($body['reason'] ?? '')), sanitize_text_field((string) ($body['idempotency_key'] ?? '')), !empty($body['confirm_sensitive']));
            } else {
                $expected = array();
                foreach ((array) ($body['expected_versions'] ?? array()) as $key => $version) $expected[(string) $key] = (int) $version;
                $result = $service->publish($values, get_current_user_id(), sanitize_text_field((string) ($body['reason'] ?? '')), sanitize_text_field((string) ($body['idempotency_key'] ?? '')), !empty($body['confirm_sensitive']), $expected);
            }
            return self::ok($result, 201);
        } catch (\Throwable $error) { return self::fail($error); }
    }
    public static function history(WP_REST_Request $request) {
        try {
            $key = sanitize_text_field((string) $request->get_param('key'));
            return self::ok(array('key' => $key, 'history' => self::service()->history($key)));
        } catch (\Throwable $error) { return self::fail($error); }
    }
    public static function restore(WP_REST_Request $request) {
        try {
            $body = (array) $request->get_json_params();
            $service = self::service();
            $key = sanitize_text_field((string) ($body['key'] ?? ''));
            $version = isset($body['version']) && $body['version'] !== '' ? (int) $body['version'] : null;
            if (!empty($body['dry_run'])) {
                $resolved = $service->resolveRestore($key, $version);
                return self::ok(array('dry_run' => true, 'key' => $key, 'version' => $version, 'preview' => $service->previewValues(array($key => $resolved['value'])), 'current' => $service->currentWithVersion($key)));
            }
            return self::ok($service->restore($key, $version, get_current_user_id(), sanitize_text_field((string) ($body['reason'] ?? '')), sanitize_text_field((string) ($body['idempotency_key'] ?? '')), !empty($body['confirm_sensitive'])), 201);
        } catch (\Throwable $error) { return self::fail($error); }
    }
    public static function pricing(WP_REST_Request $request) {
        try {
            if (!current_user_can(RegionalPricingService::MANAGE_CAPABILITY) && !current_user_can('manage_options')) return self::fail(new \RuntimeException('pricing_authority_required'), 403);
            $body = (array) $request->get_json_params();
            $service = new RegionalPricingService();
            $input = array('command_key' => sanitize_text_field((string) ($body['idempotency_key'] ?? '')), 'introductory_mode' => sanitize_key((string) ($body['introductory_mode'] ?? 'free')), 'regions' => array());
            foreach ((array) ($body['regions'] ?? array()) as $region => $row) {
                $code = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $region));
                $input['regions'][$code] = array('standard_price' => sanitize_text_field((string) ($row['standard_price'] ?? '')), 'introductory_price' => sanitize_text_field((string) ($row['introductory_price'] ?? '')));
            }
            if (!empty($body['dry_run'])) return self::ok(array('dry_run' => true, 'preview' => $service->previewBundle($input)));
            if (empty($body['confirm_sensitive'])) return self::fail(new \InvalidArgumentException('sensitive_confirmation_required'));
            if (trim((string) ($body['reason'] ?? '')) === '') return self::fail(new \InvalidArgumentException('publish_reason_required'));
            return self::ok($service->saveBundle($input), 201);
        } catch (\Throwable $error) { return self::fail($error); }
    }
    public static function notification(WP_REST_Request $request) {
        try {
            $body = (array) $request->get_json_params();
            $library = new NotificationTemplateLibrary();
            $event = sanitize_text_field((string) ($body['event_key'] ?? ''));
            $locale = NotificationCatalogue::normaliseLocale(sanitize_text_field((string) ($body['locale'] ?? 'fa-IR')));
            $subject = sanitize_text_field((string) ($body['subject'] ?? ''));
            $bodyText = sanitize_textarea_field((string) ($body['body'] ?? ''));
            if (!empty($body['dry_run'])) return self::ok(array('dry_run' => true, 'preview' => $library->preview($event, 'email', $subject, $bodyText, $locale)));
            if (!current_user_can('dzn_manage_notification_templates')) return self::fail(new \RuntimeException('notification_template_permission_required'), 403);
            if (empty($body['confirm_sensitive'])) return self::fail(new \InvalidArgumentException('sensitive_confirmation_required'));
            if (trim((string) ($body['reason'] ?? '')) === '') return self::fail(new \InvalidArgumentException('publish_reason_required'));
            return self::ok($library->publish($event, 'email', $locale, $subject, $bodyText, 'authored', null, 'configuration-centre:' . substr(hash('sha256', (string) $body['reason']), 0, 24)), 201);
        } catch (\Throwable $error) { return self::fail($error); }
    }
}
