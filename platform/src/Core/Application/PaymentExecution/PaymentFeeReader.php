<?php
namespace Delnavazan\Platform\Core\Application\PaymentExecution;

/**
 * Provider-neutral, read-only fee lookup.
 *
 * A reader resolves the provider's processing fee for already-verified payment evidence. It never
 * writes, charges or reconciles a payment; a missing fee is reported as `pending` so a delayed
 * provider response cannot block or hide the gross receipt.
 */
interface PaymentFeeReader {
    public function key():string;

    /**
     * @param array{balance_transaction?:?string,charge?:?string,payment_intent?:?string} $references
     * @return array{state:string,fee_minor:?int,gross_minor:?int,net_minor:?int,currency:?string}
     */
    public function read(int $accountId,array $references):array;
}
