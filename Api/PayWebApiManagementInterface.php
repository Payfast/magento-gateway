<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Api;

interface PayWebApiManagementInterface
{
    /**
     * Start the Payfast Gateway payment for an order placed through the API.
     *
     * The answer is a JSON object as a string: PAY_REQUEST_ID and CHECKSUM, which the client posts to Payfast Gateway's
     * process page, or error and status 0. A controller result object cannot be used here: the web API
     * serialises it to an empty list.
     *
     * @param int $id The customer id (set by the web API from the customer's token).
     * @param int $quote_id The order id.
     *
     * @return string
     * @api
     * @noinspection PhpUnused
     */
    public function getApiData(int $id, int $quote_id): string;
}
