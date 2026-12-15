<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Test\Unit\Cron;

use Magento\Framework\App\State;
use Magento\Framework\DB\Select;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\ResourceModel\Order\Collection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use PayGate\PayWeb\Cron\CronQuery;
use PayGate\PayWeb\Test\Unit\BuildsWithStubs;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Which orders the payment query cron looks at
 */
#[AllowMockObjectsWithoutExpectations]
class CronQueryTest extends TestCase
{
    use BuildsWithStubs;

    public function testOnlyOrdersWaitingForPaymentForMoreThanAnHourAndLessThanADayAreLookedAt(): void
    {
        $filters = [];
        $collection = $this->createStub(Collection::class);
        $collection->method('addAttributeToFilter')->willReturnCallback(
            static function (string $field, array $condition) use (&$filters, $collection) {
                $filters[$field] = array_merge($filters[$field] ?? [], $condition);

                return $collection;
            }
        );
        $collection->method('getSelect')->willReturn($this->select());
        $collection->method('getData')->willReturn([]);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        $this->cron($factory)->execute();

        // A paid, cancelled or processing order is never asked for, so the cron cannot change it
        $this->assertSame(['eq' => 'pending_payment'], $filters['state']);
        $hourAgo = time() - 3600;
        $this->assertSame(['lt'], array_keys($filters['updated_at']));
        $this->assertEqualsWithDelta($hourAgo, strtotime($filters['updated_at']['lt']), 5);
        // An order older than a day is not asked about again, so stale orders do not build up in the cron's work
        $this->assertSame(['lt', 'gteq'], array_keys($filters['created_at']));
        $this->assertEqualsWithDelta($hourAgo, strtotime($filters['created_at']['lt']), 5);
        $this->assertEqualsWithDelta(time() - 86400, strtotime($filters['created_at']['gteq']), 5);
    }

    public function testOnlyOrdersPaidWithThisModuleAreLookedAt(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects($this->once())->method('join')->with(
            ['payweb_payment' => 'sales_order_payment'],
            'payweb_payment.parent_id = main_table.entity_id',
            []
        )->willReturnSelf();
        $select->expects($this->once())->method('where')->with('payweb_payment.method = ?', 'paygate')
            ->willReturnSelf();
        $collection = $this->createStub(Collection::class);
        $collection->method('addAttributeToFilter')->willReturnSelf();
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getTable')->willReturn('sales_order_payment');
        $collection->method('getData')->willReturn([]);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        $this->cron($factory)->execute();
    }

    public function testNoOrderIsLoadedWhenNoneIsWaiting(): void
    {
        $collection = $this->createStub(Collection::class);
        $collection->method('addAttributeToFilter')->willReturnSelf();
        $collection->method('getSelect')->willReturn($this->select());
        $collection->method('getData')->willReturn([]);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->expects($this->never())->method('get');

        $this->cron($factory, $orders)->execute();
    }

    /**
     * The collection's query, which the cron joins the order's payment to
     *
     * @return Select
     */
    private function select(): Select
    {
        $select = $this->createStub(Select::class);
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        return $select;
    }

    /**
     * @param CollectionFactory $factory
     * @param OrderRepositoryInterface|null $orders
     *
     * @return CronQuery
     */
    private function cron(CollectionFactory $factory, ?OrderRepositoryInterface $orders = null): CronQuery
    {
        // The cron does its work inside an emulated area: run what it is given
        $state = $this->createStub(State::class);
        $state->method('emulateAreaCode')->willReturnCallback(
            static fn (string $area, callable $work) => $work()
        );

        return $this->build(CronQuery::class, array_filter([
            'state' => $state,
            'orderCollectionFactory' => $factory,
            'orderRepository' => $orders,
        ]));
    }
}
