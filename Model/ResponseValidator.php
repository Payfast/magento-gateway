<?php

/*
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use PayGate\PayWeb\Model\Config as PayGateConfig;
use Psr\Log\LoggerInterface;

/**
 * Authenticates Payfast Gateway responses (notify, redirect and query) and checks they belong to the order
 */
class ResponseValidator
{
    /**
     * Payment additional information key that keeps the REFERENCE the payment was started with
     */
    public const REFERENCE_KEY = 'paygate-reference';

    /**
     * Field order Payfast Gateway uses to sign the notify post and the query response
     */
    private const RESPONSE_FIELDS = [
        'PAYGATE_ID',
        'PAY_REQUEST_ID',
        'REFERENCE',
        'TRANSACTION_STATUS',
        'RESULT_CODE',
        'AUTH_CODE',
        'CURRENCY',
        'AMOUNT',
        'RESULT_DESC',
        'TRANSACTION_ID',
        'RISK_INDICATOR',
        'PAY_METHOD',
        'PAY_METHOD_DETAIL',
        'USER1',
        'USER2',
        'USER3',
        'VAULT_ID',
        'PAYVAULT_DATA_1',
        'PAYVAULT_DATA_2',
    ];

    /**
     * @var PayGateConfig
     */
    private PayGateConfig $paygateConfig;

    /**
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @param PayGateConfig $paygateConfig
     * @param LoggerInterface $logger
     */
    public function __construct(PayGateConfig $paygateConfig, LoggerInterface $logger)
    {
        $this->paygateConfig = $paygateConfig;
        $this->logger        = $logger;
    }

    /**
     * Validate a notify post or query response: CHECKSUM first, then PAYGATE_ID, REFERENCE, AMOUNT and CURRENCY
     *
     * @param Order $order
     * @param array $data
     *
     * @return bool
     */
    public function isValidResponse(Order $order, array $data): bool
    {
        [$paygateId, $encryptionKey] = $this->getCredentials($order);

        $source = '';
        foreach (self::RESPONSE_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $source .= (string)$data[$field];
            }
        }

        if (!$this->isValidChecksum($source, $encryptionKey, $data['CHECKSUM'] ?? '')) {
            $this->logger->error('Payfast Gateway Validation: order ID ' . $order->getId() . ': invalid or missing CHECKSUM in the response.');

            return false;
        }

        try {
            $method = $order->getPayment()?->getMethodInstance();
        } catch (LocalizedException $e) {
            $method = null;
        }

        if (!$method instanceof PayGate) {
            $this->logger->error('Payfast Gateway Validation: order ID ' . $order->getId() . ': not a Payfast Gateway order.');

            return false;
        }

        // Same amount PayGate::prepareFields() sends at initiate
        $amount = !empty($order->getTotalDue()) ? $order->getTotalDue() : $method->getTotalAmount($order);

        $expected = [
            'PAYGATE_ID' => [$paygateId],
            'REFERENCE'  => $this->getReferences($order),
            'AMOUNT'     => [$this->toCents($amount)],
            'CURRENCY'   => [(string)$order->getOrderCurrencyCode()],
        ];

        foreach ($expected as $field => $allowed) {
            $received = trim((string)($data[$field] ?? ''));
            if ($received === '' || !in_array($received, $allowed, true)) {
                $this->logger->error(
                    'Payfast Gateway Validation: order ID ' . $order->getId() . ': ' . $field . ' mismatch in the response.'
                );

                return false;
            }
        }

        return true;
    }

    /**
     * Validate the RETURN_URL post, which is signed over our PAYGATE_ID and REFERENCE plus the posted fields
     *
     * @param Order $order
     * @param array $data
     *
     * @return bool
     */
    public function isValidRedirect(Order $order, array $data): bool
    {
        [$paygateId, $encryptionKey] = $this->getCredentials($order);

        foreach ($this->getReferences($order) as $reference) {
            $source = $paygateId . ($data['PAY_REQUEST_ID'] ?? '') . ($data['TRANSACTION_STATUS'] ?? '') . $reference;

            if ($this->isValidChecksum($source, $encryptionKey, $data['CHECKSUM'] ?? '')) {
                return true;
            }
        }

        $this->logger->error('Payfast Gateway Validation: order ID ' . $order->getId() . ': invalid or missing CHECKSUM in the redirect.');

        return false;
    }

    /**
     * Timing-safe comparison of the received CHECKSUM with md5(source . key)
     *
     * @param string $source
     * @param string $encryptionKey
     * @param mixed $received
     *
     * @return bool
     */
    private function isValidChecksum(string $source, string $encryptionKey, mixed $received): bool
    {
        $received = strtolower(trim((string)$received));

        if ($received === '' || $encryptionKey === '') {
            return false;
        }

        //@codingStandardsIgnoreStart
        return hash_equals(hash('md5', $source . $encryptionKey), $received);
        //@codingStandardsIgnoreEnd
    }

    /**
     * Terminal ID and encryption key the order was initiated with
     *
     * @param Order $order
     *
     * @return array [terminal_id, encryption_key]
     */
    private function getCredentials(Order $order): array
    {
        $paymentType = $order->getPayment()?->getAdditionalInformation('paygate-payment-type') ?? 'CC';
        $credentials = $this->paygateConfig->getTerminalCredentials($paymentType, $order->getStoreId());

        return [(string)($credentials['terminal_id'] ?? ''), (string)($credentials['encryption_key'] ?? '')];
    }

    /**
     * REFERENCE values Payfast Gateway may return: checkout sends the increment id, the API appends "&api=true"
     *
     * @param Order $order
     *
     * @return array
     */
    private function getReferences(Order $order): array
    {
        $reference = (string)$order->getRealOrderId();

        return [$reference, $reference . '&api=true'];
    }

    /**
     * An amount as Payfast Gateway takes and returns it: a whole number of cents
     *
     * Payfast Gateway refuses an amount with leading zeros, so five cents is "5" and not "005".
     *
     * @param float|string|int|null $amount
     *
     * @return string
     */
    public function toCents(float|string|int|null $amount): string
    {
        return (string)(int)round((float)$amount * 100);
    }

    /**
     * REFERENCE the order's payment was started with, which a query to Payfast Gateway must repeat
     *
     * An order placed through the API is started with "&api=true" after the increment id, and that reference is
     * kept on the payment. Payfast Gateway refuses a query that names any other reference.
     *
     * @param Order $order
     *
     * @return string
     */
    public function getQueryReference(Order $order): string
    {
        $sent = (string)($order->getPayment()?->getAdditionalInformation(self::REFERENCE_KEY) ?? '');

        return in_array($sent, $this->getReferences($order), true) ? $sent : (string)$order->getRealOrderId();
    }

    /**
     * Put back a REFERENCE that the notify post split in two
     *
     * Payfast Gateway posts the notification without encoding its values, so the reference of an order placed through the
     * API ("<increment id>&api=true") arrives as REFERENCE=<increment id> and a field of its own, api=true. The
     * CHECKSUM is signed over the whole reference.
     *
     * @param array $data
     *
     * @return array
     */
    public function restoreReference(array $data): array
    {
        if (isset($data['REFERENCE'], $data['api'])
            && is_string($data['REFERENCE'])
            && is_string($data['api'])
            && !str_contains($data['REFERENCE'], '&')
        ) {
            $data['REFERENCE'] .= '&api=' . $data['api'];
            unset($data['api']);
        }

        return $data;
    }

    /**
     * Parse a Payfast Gateway query response string ("k=v&k=v") into an array.
     * Values are urldecoded so the CHECKSUM matches what Payfast Gateway signed.
     *
     * @param string $raw
     *
     * @return array
     */
    public function parseQueryResponse(string $raw): array
    {
        $parsed = [];
        foreach (explode('&', $raw) as $param) {
            $pr = explode('=', $param, 2);
            if (isset($pr[1])) {
                $parsed[$pr[0]] = urldecode($pr[1]);
            }
        }

        return $parsed;
    }

}
