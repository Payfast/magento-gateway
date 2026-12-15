<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Block\Adminhtml\System\Config;

use Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;

/**
 * Dynamic rows for payment type terminal configuration
 */
class PaymentTypeTerminals extends AbstractFieldArray
{
    /**
     * @var PaymentTypeColumn
     */
    private $paymentTypeRenderer;

    /**
     * Prepare rendering the new field by adding all the needed columns
     */
    protected function _prepareToRender()
    {
        $this->addColumn('payment_type', [
            'label'    => __('Payment Type'),
            'renderer' => $this->getPaymentTypeRenderer(),
            'class'    => 'required-entry'
        ]);

        $this->addColumn('terminal_id', [
            'label' => __('Terminal ID'),
            'class' => 'required-entry validate-no-empty',
            'style' => 'width:150px'
        ]);

        $this->addColumn('encryption_key', [
            'label' => __('Encryption Key'),
            'class' => 'required-entry validate-no-empty',
            'style' => 'width:150px'
        ]);

        $this->_addAfter       = false;
        $this->_addButtonLabel = __('Add Payment Type Terminal');
    }

    /**
     * Prepare existing row data object
     *
     * @param DataObject $row
     *
     * @throws LocalizedException
     */
    protected function _prepareArrayRow(DataObject $row): void
    {
        $options = [];

        $paymentType = $row->getPaymentType();
        if ($paymentType !== null) {
            $options['option_' . $this->getPaymentTypeRenderer()->calcOptionHash($paymentType)] = 'selected="selected"';
        }

        $row->setData('option_extra_attrs', $options);
    }

    /**
     * Get payment type renderer
     *
     * @return PaymentTypeColumn
     * @throws LocalizedException
     */
    private function getPaymentTypeRenderer(): PaymentTypeColumn
    {
        if (!$this->paymentTypeRenderer) {
            $this->paymentTypeRenderer = $this->getLayout()->createBlock(
                PaymentTypeColumn::class,
                '',
                ['data' => ['is_render_to_js_template' => true]]
            );
        }

        return $this->paymentTypeRenderer;
    }
}
