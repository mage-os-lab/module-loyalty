<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Model\Resolver;

use MageOS\Loyalty\Model\Points;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;

/**
 * Field "loyalty_points" of the logged-in customer: the customer resolver hands over the account it checked.
 */
class CustomerLoyaltyPoints implements ResolverInterface
{
    /**
     * @param Points $points
     */
    public function __construct(private readonly Points $points)
    {
    }

    /**
     * Balance and history as My Account shows them.
     *
     * @param Field $field
     * @param mixed $context
     * @param ResolveInfo $info
     * @param array<string,mixed>|null $value
     * @param array<string,mixed>|null $args
     * @return array<string,mixed>|null
     */
    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        $customer = $value['model'] ?? null;
        return $customer instanceof CustomerInterface ? $this->points->getAccount((int) $customer->getId()) : null;
    }
}
