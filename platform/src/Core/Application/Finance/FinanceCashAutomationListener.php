<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/**
 * Bridges already-authorised finance events to the append-only cashbook posting service.
 *
 * The source services fire these hooks inside their own transaction. Keeping the posting behind a
 * listener means a source service never constructs the automation service, while a posting failure
 * still bubbles back and rolls the source fact back. The late-fee recovery is explicitly best-effort:
 * the payment has already committed and must not be refused because an ancillary provider lookup is
 * late.
 */
final class FinanceCashAutomationListener {
    public static function register():void{
        if(!function_exists('add_action'))return;
        add_action('dzn_finance_cash_student_payment',array(__CLASS__,'studentPayment'),10,1);
        add_action('dzn_finance_cash_intro_payment',array(__CLASS__,'introPayment'),10,1);
        add_action('dzn_finance_cash_teacher_statement',array(__CLASS__,'teacherStatement'),10,1);
        add_action('dzn_finance_cash_known_fee',array(__CLASS__,'knownFee'),10,1);
        add_action('dzn_finance_cash_manual_link',array(__CLASS__,'manualLink'),10,2);
    }

    public static function studentPayment(array $context):void{
        (new FinanceCashAutomationService())->postStudentPayment($context);
    }
    public static function introPayment(array $context):void{
        (new FinanceCashAutomationService())->postIntroPayment($context);
    }
    public static function teacherStatement(array $context):void{
        (new FinanceCashAutomationService())->postTeacherStatementPayment($context);
    }
    public static function knownFee(array $context):void{
        try{(new FinanceCashAutomationService())->postKnownPaymentFee($context);}catch(\Throwable){}
    }
    public static function manualLink(int $transactionId,array $context):void{
        (new FinanceCashAutomationService())->linkExistingManualEntry($transactionId,$context);
    }
}
