<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Test\Unit\Controller\Redirect;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\ResourceModel\Order\Invoice\Collection;
use PayGate\PayWeb\Controller\Redirect\Success;
use PayGate\PayWeb\Test\Unit\BuildsWithStubs;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Which order a customer's return is allowed to pick up when the session no longer knows the order (the return is a
 * post from another site): one still awaiting payment, or one this very payment paid a short while ago.
 */
#[AllowMockObjectsWithoutExpectations]
class SuccessTest extends TestCase
{
    use BuildsWithStubs;

    private const REQUEST = 'B2D4F1B7-A075-8B64-B4D9-68F57DD919A7';

    /**
     * @var CheckoutSession&MockObject
     */
    private CheckoutSession $checkoutSession;

    protected function setUp(): void
    {
        $this->checkoutSession = $this->createMock(CheckoutSession::class);
    }

    public function testOrderAwaitingPaymentIsGivenToTheSession(): void
    {
        // setData is one of the session's magic methods
        $this->checkoutSession->expects($this->exactly(4))->method('__call')->with('setData');

        $success = $this->success($this->order(state: Order::STATE_PENDING_PAYMENT), $this->approved());
        $success->setlastOrderDetails();

        $this->assertFalse($this->isPaidOrderReturn($success));
    }

    public function testReturnForTheOrderThisPaymentJustPaidIsAccepted(): void
    {
        // The session is left alone until the checksum has been checked
        $this->checkoutSession->expects($this->never())->method('__call');

        $success = $this->success($this->order(), $this->approved());
        $success->setlastOrderDetails();

        $this->assertTrue($this->isPaidOrderReturn($success));
    }

    public function testReturnForACompletedOrderIsAcceptedToo(): void
    {
        $success = $this->success($this->order(state: Order::STATE_COMPLETE), $this->approved());
        $success->setlastOrderDetails();

        $this->assertTrue($this->isPaidOrderReturn($success));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, string>}>
     */
    public static function returnsThatMustNotPickUpAPaidOrder(): array
    {
        $approved = ['PAY_REQUEST_ID' => self::REQUEST, 'TRANSACTION_STATUS' => '1'];

        return [
            'a declined payment'              => [[], ['TRANSACTION_STATUS' => '2'] + $approved],
            'a cancelled payment'             => [[], ['TRANSACTION_STATUS' => '4'] + $approved],
            'no status'                       => [[], ['PAY_REQUEST_ID' => self::REQUEST]],
            'another request id'              => [[], ['PAY_REQUEST_ID' => 'AAAAAAAA-BBBB-CCCC'] + $approved],
            'no request id'                   => [[], ['TRANSACTION_STATUS' => '1']],
            'an order with no request id'     => [['lastTransId' => ''], $approved],
            'an order paid two hours ago'     => [['paidSecondsAgo' => 7200], $approved],
            'an order paid just over 30 min'  => [['paidSecondsAgo' => 1860], $approved],
            'an order without an invoice'     => [['paidSecondsAgo' => null], $approved],
            'a cancelled order'               => [['state' => Order::STATE_CANCELED], $approved],
            'an order in payment review'      => [['state' => Order::STATE_PAYMENT_REVIEW], $approved],
            'an order of another method'      => [['method' => 'checkmo'], $approved],
            'an order that does not exist'    => [['id' => null], $approved],
        ];
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, string> $posted
     */
    #[DataProvider('returnsThatMustNotPickUpAPaidOrder')]
    public function testReturnIsRejected(array $order, array $posted): void
    {
        $this->checkoutSession->expects($this->never())->method('__call');
        $logger = $this->recordingLogger();

        $success = $this->success($this->order(...$order), $posted, $logger);
        $success->setlastOrderDetails();

        $this->assertFalse($this->isPaidOrderReturn($success));
        $this->assertContains('Payfast Gateway Redirect: order #153: redirect rejected.', $logger->lines);
    }

    public function testOrderOfAnotherMethodAwaitingPaymentIsNotGivenToTheSession(): void
    {
        $this->checkoutSession->expects($this->never())->method('__call');

        $success = $this->success(
            $this->order(state: Order::STATE_PENDING_PAYMENT, method: 'checkmo'),
            $this->approved()
        );
        $success->setlastOrderDetails();

        $this->assertFalse($this->isPaidOrderReturn($success));
    }

    /**
     * @return array<string, string>
     */
    private function approved(): array
    {
        return ['PAY_REQUEST_ID' => self::REQUEST, 'TRANSACTION_STATUS' => '1', 'CHECKSUM' => str_repeat('a', 32)];
    }

    /**
     * @param Success $success
     *
     * @return bool
     */
    private function isPaidOrderReturn(Success $success): bool
    {
        $property = new ReflectionProperty(Success::class, 'paidOrderReturn');

        return (bool)($property->isInitialized($success) ? $property->getValue($success) : false);
    }

    /**
     * An order this payment paid five minutes ago, unless told otherwise
     *
     * @param string|null $id
     * @param string $state
     * @param string $method
     * @param string $lastTransId
     * @param int|null $paidSecondsAgo Null for an order without an invoice
     *
     * @return Order
     */
    private function order(
        ?string $id = '153',
        string $state = Order::STATE_PROCESSING,
        string $method = 'paygate',
        string $lastTransId = self::REQUEST,
        ?int $paidSecondsAgo = 300
    ): Order {
        $payment = $this->createStub(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getLastTransId')->willReturn($lastTransId);

        $invoice = $this->createStub(Invoice::class);
        $invoice->method('getId')->willReturn($paidSecondsAgo === null ? null : '63');
        $invoice->method('getCreatedAt')->willReturn(gmdate('Y-m-d H:i:s', time() - (int)$paidSecondsAgo));

        $invoices = $this->createStub(Collection::class);
        $invoices->method('getFirstItem')->willReturn($invoice);

        $order = $this->createStub(Order::class);
        $order->method('getId')->willReturn($id);
        $order->method('getState')->willReturn($state);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getInvoiceCollection')->willReturn($invoices);
        $order->method('getQuoteId')->willReturn('77');
        $order->method('getIncrementId')->willReturn('000000153');

        return $order;
    }

    /**
     * The return handler, for one return
     *
     * @param Order $found The order the "gid" of the return names
     * @param array<string, string> $posted
     * @param object|null $logger
     *
     * @return Success
     */
    private function success(Order $found, array $posted, ?object $logger = null): Success
    {
        $request = $this->createStub(Request::class);
        $request->method('getParam')->willReturn('153');
        $request->method('getPostValue')->willReturn($posted);

        $orderModel = $this->createStub(Order::class);
        $orderModel->method('loadByIncrementId')->willReturn($found);

        return $this->build(Success::class, array_filter([
            'request'         => $request,
            'orderModel'      => $orderModel,
            'checkoutSession' => $this->checkoutSession,
            'logger'          => $logger,
        ]));
    }
}
