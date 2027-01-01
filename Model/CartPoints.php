<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Model;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;

/**
 * Points used on a cart: the rules shared by the cart form, the REST API and GraphQL.
 */
class CartPoints
{
    /**
     * @param CartRepositoryInterface $quoteRepository
     * @param Points $points
     */
    public function __construct(
        private readonly CartRepositoryInterface $quoteRepository,
        private readonly Points $points
    ) {
    }

    /**
     * Refuse the cart when the customer no longer has the points its last totals use.
     *
     * The totals are collected again and saved: the customer who reviews the cart sees what is left to pay.
     *
     * @param Quote $quote
     * @throws LocalizedException
     */
    public function checkBalance(Quote $quote): void
    {
        $customerId = (int) $quote->getData('customer_id');
        $points = (float) $quote->getData('base_loyalty_amount') > 0 ? (int) $quote->getData('loyalty_points') : 0;
        if ($customerId && $points > 0 && $points > $this->points->getBalance($customerId)) {
            $this->quoteRepository->save($quote->setTotalsCollectedFlag(false)->collectTotals());
            throw new LocalizedException(__('Your loyalty points balance has changed. Please review your cart.'));
        }
    }

    /**
     * Ask for points on the cart (0: none) and return those the total collector kept.
     *
     * @param Quote $quote
     * @param int $points
     * @throws InputException for negative points: they are removed with 0, never with a negative number
     * @throws LocalizedException for a guest or an empty cart, and when points were asked for but none is used
     */
    public function apply(Quote $quote, int $points): int
    {
        if ($points < 0) {
            throw new InputException(__('The number of loyalty points cannot be negative.'));
        }
        if (!$quote->getId() || !$quote->getCustomerId()) {
            throw new LocalizedException(__('Please sign in and add a product to your cart to use your points.'));
        }
        // the checkout session hands over a cart whose totals are already collected: collect them again, or the
        // points would be kept as asked for, without the caps of the loyalty total
        $quote->setData('loyalty_points', $points)->setTotalsCollectedFlag(false);
        $this->quoteRepository->save($quote->collectTotals());
        $used = (int) $quote->getData('loyalty_points');
        if ($points > 0 && !$used) {
            throw new LocalizedException(__('No loyalty points can be used on this cart.'));
        }
        return $used;
    }
}
