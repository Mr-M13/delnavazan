<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Admin\View\RecordDiagnosticsView;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsContext;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsReadService;
use Delnavazan\Platform\Core\Application\Diagnostics\RecordDiagnosticsRedaction;

/**
 * The read-only record Inspect route.
 *
 * It is deliberately not a search screen: a link is issued with the exact record identity the
 * operator is already looking at. A direct URL is still accepted, but the same entry capability,
 * record capability, section capabilities and related-navigation capabilities are checked again
 * on every request. The page has no POST command other than the read-only Markdown download.
 */
final class RecordDiagnosticsController {
    public const PAGE = 'dzn-record-diagnostics';
    public const CAP = RecordDiagnosticsReadService::BASE_CAP;
    public const ACTION_SECTION = 'dzn_record_diagnostics_section';
    public const ACTION_REPORT = 'dzn_record_diagnostics_report';
    public const FILTER = 'dzn_record_inspect_url';

    /** Operator sentences for request-boundary and source codes that can reach the screen. */
    private const REFUSAL_SENTENCES = array(
        'record_identity_required' => 'A record type and exact record id are required.',
        'record_type_not_supported' => 'That record type is not supported by record diagnostics.',
        'section_not_supported' => 'That evidence section is not available.',
        'query_failed' => 'The stored evidence could not be read. It is reported as unavailable, not healthy.',
        'audit_read_failed' => 'The audit timeline could not be read. It is reported as unavailable, not empty.',
        'record_not_found' => 'That record does not exist.',
        'record_source_unavailable' => 'The record could not be read safely. It is reported as unavailable, not missing.',
        'invalid_record_context' => 'This record context is invalid or expired. Open Inspect again from the record.',
    );

    public static function register(): void {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_post_' . self::ACTION_SECTION, array(__CLASS__, 'ajaxSection'));
        add_action('admin_post_' . self::ACTION_REPORT, array(__CLASS__, 'downloadReport'));
        add_filter(self::FILTER, array(__CLASS__, 'inspectUrl'), 10, 3);
    }

    public static function menu(): void {
        if (!function_exists('add_submenu_page')) return;
        add_submenu_page(null, 'Record diagnostics', 'Record diagnostics', self::CAP, self::PAGE, array(__CLASS__, 'screen'));
    }

    public static function screen(): void {
        if (!current_user_can(self::CAP)) wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        $type = RecordDiagnosticsContext::normaliseType($_GET['type'] ?? '');
        $id = isset($_GET['id']) && is_scalar($_GET['id']) ? absint($_GET['id']) : 0;
        if ($type === '' || $id < 1) wp_die('A record type and exact record id are required.', 'Delnavazan', array('response' => 400));
        try {
            $context = self::context($type, $id);
            $service = new RecordDiagnosticsReadService();
            $summary = $service->summary($type, $id, $context['return']);
        } catch (\RuntimeException $error) {
            self::failure($error);
            return;
        }
        $preview = '';
        try {
            // The preview is rebuilt server-side (and therefore capability-checked) for the
            // operator's current role. It is read-only; the report form can refresh it with the
            // issue description through the same permission-checked download action.
            $preview = $service->markdown($type, $id, $context['return']);
        } catch (\Throwable) {
            $preview = "The redacted Markdown preview is unavailable for this request. No report content was produced.\n";
        }
        $summary['type'] = $type;
        $summary['record_id'] = $id;
        $summary['return_key'] = $context['return'];
        $summary['context_token'] = $context['token'];
        RecordDiagnosticsView::render($summary, $preview);
    }

    public static function ajaxSection(): void {
        // The Inspect context token is display context, never an access grant. The lazy section
        // request deliberately omits ctx verification: it re-resolves the exact record and
        // re-checks entry and section capabilities server-side on every POST, and `return` is
        // normalised and only affects display links. A direct section POST therefore cannot read
        // more than a direct GET URL without a token.
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') wp_send_json_error(array('message' => 'Method not allowed'), 405);
        if (!current_user_can(self::CAP)) wp_send_json_error(array('message' => 'Forbidden'), 403);
        check_admin_referer(self::ACTION_SECTION);
        $type = RecordDiagnosticsContext::normaliseType($_POST['type'] ?? '');
        $id = isset($_POST['id']) && is_scalar($_POST['id']) ? absint($_POST['id']) : 0;
        $section = isset($_POST['section']) && is_scalar($_POST['section']) ? sanitize_key(wp_unslash((string) $_POST['section'])) : '';
        $page = isset($_POST['page']) && is_scalar($_POST['page']) ? max(1, absint($_POST['page'])) : 1;
        $return = isset($_POST['return']) && is_scalar($_POST['return']) ? sanitize_key(wp_unslash((string) $_POST['return'])) : '';
        if ($type === '' || $id < 1 || $section === '') wp_send_json_error(array('message' => 'Record context incomplete'), 400);
        try {
            $result = (new RecordDiagnosticsReadService())->section($type, $id, $section, $page, 25, $return);
            wp_send_json_success(array('html' => RecordDiagnosticsView::section($result)));
        } catch (\RuntimeException $error) {
            $status = $error->getMessage() === 'Unauthorized' ? 403 : 200;
            wp_send_json_error(array(
                'message' => $status === 403 ? 'Forbidden' : 'This section is unavailable. It is not reported as healthy.',
                'code' => $status === 403 ? 'forbidden' : 'section_unavailable',
            ), $status);
        } catch (\Throwable) {
            wp_send_json_error(array('message' => 'This section is unavailable. It is not reported as healthy.', 'code' => 'section_unavailable'), 200);
        }
    }

    public static function downloadReport(): void {
        if (!current_user_can(self::CAP)) wp_die('Forbidden', 'Delnavazan', array('response' => 403));
        check_admin_referer(self::ACTION_REPORT);
        $type = RecordDiagnosticsContext::normaliseType($_POST['type'] ?? '');
        $id = isset($_POST['id']) && is_scalar($_POST['id']) ? absint($_POST['id']) : 0;
        if ($type === '' || $id < 1) wp_die('A record type and exact record id are required.', 'Delnavazan', array('response' => 400));
        $issueDescription = isset($_POST['issue_description']) && is_scalar($_POST['issue_description'])
            ? RecordDiagnosticsRedaction::issueDescription(wp_unslash((string) $_POST['issue_description']))
            : '';
        try {
            $context = self::context($type, $id);
            $markdown = (new RecordDiagnosticsReadService())->markdown($type, $id, $context['return'], $issueDescription);
        } catch (\RuntimeException $error) {
            self::failure($error);
            return;
        }
        nocache_headers();
        header('Content-Type: text/markdown; charset=utf-8');
        header('Content-Disposition: attachment; filename="dzn-record-diagnostics-' . $type . '-' . $id . '-' . gmdate('Ymd-His') . '.md"');
        echo $markdown;
        exit;
    }

    /**
     * Inspect seam consumed by the Academy and other record lists. It only returns a URL when the
     * actor can open the exact record's diagnostics; otherwise the list renders no dead control.
     */
    public static function inspectUrl(string $url, string $aggregate, int $id): string {
        $aggregate = RecordDiagnosticsContext::normaliseType($aggregate);
        if ($aggregate === '' || $id < 1) return is_string($url) ? $url : '';
        $service = new RecordDiagnosticsReadService();
        if (!$service->canOpen($aggregate)) return is_string($url) ? $url : '';
        return self::link($aggregate, $id, 'academy');
    }

    /** The exact-record Inspect link rendered on the Class or Term record page itself. */
    public static function recordLink(string $type, int $id, string $returnKey): string {
        $type = RecordDiagnosticsContext::normaliseType($type);
        if ($type === '' || $id < 1) return '';
        if (!(new RecordDiagnosticsReadService())->canOpen($type)) return '';
        return self::link($type, $id, $returnKey);
    }

    private static function link(string $type, int $id, string $returnKey): string {
        $return = RecordDiagnosticsContext::normaliseReturn($returnKey, $type);
        $token = RecordDiagnosticsContext::issue($type, $id, $return, get_current_user_id(), wp_salt('dzn_record_diagnostics'));
        return admin_url('admin.php?' . http_build_query(array(
            'page' => self::PAGE,
            'type' => $type,
            'id' => $id,
            'return' => $return,
            'ctx' => $token,
        ), '', '&', PHP_QUERY_RFC3986));
    }

    /** @return array{return:string,token:string} */
    private static function context(string $type, int $id): array {
        $return = RecordDiagnosticsContext::normaliseReturn($_REQUEST['return'] ?? '', $type);
        $token = isset($_REQUEST['ctx']) && is_scalar($_REQUEST['ctx']) ? sanitize_text_field(wp_unslash((string) $_REQUEST['ctx'])) : '';
        if ($token !== '') {
            $verified = RecordDiagnosticsContext::verify($token, $type, $id, get_current_user_id(), wp_salt('dzn_record_diagnostics'));
            if ($verified === null) throw new \RuntimeException('invalid_record_context');
            $return = $verified;
        }
        return array('return' => $return, 'token' => $token);
    }

    private static function failure(\RuntimeException $error): void {
        $code = $error->getMessage();
        $status = match ($code) {
            'record_not_found' => 404,
            'record_source_unavailable' => 503,
            'invalid_record_context' => 403,
            default => 403,
        };
        $sentence = self::REFUSAL_SENTENCES[$code] ?? 'Forbidden';
        wp_die($sentence, 'Delnavazan', array('response' => $status));
    }
}
