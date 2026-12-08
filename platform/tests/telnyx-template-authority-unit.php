<?php
$root=dirname(__DIR__);
$GLOBALS['wpdb']=(object)array('prefix'=>'wp_');
require_once $root.'/src/Core/Infrastructure/Repository/NotificationProviderRepository.php';
require_once $root.'/src/Integrations/Notifications/NotificationCatalogue.php';
require_once $root.'/src/Integrations/Notifications/TelnyxTemplateRegistry.php';
require_once $root.'/src/Integrations/Notifications/TelnyxTemplateAuthority.php';

use Delnavazan\Platform\Core\Infrastructure\Repository\NotificationProviderRepository;
use Delnavazan\Platform\Integrations\Notifications\TelnyxTemplateAuthority;
use Delnavazan\Platform\Integrations\Notifications\TelnyxTemplateRegistry;

final class DznTemplateAuthorityRepository extends NotificationProviderRepository {
    /** @param object[] $rows */
    public function __construct(private array $rows){}
    public function templatesForEvent(string $provider,string $eventKey,string $language):array{
        return array_values(array_filter($this->rows,static fn(object $row):bool=>(string)$row->provider===$provider&&(string)$row->event_key===$eventKey&&(string)$row->language===$language));
    }
    public function templateByName(string $provider,string $name,string $language):?object{
        foreach($this->rows as $row)if((string)$row->provider===$provider&&(string)$row->template_name===$name&&(string)$row->language===$language)return $row;
        return null;
    }
}

$row=static function(string $name,array $definition,string $status='APPROVED',?string $order=null,string $category='UTILITY'):object{
    return (object)array(
        'provider'=>'telnyx','template_name'=>$name,'language'=>'fa','status'=>$status,'category'=>$category,
        'event_key'=>$definition['event_key'],'audience'=>$definition['audience'],
        'variable_order'=>$order??implode(',',$definition['variable_order']),'last_verified_at'=>'2026-11-01 00:00:00',
    );
};
$name='delnavazan_teacher_new_booking_v2_fa';
$definition=TelnyxTemplateRegistry::definitions()[$name];
$authority=new TelnyxTemplateAuthority(new DznTemplateAuthorityRepository(array($row($name,$definition))));
$resolved=$authority->resolve($definition['event_key'],'fa-IR');
if($resolved['state']!==TelnyxTemplateAuthority::MAPPED||$resolved['name']!==$name||$resolved['variable_order']!==$definition['variable_order'])throw new RuntimeException('approved registry mapping did not resolve: '.$name);

$definition=TelnyxTemplateRegistry::definitions()['delnavazan_teacher_new_booking_v2_fa'];
$pending=new TelnyxTemplateAuthority(new DznTemplateAuthorityRepository(array($row('delnavazan_teacher_new_booking_v2_fa',$definition,'PENDING'))));
if($pending->resolve($definition['event_key'],'fa-IR')['state']!==TelnyxTemplateAuthority::NOT_APPROVED)throw new RuntimeException('pending provider mapping must fail closed');
$ambiguous=new TelnyxTemplateAuthority(new DznTemplateAuthorityRepository(array($row('delnavazan_teacher_new_booking_v2_fa',$definition),$row('delnavazan_teacher_new_booking_v2_fa',$definition))));
$ambiguousResult=$ambiguous->resolve($definition['event_key'],'fa-IR');
if($ambiguousResult['state']!==TelnyxTemplateAuthority::AMBIGUOUS)throw new RuntimeException('ambiguous approved mappings must fail closed');
if(!str_contains($ambiguousResult['reason'],'delnavazan_teacher_new_booking_v2_fa'))throw new RuntimeException('the ambiguity reason must name the templates that claim the event');

/* A retired template pruned at Telnyx keeps the event_key it was discovered with. It is not a
 * second claim on the event: only the name the closed registry registers for it can map, so the
 * stale record must neither block delivery nor hide the registered template. */
$intro=TelnyxTemplateRegistry::definitions()['delnavazan_intro_confirmed_v4_fa'];
$retired=$row('delnavazan_intro_confirmed_v2_fa',$intro);
$current=$row('delnavazan_intro_confirmed_v4_fa',$intro);
$renamed=new TelnyxTemplateAuthority(new DznTemplateAuthorityRepository(array($retired,$current)));
$renamedResult=$renamed->resolve($intro['event_key'],'fa-IR');
if($renamedResult['state']!==TelnyxTemplateAuthority::MAPPED||$renamedResult['name']!=='delnavazan_intro_confirmed_v4_fa')throw new RuntimeException('a retired provider record must not make the registered template ambiguous');
$orphan=new TelnyxTemplateAuthority(new DznTemplateAuthorityRepository(array($retired)));
if($orphan->resolve($intro['event_key'],'fa-IR')['state']!==TelnyxTemplateAuthority::CONTRACT_MISMATCH)throw new RuntimeException('an unregistered provider record must never map an event on its own');
$mismatch=new TelnyxTemplateAuthority(new DznTemplateAuthorityRepository(array($row('delnavazan_teacher_new_booking_v2_fa',$definition,'APPROVED','teacher,student,course,when'))));
if($mismatch->resolve($definition['event_key'],'fa-IR')['state']!==TelnyxTemplateAuthority::CONTRACT_MISMATCH)throw new RuntimeException('variable-order mismatch must fail closed');
$cleared=$row('delnavazan_teacher_new_booking_v2_fa',$definition);$cleared->event_key=null;$cleared->variable_order='';
$clearedAuthority=new TelnyxTemplateAuthority(new DznTemplateAuthorityRepository(array($cleared)));
if($clearedAuthority->resolve($definition['event_key'],'fa-IR')['state']!==TelnyxTemplateAuthority::CONTRACT_MISMATCH)throw new RuntimeException('discovery-cleared event mapping must not fall back to a manual option');
$missing=new TelnyxTemplateAuthority(new DznTemplateAuthorityRepository(array()));
if($missing->resolve($definition['event_key'],'fa-IR')['state']!==TelnyxTemplateAuthority::NOT_MAPPED)throw new RuntimeException('missing provider mapping must remain not mapped');

// The owner authorised one named service reminder to use a Marketing provider row: the
// relationship already exists and the message is a reminder of it, not a purchase prompt.
$surveyDefinition=TelnyxTemplateRegistry::definitions()['delnavazan_enrolment_followup_v3_fa'];
$marketing=new TelnyxTemplateAuthority(new DznTemplateAuthorityRepository(array($row('delnavazan_enrolment_followup_v3_fa',$surveyDefinition,'APPROVED',null,'MARKETING'))));
$resolved=$marketing->resolve('post_intro.survey.student','fa-IR')['state'];
if($resolved!==TelnyxTemplateAuthority::MAPPED)throw new RuntimeException('the named service reminder may map a marketing provider row: '.$resolved);
// Every other event keeps the Utility requirement.
$other=new TelnyxTemplateAuthority(new DznTemplateAuthorityRepository(array($row('delnavazan_teacher_new_booking_v2_fa',$definition,'APPROVED',null,'MARKETING'))));
$refused=$other->resolve($definition['event_key'],'fa-IR')['state'];
if($refused!==TelnyxTemplateAuthority::CONTRACT_MISMATCH)throw new RuntimeException('a marketing provider row must stay refused for every other event: '.$refused);
echo "Telnyx template authority unit passed\n";
