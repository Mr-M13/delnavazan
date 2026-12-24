<?php
/** RecordingControlPlane: event arity and DATETIME timestamp normalization. */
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
    $started = false;
    for ($m = $k; $m < $count; $m++) {
        $tok = $tokens[$m];
        if ($tok === '(' || $tok === '[' || $tok === '{') { $depth++; $started = true; continue; }
        if ($tok === ')' || $tok === ']' || $tok === '}') { $depth--; if ($depth === 0) break; continue; }
        if ($tok === ',' && $depth === 1) { $args++; }
    }
    $line = (int) $token[2];
    $calls[] = array($line, $args);
}
$fail(count($calls) >= 13, 'Expected at least 13 appendEvent call sites, found ' . count($calls));
foreach ($calls as [$line, $args]) $fail($args === 11, 'appendEvent call at line ' . $line . ' must pass exactly 11 arguments, found ' . $args);
$fail(!preg_match('/\'occurred_at\'\s*=>\s*\$now\b/', $source), 'recording event DATETIME must use the normalized timestamp');
foreach (array(
    "'authoritative_location'=>'vps','version'=>1,'created_at'=>\$now,'updated_at'=>\$now",
    "substr(\$reason,0,64),'updated_at'=>\$now),array('id'=>\$recordingId",
    "'legal_hold_state'=>\$active?'active':'none','updated_at'=>\$now),array",
    "'state'=>'pending','available_at'=>\$now,'lease_token_digest'",
    "'occurred_at'=>\$now,'created_at'=>\$now",
) as $rawNowWrite) $fail(!str_contains($source, $rawNowWrite), 'A recording DATETIME write still passes raw Unix-second $now: ' . $rawNowWrite);

$reflection = new ReflectionClass(RecordingControlPlane::class);
$control = $reflection->newInstanceWithoutConstructor();
$datetime = $reflection->getMethod('datetime');
$datetime->setAccessible(true);
$fail($datetime->invoke($control, 0) === '1970-01-01 00:00:00', 'Unix seconds must normalize to a DATETIME string');
$fail($datetime->invoke($control, '2026-12-24 01:02:03') === '2026-12-24 01:02:03', 'Existing DATETIME strings must pass through unchanged');
$rejected = false;
try { $datetime->invoke($control, 'authorised'); } catch (InvalidArgumentException $error) { $rejected = $error->getMessage() === 'recording_persistence_failed'; }
$fail($rejected, 'Non-timestamp strings must fail closed instead of corrupting DATETIME columns');

/* Transaction boundaries and critical update results are checked through one helper path. */
$fail(substr_count($source, "query('START TRANSACTION')") === 1 && substr_count($source, "query('COMMIT')") === 1 && substr_count($source, "query('ROLLBACK')") === 1, 'All control-plane transaction begin/commit/rollback calls must route through the checked helpers');
$fail(str_contains($source, "if(\$wpdb->query('START TRANSACTION')===false)throw new \\RuntimeException('recording_persistence_failed')") && str_contains($source, "if(\$wpdb->query('COMMIT')===false)throw new \\RuntimeException('recording_persistence_failed')"), 'Failed transaction begin/commit must raise the controlled persistence failure');
$fail(str_contains($source, "\$leased=\$wpdb->update(\$p.'recording_commands'") && str_contains($source, "if(\$leased!==1)throw new \\RuntimeException('recording_command_persistence_failed')"), 'Claimed command leases must verify the guarded update result');
$fail(str_contains($source, "\$dispositionUpdated=\$wpdb->update(\$p.'recordings'") && str_contains($source, "if(\$dispositionUpdated===false)throw new \\RuntimeException('recording_persistence_failed')"), 'Withdrawal disposition updates must surface database failure');
$fail(str_contains($source, "if(\$wpdb->update(\$p.'recordings',array('archive_object_key'") && str_contains($source, "===false)throw new \\RuntimeException('recording_persistence_failed')"), 'Archive metadata updates must surface database failure');

echo "Recording control plane arity/timestamp unit passed\n";
