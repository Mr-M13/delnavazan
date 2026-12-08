<?php
namespace Delnavazan\Platform\Admin\View;

use Delnavazan\Platform\Admin\Controller\AcademyTabController;
use Delnavazan\Platform\Core\Application\AcademyClock;

/**
 * Presentation for the Academy tab.
 *
 * This is a new, single-page ledger. It does not borrow the layout of the Enrolment
 * desk or the Overview: one shared table shape carries the three introduction
 * sections, and a second shape carries running enrolments.
 */
final class AcademyTabView {
    /**
     * @param array<string,mixed>|null $intros null when the actor may not read introductions
     * @param list<array<string,mixed>>|null $enrolments null when the actor may not read enrolments
     * @param array{message:string,error:bool}|null $notice
     */
    public static function render(?array $intros, ?array $enrolments, ?array $notice = null): void {
        $academyZone = AcademyClock::identifier();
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

        if ($intros !== null) {
            $counts = (array) ($intros['counts'] ?? array());
            self::introSection(
                'booked',
                'Booked introductions',
                'Scheduled introductions, newest first. Each row shows the Teacher, the Student and the Academy clock.',
                (array) ($intros['booked'] ?? array()),
                (int) ($counts['booked'] ?? 0),
                $academyZone
            );
            self::introSection(
                'completed',
                'Completed introductions',
                'The introduction is delivered and the continuation still needs a payment or activation decision.',
                (array) ($intros['completed'] ?? array()),
                (int) ($counts['completed'] ?? 0),
                $academyZone
            );
            self::pastSection((array) ($intros['past'] ?? array()), (int) ($counts['past'] ?? 0), $academyZone);
        }

        if ($enrolments !== null) {
            self::enrolmentSection($enrolments, $academyZone);
        }

        echo '</div>';
    }

    /** @param list<array<string,mixed>> $rows */
    private static function introSection(string $key, string $title, string $lede, array $rows, int $count, string $academyZone): void {
        echo '<section class="dzn-academy-section" aria-labelledby="dzn-academy-' . esc_attr($key) . '-title">';
        echo '<div class="dzn-academy-section__head"><div><h2 id="dzn-academy-' . esc_attr($key) . '-title">' . esc_html($title) . ' <span class="dzn-academy-count">' . esc_html((string) $count) . '</span></h2><p>' . esc_html($lede) . '</p></div></div>';
        if (!$rows) {
            echo '<p class="dzn-academy-empty">' . esc_html($count === 0 ? 'No introductions in this section.' : 'This section could not be displayed.') . '</p></section>';
            return;
        }
        echo '<div class="dzn-academy-tablewrap" role="region" aria-label="' . esc_attr($title) . '" tabindex="0"><table class="dzn-academy-table">';
        echo '<caption class="screen-reader-text">' . esc_html($title) . ', newest first.</caption>';
        self::introHead();
        echo '<tbody>';
        foreach ($rows as $row) self::introRow($row, $academyZone);
        echo '</tbody></table></div></section>';
    }

    /** @param list<array<string,mixed>> $rows */
    private static function pastSection(array $rows, int $count, string $academyZone): void {
        echo '<details class="dzn-academy-section dzn-academy-past">';
        echo '<summary><span><strong>Past introductions</strong> <span class="dzn-academy-count">' . esc_html((string) $count) . '</span></span><span class="dzn-academy-past__hint">Collapsed · introductions that did not convert</span></summary>';
        echo '<div class="dzn-academy-past__body"><p class="dzn-academy-section__lede">No-shows, cancellations, outcomes still to record and delivered introductions whose continuation has closed.</p>';
        if (!$rows) {
            echo '<p class="dzn-academy-empty">No past introductions.</p></div></details>';
            return;
        }
        echo '<div class="dzn-academy-tablewrap" role="region" aria-label="Past introductions" tabindex="0"><table class="dzn-academy-table">';
        echo '<caption class="screen-reader-text">Past introductions, newest first.</caption>';
        self::introHead();
        echo '<tbody>';
        foreach ($rows as $row) self::introRow($row, $academyZone);
        echo '</tbody></table></div></div></details>';
    }

    private static function introHead(): void {
        echo '<thead><tr>';
        echo '<th scope="col">Student</th><th scope="col">Instrument</th><th scope="col">Teacher</th>';
        echo '<th scope="col">Booked time</th><th scope="col">Stage</th><th scope="col"><span class="screen-reader-text">Actions</span></th>';
        echo '</tr></thead>';
    }

    /** @param array<string,mixed> $row */
    private static function introRow(array $row, string $academyZone): void {
        $studentReference = (string) ($row['student_reference'] ?? '');
        if ($studentReference === '') $studentReference = (string) ($row['request_reference'] ?? '');
        $teacherReference = (string) ($row['teacher_reference'] ?? '');
        if ($teacherReference === '' && (int) ($row['teacher_id'] ?? 0) > 0) $teacherReference = '#' . (int) $row['teacher_id'];
        $stage = (array) ($row['stage'] ?? array('key' => 'closed', 'label' => 'Closed'));

        echo '<tr>';
        echo '<td data-label="Student"><strong>' . esc_html((string) ($row['student_name'] ?? 'Student')) . '</strong>';
        if ($studentReference !== '') echo '<span class="dzn-academy-sub">' . esc_html($studentReference) . '</span>';
        echo '</td>';
        echo '<td data-label="Instrument"><strong>' . esc_html((string) ($row['instrument_name'] ?? 'Instrument')) . '</strong>';
        if ((string) ($row['instrument_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['instrument_reference']) . '</span>';
        echo '</td>';
        echo '<td data-label="Teacher"><strong>' . esc_html((string) ($row['teacher_name'] ?? 'Teacher')) . '</strong>';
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
        echo '<td data-label="Stage"><span class="dzn-academy-badge dzn-academy-badge--' . esc_attr((string) ($stage['key'] ?? 'closed')) . '">' . esc_html((string) ($stage['label'] ?? 'Closed')) . '</span></td>';
        echo '<td data-label="Action" class="dzn-academy-action-cell">' . self::introAction($row) . '</td>';
        echo '</tr>';
    }

    /** @param list<array<string,mixed>> $rows */
    private static function enrolmentSection(array $rows, string $academyZone): void {
        echo '<section class="dzn-academy-section" aria-labelledby="dzn-academy-enrolments-title">';
        echo '<div class="dzn-academy-section__head"><div><h2 id="dzn-academy-enrolments-title">Enrolments <span class="dzn-academy-count">' . esc_html((string) count($rows)) . '</span></h2><p>Running enrolments and their current Term. A converted introduction appears here and nowhere else.</p></div></div>';
        if (!$rows) {
            echo '<p class="dzn-academy-empty">No running enrolments.</p></section>';
            return;
        }
        echo '<div class="dzn-academy-tablewrap" role="region" aria-label="Enrolments" tabindex="0"><table class="dzn-academy-table dzn-academy-table--enrolments">';
        echo '<caption class="screen-reader-text">Running enrolments with their current Term, progress and next class.</caption>';
        echo '<thead><tr><th scope="col">Student</th><th scope="col">Instrument</th><th scope="col">Teacher</th><th scope="col">Next class</th><th scope="col">Term</th><th scope="col">Term no.</th><th scope="col">Class</th><th scope="col">Replacement</th><th scope="col"><span class="screen-reader-text">Actions</span></th></tr></thead><tbody>';
        foreach ($rows as $row) self::enrolmentRow($row, $academyZone);
        echo '</tbody></table></div></section>';
    }

    /** @param array<string,mixed> $row */
    private static function enrolmentRow(array $row, string $academyZone): void {
        $teacherReference = (string) ($row['teacher_reference'] ?? '');
        if ($teacherReference === '' && (int) ($row['teacher_id'] ?? 0) > 0) $teacherReference = '#' . (int) $row['teacher_id'];
        $termId = (int) ($row['term_id'] ?? 0);

        echo '<tr>';
        echo '<td data-label="Student"><strong>' . esc_html((string) ($row['student_name'] ?? 'Student')) . '</strong>';
        if ((string) ($row['student_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['student_reference']) . '</span>';
        echo '</td>';
        echo '<td data-label="Instrument"><strong>' . esc_html((string) ($row['instrument_name'] ?? 'Instrument')) . '</strong>';
        if ((string) ($row['instrument_reference'] ?? '') !== '') echo '<span class="dzn-academy-sub">' . esc_html((string) $row['instrument_reference']) . '</span>';
        echo '</td>';
        echo '<td data-label="Teacher"><strong>' . esc_html((string) ($row['teacher_name'] ?? 'Teacher')) . '</strong>';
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
        echo '<td data-label="Action" class="dzn-academy-action-cell">' . self::enrolmentAction($row) . '</td>';
        echo '</tr>';
    }

    /** @param array<string,mixed> $row */
    private static function introAction(array $row): string {
        return self::actionForm('intro', 'request_id', (int) ($row['request_id'] ?? 0), 'Open', (string) ($row['student_name'] ?? 'introduction'));
    }

    /** @param array<string,mixed> $row */
    private static function enrolmentAction(array $row): string {
        return self::actionForm('enrolment', 'enrolment_id', (int) ($row['enrolment_id'] ?? 0), 'Open', (string) ($row['student_name'] ?? 'enrolment'));
    }

    private static function actionForm(string $kind, string $idName, int $id, string $label, string $recordName): string {
        if ($id < 1) return '<span class="dzn-academy-muted">Unavailable</span>';
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-academy-action">';
        $html .= '<input type="hidden" name="action" value="' . esc_attr(AcademyTabController::ACTION) . '">';
        $html .= '<input type="hidden" name="operation" value="open">';
        $html .= '<input type="hidden" name="kind" value="' . esc_attr($kind) . '">';
        $html .= '<input type="hidden" name="' . esc_attr($idName) . '" value="' . esc_attr((string) $id) . '">';
        $html .= wp_nonce_field(AcademyTabController::ACTION, '_wpnonce', true, false);
        $html .= '<button type="submit" class="button button-small" aria-label="' . esc_attr($label . ' ' . $recordName) . '">' . esc_html($label) . '</button>';
        return $html . '</form>';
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
