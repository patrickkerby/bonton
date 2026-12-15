<?php

namespace App;

/**
 * Checkout failure measurement.
 *
 * Baseline + going-forward logger for whether the Oct 2026 checkout
 * redesign reduced failed place-order / AVS / address mismatches.
 *
 * Run on production:
 *   wp bonton checkout_health
 *   wp bonton checkout_health --full
 *   wp bonton checkout_health --format=json --output=/tmp/checkout-health.json
 *
 * Default runs are incremental: the six-month baseline is reused, and only
 * orders/logs since the launch week are recounted. Use --full to rebuild.
 */

const BONTON_CHECKOUT_HEALTH_SHIPPED = '2026-10-03 09:00:00';
const BONTON_CHECKOUT_HEALTH_TZ = 'America/Edmonton';
const BONTON_CHECKOUT_HEALTH_SOURCE = 'bonton-checkout-health';

/**
 * Bump when the cached report's structure or classification changes.
 * A cached report with a different schema is rebuilt in full rather than
 * merged, so old and new classifications are never mixed.
 */
const BONTON_CHECKOUT_HEALTH_SCHEMA = 2;

/**
 * Record checkout-page error notices that fire during Place Order.
 * Woo's place-order-debug logs persist when validation fails; this
 * source keeps a classified, PII-light trail going forward.
 */
add_filter('woocommerce_add_error', function ($message) {
    if (!defined('WOOCOMMERCE_CHECKOUT') || !WOOCOMMERCE_CHECKOUT) {
        return $message;
    }
    if (!function_exists('wc_get_logger')) {
        return $message;
    }

    $text = wp_strip_all_tags((string) $message);
    if ($text === '') {
        return $message;
    }

    wc_get_logger()->warning($text, [
        'source' => BONTON_CHECKOUT_HEALTH_SOURCE,
        'class'  => bonton_checkout_health_classify_text($text),
    ]);

    return $message;
});

/**
 * Log the transition to failed with the note that caused it.
 *
 * Woo fires this action before it writes the transition note, so the note
 * must come from $transition['note'], not from a notes query.
 * Logging only: never throws into checkout or changes the order.
 */
add_action('woocommerce_order_status_failed', function ($order_id, $order = null, $transition = []) {
    try {
        if (!($order instanceof \WC_Order)) {
            $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
        }
        if (!$order) {
            return;
        }
        $note   = is_array($transition) && isset($transition['note']) ? (string) $transition['note'] : '';
        $manual = is_array($transition) && !empty($transition['manual']);
        bonton_checkout_health_log_failure($order, $note, $manual ? 'status_failed_manual' : 'status_failed');
    } catch (\Throwable $e) {
        // Diagnostics must never affect checkout.
    }
}, 10, 3);

/**
 * Log repeat gateway failures on an order that is already failed.
 *
 * The gateway adds a plain note (no status change) when a failed order
 * fails again. The transition note for the first failure also passes
 * through here, so it is skipped: it was already logged above.
 */
add_action('woocommerce_order_note_added', function ($comment_id, $order = null) {
    try {
        if (!($order instanceof \WC_Order) || !$order->has_status('failed')) {
            return;
        }
        $comment = get_comment($comment_id);
        if (!$comment) {
            return;
        }
        $text = (string) $comment->comment_content;
        if (!bonton_checkout_health_is_repeat_failure_note($text)) {
            return;
        }
        bonton_checkout_health_log_failure($order, $text, 'repeat_failure');
    } catch (\Throwable $e) {
        // Diagnostics must never affect checkout.
    }
}, 10, 2);

/**
 * Whether a note added to an already-failed order is a new failed attempt.
 * A transition note ("<failure> Order status changed from X to Failed.")
 * belongs to the status_failed event that was logged just before it.
 */
function bonton_checkout_health_is_repeat_failure_note($text)
{
    $text = wp_strip_all_tags((string) $text);

    return bonton_checkout_health_is_failure_note($text)
        && stripos($text, 'Order status changed') === false;
}

function bonton_checkout_health_log_failure($order, $note, $event)
{
    if (!function_exists('wc_get_logger')) {
        return;
    }

    $note     = trim(wp_strip_all_tags((string) $note));
    $evidence = bonton_checkout_health_classify_note($note);
    $snippet  = strlen($note) > 300 ? substr($note, 0, 297) . '...' : $note;

    wc_get_logger()->warning(
        'Order failed: #' . $order->get_id() . ' [' . $evidence['primary'] . '] ' . $snippet,
        [
            'source'         => BONTON_CHECKOUT_HEALTH_SOURCE,
            'schema'         => BONTON_CHECKOUT_HEALTH_SCHEMA,
            'event'          => $event,
            'order_id'       => $order->get_id(),
            'payment_method' => $order->get_payment_method(),
            'class'          => bonton_checkout_health_classify_text($note),
            'primary'        => $evidence['primary'],
            'flags'          => $evidence['flags'],
            'status_code'    => $evidence['status_code'],
        ]
    );
}

if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command('bonton checkout_health', __NAMESPACE__ . '\\bonton_checkout_health_command');
}

function bonton_checkout_health_command($args, $assoc_args)
{
    if (!function_exists('wc_get_orders')) {
        \WP_CLI::error('WooCommerce is not available.');
    }

    $report = bonton_checkout_health_build_report($assoc_args);
    bonton_checkout_health_store_report($report);

    $build = !empty($report['build']) ? $report['build'] : 'full';
    $tz      = new \DateTimeZone(BONTON_CHECKOUT_HEALTH_TZ);
    $start   = new \DateTime($report['range']['start']);
    $end     = new \DateTime($report['range']['end']);
    $shipped = new \DateTime($report['shipped_at']);
    $start->setTimezone($tz);
    $end->setTimezone($tz);
    $shipped->setTimezone($tz);

    $format = isset($assoc_args['format']) ? $assoc_args['format'] : 'table';
    $before = $report['totals']['before'];
    $after  = $report['totals']['after'];
    $debug  = $report['place_order_debug'];

    \WP_CLI::log(sprintf(
        'Checkout health %s → %s (shipped %s %s) [%s]',
        $start->format('Y-m-d H:i'),
        $end->format('Y-m-d H:i'),
        $shipped->format('Y-m-d H:i'),
        BONTON_CHECKOUT_HEALTH_TZ,
        $build
    ));
    if ($build === 'incremental') {
        \WP_CLI::log('Incremental: baseline kept from cache; recounted orders since the launch week.');
    }

    \WP_CLI::log('');
    \WP_CLI::log('Before vs after (failed / (failed + paid))');
    \WP_CLI::log(sprintf(
        '  before: %d paid, %d failed, %d cancelled (%.1f%% fail rate) | debug attempts %d (%d validation)',
        $before['paid'],
        $before['failed'],
        $before['cancelled'],
        $before['fail_rate'],
        $debug['before']['count'],
        $debug['before']['validation']
    ));
    \WP_CLI::log(sprintf(
        '  after:  %d paid, %d failed, %d cancelled (%.1f%% fail rate) | debug attempts %d (%d validation)',
        $after['paid'],
        $after['failed'],
        $after['cancelled'],
        $after['fail_rate'],
        $debug['after']['count'],
        $debug['after']['validation']
    ));

    $before_causes = bonton_checkout_health_fail_causes_text($before);
    $after_causes  = bonton_checkout_health_fail_causes_text($after);
    if ($before_causes) {
        \WP_CLI::log('  ' . $before_causes);
    }
    if ($after_causes) {
        \WP_CLI::log('  ' . $after_causes);
    }
    foreach (['before' => $before, 'after' => $after] as $label => $row) {
        if (isset($row['failed_attempts'])) {
            \WP_CLI::log(sprintf(
                '  %s: %d failed attempts (by attempt date) | %d failed-then-paid (same order) | %d/%d failed orders have a gateway note',
                $label,
                $row['failed_attempts'],
                $row['recovered'],
                isset($row['failed_with_note']) ? $row['failed_with_note'] : 0,
                $row['failed']
            ));
        }
    }

    $rows = [];
    foreach ($report['weeks'] as $week) {
        $groups = bonton_checkout_health_group_primaries(isset($week['by_primary']) ? $week['by_primary'] : []);
        $rows[] = [
            'week'        => $week['week'],
            'period'      => $week['period'],
            'paid'        => $week['paid'],
            'failed'      => $week['failed'],
            'cancelled'   => $week['cancelled'],
            'pending'     => $week['pending'],
            'fail_rate'   => $week['fail_rate'] . '%',
            'declined'    => $groups['declined'],
            'fraud_rules' => $groups['fraud_rules'],
            'incomplete'  => $groups['incomplete'],
            'attempts'    => isset($week['failed_attempts']) ? $week['failed_attempts'] : 0,
            'recovered'   => isset($week['recovered']) ? $week['recovered'] : 0,
            'debug'       => $week['place_order_debug'],
            'valid_dbg'   => $week['validation_debug'],
        ];
    }

    if ($format === 'json' || !empty($assoc_args['output'])) {
        $json = wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!empty($assoc_args['output'])) {
            $path = $assoc_args['output'];
            if (file_put_contents($path, $json) === false) {
                \WP_CLI::error("Could not write {$path}");
            }
            \WP_CLI::success("Wrote {$path}");
        } else {
            \WP_CLI::log($json);
        }
        return;
    }

    \WP_CLI::log('');
    \WP_CLI\Utils\format_items('table', $rows, [
        'week',
        'period',
        'paid',
        'failed',
        'cancelled',
        'pending',
        'fail_rate',
        'declined',
        'fraud_rules',
        'incomplete',
        'attempts',
        'recovered',
        'debug',
        'valid_dbg',
    ]);

    if (!empty($report['place_order_debug']['by_last_step'])) {
        \WP_CLI::log('');
        \WP_CLI::log('Leftover place-order-debug last steps (Woo deletes these on success):');
        foreach ($report['place_order_debug']['by_last_step'] as $step => $count) {
            \WP_CLI::log(sprintf('  %4d  %s', $count, $step));
        }
    }

    $gateway = isset($report['gateway']) ? $report['gateway'] : null;
    if (is_array($gateway) && !empty($gateway['receipts'])) {
        \WP_CLI::log('');
        \WP_CLI::log(sprintf('Gateway receipts since %s: %d (%d preloads, %d reversals)', gmdate('Y-m-d H:i', $gateway['since']), $gateway['receipts'], $gateway['preloads'], $gateway['reversals']));
        foreach ($gateway['receipt_kinds'] as $kind => $count) {
            \WP_CLI::log(sprintf('  %4d  %s', $count, bonton_gateway_diag_kind_label($kind)));
        }
        $age = $gateway['failed_receipt_age'];
        \WP_CLI::log(sprintf('  failed receipts — ticket age <60s %d · 60-300s %d · 300-600s %d · >600s %d · no preload seen %d', $age['under_60s'], $age['60_300s'], $age['300_600s'], $age['over_600s'], $age['no_preload_seen']));
        \WP_CLI::log(sprintf('  failed receipts — billing changed since preload %d (same %d, unknown %d) · total changed %d · ticket reused %d · order now paid %d of %d',
            $gateway['failed_receipt_billing']['mismatch'], $gateway['failed_receipt_billing']['match'], $gateway['failed_receipt_billing']['unknown'],
            $gateway['failed_receipt_total']['mismatch'], $gateway['failed_receipt_reused'], $gateway['failed_receipt_now_paid'], $gateway['failed_receipt_orders']));
    }

    \WP_CLI::success('Done (' . $build . '). The dashboard widget uses this cached report.');
}

function bonton_checkout_health_build_report($assoc_args = [])
{
    $force_full = !empty($assoc_args['full']);
    $custom_range = !empty($assoc_args['since']) || !empty($assoc_args['before']) || !empty($assoc_args['shipped']);
    $cached = get_option('bonton_checkout_health_report');

    if (!$force_full && !$custom_range && bonton_checkout_health_cache_usable($cached)) {
        return bonton_checkout_health_build_incremental($cached, $assoc_args);
    }

    return bonton_checkout_health_build_full($assoc_args);
}

function bonton_checkout_health_cache_usable($cached)
{
    return is_array($cached)
        && isset($cached['schema'])
        && intval($cached['schema']) === BONTON_CHECKOUT_HEALTH_SCHEMA
        && !empty($cached['weeks'])
        && !empty($cached['shipped_at'])
        && !empty($cached['range']['start'])
        && isset($cached['totals']['before'])
        && is_array($cached['totals']['before']);
}

function bonton_checkout_health_build_full($assoc_args = [])
{
    $tz      = new \DateTimeZone(BONTON_CHECKOUT_HEALTH_TZ);
    $shipped = !empty($assoc_args['shipped'])
        ? new \DateTime($assoc_args['shipped'], $tz)
        : new \DateTime(BONTON_CHECKOUT_HEALTH_SHIPPED, $tz);

    $end = !empty($assoc_args['before'])
        ? new \DateTime($assoc_args['before'], $tz)
        : new \DateTime('now', $tz);

    $start = !empty($assoc_args['since'])
        ? new \DateTime($assoc_args['since'], $tz)
        : (clone $shipped)->modify('-6 months');

    $detail_limit = isset($assoc_args['limit-details']) ? max(0, intval($assoc_args['limit-details'])) : 40;

    return bonton_checkout_health_assemble_report($start, $end, $shipped, $detail_limit, 'full');
}

function bonton_checkout_health_build_incremental(array $cached, $assoc_args = [])
{
    $tz = new \DateTimeZone(BONTON_CHECKOUT_HEALTH_TZ);
    $shipped = new \DateTime($cached['shipped_at']);
    $shipped->setTimezone($tz);
    $end = new \DateTime('now', $tz);
    $start = new \DateTime($cached['range']['start']);
    $start->setTimezone($tz);

    $fill_start = clone $shipped;
    $fill_start->setTime(0, 0, 0);
    $fill_start->modify('monday this week');

    $detail_limit = isset($assoc_args['limit-details']) ? max(0, intval($assoc_args['limit-details'])) : 40;

    $weeks = [];
    foreach ($cached['weeks'] as $week) {
        if (empty($week['week'])) {
            continue;
        }
        $weeks[$week['week']] = $week;
    }

    $fresh = bonton_checkout_health_empty_weeks($fill_start, $end, $shipped);
    foreach ($fresh as $key => $blank) {
        $weeks[$key] = $blank;
    }

    $weeks = bonton_checkout_health_fill_orders($weeks, $fill_start, $end, $shipped, $detail_limit);
    $debug = bonton_checkout_health_scan_place_order_logs($fill_start, $end, $shipped);
    $moneris_scan = bonton_checkout_health_scan_moneris_logs($fill_start, $end, $shipped);
    $ours_scan = bonton_checkout_health_scan_named_logs(BONTON_CHECKOUT_HEALTH_SOURCE, $fill_start, $end, $shipped);

    foreach ($debug['weekly'] as $week => $row) {
        if (!isset($weeks[$week])) {
            continue;
        }
        $weeks[$week]['place_order_debug'] = $row['count'];
        $weeks[$week]['validation_debug']  = $row['validation'];
        $weeks[$week]['payment_debug']     = $row['payment'];
    }

    $sample = isset($weeks['_sample']) ? $weeks['_sample'] : [];
    $split  = isset($weeks['_split']) ? $weeks['_split'] : null;
    unset($weeks['_sample'], $weeks['_split']);
    $week_rows = array_values($weeks);

    $debug_before = isset($cached['place_order_debug']['before']) && is_array($cached['place_order_debug']['before'])
        ? $cached['place_order_debug']['before']
        : ['count' => 0, 'validation' => 0, 'payment' => 0];

    $moneris = isset($cached['moneris_logs']) && is_array($cached['moneris_logs']) ? $cached['moneris_logs'] : [];
    $moneris['after'] = $moneris_scan['after'];
    $moneris['files'] = $moneris_scan['files'];

    $ours = isset($cached['checkout_health_logs']) && is_array($cached['checkout_health_logs']) ? $cached['checkout_health_logs'] : [];
    $ours['after'] = $ours_scan['after'];
    $ours['lines'] = (isset($ours['before']) ? intval($ours['before']) : 0) + intval($ours_scan['after']);

    $now = new \DateTime('now', $tz);
    $after = $split && isset($split['after'])
        ? bonton_checkout_health_with_fail_rate($split['after'])
        : bonton_checkout_health_period_totals($week_rows, 'after');

    return [
        'schema'               => BONTON_CHECKOUT_HEALTH_SCHEMA,
        'build'                => 'incremental',
        'generated_at'         => $now->format(DATE_ATOM),
        'retention'            => bonton_checkout_health_retention(),
        'gateway'              => function_exists(__NAMESPACE__ . '\\bonton_gateway_diag_summary') ? bonton_gateway_diag_summary($start, $end) : null,
        'shipped_at'           => $shipped->format(DATE_ATOM),
        'timezone'             => BONTON_CHECKOUT_HEALTH_TZ,
        'range'                => [
            'start' => $start->format(DATE_ATOM),
            'end'   => $end->format(DATE_ATOM),
        ],
        'weeks'                => $week_rows,
        'months'               => bonton_checkout_health_months_from_weeks($week_rows),
        'failed_order_sample'  => bonton_checkout_health_merge_failed_sample(
            isset($cached['failed_order_sample']) ? $cached['failed_order_sample'] : [],
            $sample,
            $detail_limit
        ),
        'place_order_debug'    => [
            'attempts'     => intval($debug_before['count']) + intval($debug['after']['count']),
            'by_last_step' => $debug['by_step'],
            'by_class'     => $debug['by_class'],
            'before'       => $debug_before,
            'after'        => $debug['after'],
        ],
        'moneris_logs'         => $moneris,
        'checkout_health_logs' => $ours,
        'totals'               => [
            'before' => $cached['totals']['before'],
            'after'  => $after,
        ],
    ];
}

function bonton_checkout_health_assemble_report(\DateTime $start, \DateTime $end, \DateTime $shipped, $detail_limit, $build)
{
    $tz      = new \DateTimeZone(BONTON_CHECKOUT_HEALTH_TZ);
    $weeks   = bonton_checkout_health_empty_weeks($start, $end, $shipped);
    $weeks   = bonton_checkout_health_fill_orders($weeks, $start, $end, $shipped, $detail_limit);
    $debug   = bonton_checkout_health_scan_place_order_logs($start, $end, $shipped);
    $moneris = bonton_checkout_health_scan_moneris_logs($start, $end, $shipped);
    $ours    = bonton_checkout_health_scan_named_logs(BONTON_CHECKOUT_HEALTH_SOURCE, $start, $end, $shipped);

    foreach ($debug['weekly'] as $week => $row) {
        if (!isset($weeks[$week])) {
            continue;
        }
        $weeks[$week]['place_order_debug'] = $row['count'];
        $weeks[$week]['validation_debug']  = $row['validation'];
        $weeks[$week]['payment_debug']     = $row['payment'];
    }

    $sample = isset($weeks['_sample']) ? $weeks['_sample'] : [];
    $split  = isset($weeks['_split']) ? $weeks['_split'] : null;
    unset($weeks['_sample'], $weeks['_split']);
    $week_rows = array_values($weeks);

    $now = new \DateTime('now', $tz);

    return [
        'schema'               => BONTON_CHECKOUT_HEALTH_SCHEMA,
        'build'                => $build,
        'generated_at'         => $now->format(DATE_ATOM),
        'retention'            => bonton_checkout_health_retention(),
        'gateway'              => function_exists(__NAMESPACE__ . '\\bonton_gateway_diag_summary') ? bonton_gateway_diag_summary($start, $end) : null,
        'shipped_at'           => $shipped->format(DATE_ATOM),
        'timezone'             => BONTON_CHECKOUT_HEALTH_TZ,
        'range'                => [
            'start' => $start->format(DATE_ATOM),
            'end'   => $end->format(DATE_ATOM),
        ],
        'weeks'                => $week_rows,
        'months'               => bonton_checkout_health_months_from_weeks($week_rows),
        'failed_order_sample'  => array_reverse($sample),
        'place_order_debug'    => [
            'attempts'     => $debug['total'],
            'by_last_step' => $debug['by_step'],
            'by_class'     => $debug['by_class'],
            'before'       => $debug['before'],
            'after'        => $debug['after'],
        ],
        'moneris_logs'         => $moneris,
        'checkout_health_logs' => $ours,
        'totals'               => [
            'before' => $split
                ? bonton_checkout_health_with_fail_rate($split['before'])
                : bonton_checkout_health_period_totals($week_rows, 'before'),
            'after'  => $split
                ? bonton_checkout_health_with_fail_rate($split['after'])
                : bonton_checkout_health_period_totals($week_rows, 'after'),
        ],
    ];
}

function bonton_checkout_health_merge_failed_sample($cached_sample, $new_sample, $limit)
{
    $by_id = [];
    foreach (array_merge((array) $cached_sample, (array) $new_sample) as $row) {
        if (empty($row['id'])) {
            continue;
        }
        $by_id[(int) $row['id']] = $row;
    }

    $rows = array_values($by_id);
    usort($rows, function ($a, $b) {
        $ad = isset($a['date']) ? $a['date'] : '';
        $bd = isset($b['date']) ? $b['date'] : '';

        return strcmp($ad, $bd);
    });

    if ($limit > 0 && count($rows) > $limit) {
        $rows = array_slice($rows, -$limit);
    }

    return array_reverse($rows);
}

function bonton_checkout_health_store_report($report)
{
    update_option('bonton_checkout_health_report', $report, false);
}

function bonton_checkout_health_refresh()
{
    if (!function_exists('wc_get_orders')) {
        return false;
    }
    if (get_transient('bonton_checkout_health_lock')) {
        return false;
    }

    set_transient('bonton_checkout_health_lock', 1, 15 * MINUTE_IN_SECONDS);
    $cached = get_option('bonton_checkout_health_report');
    if (function_exists('set_time_limit')) {
        set_time_limit(bonton_checkout_health_cache_usable($cached) ? 60 : 180);
    }

    try {
        $report = bonton_checkout_health_build_report(['limit-details' => 40]);
        bonton_checkout_health_store_report($report);
    } finally {
        delete_transient('bonton_checkout_health_lock');
    }

    return true;
}

add_action('bonton_checkout_health_refresh', __NAMESPACE__ . '\\bonton_checkout_health_refresh');

add_action('init', function () {
    // Skip the Action Scheduler lookup on most requests. One option read
    // per day is enough to keep the 6:15am job scheduled.
    $checked_key = 'bonton_checkout_health_sched_checked';
    if ((int) get_option($checked_key, 0) > time() - DAY_IN_SECONDS) {
        return;
    }
    update_option($checked_key, time(), false);

    $hook = 'bonton_checkout_health_refresh';
    $next = (new \DateTime('tomorrow 06:15', new \DateTimeZone(BONTON_CHECKOUT_HEALTH_TZ)))->getTimestamp();

    if (function_exists('as_schedule_recurring_action')) {
        $already = function_exists('as_has_scheduled_action')
            ? as_has_scheduled_action($hook)
            : (bool) as_next_scheduled_action($hook);
        if (!$already) {
            as_schedule_recurring_action($next, DAY_IN_SECONDS, $hook);
        }
        return;
    }

    if (!wp_next_scheduled($hook)) {
        wp_schedule_event($next, 'daily', $hook);
    }
});

add_action('wp_dashboard_setup', function () {
    if (!current_user_can('manage_woocommerce')) {
        return;
    }
    wp_add_dashboard_widget(
        'bonton_checkout_health_widget',
        'Checkout health',
        __NAMESPACE__ . '\\bonton_checkout_health_widget'
    );
});

add_action('admin_menu', function () {
    add_submenu_page(
        'woocommerce',
        'Checkout health',
        'Checkout health',
        'manage_woocommerce',
        'bonton-checkout-health',
        __NAMESPACE__ . '\\bonton_checkout_health_admin_page'
    );
}, 64);

add_action('admin_post_bonton_checkout_health_refresh', function () {
    if (!current_user_can('manage_woocommerce')) {
        wp_die('Forbidden');
    }
    check_admin_referer('bonton_checkout_health_refresh');
    bonton_checkout_health_refresh();
    $redirect = wp_get_referer();
    if (!$redirect) {
        $redirect = admin_url('index.php');
    }
    wp_safe_redirect(add_query_arg('bonton_health_refreshed', '1', $redirect));
    exit;
});

function bonton_checkout_health_refresh_form()
{
    $action = admin_url('admin-post.php');
    ?>
    <form method="post" action="<?php echo esc_url($action); ?>" style="display:inline;">
        <?php wp_nonce_field('bonton_checkout_health_refresh'); ?>
        <input type="hidden" name="action" value="bonton_checkout_health_refresh">
        <button type="submit" class="button">Refresh report</button>
    </form>
    <?php
}

function bonton_checkout_health_widget()
{
    if (!empty($_GET['bonton_health_refreshed'])) {
        echo '<div class="notice notice-success inline"><p>Checkout health report updated.</p></div>';
    }

    $report = get_option('bonton_checkout_health_report');
    if (!is_array($report) || empty($report['totals'])) {
        echo '<p>No report yet. Click refresh once — after that it updates every morning.</p>';
        bonton_checkout_health_refresh_form();
        return;
    }

    $before = $report['totals']['before'];
    $after  = $report['totals']['after'];
    $page   = admin_url('admin.php?page=bonton-checkout-health');
    $tz     = new \DateTimeZone(BONTON_CHECKOUT_HEALTH_TZ);
    $when   = !empty($report['generated_at']) ? new \DateTime($report['generated_at']) : null;
    if ($when) {
        $when->setTimezone($tz);
    }

    $after_ready = (intval($after['paid']) + intval($after['failed'])) > 0;

    bonton_checkout_health_echo_schema_notice($report);

    echo '<p style="margin:0 0 10px;">Baseline is the six months before the 3 Oct 2026, 9am checkout page updates. Fail rate = failed ÷ (failed + paid).</p>';

    echo '<p style="margin:0 0 12px;font-size:1.35em;line-height:1.3;"><strong>' . esc_html(bonton_checkout_health_pct($before)) . '</strong> baseline fail rate';
    echo '<span style="display:block;font-size:13px;font-weight:normal;color:#646970;">' . intval($before['failed']) . ' failed · ' . intval($before['paid']) . ' paid';
    echo bonton_checkout_health_fail_causes_suffix($before);
    echo '</span></p>';

    if (!$after_ready) {
        echo '<p style="margin:0 0 12px;padding:8px 10px;background:#f0f0f1;">Since checkout page updates: none in the last snapshot. Refresh (or wait for 6:15am) to pick up orders since then — that refresh is incremental now.</p>';
    } else {
        echo '<p style="margin:0 0 12px;">Since checkout page updates: <strong>' . esc_html(bonton_checkout_health_pct($after)) . '</strong> (' . intval($after['failed']) . ' failed / ' . intval($after['paid']) . ' paid)';
        echo bonton_checkout_health_fail_causes_suffix($after);
        echo '.</p>';
    }

    $weeks = array_slice(array_reverse($report['weeks']), 0, 8);
    if ($weeks) {
        echo '<p style="margin:0 0 6px;"><strong>Last 8 weeks</strong></p>';
        echo '<table class="widefat striped"><thead><tr><th>Week of</th><th>Paid</th><th>Failed</th><th>Fail rate</th></tr></thead><tbody>';
        foreach ($weeks as $week) {
            echo '<tr>';
            echo '<td>' . esc_html($week['week_start']) . '</td>';
            echo '<td>' . intval($week['paid']) . '</td>';
            echo '<td>' . intval($week['failed']) . '</td>';
            echo '<td>' . bonton_checkout_health_fail_bar($week['fail_rate']) . esc_html(bonton_checkout_health_pct($week)) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    $recent = array_slice(isset($report['failed_order_sample']) ? $report['failed_order_sample'] : [], 0, 5);
    if ($recent) {
        echo '<p style="margin:12px 0 6px;"><strong>Recent failed orders</strong></p><ul style="margin:0;">';
        foreach ($recent as $row) {
            try {
                $dt = new \DateTime($row['date']);
                $dt->setTimezone($tz);
                $when_row = $dt->format('M j');
            } catch (\Exception $e) {
                $when_row = '';
            }
            $url = bonton_checkout_health_order_url($row['id']);
            echo '<li><a href="' . esc_url($url) . '">#' . intval($row['id']) . '</a> · ' . esc_html($when_row) . ' · ' . esc_html(bonton_checkout_health_class_label(isset($row['primary']) ? $row['primary'] : $row['class'])) . '</li>';
        }
        echo '</ul>';
    }

    echo '<p style="margin:12px 0 0;">';
    if ($when) {
        echo 'Updated ' . esc_html($when->format('D, M j g:ia')) . ' · ';
    }
    echo '<a href="' . esc_url($page) . '">Months, weeks, and all recent failures</a></p>';
    echo '<p style="margin:8px 0 0;">';
    bonton_checkout_health_refresh_form();
    echo '</p>';
}

function bonton_checkout_health_admin_page()
{
    if (!current_user_can('manage_woocommerce')) {
        return;
    }

    echo '<div class="wrap">';
    echo '<h1>Checkout health</h1>';

    if (!empty($_GET['bonton_health_refreshed'])) {
        echo '<div class="notice notice-success is-dismissible"><p>Report updated.</p></div>';
    }

    $report = get_option('bonton_checkout_health_report');
    echo '<p>Fail rate = failed orders ÷ (failed + paid), by the date each order was created and its status now. It is kept unchanged so it compares with earlier snapshots. Causes come from the gateway\'s failure notes on each order, read by result: a fraud-rule reversal means the bank approved the card and the Moneris AVS/CVD/3DS settings reversed it.</p>';

    if (!is_array($report) || empty($report['weeks'])) {
        echo '<p>No cached report yet. This first run can take a minute.</p>';
        bonton_checkout_health_refresh_form();
        echo '</div>';
        return;
    }

    $tz   = new \DateTimeZone(BONTON_CHECKOUT_HEALTH_TZ);
    $when = !empty($report['generated_at']) ? new \DateTime($report['generated_at']) : null;
    if ($when) {
        $when->setTimezone($tz);
        echo '<p>Last updated ' . esc_html($when->format('l, F j, Y g:ia T'));
        if (!empty($report['build']) && $report['build'] === 'incremental') {
            echo ' (incremental — baseline reused)';
        }
        echo '. This is a snapshot — it does not update as orders come in. The next automatic run is around 6:15am Edmonton. Refresh recounts orders since launch week; it no longer walks the six-month baseline.</p>';
    }

    bonton_checkout_health_refresh_form();
    bonton_checkout_health_echo_schema_notice($report);

    $before = $report['totals']['before'];
    $after  = $report['totals']['after'];
    $after_ready = (intval($after['paid']) + intval($after['failed'])) > 0;

    echo '<h2>Baseline (before 3 Oct 2026, 9am)</h2>';
    echo '<p style="font-size:1.5em;margin:0.25em 0 0.5em;"><strong>' . esc_html(bonton_checkout_health_pct($before)) . '</strong> of created orders failed</p>';
    echo '<p>' . intval($before['failed']) . ' failed · ' . intval($before['paid']) . ' paid · ' . intval($before['cancelled']) . ' cancelled.</p>';
    bonton_checkout_health_echo_fail_causes($before, true);
    bonton_checkout_health_echo_attempts($before);

    echo '<h2>Since checkout page updates</h2>';
    if (!$after_ready) {
        echo '<p>None in the last snapshot. Orders since then will show after the next report run (Refresh, or 6:15am).</p>';
    } else {
        echo '<p><strong>' . esc_html(bonton_checkout_health_pct($after)) . '</strong> fail rate (' . intval($after['failed']) . ' failed / ' . intval($after['paid']) . ' paid). Compare that to the baseline above.</p>';
        bonton_checkout_health_echo_fail_causes($after, false);
        bonton_checkout_health_echo_attempts($after);
        bonton_checkout_health_echo_methods($after);
    }

    $months = isset($report['months']) ? $report['months'] : bonton_checkout_health_months_from_weeks($report['weeks']);
    if ($months) {
        echo '<h2>By month</h2>';
        echo '<table class="widefat striped" style="max-width:64rem;">';
        echo '<thead><tr><th>Month</th><th>Paid</th><th>Failed</th><th>Fail rate</th><th>Bank declined</th><th>Fraud-rule reversal</th><th>Incomplete / ticket</th><th>Other</th><th>Failed attempts<br><small>by attempt date</small></th><th>Failed, then paid<br><small>same order</small></th></tr></thead><tbody>';
        foreach (array_reverse($months) as $month) {
            $label = $month['month'];
            try {
                $md = new \DateTime($month['month'] . '-01', $tz);
                $label = $md->format('F Y');
            } catch (\Exception $e) {
                // keep Y-m
            }
            echo '<tr>';
            echo '<td>' . esc_html($label) . '</td>';
            echo '<td>' . intval($month['paid']) . '</td>';
            echo '<td>' . intval($month['failed']) . '</td>';
            echo '<td>' . bonton_checkout_health_fail_bar($month['fail_rate']) . esc_html(bonton_checkout_health_pct($month)) . '</td>';
            bonton_checkout_health_echo_group_cells($month);
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    echo '<h2>By week</h2>';
    echo '<table class="widefat striped">';
    echo '<thead><tr><th>Week of</th><th>Period</th><th>Paid</th><th>Failed</th><th>Cancelled</th><th>Fail rate</th><th>Bank declined</th><th>Fraud-rule reversal</th><th>Incomplete / ticket</th><th>Other</th><th>Failed attempts</th><th>Failed, then paid</th><th>place-order-debug files</th></tr></thead><tbody>';
    foreach (array_reverse($report['weeks']) as $week) {
        echo '<tr>';
        echo '<td>' . esc_html($week['week_start']) . '</td>';
        echo '<td>' . esc_html($week['period']) . '</td>';
        echo '<td>' . intval($week['paid']) . '</td>';
        echo '<td>' . intval($week['failed']) . '</td>';
        echo '<td>' . intval($week['cancelled']) . '</td>';
        echo '<td>' . bonton_checkout_health_fail_bar($week['fail_rate']) . esc_html(bonton_checkout_health_pct($week)) . '</td>';
        bonton_checkout_health_echo_group_cells($week);
        echo '<td>' . intval($week['place_order_debug']) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';

    $sample = isset($report['failed_order_sample']) ? $report['failed_order_sample'] : [];
    if ($sample) {
        echo '<h2>Recent failed orders</h2>';
        echo '<p>Newest ' . count($sample) . ' failed orders (no customer details). The cause is read from the latest gateway failure note; evidence lists everything found across attempts.</p>';
        echo '<table class="widefat striped">';
        echo '<thead><tr><th>Order</th><th>When</th><th>Method</th><th>Cause</th><th>Evidence</th><th>Attempts</th><th>Latest gateway note</th></tr></thead><tbody>';
        foreach ($sample as $row) {
            try {
                $dt = new \DateTime($row['date']);
                $dt->setTimezone($tz);
                $when_row = $dt->format('M j, Y g:ia');
            } catch (\Exception $e) {
                $when_row = '';
            }
            $note = isset($row['note']) ? $row['note'] : '';
            if (strlen($note) > 220) {
                $note = substr($note, 0, 217) . '...';
            }
            echo '<tr>';
            echo '<td><a href="' . esc_url(bonton_checkout_health_order_url($row['id'])) . '">#' . intval($row['id']) . '</a></td>';
            $flags = isset($row['flags']) && is_array($row['flags']) ? array_map(__NAMESPACE__ . '\\bonton_checkout_health_flag_label', $row['flags']) : [];
            echo '<td>' . esc_html($when_row) . '</td>';
            echo '<td>' . esc_html(isset($row['payment_method']) ? $row['payment_method'] : '') . '</td>';
            echo '<td>' . esc_html(bonton_checkout_health_class_label(isset($row['primary']) ? $row['primary'] : $row['class'])) . '</td>';
            echo '<td>' . esc_html(implode(', ', $flags)) . '</td>';
            echo '<td>' . (isset($row['attempts']) ? intval($row['attempts']) : '—') . '</td>';
            echo '<td>' . esc_html($note) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    $debug = isset($report['place_order_debug']) ? $report['place_order_debug'] : [];
    if (!empty($debug['attempts'])) {
        echo '<h2>Leftover Place Order debug logs</h2>';
        echo '<p>Woo leftover <code>place-order-debug</code> files: <strong>' . intval($debug['attempts']) . '</strong>. Files that stop at steps 1–2 never became orders (validation stops before the checkout page updates: ' . intval($debug['before']['validation']) . '; after: ' . intval($debug['after']['validation']) . '). Files that reach steps 4–5 usually belong to an order that already exists and may be counted above, so do not add these to failed orders as separate lost sales.</p>';
        if (!empty($debug['by_last_step'])) {
            echo '<ul>';
            $i = 0;
            foreach ($debug['by_last_step'] as $step => $count) {
                if ($i++ > 8) {
                    break;
                }
                echo '<li>' . intval($count) . ' × ' . esc_html($step) . '</li>';
            }
            echo '</ul>';
        }
    }

    bonton_checkout_health_echo_gateway(isset($report['gateway']) ? $report['gateway'] : null);

    $retention = isset($report['retention']) && is_array($report['retention']) ? $report['retention'] : [];
    if ($retention) {
        $labels = ['checkout_health_logs' => 'Checkout-health log', 'place_order_debug' => 'place-order-debug', 'moneris_logs' => 'Moneris log'];
        $parts = [];
        foreach ($labels as $key => $label) {
            $parts[] = $label . ': ' . (!empty($retention[$key]) ? $retention[$key] : 'none on disk');
        }
        echo '<h2>Coverage</h2>';
        echo '<p>Oldest retained log files — ' . esc_html(implode(' · ', $parts)) . '. Order counts and causes come from orders and their notes, which are kept indefinitely; log files are pruned by WooCommerce. Checkout-health log entries written before the December 2026 update have empty note text.</p>';
    }

    echo '</div>';
}

function bonton_checkout_health_echo_schema_notice($report)
{
    if (isset($report['schema']) && intval($report['schema']) === BONTON_CHECKOUT_HEALTH_SCHEMA) {
        return;
    }
    echo '<div class="notice notice-warning inline"><p>This snapshot was built before the failure-cause update and lacks the new breakdown. The next refresh rebuilds it in full (it can take a few minutes).</p></div>';
}

function bonton_checkout_health_echo_group_cells($row)
{
    $has = isset($row['by_primary']) && is_array($row['by_primary']);
    $groups = bonton_checkout_health_group_primaries($has ? $row['by_primary'] : []);
    foreach (['declined', 'fraud_rules', 'incomplete', 'other'] as $key) {
        echo '<td>' . ($has ? intval($groups[$key]) : '—') . '</td>';
    }
    echo '<td>' . (isset($row['failed_attempts']) ? intval($row['failed_attempts']) : '—') . '</td>';
    echo '<td>' . (isset($row['recovered']) ? intval($row['recovered']) : '—') . '</td>';
}

function bonton_checkout_health_echo_attempts($row)
{
    if (!isset($row['failed_attempts'])) {
        return;
    }
    $failed = isset($row['failed']) ? intval($row['failed']) : 0;
    $noted  = isset($row['failed_with_note']) ? intval($row['failed_with_note']) : 0;
    echo '<p>' . intval($row['failed_attempts']) . ' failed payment attempts (by attempt date; one order can have several) · '
        . intval($row['recovered']) . ' orders failed at least once and are now paid (same order only; a retry as a new order is not linked) · '
        . ($failed > 0 ? $noted . ' of ' . $failed . ' failed orders have a gateway failure note.' : '')
        . '</p>';
}

function bonton_checkout_health_echo_methods($row)
{
    if (empty($row['by_method']) || !is_array($row['by_method'])) {
        return;
    }
    echo '<table class="widefat striped" style="max-width:32rem;margin-bottom:1em;"><thead><tr><th>Payment method</th><th>Paid</th><th>Failed</th><th>Fail rate</th></tr></thead><tbody>';
    foreach ($row['by_method'] as $method => $counts) {
        $counts = bonton_checkout_health_with_fail_rate($counts);
        echo '<tr><td>' . esc_html($method) . '</td><td>' . intval($counts['paid']) . '</td><td>' . intval($counts['failed']) . '</td><td>' . esc_html(bonton_checkout_health_pct($counts)) . '</td></tr>';
    }
    echo '</tbody></table>';
}

function bonton_checkout_health_empty_weeks(\DateTime $start, \DateTime $end, \DateTime $shipped)
{
    $weeks = [];
    $cursor = clone $start;
    $cursor->setTime(0, 0, 0);
    $cursor->modify('monday this week');

    while ($cursor <= $end) {
        $key = $cursor->format('o-\WW');
        $week_end = (clone $cursor)->modify('+6 days')->setTime(23, 59, 59);
        if ($week_end < $shipped) {
            $period = 'before';
        } elseif ($cursor >= $shipped) {
            $period = 'after';
        } else {
            $period = 'straddle';
        }

        $weeks[$key] = [
            'week'              => $key,
            'week_start'        => $cursor->format('Y-m-d'),
            'period'            => $period,
            'paid'              => 0,
            'failed'            => 0,
            'cancelled'         => 0,
            'pending'           => 0,
            'other'             => 0,
            'avs_address'       => 0,
            'cvd'               => 0,
            'other_decline'     => 0,
            'place_order_debug' => 0,
            'validation_debug'  => 0,
            'payment_debug'     => 0,
            'fail_rate'         => 0,
            // Failed-order causes, by order-created week.
            'by_primary'        => [],
            // Gateway failure notes, by the week the attempt happened.
            'failed_attempts'   => 0,
            // Created this week, now paid, with at least one earlier failed attempt.
            'recovered'         => 0,
        ];
        $cursor->modify('+1 week');
    }

    return $weeks;
}

function bonton_checkout_health_fill_orders(array $weeks, \DateTime $start, \DateTime $end, \DateTime $shipped, $detail_limit)
{
    $tz            = new \DateTimeZone(BONTON_CHECKOUT_HEALTH_TZ);
    $paid_statuses = ['processing', 'completed', 'ws-processing', 'ws-completed'];
    $fail_statuses = ['failed', 'cancelled', 'pending', 'on-hold', 'checkout-draft'];
    $sample        = [];
    $split         = [
        'before' => bonton_checkout_health_empty_period_row(),
        'after'  => bonton_checkout_health_empty_period_row(),
    ];
    $shipped_ts    = $shipped->getTimestamp();

    // Failed attempts, counted by the date of the attempt (not the order).
    $failure_notes = bonton_checkout_health_failure_notes_since($start, $end);
    foreach ($failure_notes as $notes) {
        foreach ($notes as $note) {
            $at = (new \DateTime('@' . $note['at']))->setTimezone($tz);
            $week = $at->format('o-\WW');
            if (isset($weeks[$week])) {
                $weeks[$week]['failed_attempts'] = intval(isset($weeks[$week]['failed_attempts']) ? $weeks[$week]['failed_attempts'] : 0) + 1;
            }
            $split[$note['at'] >= $shipped_ts ? 'after' : 'before']['failed_attempts']++;
        }
    }

    $statuses = array_merge($paid_statuses, $fail_statuses);
    $offset   = 0;
    $batch    = 2000;
    $loaded   = 0;
    do {
        // Plain rows, not order objects: paid orders only need these four
        // fields, and loading every order object over months of orders ran
        // out of memory (object caches keep each one for the whole request).
        $rows = bonton_checkout_health_order_rows($start, $end, $statuses, $batch, $offset);
        $offset += $batch;

        foreach ($rows as $row) {
            $created_ts = $row['created'];
            $local = (new \DateTime('@' . $created_ts))->setTimezone($tz);
            $week  = $local->format('o-\WW');
            if (!isset($weeks[$week])) {
                continue;
            }

            $id     = $row['id'];
            $side   = $created_ts >= $shipped_ts ? 'after' : 'before';
            $status = $row['status'];
            $method = $row['payment_method'] !== '' ? $row['payment_method'] : 'none';
            $notes  = isset($failure_notes[$id]) ? $failure_notes[$id] : [];

            if (in_array($status, $paid_statuses, true)) {
                $weeks[$week]['paid']++;
                $split[$side]['paid']++;
                bonton_checkout_health_count_method($split[$side], $method, 'paid');
                if ($notes) {
                    $weeks[$week]['recovered'] = intval(isset($weeks[$week]['recovered']) ? $weeks[$week]['recovered'] : 0) + 1;
                    $split[$side]['recovered']++;
                }
                continue;
            }

            if ($status === 'failed') {
                $weeks[$week]['failed']++;
                $split[$side]['failed']++;
                bonton_checkout_health_count_method($split[$side], $method, 'failed');
            } elseif ($status === 'cancelled') {
                $weeks[$week]['cancelled']++;
                $split[$side]['cancelled']++;
            } elseif (in_array($status, ['pending', 'checkout-draft'], true)) {
                $weeks[$week]['pending']++;
                $split[$side]['pending']++;
            } else {
                $weeks[$week]['other']++;
            }

            // Legacy columns: same single-bucket classifier as earlier
            // snapshots, now over the full note text.
            $blob  = bonton_checkout_health_order_note_blob($id);
            $class = bonton_checkout_health_classify_text($blob);
            if ($class === 'avs_address') {
                $weeks[$week]['avs_address']++;
                $split[$side]['avs_address']++;
            } elseif ($class === 'cvd') {
                $weeks[$week]['cvd']++;
                $split[$side]['cvd']++;
            } elseif ($status === 'failed') {
                $weeks[$week]['other_decline']++;
            }

            if ($status !== 'failed') {
                continue;
            }

            $bucket = bonton_checkout_health_fail_bucket($class);
            $split[$side]['by_class'][$bucket]++;

            // Only failed orders are loaded as objects, for their AVS/CVD meta.
            $order = function_exists('wc_get_order') ? wc_get_order($id) : null;
            $evidence = $order instanceof \WC_Order
                ? bonton_checkout_health_order_evidence($order, $notes)
                : bonton_checkout_health_order_evidence(null, $notes);
            unset($order);
            if (++$loaded % 100 === 0) {
                bonton_checkout_health_release_memory();
            }

            $primary  = $evidence['primary'];
            if (!isset($weeks[$week]['by_primary']) || !is_array($weeks[$week]['by_primary'])) {
                $weeks[$week]['by_primary'] = [];
            }
            $weeks[$week]['by_primary'][$primary] = (isset($weeks[$week]['by_primary'][$primary]) ? $weeks[$week]['by_primary'][$primary] : 0) + 1;
            $split[$side]['by_primary'][$primary] = (isset($split[$side]['by_primary'][$primary]) ? $split[$side]['by_primary'][$primary] : 0) + 1;
            if ($evidence['attempts'] > 0) {
                $split[$side]['failed_with_note']++;
            }

            if ($detail_limit > 0) {
                $sample[] = [
                    'id'             => $id,
                    'date'           => $local->format(DATE_ATOM),
                    'period'         => $side,
                    'status'         => $status,
                    'class'          => $class,
                    'primary'        => $primary,
                    'flags'          => $evidence['flags'],
                    'attempts'       => $evidence['attempts'],
                    'status_code'    => $evidence['status_code'],
                    'payment_method' => $method,
                    'note'           => $evidence['latest_note'] !== '' ? $evidence['latest_note'] : $blob,
                ];
                if (count($sample) > $detail_limit) {
                    $sample = array_slice($sample, -$detail_limit);
                }
            }
        }

        $more = count($rows) === $batch;
        unset($rows);
        bonton_checkout_health_release_memory();
    } while ($more);

    foreach ($weeks as $key => $week) {
        if ($key === '_sample' || $key === '_split') {
            continue;
        }
        $weeks[$key] = bonton_checkout_health_with_fail_rate($week);
    }

    $weeks['_sample'] = $sample;
    $weeks['_split']  = [
        'before' => bonton_checkout_health_with_fail_rate($split['before']),
        'after'  => bonton_checkout_health_with_fail_rate($split['after']),
    ];

    return $weeks;
}

/**
 * Orders created in [$start, $end] with one of $statuses, as plain rows:
 * id, status (no wc- prefix), created (UTC timestamp), payment_method.
 * Orders only, never refunds. Reads the HPOS table when it is the
 * authoritative store, otherwise posts + postmeta.
 *
 * @return array<int, array{id:int, status:string, created:int, payment_method:string}>
 */
function bonton_checkout_health_order_rows(\DateTime $start, \DateTime $end, array $statuses, $limit, $offset)
{
    global $wpdb;

    $start_gmt = (clone $start)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $end_gmt   = (clone $end)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $wc_status = array_map(function ($status) {
        return 'wc-' . $status;
    }, $statuses);
    $in = implode(',', array_fill(0, count($wc_status), '%s'));

    $hpos = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')
        && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

    if ($hpos) {
        $table = $wpdb->prefix . 'wc_orders';
        $sql = "SELECT id, status, date_created_gmt AS created, payment_method
                FROM {$table}
                WHERE type = 'shop_order'
                  AND status IN ({$in})
                  AND date_created_gmt BETWEEN %s AND %s
                ORDER BY date_created_gmt ASC, id ASC
                LIMIT %d OFFSET %d";
    } else {
        $sql = "SELECT p.ID AS id, p.post_status AS status, p.post_date_gmt AS created, COALESCE(pm.meta_value, '') AS payment_method
                FROM {$wpdb->posts} p
                LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_payment_method'
                WHERE p.post_type = 'shop_order'
                  AND p.post_status IN ({$in})
                  AND p.post_date_gmt BETWEEN %s AND %s
                ORDER BY p.post_date_gmt ASC, p.ID ASC
                LIMIT %d OFFSET %d";
    }

    $args = array_merge($wc_status, [$start_gmt, $end_gmt, intval($limit), intval($offset)]);
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    $results = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);

    $out = [];
    foreach ((array) $results as $r) {
        $ts = strtotime($r['created'] . ' UTC');
        if ($ts === false) {
            continue;
        }
        $status = (string) $r['status'];
        $out[] = [
            'id'             => (int) $r['id'],
            'status'         => strpos($status, 'wc-') === 0 ? substr($status, 3) : $status,
            'created'        => $ts,
            'payment_method' => (string) $r['payment_method'],
        ];
    }

    return $out;
}

/**
 * Drop in-memory object cache copies where the cache supports it.
 */
function bonton_checkout_health_release_memory()
{
    if (function_exists('wp_cache_flush_runtime') && (!function_exists('wp_cache_supports') || wp_cache_supports('flush_runtime'))) {
        wp_cache_flush_runtime();
    }
}

function bonton_checkout_health_count_method(array &$row, $method, $field)
{
    if (!isset($row['by_method'][$method])) {
        $row['by_method'][$method] = ['paid' => 0, 'failed' => 0];
    }
    $row['by_method'][$method][$field]++;
}

/**
 * Internal order notes, newest first, untruncated. Classification reads the
 * full text; only display code shortens it.
 */
function bonton_checkout_health_order_note_blob($order)
{
    $order_id = is_object($order) ? $order->get_id() : (int) $order;
    $parts = [];
    if (function_exists('wc_get_order_notes')) {
        $notes = wc_get_order_notes([
            'order_id' => $order_id,
            'type'     => 'internal',
            'limit'    => 20,
        ]);
        foreach ($notes as $note) {
            $parts[] = wp_strip_all_tags($note->content);
        }
    }

    return trim(implode(' | ', $parts));
}

/**
 * Gateway failure notes are written by the payment framework as
 * "<Method title> Payment Failed (<detail>)", once per failed attempt.
 */
function bonton_checkout_health_is_failure_note($text)
{
    return (bool) preg_match('/Payment Failed \(/i', (string) $text);
}

/**
 * Primary categories, in precedence order. An attempt can carry several
 * evidence flags; the first category here whose flag is present becomes its
 * primary category, which is what totals count.
 *
 * Fraud-rule reasons come first: they only appear when the bank approved the
 * authorization and the Moneris plugin's own AVS/CVD/3DS settings reversed it.
 * Mismatches rank above "could not be verified", because a mismatch is the
 * stronger signal.
 */
function bonton_checkout_health_primary_order()
{
    return [
        'cvd_mismatch',
        'avs_mismatch',
        'tds_failed',
        'avs_unverified',
        'cvd_unverified',
        'fraud_rule_other',
        'issuer_decline',
        'incomplete',
        'transport',
    ];
}

/**
 * The fraud-rule categories: approved by the bank, reversed by local settings.
 */
function bonton_checkout_health_fraud_rule_primaries()
{
    return ['cvd_mismatch', 'avs_mismatch', 'tds_failed', 'avs_unverified', 'cvd_unverified', 'fraud_rule_other'];
}

/**
 * Classify one gateway failure note by its result values.
 *
 * Moneris (3.x) failure note shapes:
 * - Fraud-rule reversal: "Status code 027: AVS could not be verified, CAVV
 *   authentication failed. Transaction ID …". The status code is the
 *   approved authorization's code (< 050).
 * - Bank decline: "Status code 481" / "Status code 05: DECLINED" (>= 050).
 * - No response code, e.g. an invalid ticket: "Transaction incomplete".
 *
 * The plugin's rejection message adds "CAVV authentication failed" whenever
 * 3DS is enabled and the 3DS result is empty, even though its decision
 * skipped the empty result. So CAVV next to an AVS/CSC reason is not proof
 * of a 3DS failure (tds_unconfirmed). CAVV alone is: without an AVS or CSC
 * reason, the reversal can only have come from a real 3DS result.
 *
 * @return array{primary:string, flags:string[], status_code:?string}
 */
function bonton_checkout_health_classify_note($text)
{
    $t     = (string) $text;
    $flags = [];
    $code  = null;

    // Moneris response codes are three digits: 000-049 approved, 050+ declined.
    // Anything else is recorded but not interpreted.
    $coded = false;
    if (preg_match('/status code:?\s*(\d{1,3})\b/i', $t, $m)) {
        $code = $m[1];
        if (strlen($code) === 3) {
            $coded   = true;
            $flags[] = intval($code) < 50 ? 'gateway_approved' : 'issuer_decline';
        }
    }

    if (preg_match('/\bAVS postal code (?:no )?match, street address (?:no )?match/i', $t)) {
        $flags[] = 'avs_mismatch';
    }
    if (preg_match('/\bAVS could not be verified/i', $t)) {
        $flags[] = 'avs_unverified';
    }
    if (preg_match('/\bAVS unknown error/i', $t)) {
        $flags[] = 'avs_unknown';
    }
    if (preg_match('/\bCSC no match/i', $t)) {
        $flags[] = 'cvd_mismatch';
    }
    if (preg_match('/\bCSC could not be verified/i', $t)) {
        $flags[] = 'cvd_unverified';
    }
    if (preg_match('/\bCSC invalid/i', $t)) {
        $flags[] = 'cvd_unknown';
    }

    $has_avs_cvd = (bool) array_intersect($flags, ['avs_mismatch', 'avs_unverified', 'avs_unknown', 'cvd_mismatch', 'cvd_unverified', 'cvd_unknown']);
    if (preg_match('/\bCAVV\b.*authentication failed/i', $t)) {
        $flags[] = $has_avs_cvd ? 'tds_unconfirmed' : 'tds_failed';
    }

    $has_fraud_reason = $has_avs_cvd || in_array('tds_failed', $flags, true);
    if ($has_fraud_reason) {
        $flags[] = 'local_reversal';
        if (in_array('avs_unknown', $flags, true) || in_array('cvd_unknown', $flags, true)) {
            $flags[] = 'fraud_rule_other';
        }
    }

    if (preg_match('/transaction incomplete|invalid ticket|ticket (?:is )?(?:invalid|expired)/i', $t)) {
        $flags[] = 'incomplete';
    }
    if (preg_match('/curl error|timed? ?out|could not connect|connection (?:refused|reset|failed)|request failed|communication error|http error/i', $t)) {
        $flags[] = 'transport';
    }
    // Notes without a three-digit code may still spell out a decline.
    if (!$coded && preg_match('/declin|do not honou?r|insufficient|hold card|expired card|pick ?up card/i', $t)) {
        $flags[] = 'issuer_decline';
    }

    $flags   = array_values(array_unique($flags));
    $primary = 'other';
    foreach (bonton_checkout_health_primary_order() as $candidate) {
        if (in_array($candidate, $flags, true)) {
            $primary = $candidate;
            break;
        }
    }

    return [
        'primary'     => $primary,
        'flags'       => $flags,
        'status_code' => $code,
    ];
}

/**
 * AVS/CVD results the Moneris plugin stored on the order.
 *
 * The plugin writes _wc_moneris_avs / _wc_moneris_csc only on approved or
 * held paths, so a missing value on a failed order means "unknown", never
 * "check did not run". Raw codes are card-specific; the plugin's own mapping
 * is used when it is available. Match results are recorded as matches, not
 * failures.
 *
 * @return string[] evidence flags
 */
function bonton_checkout_health_meta_flags($order)
{
    $flags = [];
    $avs   = strtoupper(trim((string) $order->get_meta('_wc_moneris_avs', true)));
    $csc   = strtoupper(trim((string) $order->get_meta('_wc_moneris_csc', true)));
    $card  = (string) $order->get_meta('_wc_moneris_card_type', true);
    $class = '\WC_Moneris_Checkout_API_Response';

    if ($avs !== '') {
        $unified = class_exists($class) && is_callable([$class, 'get_avs_code_mapping'])
            ? $class::get_avs_code_mapping($card, $avs)
            : null;
        $map = ['Y' => 'avs_match', 'Z' => 'avs_mismatch', 'A' => 'avs_mismatch', 'N' => 'avs_mismatch', 'U' => 'avs_unverified'];
        $flags[] = isset($map[$unified]) ? $map[$unified] : 'avs_unknown';
    }

    if ($csc !== '') {
        // Moneris CVD results look like "1M": the letter is the result.
        $letter  = strlen($csc) > 1 ? $csc[1] : $csc;
        $unified = class_exists($class) && is_callable([$class, 'get_csc_code_mapping'])
            ? $class::get_csc_code_mapping($card, $letter)
            : null;
        $map = ['M' => 'cvd_match', 'N' => 'cvd_mismatch', 'U' => 'cvd_unverified'];
        $flags[] = isset($map[$unified]) ? $map[$unified] : 'cvd_unknown';
    }

    return $flags;
}

/**
 * Evidence for one order from its gateway failure notes (oldest first).
 * Each failure note is one failed attempt; the latest decides the primary
 * category, and flags are the union across attempts.
 *
 * @param array $failure_notes list of ['at' => int, 'text' => string]
 */
function bonton_checkout_health_order_evidence($order, array $failure_notes)
{
    $flags   = [];
    $primary = 'no_gateway_note';
    $code    = null;
    $latest  = '';

    foreach ($failure_notes as $note) {
        $ev      = bonton_checkout_health_classify_note($note['text']);
        $flags   = array_merge($flags, $ev['flags']);
        $primary = $ev['primary'];
        $code    = $ev['status_code'];
        $latest  = $note['text'];
    }

    if (count($failure_notes) > 1) {
        $flags[] = 'repeated';
    }

    if ($order) {
        $flags = array_merge($flags, bonton_checkout_health_meta_flags($order));
    }

    return [
        'primary'     => $primary,
        'flags'       => array_values(array_unique($flags)),
        'attempts'    => count($failure_notes),
        'status_code' => $code,
        'latest_note' => $latest,
    ];
}

/**
 * All gateway failure notes since $start, grouped by order, oldest first.
 * One query instead of a notes lookup per order. Notes live in wp_comments
 * with HPOS too.
 *
 * @return array<int, array<int, array{at:int, text:string}>>
 */
function bonton_checkout_health_failure_notes_since(\DateTime $start, \DateTime $end)
{
    global $wpdb;

    $start_gmt = (clone $start)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $end_gmt   = (clone $end)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT comment_post_ID AS order_id, comment_date_gmt AS at, comment_content AS content
         FROM {$wpdb->comments}
         WHERE comment_type = 'order_note'
           AND comment_date_gmt BETWEEN %s AND %s
           AND comment_content LIKE %s
         ORDER BY comment_date_gmt ASC, comment_ID ASC",
        $start_gmt,
        $end_gmt,
        '%' . $wpdb->esc_like('Payment Failed (') . '%'
    ));

    $out = [];
    foreach ((array) $rows as $row) {
        $ts = strtotime($row->at . ' UTC');
        if ($ts === false) {
            continue;
        }
        $out[(int) $row->order_id][] = [
            'at'   => $ts,
            'text' => wp_strip_all_tags((string) $row->content),
        ];
    }

    return $out;
}

/**
 * Legacy single-bucket classifier. Still used for customer-facing checkout
 * notices and for the legacy avs_address / cvd columns, so those stay
 * comparable with earlier snapshots. Gateway notes use classify_note().
 */
function bonton_checkout_health_classify_text($text)
{
    $t = strtolower((string) $text);

    if (preg_match('/avs|address verification|postal code|postcode|zip code|zip match|locale no match|billing address/', $t)) {
        return 'avs_address';
    }
    if (preg_match('/\bcvd\b|\bcsc\b|\bcvv\b|card security/', $t)) {
        return 'cvd';
    }
    if (preg_match('/complete delivery address|cannot deliver to that address|city, province, and postal/', $t)) {
        return 'avs_address';
    }
    if (preg_match('/declin|do not honor|insufficient|hold card|expired card|timeout|communication/', $t)) {
        return 'decline';
    }
    if (preg_match('/validat|required field|is a required/', $t)) {
        return 'validation';
    }

    return 'other';
}

function bonton_checkout_health_log_dir()
{
    if (class_exists('\Automattic\WooCommerce\Utilities\LoggingUtil')) {
        return \Automattic\WooCommerce\Utilities\LoggingUtil::get_log_directory();
    }
    if (defined('WC_LOG_DIR')) {
        return WC_LOG_DIR;
    }
    $upload = wp_upload_dir(null, false);

    return trailingslashit($upload['basedir']) . 'wc-logs/';
}

function bonton_checkout_health_scan_place_order_logs(\DateTime $start, \DateTime $end, \DateTime $shipped)
{
    $out = [
        'total'    => 0,
        'by_step'  => [],
        'by_class' => [],
        'weekly'   => [],
        'before'   => ['count' => 0, 'validation' => 0, 'payment' => 0],
        'after'    => ['count' => 0, 'validation' => 0, 'payment' => 0],
    ];

    $files = bonton_checkout_health_glob_logs('place-order-debug', $start);
    $tz    = new \DateTimeZone(BONTON_CHECKOUT_HEALTH_TZ);

    foreach ($files as $file) {
        $parsed = bonton_checkout_health_parse_place_order_file($file);
        if (!$parsed) {
            continue;
        }
        if ($parsed['at'] < $start || $parsed['at'] > $end) {
            continue;
        }

        $week = $parsed['at']->setTimezone($tz)->format('o-\WW');
        if (!isset($out['weekly'][$week])) {
            $out['weekly'][$week] = ['count' => 0, 'validation' => 0, 'payment' => 0];
        }

        $out['total']++;
        $step = $parsed['last_step'];
        $out['by_step'][$step] = isset($out['by_step'][$step]) ? $out['by_step'][$step] + 1 : 1;

        $class = $parsed['class'];
        $out['by_class'][$class] = isset($out['by_class'][$class]) ? $out['by_class'][$class] + 1 : 1;
        $out['weekly'][$week]['count']++;
        if ($class === 'validation') {
            $out['weekly'][$week]['validation']++;
        }
        if ($class === 'payment') {
            $out['weekly'][$week]['payment']++;
        }

        $side = $parsed['at'] >= $shipped ? 'after' : 'before';
        $out[$side]['count']++;
        if ($class === 'validation') {
            $out[$side]['validation']++;
        }
        if ($class === 'payment') {
            $out[$side]['payment']++;
        }
    }

    arsort($out['by_step']);
    arsort($out['by_class']);

    $db = bonton_checkout_health_scan_db_logs('place-order-debug%', $start, $end, $shipped);
    if ($db['total'] > 0) {
        $out['total'] += $db['total'];
        $out['before']['count'] += $db['before'];
        $out['after']['count'] += $db['after'];
        $out['db_rows'] = $db['total'];
    }

    return $out;
}

function bonton_checkout_health_parse_place_order_file($file)
{
    $fh = fopen($file, 'r');
    if (!$fh) {
        return null;
    }

    $first_line = fgets($fh);
    $last_step  = '';
    $last_msg   = '';
    $at         = null;

    if (preg_match('/^(\d{4}-\d{2}-\d{2}T[^\s]+)/', (string) $first_line, $m)) {
        try {
            $at = new \DateTime($m[1]);
        } catch (\Exception $e) {
            $at = null;
        }
    }

    if (preg_match('/\[Shortcode #([^\]]+)\]\s*(.*?)(?:\sCONTEXT:|$)/', (string) $first_line, $m)) {
        $last_step = $m[1];
        $last_msg  = $m[2];
    }

    while (($line = fgets($fh)) !== false) {
        if (preg_match('/\[Shortcode #([^\]]+)\]\s*(.*?)(?:\sCONTEXT:|$)/', $line, $m)) {
            $last_step = $m[1];
            $last_msg  = $m[2];
        }
    }
    fclose($fh);

    if (!$at) {
        return null;
    }

    $class = 'other';
    if (stripos($last_step, 'EXPECTEDFAIL') !== false) {
        $class = bonton_checkout_health_classify_text($last_msg);
        if ($class === 'other') {
            $class = 'exception';
        }
    } elseif (in_array($last_step, ['1', '2'], true)) {
        $class = 'validation';
    } elseif (in_array($last_step, ['3'], true)) {
        $class = 'order_create';
    } elseif (in_array($last_step, ['4', '5'], true)) {
        $class = 'payment';
    }

    return [
        'at'        => $at,
        'last_step' => $last_step !== '' ? '#' . $last_step . ' ' . trim($last_msg) : 'unknown',
        'class'     => $class,
    ];
}

function bonton_checkout_health_scan_moneris_logs(\DateTime $start, \DateTime $end, \DateTime $shipped)
{
    $hits = [
        'files'  => 0,
        'avs'    => 0,
        'cvd'    => 0,
        'declined' => 0,
        'before' => 0,
        'after'  => 0,
    ];

    foreach (bonton_checkout_health_glob_logs('moneris', $start) as $file) {
        $hits['files']++;
        $fh = fopen($file, 'r');
        if (!$fh) {
            continue;
        }
        while (($line = fgets($fh)) !== false) {
            if (!preg_match('/^(\d{4}-\d{2}-\d{2}T[^\s]+)/', $line, $m)) {
                continue;
            }
            try {
                $at = new \DateTime($m[1]);
            } catch (\Exception $e) {
                continue;
            }
            if ($at < $start || $at > $end) {
                continue;
            }
            $side = $at >= $shipped ? 'after' : 'before';
            if (preg_match('/AvsResultCode|AVS /i', $line)) {
                $hits['avs']++;
                $hits[$side]++;
            }
            if (preg_match('/\bCVD\b|\bCSC\b|CvdResultCode/i', $line)) {
                $hits['cvd']++;
            }
            if (preg_match('/declin/i', $line)) {
                $hits['declined']++;
            }
        }
        fclose($fh);
    }

    return $hits;
}

function bonton_checkout_health_scan_named_logs($source, \DateTime $start, \DateTime $end, \DateTime $shipped)
{
    $out = ['files' => 0, 'lines' => 0, 'before' => 0, 'after' => 0, 'by_class' => []];

    foreach (bonton_checkout_health_glob_logs($source, $start) as $file) {
        $out['files']++;
        $fh = fopen($file, 'r');
        if (!$fh) {
            continue;
        }
        while (($line = fgets($fh)) !== false) {
            if (!preg_match('/^(\d{4}-\d{2}-\d{2}T[^\s]+)\s+\w+\s+(.*)$/', $line, $m)) {
                continue;
            }
            try {
                $at = new \DateTime($m[1]);
            } catch (\Exception $e) {
                continue;
            }
            if ($at < $start || $at > $end) {
                continue;
            }
            $out['lines']++;
            $side = $at >= $shipped ? 'after' : 'before';
            $out[$side]++;
            $class = bonton_checkout_health_classify_text($m[2]);
            $out['by_class'][$class] = isset($out['by_class'][$class]) ? $out['by_class'][$class] + 1 : 1;
        }
        fclose($fh);
    }

    $db = bonton_checkout_health_scan_db_logs($source . '%', $start, $end, $shipped);
    $out['db_rows'] = $db['total'];
    $out['before'] += $db['before'];
    $out['after'] += $db['after'];

    return $out;
}

function bonton_checkout_health_glob_logs($source_prefix, $mtime_after = null)
{
    $dir = bonton_checkout_health_log_dir();
    if (!is_dir($dir)) {
        return [];
    }

    $matches = glob(trailingslashit($dir) . $source_prefix . '*.log') ?: [];
    if ($mtime_after) {
        $min = $mtime_after->getTimestamp();
        $matches = array_values(array_filter($matches, function ($file) use ($min) {
            $mtime = @filemtime($file);

            return $mtime !== false && $mtime >= $min;
        }));
    }

    return $matches;
}

function bonton_checkout_health_scan_db_logs($source_like, \DateTime $start, \DateTime $end, \DateTime $shipped)
{
    global $wpdb;

    $out = ['total' => 0, 'before' => 0, 'after' => 0];
    $table = $wpdb->prefix . 'woocommerce_log';
    $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
    if ($found !== $table) {
        return $out;
    }

    $start_gmt = (clone $start)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $end_gmt   = (clone $end)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT timestamp FROM {$table} WHERE source LIKE %s AND timestamp BETWEEN %s AND %s",
        $source_like,
        $start_gmt,
        $end_gmt
    ));

    $tz = new \DateTimeZone(BONTON_CHECKOUT_HEALTH_TZ);
    foreach ($rows as $row) {
        $out['total']++;
        try {
            $at = new \DateTime($row->timestamp, new \DateTimeZone('UTC'));
            $at->setTimezone($tz);
        } catch (\Exception $e) {
            continue;
        }
        if ($at >= $shipped) {
            $out['after']++;
        } else {
            $out['before']++;
        }
    }

    return $out;
}

function bonton_checkout_health_months_from_weeks(array $weeks)
{
    $months = [];
    foreach ($weeks as $week) {
        if (empty($week['week_start'])) {
            continue;
        }
        $key = substr($week['week_start'], 0, 7);
        if (!isset($months[$key])) {
            $months[$key] = [
                'month'       => $key,
                'paid'        => 0,
                'failed'      => 0,
                'cancelled'   => 0,
                'avs_address' => 0,
                'cvd'         => 0,
                'fail_rate'   => 0,
                'by_primary'      => [],
                'failed_attempts' => 0,
                'recovered'       => 0,
            ];
        }
        $months[$key]['paid']        += $week['paid'];
        $months[$key]['failed']      += $week['failed'];
        $months[$key]['cancelled']   += $week['cancelled'];
        $months[$key]['avs_address'] += $week['avs_address'];
        $months[$key]['cvd']         += $week['cvd'];
        $months[$key]['failed_attempts'] += isset($week['failed_attempts']) ? intval($week['failed_attempts']) : 0;
        $months[$key]['recovered']       += isset($week['recovered']) ? intval($week['recovered']) : 0;
        if (!empty($week['by_primary']) && is_array($week['by_primary'])) {
            foreach ($week['by_primary'] as $primary => $count) {
                $months[$key]['by_primary'][$primary] = (isset($months[$key]['by_primary'][$primary]) ? $months[$key]['by_primary'][$primary] : 0) + intval($count);
            }
        }
    }

    foreach ($months as $key => $month) {
        $denom = $month['paid'] + $month['failed'];
        $months[$key]['fail_rate'] = $denom > 0 ? round(100 * $month['failed'] / $denom, 1) : 0;
    }

    return array_values($months);
}

function bonton_checkout_health_pct($row)
{
    $paid   = isset($row['paid']) ? intval($row['paid']) : 0;
    $failed = isset($row['failed']) ? intval($row['failed']) : 0;
    if ($paid + $failed === 0) {
        return '—';
    }
    $rate = isset($row['fail_rate']) ? $row['fail_rate'] : 0;

    return $rate . '%';
}

function bonton_checkout_health_class_label($class)
{
    $map = [
        'avs_address'  => 'AVS / address',
        'cvd'          => 'CVD / card code',
        'decline'      => 'Card declined',
        'validation'   => 'Checkout validation',
        'exception'    => 'Checkout exception',
        'payment'      => 'Payment',
        'order_create' => 'Could not create order',
        'other'        => 'Other / unknown',
        // Schema 2 primary categories.
        'cvd_mismatch'     => 'Card code mismatch (fraud rule)',
        'avs_mismatch'     => 'Address mismatch (fraud rule)',
        'tds_failed'       => '3-D Secure failed',
        'avs_unverified'   => 'Address could not be verified (fraud rule)',
        'cvd_unverified'   => 'Card code could not be verified (fraud rule)',
        'fraud_rule_other' => 'Other fraud rule',
        'issuer_decline'   => 'Bank declined',
        'incomplete'       => 'Incomplete / invalid ticket',
        'transport'        => 'Gateway connection error',
        'no_gateway_note'  => 'No gateway failure note',
    ];

    return isset($map[$class]) ? $map[$class] : $class;
}

function bonton_checkout_health_order_url($order_id)
{
    if (function_exists('wc_get_order')) {
        $order = wc_get_order($order_id);
        if ($order && is_callable([$order, 'get_edit_order_url'])) {
            return $order->get_edit_order_url();
        }
    }

    return admin_url('post.php?post=' . intval($order_id) . '&action=edit');
}

function bonton_checkout_health_fail_bar($rate)
{
    $width = max(0, min(100, floatval($rate)));

    return '<span style="display:inline-block;width:72px;height:8px;background:#dcdcde;vertical-align:middle;margin-right:6px;"><span style="display:block;height:8px;width:' . esc_attr($width) . '%;background:#b32d2e;"></span></span>';
}

function bonton_checkout_health_empty_period_row()
{
    return [
        'paid'        => 0,
        'failed'      => 0,
        'cancelled'   => 0,
        'pending'     => 0,
        'avs_address' => 0,
        'cvd'         => 0,
        'fail_rate'   => 0,
        'by_class'    => bonton_checkout_health_empty_by_class(),
        // Schema 2: failed-order causes by evidence, not by keyword.
        'by_primary'       => [],
        'by_method'        => [],
        'failed_attempts'  => 0,
        'recovered'        => 0,
        'failed_with_note' => 0,
    ];
}

function bonton_checkout_health_empty_by_class()
{
    return [
        'avs_address' => 0,
        'cvd'         => 0,
        'decline'     => 0,
        'validation'  => 0,
        'other'       => 0,
    ];
}

function bonton_checkout_health_fail_bucket($class)
{
    if (in_array($class, ['avs_address', 'cvd', 'decline', 'validation'], true)) {
        return $class;
    }

    return 'other';
}

function bonton_checkout_health_normalize_by_class($by_class)
{
    $out = bonton_checkout_health_empty_by_class();
    if (!is_array($by_class)) {
        return $out;
    }
    foreach ($by_class as $key => $count) {
        $out[bonton_checkout_health_fail_bucket($key)] += intval($count);
    }

    return $out;
}

function bonton_checkout_health_fail_causes_text($row)
{
    $failed = isset($row['failed']) ? intval($row['failed']) : 0;
    if ($failed > 0 && !empty($row['by_primary']) && is_array($row['by_primary'])) {
        $counts = $row['by_primary'];
        arsort($counts);
        $parts = [];
        foreach ($counts as $primary => $count) {
            if (intval($count) > 0) {
                $parts[] = intval($count) . ' ' . bonton_checkout_health_class_label($primary);
            }
        }
        if ($parts) {
            return 'Of ' . $failed . ' failed: ' . implode(' · ', $parts);
        }
    }

    if (empty($row['by_class']) || !is_array($row['by_class']) || array_sum($row['by_class']) === 0) {
        return '';
    }

    $failed = isset($row['failed']) ? intval($row['failed']) : 0;
    if ($failed === 0) {
        return '';
    }

    $parts = [];
    foreach (bonton_checkout_health_normalize_by_class($row['by_class']) as $class => $count) {
        if ($count <= 0) {
            continue;
        }
        $parts[] = $count . ' ' . bonton_checkout_health_class_label($class);
    }

    if (!$parts) {
        return '';
    }

    return 'Of ' . $failed . ' failed: ' . implode(' · ', $parts);
}

function bonton_checkout_health_fail_causes_suffix($row)
{
    $text = bonton_checkout_health_fail_causes_text($row);
    if ($text === '') {
        return '';
    }

    return ' · ' . esc_html($text);
}

function bonton_checkout_health_echo_fail_causes($row, $awaiting_full)
{
    $text = bonton_checkout_health_fail_causes_text($row);
    if ($text !== '') {
        echo '<p>' . esc_html($text) . '.</p>';
        return;
    }
    if ($awaiting_full && intval($row['failed']) > 0) {
        echo '<p>Cause breakdown of those failed orders will appear after a full rebuild (<code>wp bonton checkout_health --full</code>).</p>';
    }
}

function bonton_checkout_health_with_fail_rate(array $row)
{
    $paid   = isset($row['paid']) ? intval($row['paid']) : 0;
    $failed = isset($row['failed']) ? intval($row['failed']) : 0;
    $row['fail_rate'] = ($paid + $failed) > 0 ? round(100 * $failed / ($paid + $failed), 1) : 0;

    return $row;
}

function bonton_checkout_health_period_totals(array $weeks, $period)
{
    $paid = $failed = $cancelled = $pending = $avs = $cvd = 0;
    foreach ($weeks as $week) {
        if ($week['period'] !== $period) {
            continue;
        }
        $paid      += $week['paid'];
        $failed    += $week['failed'];
        $cancelled += $week['cancelled'];
        $pending   += $week['pending'];
        $avs       += $week['avs_address'];
        $cvd       += $week['cvd'];
    }
    $denom = $paid + $failed;

    return [
        'paid'        => $paid,
        'failed'      => $failed,
        'cancelled'   => $cancelled,
        'pending'     => $pending,
        'avs_address' => $avs,
        'cvd'         => $cvd,
        'fail_rate'   => $denom > 0 ? round(100 * $failed / $denom, 1) : 0,
    ];
}

/**
 * Bank declines, fraud-rule reversals, incomplete/ticket, and the rest,
 * from a by_primary count map.
 */
function bonton_checkout_health_group_primaries($by_primary)
{
    $out = ['declined' => 0, 'fraud_rules' => 0, 'incomplete' => 0, 'other' => 0];
    if (!is_array($by_primary)) {
        return $out;
    }
    $fraud = bonton_checkout_health_fraud_rule_primaries();
    foreach ($by_primary as $primary => $count) {
        $count = intval($count);
        if (in_array($primary, $fraud, true)) {
            $out['fraud_rules'] += $count;
        } elseif ($primary === 'issuer_decline') {
            $out['declined'] += $count;
        } elseif ($primary === 'incomplete') {
            $out['incomplete'] += $count;
        } else {
            $out['other'] += $count;
        }
    }

    return $out;
}

function bonton_checkout_health_flag_label($flag)
{
    $map = [
        'gateway_approved' => 'bank approved',
        'issuer_decline'   => 'bank declined',
        'local_reversal'   => 'reversed by fraud rule',
        'avs_match'        => 'AVS match',
        'avs_mismatch'     => 'AVS mismatch',
        'avs_unverified'   => 'AVS unverifiable',
        'avs_unknown'      => 'AVS unknown',
        'cvd_match'        => 'CVD match',
        'cvd_mismatch'     => 'CVD mismatch',
        'cvd_unverified'   => 'CVD unverifiable',
        'cvd_unknown'      => 'CVD unknown',
        'tds_failed'       => '3DS failed',
        'tds_unconfirmed'  => '3DS message not confirmed',
        'fraud_rule_other' => 'other fraud rule',
        'incomplete'       => 'incomplete',
        'transport'        => 'connection error',
        'repeated'         => 'repeated attempts',
    ];

    return isset($map[$flag]) ? $map[$flag] : $flag;
}

/**
 * Oldest retained log date per source, from WooCommerce's
 * "<source>-YYYY-MM-DD-<hash>.log" file names.
 */
function bonton_checkout_health_retention()
{
    $out = [];
    foreach (['checkout_health_logs' => BONTON_CHECKOUT_HEALTH_SOURCE, 'place_order_debug' => 'place-order-debug', 'moneris_logs' => 'moneris'] as $key => $prefix) {
        $oldest = null;
        foreach (bonton_checkout_health_glob_logs($prefix) as $file) {
            if (preg_match('/-(\d{4}-\d{2}-\d{2})-[a-f0-9]+\.log$/', basename($file), $m)) {
                if ($oldest === null || $m[1] < $oldest) {
                    $oldest = $m[1];
                }
            }
        }
        $out[$key] = $oldest;
    }

    return $out;
}

function bonton_checkout_health_echo_gateway($gateway)
{
    echo '<h2>Gateway responses</h2>';
    if (!is_array($gateway) || empty($gateway['receipts']) && empty($gateway['preloads'])) {
        echo '<p>No gateway diagnostics logged yet. Each Moneris request is logged from the December 2026 update on; this section fills in as customers check out.</p>';
        return;
    }

    $tz = new \DateTimeZone(BONTON_CHECKOUT_HEALTH_TZ);
    $since = (new \DateTime('@' . intval($gateway['since'])))->setTimezone($tz);
    echo '<p>From Moneris\'s own responses since ' . esc_html($since->format('M j, Y g:ia')) . '. A receipt is the server asking Moneris for the result after the customer finishes the payment form, so each receipt is one payment attempt. "Bank approved" is before the plugin\'s fraud rules, which reversed ' . intval($gateway['reversals']) . ' authorizations in this period.</p>';

    echo '<table class="widefat striped" style="max-width:40rem;margin-bottom:1em;"><thead><tr><th>Receipt outcome</th><th>Attempts</th></tr></thead><tbody>';
    foreach ($gateway['receipt_kinds'] as $kind => $count) {
        echo '<tr><td>' . esc_html(bonton_gateway_diag_kind_label($kind)) . '</td><td>' . intval($count) . '</td></tr>';
    }
    echo '<tr><td><strong>All receipts</strong></td><td><strong>' . intval($gateway['receipts']) . '</strong></td></tr>';
    echo '</tbody></table>';

    $failed = array_sum($gateway['failed_receipt_age']);
    if ($failed > 0) {
        $age = $gateway['failed_receipt_age'];
        $billing = $gateway['failed_receipt_billing'];
        $total = $gateway['failed_receipt_total'];
        echo '<p><strong>Receipts that returned no transaction (' . intval($failed) . '):</strong></p><ul style="list-style:disc;margin-left:2em;">';
        echo '<li>Ticket age when the receipt was requested: under 1 min ' . intval($age['under_60s']) . ' · 1–5 min ' . intval($age['60_300s']) . ' · 5–10 min ' . intval($age['300_600s']) . ' · over 10 min ' . intval($age['over_600s']) . ' · ticket created in another session or before logging began ' . intval($age['no_preload_seen']) . '.</li>';
        echo '<li>Billing address changed between the ticket and the order: ' . intval($billing['mismatch']) . ' (unchanged ' . intval($billing['match']) . ', unknown ' . intval($billing['unknown']) . '). Order total changed: ' . intval($total['mismatch']) . ' (unchanged ' . intval($total['match']) . ').</li>';
        echo '<li>Same ticket sent for a receipt more than once: ' . intval($gateway['failed_receipt_reused']) . '.</li>';
        echo '<li>' . intval($gateway['failed_receipt_now_paid']) . ' of ' . intval($gateway['failed_receipt_orders']) . ' orders with such a receipt are now paid (same order).</li>';
        echo '</ul>';
    }

    if (!empty($gateway['preload_errors'])) {
        $parts = [];
        foreach ($gateway['preload_errors'] as $kind => $count) {
            $parts[] = intval($count) . ' ' . bonton_gateway_diag_kind_label($kind);
        }
        echo '<p>Ticket preloads: ' . intval($gateway['preloads']) . ', of which failed: ' . esc_html(implode(' · ', $parts)) . '.</p>';
    } else {
        echo '<p>Ticket preloads: ' . intval($gateway['preloads']) . ', none failed.</p>';
    }

    if (!empty($gateway['tds_status'])) {
        $parts = [];
        foreach ($gateway['tds_status'] as $status => $count) {
            $parts[] = intval($count) . ' ' . $status;
        }
        echo '<p>3-D Secure status on receipts: ' . esc_html(implode(' · ', $parts)) . '.</p>';
    }
}
