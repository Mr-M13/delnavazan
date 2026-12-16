<?php
declare(strict_types=1);

namespace Delnavazan\Platform\Admin\Cli;

use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingRule;
use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingService;
use Delnavazan\Platform\Core\Configuration\ConfigurationCatalogue;
use Delnavazan\Platform\Core\Configuration\ConfigurationRuntime;
use Delnavazan\Platform\Core\Configuration\ConfigurationService;
use Delnavazan\Platform\Core\Configuration\WordPressConfigurationRepository;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary;

/**
 * Authorised configuration-first WP-CLI automation surface.
 * Uses the same validation, publication, lifecycle, pricing and notification
 * authorities as the Academy Configuration Centre. No direct table edits.
 */
/**
 * WP-CLI configuration-first operations.
 *
 * Usage: wp dzn-config <command> --user=<administrator> [--reason=<text>]
 *   --confirm-sensitive --idempotency-key=<key> --expected-versions='{...}'
 *   --dry-run --values='{...}' --draft-id=<id> --region=<code>
 *   --standard-price=<amount> --introductory-mode=<free|paid>
 *   --introductory-price=<amount> --event-key=<key> --locale=<locale>
 *   --subject=<text> --body=<text>
 */
final class ConfigurationCommand {
    public static function register(): void {
        if (class_exists('\\WP_CLI')) \WP_CLI::add_command('dzn-config', __CLASS__);
    }
    private static function service(): ConfigurationService {
        return new ConfigurationService(new WordPressConfigurationRepository(), static function (int $id): bool {
            return $id === 0 || (function_exists('wp_attachment_is_image') && wp_attachment_is_image($id) && get_post_type($id) === 'attachment');
        });
    }
    /** Commands require --user=<administrator> and an explicit --reason for publication. */
    private static function requireCapability(string $capability): int {
        $userId = get_current_user_id();
        if ($userId <= 0 || !user_can($userId, $capability)) \WP_CLI::error('Capability required: ' . $capability);
        return $userId;
    }
    private static function emit($data): void {
        \WP_CLI::line(wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    private static function flag(array $assoc, string $name): bool {
        $underscore = str_replace('-', '_', $name);
        return !empty($assoc[$name]) || !empty($assoc[$underscore]);
    }
    /** Strict confirmation: only boolean true, integer 1 or the literal string "1" count. */
    private static function confirmed(array $assoc, string $name = 'confirm-sensitive'): bool {
        $underscore = str_replace('-', '_', $name);
        $value = array_key_exists($name, $assoc) ? $assoc[$name] : ($assoc[$underscore] ?? '');
        return $value === true || $value === 1 || $value === '1';
    }
    private static function idempotency(array $assoc): string {
        return sanitize_text_field((string) ($assoc['idempotency-key'] ?? $assoc['idempotency_key'] ?? ''));
    }
    private static function reason(array $assoc): string {
        return sanitize_text_field((string) ($assoc['reason'] ?? ''));
    }
    private static function jsonMap(array $assoc, string $name): array {
        $raw = $assoc[$name] ?? $assoc[str_replace('-', '_', $name)] ?? '';
        if (trim((string) $raw) === '') return array();
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) throw new \InvalidArgumentException('invalid_json');
        return $decoded;
    }

    /** List the configuration catalogue and section metadata. */
    public function catalogue($args, $assoc): void {
        self::requireCapability(ConfigurationService::VIEW_CAPABILITY);
        self::emit(array('version' => ConfigurationCatalogue::VERSION, 'sections' => ConfigurationCatalogue::sections(), 'definitions' => ConfigurationCatalogue::all()));
    }
    /** Show active values or one key. */
    public function get($args, $assoc): void {
        self::requireCapability(ConfigurationService::VIEW_CAPABILITY);
        try {
            $service = self::service();
            $key = sanitize_text_field((string) ($args[0] ?? $assoc['key'] ?? ''));
            if ($key !== '') {
                $def = ConfigurationCatalogue::get($key);
                if ($def === null) throw new \InvalidArgumentException('configuration_key_unknown');
                self::emit(array('key' => $key, 'definition' => $def, 'current' => $service->currentWithVersion($key)));
                return;
            }
            self::emit(array('version' => ConfigurationCatalogue::VERSION, 'values' => $service->currentWithVersion()));
        } catch (\Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }
    /** Validate a value without saving. */
    public function validate($args, $assoc): void {
        self::requireCapability(ConfigurationService::MANAGE_CAPABILITY);
        try {
            $service = self::service();
            self::emit(array('valid' => true, 'preview' => $service->previewValues(self::jsonValues($assoc))));
        } catch (\Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }
    /** Publish values atomically with confirmation and optional idempotency key. Supports --dry-run. */
    public function publish($args, $assoc): void {
        $userId = self::requireCapability(ConfigurationService::PUBLISH_CAPABILITY);
        try {
            $service = self::service();
            $reason = self::reason($assoc);
            $idempotency = self::idempotency($assoc);
            $confirmed = self::confirmed($assoc);
            $dryRun = self::flag($assoc, 'dry-run');
            $draftId = sanitize_text_field((string) ($assoc['draft-id'] ?? $assoc['draft_id'] ?? ''));
            $expected = self::jsonMap($assoc, 'expected-versions');
            if (!empty($expected) && array_is_list($expected)) throw new \InvalidArgumentException('expected_versions_invalid');
            if ($draftId !== '') {
                $repository = new WordPressConfigurationRepository();
                $draft = $repository->draft($draftId);
                if ($draft === null || (int) $draft['owner_id'] !== $userId || (string) $draft['status'] !== 'draft') {
                    throw new \InvalidArgumentException('draft_unavailable');
                }
                if ($dryRun) {
                    $freshness = $service->validateDraftFreshness((array) $draft['base_versions']);
                    $preview = $service->previewDraft($draft);
                    self::emit(array('dry_run' => true, 'draft_id' => $draftId, 'preview' => $preview, 'freshness' => $freshness, 'confirmation_required' => !empty($preview['requires_confirmation']), 'confirmed' => $confirmed, 'reason_required' => trim($reason) === ''));
                    return;
                }
                $result = $service->publishDraft($draftId, $userId, $reason, $idempotency, $confirmed);
                self::emit(array('dry_run' => false, 'result' => $result));
                return;
            }
            $values = self::jsonValues($assoc);
            if ($dryRun) {
                if (!empty($expected)) {
                    $active = $service->activeVersions();
                    foreach ($expected as $key => $version) {
                        if ((int) ($active[(string) $key] ?? 0) !== (int) $version) throw new \InvalidArgumentException('stale_configuration_version');
                    }
                }
                $preview = $service->previewValues($values);
                self::emit(array('dry_run' => true, 'preview' => $preview, 'confirmation_required' => !empty($preview['requires_confirmation']), 'confirmed' => $confirmed, 'reason_required' => trim($reason) === ''));
                return;
            }
            $result = $service->publish($values, $userId, $reason, $idempotency, $confirmed, $expected);
            self::emit(array('dry_run' => false, 'result' => $result));
        } catch (\Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }
    /** Save a private draft and preview it. */
    public function draft($args, $assoc): void {
        $userId = self::requireCapability(ConfigurationService::MANAGE_CAPABILITY);
        try {
            $service = self::service();
            $draftId = sanitize_text_field((string) ($assoc['draft-id'] ?? $assoc['draft_id'] ?? ''));
            $draft = $service->saveDraft($draftId === '' ? null : $draftId, $userId, self::jsonValues($assoc), self::reason($assoc));
            self::emit(array('draft' => $draft, 'preview' => $service->previewDraft($draft)));
        } catch (\Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }
    /** Show append-only version history for a key. */
    public function history($args, $assoc): void {
        self::requireCapability(ConfigurationService::VIEW_CAPABILITY);
        try {
            $key = sanitize_text_field((string) ($args[0] ?? $assoc['key'] ?? ''));
            if ($key === '') throw new \InvalidArgumentException('configuration_key_unknown');
            self::emit(array('key' => $key, 'history' => self::service()->history($key)));
        } catch (\Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }
    /** Restore a key to a previous version or its default (creates a new version). */
    public function restore($args, $assoc): void {
        $userId = self::requireCapability(ConfigurationService::PUBLISH_CAPABILITY);
        try {
            $service = self::service();
            $key = sanitize_text_field((string) ($args[0] ?? $assoc['key'] ?? ''));
            $versionRaw = $args[1] ?? $assoc['version'] ?? null;
            $version = ($versionRaw === null || $versionRaw === '') ? null : (int) $versionRaw;
            $reason = self::reason($assoc);
            $idempotency = self::idempotency($assoc);
            $confirmed = self::confirmed($assoc);
            $dryRun = self::flag($assoc, 'dry-run');
            if ($dryRun) {
                $resolved = $service->resolveRestore($key, $version);
                self::emit(array('dry_run' => true, 'key' => $key, 'version' => $resolved['version'], 'preview' => $service->previewValues(array($key => $resolved['value'])), 'current' => array('value' => $resolved['current'], 'version' => $resolved['current_version']), 'confirmation_required' => !empty($resolved['current']) && is_array($resolved['current']) ? false : false));
                return;
            }
            $result = $service->restore($key, $version, $userId, $reason, $idempotency, $confirmed);
            self::emit(array('dry_run' => false, 'result' => $result));
        } catch (\Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }
    /** Preview or publish a single-region prospective price through RegionalPricingService. */
    public function pricing($args, $assoc): void {
        $userId = self::requireCapability(ConfigurationService::PUBLISH_CAPABILITY);
        if (!current_user_can(RegionalPricingService::MANAGE_CAPABILITY) && !current_user_can('manage_options')) \WP_CLI::error('Capability required: ' . RegionalPricingService::MANAGE_CAPABILITY);
        try {
            $region = strtoupper(trim((string) ($assoc['region'] ?? $assoc['region-code'] ?? $assoc['region_code'] ?? '')));
            if (!array_key_exists($region, RegionalPricingRule::REGIONS)) throw new \InvalidArgumentException('pricing_region_invalid');
            $mode = sanitize_key((string) ($assoc['introductory-mode'] ?? $assoc['introductory_mode'] ?? 'free'));
            if (!in_array($mode, array('free', 'paid'), true)) throw new \InvalidArgumentException('introductory_mode_invalid');
            $standard = sanitize_text_field((string) ($assoc['standard-price'] ?? $assoc['standard_price'] ?? ''));
            $introductory = sanitize_text_field((string) ($assoc['introductory-price'] ?? $assoc['introductory_price'] ?? ''));
            $effective = sanitize_text_field((string) ($assoc['effective-from'] ?? $assoc['effective_from'] ?? ''));
            if ($effective === '') $effective = gmdate('Y-m-d H:i:s');
            $reason = self::reason($assoc);
            $idempotency = self::idempotency($assoc);
            $confirmed = self::confirmed($assoc);
            $dryRun = self::flag($assoc, 'dry-run');
            $input = array('region_code' => $region, 'standard_price' => $standard, 'introductory_mode' => $mode, 'introductory_price' => $introductory, 'effective_from' => $effective);
            $bundle = array('introductory_mode' => $mode, 'effective_from' => $effective, 'regions' => array($region => array('standard_price' => $standard, 'introductory_price' => $introductory)));
            $service = new RegionalPricingService();
            if ($dryRun) {
                self::emit(array('dry_run' => true, 'region_code' => $region, 'preview' => $service->previewBundle($bundle, array($region)), 'confirmation_required' => true, 'confirmed' => $confirmed, 'reason_required' => $reason === ''));
                return;
            }
            if (!$confirmed) throw new \InvalidArgumentException('sensitive_confirmation_required');
            if ($reason === '') throw new \InvalidArgumentException('publish_reason_required');
            $result = $service->saveRegion($input);
            (new WordPressConfigurationRepository())->audit('configuration.pricing_published', 'pricing:' . $region, $userId, $idempotency === '' ? null : $idempotency, $reason, gmdate('Y-m-d H:i:s'));
            self::emit(array('dry_run' => false, 'region_code' => $region, 'result' => $result));
        } catch (\Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }
    /** Preview or publish canonical email notification copy through NotificationTemplateLibrary. */
    public function notification($args, $assoc): void {
        $userId = self::requireCapability(ConfigurationService::PUBLISH_CAPABILITY);
        if (!user_can($userId, 'dzn_manage_notification_templates')) \WP_CLI::error('Notification template permission required.');
        try {
            $event = sanitize_text_field((string) ($assoc['event'] ?? $args[0] ?? ''));
            $locale = NotificationCatalogue::normaliseLocale((string) ($assoc['locale'] ?? NotificationCatalogue::PRIMARY_LOCALE));
            $subject = sanitize_text_field((string) ($assoc['subject'] ?? ''));
            $body = sanitize_textarea_field((string) ($assoc['body'] ?? ''));
            $reason = self::reason($assoc);
            $idempotency = self::idempotency($assoc);
            $confirmed = self::confirmed($assoc);
            $dryRun = self::flag($assoc, 'dry-run');
            $library = new NotificationTemplateLibrary();
            if ($event === '' || !in_array($event, NotificationCatalogue::keys(), true)) throw new \InvalidArgumentException('notification_event_unknown');
            if ($dryRun) {
                self::emit(array('dry_run' => true, 'preview' => $library->preview($event, 'email', $subject, $body, $locale), 'confirmation_required' => true, 'confirmed' => $confirmed, 'reason_required' => $reason === ''));
                return;
            }
            if (!$confirmed) throw new \InvalidArgumentException('sensitive_confirmation_required');
            if ($reason === '') throw new \InvalidArgumentException('publish_reason_required');
            $result = $library->publish($event, 'email', $locale, $subject, $body, 'authored', null, 'configuration-centre:' . mb_substr($reason, 0, 200));
            (new WordPressConfigurationRepository())->audit('configuration.notification_published', 'notification:' . $event . ':' . $locale, $userId, $idempotency === '' ? null : $idempotency, $reason, gmdate('Y-m-d H:i:s'));
            self::emit(array('dry_run' => false, 'result' => $result));
        } catch (\Throwable $error) {
            \WP_CLI::error($error->getMessage());
        }
    }
    private static function jsonValues(array $assoc): array {
        $raw = $assoc['values'] ?? '';
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded) || (array() !== $decoded && array_is_list($decoded))) throw new \InvalidArgumentException('values_json_invalid');
        return $decoded;
    }
}
