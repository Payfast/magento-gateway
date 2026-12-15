<?php

/**
 * @noinspection PhpUnused
 */

/**
 * @noinspection PhpPropertyOnlyWrittenInspection
 */

/*
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Controller\Redirect;

use Exception;
use Laminas\Uri\Uri;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Customer\Model\Url;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\DB\Transaction;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use GuzzleHttp\Client;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Session\Generic;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Url\Helper\Data;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Result\PageFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment\Transaction\Builder;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Store\Model\StoreManagerInterface;
use PayGate\PayWeb\Controller\AbstractPaygate;
use PayGate\PayWeb\Model\Config as PayGateConfig;
use PayGate\PayWeb\Model\ConfigFactory;
use PayGate\PayWeb\Model\PayGate;
use PayGate\PayWeb\Model\ResponseValidator;
use Psr\Log\LoggerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Checkout\Controller\Express\RedirectLoginInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Customer;
use Magento\Framework\App\ObjectManager;
use PayGate\PayWeb\Model\Config;
use PayGate\PayWeb\Helper\OrderLock;
use PayGate\PayWeb\Helper\TransactionRetry;
use PayGate\PayWeb\Helper\EmailDuplicatePrevention;
use PayGate\PayWeb\Helper\InvoiceDuplicatePrevention;
use Magento\Framework\DB\Adapter\DeadlockException;
use Payfast\PayfastCommon\Gateway\Request\PaymentRequest;

/**
 * Responsible for loading page content.
 *
 * This is a basic controller that only loads the corresponding layout file. It may duplicate other such
 * controllers, and thus it is considered tech debt. This code duplication will be resolved in future releases.
 */
class Success extends AbstractPaygate implements RedirectLoginInterface
{
    /**
     * @var PayGate $_paymentMethod
     */
    protected PayGate $_paymentMethod;

    /**
     * @var Transaction
     */
    private Transaction $transactionModel;

    /**
     * @var ScopeConfigInterface
     */
    private ScopeConfigInterface $scopeConfigInterface;

    /**
     * @var Order
     */
    private Order $orderModel;

    /**
     * @var Client
     */
    protected Client $httpClient;

    /**
     * @var ResultFactory
     */
    protected ResultFactory $resultFactory;
    /**
     * @var Uri
     */
    private Uri $uriHandler;
    /**
     * @var Request
     */
    protected Request $request;
    /**
     * @var Url
     */
    protected Url $customerUrl;
    /**
     * @var CustomerSession
     */
    private CustomerSession $customerSession;
    /**
     * @var CustomerRepositoryInterface
     */
    private CustomerRepositoryInterface $customerRepository;
    /**
     * @var ConfigFactory|PayGateConfig
     */
    private ConfigFactory|PayGateConfig $_paygateconfig;
    /**
     * @var string
     */
    private string $enableLogging;
    /**
     * @var OrderStatusHistoryRepositoryInterface
     */
    private OrderStatusHistoryRepositoryInterface $orderStatusHistoryRepository;

    /**
     * How long after an order was paid the customer's return is still accepted for it, in seconds.
     */
    private const PAID_ORDER_RETURN_WINDOW = 1800;

    /**
     * @var OrderLock
     */
    private OrderLock $orderLock;

    /**
     * True when the customer came back to an order the notification has already paid.
     *
     * @var bool
     */
    private bool $paidOrderReturn = false;

    /**
     * @var TransactionRetry
     */
    private TransactionRetry $transactionRetry;

    /**
     * @var EmailDuplicatePrevention
     */
    private EmailDuplicatePrevention $emailDuplicatePrevention;

    /**
     * @var InvoiceDuplicatePrevention
     */
    private InvoiceDuplicatePrevention $invoiceDuplicatePrevention;

    /**
     * @var ResponseValidator
     */
    private ResponseValidator $responseValidator;

    /**
     * @param PageFactory $pageFactory
     * @param CustomerSession $customerSession
     * @param CheckoutSession $checkoutSession
     * @param OrderFactory $orderFactory
     * @param Generic $paygateSession
     * @param Data $urlHelper
     * @param Url $customerUrl
     * @param LoggerInterface $logger
     * @param TransactionFactory $transactionFactory
     * @param InvoiceService $invoiceService
     * @param InvoiceSender $invoiceSender
     * @param PayGate $paymentMethod
     * @param UrlInterface $urlBuilder
     * @param OrderRepositoryInterface $orderRepository
     * @param StoreManagerInterface $storeManager
     * @param OrderSender $orderSender
     * @param DateTime $date
     * @param CollectionFactory $orderCollectionFactory
     * @param Builder $_transactionBuilder
     * @param Order $orderModel
     * @param ScopeConfigInterface $scopeConfigInterface
     * @param Transaction $transactionModel
     * @param Client $httpClient
     * @param ObjectManagerInterface $objectManager
     * @param Uri $uriHandler
     * @param Request $request
     * @param ManagerInterface $messageManager
     * @param ResultFactory $resultFactory
     * @param CustomerRepositoryInterface $customerRepository
     * @param PayGateConfig $paygateconfig
     * @param OrderStatusHistoryRepositoryInterface $orderStatusHistoryRepository
     * @param OrderLock $orderLock
     * @param TransactionRetry $transactionRetry
     * @param EmailDuplicatePrevention $emailDuplicatePrevention
     * @param InvoiceDuplicatePrevention $invoiceDuplicatePrevention
     * @param ResponseValidator $responseValidator
     */
    public function __construct(
        PageFactory $pageFactory,
        CustomerSession $customerSession,
        CheckoutSession $checkoutSession,
        OrderFactory $orderFactory,
        Generic $paygateSession,
        Data $urlHelper,
        Url $customerUrl,
        LoggerInterface $logger,
        TransactionFactory $transactionFactory,
        InvoiceService $invoiceService,
        InvoiceSender $invoiceSender,
        PayGate $paymentMethod,
        UrlInterface $urlBuilder,
        OrderRepositoryInterface $orderRepository,
        StoreManagerInterface $storeManager,
        OrderSender $orderSender,
        DateTime $date,
        CollectionFactory $orderCollectionFactory,
        Builder $_transactionBuilder,
        Order $orderModel,
        ScopeConfigInterface $scopeConfigInterface,
        Transaction $transactionModel,
        Client $httpClient,
        ObjectManagerInterface $objectManager,
        Uri $uriHandler,
        Request $request,
        ManagerInterface $messageManager,
        ResultFactory $resultFactory,
        CustomerRepositoryInterface $customerRepository,
        PayGateConfig $paygateconfig,
        OrderStatusHistoryRepositoryInterface $orderStatusHistoryRepository,
        OrderLock $orderLock,
        TransactionRetry $transactionRetry,
        EmailDuplicatePrevention $emailDuplicatePrevention,
        InvoiceDuplicatePrevention $invoiceDuplicatePrevention,
        ResponseValidator $responseValidator
    ) {
        $this->orderModel                   = $orderModel;
        $this->scopeConfigInterface         = $scopeConfigInterface;
        $this->transactionModel             = $transactionModel;
        $this->httpClient                   = $httpClient;
        $this->uriHandler                   = $uriHandler;
        $this->resultFactory                = $resultFactory;
        $this->customerUrl                  = $customerUrl;
        $this->customerSession              = $customerSession;
        $this->customerRepository           = $customerRepository;
        $this->_paygateconfig               = $paygateconfig;
        $this->enableLogging                = $this->_paygateconfig->getEnableLogging();
        $this->orderStatusHistoryRepository = $orderStatusHistoryRepository;
        $this->orderLock                    = $orderLock;
        $this->transactionRetry             = $transactionRetry;
        $this->emailDuplicatePrevention     = $emailDuplicatePrevention;
        $this->invoiceDuplicatePrevention   = $invoiceDuplicatePrevention;
        $this->responseValidator            = $responseValidator;

        parent::__construct(
            $pageFactory,
            $customerSession,
            $checkoutSession,
            $orderFactory,
            $paygateSession,
            $urlHelper,
            $customerUrl,
            $logger,
            $transactionFactory,
            $invoiceService,
            $invoiceSender,
            $paymentMethod,
            $urlBuilder,
            $orderRepository,
            $storeManager,
            $orderSender,
            $date,
            $orderCollectionFactory,
            $_transactionBuilder,
            $objectManager,
            $request,
            $messageManager,
            $resultFactory
        );
    }

    /**
     * Execute on paygate/redirect/success
     *
     * @noinspection PhpUndefinedMethodInspection
     */
    public function execute()
    {
        $pre = 'Payfast Gateway ' . __METHOD__ . ': ';
        $this->_logger->debug($pre . 'start');
        $data = $this->request->getPostValue();

        $this->_order          = $this->_checkoutSession->getLastRealOrder();
        $order                 = $this->_order;
        $resultRedirectFactory = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);

        if (!$this->_order->getId()) {
            $this->setlastOrderDetails();
            $order = $this->_order;
        }

        $cartPath    = 'checkout/cart/';
        $successPath = 'checkout/onepage/success/';

        if (!($this->_order->getId()) || !isset($data['PAY_REQUEST_ID'])) {
            $resultRedirect = $resultRedirectFactory->setPath($cartPath);
        } else {

            $this->pageFactory->create();
            try {
                //Get Payment
                $payment           = $order->getPayment();
                $paymentMethodType = $payment->getAdditionalInformation()
                                     ['raw_details_info']["PAYMENT_METHOD_TYPE"] ?? "0";

                $status                      = $data['TRANSACTION_STATUS'] ?? "";
                $reference                   = $order->getRealOrderId();
                $checksum                    = $data['CHECKSUM'] ?? "";
                $data['PAYMENT_TITLE']       = "PAYGATE_PAYWEB";
                $data["PAYMENT_METHOD_TYPE"] = $paymentMethodType;

                $validateChecksum = $this->responseValidator->isValidRedirect($order, $data);

                try {
                    $this->notify($data);
                } catch (Exception $ex) {
                    $this->_logger->error('Payfast Gateway Redirect: ' . $ex->getMessage());
                }

                if ($this->enableLogging === '1') {
                    $this->_logger->info('Payfast Gateway Redirect: reference: ' . json_encode($reference));
                    $this->_logger->info('Payfast Gateway Redirect: checksum: ' . json_encode($checksum));
                    $this->_logger->info(
                        'Payfast Gateway Redirect: checksum valid [' . ($validateChecksum ? 'yes' : 'no') . ']'
                    );
                }

                if ($this->paidOrderReturn) {
                    // The notification paid this order before the customer came back, so nothing is left to process.
                    // The customer's session is only given the order once the checksum proves Payfast Gateway sent them here.
                    if ($validateChecksum) {
                        $this->_logger->info(
                            'Payfast Gateway Redirect: order ID ' . $order->getId() . ': customer returned to an order already paid.'
                        );
                        $this->adoptOrder($order);
                        $this->loginCustomer($order);
                        $resultRedirect = $resultRedirectFactory->setPath($successPath);
                    } else {
                        $resultRedirect = $resultRedirectFactory->setPath($cartPath);
                    }
                } elseif (!empty($status) && $validateChecksum && $this->processOrder($order, $status, $data)) {
                    $this->loginCustomer($order);
                    $resultRedirect = $resultRedirectFactory->setPath($successPath);
                } elseif ($validateChecksum) {
                    $this->loginCustomer($order);
                    $resultRedirect = $resultRedirectFactory->setPath($cartPath);
                } else {
                    $resultRedirect = $resultRedirectFactory->setPath($cartPath);
                }
            } catch (Exception $e) {
                // Save Transaction Response
                $this->createTransaction($order, $data);
                $this->_logger->error($pre . $e->getMessage());
                $this->messageManager->addExceptionMessage($e, __('We can\'t start Payfast Checkout.'));
                $resultRedirect = $resultRedirectFactory->setPath($cartPath);
            }
        }

        return $resultRedirect;
    }

    /**
     * Securely log in the customer
     *
     * @param $order
     *
     * @return void
     */
    private function loginCustomer($order): void
    {
        $objectManager = ObjectManager::getInstance();

        $customerId = $order->getCustomerId();

        if ($customerId !== null) {
            $customerData = $objectManager->create(Customer::class)
                                          ->load($customerId);

            $this->customerSession->setCustomerAsLoggedIn($customerData);
        }
    }

    /**
     * Process order after redirect from pay page
     *
     * @param OrderInterface $order
     * @param int $status
     * @param array $data
     *
     * @return bool
     * @throws LocalizedException
     */
    public function processOrder(Order $order, int $status, array $data): bool
    {
        $success = false;
        $orderId = $order->getId();

        // Check if order is already being processed
        if ($this->orderLock->isLocked($orderId)) {
            $this->_logger->info(
                "Payfast Gateway Redirect: order ID {$orderId}: already being processed by another instance, waiting."
            );

            // Wait for lock to be released
            if (!$this->orderLock->waitForLockRelease($orderId, 10)) {
                $this->_logger->warning(
                    "Payfast Gateway Redirect: order ID {$orderId}: timed out waiting for the lock to be released."
                );

                return false;
            }

            // Reload order and check if already processed
            $order = $this->orderRepository->get($orderId);
            if ($order->getData('payweb_payment_processed') == 1) {
                $this->_logger->info(
                    "Payfast Gateway Redirect: order ID {$orderId}: already processed (after waiting for the lock), skipped."
                );

                return true;
            }
        }

        // Acquire lock for order processing
        if (!$this->orderLock->acquireLock($orderId)) {
            $this->_logger->info(
                "Payfast Gateway Redirect: order ID {$orderId}: could not get the lock, skipped."
            );

            return false;
        }

        try {
            $canProcessThisOrder = $this->_paymentMethod->getConfigData(
                'ipn_method'
            ) != '0' && $order->getData('payweb_payment_processed') != 1;

            $this->_logger->info(
                'Payfast Gateway Redirect: order ID ' . $order->getId() . ': IPN method ' . $this->_paymentMethod->getConfigData(
                    'ipn_method'
                ) . ', processed flag ' . ($order->getData(
                    'payweb_payment_processed'
                ) ?: '0') . ', can process: ' . ($canProcessThisOrder ? 'yes' : 'no') . '.'
            );

            switch ($status) {
                case 1:
                    // Check if order process by IPN or Redirect
                    if ($canProcessThisOrder) {
                        // Prevent reactivation of cancelled/declined orders
                        if ($order->getState() == Order::STATE_CANCELED) {
                            $this->_logger->info(
                                'Payfast Gateway Redirect: order ID ' . $order->getId() .
                                ': order is cancelled, not reactivated.'
                            );
                            $success = true;
                            break;
                        }
                        $this->_logger->info(
                            'Payfast Gateway Redirect: order ID ' . $order->getId(
                            ) . ': processing the order (setting the flag and updating the status).'
                        );
                        $order->setData('payweb_payment_processed', 1);

                        // Use transaction retry helper for order save
                        $this->transactionRetry->retryOrderSave($order, function ($reloadedOrder) {
                            $reloadedOrder->setData('payweb_payment_processed', 1);
                        });
                        $status = Order::STATE_PROCESSING;
                        $state  = Order::STATE_PROCESSING;
                        if ($this->getConfigData('successful_order_status') != "") {
                            $status = $this->getConfigData('successful_order_status');
                        }

                        if ($this->getConfigData('successful_order_state') != "") {
                            $state = $this->getConfigData('successful_order_state');
                        }

                        // Capture invoice when payment is successful using duplicate prevention
                        $invoice = $this->invoiceDuplicatePrevention->createAndCaptureInvoice($order, 'Redirect');

                        if ($invoice) {
                            // Reload order to get updated data with invoice
                            $order = $this->orderRepository->get($order->getId());

                            // Magento\Sales\Model\Order\Email\Sender\InvoiceSender
                            $send_invoice_email = $this->getConfigData('invoice_email');
                            if ($send_invoice_email != '0') {
                                try {
                                    $this->emailDuplicatePrevention->sendInvoiceEmail(
                                        $invoice,
                                        $order,
                                        $this->invoiceSender,
                                        false,
                                        'Redirect'
                                    );
                                } catch (\Exception $e) {
                                    $this->_logger->error('Payfast Gateway Redirect: invoice email error: ' . $e->getMessage());
                                }
                            }
                        }

                        // Save Transaction Response
                        $this->createTransaction($order, $data);
                        $order->setState($state)->setStatus($status);

                        // Use transaction retry helper for order save
                        $this->transactionRetry->retryOrderSave(
                            $order,
                            function ($reloadedOrder) use ($state, $status) {
                                $reloadedOrder->setState($state)->setStatus($status);
                            }
                        );

                        if ($this->enableLogging === '1') {
                            $this->_logger->info('Payfast Gateway Redirect: order ID ' . $order->getId() . ': saved.');
                        }

                        $order_successful_email = $this->getConfigData('order_email');
                        if ($order_successful_email != '0') {
                            try {
                                $this->emailDuplicatePrevention->sendOrderEmail(
                                    $order,
                                    $this->orderSender,
                                    false,
                                    'Redirect'
                                );
                            } catch (\Exception $e) {
                                $this->_logger->error('Payfast Gateway Redirect: order email error: ' . $e->getMessage());
                            }
                        }
                    } else {
                        $this->_logger->info(
                            'Payfast Gateway Redirect: order ID ' . $order->getId(
                            ) . ': already processed by the notification or flagged, skipped.'
                        );
                    }

                    $success = true;
                    break;
                case 2:
                    // Save Transaction Response
                    $this->messageManager->addNoticeMessage('Transaction has been declined.');
                    $this->_checkoutSession->restoreQuote();
                    if ($canProcessThisOrder) {
                        $order->setData('payweb_payment_processed', 1);

                        // Use transaction retry helper for order save
                        $this->transactionRetry->retryOrderSave($order, function ($reloadedOrder) {
                            $reloadedOrder->setData('payweb_payment_processed', 1);
                        });

                        $this->createTransaction($order, $data);

                        $payment = $order->getPayment();
                        $payment->setTransactionId($data['PAY_REQUEST_ID'] ?? '');
                        $payment->setIsTransactionClosed(1);
                        $payment->setLastTransId($data['PAY_REQUEST_ID'] ?? '');
                        $payment->setAdditionalInformation(
                            \Magento\Sales\Model\Order\Payment\Transaction::RAW_DETAILS,
                            (array)$data
                        );

                        $order->cancel();
                        $history = $order->addCommentToStatusHistory(
                            __(
                                'Payfast Gateway Redirect: Transaction declined. Order cancelled.'
                            )
                        );
                        $history->setIsCustomerNotified(false);
                        $this->orderStatusHistoryRepository->save($history);

                        // Use transaction retry helper for final order save
                        $this->transactionRetry->retryOrderSave($order);

                        if ($this->enableLogging === '1') {
                            $this->_logger->info('Payfast Gateway Redirect: order ID ' . $order->getId() . ': declined.');
                        }
                    }
                    break;
                default:
                    $this->messageManager->addNoticeMessage('Transaction has been cancelled');
                    $this->_checkoutSession->restoreQuote();
                    if ($canProcessThisOrder) {
                        $order->setData('payweb_payment_processed', 1);

                        // Use transaction retry helper for order save
                        $this->transactionRetry->retryOrderSave($order, function ($reloadedOrder) {
                            $reloadedOrder->setData('payweb_payment_processed', 1);
                        });

                        $this->createTransaction($order, $data);

                        $payment = $order->getPayment();
                        $payment->setTransactionId($data['PAY_REQUEST_ID'] ?? '');
                        $payment->setIsTransactionClosed(1);
                        $payment->setLastTransId($data['PAY_REQUEST_ID'] ?? '');
                        $payment->setAdditionalInformation(
                            \Magento\Sales\Model\Order\Payment\Transaction::RAW_DETAILS,
                            (array)$data
                        );

                        $order->cancel();
                        $history = $order->addCommentToStatusHistory(
                            __(
                                'Payfast Gateway Redirect: Transaction cancelled. Order cancelled.'
                            )
                        );
                        $history->setIsCustomerNotified(false);
                        $this->orderStatusHistoryRepository->save($history);

                        // Use transaction retry helper for final order save
                        $this->transactionRetry->retryOrderSave($order);

                        if ($this->enableLogging === '1') {
                            $this->_logger->info('Payfast Gateway Redirect: order ID ' . $order->getId() . ': cancelled.');
                        }
                    }
                    break;
            }
        } catch (\Exception $e) {
            $this->_logger->error(
                "Payfast Gateway Redirect: order ID {$orderId}: error processing the order: " . $e->getMessage(),
                ['exception' => $e]
            );
            throw $e;
        } finally {
            $this->orderLock->releaseLock($orderId);
        }

        return $success;
    }

    /**
     * Notify Payfast Gateway
     *
     * @param array $data
     *
     * @return void
     */
    public function notify(array $data): void
    {
        $order = $this->_order;

        $paygatePaymentType = $order->getPayment()?->getAdditionalInformation('paygate-payment-type') ?? 'CC';
        $credentials        = $this->_paygateconfig->getTerminalCredentials(
            $paygatePaymentType,
            $order->getStoreId()
        );
        $paygateId          = $credentials['terminal_id'] ?? '';
        $encryptionKey      = $credentials['encryption_key'] ?? '';

        $paymentRequest = new PaymentRequest($paygateId, $encryptionKey);
        $response       = $paymentRequest->query(
            $data['PAY_REQUEST_ID'],
            $this->responseValidator->getQueryReference($order)
        );

        $this->uriHandler->setQuery($response);

        $responseArray = $this->uriHandler->getQueryAsArray();

        if (isset($responseArray['VAULT_ID'])) {
            $model = $this->_paymentMethod;
            $model->saveVaultData($order, $responseArray);
        }
    }

    /**
     * Gets order by increment ID
     *
     * @param int $incrementId
     *
     * @return Order
     */
    public function getOrderByIncrementId(int $incrementId): Order
    {
        return $this->orderModel->loadByIncrementId($incrementId);
    }

    /**
     * Sets order data
     *
     * @noinspection PhpUndefinedMethodInspection
     */
    public function setlastOrderDetails(): void
    {
        $orderId = (int)$this->request->getParam('gid');
        $order   = $this->getOrderByIncrementId($orderId);

        if (!$order->getId() || $order->getPayment()?->getMethod() !== 'paygate') {
            $this->_logger->warning('Payfast Gateway Redirect: order #' . $orderId . ': redirect rejected.');
            return;
        }

        // An order still awaiting payment is adopted as before
        if ($order->getState() === Order::STATE_PENDING_PAYMENT) {
            $this->_order = $order;
            $this->adoptOrder($order);
            return;
        }

        // Payfast Gateway's notification and the customer leave Payfast Gateway at about the same time. When the notification is
        // processed first the order is already paid here: accept the return, but leave the session alone until
        // execute() has validated the checksum.
        if ($this->isReturnToPaidOrder($order)) {
            $this->_order          = $order;
            $this->paidOrderReturn = true;
            return;
        }

        $this->_logger->warning('Payfast Gateway Redirect: order #' . $orderId . ': redirect rejected.');
    }

    /**
     * Whether this request is the customer's return for an approved payment that has already paid the order
     *
     * Everything that can be checked before the checksum: the return reports an approved payment, the order is in a
     * paid state, the request id is the one kept on the order, and the order was paid a short while ago.
     *
     * @param Order $order
     *
     * @return bool
     */
    private function isReturnToPaidOrder(Order $order): bool
    {
        $data = (array)$this->request->getPostValue();

        if ((int)($data['TRANSACTION_STATUS'] ?? 0) !== 1
            || !in_array($order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true)
        ) {
            return false;
        }

        $requestId = (string)($data['PAY_REQUEST_ID'] ?? '');
        $recorded  = (string)$order->getPayment()?->getLastTransId();
        if ($requestId === '' || $recorded === '' || !hash_equals($recorded, $requestId)) {
            return false;
        }

        $invoice = $order->getInvoiceCollection()->getFirstItem();
        $paidAt  = $invoice->getId() ? strtotime((string)$invoice->getCreatedAt() . ' UTC') : false;

        return $paidAt !== false && (time() - $paidAt) <= self::PAID_ORDER_RETURN_WINDOW;
    }

    /**
     * Makes the order the checkout session's last order, which the success page shows
     *
     * @param Order $order
     *
     * @return void
     * @noinspection PhpUndefinedMethodInspection
     */
    private function adoptOrder(Order $order): void
    {
        $this->_checkoutSession->setData('last_order_id', $order->getId());
        $this->_checkoutSession->setData('last_success_quote_id', $order->getQuoteId());
        $this->_checkoutSession->setData('last_quote_id', $order->getQuoteId());
        $this->_checkoutSession->setData('last_real_order_id', $order->getIncrementId());
    }

    /**
     * Customer auth url
     *
     * @return string|null
     */
    public function getCustomerBeforeAuthUrl()
    {
        return $this->objectManager->create(
            \Magento\Framework\UrlInterface::class
        )->getUrl('*/*', ['_secure' => true]);
    }

    /**
     * Gets response
     *
     * @return null
     */
    public function getResponse()
    {
        return null;
    }
}
