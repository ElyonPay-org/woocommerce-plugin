<?php
/**
 * "Confirmer la réception" in the customer's account, for an order whose ElyonPay sale is held
 * until delivery.
 *
 * When the ElyonPay account of the shop holds its payouts until delivery, ElyonPay e-mails the
 * customer a delivery code at payment, and pays the shop once the customer types it on an ElyonPay
 * page. This class only links the order to that page:
 *  - an action "Confirmer la réception" in the order list of My Account;
 *  - a short block under the order details, with the same link.
 *
 * The link carries the reference of the sale and never the code: the shop never sees the code,
 * and cannot confirm a receipt by itself. That is the whole point of the hold.
 *
 * The button shows only while the sale is known to wait for the receipt: the gateway keeps the
 * state it last read from the API (payment, then each webhook), and drops the button once ElyonPay
 * says DELIVERED.
 *
 * @package ElyonPay\WooCommerce
 */

defined('ABSPATH') || exit;

final class ElyonPay_WC_Delivery_Confirmation
{
    /** The confirmation page, served by ElyonPay, per environment. */
    const APP_URLS = array(
        'test' => 'https://app.elyonpay.net',
        'live' => 'https://app.elyonpay.org',
    );

    const PATH = '/customer/confirm-delivery.html';

    /** Key of the action in the My Account order list (also its CSS class). */
    const ACTION = 'elyonpay-confirm-receipt';

    /** @var ElyonPay_WC_Gateway */
    private $gateway;

    /** @var self|null One per request: the order list asks for every order. */
    private static $instance;

    public function __construct(ElyonPay_WC_Gateway $gateway)
    {
        $this->gateway = $gateway;
    }

    private static function instance()
    {
        if (self::$instance === null) {
            self::$instance = new self(new ElyonPay_WC_Gateway());
        }
        return self::$instance;
    }

    /** Forget the shared instance (tests change the settings between cases). */
    public static function reset()
    {
        self::$instance = null;
    }

    /**
     * The ElyonPay page where the customer confirms the receipt of this order, or '' when there is
     * nothing to confirm.
     */
    public function url($order)
    {
        if (!$order || $order->has_status(array('cancelled', 'refunded', 'failed'))) {
            return '';
        }
        $reference = $this->gateway->paid_reference($order);
        if ($reference === '') {
            return '';
        }
        // A sale that is not held is DELIVERED from the payment on: nothing to confirm. An order
        // paid before this version has no state yet; it gets one with the next webhook.
        if (!in_array((string) $order->get_meta(ElyonPay_WC_Gateway::META_STATE), ElyonPay_WC_Gateway::AWAITING_RECEIPT_STATES, true)) {
            return '';
        }

        // The environment the order was paid in, not the one the shop is set to today.
        $mode = (string) $order->get_meta(ElyonPay_WC_Gateway::META_MODE);
        if (!isset(self::APP_URLS[$mode])) {
            $mode = $this->gateway->testmode ? 'test' : 'live';
        }

        $url = self::APP_URLS[$mode] . self::PATH . '?ref=' . rawurlencode($reference);

        return (string) apply_filters('elyonpay_delivery_confirmation_url', $url, $order, $reference);
    }

    /**
     * woocommerce_my_account_my_orders_actions: adds "Confirmer la réception" to the order's
     * actions. WooCommerce escapes the URL and the label.
     *
     * @param array<string, array{url:string, name:string}> $actions
     */
    public static function my_orders_actions($actions, $order)
    {
        $url = self::instance()->url($order);
        if ($url !== '') {
            $actions[self::ACTION] = array(
                'url'  => $url,
                'name' => __('Confirmer la réception', 'elyonpay-for-woocommerce'),
            );
        }
        return $actions;
    }

    /**
     * woocommerce_order_details_after_order_table: the same link under the order details, with what
     * it does. Not on the "order received" page: the order has only just been paid.
     */
    public static function order_details($order)
    {
        if (function_exists('is_order_received_page') && is_order_received_page()) {
            return;
        }
        $url = self::instance()->url($order);
        if ($url === '') {
            return;
        }

        echo '<section class="elyonpay-confirm-receipt">'
            . '<h2>' . esc_html__('Réception de votre commande', 'elyonpay-for-woocommerce') . '</h2>'
            . '<p>' . esc_html__('Vous avez reçu votre commande ? Confirmez-le sur ElyonPay, le service de paiement de la boutique, avec le code de livraison qu\'ElyonPay vous a envoyé par e-mail au paiement. La boutique est payée dès votre confirmation : ne confirmez qu\'une fois la commande en main.', 'elyonpay-for-woocommerce') . '</p>'
            . '<p><a class="woocommerce-button button ' . esc_attr(self::ACTION) . '" href="' . esc_url($url) . '">'
            . esc_html__('Confirmer la réception', 'elyonpay-for-woocommerce')
            . '</a></p>'
            . '</section>';
    }
}
