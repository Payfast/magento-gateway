<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Block\Adminhtml\System\Config;

use Magento\Framework\View\Element\Html\Select;
use PayGate\PayWeb\Model\PaymentTypes;

/**
 * Payment type dropdown column for dynamic rows
 */
class PaymentTypeColumn extends Select
{
    /**
     * @var array
     */
    private array $paymentTypes = [
        'CC'            => 'Card',
        'BT'            => 'SiD Secure EFT',
        'EW-Zapper'     => 'Zapper',
        'EW-SnapScan'   => 'SnapScan',
        'EW-Mobicred'   => 'Mobicred',
        'EW-Momopay'    => 'MoMoPay',
        'EW-MasterPass' => 'ScanToPay',
        'EW-PayPal'     => 'PayPal',
        'EW-Samsungpay' => 'Samsung Pay',
        'CC-Applepay'   => 'Apple Pay',
        'CC-RCS'        => 'RCS'
    ];

    /**
     * Set "name" for <select> element
     *
     * @param string $value
     *
     * @return $this
     */
    public function setInputName($value)
    {
        return $this->setName($value);
    }

    /**
     * Set "id" for <select> element
     *
     * @param string $value
     *
     * @return $this
     */
    public function setInputId($value)
    {
        return $this->setId($value);
    }

    /**
     * Render block HTML
     *
     * @return string
     */
    public function _toHtml(): string
    {
        if (!$this->getOptions()) {
            $this->setOptions($this->getSourceOptions());
        }

        return parent::_toHtml();
    }

    /**
     * Get options for dropdown
     *
     * @return array
     */
    private function getSourceOptions(): array
    {
        $options = [
            ['label' => __('-- Select Payment Type --'), 'value' => '']
        ];

        foreach ($this->paymentTypes as $value => $label) {
            $options[] = ['label' => __($label), 'value' => $value];
        }

        return $options;
    }

    /**
     * Calculate option hash for selected value
     *
     * @param string $optionValue
     *
     * @return string
     */
    public function calcOptionHash($optionValue): string
    {
        return sprintf('%u', crc32($optionValue));
    }
}
