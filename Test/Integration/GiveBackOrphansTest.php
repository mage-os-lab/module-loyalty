<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Integration;

use MageOS\Loyalty\Cron\GiveBackOrphans;
use MageOS\Loyalty\Model\Points;
use Magento\Customer\Test\Fixture\Customer as CustomerFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Tests against the database that only points of orders never saved are given back.
 */
#[DbIsolation(true)]
class GiveBackOrphansTest extends TestCase
{
    /**
     * Neither order number exists: one order was never saved, the other was canceled and deleted since.
     */
    #[DataFixture(CustomerFixture::class, as: 'customer')]
    public function testOnlyPointsNotGivenBackYetAreGivenBack(): void
    {
        $customerId = (int) DataFixtureStorageManager::getStorage()->get('customer')->getId();
        $points = Bootstrap::getObjectManager()->get(Points::class);
        $spentAt = gmdate('Y-m-d H:i:s', time() - 2 * GiveBackOrphans::AFTER);
        $points->add($customerId, 100, Points::ADJUST, ['comment' => 'Welcome']);
        $never = ['order_number' => 'NEVER-SAVED', 'created_at' => $spentAt];
        $deleted = ['order_number' => 'DELETED', 'created_at' => $spentAt];
        $this->assertTrue($points->spend($customerId, 20, Points::SPEND, $never));
        $this->assertTrue($points->spend($customerId, 30, Points::SPEND, $deleted));
        $points->add($customerId, 30, Points::RETURN, ['order_number' => 'DELETED']);
        $this->assertSame(80, $points->getBalance($customerId));

        $cron = Bootstrap::getObjectManager()->get(GiveBackOrphans::class);
        $cron->execute();
        $cron->execute();

        $this->assertSame(100, $points->getBalance($customerId));
        $this->assertSame([], $points->getOrderPoints($customerId, 'NEVER-SAVED'));
        $this->assertSame(
            [Points::RETURN => 30, Points::SPEND => -30],
            $points->getOrderPoints($customerId, 'DELETED')
        );
    }
}
