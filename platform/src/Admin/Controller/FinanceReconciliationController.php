<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Core\Application\Finance\DeliveryFinancePropagationService;
use Delnavazan\Platform\Core\Application\Finance\FinanceReconciliationService;
use Delnavazan\Platform\Core\Application\Finance\FinancialEvidenceCorrectionService;
use Delnavazan\Platform\Core\Application\Finance\LessonFinanceOrchestrationService;
use Delnavazan\Platform\Core\Application\Finance\Read\FinanceReconciliationReadService;

/**
 * Administrator surface for reconciliation runs, findings and Finance exceptions (contract §11/§14).
 *
 * Runs and findings stay view-only. An **open** Finance exception may be resolved by an operator
 * holding the statement-management authority, with a short note; the resolution goes through
 * FinanceReconciliationService::resolveException, so it keeps the command key, the lock, the
 * compare-and-swap and the audit row. A run still repairs nothing. See OPS-24.
 */
final class FinanceReconciliationController {
    public const CAPABILITY='dzn_view_finance_authority';
    public const MENU_SLUG='dzn-finance-reconciliation';
    public const PARENT_SLUG=Menu::ROOT_SLUG;
    public const RESOLVE_ACTION='dzn_finance_exception_resolve';
    public const RETRY_ACTION='dzn_finance_snapshot_retry';
    public const RETRY_PROPAGATION_ACTION='dzn_finance_propagation_retry';
    public const EVIDENCE_NOTE_ACTION='dzn_finance_evidence_note';
    public const EVIDENCE_PROPOSE_ACTION='dzn_finance_evidence_propose_mapping';
    public const EVIDENCE_APPROVE_ACTION='dzn_finance_evidence_approve_mapping';
    private const NOTICE_KEY='dzn_finance_exception_notice_';

    public static function register():void{
        add_action('admin_menu',array(__CLASS__,'menu'));
        add_action('admin_post_'.self::RESOLVE_ACTION,array(__CLASS__,'handleResolve'));
        add_action('admin_post_'.self::RETRY_ACTION,array(__CLASS__,'handleRetry'));
        add_action('admin_post_'.self::RETRY_PROPAGATION_ACTION,array(__CLASS__,'handleRetryPropagation'));
        add_action('admin_post_'.self::EVIDENCE_NOTE_ACTION,array(__CLASS__,'handleEvidenceNote'));
        add_action('admin_post_'.self::EVIDENCE_PROPOSE_ACTION,array(__CLASS__,'handleEvidenceProposeMapping'));
        add_action('admin_post_'.self::EVIDENCE_APPROVE_ACTION,array(__CLASS__,'handleEvidenceApproveMapping'));
    }
    public static function menu():void{
        if(!function_exists('add_submenu_page'))return;
        add_submenu_page(self::PARENT_SLUG,'Finance reconciliation','Finance reconciliation',self::CAPABILITY,self::MENU_SLUG,array(__CLASS__,'render'));
    }

    public static function handleResolve():void{
        if(!current_user_can('dzn_manage_finance_statements'))wp_die('Forbidden',403);
        check_admin_referer(self::RESOLVE_ACTION);
        $exceptionId=absint($_POST['exception_id']??0);
        $note=trim(sanitize_textarea_field((string)wp_unslash($_POST['resolution_note']??'')));
        $evidenceBatchRunId=absint($_POST['evidence_batch_run_id']??0);
        $commandKey=sanitize_text_field((string)wp_unslash($_POST['command_key']??''));
        if($commandKey==='')$commandKey='finance-exception-'.wp_generate_uuid4();
        try{
            if($exceptionId<1)throw new \InvalidArgumentException('finance_exception_required');
            (new FinanceReconciliationService())->resolveException($exceptionId,array('resolution_note'=>$note,'evidence_batch_run_id'=>$evidenceBatchRunId),$commandKey);
            $notice=array('ok'=>true,'message'=>'Exception resolved and audited. Nothing was repaired automatically.');
        }catch(\Throwable $error){
            error_log('[Delnavazan finance] exception resolution refused: '.get_class($error).' '.$error->getMessage());
            $notice=array('ok'=>false,'message'=>self::message($error));
        }
        set_transient(self::NOTICE_KEY.get_current_user_id(),$notice,120);
        wp_safe_redirect(add_query_arg(array('page'=>self::MENU_SLUG),admin_url('admin.php')));
        exit;
    }

    /**
     * Safely retry one pending Lesson snapshot.
     *
     * The retry re-runs the canonical capture command for the exception's exact Lesson, so it can
     * only converge on the one immutable snapshot; it never creates a second row or counts a Lesson
     * twice. The underlying capture, debt and resolution stay in the Finance application layer.
     */
    public static function handleRetry():void{
        if(!current_user_can('dzn_manage_finance_statements'))wp_die('Forbidden',403);
        check_admin_referer(self::RETRY_ACTION);
        $exceptionId=absint($_POST['exception_id']??0);
        try{
            if($exceptionId<1)throw new \InvalidArgumentException('finance_exception_required');
            global $wpdb;$p=$wpdb->prefix.'dzn_';
            $row=$wpdb->get_row($wpdb->prepare("SELECT reason_code,state,lesson_id,statement_id FROM {$p}finance_exceptions WHERE id=%d",$exceptionId));
            if(!$row||(string)$row->state!=='open'||(string)$row->reason_code!=='snapshot_missing_for_lesson'||(int)$row->lesson_id<1)throw new \InvalidArgumentException('finance_snapshot_retry_not_applicable');
            if((int)($row->statement_id??0)>0)throw new \InvalidArgumentException('finance_snapshot_retry_statement_scoped');
            $result=(new LessonFinanceOrchestrationService())->retryCapture((int)$row->lesson_id);
            if((string)($result['state']??'')!=='captured'){
                $blocker=preg_replace('/[^a-z0-9_]/','',(string)($result['reason']??'finance_pending'))?:'finance_pending';
                error_log('[Delnavazan finance] snapshot retry still pending for lesson '.(int)$row->lesson_id.': '.$blocker);
                throw new \RuntimeException('finance_snapshot_retry_still_pending:'.$blocker);
            }
            $stillOpen=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE id=%d AND state='open'",$exceptionId));
            if($stillOpen>0)throw new \RuntimeException('finance_snapshot_retry_still_pending:exception_not_cleared');
            $notice=array('ok'=>true,'message'=>'Snapshot captured and the pending evidence cleared. The retry is idempotent and never double-counts a Lesson.');
        }catch(\Throwable $error){
            error_log('[Delnavazan finance] snapshot retry refused: '.get_class($error).' '.$error->getMessage());
            $notice=array('ok'=>false,'message'=>self::message($error));
        }
        set_transient(self::NOTICE_KEY.get_current_user_id(),$notice,120);
        wp_safe_redirect(add_query_arg(array('page'=>self::MENU_SLUG),admin_url('admin.php')));
        exit;
    }


    /**
     * Retry a generic post-commit Finance propagation failure from the current effective
     * canonical delivery outcome, then resolve the exception only after convergence is proved.
     */
    public static function handleRetryPropagation():void{
        if(!current_user_can('dzn_manage_finance_statements'))wp_die('Forbidden',403);
        check_admin_referer(self::RETRY_PROPAGATION_ACTION);
        $exceptionId=absint($_POST['exception_id']??0);
        $commandKey=sanitize_text_field((string)wp_unslash($_POST['command_key']??''));
        if($commandKey==='')$commandKey='finance-propagation-retry-'.$exceptionId.'-'.wp_generate_uuid4();
        try{
            if($exceptionId<1)throw new \InvalidArgumentException('finance_exception_required');
            global $wpdb;$p=$wpdb->prefix.'dzn_';
            $row=$wpdb->get_row($wpdb->prepare("SELECT id,reason_code,state,lesson_id FROM {$p}finance_exceptions WHERE id=%d",$exceptionId));
            if(!$row||(string)$row->reason_code!==DeliveryFinancePropagationService::FAILURE_REASON||(int)($row->lesson_id??0)<1)throw new \InvalidArgumentException('finance_propagation_retry_not_applicable');
            if((string)$row->state==='resolved'){
                // The payability derivation and resolution commands are idempotent; a repeated
                // submission after success reports success and creates nothing.
                $notice=array('ok'=>true,'message'=>'This Finance propagation exception was already resolved; no duplicate evaluation or resolution was created.');
            }else{
                if((string)$row->state!=='open')throw new \InvalidArgumentException('finance_propagation_retry_not_applicable');
                $result=(new DeliveryFinancePropagationService())->retry((int)$row->lesson_id);
                $stillOpen=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}finance_exceptions WHERE id=%d AND state='open'",$exceptionId));
                if($stillOpen<1)throw new \RuntimeException('finance_propagation_retry_exception_changed');
                (new FinanceReconciliationService())->resolveException($exceptionId,array('resolution_note'=>'Finance propagation retry converged on the current canonical delivery outcome and effective payability.'),$commandKey);
                $notice=array('ok'=>true,'message'=>'Finance payability propagation converged on the current canonical delivery outcome. The exception was resolved with an audited note (delivery outcome #'.(int)$result['outcome_id'].').');
            }
        }catch(\Throwable $error){
            error_log('[Delnavazan finance] propagation retry refused: '.get_class($error).' '.$error->getMessage());
            $notice=array('ok'=>false,'message'=>self::message($error));
        }
        set_transient(self::NOTICE_KEY.get_current_user_id(),$notice,120);
        wp_safe_redirect(add_query_arg(array('page'=>self::MENU_SLUG),admin_url('admin.php')));
        exit;
    }

    /** Purely informational Finance triage note; no ledger or evidence state changes. */
    public static function handleEvidenceNote():void{
        if(!FinancialEvidenceCorrectionService::canInitiate())wp_die('Forbidden',403);
        check_admin_referer(self::EVIDENCE_NOTE_ACTION);
        $commandKey=sanitize_text_field((string)wp_unslash($_POST['command_key']??''));
        if($commandKey==='')$commandKey='financial-correction-'.wp_generate_uuid4();
        try{
            (new FinancialEvidenceCorrectionService())->recordTriageNote(array(
                'evidence_id'=>absint($_POST['evidence_id']??0),
                'category'=>sanitize_key(wp_unslash((string)($_POST['category']??'triaged'))),
                'note'=>wp_unslash((string)($_POST['note']??'')),
            ),$commandKey);
            $notice=array('ok'=>true,'message'=>'The informational triage note was recorded in the audit trail. No evidence, obligation or balance was changed.');
        }catch(\Throwable $error){
            error_log('[Delnavazan finance] evidence triage note refused: '.get_class($error).' '.$error->getMessage());
            $notice=array('ok'=>false,'message'=>self::correctionMessage($error));
        }
        set_transient(self::NOTICE_KEY.get_current_user_id(),$notice,120);
        wp_safe_redirect(add_query_arg(array('page'=>self::MENU_SLUG),admin_url('admin.php')));
        exit;
    }

    /** Propose an explicit provider-object mapping; it stays pending until a second authorised actor approves it. */
    public static function handleEvidenceProposeMapping():void{
        if(!FinancialEvidenceCorrectionService::canInitiate())wp_die('Forbidden',403);
        check_admin_referer(self::EVIDENCE_PROPOSE_ACTION);
        $commandKey=sanitize_text_field((string)wp_unslash($_POST['command_key']??''));
        if($commandKey==='')$commandKey='financial-correction-'.wp_generate_uuid4();
        try{
            $result=(new FinancialEvidenceCorrectionService())->proposeMapping(array(
                'evidence_id'=>absint($_POST['evidence_id']??0),
                'provider_account_id'=>absint($_POST['provider_account_id']??0),
                'object_kind'=>sanitize_key(wp_unslash((string)($_POST['object_kind']??'charge'))),
                'canonical_kind'=>'obligation',
                'canonical_id'=>absint($_POST['canonical_id']??0),
                'object_reference'=>trim((string)wp_unslash($_POST['object_reference']??'')),
                'note'=>wp_unslash((string)($_POST['note']??'')),
            ),$commandKey);
            $notice=array('ok'=>true,'message'=>'Mapping proposal #' . (int)($result['proposal_id']??0) . ' recorded (sanitized digest only). It changes nothing until a different authorised actor approves it.');
        }catch(\Throwable $error){
            error_log('[Delnavazan finance] evidence mapping proposal refused: '.get_class($error).' '.$error->getMessage());
            $notice=array('ok'=>false,'message'=>self::correctionMessage($error));
        }
        set_transient(self::NOTICE_KEY.get_current_user_id(),$notice,120);
        wp_safe_redirect(add_query_arg(array('page'=>self::MENU_SLUG),admin_url('admin.php')));
        exit;
    }

    /** Secondary independent authorisation: executes the explicit mapping through existing authority. */
    public static function handleEvidenceApproveMapping():void{
        if(!FinancialEvidenceCorrectionService::canApprove())wp_die('Forbidden',403);
        check_admin_referer(self::EVIDENCE_APPROVE_ACTION);
        $commandKey=sanitize_text_field((string)wp_unslash($_POST['command_key']??''));
        if($commandKey==='')$commandKey='financial-correction-'.wp_generate_uuid4();
        try{
            $result=(new FinancialEvidenceCorrectionService())->approveMapping(absint($_POST['proposal_id']??0),array(
                'object_reference'=>trim((string)wp_unslash($_POST['object_reference']??'')),
                'note'=>wp_unslash((string)($_POST['note']??'')),
            ),$commandKey);
            $notice=array('ok'=>true,'message'=>'Mapping approved through the existing provider-object authority (provider object #' . (int)($result['provider_object_id']??0) . '). No provider money movement was performed.');
        }catch(\Throwable $error){
            error_log('[Delnavazan finance] evidence mapping approval refused: '.get_class($error).' '.$error->getMessage());
            $notice=array('ok'=>false,'message'=>self::correctionMessage($error));
        }
        set_transient(self::NOTICE_KEY.get_current_user_id(),$notice,120);
        wp_safe_redirect(add_query_arg(array('page'=>self::MENU_SLUG),admin_url('admin.php')));
        exit;
    }

    private static function correctionMessage(\Throwable $error):string{
        $code=(string)$error->getMessage();
        return match($code){
            'Unauthorized'=>'You do not have the Finance corrective authority for this action.',
            'financial_correction_secondary_authorisation_required'=>'A different authorised actor must approve this mapping; the proposer cannot approve their own mapping.',
            'financial_correction_evidence_not_found'=>'The financial evidence record no longer exists.',
            'financial_correction_evidence_not_eligible'=>'Only unmatched or deferred refund/chargeback evidence can be corrected here.',
            'financial_correction_provider_account_required'=>'Choose a valid provider account.',
            'financial_correction_provider_account_mismatch'=>'The provider account does not match this evidence provider or mode.',
            'financial_correction_provider_account_inactive'=>'The provider account is not active; no mapping can be proposed.',
            'financial_correction_obligation_required'=>'Choose an existing obligation.',
            'financial_correction_obligation_mismatch'=>'The proposed obligation does not match the obligation already attributed to this evidence.',
            'financial_correction_currency_mismatch'=>'The evidence currency does not match the target obligation currency.',
            'financial_correction_object_kind_invalid'=>'Choose a listed provider object kind (charge or intent).',
            'financial_correction_provider_reference_invalid'=>'Enter a valid provider object reference from the verified provider statement.',
            'financial_correction_persistence_failed'=>'The corrective action could not be persisted; nothing was changed.',
            'financial_correction_reference_mismatch'=>'The re-entered provider object reference does not match the approved proposal digest.',
            'financial_correction_note_required'=>'Record a reason note (3–500 characters).',
            'financial_correction_category_invalid'=>'Choose a listed triage category.',
            'financial_correction_required_identifier'=>'Choose the evidence/account/obligation identifier.',
            'financial_correction_command_key_required'=>'The action is missing its unique retry key; reload and try again.',
            'financial_correction_idempotency_conflict'=>'That retry key was already used for a different correction. Reload before trying again.',
            'financial_correction_mapping_exists'=>'That provider object is already actively mapped to the target obligation.',
            'financial_correction_mapping_conflict'=>'That provider object is already actively mapped to a different target; resolve the conflict before proposing another mapping.',
            'financial_correction_proposal_not_found'=>'The mapping proposal no longer exists.',
            'financial_correction_proposal_invalid'=>'The mapping proposal data is invalid; create a fresh proposal.',
            'financial_correction_mapping_failed'=>'The provider-object mapping authority refused the mapping; nothing was changed.',
            'financial_correction_audit_failed'=>'The corrective audit event could not be saved; nothing was changed.',
            'financial_correction_approval_audit_pending'=>'The provider-object mapping is active, but the corrective approval audit could not be saved. No funds moved; retry approval for this proposal to converge the audit.',
            'financial_correction_read_failed'=>'A Finance read failed; nothing was changed. Retry when the database is available.',
            'payment_provider_account_inactive'=>'The provider account is not active; no mapping can be applied.',
            default=>'The correction was refused; nothing was changed.',
        };
    }

    private static function message(\Throwable $error):string{
        $code=(string)$error->getMessage();
        // The retry carries the controlled Finance blocker so the operator can see what to correct;
        // a bare "still pending" sentence was the reason the screen could not be acted on.
        if(str_starts_with($code,'finance_snapshot_retry_still_pending:')){
            $blocker=str_replace('_',' ',substr($code,strlen('finance_snapshot_retry_still_pending:')));
            return 'The snapshot is still pending (' . $blocker . '). The exception was left open; correct that Finance blocker, then retry.';
        }
        return match($code){
            'finance_exception_required'=>'Choose the exception to resolve.',
            'finance_reconciliation_evidence_required'=>'Resolving a lesson-less snapshot exception requires the completed statement batch run ID and a fresh Teacher/period preview.',
            'finance_reconciliation_evidence_invalid'=>'The selected batch run is not a completed Teacher/period evidence run covering this exception.',
            'finance_reconciliation_evidence_missing'=>'The Teacher/period preview still reports missing or pending Finance facts; recover them before resolving this exception.',
            'finance_reconciliation_evidence_unavailable'=>'The Teacher/period preview could not be read; nothing was resolved.',
            'finance_reconciliation_evidence_empty'=>'The selected batch period has no active Lessons for this Teacher; choose the authoritative batch period.',
            'finance_reconciliation_evidence_period_invalid'=>'The selected batch run has no valid historical period.',
            'finance_reconciliation_evidence_provenance_missing'=>'No completed statement batch run records this Teacher\'s snapshot-missing gap with a traceable period; leave this legacy exception open and escalate.',
            'finance_parent_not_live'=>'This exception changed while you were working. Reload and review it.',
            'finance_vocabulary_member_not_allowed'=>'Record a short note that explains the resolution.',
            'snapshot_lesson_not_finalised'=>'Only a completed, finalised Lesson can have its snapshot captured. Complete or finalise the Lesson first, then retry.',
            'finance_snapshot_retry_not_applicable'=>'Only an open pending-snapshot exception that names a Lesson can be retried.',
            'finance_snapshot_retry_statement_scoped'=>'This snapshot exception is attached to a Statement; Retry capture cannot clear it. Review or withdraw/re-draft the Statement, or resolve it through Finance reconciliation.',
            'finance_snapshot_retry_still_pending'=>'The snapshot is still pending; the underlying Finance blocker is unchanged.',
            'finance_propagation_retry_not_applicable'=>'Only an open delivery-propagation failure exception that names a Lesson can be retried here.',
            'finance_propagation_lesson_required'=>'This propagation exception has no Lesson to re-derive.',
            'finance_propagation_outcome_missing'=>'No effective canonical delivery outcome exists for this Lesson; confirm the attendance outcome before retrying.',
            'finance_propagation_not_converged'=>'Payability was re-derived but still does not name the current delivery outcome; the exception remains open.',
            'finance_propagation_retry_exception_changed'=>'This exception changed while you were working; reload and review it.',
            'delivery_correction_propagation_failed'=>'Finance payability has not converged on the current attendance outcome. Retry propagation after repairing the Finance blocker; the exception cannot be closed before convergence.',
            'statement_supersession_required'=>'An issued statement still records this Lesson. Supersede the affected statement in Teacher payments before retrying or resolving this exception.',
            'statement_reversal_required'=>'A paid statement still records this Lesson. Reverse the recorded payment in Teacher payments (preserving payment evidence) and rebuild the statement before retrying.',
            'snapshot_missing_for_lesson'=>'This Lesson has no Finance snapshot yet. Retry snapshot capture or complete the Lesson first, then retry propagation.',
            'Unauthorized'=>'You do not have the statement-management authority.',
            default=>'The exception could not be resolved; nothing was changed.',
        };
    }

    private static function notice():?array{
        $key=self::NOTICE_KEY.get_current_user_id();
        $notice=get_transient($key);
        if(!is_array($notice))return null;
        delete_transient($key);
        return $notice;
    }

    public static function render():void{
        if(!current_user_can(self::CAPABILITY))wp_die('Forbidden','Delnavazan',array('response'=>403));
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        echo '<div class="wrap"><h1>Finance reconciliation</h1>';
        $notice=self::notice();
        if(is_array($notice))echo '<div class="notice '.($notice['ok']?'notice-success':'notice-error').' inline is-dismissible"><p>'.esc_html((string)$notice['message']).'</p></div>';
        echo '<div class="notice notice-info"><p><strong>Pending Lesson snapshots:</strong> where an exception names a Lesson and is not attached to a Statement, use <em>Retry snapshot capture</em>. The retry creates the missing snapshot and clears the exception when it succeeds; it is safe to repeat and never double-counts. Rows without a Lesson ID cannot be retried because no exact Lesson can be targeted. Statement-scoped exceptions cannot be cleared by Retry capture alone; review or withdraw/re-draft the Statement. <strong>Resolve without repair</strong> is not a retry: it closes the exception with a note and does not create a snapshot or change an amount. If the retry says the Lesson is not finalised, complete or finalise the Lesson first.</p>'
            .'<p>Runs and findings are read-only and repair nothing. A blocking finding keeps the Teacher\'s statement refused for the period it covers until that exception is resolved.</p><p><strong>Lesson-less snapshot exceptions</strong> require a completed statement batch run that originated the gap plus a fresh per-Teacher/per-period preview with zero missing snapshots/payability facts. Choose the run from the evidence selector on the exception; the resolution revalidates the preview live and records its digest, and ambiguous cases stay open. No WP-CLI step is required for routine reconciliation.</p><p><strong>Attendance/delivery correction exceptions:</strong> an issued statement blocks correction propagation until it is superseded; a paid statement must follow the controlled payment-reversal/statement lifecycle first. Statement-blocker rows are informational exceptions whose own Resolve is available only after the statement guard is clear and effective payability has converged. A generic propagation failure stays open until Retry Finance propagation converges on the current delivery outcome; a generic Resolve cannot bypass that convergence proof.</p></div>';
        $exceptions=(array)$wpdb->get_results("SELECT reason_code,severity,state,COUNT(*) AS total FROM {$p}finance_exceptions GROUP BY reason_code,severity,state ORDER BY reason_code");
        echo '<h2>Exceptions by reason</h2><table class="widefat"><thead><tr><th>Reason</th><th>Severity</th><th>State</th><th>Count</th></tr></thead><tbody>';
        foreach($exceptions as $row)echo '<tr><td>'.esc_html((string)$row->reason_code).'</td><td>'.esc_html((string)$row->severity).'</td><td>'.esc_html((string)$row->state).'</td><td>'.esc_html((string)$row->total).'</td></tr>';
        echo '</tbody></table>';

        $canResolve=current_user_can('dzn_manage_finance_statements');
        $batchEvidence=self::batchEvidenceRunsByTeacher();
        $wpdb->last_error='';
        $previousSuppress=$wpdb->suppress_errors(true);
        $open=(array)$wpdb->get_results("SELECT e.id,e.reference_code,e.reason_code,e.severity,e.summary,e.safe_detail,e.teacher_id,e.lesson_id,e.statement_id,e.last_seen_at,e.occurrence_count,e.created_at,
                t.display_name teacher_name,t.reference_code teacher_reference,
                l.record_model lesson_record_model,l.lesson_type,
                s.display_name student_name,s.reference_code student_reference,
                c.name_en course_name_en,c.name_fa course_name_fa,
                i.name_en instrument_name_en,i.name_fa instrument_name_fa,
                st.period_label statement_period_label,st.period_timezone statement_period_timezone,st.state statement_state,
                COALESCE(outcome.occurrence_starts_at_utc,canonical_schedule.starts_at_utc,legacy_schedule.starts_at_utc) occurrence_start_utc
             FROM {$p}finance_exceptions e
             LEFT JOIN {$p}teachers t ON t.id=e.teacher_id
             LEFT JOIN {$p}lessons l ON l.id=e.lesson_id
             LEFT JOIN {$p}students s ON s.id=l.student_id
             LEFT JOIN {$p}courses c ON c.id=l.course_id
             LEFT JOIN {$p}instruments i ON i.id=c.instrument_id
             LEFT JOIN {$p}finance_statements st ON st.id=e.statement_id
             LEFT JOIN {$p}canonical_lesson_delivery_outcomes outcome ON outcome.lesson_id=l.id AND outcome.applicable_slot=1
             LEFT JOIN {$p}canonical_lesson_schedule_versions canonical_schedule ON canonical_schedule.lesson_id=l.id AND canonical_schedule.applicable_slot=1
             LEFT JOIN {$p}lesson_schedule_versions legacy_schedule ON legacy_schedule.lesson_id=l.id AND legacy_schedule.id=l.current_schedule_version_id AND legacy_schedule.superseded_at IS NULL
             WHERE e.state='open' ORDER BY e.id DESC LIMIT 50");
        $openQueryFailed=$wpdb->last_error!=='';
        $wpdb->suppress_errors($previousSuppress);
        if($openQueryFailed)$open=array();
        $missingSnapshotWithoutLesson=0;
        echo '<h2>Open exceptions</h2>';
        if($openQueryFailed){
            echo '<div class="notice notice-error inline"><p>Open Finance exceptions could not be read right now; no action can be taken until the Finance database read succeeds. This is an unavailable state, not an empty queue.</p></div>';
        }elseif($open===array()){echo '<p>No open Finance exception.</p>';}
        else{
            if(!$batchEvidence['ok'])echo '<div class="notice notice-warning inline"><p>The completed batch-run evidence list could not be read; lesson-less resolution still requires the correct batch run ID and live revalidation.</p></div>';
            $groups=array();
            foreach($open as $row){
                $teacherId=(int)($row->teacher_id??0);
                $teacherName=trim((string)($row->teacher_name??''));
                if($teacherName==='')$teacherName=$teacherId>0?'Teacher #'.$teacherId:'Teacher not recorded';
                $periodLabel=self::exceptionPeriodLabel($row,$batchEvidence);
                $groupKey=$teacherId.'|'.$periodLabel;
                if(!isset($groups[$groupKey]))$groups[$groupKey]=array('teacher_id'=>$teacherId,'teacher_name'=>$teacherName,'teacher_reference'=>trim((string)($row->teacher_reference??'')),'period_label'=>$periodLabel,'rows'=>array());
                $groups[$groupKey]['rows'][]=$row;
            }
            uasort($groups,static fn(array $a,array $b):int=>strcasecmp($a['teacher_name'],$b['teacher_name'])?:strcmp($a['period_label'],$b['period_label']));
            echo '<p>Open exceptions are grouped by Teacher and affected financial period. Each underlying exception row is preserved.</p>';
            foreach($groups as $group){
                $rows=$group['rows'];
                echo '<details class="dzn-finance-reconciliation-group" open><summary><strong>'.esc_html($group['teacher_name']).'</strong>'.($group['teacher_reference']!==''?' · '.esc_html($group['teacher_reference']):'').' · '.esc_html($group['period_label']).' · '.count($rows).' open exception(s)</summary>';
                echo '<table class="widefat"><thead><tr><th>Problem</th><th>Teacher / student / class</th><th>Impact and recommended action</th><th>Safe automatic repair?</th><th>Resolution result</th>'.($canResolve?'<th>Action</th>':'').'</tr></thead><tbody>';
                foreach($rows as $row){
                    $reference=trim((string)($row->reference_code??''));
                    $safeDetail=trim((string)($row->safe_detail??''));
                    $occurrences=max(1,(int)($row->occurrence_count??1));
                    $lastSeen=trim((string)($row->last_seen_at??''));
                    $isSnapshot=(string)($row->reason_code??'')==='snapshot_missing_for_lesson';
                    $hasLesson=(int)($row->lesson_id??0)>0;
                    $hasStatement=(int)($row->statement_id??0)>0;
                    if($isSnapshot&&!$hasLesson)$missingSnapshotWithoutLesson++;
                    $student=trim((string)($row->student_name??''));
                    $studentRef=trim((string)($row->student_reference??''));
                    $course=trim((string)($row->course_name_en??''))?:trim((string)($row->course_name_fa??''));
                    $instrument=trim((string)($row->instrument_name_en??''))?:trim((string)($row->instrument_name_fa??''));
                    $classLabel=trim($instrument.($instrument!==''&&$course!==''?' · ':'').$course);
                    if($classLabel==='')$classLabel='Course/instrument not recorded';
                    $classDate=self::formatLocalDateTime(isset($row->occurrence_start_utc)?(string)$row->occurrence_start_utc:null,$hasStatement?(string)($row->statement_period_timezone??''):'');
                    echo '<tr><td><strong>'.esc_html(self::issueReasonText($row)).'</strong><br><small>'.esc_html((string)($row->summary??'')).'</small>'.($safeDetail!==''?'<br><small><strong>Recorded detail:</strong> '.esc_html($safeDetail).'</small>':'').'</td>';
                    echo '<td><strong>Teacher:</strong> '.esc_html(trim((string)($row->teacher_name??''))?:($group['teacher_name'])).'<br><strong>Student:</strong> '.esc_html($student!==''?($student.($studentRef!==''?' · '.$studentRef:'')):'Not recorded on this exception').'<br><strong>Class:</strong> '.esc_html($classLabel).'<br><strong>Class date:</strong> '.esc_html($classDate).'<br><strong>Financial period:</strong> '.esc_html($group['period_label']).'</td>';
                    echo '<td><strong>Impact:</strong> '.esc_html(self::blockedImpactText($row)).'<br><strong>Recommended action:</strong> '.esc_html(self::recommendedActionText($row)).'</td>';
                    echo '<td>'.esc_html(self::safeRepairText($row)).'</td><td>'.esc_html(self::resolutionResultText($row)).'</td>';
                    if($canResolve){
                        $batchOptions=$isSnapshot&&!$hasLesson&&$group['teacher_id']>0&&isset($batchEvidence['by_teacher'][$group['teacher_id']])?(array)$batchEvidence['by_teacher'][$group['teacher_id']]:array();
                        $reasonCode=(string)($row->reason_code??'');
                        $propagationFailure=$reasonCode===DeliveryFinancePropagationService::FAILURE_REASON;
                        $statementBlocker=in_array($reasonCode,DeliveryFinancePropagationService::STATEMENT_BLOCKERS,true);
                        $statementBlockerRepaired=$statementBlocker&&$hasLesson?(new DeliveryFinancePropagationService())->statementBlockerRepaired((int)$row->lesson_id,$reasonCode):false;
                        $allowResolve=!$propagationFailure&&(!$statementBlocker||$statementBlockerRepaired);
                        if($allowResolve){
                            echo '<td><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'
                                .'<input type="hidden" name="action" value="'.esc_attr(self::RESOLVE_ACTION).'">'
                                .'<input type="hidden" name="exception_id" value="'.esc_attr((string)$row->id).'">'
                                .'<input type="hidden" name="command_key" value="'.esc_attr('finance-exception-'.$row->id.'-'.wp_generate_uuid4()).'">'
                                .wp_nonce_field(self::RESOLVE_ACTION,'_wpnonce',true,false);
                            if($isSnapshot&&!$hasLesson){
                                $listId='dzn-finance-batch-evidence-'.$row->id;
                                if($batchOptions!==array()){
                                    echo '<label>Completed batch run that recorded this gap<input type="text" inputmode="numeric" pattern="[0-9]+" name="evidence_batch_run_id" required list="'.esc_attr($listId).'"><datalist id="'.esc_attr($listId).'">';
                                    foreach($batchOptions as $option)echo '<option value="'.esc_attr((string)$option['id']).'">Run #'.esc_html((string)$option['id']).' · '.esc_html((string)$option['period_label']).'</option>';
                                    echo '</datalist></label> <small>Choose a suggested run or enter the authoritative completed batch-run ID.</small> ';
                                }elseif(!$batchEvidence['ok']){
                                    echo '<label>Completed statement batch run ID<input type="text" inputmode="numeric" pattern="[0-9]+" name="evidence_batch_run_id" required></label> <small>The batch-run evidence list could not be read; enter the authoritative completed batch-run ID or retry after the repair.</small> ';
                                }else{
                                    echo '<label>Completed statement batch run ID<input type="text" inputmode="numeric" pattern="[0-9]+" name="evidence_batch_run_id" required></label> <small>No qualifying completed batch run was found; complete a batch for the affected period that records this gap, or leave open and escalate.</small> ';
                                }
                            }
                            echo '<label>Resolution note<input type="text" name="resolution_note" maxlength="190" required></label> '
                                .'<button class="button button-small">'.($statementBlocker?'Resolve repaired exception':'Resolve without repair').'</button></form>';
                        }else{
                            echo '<td>';
                        }
                        if($propagationFailure&&$hasLesson){
                            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin-top:6px">'
                                .'<input type="hidden" name="action" value="'.esc_attr(self::RETRY_PROPAGATION_ACTION).'">'
                                .'<input type="hidden" name="exception_id" value="'.esc_attr((string)$row->id).'">'
                                .'<input type="hidden" name="command_key" value="'.esc_attr('finance-propagation-retry-'.$row->id.'-'.wp_generate_uuid4()).'">'
                                .wp_nonce_field(self::RETRY_PROPAGATION_ACTION,'_wpnonce',true,false)
                                .'<button class="button button-small">Retry Finance propagation</button><br><small>Re-derives payability from the current delivery outcome and clears this exception only after convergence.</small></form>';
                        }
                        if($statementBlocker&&$group['teacher_id']>0){
                            $statementsUrl=add_query_arg(array('page'=>FinanceAdminController::MENU_SLUG,'tab'=>FinanceAdminController::TAB_STATEMENTS,'teacher_id'=>$group['teacher_id']),admin_url('admin.php'));
                            $payabilityUrl=add_query_arg(array('page'=>FinancePayabilityController::MENU_SLUG,'teacher_id'=>$group['teacher_id']),admin_url('admin.php'));
                            echo '<p><a class="button button-small" href="'.esc_url($statementsUrl).'">Open Teacher statements</a> <a class="button button-small" href="'.esc_url($payabilityUrl).'">Open Lesson payability</a></p><small>'.($statementBlockerRepaired?'The statement blocker is repaired and payability converged; you may resolve with an audited note.':'Repair the statement and re-derive payability first; Resolve is unavailable until convergence is proved.').'</small>';
                        }
                        if($isSnapshot&&$hasLesson&&!$hasStatement){
                            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin-top:6px">'
                                .'<input type="hidden" name="action" value="'.esc_attr(self::RETRY_ACTION).'">'
                                .'<input type="hidden" name="exception_id" value="'.esc_attr((string)$row->id).'">'
                                .wp_nonce_field(self::RETRY_ACTION,'_wpnonce',true,false)
                                .'<button class="button button-small">Retry snapshot capture</button><br><small>Creates the missing snapshot.</small></form>';
                        }elseif($isSnapshot&&$hasStatement){
                            echo '<br><small>Statement-scoped exception; Retry cannot clear it. Review or withdraw/re-draft the Statement.</small>';
                        }elseif($isSnapshot){
                            echo '<br><small>Retry needs a Lesson ID; this row cannot target a Lesson.</small>';
                        }
                        echo '</td>';
                    }
                    echo '</tr>';
                    echo '<tr><td colspan="'.($canResolve?6:5).'"><details><summary>Technical details</summary><small>'
                        .'Reference: '.esc_html($reference!==''?$reference:'—').' · Exception #'.esc_html((string)$row->id).' · Reason code: '.esc_html((string)($row->reason_code??'')).' · Severity: '.esc_html((string)($row->severity??''))
                        .' · Teacher ID: '.esc_html((string)($row->teacher_id??'—')).' · Lesson ID: '.esc_html((string)($row->lesson_id??'—')).' · Statement ID: '.esc_html((string)($row->statement_id??'—'))
                        .' · Statement state: '.esc_html((string)($row->statement_state??'—')).' · Lesson model/type: '.esc_html((string)($row->lesson_record_model??'—').' / '.(string)($row->lesson_type??'—'))
                        .' · Recorded: '.esc_html((string)($row->created_at??'—')).' UTC · Last seen: '.esc_html($lastSeen!==''?$lastSeen:(string)($row->created_at??'—')).' UTC · Seen: '.esc_html((string)$occurrences).'×'
                        .'</small></details></td></tr>';
                }
                echo '</tbody></table></details>';
            }
            if($missingSnapshotWithoutLesson>0)echo '<div class="notice notice-warning inline"><p><strong>Retry is unavailable for '.esc_html((string)$missingSnapshotWithoutLesson).' pending-snapshot exception(s) shown here:</strong> no Lesson ID is recorded, so Retry cannot target an exact Lesson. Resolve requires a completed statement batch run that originated the gap and a fresh per-Teacher/per-period preview with zero missing snapshots/payability facts. Select the run from the evidence selector where available, keep ambiguous cases open, and use the live revalidation result shown after submission.</p></div>';
            if(!$canResolve)echo '<p class="description">Resolving an exception needs the statement-management authority.</p>';
        }
        if($canResolve){
            $wpdb->last_error='';
            $previousSuppress=$wpdb->suppress_errors(true);
            $resolved=(array)$wpdb->get_results("SELECT e.id,e.reference_code,e.reason_code,e.resolved_at,e.resolution_note,t.display_name teacher_name FROM {$p}finance_exceptions e LEFT JOIN {$p}teachers t ON t.id=e.teacher_id WHERE e.state='resolved' ORDER BY e.resolved_at DESC,e.id DESC LIMIT 10");
            $resolvedQueryFailed=$wpdb->last_error!=='';
            $wpdb->suppress_errors($previousSuppress);
            if($resolvedQueryFailed){
                echo '<div class="notice notice-error inline"><p>Recently resolved Finance exceptions could not be read right now; this is unavailable state, not an empty list.</p></div>';
            }elseif($resolved!==array()){
                echo '<details class="dzn-finance-settings-section" id="resolved-finance-exceptions"><summary><strong>Recently resolved exceptions</strong> · '.count($resolved).'</summary>';
                echo '<table class="widefat"><thead><tr><th>Reference</th><th>Teacher</th><th>Reason</th><th>Resolved at (UTC)</th><th>Resolution result</th></tr></thead><tbody>';
                foreach($resolved as $row){
                    $note=trim((string)($row->resolution_note??''));
                    $noteLength=function_exists('mb_strlen')?mb_strlen($note):strlen($note);
                    $noteResult=$note!==''?'Resolved — closed with recorded note evidence ('.esc_html((string)$noteLength).' characters)':'Resolved — closed without a recorded note';
                    echo '<tr><td>'.esc_html(trim((string)($row->reference_code??''))?:'#'.(int)$row->id).'</td><td>'.esc_html(trim((string)($row->teacher_name??''))?:'Teacher not recorded').'</td><td>'.esc_html(self::issueReasonText($row)).'</td><td>'.esc_html((string)($row->resolved_at??'')).'</td><td>'.$noteResult.'; no amount was changed automatically.</td></tr>';
                }
                echo '</tbody></table></details>';
            }
        }

        if(current_user_can(FinancialEvidenceCorrectionService::VIEW_CAPABILITY)){
            echo '<h2>Financial evidence corrections (scoped ORP workflow)</h2>';
            echo '<div class="notice notice-info inline"><p>Triage notes are informational and require one Finance authority. Any explicit provider-object mapping that could alter refundable balances, entitlements or obligations stays pending until a <strong>different</strong> authorised actor approves it with the provider object reference from the verified provider statement. Raw provider references are never stored; only digests are persisted. No funds are moved by this workflow.</p></div>';
            try{
                $correction=new FinancialEvidenceCorrectionService();
                $evidenceRows=$correction->listEvidence(50);
                $proposals=$correction->listProposals(50);
                $canInitiate=FinancialEvidenceCorrectionService::canInitiate();
                $canApprove=FinancialEvidenceCorrectionService::canApprove();
                echo '<h3>Unmatched / deferred financial evidence (sanitized)</h3>';
                if($evidenceRows===array())echo '<p>No unmatched or deferred refund/chargeback evidence.</p>';
                else{
                    echo '<table class="widefat"><thead><tr><th>Evidence</th><th>Kind</th><th>Provider</th><th>State</th><th>Amount</th><th>Currency</th><th>Occurred</th><th>Obligation</th>'.($canInitiate?'<th>Informational triage</th><th>Propose mapping</th>':'').'</tr></thead><tbody>';
                    foreach($evidenceRows as $row){
                        echo '<tr><td>'.esc_html((string)$row['evidence_id']).'</td><td>'.esc_html((string)$row['evidence_kind']).'</td><td>'.esc_html((string)$row['provider_key']).'</td><td>'.esc_html((string)$row['processing_state']).'</td><td>'.esc_html((string)($row['amount_minor']??'—')).'</td><td>'.esc_html((string)($row['currency']??'—')).'</td><td>'.esc_html((string)($row['provider_occurred_at']??'—')).'</td><td>'.esc_html((string)($row['obligation_id']??'—')).'</td>';
                        if($canInitiate){
                            echo '<td><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'
                                .'<input type="hidden" name="action" value="'.esc_attr(self::EVIDENCE_NOTE_ACTION).'"><input type="hidden" name="evidence_id" value="'.esc_attr((string)$row['evidence_id']).'"><input type="hidden" name="command_key" value="'.esc_attr('financial-note-'.wp_generate_uuid4()).'">'
                                .wp_nonce_field(self::EVIDENCE_NOTE_ACTION,'_wpnonce',true,false)
                                .'<select name="category">'; foreach(FinancialEvidenceCorrectionService::noteCategories() as $category)echo '<option value="'.esc_attr($category).'">'.esc_html($category).'</option>'; echo '</select> '
                                .'<input type="text" name="note" maxlength="500" required placeholder="Triage note"> <button class="button button-small">Record note</button></form></td>';
                            echo '<td><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'
                                .'<input type="hidden" name="action" value="'.esc_attr(self::EVIDENCE_PROPOSE_ACTION).'"><input type="hidden" name="evidence_id" value="'.esc_attr((string)$row['evidence_id']).'"><input type="hidden" name="command_key" value="'.esc_attr('financial-propose-'.wp_generate_uuid4()).'">'
                                .wp_nonce_field(self::EVIDENCE_PROPOSE_ACTION,'_wpnonce',true,false)
                                .'<label>Account <input type="number" name="provider_account_id" min="1" required></label> '
                                .'<label>Object <select name="object_kind"><option value="charge">charge</option><option value="intent">intent</option></select></label> '
                                .'<label>Obligation <input type="number" name="canonical_id" min="1" value="'.esc_attr((string)($row['obligation_id']??'')).'" required></label><br>'
                                .'<label>Provider object reference <input type="text" name="object_reference" maxlength="191" required></label> '
                                .'<label>Reason <input type="text" name="note" maxlength="500" required></label> '
                                .'<button class="button button-small">Propose mapping</button></form></td>';
                        }
                        echo '</tr>';
                    }
                    echo '</tbody></table>';
                }
                echo '<h3>Mapping proposals</h3>';
                if($proposals===array())echo '<p>No mapping proposals.</p>';
                else{
                    echo '<table class="widefat"><thead><tr><th>#</th><th>Evidence</th><th>Account</th><th>Object</th><th>Target</th><th>Note</th><th>State</th><th>Proposed by</th><th>Approved by</th>'.($canApprove?'<th>Secondary approval</th>':'').'</tr></thead><tbody>';
                    $currentUser=(int)get_current_user_id();
                    foreach($proposals as $proposal){
                        echo '<tr><td>'.esc_html((string)$proposal['proposal_id']).'</td><td>'.esc_html((string)$proposal['evidence_id']).'</td><td>'.esc_html((string)$proposal['provider_account_id']).'</td><td>'.esc_html((string)$proposal['object_kind']).'</td><td>'.esc_html((string)$proposal['canonical_kind'].' #'.(string)$proposal['canonical_id']).'</td><td>'.esc_html((string)$proposal['note']).'</td><td>'.esc_html((string)$proposal['state']).'</td><td>'.esc_html((string)$proposal['proposed_by']).'</td><td>'.esc_html((string)($proposal['approved_by']??'—')).'</td>';
                        if($canApprove){
                            echo '<td>';
                            if((string)$proposal['state']!=='pending')echo 'Already approved.';
                            elseif((int)$proposal['proposed_by']===$currentUser)echo 'Proposer cannot self-approve; a different authorised actor must approve.';
                            else{
                                echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'
                                    .'<input type="hidden" name="action" value="'.esc_attr(self::EVIDENCE_APPROVE_ACTION).'"><input type="hidden" name="proposal_id" value="'.esc_attr((string)$proposal['proposal_id']).'"><input type="hidden" name="command_key" value="'.esc_attr('financial-approve-'.wp_generate_uuid4()).'">'
                                    .wp_nonce_field(self::EVIDENCE_APPROVE_ACTION,'_wpnonce',true,false)
                                    .'<label>Re-enter provider object reference <input type="text" name="object_reference" maxlength="191" required></label> '
                                    .'<label>Approval note <input type="text" name="note" maxlength="500" required></label> '
                                    .'<button class="button button-small">Approve mapping</button></form>';
                            }
                            echo '</td>';
                        }
                        echo '</tr>';
                    }
                    echo '</tbody></table>';
                }
            }catch(\Throwable $error){
                error_log('[Delnavazan finance] evidence correction read failed: '.get_class($error));
                echo '<div class="notice notice-error inline"><p>Financial evidence correction data is unavailable right now; no action can be taken.</p></div>';
            }
        }

        $runId=(int)($wpdb->get_var("SELECT id FROM {$p}finance_reconciliation_runs ORDER BY id DESC LIMIT 1")?:0);
        if($runId>0){
            $run=(new FinanceReconciliationReadService())->run($runId);
            echo '<h2>Latest run</h2><p>State: '.esc_html((string)$run['state']).' — mismatches: '.esc_html((string)$run['mismatch_count']).'</p>';
            echo '<table class="widefat"><thead><tr><th>Code</th><th>Severity</th><th>Lesson</th><th>Expected</th><th>Observed</th></tr></thead><tbody>';
            foreach((array)$run['findings'] as $finding)echo '<tr><td>'.esc_html((string)$finding['finding_code']).'</td><td>'.esc_html((string)$finding['severity']).'</td><td>'.esc_html((string)($finding['lesson_id']??'')).'</td><td>'.esc_html((string)($finding['expected_amount_minor']??'')).'</td><td>'.esc_html((string)($finding['observed_amount_minor']??'')).'</td></tr>';
            echo '</tbody></table>';
        }
        echo '</div>';
    }
    /** Completed batch runs whose recorded teacher rows contain a strict snapshot-missing gap. */
    private static function batchEvidenceRunsByTeacher(): array{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $wpdb->last_error='';
        $previousSuppress=$wpdb->suppress_errors(true);
        $rows=$wpdb->get_results("SELECT id,result_json FROM {$p}finance_statement_batch_runs WHERE state='completed' ORDER BY id DESC LIMIT 100");
        $failed=$wpdb->last_error!=='';
        $wpdb->suppress_errors($previousSuppress);
        if($failed||!is_array($rows))return array('ok'=>false,'by_teacher'=>array());
        $by=array();
        foreach($rows as $run){
            $decoded=json_decode((string)($run->result_json??''),true);
            if(!is_array($decoded))continue;
            $period=FinanceReconciliationService::batchRunPeriod($run);
            $label=trim((string)($decoded['period_label']??''));
            if($label===''&&$period!==null)$label=substr((string)$period[0],0,10).' → '.substr((string)$period[1],0,10).' UTC';
            if($label==='')$label='Period unavailable';
            foreach((array)($decoded['teachers']??array()) as $teacherRow){
                if(!is_array($teacherRow))continue;
                $teacherId=(int)($teacherRow['teacher_id']??0);
                if($teacherId<1||!FinanceReconciliationService::batchRunRecordedSnapshotGap($run,$teacherId))continue;
                $by[$teacherId][]=array('id'=>(int)$run->id,'period_label'=>$label,'period'=>$period);
            }
        }
        foreach($by as $teacherId=>$list)$by[$teacherId]=array_slice($list,0,20);
        return array('ok'=>true,'by_teacher'=>$by);
    }

    private static function exceptionPeriodLabel(object $row,array $batchEvidence):string{
        $statementLabel=trim((string)($row->statement_period_label??''));
        if($statementLabel!=='')return $statementLabel;
        $teacherId=(int)($row->teacher_id??0);
        $runs=$teacherId>0&&isset($batchEvidence['by_teacher'][$teacherId])?(array)$batchEvidence['by_teacher'][$teacherId]:array();
        $occurrence=trim((string)($row->occurrence_start_utc??''));
        if($occurrence!==''){
            foreach($runs as $run){
                $period=isset($run['period'])&&is_array($run['period'])?$run['period']:null;
                if($period!==null&&count($period)>=2&&$occurrence>=(string)$period[0]&&$occurrence<(string)$period[1])return (string)$run['period_label'];
            }
            $ts=strtotime($occurrence.' UTC');
            if($ts!==false)return gmdate('F Y',$ts).' (class occurrence month, UTC)';
        }
        if($runs!==array())return (string)$runs[0]['period_label'];
        return 'Financial period not recorded on exception';
    }

    private static function formatLocalDateTime(?string $utc,string $timezone=''):string{
        if($utc===null||trim($utc)==='')return 'Class date unavailable';
        $zone=$timezone!==''?$timezone:(function_exists('wp_timezone_string')?wp_timezone_string():'UTC');
        try{$dt=(new \DateTimeImmutable($utc,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($zone));return $dt->format('Y-m-d H:i').' '.$dt->getTimezone()->getName();}
        catch(\Throwable $error){return $utc.' UTC';}
    }

    private static function issueReasonText(object $row):string{
        $reason=(string)($row->reason_code??'');
        $labels=array(
            'snapshot_missing_for_lesson'=>'Missing finance snapshot',
            'statement_supersession_required'=>'Attendance correction blocked by an issued statement',
            'statement_reversal_required'=>'Attendance correction blocked by a paid statement',
            DeliveryFinancePropagationService::FAILURE_REASON=>'Attendance correction Finance propagation failed',
        );
        return $labels[$reason]??ucwords(str_replace('_',' ',$reason!==''?$reason:'finance issue'));
    }

    private static function blockedImpactText(object $row):string{
        $reason=(string)($row->reason_code??'');
        if($reason==='snapshot_missing_for_lesson'){
            if((int)($row->statement_id??0)>0)return 'Statement issuance is blocked until this exception is resolved; the draft may still be withdrawn.';
            return 'Teacher statement generation and issuance are blocked for this teacher/period; no payment can be recorded until a valid statement is issued and this exception is resolved.';
        }
        if($reason==='statement_supersession_required')return 'The canonical attendance/delivery correction is recorded, but the affected issued statement still records the old outcome and blocks the corrected payability. This exception row is informational for statement issuance; the payability/statement guard itself refuses the correction until the statement is superseded and payability is re-derived.';
        if($reason==='statement_reversal_required')return 'The canonical attendance/delivery correction is recorded, but a paid statement still records the old outcome. Payment evidence is preserved. This exception row is informational for statement issuance; the payability/statement guard refuses the correction until the controlled statement/payment lifecycle and payability re-derivation complete.';
        if($reason===DeliveryFinancePropagationService::FAILURE_REASON)return 'The canonical attendance/delivery correction is recorded, but Finance payability re-derivation failed. Because this is a blocking exception, statement issuance for the Teacher/period remains blocked until propagation succeeds.';
        if($reason===DeliveryFinancePropagationService::FAILURE_REASON)return 'The canonical attendance/delivery correction is recorded, but Finance payability re-derivation failed. The Finance position may be stale and blocking statement issuance until propagation succeeds.';
        return 'May block teacher statement issuance for this teacher/period until resolved; payment cannot be recorded without a valid issued statement.';
    }

    private static function recommendedActionText(object $row):string{
        $reason=(string)($row->reason_code??'');
        $isSnapshot=$reason==='snapshot_missing_for_lesson';
        $hasLesson=(int)($row->lesson_id??0)>0;
        $hasStatement=(int)($row->statement_id??0)>0;
        if($reason==='statement_supersession_required')return 'Open Teacher statements for this Teacher and review/supersede the affected issued statement through its controlled lifecycle, then re-derive the Lesson payability. Resolve is unavailable until the statement guard is clear and payability converges.';
        if($reason==='statement_reversal_required')return 'Open Teacher statements for this Teacher and follow the controlled payment-reversal/statement lifecycle while preserving payment evidence; then re-derive payability from Lesson payability. Resolve is unavailable until the statement guard is clear and payability converges.';
        if($reason===DeliveryFinancePropagationService::FAILURE_REASON)return 'Use Retry Finance propagation after repairing the underlying Finance blocker. The exception stays open until the effective payability names the current delivery outcome.';
        if($isSnapshot&&$hasLesson&&!$hasStatement)return 'Use Retry snapshot capture. If it reports a blocker, resolve that Finance blocker and retry; never use Resolve without repair to hide missing evidence.';
        if($isSnapshot&&$hasStatement)return 'Review the statement and use the controlled statement/lifecycle action (withdraw, re-draft or resolve through the evidence rule). Retry capture cannot clear a statement-scoped row.';
        if($isSnapshot)return 'Choose the completed batch run that recorded this gap (or enter its authoritative ID) with a fresh clean period preview, then resolve with a note; otherwise leave open and repair the underlying snapshot debt.';
        return 'Review the recorded evidence and use Resolve without repair only when a documented business decision closes the issue.';
    }

    private static function safeRepairText(object $row):string{
        $reason=(string)($row->reason_code??'');
        $isSnapshot=$reason==='snapshot_missing_for_lesson';
        $hasLesson=(int)($row->lesson_id??0)>0;
        $hasStatement=(int)($row->statement_id??0)>0;
        if($reason===DeliveryFinancePropagationService::FAILURE_REASON)return 'Yes — Retry Finance propagation after repairing the blocker.';
        if($reason==='statement_supersession_required'||$reason==='statement_reversal_required')return 'No automatic repair — controlled statement lifecycle action required.';
        if($isSnapshot&&$hasLesson&&!$hasStatement)return 'Yes — Retry snapshot capture (only when the Lesson is finalised and its facts validate).';
        if($isSnapshot)return 'No automatic repair — evidence-based/statement lifecycle action required.';
        return 'No automatic repair — manual review required.';
    }

    private static function resolutionResultText(object $row):string{
        return 'Open — not resolved; no financial amount has been changed.';
    }

}
