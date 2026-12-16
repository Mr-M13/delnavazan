<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Core\Configuration\ConfigurationCatalogue;
use Delnavazan\Platform\Core\Configuration\ConfigurationRuntime;
use Delnavazan\Platform\Core\Configuration\ConfigurationService;
use Delnavazan\Platform\Core\Configuration\ConfigurationValidator;
use Delnavazan\Platform\Core\Configuration\WordPressConfigurationRepository;
use Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingService;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary;

/** Academy Configuration Centre: one presentation and command surface inside the existing Dashboard shell. */
final class ConfigurationCentreController {
    public const PAGE = 'dzn-configuration';
    public const ACTION_SAVE_DRAFT = 'dzn_configuration_save_draft';
    public const ACTION_PUBLISH_DRAFT = 'dzn_configuration_publish_draft';
    public const ACTION_DISCARD_DRAFT = 'dzn_configuration_discard_draft';
    public const ACTION_RESTORE = 'dzn_configuration_restore';
    public const ACTION_NOTIFICATION_DRAFT = 'dzn_configuration_notification_draft';
    public const ACTION_NOTIFICATION_PREVIEW = 'dzn_configuration_notification_preview';
    public const ACTION_NOTIFICATION_PUBLISH = 'dzn_configuration_notification_publish';
    public const ACTION_PRICING_PREVIEW = 'dzn_configuration_pricing_preview';
    public const ACTION_PRICING_PUBLISH = 'dzn_configuration_pricing_publish';

    public static function register(): void {
        foreach (array(self::ACTION_SAVE_DRAFT, self::ACTION_PUBLISH_DRAFT, self::ACTION_DISCARD_DRAFT, self::ACTION_RESTORE, self::ACTION_NOTIFICATION_DRAFT, self::ACTION_NOTIFICATION_PREVIEW, self::ACTION_NOTIFICATION_PUBLISH, self::ACTION_PRICING_PREVIEW, self::ACTION_PRICING_PUBLISH) as $action) {
            add_action('admin_post_' . $action, array(__CLASS__, 'handle'));
        }
    }
    private static function service(): ConfigurationService {
        return new ConfigurationService(new WordPressConfigurationRepository(), static function (int $id): bool {
            return function_exists('wp_attachment_is_image') && wp_attachment_is_image($id) && get_post_type($id) === 'attachment';
        });
    }
    private static function redirect(array $args): void {
        $args = array_merge(array('page' => self::PAGE), $args);
        wp_safe_redirect(admin_url('admin.php?' . http_build_query($args)));
        exit;
    }
    private static function confirmed(): bool {
        $raw = $_POST['confirm_sensitive'] ?? '';
        return $raw === true || $raw === '1' || $raw === 1;
    }

    private static function requirePost(string $action, string $capability): void {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') wp_die('Method not allowed.', 'Delnavazan', array('response' => 405));
        if (!current_user_can($capability)) wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        check_admin_referer($action);
    }
    public static function handle(): void {
        $action = sanitize_key((string) wp_unslash($_POST['action'] ?? ''));
        $section = sanitize_key((string) wp_unslash($_POST['section'] ?? 'content'));
        $search = sanitize_text_field((string) wp_unslash($_POST['s'] ?? ''));
        try {
            if ($action === self::ACTION_SAVE_DRAFT) {
                self::requirePost($action, ConfigurationService::MANAGE_CAPABILITY);
                $service = self::service();
                $values = self::postedValues($section);
                $draftId = sanitize_text_field((string) wp_unslash($_POST['draft_id'] ?? ''));
                $draft = $service->saveDraft($draftId !== '' ? $draftId : null, get_current_user_id(), $values, sanitize_text_field((string) wp_unslash($_POST['reason'] ?? '')));
                self::redirect(array('section' => $section, 's' => $search, 'preview' => '1', 'notice' => 'draft_saved', 'draft' => $draft['id']));
            }
            if ($action === self::ACTION_DISCARD_DRAFT) {
                self::requirePost($action, ConfigurationService::MANAGE_CAPABILITY);
                self::service()->discardDraft(sanitize_text_field((string) wp_unslash($_POST['draft_id'] ?? '')), get_current_user_id());
                self::redirect(array('section' => $section, 's' => $search, 'notice' => 'draft_discarded'));
            }
            if ($action === self::ACTION_PUBLISH_DRAFT) {
                self::requirePost($action, ConfigurationService::PUBLISH_CAPABILITY);
                $result = self::service()->publishDraft(
                    sanitize_text_field((string) wp_unslash($_POST['draft_id'] ?? '')),
                    get_current_user_id(),
                    sanitize_text_field((string) wp_unslash($_POST['reason'] ?? '')),
                    sanitize_text_field((string) wp_unslash($_POST['idempotency_key'] ?? '')),
                    self::confirmed()
                );
                self::redirect(array('section' => $section, 's' => $search, 'notice' => 'published', 'version' => (string) ($result['batch_id'] ?? '')));
            }
            if ($action === self::ACTION_RESTORE) {
                self::requirePost($action, ConfigurationService::PUBLISH_CAPABILITY);
                $rawVersion = sanitize_text_field((string) wp_unslash($_POST['version'] ?? ''));
                $result = self::service()->restore(
                    sanitize_text_field((string) wp_unslash($_POST['config_key'] ?? '')),
                    $rawVersion === '' ? null : (int) $rawVersion,
                    get_current_user_id(),
                    sanitize_text_field((string) wp_unslash($_POST['reason'] ?? '')),
                    sanitize_text_field((string) wp_unslash($_POST['idempotency_key'] ?? '')),
                    self::confirmed()
                );
                self::redirect(array('section' => $section, 's' => $search, 'notice' => 'restored'));
            }
            if ($action === self::ACTION_NOTIFICATION_DRAFT || $action === self::ACTION_NOTIFICATION_PREVIEW || $action === self::ACTION_NOTIFICATION_PUBLISH) {
                $intent = sanitize_key((string) wp_unslash($_POST['intent'] ?? ''));
                if ($intent === '') {
                    $intent = $action === self::ACTION_NOTIFICATION_DRAFT ? 'draft' : ($action === self::ACTION_NOTIFICATION_PREVIEW ? 'preview' : 'publish');
                }
                if (!in_array($intent, array('draft', 'preview', 'publish'), true)) $intent = 'publish';
                if ($intent === 'preview') {
                    self::requirePost($action, 'dzn_view_notification_authority');
                } elseif ($intent === 'draft') {
                    self::requirePost($action, 'dzn_manage_notification_templates');
                } else {
                    self::requirePost($action, ConfigurationService::PUBLISH_CAPABILITY);
                    if (!current_user_can('dzn_manage_notification_templates')) throw new \RuntimeException('notification_template_permission_required');
                }
                $eventKey = sanitize_text_field((string) wp_unslash($_POST['event_key'] ?? ''));
                $locale = sanitize_key((string) wp_unslash($_POST['locale'] ?? 'fa-IR'));
                $subject = sanitize_text_field((string) wp_unslash($_POST['subject'] ?? ''));
                $body = sanitize_textarea_field((string) wp_unslash($_POST['body'] ?? ''));
                $reason = sanitize_text_field((string) wp_unslash($_POST['reason'] ?? ''));
                $library = new NotificationTemplateLibrary();
                if ($intent === 'draft') {
                    $library->saveDraft($eventKey, 'email', $locale, $subject, $body);
                    self::redirect(array('section' => 'notifications', 'event' => $eventKey, 'locale' => $locale, 'notice' => 'notification_draft_saved'));
                }
                if ($intent === 'preview') {
                    $preview = $library->preview($eventKey, 'email', $subject, $body, $locale);
                    set_transient('dzn_config_notification_preview_' . get_current_user_id(), array('event_key' => $eventKey, 'locale' => $locale, 'preview' => $preview), 300);
                    self::redirect(array('section' => 'notifications', 'event' => $eventKey, 'locale' => $locale, 'notice' => 'notification_preview'));
                }
                if ($reason === '') throw new \InvalidArgumentException('publish_reason_required');
                if (!self::confirmed()) throw new \InvalidArgumentException('sensitive_confirmation_required');
                $result = $library->publish($eventKey, 'email', $locale, $subject, $body, 'authored', null, 'configuration-centre:' . mb_substr($reason, 0, 200));
            (new \Delnavazan\Platform\Core\Configuration\WordPressConfigurationRepository())->audit('configuration.notification_published', 'notification:' . $eventKey . ':' . $locale, get_current_user_id(), sanitize_text_field((string) wp_unslash($_POST['idempotency_key'] ?? '')), $reason, gmdate('Y-m-d H:i:s'));
                self::redirect(array('section' => 'notifications', 'event' => $eventKey, 'locale' => $locale, 'notice' => 'notification_published'));
            }
            if ($action === self::ACTION_PRICING_PREVIEW || $action === self::ACTION_PRICING_PUBLISH) {
                $intent = sanitize_key((string) wp_unslash($_POST['intent'] ?? ''));
                if ($intent === '') $intent = $action === self::ACTION_PRICING_PREVIEW ? 'preview' : 'publish';
                if (!in_array($intent, array('preview', 'publish'), true)) $intent = 'publish';
                self::requirePost($action, $intent === 'publish' ? ConfigurationService::PUBLISH_CAPABILITY : 'dzn_view_finance_authority');
                if (!current_user_can(RegionalPricingService::MANAGE_CAPABILITY) && !current_user_can('manage_options')) {
                    throw new \RuntimeException('pricing_authority_required');
                }
                $region = strtoupper(sanitize_key((string) wp_unslash($_POST['region_code'] ?? '')));
            if (!array_key_exists($region, \Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingRule::REGIONS)) throw new \InvalidArgumentException('pricing_region_invalid');
                $input = array(
                    'command_key' => sanitize_text_field((string) wp_unslash($_POST['idempotency_key'] ?? '')),
                    'introductory_mode' => sanitize_key((string) wp_unslash($_POST['introductory_mode'] ?? 'free')),
                    'regions' => array($region => array(
                        'standard_price' => sanitize_text_field((string) wp_unslash($_POST['standard_price'] ?? '')),
                        'introductory_price' => sanitize_text_field((string) wp_unslash($_POST['introductory_price'] ?? '')),
                    )),
                );
                $service = new RegionalPricingService();
                if ($intent === 'preview') {
                    $preview = $service->previewBundle($input, array($region));
                    set_transient('dzn_config_pricing_preview_' . get_current_user_id(), array('region' => $region, 'preview' => $preview), 300);
                    self::redirect(array('section' => 'pricing', 'region' => $region, 'notice' => 'pricing_preview'));
                }
                if (!self::confirmed()) throw new \InvalidArgumentException('sensitive_confirmation_required');
                if (trim((string) wp_unslash($_POST['reason'] ?? '')) === '') throw new \InvalidArgumentException('publish_reason_required');
                $saved = $service->saveRegion(array(
                    'region_code' => $region,
                    'standard_price' => (string) $input['regions'][$region]['standard_price'],
                    'introductory_mode' => (string) $input['introductory_mode'],
                    'introductory_price' => (string) $input['regions'][$region]['introductory_price'],
                    'effective_from' => gmdate('Y-m-d H:i:s'),
                ));
                (new \Delnavazan\Platform\Core\Configuration\WordPressConfigurationRepository())->audit('configuration.pricing_published', 'pricing:' . $region, get_current_user_id(), sanitize_text_field((string) wp_unslash($_POST['idempotency_key'] ?? '')), trim((string) wp_unslash($_POST['reason'] ?? '')), gmdate('Y-m-d H:i:s'));
                self::redirect(array('section' => 'pricing', 'region' => $region, 'notice' => 'pricing_published'));
            }
            throw new \RuntimeException('configuration_action_unknown');
        } catch (\Throwable $error) {
            $code = $error->getMessage() !== '' ? substr($error->getMessage(), 0, 120) : 'configuration_failed';
            self::redirect(array('section' => $section, 's' => $search, 'error' => sanitize_key($code)));
        }
    }
    private static function postedValues(string $section): array {
        $raw = isset($_POST['values']) && is_array($_POST['values']) ? wp_unslash($_POST['values']) : array();
        $values = array();
        foreach ($raw as $key => $value) {
            $key = sanitize_text_field((string) $key);
            $def = ConfigurationCatalogue::all()[$key] ?? null;
            if (!$def || $def['section'] !== $section) continue;
            if ($def['type'] === 'boolean') $values[$key] = !empty($value);
            elseif ($def['type'] === 'html') $values[$key] = is_scalar($value) ? (string) $value : '';
            else $values[$key] = is_scalar($value) ? (string) $value : '';
        }
        if ($section === 'announcements') {
            $rows = isset($_POST['announcements']) && is_array($_POST['announcements']) ? wp_unslash($_POST['announcements']) : array();
            $items = array();
            foreach ($rows as $row) {
                if (!is_array($row) || trim((string) ($row['title'] ?? '')) === '' || trim((string) ($row['message'] ?? '')) === '') continue;
                $items[] = $row;
            }
            $values['announcements.items'] = $items;
        }
        return $values;
    }
    public static function screen(): void {
        if (!current_user_can(ConfigurationService::VIEW_CAPABILITY) && !current_user_can('manage_options')) wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        $section = sanitize_key((string) ($_GET['section'] ?? 'content'));
        $sections = ConfigurationCatalogue::sections();
        if (!isset($sections[$section])) $section = 'content';
        $search = sanitize_text_field((string) ($_GET['s'] ?? ''));
        $service = self::service();
        $draft = $service->draftForOwner(get_current_user_id());
        $canManage = current_user_can(ConfigurationService::MANAGE_CAPABILITY);
        $canPublish = current_user_can(ConfigurationService::PUBLISH_CAPABILITY);
        echo '<div class="wrap dzn-settings-page dzn-config-centre" dir="auto">';
        echo '<h1>Academy Configuration Centre</h1><p class="description">Change supported wording, appearance, reminders, announcements, terminology, notification copy and regional prices through validated drafts and audited publication. No source change or deployment is required. Published changes apply immediately; completed enrolments, agreements, invoices and accepted prices are never rewritten.</p>';
        self::renderNotice();
        echo '<nav class="dzn-config-sections" aria-label="Configuration sections">';
        foreach ($sections as $key => $meta) {
            $url = admin_url('admin.php?' . http_build_query(array('page' => self::PAGE, 'section' => $key, 's' => $search)));
            $active = $key === $section ? ' is-active' : '';
            $current = $key === $section ? ' aria-current="page"' : '';
            echo '<a class="' . esc_attr(trim($active)) . '" href="' . esc_url($url) . '"' . $current . '><strong>' . esc_html($meta['label_en']) . '</strong><span dir="rtl" lang="fa">' . esc_html($meta['label_fa']) . '</span></a>';
        }
        echo '</nav>';
        echo '<form method="get" class="dzn-config-search"><input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '"><input type="hidden" name="section" value="' . esc_attr($section) . '"><label>Search settings <input type="search" name="s" value="' . esc_attr($search) . '" placeholder="e.g. reminder, button, announcement"></label><button type="submit" class="button">Search</button></form>';
        $meta = $sections[$section];
        echo '<div class="dzn-config-heading"><h2>' . esc_html($meta['label_en']) . ' <span dir="rtl" lang="fa">' . esc_html($meta['label_fa']) . '</span></h2><p>' . esc_html($meta['description_en']) . '</p><p dir="rtl" lang="fa">' . esc_html($meta['description_fa']) . '</p></div>';
        if ($section === 'notifications') { self::renderNotifications(); }
        elseif ($section === 'pricing') { self::renderPricing(); }
        else { self::renderGenericSection($section, $search, $service, $draft, $canManage, $canPublish); }
        echo '</div>';
        self::renderStyles();
    }
    private static function renderNotice(): void {
        if (!empty($_GET['error'])) echo '<div class="notice notice-error"><p><strong>Not saved:</strong> ' . esc_html(self::errorSentence(sanitize_key((string) $_GET['error']))) . '</p></div>';
        if (!empty($_GET['notice'])) {
            $map = array('draft_saved' => 'Draft saved and validated. Review the preview, then publish.', 'published' => 'Published as a new audited version. Invalid or stale drafts are never published.', 'restored' => 'Previous value restored by creating a new audited version; history was preserved.', 'draft_discarded' => 'Draft discarded. Published configuration was not changed.', 'notification_draft_saved' => 'Notification draft saved in the canonical notification authority.', 'notification_preview' => 'Preview rendered below with synthetic variables; nothing was sent.', 'notification_published' => 'Notification copy published as a new immutable version. Local copy publication never implies Meta approval.', 'pricing_preview' => 'Regional price preview generated; nothing was published.', 'pricing_published' => 'Regional price recorded prospectively through the canonical pricing authority. Existing snapshots, invoices and agreements are unchanged.');
            $key = sanitize_key((string) $_GET['notice']);
            echo '<div class="notice notice-success"><p>' . esc_html($map[$key] ?? 'Saved.') . '</p></div>';
        }
    }
    private static function errorSentence(string $code): string {
        $map = array(
            'sensitive_confirmation_required' => 'Tick the confirmation box for sensitive changes such as pricing, contact details, logos or feature switches.',
            'stale_configuration_version' => 'This draft is stale because the published value changed after it was created. Discard it and create a fresh draft.',
            'publish_reason_required' => 'Enter a short reason for the audit record.',
            'pricing_region_invalid' => 'Choose a supported regional pricing region.',
            'pricing_authority_required' => 'Your account cannot publish regional prices.',
            'notification_template_permission_required' => 'Your account cannot publish notification copy. Ask an administrator with notification template permission.',
            'invalid_effective_from' => 'The effective time must not be in the future or earlier than the current price history.',
            'configuration_changes_required' => 'Enter or change at least one value.',
            'configuration_key_unknown' => 'That configuration setting is not in the Configuration Centre catalogue.',
            'managed_by_external_authority' => 'This setting is managed by its canonical workspace (for example Notifications, Policies or Finance); edit it there so one authority remains.',
            'configuration_key_read_only' => 'This business parameter is shown for reference only and cannot be edited here.',
            'invalid_logo_attachment' => 'Choose a valid image from the WordPress media library for the logo.',
            'reason_too_long' => 'Keep the publication reason under 500 characters.',
            'draft_unavailable' => 'That draft is no longer available. Save a new draft and try again.',
            'configuration_version_not_found' => 'That configuration version no longer exists.',
            'configuration_draft_persistence_failed' => 'The draft could not be saved. No published setting was changed.',
            'configuration_transaction_failed' => 'The publication transaction could not start. No setting was changed.',
            'configuration_commit_failed' => 'The publication could not be committed. No setting was changed.',
            'configuration_version_persistence_failed' => 'The version history could not be recorded. No setting was changed.',
            'configuration_value_persistence_failed' => 'The active configuration could not be written. No setting was changed.',
            'configuration_command_persistence_failed' => 'The publication receipt could not be recorded. No setting was changed.',
            'configuration_action_unknown' => 'That configuration action is not recognised.',
        );
        return $map[$code] ?? str_replace('_', ' ', $code);
    }
    private static function renderGenericSection(string $section, string $search, ConfigurationService $service, ?array $draft, bool $canManage, bool $canPublish): void {
        $entries = $service->search($search, $section);
        $active = $service->allActive();
        $changes = $draft && $draft['status'] === 'draft' ? (array) $draft['changes'] : array();
        $base = $draft && $draft['status'] === 'draft' ? (array) $draft['base_versions'] : array();
        $fresh = $draft ? $service->validateDraftFreshness($draft) : true;
        if ($draft && $draft['status'] === 'draft') {
            $preview = $service->previewDraft($draft);
            echo '<section class="dzn-config-card dzn-config-draft"><h3>Your unpublished draft</h3><p>Draft <code>' . esc_html((string) $draft['id']) . '</code> · saved ' . esc_html((string) $draft['updated_at_utc']) . ' UTC · base version ' . esc_html(implode(', ', array_map(static fn($k, $v) => $k . ' #' . $v, array_keys($base), array_values($base)))) . '</p>';
            if (!$fresh) echo '<div class="notice notice-warning inline"><p>This draft is stale: another administrator published a newer value. Discard it or save a fresh draft before publishing.</p></div>';
            if (empty($preview['rows'])) echo '<p>No draft changes for this section.</p>';
            else {
                echo '<table class="widefat striped"><thead><tr><th>Setting</th><th>Published value</th><th>Proposed value</th></tr></thead><tbody>';
                foreach ($preview['rows'] as $row) {
                    echo '<tr><td><strong>' . esc_html($row['label_en']) . '</strong> <span dir="rtl" lang="fa">' . esc_html($row['label_fa']) . '</span>' . ($row['sensitive'] ? ' <span class="dzn-config-badge">Confirmation required</span>' : '') . '</td><td>' . self::formatValue($row['old']) . '</td><td>' . self::formatValue($row['new']) . '</td></tr>';
                }
                echo '</tbody></table>';
            }
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-config-publish-form">';
            echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_PUBLISH_DRAFT) . '"><input type="hidden" name="draft_id" value="' . esc_attr((string) $draft['id']) . '"><input type="hidden" name="section" value="' . esc_attr($section) . '"><input type="hidden" name="s" value="' . esc_attr($search) . '"><input type="hidden" name="idempotency_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            wp_nonce_field(self::ACTION_PUBLISH_DRAFT);
            echo '<label>Publication reason (required) <input type="text" name="reason" required maxlength="500" value="' . esc_attr((string) $draft['reason']) . '"></label>';
            if (!empty($preview['requires_confirmation']) || !$fresh) echo '<label class="dzn-config-confirm"><input type="checkbox" name="confirm_sensitive" value="1" required> I confirm this change to sensitive settings or a stale-checked draft.</label>';
            if ($canPublish) echo '<button type="submit" class="button button-primary" ' . (($fresh) ? '' : 'disabled') . '>Publish draft</button>';
            else echo '<p class="description">Your account can prepare drafts but not publish them.</p>';
            echo '</form>';
            if ($canManage) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Discard this draft?\');"><input type="hidden" name="action" value="' . esc_attr(self::ACTION_DISCARD_DRAFT) . '"><input type="hidden" name="draft_id" value="' . esc_attr((string) $draft['id']) . '"><input type="hidden" name="section" value="' . esc_attr($section) . '">';
                wp_nonce_field(self::ACTION_DISCARD_DRAFT);
                echo '<button type="submit" class="button">Discard draft</button></form>';
            }
            echo '</section>';
        }
        if ($canManage) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-config-edit-form"><input type="hidden" name="action" value="' . esc_attr(self::ACTION_SAVE_DRAFT) . '"><input type="hidden" name="section" value="' . esc_attr($section) . '"><input type="hidden" name="s" value="' . esc_attr($search) . '"><input type="hidden" name="draft_id" value="' . esc_attr($draft && $draft['status'] === 'draft' ? (string) $draft['id'] : '') . '">';
            wp_nonce_field(self::ACTION_SAVE_DRAFT);
            if ($section === 'announcements') self::renderAnnouncementsFields($changes['announcements.items'] ?? $active['announcements.items'] ?? array());
            foreach ($entries as $key => $def) {
                if (!empty($def['managed_by'])) continue;
                if ($section === 'announcements' && $key === 'announcements.items') continue;
                self::renderField($key, $def, array_key_exists($key, $changes) ? $changes[$key] : ($active[$key] ?? $def['default']), !empty($def['editable']));
            }
            echo '<div class="dzn-config-actions"><label>Optional draft note / reason <input type="text" name="reason" maxlength="500" value="' . esc_attr($draft && $draft['status'] === 'draft' ? (string) $draft['reason'] : '') . '"></label><button type="submit" class="button button-primary">Validate and save draft</button><p class="description">Saving never changes the live site. Preview the proposed values before publication.</p></div></form>';
        } else {
            echo '<div class="dzn-config-card"><h3>Published values</h3>';
            foreach ($entries as $key => $def) self::renderReadOnlyCard($key, $def, $active[$key] ?? $def['default'], $service);
            echo '</div>';
        }
        if (true) {
            echo '<section class="dzn-config-card"><h3>Version history</h3>';
            $shown = 0;
            foreach (array_keys($entries) as $key) {
                $history = $service->history((string) $key, 20);
                if (!$history) continue;
                $shown++;
                $def = $entries[$key];
                echo '<details><summary><strong>' . esc_html($def['label_en']) . '</strong> — ' . count($history) . ' published version(s)</summary><table class="widefat striped"><thead><tr><th>Version</th><th>Previous</th><th>New</th><th>Admin</th><th>Published (UTC)</th><th>Effective (UTC)</th><th>Reason</th><th>Status</th><th></th></tr></thead><tbody>';
                foreach ($history as $row) {
                    echo '<tr><td>' . esc_html((string) $row['version']) . '</td><td>' . self::formatValue($row['previous']) . '</td><td>' . self::formatValue($row['value']) . '</td><td>#' . esc_html((string) $row['actor_id']) . '</td><td>' . esc_html((string) $row['published_at_utc']) . '</td><td>' . esc_html((string) $row['effective_at_utc']) . '</td><td>' . esc_html((string) $row['reason']) . '</td><td>' . esc_html((string) $row['status']) . '</td><td>';
                    if ($canPublish) {
                        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr(self::ACTION_RESTORE) . '"><input type="hidden" name="config_key" value="' . esc_attr((string) $key) . '"><input type="hidden" name="version" value="' . esc_attr((string) $row['version']) . '"><input type="hidden" name="section" value="' . esc_attr($section) . '"><input type="hidden" name="s" value="' . esc_attr($search) . '"><input type="hidden" name="idempotency_key" value="' . esc_attr(wp_generate_uuid4()) . '"><input type="hidden" name="reason" value="Restore version ' . esc_attr((string) $row['version']) . '">';
                        wp_nonce_field(self::ACTION_RESTORE);
                        echo '<label><input type="checkbox" name="confirm_sensitive" value="1" required> Confirm restore</label> <button type="submit" class="button">Restore</button></form>';
                    }
                    echo '</td></tr>';
                }
                echo '</tbody></table></details>';
            }
            if ($shown === 0) echo '<p class="description">No published changes yet; defaults are active. Every publication and restore will appear here as an immutable version.</p>';
            echo '</section>';
        }
    }
    private static function renderAnnouncementsFields(array $items): void {
        $rows = array_values(is_array($items) ? $items : array());
        while (count($rows) < 20) $rows[] = array();
        echo '<fieldset class="dzn-config-announcements"><legend>Scheduled announcements</legend><p class="description">Plain text only. Leave title and message empty to ignore a row. Dates are UTC; enabled rows matching the audience and current time are displayed. Up to 20 rows.</p>';
        foreach (array_slice($rows, 0, 20) as $i => $item) {
            $id = (string) ($item['id'] ?? ''); $title = (string) ($item['title'] ?? ''); $message = (string) ($item['message'] ?? ''); $audience = (string) ($item['audience'] ?? 'public'); $style = (string) ($item['style'] ?? 'notice'); $enabled = !isset($item['enabled']) || !empty($item['enabled']);
            echo '<div class="dzn-config-announcement-row"><input type="hidden" name="announcements[' . $i . '][id]" value="' . esc_attr($id) . '"><label>Title <input type="text" maxlength="120" name="announcements[' . $i . '][title]" value="' . esc_attr($title) . '"></label><label>Message <textarea rows="2" maxlength="600" name="announcements[' . $i . '][message]">' . esc_textarea($message) . '</textarea></label><label>Audience <select name="announcements[' . $i . '][audience]">';
            foreach (array('public' => 'Public site', 'student' => 'Student portal', 'teacher' => 'Teacher portal', 'all' => 'All audiences') as $value => $label) echo '<option value="' . esc_attr($value) . '"' . selected($audience, $value, false) . '>' . esc_html($label) . '</option>';
            echo '</select></label><label>Style <select name="announcements[' . $i . '][style]">';
            foreach (array('notice' => 'Notice', 'info' => 'Information', 'warning' => 'Warning', 'maintenance' => 'Maintenance') as $value => $label) echo '<option value="' . esc_attr($value) . '"' . selected($style, $value, false) . '>' . esc_html($label) . '</option>';
            echo '</select></label><label>Starts (UTC) <input type="text" name="announcements[' . $i . '][starts_at]" placeholder="YYYY-MM-DD HH:MM" value="' . esc_attr((string) ($item['starts_at'] ?? '')) . '"></label><label>Ends (UTC) <input type="text" name="announcements[' . $i . '][ends_at]" placeholder="YYYY-MM-DD HH:MM" value="' . esc_attr((string) ($item['ends_at'] ?? '')) . '"></label><label>Link label <input type="text" maxlength="80" name="announcements[' . $i . '][link_label]" value="' . esc_attr((string) ($item['link_label'] ?? '')) . '"></label><label>Link URL <input type="url" name="announcements[' . $i . '][link_url]" value="' . esc_attr((string) ($item['link_url'] ?? '')) . '"></label><label><input type="hidden" name="announcements[' . $i . '][enabled]" value="0"><input type="checkbox" name="announcements[' . $i . '][enabled]" value="1"' . checked($enabled, true, false) . '> Enabled</label></div>';
        }
        echo '</fieldset>';
    }
    private static function renderField(string $key, array $def, $value, bool $editable): void {
        $label = esc_html($def['label_en']) . ' <span dir="rtl" lang="fa">' . esc_html($def['label_fa']) . '</span>';
        $description = esc_html($def['description_en']) . ($def['sensitive'] ? ' <span class="dzn-config-badge">Sensitive — confirmation required</span>' : '');
        $name = 'values[' . $key . ']';
        echo '<div class="dzn-config-field" data-config-key="' . esc_attr($key) . '"><label><strong>' . $label . '</strong>';
        if (!$editable) { echo '<span class="dzn-config-readonly">' . self::formatValue($value) . '</span></label><p class="description">' . $description . ' Read-only: managed by ' . esc_html((string) ($def['managed_by'] ?? 'canonical authority')) . '.</p></div>'; return; }
        $type = $def['type'];
        if ($type === 'textarea' || $type === 'html') echo '<textarea rows="3" name="' . esc_attr($name) . '" maxlength="' . esc_attr((string) ($def['max_length'] ?? 2000)) . '" dir="auto">' . esc_textarea((string) $value) . '</textarea>';
        elseif ($type === 'select') { echo '<select name="' . esc_attr($name) . '">'; foreach ((array) ($def['options'] ?? array()) as $opt => $optLabel) echo '<option value="' . esc_attr((string) $opt) . '"' . selected((string) $value, (string) $opt, false) . '>' . esc_html((string) $optLabel) . '</option>'; echo '</select>'; }
        elseif ($type === 'boolean') echo '<input type="hidden" name="' . esc_attr($name) . '" value="0"><input type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked((bool) $value, true, false) . '>';
        elseif ($type === 'color') echo '<input type="color" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        elseif ($type === 'integer' || $type === 'decimal') echo '<input type="number" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '" min="' . esc_attr((string) ($def['min'] ?? '')) . '" max="' . esc_attr((string) ($def['max'] ?? '')) . '">';
        else echo '<input type="' . ($type === 'email' ? 'email' : ($type === 'url' ? 'url' : 'text')) . '" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '" maxlength="' . esc_attr((string) ($def['max_length'] ?? 300)) . '" dir="auto">';
        echo '</label><p class="description">' . $description . '</p><p class="dzn-config-meta">Type: ' . esc_html($type) . (($def['unit'] ?? '') ? ' · Unit: ' . esc_html(($def['unit'] ?? '')) : '') . ' · Default: <span class="dzn-config-default">' . self::formatValue($def['default']) . '</span> · Effective: ' . esc_html((string) $def['effective_behavior']) . ' · Scope: ' . esc_html((string) $def['scope']) . '</p>';
        if (!empty($def['dependencies'])) echo '<p class="description">Dependencies: ' . esc_html(implode(' ', (array) $def['dependencies'])) . '</p>';
        echo '</div>';
    }
    private static function renderReadOnlyCard(string $key, array $def, $value, ConfigurationService $service): void {
        echo '<div class="dzn-config-readonly-card"><h4>' . esc_html($def['label_en']) . ' <span dir="rtl" lang="fa">' . esc_html($def['label_fa']) . '</span></h4><p>' . esc_html($def['description_en']) . '</p><p><strong>' . self::formatValue($value) . '</strong></p></div>';
    }
    private static function formatValue($value): string {
        if (is_bool($value)) return $value ? 'Yes' : 'No';
        if (is_array($value)) {
            if ($value === array()) return 'None';
            $parts = array();
            foreach (array_slice($value, 0, 5) as $item) $parts[] = is_array($item) ? (string) ($item['title'] ?? $item['id'] ?? 'item') : (string) $item;
            return esc_html(implode(', ', $parts)) . (count($value) > 5 ? '…' : '');
        }
        $text = (string) $value;
        if ($text === '') return '<em>Empty (default)</em>';
        return esc_html(mb_strimwidth($text, 0, 180, '…'));
    }
    private static function renderNotifications(): void {
        if (!current_user_can('dzn_view_notification_authority') && !current_user_can('manage_options')) { echo '<p>You do not have notification copy view permission.</p>'; return; }
        $library = new NotificationTemplateLibrary();
        $events = array();
        foreach (NotificationCatalogue::events() as $key => $event) {
            if (in_array('email', (array) ($event['channels'] ?? array()), true)) $events[$key] = $event;
        }
        $eventKey = sanitize_text_field((string) ($_GET['event'] ?? array_key_first($events)));
        if (!isset($events[$eventKey])) $eventKey = (string) array_key_first($events);
        $localeRaw = sanitize_key((string) ($_GET['locale'] ?? 'fa-IR'));
        $locale = in_array($localeRaw, array('fa-IR', 'fa', 'en'), true) ? NotificationCatalogue::normaliseLocale($localeRaw) : 'fa-IR';
        $copy = $library->activeCopy($eventKey, 'email', $locale);
        $default = NotificationCatalogue::defaultCopy($eventKey, 'email', $locale) ?? array('subject' => '', 'body' => '');
        $subject = (string) ($copy['subject'] ?? $default['subject'] ?? '');
        $body = (string) ($copy['body'] ?? $default['body'] ?? '');
        echo '<section class="dzn-config-card"><h3>Notification centre</h3><p>These email templates are stored, sanitised and versioned by the existing notification authority. WhatsApp Meta approval, provider mappings, portal, SMS, activation controls and full history stay in the <a href="' . esc_url(admin_url('admin.php?page=dzn-notifications')) . '">Notifications workspace</a>. Editing local copy never implies or changes Meta approval. Preview uses synthetic variables and masks one-time codes.</p>';
        $preview = get_transient('dzn_config_notification_preview_' . get_current_user_id());
        if (is_array($preview) && ($preview['event_key'] ?? '') === $eventKey) {
            delete_transient('dzn_config_notification_preview_' . get_current_user_id());
            $rendered = $preview['preview'] ?? array();
            if (!empty($rendered['errors'])) echo '<div class="notice notice-error inline"><p>Preview rejected: ' . esc_html(implode(', ', (array) $rendered['errors'])) . '</p></div>';
            else echo '<div class="dzn-config-email-preview"><h4>Preview — ' . esc_html((string) ($rendered['subject'] ?? '')) . '</h4><div class="dzn-config-email-preview__body" style="max-height:420px;overflow:auto;border:1px solid #ccd0d4;background:#fff;padding:12px">' . wp_kses_post((string) ($rendered['html'] ?? nl2br(esc_html((string) ($rendered['text'] ?? ''))))) . '</div></div>';
        }
        echo '<form method="get" class="dzn-config-search"><input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '"><input type="hidden" name="section" value="notifications"><label>Event <select name="event">';
        foreach ($events as $key => $event) echo '<option value="' . esc_attr((string) $key) . '"' . selected($eventKey, (string) $key, false) . '>' . esc_html((string) ($event['label'] ?? $key)) . '</option>';
        echo '</select></label><label>Language <select name="locale"><option value="fa-IR"' . selected($locale, 'fa-IR', false) . '>Persian</option><option value="en"' . selected($locale, 'en', false) . '>English</option></select></label><button type="submit" class="button">Open template</button></form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-config-edit-form"><input type="hidden" name="action" value="' . esc_attr(self::ACTION_NOTIFICATION_PUBLISH) . '"><input type="hidden" name="section" value="notifications"><input type="hidden" name="event_key" value="' . esc_attr($eventKey) . '"><input type="hidden" name="locale" value="' . esc_attr($locale) . '">';
        wp_nonce_field(self::ACTION_NOTIFICATION_PUBLISH);
        echo '<label><strong>Email subject</strong><input type="text" name="subject" required maxlength="200" value="' . esc_attr($subject) . '" dir="auto"></label><label><strong>Email body</strong><textarea rows="8" name="body" required dir="auto">' . esc_textarea($body) . '</textarea></label>';
        echo '<p class="description">Allowed placeholders for this event: ' . esc_html(implode(', ', array_map(static fn($v) => '{{' . $v . '}}', NotificationCatalogue::variables($eventKey)))) . '. Malformed placeholders, scripts or executable markup are rejected by the canonical sanitiser. Local publication does not update Meta template approval.</p>';
        echo '<label>Publication reason <input type="text" name="reason" maxlength="500" placeholder="Required to publish; recorded in version history/audit"></label>';
        echo '<label class="dzn-config-confirm"><input type="checkbox" name="confirm_sensitive" value="1"> I confirm this notification copy publication.</label>';
        echo '<div class="dzn-config-actions">'; if (current_user_can(ConfigurationService::PUBLISH_CAPABILITY) && current_user_can('dzn_manage_notification_templates')) echo '<button type="submit" class="button button-primary" name="intent" value="publish">Publish new email version</button>'; echo '<button type="submit" class="button" name="intent" value="preview">Preview with synthetic values</button>';
        if (current_user_can('dzn_manage_notification_templates')) echo '<button type="submit" class="button" name="intent" value="draft">Save draft in notification authority</button>';
        echo '</div></form>';
        echo '<h4>Template version history</h4>';
        $history = $library->history($eventKey, 'email', $locale);
        if (!$history) echo '<p class="description">No published local versions yet; the reviewed catalogue copy is active.</p>';
        else { echo '<table class="widefat striped"><thead><tr><th>Version</th><th>State</th><th>Created (UTC)</th><th>Actor</th><th>Subject</th></tr></thead><tbody>'; foreach (array_slice($history, 0, 12) as $row) echo '<tr><td>' . esc_html((string) ($row['version_number'] ?? '')) . '</td><td>' . esc_html((string) ($row['state'] ?? '')) . '</td><td>' . esc_html((string) ($row['created_at'] ?? '')) . '</td><td>#' . esc_html((string) ($row['created_by'] ?? '')) . '</td><td>' . esc_html((string) ($row['subject'] ?? '')) . '</td></tr>'; echo '</tbody></table>'; }
        echo '</section>';
    }
    private static function renderPricing(): void {
        if (!current_user_can(RegionalPricingService::VIEW_CAPABILITY) && !current_user_can('manage_options')) { echo '<p>You do not have finance pricing read permission.</p>'; return; }
        $service = new RegionalPricingService();
        $prices = $service->activeAll();
        $region = strtoupper(sanitize_key((string) ($_GET['region'] ?? 'US')));
        if (!isset(\Delnavazan\Platform\Core\Application\Finance\Pricing\RegionalPricingRule::REGIONS[$region])) $region = 'US';
        $current = null;
        foreach ($prices as $row) if ((string) $row['region_code'] === $region) $current = $row;
        $preview = get_transient('dzn_config_pricing_preview_' . get_current_user_id());
        echo '<section class="dzn-config-card"><h3>Regional pricing</h3><p>Regional prices are stored by the canonical <code>RegionalPricingService</code> as append-only effective rows. A change applies prospectively to new offers; accepted arrangements, invoices, payment plans, enrolments and completed transactions keep their frozen snapshots. Promotions, course catalogue and instalments remain in Finance.</p>';
        if (is_array($preview) && ($preview['region'] ?? '') === $region) {
            delete_transient('dzn_config_pricing_preview_' . get_current_user_id());
            echo '<div class="notice notice-info inline"><p>Preview: ' . esc_html(wp_json_encode($preview['preview']['rows'] ?? array())) . '</p></div>';
        }
        echo '<table class="widefat striped"><thead><tr><th>Region</th><th>Currency</th><th>Standard price</th><th>Introductory</th><th>Effective (UTC)</th><th>Action</th></tr></thead><tbody>';
        foreach ($prices as $row) {
            $link = admin_url('admin.php?' . http_build_query(array('page' => self::PAGE, 'section' => 'pricing', 'region' => $row['region_code'])));
            echo '<tr><td>' . esc_html((string) $row['region_code']) . '</td><td>' . esc_html((string) $row['currency']) . '</td><td>' . esc_html((string) ($row['standard_display'] ?? $row['standard_amount_minor'])) . '</td><td>' . esc_html((string) ($row['introductory_mode'] ?? '')) . '</td><td>' . esc_html((string) ($row['effective_from'] ?? '')) . '</td><td><a href="' . esc_url($link) . '">Edit prospectively</a></td></tr>';
        }
        echo '</tbody></table>';
        $standard = $current ? number_format(((int) $current['standard_amount_minor']) / 100, 2, '.', '') : '';
        $introMode = (string) ($current['introductory_mode'] ?? 'free');
        $intro = $current && (int) ($current['introductory_amount_minor'] ?? 0) > 0 ? number_format(((int) $current['introductory_amount_minor']) / 100, 2, '.', '') : '';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-config-edit-form"><input type="hidden" name="action" value="' . esc_attr(self::ACTION_PRICING_PUBLISH) . '"><input type="hidden" name="section" value="pricing"><input type="hidden" name="idempotency_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
        wp_nonce_field(self::ACTION_PRICING_PUBLISH);
        echo '<label>Region <input type="text" name="region_code" required maxlength="2" value="' . esc_attr($region) . '"></label><label>Standard price (major units, e.g. 120.00) <input type="text" name="standard_price" required value="' . esc_attr($standard) . '"></label><label>Introductory mode <select name="introductory_mode"><option value="free"' . selected($introMode, 'free', false) . '>Free</option><option value="paid"' . selected($introMode, 'paid', false) . '>Paid</option></select></label><label>Introductory price <input type="text" name="introductory_price" value="' . esc_attr($intro) . '"></label><label>Publication reason <input type="text" name="reason" maxlength="500" placeholder="Required to publish"></label><label class="dzn-config-confirm"><input type="checkbox" name="confirm_sensitive" value="1"> I confirm this sensitive regional price change. It applies only prospectively.</label><div class="dzn-config-actions"><button type="submit" class="button" name="intent" value="preview">Preview</button>' . (current_user_can(ConfigurationService::PUBLISH_CAPABILITY) ? '<button type="submit" class="button button-primary" name="intent" value="publish">Publish price</button>' : '') . '</div></form>';
        $history = $service->history($region);
        echo '<h4>Price history for ' . esc_html($region) . '</h4><table class="widefat striped"><thead><tr><th>ID</th><th>Standard (minor)</th><th>Intro</th><th>Effective from</th><th>Status</th><th>Active slot</th></tr></thead><tbody>';
        foreach (array_slice($history, 0, 20) as $row) echo '<tr><td>' . esc_html((string) ($row->id ?? '')) . '</td><td>' . esc_html((string) ($row->standard_amount_minor ?? '')) . '</td><td>' . esc_html((string) ($row->introductory_mode ?? '')) . '</td><td>' . esc_html((string) ($row->effective_from ?? '')) . '</td><td>' . esc_html((string) ($row->status ?? '')) . '</td><td>' . esc_html((string) ($row->active_slot ?? '')) . '</td></tr>';
        echo '</tbody></table></section>';
    }
    private static function renderStyles(): void {
        echo '<style>.dzn-config-centre{max-width:1180px}.dzn-config-sections{display:flex;flex-wrap:wrap;gap:.5rem;margin:1.2rem 0}.dzn-config-sections a{display:flex;flex-direction:column;padding:.55rem .8rem;border:1px solid #c3c4c7;border-radius:6px;background:#fff;text-decoration:none}.dzn-config-sections a.is-active{border-color:#1e7b70;box-shadow:inset 0 -3px #1e7b70}.dzn-config-sections a span{font-size:.78rem;opacity:.8}.dzn-config-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:1rem 1.2rem;margin:1rem 0}.dzn-config-field{border-bottom:1px solid #f0f0f1;padding:.8rem 0}.dzn-config-field label{display:flex;flex-direction:column;gap:.35rem}.dzn-config-field input[type=text],.dzn-config-field input[type=email],.dzn-config-field input[type=url],.dzn-config-field input[type=number],.dzn-config-field textarea,.dzn-config-field select{max-width:760px;width:100%}.dzn-config-meta{color:#646970;font-size:.8rem;margin:.25rem 0 0}.dzn-config-badge{background:#fcf0e3;color:#8a4b08;padding:.1rem .4rem;border-radius:4px;font-size:.78rem}.dzn-config-actions{margin-top:1rem;display:flex;flex-wrap:wrap;gap:.6rem;align-items:center}.dzn-config-edit-form label{display:flex;flex-direction:column;gap:.3rem;margin:.7rem 0;max-width:780px}.dzn-config-announcement-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:.7rem;border:1px solid #e2e4e7;padding:.8rem;border-radius:6px;margin-bottom:.8rem}.dzn-admin-compact .dzn-admin-shell__tabs{gap:.25rem}.dzn-admin-compact .dzn-admin-shell__subtab{padding-top:.25rem;padding-bottom:.25rem}@media(max-width:782px){.dzn-config-sections a{flex:1 1 45%}}.dzn-config-email-preview{max-width:820px}</style>';
    }
}
