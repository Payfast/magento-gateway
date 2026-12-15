// noinspection JSCheckFunctionSignatures

/*
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */
/*browser:true*/
/*global define*/
define(
  [
    'uiComponent'
  ],
  function (Component) {
    'use strict'

    /**
     * The Payfast renderer is registered in js/model/payment/renderer-list-mixin.js, so it is there before the
     * checkout draws its payment methods. This component stays as the place the checkout layout hangs the method's
     * settings on.
     */
    return Component.extend({})
  }
)
