<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Model;

use MageOS\Loyalty\Api\Data\AccountInterface;
use MageOS\Loyalty\Api\LoyaltyManagementInterface;
use MageOS\Loyalty\Model\Data\Account;
use MageOS\Loyalty\Model\Data\Entry;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;

/**
 * REST face of the loyalty points: the web API gives the logged-in customer's ID and active cart ID.
 */
class LoyaltyManagement implements LoyaltyManagementInterface
{
    /**
     * @param CartPoints $cartPoints
     * @param Points $points
     * @param CartRepositoryInterface $quoteRepository
     */
    public function __construct(
        private readonly CartPoints $cartPoints,
        private readonly Points $points,
        private readonly CartRepositoryInterface $quoteRepository
    ) {
    }

    /**
     * @inheritdoc
     */
    public function getAccount(int $customerId): AccountInterface
    {
        $account = $this->points->getAccount($customerId);
        return new Account($account['balance'], array_map(
            fn (array $entry) => new Entry(
                $entry['points'],
                $entry['type'],
                $entry['description'],
                $entry['order_number'],
                $entry['created_at']
            ),
            $account['history']
        ));
    }

    /**
     * @inheritdoc
     */
    public function apply(int $cartId, int $points): int
    {
        return $this->cartPoints->apply($this->quote($cartId), $points);
    }

    /**
     * @inheritdoc
     */
    public function remove(int $cartId): bool
    {
        $this->cartPoints->apply($this->quote($cartId), 0);
        return true;
    }

    /**
     * The customer's active cart.
     *
     * @param int $cartId
     * @throws NoSuchEntityException
     */
    private function quote(int $cartId): Quote
    {
        $quote = $this->quoteRepository->getActive($cartId);
        if (!$quote instanceof Quote) {
            throw NoSuchEntityException::singleField('cartId', $cartId);
        }
        return $quote;
    }
}
