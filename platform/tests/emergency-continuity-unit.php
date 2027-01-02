<?php
/**
 * Pure unit proof for the DZN-BCP-001 emergency suspension policy/service.
 * No WordPress, database or network is required.
 */
$GLOBALS['dzn_bcp_test_options'] = array();
if (!function_exists('get_option')) {
    function get_option($key, $default = false) {
        return array_key_exists($key, $GLOBALS['dzn_bcp_test_options']) ? $GLOBALS['dzn_bcp_test_options'][$key] : $default;
    }
}
if (!function_exists('update_option')) {
    function update_option($key, $value, $autoload = null) {
        $GLOBALS['dzn_bcp_test_options'][$key] = $value;
        return true;
    }
}
if (!function_exists('current_user_can')) {
    function current_user_can($capability) { return true; }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
}
if (!isset($GLOBALS['wpdb']) || !is_object($GLOBALS['wpdb'])) {
    $GLOBALS['wpdb'] = new class {
        public string $prefix = 'wp_';
        public array $audit = array();
        public function insert($table, $data): int { $this->audit[] = array($table, $data); return 1; }
    };
}
require_once __DIR__ . '/../../platform/src/Core/Application/EmergencySuspensionPolicy.php';
require_once __DIR__ . '/../../platform/src/Core/Application/EmergencySuspensionService.php';

use Delnavazan\Platform\Core\Application\EmergencySuspensionPolicy;
use Delnavazan\Platform\Core\Application\EmergencySuspensionService;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('Emergency continuity unit failed: ' . $message);
};

$started = EmergencySuspensionService::start(7, 'Iran internet blackout emergency');
$assert(EmergencySuspensionService::isActive(), 'suspension must be active after start');
$assert(str_starts_with($started['id'], 'BCP-'), 'suspension id prefix');
$assert(count($GLOBALS['wpdb']->audit) === 1 && $GLOBALS['wpdb']->audit[0][1]['event_type'] === 'bcp_suspension.started', 'start must be audited');
$assert($GLOBALS['wpdb']->audit[0][1]['aggregate_type'] === 'bcp_suspension', 'audit aggregate type');

$throws = static function (callable $fn, string $message) use ($assert): void {
    try { $fn(); } catch (\Throwable $e) { return; }
    $assert(false, $message);
};
$throws(static fn() => EmergencySuspensionService::start(7, 'duplicate'), 'second active start must be refused');

$before = gmdate('Y-m-d H:i:s', strtotime($started['started_at_utc'] . ' UTC') - 3600);
$insideStart = $started['started_at_utc'];
$insideEnd = gmdate('Y-m-d H:i:s', strtotime($started['started_at_utc'] . ' UTC') + 1);
$futureStart = gmdate('Y-m-d H:i:s', strtotime($started['started_at_utc'] . ' UTC') + 7200);
$futureEnd = gmdate('Y-m-d H:i:s', strtotime($futureStart . ' UTC') + 1800);
$assert(EmergencySuspensionService::occurrenceSuspended(15, $insideStart, $insideEnd), 'active suspension protects current occurrence');
$assert(!EmergencySuspensionService::occurrenceSuspended(15, $before, $started['started_at_utc']), 'occurrence ending at suspension start is not protected');
$assert(EmergencySuspensionService::occurrenceSuspended(16, $futureStart, $futureEnd), 'future occurrence during active suspension is protected');

$exemption = EmergencySuspensionService::exemptTeacher(7, 15, 'Verified stable connectivity');
$assert($exemption['teacher_id'] === 15 && $exemption['authorised_by'] === 7, 'exemption identity');
$assert(!EmergencySuspensionService::occurrenceSuspended(15, $insideStart, $insideEnd), 'exempt teacher occurrence is not protected');
$assert(EmergencySuspensionService::occurrenceSuspended(16, $insideStart, $insideEnd), 'non-exempt teacher remains protected');
$assert(count($GLOBALS['wpdb']->audit) === 2 && $GLOBALS['wpdb']->audit[1][1]['event_type'] === 'bcp_suspension.teacher_exempted', 'exemption must be individually audited');
$throws(static fn() => EmergencySuspensionService::exemptTeacher(7, 15, 'again'), 'duplicate exemption must be refused');
$exclusion = EmergencySuspensionService::sqlProtectedExclusion('l.teacher_id', 'v.starts_at_utc', 'v.ends_at_utc');
$assert(str_contains($exclusion['sql'], 'NOT') && in_array(15, $exclusion['args'], true) && $exclusion['sql'] !== '', 'SQL exclusion contains exemption');

EmergencySuspensionService::removeExemption(7, 15, 'Exemption withdrawn');
$assert(count($GLOBALS['wpdb']->audit) === 3 && $GLOBALS['wpdb']->audit[2][1]['event_type'] === 'bcp_suspension.teacher_exemption_removed', 'removal audited');
$assert(EmergencySuspensionService::occurrenceSuspended(15, $insideStart, $insideEnd), 'removed exemption restores protection');
$throws(static fn() => EmergencySuspensionService::removeExemption(7, 15, 'missing'), 'removing absent exemption must be refused');
EmergencySuspensionService::exemptTeacher(7, 15, 'Exemption re-authorised');
$assert(!EmergencySuspensionService::occurrenceSuspended(15, $insideStart, $insideEnd), 're-authorised exemption applies');
$assert(count($GLOBALS['wpdb']->audit) === 4 && $GLOBALS['wpdb']->audit[3][1]['event_type'] === 'bcp_suspension.teacher_exempted', 're-authorisation audited');

$assert(!EmergencySuspensionService::deadlinePassed($started['started_at_utc'], gmdate('Y-m-d H:i:s', strtotime($started['started_at_utc'] . ' UTC') + 30 * 86400)), 'deadline cannot pass during active suspension');
$assert(EmergencySuspensionService::deadlinesDeferred(), 'deadlines deferred while active');
$assert(EmergencySuspensionService::notificationsPaused(), 'deadline notices paused while active');
$assert(EmergencySuspensionService::intakePaused(), 'public intake paused while active');

sleep(1);
$reopened = EmergencySuspensionService::reopen(7, 'Connectivity restored', 1);
$assert($reopened['grace_days'] === EmergencySuspensionPolicy::MIN_GRACE_DAYS, 'grace must be clamped to minimum 7 days');
$reopenedAt = $reopened['reopened_at_utc'];
$graceUntil = $reopened['grace_until_utc'];
$assert(strtotime($graceUntil . ' UTC') - strtotime($reopenedAt . ' UTC') === 7 * 86400, 'reopen grace is exactly seven days when requested below minimum');
$assert(EmergencySuspensionService::isActive() === false, 'suspension inactive after reopen');
$assert(EmergencySuspensionService::occurrenceSuspended(15, $insideStart, $insideEnd) === false, 'exempt teacher remains exempt in closed window');
$assert(EmergencySuspensionService::occurrenceSuspended(16, $insideStart, $insideEnd), 'historical protected occurrence remains protected after reopen');
$assert(!EmergencySuspensionService::occurrenceSuspended(16, $futureStart, $futureEnd), 'after reopening, an occurrence starting after reopened_at is not protected');
$assert(!EmergencySuspensionService::occurrenceSuspended(16, $graceUntil, gmdate('Y-m-d H:i:s', strtotime($graceUntil . ' UTC') + 1800)), 'after reopening, an occurrence starting after reopened_at is not protected');
$assert(EmergencySuspensionService::deadlinePassed($started['started_at_utc'], gmdate('Y-m-d H:i:s', strtotime($graceUntil . ' UTC') - 1)) === false, 'stored deadline remains deferred inside grace');
$assert(EmergencySuspensionService::deadlinePassed($started['started_at_utc'], $graceUntil) === true, 'stored deadline expires at grace boundary');
$assert(EmergencySuspensionService::deadlinePassed($started['started_at_utc'], gmdate('Y-m-d H:i:s', strtotime($graceUntil . ' UTC') + 1), false) === true, 'strict deadline check after grace');
$assert(EmergencySuspensionService::deadlinePassed(gmdate('Y-m-d H:i:s', strtotime($graceUntil . ' UTC') + 86400), $graceUntil) === false, 'later stored deadline is not shortened by grace');
$assert(EmergencySuspensionService::deadlinesDeferred(gmdate('Y-m-d H:i:s', strtotime($graceUntil . ' UTC') - 1)) === true, 'deadlines deferred inside grace');
$assert(EmergencySuspensionService::deadlinesDeferred($graceUntil) === false, 'deferral ends at grace boundary');
$assert(EmergencySuspensionService::notificationsPaused(gmdate('Y-m-d H:i:s', strtotime($graceUntil . ' UTC') - 1)) === true, 'notices paused inside grace');
$assert(EmergencySuspensionService::notificationsPaused($graceUntil) === false, 'notices resume at grace boundary');
$assert(EmergencySuspensionService::intakePaused() === false, 'public intake resumes after reopen');
$assert(EmergencySuspensionService::effectiveDeadlineUtc($started['started_at_utc']) === $graceUntil, 'effective deadline uses grace when later');
$assert(EmergencySuspensionService::effectiveDeadlineUtc(gmdate('Y-m-d H:i:s', strtotime($graceUntil . ' UTC') + 3600)) === gmdate('Y-m-d H:i:s', strtotime($graceUntil . ' UTC') + 3600), 'effective deadline keeps later stored deadline');

$assert(EmergencySuspensionService::proceedsToOffer('active', $started['started_at_utc'], gmdate('Y-m-d H:i:s', strtotime($graceUntil . ' UTC') - 1)) === true, 'reservation proceeds inside grace');
$assert(EmergencySuspensionService::proceedsToOffer('active', $started['started_at_utc'], $graceUntil) === false, 'reservation lapses at grace boundary');
$assert(EmergencySuspensionService::continuationCapacityEffective('conflicted', $started['started_at_utc'], gmdate('Y-m-d H:i:s', strtotime($graceUntil . ' UTC') - 1)) === false, 'conflicted reservation never holds capacity');

$assert(count($GLOBALS['wpdb']->audit) === 5 && $GLOBALS['wpdb']->audit[4][1]['event_type'] === 'bcp_suspension.reopened', 'reopen audited');

// Second suspension after prior grace; latest grace never shortens.
$second = EmergencySuspensionService::start(7, 'Second suspension');
$state = EmergencySuspensionService::state();
$assert(count($state['suspensions']) === 2 && EmergencySuspensionPolicy::activeSuspension($state) !== null, 'second suspension record appended');
$assert(EmergencySuspensionService::effectiveDeadlineUtc($started['started_at_utc']) === null, 'active suspension makes effective deadline unbounded');
$assert(EmergencySuspensionService::deadlinePassed('2020-01-01 00:00:00', gmdate('Y-m-d H:i:s')) === false, 'no deadline passes while active');
$stateBad = EmergencySuspensionPolicy::normaliseState(array('version' => 'x', 'suspensions' => array('bad', array('id' => 'x', 'started_at_utc' => 'bad'))));
$assert($stateBad === EmergencySuspensionPolicy::emptyState(), 'malformed options are ignored safely');

echo "Emergency continuity unit passed\n";
