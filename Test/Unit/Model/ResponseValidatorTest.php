<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Test\Unit\Model;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PayGate\PayWeb\Model\Config;
use PayGate\PayWeb\Model\PayGate;
use PayGate\PayWeb\Model\ResponseValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * A response from Payfast Gateway is believed only when it is signed with the terminal's key and names the order's own
 * terminal, reference, amount and currency.
 */
class ResponseValidatorTest extends TestCase
{
    private const TERMINAL  = '10011072130';
    private const KEY       = 'unit-test-key';
    private const INCREMENT = '000000153';
    private const REQUEST   = 'B2D4F1B7-A075-8B64-B4D9-68F57DD919A7';

    /**
     * @var ResponseValidator
     */
    private ResponseValidator $validator;

    /**
     * @var AbstractLogger Keeps every line the validator logs
     */
    private AbstractLogger $logger;

    protected function setUp(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getTerminalCredentials')
               ->willReturn(['terminal_id' => self::TERMINAL, 'encryption_key' => self::KEY]);

        $this->logger = new class extends AbstractLogger {
            /** @var string[] */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (string)$message;
            }
        };

        $this->validator = new ResponseValidator($config, $this->logger);
    }

    public function testNotificationForTheOrderIsBelieved(): void
    {
        $this->assertTrue($this->validator->isValidResponse($this->order(), $this->notification()));
        $this->assertSame([], $this->logger->lines);
    }

    /**
     * @return array<string, array{0: array<string, string|null>, 1: string}>
     */
    public static function notificationsThatAreNotTheOrders(): array
    {
        return [
            'another terminal'       => [['PAYGATE_ID' => '1039903103825'], 'PAYGATE_ID mismatch'],
            'another order'          => [['REFERENCE' => '000000154'], 'REFERENCE mismatch'],
            'a different amount'     => [['AMOUNT' => '100'], 'AMOUNT mismatch'],
            'a different currency'   => [['CURRENCY' => 'USD'], 'CURRENCY mismatch'],
            'no reference'           => [['REFERENCE' => null], 'REFERENCE mismatch'],
        ];
    }

    /**
     * Each of these is signed correctly, so only the comparison with the order can refuse it
     *
     * @param array<string, string|null> $changes
     * @param string $logged
     */
    #[DataProvider('notificationsThatAreNotTheOrders')]
    public function testCorrectlySignedNotificationForSomethingElseIsRefused(array $changes, string $logged): void
    {
        $this->assertFalse($this->validator->isValidResponse($this->order(), $this->notification($changes)));
        $this->assertStringContainsString($logged, implode("\n", $this->logger->lines));
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function badChecksums(): array
    {
        return [
            'altered'               => [str_repeat('a', 32)],
            'missing'               => [null],
            'empty'                 => [''],
            'made with another key' => ['other-key'],
        ];
    }

    #[DataProvider('badChecksums')]
    public function testNotificationWithoutTheTerminalsChecksumIsRefused(?string $checksum): void
    {
        $data = $this->notification();
        if ($checksum === null) {
            unset($data['CHECKSUM']);
        } elseif ($checksum === 'other-key') {
            $data['CHECKSUM'] = $this->sign($data, 'another-key');
        } else {
            $data['CHECKSUM'] = $checksum;
        }

        $this->assertFalse($this->validator->isValidResponse($this->order(), $data));
        $this->assertStringContainsString('invalid or missing CHECKSUM', implode("\n", $this->logger->lines));
    }

    public function testChangedFieldWithTheOldChecksumIsRefused(): void
    {
        $data           = $this->notification();
        $data['AMOUNT'] = '1';

        $this->assertFalse($this->validator->isValidResponse($this->order(), $data));
    }

    public function testNoChecksumIsEverLogged(): void
    {
        $refused             = $this->notification();
        $refused['CHECKSUM'] = str_repeat('b', 32);
        $this->validator->isValidResponse($this->order(), $refused);
        $this->validator->isValidResponse($this->order(), $this->notification(['AMOUNT' => '100']));
        $this->validator->isValidRedirect($this->order(), ['PAY_REQUEST_ID' => self::REQUEST, 'CHECKSUM' => 'x']);

        $this->assertNotEmpty($this->logger->lines);
        $this->assertDoesNotMatchRegularExpression('/[a-f0-9]{32}/i', implode("\n", $this->logger->lines));
    }

    public function testEmptyEncryptionKeyBelievesNothing(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('getTerminalCredentials')
               ->willReturn(['terminal_id' => self::TERMINAL, 'encryption_key' => '']);
        $validator = new ResponseValidator($config, $this->logger);

        $data = $this->notification();
        $data['CHECKSUM'] = $this->sign($data, '');

        $this->assertFalse($validator->isValidResponse($this->order(), $data));
    }

    public function testOrderOfAnotherPaymentMethodIsRefused(): void
    {
        $this->assertFalse($this->validator->isValidResponse($this->order(payfast: false), $this->notification()));
    }

    public function testAmountIsComparedInCents(): void
    {
        $this->assertTrue(
            $this->validator->isValidResponse($this->order(due: 19.0), $this->notification(['AMOUNT' => '1900']))
        );
        $this->assertFalse(
            $this->validator->isValidResponse($this->order(due: 19.0), $this->notification(['AMOUNT' => '19']))
        );
    }

    public function testAmountUnderOneRandHasNoLeadingZeros(): void
    {
        $this->assertSame('5', $this->validator->toCents(0.05));
        $this->assertSame('50', $this->validator->toCents('0.50'));
        $this->assertSame('2500', $this->validator->toCents(25));
        $this->assertSame('2000', $this->validator->toCents(19.999));
        $this->assertSame('0', $this->validator->toCents(null));

        $this->assertTrue(
            $this->validator->isValidResponse($this->order(due: 0.05), $this->notification(['AMOUNT' => '5']))
        );
        $this->assertFalse(
            $this->validator->isValidResponse($this->order(due: 0.05), $this->notification(['AMOUNT' => '005']))
        );
    }

    /**
     * The body below is what Payfast Gateway posts for an order placed through the API: the reference is not encoded, so
     * PHP reads "api=true" as a field of its own
     */
    public function testNotificationForAnOrderPlacedThroughTheApiIsBelieved(): void
    {
        $signed = $this->notification(['REFERENCE' => self::INCREMENT . '&api=true']);
        $body   = '';
        foreach ($signed as $field => $value) {
            $body .= $field . '=' . $value . '&';
        }
        parse_str($body, $posted);

        $this->assertSame(self::INCREMENT, $posted['REFERENCE']);
        $this->assertSame('true', $posted['api']);
        $this->assertFalse($this->validator->isValidResponse($this->order(), $posted));

        $restored = $this->validator->restoreReference($posted);

        $this->assertSame(self::INCREMENT . '&api=true', $restored['REFERENCE']);
        $this->assertArrayNotHasKey('api', $restored);
        $this->assertTrue($this->validator->isValidResponse($this->order(), $restored));
    }

    public function testRestoringTheReferenceLeavesOtherNotificationsAlone(): void
    {
        $plain = $this->notification();
        $this->assertSame($plain, $this->validator->restoreReference($plain));

        // A reference that arrived whole is not given the suffix a second time
        $whole = $this->notification(['REFERENCE' => self::INCREMENT . '&api=true']);
        $this->assertSame(
            self::INCREMENT . '&api=true',
            $this->validator->restoreReference($whole + ['api' => 'true'])['REFERENCE']
        );
    }

    public function testRestoredReferenceOfAnotherOrderIsStillRefused(): void
    {
        $signed = $this->notification(['REFERENCE' => '000000154&api=true']);
        $posted = ['REFERENCE' => '000000154', 'api' => 'true'] + $signed;

        $this->assertFalse(
            $this->validator->isValidResponse($this->order(), $this->validator->restoreReference($posted))
        );
    }

    public function testQueryRepeatsTheReferenceThePaymentWasStartedWith(): void
    {
        $this->assertSame(self::INCREMENT, $this->validator->getQueryReference($this->order()));
        $this->assertSame(
            self::INCREMENT . '&api=true',
            $this->validator->getQueryReference($this->order(sent: self::INCREMENT . '&api=true'))
        );
        // Anything else kept on the payment is not a reference this order can have
        $this->assertSame(self::INCREMENT, $this->validator->getQueryReference($this->order(sent: '000000154')));
    }

    public function testReturnOfTheCustomerIsBelievedWithTheOrdersChecksum(): void
    {
        foreach ([self::INCREMENT, self::INCREMENT . '&api=true'] as $reference) {
            $data = [
                'PAY_REQUEST_ID'     => self::REQUEST,
                'TRANSACTION_STATUS' => '1',
                'CHECKSUM'           => hash('md5', self::TERMINAL . self::REQUEST . '1' . $reference . self::KEY),
            ];
            $this->assertTrue($this->validator->isValidRedirect($this->order(), $data));

            // The same checksum does not cover another status
            $data['TRANSACTION_STATUS'] = '2';
            $this->assertFalse($this->validator->isValidRedirect($this->order(), $data));
        }
    }

    public function testReturnWithoutChecksumIsRefused(): void
    {
        $this->assertFalse(
            $this->validator->isValidRedirect(
                $this->order(),
                ['PAY_REQUEST_ID' => self::REQUEST, 'TRANSACTION_STATUS' => '1']
            )
        );
    }

    public function testQueryResponseIsDecodedBeforeItIsChecked(): void
    {
        $signed = $this->notification(['REFERENCE' => self::INCREMENT . '&api=true']);
        $parsed = $this->validator->parseQueryResponse(http_build_query($signed));

        $this->assertSame('Auth Done', $parsed['RESULT_DESC']);
        $this->assertSame(self::INCREMENT . '&api=true', $parsed['REFERENCE']);
        $this->assertTrue($this->validator->isValidResponse($this->order(), $parsed));
    }

    /**
     * A notification as Payfast Gateway signs it for the order, with the given fields changed before it is signed
     *
     * @param array<string, string|null> $changes A null value leaves the field out
     *
     * @return array<string, string>
     */
    private function notification(array $changes = []): array
    {
        $data = array_merge([
            'PAYGATE_ID'         => self::TERMINAL,
            'PAY_REQUEST_ID'     => self::REQUEST,
            'REFERENCE'          => self::INCREMENT,
            'TRANSACTION_STATUS' => '1',
            'RESULT_CODE'        => '990017',
            'AUTH_CODE'          => '4VJC71',
            'CURRENCY'           => 'ZAR',
            'AMOUNT'             => '2500',
            'RESULT_DESC'        => 'Auth Done',
            'TRANSACTION_ID'     => '1274197505',
            'RISK_INDICATOR'     => 'AX',
            'PAY_METHOD'         => 'CC',
            'PAY_METHOD_DETAIL'  => 'Visa',
            'USER3'              => 'magento2-v2.7.0',
        ], $changes);
        $data = array_filter($data, static fn ($value) => $value !== null);

        $data['CHECKSUM'] = $this->sign($data, self::KEY);

        return $data;
    }

    /**
     * @param array<string, string> $data
     * @param string $key
     *
     * @return string
     */
    private function sign(array $data, string $key): string
    {
        unset($data['CHECKSUM']);

        return hash('md5', implode('', $data) . $key);
    }

    /**
     * An order of 25.00 ZAR paid with Payfast, unless told otherwise
     *
     * @param float $due
     * @param bool $payfast
     * @param string|null $sent The reference kept on the payment when it was started
     *
     * @return Order
     */
    private function order(float $due = 25.0, bool $payfast = true, ?string $sent = null): Order
    {
        $method = $this->createStub(PayGate::class);
        $method->method('getTotalAmount')->willReturn($due);

        $payment = $this->createStub(Payment::class);
        $payment->method('getMethodInstance')
                ->willReturn($payfast ? $method : $this->createStub(\Magento\Payment\Model\MethodInterface::class));
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn (?string $key = null) => match ($key) {
                'paygate-payment-type'           => 'CC',
                ResponseValidator::REFERENCE_KEY => $sent,
                default                          => null,
            }
        );

        $order = $this->createStub(Order::class);
        $order->method('getId')->willReturn('153');
        $order->method('getStoreId')->willReturn(1);
        $order->method('getRealOrderId')->willReturn(self::INCREMENT);
        $order->method('getTotalDue')->willReturn($due);
        $order->method('getOrderCurrencyCode')->willReturn('ZAR');
        $order->method('getPayment')->willReturn($payment);

        return $order;
    }
}
