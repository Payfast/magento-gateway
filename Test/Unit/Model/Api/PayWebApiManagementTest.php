<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Test\Unit\Model\Api;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use PayGate\PayWeb\Model\Api\PayWebApiManagement;
use PayGate\PayWeb\Model\PayWeb;
use PHPUnit\Framework\TestCase;

/**
 * What the REST route answers a client that placed an order through the API
 */
class PayWebApiManagementTest extends TestCase
{
    public function testStartedPaymentIsAnsweredWithTheRequestIdAndChecksumAsJson(): void
    {
        $started = ['PAY_REQUEST_ID' => 'B2D4F1B7-A075-8B64-B4D9-68F57DD919A7', 'CHECKSUM' => str_repeat('a', 32)];
        $payweb  = $this->createMock(PayWeb::class);
        $payweb->expects($this->once())->method('getStandardCheckoutFormFields')->with(7, 153)->willReturn($started);

        $answer = (new PayWebApiManagement($payweb))->getApiData(7, 153);

        $this->assertSame($started, json_decode($answer, true));
    }

    public function testErrorFromPaywebIsAnsweredAsAnError(): void
    {
        $payweb = $this->createStub(PayWeb::class);
        $payweb->method('getStandardCheckoutFormFields')->willReturn(['ERROR_CODE' => 'DATA_CHK']);

        $answer = (new PayWebApiManagement($payweb))->getApiData(7, 153);

        $this->assertSame(['error' => 'DATA_CHK', 'status' => 0], json_decode($answer, true));
    }

    public function testFailureInTheStoreIsAnsweredAsAnError(): void
    {
        $payweb = $this->createStub(PayWeb::class);
        $payweb->method('getStandardCheckoutFormFields')
               ->willThrowException(new LocalizedException(new Phrase('No such order')));

        $answer = (new PayWebApiManagement($payweb))->getApiData(7, 153);

        $this->assertSame(['error' => 'No such order', 'status' => 0], json_decode($answer, true));
    }
}
