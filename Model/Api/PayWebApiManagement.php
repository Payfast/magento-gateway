<?php

/**
 * @noinspection PhpUnused
 */

/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Model\Api;

use Magento\Framework\Exception\LocalizedException;
use PayGate\PayWeb\Api\PayWebApiManagementInterface;
use PayGate\PayWeb\Model\PayWeb;

class PayWebApiManagement implements PayWebApiManagementInterface
{
    public const SERVER_ERROR = 0;
    public const SUCCESS      = 1;
    public const LOCAL_ERROR  = 2;

    /**
     * @var PayWeb
     */
    protected PayWeb $payweb;
    /**
     * @var PayWeb
     */
    private PayWeb $_payweb;

    /**
     * @param PayWeb $payweb
     */
    public function __construct(
        PayWeb $payweb
    ) {
        $this->_payweb = $payweb;
    }

    /**
     * Start the Payfast Gateway payment for an order placed through the API.
     *
     * @param int $id The customer id.
     * @param int $quote_id The order id.
     *
     * @return string JSON: PAY_REQUEST_ID and CHECKSUM, or error and status 0
     * @api
     */
    public function getApiData(int $id, int $quote_id): string
    {
        try {
            $result = $this->_payweb->getStandardCheckoutFormFields($id, $quote_id);
            if (isset($result['ERROR_CODE'])) {
                $returnArray = ['error' => $result['ERROR_CODE'], 'status' => 0];
            } else {
                $returnArray = $result;
            }
        } catch (LocalizedException $e) {
            $returnArray = ['error' => $e->getMessage(), 'status' => 0];
        }

        return (string)json_encode($returnArray);
    }
}
