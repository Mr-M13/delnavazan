<?php
/** Isolated, read-only Persian portal error rendering with synthetic models. */
define('ABSPATH', dirname(__DIR__, 2) . '/');
function home_url($path = '') { return 'https://example.invalid' . $path; }
function esc_url($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return esc_html($text); }
function esc_html_e($text, $domain = '') { echo esc_html($text); }
function esc_attr_e($text, $domain = '') { echo esc_attr($text); }
function is_user_logged_in() { return false; }
function dzn_theme_portal_component($name, $args) {}
function dzn_theme_teacher_portal_component($name, $args) {}
function dzn_theme_component($name, $args) {}
function dzn_theme_teacher_portal_notices($screen) { return array(); }
function wp_login_url($url = '') { return 'https://example.invalid/login'; }
function wp_logout_url($url = '') { return 'https://example.invalid/logout'; }
function number_format_i18n($num) { return (string) $num; }
function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
function wp_unslash($v) { return $v; }
require_once ABSPATH . 'theme/inc/reschedule-notice.php';

$assert = static function (bool $value, string $description): void {
    if (!$value) throw new RuntimeException($description);
};
$studentFile = ABSPATH . 'theme/template-parts/portal/shell.php';
$teacherFile = ABSPATH . 'theme/template-parts/teacher-portal/shell.php';
$render = static function(string $file, array $model, string $screen): string {
    ob_start();
    (static function() use ($file, $model, $screen): void { $args = array('model' => $model, 'screen' => $screen); include $file; })();
    return ob_get_clean();
};
$baseStudent = array('state' => 'ok', 'available' => true, 'navigation' => array());
$baseTeacher = array('available' => true, 'navigation' => array());

$healthy = $render($studentFile, $baseStudent, 'home');
$assert(strpos($healthy, 'موقتاً در دسترس نیست') === false, 'Healthy student falsely warned');
$studentUnavailable = $render($studentFile, $baseStudent + array('read_health' => array(
    'post_intro' => array('state' => 'unavailable', 'correlation_id' => 'abc'),
    'reschedule_proposals' => array('state' => 'unavailable', 'correlation_id' => 'def'),
)), 'home');
$assert(substr_count($studentUnavailable, 'role="alert"') === 1, 'Repeated student alerts must be combined');
$assert(str_contains($studentUnavailable, 'dir="rtl"') && str_contains($studentUnavailable, 'تلاش دوباره'), 'Missing student RTL/retry');
$assert(str_contains($studentUnavailable, 'اطلاعات ادامهٔ ثبت‌نام و پرداخت') && str_contains($studentUnavailable, 'درخواست‌های تغییر زمان کلاس'), 'Missing failed student service labels');
$assert(!str_contains($studentUnavailable, 'correlation_id') && !str_contains($studentUnavailable, 'abc'), 'Diagnostic data should not appear in browser');

// Reschedule outcome and pending-proposal visibility: controlled codes, one clear next step.
$_GET = array('reschedule_status' => 'failed', 'reschedule_code' => 'teacher_unavailable', 'reschedule_notice' => '<script>alert(1)</script>');
$studentFailed = $render($studentFile, $baseStudent, 'home');
$assert(str_contains($studentFailed, 'این زمان خارج از زمان‌های در دسترس مدرس است') && str_contains($studentFailed, 'role="alert"'), 'Failed reschedule decision must show the specific safe reason');
$assert(!str_contains($studentFailed, '<script>') && !str_contains($studentFailed, 'reschedule_notice'), 'Reschedule outcome must never echo raw query text');
$_GET = array('reschedule_status' => 'failed', 'reschedule_code' => 'crafted_code');
$studentUnknown = $render($studentFile, $baseStudent, 'home');
$assert(str_contains($studentUnknown, 'پاسخ شما ثبت نشد یا این پیشنهاد دیگر معتبر نیست'), 'Unknown reschedule code must fall back to the generic message');
$_GET = array('reschedule_status' => 'ok', 'reschedule_code' => 'replacement_accepted');
$studentAccepted = $render($studentFile, $baseStudent, 'home');
$assert(str_contains($studentAccepted, 'جلسهٔ جبرانی پذیرفته شد و زمان آن قطعی شد') && str_contains($studentAccepted, 'role="status"'), 'Accepted replacement must be visibly confirmed');
$_GET = array('reschedule_status' => 'failed', 'reschedule_code' => 'reschedule_proposal_already_decided');
$studentAlready = $render($studentFile, $baseStudent, 'home');
$assert(str_contains($studentAlready, 'این پیشنهاد دیگر قابل پاسخ نیست'), 'Superseded proposal must explain the stale action clearly');
$_GET = array('reschedule_status' => 'failed', 'reschedule_code' => 'replacement_accepted');
$studentMismatchFailure = $render($studentFile, $baseStudent, 'home');
$assert(!str_contains($studentMismatchFailure, 'جلسهٔ جبرانی پذیرفته شد') && str_contains($studentMismatchFailure, 'پاسخ شما ثبت نشد یا این پیشنهاد دیگر معتبر نیست') && str_contains($studentMismatchFailure, 'role="alert"'), 'Successful outcome code paired with failed status must fall back to the failure notice');
$_GET = array('reschedule_status' => 'ok', 'reschedule_code' => 'teacher_unavailable');
$studentMismatchOk = $render($studentFile, $baseStudent, 'home');
$assert(!str_contains($studentMismatchOk, 'خارج از زمان‌های در دسترس مدرس') && str_contains($studentMismatchOk, 'پاسخ شما به پیشنهاد تغییر زمان ثبت شد') && str_contains($studentMismatchOk, 'role="status"'), 'Failure outcome code paired with ok status must fall back to the generic success notice');
$_GET = array('reschedule_status' => 'ok', 'reschedule_code' => 'crafted_code');
$studentUnknownOk = $render($studentFile, $baseStudent, 'home');
$assert(str_contains($studentUnknownOk, 'پاسخ شما به پیشنهاد تغییر زمان ثبت شد') && !str_contains($studentUnknownOk, 'crafted_code'), 'Unknown success code must fall back without echoing URL text');

$pendingModel = $baseStudent + array('reschedule_proposals' => array(array(
    'proposal_uid' => 'PROPOSAL-1', 'kind_label' => 'تغییر زمان کلاس', 'instrument' => 'سه‌تار', 'teacher' => 'مدرس نمونه',
    'original_date' => '۱۰ آبان', 'original_time' => '۱۸:۰۰', 'original_starts_at_iso' => '2026-11-01T14:30:00Z',
    'date' => '۱۲ آبان', 'time' => '۱۹:۰۰–۱۹:۳۰', 'starts_at_iso' => '2026-11-03T15:30:00Z', 'timezone_label' => 'تهران · Asia/Tehran',
    'action_url' => 'https://example.invalid/wp-admin/admin-post.php?action=dzn_student_reschedule_decision',
    'nonce' => 'nonce-reschedule', 'decision_key' => 'decision-key-1',
)));
$_GET = array();
$studentPending = $render($studentFile, $pendingModel, 'account');
$assert(str_contains($studentPending, 'dzn-reschedule-alert') && str_contains($studentPending, '1 پیشنهاد تغییر زمان کلاس در انتظار پاسخ شماست'), 'A pending reschedule proposal must surface on every Student portal screen');
$assert(str_contains($studentPending, 'href="https://example.invalid/student-portal/#dzn-student-reschedule"'), 'Pending reschedule alert must link to the action section');
$rescheduleFile = ABSPATH . 'theme/template-parts/portal/reschedule.php';
ob_start();
(static function() use ($rescheduleFile, $pendingModel): void { $args = array('items' => $pendingModel['reschedule_proposals']); include $rescheduleFile; })();
$rescheduleHtml = (string) ob_get_clean();
$assert(str_contains($rescheduleHtml, 'id="dzn-student-reschedule"') && str_contains($rescheduleHtml, 'name="proposal_uid" value="PROPOSAL-1"') && str_contains($rescheduleHtml, 'name="decision" value="accept"') && str_contains($rescheduleHtml, 'name="decision" value="reject"'), 'Pending proposal card must expose the anchored accept/reject actions');
ob_start();
(static function() use ($rescheduleFile): void { $args = array('items' => array()); include $rescheduleFile; })();
$assert(trim((string) ob_get_clean()) === '', 'An empty pending list must not render a contradictory empty section below the top-level outcome');

$teacherHealthy = $render($teacherFile, $baseTeacher, 'classes');
$assert(strpos($teacherHealthy, 'موقتاً در دسترس نیست') === false, 'Healthy teacher falsely warned');
$teacherUnavailable = $render($teacherFile, $baseTeacher + array('read_health' => array(
    'teacher_booking_requests' => array('state' => 'unavailable'),
    'teacher_post_intro_outcomes' => array('state' => 'unavailable'),
)), 'classes');
$assert(substr_count($teacherUnavailable, 'role="alert"') === 1, 'Repeated teacher alerts must be combined');
$assert(str_contains($teacherUnavailable, 'dir="rtl"') && str_contains($teacherUnavailable, 'تلاش دوباره'), 'Missing teacher RTL/retry');
$assert(str_contains($teacherUnavailable, 'درخواست‌های آشنایی') && str_contains($teacherUnavailable, 'تأیید نتیجهٔ کلاس آشنایی'), 'Teacher failed read sections not identified');
// Teacher optional read contract: successful data, genuine empty, failure and retry.
if (!function_exists('add_filter')) { function add_filter($tag, $callback, $priority = 10, $accepted = 1) {} }
if (!function_exists('do_action')) { function do_action($tag, $payload) {} }
if (!class_exists(\Delnavazan\Platform\Portals\PortalAuthenticatedReadService::class)) {
    require_once ABSPATH . 'platform/src/Portals/PortalAuthenticatedReadService.php';
}
require_once ABSPATH . 'theme/inc/platform-bridge.php';
$health = array();
$valid = dzn_theme_platform_teacher_optional_read('teacher_booking_requests', static fn() => array(array('ref' => 'OWNED-TEACHER-1')), $health);
$assert(count($valid) === 1 && $health['teacher_booking_requests']['state'] === 'ok', 'Teacher owned result unavailable');
$empty = dzn_theme_platform_teacher_optional_read('teacher_booking_requests', static fn() => array(), $health);
$assert($empty === array() && $health['teacher_booking_requests']['state'] === 'ok', 'Teacher genuine empty mislabeled');
$failed = dzn_theme_platform_teacher_optional_read('teacher_booking_requests', static function () { throw new RuntimeException('PRIVATE_SQL_SECRET'); }, $health);
$assert($failed === array() && $health['teacher_booking_requests']['state'] === 'unavailable', 'Teacher exception silently empty');
$assert(!str_contains(json_encode($health), 'PRIVATE_SQL_SECRET'), 'Teacher exception leaked details');
$retry = dzn_theme_platform_teacher_optional_read('teacher_booking_requests', static fn() => array(array('ref' => 'OWNED-TEACHER-1')), $health);
$assert(count($retry) === 1 && $health['teacher_booking_requests']['state'] === 'ok', 'Teacher retry did not recover');

// Teacher recovery copy must match terminal failure reasons and retain both escalation and the
// current failure/expiry reason when three historical rejections exist.
$terminalTerm = dzn_theme_platform_teacher_reschedule_attention_copy(array('proposal_state' => 'failed', 'failure_code' => 'term_not_current', 'request_kind' => 'reschedule', 'rejection_count' => 0), '');
$assert(str_contains($terminalTerm['message'], 'ترم این جلسه دیگر جاری نیست') && $terminalTerm['retryable'] === false && $terminalTerm['primary'] === 'بررسی با مدیر آموزشگاه' && $terminalTerm['due'] === 'نیازمند بررسی مدیر', 'Term-not-current failure must advise administrator review, not a fresh time');
$terminalAssignment = dzn_theme_platform_teacher_reschedule_attention_copy(array('proposal_state' => 'failed', 'failure_code' => 'stale_teacher_assignment', 'request_kind' => 'reschedule', 'rejection_count' => 0), '');
$assert(str_contains($terminalAssignment['message'], 'دسترسی مدرس این جلسه تغییر کرده است') && $terminalAssignment['retryable'] === false && $terminalAssignment['primary'] === 'بررسی با مدیر آموزشگاه', 'Stale assignment failure must advise administrator review, not a fresh time');
$escalatedFailed = dzn_theme_platform_teacher_reschedule_attention_copy(array('proposal_state' => 'failed', 'failure_code' => 'term_not_current', 'request_kind' => 'reschedule', 'rejection_count' => 3), '');
$assert(str_contains($escalatedFailed['message'], 'سه بار') && str_contains($escalatedFailed['message'], 'ترم این جلسه دیگر جاری نیست') && str_contains($escalatedFailed['message'], 'علت بسته‌شدن پیشنهاد اخیر') && !str_contains($escalatedFailed['message'], 'زمان تازه‌ای پیشنهاد دهید') && !str_contains($escalatedFailed['message'], 'با هنرجو صحبت کنید') && $escalatedFailed['retryable'] === false, 'Escalated failed proposal must retain the reason without a conflicting retry instruction');
$escalatedExpired = dzn_theme_platform_teacher_reschedule_attention_copy(array('proposal_state' => 'expired', 'failure_code' => 'proposal_expired', 'request_kind' => 'reschedule', 'rejection_count' => 3), '۱۲ آبان ۱۹:۰۰');
$assert(str_contains($escalatedExpired['message'], 'سه بار') && str_contains($escalatedExpired['message'], 'مهلت پاسخ') && str_contains($escalatedExpired['message'], 'علت بسته‌شدن پیشنهاد اخیر') && !str_contains($escalatedExpired['message'], 'زمان تازه‌ای پیشنهاد دهید') && !str_contains($escalatedExpired['message'], 'با هنرجو صحبت کنید') && $escalatedExpired['retryable'] === false && $escalatedExpired['primary'] === 'در انتظار اقدام مدیر', 'Escalated expired proposal must retain the expiry reason without a conflicting retry instruction');
echo "Portal Persian RTL warning and teacher optional reads PASS\n";
