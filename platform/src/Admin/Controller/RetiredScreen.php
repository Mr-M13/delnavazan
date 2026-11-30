<?php
namespace Delnavazan\Platform\Admin\Controller;

/**
 * Screens whose work moved to a workspace but whose routes must keep working.
 *
 * The page, its capability and its POST handler stay exactly as they were: a saved
 * bookmark or an in-flight action still lands somewhere real. What changes is that the
 * screen no longer advertises itself in the Delnavazan menu, and it says where the
 * day-to-day work happens instead. That keeps one owner per job without deleting a
 * route an operator or a historical record still points at.
 */
final class RetiredScreen {
    /**
     * Retired slug => [owning workspace label, owning workspace slug].
     *
     * Only screens whose job is fully covered by a workspace are listed. `dzn-lesson`
     * stays: it carries the canonical lesson, schedule and delivery operations.
     */
    public const OWNERS = array(
        'dzn-enrolment' => array('Enrolment desk', 'dzn-enrolment-desk'),
        'dzn-term' => array('Enrolment desk', 'dzn-enrolment-desk'),
        'dzn-course' => array('Courses and instruments', 'dzn-catalogue-workspace'),
        'dzn-instrument' => array('Courses and instruments', 'dzn-catalogue-workspace'),
        'dzn-exception' => array('Overview', 'dzn-academy-dashboard'),
        // The workspace page keeps its route and every create dialog and POST handler; it no longer
        // advertises a second Enrolment dashboard next to the desk.
        'dzn-enrolment-workspace' => array('Enrolment desk', 'dzn-enrolment-desk'),
    );

    public static function retires(string $slug): bool {
        return isset(self::OWNERS[$slug]);
    }

    /** The owning workspace slug, or '' for a screen that still owns its work. */
    public static function owner(string $slug): string {
        return (string) (self::OWNERS[$slug][1] ?? '');
    }

    /** A one-line pointer an operator sees before the legacy record. */
    public static function notice(string $slug): string {
        if (!self::retires($slug)) return '';
        [$label, $owner] = self::OWNERS[$slug];
        return '<div class="notice notice-info"><p><strong>This screen is retained for existing records.</strong> '
            . 'Day-to-day work happens in ' . esc_html($label) . '. '
            . '<a class="button" href="' . esc_url(admin_url('admin.php?page=' . $owner)) . '">Open ' . esc_html($label) . '</a></p></div>';
    }
}
