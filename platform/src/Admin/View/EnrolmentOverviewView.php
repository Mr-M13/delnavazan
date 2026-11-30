<?php
namespace Delnavazan\Platform\Admin\View;

use Delnavazan\Platform\Admin\Controller\EnrolmentWorkspaceController;
use Delnavazan\Platform\Core\Application\CoreReadService;
use Delnavazan\Platform\Core\Application\InstrumentCoverageClockAnalyzer;

/**
 * Read-only Enrolment overview panels shared by the landing surface and the records.
 *
 * The Enrolment desk owns the day-to-day page: the at-a-glance snapshot at the top, the
 * public offer and the class finder, the last two collapsed so the queue stays the first
 * thing an operator reads. A per-request or per-class record never repeats these panels;
 * it links back here instead.
 */
final class EnrolmentOverviewView {
    /**
     * Intro and Term counters for the last N days.
     *
     * @param array<string,mixed> $snapshot
     */
    public static function snapshot(array $snapshot, bool $showIntros = true): void {
        $days = (int) ($snapshot['period']['days'] ?? 90);
        echo '<section class="dzn-enrolment-snapshot" aria-labelledby="dzn-snapshot-title"><div class="dzn-enrolment-snapshot__head"><div><p class="dzn-eyebrow">Overview snapshot</p><h2 id="dzn-snapshot-title">Enrolment at a glance</h2><p>Intro counts cover the last ' . esc_html((string) $days) . ' days; Term counts are current records.</p></div></div>';
        if ($showIntros) {
            echo '<div class="dzn-enrolment-snapshot__group"><h3>Introductory lessons</h3><div class="dzn-enrolment-snapshot__grid">';
            self::stat('Intros', (int) $snapshot['intros_total'], 'Requests in period', 'neutral');
            $newRequests = (int) ($snapshot['intros_new'] ?? 0);
            $newAging = (int) ($snapshot['intros_new_aging'] ?? 0);
            $newUrgent = (int) ($snapshot['intros_new_urgent'] ?? 0);
            $newTone = $newUrgent > 0 ? 'danger' : ($newAging > 0 ? 'warn' : 'ok');
            $newNote = $newRequests < 1
                ? 'No request awaiting first coordination'
                : ($newUrgent > 0
                    ? number_format_i18n($newUrgent) . ' urgent · awaiting first coordination'
                    : ($newAging > 0
                        ? number_format_i18n($newAging) . ' waiting over 24h'
                        : 'Received and awaiting first coordination'));
            self::stat('New requests', $newRequests, $newNote, $newTone);
            self::stat('Scheduled', (int) $snapshot['intros_scheduled'], 'Upcoming confirmed intros', 'ok');
            self::stat('Completed', (int) $snapshot['intros_completed'], 'Outcome recorded', 'ok');
            self::stat('Converted', (int) $snapshot['intros_converted'], 'Enrolment activated', 'ok');
            self::stat('Awaiting decision or payment', (int) $snapshot['intros_awaiting'], 'Follow-up still open', 'warn');
            self::stat('Completed, elapsed', (int) $snapshot['intros_elapsed'], 'Intro time passed; no outcome', 'danger');
            echo '</div></div>';
        }
        echo '<div class="dzn-enrolment-snapshot__group"><h3>Terms</h3><div class="dzn-enrolment-snapshot__grid">';
        self::stat('Active terms', (int) $snapshot['terms_active'], 'Current or authorised', 'ok');
        self::stat('Renewed terms', (int) $snapshot['terms_renewed'], 'Term 2 or later', 'neutral');
        self::stat('Almost ending', (int) $snapshot['terms_ending'], 'Two classes or 14 days left', 'warn');
        echo '</div></div>';
        echo '<p class="dzn-enrolment-snapshot__note"><strong>Manual work lives here:</strong> retry a failed Google Meet, allocate or change a Teacher, record attendance or a class outcome, review Teacher notes and follow up onboarding from the same class record.</p></section>';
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
                echo '<input type="hidden" name="action" value="' . esc_attr(EnrolmentWorkspaceController::ACTION) . '"><input type="hidden" name="operation" value="update_instrument"><input type="hidden" name="instrument_id" value="' . (int) $row->id . '">';
                echo '<label>Persian name<input name="name_fa" required value="' . esc_attr((string) $row->name_fa) . '"></label><label>English name<input name="name_en" required value="' . esc_attr((string) $row->name_en) . '"></label>';
                echo '<label>Public offer<select name="status"><option value="active"' . selected($status, 'active', false) . '>Active</option><option value="inactive"' . selected($status, 'inactive', false) . '>Inactive</option></select></label>';
                echo '<button class="button">Save instrument</button></form>';
            }
            echo '</details>';
        }
        echo '</div></section>';
    }

    /**
     * One class anywhere on its timeline, behind one collapsible panel with its own filters.
     *
     * The retired queue could only show the open records or the closed ones, so finding a class
     * meant already knowing which half held it. A window answers the question directly, and the
     * live queue above is never pushed down by the result.
     *
     * @param array<string,mixed> $filters q, span, from, to, order.
     * @param array<string,mixed> $result EnrolmentDeskReadService::classFinder().
     */
    public static function classFinder(array $filters, array $result, string $pageSlug, string $resetUrl): void {
        $query = trim((string) ($filters['q'] ?? ''));
        $span = (string) ($filters['span'] ?? '');
        $from = (string) ($filters['from'] ?? '');
        $to = (string) ($filters['to'] ?? '');
        $order = (string) ($filters['order'] ?? '');
        $open = $query !== '' || $span !== '' || $from !== '' || $to !== '' || $order !== '';
        echo '<details class="dzn-history dzn-enrolment__section" data-dzn-history' . ($open ? ' open' : '') . '><summary><span><strong>Class finder</strong><br><small>One class anywhere on its timeline — past, today or future — with its Student, Teacher, Term and attendance evidence.</small></span><span class="dzn-count-chip">' . esc_html(number_format_i18n((int) ($result['total'] ?? 0))) . '</span></summary><div class="dzn-history__body">';
        echo '<form method="get" class="dzn-enrolment__filter-form"><input type="hidden" name="page" value="' . esc_attr($pageSlug) . '">';
        echo '<label class="dzn-enrolment__search"><span>Search classes</span><input type="search" name="class_q" value="' . esc_attr($query) . '" placeholder="Student, Teacher, instrument, term or reference"></label>';
        echo '<label><span>When</span><select name="class_span">';
        foreach (array('' => 'Any time', 'past' => 'Past', 'today' => 'Today', 'upcoming' => 'Upcoming', 'range' => 'Date range') as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($span, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label>';
        echo '<label><span>From</span><input type="date" name="class_from" value="' . esc_attr($from) . '"></label>';
        echo '<label><span>To</span><input type="date" name="class_to" value="' . esc_attr($to) . '"></label>';
        echo '<label><span>Order</span><select name="class_order">';
        foreach (array('' => 'By window', 'asc' => 'Oldest first', 'desc' => 'Newest first') as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($order, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label>';
        echo '<button class="button">Find classes</button> <a class="button" href="' . esc_url($resetUrl) . '">Reset</a></form>';
        if (empty($result['rows'])) {
            echo '<p>No class matches these filters.</p>';
        } else {
            self::classTable((array) $result['rows']);
            self::pagination($pageSlug, $filters, $result);
        }
        echo '</div></details>';
    }

    /**
     * A found class is read as evidence, not worked as a queue: no retry button and no offer
     * countdown. The one action opens Class admin, which owns every class command.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    private static function classTable(array $rows): void {
        echo '<div class="dzn-table-scroll"><table class="widefat striped dzn-unified-table"><thead><tr><th>Date and time</th><th>Student</th><th>Teacher</th><th>Instrument</th><th>Term</th><th>Status</th><th><span class="screen-reader-text">Class admin</span></th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $live = in_array((string) ($row['bucket'] ?? ''), array('today', 'upcoming'), true);
            $classes = array('dzn-unified-row', 'dzn-unified-row--' . (string) ($row['kind'] ?? ''), $live ? 'is-live' : 'is-history');
            echo '<tr class="' . esc_attr(implode(' ', $classes)) . '">';
            echo '<td><strong>' . esc_html((string) ($row['date_label'] ?? '')) . '</strong><br><small>' . esc_html((string) ($row['reference'] ?? '')) . '</small><br><span class="dzn-type-chip">' . esc_html((string) ($row['type_label'] ?? '')) . '</span></td>';
            echo '<td>' . esc_html((string) ($row['student_name'] ?? '')) . '</td><td>' . esc_html((string) ($row['teacher_name'] ?? '')) . '</td>';
            echo '<td>' . esc_html((string) ($row['instrument'] ?? '')) . '<br><small>' . esc_html((string) ($row['course_name'] ?? '')) . '</small></td>';
            echo '<td>' . esc_html((string) (($row['term_reference'] ?? '') ?: '—')) . (!empty($row['term_progress']) ? '<br><small>' . esc_html((string) $row['term_progress']) . '</small>' : '') . '</td>';
            echo '<td><span class="dzn-badge dzn-badge--soft">' . esc_html((string) ($row['status_label'] ?? $row['state_label'] ?? '')) . '</span><br><small>' . esc_html((string) ($row['attendance_label'] ?? '')) . '</small></td>';
            echo '<td><a class="button button-small" data-dzn-class-admin data-dzn-class-admin-label="' . esc_attr((string) ($row['student_name'] ?? '') . ' · ' . (string) ($row['reference'] ?? '')) . '" href="' . esc_url((string) ($row['url'] ?? '')) . '">Open Class admin</a></td></tr>';
        }
        echo '</tbody></table></div>';
    }

    /**
     * @param array<string,mixed> $filters
     * @param array<string,mixed> $result
     */
    private static function pagination(string $pageSlug, array $filters, array $result): void {
        if ((int) ($result['pages'] ?? 1) <= 1) return;
        $args = array('page' => $pageSlug);
        foreach (array('q', 'span', 'from', 'to', 'order') as $key) {
            $value = (string) ($filters[$key] ?? '');
            if ($value !== '') $args['class_' . $key] = $value;
        }
        echo '<nav class="tablenav dzn-pagination" aria-label="Class finder pages"><span>Page ' . esc_html((string) $result['page']) . ' of ' . esc_html((string) $result['pages']) . ' · ' . esc_html(number_format_i18n((int) $result['total'])) . ' classes</span> ';
        if ((int) $result['page'] > 1) echo '<a class="button" href="' . esc_url(add_query_arg(array_merge($args, array('class_page' => (int) $result['page'] - 1)), admin_url('admin.php'))) . '">Previous</a> ';
        if ((int) $result['page'] < (int) $result['pages']) echo '<a class="button" href="' . esc_url(add_query_arg(array_merge($args, array('class_page' => (int) $result['page'] + 1)), admin_url('admin.php'))) . '">Next</a>';
        echo '</nav>';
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

    private static function stat(string $label, int $value, string $note, string $tone): void {
        // A priority colour is a signal for pending work, never decoration: an empty
        // counter stays neutral so a zero can no longer look like an active warning.
        $displayTone = $value > 0 ? $tone : 'neutral';
        self::chip(number_format_i18n($value), $label, $note, $displayTone, $value < 1);
    }

    private static function chip(string $value, string $label, string $note, string $tone, bool $zero = false): void {
        echo '<div class="dzn-snapshot-stat dzn-snapshot-stat--' . esc_attr($tone) . ($zero ? ' is-zero' : '') . '"><strong>' . esc_html($value) . '</strong><span>' . esc_html($label) . '</span><small>' . esc_html($note) . '</small></div>';
    }

    private static function canManageOffer(): bool {
        return current_user_can('dzn_manage_courses') && current_user_can('dzn_manage_teaching_eligibility') && current_user_can('dzn_manage_commercial_catalogue');
    }
}
