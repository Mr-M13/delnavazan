<?php
namespace Delnavazan\Platform\Integrations\Notifications;
use Delnavazan\Platform\Core\Application\NotificationCopyPort;
use Delnavazan\Platform\Core\Application\NotificationSupport;

/**
 * Copy registry supplied by deployment/application configuration. It stores no provider credentials and
 * renders only allowlisted {{variable_code}} placeholders from the already-frozen snapshot.
 */
final class ConfiguredNotificationCopy implements NotificationCopyPort {
    public function __construct(private array $definitions,private $versionResolver=null){}
    public function render(int $templateVersionId,string $channel,string $locale,array $parameters):?array{
        $key=$templateVersionId.':'.$channel.':'.$locale;
        $definition=$this->definitions[$key]??null;
        if(!is_array($definition)||!isset($definition['body']))return null;
        if(is_callable($this->versionResolver))$version=($this->versionResolver)($templateVersionId);
        else{$templates=new \Delnavazan\Platform\Core\Infrastructure\Repository\NotificationTemplateRepository();$version=$templates->version($templateVersionId);}
        if(!$version)return null;
        $subject=(string)($definition['subject']??'');$body=(string)$definition['body'];
        $subjectDigest=hash_hmac('sha256','template_copy:'.$subject,NotificationSupport::salt());
        $bodyDigest=hash_hmac('sha256','template_copy:'.$body,NotificationSupport::salt());
        if(!hash_equals((string)$version->subject_template_digest,$subjectDigest)||!hash_equals((string)$version->body_template_digest,$bodyDigest))return null;
        $render=function(string $text)use($parameters):string{
            return preg_replace_callback('/\{\{([a-z][a-z0-9_]{0,63})\}\}/',static function($m)use($parameters){
                if(!array_key_exists($m[1],$parameters))throw new \RuntimeException('template_variable_mismatch');
                return (string)$parameters[$m[1]];
            },$text);
        };
        try {
            return NotificationButtons::render((string)($definition['event_key']??''),$channel,$body,$render)
                +array('subject'=>$render($subject));
        } catch (NotificationTemplateValidationException $error) {
            return null;
        }
    }
}
