<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/**
 * Pure presentation projection: one effective golden-hour policy, expressed only
 * in the Teacher's local calendar and timezone.
 *
 * This class neither calculates pay nor reads configuration. The caller supplies
 * the policy resolved by the finance authority. Intervals are split and clipped
 * into Teacher-local days so a window can cross midnight or a daylight-saving
 * transition without exposing the academy/policy clock to the Teacher.
 */
final class GoldenHourTeacherWindowProjection {
    /**
     * @param array<string,mixed> $policy Resolved policy from GoldenHourPolicyService::resolveAt().
     * @return array{
     *   state:string,enabled:bool,percentage:float,percentage_label:string,
     *   timezone:string,timezone_label:string,has_windows:bool,days:list<array<string,mixed>>
     * }
     */
    public static function forPolicy(array $policy,string $teacherTimezone,?\DateTimeImmutable $start=null,int $days=7,bool $bonusOnly=true):array{
        $teacherZone=self::zone($teacherTimezone);
        $policyTimezone=trim((string)($policy['timezone']??''));
        $policyZone=self::zone($policyTimezone);
        if($teacherZone===null||$policyZone===null){
            return self::result('unavailable',$policy,$teacherTimezone,'',self::bands(array()),array());
        }
        $enabled=!empty($policy['enabled']);
        $periods=self::periods($policy,$policyTimezone);
        $weekdays=array_values(array_unique(array_map('intval',(array)($policy['weekdays']??array(1,2,3,4,5,6,7)))));
        if($weekdays===array())$weekdays=array(1,2,3,4,5,6,7);
        // The current editor stores one row per weekday group in `rules`. Honour every row that its
        // identical-window successor has not replaced, so a superseded row is never displayed beside
        // the row that replaced it. The legacy weekday/period fields only describe the first row.
        $rules=is_array($policy['rules']??null)?GoldenHourRule::collapseSuccessors(array_values(array_filter($policy['rules'],'is_array'))):array();
        $ruleSets=array();
        if($rules!==array()){
            foreach($rules as$rule){
                $ruleWeekdays=array_values(array_unique(array_map('intval',(array)($rule['weekdays']??$weekdays))));
                if($ruleWeekdays===array())$ruleWeekdays=$weekdays;
                $ruleStart=trim((string)($rule['start']??''));
                $ruleEnd=trim((string)($rule['end']??''));
                // The same validated window shape the pay calculator reads. A row that cannot name a
                // real window is not presented as one, and it is never reinterpreted here.
                if(!GoldenHourWindowDefinition::complete(array('weekdays'=>$ruleWeekdays,'timezone'=>$policyTimezone,'start'=>$ruleStart,'end'=>$ruleEnd,'bonus_basis_points'=>(int)($rule['bonus_basis_points']??0))))continue;
                $ruleSets[]=array(
                    'weekdays'=>$ruleWeekdays,
                    'periods'=>array(array('start'=>$ruleStart,'end'=>$ruleEnd)),
                    'basis_points'=>(int)($rule['bonus_basis_points']??0),
                );
            }
        }elseif($periods!==array()){
            $ruleSets[]=array('weekdays'=>$weekdays,'periods'=>$periods,'basis_points'=>(int)($policy['bonus_basis_points']??0));
        }
        // Enablement and the headline rate follow the same rows the Teacher is shown and pay reads:
        // a 0% first row must not hide a later paying row, and a mixed set is a range, never a mean.
        $bands=self::bands($ruleSets);
        if($bonusOnly&&(!$enabled||$bands['max']===null)){
            return self::result('inactive',$policy,$teacherTimezone,$policyTimezone,$bands,array());
        }
        if($ruleSets===array()){
            return self::result('active',$policy,$teacherTimezone,$policyTimezone,$bands,array());
        }
        $start=$start!==null?$start->setTimezone($teacherZone):new \DateTimeImmutable('today',$teacherZone);
        $start=$start->setTime(0,0,0);
        $dayCount=max(1,min(14,$days));
        $out=array();
        for($offset=0;$offset<$dayCount;$offset++){
            $localDate=$start->modify('+'.$offset.' days');
            $dayStart=$localDate;
            $dayEnd=$localDate->modify('+1 day');
            $intervals=array();
            $policyDateBase=$localDate->setTimezone($policyZone)->setTime(0,0,0);
            // Policy dates immediately around the Teacher-local day cover midnight crossings.
            for($policyOffset=-1;$policyOffset<=1;$policyOffset++){
                $policyDate=$policyDateBase->modify('+'.$policyOffset.' days');
                foreach($ruleSets as$set){
                    if(!in_array((int)$policyDate->format('N'),$set['weekdays'],true))continue;
                    foreach($set['periods'] as$period){
                        // The same resolver the pay calculator uses, so a spring-forward gap cannot
                        // project a window that will never pay and the repeated hour is anchored once.
                        foreach(GoldenHourWindowResolver::forLocalDate($policyDate->format('Y-m-d'),(string)$period['start'],(string)$period['end'],$policyZone)as$resolved){
                            $clipStart=(new \DateTimeImmutable('@'.$resolved['start']))->setTimezone($teacherZone);
                            $clipEnd=(new \DateTimeImmutable('@'.$resolved['end']))->setTimezone($teacherZone);
                            if($clipEnd<=$dayStart||$clipStart>=$dayEnd)continue;
                            if($clipStart<$dayStart)$clipStart=$dayStart;
                            if($clipEnd>$dayEnd)$clipEnd=$dayEnd;
                            if($clipEnd<=$clipStart)continue;
                            $intervals[]=array('start'=>$clipStart,'end'=>$clipEnd,'basis_points'=>(int)$set['basis_points']);
                        }
                    }
                }
            }
            usort($intervals,static fn(array $left,array $right):int=>$left['start']<=>$right['start']);
            $merged=array();
            foreach($intervals as$interval){
                $last=count($merged)-1;
                if($last>=0&&$interval['start']<=$merged[$last]['end']&&(int)$interval['basis_points']===(int)$merged[$last]['basis_points']){
                    if($interval['end']>$merged[$last]['end'])$merged[$last]['end']=$interval['end'];
                }else{
                    $merged[]=$interval;
                }
            }
            $localIntervals=array();
            foreach($merged as$interval){
                $minutes=max(0,(int)round(($interval['end']->getTimestamp()-$interval['start']->getTimestamp())/60));
                if($minutes<1)continue;
                $localIntervals[]=array(
                    'start'=>$interval['start']->format('H:i'),
                    'end'=>$interval['end']->format('H:i'),
                    'label'=>$interval['start']->format('H:i').'–'.$interval['end']->format('H:i'),
                    'minutes'=>$minutes,
                    'percentage'=>((int)($interval['basis_points']??0))/100,
                    'percentage_label'=>self::percentageLabel((int)($interval['basis_points']??0)),
                );
            }
            $out[]=array(
                'date'=>$localDate->format('Y-m-d'),
                'weekday'=>(int)$localDate->format('N'),
                'has_window'=>$localIntervals!==array(),
                'intervals'=>$localIntervals,
                'total_minutes'=>array_sum(array_map(static fn(array $interval):int=>(int)$interval['minutes'],$localIntervals)),
            );
        }
        return self::result('active',$policy,$teacherTimezone,$policyTimezone,$bands,$out);
    }

    private static function result(string $state,array $policy,string $teacherTimezone,string $policyTimezone,array $bands,array $days):array{
        $hasWindows=false;
        foreach($days as$day)if(!empty($day['has_window'])){$hasWindows=true;break;}
        $rates=(array)($bands['rates']??array());
        $single=count($rates)===1?(int)$rates[0]:null;
        return array(
            'state'=>$state,
            'enabled'=>!empty($policy['enabled']),
            'percentage'=>$single!==null?$single/100:null,
            'percentage_label'=>self::bandsLabel($rates),
            'percentage_min'=>$rates!==array()?((int)$rates[0])/100:null,
            'percentage_max'=>$rates!==array()?((int)$rates[count($rates)-1])/100:null,
            'percentage_mixed'=>count($rates)>1,
            'timezone'=>$teacherTimezone,
            'timezone_label'=>$teacherTimezone,
            'policy_timezone'=>$policyTimezone,
            'label'=>(string)($policy['label']??''),
            'configured'=>!empty($policy['configured']),
            'effective_from'=>(string)($policy['effective_from']??''),
            'setting_version'=>(int)($policy['setting_version']??0),
            'has_windows'=>$hasWindows,
            'days'=>$days,
        );
    }

    /**
     * The distinct positive window rates actually shown, never a blended average.
     *
     * @param list<array<string,mixed>> $ruleSets
     * @return array{rates:list<int>,min:?int,max:?int,mixed:bool}
     */
    private static function bands(array $ruleSets):array{
        $rates=array();
        foreach($ruleSets as$set){
            $points=(int)($set['basis_points']??0);
            if($points>0)$rates[$points]=true;
        }
        $rates=array_keys($rates);
        sort($rates,SORT_NUMERIC);
        return array(
            'rates'=>$rates,
            'min'=>$rates!==array()?(int)$rates[0]:null,
            'max'=>$rates!==array()?(int)$rates[count($rates)-1]:null,
            'mixed'=>count($rates)>1,
        );
    }

    /** One rate reads as itself; several read as a labelled range. @param list<int> $rates */
    private static function bandsLabel(array $rates):string{
        if($rates===array())return '0';
        $first=self::percentageLabel((int)$rates[0]);
        $last=self::percentageLabel((int)$rates[count($rates)-1]);
        return $first===$last?$first:$first.'–'.$last;
    }

    /** @return list<array{start:string,end:string}> */
    private static function periods(array $policy,string $policyTimezone):array{
        $weekdays=array_values(array_unique(array_map('intval',(array)($policy['weekdays']??array(1,2,3,4,5,6,7)))));
        if($weekdays===array())$weekdays=array(1,2,3,4,5,6,7);
        // The shared validated window shape, so a stored period cannot reach the resolver unreadable.
        $readable=static fn(string $start,string $end):bool=>GoldenHourWindowDefinition::complete(array('weekdays'=>$weekdays,'timezone'=>$policyTimezone,'start'=>$start,'end'=>$end,'bonus_basis_points'=>0));
        $periods=array();
        foreach((array)($policy['periods']??array())as$period){
            if(!is_array($period))continue;
            $start=trim((string)($period['start']??''));
            $end=trim((string)($period['end']??''));
            if($readable($start,$end))$periods[]=array('start'=>$start,'end'=>$end);
        }
        if($periods===array()&&!empty($policy['rules_configured']))return array();
        if($periods===array()){
            $start=trim((string)($policy['start']??''));
            $end=trim((string)($policy['end']??''));
            if($readable($start,$end))$periods[]=array('start'=>$start,'end'=>$end);
        }
        return $periods;
    }

    private static function zone(string $timezone):?\DateTimeZone{
        if($timezone===''||!in_array($timezone,timezone_identifiers_list(),true))return null;
        try{return new \DateTimeZone($timezone);}catch(\Throwable){return null;}
    }

    private static function percentageLabel(int $basisPoints):string{
        return rtrim(rtrim(number_format($basisPoints/100,2,'.',''),'0'),'.');
    }
}
