<?php
namespace Delnavazan\Platform\Integrations\Notifications;

/**
 * Read-only Meta WhatsApp Cloud API configuration projection.
 *
 * The access token, app secret and webhook verify token stay encrypted in the WhatsApp settings
 * provider. This class never renders them and never falls back to any retired provider credentials or environment
 * variables. The Graph API version is validated because it becomes a URL path segment.
 */
final class MetaWhatsAppConfiguration {
    public const DEFAULT_VERSION='v23.0';

    public function __construct(private $settings){}
    public function appId():string{return trim((string)$this->settings->value('whatsapp','app_id'));}
    public function wabaId():string{
        $waba=trim((string)$this->settings->value('whatsapp','business_account_id'));
        return $waba!==''?$waba:trim((string)$this->settings->value('whatsapp','waba_id'));
    }
    public function phoneNumberId():string{return trim((string)$this->settings->value('whatsapp','phone_number_id'));}
    public function accessToken():string{return trim((string)$this->settings->value('whatsapp','access_token'));}
    public function appSecret():string{return trim((string)$this->settings->value('whatsapp','app_secret'));}
    public function verifyToken():string{return trim((string)$this->settings->value('whatsapp','verify_token'));}
    public function apiVersion():string{
        $value=trim((string)$this->settings->value('whatsapp','graph_api_version'));
        if($value==='')$value=self::DEFAULT_VERSION;
        return preg_match('/^v[0-9]{1,3}\.[0-9]{1,2}$/',$value)===1?$value:self::DEFAULT_VERSION;
    }
    public function versionValid():bool{
        $value=trim((string)$this->settings->value('whatsapp','graph_api_version'));
        return $value===''||preg_match('/^v[0-9]{1,3}\.[0-9]{1,2}$/',$value)===1;
    }
    public function sendReady():bool{
        return $this->phoneNumberId()!==''&&$this->accessToken()!==''&&$this->versionValid();
    }
    public function webhookReady():bool{return $this->appSecret()!==''&&$this->verifyToken()!=='';}
    public function ready():bool{
        return $this->appId()!==''&&$this->wabaId()!==''&&$this->sendReady()&&$this->webhookReady();
    }
}
