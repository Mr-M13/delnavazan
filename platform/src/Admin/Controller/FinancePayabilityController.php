<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Admin\OperatorRefusalCopy;
use Delnavazan\Platform\Core\Application\Finance\FinanceRefusalException;
use Delnavazan\Platform\Core\Application\Finance\FinanceRule;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourPayService;
use Delnavazan\Platform\Core\Application\Finance\GoldenHourRule;
use Delnavazan\Platform\Core\Application\Finance\Integrity\FinanceSnapshotIntegrity;
use Delnavazan\Platform\Core\Application\Finance\LessonPayabilityService;
use Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney;
use Delnavazan\Platform\Core\Application\Finance\Read\FinanceTeacherOptionsReadService;

/**
 * Administrator surface for Lesson payability (contract §9/§14).
 *
 * The left-hand read is the append-only evaluation chain: disposition, basis, policy version and
 * override presence. A `pending` disposition is shown as a blocker. The audited operator actions on
 * the effective evaluation are the only mutations here, and they append to that same chain through
 * `LessonPayabilityService` — nothing edits or deletes a recorded evaluation, and nothing here writes
 * a statement, a snapshot or a payment.
 */
final class FinancePayabilityController {
    public const CAPABILITY='dzn_view_finance_authority';
    public const MANAGE_CAPABILITY='dzn_manage_lesson_payability';
    public const MENU_SLUG='dzn-finance-payability';
    public const PARENT_SLUG=Menu::ROOT_SLUG;
    private const NONCE='dzn_finance_payability';
    private const NOTICE_QUERY='dzn_payability_notice';

    public static function register():void{
        add_action('admin_menu',array(__CLASS__,'menu'));
        add_action('admin_post_dzn_finance_payability',array(__CLASS__,'handle'));
    }
    public static function menu():void{
        if(!function_exists('add_submenu_page'))return;
        add_submenu_page(self::PARENT_SLUG,'Lesson payability','Lesson payability',self::CAPABILITY,self::MENU_SLUG,array(__CLASS__,'render'));
    }

    /**
     * The audited operator command: re-derive the effective evaluation, or record an override.
     *
     * Capability, nonce, a controlled operator reason and a validated evidence triple are all required
     * before the service is asked to append anything.
     */
    public static function handle():void{
        if(!current_user_can(self::MANAGE_CAPABILITY))wp_die('Forbidden','Delnavazan',array('response'=>403));
        check_admin_referer(self::NONCE);
        $post=wp_unslash($_POST);
        $scalar=static fn(string $key):string=>isset($post[$key])&&is_scalar($post[$key])?(string)$post[$key]:'';
        $lessonId=absint($scalar('lesson_id'));
        $teacherId=absint($scalar('teacher_id'));
        $operation=sanitize_key($scalar('payability_operation'));
        $notice=array('type'=>'error','message'=>'The payability action could not be completed; no change was saved.');
        try{
            if($lessonId<1)throw new \InvalidArgumentException('A Lesson is required before payability can be reviewed.');
            $input=array(
                'reason_code'=>sanitize_key($scalar('reason_code')),
                'evidence_channel'=>sanitize_key($scalar('evidence_channel')),
                'evidence_reference'=>$scalar('evidence_reference'),
                'evidence_at'=>$scalar('evidence_at'),
                'note'=>sanitize_textarea_field($scalar('note')),
            );
            // The rendered form carries a per-render command token, so a double submit or a refresh
            // replays the recorded command instead of appending a second evaluation.
            $token=trim($scalar('command_token'));
            if($token===''||strlen($token)>64||preg_match('/^[A-Za-z0-9_-]+$/D',$token)!==1)throw new \InvalidArgumentException('Reload the payability screen and try the action again.');
            $service=new LessonPayabilityService();
            if($operation==='evaluate'){
                $service->evaluateByOperator($lessonId,$input,'finance-payability-operator-evaluate:'.$lessonId.':'.$token);
                $notice=array('type'=>'success','message'=>'Payability was re-derived from the recorded canonical facts. Every earlier evaluation is preserved in history. A draft statement that already includes this Lesson must be withdrawn and re-drafted.');
            }elseif($operation==='override'){
                $disposition=sanitize_key($scalar('disposition'));
                if(!in_array($disposition,array('payable','non_payable'),true))throw new \InvalidArgumentException('An override chooses payable or not payable.');
                $service->override($lessonId,$disposition,$input['reason_code'],$input,'finance-payability-operator-override:'.$lessonId.':'.$token);
                $notice=array('type'=>'success','message'=>'The audited payability override was recorded. The earlier derivation is preserved in history. A draft statement that already includes this Lesson must be withdrawn and re-drafted.');
            }else{
                throw new \InvalidArgumentException('Unsupported payability action.');
            }
        }catch(\Throwable $error){
            $notice=array('type'=>'error','message'=>self::failureCopy($error));
        }
        set_transient(self::noticeKey(),$notice,60);
        wp_safe_redirect(add_query_arg(array('page'=>self::MENU_SLUG,'teacher_id'=>$teacherId,self::NOTICE_QUERY=>'1'),admin_url('admin.php')));
        exit;
    }

    public static function render():void{
        if(!current_user_can(self::CAPABILITY))wp_die('Forbidden','Delnavazan',array('response'=>403));
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $options=(new FinanceTeacherOptionsReadService)->options();
        $teacherId=isset($_GET['teacher_id'])&&is_scalar($_GET['teacher_id'])?absint($_GET['teacher_id']):0;
        if(!(new FinanceTeacherOptionsReadService)->isValid($teacherId))$teacherId=(int)($options[0]->id??0);
        $manage=current_user_can(self::MANAGE_CAPABILITY);
        echo '<div class="wrap"><h1>Lesson payability</h1>';
        echo '<p>Derived payability only. A pending disposition blocks statement issuance.</p>';
        self::notice();
        self::teacherSelector($teacherId,$options);
        if($teacherId<1){echo '<p>No Teacher is available for payability review.</p></div>';return;}
        $rows=(array)$wpdb->get_results($wpdb->prepare("SELECT evaluation.lesson_id,evaluation.disposition,evaluation.basis_code,evaluation.policy_key,evaluation.policy_version,evaluation.override_id,evaluation.applicable_slot,snapshot.derived_amount_minor base_amount_minor,snapshot.currency,snapshot.rate_amount_minor,snapshot.rate_id,snapshot.rate_version,lesson.reference_code lesson_ref,COALESCE(NULLIF(student.display_name,''),NULLIF(student.reference_code,''),'Student') student_name,COALESCE(NULLIF(course.name_en,''),NULLIF(course.name_fa,''),'Course') course_name FROM {$p}finance_payability_evaluations evaluation INNER JOIN {$p}lessons lesson ON lesson.id=evaluation.lesson_id INNER JOIN {$p}finance_lesson_snapshots snapshot ON snapshot.id=evaluation.snapshot_id LEFT JOIN {$p}students student ON student.id=lesson.student_id LEFT JOIN {$p}courses course ON course.id=lesson.course_id WHERE lesson.teacher_id=%d ORDER BY evaluation.lesson_id,evaluation.evaluation_sequence",$teacherId));
        if($wpdb->last_error!=='')throw new \RuntimeException('Payability read unavailable');
        if($manage&&$rows){
            echo '<p class="description">Every action below appends a new evaluation and keeps the recorded history. A re-derivation uses the canonical facts; an override records your reason and evidence. A Lesson an issued or paid statement already records can only change through that statement\'s supersession.</p>';
        }
        $golden=new GoldenHourPayService();
        echo '<table class="widefat striped"><thead><tr><th>Class</th><th>Student / course</th><th>Disposition</th><th>Base pay</th><th>Golden-hour bonus</th><th>Total teacher pay</th><th>Area / window</th><th>Review</th><th>Basis</th><th>Policy</th><th>Override</th><th>Applicability</th>'.($manage?'<th>Reviewed action</th>':'').'</tr></thead><tbody>';
        foreach($rows as $row){
            $url=add_query_arg(array('page'=>'dzn-lesson','id'=>(int)$row->lesson_id),admin_url('admin.php'));
            $classLabel=esc_html((string)($row->lesson_ref?:'Class'));
            if(current_user_can('dzn_manage_lessons'))$classLabel='<a href="'.esc_url($url).'">'.$classLabel.'</a>';
            $disposition=self::disposition((string)$row->disposition);
            $basis=self::basis((string)$row->basis_code);
            $policy=(string)($row->policy_key??'');
            if($policy!=='')$policy.=(int)($row->policy_version??0)>0?' v'.(int)$row->policy_version:'';
            $currency=(string)($row->currency?:'TOM');
            $baseMinor=(int)($row->base_amount_minor??0);
            try {
                $effective=FinanceSnapshotIntegrity::effective((int)$row->lesson_id);
                $baseMinor=(int)$effective['amount_minor'];
                $currency=(string)$effective['currency'];
            } catch (\Throwable) { /* The stored snapshot remains the visible fallback; nothing is repaired. */ }
            $details=$golden->details((int)$row->lesson_id);
            $isPayable=(string)$row->disposition==='payable';
            $bonusMinor=$isPayable&&$details!==null?(int)($details['total_bonus_minor']??0):0;
            $totalMinor=$isPayable?($details===null?$baseMinor:(int)($details['committed_total_minor']??$baseMinor)):0;
            $highest=(int)($details['highest_basis_points']??0);
            $breakdown=(array)($details['window_breakdown']??array());
            $first=(array)($breakdown[0]??array());
            $bonusLabel=$bonusMinor>0
                ? '+'.PricingMoney::format($bonusMinor,$currency).' ('.number_format($highest/100,2).'% on '.(int)($details['eligible_minutes']??0).' minutes)'
                : '—';
            $windowParts=array();
            foreach((array)($details['window_definitions']??array())as$definition){
                $source=(string)($definition['source']??'');
                $label=$source===GoldenHourRule::GLOBAL_IRAN_KEY?'Iran global':$source;
                $windowParts[]=$label.' '.substr((string)($definition['start']??''),0,5).'–'.substr((string)($definition['end']??''),0,5).' '.(string)($definition['timezone']??'');
            }
            $window=$windowParts?implode('; ',$windowParts):'—';
            $review=$details!==null&&($details['review_reason']??null)!==null?'<span class="dzn-badge dzn-badge--gold">'.esc_html((string)$details['review_reason']).'<br>'.esc_html(GoldenHourRule::REVIEW_TEXT).'</span>':'—';
            $current=$row->applicable_slot!==null;
            echo '<tr><td>'.$classLabel.'</td><td>'.esc_html((string)$row->student_name).'<br><small>'.esc_html((string)$row->course_name).'</small></td><td><span class="dzn-badge '.esc_attr($disposition[1]).'">'.esc_html($disposition[0]).'</span></td><td>'.esc_html(PricingMoney::format($baseMinor,$currency)).'</td><td>'.esc_html($bonusLabel).'</td><td>'.esc_html(PricingMoney::format($totalMinor,$currency)).'</td><td>'.esc_html($window).'</td><td>'.$review.'</td><td>'.esc_html($basis).'</td><td>'.esc_html($policy!==''?$policy:'—').'</td><td>'.($row->override_id===null?'—':'<span class="dzn-badge dzn-badge--blue">Override applied</span>').'</td><td>'.esc_html($current?'Current':'History').'</td>'.($manage?'<td>'.($current?self::actionForms((int)$row->lesson_id,$teacherId,$disposition[0]):'—').'</td>':'').'</tr>';
        }
        if(!$rows)echo '<tr><td colspan="'.($manage?13:12).'">No payability evaluations for this Teacher.</td></tr>';
        echo '</tbody></table><p class="description">Base: the snapshotted rate. Golden-hour bonus: percentage × eligible minutes only. Total: the amount the statement authority records. A bonus is committed at the Lesson finance snapshot; later policy changes never rewrite it.</p>';
        self::unevaluated($teacherId,$manage);
        echo '</div>';
    }

    /**
     * A finalised Lesson with a committed snapshot but no evaluation also blocks statement issuance
     * ("no effective payability evaluation yet"). It must be resolvable on this screen too.
     */
    private static function unevaluated(int $teacherId,bool $manage):void{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $rows=(array)$wpdb->get_results($wpdb->prepare("SELECT snapshot.lesson_id,snapshot.derived_amount_minor,snapshot.currency,lesson.reference_code lesson_ref,COALESCE(NULLIF(student.display_name,''),NULLIF(student.reference_code,''),'Student') student_name,COALESCE(NULLIF(course.name_en,''),NULLIF(course.name_fa,''),'Course') course_name FROM {$p}finance_lesson_snapshots snapshot INNER JOIN {$p}lessons lesson ON lesson.id=snapshot.lesson_id LEFT JOIN {$p}students student ON student.id=lesson.student_id LEFT JOIN {$p}courses course ON course.id=lesson.course_id WHERE lesson.teacher_id=%d AND NOT EXISTS(SELECT 1 FROM {$p}finance_payability_evaluations evaluation WHERE evaluation.lesson_id=snapshot.lesson_id)",$teacherId));
        if($wpdb->last_error!=='')throw new \RuntimeException('Payability coverage read unavailable');
        if(!$rows)return;
        echo '<h2>Snapshotted classes with no payability evaluation</h2><p class="description">These classes would block statement issuance until they are evaluated.</p>';
        echo '<table class="widefat striped"><thead><tr><th>Class</th><th>Student / course</th><th>Base pay</th>'.($manage?'<th>Reviewed action</th>':'').'</tr></thead><tbody>';
        foreach($rows as $row){
            $classLabel=esc_html((string)($row->lesson_ref?:'Class'));
            $url=add_query_arg(array('page'=>'dzn-lesson','id'=>(int)$row->lesson_id),admin_url('admin.php'));
            if(current_user_can('dzn_manage_lessons'))$classLabel='<a href="'.esc_url($url).'">'.$classLabel.'</a>';
            echo '<tr><td>'.$classLabel.'</td><td>'.esc_html((string)$row->student_name).'<br><small>'.esc_html((string)$row->course_name).'</small></td><td>'.esc_html(PricingMoney::format((int)$row->derived_amount_minor,(string)$row->currency)).'</td>'.($manage?'<td>'.self::actionForms((int)$row->lesson_id,$teacherId,'Not evaluated yet',false).'</td>':'').'</tr>';
        }
        echo '</tbody></table>';
    }

    /** The two audited actions on the current evaluation, sharing one controlled reason/evidence block. */
    private static function actionForms(int $lessonId,int $teacherId,string $dispositionLabel,bool $allowOverride=true):string{
        $fields=static function(string $operation)use($lessonId,$teacherId):string{
            $out='<input type="hidden" name="action" value="dzn_finance_payability"><input type="hidden" name="payability_operation" value="'.esc_attr($operation).'"><input type="hidden" name="lesson_id" value="'.(int)$lessonId.'"><input type="hidden" name="teacher_id" value="'.(int)$teacherId.'"><input type="hidden" name="command_token" value="'.esc_attr(wp_generate_uuid4()).'">';
            $out.=wp_nonce_field(self::NONCE,'_wpnonce',true,false);
            $out.='<label>Reason <select name="reason_code">';
            foreach(FinanceRule::OPERATOR_REASON_CODES as $reason)$out.='<option value="'.esc_attr($reason).'">'.esc_html(ucfirst(str_replace('_',' ',$reason))).'</option>';
            $out.='</select></label> <label>Evidence <select name="evidence_channel">';
            foreach(FinanceRule::EVIDENCE_CHANNELS as $channel)$out.='<option value="'.esc_attr($channel).'">'.esc_html(ucfirst(str_replace('_',' ',$channel))).'</option>';
            $out.='</select></label><br><label>Evidence reference <input type="text" name="evidence_reference" required maxlength="190" placeholder="Message, document or record reference"></label> <label>Evidence time (UTC) <input type="text" name="evidence_at" required value="'.esc_attr(gmdate('Y-m-d H:i:s')).'" placeholder="YYYY-MM-DD HH:MM:SS"></label><br>';
            return $out;
        };
        $action=esc_url(admin_url('admin-post.php'));
        $out='<details><summary>'.($allowOverride?'Re-derive or override':'Re-derive').'</summary><p class="description">Current disposition: '.esc_html($dispositionLabel).'.</p>';
        $out.='<form method="post" action="'.$action.'">'.$fields('evaluate').'<button class="button">Re-derive from facts</button></form>';
        if($allowOverride){
            $out.='<form method="post" action="'.$action.'">'.$fields('override');
            $out.='<label>Override disposition <select name="disposition"><option value="payable">Payable</option><option value="non_payable">Not payable</option></select></label> <label>Note <input type="text" name="note" maxlength="190"></label> <button class="button">Record override</button></form>';
        }
        $out.='</details>';
        return $out;
    }

    private static function failureCopy(\Throwable $error):string{
        if($error instanceof FinanceRefusalException){
            $copy=OperatorRefusalCopy::sentence($error->reasonCode());
            if($copy!==null&&$copy!=='')return $copy;
            $summary=trim($error->summary());
            if($summary!=='')return rtrim($summary,'.').'.';
        }
        if($error instanceof \InvalidArgumentException){
            $message=trim($error->getMessage());
            if($message!==''&&preg_match('/^[A-Za-z0-9 ,.()\'\-]{3,190}$/D',$message)===1)return $message;
        }
        return 'The payability action could not be completed; no change was saved.';
    }

    private static function noticeKey():string{return 'dzn_payability_notice_'.get_current_user_id();}

    private static function notice():void{
        if(!isset($_GET[self::NOTICE_QUERY]))return;
        $notice=get_transient(self::noticeKey());
        delete_transient(self::noticeKey());
        if(!is_array($notice)||!isset($notice['message']))return;
        $type=($notice['type']??'')==='success'?'notice-success':'notice-error';
        echo '<div class="notice '.esc_attr($type).' is-dismissible"><p>'.esc_html((string)$notice['message']).'</p></div>';
    }

    /** @return array{0:string,1:string} label and badge class */
    private static function disposition(string $value): array {
        return match ($value) {
            'payable' => array('Payable', 'dzn-badge--teal'),
            'non_payable' => array('Not payable', 'dzn-badge--red'),
            'pending' => array('Pending review', 'dzn-badge--gold'),
            'override' => array('Administrator override', 'dzn-badge--blue'),
            'policy' => array('Policy decision', 'dzn-badge--gold'),
            default => array(ucfirst(str_replace('_', ' ', $value)), ''),
        };
    }

    private static function basis(string $value): string {
        return match ($value) {
            'delivered_occurrence' => 'Delivered class',
            'lesson_not_finalised' => 'Class not finalised',
            'delivery_review_required' => 'Delivery review required',
            'presumed_completion_review' => 'Presumed completion needs review',
            'teacher_non_delivery' => 'Teacher did not deliver',
            'academy_obligation' => 'Academy obligation',
            'student_no_show' => 'Student did not attend',
            'interruption' => 'Class interrupted',
            'occurrence_not_attempted' => 'Class did not occur',
            'introductory_non_payable' => 'Introductory policy',
            'administrator_override' => 'Administrator override',
            default => ucfirst(str_replace('_', ' ', $value)),
        };
    }

    private static function teacherSelector(int $selected,array $options):void{
        echo '<form method="get"><input type="hidden" name="page" value="'.esc_attr(self::MENU_SLUG).'"><label>Teacher <select name="teacher_id">';
        foreach($options as $option)echo '<option value="'.(int)$option->id.'"'.selected($selected,(int)$option->id,false).'>'.esc_html((string)$option->label).'</option>';
        echo '</select></label> <button class="button">View payability</button></form>';
    }
}
