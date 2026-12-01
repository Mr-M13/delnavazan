<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Admin\AcademyDashboardScreen;
use Delnavazan\Platform\Admin\View\EnrolmentWorkspaceView;
use Delnavazan\Platform\Core\Application\AcademyClock;
use Delnavazan\Platform\Core\Application\AcademyDashboardReadService;
use Delnavazan\Platform\Core\Application\AcademyJourneyReadService;
use Delnavazan\Platform\Core\Application\CoreReadService;
use Delnavazan\Platform\Core\Application\EnrolmentWorkspaceReadService;
use Delnavazan\Platform\Core\Application\LessonOperationsReadService;
use Delnavazan\Platform\Core\Application\NotificationDiagnosticsReadService;
use Delnavazan\Platform\Core\Application\NotificationRule;
use Delnavazan\Platform\Core\Application\PostIntroAttentionReadService;
use Delnavazan\Platform\Core\Application\Finance\OperationalCashRule;
use Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney;
use Delnavazan\Platform\Core\Infrastructure\Repository\BookingAllocationRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;
use Delnavazan\Platform\Integrations\GoogleWorkspace\MeetAdministratorClassroomService;

/**
 * Read-only academy operations dashboard. It joins canonical/authoritative
 * projections only and deep-links to their existing command owners; this screen
 * never becomes a second writer.
 */
final class AcademyOperationsController {
    private const CAP = 'dzn_view_booking_requests';
    private const PAGE = 'dzn-academy-dashboard';

    /** @var array<string,mixed>|null */
    private static ?array $classCache = null;

    /** @var list<array<string,mixed>>|null */
    private static ?array $pendingCache = null;

    /** @var list<array<string,mixed>>|null One row per introductory request with an open Teacher offer. */
    private static ?array $introResponseCache = null;

    /** @var array<string,array<string,mixed>> */
    private static array $classroomCache = array();

    /** @var array<int,array{offer_count:int,offered_teacher_count:int,response_deadline_at:?string,response_offer_sequence:?int}> */
    private static array $offerSummaryCache = array();

    /** @var string|null Academy civil date used to decide whether a row needs its date. */
    private static ?string $academyTodayCache = null;

    public static function screen(): void {
        if (!current_user_can(self::CAP)) wp_die('Forbidden', 403);
        $summary = (new AcademyDashboardReadService())->summary();
        echo '<div class="wrap dzn-academy-dashboard">';
        // The Overview answers one question: what needs an administrator now. Classes and
        // introductory bookings are worked in Enrolment, and money is worked in Finance, so
        // those panels are no longer repeated here. The introductory requests that are still
        // inside a Teacher acceptance window are part of the attention inbox instead.
        if (AcademyDashboardScreen::shows('actions')) self::pendingActions($summary);
        if (AcademyDashboardScreen::shows('coverage')) self::coveragePanel();
        if (current_user_can(Menu::ENROLMENT_WORKSPACE_CAP)) EnrolmentWorkspaceView::modal();
        echo '</div>';
    }

    private static function hero(): void {
        $today = wp_date('l, j F Y');
        echo '<header class="dzn-dash-hero">';
        echo '<div><p class="dzn-dash-eyebrow">Delnavazan operations</p>';
        echo '<h1>Overview</h1>';
        echo '<p>Today’s work is collected here. Review the next action for each learner journey, then open the existing operational screen to complete it. The authorised path is booking → coordination and reviewed identity → accepted Service Arrangement → Enrolment → Teacher Assignment → Term and Lessons.</p></div>';
        echo '<div class="dzn-dash-hero__side"><span class="dzn-dash-date">' . esc_html($today) . '</span>';
        if (current_user_can('dzn_manage_lessons')) echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=dzn-lesson')) . '">Open classes</a>';
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=dzn-enrolment-workspace&type=intro')) . '">Review bookings</a>';
        echo '</div></header>';
    }

    /**
     * Seven-category overview navigation. Each category is an existing dashboard section or
     * authority; this strip is a table of contents, never a second navigation authority.
     */
    private static function overviewCategories(): void {
        $categories = array(
            'actions' => array('Today', 'Decisions waiting now', '#dzn-pending-work'),
            'schedule' => array('Classes', 'Today’s classes and classroom actions', '#dzn-academy-today-upcoming'),
            'pipeline' => array('Learners', 'Open learner journeys', '#dzn-pipeline'),
            'activity' => array('Activity', 'Bookings and completed classes', '#dzn-activity'),
            'finance' => array('Finance', 'Manual balances and monthly payments', '#dzn-finance'),
            'coverage' => array('Coverage', 'Golden-hour coverage and gaps', '#dzn-golden-hour-overview'),
            'queue' => array('Journeys', 'Search the learner queue', '#dzn-journey-queue'),
        );
        $visible = array();
        foreach ($categories as $key => [$label, $description, $anchor]) {
            if (AcademyDashboardScreen::shows($key)) $visible[] = array($label, $description, $anchor);
        }
        if (!$visible) return;
        echo '<nav class="dzn-dash-categories" aria-label="Overview categories"><span class="dzn-dash-categories__label">Overview</span>';
        foreach ($visible as [$label, $description, $anchor]) {
            echo '<a class="dzn-dash-category" href="' . esc_url($anchor) . '"><strong>' . esc_html($label) . '</strong><span>' . esc_html($description) . '</span></a>';
        }
        echo '</nav>';
    }

    private static function quickActions(): void {
        $actions = array();
        if (current_user_can('dzn_manage_students')) $actions[] = array('Add student', 'dzn-student', array(), '');
        if (current_user_can(Menu::TEACHER_ONBOARDING_CAP)) $actions[] = array('Teacher onboarding', 'dzn-teachers-menu', array('view' => 'onboarding'), 'teacher-onboarding');
        if (current_user_can('dzn_manage_lessons')) $actions[] = array('Issue class', 'dzn-lesson', array(), '');
        if (current_user_can('dzn_manage_finance_statements')) $actions[] = array('Issue statement', 'dzn-finance', array('tab' => 'statements'), 'teacher-statements');
        if (current_user_can('dzn_manage_lessons')) $actions[] = array('Class resolutions', 'dzn-lesson', array('class_queue' => 'resolutions'), '');
        if (current_user_can(Menu::ENROLMENT_WORKSPACE_CAP)) $actions[] = array('Enrolment resolutions', 'dzn-enrolment-workspace', array('view' => 'resolutions'), '');
        if (!$actions) return;
        echo '<section class="dzn-panel"><div class="dzn-panel__head"><div><h2>Quick actions</h2><p>Start the tasks that are available to your account.</p></div></div><div class="dzn-quick">';
        foreach ($actions as [$label, $page, $args, $anchor]) {
            $url = add_query_arg(array_merge(array('page' => $page), $args), admin_url('admin.php'));
            if ($anchor !== '') $url .= '#' . $anchor;
            echo '<a href="' . esc_url($url) . '"><span class="dzn-quick__plus" aria-hidden="true">+</span>' . esc_html($label) . '</a>';
        }
        echo '</div></section>';
    }

    private static function kpiCards(array $summary): void {
        $counts = $summary['counts'];
        $classes = self::classSnapshot();
        $pending = self::pendingActionItems($summary);
        $actionCount = 0;
        foreach ($pending as $item) $actionCount += (int) $item['count'];
        $cards = array(
            array('Active students', $counts['students'] ?? null, 'Student directory', 'dzn-student'),
            array('Active teachers', $counts['teachers'] ?? null, 'Teacher overview', 'dzn-teachers-menu'),
            array('Active enrolments', $counts['enrolments'] ?? null, 'Bookings & enrolments', 'dzn-enrolment-workspace'),
            array('Open bookings', $counts['bookings'] ?? null, 'Intro requests', 'dzn-enrolment-workspace', array('type' => 'intro')),
            array('Today’s classes', $classes['available'] ? count($classes['today']) : null, 'Classes & schedules', 'dzn-lesson'),
            array('Open action items', $actionCount, 'Review below', '#dzn-pending-work'),
        );
        echo '<div class="dzn-kpi-grid">';
        foreach ($cards as $card) {
            [$label, $value, $hint, $target] = $card;
            $isLink = $value !== null && !str_starts_with($target, '#');
            $tag = $isLink ? 'a' : 'div';
            $targetUrl = admin_url('admin.php?page=' . rawurlencode($target));
            if (!empty($card[4])) $targetUrl = add_query_arg($card[4], $targetUrl);
            $href = $isLink ? ' href="' . esc_url($targetUrl) . '"' : '';
            $classes = 'dzn-kpi' . ($value === null ? ' dzn-kpi--restricted' : '') . ($label === 'Open action items' && $actionCount > 0 ? ' dzn-kpi--attention' : '');
            echo '<' . $tag . ' class="' . esc_attr($classes) . '"' . $href . '>';
            echo '<span class="dzn-kpi__label">' . esc_html($label) . '</span>';
            echo '<span class="dzn-kpi__value">' . ($value === null ? '—' : esc_html(number_format_i18n((int) $value))) . '</span>';
            echo '<span class="dzn-kpi__hint">' . ($value === null ? 'No access for this account' : esc_html($hint)) . '</span>';
            echo '</' . $tag . '>';
        }
        echo '</div>';
    }

    private static function pipelinePanel(array $summary): void {
        $pipeline = $summary['pipeline'];
        $total = max(1, (int) $summary['pipeline_total']);
        echo '<section class="dzn-panel" id="dzn-pipeline"><div class="dzn-panel__head"><div><h2>Learner pipeline</h2><p>Open learner journeys by the next stage that needs work. Select a stage to filter the queue.</p></div><a class="dzn-panel__link" href="' . esc_url(add_query_arg(array('page' => self::PAGE, 'stage' => 'needs_action'), admin_url('admin.php'))) . '">Action queue →</a></div>';
        if ((int) $summary['pipeline_total'] < 1) {
            echo '<p class="dzn-empty">No submitted learner journeys are waiting in the pipeline.</p></section>';
            return;
        }
        echo '<div class="dzn-pipeline">';
        foreach (AcademyJourneyReadService::PIPELINE_STAGES as $key => $label) {
            $count = (int) ($pipeline[$key] ?? 0);
            $width = max(0, min(100, (int) round(($count / $total) * 100)));
            $url = add_query_arg(array('page' => self::PAGE, 'stage' => $key), admin_url('admin.php'));
            echo '<a class="dzn-pipeline__row" href="' . esc_url($url) . '"><span class="dzn-pipeline__label">' . esc_html($label) . '</span><span class="dzn-pipeline__track"><span class="dzn-pipeline__fill" style="inline-size:' . $width . '%"></span></span><span class="dzn-pipeline__count">' . esc_html(number_format_i18n($count)) . '</span></a>';
        }
        echo '</div></section>';
    }

    /**
     * The attention inbox: every open administrator task, bundled by the nature of the work.
     *
     * This is the whole Overview now. An operator opens Delnavazan to see what only they can
     * move forward, so anything another party already owns is labelled “Waiting” and never
     * reads as an instruction. Records are only summarised here; the card, the row and the
     * button all open the existing authority that completes the work.
     */
    private static function pendingActions(array $summary): void {
        $items = array_values(array_filter(self::pendingActionItems($summary), static fn(array $item): bool => (int) $item['count'] > 0));
        $introCount = count(self::introResponseRequests());
        $total = 0;
        $urgentTotal = 0;
        $grouped = array();
        foreach ($items as $item) {
            $total += (int) $item['count'];
            if (!empty($item['urgent'])) $urgentTotal += (int) $item['count'];
            $grouped[(string) $item['area']][] = $item;
        }
        // An unanswered Teacher offer is administrator work until the Teacher answers it, so it
        // joins the learners bundle and the open totals.
        if ($introCount > 0) {
            $total += $introCount;
            $urgentTotal += $introCount;
        }
        $waitingTotal = max(0, $total - $urgentTotal);
        echo '<section class="dzn-panel dzn-attention" id="dzn-pending-work"><div class="dzn-panel__head"><div><h2>Needs Attention</h2><p>Every open administrator task, bundled by the nature of the work. Each card opens the existing authority that resolves it; nothing is repeated from Enrolment or Finance.</p></div>';
        if ($total > 0) echo '<span class="dzn-badge dzn-badge--red">' . esc_html(number_format_i18n($total)) . ' open</span>';
        echo '</div>';
        if ($total < 1) {
            echo '<p class="dzn-all-clear"><span aria-hidden="true">✓</span> No administrator task is waiting in your work areas.</p></section>';
            return;
        }
        echo '<div class="dzn-attention-summary"><div class="dzn-attention-summary__stats">';
        self::attentionStat('Open', $total, 'across every work area');
        self::attentionStat('Needs attention now', $urgentTotal, 'a decision or command is waiting', true);
        self::attentionStat('Waiting', $waitingTotal, 'on a party or a later date');
        echo '</div><nav class="dzn-attention-summary__chips" aria-label="Jump to an attention area">';
        foreach (self::attentionAreas() as $areaKey => $areaLabel) {
            $areaTotal = $areaKey === 'learners' ? $introCount : 0;
            $areaUrgent = $areaKey === 'learners' ? $introCount : 0;
            foreach ((array) ($grouped[$areaKey] ?? array()) as $item) {
                $areaTotal += (int) $item['count'];
                if (!empty($item['urgent'])) $areaUrgent += (int) $item['count'];
            }
            if ($areaTotal < 1) continue;
            echo '<a class="dzn-attention-chip' . ($areaUrgent > 0 ? ' is-urgent' : '') . '" href="#dzn-attention-' . esc_attr($areaKey) . '">' . esc_html($areaLabel) . ' <strong>' . esc_html(number_format_i18n($areaTotal)) . '</strong></a>';
        }
        echo '</nav></div>';
        foreach (self::attentionAreas() as $areaKey => $areaLabel) {
            $areaItems = array_values((array) ($grouped[$areaKey] ?? array()));
            $hasIntroRequests = $areaKey === 'learners' && $introCount > 0;
            if (!$areaItems && !$hasIntroRequests) continue;
            usort($areaItems, static function (array $a, array $b): int {
                $aUrgent = empty($a['urgent']) ? 0 : 1;
                $bUrgent = empty($b['urgent']) ? 0 : 1;
                if ($aUrgent !== $bUrgent) return $bUrgent <=> $aUrgent;
                return (int) $b['count'] <=> (int) $a['count'];
            });
            $areaTotal = $hasIntroRequests ? $introCount : 0;
            $areaUrgent = $hasIntroRequests ? $introCount : 0;
            foreach ($areaItems as $item) {
                $areaTotal += (int) $item['count'];
                if (!empty($item['urgent'])) $areaUrgent += (int) $item['count'];
            }
            echo '<details class="dzn-attention-group" id="dzn-attention-' . esc_attr($areaKey) . '"' . ($areaUrgent > 0 ? ' open' : '') . '><summary class="dzn-attention-group__title"><span class="dzn-attention-group__name">' . esc_html($areaLabel) . '</span><span class="dzn-badge dzn-badge--gold">' . esc_html(number_format_i18n($areaTotal)) . '</span><span class="dzn-attention-group__urgent' . ($areaUrgent > 0 ? '' : ' is-waiting') . '">' . ($areaUrgent > 0 ? esc_html(number_format_i18n($areaUrgent)) . ' need attention' : 'Waiting') . '</span></summary><div class="dzn-attention-group__body"><p class="dzn-attention-group__description">' . esc_html(self::attentionAreaDescription((string) $areaKey)) . '</p>';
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

    /** One headline number for the attention summary. */
    private static function attentionStat(string $label, int $value, string $hint, bool $urgent = false): void {
        echo '<div class="dzn-attention-stat' . ($urgent && $value > 0 ? ' is-urgent' : '') . '"><span>' . esc_html($label) . '</span><strong>' . esc_html(number_format_i18n($value)) . '</strong><small>' . esc_html($hint) . '</small></div>';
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
        echo '<article class="dzn-action-card' . (!empty($item['urgent']) ? ' is-urgent' : '') . '"><div class="dzn-action-card__top"><span class="dzn-action-card__count">' . esc_html(number_format_i18n((int) $item['count'])) . '</span><span class="dzn-badge' . (!empty($item['urgent']) ? ' dzn-badge--red' : ' dzn-badge--gold') . '">' . (!empty($item['urgent']) ? 'Needs attention' : 'Waiting') . '</span></div><h3>' . esc_html($item['label']) . '</h3><p>' . esc_html($item['description']) . '</p>';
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
        echo '<a class="button' . (!empty($item['urgent']) ? ' button-primary' : '') . '" href="' . esc_url($url) . '">' . esc_html($item['action']) . '</a></article>';
    }

    /** @return list<array{area:string,label:string,count:int,page:string,action:string,args:array<string,mixed>,description:string,urgent:bool,anchor:string,details?:list<array<string,mixed>>}> */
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
                'intro_booked' => array(
                    'label' => 'Introductions booked',
                    'action' => 'Open the Enrolment desk',
                    'description' => 'A confirmed introductory lesson is booked and waiting to be delivered. Record the outcome afterwards; the payment step and the term follow from it. Nothing is missing now.',
                    'urgent' => false,
                    'anchor' => '',
                    'page' => 'dzn-enrolment-desk',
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
                if ($stage === 'intro_booked') {
                    $page   = 'dzn-enrolment-desk';
                    $args   = array();
                    $anchor = '';
                } elseif ($count === 1 && count($details) === 1) {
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
            $state = self::classSnapshot();
            $ready = 0;
            $review = 0;
            foreach ((array) ($state['attention'] ?? array()) as $row) {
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
            $count = (int) $wpdb->get_var("SELECT COUNT(DISTINCT c.id) FROM {$p}canonical_attendance_cases c INNER JOIN {$p}canonical_attendance_evidence e ON e.case_id=c.id LEFT JOIN {$p}canonical_lesson_schedule_versions v ON v.id=c.schedule_version_id AND v.lesson_id=c.lesson_id WHERE c.state IN ('open','ready_for_review','settlement_pending') AND e.source_kind='student' AND (v.id IS NULL OR (v.applicable_slot=1 AND v.superseded_at IS NULL)) AND NOT EXISTS (SELECT 1 FROM {$p}lesson_reschedule_proposals rp WHERE rp.lesson_id=c.lesson_id AND rp.created_at>=c.created_at AND (rp.state IN ('committing','accepted') OR (rp.state='pending' AND (rp.expires_at IS NULL OR rp.expires_at>UTC_TIMESTAMP()))))");
            $items[] = array('area' => 'classes', 'label' => 'Absence reports needing administrator review', 'count' => $count, 'page' => 'dzn-attendance-review', 'action' => 'Review attendance', 'args' => array(), 'description' => 'No active Teacher/Student replacement is resolving these reports. Exhausted allowances and disputed outcomes are included.', 'urgent' => $count > 0, 'anchor' => '');
        }
        if (current_user_can('dzn_view_payment_execution_authority')) {
            $paymentsPending = (int) ($finance['payments_pending'] ?? 0);
            $items[] = array('area' => 'finance', 'label' => 'Checkout payments awaiting an outcome', 'count' => $paymentsPending, 'page' => 'dzn-finance', 'action' => 'Review payments', 'args' => array('tab' => 'payments'), 'description' => 'A Checkout session is creating or open and has not produced a settled result.', 'urgent' => false, 'anchor' => '');
            $overdue = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}commercial_offer_obligations obligation INNER JOIN {$p}commercial_offers offer_row ON offer_row.id=obligation.offer_id LEFT JOIN {$p}commercial_obligation_settlements settlement ON settlement.obligation_id=obligation.id WHERE settlement.id IS NULL AND obligation.amount_minor>0 AND obligation.due_at IS NOT NULL AND obligation.due_at<UTC_TIMESTAMP() AND (offer_row.state='accepted' OR (offer_row.state='issued' AND (offer_row.expires_at IS NULL OR offer_row.expires_at>UTC_TIMESTAMP())))");
            $items[] = array('area' => 'finance', 'label' => 'Overdue payment obligations', 'count' => $overdue, 'page' => 'dzn-finance', 'action' => 'Open outstanding payments', 'args' => array('tab' => 'payments'), 'description' => 'An accepted or issued offer has an instalment past its due date without a recorded settlement.', 'urgent' => $overdue > 0, 'anchor' => 'outstanding-payments');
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
            try {
                $report = (new NotificationDiagnosticsReadService())->report();
            } catch (\Throwable) {
                $report = array();
            }
            $attention = self::notificationAttention($report);
            $items[] = array('area' => 'platform', 'label' => 'Notification delivery failures', 'count' => $attention['count'], 'page' => $attention['page'], 'action' => 'Open notification diagnostics', 'args' => $attention['args'], 'description' => 'A notification exhausted its retries, lost its lease, a queued event has no registered route, or a queue row points at a missing record. Each class below names the surface that resolves it; a provider hand-off is never reported as delivery.', 'urgent' => $attention['count'] > 0, 'anchor' => '', 'details' => $attention['details']);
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
     * @return array{count:int,page:string,args:array<string,mixed>,details:list<array<string,mixed>>}
     */
    private static function notificationAttention(array $report): array {
        $canDiagnostics = current_user_can('dzn_view_diagnostics') || current_user_can('manage_options');
        $page = $canDiagnostics ? 'dzn-system-health' : 'dzn-notifications';
        $args = $canDiagnostics ? array('component' => 'notifications') : array();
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
        return array('count' => $count, 'page' => $page, 'args' => $args, 'details' => $details);
    }

    /** Today’s classes only, using the Academy timezone and authoritative class facts. */
    private static function todayClasses(): void {
        $state = self::classSnapshot();
        if (!$state['available']) return;
        if (!empty($_GET['classroom_status'])) self::classroomNotice((string) $_GET['classroom_status']);
        if (!empty($_GET['class_action_status'])) self::classActionNotice((string) $_GET['class_action_status'], (string) ($_GET['class_action_message'] ?? ''));
        echo '<section class="dzn-panel dzn-today-classes" id="dzn-academy-today-upcoming"><div class="dzn-panel__head"><div><h2>Today’s classes</h2><p>Only classes scheduled today in the academy timezone. The Academy time is shown first and the class’s own timezone beneath it, so both clocks stay readable without conversion. Each row uses the canonical schedule, Term, completion and replacement records. Future classes remain in Enrolment. A class leaves this list as soon as its delivery or attendance is recorded; the record itself stays in Enrolment.</p></div><a class="dzn-panel__link" href="' . esc_url(admin_url('admin.php?page=dzn-enrolment-workspace')) . '">Open all classes →</a></div>';
        if (!AcademyClock::recorded()) echo '<p class="dzn-settings-meta dzn-academy-clock-source">Academy clock: <bdi>' . esc_html(AcademyClock::identifier()) . '</bdi> inherited from the WordPress site timezone — no Academy time zone is recorded. <a href="' . esc_url(admin_url('admin.php?page=' . PoliciesController::MENU_SLUG . '#academy-clock')) . '">Record the Academy time zone</a>.</p>';
        if (!$state['today']) {
            echo '<p class="dzn-empty">No classes are scheduled for today in the academy timezone.</p></section>';
            return;
        }
        echo '<ul class="dzn-list dzn-class-list">';
        foreach (array_slice($state['today'], 0, 12) as $row) self::classRow($row);
        echo '</ul></section>';
    }

    /** Upcoming confirmed introductory bookings from the canonical class projection. */
    private static function scheduledIntroClasses(): void {
        $state = self::classSnapshot();
        if (!$state['available']) return;
        $now = current_time('timestamp', true);
        $rows = array_values(array_filter($state['rows'], static function (object $row) use ($now): bool {
            if (($row->record_model ?? '') !== 'confirmed_intro_booking_v1') return false;
            $instant = self::scheduleUtcInstant((string) ($row->schedule_starts_at_utc ?? ''));
            return $instant !== null && $instant->getTimestamp() >= $now;
        }));
        usort($rows, static fn(object $a, object $b): int => strcmp((string) ($a->schedule_starts_at_utc ?? ''), (string) ($b->schedule_starts_at_utc ?? '')));
        echo '<section class="dzn-panel" id="dzn-scheduled-intros"><div class="dzn-panel__head"><h2>Scheduled Introductory Classes</h2></div>';
        if (!$rows) {
            echo '<p class="dzn-empty">No upcoming introductory classes are scheduled.</p></section>';
            return;
        }
        echo '<ul class="dzn-list dzn-class-list">';
        foreach (array_slice($rows, 0, 12) as $row) self::classRow($row);
        echo '</ul></section>';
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

    private static function classroomNotice(string $status): void {
        $status = sanitize_key($status);
        if (!in_array($status, array('livekit_unavailable', 'meet_unavailable'), true)) return;
        echo '<div class="notice notice-error inline"><p>The Google Meet classroom could not be opened. Its provisioning state is shown below; no link was invented.</p></div>';
    }

    private static function classActionNotice(string $status, string $message = ''): void {
        $status = sanitize_key($status);
        $messages = array(
            'attendance_confirmed' => array('success', 'The class attendance decision was recorded through the canonical attendance authority.'),
            'schedule_changed' => array('success', 'The class time was changed through the canonical schedule authority.'),
            'attendance_error' => array('error', 'The attendance decision was refused or conflicted with a newer canonical fact. Refresh and review the class before retrying.'),
            'schedule_error' => array('error', 'The class time was refused by the canonical schedule validation. Refresh and review the current schedule before retrying.'),
        );
        if (!isset($messages[$status])) return;
        echo '<div class="notice notice-' . esc_attr($messages[$status][0]) . ' inline"><p>' . esc_html($messages[$status][1]) . '</p></div>';
    }

    /** One compact class row with authoritative details and contextual administrator actions. */
    private static function classRow(object $row): void {
        $url = self::classUrl($row);
        $action = ($row->record_model ?? '') === 'confirmed_intro_booking_v1' ? 'Open booking' : 'Open class';
        $clock = self::classClock($row);
        $classroom = self::classroomContext($row);
        $instrument = (string) ($row->instrument_name ?: $row->course_name ?: 'Instrument unavailable');
        $teacher = (string) ($row->teacher_name ?: 'Teacher unavailable');
        $student = (string) ($row->student_name ?: $row->course_name ?: 'Student unavailable');
        $term = (string) ($row->term_label ?? 'Unavailable');
        $completed = $row->completed_class_count ?? null;
        $remaining = $row->remaining_class_count ?? null;
        $replacement = $row->replacement_remaining ?? null;
        $offeredTeacherCount = ($row->record_model ?? '') === 'confirmed_intro_booking_v1' && (int) ($row->booking_request_id ?? 0) > 0
            ? (int) (self::offerSummary((int) $row->booking_request_id)['offered_teacher_count'] ?? 0)
            : null;
        echo '<li class="dzn-list__item dzn-class-list__item"><span class="dzn-list__time"' . ($clock['title'] !== '' ? ' title="' . esc_attr($clock['title']) . '"' : '') . '><bdi>' . esc_html($clock['time']) . '</bdi>' . ($clock['zone'] !== '' ? '<small>' . esc_html($clock['zone']) . '</small>' : '') . ($clock['local'] !== '' ? '<small class="dzn-list__time-local">' . esc_html($clock['local']) . '</small>' : '') . '</span><span class="dzn-list__body"><a class="dzn-list__title" data-dzn-class-admin data-dzn-class-admin-label="' . esc_attr($student) . '" href="' . esc_url($url) . '">' . esc_html($student) . '</a><span class="dzn-list__meta">' . esc_html($instrument) . ' · ' . esc_html($teacher) . '</span><span class="dzn-class-facts"><span><b>' . ($completed === null ? '—' : esc_html((string) (int) $completed)) . '</b> completed</span><span><b>' . ($remaining === null ? '—' : esc_html((string) (int) $remaining)) . '</b> remaining</span><span><b>' . ($replacement === null ? '—' : esc_html((string) (int) $replacement)) . '</b> replacements left</span>' . ($offeredTeacherCount !== null ? '<span><b>' . esc_html(number_format_i18n($offeredTeacherCount)) . '</b> Teachers offered</span>' : '') . '<span><b>' . esc_html($term) . '</b></span></span><span class="dzn-class-list__state"><span class="dzn-badge dzn-badge--teal">' . esc_html((string) $row->class_status) . '</span><span class="dzn-class-state dzn-class-state--' . esc_attr(self::classroomStateTone($classroom)) . '">Classroom: ' . esc_html(self::livekitStateLabel($classroom)) . ' · Co-host: ' . esc_html((string) ($classroom['cohost_state'] ?? 'pending')) . '</span><span class="dzn-class-state dzn-class-state--' . (!empty($classroom['meet_available']) ? 'ready' : 'missing') . '">Meet: ' . (!empty($classroom['meet_available']) ? 'provisioned' : 'not provisioned') . '</span></span></span><div class="dzn-list__action"><a class="button button-small" data-dzn-class-admin data-dzn-class-admin-label="' . esc_attr($student) . '" href="' . esc_url($url) . '">' . esc_html($action) . '</a>';
        echo '<details class="dzn-class-actions"><summary class="button button-small">Classroom &amp; actions</summary><div class="dzn-class-actions__panel">';
        if (!empty($classroom['meet_available'])) {
            echo '<form method="post" target="_blank" rel="noopener noreferrer" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-class-actions__form">';
            wp_nonce_field('dzn_admin_meet_class');
            echo '<input type="hidden" name="action" value="dzn_admin_meet_class"><input type="hidden" name="kind" value="' . esc_attr((string) $classroom['kind']) . '">';
            if (($classroom['kind'] ?? '') === 'booking') echo '<input type="hidden" name="confirmation_uid" value="' . esc_attr((string) $classroom['confirmation_uid']) . '">';
            else echo '<input type="hidden" name="lesson_id" value="' . esc_attr((string) $classroom['lesson_id']) . '">';
            echo '<button class="button button-primary button-small" type="submit">Join Class</button></form>';
        } else {
            echo '<p class="dzn-class-actions__unavailable">' . esc_html(self::livekitUnavailableMessage($classroom)) . '</p>';
        }
        if (!empty($classroom['student_entry_url'])) {
            echo '<button type="button" class="button button-small" data-dzn-copy="' . esc_attr((string) $classroom['student_entry_url']) . '">Copy student link</button>';
        }
        if (!empty($classroom['teacher_entry_url'])) {
            echo '<button type="button" class="button button-small" data-dzn-copy="' . esc_attr((string) $classroom['teacher_entry_url']) . '">Copy teacher link</button>';
        }
        if (!empty($classroom['student_entry_url']) || !empty($classroom['teacher_entry_url'])) {
            echo '<p class="dzn-class-actions__unavailable">Copied participant links open the normal portal and still require sign-in, identity checks and the participant joining window.</p>';
        }
        if (!empty($classroom['meet_available'])) {
            echo '<form method="post" target="_blank" rel="noopener noreferrer" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-class-actions__form">';
            wp_nonce_field('dzn_admin_classroom_meet');
            echo '<input type="hidden" name="action" value="dzn_admin_classroom_meet"><input type="hidden" name="meet_kind" value="' . esc_attr((string) $classroom['kind']) . '">';
            if (($classroom['kind'] ?? '') === 'booking') echo '<input type="hidden" name="confirmation_uid" value="' . esc_attr((string) $classroom['confirmation_uid']) . '">';
            else echo '<input type="hidden" name="lesson_id" value="' . esc_attr((string) $classroom['lesson_id']) . '">';
            echo '<button class="button button-small" type="submit">Open Google Meet</button></form>';
            echo '<button type="button" class="button button-small" data-dzn-meet-copy data-kind="' . esc_attr((string) $classroom['kind']) . '"' . (($classroom['kind'] ?? '') === 'booking' ? ' data-confirmation-uid="' . esc_attr((string) $classroom['confirmation_uid']) . '"' : ' data-lesson-id="' . esc_attr((string) $classroom['lesson_id']) . '"') . ' data-endpoint="' . esc_url(rest_url('delnavazan-platform/v1/admin/classroom/meet-link')) . '" data-nonce="' . esc_attr(wp_create_nonce('wp_rest')) . '">Copy Meet link</button>';
        }
        if ((string) ($row->record_model ?? '') === 'canonical_term_lesson_v1') {
            self::attendanceAction($row);
            self::scheduleChangeAction($row);
        }
        echo '<a class="button button-small" data-dzn-class-admin data-dzn-class-admin-label="' . esc_attr($student) . '" href="' . esc_url($url) . '">' . esc_html($action) . '</a>';
        echo '<p class="dzn-class-actions__status" role="status" aria-live="polite"></p>';
        echo '</div></details></div></li>';
    }

    /** Contextual canonical attendance confirmation. Joining Google Meet is never used as evidence. */
    private static function attendanceAction(object $row): void {
        if (!empty($row->attendance_action_available)) {
            echo '<details class="dzn-class-op"><summary>Mark attended</summary><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-class-op__form">';
            wp_nonce_field('dzn_academy_mark_attended');
            echo '<input type="hidden" name="action" value="dzn_academy_mark_attended"><input type="hidden" name="lesson_id" value="' . esc_attr((string) (int) $row->id) . '"><input type="hidden" name="schedule_version_id" value="' . esc_attr((string) (int) ($row->schedule_version_id ?? 0)) . '"><input type="hidden" name="idempotency_key" value="' . esc_attr(wp_generate_uuid4()) . '"><input type="hidden" name="evidence_channel" value="staff_record"><input type="hidden" name="evidence_at" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '">';
            echo '<label>Evidence reference<input type="text" name="evidence_reference" required maxlength="191" placeholder="Attendance note or support reference"></label><button class="button button-primary button-small" type="submit">Record attended</button><p class="dzn-class-actions__unavailable">Records explicit administrator evidence and applies the canonical attendance decision. It does not use Meet presence as proof.</p></form></details>';
            return;
        }
        if (current_user_can('dzn_manage_canonical_attendance_review')) {
            echo '<p class="dzn-class-actions__unavailable">Attendance confirmation is available after the class ends and while the class is still authorised.</p>';
        }
    }

    /** Contextual canonical schedule change. */
    private static function scheduleChangeAction(object $row): void {
        if (empty($row->schedule_action_available)) {
            if (current_user_can('dzn_manage_canonical_lesson_schedules')) echo '<p class="dzn-class-actions__unavailable">A current canonical schedule and Teacher Assignment are required before the time can be changed.</p>';
            return;
        }
        $timezone = (string) ($row->schedule_timezone ?: 'UTC');
        echo '<details class="dzn-class-op"><summary>Change class time</summary><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="dzn-class-op__form">';
        wp_nonce_field('dzn_academy_reschedule_class');
        echo '<input type="hidden" name="action" value="dzn_academy_reschedule_class"><input type="hidden" name="lesson_id" value="' . esc_attr((string) (int) $row->id) . '"><input type="hidden" name="expected_assignment_id" value="' . esc_attr((string) (int) ($row->schedule_assignment_id ?? 0)) . '"><input type="hidden" name="expected_schedule_version_id" value="' . esc_attr((string) (int) ($row->schedule_version_id ?? 0)) . '"><input type="hidden" name="idempotency_key" value="' . esc_attr(wp_generate_uuid4()) . '"><input type="hidden" name="evidence_channel" value="staff_record"><input type="hidden" name="evidence_at" value="' . esc_attr(gmdate('Y-m-d H:i:s')) . '">';
        echo '<label>Time zone<input type="text" name="schedule_timezone" required value="' . esc_attr($timezone) . '"></label><label>Local date<input type="date" name="local_wall_date" required value="' . esc_attr((string) ($row->local_wall_date ?? '')) . '"></label><label>Local start time<input type="text" name="local_wall_time" required value="' . esc_attr(substr((string) ($row->local_wall_time ?? ''), 0, 8)) . '" placeholder="HH:MM:SS"></label><label>Reason code<input type="text" name="reason_code" required maxlength="64" placeholder="operator_reschedule"></label><label>Evidence reference<input type="text" name="evidence_reference" required maxlength="191"></label><button class="button button-primary button-small" type="submit">Revise class time</button><p class="dzn-class-actions__unavailable">Uses the existing canonical schedule validation, capacity, notification and audit path.</p></form></details>';
    }

    /** @return array<string,mixed> */
    private static function classroomContext(object $row): array {
        $model = (string) ($row->record_model ?? '');
        $key = $model === 'confirmed_intro_booking_v1'
            ? 'booking:' . (string) ($row->confirmation_uid ?? '')
            : 'lesson:' . (int) ($row->id ?? 0);
        if (isset(self::$classroomCache[$key])) return self::$classroomCache[$key];
        $service = new MeetAdministratorClassroomService();
        try {
            if ($model === 'confirmed_intro_booking_v1') {
                $context = $service->forBooking((string) ($row->confirmation_uid ?? ''));
            } elseif ($model === 'canonical_term_lesson_v1') {
                $context = $service->forLesson((int) ($row->id ?? 0));
            } else {
                $context = array(
                    'kind' => 'lesson',
                    'state' => 'not_supported',
                    'available' => false,
                    'livekit_available' => false,
                    'meet_available' => false,
                    'lesson_id' => (int) ($row->id ?? 0),
                    'confirmation_uid' => '',
                );
            }
        } catch (\Throwable) {
            $context = array('state' => 'unavailable', 'livekit_available' => false, 'meet_available' => false, 'kind' => $model === 'confirmed_intro_booking_v1' ? 'booking' : 'lesson', 'lesson_id' => (int) ($row->id ?? 0), 'confirmation_uid' => (string) ($row->confirmation_uid ?? ''));
        }
        self::$classroomCache[$key] = $context;
        return $context;
    }

    private static function classroomStateTone(array $context): string {
        if (!empty($context['livekit_available'])) return 'ready';
        return in_array((string) ($context['state'] ?? ''), array('missing_schedule', 'not_joinable', 'not_supported', 'unavailable', 'not_found'), true) ? 'missing' : 'pending';
    }

    private static function livekitStateLabel(array $context): string {
        if (!empty($context['livekit_available'])) return 'ready';
        return match ((string) ($context['state'] ?? 'unavailable')) {
            'missing_schedule' => 'schedule required',
            'not_joinable' => 'not joinable',
            'not_supported' => 'not available for this class type',
            'not_found' => 'not provisioned',
            'blocked' => 'co-host blocked',
            default => 'unavailable',
        };
    }

    private static function livekitUnavailableMessage(array $context): string {
        return match ((string) ($context['state'] ?? 'unavailable')) {
            'missing_schedule' => 'Google Meet needs a current class schedule before an administrator can test it. Open the class to schedule it.',
            'not_joinable' => 'This class is not in an authorised state, so the Meet classroom cannot be opened.',
            'not_supported' => 'The Meet classroom is available for canonical term lessons and confirmed introductory bookings only.',
            'not_found' => 'No classroom resource is provisioned yet. Use the existing class or booking workflow to provision it.',
            default => 'The classroom provisioning state could not be read. No link was invented.',
        };
    }

    /** @return array{available:bool,today:list<object>,upcoming:list<object>,attention:list<object>,rows:list<object>} */
    private static function classSnapshot(): array {
        if (self::$classCache !== null) return self::$classCache;
        if (!current_user_can('dzn_manage_lessons')) {
            self::$classCache = array('available' => false, 'today' => array(), 'upcoming' => array(), 'attention' => array(), 'rows' => array());
            return self::$classCache;
        }
        $rows = (new CoreReadService())->classOperatorRows();
        $attention = array_values(array_filter($rows, static fn(object $row): bool => in_array((string) $row->class_status, array('Integrity review needed', 'Schedule needs review', 'Ready to schedule'), true)));
        $todayKey = self::todayInAcademyTimezone();
        $todayRows = array_values(array_filter($rows, static function (object $row) use ($todayKey): bool {
            if (self::scheduleDateInAcademyTimezone($row) !== $todayKey) return false;
            // A class whose delivery or attendance is already recorded is finished work: it
            // stays in Enrolment and must not sit in the operator's "today" list as if it
            // still needed attention.
            return !in_array((string) ($row->class_status ?? ''), array('Completed', 'Cancelled'), true);
        }));
        $todayRows = (new LessonOperationsReadService())->enrichTodayRows($todayRows);
        self::$classCache = array('available' => true, 'today' => $todayRows, 'upcoming' => array(), 'attention' => $attention, 'rows' => $rows);
        return self::$classCache;
    }

    /** @return array{offer_count:int,offered_teacher_count:int,response_deadline_at:?string,response_offer_sequence:?int} */
    private static function offerSummary(int $requestId): array {
        if (!array_key_exists($requestId, self::$offerSummaryCache)) {
            $summary = (new BookingAllocationRepository())->offerSummaries(array($requestId))[$requestId] ?? null;
            self::$offerSummaryCache[$requestId] = $summary ?? array('offer_count' => 0, 'offered_teacher_count' => 0, 'response_deadline_at' => null, 'response_offer_sequence' => null);
        }
        return self::$offerSummaryCache[$requestId];
    }

    /**
     * One class row clock. The Academy time is dominant and the class's own schedule
     * timezone (the Teacher's availability zone) sits beneath it, so an operator never
     * has to convert between the two by hand.
     *
     * @return array{time:string,zone:string,local:string,title:string}
     */
    private static function classClock(object $row): array {
        $instant = self::scheduleUtcInstant((string) ($row->schedule_starts_at_utc ?? ''));
        if ($instant !== null) {
            $academyDate = $instant->setTimezone(self::academyTimezone())->format('Y-m-d');
            return self::dualClock($instant, (string) ($row->schedule_timezone ?? ''), $academyDate !== self::todayInAcademyTimezone());
        }
        $label = (string) ($row->schedule_label ?? '');
        return array('time' => $label !== '' ? $label : 'Time not set', 'zone' => '', 'local' => '', 'title' => '');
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

    private static function activityPanel(array $summary): void {
        $trend = $summary['trend'];
        $showLessons = !empty($summary['availability']['classes']);
        $totalBookings = 0;
        $totalLessons = 0;
        $max = 1;
        foreach ($trend as $day) {
            $totalBookings += (int) $day['bookings'];
            $dayLessons = $showLessons ? (int) $day['lessons'] : 0;
            $totalLessons += $dayLessons;
            $max = max($max, (int) $day['bookings'], $dayLessons);
        }
        $startDate = (string) ($trend[0]['date'] ?? '');
        $endDate = (string) ($trend[count($trend) - 1]['date'] ?? '');
        $startLabel = $startDate !== '' ? wp_date('j M Y', strtotime($startDate . ' 00:00:00 UTC'), new \DateTimeZone('UTC')) : 'Unavailable';
        $endLabel = $endDate !== '' ? wp_date('j M Y', strtotime($endDate . ' 00:00:00 UTC'), new \DateTimeZone('UTC')) : 'Unavailable';
        $rangeLabel = $startLabel . ' – ' . $endLabel . ' (UTC)';
        $summaryText = number_format_i18n($totalBookings) . ' new booking' . ($totalBookings === 1 ? '' : 's');
        if ($showLessons) $summaryText .= ' · ' . number_format_i18n($totalLessons) . ' completed class' . ($totalLessons === 1 ? '' : 'es');
        echo '<section class="dzn-panel" id="dzn-activity"><div class="dzn-panel__head"><div><h2>30-day activity</h2><p>' . esc_html($summaryText) . '. <span class="dzn-chart__range">' . esc_html($rangeLabel) . '</span></p></div></div>';
        if ($totalBookings === 0 && $totalLessons === 0) {
            echo '<p class="dzn-empty">No ' . ($showLessons ? 'bookings or completed classes were' : 'bookings were') . ' recorded in the last 30 calendar days (' . esc_html($rangeLabel) . ').</p></section>';
            return;
        }
        echo '<div class="dzn-chart__legend"><span class="dzn-chart__key"><span class="dzn-chart__swatch"></span>New bookings</span>';
        if ($showLessons) echo '<span class="dzn-chart__key"><span class="dzn-chart__swatch dzn-chart__swatch--lessons"></span>Completed classes</span>';
        echo '</div>';
        echo '<div class="dzn-chart__plot" role="img" aria-label="Daily ' . ($showLessons ? 'bookings and completed classes' : 'bookings') . ' for the last 30 calendar days, ' . esc_attr($rangeLabel) . '">';
        foreach ($trend as $day) {
            $bh = max(3, (int) round(((int) $day['bookings'] / $max) * 120));
            $lh = $showLessons ? max(3, (int) round(((int) $day['lessons'] / $max) * 120)) : 0;
            $title = $day['label'] . ': ' . $day['bookings'] . ' bookings' . ($showLessons ? ', ' . $day['lessons'] . ' completed classes' : '');
            echo '<div class="dzn-chart__day" title="' . esc_attr($title) . '"><div class="dzn-chart__bars"><span class="dzn-chart__bar" style="--h:' . $bh . 'px"></span>' . ($showLessons ? '<span class="dzn-chart__bar dzn-chart__bar--lessons" style="--h:' . $lh . 'px"></span>' : '') . '</div><span class="dzn-chart__label">' . esc_html((string) $day['label']) . '</span></div>';
        }
        echo '</div></section>';
    }

    /** Academy-wide golden-hour coverage now lives on Overview, not in Teachers. */
    private static function coveragePanel(): void {
        echo '<section class="dzn-panel" id="dzn-golden-hour-overview"><div class="dzn-panel__head"><div><h2>Coverage Clock</h2></div></div>';
        if (current_user_can('dzn_view_booking_requests')) AcademyCoverageController::renderAtlas('dzn-academy-dashboard');
        else echo '<p class="dzn-empty">Coverage requires booking-request visibility.</p>';
        echo '</section>';
    }

    private static function financePanel(array $summary): void {
        $finance = $summary['finance'];
        if (empty($finance['available']) && empty($finance['payments_available']) && empty($finance['cashbook_available']) && $finance['manual_accounts'] === null && empty($finance['monthly_available'])) return;
        $payments = (int) ($finance['payments_pending'] ?? 0);
        $statements = (int) ($finance['statements_open'] ?? 0);
        $payability = (int) ($finance['payability_pending'] ?? 0);
        $exceptions = (int) ($finance['exceptions_open'] ?? 0);
        $openWork = (!empty($finance['payments_available']) ? $payments : 0) + $statements + $payability + $exceptions;
        echo '<section class="dzn-panel" id="dzn-finance"><div class="dzn-panel__head"><div><h2>Finance snapshot</h2><p>Two independent records: the manually maintained bookkeeping ledger and Stripe/Teacher payment activity. They are shown side by side and never combined into one balance.</p></div><a class="dzn-panel__link" href="' . esc_url(admin_url('admin.php?page=dzn-finance&tab=payments')) . '">Open Finance →</a></div>';
        echo '<div class="dzn-finance-sources">';
        self::manualFinanceSource($finance);
        self::monthlyFinanceSource($finance);
        echo '</div>';
        echo '</section>';
    }

    /** Manual bookkeeping is displayed exactly as recorded by the existing cashbook authority. */
    private static function manualFinanceSource(array $finance): void {
        echo '<section class="dzn-finance-source dzn-finance-source--manual" aria-labelledby="dzn-manual-finance-title"><div class="dzn-finance-source__head"><div><h3 id="dzn-manual-finance-title">Manual bookkeeping</h3><p>Existing ledger in Iran and Australia. This source is not derived from Stripe.</p></div><span class="dzn-badge dzn-badge--teal">Manual</span></div>';
        $accounts = $finance['manual_accounts'];
        if ($accounts === null) {
            echo '<p class="dzn-empty">Manual bookkeeping access is restricted for this account.</p></section>';
            return;
        }
        if (empty($finance['cashbook_available'])) {
            echo '<p class="dzn-empty">The manual bookkeeping ledger is not available. No balance is shown rather than an invented zero.</p></section>';
            return;
        }
        if (!$accounts) {
            echo '<p class="dzn-empty">No manual bookkeeping accounts are available.</p></section>';
            return;
        }
        echo '<div class="dzn-finance-cards dzn-finance-cards--balances">';
        foreach ($accounts as $account) {
            $key = (string) ($account['key'] ?? '');
            $currency = (string) ($account['currency'] ?? '');
            $balance = (int) ($account['balance_minor'] ?? 0);
            $label = $key === 'iran' ? 'Iran Balance' : ($key === 'australia' ? 'Australia Balance' : (string) ($account['label'] ?? 'Balance'));
            $url = add_query_arg(array('page' => 'dzn-finance', 'tab' => 'ledger', 'account' => $key), admin_url('admin.php'));
            echo '<a class="dzn-finance-card dzn-finance-card--balance" href="' . esc_url($url) . '"><span>' . esc_html($label) . '</span><strong>' . esc_html(OperationalCashRule::format($balance, $currency)) . '</strong><small>' . esc_html((string) ($account['currency_label'] ?? $currency)) . ' · Open ledger →</small></a>';
        }
        echo '</div><p class="dzn-finance-source__note">Click a balance to open the corresponding manual ledger. These figures update from the bookkeeping records only.</p></section>';
    }

    /** Stripe student activity and recorded Teacher payments, grouped by explicit currency. */
    private static function monthlyFinanceSource(array $finance): void {
        $monthly = $finance['monthly'];
        echo '<section class="dzn-finance-source dzn-finance-source--payments" aria-labelledby="dzn-monthly-finance-title"><div class="dzn-finance-source__head"><div><h3 id="dzn-monthly-finance-title">Monthly payment activity</h3><p>';
        if (is_array($monthly) && !empty($monthly['period_label'])) {
            echo esc_html((string) $monthly['period_label']) . ' · ' . esc_html((string) ($monthly['timezone'] ?? 'UTC')) . ' · Stripe student payments and recorded Teacher payments.';
        } else {
            echo 'Current calendar month · Stripe student payments and recorded Teacher payments.';
        }
        echo '</p></div><span class="dzn-badge dzn-badge--gold">Stripe</span></div>';
        if (empty($finance['monthly_available']) || !is_array($monthly)) {
            echo '<p class="dzn-empty">' . (!empty($finance['monthly_error']) ? 'Monthly payment activity could not be read. No amount is shown rather than an incomplete total.' : 'Payment activity access is restricted for this account.') . '</p></section>';
            return;
        }
        echo '<div class="dzn-finance-cards dzn-finance-cards--activity">';
        $studentsPaid = $monthly['students_paid'] ?? null;
        if ($studentsPaid !== null) {
            echo '<div class="dzn-finance-card dzn-finance-card--activity"><span>Students Paid</span><strong>' . esc_html(number_format_i18n((int) $studentsPaid)) . '</strong><small>Distinct students with a confirmed Stripe payment this month</small></div>';
        } else {
            echo '<div class="dzn-finance-card dzn-finance-card--restricted"><span>Students Paid</span><strong>—</strong><small>Payment-activity access is required</small></div>';
        }

        $receipts = $monthly['student_receipts'] ?? null;
        if ($receipts === null) {
            echo '<div class="dzn-finance-card dzn-finance-card--restricted"><span>Student Receipts</span><strong>—</strong><small>Payment-activity access is required</small></div>';
        } elseif (!$receipts) {
            echo '<div class="dzn-finance-card dzn-finance-card--activity"><span>Student Receipts</span><strong>0</strong><small>No confirmed student receipts this month; no currency total is shown.</small></div>';
        } else {
            foreach ($receipts as $receipt) {
                $currency = (string) ($receipt['currency'] ?? '');
                $net = (int) ($receipt['net_minor'] ?? 0);
                $gross = (int) ($receipt['gross_minor'] ?? 0);
                $refunds = (int) ($receipt['refunds_minor'] ?? 0);
                $detail = $refunds > 0
                    ? self::money($gross, $currency) . ' gross − ' . self::money($refunds, $currency) . ' refunds'
                    : 'Confirmed student charges recorded this month';
                echo '<div class="dzn-finance-card dzn-finance-card--activity"><span>Student Receipts · ' . esc_html($currency) . '</span><strong>' . esc_html(self::money($net, $currency)) . '</strong><small>' . esc_html($detail) . '</small></div>';
            }
        }

        $teacherAvailable = ($monthly['teacher_payments_available'] ?? true) !== false;
        $teacherPayments = (array) ($monthly['teacher_payments'] ?? array());
        if (!$teacherAvailable) {
            echo '<div class="dzn-finance-card dzn-finance-card--restricted"><span>Teacher Payments</span><strong>—</strong><small>Finance authority is required</small></div>';
        } elseif (!$teacherPayments) {
            echo '<div class="dzn-finance-card dzn-finance-card--activity"><span>Teacher Payments</span><strong>0</strong><small>No statement settlement was recorded as paid this month; no currency total is shown.</small></div>';
        } else {
            foreach ($teacherPayments as $payment) {
                $currency = (string) ($payment['currency'] ?? '');
                $teachers = (int) ($payment['teachers'] ?? 0);
                echo '<div class="dzn-finance-card dzn-finance-card--activity"><span>Teacher Payments · ' . esc_html($currency) . '</span><strong>' . esc_html(self::money((int) ($payment['amount_minor'] ?? 0), $currency)) . '</strong><small>' . esc_html(number_format_i18n($teachers)) . ' Teacher statement' . ($teachers === 1 ? '' : 's') . ' recorded paid</small></div>';
            }
        }
        echo '</div><p class="dzn-finance-source__note">Student Receipts is confirmed Stripe student charges less accepted Stripe refunds recorded in the month; failed, pending, cancelled and checkout-only records are excluded. Teacher Payments counts only statements with a recorded settlement, not issued statements.</p></section>';
    }

    private static function money(int $minor, string $currency): string {
        try {
            return PricingMoney::format($minor, $currency);
        } catch (\Throwable) {
            return number_format($minor / 100, 2) . ' ' . strtoupper($currency);
        }
    }

    private static function journeyQueue(array $result, string $query, string $stage, int $page, string $view): void {
        $rows = $result['rows'];
        echo '<section class="dzn-panel" id="dzn-journey-queue"><div class="dzn-panel__head"><div><h2>Learner journeys</h2><p>Search and follow a learner from booking to assignment. Only unresolved work is shown in the action queue.</p></div></div>';
        echo '<form method="get" class="dzn-filter-bar"><input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '"><label>Search name, email, booking reference, instrument or course<input type="search" name="q" value="' . esc_attr($query) . '"></label><label>Stage<select name="stage"><option value="needs_action"' . selected($stage, 'needs_action', false) . '>Action queue</option><option value=""' . selected($stage, '', false) . '>All records</option>';
        foreach (AcademyJourneyReadService::PIPELINE_STAGES as $value => $label) echo '<option value="' . esc_attr($value) . '"' . selected($stage, $value, false) . '>' . esc_html($label) . '</option>';
        echo '</select></label><button class="button">Search</button></form>';
        echo '<p class="dzn-list__meta"><strong>' . esc_html(number_format_i18n((int) $result['total'])) . '</strong> matching learner journey' . ((int) $result['total'] === 1 ? '' : 's') . ' · showing up to ' . esc_html(number_format_i18n((int) $result['per_page'])) . ' per page.</p>';
        if (in_array($view, array('upcoming', 'attention'), true)) {
            $target = $view === 'upcoming' ? 'dzn-academy-today-upcoming' : 'dzn-pending-work';
            echo '<script>document.getElementById(' . wp_json_encode($target) . ')?.scrollIntoView();</script>';
        }
        $detailId = isset($_GET['detail_request_id']) && is_scalar($_GET['detail_request_id']) ? absint($_GET['detail_request_id']) : 0;
        if ($detailId > 0) foreach ($rows as $r) if ((int) $r->request_id === $detailId) { self::journeyDetail($r); break; }
        echo '<table class="widefat striped dzn-queue-table"><thead><tr><th>Booking / person</th><th>Instrument / course</th><th>Journey stage</th><th>Current blocker / next action</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="4">No booking journeys match this search.</td></tr>';
        foreach ($rows as $r) {
            $detailUrl = add_query_arg(array('page' => self::PAGE, 'q' => $query, 'stage' => $stage, 'paged' => $page, 'detail_request_id' => (int) $r->request_id), admin_url('admin.php'));
            echo '<tr><td><a class="dzn-cell-main" href="' . esc_url($detailUrl) . '">' . esc_html((string) $r->request_ref) . '</a><br><span class="dzn-cell-sub">' . esc_html((string) ($r->student_name ?: $r->contact_name ?: 'Identity not resolved')) . ($r->contact_email ? '<br>' . esc_html((string) $r->contact_email) : '') . '</span></td><td>' . esc_html((string) ($r->instrument_fa ?: $r->instrument_en ?: '')) . ($r->course_fa || $r->course_en ? ' · ' . esc_html((string) ($r->course_fa ?: $r->course_en)) : '') . '</td>';
            $steps = array(
                'Coordinated' => array((bool) $r->case_id, 'Coordination needed'),
                'Identity reviewed' => array((bool) $r->student_id, 'Identity unresolved'),
                'Accepted' => array((bool) $r->arrangement_id, 'Not accepted'),
                'Enrolled' => array((bool) $r->enrolment_id, 'No Enrolment'),
                'Teacher assigned' => array((bool) $r->assignment_id, 'No Teacher Assignment'),
            );
            echo '<td><div class="dzn-stage-line">';
            foreach ($steps as $step => [$done, $blocked]) echo '<span class="' . ($done ? 'is-done' : 'is-blocked') . '">' . esc_html($done ? $step : $blocked) . '</span>';
            echo '</div><span class="dzn-cell-sub">' . esc_html(self::claimStatus($r)) . '</span></td><td>' . self::attention($r) . '<br>' . self::next($r) . '</td></tr>';
        }
        if ($result['pages'] > 1) {
            echo '</tbody></table><nav class="tablenav"><div class="tablenav-pages">';
            for ($n = 1; $n <= $result['pages']; $n++) {
                if (abs($n - $page) > 2 && $n !== 1 && $n !== $result['pages']) continue;
                $url = add_query_arg(array('page' => self::PAGE, 'q' => $query, 'stage' => $stage, 'paged' => $n), admin_url('admin.php'));
                echo '<a class="button' . ($n === $page ? ' button-primary' : '') . '" href="' . esc_url($url) . '">' . (int) $n . '</a> ';
            }
            echo '</div></nav>';
        } else {
            echo '</tbody></table>';
        }
        echo '</section>';
    }

    /** Pending Teacher proposals with administrator confirm/cancel and a direct manual-change link. */
    private static function rescheduleQueue(): void {
        if (!current_user_can('dzn_manage_lessons') && !current_user_can('dzn_manage_canonical_lesson_schedules')) return;
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $status = sanitize_key((string) ($_GET['reschedule_status'] ?? ''));
        $rows = $wpdb->get_results(
            "SELECT r.uid proposal_uid,r.lesson_id,r.proposed_starts_at_utc,r.proposed_ends_at_utc,r.schedule_timezone,
                    v.starts_at_utc current_start_utc,v.ends_at_utc current_end_utc,
                    COALESCE(NULLIF(s.display_name,''),NULLIF(s.reference_code,''),'Student') student_name,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),t.persian_name,'Teacher') teacher_name,
                    COALESCE(NULLIF(i.name_fa,''),NULLIF(c.name_fa,''),NULLIF(c.name_en,''),'Course') course_name,
                    (SELECT COUNT(*) FROM {$p}lesson_reschedule_proposals x WHERE x.lesson_id=r.lesson_id AND x.state='rejected') rejection_count,
                    (SELECT e.reason_code FROM {$p}lesson_reschedule_events e WHERE e.proposal_id=r.id AND e.event_type='proposed' ORDER BY e.id ASC LIMIT 1) proposal_reason
             FROM {$p}lesson_reschedule_proposals r
             INNER JOIN {$p}lessons l ON l.id=r.lesson_id AND l.archived_at IS NULL
             INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1
             INNER JOIN {$p}students s ON s.id=r.student_id
             INNER JOIN {$p}teachers t ON t.id=r.teacher_id
             LEFT JOIN {$p}courses c ON c.id=l.course_id
             LEFT JOIN {$p}instruments i ON i.id=c.instrument_id
             WHERE r.state='pending' AND (r.expires_at IS NULL OR r.expires_at>UTC_TIMESTAMP())
             ORDER BY r.proposed_starts_at_utc,r.id LIMIT 50"
        );
        $escalated = $wpdb->get_results(
            "SELECT r.lesson_id,COUNT(*) rejections,MAX(r.decided_at) last_rejected_at,
                    COALESCE(NULLIF(s.display_name,''),NULLIF(s.reference_code,''),'Student') student_name,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),t.persian_name,'Teacher') teacher_name,
                    v.starts_at_utc current_start_utc
             FROM {$p}lesson_reschedule_proposals r
             INNER JOIN {$p}lessons l ON l.id=r.lesson_id AND l.archived_at IS NULL
             INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1
             INNER JOIN {$p}students s ON s.id=r.student_id
             INNER JOIN {$p}teachers t ON t.id=r.teacher_id
             WHERE r.state='rejected'
             GROUP BY r.lesson_id,s.display_name,s.reference_code,t.display_name,t.english_name,t.persian_name,v.starts_at_utc
             HAVING COUNT(*)>=3
             ORDER BY last_rejected_at DESC LIMIT 20"
        );
        $history = $wpdb->get_results(
            "SELECT r.uid proposal_uid,r.lesson_id,r.state,r.failure_code,r.proposed_starts_at_utc,r.schedule_timezone,r.created_at,r.decided_at,r.expires_at,
                    (SELECT e.reason_code FROM {$p}lesson_reschedule_events e WHERE e.proposal_id=r.id AND e.event_type='proposed' ORDER BY e.id ASC LIMIT 1) proposal_reason,
                    COALESCE(NULLIF(s.display_name,''),NULLIF(s.reference_code,''),'Student') student_name,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),t.persian_name,'Teacher') teacher_name,
                    COALESCE(NULLIF(i.name_fa,''),NULLIF(c.name_fa,''),NULLIF(c.name_en,''),'Course') course_name
             FROM {$p}lesson_reschedule_proposals r
             INNER JOIN {$p}lessons l ON l.id=r.lesson_id AND l.archived_at IS NULL
             INNER JOIN {$p}students s ON s.id=r.student_id
             INNER JOIN {$p}teachers t ON t.id=r.teacher_id
             LEFT JOIN {$p}courses c ON c.id=l.course_id
             LEFT JOIN {$p}instruments i ON i.id=c.instrument_id
             WHERE r.state IN ('accepted','rejected','failed','cancelled') OR (r.state='pending' AND r.expires_at IS NOT NULL AND r.expires_at<UTC_TIMESTAMP())
             ORDER BY r.id DESC LIMIT 30"
        ) ?: array();
        if (!$rows && !$escalated && !$history && '' === $status) return;
        echo '<div class="dzn-pending-reschedules" id="dzn-pending-reschedules"><div class="dzn-pending-reschedules__head"><div><h3>Class time decisions</h3><p>Confirm the negotiated proposal, or cancel it and open the class to change the time manually. Confirmation uses the same canonical schedule and audit path as Student acceptance.</p></div></div>';
        if ('saved' === $status) echo '<div class="notice notice-success inline"><p>Class time change decision recorded.</p></div>';
        elseif ('error' === $status) echo '<div class="notice notice-error inline"><p>The class time change could not be recorded. Refresh and review the current class schedule before retrying.</p></div>';
        if ($rows) {
            echo '<table class="widefat striped"><thead><tr><th>Student / Teacher</th><th>Class</th><th>Current time</th><th>Proposed time</th><th>Rejections</th><th>Action</th></tr></thead><tbody>';
            foreach ($rows as $row) {
                $tz = (string) $row->schedule_timezone;
                try { $zone = new \DateTimeZone($tz); } catch (\Throwable) { $zone = wp_timezone(); }
                $current = wp_date('Y-m-d H:i', (int) strtotime((string) $row->current_start_utc . ' UTC'), $zone);
                $proposed = wp_date('Y-m-d H:i', (int) strtotime((string) $row->proposed_starts_at_utc . ' UTC'), $zone);
                $classUrl = add_query_arg(array('page' => 'dzn-lesson', 'id' => (int) $row->lesson_id), admin_url('admin.php'));
                $kindLabel = (string) ($row->proposal_reason ?? '') === 'teacher_replacement_proposed' ? 'Replacement' : 'Reschedule';
                echo '<tr><td><strong>' . esc_html((string) $row->student_name) . '</strong><br><small>' . esc_html((string) $row->teacher_name) . '</small></td><td>' . esc_html((string) $row->course_name) . '<br><small>' . esc_html($kindLabel) . '</small></td><td>' . esc_html($current . ' · ' . $tz) . '</td><td>' . esc_html($proposed . ' · ' . $tz) . '</td><td>' . (int) $row->rejection_count . '</td><td>';
                $nonceKey = wp_generate_uuid4();
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin:0 4px 4px 0">';
                wp_nonce_field('dzn_admin_reschedule_confirm');
                echo '<input type="hidden" name="action" value="dzn_admin_reschedule_confirm"><input type="hidden" name="proposal_uid" value="' . esc_attr((string) $row->proposal_uid) . '"><input type="hidden" name="decision_key" value="' . esc_attr($nonceKey) . '"><button class="button button-primary">Confirm proposed time</button></form>';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin:0 4px 4px 0">';
                wp_nonce_field('dzn_admin_reschedule_cancel');
                echo '<input type="hidden" name="action" value="dzn_admin_reschedule_cancel"><input type="hidden" name="proposal_uid" value="' . esc_attr((string) $row->proposal_uid) . '"><input type="hidden" name="decision_key" value="' . esc_attr(wp_generate_uuid4()) . '"><button class="button">Cancel proposal</button></form>';
                echo '<a class="button" href="' . esc_url($classUrl) . '">Open class to change manually</a></td></tr>';
            }
            echo '</tbody></table>';
        } else {
            echo '<p class="dzn-empty">No pending class time changes.</p>';
        }
        if ($escalated) {
            echo '<h3>Escalated after three rejections</h3><ul>';
            foreach ($escalated as $row) {
                $classUrl = add_query_arg(array('page' => 'dzn-lesson', 'id' => (int) $row->lesson_id), admin_url('admin.php'));
                echo '<li><strong>' . esc_html((string) $row->student_name) . '</strong> · ' . esc_html((string) $row->teacher_name) . ' · ' . (int) $row->rejections . ' rejections · <a class="button" href="' . esc_url($classUrl) . '">Open class and fix manually</a></li>';
            }
            echo '</ul>';
        }
        if ($history) {
            echo '<details class="dzn-academy-reschedule-history"><summary>Confirmed, rejected, failed and expired class time changes</summary><table class="widefat striped"><thead><tr><th>Student / Teacher</th><th>Class</th><th>Kind</th><th>Proposed time</th><th>State</th><th>Recorded</th></tr></thead><tbody>';
            foreach ($history as $row) {
                $tz = (string) $row->schedule_timezone;
                try { $zone = new \DateTimeZone($tz); } catch (\Throwable) { $zone = wp_timezone(); }
                $proposed = wp_date('Y-m-d H:i', (int) strtotime((string) $row->proposed_starts_at_utc . ' UTC'), $zone);
                $kindLabel = (string) ($row->proposal_reason ?? '') === 'teacher_replacement_proposed' ? 'Replacement' : 'Reschedule';
                $state = (string) $row->state;
                if ($state === 'pending') $state = 'expired';
                if ($row->failure_code !== null && (string) $row->failure_code !== '') $state .= ' · ' . $row->failure_code;
                $recorded = (string) ($row->decided_at ?: $row->created_at);
                echo '<tr><td><strong>' . esc_html((string) $row->student_name) . '</strong><br><small>' . esc_html((string) $row->teacher_name) . '</small></td><td>' . esc_html((string) $row->course_name) . '</td><td>' . esc_html($kindLabel) . '</td><td>' . esc_html($proposed . ' · ' . $tz) . '</td><td>' . esc_html($state) . '</td><td>' . esc_html($recorded) . '</td></tr>';
            }
            echo '</tbody></table></details>';
        }
        echo '</div>';
    }

    private static function journeyDetail(object $r): void {
        echo '<section class="notice notice-info inline"><h2>Journey detail: ' . esc_html((string) $r->request_ref) . '</h2><p>' . esc_html((string) ($r->student_name ?: $r->contact_name ?: 'Identity unresolved')) . ($r->contact_email ? ' · ' . esc_html((string) $r->contact_email) : '') . ' · ' . esc_html((string) ($r->instrument_fa ?: $r->instrument_en ?: 'Instrument unavailable')) . ($r->course_fa || $r->course_en ? ' · ' . esc_html((string) ($r->course_fa ?: $r->course_en)) : '') . '</p><ol>';
        foreach (array('Booking submitted' => true, 'Coordination opened' => (bool) $r->case_id, 'Student identity resolved' => (bool) $r->student_id, 'Service Arrangement accepted' => (bool) $r->arrangement_id, 'Enrolment converted' => (bool) $r->enrolment_id, 'Teacher Assignment current' => (bool) $r->assignment_id, 'Student account connected' => $r->claim_state === 'claimed', 'Term created' => (bool) $r->term_id) as $label => $done) echo '<li>' . esc_html($label) . ': <strong>' . ($done ? 'Complete' : 'Pending') . '</strong></li>';
        echo '</ol><p><strong>Current blocker and next authorised action:</strong> ' . self::next($r) . '</p><p>Unavailable actions are identified by their required capability or missing predecessor stage above. Authority screens revalidate each command.</p></section>';
    }

    private static function classUrl(object $row): string {
        if (($row->record_model ?? '') === 'confirmed_intro_booking_v1') {
            return add_query_arg(array('page' => 'dzn-enrolment-workspace', 'request_id' => (int) $row->booking_request_id), admin_url('admin.php'));
        }
        return add_query_arg(array('page' => 'dzn-enrolment-workspace', 'class_id' => (int) $row->id), admin_url('admin.php'));
    }

    private static function scheduleDateInAcademyTimezone(object $row): string {
        $instant = self::scheduleUtcInstant((string) ($row->schedule_starts_at_utc ?? ''));
        if ($instant !== null) return $instant->setTimezone(self::academyTimezone())->format('Y-m-d');
        $label = (string) ($row->schedule_label ?? '');
        return preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2}) · /', $label, $matches) ? $matches[1] : '';
    }

    private static function todayInAcademyTimezone(): string {
        return self::$academyTodayCache ??= (new \DateTimeImmutable('now', self::academyTimezone()))->format('Y-m-d');
    }

    /**
     * Academy clock source, shared with the coverage clock so the dashboard can never
     * show two different Academy zones.
     */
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

    private static function attention(object $r): string {
        if (!$r->match_attention_code) return '<span aria-label="No active matching attention">—</span>';
        $labels = array('no_current_coverage' => 'No current teacher coverage', 'instrument_unavailable' => 'Instrument unavailable', 'selected_course_unavailable' => 'Selected intro course unavailable', 'default_intro_course_unavailable' => 'Default intro course unavailable');
        $label = $labels[(string) $r->match_attention_code] ?? 'Matching needs attention';
        $action = current_user_can('dzn_prepare_booking_request_matches') ? self::link('dzn-enrolment-workspace', 'Review request', array('request_id' => (int) $r->request_id)) : 'Read-only';
        if ($r->match_attention_code === 'no_current_coverage' && current_user_can('dzn_manage_teachers')) $action .= ' ' . self::link('dzn-teachers-menu', 'View supply gaps');
        return '<strong>' . esc_html($label) . '</strong><br>' . $action;
    }

    private static function next(object $r): string {
        if ($r->match_attention_code === 'no_current_coverage') {
            $links = array();
            if (current_user_can('dzn_manage_teachers')) $links[] = self::link('dzn-teachers-menu', 'Review teacher availability');
            if (current_user_can('dzn_prepare_booking_request_matches')) $links[] = self::link('dzn-enrolment-workspace', 'Reassess request', array('request_id' => (int) $r->request_id));
            if (current_user_can('dzn_manage_booking_request_coordination') && $r->case_id) $links[] = self::link('dzn-enrolment-workspace', 'Continue coordination', array('request_id' => (int) $r->request_id));
            return $links ? implode('<br>', $links) : 'Await authorised coverage review';
        }
        if (!$r->case_id) return current_user_can('dzn_manage_booking_request_coordination') ? '<strong>Blocker:</strong> coordination has not started.<br>' . self::link('dzn-enrolment-workspace', 'Open coordination', array('request_id' => (int) $r->request_id)) : '<strong>Unavailable:</strong> coordination requires booking-coordination capability.';
        if (!$r->student_id) return current_user_can('dzn_resolve_booking_request_student_identity') && current_user_can('dzn_view_student_acceptance_eligibility') ? '<strong>Blocker:</strong> booking identity is unresolved; review evidence and resolve or record an outcome.<br>' . self::link('dzn-student-identity-authority', 'Review student identity', array('booking_request_id' => (int) $r->request_id)) : '<strong>Unavailable:</strong> identity review requires identity-resolution and acceptance-eligibility access.';
        if (!$r->arrangement_id) return current_user_can('dzn_manage_booking_request_coordination') ? '<strong>Blocker:</strong> no accepted Service Arrangement exists; confirm acceptance authority and complete coordination.<br>' . self::link('dzn-enrolment-workspace', 'Continue coordination', array('request_id' => (int) $r->request_id)) : '<strong>Unavailable:</strong> no accepted arrangement; coordination capability is required.';
        if ($r->arrangement_id && !$r->enrolment_id) return current_user_can('dzn_convert_service_arrangements_to_enrolments') ? '<strong>Blocker:</strong> accepted arrangement has not been converted to an Enrolment.<br>' . self::link('dzn-core-dataset-readiness', 'Convert accepted arrangement', array('accepted_service_arrangement_id' => (int) $r->arrangement_id)) : '<strong>Unavailable:</strong> Enrolment conversion capability is required.';
        if ($r->enrolment_id && !$r->assignment_id) return current_user_can('dzn_manage_teacher_assignments') ? '<strong>Blocker:</strong> Enrolment exists; initial assignment follows its accepted arrangement.<br>' . self::link('dzn-core-dataset-readiness', 'Assign accepted Teacher', array('enrolment_id' => (int) $r->enrolment_id)) : '<strong>Unavailable:</strong> teacher-assignment capability is required.';
        if ($r->enrolment_id && $r->claim_state === 'active') return '<strong>Student account:</strong> invitation is active; review its lifecycle before replacing it.';
        if ($r->enrolment_id && $r->claim_state !== 'claimed') return current_user_can('dzn_issue_student_account_claims') ? '<strong>Blocker:</strong> Student account has not been connected.<br>' . self::link('dzn-core-dataset-readiness', 'Offer Student account claim', array('enrolment_id' => (int) $r->enrolment_id)) : '<strong>Unavailable:</strong> student-account claim capability is required.';
        $replace = ($r->assignment_id && current_user_can('dzn_manage_teacher_assignments')) ? self::link('dzn-core-dataset-readiness', 'Review replacement by agreement', array('enrolment_id' => (int) $r->enrolment_id, 'expected_assignment_id' => (int) $r->assignment_id)) : '';
        if ($r->assignment_id && !$r->term_id) return (current_user_can('dzn_manage_canonical_terms') ? self::link('dzn-core-dataset-readiness', 'Create canonical Term', array('enrolment_id' => (int) $r->enrolment_id)) : 'Unavailable: canonical-Term capability is required.') . '<br>' . $replace;
        if ($r->term_id && (int) $r->lesson_count === 0) return (current_user_can('dzn_manage_canonical_lessons') ? self::link('dzn-core-dataset-readiness', 'Issue first Lesson', array('term_id' => (int) $r->term_id, 'teacher_assignment_id' => (int) $r->assignment_id)) : 'Unavailable: canonical-Lesson capability is required.') . '<br>' . $replace;
        return (current_user_can('dzn_manage_canonical_lessons') ? self::link('dzn-core-dataset-readiness', 'Manage canonical lessons', array('term_id' => (int) $r->term_id, 'teacher_assignment_id' => (int) $r->assignment_id)) : 'Journey assigned; further lesson actions require canonical-Lesson capability.') . '<br>' . $replace;
    }

    private static function claimStatus(object $r): string {
        if (!$r->enrolment_id) return 'Account after enrolment';
        if ($r->claim_state === 'claimed') return 'Account connected';
        if ($r->claim_state === 'active') return 'Account invitation active';
        if ($r->claim_state === 'revoked') return 'Account invitation needs review';
        return 'Account not offered';
    }

    private static function link(string $page, string $label, array $args = array()): string {
        $url = add_query_arg(array('page' => $page) + $args, admin_url('admin.php'));
        return '<a class="button" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }
}
