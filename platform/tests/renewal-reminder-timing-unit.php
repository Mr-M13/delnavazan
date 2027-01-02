<?php
$root=dirname(__DIR__);
require_once $root.'/src/Core/Application/EmergencySuspensionPolicy.php';
require_once $root.'/src/Core/Application/EmergencySuspensionService.php';
require_once $root.'/src/Integrations/RenewalReminderWorker.php';
require_once $root.'/src/Core/Support/CalendarPreference.php';
use Delnavazan\Platform\Integrations\RenewalReminderWorker;

function dzn_renewal_expect(?array $actual,?int $days,string $label):void{
    if($days===null){
        if($actual!==null)throw new RuntimeException('renewal timing should not remind: '.$label.' -> '.json_encode($actual));
        return;
    }
    $expected=array(
        14=>'renewal.reminder_14d.student',
        7=>'renewal.reminder_7d.student',
        0=>'renewal.reminder_due.student',
    );
    if(!isset($expected[$days])||$actual===null||(int)$actual['days']!==$days||(string)$actual['event_key']!==$expected[$days]){
        throw new RuntimeException('renewal timing mismatch: '.$label.' -> '.json_encode($actual));
    }
}

$intervals=RenewalReminderWorker::intervals();
if($intervals!==array(
    14=>'renewal.reminder_14d.student',
    7=>'renewal.reminder_7d.student',
    0=>'renewal.reminder_due.student',
))throw new RuntimeException('renewal intervals are not exactly 14/7/0');

$cases=array(
    array('2026-12-24 20:00:00','Asia/Tehran','2026-12-10',14,'Tehran local date is 14 days before the end'),
    array('2026-12-24 20:00:00','Asia/Tehran','2026-12-17',7,'Tehran local date is 7 days before the end'),
    array('2026-12-24 20:00:00','Asia/Tehran','2026-12-24',0,'Tehran local date is the end date'),
    array('2026-12-24 20:30:00','Asia/Tehran','2026-12-11',14,'occupied end crossing local midnight belongs to the next Tehran day'),
    array('2026-12-24 20:30:00','Asia/Tehran','2026-12-10',null,'the instructional end local day is not the reminder day after the buffer crosses midnight'),
    array('2026-12-24 21:00:00','Asia/Tehran','2026-12-11',14,'a UTC end after 20:30 belongs to the next Tehran day'),
    array('2026-12-24 21:00:00','Asia/Tehran','2026-12-24',null,'the previous local day is not a reminder day'),
    array('2026-12-24 20:00:00','UTC','2026-12-09',null,'15 days is not a reminder day'),
    array('2026-12-24 20:00:00','UTC','2026-12-11',null,'13 days is not a reminder day'),
    array('2026-12-24 20:00:00','UTC','2026-12-25',null,'a past end date is not a reminder day'),
    array('2026-12-24 20:00:00','Not/AZone','2026-12-10',14,'an invalid timezone falls back to UTC'),
    array('','UTC','2026-12-10',null,'an empty end date never reminds'),
    array('not-a-date','UTC','2026-12-10',null,'a malformed end date never reminds'),
    array('2026-12-24 20:00:00','','2026-12-10',14,'an empty timezone falls back to UTC'),
);
foreach($cases as [$end,$zone,$today,$days,$label]){
    dzn_renewal_expect(RenewalReminderWorker::intervalForTerm($end,$zone,$today),$days,$label);
}

// A U.S. daylight-saving transition must not shift the local calendar day count.
dzn_renewal_expect(RenewalReminderWorker::intervalForTerm('2026-03-15 04:00:00','America/New_York','2026-03-01'),14,'New York spring-forward window still counts 14 local days');
dzn_renewal_expect(RenewalReminderWorker::intervalForTerm('2026-11-01 04:00:00','America/New_York','2026-10-18'),14,'New York fall-back window still counts 14 local days');
dzn_renewal_expect(RenewalReminderWorker::intervalForTerm('2026-03-15 04:30:00','America/New_York','2026-03-01'),14,'New York spring-forward occupied-end window still counts 14 local days');
dzn_renewal_expect(RenewalReminderWorker::intervalForTerm('2026-11-01 04:30:00','America/New_York','2026-10-18'),14,'New York fall-back occupied-end window still counts 14 local days');

// The same instant can be 14 days away in one student timezone and not in another.
if(RenewalReminderWorker::intervalForTerm('2026-12-24 21:00:00','UTC','2026-12-10')===null)throw new RuntimeException('UTC date should be 14 days before the end');
if(RenewalReminderWorker::intervalForTerm('2026-12-24 21:00:00','Asia/Tehran','2026-12-10')!==null)throw new RuntimeException('Tehran date should not be 14 days before the end for this instant');

// An automatic or blank calendar follows the portal's Gregorian presentation instead of a locale.
$formatDate=new ReflectionMethod(RenewalReminderWorker::class,'formatDate');
$formatDate->setAccessible(true);
foreach(array('auto','') as $automatic){
    $rendered=(string)$formatDate->invoke(null,'2026-12-24 20:00:00','Asia/Tehran',$automatic);
    if(!str_contains($rendered,'December')||str_contains($rendered,'دی'))throw new RuntimeException('renewal calendar must stay Gregorian for an automatic preference');
}

// The fallback term end must use the canonical occupied lesson end (instructional end plus buffer)
// and preserve an explicit Term ends_at when recorded.
$workerSource=file_get_contents($root.'/src/Integrations/RenewalReminderWorker.php');
if(!str_contains($workerSource,'COALESCE(term.ends_at'))throw new RuntimeException('The reminder must preserve explicit Term ends_at precedence');
if(!str_contains($workerSource,'MAX(version.occupied_ends_at_utc)'))throw new RuntimeException('The renewal reminder must derive a fallback Term end from the occupied lesson end');
if(str_contains($workerSource,'MAX(version.ends_at_utc)'))throw new RuntimeException('The renewal reminder must not derive a fallback Term end from the instructional lesson end');

require __DIR__.'/renewal-reminder-scheduling-unit.php';

echo "renewal reminder timing unit passed\n";
