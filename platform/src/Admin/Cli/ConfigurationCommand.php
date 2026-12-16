<?php
namespace Delnavazan\Platform\Admin\Cli;

use Delnavazan\Platform\Core\Configuration\ConfigurationCatalogue;
use Delnavazan\Platform\Core\Configuration\ConfigurationRuntime;
use Delnavazan\Platform\Core\Configuration\ConfigurationService;
use Delnavazan\Platform\Core\Configuration\WordPressConfigurationRepository;
use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingService;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary;

/** Authorised WP-CLI automation for eligible operational configuration. Same validation/publication/audit as the UI. */
final class ConfigurationCommand {
    public static function register(): void {
        if (class_exists('\\WP_CLI')) \WP_CLI::add_command('dzn-config', __CLASS__);
    }
    private static function service(): ConfigurationService {
        return new ConfigurationService(new WordPressConfigurationRepository(), static function (int $id): bool {
            return wp_attachment_is_image($id) && get_post_type($id) === 'attachment';
        });
    }
    private static function requireCapability(string $capability): int {
        $userId = get_current_user_id();
        if ($userId <= 0) \WP_CLI::error('Use --user=<administrator> with configuration publish capabilities.');
        if (!user_can($userId, $capability)) \WP_CLI::error('The selected WordPress user lacks ' . $capability . '.');
        return $userId;
    }
    private static function emit($data): void { \WP_CLI::line(wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
    /** List the configuration catalogue. */
    public function catalogue($args, $assoc): void {
        self::requireCapability(ConfigurationService::VIEW_CAPABILITY);
        self::emit(array('version' => ConfigurationCatalogue::VERSION, 'sections' => ConfigurationCatalogue::sections(), 'definitions' => ConfigurationCatalogue::all()));
    }
    /** Read a value: wp dzn-config get <key> --user=<admin> */
    public function get($args, $assoc): void {
        self::requireCapability(ConfigurationService::VIEW_CAPABILITY);
        $key = (string) ($args[0] ?? '');
        if ($key === '') \WP_CLI::error('Key required.');
        $service = self::service();
        self::emit(array('key' => $key, 'current' => $service->currentWithVersion($key)));
    }
    /** Validate/preview values without writing: wp dzn-config validate --values='{"key":"value"}' --user=<admin> */
    public function validate($args, $assoc): void {
        self::requireCapability(ConfigurationService::MANAGE_CAPABILITY);
        try { self::emit(self::service()->previewValues(self::jsonValues($assoc))); }
        catch (\Throwable $error) { \WP_CLI::error($error->getMessage()); }
    }
    /** Publish values atomically with confirmation and optional idempotency key. Supports --dry-run. */
    public function publish($args, $assoc): void {
        $userId = self::requireCapability(ConfigurationService::PUBLISH_CAPABILITY);
        $values = self::jsonValues($assoc);
        $reason = sanitize_text_field((string) ($assoc['reason'] ?? ''));
        $idempotency = sanitize_text_field((string) ($assoc['idempotency-key'] ?? ($assoc['idempotency_key'] ?? '')));
        $confirmed = !empty($assoc['confirm-sensitive']) || !empty($assoc['confirm_sensitive']);
        $dryRun = !empty($assoc['dry-run']) || !empty($assoc['dry_run']);
        $expected = array();
        if (!empty($assoc['expected-versions'])) {
            $decoded = json_decode((string) $assoc['expected-versions'], true);
            if (!is_array($decoded)) \WP_CLI::error('expected-versions must be a JSON object mapping key to version.');
            foreach ($decoded as $key => $version) $expected[(string) $key] = (int) $version;
        }
        try {
            $service = self::service();
            if ($dryRun) { self::emit(array('dry_run' => true, 'preview' => $service->previewValues($values))); return; }
            self::emit($service->publish($values, $userId, $reason, $idempotency, $confirmed, $expected));
        } catch (\Throwable $error) { \WP_CLI::error($error->getMessage()); }
    }
    /** Save a draft; never affects production. */
    public function draft($args, $assoc): void {
        $userId = self::requireCapability(ConfigurationService::MANAGE_CAPABILITY);
        try {
            $service = self::service();
            $draft = $service->saveDraft(isset($assoc['draft-id']) ? sanitize_text_field((string) $assoc['draft-id']) : null, $userId, self::jsonValues($assoc), sanitize_text_field((string) ($assoc['reason'] ?? '')));
            self::emit(array('draft' => $draft, 'preview' => $service->previewDraft($draft)));
        } catch (\Throwable $error) { \WP_CLI::error($error->getMessage()); }
    }
    /** Read immutable version history for one key. */
    public function history($args, $assoc): void {
        self::requireCapability(ConfigurationService::VIEW_CAPABILITY);
        $key = (string) ($args[0] ?? '');
        try { self::emit(array('key' => $key, 'history' => self::service()->history($key))); }
        catch (\Throwable $error) { \WP_CLI::error($error->getMessage()); }
    }
    /** Restore an earlier version as a new audited version (never deletes history). */
    public function restore($args, $assoc): void {
        $userId = self::requireCapability(ConfigurationService::PUBLISH_CAPABILITY);
        $key = (string) ($args[0] ?? '');
        $version = isset($assoc['version']) ? (int) $assoc['version'] : null;
        try {
            $service = self::service();
            if (!empty($assoc['dry-run']) || !empty($assoc['dry_run'])) {
                $resolved = $service->resolveRestore($key, $version);
                self::emit(array('dry_run' => true, 'key' => $key, 'version' => $version, 'resolved' => $resolved, 'preview' => $service->previewValues(array($key => $resolved['value']))));
                return;
            }
            self::emit($service->restore($key, $version, $userId, sanitize_text_field((string) ($assoc['reason'] ?? '')), sanitize_text_field((string) ($assoc['idempotency-key'] ?? '')), !empty($assoc['confirm-sensitive'])));
        } catch (\Throwable $error) { \WP_CLI::error($error->getMessage()); }
    }
    /** Preview/publish a canonical regional price prospectively. */
    public function pricing($args, $assoc): void {
        $userId = self::requireCapability(ConfigurationService::PUBLISH_CAPABILITY);
        if (!user_can($userId, RegionalPricingService::MANAGE_CAPABILITY) && !user_can($userId, 'manage_options')) \WP_CLI::error('Pricing authority required.');
        $region = strtoupper((string) ($assoc['region'] ?? ''));
        $input = array(
            'command_key' => sanitize_text_field((string) ($assoc['idempotency-key'] ?? '')),
            'introductory_mode' => sanitize_key((string) ($assoc['introductory-mode'] ?? 'free')),
            'regions' => array($region => array('standard_price' => sanitize_text_field((string) ($assoc['standard-price'] ?? '')), 'introductory_price' => sanitize_text_field((string) ($assoc['introductory-price'] ?? '')))),
        );
        try {
            $service = new RegionalPricingService();
            if (!empty($assoc['dry-run'])) { self::emit(array('dry_run' => true, 'preview' => $service->previewBundle($input))); return; }
            if (empty($assoc['confirm-sensitive'])) \WP_CLI::error('Pass --confirm-sensitive to publish pricing.');
            if (trim((string) ($assoc['reason'] ?? '')) === '') \WP_CLI::error('Pass --reason for the audit record.');
            self::emit($service->saveBundle($input));
        } catch (\Throwable $error) { \WP_CLI::error($error->getMessage()); }
    }
    /** Preview/publish canonical email notification copy with optional --dry-run. */
    public function notification($args, $assoc): void {
        $userId = self::requireCapability(ConfigurationService::PUBLISH_CAPABILITY);
        $event = sanitize_text_field((string) ($assoc['event'] ?? ''));
        $locale = NotificationCatalogue::normaliseLocale(sanitize_text_field((string) ($assoc['locale'] ?? 'fa-IR')));
        $subject = sanitize_text_field((string) ($assoc['subject'] ?? ''));
        $body = sanitize_textarea_field((string) ($assoc['body'] ?? ''));
        try {
            $library = new NotificationTemplateLibrary();
            if (!empty($assoc['dry-run'])) { self::emit(array('dry_run' => true, 'preview' => $library->preview($event, 'email', $subject, $body, $locale))); return; }
            if (!user_can($userId, 'dzn_manage_notification_templates')) \WP_CLI::error('Notification template permission required.');
            if (empty($assoc['confirm-sensitive'])) \WP_CLI::error('Pass --confirm-sensitive to publish notification copy.');
            if (trim((string) ($assoc['reason'] ?? '')) === '') \WP_CLI::error('Pass --reason for the audit record.');
            self::emit($library->publish($event, 'email', $locale, $subject, $body, 'authored', null, 'configuration-centre:' . substr(hash('sha256', (string) $assoc['reason']), 0, 24)));
        } catch (\Throwable $error) { \WP_CLI::error($error->getMessage()); }
    }
    private static function jsonValues(array $assoc): array {
        $raw = (string) ($assoc['values'] ?? '');
        if ($raw === '') \WP_CLI::error('Pass --values=<JSON object>.');
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || array_is_list($decoded)) \WP_CLI::error('--values must be a JSON object.');
        return $decoded;
    }
}
