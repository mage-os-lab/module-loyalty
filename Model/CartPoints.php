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
     */
    public function __construct(private readonly CartRepositoryInterface $quoteRepository)
    {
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
