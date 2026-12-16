<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\BookingCoordinationNotificationRepository;
use Delnavazan\Platform\Integrations\SmsIrAdapter;
use Delnavazan\Platform\Integrations\Notifications\DelnavazanEmailRenderer;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationChannelPolicy;
use Delnavazan\Platform\Integrations\Notifications\NotificationCopyResolver;
use Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer;

/**
 * Broadcasts an unmatched introductory request to every eligible Teacher for its instrument.
 *
 * The existing sequential offer allocation remains untouched. When a request reaches coordination
 * (no viable Teacher, exhausted turns, or an administrator-opened coordination case), the Teacher
 * opportunity board shows it to all eligible Teachers and the first accepted claim wins. This
 * producer tells those same Teachers once per request: the portal inbox, email and SMS are
 * independent fail-soft legs gated by the administrator's notification channel switches. A
 * request that has an active offer, confirmation, accepted delivery, closed case or no preference
 * outside the T−12h claim window is skipped. Idempotency is per request + Teacher (portal row and
 * durable operational receipt), so a re-referral or retried scheduler never sends a second copy.
 */
final class BookingCoordinationNotificationService {
    public const EVENT_KEY = 'booking.coordination.teacher';
    public const SOURCE_KIND = 'booking_coordination';
    public const AUDIENCE = 'teacher';
    public const HOOK = 'dzn_booking_coordination_notification';

    /** @var callable(int,string):?array */
    private $resolveRequest;
    /** @var callable(int,string):array */
    private $resolveTeachers;
    /** @var callable(int,string):?array */
    private $resolveTime;
    /** @var callable(int,string,string,int,array,?string):?int */
    private $record;
    /** @var callable(string,int,string,int):bool */
    private $seen;
    /** @var callable(string,int,string,int,string):bool */
    private $claim;
    /** @var callable(string,string,string,string,?array):bool */
    private $transport;
    /** @var callable(string,string,int,string,string,array):array */
    private $smsSender;
    /** @var callable(string,string):bool */
    private $emailAllowed;
    /** @var callable(string,string):bool */
    private $smsAllowed;
    /** @var callable(string):bool */
    private $smsProviderReady;
    /** @var callable(string,int,string):bool */
    private $suppressed;
    /** @var callable():string */
    private $portalUrl;

    public function __construct(
        ?callable $resolveRequest = null,
        ?callable $resolveTeachers = null,
        ?callable $resolveTime = null,
        ?callable $record = null,
        ?callable $seen = null,
        ?callable $claim = null,
        ?callable $transport = null,
        ?callable $smsSender = null,
        ?callable $emailAllowed = null,
        ?callable $smsAllowed = null,
        ?callable $smsProviderReady = null,
        ?callable $suppressed = null,
        ?callable $portalUrl = null
    ) {
        $this->resolveRequest = $resolveRequest ?? static function (int $requestId, string $now): ?array {
            return (new BookingCoordinationNotificationRepository())->request($requestId, $now);
        };
        $this->resolveTeachers = $resolveTeachers ?? static function (int $requestId, string $now): array {
            return (new BookingCoordinationNotificationRepository())->eligibleTeachers($requestId, $now);
        };
        $this->resolveTime = $resolveTime ?? static function (int $requestId, string $now): ?array {
            return (new BookingCoordinationNotificationRepository())->nextClaimableTime($requestId, $now);
        };
        $this->record = $record ?? static function (int $teacherId, string $eventKey, string $sourceKind, int $sourceId, array $variables, ?string $linkUrl): ?int {
            if (!class_exists(PortalNotificationRecorder::class)) return null;
            return PortalNotificationRecorder::teacher($teacherId, $eventKey, $sourceKind, $sourceId, $variables, $linkUrl);
        };
        $this->seen = $seen ?? array(__CLASS__, 'alreadyRecorded');
        $this->claim = $claim ?? static function (string $eventKey, int $requestId, string $audience, int $teacherId, string $channel = 'all'): bool {
            if (!class_exists(OperationalNotificationReceipt::class)) return true;
            return OperationalNotificationReceipt::claimForRecipient($eventKey, $requestId, $audience, $teacherId, $channel);
        };
        $this->transport = $transport ?? static function (string $email, string $subject, string $body, string $audience = 'teacher', ?array $buttonParts = null): bool {
            if (class_exists(DelnavazanEmailRenderer::class)) {
                return DelnavazanEmailRenderer::send($email, $subject, $body, array(
                    'locale' => NotificationCatalogue::PRIMARY_LOCALE,
                    'audience' => $audience,
                    'button_parts' => $buttonParts,
                ));
            }
            return function_exists('wp_mail') && (bool) wp_mail($email, $subject, $body);
        };
        $this->smsSender = $smsSender ?? static function (string $provider, string $to, int $notificationId, string $body, string $eventKey = '', array $variables = array()): array {
            if (!class_exists(SmsIrAdapter::class)) return array('acknowledged' => false, 'permanent_failure' => 'send_refused');
            return (new SmsIrAdapter(new IntegrationSettingsService()))->sendBookingNotification($to, $notificationId, $body, $eventKey, $variables);
        };
        $this->emailAllowed = $emailAllowed ?? static function (string $eventKey, string $channel): bool {
            return class_exists(NotificationChannelPolicy::class) && NotificationChannelPolicy::allows($eventKey, $channel);
        };
        $this->smsAllowed = $smsAllowed ?? static function (string $eventKey, string $channel): bool {
            return class_exists(NotificationChannelPolicy::class) && NotificationChannelPolicy::allows($eventKey, $channel);
        };
        $this->smsProviderReady = $smsProviderReady ?? static function (string $provider): bool {
            if (!class_exists(IntegrationSettingsService::class)) return false;
            return $provider === 'sms_ir' && (new IntegrationSettingsService())->verified('sms_ir');
        };
        $this->suppressed = $suppressed ?? static function (string $audience, int $recipientId, string $eventKey): bool {
            if (!class_exists(NotificationSuppressionGuard::class)) return false;
            return (new NotificationSuppressionGuard())->suppressed($audience, $recipientId, $eventKey);
        };
        $this->portalUrl = $portalUrl ?? static function (): string {
            return function_exists('home_url') ? home_url('/teacher-portal/?teacher-view=classes') : '/teacher-portal/?teacher-view=classes';
        };
    }

    public static function register(): void {
        add_action(self::HOOK, array(__CLASS__, 'run'), 10, 1);
    }

    /** Queue one out-of-band pass after a coordination fact commits. */
    public static function schedule(int $requestId): void {
        if ($requestId < 1 || !function_exists('wp_schedule_single_event')) return;
        if (function_exists('wp_next_scheduled') && wp_next_scheduled(self::HOOK, array($requestId))) return;
        wp_schedule_single_event(time() + 5, self::HOOK, array($requestId));
    }

    public static function run(int $requestId): void {
        try {
            $result = (new self())->dispatch($requestId);
        } catch (\Throwable $error) {
            if (function_exists('do_action')) do_action('dzn_booking_coordination_notification_failed', $requestId, get_class($error));
            return;
        }
        if (function_exists('do_action')) do_action('dzn_booking_coordination_notification_dispatched', $requestId, $result);
    }

    /**
     * Notify every eligible Teacher once for one open unmatched request.
     *
     * @return array{produced:bool,request_id:int,recipients:int,notified:int,reason?:string,teachers:array<int,array>}
     */
    public function dispatch(int $requestId): array {
        if ($requestId < 1) return self::skipped('invalid_request', $requestId);
        $now = gmdate('Y-m-d H:i:s');
        $request = ($this->resolveRequest)($requestId, $now);
        if (!is_array($request)) return self::skipped('request_unavailable', $requestId);
        if (!$this->applicable($request)) return self::skipped('not_awaiting_coordination', $requestId);
        $teachers = ($this->resolveTeachers)($requestId, $now);
        if (!is_array($teachers) || $teachers === array()) return self::skipped('no_eligible_teachers', $requestId);
        $time = ($this->resolveTime)($requestId, $now);
        if (!is_array($time) || trim((string) ($time['starts_at_utc'] ?? '')) === '') return self::skipped('no_claimable_time', $requestId);
        $instrument = trim((string) ($request['instrument_name'] ?? ''));
        $course = trim((string) ($request['course_name'] ?? ''));
        if ($instrument === '' || $course === '') return self::skipped('request_context_unavailable', $requestId);
        $portal = (string) ($this->portalUrl)();
        $results = array();
        $notified = 0;
        foreach ($teachers as $teacher) {
            $teacherId = (int) ($teacher['teacher_id'] ?? 0);
            if ($teacherId < 1) continue;
            try {
                $result = $this->dispatchTeacher($requestId, $teacher, $instrument, $course, $time, $portal);
            } catch (\Throwable $error) {
                $result = array('produced' => false, 'state' => 'failed', 'reason' => 'exception');
                if (function_exists('do_action')) do_action('dzn_booking_coordination_notification_failed', $requestId, $teacherId, get_class($error));
            }
            $results[$teacherId] = $result;
            if (!empty($result['produced'])) $notified++;
        }
        return array(
            'produced' => $notified > 0,
            'request_id' => $requestId,
            'recipients' => count($results),
            'notified' => $notified,
            'teachers' => $results,
        );
    }

    /** @param array<string,mixed> $request */
    private function applicable(array $request): bool {
        if (($request['lifecycle_status'] ?? '') !== 'submitted' || ($request['resolution_state'] ?? '') !== 'unresolved' || ($request['privacy_erased_at'] ?? null) !== null) return false;
        if ((int) ($request['student_id'] ?? 0) < 1 || (int) ($request['selected_intro_course_id'] ?? 0) < 1) return false;
        foreach (array('has_open_case', 'has_claimable_time', 'no_active_offer', 'no_confirmation', 'no_active_delivery') as $flag) {
            if (array_key_exists($flag, $request) && !$request[$flag]) return false;
        }
        return true;
    }

    /** @param array<string,mixed> $teacher @param array<string,mixed> $time */
    private function dispatchTeacher(int $requestId, array $teacher, string $instrument, string $course, array $time, string $portal): array {
        $teacherId = (int) ($teacher['teacher_id'] ?? 0);
        if (($this->seen)(self::EVENT_KEY, $requestId, self::AUDIENCE, $teacherId)) {
            return array('produced' => false, 'state' => 'skipped', 'reason' => 'already_recorded');
        }
        if (!($this->claim)(self::EVENT_KEY, $requestId, self::AUDIENCE, $teacherId, 'all')) {
            return array('produced' => false, 'state' => 'skipped', 'reason' => 'already_claimed');
        }
        $teacherName = trim((string) ($teacher['teacher_name'] ?? ''));
        if ($teacherName === '') $teacherName = 'مدرس';
        $when = self::formatWhen((string) ($time['starts_at_utc'] ?? ''), (string) ($teacher['teacher_timezone'] ?? ''));
        $variables = array(
            'teacher' => $teacherName,
            'instrument' => $instrument,
            'course' => $course,
            'when' => $when,
            'teacher_portal_url' => $portal,
        );
        $recorded = null;
        try {
            $recorded = ($this->record)($teacherId, self::EVENT_KEY, self::SOURCE_KIND, $requestId, $variables, $portal);
        } catch (\Throwable) {
            $recorded = null;
        }
        $email = $this->email($teacher, $variables);
        $sms = $this->sms($requestId, $teacherId, $teacher, $variables);
        $produced = $recorded !== null || ($email['state'] ?? '') === 'sent' || ($sms['state'] ?? '') === 'accepted';
        return array(
            'produced' => $produced,
            'portal' => array('recorded' => $recorded !== null, 'id' => $recorded),
            'email' => $email,
            'sms' => $sms,
        );
    }

    private static function formatWhen(string $startsAtUtc, string $teacherTimezone): string {
        $timezone = trim($teacherTimezone);
        if (!in_array($timezone, timezone_identifiers_list(), true)) $timezone = 'UTC';
        if (trim($startsAtUtc) === '') return '';
        try {
            $instant = new \DateTimeImmutable($startsAtUtc, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return '';
        }
        return $instant->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d H:i') . ' ' . $timezone;
    }

    /** Render the reviewed Persian default copy for one channel; never leaves a placeholder raw. */
    private function renderedCopy(string $eventKey, string $channel, array $variables): array {
        $copy = NotificationCatalogue::defaultCopy($eventKey, $channel, NotificationCatalogue::PRIMARY_LOCALE);
        if (!is_array($copy)) $copy = array('subject' => '', 'body' => '');
        $render = static function (string $text) use ($variables): string {
            return (string) preg_replace_callback('/\{\{([a-z][a-z0-9_]{0,63})\}\}/', static function (array $m) use ($variables): string {
                return array_key_exists($m[1], $variables) ? (string) $variables[$m[1]] : '';
            }, $text);
        };
        return array('subject' => $render((string) ($copy['subject'] ?? '')), 'body' => $render((string) ($copy['body'] ?? '')));
    }

    /** @param array<string,mixed> $teacher @param array<string,string> $variables @return array{state:string,reason?:string} */
    private function email(array $teacher, array $variables): array {
        $email = trim((string) ($teacher['teacher_email'] ?? ($teacher['email'] ?? '')));
        if ($email === '' || (function_exists('is_email') && !is_email($email))) return array('state' => 'skipped', 'reason' => 'no_recipient');
        if (!($this->emailAllowed)(self::EVENT_KEY, 'email')) return array('state' => 'suppressed', 'reason' => 'email_disabled_by_administrator');
        $copy = $this->renderedCopy(self::EVENT_KEY, 'email', $variables);
        if (class_exists(NotificationCopyResolver::class)) {
            $copy = NotificationCopyResolver::email(self::EVENT_KEY, NotificationCatalogue::PRIMARY_LOCALE, $variables, $copy);
        }
        try {
            $sent = (bool) ($this->transport)($email, (string) ($copy['subject'] ?? ''), (string) ($copy['body'] ?? ''), self::AUDIENCE, $copy['button_parts'] ?? null);
        } catch (\Throwable) {
            $sent = false;
        }
        return $sent ? array('state' => 'sent') : array('state' => 'failed', 'reason' => 'transport_refused');
    }

    /** @param array<string,mixed> $teacher @param array<string,string> $variables @return array{state:string,provider?:string,reason?:string} */
    private function sms(int $requestId, int $teacherId, array $teacher, array $variables): array {
        if (($this->suppressed)(self::AUDIENCE, $teacherId, self::EVENT_KEY)) return array('state' => 'skipped', 'reason' => 'suppressed');
        $phone = trim((string) ($teacher['teacher_phone'] ?? ($teacher['phone'] ?? '')));
        if ($phone === '') return array('state' => 'skipped', 'reason' => 'no_phone');
        $country = strtoupper(trim((string) ($teacher['teacher_country_code'] ?? ($teacher['country_code'] ?? ''))));
        $e164 = PhoneNumberNormalizer::toE164($phone, $country !== '' ? $country : 'IR');
        if ($e164 === '') return array('state' => 'skipped', 'reason' => 'phone_invalid');
        if (!($this->smsAllowed)(self::EVENT_KEY, 'sms')) return array('state' => 'skipped', 'reason' => 'channel_disabled');
        $provider = SmsProviderRoutingPolicy::select($e164);
        if ($provider === 'off') return array('state' => 'skipped', 'reason' => 'provider_disabled');
        if (!($this->smsProviderReady)($provider)) return array('state' => 'skipped', 'reason' => 'provider_not_configured', 'provider' => $provider);
        $copy = $this->renderedCopy(self::EVENT_KEY, 'sms', $variables);
        if (class_exists(NotificationCopyResolver::class)) {
            $copy = NotificationCopyResolver::message(self::EVENT_KEY, 'sms', NotificationCatalogue::PRIMARY_LOCALE, $variables, $copy);
        }
        $body = trim((string) ($copy['body'] ?? ''));
        if ($body === '') return array('state' => 'skipped', 'reason' => 'sms_copy_unavailable');
        $notificationId = $requestId > 0 ? $requestId : 1;
        try {
            $outcome = ($this->smsSender)($provider, $e164, $notificationId, $body, self::EVENT_KEY, $variables);
        } catch (\Throwable) {
            return array('state' => 'failed', 'provider' => $provider, 'reason' => 'sms_exception');
        }
        if (!empty($outcome['acknowledged'])) return array('state' => 'accepted', 'provider' => $provider);
        $failure = (string) ($outcome['permanent_failure'] ?? '');
        if ($failure === '') return array('state' => 'failed', 'provider' => $provider, 'reason' => 'transport_retryable');
        return array('state' => 'failed', 'provider' => $provider, 'reason' => $failure);
    }

    /** @return array{produced:bool,request_id:int,recipients:int,notified:int,reason:string,teachers:array} */
    private static function skipped(string $reason, int $requestId): array {
        return array('produced' => false, 'request_id' => $requestId, 'recipients' => 0, 'notified' => 0, 'reason' => $reason, 'teachers' => array());
    }

    /** One portal inbox row per request + Teacher is also a durable dedupe signal. */
    public static function alreadyRecorded(string $eventKey, int $requestId, string $audience, int $teacherId): bool {
        global $wpdb;
        if (!is_object($wpdb)) return false;
        $id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}dzn_portal_notifications
              WHERE event_key=%s AND audience=%s AND recipient_id=%d AND source_kind=%s AND source_id=%d LIMIT 1",
            $eventKey, $audience, $teacherId, self::SOURCE_KIND, $requestId
        ));
        return $id !== null && $id !== false;
    }
}
