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
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Payment;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PayGate\PayWeb\Model\Config;
use PayGate\PayWeb\Model\ConfigFactory;
use PayGate\PayWeb\Model\PayGate;
use PayGate\PayWeb\Model\ResponseValidator;
use PayGate\PayWeb\Test\Unit\BuildsWithStubs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The payment request the module sends Payfast Gateway for an order
 */
class PayGateTest extends TestCase
{
    use BuildsWithStubs;

    public function testRequestCarriesTheOrdersNumberAmountInCentsAndCurrency(): void
    {
        $fields = $this->method()->prepareFields($this->order(due: 19.0));

        $this->assertSame('000000153', $fields['REFERENCE']);
        $this->assertSame('1900', $fields['AMOUNT']);
        $this->assertSame('ZAR', $fields['CURRENCY']);
        $this->assertSame('shopper@example.com', $fields['EMAIL']);
        $this->assertSame('ZAF', $fields['COUNTRY']);
        $this->assertSame('en-za', $fields['LOCALE']);
        $this->assertSame('default-terminal', $fields['PAYGATE_ID']);
    }

    /**
     * @return array<string, array{0: float, 1: string}>
     */
    public static function amounts(): array
    {
        return [
            '25.00'       => [25.0, '2500'],
            // Payfast Gateway refuses leading zeros: five cents is 5, not 005
            '0.05'        => [0.05, '5'],
            '0.50'        => [0.5, '50'],
            '0.99'        => [0.99, '99'],
            '1.00'        => [1.0, '100'],
            '1 234.50'    => [1234.5, '123450'],
            '19.999'      => [19.999, '2000'],
            '100 000.01'  => [100000.01, '10000001'],
        ];
    }

    #[DataProvider('amounts')]
    public function testAmountIsSentInCentsWithoutSeparators(float $due, string $cents): void
    {
        $this->assertSame($cents, $this->method()->prepareFields($this->order(due: $due))['AMOUNT']);
    }

    public function testAnOrderWithNothingDueIsSentWithItsTotal(): void
    {
        $fields = $this->method()->prepareFields($this->order(due: 0.0, total: 42.5));

        $this->assertSame('4250', $fields['AMOUNT']);
    }

    public function testPaywebIsToldWhereToSendTheCustomerAndTheNotification(): void
    {
        $fields = $this->method()->prepareFields($this->order());

        $this->assertSame(
            'https://store.test/paygate/redirect/success?form_key=FORMKEY&gid=000000153',
            $fields['RETURN_URL']
        );
        $this->assertSame('https://store.test/paygate/notify?eid=153', $fields['NOTIFY_URL']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $fields['TRANSACTION_DATE']);
    }

    public function testOrderPlacedThroughTheApiIsMarkedInItsReference(): void
    {
        $fields = $this->method()->prepareFields($this->order(), 'api');

        $this->assertSame('000000153&api=true', $fields['REFERENCE']);
        $this->assertStringEndsWith('&gid=000000153&api=true', $fields['RETURN_URL']);
    }

    public function testTerminalOfThePaymentTypeReplacesTheDefaultTerminal(): void
    {
        $fields = $this->method()->prepareFields($this->order(), null, 'zapper-terminal');

        $this->assertSame('zapper-terminal', $fields['PAYGATE_ID']);
    }

    public function testCountryPaywebDoesNotKnowIsSentAsSouthAfrica(): void
    {
        $this->assertSame('ZAF', $this->method()->prepareFields($this->order(country: 'XX'))['COUNTRY']);
        $this->assertSame('GBR', $this->method()->prepareFields($this->order(country: 'GB'))['COUNTRY']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function paymentTypes(): array
    {
        return [
            'Card'        => ['CC', 'CC', 'Card'],
            'SiD'         => ['BT', 'BT', 'SID'],
            'Zapper'      => ['EW-Zapper', 'EW', 'Zapper'],
            'SnapScan'    => ['EW-SnapScan', 'EW', 'SnapScan'],
            'Mobicred'    => ['EW-Mobicred', 'EW', 'Mobicred'],
            'MoMoPay'     => ['EW-Momopay', 'EW', 'Momopay'],
            'ScanToPay'   => ['EW-MasterPass', 'EW', 'MasterPass'],
            'PayPal'      => ['EW-PayPal', 'EW', 'PayPal'],
            'Samsung Pay' => ['EW-Samsungpay', 'EW', 'Samsungpay'],
            'Apple Pay'   => ['CC-Applepay', 'CC', 'Applepay'],
            'RCS'         => ['CC-RCS', 'CC', 'RCS'],
        ];
    }

    #[DataProvider('paymentTypes')]
    public function testChosenPaymentTypeIsSentAsPaywebsMethodAndDetail(string $type, string $method, string $detail)
    {
        $fields = $this->method(paymentTypesOn: true)->prepareFields($this->order(paymentType: $type));

        $this->assertSame($method, $fields['PAY_METHOD']);
        $this->assertSame($detail, $fields['PAY_METHOD_DETAIL']);
    }

    public function testNoMethodIsSentWhenPaymentTypesAreSwitchedOff(): void
    {
        $fields = $this->method(paymentTypesOn: false)->prepareFields($this->order(paymentType: 'EW-Zapper'));

        $this->assertArrayNotHasKey('PAY_METHOD', $fields);
        $this->assertArrayNotHasKey('PAY_METHOD_DETAIL', $fields);
    }

    public function testNoMethodIsSentWhenTheCustomerChoseNoPaymentType(): void
    {
        $fields = $this->method(paymentTypesOn: true)->prepareFields($this->order(paymentType: null));

        $this->assertArrayNotHasKey('PAY_METHOD', $fields);
    }

    public function testMethodIsActiveWhileTheModuleIsEnabled(): void
    {
        $this->assertTrue($this->method(enabled: true)->isActive());
    }

    public function testMethodIsNotActiveWhileTheModuleIsSwitchedOff(): void
    {
        $this->assertFalse($this->method(enabled: false)->isActive());
    }

    /**
     * @param bool $paymentTypesOn The "Enable Payment Types" setting
     * @param bool $enabled The "Enabled" setting
     *
     * @return PayGate
     */
    private function method(bool $paymentTypesOn = false, bool $enabled = true): PayGate
    {
        $config = $this->createStub(Config::class);
        $config->method('getPaygateId')->willReturn('default-terminal');
        $configFactory = $this->createStub(ConfigFactory::class);
        $configFactory->method('create')->willReturn($config);

        $urlBuilder = $this->createStub(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturnCallback(static fn (string $route) => 'https://store.test/' . $route);

        $formKey = $this->createStub(FormKey::class);
        $formKey->method('getFormKey')->willReturn('FORMKEY');

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path) => match ($path) {
                'payment/paygate/paygate_pay_method_active' => $paymentTypesOn ? '1' : '0',
                'payment/paygate/active' => $enabled ? '1' : '0',
                default => null,
            }
        );

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($this->createStub(Store::class));

        // The module's own validator, which also turns an amount into cents
        $validator = (new \ReflectionClass(ResponseValidator::class))->newInstanceWithoutConstructor();

        return $this->build(PayGate::class, [
            'responseValidator' => $validator,
            'configFactory' => $configFactory,
            'urlBuilder'    => $urlBuilder,
            'formKey'       => $formKey,
            '_scopeConfig'  => $scopeConfig,
            'storeManager'  => $storeManager,
        ]);
    }

    /**
     * @param float $due
     * @param float $total
     * @param string $country
     * @param string|null $paymentType
     *
     * @return Order
     */
    private function order(
        float $due = 25.0,
        float $total = 25.0,
        string $country = 'ZA',
        ?string $paymentType = null
    ): Order {
        $billing = $this->createStub(Address::class);
        $billing->method('getCountryId')->willReturn($country);

        $payment = $this->createStub(Payment::class);
        $payment->method('getData')->willReturn(
            $paymentType === null ? [] : ['additional_information' => ['paygate-payment-type' => $paymentType]]
        );

        $order = $this->createStub(Order::class);
        $order->method('getId')->willReturn('153');
        $order->method('getRealOrderId')->willReturn('000000153');
        $order->method('getBillingAddress')->willReturn($billing);
        $order->method('getOrderCurrencyCode')->willReturn('ZAR');
        $order->method('getTotalDue')->willReturn($due);
        $order->method('getGrandTotal')->willReturn($total);
        $order->method('getBaseGrandTotal')->willReturn($total);
        $order->method('getCustomerEmail')->willReturn('shopper@example.com');
        $order->method('getPayment')->willReturn($payment);

        return $order;
    }
}
