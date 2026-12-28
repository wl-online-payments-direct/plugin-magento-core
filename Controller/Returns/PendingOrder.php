<?php
declare(strict_types=1);

namespace Worldline\PaymentCore\Controller\Returns;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Phrase;
use Psr\Log\LoggerInterface;
use Worldline\PaymentCore\Api\PendingOrderManagerInterface;
use Worldline\PaymentCore\Model\Order\AbandonedPaymentQuoteRestorer;
use Worldline\PaymentCore\Model\Order\FailedOrderCreationNotification;

class PendingOrder extends Action implements HttpPostActionInterface
{
    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var PendingOrderManagerInterface
     */
    private $pendingOrderManager;

    /**
     * @var FailedOrderCreationNotification
     */
    private $failedOrderCreationNotification;

    /**
     * @var Session
     */
    private $checkoutSession;

    private $abandonedPaymentQuoteRestorer;

    public function __construct(
        Context $context,
        LoggerInterface $logger,
        PendingOrderManagerInterface $pendingOrderManager,
        FailedOrderCreationNotification $failedOrderCreationNotification,
        Session $checkoutSession,
        AbandonedPaymentQuoteRestorer $abandonedPaymentQuoteRestorer
    ) {
        parent::__construct($context);
        $this->logger = $logger;
        $this->pendingOrderManager = $pendingOrderManager;
        $this->failedOrderCreationNotification = $failedOrderCreationNotification;
        $this->checkoutSession = $checkoutSession;
        $this->abandonedPaymentQuoteRestorer = $abandonedPaymentQuoteRestorer;
    }

    public function execute(): ResultInterface
    {
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $incrementId = $this->getRequest()->getParam('incrementId', '');

        if ($incrementId === '') {
            return $result->setData(['status' => false]);
        }

        if ((string)$this->checkoutSession->getLastRealOrderId() !== (string)$incrementId) {
            return $result->setData(['status' => false]);
        }

        try {
            $param['status'] = $this->pendingOrderManager->processPendingOrder($incrementId);
            if ($param['status'] === true && $this->abandonedPaymentQuoteRestorer->restoreIfAbandoned($incrementId)) {
                $this->messageManager->addErrorMessage(__('Your payment was not completed. Please try again.'));

                return $result->setData([
                    'status' => false,
                    'redirectUrl' => $this->_url->getUrl('checkout/cart'),
                ]);
            }

            if ($param['status'] === false) {
                $this->processException($incrementId, __('Sorry, but something went wrong'));
            }

            return $result->setData($param);
        } catch (LocalizedException $e) {
            $this->logger->error($e->getMessage(), ['reserved_order_id' => $incrementId]);
            return $result->setData([
                'error' => $this->processException($incrementId, $e->getMessage()),
            ]);
        }
    }

    /**
     * @param string $incrementId
     * @param $errorMessage
     * @return string|Phrase
     * @throws MailException
     */
    private function processException(string $incrementId, $errorMessage)
    {
        $this->failedOrderCreationNotification->notify(
            $incrementId,
            (string)$errorMessage,
            FailedOrderCreationNotification::WAITING_PAGE_SPACE
        );
        $this->messageManager->addErrorMessage($errorMessage);
        return $errorMessage;
    }
}
