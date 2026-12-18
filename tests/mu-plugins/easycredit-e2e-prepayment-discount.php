<?php
/**
 * Plugin Name: easyCredit E2E prepayment discount
 * Description: Test fixture. Emulates a payment-method-dependent discount (e.g. a prepayment discount
 * from "Payment Gateway Based Fees") for requests that carry the cookie below. Without the cookie it does nothing.
 */

if (!defined('ABSPATH')) {
    exit;
}

const EASYCREDIT_E2E_PREPAYMENT_DISCOUNT_COOKIE = 'easycredit_e2e_prepayment_discount';

add_action('woocommerce_cart_calculate_fees', function ($cart) {
    if (empty($_COOKIE[EASYCREDIT_E2E_PREPAYMENT_DISCOUNT_COOKIE]) || !WC()->session) {
        return;
    }

    // Like the fee plugins, an unset method counts as the preselected one (prepayment).
    $chosen = (string) WC()->session->get('chosen_payment_method');
    if ($chosen !== '' && $chosen !== 'bacs') {
        return;
    }

    $cart->add_fee('Vorkasse-Rabatt', round(-0.02 * $cart->get_subtotal(), 2));
});
