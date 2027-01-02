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
        public $dbh = true;
        public array $audit = array();
        public string $lockResult = '1';
        public string $last_error = '';
        public string $last_query = '';
        public array $results = array();
        public bool $failAudit = false;
        public function insert($table, $data) { if ($this->failAudit) return false; $this->audit[] = array($table, $data); return 1; }
        public function prepare($query, ...$args): string { return (string) $query; }
        public function get_var($query) {
            if (stripos((string) $query, 'GET_LOCK') !== false) return $this->lockResult;
            return '1';
        }
        public function get_results($query): array {
            $this->last_query = (string) $query;
            return $this->results;
        }
    };
}
require_once __DIR__ . '/../../platform/src/Core/Application/EmergencySuspensionPolicy.php';
require_once __DIR__ . '/../../platform/src/Core/Application/EmergencySuspensionService.php';
require_once __DIR__ . '/../../platform/src/Core/Infrastructure/Repository/CanonicalContinuationRepository.php';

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

$throws = static function (callable $fn, string $message, ?string $expectedCode = null) use ($assert): void {
    try { $fn(); } catch (\Throwable $e) {
        if ($expectedCode !== null) $assert($e->getMessage() === $expectedCode, $message . ' (got ' . $e->getMessage() . ')');
        return;
    }
    $assert(false, $message);
};
$throws(static fn() => EmergencySuspensionService::start(7, 'duplicate'), 'second active start must be refused');

$before = gmdate('Y-m-d H:i:s', strtotime($started['started_at_utc'] . ' UTC') - 3600);
$insideStart = $started['started_at_utc'];
$insideEnd = gmdate('Y-m-d H:i:s', strtotime($started['started_at_utc'] . ' UTC') + 1);
$futureStart = gmdate('Y-m-d H:i:s', strtotime($started['started_at_utc'] . ' UTC') + 7200);
$futureEnd = gmdate('Y-m-d H:i:s', strtotime($futureStart . ' UTC') + 1800);
$assert(EmergencySuspensionService::occurrenceSuspended(15, $insideStart, $insideEnd), 'active suspension protects current occurrence');
$assert(EmergencySuspensionService::teacherSuspended(15) && EmergencySuspensionService::teacherSuspended(16), 'active suspension protects every non-exempt Teacher');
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
$assert(EmergencySuspensionService::teacherSuspended(15) === false && EmergencySuspensionService::teacherSuspended(16) === false, 'reopened historical suspension no longer makes Teachers teacher-suspended');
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
$assert(EmergencySuspensionPolicy::isCorrupt($stateBad), 'malformed options must mark state corrupt rather than inactive');

// Reservation capacity SQL follows the suspension/grace effective deadline.
$repo = new \Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalContinuationRepository();
$query = static function(string $now) use ($repo): string {
    $GLOBALS['wpdb']->last_query = '';
    $repo->effectiveReservationsInRange(41, '2027-01-01 00:00:00', '2027-01-02 00:00:00', $now);
    return $GLOBALS['wpdb']->last_query;
};
$reopen2 = EmergencySuspensionService::reopen(7, 'Reopen second suspension', 7);
$insideGrace = gmdate('Y-m-d H:i:s', strtotime($reopen2['reopened_at_utc'] . ' UTC') + 86400);
$afterGrace = gmdate('Y-m-d H:i:s', strtotime($reopen2['grace_until_utc'] . ' UTC') + 1);
$assert($query($insideGrace) !== '' && !str_contains($query($insideGrace), 'expires_at>'), 'reservation capacity SQL must ignore stored expiry inside grace');
$assert(str_contains($query($afterGrace), 'expires_at>'), 'reservation capacity SQL must apply stored expiry after grace');
$assert(EmergencySuspensionService::reservationExpiryCutoff($insideGrace) === null, 'reservation expiry cutoff is open inside grace');
$assert(EmergencySuspensionService::reservationExpiryCutoff($afterGrace) === $afterGrace, 'reservation expiry cutoff is the current instant after grace');

// Corrupt stored state fails closed for every protection and refuses mutations.
$GLOBALS['dzn_bcp_test_options'][EmergencySuspensionPolicy::OPTION] = 'not-an-array';
$assert(EmergencySuspensionService::corrupt(), 'corrupt option is detected');
$assert(EmergencySuspensionService::isActive(), 'corrupt state is treated as active');
$corruptStatus = EmergencySuspensionService::status();
$assert($corruptStatus['active'] === true && $corruptStatus['fail_closed'] === true && $corruptStatus['corrupt'] === true, 'status reports corrupt state as fail-closed active');
$assert(EmergencySuspensionService::deadlinesDeferred(), 'corrupt state defers deadlines');
$assert(EmergencySuspensionService::notificationsPaused(), 'corrupt state pauses notices');
$assert(EmergencySuspensionService::occurrenceSuspended(16, $insideStart, $insideEnd), 'corrupt state protects occurrences');
$assert(EmergencySuspensionService::teacherSuspended(16), 'corrupt state treats every Teacher as suspended');
$assert(EmergencySuspensionService::deadlinePassed('2020-01-01 00:00:00', gmdate('Y-m-d H:i:s')) === false, 'no deadline passes in corrupt state');
$corruptExclusion = EmergencySuspensionService::sqlProtectedExclusion('l.teacher_id', 'v.starts_at_utc', 'v.ends_at_utc');
$assert($corruptExclusion['sql'] === ' AND 1=0', 'corrupt state excludes every candidate');
$throws(static fn() => EmergencySuspensionService::start(7, 'must fail on corrupt storage'), 'corrupt state refuses mutations', 'bcp_state_corrupt');
unset($GLOBALS['dzn_bcp_test_options'][EmergencySuspensionPolicy::OPTION]);

// Concurrent admin mutation lock failure is controlled and changes nothing.
$GLOBALS['wpdb']->lockResult = '0';
$throws(static fn() => EmergencySuspensionService::start(7, 'lock busy mutation'), 'busy mutation lock is refused', 'bcp_mutation_busy');
$GLOBALS['wpdb']->lockResult = '1';

// No-suspension reservation SQL keeps the stored expiry cutoff.
$assert(str_contains($query(gmdate('Y-m-d H:i:s')), 'expires_at>'), 'normal reservation capacity SQL applies stored expiry');

// Auditing failure rolls the stored option back to its previous state.
unset($GLOBALS['dzn_bcp_test_options'][EmergencySuspensionPolicy::OPTION]);
$GLOBALS['wpdb']->failAudit = true;
$throws(static fn() => EmergencySuspensionService::start(7, 'audit failure rollback'), 'audit failure must refuse the mutation', 'bcp_audit_unavailable');
$assert(!EmergencySuspensionService::isActive(), 'audit failure leaves the previous inactive state');
$GLOBALS['wpdb']->failAudit = false;

echo "Emergency continuity unit passed\n";
