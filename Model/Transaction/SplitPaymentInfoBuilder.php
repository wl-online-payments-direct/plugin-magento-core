<?php
declare(strict_types=1);

namespace Worldline\PaymentCore\Model\Transaction;

use OnlinePayments\Sdk\Domain\OperationOutput;
use OnlinePayments\Sdk\Domain\PaymentOutput;
use OnlinePayments\Sdk\Domain\PaymentResponse;
use Worldline\PaymentCore\Api\AmountFormatterInterface;
use Worldline\PaymentCore\Api\Data\PaymentInfoInterface;
use Worldline\PaymentCore\Api\Data\PaymentInfoInterfaceFactory;
use Worldline\PaymentCore\Api\Data\PaymentProductsDetailsInterface;

/**
 * Builds payment info for a single part of a split payment from Worldline API operations
 */
class SplitPaymentInfoBuilder
{
    private const STATUS_CATEGORY_UNSUCCESSFUL = 'UNSUCCESSFUL';

    /**
     * @var PaymentInfoInterfaceFactory
     */
    private $paymentInfoFactory;

    /**
     * @var AmountFormatterInterface
     */
    private $amountFormatter;

    public function __construct(
        PaymentInfoInterfaceFactory $paymentInfoFactory,
        AmountFormatterInterface $amountFormatter
    ) {
        $this->paymentInfoFactory = $paymentInfoFactory;
        $this->amountFormatter = $amountFormatter;
    }

    public function buildSplitPaymentPart(PaymentResponse $paymentResponse, array $operations): PaymentInfoInterface
    {
        usort($operations, function (OperationOutput $first, OperationOutput $second): int {
            return $this->getOperationSequence($first) <=> $this->getOperationSequence($second);
        });

        $lastOperation = end($operations) ?: null;
        $amounts = $this->calculateSplitAmounts($operations, $lastOperation);

        $output = $paymentResponse->getPaymentOutput();
        $currency = $lastOperation
            ? (string) $lastOperation->getAmountOfMoney()->getCurrencyCode()
            : (string) $output->getAmountOfMoney()->getCurrencyCode();
        $paymentProductId = (int) $this->getPaymentProductId($paymentResponse);

        /** @var PaymentInfoInterface $paymentInfo */
        $paymentInfo = $this->paymentInfoFactory->create();
        $this->setOperationStatusInfo(
            $paymentInfo,
            $this->getStatusOperation($operations, $amounts['availableForRefund'])
        );

        $paymentInfo->setAuthorizedAmount($this->formatAmount($amounts['total'], $currency));
        $paymentInfo->setAmountAvailableForCapture(
            $this->formatPositiveAmount($amounts['availableForCapture'], $currency)
        );
        $paymentInfo->setRefundedAmount($this->formatPositiveAmount($amounts['refunded'], $currency));
        $paymentInfo->setAmountAvailableForRefund(
            $this->formatPositiveAmount($amounts['availableForRefund'], $currency)
        );
        $paymentInfo->setFraudResult($this->getFraudResult($output));
        $paymentInfo->setCardLastNumbers($this->getCardLastNumbers($output));
        $paymentInfo->setPaymentProductId($paymentProductId);
        $paymentInfo->setCurrency($currency);
        $paymentInfo->setPaymentMethod(
            (PaymentProductsDetailsInterface::PAYMENT_PRODUCTS[$paymentProductId]
                ?? PaymentProductsDetailsInterface::LEGACY_PAYMENT_PRODUCTS[$paymentProductId]
                ?? [])['group'] ?? ''
        );

        return $paymentInfo;
    }

    public function getPaymentProductId(PaymentResponse $paymentResponse): ?int
    {
        $output = $paymentResponse->getPaymentOutput();
        if (!$output) {
            return null;
        }

        $specificOutput = $output->getCardPaymentMethodSpecificOutput()
            ?? $output->getRedirectPaymentMethodSpecificOutput()
            ?? $output->getMobilePaymentMethodSpecificOutput()
            ?? $output->getSepaDirectDebitPaymentMethodSpecificOutput();
        if (!$specificOutput || $specificOutput->getPaymentProductId() === null) {
            return null;
        }

        return (int) $specificOutput->getPaymentProductId();
    }

    public function isFailedPaymentOperation(OperationOutput $operation): bool
    {
        $statusOutput = $operation->getStatusOutput();
        if (!$statusOutput) {
            return false;
        }

        $statusCode = (int) $statusOutput->getStatusCode();
        if (in_array($statusCode, TransactionStatusInterface::FAILED_PAYMENT_CODES, true)) {
            return true;
        }

        return $statusOutput->getStatusCategory() === self::STATUS_CATEGORY_UNSUCCESSFUL
            && !in_array(
                $statusCode,
                [
                    TransactionStatusInterface::AUTHORISED_AND_CANCELLED,
                    TransactionStatusInterface::REFUND_REJECTED_CODE,
                ],
                true
            );
    }

    /**
     * Calculate authorized total and available amounts for the sorted operations of one split payment part
     *
     * @param OperationOutput[] $operations
     * @param OperationOutput|null $lastOperation
     *
     * @return int[] keys: total, availableForCapture, availableForRefund, refunded
     */
    private function calculateSplitAmounts(array $operations, ?OperationOutput $lastOperation): array
    {
        $amounts = $this->sumOperationAmountsByStatus($operations);
        $authorized = $amounts[TransactionStatusInterface::PENDING_CAPTURE_CODE];
        $captured = $amounts[TransactionStatusInterface::CAPTURED_CODE];
        $captureRequested = $amounts[TransactionStatusInterface::CAPTURE_REQUESTED]
            + $amounts[TransactionStatusInterface::PAYMENT_PROCESSING];
        $refunded = $amounts[TransactionStatusInterface::REFUNDED_CODE];
        $pendingRefund = $amounts[TransactionStatusInterface::PENDING_REFUND_CODE];
        $cancelled = $amounts[TransactionStatusInterface::AUTHORISED_AND_CANCELLED];

        $total = $authorized > 0 ? $authorized : $captured + $captureRequested;
        if ($total <= 0 && $lastOperation) {
            $total = (int) $lastOperation->getAmountOfMoney()->getAmount();
        }

        $availableForCapture = $authorized > 0
            ? max(0, $authorized - $captured - $captureRequested - $cancelled)
            : 0;

        return [
            'total' => (int) $total,
            'availableForCapture' => (int) $availableForCapture,
            'availableForRefund' => max(0, $captured - $refunded - $pendingRefund),
            'refunded' => (int) $refunded,
        ];
    }

    private function setOperationStatusInfo(PaymentInfoInterface $paymentInfo, ?OperationOutput $operation): void
    {
        if (!$operation) {
            return;
        }

        $paymentInfo->setStatus((string) $operation->getStatus());
        $paymentInfo->setStatusCode((int) $operation->getStatusOutput()->getStatusCode());
        $paymentInfo->setLastTransactionNumber((string) $operation->getId());
    }

    private function sumOperationAmountsByStatus(array $operations): array
    {
        $amounts = [
            TransactionStatusInterface::PENDING_CAPTURE_CODE => 0,
            TransactionStatusInterface::CAPTURED_CODE => 0,
            TransactionStatusInterface::CAPTURE_REQUESTED => 0,
            TransactionStatusInterface::PAYMENT_PROCESSING => 0,
            TransactionStatusInterface::REFUNDED_CODE => 0,
            TransactionStatusInterface::PENDING_REFUND_CODE => 0,
            TransactionStatusInterface::AUTHORISED_AND_CANCELLED => 0,
        ];

        foreach ($operations as $operation) {
            $statusCode = (int) $operation->getStatusOutput()->getStatusCode();
            if (array_key_exists($statusCode, $amounts)) {
                $amounts[$statusCode] += (int) $operation->getAmountOfMoney()->getAmount();
            }
        }

        return $amounts;
    }

    private function getStatusOperation(array $operations, int $availableForRefund): ?OperationOutput
    {
        $candidates = array_values(array_filter($operations, function (OperationOutput $operation): bool {
            return !$this->isFailedPaymentOperation($operation);
        })) ?: $operations;

        $statusOperation = end($candidates) ?: null;
        if (!$statusOperation || $availableForRefund <= 0) {
            return $statusOperation;
        }

        $statusCode = (int) $statusOperation->getStatusOutput()->getStatusCode();
        if (!in_array(
            $statusCode,
            [
                TransactionStatusInterface::REFUNDED_CODE,
                TransactionStatusInterface::REFUND_REJECTED_CODE,
                TransactionStatusInterface::AUTHORISED_AND_CANCELLED,
            ],
            true
        )) {
            return $statusOperation;
        }

        foreach (array_reverse($candidates) as $operation) {
            if ((int) $operation->getStatusOutput()->getStatusCode() === TransactionStatusInterface::CAPTURED_CODE) {
                return $operation;
            }
        }

        return $statusOperation;
    }

    private function getOperationSequence(OperationOutput $operation): int
    {
        $operationId = (string) $operation->getId();
        $separatorPosition = strrpos($operationId, '_');

        return $separatorPosition === false ? 0 : (int) substr($operationId, $separatorPosition + 1);
    }

    private function getFraudResult(PaymentOutput $output): string
    {
        $specificOutput = $output->getCardPaymentMethodSpecificOutput()
            ?? $output->getRedirectPaymentMethodSpecificOutput()
            ?? $output->getMobilePaymentMethodSpecificOutput()
            ?? $output->getSepaDirectDebitPaymentMethodSpecificOutput();
        if (!$specificOutput || !$specificOutput->getFraudResults()) {
            return '';
        }

        return (string) $specificOutput->getFraudResults()->getFraudServiceResult();
    }

    private function getCardLastNumbers(PaymentOutput $output): string
    {
        $cardOutput = $output->getCardPaymentMethodSpecificOutput();
        if (!$cardOutput || !$cardOutput->getCard()) {
            return '';
        }

        return trim((string) $cardOutput->getCard()->getCardNumber(), '*');
    }

    private function formatPositiveAmount(int $amount, string $currency): ?float
    {
        return $amount > 0 ? $this->formatAmount($amount, $currency) : null;
    }

    private function formatAmount(int $amount, string $currency): float
    {
        return $this->amountFormatter->formatToFloat($amount, $currency);
    }
}
