<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\TeacherAvailabilityRepository;

/** Core authority for availability facts; it intentionally neither routes nor commits a schedule. */
final class TeacherAvailabilityService {
    private const STATES = array( 'preferred', 'requestable', 'blocked' );
    public function __construct( private ?TeacherAvailabilityRepository $repo = null ) { $this->repo ??= new TeacherAvailabilityRepository(); }

    public function setProfile(array $input): int {
        $this->admin(); $teacher = Normalizer::id( $input['teacher_id'] ?? null ); $timezone = $this->timezone( $input['timezone'] ?? null ); $status = Normalizer::one( $input['status'] ?? 'active', array( 'active', 'inactive' ), 'availability profile status' ); $reason = Normalizer::text( $input['reason_code'] ?? null, 64 ); $now = current_time( 'mysql', true );
        $this->repo->begin(); try { $teacherRow = $this->usableTeacher( $teacher ); $current = $this->repo->profileForUpdate( $teacher ); if ( $current && $current->timezone !== $timezone && $this->repo->childrenExist( (int) $current->id ) ) throw new \InvalidArgumentException( 'Timezone cannot change while availability facts exist' ); $id = $this->repo->saveProfile( $teacher, $timezone, $status, $reason, $now, get_current_user_id() ?: null ); $this->repo->commit(); return $id; } catch ( \Throwable $e ) { $this->repo->rollback(); throw $e; }
    }

    public function setOwnProfile(array $input): int {
        $teacher = $this->ownTeacher(); $input['teacher_id'] = $teacher; $input['status'] = 'active'; $input['reason_code'] = 'teacher_onboarding';
        $timezone = $this->timezone( $input['timezone'] ?? null ); $now = current_time( 'mysql', true );
        $this->repo->begin(); try { $this->usableTeacher( $teacher ); $current = $this->repo->profileForUpdate( $teacher ); if ( $current && $current->timezone !== $timezone && $this->repo->childrenExist( (int) $current->id ) ) throw new \InvalidArgumentException( 'Timezone cannot change while availability facts exist' ); $id = $this->repo->saveProfile( $teacher, $timezone, 'active', 'teacher_onboarding', $now, get_current_user_id() ); $this->repo->commit(); return $id; } catch ( \Throwable $e ) { $this->repo->rollback(); throw $e; }
    }

    public function setRecurringRule(array $input): int {
        $this->admin(); $d = $this->rule( $input ); $now = current_time( 'mysql', true ); $this->repo->begin(); try { $profile = $this->profileForMutation( $d['teacher_id'], $d['timezone'] ); $d['profile_id'] = (int) $profile->id; if($d['instrument_id']!==null){$this->prepareInstrument((int)$d['teacher_id'],(int)$d['instrument_id'],$now);}$this->rejectOverlap($d); $id = $this->repo->saveRule( $d, $now, get_current_user_id() ?: null ); $this->repo->commit(); return $id; } catch ( \Throwable $e ) { $this->repo->rollback(); throw $e; }
    }

    public function setOwnRecurringRule(array $input): int {
        $teacher = $this->ownTeacher(); $input['teacher_id'] = $teacher; $input['status'] = 'active'; $input['reason_code'] = 'teacher_onboarding'; $input['state'] = 'preferred';
        $d = $this->rule( $input ); $now = current_time( 'mysql', true );
        $this->repo->begin(); try { $profile = $this->profileForMutation( $teacher, $d['timezone'] ); $d['profile_id'] = (int) $profile->id; if($d['instrument_id']!==null){$this->prepareInstrument($teacher,(int)$d['instrument_id'],$now);}$this->rejectOverlap($d); $id = $this->repo->saveRule( $d, $now, get_current_user_id() ); $this->repo->commit(); return $id; } catch ( \Throwable $e ) { $this->repo->rollback(); throw $e; }
    }
    /** Mark an eligible instrument as intentionally configured, including an empty schedule. */
    public function configureOwnInstrument(int $instrumentId): void {
        $teacher=$this->selfServiceTeacher(); $instrument=Normalizer::id($instrumentId); global $wpdb; $allowed=(int)$wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->prefix}dzn_teacher_course_eligibilities e INNER JOIN {$wpdb->prefix}dzn_courses c ON c.id=e.course_id WHERE e.teacher_id=%d AND c.instrument_id=%d AND e.status='active' AND c.status='active' AND c.archived_at IS NULL LIMIT 1",$teacher,$instrument)); if(!$allowed)throw new \InvalidArgumentException('Instrument is not eligible for this Teacher'); $now=current_time('mysql',true);
        $this->repo->begin(); try {
            $this->usableTeacher($teacher);
            // A configured-empty instrument must never continue to use an earlier
            // instrument-specific schedule. Legacy (unscoped) rules remain intact
            // for other instruments; saving this state also stops their inheritance.
            $this->repo->retireOwnInstrumentRules($teacher,$instrument,$now,get_current_user_id());
            $this->repo->saveInstrumentState($teacher,$instrument,$now,get_current_user_id());
            $this->repo->commit();
        } catch(\Throwable $e){$this->repo->rollback();throw $e;}
    }

    /**
     * Replace one instrument's entire weekly schedule in a single transaction.
     *
     * The planner uses this instead of adding/retiring rows one at a time so a
     * save is atomic. An empty range list is the explicit "no availability"
     * state: the instrument's rules are retired and the configured marker is
     * persisted, which stops legacy/unscoped inheritance for that instrument.
     *
     * @param list<array<string,mixed>> $ranges
     */
    public function replaceOwnWeeklySchedule(int $instrumentId, array $ranges): void {
        $teacher = $this->selfServiceTeacher();
        $instrument = Normalizer::id($instrumentId);
        $this->assertInstrumentForTeacher($teacher, $instrument);
        $normalized = TeacherAvailabilityPlanner::normalizeRanges($ranges);
        $now = current_time('mysql', true);
        $actor = (int) get_current_user_id();
        $this->repo->begin();
        try {
            $teacherRow = $this->usableTeacher($teacher);
            $profile = $this->repo->profileForUpdate($teacher);
            if (!$profile) {
                // An active Teacher can predate the availability profile table or be
                // left without a profile by an interrupted onboarding write. Create it
                // from the Teacher's own canonical timezone so the planner is not a
                // dead end; this does not change the timezone authority.
                $timezone = $this->authorityTimezone((string) ($teacherRow->timezone ?? ''));
                $this->repo->saveProfile($teacher, $timezone, 'active', 'teacher_self_service_profile', $now, $actor);
                $profile = $this->repo->profileForUpdate($teacher);
            }
            if (!$profile || (string) $profile->status !== 'active') throw new \InvalidArgumentException('Active availability profile required');
            $timezone = $this->authorityTimezone((string) $profile->timezone);
            $profile = $this->profileForMutation($teacher, $timezone);
            // Lock this Teacher's active rules and keep every exact unchanged
            // instrument-scoped period row in place. Untouched rows retain their
            // IDs, versions and state. When the instrument is not configured and
            // has no explicit rules, the planner renders inherited unscoped
            // periods; materialising a matching submitted period preserves that
            // inherited row's state (including requestable) without modifying the
            // shared unscoped rule itself. Only removed/changed explicit periods
            // are retired, and new/changed periods are inserted as preferred.
            $activeRules = $this->repo->activeRulesForUpdate($teacher, null);
            $configured = $this->repo->instrumentConfigured($teacher, $instrument);
            $existingRules = array();
            $unscopedRules = array();
            foreach ($activeRules as $activeRule) {
                $scopeInstrument = isset($activeRule->instrument_id) && $activeRule->instrument_id !== null ? (int) $activeRule->instrument_id : null;
                if ($scopeInstrument === $instrument) {
                    $existingRules[] = $activeRule;
                } elseif ($scopeInstrument === null) {
                    $unscopedRules[] = $activeRule;
                }
            }
            $inheritedRules = (!$configured && !$existingRules) ? $unscopedRules : array();
            $availableByKey = array();
            foreach ($existingRules as $existingRule) {
                $key = (int) $existingRule->weekday . '|' . (string) $existingRule->local_start_time . '|' . (string) $existingRule->local_end_time . '|' . (string) $existingRule->timezone;
                $availableByKey[$key][] = $existingRule;
            }
            $inheritedByKey = array();
            foreach ($inheritedRules as $inheritedRule) {
                $key = (int) $inheritedRule->weekday . '|' . (string) $inheritedRule->local_start_time . '|' . (string) $inheritedRule->local_end_time . '|' . (string) $inheritedRule->timezone;
                $inheritedByKey[$key][] = $inheritedRule;
            }
            $keepRuleIds = array();
            $newRanges = array();
            foreach ($normalized as $range) {
                $startTime = TeacherAvailabilityPlanner::clock((int) $range['start']) . ':00';
                $endTime = (int) $range['end'] >= 1440 ? '24:00:00' : TeacherAvailabilityPlanner::clock((int) $range['end']) . ':00';
                $key = (int) $range['weekday'] . '|' . $startTime . '|' . $endTime . '|' . $timezone;
                if (!empty($availableByKey[$key])) {
                    $keptRule = array_shift($availableByKey[$key]);
                    $keepRuleIds[] = (int) $keptRule->id;
                    continue;
                }
                $state = 'preferred';
                if (!empty($inheritedByKey[$key])) {
                    $inheritedRule = array_shift($inheritedByKey[$key]);
                    if (in_array((string) $inheritedRule->state, array('preferred', 'requestable'), true)) {
                        $state = (string) $inheritedRule->state;
                    }
                }
                $newRanges[] = array('weekday' => (int) $range['weekday'], 'start' => $startTime, 'end' => $endTime, 'state' => $state);
            }
            $this->repo->retireOwnInstrumentRules($teacher, $instrument, $now, $actor, 'teacher_self_service_instrument_cleared', $keepRuleIds);
            // Mark the instrument as configured even when the list is empty. This is
            // what prevents legacy inheritance for an explicitly empty instrument.
            $this->repo->saveInstrumentState($teacher, $instrument, $now, $actor);
            foreach ($newRanges as $range) {
                $d = $this->rule(array(
                    'teacher_id' => $teacher,
                    'instrument_id' => $instrument,
                    'weekday' => (int) $range['weekday'],
                    'local_start_time' => $range['start'],
                    'local_end_time' => $range['end'] === '24:00:00' ? '2400' : $range['end'],
                    'state' => $range['state'],
                    'timezone' => $timezone,
                    'status' => 'active',
                    'reason_code' => 'teacher_self_service_schedule',
                ));
                $d['profile_id'] = (int) $profile->id;
                $this->repo->saveRule($d, $now, $actor);
            }
            $this->repo->commit();
            (new TeacherOnboardingService())->refreshOwnProgress();
        } catch (\Throwable $error) {
            $this->repo->rollback();
            throw $error;
        }
    }

    /**
     * Copy the effective weekly schedule of one instrument to every other
     * eligible instrument in one transaction. The source schedule is left
     * untouched; each target becomes explicitly configured with the same
     * ranges, so later edits to a general schedule cannot silently change it.
     *
     * @return int Number of target instruments updated.
     */
    public function copyOwnScheduleToAllInstruments(int $sourceInstrumentId): int {
        $teacher = $this->selfServiceTeacher();
        $source = Normalizer::id($sourceInstrumentId);
        $this->assertInstrumentForTeacher($teacher, $source);
        $profile = $this->repo->profile($teacher);
        if (!$profile || (string) $profile->status !== 'active') throw new \InvalidArgumentException('Active availability profile required');
        $timezone = $this->authorityTimezone((string) $profile->timezone);
        $sourceRules = array_values(array_filter($this->repo->activeRules($teacher, $source), static fn(object $rule): bool => in_array((string) $rule->state, array('preferred', 'requestable'), true)));
        if (!$sourceRules) throw new \InvalidArgumentException('No availability exists on the selected instrument');
        $targets = array_values(array_filter($this->teacherInstrumentIds($teacher), static fn(int $instrument): bool => $instrument !== $source));
        if (!$targets) throw new \InvalidArgumentException('No other eligible instrument exists');
        $now = current_time('mysql', true);
        $actor = (int) get_current_user_id();
        $this->repo->begin();
        try {
            $this->usableTeacher($teacher);
            $profile = $this->profileForMutation($teacher, $timezone);
            foreach ($targets as $target) {
                $this->repo->retireOwnInstrumentRules($teacher, $target, $now, $actor);
                $this->repo->saveInstrumentState($teacher, $target, $now, $actor);
                foreach ($sourceRules as $sourceRule) {
                    $d = $this->rule(array(
                        'teacher_id' => $teacher,
                        'instrument_id' => $target,
                        'weekday' => (int) $sourceRule->weekday,
                        'local_start_time' => (string) $sourceRule->local_start_time,
                        'local_end_time' => (string) $sourceRule->local_end_time === '24:00:00' ? '2400' : (string) $sourceRule->local_end_time,
                        'state' => (string) $sourceRule->state,
                        'timezone' => $timezone,
                        'status' => 'active',
                        'reason_code' => 'teacher_self_service_copy',
                    ));
                    $d['profile_id'] = (int) $profile->id;
                    $this->repo->saveRule($d, $now, $actor);
                }
            }
            $this->repo->commit();
            (new TeacherOnboardingService())->refreshOwnProgress();
        } catch (\Throwable $error) {
            $this->repo->rollback();
            throw $error;
        }
        return count($targets);
    }

    /**
     * Replace one instrument's entire weekly schedule as an administrator.
     *
     * The Teacher workspace used to add one window per submit, so an operator
     * who needed a whole week reloaded the page once per window per instrument.
     * The administrator form now posts the week once and this is the only write
     * seam it uses. It mirrors the atomic replacement the Teacher portal planner
     * already relies on: retire this instrument's own rules, record the explicit
     * configured marker, then store the submitted week - all in one transaction,
     * so a rejected window leaves the previous schedule intact.
     *
     * `state` is limited to the two availability states a schedule window can
     * carry. Blocked time is a dated exception, not a weekly window.
     *
     * @param list<array<string,mixed>> $ranges weekday + local_start_time/local_end_time
     */
    public function replaceWeeklySchedule(int $teacherId, int $instrumentId, array $ranges, string $state = 'preferred'): void {
        $this->admin();
        $teacher = Normalizer::id($teacherId);
        $instrument = Normalizer::id($instrumentId);
        $ruleState = $this->state($state);
        if (!in_array($ruleState, array('preferred', 'requestable'), true)) throw new \InvalidArgumentException('Weekly availability must be preferred or requestable');
        $this->assertInstrumentForTeacher($teacher, $instrument);
        $normalized = TeacherAvailabilityPlanner::normalizeRanges($ranges);
        $profile = $this->repo->profile($teacher);
        if (!$profile || (string) $profile->status !== 'active') throw new \InvalidArgumentException('Active availability profile required');
        $timezone = $this->authorityTimezone((string) $profile->timezone);
        $now = current_time('mysql', true);
        $actor = (int) get_current_user_id();
        $this->repo->begin();
        try {
            $this->usableTeacher($teacher);
            $profile = $this->profileForMutation($teacher, $timezone);
            $this->repo->retireOwnInstrumentRules($teacher, $instrument, $now, $actor, 'teacher_admin_schedule_replaced');
            $this->repo->saveInstrumentState($teacher, $instrument, $now, $actor ?: null);
            foreach ($normalized as $range) {
                $d = $this->rule(array(
                    'teacher_id' => $teacher,
                    'instrument_id' => $instrument,
                    'weekday' => (int) $range['weekday'],
                    'local_start_time' => TeacherAvailabilityPlanner::clock((int) $range['start']) . ':00',
                    'local_end_time' => (int) $range['end'] >= 1440 ? '2400' : TeacherAvailabilityPlanner::clock((int) $range['end']) . ':00',
                    'state' => $ruleState,
                    'timezone' => $timezone,
                    'status' => 'active',
                    'reason_code' => 'teacher_admin_schedule',
                ));
                $d['profile_id'] = (int) $profile->id;
                $this->repo->saveRule($d, $now, $actor ?: null);
            }
            $this->repo->commit();
        } catch (\Throwable $error) {
            $this->repo->rollback();
            throw $error;
        }
    }

    /**
     * Copy one instrument's active schedule to every other eligible instrument as
     * an administrator, in one transaction.
     *
     * @return int Number of target instruments updated.
     */
    public function copyScheduleToAllInstruments(int $teacherId, int $sourceInstrumentId): int {
        $this->admin();
        $teacher = Normalizer::id($teacherId);
        $source = Normalizer::id($sourceInstrumentId);
        $this->assertInstrumentForTeacher($teacher, $source);
        $profile = $this->repo->profile($teacher);
        if (!$profile || (string) $profile->status !== 'active') throw new \InvalidArgumentException('Active availability profile required');
        $timezone = $this->authorityTimezone((string) $profile->timezone);
        $sourceRules = array_values(array_filter($this->repo->activeRules($teacher, $source), static fn(object $rule): bool => in_array((string) $rule->state, array('preferred', 'requestable'), true)));
        if (!$sourceRules) throw new \InvalidArgumentException('No availability exists on the selected instrument');
        $targets = array_values(array_filter($this->teacherInstrumentIds($teacher), static fn(int $instrument): bool => $instrument !== $source));
        if (!$targets) throw new \InvalidArgumentException('No other eligible instrument exists');
        $now = current_time('mysql', true);
        $actor = (int) get_current_user_id();
        $this->repo->begin();
        try {
            $this->usableTeacher($teacher);
            $profile = $this->profileForMutation($teacher, $timezone);
            foreach ($targets as $target) {
                $this->repo->retireOwnInstrumentRules($teacher, $target, $now, $actor, 'teacher_admin_schedule_replaced');
                $this->repo->saveInstrumentState($teacher, $target, $now, $actor ?: null);
                foreach ($sourceRules as $sourceRule) {
                    $d = $this->rule(array(
                        'teacher_id' => $teacher,
                        'instrument_id' => $target,
                        'weekday' => (int) $sourceRule->weekday,
                        'local_start_time' => (string) $sourceRule->local_start_time,
                        'local_end_time' => (string) $sourceRule->local_end_time === '24:00:00' ? '2400' : (string) $sourceRule->local_end_time,
                        'state' => (string) $sourceRule->state,
                        'timezone' => $timezone,
                        'status' => 'active',
                        'reason_code' => 'teacher_admin_schedule_copied',
                    ));
                    $d['profile_id'] = (int) $profile->id;
                    $this->repo->saveRule($d, $now, $actor ?: null);
                }
            }
            $this->repo->commit();
        } catch (\Throwable $error) {
            $this->repo->rollback();
            throw $error;
        }
        return count($targets);
    }

    /** Copy every active rule from one weekday to explicitly selected weekdays atomically. */
    public function copyOwnRecurringDay(int $sourceWeekday, array $targetWeekdays): void {
        $teacher=$this->ownTeacher(); $source=Normalizer::count($sourceWeekday,1,7); $targets=array_values(array_unique(array_map(static fn($day)=>Normalizer::count($day,1,7),$targetWeekdays)));
        $targets=array_values(array_filter($targets,static fn($day)=>$day!==$source)); if(!$targets)throw new \InvalidArgumentException('Choose at least one target weekday');
        $now=current_time('mysql',true);$this->repo->begin();
        try { $rules=$this->repo->activeRules($teacher);$sourceRules=array_values(array_filter($rules,static fn($r)=>(int)$r->weekday===$source));if(!$sourceRules)throw new \InvalidArgumentException('No active availability exists on the selected source day');
            foreach($targets as$target)foreach($sourceRules as$r){$d=$this->rule(['teacher_id'=>$teacher,'weekday'=>$target,'local_start_time'=>$r->local_start_time,'local_end_time'=>$r->local_end_time,'state'=>$r->state,'timezone'=>$r->timezone]);$profile=$this->profileForMutation($teacher,$d['timezone']);$d['profile_id']=(int)$profile->id;$this->rejectOverlap($d);}
            foreach($targets as$target)foreach($sourceRules as$r){$d=$this->rule(['teacher_id'=>$teacher,'weekday'=>$target,'local_start_time'=>$r->local_start_time,'local_end_time'=>$r->local_end_time,'state'=>$r->state,'timezone'=>$r->timezone]);$d['profile_id']=(int)$this->profileForMutation($teacher,$d['timezone'])->id;$this->repo->saveRule($d,$now,get_current_user_id());}
            $this->repo->commit();
        } catch(\Throwable$e){$this->repo->rollback();throw$e;}
    }

    public function setActiveOwnRecurringRule(array $input): int {
        $teacher=$this->activeOwnTeacher();$input['teacher_id']=$teacher;$input['status']='active';$input['reason_code']='teacher_self_service';$input['state']='preferred';$d=$this->rule($input);$now=current_time('mysql',true);
        $this->repo->begin();try{$profile=$this->profileForMutation($teacher,$d['timezone']);$d['profile_id']=(int)$profile->id;if($d['instrument_id']!==null){$this->prepareInstrument($teacher,(int)$d['instrument_id'],$now);}$this->rejectOverlap($d);$id=$this->repo->saveRule($d,$now,get_current_user_id());$this->repo->commit();(new TeacherOnboardingService())->refreshOwnProgress();return $id;}catch(\Throwable $e){$this->repo->rollback();throw $e;}
    }
    /** Invitation-linked teachers may retire only their own onboarding availability. */
    public function retireOwnRecurringRule(int $ruleId, ?int $instrumentId = null): void {
        $teacher=$this->ownTeacher();$id=Normalizer::id($ruleId);$now=current_time('mysql',true);
        $this->repo->begin();
        try {
            $id=(int)$this->editableOwnRule($teacher,$id,$instrumentId,$now)->id;
            $this->repo->retireOwnRule($id,$teacher,$now,get_current_user_id());
            $this->repo->commit();
            (new TeacherOnboardingService())->refreshOwnProgress();
        } catch (\Throwable $e) {
            $this->repo->rollback();throw $e;
        }
    }
    public function retireActiveOwnRecurringRule(int $ruleId, ?int $instrumentId = null):void { $teacher=$this->activeOwnTeacher();$id=Normalizer::id($ruleId);$now=current_time('mysql',true);$this->repo->begin();try{$id=(int)$this->editableOwnRule($teacher,$id,$instrumentId,$now)->id;$this->repo->retireOwnRule($id,$teacher,$now,get_current_user_id());$this->repo->commit();(new TeacherOnboardingService())->refreshOwnProgress();}catch(\Throwable $e){$this->repo->rollback();throw $e;} }
    public function removeOwnRecurringRangePart(int $ruleId,string $start,string $end,?int $instrumentId=null):void {
        $teacher=$this->selfServiceTeacher();$id=Normalizer::id($ruleId);$start=$this->time($start);$end=$end==='2400'?'24:00:00':$this->time($end);$now=current_time('mysql',true);
        $this->repo->begin();try{$row=$this->editableOwnRule($teacher,$id,$instrumentId,$now);$id=(int)$row->id;if(!$row||(int)$row->teacher_id!==$teacher||(string)$row->status!=='active')throw new \InvalidArgumentException('Active availability rule not found');$min=static fn($v)=>$v==='24:00:00'?1440:(int)substr($v,0,2)*60+(int)substr($v,3,2);$a=$min($row->local_start_time);$b=$min($row->local_end_time);$x=$min($start);$y=$min($end);if($x<$a||$y>$b||$y<=$x)throw new \InvalidArgumentException('Removal range must be inside the saved range');$profile=$this->profileForMutation($teacher,$this->authorityTimezone((string)$row->timezone));$this->repo->retireOwnRule($id,$teacher,$now,get_current_user_id());foreach(array(array($a,$x),array($y,$b))as$part){if($part[1]<=$part[0])continue;$d=$this->rule(array('teacher_id'=>$teacher,'instrument_id'=>$row->instrument_id,'weekday'=>$row->weekday,'local_start_time'=>sprintf('%02d:%02d',(int)($part[0]/60),$part[0]%60),'local_end_time'=>$part[1]===1440?'2400':sprintf('%02d:%02d',(int)($part[1]/60),$part[1]%60),'state'=>$row->state,'timezone'=>$row->timezone,'status'=>'active','reason_code'=>'teacher_self_service_split'));$d['profile_id']=(int)$profile->id;$this->repo->saveRule($d,$now,get_current_user_id());}$this->repo->commit();}catch(\Throwable $e){$this->repo->rollback();throw $e;}
    }
    /** Administrator retirement of one recurring window; historical records are untouched. */
    public function retireRule(int $teacherId, int $ruleId): void {
        $this->admin(); $teacher = Normalizer::id($teacherId); $rule = Normalizer::id($ruleId); $now = current_time('mysql', true);
        $this->repo->begin(); try { $this->repo->retireAdminRule($rule, $teacher, $now, get_current_user_id() ?: null); $this->repo->commit(); } catch (\Throwable $error) { $this->repo->rollback(); throw $error; }
    }

    /** Administrator retirement of one dated exception; historical records are untouched. */
    public function retireException(int $teacherId, int $exceptionId): void {
        $this->admin(); $teacher = Normalizer::id($teacherId); $exception = Normalizer::id($exceptionId); $now = current_time('mysql', true);
        $this->repo->begin(); try { $this->repo->retireAdminException($exception, $teacher, $now, get_current_user_id() ?: null); $this->repo->commit(); } catch (\Throwable $error) { $this->repo->rollback(); throw $error; }
    }

    public function setDatedException(array $input): int {
        $this->admin(); $d = $this->exception( $input ); $now = current_time( 'mysql', true ); $this->repo->begin(); try { $profile = $this->profileForMutation( $d['teacher_id'], $d['timezone'] ); $d['profile_id'] = (int) $profile->id; $id = $this->repo->saveException( $d, $now, get_current_user_id() ?: null ); $this->repo->commit(); return $id; } catch ( \Throwable $e ) { $this->repo->rollback(); throw $e; }
    }

    /** Self-service all-day blocked exception, scoped to the authenticated ready Teacher. */
    public function setOwnDayOff(string $localDate): int {
        return $this->setOwnDatedException(array('local_date'=>$localDate));
    }

    public function setOwnDatedException(array $input): int {
        $teacher=$this->selfServiceTeacher();$profile=$this->repo->profile($teacher);if(!$profile||$profile->status!=='active')throw new \InvalidArgumentException('Active availability profile required');$timezone=$this->authorityTimezone($profile->timezone);$date=AvailabilityLocalTime::date((string)($input['local_date']??''));$today=(new \DateTimeImmutable('today',new \DateTimeZone($timezone)))->format('Y-m-d');if($date<=$today)throw new \InvalidArgumentException('Day off must be a future local date');$input=array('teacher_id'=>$teacher,'local_date'=>$date,'all_day'=>1,'state'=>'blocked','timezone'=>$timezone,'status'=>'active','reason_code'=>'teacher_self_service');
        $d=$this->exception($input);$now=current_time('mysql',true);
        $this->repo->begin();try{$profile=$this->profileForMutation($teacher,$d['timezone']);$d['profile_id']=(int)$profile->id;$id=$this->repo->saveException($d,$now,get_current_user_id());$this->repo->commit();return$id;}catch(\Throwable $e){$this->repo->rollback();throw$e;}
    }
    public function retireActiveOwnException(int $exceptionId): void { $teacher=$this->selfServiceTeacher();$id=Normalizer::id($exceptionId);$now=current_time('mysql',true);$this->repo->begin();try{$this->repo->retireOwnException($id,$teacher,$now,get_current_user_id());$this->repo->commit();}catch(\Throwable $e){$this->repo->rollback();throw$e;} }

    /**
     * Record one confirmed reschedule window while the caller owns the transaction.
     *
     * Confirmation is not a scheduling override: it becomes an ordinary dated `requestable`
     * availability exception for the Teacher's own local wall clock. Canonical scheduling still
     * evaluates availability, so an explicit blocked day off or any other stronger block still
     * wins. The caller must roll back if this window does not make the proposed Lesson covered.
     */
    public function recordConfirmedRescheduleAvailabilityWithinTransaction(int $teacherId,string $startDate,string $startTime,string $endDate,string $endTime,string $timezone): void {
        $teacher=$this->selfServiceTeacher();
        if($teacher!==$teacherId)throw new \InvalidArgumentException('portal_object_not_owned');
        $timezone=$this->timezone($timezone);
        $startDate=AvailabilityLocalTime::date($startDate);
        $endDate=AvailabilityLocalTime::date($endDate);
        $startTime=$this->time($startTime);
        $endTime=$this->time($endTime);
        if($endDate<$startDate||($endDate===$startDate&&$endTime<=$startTime))throw new \InvalidArgumentException('Invalid availability window');
        $profile=$this->profileForMutation($teacher,$timezone);
        $now=current_time('mysql',true);
        $actor=(int)get_current_user_id();
        $windows=array(array($startDate,$startTime,$startDate===$endDate?$endTime:'24:00:00'));
        if($startDate!==$endDate){
            $cursor=(new \DateTimeImmutable($startDate,new \DateTimeZone('UTC')))->modify('+1 day');
            $last=new \DateTimeImmutable($endDate,new \DateTimeZone('UTC'));
            while($cursor<$last){$windows[]=array($cursor->format('Y-m-d'),'00:00:00','24:00:00');$cursor=$cursor->modify('+1 day');}
            if($endTime!=='00:00:00')$windows[]=array($endDate,'00:00:00',$endTime);
        }
        foreach($windows as $window){
            $d=$this->exception(array('teacher_id'=>$teacher,'local_date'=>$window[0],'all_day'=>0,'local_start_time'=>$window[1],'local_end_time'=>$window[2],'state'=>'requestable','timezone'=>$timezone,'status'=>'active','reason_code'=>'teacher_reschedule_confirmation'));
            $d['profile_id']=(int)$profile->id;
            $this->repo->saveException($d,$now,$actor);
        }
    }
    public function upcomingOwnExceptions(int $limit=30): array { $teacher=$this->selfServiceTeacher();$profile=$this->repo->profile($teacher);$timezone=$profile?$this->authorityTimezone($profile->timezone):null;if(!$timezone)return array();$from=(new \DateTimeImmutable('today',new \DateTimeZone($timezone)))->format('Y-m-d');$until=(new \DateTimeImmutable($from,new \DateTimeZone($timezone)))->modify('+1 year')->format('Y-m-d');$rows=array_filter($this->repo->activeExceptions($teacher,$from,$until),static fn($row)=>(int)$row->all_day===1&&(string)$row->state==='blocked');return array_slice(array_values($rows),0,max(1,min(100,$limit))); }

    /** @return list<array{state:string,starts_at_utc:string,ends_at_utc:string,source:string}> */
    public function effective(int $teacherId, string $fromUtc, string $untilUtc, ?int $instrumentId = null): array {
        $teacher = Normalizer::id( $teacherId ); $from = $this->utc( $fromUtc ); $until = $this->utc( $untilUtc ); if ( $until <= $from ) throw new \InvalidArgumentException( 'Availability range end must follow start' );
        if ( ! $this->repo->evaluableTeacher( $teacher ) ) return array();
        $profile = $this->repo->profile( $teacher ); if ( ! $profile || $profile->status !== 'active' ) return array();
        $zone = new \DateTimeZone( $this->authorityTimezone( $profile->timezone ) ); $utc = new \DateTimeZone( 'UTC' ); $fromLocal = ( new \DateTimeImmutable( $from, $utc ) )->setTimezone( $zone ); $untilLocal = ( new \DateTimeImmutable( $until, $utc ) )->setTimezone( $zone );
        $startDate = $fromLocal->modify( '-1 day' )->format( 'Y-m-d' ); $endDate = $untilLocal->modify( '+1 day' )->format( 'Y-m-d' );
        $facts = array(); $rules = $this->repo->activeRules( $teacher, $instrumentId ); $exceptions = $this->repo->activeExceptions( $teacher, $startDate, $endDate );
        for ( $day = new \DateTimeImmutable( $startDate, $zone ); $day->format( 'Y-m-d' ) <= $endDate; $day = $day->modify( '+1 day' ) ) {
            $date = $day->format( 'Y-m-d' ); $weekday = (int) $day->format( 'N' );
            foreach ( $rules as $rule ) if ( (int) $rule->weekday === $weekday ) {
                $ruleTimezone = $this->authorityTimezone( $rule->timezone ?? null );
                try { $interval = AvailabilityLocalTime::interval( $date, (string) $rule->local_start_time, (string) $rule->local_end_time, $ruleTimezone ); }
                catch ( UnavailableLocalTimeException ) { continue; }
                $this->append( $facts, $interval, (string) $rule->state, 'recurring', (int) $rule->id );
            }
        }
        foreach ( $exceptions as $exception ) { $exceptionTimezone = $this->authorityTimezone( $exception->timezone ?? null ); $interval = (int) $exception->all_day === 1 ? AvailabilityLocalTime::fullDay( (string) $exception->local_date, $exceptionTimezone ) : AvailabilityLocalTime::interval( (string) $exception->local_date, (string) $exception->local_start_time, (string) $exception->local_end_time, $exceptionTimezone ); $this->append( $facts, $interval, (string) $exception->state, 'exception', (int) $exception->id ); }
        // An open-ended temporary unavailability is one durable sentinel row. It blocks every
        // future occurrence from its local start date until an administrator reactivates the
        // Teacher; it never rewrites weekly rules or historical facts.
        foreach ( $this->repo->openEndedExceptions( $teacher ) as $exception ) {
            $exceptionTimezone = $this->authorityTimezone( $exception->timezone ?? null );
            $start = AvailabilityLocalTime::fullDay( (string) $exception->local_date, $exceptionTimezone );
            $this->append( $facts, array( 'starts_at_utc' => $start['starts_at_utc'], 'ends_at_utc' => '9999-12-31 00:00:00' ), 'blocked', 'exception', (int) $exception->id );
        }
        return $this->resolve( $facts, $from, $until );
    }

    /**
     * Recurring weekly availability only, without dated exceptions, holidays or
     * open-ended temporary blocks. The coverage clock's structural weekly mode
     * needs exactly this projection so one date's booking/exception never becomes
     * a permanent loss of weekly coverage.
     *
     * @return list<array{state:string,starts_at_utc:string,ends_at_utc:string,source:string}>
     */
    public function recurring(int $teacherId, string $fromUtc, string $untilUtc, ?int $instrumentId = null): array {
        $teacher = Normalizer::id($teacherId);
        $from = $this->utc($fromUtc);
        $until = $this->utc($untilUtc);
        if ($until <= $from) throw new \InvalidArgumentException('Availability range end must follow start');
        if (!$this->repo->evaluableTeacher($teacher)) return array();
        $profile = $this->repo->profile($teacher);
        if (!$profile || $profile->status !== 'active') return array();
        $zone = new \DateTimeZone($this->authorityTimezone($profile->timezone));
        $utc = new \DateTimeZone('UTC');
        $fromLocal = (new \DateTimeImmutable($from, $utc))->setTimezone($zone);
        $untilLocal = (new \DateTimeImmutable($until, $utc))->setTimezone($zone);
        $startDate = $fromLocal->modify('-1 day')->format('Y-m-d');
        $endDate = $untilLocal->modify('+1 day')->format('Y-m-d');
        $facts = array();
        $rules = $this->repo->activeRules($teacher,$instrumentId);
        for ($day = new \DateTimeImmutable($startDate, $zone); $day->format('Y-m-d') <= $endDate; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $weekday = (int) $day->format('N');
            foreach ($rules as $rule) {
                if ((int) $rule->weekday !== $weekday) continue;
                $ruleTimezone = $this->authorityTimezone($rule->timezone ?? null);
                try { $interval = AvailabilityLocalTime::interval($date, (string) $rule->local_start_time, (string) $rule->local_end_time, $ruleTimezone); }
                catch (UnavailableLocalTimeException) { continue; }
                $this->append($facts, $interval, (string) $rule->state, 'recurring', (int) $rule->id);
            }
        }
        return $this->resolve($facts, $from, $until);
    }

    /** Exact availability state (`preferred`|`requestable`) covering a range, or null when it is not covered. */
    public function coverage(int $teacherId, string $fromUtc, string $untilUtc, ?int $instrumentId = null): ?string {
        if ($untilUtc <= $fromUtc) { return null; }
        $cursor = $fromUtc;
        $state = 'preferred';
        foreach ($this->effective($teacherId, $fromUtc, $untilUtc, $instrumentId) as $segment) {
            if ((string) $segment['starts_at_utc'] > $cursor) { return null; }
            if (!in_array((string) $segment['state'], array('preferred', 'requestable'), true)) { return null; }
            if ((string) $segment['state'] === 'requestable') { $state = 'requestable'; }
            if ((string) $segment['ends_at_utc'] > $cursor) {
                $cursor = min($untilUtc, (string) $segment['ends_at_utc']);
            }
            if ($cursor === $untilUtc) { return $state; }
        }
        return null;
    }

    /** Returns an active, evaluable Teacher's IANA availability timezone without exposing identity or availability facts. */
    public function profileTimezone(int $teacherId): ?string {
        $teacher = Normalizer::id( $teacherId );
        if ( ! $this->repo->evaluableTeacher( $teacher ) ) return null;
        $profile = $this->repo->profile( $teacher );
        if ( ! $profile || $profile->status !== 'active' ) return null;
        $timezone = $this->authorityTimezone( $profile->timezone );
        return $timezone;
    }
    public function instrumentIdForCourse(int $courseId): ?int {
        global $wpdb; $id=$wpdb->get_var($wpdb->prepare("SELECT instrument_id FROM {$wpdb->prefix}dzn_courses WHERE id=%d AND status='active' AND archived_at IS NULL",$courseId));
        return $id ? (int)$id : null;
    }

    private function authorityTimezone(mixed $value): string {
        try { $timezone = Normalizer::timezone( $value ); } catch ( \Throwable ) { throw new \RuntimeException( 'teacher_timezone_invalid' ); }
        if ( ! $timezone ) throw new \RuntimeException( 'teacher_timezone_invalid' );
        return $timezone;
    }

    private function rule(array $input): array {
        $teacher = Normalizer::id( $input['teacher_id'] ?? null ); $weekday = Normalizer::count( $input['weekday'] ?? null, 1, 7 ); $timezone = $this->timezone( $input['timezone'] ?? null ); $start = $this->time( $input['local_start_time'] ?? null ); $end = $this->endTime( $input['local_end_time'] ?? null );
        // Validate a representative date as well as same-day half-open ordering.
        AvailabilityLocalTime::interval( '2026-01-05', $start, $end, $timezone );
        $instrument = array_key_exists('instrument_id',$input) && $input['instrument_id'] !== '' && $input['instrument_id'] !== null ? Normalizer::id($input['instrument_id']) : null;
        return array( 'id' => Normalizer::id( $input['id'] ?? null, false ), 'teacher_id' => $teacher, 'instrument_id' => $instrument, 'weekday' => $weekday, 'local_start_time' => $start, 'local_end_time' => $end, 'state' => $this->state( $input['state'] ?? null ), 'timezone' => $timezone, 'status' => Normalizer::one( $input['status'] ?? 'active', array( 'active', 'inactive' ), 'availability rule status' ), 'reason_code' => Normalizer::text( $input['reason_code'] ?? null, 64 ) );
    }
    private function exception(array $input): array {
        $teacher = Normalizer::id( $input['teacher_id'] ?? null ); $timezone = $this->timezone( $input['timezone'] ?? null ); $date = AvailabilityLocalTime::date( (string) ( $input['local_date'] ?? '' ) ); $allDay = ! empty( $input['all_day'] ) ? 1 : 0; $state = $this->state( $input['state'] ?? null );
        if ( $allDay ) { $start = '00:00:00'; $end = '00:00:00'; AvailabilityLocalTime::fullDay( $date, $timezone ); } else { $start = $this->time( $input['local_start_time'] ?? null ); $end = $this->endTime( $input['local_end_time'] ?? null ); AvailabilityLocalTime::interval( $date, $start, $end, $timezone ); }
        return array( 'id' => Normalizer::id( $input['id'] ?? null, false ), 'teacher_id' => $teacher, 'local_date' => $date, 'all_day' => $allDay, 'local_start_time' => $start, 'local_end_time' => $end, 'state' => $state, 'timezone' => $timezone, 'status' => Normalizer::one( $input['status'] ?? 'active', array( 'active', 'inactive' ), 'availability exception status' ), 'reason_code' => Normalizer::text( $input['reason_code'] ?? null, 64 ) );
    }
    private function profileForMutation(int $teacher, string $timezone): object { $this->usableTeacher( $teacher ); $profile = $this->repo->profileForUpdate( $teacher ); if ( ! $profile || $profile->status !== 'active' || $profile->timezone !== $timezone ) throw new \InvalidArgumentException( 'Active Teacher availability profile with matching timezone required' ); return $profile; }
    private function usableTeacher(int $teacher): object { $row = $this->repo->teacherForUpdate( $teacher ); if ( ! $row || $row->status !== 'active' || $row->archived_at !== null ) throw new \InvalidArgumentException( 'Active Teacher required' ); return $row; }
    private function ownTeacher(): int { $user = (int) get_current_user_id(); if ( $user < 1 ) throw new \RuntimeException( 'Unauthorized' ); $teacher = $this->repo->onboardingTeacherIdForUser( $user ); if ( ! $teacher ) throw new \RuntimeException( 'Teacher onboarding is not editable' ); return $teacher; }
    private function activeOwnTeacher(): int { $user=(int)get_current_user_id();if($user<1)throw new \RuntimeException('Unauthorized');$teacher=$this->repo->activeTeacherIdForUser($user);if(!$teacher)throw new \RuntimeException('Active ready Teacher required');return $teacher; }
    private function selfServiceTeacher(): int { $user=(int)get_current_user_id();if($user<1)throw new \RuntimeException('Unauthorized');$teacher=$this->repo->activeTeacherIdForUser($user)??$this->repo->onboardingTeacherIdForUser($user);if(!$teacher)throw new \RuntimeException('Linked Teacher required');return $teacher; }
    private function admin(): void { if ( ! current_user_can( 'dzn_manage_teacher_availability' ) ) throw new \RuntimeException( 'Unauthorized' ); }
    private function timezone(mixed $value): string { $timezone = Normalizer::timezone( $value ); if ( ! $timezone ) throw new \InvalidArgumentException( 'IANA timezone required' ); return $timezone; }
    private function time(mixed $value): string {
        $raw = trim((string) $value);
        if ( $raw === '' ) throw new \InvalidArgumentException( 'Local time required' );
        $time = TeacherAvailabilityPlanner::localTime( $raw );
        if ( ! $time ) throw new \InvalidArgumentException( 'Invalid local time' );
        return $time;
    }
    /** End times additionally accept 24:00 / 2400 as the end of the weekday. */
    private function endTime(mixed $value): string {
        $raw = trim((string) $value);
        if ( $raw === '' ) throw new \InvalidArgumentException( 'Local time required' );
        $time = $raw === '2400' ? '24:00:00' : TeacherAvailabilityPlanner::localTime( $raw, true );
        if ( ! $time ) throw new \InvalidArgumentException( 'Invalid local time' );
        return $time;
    }
    private function rejectOverlap(array $d): void { foreach ($this->repo->activeRulesForUpdate((int)$d['teacher_id'], $d['instrument_id']) as $rule) { if ((int)$rule->weekday !== (int)$d['weekday'] || (int)$rule->id === (int)($d['id'] ?? 0)) continue; $sameRule = (string)$rule->timezone === (string)$d['timezone'] && (string)$rule->local_start_time === (string)$d['local_start_time'] && (string)$rule->local_end_time === (string)$d['local_end_time'] && (string)$rule->state === (string)$d['state']; if (TeacherAvailabilityPlanner::recurringWindowConflict( array( 'local_start_time' => $d['local_start_time'], 'local_end_time' => $d['local_end_time'], 'timezone' => $d['timezone'] ), array( 'local_start_time' => (string)$rule->local_start_time, 'local_end_time' => (string)$rule->local_end_time, 'timezone' => (string)$rule->timezone, 'state' => (string)$rule->state ), $sameRule ) ) throw new \InvalidArgumentException('Recurring availability overlaps an existing interval on this weekday'); } }
    private function editableOwnRule(int $teacher,int $id,?int $instrument,string $now): object { $row=$this->repo->ruleForUpdate($id); if(!$row||(int)$row->teacher_id!==$teacher||(string)$row->status!=='active')throw new \InvalidArgumentException('Active availability rule not found'); if($instrument===null||$row->instrument_id!==null){if($instrument!==null&&$row->instrument_id!==null&&(int)$row->instrument_id!==$instrument)throw new \InvalidArgumentException('Availability rule belongs to another instrument');return $row;} $this->prepareInstrument($teacher,$instrument,$now); foreach($this->repo->activeRules($teacher,$instrument) as $candidate)if((int)$candidate->weekday===(int)$row->weekday&&(string)$candidate->local_start_time===(string)$row->local_start_time&&(string)$candidate->local_end_time===(string)$row->local_end_time&&(string)$candidate->state===(string)$row->state&&(string)$candidate->timezone===(string)$row->timezone)return $this->repo->ruleForUpdate((int)$candidate->id); throw new \InvalidArgumentException('Instrument availability rule not found'); }
    private function prepareInstrument(int $teacher,int $instrument,string $now):void { $this->assertInstrumentForTeacher($teacher,$instrument); if($this->repo->instrumentConfigured($teacher,$instrument))return; foreach($this->repo->activeRules($teacher,null) as $legacy){if($legacy->instrument_id!==null)continue;$copy=get_object_vars($legacy);unset($copy['id'],$copy['created_at'],$copy['updated_at'],$copy['created_by'],$copy['updated_by'],$copy['version']);$copy['instrument_id']=$instrument;$copy['reason_code']='instrument_schedule_migrated';$this->repo->saveRule($copy,$now,get_current_user_id());} $this->repo->saveInstrumentState($teacher,$instrument,$now,get_current_user_id()); }
    private function assertInstrumentForTeacher(int $teacher,int $instrument):void { global $wpdb; $allowed=(int)$wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->prefix}dzn_teacher_course_eligibilities e INNER JOIN {$wpdb->prefix}dzn_courses c ON c.id=e.course_id WHERE e.teacher_id=%d AND c.instrument_id=%d AND e.status='active' AND c.status='active' AND c.archived_at IS NULL LIMIT 1",$teacher,$instrument)); if(!$allowed)throw new \InvalidArgumentException('Instrument is not eligible for this Teacher'); }
    /** @return list<int> Every instrument the Teacher is currently eligible to teach. */
    private function teacherInstrumentIds(int $teacher): array {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT c.instrument_id
             FROM {$wpdb->prefix}dzn_teacher_course_eligibilities e
             INNER JOIN {$wpdb->prefix}dzn_courses c ON c.id=e.course_id
             WHERE e.teacher_id=%d AND e.status='active' AND c.status='active' AND c.archived_at IS NULL
             ORDER BY c.instrument_id",
            $teacher
        ));
        return array_values(array_unique(array_map('intval', is_array($ids) ? $ids : array())));
    }
    private function state(mixed $value): string { return Normalizer::one( $value, self::STATES, 'availability state' ); }
    private function utc(string $value): string { $date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) ); if ( ! $date || $date->format( 'Y-m-d H:i:s' ) !== $value ) throw new \InvalidArgumentException( 'Canonical UTC datetime required' ); return $value; }
    private function append(array &$facts, array $interval, string $state, string $source, int $id): void { $facts[] = $interval + array( 'state' => $state, 'source' => $source, 'id' => $id, 'source_rank' => $source === 'exception' ? 2 : 1, 'state_rank' => array( 'requestable' => 1, 'preferred' => 2, 'blocked' => 3 )[ $state ] ); }
    private function resolve(array $facts, string $from, string $until): array {
        $facts = array_values( array_filter( $facts, static fn( array $f ): bool => $f['starts_at_utc'] < $until && $f['ends_at_utc'] > $from ) ); $points = array( $from, $until ); foreach ( $facts as $fact ) { $points[] = max( $from, $fact['starts_at_utc'] ); $points[] = min( $until, $fact['ends_at_utc'] ); } $points = array_values( array_unique( $points ) ); sort( $points ); $segments = array();
        for ( $i = 0, $last = count( $points ) - 1; $i < $last; $i++ ) { $start = $points[$i]; $end = $points[$i + 1]; if ( $end <= $start ) continue; $matches = array_values( array_filter( $facts, static fn( array $f ): bool => $f['starts_at_utc'] <= $start && $f['ends_at_utc'] >= $end ) ); if ( ! $matches ) continue; usort( $matches, static fn( array $a, array $b ): int => array( $b['source_rank'], $b['state_rank'], $a['id'] ) <=> array( $a['source_rank'], $a['state_rank'], $b['id'] ) ); $winner = $matches[0]; $previous = $segments ? $segments[count( $segments ) - 1] : null; if ( $previous && $previous['state'] === $winner['state'] && $previous['source'] === $winner['source'] && $previous['ends_at_utc'] === $start ) { $segments[count( $segments ) - 1]['ends_at_utc'] = $end; } else { $segments[] = array( 'state' => $winner['state'], 'starts_at_utc' => $start, 'ends_at_utc' => $end, 'source' => $winner['source'] ); } }
        return $segments;
    }
}
