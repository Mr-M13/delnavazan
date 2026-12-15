<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Admin\View\CourseSettingsView;
use Delnavazan\Platform\Core\Application\EnrolmentDeskReadService;

/**
 * Settings → Courses: the public instrument offer.
 *
 * Reads the per-instrument operator facts through the Enrolment desk service and renders the
 * offered-instruments panel. Updates stay on the Enrolment workspace command endpoint, which
 * owns the capability and catalogue checks.
 */
final class CourseSettingsController {
    public const MENU_SLUG = 'dzn-courses';
    public const CAPABILITY = 'dzn_manage_courses';

    public static function register(): void {
        // The page is read-only. Instrument updates post to EnrolmentWorkspaceController.
    }

    public static function render(): void {
        if (!current_user_can(self::CAPABILITY)) wp_die('Forbidden', 403);
        $read = new EnrolmentDeskReadService();
        $stats = $read->instrumentStats();

        echo '<div class="wrap dzn-settings-page" dir="ltr">';
        echo '<h1>Courses</h1>';
        echo '<p class="dzn-settings-lede">The public offer of instruments. Each instrument carries its Teacher coverage, live Students, bookable share of the week and intro-to-term conversion; inactive instruments disappear from new booking choices while existing records remain available.</p>';
        CourseSettingsView::notices();
        CourseSettingsView::instruments($stats);
        echo '</div>';
    }
}
