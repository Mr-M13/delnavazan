<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\Finance\FinanceRule;
use Delnavazan\Platform\Core\Infrastructure\Repository\PlatformOutboxDispositionRepository;

/**
 * Terminal disposition of the three Finance notification intents.
 *
 * Phase U raises one identity-only intent per Finance transition and then leaves the row alone;
 * the delivery authority owns the lifecycle that follows. That authority registers no workflow for
 * these three intents, because its authorised audience matrix is Student-only
 * (`NotificationRule::AUTHORISED_PAIRS`) while a Teacher statement is a Teacher fact and a
 * reconciliation exception is an Academy fact. Delivering either would require widening that
 * matrix, which this change deliberately does not do.
 *
 * Both facts are already surfaced where an operator acts on them:
 *   - a Teacher statement is emailed only when an operator or the Teacher queues it through
 *     `TeacherStatementEmailService`, so an automatic notice would duplicate that send;
 *   - a blocking reconciliation finding opens a `finance_exceptions` row and appears in the
 *     Finance reconciliation surface and its diagnostics check.
 *
 * Leaving the intent rows `pending` therefore reports work that no worker will ever claim. This
 * service closes each one as `not_applicable` with a recorded reason. Nothing is deleted: the row,
 * its aggregate identity and its reason stay behind as the audit record, and diagnostics counts
 * them. A new Finance intent must declare its own disposition here or `assertVocabulary()` fails
 * closed and diagnostics reports the intent as stuck instead of calling the queue healthy.
 */
final class FinanceOutboxIntentDispositionService {
    public const HOOK='dzn_finance_outbox_intent_disposition';
    /** The terminal state of an intent that has no routable delivery path in this release. */
    public const TERMINAL_STATUS='not_applicable';
    /** A statement notice is operator/Teacher initiated, never produced from the issuance intent. */
    public const REASON_STATEMENT_NOTICE_OPERATOR_INITIATED='statement_notice_operator_initiated';
    /** A blocking finding is worked through the Finance reconciliation surface, not a message. */
    public const REASON_EXCEPTION_SURFACED_IN_RECONCILIATION='exception_surfaced_in_reconciliation';
    /** How long a Finance intent may stay pending before diagnostics calls it stuck (24 hours). */
    public const STUCK_AFTER_SECONDS=86400;
    /**
     * The declared disposition of every Finance intent. The keys must equal
     * `FinanceRule::OUTBOX_INTENTS` exactly, so a new intent can never be silently left pending.
     */
    public const INTENT_REASONS=array(
        'TEACHER_STATEMENT_ISSUED'=>self::REASON_STATEMENT_NOTICE_OPERATOR_INITIATED,
        'TEACHER_STATEMENT_SUPERSEDED'=>self::REASON_STATEMENT_NOTICE_OPERATOR_INITIATED,
        'FINANCE_RECONCILIATION_EXCEPTION_RAISED'=>self::REASON_EXCEPTION_SURFACED_IN_RECONCILIATION,
    );

    public function __construct(private ?PlatformOutboxDispositionRepository $outbox=null){
        $this->outbox??=new PlatformOutboxDispositionRepository();
    }

    public static function register():void{
        add_action(self::HOOK,array(__CLASS__,'runDue'));
        add_action('init',array(__CLASS__,'schedule'),20);
    }

    public static function schedule():void{
        if(function_exists('wp_next_scheduled')&&function_exists('wp_schedule_event')&&!wp_next_scheduled(self::HOOK))wp_schedule_event(time()+300,'hourly',self::HOOK);
    }

    /** The bounded cron pass. A failure leaves the pending row visible instead of hiding it. */
    public static function runDue():void{
        try{(new self())->settleDue(50);}catch(\Throwable $error){ /* the pending intent row stays visible to diagnostics */ do_action('dzn_finance_outbox_intent_failed',get_class($error)); }
    }

    /** The recorded reason of one declared intent, or `null` when the intent is not declared. */
    public static function reasonFor(string $intent):?string{return self::INTENT_REASONS[$intent]??null;}

    /**
     * The UTC instant before which a still-pending intent is reported as stuck.
     *
     * Diagnostics compares `available_at` against this one derived cutoff, so the threshold is
     * declared once and never duplicated in a query literal.
     */
    public static function stuckCutoff(string $now):string{
        $current=strtotime($now.' UTC');
        if($current===false)throw new \InvalidArgumentException('Finance intent clock is not readable');
        return gmdate('Y-m-d H:i:s',$current-self::STUCK_AFTER_SECONDS);
    }

    /**
     * The declared Finance intent vocabulary must equal the disposition map exactly.
     *
     * This fails closed: an intent added to Finance without a disposition is never closed silently,
     * and diagnostics reports every pending Finance intent beyond the threshold as stuck.
     */
    public static function assertVocabulary():void{
        $declared=array_keys(self::INTENT_REASONS);
        $finance=FinanceRule::OUTBOX_INTENTS;
        sort($declared);
        sort($finance);
        if($declared!==$finance)throw new \LogicException('Finance outbox disposition vocabulary does not match the declared Finance intents');
    }

    /** Close due Finance intents. Returns the counts and the reasons actually recorded. */
    public function settleDue(int $limit=50):array{
        self::assertVocabulary();
        $settled=0;$skipped=0;$reasons=array();
        $now=gmdate('Y-m-d H:i:s');
        foreach($this->outbox->pendingIntents(array_keys(self::INTENT_REASONS),$limit) as $row){
            $reason=self::reasonFor((string)$row->event_type);
            if($reason===null){$skipped++;continue;}
            if($this->outbox->settleNotApplicable((int)$row->id,self::TERMINAL_STATUS,$reason,$now)===1){
                $settled++;
                $reasons[$reason]=($reasons[$reason]??0)+1;
            }else{
                $skipped++;
            }
        }
        return array('settled'=>$settled,'skipped'=>$skipped,'reasons'=>$reasons);
    }
}
