<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney;
use Delnavazan\Platform\Integrations\Notifications\DelnavazanEmailRenderer;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\NotificationChannelPolicy;
use Delnavazan\Platform\Integrations\Notifications\NotificationCopyResolver;

/**
 * Delivery for the direct-Term payment-link notification.
 *
 * The approved channel policy declares this financial event on both website and email. The website
 * notice is recorded in the student's portal inbox; the email is rendered from the canonical
 * catalogue/published copy and handed to the site mail transport. The return value keeps the
 * lifecycle states distinct: `generated` (copy/notice created), `queued` (no background queue is
 * used for this synchronous operator action), `dispatched` (site mail accepted hand-off) and
 * `confirmed` (a verified provider receipt; WordPress mail provides none, so it stays false).
 * Portal availability is never reported as a read or a provider delivery confirmation.
 */
final class DirectTermPaymentLinkDeliveryService {
    public const EVENT_KEY='direct_term.payment_link.student';
    public const SOURCE_KIND='direct_term_offer';
    public const LEGACY_SOURCE_KIND='direct_term';
    /** @var callable(string,string,string,array):bool */
    private $mailer;
    /** @var callable(string,string):bool */
    private $policyAllows;

    public function __construct(?callable $mailer=null,?callable $policyAllows=null){
        $this->mailer=$mailer??static function(string $to,string $subject,string $body,array $options=array()):bool{
            if(class_exists(DelnavazanEmailRenderer::class))return DelnavazanEmailRenderer::send($to,$subject,$body,$options);
            return function_exists('wp_mail')?(bool)wp_mail($to,$subject,$body):false;
        };
        $this->policyAllows=$policyAllows??static function(string $eventKey,string $channel):bool{
            if(class_exists(NotificationChannelPolicy::class))return NotificationChannelPolicy::allows($eventKey,$channel);
            return true;
        };
    }

    /**
     * @param array<string,mixed> $offer
     * @return array<string,mixed>
     */
    public function deliver(int $studentId,object $term,array $offer,int $offerId,string $portalUrl,string $now,string $requestKey):array{
        $variables=array(
            'term_reference'=>(string)($term->reference_code??''),
            'amount'=>PricingMoney::format((int)($offer['amount_due_minor']??0),(string)($offer['currency']??''),true),
            'portal_url'=>$portalUrl,
        );
        $portalState='failed';
        $portalId=null;
        $supersedeState='not_required';
        $superseded=null;
        try{
            if(($this->policyAllows)(self::EVENT_KEY,'website')){
                $portalId=PortalNotificationRecorder::student($studentId,self::EVENT_KEY,self::SOURCE_KIND,$offerId,$variables,$portalUrl,true);
                if($portalId!==null){
                    $portalState='generated';
                    $termId=(int)($term->id??0);
                    $priorSources=$this->priorNoticeSources($termId,$offerId);
                    try{
                        $attempted=false;
                        $supersededCount=0;
                        if($priorSources!==array()){
                            $attempted=true;
                            $supersededCount+=PortalNotificationRecorder::expireStudentEventSources(self::EVENT_KEY,$studentId,self::SOURCE_KIND,$priorSources,true);
                        }
                        if($termId>0&&$termId!==$offerId){
                            // Pre-deploy notices used source_kind=direct_term with the Term id. They
                            // live in a separate namespace from offer-scoped notices, so an offer id
                            // can never collide with another Term's legacy Term-id source.
                            $attempted=true;
                            $supersededCount+=PortalNotificationRecorder::expireStudentEventSources(self::EVENT_KEY,$studentId,self::LEGACY_SOURCE_KIND,array($termId),true);
                        }
                        if($attempted){
                            $superseded=$supersededCount;
                            $supersedeState='superseded';
                        }
                    }catch(\Throwable){
                        $supersedeState='failed';
                        $superseded=null;
                    }
                }
            }else{
                $portalState='skipped_policy';
            }
        }catch(\Throwable){
            $portalState='failed';
        }

        $emailState='not_attempted';
        $emailGenerated=false;
        $emailDispatched=false;
        $emailLocale=class_exists(NotificationCatalogue::class)?NotificationCatalogue::normaliseLocale(''):'fa-IR';
        if(!($this->policyAllows)(self::EVENT_KEY,'email')){
            $emailState='skipped_policy';
        }else{
            $recipient=$this->studentRecipient($studentId);
            if($recipient===null){
                $emailState='skipped_unresolved';
            }else{
                $emailLocale=$recipient['locale'];
                $copy=$this->emailCopy($emailLocale,$variables);
                if($copy===null){
                    $emailState='render_failed';
                }else{
                    $emailGenerated=true;
                    try{
                        $accepted=(bool)($this->mailer)($recipient['email'],(string)$copy['subject'],(string)$copy['body'],array(
                            'locale'=>$emailLocale,
                            'audience'=>'student',
                            'button_parts'=>$copy['button_parts']??null,
                            'cta'=>array('url'=>$portalUrl,'label'=>$emailLocale==='en'?'Open your account':'رفتن به حساب کاربری'),
                        ));
                        $emailDispatched=$accepted;
                        $emailState=$accepted?'dispatched':'failed';
                    }catch(\Throwable){
                        $emailState='failed';
                    }
                }
            }
        }

        $portalGenerated=$portalState==='generated';
        if($supersedeState==='failed')$overall='partial';
        elseif($portalGenerated&&$emailDispatched)$overall='dispatched';
        elseif($portalGenerated||$emailDispatched)$overall=in_array($portalState,array('failed'),true)||in_array($emailState,array('failed','render_failed'),true)?'partial':'generated';
        else $overall='failed';
        return array(
            'recorded'=>$portalGenerated,
            'state'=>$overall,
            'generated'=>array('portal'=>$portalGenerated,'email'=>$emailGenerated),
            'queued'=>array('portal'=>false,'email'=>false),
            'dispatched'=>array('portal'=>false,'email'=>$emailDispatched),
            'confirmed'=>array('portal'=>false,'email'=>false),
            'portal'=>array('channel'=>'website','state'=>$portalState,'notification_id'=>$portalId,'supersede_state'=>$supersedeState,'superseded'=>$superseded),
            'email'=>array('channel'=>'email','state'=>$emailState,'handoff_accepted'=>$emailDispatched,'provider'=>'wordpress_mail','locale'=>$emailLocale),
            'as_of'=>$now,
        );
    }

    /** Human-readable status for the operator notice; never claims confirmed delivery. */
    public static function operatorSummary(array $delivery):string{
        $portal=(string)($delivery['portal']['state']??'failed');
        $portalText=match($portal){
            'generated'=>'Portal notice recorded',
            'skipped_policy'=>'Portal notice skipped by channel policy',
            default=>'Portal notice not recorded',
        };
        $supersede=(string)($delivery['portal']['supersede_state']??'not_required');
        if($supersede==='failed')$portalText.='; earlier notices could not be superseded (portal_notification_supersede_failed)';
        elseif($supersede==='superseded'&&isset($delivery['portal']['superseded']))$portalText.='; earlier notices superseded: '.(int)$delivery['portal']['superseded'];
        $email=(string)($delivery['email']['state']??'failed');
        $emailText=match($email){
            'dispatched'=>'email handed to the site mail transport (delivery not confirmed)',
            'failed'=>'email handoff failed',
            'skipped_policy'=>'email skipped by channel policy',
            'skipped_unresolved'=>'email not sent (no usable Student email)',
            'render_failed'=>'email not sent (copy could not be rendered)',
            default=>'email not attempted',
        };
        return $portalText.'; '.$emailText.'.';
    }

    /**
     * Earlier offer-scoped notices for this Term (new source_kind namespace).
     *
     * Legacy direct_term source ids are Term ids and are expired separately under
     * LEGACY_SOURCE_KIND so numeric id collisions between offers and other Terms cannot hide an
     * unrelated Term's active notice.
     *
     * @return int[]
     */
    private function priorNoticeSources(int $termId,int $keepOfferId):array{
        if($termId<1)return array();
        global $wpdb;
        $ids=array_map('intval',(array)$wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}dzn_commercial_offers WHERE anchor_term_id=%d",
            $termId
        )));
        $ids=array_values(array_unique(array_filter($ids,static fn(int $id):bool=>$id>0&&$id!==$keepOfferId)));
        return $ids;
    }

    /** @return array{email:string,locale:string}|null */
    private function studentRecipient(int $studentId):?array{
        global $wpdb;
        $row=$wpdb->get_row($wpdb->prepare(
            "SELECT email,locale FROM {$wpdb->prefix}dzn_students WHERE id=%d AND status='active' AND archived_at IS NULL LIMIT 1",
            $studentId
        ));
        if(!is_object($row))return null;
        $email=trim((string)($row->email??''));
        if($email===''||!is_email($email))return null;
        $locale=NotificationCatalogue::normaliseLocale((string)($row->locale??''));
        return array('email'=>$email,'locale'=>$locale);
    }

    /**
     * @param array<string,string> $variables
     * @return array<string,mixed>|null
     */
    private function emailCopy(string $locale,array $variables):?array{
        if(!class_exists(NotificationCatalogue::class))return null;
        $default=NotificationCatalogue::exactCopy(self::EVENT_KEY,'email',$locale);
        if(!is_array($default)||trim((string)($default['body']??''))==='')return null;
        $replace=static function(string $text)use($variables):string{
            return (string)preg_replace_callback('/\{\{([a-z][a-z0-9_]{0,63})\}\}/',static function(array $match)use($variables):string{
                return array_key_exists($match[1],$variables)?(string)$variables[$match[1]]:'';
            },$text);
        };
        $fallback=array('subject'=>$replace((string)($default['subject']??'')),'body'=>$replace((string)$default['body']));
        if(trim($fallback['subject'])===''||trim($fallback['body'])==='')return null;
        if(!class_exists(NotificationCopyResolver::class))return $fallback;
        try{
            $resolved=NotificationCopyResolver::email(self::EVENT_KEY,$locale,$variables,$fallback);
            if(is_array($resolved)&&trim((string)($resolved['subject']??''))!==''&&trim((string)($resolved['body']??''))!=='')return $resolved;
        }catch(\Throwable){
        }
        return $fallback;
    }
}
