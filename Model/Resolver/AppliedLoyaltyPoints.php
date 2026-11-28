<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Model\Resolver;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Quote\Model\Quote;

/**
 * Field "applied_loyalty_points" of a cart: the cart resolver hands over the cart it checked.
 */
class AppliedLoyaltyPoints implements ResolverInterface
{
    /**
     * Points the cart uses and what they pay, in the cart currency; null when it uses none.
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
        $quote = $value['model'] ?? null;
        if (!$quote instanceof Quote || (float) $quote->getData('loyalty_amount') <= 0) {
            return null;
        }
        return [
            'points' => (int) $quote->getData('loyalty_points'),
            'amount' => [
                'value' => (float) $quote->getData('loyalty_amount'),
                'currency' => $quote->getData('quote_currency_code'),
            ],
        ];
    }
}
