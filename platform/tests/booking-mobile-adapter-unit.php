<?php
$root = dirname(__DIR__);
$GLOBALS['wpdb'] = (object) array('prefix' => 'wp_');
$GLOBALS['dzn_options'] = array();
if (!function_exists('wp_salt')) { function wp_salt(string $scheme = ''): string { return 'test-salt'; } }
if (!function_exists('wp_json_encode')) { function wp_json_encode($value): string|false { return json_encode($value); } }
if (!function_exists('is_wp_error')) { function is_wp_error($value): bool { return false; } }
if (!function_exists('wp_remote_retrieve_response_code')) { function wp_remote_retrieve_response_code($response): int { return (int) ($response->response['code'] ?? 0); } }
if (!function_exists('wp_remote_retrieve_body')) { function wp_remote_retrieve_body($response): string { return (string) ($response->body ?? ''); } }
if (!function_exists('get_option')) { function get_option(string $key, $default = false) { return $GLOBALS['dzn_options'][$key] ?? $default; } }

require_once $root . '/src/Core/Support/Identifier.php';
require_once $root . '/src/Core/Application/NotificationSupport.php';
require_once $root . '/src/Core/Infrastructure/Repository/NotificationProviderRepository.php';
require_once $root . '/src/Core/Infrastructure/Repository/NotificationRepository.php';
require_once $root . '/src/Core/Infrastructure/Repository/NotificationAttemptRepository.php';
require_once $root . '/src/Core/Infrastructure/Repository/NotificationTemplateRepository.php';
require_once $root . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $root . '/src/Integrations/Notifications/NotificationCatalogue.php';
require_once $root . '/src/Integrations/Notifications/MetaWhatsAppConfiguration.php';
require_once $root . '/src/Integrations/Notifications/MetaWhatsAppTemplateAuthority.php';
require_once $root . '/src/Integrations/Notifications/PhoneNumberNormalizer.php';
require_once $root . '/src/Integrations/MetaWhatsAppAdapter.php';
require_once $root . '/src/Integrations/SmsIrAdapter.php';

use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationProviderRepository;
use Delnavazan\Platform\Integrations\MetaWhatsAppAdapter;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateAuthority;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;
use Delnavazan\Platform\Integrations\SmsIrAdapter;

final class DznBookingAdapterSettings {
    public function __construct(private array $values) {}
    public function value(string $provider, string $field): string { return (string) ($this->values[$provider][$field] ?? ''); }
    public function ready(string $provider): bool { return $provider === 'sms_ir' && $this->value('sms_ir', 'api_key') !== '' && $this->value('sms_ir', 'sender_id') !== ''; }
}

class DznBookingProviderRepository extends NotificationProviderRepository {
    public array $messages = array();
    public function __construct() {}
    public function messageForAttempt(int $notificationId, int $attemptId, ?string $channel = null, ?string $scope = null): ?object {
        $prefix = $notificationId . ':' . $attemptId;
        if ($channel !== null) {
            if ($scope !== null) return $this->messages[$prefix . ':' . $channel . ':' . $scope] ?? null;
            foreach ($this->messages as $key => $row) if (str_starts_with((string) $key, $prefix . ':' . $channel . ':')) return $row;
            return null;
        }
        foreach ($this->messages as $key => $row) if (str_starts_with((string) $key, $prefix . ':')) return $row;
        return null;
    }
    public function messageForReference(string $digest): ?object {
        foreach ($this->messages as $row) if ((string) ($row->message_reference_digest ?? '') === $digest) return $row;
        return null;
    }
    public function insertMessage(array $data): int {
        $key = (int) $data['notification_id'] . ':' . (int) $data['attempt_id'] . ':' . (string) $data['channel'] . ':' . (string) ($data['correlation_scope'] ?? '');
        if (isset($this->messages[$key])) throw new RuntimeException('Duplicate entry for key message_reference');
        $this->messages[$key] = (object) $data;
        return $key;
    }
}

final class DznBookingFailingReceiptRepository extends DznBookingProviderRepository {
    public function insertMessage(array $data): int { throw new RuntimeException('receipt storage unavailable'); }
    public function messageForReference(string $digest): ?object { return null; }
}

$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$settings = new DznBookingAdapterSettings(array(
    'sms_ir' => array('api_key' => 'test-key', 'sender_id' => '3000', 'endpoint' => ''),
    'whatsapp' => array(
        'app_id' => '123456789', 'business_account_id' => '987654321', 'phone_number_id' => '1421107699354690',
        'graph_api_version' => 'v23.0', 'access_token' => 'token', 'app_secret' => 'secret', 'verify_token' => 'verify',
    ),
));
$definition = MetaWhatsAppTemplateRegistry::definition('booking.confirmed.student');
$GLOBALS['dzn_options'][MetaWhatsAppTemplateAuthority::OPTION] = array(
    MetaWhatsAppTemplateRegistry::nameForEvent('booking.confirmed.student', 'fa-IR') . '|fa' => array(
        'status' => 'APPROVED', 'parameter_count' => count($definition['variable_order']), 'category' => $definition['category'], 'verified_at' => '2026-12-10 00:00:00',
    ),
);
$provider = new DznBookingProviderRepository();
$requests = array();
$http = static function (string $url, array $args) use (&$requests): object {
    $requests[] = array('url' => $url, 'args' => $args);
    return (object) array('response' => array('code' => 200), 'body' => json_encode(array('messages' => array(array('id' => 'wamid.' . count($requests))))));
};
$params = array('name' => 'باران', 'course' => 'تار', 'teacher' => 'استاد ندا', 'when' => 'شنبه ۱۰ آبان', 'portal_url' => 'https://example.invalid/student-portal/');

$whatsApp = new MetaWhatsAppAdapter($settings, $http, $provider);
$result = $whatsApp->sendBookingNotification('09123456789', 81, 'booking.confirmed.student', $params);
$assert(($result['acknowledged'] ?? false) === true, 'booking WhatsApp hand-off must be acknowledged');
$assert(count($requests) === 1 && $requests[0]['url'] === 'https://graph.facebook.com/v23.0/1421107699354690/messages', 'WhatsApp must use the Meta Graph message endpoint');
$payload = json_decode($requests[0]['args']['body'], true);
$assert(($payload['messaging_product'] ?? '') === 'whatsapp' && ($payload['to'] ?? '') === '+989123456789', 'Meta payload must carry the normalised destination');
$assert(($payload['template']['name'] ?? '') === 'dzn_intro_confirmed_v1' && ($payload['template']['language']['code'] ?? '') === 'fa', 'Meta payload must use the reviewed template and language');
$assert(array_column($payload['template']['components'][0]['parameters'] ?? array(), 'text') === array('باران', 'تار', 'استاد ندا', 'شنبه ۱۰ آبان', 'https://example.invalid/student-portal/'), 'Meta body parameters must follow the approved variable order');
$assert(isset($provider->messages['81:0:whatsapp:booking_notification']) && $provider->messages['81:0:whatsapp:booking_notification']->provider === 'meta', 'booking WhatsApp must record Meta evidence with attempt_id 0 and its queue scope');

$again = $whatsApp->sendBookingNotification('09123456789', 81, 'booking.confirmed.student', $params);
$assert(($again['idempotent'] ?? false) === true && count($requests) === 1, 'a repeated booking hand-off must not call the provider twice');

// An accepted Meta response whose local receipt write fails must remain accepted and surface
// the receipt failure instead of throwing into a retryable error path.
$failingReceiptProvider = new DznBookingFailingReceiptRepository();
$receiptFailedAdapter = new MetaWhatsAppAdapter($settings, $http, $failingReceiptProvider);
$receiptFailedResult = $receiptFailedAdapter->sendBookingNotification('09123456789', 85, 'booking.confirmed.student', $params);
$assert(($receiptFailedResult['acknowledged'] ?? false) === true && !empty($receiptFailedResult['receipt_persistence_failed']) && count($requests) === 2, 'Meta acceptance must survive receipt persistence failure and surface the receipt failure');

// A 2xx response without a valid provider message id is not confirmed acceptance.
$noIdRequests = array();
$noIdHttp = static function (string $url, array $args) use (&$noIdRequests): object {
    $noIdRequests[] = compact('url', 'args');
    return (object) array('response' => array('code' => 200), 'body' => json_encode(array('messages' => array())));
};
$noIdProvider = new DznBookingProviderRepository();
$noIdAdapter = new MetaWhatsAppAdapter($settings, $noIdHttp, $noIdProvider);
$noIdResult = $noIdAdapter->sendBookingNotification('09123456789', 86, 'booking.confirmed.student', $params);
$assert(empty($noIdResult['acknowledged']) && !empty($noIdResult['ambiguous']) && array_key_exists('permanent_failure', $noIdResult) && $noIdResult['permanent_failure'] === null && count($noIdRequests) === 1, 'Meta 2xx without a valid message id must remain an unknown outcome');
$assert($noIdProvider->messages === array(), 'Meta 2xx without a valid message id must not persist acceptance evidence');

// A rejection HTTP status paired with a valid provider message id is conflicting evidence.
$conflictRequests = array();
$conflictHttp = static function (string $url, array $args) use (&$conflictRequests): object {
    $conflictRequests[] = compact('url', 'args');
    return (object) array('response' => array('code' => 400), 'body' => json_encode(array('messages' => array(array('id' => 'wamid.conflict')))));
};
$conflictProvider = new DznBookingProviderRepository();
$conflictAdapter = new MetaWhatsAppAdapter($settings, $conflictHttp, $conflictProvider);
$conflictResult = $conflictAdapter->sendBookingNotification('09123456789', 88, 'booking.confirmed.student', $params);
$assert(empty($conflictResult['acknowledged']) && !empty($conflictResult['ambiguous']) && array_key_exists('permanent_failure', $conflictResult) && $conflictResult['permanent_failure'] === null && ($conflictResult['reason'] ?? '') === 'provider_response_conflicting' && count($conflictRequests) === 1, 'Meta rejection status with a valid message id must stay a conflict, not a refusal');
$assert($conflictProvider->messages === array(), 'Meta conflict evidence must not persist acceptance or refusal receipt');

// A missing or invalid provider HTTP status is also unknown, never refusal or verified evidence.
$missingStatusProvider = new DznBookingProviderRepository();
$missingStatusAdapter = new MetaWhatsAppAdapter($settings, static fn(string $url, array $args): object => (object) array('response' => array(), 'body' => json_encode(array('messages' => array(array('id' => 'wamid.nostatus'))))), $missingStatusProvider);
$missingStatusResult = $missingStatusAdapter->sendBookingNotification('09123456789', 89, 'booking.confirmed.student', $params);
$assert(empty($missingStatusResult['acknowledged']) && !empty($missingStatusResult['ambiguous']) && ($missingStatusResult['reason'] ?? '') === 'provider_status_unconfirmed' && $missingStatusProvider->messages === array(), 'Meta missing HTTP status must be an ambiguous unconfirmed response');

// An independent queue may legitimately reuse the same numeric id; it must still send.
$otherQueue = $whatsApp->sendBookingNotification('09123456789', 81, 'booking.confirmed.student', $params, 'reschedule_notification');
$assert(($otherQueue['acknowledged'] ?? false) === true && count($requests) === 3 && isset($provider->messages['81:0:whatsapp:reschedule_notification']), 'a reused numeric id in another queue must not be treated as already delivered');

// A non-allowlisted event must never reach Meta.
$cancelled = $whatsApp->sendBookingNotification('09123456789', 84, 'booking.new.teacher', $params);
$assert(($cancelled['acknowledged'] ?? false) === false && count($requests) === 3, 'a non-allowlisted event must be refused before any Meta call');

$smsRequests = array();
$smsHttp = static function (string $url, array $args) use (&$smsRequests): object {
    $smsRequests[] = array('url' => $url, 'args' => $args);
    return (object) array('response' => array('code' => 200), 'body' => json_encode(array('status' => 1, 'data' => array('messageId' => 'sms-123'))));
};
$sms = new SmsIrAdapter($settings, $smsHttp);
$smsResult = $sms->sendBookingNotification('09123456789', 82, 'دلنوازان: پیام آزمایشی');
$assert(($smsResult['acknowledged'] ?? false) === true, 'booking SMS hand-off must be acknowledged');
$assert(count($smsRequests) === 1 && $smsRequests[0]['url'] === 'https://api.sms.ir/v1/send/bulk', 'booking SMS must use SMS.ir');
$smsPayload = json_decode($smsRequests[0]['args']['body'], true);
$assert(($smsPayload['Mobiles'] ?? array()) === array('+989123456789') && ($smsPayload['MessageText'] ?? '') === 'دلنوازان: پیام آزمایشی', 'SMS.ir payload must carry the normalised destination and rendered copy');

echo "Booking mobile adapter unit passed\n";
