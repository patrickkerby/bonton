<?php
/**
 * Checkout-health classifier and hook tests. Synthetic, redacted fixtures only.
 *
 *   php web/app/themes/bonton/tests/checkout-health-test.php
 *
 * Runs without WordPress: the few WP/Woo functions the code under test needs
 * are stubbed below. If the Moneris plugin is installed locally, its real
 * AVS/CVD code mapping is loaded, so card-code interpretation is checked
 * against the plugin itself.
 */

namespace {
    if (PHP_SAPI !== 'cli') {
        exit;
    }

    define('ABSPATH', __DIR__ . '/');

    $GLOBALS['bch_hooks'] = [];
    $GLOBALS['bch_logs'] = [];
    $GLOBALS['bch_comments'] = [];
    $GLOBALS['bch_orders'] = [];
    $GLOBALS['bch_logger_throws'] = false;

    function add_action($hook, $cb, $prio = 10, $args = 1) { $GLOBALS['bch_hooks'][$hook][] = $cb; }
    function add_filter($hook, $cb, $prio = 10, $args = 1) { $GLOBALS['bch_hooks'][$hook][] = $cb; }
    function wp_strip_all_tags($s) { return trim(strip_tags((string) $s)); }
    function get_comment($id) { return isset($GLOBALS['bch_comments'][$id]) ? $GLOBALS['bch_comments'][$id] : null; }
    function wc_get_order($id)
    {
        foreach ($GLOBALS['bch_orders'] as $o) {
            if ($o instanceof WC_Order && $o->get_id() === $id) {
                return $o;
            }
        }
        return null;
    }
    define('ARRAY_A', 'ARRAY_A');
    function wc_get_order_notes($args) { return []; }
    function wc_get_orders($args) { return $args['paged'] === 1 ? $GLOBALS['bch_orders'] : []; }
    function trailingslashit($s) { return rtrim($s, '/') . '/'; }

    class BCH_Logger
    {
        public function warning($message, $context)
        {
            if ($GLOBALS['bch_logger_throws']) {
                throw new \RuntimeException('logger down');
            }
            $GLOBALS['bch_logs'][] = ['message' => $message, 'context' => $context];
        }
    }
    function wc_get_logger() { return new BCH_Logger(); }

    class WC_Order
    {
        public $id;
        public $status;
        public $meta;
        public $created;
        public $method;

        public function __construct($id, $status, $meta = [], $created = null, $method = 'moneris')
        {
            $this->id = $id;
            $this->status = $status;
            $this->meta = $meta;
            $this->created = $created;
            $this->method = $method;
        }
        public function get_id() { return $this->id; }
        public function get_status() { return $this->status; }
        public function has_status($s) { return $this->status === $s; }
        public function get_payment_method() { return $this->method; }
        public function get_meta($key, $single = true) { return isset($this->meta[$key]) ? $this->meta[$key] : ''; }
        public function get_date_created() { return $this->created ? new \DateTime($this->created) : null; }
    }

    // Like Woo's refund: not a WC_Order, "completed" status, no payment method.
    class BCH_Refund
    {
        public function get_status() { return 'completed'; }
        public function get_date_created() { return new \DateTime('2026-12-05T10:00:00-07:00'); }
        public function get_id() { return 99; }
    }

    class BCH_WPDB
    {
        public $comments = 'wp_comments';
        public $rows = [];
        public $prefix = 'wp_';
        public $posts = 'wp_posts';
        public $postmeta = 'wp_postmeta';
        public function prepare($sql, ...$args) { return $sql; }
        public function esc_like($s) { return $s; }
        public function get_results($sql, $output = null)
        {
            if (strpos($sql, 'comment_post_ID') !== false) {
                return $this->rows;
            }
            // Order rows, as the orders query returns them: shop orders only,
            // refunds never reach this point.
            $out = [];
            foreach ($GLOBALS['bch_orders'] as $o) {
                if (!($o instanceof WC_Order)) {
                    continue;
                }
                $out[] = [
                    'id'             => $o->get_id(),
                    'status'         => 'wc-' . $o->get_status(),
                    'created'        => $o->get_date_created()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                    'payment_method' => $o->get_payment_method(),
                ];
            }
            return $out;
        }
    }
    $GLOBALS['wpdb'] = new BCH_WPDB();

    $moneris = dirname(__DIR__, 3) . '/plugins/woocommerce-gateway-moneris';
    $fw = $moneris . '/vendor/skyverge/wc-plugin-framework/woocommerce/';
    $GLOBALS['bch_real_mapping'] = false;
    if (is_file($moneris . '/vendor/autoload.php')) {
        try {
            require_once $moneris . '/vendor/autoload.php';
            require_once $fw . 'api/interface-sv-wc-api-response.php';
            require_once $fw . 'api/abstract-sv-wc-api-json-response.php';
            require_once $fw . 'payment-gateway/api/interface-sv-wc-payment-gateway-api-response.php';
            require_once $moneris . '/src/API/Checkout/class-wc-moneris-checkout-api-response.php';
            $GLOBALS['bch_real_mapping'] = class_exists('WC_Moneris_Checkout_API_Response');
        } catch (\Throwable $e) {
            $GLOBALS['bch_real_mapping'] = false;
        }
    }

    require dirname(__DIR__) . '/app/checkout-health.php';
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

    function fire($hook, ...$args)
    {
        foreach ($GLOBALS['bch_hooks'][$hook] as $cb) {
            $cb(...$args);
        }
    }

    $c = 'bonton_checkout_health_classify_note';
    $classify = __NAMESPACE__ . '\\' . $c;

    // Approved Amex, AVS U, reversed by the AVS-unverifiable rule. The plugin's
    // message also says CAVV failed although 3DS was disabled.
    $ev = $classify('Moneris Payment Failed (Status code 025: AVS could not be verified, CAVV authentication failed. Transaction ID 000000-0_00)');
    check('amex AVS U: primary is avs_unverified', $ev['primary'] === 'avs_unverified');
    check('amex AVS U: bank approved', in_array('gateway_approved', $ev['flags'], true));
    check('amex AVS U: local reversal', in_array('local_reversal', $ev['flags'], true));
    check('amex AVS U: CAVV text not counted as 3DS failure', !in_array('tds_failed', $ev['flags'], true));
    check('amex AVS U: CAVV text marked unconfirmed', in_array('tds_unconfirmed', $ev['flags'], true));
    check('amex AVS U: not an AVS mismatch', !in_array('avs_mismatch', $ev['flags'], true));
    check('amex AVS U: status code', $ev['status_code'] === '025');

    // CAVV alone can only come from a real 3DS result.
    $ev = $classify('Moneris Payment Failed (Status code 027: CAVV authentication failed. Transaction ID 1)');
    check('CAVV alone: tds_failed', $ev['primary'] === 'tds_failed');

    // Combined AVS + CVD mismatch: both flagged, CVD mismatch is primary.
    $ev = $classify('Moneris Payment Failed (Status code 027: AVS postal code no match, street address no match, CSC no match)');
    check('AVS+CVD: both flags', in_array('avs_mismatch', $ev['flags'], true) && in_array('cvd_mismatch', $ev['flags'], true));
    check('AVS+CVD: primary cvd_mismatch', $ev['primary'] === 'cvd_mismatch');
    $ev = $classify('Moneris Payment Failed (Status code 027: AVS postal code match, street address no match)');
    check('AVS Z: avs_mismatch', $ev['primary'] === 'avs_mismatch');
    $ev = $classify('Moneris Payment Failed (Status code 027: CSC could not be verified)');
    check('CVD unverifiable is separate from mismatch', $ev['primary'] === 'cvd_unverified' && !in_array('cvd_mismatch', $ev['flags'], true));

    // Bank declines, invalid ticket, transport, missing/malformed.
    $ev = $classify('Moneris Payment Failed (Status code 481)');
    check('code 481: issuer_decline', $ev['primary'] === 'issuer_decline' && !in_array('gateway_approved', $ev['flags'], true));
    $ev = $classify('Moneris Payment Failed (Status code 05: DECLINED)');
    check('2-digit code: not read as approved, decline text used', $ev['primary'] === 'issuer_decline' && $ev['status_code'] === '05' && !in_array('gateway_approved', $ev['flags'], true));
    $ev = $classify('Moneris Payment Failed (Transaction incomplete)');
    check('invalid ticket: incomplete', $ev['primary'] === 'incomplete');
    $ev = $classify('Moneris Payment Failed (cURL error 28: Operation timed out after 30001 milliseconds)');
    check('transport error', $ev['primary'] === 'transport');
    $ev = $classify('');
    check('empty note: other, no flags', $ev['primary'] === 'other' && $ev['flags'] === []);
    $ev = $classify('Moneris Payment Failed ()');
    check('malformed note: other', $ev['primary'] === 'other');
    $ev = $classify('Moneris Payment Failed (Status code 027: ) Order status changed from Pending payment to Failed.');
    check('approved code, no reason: other, not a fraud rule', $ev['primary'] === 'other' && !in_array('local_reversal', $ev['flags'], true));

    // Successful verification codes are matches, not failures.
    $paid = new \WC_Order(1, 'processing', ['_wc_moneris_avs' => 'Y', '_wc_moneris_csc' => '1M', '_wc_moneris_card_type' => 'amex']);
    $flags = bonton_checkout_health_meta_flags($paid);
    if ($GLOBALS['bch_real_mapping']) {
        check('meta AVS Y: avs_match', in_array('avs_match', $flags, true));
        check('meta CSC 1M: cvd_match', in_array('cvd_match', $flags, true));
        $held = new \WC_Order(2, 'on-hold', ['_wc_moneris_avs' => 'U', '_wc_moneris_card_type' => 'amex']);
        check('meta AVS U: unverified', bonton_checkout_health_meta_flags($held) === ['avs_unverified']);
    } else {
        echo "SKIP  meta code mapping (Moneris plugin not installed locally)\n";
    }
    check('meta: no failure flags on matches', !array_intersect($flags, ['avs_mismatch', 'avs_unverified', 'cvd_mismatch', 'cvd_unverified']));
    $none = bonton_checkout_health_order_evidence(new \WC_Order(3, 'failed'), []);
    check('no notes, no meta: no_gateway_note, nothing implied', $none['primary'] === 'no_gateway_note' && $none['flags'] === []);

    // Several attempts: each note is one attempt; latest decides the cause.
    $ev = bonton_checkout_health_order_evidence(new \WC_Order(4, 'failed'), [
        ['at' => 1, 'text' => 'Moneris Payment Failed (Status code 481) Order status changed from Pending payment to Failed.'],
        ['at' => 2, 'text' => 'Moneris Payment Failed (Status code 025: AVS could not be verified. Transaction ID 1)'],
    ]);
    check('two attempts counted once each', $ev['attempts'] === 2);
    check('latest attempt is primary', $ev['primary'] === 'avs_unverified');
    check('flags union across attempts', in_array('issuer_decline', $ev['flags'], true) && in_array('repeated', $ev['flags'], true));

    // Hook: failed-status logs the transition note, which a notes query would miss.
    $GLOBALS['bch_logs'] = [];
    $order = new \WC_Order(10, 'failed');
    fire('woocommerce_order_status_failed', 10, $order, ['from' => 'pending', 'to' => 'failed', 'note' => 'Moneris Payment Failed (Status code 481)', 'manual' => false]);
    check('status hook logged once', count($GLOBALS['bch_logs']) === 1);
    check('status hook has note text', strpos($GLOBALS['bch_logs'][0]['message'], 'Status code 481') !== false);
    check('status hook primary', $GLOBALS['bch_logs'][0]['context']['primary'] === 'issuer_decline');

    // The transition note that follows must not log a second time.
    $GLOBALS['bch_comments'][100] = (object) ['comment_content' => 'Moneris Payment Failed (Status code 481) Order status changed from Pending payment to Failed.'];
    fire('woocommerce_order_note_added', 100, $order);
    check('transition note not double-logged', count($GLOBALS['bch_logs']) === 1);

    // A repeat failure on an already-failed order is logged.
    $GLOBALS['bch_comments'][101] = (object) ['comment_content' => 'Moneris Payment Failed (Transaction incomplete)'];
    fire('woocommerce_order_note_added', 101, $order);
    check('repeat failure logged', count($GLOBALS['bch_logs']) === 2 && $GLOBALS['bch_logs'][1]['context']['event'] === 'repeat_failure');

    // Unrelated notes, and notes on orders that are not failed, are ignored.
    $GLOBALS['bch_comments'][102] = (object) ['comment_content' => 'Order status changed from Failed to Processing.'];
    fire('woocommerce_order_note_added', 102, $order);
    fire('woocommerce_order_note_added', 101, new \WC_Order(11, 'processing'));
    check('unrelated notes ignored', count($GLOBALS['bch_logs']) === 2);

    // Logging failures never escape into checkout.
    $GLOBALS['bch_logger_throws'] = true;
    $threw = false;
    try {
        fire('woocommerce_order_status_failed', 10, $order, ['note' => 'x']);
        fire('woocommerce_order_note_added', 101, $order);
        fire('woocommerce_order_status_failed', 10, null, null);
    } catch (\Throwable $e) {
        $threw = true;
    }
    check('hooks swallow logger errors and bad arguments', !$threw);
    $GLOBALS['bch_logger_throws'] = false;

    // Report: recovery to paid, attempts by event date, coverage, methods.
    $tz = new \DateTimeZone(BONTON_CHECKOUT_HEALTH_TZ);
    $start = new \DateTime('2026-12-01 00:00:00', $tz);
    $end = new \DateTime('2026-12-14 23:59:59', $tz);
    $shipped = new \DateTime(BONTON_CHECKOUT_HEALTH_SHIPPED, $tz);
    $GLOBALS['bch_orders'] = [
        new \WC_Order(20, 'processing', [], '2026-12-02T10:00:00-07:00'),
        new \WC_Order(21, 'failed', [], '2026-12-03T10:00:00-07:00'),
        new \WC_Order(22, 'failed', [], '2026-12-03T11:00:00-07:00', 'other_gateway'),
        new \WC_Order(23, 'completed', [], '2026-12-04T10:00:00-07:00'),
        new \BCH_Refund(),
    ];
    $GLOBALS['wpdb']->rows = [
        (object) ['order_id' => 20, 'at' => '2026-12-02 17:01:00', 'content' => 'Moneris Payment Failed (Status code 025: AVS could not be verified.) Order status changed from Pending payment to Failed.'],
        (object) ['order_id' => 21, 'at' => '2026-12-03 17:01:00', 'content' => 'Moneris Payment Failed (Status code 481) Order status changed from Pending payment to Failed.'],
        (object) ['order_id' => 21, 'at' => '2026-12-09 17:05:00', 'content' => 'Moneris Payment Failed (Status code 027: CSC no match)'],
    ];
    $weeks = bonton_checkout_health_empty_weeks($start, $end, $shipped);
    $weeks = bonton_checkout_health_fill_orders($weeks, $start, $end, $shipped, 10);
    $after = $weeks['_split']['after'];
    check('refund skipped, not counted as paid; legacy fail rate: 2 failed / 2 paid', $after['paid'] === 2 && $after['failed'] === 2 && $after['fail_rate'] == 50);
    check('failed-then-paid on same order', $after['recovered'] === 1);
    check('attempts = failure notes, not orders', $after['failed_attempts'] === 3);
    check('attempts bucketed by attempt week', $weeks['2026-W50']['failed_attempts'] === 1 && $weeks['2026-W49']['failed_attempts'] === 2);
    check('latest cause per failed order', $after['by_primary'] === ['cvd_mismatch' => 1, 'no_gateway_note' => 1]);
    check('coverage: 1 of 2 failed orders has a gateway note', $after['failed_with_note'] === 1);
    check('split by payment method', $after['by_method']['moneris'] === ['paid' => 2, 'failed' => 1] && $after['by_method']['other_gateway'] === ['paid' => 0, 'failed' => 1]);
    $groups = bonton_checkout_health_group_primaries($after['by_primary']);
    check('fraud-rule group', $groups['fraud_rules'] === 1 && $groups['other'] === 1);

    // Old-schema cache is not merged.
    check('schema 1 cache rebuilt', !bonton_checkout_health_cache_usable(['weeks' => [1], 'shipped_at' => 'x', 'range' => ['start' => 'x'], 'totals' => ['before' => []]]));

    echo ($failures ? "{$failures} of {$checks} checks failed" : "All {$checks} checks passed") . ($GLOBALS['bch_real_mapping'] ? '' : ' (mapping skipped)') . "\n";
    exit($failures ? 1 : 0);
}
