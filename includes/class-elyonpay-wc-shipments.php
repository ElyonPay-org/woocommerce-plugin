<?php
/**
 * Sends the parcel tracking of an order paid with ElyonPay to the sale's file
 * (POST /transactions/{uuid}/shipments).
 *
 * A tracking number shows that a parcel left, not that it arrived: ElyonPay files it with the sale,
 * for a dispute or for a team member who releases a held payout, and never releases anything on its
 * own.
 *
 * Where the numbers come from:
 *  - `_wc_shipment_tracking_items`, the order meta of the WooCommerce Shipment Tracking extension,
 *    which Advanced Shipment Tracking writes in the same shape;
 *  - the "Suivi du colis" box of the order screen, for everything else.
 *
 * The call to ElyonPay never runs inside the request that saved the order (a fulfilment service
 * updating it through the REST API must not wait on ElyonPay): it is scheduled, and retried on a
 * fixed schedule when ElyonPay cannot take it yet.
 *
 * @package ElyonPay\WooCommerce
 */

defined('ABSPATH') || exit;

use ElyonPay\Exception\ApiException;
use ElyonPay\Exception\ElyonPayException;

final class ElyonPay_WC_Shipments
{
    /** Scheduled hook that sends an order's tracking numbers. */
    const HOOK = 'elyonpay_sync_shipments';

    /** Order meta: tracking numbers ElyonPay accepted (normalised). */
    const META_SENT = '_elyonpay_shipments_sent';
    /** Order meta: tracking numbers ElyonPay refused for good, with the reason (normalised => message). */
    const META_REFUSED = '_elyonpay_shipments_refused';
    /** Order meta: the last error ElyonPay returned, for the note written when retries run out. */
    const META_LAST_ERROR = '_elyonpay_shipments_last_error';
    /** Order meta: parcels entered by hand in the order screen. */
    const META_MANUAL = '_elyonpay_manual_shipments';

    /** Order meta of the Shipment Tracking extension (and Advanced Shipment Tracking). */
    const META_TRACKING_ITEMS = '_wc_shipment_tracking_items';

    /** Delay before the first attempt: lets a fulfilment service finish writing the order. */
    const FIRST_DELAY = 60;

    /** Retry delays, in seconds after the previous attempt. */
    const RETRY_DELAYS = array(300, 3600, 6 * 3600, 24 * 3600);

    /** ElyonPay refusals that no retry will change: the number is set aside with the reason. */
    const FINAL_REFUSALS = array('INVALID_TRACKING_NUMBER', 'INVALID_CARRIER', 'INVALID_TRACKING_URL', 'TOO_MANY_SHIPMENTS', 'MARKETPLACE_PARENT');

    /** @var ElyonPay_WC_Gateway */
    private $gateway;

    public function __construct(ElyonPay_WC_Gateway $gateway)
    {
        $this->gateway = $gateway;
    }

    /** Same normalisation as ElyonPay: upper case, no blanks. */
    public static function normalize($number)
    {
        return strtoupper((string) preg_replace('/\s+/u', '', (string) $number));
    }

    /**
     * The parcels found in the order, keyed by normalised tracking number.
     *
     * @return array<string, array<string,string>> tracking_number, carrier, tracking_url, shipped_at
     */
    public static function collect($order)
    {
        $found = array();

        $items = $order->get_meta(self::META_TRACKING_ITEMS);
        if (is_array($items)) {
            foreach ($items as $item) {
                if (!is_array($item) || empty($item['tracking_number'])) {
                    continue;
                }
                $carrier = !empty($item['custom_tracking_provider']) ? $item['custom_tracking_provider'] : (isset($item['tracking_provider']) ? $item['tracking_provider'] : '');
                $shipped = '';
                if (!empty($item['date_shipped']) && is_numeric($item['date_shipped'])) {
                    $shipped = gmdate('c', (int) $item['date_shipped']);
                }
                self::add($found, $item['tracking_number'], $carrier, isset($item['custom_tracking_link']) ? $item['custom_tracking_link'] : '', $shipped);
            }
        }

        $manual = $order->get_meta(self::META_MANUAL);
        if (is_array($manual)) {
            foreach ($manual as $item) {
                if (is_array($item) && !empty($item['tracking_number'])) {
                    self::add($found, $item['tracking_number'], isset($item['carrier']) ? $item['carrier'] : '', isset($item['tracking_url']) ? $item['tracking_url'] : '', '');
                }
            }
        }

        return $found;
    }

    private static function add(array &$found, $number, $carrier, $url, $shipped_at)
    {
        $key = self::normalize($number);
        if ($key === '' || isset($found[$key])) {
            return;
        }
        $found[$key] = array_filter(array(
            'tracking_number' => trim((string) $number),
            'carrier'         => trim((string) $carrier),
            'tracking_url'    => trim((string) $url),
            'shipped_at'      => (string) $shipped_at,
        ), 'strlen');
    }

    /**
     * The ElyonPay sale the order was paid with, or '' when there is none to send to. Only a uuid
     * this site created for the order counts: the transaction id field can be edited by hand.
     */
    public function paid_reference($order)
    {
        if ($order->get_payment_method() !== $this->gateway->id || !$order->is_paid()) {
            return '';
        }
        $reference = (string) $order->get_transaction_id();
        if ($reference === '' || !in_array($reference, $this->gateway->transaction_ids($order), true)) {
            return '';
        }
        return $reference;
    }

    /**
     * The parcels of the order not yet accepted nor refused by ElyonPay.
     *
     * @return array<string, array<string,string>>
     */
    public static function pending($order)
    {
        $sent    = self::as_list($order->get_meta(self::META_SENT));
        $refused = $order->get_meta(self::META_REFUSED);
        $refused = is_array($refused) ? $refused : array();

        $pending = array();
        foreach (self::collect($order) as $key => $parcel) {
            if (!in_array($key, $sent, true) && !array_key_exists($key, $refused)) {
                $pending[$key] = $parcel;
            }
        }
        return $pending;
    }

    /**
     * Schedule a send for the order, unless one is already planned. Writes nothing to the order: it
     * runs while WooCommerce is saving it. The attempt number travels with the event, so a new
     * trigger starts the retry schedule over.
     */
    public static function queue($order_id, $delay = self::FIRST_DELAY)
    {
        $args = array((int) $order_id, 0);
        if (!wp_next_scheduled(self::HOOK, $args)) {
            wp_schedule_single_event(time() + (int) $delay, self::HOOK, $args);
        }
    }

    /**
     * Send the pending parcels of the order.
     *
     * @return string 'sent' (all pending parcels accepted or refused for good) | 'nothing' (no
     *                parcel to send) | 'retry' (ElyonPay could not take one yet) | 'skipped' (not
     *                an ElyonPay sale, sending turned off, or SDK too old)
     */
    public function sync($order)
    {
        if (!$this->gateway->sends_tracking()) {
            return 'skipped';
        }
        $reference = $this->paid_reference($order);
        if ($reference === '') {
            return 'skipped';
        }
        $pending = self::pending($order);
        if (!$pending) {
            return 'nothing';
        }

        $sent    = self::as_list($order->get_meta(self::META_SENT));
        $refused = $order->get_meta(self::META_REFUSED);
        $refused = is_array($refused) ? $refused : array();
        $retry   = '';

        foreach ($pending as $key => $parcel) {
            $outcome = $this->send($reference, $parcel);
            if ($outcome[0] === 'sent') {
                $sent[] = $key;
                if ($outcome[1]) {
                    /* translators: 1: tracking number, 2: ElyonPay transaction uuid. */
                    $order->add_order_note(sprintf(__('Suivi du colis %1$s transmis à ElyonPay (transaction %2$s).', 'elyonpay-for-woocommerce'), $parcel['tracking_number'], $reference));
                }
            } elseif ($outcome[0] === 'refused') {
                $refused[$key] = $outcome[1];
                /* translators: 1: tracking number, 2: reason given by ElyonPay. */
                $order->add_order_note(sprintf(__('ElyonPay refuse le suivi du colis %1$s : %2$s', 'elyonpay-for-woocommerce'), $parcel['tracking_number'], $outcome[1]));
            } else {
                $retry = $outcome[1];
            }
        }

        $order->update_meta_data(self::META_SENT, $sent);
        $order->update_meta_data(self::META_REFUSED, $refused);
        if ($retry !== '') {
            $order->update_meta_data(self::META_LAST_ERROR, $retry);
        }
        $order->save_meta_data();

        return $retry !== '' ? 'retry' : 'sent';
    }

    /**
     * Scheduled run: send, then plan the next attempt while ElyonPay cannot take a parcel yet, or
     * while a completed order still shows no tracking at all (a fulfilment service may write it
     * after completing the order).
     *
     * @param int $attempt Attempts already run since the trigger
     */
    public function run_scheduled($order, $attempt = 0)
    {
        $outcome = $this->sync($order);

        $waiting = $outcome === 'retry' || ($outcome === 'nothing' && $order->has_status('completed') && !self::collect($order));
        if (!$waiting) {
            return $outcome;
        }

        $attempt = (int) $attempt;
        if (array_key_exists($attempt, self::RETRY_DELAYS)) {
            wp_schedule_single_event(time() + self::RETRY_DELAYS[$attempt], self::HOOK, array((int) $order->get_id(), $attempt + 1));
        } elseif ($outcome === 'retry') {
            /* translators: %s: last error returned by ElyonPay. */
            $order->add_order_note(sprintf(__('Le suivi du colis n\'a pas pu être transmis à ElyonPay après plusieurs essais : %s. Il repartira à la prochaine modification de la commande.', 'elyonpay-for-woocommerce'), (string) $order->get_meta(self::META_LAST_ERROR)));
        }
        return $outcome;
    }

    /**
     * @return array{0:string,1:mixed} ['sent', created?] | ['refused', reason] | ['retry', reason]
     */
    private function send($reference, array $parcel)
    {
        try {
            $result = $this->gateway->declare_shipment($reference, $parcel);
            return array('sent', !empty($result['created']));
        } catch (ApiException $e) {
            $code = (string) $e->getErrorCode();
            // A date ElyonPay will not take (clock, time zone) must not cost the number itself.
            if ($code === 'INVALID_SHIPPED_AT' && isset($parcel['shipped_at'])) {
                unset($parcel['shipped_at']);
                return $this->send($reference, $parcel);
            }
            if ($e->getHttpStatus() === 400 && in_array($code, self::FINAL_REFUSALS, true)) {
                return array('refused', $e->getMessage());
            }
            // NOT_SHIPPABLE (ElyonPay not yet aware of the payment), SHIPMENT_CONFLICT (409, the
            // same number sent twice at once), TRANSACTION_NOT_FOUND (key changed), 5xx: later.
            return array('retry', $e->getMessage());
        } catch (ElyonPayException $e) {
            return array('retry', $e->getMessage());
        } catch (InvalidArgumentException $e) {
            return array('refused', $e->getMessage());
        }
    }

    /** @return list<string> */
    private static function as_list($value)
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : array();
    }

    // --- Order screen ------------------------------------------------------------------------------

    /** Box "Suivi du colis (ElyonPay)" on the order screen, both order storages. */
    public static function add_meta_box()
    {
        $screens = array('shop_order');
        if (function_exists('wc_get_page_screen_id')) {
            $screens[] = wc_get_page_screen_id('shop-order');
        }
        foreach (array_unique($screens) as $screen) {
            add_meta_box('elyonpay-shipments', __('Suivi du colis (ElyonPay)', 'elyonpay-for-woocommerce'), array(__CLASS__, 'render_meta_box'), $screen, 'side', 'default');
        }
    }

    /**
     * @param WP_Post|WC_Order $post_or_order
     */
    public static function render_meta_box($post_or_order)
    {
        $order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order($post_or_order->ID);
        if (!$order || $order->get_payment_method() !== 'elyonpay') {
            echo '<p>' . esc_html__('Commande non payée avec ElyonPay.', 'elyonpay-for-woocommerce') . '</p>';
            return;
        }

        $sent    = self::as_list($order->get_meta(self::META_SENT));
        $refused = $order->get_meta(self::META_REFUSED);
        $refused = is_array($refused) ? $refused : array();
        $parcels = self::collect($order);

        if ($parcels) {
            echo '<ul>';
            foreach ($parcels as $key => $parcel) {
                if (in_array($key, $sent, true)) {
                    $state = __('transmis', 'elyonpay-for-woocommerce');
                } elseif (array_key_exists($key, $refused)) {
                    $state = __('refusé', 'elyonpay-for-woocommerce');
                } else {
                    $state = __('en attente d\'envoi', 'elyonpay-for-woocommerce');
                }
                echo '<li><code>' . esc_html($parcel['tracking_number']) . '</code>'
                    . (isset($parcel['carrier']) ? ' ' . esc_html($parcel['carrier']) : '')
                    . ' : ' . esc_html($state) . '</li>';
            }
            echo '</ul>';
        }

        wp_nonce_field('elyonpay_shipment', 'elyonpay_shipment_nonce');
        echo '<p><label>' . esc_html__('Numéro de suivi', 'elyonpay-for-woocommerce')
            . '<br><input type="text" name="elyonpay_tracking_number" class="widefat" maxlength="64" autocomplete="off"></label></p>';
        echo '<p><label>' . esc_html__('Transporteur', 'elyonpay-for-woocommerce')
            . '<br><input type="text" name="elyonpay_carrier" class="widefat" maxlength="64"></label></p>';
        echo '<p><label>' . esc_html__('Lien de suivi', 'elyonpay-for-woocommerce')
            . '<br><input type="url" name="elyonpay_tracking_url" class="widefat" maxlength="512"></label></p>';
        echo '<p class="description">' . esc_html__('Envoyé à ElyonPay à l\'enregistrement de la commande. Il montre que le colis est parti ; il ne débloque pas le paiement.', 'elyonpay-for-woocommerce') . '</p>';
    }

    /** Save the parcel typed in the box (woocommerce_process_shop_order_meta). */
    public static function save_meta_box($order_id)
    {
        if (!isset($_POST['elyonpay_shipment_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['elyonpay_shipment_nonce'])), 'elyonpay_shipment')
            || !current_user_can('edit_shop_orders')) {
            return;
        }
        $number = isset($_POST['elyonpay_tracking_number']) ? sanitize_text_field(wp_unslash($_POST['elyonpay_tracking_number'])) : '';
        if (self::normalize($number) === '') {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order || $order->get_payment_method() !== 'elyonpay') {
            return;
        }

        $manual   = $order->get_meta(self::META_MANUAL);
        $manual   = is_array($manual) ? $manual : array();
        $manual[] = array(
            'tracking_number' => $number,
            'carrier'         => isset($_POST['elyonpay_carrier']) ? sanitize_text_field(wp_unslash($_POST['elyonpay_carrier'])) : '',
            'tracking_url'    => isset($_POST['elyonpay_tracking_url']) ? esc_url_raw(wp_unslash($_POST['elyonpay_tracking_url'])) : '',
        );
        $order->update_meta_data(self::META_MANUAL, $manual);
        $order->save_meta_data();

        self::queue($order->get_id(), 0);
    }

    // --- Triggers ----------------------------------------------------------------------------------

    /** woocommerce_order_status_completed: a fulfilment service marks the order shipped. */
    public static function on_completed($order_id)
    {
        $order = wc_get_order($order_id);
        if ($order && $order->get_payment_method() === 'elyonpay') {
            self::queue($order_id);
        }
    }

    /**
     * woocommerce_update_order: a save that brings a tracking number not sent yet (REST API, order
     * screen). Local check only, no call to ElyonPay here.
     *
     * @param int           $order_id
     * @param WC_Order|null $order
     */
    public static function on_update($order_id, $order = null)
    {
        $order = $order instanceof WC_Order ? $order : wc_get_order($order_id);
        if ($order && $order->get_payment_method() === 'elyonpay' && $order->is_paid() && self::pending($order)) {
            self::queue($order_id);
        }
    }

    /**
     * added_post_meta / updated_post_meta: the Shipment Tracking extension saves its meta without
     * saving the order (orders stored as posts).
     */
    public static function on_post_meta($meta_id, $object_id, $meta_key)
    {
        if ($meta_key === self::META_TRACKING_ITEMS) {
            self::on_update($object_id);
        }
    }
}
