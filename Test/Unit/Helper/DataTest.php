<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Test\Unit\Helper;

use Magento\Directory\Model\Currency;
use Magento\Framework\App\Helper\Context;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\Order\Payment\Transaction\Builder;
use Magento\Sales\Model\Order\Status\History;
use Magento\Sales\Model\ResourceModel\Order\Invoice\Collection;
use PayGate\PayWeb\Helper\Data;
use PayGate\PayWeb\Model\ResponseValidator;
use PayGate\PayWeb\Test\Unit\BuildsWithStubs;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * What the payment query (the cron, and "Fetch" in the admin) does to an order with Payfast Gateway's answer
 */
#[AllowMockObjectsWithoutExpectations]
class DataTest extends TestCase
{
    use BuildsWithStubs;

    private const REQUEST = 'B2D4F1B7-A075-8B64-B4D9-68F57DD919A7';

    /**
     * @var AbstractLogger
     */
    private AbstractLogger $logger;

    /**
     * @var OrderRepositoryInterface&MockObject
     */
    private OrderRepositoryInterface $orderRepository;

    protected function setUp(): void
    {
        $this->logger          = $this->recordingLogger();
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
    }

    public function testApprovedPaymentMovesTheOrderToProcessing(): void
    {
        $order = $this->order();
        $order->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);
        $order->expects($this->once())->method('setStatus')->with(Order::STATE_PROCESSING);
        $order->expects($this->once())->method('setData')->with('payweb_payment_processed', 1);
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->assertTrue($this->helper()->updatePaymentStatus($order, $this->answer('1')));
    }

    public function testAnswerAsTheCronPassesItIsReadTheSameWay(): void
    {
        $order = $this->order();
        $order->expects($this->once())->method('setState')->with(Order::STATE_PROCESSING);

        // The cron splits Payfast Gateway's answer on "&" and adds two fields of its own
        $segments = [
            'PAYGATE_ID=10011072130',
            'PAY_REQUEST_ID=' . self::REQUEST,
            'REFERENCE=000000153',
            'TRANSACTION_STATUS=1',
            'RESULT_DESC=Auth+Done',
            'PAYMENT_TITLE' => 'PAYGATE_PAYWEB',
        ];
        $validator = $this->createMock(ResponseValidator::class);
        $validator->expects($this->once())->method('isValidResponse')->with(
            $order,
            $this->callback(static fn (array $data) => $data['RESULT_DESC'] === 'Auth Done'
                && $data['TRANSACTION_STATUS'] === '1'
                && $data['PAYMENT_TITLE'] === 'PAYGATE_PAYWEB')
        )->willReturn(true);

        $this->assertTrue($this->helper($validator)->updatePaymentStatus($order, $segments));
    }

    public function testAnswerThatIsNotTheOrdersLeavesTheOrderAsItIs(): void
    {
        $order = $this->order();
        $order->expects($this->never())->method('setState');
        $order->expects($this->never())->method('setStatus');
        $this->orderRepository->expects($this->never())->method('save');

        $this->assertFalse($this->helper(believed: false)->updatePaymentStatus($order, $this->answer('1')));
        $this->assertContains(
            'Payfast Gateway Query (Cron): order ID 153: response failed validation, order not updated.',
            $this->logger->lines
        );
    }

    public function testOrderAlreadyPaidByTheReturnOrTheNotificationIsNotTouched(): void
    {
        $order = $this->order(processed: 1);
        $order->expects($this->never())->method('setState');
        $this->orderRepository->expects($this->never())->method('save');

        $this->assertTrue($this->helper()->updatePaymentStatus($order, $this->answer('1')));
    }

    public function testDeclinedPaymentCancelsTheOrder(): void
    {
        $order = $this->order();
        $order->expects($this->once())->method('setState')->with(Order::STATE_CANCELED);
        $order->expects($this->once())->method('setStatus')->with(Order::STATE_CANCELED);

        $this->assertFalse($this->helper()->updatePaymentStatus($order, $this->answer('2')));
    }

    public function testDeclineCancelsEvenAnOrderMarkedAsProcessed(): void
    {
        $order = $this->order(processed: 1);
        $order->expects($this->once())->method('setState')->with(Order::STATE_CANCELED);

        $this->helper()->updatePaymentStatus($order, $this->answer('2'));
    }

    public function testPaymentTheCustomerCancelledCancelsTheOrder(): void
    {
        $order = $this->order();
        $order->expects($this->once())->method('setState')->with(Order::STATE_CANCELED);

        $this->assertFalse($this->helper()->updatePaymentStatus($order, $this->answer('4')));
    }

    public function testApprovedPaymentDoesNotBringACancelledOrderBack(): void
    {
        $order = $this->order(state: Order::STATE_CANCELED);
        $order->expects($this->never())->method('setState');
        $this->orderRepository->expects($this->never())->method('save');

        $this->assertFalse($this->helper()->updatePaymentStatus($order, $this->answer('1')));
    }

    public function testErrorAnswerLeavesTheOrderAsItIs(): void
    {
        $order = $this->order();
        $order->expects($this->never())->method('setState');
        $order->expects($this->never())->method('setStatus');
        $this->orderRepository->expects($this->never())->method('save');

        foreach (['DATA_CHK', 'PGID_NOT_EN', 'ND_INV_PGID'] as $error) {
            $this->assertFalse($this->helper()->updatePaymentStatus($order, ['ERROR=' . $error]));
        }
        $this->assertContains(
            'Payfast Gateway Query: order ID 153: the gateway answered with error DATA_CHK, order not updated.',
            $this->logger->lines
        );
    }

    public function testErrorAnswerToTheCronCancelsTheOrderAndSaysWhy(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->expects($this->once())->method('setIsTransactionClosed')->with(1);
        $order = $this->order(payment: $payment);
        $order->expects($this->once())->method('setState')->with(Order::STATE_CANCELED);
        $order->expects($this->once())->method('setStatus')->with(Order::STATE_CANCELED);
        $order->expects($this->once())->method('addCommentToStatusHistory')->with(
            $this->callback(static fn ($comment) => str_contains((string)$comment, 'error DATA_CHK')
                && str_contains((string)$comment, 'Order cancelled'))
        )->willReturn($this->createStub(History::class));
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->assertFalse($this->helper()->updatePaymentStatus($order, ['ERROR=DATA_CHK'], true));
        $this->assertContains(
            'Payfast Gateway Query (Cron): order ID 153: the gateway answered with error DATA_CHK, order cancelled.',
            $this->logger->lines
        );
    }

    public function testErrorAnswerToTheCronLeavesAnOrderThatIsAlreadyPaid(): void
    {
        $order = $this->order(processed: 1);
        $order->expects($this->never())->method('setState');
        $this->orderRepository->expects($this->never())->method('save');

        $this->assertTrue($this->helper()->updatePaymentStatus($order, ['ERROR=DATA_CHK'], true));
    }

    public function testRequestTheCustomerNeverPaidCancelsTheOrder(): void
    {
        $order = $this->order();
        $order->expects($this->once())->method('setState')->with(Order::STATE_CANCELED);
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->assertFalse($this->helper()->updatePaymentStatus($order, ['ERROR=NO_TRANS_DATA']));
    }

    public function testNoAnswerDoesNothing(): void
    {
        $order = $this->order();
        $order->expects($this->never())->method('setState');

        $this->assertFalse($this->helper()->updatePaymentStatus($order, []));
    }

    /**
     * @param string $status Payfast Gateway's TRANSACTION_STATUS
     *
     * @return array<string, string>
     */
    private function answer(string $status): array
    {
        return [
            'PAYGATE_ID'         => '10011072130',
            'PAY_REQUEST_ID'     => self::REQUEST,
            'REFERENCE'          => '000000153',
            'TRANSACTION_STATUS' => $status,
            'AMOUNT'             => '2500',
            'CURRENCY'           => 'ZAR',
        ];
    }

    /**
     * An order awaiting payment that already has its invoice, unless told otherwise
     *
     * @param int $processed The order's "payment already processed" flag
     * @param string $state
     * @param Payment|null $payment The order's payment, a stub when not given
     *
     * @return Order&MockObject
     */
    private function order(
        int $processed = 0,
        string $state = Order::STATE_PENDING_PAYMENT,
        ?Payment $payment = null
    ): Order {
        $invoices = $this->createStub(Collection::class);
        $invoices->method('count')->willReturn(1);

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn('153');
        $order->method('getIncrementId')->willReturn('000000153');
        $order->method('getState')->willReturn($state);
        $order->method('getData')->willReturn($processed);
        $payment ??= $this->createStub(Payment::class);
        $payment->method('setLastTransId')->willReturnSelf();
        $payment->method('setTransactionId')->willReturnSelf();
        $order->method('getPayment')->willReturn($payment);
        $order->method('getInvoiceCollection')->willReturn($invoices);
        $order->method('getBaseCurrency')->willReturn($this->createStub(Currency::class));
        $order->method('addCommentToStatusHistory')->willReturn($this->createStub(History::class));

        return $order;
    }

    /**
     * @param ResponseValidator|null $validator
     * @param bool $believed Whether Payfast Gateway's answer passes the response check
     *
     * @return Data
     */
    private function helper(?ResponseValidator $validator = null, bool $believed = true): Data
    {
        if ($validator === null) {
            $validator = $this->createStub(ResponseValidator::class);
            $validator->method('isValidResponse')->willReturn($believed);
        }

        $context = $this->createStub(Context::class);
        $context->method('getLogger')->willReturn($this->logger);

        // The record of the payment that is added to a cancelled order
        $builder = $this->createStub(Builder::class);
        foreach (['setPayment', 'setOrder', 'setTransactionId', 'setAdditionalInformation', 'setFailSafe'] as $setter) {
            $builder->method($setter)->willReturnSelf();
        }
        $transaction = $this->createStub(Transaction::class);
        $transaction->method('getTransactionId')->willReturn(self::REQUEST);
        $builder->method('build')->willReturn($transaction);

        return $this->build(Data::class, [
            'context'             => $context,
            '_transactionBuilder' => $builder,
            'orderRepository'   => $this->orderRepository,
            'responseValidator' => $validator,
        ]);
    }
}
