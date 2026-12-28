<?php
namespace Delnavazan\Platform\Admin\Controller;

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
    public const EVIDENCE_NOTE_ACTION='dzn_finance_evidence_note';
    public const EVIDENCE_PROPOSE_ACTION='dzn_finance_evidence_propose_mapping';
    public const EVIDENCE_APPROVE_ACTION='dzn_finance_evidence_approve_mapping';
    private const NOTICE_KEY='dzn_finance_exception_notice_';

    public static function register():void{
        add_action('admin_menu',array(__CLASS__,'menu'));
        add_action('admin_post_'.self::RESOLVE_ACTION,array(__CLASS__,'handleResolve'));
        add_action('admin_post_'.self::RETRY_ACTION,array(__CLASS__,'handleRetry'));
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
            .'<p>Runs and findings are read-only and repair nothing. A blocking finding keeps the Teacher\'s statement refused for the period it covers until that exception is resolved.</p><p><strong>Lesson-less snapshot exceptions</strong> require the ID of a completed statement batch run plus a fresh per-Teacher/per-period preview with zero missing snapshots/payability facts; the resolution revalidates that evidence live and records its digest. Use <code>wp dzn-finance lessonless-evidence &lt;exception-id&gt; &lt;batch-run-id&gt; --user=&lt;administrator-id&gt;</code> to inspect the authoritative preview before resolving.</p></div>';
        $exceptions=(array)$wpdb->get_results("SELECT reason_code,severity,state,COUNT(*) AS total FROM {$p}finance_exceptions GROUP BY reason_code,severity,state ORDER BY reason_code");
        echo '<h2>Exceptions by reason</h2><table class="widefat"><thead><tr><th>Reason</th><th>Severity</th><th>State</th><th>Count</th></tr></thead><tbody>';
        foreach($exceptions as $row)echo '<tr><td>'.esc_html((string)$row->reason_code).'</td><td>'.esc_html((string)$row->severity).'</td><td>'.esc_html((string)$row->state).'</td><td>'.esc_html((string)$row->total).'</td></tr>';
        echo '</tbody></table>';

        $canResolve=current_user_can('dzn_manage_finance_statements');
        $open=(array)$wpdb->get_results("SELECT id,reference_code,reason_code,severity,summary,safe_detail,teacher_id,lesson_id,statement_id,last_seen_at,occurrence_count,created_at FROM {$p}finance_exceptions WHERE state='open' ORDER BY id DESC LIMIT 50");
        $missingSnapshotWithoutLesson=0;
        echo '<h2>Open exceptions</h2>';
        if($open===array()){echo '<p>No open Finance exception.</p>';}
        else{
            echo '<table class="widefat"><thead><tr><th>#</th><th>Reason</th><th>Severity</th><th>Detail</th><th>Teacher</th><th>Lesson</th><th>Statement</th><th>Recorded</th>'.($canResolve?'<th>Resolve</th>':'').'</tr></thead><tbody>';
            foreach($open as $row){
                $reference=trim((string)($row->reference_code??''));
                $safeDetail=trim((string)($row->safe_detail??''));
                $occurrences=max(1,(int)($row->occurrence_count??1));
                $lastSeen=trim((string)($row->last_seen_at??''));
                echo '<tr><td>#'.esc_html((string)$row->id).($reference!==''?'<br><small>'.esc_html($reference).'</small>':'').'</td><td>'.esc_html((string)$row->reason_code).'</td><td>'.esc_html((string)$row->severity).'</td>'
                    .'<td>'.esc_html((string)$row->summary).($safeDetail!==''?'<br><small>'.esc_html($safeDetail).'</small>':'').'</td>'
                    .'<td>'.esc_html((string)($row->teacher_id??'—')).'</td><td>'.esc_html((string)($row->lesson_id??'—')).'</td><td>'.esc_html((string)($row->statement_id??'—')).'</td>'
                    .'<td>'.esc_html((string)$row->created_at).'<br><small>Last seen '.esc_html($lastSeen!==''?$lastSeen:(string)$row->created_at).' · seen '.esc_html((string)$occurrences).'×</small></td>';
                if($canResolve){
                    $isSnapshot=(string)$row->reason_code==='snapshot_missing_for_lesson';
                    $hasLesson=(int)($row->lesson_id??0)>0;
                    $hasStatement=(int)($row->statement_id??0)>0;
                    if($isSnapshot&&!$hasLesson)$missingSnapshotWithoutLesson++;
                    echo '<td><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'
                        .'<input type="hidden" name="action" value="'.esc_attr(self::RESOLVE_ACTION).'">'
                        .'<input type="hidden" name="exception_id" value="'.esc_attr((string)$row->id).'">'
                        .'<input type="hidden" name="command_key" value="'.esc_attr('finance-exception-'.$row->id.'-'.wp_generate_uuid4()).'">'
                        .wp_nonce_field(self::RESOLVE_ACTION,'_wpnonce',true,false)
                        .($isSnapshot&&!$hasLesson?'<label>Completed statement batch run ID<input type="number" name="evidence_batch_run_id" min="1" required></label> ':'')
                        .'<label>Resolution note<input type="text" name="resolution_note" maxlength="190" required></label> '
                        .'<button class="button button-small">Resolve without repair</button></form>';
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
            }
            echo '</tbody></table>';
            if($missingSnapshotWithoutLesson>0)echo '<div class="notice notice-warning inline"><p><strong>Retry is unavailable for '.esc_html((string)$missingSnapshotWithoutLesson).' pending-snapshot exception(s) shown here:</strong> no Lesson ID is recorded, so Retry cannot target an exact Lesson. Resolve requires a completed statement batch run ID and a fresh per-Teacher/per-period preview with zero missing snapshots/payability facts; use <code>wp dzn-finance lessonless-evidence</code> to inspect that evidence and leave ambiguous cases open.</p></div>';
            if(!$canResolve)echo '<p class="description">Resolving an exception needs the statement-management authority.</p>';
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
}
