<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Api\Data;

/**
 * Points balance and history of a customer.
 *
 * @api
 */
interface AccountInterface
{
    /**
     * Points balance; negative when a refund took back points already spent.
     *
     * @return int
     */
    public function getBalance(): int;

    /**
     * Latest 50 ledger entries, latest first.
     *
     * @return \MageOS\Loyalty\Api\Data\EntryInterface[]
     */
    public function getHistory(): array;
}
