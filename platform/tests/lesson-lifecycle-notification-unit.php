<?php
namespace Delnavazan\Platform\Core\Application {
    final class NotificationSuppressionGuard { public function suppressed(string $audience,int $recipientId,string $eventKey):bool{return false;} }
}
namespace {
    define('ABSPATH', dirname(__DIR__, 2) . '/');
    function wp_date(string $format, ?int $timestamp = null, ?DateTimeZone $timezone = null): string { return (new DateTimeImmutable('@' . ($timestamp ?? time())))->setTimezone($timezone ?? new DateTimeZone('UTC'))->format($format); }
    function wp_mail(...$args): bool { return false; }
    function home_url(string $path = ''): string { return 'https://example.invalid' . $path; }
    function add_action(...$args): void {}
    function do_action(...$args): void {}
    function wp_schedule_single_event(...$args): void { $GLOBALS['dzn_scheduled_events'][] = $args; }
    function wp_next_scheduled(...$args) { return false; }

    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/Notifications/NotificationCatalogue.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/Notifications/PhoneNumberNormalizer.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/SmsProviderRoutingPolicy.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/OperationalNotificationReceipt.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/LessonLifecycleNotificationService.php';

    use Delnavazan\Platform\Core\Application\LessonLifecycleNotificationService;
    use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;

    $GLOBALS['dzn_scheduled_events'] = array();
    $fail = static function (string $name, bool $ok): void { if (!$ok) throw new RuntimeException('Lesson lifecycle notification unit failed: ' . $name); };

    /* Retired lesson events must be absent; student reminder and cancellation remain. */
    foreach (array('lesson.access.student','lesson.access.teacher','lesson.reminder.teacher','attendance.missed_class_claim.teacher','post_intro.activated.teacher') as $key) {
        $fail($key . ' is retired', NotificationCatalogue::get($key) === null);
    }
    foreach (array('lesson.reminder.student','lesson.cancelled.student','lesson.cancelled.teacher') as $key) {
        $event = NotificationCatalogue::get($key);
        $fail($key . ' is declared', is_array($event));
        $fail($key . ' keeps its copy', is_array(NotificationCatalogue::exactCopy($key, 'email', 'fa-IR')));
    }

    $row = array(
        'teacher_id'=>42,'student_id'=>7,'lifecycle_state'=>'authorised','email'=>'teacher@example.invalid','phone'=>'09123456789',
        'teacher_whatsapp'=>'','country_code'=>'IR','teacher_name'=>'استاد ندا','student_name'=>'باران','course_name'=>'تار',
        'starts_at_utc'=>'2026-11-05 15:00:00','teacher_timezone'=>'Asia/Tehran','schedule_timezone'=>'Asia/Tehran',
        'teacher_portal_url'=>'https://example.invalid/teacher-portal/','student_email'=>'student@example.invalid',
        'student_phone'=>'09123456789','student_whatsapp'=>'09123456789','student_country_code'=>'IR',
        'student_timezone'=>'Asia/Tehran','student_portal_url'=>'https://example.invalid/student-portal/',
    );
    $make = static function (array $r) : array {
        $state = new \stdClass(); $state->recorded=array(); $state->sent=array(); $state->sms=array(); $state->whatsapp=array(); $state->portal=array();
        $seen = static fn(string $e,int $id,string $a='teacher'):bool => isset($state->portal[$e.':'.$id.':'.$a]);
        $record = static function (int $recipient,string $e,string $kind,int $source,array $vars,?string $link,string $a='teacher') use ($state):?int {
            $k=$e.':'.$source.':'.$a; if(isset($state->portal[$k]))return $state->portal[$k];
            $id=count($state->portal)+1; $state->portal[$k]=$id;
            $state->recorded[]=array('recipient_id'=>$recipient,'audience'=>$a,'event_key'=>$e,'source_id'=>$source,'variables'=>$vars);
            return $id;
        };
        $transport = static function (string $email,string $subject,string $body,string $audience='') use ($state):bool { $state->sent[]=array('email'=>$email,'subject'=>$subject,'body'=>$body,'audience'=>$audience); return true; };
        $sms = static function (string $provider,string $to,int $id,string $body) use ($state):array { $state->sms[]=array('provider'=>$provider,'to'=>$to,'notificationId'=>$id,'body'=>$body); return array('acknowledged'=>true,'permanent_failure'=>null); };
        $wa = static function (string $to,int $id,string $e,array $params) use ($state):array { $state->whatsapp[]=array('to'=>$to,'notificationId'=>$id,'event_key'=>$e,'parameters'=>$params); return array('acknowledged'=>true,'permanent_failure'=>null); };
        $service = new LessonLifecycleNotificationService($transport, static fn(int $id):array => $r, $record, $seen, $sms, static fn(string $e):bool => true, static fn(string $p):bool => true, $wa, static fn(string $e):bool => true, static fn():bool => true);
        return array($service,$state);
    };

    [$service,$state] = $make($row);
    $first = $service->notifyStudentReminder(101);
    $second = $service->notifyStudentReminder(101);
    $fail('student reminder sends once', $first['produced'] === true && count($state->recorded) === 1 && count($state->sent) === 1);
    $fail('student reminder is idempotent', $second['produced'] === false && count($state->recorded) === 1);
    $fail('student reminder uses email, SMS and WhatsApp', count($state->sent) === 1 && count($state->sms) === 1 && count($state->whatsapp) === 1);

    [$service,$state] = $make(array_merge($row,array('lifecycle_state'=>'cancelled')));
    $service->notifyStudentCancelled(101);
    $service->notifyStudentCancelled(101);
    $fail('student cancellation sends once', count($state->recorded) === 1 && count($state->sent) === 1 && count($state->whatsapp) === 1);

    $before = count($GLOBALS['dzn_scheduled_events']);
    LessonLifecycleNotificationService::onScheduleCommand('schedule_initial', 902);
    $fail('scheduling no longer queues access-ready notices', count($GLOBALS['dzn_scheduled_events']) === $before);

    $worker = (string) file_get_contents(dirname(__DIR__, 2) . '/platform/src/Integrations/LessonReminderWorker.php');
    $fail('the reminder worker no longer sends a teacher reminder', !str_contains($worker, 'notifyReminder(') && str_contains($worker, 'notifyStudentReminder('));

    echo "Lesson lifecycle notification unit passed\n";
}
