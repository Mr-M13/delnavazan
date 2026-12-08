<?php
namespace Delnavazan\Platform\Integrations\Notifications;

use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationProviderRepository;

/**
 * One read authority for an approved Telnyx/Meta template and its local event contract.
 *
 * Discovery is provider evidence, but it is usable only when exactly one approved row agrees with
 * the closed registry, catalogue audience and variable order.  Both the transport adapter and the
 * administration projection use this resolver so they cannot disagree about readiness.
 */
final class TelnyxTemplateAuthority {
    public const MAPPED='mapped';
    public const NOT_MAPPED='not_mapped';
    public const NOT_APPROVED='not_approved';
    public const AMBIGUOUS='ambiguous';
    public const CONTRACT_MISMATCH='contract_mismatch';
    /**
     * The owner confirmed these events are service reminders on a relationship the Student or
     * Teacher already entered, so a provider row Meta classifies as MARKETING may be used for
     * exactly these events. Every other event still requires a Utility row.
     */
    private const MARKETING_EVENTS=array('post_intro.survey.student');

    public function __construct(private NotificationProviderRepository $repository){}

    /** @return array{state:string,name:string,language:string,variable_order:string[],row:?object,reason:string} */
    public function resolve(string $eventKey,string $locale):array{
        $language=self::providerLanguage($locale);
        $rows=$this->repository->templatesForEvent('telnyx',$eventKey,$language);
        $approved=array_values(array_filter($rows,static fn(object $row):bool=>strtoupper((string)($row->status??''))==='APPROVED'));
        // Only a name the closed registry registers for this event may claim it. A record left
        // behind by a retired or provider-pruned template keeps the event_key it was discovered
        // with, and counting it here would make the event read as ambiguous forever after a
        // rename. Such a record can never become the mapping anyway: its definition is absent, so
        // the contract check below would refuse it. Ambiguity stays ambiguous between two
        // registered names, which the registry does not currently allow.
        $claiming=array_values(array_filter($approved,static function(object $row)use($eventKey):bool{
            $definition=TelnyxTemplateRegistry::definitionForName((string)($row->template_name??''));
            return $definition!==null&&(string)($definition['event_key']??'')===$eventKey;
        }));
        if(count($claiming)>1)return self::result(self::AMBIGUOUS,'','','',null,'Multiple approved provider templates claim the same event and language: '.implode(', ',array_map(static fn(object $row):string=>(string)($row->template_name??''),$claiming)).'.');
        if($claiming===array()){
            if($rows!==array()&&$approved===array())return self::result(self::NOT_APPROVED,'','','',null,'The discovered provider template is not approved.');
            // Discovery deliberately clears event_key when provider variables do not match the
            // registry. Look up the one registered provider name as well, otherwise that invalid
            // evidence could be mistaken for "not discovered" and a manual option could override it.
            $expectedName=TelnyxTemplateRegistry::nameForEvent($eventKey);
            $named=$expectedName===null?null:$this->repository->templateByName('telnyx',$expectedName,$language);
            if($named!==null){
                if(strtoupper((string)($named->status??''))!=='APPROVED')return self::result(self::NOT_APPROVED,(string)$named->template_name,(string)$named->language,array(),$named,'The discovered provider template is not approved.');
                return self::result(self::CONTRACT_MISMATCH,(string)$named->template_name,(string)$named->language,self::order((string)($named->variable_order??'')),$named,'The approved provider template does not match the local event contract.');
            }
            if($approved!==array()){
                $stale=$approved[0];
                return self::result(self::CONTRACT_MISMATCH,(string)($stale->template_name??''),(string)($stale->language??''),self::order((string)($stale->variable_order??'')),$stale,'The approved provider template is not registered for this notification event.');
            }
            return self::result(self::NOT_MAPPED,'','','',null,'No approved provider template is mapped.');
        }
        $row=$claiming[0];
        $name=trim((string)($row->template_name??''));
        $definition=TelnyxTemplateRegistry::definitionForName($name);
        $event=NotificationCatalogue::get($eventKey);
        $order=self::order((string)($row->variable_order??''));
        $expected=is_array($definition)?array_values((array)($definition['variable_order']??array())):array();
        $available=$event===null?array():NotificationCatalogue::variables($eventKey);
        // Transactional Delnavazan events may only use Meta/Telnyx Utility templates. Marketing
        // templates are never eligible for account, operational or financial notices, even when
        // their names and placeholder counts happen to match.
                $category=strtoupper(trim((string)($row->category??'')));
        // Transactional events may only use a Utility row, except the named service reminders
        // whose relationship already exists; those may use a Marketing row.
        $utility=$category==='UTILITY';
        $marketingAllowed=$category==='MARKETING'&&in_array($eventKey,self::MARKETING_EVENTS,true);
        $valid=($utility||$marketingAllowed)
            &&$definition!==null
            &&$event!==null
            &&(string)($definition['event_key']??'')===$eventKey
            &&(string)($row->event_key??'')===$eventKey
            &&(string)($definition['audience']??'')===(string)($event['audience']??'')
            &&(string)($row->audience??'')===(string)($event['audience']??'')
            &&(string)($row->language??'')===$language
            &&$order!==array()
            &&$order===$expected
            &&array_diff($order,$available)===array();
        if(!$valid){
            $reason=$utility?'The approved provider template does not match the local event contract.':'The provider template is not a Utility template and cannot be used for transactional delivery.';
            return self::result(self::CONTRACT_MISMATCH,$name,(string)($row->language??''),$order,$row,$reason);
        }
        return self::result(self::MAPPED,$name,$language,$order,$row,'');
    }

    /**
     * Read-only provider evidence for one event/locale, including candidates that are not usable.
     *
     * `resolve()` deliberately reports only whether a template is mapped; the administration needs
     * the discovered name, status, parameter order and static text even when the answer is no. A
     * contract-invalid row is discovered by its registered name because discovery clears `event_key`
     * when the variable count does not match.
     *
     * @return array<int,array{name:string,language:string,status:string,category:string,event_key:string,audience:string,variable_order:string[],template_text:string,last_verified_at:string}>
     */
    public function evidence(string $eventKey,string $locale):array{
        $language=self::providerLanguage($locale);
        $rows=$this->repository->templatesForEvent('telnyx',$eventKey,$language);
        $expectedName=$language===TelnyxTemplateRegistry::LANGUAGE?TelnyxTemplateRegistry::nameForEvent($eventKey):null;
        if($expectedName!==null){
            $named=$this->repository->templateByName('telnyx',$expectedName,$language);
            if($named!==null&&!in_array((int)$named->id,array_map(static fn(object $row):int=>(int)$row->id,$rows),true))$rows[]=$named;
        }
        $out=array();
        foreach($rows as $row){
            $out[]=array(
                'name'=>(string)($row->template_name??''),'language'=>(string)($row->language??''),
                'status'=>strtoupper((string)($row->status??'')),'category'=>(string)($row->category??''),
                'event_key'=>(string)($row->event_key??''),'audience'=>(string)($row->audience??''),
                'variable_order'=>self::order((string)($row->variable_order??'')),
                'template_text'=>(string)($row->template_text??''),
                'last_verified_at'=>(string)($row->last_verified_at??''),
            );
        }
        return $out;
    }

    public static function providerLanguage(string $locale):string{
        $locale=NotificationCatalogue::normaliseLocale($locale);
        return str_starts_with(strtolower($locale),'fa')?TelnyxTemplateRegistry::LANGUAGE:$locale;
    }

    /** @return string[] */
    private static function order(string $value):array{return array_values(array_filter(array_map('trim',explode(',',$value)),static fn(string $code):bool=>$code!==''));}

    /** @param string[]|string $order */
    private static function result(string $state,string $name,string $language,$order,?object $row,string $reason):array{
        return array('state'=>$state,'name'=>$name,'language'=>$language,'variable_order'=>is_array($order)?array_values($order):array(),'row'=>$row,'reason'=>$reason);
    }
}
