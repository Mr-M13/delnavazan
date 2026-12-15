<?php
namespace Delnavazan\Platform\Admin\View;

use Delnavazan\Platform\Admin\Controller\CourseSettingsController;
use Delnavazan\Platform\Admin\Controller\EnrolmentWorkspaceController;
use Delnavazan\Platform\Core\Application\CoreReadService;
use Delnavazan\Platform\Core\Application\InstrumentCoverageClockAnalyzer;

/**
 * Settings → Courses panels. The public instrument offer lives here; Enrolment keeps the
 * day-to-day desk and its instrument-creation dialog.
 */
final class CourseSettingsView {
    /** Workspace command notices after an instrument update redirects back here. */
    public static function notices(): void {
        if (isset($_GET['dzn_workspace_notice'])) {
            $message = sanitize_text_field(wp_unslash((string) $_GET['dzn_workspace_notice']));
            $error = (string) ($_GET['dzn_workspace_error'] ?? '') === '1';
            echo '<div class="notice ' . esc_attr($error ? 'notice-error' : 'notice-success') . ' inline" role="' . esc_attr($error ? 'alert' : 'status') . '"><p>' . esc_html($message) . '</p></div>';
        }
        if (isset($_GET['dzn_notice'])) echo '<div class="notice ' . esc_attr((string) ($_GET['dzn_error'] ?? '') === '1' ? 'notice-error' : 'notice-success') . ' inline"><p>' . esc_html(sanitize_text_field(wp_unslash((string) $_GET['dzn_notice']))) . '</p></div>';
    }

    /**
     * The public offer, collapsed into one row per instrument.
     *
     * Inactive instruments stay visible because existing records still point at them.
     * Each row carries the operator facts for that instrument — Teachers, live Students,
     * bookable share of the week, intro → term — so the offer can be judged without leaving
     * the page. Pass an empty array when the caller has no business reading them.
     *
     * @param array<string,mixed> $stats EnrolmentDeskReadService::instrumentStats().
     */
    public static function instruments(array $stats = array()): void {
        if (!current_user_can('dzn_manage_courses')) return;
        $rows = array_values(array_filter((new CoreReadService())->catalogueRows('instrument'), static fn(object $row): bool => in_array((string) $row->status, array('active', 'inactive'), true)));
        echo '<section class="dzn-enrolment__section"><div class="dzn-enrolment__section-head"><div><p class="dzn-eyebrow">Public offer</p><h2>Offered instruments</h2><p>Inactive instruments disappear from new booking choices; existing records remain available.</p></div><span class="dzn-count-chip">' . esc_html(number_format_i18n(count($rows))) . ' instruments</span></div>';
        if (!$rows) { echo '<p>No instruments have been created.</p></section>'; return; }
        $facts = (array) ($stats['rows'] ?? array());
        $weeks = max(1, (int) ($stats['weeks'] ?? 1));
        $days = max(1, (int) ($stats['period_days'] ?? 90));
        if (!empty($stats['message'])) {
            echo '<p class="dzn-enrolment__notice">' . esc_html((string) $stats['message']) . '</p>';
        }
        echo '<div class="dzn-offer-list">';
        foreach ($rows as $row) {
            $status = (string) $row->status;
            $stat = (array) ($facts[(int) $row->id] ?? array());
            echo '<details class="dzn-offer-row"><summary><strong>' . esc_html((string) $row->name_fa) . '</strong> <span>' . esc_html((string) $row->name_en) . '</span><small>' . esc_html(ucfirst($status)) . '</small></summary>';
            if ($stat) self::offerStats($stat, $weeks, $days);
            if (self::canManageOffer() && in_array($status, array('active', 'inactive'), true)) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-offer-edit">';
                wp_nonce_field(EnrolmentWorkspaceController::ACTION);
                echo '<input type="hidden" name="action" value="' . esc_attr(EnrolmentWorkspaceController::ACTION) . '"><input type="hidden" name="operation" value="update_instrument"><input type="hidden" name="instrument_id" value="' . (int) $row->id . '"><input type="hidden" name="dzn_return_page" value="' . esc_attr(CourseSettingsController::MENU_SLUG) . '">';
                echo '<label>Persian name<input name="name_fa" required value="' . esc_attr((string) $row->name_fa) . '"></label><label>English name<input name="name_en" required value="' . esc_attr((string) $row->name_en) . '"></label>';
                echo '<label>Public offer<select name="status"><option value="active"' . selected($status, 'active', false) . '>Active</option><option value="inactive"' . selected($status, 'inactive', false) . '>Inactive</option></select></label>';
                echo '<button class="button">Save instrument</button></form>';
            }
            echo '</details>';
        }
        echo '</div></section>';
    }

    /**
     * The four operator facts for one instrument, in the same chip vocabulary as the
     * snapshot so a percentage never looks like a different kind of number.
     *
     * @param array<string,mixed> $stat
     */
    private static function offerStats(array $stat, int $weeks, int $days): void {
        $teachers = $stat['active_teachers'] ?? null;
        $coverage = $stat['coverage_percent'] ?? null;
        $conversion = $stat['conversion_percent'] ?? null;
        $intros = (int) ($stat['intros_total'] ?? 0);
        $converted = (int) ($stat['intros_converted'] ?? 0);
        echo '<div class="dzn-enrolment-snapshot__grid dzn-offer-row__stats">';
        self::chip(
            $teachers === null ? '—' : number_format_i18n((int) $teachers),
            'Active Teachers',
            $teachers === null ? 'Not readable right now' : 'Can take this instrument now',
            (int) ($teachers ?? 0) > 0 ? 'ok' : 'neutral',
            $teachers === null
        );
        $students = (int) ($stat['active_students'] ?? 0);
        self::chip(number_format_i18n($students), 'Active Students', 'With a current term', $students > 0 ? 'ok' : 'neutral', $students < 1);
        self::chip(
            $coverage === null ? '—' : (string) (int) $coverage . '%',
            'Bookable hours',
            $coverage === null
                ? 'No measurable slot yet'
                : number_format_i18n((int) round(((int) ($stat['covered_minutes'] ?? 0)) / 60)) . ' h bookable · next ' . $weeks . ($weeks === 1 ? ' week' : ' weeks'),
            $coverage === null ? 'neutral' : ((int) $coverage >= 50 ? 'ok' : ((int) $coverage >= 25 ? 'warn' : 'danger')),
            $coverage === null
        );
        self::chip(
            $conversion === null ? '—' : (string) (int) $conversion . '%',
            'Intro → term',
            $intros < 1
                ? 'No intro in the last ' . $days . ' days'
                : number_format_i18n($converted) . ' of ' . number_format_i18n($intros) . ' intros · last ' . $days . ' days',
            $conversion === null ? 'neutral' : ((int) $conversion >= 50 ? 'ok' : 'warn'),
            $conversion === null
        );
        echo '</div>';
        echo '<p class="dzn-offer-row__legend">Teachers the coverage atlas would offer this instrument; Students with a current, applicable term; Bookable is the share of the ' . (int) InstrumentCoverageClockAnalyzer::SLOT_MINUTES . '-minute week grid at least one eligible Teacher can actually teach; Intro → term counts requests created in the last ' . $days . ' days that produced an enrolment.</p>';
    }

    private static function chip(string $value, string $label, string $note, string $tone, bool $zero = false): void {
        echo '<div class="dzn-snapshot-stat dzn-snapshot-stat--' . esc_attr($tone) . ($zero ? ' is-zero' : '') . '"><strong>' . esc_html($value) . '</strong><span>' . esc_html($label) . '</span><small>' . esc_html($note) . '</small></div>';
    }

    private static function canManageOffer(): bool {
        return current_user_can('dzn_manage_courses') && current_user_can('dzn_manage_teaching_eligibility') && current_user_can('dzn_manage_commercial_catalogue');
    }
}
