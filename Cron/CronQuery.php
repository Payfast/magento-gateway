<?php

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

namespace PayGate\PayWeb\Cron;

use DateInterval;
use DateTime;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\DB\Transaction;
use Magento\Sales\Api\Data\TransactionSearchResultInterfaceFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use PayGate\PayWeb\Helper\Data as PaygateHelper;
use PayGate\PayWeb\Model\Config as PayGateConfig;
use PayGate\PayWeb\Model\PayGate;
use Psr\Log\LoggerInterface;

class CronQuery
{
    /** An order is asked about once it has been unpaid for this long. */
    private const ASK_AFTER = 'PT60M';
    /** An order older than this is not asked about any more. */
    private const ASK_UNTIL = 'PT24H';

    /**
     * @var TransactionSearchResultInterfaceFactory
     */
    protected TransactionSearchResultInterfaceFactory $transactionSearchResultInterfaceFactory;
    /**
     * @var LoggerInterface
     */
    protected LoggerInterface $_logger;
    /**
     * @var PayGate $_paymentMethod
     */
    protected PayGate $_paymentMethod;
    /**
     * @var CollectionFactory $_orderCollectionFactory
     */
    protected CollectionFactory $_orderCollectionFactory;
    /**
     * @var OrderRepositoryInterface $orderRepository
     */
    protected OrderRepositoryInterface $orderRepository;
    /**
     * @var Area|State
     */
    private State|Area $state;
    /**
     * @var \Magento\Framework\DB\Transaction
     */
    private \Magento\Framework\DB\Transaction $transactionModel;
    /**
     * @var PayGateConfig
     */
    private PayGateConfig $paygateConfig;
    /**
     * @var PaygateHelper
     */
    private PaygateHelper $paygateHelper;

    /**
     * @param PayGate $paymentMethod
     * @param TransactionSearchResultInterfaceFactory $transactionSearchResultInterfaceFactory
     * @param PayGateConfig $paygateConfig
     * @param Transaction $transactionModel
     * @param State $state
     * @param PaygateHelper $paygateHelper
     * @param CollectionFactory $orderCollectionFactory
     * @param OrderRepositoryInterface $orderRepository
     * @param LoggerInterface $logger
     */
    public function __construct(
        PayGate $paymentMethod,
        TransactionSearchResultInterfaceFactory $transactionSearchResultInterfaceFactory,
        PayGateConfig $paygateConfig,
        Transaction $transactionModel,
        State $state,
        PaygateHelper $paygateHelper,
        CollectionFactory $orderCollectionFactory,
        OrderRepositoryInterface $orderRepository,
        LoggerInterface $logger
    ) {
        $pre = 'Payfast Gateway ' . __METHOD__ . ': ';

        $this->_logger = $logger;

        $this->_logger->debug($pre . 'start');

        $this->_paymentMethod                          = $paymentMethod;
        $this->paygateHelper                           = $paygateHelper;
        $this->state                                   = $state;
        $this->transactionModel                        = $transactionModel;
        $this->paygateConfig                           = $paygateConfig;
        $this->transactionSearchResultInterfaceFactory = $transactionSearchResultInterfaceFactory;
        $this->_orderCollectionFactory                 = $orderCollectionFactory;
        $this->orderRepository                         = $orderRepository;
    }

    /**
     * Cron query Controller execution
     *
     * @return void
     * @throws \Exception
     */
    public function execute()
    {
        $this->state->emulateAreaCode(
            Area::AREA_FRONTEND,
            function () {
                // Only this module's orders left unpaid for more than an hour and for less than a day. An older order
                // is never asked about again, so stale orders cannot build up into a longer run every ten minutes.
                $cutoffTime = (new DateTime())->sub(new DateInterval(self::ASK_AFTER))->format('Y-m-d H:i:s');
                $oldestTime = (new DateTime())->sub(new DateInterval(self::ASK_UNTIL))->format('Y-m-d H:i:s');
                $this->_logger->info('Payfast Gateway Cron: cutoff: ' . $cutoffTime . ', oldest: ' . $oldestTime);
                $ocf = $this->_orderCollectionFactory->create();
                $ocf->addAttributeToSelect('entity_id');
                $ocf->addAttributeToFilter('state', ['eq' => 'pending_payment']);
                $ocf->addAttributeToFilter('created_at', ['lt' => $cutoffTime]);
                $ocf->addAttributeToFilter('created_at', ['gteq' => $oldestTime]);
                $ocf->addAttributeToFilter('updated_at', ['lt' => $cutoffTime]);
                $ocf->getSelect()->join(
                    ['payweb_payment' => $ocf->getTable('sales_order_payment')],
                    'payweb_payment.parent_id = main_table.entity_id',
                    []
                )->where('payweb_payment.method = ?', PayGateConfig::METHOD_CODE);
                $orderIds = $ocf->getData();

                $this->_logger->info('Payfast Gateway Cron: pending orders found: ' . json_encode($orderIds));

                foreach ($orderIds as $orderId) {
                    $order_id                = $orderId['entity_id'];
                    $transactionSearchResult = $this->transactionSearchResultInterfaceFactory;
                    $transaction             = $transactionSearchResult->create()->addOrderIdFilter(
                        $order_id
                    )->getFirstItem();

                    $transactionId = $transaction->getData('txn_id');
                    $order         = $this->orderRepository->get($orderId['entity_id']);
                    
                    if ($order->getData('payweb_payment_processed') == 1) {
                        $this->_logger->info(
                            'Payfast Gateway Cron: order ID ' . $order->getId() . 
                            ': payment already processed by the notification, skipped.'
                        );
                        continue;
                    }
                    //Get Payment
                    $payment           = $order->getPayment();
                    $paymentMethodType = $payment
                                             ->getAdditionalInformation(
                                             )['raw_details_info']["PAYMENT_METHOD_TYPE"] ?? "0";
                    $paygatePaymentType = $payment->getAdditionalInformation('paygate-payment-type') ?? 'CC';
                    $PaymentTitle      = $order->getPayment()->getMethodInstance()->getTitle();
                    $transactionData   = $transaction->getData();
                    if (isset($transactionData['additional_information']['raw_details_info'])) {
                        $add_info = $transactionData['additional_information']['raw_details_info'];
                        if (isset($add_info['PAYMENT_TITLE'])) {
                            $PaymentTitle = $add_info['PAYMENT_TITLE'];
                        }
                    }

                    if (!empty($transactionId) && $PaymentTitle === "PAYGATE_PAYWEB") {
                        $this->_logger->info('Payfast Gateway Cron: order ID ' . $orderId['entity_id'] . ': processing.');
                        $orderquery['orderId']        = $order->getRealOrderId();
                        $orderquery['country']        = $order->getBillingAddress()->getCountryId();
                        $orderquery['currency']       = $order->getOrderCurrencyCode();
                        $orderquery['amount']         = $order->getGrandTotal();
                        $orderquery['reference']      = $this->paygateHelper->getQueryReference($order);
                        $orderquery['transaction_id'] = $transactionId;
                        $orderquery['store_id']       = $order->getStoreId();
                        $orderquery['payment_type']   = $paygatePaymentType;

                        $result = explode("&", $this->paygateHelper->getQueryResult($orderquery));

                        $result['PAYMENT_TITLE']       = "PAYGATE_PAYWEB";
                        $result["PAYMENT_METHOD_TYPE"] = $paymentMethodType;
                        // An order here has been unpaid for more than an hour: an error from Payfast Gateway cancels it.
                        $this->paygateHelper->updatePaymentStatus($order, $result, true);
                    }
                }
            }
        );
    }
}
