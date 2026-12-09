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
    function wp_schedule_single_event(...$args): void {}
    function wp_next_scheduled(...$args) { return false; }

    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/Notifications/NotificationCatalogue.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/Notifications/PhoneNumberNormalizer.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/Finance/Pricing/PricingMoney.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/OperationalNotificationReceipt.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Core/Application/RenewalAutomationNotificationService.php';
    require_once dirname(__DIR__, 2) . '/platform/src/Integrations/RenewalAutomationWorker.php';

    use Delnavazan\Platform\Core\Application\RenewalAutomationNotificationService;
    use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
    use Delnavazan\Platform\Integrations\RenewalAutomationWorker;

    $fail = static function (string $name, bool $ok): void { if (!$ok) throw new RuntimeException('Renewal-automation notification unit failed: ' . $name); };

    foreach (array('renewal.automatic_charged.student','renewal.automatic_failed.student','renewal.automatic_upcoming.student') as $key) {
        $fail($key . ' is retired', NotificationCatalogue::get($key) === null);
    }
    foreach (array(
        'renewal.guarantee_deadline_approaching.student'=>array('name','course','due_date','amount','portal_url'),
        'renewal.manual_payment_required.student'=>array('name','course','amount','due_date','portal_url'),
        'renewal.term_lapsed.student'=>array('name','course','portal_url'),
    ) as $key=>$vars) {
        $event=NotificationCatalogue::get($key);
        $fail($key . ' remains declared', is_array($event));
        $fail($key . ' keeps its variables', $event['variables'] === $vars);
        foreach (array('email','website','whatsapp') as $channel) {
            $fail($key . '/' . $channel . ' keeps copy', is_array(NotificationCatalogue::exactCopy($key,$channel,'fa-IR')));
        }
    }

    $fail('automatic charged has no event producer', RenewalAutomationNotificationService::eventFor('confirm') === null);
    $fail('automatic failed has no event producer', RenewalAutomationNotificationService::eventFor('record_failure') === null);
    $fail('term lapse still produces', RenewalAutomationNotificationService::eventFor('lapse') === 'renewal.term_lapsed.student');
    $fail('only two clock-driven notices remain', array_keys(RenewalAutomationWorker::clockDrivenEvents()) === array('renewal.guarantee_deadline_approaching.student','renewal.manual_payment_required.student'));

    $state = new \stdClass(); $state->portal=array(); $state->emails=array(); $state->whatsapp=array();
    $row = array(
        'student_id'=>7,'student_name'=>'باران','course_name'=>'تار','state'=>'payment_required','collection_mode'=>'manual',
        'amount_minor'=>2500000,'currency'=>'IRR','guarantee_deadline_at'=>'2026-12-05 15:00:00',
        'student_email'=>'student@example.invalid','student_phone'=>'09123456789','student_whatsapp'=>'09123456789',
        'student_country_code'=>'IR','student_portal_url'=>'https://example.invalid/student-portal/',
    );
    $transport = static function(string $email,string $subject,string $body,string $audience='') use($state):bool { $state->emails[]=array('email'=>$email,'subject'=>$subject,'body'=>$body); return true; };
    $record = static function(int $recipient,string $eventKey,string $kind,int $source,array $vars,?string $link) use($state):?int {
        $k=$eventKey.':'.$source; if(isset($state->portal[$k]))return $state->portal[$k];
        $id=count($state->portal)+1; $state->portal[$k]=$id; return $id;
    };
    $seen = static fn(string $eventKey,int $source,string $audience):bool => isset($state->portal[$eventKey.':'.$source]);
    $wa = static function(string $to,int $id,string $eventKey,array $parameters) use($state):array { $state->whatsapp[]=array('to'=>$to,'event_key'=>$eventKey); return array('acknowledged'=>true,'permanent_failure'=>null); };
    $service = new RenewalAutomationNotificationService($transport, static fn(string $e,int $id):array => $row, $record, $seen, $wa, static fn(string $e):bool => true, static fn():bool => true);
    $first=$service->dispatch('renewal.manual_payment_required.student',12);
    $second=$service->dispatch('renewal.manual_payment_required.student',12);
    $fail('manual renewal notice is produced once', $first['produced'] === true && count($state->emails) === 1 && count($state->whatsapp) === 1);
    $fail('manual renewal notice is idempotent', $second['produced'] === false && count($state->emails) === 1);

    $worker=(string)file_get_contents(dirname(__DIR__,2).'/platform/src/Integrations/RenewalAutomationWorker.php');
    $fail('the worker no longer scans automatic upcoming', !str_contains($worker,'RENEWAL_AUTOMATIC_UPCOMING_EVENT') && !str_contains($worker,'automatic_charge_at'));

    echo "Renewal-automation notification unit passed\n";
}
