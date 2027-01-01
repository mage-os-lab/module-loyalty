<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Unit;

use MageOS\Loyalty\Observer\WarnOnEdit;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests that an admin who edits an order is told its loyalty points are not carried over.
 */
class WarnOnEditTest extends TestCase
{
    /**
     * Only the edit of an order that used some warns.
     *
     * @param int $used
     * @param bool $reordered
     * @param int $warnings
     */
    #[DataProvider('orders')]
    public function testEditOfAnOrderThatUsedThemWarns(int $used, bool $reordered, int $warnings): void
    {
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->exactly($warnings))->method('addWarningMessage')
            ->with($this->stringContains('30'));
        $order = new DataObject([
            'customer_id' => 7,
            'loyalty_points' => $used,
            'base_loyalty_amount' => $used / 100,
            'reordered' => $reordered,
        ]);

        (new WarnOnEdit($messages))->execute(new Observer(['order' => $order]));
    }

    /**
     * Without a customer account nothing is given back: the warning does not say so.
     */
    public function testPointsAreNotPromisedBackWithoutACustomerAccount(): void
    {
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addWarningMessage')
            ->with('30 loyalty points were used on this order. The new order will not use them.');
        $order = new DataObject(['customer_id' => null, 'loyalty_points' => 30, 'base_loyalty_amount' => 0.3]);

        (new WarnOnEdit($messages))->execute(new Observer(['order' => $order]));
    }

    /**
     * What the order used, whether it is ordered again rather than edited, and the warnings shown.
     *
     * @return array<string, array{int, bool, int}>
     */
    public static function orders(): array
    {
        return [
            'edited' => [30, false, 1],
            'ordered again' => [30, true, 0],
            'none used' => [0, false, 0],
        ];
    }
}
