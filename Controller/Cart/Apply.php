<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Controller\Cart;

use MageOS\Loyalty\Model\CartPoints;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;

/**
 * Sets how many loyalty points the cart spends (0, or "remove" without a number = none), capped like REST.
 * Then goes back to the cart, or to the checkout the form was posted from (parameter "checkout").
 */
class Apply implements HttpPostActionInterface
{
    /**
     * @param RequestInterface $request
     * @param Session $checkoutSession
     * @param CartPoints $cartPoints
     * @param ManagerInterface $messages
     * @param RedirectFactory $redirectFactory
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly Session $checkoutSession,
        private readonly CartPoints $cartPoints,
        private readonly ManagerInterface $messages,
        private readonly RedirectFactory $redirectFactory
    ) {
    }

    /**
     * @inheritdoc
     */
    public function execute()
    {
        $quote = $this->checkoutSession->getQuote();
        // the form with points in use sends "remove" and no number (the field is disabled); a number sent wins
        $asked = $this->request->getParam('loyalty_points');
        $points = $asked === null && $this->request->getParam('remove') ? 0 : max(0, (int) $asked);

        try {
            $used = $this->cartPoints->apply($quote, $points);
            if (!$used) {
                $this->messages->addSuccessMessage(__('Loyalty points were removed.'));
            } elseif ($used < $points) {
                $this->messages->addSuccessMessage(__(
                    '%1 loyalty points are used on this order: the most your balance and this order allow.',
                    $used
                ));
            } else {
                $this->messages->addSuccessMessage(__('%1 loyalty points are used on this order.', $used));
            }
        } catch (LocalizedException $e) {
            $this->messages->addErrorMessage($e->getMessage());
        }
        $redirect = $this->redirectFactory->create();
        // the form is also shown in Hyvä Checkout and Loki Checkout: go back there, on the same step
        return $this->request->getParam('checkout')
            ? $redirect->setRefererOrBaseUrl()
            : $redirect->setPath('checkout/cart');
    }
}
