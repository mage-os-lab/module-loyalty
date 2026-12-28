<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Integration;

use MageOS\Loyalty\Model\Points;
use Magento\Customer\Test\Fixture\Customer as CustomerFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Tests the points ledger against the database.
 */
#[DbIsolation(true)]
class PointsTest extends TestCase
{
    /**
     * Spending more than the balance changes nothing; the balance is the sum of the entries.
     */
    #[DataFixture(CustomerFixture::class, as: 'customer')]
    public function testSpendingNeverGoesBelowZero(): void
    {
        $customerId = (int) DataFixtureStorageManager::getStorage()->get('customer')->getId();
        $points = Bootstrap::getObjectManager()->get(Points::class);
        $points->add($customerId, 100, Points::EARN, ['order_number' => '1', 'document_id' => 1]);

        $this->assertFalse($points->spend($customerId, 150, Points::SPEND, ['order_number' => '2']));
        $this->assertTrue($points->spend($customerId, 40, Points::SPEND, ['order_number' => '3']));
        $this->assertSame(60, $points->getBalance($customerId));
        $this->assertSame(['-40', '100'], array_column($points->getHistory($customerId), 'points'));
    }

    /**
     * The same entry (type, order, document) is written once; a failed checkout frees its order number.
     */
    #[DataFixture(CustomerFixture::class, as: 'customer')]
    public function testAnEntryIsWrittenOncePerOrderAndDocument(): void
    {
        $customerId = (int) DataFixtureStorageManager::getStorage()->get('customer')->getId();
        $points = Bootstrap::getObjectManager()->get(Points::class);
        $invoice = ['order_number' => '1', 'document_id' => 5];

        $this->assertTrue($points->add($customerId, 100, Points::EARN, $invoice));
        $this->assertFalse($points->add($customerId, 100, Points::EARN, $invoice));
        $this->assertTrue($points->add($customerId, 10, Points::ADJUST, ['comment' => 'Goodwill']));
        $this->assertTrue($points->add($customerId, 10, Points::ADJUST, ['comment' => 'Goodwill']));
        $this->assertTrue($points->spend($customerId, 30, Points::SPEND, ['order_number' => '2']));
        $this->assertSame(90, $points->getBalance($customerId));

        $points->unspend($customerId, '2', gmdate('Y-m-d H:i:s', time() - 3600));
        $this->assertSame(90, $points->getBalance($customerId), 'Spent a moment ago, not an hour ago.');
        $points->unspend($customerId, '2');
        $this->assertTrue($points->spend($customerId, 30, Points::SPEND, ['order_number' => '2']));
        $this->assertSame([Points::SPEND => -30], $points->getOrderPoints($customerId, '2'));
    }

    /**
     * What is left of old gains expires once, after the spends took the oldest points; recent points stay.
     */
    #[DataFixture(CustomerFixture::class, as: 'customer')]
    public function testOldPointsExpireOnceAndOnlyWhatIsLeft(): void
    {
        $customerId = (int) DataFixtureStorageManager::getStorage()->get('customer')->getId();
        $points = Bootstrap::getObjectManager()->get(Points::class);
        $old = ['order_number' => '1', 'document_id' => 1, 'created_at' => '2020-01-01 00:00:00'];
        $points->add($customerId, 100, Points::EARN, $old);
        $points->spend($customerId, 30, Points::SPEND, ['order_number' => '2']);
        $points->add($customerId, 50, Points::ADJUST, ['comment' => 'Goodwill']);
        $cutoff = '2021-01-01 00:00:00';

        $this->assertContains($customerId, $points->getCustomersWithGainsBefore($cutoff));
        $this->assertSame(70, $points->expire($customerId, $cutoff));
        $this->assertSame(0, $points->expire($customerId, $cutoff));
        $this->assertSame(50, $points->getBalance($customerId));
    }

    /**
     * A gain is warned about once, however old: the second pass finds nothing to warn about. With warnings it
     * expires only once the announced date is past; a released warning is taken again.
     */
    #[DataFixture(CustomerFixture::class, as: 'customer')]
    public function testExpiryWarningIsTakenOnce(): void
    {
        $customerId = (int) DataFixtureStorageManager::getStorage()->get('customer')->getId();
        $points = Bootstrap::getObjectManager()->get(Points::class);
        $points->add($customerId, 100, Points::ADJUST, ['comment' => 'Welcome', 'created_at' => '2020-06-01 00:00:00']);
        [$warn, $announced] = ['2021-01-01 00:00:00', '2021-02-01 00:00:00'];

        $this->assertSame(0, $points->expire($customerId, $warn, $announced), 'Not warned: does not expire.');
        $this->assertContains($customerId, $points->getCustomersWithGainsBefore($warn, true));
        $taken = $points->takeExpiryWarning($customerId, $warn, $announced);
        $this->assertSame(100, $taken['points']);
        $points->releaseExpiryWarning($taken['ids']);
        $this->assertSame(100, $points->takeExpiryWarning($customerId, $warn, $announced)['points']);
        $this->assertSame([], $points->takeExpiryWarning($customerId, $warn, $announced)['ids']);
        $this->assertNotContains($customerId, $points->getCustomersWithGainsBefore($warn, true));
        $this->assertSame(0, $points->expire($customerId, $warn, '2021-01-31 23:59:59'));
        $this->assertSame(100, $points->expire($customerId, $warn, $announced));
    }

    /**
     * The expiry pass selects a customer only while points are left of the due gains: not once they were spent or
     * expired, even with a positive balance from recent gains; with warnings, only gains announced by then count.
     */
    #[DataFixture(CustomerFixture::class, as: 'spent')]
    #[DataFixture(CustomerFixture::class, as: 'left')]
    public function testExpirySelectsOnlyCustomersWithPointsLeftToExpire(): void
    {
        $storage = DataFixtureStorageManager::getStorage();
        [$spent, $left] = [(int) $storage->get('spent')->getId(), (int) $storage->get('left')->getId()];
        $points = Bootstrap::getObjectManager()->get(Points::class);
        $old = ['comment' => 'Welcome', 'created_at' => '2020-01-01 00:00:00'];
        $cutoff = '2021-01-01 00:00:00';
        foreach ([$spent, $left] as $customerId) {
            $points->add($customerId, 100, Points::ADJUST, $old);
            $points->add($customerId, 50, Points::ADJUST, ['comment' => 'Recent']);
        }
        $points->spend($spent, 100, Points::SPEND, ['order_number' => '1']);
        $points->spend($left, 30, Points::SPEND, ['order_number' => '2']);

        $selected = $points->getCustomersWithGainsBefore($cutoff);
        $this->assertNotContains($spent, $selected, 'Old gain spent, balance from recent gains: nothing expires.');
        $this->assertContains($left, $selected);
        $this->assertNotContains($left, $points->getCustomersWithGainsBefore($cutoff, false, '2021-01-01 00:00:00'));
        $this->assertSame(70, $points->expire($left, $cutoff));
        $this->assertNotContains($left, $points->getCustomersWithGainsBefore($cutoff), 'Expired once: not again.');
        $this->assertSame(50, $points->getBalance($left));
    }
}
