<?php
/**
 * Plugin Name: easyCredit E2E lose session token
 * Description: Test fixture. Emulates a background request of the blocks checkout that loaded the session before
 * the order request stored the easyCredit token and saved it afterwards. Only answers requests that carry the
 * cookie below.
 */

if (!defined('ABSPATH')) {
    exit;
}

const EASYCREDIT_E2E_LOSE_SESSION_TOKEN_COOKIE = 'easycredit_e2e_lose_session_token';

add_action('wc_ajax_easycredit_e2e_lose_session_token', function () {
    if (empty($_COOKIE[EASYCREDIT_E2E_LOSE_SESSION_TOKEN_COOKIE]) || !WC()->session) {
        wp_send_json_error(null, 403);
    }

    $storage = WC()->session->get('wc_easycredit');
    WC()->session->set('wc_easycredit', null);
    wp_send_json_success(['had_token' => !empty($storage['token'])]);
});
