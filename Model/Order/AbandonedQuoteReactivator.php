<?php
declare(strict_types=1);

namespace Worldline\PaymentCore\Model\Order;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;

/**
 * Makes the quote of an abandoned payment active again and puts it back into the checkout session
 */
class AbandonedQuoteReactivator
{
    private const STALE_PAYMENT_KEYS = [
        'payment_id',
        'payment_ids',
        'return_id',
    ];

    /**
     * @var CartRepositoryInterface
     */
    private $cartRepository;

    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    public function __construct(
        CartRepositoryInterface $cartRepository,
        CheckoutSession $checkoutSession
    ) {
        $this->cartRepository = $cartRepository;
        $this->checkoutSession = $checkoutSession;
    }

    public function reactivate(CartInterface $quote): void
    {
        $quotePayment = $quote->getPayment();
        foreach (self::STALE_PAYMENT_KEYS as $key) {
            $quotePayment->unsAdditionalInformation($key);
        }

        $quote->setIsActive(true);
        $quote->setReservedOrderId(null);
        $this->cartRepository->save($quote);
        $this->checkoutSession->replaceQuote($quote);
        $this->checkoutSession->unsLastRealOrderId();
    }
}
