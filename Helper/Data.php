<?php

/**
 * @noinspection PhpUndefinedNamespaceInspection
 */

/**
 * @noinspection PhpUnused
 */
/**
 * @noinspection PhpPropertyOnlyWrittenInspection
 */

/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Helper;

use Exception;
use Magento\Framework\App\Config\BaseFactory;
use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\DB\Transaction as DBTransaction;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\Data\TransactionSearchResultInterfaceFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\Order\Payment\Transaction\Builder;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Quote\Api\Data\CartInterface;
use Payfast\PayfastCommon\Gateway\Request\PaymentRequest;
use PayGate\PayWeb\Model\Config as PayGateConfig;
use PayGate\PayWeb\Model\ConfigFactory;
use PayGate\PayWeb\Model\ResponseValidator;
use Psr\Log\LoggerInterface;
use GuzzleHttp\Client;
use Magento\Payment\Api\PaymentMethodListInterface;
use Magento\Sales\Api\OrderItemRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Api\Data\OrderStatusHistoryInterfaceFactory;

/**
 * Payfast Gateway Data helper
 */
class Data extends AbstractHelper
{
    /**
     * Payfast Gateway's answer to a query for a payment request it has no transaction for
     */
    private const NO_TRANSACTION = 'NO_TRANS_DATA';

    /**
     * Cache for shouldAskToCreateBillingAgreement()
     *
     * @var bool
     */
    protected static bool $_shouldAskToCreateBillingAgreement = false;

    /**
     * @var \Magento\Payment\Helper\Data
     */
    protected \Magento\Payment\Helper\Data $_paymentData;
    /**
     * @var LoggerInterface
     */
    protected $_logger;
    /**
     * @var Magento\Sales\Model\Order\Payment\Transaction\Builder|Builder $_transactionBuilder
     */
    protected Magento\Sales\Model\Order\Payment\Transaction\Builder|Builder $_transactionBuilder;
    /**
     * @var TransactionSearchResultInterfaceFactory
     */
    protected TransactionSearchResultInterfaceFactory $transactionSearchResultInterfaceFactory;
    /**
     * @var OrderSender
     */
    protected OrderSender $OrderSender;
    /**
     * @var InvoiceService
     */
    protected InvoiceService $_invoiceService;
    /**
     * @var InvoiceSender
     */
    protected InvoiceSender $invoiceSender;
    /**
     * @var DBTransaction
     */
    protected DBTransaction $dbTransaction;
    /**
     * @var array
     */
    private array $methodCodes;
    /**
     * @var BaseFactory|ConfigFactory
     */
    private ConfigFactory|BaseFactory $configFactory;
    /**
     * @var ConfigFactory|PayGateConfig
     */
    private ConfigFactory|PayGateConfig $_paygateconfig;
    /**
     * @var Client
     */
    protected Client $httpClient;
    protected PaymentMethodListInterface $paymentMethodList;
    private OrderRepositoryInterface $orderRepository;
    /**
     * @var OrderItemRepositoryInterface
     */
    private OrderItemRepositoryInterface $orderItemRepository;
    /**
     * @var OrderStatusHistoryRepositoryInterface
     */
    private OrderStatusHistoryRepositoryInterface $orderStatusHistoryRepository;
    /**
     * @var OrderStatusHistoryInterfaceFactory
     */
    private OrderStatusHistoryInterfaceFactory $historyFactory;
    /**
     * @var ResponseValidator
     */
    private ResponseValidator $responseValidator;

    /**
     * @param Context $context
     * @param \Magento\Payment\Helper\Data $paymentData
     * @param BaseFactory $configFactory
     * @param Builder $_transactionBuilder
     * @param PayGateConfig $paygateconfig
     * @param TransactionSearchResultInterfaceFactory $transactionSearchResultInterfaceFactory
     * @param OrderSender $OrderSender
     * @param DBTransaction $dbTransaction
     * @param InvoiceService $invoiceService
     * @param InvoiceSender $invoiceSender
     * @param array $methodCodes
     * @param Client $httpClient
     * @param PaymentMethodListInterface $paymentMethodList
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderItemRepositoryInterface $orderItemRepository
     * @param OrderStatusHistoryRepositoryInterface $orderStatusHistoryRepository
     * @param OrderStatusHistoryInterfaceFactory $historyFactory
     * @param ResponseValidator $responseValidator
     */
    public function __construct(
        Context $context,
        \Magento\Payment\Helper\Data $paymentData,
        BaseFactory $configFactory,
        Builder $_transactionBuilder,
        PayGateConfig $paygateconfig,
        TransactionSearchResultInterfaceFactory $transactionSearchResultInterfaceFactory,
        OrderSender $OrderSender,
        DBTransaction $dbTransaction,
        InvoiceService $invoiceService,
        InvoiceSender $invoiceSender,
        array $methodCodes,
        Client $httpClient,
        PaymentMethodListInterface $paymentMethodList,
        OrderRepositoryInterface $orderRepository,
        OrderItemRepositoryInterface $orderItemRepository,
        OrderStatusHistoryRepositoryInterface $orderStatusHistoryRepository,
        OrderStatusHistoryInterfaceFactory $historyFactory,
        ResponseValidator $responseValidator
    ) {
        $this->_logger = $context->getLogger();

        $pre = 'Payfast Gateway ' . __METHOD__ . ': ';
        $this->_logger->debug($pre . 'start, method codes: ', $methodCodes);

        $this->_paymentData   = $paymentData;
        $this->methodCodes    = $methodCodes;
        $this->configFactory  = $configFactory;
        $this->_paygateconfig = $paygateconfig;

        parent::__construct($context);
        $this->_logger->debug($pre . 'end');
        $this->_transactionBuilder = $_transactionBuilder;

        $this->transactionSearchResultInterfaceFactory = $transactionSearchResultInterfaceFactory;
        $this->OrderSender                             = $OrderSender;
        $this->_invoiceService                         = $invoiceService;
        $this->invoiceSender                           = $invoiceSender;
        $this->dbTransaction                           = $dbTransaction;
        $this->httpClient                              = $httpClient;
        $this->paymentMethodList                       = $paymentMethodList;
        $this->orderRepository                         = $orderRepository;
        $this->orderItemRepository                     = $orderItemRepository;
        $this->orderStatusHistoryRepository            = $orderStatusHistoryRepository;
        $this->historyFactory                          = $historyFactory;
        $this->responseValidator                       = $responseValidator;
    }

    /**
     * Whether customer should be asked to sign billing agreement
     *
     * @return bool
     */
    public function shouldAskToCreateBillingAgreement(): bool
    {
        $pre = 'Payfast Gateway ' . __METHOD__ . ': ';
        $this->_logger->debug($pre . 'start');
        $this->_logger->debug($pre . 'end');

        return self::$_shouldAskToCreateBillingAgreement;
    }

    /**
     * Retrieve available billing agreement methods
     *
     * @param CartInterface $quote
     *
     * @return MethodInterface[]
     */
    public function getBillingAgreementMethods(CartInterface $quote): array
    {
        $pre = 'Payfast Gateway ' . __METHOD__ . ': ';
        $this->_logger->debug($pre . 'start');
        $result           = [];
        $availableMethods = $this->paymentMethodList->getActiveList($quote->getId());

        foreach ($availableMethods as $method) {
            if ($method instanceof MethodInterface) {
                $result[] = $method;
            }
        }
        $this->_logger->debug($pre . 'end, result: ', $result);

        return $result;
    }

    /**
     * Gets config data for field
     *
     * @param string $field
     *
     * @return mixed
     */
    public function getConfigData(string $field): mixed
    {
        return $this->_paygateconfig->getConfig($field);
    }

        /**
     * REFERENCE the order's payment was started with, which a query to Payfast Gateway must repeat
     *
     * @param Order $order
     *
     * @return string
     */
    public function getQueryReference(Order $order): string
    {
        return $this->responseValidator->getQueryReference($order);
    }

/**
 * Fetch Payfast Gateway transaction
 *
 * @param array $orderQuery
 *
 * @return bool|string
 * @noinspection PhpUndefinedMethodInspection
 */
public function getQueryResult(array $orderQuery): bool|string
{
    $store_id    = $orderQuery['store_id'] ?? "";
    $paymentType = $orderQuery['payment_type'] ?? 'CC';

    $credentials   = $this->_paygateconfig->getTerminalCredentials($paymentType, $store_id);
    $paygate_id    = $credentials['terminal_id'];
    $encryptionKey = $credentials['encryption_key'];

    $this->_logger->info(
        'Payfast Gateway Query: terminal routing: payment type [' . $paymentType . '] -> terminal ID [' . $paygate_id . ']'
    );

    $reference      = $orderQuery['reference'];
    $transaction_id = $orderQuery['transaction_id'];

    $data = [
        'PAYGATE_ID'     => $paygate_id,
        'PAY_REQUEST_ID' => "$transaction_id",
        'REFERENCE'      => "$reference",
    ];

    // CHECKSUM must be calculated over the fields in order, then the key appended.
    $data['CHECKSUM'] = hash('md5', implode('', $data) . $encryptionKey);

    $enableLogging = $this->_paygateconfig->getEnableLogging();

    // Direct Guzzle POST — no vendor PaymentRequest, no $_SERVER['HTTP_HOST'] dependency.
    // (The vendor library reads $_SERVER['HTTP_HOST'] for a Referer header, which
    //  does not exist in CLI/cron and previously caused the cron to crash.)
    $response = $this->httpClient->post(
        'https://secure.paygate.co.za/payweb3/query.trans',
        [
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            'body'    => http_build_query($data),
        ]
    );

    // Extract the body — this is the URL-encoded string like
    $responseBody = $response->getBody()->getContents();

    if ($enableLogging) {
        // Parse response parameters (URL-encoded format)
        parse_str($responseBody, $parsedResponse);
        $status     = $parsedResponse['TRANSACTION_STATUS'] ?? 'unknown';
        $resultCode = $parsedResponse['RESULT_CODE'] ?? 'unknown';

        $this->_logger->info(
            sprintf('Payfast Gateway Query: result: TRANSACTION_STATUS [%s], RESULT_CODE [%s]', $status, $resultCode)
        );
    }

    return $responseBody;
}

    /**
     * Update order payment status
     *
     * @param Order $order
     * @param array $resp
     * @param bool $cancelOnError Cancel the order when Payfast Gateway answers the query with an error (the cron, which only
     *                            asks about orders left unpaid for more than an hour)
     *
     * @return bool
     * @throws Exception
     */
    public function updatePaymentStatus(Order $order, array $resp, bool $cancelOnError = false): bool
    {
        $response = false;

        if (!empty($resp)) {
            $paymentData = [];
            foreach ($resp as $key => $param) {
                if (is_string($key)) {
                    // Already-parsed associative array (admin Fetch path via ResponseValidator::parseQueryResponse())
                    $paymentData[$key] = $param;
                    continue;
                }

                // Raw "KEY=VALUE" segment (cron path)
                $pr = explode('=', (string)$param, 2);
                if (isset($pr[1])) {
                    // Decode so the CHECKSUM is calculated over the values Payfast Gateway signed
                    $paymentData[$pr[0]] = urldecode($pr[1]);
                } else {
                    $this->_logger->error("Payfast Gateway Query: empty response " . json_encode($param));
                }
            }

            $status    = isset($paymentData['TRANSACTION_STATUS']) ? (int)$paymentData['TRANSACTION_STATUS'] : null;
            $isDecline = ($status === 2);

            if ($order->getData('payweb_payment_processed') == 1 && !$isDecline) {
                $this->_logger->info(
                    'Payfast Gateway Query (Cron): order ID ' . $order->getId() .
                    ': payment already processed by the notification or the redirect, skipped.'
                );
                return true; // Return true to prevent further processing
            }

            // Payfast Gateway could not answer the query (a wrong key or reference gives DATA_CHK, for example). That says
            // nothing about the payment, so "Fetch" in the admin leaves the order as it is. The cron asks only about
            // orders left unpaid for more than an hour: it cancels the order rather than ask again on every run, and
            // says why on the order. NO_TRANS_DATA is a customer who never paid, and always cancels (below).
            if (isset($paymentData['ERROR']) && $paymentData['ERROR'] !== self::NO_TRANSACTION) {
                if (!$cancelOnError) {
                    $this->_logger->error(
                        'Payfast Gateway Query: order ID ' . $order->getId() . ': the gateway answered with error '
                        . $paymentData['ERROR'] . ', order not updated.'
                    );

                    return false;
                }

                $this->_logger->error(
                    'Payfast Gateway Query (Cron): order ID ' . $order->getId() . ': the gateway answered with error '
                    . $paymentData['ERROR'] . ', order cancelled.'
                );

                $order->setStatus(Order::STATE_CANCELED);
                $order->setState(Order::STATE_CANCELED);
                $order->getPayment()->setIsTransactionClosed(1);
                $history = $order->addCommentToStatusHistory(
                    __(
                        'Payfast Gateway Query (Cron): The gateway answered the payment query with error %1 for an order unpaid '
                        . 'for more than an hour. Order cancelled.',
                        $paymentData['ERROR']
                    )
                );
                $history->setIsCustomerNotified(false);

                try {
                    $this->orderStatusHistoryRepository->save($history);
                    $this->orderRepository->save($order);
                } catch (LocalizedException $e) {
                    $this->_logger->error('Payfast Gateway Query: order save error: ' . $e->getMessage());
                }

                return false;
            }

            if (isset($paymentData['ERROR'])) {
                $status = Order::STATE_CANCELED;
                $order->setStatus($status);
                $order->setState($status);

                $payment = $order->getPayment();
                $payment->setTransactionId($paymentData['PAY_REQUEST_ID'] ?? '');
                $payment->setIsTransactionClosed(1);
                $payment->setLastTransId($paymentData['PAY_REQUEST_ID'] ?? '');
                $payment->setAdditionalInformation(Transaction::RAW_DETAILS, (array)$paymentData);

                $this->orderRepository->save($order);

                return false;
            }

            if (!$this->responseValidator->isValidResponse($order, $paymentData)) {
                $this->_logger->error(
                    'Payfast Gateway Query (Cron): order ID ' . $order->getId() . ': response failed validation, order not updated.'
                );

                return false;
            }

            // Decline-first: Check for declined status (2) before processing success
            if (isset($paymentData['TRANSACTION_STATUS']) && $paymentData['TRANSACTION_STATUS'] == 2) {
                $status = Order::STATE_CANCELED;
                $order->setStatus($status);
                $order->setState($status);

                $payment = $order->getPayment();
                $payment->setTransactionId($paymentData['PAY_REQUEST_ID'] ?? '');
                $payment->setIsTransactionClosed(1);
                $payment->setLastTransId($paymentData['PAY_REQUEST_ID'] ?? '');
                $payment->setAdditionalInformation(Transaction::RAW_DETAILS, (array)$paymentData);

                $history = $order->addCommentToStatusHistory(
                    __(
                        'Payfast Gateway Query (Cron): Transaction declined (Status 2). Order cancelled. Pay_Request_Id: %1',
                        $paymentData['PAY_REQUEST_ID'] ?? 'unknown'
                    )
                );
                $history->setIsCustomerNotified(false);

                try {
                    $this->orderStatusHistoryRepository->save($history);
                    $this->orderRepository->save($order);
                } catch (LocalizedException $e) {
                    $this->_logger->error('Payfast Gateway Query: order save error: ' . $e->getMessage());
                }

                $this->createTransaction($order, $paymentData);
            } elseif (isset($paymentData['TRANSACTION_STATUS']) && $paymentData['TRANSACTION_STATUS'] == 1) {
                // Prevent reactivation and invoicing of cancelled orders
                if ($order->getState() === Order::STATE_CANCELED) {
                    $this->_logger->info(
                        'Payfast Gateway Query (Cron): order #' . $order->getIncrementId() .
                        ': order is cancelled, not reactivated. PAY_REQUEST_ID: ' . ($paymentData['PAY_REQUEST_ID'] ?? 'unknown')
                    );
                    return false;
                }

                try {
                    $status = Order::STATE_PROCESSING;

                    if ($order->getInvoiceCollection()->count() <= 0) {
                        $this->generateInvoice($order);
                    }

                    $order->setStatus($status);
                    $order->setState($status);
                    $order->setData('payweb_payment_processed', 1);
                    $this->orderRepository->save($order);

                    $response = true;
                } catch (Exception $ex) {
                    $this->_logger->error('Payfast Gateway Query: ' . $ex->getMessage());
                }
            } else {
                $this->_logger->info(
                    'Payfast Gateway Query (Cron): transaction status other than 1 or 2 (status '
                    . ($paymentData['TRANSACTION_STATUS'] ?? 'unknown')
                    . ') for PAY_REQUEST_ID: '
                    . ($paymentData['PAY_REQUEST_ID'] ?? 'unknown')
                );

                $status = Order::STATE_CANCELED;
                $order->setStatus($status);
                $order->setState($status);

                $payment = $order->getPayment();
                $payment->setTransactionId($paymentData['PAY_REQUEST_ID'] ?? '');
                $payment->setIsTransactionClosed(1);
                $payment->setLastTransId($paymentData['PAY_REQUEST_ID'] ?? '');
                $payment->setAdditionalInformation(Transaction::RAW_DETAILS, (array)$paymentData);

                $history = $order->addCommentToStatusHistory(
                    __(
                        'Payfast Gateway Query (Cron): Transaction not approved (Status: %1). Order cancelled. Pay_Request_Id: %2',
                        $paymentData['TRANSACTION_STATUS'] ?? 'unknown',
                        $paymentData['PAY_REQUEST_ID'] ?? 'unknown'
                    )
                );
                $history->setIsCustomerNotified(false);

                try {
                    $this->orderStatusHistoryRepository->save($history);
                    $this->orderRepository->save($order);
                } catch (LocalizedException $e) {
                    $this->_logger->error('Payfast Gateway Query: order save error: ' . $e->getMessage());
                }

                $this->createTransaction($order, $paymentData);
            }
        }

        return $response;
    }

    /**
     * Restores the order
     *
     * @param Order $order
     *
     * @return void
     * @throws Exception
     */
    public function restoreOrder(Order $order): void
    {
        $orderItems = $order->getAllItems();
        foreach ($orderItems as $item) {
            $item->setData("qty_canceled", 0);
            $this->orderItemRepository->save($item);
        }
    }

    /**
     * Generates the invoice
     *
     * @param Order $order
     *
     * @return void
     * @throws LocalizedException
     */
    public function generateInvoice(Order $order): void
    {
        $this->_sendOrderEmail($order);

        // Capture invoice when payment is successful
        $this->_createAndCaptureInvoice($order);
    }

    private function _sendOrderEmail(Order $order): void
    {
        $order_successful_email = $this->getConfigData('order_email');

        if ($order_successful_email != '0') {
            $this->OrderSender->send($order);
            // Add status history comment
            $history = $order->addCommentToStatusHistory(
                __('Notified customer about order #%1.', $order->getId())
            );
            $history->setIsCustomerNotified(true);

            try {
                // Save the status history
                $this->orderStatusHistoryRepository->save($history);

                // Save the order
                $this->orderRepository->save($order);
            } catch (LocalizedException $e) {
                // Handle any exceptions during the save process
                $this->_logger->error('Payfast Gateway Query: order save error: ' . $e->getMessage());
            }
        }
    }

    private function _createAndCaptureInvoice(Order $order): void
    {
        $invoice = $this->_invoiceService->prepareInvoice($order);
        $invoice->setRequestedCaptureCase(Invoice::CAPTURE_ONLINE);
        $invoice->register();

        // Save the invoice to the order
        $transaction = $this->dbTransaction
            ->addObject($invoice)
            ->addObject($invoice->getOrder());

        $transaction->save();

        // Magento\Sales\Model\Order\Email\Sender\InvoiceSender
        $send_invoice_email = $this->getConfigData('invoice_email');
        if ($send_invoice_email != '0') {
            $this->invoiceSender->send($invoice);
            // Create a status history comment
            $history = $this->historyFactory->create()
                                            ->setStatus($order->getStatus())
                                            ->setEntityName('order')
                                            ->setComment(__('Notified customer about invoice #%1.', $invoice->getId()))
                                            ->setIsCustomerNotified(true);

            // Add the history to the order
            $order->addStatusHistory($history);

            // Save the order using the repository
            $this->orderRepository->save($order);
        }
    }

    /**
     * Creates the transaction
     *
     * @param Order|null $order
     * @param array $paymentData
     *
     * @return string
     */
    public function createTransaction(?Order $order = null, array $paymentData = []): string
    {
        $response = '';
        try {
            // Get payment object from order object
            $payment = $order->getPayment();
            $payment->setLastTransId($paymentData['PAY_REQUEST_ID'])
                    ->setTransactionId($paymentData['PAY_REQUEST_ID'])
                    ->setAdditionalInformation(Transaction::RAW_DETAILS, (array)$paymentData);
            $formattedPrice = $order->getBaseCurrency()->formatTxt(
                $order->getGrandTotal()
            );

            $message = __('The authorized amount is %1.', $formattedPrice);
            // Get the object of builder class
            $trans       = $this->_transactionBuilder;
            $transaction = $trans->setPayment($payment)
                                 ->setOrder($order)
                                 ->setTransactionId($paymentData['PAY_REQUEST_ID'])
                                 ->setAdditionalInformation(
                                     [Transaction::RAW_DETAILS => $paymentData]
                                 )
                                 ->setFailSafe(true)
                // Build method creates the transaction and returns the object
                                 ->build(Transaction::TYPE_CAPTURE);

            $payment->addTransactionCommentsToOrder(
                $transaction,
                $message
            );
            $payment->setParentTransactionId(null);
            $this->orderRepository->save($order);

            $response = $transaction->getTransactionId();
        } catch (Exception $e) {
            $this->_logger->error('Payfast Gateway Query: ' . $e->getMessage());
        }

        return $response;
    }
}
