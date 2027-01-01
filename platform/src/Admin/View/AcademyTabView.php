<?php
namespace Delnavazan\Platform\Admin\View;

use Delnavazan\Platform\Admin\Controller\AcademyTabController;
use Delnavazan\Platform\Admin\Controller\SupportViewController;
use Delnavazan\Platform\Core\Application\AcademyClock;
use Delnavazan\Platform\Core\Application\AcademyTableSort;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationCopyResolver;

/**
 * Presentation for the Enrolments tab.
 *
 * This is a single-page ledger. It does not borrow the layout of the Overview:
 * one shared table shape carries the three introduction sections, and a second
 * shape carries running enrolments. Booked introduction rows carry their own
 * total-override commands and in-page dialogs.
 */
final class AcademyTabView {
    /**
     * The reviewed continuation message. It is composed in the page and handed to
     * WhatsApp; nothing here sends a notification or claims delivery.
     */
    private const WHATSAPP_TEMPLATE = <<<'TXT'
# دلنوازان | آماده‌اید یادگیری موسیقی را ادامه دهید؟

درود {{name}} عزیز،

خوشحالیم که جلسه آشنایی شما با استاد {{teacher}} برای کلاس «{{course}}» برگزار شد.

اگر مایل به ادامه همکاری با همین مدرس هستید، می‌توانید به‌راحتی ثبت‌نام خود را تکمیل کنید.

### مراحل ثبت‌نام و شروع کلاس‌ها

**۱. ورود به حساب کاربری**

از طریق لینک زیر وارد حساب کاربری خود شوید و به بخش پرداخت بروید:

{{portal_url}}

**۲. انتخاب روش پرداخت**

شما می‌توانید هزینه دوره ۱۲ جلسه‌ای را به یکی از دو روش زیر پرداخت کنید:

- پرداخت کامل هزینه دوره ۱۲ جلسه‌ای
- پرداخت هزینه دوره در دو قسط

**۳. فعال شدن دوره و برنامه کلاس‌ها**

بلافاصله پس از تکمیل پرداخت، دوره جدید شما به‌صورت خودکار در حساب کاربری فعال می‌شود و فهرست ۱۲ جلسه در اختیارتان قرار می‌گیرد.

### برنامه کلاس‌های شما

کلاس‌های دوره جدید به‌صورت پیش‌فرض با همان مدرس، در همان روز و ساعت جلسه آشنایی برنامه‌ریزی می‌شوند.

اگر بخواهید روز یا ساعت کلاس را تغییر دهید، می‌توانید مستقیماً با مدرس خود هماهنگ کنید.

### همراه شما در طول دوره

- در هر دوره ۱۲ جلسه‌ای، امکان استفاده از دو جلسه جبرانی را دارید.
- جلسات جبرانی استفاده‌نشده به دوره بعد منتقل نمی‌شوند.
- اگر درباره برنامه کلاس‌ها، ثبت‌نام، پرداخت یا هر موضوع دیگری سؤالی داشتید، می‌توانید مستقیماً با پشتیبانی دلنوازان در ارتباط باشید.

**برای تکمیل ثبت‌نام و شروع دوره، از اینجا وارد حساب کاربری خود شوید:**

{{portal_url}}

اگر در هر مرحله به راهنمایی نیاز داشتید یا سؤالی دارید، از طریق واتساپ با ما در ارتباط باشید. با خوشحالی کمکتان می‌کنیم.

[مشاهده شرایط و قوانین کامل دوره](https://delnavazan.com/)

با مهر،
تیم دلنوازان

دلنوازان؛ پلی برای یادگیری موسیقی ایرانی برای ایرانیان دور از وطن
TXT;

    /**
     * The reviewed continuation copy through the existing template authority.
     *
     * The page still only composes text: it never sends. A published WhatsApp copy for the
     * post-intro invitation event wins; the reviewed fallback above is used when no version or
     * no complete rendering is available.
     */
    private static function messageTemplate(): string {
        $fallback = array('subject' => '', 'body' => self::WHATSAPP_TEMPLATE);
        $variables = array(
            'name' => '{{name}}',
            'teacher' => '{{teacher}}',
            'course' => '{{course}}',
            'portal_url' => '{{portal_url}}',
        );
        try {
            $copy = NotificationCopyResolver::message(
                'post_intro.invitation.student',
                'whatsapp',
                NotificationCatalogue::PRIMARY_LOCALE,
                $variables,
                $fallback
            );
            $body = trim((string) ($copy['body'] ?? ''));
            return $body !== '' ? $body : self::WHATSAPP_TEMPLATE;
        } catch (\Throwable) {
            return self::WHATSAPP_TEMPLATE;
        }
    }

    /**
     * The reviewed "a Teacher is ready for you" copy, resolved through the same template
     * authority. The page only composes text: it never sends. The waiting-list booking dialog
     * prefills this so the operator can message the Student before confirming.
     */
    private static function waitingMessageTemplate(): string {
        $fallback = array('subject' => '', 'body' => "درود {{name}} عزیز،\nمدرس مناسبی برای کلاس آشنایی «{{course}}» شما پیدا شد.\nپیشنهاد ما: {{when}} با {{teacher}}.\nاگر زمان دیگری را ترجیح می‌دهید، به ما اطلاع دهید تا هماهنگ کنیم.\nدلنوازان");
        $variables = array(
            'name' => '{{name}}',
            'teacher' => '{{teacher}}',
            'course' => '{{course}}',
            'when' => '{{when}}',
            'portal_url' => '{{portal_url}}',
        );
        try {
            $copy = NotificationCopyResolver::message(
                'booking.waiting_list_match_found.student',
                'whatsapp',
                NotificationCatalogue::PRIMARY_LOCALE,
                $variables,
                $fallback
            );
            $body = trim((string) ($copy['body'] ?? ''));
            return $body !== '' ? $body : $fallback['body'];
        } catch (\Throwable) {
            return $fallback['body'];
        }
    }

    /**
     * @param array<string,mixed>|null $intros null when the actor may not read introductions
     * @param list<array<string,mixed>>|null $enrolments null when the actor may not read enrolments
     * @param array{message:string,error:bool}|null $notice
     * @param list<array{id:int,name:string,reference:string,timezone:string}> $teachers
     * @param list<array{id:int,name:string,reference:string,email:string,timezone:string}> $students
     * @param list<array{id:int,name:string,reference:string,instrument:string}> $courses
     * @param array{start?:bool,resend?:bool,decline?:bool,reopen?:bool} $completion
     */
    public static function render(
        ?array $intros,
        ?array $enrolments,
        ?array $notice = null,
        array $teachers = array(),
        bool $canCancel = false,
        bool $canOverride = false,
        array $students = array(),
        array $courses = array(),
        array $completion = array(),
        array $classActions = array(),
        array $snapshot = array(),
        array $quickActions = array(),
        array $sort = array(),
        bool $canManualMatch = false,
        array $enrolmentHealth = array(),
        bool $canRetire = false,
        bool $canReactivate = false
    ): void {
        $academyZone = AcademyClock::identifier();
        $coordination = $intros !== null ? (array) ($intros['coordination'] ?? array()) : array();
        $waitingRows = $intros !== null ? (array) ($intros['waiting_list'] ?? array()) : array();
        $booked = $intros !== null ? (array) ($intros['booked'] ?? array()) : array();
        $completedRows = $intros !== null ? (array) ($intros['completed'] ?? array()) : array();
        $zones = self::timezones(array_merge($booked, $completedRows, $coordination, $waitingRows), $academyZone);
        $hasCompletion = !empty($completion['start']) || !empty($completion['resend']) || !empty($completion['decline']) || !empty($completion['reopen']) || !empty($completion['resume']) || !empty($completion['move_first_class']) || !empty($completion['attest_occurrence']);
        $completion['message'] = $completedRows && ($canOverride || $canCancel || $hasCompletion);
        $quickActions = is_array($quickActions) ? $quickActions : array();
        $introSort = (array) ($sort['intro'] ?? array('key' => '', 'direction' => 'asc'));
        $coordinationSort = (array) ($sort['coordination'] ?? array('key' => '', 'direction' => 'asc'));
        $enrolmentSort = (array) ($sort['enrolment'] ?? array('key' => '', 'direction' => 'asc'));
        $baseUrl = admin_url('admin.php?page=' . AcademyTabController::PAGE);

        echo '<div class="wrap dzn-academy">';
        self::shellHeader($snapshot);

        if ($notice !== null && $notice['message'] !== '') {
            $class = $notice['error'] ? 'notice-error' : 'notice-info';
            echo '<div class="notice ' . esc_attr($class) . ' inline"><p>' . esc_html($notice['message']) . '</p></div>';
        }

        if ($intros === null && $enrolments === null) {
            echo '<p class="dzn-academy-empty">Your role has no Enrolments ledger authority.</p></div>';
            return;
        }

        self::quickActions($quickActions);

        $introHealth = $intros !== null ? (array) ($intros['read_health'] ?? array()) : array();
        $introSources = (array) ($introHealth['sources'] ?? array());
        $coordinationUnavailable = isset($introSources['coordination_ledger']);
        $waitingUnavailable = isset($introSources['waiting_list_ledger']);
        $introLedgerUnavailable = isset($introSources['intro_ledger']);
        if (($introHealth['status'] ?? 'ok') !== 'ok') {
            echo '<p class="dzn-academy-snapshot__health" role="status">Some introduction evidence could not be read and is shown as unavailable, never as an empty or confirmed value.</p>';
        }

        $counts = $intros !== null ? (array) ($intros['counts'] ?? array()) : array();
        if ($intros !== null) {
            self::coordinationSection(
                $coordination,
                (int) ($counts['coordination'] ?? 0),
                $academyZone,
                $canManualMatch,
                $canRetire,
                $coordinationSort,
                $baseUrl,
                $coordinationUnavailable
            );
            self::newIntroSection(
                $booked,
                (int) ($counts['booked'] ?? 0),
                $academyZone,
                $canCancel,
                $canOverride,
                $introSort,
                $baseUrl,
                $introLedgerUnavailable
            );
            self::completedSection(
                $completedRows,
                (int) ($counts['completed'] ?? 0),
                $academyZone,
                $canOverride,
                !empty($completion['rebook']),
                $completion,
                $introSort,
                $baseUrl,
                $introLedgerUnavailable
            );
        }

        if ($enrolments !== null) {
            $enrolmentSources = (array) ($enrolmentHealth['sources'] ?? array());
            $enrolmentUnavailable = (string) ($enrolmentSources['enrolment_ledger'] ?? '') === 'unavailable';
            if ((string) ($enrolmentHealth['status'] ?? 'ok') !== 'ok') {
                echo '<p class="dzn-academy-snapshot__health" role="status">Some enrolment evidence could not be read and is shown as unavailable, never as an empty result.</p>';
            }
            self::enrolmentSection($enrolments, $academyZone, $classActions, $enrolmentSort, $baseUrl, $enrolmentUnavailable);
        }

        if ($intros !== null) {
            self::pastSection((array) ($intros['past'] ?? array()), (int) ($counts['past'] ?? 0), $academyZone, !empty($completion['reopen']), $introSort, $baseUrl, $introLedgerUnavailable);
            // Waiting list is deliberately the last ledger table on the page.
            self::waitingSection(
                $waitingRows,
                (int) ($counts['waiting_list'] ?? 0),
                $academyZone,
                $canReactivate,
                $baseUrl,
                $waitingUnavailable
            );
        }

        if ($intros !== null && ($canOverride || $canManualMatch || ($booked && $canCancel) || ($coordination && $canManualMatch) || ($waitingRows && $canReactivate) || !empty($completion['message']) || !empty($completion['reopen']) || ($canOverride && $completedRows))) {
            self::modals($academyZone, $teachers, $zones, $canCancel, $canOverride, $students, $courses, ($completedRows || !empty($completion['reopen']) || !empty($completion['resume'])) ? $completion : array(), $canManualMatch, $canReactivate);
        }
        if (!empty($quickActions['class']) || !empty($quickActions['term']) || !empty($quickActions['direct_renewal']) || !empty($quickActions['instrument'])) {
            self::quickActionModals($academyZone, $zones, $quickActions);
        }
        if ($enrolments !== null && $classActions) {
            self::classModals($academyZone, $zones, $classActions);
        }

        echo '</div>';
    }

    /** @param array<string,mixed> $snapshot */
    private static function shellHeader(array $snapshot): void {
        $clocks = (array) ($snapshot['clocks'] ?? array());
        echo '<header class="dzn-academy__head"><div class="dzn-academy__intro">';
        echo '<p class="dzn-academy__eyebrow">Enrolment operations</p>';
        echo '<h1>Enrolments</h1>';
        echo '<p class="dzn-academy__lede">Every introduction and running enrolment in one ledger, with the two clocks the Academy runs on. Introduction rows move out of this page once they become an enrolment, so the same person is never counted twice.</p>';
        echo '</div><div class="dzn-academy-clocks" role="group" aria-label="Academy clocks">';
        foreach (array('academy', 'teacher') as $key) {
            $clock = (array) ($clocks[$key] ?? array());
            if (!$clock) continue;
            $label = $key === 'academy' ? 'Academy time' : 'Teacher time';
            $zone = (string) ($clock['zone'] ?? 'UTC');
            $zoneLabel = $key === 'academy'
                ? 'Academy clock · ' . $zone
                : 'Teacher reference · ' . $zone;
            echo '<article class="dzn-academy-clock dzn-academy-clock--' . esc_attr($key) . '">';
            echo '<p class="dzn-academy-clock__label">' . esc_html($label) . '</p>';
            echo '<p class="dzn-academy-clock__zone">' . esc_html($zoneLabel) . '</p>';
            echo '<time class="dzn-academy-clock__time" datetime="' . esc_attr((string) ($clock['datetime'] ?? '')) . '"'
                . ' data-dzn-academy-clock="' . esc_attr($key) . '" data-zone="' . esc_attr($zone) . '"'
                . ' aria-label="' . esc_attr($label . ' in ' . $zone) . '">'
                . '<span data-dzn-clock-date>' . esc_html((string) ($clock['date'] ?? '')) . '</span>'
                . '<span class="dzn-academy-clock__separator" aria-hidden="true"> · </span>'
                . '<span data-dzn-clock-time>' . esc_html((string) ($clock['time'] ?? '')) . '</span>'
                . '</time></article>';
        }
        echo '</div></header>';
        $warning = (string) ($clocks['warning'] ?? '');
        if ($warning !== '') {
            echo '<p class="dzn-academy-clock-warning" role="note">' . esc_html($warning) . '</p>';
        }
    }

    /** @param array<string,mixed> $quickActions */
    private static function quickActions(array $quickActions): void {
        $buttons = array();
        if (!empty($quickActions['intro'])) $buttons[] = array('create', 'Create intro', 'positive');
        if (!empty($quickActions['class'])) $buttons[] = array('create-class', 'Create class', 'positive');
        if (!empty($quickActions['direct_renewal'])) $buttons[] = array('create-direct-renewal', 'Create Enrolment', 'positive');
        if (!empty($quickActions['instrument'])) $buttons[] = array('create-instrument', 'Create instrument', 'positive');
        if (!$buttons) return;
        echo '<section class="dzn-academy-quick" aria-labelledby="dzn-academy-quick-title">';
        echo '<h2 id="dzn-academy-quick-title">Quick actions</h2>';
        echo '<div class="dzn-academy-quick__row">';
        foreach ($buttons as [$open, $label, $tone]) {
            $primary = $open === 'create' ? ' button-primary' : '';
            echo '<button type="button" class="button' . $primary . ' dzn-academy-button--' . esc_attr($tone) . '" aria-haspopup="dialog" data-dzn-academy-open="' . esc_attr($open) . '">' . esc_html($label) . '</button>';
        }
        echo '</div><p class="dzn-academy-quick__hint">Each action opens an in-page dialog. Nothing leaves the Enrolments tab.</p></section>';
    }

    /**
     * In-page dialogs for the class, direct renewal and instrument quick actions.
     *
     * @param list<string> $zones
     * @param array<string,mixed> $quickActions
     */
    private static function quickActionModals(string $academyZone, array $zones, array $quickActions): void {
        $now = new \DateTimeImmutable('now', new \DateTimeZone($academyZone));
        $classTime = $now->modify('+1 hour');

        if (!empty($quickActions['class'])) {
            $options = (array) ($quickActions['class_options'] ?? array());
            $optionsFailed = !empty($quickActions['class_options_failed']);
            echo '<dialog id="dzn-academy-create-class" class="dzn-academy-dialog" aria-labelledby="dzn-academy-create-class-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-create-class-title">Create standard class</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Create a standard class for an active canonical enrolment.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="create_class">';
            echo '<input type="hidden" name="idempotency_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            echo '<input type="hidden" name="evidence_at" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Enrolment <span class="dzn-academy-required" aria-hidden="true">*</span></span><select name="term_assignment" required data-dzn-academy-class-enrolment>';
            echo '<option value="">Choose an active Enrolment</option>';
            foreach ($options as $option) {
                $label = trim(implode(' · ', array_filter(array(
                    (string) ($option->student_name ?? ''),
                    (string) ($option->course_name ?? ''),
                    (string) ($option->term_reference ?? ''),
                    (string) ($option->teacher_name ?? ''),
                ))));
                $value = implode(':', array(
                    (int) ($option->term_id ?? 0),
                    (int) ($option->assignment_id ?? 0),
                    'canonical_student_course_v1',
                    (int) ($option->id ?? 0),
                    (int) ($option->teacher_id ?? 0),
                    (int) ($option->student_id ?? 0),
                    (int) ($option->course_id ?? 0),
                ));
                echo '<option value="' . esc_attr($value) . '" data-timezone="' . esc_attr((string) ($option->schedule_timezone ?? '')) . '">' . esc_html($label) . '</option>';
            }
            echo '</select><small class="dzn-academy-field__hint">Required. Only canonical enrolments with a current Term and an assigned Teacher are listed.</small></label>';
            echo '<div class="dzn-academy-dialog__grid">';
            echo '<label class="dzn-academy-field"><span>Local date <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="date" name="local_wall_date" required value="' . esc_attr($classTime->format('Y-m-d')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>Local start time <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="time" name="local_wall_time" step="60" required value="' . esc_attr($classTime->format('H:i')) . '"></label>';
            echo '</div>';
            echo '<label class="dzn-academy-field"><span>Timezone <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="text" name="schedule_timezone" list="dzn-academy-quick-timezones" required autocomplete="off" value="' . esc_attr($academyZone) . '"></label>';
            echo self::timezoneList($zones, 'dzn-academy-quick-timezones');
            echo '<label class="dzn-academy-field"><span>Duration (minutes)</span><input type="number" name="duration_minutes" min="5" max="480" step="5" value="30"><small class="dzn-academy-field__hint">Optional. The Course default applies when empty.</small></label>';
            echo '<label class="dzn-academy-field"><span>Allocation reference <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="text" name="evidence_reference" required value="manual-standard-class"></label>';
            if ($optionsFailed) {
                echo '<p class="dzn-academy-dialog__hint" role="alert">The eligible enrolment list could not be read. Reload the Enrolments tab; nothing was changed.</p>';
            } elseif (!$options) {
                echo '<p class="dzn-academy-dialog__hint">No canonical enrolment currently has a current Term, an assigned Teacher and remaining allocation.</p>';
            }
            echo '<p class="dzn-academy-dialog__hint">The class is issued through the canonical Lesson authority and then scheduled through the canonical schedule authority. If the requested time is refused after the Lesson is created, the class remains unscheduled and the allocation is retained; nothing is double-booked.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--positive">Create class</button></div>';
            echo '</form></dialog>';
        }

        if (!empty($quickActions['direct_renewal'])) {
            $options = (array) ($quickActions['direct_renewal_options'] ?? array());
            $students = (array) ($options['students'] ?? array());
            $courses = (array) ($options['courses'] ?? array());
            $teachers = (array) ($options['teachers'] ?? array());
            $optionsFailed = !empty($quickActions['direct_renewal_options_failed']);
            echo '<dialog id="dzn-academy-create-direct-renewal" class="dzn-academy-dialog" aria-labelledby="dzn-academy-create-direct-renewal-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-create-direct-renewal-title">Create Enrolment</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Create a no-intro Enrolment: a canonical record, current Term, 12 scheduled sessions and the recurring pattern.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="create_direct_renewal">';
            echo '<input type="hidden" name="idempotency_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Student <span class="dzn-academy-required" aria-hidden="true">*</span></span><select name="student_id" required>';
            echo '<option value="">Choose a verified Student</option>';
            foreach ($students as $student) {
                $label = trim(implode(' · ', array_filter(array(
                    (string) ($student->reference_code ?? ''),
                    (string) ($student->display_name ?? ''),
                    (string) ($student->email ?? ''),
                ))));
                echo '<option value="' . esc_attr((string) (int) ($student->id ?? 0)) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Course <span class="dzn-academy-required" aria-hidden="true">*</span></span><select name="course_id" required>';
            echo '<option value="">Choose an active Course</option>';
            foreach ($courses as $course) {
                $label = trim(implode(' · ', array_filter(array(
                    (string) ($course->instrument_name ?? ''),
                    (string) ($course->name ?? ''),
                    (string) ($course->course_type ?? ''),
                ))));
                echo '<option value="' . esc_attr((string) (int) ($course->id ?? 0)) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Teacher <span class="dzn-academy-required" aria-hidden="true">*</span></span><select name="teacher_id" required>';
            echo '<option value="">Choose an active Teacher</option>';
            foreach ($teachers as $teacher) {
                $label = trim(implode(' · ', array_filter(array(
                    (string) ($teacher->reference_code ?? ''),
                    (string) ($teacher->display_name ?? ''),
                ))));
                echo '<option value="' . esc_attr((string) (int) ($teacher->id ?? 0)) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<div class="dzn-academy-dialog__grid">';
            echo '<label class="dzn-academy-field"><span>First class date <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="date" name="local_wall_date" required value="' . esc_attr($classTime->format('Y-m-d')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>First class start time <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="time" name="local_wall_time" step="60" required value="' . esc_attr($classTime->format('H:i')) . '"></label>';
            echo '</div>';
            echo '<label class="dzn-academy-field"><span>Timezone <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="text" name="schedule_timezone" list="dzn-academy-direct-renewal-timezones" required autocomplete="off" value="' . esc_attr($academyZone) . '"></label>';
            echo self::timezoneList($zones, 'dzn-academy-direct-renewal-timezones');
            echo '<label class="dzn-academy-field"><span>Duration (minutes)</span><input type="number" name="duration_minutes" min="5" max="480" step="5" value="30"><small class="dzn-academy-field__hint">Optional. The Course default applies when empty.</small></label>';
            echo '<label class="dzn-academy-field"><span>Payment plan</span><select name="plan_kind"><option value="full">Full payment for the 12-class course</option><option value="two_instalments">Two instalments (6 + 6)</option></select><small class="dzn-academy-field__hint">The Student pays the first obligation now and, for two instalments, the second before Lesson 7.</small></label>';
            echo '<label class="dzn-academy-field"><span>Agreement note <span class="dzn-academy-required" aria-hidden="true">*</span></span><textarea name="note" rows="2" required maxlength="1000" placeholder="Who confirmed the term and plan, how, and when"></textarea><small class="dzn-academy-field__hint">1 to 1000 characters. Recorded in the audit trail with your account.</small></label>';
            if ($optionsFailed) {
                echo '<p class="dzn-academy-dialog__hint" role="alert">The Student, Course and Teacher lists could not be read. Reload the Enrolments tab; nothing was changed.</p>';
            }
            echo '<p class="dzn-academy-dialog__hint">Creates the direct canonical Enrolment, the current Term, the Teacher assignment, 12 scheduled sessions and the recurring pattern through the canonical authorities, then issues the first offer and sends the payment link to the Student. The Student completes the payment in their own account.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button dzn-academy-button--neutral" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--positive">Create Enrolment</button></div>';
            echo '</form></dialog>';
        }

        if (!empty($quickActions['instrument'])) {
            echo '<dialog id="dzn-academy-create-instrument" class="dzn-academy-dialog" aria-labelledby="dzn-academy-create-instrument-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-create-instrument-title">Create instrument</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Create the instrument and its public booking catalogue.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="create_instrument">';
            echo '<input type="hidden" name="idempotency_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Persian name <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="text" name="name_fa" required autocomplete="off"></label>';
            echo '<label class="dzn-academy-field"><span>English name <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="text" name="name_en" required autocomplete="off"></label>';
            echo '<div class="dzn-academy-dialog__grid">';
            echo '<label class="dzn-academy-field"><span>Standard duration (minutes) <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="number" name="standard_duration_minutes" min="5" max="480" step="5" required value="30"></label>';
            echo '<label class="dzn-academy-field"><span>Gap between lessons (minutes) <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="number" name="gap_between_lessons_minutes" min="0" max="240" step="5" required value="15"></label>';
            echo '</div>';
            echo '<p class="dzn-academy-dialog__hint">Introductory pricing is managed by region in <strong>Finance → Settings</strong>. This action creates the instrument, Courses, standard product and public booking offer; it does not set a price.</p>';
            echo '<p class="dzn-academy-dialog__hint">Creates the instrument, its introductory and standard Courses, the standard product and the public booking offer through the catalogue authority. Reusing an existing name must match its recorded name and duration exactly; nothing is duplicated or deleted.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--positive">Create instrument</button></div>';
            echo '</form></dialog>';
        }
    }

    /**
     * Coordination: submitted requests that are not booked yet. The table is the
     * operator's queue, ordered by urgency then the earliest requested time.
     *
     * @param list<array<string,mixed>> $rows
     * @param array{key?:string,direction?:string} $sort
     */
    private static function coordinationSection(array $rows, int $count, string $academyZone, bool $canMatch, bool $canRetire, array $sort, string $baseUrl, bool $readUnavailable = false): void {
        echo '<section class="dzn-academy-section dzn-academy-section--coordination" aria-labelledby="dzn-academy-coordination-title">';
        echo '<div class="dzn-academy-section__head"><div><h2 id="dzn-academy-coordination-title">Coordination <span class="dzn-academy-count">' . esc_html((string) $count) . '</span></h2>';
        echo '<p>Submitted requests that are not booked yet. A request with no accepted Service Arrangement needs a Teacher; one with a live offer is waiting for that Teacher to answer. A manual match is the matching authority, not a Teacher reallocation.</p></div></div>';
        if (!$rows) {
            echo $readUnavailable
                ? '<p class="dzn-academy-empty dzn-academy-empty--unavailable" role="status">The coordination source could not be read. This is not a valid empty result; reload the Enrolments tab and retry.</p></section>'
                : '<p class="dzn-academy-empty">No requests are waiting for coordination.</p></section>';
            return;
        }
        echo '<div class="dzn-academy-tablewrap" role="region" aria-label="Coordination" tabindex="0"><table class="dzn-academy-table dzn-academy-table--coordination">';
        echo '<caption class="screen-reader-text">Coordination requests, ordered by urgency and earliest requested time.</caption>';
        echo '<thead><tr>';
        echo self::sortHead('coordination', 'student', 'Student', $sort, $baseUrl);
        echo self::sortHead('coordination', 'requested', 'Requested times', $sort, $baseUrl);
        echo self::sortHead('coordination', 'intake', 'Intake date', $sort, $baseUrl);
        echo self::sortHead('coordination', 'teacher', 'Teacher', $sort, $baseUrl);
        echo '<th scope="col">Course</th>';
        echo self::sortHead('coordination', 'urgency', 'Priority', $sort, $baseUrl);
        echo '<th scope="col"><span class="screen-reader-text">Actions</span></th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) self::coordinationRow($row, $academyZone, $canMatch, $canRetire, $baseUrl);
        echo '</tbody></table></div></section>';
    }

    /**
     * New introductions: confirmed and upcoming, with the three clocks, the Meet
     * projection, delivery/reminder evidence, the Student account and the global
     * golden-hour projection for the confirmed instant.
     *
     * @param list<array<string,mixed>> $rows
     * @param array{key?:string,direction?:string} $sort
     */
    private static function newIntroSection(array $rows, int $count, string $academyZone, bool $canCancel, bool $canOverride, array $sort, string $baseUrl, bool $readUnavailable = false): void {
        echo '<section class="dzn-academy-section dzn-academy-section--new" aria-labelledby="dzn-academy-booked-title">';
        echo '<div class="dzn-academy-section__head"><div><h2 id="dzn-academy-booked-title">New introductions <span class="dzn-academy-count">' . esc_html((string) $count) . '</span></h2>';
        echo '<p>Confirmed introductions that have not happened yet. The booked time is shown on the Teacher, Student and Academy clocks; delivery is confirmed only with delivery evidence, never a queue or provider hand-off. Golden hour is the existing global Iran policy at that instant.</p></div>';
        if ($canOverride) echo '<div class="dzn-academy-section__actions"><button type="button" class="button button-primary dzn-academy-button--positive" aria-haspopup="dialog" data-dzn-academy-open="create">Create intro</button></div>';
        echo '</div>';
        if (!$rows) {
            echo $readUnavailable
                ? '<p class="dzn-academy-empty dzn-academy-empty--unavailable" role="status">The introduction source could not be read. This is not a valid empty result; reload the Enrolments tab and retry.</p></section>'
                : '<p class="dzn-academy-empty">No upcoming introductions.</p></section>';
            return;
        }
        echo '<div class="dzn-academy-tablewrap" role="region" aria-label="New introductions" tabindex="0"><table class="dzn-academy-table dzn-academy-table--new">';
        echo '<caption class="screen-reader-text">Confirmed upcoming introductions with delivery and Meet evidence.</caption>';
        echo '<thead><tr>';
        echo self::sortHead('intro', 'student', 'Student', $sort, $baseUrl);
        echo self::sortHead('intro', 'intake', 'Intake date', $sort, $baseUrl);
        echo self::sortHead('intro', 'course', 'Course', $sort, $baseUrl);
        echo self::sortHead('intro', 'teacher', 'Teacher', $sort, $baseUrl);
        echo self::sortHead('intro', 'booked', 'Booked time', $sort, $baseUrl);
        echo '<th scope="col">Delivery</th>';
        echo '<th scope="col">Meet &amp; golden hour</th>';
        echo '<th scope="col"><span class="screen-reader-text">Actions</span></th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) self::newIntroRow($row, $academyZone, $canCancel, $canOverride, $baseUrl);
        echo '</tbody></table></div></section>';
    }

    /**
     * Completed introductions: delivered, inside the continuation window, with the
     * current Term, the expiry remaining and the payment-link/pending-amount evidence.
     *
     * @param list<array<string,mixed>> $rows
     * @param array{key?:string,direction?:string} $sort
     * @param array{start?:bool,resend?:bool,decline?:bool,reopen?:bool,rebook?:bool} $completion
     */
    private static function completedSection(array $rows, int $count, string $academyZone, bool $canOverride, bool $canRebook, array $completion, array $sort, string $baseUrl, bool $readUnavailable = false): void {
        echo '<section class="dzn-academy-section dzn-academy-section--completed" aria-labelledby="dzn-academy-completed-title">';
        echo '<div class="dzn-academy-section__head"><div><h2 id="dzn-academy-completed-title">Completed introductions <span class="dzn-academy-count">' . esc_html((string) $count) . '</span></h2>';
        echo '<p>The introduction was delivered and the continuation still needs a payment or activation decision. Expiry is the frozen or current five-week window; a payment link is confirmed only by delivery evidence. Extend expiry is not offered because no authorised command exists.</p></div></div>';
        if (!$rows) {
            echo $readUnavailable
                ? '<p class="dzn-academy-empty dzn-academy-empty--unavailable" role="status">The completed-introduction source could not be read. This is not a valid empty result; reload the Enrolments tab and retry.</p></section>'
                : '<p class="dzn-academy-empty">No completed introductions are waiting for payment or activation.</p></section>';
            return;
        }
        echo '<div class="dzn-academy-tablewrap" role="region" aria-label="Completed introductions" tabindex="0"><table class="dzn-academy-table dzn-academy-table--completed">';
        echo '<caption class="screen-reader-text">Completed introductions with Term, expiry and payment evidence.</caption>';
        echo '<thead><tr>';
        echo self::sortHead('intro', 'student', 'Student', $sort, $baseUrl);
        echo self::sortHead('intro', 'booked', 'Class date', $sort, $baseUrl);
        echo self::sortHead('intro', 'course', 'Course', $sort, $baseUrl);
        echo self::sortHead('intro', 'teacher', 'Teacher', $sort, $baseUrl);
        echo self::sortHead('intro', 'term', 'Term', $sort, $baseUrl);
        echo self::sortHead('intro', 'expiry', 'Expiry', $sort, $baseUrl);
        echo '<th scope="col">Payment</th>';
        echo '<th scope="col"><span class="screen-reader-text">Actions</span></th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) self::completedRow($row, $academyZone, $canOverride, $canRebook, $completion, $baseUrl);
        echo '</tbody></table></div></section>';
    }

    /** @param list<array<string,mixed>> $rows */
    private static function pastSection(array $rows, int $count, string $academyZone, bool $canReopen = false, array $sort = array(), string $baseUrl = '', bool $readUnavailable = false): void {
        echo '<details class="dzn-academy-section dzn-academy-past">';
        echo '<summary><span><strong>Not converted introductions</strong> <span class="dzn-academy-count">' . esc_html((string) $count) . '</span></span><span class="dzn-academy-past__hint">Collapsed · introductions that did not become an enrolment</span></summary>';
        echo '<div class="dzn-academy-past__body"><p class="dzn-academy-section__lede">No-shows, cancellations, outcomes still to record, delivered introductions whose continuation has closed, and introductions recorded as not converting.</p>';
        if (!$rows) {
            echo $readUnavailable
                ? '<p class="dzn-academy-empty dzn-academy-empty--unavailable" role="status">The introduction history could not be read. This is not a valid empty result.</p></div></details>'
                : '<p class="dzn-academy-empty">No introductions here.</p></div></details>';
            return;
        }
        echo '<div class="dzn-academy-tablewrap" role="region" aria-label="Not converted introductions" tabindex="0"><table class="dzn-academy-table">';
        echo '<caption class="screen-reader-text">Not converted introductions, current sort order.</caption>';
        self::introHead($sort, $baseUrl);
        echo '<tbody>';
        foreach ($rows as $row) self::introRow($row, $academyZone, false, false, false, false, array(), $canReopen);
        echo '</tbody></table></div></div></details>';
    }

    /** @param array{key?:string,direction?:string} $sort */
    private static function introHead(array $sort = array(), string $baseUrl = ''): void {
        echo '<thead><tr>';
        echo self::sortHead('intro', 'student', 'Student', $sort, $baseUrl);
        echo self::sortHead('intro', 'intake', 'Intake date', $sort, $baseUrl);
        echo self::sortHead('intro', 'instrument', 'Instrument', $sort, $baseUrl);
        echo self::sortHead('intro', 'teacher', 'Teacher', $sort, $baseUrl);
        echo self::sortHead('intro', 'booked', 'Booked time', $sort, $baseUrl);
        echo self::sortHead('intro', 'lapsed', 'Lapsed', $sort, $baseUrl);
        echo '<th scope="col"><span class="screen-reader-text">Actions</span></th>';
        echo '</tr></thead>';
    }

    /** @param array{key?:string,direction?:string} $sort */
    private static function sortHead(string $table, string $key, string $label, array $sort, string $baseUrl): string {
        $currentKey = (string) ($sort['key'] ?? '');
        $currentDirection = (string) ($sort['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $active = $currentKey === $key;
        $aria = $active ? ($currentDirection === 'desc' ? 'descending' : 'ascending') : 'none';
        $next = AcademyTableSort::nextDirection($key, $currentDirection, $currentKey, $currentDirection);
        $url = add_query_arg(array($table . '_sort' => $key, $table . '_dir' => $next), $baseUrl);
        $indicator = $active
            ? '<span class="dzn-academy-sort__indicator" aria-hidden="true">' . ($currentDirection === 'asc' ? '▲' : '▼') . '</span>'
            : '';
        $ariaLabel = $active
            ? 'Sort by ' . $label . ', currently ' . ($currentDirection === 'asc' ? 'ascending' : 'descending')
            : 'Sort by ' . $label;
        return '<th scope="col" aria-sort="' . esc_attr($aria) . '"><a class="dzn-academy-sort" href="' . esc_url($url) . '" aria-label="' . esc_attr($ariaLabel) . '"><span>' . esc_html($label) . '</span>' . $indicator . '</a></th>';
    }

    /** @param array<string,mixed> $row */
    private static function coordinationRow(array $row, string $academyZone, bool $canMatch, bool $canRetire, string $baseUrl): void {
        $awaiting = (string) ($row['awaiting_state'] ?? '');
        $rowClass = $awaiting === 'needs_teacher' ? 'dzn-academy-row--needs-teacher' : 'dzn-academy-row--awaiting-teacher';
        echo '<tr class="' . esc_attr($rowClass) . '">';
        echo '<td data-label="Student" class="dzn-academy-cell--student">' . self::studentIdentity($row) . '</td>';
        echo '<td data-label="Requested times">' . self::requestedTimes($row) . self::offerHistory($row) . '</td>';
        echo '<td data-label="Intake date">' . self::intake((string) ($row['request_created_at'] ?? ''), $academyZone) . '</td>';
        echo '<td data-label="Teacher" class="dzn-academy-cell--teacher">' . self::teacherIdentity($row) . '</td>';
        echo '<td data-label="Course"><strong>' . esc_html((string) ($row['course_name'] ?? '') !== '' ? (string) $row['course_name'] : 'Introductory Course') . '</strong>';
        if ((string) ($row['course_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['course_reference']) . '</span>';
        if ((string) ($row['instrument_name'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['instrument_name']) . '</span>';
        echo '</td>';
        $rank = (int) ($row['urgency_rank'] ?? 3);
        $priority = match (true) {
            $rank === 0 => array('Needs Teacher · within 24h', 'needs_teacher'),
            $rank === 1 => array('Needs Teacher', 'needs_teacher'),
            $rank === 2 => array('Awaiting Teacher · within 24h', 'awaiting_teacher'),
            default => array('Awaiting Teacher', 'awaiting_teacher'),
        };
        echo '<td data-label="Priority"><span class="dzn-academy-badge dzn-academy-badge--' . esc_attr($priority[1]) . '">' . esc_html($priority[0]) . '</span></td>';
        echo '<td data-label="Action" class="dzn-academy-action-cell"><div class="dzn-academy-actions">';
        if ($canMatch && (int) ($row['request_id'] ?? 0) > 0 && !empty($row['requested_times'])) {
            $times = array_values(array_map(static fn(array $time): array => array(
                'id' => (int) ($time['id'] ?? 0),
                'group' => (int) ($time['sequence'] ?? 0),
                'starts_at_utc' => (string) ($time['starts_at_utc'] ?? ''),
                'timezone' => (string) ($time['timezone'] ?? ''),
                'local_date' => (string) ($time['local_date'] ?? ''),
                'local_time' => (string) ($time['local_time'] ?? ''),
            ), (array) ($row['requested_times'] ?? array())));
            echo '<button type="button" class="button button-small button-primary dzn-academy-button--positive" aria-haspopup="dialog" data-dzn-academy-open="match"'
                . ' data-request-id="' . esc_attr((string) (int) $row['request_id']) . '"'
                . ' data-student="' . esc_attr((string) ($row['student_name'] ?? 'this Student')) . '"'
                . ' data-default-zone="' . esc_attr($academyZone) . '"'
                . ' data-dzn-academy-times="' . esc_attr((string) wp_json_encode($times)) . '"'
                . ' aria-label="' . esc_attr('Manually match ' . (string) ($row['student_name'] ?? 'this Student') . ' to a Teacher') . '">Manual match</button>';
        }
        if ($canRetire && (int) ($row['request_id'] ?? 0) > 0) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-action">';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="retire_intro">';
            echo '<input type="hidden" name="request_id" value="' . esc_attr((string) (int) $row['request_id']) . '">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<button type="submit" class="button button-small dzn-academy-button--warning" aria-label="' . esc_attr('Retire ' . (string) ($row['student_name'] ?? 'this Student') . ' to the waiting list') . '">Retire to waiting list</button>';
            echo '</form>';
        }
        echo self::supportAndInspect((int) ($row['student_id'] ?? 0), (int) ($row['request_id'] ?? 0), $baseUrl);
        echo '</div></td></tr>';
    }

    /**
     * Waiting list: retired requests with no Teacher match. Each row offers a direct booking
     * (with the match-found message profiled beside it) and a plain reactivation at the original
     * weekday and time.
     *
     * @param list<array<string,mixed>> $rows
     */
    private static function waitingSection(array $rows, int $count, string $academyZone, bool $canReactivate, string $baseUrl, bool $readUnavailable = false): void {
        echo '<section class="dzn-academy-section dzn-academy-section--waiting" aria-labelledby="dzn-academy-waiting-title">';
        echo '<div class="dzn-academy-section__head"><div><h2 id="dzn-academy-waiting-title">Waiting list <span class="dzn-academy-count">' . esc_html((string) $count) . '</span></h2>';
        echo '<p>Requests retired because no Teacher could be matched. The Student is told automatically when no match is found. Reactivate to coordinate again, or book a Teacher directly at the agreed day and time.</p></div></div>';
        if (!$rows) {
            echo $readUnavailable
                ? '<p class="dzn-academy-empty dzn-academy-empty--unavailable" role="status">The waiting-list source could not be read. This is not a valid empty result; reload the Enrolments tab and retry.</p></section>'
                : '<p class="dzn-academy-empty">No requests are waiting.</p></section>';
            return;
        }
        echo '<div class="dzn-academy-tablewrap" role="region" aria-label="Waiting list" tabindex="0"><table class="dzn-academy-table dzn-academy-table--waiting">';
        echo '<caption class="screen-reader-text">Retired requests waiting for a Teacher.</caption>';
        echo '<thead><tr>';
        echo '<th scope="col">Student</th>';
        echo '<th scope="col">Original time</th>';
        echo '<th scope="col">Intake date</th>';
        echo '<th scope="col">Course</th>';
        echo '<th scope="col">Reason</th>';
        echo '<th scope="col"><span class="screen-reader-text">Actions</span></th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) self::waitingRow($row, $academyZone, $canReactivate, $baseUrl);
        echo '</tbody></table></div></section>';
    }

    /** @param array<string,mixed> $row */
    private static function waitingRow(array $row, string $academyZone, bool $canReactivate, string $baseUrl): void {
        echo '<tr class="dzn-academy-row--waiting">';
        echo '<td data-label="Student" class="dzn-academy-cell--student">' . self::studentIdentity($row) . '</td>';
        $date = (string) ($row['original_local_date'] ?? '');
        $time = substr((string) ($row['original_local_start_time'] ?? ''), 0, 5);
        $zone = (string) ($row['original_timezone'] ?? '');
        echo '<td data-label="Original time">';
        if ($date !== '' && $time !== '') {
            echo '<span class="dzn-academy-waiting-time">' . esc_html($date . ' · ' . $time) . '</span>';
            if ($zone !== '') echo '<span class="dzn-academy-sub">' . esc_html($zone) . '</span>';
        } else {
            echo '<span class="dzn-academy-muted">Not recorded</span>';
        }
        echo ((string) ($row['no_match_notified_at'] ?? '') !== '')
            ? '<span class="dzn-academy-badge dzn-academy-badge--open">No-match message sent</span>'
            : '<span class="dzn-academy-badge dzn-academy-badge--pending">No-match message pending</span>';
        echo '</td>';
        echo '<td data-label="Intake date">' . self::intake((string) ($row['request_created_at'] ?? ''), $academyZone) . '</td>';
        echo '<td data-label="Course"><strong>' . esc_html((string) ($row['course_name'] ?? '') !== '' ? (string) $row['course_name'] : 'Introductory Course') . '</strong>';
        if ((string) ($row['course_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['course_reference']) . '</span>';
        if ((string) ($row['instrument_name'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['instrument_name']) . '</span>';
        echo '</td>';
        echo '<td data-label="Reason"><span class="dzn-academy-badge dzn-academy-badge--waiting">' . esc_html(self::waitingReasonLabel((string) ($row['retired_reason_code'] ?? ''))) . '</span></td>';
        echo '<td data-label="Action" class="dzn-academy-action-cell"><div class="dzn-academy-actions">';
        if ($canReactivate && (int) ($row['request_id'] ?? 0) > 0) {
            echo '<button type="button" class="button button-small button-primary dzn-academy-button--positive" aria-haspopup="dialog" data-dzn-academy-open="confirm-booking"'
                . ' data-request-id="' . esc_attr((string) (int) $row['request_id']) . '"'
                . ' data-student="' . esc_attr((string) ($row['student_name'] ?? 'this Student')) . '"'
                . ' data-course="' . esc_attr((string) ($row['course_name'] ?? '') !== '' ? (string) $row['course_name'] : (string) ($row['instrument_name'] ?? '')) . '"'
                . ' data-phone="' . esc_attr((string) ($row['student_mobile'] ?? '')) . '"'
                . ' data-portal="' . esc_attr(home_url('/student-portal/')) . '"'
                . ' data-original-date="' . esc_attr($date) . '"'
                . ' data-original-time="' . esc_attr($time) . '"'
                . ' data-original-zone="' . esc_attr($zone) . '"'
                . ' aria-label="' . esc_attr('Book ' . (string) ($row['student_name'] ?? 'this Student') . ' from the waiting list') . '">Confirm booking</button>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-action">';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="reactivate_intro">';
            echo '<input type="hidden" name="request_id" value="' . esc_attr((string) (int) $row['request_id']) . '">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<button type="submit" class="button button-small dzn-academy-button--positive" aria-label="' . esc_attr('Reactivate ' . (string) ($row['student_name'] ?? 'this Student') . ' at its original weekday and time') . '">Reactivate</button>';
            echo '</form>';
        }
        echo self::supportAndInspect((int) ($row['student_id'] ?? 0), (int) ($row['request_id'] ?? 0), $baseUrl);
        echo '</div></td></tr>';
    }

    /** A human label for the waiting-list retirement reason code. */
    private static function waitingReasonLabel(string $code): string {
        return match ($code) {
            'no_viable_teacher' => 'No Teacher available',
            'candidates_exhausted' => 'No Teacher accepted',
            'terminal_offer_window_closed' => 'Offer window closed',
            'teacher_became_unavailable' => 'Teacher became unavailable',
            'admin_retired' => 'Retired by administrator',
            '' => 'No match',
            default => ucwords(str_replace('_', ' ', $code)),
        };
    }

    /** @param array<string,mixed> $row */
    private static function newIntroRow(array $row, string $academyZone, bool $canCancel, bool $canOverride, string $baseUrl): void {
        echo '<tr>';
        echo '<td data-label="Student" class="dzn-academy-cell--student">' . self::studentIdentity($row) . '</td>';
        echo '<td data-label="Intake date">' . self::intake((string) ($row['request_created_at'] ?? ''), $academyZone) . '</td>';
        echo '<td data-label="Course"><strong>' . esc_html((string) ($row['course_name'] ?? '') !== '' ? (string) $row['course_name'] : 'Introductory Course') . '</strong>';
        if ((string) ($row['course_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['course_reference']) . '</span>';
        if ((string) ($row['instrument_name'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['instrument_name']) . '</span>';
        echo '</td>';
        echo '<td data-label="Teacher" class="dzn-academy-cell--teacher">' . self::teacherIdentity($row) . '</td>';
        echo '<td data-label="Booked time">' . self::clocks((string) ($row['starts_at_utc'] ?? ''), array(
            array('Teacher', (string) ($row['teacher_timezone'] ?? '')),
            array('Student', (string) ($row['student_timezone'] ?? '')),
            array('Academy', $academyZone),
        )) . '</td>';
        $delivery = (array) ($row['delivery_evidence'] ?? array());
        $reminder = (array) ($row['reminder_evidence'] ?? array());
        echo '<td data-label="Delivery">' . self::evidenceChip('Confirmation', $delivery) . self::evidenceChip('Reminder', $reminder) . '</td>';
        $meet = (string) ($row['meet_state_label'] ?? 'Projection state unavailable');
        $golden = (array) ($row['golden_hour'] ?? array('key' => 'no', 'label' => 'Not a golden hour'));
        echo '<td data-label="Meet and golden hour"><span class="dzn-academy-badge dzn-academy-badge--meet-' . esc_attr((string) ($row['meet_state'] ?? 'unknown')) . '">' . esc_html($meet) . '</span>'
            . '<span class="dzn-academy-badge dzn-academy-badge--golden-' . esc_attr((string) ($golden['key'] ?? 'no')) . '">' . esc_html((string) ($golden['label'] ?? '')) . '</span></td>';
        echo '<td data-label="Action" class="dzn-academy-action-cell">' . self::introActions($row, $academyZone, $canCancel, $canOverride, $baseUrl) . '</td>';
        echo '</tr>';
    }

    /** @param array<string,mixed> $row */
    private static function completedRow(array $row, string $academyZone, bool $canOverride, bool $canRebook, array $completion, string $baseUrl): void {
        echo '<tr>';
        echo '<td data-label="Student" class="dzn-academy-cell--student">' . self::studentIdentity($row) . '</td>';
        echo '<td data-label="Class date">' . self::clocks((string) ($row['starts_at_utc'] ?? ''), array(
            array('Teacher', (string) ($row['teacher_timezone'] ?? '')),
            array('Student', (string) ($row['student_timezone'] ?? '')),
            array('Academy', $academyZone),
        )) . '</td>';
        echo '<td data-label="Course"><strong>' . esc_html((string) ($row['course_name'] ?? '') !== '' ? (string) $row['course_name'] : 'Introductory Course') . '</strong>';
        if ((string) ($row['course_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['course_reference']) . '</span>';
        echo '</td>';
        echo '<td data-label="Teacher" class="dzn-academy-cell--teacher">' . self::teacherIdentity($row) . '</td>';
        echo '<td data-label="Term">';
        if (array_key_exists('term_available', $row) && !$row['term_available']) {
            echo '<span class="dzn-academy-muted">Term unavailable</span>';
        } elseif ((int) ($row['term_id'] ?? 0) > 0) {
            echo '<strong>' . esc_html((string) ($row['term_reference'] ?? 'Term')) . '</strong>';
            if ((int) ($row['term_sequence'] ?? 0) > 0) echo '<span class="dzn-academy-sub">Term ' . esc_html((string) (int) $row['term_sequence']) . '</span>';
        } else {
            echo '<span class="dzn-academy-muted">No Term yet</span>';
        }
        echo '</td>';
        $remaining = (int) ($row['expiry_remaining_days'] ?? 0);
        $expiryClass = (string) ($row['expiry_at'] ?? '') === ''
            ? 'dzn-academy-badge--open'
            : ($remaining < 0 ? 'dzn-academy-badge--expired' : ($remaining <= 7 ? 'dzn-academy-badge--expiring' : 'dzn-academy-badge--open'));
        echo '<td data-label="Expiry"><span class="dzn-academy-badge ' . esc_attr($expiryClass) . '">' . esc_html((string) ($row['expiry_label'] ?? 'No expiry recorded')) . '</span>';
        if ((string) ($row['expiry_at'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['expiry_at']) . ' UTC</span>';
        echo '</td>';
        $link = (array) ($row['payment_link_evidence'] ?? array());
        echo '<td data-label="Payment">' . self::evidenceChip('Payment link', $link);
        echo '<span class="dzn-academy-sub">Pending: ' . esc_html((string) ($row['pending_amount_label'] ?? 'No pending amount')) . '</span>';
        if ((string) ($row['offer_state'] ?? '') !== '') echo '<span class="dzn-academy-sub">Plan: ' . esc_html((string) $row['offer_state']) . '</span>';
        echo '</td>';
        echo '<td data-label="Action" class="dzn-academy-action-cell">' . self::completedActions($row, $completion, $canRebook, $baseUrl) . self::attemptHistory($row) . '</td>';
        echo '</tr>';
    }

    /** @param array<string,mixed> $row */
    private static function attemptHistory(array $row): string {
        $attempts = (array) ($row['recent_attempts'] ?? array());
        if ($attempts === array()) {
            return '';
        }
        $html = '<details class="dzn-academy-attempts"><summary>Recovery history (' . count($attempts) . ')</summary><ol class="dzn-academy-attempts__list">';
        foreach ($attempts as $attempt) {
            $label = trim(
                esc_html((string) ($attempt['recovery_action'] ?? 'inspect'))
                . ' (' . esc_html((string) ($attempt['step'] ?? '')) . ') — '
                . esc_html((string) ($attempt['result'] ?? ''))
            );
            $code = (string) ($attempt['reason_code'] ?? '');
            if ($code !== '') {
                $label .= ' [' . esc_html($code) . ']';
            }
            $html .= '<li><span class="dzn-academy-attempts__label">' . $label . '</span>'
                . '<span class="dzn-academy-sub">' . esc_html((string) ($attempt['attempted_at'] ?? '')) . ' UTC · correlation ' . esc_html((string) ($attempt['correlation_id'] ?? '')) . '</span></li>';
        }
        return $html . '</ol></details>';
    }

    /** @param array<string,mixed> $row */
    private static function studentIdentity(array $row): string {
        $id = (int) ($row['student_id'] ?? 0);
        $name = (string) ($row['student_name'] ?? 'Student');
        $reference = (string) ($row['student_reference'] ?? '');
        $html = '<strong>';
        $html .= $id > 0 && current_user_can('dzn_manage_students')
            ? '<a href="' . esc_url(admin_url('admin.php?page=dzn-student&id=' . $id)) . '">' . esc_html($name) . '</a>'
            : esc_html($name);
        $html .= '</strong>';
        if ($reference !== '') $html .= '<span class="dzn-academy-sub">' . esc_html($reference) . '</span>';
        $html .= '<span class="dzn-academy-sub">' . esc_html((string) ($row['prior_intro_label'] ?? 'First introduction')) . '</span>';
        $accountKey = (string) ($row['account_state'] ?? 'none');
        $accountLabel = (string) ($row['account_state_label'] ?? 'No account yet');
        $account = match ($accountKey) {
            'active' => array('positive', '✓', 'Active portal account', 'Portal account active — the Student has an active portal account.'),
            'invited' => array('warning', '✉', 'Invitation active', 'Invitation active — an account invitation is waiting for the Student to claim it.'),
            'claimed' => array('info', '●', 'Account claimed', 'Account claimed — the Student claimed the invitation; portal activation is not confirmed here.'),
            'revoked' => array('danger', '⊘', 'Invitation revoked', 'Invitation revoked — the Student’s account invitation was revoked.'),
            'unavailable' => array('danger', '?', 'Account state unavailable', 'Account state unavailable — the account record could not be read.'),
            default => array('danger', '○', 'No account yet', 'No account yet — the Student has no portal account or active invitation.'),
        };
        $consentValue = array_key_exists('recording_consent', $row) ? $row['recording_consent'] : null;
        if ($consentValue === true) {
            $consentKey = 'recorded';
            $consentLabel = (string) ($row['recording_consent_label'] ?? 'Recording choice recorded');
            $consent = array('positive', '✓', 'Recording consent recorded', 'Recording choice recorded — an explicit recording choice is on record for this Student.', 'Recording choice recorded');
        } elseif ($consentValue === false) {
            $consentKey = 'default';
            $consentLabel = (string) ($row['recording_consent_label'] ?? 'Default recording · no explicit choice');
            $consent = array('warning', '–', $consentLabel, 'Default recording · no explicit choice — recording is on by default and no explicit Student choice is recorded.');
        } else {
            $consentKey = 'unavailable';
            $consentLabel = (string) ($row['recording_consent_label'] ?? 'Recording choice unavailable');
            $consent = array('danger', '!', $consentLabel, 'Recording choice unavailable — the recording-consent authority could not be read, so the Student’s choice is unknown.');
        }
        $html .= '<span class="dzn-academy-status-icons">'
            . self::statusIcon('account', $accountKey, $account[0], $account[2], $account[3], $account[1])
            . self::statusIcon('consent', $consentKey, $consent[0], $consent[2], $consent[3], $consent[1], (string) ($consent[4] ?? ''))
            . '</span>';
        $email = (string) ($row['student_email'] ?? '');
        if ($email !== '') $html .= '<span class="dzn-academy-sub"><a href="mailto:' . esc_attr($email) . '">' . esc_html($email) . '</a></span>';
        $html .= self::studentWhatsApp($row);
        return $html;
    }

    private static function statusIcon(string $kind, string $key, string $tone, string $label, string $tooltip, string $glyph, string $ariaLabel = ''): string {
        $classes = 'dzn-academy-status-icon dzn-academy-status-icon--' . $kind . '-' . $key . ' dzn-academy-status-icon--' . $tone;
        if ($kind === 'consent' && $key === 'recorded') {
            $classes = 'dzn-academy-recording-icon dzn-academy-recording-icon--recorded ' . $classes;
        }
        $aria = $ariaLabel === 'Recording choice recorded'
            ? ' aria-label="Recording choice recorded"'
            : ' aria-label="' . esc_attr($tooltip) . '"';
        return '<span class="' . esc_attr($classes) . '" tabindex="0" role="img"' . $aria . ' title="' . esc_attr($tooltip) . '" data-dzn-tip="' . esc_attr($tooltip) . '">'
            . '<span aria-hidden="true">' . esc_html($glyph) . '</span>'
            . '<span class="screen-reader-text">' . esc_html($label) . '</span></span>';
    }

    /** @param array<string,mixed> $row */
    private static function studentWhatsApp(array $row): string {
        $digits = (string) preg_replace('/\D+/', '', (string) ($row['student_whatsapp'] ?? ''));
        if ($digits === '') {
            $digits = (string) preg_replace('/\D+/', '', (string) ($row['student_mobile'] ?? ''));
        }
        if ($digits === '') return '';
        $name = (string) ($row['student_name'] ?? 'Student');
        $label = 'Message ' . $name . ' on WhatsApp';
        return '<a class="dzn-academy-whatsapp" href="' . esc_url('https://wa.me/' . $digits) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr($label) . '" title="' . esc_attr($label) . '">'
            . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M21 11.5a8.4 8.4 0 0 1-9 8.4 8.8 8.8 0 0 1-3.8-.8L3 21l1.9-5a8.4 8.4 0 1 1 16.1-4.5z"/></svg>'
            . 'WhatsApp</a>';
    }

    /** @param array<string,mixed> $row */
    private static function teacherIdentity(array $row): string {
        $awaiting = (string) ($row['awaiting_state'] ?? '');
        if ($awaiting === 'needs_teacher') {
            return '<strong>Not assigned yet</strong><span class="dzn-academy-sub">Needs an accepted Service Arrangement</span>'
                . '<span class="dzn-academy-badge dzn-academy-badge--needs_teacher">Needs Teacher</span>';
        }
        $id = (int) ($row['teacher_id'] ?? 0);
        $name = (string) ($row['teacher_name'] ?? 'Teacher');
        $reference = (string) ($row['teacher_reference'] ?? '');
        $html = '<strong>';
        $html .= $id > 0 && current_user_can('dzn_access_teacher_operations')
            ? '<a href="' . esc_url(admin_url('admin.php?page=dzn-teachers-menu&id=' . $id)) . '">' . esc_html($name) . '</a>'
            : esc_html($name);
        $html .= '</strong>';
        if ($reference !== '') $html .= '<span class="dzn-academy-sub">' . esc_html($reference) . '</span>';
        if ($awaiting === 'awaiting_teacher') $html .= '<span class="dzn-academy-badge dzn-academy-badge--awaiting_teacher">Awaiting Teacher acceptance</span>';
        return $html;
    }

    /** @param array<string,mixed> $row */
    private static function requestedTimes(array $row): string {
        if (array_key_exists('requested_times_available', $row) && !$row['requested_times_available']) {
            return '<span class="dzn-academy-muted">Requested times unavailable</span>';
        }
        $times = (array) ($row['requested_times'] ?? array());
        if (!$times) return '<span class="dzn-academy-muted">No requested time recorded</span>';
        $now = gmdate('Y-m-d H:i:s');
        $html = '<div class="dzn-academy-requested">';
        foreach ($times as $index => $time) {
            $date = (string) ($time['local_date'] ?? '');
            $clock = substr((string) ($time['local_time'] ?? ''), 0, 5);
            $zone = (string) ($time['timezone'] ?? '');
            $start = (string) ($time['starts_at_utc'] ?? '');
            $label = trim($date . ' · ' . $clock . ($zone !== '' ? ' · ' . $zone : ''));
            if ($label === '') $label = 'Time unavailable';
            $badge = '';
            if ($start !== '' && $start < $now) $badge = '<span class="dzn-academy-badge dzn-academy-badge--passed">Passed</span>';
            elseif ($start !== '' && $start <= gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + 86400)) $badge = '<span class="dzn-academy-badge dzn-academy-badge--due">Within 24h</span>';
            $html .= '<span class="dzn-academy-requested__time"><span class="dzn-academy-requested__index">' . esc_html((string) ((int) $index + 1)) . '</span>'
                . '<time datetime="' . esc_attr($start !== '' ? $start . ' UTC' : '') . '">' . esc_html($label) . '</time>' . $badge . '</span>';
        }
        return $html . '</div>';
    }

    /**
     * The shared offer/candidate history, read through EnrolmentWorkspaceReadService::bookingIntake().
     * The Academy does not keep a parallel allocation projection.
     *
     * @param array<string,mixed> $row
     */
    private static function offerHistory(array $row): string {
        $history = (array) ($row['offer_history'] ?? array());
        if (empty($history['available'])) {
            return (string) ($history['reason'] ?? '') === 'restricted'
                ? '<span class="dzn-academy-sub">Offer history unavailable for your role</span>'
                : '<span class="dzn-academy-sub">Offer history unavailable</span>';
        }
        $offers = (array) ($history['offers'] ?? array());
        $alerts = (array) ($history['alerts'] ?? array());
        if (!$offers && !$alerts) return '<span class="dzn-academy-sub">Offer history: no offer recorded yet</span>';
        $parts = array();
        if ($offers) {
            $latest = $offers[count($offers) - 1];
            $state = (string) ($latest->state ?? '');
            $teacher = (string) ($latest->teacher_name ?? '');
            $parts[] = count($offers) . ' offer' . (count($offers) === 1 ? '' : 's')
                . ($state !== '' ? ' · latest ' . $state : '')
                . ($teacher !== '' ? ' · ' . $teacher : '');
        }
        if ($alerts) $parts[] = count($alerts) . ' allocation alert' . (count($alerts) === 1 ? '' : 's');
        return '<span class="dzn-academy-sub">Offer history: ' . esc_html(implode(' · ', $parts)) . '</span>';
    }

    /** @param array<string,mixed> $evidence */
    private static function evidenceChip(string $label, array $evidence): string {
        $key = (string) ($evidence['key'] ?? 'missing');
        $text = (string) ($evidence['label'] ?? 'No evidence yet');
        return '<span class="dzn-academy-evidence"><span class="dzn-academy-evidence__label">' . esc_html($label) . '</span>'
            . '<span class="dzn-academy-badge dzn-academy-badge--evidence-' . esc_attr($key) . '">' . esc_html($text) . '</span></span>';
    }

    private static function supportAndInspect(int $studentId, int $requestId, string $baseUrl): string {
        $html = '';
        if ($studentId > 0) $html .= SupportViewController::button('student', $studentId, $baseUrl);
        $inspect = AcademyTabController::inspectUrl('booking_request', $requestId);
        if ($inspect !== '') {
            $html .= '<a class="button button-small dzn-academy-button--info" href="' . esc_url($inspect) . '">Inspect</a>';
        }
        return $html;
    }

    /** @param array<string,mixed> $row */
    private static function introRow(array $row, string $academyZone, bool $withActions, bool $canCancel = false, bool $canOverride = false, bool $completed = false, array $completion = array(), bool $canReopen = false): void {
        $studentReference = (string) ($row['student_reference'] ?? '');
        if ($studentReference === '') $studentReference = (string) ($row['request_reference'] ?? '');
        $teacherReference = (string) ($row['teacher_reference'] ?? '');
        if ($teacherReference === '' && (int) ($row['teacher_id'] ?? 0) > 0) $teacherReference = '#' . (int) $row['teacher_id'];
        $country = (string) ($row['student_country'] ?? '');
        $mobile = (string) ($row['student_mobile'] ?? '');
        $email = (string) ($row['student_email'] ?? '');
        $contact = array();
        if ($country !== '') $contact[] = $country;
        if ($mobile !== '') $contact[] = $mobile;

        $awaiting = (string) ($row['awaiting_state'] ?? '');
        $rowClass = '';
        if ($awaiting === 'needs_teacher') $rowClass = 'dzn-academy-row--needs-teacher';
        elseif ($awaiting === 'awaiting_teacher') $rowClass = 'dzn-academy-row--awaiting-teacher';

        echo $rowClass !== '' ? '<tr class="' . esc_attr($rowClass) . '">' : '<tr>';
        echo '<td data-label="Student" class="dzn-academy-cell--student"><strong>' . esc_html((string) ($row['student_name'] ?? 'Student')) . '</strong>';
        if ($studentReference !== '') echo '<span class="dzn-academy-sub">' . esc_html($studentReference) . '</span>';
        if ($contact) echo '<span class="dzn-academy-sub">' . esc_html(implode(' · ', $contact)) . '</span>';
        if ($email !== '') echo '<span class="dzn-academy-sub"><a href="mailto:' . esc_attr($email) . '">' . esc_html($email) . '</a></span>';
        echo self::studentWhatsApp($row);
        echo '</td>';
        echo '<td data-label="Intake date">' . self::intake((string) ($row['request_created_at'] ?? ''), $academyZone) . '</td>';
        echo '<td data-label="Instrument"><strong>' . esc_html((string) ($row['instrument_name'] ?? 'Instrument')) . '</strong>';
        if ((string) ($row['instrument_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['instrument_reference']) . '</span>';
        echo '</td>';
        echo '<td data-label="Teacher" class="dzn-academy-cell--teacher">';
        if ($awaiting === 'needs_teacher') {
            echo '<strong>Not assigned yet</strong>';
            echo '<span class="dzn-academy-sub">Needs an accepted Service Arrangement</span>';
            echo '<span class="dzn-academy-badge dzn-academy-badge--needs_teacher">Needs Teacher</span>';
        } else {
            echo '<strong>' . esc_html((string) ($row['teacher_name'] ?? 'Teacher')) . '</strong>';
            if ($teacherReference !== '') echo '<span class="dzn-academy-sub">' . esc_html($teacherReference) . '</span>';
            if ($awaiting === 'awaiting_teacher') echo '<span class="dzn-academy-badge dzn-academy-badge--awaiting_teacher">Awaiting Teacher acceptance</span>';
        }
        echo '</td>';
        echo '<td data-label="Booked time">';
        if ($awaiting !== '') echo '<span class="dzn-academy-sub">Requested time</span>';
        $zones = array();
        if ($awaiting !== 'needs_teacher') $zones[] = array('Teacher', (string) ($row['teacher_timezone'] ?? ''));
        $zones[] = array('Student', (string) ($row['student_timezone'] ?? ''));
        $zones[] = array('Academy', $academyZone);
        echo self::clocks((string) ($row['starts_at_utc'] ?? ''), $zones) . '</td>';
        echo '<td data-label="Lapsed" class="dzn-academy-num">' . self::lapsed((string) ($row['ends_at_utc'] ?? '')) . '</td>';
        if ($awaiting !== '') {
            $action = '<span class="dzn-academy-muted" aria-label="No action available">—</span>';
        } else {
            $action = $withActions
                ? ($completed ? self::completedActions($row, $completion, $canOverride) : self::introActions($row, $academyZone, $canCancel, $canOverride))
                : ($canReopen && !empty($row['reopen_eligible']) ? self::reopenAction($row) : '<span class="dzn-academy-muted" aria-label="No action available">—</span>');
        }
        echo '<td data-label="Action" class="dzn-academy-action-cell">' . $action . '</td>';
        echo '</tr>';
    }

    /** Whole days since the introduction ended. Empty while it is still ahead. */
    private static function lapsed(string $endsUtc): string {
        if ($endsUtc === '') return '<span class="dzn-academy-muted">—</span>';
        try {
            $ends = new \DateTimeImmutable($endsUtc, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return '<span class="dzn-academy-muted">—</span>';
        }
        $seconds = time() - $ends->getTimestamp();
        if ($seconds < 0) return '<span class="dzn-academy-muted">—</span>';
        $days = (int) floor($seconds / 86400);
        if ($days === 0) return '<span class="dzn-academy-lapsed">Today</span>';
        return '<span class="dzn-academy-lapsed">' . esc_html((string) $days) . ' d</span>';
    }

    /**
     * The completed-introduction commands: open the enrolment and the payment link,
     * re-send that link, close the continuation, or compose the WhatsApp message.
     *
     * @param array<string,mixed> $row
     * @param array{start?:bool,resend?:bool,decline?:bool} $completion
     */
    private static function completedActions(array $row, array $completion, bool $canRebook = false, string $baseUrl = ''): string {
        $requestId = (int) ($row['request_id'] ?? 0);
        if ($requestId < 1) return '<span class="dzn-academy-muted">Unavailable</span>';
        $student = (string) ($row['student_name'] ?? 'this Student');
        $html = '';
        if (!empty($completion['resume'])) {
            $html .= '<button type="button" class="button button-small button-primary dzn-academy-button--positive" aria-haspopup="dialog" data-dzn-academy-open="resume"'
                . ' data-request-id="' . esc_attr((string) $requestId) . '"'
                . ' data-student="' . esc_attr($student) . '"'
                . ' aria-label="' . esc_attr('Resume the enrolment for ' . $student) . '">Resume enrolment</button>';
        }
        if (!empty($completion['start'])) {
            $html .= '<button type="button" class="button button-small button-primary dzn-academy-button--positive" aria-haspopup="dialog" data-dzn-academy-open="enrol"'
                . ' data-request-id="' . esc_attr((string) $requestId) . '"'
                . ' data-student="' . esc_attr($student) . '"'
                . ' aria-label="' . esc_attr('Start enrolment for ' . $student) . '">Start enrolment</button>';
        }
        if (!empty($completion['resend'])) {
            $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-action">';
            $html .= '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            $html .= '<input type="hidden" name="operation" value="resend_payment_link">';
            $html .= '<input type="hidden" name="request_id" value="' . esc_attr((string) $requestId) . '">';
            $html .= wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            $html .= '<button type="submit" class="button button-small dzn-academy-button--positive" aria-label="' . esc_attr('Reissue the payment link for ' . $student) . '">Reissue link</button>';
            $html .= '</form>';
        }
        if (!empty($completion['message'])) {
            $html .= '<button type="button" class="button button-small dzn-academy-button--info" aria-haspopup="dialog" data-dzn-academy-open="whatsapp"'
            . ' data-student="' . esc_attr($student) . '"'
            . ' data-teacher="' . esc_attr((string) ($row['teacher_name'] ?? '')) . '"'
            . ' data-course="' . esc_attr((string) ($row['course_name'] ?? '') !== '' ? (string) $row['course_name'] : (string) ($row['instrument_name'] ?? '')) . '"'
            . ' data-phone="' . esc_attr((string) ($row['student_mobile'] ?? '')) . '"'
            . ' data-portal="' . esc_attr(home_url('/student-portal/')) . '"'
            . ' aria-label="' . esc_attr('Send the reviewed continuation message to ' . $student) . '">Send message</button>';
        }
        if ($canRebook) {
            $html .= '<button type="button" class="button button-small dzn-academy-button--neutral" aria-haspopup="dialog" data-dzn-academy-open="rebook"'
                . ' data-request-id="' . esc_attr((string) $requestId) . '"'
                . ' data-confirmation-id="' . esc_attr((string) (int) ($row['confirmation_id'] ?? 0)) . '"'
                . ' data-confirmation-version="' . esc_attr((string) (int) ($row['confirmation_version'] ?? 0)) . '"'
                . ' data-teacher-id="' . esc_attr((string) (int) ($row['teacher_id'] ?? 0)) . '"'
                . ' data-student="' . esc_attr($student) . '"'
                . ' aria-label="' . esc_attr('Rebook the introduction for ' . $student) . '">Rebook</button>';
        }
        if (!empty($completion['decline'])) {
            $html .= '<button type="button" class="button button-small dzn-academy-button--danger" aria-haspopup="dialog" data-dzn-academy-open="decline"'
                . ' data-request-id="' . esc_attr((string) $requestId) . '"'
                . ' data-student="' . esc_attr($student) . '"'
                . ' aria-label="' . esc_attr('Mark the introduction for ' . $student . ' as not converted') . '">Not converted</button>';
        }
        if ($baseUrl !== '') $html .= self::supportAndInspect((int) ($row['student_id'] ?? 0), $requestId, $baseUrl);
        return '<div class="dzn-academy-actions">' . $html . '</div>';
    }

    /** The one action on a lapsed, never-paid continuation: reopen its payment window. */
    private static function reopenAction(array $row): string {
        $requestId = (int) ($row['request_id'] ?? 0);
        if ($requestId < 1) return '<span class="dzn-academy-muted">Unavailable</span>';
        $student = (string) ($row['student_name'] ?? 'this Student');
        return '<div class="dzn-academy-actions"><button type="button" class="button button-small dzn-academy-button--positive" aria-haspopup="dialog" data-dzn-academy-open="reopen"'
            . ' data-request-id="' . esc_attr((string) $requestId) . '"'
            . ' data-student="' . esc_attr($student) . '"'
            . ' aria-label="' . esc_attr('Reopen the payment window for ' . $student) . '">Reopen payment</button></div>';
    }

    /** The intake instant — when the booking request was created — on the Academy clock. */
    private static function intake(string $utc, string $academyZone): string {
        if ($utc === '') return '<span class="dzn-academy-muted">Not recorded</span>';
        try {
            $instant = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return '<span class="dzn-academy-muted">Not recorded</span>';
        }
        $zone = trim($academyZone) !== '' ? trim($academyZone) : 'UTC';
        try {
            $local = $instant->setTimezone(new \DateTimeZone($zone));
        } catch (\Throwable) {
            $zone = 'UTC';
            $local = $instant->setTimezone(new \DateTimeZone('UTC'));
        }
        return '<time class="dzn-academy-intake" datetime="' . esc_attr($local->format(\DATE_ATOM)) . '">'
            . '<span class="dzn-academy-intake__date">' . esc_html($local->format('D, M j Y')) . '</span>'
            . '<span class="dzn-academy-intake__time">' . esc_html($local->format('H:i')) . '</span></time>';
    }

    /** @param array<string,mixed> $row */
    private static function introActions(array $row, string $academyZone, bool $canCancel, bool $canOverride, string $baseUrl = ''): string {
        $requestId = (int) ($row['request_id'] ?? 0);
        $confirmationId = (int) ($row['confirmation_id'] ?? 0);
        $version = (int) ($row['confirmation_version'] ?? 0);
        if ($requestId < 1 || $confirmationId < 1 || $version < 1) {
            return '<span class="dzn-academy-muted">Unavailable</span>';
        }
        $student = (string) ($row['student_name'] ?? 'introduction');
        $html = '';
        if ($canCancel) {
            $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-action">';
            $html .= self::hiddenFields('cancel_intro', $requestId, $confirmationId, $version);
            $html .= wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            $html .= '<button type="submit" class="button button-small dzn-academy-button--danger" aria-label="' . esc_attr('Cancel introduction for ' . $student) . '">Cancel</button>';
            $html .= '</form>';
        }
        if ($canOverride) {
            $html .= '<button type="button" class="button button-small dzn-academy-button--neutral" aria-haspopup="dialog" data-dzn-academy-open="reschedule"'
                . ' data-request-id="' . esc_attr((string) $requestId) . '"'
                . ' data-confirmation-id="' . esc_attr((string) $confirmationId) . '"'
                . ' data-confirmation-version="' . esc_attr((string) $version) . '"'
                . ' data-student="' . esc_attr($student) . '"'
                . ' data-start-utc="' . esc_attr((string) ($row['starts_at_utc'] ?? '')) . '"'
                . ' data-default-zone="' . esc_attr($academyZone) . '"'
                . ' aria-label="' . esc_attr('Reschedule introduction for ' . $student) . '">Reschedule</button>';
            $html .= '<button type="button" class="button button-small dzn-academy-button--neutral" aria-haspopup="dialog" data-dzn-academy-open="allocate"'
                . ' data-request-id="' . esc_attr((string) $requestId) . '"'
                . ' data-confirmation-id="' . esc_attr((string) $confirmationId) . '"'
                . ' data-confirmation-version="' . esc_attr((string) $version) . '"'
                . ' data-teacher-id="' . esc_attr((string) (int) ($row['teacher_id'] ?? 0)) . '"'
                . ' data-student="' . esc_attr($student) . '"'
                . ' aria-label="' . esc_attr('Allocate a Teacher for ' . $student) . '">Allocate Teacher</button>';
            $html .= '<button type="button" class="button button-small dzn-academy-button--neutral" aria-haspopup="dialog" data-dzn-academy-open="rebook"'
                . ' data-request-id="' . esc_attr((string) $requestId) . '"'
                . ' data-confirmation-id="' . esc_attr((string) $confirmationId) . '"'
                . ' data-confirmation-version="' . esc_attr((string) $version) . '"'
                . ' data-teacher-id="' . esc_attr((string) (int) ($row['teacher_id'] ?? 0)) . '"'
                . ' data-student="' . esc_attr($student) . '"'
                . ' aria-label="' . esc_attr('Rebook introduction for ' . $student) . '">Rebook</button>';
        }
        if ($baseUrl !== '') $html .= self::supportAndInspect((int) ($row['student_id'] ?? 0), $requestId, $baseUrl);
        if ($html === '') return '<span class="dzn-academy-muted" aria-label="No action available">—</span>';
        return '<div class="dzn-academy-actions">' . $html . '</div>';
    }

    private static function hiddenFields(string $operation, int $requestId, int $confirmationId, int $version): string {
        $html = '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
        $html .= '<input type="hidden" name="operation" value="' . esc_attr($operation) . '">';
        $html .= '<input type="hidden" name="kind" value="intro">';
        $html .= '<input type="hidden" name="request_id" value="' . esc_attr((string) $requestId) . '">';
        $html .= '<input type="hidden" name="confirmation_id" value="' . esc_attr((string) $confirmationId) . '">';
        $html .= '<input type="hidden" name="confirmation_version" value="' . esc_attr((string) $version) . '">';
        return $html;
    }

    /**
     * @param list<array{id:int,name:string,reference:string,timezone:string}> $teachers
     * @param list<array{id:int,name:string,reference:string,email:string,timezone:string}> $students
     * @param list<array{id:int,name:string,reference:string,instrument:string}> $courses
     * @param list<string> $zones
     * @param array{start?:bool,resend?:bool,decline?:bool} $completion
     */
    private static function modals(string $academyZone, array $teachers, array $zones, bool $canCancel, bool $canOverride, array $students = array(), array $courses = array(), array $completion = array(), bool $canManualMatch = false, bool $canReactivate = false): void {
        if ($canManualMatch) {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            echo '<dialog id="dzn-academy-match" class="dzn-academy-dialog" aria-labelledby="dzn-academy-match-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-match-title">Manual match</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Match an unconfirmed request to a Teacher through the manual-match authority.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="match_intro">';
            echo '<input type="hidden" name="request_id" value="">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Requested time <span class="dzn-academy-required" aria-hidden="true">*</span></span><select name="requested_time_id" required data-dzn-academy-requested-time><option value="">Choose one of the requested times</option></select>';
            echo '<small class="dzn-academy-field__hint">Only the requested times on this request are accepted. A past time is refused.</small></label>';
            echo '<label class="dzn-academy-field"><span>Teacher <span class="dzn-academy-required" aria-hidden="true">*</span></span><select name="teacher_id" required data-dzn-academy-match-teacher>';
            echo '<option value="">Choose a Teacher</option>';
            foreach ($teachers as $teacher) {
                $label = (string) ($teacher['name'] ?? 'Teacher');
                if ((string) ($teacher['reference'] ?? '') !== '') $label .= ' · ' . (string) $teacher['reference'];
                if ((string) ($teacher['timezone'] ?? '') !== '') $label .= ' · ' . (string) $teacher['timezone'];
                echo '<option value="' . esc_attr((string) (int) ($teacher['id'] ?? 0)) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Teacher agreement channel <span class="dzn-academy-required" aria-hidden="true">*</span></span><select name="agreement_channel" required>';
            foreach (array('phone' => 'Phone', 'whatsapp' => 'WhatsApp', 'email' => 'Email', 'in_person' => 'In person', 'video_call' => 'Video call', 'other_verified' => 'Other verified') as $value => $label) {
                echo '<option value="' . esc_attr($value) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Agreement reference <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="text" name="agreement_reference" required autocomplete="off"></label>';
            echo '<label class="dzn-academy-field"><span>Agreement time (UTC) <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="text" name="agreement_at" required autocomplete="off" value="' . esc_attr($now->format('Y-m-d H:i:s')) . '"><small class="dzn-academy-field__hint">YYYY-MM-DD HH:MM:SS UTC</small></label>';
            echo '<label class="dzn-academy-field"><span>Availability-preference override</span><select name="override_reason">';
            echo '<option value="">Within published availability</option>';
            echo '<option value="teacher_agreed_outside_preference">Teacher agreed outside preference</option>';
            echo '<option value="mutual_reschedule">Mutual reschedule</option>';
            echo '<option value="operational_exception">Operational exception</option>';
            echo '</select><small class="dzn-academy-field__hint">A real occupancy collision, a continuation hold or an unidentified Student still refuses. This is not the total Teacher reallocation override.</small></label>';
            echo '<label class="dzn-academy-field"><span>Staff reason <span class="dzn-academy-required" aria-hidden="true">*</span></span><textarea name="staff_reason" rows="2" required minlength="3" maxlength="1000"></textarea></label>';
            echo '<p class="dzn-academy-dialog__hint">The request is confirmed through the normal booking path: confirmation, Student notice and provider projection follow. Allocation of an existing confirmation is a separate command.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--positive">Match request</button></div>';
            echo '</form></dialog>';
        }
        if ($canOverride) {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $academyNow = $now->setTimezone(new \DateTimeZone($academyZone));

            echo '<dialog id="dzn-academy-create" class="dzn-academy-dialog dzn-academy-dialog--wide" aria-labelledby="dzn-academy-create-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-create-title">Create introduction</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Create an introduction for an existing Student. The Teacher agreement is recorded and the scheduling conflict is a total-override attestation.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="create_intro">';
            echo '<input type="hidden" name="idempotency_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Student</span><select name="student_id" required>';
            echo '<option value="">Choose an existing Student</option>';
            foreach ($students as $student) {
                $label = (string) ($student['name'] ?? 'Student');
                if ((string) ($student['reference'] ?? '') !== '') $label .= ' · ' . (string) $student['reference'];
                if ((string) ($student['email'] ?? '') !== '') $label .= ' · ' . (string) $student['email'];
                echo '<option value="' . esc_attr((string) (int) ($student['id'] ?? 0)) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Introductory Course</span><select name="course_id" required>';
            echo '<option value="">Choose an introductory Course</option>';
            foreach ($courses as $course) {
                $label = (string) ($course['name'] ?? 'Introductory Course');
                if ((string) ($course['instrument'] ?? '') !== '') $label .= ' · ' . (string) $course['instrument'];
                if ((string) ($course['reference'] ?? '') !== '') $label .= ' · ' . (string) $course['reference'];
                echo '<option value="' . esc_attr((string) (int) ($course['id'] ?? 0)) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Teacher</span><select name="teacher_id" required>';
            echo '<option value="">Choose a Teacher</option>';
            foreach ($teachers as $teacher) {
                $label = (string) ($teacher['name'] ?? 'Teacher');
                if ((string) ($teacher['reference'] ?? '') !== '') $label .= ' · ' . (string) $teacher['reference'];
                if ((string) ($teacher['timezone'] ?? '') !== '') $label .= ' · ' . (string) $teacher['timezone'];
                echo '<option value="' . esc_attr((string) (int) ($teacher['id'] ?? 0)) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<div class="dzn-academy-dialog__grid">';
            echo '<label class="dzn-academy-field"><span>Local date</span><input type="date" name="local_date" required value="' . esc_attr($academyNow->format('Y-m-d')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>Local start time</span><input type="time" name="local_start_time" step="60" required value="' . esc_attr($academyNow->format('H:i')) . '"></label>';
            echo '</div>';
            echo '<label class="dzn-academy-field"><span>Timezone</span><input type="text" name="schedule_timezone" list="dzn-academy-timezones" required autocomplete="off" value="' . esc_attr($academyZone) . '"></label>';
            echo self::timezoneList($zones);
            echo '<label class="dzn-academy-field"><span>Teacher agreement channel</span><select name="agreement_channel">';
            foreach (array('phone' => 'Phone', 'whatsapp' => 'WhatsApp', 'email' => 'Email', 'in_person' => 'In person', 'video_call' => 'Video call', 'other_verified' => 'Other verified') as $value => $label) {
                echo '<option value="' . esc_attr($value) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Agreement reference</span><input type="text" name="agreement_reference" required autocomplete="off"></label>';
            echo '<label class="dzn-academy-field"><span>Agreement time (UTC)</span><input type="text" name="agreement_at" required autocomplete="off" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '"><small class="dzn-academy-field__hint">YYYY-MM-DD HH:MM:SS UTC</small></label>';
            echo '<label class="dzn-academy-field"><span>Staff reason</span><textarea name="staff_reason" rows="2" required></textarea></label>';
            if (!$students || !$courses || !$teachers) {
                echo '<p class="dzn-academy-dialog__hint">Creating an introduction needs at least one active Student, one active introductory Course and one active Teacher.</p>';
            }
            echo '<p class="dzn-academy-dialog__hint">Submitting is the operator\'s total-override attestation: the Teacher\'s published availability, existing classes, continuation holds and capacity claims are bypassed. The active Student with verified contact details, the active introductory Course, an eligible active Teacher, a future time, the Student\'s own class conflict and the recorded Teacher agreement are still enforced, and the creation is audited. No payment, attendance or Teacher-agreement row is created.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--positive">Create introduction</button></div>';
            echo '</form></dialog>';

            echo '<dialog id="dzn-academy-reschedule" class="dzn-academy-dialog" aria-labelledby="dzn-academy-reschedule-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-reschedule-title">Reschedule introduction</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Choose a new local date, time and timezone.</p>';
            echo self::hiddenFields('reschedule_intro', 0, 0, 0);
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>New date</span><input type="date" name="local_date" required value="' . esc_attr($academyNow->format('Y-m-d')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>New time</span><input type="time" name="local_time" step="60" required value="' . esc_attr($academyNow->format('H:i')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>Timezone</span><input type="text" name="timezone" list="dzn-academy-timezones" required autocomplete="off" value="' . esc_attr($academyZone) . '"></label>';
            echo self::timezoneList($zones);
            echo '<p class="dzn-academy-dialog__hint">Submitting is the operator\'s total-override attestation: the Teacher, the Student and every confirmation are treated as already organised. Availability, occupancy and hold checks are bypassed; the normal reschedule notification and provider revision still run.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--neutral">Reschedule</button></div>';
            echo '</form></dialog>';

            echo '<dialog id="dzn-academy-allocate" class="dzn-academy-dialog" aria-labelledby="dzn-academy-allocate-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-allocate-title">Allocate Teacher</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Reallocate this confirmed introduction to another Teacher.</p>';
            echo self::hiddenFields('allocate_intro', 0, 0, 0);
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Teacher</span><select name="teacher_id" required data-dzn-academy-teacher>';
            echo '<option value="">Choose a Teacher</option>';
            foreach ($teachers as $teacher) {
                $label = (string) ($teacher['name'] ?? 'Teacher');
                if ((string) ($teacher['reference'] ?? '') !== '') $label .= ' · ' . (string) $teacher['reference'];
                if ((string) ($teacher['timezone'] ?? '') !== '') $label .= ' · ' . (string) $teacher['timezone'];
                echo '<option value="' . esc_attr((string) (int) ($teacher['id'] ?? 0)) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<p class="dzn-academy-dialog__hint">Submitting is the operator\'s total-override attestation. The selected Teacher may have no published availability or an overlapping class. The booking is reallocated in the background, the Student is notified, and the Meet co-host is repaired automatically.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--neutral">Allocate</button></div>';
            echo '</form></dialog>';

            echo '<dialog id="dzn-academy-rebook" class="dzn-academy-dialog" aria-labelledby="dzn-academy-rebook-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-rebook-title">Rebook introduction</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Replace this introduction with a new one at the time agreed with the Student.</p>';
            echo self::hiddenFields('rebook_intro', 0, 0, 0);
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Teacher</span><select name="teacher_id" required>';
            echo '<option value="">Choose a Teacher</option>';
            foreach ($teachers as $teacher) {
                $label = (string) ($teacher['name'] ?? 'Teacher');
                if ((string) ($teacher['reference'] ?? '') !== '') $label .= ' · ' . (string) $teacher['reference'];
                if ((string) ($teacher['timezone'] ?? '') !== '') $label .= ' · ' . (string) $teacher['timezone'];
                echo '<option value="' . esc_attr((string) (int) ($teacher['id'] ?? 0)) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Local date</span><input type="date" name="local_date" required value="' . esc_attr($academyNow->format('Y-m-d')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>Local start time</span><input type="time" name="local_time" step="60" required value="' . esc_attr($academyNow->format('H:i')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>Timezone</span><input type="text" name="timezone" list="dzn-academy-timezones" required autocomplete="off" value="' . esc_attr($academyZone) . '"></label>';
            echo self::timezoneList($zones);
            echo '<p class="dzn-academy-dialog__hint">Submitting replaces this introduction in one database transaction: the replacement is created, the original confirmation or continuation and any unpaid payment link are closed together. If the replacement time is invalid, occupied or claimed by another booking, nothing is changed and the original confirmation, hold and payment link remain intact. An introduction whose plan already holds money is refused rather than rebooked.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--neutral">Rebook</button></div>';
            echo '</form></dialog>';
        }

        if ($canCancel) {
            echo '<dialog id="dzn-academy-cancel" class="dzn-academy-dialog" aria-labelledby="dzn-academy-cancel-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-cancel-title">Cancel introduction</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>The booking is cancelled and the normal cancellation workflow runs.</p>';
            echo self::hiddenFields('cancel_intro', 0, 0, 0);
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<p class="dzn-academy-dialog__hint">The Student and Teacher are notified, the provider event is retracted, and the cancellation is recorded. This cannot be undone from this page.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--danger">Cancel introduction</button></div>';
            echo '</form></dialog>';
        }

        if (!empty($completion['start'])) {
            echo '<dialog id="dzn-academy-enrol" class="dzn-academy-dialog" aria-labelledby="dzn-academy-enrol-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-enrol-title">Start the enrolment</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Open the post-intro continuation and queue the payment link.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="start_enrolment">';
            echo '<input type="hidden" name="request_id" value="">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Payment plan</span><select name="plan_kind">';
            echo '<option value="full">Full payment for the 12-class course</option>';
            echo '<option value="two_instalments">Two instalments</option>';
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Agreement note</span><textarea name="note" rows="3" required></textarea><small class="dzn-academy-field__hint">What was agreed, with whom and how. Recorded with the administrator attestation.</small></label>';
            echo '<p class="dzn-academy-dialog__hint">This records the accepted arrangement, converts it through the canonical continuation and issues the commercial offer with a pending payment obligation. No class, no charge and no verified payment is created; the Student completes the payment in their own account.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--positive">Start enrolment</button></div>';
            echo '</form></dialog>';
        }

        if (!empty($completion['resume'])) {
            echo '<dialog id="dzn-academy-resume" class="dzn-academy-dialog" aria-labelledby="dzn-academy-resume-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-resume-title">Resume enrolment</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Recover this enrolment from the step it is actually stuck at.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="resume_enrolment">';
            echo '<input type="hidden" name="request_id" value="">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Recovery note</span><textarea name="note" rows="3" required minlength="1" maxlength="1000"></textarea><small class="dzn-academy-field__hint">What you are repairing and why. Recorded with the recovery attempt.</small></label>';
            echo '<p class="dzn-academy-dialog__hint">One action recovers the case: the engine inspects the delivered introduction, the slot and reservation, the offer and checkout, the invitation, the verified payment and the activation, resumes from the first incomplete step, and reuses every valid record. You will see exactly which action ran and what the Student can do next. No duplicate enrolment, offer, invitation or classes are created.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--positive">Resume enrolment</button></div>';
            echo '</form></dialog>';
        }

        if (!empty($completion['move_first_class'])) {
            echo '<dialog id="dzn-academy-move-first-class" class="dzn-academy-dialog" aria-labelledby="dzn-academy-move-first-class-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-move-first-class-title">Move the first regular class</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Set or move the first regular class to an agreed time.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="move_first_class">';
            echo '<input type="hidden" name="request_id" value="">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Local date</span><input type="date" name="local_date" required value="' . esc_attr($academyNow->format('Y-m-d')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>Local start time</span><input type="time" name="local_start_time" step="60" required value="' . esc_attr($academyNow->format('H:i')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>Timezone</span><input type="text" name="timezone" list="dzn-academy-timezones" required autocomplete="off" value="' . esc_attr($academyZone) . '"></label>';
            echo '<label class="dzn-academy-field"><span>Agreement note</span><textarea name="note" rows="3" required minlength="3" maxlength="500"></textarea><small class="dzn-academy-field__hint">3 to 500 characters. The agreement behind the replacement slot.</small></label>';
            echo '<p class="dzn-academy-dialog__hint">This moves the first regular class (or the held weekly slot before payment) to the agreed date, time and timezone. The delivered introduction and its recorded history are never changed. If another occupant still blocks the slot, the hold is recorded as conflicted and the case asks for a reschedule instead of failing silently.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--neutral">Move first class</button></div>';
            echo '</form></dialog>';
        }

        if (!empty($completion['attest_occurrence'])) {
            echo '<dialog id="dzn-academy-attest-occurrence" class="dzn-academy-dialog" aria-labelledby="dzn-academy-attest-occurrence-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-attest-occurrence-title">Attest the historical occurrence</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Record the original delivered time so the continuation can resume.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="attest_intro_occurrence">';
            echo '<input type="hidden" name="request_id" value="">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Original local date</span><input type="date" name="local_date" required value="' . esc_attr($academyNow->format('Y-m-d')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>Original local start time</span><input type="time" name="local_start_time" step="60" required value="' . esc_attr($academyNow->format('H:i')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>Timezone</span><input type="text" name="timezone" list="dzn-academy-timezones" required autocomplete="off" value="' . esc_attr($academyZone) . '"></label>';
            echo '<label class="dzn-academy-field"><span>Correction note</span><textarea name="note" rows="3" required minlength="3" maxlength="500"></textarea><small class="dzn-academy-field__hint">3 to 500 characters. Your attested evidence for the original time.</small></label>';
            echo '<p class="dzn-academy-dialog__hint">The legacy records cannot prove the original delivered time because the confirmation was edited afterwards. Your attested occurrence restores the historical record exactly once; the delivery outcome keeps its original end time.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--positive">Attest occurrence</button></div>';
            echo '</form></dialog>';
        }

        if (!empty($completion['decline'])) {
            echo '<dialog id="dzn-academy-decline" class="dzn-academy-dialog" aria-labelledby="dzn-academy-decline-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-decline-title">Mark as not converted</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Record that this introduction is not continuing.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="decline_continuation">';
            echo '<input type="hidden" name="request_id" value="">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Reason</span><textarea name="note" rows="3" required minlength="3" maxlength="500"></textarea><small class="dzn-academy-field__hint">3 to 500 characters. Recorded in the audit trail with your account.</small></label>';
            echo '<p class="dzn-academy-dialog__hint">This writes the same not-continuing decision the Student can record in the portal, with your attestation. Any held first regular slot is released, the continuation closes, and the introduction moves to Not converted introductions. Nothing is deleted.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--danger">Mark as not converted</button></div>';
            echo '</form></dialog>';
        }

        if (!empty($completion['reopen'])) {
            echo '<dialog id="dzn-academy-reopen" class="dzn-academy-dialog" aria-labelledby="dzn-academy-reopen-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-reopen-title">Reopen the payment window</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Open the existing lapsed plan for payment again.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="reopen_continuation">';
            echo '<input type="hidden" name="request_id" value="">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Window</span><select name="days">';
            foreach (array(3, 5, 7, 10, 14) as $days) {
                echo '<option value="' . esc_attr((string) $days) . '"' . ($days === 7 ? ' selected' : '') . '>' . esc_html($days . ' days') . '</option>';
            }
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Reason</span><textarea name="note" rows="3" required minlength="3" maxlength="500"></textarea><small class="dzn-academy-field__hint">3 to 500 characters. Recorded in the audit trail with your account.</small></label>';
            echo '<p class="dzn-academy-dialog__hint">The existing plan, price and instalments are kept. The Teacher\'s next weekly slot is checked first; if it is taken, the window is refused. No class, charge or payment is created here: the Student pays in their own account, and classes start only after verified payment.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--positive">Reopen payment</button></div>';
            echo '</form></dialog>';
        }

        if (!empty($completion['message'])) {
            echo '<dialog id="dzn-academy-whatsapp" class="dzn-academy-dialog dzn-academy-dialog--wide" aria-labelledby="dzn-academy-whatsapp-title">';
            echo '<div class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-whatsapp-title">Send a message</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Compose the reviewed continuation message.</p>';
            echo '<p class="dzn-academy-dialog__hint" data-dzn-academy-whatsapp-target></p>';
            echo '<label class="dzn-academy-field"><span>Message</span><textarea rows="12" readonly data-dzn-academy-message-text></textarea></label>';
            echo '<p class="dzn-academy-dialog__hint">This composes text only. Nothing is sent from here: the message opens in WhatsApp so you can check it and send it from your own account.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button>';
            echo '<button type="button" class="button" data-dzn-academy-copy>Copy message</button>';
            echo '<a class="button button-primary dzn-academy-button--positive" data-dzn-academy-whatsapp-link href="#" target="_blank" rel="noopener noreferrer">Open WhatsApp</a></div>';
            echo '</div></dialog>';
            echo '<template id="dzn-academy-whatsapp-template"><pre>' . esc_html(self::messageTemplate()) . '</pre></template>';
        }

        if ($canReactivate) {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            echo '<dialog id="dzn-academy-confirm-booking" class="dzn-academy-dialog dzn-academy-dialog--wide" aria-labelledby="dzn-academy-confirm-booking-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-confirm-booking-title">Confirm waiting-list booking</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Book a waiting-list request for a Teacher at the agreed day and time.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="confirm_booking_intro">';
            echo '<input type="hidden" name="request_id" value="">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Teacher <span class="dzn-academy-required" aria-hidden="true">*</span></span><select name="teacher_id" required data-dzn-academy-confirm-teacher>';
            echo '<option value="">Choose a Teacher</option>';
            foreach ($teachers as $teacher) {
                $label = (string) ($teacher['name'] ?? 'Teacher');
                if ((string) ($teacher['reference'] ?? '') !== '') $label .= ' · ' . (string) $teacher['reference'];
                if ((string) ($teacher['timezone'] ?? '') !== '') $label .= ' · ' . (string) $teacher['timezone'];
                echo '<option value="' . esc_attr((string) (int) ($teacher['id'] ?? 0)) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<div class="dzn-academy-dialog__grid">';
            echo '<label class="dzn-academy-field"><span>Local date <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="date" name="local_date" required></label>';
            echo '<label class="dzn-academy-field"><span>Local start time <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="time" name="local_time" step="60" required></label>';
            echo '</div>';
            echo '<p class="dzn-academy-dialog__hint" data-dzn-academy-confirm-zone></p>';
            echo '<label class="dzn-academy-field"><span>Teacher agreement channel <span class="dzn-academy-required" aria-hidden="true">*</span></span><select name="agreement_channel" required>';
            foreach (array('phone' => 'Phone', 'whatsapp' => 'WhatsApp', 'email' => 'Email', 'in_person' => 'In person', 'video_call' => 'Video call', 'other_verified' => 'Other verified') as $value => $label) {
                echo '<option value="' . esc_attr($value) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Agreement reference <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="text" name="agreement_reference" required autocomplete="off"></label>';
            echo '<label class="dzn-academy-field"><span>Agreement time (UTC) <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="text" name="agreement_at" required autocomplete="off" value="' . esc_attr($now->format('Y-m-d H:i:s')) . '"><small class="dzn-academy-field__hint">YYYY-MM-DD HH:MM:SS UTC</small></label>';
            echo '<label class="dzn-academy-field"><span>Availability-preference override</span><select name="override_reason">';
            echo '<option value="">Within published availability</option>';
            echo '<option value="teacher_agreed_outside_preference">Teacher agreed outside preference</option>';
            echo '<option value="mutual_reschedule">Mutual reschedule</option>';
            echo '<option value="operational_exception">Operational exception</option>';
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Staff reason <span class="dzn-academy-required" aria-hidden="true">*</span></span><textarea name="staff_reason" rows="2" required minlength="3" maxlength="1000"></textarea></label>';
            echo '<label class="dzn-academy-field"><span>Match-found message (copy to tell the Student)</span><textarea rows="6" readonly data-dzn-academy-waiting-message></textarea></label>';
            echo '<p class="dzn-academy-dialog__hint">The message above is composed text only; nothing is sent from here. Copy it, message the Student over WhatsApp to agree the time, then confirm.</p>';
            echo '<p class="dzn-academy-dialog__hint">Confirming reactivates the request at this day and time and books it through the normal manual-match authority. No Teacher offer is sent; the Student notice and the provider projection follow the normal confirmation flow.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button>';
            echo '<button type="button" class="button" data-dzn-academy-copy>Copy message</button>';
            echo '<button type="submit" class="button button-primary dzn-academy-button--positive">Confirm booking</button></div>';
            echo '</form></dialog>';
            echo '<template id="dzn-academy-waiting-whatsapp-template"><pre>' . esc_html(self::waitingMessageTemplate()) . '</pre></template>';
        }
    }

    /**
     * The in-page dialogs for one class inside an enrolment.
     *
     * @param list<string> $zones
     * @param array{absent?:bool,cancel?:bool,reschedule?:bool,attendance?:bool} $actions
     */
    private static function classModals(string $academyZone, array $zones, array $actions): void {
        $now = new \DateTimeImmutable('now', new \DateTimeZone($academyZone));
        if (!empty($actions['attendance'])) {
            echo '<dialog id="dzn-academy-class-attendance" class="dzn-academy-dialog" aria-labelledby="dzn-academy-class-attendance-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-class-attendance-title">Change the class attendance</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Record the attendance through the attendance-review authority.</p>';
            echo '<p class="dzn-academy-dialog__hint"><strong>Current canonical status:</strong> <span data-dzn-academy-current-attendance>Not recorded</span></p>';
            echo '<p class="dzn-academy-dialog__hint" data-dzn-academy-attendance-preview aria-live="polite">Choose a status and cause to preview entitlement, remuneration and statement consequences before confirming.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="class_attendance">';
            echo '<input type="hidden" name="class_id" value="">';
            echo '<input type="hidden" name="schedule_version_id" value="">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<input type="hidden" name="_wpnonce_preview" value="' . esc_attr(wp_create_nonce('dzn_academy_attendance_preview')) . '">';
            echo '<label class="dzn-academy-field"><span>Attendance status</span><select name="attendance_status" required>'
                . '<option value="delivered">Confirm attended / delivered — settle, complete Lesson and Finance</option>'
                . '<option value="student_no_show">Student no-show — consume occurrence, complete Lesson and apply Finance policy</option>'
                . '<option value="interruption">Interrupted — delivered occurrence, complete Lesson and apply compensation policy</option>'
                . '<option value="teacher_non_delivery">Teacher or academy non-delivery — record canonical obligation / reconciliation</option>'
                . '<option value="cancelled">Cancelled — explicit cancellation cause; restores entitlement for mutual/teacher/academy-technical causes</option>'
                . '<option value="review_required">Review required — block completion and payability pending review</option>'
                . '<option value="record_no_change">No attendance change — close an open attendance case without canonical change</option>'
                . '<option value="reassess">Reassess current evidence through the attendance authority</option>'
                . '</select><small class="dzn-academy-field__hint">Each choice uses the existing canonical attendance/delivery authority and idempotency checks; duplicate settlement, remuneration, snapshot or entitlement consumption is refused. No change and reassess require an existing attendance case.</small></label>';
            echo '<label class="dzn-academy-field"><span>Cancellation cause</span><select name="cause_code">'
                . '<option value="">Not a cancellation</option>'
                . '<option value="mutual">Mutual agreement — restore entitlement</option>'
                . '<option value="teacher">Teacher unavailable — restore entitlement</option>'
                . '<option value="academy_technical">Academy technical failure — restore entitlement</option>'
                . '<option value="student">Student requested — consumes occurrence, no academy obligation</option>'
                . '</select><small class="dzn-academy-field__hint">Required when the status is Cancelled. The cause controls whether an academy obligation restores the Student entitlement; none consumes the two-per-Term replacement allowance.</small></label>';
            echo '<label class="dzn-academy-field"><span>Correction reason</span><textarea name="correction_reason" rows="2" required minlength="3" maxlength="500" placeholder="Why is this attendance state being confirmed or corrected?"></textarea><small class="dzn-academy-field__hint">Required (3 to 500 characters). Recorded in the append-only administrator audit evidence.</small></label>';
            echo '<label class="dzn-academy-field"><span>Evidence reference</span><input type="text" name="evidence_reference" required autocomplete="off"><small class="dzn-academy-field__hint">Required. The staff evidence reference is represented by a digest in the administrator audit event.</small></label>';
            echo '<p class="dzn-academy-dialog__hint">This uses the existing attendance-review authority: the case keeps its evidence, decisions are append-only, and the canonical Lesson/Finance authorities apply the resulting completion and payability consequences.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--positive">Apply attendance status</button></div>';
            echo '</form></dialog>';
        }
        if (!empty($actions['reschedule'])) {
            echo '<dialog id="dzn-academy-class-reschedule" class="dzn-academy-dialog" aria-labelledby="dzn-academy-class-reschedule-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-class-reschedule-title">Change the class time</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Choose the new local date, time and timezone.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="class_reschedule">';
            echo '<input type="hidden" name="class_id" value="">';
            echo '<input type="hidden" name="schedule_version_id" value="">';
            echo '<input type="hidden" name="assignment_id" value="">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>New date</span><input type="date" name="local_wall_date" required value="' . esc_attr($now->format('Y-m-d')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>New time</span><input type="time" name="local_wall_time" step="60" required value="' . esc_attr($now->format('H:i')) . '"></label>';
            echo '<label class="dzn-academy-field"><span>Timezone</span><input type="text" name="schedule_timezone" list="dzn-academy-timezones" required autocomplete="off" value="' . esc_attr($academyZone) . '"></label>';
            echo self::timezoneList($zones);
            echo '<label class="dzn-academy-field"><span>Note</span><input type="text" name="evidence_reference" autocomplete="off"><small class="dzn-academy-field__hint">Optional. Recorded as the staff evidence reference for this change.</small></label>';
            echo '<p class="dzn-academy-dialog__hint">The class moves through the canonical schedule authority: the previous version is superseded, the previous capacity claim is released, and the normal provider projection follows. The Teacher availability and conflict checks still apply.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--neutral">Change time</button></div>';
            echo '</form></dialog>';
        }
        if (!empty($actions['owed_replacement'])) {
            echo '<dialog id="dzn-academy-class-owed-replacement" class="dzn-academy-dialog" aria-labelledby="dzn-academy-class-owed-replacement-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-class-owed-replacement-title">Schedule an academy-owed replacement</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Choose the exact date and start time for the owed replacement class. No date is preselected.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="class_owed_replacement">';
            echo '<input type="hidden" name="class_id" value="">';
            echo '<input type="hidden" name="obligation_id" value="">';
            echo '<input type="hidden" name="idempotency_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            echo '<input type="hidden" name="evidence_at" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Local date <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="date" name="local_wall_date" required><small class="dzn-academy-field__hint">No date is selected automatically; choose the exact date.</small></label>';
            echo '<label class="dzn-academy-field"><span>Local start time <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="time" name="local_wall_time" step="60" required><small class="dzn-academy-field__hint">The exact local start time; no time is selected automatically.</small></label>';
            echo '<label class="dzn-academy-field"><span>Local timezone <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="text" name="schedule_timezone" list="dzn-academy-timezones" required autocomplete="off"><small class="dzn-academy-field__hint">Explicit IANA timezone for the chosen wall clock.</small></label>';
            echo self::timezoneList($zones);
            echo '<label class="dzn-academy-field"><span>Duration (minutes)</span><input type="number" name="duration_minutes" min="1" max="1440"><small class="dzn-academy-field__hint">Optional. Leave blank to use the Course default length.</small></label>';
            echo '<label class="dzn-academy-field"><span>Scheduling evidence reference <span class="dzn-academy-required" aria-hidden="true">*</span></span><input type="text" name="evidence_reference" required autocomplete="off"><small class="dzn-academy-field__hint">Required. Only a digest of the reference is stored.</small></label>';
            echo '<p class="dzn-academy-dialog__hint">The obligation remains immutable and one replacement is issued in a single transaction with its first schedule version. The Student replacement allowance is not consumed; the Teacher remuneration snapshot and payability follow the canonical Finance authorities when the replacement is delivered.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--positive">Schedule owed replacement</button></div>';
            echo '</form></dialog>';
        }
        if (!empty($actions['cancel'])) {
            echo '<dialog id="dzn-academy-class-cancel" class="dzn-academy-dialog" aria-labelledby="dzn-academy-class-cancel-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-class-cancel-title">Cancel the class</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>The class is released and cancelled with the reason recorded.</p>';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="class_cancel_lesson">';
            echo '<input type="hidden" name="class_id" value="">';
            echo '<input type="hidden" name="schedule_version_id" value="">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Reason</span><select name="reason_code">';
            foreach (array('academy_unavailable' => 'Academy unavailable', 'teacher_cancelled' => 'Teacher cancelled', 'student_cancelled' => 'Student cancelled', 'attested_non_delivery' => 'Attested non-delivery') as $value => $label) {
                echo '<option value="' . esc_attr($value) . '">' . esc_html($label) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="dzn-academy-field"><span>Note</span><input type="text" name="evidence_reference" autocomplete="off"><small class="dzn-academy-field__hint">Optional. Recorded as the staff evidence reference.</small></label>';
            echo '<p class="dzn-academy-dialog__hint">The occurrence is released, then cancelled. The audit, the attendance evidence, the replacement eligibility and the financial history are preserved. Academy unavailable records an academy obligation and does not consume the Student replacement allowance.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary dzn-academy-button--danger">Cancel class</button></div>';
            echo '</form></dialog>';
        }
    }

    /** @param list<string> $zones */
    private static function timezoneList(array $zones, string $id = 'dzn-academy-timezones'): string {
        $html = '<datalist id="' . esc_attr($id) . '">';
        foreach ($zones as $zone) $html .= '<option value="' . esc_attr($zone) . '"></option>';
        return $html . '</datalist>';
    }

    /**
     * @param list<array<string,mixed>> $booked
     * @return list<string>
     */
    private static function timezones(array $booked, string $academyZone): array {
        $zones = array($academyZone, 'UTC', 'Asia/Tehran', 'Europe/London', 'Europe/Berlin', 'America/New_York', 'America/Los_Angeles', 'Asia/Dubai', 'Asia/Istanbul', 'Australia/Brisbane', 'Australia/Sydney');
        foreach ($booked as $row) {
            foreach (array((string) ($row['teacher_timezone'] ?? ''), (string) ($row['student_timezone'] ?? '')) as $zone) {
                $zone = trim($zone);
                if ($zone !== '') $zones[] = $zone;
            }
        }
        return array_values(array_unique($zones));
    }

    /** @param list<array<string,mixed>> $rows */
    private static function enrolmentSection(array $rows, string $academyZone, array $classActions = array(), array $sort = array(), string $baseUrl = '', bool $readUnavailable = false): void {
        echo '<section class="dzn-academy-section" aria-labelledby="dzn-academy-enrolments-title">';
        echo '<div class="dzn-academy-section__head"><div><h2 id="dzn-academy-enrolments-title">Enrolments <span class="dzn-academy-count">' . esc_html((string) count($rows)) . '</span></h2><p>Paid and running enrolments with their current Term. Twelve session indicators show the Term progress with text for every status; expand an enrolment for its current-Term classes and the attendance, absence, notification, Meet and recording evidence each one holds. A payment pending introduction stays in Completed introductions; once payment activates the Term, it appears here and nowhere else.</p></div></div>';
        if (!$rows) {
            echo $readUnavailable
                ? '<p class="dzn-academy-empty dzn-academy-empty--unavailable" role="status">The enrolment source could not be read. This is not a valid empty result; reload the Enrolments tab and retry.</p></section>'
                : '<p class="dzn-academy-empty">No running enrolments.</p></section>';
            return;
        }
        echo '<div class="dzn-academy-tablewrap" role="region" aria-label="Enrolments" tabindex="0"><table class="dzn-academy-table dzn-academy-table--enrolments">';
        echo '<caption class="screen-reader-text">Running enrolments with their current Term, 12-session progress, renewal history and next class.</caption>';
        echo '<thead><tr>';
        echo self::sortHead('enrolment', 'student', 'Student', $sort, $baseUrl);
        echo self::sortHead('enrolment', 'instrument', 'Instrument', $sort, $baseUrl);
        echo self::sortHead('enrolment', 'teacher', 'Teacher', $sort, $baseUrl);
        echo self::sortHead('enrolment', 'next_class', 'Next class', $sort, $baseUrl);
        echo self::sortHead('enrolment', 'term', 'Term', $sort, $baseUrl);
        echo self::sortHead('enrolment', 'term_number', 'Term no.', $sort, $baseUrl);
        echo self::sortHead('enrolment', 'class', 'Class', $sort, $baseUrl);
        echo self::sortHead('enrolment', 'replacement', 'Replacement', $sort, $baseUrl);
        echo '<th scope="col">Term progress</th>';
        echo '<th scope="col"><span class="screen-reader-text">Actions</span></th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) self::enrolmentRow($row, $academyZone, $classActions);
        echo '</tbody></table></div></section>';
    }

    /** @param array<string,mixed> $row */
    private static function enrolmentRow(array $row, string $academyZone, array $classActions = array()): void {
        $teacherReference = (string) ($row['teacher_reference'] ?? '');
        if ($teacherReference === '' && (int) ($row['teacher_id'] ?? 0) > 0) $teacherReference = '#' . (int) $row['teacher_id'];
        $termId = (int) ($row['term_id'] ?? 0);

        echo '<tr>';
        echo '<td data-label="Student"><strong>' . esc_html((string) ($row['student_name'] ?? 'Student')) . '</strong>';
        if ((string) ($row['student_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['student_reference']) . '</span>';
        echo self::studentWhatsApp($row);
        echo '</td>';
        echo '<td data-label="Instrument"><strong>' . esc_html((string) ($row['instrument_name'] ?? 'Instrument')) . '</strong>';
        if ((string) ($row['instrument_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['instrument_reference']) . '</span>';
        echo '</td>';
        echo '<td data-label="Teacher"><strong>' . esc_html((string) ($row['teacher_name'] ?? 'Teacher')) . '</strong>';
        if ($teacherReference !== '') echo '<span class="dzn-academy-sub">' . esc_html($teacherReference) . '</span>';
        echo '</td>';
        $nextClassAvailable = ($row['next_class_available'] ?? true) !== false;
        echo '<td data-label="Next class">' . ($nextClassAvailable
            ? self::clocks(
                (string) ($row['next_class_utc'] ?? ''),
                array(
                    array('Teacher', (string) ($row['teacher_timezone'] ?? '')),
                    array('Student', (string) ($row['student_timezone'] ?? '')),
                    array('Academy', $academyZone),
                )
            )
            : '<span class="dzn-academy-muted">Next class unavailable</span>') . '</td>';
        $termAvailable = ($row['term_available'] ?? true) !== false;
        echo '<td data-label="Term">';
        if (!$termAvailable) {
            echo '<span class="dzn-academy-muted">Term unavailable</span>';
        } elseif ($termId > 0) {
            $label = (string) ($row['term_reference'] ?? '');
            echo '<strong>' . esc_html($label !== '' ? $label : 'Term') . '</strong><span class="dzn-academy-sub">#' . esc_html((string) $termId) . '</span>';
            $termInspect = AcademyTabController::inspectUrl('term', $termId);
            if ($termInspect !== '') echo '<a class="dzn-academy-sub" href="' . esc_url($termInspect) . '" aria-label="Inspect this Term">Inspect</a>';
        } else {
            echo '<span class="dzn-academy-muted">No Term yet</span>';
        }
        echo '</td>';
        echo '<td data-label="Term number" class="dzn-academy-num">' . ((int) ($row['term_sequence'] ?? 0) > 0 ? esc_html((string) (int) $row['term_sequence']) : '<span class="dzn-academy-muted">—</span>') . '</td>';
        echo '<td data-label="Class" class="dzn-academy-num">' . esc_html((string) (int) ($row['class_completed'] ?? 0) . ' / ' . (string) (int) ($row['class_total'] ?? 0)) . '</td>';
        echo '<td data-label="Replacement" class="dzn-academy-num">' . esc_html((string) (int) ($row['replacement_used'] ?? 0) . ' / ' . (string) (int) ($row['replacement_total'] ?? 0)) . '</td>';
        echo self::termProgressCell($row);
        $enrolmentId = (int) ($row['enrolment_id'] ?? 0);
        $classes = (array) ($row['classes'] ?? array());
        $classesAvailable = ($row['classes_available'] ?? true) !== false;
        $integrity = (array) ($row['integrity'] ?? array());
        $stray = (int) ($integrity['stray_unscheduled'] ?? 0);
        $duplicates = (int) ($integrity['legacy_canonical_duplicates'] ?? 0);
        $panelId = 'dzn-academy-classes-' . $enrolmentId;
        echo '<td data-label="Action" class="dzn-academy-action-cell">';
        if (!$classesAvailable) {
            echo '<span class="dzn-academy-muted">Classes unavailable</span>';
        } elseif ($classes || $stray > 0 || $duplicates > 0) {
            $toggleLabel = $classes ? 'Classes' : 'Unscheduled lessons';
            echo '<button type="button" class="button button-small dzn-academy-button--neutral" data-dzn-academy-toggle="' . esc_attr($panelId) . '" aria-expanded="false" aria-controls="' . esc_attr($panelId) . '">' . esc_html($toggleLabel) . ' <span class="dzn-academy-count">' . esc_html((string) count($classes)) . '</span></button>';
        } else {
            echo '<span class="dzn-academy-muted">No classes yet</span>';
        }
        if ($termId > 0 && (string) ($row['direct_source'] ?? '') !== '' && current_user_can('dzn_issue_commercial_offers')) {
            echo '<details class="dzn-academy-inline-pay"><summary class="button button-small dzn-academy-button--positive">Send payment link</summary>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-inline-pay__form">';
            echo '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            echo '<input type="hidden" name="operation" value="send_direct_payment_link">';
            echo '<input type="hidden" name="term_id" value="' . esc_attr((string) $termId) . '">';
            echo '<input type="hidden" name="idempotency_key" value="' . esc_attr(wp_generate_uuid4()) . '">';
            echo wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            echo '<label class="dzn-academy-field"><span>Payment plan</span><select name="plan_kind"><option value="full">Full payment for the 12-class course</option><option value="two_instalments">Two instalments (6 + 6)</option></select></label>';
            echo '<label class="dzn-academy-field"><span>Agreement note</span><textarea name="note" rows="2" required maxlength="1000"></textarea><small class="dzn-academy-field__hint">1 to 1000 characters. Recorded in the audit trail with your account.</small></label>';
            echo '<button type="submit" class="button button-small button-primary dzn-academy-button--positive">Send payment link</button>';
            echo '</form></details>';
        }
        if ($stray > 0 || $duplicates > 0) {
            echo '<span class="dzn-academy-integrity dzn-academy-integrity--inline" role="status"><strong>Integrity.</strong> ';
            if ($stray > 0) echo esc_html((string) $stray . ' unscheduled lesson' . ($stray === 1 ? '' : 's'));
            if ($stray > 0 && $duplicates > 0) echo ' · ';
            if ($duplicates > 0) echo esc_html((string) $duplicates . ' deduped schedule row' . ($duplicates === 1 ? '' : 's'));
            if (!$classes) echo '. No scheduled classes in the current Term.';
            echo '</span>';
        }
        echo '</td>';
        echo '</tr>';
        echo '<tr class="dzn-academy-classes-row" id="' . esc_attr($panelId) . '" hidden><td colspan="10">';
        if ($stray > 0 || $duplicates > 0) {
            echo '<p class="dzn-academy-integrity" role="status"><strong>Integrity warning.</strong> ';
            if ($stray > 0) echo esc_html((string) $stray . ' lesson' . ($stray === 1 ? '' : 's') . ' in this Term have no schedule and are excluded from this list; no data was deleted.');
            if ($duplicates > 0) echo esc_html(($stray > 0 ? ' ' : '') . (string) $duplicates . ' duplicate legacy/canonical schedule row' . ($duplicates === 1 ? '' : 's') . ' were deduped by lesson.');
            echo '</p>';
        }
        self::classList($classes, $academyZone, $classActions);
        echo '</td></tr>';
    }

    /**
     * The classes of one enrolment's current Term, earliest first, with status and per-class
     * actions. One row per authoritative session; the evidence for that session is a collapsible
     * details cell inside the same row, never a second populated row.
     *
     * @param list<array<string,mixed>> $classes
     * @param array{absent?:bool,cancel?:bool,reschedule?:bool,attendance?:bool} $actions
     */
    private static function classList(array $classes, string $academyZone, array $actions): void {
        if (!$classes) {
            echo '<p class="dzn-academy-empty">This enrolment has no classes in its current Term.</p>';
            return;
        }
        echo '<div class="dzn-academy-classes"><table class="dzn-academy-class-table">';
        echo '<caption class="screen-reader-text">Every class in the current Term, earliest first. Expand Details for schedule, attendance, absence, notification, Meet and recording evidence.</caption>';
        echo '<thead><tr><th scope="col">#</th><th scope="col">Class time</th><th scope="col">Status</th><th scope="col">Evidence</th><th scope="col"><span class="screen-reader-text">Actions</span></th></tr></thead><tbody>';
        foreach ($classes as $class) self::classRow($class, $academyZone, $actions);
        echo '</tbody></table></div>';
    }

    /**
     * One authoritative session as exactly one <tr> and one action cell.
     *
     * @param array<string,mixed> $class
     * @param array{absent?:bool,cancel?:bool,reschedule?:bool,attendance?:bool} $actions
     */
    private static function classRow(array $class, string $academyZone, array $actions): void {
        $id = (int) ($class['lesson_id'] ?? 0);
        $sequence = (int) ($class['sequence'] ?? 0);
        $statusKey = (string) ($class['status_key'] ?? 'scheduled');
        $statusLabel = (string) ($class['status_label'] ?? 'Scheduled');
        $label = 'class ' . ($sequence > 0 ? (string) $sequence : '#' . (string) $id);
        $versionId = (int) ($class['schedule_version_id'] ?? 0);
        $assignmentId = (int) ($class['assignment_id'] ?? 0);
        $state = (string) ($class['state'] ?? '');
        $detail = (array) ($class['detail'] ?? array());
        $delivery = (array) ($detail['delivery'] ?? array());

        echo '<tr class="dzn-academy-class-row dzn-academy-class-row--' . esc_attr($statusKey) . '">';
        echo '<td data-label="#" class="dzn-academy-num">' . ($sequence > 0 ? esc_html((string) $sequence) : '<span class="dzn-academy-muted">—</span>') . '</td>';
        echo '<td data-label="Class time">' . self::classTimeRange($class, $academyZone) . '</td>';
        echo '<td data-label="Status"><span class="dzn-academy-badge dzn-academy-badge--' . esc_attr($statusKey) . '">' . esc_html($statusLabel) . '</span>';
        if (!empty($delivery['available'])) {
            echo '<span class="dzn-academy-sub">' . esc_html(self::deliveryLabel($delivery)) . '</span>';
        }
        echo '</td>';
        echo '<td data-label="Evidence">' . self::classEvidence($class, $academyZone) . '</td>';
        echo '<td data-label="Action" class="dzn-academy-action-cell">' . self::classActions($class, $actions, $label, $id, $versionId, $assignmentId, $state) . '</td>';
        echo '</tr>';
    }

    /**
     * The 12-session term-progress visual. Each indicator carries a visible mark and an
     * accessible name; colour is never the only signal. Two rows of six are produced by the
     * grid defined for .dzn-academy-progress.
     *
     * @param array<string,mixed> $row
     */
    private static function termProgressCell(array $row): void {
        $progress = (array) ($row['term_progress'] ?? array());
        $slots = (array) ($progress['slots'] ?? array());
        $termAvailable = ($row['term_available'] ?? true) !== false;
        $lessonsAvailable = ($row['term_lessons_available'] ?? true) !== false;
        $fundingAvailable = ($row['term_funding_available'] ?? true) !== false;
        echo '<td data-label="Term progress" class="dzn-academy-progress-cell">';
        if (!$termAvailable || !$lessonsAvailable) {
            echo '<span class="dzn-academy-muted">Term progress unavailable</span>';
        } elseif (!$slots) {
            echo '<span class="dzn-academy-muted">No Term yet</span>';
        } else {
            echo '<div class="dzn-academy-progress" role="group" aria-label="Term progress: ' . esc_attr((string) count($slots)) . ' sessions, each with a text status">';
            foreach ($slots as $slot) {
                $status = (string) ($slot['status'] ?? 'not_scheduled');
                $aria = (string) ($slot['aria'] ?? '');
                $mark = match ($status) {
                    'completed' => '✓',
                    'in_progress' => '▶',
                    'awaiting' => '!',
                    'cancelled' => '×',
                    'absent' => 'A',
                    'rescheduled' => '↻',
                    'not_funded' => '–',
                    'scheduled' => '•',
                    default => '·',
                };
                echo '<span class="dzn-academy-session dzn-academy-session--' . esc_attr($status) . '" role="img" aria-label="' . esc_attr($aria) . '" title="' . esc_attr($aria) . '">'
                    . '<span class="dzn-academy-session__mark" aria-hidden="true">' . esc_html($mark) . '</span></span>';
            }
            echo '</div>';
            $counts = (array) ($progress['counts'] ?? array());
            $parts = array();
            foreach (\Delnavazan\Platform\Core\Application\AcademyTermProgress::STATUS_LABELS as $key => $statusLabel) {
                $parts[] = $statusLabel . ' ' . (int) ($counts[$key] ?? 0);
            }
            echo '<p class="dzn-academy-progress__legend">' . esc_html(implode(' · ', $parts)) . '</p>';
            $funded = $progress['funded_sessions'] ?? null;
            $allocation = (int) ($progress['allocation'] ?? 0);
            if (!$fundingAvailable || $funded === null) {
                echo '<span class="dzn-academy-sub">Funding unavailable</span>';
            } elseif ((int) $funded < $allocation) {
                echo '<span class="dzn-academy-sub">' . esc_html($funded . ' of ' . $allocation . ' sessions funded') . '</span>';
            }
        }
        if ((string) ($row['renewal_caption'] ?? '') !== '') {
            echo '<span class="dzn-academy-sub dzn-academy-progress__renewal">' . esc_html((string) $row['renewal_caption']) . '</span>';
        }
        echo '</td>';
    }

    /**
     * @param array<string,mixed> $class
     */
    private static function classTimeRange(array $class, string $academyZone): string {
        $start = (string) ($class['starts_at_utc'] ?? '');
        $end = (string) ($class['ends_at_utc'] ?? '');
        if ($start === '') return '<span class="dzn-academy-muted">Not scheduled</span>';
        $html = '<div class="dzn-academy-times">';
        $html .= self::rangeInZone($start, $end, $academyZone, 'Academy');
        $zone = trim((string) ($class['timezone'] ?? ''));
        if ($zone !== '' && $zone !== $academyZone) $html .= self::rangeInZone($start, $end, $zone, 'Local');
        return $html . '</div>';
    }

    private static function rangeInZone(string $startUtc, string $endUtc, string $zone, string $label): string {
        try {
            $start = (new \DateTimeImmutable($startUtc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($zone));
            $end = $endUtc !== '' ? (new \DateTimeImmutable($endUtc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($zone)) : null;
        } catch (\Throwable) {
            return '<span class="dzn-academy-time"><span class="dzn-academy-time__label">' . esc_html($label) . '</span><span class="dzn-academy-time__value">Not scheduled</span></span>';
        }
        $value = $start->format('D, M j · H:i');
        if ($end !== null) {
            $value .= $start->format('Y-m-d') === $end->format('Y-m-d')
                ? '–' . $end->format('H:i')
                : ' – ' . $end->format('D, M j · H:i');
        }
        return '<span class="dzn-academy-time"><span class="dzn-academy-time__label">' . esc_html($label) . '</span>'
            . '<span class="dzn-academy-time__value"><time datetime="' . esc_attr($start->format(\DATE_ATOM)) . '">' . esc_html($value) . '</time> '
            . '<span class="dzn-academy-time__zone">' . esc_html($zone) . '</span></span></span>';
    }

    /**
     * Collapsible evidence for one class. It is inside the class row, so the list still has one
     * populated row per authoritative session.
     *
     * @param array<string,mixed> $class
     */
    private static function classEvidence(array $class, string $academyZone): string {
        $detail = (array) ($class['detail'] ?? array());
        $schedule = (array) ($detail['schedule'] ?? array());
        $meet = (array) ($detail['meet'] ?? array());
        $calendar = (array) ($detail['calendar'] ?? array());
        $attendance = (array) ($detail['attendance'] ?? array());
        $delivery = (array) ($detail['delivery'] ?? array());
        $recording = (array) ($detail['recording'] ?? array());
        $notifications = (array) ($detail['notifications'] ?? array());
        $unavailable = (array) ($detail['unavailable'] ?? array());

        $rows = array();
        $minutes = (int) ($schedule['duration_minutes'] ?? 0);
        $scheduleText = $minutes > 0 ? 'Scheduled ' . $minutes . ' minutes' : 'Schedule duration not recorded';
        if ((int) ($schedule['version_count'] ?? 0) > 1) $scheduleText .= ' · current occurrence is version ' . (int) $schedule['version_count'];
        if (!empty($schedule['local_date'])) {
            $scheduleText .= ' · local ' . (string) $schedule['local_date'] . ' ' . substr((string) $schedule['local_time'], 0, 5)
                . ((string) ($schedule['timezone'] ?? '') !== '' ? ' (' . (string) $schedule['timezone'] . ')' : '');
        }
        if (!empty($schedule['historical'])) $scheduleText .= ' · historical occurrence version ' . (int) ($schedule['schedule_version_id'] ?? 0);
        $rows[] = array('Schedule', $scheduleText);

        $meetText = (string) ($meet['label'] ?? 'No Meet room recorded');
        if (!empty($meet['link_recorded'])) $meetText .= ' · join link recorded';
        if ((string) ($meet['cohost_state'] ?? '') !== '') $meetText .= ' · co-host ' . (string) $meet['cohost_state'];
        $rows[] = array('Meet', $meetText);
        $calendarText = (string) ($calendar['label'] ?? 'No calendar projection recorded');
        if (!empty($calendar['active'])) $calendarText .= ' · active mapping';
        $rows[] = array('Calendar', $calendarText);

        if (in_array('notifications', $unavailable, true) || empty($notifications['available'])) {
            $rows[] = array('Notifications', 'Notification evidence unavailable.');
        } else {
            $summary = (array) ($notifications['summary'] ?? array());
            $bits = array();
            foreach ($summary as $state => $count) {
                $bits[] = str_replace('_', ' ', (string) $state) . ' ' . (int) $count;
            }
            $notificationText = $bits ? implode(' · ', $bits) : 'No class notification evidence.';
            $recent = array_slice((array) ($notifications['rows'] ?? array()), 0, 3);
            foreach ($recent as $row) {
                $notificationText .= ' · ' . (string) ($row['event_key'] ?? 'event') . ' ' . (string) ($row['audience'] ?? '') . ' ' . (string) ($row['state'] ?? '');
            }
            $rows[] = array('Notifications', $notificationText);
        }

        $claims = (array) ($attendance['claims'] ?? array());
        $absenceClaims = array_values(array_filter($claims, static fn(array $claim): bool => !empty($claim['is_absence'])));
        $attendanceClaims = array_values(array_filter($claims, static fn(array $claim): bool => empty($claim['is_absence'])));
        $historicalAttendance = !empty($attendance['historical']);
        $attendanceUnavailable = in_array('attendance', $unavailable, true) || (string) ($attendance['reason'] ?? '') === 'unavailable';
        if (empty($attendance['permitted'])) {
            $rows[] = array('Absence request', 'Attendance evidence requires the attendance review permission.');
            $rows[] = array('Attendance', 'Attendance evidence requires the attendance review permission.');
        } elseif (empty($attendance['available'])) {
            $reason = $attendanceUnavailable ? 'unavailable' : (string) ($attendance['reason'] ?? '');
            $rows[] = array('Absence request', $reason === 'no_case' ? 'No attendance case recorded for this class.' : 'Absence evidence unavailable.');
            $rows[] = array('Attendance', $reason === 'no_case' ? 'No attendance case recorded for this class.' : 'Attendance evidence unavailable.');
        } else {
            if (!$absenceClaims) {
                $rows[] = array('Absence request', 'No absence request recorded.');
            } else {
                $claimBits = array();
                foreach (array_slice($absenceClaims, 0, 4) as $claim) {
                    $claimBits[] = trim((string) ($claim['label'] ?? 'Absence request') . ' ' . (string) ($claim['observed_at'] ?? ''));
                }
                $rows[] = array('Absence request', implode(' · ', $claimBits));
            }
            $attendanceText = 'Case ' . ((string) ($attendance['status'] ?? '') !== '' ? (string) $attendance['status'] : 'not recorded')
                . ' · source ' . (string) ($attendance['source'] ?? 'none')
                . ' · ' . (!empty($attendance['verified']) ? 'verified delivered' : 'not verified as delivered')
                . ((int) ($attendance['qualifying_seconds'] ?? 0) > 0 ? ' · qualifying ' . self::duration((int) $attendance['qualifying_seconds']) : '');
            if ($historicalAttendance) {
                $attendanceText .= ' · historical occurrence version ' . (int) ($attendance['schedule_version_id'] ?? 0)
                    . ((string) ($attendance['historical_case_state'] ?? '') !== '' ? ' · historical case ' . (string) $attendance['historical_case_state'] : '');
            }
            $rows[] = array('Attendance', $attendanceText);
            if (!$attendanceClaims) {
                $rows[] = array('Attendance evidence', 'No attendance confirmation recorded.');
            } else {
                $claimBits = array();
                foreach (array_slice($attendanceClaims, 0, 4) as $claim) {
                    $claimBits[] = trim((string) ($claim['label'] ?? 'Attendance evidence') . ' ' . (string) ($claim['observed_at'] ?? ''));
                }
                $rows[] = array('Attendance evidence', implode(' · ', $claimBits));
            }
            $intervals = (array) ($attendance['intervals'] ?? array());
            if ($intervals) {
                $intervalBits = array();
                foreach (array_slice($intervals, 0, 6) as $interval) {
                    $intervalBits[] = (string) ($interval['role'] ?? 'participant') . ' join ' . (string) ($interval['join_at_utc'] ?? '—')
                        . ' leave ' . (string) ($interval['leave_at_utc'] ?? '—');
                }
                $rows[] = array('Join / leave', implode(' · ', $intervalBits));
            }
        }

        if (empty($delivery['permitted'])) {
            $rows[] = array('Delivery', 'Delivery evidence requires the delivery permission.');
        } elseif (in_array('delivery', $unavailable, true) || (string) ($delivery['reason'] ?? '') === 'unavailable') {
            $rows[] = array('Delivery', 'Delivery evidence unavailable.');
        } elseif (empty($delivery['available'])) {
            $rows[] = array('Delivery', 'No canonical delivery outcome recorded.');
        } else {
            $deliveryText = self::deliveryLabel($delivery);
            if (!empty($delivery['historical'])) $deliveryText .= ' · historical occurrence';
            $rows[] = array('Delivery', $deliveryText);
        }

        $recordingUnavailable = in_array('recording', $unavailable, true) || (string) ($recording['reason'] ?? '') === 'unavailable';
        if (empty($recording['permitted'])) {
            $rows[] = array('Recording', 'Recording evidence is not available to your role.');
        } elseif ($recordingUnavailable) {
            $rows[] = array('Recording', 'Recording evidence unavailable.');
        } elseif (empty($recording['present'])) {
            $rows[] = array('Recording', 'No recording recorded for this class.');
        } else {
            $recordingText = (string) ($recording['label'] ?? 'Recording state unavailable');
            if ((int) ($recording['duration_ms'] ?? 0) > 0) $recordingText .= ' · ' . self::duration((int) intdiv((int) $recording['duration_ms'], 1000));
            if (empty($recording['playback_available'])) $recordingText .= ' · playback not available';
            if (!empty($recording['historical'])) $recordingText .= ' · historical occurrence version ' . (int) ($recording['schedule_version_id'] ?? 0);
            $rows[] = array('Recording', $recordingText);
        }

        foreach ($unavailable as $source) {
            $rows[] = array('Unavailable', ucfirst((string) $source) . ' evidence could not be read (integrity check failed).');
        }

        $html = '<details class="dzn-academy-class-detail"><summary>Details</summary><dl class="dzn-academy-class-evidence">';
        foreach ($rows as [$term, $value]) {
            $html .= '<dt>' . esc_html($term) . '</dt><dd>' . esc_html($value) . '</dd>';
        }
        return $html . '</dl></details>';
    }

    /** @param array<string,mixed> $delivery */
    private static function deliveryLabel(array $delivery): string {
        $outcome = (string) ($delivery['outcome'] ?? '');
        $basis = (string) ($delivery['completion_basis'] ?? '');
        if ($outcome === 'delivered') return !empty($delivery['verified']) ? 'Delivered attendance verified' : 'Delivered attendance recorded';
        if ($outcome === 'student_no_show') return 'Student no-show recorded';
        if ($outcome !== '') return 'Outcome: ' . $outcome;
        if ($basis === 'presumed') return 'Completed from elapsed time; attendance not verified';
        return 'No delivery outcome';
    }

    private static function duration(int $seconds): string {
        return \Delnavazan\Platform\Core\Application\AcademyClassDetailReadService::formatDuration($seconds);
    }

    /**
     * The one action cell for a class. Every button is gated by both the action capability and the
     * class state the read model exposes; the server re-checks the capability regardless.
     *
     * @param array<string,mixed> $class
     * @param array{absent?:bool,cancel?:bool,reschedule?:bool,attendance?:bool} $actions
     */
    private static function classActions(array $class, array $actions, string $label, int $id, int $versionId, int $assignmentId, string $state): string {
        $html = '';
        if (!empty($actions['absent']) && !empty($class['can_absent'])) {
            if (!empty($actions['attendance']) && !empty($class['can_change_attendance'])) {
                $html .= '<button type="button" class="button button-small dzn-academy-button--warning" aria-haspopup="dialog" data-dzn-academy-open="class-attendance"'
                    . ' data-class-id="' . esc_attr((string) $id) . '"'
                    . ' data-schedule-version-id="' . esc_attr((string) $versionId) . '"'
                    . ' data-class-label="' . esc_attr($label) . '"'
                    . ' data-attendance-status="' . esc_attr((string) ($class['attendance_status_text'] ?? 'not recorded')) . '"'
                    . ' data-default-attendance-status="student_no_show"'
                    . ' aria-label="' . esc_attr('Mark ' . $label . ' absent for the Student through the canonical attendance status selector') . '">Absent</button>';
            }
        }
        if (!empty($actions['attendance']) && !empty($class['can_change_attendance'])) {
            $html .= '<button type="button" class="button button-small dzn-academy-button--neutral" aria-haspopup="dialog" data-dzn-academy-open="class-attendance"'
                . ' data-class-id="' . esc_attr((string) $id) . '"'
                . ' data-schedule-version-id="' . esc_attr((string) $versionId) . '"'
                . ' data-class-label="' . esc_attr($label) . '"'
                . ' data-attendance-status="' . esc_attr((string) ($class['attendance_status_text'] ?? 'not recorded')) . '"'
                . ' aria-label="' . esc_attr('Change the attendance of ' . $label) . '">Change attendance</button>';
        }
        if (!empty($actions['reschedule']) && !empty($class['can_reschedule'])) {
            $html .= '<button type="button" class="button button-small dzn-academy-button--neutral" aria-haspopup="dialog" data-dzn-academy-open="class-reschedule"'
                . ' data-class-id="' . esc_attr((string) $id) . '"'
                . ' data-schedule-version-id="' . esc_attr((string) $versionId) . '"'
                . ' data-assignment-id="' . esc_attr((string) $assignmentId) . '"'
                . ' data-start-utc="' . esc_attr((string) ($class['starts_at_utc'] ?? '')) . '"'
                . ' data-default-zone="' . esc_attr(AcademyClock::identifier()) . '"'
                . ' data-class-label="' . esc_attr($label) . '"'
                . ' aria-label="' . esc_attr('Change the date and time of ' . $label) . '">Change time</button>';
        }
        if (!empty($actions['owed_replacement']) && !empty($class['can_schedule_owed_replacement'])) {
            $html .= '<button type="button" class="button button-small dzn-academy-button--neutral" aria-haspopup="dialog" data-dzn-academy-open="class-owed-replacement"'
                . ' data-class-id="' . esc_attr((string) $id) . '"'
                . ' data-obligation-id="' . esc_attr((string) (int) ($class['owed_obligation_id'] ?? 0)) . '"'
                . ' data-class-label="' . esc_attr($label) . '"'
                . ' aria-label="' . esc_attr('Schedule the academy-owed replacement for ' . $label) . '">Schedule owed replacement</button>';
        }
        if (!empty($actions['cancel']) && !empty($class['can_cancel'])) {
            $html .= '<button type="button" class="button button-small dzn-academy-button--danger" aria-haspopup="dialog" data-dzn-academy-open="class-cancel"'
                . ' data-class-id="' . esc_attr((string) $id) . '"'
                . ' data-schedule-version-id="' . esc_attr((string) $versionId) . '"'
                . ' data-class-label="' . esc_attr($label) . '"'
                . ' aria-label="' . esc_attr('Cancel ' . $label) . '">Cancel</button>';
        }
        // Inspect is a read-only link to the exact record, never a command. It is rendered only when
        // the diagnostics seam has checked that this actor may open this class.
        $inspect = AcademyTabController::inspectUrl('lesson', $id);
        if ($inspect !== '') {
            $html .= '<a class="button button-small dzn-academy-button--info" href="' . esc_url($inspect) . '" aria-label="' . esc_attr('Inspect ' . $label) . '">Inspect</a>';
        }
        return $html !== ''
            ? '<div class="dzn-academy-actions">' . $html . '</div>'
            : '<span class="dzn-academy-muted" aria-label="No action available">—</span>';
    }

    /**
     * One instant on three clocks. The Teacher and Student zones belong to the
     * records; the Academy zone comes from the single Academy clock resolver.
     *
     * @param list<array{0:string,1:string}> $zones
     */
    private static function clocks(string $utc, array $zones): string {
        if ($utc === '') return '<span class="dzn-academy-muted">Not scheduled</span>';
        try {
            $instant = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return '<span class="dzn-academy-muted">Not scheduled</span>';
        }
        $html = '<div class="dzn-academy-times">';
        foreach ($zones as [$label, $zone]) {
            $zone = trim($zone) !== '' ? trim($zone) : 'UTC';
            try {
                $local = $instant->setTimezone(new \DateTimeZone($zone));
            } catch (\Throwable) {
                $zone = 'UTC';
                $local = $instant->setTimezone(new \DateTimeZone('UTC'));
            }
            $html .= '<span class="dzn-academy-time"><span class="dzn-academy-time__label">' . esc_html($label) . '</span>'
                . '<span class="dzn-academy-time__value"><time datetime="' . esc_attr($local->format(\DATE_ATOM)) . '">'
                . esc_html($local->format('D, M j Y · H:i')) . '</time> '
                . '<span class="dzn-academy-time__zone">' . esc_html($zone) . '</span></span></span>';
        }
        return $html . '</div>';
    }
}
