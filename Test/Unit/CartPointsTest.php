<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Unit;

use MageOS\Loyalty\Model\CartPoints;
use MageOS\Loyalty\Model\Resolver\CartLoyaltyPoints;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;

/**
 * Tests that a negative number of points is refused, by REST and GraphQL alike, and leaves the cart as it was.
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
            (new CartPoints($repository))->apply($quote, -50);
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
        (new CartLoyaltyPoints(new CartPoints($repository), $repository, $masked))->resolve(
            $field,
            $context,
            $this->createStub(ResolveInfo::class),
            null,
            ['input' => ['cart_id' => 'masked', 'points' => -50]]
        );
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
