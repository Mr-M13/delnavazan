<?php
/** Retained Teacher rejection reschedule notification retry, idempotency and retirement. */
namespace Delnavazan\Platform\Core\Application {
    final class PortalNotificationRecorder {
        public static array $calls=array();
        public static function teacher(int $id,string $event,string $kind,int $source,array $variables=array(),?string $link=null):?int {
            self::$calls[]=compact('id','event','kind','source','variables','link');
            return 1;
        }
    }
}
namespace {
    define('ABSPATH', dirname(__DIR__, 2) . '/');
    function wp_date(string $format, ?int $timestamp = null, ?DateTimeZone $timezone = null): string { return (new DateTimeImmutable('@' . ($timestamp ?? time())))->setTimezone($timezone ?? new DateTimeZone('UTC'))->format($format); }
    function wp_mail(...$args): bool { return false; }
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Support/BrandIdentity.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Support/CalendarPreference.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/LessonRescheduleStore.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/Notifications/NotificationCatalogue.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/Notifications/PhoneNumberNormalizer.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/Notifications/LessonRescheduleNotificationService.php';

    use Delnavazan\Platform\Core\Application\LessonRescheduleStore;
    use Delnavazan\Platform\Core\Support\CalendarPreference;
    use Delnavazan\Platform\Integrations\Notifications\LessonRescheduleNotificationService;

    final class NotificationStore implements LessonRescheduleStore {
        public array $proposalKinds = array();
        public array $replacementFactsData = array('replacement_lesson_id'=>null,'replacement_allowance'=>2,'replacement_used'=>0,'attendance_case_id'=>null,'attendance_state'=>null,'attendance_reason'=>null,'attendance_schedule_version_id'=>null,'delivery_outcome'=>null,'replacement_proposal_state'=>null);
        public array $notifications = array();
        public object $proposal;
        public function begin():void {}
        public function commit():void {}
        public function rollback():void {}
        public function proposalByUid(string $uid, bool $lock = false):?object { return $this->proposal; }
        public function proposalByCommandDigest(string $digest):?object { return null; }
        public function proposalByDecisionDigest(string $digest):?object { return null; }
        public function proposal(int $id, bool $lock = false):?object { return $this->proposal; }
        public function pendingForStudent(int $studentId):array { return array(); }
        public function pendingForLesson(int $lessonId, bool $lock = false):?object { return null; }
        public function proposalRejectionCount(int $lessonId):int { return 0; }
        public function proposalKind(int $proposalId):string { return $this->proposalKinds[(int) $proposalId] ?? 'reschedule'; }
        public function replacementFacts(int $lessonId,int $termId):array { return $this->replacementFactsData; }
        public function lessonContext(int $lessonId):?object { return null; }
        public function lessonContextByUid(string $lessonUid):?object { return null; }
        public function lessonIdentity(int $lessonId):?object { return null; }
        public function versionIdByUid(string $uid):int { return 0; }
        public function bookingClassByUid(string $uid):?object { return null; }
        public function insertProposal(array $data):int { return 0; }
        public function updateProposal(int $id, int $expectedVersion, array $data):int { return 1; }
        public function insertEvent(array $data):int { return 0; }
        public function eventsFor(int $proposalId):array { return array(); }
        public function insertNotification(array $data):int { return 0; }
        public function pendingNotifications(int $limit = 20):array { return array_values(array_filter($this->notifications, static fn($row) => in_array($row->state, array('queued', 'retry'), true))); }
        public function notification(int $id, bool $lock = false):?object { return $this->notifications[$id - 1] ?? null; }
        public function updateNotification(int $id, array $data):int { $this->notifications[$id - 1] = (object) array_merge((array) $this->notifications[$id - 1], $data); return 1; }
        public function insertCalendarJob(array $data):int { return 0; }
        public function pendingCalendarJobs(int $limit = 10):array { return array(); }
        public function calendarJob(int $id, bool $lock = false):?object { return null; }
        public function updateCalendarJob(int $id, array $data):int { return 0; }
        public function ensureAndLockStudentRoot(int $studentId, string $now, int $actor):void {}
        public function studentConflict(int $studentId, string $startsAtUtc, string $endsAtUtc, int $excludeLessonId):array { return array(); }
        public function duplicate(Throwable $e):?string { return null; }
    }

    $fail = static function (string $name, bool $ok): void { if (!$ok) { throw new RuntimeException('Lesson reschedule notification unit failed: ' . $name); } };
    $fail('only an explicit Persian preference selects the Jalali calendar', CalendarPreference::resolve('persian') === 'persian' && CalendarPreference::resolve('auto') === 'gregorian' && CalendarPreference::resolve('') === 'gregorian' && CalendarPreference::resolve('fa_IR') === 'gregorian' && CalendarPreference::resolve('gregorian') === 'gregorian');

    // Email retry/backoff/idempotency for the retained Teacher rejection notice.
    $store = new NotificationStore();
    $store->proposal = (object) array('id' => 1, 'uid' => 'PROPOSAL-1', 'student_id' => 9, 'teacher_id' => 5, 'schedule_timezone' => 'Asia/Tehran', 'proposed_starts_at_utc' => '2026-11-05 15:00:00');
    $store->notifications = array(
        (object) array('id' => 1, 'proposal_id' => 1, 'event_type' => 'rejected', 'audience' => 'teacher', 'channel' => 'email', 'state' => 'queued', 'attempt_count' => 0),
        (object) array('id' => 2, 'proposal_id' => 1, 'event_type' => 'rejected', 'audience' => 'teacher', 'channel' => 'email', 'state' => 'queued', 'attempt_count' => 0),
    );
    $sent = array();
    $transport = static function (string $email, string $subject, string $body) use (&$sent): bool {
        $sent[] = array($email, $subject, $body);
        return count($sent) !== 2; // second delivery fails once
    };
    $recipient = static fn(object $proposal, string $audience): array => array('email' => 'teacher@example.invalid', 'name' => 'Teacher');
    $service = new LessonRescheduleNotificationService($store, $transport, $recipient, static fn(): int => time());
    $first = $service->dispatchPending(10);
    $fail('one Teacher rejection notice is sent and one retries', $first['sent'] === 1 && $first['failed'] === 1);
    $fail('sent notification is terminal', $store->notifications[0]->state === 'sent' && $store->notifications[0]->sent_at !== null);
    $fail('failed notification is retryable with backoff', $store->notifications[1]->state === 'retry' && $store->notifications[1]->attempt_count === 1 && $store->notifications[1]->next_attempt_at !== null);
    $second = $service->dispatchPending(10);
    $fail('the retry converges without resending the sent row', $second['sent'] === 1 && $store->notifications[1]->state === 'sent' && count($sent) === 3);
    $fail('Teacher rejection body states the current time is unchanged', str_contains($sent[0][2], 'پیشنهاد تغییر زمان کلاس رد شد') && str_contains($sent[0][2], 'بدون تغییر'));
    $inbox=\Delnavazan\Platform\Core\Application\PortalNotificationRecorder::$calls;
    $fail('every Teacher rejection records a Teacher portal inbox entry with the retained event key', count($inbox) >= 2 && $inbox[0]['id'] === 5 && $inbox[0]['event'] === 'reschedule.change.rejected.teacher' && $inbox[0]['kind'] === 'lesson_reschedule' && array_key_exists('link', $inbox[0]));
    $fail('notification follows the Gregorian default when no calendar is stored', $inbox[0]['variables']['when'] === '2026-11-05 18:30' && $inbox[0]['variables']['timezone'] === 'Asia/Tehran');
    $third = $service->dispatchPending(10);
    $fail('no notification is emitted twice after convergence', $third['sent'] === 0 && count($sent) === 3);

    // Replacement wording is distinct from a change and remains idempotent.
    $replacementStore = new NotificationStore();
    $replacementStore->proposal = (object) array('id' => 9, 'uid' => 'PROPOSAL-R', 'student_id' => 9, 'teacher_id' => 5, 'schedule_timezone' => 'Asia/Tehran', 'proposed_starts_at_utc' => '2026-11-05 15:00:00');
    $replacementStore->proposalKinds[9] = 'replacement';
    $replacementStore->notifications = array(
        (object) array('id' => 1, 'proposal_id' => 9, 'event_type' => 'rejected', 'audience' => 'teacher', 'channel' => 'email', 'state' => 'queued', 'attempt_count' => 0),
    );
    $replacementSent = array();
    $replacementService = new LessonRescheduleNotificationService(
        $replacementStore,
        static function (string $email, string $subject, string $body) use (&$replacementSent): bool { $replacementSent[] = array($email, $subject, $body); return true; },
        static fn(object $proposal, string $audience): array => array('email' => 'teacher@example.invalid', 'name' => 'Teacher'),
        static fn(): int => time()
    );
    $replacementResult = $replacementService->dispatchPending(10);
    $fail('replacement rejection notice is sent once', $replacementResult['sent'] === 1 && count($replacementSent) === 1);
    $fail('replacement rejection names the replacement lifecycle', str_contains($replacementSent[0][1], 'جلسهٔ جبرانی') && str_contains($replacementSent[0][2], 'جلسهٔ جبرانی') && !str_contains($replacementSent[0][2], 'تغییر زمان کلاس'));
    $replacementService->dispatchPending(10);
    $fail('replacement rejection notice is never emitted twice', count($replacementSent) === 1);

    // Legacy queued rows for every removed reschedule state/audience are closed as retired.
    $retiredStore = new NotificationStore();
    $retiredStore->proposal = (object) array('id' => 20, 'uid' => 'PROPOSAL-RETIRED', 'student_id' => 9, 'teacher_id' => 5, 'schedule_timezone' => 'Asia/Tehran', 'proposed_starts_at_utc' => '2026-11-05 15:00:00');
    $retiredStore->notifications = array(
        (object) array('id' => 1, 'proposal_id' => 20, 'event_type' => 'proposed', 'audience' => 'student', 'channel' => 'email', 'state' => 'queued', 'attempt_count' => 0),
        (object) array('id' => 2, 'proposal_id' => 20, 'event_type' => 'proposed', 'audience' => 'teacher', 'channel' => 'email', 'state' => 'queued', 'attempt_count' => 0),
        (object) array('id' => 3, 'proposal_id' => 20, 'event_type' => 'rejected', 'audience' => 'student', 'channel' => 'email', 'state' => 'queued', 'attempt_count' => 0),
        (object) array('id' => 4, 'proposal_id' => 20, 'event_type' => 'rejected', 'audience' => 'admin', 'channel' => 'email', 'state' => 'queued', 'attempt_count' => 0),
        (object) array('id' => 5, 'proposal_id' => 20, 'event_type' => 'proposed', 'audience' => 'student', 'channel' => 'whatsapp', 'state' => 'queued', 'attempt_count' => 0),
    );
    $retiredTransportCalls = 0;
    $retiredService = new LessonRescheduleNotificationService(
        $retiredStore,
        static function () use (&$retiredTransportCalls): bool { $retiredTransportCalls++; return true; },
        static fn(object $proposal, string $audience): array => array('email' => 'teacher@example.invalid', 'name' => 'Teacher'),
        static fn(): int => time(),
        static fn(int $teacherId, string $eventKey): bool => false,
        static function () use (&$retiredTransportCalls): array { $retiredTransportCalls++; return array('acknowledged' => true); },
        static fn(string $eventKey): bool => true
    );
    $retiredResult = $retiredService->dispatchPending(10);
    $fail('every retired reschedule notification row is cancelled without transport', $retiredResult['sent'] === 0 && $retiredTransportCalls === 0 && $retiredResult['skipped'] === 5);
    foreach ($retiredStore->notifications as $row) {
        $fail('retired notification row carries event_retired', $row->state === 'cancelled' && $row->last_error_code === 'event_retired');
    }

    // Recipient timezone/calendar wins over the Teacher's schedule timezone.
    $timezoneStore = new NotificationStore();
    $timezoneStore->proposal = (object) array('id' => 10, 'uid' => 'PROPOSAL-TZ', 'student_id' => 9, 'teacher_id' => 5, 'schedule_timezone' => 'Asia/Tehran', 'proposed_starts_at_utc' => '2026-11-05 15:00:00');
    $timezoneStore->notifications = array(
        (object) array('id' => 1, 'proposal_id' => 10, 'event_type' => 'rejected', 'audience' => 'teacher', 'channel' => 'email', 'state' => 'queued', 'attempt_count' => 0),
    );
    $timezoneSent = array();
    $timezoneService = new LessonRescheduleNotificationService(
        $timezoneStore,
        static function (string $email, string $subject, string $body) use (&$timezoneSent): bool { $timezoneSent[] = array($email, $subject, $body); return true; },
        static fn(object $proposal, string $audience): array => array('email' => 'teacher@example.invalid', 'name' => 'Teacher', 'timezone' => 'America/New_York', 'calendar' => 'gregorian'),
        static fn(): int => time()
    );
    $timezoneService->dispatchPending(10);
    $timezoneInbox = end(\Delnavazan\Platform\Core\Application\PortalNotificationRecorder::$calls);
    $fail('recipient Gregorian/timezone presentation is used in the notification', $timezoneInbox['variables']['when'] === '2026-11-05 10:00' && $timezoneInbox['variables']['timezone'] === 'America/New_York');

    $persianStore = new NotificationStore();
    $persianStore->proposal = (object) array('id' => 11, 'uid' => 'PROPOSAL-PTZ', 'student_id' => 9, 'teacher_id' => 5, 'schedule_timezone' => 'UTC', 'proposed_starts_at_utc' => '2026-11-05 15:00:00');
    $persianStore->notifications = array(
        (object) array('id' => 1, 'proposal_id' => 11, 'event_type' => 'rejected', 'audience' => 'teacher', 'channel' => 'email', 'state' => 'queued', 'attempt_count' => 0),
    );
    $persianSent = array();
    $persianService = new LessonRescheduleNotificationService(
        $persianStore,
        static function (string $email, string $subject, string $body) use (&$persianSent): bool { $persianSent[] = array($email, $subject, $body); return true; },
        static fn(object $proposal, string $audience): array => array('email' => 'teacher@example.invalid', 'name' => 'Teacher', 'timezone' => 'Asia/Tehran', 'calendar' => 'persian'),
        static fn(): int => time()
    );
    $persianService->dispatchPending(10);
    $persianInbox = end(\Delnavazan\Platform\Core\Application\PortalNotificationRecorder::$calls);
    $fail('recipient Jalali/Tehran presentation is used in the notification', str_contains($persianInbox['variables']['when'], 'آبان') && $persianInbox['variables']['timezone'] === 'Asia/Tehran');

    // A Teacher rejection row on the SMS channel is independent of the email row.
    $smsStore = new NotificationStore();
    $smsStore->proposal = (object) array('id' => 14, 'uid' => 'PROPOSAL-SMS', 'student_id' => 9, 'teacher_id' => 5, 'schedule_timezone' => 'Asia/Tehran', 'proposed_starts_at_utc' => '2026-11-05 15:00:00');
    $smsStore->notifications = array(
        (object) array('id' => 1, 'proposal_id' => 14, 'event_type' => 'rejected', 'audience' => 'teacher', 'channel' => 'sms', 'state' => 'queued', 'attempt_count' => 0),
    );
    $smsSent = array();
    $smsService = new LessonRescheduleNotificationService(
        $smsStore,
        static function (): bool { throw new RuntimeException('email transport must not run for an SMS row'); },
        static fn(object $proposal, string $audience): array => array('name' => 'Teacher', 'email' => 'teacher@example.invalid', 'phone' => '09123456789', 'country' => 'IR', 'timezone' => 'Asia/Tehran', 'calendar' => 'persian'),
        static fn(): int => time(),
        static fn(int $teacherId, string $eventKey): bool => false,
        static function (string $to, int $notificationId, string $eventKey, array $parameters) use (&$smsSent): array {
            $smsSent[] = array('to' => $to, 'notification_id' => $notificationId, 'event_key' => $eventKey, 'parameters' => $parameters);
            return array('acknowledged' => true);
        },
        static fn(string $eventKey): bool => true
    );
    $smsResult = $smsService->dispatchPending(10);
    $fail('Teacher SMS rejection is sent once', $smsResult['sent'] === 1 && count($smsSent) === 1);
    $fail('Teacher SMS rejection uses the normalized number and rejected event key', $smsSent[0]['to'] === '+989123456789' && $smsSent[0]['event_key'] === 'reschedule.change.rejected.teacher');
    $fail('Teacher SMS rejection carries the catalogue variables', isset($smsSent[0]['parameters']['teacher'], $smsSent[0]['parameters']['when'], $smsSent[0]['parameters']['timezone'], $smsSent[0]['parameters']['teacher_portal_url']));
    $fail('Teacher SMS rejection is terminal after one hand-off', $smsStore->notifications[0]->state === 'sent');
    $smsService->dispatchPending(10);
    $fail('Teacher SMS rejection is never emitted twice', count($smsSent) === 1);

    // An active suppression or disabled channel blocks the Teacher SMS and leaves it retryable.
    $suppressedStore = new NotificationStore();
    $suppressedStore->proposal = (object) array('id' => 15, 'uid' => 'PROPOSAL-SMS-S', 'student_id' => 9, 'teacher_id' => 5, 'schedule_timezone' => 'Asia/Tehran', 'proposed_starts_at_utc' => '2026-11-05 15:00:00');
    $suppressedStore->notifications = array(
        (object) array('id' => 1, 'proposal_id' => 15, 'event_type' => 'rejected', 'audience' => 'teacher', 'channel' => 'sms', 'state' => 'queued', 'attempt_count' => 0),
    );
    $suppressedSent = 0;
    $suppressedService = new LessonRescheduleNotificationService(
        $suppressedStore,
        static fn(): bool => true,
        static fn(object $proposal, string $audience): array => array('name' => 'Teacher', 'email' => 'teacher@example.invalid', 'phone' => '09123456789', 'country' => 'IR'),
        static fn(): int => time(),
        static fn(int $teacherId, string $eventKey): bool => true,
        static function () use (&$suppressedSent): array { $suppressedSent++; return array('acknowledged' => true); },
        static fn(string $eventKey): bool => true
    );
    $suppressedService->dispatchPending(10);
    $fail('an active suppression blocks the Teacher SMS rejection', $suppressedSent === 0 && $suppressedStore->notifications[0]->state === 'retry');

    $disabledStore = new NotificationStore();
    $disabledStore->proposal = (object) array('id' => 16, 'uid' => 'PROPOSAL-SMS-D', 'student_id' => 9, 'teacher_id' => 5, 'schedule_timezone' => 'Asia/Tehran', 'proposed_starts_at_utc' => '2026-11-05 15:00:00');
    $disabledStore->notifications = array(
        (object) array('id' => 1, 'proposal_id' => 16, 'event_type' => 'rejected', 'audience' => 'teacher', 'channel' => 'sms', 'state' => 'queued', 'attempt_count' => 0),
    );
    $disabledSent = 0;
    $disabledService = new LessonRescheduleNotificationService(
        $disabledStore,
        static fn(): bool => true,
        static fn(object $proposal, string $audience): array => array('name' => 'Teacher', 'email' => 'teacher@example.invalid', 'phone' => '09123456789', 'country' => 'IR'),
        static fn(): int => time(),
        static fn(int $teacherId, string $eventKey): bool => false,
        static function () use (&$disabledSent): array { $disabledSent++; return array('acknowledged' => true); },
        static fn(string $eventKey): bool => false
    );
    $disabledService->dispatchPending(10);
    $fail('a disabled SMS channel blocks the Teacher SMS rejection', $disabledSent === 0 && $disabledStore->notifications[0]->state === 'retry');

    $invalidStore = new NotificationStore();
    $invalidStore->proposal = (object) array('id' => 17, 'uid' => 'PROPOSAL-SMS-114', 'student_id' => 9, 'teacher_id' => 5, 'schedule_timezone' => 'Asia/Tehran', 'proposed_starts_at_utc' => '2026-11-05 15:00:00');
    $invalidStore->notifications = array(
        (object) array('id' => 1, 'proposal_id' => 17, 'event_type' => 'rejected', 'audience' => 'teacher', 'channel' => 'sms', 'state' => 'queued', 'attempt_count' => 0),
    );
    $invalidCalls = 0;
    $invalidService = new LessonRescheduleNotificationService(
        $invalidStore,
        static fn(): bool => true,
        static fn(object $proposal, string $audience): array => array('name' => 'Teacher', 'email' => 'teacher@example.invalid', 'phone' => '09123456789', 'country' => 'IR'),
        static fn(): int => time(),
        static fn(int $teacherId, string $eventKey): bool => false,
        static function () use (&$invalidCalls): array { $invalidCalls++; return array('acknowledged' => false, 'permanent_failure' => 'parameter_validation', 'provider_code' => 114, 'reason' => 'provider_parameter_validation'); },
        static fn(string $eventKey): bool => true
    );
    $invalidService->dispatchPending(10);
    $fail('provider error 114 fails the reschedule SMS terminal without retry', $invalidCalls === 1 && $invalidStore->notifications[0]->state === 'failed' && $invalidStore->notifications[0]->next_attempt_at === null && $invalidStore->notifications[0]->last_error_code === 'provider_parameter_validation_114');
    $invalidService->dispatchPending(10);
    $fail('a terminal 114 reschedule SMS is never re-sent unchanged', $invalidCalls === 1);

    echo "Lesson reschedule notification unit passed\n";
}
