<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Core\Application\CanonicalAttendanceIntakeService;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceReviewQueueReadService;

final class AttendanceReviewController {
    private const CAP='dzn_manage_canonical_attendance_review';
    private const OPERATIONS=array('reassess','settle_delivered','record_no_change','review_required','teacher_non_delivery');

    public static function handlePost():void{
        if($_SERVER['REQUEST_METHOD']!=='POST')return;
        if(!current_user_can(self::CAP))wp_die('Forbidden',403);
        check_admin_referer('dzn_attendance_review');
        $case=max(0,(int)($_POST['case_id']??0));$version=max(0,(int)($_POST['expected_case_version']??0));$op=sanitize_key((string)($_POST['review_operation']??''));
        try{
            if(!in_array($op,self::OPERATIONS,true))throw new \InvalidArgumentException('attendance_operation_required');
            // Refuse consequential review commands server-side when the authoritative class
            // identity cannot be verified; the UI also withholds the command form.
            (new CanonicalAttendanceReviewQueueReadService())->resolveForCommand($case);
            $key=sanitize_text_field((string)wp_unslash($_POST['operator_key']??''));
            if($key==='')$key='attendance-review-'.wp_generate_uuid4();
            $svc=new CanonicalAttendanceIntakeService();
            if($op==='reassess')$svc->reassess($case,array('expected_case_version'=>$version),$key);
            else $svc->adjudicate($case,array('expected_case_version'=>$version,'adjudication'=>$op),$key);
            self::redirect('saved');
        }catch(\Throwable $e){
            error_log('[Delnavazan attendance] review command refused: '.get_class($e).' '.$e->getMessage());
            self::redirect('error',self::reason($e));
        }
    }

    public static function screen():void{
        if(!current_user_can(self::CAP))wp_die('Forbidden',403);
        $read=new CanonicalAttendanceReviewQueueReadService();
        $getString=static fn(string $key):string=>isset($_GET[$key])&&is_scalar($_GET[$key])?wp_unslash((string)$_GET[$key]):'';
        $filters=$read->normalizeFilters(array('q'=>$getString('q'),'reason'=>$getString('reason'),'date'=>$getString('date'),'class_type'=>$getString('class_type')));
        $baseUrl=admin_url('admin.php?page=dzn-attendance-review');
        $query=array_filter(array('page'=>'dzn-attendance-review','q'=>$filters['q'],'reason'=>$filters['reason'],'date'=>$filters['date'],'class_type'=>$filters['class_type']),static fn($value)=>$value!=='');
        $returnUrl=add_query_arg($query,admin_url('admin.php'));
        $rows=$read->queue($filters,250,$returnUrl);
        echo '<div class="wrap dzn-attendance-review">';
        echo '<h1>Canonical attendance review</h1>';
        if($read->lastReadStatus()==='degraded')echo '<div class="notice notice-error"><p><strong>Some attendance review cases could not be read safely.</strong> Those rows are marked unavailable and all manual commands are disabled until their evidence, decisions and anomalies can be read. The queue is degraded, not healthy.</p></div>';
        $status=sanitize_key($getString('attendance_status'));
        if($status==='saved')echo '<div class="notice notice-success"><p>Attendance review command recorded.</p></div>';
        elseif($status==='error')echo '<div class="notice notice-error"><p>'.esc_html(self::message(sanitize_key($getString('attendance_reason')))).'</p></div>';
        echo '<div class="notice notice-info"><p><strong>Reassess evidence first.</strong> It re-reads the current provider evidence and settles the case automatically when the occurrence is eligible; it does not choose an outcome. Only choose an outcome when reassessment still cannot prove delivery and you have verified what happened.</p>'
            .'<p><strong>Outcomes:</strong> <em>Settle delivered</em> records a verified delivered class. <em>Close — no canonical change</em> closes this review without changing the Lesson outcome. <em>Publish review required</em> records that the occurrence needs further review. <em>Publish teacher non-delivery</em> records that the Teacher did not deliver the class. A Student absence claim is evidence only, not proof of delivery or non-delivery.</p>'
            .'<p>All scheduled class times are shown in the Academy timezone: <bdi>'.esc_html($read->timezone()).'</bdi>. Internal IDs, UTC timestamps, provider evidence identifiers, blocker codes and audit history are in expandable technical details.</p></div>';

        echo '<form method="get" class="dzn-attendance-filters" style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:end;margin:1rem 0">'
            .'<input type="hidden" name="page" value="dzn-attendance-review">'
            .'<label>Student or teacher <input type="search" name="q" value="'.esc_attr($filters['q']).'" placeholder="Name or reference"></label>'
            .'<label>Class date (Academy time) <input type="date" name="date" value="'.esc_attr($filters['date']).'"></label>'
            .'<label>Class type <select name="class_type"><option value="">Any</option>'
            .self::options(array('introductory'=>'Introductory','regular'=>'Regular','replacement'=>'Replacement'),$filters['class_type'])
            .'</select></label>'
            .'<label>Review reason <select name="reason"><option value="">Any</option>'
            .self::options(array('student_absence_request'=>'Student absence request / report','provider_anomaly'=>'Provider attendance anomaly','teacher_non_delivery'=>'Teacher non-delivery concern','other_review'=>'Other review-required case'),$filters['reason'])
            .'</select></label>'
            .'<button class="button">Filter</button> <a class="button button-link" href="'.esc_url($baseUrl).'">Clear filters</a></form>';
        if(!$rows){echo '<p>No attendance cases currently require operator review'.($filters['q']!==''||$filters['reason']!==''||$filters['date']!==''||$filters['class_type']!==''?' matching these filters':'').'.</p></div>';return;}
        echo '<table class="widefat striped dzn-attendance-review-table"><thead><tr><th>Class, student and teacher</th><th>Why review is needed</th><th>Attendance evidence</th><th>Action</th></tr></thead><tbody>';
        foreach($rows as $item){
            $identity=$item['identity'];$reliable=!empty($identity['reliable']);
            echo '<tr class="dzn-attendance-review-row">';
            echo '<td><span class="dzn-attendance-badge">'.esc_html($item['category_label']).'</span><br>';
            echo '<strong>'.esc_html($item['student']['name']).'</strong>'.($item['student']['reference']!==''?' <small>('.esc_html($item['student']['reference']).')</small>':'').' '.$item['student']['support_html'].'<br>';
            echo '<strong>'.esc_html($item['teacher']['name']).'</strong>'.($item['teacher']['reference']!==''?' <small>('.esc_html($item['teacher']['reference']).')</small>':'').' '.$item['teacher']['support_html'].'<br>';
            echo esc_html($item['instrument']).' — '.esc_html($item['course']).'<br>';
            echo esc_html($item['class_type_label']).' · '.esc_html($item['session_label']).'<br>';
            echo '<strong>Scheduled class (Academy time '.esc_html($item['scheduled_timezone']).'):</strong> '.esc_html($item['scheduled_label']);
            if(!$reliable)echo '<br><span class="dzn-attendance-warning"><strong>Class identity needs attention — manual adjudication disabled.</strong> '.esc_html(implode('; ',array_map(static fn($issue)=>self::issueLabel((string)$issue),array_unique($identity['issues'])))).'</span>';
            echo '</td><td><ul class="dzn-attendance-reasons">';foreach($item['reasons'] as $reason)echo '<li>'.esc_html($reason).'</li>';echo '</ul>';
            foreach($item['absence_requests'] as $absence){echo '<p><strong>Student absence request:</strong> '.esc_html($absence['reason_label']).'<br><strong>Submitted:</strong> '.(!empty($absence['submitted_local'])?esc_html($absence['submitted_local'].' (Academy time '.$read->timezone().')'):'Unavailable').'</p>';}
            if($item['latest_label']!=='')echo '<p class="description">'.esc_html($item['latest_label']).'</p>';
            echo '</td><td>';
            echo '<strong>Teacher attendance:</strong> '.esc_html($item['teacher_presence']['label']).'<br>';
            echo '<strong>Student attendance:</strong> '.esc_html($item['student_presence']['label']).'<br>';
            echo '<strong>Class attendance rule:</strong> '.esc_html($item['rule_summary']['label']);
            if($item['claims']!==array()){echo '<br><strong>Recorded claims:</strong> '.esc_html(implode('; ',array_map(static fn($claim)=>$claim['reason_label'].' ('.(!empty($claim['submitted_local'])?$claim['submitted_local'].' Academy time':'time unavailable').')',$item['claims'])));}
            echo '<details class="dzn-attendance-technical"><summary>Technical details</summary><div class="dzn-attendance-technical-body">';
            self::renderTechnical($item);
            echo '</div></details></td><td>';
            if($reliable){
                echo '<form method="post">';wp_nonce_field('dzn_attendance_review');
                echo '<input type="hidden" name="case_id" value="'.(int)$item['case_id'].'"><input type="hidden" name="expected_case_version" value="'.(int)$item['case_version'].'">';
                echo '<input type="hidden" name="operator_key" value="'.esc_attr('attendance-review-'.wp_generate_uuid4()).'">';
                echo '<select name="review_operation" aria-label="Attendance review command"><option value="reassess">Reassess evidence</option><option value="settle_delivered">Settle delivered</option><option value="record_no_change">Close — no canonical change</option><option value="review_required">Publish review required</option><option value="teacher_non_delivery">Publish teacher non-delivery</option></select> ';
                echo '<button class="button button-primary">Run command</button></form>';
            }else{
                echo '<p><strong>Manual commands disabled.</strong> Repair or inspect the class identity first; this form cannot submit an outcome for an unverified class.</p>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    /** @param array<string,string> $options */
    private static function options(array $options,string $selected):string{
        $html='';foreach($options as $value=>$label)$html.='<option value="'.esc_attr($value).'"'.selected($selected,$value,false).'>'.esc_html($label).'</option>';return $html;
    }

    private static function renderTechnical(array $item):void{
        $t=$item['technical'];
        $line=static fn(string $label,string $value)=>'<p><strong>'.esc_html($label).':</strong> <code>'.esc_html($value).'</code></p>';
        echo $line('Case ID',(string)$item['case_id']).$line('Case UID',$item['case_uid']).$line('Case state / version',$item['state'].' / v'.$item['case_version']);
        echo $line('Lesson ID / UID / reference',$t['lesson_id'].' / '.$t['lesson_uid'].' / '.$t['lesson_reference']);
        $archived=(string)($t['lesson_archived']??'');
        echo $line('Lesson type / model / sequence / state',$t['lesson_type'].' / '.$t['lesson_model'].' / '.$t['lesson_sequence'].' / '.$t['lesson_state'].($archived!==''?' (archived '.$archived.')':''));
        echo $line('Schedule version ID / UID / number / applicable / superseded',$t['schedule_version_id'].' / '.$t['schedule_version_uid'].' / '.$t['schedule_version_number'].' / '.(string)$t['schedule_applicable_slot'].' / '.(string)($t['schedule_superseded_at']??''));
        echo $line('Occurrence UTC start / end / window end',$t['occurrence_start_utc'].' / '.$t['occurrence_end_utc'].' / '.$t['window_end_utc']);
        echo $line('Exact version UTC start / end / timezone',$t['version_starts_at_utc'].' / '.$t['version_ends_at_utc'].' / '.$t['version_timezone']);
        echo $line('Student ID / teacher ID / term ID / enrolment ID / assignment ID',$t['student_id'].' / '.$t['teacher_id'].' / '.$t['term_id'].' / '.$t['enrolment_id'].' / '.$t['teacher_assignment_id']);
        echo $line('Rule version / latest decision ID / latest decision / basis / state',$t['rule_version'].' / '.(string)($t['latest_decision']['decision_id']??'none').' / '.(string)($t['latest_decision']['kind']??'none').' / '.(string)($t['latest_decision']['basis']??'').' / '.(string)($t['latest_decision']['state_after']??''));
        if($t['anomaly_codes']!==array())echo $line('Blocker codes',implode(', ',$t['anomaly_codes']));
        if($t['identity_issues']!==array())echo $line('Identity issues',implode(', ',array_unique($t['identity_issues'])));
        if($t['decision_history']!==array()){
            echo '<p><strong>Decision / audit history:</strong></p><ol>';
            foreach($t['decision_history'] as $decision)echo '<li>#'.(int)$decision['decision_id'].' seq '.(int)$decision['sequence'].' · '.esc_html($decision['kind']).' · '.esc_html($decision['state_after']).' · '.esc_html((string)$decision['basis']).' · rule '.esc_html($decision['rule_version']).' · overlap '.esc_html((string)($decision['qualifying_overlap_seconds']??'n/a')).'s · '.esc_html($decision['created_at']).' UTC</li>';
            echo '</ol>';
        }
        if($t['evidence']!==array()){
            echo '<p><strong>Evidence records:</strong></p><ul>';
            foreach($t['evidence'] as $evidence){
                if(($evidence['evidence_kind']??'')==='provider_interval'){
                    $joinUtc=(string)($evidence['join_at_utc']??'');$leaveUtc=(string)($evidence['leave_at_utc']??'');
                    echo '<li>#'.(int)$evidence['evidence_id'].' provider '.esc_html((string)($evidence['provider_code']??'')).' · role '.esc_html((string)$evidence['participant_role']).' · verification '.esc_html((string)$evidence['verification_state']).' · identity '.esc_html((string)$evidence['participant_identity_state']).' · resolved '.esc_html((string)$evidence['resolved_participant_id']).' · join '.esc_html($joinUtc!==''?$joinUtc:'open').' · leave '.esc_html($leaveUtc!==''?$leaveUtc:'open').' · observed '.esc_html((string)$evidence['observed_at']).' UTC · reason '.esc_html((string)$evidence['reason_code']).'</li>';
                }else{
                    $receivedUtc=(string)($evidence['submitted_at_utc']??'');
                    echo '<li>#'.(int)$evidence['evidence_id'].' '.esc_html((string)$evidence['evidence_kind']).' · source '.esc_html((string)$evidence['source_kind']).' · reason '.esc_html((string)$evidence['reason_code']).' · verification '.esc_html((string)$evidence['verification_state']).' · received '.esc_html($receivedUtc!==''?$receivedUtc:'unavailable').' UTC</li>';
                }
            }
            echo '</ul>';
        }
    }

    private static function issueLabel(string $issue):string{
        return match($issue){
            'lesson_relationship_missing_or_conflicting'=>'Lesson relationship is missing or conflicting',
            'lesson_identity_conflict'=>'Lesson does not match the case student, teacher or course',
            'lesson_term_enrolment_conflict'=>'Lesson Term, Enrolment or Teacher Assignment does not match this case',
            'lesson_assignment_unverified'=>'Lesson Teacher Assignment is missing or does not match its Teacher/Enrolment',
            'lesson_course_enrolment_conflict'=>'Lesson Course does not match its Enrolment',
            'lesson_model_unverified'=>'Lesson model cannot be verified as introductory or canonical term',
            'lesson_archived'=>'Lesson is archived',
            'schedule_version_relationship_missing'=>'Exact schedule version is missing',
            'schedule_version_relationship_conflict','schedule_version_time_conflict'=>'Exact schedule version does not match the case occurrence or time',
            'schedule_version_identity_conflict'=>'Schedule version Term, Enrolment, Teacher or Assignment does not match this case',
            'schedule_time_unavailable'=>'Exact scheduled time is unavailable',
            'historical_schedule_version'=>'Schedule version is historical or superseded',
            'student_record_missing','student_identity_unavailable'=>'Student identity is unavailable',
            'teacher_record_missing','teacher_identity_unavailable'=>'Teacher identity is unavailable',
            'course_identity_unavailable'=>'Course identity is unavailable',
            'instrument_identity_unavailable'=>'Instrument identity is unavailable',
            'replacement_origin_unverified'=>'Replacement origin lesson is missing or unverified',
            'term_total_unavailable'=>'Term session total is unavailable',
            'session_number_unavailable'=>'Session number is unavailable',
            'class_type_unavailable'=>'Class type is unavailable',
            default=>'Class identity requires repair',
        };
    }

    private static function message(string $reason):string{
        return match($reason){
            'stale_case_version'=>'The case changed since this page loaded. Nothing was applied. Refresh and review the current evidence before retrying.',
            'attendance_operation_required'=>'Choose Reassess evidence or one of the recorded outcomes.',
            'attendance_identity_unverified'=>'This class could not be reliably identified from the exact Lesson and schedule relationships. No command was applied; inspect the technical details or Record diagnostics.',
            'canonical_attendance_case_required'=>'That attendance case no longer exists. Refresh the queue.',
            'schedule_version_conflict'=>'The Lesson schedule changed, so this case is historical. Refresh the queue.',
            'canonical_attendance_integrity_conflict'=>'The case no longer passes the canonical integrity check. Nothing was applied; refresh and, if it persists, report the case number.',
            'expected_case_version_required'=>'Refresh the page and submit the command again.',
            'Unauthorized'=>'You do not have the canonical attendance review authority.',
            'lesson_not_delivery_recordable'=>'The decision was recorded but the Lesson no longer accepts that outcome. Refresh; the case remains pending for review.',
            default=>'The command did not complete and the exact error was logged. Refresh the queue; if the case is still waiting for settlement, press Reassess evidence again.',
        };
    }

    private static function reason(\Throwable $error):string{
        $message=trim($error->getMessage());
        return preg_match('/^[a-z0-9_]{3,64}$/D',$message)===1?$message:'attendance_review_failed';
    }

    private static function redirect(string $status,string $reason=''):never{
        $args=array('page'=>'dzn-attendance-review','attendance_status'=>$status);
        if($reason!=='')$args['attendance_reason']=$reason;
        wp_safe_redirect(add_query_arg($args,admin_url('admin.php')));exit;
    }
}
