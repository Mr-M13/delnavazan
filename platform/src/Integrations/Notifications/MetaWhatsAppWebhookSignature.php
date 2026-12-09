<?php
namespace Delnavazan\Platform\Integrations\Notifications;

/**
 * Meta `X-Hub-Signature-256` verification over the exact raw request body.
 *
 * The app secret is the shared key. A missing secret is a configuration failure (503); a missing or
 * mismatched signature is a rejected caller (403). No timestamp window is applied because Meta does
 * not sign one; replay safety comes from the persisted event-id digest.
 */
final class MetaWhatsAppWebhookSignature {
    public function __construct(private string $appSecret){}
    public static function fromSettings($settings):self{return new self((string)(new MetaWhatsAppConfiguration($settings))->appSecret());}

    /** @param array<string,string> $headers lower-case request headers */
    public function verify(string $rawBody,array $headers):array{
        if(trim($this->appSecret)==='')return array('valid'=>false,'code'=>'webhook_signature_unconfigured');
        $signature=trim((string)($headers['x-hub-signature-256']??''));
        if($signature==='')return array('valid'=>false,'code'=>'webhook_signature_missing');
        if(!str_starts_with($signature,'sha256='))return array('valid'=>false,'code'=>'webhook_signature_invalid');
        $expected='sha256='.hash_hmac('sha256',$rawBody,$this->appSecret);
        return hash_equals($expected,$signature)?array('valid'=>true,'code'=>'verified'):array('valid'=>false,'code'=>'webhook_signature_invalid');
    }
}
