<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Admin\OperatorRefusalCopy;
use Delnavazan\Platform\Core\Application\EmergencySuspensionPolicy;
use Delnavazan\Platform\Core\Application\EmergencySuspensionService;

/**
 * Emergency business-continuity suspension control (DZN-BCP-001).
 *
 * Direct administrator page for the academy-wide suspension, individually authorised Teacher
 * exemptions and controlled reopening with the minimum seven-day deadline grace. Every command is
 * nonce-checked, capability-gated and audited through EmergencySuspensionService.
 */
final class EmergencyContinuityController {
    public const PAGE = 'dzn-emergency-continuity';
    public const CAPABILITY = 'manage_options';
    public const ACTION_START = 'dzn_bcp_start';
    public const ACTION_EXEMPT = 'dzn_bcp_exempt';
    public const ACTION_UNEXEMPT = 'dzn_bcp_unexempt';
    public const ACTION_REOPEN = 'dzn_bcp_reopen';

    public static function register(): void {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        foreach (array(self::ACTION_START, self::ACTION_EXEMPT, self::ACTION_UNEXEMPT, self::ACTION_REOPEN) as $action) {
            add_action('admin_post_' . $action, array(__CLASS__, 'handleCommand'));
        }
    }

    public static function menu(): void {
        if (!function_exists('add_submenu_page')) return;
        add_submenu_page(null, 'Emergency continuity', 'Emergency continuity', self::CAPABILITY, self::PAGE, array(__CLASS__, 'render'));
    }

    public static function handleCommand(): never {
        if (!current_user_can(self::CAPABILITY)) wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        $action = sanitize_key((string) wp_unslash($_POST['action'] ?? ''));
        if (!in_array($action, array(self::ACTION_START, self::ACTION_EXEMPT, self::ACTION_UNEXEMPT, self::ACTION_REOPEN), true)) {
            wp_die('Method not allowed.', 'Delnavazan', array('response' => 405));
        }
        check_admin_referer($action);
        $note = sanitize_textarea_field((string) wp_unslash($_POST['note'] ?? ''));
        $status = 'done';
        try {
            $actor = (int) get_current_user_id();
            if ($action === self::ACTION_START) {
                EmergencySuspensionService::start($actor, $note);
                $status = 'suspension_started';
            } elseif ($action === self::ACTION_EXEMPT) {
                $teacherId = absint($_POST['teacher_id'] ?? 0);
                $teacher = self::teacher($teacherId);
                if (!$teacher) throw new \InvalidArgumentException('bcp_teacher_required');
                EmergencySuspensionService::exemptTeacher($actor, $teacherId, $note);
                $status = 'teacher_exempted';
            } elseif ($action === self::ACTION_UNEXEMPT) {
                EmergencySuspensionService::removeExemption($actor, absint($_POST['teacher_id'] ?? 0), $note);
                $status = 'teacher_exemption_removed';
            } else {
                $graceDays = absint($_POST['grace_days'] ?? EmergencySuspensionPolicy::DEFAULT_GRACE_DAYS);
                EmergencySuspensionService::reopen($actor, $note, $graceDays);
                $status = 'suspension_reopened';
            }
        } catch (\Throwable $error) {
            $reason = (string) $error->getMessage();
            $status = preg_match('/^bcp_[a-z0-9_]{2,60}$/D', $reason) === 1 ? $reason : 'bcp_command_failed';
        }
        wp_safe_redirect(add_query_arg(array('page' => self::PAGE, 'dzn_bcp' => $status), admin_url('admin.php')));
        exit;
    }

    public static function render(): void {
        if (!current_user_can(self::CAPABILITY)) wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        $status = EmergencySuspensionService::status();
        $active = $status['suspension'];
        $state = $status['state'];
        echo '<div class="wrap" dir="ltr"><h1>Emergency continuity — DZN-BCP-001</h1>';
        echo '<p>Academy-wide suspension control for the Iran internet blackout emergency. Starting the suspension pauses automatic intro/lesson completion, attendance intake and escalation for protected occurrences, new public intro intake, allocation churn, intro payment expiry and renewal deadline notices. Individually authorised Teacher exemptions are excluded from occurrence protection. Reopening never auto-reschedules; all deferred deadlines receive at least the configured grace period (minimum 7 days).</p>';
        $notice = sanitize_key((string) ($_GET['dzn_bcp'] ?? ''));
        if ($notice !== '') echo '<div class="notice notice-info inline"><p><strong>Result:</strong> ' . esc_html(OperatorRefusalCopy::sentence($notice) ?? $notice) . '</p></div>';
        if (!empty($status['corrupt'])) {
            echo '<div class="notice notice-error inline"><p><strong>CORRUPT SUSPENSION STORAGE — FAIL-CLOSED.</strong> The stored option is malformed, so every automatic protection remains active and state changes are refused. An operator must inspect and repair the stored option before further changes.</p></div>';
        }
        if ($active !== null) {
            echo '<div class="notice notice-warning inline"><p><strong>ACTIVE SUSPENSION</strong> ' . esc_html((string) $active['id']) . ' · started ' . esc_html((string) $active['started_at_utc']) . ' UTC · actor #' . (int) $active['started_by'] . ' · note: ' . esc_html((string) $active['start_note']) . '</p></div>';
            echo '<h2>Individually authorised Teacher exemptions</h2>';
            if ($active['exemptions'] === array()) {
                echo '<p>No teacher exemptions authorised.</p>';
            } else {
                echo '<table class="widefat striped"><thead><tr><th>Teacher</th><th>Authorised</th><th>Note</th><th>Action</th></tr></thead><tbody>';
                foreach ($active['exemptions'] as $exemption) {
                    $teacher = self::teacher((int) $exemption['teacher_id']);
                    $label = $teacher ? '#' . (int) $teacher->id . ' · ' . (string) $teacher->display_name : '#' . (int) $exemption['teacher_id'];
                    echo '<tr><td>' . esc_html($label) . '</td><td>' . esc_html((string) $exemption['authorised_at_utc']) . ' UTC · actor #' . (int) $exemption['authorised_by'] . '</td><td>' . esc_html((string) $exemption['note']) . '</td><td>';
                    self::form(self::ACTION_UNEXEMPT, array('teacher_id' => (int) $exemption['teacher_id']), 'Remove exemption', 'button button-small');
                    echo '</td></tr>';
                }
                echo '</tbody></table>';
            }
            echo '<h2>Authorise a Teacher exemption</h2>';
            $teachers = self::activeTeachers();
            if ($teachers === array()) {
                echo '<p>No active teachers found.</p>';
            } else {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr(self::ACTION_EXEMPT) . '">';
                wp_nonce_field(self::ACTION_EXEMPT);
                echo '<p><label>Teacher <select name="teacher_id" required><option value="">Choose Teacher</option>';
                foreach ($teachers as $teacher) {
                    if (isset($active['exemptions'][(string) $teacher->id])) continue;
                    echo '<option value="' . (int) $teacher->id . '">#' . (int) $teacher->id . ' · ' . esc_html((string) $teacher->display_name) . '</option>';
                }
                echo '</select></label></p><p><label>Authorisation note<br><textarea name="note" rows="2" maxlength="500" required></textarea></label></p><button class="button button-primary" type="submit">Authorise exemption</button></form>';
            }
            echo '<h2>Controlled reopening</h2><p>Reopening ends the active suspension at the current UTC time and creates a minimum seven-day payment/enrolment deadline grace period. Past suspended occurrences remain protected until corrected/rescheduled; future occurrences after reopening run normally. No automatic rescheduling occurs.</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr(self::ACTION_REOPEN) . '">';
            wp_nonce_field(self::ACTION_REOPEN);
            echo '<p><label>Reopen note<br><textarea name="note" rows="2" maxlength="500" required></textarea></label></p>';
            echo '<p><label>Grace days (minimum 7, maximum 90) <input type="number" name="grace_days" min="7" max="90" value="7" required></label></p><button class="button button-primary" type="submit">Reopen academy with grace period</button></form>';
        } elseif (!empty($status['corrupt'])) {
            echo '<div class="notice notice-error inline"><p><strong>No active suspension interval can be read.</strong> The stored emergency state is corrupt, so every automatic protection, deadline deferral and notice pause is active fail-closed. State changes are refused until an operator repairs the stored option.</p></div>';
        } else {
            $grace = $status['grace_until_utc'];
            echo '<div class="notice notice-success inline"><p><strong>No active suspension.</strong>' . ($grace !== null ? ' Latest deadline grace boundary: ' . esc_html((string) $grace) . ' UTC.' : '') . '</p></div>';
            echo '<h2>Start academy-wide suspension</h2><p>This suspends automatic class/intro completion, attendance intake/escalation for protected occurrences, new public intro requests, booking allocation worker changes and intro payment expiry, and pauses renewal/reminder deadline notices until reopening plus the grace period.</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr(self::ACTION_START) . '">';
            wp_nonce_field(self::ACTION_START);
            echo '<p><label>Reason/note<br><textarea name="note" rows="3" maxlength="500" required></textarea></label></p><button class="button button-primary" type="submit">Start academy-wide suspension</button></form>';
        }
        echo '<h2>History</h2>';
        if ($state['suspensions'] === array()) {
            echo '<p>No suspension has been started.</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th>Suspension</th><th>Started</th><th>Reopened</th><th>Grace until</th><th>Exempt teachers</th></tr></thead><tbody>';
            foreach ($state['suspensions'] as $row) {
                $ids = array_map(static fn($e): string => '#' . (int) $e['teacher_id'], array_values($row['exemptions']));
                echo '<tr><td>' . esc_html((string) $row['id']) . '</td><td>' . esc_html((string) $row['started_at_utc']) . ' UTC · actor #' . (int) $row['started_by'] . '</td><td>' . ($row['reopened_at_utc'] === null ? 'ACTIVE' : esc_html((string) $row['reopened_at_utc']) . ' UTC · actor #' . (int) $row['reopened_by']) . '</td><td>' . esc_html((string) ($row['grace_until_utc'] ?? '—')) . '</td><td>' . esc_html($ids === array() ? '—' : implode(', ', $ids)) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }

    private static function form(string $action, array $fields, string $label, string $class): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
        foreach ($fields as $name => $value) echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        wp_nonce_field($action);
        echo '<input type="text" name="note" placeholder="Removal note (required)" required maxlength="500" style="width:180px"> ';
        echo '<button class="' . esc_attr($class) . '" type="submit">' . esc_html($label) . '</button></form>';
    }

    private static function activeTeachers(): array {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) return array();
        $rows = $wpdb->get_results("SELECT id,COALESCE(NULLIF(display_name,''),NULLIF(english_name,''),NULLIF(persian_name,''),'Teacher') display_name FROM {$wpdb->prefix}dzn_teachers WHERE status='active' AND archived_at IS NULL ORDER BY id ASC");
        return is_array($rows) ? $rows : array();
    }

    private static function teacher(int $teacherId): ?object {
        global $wpdb;
        if ($teacherId < 1 || !isset($wpdb) || !is_object($wpdb)) return null;
        $row = $wpdb->get_row($wpdb->prepare("SELECT id,COALESCE(NULLIF(display_name,''),NULLIF(english_name,''),NULLIF(persian_name,''),'Teacher') display_name FROM {$wpdb->prefix}dzn_teachers WHERE id=%d AND status='active' AND archived_at IS NULL", $teacherId));
        return is_object($row) ? $row : null;
    }
}
