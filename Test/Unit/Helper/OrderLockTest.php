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
use Magento\Framework\Stdlib\DateTime\DateTime;
use PayGate\PayWeb\Helper\OrderLock;
use PHPUnit\Framework\TestCase;

/**
 * Only one request at a time may work on an order: the customer's return and the notification arrive together
 */
class OrderLockTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /**
     * @var array<string, mixed> What the cache holds
     */
    private array $stored = [];

    /**
     * @var OrderLock
     */
    private OrderLock $lock;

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

        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(self::NOW);

        $this->lock = new OrderLock($cache, $clock);
    }

    public function testFirstRequestGetsTheLockAndTheSecondDoesNot(): void
    {
        $this->assertTrue($this->lock->acquireLock(153));
        $this->assertFalse($this->lock->acquireLock(153));
        $this->assertTrue($this->lock->isLocked(153));
    }

    public function testLockIsPerOrder(): void
    {
        $this->assertTrue($this->lock->acquireLock(153));
        $this->assertTrue($this->lock->acquireLock(154));
        $this->assertFalse($this->lock->isLocked(155));
    }

    public function testReleasedLockCanBeTakenAgain(): void
    {
        $this->lock->acquireLock(153);
        $this->lock->releaseLock(153);

        $this->assertFalse($this->lock->isLocked(153));
        $this->assertTrue($this->lock->acquireLock(153));
    }

    public function testLockLastsThirtySeconds(): void
    {
        $this->lock->acquireLock(153);

        $this->assertSame(self::NOW + 30, $this->stored['paygate_order_lock_153']);
    }

    public function testLockPastItsTimeIsNoLongerALockAndIsRemoved(): void
    {
        $this->stored['paygate_order_lock_153'] = self::NOW - 1;

        $this->assertFalse($this->lock->isLocked(153));
        $this->assertArrayNotHasKey('paygate_order_lock_153', $this->stored);
    }

    public function testWaitingReturnsAtOnceWhenNothingHoldsTheLock(): void
    {
        $this->assertTrue($this->lock->waitForLockRelease(153, 1));
    }

    public function testWaitingGivesUpWhenTheLockIsNotReleased(): void
    {
        $this->lock->acquireLock(153);

        $this->assertFalse($this->lock->waitForLockRelease(153, 0));
    }
}
