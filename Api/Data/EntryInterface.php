<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Api\Data;

/**
 * One entry of the points ledger, as the customer sees it in My Account.
 *
 * @api
 */
interface EntryInterface
{
    /**
     * Points earned (positive) or spent, taken back or expired (negative).
     *
     * @return int
     */
    public function getPoints(): int;

    /**
     * Type: "earn", "reclaim", "spend", "return", "refund", "adjust" or "expire".
     *
     * @return string
     */
    public function getType(): string;

    /**
     * What the entry is for, in the language of the store.
     *
     * @return string
     */
    public function getDescription(): string;

    /**
     * Number of the order the entry is for; null for an adjustment or an expiry.
     *
     * @return string|null
     */
    public function getOrderNumber(): ?string;

    /**
     * Date of the entry (UTC).
     *
     * @return string
     */
    public function getCreatedAt(): string;
}
