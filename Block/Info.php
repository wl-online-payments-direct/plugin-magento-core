<?php
declare(strict_types=1);

namespace Worldline\PaymentCore\Block;

use Magento\Payment\Block\Info as MagentoInfo;
use Worldline\PaymentCore\Api\Config\GeneralSettingsConfigInterface;
use Worldline\PaymentCore\Model\Order\CurrencyAmountNormalizer;
use Worldline\PaymentCore\Model\Order\ValidatorPool\DiscrepancyValidator;
use Worldline\PaymentCore\Model\OrderState\OrderStateHelper;
use Magento\Framework\Phrase;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Template\Context;
use Magento\Payment\Model\MethodInterface;
use OnlinePayments\Sdk\Domain\PaymentResponse;
use Psr\Log\LoggerInterface;
use Worldline\PaymentCore\Api\ClientProviderInterface;
use Worldline\PaymentCore\Api\Data\PaymentInfoInterface;
use Worldline\PaymentCore\Api\Data\PaymentProductsDetailsInterface;
use Worldline\PaymentCore\Api\InfoFormatterInterface;
use Worldline\PaymentCore\Model\Config\WorldlineConfig;
use Worldline\PaymentCore\Model\Transaction\PaymentInfoBuilder;
use Worldline\PaymentCore\Model\Transaction\SplitPaymentInfoBuilder;
use Worldline\PaymentCore\Model\Transaction\TransactionStatusInterface;
use Worldline\PaymentCore\Api\Ui\PaymentIconsProviderInterface;

/**
 * @SuppressWarnings(PHPMD.ExcessiveParameterList)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.TooManyFields)
 */
class Info extends MagentoInfo
{
    public const MAX_HEIGHT = '25px';

    private const VOUCHER_ONLY_STANDARD_DISPLAY_PRODUCTS = [
        PaymentProductsDetailsInterface::CHEQUE_VACANCES_CONNECT_PRODUCT_ID,
        PaymentProductsDetailsInterface::CHEQUE_VACANCES_CONNECT_LEGACY_PRODUCT_ID,
        PaymentProductsDetailsInterface::MEALVOUCHERS_PRODUCT_ID,
    ];

    private const REFUND_OPERATION_STATUS_CODES = [
        TransactionStatusInterface::REFUNDED_CODE,
        TransactionStatusInterface::PENDING_REFUND_CODE,
        TransactionStatusInterface::REFUND_UNCERTAIN_CODE,
        TransactionStatusInterface::REFUND_REJECTED_CODE,
    ];

    /**
     * @var PaymentIconsProviderInterface
     */
    private $paymentIconProvider;

    /**
     * @var PaymentInfoBuilder
     */
    private $paymentInfoBuilder;

    /**
     * @var InfoFormatterInterface
     */
    private $infoFormatter;

    /**
     * @var PaymentInfoInterface
     */
    private $paymentInformation;

    /**
     * @var ClientProviderInterface
     */
    private $clientProvider;

    /**
     * @var WorldlineConfig
     */
    private $worldlineConfig;

    /**
     * @var array
     */
    private $paymentDetails;

    private $splitPaymentParts;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var string
     */
    protected $_template = 'Worldline_PaymentCore::info/default.phtml';

    /**
     * @var GeneralSettingsConfigInterface
     */
    private $generalSettings;

    /**
     * @var DiscrepancyValidator
     */
    private $discrepancyValidator;

    /**
     * @var CurrencyAmountNormalizer
     */
    private $currencyAmountNormalizer;

    /**
     * @var OrderStateHelper
     */
    private $orderStateHelper;

    /**
     * @var SplitPaymentInfoBuilder
     */
    private $splitPaymentInfoBuilder;

    /**
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
     * @SuppressWarnings(PHPMD.TooManyFields)
     */
    public function __construct(
        Context $context,
        PaymentIconsProviderInterface $paymentIconProvider,
        PaymentInfoBuilder $paymentInfoBuilder,
        InfoFormatterInterface $infoFormatter,
        ClientProviderInterface $clientProvider,
        WorldlineConfig $worldlineConfig,
        LoggerInterface $logger,
        Registry $registry,
        GeneralSettingsConfigInterface $generalSettings,
        DiscrepancyValidator $discrepancyValidator,
        CurrencyAmountNormalizer $currencyAmountNormalizer,
        OrderStateHelper $orderStateHelper,
        SplitPaymentInfoBuilder $splitPaymentInfoBuilder,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->paymentIconProvider = $paymentIconProvider;
        $this->paymentInfoBuilder = $paymentInfoBuilder;
        $this->infoFormatter = $infoFormatter;
        $this->clientProvider = $clientProvider;
        $this->worldlineConfig = $worldlineConfig;
        $this->logger = $logger;
        $this->registry = $registry;
        $this->generalSettings = $generalSettings;
        $this->discrepancyValidator = $discrepancyValidator;
        $this->currencyAmountNormalizer = $currencyAmountNormalizer;
        $this->orderStateHelper = $orderStateHelper;
        $this->splitPaymentInfoBuilder = $splitPaymentInfoBuilder;
    }

    public function getTransactionInfo(): array
    {
        $splitPaymentParts = $this->getSplitPaymentParts();
        if (!$splitPaymentParts) {
            return [$this->infoFormatter->format($this->getPaymentInformation())];
        }

        $specificInformation = [];
        foreach ($splitPaymentParts as $splitPaymentPart) {
            $specificInformation[] = $this->infoFormatter->format($splitPaymentPart);
            if (!$this->isSplitPaymentProduct($splitPaymentPart->getPaymentProductId())) {
                $this->applyMainPaymentPart($splitPaymentPart);
            }
        }

        return $specificInformation;
    }

    /**
     * @return array|void
     */
    public function getOrderDiscrepancy()
    {
        $order = $this->registry->registry('current_order');
        if (!$order) {
            return;
        }

        $paymentInfo = $this->getPaymentInformation();

        $wlPayment = $this->discrepancyValidator->getWlPayment($order->getIncrementId());
        if (!$wlPayment) {
            return [];
        }

        $currency = $wlPayment->getCurrency();
        $paymentAmount = (float)$this->currencyAmountNormalizer->normalize((float) $wlPayment->getAmount(), $currency);
        $statusCode = $paymentInfo->getStatusCode();
        $orderTotal = round((float)$order->getGrandTotal(), 2);
        $isDiscrepancyOrder = ($orderTotal !== $paymentAmount) &&
            ($order->getStatus() === $this->generalSettings->getOrderDiscrepancyStatus());

        return [
            'isDiscrepancyOrder' => $isDiscrepancyOrder,
            'orderTotal' => $orderTotal,
            'currency' => $order->getOrderCurrency()->getCurrencySymbol(),
            'paymentAmount' => $paymentAmount,
            'statusCode' => $statusCode,
            'transactionId' => $paymentInfo->getLastTransactionNumber(),
            'currencyName' => $currency
        ];
    }

    /**
     * @return bool
     */
    public function isOrderDiscrepancyAccepted(): bool
    {
        $order = $this->registry->registry('current_order');
        if (!$order) {
            return false;
        }

        return (bool)$order->getData('discrepancy_accepted');
    }

    /**
     * @return bool
     */
    public function isOrderDiscrepancyRefunded(): bool
    {
        $order = $this->registry->registry('current_order');
        if (!$order) {
            return false;
        }

        return (bool)$order->getData('discrepancy_rejected');
    }

    /**
     * @return mixed
     */
    public function getCurrentOrderId()
    {
        $order = $this->registry->registry('current_order');

        return $order ? $order->getId() : '';
    }

    public function getPaymentTitle(array $paymentInformation = []): string
    {
        $methodUsed = __('Payment');
        $paymentProductId = array_key_exists('paymentProductId', $paymentInformation)
            ? $paymentInformation['paymentProductId'] :
            $this->getPaymentInformation()->getPaymentProductId();
        $paymentProduct = PaymentProductsDetailsInterface::PAYMENT_PRODUCTS[$paymentProductId]
            ?? PaymentProductsDetailsInterface::LEGACY_PAYMENT_PRODUCTS[$paymentProductId]
            ?? [];
        if ($paymentProductId && !empty($paymentProduct['label'])) {
            $methodUsed = $paymentProduct['label'];
        }

        return __('%1 with Worldline', $methodUsed)->render();
    }

    public function getIconUrl(array $paymentInformation = []): string
    {
        return $this->getIconForType($paymentInformation)['url'] ?? '';
    }

    public function getIconWidth(array $paymentInformation = []): int
    {
        return $this->getIconForType($paymentInformation)['width'];
    }

    public function getIconHeight(array $paymentInformation = []): int
    {
        return $this->getIconForType($paymentInformation)['height'];
    }

    public function getIconTitle(array $paymentInformation = []): Phrase
    {
        return __($this->getIconForType($paymentInformation)['title']);
    }

    public function getAspectRatio(): string
    {
        return $this->getIconWidth() . '/' . $this->getIconHeight();
    }

    public function getMaxHeight(): string
    {
        return self::MAX_HEIGHT;
    }

    private function getIconForType(array $paymentInformation = []): array
    {
        $paymentProductId = array_key_exists('paymentProductId', $paymentInformation) ?
            $paymentInformation['paymentProductId'] :
            $this->getPaymentInformation()->getPaymentProductId();

        $storeId = (int)$this->getInfo()->getOrder()->getStoreId();
        return $this->paymentIconProvider->getIconById($paymentProductId, $storeId);
    }

    private function applyMainPaymentPart(PaymentInfoInterface $mainPaymentPart): void
    {
        $paymentInformation = $this->getPaymentInformation();
        $paymentInformation->setPaymentProductId((int)$mainPaymentPart->getPaymentProductId());
        $paymentInformation->setPaymentMethod($mainPaymentPart->getPaymentMethod());
        $paymentInformation->setCardLastNumbers($mainPaymentPart->getCardLastNumbers());
    }

    public function getPaymentInformation(): PaymentInfoInterface
    {
        if (null === $this->paymentInformation) {
            $this->paymentInformation = $this->paymentInfoBuilder->build($this->getInfo()->getOrder());
        }

        return $this->paymentInformation;
    }

    /**
     * @return PaymentInfoInterface[]
     */
    public function getSplitPaymentsInformation(): array
    {
        return array_values(array_filter(
            $this->getSplitPaymentParts(),
            function (PaymentInfoInterface $splitPaymentPart): bool {
                return $this->isSplitPaymentProduct($splitPaymentPart->getPaymentProductId());
            }
        ));
    }

    private function getSplitPaymentParts(): array
    {
        if ($this->splitPaymentParts !== null) {
            return $this->splitPaymentParts;
        }

        $this->splitPaymentParts = [];
        $storeId = (int)$this->getInfo()->getOrder()->getStoreId();

        try {
            $this->loadPaymentDetails($storeId);
            $paymentGroups = $this->groupOperationsByPaymentProduct($storeId);
            if (!$this->isSplitPayment($paymentGroups)) {
                return $this->splitPaymentParts;
            }

            $splitProductParts = [];
            $otherParts = [];
            foreach ($paymentGroups as $productId => $paymentGroup) {
                $splitPaymentPart = $this->splitPaymentInfoBuilder->buildSplitPaymentPart(
                    $paymentGroup['payment'],
                    $paymentGroup['operations']
                );
                if ($this->isSplitPaymentProduct($productId)) {
                    $splitProductParts[] = $splitPaymentPart;
                } else {
                    $otherParts[] = $splitPaymentPart;
                }
            }

            $this->splitPaymentParts = array_merge($splitProductParts, $otherParts);
        } catch (\Throwable $exception) {
            $this->logger->error($exception->getMessage());
            $this->splitPaymentParts = [];
        }

        return $this->splitPaymentParts;
    }

    /**
     * Load payment details if not already loaded.
     *
     * @param int $storeId
     *
     * @return void
     */
    private function loadPaymentDetails(int $storeId): void
    {
        if ($this->paymentDetails !== null) {
            return;
        }

        $order = $this->getInfo()->getOrder();
        $paymentId = $this->paymentInfoBuilder->getPaymentByOrderId($order);

        $this->paymentDetails = $this->clientProvider->getClient($storeId)
            ->merchant($this->worldlineConfig->getMerchantId($storeId))
            ->payments()
            ->getPaymentDetails($paymentId);
    }

    private function groupOperationsByPaymentProduct(int $storeId): array
    {
        $paymentGroups = [];
        $unassignedOperations = [];

        foreach ($this->paymentDetails->getOperations() ?: [] as $operation) {
            if ($this->isRefundOperation($operation)) {
                $unassignedOperations[] = $operation;
                continue;
            }

            $payment = $this->safeGetPayment($storeId, (string)$operation->getId());
            $productId = $payment instanceof PaymentResponse
                ? $this->splitPaymentInfoBuilder->getPaymentProductId($payment)
                : null;
            if ($productId === null) {
                $unassignedOperations[] = $operation;
                continue;
            }

            if (!isset($paymentGroups[$productId])) {
                $paymentGroups[$productId] = [
                    'payment' => $payment,
                    'paymentMethod' => (string)$operation->getPaymentMethod(),
                    'operations' => [],
                ];
            }

            $paymentGroups[$productId]['operations'][] = $operation;
        }

        $paymentGroups = array_filter($paymentGroups, function (array $paymentGroup): bool {
            return $this->hasSuccessfulOperation($paymentGroup);
        });

        foreach ($unassignedOperations as $operation) {
            $productId = $this->findPaymentGroupByMethod($paymentGroups, (string)$operation->getPaymentMethod());
            if ($productId !== null) {
                $paymentGroups[$productId]['operations'][] = $operation;
            }
        }

        return $paymentGroups;
    }

    private function hasSuccessfulOperation(array $paymentGroup): bool
    {
        foreach ($paymentGroup['operations'] as $operation) {
            if (!$this->splitPaymentInfoBuilder->isFailedPaymentOperation($operation)) {
                return true;
            }
        }

        return false;
    }

    private function findPaymentGroupByMethod(array $paymentGroups, string $paymentMethod): ?int
    {
        $matchingProductIds = [];
        foreach ($paymentGroups as $productId => $paymentGroup) {
            if ($paymentGroup['paymentMethod'] === $paymentMethod) {
                $matchingProductIds[] = (int)$productId;
            }
        }

        return count($matchingProductIds) === 1 ? $matchingProductIds[0] : null;
    }

    private function isSplitPayment(array $paymentGroups): bool
    {
        $productIds = array_map('intval', array_keys($paymentGroups));
        if (!array_intersect($productIds, PaymentProductsDetailsInterface::SPLIT_PAYMENT_PRODUCTS)) {
            return false;
        }

        return count($productIds) > 1
            || !in_array($productIds[0], self::VOUCHER_ONLY_STANDARD_DISPLAY_PRODUCTS, true);
    }

    /**
     * Safely fetch a payment and log any exceptions.
     *
     * @param int $storeId
     * @param string $paymentId
     *
     * @return object|null
     */
    private function safeGetPayment(int $storeId, string $paymentId): ?object
    {
        try {
            return $this->clientProvider->getClient($storeId)
                ->merchant($this->worldlineConfig->getMerchantId($storeId))
                ->payments()
                ->getPayment($paymentId);
        } catch (\Exception $e) {
            $this->logger->error($e->getMessage());
            return null;
        }
    }

    /**
     * Refund operations are listed among the payment's operations, but their ids are not payment ids:
     * GET /payments/{id} returns 404 UNKNOWN_PAYMENT_ID for them, so they must not be looked up.
     *
     * @param object $operation
     *
     * @return bool
     */
    private function isRefundOperation($operation): bool
    {
        $statusOutput = $operation->getStatusOutput();
        $statusCode = $statusOutput ? (int)$statusOutput->getStatusCode() : null;

        return in_array($statusCode, self::REFUND_OPERATION_STATUS_CODES, true)
            || strpos((string)$operation->getStatus(), 'REFUND') === 0;
    }

    private function isSplitPaymentProduct(?int $productId): bool
    {
        return in_array($productId, PaymentProductsDetailsInterface::SPLIT_PAYMENT_PRODUCTS, true);
    }

    public function getMethod(): MethodInterface
    {
        return $this->getInfo()->getOrder()->getPayment()->getMethodInstance();
    }

    public function toPdf(): string
    {
        $this->setTemplate('Worldline_PaymentCore::info/pdf/worldline_payment.phtml');
        return $this->toHtml();
    }
}
