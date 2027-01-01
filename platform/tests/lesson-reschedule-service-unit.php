<?php
/** Teacher proposal / student decision state machine, conflicts, idempotency and audit jobs. */
namespace {
    define('ABSPATH', dirname(__DIR__, 2) . '/');
    function wp_json_encode($value): string { return json_encode($value, JSON_UNESCAPED_UNICODE); }
    function get_current_user_id(): int { return 11; }
    function current_user_can($capability): bool { return true; }
    function wp_timezone_string(): string { return 'Asia/Tehran'; }
    function get_option($key, $default = false) { return $default; }
    function get_user_by($field, $id) { return null; }
    function user_can($user, $cap): bool { return false; }
    function wp_set_current_user($id): void {}
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Support/Identifier.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/AvailabilityLocalTime.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/LessonRescheduleStore.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/LessonRescheduleSystemActor.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/LessonRescheduleService.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/LessonRescheduleCalendarActor.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/LessonRescheduleCalendarService.php';

    use Delnavazan\Platform\Core\Application\{LessonRescheduleService,LessonRescheduleStore};

    final class FakeRescheduleStore implements LessonRescheduleStore {
        public array $proposalKinds = array();
        public array $replacementFactsData = array('replacement_lesson_id'=>null,'replacement_allowance'=>2,'replacement_used'=>0,'attendance_case_id'=>null,'attendance_state'=>null,'attendance_reason'=>null,'attendance_schedule_version_id'=>null,'delivery_outcome'=>null,'replacement_proposal_state'=>null);
        public array $proposals = array();
        public array $events = array();
        public array $notifications = array();
        public array $calendarJobs = array();
        public array $studentConflicts = array();
        public ?object $duplicateWinner = null;
        public bool $duplicateOnInsert = false;
        public array $lessonContexts = array();
        public bool $atomic = false;
        public bool $failAcceptedNotification = false;
        public bool $failProjectionAfterCommit = false;
        public bool $committed = false;
        public $onProposalLock = null;
        public $onEnsureStudentRoot = null;
        public ?object $lessonIdentityOverride = null;
        public int $canonicalRevision = 0;
        public string $lastTransaction = '';
        private array $snapshot = array();
        private int $sequence = 0;
        public function begin():void {
            $this->committed = false;
            if ($this->atomic) { $this->snapshot = array($this->proposals, $this->events, $this->notifications, $this->calendarJobs); }
        }
        public function commit():void { $this->lastTransaction = 'commit'; $this->committed = true; }
        public function rollback():void {
            if ($this->atomic) { $this->proposals = $this->snapshot[0]; $this->events = $this->snapshot[1]; $this->notifications = $this->snapshot[2]; $this->calendarJobs = $this->snapshot[3]; }
            $this->canonicalRevision = 0;
            $this->committed = false;
            $this->lastTransaction = 'rollback';
        }
        public function proposalByUid(string $uid, bool $lock = false):?object {
            if ($lock && is_callable($this->onProposalLock)) { $hook = $this->onProposalLock; $hook(); }
            foreach ($this->proposals as $row) { if ($row->uid === $uid) return $row; } return null;
        }
        public function proposalByCommandDigest(string $digest):?object { if ($this->duplicateWinner !== null && !$this->duplicateOnInsert) return $this->duplicateWinner; foreach ($this->proposals as $row) { if ($row->command_key_digest === $digest) return $row; } return null; }
        public function proposalByDecisionDigest(string $digest):?object { foreach ($this->proposals as $row) { if (($row->decision_key_digest ?? null) === $digest) return $row; } return null; }
        public function proposal(int $id, bool $lock = false):?object {
            if (!$lock && $this->failProjectionAfterCommit && $this->committed) throw new RuntimeException('projection_read_failed');
            foreach ($this->proposals as $row) { if ((int) $row->id === $id) return $row; } return null;
        }
        public function pendingForStudent(int $studentId):array { return array_values(array_filter($this->proposals, static fn($row) => (int) $row->student_id === $studentId && $row->state === 'pending')); }
        public function pendingForLesson(int $lessonId, bool $lock = false):?object { foreach ($this->proposals as $row) { if ((int) $row->lesson_id === $lessonId && $row->state === 'pending') return $row; } return null; }
        public function proposalRejectionCount(int $lessonId):int { return count(array_filter($this->proposals, static fn($row) => (int) $row->lesson_id === $lessonId && $row->state === 'rejected')); }
        public function proposalKind(int $proposalId):string {
            if ($this->failProjectionAfterCommit && $this->committed) throw new RuntimeException('projection_read_failed');
            return $this->proposalKinds[(int) $proposalId] ?? 'reschedule';
        }
        public function replacementFacts(int $lessonId,int $termId):array { return $this->replacementFactsData; }
        public function lessonContext(int $lessonId):?object { if (array_key_exists($lessonId, $this->lessonContexts)) return $this->lessonContexts[$lessonId]; foreach ($this->proposals as $row) { if ((int) $row->lesson_id === $lessonId) return $this->context; } return $this->context; }
        public function lessonContextByUid(string $lessonUid):?object { return $this->context !== null && $lessonUid === $this->context->lesson_uid ? $this->context : null; }
        public function lessonIdentity(int $lessonId):?object {
            if ($this->lessonIdentityOverride !== null) return $this->lessonIdentityOverride;
            return $this->context !== null ? (object) array('id' => (int) ($this->context->lesson_id ?? 0), 'uid' => (string) ($this->context->lesson_uid ?? ''), 'teacher_id' => (int) ($this->context->teacher_id ?? 0)) : null;
        }
        public function versionIdByUid(string $uid):int { return 7; }
        public function bookingClassByUid(string $uid):?object { return null; }
        public ?object $context = null;
        public function insertProposal(array $data):int { if ($this->duplicateOnInsert) { $this->duplicateOnInsert = false; throw new RuntimeException("Duplicate entry 'synthetic' for key 'command_key_digest'"); } $data['id'] = ++$this->sequence; $this->proposals[] = (object) $data; return $data['id']; }
        public function updateProposal(int $id, int $expectedVersion, array $data):int { foreach ($this->proposals as $i => $row) { if ((int) $row->id === $id && (int) $row->version === $expectedVersion) { $data['version'] = $expectedVersion + 1; $this->proposals[$i] = (object) array_merge((array) $row, $data); return 1; } } throw new RuntimeException('Stale reschedule proposal'); }
        public function insertEvent(array $data):int { $this->events[] = (object) $data; return count($this->events); }
        public function eventsFor(int $proposalId):array { return array_values(array_filter($this->events, static fn($row) => (int) $row->proposal_id === $proposalId)); }
        public function insertNotification(array $data):int {
            if ($this->failAcceptedNotification && $data['event_type'] === 'accepted') { throw new RuntimeException('outbox_write_failed'); }
            $this->notifications[] = (object) $data; return count($this->notifications);
        }
        public function pendingNotifications(int $limit = 20):array { return $this->notifications; }
        public function notification(int $id, bool $lock = false):?object { return $this->notifications[$id - 1] ?? null; }
        public function updateNotification(int $id, array $data):int { return 1; }
        public function insertCalendarJob(array $data):int { $data['id'] = ++$this->sequence; $this->calendarJobs[] = (object) $data; return count($this->calendarJobs); }
        public function pendingCalendarJobs(int $limit = 10):array { return $this->calendarJobs; }
        public function calendarJob(int $id, bool $lock = false):?object { foreach ($this->calendarJobs as $job) { if ((int) $job->id === $id) return $job; } return null; }
        public function updateCalendarJob(int $id, array $data):int { foreach ($this->calendarJobs as $i => $job) { if ((int) $job->id === $id) { $this->calendarJobs[$i] = (object) array_merge((array) $job, $data); return 1; } } return 0; }
        public function ensureAndLockStudentRoot(int $studentId, string $now, int $actor):void {
            if (is_callable($this->onEnsureStudentRoot)) { $hook = $this->onEnsureStudentRoot; $hook(); }
        }
        public function studentConflict(int $studentId, string $startsAtUtc, string $endsAtUtc, int $excludeLessonId):array { return $this->studentConflicts; }
        public function duplicate(Throwable $e):?string { if (preg_match("/Duplicate entry .* for key ['`](?:[^'`.]+\.)?([^'`]+)['`]/i", $e->getMessage(), $m)) return strtolower($m[1]); return null; }
    }

    $fail = static function (string $name, bool $ok): void { if (!$ok) { throw new RuntimeException('Lesson reschedule service unit failed: ' . $name); } };
    $context = static fn(): object => (object) array(
        'lesson_id' => 41, 'lesson_uid' => 'LESSON-41', 'lesson_reference' => 'L-41', 'teacher_id' => 5,
        'student_id' => 9, 'enrolment_id' => 3, 'term_id' => 2, 'teacher_assignment_id' => 8,
        'lifecycle_state' => 'authorised', 'record_model' => 'canonical_term_lesson_v1', 'schedule_version_id' => 71,
        'schedule_version_uid' => 'SCH-71', 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 3 * 86400),
        'ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 3 * 86400 + 1800), 'occupied_ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 3 * 86400 + 2700),
        'duration_minutes' => 30, 'buffer_minutes' => 15, 'schedule_timezone' => 'Asia/Tehran',
    );
    $input = array('timezone' => 'Asia/Tehran', 'calendar' => 'gregorian', 'local_date' => gmdate('Y-m-d', time() + 5 * 86400), 'local_time' => '18:30');

    $store = new FakeRescheduleStore(); $store->context = $context();
    $commits = array();
    $commit = static function (array $payload) use (&$commits): array { $commits[] = $payload; return array('schedule_version_id' => 99, 'created' => true); };
    $service = new LessonRescheduleService($store, static fn() => array(), $commit, static fn() => time(), static fn() => true);

    $proposal = $service->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-0001');
    $fail('a teacher proposal is pending and changes no schedule', $proposal['state'] === 'pending' && $commits === array());
    $fail('proposal preserves canonical duration', $store->proposals[0]->duration_minutes === 30 && $store->proposals[0]->buffer_minutes === 15);
    $fail('proposal records its audit event without retired student or admin notifications', count($store->notifications) === 0 && count($store->events) === 1);
    $again = $service->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-0001');
    $fail('proposal request key is idempotent', $again['idempotent'] === true && count($store->proposals) === 1);
    $threw = false; try { $service->proposeForTeacher(6, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-0002'); } catch (Throwable $e) { $threw = $e->getMessage() === 'portal_object_not_owned'; }
    $fail('another teacher cannot propose a change', $threw);

    $adminStore = new FakeRescheduleStore(); $adminStore->context = $context();
    $adminCommit = static fn(array $p): array => array('schedule_version_id' => 200);
    $adminService = new LessonRescheduleService($adminStore, static fn() => array(), $adminCommit, static fn() => time(), static fn() => true);
    $adminProposal = $adminService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-admin-0001');
    $adminConfirmed = $adminService->confirmAsAdministrator((string) $adminProposal['proposal_uid'], 'admin-confirm-key-0001');
    $fail('administrator can confirm a negotiated proposal', $adminConfirmed['state'] === 'accepted' && (string) $adminStore->proposals[0]->state === 'accepted');
    $adminStore2 = new FakeRescheduleStore(); $adminStore2->context = $context();
    $adminService2 = new LessonRescheduleService($adminStore2, static fn() => array(), $adminCommit, static fn() => time(), static fn() => true);
    $adminProposal2 = $adminService2->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-admin-0002');
    $adminCancelled = $adminService2->cancelAsAdministrator((string) $adminProposal2['proposal_uid'], 'admin-cancel-key-0001');
    $fail('administrator can cancel a pending proposal before a manual change without retired notifications', $adminCancelled['state'] === 'cancelled' && (string) $adminStore2->proposals[0]->state === 'cancelled' && count($adminStore2->notifications) === 0);

    $failStore = new FakeRescheduleStore(); $failStore->context = $context();
    $failCommit = static function (array $p): array { throw new InvalidArgumentException('teacher_unavailable'); };
    $failService = new LessonRescheduleService($failStore, static fn() => array(), $failCommit, static fn() => time(), static fn() => true);
    $failProposal = $failService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-admin-0003');
    $threw = false; try { $failService->decideForStudent(9, (string) $failProposal['proposal_uid'], 'accept', 'decision-key-fail-0001'); } catch (Throwable $e) { $threw = $e->getMessage() === 'teacher_unavailable'; }
    $fail('a permanent acceptance refusal closes the pending request', $threw && (string) $failStore->proposals[0]->state === 'failed' && (string) $failStore->proposals[0]->failure_code === 'teacher_unavailable');
    $failedEvents = $failStore->eventsFor((int) $failStore->proposals[0]->id);
    $fail('a permanent acceptance refusal records the visible failed event with its reason', count($failedEvents) === 2 && $failedEvents[1]->event_type === 'failed' && $failedEvents[1]->reason_code === 'reschedule_acceptance_failed' && (string) $failStore->proposals[0]->failure_code === 'teacher_unavailable');
    $retryAfterFailure = $failService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-admin-0004');
    $fail('a Teacher can submit a fresh request after a closed failure', $retryAfterFailure['state'] === 'pending' && count($failStore->proposals) === 2 && (string) $failStore->proposals[0]->state === 'failed' && (string) $failStore->proposals[1]->state === 'pending');

    $expiryStore = new FakeRescheduleStore(); $expiryStore->context = $context();
    $expiryService = new LessonRescheduleService($expiryStore, static fn() => array(), $adminCommit, static fn() => time(), static fn() => true);
    $expiryProposal = $expiryService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-admin-0005');
    $expiryStore->proposals[0]->expires_at = gmdate('Y-m-d H:i:s', time() - 60);
    $threw = false; try { $expiryService->decideForStudent(9, (string) $expiryProposal['proposal_uid'], 'accept', 'decision-key-expired-0001'); } catch (Throwable $e) { $threw = $e->getMessage() === 'reschedule_proposal_expired'; }
    $fail('an expired pending proposal is closed as failed instead of remaining silently pending', $threw && (string) $expiryStore->proposals[0]->state === 'failed' && (string) $expiryStore->proposals[0]->failure_code === 'reschedule_proposal_expired' && count($expiryStore->calendarJobs) === 0);
    $afterExpiry = $expiryService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-admin-0006');
    $fail('a fresh proposal is accepted after an expired proposal is closed', $afterExpiry['state'] === 'pending' && count($expiryStore->proposals) === 2 && (string) $expiryStore->proposals[1]->state === 'pending');

    // Effective expiry is min(expires_at, proposed start): a future stored expires_at cannot
    // advertise an already-past proposed time as actionable.
    foreach (array('accept', 'reject') as $boundaryDecision) {
        $boundaryStore = new FakeRescheduleStore(); $boundaryStore->context = $context();
        $boundaryService = new LessonRescheduleService($boundaryStore, static fn() => array(), $adminCommit, static fn() => time(), static fn() => true);
        $boundaryProposal = $boundaryService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-boundary-' . $boundaryDecision);
        $boundaryStore->proposals[0]->expires_at = gmdate('Y-m-d H:i:s', time() + 3600);
        $boundaryStore->proposals[0]->proposed_starts_at_utc = gmdate('Y-m-d H:i:s', time() - 60);
        $threw = false; try { $boundaryService->decideForStudent(9, (string) $boundaryProposal['proposal_uid'], $boundaryDecision, 'decision-key-boundary-' . $boundaryDecision); } catch (Throwable $e) { $threw = $e->getMessage() === 'reschedule_proposal_expired'; }
        $fail('proposed-start boundary expires a pending proposal while expires_at is still in the future for ' . $boundaryDecision, $threw && (string) $boundaryStore->proposals[0]->state === 'failed' && (string) $boundaryStore->proposals[0]->failure_code === 'reschedule_proposal_expired' && $boundaryStore->calendarJobs === array());
    }
    $fail('central effective expiry rule recognizes both stored expiry and proposed start', LessonRescheduleService::proposalExpired(gmdate('Y-m-d H:i:s', time() - 1), gmdate('Y-m-d H:i:s', time() + 3600), time()) === true && LessonRescheduleService::proposalExpired(gmdate('Y-m-d H:i:s', time() + 3600), gmdate('Y-m-d H:i:s', time() - 1), time()) === true && LessonRescheduleService::proposalExpired(gmdate('Y-m-d H:i:s', time() + 3600), gmdate('Y-m-d H:i:s', time() + 3600), time()) === false && str_contains(LessonRescheduleService::pendingSqlCondition('r'), 'r.proposed_starts_at_utc>UTC_TIMESTAMP()') && str_contains(LessonRescheduleService::pendingSqlCondition('r'), 'r.expires_at>UTC_TIMESTAMP()'));
    $actionableSql = LessonRescheduleService::actionablePendingSqlCondition('r', 'wp_dzn_canonical_lesson_schedule_versions');
    $activeSql = LessonRescheduleService::activeResolutionSqlCondition('r', 'wp_dzn_canonical_lesson_schedule_versions');
    $fail('shared actionable-pending predicate includes exact schedule-version applicability and effective expiry', str_contains($actionableSql, "r.state='pending'") && str_contains($actionableSql, 'pv.id=r.schedule_version_id') && str_contains($actionableSql, 'pv.applicable_slot=1') && str_contains($actionableSql, 'pv.superseded_at IS NULL') && str_contains($actionableSql, 'r.proposed_starts_at_utc>UTC_TIMESTAMP()') && str_contains($actionableSql, 'r.expires_at>UTC_TIMESTAMP()'));
    $fail('shared active-resolution predicate requires exact schedule-version applicability for accepted and pending rows', str_contains($activeSql, "r.state IN ('committing','accepted')") && str_contains($activeSql, 'pv.id=r.schedule_version_id') && str_contains($activeSql, "r.state='pending'"));

    $store->studentConflicts = array(array('lesson_id' => 12));
    $conflictService = new LessonRescheduleService($store, static fn() => array(), $commit, static fn() => time(), static fn() => true);
    $threw = false; try { $conflictService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-0003'); } catch (Throwable $e) { $threw = $e->getMessage() === 'student_slot_conflict'; }
    $fail('student conflict is refused before any proposal is written', $threw);
    $store->studentConflicts = array(array('lesson_id' => 12));
    $notificationsBeforeConflict = count($store->notifications);
    $threw = false; try { $service->decideForStudent(9, (string) $store->proposals[0]->uid, 'accept', 'decision-key-0009'); } catch (Throwable $e) { $threw = $e->getMessage() === 'student_slot_conflict'; }
    $fail('an acceptance conflict changes no proposal, schedule or outbox state', $threw && $store->proposals[0]->state === 'pending' && count($commits) === 0 && count($store->notifications) === $notificationsBeforeConflict && $store->calendarJobs === array());
    $store->studentConflicts = array();

    $accepted = $service->decideForStudent(9, (string) $store->proposals[0]->uid, 'accept', 'decision-key-0001');
    $fail('acceptance commits through the canonical service', $accepted['state'] === 'accepted' && count($commits) === 1 && $accepted['result_schedule_version_id'] === 99);
    $fail('acceptance preserves duration in the canonical payload', $commits[0]['input']['duration_minutes'] === 30 && $commits[0]['input']['expected_schedule_version_id'] === 71);
    $fail('acceptance queues calendar sync without retired acceptance notifications', count($store->notifications) === 0 && count($store->calendarJobs) === 1);
    $acceptedEvent = null; foreach ($store->events as $event) { if ($event->event_type === 'accepted') { $acceptedEvent = $event; } }
    $fail('accepted event attributes the real student decision actor and schedule facts', $acceptedEvent
        && (int) $acceptedEvent->authenticated_user_id === 11
        && (int) $acceptedEvent->student_id === 9
        && $acceptedEvent->proposal_uid === (string) $store->proposals[0]->uid
        && (int) $acceptedEvent->expected_schedule_version_id === 71
        && (int) $acceptedEvent->result_schedule_version_id === 99
        && $acceptedEvent->command_key_digest === hash('sha256', 'decision-key-0001')
        && $acceptedEvent->proposed_starts_at_utc === (string) $store->proposals[0]->proposed_starts_at_utc);
    $replay = $service->decideForStudent(9, (string) $store->proposals[0]->uid, 'accept', 'decision-key-0001');
    $fail('repeated decision is idempotent and returns persisted kind', $replay['idempotent'] === true && $replay['state'] === 'accepted' && ($replay['kind'] ?? '') === 'reschedule' && count($commits) === 1);
    $threw = false; try { $service->decideForStudent(9, (string) $store->proposals[0]->uid, 'reject', 'decision-key-0002'); } catch (Throwable $e) { $threw = $e->getMessage() === 'reschedule_proposal_already_decided'; }
    $fail('a second concurrent decision cannot move an accepted proposal', $threw);
    $threw = false; try { $service->decideForStudent(9, (string) $store->proposals[0]->uid, 'reject', 'decision-key-0001'); } catch (Throwable $e) { $threw = $e->getMessage() === 'reschedule_proposal_already_decided'; }
    $fail('a decision key cannot be replayed with a different submitted verb', $threw && count($commits) === 1 && (string) $store->proposals[0]->state === 'accepted');
    $secondProposal = $service->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-conflict-0001');
    $threw = false; try { $service->decideForStudent(9, (string) $secondProposal['proposal_uid'], 'accept', 'decision-key-0001'); } catch (Throwable $e) { $threw = $e->getMessage() === 'reschedule_proposal_already_decided'; }
    $fail('reusing a decision key for a different proposal is refused without moving it', $threw && (string) $store->proposals[1]->state === 'pending' && count($commits) === 1);

    $store2 = new FakeRescheduleStore(); $store2->context = $context(); $commits2 = array();
    $service2 = new LessonRescheduleService($store2, static fn() => array(), static function (array $payload) use (&$commits2): array { $commits2[] = $payload; return array('schedule_version_id' => 100); }, static fn() => time(), static fn() => true);
    $p2 = $service2->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-0010');
    $rejected = $service2->decideForStudent(9, (string) $store2->proposals[0]->uid, 'reject', 'decision-key-0010');
    $fail('rejection never commits schedule authority and returns persisted kind', $rejected['state'] === 'rejected' && ($rejected['kind'] ?? '') === 'reschedule' && $commits2 === array());
    $fail('rejection queues only the retained Teacher email and SMS notices', count($store2->notifications) === 2 && $store2->notifications[0]->event_type === 'rejected' && $store2->notifications[0]->audience === 'teacher' && $store2->notifications[0]->channel === 'email' && $store2->notifications[1]->event_type === 'rejected' && $store2->notifications[1]->audience === 'teacher' && $store2->notifications[1]->channel === 'sms');
    $rejectReplay = $service2->decideForStudent(9, (string) $store2->proposals[0]->uid, 'reject', 'decision-key-0010');
    $fail('rejection replay is exact and preserves rejected state and kind without duplicate notices', $rejectReplay['idempotent'] === true && $rejectReplay['state'] === 'rejected' && ($rejectReplay['kind'] ?? '') === 'reschedule' && count($store2->notifications) === 2);
    $threw = false; try { $service2->decideForStudent(9, (string) $store2->proposals[0]->uid, 'accept', 'decision-key-0010'); } catch (Throwable $e) { $threw = $e->getMessage() === 'reschedule_proposal_already_decided'; }
    $fail('a rejected proposal cannot report acceptance when its key is replayed with accept', $threw && $commits2 === array());

    $store3 = new FakeRescheduleStore(); $store3->context = $context(); $stale = $context(); $stale->schedule_version_id = 72;
    $service3 = new LessonRescheduleService($store3, static fn() => array(), static fn(array $p): array => array('schedule_version_id' => 101), static fn() => time(), static fn() => true);
    $service3->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-0020');
    $store3->context = $stale;
    $threw = false; try { $service3->decideForStudent(9, (string) $store3->proposals[0]->uid, 'accept', 'decision-key-0020'); } catch (Throwable $e) { $threw = $e->getMessage() === 'stale_schedule_version'; }
    $fail('a confirmed superseded schedule version closes the proposal as failed with its reason', $threw && $store3->proposals[0]->state === 'failed' && (string) $store3->proposals[0]->failure_code === 'stale_schedule_version' && $store3->calendarJobs === array());

    // Rejection must also validate the exact schedule version before writing or enqueueing notices.
    $staleRejectStore = new FakeRescheduleStore(); $staleRejectStore->context = $context();
    $staleRejectService = new LessonRescheduleService($staleRejectStore, static fn() => array(), static fn(array $p): array => array('schedule_version_id' => 101), static fn() => time(), static fn() => true);
    $staleRejectService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-stale-reject-0001');
    $staleRejectContext = $context(); $staleRejectContext->schedule_version_id = 72;
    $staleRejectStore->context = $staleRejectContext;
    $threw = false; try { $staleRejectService->decideForStudent(9, (string) $staleRejectStore->proposals[0]->uid, 'reject', 'decision-key-stale-reject-0001'); } catch (Throwable $e) { $threw = $e->getMessage() === 'stale_schedule_version'; }
    $fail('rejecting a superseded pending proposal closes it failed before any write or Teacher notice', $threw && (string) $staleRejectStore->proposals[0]->state === 'failed' && (string) $staleRejectStore->proposals[0]->failure_code === 'stale_schedule_version' && $staleRejectStore->notifications === array() && $staleRejectStore->calendarJobs === array());

    // Teacher replay must report a superseded or released schedule as terminal, never as visible.
    $replayStore = new FakeRescheduleStore(); $replayStore->context = $context();
    $replayService = new LessonRescheduleService($replayStore, static fn() => array(), static fn(array $p): array => array('schedule_version_id' => 101), static fn() => time(), static fn() => true);
    $replayKey = 'request-key-stale-replay-0001';
    $replayService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, $replayKey);
    $replayStore->context->schedule_version_id = 72; $replayStore->context->schedule_version_uid = 'SCH-72';
    $staleReplay = $replayService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-72', $input, $replayKey);
    $fail('Teacher replay of a superseded pending proposal returns the terminal failed state', ($staleReplay['idempotent'] ?? false) === true && ($staleReplay['state'] ?? '') === 'failed' && ($staleReplay['failure_code'] ?? '') === 'stale_schedule_version' && count($replayStore->proposals) === 1 && (string) $replayStore->proposals[0]->state === 'pending' && $replayStore->notifications === array() && $replayStore->calendarJobs === array());
    $releasedStore = new FakeRescheduleStore(); $releasedStore->context = $context();
    $releasedStore->lessonIdentityOverride = (object) array('id' => 41, 'uid' => 'LESSON-41', 'teacher_id' => 5);
    $releasedService = new LessonRescheduleService($releasedStore, static fn() => array(), static fn(array $p): array => array('schedule_version_id' => 101), static fn() => time(), static fn() => true);
    $releasedKey = 'request-key-released-replay-0001';
    $releasedService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, $releasedKey);
    $releasedStore->context = null;
    $releasedReplay = $releasedService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, $releasedKey);
    $fail('Teacher replay with no current schedule returns the terminal failed state without losing ownership validation', ($releasedReplay['idempotent'] ?? false) === true && ($releasedReplay['state'] ?? '') === 'failed' && ($releasedReplay['failure_code'] ?? '') === 'stale_schedule_version' && $releasedStore->notifications === array());

    // Duplicate-key recovery must pass through the same validated Teacher replay path as the
    // ordinary lookup: rejecting another Teacher's row, another Lesson's row, or returning a
    // stale pending row as if it were live.
    $winnerBase = static function (int $teacherId, int $lessonId, int $versionId) use ($input): object {
        return (object) array(
            'id' => 900, 'uid' => 'PROP-WIN-DUP', 'lesson_id' => $lessonId, 'schedule_version_id' => $versionId,
            'teacher_id' => $teacherId, 'student_id' => 9, 'enrolment_id' => 3, 'term_id' => 2, 'teacher_assignment_id' => 8,
            'proposed_starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 2 * 86400), 'proposed_ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 2 * 86400 + 1800),
            'proposed_occupied_ends_at_utc' => gmdate('Y-m-d H:i:s', time() + 2 * 86400 + 2700), 'duration_minutes' => 30, 'buffer_minutes' => 15,
            'schedule_timezone' => 'Asia/Tehran', 'local_wall_date' => (string) $input['local_date'], 'local_wall_time' => '18:30:00',
            'state' => 'pending', 'failure_code' => null, 'result_schedule_version_id' => null, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 7200),
            'created_at' => gmdate('Y-m-d H:i:s'), 'decided_at' => null, 'command_key_digest' => 'synthetic-winner-digest',
        );
    };
    $dupOwnerStore = new FakeRescheduleStore(); $dupOwnerStore->context = $context();
    $dupOwnerStore->duplicateWinner = $winnerBase(6, 41, 71); $dupOwnerStore->duplicateOnInsert = true;
    $dupOwnerService = new LessonRescheduleService($dupOwnerStore, static fn() => array(), $adminCommit, static fn() => time(), static fn() => true);
    $threw = false; try { $dupOwnerService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-dup-owner-0001'); } catch (Throwable $e) { $threw = $e->getMessage() === 'portal_object_not_owned'; }
    $fail('duplicate-key Teacher replay rejects another Teacher ownership', $threw && $dupOwnerStore->proposals === array() && $dupOwnerStore->notifications === array());
    $dupLessonStore = new FakeRescheduleStore(); $dupLessonStore->context = $context();
    $otherLesson = $context(); $otherLesson->lesson_id = 42; $otherLesson->lesson_uid = 'LESSON-42';
    $dupLessonStore->lessonContexts[42] = $otherLesson;
    $dupLessonStore->duplicateWinner = $winnerBase(5, 42, 71); $dupLessonStore->duplicateOnInsert = true;
    $dupLessonService = new LessonRescheduleService($dupLessonStore, static fn() => array(), $adminCommit, static fn() => time(), static fn() => true);
    $threw = false; try { $dupLessonService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-dup-lesson-0001'); } catch (Throwable $e) { $threw = $e->getMessage() === 'portal_object_not_owned'; }
    $fail('duplicate-key Teacher replay rejects another Lesson identity', $threw && $dupLessonStore->proposals === array() && $dupLessonStore->notifications === array());
    $dupStaleStore = new FakeRescheduleStore(); $dupStaleStore->context = $context(); $dupStaleContext = $context(); $dupStaleContext->schedule_version_id = 72; $dupStaleContext->schedule_version_uid = 'SCH-72'; $dupStaleStore->context = $dupStaleContext;
    $dupStaleStore->duplicateWinner = $winnerBase(5, 41, 71); $dupStaleStore->duplicateOnInsert = true;
    $dupStaleService = new LessonRescheduleService($dupStaleStore, static fn() => array(), $adminCommit, static fn() => time(), static fn() => true);
    $dupStaleResult = $dupStaleService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-72', $input, 'request-key-dup-stale-0001');
    $fail('duplicate-key Teacher replay normalizes a stale pending winner as terminal failed', ($dupStaleResult['idempotent'] ?? false) === true && ($dupStaleResult['state'] ?? '') === 'failed' && ($dupStaleResult['failure_code'] ?? '') === 'stale_schedule_version' && $dupStaleStore->proposals === array() && $dupStaleStore->notifications === array() && $dupStaleStore->calendarJobs === array());

    $store4 = new FakeRescheduleStore(); $store4->context = $context();
    $service4 = new LessonRescheduleService($store4, static fn() => array(), static fn(array $p): array => array('schedule_version_id' => 102), static fn() => time(), static fn() => true);
    $service4->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-0030');
    $store4->proposals[0]->state = 'accepted';
    $store4->proposals[0]->decision_key_digest = hash('sha256', 'another-decision-key');
    $threw = false; try { $service4->decideForStudent(9, (string) $store4->proposals[0]->uid, 'accept', 'decision-key-0031'); } catch (Throwable $e) { $threw = $e->getMessage() === 'reschedule_proposal_already_decided'; }
    $fail('a competing decision cannot move a terminal proposal', $threw);

    $atomicStore = new FakeRescheduleStore(); $atomicStore->context = $context(); $atomicStore->atomic = true; $atomicStore->failAcceptedNotification = true;
    $atomicService = new LessonRescheduleService($atomicStore, static fn() => array(), static function (array $p) use ($atomicStore): array { $atomicStore->canonicalRevision = 1; return array('schedule_version_id' => 103); }, static fn() => time(), static fn() => true);
    $atomicService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-0040');
    $acceptedNoOutbox = $atomicService->decideForStudent(9, (string) $atomicStore->proposals[0]->uid, 'accept', 'decision-key-0040');
    $fail('acceptance commits without retired notification outbox writes', $acceptedNoOutbox['state'] === 'accepted' && $atomicStore->lastTransaction === 'commit' && $atomicStore->canonicalRevision === 1 && $atomicStore->proposals[0]->state === 'accepted' && count($atomicStore->events) === 2 && count($atomicStore->notifications) === 0 && count($atomicStore->calendarJobs) === 1);

    $store6 = new FakeRescheduleStore(); $store6->context = $context();
    $replaceService = new LessonRescheduleService($store6, static fn() => array(), static fn(array $p): array => array('schedule_version_id' => 105), static fn() => time(), static fn() => true);
    $replaceService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-0060');
    $input2 = $input; $input2['local_time'] = '19:30';
    $replaceService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input2, 'request-key-0061');
    $fail('a teacher can replace their own pending proposal without allowing duplicate pendings', $store6->proposals[0]->state === 'cancelled' && $store6->proposals[1]->state === 'pending' && $store6->proposals[1]->pending_slot === 1);

    $store5 = new FakeRescheduleStore(); $store5->context = $context(); $teacherCommits = array();
    $createService = new LessonRescheduleService($store5, static fn() => array(), static function (array $p) use (&$teacherCommits): array { $teacherCommits[] = $p; return array('schedule_version_id' => 104); }, static fn() => time(), static fn() => true);
    $createService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-0050');
    $conflictAcceptance = new LessonRescheduleService($store5, static fn() => array(array('lesson_id' => 77)), static function (array $p) use (&$teacherCommits): array { $teacherCommits[] = $p; return array('schedule_version_id' => 104); }, static fn() => time(), static fn() => true);
    $threw = false; try { $conflictAcceptance->decideForStudent(9, (string) $store5->proposals[0]->uid, 'accept', 'decision-key-0050'); } catch (Throwable $e) { $threw = $e->getMessage() === 'teacher_slot_conflict'; }
    $fail('teacher occupancy conflict refuses without canonical change or proposal transition', $threw && $teacherCommits === array() && $store5->proposals[0]->state === 'pending' && $store5->calendarJobs === array());

    // A time outside the Teacher's published availability is a visible refusal until the Teacher
    // explicitly confirms it. Confirmation records a dated availability window in the same
    // proposal transaction; a stronger block still refuses.
    $outsideStore = new FakeRescheduleStore(); $outsideStore->context = $context();
    $outsideService = new LessonRescheduleService($outsideStore, static fn() => array(), static fn(array $p): array => array('schedule_version_id' => 106), static fn() => time(), static fn() => false);
    $threw = false; try { $outsideService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-outside-0001'); } catch (Throwable $e) { $threw = $e->getMessage() === 'teacher_availability_confirmation_required'; }
    $fail('outside availability requires explicit teacher confirmation', $threw && $outsideStore->proposals === array());

    $confirmStore = new FakeRescheduleStore(); $confirmStore->context = $context();
    $available = false; $confirmationArgs = null;
    $confirmService = new LessonRescheduleService(
        $confirmStore,
        static fn() => array(),
        static fn(array $p): array => array('schedule_version_id' => 107),
        static fn() => time(),
        static function () use (&$available): bool { return $available; },
        null,
        null,
        static function (int $teacherId, string $startDate, string $startTime, string $endDate, string $endTime, string $timezone) use (&$available, &$confirmationArgs): void {
            $confirmationArgs = array($teacherId, $startDate, $startTime, $endDate, $endTime, $timezone);
            $available = true;
        }
    );
    $confirmedInput = $input; $confirmedInput['confirm_outside_availability'] = true;
    $confirmedOutside = $confirmService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $confirmedInput, 'request-key-outside-0002');
    $fail('confirmed outside availability sends the proposal and records the exact local window', $confirmedOutside['outside_availability_confirmed'] === true && (string) $confirmStore->proposals[0]->state === 'pending' && $confirmationArgs === array(5, (string) $input['local_date'], '18:30:00', (string) $input['local_date'], '19:00:00', 'Asia/Tehran'));

    $blockedStore = new FakeRescheduleStore(); $blockedStore->context = $context();
    $blockedService = new LessonRescheduleService($blockedStore, static fn() => array(), static fn(array $p): array => array('schedule_version_id' => 108), static fn() => time(), static fn() => false, null, null, static function (): void {});
    $threw = false; try { $blockedService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $confirmedInput, 'request-key-outside-0003'); } catch (Throwable $e) { $threw = $e->getMessage() === 'teacher_availability_confirmation_blocked'; }
    $fail('an explicit day off still refuses a confirmed outside-availability request', $threw && $blockedStore->proposals === array());

    $providerOutage = new \Delnavazan\Platform\Integrations\LessonRescheduleCalendarService($store, static function (array $job): array { throw new RuntimeException('provider_outage'); }, static fn() => time(), static fn() => true);
    $providerOutage->dispatchPending(5);
    $fail('provider outage does not revoke an accepted reschedule', (string) $store->proposals[0]->state === 'accepted' && count($commits) === 1 && (string) $store->calendarJobs[0]->state === 'retry');
    $providerRecovered = new \Delnavazan\Platform\Integrations\LessonRescheduleCalendarService($store, static fn(array $job): array => array('state' => 'handed_off'), static fn() => time(), static fn() => true);
    $providerRecovered->dispatchPending(5);
    $fail('provider recovery completes the same job without a second schedule revision', (string) $store->calendarJobs[0]->state === 'completed' && count($commits) === 1);

    $fail('accepted reschedule moves its protected commercial interval', str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/platform/src/Core/Application/CommercialCapacityAuthority.php'), 'reviseForReschedule') && str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/platform/src/Core/Application/CanonicalLessonScheduleService.php'), 'reviseForReschedule'));

    // A decision that waits on the proposal row lock across the effective deadline must be
    // refused before it can accept or reject and enqueue Teacher notices.
    foreach (array('accept', 'reject') as $lockedDecision) {
        $lockStore = new FakeRescheduleStore(); $lockStore->context = $context(); $lockClock = time();
        $lockService = new LessonRescheduleService($lockStore, static fn() => array(), $commit, static function () use (&$lockClock): int { return $lockClock; }, static fn() => true);
        $lockProposal = $lockService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-lock-' . $lockedDecision);
        $lockStore->proposals[0]->expires_at = gmdate('Y-m-d H:i:s', $lockClock + 60);
        $lockStore->onProposalLock = static function () use (&$lockClock): void { $lockClock += 120; };
        $threw = false; try { $lockService->decideForStudent(9, (string) $lockProposal['proposal_uid'], $lockedDecision, 'decision-key-lock-' . $lockedDecision); } catch (Throwable $e) { $threw = $e->getMessage() === 'reschedule_proposal_expired'; }
        $fail('decision waiting on the proposal lock across expiry must be refused before ' . $lockedDecision, $threw && (string) $lockStore->proposals[0]->state === 'failed' && (string) $lockStore->proposals[0]->failure_code === 'reschedule_proposal_expired' && $lockStore->notifications === array() && $lockStore->calendarJobs === array());
    }
    $rootStore = new FakeRescheduleStore(); $rootStore->context = $context(); $rootClock = time(); $rootCommits = array();
    $rootService = new LessonRescheduleService($rootStore, static fn() => array(), static function (array $p) use (&$rootCommits): array { $rootCommits[] = $p; return array('schedule_version_id' => 120); }, static function () use (&$rootClock): int { return $rootClock; }, static fn() => true);
    $rootProposal = $rootService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-root-lock-accept');
    $rootStore->proposals[0]->expires_at = gmdate('Y-m-d H:i:s', $rootClock + 60);
    $rootStore->onEnsureStudentRoot = static function () use (&$rootClock): void { $rootClock += 120; };
    $threw = false; try { $rootService->decideForStudent(9, (string) $rootProposal['proposal_uid'], 'accept', 'decision-key-root-lock-accept'); } catch (Throwable $e) { $threw = $e->getMessage() === 'reschedule_proposal_expired'; }
    $fail('acceptance rechecks expiry after the Student root lock wait before any commit', $threw && (string) $rootStore->proposals[0]->state === 'failed' && (string) $rootStore->proposals[0]->failure_code === 'reschedule_proposal_expired' && $rootCommits === array() && $rootStore->calendarJobs === array());
    $rejectRootStore = new FakeRescheduleStore(); $rejectRootStore->context = $context(); $rejectRootClock = time();
    $rejectRootService = new LessonRescheduleService($rejectRootStore, static fn() => array(), $commit, static function () use (&$rejectRootClock): int { return $rejectRootClock; }, static fn() => true);
    $rejectRootProposal = $rejectRootService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-reject-root-0001');
    $rejectRootStore->proposals[0]->expires_at = gmdate('Y-m-d H:i:s', $rejectRootClock + 60);
    $rejectRootStore->onEnsureStudentRoot = static function () use (&$rejectRootClock): void { $rejectRootClock += 120; };
    $threw = false; try { $rejectRootService->decideForStudent(9, (string) $rejectRootProposal['proposal_uid'], 'reject', 'decision-key-reject-root-0001'); } catch (Throwable $e) { $threw = $e->getMessage() === 'reschedule_proposal_expired'; }
    $fail('rejection rechecks expiry after the Student root lock wait without queueing notices', $threw && (string) $rejectRootStore->proposals[0]->state === 'failed' && (string) $rejectRootStore->proposals[0]->failure_code === 'reschedule_proposal_expired' && $rejectRootStore->notifications === array());
    $rejectRaceStore = new FakeRescheduleStore(); $rejectRaceStore->context = $context();
    $rejectRaceService = new LessonRescheduleService($rejectRaceStore, static fn() => array(), $commit, static fn() => time(), static fn() => true);
    $rejectRaceProposal = $rejectRaceService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-reject-race-0001');
    $rejectRaceStore->proposals[0]->expires_at = gmdate('Y-m-d H:i:s', time() + 3600);
    $rejectRaceStore->onEnsureStudentRoot = static function () use ($rejectRaceStore): void { $rejectRaceStore->context->schedule_version_id = 72; };
    $threw = false; try { $rejectRaceService->decideForStudent(9, (string) $rejectRaceProposal['proposal_uid'], 'reject', 'decision-key-reject-race-0001'); } catch (Throwable $e) { $threw = $e->getMessage() === 'stale_schedule_version'; }
    $rejectRaceEvents = $rejectRaceStore->eventsFor((int) $rejectRaceStore->proposals[0]->id);
    $rejectEventCount = count(array_filter($rejectRaceEvents, static fn($event): bool => $event->event_type === 'rejected'));
    $fail('rejection revalidates the exact schedule version under the Student root lock before writing', $threw && (string) $rejectRaceStore->proposals[0]->state === 'failed' && (string) $rejectRaceStore->proposals[0]->failure_code === 'stale_schedule_version' && $rejectRaceStore->notifications === array() && $rejectEventCount === 0);

    // The canonical scheduler invokes the caller guard after every downstream lock and before
    // its first mutation; a wait across expiry rolls the whole transaction back.
    $downstreamStore = new FakeRescheduleStore(); $downstreamStore->context = $context(); $downstreamClock = time(); $downstreamCalls = 0;
    $downstreamCommit = static function (array $payload) use (&$downstreamClock, &$downstreamCalls, $downstreamStore): array {
        if (!is_callable($payload['after_locks'] ?? null)) throw new RuntimeException('after_locks_missing');
        $downstreamCalls++;
        $downstreamStore->canonicalRevision = 1;
        $downstreamClock += 120;
        $payload['after_locks']();
        return array('schedule_version_id' => 123);
    };
    $downstreamService = new LessonRescheduleService($downstreamStore, static fn() => array(), $downstreamCommit, static function () use (&$downstreamClock): int { return $downstreamClock; }, static fn() => true);
    $downstreamProposal = $downstreamService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-downstream-expiry-0001');
    $downstreamStore->proposals[0]->expires_at = gmdate('Y-m-d H:i:s', $downstreamClock + 60);
    $threw = false; try { $downstreamService->decideForStudent(9, (string) $downstreamProposal['proposal_uid'], 'accept', 'decision-key-downstream-expiry-0001'); } catch (Throwable $e) { $threw = $e->getMessage() === 'reschedule_proposal_expired'; }
    $fail('canonical after-lock expiry guard refuses and rolls back a decision that waited past the deadline', $threw && $downstreamCalls === 1 && $downstreamStore->canonicalRevision === 0 && (string) $downstreamStore->proposals[0]->state === 'failed' && (string) $downstreamStore->proposals[0]->failure_code === 'reschedule_proposal_expired' && $downstreamStore->calendarJobs === array() && $downstreamStore->notifications === array());
    $postStore = new FakeRescheduleStore(); $postStore->context = $context(); $postClock = time(); $postCalls = 0;
    $postCommit = static function (array $payload) use (&$postClock, &$postCalls, $postStore): array {
        $postCalls++;
        $postStore->canonicalRevision = 1;
        $postClock += 120;
        return array('schedule_version_id' => 124);
    };
    $postService = new LessonRescheduleService($postStore, static fn() => array(), $postCommit, static function () use (&$postClock): int { return $postClock; }, static fn() => true);
    $postProposal = $postService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-post-canonical-expiry-0001');
    $postStore->proposals[0]->expires_at = gmdate('Y-m-d H:i:s', $postClock + 60);
    $threw = false; try { $postService->decideForStudent(9, (string) $postProposal['proposal_uid'], 'accept', 'decision-key-post-canonical-expiry-0001'); } catch (Throwable $e) { $threw = $e->getMessage() === 'reschedule_proposal_expired'; }
    $fail('post-canonical expiry boundary rolls back before accepted state or calendar job persistence', $threw && $postCalls === 1 && $postStore->canonicalRevision === 0 && (string) $postStore->proposals[0]->state === 'failed' && $postStore->calendarJobs === array() && $postStore->notifications === array());

    // A projection-read failure after the decision commits must not turn a committed outcome
    // into an error or duplicate its side effects.
    foreach (array('accept', 'reject') as $projectionDecision) {
        $projectionStore = new FakeRescheduleStore(); $projectionStore->context = $context(); $projectionCommits = array();
        $projectionService = new LessonRescheduleService($projectionStore, static fn() => array(), static function (array $p) use (&$projectionCommits): array { $projectionCommits[] = $p; return array('schedule_version_id' => 121); }, static fn() => time(), static fn() => true);
        $projectionProposal = $projectionService->proposeForTeacher(5, 'Asia/Tehran', 'LESSON-41', 'SCH-71', $input, 'request-key-projection-' . $projectionDecision);
        $projectionStore->failProjectionAfterCommit = true;
        try { $projectionOutcome = $projectionService->decideForStudent(9, (string) $projectionProposal['proposal_uid'], $projectionDecision, 'decision-key-projection-' . $projectionDecision); $projectionError = null; }
        catch (Throwable $error) { $projectionOutcome = null; $projectionError = $error; }
        $expectedState = $projectionDecision === 'accept' ? 'accepted' : 'rejected';
        $fail('post-commit projection failure must not fail a committed ' . $projectionDecision . ' decision', $projectionError === null && is_array($projectionOutcome) && $projectionOutcome['state'] === $expectedState && ($projectionOutcome['kind'] ?? '') === 'reschedule' && (string) $projectionStore->proposals[0]->state === $expectedState);
        if ($projectionDecision === 'accept') $fail('projection failure after committed acceptance must not duplicate canonical or calendar side effects', count($projectionCommits) === 1 && count($projectionStore->calendarJobs) === 1);
        else $fail('projection failure after committed rejection must not duplicate Teacher notices', count($projectionStore->notifications) === 2);
    }

    require_once dirname(__DIR__, 2) . '/platform/src/Portals/LessonRescheduleController.php';
    $studentCode = new ReflectionMethod(\Delnavazan\Platform\Portals\LessonRescheduleController::class, 'student_code');
    $studentCode->setAccessible(true);
    $fail('controlled outcome vocabulary keeps known refusal codes', $studentCode->invoke(null, new InvalidArgumentException('teacher_unavailable')) === 'teacher_unavailable');
    $fail('controlled outcome vocabulary maps unknown slug-shaped exceptions to the generic fallback', $studentCode->invoke(null, new InvalidArgumentException('crafted_slug_exception_value')) === 'reschedule_failed');
    $decisionOutcome = new ReflectionMethod(\Delnavazan\Platform\Portals\LessonRescheduleController::class, 'studentDecisionOutcome');
    $decisionOutcome->setAccessible(true);
    $fail('persisted rejection drives outcome regardless of submitted verb', $decisionOutcome->invoke(null, array('state' => 'rejected', 'kind' => 'replacement')) === array('replacement_rejected', false) && $decisionOutcome->invoke(null, array('state' => 'accepted', 'kind' => 'reschedule')) === array('reschedule_accepted', false) && $decisionOutcome->invoke(null, array('state' => 'rejected', 'kind' => 'reschedule')) === array('reschedule_rejected', false) && $decisionOutcome->invoke(null, array('state' => 'accepted', 'kind' => 'replacement')) === array('replacement_accepted', false) && $decisionOutcome->invoke(null, array('state' => 'failed', 'kind' => 'reschedule')) === array('reschedule_failed', true));
    $proposalOutcome = new ReflectionMethod(\Delnavazan\Platform\Portals\LessonRescheduleController::class, 'proposalOutcome');
    $proposalOutcome->setAccessible(true);
    $liveReplay = $proposalOutcome->invoke(null, array('state' => 'pending', 'kind' => 'replacement', 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 3600), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 7200)));
    $expiredReplay = $proposalOutcome->invoke(null, array('state' => 'pending', 'kind' => 'reschedule', 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() - 60), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 7200)));
    $failedReplay = $proposalOutcome->invoke(null, array('state' => 'failed', 'kind' => 'reschedule', 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 3600), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 7200)));
    $supersededReplay = $proposalOutcome->invoke(null, array('state' => 'superseded', 'kind' => 'reschedule', 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 3600), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 7200)));
    $acceptedReplay = $proposalOutcome->invoke(null, array('state' => 'accepted', 'kind' => 'replacement', 'starts_at_utc' => gmdate('Y-m-d H:i:s', time() + 3600), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 7200)));
    $fail('teacher proposal replay notices distinguish live, expired, failed, superseded and accepted states', $liveReplay[1] === false && str_contains($liveReplay[0], 'درخواست جلسهٔ جبرانی ثبت شد') && str_contains($liveReplay[0], 'پرتال هنرجو نمایش داده می‌شود') && $expiredReplay[1] === true && str_contains($expiredReplay[0], 'مهلت پاسخ') && str_contains($expiredReplay[0], 'نمایش داده نمی‌شود') && $failedReplay[1] === true && str_contains($failedReplay[0], 'دیگر در انتظار پاسخ هنرجو نیست') && $supersededReplay[1] === true && str_contains($supersededReplay[0], 'دیگر در انتظار پاسخ هنرجو نیست') && $acceptedReplay[1] === true && str_contains($acceptedReplay[0], 'پیش‌تر پذیرفته شده') && !str_contains($acceptedReplay[0], 'نمایش داده می‌شود'));

    echo "Lesson reschedule service unit passed\n";
}
