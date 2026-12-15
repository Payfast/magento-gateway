/*
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */
/*browser:true*/
/*global define*/
define([], function () {
  'use strict'

  /**
   * Registers the Payfast renderer in the checkout's list of payment method renderers.
   *
   * It is done here, as the list is loaded, and not in a component of the checkout layout: the checkout draws each
   * payment method once, from the renderers registered at that moment. A layout component loads on its own time, and
   * when it loaded after the methods were drawn, Payfast was missing from the checkout for a cart that needs no
   * shipping (nothing refreshes the methods there).
   */
  return function (rendererList) {
    rendererList.push(
      {
        type: 'paygate',
        component: 'PayGate_PayWeb/js/view/payment/method-renderer/paygate-method'
      }
    )

    return rendererList
  }
})
