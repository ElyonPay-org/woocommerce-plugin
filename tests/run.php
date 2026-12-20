<?php
/**
 * Gateway tests against WordPress/WooCommerce stubs and a fake ElyonPay API.
 *
 *   php tests/run.php
 *
 * The SDK comes from vendor/ (composer install) or from ELYONPAY_SDK_SRC (a checkout's src/).
 */

require __DIR__ . '/stubs.php';

$sdk = getenv('ELYONPAY_SDK_SRC');
if ($sdk) {
    spl_autoload_register(static function ($class) use ($sdk) {
        if (strpos($class, 'ElyonPay\\') === 0) {
            $file = rtrim($sdk, '/') . '/' . str_replace('\\', '/', substr($class, 9)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
} else {
    require dirname(__DIR__) . '/vendor/autoload.php';
}
if (!method_exists('ElyonPay\\Client', 'usesApiKey')) {
    fwrite(STDERR, "ElyonPay PHP SDK >= 1.1 required (composer install, or ELYONPAY_SDK_SRC=/path/to/php-sdk/src).\n");
    exit(2);
}

require dirname(__DIR__) . '/includes/class-elyonpay-wc-gateway.php';
require dirname(__DIR__) . '/includes/class-elyonpay-wc-shipments.php';
require dirname(__DIR__) . '/includes/class-elyonpay-wc-delivery-confirmation.php';

/** Fake ElyonPay API: records requests, answers from a queue. */
final class Fake_Api implements ElyonPay\Http\HttpClientInterface
{
    public $requests = array();
    private $responses;

    public function __construct(array $responses) { $this->responses = $responses; }

    public function request(string $method, string $url, array $headers = array(), ?string $body = null): array
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');
        if (!$this->responses) {
            throw new LogicException("Unexpected request: $method $url");
        }
        $next = array_shift($this->responses);
        if ($next instanceof Exception) {
            throw $next;
        }
        return $next;
    }
}

const KEY = 'pk_live_egt_00112233445566778899aabbccddeeff';

function ok($status, $body) { return array('status' => $status, 'body' => is_string($body) ? $body : json_encode($body)); }
function link_response($uuid) { return ok(201, array('url' => 'https://app.elyonpay.net/t/' . $uuid . '?success=x&error=y')); }
function tx($uuid, $state, $amount, $currency = 'XAF') { return ok(201, array('uuid' => $uuid, 'state' => $state, 'amount' => $amount, 'beneficiary_currency' => $currency)); }
function notification($uuid, $event = 'transaction.pending')
{
    return json_encode(array('event' => $event, 'data' => array('transaction' => $uuid, 'state' => 'ANY', 'amount' => 1)));
}
function query_for($order) { return array('order_id' => (string) $order->get_id(), 'order_key' => $order->get_order_key()); }

/** A gateway configured like a shop in test mode, with the given settings and fake API. */
function gateway(array $settings, array $responses)
{
    Stubs::$options['woocommerce_elyonpay_settings'] = array_merge(array('enabled' => 'yes', 'testmode' => 'yes'), $settings);
    $g              = new ElyonPay_WC_Gateway();
    $g->http_client = new Fake_Api($responses);
    return $g;
}

/** An order that went through process_payment once, holding the given uuid. */
function paid_attempt_order($id, $total, array $uuids)
{
    $order = new WC_Order($id, $total);
    $order->meta[ElyonPay_WC_Gateway::META_ALL]    = $uuids;
    $order->meta[ElyonPay_WC_Gateway::META_LATEST] = end($uuids);
    return $order;
}

$failures = 0;
$count    = 0;
function check($cond, $label)
{
    global $failures, $count;
    $count++;
    if (!$cond) {
        $failures++;
        echo "  FAIL  $label\n";
    }
}
function test($name, callable $fn)
{
    Stubs::reset();
    echo "- $name\n";
    try {
        $fn();
    } catch (Throwable $e) {
        check(false, get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    }
}

// ---------------------------------------------------------------------------------------------

test('process_payment uses the API key and sends webhook, external_id, customer', function () {
    $g     = gateway(array('test_api_key' => KEY), array(link_response('CM01aaa'), tx('CM01aaa', 'WAITING_FOR_PAYMENT', 15000)));
    $order = new WC_Order(42, '15000');
    $res   = $g->process_payment(42);

    check($res['result'] === 'success' && strpos($res['redirect'], '/t/CM01aaa') !== false, 'redirects to the link');
    $req = $g->http_client->requests[0];
    check($req['url'] === 'https://api.elyonpay.net/api/request-to-pay/payment/link', 'sandbox link endpoint');
    check($req['headers']['Authorization'] === 'Bearer ' . KEY, 'Bearer API key');
    check(count($g->http_client->requests) === 2 && $g->http_client->requests[1]['url'] === 'https://api.elyonpay.net/api/transactions/CM01aaa', 'no /login call; the link is read back once to learn the account currency');
    check($g->account_currency() === 'XAF', 'account currency learned');
    $body = json_decode($req['body'], true);
    check($body['msisdn'] === '+237690000001', 'msisdn normalised');
    check($body['webhook'] === 'https://shop.test/?wc-api=elyonpay_webhook&order_id=42&order_key=wc_order_key42', 'webhook URL carries the order');
    check((bool) preg_match('/^wc-42-[a-z0-9]{8}$/', $body['external_id']), 'external_id per attempt: ' . $body['external_id']);
    check($body['customer'] === array('name' => 'Jean Mballa', 'email' => 'jean@example.com', 'locale' => 'fr'), 'customer block');
    check($order->meta[ElyonPay_WC_Gateway::META_ALL] === array('CM01aaa'), 'uuid stored');
    check($order->status === 'pending', 'order pending');
    check(wp_next_scheduled('elyonpay_check_transaction_status', array(42)) !== false, 're-check scheduled');
});

test('a retry on the same order keeps both uuids and uses a new external_id', function () {
    $g     = gateway(array('test_api_key' => KEY), array(link_response('CM01aaa'), tx('CM01aaa', 'WAITING_FOR_PAYMENT', 5000), link_response('CM01bbb')));
    $order = new WC_Order(43, '5000');
    $g->process_payment(43);
    $first = $order->meta[ElyonPay_WC_Gateway::META_EXTERNAL_ID];
    $g->process_payment(43);

    check($order->meta[ElyonPay_WC_Gateway::META_ALL] === array('CM01aaa', 'CM01bbb'), 'both uuids kept');
    check($order->meta[ElyonPay_WC_Gateway::META_LATEST] === 'CM01bbb', 'latest is the new one');
    check($order->meta[ElyonPay_WC_Gateway::META_EXTERNAL_ID] !== $first, 'new external_id');
    check(count(Stubs::$cron) === 1, 'a single re-check scheduled');
});

test('webhook: PENDING (paid, awaiting delivery) completes the order after reading the API', function () {
    $order = paid_attempt_order(50, '15000', array('CM01aaa'));
    ElyonPay_WC_Gateway::schedule_check(50, 600);
    $g = gateway(array('test_api_key' => KEY), array(tx('CM01aaa', 'PENDING', 15000)));

    $res = $g->process_webhook(notification('CM01aaa'), array('HTTP_X_MIP_DELIVERY' => '1'), query_for($order));

    check($res === array(200, 'paid'), 'answers 200 paid: ' . json_encode($res));
    check($g->http_client->requests[0]['url'] === 'https://api.elyonpay.net/api/transactions/CM01aaa', 'reads the transaction');
    check($order->status === 'processing' && $order->transaction_id === 'CM01aaa', 'order paid with the uuid');
    check(Stubs::$cron === array(), 're-check cancelled');
    check(!isset(Stubs::$options['elyonpay_lock_50']), 'lock released');
});

test('webhook: the same notification twice completes the order once', function () {
    $order = paid_attempt_order(51, '15000', array('CM01aaa'));
    $g     = gateway(array('test_api_key' => KEY), array(tx('CM01aaa', 'DELIVERED', 15000), tx('CM01aaa', 'DELIVERED', 15000)));
    $g->process_webhook(notification('CM01aaa', 'transaction.delivered'), array(), query_for($order));
    $res = $g->process_webhook(notification('CM01aaa', 'transaction.delivered'), array(), query_for($order));

    check($res === array(200, 'paid'), 'second answer 200 paid');
    check($order->payment_complete_calls === 1, 'payment_complete called once');
});

test('webhook: a forged uuid (another paid transaction) is never looked at', function () {
    $order = paid_attempt_order(52, '90000', array('CM01mine'));
    $g     = gateway(array('test_api_key' => KEY), array());

    $res = $g->process_webhook(notification('CM01cheap_paid_elsewhere'), array(), query_for($order));

    check($res[0] === 200 && strpos($res[1], 'ignored') === 0, 'acknowledged and ignored');
    check($g->http_client->requests === array(), 'no API call');
    check($order->status === 'pending', 'order untouched');
});

test('webhook: wrong order key or unknown order is ignored without an API call', function () {
    $order = paid_attempt_order(53, '1000', array('CM01aaa'));
    $g     = gateway(array('test_api_key' => KEY), array());

    $bad = $g->process_webhook(notification('CM01aaa'), array(), array('order_id' => '53', 'order_key' => 'guess'));
    $no  = $g->process_webhook(notification('CM01aaa'), array(), array('order_id' => '999', 'order_key' => 'x'));

    check($bad[0] === 200 && $no[0] === 200, 'both acknowledged');
    check($g->http_client->requests === array() && $order->status === 'pending', 'nothing read, nothing changed');
});

test('webhook: malformed body answers 400', function () {
    $g = gateway(array('test_api_key' => KEY), array());
    check($g->process_webhook('{"hello":1}', array(), array())[0] === 400, '400');
});

test('webhook: an older attempt declined does not fail the order; the latest does', function () {
    $order = paid_attempt_order(54, '2000', array('CM01old', 'CM01new'));
    $g     = gateway(array('test_api_key' => KEY), array(tx('CM01old', 'DECLINED', 2000), tx('CM01new', 'CANCELLED', 2000)));

    $g->process_webhook(notification('CM01old', 'transaction.declined'), array(), query_for($order));
    check($order->status === 'pending', 'older declined attempt ignored');

    $g->process_webhook(notification('CM01new', 'transaction.cancelled'), array(), query_for($order));
    check($order->status === 'failed', 'latest cancelled attempt fails the order');
});

test('webhook: an older attempt paid late still completes the order', function () {
    $order = paid_attempt_order(55, '2000', array('CM01old', 'CM01new'));
    $order->status = 'failed';
    $g = gateway(array('test_api_key' => KEY), array(tx('CM01old', 'PENDING', 2000)));

    $res = $g->process_webhook(notification('CM01old'), array(), query_for($order));

    check($res === array(200, 'paid') && $order->status === 'processing' && $order->transaction_id === 'CM01old', 'paid with the older uuid');
});

test('webhook: paid for less than the order total puts the order on hold', function () {
    $order = paid_attempt_order(56, '15000', array('CM01aaa'));
    $g     = gateway(array('test_api_key' => KEY), array(tx('CM01aaa', 'DELIVERED', 150)));

    $res = $g->process_webhook(notification('CM01aaa'), array(), query_for($order));

    check($res === array(200, 'mismatch'), '200 mismatch');
    check($order->status === 'on-hold' && $order->payment_complete_calls === 0, 'on hold, not completed');
});

test('webhook: the API amount units never hold a correct payment', function () {
    // XAF with decimals in the shop: the API truncates 15000.50 to 15000.
    $xaf = paid_attempt_order(63, '15000.50', array('CM01xaf'));
    // EUR: the API counts cents, and its conversion may lose one (19.99 -> 1998).
    $eur = paid_attempt_order(64, '19.99', array('FR01eur'));
    $exact = paid_attempt_order(65, '19.99', array('FR01exact'));
    $g   = gateway(array('test_api_key' => KEY), array(tx('CM01xaf', 'DELIVERED', 15000), tx('FR01eur', 'PENDING', 1998, 'EUR'), tx('FR01exact', 'PENDING', 1999, 'EUR')));

    check($g->process_webhook(notification('CM01xaf'), array(), query_for($xaf)) === array(200, 'paid'), 'XAF truncated amount is paid');
    check($g->process_webhook(notification('FR01eur'), array(), query_for($eur)) === array(200, 'paid'), 'EUR amount in cents, one cent lost by the API, is paid');
    check($g->process_webhook(notification('FR01exact'), array(), query_for($exact)) === array(200, 'paid'), 'EUR exact amount in cents is paid');
});

test('underpayment in a decimal currency is caught in cents, not compared to euros', function () {
    // 5.00 EUR paid for a 19.99 EUR order: the API answers 500 (cents). Compared with the total in
    // euros (500 > 19.99) it used to pass for a full payment.
    $order = paid_attempt_order(66, '19.99', array('FR01low'));
    $order->currency = 'EUR';
    $g = gateway(array('test_api_key' => KEY), array(tx('FR01low', 'DELIVERED', 500, 'EUR')));

    check($g->process_webhook(notification('FR01low', 'transaction.delivered'), array(), query_for($order)) === array(200, 'mismatch'), 'mismatch');
    check($order->status === 'on-hold' && $order->payment_complete_calls === 0, 'order on hold, not completed');
    check((bool) preg_grep('/confirmé pour 5 EUR alors que la commande vaut 19\.99 EUR/', $order->notes), 'note in currency units: ' . json_encode($order->notes));
});

test('webhook: API unreachable answers 503 so ElyonPay retries', function () {
    $order = paid_attempt_order(57, '1000', array('CM01aaa'));
    $g     = gateway(array('test_api_key' => KEY), array(new ElyonPay\Exception\ApiException('HTTP transport error (28): timeout')));

    $res = $g->process_webhook(notification('CM01aaa'), array(), query_for($order));

    check($res === array(503, 'error'), '503');
    check($order->status === 'pending' && !isset(Stubs::$options['elyonpay_lock_57']), 'unchanged, lock released');
});

test('webhook: another check holding the order answers 503 without calling the API', function () {
    $order = paid_attempt_order(58, '1000', array('CM01aaa'));
    Stubs::$options['elyonpay_lock_58'] = (string) time();
    $g = gateway(array('test_api_key' => KEY), array());

    check($g->process_webhook(notification('CM01aaa'), array(), query_for($order)) === array(503, 'busy'), '503 busy');
    check($g->http_client->requests === array(), 'no API call');

    Stubs::$options['elyonpay_lock_58'] = (string) (time() - 120); // left by a crashed request
    $g->http_client = new Fake_Api(array(tx('CM01aaa', 'DELIVERED', 1000)));
    check($g->process_webhook(notification('CM01aaa'), array(), query_for($order)) === array(200, 'paid'), 'stale lock taken over');
});

test('a 400 on a uuid of this order is retried, not taken as final', function () {
    // The API answers 400 when it cannot refresh the state from the payment service, for a
    // transaction that is ours: a passing outage, not a foreign uuid.
    $order = paid_attempt_order(59, '1000', array('CM01aaa'));
    $g     = gateway(array('test_api_key' => KEY), array(
        ok(400, array('message' => array('[STATUS] Provider cannot found transaction tr_123'))),
        ok(400, array('message' => array('[STATUS] Provider cannot found transaction tr_123'))),
        tx('CM01aaa', 'PENDING', 1000),
    ));

    check($g->process_webhook(notification('CM01aaa'), array(), query_for($order)) === array(503, 'error'), 'webhook answers 503 so ElyonPay retries');

    Stubs::$cron = array();
    $g->run_scheduled_check($order);
    check(wp_next_scheduled('elyonpay_check_transaction_status', array(59)) !== false, 'the scheduled re-check keeps going');
    check($order->status === 'pending', 'order unchanged meanwhile');

    check($g->process_webhook(notification('CM01aaa'), array(), query_for($order)) === array(200, 'paid'), 'paid once the API reads it');
});

test('scheduled re-check: backs off while unpaid, stops when the delays run out', function () {
    $order = paid_attempt_order(60, '1000', array('CM01aaa'));
    $g     = gateway(array('test_api_key' => KEY), array_fill(0, 4, tx('CM01aaa', 'CREATED', 1000)));

    $delays = array();
    for ($i = 0; $i < 4; $i++) {
        Stubs::$cron = array(); // WP-Cron removes an event before running it
        $before = time();
        $g->run_scheduled_check($order);
        $next = wp_next_scheduled('elyonpay_check_transaction_status', array(60));
        $delays[] = $next === false ? null : $next - $before;
    }
    check(abs($delays[0] - 3600) <= 1 && abs($delays[1] - 6 * 3600) <= 1 && abs($delays[2] - 24 * 3600) <= 1, 'delays 1 h, 6 h, 24 h: ' . json_encode($delays));
    check($delays[3] === null, 'no fifth check');
    check($order->status === 'pending', 'still pending payment');
});

test('legacy login still works when no API key is set, and caches the JWT', function () {
    $jwt = 'h.' . rtrim(strtr(base64_encode(json_encode(array('exp' => time() + 3600))), '+/', '-_'), '=') . '.s';
    $g   = gateway(array('test_username' => 'm@example.com', 'test_password' => 'secret'), array(ok(200, array('token' => $jwt)), link_response('CM01leg'), tx('CM01leg', 'WAITING_FOR_PAYMENT', 1000)));
    new WC_Order(61, '1000');

    check($g->uses_legacy_login() && $g->is_available(), 'legacy mode, available');
    $res = $g->process_payment(61);

    check($res['result'] === 'success', 'link created');
    check(strpos($g->http_client->requests[0]['url'], '/login') !== false, 'logged in first');
    check($g->http_client->requests[1]['headers']['Authorization'] === 'Bearer ' . $jwt, 'JWT used');
    check(in_array($jwt, Stubs::$transients, true), 'JWT cached');
});

test('the API key wins over legacy credentials; nothing configured means unavailable', function () {
    $g = gateway(array('test_api_key' => KEY, 'test_username' => 'm@example.com', 'test_password' => 'x'), array());
    check(!$g->uses_legacy_login() && $g->is_available(), 'key mode');

    $g = gateway(array(), array());
    check(!$g->is_available(), 'unavailable without credentials');

    $g = gateway(array('testmode' => 'no', 'test_api_key' => KEY), array());
    check(!$g->is_available(), 'the sandbox key does not serve production');
});

test('process_payment: an API refusal is shown to the customer and noted on the order', function () {
    $g     = gateway(array('test_api_key' => KEY), array(ok(401, array('message' => 'Invalid API key.'))));
    $order = new WC_Order(62, '1000');

    $res = $g->process_payment(62);

    check($res['result'] === 'failure', 'failure');
    check(count(Stubs::$notices) === 1 && Stubs::$notices[0][0] === 'error', 'customer notice');
    check(in_array('ElyonPay: Invalid API key.', $order->notes, true), 'order note with the API message');
});

test('currency: a shop in another currency than the account never sends the customer to pay', function () {
    // The API takes no currency and reads the amount in the account's: 90 EUR would become 90 XAF.
    Stubs::$currency = 'EUR';
    $g     = gateway(array('test_api_key' => KEY), array(link_response('CM01eur'), tx('CM01eur', 'WAITING_FOR_PAYMENT', 90, 'XAF')));
    $order = new WC_Order(70, '90');

    $res = $g->process_payment(70);

    check($res['result'] === 'failure', 'no redirect to the payment page');
    check(count(Stubs::$notices) === 1 && Stubs::$notices[0][0] === 'error', 'customer told the method is not available');
    check((bool) preg_grep('/CM01eur abandonné : la commande est en EUR, le compte ElyonPay encaisse en XAF/', $order->notes), 'order note names both currencies: ' . json_encode($order->notes));
    check(!isset($order->meta[ElyonPay_WC_Gateway::META_LATEST]) && Stubs::$cron === array(), 'link not kept, no re-check');
    check($g->account_currency() === 'XAF' && !$g->is_available(), 'currency learned; ElyonPay now hidden at checkout');

    // Next order: refused before any API call.
    $g->http_client = new Fake_Api(array());
    $res = $g->process_payment((new WC_Order(71, '90'))->get_id());
    check($res['result'] === 'failure' && $g->http_client->requests === array(), 'refused upfront, no link created');
});

test('currency: once learned, a matching shop pays with no extra call', function () {
    $g = gateway(array('test_api_key' => KEY), array(link_response('CM01one'), tx('CM01one', 'WAITING_FOR_PAYMENT', 1000), link_response('CM01two')));
    new WC_Order(72, '1000');
    new WC_Order(73, '1000');
    $g->process_payment(72);
    $res = $g->process_payment(73);

    check($res['result'] === 'success', 'second order redirected');
    check(count($g->http_client->requests) === 3, 'currency read once, not on every order');
    check($g->is_available(), 'available');
});

test('currency: an unreadable currency does not block the payment', function () {
    $g     = gateway(array('test_api_key' => KEY), array(link_response('CM01aaa'), new ElyonPay\Exception\ApiException('HTTP transport error (28): timeout')));
    $order = new WC_Order(74, '1000');

    $res = $g->process_payment(74);

    check($res['result'] === 'success', 'payment goes ahead as before');
    check($g->account_currency() === '', 'still unknown, tried again next time');
});

test('currency: another key, or the other environment, is another account learned anew', function () {
    $g = gateway(array('test_api_key' => KEY), array(link_response('CM01aaa'), tx('CM01aaa', 'WAITING_FOR_PAYMENT', 1000, 'XAF')));
    new WC_Order(75, '1000');
    $g->process_payment(75);
    check($g->account_currency() === 'XAF', 'learned for this key');

    Stubs::$currency = 'EUR';
    $other = gateway(array('test_api_key' => 'pk_live_egt_ffeeddccbbaa99887766554433221100'), array());
    check($other->account_currency() === '' && $other->is_available(), 'another key: unknown, not hidden');

    $live = gateway(array('testmode' => 'no', 'live_api_key' => KEY), array());
    check($live->account_currency() === '', 'same key in live mode: unknown');

});

// --- Parcel tracking -------------------------------------------------------------------------

/** A paid order: $paid is the uuid it was paid with, $uuids every link created for it. */
function shipped_order($id, $paid, array $uuids, $status = 'processing')
{
    $order                 = paid_attempt_order($id, '15000', $uuids);
    $order->status         = $status;
    $order->transaction_id = $paid;
    return $order;
}
function tracking_items(array ...$items) { return array_map(static function ($i) { return array_merge(array('tracking_provider' => '', 'custom_tracking_provider' => '', 'custom_tracking_link' => '', 'date_shipped' => ''), $i); }, $items); }
function shipment_ok($created = true) { return ok($created ? 201 : 200, array('created' => $created, 'shipment' => array('id' => 1))); }
function refusal($code, $status = 400) { return ok($status, array('code' => $code, 'message' => array($code . ' message'))); }
function sync_events() { return array_values(array_filter(Stubs::$cron, static function ($e) { return $e[1] === ElyonPay_WC_Shipments::HOOK; })); }

test('tracking: a Shipment Tracking number goes to the sale the order was paid with', function () {
    $g     = gateway(array('test_api_key' => KEY), array(shipment_ok()));
    $order = shipped_order(80, 'CM01paid', array('CM01paid', 'CM01late'));
    $order->meta[ElyonPay_WC_Shipments::META_TRACKING_ITEMS] = tracking_items(array('tracking_number' => 'ab 123 456 789 fr', 'custom_tracking_provider' => 'La Poste', 'custom_tracking_link' => 'https://www.laposte.fr/outils/suivre-vos-envois?code=AB123456789FR', 'date_shipped' => '1765400000'));

    $out = (new ElyonPay_WC_Shipments($g))->sync($order);

    check($out === 'sent', 'sent: ' . $out);
    $req = $g->http_client->requests[0];
    check($req['method'] === 'POST' && $req['url'] === 'https://api.elyonpay.net/api/transactions/CM01paid/shipments', 'paid uuid, not the latest link: ' . $req['url']);
    check($req['headers']['Authorization'] === 'Bearer ' . KEY, 'API key');
    $body = json_decode($req['body'], true);
    check($body === array('tracking_number' => 'ab 123 456 789 fr', 'carrier' => 'La Poste', 'tracking_url' => 'https://www.laposte.fr/outils/suivre-vos-envois?code=AB123456789FR', 'shipped_at' => gmdate('c', 1765400000)), 'payload: ' . $req['body']);
    check($order->meta[ElyonPay_WC_Shipments::META_SENT] === array('AB123456789FR'), 'remembered, normalised');
    check(count($order->notes) === 1 && strpos($order->notes[0], 'transmis à ElyonPay') !== false, 'one note');

    check((new ElyonPay_WC_Shipments($g))->sync($order) === 'nothing', 'second run: nothing left');
    check(count($g->http_client->requests) === 1, 'no second call');
});

test('tracking: a provider slug stands in for the carrier name; a replay adds no note', function () {
    $g     = gateway(array('test_api_key' => KEY), array(shipment_ok(false)));
    $order = shipped_order(81, 'CM01paid', array('CM01paid'));
    $order->meta[ElyonPay_WC_Shipments::META_TRACKING_ITEMS] = tracking_items(array('tracking_number' => '1Z999AA10123456784', 'tracking_provider' => 'ups'));

    check((new ElyonPay_WC_Shipments($g))->sync($order) === 'sent', 'sent');
    check(json_decode($g->http_client->requests[0]['body'], true) === array('tracking_number' => '1Z999AA10123456784', 'carrier' => 'ups'), 'empty fields left out');
    check($order->notes === array(), 'already known to ElyonPay: no note');
});

test('tracking: nothing is sent for an unpaid order, a foreign uuid, or with the option off', function () {
    $items = tracking_items(array('tracking_number' => 'AB123456789FR'));

    $g      = gateway(array('test_api_key' => KEY), array());
    $unpaid = shipped_order(82, 'CM01paid', array('CM01paid'), 'pending');
    $unpaid->meta[ElyonPay_WC_Shipments::META_TRACKING_ITEMS] = $items;
    check((new ElyonPay_WC_Shipments($g))->sync($unpaid) === 'skipped', 'unpaid: skipped');

    $foreign = shipped_order(83, 'CM01typed', array('CM01paid'));
    $foreign->meta[ElyonPay_WC_Shipments::META_TRACKING_ITEMS] = $items;
    check((new ElyonPay_WC_Shipments($g))->sync($foreign) === 'skipped', 'transaction id not created by this site: skipped');

    $off   = gateway(array('test_api_key' => KEY, 'send_tracking' => 'no'), array());
    $order = shipped_order(84, 'CM01paid', array('CM01paid'));
    $order->meta[ElyonPay_WC_Shipments::META_TRACKING_ITEMS] = $items;
    check((new ElyonPay_WC_Shipments($off))->sync($order) === 'skipped', 'option off: skipped');

    check($g->http_client->requests === array() && $off->http_client->requests === array(), 'no call at all');
});

test('tracking: a final refusal is set aside with its reason and never retried', function () {
    $g     = gateway(array('test_api_key' => KEY), array(refusal('INVALID_TRACKING_NUMBER'), shipment_ok()));
    $order = shipped_order(85, 'CM01paid', array('CM01paid'));
    $order->meta[ElyonPay_WC_Shipments::META_TRACKING_ITEMS] = tracking_items(array('tracking_number' => 'X?'), array('tracking_number' => 'AB123456789FR'));

    $out = (new ElyonPay_WC_Shipments($g))->run_scheduled($order, 0);

    check($out === 'sent', 'the good number still goes: ' . $out);
    check(array_keys($order->meta[ElyonPay_WC_Shipments::META_REFUSED]) === array('X?'), 'refused number kept with its reason');
    check($order->meta[ElyonPay_WC_Shipments::META_SENT] === array('AB123456789FR'), 'the other one sent');
    check(sync_events() === array(), 'no retry planned');
    check(strpos($order->notes[0], 'refuse le suivi du colis X?') !== false, 'merchant told why');
});

test('tracking: a date ElyonPay will not take is dropped, the number is kept', function () {
    $g     = gateway(array('test_api_key' => KEY), array(refusal('INVALID_SHIPPED_AT'), shipment_ok()));
    $order = shipped_order(86, 'CM01paid', array('CM01paid'));
    $order->meta[ElyonPay_WC_Shipments::META_TRACKING_ITEMS] = tracking_items(array('tracking_number' => 'AB123456789FR', 'date_shipped' => '1000'));

    check((new ElyonPay_WC_Shipments($g))->sync($order) === 'sent', 'sent');
    $second = json_decode($g->http_client->requests[1]['body'], true);
    check(!isset($second['shipped_at']) && $second['tracking_number'] === 'AB123456789FR', 'resent without the date');
});

test('tracking: ElyonPay not ready yet is retried on the schedule, then the merchant is told once', function () {
    $responses = array();
    for ($i = 0; $i <= count(ElyonPay_WC_Shipments::RETRY_DELAYS); $i++) {
        $responses[] = refusal('NOT_SHIPPABLE');
    }
    $g     = gateway(array('test_api_key' => KEY), $responses);
    $order = shipped_order(87, 'CM01paid', array('CM01paid'));
    $order->meta[ElyonPay_WC_Shipments::META_TRACKING_ITEMS] = tracking_items(array('tracking_number' => 'AB123456789FR'));
    $shipments = new ElyonPay_WC_Shipments($g);

    check($shipments->run_scheduled($order, 0) === 'retry', 'retry');
    $events = sync_events();
    check(count($events) === 1 && $events[0][2] === array(87, 1) && $events[0][0] >= time() + 299, 'next attempt in 5 minutes, numbered');
    check($order->notes === array(), 'no note while retrying');

    for ($attempt = 1; $attempt <= count(ElyonPay_WC_Shipments::RETRY_DELAYS); $attempt++) {
        $shipments->run_scheduled($order, $attempt);
    }
    check(count(sync_events()) === count(ElyonPay_WC_Shipments::RETRY_DELAYS), 'one event per delay, no more');
    check(count($order->notes) === 1 && strpos($order->notes[0], 'après plusieurs essais') !== false, 'one note when retries run out');
    check(!isset($order->meta[ElyonPay_WC_Shipments::META_SENT][0]), 'not marked sent');
});

test('tracking: a completed order with no tracking yet is looked at again, without calling ElyonPay', function () {
    $g     = gateway(array('test_api_key' => KEY), array());
    $order = shipped_order(88, 'CM01paid', array('CM01paid'), 'completed');

    check((new ElyonPay_WC_Shipments($g))->run_scheduled($order, 0) === 'nothing', 'nothing');
    check(count(sync_events()) === 1, 're-check planned');
    check($g->http_client->requests === array(), 'no call');

    $processing = shipped_order(89, 'CM01paid', array('CM01paid'));
    Stubs::$cron = array();
    (new ElyonPay_WC_Shipments($g))->run_scheduled($processing, 0);
    check(sync_events() === array(), 'an order not shipped yet is not polled');
});

test('tracking: an order save with a new number queues one send; nothing new, nothing queued', function () {
    gateway(array('test_api_key' => KEY), array());
    $order = shipped_order(90, 'CM01paid', array('CM01paid'));

    ElyonPay_WC_Shipments::on_update(90, $order);
    check(sync_events() === array(), 'no tracking: nothing queued');

    $order->meta[ElyonPay_WC_Shipments::META_TRACKING_ITEMS] = tracking_items(array('tracking_number' => 'AB123456789FR'));
    ElyonPay_WC_Shipments::on_update(90, $order);
    ElyonPay_WC_Shipments::on_post_meta(1, 90, ElyonPay_WC_Shipments::META_TRACKING_ITEMS);
    $events = sync_events();
    check(count($events) === 1 && $events[0][2] === array(90, 0), 'queued once: ' . json_encode($events));
    check(!isset($order->meta[ElyonPay_WC_Shipments::META_SENT]), 'the save itself writes nothing to the order');

    $order->meta[ElyonPay_WC_Shipments::META_SENT] = array('AB123456789FR');
    Stubs::$cron = array();
    ElyonPay_WC_Shipments::on_update(90, $order);
    check(sync_events() === array(), 'already sent: nothing queued');
});

test('tracking: a number typed in the order screen is kept and queued, only with a valid nonce', function () {
    gateway(array('test_api_key' => KEY), array());
    $order = shipped_order(91, 'CM01paid', array('CM01paid'));

    $_POST = array('elyonpay_shipment_nonce' => 'forged', 'elyonpay_tracking_number' => 'AB123456789FR');
    ElyonPay_WC_Shipments::save_meta_box(91);
    check(!isset($order->meta[ElyonPay_WC_Shipments::META_MANUAL]), 'bad nonce: ignored');

    Stubs::$can = false;
    $_POST['elyonpay_shipment_nonce'] = 'nonce';
    ElyonPay_WC_Shipments::save_meta_box(91);
    check(!isset($order->meta[ElyonPay_WC_Shipments::META_MANUAL]), 'no capability: ignored');

    Stubs::$can = true;
    $_POST += array('elyonpay_carrier' => '<b>DHL</b>', 'elyonpay_tracking_url' => 'javascript:alert(1)');
    ElyonPay_WC_Shipments::save_meta_box(91);
    check($order->meta[ElyonPay_WC_Shipments::META_MANUAL] === array(array('tracking_number' => 'AB123456789FR', 'carrier' => 'DHL', 'tracking_url' => '')), 'kept, sanitised: ' . json_encode($order->meta[ElyonPay_WC_Shipments::META_MANUAL]));
    check(count(sync_events()) === 1, 'queued');
    check(array_keys(ElyonPay_WC_Shipments::collect($order)) === array('AB123456789FR'), 'collected like the others');
});

// --- Receipt confirmation --------------------------------------------------------------------

/** An order paid with the given uuid whose ElyonPay sale was last read in $state. */
function held_order($id, $uuid, $state = 'WAITING_FOR_DELIVERY', $mode = 'live')
{
    $order = paid_attempt_order($id, '15000', array($uuid));
    $order->status         = 'processing';
    $order->transaction_id = $uuid;
    $order->meta[ElyonPay_WC_Gateway::META_STATE] = $state;
    if ($mode !== null) {
        $order->meta[ElyonPay_WC_Gateway::META_MODE] = $mode;
    }
    return $order;
}

function confirmation()
{
    ElyonPay_WC_Delivery_Confirmation::reset();
    return new ElyonPay_WC_Delivery_Confirmation(gateway(array('test_api_key' => KEY), array()));
}

test('receipt: a held sale gets the ElyonPay page of its own environment, with the reference only', function () {
    $c = confirmation();
    check($c->url(held_order(100, 'CM01held')) === 'https://app.elyonpay.org/customer/confirm-delivery.html?ref=CM01held', 'live order: app.elyonpay.org');
    check($c->url(held_order(101, 'CM01test', 'PENDING', 'test')) === 'https://app.elyonpay.net/customer/confirm-delivery.html?ref=CM01test', 'test order, old state name: app.elyonpay.net');
    // The shop is in test mode here: an order without the meta (sent before 1.4.0) follows it.
    check(strpos($c->url(held_order(102, 'CM01old', 'DELIVERING', null)), 'https://app.elyonpay.net/') === 0, 'no mode recorded: the current setting');
});

test('receipt: no button when there is nothing to confirm', function () {
    $c = confirmation();
    check($c->url(held_order(110, 'CM01done', 'DELIVERED')) === '', 'already delivered (or never held)');
    check($c->url(held_order(111, 'CM01none', '')) === '', 'state never read');

    $refunded = held_order(112, 'CM01ref');
    $refunded->status = 'refunded';
    check($c->url($refunded) === '', 'refunded order');

    $unpaid = held_order(113, 'CM01unp');
    $unpaid->status = 'pending';
    check($c->url($unpaid) === '', 'unpaid order');

    // The transaction id field can be edited by hand: only a uuid this site created counts.
    $edited = held_order(114, 'CM01own');
    $edited->transaction_id = 'CM01other';
    check($c->url($edited) === '', 'transaction id typed by hand');
});

test('receipt: My Account lists the action, the order page explains it, never on the order-received page', function () {
    ElyonPay_WC_Delivery_Confirmation::reset();
    gateway(array('test_api_key' => KEY), array());
    $order = held_order(120, 'CM01acc');

    $actions = ElyonPay_WC_Delivery_Confirmation::my_orders_actions(array('view' => array('url' => 'v', 'name' => 'Voir')), $order);
    check(array_keys($actions) === array('view', ElyonPay_WC_Delivery_Confirmation::ACTION), 'action added after the others');
    check($actions[ElyonPay_WC_Delivery_Confirmation::ACTION]['url'] === 'https://app.elyonpay.org/customer/confirm-delivery.html?ref=CM01acc', 'links the page');

    ob_start();
    ElyonPay_WC_Delivery_Confirmation::order_details($order);
    $html = ob_get_clean();
    check(strpos($html, 'href="https://app.elyonpay.org/customer/confirm-delivery.html?ref=CM01acc"') !== false, 'block with the link');

    Stubs::$order_received_page = true;
    ob_start();
    ElyonPay_WC_Delivery_Confirmation::order_details($order);
    check(ob_get_clean() === '', 'nothing on the order-received page');

    $done = held_order(121, 'CM01dlv', 'DELIVERED');
    check(ElyonPay_WC_Delivery_Confirmation::my_orders_actions(array(), $done) === array(), 'no action once delivered');
});

test('receipt: the state comes from the API at payment, then from each webhook; DELIVERED drops the button', function () {
    $order = paid_attempt_order(130, '15000', array('CM01flow'));
    $g     = gateway(array('test_api_key' => KEY), array(tx('CM01flow', 'WAITING_FOR_DELIVERY', 15000), tx('CM01flow', 'DELIVERED', 15000)));

    $g->process_webhook(notification('CM01flow'), array(), query_for($order));
    check($order->status === 'processing', 'held sale: the order is paid');
    check($order->meta[ElyonPay_WC_Gateway::META_STATE] === 'WAITING_FOR_DELIVERY', 'state kept');
    check((new ElyonPay_WC_Delivery_Confirmation($g))->url($order) !== '', 'button shown');

    $g->process_webhook(notification('CM01flow', 'transaction.delivered'), array(), query_for($order));
    check($order->meta[ElyonPay_WC_Gateway::META_STATE] === 'DELIVERED', 'state updated');
    check((new ElyonPay_WC_Delivery_Confirmation($g))->url($order) === '', 'button gone');
    check(count(array_filter($order->notes, static function ($n) { return strpos($n, 'Réception confirmée') === 0; })) === 1, 'one note for the merchant');
});

test('receipt: a sale that is not held is DELIVERED at payment and never shows the button', function () {
    $order = paid_attempt_order(131, '15000', array('CM01imm'));
    $g     = gateway(array('test_api_key' => KEY), array(tx('CM01imm', 'DELIVERED', 15000)));
    $g->process_webhook(notification('CM01imm', 'transaction.delivered'), array(), query_for($order));

    check($order->status === 'processing' && $order->meta[ElyonPay_WC_Gateway::META_STATE] === 'DELIVERED', 'paid, delivered');
    check((new ElyonPay_WC_Delivery_Confirmation($g))->url($order) === '', 'no button');
    check(count(array_filter($order->notes, static function ($n) { return strpos($n, 'Réception confirmée') === 0; })) === 0, 'no receipt note');
});

test('receipt: another attempt of the same order never writes the state', function () {
    $order = held_order(132, 'CM01paid2');
    $order->meta[ElyonPay_WC_Gateway::META_ALL] = array('CM01paid2', 'CM01late2');
    $g = gateway(array('test_api_key' => KEY), array(tx('CM01late2', 'DELIVERED', 15000)));
    $g->process_webhook(notification('CM01late2', 'transaction.delivered'), array(), query_for($order));

    check($order->meta[ElyonPay_WC_Gateway::META_STATE] === 'WAITING_FOR_DELIVERY', 'the paid sale keeps its state');
});

test('process_payment records the environment the customer is sent to pay in', function () {
    $g     = gateway(array('test_api_key' => KEY), array(link_response('CM01env'), tx('CM01env', 'WAITING_FOR_PAYMENT', 15000)));
    $order = new WC_Order(133, '15000');
    $g->process_payment(133);
    check($order->meta[ElyonPay_WC_Gateway::META_MODE] === 'test', 'test');
});

echo $failures === 0 ? "\nOK ($count checks)\n" : "\n$failures/$count checks FAILED\n";
exit($failures === 0 ? 0 : 1);
