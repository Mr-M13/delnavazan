<?php
namespace Delnavazan\Platform\Integrations\Notifications {
    /** WordPress-free copy stub: only the SMS channel is exercised here. */
    final class NotificationCopyResolver {
        public static function message(string $eventKey, string $channel, string $locale, array $variables, array $fallback): array {
            if ($channel !== 'sms') return $fallback;
            $bodies = array(
                'booking.new.teacher' => 'Delnavazan: new booking {{course}} with {{student}} at {{when}}. Portal: {{teacher_portal_url}}',
            );
            $body = $bodies[$eventKey] ?? '';
            foreach ($variables as $code => $value) $body = str_replace('{{' . $code . '}}', (string) $value, $body);
            return array('subject' => '', 'body' => $body);
        }
    }
}

namespace {
    $GLOBALS['wpdb'] = (object) array('prefix' => 'wp_');
    $root = dirname(__DIR__);
    require_once $root . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
    require_once $root . '/src/Integrations/Notifications/NotificationCatalogue.php';
    require_once $root . '/src/Integrations/Notifications/PhoneNumberNormalizer.php';
    require_once $root . '/src/Integrations/Notifications/MetaWhatsAppConfiguration.php';
    require_once $root . '/src/Core/Application/SmsProviderRoutingPolicy.php';
    require_once $root . '/src/Integrations/BookingNotificationMobileDispatcher.php';

    use Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher;
    use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppConfiguration;

    final class DznBookingMobileSettings {
        public function __construct(private array $values) {}
        public function value(string $provider, string $field): string { return (string) ($this->values[$provider][$field] ?? ''); }
    }

    $settings = new DznBookingMobileSettings(array(
        'sms' => array('api_key' => 'test-key', 'messaging_profile_id' => 'profile-1', 'sender_id' => '+15550000001', 'webhook_public_key' => 'public-key'),
        'whatsapp' => array('app_id' => '1234567890', 'business_account_id' => '1421107699354690', 'phone_number_id' => '1098765432', 'graph_api_version' => 'v23.0', 'access_token' => 'meta-token', 'app_secret' => 'meta-secret', 'verify_token' => 'meta-verify'),
        'sms_ir' => array('api_key' => 'sms-ir-test-key', 'sender_id' => '3000xxxx', 'endpoint' => 'https://sms-ir.example.test/send'),
    ));
    $configuration = new MetaWhatsAppConfiguration($settings);
    $assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

    $student = (object) array('id' => 81, 'student_id' => 7, 'student_whatsapp' => '09123456789', 'student_mobile' => '09123456789', 'teacher_id' => 9, 'teacher_whatsapp' => '', 'teacher_phone' => '+61412345678');
    $confirmedVariables = array('name' => 'باران', 'teacher' => 'استاد ندا', 'course' => 'تار', 'when' => 'شنبه ۱۰ آبان، ۱۷:۰۰', 'join_url' => 'https://meet.example/abc', 'portal_url' => 'https://delnavazan.com/student-portal/');
    $cancelledVariables = array('name' => 'باران', 'course' => 'تار', 'teacher' => 'استاد ندا', 'when' => 'شنبه ۱۰ آبان، ۱۷:۰۰', 'portal_url' => 'https://delnavazan.com/student-portal/');
    $teacherVariables = array('teacher' => 'استاد ندا', 'course' => 'تار', 'student' => 'باران', 'when' => 'شنبه ۱۰ آبان، ۱۷:۰۰', 'teacher_portal_url' => 'https://delnavazan.com/teacher-portal/', 'response_window' => '۲۴ ساعت', 'response_deadline' => 'یکشنبه ۱۱ آبان، ۱۷:۰۰');

    $policy = static fn(string $eventKey, string $channel): bool => $channel === 'whatsapp';
    $notSuppressed = static fn(string $audience, int $id, string $eventKey): bool => false;
    $noSms = static function () use ($assert): array { throw new RuntimeException('SMS must not be attempted'); };

    // 1. Student confirmation goes to the WhatsApp number in E.164 with the registry contract.
    $sent = array();
    $wa = static function (string $to, int $notificationId, string $eventKey, array $parameters) use (&$sent): array {
        $sent[] = compact('to', 'notificationId', 'eventKey', 'parameters');
        return array('acknowledged' => true, 'permanent_failure' => null, 'channel' => 'whatsapp');
    };
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $policy, $notSuppressed, $wa, $noSms);
    $result = $dispatcher->dispatch($student, 'booking.confirmed.student', $confirmedVariables);
    $assert(($result['state'] ?? '') === 'accepted' && isset($result['channels']['whatsapp']), 'confirmed event must hand off to WhatsApp');
    $assert(count($sent) === 1 && $sent[0]['to'] === '+989123456789', 'student WhatsApp number must be normalised to E.164');
    $assert($sent[0]['notificationId'] === 81 && $sent[0]['eventKey'] === 'booking.confirmed.student', 'booking notification identity must be preserved');
    foreach (array('name', 'teacher', 'course', 'when') as $code) $assert(isset($sent[0]['parameters'][$code]), 'confirmed parameters must include ' . $code);

    // 2. Teacher new-booking is SMS-only; WhatsApp has no producer for this event.
    $sent = array();
    $student->teacher_whatsapp = '+61455555555';
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $policy, $notSuppressed, $wa, $noSms);
    $result = $dispatcher->dispatch($student, 'booking.new.teacher', $teacherVariables);
    $assert(($result['state'] ?? '') === 'skipped' && count($sent) === 0, 'teacher WhatsApp must not be sent when no producer exists');

    $teacherSms = array();
    $teacherSmsAccepted = static function (string $to, int $notificationId, string $body) use (&$teacherSms): array { $teacherSms[] = compact('to', 'notificationId', 'body'); return array('acknowledged' => true, 'channel' => 'sms'); };
    $smsOnlyTeacher = static fn(string $eventKey, string $channel): bool => $channel === 'sms';
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $smsOnlyTeacher, $notSuppressed, $wa, $teacherSmsAccepted);
    $teacherResult = $dispatcher->dispatch($student, 'booking.new.teacher', $teacherVariables);
    $assert(($teacherResult['state'] ?? '') === 'accepted' && count($teacherSms) === 1, 'teacher new-booking must use SMS');
    $assert($teacherSms[0]['to'] === '+61412345678' && str_contains($teacherSms[0]['body'], 'Delnavazan'), 'teacher SMS must use the teacher phone and event copy');

    // 3. A failed student WhatsApp attempt never fans out to SMS.
    $sms = array();
    $waRejected = static fn(string $to, int $notificationId, string $eventKey, array $parameters): array => array('acknowledged' => false, 'permanent_failure' => 'send_refused', 'provider_attempted' => true);
    $smsAccepted = static function (string $to, int $notificationId, string $body) use (&$sms): array {
        $sms[] = compact('to', 'notificationId', 'body');
        return array('acknowledged' => true, 'permanent_failure' => null, 'channel' => 'sms');
    };
    $allChannels = static fn(string $eventKey, string $channel): bool => true;
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $allChannels, $notSuppressed, $waRejected, $smsAccepted);
    $result = $dispatcher->dispatch($student, 'booking.confirmed.student', $confirmedVariables);
    $assert(($result['state'] ?? '') === 'failed' && !isset($result['channels']['sms']), 'WhatsApp failure must not trigger a second SMS copy');
    $assert(count($sms) === 0, 'SMS sender must not be called after a failed WhatsApp attempt');

    // 4. Student notices are WhatsApp-only: an SMS-only policy cannot fall back.
    $sms = array();
    $smsOnly = static fn(string $eventKey, string $channel): bool => $channel === 'sms';
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $smsOnly, $notSuppressed, $wa, $smsAccepted);
    $result = $dispatcher->dispatch($student, 'booking.confirmed.student', $confirmedVariables);
    $assert(($result['state'] ?? '') === 'skipped' && count($sms) === 0, 'a student event must not fall back to SMS');

    // 5. An ambiguous WhatsApp transport outcome must remain unknown and never auto-retry.
    $waTransient = static fn(string $to, int $notificationId, string $eventKey, array $parameters): array => array('acknowledged' => false, 'permanent_failure' => null, 'ambiguous' => true);
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $policy, $notSuppressed, $waTransient, $noSms);
    $result = $dispatcher->dispatch($student, 'booking.confirmed.student', $confirmedVariables);
    $assert(($result['state'] ?? '') === 'unknown' && ($result['reason'] ?? '') === 'provider_outcome_unknown' && !empty($result['channels']['whatsapp']['ambiguous']), 'ambiguous WhatsApp failure must stay an unknown outcome');

    // 5b. An ambiguous SMS transport outcome must also stay unknown with its channel evidence.
    $teacherSmsAmbiguous = static fn(string $to, int $notificationId, string $body): array => array('acknowledged' => false, 'permanent_failure' => null, 'ambiguous' => true);
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $smsOnlyTeacher, $notSuppressed, $wa, $teacherSmsAmbiguous);
    $teacherAmbiguous = $dispatcher->dispatch($student, 'booking.new.teacher', $teacherVariables);
    $assert(($teacherAmbiguous['state'] ?? '') === 'unknown' && ($teacherAmbiguous['reason'] ?? '') === 'provider_outcome_unknown' && !empty($teacherAmbiguous['channels']['sms']['ambiguous']), 'ambiguous SMS failure must stay an unknown outcome');

    // 5c. A result without any permanent failure is unknown even when the sender omitted the flag;
    // the dispatcher normalizes the channel ambiguity so durable diagnostics keep the unknown state.
    $waUnflagged = static fn(string $to, int $notificationId, string $eventKey, array $parameters): array => array('acknowledged' => false);
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $policy, $notSuppressed, $waUnflagged, $noSms);
    $result = $dispatcher->dispatch($student, 'booking.confirmed.student', $confirmedVariables);
    $assert(($result['state'] ?? '') === 'unknown' && ($result['reason'] ?? '') === 'provider_outcome_unknown' && !empty($result['channels']['whatsapp']['ambiguous']), 'an unflagged missing permanent failure must remain unknown with channel ambiguity');

    // 5d. A transport exception may occur after provider invocation and must be unknown, not a
    // confirmed permanent failure eligible for automatic retry.
    $waThrows = static function (string $to, int $notificationId, string $eventKey, array $parameters): array { throw new RuntimeException('post-send receipt failure'); };
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $policy, $notSuppressed, $waThrows, $noSms);
    $result = $dispatcher->dispatch($student, 'booking.confirmed.student', $confirmedVariables);
    $assert(($result['state'] ?? '') === 'unknown' && ($result['reason'] ?? '') === 'provider_outcome_unknown' && !empty($result['channels']['whatsapp']['ambiguous']) && empty($result['channels']['whatsapp']['permanent_failure']), 'a provider exception must stay an unknown outcome');

    // 5e. Acceptance remains accepted when local receipt persistence failed, and the failure is surfaced.
    $waReceiptFailure = static fn(string $to, int $notificationId, string $eventKey, array $parameters): array => array('acknowledged' => true, 'permanent_failure' => null, 'receipt_persistence_failed' => true);
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $policy, $notSuppressed, $waReceiptFailure, $noSms);
    $result = $dispatcher->dispatch($student, 'booking.confirmed.student', $confirmedVariables);
    $assert(($result['state'] ?? '') === 'accepted' && !empty($result['receipt_persistence_failed']), 'known acceptance with a local receipt failure must stay accepted and surface the receipt failure');

    // 6. A suppression blocks mobile hand-off.
    $suppressed = static fn(string $audience, int $id, string $eventKey): bool => true;
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $policy, $suppressed, $wa, $noSms);
    $result = $dispatcher->dispatch($student, 'booking.confirmed.student', $confirmedVariables);
    $assert(($result['state'] ?? '') === 'skipped' && ($result['reason'] ?? '') === 'suppressed', 'an active suppression must skip mobile delivery');

    // 7. Policy-disabled WhatsApp never reaches the provider.
    $blocked = static fn(string $eventKey, string $channel): bool => false;
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $blocked, $notSuppressed, $wa, $noSms);
    $result = $dispatcher->dispatch($student, 'booking.confirmed.student', $confirmedVariables);
    $assert(($result['state'] ?? '') === 'skipped' && ($result['reason'] ?? '') === 'no_enabled_mobile_channel', 'event policy must block mobile delivery');

    // 8. A missing catalogue variable cannot produce a partial template.
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $policy, $notSuppressed, $wa, $noSms);
    $result = $dispatcher->dispatch($student, 'booking.confirmed.student', array('name' => 'باران'));
    $assert(($result['state'] ?? '') === 'failed', 'missing parameters must fail closed');

    // 9. An event with no WhatsApp producer is never sent on the WhatsApp route.
    $dispatcher = new BookingNotificationMobileDispatcher($settings, $configuration, $policy, $notSuppressed, $wa, $noSms);
    $result = $dispatcher->dispatch($student, 'booking.cancelled.teacher', array('teacher' => 'استاد ندا', 'when' => 'شنبه ۱۰ آبان، ۱۷:۰۰', 'teacher_portal_url' => 'https://delnavazan.com/teacher-portal/'));
    $assert(($result['state'] ?? '') === 'skipped' && ($result['reason'] ?? '') === 'no_enabled_mobile_channel', 'an event without a WhatsApp producer is never sent on the WhatsApp route');

    echo "Booking mobile notification unit passed\n";
}
