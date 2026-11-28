<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Model\Resolver;

use MageOS\Loyalty\Model\CartPoints;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\Phrase;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Quote\Model\Quote;

/**
 * Mutations "applyLoyaltyPointsToCart" and "removeLoyaltyPointsFromCart", for the logged-in customer's own cart.
 *
 * The cart is found without Magento_QuoteGraphQl's classes, so the module compiles when GraphQL is not installed.
 */
class CartLoyaltyPoints implements ResolverInterface
{
    /**
     * @param CartPoints $cartPoints
     * @param CartRepositoryInterface $quoteRepository
     * @param MaskedQuoteIdToQuoteIdInterface $maskedQuoteId
     */
    public function __construct(
        private readonly CartPoints $cartPoints,
        private readonly CartRepositoryInterface $quoteRepository,
        private readonly MaskedQuoteIdToQuoteIdInterface $maskedQuoteId
    ) {
    }

    /**
     * Use or remove points on the cart and return it.
     *
     * Only a customer token counts: guests have no points, and an admin or integration token gets no cart here.
     *
     * @param Field $field
     * @param mixed $context Magento_GraphQl's context, a class this module does not require
     * @param ResolveInfo $info
     * @param array<string,mixed>|null $value
     * @param array<string,mixed>|null $args
     * @return array<string,mixed>
     * @throws GraphQlAuthorizationException
     * @throws GraphQlInputException
     * @throws GraphQlNoSuchEntityException
     */
    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        $customerId = (int) $context->getUserType() === UserContextInterface::USER_TYPE_CUSTOMER
            ? (int) $context->getUserId()
            : 0;
        if (!$customerId) {
            throw new GraphQlAuthorizationException(__('Please sign in to use your loyalty points.'));
        }
        $maskedId = (string) ($args['input']['cart_id'] ?? '');
        $points = $field->getName() === 'removeLoyaltyPointsFromCart' ? 0 : (int) ($args['input']['points'] ?? 0);
        try {
            $quote = $this->quoteRepository->getActive($this->maskedQuoteId->execute($maskedId));
            // a cart is only given to its owner, never to whoever holds its masked ID
            if (!$quote instanceof Quote || (int) $quote->getData('customer_id') !== $customerId) {
                throw NoSuchEntityException::singleField('cart_id', $maskedId);
            }
            $this->cartPoints->apply($quote, $points);
        } catch (NoSuchEntityException $e) {
            throw new GraphQlNoSuchEntityException(new Phrase($e->getMessage()), $e);
        } catch (LocalizedException $e) {
            throw new GraphQlInputException(new Phrase($e->getMessage()), $e);
        }
        return ['cart' => ['model' => $quote]];
    }
}
