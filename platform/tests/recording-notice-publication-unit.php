<?php
/**
 * Synthetic execution coverage for the central consent-notice publication guard.
 * Every publication path shares RecordingNoticePublicationService::publish(), so an
 * unresolved placeholder, draft marker, unsafe markup or short body must refuse
 * before any write, while an approved notice publishes normally.
 */
namespace {
    if (!function_exists('wp_kses_post')) {
        function wp_kses_post(string $value): string { return (string) preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $value); }
    }
    if (!function_exists('wp_strip_all_tags')) {
        function wp_strip_all_tags(string $value): string { return trim(strip_tags($value)); }
    }
    if (!function_exists('do_action')) {
        function do_action(string $hook, mixed ...$args): void { $GLOBALS['dzn_notice_actions'][] = array($hook, $args); }
    }
    if (!function_exists('esc_html')) {
        function esc_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
    }
    if (!class_exists('DznNoticeFakeWpdb')) {
        final class DznNoticeFakeWpdb {
            public string $prefix = 'wp_';
            public string $last_error = '';
            public int $inserts = 0;
            public function prepare(string $sql, mixed ...$args): string { return $sql; }
            public function get_var(string $sql): mixed { return 0; }
            public function insert(string $table, array $data): int { $this->inserts++; return 1; }
        }
    }
    $GLOBALS['dzn_notice_previous_wpdb'] = $GLOBALS['wpdb'] ?? null;
    $GLOBALS['wpdb'] = new DznNoticeFakeWpdb();
    $GLOBALS['dzn_notice_actions'] = array();
}

namespace Delnavazan\Platform\Core\Application {
    require_once __DIR__ . '/../src/Core/Support/Identifier.php';
    require_once __DIR__ . '/../src/Core/Application/ConsentPurposeRegistry.php';
    require_once __DIR__ . '/../src/Core/Application/RecordingDecisionAuthorityService.php';
    require_once __DIR__ . '/../src/Core/Application/ConsentNoticeDraftValidator.php';
    require_once __DIR__ . '/../src/Core/Application/RecordingNoticePublicationService.php';

    use InvalidArgumentException;

    $assert = static function (bool $ok, string $message): void {
        if (!$ok) throw new \RuntimeException('Recording notice publication unit failed: ' . $message);
    };
    $service = new RecordingNoticePublicationService();
    $good = str_repeat('Approved consent notice text for publication. ', 2);
    $published = $service->publish(RecordingDecisionAuthorityService::AUDIENCE_STUDENT_RECORDING, 'en', $good, 1);
    $assert(($published['version'] ?? 0) === 1 && ($published['audience'] ?? '') === RecordingDecisionAuthorityService::AUDIENCE_STUDENT_RECORDING, 'approved notice must publish');
    $assert((string) ($published['uid'] ?? '') !== '', 'approved notice must receive a uid');
    $assert(count($GLOBALS['dzn_notice_actions']) === 1 && ($GLOBALS['dzn_notice_actions'][0][0] ?? '') === 'dzn_recording_notice_published', 'approved publication must emit the publication action');

    foreach (array(
        'body_too_short' => 'Short notice',
        'unresolved_placeholder' => $good . ' [[RETENTION_PERIOD]]',
        'draft_marker_present' => $good . ' DRAFT',
        'unsafe_markup' => $good . ' <script>alert(1)</script>',
    ) as $expected => $body) {
        $caught = null;
        try {
            $service->publish(RecordingDecisionAuthorityService::AUDIENCE_STUDENT_RECORDING, 'en', $body, 1);
        } catch (\Throwable $error) {
            $caught = $error;
        }
        $assert($caught instanceof InvalidArgumentException && $caught->getMessage() === $expected, 'invalid notice must refuse with ' . $expected);
    }
    $assert($GLOBALS['wpdb']->inserts === 1, 'refused notices must not write a version row');
}

namespace Delnavazan\Platform\Admin\Controller {
    require_once __DIR__ . '/../src/Admin/Controller/RecordingNoticeAdminController.php';

    $render = (new \ReflectionClass(RecordingNoticeAdminController::class))->getMethod('renderNotice');
    $render->setAccessible(true);
    foreach (array('body_too_short', 'unresolved_placeholder', 'draft_marker_present', 'unsafe_markup') as $code) {
        ob_start();
        $render->invoke(null, $code, '', '', 0, 0);
        $html = (string) ob_get_clean();
        if (strpos($html, 'notice-error') === false || strpos($html, '<p>') === false) {
            throw new \RuntimeException('Recording notice publication unit failed: missing operator sentence for ' . $code);
        }
    }
    $GLOBALS['wpdb'] = $GLOBALS['dzn_notice_previous_wpdb'];
}
