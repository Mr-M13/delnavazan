<?php
namespace Delnavazan\Platform\Integrations\Configuration;

use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingRule;
use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingService;
use Delnavazan\Platform\Core\Configuration\ConfigurationCatalogue;
use Delnavazan\Platform\Core\Configuration\ConfigurationRuntime;
use Delnavazan\Platform\Core\Configuration\ConfigurationService;
use Delnavazan\Platform\Core\Configuration\WordPressConfigurationRepository;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/** Authorised REST automation surface for the Academy Configuration Centre. */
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
        return static function () use ($capability): bool {
            return is_user_logged_in() && current_user_can($capability);
        };
    }

    private static function service(): ConfigurationService {
        return new ConfigurationService(new WordPressConfigurationRepository(), static function (int $id): bool {
            return $id > 0 && get_post_type($id) === 'attachment' && wp_attachment_is_image($id);
        });
    }

    private static function ok(array $data, int $status = 200): WP_REST_Response {
        return new WP_REST_Response($data, $status);
    }

    private static function fail(\Throwable $error, int $status = 400): WP_Error {
        $message = trim((string) $error->getMessage());
        // Service refusals are stable snake_case machine codes. Never expose raw PHP/engine
        // messages (type/argument errors or internal details) through the REST response.
        $code = preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'configuration_request_failed';
        return new WP_Error('configuration_rejected', $code, array('status' => $status));
    }

    private static function body(WP_REST_Request $request): array {
        $json = $request->get_json_params();
        return is_array($json) ? $json : (array) $request->get_params();
    }

    /** Strict confirmation: only boolean true, integer 1 or string "1". */
    private static function confirmed(array $body): bool {
        $raw = $body['confirm_sensitive'] ?? false;
        return $raw === true || $raw === 1 || $raw === '1';
    }

    private static function payloadValues(array $body): array {
        $values = $body['values'] ?? array();
        if (!is_array($values) || $values === array()) throw new \InvalidArgumentException('configuration_changes_required');
        return $values;
    }

    private static function expected(array $body): array {
        $expected = $body['expected_versions'] ?? array();
        if (!is_array($expected)) throw new \InvalidArgumentException('expected_versions_invalid');
        $out = array();
        foreach ($expected as $key => $version) {
            $out[(string) $key] = (int) $version;
        }
        return $out;
    }

    private static function preview(string $draftId, array $values, array $expected, string $reason, bool $confirmed): array {
        $service = self::service();
        if ($draftId !== '') {
            $repository = new WordPressConfigurationRepository();
            $draft = $repository->draft($draftId);
            if (!$draft || (int) ($draft['owner_id'] ?? 0) !== get_current_user_id() || ($draft['status'] ?? '') !== 'draft') {
                throw new \RuntimeException('draft_unavailable');
            }
            if (!$service->validateDraftFreshness($draft)) throw new \RuntimeException('stale_configuration_version');
            $preview = $service->previewDraft($draft);
        } else {
            if ($values === array()) throw new \InvalidArgumentException('configuration_changes_required');
            if ($expected !== array() && !$service->validateDraftFreshness(array('base_versions' => $expected))) {
                throw new \RuntimeException('stale_configuration_version');
            }
            $preview = $service->previewValues($values);
        }
        $preview['dry_run'] = true;
        $preview['confirmation_required'] = !empty($preview['sensitive_keys']);
        $preview['reason_required'] = trim($reason) === '';
        $preview['confirmed'] = $confirmed;
        return $preview;
    }

    public static function catalogue(): WP_REST_Response {
        return self::ok(array(
            'version' => ConfigurationCatalogue::VERSION,
            'sections' => ConfigurationCatalogue::sections(),
            'definitions' => ConfigurationCatalogue::all(),
        ));
    }

    public static function values() {
        try {
            $service = self::service();
            $values = array();
            foreach (array_keys(ConfigurationCatalogue::all()) as $key) {
                $values[$key] = $service->currentWithVersion((string) $key);
            }
            return self::ok(array('values' => $values, 'all' => $service->allActive()));
        } catch (\Throwable $error) {
            return self::fail($error);
        }
    }

    public static function validate(WP_REST_Request $request) {
        try {
            $values = self::payloadValues(self::body($request));
            return self::ok(array('valid' => true, 'values' => self::service()->validateValues($values)));
        } catch (\Throwable $error) {
            return self::fail($error);
        }
    }

    public static function draft(WP_REST_Request $request) {
        try {
            $body = self::body($request);
            $draftId = isset($body['draft_id']) ? sanitize_text_field((string) $body['draft_id']) : null;
            $draft = self::service()->saveDraft($draftId ?: null, get_current_user_id(), self::payloadValues($body), sanitize_text_field((string) ($body['reason'] ?? '')));
            return self::ok(array('draft' => $draft), 201);
        } catch (\Throwable $error) {
            return self::fail($error);
        }
    }

    public static function publish(WP_REST_Request $request) {
        try {
            $body = self::body($request);
            $service = self::service();
            $draftId = isset($body['draft_id']) ? sanitize_text_field((string) $body['draft_id']) : '';
            $values = isset($body['values']) && is_array($body['values']) ? (array) $body['values'] : array();
            $expected = self::expected($body);
            $reason = sanitize_text_field((string) ($body['reason'] ?? ''));
            $idempotency = sanitize_text_field((string) ($body['idempotency_key'] ?? ''));
            $confirmed = self::confirmed($body);
            if (!empty($body['dry_run'])) {
                return self::ok(self::preview($draftId, $values, $expected, $reason, $confirmed));
            }
            if ($draftId !== '') {
                $result = $service->publishDraft($draftId, get_current_user_id(), $reason, $idempotency, $confirmed);
            } else {
                $result = $service->publish($values, get_current_user_id(), $reason, $idempotency, $confirmed, $expected);
            }
            return self::ok($result, 201);
        } catch (\Throwable $error) {
            return self::fail($error);
        }
    }

    public static function history(WP_REST_Request $request) {
        try {
            $body = self::body($request);
            $key = sanitize_text_field((string) ($body['config_key'] ?? $request->get_param('config_key') ?? ''));
            $limit = isset($body['limit']) ? (int) $body['limit'] : 100;
            return self::ok(array('key' => $key, 'history' => self::service()->history($key, $limit)));
        } catch (\Throwable $error) {
            return self::fail($error);
        }
    }

    public static function restore(WP_REST_Request $request) {
        try {
            $body = self::body($request);
            $service = self::service();
            $key = sanitize_text_field((string) ($body['config_key'] ?? ''));
            $version = isset($body['version']) && $body['version'] !== null && $body['version'] !== '' ? (int) $body['version'] : null;
            $reason = sanitize_text_field((string) ($body['reason'] ?? ''));
            $idempotency = sanitize_text_field((string) ($body['idempotency_key'] ?? ''));
            $confirmed = self::confirmed($body);
            if (!empty($body['dry_run'])) {
                $resolved = $service->resolveRestore($key, $version);
                if (!$service->validateDraftFreshness(array('base_versions' => array($key => $resolved['current_version'])))) {
                    throw new \RuntimeException('stale_configuration_version');
                }
                $preview = $service->previewValues(array($key => $resolved['value']));
                $preview['dry_run'] = true;
                $preview['confirmation_required'] = !empty($preview['sensitive_keys']);
                $preview['confirmed'] = $confirmed;
                return self::ok(array('key' => $key, 'version' => $resolved['version'], 'preview' => $preview, 'current' => $service->currentWithVersion($key)));
            }
            return self::ok($service->restore($key, $version, get_current_user_id(), $reason, $idempotency, $confirmed), 201);
        } catch (\Throwable $error) {
            return self::fail($error);
        }
    }

    private static function pricingCapable(): bool {
        return current_user_can(RegionalPricingService::MANAGE_CAPABILITY) || current_user_can('manage_options');
    }

    public static function pricing(WP_REST_Request $request) {
        try {
            if (!self::pricingCapable()) throw new \RuntimeException('pricing_authority_required');
            $body = self::body($request);
            $service = new RegionalPricingService();
            $mode = sanitize_key((string) ($body['introductory_mode'] ?? 'free'));
            if (!in_array($mode, array('free', 'paid'), true)) throw new \InvalidArgumentException('introductory_mode_invalid');
            $regions = array();
            if (isset($body['regions']) && is_array($body['regions']) && $body['regions'] !== array()) {
                foreach ($body['regions'] as $rawCode => $row) {
                    $code = strtoupper(trim((string) $rawCode));
                    if (!array_key_exists($code, RegionalPricingRule::REGIONS)) throw new \InvalidArgumentException('pricing_region_invalid');
                    if (!is_array($row)) throw new \InvalidArgumentException('regional_price_required');
                    $regions[$code] = array(
                        'standard_price' => sanitize_text_field((string) ($row['standard_price'] ?? '')),
                        'introductory_price' => sanitize_text_field((string) ($row['introductory_price'] ?? '')),
                    );
                }
            } else {
                $code = strtoupper(trim((string) ($body['region_code'] ?? $body['region'] ?? '')));
                if (!array_key_exists($code, RegionalPricingRule::REGIONS)) throw new \InvalidArgumentException('pricing_region_invalid');
                $regions[$code] = array(
                    'standard_price' => sanitize_text_field((string) ($body['standard_price'] ?? '')),
                    'introductory_price' => sanitize_text_field((string) ($body['introductory_price'] ?? '')),
                );
            }
            $effectiveFrom = sanitize_text_field((string) ($body['effective_from'] ?? gmdate('Y-m-d H:i:s')));
            $input = array('introductory_mode' => $mode, 'effective_from' => $effectiveFrom, 'regions' => $regions);
            $codes = array_keys($regions);
            if (!empty($body['dry_run'])) {
                return self::ok(array('dry_run' => true, 'preview' => $service->previewBundle($input, $codes), 'confirmation_required' => true));
            }
            if (!self::confirmed($body)) throw new \InvalidArgumentException('sensitive_confirmation_required');
            $reason = sanitize_text_field((string) ($body['reason'] ?? ''));
            if ($reason === '') throw new \InvalidArgumentException('publish_reason_required');
            if (mb_strlen($reason) > 500) throw new \InvalidArgumentException('reason_too_long');
            $idempotency = sanitize_text_field((string) ($body['idempotency_key'] ?? ''));
            $saved = array();
            foreach ($regions as $code => $row) {
                $saved[$code] = $service->saveRegion(array(
                    'region_code' => $code,
                    'standard_price' => $row['standard_price'],
                    'introductory_mode' => $mode,
                    'introductory_price' => $row['introductory_price'],
                    'effective_from' => $effectiveFrom,
                ));
                (new WordPressConfigurationRepository())->audit(
                    'configuration.pricing_published',
                    'pricing:' . $code,
                    get_current_user_id(),
                    $idempotency !== '' ? $idempotency : null,
                    $reason,
                    gmdate('Y-m-d H:i:s')
                );
            }
            return self::ok(array('saved' => $saved, 'regions' => $codes), 201);
        } catch (\Throwable $error) {
            return self::fail($error);
        }
    }

    public static function notification(WP_REST_Request $request) {
        try {
            $body = self::body($request);
            $library = new NotificationTemplateLibrary();
            $event = sanitize_text_field((string) ($body['event_key'] ?? ''));
            $locale = NotificationCatalogue::normaliseLocale(sanitize_text_field((string) ($body['locale'] ?? 'fa-IR')));
            $subject = sanitize_text_field((string) ($body['subject'] ?? ''));
            $bodyText = sanitize_textarea_field((string) ($body['body'] ?? ''));
            $reason = sanitize_text_field((string) ($body['reason'] ?? ''));
            $idempotency = sanitize_text_field((string) ($body['idempotency_key'] ?? ''));
            if (!current_user_can('dzn_manage_notification_templates')) throw new \RuntimeException('notification_template_permission_required');
            if (!empty($body['dry_run'])) {
                return self::ok(array('dry_run' => true, 'preview' => $library->preview($event, 'email', $subject, $bodyText, $locale), 'confirmation_required' => true));
            }
            if (!self::confirmed($body)) throw new \InvalidArgumentException('sensitive_confirmation_required');
            if ($reason === '') throw new \InvalidArgumentException('publish_reason_required');
            if (mb_strlen($reason) > 500) throw new \InvalidArgumentException('reason_too_long');
            $result = $library->publish($event, 'email', $locale, $subject, $bodyText, 'authored', null, 'configuration-centre:' . mb_substr($reason, 0, 200));
            (new WordPressConfigurationRepository())->audit(
                'configuration.notification_published',
                'notification:' . $event . ':' . $locale,
                get_current_user_id(),
                $idempotency !== '' ? $idempotency : null,
                $reason,
                gmdate('Y-m-d H:i:s')
            );
            return self::ok($result, 201);
        } catch (\Throwable $error) {
            $status = $error->getMessage() === 'notification_template_permission_required' ? 403 : 400;
            return self::fail($error, $status);
        }
    }
}
