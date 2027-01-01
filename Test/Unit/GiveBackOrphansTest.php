<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Unit;

use MageOS\Loyalty\Cron\GiveBackOrphans;
use MageOS\Loyalty\Model\Points;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests the cron job that gives back the points spent on orders that were never saved.
 */
class GiveBackOrphansTest extends TestCase
{
    /**
     * Points are given back only when no order has their number; the comparison ignores case. Entries less than an
     * hour old are left out: their order may still be being saved.
     */
    public function testOnlyPointsOfOrdersNeverSavedAreGivenBack(): void
    {
        $points = $this->createMock(Points::class);
        $points->expects($this->once())->method('getSpendsBetween')->willReturn([
            ['customer_id' => '7', 'order_number' => 'A000000001', 'points' => '500'],
            ['customer_id' => '8', 'order_number' => '000000002', 'points' => '3000'],
        ]);
        $points->expects($this->once())->method('unspend')->with(8, '000000002', $this->callback(
            fn (string $before): bool => strtotime($before . ' UTC') <= time() - GiveBackOrphans::AFTER
        ));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        (new GiveBackOrphans($points, $this->orders(['a000000001']), $this->lock(true), $logger))->execute();
    }

    /**
     * An order that got its points back and was deleted since does not get them twice.
     */
    public function testPointsOfADeletedOrderAreNotGivenBackTwice(): void
    {
        $points = $this->createMock(Points::class);
        $points->expects($this->once())->method('getSpendsBetween')
            ->willReturn([['customer_id' => '8', 'order_number' => '000000002', 'points' => '3000']]);
        $points->expects($this->once())->method('getOrderPoints')->with(8, '000000002')
            ->willReturn([Points::SPEND => -3000, Points::RETURN => 3000]);
        $points->expects($this->never())->method('unspend');
        $logger = $this->createStub(LoggerInterface::class);

        (new GiveBackOrphans($points, $this->orders([]), $this->lock(true), $logger))->execute();
    }

    /**
     * When the orders cannot be read, nothing is given back.
     */
    public function testNothingIsGivenBackWhenTheOrdersCannotBeRead(): void
    {
        $points = $this->createMock(Points::class);
        $points->expects($this->once())->method('getSpendsBetween')
            ->willReturn([['customer_id' => '8', 'order_number' => '000000002', 'points' => '3000']]);
        $points->expects($this->never())->method('unspend');
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willThrowException(new \RuntimeException('database is away'));
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $cron = new GiveBackOrphans($points, $resource, $this->lock(true), $this->createStub(LoggerInterface::class));

        $this->expectException(\RuntimeException::class);
        $cron->execute();
    }

    /**
     * A second run started while one is still at work does nothing.
     */
    public function testARunAlreadyAtWorkIsNotJoined(): void
    {
        $points = $this->createMock(Points::class);
        $points->expects($this->never())->method('getSpendsBetween');
        $logger = $this->createStub(LoggerInterface::class);

        (new GiveBackOrphans($points, $this->orders([]), $this->lock(false), $logger))->execute();
    }

    /**
     * Database whose orders table holds these numbers.
     *
     * @param string[] $numbers
     */
    private function orders(array $numbers): ResourceConnection
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturn($numbers);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        return $resource;
    }

    /**
     * Lock that is free or already held.
     *
     * @param bool $free
     */
    private function lock(bool $free): LockManagerInterface
    {
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturn($free);
        return $lock;
    }
}
