<?php
/** RecordingControlPlane: event arity, timestamp normalization, transaction failure and replay guards. */
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingLifecycle.php';
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingControlPlane.php';

use Delnavazan\Platform\Core\Application\Recording\RecordingControlPlane;

$fail = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$source = (string) file_get_contents(dirname(__DIR__) . '/src/Core/Application/Recording/RecordingControlPlane.php');
$tokens = token_get_all($source);
$calls = array();
$count = count($tokens);
for ($i = 0; $i < $count; $i++) {
    $token = $tokens[$i];
    if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== 'appendEvent') continue;
    $j = $i - 1;
    while ($j >= 0 && is_array($tokens[$j]) && in_array($tokens[$j][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) $j--;
    if ($j >= 0 && is_array($tokens[$j]) && $tokens[$j][0] === T_FUNCTION) continue;
    $k = $i + 1;
    while ($k < $count && is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE) $k++;
    if ($k >= $count || $tokens[$k] !== '(') continue;
    $depth = 0;
    $args = 1;
    for ($m = $k; $m < $count; $m++) {
        $tok = $tokens[$m];
        if ($tok === '(' || $tok === '[' || $tok === '{') { $depth++; continue; }
        if ($tok === ')' || $tok === ']' || $tok === '}') { $depth--; if ($depth === 0) break; continue; }
        if ($tok === ',' && $depth === 1) { $args++; }
    }
    $line = (int) $token[2];
    $calls[] = array($line, $args);
}
$fail(count($calls) >= 13, 'Expected at least 13 appendEvent call sites, found ' . count($calls));
$explicitDigestCalls = 0;
foreach ($calls as [$line, $args]) {
    $fail(in_array($args, array(11, 12), true), 'appendEvent call at line ' . $line . ' must pass 11 arguments or 12 with an explicit replay digest, found ' . $args);
    if ($args === 12) $explicitDigestCalls++;
}
$fail($explicitDigestCalls >= 1, 'Projected event evidence must supply an explicit replay digest');
$fail(!preg_match('/\'occurred_at\'\s*=>\s*\$now\b/', $source), 'recording event DATETIME must use the normalized timestamp');
foreach (array(
    "'authoritative_location'=>'vps','version'=>1,'created_at'=>\$now,'updated_at'=>\$now",
    "'state'=>'pending','available_at'=>\$now,'lease_token_digest'",
    "'occurred_at'=>\$now,'created_at'=>\$now",
) as $rawNowWrite) $fail(!str_contains($source, $rawNowWrite), 'A recording DATETIME write still passes raw Unix-second $now: ' . $rawNowWrite);

$reflection = new ReflectionClass(RecordingControlPlane::class);
$control = $reflection->newInstanceWithoutConstructor();
$datetime = $reflection->getMethod('datetime');
$datetime->setAccessible(true);
$fail($datetime->invoke($control, 0) === '1970-01-01 00:00:00', 'Unix seconds must normalize to a DATETIME string');
$fail($datetime->invoke($control, '1700000000') === gmdate('Y-m-d H:i:s', 1700000000), 'Numeric Unix timestamp strings must normalize to a DATETIME string');
$fail($datetime->invoke($control, '2026-12-24 01:02:03') === '2026-12-24 01:02:03', 'Existing UTC DATETIME strings must pass through unchanged');
$fail($datetime->invoke($control, '2024-02-29 23:59:59') === '2024-02-29 23:59:59', 'Real leap-day DATETIME must be accepted');
$fail($datetime->invoke($control, 253402300799) === '9999-12-31 23:59:59', 'Maximum DATETIME Unix timestamp must normalize');
foreach (array('authorised', '2026-02-30 12:00:00', '2025-02-29 12:00:00', '2026-13-01 00:00:00', '2026-12-24 24:00:00', '2026-12-24 12:60:00', '2026-12-24 12:00:60', '2026-12-24 1:02:03', '0999-12-31 23:59:59', 'not-a-time', -1, 253402300800, '253402300800') as $invalid) {
    $rejected = false;
    try { $datetime->invoke($control, $invalid); } catch (InvalidArgumentException $error) { $rejected = $error->getMessage() === 'recording_persistence_failed'; }
    $fail($rejected, 'Impossible or malformed timestamp must fail closed: ' . var_export($invalid, true));
}

/* Source-level guards for the atomic/replay and legal-hold controls. */
$fail(substr_count($source, "query('START TRANSACTION')") === 1 && substr_count($source, "query('COMMIT')") === 1 && substr_count($source, "query('ROLLBACK')") === 1, 'All control-plane transaction begin/commit/rollback calls must route through the checked helpers');
$fail(str_contains($source, "if(\$wpdb->query('START TRANSACTION')===false)throw new \\RuntimeException('recording_persistence_failed')") && str_contains($source, "if(\$wpdb->query('COMMIT')===false)throw new \\RuntimeException('recording_persistence_failed')") && str_contains($source, "if(\$wpdb->query('ROLLBACK')===false)throw new \\RuntimeException('recording_persistence_failed')"), 'Failed transaction begin/commit/rollback must raise the controlled persistence failure');
$fail(str_contains($source, "recording_persistence_failed:rollback_failed:") && str_contains($source, "catch(\\Throwable \$rollbackError){throw new \\RuntimeException('recording_persistence_failed:rollback_failed:'.\$error->getMessage(),0,\$error);}"), 'Rollback failures must be surfaced while preserving the original exception');
$fail(str_contains($source, "SELECT * FROM {\$p}recording_commands WHERE idempotency_key=%s FOR UPDATE") && str_contains($source, "if(\$state==='cancelled')"), 'Command completion must lock by command identity and never resurrect cancelled work');
$fail(str_contains($source, "in_array(\$state,array('pending','leased','failed','expired','dead'),true)"), 'Command completion must accept durable execution acknowledgement by command identity');
$fail(str_contains($source, "private function completeCommandByKey(string \$key,string \$resultCode,int \$recordingId,int \$contentVersion):array") && str_contains($source, "if((int)\$command->content_version!==\$contentVersion)throw new \\RuntimeException('recording_command_payload_invalid')") && str_contains($source, "if(preg_match('/^[a-f0-9]{64}\$/D',\$key)!==1)throw new \\RuntimeException('recording_command_payload_invalid')"), 'Command completion must reject missing keys and bind the command row content version');
$fail(str_contains($source, "\$outcome=\$this->applyTransitionLocked(\$recording,'withdrawal_stop','withdrawal_stop',\$state"), 'Direct withdrawal must pass the transition event type and state');
$fail(str_contains($source, "recording_transition_deferred:out_of_order") && str_contains($source, 'legacyMatch') && str_contains($source, 'archiveReceiptMatches'), 'Archive confirmation must defer non-applicable transitions and verify legacy receipts');
$fail(str_contains($source, "archiveConfirmationCount(\$recordingId,(int)\$recording->content_version)") && str_contains($source, "if(\$count===null||\$count===false)throw new \\RuntimeException('recording_persistence_failed')"), 'Legal-hold confirmation reads must fail on a database read error');
$fail(str_contains($source, "'legal-hold|'.\$recordingId.'|'.\$newVersion.'|'.\$target") && str_contains($source, "'legal-hold-reconcile|'.\$recordingId.'|'.\$newVersion.'|'.\$target"), 'Legal-hold event and reconcile identities must be derived from each monotonic transition version');
$fail(str_contains($source, "confirmation_time'=>\$storedConfirmationTime"), 'Archive confirmation time must be validated before storage');
$fail(str_contains($source, "\$leased=\$wpdb->update(\$p.'recording_commands'") && str_contains($source, "if(\$leased!==1)throw new \\RuntimeException('recording_command_persistence_failed')"), 'Claimed command leases must verify the guarded update result');
$fail(str_contains($source, "if(\$wpdb->update(\$p.'recordings',\$updates,array('id'=>\$recordingId,'version'=>\$version))!==1)throw new \\RuntimeException('recording_version_conflict')"), 'Lifecycle updates must verify the optimistic version guard');

/* Transaction failure handling through a fake wpdb. */
final class DznRecordingUnitFakeWpdb {
    public string $prefix = 'wp_';
    public array $queryResults = array();
    public array $queries = array();
    public string $last_error = '';
    public bool $fail_get_results = false;
    public array $last_result = array();
    public function prepare(string $sql, ...$args): string { return $sql; }
    public function query(string $sql) {
        $this->queries[] = $sql;
        if (array_key_exists($sql, $this->queryResults)) return $this->queryResults[$sql];
        if (str_contains($sql, 'FROM wp_dzn_recordings')) {
            $this->last_error = '';
            $this->last_result = array();
            return $this->fail_get_results ? false : 0;
        }
        return true;
    }
}
$GLOBALS['wpdb'] = new DznRecordingUnitFakeWpdb();
$db = $GLOBALS['wpdb'];

$db->queryResults = array('START TRANSACTION' => false);
$threw = false;
try { $reflection->getMethod('begin')->invoke($control); } catch (RuntimeException $error) { $threw = $error->getMessage() === 'recording_persistence_failed'; }
$fail($threw, 'A failed transaction begin must raise recording_persistence_failed');

$db->queryResults = array('COMMIT' => false);
$threw = false;
try { $reflection->getMethod('commit')->invoke($control); } catch (RuntimeException $error) { $threw = $error->getMessage() === 'recording_persistence_failed'; }
$fail($threw, 'A failed transaction commit must raise recording_persistence_failed');

$db->queryResults = array('ROLLBACK' => false);
$threw = false;
try { $reflection->getMethod('rollback')->invoke($control); } catch (RuntimeException $error) { $threw = $error->getMessage() === 'recording_persistence_failed'; }
$fail($threw, 'A failed transaction rollback must raise recording_persistence_failed');

$original = new RuntimeException('original_work_failure');
$threw = null;
try { $reflection->getMethod('rollbackAfter')->invoke($control, $original); } catch (RuntimeException $error) { $threw = $error; }
$fail($threw instanceof RuntimeException && str_contains($threw->getMessage(), 'rollback_failed') && $threw->getPrevious() === $original, 'Rollback failure reporting must preserve the original exception as the cause');

$db->queryResults = array('START TRANSACTION' => true, 'ROLLBACK' => false);
$transactional = $reflection->getMethod('transactional');
$threw = null;
try { $transactional->invoke($control, static function (): array { throw new RuntimeException('work_failed'); }); } catch (RuntimeException $error) { $threw = $error; }
$fail($threw instanceof RuntimeException && str_contains($threw->getMessage(), 'rollback_failed') && $threw->getPrevious() instanceof RuntimeException && $threw->getPrevious()->getMessage() === 'work_failed', 'A transaction rollback failure must preserve the original exception from the work body');
$fail(in_array('ROLLBACK', $db->queries, true), 'Transaction failure handling must issue ROLLBACK');

$db->queryResults = array('START TRANSACTION' => true, 'ROLLBACK' => true);
$threw = null;
try { $transactional->invoke($control, static function (): array { throw new RuntimeException('work_failed'); }); } catch (RuntimeException $error) { $threw = $error; }
$fail($threw instanceof RuntimeException && $threw->getMessage() === 'work_failed', 'A successful rollback must rethrow the original failure unchanged');

$db->queryResults = array('START TRANSACTION' => true, 'COMMIT' => false, 'ROLLBACK' => true);
$threw = null;
try { $transactional->invoke($control, static fn(): array => array('result' => 'ok')); } catch (RuntimeException $error) { $threw = $error; }
$fail($threw instanceof RuntimeException && $threw->getMessage() === 'recording_persistence_failed', 'A failed commit must roll back and surface the controlled persistence failure');

/* A disposition lookup read failure must surface, never masquerade as zero recordings. */
$fail(str_contains($source, 'private function recordingRowsOrFail') && str_contains($source, '$result=$wpdb->query($preparedSql);') && str_contains($source, "if(\$result===false||(string)\$wpdb->last_error!=='')throw new \\RuntimeException('recording_persistence_failed')") && str_contains($source, "if(!is_array(\$rows))throw new \\RuntimeException('recording_persistence_failed')"), 'Recording disposition lookups must prove the SELECT succeeded before accepting rows');
$db->fail_get_results = true;
$threw = null;
try { $control->withdrawForLessonWithinTransaction(114, 1, 'recording_consent_withdrawn'); }
catch (RuntimeException $error) { $threw = $error; }
$fail($threw instanceof RuntimeException && $threw->getMessage() === 'recording_persistence_failed', 'A failed lesson recording disposition lookup must raise recording_persistence_failed');
$db->fail_get_results = false;
$zero = $control->withdrawForLessonWithinTransaction(114, 1, 'recording_consent_withdrawn');
$fail($zero === array('lesson_id' => 114, 'recordings' => array()), 'A successful zero-row lesson disposition lookup must return an empty recording list without throwing');

echo "Recording control plane arity/timestamp/transaction unit passed\n";
