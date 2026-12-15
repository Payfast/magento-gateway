<?php
/** @noinspection PhpMissingFieldTypeInspection */

/** @noinspection PhpPropertyOnlyWrittenInspection */

/** @noinspection PhpUnused */

/*
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

// @codingStandardsIgnoreFile

namespace PayGate\PayWeb\Model;

use JetBrains\PhpStorm\Pure;
use Magento\Directory\Helper\Data;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository;
use Magento\Payment\Model\MethodInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Config model that is aware of all \PayGate\PayWeb payment methods
 * Works with Payfast Gateway-specific system configuration
 * @SuppressWarnings(PHPMD.ExcesivePublicCount)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
class Config extends AbstractConfig
{

    /**
     * @var Paygate this is a model which we will use.
     */
    const METHOD_CODE = 'paygate';

    /**
     * Core
     * data @var Data
     */
    protected Data $directoryHelper;

    /**
     * @var StoreManagerInterface
     */
    protected StoreManagerInterface $_storeManager;

    protected array $_supportedBuyerCountryCodes = ['ZA'];

    /**
     * Currency codes supported by Payfast Gateway methods
     * @var string[]
     */
    protected array $_supportedCurrencyCodes = ['USD', 'EUR', 'GBP', 'ZAR', 'BWP', 'NAD', 'KES', 'ZMW', 'MWK'];

    /**
     * @var LoggerInterface
     */
    protected LoggerInterface $_logger;

    /**
     * @var UrlInterface
     */
    protected UrlInterface $_urlBuilder;

    /**
     * @var Repository
     */
    protected Repository $_assetRepo;

    /**
     * @var ScopeConfigInterface
     */
    protected ScopeConfigInterface $scopeConfig;
    private $_supportedImageLocales;
    /**
     * @var EncryptorInterface
     */
    protected $encryptor;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        Data $directoryHelper,
        StoreManagerInterface $storeManager,
        LoggerInterface $logger,
        Repository $assetRepo,
        EncryptorInterface $encryptor
    ) {
        $this->_logger = $logger;
        parent::__construct($scopeConfig);
        $this->directoryHelper = $directoryHelper;
        $this->_storeManager   = $storeManager;
        $this->_assetRepo      = $assetRepo;
        $this->scopeConfig     = $scopeConfig;
        $this->encryptor       = $encryptor;

        $this->setMethod('paygate');
        $currentStoreId = $this->_storeManager->getStore()->getStoreId();
        $this->setStoreId($currentStoreId);
    }

    /**
     * Check whether method available for checkout or not
     * Logic based on merchant country, methods dependence
     *
     * @param string|null $methodCode
     *
     * @return bool
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    public function isMethodAvailable(?string $methodCode = null): bool
    {
        return parent::isMethodAvailable($methodCode);
    }

    /**
     * Return buyer country codes supported by Payfast Gateway
     *
     * @return string[]
     */
    public function getSupportedBuyerCountryCodes(): array
    {
        return $this->_supportedBuyerCountryCodes;
    }

    /**
     * Return merchant country code, use default country if it is not specified in General settings
     *
     * @return string
     */
    public function getMerchantCountry(): string
    {
        return $this->directoryHelper->getDefaultCountry($this->_storeId);
    }

    /**
     * Check whether method supported for specified country or not
     * Use $_methodCode and merchant country by default
     *
     * @param string|null $method
     * @param string|null $countryCode
     *
     * @return bool
     */
    public function isMethodSupportedForCountry(?string $method = null, ?string $countryCode = null): bool
    {
        if ($method === null) {
            $method = $this->getMethodCode();
        }

        if ($countryCode === null) {
            $countryCode = $this->getMerchantCountry();
        }

        return in_array($method, $this->getCountryMethods($countryCode));
    }

    /**
     * Return list of allowed methods for specified country iso code
     *
     * @param string|null $countryCode 2-letters iso code
     *
     * @return array
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     */
    public function getCountryMethods(?string $countryCode = null): array
    {
        $countryMethods = [
            'other' => [
                self::METHOD_CODE,
            ],

        ];
        if ($countryCode === null) {
            return $countryMethods;
        }

        return $countryMethods[$countryCode] ?? $countryMethods['other'];
    }

    /**
     * Get Payfast Gateway "mark" image URL
     *
     * @return string
     */
    public function getPaymentMarkImageUrl(): string
    {
        return $this->_assetRepo->getUrl('PayGate_PayWeb::images/payfast-logo.svg');
    }

    /**
     * Get "What Is Payfast Gateway" localized URL
     * Supposed to be used with "mark" as popup window
     *
     * @return string
     */
    public function getPaymentMarkWhatIsPaygate(): string
    {
        return 'Payfast Gateway Payment';
    }

    /**
     * Mapper from Payfast Gateway-specific payment actions to Magento payment actions
     *
     * @return string|null
     */
    public function getPaymentAction(): ?string
    {
        $paymentAction = null;
        $pre           = 'Payfast Gateway ' . __METHOD__ . ': ';
        $this->_logger->debug($pre . 'start');

        $action = $this->getValue('paymentAction');

        switch ($action) {
            case self::PAYMENT_ACTION_AUTH:
                $paymentAction = MethodInterface::ACTION_AUTHORIZE;
                break;
            case self::PAYMENT_ACTION_SALE:
                $paymentAction = MethodInterface::ACTION_AUTHORIZE_CAPTURE;
                break;
            case self::PAYMENT_ACTION_ORDER:
                $paymentAction = MethodInterface::ACTION_ORDER;
                break;
            default:
                $this->_logger->error(
                    "Payfast Gateway Config: payment action $action is not " . self::PAYMENT_ACTION_AUTH . ", "
                    . self::PAYMENT_ACTION_SALE . " or " . self::PAYMENT_ACTION_ORDER . "."
                );
        }

        $this->_logger->debug($pre . 'end, payment action: ' . $paymentAction);

        return $paymentAction;
    }

    /**
     * Check whether specified currency code is supported
     *
     * @param string $code
     *
     * @return bool
     */
    public function isCurrencyCodeSupported(string $code): bool
    {
        $supported = false;
        $pre       = 'Payfast Gateway ' . __METHOD__ . ': ';

        $this->_logger->debug($pre . "start, code: $code");

        if (in_array($code, $this->_supportedCurrencyCodes)) {
            $supported = true;
        }

        $this->_logger->debug($pre . "end, supported: $supported");

        return $supported;
    }

    public function getConfig(string $field, int|string|null $store_id = null)
    {
        $path       = "payment/paygate/$field";
        $storeScope = ScopeInterface::SCOPE_STORE;

        $value = $this->scopeConfig->getValue($path, $storeScope);

        if ($store_id) {
            $value = $this->scopeConfig->getValue($path, $storeScope, $store_id);
        }

        return $value;
    }

    /**
     * Check isVault condition
     **/
    public function isVault()
    {
        return $this->getConfig('paygate_cc_vault_active');
    }

    /**
     * Get payment types
     **/
    public function getPaymentTypes()
    {
        return $this->getConfig('enable_payment_types');
    }

    /**
     * Check Payment Types Enabled in admin or not
     **/
    public function isEnabledPaymentTypes()
    {
        return $this->getConfig('paygate_pay_method_active');
    }

    /**
     * Check Force Payment Type Enabled in admin or not
     **/
    public function isForcePaymentType()
    {
        return $this->getConfig('paygate_force_payment_type');
    }

    /**
     * Check is test mode or live
     **/
    public function isTestMode(): bool
    {
        if ($this->getConfig('test_mode') == '1') {
            return true;
        }

        return false;
    }

    /**
     * Get Encryption key from configuration
     **/
    public function getEncryptionKey(int|string|null $store_id = null): string
    {
        $encryptionKey = $this->getConfig('encryption_key');
        if ($store_id) {
            $encryptionKey = $this->getConfig('encryption_key', $store_id);
        }
        $encryptionKey = $this->encryptor->decrypt($encryptionKey);
        if ($this->isTestMode()) {
            $encryptionKey = 'secret';
        }

        return $encryptionKey;
    }

    /**
     * Get Payfast Gateway ID from configuration
     **/
    public function getPaygateId(int|string|null $store_id = null): string
    {
        $paygateId = trim($this->getConfig('paygate_id'));
        if ($store_id) {
            $paygateId = trim($this->getConfig('paygate_id', $store_id));
        }

        if ($this->isTestMode()) {
            $paygateId = '10011072130';
        }

        return $paygateId;
    }

    /**
     * Get Payfast Gateway ID from configuration
     **/
    public function getEnableLogging(): string
    {
        return trim($this->getConfig('enable_logging'));
    }

    /**
     * Get payment type terminal configurations
     *
     * @param int|null $store_id
     *
     * @return array
     **/
    public function getPaymentTypeTerminals(int|string|null $store_id = null): array
    {
        $config = $this->getConfig('payment_type_terminals');
        if ($store_id) {
            $config = $this->getConfig('payment_type_terminals', $store_id);
        }

        if (empty($config)) {
            return [];
        }

        if (is_array($config)) {
            return $config;
        }

        try {
            $decoded = json_decode($config, true);

            return is_array($decoded) ? $decoded : [];
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Get terminal credentials for a specific payment type
     *
     * @param string $paymentType
     * @param int|null $store_id
     *
     * @return array ['terminal_id' => string, 'encryption_key' => string]
     **/
    public function getTerminalCredentials(string $paymentType, int|string|null $store_id = null): array
    {
        $paymentTypeTerminals = $this->getPaymentTypeTerminals($store_id);

        foreach ($paymentTypeTerminals as $config) {
            if (isset($config['payment_type']) && trim((string)$config['payment_type']) === trim($paymentType)) {
                $terminalId    = $config['terminal_id'] ?? '';
                $encryptionKey = $config['encryption_key'] ?? '';

                if (!empty($terminalId) && !empty($encryptionKey)) {
                    if (strpos($encryptionKey, '0:') === 0 || strpos($encryptionKey, '1:') === 0) {
                        $encryptionKey = $this->encryptor->decrypt($encryptionKey);
                    }

                    return [
                        'terminal_id'    => $terminalId,
                        'encryption_key' => $encryptionKey
                    ];
                }
            }
        }

        if ($this->isTestMode()) {
            return [
                'terminal_id'    => '10011072130',
                'encryption_key' => 'secret'
            ];
        }

        return [
            'terminal_id'    => $this->getPaygateId($store_id),
            'encryption_key' => $this->getEncryptionKey($store_id)
        ];
    }

    /**
     * Check whether specified locale code is supported. Fallback to en_US
     *
     * @param string|null $localeCode
     *
     * @return string
     */
    protected function _getSupportedLocaleCode(?string $localeCode = null): string
    {
        if (!$localeCode || !in_array($localeCode, $this->_supportedImageLocales)) {
            return 'en_US';
        }

        return $localeCode;
    }

    /**
     * _mapPayGateFieldset
     * Map Payfast Gateway config fields
     *
     * @param string $fieldName
     *
     * @return string|null
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    protected function _mapPayGateFieldset(string $fieldName): ?string
    {
        return "payment/$this->_methodCode/$fieldName";
    }

    /**
     * Map any supported payment method into a config path by specified field name
     *
     * @param string $fieldName
     *
     * @return string|null
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    #[Pure]
    protected function _getSpecificConfigPath(string $fieldName): ?string
    {
        return $this->_mapPayGateFieldset($fieldName);
    }
}
