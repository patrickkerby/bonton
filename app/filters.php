<?php

namespace App;

/**
 * Add <body> classes
 */
add_filter('body_class', function (array $classes) {
    /** Add page slug if it doesn't exist */
    if (is_single() || is_page() && !is_front_page()) {
        if (!in_array(basename(get_permalink()), $classes)) {
            $classes[] = basename(get_permalink());
        }
    }

    /** Add class if sidebar is active */
    if (display_sidebar()) {
        $classes[] = 'sidebar-primary';
    }

    /** Clean up class names for custom templates */
    $classes = array_map(function ($class) {
        return preg_replace(['/-blade(-php)?$/', '/^page-template-views/'], '', $class);
    }, $classes);

    return array_filter($classes);
});

/**
 * Add -data body classes for WooCommerce pages so SoberWP controllers can bind.
 * Priority 20 ensures this runs after the Loader's addBodyDataClasses (priority 10),
 * so these classes appear after app-data in the list and the App controller processes first.
 */
add_filter('body_class', function (array $classes) {
    if (function_exists('is_cart') && is_cart()) {
        $classes[] = 'woocommerce-cart-data';
        $classes[] = 'cart';
    }
    return $classes;
}, 20);

/**
 * Earliest pickup date (Y-m-d) for cart calendar — matches WoocommerceCart conflict logic.
 */
function bonton_cart_earliest_pickup_date_ymd() {
    if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
        return '';
    }

    $controller = new \App\Controllers\WoocommerceCart();

    return $controller->earliestPickupDateJs() ?: '';
}

/**
 * Lead-time hours (33 or 57) for cart calendar JS fallback.
 */
function bonton_cart_lead_time_hours() {
    if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
        return 33;
    }

    $controller = new \App\Controllers\WoocommerceCart();

    return $controller->cartLeadTimeHours();
}

/**
 * Product needs long fermentation (57h lead time). Shared by WoocommerceCart and the lead-time cookie.
 */
function bonton_product_is_long_fermentation($product_id): bool {
    return has_term(['long-fermentation'], 'product_tag', $product_id);
}

/**
 * Product requires two days notice (57h lead time). Shared by WoocommerceCart and the lead-time cookie.
 */
function bonton_product_requires_two_days_notice($product_id): bool {
    return (bool) get_field('requires_two_days_notice', $product_id);
}

/**
 * Lightweight lead-time check (33 or 57). Same item filtering and per-product rules as
 * WoocommerceCart::cartItemsData() / cartLeadTimeHours(), without the rest of that work.
 */
function bonton_cart_lead_time_hours_fast(): int {
    if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
        return 33;
    }

    foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
        $_product = apply_filters('woocommerce_cart_item_product', $cart_item['data'], $cart_item, $cart_item_key);
        $product_id = apply_filters('woocommerce_cart_item_product_id', $cart_item['product_id'], $cart_item, $cart_item_key);

        if (!$_product || !$_product->exists() || $cart_item['quantity'] <= 0 || !apply_filters('woocommerce_cart_item_visible', true, $cart_item, $cart_item_key)) {
            continue;
        }

        if (bonton_product_is_long_fermentation($product_id) || bonton_product_requires_two_days_notice($product_id)) {
            return 57;
        }
    }

    return 33;
}

/**
 * Cart cookie for the header UI: "<lead hours>|<cart signature>", e.g. "57|3f9c0a1b2c3d4e5f".
 *
 * - Lead hours (33 / 57) let the date picker open instantly without asking the server.
 * - The signature identifies the cart's contents (items + quantities), so JS can tell
 *   whether per-tab caches (bulk-discount dots) still describe the current cart.
 *   WooCommerce's own woocommerce_cart_hash can't be used for that: it includes the cart
 *   total, which differs between an add-to-cart request and a page load for the same cart.
 *
 * Set whenever WooCommerce sets its cart cookies, and re-synced at the end of the
 * background add and the header/calendar endpoints. Cleared when the cart empties.
 * Display hint only: the cart conflict check and the cart-page date POST still enforce
 * lead time server-side.
 */
const BONTON_LEAD_TIME_COOKIE = 'bonton_lead_hours';

function bonton_cart_signature(): string {
    $parts = [];
    foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
        $parts[] = $cart_item_key . ':' . (float) $cart_item['quantity'];
    }
    sort($parts);
    return substr(md5(implode('|', $parts)), 0, 16);
}

function bonton_sync_lead_time_cookie() {
    if (headers_sent() || !function_exists('WC') || !WC()->cart || !did_action('wp_loaded')) {
        return;
    }

    if (WC()->cart->is_empty()) {
        if (isset($_COOKIE[BONTON_LEAD_TIME_COOKIE])) {
            wc_setcookie(BONTON_LEAD_TIME_COOKIE, '', time() - HOUR_IN_SECONDS);
            unset($_COOKIE[BONTON_LEAD_TIME_COOKIE]);
        }
        return;
    }

    $signature = bonton_cart_signature();
    $current = isset($_COOKIE[BONTON_LEAD_TIME_COOKIE]) ? (string) wp_unslash($_COOKIE[BONTON_LEAD_TIME_COOKIE]) : '';
    $parts = explode('|', $current, 2);
    if (count($parts) === 2 && $parts[1] === $signature) {
        return; // Already describes this exact cart.
    }

    $value = bonton_cart_lead_time_hours_fast() . '|' . $signature;
    wc_setcookie(BONTON_LEAD_TIME_COOKIE, $value);
    $_COOKIE[BONTON_LEAD_TIME_COOKIE] = $value;
}

add_action('woocommerce_set_cart_cookies', function ($set) {
    bonton_sync_lead_time_cookie();
    bonton_sync_header_cookie();
});

/**
 * Header state cookie (bonton_hdr): mirrors what bonton_header_ui_state returns, so pages
 * render the utility banner (date, cart count, bulk-discount dots) without a request.
 *
 * Format: "2|<pickup Y-m-d>|<count>|<bulk enabled 0/1>|<units>|<tier>|<units to next>|<cart signature>|<bulk unavailable reason>"
 * (reason: 'blackout' or ''). Older "1|…" cookies are ignored and re-created on the next hydrate.
 *
 * Re-set wherever that state changes: WooCommerce cart cookie updates (adds, page loads,
 * cart emptied), pickup date saves, and the header endpoint itself (which also creates it
 * for brand-new visitors, so they make that request once, not on every page). Cleared on
 * login/logout, when the session changes. Expires with WooCommerce's 48h session window
 * so it never outlives the session it mirrors.
 */
const BONTON_HEADER_COOKIE = 'bonton_hdr';

function bonton_sync_header_cookie(bool $force = false) {
    if (headers_sent() || !function_exists('WC') || !WC()->session || !did_action('wp_loaded')) {
        return;
    }

    $has_items = WC()->cart && !WC()->cart->is_empty();
    $signature = $has_items ? bonton_cart_signature() : '';
    $ymd = (string) WC()->session->get('pickup_date_formatted');

    $current = isset($_COOKIE[BONTON_HEADER_COOKIE]) ? explode('|', (string) wp_unslash($_COOKIE[BONTON_HEADER_COOKIE])) : [];
    if (!$force && count($current) === 9 && $current[0] === '2' && $current[1] === $ymd && $current[7] === $signature) {
        return; // Same cart, same date: nothing in the header changed.
    }

    $payload = bonton_header_ui_state_payload();
    $bulk = $payload['bulk_discount_progress'];
    $value = implode('|', [
        '2',
        $payload['date_ymd'],
        (int) $payload['count'],
        !empty($bulk['enabled']) ? 1 : 0,
        round((float) ($bulk['total_units'] ?? 0), 2),
        (int) ($bulk['current_tier'] ?? 0),
        round((float) ($bulk['units_to_next'] ?? 0), 2),
        $signature,
        ($bulk['unavailable_reason'] ?? '') === 'blackout' ? 'blackout' : '',
    ]);

    wc_setcookie(BONTON_HEADER_COOKIE, $value, time() + 2 * DAY_IN_SECONDS);
    $_COOKIE[BONTON_HEADER_COOKIE] = $value;
}

function bonton_clear_header_cookie() {
    if (isset($_COOKIE[BONTON_HEADER_COOKIE]) && !headers_sent()) {
        wc_setcookie(BONTON_HEADER_COOKIE, '', time() - HOUR_IN_SECONDS);
        unset($_COOKIE[BONTON_HEADER_COOKIE]);
    }
}

// Session changes hands on login/logout (guest cart merges, user switching): let the
// next page re-hydrate from the server instead of trusting the old mirror.
add_action('wp_login', __NAMESPACE__ . '\\bonton_clear_header_cookie');
add_action('wp_logout', __NAMESPACE__ . '\\bonton_clear_header_cookie');

/**
 * Add "… Continued" to the excerpt
 */
add_filter('excerpt_more', function () {
    return ' &hellip; <a href="' . get_permalink() . '">' . __('Continued', 'sage') . '</a>';
});

/**
 * Template Hierarchy should search for .blade.php files
 */
collect([
    'index', '404', 'archive', 'author', 'category', 'tag', 'taxonomy', 'date', 'home',
    'frontpage', 'page', 'paged', 'search', 'single', 'singular', 'attachment', 'embed'
])->map(function ($type) {
    add_filter("{$type}_template_hierarchy", __NAMESPACE__.'\\filter_templates');
});

/**
 * Render page using Blade
 */
add_filter('template_include', function ($template) {
    collect(['get_header', 'wp_head'])->each(function ($tag) {
        ob_start();
        do_action($tag);
        $output = ob_get_clean();
        remove_all_actions($tag);
        add_action($tag, function () use ($output) {
            echo $output;
        });
    });
    $data = collect(get_body_class())->reduce(function ($data, $class) use ($template) {
        return apply_filters("sage/template/{$class}/data", $data, $template);
    }, []);
    if ($template) {
        echo template($template, $data);
        return get_stylesheet_directory().'/index.php';
    }
    return $template;
}, PHP_INT_MAX);

/**
 * Render comments.blade.php
 */
add_filter('comments_template', function ($comments_template) {
    $comments_template = str_replace(
        [get_stylesheet_directory(), get_template_directory()],
        '',
        $comments_template
    );

    $data = collect(get_body_class())->reduce(function ($data, $class) use ($comments_template) {
        return apply_filters("sage/template/{$class}/data", $data, $comments_template);
    }, []);

    $theme_template = locate_template(["views/{$comments_template}", $comments_template]);

    if ($theme_template) {
        echo template($theme_template, $data);
        return get_stylesheet_directory().'/index.php';
    }

    return $comments_template;
}, 100);

//Settings for displaying sidebar
add_filter('sage/display_sidebar', function ($display) {
    static $display;

    isset($display) || $display = in_array(true, [
      // The sidebar will be displayed if any of the following return true
      is_single(),
      is_404(),
      is_page_template('template-custom.php'),
      is_shop()
    ]);

    return $display;
});

//WC login/out
add_filter( 'wp_nav_menu_items', 'App\add_loginout_link', 10, 2 );
function add_loginout_link( $items, $args ) {
  if (is_user_logged_in() && $args->theme_location == 'footer_navigation') {
    $items .= '<li class="small menu-item logout"><a href="'. wp_logout_url( get_permalink( wc_get_page_id( 'myaccount' ) ) ) .'">Log Out</a></li>';
  }
   elseif (!is_user_logged_in() && $args->theme_location == 'footer_navigation') {
    $items .= '<li class="small menu-item login"><a href="' . get_permalink( wc_get_page_id( 'myaccount' ) ) . '">Log In</a></li>';
  }
   return $items;
}

//remove woocommerce tabs
add_filter( 'woocommerce_product_tabs', function ( $tabs ) {
	unset( $tabs['additional_information'] );
	return $tabs;
}, 11);

//Setup for thumbnails
remove_action( 'woocommerce_before_main_content', 'woocommerce_breadcrumb', 20, 0 );
remove_action( 'woocommerce_before_shop_loop_item', 'woocommerce_template_loop_product_link_open', 10 );    // Strip out the default linking so we can control the quickview
remove_action( 'woocommerce_after_shop_loop_item', 'woocommerce_template_loop_product_link_close', 5 );     // Strip out the default linking so we can control the quickview
remove_action( 'woocommerce_after_shop_loop_item_title', 'woocommerce_template_loop_price', 10 );           // No prices in thumbnail view plz
remove_action( 'woocommerce_after_shop_loop_item', 'woocommerce_template_loop_add_to_cart', 10 );           // We need to add our own button in for the quick view

// Setup for Product Modal Quickview
remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_meta', 40 );              // Get rid of sku and categories on product modal
remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_title', 5 );
add_action( 'woocommerce_before_single_product_summary', 'woocommerce_template_single_title', 30 );
/**
 * Remove related products output
 */
remove_action( 'woocommerce_after_single_product_summary', 'woocommerce_output_related_products', 20 );


/**
 * @snippet       Variable Product Price Range: "From: <del>$$$min_reg_price</del> $$$min_sale_price"
 */
 
add_filter( 'woocommerce_variable_price_html', function( $price, $product ) {
 
// 1. Get min/max regular and sale variation prices
$min_var_reg_price = $product->get_variation_regular_price( 'min', true );
$min_var_sale_price = $product->get_variation_sale_price( 'min', true );
$max_var_reg_price = $product->get_variation_regular_price( 'max', true );
$max_var_sale_price = $product->get_variation_sale_price( 'max', true );
 
// 2. New $price, unless all variations have exact same prices
if ( ! ( $min_var_reg_price == $max_var_reg_price && $min_var_sale_price == $max_var_sale_price ) ) {   
    if ( $min_var_sale_price < $min_var_reg_price ) {
        $price = sprintf( __( 'From: <del>%1$s</del><ins>%2$s</ins>', 'woocommerce' ), wc_price( $min_var_reg_price ), wc_price( $min_var_sale_price ) );
    } else {
        $price = sprintf( __( 'From: %1$s', 'woocommerce' ), wc_price( $min_var_reg_price ) );
    }
}
return $price;
}, 10, 2 );


// settings for product modal photo gallery. show bullets rather than thumbs. show prev and next arrows
add_filter( 'woocommerce_single_product_carousel_options', function( $options ) {
    $options['directionNav'] = true;
    $options['controlNav'] = true;
	return $options;
} );

// Add in our own button to trigger the quick view
add_action('woocommerce_after_shop_loop_item', function() {
    global $product;
    $link = $product->get_permalink();
    $id = $product->get_id();
    echo do_shortcode('<a class="inside-thumb quick-view-button manual" data-product_id="' . esc_attr($id) . '" href="#"><span>Learn more</a></span>');
} );

//Remove Price Range
add_filter( 'woocommerce_variable_price_html', function ( $price, $product ) {

    // Main Price
    $prices = array( $product->get_variation_price( 'min', true ), $product->get_variation_price( 'max', true ) );
    
    if ($prices[0] !== $prices[1]) {
        $price = $prices[0] !== $prices[1] ? sprintf( __( '', 'woocommerce' ), wc_price( $prices[0] ) ) : wc_price( $prices[0] );
    }

    // Sale Price
    $prices = array( $product->get_variation_regular_price( 'min', true ), $product->get_variation_regular_price( 'max', true ) );
    sort( $prices );
    $saleprice = $prices[0] !== $prices[1] ? sprintf( __( '', 'woocommerce' ), wc_price( $prices[0] ) ) : wc_price( $prices[0] );
    if ( $price !== $saleprice ) {
        $price = '<del>' . $saleprice . '</del> <ins>' . $price . '</ins>';
    }
    return $price;
}, 10, 2 );

//Remove parent categories from baking list
add_filter( 'get_the_terms', function ( $terms, $post_id, $taxonomy ){
    // HERE below define your excluded product categories Term IDs in this array
    $category_ids = array( 83,84,94 );

    if( ! is_page('baking') ) // Only single product pages
        return $terms;

    foreach( $terms as $key => $term ){
        if( in_array( $term->term_id, $category_ids ) ){
            unset($terms[$key]); // If term is found we remove it
        }
    }
    return $terms;
}, 20, 3 );

// add data attributes to wp nav item: schedule
add_filter( 'nav_menu_link_attributes', function ( $atts, $item, $args ) {
    //Set the menu ID
    $menu_link = 2309;
    // Conditionally match the ID and add the attribute and value
    if ($item->ID == $menu_link) {
        $atts['data-toggle'] = 'modal';
    }
    //Return the new attribute
    return $atts;
        
}, 10, 3 );


// Cart count in header + mobile util bar.
add_filter( 'woocommerce_add_to_cart_fragments', __NAMESPACE__ . '\\add_to_cart_fragment' );
function add_to_cart_fragment( $fragments ) {
    $count = absint( WC()->cart->get_cart_contents_count() );

    // :not([id]) so this doesn't replace (and strip the id from) the two counters below.
    $fragments['.cart-icon__count:not([id])'] = '<span class="cart-icon__count">' . $count . '</span>';
    $fragments['#header-cart-count'] = '<span class="cart-icon__count" id="header-cart-count">' . $count . '</span>';
    $fragments['#mobile-cart-count'] = '<span class="cart-icon__count" id="mobile-cart-count">' . $count . '</span>';

    // Header state (count + bulk-discount dots + date) rides along with every cart
    // mutation response, whichever plugin/button made it. No element matches this
    // selector, so WooCommerce's fragment swap ignores it; common.js reads data-state.
    $fragments['div.bonton-header-state-fragment'] = '<div class="bonton-header-state-fragment" hidden data-state="'
        . esc_attr(wp_json_encode(bonton_header_ui_state_payload())) . '"></div>';

    return $fragments;
}

add_action( 'wp_ajax_bonton_cart_count', 'App\\bonton_ajax_cart_count' );
add_action( 'wp_ajax_nopriv_bonton_cart_count', 'App\\bonton_ajax_cart_count' );

function bonton_ajax_cart_count() {
    check_ajax_referer( 'bonton_nonce', 'nonce' );
    nocache_headers();
    header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );

    if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
        wp_send_json_success( [ 'count' => 0 ] );
    }

    wp_send_json_success( [
        'count' => absint( WC()->cart->get_cart_contents_count() ),
    ] );
}

// Let's see if we can get these damned sorting options setup right
add_filter( 'woocommerce_catalog_orderby', function( $options ){
	$options['title'] = 'Sort alphabetically';
	return $options;
});

add_filter( 'woocommerce_get_catalog_ordering_args', function ( $args ) {
	// Sort alphabetically
	if ( isset( $_GET['orderby'] ) && 'title' === $_GET['orderby'] ) {
		$args['orderby'] = 'title';
		$args['order'] = 'asc';
	}
	return $args;
});

// custom query for cooler & shelf lists
add_filter( 'woocommerce_product_data_store_cpt_get_products_query', function( $query, $query_vars ) {
	if ( ! empty( $query_vars['cooler'] ) ) {
		$query['meta_query'][] = array(
			'key' => 'cooler',
			'value' => esc_attr( $query_vars['cooler'] ),
		);
	}
	return $query;
}, 10, 2 );

add_filter( 'woocommerce_product_data_store_cpt_get_products_query', function( $query, $query_vars ) {
	if ( ! empty( $query_vars['shelf'] ) ) {
		$query['meta_query'][] = array(
			'key' => 'shelf',
			'value' => esc_attr( $query_vars['shelf'] ),
		);
	}
	return $query;
}, 10, 2 );


// GST: six+ Bakery (83) / Pâtisserie (84) servings → zero-rate (see helpers + documentation/gst-alberta-bakery.md).
add_action('woocommerce_before_calculate_totals', __NAMESPACE__ . '\\bonton_apply_gst_cart_zero_rate', 30, 1);

add_filter('woocommerce_cart_totals_get_fees_from_cart_taxes', __NAMESPACE__ . '\\bonton_zero_bulk_discount_fee_taxes', 10, 3);

// Don't show individual item prices in cart
add_filter( 'woocommerce_cart_item_price', '__return_empty_string' );   

/**
 * Save pickup date and timeslot to WooCommerce order (from session)
 */
add_action('woocommerce_checkout_update_order_meta', 'App\add_pickup_to_order');
function add_pickup_to_order($order_id) {
    $pickup_date = WC()->session->get('pickup_date'); // e.g., "Saturday, August 23, 2025"
    $pickup_date_formatted = WC()->session->get('pickup_date_formatted'); // "Y-m-d" (legacy sessions may hold "d/m/Y")
    $pickup_object = WC()->session->get('pickup_date_object');

    $order = wc_get_order( $order_id );

    $order->update_meta_data( 'pickup_date', $pickup_date );
    $order->update_meta_data( 'pickup_date_formatted', $pickup_date_formatted );
    $order->update_meta_data( 'pickup_date_object', $pickup_object );

    // Normalize to Y-m-d for sorting; accept both current (Y-m-d) and legacy (d/m/Y) session formats.
    $sortable_date = '';
    if ($pickup_date_formatted && preg_match('#^\d{4}-\d{2}-\d{2}$#', $pickup_date_formatted)) {
        $sortable_date = $pickup_date_formatted;
    } elseif ($pickup_date_formatted && preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $pickup_date_formatted, $m)) {
        $sortable_date = "{$m[3]}-{$m[2]}-{$m[1]}"; // Y-m-d
    }
    $order->update_meta_data( 'pickup_date_sort', $sortable_date );

    $order->save();
}

/*
 * ADD PICKUP DETAILS TO EMAILS - Updated for HPOS
 * @param $order_obj Order Object
 * @param $sent_to_admin If this email is for administrator or for a customer
 * @param $plain_text HTML or Plain text (can be configured in WooCommerce > Settings > Emails)
 */

add_action( 'woocommerce_email_order_meta', 'App\bonton_add_email_order_meta', 10, 3 );
function bonton_add_email_order_meta( $order_obj, $sent_to_admin, $plain_text ){

	$date = $order_obj->get_meta( 'pickup_date', true );
 
	// ok, we will add the separate version for plaintext emails
	if ( $plain_text === false ) {

        echo '<h2>Important: Pickup Details</h2>
		<ul>
		<li><strong>Pickup Date:</strong> ' . esc_html( $date ) . '</li>
		</ul>';
 
	} else {
 
		echo "Important: Pickup Details\n
		Pickup Date: $date";
	}
}


/**
 * Parse a pickup date string from cart form (d/m/Y) or session hidden field (Y-m-d).
 */
function bonton_parse_pickup_date_string($raw) {
    $raw = trim(sanitize_text_field((string) $raw));
    if ($raw === '') {
        return null;
    }
    $date_obj = \DateTime::createFromFormat('!d/m/Y', $raw);
    if (!$date_obj) {
        $date_obj = \DateTime::createFromFormat('!Y-m-d', $raw);
    }
    return $date_obj ?: null;
}

/**
 * Write pickup date fields to the WooCommerce session.
 */
function bonton_persist_pickup_date_to_session(\DateTime $date_obj) {
    if (!function_exists('WC') || !WC()->session) {
        return;
    }
    if (!WC()->session->has_session()) {
        WC()->session->set_customer_session_cookie(true);
    }

    $tz = new \DateTimeZone('America/Edmonton');
    $normalized = \DateTime::createFromFormat(
        '!Y-m-d',
        $date_obj->format('Y-m-d'),
        $tz
    );

    if (!$normalized) {
        return;
    }

    $previous_ymd = (string) WC()->session->get('pickup_date_formatted');
    $next_ymd = $normalized->format('Y-m-d');
    $early_close = function_exists(__NAMESPACE__ . '\\bonton_pickup_early_close_dates')
        ? bonton_pickup_early_close_dates()
        : [];
    $crossed_early_close = in_array($previous_ymd, $early_close, true) !== in_array($next_ymd, $early_close, true);

    WC()->session->set('pickup_date', $normalized->format('l, F j, Y'));
    WC()->session->set('pickup_date_formatted', $next_ymd);
    WC()->session->set('pickup_date_object', $normalized);

    if ($crossed_early_close) {
        WC()->session->__unset('timeslot_pickup');
        WC()->session->__unset('timeslot_pickup_label');
    }

    WC()->session->save_data();

    bonton_sync_header_cookie();
}

/**
 * Timezone used for order cutoff and pickup-date business rules.
 */
function bonton_order_cutoff_timezone(): \DateTimeZone {
    return new \DateTimeZone('America/Edmonton');
}

/**
 * Whether the current time is at or after the daily order cutoff (3:00 PM Edmonton, inclusive).
 */
function bonton_is_past_order_cutoff(): bool {
    $tz = bonton_order_cutoff_timezone();
    $now = new \DateTime('now', $tz);
    $cutoff = \DateTime::createFromFormat(
        'Y-m-d H:i',
        $now->format('Y-m-d') . ' ' . \App\Controllers\WoocommerceCart::CUTOFF_HOUR,
        $tz
    );

    if (!$cutoff) {
        return false;
    }

    return $now >= $cutoff;
}

// Cart on-page calendar: POST-redirect-GET so reload() / replace() never replays a stale date POST.
add_action('template_redirect', function () {
    if (!function_exists('is_cart') || !is_cart() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return;
    }
    if (empty($_POST['bonton_set_pickup_date']) || empty($_POST['date'])) {
        return;
    }
    $date_obj = bonton_parse_pickup_date_string(wp_unslash($_POST['date']));
    if (!$date_obj) {
        return;
    }

    $earliest = bonton_cart_earliest_pickup_date_ymd();
    if ($earliest && $date_obj->format('Y-m-d') < $earliest) {
        wc_add_notice(
            __('That pickup date is not available for the items in your cart. Please choose a later date.', 'woocommerce'),
            'error'
        );
        wp_safe_redirect(wc_get_cart_url());
        exit;
    }

    bonton_persist_pickup_date_to_session($date_obj);
    wp_safe_redirect(wc_get_cart_url());
    exit;
}, 5);

// AJAX: Cart calendar state after line-item add/remove (lead time, earliest day, restrictions)
add_action('wp_ajax_bonton_cart_pickup_calendar_state', 'App\bonton_ajax_cart_pickup_calendar_state');
add_action('wp_ajax_nopriv_bonton_cart_pickup_calendar_state', 'App\bonton_ajax_cart_pickup_calendar_state');

function bonton_ajax_cart_pickup_calendar_state() {
    check_ajax_referer('bonton_nonce', 'nonce');
    // Explicit no-store so edge CDNs (Sucuri) never cache session-specific calendar state.
    nocache_headers();
    header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');

    // Heal / create the lead-time cookie so later picker opens skip this request.
    bonton_sync_lead_time_cookie();

    // One controller instance: cartItemsData() is memoized per instance, and the
    // bonton_cart_* helpers each build their own (3x the per-item ACF work).
    $controller = new \App\Controllers\WoocommerceCart();
    $controller->cartItemsData();
    $cart_empty = !function_exists('WC') || !WC()->cart || WC()->cart->is_empty();

    wp_send_json_success([
        'lead_time_hours'         => $cart_empty ? 33 : $controller->cartLeadTimeHours(),
        'earliest_pickup_date'    => $cart_empty ? '' : ($controller->earliestPickupDateJs() ?: ''),
        'session_pickup_date'     => $controller->sessionPickupDateJs() ?: '',
        'pickup_restriction'      => $controller->restrictedStartDateJs() ?: '',
        'pickup_restriction_end'  => $controller->restrictedEndDateJs() ?: '',
        'long_fermentation_in_cart' => $controller->longFermentationInCart(),
        'two_days_notice_in_cart'   => $controller->twoDaysNoticeInCart(),
        'available_dates'         => $controller->allAvailableDates(),
        'vacation_dates'          => $controller->pickupVacationDates(),
        'bulk_discount_progress'  => \App\Helpers\BulkPricing::get_progress(),
    ]);
}

/**
 * Fast sitewide header hydration (date + cart count + bulk progress).
 * Avoids cartItemsData() / available-dates work — use bonton_cart_pickup_calendar_state
 * when opening the datepicker or after cart mutations.
 */
add_action('wp_ajax_bonton_header_ui_state', 'App\\bonton_ajax_header_ui_state');
add_action('wp_ajax_nopriv_bonton_header_ui_state', 'App\\bonton_ajax_header_ui_state');
// Legacy alias (date-only clients).
add_action('wp_ajax_bonton_get_pickup_date', 'App\\bonton_ajax_header_ui_state');
add_action('wp_ajax_nopriv_bonton_get_pickup_date', 'App\\bonton_ajax_header_ui_state');

/**
 * Header state payload (date + cart count + bulk progress). Shared by the hydrate
 * endpoint and the background add-to-cart response.
 */
function bonton_header_ui_state_payload(): array {
    $short = '';
    $ymd = '';
    if (function_exists('WC') && WC()->session) {
        $ymd = (string) WC()->session->get('pickup_date_formatted');
        if ($ymd) {
            $date_obj = \DateTime::createFromFormat('Y-m-d', $ymd);
            if ($date_obj) {
                $short = $date_obj->format('D, M j');
            }
        }
    }

    $count = 0;
    // Empty cart: still report a blackout date so the banner can say why bulk is off.
    $bulk = ['enabled' => false, 'unavailable_reason' => \App\Helpers\BulkPricing::unavailable_reason()];
    // Skip cart/ACF work for date-only sessions (session cookie, empty cart).
    if (!empty($_COOKIE['woocommerce_items_in_cart']) && function_exists('WC') && WC()->cart) {
        $count = absint(WC()->cart->get_cart_contents_count());
        $bulk = \App\Helpers\BulkPricing::get_progress();
    }

    return [
        'date_display'           => $short,
        'date_ymd'               => $ymd ?: '',
        'count'                  => $count,
        'bulk_discount_progress' => $bulk,
    ];
}

function bonton_ajax_header_ui_state() {
    check_ajax_referer('bonton_nonce', 'nonce');
    bonton_sync_lead_time_cookie();
    // Force: this is the "cookie missing" path, so always (re)create it.
    bonton_sync_header_cookie(true);
    nocache_headers();
    header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');

    wp_send_json_success(bonton_header_ui_state_payload());
}

/**
 * Background add-to-cart for quick view + single product forms (common.js).
 *
 * The browser posts the product form exactly as a normal submit would, plus
 * bonton_ajax_add=1, so WooCommerce's own WC_Form_Handler::add_to_cart_action
 * (wp_loaded:20) does the add and every add-on / bundle / composite / min-max
 * validation still runs. Around it we isolate notices (:19) and then (:21) answer
 * with JSON instead of rendering the whole page. If a plugin redirects after add,
 * that redirect wins and the browser follows it.
 */
function bonton_is_ajax_add_request(): bool {
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
        && !empty($_POST['bonton_ajax_add'])
        && !empty($_REQUEST['add-to-cart']);
}

add_action('wp_loaded', function () {
    if (!bonton_is_ajax_add_request() || !function_exists('WC') || !WC()->session) {
        return;
    }
    // Park notices from earlier requests so only this add's notices are reported.
    $GLOBALS['bonton_ajax_add_prior_notices'] = wc_get_notices();
    wc_clear_notices();
}, 19);

add_action('wp_loaded', function () {
    if (!bonton_is_ajax_add_request() || !function_exists('WC') || !WC()->cart || !WC()->session) {
        return;
    }

    $notices = wc_get_notices();
    wc_clear_notices();
    if (!empty($GLOBALS['bonton_ajax_add_prior_notices'])) {
        wc_set_notices($GLOBALS['bonton_ajax_add_prior_notices']);
    }

    $text = function ($list) {
        return array_values(array_map(function ($notice) {
            return wp_kses_post(is_array($notice) ? ($notice['notice'] ?? '') : (string) $notice);
        }, (array) $list));
    };
    $errors = $text($notices['error'] ?? []);

    bonton_sync_lead_time_cookie();
    bonton_sync_header_cookie();

    nocache_headers();
    header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');

    wp_send_json([
        'success'   => empty($errors),
        'errors'    => $errors,
        'messages'  => $text($notices['success'] ?? []),
        'fragments' => add_to_cart_fragment([]),
        'cart_hash' => WC()->cart->get_cart_hash(),
    ]);
}, 21);

// AJAX: Save pickup date to WC session (used by the global utility banner date picker)
add_action('wp_ajax_save_pickup_date', 'App\ajax_save_pickup_date');
add_action('wp_ajax_nopriv_save_pickup_date', 'App\ajax_save_pickup_date');

function ajax_save_pickup_date() {
    check_ajax_referer('bonton_nonce', 'nonce');
    nocache_headers();
    header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');

    $date_raw = isset($_POST['date']) ? wp_unslash($_POST['date']) : '';
    $date_obj = bonton_parse_pickup_date_string($date_raw);

    if (!$date_obj) {
        wp_send_json_error(['message' => 'Invalid date format']);
    }

    bonton_persist_pickup_date_to_session($date_obj);

    $pickup_ymd = $date_obj->format('Y-m-d');
    $delivery_note = bonton_delivery_note_for_pickup_date($pickup_ymd);
    $bulk_note = bonton_bulk_discount_note_for_pickup_date($pickup_ymd);

    wp_send_json_success([
        'date_display'          => $date_obj->format('D, M j'),
        'date_full'             => $date_obj->format('l, F j, Y'),
        'delivery_toast'        => $delivery_note['toast'],
        'delivery_note_variant' => $delivery_note['variant'],
        'bulk_toast'            => $bulk_note['toast'],
        // Bulk progress depends on the date (blackout dates switch it off).
        'bulk_discount_progress' => bonton_header_ui_state_payload()['bulk_discount_progress'],
    ]);
}

// BULK PRICING FOR BAKED YEASTED ITEMS
// Calculation logic lives in App\Helpers\BulkPricing.
// Discount applied as a negative WooCommerce fee (not via set_price).

function get_my_bulk_terms(){
    return \App\Helpers\BulkPricing::get_bulk_terms();
}

// Apply bulk discount as a WooCommerce fee so it appears as a real line item
// in the cart totals (subtotal stays at original prices, fee reduces the total).
add_action('woocommerce_cart_calculate_fees', 'App\apply_bulk_discount_fee');
function apply_bulk_discount_fee($cart) {
    if (is_admin() && !defined('DOING_AJAX')) {
        return;
    }

    $progress = \App\Helpers\BulkPricing::get_progress();

    if (!$progress['enabled'] || $progress['current_tier'] === 0 || $progress['savings'] <= 0) {
        return;
    }

    $label = 'Bulk discount (' . $progress['current_tier'] . '% off)';
    // Third argument false: not a taxable fee; filter below also blocks WC proportional tax spread.
    $cart->add_fee($label, -$progress['savings'], false);
}

/**
 * Handle a custom 'customvar' query var to get orders with the 'customvar' meta. This is used in the inventory list pages to filter the orders query
 * @param array $query - Args for WP_Query.
 * @param array $query_vars - Query vars from WC_Order_Query.
 * @return array modified $query
 */
function handle_custom_query_var( $query, $query_vars ) {
	if ( ! empty( $query_vars['pickup_date'] ) ) {
		$query['meta_query'][] = array(
			'key' => 'pickup_date',
			'value' => esc_attr( $query_vars['pickup_date'] ),
		);
	}

	return $query;
}
add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', 'App\handle_custom_query_var', 10, 2 );


function write_my_log( $log ) {
    if ( true === WP_DEBUG && true === WP_DEBUG_LOG) {
        error_log( is_array( $log ) || is_object( $log ) ? print_r( $log, true ) : $log );
    }
}

// Coupons are applied on the cart page; hide WooCommerce's default checkout coupon banner.
remove_action('woocommerce_before_checkout_form', 'woocommerce_checkout_coupon_form', 10);

// Validate session pickup date on place order
add_action('woocommerce_after_checkout_validation', 'App\after_checkout_validation');

function after_checkout_validation( $posted ) {
    date_default_timezone_set('America/Edmonton');
    $today = date('Ymd');
    $tomorrow = date("Ymd", strtotime('tomorrow'));
    $pickup_date = WC()->session->get('pickup_date');
    $pickup_date_formatted = date("Ymd", strtotime($pickup_date));

    $giftcertificate_in_cart = false;
    $giftcertificate_only_item_in_cart = false;
    $needs_extra_lead_time = false;
    $cart_count = 0;
    $gc_cart_count = 0;

    foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
        $cart_count++;
        $product_id = apply_filters( 'woocommerce_cart_item_product_id', $cart_item['product_id'], $cart_item, $cart_item_key );

        if ( $product_id == 5317 ) {
            $giftcertificate_in_cart = true;
            $gc_cart_count++;
        }

        if (has_term(['long-fermentation'], 'product_tag', $product_id) || get_field('requires_two_days_notice', $product_id)) {
            $needs_extra_lead_time = true;
        }
    }

    $cart_count = $cart_count - $gc_cart_count;

    if ( $giftcertificate_in_cart && $cart_count < 1) {
        $giftcertificate_only_item_in_cart = true;
        WC()->session->set('giftcertificate_only_item_in_cart', $giftcertificate_only_item_in_cart);
        return;
    }

    $post3pm = bonton_is_past_order_cutoff();

    if ($pickup_date_formatted == "" || empty($pickup_date_formatted)) {
        wc_add_notice( __( 'Pickup date missing. Return to the cart and choose a pickup date.', 'woocommerce' ), 'error' );
    }

    if ($pickup_date_formatted == $today || ($post3pm && $pickup_date_formatted <= $tomorrow)) {
        wc_add_notice( __( 'Pickup date is no longer valid. Return to the cart and choose a new date.', 'woocommerce' ), 'error' );
    }

    if ($needs_extra_lead_time) {
        $session_ymd = WC()->session->get('pickup_date_formatted');
        if ($session_ymd && preg_match('#^\d{2}/\d{2}/\d{4}$#', $session_ymd)) {
            $legacy = \DateTime::createFromFormat('!d/m/Y', $session_ymd);
            $session_ymd = $legacy ? $legacy->format('Y-m-d') : $session_ymd;
        }
        if ($session_ymd) {
            $now_tz = new \DateTime('now', new \DateTimeZone('America/Edmonton'));
            $min_pickup = clone $now_tz;
            $min_pickup->modify('+57 hours');
            $min_ymd = $min_pickup->format('Y-m-d');
            if ($session_ymd < $min_ymd) {
                wc_add_notice( __( 'Your cart has items that need 2 days notice. Return to the cart and choose a later pickup date.', 'woocommerce' ), 'error' );
            }
        }
    }

    $session_ymd = WC()->session->get('pickup_date_formatted');
    if ($session_ymd && preg_match('#^\d{2}/\d{2}/\d{4}$#', $session_ymd)) {
        $legacy = \DateTime::createFromFormat('!d/m/Y', $session_ymd);
        $session_ymd = $legacy ? $legacy->format('Y-m-d') : $session_ymd;
    }

    if ($session_ymd) {
        foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
            $product_id = (int) apply_filters('woocommerce_cart_item_product_id', $cart_item['product_id'], $cart_item, $cart_item_key);
            $variation_id = (int) ($cart_item['variation_id'] ?? 0);

            if (function_exists('wc_pb_is_bundled_cart_item') && wc_pb_is_bundled_cart_item($cart_item)) {
                continue;
            }

            if (\App\Helpers\LimitedMenu::blocksProduct($product_id, $session_ymd)) {
                wc_add_notice(__('Some items are not on the limited menu for your pickup date. Return to the cart to update your order.', 'woocommerce'), 'error');
                break;
            }

            if (in_array($session_ymd, \App\Helpers\SoldOutDates::forCartItem($product_id, $variation_id), true)) {
                wc_add_notice(__('Some items are not available on your pickup date. Return to the cart to update your order.', 'woocommerce'), 'error');
                break;
            }
        }
    }
}

add_action('woocommerce_before_add_to_cart_button', 'App\simple_product_purchase_bar_price', 5);
add_action('woocommerce_before_add_to_cart_form', 'App\sixth_item_free_language');

function simple_product_purchase_bar_price() {
    global $product;

    if (!$product || !$product->is_type('simple')) {
        return;
    }

    echo '<div class="simple-purchase-bar-price d-md-none">';
    woocommerce_template_single_price();
    echo '</div>';
}

function sixth_item_free_language() {
    global $product;
    $product_id = get_the_ID();

    if ( has_term( array('6th-item-free'), 'product_tag', $product_id ) ){
        $sixth_item_free = "<span class=\"bulk-discount\">Sixth item is free when you buy 1/2 dozen!</span>";
        echo $sixth_item_free;
    }
}

// ----------  ADDITIONAL FEES

// Add fee to cart if delivery contains cooler items
// add_action('woocommerce_cart_calculate_fees', 'App\delivery_fee');

// function delivery_fee() {
// 	if (is_admin() && !defined('DOING_AJAX')) {
// 		return;
// 	}

//     $cooler_item_in_cart = false;
 
//     foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
//         $product_id = apply_filters( 'woocommerce_cart_item_product_id', $cart_item['product_id'], $cart_item, $cart_item_key );

//         $terms = get_the_terms( $product_id, 'product_cat' );

//         foreach($terms as $term) {
            
//             $product_cat_id = $term->term_id;									
//             $product_cat_meta = get_term_meta($product_cat_id, 'list_type', true);
                                                
//             if (str_contains($product_cat_meta, 'cooler')) {
//                 $cooler_item_in_cart = true;
//             }
//         }
//     }

// 	$chosen_shipping_method = WC()->session->get('chosen_shipping_methods'); 

// 	if (strpos($chosen_shipping_method[0], 'flat_rate') !== false && $cooler_item_in_cart == true) {
// 		WC()->cart->add_fee(__('Fee for Delivering Cold Item', 'txtdomain'), 2, true);
// 	}
// }

// Add bag fee to cart if is delivery
add_action('woocommerce_cart_calculate_fees', 'App\delivery_bag_fee');

function delivery_bag_fee() {
	if (is_admin() && !defined('DOING_AJAX')) {
		return;
	}

	$chosen_shipping_method = WC()->session->get('chosen_shipping_methods'); 

	if (strpos($chosen_shipping_method[0], 'flat_rate') !== false) {
		WC()->cart->add_fee(__('Delivery Bag Fee', 'txtdomain'), 0.5, true);
	}
}

// change delivery fee for custom wholesale account
add_action('woocommerce_cart_calculate_fees', 'App\delivery_fee');

function delivery_fee() {
	if (is_admin() && !defined('DOING_AJAX')) {
		return;
	}

    if (in_array( 'wcwp_wholesale', (array) wp_get_current_user()->roles)) { 
        $is_wholesale_user = true;
    }
    else {
        $is_wholesale_user = false;
    }

    $userid = get_current_user_id();
    $userid_var = 'user_'.$userid;
    $wholesale_user_delivery_discount = get_field('wholesale_user_delivery_discount', $userid_var);

	$chosen_shipping_method = WC()->session->get('chosen_shipping_methods'); 

	if (strpos($chosen_shipping_method[0], 'alg_wc_shipping') !== false) {
		WC()->cart->add_fee(__('Custom Delivery Discount', 'txtdomain'), -$wholesale_user_delivery_discount, true);
	}
}

add_filter( 'body_class', function ( $classes ) {

    if( is_user_logged_in() ) {  
        $user = wp_get_current_user(); // getting & setting the current user 
        $roles = ( array ) $user->roles; // obtaining the role         
    }
    else {
        $user = array();
        $roles = array();
    }

    if (in_array("wcwp_wholesale", $roles)) {
        $classes[] = 'wholesale-user';
    }
    return $classes;
});

// Allow wholesale user to have credit account.
add_filter( 'woocommerce_available_payment_gateways', function( $available_gateways ) {
    
    $userid = get_current_user_id();
    $userid_var = 'user_'.$userid;
    $wholesale_user_has_credit = get_field('allow_customer_to_order_on_credit', $userid_var);

    if ( is_checkout() && ! is_wc_endpoint_url() || is_wc_endpoint_url( 'order-pay' ) ) {
    
        foreach ( $available_gateways as $payment_id => $available_gateway ) {
            if ( ! $wholesale_user_has_credit ) {
                unset($available_gateways['cod']);
                // var_dump($available_gateways[$payment_id]);
            }
        }
        return $available_gateways;
    }
} );

// When a wholesale order is made, switch order status to Wholesale Processing
add_filter( 'woocommerce_cod_process_payment_order_status', function( $order_status, $order ) {
    return 'ws-processing';
}, 10, 2 );

add_filter( 'woocommerce_ajax_variation_threshold', function( $threshold ) { 
    return 0;
} );

//add a custom dashboard widget for admins: display orders with missing pickup dates
add_action('wp_dashboard_setup', 'App\my_custom_dashboard_widget');
  
function my_custom_dashboard_widget() {
    global $wp_meta_boxes;
    wp_add_dashboard_widget('App\custom_help_widget', 'Orders with Missing Pickup Dates', 'App\custom_dashboard_help');
}
 
function custom_dashboard_help() {

    // Optimized: Only fetch orders with missing or empty pickup_date
    $orders = wc_get_orders( array(
        'limit' => -1,
        'status' => array('wc-processing'),
        'meta_query' => array(
            'relation' => 'OR',
            array(
                'key' => 'pickup_date',
                'compare' => 'NOT EXISTS',
            ),
            array(
                'key' => 'pickup_date',
                'value' => '',
                'compare' => '=',
            ),
        ),
    ) );

    echo '<table id="lists" class="display" style="width: 100%;">
        <thead>
          <tr>
            <th style="text-align: left;">Name</th>
            <th style="text-align: left;">Order #</th>
            <th style="text-align: left;">Phone</th>  
          </tr>
        </thead>
        <tbody>';
            foreach ($orders as $details ) {
            
                $phone = $details->get_billing_phone();
                $order_id = $details->get_id();
                $email = $details->get_billing_email();
                $first_name = $details->get_billing_first_name();
                $last_name = $details->get_billing_last_name();
                $status = $details->get_status();
                $customer_note = $details->get_customer_note();
                $location = $details->get_meta( 'pickuplocation', true );
                $order_pickup_date = $details->get_meta( 'pickup_date', true );
                $order_number = $details->get_id();


                if( !$order_pickup_date || $order_pickup_date === "") {
                    echo 
                        '<tr>
                            <td class="name">
                                <strong> '. $last_name . ', ' . $first_name . '</strong>
                            </td>
                            <td>' . $order_number . '</td>
                            <td class="phone">' . $phone . '</td> 
                        </tr>';       
                }
            }
        echo '
        </tbody>
      </table>';
}

// add ACF fields to product variations

/* ACF filter for Variations */

/**
 * @snippet       Add Custom Field to Product Variations - WooCommerce
 */
 
// -----------------------------------------
// 1. Add custom field input @ Product Data > Variations > Single Variation
 
add_action( 'woocommerce_variation_options_pricing', function ( $loop, $variation_data, $variation ) {
    $existing_soldout_value = get_post_meta( $variation->ID, 'sold_out', true );
    $available_override = get_post_meta( $variation->ID, 'available_override', true );
    $restrict_online_purchase = get_post_meta( $variation->ID, '_restrict_online_purchase', true );

    echo '<p class="input-group date form-field form-row form-row-full">
            <label for="sold_out[' . $loop . ']">Sold Out / Unavailable Dates</label>
            <input
                type="text" 
                class="datepicker form-control bonton-variation-datepicker"
                id="sold_out[' . $loop . ']"
                name="sold_out[' . $loop . ']"
                value="' . $existing_soldout_value . '"
            >
                <span class="input-group-addon"><i class="glyphicon glyphicon-th"></i></span>
            </p>
            
            <p class="input-group date form-field form-row form-row-full">
            <label for="available_override[' . $loop . ']">Availability Override</label>
            <input
                type="text" 
                class="datepicker form-control bonton-variation-datepicker"
                id="available_override[' . $loop . ']"
                name="available_override[' . $loop . ']"
                value="' . $available_override . '"
            >
                <span class="input-group-addon"><i class="glyphicon glyphicon-th"></i></span>
            </p>
            
            <p class="form-field form-row form-row-full">
                <label for="restrict_online_purchase[' . $loop . ']">
                    <input
                        type="checkbox" 
                        id="restrict_online_purchase[' . $loop . ']"
                        name="restrict_online_purchase[' . $loop . ']"
                        value="yes"
                        ' . checked( $restrict_online_purchase, 'yes', false ) . '
                    >
                    Restrict Online Purchase (requires in-person/phone order)
                </label>
            </p>';

 }, 10, 3 );
 

 
// -----------------------------------------
// 2. Save custom field on product variation save
 
add_action( 'woocommerce_save_product_variation', function ( $variation_id, $i ) {
    $sold_out = $_POST['sold_out'][$i];
    $available_override = $_POST['available_override'][$i];
    $restrict_online_purchase = isset( $_POST['restrict_online_purchase'][$i] ) ? 'yes' : 'no';
        
    if ( isset( $sold_out ) ) update_post_meta( $variation_id, 'sold_out', esc_attr( $sold_out ) );
    if ( isset( $available_override ) ) update_post_meta( $variation_id, 'available_override', esc_attr( $available_override ) );
    update_post_meta( $variation_id, '_restrict_online_purchase', esc_attr( $restrict_online_purchase ) );
    
 }, 10, 2 );

 
// -----------------------------------------
// 3. Store custom field value into variation data
 
add_filter( 'woocommerce_available_variation', function ( $variations ) {
    $variations['sold_out'] = '<div class="woocommerce_custom_field">Sold Out: <span>' . get_post_meta( $variations[ 'variation_id' ], 'sold_out', true ) . '</span></div>';
    $variations['available_override'] = '<div class="woocommerce_custom_field">Availability Override: <span>' . get_post_meta( $variations[ 'variation_id' ], 'available_override', true ) . '</span></div>';
    $variations['restrict_online_purchase'] = get_post_meta( $variations[ 'variation_id' ], '_restrict_online_purchase', true );

    return $variations;
 } );

// -----------------------------------------
// 4. Add restriction checkbox for simple products

add_action('woocommerce_product_options_general_product_data', 'App\add_simple_product_restriction_field');

function add_simple_product_restriction_field() {
    global $product_object;
    
    // Only show for simple products
    if ($product_object && $product_object->is_type('simple')) {
        echo '<div class="options_group show_if_simple">';
        woocommerce_wp_text_input(array(
            'id' => 'sold_out',
            'label' => __('Sold Out / Unavailable Dates', 'woocommerce'),
            'description' => __('Pickup dates this product cannot be ordered for. Same calendar as variations; does not change WooCommerce stock.', 'woocommerce'),
            'desc_tip' => true,
            'class' => 'bonton-soldout-datepicker',
        ));
        woocommerce_wp_checkbox(array(
            'id' => '_restrict_online_purchase_simple',
            'label' => __('Restrict Online Purchase', 'woocommerce'),
            'description' => __('Check this to prevent customers from purchasing this product online (requires in-person/phone order)', 'woocommerce'),
            'desc_tip' => true,
        ));
        echo '</div>';
    }
}

// Save the simple product restriction field
add_action('woocommerce_admin_process_product_object', 'App\save_simple_product_restriction_field');

function save_simple_product_restriction_field($product) {
    if ($product->is_type('simple')) {
        $restrict_online = isset($_POST['_restrict_online_purchase_simple']) ? 'yes' : 'no';
        $product->update_meta_data('_restrict_online_purchase_simple', $restrict_online);

        $sold_out = isset($_POST['sold_out']) ? sanitize_text_field(wp_unslash($_POST['sold_out'])) : '';
        $product->update_meta_data('sold_out', $sold_out);
    }
}

// -----------------------------------------
// 4b. Sold-out dates on product categories (bulk off for a pickup date)

add_action('product_cat_add_form_fields', 'App\bonton_taxonomy_sold_out_add_field');
add_action('product_tag_add_form_fields', 'App\bonton_taxonomy_sold_out_add_field');
add_action('product_cat_edit_form_fields', 'App\bonton_taxonomy_sold_out_edit_field', 10, 1);
add_action('product_tag_edit_form_fields', 'App\bonton_taxonomy_sold_out_edit_field', 10, 1);
add_action('created_product_cat', 'App\bonton_save_taxonomy_sold_out');
add_action('edited_product_cat', 'App\bonton_save_taxonomy_sold_out');
add_action('created_product_tag', 'App\bonton_save_taxonomy_sold_out');
add_action('edited_product_tag', 'App\bonton_save_taxonomy_sold_out');

function bonton_taxonomy_sold_out_description($taxonomy) {
    if ($taxonomy === 'product_tag') {
        return __('Pickup dates when products with this tag cannot be ordered. Same calendar as product sold-out dates; does not change WooCommerce stock.', 'woocommerce');
    }

    return __('Pickup dates when products in this category (and its subcategories) cannot be ordered. Same calendar as product sold-out dates; does not change WooCommerce stock.', 'woocommerce');
}

function bonton_taxonomy_sold_out_add_field($taxonomy) {
    ?>
    <div class="form-field">
        <label for="sold_out"><?php esc_html_e('Sold Out / Unavailable Dates', 'woocommerce'); ?></label>
        <input type="text" name="sold_out" id="sold_out" class="bonton-soldout-datepicker" value="">
        <p><?php echo esc_html(bonton_taxonomy_sold_out_description($taxonomy)); ?></p>
    </div>
    <?php
}

function bonton_taxonomy_sold_out_edit_field($term) {
    $sold_out = get_term_meta($term->term_id, 'sold_out', true);
    $taxonomy = isset($term->taxonomy) ? $term->taxonomy : '';
    ?>
    <tr class="form-field">
        <th scope="row">
            <label for="sold_out"><?php esc_html_e('Sold Out / Unavailable Dates', 'woocommerce'); ?></label>
        </th>
        <td>
            <input type="text" name="sold_out" id="sold_out" class="bonton-soldout-datepicker" value="<?php echo esc_attr($sold_out); ?>">
            <p class="description"><?php echo esc_html(bonton_taxonomy_sold_out_description($taxonomy)); ?></p>
        </td>
    </tr>
    <?php
}

function bonton_save_taxonomy_sold_out($term_id) {
    if (!current_user_can('edit_term', $term_id)) {
        return;
    }
    if (!isset($_POST['sold_out'])) {
        return;
    }

    update_term_meta($term_id, 'sold_out', sanitize_text_field(wp_unslash($_POST['sold_out'])));
}

// -----------------------------------------
// 5. Prevent purchase of restricted products (both variations and simple products)

add_filter('woocommerce_is_purchasable', 'App\prevent_restricted_product_purchase', 10, 2);

function prevent_restricted_product_purchase($purchasable, $product) {
    // Check if this is a variation
    if ($product->is_type('variation')) {
        $restrict_online = get_post_meta($product->get_id(), '_restrict_online_purchase', true);
        if ($restrict_online === 'yes') {
            return false;
        }
    }
    
    // Check if this is a simple product
    if ($product->is_type('simple')) {
        $restrict_online = get_post_meta($product->get_id(), '_restrict_online_purchase_simple', true);
        if ($restrict_online === 'yes') {
            return false;
        }
    }
    
    return $purchasable;
}

// -----------------------------------------
// 6. Add restriction notice for restricted products

add_action('woocommerce_after_variations_table', 'App\display_restricted_product_notice', 10);
add_action('woocommerce_before_add_to_cart_button', 'App\display_restricted_product_notice', 10);

function display_restricted_product_notice() {
    global $product;

    if (!$product) {
        return;
    }

    $hook = current_filter();

    // Variable products: render above price/qty row, not inside the add-to-cart flex group.
    if ($product->is_type('variable') && $hook !== 'woocommerce_after_variations_table') {
        return;
    }

    // Simple products: keep notice beside the add-to-cart button.
    if ($product->is_type('simple') && $hook !== 'woocommerce_before_add_to_cart_button') {
        return;
    }

    if (!$product->is_type('variable') && !$product->is_type('simple')) {
        return;
    }
    
    // Prevent duplicate output using product ID
    static $output_products = array();
    $product_id = $product->get_id();
    
    if (in_array($product_id, $output_products)) {
        return;
    }
    
    $has_restricted = false;
    $is_simple = false;
    
    // Check if this is a simple product with restriction
    if ($product->is_type('simple')) {
        $restrict_online = get_post_meta($product_id, '_restrict_online_purchase_simple', true);
        if ($restrict_online === 'yes') {
            $has_restricted = true;
            $is_simple = true;
        }
    }
    
    // Check if this is a variable product with any restricted variations
    if ($product->is_type('variable')) {
        $variations = $product->get_available_variations();
        
        foreach ($variations as $variation) {
            if (isset($variation['restrict_online_purchase']) && $variation['restrict_online_purchase'] === 'yes') {
                $has_restricted = true;
                break;
            }
        }
    }
    
    // Only output the notice container if there are restricted products/variations
    if ($has_restricted) {
        $output_products[] = $product_id;
        $store_phone = get_field('phone', 'option') ?: '(780) 489-7717'; // Fallback phone number
        
        // For simple products, show the notice immediately (not hidden)
        $display_style = $is_simple ? 'display:block;' : 'display:none;';
        
        echo '<div class="restricted-product-notice restricted-notice-' . esc_attr($product_id) . '" style="' . $display_style . ' background-color: #f9edbe; border: 1px solid #f0c36d; padding: 15px; margin: 15px 0; border-radius: 4px;">
            <p style="margin: 0;"><strong>This item requires special ordering.</strong> Please call us at <a href="tel:' . esc_attr(preg_replace('/[^0-9]/', '', $store_phone)) . '">' . esc_html($store_phone) . '</a> or visit our store to place this order.</p>
        </div>';
    }
}

// -----------------------------------------
// 7. Add JavaScript to handle restriction notice (footer to ensure it loads everywhere)

add_action('wp_footer', 'App\restriction_notice_javascript');

function restriction_notice_javascript() {
    ?>
    <script type="text/javascript">
        (function($) {
            // Function to initialize the restriction notice behavior
            function initRestrictedNotice() {
                var $noticeContainer = $('.restricted-product-notice');
                var $addToCartButton = $('.single_add_to_cart_button');
                
                // Make sure we have the elements
                if ($noticeContainer.length === 0 || $addToCartButton.length === 0) {
                    return;
                }
                
                // Check if this is a simple product with notice already visible
                if ($noticeContainer.is(':visible')) {
                    // This is a restricted simple product - disable the button immediately
                    $addToCartButton.prop('disabled', true).addClass('disabled');
                }
                
                // For variable products: handle variation changes
                $('form.variations_form').off('found_variation.restriction').on('found_variation.restriction', function(event, variation) {
                    if (variation.restrict_online_purchase === 'yes') {
                        $noticeContainer.slideDown();
                        $addToCartButton.prop('disabled', true).addClass('disabled');
                    } else {
                        $noticeContainer.slideUp();
                        $addToCartButton.prop('disabled', false).removeClass('disabled');
                    }
                });
                
                // Hide notice when variation is reset/cleared
                $('form.variations_form').off('reset_data.restriction').on('reset_data.restriction', function() {
                    $noticeContainer.slideUp();
                    $addToCartButton.prop('disabled', false).removeClass('disabled');
                });
            }
            
            // Initialize on page load
            $(document).ready(function() {
                initRestrictedNotice();
            });
            
            // Re-initialize when quick view is opened (for AJAX loaded content)
            $(document).ajaxComplete(function(event, xhr, settings) {
                // Check if this is a quick view AJAX call
                if ($('body').hasClass('quickview-open')) {
                    setTimeout(initRestrictedNotice, 100);
                    setTimeout(initRestrictedNotice, 300);
                    setTimeout(initRestrictedNotice, 600);
                }
            });
        })(jQuery);
    </script>
    <?php
}

// Suppress "doing it wrong" error for plugins 
 add_filter('doing_it_wrong_trigger_error', '__return_false');


 if ( defined( 'WP_CLI' ) && WP_CLI ) {
    require_once __DIR__ . '/wp-cli-backfill.php';
}

add_filter('theme_file_path', function($path, $file) {
    if($file === 'theme.json') {
        return false;
    }
    return $path;
}, 0, 2);

/**
 * LOCAL DEV: Point uploads URLs at production so missing local uploads still render.
 *
 * This does NOT change where files are written on disk; it only changes the URL
 * WordPress generates for attachments (including `srcset`).
 *
 * Configure via env var (recommended):
 * - BONTON_PROD_UPLOADS_BASEURL=https://bonton.ca/app/uploads
 */
add_filter('upload_dir', function (array $uploads) {
    // Only affect front-end requests (keep Media Library / uploads normal in wp-admin).
    if (is_admin()) {
        return $uploads;
    }

    // Run only on local/dev.
    $envType = function_exists('wp_get_environment_type') ? wp_get_environment_type() : '';
    $wpEnv = defined('WP_ENV') ? (string) WP_ENV : '';
    $host = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '';
    $isLocal =
        in_array($envType, ['local', 'development'], true)
        || in_array($wpEnv, ['local', 'development'], true)
        || (bool) preg_match('/\.(test|local|localhost)$/', $host)
        || in_array($host, ['localhost', '127.0.0.1'], true);

    if (!$isLocal) {
        return $uploads;
    }

    $prodBase = getenv('BONTON_PROD_UPLOADS_BASEURL') ?: 'https://bonton.ca/app/uploads';
    $prodBase = rtrim($prodBase, '/');

    // Keep the same subdir structure (e.g., /2026/02) so paths match prod.
    $subdir = isset($uploads['subdir']) ? (string) $uploads['subdir'] : '';
    $uploads['baseurl'] = $prodBase;
    $uploads['url'] = $prodBase . $subdir;

    return $uploads;
});

/**
 * Billing (and Woo's CA state list) must include every province. Delivery is
 * Edmonton-only, so shipping / the cart calculator stay Alberta.
 */
function bonton_alberta_only_states()
{
    return [
        'AB' => __('Alberta', 'woocommerce'),
    ];
}

add_filter('woocommerce_checkout_fields', 'App\\bonton_restrict_shipping_state_to_alberta', 10020);

function bonton_restrict_shipping_state_to_alberta($fields)
{
    if (isset($fields['shipping']['shipping_state'])) {
        $fields['shipping']['shipping_state']['options'] = bonton_alberta_only_states();
        $fields['shipping']['shipping_state']['default'] = 'AB';
    }

    return $fields;
}

add_action('wp_footer', 'App\\bonton_lock_shipping_state_to_alberta_js', 31);

function bonton_lock_shipping_state_to_alberta_js()
{
    if (!function_exists('is_checkout') && !function_exists('is_cart')) {
        return;
    }
    if ((!is_checkout() || is_wc_endpoint_url()) && !is_cart()) {
        return;
    }
    $label = wp_json_encode(__('Alberta', 'woocommerce'));
    ?>
    <script type="text/javascript">
    jQuery(function ($) {
        function lockShippingStateToAlberta() {
            $('#shipping_state, #calc_shipping_state').each(function () {
                var $state = $(this);
                if (!$state.length || !$state.is('select')) {
                    return;
                }
                var html = '<option value="AB">' + <?php echo $label; ?> + '</option>';
                if ($state.html() === html && $state.val() === 'AB') {
                    return;
                }
                $state.html(html);
                if ($state.val() !== 'AB') {
                    $state.val('AB');
                }
            });
        }

        lockShippingStateToAlberta();
        $(document.body).on('country_to_state_changed updated_checkout updated_wc_div', lockShippingStateToAlberta);
    });
    </script>
    <?php
}

/**
 * Default guest/customer location to Canada / Alberta (local Edmonton store).
 */
add_filter( 'woocommerce_customer_default_location', 'App\bonton_default_customer_location' );

function bonton_default_customer_location( $location ) {
    return 'CA:AB';
}

// Checkout field defaults only — do not persist CA/AB on the customer before they enter
// city/postcode; that made the cart show "AB." + "Change address" instead of the calculator CTA.

add_filter( 'woocommerce_default_address_fields', 'App\bonton_optional_address_2_field', 10001 );

/**
 * Apartment / unit line is optional (legacy split-address checkout required both lines).
 */
function bonton_optional_address_2_field( $fields ) {
    if ( ! isset( $fields['address_2'] ) ) {
        return $fields;
    }

    $fields['address_2']['required']    = false;
    $fields['address_2']['placeholder'] = esc_attr__( 'Apartment, suite, unit, etc. (optional)', 'woocommerce' );

    return $fields;
}

add_filter( 'woocommerce_checkout_fields', 'App\bonton_default_checkout_country_state', 10000 );

function bonton_default_checkout_country_state( $fields ) {
    foreach ( array( 'billing', 'shipping' ) as $type ) {
        if ( isset( $fields[ $type ][ "{$type}_country" ] ) ) {
            $fields[ $type ][ "{$type}_country" ]['default'] = 'CA';
        }
        if ( isset( $fields[ $type ][ "{$type}_state" ] ) ) {
            $fields[ $type ][ "{$type}_state" ]['default'] = 'AB';
        }
        if ( isset( $fields[ $type ][ "{$type}_address_2" ] ) ) {
            $fields[ $type ][ "{$type}_address_2" ]['required']    = false;
            $fields[ $type ][ "{$type}_address_2" ]['placeholder'] = esc_attr__( 'Apartment, suite, unit, etc. (optional)', 'woocommerce' );
        }
    }

    return $fields;
}

/**
 * WooCommerce checkout.js updates totals on every address-field keydown (1s debounce)
 * and on change/blur. That replaces the payment fragment, which rebuilds the Moneris
 * iframe and feels like a full page refresh — especially while typing a postal code.
 *
 * Keep updates for fields that can change shipping/tax, but only after the value is
 * committed (change/blur), never while typing.
 */
add_action('wp_footer', 'App\\bonton_checkout_throttle_address_updates_js', 30);

function bonton_checkout_throttle_address_updates_js()
{
    if (!function_exists('is_checkout') || !is_checkout() || is_wc_endpoint_url()) {
        return;
    }
    ?>
    <script type="text/javascript">
    jQuery(function ($) {
        var $form = $('form.checkout');
        if (!$form.length) {
            return;
        }

        // Selectors must match woocommerce/assets/js/frontend/checkout.js exactly.
        $form.off('keydown', '.address-field input.input-text, .update_totals_on_change input.input-text');
        $form.off('change', '.address-field input.input-text, .update_totals_on_change input.input-text');
        $form.off('change', '.address-field select');

        $form.on(
            'change.bontonCheckoutAddress',
            '#billing_country, #billing_state, #billing_city, #billing_postcode, #shipping_country, #shipping_state, #shipping_city, #shipping_postcode',
            function () {
                $(document.body).trigger('update_checkout');
            }
        );

        // Payment fragment is omitted when totals/gateways are unchanged, so
        // WooCommerce will not unblock it. Always clear the overlay.
        $(document.body).on('updated_checkout', function () {
            $('.woocommerce-checkout-payment').unblock();
        });
    });
    </script>
    <?php
}

/**
 * Skip replacing the payment box when the order total and available gateways
 * have not changed. WooCommerce otherwise rebuilds it on every update_checkout,
 * which reloads the Moneris iframe even when the customer is only editing
 * name/email/street.
 */
add_filter('woocommerce_update_order_review_fragments', 'App\\bonton_skip_unchanged_checkout_payment_fragment', 100);

function bonton_skip_unchanged_checkout_payment_fragment($fragments)
{
    if (!function_exists('WC') || !WC()->cart || !WC()->session) {
        return $fragments;
    }

    if (!isset($fragments['.woocommerce-checkout-payment'])) {
        return $fragments;
    }

    $gateways  = WC()->payment_gateways()->get_available_payment_gateways();
    $signature = wp_json_encode([
        'total'    => (string) WC()->cart->get_total('edit'),
        'gateways' => array_keys($gateways),
    ]);

    $previous = WC()->session->get('bonton_checkout_payment_signature');
    if (is_string($previous) && $previous === $signature) {
        unset($fragments['.woocommerce-checkout-payment']);
    }

    WC()->session->set('bonton_checkout_payment_signature', $signature);

    return $fragments;
}

/**
 * Checkout AJAX uses abbreviated address params that can leave shipping_postcode stale.
 * Use the full serialized checkout form so package destination matches the visible fields.
 */
add_filter('woocommerce_cart_shipping_packages', 'App\bonton_checkout_shipping_packages_from_form', 5, 1);

function bonton_checkout_shipping_packages_from_form($packages)
{
    if (!defined('WOOCOMMERCE_CHECKOUT') || !WOOCOMMERCE_CHECKOUT || empty($packages[0])) {
        return $packages;
    }

    $data = bonton_get_checkout_posted_form_data();
    if ($data === []) {
        return $packages;
    }

    $destination = bonton_checkout_destination_from_post($data);
    if (!bonton_has_meaningful_shipping_destination($destination)) {
        return $packages;
    }

    bonton_apply_customer_shipping_destination($destination);
    $packages[0]['destination'] = array_merge($packages[0]['destination'], $destination);

    return $packages;
}

/**
 * When home delivery is selected, re-validate date/cart rules and WooCommerce zone coverage
 * for the actual delivery address (billing or ship-to-different shipping).
 */
add_action('woocommerce_checkout_process', 'App\bonton_validate_checkout_delivery_address', 15);

function bonton_validate_checkout_delivery_address()
{
    if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
        return;
    }

    $chosen = WC()->session->get('chosen_shipping_methods');
    if (empty($chosen[0]) || !bonton_is_delivery_shipping_method($chosen[0])) {
        return;
    }

    if (!bonton_cart_delivery_eligible_by_date_rules()) {
        wc_add_notice(
            __('Home delivery is not available for your cart or pickup date. Please choose pickup or return to the cart.', 'sage'),
            'error'
        );

        return;
    }

    $data        = bonton_get_checkout_posted_form_data();
    $destination = bonton_checkout_destination_from_post($data);

    if (!bonton_has_meaningful_shipping_destination($destination)) {
        wc_add_notice(
            __('Please enter a complete delivery address, including postal code.', 'sage'),
            'error'
        );

        return;
    }

    $postcode = isset($destination['postcode']) ? trim($destination['postcode']) : '';
    $city     = isset($destination['city']) ? trim($destination['city']) : '';
    $state    = isset($destination['state']) ? trim($destination['state']) : '';

    if ($postcode === '' || $city === '' || $state === '') {
        wc_add_notice(
            __('Please enter city, province, and postal code for your delivery address.', 'sage'),
            'error'
        );

        return;
    }

    bonton_apply_customer_shipping_destination($destination);
    WC()->cart->calculate_shipping();

    $packages = WC()->shipping()->get_packages();
    if (!bonton_shipping_rates_include_delivery($packages)) {
        wc_add_notice(
            __('We cannot deliver to that address. Please choose pickup or enter a different delivery address.', 'sage'),
            'error'
        );

        return;
    }

    $rates = $packages[0]['rates'];
    if (!isset($rates[ $chosen[0] ])) {
        wc_add_notice(
            __('The delivery option is not available for that address. Please update your address or choose pickup.', 'sage'),
            'error'
        );
    }
}

/**
 * Remember the shipping method before checkout AJAX recalculates rates.
 */
add_action('woocommerce_checkout_update_order_review', 'App\bonton_remember_checkout_shipping_method', 1);

function bonton_remember_checkout_shipping_method()
{
    if (!function_exists('WC') || !WC()->session) {
        return;
    }

    $chosen = WC()->session->get('chosen_shipping_methods');
    if (!empty($chosen[0])) {
        WC()->session->set('bonton_prev_chosen_shipping_method', $chosen[0]);
    }
}

/**
 * Warn when WooCommerce silently switches from delivery to pickup after an address change.
 */
add_action('woocommerce_shipping_method_chosen', 'App\bonton_notice_when_delivery_switched_to_pickup', 10, 1);

function bonton_notice_when_delivery_switched_to_pickup($chosen_method)
{
    if (!function_exists('WC') || !WC()->session) {
        return;
    }

    if (!is_checkout() && !(defined('WOOCOMMERCE_CHECKOUT') && WOOCOMMERCE_CHECKOUT)) {
        return;
    }

    $previous = WC()->session->get('bonton_prev_chosen_shipping_method');
    if (!$previous || !bonton_is_delivery_shipping_method($previous)) {
        return;
    }

    WC()->session->__unset('bonton_prev_chosen_shipping_method');

    if (bonton_is_delivery_shipping_method($chosen_method)) {
        return;
    }

    if (!bonton_shipping_rates_include_delivery()) {
        wc_add_notice(
            __('Home delivery is not available for that address. Your order is now set to pickup at Bon Ton — please confirm before placing your order, or use a deliverable address.', 'sage'),
            'error'
        );
    }
}

/**
 * GA4 Server-side purchase tracking (Measurement Protocol)
 *
 * DISABLED: Causes duplicate revenue in GA4 because the Measurement Protocol
 * uses a synthetic client_id that doesn't match the browser's, so GA4's
 * transaction_id deduplication doesn't reliably merge them. GTM + gtm4wp
 * handles purchase tracking client-side. Re-enable if dedup improves or if
 * a method to pass the real client_id from browser to server is implemented.
 *
 * Requires: BONTON_GA4_API_SECRET in .env
 */
/* DISABLED — uncomment to re-enable
add_action('woocommerce_payment_complete', function ($order_id) {
    $api_secret = env('BONTON_GA4_API_SECRET', '');
    if (empty($api_secret)) {
        return;
    }

    $order = wc_get_order($order_id);
    if (!$order || !$order->get_id()) {
        return;
    }

    $measurement_id = 'G-HTCXG3J87J';
    $endpoint = sprintf(
        'https://www.google-analytics.com/mp/collect?measurement_id=%s&api_secret=%s',
        urlencode($measurement_id),
        urlencode($api_secret)
    );

    // Client ID: use order-based value for server-side attribution (GA4 deduplicates by transaction_id)
    $client_id = 'server_' . $order_id . '_' . $order->get_date_created()->format('U');

    $ga4_items = [];
    foreach ($order->get_items() as $item) {
        $product = $item->get_product();
        $categories = wp_get_post_terms($item->get_product_id(), 'product_cat', ['fields' => 'names']);
        $ga4_items[] = [
            'item_id'       => $product ? ($product->get_sku() ?: (string) $item->get_product_id()) : (string) $item->get_product_id(),
            'item_name'     => $item->get_name(),
            'price'         => (float) ($item->get_total() / max($item->get_quantity(), 1)),
            'quantity'      => (int) $item->get_quantity(),
            'item_category' => !empty($categories) && !is_wp_error($categories) ? $categories[0] : '',
        ];
    }

    $payload = [
        'client_id' => $client_id,
        'events' => [
            [
                'name' => 'purchase',
                'params' => [
                    'transaction_id' => (string) $order->get_order_number(),
                    'value' => (float) $order->get_total(),
                    'currency' => $order->get_currency(),
                    'shipping' => (float) $order->get_shipping_total(),
                    'tax' => (float) $order->get_total_tax(),
                    'items' => $ga4_items,
                ],
            ],
        ],
    ];

    wp_remote_post($endpoint, [
        'body' => wp_json_encode($payload),
        'headers' => ['Content-Type' => 'application/json'],
        'blocking' => false,
        'timeout' => 5,
    ]);
}, 10, 1);
*/