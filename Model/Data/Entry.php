<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Model\Data;

use MageOS\Loyalty\Api\Data\EntryInterface;

/**
 * A ledger entry in an API answer.
 */
class Entry implements EntryInterface
{
    /**
     * @param int $points
     * @param string $type
     * @param string $description
     * @param string|null $orderNumber
     * @param string $createdAt
     */
    public function __construct(
        private readonly int $points,
        private readonly string $type,
        private readonly string $description,
        private readonly ?string $orderNumber,
        private readonly string $createdAt
    ) {
    }

    /**
     * @inheritdoc
     */
    public function getPoints(): int
    {
        return $this->points;
    }

    /**
     * @inheritdoc
     */
    public function getType(): string
    {
        return $this->type;
    }

    /**
     * @inheritdoc
     */
    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * @inheritdoc
     */
    public function getOrderNumber(): ?string
    {
        return $this->orderNumber;
    }

    /**
     * @inheritdoc
     */
    public function getCreatedAt(): string
    {
        return $this->createdAt;
    }
}
