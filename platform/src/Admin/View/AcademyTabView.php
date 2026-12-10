<?php
namespace Delnavazan\Platform\Admin\View;

use Delnavazan\Platform\Admin\Controller\AcademyTabController;
use Delnavazan\Platform\Core\Application\AcademyClock;

/**
 * Presentation for the Academy tab.
 *
 * This is a new, single-page ledger. It does not borrow the layout of the Enrolment
 * desk or the Overview: one shared table shape carries the three introduction
 * sections, and a second shape carries running enrolments. Booked introduction rows
 * carry their own total-override commands and in-page dialogs.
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

    /** Sortable introduction columns, in header order. One shared key set for the three sections. */
    private const INTRO_COLUMNS = array(
        'student' => 'Student',
        'intake' => 'Intake date',
        'instrument' => 'Instrument',
        'teacher' => 'Teacher',
        'time' => 'Booked time',
        'lapsed' => 'Lapsed',
    );

    /** Sortable enrolment columns, in header order. */
    private const ENROLMENT_COLUMNS = array(
        'student' => 'Student',
        'instrument' => 'Instrument',
        'teacher' => 'Teacher',
        'next' => 'Next class',
        'term' => 'Term',
        'term_no' => 'Term number',
        'class' => 'Class',
    );

    /**
     * The operator's sort, already allowlisted by the controller.
     *
     * @return array{key:string,dir:string}
     */
    private static function sortState(array $sort): array {
        $key = (string) ($sort['key'] ?? '');
        if (!isset(self::INTRO_COLUMNS[$key]) && !isset(self::ENROLMENT_COLUMNS[$key])) $key = '';
        return array('key' => $key, 'dir' => (string) ($sort['dir'] ?? '') === 'desc' ? 'desc' : 'asc');
    }

    /** One sortable column header. The link is a plain page reload with the new direction. */
    private static function sortHead(string $key, string $label, array $sort): string {
        $active = $sort['key'] === $key;
        $dir = $active ? $sort['dir'] : 'asc';
        $next = $active && $dir === 'asc' ? 'desc' : 'asc';
        $url = admin_url(
            'admin.php?page=' . AcademyTabController::PAGE
            . '&dzn_sort=' . rawurlencode($key)
            . '&dzn_dir=' . $next
        );
        $aria = $active ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none';
        $mark = $active ? '<span aria-hidden="true" class="dzn-academy-sort__mark">' . ($dir === 'asc' ? '▲' : '▼') . '</span>' : '';
        return '<th scope="col" aria-sort="' . esc_attr($aria) . '" class="dzn-academy-sortable">'
            . '<a class="dzn-academy-sort" href="' . esc_url($url) . '">' . esc_html($label) . $mark . '</a></th>';
    }

    /**
     * Sort one list in place, only when the active key belongs to that table.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $columns
     * @return list<array<string,mixed>>
     */
    private static function sortRows(array $rows, array $sort, array $columns): array {
        $key = $sort['key'];
        if ($key === '' || !isset($columns[$key]) || count($rows) < 2) return $rows;
        $dir = $sort['dir'] === 'desc' ? -1 : 1;
        $value = static function (array $row) use ($key) {
            switch ($key) {
                case 'student': return mb_strtolower(trim((string) ($row['student_name'] ?? '')));
                case 'instrument': return mb_strtolower(trim((string) ($row['instrument_name'] ?? '')));
                case 'teacher': return mb_strtolower(trim((string) ($row['teacher_name'] ?? '')));
                case 'intake': return (string) ($row['request_created_at'] ?? '');
                case 'time': return (string) ($row['starts_at_utc'] ?? '');
                case 'next': return (string) ($row['next_class_utc'] ?? '');
                case 'lapsed': return self::lapsedDays((string) ($row['ends_at_utc'] ?? ''));
                case 'term': return mb_strtolower(trim((string) ($row['term_reference'] ?? '')));
                case 'term_no': return (int) ($row['term_sequence'] ?? 0);
                case 'class': return (int) ($row['class_completed'] ?? 0);
            }
            return '';
        };
        usort($rows, static function (array $a, array $b) use ($value, $dir): int {
            $left = $value($a);
            $right = $value($b);
            $compare = is_int($left) || is_int($right) ? ((int) $left <=> (int) $right) : strnatcasecmp((string) $left, (string) $right);
            return $compare * $dir;
        });
        return $rows;
    }

    /**
     * @param array<string,mixed>|null $intros null when the actor may not read introductions
     * @param list<array<string,mixed>>|null $enrolments null when the actor may not read enrolments
     * @param array{message:string,error:bool}|null $notice
     * @param list<array{id:int,name:string,reference:string,timezone:string}> $teachers
     * @param list<array{id:int,name:string,reference:string,email:string,timezone:string}> $students
     * @param list<array{id:int,name:string,reference:string,instrument:string}> $courses
     * @param array{start?:bool,resend?:bool,decline?:bool} $completion
     * @param array{absent?:bool,cancel?:bool,reschedule?:bool} $classActions
     * @param array{key?:string,dir?:string} $sort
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
        array $sort = array()
    ): void {
        $academyZone = AcademyClock::identifier();
        $sort = self::sortState($sort);
        $booked = $intros !== null ? self::sortRows((array) ($intros['booked'] ?? array()), $sort, self::INTRO_COLUMNS) : array();
        $completedRows = $intros !== null ? self::sortRows((array) ($intros['completed'] ?? array()), $sort, self::INTRO_COLUMNS) : array();
        $pastRows = $intros !== null ? self::sortRows((array) ($intros['past'] ?? array()), $sort, self::INTRO_COLUMNS) : array();
        if ($enrolments !== null) $enrolments = self::sortRows($enrolments, $sort, self::ENROLMENT_COLUMNS);
        $completion['rebook'] = $canOverride;
        $zones = self::timezones($booked, $academyZone);
        $hasCompletion = !empty($completion['start']) || !empty($completion['resend']) || !empty($completion['decline']);
        $completion['message'] = $completedRows && ($canOverride || $canCancel || $hasCompletion);

        echo '<div class="wrap dzn-academy">';
        echo '<header class="dzn-academy__head"><div class="dzn-academy__intro">';
        echo '<p class="dzn-academy__eyebrow">Academy operations</p>';
        echo '<h1>Academy</h1>';
        echo '<p class="dzn-academy__lede">Every introduction and running enrolment in one ledger. Introduction rows move out of this page once they become an enrolment, so the same person is never counted twice.</p>';
        echo '</div><p class="dzn-academy__clock"><span>Academy time</span><strong>' . esc_html($academyZone) . '</strong></p></header>';

        if ($notice !== null && $notice['message'] !== '') {
            $class = $notice['error'] ? 'notice-error' : 'notice-info';
            echo '<div class="notice ' . esc_attr($class) . ' inline"><p>' . esc_html($notice['message']) . '</p></div>';
        }

        if ($intros === null && $enrolments === null) {
            echo '<p class="dzn-academy-empty">Your role has no Academy ledger authority.</p></div>';
            return;
        }

        $counts = $intros !== null ? (array) ($intros['counts'] ?? array()) : array();
        if ($intros !== null) {
            self::introSection(
                'booked',
                'New introductions',
                'Scheduled introductions, newest first. An introduction with no Teacher yet stays here even after its requested time, because it is still waiting to be placed.',
                $booked,
                (int) ($counts['booked'] ?? 0),
                $academyZone,
                true,
                $canCancel,
                $canOverride,
                $canOverride,
                array(),
                $sort
            );
            self::introSection(
                'completed',
                'Completed introductions',
                'The introduction is delivered and the continuation still needs a payment or activation decision. The lapsed count is the time since it ended.',
                $completedRows,
                (int) ($counts['completed'] ?? 0),
                $academyZone,
                true,
                false,
                $canOverride,
                false,
                $completion,
                $sort
            );
        }

        if ($enrolments !== null) {
            self::enrolmentSection($enrolments, $academyZone, $classActions, $sort);
        }

        if ($intros !== null) {
            self::pastSection($pastRows, (int) ($counts['past'] ?? 0), $academyZone, $sort);
        }

        if ($intros !== null && ($canOverride || ($booked && $canCancel) || !empty($completion['message']) || ($canOverride && $completedRows))) {
            self::modals($academyZone, $teachers, $zones, $canCancel, $canOverride, $students, $courses, $completedRows ? $completion : array());
        }
        if ($enrolments !== null && $classActions) {
            self::classModals($academyZone, $zones, $classActions);
        }

        echo '</div>';
    }

    /** @param list<array<string,mixed>> $rows */
    private static function introSection(string $key, string $title, string $lede, array $rows, int $count, string $academyZone, bool $withActions, bool $canCancel = false, bool $canOverride = false, bool $withCreate = false, array $completion = array(), array $sort = array()): void {
        echo '<section class="dzn-academy-section" aria-labelledby="dzn-academy-' . esc_attr($key) . '-title">';
        echo '<div class="dzn-academy-section__head"><div><h2 id="dzn-academy-' . esc_attr($key) . '-title">' . esc_html($title) . ' <span class="dzn-academy-count">' . esc_html((string) $count) . '</span></h2><p>' . esc_html($lede) . '</p></div>';
        if ($withCreate) {
            echo '<div class="dzn-academy-section__actions"><button type="button" class="button button-primary" aria-haspopup="dialog" data-dzn-academy-open="create">Create intro</button></div>';
        }
        echo '</div>';
        if (!$rows) {
            echo '<p class="dzn-academy-empty">' . esc_html($count === 0 ? 'No introductions in this section.' : 'This section could not be displayed.') . '</p></section>';
            return;
        }
        echo '<div class="dzn-academy-tablewrap" role="region" aria-label="' . esc_attr($title) . '" tabindex="0"><table class="dzn-academy-table">';
        echo '<caption class="screen-reader-text">' . esc_html($title) . '. Use the column headers to sort.</caption>';
        self::introHead($sort, $key === 'completed');
        echo '<tbody>';
        foreach ($rows as $row) self::introRow($row, $academyZone, $withActions, $canCancel, $canOverride, $key === 'completed', $completion, $key === 'completed');
        echo '</tbody></table></div></section>';
    }

    /** @param list<array<string,mixed>> $rows */
    private static function pastSection(array $rows, int $count, string $academyZone, array $sort = array()): void {
        echo '<details class="dzn-academy-section dzn-academy-past">';
        echo '<summary><span><strong>Not converted introductions</strong> <span class="dzn-academy-count">' . esc_html((string) $count) . '</span></span><span class="dzn-academy-past__hint">Collapsed · introductions that did not become an enrolment</span></summary>';
        echo '<div class="dzn-academy-past__body"><p class="dzn-academy-section__lede">No-shows, cancellations, outcomes still to record, delivered introductions whose continuation has closed, and introductions recorded as not converting.</p>';
        if (!$rows) {
            echo '<p class="dzn-academy-empty">No introductions here.</p></div></details>';
            return;
        }
        echo '<div class="dzn-academy-tablewrap" role="region" aria-label="Not converted introductions" tabindex="0"><table class="dzn-academy-table">';
        echo '<caption class="screen-reader-text">Not converted introductions. Use the column headers to sort.</caption>';
        self::introHead($sort, true);
        echo '<tbody>';
        foreach ($rows as $row) self::introRow($row, $academyZone, false, false, false, false, array(), true);
        echo '</tbody></table></div></div></details>';
    }

    private static function introHead(array $sort = array(), bool $withLapsed = false): void {
        echo '<thead><tr>';
        echo self::sortHead('student', 'Student', $sort);
        echo self::sortHead('intake', 'Intake date', $sort);
        echo self::sortHead('instrument', 'Instrument', $sort);
        echo self::sortHead('teacher', 'Teacher', $sort);
        echo self::sortHead('time', 'Booked time', $sort);
        if ($withLapsed) echo self::sortHead('lapsed', 'Lapsed', $sort);
        echo '<th scope="col"><span class="screen-reader-text">Actions</span></th>';
        echo '</tr></thead>';
    }

    /** @param array<string,mixed> $row */
    private static function introRow(array $row, string $academyZone, bool $withActions, bool $canCancel = false, bool $canOverride = false, bool $completed = false, array $completion = array(), bool $withLapsed = false): void {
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

        echo '<tr>';
        echo '<td data-label="Student" class="dzn-academy-cell--student">' . self::recordName('dzn-student', (int) ($row['student_id'] ?? 0), (string) ($row['student_name'] ?? ''), 'Student');
        if ($studentReference !== '') echo '<span class="dzn-academy-sub">' . esc_html($studentReference) . '</span>';
        if ($contact) echo '<span class="dzn-academy-sub">' . esc_html(implode(' · ', $contact)) . '</span>';
        if ($email !== '') echo '<span class="dzn-academy-sub"><a href="mailto:' . esc_attr($email) . '">' . esc_html($email) . '</a></span>';
        echo '</td>';
        echo '<td data-label="Intake date">' . self::intake((string) ($row['request_created_at'] ?? ''), $academyZone) . '</td>';
        echo '<td data-label="Instrument"><strong>' . esc_html((string) ($row['instrument_name'] ?? 'Instrument')) . '</strong>';
        if ((string) ($row['instrument_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['instrument_reference']) . '</span>';
        echo '</td>';
        echo '<td data-label="Teacher">' . self::recordName('dzn-teachers-menu', (int) ($row['teacher_id'] ?? 0), (string) ($row['teacher_name'] ?? ''), 'Teacher');
        if ($teacherReference !== '') echo '<span class="dzn-academy-sub">' . esc_html($teacherReference) . '</span>';
        echo '</td>';
        echo '<td data-label="Booked time">' . self::clocks(
            (string) ($row['starts_at_utc'] ?? ''),
            array(
                array('Teacher', (string) ($row['teacher_timezone'] ?? '')),
                array('Student', (string) ($row['student_timezone'] ?? '')),
                array('Academy', $academyZone),
            )
        ) . '</td>';
        if ($withLapsed) echo '<td data-label="Lapsed" class="dzn-academy-num">' . self::lapsed((string) ($row['ends_at_utc'] ?? '')) . '</td>';
        echo '<td data-label="Action" class="dzn-academy-action-cell">' . ($withActions ? ($completed ? self::completedActions($row, $completion, $canOverride) : self::introActions($row, $academyZone, $canCancel, $canOverride)) : '<span class="dzn-academy-muted" aria-label="No action available">—</span>') . '</td>';
        echo '</tr>';
    }

    /** Whole days since the introduction ended; -1 while it is still ahead. */
    private static function lapsedDays(string $endsUtc): int {
        if ($endsUtc === '') return -1;
        try {
            $ends = new \DateTimeImmutable($endsUtc, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return -1;
        }
        $seconds = time() - $ends->getTimestamp();
        return $seconds < 0 ? -1 : (int) floor($seconds / 86400);
    }

    /** Whole days since the introduction ended. Empty while it is still ahead. */
    private static function lapsed(string $endsUtc): string {
        $days = self::lapsedDays($endsUtc);
        if ($days < 0) return '<span class="dzn-academy-muted">—</span>';
        if ($days === 0) return '<span class="dzn-academy-lapsed">Today</span>';
        return '<span class="dzn-academy-lapsed">' . esc_html((string) $days) . ' d</span>';
    }

    /**
     * A Student or Teacher name as a link into its own workspace.
     *
     * The destination is the reviewed workspace page each record already owns; an
     * unknown id keeps the name as plain text rather than linking to a list.
     */
    private static function recordName(string $page, int $id, string $name, string $fallback): string {
        $label = esc_html($name !== '' ? $name : $fallback);
        if ($id < 1) return '<strong>' . $label . '</strong>';
        $url = admin_url('admin.php?page=' . $page . '&id=' . $id);
        return '<strong><a class="dzn-academy-link" href="' . esc_url($url) . '">' . $label . '</a></strong>';
    }

    /**
     * The completed-introduction commands: open the enrolment and the payment link,
     * re-send that link, close the continuation, or compose the WhatsApp message.
     *
     * @param array<string,mixed> $row
     * @param array{start?:bool,resend?:bool,decline?:bool} $completion
     */
    private static function completedActions(array $row, array $completion, bool $canRebook = false): string {
        $requestId = (int) ($row['request_id'] ?? 0);
        if ($requestId < 1) return '<span class="dzn-academy-muted">Unavailable</span>';
        $student = (string) ($row['student_name'] ?? 'this Student');
        $html = '';
        if (!empty($completion['start'])) {
            $html .= '<button type="button" class="button button-small button-primary" data-dzn-academy-open="enrol"'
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
            $html .= '<button type="submit" class="button button-small" aria-label="' . esc_attr('Resend the payment link to ' . $student) . '">Resend link</button>';
            $html .= '</form>';
        }
        if (!empty($completion['message'])) {
            $html .= '<button type="button" class="button button-small" data-dzn-academy-open="whatsapp"'
            . ' data-student="' . esc_attr($student) . '"'
            . ' data-teacher="' . esc_attr((string) ($row['teacher_name'] ?? '')) . '"'
            . ' data-course="' . esc_attr((string) ($row['course_name'] ?? '') !== '' ? (string) $row['course_name'] : (string) ($row['instrument_name'] ?? '')) . '"'
            . ' data-phone="' . esc_attr((string) ($row['student_mobile'] ?? '')) . '"'
            . ' data-portal="' . esc_attr(home_url('/student-portal/')) . '"'
            . ' aria-label="' . esc_attr('Compose the WhatsApp message for ' . $student) . '">WhatsApp message</button>';
        }
        if ($canRebook) {
            $html .= '<button type="button" class="button button-small" data-dzn-academy-open="rebook"'
                . ' data-request-id="' . esc_attr((string) $requestId) . '"'
                . ' data-confirmation-id="' . esc_attr((string) (int) ($row['confirmation_id'] ?? 0)) . '"'
                . ' data-confirmation-version="' . esc_attr((string) (int) ($row['confirmation_version'] ?? 0)) . '"'
                . ' data-teacher-id="' . esc_attr((string) (int) ($row['teacher_id'] ?? 0)) . '"'
                . ' data-student="' . esc_attr($student) . '"'
                . ' aria-label="' . esc_attr('Rebook the introduction for ' . $student) . '">Rebook</button>';
        }
        if (!empty($completion['decline'])) {
            $html .= '<button type="button" class="button button-small dzn-academy-button--danger" data-dzn-academy-open="decline"'
                . ' data-request-id="' . esc_attr((string) $requestId) . '"'
                . ' data-student="' . esc_attr($student) . '"'
                . ' aria-label="' . esc_attr('Mark the introduction for ' . $student . ' as not converted') . '">Not converted</button>';
        }
        return '<div class="dzn-academy-actions">' . $html . '</div>';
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
    private static function introActions(array $row, string $academyZone, bool $canCancel, bool $canOverride): string {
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
            $html .= '<button type="button" class="button button-small" data-dzn-academy-open="reschedule"'
                . ' data-request-id="' . esc_attr((string) $requestId) . '"'
                . ' data-confirmation-id="' . esc_attr((string) $confirmationId) . '"'
                . ' data-confirmation-version="' . esc_attr((string) $version) . '"'
                . ' data-student="' . esc_attr($student) . '"'
                . ' data-start-utc="' . esc_attr((string) ($row['starts_at_utc'] ?? '')) . '"'
                . ' data-default-zone="' . esc_attr($academyZone) . '"'
                . ' aria-label="' . esc_attr('Reschedule introduction for ' . $student) . '">Reschedule</button>';
            $html .= '<button type="button" class="button button-small" data-dzn-academy-open="allocate"'
                . ' data-request-id="' . esc_attr((string) $requestId) . '"'
                . ' data-confirmation-id="' . esc_attr((string) $confirmationId) . '"'
                . ' data-confirmation-version="' . esc_attr((string) $version) . '"'
                . ' data-teacher-id="' . esc_attr((string) (int) ($row['teacher_id'] ?? 0)) . '"'
                . ' data-student="' . esc_attr($student) . '"'
                . ' aria-label="' . esc_attr('Allocate a Teacher for ' . $student) . '">Allocate</button>';
            $html .= '<button type="button" class="button button-small" data-dzn-academy-open="rebook"'
                . ' data-request-id="' . esc_attr((string) $requestId) . '"'
                . ' data-confirmation-id="' . esc_attr((string) $confirmationId) . '"'
                . ' data-confirmation-version="' . esc_attr((string) $version) . '"'
                . ' data-teacher-id="' . esc_attr((string) (int) ($row['teacher_id'] ?? 0)) . '"'
                . ' data-student="' . esc_attr($student) . '"'
                . ' aria-label="' . esc_attr('Rebook introduction for ' . $student) . '">Rebook</button>';
        }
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
    private static function modals(string $academyZone, array $teachers, array $zones, bool $canCancel, bool $canOverride, array $students = array(), array $courses = array(), array $completion = array()): void {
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
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary">Create introduction</button></div>';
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
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary">Reschedule</button></div>';
            echo '</form></dialog>';

            echo '<dialog id="dzn-academy-allocate" class="dzn-academy-dialog" aria-labelledby="dzn-academy-allocate-title">';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-allocate-title">Allocate a Teacher</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Choose the Teacher who will deliver this introduction.</p>';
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
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary">Allocate</button></div>';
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
            echo '<p class="dzn-academy-dialog__hint">Submitting cancels this introduction, closes any unpaid payment link and archives that plan, then creates the replacement through the normal booking path with its own confirmation, Student notice and payment link. An introduction whose plan already holds money is refused rather than rebooked.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary">Rebook</button></div>';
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
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary">Start enrolment</button></div>';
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

        if (!empty($completion['message'])) {
            echo '<dialog id="dzn-academy-whatsapp" class="dzn-academy-dialog dzn-academy-dialog--wide" aria-labelledby="dzn-academy-whatsapp-title">';
            echo '<div class="dzn-academy-dialog__form">';
            echo '<h2 id="dzn-academy-whatsapp-title">WhatsApp message</h2>';
            echo '<p class="dzn-academy-dialog__target" data-dzn-academy-target>Compose the standard continuation message.</p>';
            echo '<p class="dzn-academy-dialog__hint" data-dzn-academy-whatsapp-target></p>';
            echo '<label class="dzn-academy-field"><span>Message</span><textarea rows="12" readonly data-dzn-academy-message-text></textarea></label>';
            echo '<p class="dzn-academy-dialog__hint">This composes text only. Nothing is sent from here: the message opens in WhatsApp so you can check it and send it from your own account.</p>';
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button>';
            echo '<button type="button" class="button" data-dzn-academy-copy>Copy message</button>';
            echo '<a class="button button-primary" data-dzn-academy-whatsapp-link href="#" target="_blank" rel="noopener noreferrer">Open WhatsApp</a></div>';
            echo '</div></dialog>';
            echo '<template id="dzn-academy-whatsapp-template"><pre>' . esc_html(self::WHATSAPP_TEMPLATE) . '</pre></template>';
        }
    }

    /**
     * The in-page dialogs for one class inside an enrolment.
     *
     * @param list<string> $zones
     * @param array{absent?:bool,cancel?:bool,reschedule?:bool} $actions
     */
    private static function classModals(string $academyZone, array $zones, array $actions): void {
        $now = new \DateTimeImmutable('now', new \DateTimeZone($academyZone));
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
            echo '<div class="dzn-academy-dialog__actions"><button type="button" class="button" data-dzn-academy-close>Close</button><button type="submit" class="button button-primary">Change time</button></div>';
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
    private static function timezoneList(array $zones): string {
        $html = '<datalist id="dzn-academy-timezones">';
        foreach ($zones as $zone) $html .= '<option value="' . esc_attr($zone) . '"></option>';
        return $html . '</datalist>';
    }

    /**
     * @param list<array<string,mixed>> $booked
     * @return list<string>
     */
    private static function timezones(array $booked, string $academyZone): array {
        $zones = array($academyZone, 'UTC', 'Asia/Tehran', 'Europe/London', 'Europe/Berlin', 'America/New_York', 'America/Los_Angeles', 'Asia/Dubai', 'Asia/Istanbul', 'Australia/Sydney');
        foreach ($booked as $row) {
            foreach (array((string) ($row['teacher_timezone'] ?? ''), (string) ($row['student_timezone'] ?? '')) as $zone) {
                $zone = trim($zone);
                if ($zone !== '') $zones[] = $zone;
            }
        }
        return array_values(array_unique($zones));
    }

    /** @param list<array<string,mixed>> $rows */
    private static function enrolmentSection(array $rows, string $academyZone, array $classActions = array(), array $sort = array()): void {
        echo '<section class="dzn-academy-section" aria-labelledby="dzn-academy-enrolments-title">';
        echo '<div class="dzn-academy-section__head"><div><h2 id="dzn-academy-enrolments-title">Enrolments <span class="dzn-academy-count">' . esc_html((string) count($rows)) . '</span></h2><p>Paid and running enrolments with their current Term. Open an enrolment to see every class, its status and the actions for it. A payment pending introduction stays in Completed introductions; once payment activates the Term, it appears here and nowhere else.</p></div></div>';
        if (!$rows) {
            echo '<p class="dzn-academy-empty">No running enrolments.</p></section>';
            return;
        }
        echo '<div class="dzn-academy-tablewrap" role="region" aria-label="Enrolments" tabindex="0"><table class="dzn-academy-table dzn-academy-table--enrolments">';
        echo '<caption class="screen-reader-text">Running enrolments with their current Term, progress and next class. Use the column headers to sort.</caption>';
        echo '<thead><tr>';
        echo self::sortHead('student', 'Student', $sort);
        echo self::sortHead('instrument', 'Instrument', $sort);
        echo self::sortHead('teacher', 'Teacher', $sort);
        echo self::sortHead('next', 'Next class', $sort);
        echo self::sortHead('term', 'Term', $sort);
        echo self::sortHead('term_no', 'Term no.', $sort);
        echo self::sortHead('class', 'Class', $sort);
        echo '<th scope="col">Replacement</th><th scope="col"><span class="screen-reader-text">Actions</span></th>';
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
        echo '<td data-label="Student">' . self::recordName('dzn-student', (int) ($row['student_id'] ?? 0), (string) ($row['student_name'] ?? ''), 'Student');
        if ((string) ($row['student_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['student_reference']) . '</span>';
        echo '</td>';
        echo '<td data-label="Instrument"><strong>' . esc_html((string) ($row['instrument_name'] ?? 'Instrument')) . '</strong>';
        if ((string) ($row['instrument_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['instrument_reference']) . '</span>';
        echo '</td>';
        echo '<td data-label="Teacher">' . self::recordName('dzn-teachers-menu', (int) ($row['teacher_id'] ?? 0), (string) ($row['teacher_name'] ?? ''), 'Teacher');
        if ($teacherReference !== '') echo '<span class="dzn-academy-sub">' . esc_html($teacherReference) . '</span>';
        echo '</td>';
        echo '<td data-label="Next class">' . self::clocks(
            (string) ($row['next_class_utc'] ?? ''),
            array(
                array('Teacher', (string) ($row['teacher_timezone'] ?? '')),
                array('Student', (string) ($row['student_timezone'] ?? '')),
                array('Academy', $academyZone),
            )
        ) . '</td>';
        echo '<td data-label="Term">';
        if ($termId > 0) {
            $label = (string) ($row['term_reference'] ?? '');
            echo '<strong>' . esc_html($label !== '' ? $label : 'Term') . '</strong><span class="dzn-academy-sub">#' . esc_html((string) $termId) . '</span>';
        } else {
            echo '<span class="dzn-academy-muted">No Term yet</span>';
        }
        echo '</td>';
        echo '<td data-label="Term number" class="dzn-academy-num">' . ((int) ($row['term_sequence'] ?? 0) > 0 ? esc_html((string) (int) $row['term_sequence']) : '<span class="dzn-academy-muted">—</span>') . '</td>';
        echo '<td data-label="Class" class="dzn-academy-num">' . esc_html((string) (int) ($row['class_completed'] ?? 0) . ' / ' . (string) (int) ($row['class_total'] ?? 0)) . '</td>';
        echo '<td data-label="Replacement" class="dzn-academy-num">' . esc_html((string) (int) ($row['replacement_used'] ?? 0) . ' / ' . (string) (int) ($row['replacement_total'] ?? 0)) . '</td>';
        $enrolmentId = (int) ($row['enrolment_id'] ?? 0);
        $classes = (array) ($row['classes'] ?? array());
        $panelId = 'dzn-academy-classes-' . $enrolmentId;
        echo '<td data-label="Action" class="dzn-academy-action-cell">';
        if ($classes) {
            echo '<button type="button" class="button button-small" data-dzn-academy-toggle="' . esc_attr($panelId) . '" aria-expanded="false" aria-controls="' . esc_attr($panelId) . '">Classes <span class="dzn-academy-count">' . esc_html((string) count($classes)) . '</span></button>';
        } else {
            echo '<span class="dzn-academy-muted">No classes yet</span>';
        }
        echo '</td>';
        echo '</tr>';
        echo '<tr class="dzn-academy-classes-row" id="' . esc_attr($panelId) . '" hidden><td colspan="9">';
        self::classList($classes, $academyZone, $classActions);
        echo '</td></tr>';
    }

    /**
     * The classes of one enrolment, earliest first, with status and per-class actions.
     *
     * @param list<array<string,mixed>> $classes
     * @param array{absent?:bool,cancel?:bool,reschedule?:bool} $actions
     */
    private static function classList(array $classes, string $academyZone, array $actions): void {
        if (!$classes) {
            echo '<p class="dzn-academy-empty">This enrolment has no classes yet.</p>';
            return;
        }
        echo '<div class="dzn-academy-classes"><table class="dzn-academy-class-table">';
        echo '<caption class="screen-reader-text">Every class in this enrolment, earliest first.</caption>';
        echo '<thead><tr><th scope="col">#</th><th scope="col">Class time</th><th scope="col">Status</th><th scope="col"><span class="screen-reader-text">Actions</span></th></tr></thead><tbody>';
        foreach ($classes as $class) self::classRow($class, $academyZone, $actions);
        echo '</tbody></table></div>';
    }

    /**
     * @param array<string,mixed> $class
     * @param array{absent?:bool,cancel?:bool,reschedule?:bool} $actions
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

        echo '<tr>';
        echo '<td data-label="#" class="dzn-academy-num">' . ($sequence > 0 ? esc_html((string) $sequence) : '<span class="dzn-academy-muted">—</span>') . '</td>';
        echo '<td data-label="Class time">' . self::clocks((string) ($class['starts_at_utc'] ?? ''), array(array('Academy', $academyZone))) . '</td>';
        echo '<td data-label="Status"><span class="dzn-academy-badge dzn-academy-badge--' . esc_attr($statusKey) . '">' . esc_html($statusLabel) . '</span></td>';
        $actions_html = '';
        if (!empty($actions['absent']) && !empty($class['can_absent'])) {
            $actions_html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-action">';
            $actions_html .= '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
            $actions_html .= '<input type="hidden" name="operation" value="class_absent">';
            $actions_html .= '<input type="hidden" name="class_id" value="' . esc_attr((string) $id) . '">';
            $actions_html .= '<input type="hidden" name="lesson_state" value="' . esc_attr($state) . '">';
            $actions_html .= wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
            $actions_html .= '<button type="submit" class="button button-small" aria-label="' . esc_attr('Mark ' . $label . ' absent for the Student') . '">Absent</button>';
            $actions_html .= '</form>';
        }
        if (!empty($actions['cancel']) && !empty($class['can_cancel'])) {
            $actions_html .= '<button type="button" class="button button-small dzn-academy-button--danger" data-dzn-academy-open="class-cancel"'
                . ' data-class-id="' . esc_attr((string) $id) . '"'
                . ' data-schedule-version-id="' . esc_attr((string) $versionId) . '"'
                . ' data-class-label="' . esc_attr($label) . '"'
                . ' aria-label="' . esc_attr('Cancel ' . $label) . '">Cancel</button>';
        }
        if (!empty($actions['reschedule']) && !empty($class['can_reschedule'])) {
            $actions_html .= '<button type="button" class="button button-small" data-dzn-academy-open="class-reschedule"'
                . ' data-class-id="' . esc_attr((string) $id) . '"'
                . ' data-schedule-version-id="' . esc_attr((string) $versionId) . '"'
                . ' data-assignment-id="' . esc_attr((string) $assignmentId) . '"'
                . ' data-start-utc="' . esc_attr((string) ($class['starts_at_utc'] ?? '')) . '"'
                . ' data-default-zone="' . esc_attr($academyZone) . '"'
                . ' data-class-label="' . esc_attr($label) . '"'
                . ' aria-label="' . esc_attr('Change the date and time of ' . $label) . '">Change time</button>';
        }

        echo '<tr>';
        echo '<td data-label="#" class="dzn-academy-num">' . ($sequence > 0 ? esc_html((string) $sequence) : '<span class="dzn-academy-muted">—</span>') . '</td>';
        echo '<td data-label="Class time">' . self::clocks((string) ($class['starts_at_utc'] ?? ''), array(array('Academy', $academyZone))) . '</td>';
        echo '<td data-label="Status"><span class="dzn-academy-badge dzn-academy-badge--' . esc_attr($statusKey) . '">' . esc_html($statusLabel) . '</span></td>';
        echo '<td data-label="Action" class="dzn-academy-action-cell">' . ($actions_html !== '' ? '<div class="dzn-academy-actions">' . $actions_html . '</div>' : '<span class="dzn-academy-muted" aria-label="No action available">—</span>') . '</td>';
        echo '</tr>';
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
