<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Model\Data;

use MageOS\Loyalty\Api\Data\AccountInterface;
use MageOS\Loyalty\Api\Data\EntryInterface;

/**
 * Points balance and history in an API answer.
 */
class Account implements AccountInterface
{
    /**
     * @param int $balance
     * @param EntryInterface[] $history
     */
    public function __construct(
        private readonly int $balance,
        private readonly array $history
    ) {
    }

    /**
     * @inheritdoc
     */
    public function getBalance(): int
    {
        return $this->balance;
    }

    /**
     * @inheritdoc
     */
    public function getHistory(): array
    {
        return $this->history;
    }
}
