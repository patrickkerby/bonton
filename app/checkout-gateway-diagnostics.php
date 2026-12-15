<?php

namespace App;

/**
 * Moneris gateway diagnostics.
 *
 * Records one allowlisted log line per Moneris API request (ticket preload,
 * receipt lookup, capture, reversal, ...) so the checkout-health report can
 * tell apart why a payment ended "Transaction incomplete": an invalid or
 * stale ticket, a gateway error, a transport failure, or a billing/total
 * change between the ticket's preload and the receipt.
 *
 * Read-only with respect to payments: the listener only reads the data the
 * payment framework broadcasts after each request, never calls a method that
 * changes plugin state, and swallows every error. It never logs request or
 * response bodies (they contain the API token, card tokens and customer
 * details), raw tickets, addresses or emails. Tickets and billing details are
 * reduced to keyed HMAC fingerprints that only live in the customer's
 * WooCommerce session for an hour.
 *
 * A gateway approval logged here is not a final payment result: the plugin
 * applies its AVS/CVD/3DS rules after this hook runs, and may reverse the
 * authorization. The final outcome comes from the order's status.
 */

const BONTON_GATEWAY_DIAG_SOURCE = 'bonton-gateway-diagnostics';
const BONTON_GATEWAY_DIAG_SCHEMA = 1;
const BONTON_GATEWAY_DIAG_SESSION_KEY = 'bonton_gateway_diag_tickets';
const BONTON_GATEWAY_DIAG_SESSION_TTL = 3600;
const BONTON_GATEWAY_DIAG_SESSION_MAX = 8;

/*
 * The payment framework turns on Moneris's own API request logging only if
 * nothing else listens on wc_moneris_api_request_performed when a gateway is
 * constructed. Registering here at theme load would silently disable that
 * debug log, so register only once WooCommerce has built every gateway.
 */
add_action('wc_payment_gateways_initialized', __NAMESPACE__ . '\\bonton_gateway_diag_register', 99);
add_action('init', function () {
    // Gateways were already built before the theme loaded.
    if (did_action('wc_payment_gateways_initialized')) {
        bonton_gateway_diag_register();
    }
}, 99);

function bonton_gateway_diag_register()
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    add_action('wc_moneris_api_request_performed', __NAMESPACE__ . '\\bonton_gateway_diag_on_request', 99, 3);
}

/**
 * Listener for every Moneris API request. Never throws.
 */
function bonton_gateway_diag_on_request($request_data = [], $response_data = [], $api = null)
{
    try {
        $request_data  = is_array($request_data) ? $request_data : (array) $request_data;
        $response_data = is_array($response_data) ? $response_data : (array) $response_data;

        $request  = is_object($api) && method_exists($api, 'get_request') ? $api->get_request() : null;
        $order    = is_object($request) && method_exists($request, 'get_order') ? $request->get_order() : null;
        $xml_type = is_object($request) && method_exists($request, 'get_type') ? (string) $request->get_type() : '';

        $event = bonton_gateway_diag_extract([
            'request_body'  => isset($request_data['body']) && is_string($request_data['body']) ? $request_data['body'] : '',
            'response_body' => isset($response_data['body']) && is_string($response_data['body']) ? $response_data['body'] : '',
            'http'          => isset($response_data['code']) ? $response_data['code'] : null,
            'duration'      => isset($request_data['duration']) ? $request_data['duration'] : null,
            'xml_type'      => $xml_type,
            'order_id'      => $order instanceof \WC_Order ? $order->get_id() : null,
        ]);

        $event = bonton_gateway_diag_correlate($event, $order instanceof \WC_Order ? $order : null);
        bonton_gateway_diag_write($event);
    } catch (\Throwable $e) {
        // Diagnostics must never affect payment.
    }
}

/**
 * Turn one broadcast request/response into an allowlisted event.
 * Pure: reads only the arguments.
 *
 * The returned 'internal' key holds raw values needed for correlation (the
 * ticket, the preload's billing details and total). It is removed before
 * anything is written.
 */
function bonton_gateway_diag_extract(array $in)
{
    $event = [
        'schema'      => BONTON_GATEWAY_DIAG_SCHEMA,
        'stage'       => 'other',
        'order_id'    => !empty($in['order_id']) ? (int) $in['order_id'] : null,
        'http'        => is_numeric($in['http']) ? (int) $in['http'] : null,
        'duration_ms' => is_numeric(rtrim((string) $in['duration'], 's')) ? (int) round(1000 * floatval(rtrim((string) $in['duration'], 's'))) : null,
        'transport'   => false,
        'success'     => null,
        'code'        => null,
        'iso'         => null,
        'result'      => null,
        'card'        => null,
        'avs'         => null,
        'cvd'         => null,
        'tds'         => null,
        'error_kind'  => null,
        'error_fields' => [],
        'internal'    => ['ticket' => null, 'billing' => null, 'total' => null],
    ];

    // No HTTP status at all: the request never got a response (timeout,
    // DNS, TLS). The framework broadcasts these before rethrowing.
    if ($event['http'] === null || $event['http'] === 0) {
        $event['transport'] = true;
    }

    $req = bonton_gateway_diag_json($in['request_body']);
    if (is_array($req) && isset($req['action'])) {
        return bonton_gateway_diag_extract_checkout($event, $req, bonton_gateway_diag_json($in['response_body']));
    }

    return bonton_gateway_diag_extract_xml($event, (string) $in['xml_type'], (string) $in['request_body'], (string) $in['response_body']);
}

/**
 * Moneris Checkout (JSON) preload and receipt requests.
 */
function bonton_gateway_diag_extract_checkout(array $event, array $req, $res)
{
    $action = (string) $req['action'];
    $event['stage'] = in_array($action, ['preload', 'receipt'], true) ? $action : 'checkout_other';

    if ($action === 'preload') {
        $billing = isset($req['billing_details']) && is_array($req['billing_details']) ? $req['billing_details'] : [];
        $event['internal']['billing'] = $billing;
        $event['internal']['total']   = isset($req['txn_total']) ? (string) $req['txn_total'] : null;
    } elseif ($action === 'receipt' && isset($req['ticket']) && is_string($req['ticket'])) {
        $event['internal']['ticket'] = $req['ticket'];
    }

    if (!is_array($res)) {
        if (!$event['transport']) {
            $event['error_kind'] = 'unparseable_response';
        }
        return $event;
    }
    if (isset($res['response']) && is_array($res['response'])) {
        $res = $res['response'];
    }

    if (isset($res['success'])) {
        $event['success'] = in_array($res['success'], ['true', true, 1, '1'], true);
    }
    if ($action === 'preload' && isset($res['ticket']) && is_string($res['ticket'])) {
        $event['internal']['ticket'] = $res['ticket'];
    }

    if (isset($res['error'])) {
        list($event['error_kind'], $event['error_fields']) = bonton_gateway_diag_error_kind($res['error']);
    } elseif ($event['success'] === false) {
        $event['error_kind'] = 'unsuccessful_no_error';
    }

    $receipt = isset($res['receipt']) && is_array($res['receipt']) ? $res['receipt'] : null;
    if ($receipt) {
        $event['result'] = bonton_gateway_diag_token(isset($receipt['result']) ? $receipt['result'] : null, 4);
        $cc = isset($receipt['cc']) && is_array($receipt['cc']) ? $receipt['cc'] : [];
        $event['code'] = bonton_gateway_diag_code(isset($cc['response_code']) ? $cc['response_code'] : null);
        $event['iso']  = bonton_gateway_diag_token(isset($cc['iso_response_code']) ? $cc['iso_response_code'] : null, 4);
        $event['card'] = bonton_gateway_diag_token(isset($cc['card_type']) ? $cc['card_type'] : null, 4);

        $fraud = isset($cc['fraud']) && is_array($cc['fraud']) ? $cc['fraud'] : [];
        foreach (['avs' => 'avs', 'cvd' => 'cvd', 'tds' => '3d_secure'] as $key => $field) {
            if (isset($fraud[$field]) && is_array($fraud[$field])) {
                $f = $fraud[$field];
                $event[$key] = array_filter([
                    'code'   => bonton_gateway_diag_token(isset($f['code']) ? $f['code'] : null, 4),
                    'status' => bonton_gateway_diag_token(isset($f['status']) ? $f['status'] : null, 24),
                    'result' => bonton_gateway_diag_token(isset($f['result']) ? $f['result'] : null, 8),
                ], function ($v) {
                    return $v !== null;
                });
            }
        }
        if (isset($fraud['3d_secure']['details']['transStatus'])) {
            $event['tds'] = (array) $event['tds'];
            $event['tds']['trans'] = bonton_gateway_diag_token($fraud['3d_secure']['details']['transStatus'], 2);
        }

        if ($action === 'receipt' && $event['success'] && !$event['code'] && !$event['error_kind']) {
            // The case the plugin reports as "Transaction incomplete".
            $event['error_kind'] = 'receipt_without_transaction';
        }
    }

    return $event;
}

/**
 * Moneris XML API requests: authorization, capture, $0 reversal, saved-card
 * purchase, refunds, token management.
 */
function bonton_gateway_diag_extract_xml(array $event, $type, $request_body, $response_body)
{
    $stages = [
        'preauth'         => 'authorization',
        'res_preauth_cc'  => 'authorization',
        'purchase'        => 'purchase',
        'res_purchase_cc' => 'purchase',
        'refund'          => 'refund',
        'res_delete'      => 'token_delete',
        'res_add_cc'      => 'tokenize',
        'res_add_token'   => 'tokenize',
        'res_tokenize_cc' => 'tokenize',
    ];
    $type = preg_replace('/^us_/', '', $type);
    if ($type === 'completion') {
        // A reversal is a completion for $0.00.
        $amount = preg_match('#<comp_amount>\s*([0-9.]+)\s*</comp_amount>#', $request_body, $m) ? floatval($m[1]) : null;
        $event['stage'] = $amount === 0.0 ? 'reversal' : 'capture';
    } elseif (isset($stages[$type])) {
        $event['stage'] = $stages[$type];
    } elseif ($type !== '') {
        $event['stage'] = 'xml_other';
    }

    if ($response_body === '') {
        if (!$event['transport']) {
            $event['error_kind'] = 'empty_response';
        }
        return $event;
    }

    $tag = function ($name) use ($response_body) {
        return preg_match('#<' . $name . '>\s*([^<]*?)\s*</' . $name . '>#', $response_body, $m) ? $m[1] : null;
    };

    $event['code'] = bonton_gateway_diag_code($tag('ResponseCode'));
    $event['iso']  = bonton_gateway_diag_token($tag('ISO'), 4);
    $complete      = $tag('Complete');
    $timed_out     = $tag('TimedOut');
    $event['success'] = $complete === null ? null : strtolower($complete) === 'true';
    if ($timed_out !== null && strtolower($timed_out) === 'true') {
        $event['error_kind'] = 'gateway_timeout';
    } elseif ($event['code'] === null && $event['success'] === false) {
        $event['error_kind'] = 'incomplete';
    }
    $avs = bonton_gateway_diag_token($tag('AvsResultCode'), 4);
    $cvd = bonton_gateway_diag_token($tag('CvdResultCode'), 4);
    $event['avs'] = $avs !== null ? ['code' => $avs] : null;
    $event['cvd'] = $cvd !== null ? ['code' => $cvd] : null;

    return $event;
}

/**
 * Classify a Moneris Checkout "error" value without logging its text.
 *
 * @return array{0:string, 1:string[]} [kind, error field names]
 */
function bonton_gateway_diag_error_kind($error)
{
    $fields = [];
    $texts  = [];
    if (is_array($error)) {
        foreach ($error as $field => $value) {
            if (is_string($field) && preg_match('/^[a-z0-9_]{1,32}$/i', $field)) {
                $fields[] = strtolower($field);
            }
            $texts[] = is_string($value) ? $value : wp_json_encode($value);
        }
    } elseif (is_string($error)) {
        $texts[] = $error;
    }

    $text = strtolower(implode(' ', $texts) . ' ' . implode(' ', $fields));
    if (preg_match('/expire/', $text)) {
        $kind = 'ticket_expired';
    } elseif (preg_match('/ticket/', $text) && preg_match('/invalid|not found|unknown|does not exist/', $text)) {
        $kind = 'invalid_ticket';
    } elseif (preg_match('/already|duplicate|used/', $text)) {
        $kind = 'ticket_reused';
    } elseif (preg_match('/txn_total|amount|total/', $text)) {
        $kind = 'amount';
    } elseif (preg_match('/billing|address|postal|province|country|city/', $text)) {
        $kind = 'billing_field';
    } elseif (preg_match('/store_id|api_token|checkout_id|permission|unauthori/', $text)) {
        $kind = 'credentials_config';
    } else {
        $kind = 'other_error';
    }

    return [$kind, array_slice(array_values(array_unique($fields)), 0, 5)];
}

/**
 * Link preloads to later receipts through the customer's WooCommerce session,
 * and attach the attempt ID to follow-up requests in the same PHP request.
 */
function bonton_gateway_diag_correlate(array $event, $order = null)
{
    static $current = null;

    $ticket = $event['internal']['ticket'];
    $fp     = $ticket ? bonton_gateway_diag_hmac('ticket', $ticket, 16) : null;
    $event['ticket_fp'] = $fp;
    $event['attempt']   = $fp;

    $session = function_exists('WC') && WC() && isset(WC()->session) && WC()->session ? WC()->session : null;
    $now     = time();

    if ($event['stage'] === 'preload' && $fp && $session) {
        $tickets = bonton_gateway_diag_session_tickets($session, $now);
        $tickets[$fp] = [
            'at'       => $now,
            'billing'  => bonton_gateway_diag_hmac('billing', bonton_gateway_diag_normalize_billing($event['internal']['billing']), 24),
            'total'    => bonton_gateway_diag_hmac('total', bonton_gateway_diag_normalize_total($event['internal']['total']), 24),
            'receipts' => 0,
        ];
        uasort($tickets, function ($a, $b) {
            return $b['at'] - $a['at'];
        });
        $session->set(BONTON_GATEWAY_DIAG_SESSION_KEY, array_slice($tickets, 0, BONTON_GATEWAY_DIAG_SESSION_MAX, true));
    }

    if ($event['stage'] === 'receipt') {
        $event['preload_seen'] = false;
        $event['ticket_age_s'] = null;
        $event['billing']      = 'unknown';
        $event['total']        = 'unknown';
        $event['receipt_n']    = null;

        if ($fp && $session) {
            $tickets = bonton_gateway_diag_session_tickets($session, $now);
            if (isset($tickets[$fp])) {
                $seen = $tickets[$fp];
                $event['preload_seen'] = true;
                $event['ticket_age_s'] = max(0, $now - (int) $seen['at']);
                $tickets[$fp]['receipts'] = (int) $seen['receipts'] + 1;
                $event['receipt_n'] = $tickets[$fp]['receipts'];
                if ($order instanceof \WC_Order) {
                    $event['billing'] = hash_equals((string) $seen['billing'], bonton_gateway_diag_hmac('billing', bonton_gateway_diag_normalize_billing(bonton_gateway_diag_order_billing($order)), 24)) ? 'match' : 'mismatch';
                    $event['total']   = hash_equals((string) $seen['total'], bonton_gateway_diag_hmac('total', bonton_gateway_diag_normalize_total($order->get_total()), 24)) ? 'match' : 'mismatch';
                }
                $session->set(BONTON_GATEWAY_DIAG_SESSION_KEY, $tickets);
            }
        }
        $current = ['attempt' => $fp, 'order_id' => $event['order_id']];
    } elseif ($event['stage'] !== 'preload' && $current && $current['order_id'] && $current['order_id'] === $event['order_id']) {
        // Capture or reversal that follows a receipt for the same order.
        $event['attempt'] = $current['attempt'];
    }

    return $event;
}

function bonton_gateway_diag_session_tickets($session, $now)
{
    $tickets = $session->get(BONTON_GATEWAY_DIAG_SESSION_KEY, []);
    if (!is_array($tickets)) {
        return [];
    }

    return array_filter($tickets, function ($row) use ($now) {
        return is_array($row) && isset($row['at']) && ($now - (int) $row['at']) < BONTON_GATEWAY_DIAG_SESSION_TTL;
    });
}

function bonton_gateway_diag_order_billing(\WC_Order $order)
{
    return [
        'address_1'   => $order->get_billing_address_1(),
        'address_2'   => $order->get_billing_address_2(),
        'city'        => $order->get_billing_city(),
        'province'    => $order->get_billing_state(),
        'country'     => $order->get_billing_country(),
        'postal_code' => $order->get_billing_postcode(),
    ];
}

/**
 * Same fields, same order, case and punctuation folded, so the preload's
 * billing_details and the order's billing fields compare equal when the
 * customer did not change them.
 */
function bonton_gateway_diag_normalize_billing($billing)
{
    $billing = is_array($billing) ? $billing : [];
    $parts = [];
    foreach (['address_1', 'address_2', 'city', 'province', 'country', 'postal_code'] as $key) {
        $value = isset($billing[$key]) ? (string) $billing[$key] : '';
        $parts[] = preg_replace('/[^a-z0-9]/', '', strtolower($value));
    }

    return implode('|', $parts);
}

function bonton_gateway_diag_normalize_total($total)
{
    return is_numeric($total) ? number_format((float) $total, 2, '.', '') : '';
}

/**
 * Keyed fingerprint. The key comes from the site's salts, so fingerprints
 * cannot be reversed or compared across sites from the log alone.
 */
function bonton_gateway_diag_hmac($purpose, $value, $length)
{
    $key = (function_exists('wp_salt') ? wp_salt('auth') : 'bonton') . '|bonton-gateway-diag|' . $purpose;

    return substr(hash_hmac('sha256', (string) $value, $key), 0, $length);
}

function bonton_gateway_diag_json($body)
{
    if (!is_string($body) || $body === '' || strlen($body) > 1048576) {
        return null;
    }
    $data = json_decode($body, true);

    return is_array($data) ? $data : null;
}

/**
 * Three-digit Moneris response code, or null.
 */
function bonton_gateway_diag_code($value)
{
    $value = is_scalar($value) ? trim((string) $value) : '';

    return preg_match('/^\d{1,3}$/', $value) ? str_pad($value, 3, '0', STR_PAD_LEFT) : null;
}

/**
 * A short allowlisted token (letters, digits, space, _ and -), or null.
 */
function bonton_gateway_diag_token($value, $max)
{
    if (!is_scalar($value)) {
        return null;
    }
    $value = trim((string) $value);
    if ($value === '' || strtolower($value) === 'null') {
        return null;
    }

    return preg_match('/^[A-Za-z0-9 _-]{1,' . intval($max) . '}$/', $value) ? $value : null;
}

function bonton_gateway_diag_write(array $event)
{
    if (!function_exists('wc_get_logger')) {
        return;
    }
    unset($event['internal']);

    $summary = [$event['stage']];
    foreach (['order_id' => '#', 'code' => 'code ', 'error_kind' => '', 'billing' => 'billing ', 'ticket_age_s' => 'age '] as $key => $prefix) {
        if (isset($event[$key]) && $event[$key] !== null && $event[$key] !== 'unknown') {
            $summary[] = $prefix . $event[$key] . ($key === 'ticket_age_s' ? 's' : '');
        }
    }
    if ($event['transport']) {
        $summary[] = 'transport';
    }

    $context = array_merge(['source' => BONTON_GATEWAY_DIAG_SOURCE], array_filter($event, function ($v) {
        return $v !== null && $v !== [];
    }));

    // Warning, like checkout-health: successful receipts are needed for
    // rates, and the site's log threshold is not known here.
    wc_get_logger()->warning('Gateway ' . implode(' · ', $summary), $context);
}

/**
 * Summarize gateway diagnostics log lines for the checkout-health report.
 *
 * @return array|null null when no diagnostics have been logged yet
 */
function bonton_gateway_diag_summary(\DateTime $start, \DateTime $end)
{
    if (!function_exists(__NAMESPACE__ . '\\bonton_checkout_health_glob_logs')) {
        return null;
    }

    $events = [];
    foreach (bonton_checkout_health_glob_logs(BONTON_GATEWAY_DIAG_SOURCE, $start) as $file) {
        $fh = fopen($file, 'r');
        if (!$fh) {
            continue;
        }
        while (($line = fgets($fh)) !== false) {
            $event = bonton_gateway_diag_parse_line($line, $start, $end);
            if ($event) {
                $events[] = $event;
            }
        }
        fclose($fh);
    }

    if (!$events) {
        return null;
    }

    return bonton_gateway_diag_aggregate($events, bonton_gateway_diag_order_statuses($events));
}

function bonton_gateway_diag_parse_line($line, \DateTime $start, \DateTime $end)
{
    if (!preg_match('/^(\d{4}-\d{2}-\d{2}T\S+)\s+\w+\s+Gateway .*? CONTEXT: (\{.*\})\s*$/', (string) $line, $m)) {
        return null;
    }
    try {
        $at = new \DateTime($m[1]);
    } catch (\Exception $e) {
        return null;
    }
    if ($at < $start || $at > $end) {
        return null;
    }
    $event = json_decode($m[2], true);
    if (!is_array($event) || empty($event['stage'])) {
        return null;
    }
    $event['at'] = $at->getTimestamp();

    return $event;
}

/**
 * Current status of the orders seen in receipt events, as paid/failed/other.
 * Plain SQL, in chunks: loading order objects here would grow memory with
 * every order, as the report's order scan did.
 */
function bonton_gateway_diag_order_statuses(array $events)
{
    global $wpdb;

    $ids = [];
    foreach ($events as $event) {
        if (!empty($event['order_id']) && $event['stage'] === 'receipt') {
            $ids[(int) $event['order_id']] = true;
        }
    }
    if (!$ids || !isset($wpdb)) {
        return [];
    }

    $paid = function_exists('wc_get_is_paid_statuses') ? wc_get_is_paid_statuses() : ['processing', 'completed'];
    $paid = array_merge($paid, ['ws-processing', 'ws-completed']);
    $hpos = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')
        && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

    $out = [];
    foreach (array_chunk(array_keys($ids), 500) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $sql = $hpos
            ? "SELECT id, status FROM {$wpdb->prefix}wc_orders WHERE id IN ({$in})"
            : "SELECT ID AS id, post_status AS status FROM {$wpdb->posts} WHERE ID IN ({$in})";
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only
        foreach ((array) $wpdb->get_results($sql, ARRAY_A) as $row) {
            $status = preg_replace('/^wc-/', '', (string) $row['status']);
            $out[(int) $row['id']] = in_array($status, $paid, true) ? 'paid' : ($status === 'failed' ? 'failed' : 'other');
        }
    }

    return $out;
}

/**
 * Pure aggregation, so it can be tested without WordPress.
 *
 * Receipts are the payment attempts. Their outcome kinds:
 * - approved: Moneris returned a code under 050 (the plugin's fraud rules
 *   may still reverse it; see 'reversals')
 * - declined: code 050 or higher
 * - an error kind (invalid_ticket, receipt_without_transaction, ...)
 * - transport: no HTTP response
 */
function bonton_gateway_diag_aggregate(array $events, array $statuses)
{
    $out = [
        'schema'        => BONTON_GATEWAY_DIAG_SCHEMA,
        'since'         => null,
        'until'         => null,
        'preloads'      => 0,
        'preload_errors' => [],
        'receipts'      => 0,
        'receipt_kinds' => [],
        'failed_receipt_age' => ['under_60s' => 0, '60_300s' => 0, '300_600s' => 0, 'over_600s' => 0, 'no_preload_seen' => 0],
        'failed_receipt_billing' => ['match' => 0, 'mismatch' => 0, 'unknown' => 0],
        'failed_receipt_total'   => ['match' => 0, 'mismatch' => 0, 'unknown' => 0],
        'failed_receipt_reused'  => 0,
        'failed_receipt_now_paid' => 0,
        'failed_receipt_orders'   => 0,
        'tds_status'    => [],
        'stages'        => [],
        'reversals'     => 0,
    ];

    $failed_orders = [];
    foreach ($events as $event) {
        $stage = $event['stage'];
        $at    = isset($event['at']) ? (int) $event['at'] : null;
        if ($at) {
            $out['since'] = $out['since'] === null ? $at : min($out['since'], $at);
            $out['until'] = $out['until'] === null ? $at : max($out['until'], $at);
        }
        $out['stages'][$stage] = (isset($out['stages'][$stage]) ? $out['stages'][$stage] : 0) + 1;

        if ($stage === 'preload') {
            $out['preloads']++;
            $kind = bonton_gateway_diag_event_kind($event);
            if ($kind !== 'ok') {
                $out['preload_errors'][$kind] = (isset($out['preload_errors'][$kind]) ? $out['preload_errors'][$kind] : 0) + 1;
            }
            continue;
        }
        if ($stage === 'reversal') {
            $out['reversals']++;
            continue;
        }
        if ($stage !== 'receipt') {
            continue;
        }

        $out['receipts']++;
        $kind = bonton_gateway_diag_event_kind($event);
        $out['receipt_kinds'][$kind] = (isset($out['receipt_kinds'][$kind]) ? $out['receipt_kinds'][$kind] : 0) + 1;
        if (!empty($event['tds']['status'])) {
            $s = $event['tds']['status'];
            $out['tds_status'][$s] = (isset($out['tds_status'][$s]) ? $out['tds_status'][$s] : 0) + 1;
        }

        if (in_array($kind, ['approved', 'declined'], true)) {
            continue;
        }

        // Receipts that returned no transaction: the "Incomplete" bucket.
        $age = isset($event['ticket_age_s']) ? $event['ticket_age_s'] : null;
        if (empty($event['preload_seen']) || $age === null) {
            $out['failed_receipt_age']['no_preload_seen']++;
        } elseif ($age < 60) {
            $out['failed_receipt_age']['under_60s']++;
        } elseif ($age < 300) {
            $out['failed_receipt_age']['60_300s']++;
        } elseif ($age < 600) {
            $out['failed_receipt_age']['300_600s']++;
        } else {
            $out['failed_receipt_age']['over_600s']++;
        }
        foreach (['billing' => 'failed_receipt_billing', 'total' => 'failed_receipt_total'] as $field => $bucket) {
            $value = isset($event[$field]) && in_array($event[$field], ['match', 'mismatch'], true) ? $event[$field] : 'unknown';
            $out[$bucket][$value]++;
        }
        if (isset($event['receipt_n']) && (int) $event['receipt_n'] > 1) {
            $out['failed_receipt_reused']++;
        }
        if (!empty($event['order_id'])) {
            $failed_orders[(int) $event['order_id']] = true;
        }
    }

    $out['failed_receipt_orders'] = count($failed_orders);
    foreach (array_keys($failed_orders) as $id) {
        if (isset($statuses[$id]) && $statuses[$id] === 'paid') {
            $out['failed_receipt_now_paid']++;
        }
    }
    arsort($out['receipt_kinds']);
    arsort($out['preload_errors']);

    return $out;
}

/**
 * Outcome kind of one logged event.
 */
function bonton_gateway_diag_event_kind(array $event)
{
    if (!empty($event['transport'])) {
        return 'transport';
    }
    if (!empty($event['error_kind'])) {
        return $event['error_kind'];
    }
    if (!empty($event['code'])) {
        return intval($event['code']) < 50 ? 'approved' : 'declined';
    }
    if (isset($event['success']) && $event['success'] === false) {
        return 'unsuccessful_no_error';
    }

    return $event['stage'] === 'preload' ? 'ok' : 'no_code';
}

function bonton_gateway_diag_kind_label($kind)
{
    $map = [
        'approved'                    => 'Bank approved (fraud rules may still reverse)',
        'declined'                    => 'Bank declined',
        'invalid_ticket'              => 'Invalid ticket',
        'ticket_expired'              => 'Ticket expired',
        'ticket_reused'               => 'Ticket already used',
        'receipt_without_transaction' => 'Receipt has no transaction',
        'unsuccessful_no_error'       => 'Unsuccessful, no error given',
        'unparseable_response'        => 'Unreadable gateway response',
        'empty_response'              => 'Empty gateway response',
        'gateway_timeout'             => 'Gateway timeout',
        'transport'                   => 'No response (connection)',
        'amount'                      => 'Amount error',
        'billing_field'               => 'Billing field error',
        'credentials_config'          => 'Gateway configuration error',
        'other_error'                 => 'Other gateway error',
        'no_code'                     => 'No response code',
        'incomplete'                  => 'Incomplete',
    ];

    return isset($map[$kind]) ? $map[$kind] : $kind;
}
