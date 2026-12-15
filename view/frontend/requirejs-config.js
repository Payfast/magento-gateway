/*
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */
// noinspection JSUnusedGlobalSymbols
var config = {
  config: {
    mixins: {
      'Magento_Checkout/js/model/payment/renderer-list': {
        'PayGate_PayWeb/js/model/payment/renderer-list-mixin': true
      }
    }
  }
}
