<?php
namespace Delnavazan\Platform\Core\Application\Finance\Statements;

use Delnavazan\Platform\Core\Application\Finance\FinanceSupport;

/**
 * The single authority for recording or reversing a Teacher compensation disbursement.
 *
 * Statement management and broad payment execution are deliberately separate from the narrow
 * teacher-statement disbursement authority. A statement manager may draft, issue, withdraw or
 * supersede the recorded amount owed, but only an operator who also holds the dedicated
 * teacher-statement disbursement capability may record an externally paid teacher statement (or
 * its controlled reversal). Recording an external payment is not authority to execute a payment,
 * refund, or initiate a transfer. The Teacher portal, the Teacher profile, the Finance workspace
 * and the direct admin-post handler all ask this one class, so the control and the command can
 * never disagree.
 */
final class TeacherStatementDisbursementAuthority {
    public const STATEMENT_CAPABILITY = 'dzn_manage_finance_statements';
    public const DISBURSEMENT_CAPABILITY = 'dzn_manage_teacher_statement_disbursements';

    /** Whether the current operator holds statement management and the dedicated disbursement authority. */
    public static function canDisburse(): bool {
        return current_user_can(self::STATEMENT_CAPABILITY)
            && current_user_can(self::DISBURSEMENT_CAPABILITY);
    }

    /** Fail closed unless the current operator holds both dedicated authorities. */
    public static function requireDisbursement(): void {
        FinanceSupport::requireCapability(self::STATEMENT_CAPABILITY);
        FinanceSupport::requireCapability(self::DISBURSEMENT_CAPABILITY);
    }
}
