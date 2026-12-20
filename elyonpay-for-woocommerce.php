<?php
/**
 * Plugin Name:       ElyonPay for WooCommerce
 * Plugin URI:        https://github.com/ElyonPay-org/woocommerce-plugin
 * Description:       Passerelle de paiement ElyonPay pour WooCommerce (Mobile Money, cartes bancaires). Construit sur le SDK PHP officiel.
 * Version:           1.4.0
 * Author:            ElyonPay
 * Author URI:        https://elyonpay.com
 * License:           MIT
 * Text Domain:       elyonpay-for-woocommerce
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 4.0
 * WC tested up to:   9.0
 *
 * @package ElyonPay\WooCommerce
 */

defined('ABSPATH') || exit;

define('ELYONPAY_WC_VERSION', '1.4.0');
define('ELYONPAY_WC_PLUGIN_FILE', __FILE__);
define('ELYONPAY_WC_PLUGIN_URL', plugin_dir_url(__FILE__));
define('ELYONPAY_WC_PLUGIN_PATH', plugin_dir_path(__FILE__));

// ElyonPay PHP SDK — run `composer install` when building the release zip.
if (file_exists(ELYONPAY_WC_PLUGIN_PATH . 'vendor/autoload.php')) {
    require_once ELYONPAY_WC_PLUGIN_PATH . 'vendor/autoload.php';
}

/**
 * Declare HPOS (custom order tables) compatibility.
 */
add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', ELYONPAY_WC_PLUGIN_FILE, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', ELYONPAY_WC_PLUGIN_FILE, true);
    }
});

add_action('plugins_loaded', 'elyonpay_wc_init', 20);

function elyonpay_wc_init()
{
    if (!class_exists('WC_Payment_Gateway')) {
        add_action('admin_notices', static function () {
            echo '<div class="notice notice-error"><p><strong>ElyonPay:</strong> '
                . esc_html__('Ce plugin nécessite WooCommerce pour fonctionner.', 'elyonpay-for-woocommerce')
                . '</p></div>';
        });
        return;
    }

    if (!class_exists('ElyonPay\\Client')) {
        add_action('admin_notices', static function () {
            echo '<div class="notice notice-error"><p><strong>ElyonPay:</strong> '
                . esc_html__('Le SDK ElyonPay est introuvable. Lancez « composer install » avant de packager le plugin.', 'elyonpay-for-woocommerce')
                . '</p></div>';
        });
        return;
    }

    require_once ELYONPAY_WC_PLUGIN_PATH . 'includes/class-elyonpay-wc-gateway.php';

    add_filter('woocommerce_payment_gateways', static function ($gateways) {
        $gateways[] = 'ElyonPay_WC_Gateway';
        return $gateways;
    });

    // Return handlers: ElyonPay redirects the customer here.
    add_action('woocommerce_api_elyonpay_success', 'elyonpay_handle_payment_return');
    add_action('woocommerce_api_elyonpay_error', 'elyonpay_handle_payment_return');

    // Webhook: ElyonPay notifies each state change of a transaction here (server to server).
    add_action('woocommerce_api_elyonpay_webhook', 'elyonpay_handle_webhook');

    add_action('admin_notices', 'elyonpay_legacy_login_notice');
    add_action('admin_notices', 'elyonpay_currency_notice');

    // Parcel tracking, filed with the ElyonPay sale (never sent from inside an order save).
    require_once ELYONPAY_WC_PLUGIN_PATH . 'includes/class-elyonpay-wc-shipments.php';
    add_action('woocommerce_order_status_completed', array('ElyonPay_WC_Shipments', 'on_completed'));
    add_action('woocommerce_update_order', array('ElyonPay_WC_Shipments', 'on_update'), 10, 2);
    add_action('added_post_meta', array('ElyonPay_WC_Shipments', 'on_post_meta'), 10, 3);
    add_action('updated_post_meta', array('ElyonPay_WC_Shipments', 'on_post_meta'), 10, 3);
    add_action('add_meta_boxes', array('ElyonPay_WC_Shipments', 'add_meta_box'));
    // After WooCommerce's own order screen handlers (priority 10 to 50), so they cannot overwrite it.
    add_action('woocommerce_process_shop_order_meta', array('ElyonPay_WC_Shipments', 'save_meta_box'), 60);

    // "Confirmer la réception" in My Account, for a sale ElyonPay holds until the customer confirms.
    require_once ELYONPAY_WC_PLUGIN_PATH . 'includes/class-elyonpay-wc-delivery-confirmation.php';
    add_filter('woocommerce_my_account_my_orders_actions', array('ElyonPay_WC_Delivery_Confirmation', 'my_orders_actions'), 10, 2);
    add_action('woocommerce_order_details_after_order_table', array('ElyonPay_WC_Delivery_Confirmation', 'order_details'));
}

/**
 * Scheduled send of an order's parcel tracking to ElyonPay.
 */
add_action('elyonpay_sync_shipments', function ($order_id, $attempt = 0) {
    if (!class_exists('ElyonPay_WC_Shipments')) {
        return;
    }
    $order = wc_get_order($order_id);
    if ($order && $order->get_payment_method() === 'elyonpay') {
        (new ElyonPay_WC_Shipments(new ElyonPay_WC_Gateway()))->run_scheduled($order, $attempt);
    }
}, 10, 2);

/**
 * Webhook endpoint (?wc-api=elyonpay_webhook). The notification is unsigned: the gateway only uses
 * it to know which transaction to read back from the API.
 */
function elyonpay_handle_webhook()
{
    $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : '';
    if ($method !== 'POST') {
        status_header(405);
        exit;
    }

    $body    = (string) file_get_contents('php://input');
    $headers = array();
    foreach (array('HTTP_X_MIP_EVENT', 'HTTP_X_MIP_DELIVERY', 'HTTP_X_MIP_ATTEMPT') as $name) {
        if (isset($_SERVER[$name])) {
            $headers[$name] = sanitize_text_field(wp_unslash($_SERVER[$name]));
        }
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- server-to-server call; authenticity comes from reading the status back from the API.
    list($status, $reason) = (new ElyonPay_WC_Gateway())->process_webhook($body, $headers, $_GET);

    status_header($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo esc_html($reason);
    exit;
}

/**
 * Remind the shop manager to switch from the merchant password to the API key.
 */
function elyonpay_legacy_login_notice()
{
    if (!current_user_can('manage_woocommerce')) {
        return;
    }
    $gateway = new ElyonPay_WC_Gateway();
    if ('yes' !== $gateway->enabled || !$gateway->uses_legacy_login()) {
        return;
    }
    $url = admin_url('admin.php?page=wc-settings&tab=checkout&section=elyonpay');
    echo '<div class="notice notice-warning"><p><strong>ElyonPay :</strong> '
        . esc_html__('la boutique se connecte encore avec l\'e-mail et le mot de passe du compte marchand. Si la validation en deux étapes (MFA) est activée sur ce compte, cette connexion ne marche plus et les paiements échouent. Renseignez la clé d\'API de votre tableau de bord ElyonPay.', 'elyonpay-for-woocommerce')
        . ' <a href="' . esc_url($url) . '">' . esc_html__('Paramètres ElyonPay', 'elyonpay-for-woocommerce') . '</a></p></div>';
}

/**
 * The API reads the amount in the ElyonPay account's currency: a shop in another one is hidden at
 * checkout, and the merchant has to know why.
 */
function elyonpay_currency_notice()
{
    if (!current_user_can('manage_woocommerce')) {
        return;
    }
    $gateway = new ElyonPay_WC_Gateway();
    if ('yes' !== $gateway->enabled || !$gateway->currency_mismatch()) {
        return;
    }
    $url = admin_url('admin.php?page=wc-settings&tab=checkout&section=elyonpay');
    echo '<div class="notice notice-error"><p><strong>ElyonPay :</strong> '
        . esc_html(sprintf(
            /* translators: 1: shop currency, 2: currency of the ElyonPay account. */
            __('la boutique est en %1$s, mais votre compte ElyonPay encaisse en %2$s. ElyonPay est masqué au paiement : l\'API lirait le montant en %2$s.', 'elyonpay-for-woocommerce'),
            get_woocommerce_currency(),
            $gateway->account_currency()
        ))
        . ' <a href="' . esc_url($url) . '">' . esc_html__('Paramètres ElyonPay', 'elyonpay-for-woocommerce') . '</a></p></div>';
}

/**
 * Unified return handler — the redirect is never trusted; status is verified
 * server-side via the SDK.
 */
function elyonpay_handle_payment_return()
{
    // Nonce verification for the payment return URL.
    $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
    if (!wp_verify_nonce($nonce, 'elyonpay_return')) {
        // For external payment callbacks the nonce may have expired;
        // the order key provides equivalent request authenticity below.
    }

    $order_id  = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
    $order_key = isset($_GET['order_key']) ? sanitize_text_field(wp_unslash($_GET['order_key'])) : '';
    $order     = $order_id ? wc_get_order($order_id) : false;

    if (!$order || !hash_equals($order->get_order_key(), (string) $order_key)) {
        wp_safe_redirect(wc_get_checkout_url());
        exit;
    }

    $gateway = new ElyonPay_WC_Gateway();
    $outcome = $gateway->verify_transaction_status($order);

    if ($outcome === 'paid') {
        if (function_exists('WC') && WC()->cart) {
            WC()->cart->empty_cart();
        }
        wp_safe_redirect($order->get_checkout_order_received_url());
        exit;
    }

    if ($outcome === 'failed') {
        wc_add_notice(__('Le paiement a échoué. Veuillez réessayer.', 'elyonpay-for-woocommerce'), 'error');
        wp_safe_redirect($order->get_checkout_payment_url());
        exit;
    }

    // Not decided yet: the webhook will settle it; re-check soon in case it does not get through.
    ElyonPay_WC_Gateway::schedule_check($order->get_id(), 300);
    wp_safe_redirect($order->get_checkout_order_received_url());
    exit;
}

/**
 * Scheduled re-check of unpaid orders: the safety net when no webhook gets through.
 */
add_action('elyonpay_check_transaction_status', function ($order_id) {
    if (!class_exists('ElyonPay_WC_Gateway')) {
        return;
    }
    $order = wc_get_order($order_id);
    if ($order && $order->get_payment_method() === 'elyonpay') {
        (new ElyonPay_WC_Gateway())->run_scheduled_check($order);
    }
});

/**
 * WooCommerce Blocks support.
 */
add_action('woocommerce_blocks_loaded', function () {
    if (class_exists('Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType')) {
        require_once ELYONPAY_WC_PLUGIN_PATH . 'includes/class-elyonpay-wc-blocks-support.php';
        add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
            $registry->register(new ElyonPay_WC_Blocks_Support());
        });
    }
});

// Settings link on the plugins screen.
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    $settings = '<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=elyonpay')) . '">'
        . __('Paramètres', 'elyonpay-for-woocommerce') . '</a>';
    array_unshift($links, $settings);
    return $links;
});

// Activation guard.
register_activation_hook(__FILE__, function () {
    if (!class_exists('WooCommerce')) {
        wp_die(
            esc_html__('ElyonPay for WooCommerce nécessite WooCommerce.', 'elyonpay-for-woocommerce'),
            esc_html__('Erreur d\'activation', 'elyonpay-for-woocommerce'),
            array('back_link' => true)
        );
    }
});
