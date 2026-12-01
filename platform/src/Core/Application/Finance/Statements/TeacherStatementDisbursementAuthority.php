<?php
namespace Delnavazan\Platform\Core\Application\Finance\Statements;

use Delnavazan\Platform\Core\Application\Finance\FinanceSupport;

/**
 * The single authority for recording or reversing a Teacher compensation disbursement.
 *
 * Statement management and payment execution are deliberately separate authorities: a statement
 * manager may draft, issue, withdraw or supersede the recorded amount owed, but only an operator
 * who also holds the payment-execution authority may record that money left the academy (or that
 * the settlement was reversed). The Teacher portal, the Teacher profile, the Finance workspace and
 * the direct admin-post handler all ask this one class, so the control and the command can never
 * disagree.
 */
final class TeacherStatementDisbursementAuthority {
    public const STATEMENT_CAPABILITY = 'dzn_manage_finance_statements';
    public const PAYMENT_EXECUTION_CAPABILITY = 'dzn_manage_payment_execution';

    /** Whether the current operator holds both statement management and payment execution. */
    public static function canDisburse(): bool {
        return current_user_can(self::STATEMENT_CAPABILITY)
            && current_user_can(self::PAYMENT_EXECUTION_CAPABILITY);
    }

    /** Fail closed unless the current operator holds both authorities. */
    public static function requireDisbursement(): void {
        FinanceSupport::requireCapability(self::STATEMENT_CAPABILITY);
        FinanceSupport::requireCapability(self::PAYMENT_EXECUTION_CAPABILITY);
    }
}
