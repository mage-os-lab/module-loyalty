<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Api;

/**
 * Loyalty points of the logged-in customer and of their cart, for the REST API.
 *
 * @api
 */
interface LoyaltyManagementInterface
{
    /**
     * Points balance and latest 50 entries of the customer, latest first.
     *
     * @param int $customerId
     * @return \MageOS\Loyalty\Api\Data\AccountInterface
     */
    public function getAccount(int $customerId): Data\AccountInterface;

    /**
     * Use points on the customer's cart and return the points it really uses.
     *
     * The points are capped by the balance, the spending caps of an order and the grand total.
     *
     * @param int $cartId
     * @param int $points
     * @return int
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     * @throws \Magento\Framework\Exception\InputException for negative points: remove() stops using points
     * @throws \Magento\Framework\Exception\LocalizedException when no point can be used
     */
    public function apply(int $cartId, int $points): int;

    /**
     * Stop using points on the customer's cart.
     *
     * @param int $cartId
     * @return bool
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function remove(int $cartId): bool;
}
