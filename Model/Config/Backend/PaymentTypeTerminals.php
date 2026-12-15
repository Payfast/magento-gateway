<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value as ConfigValue;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Backend model for payment type terminals - handles serialization and encryption
 */
class PaymentTypeTerminals extends ConfigValue
{
    /**
     * @var Json
     */
    protected Json $serializer;

    /**
     * @var EncryptorInterface
     */
    protected EncryptorInterface $encryptor;

    /**
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param Json $serializer
     * @param EncryptorInterface $encryptor
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param array $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        Json $serializer,
        EncryptorInterface $encryptor,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->serializer = $serializer;
        $this->encryptor  = $encryptor;
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /**
     * Prepare data before save
     *
     * @return $this
     */
    public function beforeSave()
    {
        $value = $this->getValue();

        if (is_array($value)) {
            unset($value['__empty']);

            $paymentTypes = [];
            foreach ($value as $key => $row) {
                if (isset($row['payment_type'])) {
                    if (in_array($row['payment_type'], $paymentTypes)) {
                        throw new \Magento\Framework\Exception\LocalizedException(
                            __("Duplicate payment types are not allowed.")
                        );
                    }
                    $paymentTypes[] = $row['payment_type'];
                }
                if (isset($row['encryption_key']) && !empty($row['encryption_key'])) {
                    if (strpos($row['encryption_key'], '0:') !== 0 && strpos($row['encryption_key'], '1:') !== 0) {
                        $value[$key]['encryption_key'] = $this->encryptor->encrypt($row['encryption_key']);
                    }
                }
            }

            $this->setValue($this->serializer->serialize($value));
        }

        return parent::beforeSave();
    }

    /**
     * Process data after load
     *
     * @return $this
     */
    protected function _afterLoad()
    {
        $value = $this->getValue();

        if ($value && is_string($value)) {
            try {
                $decoded = $this->serializer->unserialize($value);
                if (is_array($decoded)) {
                    foreach ($decoded as $key => $row) {
                        if (isset($row['encryption_key']) && !empty($row['encryption_key'])) {
                            $decoded[$key]['encryption_key'] = $this->encryptor->decrypt($row['encryption_key']);
                        }
                    }
                    $this->setValue($decoded);
                }
            } catch (\Exception $e) {
                $this->setValue([]);
            }
        }

        return parent::_afterLoad();
    }
}
