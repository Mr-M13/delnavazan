<?php
/**
 * Validation/sanitization for reschedule actor provisioning evidence.
 *
 * Usage: php provision-production-reschedule-actors-evidence.php <provision_exit_status> < raw-log
 *
 * Re-emits only a closed outcome schema, validated backup proof fields, fixed guard refusal codes
 * and validator error codes. Never passes through raw WP-CLI/SSH/plugin text.
 */
if ($argc !== 2 || !preg_match('/^[0-9]{1,3}$/D', (string) $argv[1])) {
    fwrite(STDERR, "invalid provisioning exit status\n");
    exit(2);
}
$exitStatus = (int) $argv[1];
$raw = stream_get_contents(STDIN);
$lines = preg_split('/\r?\n/', is_string($raw) ? $raw : '');

$boolKeys = array(
    'reschedule_configured', 'reschedule_valid',
    'replacement_configured', 'replacement_valid',
    'calendar_configured', 'calendar_valid',
    'actors_distinct', 'guard_rules_valid', 'changed',
);
$successKeys = array_merge(array('status'), $boolKeys);
$allowedReasons = array(
    'wordpress_environment_unavailable', 'persistent_object_cache_unsupported', 'database_unavailable', 'actor_guard_unavailable',
    'subscriber_role_missing', 'subscriber_role_missing_read', 'subscriber_role_capability_drift',
    'database_connection_unavailable', 'database_reconnect_guard_unavailable',
    'transactional_storage_unavailable', 'database_connection_changed',
    'provisioning_lock_unavailable', 'provisioning_lock_lost',
    'dedicated_actor_user_unusable', 'dedicated_actor_email_conflict', 'actor_plan_incomplete',
    'actor_users_not_distinct', 'dedicated_actor_user_creation_failed', 'dedicated_actor_user_missing',
    'dedicated_actor_user_verification_failed', 'database_write_failed', 'dedicated_actor_marker_failed',
    'actor_option_bind_failed', 'actor_guard_verification_failed', 'post_write_verification_failed',
    'transaction_start_failed', 'transaction_commit_failed', 'commit_outcome_uncertain',
    'rollback_outcome_uncertain', 'unexpected_provisioning_failure', 'invalid_payload_output',
);

$canonicalizeOutcome = static function ($decoded) use ($successKeys, $boolKeys, $allowedReasons): ?string {
    if (!is_array($decoded) || array_is_list($decoded) || !isset($decoded['status']) || !is_string($decoded['status'])) return null;
    $status = $decoded['status'];
    if ($status === 'refused') {
        $keys = array_keys($decoded);
        sort($keys);
        if ($keys !== array('reason', 'status') || !is_string($decoded['reason'] ?? null)) return null;
        if (!in_array($decoded['reason'], $allowedReasons, true)) return null;
        return json_encode(array('status' => 'refused', 'reason' => $decoded['reason']), JSON_UNESCAPED_SLASHES);
    }
    if ($status === 'provisioned' || $status === 'already_provisioned') {
        $keys = array_keys($decoded);
        sort($keys);
        $expectedKeys = $successKeys;
        sort($expectedKeys);
        if ($keys !== $expectedKeys) return null;
        foreach ($boolKeys as $key) {
            if (!array_key_exists($key, $decoded) || !is_bool($decoded[$key])) return null;
            if ($key !== 'changed' && $decoded[$key] !== true) return null;
        }
        if ($decoded['changed'] !== ($status === 'provisioned')) return null;
        $canonical = array('status' => $status);
        foreach ($boolKeys as $key) $canonical[$key] = $decoded[$key];
        return json_encode($canonical, JSON_UNESCAPED_SLASHES);
    }
    if ($status === 'verification_failed') {
        $keys = array_keys($decoded);
        sort($keys);
        $expectedKeys = $successKeys;
        sort($expectedKeys);
        if ($keys !== $expectedKeys) return null;
        foreach ($boolKeys as $key) {
            if (!is_bool($decoded[$key])) return null;
        }
        $canonical = array('status' => $status);
        foreach ($boolKeys as $key) $canonical[$key] = $decoded[$key];
        return json_encode($canonical, JSON_UNESCAPED_SLASHES);
    }
    return null;
};

$outcomes = array();
$outcomeLines = 0;
$invalidOutcome = false;
$backupProofs = array();
$guardCodes = array();
$transportConfirmed = 0;
$transportAmbiguous = 0;
$transportUnclassified = 0;
foreach ($lines as $line) {
    $line = (string) $line;
    if (trim($line) === '') continue;
    if (str_starts_with($line, 'RESCHEDULE_ACTORS_PROVISION=')) {
        $outcomeLines++;
        $payload = substr($line, strlen('RESCHEDULE_ACTORS_PROVISION='));
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            $invalidOutcome = true;
            continue;
        }
        $canonical = $canonicalizeOutcome($decoded);
        if ($canonical === null) {
            $invalidOutcome = true;
            continue;
        }
        $outcomes[] = $canonical;
        continue;
    }
    if (str_starts_with($line, 'MUTATION_BACKUP ok ')) {
        if (preg_match('/^MUTATION_BACKUP ok file=([A-Za-z0-9._-]{1,120}) sha256=([0-9a-f]{64}) bytes=([0-9]{1,12})$/D', $line, $m) === 1) {
            $bytes = (int) $m[3];
            if ($bytes > 0) $backupProofs[] = 'MUTATION_BACKUP ok sha256=' . $m[2] . ' bytes=' . (string) $bytes;
        }
        continue;
    }
    if (str_starts_with($line, 'FAIL  ')) {
        $message = substr($line, 6);
        if (preg_match('/attestation token is (required|invalid)/i', $message)) $code = 'invalid_attestation';
        elseif (preg_match('/deployed build identity|source SHA|build identity|deployed Platform plugin bootstrap/i', $message)) $code = 'build_identity_invalid';
        elseif (preg_match('/database schema|schema constant|schema option|schema read|plugin activation state|Platform plugin is not active/i', $message)) $code = 'schema_or_plugin_invalid';
        elseif (preg_match('/export|backup|gzip|plausibly small|mariadb-dump|mysqldump|refusing to overwrite/i', $message)) $code = 'backup_failed';
        elseif (preg_match('/WP-CLI is required|PHP CLI is required|expected WordPress root|invalid provisioning target|SSH username|usage:/i', $message)) $code = 'precondition_failed';
        else $code = 'other_failure';
        $guardCodes[$code] = true;
        continue;
    }
    if (preg_match('/^ssh: connect to host cp119\.hosting-cloud\.net port 22: (?:Connection timed out|Connection refused|No route to host|Network is unreachable)$/D', $line) === 1) {
        $transportConfirmed++;
        continue;
    }
    if (preg_match('/^(?:kex_exchange_identification: (?:read: )?Connection reset by peer|Connection reset by 103\.119\.110\.199 port 22|Connection to cp119\.hosting-cloud\.net closed by remote host\.|client_loop: send disconnect: Broken pipe|ssh: connect to host cp119\.hosting-cloud\.net port 22: .+|Connection closed|scp: Connection closed)$/D', $line) === 1) {
        $transportAmbiguous++;
        continue;
    }
    $transportUnclassified++;
}

$transportClass = null;
if ($exitStatus === 255 && $outcomeLines === 0 && $backupProofs === array() && $guardCodes === array() && !$invalidOutcome) {
    if ($transportConfirmed > 0 && $transportAmbiguous === 0 && $transportUnclassified === 0) {
        $transportClass = 'confirmed_pre_connect';
    } elseif ($transportAmbiguous > 0 || $transportConfirmed > 0) {
        $transportClass = 'ambiguous_transport_failure';
    }
}

$errors = array();
if ($outcomeLines > 1) $errors['duplicate_outcome'] = true;
if ($invalidOutcome) $errors['invalid_outcome'] = true;
if ($outcomeLines === 0) {
    if ($exitStatus === 0) $errors['missing_outcome'] = true;
}
$successOutcome = false;
$failureOutcome = false;
foreach ($outcomes as $outcome) {
    $decoded = json_decode($outcome, true);
    if (($decoded['status'] ?? '') === 'provisioned' || ($decoded['status'] ?? '') === 'already_provisioned') $successOutcome = true;
    else $failureOutcome = true;
}
if ($exitStatus === 0) {
    if ($outcomeLines === 1 && !$successOutcome) $errors['outcome_not_success'] = true;
    if (count($backupProofs) === 0) $errors['missing_backup_proof'] = true;
    if (count($backupProofs) > 1) $errors['duplicate_backup_proof'] = true;
    if ($guardCodes !== array()) $errors['unexpected_guard_failure'] = true;
} else {
    if ($successOutcome) $errors['outcome_exit_status_mismatch'] = true;
    if ($transportClass !== 'confirmed_pre_connect' && !$failureOutcome && $guardCodes === array() && !$invalidOutcome && $outcomeLines === 0) $errors['missing_failure_evidence'] = true;
}
$valid = $exitStatus === 0
    ? ($outcomeLines === 1 && !$invalidOutcome && $successOutcome && count($backupProofs) === 1 && $guardCodes === array() && $errors === array())
    : ($errors === array() && ($failureOutcome || $guardCodes !== array() || $transportClass === 'confirmed_pre_connect'));

echo 'PROVISION_EXIT_STATUS=', $exitStatus, "\n";
if ($transportClass !== null) echo 'TRANSPORT_FAILURE=', $transportClass, "\n";
$errorOrder = array(
    'missing_outcome', 'duplicate_outcome', 'invalid_outcome', 'outcome_not_success',
    'outcome_exit_status_mismatch', 'missing_backup_proof', 'duplicate_backup_proof',
    'unexpected_guard_failure', 'missing_failure_evidence',
);
foreach ($errorOrder as $error) {
    if (isset($errors[$error])) echo 'EVIDENCE_ERROR=', $error, "\n";
}
if (!$invalidOutcome && $outcomeLines === 1 && count($outcomes) === 1) {
    echo 'RESCHEDULE_ACTORS_PROVISION=', $outcomes[0], "\n";
}
foreach ($backupProofs as $proof) echo $proof, "\n";
foreach (array_keys($guardCodes) as $code) echo 'GUARD_REFUSAL=', $code, "\n";
exit($valid ? 0 : 1);
