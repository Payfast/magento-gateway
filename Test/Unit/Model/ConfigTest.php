<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PayGate\PayWeb\Model\Config;
use PayGate\PayWeb\Test\Unit\BuildsWithStubs;
use PHPUnit\Framework\TestCase;

/**
 * Which terminal a payment is sent to: the one set for the order's payment type, or else the default terminal
 */
class ConfigTest extends TestCase
{
    use BuildsWithStubs;

    private const DEFAULT_TERMINAL = ['terminal_id' => '20000000001', 'encryption_key' => 'default-key'];
    private const TEST_TERMINAL    = ['terminal_id' => '10011072130', 'encryption_key' => 'secret'];

    public function testPaymentTypeWithATerminalOfItsOwnUsesIt(): void
    {
        $config = $this->config([
            ['payment_type' => 'EW-Zapper', 'terminal_id' => '30000000001', 'encryption_key' => 'zapper-key'],
            ['payment_type' => 'BT', 'terminal_id' => '30000000002', 'encryption_key' => 'bank-key'],
        ]);

        $this->assertSame(
            ['terminal_id' => '30000000001', 'encryption_key' => 'zapper-key'],
            $config->getTerminalCredentials('EW-Zapper')
        );
        $this->assertSame(
            ['terminal_id' => '30000000002', 'encryption_key' => 'bank-key'],
            $config->getTerminalCredentials('BT')
        );
    }

    public function testPaymentTypeWithoutATerminalOfItsOwnUsesTheDefaultTerminal(): void
    {
        $config = $this->config([
            ['payment_type' => 'EW-Zapper', 'terminal_id' => '30000000001', 'encryption_key' => 'zapper-key'],
        ]);

        $this->assertSame(self::DEFAULT_TERMINAL, $config->getTerminalCredentials('CC'));
    }

    public function testNoTerminalsPerPaymentTypeUsesTheDefaultTerminal(): void
    {
        $this->assertSame(self::DEFAULT_TERMINAL, $this->config(null)->getTerminalCredentials('CC'));
        $this->assertSame(self::DEFAULT_TERMINAL, $this->config('not json')->getTerminalCredentials('CC'));
    }

    public function testTerminalsSavedAsJsonAreRead(): void
    {
        $config = $this->config(
            '{"row1":{"payment_type":"EW-Zapper","terminal_id":"30000000001","encryption_key":"zapper-key"}}'
        );

        $this->assertSame('30000000001', $config->getTerminalCredentials('EW-Zapper')['terminal_id']);
    }

    public function testStoredKeyOfAPaymentTypeIsDecrypted(): void
    {
        $config = $this->config([
            ['payment_type' => 'EW-Zapper', 'terminal_id' => '30000000001', 'encryption_key' => '0:3:stored'],
        ]);

        $this->assertSame(
            ['terminal_id' => '30000000001', 'encryption_key' => 'decrypted(0:3:stored)'],
            $config->getTerminalCredentials('EW-Zapper')
        );
    }

    public function testRowWithoutATerminalIdOrKeyIsIgnored(): void
    {
        $config = $this->config([
            ['payment_type' => 'EW-Zapper', 'terminal_id' => '', 'encryption_key' => 'zapper-key'],
            ['payment_type' => 'BT', 'terminal_id' => '30000000002', 'encryption_key' => ''],
        ]);

        $this->assertSame(self::DEFAULT_TERMINAL, $config->getTerminalCredentials('EW-Zapper'));
        $this->assertSame(self::DEFAULT_TERMINAL, $config->getTerminalCredentials('BT'));
    }

    public function testPaymentTypeIsMatchedWithoutSurroundingSpaces(): void
    {
        $config = $this->config([
            ['payment_type' => ' EW-Zapper ', 'terminal_id' => '30000000001', 'encryption_key' => 'zapper-key'],
        ]);

        $this->assertSame('30000000001', $config->getTerminalCredentials('EW-Zapper')['terminal_id']);
    }

    public function testTestModeUsesTheSandboxTerminalForTheDefault(): void
    {
        $config = $this->config(
            [['payment_type' => 'EW-Zapper', 'terminal_id' => '30000000001', 'encryption_key' => 'zapper-key']],
            testMode: true
        );

        $this->assertSame(self::TEST_TERMINAL, $config->getTerminalCredentials('CC'));
        // A terminal set for a payment type is used in test mode too
        $this->assertSame('30000000001', $config->getTerminalCredentials('EW-Zapper')['terminal_id']);
    }

    /**
     * The module's configuration, with these terminals per payment type
     *
     * @param array|string|null $terminals As the setting is stored
     * @param bool $testMode
     *
     * @return Config
     */
    private function config(array|string|null $terminals, bool $testMode = false): Config
    {
        $settings = [
            'payment/paygate/payment_type_terminals' => $terminals,
            'payment/paygate/test_mode'              => $testMode ? '1' : '0',
            'payment/paygate/paygate_id'             => self::DEFAULT_TERMINAL['terminal_id'],
            'payment/paygate/encryption_key'         => '0:3:default',
        ];

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(static fn (string $path) => $settings[$path] ?? null);

        $encryptor = $this->createStub(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturnCallback(
            static fn (string $value) => $value === '0:3:default' ? 'default-key' : "decrypted($value)"
        );

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $store = $this->createStub(Store::class);
        // getStoreId is one of the store's magic methods
        $store->method('__call')->willReturn(1);
        $storeManager->method('getStore')->willReturn($store);

        return $this->build(Config::class, [
            'scopeConfig'  => $scopeConfig,
            'encryptor'    => $encryptor,
            'storeManager' => $storeManager,
        ]);
    }
}
