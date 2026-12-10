<?php
namespace Delnavazan\Platform\Integrations\Notifications;

/**
 * One read authority for an approved Meta template and the closed local event contract.
 *
 * Meta approval is external evidence: a template is usable only when the reviewed registry contract,
 * the event/locale pair and the last refreshed Meta status all agree. Nothing here invents a name,
 * guesses a positional order, or treats local configuration as approval.
 */
final class MetaWhatsAppTemplateAuthority {
    public const OPTION='dzn_meta_whatsapp_template_status';
    public const MAPPED='mapped';
    public const NOT_MAPPED='not_mapped';
    public const NOT_APPROVED='not_approved';
    public const AMBIGUOUS='ambiguous';
    public const CONTRACT_MISMATCH='contract_mismatch';
    public const NOT_ALLOWLISTED='not_allowlisted';

    public function __construct(private $settings=null){}

    /**
     * @return array{state:string,name:string,language:string,variable_order:string[],reason:string,row:?object}
     */
    public function resolve(string $eventKey,string $locale):array{
        $definition=MetaWhatsAppTemplateRegistry::definition($eventKey);
        $language=self::providerLanguage($locale);
        if($definition===null||$language===null)return $this->result(self::NOT_ALLOWLISTED,'','','','This event is not on the reviewed WhatsApp allowlist.',null);
        $name=MetaWhatsAppTemplateRegistry::nameForEvent($eventKey,$locale);
        if($name===null)return $this->result(self::CONTRACT_MISMATCH,'','','','The reviewed Meta template name could not be resolved.',null);
        $evidence=$this->templateEvidence($name,$language);
        if($evidence===null)return $this->result(self::NOT_MAPPED,$name,$language,'','The reviewed Meta template has not been refreshed from Meta.',null);
        $status=strtoupper((string)$evidence['status']);
        if($status==='REJECTED'||$status==='DISABLED'||$status==='PAUSED')return $this->result(self::NOT_APPROVED,$name,$language,'','Meta reports the template as '.$status.'.',null);
        if($status!=='APPROVED')return $this->result(self::NOT_APPROVED,$name,$language,'','Meta has not approved the template yet ('.$status.').',null);
        $reportedCategory=strtoupper((string)$evidence['category']);
        $acceptedCategories=array_map('strtoupper',(array)($definition['accepted_categories']??array($definition['category'])));
        if(!in_array($reportedCategory,$acceptedCategories,true)){
            return $this->result(self::CONTRACT_MISMATCH,$name,$language,'','Meta reports the template category as '.(string)$evidence['category'].'; the reviewed contract requires '.implode(' or ',$acceptedCategories).'.',null);
        }
        if($evidence['parameter_count']!==count($definition['variable_order'])){
            return $this->result(self::CONTRACT_MISMATCH,$name,$language,'','The approved Meta body has '.$evidence['parameter_count'].' parameters; the local event requires '.count($definition['variable_order']).'.',null);
        }
        $row=(object)array('provider'=>'meta','name'=>$name,'language'=>$language,'status'=>$status,'last_verified_at'=>$evidence['verified_at']);
        return $this->result(self::MAPPED,$name,$language,array_values($definition['variable_order']),'',$row);
    }

    /** Read-only evidence for one reviewed template, or null when no refresh has recorded it. */
    /** @return array{status:string,parameter_count:int,category:string,verified_at:string}|null */
    public function templateEvidence(string $name,string $language):?array{
        $all=$this->all();$row=$all[$name.'|'.$language]??null;
        if(!is_array($row))return null;
        return array(
            'status'=>(string)($row['status']??''),
            'parameter_count'=>(int)($row['parameter_count']??-1),
            'category'=>(string)($row['category']??''),
            'verified_at'=>(string)($row['verified_at']??''),
        );
    }
    /** @return array<string,array{status:string,parameter_count:int,category:string,verified_at:string}> */
    public function all():array{
        if(!function_exists('get_option'))return array();
        $saved=get_option(self::OPTION,array());
        return is_array($saved)?$saved:array();
    }

    /** Every refreshed row for one event, used by the WhatsApp editor and readiness panel. */
    /** @return array<int,array<string,mixed>> */
    public function evidence(string $eventKey,string $locale):array{
        $rows=array();
        foreach(MetaWhatsAppTemplateRegistry::LANGUAGES as $candidate=>$language){
            $name=MetaWhatsAppTemplateRegistry::nameForEvent($eventKey,$candidate);
            if($name===null)continue;
            $evidence=$this->templateEvidence($name,$language);
            if($evidence===null)continue;
            $rows[]=array_merge($evidence,array('name'=>$name,'language'=>$language,'last_verified_at'=>$evidence['verified_at']));
        }
        return $rows;
    }

    /** Replace the complete refreshed evidence set; the discovery service owns the write. */
    public function store(array $templates):void{
        if(function_exists('update_option'))update_option(self::OPTION,$templates,false);
    }
    public function reset():void{
        if(function_exists('delete_option'))delete_option(self::OPTION);
    }

    /** Meta's language code for a WordPress locale, or null when the locale has no reviewed template. */
    public static function providerLanguage(string $locale):?string{
        return MetaWhatsAppTemplateRegistry::language($locale);
    }

    private function result(string $state,string $name,string $language,$order,string $reason,?object $row):array{
        return array('state'=>$state,'name'=>$name,'language'=>$language,'variable_order'=>is_array($order)?array_values($order):array(),'reason'=>$reason,'row'=>$row);
    }
}
