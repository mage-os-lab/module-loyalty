<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\ScopeInterface;
use Throwable;

/**
 * Points ledger: the balance is the sum of a customer's entries.
 *
 * Each entry has a type. Entries made for an order carry its number (increment ID: the order has no ID yet when
 * its points are spent) and, for an invoice or a credit memo, the ID of that document. The unique key on
 * customer, type, order and document makes writing the same entry twice a no-op.
 *
 * Expiry is FIFO: every debit (spent, taken back, taken away, expired) consumes the oldest gains first, so what
 * is left of each gain follows from the sum of the debits, and an expiry entry consumes the points it expires.
 * With warnings, a gain expires once it is both past its lifetime and past the date its warning announced.
 */
class Points
{
    public const EARN = 'earn';
    public const RECLAIM = 'reclaim';
    public const SPEND = 'spend';
    public const RETURN = 'return';
    public const REFUND = 'refund';
    public const ADJUST = 'adjust';
    public const EXPIRE = 'expire';

    private const CONFIG = 'mageos_loyalty/general/';

    /**
     * @param ResourceConnection $resource
     * @param ScopeConfigInterface $config
     * @param Json $json
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly Json $json
    ) {
    }

    /**
     * Current balance of the customer.
     *
     * Negative when a refund took back points the customer had already spent: the next points earned fill it.
     *
     * @param int $customerId
     */
    public function getBalance(int $customerId): int
    {
        $connection = $this->resource->getConnection();
        return (int) $connection->fetchOne(
            $connection->select()->from($this->table(), 'SUM(points)')->where('customer_id = ?', $customerId)
        );
    }

    /**
     * Add a ledger entry (negative points to take some away).
     *
     * The type is one of the constants of this class; the entry may hold "order_number", "document_id",
     * "comment" and "admin_user". Returns false, and writes nothing, when the ledger already has this entry
     * (same type, order and document).
     *
     * @param int $customerId
     * @param int $points
     * @param string $type
     * @param array<string,string|int|null> $entry
     */
    public function add(int $customerId, int $points, string $type, array $entry = []): bool
    {
        $row = ['customer_id' => $customerId, 'points' => $points, 'type' => $type] + $entry;
        // on the unique key, "update" the customer to itself: no row is changed, and none is counted
        return (bool) $this->resource->getConnection()->insertOnDuplicate($this->table(), $row, ['customer_id']);
    }

    /**
     * Atomic: returns false, and changes nothing, when the balance does not cover the points.
     *
     * A row lock on the customer stops two concurrent orders from both passing the balance check.
     *
     * @param int $customerId
     * @param int $points
     * @param string $type
     * @param array<string,string|int|null> $entry
     */
    public function spend(int $customerId, int $points, string $type, array $entry = []): bool
    {
        return $this->locked($customerId, fn (): bool => $points > 0 && $points <= $this->getBalance($customerId)
            && $this->add($customerId, -$points, $type, $entry));
    }

    /**
     * Expire what is left of the customer's gains written up to the cutoff; returns the points expired.
     *
     * Under the same lock as a spend: an order placed meanwhile spends first or sees the points gone.
     *
     * @param int $customerId
     * @param string $cutoff UTC date, "Y-m-d H:i:s"
     * @param string|null $announcedBy UTC date: with warnings, only gains warned to expire up to it; null: no warnings
     */
    public function expire(int $customerId, string $cutoff, ?string $announcedBy = null): int
    {
        return $this->locked($customerId, function () use ($customerId, $cutoff, $announcedBy): int {
            $points = $this->expirable($this->getEntries($customerId), $cutoff, $announcedBy);
            if ($points > 0) {
                $this->add($customerId, -$points, self::EXPIRE);
            }
            return $points;
        });
    }

    /**
     * Mark the unwarned gains up to the cutoff with the date the warning announces; return the points to warn about.
     *
     * The gains are marked before the e-mail is sent, so a warning is never sent twice; if sending fails, the caller
     * releases them with releaseExpiryWarning().
     *
     * @param int $customerId
     * @param string $warnCutoff UTC date: gains up to it expire within the warning period, or already should
     * @param string $expiresAt UTC date the warning announces
     * @return array{points: int, ids: int[]}
     */
    public function takeExpiryWarning(int $customerId, string $warnCutoff, string $expiresAt): array
    {
        return $this->locked($customerId, function () use ($customerId, $warnCutoff, $expiresAt): array {
            $warning = $this->warnable($this->getEntries($customerId), $warnCutoff);
            if ($warning['ids']) {
                $this->resource->getConnection()->update(
                    $this->table(),
                    ['expiry_announced_at' => $expiresAt],
                    ['entry_id IN (?)' => $warning['ids']]
                );
            }
            return $warning;
        });
    }

    /**
     * Mark gains as not warned again, after their warning failed to send: the next run warns about them.
     *
     * @param int[] $ids
     */
    public function releaseExpiryWarning(array $ids): void
    {
        if ($ids) {
            $this->resource->getConnection()->update(
                $this->table(),
                ['expiry_announced_at' => null],
                ['entry_id IN (?)' => $ids]
            );
        }
    }

    /**
     * Customers whose points may expire (or, with $unwarned, may be warned about).
     *
     * To expire: debits consume the oldest gains first, so points are left of the due gains only when these gains
     * exceed all debits. Exact without warnings (once expired, the expiry entry is one more debit and the customer
     * is no longer selected); with warnings, a superset of the customers expire() takes points from.
     * To warn: unwarned gains up to the cutoff and a positive balance; takeExpiryWarning() marks them all, even
     * those already spent, so the customer is selected once.
     *
     * @param string $cutoff UTC date
     * @param bool $unwarned only gains not warned about yet
     * @param string|null $announcedBy UTC date: only gains warned to expire up to it
     * @return int[]
     */
    public function getCustomersWithGainsBefore(
        string $cutoff,
        bool $unwarned = false,
        ?string $announcedBy = null
    ): array {
        $connection = $this->resource->getConnection();
        $gain = 'points > 0 AND ' . $connection->quoteInto('created_at <= ?', $cutoff);
        if ($unwarned) {
            $gain .= ' AND expiry_announced_at IS NULL';
        }
        if ($announcedBy !== null) {
            $gain .= ' AND ' . $connection->quoteInto('expiry_announced_at <= ?', $announcedBy);
        }
        // gains written out of created_at order (none of this module's writes) delay an expiry, never advance it
        $select = $connection->select()->from($this->table(), 'customer_id')->group('customer_id');
        if ($unwarned) {
            $select->having('SUM(points) > 0');
            $select->having('SUM(' . $gain . ') > 0');
        } else {
            // gains due > all debits; it implies a positive balance
            $select->having('SUM(IF(' . $gain . ', points, 0)) > -SUM(IF(points < 0, points, 0))');
        }
        return array_map('intval', $connection->fetchCol($select));
    }

    /**
     * Gains (positive entries) with what is left of each ("left") once all debits consumed the oldest first.
     *
     * Consumption is a prefix of the gains in the order they were written, whenever each debit happened: a
     * negative balance is filled by the next gains.
     *
     * @param array<int,array<string,mixed>> $entries ledger rows in the order they were written
     * @return array<int, array<string, mixed>>
     */
    public function lots(array $entries): array
    {
        $debits = 0;
        foreach ($entries as $entry) {
            $debits -= min(0, (int) $entry['points']);
        }
        $lots = [];
        foreach ($entries as $entry) {
            $points = (int) $entry['points'];
            if ($points > 0) {
                $used = min($debits, $points);
                $debits -= $used;
                $lots[] = ['left' => $points - $used] + $entry;
            }
        }
        return $lots;
    }

    /**
     * Points left of the oldest gains that are due: up to the cutoff and, with warnings, announced up to $announcedBy.
     *
     * Stops at the first gain with points left that is not due: what expires is always the oldest points left,
     * which the expiry entry consumes, so no point expires twice.
     *
     * @param array<int,array<string,mixed>> $entries ledger rows in the order they were written
     * @param string $cutoff UTC date, "Y-m-d H:i:s"
     * @param string|null $announcedBy UTC date; null: no warnings, the cutoff alone decides
     */
    public function expirable(array $entries, string $cutoff, ?string $announcedBy = null): int
    {
        $points = 0;
        foreach ($this->lots($entries) as $lot) {
            if ($lot['left'] === 0) {
                continue;
            }
            $announced = (string) ($lot['expiry_announced_at'] ?? '');
            if ((string) $lot['created_at'] > $cutoff
                || ($announcedBy !== null && ($announced === '' || $announced > $announcedBy))
            ) {
                break;
            }
            $points += $lot['left'];
        }
        return $points;
    }

    /**
     * Gains written up to the warning cutoff and not warned about yet, however old, and the points left of them.
     *
     * @param array<int,array<string,mixed>> $entries ledger rows in the order they were written
     * @param string $warnCutoff UTC date
     * @return array{points: int, ids: int[]}
     */
    public function warnable(array $entries, string $warnCutoff): array
    {
        $warning = ['points' => 0, 'ids' => []];
        foreach ($this->lots($entries) as $lot) {
            if ((string) $lot['created_at'] > $warnCutoff || !empty($lot['expiry_announced_at'])) {
                continue;
            }
            $warning['ids'][] = (int) $lot['entry_id'];
            $warning['points'] += $lot['left'];
        }
        return $warning;
    }

    /**
     * Forget the points spent on an order that was not placed: its number is used again when the customer retries.
     *
     * @param int $customerId
     * @param string $orderNumber
     * @param string|null $before UTC date, "Y-m-d H:i:s": only if they were spent before it
     */
    public function unspend(int $customerId, string $orderNumber, ?string $before = null): void
    {
        $this->resource->getConnection()->delete($this->table(), [
            'customer_id = ?' => $customerId,
            'type = ?' => self::SPEND,
            'order_number = ?' => $orderNumber,
        ] + ($before === null ? [] : ['created_at < ?' => $before]));
    }

    /**
     * Orders that points were spent on between two dates, to check that they exist.
     *
     * @param string $from UTC
     * @param string $to UTC
     * @return array<int, array{customer_id: string, order_number: string, points: string}> points: spent, positive
     */
    public function getSpendsBetween(string $from, string $to): array
    {
        $connection = $this->resource->getConnection();
        return $connection->fetchAll(
            $connection->select()
                ->from($this->table(), ['customer_id', 'order_number', 'points' => new Expression('-SUM(points)')])
                ->where('type = ?', self::SPEND)
                // points spent without an order number cannot be matched to an order: they are never given back
                ->where("order_number <> ''")
                ->where('created_at >= ?', $from)
                ->where('created_at < ?', $to)
                ->group(['customer_id', 'order_number'])
        );
    }

    /**
     * Points written for an order, summed by entry type.
     *
     * @param int $customerId
     * @param string $orderNumber
     * @return array<string, int> empty for an order the ledger does not know (placed before 1.1.0)
     */
    public function getOrderPoints(int $customerId, string $orderNumber): array
    {
        $connection = $this->resource->getConnection();
        return array_map('intval', $connection->fetchPairs(
            $connection->select()->from($this->table(), ['type', 'SUM(points)'])
                ->where('customer_id = ?', $customerId)->where('order_number = ?', $orderNumber)->group('type')
        ));
    }

    /**
     * Latest 50 entries of the customer.
     *
     * @param int $customerId
     * @return array<int, array<string, ?string>> latest first
     */
    public function getHistory(int $customerId): array
    {
        $connection = $this->resource->getConnection();
        return $connection->fetchAll(
            $connection->select()
                ->from($this->table(), ['points', 'type', 'order_number', 'comment', 'created_at'])
                ->where('customer_id = ?', $customerId)->order('entry_id DESC')->limit(50)
        );
    }

    /**
     * Balance and latest 50 entries of the customer, each described in the current language, for the APIs.
     *
     * @param int $customerId
     * @return array{balance: int, history: array<int, array{points: int, type: string, description: string,
     *     order_number: ?string, created_at: string}>}
     */
    public function getAccount(int $customerId): array
    {
        $history = [];
        foreach ($this->getHistory($customerId) as $entry) {
            $history[] = [
                'points' => (int) $entry['points'],
                'type' => (string) $entry['type'],
                'description' => $this->describe($entry),
                'order_number' => $entry['order_number'] ?? null,
                'created_at' => (string) $entry['created_at'],
            ];
        }
        return ['balance' => $this->getBalance($customerId), 'history' => $history];
    }

    /**
     * What an entry is for, in the language of the reader: entries store a type, not a text.
     *
     * @param array<string,mixed> $entry
     */
    public function describe(array $entry): string
    {
        $number = (string) ($entry['order_number'] ?? '');
        if (($entry['type'] ?? '') === self::EXPIRE) {
            return (string) __('Expired points');
        }
        return (string) match ($number === '' ? self::ADJUST : ($entry['type'] ?? self::ADJUST)) {
            self::EARN => __('Order #%1', $number),
            self::RECLAIM => __('Refund of order #%1', $number),
            self::SPEND => __('Spent on order #%1', $number),
            self::RETURN, self::REFUND => __('Points returned for order #%1', $number),
            default => $entry['comment'] ?? '',
        };
    }

    /**
     * Conversion rate: base currency amount one point is worth, for the store's website and the customer group.
     *
     * @param int|null $storeId null: the current store
     * @param int|null $groupId null: no customer group rate
     */
    public function getPointValue(?int $storeId = null, ?int $groupId = null): float
    {
        return $this->rate('point_value', $storeId, $groupId);
    }

    /**
     * Earning rate: points per unit of base currency invoiced, for the store's website and the customer group.
     *
     * @param int|null $storeId null: the current store
     * @param int|null $groupId null: no customer group rate
     */
    public function getPointsPerUnit(?int $storeId = null, ?int $groupId = null): float
    {
        return $this->rate('points_per_unit', $storeId, $groupId);
    }

    /**
     * Most points one order can spend; 0 for no limit.
     *
     * @param int|null $storeId
     */
    public function getMaxPointsPerOrder(?int $storeId = null): int
    {
        return max(0, (int) $this->value('max_points_per_order', $storeId));
    }

    /**
     * Most of the order subtotal points can pay, in percent; 0 for no limit.
     *
     * @param int|null $storeId
     */
    public function getMaxShareOfSubtotal(?int $storeId = null): float
    {
        return min(100.0, max(0.0, (float) $this->value('max_share_of_subtotal', $storeId)));
    }

    /**
     * Whether points can pay for gift card products (attribute "is_giftcard" of mage-os/module-gift-card).
     *
     * @param int|null $storeId
     */
    public function canPayGiftCards(?int $storeId = null): bool
    {
        return $this->config->isSetFlag(self::CONFIG . 'pay_gift_cards', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Rate of the customer group when the website (or default) configuration sets one, else that of the website.
     *
     * An empty cell of the customer group row falls back to the rate of the website.
     *
     * @param string $field "points_per_unit" or "point_value"
     * @param int|null $storeId
     * @param int|null $groupId
     */
    private function rate(string $field, ?int $storeId, ?int $groupId): float
    {
        $rows = (string) $this->value('group_rates', $storeId);
        if ($groupId !== null && $rows !== '') {
            $rows = $this->json->unserialize($rows);
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (is_array($row) && (string) ($row['customer_group_id'] ?? '') === (string) $groupId
                    && is_numeric($row[$field] ?? null)
                ) {
                    return max(0.0, (float) $row[$field]);
                }
            }
        }
        return max(0.0, (float) $this->value($field, $storeId));
    }

    /**
     * Setting of the module, at the store's level (which reads the website's and default values).
     *
     * @param string $field
     * @param int|null $storeId
     * @return mixed
     */
    private function value(string $field, ?int $storeId)
    {
        return $this->config->getValue(self::CONFIG . $field, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * The customer's entries in the order they were written.
     *
     * @param int $customerId
     * @return array<int, array<string, mixed>>
     */
    private function getEntries(int $customerId): array
    {
        $connection = $this->resource->getConnection();
        return $connection->fetchAll(
            $connection->select()
                ->from($this->table(), ['entry_id', 'points', 'created_at', 'expiry_announced_at'])
                ->where('customer_id = ?', $customerId)->order('entry_id ASC')
        );
    }

    /**
     * Run the callback in a transaction, holding a row lock on the customer: one balance change at a time.
     *
     * @template T
     * @param int $customerId
     * @param callable():T $callback
     * @return T
     */
    private function locked(int $customerId, callable $callback)
    {
        $connection = $this->resource->getConnection();
        $connection->beginTransaction();
        try {
            $connection->fetchOne(
                $connection->select()->from($this->resource->getTableName('customer_entity'), 'entity_id')
                    ->where('entity_id = ?', $customerId)->forUpdate()
            );
            $result = $callback();
            $connection->commit();
            return $result;
        } catch (Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Ledger table name.
     */
    private function table(): string
    {
        return $this->resource->getTableName('mageos_loyalty_points');
    }
}
