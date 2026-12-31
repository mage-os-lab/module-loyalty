<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Unit;

use MageOS\Loyalty\Model\CartPoints;
use MageOS\Loyalty\Model\Points;
use MageOS\Loyalty\Model\Resolver\CartLoyaltyPoints;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address\Total;
use Magento\Quote\Model\Quote\TotalsCollector;
use PHPUnit\Framework\TestCase;

/**
 * Tests the cart service shared by the cart form, REST and GraphQL: points are capped, negative points refused.
 */
class CartPointsTest extends TestCase
{
    private const MESSAGE = 'The number of loyalty points cannot be negative.';

    /**
     * The cart service (REST PUT) refuses negative points without touching the cart.
     */
    public function testNegativePointsAreRefused(): void
    {
        [$quote, $repository] = $this->cart();

        try {
            (new CartPoints($repository, $this->createStub(Points::class)))->apply($quote, -50);
            $this->fail('Negative points were accepted.');
        } catch (InputException $e) {
            $this->assertSame(self::MESSAGE, $e->getMessage());
        }
    }

    /**
     * The GraphQL mutation gives the same message, and leaves the cart as it was.
     */
    public function testGraphQlRefusesNegativePointsWithTheSameMessage(): void
    {
        [$quote, $repository] = $this->cart();
        $repository->method('getActive')->willReturn($quote);
        $masked = $this->createStub(MaskedQuoteIdToQuoteIdInterface::class);
        $masked->method('execute')->willReturn(12);
        $field = $this->createStub(Field::class);
        $field->method('getName')->willReturn('applyLoyaltyPointsToCart');
        $context = new class {
            /**
             * User type of the token: a customer.
             */
            public function getUserType(): int
            {
                return UserContextInterface::USER_TYPE_CUSTOMER;
            }

            /**
             * User ID of the token.
             */
            public function getUserId(): int
            {
                return 7;
            }
        };

        $this->expectException(GraphQlInputException::class);
        $this->expectExceptionMessage(self::MESSAGE);
        $cartPoints = new CartPoints($repository, $this->createStub(Points::class));
        (new CartLoyaltyPoints($cartPoints, $repository, $masked))->resolve(
            $field,
            $context,
            $this->createStub(ResolveInfo::class),
            null,
            ['input' => ['cart_id' => 'masked', 'points' => -50]]
        );
    }

    /**
     * The cart form gets its cart from the checkout session, which already collected its totals: the points asked
     * for are still capped by the totals, as through REST, instead of being kept as asked.
     */
    public function testPointsAreCappedOnACartWhoseTotalsWereAlreadyCollected(): void
    {
        $collector = $this->createMock(TotalsCollector::class);
        // the loyalty total keeps what the balance (341) allows
        $collector->expects($this->exactly(2))->method('collect')->willReturnCallback(function (Quote $quote): Total {
            $quote->setData('loyalty_points', min(341, (int) $quote->getData('loyalty_points')));
            return new Total([], new Json());
        });
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getId'])->getMock();
        $quote->expects($this->atLeastOnce())->method('getId')->willReturn(12);
        $quote->setData('customer_id', 7);
        (new \ReflectionProperty(Quote::class, 'totalsCollector'))->setValue($quote, $collector);
        $quote->collectTotals();
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->expects($this->once())->method('save')->with($quote);

        $this->assertSame(341, (new CartPoints($repository, $this->createStub(Points::class)))->apply($quote, 342));
        $this->assertSame(341, $quote->getData('loyalty_points'));
    }

    /**
     * Points asked for on a cart where none can be used (gift cards only, total of zero) are refused with a
     * message that does not claim the customer has no points.
     */
    public function testPointsNoneOfWhichCanBeUsedAreRefused(): void
    {
        $collector = $this->createStub(TotalsCollector::class);
        $collector->method('collect')->willReturnCallback(function (Quote $quote): Total {
            $quote->setData('loyalty_points', 0);
            return new Total([], new Json());
        });
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getId'])->getMock();
        $quote->expects($this->atLeastOnce())->method('getId')->willReturn(12);
        $quote->setData('customer_id', 7);
        (new \ReflectionProperty(Quote::class, 'totalsCollector'))->setValue($quote, $collector);

        $this->expectExceptionMessage('No loyalty points can be used on this cart.');
        $repository = $this->createStub(CartRepositoryInterface::class);
        (new CartPoints($repository, $this->createStub(Points::class)))->apply($quote, 100);
    }

    /**
     * A cart of customer 7 that must be neither changed nor saved.
     *
     * @return array{0: Quote, 1: CartRepositoryInterface&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function cart(): array
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getData')->willReturnCallback(fn ($key) => $key === 'customer_id' ? '7' : null);
        $quote->expects($this->never())->method('setData');
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->expects($this->never())->method('save');

        return [$quote, $repository];
    }
}
