<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Admin\AcademyDashboardScreen;
use Delnavazan\Platform\Admin\View\EnrolmentWorkspaceView;
use Delnavazan\Platform\Core\Application\AcademyClock;
use Delnavazan\Platform\Core\Application\AcademyDashboardReadService;
use Delnavazan\Platform\Core\Application\AcademyJourneyReadService;
use Delnavazan\Platform\Core\Application\AcademySnapshotReadService;
use Delnavazan\Platform\Core\Application\CoreReadService;
use Delnavazan\Platform\Core\Application\EmergencySuspensionService;
use Delnavazan\Platform\Core\Application\EnrolmentWorkspaceReadService;
use Delnavazan\Platform\Core\Application\NotificationDiagnosticsReadService;
use Delnavazan\Platform\Core\Application\NotificationRule;
use Delnavazan\Platform\Core\Application\PostIntroAttentionReadService;
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;

/**
 * Read-only academy operations dashboard. It joins canonical/authoritative
 * projections only and deep-links to their existing command owners; this screen
 * never becomes a second writer.
 */
final class AcademyOperationsController {
    private const CAP = 'dzn_view_booking_requests';
    private const PAGE = 'dzn-academy-dashboard';

    /** @var list<array<string,mixed>>|null */
    private static ?array $pendingCache = null;

    /** @var list<array<string,mixed>>|null One row per introductory request with an open Teacher offer. */
    private static ?array $introResponseCache = null;

    public static function screen(): void {
        if (!current_user_can(self::CAP)) wp_die('Forbidden', 403);
        $summary = (new AcademyDashboardReadService())->summary();
        $snapshot = (new AcademySnapshotReadService())->snapshot();
        echo '<div class="wrap dzn-academy-dashboard"><h1>Overview</h1>';
        self::emergencySuspensionIndicator();
        // Every clock on this page reads the Academy time zone. When no Academy zone is recorded
        // the resolver falls back to the WordPress site timezone, so name that inheritance here
        // instead of showing site time as if it were the Academy policy.
        if (!AcademyClock::recorded()) echo '<p class="dzn-settings-meta dzn-academy-clock-source">Academy clock: <bdi>' . esc_html(AcademyClock::identifier()) . '</bdi> inherited from the WordPress site timezone — no Academy time zone is recorded. <a href="' . esc_url(admin_url('admin.php?page=' . PoliciesController::MENU_SLUG . '#academy-clock')) . '">Record the Academy time zone</a>.</p>';
        // The Overview answers one question: what needs an administrator now. Classes and
        // introductory bookings are worked in Enrolment, and money is worked in Finance, so
        // those panels are no longer repeated here. The introductory requests that are still
        // inside a Teacher acceptance window are part of the attention inbox instead.
        if (AcademyDashboardScreen::shows('actions')) self::pendingActions($summary, $snapshot);
        if (AcademyDashboardScreen::shows('coverage')) self::coveragePanel();
        if (current_user_can(Menu::ENROLMENT_WORKSPACE_CAP)) EnrolmentWorkspaceView::modal();
        echo '</div>';
    }

    /**
     * Visible emergency continuity status while teaching suspension (or its fail-closed corrupt
     * state) is active. The indicator is read-only and links only authorised administrators to
     * the existing Emergency Continuity authority; it never duplicates or mutates suspension state.
     */
    private static function emergencySuspensionIndicator(): void {
        $status = EmergencySuspensionService::status();
        if (empty($status['active'])) return;
        $corrupt = !empty($status['corrupt']);
        $suspension = is_array($status['suspension'] ?? null) ? $status['suspension'] : null;
        echo '<aside class="notice notice-warning dzn-emergency-indicator" role="status" data-dzn-emergency-indicator="active">';
        echo '<p><strong>' . ($corrupt ? 'Emergency continuity — fail-closed protection active' : 'Emergency continuity — teaching suspension active') . '</strong>';
        if ($suspension !== null && !empty($suspension['started_at_utc'])) {
            echo ' <span>Started ' . esc_html((string) $suspension['started_at_utc']) . ' UTC.</span>';
        }
        if ($suspension !== null) {
            echo ' <span>' . esc_html(number_format_i18n(count((array) ($suspension['exemptions'] ?? array())))) . ' teacher exemption(s).</span>';
        }
        if (current_user_can(EmergencyContinuityController::CAPABILITY)) {
            echo ' <a href="' . esc_url(admin_url('admin.php?page=' . EmergencyContinuityController::PAGE)) . '">Open Emergency Continuity</a>';
        }
        echo '</p></aside>';
    }

    /**
     * The attention inbox: every open administrator task, bundled by the nature of the work.
     *
     * This is the whole Overview now. An operator opens Delnavazan to see what only they can
     * move forward, so anything another party already owns is labelled “Waiting” and never
     * reads as an instruction. Records are only summarised here; the card, the row and the
     * button all open the existing authority that completes the work.
     */
    private static function pendingActions(array $summary, array $snapshot): void {
        $items = array_values(array_filter(self::pendingActionItems($summary), static function (array $item): bool {
            if (array_key_exists('available', $item) && $item['available'] === false) return true;
            return (int) $item['count'] > 0;
        }));
        $introCount = count(self::introResponseRequests());
        $total = 0;
        $unavailableCount = 0;
        $grouped = array();
        foreach ($items as $item) {
            if (array_key_exists('available', $item) && $item['available'] === false) {
                $unavailableCount++;
                $grouped[(string) $item['area']][] = $item;
                continue;
            }
            $total += (int) $item['count'];
            $grouped[(string) $item['area']][] = $item;
        }
        // An unanswered Teacher offer is administrator work until the Teacher answers it, so it
        // joins the learners bundle and the open totals.
        if ($introCount > 0) {
            $total += $introCount;
        }
        echo '<section class="dzn-panel dzn-attention" id="dzn-pending-work">';
        self::snapshotBand($snapshot);
        echo '<div class="dzn-panel__head"><div><h2>Needs Attention</h2><p>Every open administrator task, bundled by the nature of the work. Each card opens the existing authority that resolves it; nothing is repeated from Enrolment or Finance.</p></div>';
        if ($total > 0) echo '<span class="dzn-badge dzn-badge--red">' . esc_html(number_format_i18n($total)) . ' open</span>';
        if ($unavailableCount > 0) echo '<span class="dzn-badge dzn-badge--red">Unavailable</span>';
        echo '</div>';
        if ($unavailableCount > 0) {
            echo '<p class="dzn-settings-meta dzn-attention-unavailable" role="status">Some attention sources could not be read. Unknown counts are excluded from the open total and shown as Unavailable; this is not an all-clear.</p>';
        }
        if ($total < 1 && $unavailableCount === 0) {
            echo '<p class="dzn-all-clear"><span aria-hidden="true">✓</span> No administrator task is waiting in your work areas.</p></section>';
            return;
        }
        foreach (self::attentionAreas() as $areaKey => $areaLabel) {
            $areaItems = array_values((array) ($grouped[$areaKey] ?? array()));
            $hasIntroRequests = $areaKey === 'learners' && $introCount > 0;
            if (!$areaItems && !$hasIntroRequests) continue;
            usort($areaItems, static function (array $a, array $b): int {
                $aUnavailable = array_key_exists('available', $a) && $a['available'] === false;
                $bUnavailable = array_key_exists('available', $b) && $b['available'] === false;
                if ($aUnavailable !== $bUnavailable) return $bUnavailable <=> $aUnavailable;
                $aUrgent = empty($a['urgent']) ? 0 : 1;
                $bUrgent = empty($b['urgent']) ? 0 : 1;
                if ($aUrgent !== $bUrgent) return $bUrgent <=> $aUrgent;
                return (int) ($b['count'] ?? 0) <=> (int) ($a['count'] ?? 0);
            });
            $areaTotal = $hasIntroRequests ? $introCount : 0;
            $areaUrgent = $hasIntroRequests ? $introCount : 0;
            $areaUnavailable = 0;
            foreach ($areaItems as $item) {
                if (array_key_exists('available', $item) && $item['available'] === false) { $areaUnavailable++; continue; }
                $areaTotal += (int) $item['count'];
                if (!empty($item['urgent'])) $areaUrgent += (int) $item['count'];
            }
            $areaBadge = $areaUnavailable > 0 && $areaTotal === 0 ? 'Unavailable' : number_format_i18n($areaTotal);
            $areaUrgentLabel = $areaUnavailable > 0 && $areaUrgent === 0
                ? 'Unavailable'
                : ($areaUrgent > 0 ? number_format_i18n($areaUrgent) . ' need attention' : 'Waiting');
            echo '<details class="dzn-attention-group" id="dzn-attention-' . esc_attr($areaKey) . '"' . ($areaUrgent > 0 ? ' open' : '') . '><summary class="dzn-attention-group__title"><span class="dzn-attention-group__name">' . esc_html($areaLabel) . '</span><span class="dzn-badge dzn-badge--gold">' . esc_html($areaBadge) . '</span><span class="dzn-attention-group__urgent' . ($areaUrgent > 0 ? '' : ' is-waiting') . '">' . esc_html($areaUrgentLabel) . '</span></summary><div class="dzn-attention-group__body"><p class="dzn-attention-group__description">' . esc_html(self::attentionAreaDescription((string) $areaKey)) . '</p>';
            if ($hasIntroRequests) self::introResponseQueue();
            if ($areaItems) {
                echo '<div class="dzn-action-grid">';
                foreach ($areaItems as $item) self::attentionCard($item);
                echo '</div>';
            }
            echo '</div></details>';
        }
        echo '</section>';
    }

    /**
     * The consolidated academy-status glance: the live introduction and term figures
     * that used to sit on the Academy tab, rendered as compact dashboard tiles at the
     * top of the Overview. Every figure comes from the capability-gated snapshot read
     * service, so a value the operator cannot read stays visibly Unavailable instead of
     * becoming an invented zero.
     */
    private static function snapshotBand(array $snapshot): void {
        $intros = (array) ($snapshot['intros'] ?? array());
        $terms = (array) ($snapshot['terms'] ?? array());
        $conversion = (array) ($intros['conversion'] ?? array());
        $numerator = $conversion['numerator'] ?? null;
        $denominator = $conversion['denominator'] ?? null;
        $conversionSub = $numerator === null || $denominator === null
            ? 'All-time · numerator and denominator unavailable'
            : 'All-time · ' . (int) $numerator . ' / ' . (int) $denominator . ' attended intros';
        $notConverted = $intros['not_converted'] ?? null;
        $enrolledSub = $notConverted === null
            ? 'All-time · not converted unavailable'
            : 'All-time · Not converted: ' . (int) $notConverted . ($denominator === null ? '' : ' of ' . (int) $denominator . ' attended intros');
        $scheduledToday = $terms['scheduled_today'] ?? null;
        $scheduledNext = $terms['scheduled_next_7'] ?? null;
        $scheduledTotal = $scheduledToday === null || $scheduledNext === null ? null : (int) $scheduledToday + (int) $scheduledNext;
        $scheduledSub = $scheduledToday === null || $scheduledNext === null
            ? 'Today and next 7 days unavailable'
            : 'Today: ' . (int) $scheduledToday . ' · Next 7 days: ' . (int) $scheduledNext;
        $almost = $terms['almost_ending'] ?? null;
        $academyClockZone = (string) ($snapshot['clocks']['academy']['zone'] ?? AcademyClock::identifier());

        echo '<div class="dzn-snapshot-band"><div class="dzn-snapshot-band__head"><div><p class="dzn-eyebrow">Academy status</p><h2 id="dzn-academy-snapshot-title" class="dzn-snapshot-band__title">Academy snapshot</h2><p class="dzn-snapshot-band__note">Live introduction work, conversion and term capacity at a glance.</p></div></div>';
        echo '<div class="dzn-academy-snapshot" aria-labelledby="dzn-academy-snapshot-title">';
        echo '<section class="dzn-academy-snapshot__card dzn-academy-snapshot__card--intro" aria-labelledby="dzn-academy-snapshot-intro-title"><header class="dzn-academy-snapshot__card-head"><h3 id="dzn-academy-snapshot-intro-title">Introductions</h3><p>Live introduction work and the all-time conversion rate.</p></header><div class="dzn-kpi-grid dzn-academy-snapshot__grid">';
        echo self::snapshotTile('Active Intros', $intros['active'] ?? null, 'Booked and pre-booking introductions');
        echo self::snapshotTile('Coordination needed', $intros['coordination'] ?? null, 'Awaits a Teacher or an accepted arrangement');
        echo self::snapshotTile("Today's Intros", $intros['today'] ?? null, $academyClockZone . ' calendar day');
        echo self::snapshotTile('Completed Intros', $intros['completed'] ?? null, 'Open 35-day or frozen continuation window');
        echo self::snapshotTile('Enrolled', $intros['enrolled'] ?? null, $enrolledSub);
        echo self::snapshotTile('Conversion rate', !empty($conversion['available']) ? (string) ($conversion['label'] ?? '') : null, $conversionSub);
        echo '</div></section>';
        echo '<section class="dzn-academy-snapshot__card dzn-academy-snapshot__card--terms" aria-labelledby="dzn-academy-snapshot-terms-title"><header class="dzn-academy-snapshot__card-head"><h3 id="dzn-academy-snapshot-terms-title">Terms and classes</h3><p>Active Terms, scheduled standard classes and the renewal band.</p></header><div class="dzn-kpi-grid dzn-academy-snapshot__grid">';
        echo self::snapshotTile('Active Terms', $terms['active'] ?? null, 'Current or authorised, not archived');
        echo self::snapshotTile('Scheduled Classes', $scheduledTotal, $scheduledSub);
        echo self::snapshotTile('Needs renewal (ending)', $terms['ending'] ?? null, $almost === null ? 'Almost ending unavailable' : 'Almost ending: ' . (int) $almost);
        echo self::snapshotTile('Closed / overdue', $terms['closed_overdue'] ?? null, 'Ended Terms, shown separately');
        echo '</div></section>';
        echo '</div>';
        $health = (array) ($snapshot['read_health'] ?? array());
        $status = (string) ($health['status'] ?? 'ok');
        if ($status !== 'ok') {
            $message = $status === 'restricted'
                ? 'Some snapshot figures are unavailable for your role.'
                : 'Some snapshot figures could not be read. They are shown as Unavailable, never as zero.';
            echo '<p class="dzn-academy-snapshot__health" role="status">' . esc_html($message) . '</p>';
        }
        echo '</div>';
    }

    /** One academy-status dashboard tile; a null figure renders Unavailable, never zero. */
    private static function snapshotTile(string $label, mixed $value, string $sub = ''): string {
        $unavailable = $value === null;
        $html = '<div class="dzn-kpi dzn-snapshot-tile' . ($unavailable ? ' dzn-kpi--restricted' : '') . '">';
        $html .= '<span class="dzn-kpi__label">' . esc_html($label) . '</span>';
        $html .= '<strong class="dzn-kpi__value">' . ($unavailable ? '<span class="dzn-academy-metric__unavailable">Unavailable</span>' : esc_html((string) $value)) . '</strong>';
        if ($sub !== '') $html .= '<small class="dzn-kpi__hint">' . esc_html($sub) . '</small>';
        return $html . '</div>';
    }

    /** @return array<string,string> Ordered operational areas for the attention inbox. */
    private static function attentionAreas(): array {
        return array(
            'learners' => 'Learners & bookings',
            'classes' => 'Classes & teaching',
            'finance' => 'Finance',
            'teachers' => 'Teachers & compliance',
            'platform' => 'Platform & operations',
        );
    }

    /** One sentence per bundle, so a group reads as a category of work rather than a list. */
    private static function attentionAreaDescription(string $areaKey): string {
        return match ($areaKey) {
            'learners' => 'The learner journey from a submitted booking to a scheduled class: coordination, identity, acceptance, enrolment, Teacher assignment and the introductory lessons that are still inside a Teacher acceptance window.',
            'classes' => 'Scheduling, integrity, time-change and absence decisions that need a staff decision before a class can move.',
            'finance' => 'Payments, overdue obligations, refunds, statements, payability and reconciliation, each opening the Finance surface that records the outcome.',
            'teachers' => 'Onboarding submissions waiting for a decision and Teacher profiles that still need to be completed.',
            'platform' => 'Notification delivery failures and operational exceptions that need the platform owner.',
            default => '',
        };
    }

    /** @param array<string,mixed> $item */
    private static function attentionCard(array $item): void {
        $url = add_query_arg(array_merge(array('page' => $item['page']), $item['args']), admin_url('admin.php'));
        if (!empty($item['anchor'])) $url .= '#' . $item['anchor'];
        $unavailable = array_key_exists('available', $item) && $item['available'] === false;
        $countLabel = $unavailable ? 'Unavailable' : number_format_i18n((int) $item['count']);
        $badgeLabel = $unavailable ? 'Unavailable' : (!empty($item['urgent']) ? 'Needs attention' : 'Waiting');
        $urgent = $unavailable || !empty($item['urgent']);
        $badgeClass = ($unavailable || !empty($item['urgent'])) ? ' dzn-badge--red' : ' dzn-badge--gold';
        echo '<article class="dzn-action-card' . ($urgent ? ' is-urgent' : '') . '"><div class="dzn-action-card__top"><span class="dzn-action-card__count">' . esc_html($countLabel) . '</span><span class="dzn-badge' . $badgeClass . '">' . esc_html($badgeLabel) . '</span></div><h3>' . esc_html($item['label']) . '</h3><p>' . esc_html($item['description']) . '</p>';
        $details = (array) ($item['details'] ?? array());
        if ($details) {
            $visible = array_slice($details, 0, 3);
            $remaining = count($details) - count($visible);
            echo '<ul class="dzn-action-card__details">';
            foreach ($visible as $detail) {
                $reference = trim((string) ($detail['reference'] ?? ''));
                $name = trim((string) ($detail['learner_name'] ?? 'Learner'));
                $heading = trim((string) ($detail['heading'] ?? ''));
                if ($heading === '') $heading = $reference !== '' ? $name . ' · ' . $reference : $name;
                $meta = trim((string) ($detail['meta'] ?? ''));
                $subject = $meta !== '' ? $meta : implode(' · ', array_filter(array(trim((string) ($detail['instrument'] ?? '')), trim((string) ($detail['course'] ?? '')))));
                $note = trim((string) ($detail['note'] ?? ''));
                $context = $note !== '' ? $note : implode(' · ', array_filter(array(trim((string) ($detail['readiness'] ?? '')), trim((string) ($detail['contact'] ?? '')), trim((string) ($detail['location'] ?? '')), self::requestedClock($detail), trim((string) ($detail['age'] ?? '')), trim((string) ($detail['source'] ?? '')))));
                echo '<li><a href="' . esc_url((string) ($detail['url'] ?? $url)) . '"><strong>' . esc_html($heading) . '</strong></a>';
                if ($subject !== '') echo '<span>' . esc_html($subject) . '</span>';
                if ($context !== '') echo '<small>' . esc_html($context) . '</small>';
                echo '</li>';
            }
            echo '</ul>';
            if ($remaining > 0) echo '<p class="dzn-action-card__more">+' . esc_html(number_format_i18n($remaining)) . ' more in this list. Open the action to see every record.</p>';
        }
        echo '<a class="button' . ($urgent ? ' button-primary' : '') . '" href="' . esc_url($url) . '">' . esc_html($item['action']) . '</a></article>';
    }

    /** @return list<array{area:string,label:string,count:int|null,available?:bool,page:string,action:string,args:array<string,mixed>,description:string,urgent:bool,anchor:string,details?:list<array<string,mixed>>}> */
    private static function pendingActionItems(array $summary = array()): array {
        if (self::$pendingCache !== null) return self::$pendingCache;
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $finance = (array) ($summary['finance'] ?? array());
        $pipeline = (array) ($summary['pipeline'] ?? array());
        $items = array();
        if (current_user_can('dzn_view_booking_requests')) {
            $journey = new AcademyJourneyReadService();
            $canCoordinate = current_user_can('dzn_manage_booking_request_coordination');
            $learnerCards = array(
                'needs_coordination' => array(
                    'label' => 'Bookings awaiting coordination',
                    'action' => 'Open intro bookings',
                    'description' => 'A submitted booking has no coordination case yet. The newest requests are listed below with the learner, instrument/course, requested time and source; contact the learner and propose a Teacher.',
                    'urgent' => true,
                    'anchor' => '',
                ),
                'needs_identity' => array(
                    'label' => 'Identities awaiting review',
                    'action' => 'Resolve identity blockers',
                    'description' => 'Coordination exists but the learner identity is unresolved. Review the evidence and resolve it or record an outcome.',
                    'urgent' => true,
                    'anchor' => 'identity',
                ),
                'needs_acceptance' => array(
                    'label' => 'Service arrangements awaiting acceptance',
                    'action' => 'Review acceptance',
                    'description' => 'The identity is resolved but no accepted Service Arrangement exists. The list names the missing acceptance prerequisite; open the case to complete coordination and record final acceptance.',
                    'urgent' => false,
                    'anchor' => 'acceptance',
                ),
                'needs_enrolment' => array(
                    'label' => 'Accepted arrangements awaiting enrolment',
                    'action' => 'Convert to enrolment',
                    'description' => 'An accepted Service Arrangement has not been converted to an Enrolment. Open the case to run the canonical conversion authority.',
                    'urgent' => false,
                    'anchor' => 'enrolment',
                ),
                'needs_assignment' => array(
                    'label' => 'Enrolments awaiting a Teacher assignment',
                    'action' => 'Assign accepted Teacher',
                    'description' => 'An Enrolment exists without a current Teacher Assignment. Assign the accepted Teacher before a Term or Lesson can start.',
                    'urgent' => false,
                    'anchor' => 'enrolment',
                ),
            );
            foreach ($learnerCards as $stage => $card) {
                $count = (int) ($pipeline[$stage] ?? 0);
                $details = array();
                if ($count > 0) {
                    try { $details = $journey->stageQueue((string) $stage, 5); }
                    catch (\Throwable) { $details = array(); }
                }
                $page = $canCoordinate ? 'dzn-booking-request-coordination' : 'dzn-enrolment-workspace';
                $args = $canCoordinate ? array() : array('type' => 'intro');
                $anchor = (string) $card['anchor'];
                // A single record opens directly at the section that resolves it. A larger
                // stage opens the command centre, and every detail row still deep-links.
                if ($count === 1 && count($details) === 1) {
                    if ($canCoordinate) {
                        $caseId = (int) ($details[0]['case_id'] ?? 0);
                        $args = $stage === 'needs_coordination' || $caseId < 1
                            ? array('booking_request_id' => (int) ($details[0]['request_id'] ?? 0))
                            : array('case_id' => $caseId);
                        if ($caseId > 0) $anchor = (string) ($details[0]['anchor'] ?? $anchor);
                    } else {
                        $args = array('request_id' => (int) ($details[0]['request_id'] ?? 0));
                        $anchor = '';
                    }
                } else {
                    $anchor = '';
                }
                $items[] = array(
                    'area' => 'learners',
                    'label' => (string) $card['label'],
                    'count' => $count,
                    'page' => $page,
                    'action' => (string) $card['action'],
                    'args' => $args,
                    'description' => (string) $card['description'],
                    'urgent' => (bool) $card['urgent'],
                    'anchor' => $anchor,
                    'details' => $details,
                );
            }
        }
        if (current_user_can('dzn_manage_post_intro_automation')) {
            // Both counts come from the same read seam that renders the resolving surface. An
            // outcome queue is based on the latest confirmation and closes for the whole request
            // once any outcome is recorded; a superseded confirmation can never hold it open.
            $postIntroRepository = new PostIntroRepository();
            $outcomesDue = $postIntroRepository->pendingOutcomeConfirmationCount();
            $outcomeRows = $outcomesDue > 0 ? $postIntroRepository->pendingOutcomeConfirmations(3) : array();
            $canOpenIntroCase = current_user_can('dzn_view_booking_requests') || current_user_can('dzn_manage_booking_request_coordination');
            $outcomePage = $canOpenIntroCase ? 'dzn-enrolment-workspace' : 'dzn-post-intro';
            $outcomeArgs = $canOpenIntroCase ? array('stage' => 'intro_outcome') : array();
            $outcomeAnchor = $canOpenIntroCase ? '' : 'dzn-post-intro-outcomes';
            if ($canOpenIntroCase && $outcomesDue === 1 && count($outcomeRows) === 1) {
                $outcomeArgs = array('request_id' => (int) ($outcomeRows[0]->booking_request_id ?? 0));
            }
            $outcomeDetails = array();
            foreach ($outcomeRows as $row) {
                $outcomeDetails[] = array(
                    'heading' => trim((string) ($row->student_name ?? 'Learner')) . ' · ' . (string) ($row->reference_code ?? ''),
                    'meta' => trim(implode(' · ', array_filter(array((string) ($row->course_name ?? ''), (string) ($row->teacher_name ?? ''))))),
                    'note' => 'Ended ' . (string) ($row->ends_at_utc ?? '') . ' UTC',
                    'url' => $canOpenIntroCase
                        ? add_query_arg(array('page' => 'dzn-enrolment-workspace', 'request_id' => (int) ($row->booking_request_id ?? 0)), admin_url('admin.php'))
                        : admin_url('admin.php?page=dzn-post-intro') . '#dzn-post-intro-outcomes',
                );
            }
            $items[] = array('area' => 'learners', 'label' => 'Intro class outcomes due', 'count' => $outcomesDue, 'page' => $outcomePage, 'action' => $outcomesDue === 1 && $canOpenIntroCase ? 'Open the intro case' : 'Record intro outcome', 'args' => $outcomeArgs, 'description' => 'A confirmed introductory class has ended without a Teacher or administrator outcome. Payment and continuation cannot start until it is recorded.', 'urgent' => $outcomesDue > 0, 'anchor' => $outcomeAnchor, 'details' => $outcomeDetails);
            // The card and the protected diagnostics list one actionable set. A preparation is not
            // counted when its introduction was not delivered, when the academic provisioning already
            // owns a Term and Teacher Assignment, or when no action on the diagnostics page can move
            // it forward. Clicking the card therefore always lands on completing work.
            $attentionRows = (new PostIntroAttentionReadService())->rows();
            $postIntroAttention = count($attentionRows);
            $postIntroDetails = array();
            foreach (array_slice($attentionRows, 0, 3) as $row) {
                $reference = trim((string) ($row['reference'] ?? ''));
                $postIntroDetails[] = array(
                    'heading' => trim((string) ($row['learner_name'] ?? 'Learner') . ($reference !== '' ? ' · ' . $reference : '')),
                    'meta' => (string) ($row['reason_label'] ?? ''),
                    'note' => trim((string) ($row['state'] ?? '') . ((string) ($row['enrolment_reference'] ?? '') !== '' ? ' · ' . (string) $row['enrolment_reference'] : '')),
                    'url' => add_query_arg(array('page' => 'dzn-post-intro', 'preparation_id' => (int) ($row['preparation_id'] ?? 0)), admin_url('admin.php')) . '#dzn-post-intro-preparation-' . (int) ($row['preparation_id'] ?? 0),
                );
            }
            $items[] = array('area' => 'learners', 'label' => 'Post-intro enrolments needing attention', 'count' => $postIntroAttention, 'page' => 'dzn-post-intro', 'action' => 'Review post-intro diagnostics', 'args' => array(), 'description' => 'A recorded outcome, verified payment or controlled activation is stuck. Review the preparation and retry only from its protected diagnostics.', 'urgent' => $postIntroAttention > 0, 'anchor' => 'dzn-post-intro-attention', 'details' => $postIntroDetails);
        }
        if (current_user_can('dzn_manage_lessons')) {
            $ready = 0;
            $review = 0;
            foreach (self::classAttentionRows() as $row) {
                $status = (string) ($row->class_status ?? '');
                if ($status === 'Ready to schedule') $ready++;
                elseif (in_array($status, array('Integrity review needed', 'Schedule needs review'), true)) $review++;
            }
            if ($ready > 0) $items[] = array('area' => 'classes', 'label' => 'Classes ready to schedule', 'count' => $ready, 'page' => 'dzn-enrolment-workspace', 'action' => 'Open class admin', 'args' => array('type' => 'class', 'attention' => '1'), 'description' => 'Canonical classes have no applicable schedule and need staff action.', 'urgent' => false, 'anchor' => '');
            if ($review > 0) $items[] = array('area' => 'classes', 'label' => 'Classes needing schedule or integrity review', 'count' => $review, 'page' => 'dzn-lesson', 'action' => 'Open class resolutions', 'args' => array('class_queue' => 'review'), 'description' => 'Class schedule pointers, legacy records or canonical integrity checks need review.', 'urgent' => true, 'anchor' => '');
            $escalated = (int) $wpdb->get_var("SELECT COUNT(*) FROM (SELECT lesson_id FROM {$p}lesson_reschedule_proposals WHERE state='rejected' GROUP BY lesson_id HAVING COUNT(*)>=3) escalated");
            if ($escalated > 0) $items[] = array('area' => 'classes', 'label' => 'Class time changes needing a decision', 'count' => $escalated, 'page' => 'dzn-lesson', 'action' => 'Review class resolutions', 'args' => array('class_queue' => 'resolutions'), 'description' => 'Repeatedly rejected time changes require administrator review.', 'urgent' => true, 'anchor' => '');
        }
        if (current_user_can('dzn_manage_canonical_attendance_review')) {
            // Pending/accepted proposals are still owned by the Teacher and Student. The absence
            // queue must not ask an administrator to intervene before the parties have resolved it.
            $count = (int) $wpdb->get_var("SELECT COUNT(DISTINCT c.id) FROM {$p}canonical_attendance_cases c INNER JOIN {$p}canonical_attendance_evidence e ON e.case_id=c.id LEFT JOIN {$p}canonical_lesson_schedule_versions v ON v.id=c.schedule_version_id AND v.lesson_id=c.lesson_id WHERE c.state IN ('open','ready_for_review','settlement_pending') AND e.source_kind='student' AND (v.id IS NULL OR (v.applicable_slot=1 AND v.superseded_at IS NULL)) AND NOT EXISTS (SELECT 1 FROM {$p}lesson_reschedule_proposals rp WHERE rp.lesson_id=c.lesson_id AND rp.created_at>=c.created_at AND ".\Delnavazan\Platform\Core\Application\LessonRescheduleService::activeResolutionSqlCondition('rp',$p.'canonical_lesson_schedule_versions').")");
            $items[] = array('area' => 'classes', 'label' => 'Absence reports needing administrator review', 'count' => $count, 'page' => 'dzn-attendance-review', 'action' => 'Review attendance', 'args' => array(), 'description' => 'No active Teacher/Student replacement is resolving these reports. Exhausted allowances and disputed outcomes are included.', 'urgent' => $count > 0, 'anchor' => '');
        }
        if (current_user_can('dzn_view_payment_execution_authority')) {
            $paymentsPending = (int) ($finance['payments_pending'] ?? 0);
            $items[] = array('area' => 'finance', 'label' => 'Checkout payments awaiting an outcome', 'count' => $paymentsPending, 'page' => 'dzn-finance', 'action' => 'Review pending payments', 'args' => array('tab' => 'payments', 'state' => 'pending'), 'description' => 'A Checkout session is creating or open and has not produced a settled result. This usually needs no action: it resolves when the learner pays or the session expires.', 'urgent' => false, 'anchor' => '');
            $overdue = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_offer_obligations obligation INNER JOIN {$p}commercial_offers offer_row ON offer_row.id=obligation.offer_id LEFT JOIN {$p}commercial_obligation_settlements settlement ON settlement.obligation_id=obligation.id WHERE settlement.id IS NULL AND obligation.amount_minor>0 AND obligation.due_at IS NOT NULL AND obligation.due_at<UTC_TIMESTAMP() AND (offer_row.state='accepted' OR (offer_row.state='issued' AND (offer_row.expires_at IS NULL OR offer_row.expires_at>UTC_TIMESTAMP())))");
            $items[] = array('area' => 'finance', 'label' => 'Overdue payment obligations', 'count' => $overdue, 'page' => 'dzn-finance', 'action' => 'Open manual payments', 'args' => array('tab' => 'payments'), 'description' => 'An accepted or issued offer has an instalment past its due date without a recorded settlement.', 'urgent' => $overdue > 0, 'anchor' => 'outstanding-payments');
            $refunds = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}refund_review_cases WHERE state IN ('open','review_required')");
            $items[] = array('area' => 'finance', 'label' => 'Refund reviews awaiting a decision', 'count' => $refunds, 'page' => 'dzn-finance', 'action' => 'Review refunds', 'args' => array('tab' => 'payments'), 'description' => 'A refund review case is open or requires a reviewer decision.', 'urgent' => $refunds > 0, 'anchor' => 'refund-reviews');
        }
        if (current_user_can('dzn_manage_payment_execution')) {
            $refusedProviderEvents = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}payment_provider_event_receipts WHERE provider_key='stripe' AND verification_state='refused' AND received_at>=UTC_TIMESTAMP() - INTERVAL 24 HOUR");
            $items[] = array('area' => 'finance', 'label' => 'Payment webhooks refused', 'count' => $refusedProviderEvents, 'page' => 'dzn-finance', 'action' => 'Review payment events', 'args' => array('tab' => 'payments'), 'description' => 'Stripe delivered an event that failed verification or was refused. A paid Checkout can be recovered from its retained attempt after the signing secret and event are reviewed.', 'urgent' => $refusedProviderEvents > 0, 'anchor' => '');
        }
        if (current_user_can('dzn_view_finance_authority')) {
            $statements = (int) ($finance['statements_open'] ?? 0);
            $items[] = array('area' => 'finance', 'label' => 'Teacher statements open', 'count' => $statements, 'page' => 'dzn-finance', 'action' => 'Open statements', 'args' => array('tab' => 'statements'), 'description' => 'A Teacher statement is still draft or issued and has no recorded settlement.', 'urgent' => false, 'anchor' => '');
            $payability = (int) ($finance['payability_pending'] ?? 0);
            $items[] = array('area' => 'finance', 'label' => 'Lessons with pending payability', 'count' => $payability, 'page' => 'dzn-finance-payability', 'action' => 'Review payability', 'args' => array(), 'description' => 'A scheduled lesson has no current payability disposition. Teacher payment cannot be calculated until it is reviewed.', 'urgent' => false, 'anchor' => '');
            $financeExceptions = (int) ($finance['exceptions_open'] ?? 0);
            $items[] = array('area' => 'finance', 'label' => 'Open finance exceptions', 'count' => $financeExceptions, 'page' => 'dzn-finance-reconciliation', 'action' => 'Open reconciliation', 'args' => array(), 'description' => 'A finance exception needs reconciliation before the ledger and provider records can agree.', 'urgent' => $financeExceptions > 0, 'anchor' => '');
        }
        if (current_user_can('dzn_manage_onboarding')) {
            $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}teacher_onboarding_states WHERE state='pending_review'");
            $items[] = array('area' => 'teachers', 'label' => 'Teacher onboarding submissions', 'count' => $count, 'page' => 'dzn-teachers-menu', 'action' => 'Review and decide', 'args' => array('view' => 'onboarding'), 'description' => 'Profiles and availability submitted for an explicit staff decision.', 'urgent' => $count > 0, 'anchor' => 'teacher-onboarding');
            $setup = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}teacher_onboarding_states WHERE state IN ('linked_pending','in_progress','returned','rejected')");
            $items[] = array('area' => 'teachers', 'label' => 'Teacher profiles still in setup', 'count' => $setup, 'page' => 'dzn-teachers-menu', 'action' => 'Follow up onboarding', 'args' => array('view' => 'onboarding'), 'description' => 'A Teacher has not submitted a complete profile and availability, or their submission was returned. Follow up before they can be assigned.', 'urgent' => false, 'anchor' => 'teacher-onboarding');
        }
        if (current_user_can(NotificationRule::READ_CAPABILITY)) {
            $notificationAvailable = true;
            try {
                $report = (new NotificationDiagnosticsReadService())->report();
            } catch (\Throwable) {
                $report = array();
                $notificationAvailable = false;
            }
            $attention = self::notificationAttention($report, $notificationAvailable);
            $items[] = array(
                'area' => 'platform',
                'label' => 'Notification delivery failures',
                'count' => $attention['count'],
                'available' => $attention['available'],
                'page' => $attention['page'],
                'action' => 'Open notification diagnostics',
                'args' => $attention['args'],
                'description' => $attention['available']
                    ? 'A notification exhausted its retries, lost its lease, a queued event has no registered route, or a queue row points at a missing record. Each class below names the surface that resolves it; a provider hand-off is never reported as delivery.'
                    : 'Notification delivery diagnostics could not be read. Counts are unavailable, never zero and never an all-clear; open notification diagnostics to inspect the read failure.',
                'urgent' => $attention['available'] ? (int) $attention['count'] > 0 : true,
                'anchor' => '',
                'details' => $attention['details'],
            );
        }
        if (current_user_can('dzn_manage_exceptions')) {
            $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}operational_exceptions WHERE status='open'");
            $items[] = array('area' => 'platform', 'label' => 'Operational exceptions', 'count' => $count, 'page' => 'dzn-exception', 'action' => 'Review exceptions', 'args' => array('status' => 'open'), 'description' => 'Catalogue, booking or workflow exceptions need acknowledgement or resolution.', 'urgent' => $count > 0, 'anchor' => '');
        }
        self::$pendingCache = $items;
        return $items;
    }

    /**
     * Translate the notification diagnostics vocabulary into the exact failures an
     * administrator can act on, with the resolving surface for each class.
     *
     * Two diagnostics are deliberately not counted as open delivery failures:
     * `unroutable_intent` reports a registered event that has no active workflow
     * route, which can be true before that event is ever used and does not describe
     * a queued message; `retry_window_exhausted` is a closed outcome whose send
     * window has already passed, so it is history rather than work an operator can
     * complete. Both remain visible in Diagnostics. Counting them here made the
     * Overview warning permanently un-clearable.
     *
     * @param array<string,mixed> $report
     * @return array{available:bool,count:int|null,page:string,args:array<string,mixed>,details:list<array<string,mixed>>}
     */
    private static function notificationAttention(array $report, bool $available = true): array {
        $canDiagnostics = current_user_can('dzn_view_diagnostics') || current_user_can('manage_options');
        $page = $canDiagnostics ? 'dzn-system-health' : 'dzn-notifications';
        $args = $canDiagnostics ? array('component' => 'notifications') : array();
        if (!$available) {
            return array('available' => false, 'count' => null, 'page' => $page, 'args' => $args, 'details' => array());
        }
        $surface = static function (string $state, string $fragment) use ($canDiagnostics): string {
            if (!$canDiagnostics) return admin_url('admin.php?page=dzn-notifications');
            $url = 'admin.php?page=dzn-system-health&component=notifications&ndays=0';
            if ($state !== '') $url .= '&nstate=' . $state;
            return admin_url($url . ($fragment !== '' ? '#' . $fragment : ''));
        };
        $classes = array(
            'retry_exhausted' => array(
                'one' => 'notification exhausted its retries',
                'many' => 'notifications exhausted their retries',
                'guidance' => 'Open the owning record and retry the exact notification where its window still allows it.',
                'note' => 'Opens the delivery register filtered to failed notifications.',
                'url' => $surface('failed', 'notification-register'),
            ),
            'stuck_lease' => array(
                'one' => 'delivery lease is stuck',
                'many' => 'delivery leases are stuck',
                'guidance' => 'Release only expired leases through the state-changing recovery action; it creates no message.',
                'note' => 'Opens the recovery actions on the diagnostics page.',
                'url' => $surface('', 'diagnostic-recovery'),
            ),
            'orphan_outbox_row' => array(
                'one' => 'queue row points at a missing notification',
                'many' => 'queue rows point at a missing notification',
                'guidance' => 'This is queue damage, not a resend. Copy the sanitised support bundle and record an operational exception for the platform owner.',
                'note' => 'Opens the support bundle on this page; the row has no notification to show in the register.',
                'url' => $surface('', 'diagnostic-support'),
            ),
            'unregistered_intent' => array(
                'one' => 'queued event has no registered route',
                'many' => 'queued events have no registered route',
                'guidance' => 'A pending outbox row names an event this delivery authority does not own. Review the support bundle with the platform owner; do not re-send blindly.',
                'note' => 'Opens the support bundle on this page; the register lists only notifications that exist.',
                'url' => $surface('', 'diagnostic-support'),
            ),
        );
        $count = 0;
        $details = array();
        foreach ($classes as $key => $class) {
            $total = (int) ($report[$key] ?? 0);
            if ($total < 1) continue;
            $count += $total;
            $details[] = array(
                'heading' => number_format_i18n($total) . ' ' . ($total === 1 ? $class['one'] : $class['many']),
                'meta' => (string) $class['guidance'],
                'note' => (string) $class['note'],
                'url' => (string) $class['url'],
            );
        }
        return array('available' => true, 'count' => $count, 'page' => $page, 'args' => $args, 'details' => $details);
    }

    /**
     * Introductory requests that are still inside a Teacher acceptance window.
     *
     * One row per request: a request offered to several Teachers is one piece of administrator
     * work, and the row keeps the soonest window still open. That deadline is the same
     * authoritative offer deadline the Teacher portal enforces.
     *
     * @return list<array<string,mixed>>
     */
    private static function introResponseRequests(): array {
        if (self::$introResponseCache !== null) return self::$introResponseCache;
        if (!current_user_can('dzn_view_booking_requests')) return self::$introResponseCache = array();
        try {
            $offers = (new EnrolmentWorkspaceReadService())->pendingTeacherResponses(50);
        } catch (\Throwable) {
            return self::$introResponseCache = array();
        }
        $requests = array();
        foreach ($offers as $offer) {
            $requestId = (int) ($offer['request_id'] ?? 0);
            if ($requestId < 1) continue;
            if (!isset($requests[$requestId])) { $requests[$requestId] = $offer; continue; }
            $deadline = (string) ($offer['response_deadline_at'] ?? '');
            $kept = (string) ($requests[$requestId]['response_deadline_at'] ?? '');
            if ($deadline !== '' && ($kept === '' || $deadline < $kept)) $requests[$requestId] = $offer;
        }
        return self::$introResponseCache = array_values($requests);
    }

    /**
     * The introductory requests waiting on a Teacher, as a bundle inside the attention inbox.
     * The remaining acceptance time and the number of Teachers already offered are the two
     * facts an operator needs before chasing or reassigning the request.
     */
    private static function introResponseQueue(): void {
        $rows = self::introResponseRequests();
        if (!$rows) return;
        $visible = array_slice($rows, 0, 6);
        $remaining = count($rows) - count($visible);
        echo '<section class="dzn-attention-intro" id="dzn-intro-responses" aria-labelledby="dzn-intro-responses-title"><div class="dzn-attention-intro__head"><div><h3 id="dzn-intro-responses-title">Intro requests awaiting Teacher response</h3><p>Remaining acceptance time is the same authoritative offer deadline the Teacher portal enforces. The offer count shows how many Teachers this request has already been sent to.</p></div><a class="dzn-panel__link" href="' . esc_url(admin_url('admin.php?page=dzn-enrolment-workspace&type=intro')) . '">Open intro requests →</a></div>';
        echo '<ul class="dzn-intro-response-list">';
        foreach ($visible as $row) {
            $requestId = (int) ($row['request_id'] ?? 0);
            $url = (string) ($row['url'] ?? admin_url('admin.php?page=dzn-enrolment-workspace&request_id=' . $requestId));
            $count = (int) ($row['offered_teacher_count'] ?? 0);
            $learner = (string) ($row['learner_name'] ?? 'Learner');
            $clock = self::dualClock(self::scheduleUtcInstant((string) ($row['starts_at_utc'] ?? '')), (string) ($row['timezone'] ?? ''), true);
            $timeLabel = $clock['time'] !== '' ? $clock['time'] : (string) ($row['local_label'] ?? '');
            $deadline = self::scheduleUtcInstant((string) ($row['response_deadline_at'] ?? ''));
            echo '<li class="dzn-intro-response">';
            echo '<span class="dzn-intro-response__when"' . ($clock['title'] !== '' ? ' title="' . esc_attr($clock['title']) . '"' : '') . '><bdi>' . esc_html($timeLabel) . '</bdi>' . ($clock['zone'] !== '' ? '<small>' . esc_html($clock['zone']) . '</small>' : '') . ($clock['local'] !== '' ? '<small class="dzn-list__time-local">' . esc_html($clock['local']) . '</small>' : '') . '</span>';
            echo '<span class="dzn-intro-response__who"><a class="dzn-list__title" data-dzn-class-admin data-dzn-class-admin-label="' . esc_attr($learner) . '" href="' . esc_url($url) . '">' . esc_html($learner) . '</a><small>' . esc_html(implode(' · ', array_filter(array((string) ($row['instrument'] ?? ''), (string) ($row['course'] ?? ''), (string) ($row['teacher_name'] ?? ''))))) . '</small><small class="dzn-intro-response__reference">' . esc_html((string) ($row['reference'] ?? '')) . '</small></span>';
            echo '<span class="dzn-intro-response__facts">';
            if (!empty($row['response_expired'])) {
                echo '<span class="dzn-offer-window is-expired"' . ((string) ($row['response_deadline_iso'] ?? '') !== '' ? ' data-dzn-offer-deadline="' . esc_attr((string) $row['response_deadline_iso']) . '"' : '') . '><strong data-dzn-offer-countdown>Deadline passed</strong> · reassignment pending</span>';
            } else {
                echo '<span class="dzn-offer-window" data-dzn-offer-deadline="' . esc_attr((string) ($row['response_deadline_iso'] ?? '')) . '"><strong data-dzn-offer-countdown>' . esc_html((string) ($row['response_remaining_label'] ?? '')) . '</strong> to accept</span>';
            }
            echo '<span class="dzn-intro-response__offers"><b>' . esc_html(number_format_i18n($count)) . '</b> Teacher' . ($count === 1 ? '' : 's') . ' offered</span>';
            if ($deadline !== null) echo '<span class="dzn-intro-response__deadline">Offer closes <b>' . esc_html($deadline->format('D j M, H:i')) . ' UTC</b></span>';
            echo '</span>';
            echo '<div class="dzn-intro-response__action"><a class="button button-small" data-dzn-class-admin data-dzn-class-admin-label="' . esc_attr($learner) . '" href="' . esc_url($url) . '">Review request</a></div></li>';
        }
        echo '</ul>';
        if ($remaining > 0) echo '<p class="dzn-action-card__more">+' . esc_html(number_format_i18n($remaining)) . ' more request' . ($remaining === 1 ? '' : 's') . ' waiting on a Teacher. Open the intro queue to see every record.</p>';
        echo '</section>';
    }

    /**
     * Canonical class rows that still need a staff scheduling or integrity decision.
     * The day's timetable, attendance and classroom actions are worked in Enrolment, so
     * only the rows with an unresolved decision belong to the attention inbox.
     *
     * @return list<object>
     */
    private static function classAttentionRows(): array {
        if (!current_user_can('dzn_manage_lessons')) return array();
        $rows = (new CoreReadService())->classOperatorRows();
        return array_values(array_filter($rows, static fn(object $row): bool => in_array((string) $row->class_status, array('Integrity review needed', 'Schedule needs review', 'Ready to schedule'), true)));
    }

    /**
     * Render one instant in the Academy zone and, only when that zone is known and
     * different, in the record's own zone. Nothing is invented: an unresolved instant
     * returns empty strings and every caller keeps its existing fallback label.
     *
     * @return array{time:string,zone:string,local:string,title:string}
     */
    private static function dualClock(?\DateTimeImmutable $instant, string $localTimezone, bool $withDate = false): array {
        if ($instant === null) return array('time' => '', 'zone' => '', 'local' => '', 'title' => '');
        $academyIdentifier = self::academyTimezoneIdentifier();
        $academy = $instant->setTimezone(self::academyTimezone());
        $zone = self::zoneShortLabel($academyIdentifier);
        if ($withDate) $zone .= ' · ' . $academy->format('j M');
        $title = 'Academy time: ' . $academy->format('D j M Y, H:i') . ' (' . $academyIdentifier . ')';
        $local = '';
        if ($localTimezone !== '' && $localTimezone !== $academyIdentifier && self::validScheduleTimezone($localTimezone)) {
            $localClock = $instant->setTimezone(new \DateTimeZone($localTimezone));
            $local = $localClock->format('H:i') . ' ' . self::zoneShortLabel($localTimezone);
            if ($localClock->format('Y-m-d') !== $academy->format('Y-m-d')) $local = $localClock->format('j M ') . $local;
            $title .= ' · class time: ' . $localClock->format('D j M Y, H:i') . ' (' . $localTimezone . ')';
        }
        return array('time' => $academy->format('H:i'), 'zone' => $zone, 'local' => $local, 'title' => $title);
    }

    /** Short, readable zone name; the full IANA identifier stays in the row title. */
    private static function zoneShortLabel(string $identifier): string {
        if ($identifier === '' || $identifier === 'UTC' || preg_match('/^[+-]\d{2}:?\d{2}$/', $identifier) === 1) return $identifier;
        $parts = explode('/', $identifier);
        return str_replace('_', ' ', (string) end($parts));
    }

    /** A requested slot keeps the learner's own clock and adds the Academy clock beside it. */
    private static function requestedClock(array $detail): string {
        $label = trim((string) ($detail['requested_time'] ?? ''));
        $instant = self::scheduleUtcInstant((string) ($detail['requested_time_utc'] ?? ''));
        if ($label === '' || $instant === null) return $label;
        $academy = $instant->setTimezone(self::academyTimezone());
        $time = $academy->format('H:i') . ' ' . self::zoneShortLabel(self::academyTimezoneIdentifier());
        $localDate = substr($label, 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $localDate) === 1 && $localDate !== $academy->format('Y-m-d')) $time = $academy->format('j M ') . $time;
        return $label . ' · ' . $time;
    }

    /** Academy-wide golden-hour coverage now lives on Overview, not in Teachers. */
    private static function coveragePanel(): void {
        echo '<section class="dzn-panel" id="dzn-golden-hour-overview"><div class="dzn-panel__head"><div><h2>Coverage Clock</h2></div></div>';
        if (current_user_can('dzn_view_booking_requests')) AcademyCoverageController::renderAtlas('dzn-academy-dashboard');
        else echo '<p class="dzn-empty">Coverage requires booking-request visibility.</p>';
        echo '</section>';
    }

    /** The single Academy clock resolved from the saved policy. */
    private static function academyTimezoneIdentifier(): string {
        return AcademyClock::identifier();
    }

    private static function academyTimezone(): \DateTimeZone {
        return AcademyClock::timezone();
    }

    private static function scheduleUtcInstant(string $value): ?\DateTimeImmutable {
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) !== 1) return null;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) return null;
        return $date;
    }

    private static function validScheduleTimezone(string $timezone): bool {
        if ($timezone === '') return false;
        try { new \DateTimeZone($timezone); return true; } catch (\Throwable) { return false; }
    }



}
