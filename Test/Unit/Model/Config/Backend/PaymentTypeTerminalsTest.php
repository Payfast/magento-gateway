<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Test\Unit\Model\Config\Backend;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Serialize\Serializer\Json;
use PayGate\PayWeb\Model\Config\Backend\PaymentTypeTerminals;
use PayGate\PayWeb\Test\Unit\BuildsWithStubs;
use PHPUnit\Framework\TestCase;

/**
 * The "terminal per payment type" setting as it is saved: every key encrypted, one row per payment type
 */
class PaymentTypeTerminalsTest extends TestCase
{
    use BuildsWithStubs;

    public function testKeysAreEncryptedBeforeTheSettingIsSaved(): void
    {
        $setting = $this->setting([
            'row1'    => ['payment_type' => 'EW-Zapper', 'terminal_id' => '3001', 'encryption_key' => 'key'],
            'row2'    => ['payment_type' => 'BT', 'terminal_id' => '3002', 'encryption_key' => 'other'],
            '__empty' => '',
        ]);

        $setting->beforeSave();

        $this->assertSame(
            [
                'row1' => ['payment_type' => 'EW-Zapper', 'terminal_id' => '3001', 'encryption_key' => '0:3:key'],
                'row2' => ['payment_type' => 'BT', 'terminal_id' => '3002', 'encryption_key' => '0:3:other'],
            ],
            json_decode($setting->getValue(), true)
        );
        $this->assertStringNotContainsString('"key"', $setting->getValue());
    }

    public function testKeyThatIsAlreadyEncryptedIsNotEncryptedAgain(): void
    {
        $setting = $this->setting([
            'row1' => ['payment_type' => 'EW-Zapper', 'terminal_id' => '3001', 'encryption_key' => '0:3:stored'],
            'row2' => ['payment_type' => 'BT', 'terminal_id' => '3002', 'encryption_key' => '1:3:stored'],
        ]);

        $setting->beforeSave();

        $saved = json_decode($setting->getValue(), true);
        $this->assertSame('0:3:stored', $saved['row1']['encryption_key']);
        $this->assertSame('1:3:stored', $saved['row2']['encryption_key']);
    }

    public function testTwoRowsForOnePaymentTypeAreRefused(): void
    {
        $setting = $this->setting([
            'row1' => ['payment_type' => 'EW-Zapper', 'terminal_id' => '3001', 'encryption_key' => 'plain'],
            'row2' => ['payment_type' => 'EW-Zapper', 'terminal_id' => '3002', 'encryption_key' => 'other'],
        ]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Duplicate payment types are not allowed.');

        $setting->beforeSave();
    }

    public function testNoRowsIsSavedAsAnEmptyList(): void
    {
        $setting = $this->setting(['__empty' => '']);

        $setting->beforeSave();

        $this->assertSame('[]', $setting->getValue());
    }

    /**
     * @param array<string, mixed> $rows As the admin's form posts them
     *
     * @return PaymentTypeTerminals
     */
    private function setting(array $rows): PaymentTypeTerminals
    {
        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('encrypt')->willReturnCallback(static fn (string $value) => '0:3:' . $value);

        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));

        $setting = $this->build(PaymentTypeTerminals::class, [
            'context'    => $context,
            'serializer' => new Json(),
            'encryptor'  => $encryptor,
            'resource'   => null,
            'resourceCollection' => null,
        ]);
        $setting->setValue($rows);

        return $setting;
    }
}
