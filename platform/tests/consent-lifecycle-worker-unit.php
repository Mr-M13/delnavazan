<?php
/** ConsentLifecycleWorker: expired-lease reclaim and lease-token fencing. */
final class DznConsentWorkerFakeWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $jobs = array();
    public array $events = array();
    public bool $fail_start = false;
    public bool $fail_commit = false;
    public bool $fail_event = false;
    public bool $fail_event_once = false;
    public int $event_insert_calls = 0;
    public bool $fail_get_row = false;
    public bool $fail_recording_query = false;
    public array $last_result = array();
    public bool $fail_update = false;
    public int $fail_commit_at = 0;
    public int $commit_calls = 0;
    public ?object $lock_row_override = null;
    private ?array $snapshot = null;

    public function query(string $sql): int|bool {
        $sql = trim($sql);
        $this->last_error = '';
        if (strcasecmp($sql, 'START TRANSACTION') === 0) {
            if ($this->fail_start) return false;
            $this->snapshot = array(
                array_map(static fn(object $job): object => clone $job, $this->jobs),
                array_map(static fn(object $event): object => clone $event, $this->events),
            );
            return true;
        }
        if (strcasecmp($sql, 'COMMIT') === 0) {
            $this->commit_calls++;
            if ($this->fail_commit || ($this->fail_commit_at > 0 && $this->commit_calls === $this->fail_commit_at)) return false;
            $this->snapshot = null;
            return true;
        }
        if (strcasecmp($sql, 'ROLLBACK') === 0) { if ($this->snapshot !== null) { [$this->jobs, $this->events] = $this->snapshot; $this->snapshot = null; } return true; }
        if (str_contains($sql, 'FROM wp_dzn_recordings')) {
            $this->last_result = array();
            if ($this->fail_recording_query) return false; // failed query with empty last_error
            return 0;
        }
        return false;
    }

    public function prepare(string $sql, ...$args): string {
        $i = 0;
        return (string) preg_replace_callback('/%[sd]/', static function (array $m) use (&$i, $args): string {
            $value = $args[$i++] ?? '';
            if ($m[0] === '%d') return (string) (int) $value;
            return "'" . str_replace("'", "\\'", (string) $value) . "'";
        }, $sql);
    }

    public function get_row(string $sql) {
        $this->last_error = '';
        if ($this->fail_get_row) { $this->last_error = 'db_error'; return null; }
        if ($this->lock_row_override !== null && preg_match('/WHERE id=\d+\s+LIMIT 1\s+FOR UPDATE/i', $sql)) return clone $this->lock_row_override;
        if (preg_match('/WHERE id=(\d+)\s+LIMIT 1/i', $sql, $m)) {
            return $this->jobById((int) $m[1]);
        }
        if (str_contains($sql, "state='pending' AND available_at<=") && str_contains($sql, "state='running' AND lease_expires_at")) {
            preg_match_all("/'(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})'/", $sql, $matches);
            $now = $matches[1][0] ?? gmdate('Y-m-d H:i:s');
            foreach ($this->jobs as $job) {
                if (($job->state === 'pending' && (string) $job->available_at <= $now)
                    || ($job->state === 'running' && (string) $job->lease_expires_at !== '' && (string) $job->lease_expires_at <= $now)) {
                    return clone $job;
                }
            }
        }
        return null;
    }

    public function update(string $table, array $data, array $where): int|false {
        $this->last_error = '';
        if ($this->fail_update) { $this->last_error = 'db_error'; return false; }
        if (!str_contains($table, 'consent_processing_jobs')) return 0;
        $updated = 0;
        foreach ($this->jobs as $index => $job) {
            if (!$this->matches($job, $where)) continue;
            foreach ($data as $key => $value) $job->{$key} = $value;
            $this->jobs[$index] = $job;
            $updated++;
        }
        return $updated;
    }

    public function insert(string $table, array $data): int|false {
        $this->last_error = '';
        if (!str_contains($table, 'consent_processing_events')) return 0;
        $this->event_insert_calls++;
        if ($this->fail_event || $this->fail_event_once) {
            $this->last_error = 'db_error';
            $this->fail_event_once = false;
            return false;
        }
        $this->events[] = (object) $data;
        return 1;
    }

    public function reset(array $jobs, array $events = array()): void {
        $this->jobs = array();
        foreach ($jobs as $job) $this->jobs[] = (object) $job;
        $this->events = $events;
        $this->snapshot = null;
        $this->last_error = '';
        $this->fail_start = false;
        $this->fail_commit = false;
        $this->fail_event = false;
        $this->fail_event_once = false;
        $this->event_insert_calls = 0;
        $this->fail_get_row = false;
        $this->fail_recording_query = false;
        $this->fail_update = false;
        $this->fail_commit_at = 0;
        $this->commit_calls = 0;
        $this->lock_row_override = null;
    }

    public function jobById(int $id): ?object {
        foreach ($this->jobs as $job) if ((int) $job->id === $id) return clone $job;
        return null;
    }

    private function matches(object $job, array $where): bool {
        foreach ($where as $key => $value) {
            if (!property_exists($job, $key)) return false;
            if (is_int($value) || is_float($value)) {
                if ((int) $job->{$key} !== (int) $value) return false;
            } elseif ((string) $job->{$key} !== (string) $value) {
                return false;
            }
        }
        return true;
    }
}
$GLOBALS['wpdb'] = new DznConsentWorkerFakeWpdb();
function sanitize_key(string $key): string { return strtolower((string) preg_replace('/[^a-z0-9_\-]/i', '', $key)); }
require_once dirname(__DIR__) . '/src/Core/Support/Identifier.php';
require_once dirname(__DIR__) . '/src/Core/Application/ConsentLifecycleWorker.php';
require_once dirname(__DIR__) . '/src/Core/Application/RecordingConsentPolicy.php';
require_once dirname(__DIR__) . '/src/Core/Application/RecordingAuthorisationGate.php';
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingLifecycle.php';
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingMediaEvidencePolicy.php';
require_once dirname(__DIR__) . '/src/Core/Application/Recording/RecordingControlPlane.php';

use Delnavazan\Platform\Core\Application\ConsentLifecycleWorker;

$fail = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$reflection = new ReflectionClass(ConsentLifecycleWorker::class);
$worker = $reflection->newInstanceWithoutConstructor();
$claim = $reflection->getMethod('claim'); $claim->setAccessible(true);
$complete = $reflection->getMethod('complete'); $complete->setAccessible(true);
$failMethod = $reflection->getMethod('fail'); $failMethod->setAccessible(true);
$db = $GLOBALS['wpdb'];
$now = gmdate('Y-m-d H:i:s');
$past = gmdate('Y-m-d H:i:s', time() - 120);
$base = array(
    'uid' => 'JOB', 'job_key_digest' => str_repeat('a', 64), 'job_type' => 'recording_disposition',
    'subject_type' => 'student', 'subject_id' => 1, 'purpose_code' => 'lesson_recording',
    'source_kind' => 'recording', 'source_id' => 1, 'state' => 'pending', 'attempts' => 0,
    'max_attempts' => 3, 'available_at' => $past, 'lease_token_digest' => null, 'leased_at' => null,
    'lease_expires_at' => null, 'last_error_code' => null, 'result_code' => null, 'completed_at' => null,
    'created_at' => $past, 'created_by' => 1, 'updated_at' => $past, 'updated_by' => 1,
);

/* Normal claim fences completion to the claimed lease token. */
$db->reset(array(array_merge($base, array('id' => 1))));
$first = $claim->invoke($worker);
$fail(is_array($first) && (int) $first['job']->id === 1 && $first['token'] !== '', 'Due pending job must be claimed');
$running = $db->jobById(1);
$fail($running->state === 'running' && (int) $running->attempts === 1 && $running->lease_token_digest === hash('sha256', $first['token']), 'Claim must record running lease token/attempt');
$fail($complete->invoke($worker, 1, array('result' => 'no_capture_assets', 'reason' => 'provider_disabled'), 'wrong-token') === false, 'Wrong lease token must not complete the job');
$fail($db->jobById(1)->state === 'running' && $db->events === array(), 'Rejected completion must not write state or event');
$fail($complete->invoke($worker, 1, array('result' => 'no_capture_assets', 'reason' => 'provider_disabled'), $first['token']) === true, 'Claimed lease token must complete the job');
$fail($db->jobById(1)->state === 'completed' && $db->jobById(1)->lease_token_digest === null && count($db->events) === 1 && $db->events[0]->event_type === 'completed', 'Completion must clear lease and append exactly one event');

/* Expired running lease is reclaimed; the stale worker cannot complete or fail the new attempt. */
$db->reset(array(array_merge($base, array('id' => 2, 'state' => 'running', 'attempts' => 1, 'lease_token_digest' => hash('sha256', 'stale'), 'leased_at' => $past, 'lease_expires_at' => $past))));
$reclaim = $claim->invoke($worker);
$fail(is_array($reclaim) && (int) $reclaim['job']->id === 2 && $reclaim['token'] !== 'stale', 'Expired running lease must be reclaimed with a new token');
$fail((int) $db->jobById(2)->attempts === 2 && $db->jobById(2)->state === 'running', 'Reclaim must increment attempts and stay running');
$staleFail = $failMethod->invoke($worker, (object) array_merge($base, array('id' => 2, 'state' => 'running', 'attempts' => 2, 'max_attempts' => 3)), new RuntimeException('stale_failure'), 'stale');
$fail($staleFail === null && $db->jobById(2)->state === 'running' && (int) $db->jobById(2)->attempts === 2 && $db->events === array(), 'Stale worker failure must not overwrite the reclaimed attempt or emit an event');
$fail($complete->invoke($worker, 2, array('result' => 'no_capture_assets', 'reason' => 'provider_disabled'), 'stale') === false, 'Stale worker completion must be refused after reclaim');
$fail($complete->invoke($worker, 2, array('result' => 'no_capture_assets', 'reason' => 'provider_disabled'), $reclaim['token']) === true, 'Reclaimed lease holder must complete the job');

/* Reclaim during a live attempt (lease expiry after reclaim) fences the first worker too. */
$db->reset(array(array_merge($base, array('id' => 3, 'state' => 'running', 'attempts' => 1, 'lease_token_digest' => hash('sha256', 'old'), 'leased_at' => $past, 'lease_expires_at' => $past))));
$second = $claim->invoke($worker);
$db->jobs[0]->leased_at = $past; $db->jobs[0]->lease_expires_at = $past;
$third = $claim->invoke($worker);
$fail(is_array($second) && is_array($third) && $third['token'] !== $second['token'], 'A second reclaim must issue a fresh lease token');
$fail($complete->invoke($worker, 3, array('result' => 'no_capture_assets', 'reason' => 'provider_disabled'), $second['token']) === false, 'First reclaimed worker must be fenced out after a second reclaim');
$fail($db->jobById(3)->state === 'running' && (int) $db->jobById(3)->attempts === 3, 'Fenced completion must leave the newest attempt running');
$fail($complete->invoke($worker, 3, array('result' => 'no_capture_assets', 'reason' => 'provider_disabled'), $third['token']) === true, 'Newest lease holder must complete the job');

/* Exhausted expired lease becomes terminal failed instead of running forever. */
$db->reset(array(array_merge($base, array('id' => 4, 'state' => 'running', 'attempts' => 3, 'max_attempts' => 3, 'lease_token_digest' => hash('sha256', 'dead'), 'leased_at' => $past, 'lease_expires_at' => $past))));
$none = $claim->invoke($worker);
$exhausted = $db->jobById(4);
$fail($none === null, 'No claimable job should remain after an exhausted expired lease is closed');
$fail($exhausted->state === 'failed' && $exhausted->last_error_code === 'lease_expired_attempts_exhausted' && $exhausted->lease_token_digest === null, 'Exhausted expired lease must be closed as failed with bounded reason');
$fail(count($db->events) === 1 && $db->events[0]->event_type === 'failed' && $db->events[0]->reason_code === 'lease_expired_attempts_exhausted', 'Exhausted expired lease must append one failed event');

/* Transaction boundaries: failed begin/commit/event persistence surfaces and rolls back. */
$db->reset(array(array_merge($base, array('id' => 5))));
$db->fail_start = true;
$caught = null;
try { $claim->invoke($worker); } catch (Throwable $error) { $caught = $error; }
$fail($caught instanceof RuntimeException && $caught->getMessage() === 'consent_processing_job_persistence_failed', 'A failed claim begin must surface consent_processing_job_persistence_failed');
$fail($db->jobById(5)->state === 'pending' && (int) $db->jobById(5)->attempts === 0, 'A failed claim begin must not change the job');

$db->reset(array(array_merge($base, array('id' => 6))));
$db->fail_commit = true;
$caught = null;
try { $claim->invoke($worker); } catch (Throwable $error) { $caught = $error; }
$fail($caught instanceof RuntimeException && $caught->getMessage() === 'consent_processing_job_persistence_failed', 'A failed claim commit must surface consent_processing_job_persistence_failed');
$fail($db->jobById(6)->state === 'pending' && (int) $db->jobById(6)->attempts === 0, 'A failed claim commit must roll back the claim update');

$db->reset(array(array_merge($base, array('id' => 7))));
$lease7 = $claim->invoke($worker);
$db->fail_event = true;
$caught = null;
try { $complete->invoke($worker, 7, array('result' => 'no_capture_assets', 'reason' => 'provider_disabled'), $lease7['token']); } catch (Throwable $error) { $caught = $error; }
$fail($caught instanceof RuntimeException && $caught->getMessage() === 'consent_processing_job_persistence_failed', 'A failed completion event insert must surface persistence failure');
$fail($db->jobById(7)->state === 'running' && $db->events === array(), 'A failed completion event insert must roll back the state update and append no event');

$db->reset(array(array_merge($base, array('id' => 8))));
$lease8 = $claim->invoke($worker);
$db->fail_commit = true;
$caught = null;
try { $complete->invoke($worker, 8, array('result' => 'no_capture_assets', 'reason' => 'provider_disabled'), $lease8['token']); } catch (Throwable $error) { $caught = $error; }
$fail($caught instanceof RuntimeException && $caught->getMessage() === 'consent_processing_job_persistence_failed', 'A failed completion commit must surface persistence failure');
$fail($db->jobById(8)->state === 'running' && $db->events === array(), 'A failed completion commit must roll back the state update and event');

$db->reset(array(array_merge($base, array('id' => 9))));
$lease9 = $claim->invoke($worker);
$db->fail_event = true;
$caught = null;
try { $failMethod->invoke($worker, $lease9['job'], new RuntimeException('retryable_failure'), $lease9['token']); } catch (Throwable $error) { $caught = $error; }
$fail($caught instanceof RuntimeException && $caught->getMessage() === 'consent_processing_job_persistence_failed', 'A failed retry event insert must surface persistence failure');
$fail($db->jobById(9)->state === 'running' && $db->events === array(), 'A failed retry event insert must roll back the state update and append no event');

/* Public run() must surface completion persistence failures without converting them to job failures. */
$runWorker = $reflection->newInstanceWithoutConstructor();
$db->reset(array(array_merge($base, array('id' => 10, 'job_type' => 'recording_disposition'))));
$db->fail_event_once = true;
$caught = null;
try { $runWorker->run(1); } catch (Throwable $error) { $caught = $error; }
$fail($caught instanceof RuntimeException && $caught->getMessage() === 'consent_processing_job_persistence_failed', 'A completion event failure from run() must surface persistence failure, not be swallowed');
$fail($db->event_insert_calls === 1, 'A completion event failure must not trigger a failure-transition event insert');
$fail($db->jobById(10)->state === 'running' && (int) $db->jobById(10)->attempts === 1 && $db->events === array(), 'A completion event failure must leave the claimed running attempt rolled back with no event');

$db->reset(array(array_merge($base, array('id' => 11, 'job_type' => 'recording_disposition'))));
$db->fail_commit_at = 2;
$caught = null;
try { $runWorker->run(1); } catch (Throwable $error) { $caught = $error; }
$fail($caught instanceof RuntimeException && $caught->getMessage() === 'consent_processing_job_persistence_failed', 'A completion commit failure from run() must surface persistence failure');
$fail($db->jobById(11)->state === 'running' && (int) $db->jobById(11)->attempts === 1 && $db->events === array(), 'A completion commit failure must roll back the completion state and event');

/* Claim database failures must surface, not masquerade as an empty queue. */
$db->reset(array(array_merge($base, array('id' => 12))));
$db->fail_get_row = true;
$caught = null;
try { $runWorker->run(1); } catch (Throwable $error) { $caught = $error; }
$fail($caught instanceof RuntimeException && $caught->getMessage() === 'consent_processing_job_persistence_failed', 'A failed claim SELECT must surface persistence failure');
$fail($db->jobById(12)->state === 'pending' && (int) $db->jobById(12)->attempts === 0, 'A failed claim SELECT must not alter the job');

$db->reset(array(array_merge($base, array('id' => 13))));
$db->fail_update = true;
$caught = null;
try { $runWorker->run(1); } catch (Throwable $error) { $caught = $error; }
$fail($caught instanceof RuntimeException && $caught->getMessage() === 'consent_processing_job_persistence_failed', 'A failed claim UPDATE must surface persistence failure');
$fail($db->jobById(13)->state === 'pending' && (int) $db->jobById(13)->attempts === 0, 'A failed claim UPDATE must roll back the claim');

/* Lease-lost accounting and ordinary execution failure retry through public run(). */
$db->reset(array(array_merge($base, array('id' => 14, 'job_type' => 'recording_disposition'))));
$db->lock_row_override = (object) array_merge($base, array('id' => 14, 'state' => 'running', 'attempts' => 1, 'lease_token_digest' => hash('sha256', 'another-owner')));
$lost = $runWorker->run(1);
$fail(($lost['processed'] ?? 0) === 1 && ($lost['lease_lost'] ?? 0) === 1 && ($lost['completed'] ?? 0) === 0, 'A lease lost before execution must be counted as lease_lost without completing');
$fail($db->jobById(14)->state === 'running' && (int) $db->jobById(14)->attempts === 1 && $db->events === array(), 'A stale claimed attempt must not execute or append evidence after lock verification fails');

$db->reset(array(array_merge($base, array('id' => 15, 'job_type' => 'unsupported_job_type'))));
$retried = $runWorker->run(1);
$fail(($retried['processed'] ?? 0) === 1 && ($retried['retried'] ?? 0) === 1 && ($retried['failed'] ?? 0) === 0, 'An execution failure within retry budget must record a retry');
$fail($db->jobById(15)->state === 'pending' && $db->jobById(15)->last_error_code === 'consent_processing_job_type_unknown' && count($db->events) === 1, 'An execution failure must roll back work effects and record one retry event');

/* A failed recording disposition query (query() false with empty last_error) must retry, never commit completed/no_capture_assets. */
$db->reset(array(array_merge($base, array('id' => 16, 'job_type' => 'recording_disposition', 'source_kind' => 'lesson', 'source_id' => 114))));
$db->fail_recording_query = true;
$lookupFailed = $runWorker->run(1);
$fail(($lookupFailed['processed'] ?? 0) === 1 && ($lookupFailed['retried'] ?? 0) === 1 && ($lookupFailed['completed'] ?? 0) === 0, 'A recording disposition lookup failure must retry instead of completing');
$fail($db->jobById(16)->state === 'pending' && $db->jobById(16)->last_error_code === 'recording_persistence_failed' && $db->jobById(16)->result_code === null && count($db->events) === 1 && $db->events[0]->event_type === 'retry_scheduled', 'A failed lesson disposition lookup must record a retry, never no_capture_assets completion');

/* A successful zero-row recording disposition lookup must complete truthfully as no_capture_assets. */
$db->reset(array(array_merge($base, array('id' => 17, 'job_type' => 'recording_disposition', 'source_kind' => 'lesson', 'source_id' => 114))));
$zeroRows = $runWorker->run(1);
$fail(($zeroRows['processed'] ?? 0) === 1 && ($zeroRows['completed'] ?? 0) === 1 && ($zeroRows['retried'] ?? 0) === 0, 'A successful zero-row lesson disposition lookup must complete, not retry');
$fail($db->jobById(17)->state === 'completed' && $db->jobById(17)->result_code === 'no_capture_assets' && $db->jobById(17)->last_error_code === null && count($db->events) === 1 && $db->events[0]->event_type === 'completed', 'Successful zero-row lesson examination must record completed/no_capture_assets with no retry event');

require __DIR__ . '/recording-notice-publication-unit.php';

echo "Consent lifecycle worker lease unit passed\n";
