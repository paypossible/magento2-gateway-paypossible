define(
    [
        'uiComponent',
        'Magento_Checkout/js/model/payment/renderer-list'
    ],
    function (
        Component,
        rendererList
    ) {
        'use strict';
        rendererList.push(
            {
                type: 'paypossible',
                component: 'PayPossible_PaymentGateway/js/view/payment/method-renderer/paypossible'
            }
        );
        return Component.extend({});
    }
);