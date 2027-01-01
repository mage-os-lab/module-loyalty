<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Unit;

use MageOS\Loyalty\Model\CartPoints;
use MageOS\Loyalty\Model\Points;
use MageOS\Loyalty\Plugin\CheckBalance;
use Magento\Checkout\Api\PaymentInformationManagementInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests that an order is not placed at a higher price than shown when its points were spent meanwhile.
 */
class CheckBalanceTest extends TestCase
{
    /**
     * A cart whose points the customer still has, or that uses none, is neither refused nor saved.
     *
     * @param int $customerId
     * @param int $points
     * @param float $amount
     */
    #[DataProvider('covered')]
    public function testCartWhosePointsAreStillThereIsLeftAlone(int $customerId, int $points, float $amount): void
    {
        $this->plugin($customerId, $points, $amount, 0)
            ->beforeSavePaymentInformation($this->createStub(PaymentInformationManagementInterface::class), 12);
    }

    /**
     * Carts that a balance of 500 covers.
     *
     * @return array<string, array{int, int, float}>
     */
    public static function covered(): array
    {
        return [
            'guest' => [0, 0, 0.0],
            'no points used' => [7, 0, 0.0],
            'whole balance' => [7, 500, 5.0],
            'points that pay nothing' => [7, 501, 0.0],
        ];
    }

    /**
     * A cart that uses more points than the customer has left is refused, with its new totals saved.
     */
    public function testCartWhosePointsWereSpentMeanwhileIsRefused(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Your loyalty points balance has changed.');
        $this->plugin(7, 501, 5.01, 1)
            ->beforeSavePaymentInformation($this->createStub(PaymentInformationManagementInterface::class), '12');
    }

    /**
     * A cart that does not exist is left to core.
     */
    public function testUnknownCartIsLeftToCore(): void
    {
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->expects($this->once())->method('getActive')->willThrowException(new NoSuchEntityException());
        $points = $this->createMock(Points::class);
        $points->expects($this->never())->method('getBalance');

        (new CheckBalance(new CartPoints($repository, $points), $repository))
            ->beforeSavePaymentInformation($this->createStub(PaymentInformationManagementInterface::class), 12);
    }

    /**
     * Plugin on a cart of a customer who has 500 points.
     *
     * @param int $customerId
     * @param int $used points used by the last totals of the cart
     * @param float $amount what they pay
     * @param int $saves times the totals are collected again and the cart is saved
     */
    private function plugin(int $customerId, int $used, float $amount, int $saves): CheckBalance
    {
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['collectTotals'])->getMock();
        $quote->expects($this->exactly($saves))->method('collectTotals')->willReturnSelf();
        $quote->addData(['customer_id' => $customerId, 'loyalty_points' => $used, 'base_loyalty_amount' => $amount]);
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->method('getActive')->willReturn($quote);
        $repository->expects($this->exactly($saves))->method('save')->with($quote);
        $points = $this->createStub(Points::class);
        $points->method('getBalance')->willReturn(500);
        return new CheckBalance(new CartPoints($repository, $points), $repository);
    }
}
