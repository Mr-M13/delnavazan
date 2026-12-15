<?php
namespace Delnavazan\Platform\Admin\View;

use Delnavazan\Platform\Admin\Controller\RecordDiagnosticsController;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordAuditTimelineReadService;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsRedaction;

/**
 * Presentation for one record's read-only diagnostics.
 *
 * The initial request renders the summary only. Every evidence section is a lazy disclosure that
 * re-runs its own permission checks server-side. The copy/download control targets a server-side
 * Markdown report that is rebuilt with the same permissions; the browser never assembles a report
 * from data it was not allowed to read.
 */
final class RecordDiagnosticsView {
    /** @param array<string,mixed> $summary */
    public static function render(array $summary, string $previewMarkdown = ''): void {
        $identity = is_array($summary['identity'] ?? null) ? $summary['identity'] : array();
        $findings = is_array($summary['findings'] ?? null) ? $summary['findings'] : array();
        $summaryCounts = is_array($summary['findings_summary'] ?? null) ? $summary['findings_summary'] : array();
        $sources = is_array($summary['sources'] ?? null) ? $summary['sources'] : array();
        $sections = is_array($summary['sections'] ?? null) ? $summary['sections'] : array();
        $return = is_array($summary['return'] ?? null) ? $summary['return'] : array();
        $health = self::sourceHealth($sources);

        echo '<div class="wrap dzn-settings-page dzn-diagnostics-page dzn-record-diagnostics" dir="ltr">';
        echo '<h1>Record diagnostics</h1>';
        echo '<p class="dzn-settings-lede">Strictly read-only evidence for one exact record. This page never cancels, retries, reconciles, refreshes a provider, records attendance, changes a status or edits availability. A source that cannot be read is labelled <strong>unavailable</strong>, never empty or healthy.</p>';
        echo '<p class="dzn-record-diagnostics__return">';
        if (!empty($return['url'])) echo '<a class="button" href="' . esc_url(admin_url((string) $return['url'])) . '">← ' . esc_html((string) ($return['label'] ?? 'Back')) . '</a> ';
        echo '<span class="dzn-settings-meta">Opened with the exact record #' . (int) ($identity['record_id'] ?? 0) . '. Direct URLs and hand-constructed ids still pass the same capability checks.</span></p>';

        echo '<section class="dzn-settings-card dzn-record-diagnostics__summary" aria-labelledby="dzn-record-summary-title">';
        echo '<h2 id="dzn-record-summary-title">Summary</h2>';
        echo '<div class="dzn-record-diagnostics__grid">';
        self::card('Record', (string) ($identity['type_label'] ?? 'Record') . ' · ' . (string) ($identity['title'] ?? ''), 'Model ' . (string) ($identity['record_model'] ?? '') . ($identity['state_label'] ?? '' ? ' · ' . (string) $identity['state_label'] : ''));
        self::card('Findings', (int) ($summaryCounts['confirmed'] ?? 0) . ' confirmed · ' . (int) ($summaryCounts['inferred'] ?? 0) . ' inferred · ' . (int) ($summaryCounts['unknown'] ?? 0) . ' unknown', 'Core findings; open All findings to include every permitted evidence section.');
        self::card('Sources (loaded)', $health['available'] . ' available · ' . $health['permission'] . ' permission · ' . $health['unavailable'] . ' unavailable · ' . $health['conflict'] . ' conflict', 'Loaded sources only; each lazy section rechecks its own permission.');
        if (!empty($identity['term_label'])) self::card('Term', (string) $identity['term_label'], '');
        if (!empty($identity['student_name'])) self::card('Student', (string) $identity['student_name'], '');
        if (!empty($identity['teacher_name'])) self::card('Teacher', (string) $identity['teacher_name'], '');
        if (!empty($identity['course_name'])) self::card('Course', (string) $identity['course_name'], '');
        echo '</div>';
        if ($health['unavailable'] > 0) {
            echo '<div class="notice notice-error inline" role="status"><p><strong>' . (int) $health['unavailable'] . ' source(s) are unavailable.</strong> Their sections are labelled unavailable; nothing in this summary promotes them to healthy.</p></div>';
        }
        if ($health['conflict'] > 0) {
            echo '<div class="notice notice-error inline" role="status"><p><strong>' . (int) $health['conflict'] . ' source(s) were refused by the integrity gate.</strong> Their sections are labelled conflict; nothing in this summary promotes them to healthy.</p></div>';
        }
        if ($health['permission'] > 0) {
            echo '<div class="notice notice-info inline" role="status"><p><strong>' . (int) $health['permission'] . ' source(s) require a capability your role does not hold.</strong> Restricted evidence is named, never shown as an empty result.</p></div>';
        }
        echo '</section>';

        echo '<section class="dzn-settings-card" aria-labelledby="dzn-record-findings-title">';
        echo '<h2 id="dzn-record-findings-title">Findings</h2>';
        echo '<p class="dzn-settings-meta">Every finding carries Confirmed, Inferred or Unknown. Open an evidence section below for its source detail and freshness.</p>';
        self::findingList($findings);
        echo '</section>';

        echo '<section class="dzn-settings-card" aria-labelledby="dzn-record-sections-title">';
        echo '<h2 id="dzn-record-sections-title">Evidence sections</h2>';
        echo '<p class="dzn-settings-meta">Each section loads only when opened and rechecks its own permissions. Timeline rows are paginated.</p>';
        echo '<div class="dzn-record-diagnostics__sections">';
        foreach ($sections as $section) {
            $key = (string) ($section['key'] ?? '');
            if ($key === '') continue;
            $label = (string) ($section['label'] ?? ucfirst($key));
            echo '<details class="dzn-diagnostics-category dzn-record-diagnostics__section" data-dzn-record-section="' . esc_attr($key) . '" id="dzn-record-section-' . esc_attr($key) . '">';
            echo '<summary><span class="dzn-diagnostics-category__title"><strong>' . esc_html($label) . '</strong><span class="dzn-settings-meta">' . esc_html(self::sectionHint($key)) . '</span></span></summary>';
            echo '<div class="dzn-diagnostics-category__body" data-dzn-record-body><p class="dzn-settings-meta">Open this section to load its evidence.</p></div></details>';
        }
        echo '</div></section>';

        echo '<section class="dzn-settings-card" aria-labelledby="dzn-record-report-title">';
        echo '<h2 id="dzn-record-report-title">Copy or download the report</h2>';
        echo '<p class="dzn-settings-meta">The Markdown report is rebuilt on the server with your current permissions. Restricted sections are named as omitted, not filled with data you may not read. It contains references, states, times, counts and reason codes; contact values, credentials, message bodies and raw provider payloads are excluded.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="dzn-record-report-form">';
        echo '<input type="hidden" name="action" value="' . esc_attr(RecordDiagnosticsController::ACTION_REPORT) . '">';
        echo '<input type="hidden" name="type" value="' . esc_attr((string) ($summary['type'] ?? '')) . '">';
        echo '<input type="hidden" name="id" value="' . esc_attr((string) (int) ($summary['record_id'] ?? 0)) . '">';
        echo '<input type="hidden" name="return" value="' . esc_attr((string) ($summary['return_key'] ?? '')) . '">';
        echo '<input type="hidden" name="ctx" value="' . esc_attr((string) ($summary['context_token'] ?? '')) . '">';
        wp_nonce_field(RecordDiagnosticsController::ACTION_REPORT);
        echo '<p><label for="dzn-record-issue-description"><strong>Issue description (optional)</strong></label></p>';
        echo '<textarea id="dzn-record-issue-description" name="issue_description" rows="3" maxlength="' . (int) RecordDiagnosticsRedaction::MAX_ISSUE_DESCRIPTION . '" class="large-text" aria-describedby="dzn-record-issue-description-help" placeholder="Describe the question or incident this report is for."></textarea>';
        echo '<p id="dzn-record-issue-description-help" class="dzn-settings-meta">Operator-authored and bounded to ' . (int) RecordDiagnosticsRedaction::MAX_ISSUE_DESCRIPTION . ' characters. It is carried into the server-rebuilt Markdown under its own section and redacted on output (contact values, credentials and token-bearing links are removed). It never changes record evidence.</p>';
        echo '<p><button type="submit" class="button button-primary">Download Markdown report</button> ';
        echo '<button type="button" class="button" data-dzn-preview-report>Preview report</button> ';
        echo '<button type="button" class="button" data-dzn-copy-report>Copy report</button> <span class="dzn-settings-meta" data-dzn-report-status role="status" aria-live="polite"></span></p></form>';
        echo '</section>';

        echo '<section class="dzn-settings-card" id="dzn-record-preview-card" aria-labelledby="dzn-record-preview-title">';
        echo '<h2 id="dzn-record-preview-title">Redacted Markdown report preview</h2>';
        echo '<p class="dzn-settings-meta">This read-only preview is rebuilt on the server with your current permissions; it is not assembled from data your role may not read. Use <strong>Preview report</strong> above to rebuild it with the issue description. Copy and Download use the same server-side report.</p>';
        echo '<textarea id="dzn-record-preview" class="large-text code" rows="14" readonly aria-label="Redacted Markdown report preview">' . esc_textarea($previewMarkdown) . '</textarea>';
        echo '</section>';

        self::scripts($summary);
        echo '</div>';
    }

    /** @param array<string,mixed> $section */
    public static function section(array $section): string {
        $report = is_array($section['report'] ?? null) ? $section['report'] : array();
        $key = (string) ($section['key'] ?? '');
        $html = '<div class="dzn-record-diagnostics__section-body" data-dzn-record-section-body>';
        switch ($key) {
            case 'state':
                $html .= self::state($report);
                break;
            case 'timeline':
                $html .= self::timeline($report, is_array($section['pagination'] ?? null) ? $section['pagination'] : array());
                break;
            case 'expected':
                $html .= self::expected($report);
                break;
            case 'related':
                $html .= self::related($report);
                break;
            case 'sources':
                $html .= self::sources($report);
                break;
            case 'findings':
                $html .= self::findingList(is_array($report['findings'] ?? null) ? $report['findings'] : array());
                break;
            case 'attendance':
            case 'delivery':
            case 'notifications':
            case 'funding':
            case 'capacity':
                $html .= self::evidenceSection($report, $key);
                break;
            default:
                $html .= '<p>This section is not available.</p>';
        }
        $html .= '<p class="dzn-settings-meta">Section evidence read at <code dir="ltr">' . esc_html((string) ($report['read_at'] ?? '')) . '</code> UTC. No command was run.</p>';
        return $html . '</div>';
    }

    /** @param array<string,mixed> $report */
    private static function state(array $report): string {
        $state = is_array($report['state'] ?? null) ? $report['state'] : array();
        $html = '<h3>Current state</h3><dl class="dzn-record-diagnostics__facts">';
        foreach (self::flatFacts($state) as $row) {
            $html .= '<dt>' . esc_html($row[0]) . '</dt><dd>' . esc_html($row[1]) . '</dd>';
        }
        $html .= '</dl>';
        $dependencies = is_array($state['dependencies'] ?? null) ? $state['dependencies'] : array();
        $html .= '<h3>Dependencies</h3>';
        if ($dependencies === array()) {
            $html .= '<p class="dzn-settings-meta">No dependency was read.</p>';
        } else {
            $html .= '<ul>';
            foreach ($dependencies as $dependency) {
                $html .= '<li><strong>' . esc_html((string) ($dependency['label'] ?? '')) . '</strong>: ' . esc_html((string) ($dependency['value'] ?? '')) . ((string) ($dependency['state'] ?? '') !== '' ? ' · ' . esc_html((string) $dependency['state']) : '') . '</li>';
            }
            $html .= '</ul>';
        }
        $blockers = is_array($state['closure_blockers'] ?? null) ? $state['closure_blockers'] : array();
        if ($blockers !== array()) {
            $html .= '<h3>Closure blockers</h3><ul>';
            foreach ($blockers as $blocker) $html .= '<li><code dir="ltr">' . esc_html((string) ($blocker['code'] ?? '')) . '</code> — ' . esc_html((string) ($blocker['detail'] ?? '')) . '</li>';
            $html .= '</ul>';
        }
        return $html;
    }

    /** @param array<string,mixed> $report @param array<string,mixed> $pagination */
    private static function timeline(array $report, array $pagination): string {
        $attempts = is_array($report['attempts'] ?? null) ? $report['attempts'] : array();
        $html = '';
        if ($attempts !== array()) {
            $html .= '<h3>Attempts</h3><dl class="dzn-record-diagnostics__facts">';
            $html .= '<dt>Failed attempt recorded</dt><dd>' . (!empty($attempts['failed']) ? 'Yes' : 'No / not recorded') . '</dd>';
            $html .= '<dt>Retry blocker recorded</dt><dd>' . (!empty($attempts['retry_blocked']) ? 'Yes' . ((string) ($attempts['blocker_code'] ?? '') !== '' ? ' · <code dir="ltr">' . esc_html((string) $attempts['blocker_code']) . '</code>' : '') : 'No / not recorded') . '</dd>';
            $html .= '<dt>Cleanup verified</dt><dd>' . (!empty($attempts['cleanup_verified']) ? 'Yes — cleanup is not recovery' : 'No / not recorded') . '</dd>';
            $html .= '<dt>Recovery verified</dt><dd>' . (!empty($attempts['recovery_verified']) ? 'Yes — evidence and current state agree' : 'No / not verified') . '</dd>';
            if (!empty($attempts['activation_session_mismatch'])) {
                $html .= '<dt>Historical activation request</dt><dd>Session ' . (int) ($attempts['requested_session'] ?? 0) . ' selected canonical sequence ' . (int) ($attempts['selected_sequence'] ?? 0) . ' (kept as recorded)</dd>';
            }
            $html .= '</dl>';
        }
        $rows = is_array($report['timeline'] ?? null) ? $report['timeline'] : array();
        $html .= '<table class="widefat striped dzn-settings-table"><thead><tr><th>When (UTC)</th><th>Attempt state</th><th>Event</th><th>Source</th><th>Detail</th></tr></thead><tbody>';
        if ($rows === array()) {
            $html .= '<tr><td colspan="5"><em>No timeline event was read. This is not evidence that nothing happened.</em></td></tr>';
        }
        foreach ($rows as $row) {
            $state = (string) ($row['state'] ?? 'recorded');
            $html .= '<tr><td><code dir="ltr">' . esc_html((string) ($row['occurred_at'] ?? '')) . '</code></td>';
            $html .= '<td><span class="dzn-status-badge ' . esc_attr(self::attemptBadge($state)) . '">' . esc_html(ucfirst($state)) . '</span></td>';
            $html .= '<td>' . esc_html((string) ($row['label'] ?? $row['event'] ?? '')) . '</td>';
            $html .= '<td><code dir="ltr">' . esc_html((string) ($row['source'] ?? '')) . '</code></td>';
            $html .= '<td>' . esc_html(\Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsRedaction::printable((array) ($row['detail'] ?? array()))) . '</td></tr>';
        }
        $html .= '</tbody></table>';
        $page = (int) ($pagination['page'] ?? 1);
        $pages = (int) ($pagination['pages'] ?? 1);
        $total = (int) ($pagination['total'] ?? 0);
        $auditTotal = 0;
        foreach ((array) ($report['sources'] ?? array()) as $source) {
            if ((string) ($source['key'] ?? '') === 'platform_audit_events') $auditTotal = (int) ($source['records'] ?? 0);
        }
        $html .= '<p class="dzn-settings-meta">Page ' . $page . ' of ' . $pages . ' · ' . $total . ' event(s) on this tab.';
        if ($auditTotal > 0) $html .= ' Audit events recorded for this record and its lessons: ' . $auditTotal . '; this view loads the most recent ' . RecordAuditTimelineReadService::MAX_PER_PAGE . '.';
        $html .= '</p>';
        if ($pages > 1) {
            $html .= '<p class="dzn-record-diagnostics__pager">';
            if ($page > 1) $html .= '<button type="button" class="button button-small" data-dzn-record-page="' . ($page - 1) . '">Previous</button> ';
            if ($page < $pages) $html .= '<button type="button" class="button button-small" data-dzn-record-page="' . ($page + 1) . '">Next</button>';
            $html .= '</p>';
        }
        return $html;
    }

    /** @param array<string,mixed> $report */
    private static function expected(array $report): string {
        $rows = is_array($report['expected_actual'] ?? null) ? $report['expected_actual'] : array();
        $html = '<table class="widefat striped dzn-settings-table"><thead><tr><th>Field</th><th>Expected</th><th>Actual</th><th>State</th><th>Evidence</th></tr></thead><tbody>';
        if ($rows === array()) {
            $html .= '<tr><td colspan="5"><em>No expected/actual row was produced.</em></td></tr>';
        }
        foreach ($rows as $row) {
            $html .= '<tr><td><strong>' . esc_html((string) ($row['field'] ?? '')) . '</strong>' . (!empty($row['historical']) ? '<span class="dzn-record-diagnostics__tag">Historical evidence, kept as recorded</span>' : '') . '</td>';
            $html .= '<td>' . esc_html((string) ($row['expected'] ?? '')) . '</td><td>' . esc_html((string) ($row['actual'] ?? '')) . '</td>';
            $html .= '<td><span class="dzn-status-badge ' . esc_attr(self::expectedBadge((string) ($row['state'] ?? ''))) . '">' . esc_html(ucfirst(str_replace('_', ' ', (string) ($row['state'] ?? '')))) . '</span></td>';
            $html .= '<td><code dir="ltr">' . esc_html((string) ($row['evidence'] ?? '')) . '</code></td></tr>';
        }
        $html .= '</tbody></table>';
        return $html;
    }

    /** @param array<string,mixed> $report */
    private static function related(array $report): string {
        $rows = is_array($report['related'] ?? null) ? $report['related'] : array();
        if ($rows === array()) return '<p>No related record is available to this role.</p>';
        $html = '<ul class="dzn-record-diagnostics__related">';
        foreach ($rows as $row) {
            $label = (string) ($row['label'] ?? '');
            $value = (string) ($row['value'] ?? '');
            if (!empty($row['permitted']) && (string) ($row['url'] ?? '') !== '') {
                $html .= '<li><strong>' . esc_html($label) . '</strong>: <a href="' . esc_url(admin_url((string) $row['url'])) . '">' . esc_html($value) . '</a></li>';
            } else {
                $html .= '<li><strong>' . esc_html($label) . '</strong>: ' . esc_html($value) . ' <span class="dzn-settings-meta">Requires <code dir="ltr">' . esc_html((string) ($row['reason'] ?? 'a capability your role does not hold')) . '</code>; no link is shown.</span></li>';
            }
        }
        return $html . '</ul>';
    }

    /** @param array<string,mixed> $report */
    private static function sources(array $report): string {
        $sources = is_array($report['sources'] ?? null) ? $report['sources'] : array();
        $html = '<table class="widefat striped dzn-settings-table"><thead><tr><th>Source</th><th>State</th><th>Records</th><th>Read at (UTC)</th><th>Data as of (UTC)</th><th>Detail</th></tr></thead><tbody>';
        foreach ($sources as $source) {
            $state = (string) ($source['state'] ?? 'unavailable');
            $html .= '<tr><td><strong>' . esc_html((string) ($source['label'] ?? $source['key'] ?? '')) . '</strong><br><code dir="ltr">' . esc_html((string) ($source['key'] ?? '')) . '</code></td>';
            $html .= '<td><span class="dzn-status-badge ' . esc_attr(self::sourceBadge($state)) . '">' . esc_html(ucfirst($state)) . '</span></td>';
            $html .= '<td>' . esc_html((string) (int) ($source['records'] ?? 0)) . '</td>';
            $html .= '<td><code dir="ltr">' . esc_html((string) ($source['read_at'] ?? '')) . '</code></td>';
            $html .= '<td><code dir="ltr">' . esc_html((string) ($source['data_as_of'] ?? '')) . '</code></td>';
            $html .= '<td>' . esc_html((string) ($source['detail'] ?? '')) . '</td></tr>';
        }
        $html .= '</tbody></table>';
        return $html;
    }

    /** @param array<string,mixed> $report */
    private static function evidenceSection(array $report, string $key): string {
        $extras = is_array($report['extras'] ?? null) ? $report['extras'] : array();
        $state = is_array($report['state'] ?? null) ? $report['state'] : array();
        $html = '';
        if ($key === 'funding') {
            $funding = is_array($state['funding'] ?? null) ? $state['funding'] : array();
            $html .= '<dl class="dzn-record-diagnostics__facts">';
            $html .= '<dt>Permitted</dt><dd>' . (!empty($funding['permitted']) ? 'Yes' : 'No — named, not shown as zero') . '</dd>';
            $html .= '<dt>Available</dt><dd>' . (!empty($funding['available']) ? 'Yes' : 'No — its section is labelled unavailable') . '</dd>';
            $html .= '<dt>Funded</dt><dd>' . (($funding['funded'] ?? null) === null ? 'Not assessed' : (!empty($funding['funded']) ? 'Yes' : 'No funding plan recorded')) . '</dd>';
            $html .= '<dt>Committed sessions</dt><dd>' . ($funding['committed_sessions'] === null ? 'Not assessed' : (int) $funding['committed_sessions']) . '</dd>';
            $html .= '<dt>Effective sessions</dt><dd>' . ($funding['effective_sessions'] === null ? 'Not assessed' : (int) $funding['effective_sessions']) . '</dd>';
            $html .= '</dl>';
            return $html;
        }
        if ($key === 'capacity') {
            $capacity = is_array($state['capacity'] ?? null) ? $state['capacity'] : array();
            $html .= '<dl class="dzn-record-diagnostics__facts">';
            $html .= '<dt>Permitted</dt><dd>' . (!empty($capacity['permitted']) ? 'Yes' : 'No — named, not shown as zero') . '</dd>';
            $html .= '<dt>Claim</dt><dd>#' . (int) ($capacity['claim_id'] ?? 0) . ' · ' . esc_html((string) ($capacity['claim_state'] ?? 'not recorded')) . ((int) ($capacity['claim_count'] ?? 0) > 1 ? ' · ' . (int) $capacity['claim_count'] . ' claims' : '') . '</dd>';
            $html .= '<dt>Intervals</dt><dd>' . (int) ($capacity['interval_count'] ?? 0) . ' · ' . (int) ($capacity['protected'] ?? 0) . ' protected</dd>';
            $html .= '<dt>Recurring order</dt><dd>' . (!empty($capacity['ordered']) ? 'Ordered' : (int) ($capacity['mismatch_count'] ?? 0) . ' mismatch(es)') . '</dd>';
            $html .= '</dl>';
            $mismatches = is_array($capacity['mismatches'] ?? null) ? $capacity['mismatches'] : array();
            if ($mismatches !== array()) {
                $html .= '<ul>';
                foreach ($mismatches as $mismatch) {
                    $html .= '<li>Session ' . (int) ($mismatch['expected_session'] ?? 0) . ' expected ' . esc_html((string) ($mismatch['expected_starts_at_utc'] ?? '')) . ' UTC, actual ' . esc_html((string) ($mismatch['actual_starts_at_utc'] ?? '')) . ' UTC' . ((int) ($mismatch['occupies_session'] ?? 0) > 0 ? ' (session ' . (int) $mismatch['occupies_session'] . ' date)' : '') . '.</li>';
                }
                $html .= '</ul>';
            }
            return $html;
        }
        $evidence = is_array($extras[$key] ?? null) ? $extras[$key] : null;
        if ($evidence === null) {
            return '<p class="dzn-record-diagnostics__unavailable"><strong>' . esc_html(ucfirst($key)) . ' evidence is unavailable or not permitted.</strong> This is not a healthy empty result. See Source freshness and availability.</p>';
        }
        $html .= '<dl class="dzn-record-diagnostics__facts">';
        foreach (self::flatFacts($evidence) as $row) $html .= '<dt>' . esc_html($row[0]) . '</dt><dd>' . esc_html($row[1]) . '</dd>';
        $html .= '</dl>';
        return $html;
    }

    /** @param list<array<string,mixed>> $findings */
    private static function findingList(array $findings): string {
        if ($findings === array()) return '<p>No finding was produced. This is not a healthy result.</p>';
        $html = '<ul class="dzn-record-diagnostics__findings">';
        foreach ($findings as $finding) {
            $status = (string) ($finding['status'] ?? 'unknown');
            $severity = (string) ($finding['severity'] ?? 'warning');
            $html .= '<li class="dzn-record-diagnostics__finding dzn-record-diagnostics__finding--' . esc_attr($severity) . '">';
            $html .= '<span class="dzn-status-badge ' . esc_attr(self::findingBadge($status, $severity)) . '">' . esc_html(ucfirst($status)) . '</span> ';
            $html .= '<strong>' . esc_html((string) ($finding['title'] ?? '')) . '</strong> <span class="dzn-settings-meta">(' . esc_html((string) ($finding['source'] ?? '')) . ')</span>';
            $html .= '<p>' . esc_html((string) ($finding['detail'] ?? '')) . '</p></li>';
        }
        return $html . '</ul>';
    }

    /** @param array<string,mixed> $summary */
    private static function scripts(array $summary): void {
        $endpoint = esc_url(admin_url('admin-post.php'));
        $action = esc_js(RecordDiagnosticsController::ACTION_SECTION);
        $reportAction = esc_js(RecordDiagnosticsController::ACTION_REPORT);
        $nonce = esc_js(wp_create_nonce(RecordDiagnosticsController::ACTION_SECTION));
        $type = esc_js((string) ($summary['type'] ?? ''));
        $id = (int) ($summary['record_id'] ?? 0);
        $returnKey = esc_js((string) ($summary['return_key'] ?? ''));
        echo <<<HTML
<script>
(function(){
  var endpoint = '{$endpoint}', action = '{$action}', reportAction = '{$reportAction}', nonce = '{$nonce}', type = '{$type}', id = '{$id}', returnKey = '{$returnKey}';
  function bindPager(root, details){
    root.querySelectorAll('[data-dzn-record-page]').forEach(function(button){
      button.addEventListener('click', function(){
        details.dataset.dznPage = button.getAttribute('data-dzn-record-page') || '1';
        details.dataset.dznLoaded = '';
        loadSection(details);
      });
    });
  }
  function loadSection(details){
    if (details.dataset.dznLoaded === '1') return;
    var body = details.querySelector('[data-dzn-record-body]');
    if (!body) return;
    details.dataset.dznLoaded = '1';
    body.innerHTML = '<p class="dzn-settings-meta">Loading evidence…</p>';
    var data = new URLSearchParams();
    data.set('action', action); data.set('_wpnonce', nonce); data.set('type', type); data.set('id', id);
    data.set('section', details.dataset.dznRecordSection || ''); data.set('page', details.dataset.dznPage || '1'); data.set('return', returnKey);
    fetch(endpoint, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'}, body:data.toString()})
      .then(function(response){ return response.json(); })
      .then(function(payload){
        if (!payload || !payload.success || !payload.data || !payload.data.html) throw new Error('section_unavailable');
        body.innerHTML = payload.data.html;
        details.dataset.dznLoaded = '1';
        bindPager(body, details);
      })
      .catch(function(){
        details.dataset.dznLoaded = '';
        body.innerHTML = '<div class="notice notice-error inline" role="status"><p>This section could not load. It is reported as unavailable, not healthy.</p></div>';
      });
  }
  document.querySelectorAll('[data-dzn-record-section]').forEach(function(details){
    details.addEventListener('toggle', function(){ if (details.open) loadSection(details); });
    if (details.open) loadSection(details);
  });
  var copy = document.querySelector('[data-dzn-copy-report]');
  var previewButton = document.querySelector('[data-dzn-preview-report]');
  var previewField = document.getElementById('dzn-record-preview');
  var reportStatus = document.querySelector('[data-dzn-report-status]');
  var form = document.getElementById('dzn-record-report-form');
  function reportRequest(){
    var data = new FormData(form);
    data.set('action', reportAction);
    return fetch(form.action, {method:'POST', credentials:'same-origin', body:data})
      .then(function(response){ if (!response.ok) throw new Error('report_unavailable'); return response.text(); })
      .then(function(text){ if (!text || text.indexOf('# ') !== 0) throw new Error('report_incomplete'); return text; });
  }
  if (previewButton && form && previewField){
    previewButton.addEventListener('click', function(){
      previewButton.disabled = true;
      if (reportStatus) reportStatus.textContent = 'Rebuilding preview…';
      reportRequest()
        .then(function(text){ previewField.value = text; if (reportStatus) reportStatus.textContent = 'Preview rebuilt with your current permissions.'; previewButton.disabled = false; })
        .catch(function(){ if (reportStatus) reportStatus.textContent = 'Preview unavailable; nothing was rebuilt.'; previewButton.disabled = false; });
    });
  }
  if (copy && form){
    copy.addEventListener('click', function(){
      copy.disabled = true;
      var original = copy.textContent;
      reportRequest()
        .then(function(text){
          if (navigator.clipboard && navigator.clipboard.writeText) return navigator.clipboard.writeText(text);
          var field = document.createElement('textarea'); field.value = text; document.body.appendChild(field); field.select();
          var ok = document.execCommand('copy'); document.body.removeChild(field);
          if (!ok) throw new Error('copy_unavailable');
        })
        .then(function(){ copy.textContent = 'Copied'; if (reportStatus) reportStatus.textContent = 'Report copied from the server-rebuilt Markdown.'; copy.disabled = false; })
        .catch(function(){ copy.textContent = 'Copy unavailable'; copy.disabled = false; setTimeout(function(){ copy.textContent = original; }, 3000); });
    });
  }
})();
</script>
HTML;
    }

    /** @param list<array<string,mixed>> $sources @return array{available:int,permission:int,unavailable:int,conflict:int} */
    private static function sourceHealth(array $sources): array {
        $health = array('available' => 0, 'permission' => 0, 'unavailable' => 0, 'conflict' => 0);
        foreach ($sources as $source) {
            $state = (string) ($source['state'] ?? 'unavailable');
            if (isset($health[$state])) $health[$state]++;
        }
        return $health;
    }

    private static function card(string $label, string $value, string $detail): void {
        echo '<div class="dzn-record-diagnostics__card"><span>' . esc_html($label) . '</span><strong>' . esc_html($value) . '</strong>';
        if ($detail !== '') echo '<small>' . esc_html($detail) . '</small>';
        echo '</div>';
    }

    /** @return list<array{0:string,1:string}> */
    private static function flatFacts(array $state, string $prefix = ''): array {
        $rows = array();
        foreach ($state as $key => $value) {
            if ($key === 'dependencies' && $prefix === '') continue;
            if (is_array($value)) {
                foreach (self::flatFacts($value, $prefix === '' ? (string) $key : $prefix . ' / ' . $key) as $row) $rows[] = $row;
                continue;
            }
            if (is_bool($value)) $value = $value ? 'yes' : 'no';
            if ($value === null) $value = 'not recorded';
            $label = $prefix === '' ? (string) $key : $prefix . ' / ' . $key;
            $rows[] = array(ucfirst(str_replace('_', ' ', $label)), (string) $value);
        }
        return $rows;
    }

    private static function sectionHint(string $key): string {
        return match ($key) {
            'state' => 'Current state, dependencies and closure blockers.',
            'timeline' => 'Every domain and audit event, paginated. Failed attempts, retry blockers, cleanup and recovery stay distinct.',
            'expected' => 'Expected vs actual with historical evidence kept as recorded.',
            'related' => 'Links only for records your role may open.',
            'sources' => 'Read time, data freshness, records and availability per source.',
            'attendance' => 'Canonical attendance case, evidence and claims.',
            'delivery' => 'Canonical delivery outcome; a schedule is never a delivery.',
            'notifications' => 'Transport and portal notification evidence, never a delivery claim without a receipt.',
            'funding' => 'Term funding plan and committed sessions. Requires the finance view capability.',
            'capacity' => 'Protected capacity intervals and recurring-session order. Requires the finance view capability.',
            default => '',
        };
    }

    private static function findingBadge(string $status, string $severity): string {
        if ($severity === 'critical') return 'is-error';
        return match ($status) {
            'confirmed' => 'is-ok',
            'inferred' => 'is-warn',
            default => 'is-locked',
        };
    }

    private static function attemptBadge(string $state): string {
        return match ($state) {
            'failed' => 'is-error',
            'blocked', 'attempted', 'claimed' => 'is-warn',
            'verified', 'cleanup' => 'is-ok',
            default => 'is-locked',
        };
    }

    private static function expectedBadge(string $state): string {
        return match ($state) {
            'match' => 'is-ok',
            'mismatch', 'contradicted', 'unavailable' => 'is-error',
            'permission' => 'is-locked',
            'not_recorded' => 'is-warn',
            default => 'is-warn',
        };
    }

    private static function sourceBadge(string $state): string {
        return match ($state) {
            'available' => 'is-ok',
            'permission' => 'is-locked',
            'unavailable', 'conflict' => 'is-error',
            default => 'is-error',
        };
    }
}
