<?php

namespace App\Helpers;

class BulkPricing
{
    const TIER_1_THRESHOLD = 5;
    const TIER_2_THRESHOLD = 10;
    const TIER_1_DISCOUNT = 0.10;
    const TIER_2_DISCOUNT = 0.20;

    private static $excluded_products = [
        899, 963, 1087, 1119, 1164, 1988, 1158, 1168, 1177,
        2098, 8703, 8516, 10167, 10144, 10036, 10028, 11723,
    ];

    /**
     * Product categories eligible for bulk pricing: Bread (52), Buns & Bagels (91)
     */
    public static function get_bulk_terms()
    {
        return [91, 52];
    }

    /**
     * Check whether the bulk discount feature is currently enabled,
     * accounting for ACF toggle and blackout dates.
     */
    public static function program_is_on()
    {
        return (bool) get_field('bulk_discount', 'option');
    }

    /**
     * Blackout dates from the Bulk Discount options repeater, as Y-m-d.
     *
     * @return string[]
     */
    public static function blackout_dates_ymd()
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $cache = [];
        $rows = get_field('bulk_discount_blackout_dates', 'option');
        if (!is_array($rows)) {
            return $cache;
        }

        foreach ($rows as $row) {
            if (!is_array($row) || empty($row['date'])) {
                continue;
            }

            // ACF returns d/m/Y; the session stores Y-m-d.
            $parsed = \DateTime::createFromFormat('!d/m/Y', $row['date']);
            if ($parsed) {
                $cache[] = $parsed->format('Y-m-d');
                continue;
            }

            if (function_exists('\\App\\bonton_normalize_date_to_ymd')) {
                $ymd = \App\bonton_normalize_date_to_ymd($row['date']);
                if ($ymd) {
                    $cache[] = $ymd;
                }
            }
        }

        return $cache;
    }

    /**
     * Why bulk pricing is off for this session, for display: 'blackout' when the selected
     * pickup date is a blackout date (program on), otherwise ''.
     */
    public static function unavailable_reason()
    {
        if (!self::program_is_on()) {
            return '';
        }

        $session_date = (function_exists('WC') && WC()->session) ? WC()->session->get('pickup_date_formatted') : null;

        return ($session_date && in_array($session_date, self::blackout_dates_ymd(), true)) ? 'blackout' : '';
    }

    public static function is_enabled()
    {
        if (!self::program_is_on()) {
            return false;
        }

        $session_date = WC()->session ? WC()->session->get('pickup_date_formatted') : null;
        if ($session_date && in_array($session_date, self::blackout_dates_ymd(), true)) {
            return false;
        }

        return true;
    }

    /**
     * Check whether a specific product ID is eligible for bulk pricing.
     */
    public static function is_product_eligible($product_id)
    {
        if (in_array($product_id, self::$excluded_products)) {
            return false;
        }

        $exclusion_set = get_field('bulk_discount_exclusion', $product_id);
        if ($exclusion_set === true) {
            return false;
        }

        return has_term(self::get_bulk_terms(), 'product_cat', $product_id);
    }

    /**
     * Stable key for grouping identical bulk-eligible items (variation, else product).
     */
    public static function cart_item_bulk_key($cart_item)
    {
        $variation_id = !empty($cart_item['variation_id']) ? (int) $cart_item['variation_id'] : 0;

        return $variation_id > 0
            ? 'v' . $variation_id
            : 'p' . (int) $cart_item['product_id'];
    }

    /**
     * Whether a cart line is a single bun/bagel package size.
     */
    public static function is_single_package($cart_item)
    {
        $attributes = $cart_item['data']->get_attributes();

        return isset($attributes['pa_package-size'])
            && $attributes['pa_package-size'] === 'single';
    }

    /**
     * Units contributed by single buns/bagels: only when 6+ of the same item (grouped by bulk key).
     */
    public static function singles_grouped_units(array $cart_items)
    {
        $qty_by_key = [];

        foreach ($cart_items as $cart_item) {
            if (!self::is_product_eligible($cart_item['product_id'])) {
                continue;
            }
            if (!self::is_single_package($cart_item)) {
                continue;
            }

            $key = self::cart_item_bulk_key($cart_item);
            $qty_by_key[$key] = ($qty_by_key[$key] ?? 0) + (int) $cart_item['quantity'];
        }

        $units = 0.0;
        foreach ($qty_by_key as $qty) {
            if ($qty >= 6) {
                $units += $qty / 6;
            }
        }

        return $units;
    }

    /**
     * Convert a cart item's raw quantity to "units" based on package size.
     * 1 unit = 1 half-dozen (6 individual items).
     * Singles are not counted here — use singles_grouped_units() for those.
     */
    public static function quantity_to_units($cart_item)
    {
        $quantity = $cart_item['quantity'];
        $attributes = $cart_item['data']->get_attributes();

        if (!isset($attributes['pa_package-size'])) {
            return $quantity;
        }

        $size = $attributes['pa_package-size'];

        switch ($size) {
            case 'single':
                return 0;
            case 'dozen':
                return $quantity * 2;
            case 'half-dozen':
            case '6-pack':
            default:
                return $quantity;
        }
    }

    /**
     * Calculate the discount amount for a single cart item,
     * accounting for singles rounding (only multiples of 6).
     *
     * @param array $cart_item WooCommerce cart item array
     * @param float $discount_rate e.g. 0.10 for 10%
     * @return float The savings amount for this item
     */
    public static function get_item_discount($cart_item, $discount_rate)
    {
        if ($discount_rate <= 0) {
            return 0;
        }

        $price = $cart_item['data']->get_price();
        $quantity = $cart_item['quantity'];
        $attributes = $cart_item['data']->get_attributes();
        $size = isset($attributes['pa_package-size']) ? $attributes['pa_package-size'] : '';

        if ($size === 'single') {
            $discountable_qty = $quantity - ($quantity % 6);
            return $price * $discount_rate * $discountable_qty;
        }

        return $price * $discount_rate * $quantity;
    }

    /**
     * Read-only calculation of current bulk discount progress.
     * Does NOT modify any cart prices.
     *
     * @return array {
     *   enabled: bool,
     *   total_units: float,
     *   current_tier: int (0, 10, or 20),
     *   current_discount: float (0, 0.10, or 0.20),
     *   next_tier: int|null (10, 20, or null),
     *   next_tier_target: int (5 or 10),
     *   units_to_next: float,
     *   savings: float,
     *   eligible_product_ids: int[],
     * }
     */
    public static function get_progress()
    {
        $default = [
            'enabled'              => false,
            'total_units'          => 0,
            'current_tier'         => 0,
            'current_discount'     => 0,
            'next_tier'            => 10,
            'next_tier_target'     => self::TIER_1_THRESHOLD,
            'units_to_next'        => (float) self::TIER_1_THRESHOLD,
            'savings'              => 0,
            'eligible_product_ids' => [],
        ];

        if (!function_exists('WC') || !WC()->cart) {
            return $default;
        }

        if (!self::is_enabled()) {
            return $default + ['unavailable_reason' => self::unavailable_reason()];
        }

        $roles = is_user_logged_in()
            ? (array) wp_get_current_user()->roles
            : [];

        if (in_array('wcwp_wholesale', $roles)) {
            return $default;
        }

        $cart_items = WC()->cart->get_cart();
        $total_units = self::singles_grouped_units($cart_items);
        $eligible_ids = [];
        $savings = 0;

        foreach ($cart_items as $cart_item) {
            $product_id = $cart_item['product_id'];

            if (!self::is_product_eligible($product_id)) {
                continue;
            }

            $eligible_ids[] = $product_id;

            if (!self::is_single_package($cart_item)) {
                $total_units += self::quantity_to_units($cart_item);
            }
        }

        // Determine current tier
        $current_tier = 0;
        $current_discount = 0;
        $next_tier = 10;
        $next_tier_target = self::TIER_1_THRESHOLD;

        if ($total_units >= self::TIER_2_THRESHOLD) {
            $current_tier = 20;
            $current_discount = self::TIER_2_DISCOUNT;
            $next_tier = null;
            $next_tier_target = self::TIER_2_THRESHOLD;
        } elseif ($total_units >= self::TIER_1_THRESHOLD) {
            $current_tier = 10;
            $current_discount = self::TIER_1_DISCOUNT;
            $next_tier = 20;
            $next_tier_target = self::TIER_2_THRESHOLD;
        }

        $units_to_next = $next_tier !== null
            ? max(0, $next_tier_target - $total_units)
            : 0;

        if ($current_discount > 0) {
            foreach (WC()->cart->get_cart() as $cart_item) {
                if (!self::is_product_eligible($cart_item['product_id'])) {
                    continue;
                }
                $savings += self::get_item_discount($cart_item, $current_discount);
            }
        }

        return [
            'enabled'              => true,
            'total_units'          => $total_units,
            'current_tier'         => $current_tier,
            'current_discount'     => $current_discount,
            'next_tier'            => $next_tier,
            'next_tier_target'     => $next_tier_target,
            'units_to_next'        => $units_to_next,
            'savings'              => $savings,
            'eligible_product_ids' => array_unique($eligible_ids),
        ];
    }
}
