<?php
/**
 * Render-level contract for the teacher portal presentation completion.
 *
 * Renders the real theme templates with minimal WordPress stubs and asserts on the produced HTML, so it proves what a teacher
 * actually sees: upcoming-lesson cards, schedule/timezone clarity, honest empty/error/outcome states, accessible controls,
 * preserved backend-authorised actions (booking acceptance, Meet join), and no fake actions or demo data in production.
 */
namespace {
    $root  = dirname(__DIR__, 2);
    $theme = $root . '/theme';
    define('ABSPATH', $root . '/');
    $GLOBALS['dzn_env'] = 'production';

    function add_action(...$a): void {}
    function add_filter(...$a): void {}
    function apply_filters($tag, $value = null, ...$a) { return $value; }
    function esc_html($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_attr($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function sanitize_key($k): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
    function sanitize_text_field($v): string { return trim(strip_tags((string) $v)); }
    function wp_unslash($v) { return $v; }
    function wp_generate_uuid4(): string { return '11111111-2222-4333-8444-555555555555'; }
    function get_current_user_id(): int { return 99; }
    function get_userdata(int $id): object { return (object) array('ID' => $id, 'user_login' => 'nima', 'user_email' => 'Nimasepandar@gmail.com', 'display_name' => 'نیما سپندار'); }
    function admin_url($p = ''): string { return 'https://example.invalid/wp-admin/' . ltrim((string) $p, '/'); }
    function wp_nonce_field($action, $name = '_wpnonce', $referer = true, $echo = true): string {
        $field = '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '">';
        if ($echo) echo $field;
        return $field;
    }
    function wp_get_environment_type(): string { return $GLOBALS['dzn_env']; }
    function is_user_logged_in(): bool { return true; }
    function current_user_can($capability): bool { return (bool) ( $GLOBALS['dzn_test_can_disburse'] ?? true ); }
    function wp_logout_url($r = ''): string { return 'https://example.invalid/logout'; }
    function wp_login_url($r = ''): string { return 'https://example.invalid/login?redirect_to=' . $r; }
    function home_url($p = ''): string { return 'https://example.invalid' . $p; }
    function add_query_arg($k, $v = null, $u = null): string {
        if (is_array($k)) { $url = (string) $v; $sep = str_contains($url, '?') ? '&' : '?'; return $url . $sep . http_build_query($k); }
        return rtrim((string) $u, '/') . '/?' . $k . '=' . $v;
    }
    function is_page_template($t = ''): bool { return false; }
    function get_queried_object_id(): int { return 0; }
    function timezone_ids(): array { return timezone_identifiers_list(); }
    function get_template_part(string $slug, $name = null, array $args = array()): void {
        $file = ABSPATH . 'theme/' . $slug . '.php';
        (static function () use ($file, $args) { include $file; })();
    }
    function dzn_theme_platform_teacher_response_remaining_label(int $seconds): string {
        return $seconds > 0 ? '۱ ساعت مانده' : 'مهلت پاسخ گذشته است';
    }

    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/OwnerFollowupAuthority.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/Finance/Statements/TeacherStatementDisbursementAuthority.php';
    require_once $theme . '/inc/brand.php';
    require_once $theme . '/inc/teacher-portal.php';

    $failures = array();
    $check = static function (string $name, bool $ok) use (&$failures): void { if (!$ok) { $failures[] = $name; } };
    $render = static function (string $screen, array $model): string {
        ob_start();
        dzn_theme_render_teacher_portal($screen, $model);
        return (string) ob_get_clean();
    };
    $class = static function (array $o = array()): array {
        return array_merge(array(
            'ref' => 'LSN-1', 'state' => 'upcoming', 'time' => '10:00', 'date' => 'Saturday 3 October', 'starts_at_utc' => '2026-10-03 06:30:00', 'starts_at_iso' => '2026-10-03T06:30:00Z', 'timezone' => 'Asia/Tehran',
            'is_today' => true, 'student_whatsapp' => '+98 912 000 0000', 'term_total' => 12, 'term_completed' => 4, 'term_remaining' => 8,
            'term_progress_label' => '۴ از ۱۲ جلسه · ۸ جلسه باقی‌مانده',
            'completion_available' => true, 'completion_completed' => false, 'completion_claimed' => false, 'temporal_state' => 'ended',
            'completion_message' => 'اگر کلاس برگزار شد، برگزاری و حضور را تأیید کنید.', 'golden_hour_label' => 'ساعت طلایی · پاداش ۲۵٪ · ۳۰ از ۳۰ دقیقه',
            'student' => 'Student One', 'course' => 'Setar',
            'progress' => 'Term 1 · 2/12', 'status' => 'پیش رو', 'student_summary' => 'Summary', 'previous_private_note' => 'No private note here',
            'schedule_summary' => 'Saturday 3 October، 10:00 · Asia/Tehran', 'start_available' => false, 'details_available' => true,
            'join_action_url' => 'https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_join_class', 'join_nonce' => 'nonce-join',
            'lesson_uid' => 'LESSON-UID', 'schedule_version_uid' => 'SCHEDULE-UID', 'confirmation_uid' => '',
            'delivery_issue_action_url' => 'https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_report_delivery_issue', 'delivery_issue_nonce' => 'nonce-issue',
        ), $o);
    };
    $request = static function (array $o = array()): array {
        return array_merge(array(
            'ref' => 'DELIVERY-1', 'action_available' => true, 'authoritative_request' => true, 'state' => 'intro_request',
            'title' => 'درخواست جدید کلاس آشنایی', 'context' => 'Neda · Setar · استرالیا', 'student_name' => 'Neda', 'instrument' => 'سه‌تار', 'country_label' => 'استرالیا',
            'message' => 'این درخواست در انتظار پاسخ شماست.',
            'due' => 'در انتظار پاسخ شما', 'primary' => 'تأیید درخواست', 'secondary' => 'رد درخواست',
            'response_action_url' => 'https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_booking_response', 'response_nonce' => 'nonce-response', 'delivery_uid' => 'DELIVERY-UID',
            'response_deadline_iso' => '2026-11-05T10:00:00Z', 'response_remaining_seconds' => 3600, 'response_remaining_label' => '۱ ساعت مانده', 'response_expired' => false,
            'response_deadline_label' => 'سه‌شنبه ۱۹ آبان ۱۴۰۵، ۱۳:۴۹', 'deadline_sentence' => 'تا سه‌شنبه ۱۹ آبان ۱۴۰۵، ساعت ۱۳:۴۹ فرصت دارید به این درخواست پاسخ دهید.',
            'requested_preferences' => array(
                array('id' => 31, 'label' => 'شنبه ۳ آبان ۱۴۰۵، ۱۰:۰۰', 'date_label' => 'شنبه ۳ آبان ۱۴۰۵', 'time_label' => '۱۰:۰۰', 'coverage' => 'preferred', 'tone' => 'available', 'coverage_label' => 'هماهنگ با برنامهٔ شما', 'available' => true, 'offered' => true),
                array('id' => 32, 'label' => 'یکشنبه ۴ آبان ۱۴۰۵، ۱۱:۰۰', 'date_label' => 'یکشنبه ۴ آبان ۱۴۰۵', 'time_label' => '۱۱:۰۰', 'coverage' => 'outside', 'tone' => 'outside', 'coverage_label' => 'خارج از برنامهٔ زمانی شما', 'available' => false, 'offered' => false),
            ),
        ), $o);
    };
    $nav = array(
        array('screen' => 'classes', 'label' => 'کلاس‌ها', 'url' => 'https://example.invalid/teacher-portal/?teacher-view=classes', 'current' => false),
        array('screen' => 'finance', 'label' => 'مالی', 'url' => 'https://example.invalid/teacher-portal/?teacher-view=finance', 'current' => false),
        array('screen' => 'settings', 'label' => 'تنظیمات', 'url' => 'https://example.invalid/teacher-portal/?teacher-view=settings', 'current' => false),
    );
    $model = static function (array $o = array()) use ($nav): array {
        return array_merge(array(
            'available' => true, 'screen' => 'home', 'teacher' => array('first_name' => 'Sara', 'full_name' => 'Sara Example'), 'teacher_timezone' => 'Asia/Tehran', 'navigation' => $nav,
            'announcement' => array('state' => 'none'), 'attention' => array(), 'classes' => array(), 'today_classes' => array(), 'intro_classes' => array(), 'next_classes' => array(), 'calendar' => array(),
        ), $o);
    };

    // 1. Upcoming lesson cards: honest heading, visible date + timezone, status text, semantic list, labelled cards.
    $booking = $class(array('ref' => 'BK-1', 'confirmation_uid' => 'CONF-UID', 'details_available' => false, 'start_available' => false, 'join_message' => 'ورود به کلاس از ۳۰ دقیقه پیش از شروع فعال می‌شود.', 'lesson_uid' => '', 'schedule_version_uid' => '', 'date' => 'Sunday 4 October', 'starts_at_utc' => '2026-10-04 08:30:00', 'schedule_summary' => 'Sunday 4 October، 18:30 · Australia/Brisbane', 'status' => 'کلاس آشنایی تأیید شده', 'progress' => 'کلاس آشنایی'));
    $lesson  = $class(array('start_available' => true, 'state' => 'starting_soon', 'status' => 'به‌زودی شروع می‌شود'));
    $homeModel = $model(array('classes' => array($booking, $lesson), 'today_classes' => array($lesson), 'calendar' => array(array('day' => 'Sunday 4 October', 'time' => '18:30', 'label' => 'Setar · Neda', 'state' => 'intro'))));
    $classesModel = $model(array('classes' => array($booking, $lesson), 'today_classes' => array($lesson, $booking), 'past_classes' => array(array('ref' => 'PAST-1', 'date' => 'Saturday 2 October', 'time' => '10:00', 'student' => 'Student Past', 'course' => 'Setar', 'term_reference' => 'Term 1', 'term_progress_label' => '', 'outcome' => 'برگزار شد', 'tone' => 'success', 'starts_at_utc' => '2026-10-02 06:30:00')), 'calendar' => array(array('day' => 'Sunday 4 October', 'time' => '18:30', 'label' => 'Setar · Neda', 'state' => 'intro'))));
    $check('fixture satisfies the unchanged display contract', dzn_theme_teacher_portal_validate_model($homeModel, 'home'));
    $html = $render('home', $homeModel);
    $classes_html = $render('classes', $classesModel);
    $check('today shows only the current local day', str_contains($html, 'کلاس‌های امروز') && !str_contains($html, 'کلاس‌های آینده') && substr_count($html, 'aria-labelledby="tp-class-title-') === 1);
    $check('the classes tab replaces the old calendar list with a month grid', str_contains($classes_html, 'کلاس‌های امروز') && str_contains($classes_html, 'تقویم کلاس‌ها') && str_contains($classes_html, 'dzn-tp-month__grid') && !str_contains($classes_html, 'dzn-tp-calendar__item') && !str_contains($classes_html, 'تقویم کلاس‌های آینده'));
    // Deterministic in-month dates so the calendar, its marks and its filter do not depend on
    // the wall-clock day the contract runs.
    $month_start = new DateTimeImmutable('first day of this month', new DateTimeZone('Asia/Tehran'));
    $today_local = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
    $in_month = $month_start->modify('+19 days')->format('Y-m-d');
    $in_month_next = $month_start->modify('+20 days')->format('Y-m-d');
    if ($in_month === $today_local || $in_month_next === $today_local) {
        $in_month = $month_start->modify('+22 days')->format('Y-m-d');
        $in_month_next = $month_start->modify('+23 days')->format('Y-m-d');
    }
    $future = $class(array('ref' => 'FUTURE-1', 'state' => 'upcoming', 'status' => 'پیش رو', 'date' => 'Monday 5 October', 'starts_at_utc' => '2026-10-05 08:30:00', 'starts_at_iso' => '2026-10-05T08:30:00Z', 'local_date' => $in_month, 'is_today' => false, 'details_available' => false, 'completion_available' => false, 'temporal_state' => 'upcoming', 'reschedule_available' => true, 'reschedule_action_url' => 'https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_propose_reschedule', 'reschedule_nonce' => 'nonce-reschedule-future', 'reschedule_timezone' => 'Asia/Tehran', 'reschedule_calendar' => 'gregorian', 'reschedule_locale' => 'en_US', 'reschedule_current' => 'Monday 5 October، 08:30'));
    $futureTwo = $class(array('ref' => 'FUTURE-2', 'student' => 'Student Two', 'state' => 'upcoming', 'status' => 'پیش رو', 'date' => 'Tuesday 6 October', 'starts_at_utc' => '2026-10-06 08:30:00', 'starts_at_iso' => '2026-10-06T08:30:00Z', 'local_date' => $in_month_next, 'is_today' => false, 'details_available' => false, 'completion_available' => false, 'temporal_state' => 'upcoming', 'reschedule_available' => true, 'reschedule_action_url' => 'https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_propose_reschedule', 'reschedule_nonce' => 'nonce-reschedule-future-2', 'reschedule_timezone' => 'Asia/Tehran', 'reschedule_calendar' => 'gregorian', 'reschedule_locale' => 'en_US', 'reschedule_current' => 'Tuesday 6 October، 08:30'));
    $noDayHtml = $render('classes', $model(array('classes' => array($future, $futureTwo), 'today_classes' => array(), 'next_classes' => array($future, $futureTwo))));
    $check('the calendar explains day selection once, without a duplicated caption', 1 === substr_count($noDayHtml, 'برای دیدن کلاس‌های یک روز') && !str_contains($noDayHtml, 'data-dzn-tp-calendar-hint') && !str_contains($noDayHtml, 'data-dzn-tp-filter-scope>'));
    $check('the month arrows keep their own direction inside the RTL page', str_contains($noDayHtml, 'aria-label="ماه بعد"><span aria-hidden="true" dir="ltr">‹</span>') && str_contains($noDayHtml, 'aria-hidden="true" dir="ltr">›</span>'));
    $_GET['tp-day'] = $in_month;
    $futureHtml = $render('classes', $model(array('classes' => array($future, $futureTwo), 'today_classes' => array(), 'next_classes' => array($future, $futureTwo))));
    $check('next-seven-days classes keep the inline reschedule action', str_contains($futureHtml, 'tp-classes-next') && str_contains($futureHtml, '۷ روز آینده') && str_contains($futureHtml, 'dzn-tp-class__reschedule') && str_contains($futureHtml, 'action="https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_propose_reschedule"') && str_contains($futureHtml, 'name="schedule_version_uid" value="SCHEDULE-UID"'));
    $check('the calendar can be filtered by student', str_contains($futureHtml, 'data-dzn-tp-student-filter-select') && str_contains($futureHtml, '<option value="Student One">Student One</option>') && str_contains($futureHtml, 'data-dzn-tp-student="Student One"'));
    $check('the calendar marks every day with a class and links the selection', str_contains($futureHtml, 'dzn-tp-month__cell has-classes') && str_contains($futureHtml, 'tp-day=' . $in_month) && str_contains($futureHtml, 'is-selected') && str_contains($futureHtml, 'id="tp-calendar-day"'));
    $check('only the selected day is visible under the calendar', 1 === substr_count($futureHtml, 'data-dzn-tp-filter-scope>') && str_contains($futureHtml, 'id="tp-day-' . $in_month . '" data-dzn-tp-day="' . $in_month . '" data-dzn-tp-filter-scope>') && str_contains($futureHtml, 'id="tp-day-' . $in_month_next . '" data-dzn-tp-day="' . $in_month_next . '" data-dzn-tp-filter-scope hidden>')
        && str_contains((string) file_get_contents($theme . '/assets/js/teacher-portal.js'), 'data-dzn-tp-day-link') && str_contains((string) file_get_contents($theme . '/assets/js/teacher-portal.js'), 'pushState'));
    $check('next-seven-days classes render as one dense row each while today keeps the card list', str_contains($futureHtml, '<ol class="dzn-tp-class-list dzn-tp-class-list--rows">') && str_contains($classes_html, '<ol class="dzn-tp-class-list">'));
    $singleFutureHtml = $render('classes', $model(array('classes' => array($future), 'today_classes' => array(), 'next_classes' => array($future))));
    $check('the student filter is shown even with one future student', str_contains($singleFutureHtml, 'data-dzn-tp-student-filter-select') && str_contains($singleFutureHtml, '<option value="Student One">Student One</option>'));
    unset($_GET['tp-day']);
    $introModel = $model(array('classes' => array($booking, $lesson), 'intro_classes' => array($booking), 'today_classes' => array($lesson)));
    $introHtml = $render('classes', $introModel);
    $check('intro classes have their own section above today, independent of the date', str_contains($introHtml, 'tp-classes-intro') && str_contains($introHtml, 'کلاس‌های آشنایی') && strpos($introHtml, 'tp-classes-intro') < strpos($introHtml, 'tp-classes-today') && substr_count($introHtml, 'aria-labelledby="tp-class-title-') === 2);
    $check('home uses the simple welcome header without a Delnavazan brand link', str_contains($html, 'درود بر شما') && !str_contains($html, 'dzn-tp-appbar__brand') && !str_contains($html, 'صفحهٔ اصلی'));
    $check('teacher account support shows the Iran artistic-director contact', str_contains($html, 'مدیر هنری دلنوازان (ایران)') && str_contains($html, 'tel:+989101401910') && str_contains($html, '09101401910'));
    $check('classes render as an ordered list of labelled articles', substr_count($classes_html, '<ol class="dzn-tp-class-list">') === 1 && substr_count($classes_html, 'aria-labelledby="tp-class-title-') === 2 && str_contains($classes_html, 'id="tp-class-title-0"') && str_contains($classes_html, 'id="tp-class-title-1"'));
    $check('date and timezone are visible on a booking class that has no details panel', str_contains($classes_html, 'Sunday 4 October، 18:30 · Australia/Brisbane') && !str_contains($classes_html, 'id="tp-details-1"'));
    $check('lesson date badge and machine-readable start are rendered', str_contains($classes_html, 'class="dzn-tp-time-date">Sunday 4 October') && str_contains($classes_html, 'class="dzn-tp-time-date">Saturday 3 October') && str_contains($classes_html, 'datetime="2026-10-03T06:30:00Z"'));
    $check('the teacher timezone is labelled on the lessons section', substr_count($classes_html, 'class="dzn-timezone-label"') === 1 && str_contains($classes_html, 'Asia/Tehran'));
    $withStats = $render('home', $model(array('statistics' => array('active_students' => '8', 'upcoming' => '2', 'lessons_month' => '10', 'hours_month' => '5'))));
    $check('home and classes label the teacher timezone', str_contains($withStats, 'class="dzn-timezone-label"') && str_contains($withStats, 'Asia/Tehran'));
    $check('status is exposed as text for assistive technology', str_contains($classes_html, 'وضعیت: </span>کلاس آشنایی تأیید شده'));
    $check('details are collapsed by default and the toggle is wired with aria-controls', str_contains($classes_html, 'id="tp-details-0" class="dzn-tp-class-details" hidden') && str_contains($classes_html, 'aria-expanded="false" aria-controls="tp-details-0"'));
    $check('completed classes are available only in the collapsed history section', str_contains($classes_html, '<details class="dzn-tp-class-history">') && str_contains($classes_html, 'کلاس‌های گذشته') && str_contains($classes_html, 'Student Past'));
    // History is a snapshot of one occurrence. The model attaches live Term counters for the
    // current card only; a past row prints its own place in the Term instead of the same moving
    // "۲ از ۱۲ جلسه · ۱۰ جلسه باقی‌مانده" under every completed class of that Term.
    $bridge_source = (string) file_get_contents($theme . '/inc/platform-bridge.php');
    $check('a history row reports its own Term position, never the live Term counters',
        str_contains($bridge_source, 'function dzn_theme_platform_term_position_label(')
        && str_contains($bridge_source, "'term_progress_label' => \$class['term_position_label']")
        && !str_contains($bridge_source, "\$history_lesson['term_lesson_completed']"));
    $check('the live Term counters remain on the current class card', str_contains($bridge_source, 'جلسه باقی‌مانده') && str_contains($bridge_source, "'term_position_label' =>"));

    // 1d. The operator's follow-up to-do list lives in the Teacher portal, never in wp-admin.
    $followupNav = array(
        array('screen' => 'classes', 'label' => 'کلاس‌ها', 'url' => 'https://example.invalid/teacher-portal/?teacher-view=classes', 'current' => false),
        array('screen' => 'finance', 'label' => 'مالی', 'url' => 'https://example.invalid/teacher-portal/?teacher-view=finance', 'current' => false),
        array('screen' => 'settings', 'label' => 'تنظیمات', 'url' => 'https://example.invalid/teacher-portal/?teacher-view=settings', 'current' => false),
        array('screen' => 'followups', 'label' => 'پیگیری‌های نیما', 'url' => 'https://example.invalid/teacher-portal/?teacher-view=followups', 'current' => true),
    );
    $followupModel = $model(array(
        'screen' => 'followups', 'navigation' => $followupNav,
        'owner_followups' => array(
            'intros' => array(
                array('reference' => 'BR-1', 'learner' => 'Sara', 'instrument' => 'Setar', 'when' => 'شنبه ۲۹ آبان، ۱۸:۳۰', 'stage_key' => 'new', 'age' => '۲ روز پیش', 'contact' => '+98 912 555 0101', 'email' => 'sara@example.invalid', 'request_id' => 1),
                array('reference' => 'BR-2', 'learner' => 'Nobody', 'instrument' => 'Tar', 'when' => '', 'stage_key' => 'teacher_match', 'age' => '۱ ساعت پیش', 'contact' => '', 'email' => '', 'request_id' => 2),
            ),
            'onboarding' => array(array('name' => 'Maryam', 'state' => 'در انتظار بررسی شما', 'outstanding' => array('اطلاعات پروفایل کامل نیست'), 'phone' => '+98 912 000 0000')),
            'payments' => array(
                array('statement_id' => 11, 'teacher' => 'Nima', 'teacher_reference' => 'DZN-TCH-11', 'period' => 'آبان ۱۴۰۵', 'amount_minor' => 18500000, 'currency' => 'TOM', 'phone' => '+98 912 000 0001'),
                // An archived Teacher keeps an issued, unpaid statement: the row must stay on the
                // list, be marked as archived, and keep its payment action.
                array('statement_id' => 12, 'teacher' => 'Archived Teacher', 'teacher_reference' => 'DZN-TCH-12', 'period' => 'مهر ۱۴۰۵', 'amount_minor' => 5000000, 'currency' => 'AUD', 'phone' => '', 'archived' => true, 'archived_label' => 'مدرس آرشیوشده'),
            ),
            'failed' => array(),
        ),
    ));
    $followupHtml = $render('followups', $followupModel);
    $check('the follow-up screen is a Teacher portal to-do list with no admin navigation', str_contains($followupHtml, 'پیگیری‌های نیما') && str_contains($followupHtml, 'کلاس‌های آشنایی بدون مدرس') && str_contains($followupHtml, 'مدرس‌هایی که پرونده‌شان کامل نشده') && str_contains($followupHtml, 'پرداخت به مدرس‌ها') && !str_contains($followupHtml, 'admin.php?page=dzn-'));
    $check('the follow-up screen offers call and SMS actions for the Teacher', str_contains($followupHtml, 'href="tel:+989120000000"') && str_contains($followupHtml, 'href="sms:+989120000001"'));
    $check('the follow-up intro list carries the learner contact so the operator can reach them', str_contains($followupHtml, 'href="tel:+989125550101"') && str_contains($followupHtml, 'href="sms:+989125550101"') && str_contains($followupHtml, 'href="mailto:sara@example.invalid"') && str_contains($followupHtml, 'sara@example.invalid'));
    $check('a follow-up intro row without contact details renders no empty action block', substr_count($followupHtml, 'class="dzn-tp-followup-actions"') === 3);
    $check('the follow-up payment posts through the guarded front-end action', str_contains($followupHtml, 'value="dzn_owner_followup_payment"') && str_contains($followupHtml, 'name="command_key"') && str_contains($followupHtml, 'name="payment_at"') && str_contains($followupHtml, '_wpnonce'));
    $check('an archived Teacher with an unpaid statement stays on the list, marked and payable', str_contains($followupHtml, 'Archived Teacher') && str_contains($followupHtml, 'مدرس آرشیوشده') && str_contains($followupHtml, 'name="statement_id" value="12"') && str_contains($followupHtml, 'name="statement_id" value="11"'));
    $GLOBALS['dzn_test_can_disburse'] = false;
    $followupWithoutDisbursement = $render('followups', $followupModel);
    $check('the follow-up payment form is hidden when the operator lacks statement disbursement authority', !str_contains($followupWithoutDisbursement, 'dzn_owner_followup_payment') && !str_contains($followupWithoutDisbursement, 'name="statement_id"') && str_contains($followupWithoutDisbursement, 'ثبت پرداخت به اختیار پرداخت صورت‌حساب معلم نیاز دارد'));
    $GLOBALS['dzn_test_can_disburse'] = true;

    // 1c. Attendance confirmation is a fallback: Meet-confirmed classes must not show it.
    $autoClass = $class(array('completion_available' => false, 'completion_completed' => false, 'completion_claimed' => false, 'temporal_state' => 'ended', 'attendance_evidence' => array('state' => 'confirmed', 'minutes' => 25, 'threshold_minutes' => 20, 'reason' => 'overlap_confirmed')));
    $autoHtml = $render('classes', $model(array('classes' => array($autoClass), 'today_classes' => array($autoClass))));
    $check('a Meet-confirmed class hides the manual confirmation block', ! str_contains($autoHtml, 'تأیید برگزاری و حضور') && str_contains($autoHtml, 'data-dzn-auto-confirmed') && str_contains($autoHtml, 'نیازی به تأیید دستی نیست'));
    $manualHtml = $render('classes', $model(array('classes' => array($lesson), 'today_classes' => array($lesson))));
    $check('the manual confirmation block stays when automation could not confirm', str_contains($manualHtml, 'تأیید برگزاری و حضور') && str_contains($manualHtml, '>تأیید برگزاری و حضور</button>'));
    $expiredClass = $class(array('completion_available' => false, 'completion_window_expired' => true, 'temporal_state' => 'ended', 'completion_message' => 'مهلت ثبت دستی این کلاس (۷ روز پس از پایان) گذشته است؛ برای اصلاح با پشتیبانی تماس بگیرید.'));
    $expiredHtml = $render('classes', $model(array('classes' => array($expiredClass), 'today_classes' => array($expiredClass))));
    $check('an expired manual window explains itself without a form', str_contains($expiredHtml, 'تأیید برگزاری و حضور') && str_contains($expiredHtml, 'مهلت ثبت دستی این کلاس') && ! str_contains($expiredHtml, '>تأیید برگزاری و حضور</button>'));

    // 1b. Optional display fields and per-row resilience.
    $optionalNote = $class(array('previous_private_note' => ''));
    $check('an absent optional private note is accepted', dzn_theme_teacher_portal_class_valid($optionalNote));
    $check('optional private note does not weaken the home model', dzn_theme_teacher_portal_validate_model($model(array('classes' => array($optionalNote), 'today_classes' => array($optionalNote), 'calendar' => array())), 'home'));
    $malformedClass = $class(array('ref' => ''));
    $mixed = $model(array('classes' => array($malformedClass, $lesson), 'today_classes' => array($malformedClass, $lesson), 'calendar' => array(array('day' => 'Sunday 4 October', 'time' => '18:30', 'label' => 'Setar · Neda', 'state' => 'intro'))));
    $check('one malformed class does not disable the whole teacher home', dzn_theme_teacher_portal_validate_model($mixed, 'home'));
    $mixedHtml = $render('home', $mixed);
    $check('a malformed class is reported safely while healthy classes still render', str_contains($mixedHtml, 'اطلاعات این کلاس کامل یا معتبر نیست') && str_contains($mixedHtml, 'Student One') && substr_count($mixedHtml, 'aria-labelledby="tp-class-title-') === 2);
    $malformedCalendar = $mixed;
    $malformedCalendar['calendar'] = array(array('day' => '', 'time' => '', 'label' => '', 'state' => 'regular'));
    $check('one malformed calendar row does not disable the whole teacher home', dzn_theme_teacher_portal_validate_model($malformedCalendar, 'home'));
    $check('the removed calendar card cannot leak a malformed row into the classes screen', !str_contains($render('classes', $malformedCalendar), 'اطلاعات این رویداد معتبر نیست'));

    // 2. Classroom actions: one branded Google Meet entry link; no LiveKit surface remains.
    $check('lesson action opens the branded entry page with lesson and schedule identifiers', str_contains($classes_html, 'href="https://example.invalid/music-classroom/?lesson_uid=LESSON-UID&amp;schedule_version_uid=SCHEDULE-UID"') && str_contains($classes_html, '>ورود به کلاس Google Meet</a>'));
    $check('the component never posts to a retired LiveKit boundary', !str_contains($classes_html, 'livekit') && !str_contains($classes_html, 'ورود با گوگل میت'));
    $joined = $render('classes', $model(array('classes' => array($class(array('start_available' => true, 'confirmation_uid' => 'CONF-UID', 'lesson_uid' => '', 'schedule_version_uid' => '', 'details_available' => false, 'join_action_url' => 'https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_join_booking_class', 'join_nonce' => 'nonce-booking-join'))), 'today_classes' => array($class(array('start_available' => true, 'confirmation_uid' => 'CONF-UID', 'lesson_uid' => '', 'schedule_version_uid' => '', 'details_available' => false, 'join_action_url' => 'https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_join_booking_class', 'join_nonce' => 'nonce-booking-join'))))));
    $check('booking action opens the entry page with only the confirmation identifier', str_contains($joined, 'confirmation_uid=CONF-UID') && !str_contains($joined, 'lesson_uid='));
    $check('join is never offered when the backend has not authorised it', !str_contains(substr($classes_html, (int) strpos($classes_html, 'id="tp-class-title-1"'), 900), 'ورود به کلاس Google Meet'));
    $check('unavailable start explains the state without a fake join action', str_contains($classes_html, 'ورود به کلاس از ۳۰ دقیقه پیش از شروع فعال می‌شود.'));
    $generic = $render('home', $model(array('classes' => array($class()), 'today_classes' => array($class()))));
    $check('a lesson that cannot start still explains why', str_contains($generic, 'زمان ورود نرسیده یا دسترسی امن برای این کلاس تأیید نشده است.'));
    $check('the disruptive delivery-issue action is removed', ! str_contains($classes_html, 'nonce-issue') && ! str_contains($classes_html, 'گزارش مشکل در برگزاری کلاس'));
    $check('expanded today class includes attendance, contact and term progress', str_contains($html, 'تأیید برگزاری و حضور') && str_contains($html, 'واتس‌اپ:') && str_contains($html, '۴ از ۱۲ جلسه · ۸ جلسه باقی‌مانده') && str_contains($html, 'ورود به کلاس Google Meet'));
    $check('the completion form is gated by an ended, actionable occurrence', str_contains($html, 'completion_available') === false && str_contains($html, 'name="lesson_uid" value="LESSON-UID"') && str_contains($html, 'data-dzn-tp-busy-label="در حال ثبت گزارش…"'));
    $check('real forms opt into busy-state handling', substr_count($html, 'data-dzn-tp-submit') >= 1 && str_contains($html, 'data-dzn-tp-busy-label="در حال ثبت گزارش…"'));
    $completedClass = $class(array('completion_available' => false, 'completion_completed' => true, 'state' => 'ended', 'status' => 'تکمیل‌شده', 'completion_message' => 'این کلاس تکمیل شده است و فرم گزارش برگزاری برای آن نمایش داده نمی‌شود.'));
    $completedHtml = $render('home', $model(array('today_classes' => array($completedClass))));
    $check('a completed class never renders the completion form again', ! str_contains($completedHtml, 'action="https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_report_delivery"') && ! str_contains($completedHtml, 'تأیید برگزاری و حضور'));
    $claimedClass = $class(array('completion_available' => false, 'completion_claimed' => true, 'state' => 'ended', 'status' => 'گزارش ثبت شده — در انتظار بررسی', 'completion_message' => 'گزارش برگزاری این کلاس ثبت شده و در انتظار بررسی مدیر است.'));
    $claimedHtml = $render('home', $model(array('today_classes' => array($claimedClass))));
    $check('a claimed class is non-actionable but still visible', str_contains($claimedHtml, 'گزارش ثبت شده — در انتظار بررسی') && ! str_contains($claimedHtml, 'name="lesson_uid" value="LESSON-UID"') && ! str_contains($claimedHtml, 'تأیید برگزاری و حضور'));

    // 3. Booking acceptance is preserved and gains an honest in-progress state.
    $classesAttn = $render('classes', $model(array('attention' => array($request()))));
    $check('pending booking requests stay visible on the default classes screen', str_contains($classesAttn, 'id="tp-attention"') && str_contains($classesAttn, 'name="delivery_uid" value="DELIVERY-UID"') && str_contains($classesAttn, 'name="decision" value="accept"'));
    $check('pending booking requests show the dynamic deadline and countdown without a 24-hour label', str_contains($classesAttn, 'data-dzn-response-deadline="2026-11-05T10:00:00Z"') && str_contains($classesAttn, 'data-dzn-response-countdown') && !str_contains($classesAttn, 'مهلت پاسخ: ۲۴ ساعت'));
    $check('the deadline sentence is generated for the teacher timezone and calendar', str_contains($classesAttn, 'تا سه‌شنبه ۱۹ آبان ۱۴۰۵، ساعت ۱۳:۴۹ فرصت دارید به این درخواست پاسخ دهید.'));
    $check('the card shows the student, instrument and Persian country name', str_contains($classesAttn, 'Neda · سه‌تار · استرالیا'));
    $check('all preferences are visible with explicit green and yellow labels', substr_count($classesAttn, 'name="requested_time_id"') === 2 && str_contains($classesAttn, 'هماهنگ با برنامهٔ شما') && str_contains($classesAttn, 'خارج از برنامهٔ زمانی شما') && str_contains($classesAttn, 'زمان‌های پیشنهادی هنرجو'));
    $check('the availability caption permits yellow preferences without a second confirmation', str_contains($classesAttn, 'زمان‌های سبز با برنامهٔ زمانی شما هماهنگ هستند') && str_contains($classesAttn, 'می‌توانید آن‌ها را نیز انتخاب و تأیید کنید'));
    $expiredAttn = $render('home', $model(array('attention' => array($request(array('response_expired' => true, 'response_remaining_seconds' => 0, 'response_remaining_label' => 'مهلت پاسخ گذشته است'))))));
    $check('an expired booking request hides its actions and explains reassignment', str_contains($expiredAttn, 'مهلت پاسخ گذشته است') && str_contains($expiredAttn, 'مدرس در دسترس بعدی') && !str_contains($expiredAttn, 'name="decision" value="accept"'));
    $attn = $render('home', $model(array('attention' => array($request()))));
    $check('accept and decline forms keep nonce, response key, delivery uid and decision', substr_count($attn, 'name="_wpnonce" value="nonce-response"') === 2 && substr_count($attn, 'name="response_key" value="11111111-2222-4333-8444-555555555555"') === 2 && substr_count($attn, 'name="delivery_uid" value="DELIVERY-UID"') === 2 && str_contains($attn, 'name="decision" value="accept"') && str_contains($attn, 'name="decision" value="decline"'));
    $check('acceptance is direct and the accept control starts disabled until a preference is chosen', str_contains($attn, 'data-dzn-tp-intro-accept') && str_contains($attn, 'data-dzn-tp-accept') && str_contains($attn, 'disabled>تأیید درخواست') && str_contains($attn, 'برای تأیید، یکی از زمان‌های پیشنهادی را انتخاب کنید.'));
    $check('rejection requires a reason inside the card, not a dialog', str_contains($attn, 'دلیل رد درخواست') && str_contains($attn, 'زمان‌های پیشنهادی مناسب نیست') && str_contains($attn, 'دلیل دیگر') && !str_contains($attn, 'aria-haspopup="dialog"'));
    $check('acceptance shows progress while Calendar and Meet are created', str_contains($attn, 'data-dzn-tp-busy-label="در حال ساخت رویداد و پیوند Meet… لطفاً صفحه را نبندید"') && str_contains($attn, 'role="status" aria-live="polite"'));
    $inform = $render('home', $model(array('attention' => array($request(array('authoritative_request' => false))))));
    $section = static function (string $html, string $id): string { $start = strpos($html, 'aria-labelledby="' . $id . '"'); $end = strpos($html, '</section>', (int) $start); return (string) substr($html, (int) $start, $end - (int) $start); };
    $informed = $section($inform, 'tp-attention');
    $check('a non-authoritative item offers no action and says so', str_contains($informed, 'dzn-tp-attention-card') && !str_contains($informed, '<dialog') && !str_contains($informed, 'data-dzn-tp-open') && !str_contains($informed, 'name="decision"') && str_contains($informed, 'فقط برای اطلاع نمایش داده می‌شود'));

    $openRequest = array(
        'ref' => 'open-REQUEST-UID', 'action_available' => true, 'authoritative_request' => true, 'state' => 'intro_open_request',
        'title' => 'درخواست جدید کلاس آشنایی', 'context' => 'Neda · Setar · استرالیا', 'student_name' => 'Neda', 'instrument' => 'سه‌تار', 'country_label' => 'استرالیا',
        'message' => 'این فرصت هنوز به مدرسی واگذار نشده است.', 'due' => 'فرصت آزاد · بدون مدرس', 'primary' => 'تأیید درخواست', 'secondary' => 'رد درخواست',
        'request_uid' => 'REQUEST-UID', 'opportunity' => true,
        'requested_preferences' => array(
            array('id' => 31, 'label' => 'Saturday 3 October، 10:00', 'coverage' => 'outside', 'tone' => 'outside', 'coverage_label' => 'خارج از برنامهٔ زمانی شما', 'available' => false, 'offered' => false),
            array('id' => 32, 'label' => 'Sunday 4 October، 11:00', 'coverage' => 'preferred', 'tone' => 'available', 'coverage_label' => 'هماهنگ با برنامهٔ شما', 'available' => true, 'offered' => false),
        ),
        'claim_action_url' => 'https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_booking_claim', 'claim_nonce' => 'nonce-claim',
    );
    $openClasses = $render('classes', $model(array('open_requests' => array($openRequest))));
    $openHome = $render('home', $model(array('open_requests' => array($openRequest))));
    $check('unassigned opportunities render at the bottom of classes only', str_contains($openClasses, 'id="tp-open-requests"') && str_contains($openClasses, 'درخواست‌های بدون پاسخ') && str_contains($openClasses, 'این درخواست‌ها هنوز به مدرسی واگذار نشده‌اند') && !str_contains($openHome, 'id="tp-open-requests"'));
    $check('an opportunity is visually distinguished and labelled as unassigned', str_contains($openClasses, 'is-opportunity') && str_contains($openClasses, 'اولویت‌های هنرجو'));
    $check('opportunity cards show all preferences without a 24-hour countdown', str_contains($openClasses, 'name="requested_time_id" value="31"') && str_contains($openClasses, 'name="requested_time_id" value="32"') && !str_contains($openClasses, 'data-dzn-response-countdown') && str_contains($openClasses, 'درخواست‌های بدون پاسخ'));
    $check('unmatched claim form posts its nonce, request and selected preference', str_contains($openClasses, 'action="https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_booking_claim"') && str_contains($openClasses, 'name="_wpnonce" value="nonce-claim"') && str_contains($openClasses, 'name="request_uid" value="REQUEST-UID"') && str_contains($openClasses, 'name="claim_key"'));
    $check('unmatched claim never reuses the delivered-request form', !str_contains($openClasses, 'name="delivery_uid"') && str_contains($openClasses, 'name="decision" value="accept"') && str_contains($openClasses, 'name="decision" value="decline"'));

    $absence = array(
        'ref' => 'ABS-1', 'action_available' => true, 'state' => 'student_absence',
        'title' => 'اطلاع غیبت هنرجو', 'context' => 'Student One · Setar',
        'message' => 'با هنرجو هماهنگ کنید و زمان جایگزین را ثبت کنید.', 'due' => 'هماهنگی برای زمان جایگزین', 'primary' => 'تغییر زمان کلاس',
        'lesson_uid' => 'LESSON-ABS', 'schedule_version_uid' => 'SCH-ABS', 'reschedule_available' => true,
        'reschedule_action_url' => 'https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_propose_reschedule',
        'reschedule_nonce' => 'nonce-reschedule', 'reschedule_timezone' => 'Asia/Tehran',
        'reschedule_calendar' => 'gregorian', 'reschedule_current' => 'Saturday 3 October، 10:00',
    );
    $absenceHtml = $render('home', $model(array('attention' => array($absence))));
    $check('absence pending task opens the reschedule form for the exact lesson', str_contains($absenceHtml, 'dzn-tp-reschedule') && str_contains($absenceHtml, 'action="https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_propose_reschedule"') && str_contains($absenceHtml, 'name="lesson_uid" value="LESSON-ABS"') && str_contains($absenceHtml, 'name="schedule_version_uid" value="SCH-ABS"'));

    $declined = array(
        'ref' => 'DEC-1', 'action_available' => true, 'state' => 'reschedule_declined',
        'title' => 'زمان پیشنهادی رد شد', 'context' => 'Student One · Setar',
        'message' => 'با هنرجو صحبت کنید و زمان تازه‌ای پیشنهاد دهید.', 'due' => 'نیازمند زمان تازه', 'primary' => 'ارسال زمان تازه',
        'lesson_uid' => 'LESSON-DEC', 'schedule_version_uid' => 'SCH-DEC', 'reschedule_available' => true,
        'reschedule_action_url' => 'https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_propose_reschedule',
        'reschedule_nonce' => 'nonce-declined', 'reschedule_timezone' => 'Asia/Tehran',
        'reschedule_calendar' => 'gregorian', 'reschedule_current' => 'Saturday 3 October، 10:00',
    );
    $declinedHtml = $render('home', $model(array('attention' => array($declined))));
    $check('rejected reschedule task opens a fresh-time form', str_contains($declinedHtml, 'زمان پیشنهادی رد شد'));
    $check('rejected reschedule task posts the exact lesson and schedule', str_contains($declinedHtml, 'name="lesson_uid" value="LESSON-DEC"') && str_contains($declinedHtml, 'name="schedule_version_uid" value="SCH-DEC"'));

    // 4. No fake actions or demo data in production, even if a model claims to be a demo.
    $demoModel = $model(array('is_demo' => true, 'attention' => array($request(array('authoritative_request' => false, 'state' => 'student_absence'))), 'classes' => array($class(array('start_available' => true))), 'today_classes' => array($class(array('start_available' => true))), 'calendar' => array(array('day' => 'Mon', 'time' => '09:00', 'label' => 'x', 'state' => 'regular'))));
    foreach (array('real model' => $homeModel, 'model flagged demo in production' => $demoModel) as $label => $m) {
        $out = $render('home', $m);
        $check("production render ($label) has no presentation-only controls", !str_contains($out, 'data-dzn-tp-presentation') && !str_contains($out, '<textarea') && !str_contains($out, 'این کنترل فقط پیش‌نمایش') && !str_contains($out, 'روز قبل') && !str_contains($out, 'هفتهٔ بعد') && !str_contains($out, 'درخواست بررسی زمان') && !str_contains($out, 'در آینده اینجا'));
    }
    $GLOBALS['dzn_env'] = 'local';
    $preview = $render('home', $demoModel);
    $check('non-production preview keeps its clearly-labelled preview controls', str_contains($preview, 'data-dzn-tp-presentation') && str_contains($preview, '<textarea') && str_contains($preview, 'پیش‌نمایش نمایشی'));
    $GLOBALS['dzn_env'] = 'production';
    dzn_theme_teacher_portal_context($model());

    // 5. Actionable empty states.
    $empty = $render('home', $model());
    $empty_classes = $render('classes', $model());
    $check('empty today explains itself while empty attention is hidden', str_contains($empty, 'کلاسی برای امروز ثبت نشده است') && ! str_contains($empty, 'کلاس‌های آینده') && ! str_contains($empty, 'id="tp-attention"') && ! str_contains($empty, 'اکنون کار فوری‌ای ندارید') && 1 === preg_match_all('/class="dzn-tp-empty-state(?:"| )/', $empty));
    $check('empty classes explain themselves without a calendar card', str_contains($empty_classes, 'کلاسی برای امروز ثبت نشده است') && !str_contains($empty_classes, 'کلاسی برای روزهای آینده ثبت نشده است') && !str_contains($empty_classes, 'رویدادی در تقویم پیش رو نیست') && 1 === preg_match_all('/class="dzn-tp-empty-state(?:"| )/', $empty_classes));
    $check('empty classes point the Teacher at availability without a button', str_contains($empty_classes, 'با افزایش زمان‌های در دسترس') && !str_contains($empty_classes, 'بررسی زمان‌های در دسترس'));

    // 6. Outcome and error states reach the teacher; arbitrary query text never does.
    $_GET = array('dzn_notice' => dzn_theme_teacher_portal_response_notice_allowlist()[3], 'dzn_error' => '0');
    $ok = $render('home', $model());
    $check('allowlisted acceptance outcome is shown as a status', str_contains($ok, 'class="dzn-tp-notice is-success" role="status">' . esc_html(dzn_theme_teacher_portal_response_notice_allowlist()[3])));
    $_GET = array('dzn_notice' => dzn_theme_teacher_portal_response_notice_allowlist()[2], 'dzn_error' => '1');
    $bad = $render('home', $model());
    $check('failed classroom creation is shown as an alert', str_contains($bad, 'role="alert"') && str_contains($bad, 'ساخت کلاس Google Meet کامل نشد'));
    $_GET = array('dzn_notice' => 'Call 0400 000 000 to claim your prize', 'dzn_error' => '0');
    $spoof = $render('home', $model());
    $check('arbitrary notice text from a crafted link is not rendered', !str_contains($spoof, 'Call 0400') && !str_contains($spoof, 'dzn-tp-notice'));
    $_GET = array('class_status' => 'join_unavailable');
    $join = $render('home', $model());
    $check('join-unavailable redirect is announced as an alert', str_contains($join, 'role="alert">پیوند امن Meet در دسترس نیست'));
    $_GET = array('class_status' => 'delivery_issue_recorded');
    $recorded = $render('home', $model());
    $check('recorded delivery issue is announced as a status', str_contains($recorded, 'role="status">گزارش مشکل برگزاری کلاس ثبت شد.'));
    $_GET = array('dzn_notice' => dzn_theme_teacher_portal_response_notice_allowlist()[0]);
    $check('outcome notices are home-screen only', dzn_theme_teacher_portal_notices('finance') === array());
    $_GET = array();
    $controller = (string) file_get_contents($root . '/platform/src/Portals/TeacherBookingResponseController.php');
    preg_match_all("/'([^']*[\\x{0600}-\\x{06FF}][^']*)'/u", $controller, $found);
    $check('every outcome message the controller can issue is allowlisted', $found[1] !== array() && !array_diff($found[1], dzn_theme_teacher_portal_response_notice_allowlist()));
    $claimController = (string) file_get_contents($root . '/platform/src/Portals/TeacherBookingClaimController.php');
    preg_match_all("/'([^']*[\\x{0600}-\\x{06FF}][^']*)'/u", $claimController, $claimFound);
    $check('every unmatched claim notice reuses an allowlisted message', $claimFound[1] !== array() && !array_diff($claimFound[1], dzn_theme_teacher_portal_response_notice_allowlist()));
    $rescheduleController = (string) file_get_contents($root . '/platform/src/Portals/LessonRescheduleController.php');
    $teacherMessages = substr($rescheduleController, (int) strpos($rescheduleController, 'private static function teacher_message'), (int) strpos($rescheduleController, 'private static function student_message') - (int) strpos($rescheduleController, 'private static function teacher_message'));
    preg_match_all("/'([^']*[\\x{0600}-\\x{06FF}][^']*)'/u", $teacherMessages, $rescheduleFound);
    $check('every reschedule or availability refusal is allowlisted', $rescheduleFound[1] !== array() && !array_diff($rescheduleFound[1], dzn_theme_teacher_portal_response_notice_allowlist()));

    // 7. Unavailable and error states give a real next step.
    $signedOut = $render('home', array('available' => false, 'state' => 'signed_out', 'screen' => 'home'));
    $check('signed-out state links to sign-in', str_contains($signedOut, 'href="https://example.invalid/login?redirect_to=https://example.invalid/teacher-portal/">ورود به حساب'));
    $error = $render('home', array('available' => false, 'state' => 'error', 'screen' => 'home'));
    $check('error state is an alert with a retry link', str_contains($error, 'role="alert"') && str_contains($error, 'تلاش دوباره'));
    $onboarding = $render('home', array('available' => false, 'state' => 'onboarding_required', 'screen' => 'home'));
    $check('onboarding-required state links to the wizard', str_contains($onboarding, 'teacher-view=onboarding">ادامهٔ شروع همکاری'));
    $notLinked = $render('home', array('available' => false, 'state' => 'not_linked', 'screen' => 'home'));
    $check('not-linked state links to the canonical invitation route instead of inventing an action', str_contains($notLinked, 'href="https://example.invalid/teacher-invitation/">ثبت دعوت‌نامهٔ همکاری') && str_contains($notLinked, 'صفحهٔ اصلی') && !str_contains($notLinked, 'teacher-portal/invitation'));

    // 8. Source guards: boundary, accessibility and assets.
    $parts = array();
    foreach (array('classes', 'attention', 'open-requests', 'calendar', 'shell', 'help') as $p) { $parts[$p] = (string) file_get_contents($theme . "/template-parts/teacher-portal/$p.php"); }
    $joined_src = implode("\n", $parts) . (string) file_get_contents($theme . '/inc/teacher-portal.php');
    $check('presentation reads no tables, calls no provider and creates no domain state', !preg_match('/\$wpdb|wp_remote_|curl_|Delnavazan\\\\Platform|platform_outbox|update_option|update_user_meta/', $joined_src));

    $routes_src = (string) file_get_contents($theme . '/inc/routes.php');
    $payment_src = (string) file_get_contents(dirname(__DIR__, 2) . '/platform/src/Portals/OwnerFollowupPaymentController.php');
    $check('the follow-up screen is available only to the operator identity', str_contains($routes_src, "\$screens[] = 'followups'") && str_contains($routes_src, 'OwnerFollowupAuthority') && str_contains($routes_src, 'isOperator()'));
    $check('the follow-up payment stays in the platform, nonced and guarded', str_contains($payment_src, 'check_admin_referer') && str_contains($payment_src, 'OwnerFollowupAuthority::isOperator') && str_contains($payment_src, 'TeacherStatementPaymentService') && str_contains($payment_src, "'teacher-view' => 'followups'"));
    $check('the follow-up screen offers no route into wp-admin pages', !str_contains($followupHtml, 'admin.php?page='));    $bridge = (string) file_get_contents($theme . '/inc/platform-bridge.php');
    $check('view model supplies locale-aware date, UTC start and one teacher timezone for every lesson', str_contains($bridge, "'date' => dzn_theme_platform_calendar_time") && str_contains($bridge, "'starts_at_utc' => (string)") && str_contains($bridge, "'timezone' => \$class_timezone") && str_contains($bridge, "'teacher_timezone' => \$teacher_timezone") && str_contains($bridge, "dzn_theme_platform_teacher_day_window"));
    $check('manual completion is bounded by the seven-day rule', str_contains($bridge, 'ManualAttendanceWindowRule::open') && str_contains($bridge, 'مهلت ثبت دستی'));
    $check('teacher notices distinguish automatic and already-recorded outcomes', str_contains($joined_src, 'class_auto_recorded') && str_contains($joined_src, 'class_already_recorded') && str_contains($joined_src, 'manual_window_expired'));
    $check('recent recorded intro outcomes expose the automatic source', str_contains($bridge, 'post_intro_recorded_outcomes') && str_contains($bridge, 'ثبت خودکار از شواهد Google Meet') && str_contains((string) file_get_contents($theme . '/template-parts/teacher-portal/post-intro-outcomes.php'), 'source_key'));
    $check('canonical term lessons fall back from empty display reference to lesson UID', str_contains($bridge, 'reference_code') && str_contains($bridge, 'lesson_uid') && str_contains($bridge, "if ( '' === \$reference )"));
    $check('shell never echoes an arbitrary dzn_notice query value', !str_contains($parts['shell'], "\$_GET['dzn_notice']") && str_contains($parts['shell'], 'dzn_theme_teacher_portal_notices'));
    $js = (string) file_get_contents($theme . '/assets/js/teacher-portal.js');
    $check('script disables the whole scope after submit, restores on bfcache return, and keeps the server as authority', str_contains($js, 'form[data-dzn-tp-submit]') && str_contains($js, "'pageshow'") && str_contains($js, 'setTimeout(() => scopeButtons(form)') && str_contains($js, 'event.persisted') && !str_contains($js, 'fetch(') && !str_contains($js, 'XMLHttpRequest'));
    $check('toggle swaps its label and keeps aria-expanded in sync', str_contains($js, 'dznTpLabelOpen') && str_contains($js, "setAttribute('aria-expanded'"));
    $accountSource = (string) file_get_contents($theme . '/template-parts/teacher-portal/account.php');
    $check('settings reuses booking instrument thumbnails with selected colour state', str_contains($accountSource, 'dzn-tp-instrument-grid') && str_contains($accountSource, 'is-selected') && str_contains($accountSource, 'dzn_theme_instrument_image($instrument_name)') && str_contains($accountSource, 'width="80" height="80"'));
    $check('settings renders one instrument-aware interactive planner with Golden Hour and gap guidance', str_contains($accountSource, "'availability-planner'") && !str_contains($accountSource, 'روزهای تعطیل و تاریخ‌های استثنایی') && !str_contains($accountSource, 'ظرفیت هفتگی'));
    $check('the accepting-students section is removed', ! str_contains($accountSource, 'tp-accepting') && ! str_contains($accountSource, 'پذیرش هنرجو'));
    $check('empty attention is not rendered', str_contains($parts['attention'], 'if ( ! $items ) { return; }'));
    $css = (string) file_get_contents($theme . '/assets/css/teacher-portal.css');
    $check('stylesheet covers mobile, forced colours, reduced motion and screen-reader text', str_contains($css, 'max-width:35rem') && str_contains($css, 'forced-colors:active') && str_contains($css, 'prefers-reduced-motion') && str_contains($css, '.dzn-tp-sr{'));
    if (trim((string) shell_exec('command -v node 2>/dev/null')) !== '') {
        exec('node --check ' . escapeshellarg($theme . '/assets/js/teacher-portal.js') . ' 2>&1', $out, $code);
        $check('teacher-portal.js parses', 0 === $code);
    }

    if ($failures) { throw new RuntimeException('Teacher portal presentation contract failed: ' . implode('; ', $failures)); }
    echo "Teacher portal presentation contract passed\n";
}
