<?php

/*
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Helper;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Order\Invoice;
use Psr\Log\LoggerInterface;

class EmailDuplicatePrevention
{
    private const EMAIL_CACHE_PREFIX = 'payweb_email_sent_';
    private const EMAIL_CACHE_TTL = 7200; // 2 hours
    private const EMAIL_TYPE_ORDER = 'order';
    private const EMAIL_TYPE_INVOICE = 'invoice';

    private CacheInterface $cache;
    private LoggerInterface $logger;
    private OrderRepositoryInterface $orderRepository;
    private TransactionRetry $transactionRetry;
    private OrderStatusHistoryRepositoryInterface $orderStatusHistoryRepository;

    public function __construct(
        CacheInterface $cache,
        LoggerInterface $logger,
        OrderRepositoryInterface $orderRepository,
        TransactionRetry $transactionRetry,
        OrderStatusHistoryRepositoryInterface $orderStatusHistoryRepository
    ) {
        $this->cache = $cache;
        $this->logger = $logger;
        $this->orderRepository = $orderRepository;
        $this->transactionRetry = $transactionRetry;
        $this->orderStatusHistoryRepository = $orderStatusHistoryRepository;
    }

    /**
     * Send order email with duplicate prevention
     *
     * @param Order $order
     * @param OrderSender $orderSender
     * @param bool $forceSend
     * @param string $source
     *
     * @return bool True if email was sent, false if already sent or skipped
     * @throws LocalizedException
     */
    public function sendOrderEmail(
        Order $order,
        OrderSender $orderSender,
        bool $forceSend = false,
        string $source = 'unknown'
    ): bool {
        $orderId = $order->getId();
        $orderIncrementId = $order->getIncrementId();

        // Check if email already sent via multiple mechanisms
        if (!$forceSend && $this->isOrderEmailAlreadySent($order)) {
            $this->logger->info(
                "Payfast Gateway Email: order email already sent for order #{$orderIncrementId} (ID {$orderId}), skipping from {$source}"
            );
            return false;
        }

        // Acquire email lock
        if (!$this->acquireEmailLock($orderId, self::EMAIL_TYPE_ORDER)) {
            $this->logger->info(
                "Payfast Gateway Email: order email is being sent by another process for order #{$orderIncrementId} (ID {$orderId}), skipping from {$source}"
            );
            return false;
        }

        try {
            // Double-check after acquiring lock
            if (!$forceSend && $this->isOrderEmailAlreadySent($order)) {
                $this->logger->info(
                    "Payfast Gateway Email: order email already sent (after lock) for order #{$orderIncrementId} (ID {$orderId}), skipping from {$source}"
                );
                return false;
            }

            // Send the email
            $orderSender->send($order);

            // Mark as sent
            $this->markOrderEmailAsSent($order, $source);

            $this->logger->info(
                "Payfast Gateway Email: order email successfully sent for order #{$orderIncrementId} (ID {$orderId}) from {$source}"
            );

            return true;
        } catch (\Throwable $e) {
            $this->logger->error(
                "Payfast Gateway Email: failed to send order email for order #{$orderIncrementId} (ID {$orderId}) from {$source}: {$e->getMessage()}"
            );
            throw $e;
        } finally {
            $this->releaseEmailLock($orderId, self::EMAIL_TYPE_ORDER);
        }
    }

    /**
     * Send invoice email with duplicate prevention
     *
     * @param Invoice $invoice
     * @param Order $order
     * @param InvoiceSender $invoiceSender
     * @param bool $forceSend
     * @param string $source
     *
     * @return bool True if email was sent, false if already sent or skipped
     * @throws LocalizedException
     */
    public function sendInvoiceEmail(
        Invoice $invoice,
        Order $order,
        InvoiceSender $invoiceSender,
        bool $forceSend = false,
        string $source = 'unknown'
    ): bool {
        $orderId = $order->getId();
        $orderIncrementId = $order->getIncrementId();
        $invoiceId = $invoice->getId();
        $invoiceIncrementId = $invoice->getIncrementId();

        // Check if invoice email already sent
        if (!$forceSend && $this->isInvoiceEmailAlreadySent($invoice, $order)) {
            $this->logger->info(
                "Payfast Gateway Email: invoice email already sent for invoice #{$invoiceIncrementId} (order #{$orderIncrementId}), skipping from {$source}"
            );
            return false;
        }

        // Acquire email lock for invoice
        $lockKey = $orderId . '_' . $invoiceId;
        if (!$this->acquireEmailLock($lockKey, self::EMAIL_TYPE_INVOICE)) {
            $this->logger->info(
                "Payfast Gateway Email: invoice email is being sent by another process for invoice #{$invoiceIncrementId} (order #{$orderIncrementId}), skipping from {$source}"
            );
            return false;
        }

        try {
            // Double-check after acquiring lock
            if (!$forceSend && $this->isInvoiceEmailAlreadySent($invoice, $order)) {
                $this->logger->info(
                    "Payfast Gateway Email: invoice email already sent (after lock) for invoice #{$invoiceIncrementId} (order #{$orderIncrementId}), skipping from {$source}"
                );
                return false;
            }

            // Verify invoice has payment information
            if (!$invoice->getOrder() || !$invoice->getOrder()->getPayment()) {
                $this->logger->warning(
                    "Payfast Gateway Email: invoice #{$invoiceIncrementId} (order #{$orderIncrementId}) does not have payment information, cannot send email from {$source}"
                );
                return false;
            }

            // Send the email
            $invoiceSender->send($invoice);

            // Mark as sent
            $this->markInvoiceEmailAsSent($invoice, $order, $source);

            $this->logger->info(
                "Payfast Gateway Email: invoice email successfully sent for invoice #{$invoiceIncrementId} (order #{$orderIncrementId}) from {$source}"
            );

            return true;
        } catch (\Throwable $e) {
            $this->logger->error(
                "Payfast Gateway Email: failed to send invoice email for invoice #{$invoiceIncrementId} (order #{$orderIncrementId}) from {$source}: {$e->getMessage()}"
            );
            throw $e;
        } finally {
            $this->releaseEmailLock($lockKey, self::EMAIL_TYPE_INVOICE);
        }
    }

    /**
     * Check if order email has already been sent
     *
     * @param Order $order
     *
     * @return bool
     */
    private function isOrderEmailAlreadySent(Order $order): bool
    {
        $orderId = $order->getId();

        // Check cache first
        $cacheKey = self::EMAIL_CACHE_PREFIX . self::EMAIL_TYPE_ORDER . '_' . $orderId;
        if ($this->cache->load($cacheKey)) {
            return true;
        }

        // Check custom flag
        if ($order->getData('payweb_order_email_sent') == 1) {
            // Update cache for consistency
            $this->cache->save('1', $cacheKey, [], self::EMAIL_CACHE_TTL);
            return true;
        }

        // Check Magento's built-in flag
        if ($order->getEmailSent()) {
            // Update cache for consistency
            $this->cache->save('1', $cacheKey, [], self::EMAIL_CACHE_TTL);
            return true;
        }

        return false;
    }

    /**
     * Check if invoice email has already been sent
     *
     * @param Invoice $invoice
     * @param Order $order
     *
     * @return bool
     */
    private function isInvoiceEmailAlreadySent(Invoice $invoice, Order $order): bool
    {
        $orderId = $order->getId();
        $invoiceId = $invoice->getId();

        // Check cache first
        $cacheKey = self::EMAIL_CACHE_PREFIX . self::EMAIL_TYPE_INVOICE . '_' . $orderId . '_' . $invoiceId;
        if ($this->cache->load($cacheKey)) {
            return true;
        }

        // Check custom flag on order
        $sentInvoices = $order->getData('payweb_invoice_emails_sent') ?: '';
        if ($sentInvoices && in_array($invoiceId, explode(',', $sentInvoices))) {
            // Update cache for consistency
            $this->cache->save('1', $cacheKey, [], self::EMAIL_CACHE_TTL);
            return true;
        }

        // Check if invoice email was sent
        if ($invoice->getEmailSent()) {
            // Update cache for consistency
            $this->cache->save('1', $cacheKey, [], self::EMAIL_CACHE_TTL);
            return true;
        }

        return false;
    }

    /**
     * Mark order email as sent
     *
     * @param Order $order
     * @param string $source
     *
     * @return void
     * @throws LocalizedException
     */
    private function markOrderEmailAsSent(Order $order, string $source): void
    {
        $orderId = $order->getId();
        $cacheKey = self::EMAIL_CACHE_PREFIX . self::EMAIL_TYPE_ORDER . '_' . $orderId;

        // Set cache
        $this->cache->save('1', $cacheKey, [], self::EMAIL_CACHE_TTL);

        // Set custom flag and add history
        $order->setData('payweb_order_email_sent', 1);
        $history = $order->addCommentToStatusHistory(
            __('Payfast Gateway %1: Order email sent to customer.', $source)
        );
        $history->setIsCustomerNotified(true);

        try {
            // Save the status history
            $this->orderStatusHistoryRepository->save($history);

            // Save the order with retry logic
            $this->transactionRetry->retryOrderSave($order, function ($reloadedOrder) {
                $reloadedOrder->setData('payweb_order_email_sent', 1);
            });
        } catch (LocalizedException $e) {
            $this->logger->error('Payfast Gateway Email: failed to mark order email as sent: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Mark invoice email as sent
     *
     * @param Invoice $invoice
     * @param Order $order
     * @param string $source
     *
     * @return void
     * @throws LocalizedException
     */
    private function markInvoiceEmailAsSent(Invoice $invoice, Order $order, string $source): void
    {
        $orderId = $order->getId();
        $invoiceId = $invoice->getId();
        $cacheKey = self::EMAIL_CACHE_PREFIX . self::EMAIL_TYPE_INVOICE . '_' . $orderId . '_' . $invoiceId;

        // Set cache
        $this->cache->save('1', $cacheKey, [], self::EMAIL_CACHE_TTL);

        // Track invoice emails sent
        $sentInvoices = $order->getData('payweb_invoice_emails_sent') ?: '';
        $sentInvoicesArray = $sentInvoices ? explode(',', $sentInvoices) : [];
        if (!in_array($invoiceId, $sentInvoicesArray)) {
            $sentInvoicesArray[] = $invoiceId;
            $order->setData('payweb_invoice_emails_sent', implode(',', $sentInvoicesArray));
        }

        // Add history
        $history = $order->addCommentToStatusHistory(
            __('Payfast Gateway %2: Invoice #%1 email sent to customer.', $invoice->getIncrementId(), $source)
        );
        $history->setIsCustomerNotified(true);

        try {
            // Save the status history
            $this->orderStatusHistoryRepository->save($history);

            // Save the order with retry logic
            $this->transactionRetry->retryOrderSave($order, function ($reloadedOrder) use ($sentInvoicesArray) {
                $reloadedOrder->setData('payweb_invoice_emails_sent', implode(',', $sentInvoicesArray));
            });
        } catch (LocalizedException $e) {
            $this->logger->error('Payfast Gateway Email: failed to mark invoice email as sent: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Acquire email lock
     *
     * @param string $identifier
     * @param string $type
     *
     * @return bool
     */
    private function acquireEmailLock(string $identifier, string $type): bool
    {
        $lockKey = 'payweb_email_lock_' . $type . '_' . $identifier;

        // Try to set lock, return false if already exists
        if ($this->cache->load($lockKey)) {
            return false;
        }

        return $this->cache->save('1', $lockKey, [], 60); // 60 seconds lock
    }

    /**
     * Release email lock
     *
     * @param string $identifier
     * @param string $type
     *
     * @return void
     */
    private function releaseEmailLock(string $identifier, string $type): void
    {
        $lockKey = 'payweb_email_lock_' . $type . '_' . $identifier;
        $this->cache->remove($lockKey);
    }
}

