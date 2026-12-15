<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Test\Unit\Controller\Notify;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PayGate\PayWeb\Controller\Notify\Index;
use PayGate\PayWeb\Helper\TransactionRetry;
use PayGate\PayWeb\Model\PayGate;
use PayGate\PayWeb\Model\ResponseValidator;
use PayGate\PayWeb\Test\Unit\BuildsWithStubs;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * What the notification handler does before it touches an order: it answers OK to everything, and only goes on
 * with a notification that is the order's own while "Disable IPN" is set to No.
 */
#[AllowMockObjectsWithoutExpectations]
class IndexTest extends TestCase
{
    use BuildsWithStubs;

    private const ORDER_ID = '153';

    /**
     * @var AbstractLogger
     */
    private AbstractLogger $logger;

    /**
     * @var CacheInterface&MockObject
     */
    private CacheInterface $cache;

    /**
     * @var TransactionRetry&MockObject
     */
    private TransactionRetry $transactionRetry;

    /**
     * @var OrderRepositoryInterface&MockObject
     */
    private OrderRepositoryInterface $orderRepository;

    protected function setUp(): void
    {
        $this->logger           = $this->recordingLogger();
        $this->cache            = $this->createMock(CacheInterface::class);
        $this->transactionRetry = $this->createMock(TransactionRetry::class);
        $this->orderRepository  = $this->createMock(OrderRepositoryInterface::class);
    }

    public function testNotificationThatIsNotTheOrdersIsRefusedAndNothingIsSaved(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->cache->expects($this->never())->method('save');
        $this->transactionRetry->expects($this->never())->method('retryOrderSave');
        $this->orderRepository->method('get')->willReturn($this->order());
        $this->orderRepository->expects($this->never())->method('save');

        $this->notify(believed: false, disableIpn: '0')->execute();

        $this->assertLogged('Payfast Gateway Notify: order ID 153: notification failed validation, rejected.');
    }

    public function testWithIpnDisabledAValidNotificationIsAcknowledgedButNotProcessed(): void
    {
        $this->cache->method('load')->willReturn(false);
        $this->cache->expects($this->never())->method('save');
        $this->transactionRetry->expects($this->never())->method('retryOrderSave');
        $this->orderRepository->method('get')->willReturn($this->order());
        $this->orderRepository->expects($this->never())->method('save');

        $this->notify(believed: true, disableIpn: '1')->execute();

        $this->assertLogged('Payfast Gateway Notify: order ID 153: IPN is disabled, notification not processed.');
    }

    public function testWithIpnEnabledAValidNotificationGoesOnToTheOrder(): void
    {
        $this->cache->method('load')->willReturn(false);
        // The order was already marked as being processed, which is the first thing looked at past the IPN setting
        $this->cache->expects($this->once())->method('save')->with('1', 'payweb_ipn_processed_153');
        $this->transactionRetry->expects($this->never())->method('retryOrderSave');
        $this->orderRepository->method('get')->willReturn($this->order(processed: 1));

        $this->notify(believed: true, disableIpn: '0')->execute();

        $this->assertLogged('Payfast Gateway Notify: order ID 153: already being processed, skipped.');
        $this->assertStringNotContainsString('IPN DISABLED', implode("\n", $this->logger->lines));
    }

    public function testNotificationAlreadyHandledIsSkippedBeforeTheOrderIsLoaded(): void
    {
        $this->cache->method('load')->with('payweb_ipn_processed_153')->willReturn('1');
        $this->orderRepository->expects($this->never())->method('get');

        $this->notify(believed: true, disableIpn: '0')->execute();

        $this->assertLogged('Payfast Gateway Notify: order ID 153: already processed (cache check), skipped.');
    }

    public function testNotificationIsPassedToTheCheckWithItsReferenceRestored(): void
    {
        $posted = ['REFERENCE' => '000000153', 'api' => 'true', 'TRANSACTION_STATUS' => '1'];

        // The module's own validator, so the reference is really put back together
        $validator = $this->getMockBuilder(ResponseValidator::class)
                          ->disableOriginalConstructor()
                          ->onlyMethods(['isValidResponse'])
                          ->getMock();
        $validator->expects($this->once())
                  ->method('isValidResponse')
                  ->with(
                      $this->anything(),
                      ['REFERENCE' => '000000153&api=true', 'TRANSACTION_STATUS' => '1']
                  )
                  ->willReturn(false);

        $this->cache->method('load')->willReturn(false);
        $this->orderRepository->method('get')->willReturn($this->order());

        $this->notify(believed: false, disableIpn: '0', posted: $posted, validator: $validator)->execute();
    }

    /**
     * @param string $line
     */
    private function assertLogged(string $line): void
    {
        $this->assertContains($line, $this->logger->lines);
    }

    /**
     * @param int $processed The order's "payment already processed" flag
     *
     * @return Order
     */
    private function order(int $processed = 0): Order
    {
        $order = $this->createStub(Order::class);
        $order->method('getId')->willReturn(self::ORDER_ID);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getState')->willReturn(Order::STATE_PENDING_PAYMENT);
        $order->method('getData')->willReturn($processed);

        return $order;
    }

    /**
     * The handler, for one notification
     *
     * @param bool $believed Whether the notification passes the response check
     * @param string $disableIpn The "Disable IPN" setting: '1' is Yes
     * @param array<string, string> $posted
     * @param ResponseValidator|null $validator
     *
     * @return Index
     */
    private function notify(
        bool $believed,
        string $disableIpn,
        array $posted = ['TRANSACTION_STATUS' => '1'],
        ?ResponseValidator $validator = null
    ): Index {
        $request = $this->createStub(Request::class);
        $request->method('getPostValue')->willReturn($posted);
        $request->method('getParam')->willReturn(self::ORDER_ID);

        $resultFactory = $this->createStub(ResultFactory::class);
        $resultFactory->method('create')->willReturn($this->createStub(Raw::class));

        if ($validator === null) {
            $validator = $this->createStub(ResponseValidator::class);
            $validator->method('restoreReference')->willReturnArgument(0);
            $validator->method('isValidResponse')->willReturn($believed);
        }

        $method = $this->createStub(PayGate::class);
        $method->method('getConfigData')->willReturn($disableIpn);

        return $this->build(Index::class, [
            'request'           => $request,
            'resultFactory'     => $resultFactory,
            'logger'            => $this->logger,
            'cache'             => $this->cache,
            'transactionRetry'  => $this->transactionRetry,
            'orderRepository'   => $this->orderRepository,
            'responseValidator' => $validator,
            'paymentMethod'     => $method,
        ]);
    }
}
