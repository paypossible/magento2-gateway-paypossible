
define(
    [
        'Magento_Checkout/js/view/payment/default',
        'Magento_Checkout/js/action/redirect-on-success'
    ],
    function (Component, redirectOnSuccessAction) {
        'use strict';

        return Component.extend({
            defaults: {
                template: 'PayPossible_PaymentGateway/payment/paypossible'
            },
            // This method is called when the customer selects this payment method and submits the order
            afterPlaceOrder: function () {
                // Redirect to PayPossible to complete the purchase
                window.location.replace(window.checkoutConfig.payment.paypossible.redirectUrl);
            }
        });
    }
);