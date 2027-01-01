var config = {
    config: {
        mixins: {
            'Magento_Checkout/js/action/place-order': {
                'MageOS_Loyalty/js/model/refresh-total-mixin': true
            },
            'Magento_Checkout/js/action/set-payment-information-extended': {
                'MageOS_Loyalty/js/model/refresh-total-mixin': true
            }
        }
    }
};
