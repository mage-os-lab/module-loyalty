<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Plugin;

use MageOS\Loyalty\Model\CartPoints;
use Magento\Checkout\Api\PaymentInformationManagementInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;

/**
 * Stops the checkout when the points of the cart were spent or expired since the customer saw the total.
 *
 * Placing the order starts with saving the payment method, which collects the totals again: fewer points would then
 * be used, and the order would be placed at a higher price than the one shown. Observer\Redeem only sees the new
 * totals, so the balance is checked before. Guests have no points.
 */
class CheckBalance
{
    /**
     * @param CartPoints $cartPoints
     * @param CartRepositoryInterface $quoteRepository
     */
    public function __construct(
        private readonly CartPoints $cartPoints,
        private readonly CartRepositoryInterface $quoteRepository
    ) {
    }

    /**
     * Check the points of the cart; a cart that cannot be read is left to core, which reports it.
     *
     * @param PaymentInformationManagementInterface $subject
     * @param int|string $cartId
     * @throws LocalizedException when the customer no longer has the points
     */
    public function beforeSavePaymentInformation(PaymentInformationManagementInterface $subject, $cartId): void
    {
        try {
            $quote = $this->quoteRepository->getActive((int) $cartId);
        } catch (NoSuchEntityException) {
            return;
        }
        if ($quote instanceof Quote) {
            $this->cartPoints->checkBalance($quote);
        }
    }
}
