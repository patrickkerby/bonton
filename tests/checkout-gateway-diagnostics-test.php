<?php
/**
 * Gateway diagnostics tests. Synthetic, redacted fixtures only.
 *
 *   php web/app/themes/bonton/tests/checkout-gateway-diagnostics-test.php
 *
 * Runs without WordPress; the few functions the module needs are stubbed.
 */

namespace {
    if (PHP_SAPI !== 'cli') {
        exit;
    }

    $GLOBALS['gd_hooks'] = [];
    $GLOBALS['gd_logs'] = [];
    $GLOBALS['gd_did'] = [];

    function add_action($hook, $cb, $prio = 10, $args = 1) { $GLOBALS['gd_hooks'][$hook][] = $cb; }
    function did_action($hook) { return !empty($GLOBALS['gd_did'][$hook]); }
    function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
    function wp_salt($scheme = 'auth') { return 'test-salt'; }

    class GD_Logger
    {
        public function warning($message, $context)
        {
            $GLOBALS['gd_logs'][] = ['message' => $message, 'context' => $context];
        }
    }
    function wc_get_logger() { return new GD_Logger(); }

    class GD_Session
    {
        public $data = [];
        public function get($key, $default = null) { return array_key_exists($key, $this->data) ? $this->data[$key] : $default; }
        public function set($key, $value) { $this->data[$key] = $value; }
    }
    class GD_WC
    {
        public $session;
    }
    $GLOBALS['gd_wc'] = new GD_WC();
    $GLOBALS['gd_wc']->session = new GD_Session();
    function WC() { return $GLOBALS['gd_wc']; }

    class WC_Order
    {
        public $id;
        public $billing;
        public $total;
        public function __construct($id, $billing, $total)
        {
            $this->id = $id;
            $this->billing = $billing;
            $this->total = $total;
        }
        public function get_id() { return $this->id; }
        public function get_total() { return $this->total; }
        public function get_billing_address_1() { return $this->billing['address_1']; }
        public function get_billing_address_2() { return $this->billing['address_2']; }
        public function get_billing_city() { return $this->billing['city']; }
        public function get_billing_state() { return $this->billing['province']; }
        public function get_billing_country() { return $this->billing['country']; }
        public function get_billing_postcode() { return $this->billing['postal_code']; }
    }

    // Stand-ins for the Moneris API and request objects the hook passes.
    class GD_Request
    {
        public $order;
        public $type;
        public function __construct($order = null, $type = '') { $this->order = $order; $this->type = $type; }
        public function get_order() { return $this->order; }
        public function get_type() { return $this->type; }
    }
    class GD_Api
    {
        public $request;
        public function __construct($request) { $this->request = $request; }
        public function get_request() { return $this->request; }
    }

    require dirname(__DIR__) . '/app/checkout-gateway-diagnostics.php';
}

namespace App {
    $failures = 0;
    $checks = 0;

    function check($label, $cond)
    {
        global $failures, $checks;
        $checks++;
        if (!$cond) {
            $failures++;
            echo "FAIL  {$label}\n";
        }
    }

    // Registration: nothing listens on the Moneris hook until gateways exist,
    // so the plugin's own API logging still turns on.
    check('not registered at load', empty($GLOBALS['gd_hooks']['wc_moneris_api_request_performed']));
    foreach ($GLOBALS['gd_hooks']['init'] as $cb) {
        $cb();
    }
    check('init before gateways: still not registered', empty($GLOBALS['gd_hooks']['wc_moneris_api_request_performed']));
    foreach ($GLOBALS['gd_hooks']['wc_payment_gateways_initialized'] as $cb) {
        $cb();
    }
    check('registered after gateways initialized', count($GLOBALS['gd_hooks']['wc_moneris_api_request_performed']) === 1);
    bonton_gateway_diag_register();
    check('registered only once', count($GLOBALS['gd_hooks']['wc_moneris_api_request_performed']) === 1);

    $billing = ['address_1' => '1 Test St', 'address_2' => '', 'city' => 'Edmonton', 'province' => 'AB', 'country' => 'CA', 'postal_code' => 'T5J 0A1'];
    $secret_token = 'SECRET-API-TOKEN-123';
    $secret_email = 'customer@example.test';
    $secret_card_token = 'ot-CARDTOKEN987';

    function preload_body($ticket_total, $billing, $token, $email)
    {
        return json_encode([
            'store_id' => 'store1', 'api_token' => $token, 'checkout_id' => 'chk1', 'environment' => 'prod',
            'action' => 'preload', 'txn_total' => $ticket_total,
            'contact_details' => ['first_name' => 'A', 'last_name' => 'B', 'email' => $email, 'phone' => '555'],
            'billing_details' => $billing,
        ]);
    }
    function receipt_body($ticket, $token)
    {
        return json_encode(['store_id' => 'store1', 'api_token' => $token, 'checkout_id' => 'chk1', 'environment' => 'prod', 'action' => 'receipt', 'ticket' => $ticket]);
    }
    function fire($request_body, $response_body, $http, $order = null, $type = '')
    {
        $GLOBALS['gd_logs'] = [];
        bonton_gateway_diag_on_request(
            ['method' => 'POST', 'uri' => 'x', 'body' => $request_body, 'duration' => '0.25s'],
            ['code' => $http, 'message' => 'OK', 'body' => $response_body],
            new \GD_Api(new \GD_Request($order, $type))
        );

        return $GLOBALS['gd_logs'] ? $GLOBALS['gd_logs'][0]['context'] : null;
    }

    // 1. Preload, then an approved Amex receipt with AVS U and 3DS disabled.
    $ticket = 'TICKET-AAA-111';
    $ctx = fire(preload_body('42.50', $billing, $secret_token, $secret_email), json_encode(['response' => ['success' => 'true', 'ticket' => $ticket]]), 200);
    check('preload logged', $ctx && $ctx['stage'] === 'preload' && !empty($ctx['ticket_fp']));
    $order = new \WC_Order(501, $billing, 42.5);
    $receipt = ['response' => ['success' => 'true', 'receipt' => ['result' => 'a', 'cc' => [
        'response_code' => '027', 'card_type' => 'AX', 'first6last4' => '371234****1234',
        'tokenize' => ['success' => 'true', 'data_key' => $secret_card_token],
        'fraud' => ['avs' => ['code' => 'U', 'status' => 'success'], 'cvd' => ['code' => '1M', 'status' => 'success'], '3d_secure' => ['status' => 'disabled', 'details' => []]],
    ]]]];
    $ctx = fire(receipt_body($ticket, $secret_token), json_encode($receipt), 200, $order);
    check('receipt: approved code 027', $ctx['stage'] === 'receipt' && $ctx['code'] === '027');
    check('receipt: AVS U kept as a code, not a verdict', $ctx['avs']['code'] === 'U');
    check('receipt: 3DS disabled recorded', $ctx['tds']['status'] === 'disabled');
    check('receipt: preload linked, billing and total unchanged', $ctx['preload_seen'] === true && $ctx['billing'] === 'match' && $ctx['total'] === 'match');
    check('receipt: ticket age measured', is_int($ctx['ticket_age_s']));
    check('receipt: same ticket fingerprint as preload', $ctx['ticket_fp'] === bonton_gateway_diag_hmac('ticket', $ticket, 16));
    check('approved receipt is not a final outcome', bonton_gateway_diag_event_kind($ctx) === 'approved');

    // 2. $0 completion right after: a reversal, tied to the same attempt.
    $xml_req = '<request><store_id>store1</store_id><api_token>' . $secret_token . '</api_token><completion><order_id>501</order_id><comp_amount>0.00</comp_amount><txn_number>1-0_1</txn_number></completion></request>';
    $xml_res = '<response><receipt><ReceiptId>501</ReceiptId><ResponseCode>001</ResponseCode><ISO>01</ISO><Complete>true</Complete><TimedOut>false</TimedOut></receipt></response>';
    $rev = fire($xml_req, $xml_res, 200, $order, 'completion');
    check('reversal detected from $0 completion', $rev['stage'] === 'reversal' && $rev['code'] === '001');
    check('reversal carries the receipt attempt id', $rev['attempt'] === $ctx['attempt']);
    $cap = fire(str_replace('0.00', '42.50', $xml_req), $xml_res, 200, $order, 'completion');
    check('non-zero completion is a capture', $cap['stage'] === 'capture');

    // 3. Invalid ticket on receipt.
    $ctx = fire(receipt_body('TICKET-UNKNOWN', $secret_token), json_encode(['response' => ['success' => 'false', 'error' => ['ticket' => 'Invalid ticket']]]), 200, $order);
    check('invalid ticket classified', $ctx['error_kind'] === 'invalid_ticket' && $ctx['error_fields'] === ['ticket']);
    check('no preload seen: billing unknown, not mismatch', $ctx['preload_seen'] === false && $ctx['billing'] === 'unknown');

    // 4. Billing changed after the ticket was preloaded.
    $ticket2 = 'TICKET-BBB-222';
    fire(preload_body('42.50', $billing, $secret_token, $secret_email), json_encode(['response' => ['success' => 'true', 'ticket' => $ticket2]]), 200);
    $moved = new \WC_Order(502, array_merge($billing, ['postal_code' => 'T6E 1Z9']), 47.00);
    $ctx = fire(receipt_body($ticket2, $secret_token), json_encode(['response' => ['success' => 'true', 'receipt' => ['result' => 'd']]]), 200, $moved);
    check('receipt with no transaction', $ctx['error_kind'] === 'receipt_without_transaction');
    check('billing changed since preload', $ctx['billing'] === 'mismatch');
    check('total changed since preload', $ctx['total'] === 'mismatch');
    check('case and spacing differences are not a change', bonton_gateway_diag_normalize_billing(array_merge($billing, ['postal_code' => 't5j0a1', 'city' => 'EDMONTON'])) === bonton_gateway_diag_normalize_billing($billing));
    $ctx = fire(receipt_body($ticket2, $secret_token), json_encode(['response' => ['success' => 'true', 'receipt' => ['result' => 'd']]]), 200, $moved);
    check('second receipt for the same ticket counted', $ctx['receipt_n'] === 2);

    // 5. Bank decline, transport failure, unreadable and empty responses.
    $ctx = fire(receipt_body($ticket, $secret_token), json_encode(['response' => ['success' => 'true', 'receipt' => ['result' => 'd', 'cc' => ['response_code' => '481']]]]), 200, $order);
    check('decline', bonton_gateway_diag_event_kind($ctx) === 'declined');
    $ctx = fire(receipt_body($ticket, $secret_token), '', null, $order);
    check('transport failure', $ctx['transport'] === true && bonton_gateway_diag_event_kind($ctx) === 'transport');
    $ctx = fire(receipt_body($ticket, $secret_token), '<html>502 Bad Gateway</html>', 502, $order);
    check('unreadable response', $ctx['error_kind'] === 'unparseable_response' && $ctx['http'] === 502);
    $ctx = fire($xml_req, '', 200, $order, 'completion');
    check('empty XML response', $ctx['error_kind'] === 'empty_response');

    // 6. Nothing secret or personal reaches the log.
    $all = '';
    foreach ([
        fire(preload_body('42.50', $billing, $secret_token, $secret_email), json_encode(['response' => ['success' => 'true', 'ticket' => $ticket]]), 200),
        fire(receipt_body($ticket, $secret_token), json_encode($receipt), 200, $order),
        fire($xml_req, $xml_res, 200, $order, 'completion'),
    ] as $c) {
        $all .= json_encode($c) . ' ' . $GLOBALS['gd_logs'][0]['message'];
    }
    foreach ([$secret_token, $secret_email, $secret_card_token, $ticket, '1 Test St', 'T5J', '371234', '1234****'] as $secret) {
        check('not logged: ' . $secret, stripos($all, $secret) === false);
    }

    // 7. Garbage in never throws, and still logs something useful.
    $threw = false;
    try {
        bonton_gateway_diag_on_request(null, null, null);
        bonton_gateway_diag_on_request('x', 5, new \stdClass());
        bonton_gateway_diag_on_request(['body' => ['not' => 'a string']], ['code' => 'abc'], null);
    } catch (\Throwable $e) {
        $threw = true;
    }
    check('malformed arguments never throw', !$threw);

    // 8. Aggregation for the report.
    $events = [
        ['stage' => 'preload', 'at' => 100, 'success' => true],
        ['stage' => 'preload', 'at' => 101, 'success' => false, 'error_kind' => 'billing_field'],
        ['stage' => 'receipt', 'at' => 110, 'order_id' => 1, 'code' => '027', 'preload_seen' => true, 'ticket_age_s' => 30],
        ['stage' => 'reversal', 'at' => 111, 'order_id' => 1, 'code' => '001'],
        ['stage' => 'receipt', 'at' => 120, 'order_id' => 2, 'error_kind' => 'invalid_ticket', 'preload_seen' => true, 'ticket_age_s' => 45, 'billing' => 'match', 'total' => 'match'],
        ['stage' => 'receipt', 'at' => 130, 'order_id' => 2, 'error_kind' => 'receipt_without_transaction', 'preload_seen' => true, 'ticket_age_s' => 320, 'billing' => 'mismatch', 'total' => 'match', 'receipt_n' => 2],
        ['stage' => 'receipt', 'at' => 140, 'order_id' => 3, 'error_kind' => 'invalid_ticket', 'preload_seen' => false],
        ['stage' => 'receipt', 'at' => 150, 'order_id' => 4, 'code' => '481'],
    ];
    $sum = bonton_gateway_diag_aggregate($events, [1 => 'failed', 2 => 'paid', 3 => 'failed', 4 => 'failed']);
    check('receipt count', $sum['receipts'] === 5);
    check('receipt kinds', $sum['receipt_kinds'] === ['invalid_ticket' => 2, 'approved' => 1, 'receipt_without_transaction' => 1, 'declined' => 1]);
    check('failed receipt ages', $sum['failed_receipt_age'] === ['under_60s' => 1, '60_300s' => 0, '300_600s' => 1, 'over_600s' => 0, 'no_preload_seen' => 1]);
    check('billing change counted, missing evidence stays unknown', $sum['failed_receipt_billing'] === ['match' => 1, 'mismatch' => 1, 'unknown' => 1]);
    check('reused ticket counted', $sum['failed_receipt_reused'] === 1);
    check('failed receipts later paid, per order', $sum['failed_receipt_orders'] === 2 && $sum['failed_receipt_now_paid'] === 1);
    check('reversals and preload errors', $sum['reversals'] === 1 && $sum['preloads'] === 2 && $sum['preload_errors'] === ['billing_field' => 1]);
    check('time range', $sum['since'] === 100 && $sum['until'] === 150);

    // 9. Log lines round-trip through the report parser.
    $line = '2026-12-15T10:00:00+00:00 WARNING Gateway receipt · #2 · invalid_ticket CONTEXT: ' . json_encode(['stage' => 'receipt', 'order_id' => 2, 'error_kind' => 'invalid_ticket']) . "\n";
    $parsed = bonton_gateway_diag_parse_line($line, new \DateTime('2026-12-01'), new \DateTime('2026-12-31'));
    check('log line parsed', $parsed && $parsed['error_kind'] === 'invalid_ticket' && $parsed['at'] === strtotime('2026-12-15T10:00:00+00:00'));
    check('other log lines ignored', bonton_gateway_diag_parse_line('2026-12-15T10:00:00+00:00 WARNING Order failed: #1', new \DateTime('2026-12-01'), new \DateTime('2026-12-31')) === null);

    echo ($failures ? "{$failures} of {$checks} checks failed" : "All {$checks} checks passed") . "\n";
    exit($failures ? 1 : 0);
}
