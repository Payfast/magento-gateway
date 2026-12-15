<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Test\Unit\Helper;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Transaction;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\ResourceModel\Order\Invoice\Collection;
use Magento\Sales\Model\Service\InvoiceService;
use PayGate\PayWeb\Helper\InvoiceDuplicatePrevention;
use PayGate\PayWeb\Test\Unit\BuildsWithStubs;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A paid order gets one invoice, however many requests report the payment
 */
#[AllowMockObjectsWithoutExpectations]
class InvoiceDuplicatePreventionTest extends TestCase
{
    use BuildsWithStubs;

    private const CREATED = 'payweb_invoice_created_153';
    private const LOCK    = 'payweb_invoice_lock_153';

    /**
     * @var array<string, mixed> What the cache holds
     */
    private array $stored = [];

    /**
     * @var InvoiceService&MockObject
     */
    private InvoiceService $invoiceService;

    /**
     * @var InvoiceDuplicatePrevention
     */
    private InvoiceDuplicatePrevention $helper;

    protected function setUp(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn (string $key) => $this->stored[$key] ?? false);
        $cache->method('save')->willReturnCallback(function ($value, string $key) {
            $this->stored[$key] = $value;

            return true;
        });
        $cache->method('remove')->willReturnCallback(function (string $key) {
            unset($this->stored[$key]);

            return true;
        });

        $this->invoiceService = $this->createMock(InvoiceService::class);

        $saved = $this->createStub(Invoice::class);
        $saved->method('getIncrementId')->willReturn('000000063');
        $repository = $this->createStub(InvoiceRepositoryInterface::class);
        $repository->method('get')->willReturn($saved);

        $transaction = $this->createStub(Transaction::class);
        $transaction->method('addObject')->willReturnSelf();

        $this->helper = $this->build(InvoiceDuplicatePrevention::class, [
            'cache'             => $cache,
            'logger'            => $this->recordingLogger(),
            'invoiceService'    => $this->invoiceService,
            'transactionModel'  => $transaction,
            'invoiceRepository' => $repository,
        ]);
    }

    public function testOrderWithoutAnInvoiceGetsOne(): void
    {
        $prepared = $this->createMock(Invoice::class);
        $prepared->expects($this->once())->method('register');
        $prepared->method('getOrder')->willReturn($this->createStub(Order::class));
        $this->invoiceService->expects($this->once())->method('prepareInvoice')->willReturn($prepared);

        $invoice = $this->helper->createAndCaptureInvoice($this->order(), 'unit test');

        $this->assertSame('000000063', $invoice?->getIncrementId());
        $this->assertSame('1', $this->stored[self::CREATED], 'the order is remembered as invoiced');
        $this->assertArrayNotHasKey(self::LOCK, $this->stored, 'the lock is released');
    }

    public function testOrderThatAlreadyHasAnInvoiceIsNotInvoicedAgain(): void
    {
        $this->invoiceService->expects($this->never())->method('prepareInvoice');
        $existing = $this->createStub(Invoice::class);

        $invoice = $this->helper->createAndCaptureInvoice($this->order(existing: $existing));

        $this->assertSame($existing, $invoice);
        $this->assertSame('1', $this->stored[self::CREATED]);
    }

    public function testOrderRememberedAsInvoicedIsNotInvoicedAgain(): void
    {
        $this->stored[self::CREATED] = '1';
        $this->invoiceService->expects($this->never())->method('prepareInvoice');

        // The order object in this request was loaded before the other request saved its invoice
        $this->assertNull($this->helper->createAndCaptureInvoice($this->order()));
    }

    public function testSecondCallForTheSameOrderDoesNotInvoiceAgain(): void
    {
        $prepared = $this->createStub(Invoice::class);
        $prepared->method('getOrder')->willReturn($this->createStub(Order::class));
        $this->invoiceService->expects($this->once())->method('prepareInvoice')->willReturn($prepared);

        $this->helper->createAndCaptureInvoice($this->order(), 'redirect');
        $this->helper->createAndCaptureInvoice($this->order(), 'notification');
    }

    public function testOrderThatCannotBeInvoicedIsLeftAlone(): void
    {
        $this->invoiceService->expects($this->never())->method('prepareInvoice');

        $this->assertNull($this->helper->createAndCaptureInvoice($this->order(canInvoice: false)));
        $this->assertArrayNotHasKey(self::CREATED, $this->stored);
        $this->assertArrayNotHasKey(self::LOCK, $this->stored, 'the lock is released');
    }

    public function testFailureWhileInvoicingReleasesTheLockAndIsReported(): void
    {
        $this->invoiceService->method('prepareInvoice')->willThrowException(new RuntimeException('no stock'));

        try {
            $this->helper->createAndCaptureInvoice($this->order());
            $this->fail('The failure was swallowed');
        } catch (RuntimeException $e) {
            $this->assertSame('no stock', $e->getMessage());
        }

        $this->assertArrayNotHasKey(self::CREATED, $this->stored);
        $this->assertArrayNotHasKey(self::LOCK, $this->stored, 'the lock is released');
    }

    /**
     * @param Invoice|null $existing The invoice the order already has
     * @param bool $canInvoice
     *
     * @return Order
     */
    private function order(?Invoice $existing = null, bool $canInvoice = true): Order
    {
        $invoices = $this->createStub(Collection::class);
        $invoices->method('getSize')->willReturn($existing ? 1 : 0);
        $invoices->method('getFirstItem')->willReturn($existing ?? $this->createStub(DataObject::class));

        $order = $this->createStub(Order::class);
        $order->method('getId')->willReturn('153');
        $order->method('getIncrementId')->willReturn('000000153');
        $order->method('hasInvoices')->willReturn($existing !== null);
        $order->method('canInvoice')->willReturn($canInvoice);
        $order->method('getInvoiceCollection')->willReturn($invoices);

        return $order;
    }
}
