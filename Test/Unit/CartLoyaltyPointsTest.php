<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Unit;

use MageOS\Loyalty\Model\CartPoints;
use MageOS\Loyalty\Model\Resolver\CartLoyaltyPoints;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;

/**
 * Tests that the GraphQL mutations only touch the logged-in customer's own cart.
 */
class CartLoyaltyPointsTest extends TestCase
{
    /**
     * Points asked for on the cart, as the cart service received them.
     *
     * @var int[]
     */
    private array $applied = [];

    /**
     * A guest, or an admin or integration token, is refused.
     */
    public function testGuestIsRefused(): void
    {
        $this->expectException(GraphQlAuthorizationException::class);
        $this->resolve(UserContextInterface::USER_TYPE_GUEST, 0, 'applyLoyaltyPointsToCart');
    }

    /**
     * A cart of another customer is not found, and its points are not changed.
     */
    public function testCartOfAnotherCustomerIsNotFound(): void
    {
        try {
            $this->resolve(UserContextInterface::USER_TYPE_CUSTOMER, 8, 'applyLoyaltyPointsToCart');
            $this->fail('The cart of another customer was used.');
        } catch (GraphQlNoSuchEntityException) {
            $this->assertSame([], $this->applied);
        }
    }

    /**
     * The owner applies points, and removing them asks for none.
     */
    public function testOwnerAppliesAndRemovesPoints(): void
    {
        $this->resolve(UserContextInterface::USER_TYPE_CUSTOMER, 7, 'applyLoyaltyPointsToCart');
        $result = $this->resolve(UserContextInterface::USER_TYPE_CUSTOMER, 7, 'removeLoyaltyPointsFromCart');

        $this->assertSame([300, 0], $this->applied);
        $this->assertInstanceOf(Quote::class, $result['cart']['model']);
    }

    /**
     * Run the mutation for a user, on the cart of customer 7, asking for 300 points.
     *
     * @param int $userType
     * @param int $userId
     * @param string $mutation
     * @return array<string, mixed>
     */
    private function resolve(int $userType, int $userId, string $mutation): array
    {
        $quote = $this->createStub(Quote::class);
        $quote->method('getData')->willReturnCallback(fn ($key) => $key === 'customer_id' ? '7' : null);
        $repository = $this->createStub(CartRepositoryInterface::class);
        $repository->method('getActive')->willReturn($quote);
        $masked = $this->createStub(MaskedQuoteIdToQuoteIdInterface::class);
        $masked->method('execute')->willReturn(12);
        $cartPoints = $this->createStub(CartPoints::class);
        $cartPoints->method('apply')->willReturnCallback(function (Quote $quote, int $points): int {
            $this->applied[] = $points;
            return $points;
        });
        $field = $this->createStub(Field::class);
        $field->method('getName')->willReturn($mutation);
        $context = new class ($userType, $userId) {
            /**
             * @param int $type
             * @param int $id
             */
            public function __construct(private readonly int $type, private readonly int $id)
            {
            }

            /**
             * User type of the token.
             */
            public function getUserType(): int
            {
                return $this->type;
            }

            /**
             * User ID of the token.
             */
            public function getUserId(): int
            {
                return $this->id;
            }
        };

        return (new CartLoyaltyPoints($cartPoints, $repository, $masked))->resolve(
            $field,
            $context,
            $this->createStub(ResolveInfo::class),
            null,
            ['input' => ['cart_id' => 'masked', 'points' => 300]]
        );
    }
}
