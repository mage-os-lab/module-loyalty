<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Cron;

use MageOS\Loyalty\Model\Points;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Gives back the points spent on orders that were never saved.
 *
 * Points are spent just before the order is saved. When the request dies in between (PHP killed, fatal error, server
 * restart), core reports no failure and Observer\Restore never runs: the points are gone with no order, and the
 * customer who tries again spends them twice.
 *
 * Only an order number that is in no order at all, an hour after the points were spent, is given back: saving an order
 * takes seconds. An order that exists is never touched, whatever its state; its cancellation and credit memos give the
 * points back. Neither is an order that was deleted after its points were given back.
 */
class GiveBackOrphans
{
    /** Seconds after which an order that is still not saved will never be. */
    public const AFTER = 3600;
    /** Seconds an entry of the ledger is looked at. */
    public const WINDOW = 604800;

    private const LOCK = 'mageos_loyalty_give_back_orphans';

    /**
     * @param Points $points
     * @param ResourceConnection $resource
     * @param LockManagerInterface $lockManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Points $points,
        private readonly ResourceConnection $resource,
        private readonly LockManagerInterface $lockManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Check the points spent in the last week against the orders, unless another run is at it.
     *
     * An error while reading the orders stops the run before anything is given back.
     */
    public function execute(): void
    {
        if (!$this->lockManager->lock(self::LOCK, 0)) {
            return;
        }
        try {
            $before = gmdate('Y-m-d H:i:s', time() - self::AFTER);
            $spends = $this->points->getSpendsBetween(gmdate('Y-m-d H:i:s', time() - self::WINDOW), $before);
            $saved = $this->savedOrders(array_column($spends, 'order_number'));
            foreach ($spends as $spend) {
                $number = (string) $spend['order_number'];
                if (isset($saved[strtolower($number)])) {
                    continue;
                }
                // an order with any other entry (returned, refunded, earned) was saved once, and deleted since
                $entries = $this->points->getOrderPoints((int) $spend['customer_id'], $number);
                if (array_diff_key($entries, [Points::SPEND => 1])) {
                    continue;
                }
                $this->points->unspend((int) $spend['customer_id'], $number, $before);
                $this->logger->warning(sprintf(
                    'Loyalty: %d points given back to customer %d, order %s was never saved.',
                    $spend['points'],
                    $spend['customer_id'],
                    $number
                ));
            }
        } finally {
            $this->lockManager->unlock(self::LOCK);
        }
    }

    /**
     * Which of these order numbers are in the orders table, as lower-case keys.
     *
     * Any store: the ledger keeps the number alone, and a number used by another store's order is not given back.
     *
     * @param string[] $numbers
     * @return array<string, true>
     */
    private function savedOrders(array $numbers): array
    {
        $connection = $this->resource->getConnection('sales');
        $saved = [];
        foreach (array_chunk(array_unique($numbers), 1000) as $chunk) {
            $found = $connection->fetchCol(
                $connection->select()
                    ->from($this->resource->getTableName('sales_order', 'sales'), 'increment_id')
                    ->where('increment_id IN (?)', $chunk)
            );
            foreach ($found as $number) {
                $saved[strtolower((string) $number)] = true;
            }
        }
        return $saved;
    }
}
