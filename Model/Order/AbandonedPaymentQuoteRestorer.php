<?php
declare(strict_types=1);

namespace Worldline\PaymentCore\Model\Order;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\OrderFactory;
use OnlinePayments\Sdk\Domain\PaymentResponse;
use Psr\Log\LoggerInterface;
use Worldline\PaymentCore\Api\Data\PaymentProductsDetailsInterface;
use Worldline\PaymentCore\Api\Payment\PaymentIdFormatterInterface;
use Worldline\PaymentCore\Api\QuoteResourceInterface;
use Worldline\PaymentCore\Api\Service\Payment\CancelPaymentServiceInterface;
use Worldline\PaymentCore\Api\Service\Payment\GetPaymentServiceInterface;
use Worldline\PaymentCore\Model\Transaction\TransactionStatusInterface;

class AbandonedPaymentQuoteRestorer
{
    private const ABANDONABLE_PRODUCT_IDS = [
        PaymentProductsDetailsInterface::CHEQUE_VACANCES_CONNECT_PRODUCT_ID,
    ];

    private $orderFactory;

    private $quoteResource;

    private $paymentIdFormatter;

    private $getPaymentService;

    private $cancelPaymentService;

    private $abandonedQuoteReactivator;

    private $logger;

    public function __construct(
        OrderFactory $orderFactory,
        QuoteResourceInterface $quoteResource,
        PaymentIdFormatterInterface $paymentIdFormatter,
        GetPaymentServiceInterface $getPaymentService,
        CancelPaymentServiceInterface $cancelPaymentService,
        AbandonedQuoteReactivator $abandonedQuoteReactivator,
        LoggerInterface $logger
    ) {
        $this->orderFactory = $orderFactory;
        $this->quoteResource = $quoteResource;
        $this->paymentIdFormatter = $paymentIdFormatter;
        $this->getPaymentService = $getPaymentService;
        $this->cancelPaymentService = $cancelPaymentService;
        $this->abandonedQuoteReactivator = $abandonedQuoteReactivator;
        $this->logger = $logger;
    }

    public function restoreIfAbandoned(string $incrementId): bool
    {
        if ($this->orderFactory->create()->loadByIncrementId($incrementId)->getId()) {
            return false;
        }

        $quote = $this->quoteResource->getQuoteByReservedOrderId($incrementId);
        if (!$quote) {
            return false;
        }

        $storeId = (int)$quote->getStoreId();
        try {
            $paymentId = $this->paymentIdFormatter->validateAndFormat(
                (string)$quote->getPayment()->getAdditionalInformation('payment_id'),
                true
            );
            $payment = $this->getPaymentService->execute($paymentId, $storeId);
        } catch (LocalizedException $e) {
            return false;
        }

        if (!$this->isAbandoned($payment) || !$this->cancel($payment, $storeId, $incrementId)) {
            return false;
        }

        try {
            $this->abandonedQuoteReactivator->reactivate($quote);
        } catch (\Exception $e) {
            $this->logger->error($e->getMessage(), ['reserved_order_id' => $incrementId]);
            return false;
        }

        return true;
    }

    private function isAbandoned(PaymentResponse $payment): bool
    {
        if (!$payment->getStatusOutput() || !$payment->getPaymentOutput()) {
            return false;
        }

        if ((int)$payment->getStatusOutput()->getStatusCode() !== TransactionStatusInterface::WAITING_AUTHENTICATION) {
            return false;
        }

        $redirectOutput = $payment->getPaymentOutput()->getRedirectPaymentMethodSpecificOutput();

        return $redirectOutput
            && in_array((int)$redirectOutput->getPaymentProductId(), self::ABANDONABLE_PRODUCT_IDS, true);
    }

    private function cancel(PaymentResponse $payment, int $storeId, string $incrementId): bool
    {
        try {
            $response = $this->cancelPaymentService->execute($payment, $storeId);
        } catch (LocalizedException $e) {
            $this->logger->warning($e->getMessage(), ['reserved_order_id' => $incrementId]);
            return false;
        }

        $cancelledPayment = $response->getPayment();
        if (!$cancelledPayment || !$cancelledPayment->getStatusOutput()) {
            return false;
        }

        $statusCode = (int)$cancelledPayment->getStatusOutput()->getStatusCode();
        if ($statusCode !== TransactionStatusInterface::CANCELLED_BY_CUSTOMER) {
            $this->logger->warning(
                'Abandoned payment cancellation returned an unexpected status, quote is not restored',
                ['reserved_order_id' => $incrementId, 'status_code' => $statusCode]
            );
            return false;
        }

        return true;
    }
}
