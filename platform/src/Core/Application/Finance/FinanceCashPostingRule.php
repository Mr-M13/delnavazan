<?php
namespace Delnavazan\Platform\Core\Application\Finance;

/** Pure arithmetic for a source-linked cashbook receipt and its optional fee leg. */
final class FinanceCashPostingRule {
    /**
     * @return array{gross_minor:int,fee_minor:?int,net_minor:int,fee_state:string}
     */
    public static function receipt(int $grossMinor, ?int $feeMinor, string $feeState): array {
        if ($grossMinor < 1) throw new \InvalidArgumentException('Payment amount must be greater than zero');
        if (!in_array($feeState, OperationalCashRule::FEE_STATES, true)) throw new \InvalidArgumentException('Choose a supported payment fee state');
        if ($feeState === 'pending') {
            if ($feeMinor !== null) throw new \InvalidArgumentException('A pending fee cannot carry an amount');
            return array('gross_minor' => $grossMinor, 'fee_minor' => null, 'net_minor' => $grossMinor, 'fee_state' => 'pending');
        }
        $feeMinor ??= 0;
        if ($feeMinor < 0 || $feeMinor > $grossMinor) throw new \InvalidArgumentException('The payment fee cannot exceed the payment amount');
        return array('gross_minor' => $grossMinor, 'fee_minor' => $feeMinor, 'net_minor' => $grossMinor - $feeMinor, 'fee_state' => 'known');
    }

    /**
     * @return array{gross_minor:int,fee_minor:int,net_minor:int,fee_state:string}
     */
    public static function feeLeg(int $feeMinor): array {
        if ($feeMinor < 1) throw new \InvalidArgumentException('A fee leg must be greater than zero');
        return array('gross_minor' => $feeMinor, 'fee_minor' => $feeMinor, 'net_minor' => $feeMinor, 'fee_state' => 'known');
    }
}
