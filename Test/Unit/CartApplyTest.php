<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Test\Unit;

use MageOS\Loyalty\Controller\Cart\Apply;
use MageOS\Loyalty\Model\CartPoints;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the cart form: the points asked for go to the shared cart service, and the message says what it kept.
 */
class CartApplyTest extends TestCase
{
    /**
     * Requests of the form, the points passed to the cart service, the points it keeps and the message shown.
     *
     * @return array<string, array{0: array<string, string>, 1: int, 2: int, 3: string}>
     */
    public static function requests(): array
    {
        $capped = '%1 loyalty points are used on this order: the most your balance and this order allow.';
        return [
            'more than the balance is capped' => [['loyalty_points' => '342'], 342, 341, $capped],
            'a number sent with "remove" is applied' => [
                ['loyalty_points' => '342', 'remove' => '1'], 342, 341, $capped,
            ],
            'all the points asked for' => [
                ['loyalty_points' => '100'], 100, 100, '%1 loyalty points are used on this order.',
            ],
            '"remove" without a number' => [['remove' => '1'], 0, 0, 'Loyalty points were removed.'],
            'a negative number removes' => [['loyalty_points' => '-5'], 0, 0, 'Loyalty points were removed.'],
        ];
    }

    /**
     * The cart service gets the points asked for; the message gives the points it kept.
     *
     * @param array<string, string> $params
     * @param int $asked
     * @param int $kept
     * @param string $message
     */
    #[DataProvider('requests')]
    public function testMessageGivesThePointsKept(array $params, int $asked, int $kept, string $message): void
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(fn (string $key) => $params[$key] ?? null);
        $quote = $this->createStub(Quote::class);
        $session = $this->createStub(Session::class);
        $session->method('getQuote')->willReturn($quote);
        $cartPoints = $this->createMock(CartPoints::class);
        $cartPoints->expects($this->once())->method('apply')->with($quote, $asked)->willReturn($kept);
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addSuccessMessage')
            ->with($this->callback(fn ($text): bool => $text->getText() === $message
                && $text->getArguments() === ($kept ? [$kept] : [])));
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);

        (new Apply($request, $session, $cartPoints, $messages, $redirectFactory))->execute();
    }
}
