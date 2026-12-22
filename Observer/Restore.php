<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Observer;

use MageOS\Loyalty\Model\Points;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

/**
 * Gives spent points back when the order is not placed, or is canceled (the part not invoiced).
 *
 * "order_cancel_after" does not fire when a payment in review is denied (core cancels the order without it),
 * so an order saved as newly canceled is handled too. The ledger holds one such entry per order: a second pass
 * writes nothing.
 */
class Restore implements ObserverInterface
{
    /**
     * Entry types that make what an order has spent and not got back (as a negative sum).
     */
    public const SPENT = [Points::SPEND => 1, Points::RETURN => 1, Points::REFUND => 1];

    /**
     * Seconds after which points spent for an order that is still not saved belong to a request that died.
     */
    private const ABANDONED = 3600;

    /**
     * @param Points $points
     * @param OrderResource $orderResource
     */
    public function __construct(
        private readonly Points $points,
        private readonly OrderResource $orderResource
    ) {
    }

    /**
     * Never more than the ledger says the order spent and has not got back.
     *
     * An order the ledger does not know (placed before 1.1.0) gets its prorated points on a cancellation.
     *
     * @param Observer $observer
     */
    public function execute(Observer $observer): void
    {
        $order = $observer->getData('order');
        $event = $observer->getData('event');
        if ($event instanceof Event && $event->getName() === 'sales_order_save_before'
            && ($order->getState() !== Order::STATE_CANCELED || $order->getOrigData('state') === Order::STATE_CANCELED)
        ) {
            return;
        }
        $customerId = (int) $order->getCustomerId();
        $number = (string) $order->getIncrementId();
        if (!$customerId || $number === '') {
            return;
        }
        if ($observer->getData('quote')) {
            $this->forget($order, $customerId, $number);
            return;
        }
        $orderAmount = (float) $order->getData('base_loyalty_amount');
        if ($orderAmount <= 0) {
            return;
        }
        $amount = $orderAmount;
        foreach ($order->getInvoiceCollection() as $invoice) {
            $amount -= $invoice->isCanceled() ? 0 : (float) $invoice->getData('base_loyalty_amount');
        }
        $points = (int) round((int) $order->getData('loyalty_points') * $amount / $orderAmount);
        $sums = $this->points->getOrderPoints($customerId, $number);
        if (isset($sums[Points::SPEND])) {
            $points = min($points, -array_sum(array_intersect_key($sums, self::SPENT)));
        }
        if ($points > 0) {
            $this->points->add($customerId, $points, Points::RETURN, ['order_number' => $number]);
        }
    }

    /**
     * Forget the points spent for an order that could not be placed.
     *
     * Two requests can place an order with the same number: PayPal Express reserves it on the cart, and the
     * customer can come back from PayPal in two browsers. The one that fails must leave the points the other
     * one has just spent. Unless they were spent long ago for an order that does not exist: that request died,
     * and as long as its entry is there, no retry can spend points under this number.
     *
     * @param Order $order
     * @param int $customerId
     * @param string $number
     */
    private function forget(Order $order, int $customerId, string $number): void
    {
        if ($order->getData(Redeem::SPENT)) {
            // core also reports a failure that comes after the order was saved: the order stays, paid with points
            if (!$order->getId() || !$this->isSaved('entity_id', (string) $order->getId())) {
                $this->points->unspend($customerId, $number);
            }
        } elseif (!$this->isSaved('increment_id', $number)) {
            $this->points->unspend($customerId, $number, gmdate('Y-m-d H:i:s', time() - self::ABANDONED));
        }
    }

    /**
     * Whether the order is really in the database: a save that failed can leave an ID on the object.
     *
     * @param string $field
     * @param string $value
     */
    private function isSaved(string $field, string $value): bool
    {
        $connection = $this->orderResource->getConnection();
        return $connection && $connection->fetchOne(
            $connection->select()
                ->from($this->orderResource->getMainTable(), 'entity_id')
                ->where($field . ' = ?', $value)
        );
    }
}
