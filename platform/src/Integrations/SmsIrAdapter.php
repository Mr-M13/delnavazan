<?php
namespace Delnavazan\Platform\Integrations;

require_once __DIR__.'/Notifications/SmsParameterValidator.php';

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer;
use Delnavazan\Platform\Integrations\Notifications\SmsIrTemplateRegistry;
use Delnavazan\Platform\Integrations\Notifications\SmsParameterValidator;

/** SMS.ir adapter. It is the only SMS provider and never acts as a channel fallback. */
final class SmsIrAdapter {
    public function __construct(private $settings = null, private $http = null) {
        $this->settings ??= new IntegrationSettingsService();
    }

    public function sendTest(string $destination): array {
        return $this->deliver($destination, '[Delnavazan TEST] SMS.ir transport check. This is not a notification.', 0);
    }

    public function send(array $command): array {
        return $this->deliver((string)($command['to']??''), (string)($command['body']??''), 0);
    }

    /**
     * Event-owned SMS hand-off.
     *
     * Every event is mapped to its reviewed SMS.ir template. When the matching provider
     * template id is configured, the adapter sends through SMS.ir's template endpoint with named
     * parameters; otherwise it sends the exact approved body through the bulk endpoint. Manual sends
     * and explicit tests keep the body they supply and never use an event mapping.
     */
    public function sendBookingNotification(string $to, int $notificationId, string $text, string $eventKey='', array $variables=array()): array {
        if ($eventKey !== '' && class_exists(SmsIrTemplateRegistry::class)) {
            $templateKey = SmsIrTemplateRegistry::keyForEvent($eventKey);
            if ($templateKey === '') {
                return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'sms_template_not_mapped');
            }
            $template = SmsIrTemplateRegistry::forEvent($eventKey);
            $text = SmsIrTemplateRegistry::renderForEvent($eventKey, $variables);
            $templateId = $this->templateId((string)$template['key']);
            if ($templateId > 0) {
                $parameters = SmsIrTemplateRegistry::parametersForEvent($eventKey, $variables);
                $validation = SmsParameterValidator::validateParameters($parameters);
                if (!$validation['ok']) {
                    return array(
                        'acknowledged'=>false,
                        'permanent_failure'=>'parameter_validation',
                        'reason'=>(string)($validation['reason']??'parameter_invalid'),
                        'parameter'=>(string)($validation['parameter']??''),
                    );
                }
                return $this->deliverTemplate($to, $notificationId, $templateId, $parameters);
            }
        }
        return $this->deliver($to, $text, $notificationId);
    }

    private function templateId(string $templateKey): int {
        return (int)$this->settings->value('sms_ir', SmsIrTemplateRegistry::settingsField($templateKey));
    }

    private function deliver(string $to, string $text, int $notificationId): array {
        $to = PhoneNumberNormalizer::toE164($to);
        if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $to)) return array('acknowledged'=>false,'permanent_failure'=>'contact_unusable','code'=>'destination_invalid');
        if ($text === '' || ($notificationId < 1 && $notificationId !== 0)) return array('acknowledged'=>false,'permanent_failure'=>'send_refused');
        if (!$this->settings->ready('sms_ir')) return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'sms_ir_not_configured');
        $endpoint = (string)$this->settings->value('sms_ir','endpoint');
        if ($endpoint === '') $endpoint = 'https://api.sms.ir/v1/send/bulk';
        return $this->request($endpoint, array(
            'lineNumber' => (string)$this->settings->value('sms_ir','sender_id'),
            'MessageText' => $text,
            'Mobiles' => array($to),
            'SendDateTime' => null,
        ));
    }

    /** @param array<int,array{name:string,value:string}> $parameters */
    private function deliverTemplate(string $to, int $notificationId, int $templateId, array $parameters): array {
        $to = PhoneNumberNormalizer::toE164($to);
        if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $to)) return array('acknowledged'=>false,'permanent_failure'=>'contact_unusable','code'=>'destination_invalid');
        if ($notificationId < 1) return array('acknowledged'=>false,'permanent_failure'=>'send_refused');
        if (!$this->settings->ready('sms_ir')) return array('acknowledged'=>false,'permanent_failure'=>'send_refused','reason'=>'sms_ir_not_configured');
        $endpoint = (string)$this->settings->value('sms_ir','template_endpoint');
        if ($endpoint === '') $endpoint = 'https://api.sms.ir/v1/send/verify';
        return $this->request($endpoint, array(
            'mobile' => $to,
            'templateId' => $templateId,
            'parameters' => $parameters,
        ));
    }

    private function request(string $endpoint, array $payload): array {
        $response = is_callable($this->http)
            ? ($this->http)($endpoint, array('timeout'=>20,'redirection'=>0,'headers'=>array('x-api-key'=>(string)$this->settings->value('sms_ir','api_key'),'Content-Type'=>'application/json'),'body'=>wp_json_encode($payload)))
            : wp_remote_post($endpoint, array('timeout'=>20,'redirection'=>0,'headers'=>array('x-api-key'=>(string)$this->settings->value('sms_ir','api_key'),'Content-Type'=>'application/json'),'body'=>wp_json_encode($payload)));
        if (is_wp_error($response)) return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'transport','ambiguous'=>true);
        $rawStatus=wp_remote_retrieve_response_code($response);
        $statusValid=(is_int($rawStatus)||(is_float($rawStatus)&&floor($rawStatus)==$rawStatus)||(is_string($rawStatus)&&ctype_digit(trim($rawStatus)))) && (int)$rawStatus>=100 && (int)$rawStatus<=599;
        if (!$statusValid) {
            // Missing or invalid HTTP status cannot establish refusal or verified 114 evidence.
            return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'provider_status_unconfirmed','http'=>null,'reason'=>'provider_status_unconfirmed','ambiguous'=>true);
        }
        $status=(int)$rawStatus;
        $body=wp_remote_retrieve_body($response);
        $decoded=is_string($body)?json_decode($body,true):null;
        $ambiguousStatus=$status===408||$status===425||$status===429||$status>=500;
        if ($ambiguousStatus) {
            return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'transport','http'=>$status,'reason'=>'provider_status_ambiguous','ambiguous'=>true);
        }
        $providerCode=SmsParameterValidator::providerStructuredErrorCode($decoded);
        $explicitSuccess=is_array($decoded)&&(
            ($decoded['IsSuccessful']??null)===true
            ||($decoded['isSuccessful']??null)===true
            ||($decoded['status']??null)===1
        );
        $explicitFailure=is_array($decoded)&&(
            (array_key_exists('IsSuccessful',$decoded)&&in_array($decoded['IsSuccessful'],array(false,0,'0'),true))
            ||(array_key_exists('isSuccessful',$decoded)&&in_array($decoded['isSuccessful'],array(false,0,'0'),true))
            ||(array_key_exists('status',$decoded)&&in_array($decoded['status'],array(0,'0'),true))
        );
        if ($status<200||$status>=300) {
            // A non-2xx HTTP status must never turn a recognized success body (with or without a
            // structured 114 code) into a confirmed refusal or verified recovery evidence.
            if ($explicitSuccess) {
                return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'conflicting_response','http'=>$status,'provider_code'=>$providerCode,'reason'=>'provider_response_conflicting','ambiguous'=>true);
            }
            if ($providerCode===SmsParameterValidator::PROVIDER_ERROR_PARAMETER_LENGTH) {
                return array('acknowledged'=>false,'permanent_failure'=>'parameter_validation','provider_code'=>$providerCode,'http'=>$status,'reason'=>'provider_parameter_validation','ambiguous'=>false);
            }
            return array('acknowledged'=>false,'permanent_failure'=>'send_refused','provider_code'=>$providerCode,'http'=>$status,'reason'=>'provider_response_not_successful','ambiguous'=>false);
        }
        if ($providerCode===SmsParameterValidator::PROVIDER_ERROR_PARAMETER_LENGTH&&$explicitSuccess) {
            return array('acknowledged'=>false,'permanent_failure'=>null,'provider_code'=>$providerCode,'failure'=>'conflicting_response','http'=>$status,'reason'=>'provider_response_conflicting','ambiguous'=>true);
        }
        if ($explicitSuccess&&$explicitFailure) {
            return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'conflicting_response','http'=>$status,'reason'=>'provider_response_conflicting','ambiguous'=>true);
        }
        if ($providerCode===SmsParameterValidator::PROVIDER_ERROR_PARAMETER_LENGTH) {
            return array('acknowledged'=>false,'permanent_failure'=>'parameter_validation','provider_code'=>$providerCode,'http'=>$status,'reason'=>'provider_parameter_validation','ambiguous'=>false);
        }
        if (!$explicitSuccess) {
            if ($explicitFailure) return array('acknowledged'=>false,'permanent_failure'=>'send_refused','provider_code'=>$providerCode,'http'=>$status,'reason'=>'provider_response_not_successful','ambiguous'=>false);
            return array('acknowledged'=>false,'permanent_failure'=>null,'failure'=>'unconfirmed_response','http'=>$status,'provider_code'=>$providerCode,'reason'=>'provider_response_unconfirmed','ambiguous'=>true);
        }
        return array('acknowledged'=>true,'permanent_failure'=>null,'provider'=>'sms_ir','channel'=>'sms','provider_response'=>array('is_successful'=>true));
    }
}
