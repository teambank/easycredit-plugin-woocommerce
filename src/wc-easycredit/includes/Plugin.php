<?php
/*
 * (c) NETZKOLLEKTIV GmbH <kontakt@netzkollektiv.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Netzkollektiv\EasyCredit;

use Teambank\EasyCreditApiV3 as ApiV3;
use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;

class Plugin
{
    const META_KEY_TRANSACTION_ID = 'easycredit-transaction-id';
    const META_KEY_INTEREST_AMOUNT = 'easycredit-interest-amount';
    const META_KEY_TOKEN = 'easycredit-token';
    const META_KEY_STORAGE_BACKUP = '_easycredit_storage_backup';

    public $id;

    private $file;

    private $plugin_path;

    public $plugin_url;

    private $rewrite_rules = [
        'easycredit/(cancel)/?' => 'index.php?easycredit_action=$matches[1]',
        'easycredit/(express)/?' => 'index.php?easycredit_action=$matches[1]',
        'easycredit/(return)/?' => 'index.php?easycredit_action=$matches[1]'
    ];

    private $integration;

    public $express_checkout;

    public $infoPage;
    private $paymentGateways;

    public function __construct($file)
    {
        $this->id = WC_EASYCREDIT_ID;
        $this->file = $file;

        $this->plugin_path = trailingslashit(plugin_dir_path($this->file));
        $this->plugin_url = trailingslashit(plugin_dir_url($this->file));
    }

    public function run()
    {
        // Ensure WooCommerce is loaded before proceeding
        if (!class_exists('WooCommerce')) {
            return;
        }

        $plugin = $this;

        $this->integration = $integration = new Integration(
            $plugin
        );

        // Initialize compatibility checks
        new Compatibility($plugin);
        $fieldProvider = new Config\FieldProvider();

        $this->paymentGateways = [];
        foreach (['Ratenkauf', 'Rechnung'] as $method) {
            $class = 'Netzkollektiv\\EasyCredit\\Gateway\\' . $method;
            $this->paymentGateways[$method] = new $class(
                $plugin,
                $integration,
                $fieldProvider
            );
        }
        $configGeneralSection = new Config\General(
            $fieldProvider
        );
        $sectionsRenderer = new Config\SectionsRenderer(
            $configGeneralSection,
            $this->paymentGateways
        );

        new Admin\RestApi(
            $plugin,
            $integration
        );

        new Api\CheckoutRestApi($integration);

        if (!is_admin()) {
            new Widget\Product(
                $plugin,
                $this->paymentGateways
            );
            new Widget\ProductListing(
                $plugin,
                $this->paymentGateways
            );
            new Widget\Cart(
                $plugin,
                $this->paymentGateways
            );
            $this->express_checkout = new ExpressCheckout(
                $plugin,
                $integration,
                $this->paymentGateways
            );
            new Marketing\Components(
                $plugin,
                $this->paymentGateways['Ratenkauf']
            );

            $this->infoPage = new Pages\InfoPage();
        }

        if (is_admin()) {
            new Admin\RequirementsChecker($plugin);
            new Admin\OrderManagement(
                $plugin,
                $integration
            );
            new Marketing\Blocks($plugin);
        }

        add_filter('woocommerce_payment_gateways', [$this, 'payment_gateways']);
        add_filter('woocommerce_available_payment_gateways', [$this, 'filter_available_payment_gateways']);

        add_action('admin_enqueue_scripts', [$this, 'enqueue_backend_resources']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend_resources']);
        add_action('woocommerce_admin_order_data_after_shipping_address', [$this, 'prevent_shipping_address_change'], 10, 1);

        add_action('admin_post_wc_easycredit_verify_credentials', [$this, 'verify_credentials']);
        add_filter('plugin_action_links_' . plugin_basename($this->file), [$this, 'plugin_links']);


        add_action('init', [$this, 'add_rewrite_rules']);
        add_action('admin_init', [$this, 'check_rewrite_rules']);
        add_action('template_redirect', [$this, 'handle_controller']);

        add_action('woocommerce_blocks_loaded', [$this, 'woocommerce_block_support']);
        add_filter('woocommerce_cart_hash', [$this, 'filter_cart_hash'], 10, 2);
    }

    /**
     * Filter cart hash to exclude interest amount when easyCredit is selected.
     * This prevents WooCommerce from creating a new order when the customer returns
     * from the payment gateway with the interest fee added.
     */
    public function filter_cart_hash($hash, $cart_session)
    {
        if (!WC()->cart || !WC()->session || !$cart_session) {
            return $hash;
        }

        $chosen_payment_method = WC()->session->get('chosen_payment_method');
        if (!$chosen_payment_method || !$this->is_easycredit_method($chosen_payment_method)) {
            return $hash;
        }

        $interest_amount = $this->integration->storage()->get('interest_amount');
        if ($interest_amount === null || $interest_amount <= 0) {
            return $hash;
        }

        // Recalculate hash without the interest fee
        $total = WC()->cart->get_total('edit') - $interest_amount;
        $total = wc_format_decimal($total, wc_get_price_decimals());

        return md5(wp_json_encode($cart_session) . $total);
    }

    public function woocommerce_block_support()
    {
        if (class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
            require_once dirname($this->file) . '/includes/Methods/Ratenkauf.php';
            require_once dirname($this->file) . '/includes/Methods/Rechnung.php';

            $plugin = $this;
            add_action('woocommerce_blocks_payment_method_type_registration', function (\Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry) use ($plugin) {
                $container = \Automattic\WooCommerce\Blocks\Package::container();

                $container->register(\Netzkollektiv\EasyCredit\Methods\Ratenkauf::class, function () use ($plugin) {
                    return new \Netzkollektiv\EasyCredit\Methods\Ratenkauf($plugin->file, $plugin->integration);
                });
                $payment_method_registry->register(
                    $container->get(\Netzkollektiv\EasyCredit\Methods\Ratenkauf::class)
                );

                $container->register(\Netzkollektiv\EasyCredit\Methods\Rechnung::class, function () use ($plugin) {
                    return new \Netzkollektiv\EasyCredit\Methods\Rechnung($plugin->file, $plugin->integration);
                });
                $payment_method_registry->register(
                    $container->get(\Netzkollektiv\EasyCredit\Methods\Rechnung::class)
                );
            }, 5);

            woocommerce_store_api_register_payment_requirements(array('data_callback' => function () use ($plugin): array {
                $requirements = array();
                // Check if easycredit summary/paymentPlan is set
                if ($plugin->integration && $plugin->integration->storage()) {
                    $summary = $plugin->integration->storage()->get('summary');
                    if (!empty($summary)) {
                        $requirements[] = 'easycredit_selection';
                    }
                }
                return $requirements;
            }));
        }
    }

    public function maybe_run()
    {
        // Declare HPOS and Blocks compatibility
        add_action('before_woocommerce_init', [$this, 'declare_woocommerce_compatibility']);

        add_action('plugins_loaded', [$this, 'run']);
        add_action('init', [$this, 'load_textdomain']);

        add_action('admin_init', [$this, 'apply_migrations']);

        register_activation_hook($this->file, [$this, 'activate']);
        register_deactivation_hook($this->file, [$this, 'deactivate']);
        register_uninstall_hook(__FILE__, 'uninstall');

        add_action('wpmu_new_blog', [$this, 'activate_new_blog'], 10, 6);
    }

    public function declare_woocommerce_compatibility()
    {
        if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', $this->file, true);
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', $this->file, true);
        }
    }

    public function activate_new_blog($blog_id, $user_id, $domain, $path, $site_id, $meta)
    {
        if (!function_exists('is_plugin_active_for_network')) {
            require_once(\ABSPATH . '/wp-admin/includes/plugin.php');
        }
        if (is_plugin_active_for_network(plugin_basename($this->file))) {
            switch_to_blog($blog_id);
            $this->activate_single_site();
            restore_current_blog();
        }
    }

    public function activate($network_wide)
    {
        $this->add_rewrite_rules();
        flush_rewrite_rules();

        if (is_multisite() && $network_wide) {
            global $wpdb;

            foreach ($wpdb->get_col("SELECT blog_id FROM {$wpdb->blogs}") as $blog_id) {
                switch_to_blog($blog_id);
                $this->activate_single_site();
                restore_current_blog();
            }
        } else {
            $this->activate_single_site();
        }
    }

    public function deactivate()
    {
        // nothing to do here currently
    }

    public static function uninstall()
    {
        // nothing to do here currently
    }

    public function add_rewrite_rules()
    {
        add_rewrite_tag('%easycredit_action%', '([^/]+)');
        foreach ($this->rewrite_rules as $regex => $query) {
            add_rewrite_rule($regex, $query, 'top');
        }
    }

    public function check_rewrite_rules()
    {
        $flush = false;
        $rules = get_option('rewrite_rules');
        foreach ($this->rewrite_rules as $regex => $query) {
            if (!isset($rules[$regex])) {
                $flush = true;
            }
        }

        if ($flush) {
            flush_rewrite_rules();
        }
    }

    public function get_method_by_payment_type($paymentType)
    {
        if (!is_string($paymentType)) {
            return false;
        }

        $matches = array_filter($this->paymentGateways, function ($gateway) use ($paymentType) {
            return str_replace('_PAYMENT', '', $paymentType) === str_replace('_PAYMENT', '', $gateway->PAYMENT_TYPE);
        });

        return $matches ? current($matches) : false;
    }

    public function get_payment_type_by_method($method)
    {
        $method = current(array_filter($this->paymentGateways, function ($gateway) use ($method) {
            return $method === $gateway->id;
        }));
        if ($method) {
            return $method->PAYMENT_TYPE;
        }
    }

    public function get_enabled_payment_methods()
    {
        return array_filter($this->paymentGateways, function ($gateway) {
            return $gateway->get_option('enabled') === 'yes';
        });
    }

    public function payment_gateways($gateways)
    {
        foreach ($this->paymentGateways as $payment_gateway) {
            $gateways[] = $payment_gateway;
        }
        return $gateways;
    }

    public function filter_available_payment_gateways($available_gateways)
    {
        // Only filter on frontend, not in admin
        if (is_admin()) {
            return $available_gateways;
        }

        // Check if summary is in storage
        $summary = $this->integration->storage()->get('summary');
        if (empty($summary)) {
            return $available_gateways;
        }

        // Get the chosen payment method from session
        if (!WC()->session) {
            return $available_gateways;
        }

        $chosen_payment_method = WC()->session->get('chosen_payment_method');

        // If an easycredit method is selected, filter to only show that method
        if ($chosen_payment_method && $this->is_easycredit_method($chosen_payment_method)) {
            // Check if the chosen method exists in available gateways
            if (isset($available_gateways[$chosen_payment_method])) {
                // Keep only the selected easycredit gateway
                return [$chosen_payment_method => $available_gateways[$chosen_payment_method]];
            }
        }

        return $available_gateways;
    }

    public function get_option($option_key, $default_value = false)
    {
        $options = get_option('woocommerce_easycredit_settings', $default_value);
        if (isset($options[$option_key])) {
            return $options[$option_key];
        }
        return '';
    }

    public function handle_controller()
    {
        global $wp_query;

        $action = $wp_query->get('easycredit_action');
        if (!empty($action)) {
            if (method_exists($this, $action . 'Action')) {
                $this->{$action . 'Action'}();
            }
        }
    }

    public function get_transient($name)
    {
        return ($this->get_option('debug')) ? false : get_transient($name);
    }

    public function expressAction()
    {
        $postData = [];
        if (isset($_POST['post_data'])) {
            parse_str($_POST['post_data'], $postData);
        } else {
            $postData = $_POST;
        }

        $params = (isset($_REQUEST['easycredit']) && is_array($_REQUEST['easycredit'])) ? $_REQUEST['easycredit'] : [];
        if (isset($params['paymentType'])) {
            $gateway = $this->get_method_by_payment_type($params['paymentType']);
            if (!$gateway || !function_exists('WC') || !WC()->session) {
                $this->handleError(__('The selected easyCredit payment method is not available.', 'wc-easycredit'));
                return;
            }
            WC()->session->set('chosen_payment_method', $gateway->id);
        }

        try {
            try {
                // A previous transaction's interest would be added to the cart again
                // and end up in the amount of the new transaction.
                $this->integration->checkout()->clear();
                $this->integration->storage()
                    ->set('express', true);

                // The stored cart totals still contain the fees of the payment method
                // chosen before, e.g. a prepayment discount. Without recalculating,
                // the transaction is authorized for that amount and expires on return.
                if (WC()->cart) {
                    WC()->cart->calculate_totals();
                }

                $quote = $this->integration->quote_builder()->build();

                $checkout = $this->integration->checkout();
                $checkout->start($quote);

                wp_redirect($checkout->getRedirectUrl());
                exit;
            } catch (ApiV3\ApiException $e) {
                if ($e->getResponseObject() instanceof ApiV3\Model\ConstraintViolation) {
                    $error = 'easyCredit: ';
                    foreach ($e->getResponseObject()->getViolations() as $violation) {
                        $error .= $violation->getMessageDE() ? $violation->getMessageDE() :  $violation->getMessage();
                    }
                    throw new \Exception($error);
                }
                throw $e;
            }
        } catch (\Exception $e) {
            $this->integration->storage()
                ->set('express', false);

            $this->handleError($e->getMessage());
        }
    }


    public function returnAction()
    {
        try {
            $checkout = $this->integration->checkout();

            if (!$checkout->isInitialized()) {
                Gateway\GatewayAbstract::restore_storage_from_pending_order($this->integration);
            }

            if (!$checkout->isInitialized()) {
                throw new \Exception(__('Transaction not initialized', 'wc-easycredit'));
            }

            // Load transaction to get payment details (this also sets the summary in storage)
            $transaction = $checkout->loadTransaction();
            if (!$checkout->isApproved()) {
                throw new \Exception(__('Transaction not approved', 'wc-easycredit'));
            }

            // Handle express checkout - create order if needed
            if ($this->integration->storage()->get('express')) {
                // For express checkout, create order from transaction
                if ($this->express_checkout) {
                    $this->express_checkout->import_data_from_transaction($transaction);
                }
            }

            // Set payment method based on transaction
            $gateway = $this->get_method_by_payment_type($transaction->getTransaction()->getPaymentType());
            $gateway_id = $gateway ? $gateway->id : null;

            // Set chosen payment method in session for WooCommerce to recognize it
            if ($gateway_id && WC()->session) {
                WC()->session->set('chosen_payment_method', $gateway_id);
            }

            // Where to send the customer: order payment page or checkout (set once).
            $order_pay_url = $this->integration->storage()->get('order_pay_url');
            $is_order_pay = !empty($order_pay_url);

            // Always add the interest fee when returning from the payment page.
            $interest_amount = $this->integration->storage()->get('interest_amount');
            if ($interest_amount !== null && (float) $interest_amount > 0) {
                if ($is_order_pay) {
                    $order_id = Gateway\GatewayAbstract::get_pending_order_id();
                    if ($order_id) {
                        $order = wc_get_order($order_id);
                        if ($order) {
                            InterestFeeHandler::add_to_order($order, (float) $interest_amount);
                        }
                    }
                } elseif (WC()->cart) {
                    WC()->cart->calculate_fees();
                    WC()->cart->calculate_shipping();
                    WC()->cart->calculate_totals();
                }
            }

            $redirect_url = $is_order_pay ? $order_pay_url : wc_get_checkout_url();
            wp_safe_redirect($redirect_url);
            exit;
        } catch (\Exception $e) {
            $this->handleError($e->getMessage());
        }
    }

    /*
     * add notice, redirect to cart / cancel order and clear easycredit storage 
     **/
    public function handleError($message)
    {
        $this->integration->logger()->error($message);
        wc_add_notice(__($message, 'wc-easycredit'), 'error');
        $this->integration->checkout()->clear();
        wp_safe_redirect(wc_get_page_permalink('cart'));
        exit;
    }

    public function activate_single_site()
    {
        require_once(\WC_ABSPATH . 'includes/admin/wc-admin-functions.php');

        $pages = array_merge(
            Pages\InfoPage::get_page_data(),
        );
        foreach ($pages as $key => $page) {
            wc_create_page(
                esc_sql($page['name']),
                $key,
                $page['title'],
                $page['content']
            );
        }

        delete_transient('woocommerce_cache_excluded_uris');
    }

    public function load_textdomain()
    {
        load_plugin_textdomain(
            'wc-easycredit',
            false,
            basename(dirname($this->file)) . '/languages/'
        );
    }

    public function load_template($tpl, $data = [])
    {
        foreach ($data as $k => $v) {
            set_query_var($k, $v);
        }

        $template = $this->plugin_path . '/templates/' . $tpl . '.php';

        $_template = locate_template($tpl . '.php');
        if ($_template) {
            $template = $_template;
        }
        load_template($template, false);
    }

    public function add_module_module_attribute($tag, $handle, $src)
    {
        if ($handle === 'easycredit-components-module') {
            $src = remove_query_arg('ver', $src);
            return '<script type="module" src="' . esc_url($src) . '"></script>';
        }
        return $tag;
    }

    public function enqueue_easycredit_components()
    {
        wp_register_script('easycredit-components-module', 'https://ratenkauf.easycredit.de/api/resource/webcomponents/v3/easycredit-components/easycredit-components.esm.js', [], '1.0', ['strategy'  => 'async', 'in_footer' => true]);
        wp_enqueue_script('easycredit-components-module');
        add_filter('script_loader_tag', [$this, 'add_module_module_attribute'], 10, 3);
    }

    public function enqueue_frontend_resources($hook)
    {
        $this->enqueue_easycredit_components();

        wp_enqueue_script(
            'wc_easycredit_js',
            $this->plugin_url . 'modules/frontend/build/index.js',
            ['jquery'],
            WC_EASYCREDIT_VERSION,
            true
        );
        wp_localize_script('wc_easycredit_js', 'wcEasycreditCheckout', [
            'validationUrl' => rest_url('easycredit/v1/checkout-validation'),
        ]);
        wp_enqueue_style(
            'wc_easycredit_css',
            $this->plugin_url . 'modules/frontend/build/styles.css'
        );
    }

    public function enqueue_backend_resources($hook)
    {
        $this->enqueue_easycredit_components();

        wp_enqueue_script(
            'wc_easycredit_js',
            $this->plugin_url . 'modules/backend/build/index.js',
            ['jquery'],
            '1.1'
        );

        wp_localize_script('wc_easycredit_js', 'wc_easycredit_config', [
            'url' => admin_url('admin-post.php'),
            'nonce' => wp_create_nonce('wc_easycredit_verify_credentials'),
        ]);

        wp_enqueue_style(
            'wc_easycredit_css',
            $this->plugin_url . 'modules/backend/build/styles.css'
        );
        wp_enqueue_media();

        // Get method activation status and pass to JS to be used in HTML intro (conditional display)
        $methods_status = [];
        foreach ($this->paymentGateways as $gateway) {
            $methods_status[$gateway->id] = $gateway->get_option('enabled');
        }
        wp_localize_script('wc_easycredit_js', 'ecMethodsStatus', $methods_status);
    }

    public function prevent_shipping_address_change($order)
    {
        if (!$this->is_easycredit_method($order->get_payment_method())) {
            return;
        }

        echo "
            <p>" . __('The shipping address cannot be subsequently changed with easyCredit.', 'wc-easycredit') . "</p>
            <script>
            jQuery('#order_data .order_data_column_container .order_data_column h3:contains(\"" . esc_html__('Shipping', 'woocommerce') . "\") a.edit_address').hide();
            </script>
        ";
    }

    public function verify_credentials()
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json([
                'status' => false,
                'msg' => __('You are not allowed to verify easyCredit credentials.', 'wc-easycredit'),
            ], 403);
        }

        $nonce = (isset($_POST['_ajax_nonce']) && is_string($_POST['_ajax_nonce']))
            ? sanitize_text_field(wp_unslash($_POST['_ajax_nonce']))
            : '';
        if (!wp_verify_nonce($nonce, 'wc_easycredit_verify_credentials')) {
            wp_send_json([
                'status' => false,
                'msg' => __('The request could not be verified.', 'wc-easycredit'),
            ], 403);
        }

        $status = [
            'status' => true,
            'msg' => __('Credentials are valid! Your can now offer easyCredit payment in your store.', 'wc-easycredit'),
        ];

        $error = $this->check_credentials(
            $this->posted_credential('api_key'),
            $this->posted_credential('api_token'),
            $this->posted_credential('api_signature')
        );
        if ($error) {
            $status = [
                'status' => false,
                'msg' => strip_tags($error),
            ];
        }

        wp_send_json($status);
    }

    protected function posted_credential($key): string
    {
        if (!isset($_POST[$key]) || !is_string($_POST[$key])) {
            return '';
        }

        return sanitize_text_field(wp_unslash($_POST[$key]));
    }

    public function check_credentials($apiKey, $apiToken, $apiSignature = null)
    {
        if (!empty($apiKey) && !empty($apiToken)) {
            try {
                try {
                    $this->integration->checkout()->verifyCredentials($apiKey, $apiToken, $apiSignature);
                } catch (ApiV3\Integration\ApiCredentialsInvalidException $e) {
                    $settingsUri = admin_url('admin.php?page=wc-settings&tab=checkout&section=easycredit');
                    return implode(' ', [
                        __('easyCredit payment credentials are not valid.', 'wc-easycredit'),
                        sprintf(__('Please go to <a href="%s">plugin settings</a> and correct API Key and API Token.', 'wc-easycredit'), $settingsUri),
                    ]);
                } catch (ApiV3\Integration\ApiCredentialsNotActiveException $e) {
                    return __('Your credentials are valid, but your account has not been activated yet.', 'wc-easycredit');
                } catch (ApiV3\ApiException $e) {
                    if ($e->getResponseObject() instanceof ApiV3\Model\ConstraintViolation) {
                        $messages = [];
                        foreach ($e->getResponseObject()->getViolations() as $violation) {
                            $messages[] = implode(': ', [$violation->getField(), $violation->getMessage()]);
                        }
                        return implode(' ', [
                            __('easyCredit payment credentials are not valid.', 'wc-easycredit'),
                            sprintf(__('An error occured while checking your credentials: %s', 'wc-easycredit'), implode(', ', $messages)),
                        ]);
                    }
                    throw $e;
                }
            } catch (\Exception $e) {
                error_log($e->getMessage());
                return sprintf(__('An error occured while checking your credentials: %s', 'wc-easycredit'), $e->getMessage());
            }
        } else {
            return __('Please enter your credentials to use the easyCredit payment plugin in the <a href="%s">plugin settings</a>.', 'wc-easycredit');
        }
    }

    public function plugin_links($links)
    {
        $plugin_links = [
            '<a href="' . admin_url('admin.php?page=wc-settings&tab=checkout&section=easycredit') . '">' . __('Settings', 'wc-easycredit') . '</a>',
        ];
        return array_merge($plugin_links, $links);
    }

    public function apply_migrations()
    {
        global $wpdb;

        foreach (new \DirectoryIterator(__DIR__ . '/../migrations') as $fileInfo) {
            if ($fileInfo->getExtension() !== 'php') {
                continue;
            }

            if (is_multisite()) {
                foreach ($wpdb->get_col("SELECT blog_id FROM {$wpdb->blogs}") as $blog_id) {
                    switch_to_blog($blog_id);
                    $this->migrate($fileInfo);
                    restore_current_blog();
                }
            } else {
                $this->migrate($fileInfo);
            }
        }
    }

    protected function migrate($fileInfo)
    {
        $migrationId = $fileInfo->getBasename('.' . $fileInfo->getExtension());
        if (!preg_match('/^\d+?-(.+?)$/', $migrationId, $matches)) {
            return;
        }
        list($time, $slug) = $matches;

        if (!get_transient($slug)) {
            require_once $fileInfo->getPathname();
            set_transient($slug, true);
        }
    }

    public function is_easycredit_method($method)
    {
        return strncmp($method, $this->id, strlen($this->id)) === 0;
    }

    public function integration(): Integration
    {
        return $this->integration;
    }
}
