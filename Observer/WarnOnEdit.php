<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface;

/**
 * Tells the admin who edits an order that the loyalty points used on it are not carried over.
 *
 * Editing an order places a new one and cancels the old one, which gives the points back, but only
 * after the new order is placed: it cannot use them.
 */
class WarnOnEdit implements ObserverInterface
{
    /**
     * @param ManagerInterface $messageManager
     */
    public function __construct(private readonly ManagerInterface $messageManager)
    {
    }

    /**
     * Warn when an edit starts; a reorder leaves the old order as it is.
     *
     * @param Observer $observer
     */
    public function execute(Observer $observer): void
    {
        $order = $observer->getData('order');
        $used = (float) $order->getData('base_loyalty_amount') > 0 ? (int) $order->getData('loyalty_points') : 0;
        if ($used > 0 && !$order->getData('reordered')) {
            // Observer\Restore gives nothing back without a customer account (deleted since the order)
            $this->messageManager->addWarningMessage((string) ($order->getData('customer_id')
                ? __(
                    '%1 loyalty points were used on this order. The new order will not use them: '
                    . 'when you submit it, this order is canceled and the points go back to the customer.',
                    $used
                )
                : __('%1 loyalty points were used on this order. The new order will not use them.', $used)));
        }
    }
}
