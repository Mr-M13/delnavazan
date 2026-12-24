<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Core\Application\NotificationSupport;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationEventRegistry;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleCutoverService;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleDeliveryRepository;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleEngine;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleRepository;
use Delnavazan\Platform\Integrations\Notifications\Rules\NotificationRuleSeedService;

/**
 * Notification rule engine — admin surface.
 *
 * Three new tabs on the existing Notifications page: Rule builder (create/configure/activate/test
 * notification rules), Event registry (the read-only event contract catalogue) and Delivery logs
 * (durable delivery + suppression evidence). Every mutation is a POST/redirect/GET with the same
 * nonce + per-user flash pattern as the rest of the workspace; every read is escaped. Rules are
 * validated server-side by NotificationRuleEngine::validateRuleConfig before anything is stored.
 */
final class NotificationRuleAdminController {
    public const PAGE = NotificationManagementController::PAGE;
    public const CAP_WRITE = 'dzn_manage_notification_rules';
    public const CAP_VIEW = 'dzn_view_notification_authority';
    private const FLASH = 'dzn_notification_flash_';
    private const DRY_RUN_FLASH = 'dzn_rule_dry_run_';

    public static function register(): void {
        add_action('admin_post_dzn_rule_save', array(__CLASS__, 'saveRule'));
        add_action('admin_post_dzn_rule_state', array(__CLASS__, 'setRuleState'));
        add_action('admin_post_dzn_rule_rollback', array(__CLASS__, 'rollbackRule'));
        add_action('admin_post_dzn_rule_test', array(__CLASS__, 'testRule'));
        add_action('admin_post_dzn_rule_cutover', array(__CLASS__, 'setCutover'));
        add_action('admin_post_dzn_rule_seed', array(__CLASS__, 'seedParity'));
        add_action('admin_post_dzn_rule_dry_run', array(__CLASS__, 'runDryRun'));
    }

    public static function render(string $tab): void {
        if ($tab === 'rule-builder') {
            self::renderRules();
        } elseif ($tab === 'registry') {
            self::renderRegistry();
        } elseif ($tab === 'logs') {
            self::renderLogs();
        }
    }

    // ------------------------------------------------------------------ navigation

    public static function renderNav(string $active): void {
        echo '<nav class="nav-tab-wrapper">';
        $tabs = array(
            'events' => 'Event catalogue',
            'rule-builder' => 'Rule builder',
            'registry' => 'Event registry',
            'logs' => 'Delivery logs',
        );
        foreach ($tabs as $slug => $label) {
            if ($slug !== 'events' && !self::canView()) continue;
            $classes = 'nav-tab' . ($active === $slug ? ' nav-tab-active' : '');
            echo '<a class="' . esc_attr($classes) . '" href="' . esc_url(self::url(array('tab' => $slug))) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    private static function url(array $args): string {
        return admin_url('admin.php?' . http_build_query(array_merge(array('page' => self::PAGE), $args)));
    }

    private static function canView(): bool {
        return current_user_can('manage_options') || current_user_can(self::CAP_WRITE) || current_user_can(self::CAP_VIEW);
    }

    private static function canWrite(): bool {
        return current_user_can('manage_options') || current_user_can(self::CAP_WRITE);
    }

    private static function authorizeView(): void {
        if (!self::canView()) wp_die('Forbidden', 403);
    }

    private static function authorizeWrite(): void {
        if (!self::canWrite()) wp_die('Forbidden', 403);
    }

    private static function flash(string $type, string $message): void {
        set_transient(self::FLASH . get_current_user_id(), array('type' => $type, 'message' => $message), 120);
    }

    private static function redirectBack(string $tab, array $extra = array(), string $anchor = ''): never {
        wp_safe_redirect(self::url(array_merge(array('tab' => $tab), $extra)) . $anchor);
        exit;
    }

    // ------------------------------------------------------------------ rules list + cutover + seed

    private static function renderRules(): void {
        self::authorizeView();
        $repo = new NotificationRuleRepository();
        $deliveries = new NotificationRuleDeliveryRepository();
        $ruleId = isset($_GET['rule']) ? (int) $_GET['rule'] : 0;
        $newEvent = '';
        if ($ruleId <= 0 && isset($_GET['new'])) {
            $newEvent = self::registryEventKey($_GET['new']);
        }
        echo '<div class="dzn-notif-panel">';
        if ($ruleId > 0 || $newEvent !== '') {
            self::renderBuilder($ruleId, $newEvent);
            echo '</div>';
            return;
        }

        echo '<div class="dzn-notif-actions" style="margin-block-end:14px">';
        echo '<a class="button button-primary" href="' . esc_url(self::url(array('tab' => 'rule-builder', 'new' => NotificationEventRegistry::keys()[0]))) . '">New rule</a>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-notif-inline-form">';
        wp_nonce_field('dzn_rule_seed');
        echo '<input type="hidden" name="action" value="dzn_rule_seed">';
        if (self::canWrite()) echo '<button type="submit" class="button">Prepare parity rules</button>';
        echo '</form>';
        echo '</div>';

        self::renderCutoverPanel();

        echo '<h2>Configured rules</h2>';
        $definitions = $repo->definitions();
        if ($definitions === array()) {
            echo '<div class="dzn-empty-state"><p>No rules yet. Create one from the Rule builder, or prepare the parity rules for the existing notification catalogue.</p></div>';
        }
        foreach ($definitions as $row) {
            $contract = NotificationEventRegistry::contract((string) $row->event_key);
            $label = $contract === null ? (string) $row->event_key : (string) $contract['label'];
            $pending = $deliveries->pendingForRule((int) $row->id, 1000);
            $versions = $repo->versionsFor((int) $row->id);
            echo '<div class="dzn-notif-cardrow" id="rule-' . esc_attr((int) $row->id) . '">';
            echo '<div class="dzn-notif-cardhead"><div><strong>' . esc_html((string) $row->name) . '</strong>';
            echo '<div class="dzn-notif-meta"><code>' . esc_html((string) $row->reference_code) . '</code> · ' . esc_html((string) $row->event_key) . ' — ' . esc_html($label) . '</div>';
            echo '<div class="dzn-notif-meta">' . esc_html((string) $row->category) . ' · ' . esc_html(count($versions)) . ' version(s) · ' . esc_html(count($pending)) . ' pending delivery(ies)</div></div>';
            $stateClass = (string) $row->state === 'active' ? 'is-ok' : ((string) $row->state === 'draft' ? 'is-warn' : 'is-locked');
            echo '<span class="dzn-badge ' . esc_attr($stateClass) . '">' . esc_html((string) $row->state) . '</span></div>';
            echo '<div class="dzn-notif-cardrow-actions">';
            echo '<a class="button button-small" href="' . esc_url(self::url(array('tab' => 'rule-builder', 'rule' => (int) $row->id))) . '">Open builder</a>';
            if (self::canWrite()) {
                if ((string) $row->state === 'active') {
                    self::stateButton((int) $row->id, 'inactive', 'Pause');
                } else {
                    self::stateButton((int) $row->id, 'active', 'Activate');
                    self::stateButton((int) $row->id, 'draft', 'Mark draft');
                }
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-notif-inline-form" onsubmit="return confirm(\'Send a test delivery to your own academy contacts?\')">';
                wp_nonce_field('dzn_rule_test');
                echo '<input type="hidden" name="action" value="dzn_rule_test"><input type="hidden" name="rule_id" value="' . esc_attr((int) $row->id) . '">';
                echo '<button type="submit" class="button button-small">Test delivery</button></form>';
            }
            echo '</div></div>';
        }
        echo '</div>';
    }

    private static function stateButton(int $ruleId, string $state, string $label): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-notif-inline-form">';
        wp_nonce_field('dzn_rule_state');
        echo '<input type="hidden" name="action" value="dzn_rule_state"><input type="hidden" name="rule_id" value="' . esc_attr($ruleId) . '"><input type="hidden" name="state" value="' . esc_attr($state) . '">';
        echo '<button type="submit" class="button button-small">' . esc_html($label) . '</button></form>';
    }

    private static function renderCutoverPanel(): void {
        echo '<h2>Delivery authority (cutover)</h2>';
        echo '<p class="dzn-notif-meta">While a legacy producer still owns an event, the rule engine never dispatches for it, so nothing is delivered twice. Cutover can only be enabled for an event with a rule-engine publisher and at least one active rule; events without a publisher stay on legacy authority. Returning to legacy is always allowed.</p>';
        echo '<table class="widefat striped dzn-notif-table" style="max-width:100%"><thead><tr><th>Event</th><th>Coverage / authority</th><th style="width:250px">Action</th></tr></thead><tbody>';
        $activeByEvent = array();
        foreach ((new NotificationRuleRepository())->activeDefinitions() as $definition) {
            $key = (string) $definition->event_key;
            $activeByEvent[$key] = (int) ($activeByEvent[$key] ?? 0) + 1;
        }
        $map = NotificationRuleCutoverService::map();
        foreach (NotificationEventRegistry::keys() as $eventKey) {
            $owns = NotificationRuleCutoverService::engineOwns($eventKey);
            $publisher = NotificationRuleCutoverService::hasPublisher($eventKey);
            $guarded = NotificationRuleCutoverService::hasLegacyGuard($eventKey);
            $activeRules = (int) ($activeByEvent[$eventKey] ?? 0);
            $rawFlag = !empty($map[$eventKey]);
            $label = NotificationEventRegistry::label($eventKey);
            echo '<tr><td><code>' . esc_html($eventKey) . '</code><br><span class="dzn-notif-meta">' . esc_html($label) . '</span></td>';
            echo '<td><span class="dzn-badge ' . ($owns ? 'is-ok' : ($publisher ? 'is-locked' : 'is-warn')) . '">' . ($owns ? 'Rule engine' : 'Legacy producer') . '</span>';
            echo '<div class="dzn-notif-meta">'
                . ($publisher ? 'Rule publisher: ready' : 'Rule publisher: missing — cutover disabled')
                . ' · ' . ($guarded ? 'Legacy producer: guarded' : 'Legacy producer: not guarded')
                . ' · ' . $activeRules . ' active rule(s)'
                . ($rawFlag && !$owns ? ' · stale engine flag ignored' : '')
                . '</div></td><td>';
            if (self::canWrite()) {
                if ($owns || $rawFlag) {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-notif-inline-form">';
                    wp_nonce_field('dzn_rule_cutover');
                    echo '<input type="hidden" name="action" value="dzn_rule_cutover"><input type="hidden" name="event_key" value="' . esc_attr($eventKey) . '">';
                    echo '<input type="hidden" name="enabled" value="0">';
                    echo '<input type="text" name="note" maxlength="300" placeholder="Reason (recorded in the audit log)" style="min-width:160px">';
                    echo '<button type="submit" class="button button-small">' . ($owns ? 'Return to legacy' : 'Clear stale flag') . '</button></form>';
                } elseif ($publisher && $activeRules > 0) {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-notif-inline-form">';
                    wp_nonce_field('dzn_rule_cutover');
                    echo '<input type="hidden" name="action" value="dzn_rule_cutover"><input type="hidden" name="event_key" value="' . esc_attr($eventKey) . '">';
                    echo '<input type="hidden" name="enabled" value="1">';
                    echo '<input type="text" name="note" maxlength="300" placeholder="Reason (recorded in the audit log)" style="min-width:160px">';
                    echo '<button type="submit" class="button button-small">Cut over to engine</button></form>';
                } elseif (!$publisher) {
                    echo '<span class="dzn-notif-meta">Cutover unavailable — no rule publisher</span>';
                } else {
                    echo '<span class="dzn-notif-meta">Activate a rule before cutover</span>';
                }
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    // ------------------------------------------------------------------ builder

    private static function renderBuilder(int $ruleId, string $newEvent): void {
        $repo = new NotificationRuleRepository();
        $engine = new NotificationRuleEngine();
        $definition = null;
        $versions = array();
        $eventKey = $newEvent;
        $active = array();
        if ($ruleId > 0) {
            $definition = $repo->definition($ruleId);
            if ($definition === null) {
                echo '<div class="notice notice-error inline"><p>Rule not found.</p></div><p><a class="button" href="' . esc_url(self::url(array('tab' => 'rule-builder'))) . '">Back to rules</a></p>';
                echo '</div>';
                return;
            }
            $eventKey = (string) $definition->event_key;
            $versions = $repo->versionsFor($ruleId);
            $activeVersion = (int) $definition->active_version_id > 0 ? $repo->version((int) $definition->active_version_id) : null;
            if ($activeVersion !== null) {
                $active = array(
                    'condition_tree' => self::decodeJson((string) $activeVersion->condition_tree, array()),
                    'recipients' => self::decodeJson((string) $activeVersion->recipient_config, array())['recipients'] ?? array(),
                    'channels' => self::decodeJson((string) $activeVersion->channel_config, array())['channels'] ?? array(),
                    'schedule' => self::decodeJson((string) $activeVersion->schedule_config, array()),
                    'copy_overrides' => self::decodeJson((string) $activeVersion->copy_overrides, array()),
                    'retry_policy' => self::decodeJson((string) $activeVersion->retry_policy, array()),
                );
            }
        }
        $contract = NotificationEventRegistry::contract($eventKey);
        if ($contract === null) {
            echo '<div class="notice notice-error inline"><p>Event not found in the registry.</p></div>';
            echo '</div>';
            return;
        }
        $isCreate = $ruleId <= 0;
        $name = $isCreate ? '' : (string) $definition->name;
        $category = $isCreate ? '' : (string) $definition->category;
        $state = $isCreate ? 'draft' : (string) $definition->state;
        $recipients = $isCreate ? $contract['recipients'] : $active['recipients'];
        $channels = $isCreate ? array_values(array_filter($contract['channels'], fn($c) => $c !== 'whatsapp' || MetaWhatsAppTemplateRegistry::allowlisted($eventKey))) : $active['channels'];
        $schedule = $isCreate ? array('mode' => 'immediate') : $active['schedule'];
        $conditionTree = $isCreate ? array() : $active['condition_tree'];
        $copyOverrides = $isCreate ? array() : $active['copy_overrides'];
        $retryPolicy = $isCreate ? array() : $active['retry_policy'];
        if ($isCreate && $eventKey !== '') {
            $schedule = NotificationRuleSeedService::legacySchedule($eventKey);
        }

        $fieldsJson = wp_json_encode($contract['condition_fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $variables = $contract['variables'];
        $locales = array('fa-IR', 'en');

        echo '<h2>' . ($isCreate ? 'New rule' : 'Rule builder') . '</h2>';
        echo '<p class="dzn-notif-meta">' . ($isCreate ? 'Event: <code>' . esc_html($eventKey) . '</code> — ' . esc_html($contract['label']) : 'Editing <code>' . esc_html((string) $definition->reference_code) . '</code> · <code>' . esc_html($eventKey) . '</code> — ' . esc_html($contract['label']) . ' (event is immutable; change it by creating a new rule)') . '</p>';

        self::renderDryRunResult($eventKey);
        self::renderValidationErrors();

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-rule-builder-form">';
        wp_nonce_field('dzn_rule_save');
        echo '<input type="hidden" name="action" value="dzn_rule_save"><input type="hidden" name="rule_id" value="' . esc_attr($ruleId) . '">';
        if ($isCreate) echo '<input type="hidden" name="event_key" value="' . esc_attr($eventKey) . '">';
        echo '<table class="form-table" role="presentation"><tbody>';
        echo '<tr><th scope="row"><label for="rule_name">Name</label></th><td><input class="regular-text" type="text" id="rule_name" name="rule_name" value="' . esc_attr($name) . '" required minlength="3" maxlength="120"></td></tr>';
        echo '<tr><th scope="row"><label for="rule_category">Category</label></th><td><input class="regular-text" type="text" id="rule_category" name="rule_category" value="' . esc_attr($category) . '" required minlength="2" maxlength="60"></td></tr>';
        echo '<tr><th scope="row"><label for="rule_state">State</label></th><td><select id="rule_state" name="rule_state">';
        foreach (array('draft' => 'Draft — stored, never dispatches', 'active' => 'Active — dispatches (subject to cutover)', 'inactive' => 'Inactive — paused') as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($state, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></td></tr>';

        echo '<tr><th scope="row">Recipients</th><td><fieldset>';
        foreach ($contract['recipients'] as $recipientKind) {
            $checked = in_array($recipientKind, (array) $recipients, true);
            echo '<label style="display:inline-block;margin-inline-end:14px"><input type="checkbox" name="recipients[]" value="' . esc_attr($recipientKind) . '"' . checked($checked, true, false) . '> ' . esc_html(ucfirst($recipientKind)) . '</label>';
        }
        echo '</fieldset><p class="description">The event contract offers exactly these recipient kinds; the engine resolves each one from the event payload, never from form input.</p></td></tr>';

        echo '<tr><th scope="row">Channels</th><td><fieldset>';
        foreach ($contract['channels'] as $channel) {
            $whatsappBlocked = $channel === 'whatsapp' && !MetaWhatsAppTemplateRegistry::allowlisted($eventKey);
            $checked = in_array($channel, (array) $channels, true);
            echo '<label style="display:inline-block;margin-inline-end:14px"><input type="checkbox" name="channels[]" value="' . esc_attr($channel) . '"' . checked($checked, true, false) . disabled($whatsappBlocked, true, false) . '> ' . esc_html($channel);
            if ($whatsappBlocked) echo ' <span class="description">(no approved Meta template for this event)</span>';
            echo '</label>';
        }
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row">Schedule</th><td><fieldset style="border:1px solid #dcdcde;border-radius:6px;padding:12px">';
        echo '<select name="schedule_mode" id="schedule_mode">';
        foreach (array('immediate' => 'Immediate', 'delayed' => 'Delayed (fixed seconds)', 'reference' => 'Relative to a timestamp fact') as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected((string) ($schedule['mode'] ?? 'immediate'), $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select> ';
        echo '<label id="schedule_seconds_row">after <input type="number" min="0" max="31622400" step="1" name="schedule_seconds" value="' . esc_attr((string) ($schedule['seconds'] ?? '')) . '" style="width:110px"> seconds</label>';
        echo '<label id="schedule_reference_row" hidden>at <select name="schedule_reference_field">';
        foreach ($contract['reference_fields'] as $field) {
            echo '<option value="' . esc_attr($field) . '"' . selected((string) ($schedule['reference_field'] ?? ''), $field, false) . '>' . esc_html($field) . '</option>';
        }
        echo '</select> offset <input type="number" name="schedule_offset_seconds" value="' . esc_attr((string) ($schedule['offset_seconds'] ?? '0')) . '" style="width:110px"> seconds (negative = before)</label>';
        $quiet = (array) ($schedule['quiet_hours'] ?? array());
        echo '<div style="margin-top:10px"><label><input type="checkbox" id="quiet_enabled" name="quiet_enabled" value="1"' . checked(!empty($quiet['enabled']), true, false) . '> Respect quiet hours</label> ';
        echo '<label>from <input type="time" name="quiet_start" value="' . esc_attr((string) ($quiet['start'] ?? '22:00')) . '"> to <input type="time" name="quiet_end" value="' . esc_attr((string) ($quiet['end'] ?? '08:00')) . '"> (recipient local time)</label></div>';
        echo '</fieldset></td></tr>';

        echo '<tr><th scope="row">Conditions</th><td>';
        echo '<div id="dzn-rule-conditions" data-fields="' . esc_attr($fieldsJson) . '"></div>';
        echo '<input type="hidden" name="condition_tree" id="condition_tree" value="' . esc_attr(wp_json_encode($conditionTree, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '">';
        echo '<textarea name="condition_tree_text" id="condition_tree_text" class="large-text code" rows="4" placeholder=\'{"op":"all","conditions":[{"field":"payment_state","operator":"eq","value":"pending"}]}\' style="direction:ltr">' . esc_textarea(wp_json_encode($conditionTree, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</textarea>';
        echo '<p class="description">Conditions are evaluated against the typed facts of the event payload, and again right before delivery. Empty means "always". The JSON tree must use the operators shown in the builder; anything unknown fails closed.</p></td></tr>';

        echo '<tr><th scope="row">Channel templates</th><td>';
        foreach ($locales as $locale) {
            echo '<h4 style="margin:10px 0 6px">' . esc_html($locale) . '</h4>';
            foreach ($contract['channels'] as $channel) {
                if ($channel === 'website') continue; // website inbox renders the catalogue copy; overrides apply to outbound channels
                $existing = (array) ($copyOverrides[$channel][$locale] ?? array());
                echo '<div style="margin-block-end:10px"><strong>' . esc_html($channel) . '</strong> <span class="dzn-notif-meta">(empty = catalogue default)</span><br>';
                if ($channel === 'email') {
                    echo '<input class="large-text" type="text" name="copy[' . esc_attr($channel) . '][' . esc_attr($locale) . '][subject]" placeholder="Subject" value="' . esc_attr((string) ($existing['subject'] ?? '')) . '" maxlength="180">';
                }
                echo '<textarea class="large-text dzn-rule-copy" rows="3" name="copy[' . esc_attr($channel) . '][' . esc_attr($locale) . '][body]" placeholder="Body (placeholders {{like_this}})">' . esc_textarea((string) ($existing['body'] ?? '')) . '</textarea></div>';
            }
        }
        if (!empty($variables)) {
            echo '<p class="description">Available variables: ';
            foreach ($variables as $variable) {
                echo '<button type="button" class="dzn-rule-var-chip" data-var="' . esc_attr($variable) . '">{{' . esc_html($variable) . '}}</button> ';
            }
            echo '</p>';
        }
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="retry_policy">Retry policy (JSON)</label></th><td>';
        echo '<textarea id="retry_policy" name="retry_policy" class="large-text code" rows="3" style="direction:ltr" placeholder="Leave empty for the default policy">' . esc_textarea(wp_json_encode($retryPolicy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</textarea>';
        echo '<p class="description">Defaults: 3 attempts, 120s initial backoff, ×3 multiplier, 3600s cap, 10% jitter. A version may only narrow this policy; it can never widen it.</p></td></tr>';
        echo '</tbody></table>';
        echo '<p class="submit"><button type="submit" class="button button-primary">' . ($isCreate ? 'Create rule' : 'Save new version') . '</button> <a class="button" href="' . esc_url(self::url(array('tab' => 'rule-builder'))) . '">Cancel</a></p>';
        echo '<p class="dzn-notif-meta">Saving creates an immutable version. The previous version stays available for rollback, and every configuration change is written to the platform audit log.</p>';
        echo '</form>';

        // Dry-run form.
        echo '<div style="border:1px solid #dcdcde;border-radius:6px;padding:14px;margin-block:18px"><h3>Dry-run simulation</h3>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('dzn_rule_dry_run');
        echo '<input type="hidden" name="action" value="dzn_rule_dry_run"><input type="hidden" name="event_key" value="' . esc_attr($eventKey) . '">';
        echo '<textarea class="large-text code" name="sample_facts" rows="4" style="direction:ltr" placeholder=\'{"student_id":1,"payment_state":"pending"}\'>' . esc_textarea(wp_json_encode(array_intersect_key(self::previewFacts($eventKey), array_flip(array_keys($contract['condition_fields']))), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . '</textarea>';
        echo '<p class="description">Simulates the unsaved builder configuration against sample facts (nothing is stored or sent).</p>';
        echo '<p><button type="submit" class="button">Run dry-run</button></p></form></div>';

        if ($ruleId > 0) {
            self::renderVersionHistory($repo, $engine, $ruleId, (int) $definition->active_version_id);
        }
        echo '</div>';
        self::renderBuilderScript();
    }

    private static function previewFacts(string $eventKey): array {
        $contract = NotificationEventRegistry::contract($eventKey);
        $facts = array();
        foreach (array_keys((array) $contract['condition_fields']) as $field) $facts[$field] = '';
        return $facts;
    }

    private static function renderVersionHistory(NotificationRuleRepository $repo, NotificationRuleEngine $engine, int $ruleId, int $activeVersionId): void {
        echo '<h3>Version history</h3><table class="widefat striped dzn-notif-table" style="max-width:100%"><thead><tr><th>Version</th><th>State</th><th>Created</th><th>By</th><th>Actions</th></tr></thead><tbody>';
        foreach ($repo->versionsFor($ruleId) as $version) {
            $isActive = (int) $version->id === $activeVersionId;
            echo '<tr><td>v' . esc_html((string) $version->version_number) . '</td>';
            echo '<td><span class="dzn-badge ' . ($isActive ? 'is-ok' : '') . '">' . esc_html((string) $version->state) . '</span></td>';
            echo '<td>' . esc_html((string) $version->created_at) . '</td><td>' . esc_html((string) $version->created_by) . '</td><td>';
            if (!$isActive && self::canWrite() && (string) $version->state === 'superseded') {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-notif-inline-form" onsubmit="return confirm(\'Roll this rule back to v' . esc_js((string) $version->version_number) . '?\')">';
                wp_nonce_field('dzn_rule_rollback');
                echo '<input type="hidden" name="action" value="dzn_rule_rollback"><input type="hidden" name="rule_id" value="' . esc_attr($ruleId) . '"><input type="hidden" name="version_id" value="' . esc_attr((int) $version->id) . '">';
                echo '<button type="submit" class="button button-small">Roll back to v' . esc_html((string) $version->version_number) . '</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        if (self::canWrite()) {
            echo '<div class="dzn-notif-actions" style="margin-block:14px">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-notif-inline-form" onsubmit="return confirm(\'Send a test delivery to your own academy contacts?\')">';
            wp_nonce_field('dzn_rule_test');
            echo '<input type="hidden" name="action" value="dzn_rule_test"><input type="hidden" name="rule_id" value="' . esc_attr($ruleId) . '">';
            echo '<button type="submit" class="button">Send test delivery</button></form>';
            echo '<span class="dzn-notif-meta">Test deliveries go to the academy\'s own administrator contacts only (admin email / admin WhatsApp number).</span>';
            echo '</div>';
        }
    }

    private static function renderDryRunResult(string $eventKey): void {
        $key = self::DRY_RUN_FLASH . get_current_user_id();
        $result = get_transient($key);
        if (!is_array($result) || ($result['event_key'] ?? '') !== $eventKey) return;
        delete_transient($key);
        echo '<div class="notice notice-info inline"><p><strong>Dry-run for ' . esc_html($eventKey) . '</strong></p><ul style="list-style:disc;padding-inline-start:20px">';
        if (($result['conditions_match'] ?? false) === false) {
            echo '<li>Conditions did <strong>not</strong> match the sample facts: ' . esc_html(implode('; ', (array) ($result['failures'] ?? array()))) . '</li>';
        } else {
            echo '<li>Conditions matched.</li>';
        }
        foreach ((array) ($result['recipients'] ?? array()) as $recipient) {
            if (!empty($recipient['error'])) echo '<li>' . esc_html($recipient['recipient_kind']) . ': <span style="color:#8a1f1f">' . esc_html($recipient['error']) . '</span></li>';
            else echo '<li>' . esc_html($recipient['recipient_kind']) . ': scheduled for ' . esc_html((string) $recipient['scheduled_for']) . '</li>';
        }
        echo '</ul></div>';
    }

    private static function renderValidationErrors(): void {
        $key = self::DRY_RUN_FLASH . get_current_user_id();
        $result = get_transient($key);
        if (!is_array($result) || empty($result['errors']) || ($result['event_key'] ?? '') === '') return;
        echo '<div class="notice notice-error inline"><ul style="list-style:disc;padding-inline-start:20px">';
        foreach ((array) $result['errors'] as $error) echo '<li>' . esc_html((string) $error) . '</li>';
        echo '</ul></div>';
    }

    private static function renderBuilderScript(): void {
        $fieldsJson = '';
        // The script reads its config from the data-fields attribute on the conditions container.
        echo <<<'HTML'
<script>
(function(){
  var box=document.getElementById("dzn-rule-conditions");
  if(!box)return;
  var fields={};try{fields=JSON.parse(box.dataset.fields||"{}");}catch(e){}
  var treeInput=document.getElementById("condition_tree");
  var treeText=document.getElementById("condition_tree_text");
  var OP_LABELS={eq:"=",neq:"!=",in:"in",not_in:"not in",gt:">",gte:">=",lt:"<",lte:"<=",between:"between",exists:"exists",not_exists:"missing"};
  function operatorsFor(type){
    var ops=["exists","not_exists"];
    if(type==="number")ops=ops.concat(["eq","neq","gt","gte","lt","lte","between"]);
    else if(type==="boolean")ops=ops.concat(["eq","neq"]);
    else if(type==="instant")ops=ops.concat(["eq","neq","gt","gte","lt","lte"]);
    else ops=ops.concat(["eq","neq","in","not_in"]);
    return ops;
  }
  function parse(){try{return JSON.parse(treeText.value||"{}");}catch(e){return {op:"all",conditions:[]};}}
  function fieldType(name){var f=fields[name];return f&&f.type?f.type:"string";}
  function sync(){
    var t=parse();var out=JSON.stringify(t);
    treeInput.value=out;
  }
  function refresh(){
    var t=parse();
    var rows=box.querySelectorAll(".dzn-cond-row");rows.forEach(function(r){r.remove();});
    var anyOp=box.querySelector(".dzn-cond-op");
    if(anyOp)anyOp.value=t.op||"all";
    (t.conditions||[]).forEach(function(c){addRow(c);});
    sync();
  }
  function addRow(c){
    c=c||{field:"",operator:"eq",value:""};
    var row=document.createElement("div");
    row.className="dzn-cond-row";
    var fsel=document.createElement("select");
    Object.keys(fields).forEach(function(name){var o=document.createElement("option");o.value=name;o.textContent=name;if(c.field===name)o.selected=true;fsel.appendChild(o);});
    var osel=document.createElement("select");
    operatorsFor(fieldType(c.field||Object.keys(fields)[0]||"")).forEach(function(op){var o=document.createElement("option");o.value=op;o.textContent=OP_LABELS[op]||op;if(c.operator===op)o.selected=true;osel.appendChild(o);});
    var vin=document.createElement("input");vin.type="text";vin.placeholder="value (comma-separated for in/not in)";
    if(c.field&&fieldType(c.field)==="number"){vin.type="number";vin.step="any";}
    if(c.field&&fieldType(c.field)==="boolean"){vin=document.createElement("select");["true","false"].forEach(function(v){var o=document.createElement("option");o.value=v;o.textContent=v;if(String(c.value)===v)o.selected=true;vin.appendChild(o);});}
    vin.value=Array.isArray(c.value)?c.value.join(","):(c.value==null?"":c.value);
    var rm=document.createElement("button");rm.type="button";rm.className="button button-small";rm.textContent="×";
    rm.addEventListener("click",function(){row.remove();save();});
    fsel.addEventListener("change",function(){rebuildOps(row,osel,fsel.value);save();});
    osel.addEventListener("change",save);
    vin.addEventListener("input",save);
    row.append(fsel,osel,vin,rm);
    box.appendChild(row);
  }
  function rebuildOps(row,osel,field){osel.innerHTML="";operatorsFor(fieldType(field)).forEach(function(op){var o=document.createElement("option");o.value=op;o.textContent=OP_LABELS[op]||op;osel.appendChild(o);});}
  function save(){
    var t={op:box.querySelector(".dzn-cond-op")?box.querySelector(".dzn-cond-op").value:"all",conditions:[]};
    box.querySelectorAll(".dzn-cond-row").forEach(function(row){
      var sels=row.querySelectorAll("select");var inp=row.querySelector("input");
      var field=sels[0].value,op=sels[1].value,value;
      if(fieldType(field)==="boolean")value=sels[2].value;
      else if(op==="in"||op==="not_in")value=inp.value.split(",").map(function(v){return v.trim();}).filter(Boolean);
      else if(op==="between")value=inp.value.split(",").map(function(v){return Number(v.trim());}).filter(function(v){return !isNaN(v);});
      else if(fieldType(field)==="number")value=Number(inp.value);
      else value=inp.value;
      t.conditions.push({field:field,operator:op,value:value});
    });
    treeText.value=JSON.stringify(t);sync();
  }
  var opRow=document.createElement("div");
  opRow.innerHTML='<label>Match <select class="dzn-cond-op"><option value="all">all</option><option value="any">any</option></select> of these conditions</label> <button type="button" class="button button-small" id="dzn-cond-add">Add condition</button>';
  box.parentNode.insertBefore(opRow,box);
  var addBtn=document.getElementById("dzn-cond-add");
  addBtn.addEventListener("click",function(){addRow();save();});
  treeText.addEventListener("input",refresh);
  var existing=parse();if(existing.conditions&&existing.conditions.length){existing.conditions.forEach(function(c){addRow(c);});}else if(treeInput.value){try{var fromInput=JSON.parse(treeInput.value);existing=fromInput;}catch(e){}}
  var opSel=box.parentNode.querySelector(".dzn-cond-op");if(opSel)opSel.value=existing.op||"all";
  refresh();
  var mode=document.getElementById("schedule_mode");
  if(mode){function updateSchedule(){var m=mode.value;document.getElementById("schedule_seconds_row").hidden=m!=="delayed";document.getElementById("schedule_reference_row").hidden=m!=="reference";}mode.addEventListener("change",updateSchedule);updateSchedule();}
  document.querySelectorAll(".dzn-rule-var-chip").forEach(function(chip){
    chip.addEventListener("click",function(){
      var ta=document.activeElement&&document.activeElement.classList.contains("dzn-rule-copy")?document.activeElement:box.closest("form").querySelector(".dzn-rule-copy");
      if(!ta)return;
      var v="{{"+chip.dataset.var+"}}";
      var s=ta.selectionStart!=null?ta.selectionStart:ta.value.length;
      ta.value=ta.value.slice(0,s)+v+ta.value.slice(ta.selectionEnd!=null?ta.selectionEnd:s);
      ta.focus();
    });
  });
})();
</script>
HTML;
    }

    // ------------------------------------------------------------------ registry

    private static function renderRegistry(): void {
        self::authorizeView();
        echo '<div class="dzn-notif-panel"><h2>Event registry</h2>';
        echo '<p class="dzn-notif-meta">Every event the rule engine understands: its stable key, contract facts (typed condition fields), recipient kinds, channels and copy variables. Facts marked <code>instant</code> are valid reference timestamps for relative scheduling.</p>';
        foreach (NotificationEventRegistry::events() as $eventKey => $contract) {
            echo '<div class="dzn-notif-cardrow" id="event-' . esc_attr($eventKey) . '">';
            echo '<div class="dzn-notif-cardhead"><div><strong><code>' . esc_html($eventKey) . '</code></strong> — ' . esc_html((string) $contract['label']) . '';
            echo '<div class="dzn-notif-meta">' . esc_html((string) $contract['category']) . ' · audience ' . esc_html((string) $contract['audience']) . ' · ' . ($contract['has_copy'] ? 'catalogue copy available' : 'lifecycle event (needs rule copy)') . '</div></div>';
            echo '<span class="dzn-badge ' . ($contract['mandatory'] ? 'is-warn' : '') . '">' . ($contract['mandatory'] ? 'mandatory' : 'optional') . '</span></div>';
            echo '<div class="dzn-notif-meta">Recipients: ' . esc_html(implode(', ', $contract['recipients'])) . ' · Channels: ' . esc_html(implode(', ', $contract['channels'])) . '</div>';
            echo '<details><summary class="dzn-notif-meta">Condition fields &amp; variables</summary>';
            echo '<table class="widefat striped dzn-notif-table"><thead><tr><th>Field</th><th>Type</th></tr></thead><tbody>';
            foreach ((array) $contract['condition_fields'] as $field => $spec) {
                $type = (string) ($spec['type'] ?? 'string');
                $ref = in_array($field, (array) $contract['reference_fields'], true) ? ' · instant (reference)' : '';
                echo '<tr><td><code>' . esc_html($field) . '</code></td><td>' . esc_html($type) . esc_html($ref) . '</td></tr>';
            }
            echo '</tbody></table>';
            if (!empty($contract['variables'])) {
                echo '<p class="dzn-notif-meta">Copy variables: ' . esc_html(implode(', ', $contract['variables'])) . '</p>';
            }
            if (!empty($contract['purpose'])) echo '<p class="dzn-notif-meta">' . esc_html((string) $contract['purpose']) . '</p>';
            echo '</details></div>';
        }
        echo '</div>';
    }

    // ------------------------------------------------------------------ logs

    private static function renderLogs(): void {
        self::authorizeView();
        $deliveries = new NotificationRuleDeliveryRepository();
        echo '<div class="dzn-notif-panel"><h2>Delivery logs</h2>';
        echo '<p class="dzn-notif-meta">Durable, redacted delivery evidence: inbound events, scheduled deliveries, outcomes and suppression reasons. Provider credentials and payload envelopes never appear here.</p>';
        echo '<h3>Recent events</h3>';
        echo '<table class="widefat striped dzn-notif-table"><thead><tr><th>Id</th><th>Event</th><th>Subject</th><th>State</th><th>Observed</th><th>Processed</th></tr></thead><tbody>';
        foreach ($deliveries->recentEvents(100) as $row) {
            echo '<tr><td>' . esc_html((string) $row->id) . '</td><td><code>' . esc_html((string) $row->event_key) . '</code></td><td>' . esc_html((string) $row->subject_kind . ':' . (string) $row->subject_id) . '</td>';
            echo '<td><span class="dzn-badge">' . esc_html((string) $row->state) . '</span></td><td>' . esc_html((string) $row->observed_at) . '</td><td>' . esc_html((string) ($row->processed_at ?? '—')) . '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<h3>Recent deliveries</h3>';
        echo '<table class="widefat striped dzn-notif-table"><thead><tr><th>Id</th><th>Event</th><th>Recipient</th><th>Scheduled</th><th>State</th><th>Attempts</th><th>Next attempt</th><th>Last error</th></tr></thead><tbody>';
        foreach ($deliveries->recentDeliveries(100) as $row) {
            echo '<tr><td>' . esc_html((string) $row->id) . '</td><td><code>' . esc_html((string) $row->event_key) . '</code></td><td>' . esc_html((string) $row->recipient_kind . ':' . (string) $row->recipient_id) . '</td>';
            echo '<td>' . esc_html((string) $row->scheduled_for) . '</td><td><span class="dzn-badge">' . esc_html((string) $row->state) . '</span></td><td>' . esc_html((string) $row->attempt_count) . '</td><td>' . esc_html((string) ($row->next_attempt_at ?? '—')) . '</td><td>' . esc_html((string) ($row->last_error_code ?? '')) . '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<h3>Recent log entries</h3>';
        echo '<table class="widefat striped dzn-notif-table"><thead><tr><th>Id</th><th>Delivery</th><th>Event</th><th>Code</th><th>Detail</th><th>At</th></tr></thead><tbody>';
        foreach ($deliveries->recentLogs(200) as $row) {
            echo '<tr><td>' . esc_html((string) $row->id) . '</td><td>' . esc_html((string) ($row->delivery_id ?? '—')) . '</td><td><code>' . esc_html((string) ($row->event_key ?? '')) . '</code></td><td><code>' . esc_html((string) $row->code) . '</code></td><td>' . esc_html((string) $row->detail) . '</td><td>' . esc_html((string) $row->created_at) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    // ------------------------------------------------------------------ mutations

    public static function saveRule(): void {
        self::authorizeWrite();
        check_admin_referer('dzn_rule_save');
        $ruleId = isset($_POST['rule_id']) ? (int) $_POST['rule_id'] : 0;
        $eventKey = self::registryEventKey($_POST['event_key'] ?? '');
        if ($ruleId > 0) {
            $definition = (new NotificationRuleRepository())->definition($ruleId);
            if ($definition === null) {
                self::flash('error', 'Rule not found.');
                self::redirectBack('rule-builder');
            }
            $eventKey = (string) $definition->event_key;
        }
        if (!NotificationEventRegistry::has($eventKey)) {
            self::flash('error', 'Unknown event.');
            self::redirectBack('rule-builder');
        }
        $input = self::readRuleInput($eventKey);
        $validation = NotificationRuleEngine::validateRuleConfig($eventKey, $input);
        if (!$validation['ok']) {
            set_transient(self::DRY_RUN_FLASH . get_current_user_id(), array('event_key' => $eventKey, 'errors' => $validation['errors']), 120);
            self::flash('error', 'Validation failed: ' . implode(' · ', array_slice($validation['errors'], 0, 3)));
            self::redirectBack('rule-builder', $ruleId > 0 ? array('rule' => $ruleId) : array('new' => $eventKey));
        }
        try {
            $engine = new NotificationRuleEngine();
            if ($ruleId > 0) {
                $versionId = $engine->updateRule($ruleId, $validation['normalised'], (int) NotificationSupport::actor());
                self::flash('success', 'Rule saved as a new version (v' . $versionId . ').');
                self::redirectBack('rule-builder', array('rule' => $ruleId));
            }
            $newId = $engine->createRule($validation['normalised'], (int) NotificationSupport::actor());
            self::flash('success', 'Rule created. Configure delivery authority (cutover) before relying on it.');
            self::redirectBack('rule-builder', array('rule' => $newId));
        } catch (\Throwable $e) {
            self::flash('error', 'Could not save rule: ' . self::refusalText($e->getMessage()));
            self::redirectBack('rule-builder', $ruleId > 0 ? array('rule' => $ruleId) : array('new' => $eventKey));
        }
    }

    public static function setRuleState(): void {
        self::authorizeWrite();
        check_admin_referer('dzn_rule_state');
        $ruleId = isset($_POST['rule_id']) ? (int) $_POST['rule_id'] : 0;
        $state = sanitize_key(wp_unslash((string) ($_POST['state'] ?? '')));
        try {
            (new NotificationRuleEngine())->setState($ruleId, $state, (int) NotificationSupport::actor());
            self::flash('success', 'Rule state changed to ' . $state . '.');
        } catch (\Throwable $e) {
            self::flash('error', 'Could not change state: ' . self::refusalText($e->getMessage()));
        }
        self::redirectBack('rule-builder', array(), '#rule-' . $ruleId);
    }

    public static function rollbackRule(): void {
        self::authorizeWrite();
        check_admin_referer('dzn_rule_rollback');
        $ruleId = isset($_POST['rule_id']) ? (int) $_POST['rule_id'] : 0;
        $versionId = isset($_POST['version_id']) ? (int) $_POST['version_id'] : 0;
        try {
            $newVersion = (new NotificationRuleEngine())->rollbackToVersion($ruleId, $versionId, (int) NotificationSupport::actor());
            self::flash('success', 'Rolled back; the restored configuration is now v' . $newVersion . '.');
        } catch (\Throwable $e) {
            self::flash('error', 'Rollback failed: ' . self::refusalText($e->getMessage()));
        }
        self::redirectBack('rule-builder', array('rule' => $ruleId));
    }

    public static function testRule(): void {
        self::authorizeWrite();
        check_admin_referer('dzn_rule_test');
        $ruleId = isset($_POST['rule_id']) ? (int) $_POST['rule_id'] : 0;
        try {
            $result = (new NotificationRuleEngine())->testDelivery($ruleId, (int) NotificationSupport::actor());
            if (!empty($result['ok'])) self::flash('success', 'Test delivery dispatched (delivery #' . (int) ($result['delivery_id'] ?? 0) . ').');
            else self::flash('error', 'Test delivery refused: ' . self::refusalText((string) ($result['error'] ?? 'unknown')));
        } catch (\Throwable $e) {
            self::flash('error', 'Test delivery failed: ' . self::refusalText($e->getMessage()));
        }
        self::redirectBack('rule-builder', array('rule' => $ruleId));
    }

    public static function setCutover(): void {
        self::authorizeWrite();
        check_admin_referer('dzn_rule_cutover');
        $eventKey = self::rawEventKey($_POST['event_key'] ?? '');
        $enabled = (int) ($_POST['enabled'] ?? 0) === 1;
        $note = sanitize_text_field(wp_unslash((string) ($_POST['note'] ?? '')));
        try {
            NotificationRuleCutoverService::set($eventKey, $enabled, (int) NotificationSupport::actor(), $note);
            self::flash('success', 'Delivery authority updated for ' . $eventKey . '.');
        } catch (\Throwable $e) {
            self::flash('error', 'Could not update delivery authority: ' . self::refusalText($e->getMessage()));
        }
        self::redirectBack('rule-builder', array(), '#cutover');
    }

    public static function seedParity(): void {
        self::authorizeWrite();
        check_admin_referer('dzn_rule_seed');
        try {
            $created = (new NotificationRuleSeedService())->prepareParityRules((int) NotificationSupport::actor());
            self::flash('success', $created > 0 ? 'Prepared ' . $created . ' parity rule(s) as drafts.' : 'Parity rules already prepared.');
        } catch (\Throwable $e) {
            self::flash('error', 'Could not prepare parity rules: ' . $e->getMessage());
        }
        self::redirectBack('rule-builder');
    }

    public static function runDryRun(): void {
        self::authorizeWrite();
        check_admin_referer('dzn_rule_dry_run');
        $eventKey = self::registryEventKey($_POST['event_key'] ?? '');
        $sample = self::decodeJson(wp_unslash((string) ($_POST['sample_facts'] ?? '')), null);
        if (!NotificationEventRegistry::has($eventKey)) {
            self::flash('error', 'Unknown event.');
            self::redirectBack('rule-builder');
        }
        if (!is_array($sample)) {
            self::flash('error', 'Sample facts must be valid JSON.');
            self::redirectBack('rule-builder', array('new' => $eventKey));
        }
        $input = self::readRuleInput($eventKey);
        $result = NotificationRuleEngine::dryRun($eventKey, $input, $sample);
        if (!$result['ok']) {
            set_transient(self::DRY_RUN_FLASH . get_current_user_id(), array('event_key' => $eventKey, 'errors' => $result['errors']), 120);
            self::flash('error', 'Dry-run validation failed: ' . implode(' · ', array_slice($result['errors'], 0, 3)));
            self::redirectBack('rule-builder', array('new' => $eventKey));
        }
        set_transient(self::DRY_RUN_FLASH . get_current_user_id(), array(
            'event_key' => $eventKey,
            'conditions_match' => (bool) ($result['conditions_match'] ?? false),
            'failures' => (array) ($result['failures'] ?? array()),
            'recipients' => (array) ($result['recipients'] ?? array()),
        ), 120);
        self::flash('info', 'Dry-run completed.');
        self::redirectBack('rule-builder', array('new' => $eventKey));
    }

    // ------------------------------------------------------------------ input parsing

    private static function readRuleInput(string $eventKey): array {
        $conditionTree = self::readConditionTree();
        $schedule = array(
            'mode' => sanitize_key(wp_unslash((string) ($_POST['schedule_mode'] ?? 'immediate'))),
            'seconds' => isset($_POST['schedule_seconds']) && $_POST['schedule_seconds'] !== '' ? (int) $_POST['schedule_seconds'] : 0,
        );
        if ($schedule['mode'] === 'reference') {
            $schedule['reference_field'] = sanitize_key(wp_unslash((string) ($_POST['schedule_reference_field'] ?? '')));
            $schedule['offset_seconds'] = isset($_POST['schedule_offset_seconds']) && $_POST['schedule_offset_seconds'] !== '' ? (int) $_POST['schedule_offset_seconds'] : 0;
        }
        $quietEnabled = (int) ($_POST['quiet_enabled'] ?? 0) === 1;
        $schedule['quiet_hours'] = $quietEnabled ? array(
            'enabled' => true,
            'start' => sanitize_text_field(wp_unslash((string) ($_POST['quiet_start'] ?? '22:00'))),
            'end' => sanitize_text_field(wp_unslash((string) ($_POST['quiet_end'] ?? '08:00'))),
        ) : array('enabled' => false);
        $recipients = array();
        foreach ((array) ($_POST['recipients'] ?? array()) as $recipient) $recipients[] = sanitize_key(wp_unslash((string) $recipient));
        $channels = array();
        foreach ((array) ($_POST['channels'] ?? array()) as $channel) $channels[] = sanitize_key(wp_unslash((string) $channel));
        $copy = array();
        foreach ((array) ($_POST['copy'] ?? array()) as $channel => $locales) {
            if (!is_array($locales)) continue;
            foreach ($locales as $locale => $parts) {
                if (!is_array($parts)) continue;
                $body = (string) ($parts['body'] ?? '');
                $entry = array();
                if (!empty($parts['subject'])) $entry['subject'] = sanitize_text_field(wp_unslash((string) $parts['subject']));
                if ($body !== '') $entry['body'] = wp_kses_post(wp_unslash($body));
                if ($entry !== array()) $copy[sanitize_key($channel)][sanitize_key($locale)] = $entry;
            }
        }
        $retryPolicy = self::decodeJson(wp_unslash((string) ($_POST['retry_policy'] ?? '')), null);
        return array(
            'name' => sanitize_text_field(wp_unslash((string) ($_POST['rule_name'] ?? ''))),
            'category' => sanitize_text_field(wp_unslash((string) ($_POST['rule_category'] ?? ''))),
            'state' => sanitize_key(wp_unslash((string) ($_POST['rule_state'] ?? 'draft'))),
            'condition_tree' => is_array($conditionTree) ? $conditionTree : array(),
            'recipients' => $recipients,
            'channels' => $channels,
            'schedule' => $schedule,
            'copy_overrides' => $copy,
            'retry_policy' => is_array($retryPolicy) ? $retryPolicy : array(),
        );
    }

    private static function readConditionTree(): ?array {
        $hidden = wp_unslash((string) ($_POST['condition_tree'] ?? ''));
        if ($hidden !== '') {
            $parsed = self::decodeJson($hidden, null);
            if (is_array($parsed)) return $parsed;
        }
        $text = wp_unslash((string) ($_POST['condition_tree_text'] ?? ''));
        if (trim($text) === '') return array();
        return self::decodeJson($text, null);
    }

    private static function decodeJson(string $json, mixed $default): mixed {
        if (trim($json) === '') return $default;
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : $default;
    }

    /** An operator sentence for a machine refusal code, falling back to the raw message. */
    /** Preserve canonical dotted registry keys instead of letting sanitize_key() strip dots. */
    private static function rawEventKey(mixed $value): string {
        return is_scalar($value) ? trim((string) wp_unslash((string) $value)) : '';
    }

    private static function registryEventKey(mixed $value): string {
        $eventKey = self::rawEventKey($value);
        return $eventKey !== '' && NotificationEventRegistry::has($eventKey) ? $eventKey : '';
    }

    private static function refusalText(string $message): string {
        if (class_exists('\Delnavazan\Platform\Admin\OperatorRefusalCopy')) {
            $sentence = \Delnavazan\Platform\Admin\OperatorRefusalCopy::sentence(trim($message));
            if ($sentence !== null) return $sentence;
        }
        return $message;
    }
}
