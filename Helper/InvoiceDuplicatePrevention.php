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
use Magento\Framework\DB\Transaction;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Service\InvoiceService;
use Psr\Log\LoggerInterface;

class InvoiceDuplicatePrevention
{
    private const INVOICE_CACHE_PREFIX = 'payweb_invoice_created_';
    private const INVOICE_CACHE_TTL = 7200; // 2 hours
    private const INVOICE_LOCK_PREFIX = 'payweb_invoice_lock_';
    private const INVOICE_LOCK_TIMEOUT = 60; // 60 seconds

    private CacheInterface $cache;
    private LoggerInterface $logger;
    private InvoiceService $invoiceService;
    private Transaction $transactionModel;
    private InvoiceRepositoryInterface $invoiceRepository;

    public function __construct(
        CacheInterface $cache,
        LoggerInterface $logger,
        InvoiceService $invoiceService,
        Transaction $transactionModel,
        InvoiceRepositoryInterface $invoiceRepository
    ) {
        $this->cache = $cache;
        $this->logger = $logger;
        $this->invoiceService = $invoiceService;
        $this->transactionModel = $transactionModel;
        $this->invoiceRepository = $invoiceRepository;
    }

    /**
     * Create and capture invoice with duplicate prevention
     *
     * @param Order $order
     * @param string $source
     *
     * @return Invoice|null
     * @throws LocalizedException
     */
    public function createAndCaptureInvoice(Order $order, string $source = 'unknown'): ?Invoice
    {
        $orderId = $order->getId();
        $orderIncrementId = $order->getIncrementId();

        // Check if invoice already created
        if ($this->hasInvoice($order)) {
            $this->logger->info(
                "Payfast Gateway Invoice: invoice already exists for order #{$orderIncrementId} (ID {$orderId}), skipping creation from {$source}"
            );
            return $this->getExistingInvoice($order);
        }

        // Acquire invoice creation lock
        if (!$this->acquireInvoiceLock($orderId)) {
            $this->logger->info(
                "Payfast Gateway Invoice: invoice is being created by another process for order #{$orderIncrementId} (ID {$orderId}), waiting from {$source}"
            );

            // Wait for lock release
            if (!$this->waitForInvoiceLockRelease($orderId)) {
                $this->logger->warning(
                    "Payfast Gateway Invoice: timeout waiting for invoice creation lock for order #{$orderIncrementId} (ID {$orderId})"
                );
                return $this->getExistingInvoice($order);
            }

            // Check again if invoice was created by other process
            if ($this->hasInvoice($order)) {
                $this->logger->info(
                    "Payfast Gateway Invoice: invoice was created by another process for order #{$orderIncrementId} (ID {$orderId})"
                );
                return $this->getExistingInvoice($order);
            }
        }

        try {
            // Double-check after acquiring lock
            if ($this->hasInvoice($order)) {
                $this->logger->info(
                    "Payfast Gateway Invoice: invoice already exists (after lock) for order #{$orderIncrementId} (ID {$orderId}), skipping creation from {$source}"
                );
                return $this->getExistingInvoice($order);
            }

            // Check if order can be invoiced
            if (!$order->canInvoice()) {
                $this->logger->warning(
                    "Payfast Gateway Invoice: order #{$orderIncrementId} (ID {$orderId}) cannot be invoiced from {$source}"
                );
                return null;
            }

            // Create invoice
            $invoice = $this->invoiceService->prepareInvoice($order);
            $invoice->setRequestedCaptureCase(Invoice::CAPTURE_ONLINE);
            $invoice->register();

            // Save the invoice to the order
            $transaction = $this->transactionModel
                ->addObject($invoice)
                ->addObject($invoice->getOrder());

            $transaction->save();

            // Reload the invoice to get full data with all relationships (payment info, etc.)
            $invoiceId = $invoice->getId();
            $invoice = $this->invoiceRepository->get($invoiceId);

            // Mark invoice as created
            $this->markInvoiceAsCreated($order);

            $this->logger->info(
                "Payfast Gateway Invoice: invoice #{$invoice->getIncrementId()} successfully created for order #{$orderIncrementId} (ID {$orderId}) from {$source}"
            );

            return $invoice;
        } catch (\Throwable $e) {
            $this->logger->error(
                "Payfast Gateway Invoice: failed to create invoice for order #{$orderIncrementId} (ID {$orderId}) from {$source}: {$e->getMessage()}"
            );
            throw $e;
        } finally {
            $this->releaseInvoiceLock($orderId);
        }
    }

    /**
     * Check if order has invoice
     *
     * @param Order $order
     *
     * @return bool
     */
    private function hasInvoice(Order $order): bool
    {
        $orderId = $order->getId();

        // Check cache first
        $cacheKey = self::INVOICE_CACHE_PREFIX . $orderId;
        if ($this->cache->load($cacheKey)) {
            return true;
        }

        // Check if order has invoices
        if ($order->hasInvoices()) {
            // Update cache for consistency
            $this->cache->save('1', $cacheKey, [], self::INVOICE_CACHE_TTL);
            return true;
        }

        return false;
    }

    /**
     * Get existing invoice for order
     *
     * @param Order $order
     *
     * @return Invoice|null
     */
    private function getExistingInvoice(Order $order): ?Invoice
    {
        $invoiceCollection = $order->getInvoiceCollection();
        if ($invoiceCollection->getSize() > 0) {
            $firstItem = $invoiceCollection->getFirstItem();
            if ($firstItem instanceof Invoice) {
                return $firstItem;
            }
        }

        return null;
    }

    /**
     * Mark invoice as created
     *
     * @param Order $order
     *
     * @return void
     */
    private function markInvoiceAsCreated(Order $order): void
    {
        $orderId = $order->getId();
        $cacheKey = self::INVOICE_CACHE_PREFIX . $orderId;

        // Set cache
        $this->cache->save('1', $cacheKey, [], self::INVOICE_CACHE_TTL);
    }

    /**
     * Acquire invoice creation lock
     *
     * @param int $orderId
     *
     * @return bool
     */
    private function acquireInvoiceLock(int $orderId): bool
    {
        $lockKey = self::INVOICE_LOCK_PREFIX . $orderId;

        // Try to set lock, return false if already exists
        if ($this->cache->load($lockKey)) {
            return false;
        }

        return $this->cache->save('1', $lockKey, [], self::INVOICE_LOCK_TIMEOUT);
    }

    /**
     * Release invoice creation lock
     *
     * @param int $orderId
     *
     * @return void
     */
    private function releaseInvoiceLock(int $orderId): void
    {
        $lockKey = self::INVOICE_LOCK_PREFIX . $orderId;
        $this->cache->remove($lockKey);
    }

    /**
     * Wait for invoice lock to be released
     *
     * @param int $orderId
     * @param int $maxWaitTime
     *
     * @return bool
     */
    private function waitForInvoiceLockRelease(int $orderId, int $maxWaitTime = 10): bool
    {
        $lockKey = self::INVOICE_LOCK_PREFIX . $orderId;
        $startTime = time();

        while ($this->cache->load($lockKey)) {
            if (time() - $startTime >= $maxWaitTime) {
                return false;
            }
            usleep(100000); // Wait 100ms
        }

        return true;
    }
}


