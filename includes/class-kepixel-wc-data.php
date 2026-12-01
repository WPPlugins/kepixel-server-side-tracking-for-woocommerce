<?php

defined('ABSPATH') || exit;

final class Kepixel_WC_Data {
    /**
     * Marker set on envelopes whose event_id is per-occurrence (no natural
     * business key). The inline dataLayer wrapper in
     * Kepixel_WC_Plugin::print_page_events() replaces such an id with a fresh
     * browser-generated one on every page view and strips this marker before
     * the push, so a full-page cache (WP Rocket, LiteSpeed, Cloudflare APO,
     * Varnish) that freezes the rendered HTML cannot make every visitor share
     * one event_id.
     */
    public const PER_VIEW_ID_MARKER = '__kepixel_event_id_per_view';

    /**
     * Two kinds of event_id, never mixed:
     *
     * - With a $stable_key (a real business key: order id, order id +
     *   refunded amount, booking id, user id + login token): deterministic,
     *   so a reloaded thank-you page re-emits the SAME id and every
     *   event_id-based dedup point (KePixel collector
     *   site_id:event_name:event_id, usage meter, GA4 delivery reservation,
     *   Meta/TikTok/Snap browser+server dedup) collapses the repeat. The
     *   plugin version is deliberately NOT an input: it used to be, which
     *   gave the same order a new purchase event_id after every plugin
     *   upgrade (duplicate purchases).
     *
     * - Without one: random per call. Never derive an id from something
     *   shared by many occurrences (product id, list name, page URL) -- that
     *   makes every visitor's view_item for one product the same "event" to
     *   every dedup point above, which silently drops all but the first.
     */
    public static function event_id(string $name, string $stable_key = ''): string {
        if ($stable_key !== '') {
            return 'evt_' . substr(hash('sha256', 'kpx_wc_event_id_v2|' . Kepixel_WC_Settings::identity()['site_id'] . '|' . $name . '|' . $stable_key), 0, 32);
        }
        return 'evt_' . bin2hex(random_bytes(16));
    }

    public static function normalize_phone($value): string {
        $value = trim((string) $value);
        if ($value === '') return '';
        $has_plus = str_starts_with($value, '+');
        $digits = preg_replace('/\D+/', '', $value) ?: '';
        if (strlen($digits) < 7 || strlen($digits) > 15) return '';
        return ($has_plus ? '+' : '') . $digits;
    }

    public static function item(WC_Product $product, int $quantity = 1, int $index = 0): array {
        $base = $product;
        if ($product->is_type('variation')) {
            $parent = wc_get_product($product->get_parent_id());
            if ($parent instanceof WC_Product) $base = $parent;
        }
        $categories = wp_get_post_terms($base->get_id(), 'product_cat', ['fields' => 'names']);
        $brand = '';
        foreach (['product_brand', 'pwb-brand', 'yith_product_brand'] as $taxonomy) {
            if (!taxonomy_exists($taxonomy)) continue;
            $brands = wp_get_post_terms($base->get_id(), $taxonomy, ['fields' => 'names']);
            if (!is_wp_error($brands) && !empty($brands[0])) {
                $brand = sanitize_text_field((string) $brands[0]);
                break;
            }
        }
        $item = [
            'item_id' => $product->get_sku() !== '' ? (string) $product->get_sku() : (string) $product->get_id(),
            'item_name' => wp_strip_all_tags($product->get_name()),
            'price' => (float) wc_get_price_to_display($product),
            'quantity' => max(1, $quantity),
        ];
        if ($index > 0) $item['index'] = $index;
        if ($brand !== '') $item['item_brand'] = $brand;
        if (!is_wp_error($categories)) {
            foreach (array_slice(array_values($categories), 0, 5) as $i => $category) {
                $item[$i === 0 ? 'item_category' : 'item_category' . ($i + 1)] = sanitize_text_field((string) $category);
            }
        }
        if ($product->is_type('variation')) {
            $variation = wc_get_formatted_variation($product, true, false, true);
            if ($variation !== '') $item['item_variant'] = wp_strip_all_tags($variation);
        }
        $image_id = $product->get_image_id();
        if ($image_id) {
            $image = wp_get_attachment_image_url($image_id, 'full');
            if ($image) $item['image_url'] = esc_url_raw($image);
        }
        return $item;
    }

    public static function cart_items(): array {
        if (!function_exists('WC') || !WC()->cart) return [];
        $items = [];
        $index = 1;
        foreach (WC()->cart->get_cart() as $row) {
            $product = $row['data'] ?? null;
            if (!$product instanceof WC_Product) continue;
            $quantity = max(1, (int) ($row['quantity'] ?? 1));
            $item = self::item($product, $quantity, $index++);
            if (isset($row['line_total'])) $item['price'] = (float) $row['line_total'] / $quantity;
            $items[] = $item;
        }
        return $items;
    }

    public static function order_items(WC_Order $order): array {
        $items = [];
        $index = 1;
        foreach ($order->get_items('line_item') as $line) {
            $product = $line->get_product();
            if (!$product instanceof WC_Product) continue;
            $item = self::item($product, (int) $line->get_quantity(), $index++);
            $item['price'] = (float) $order->get_item_total($line, false, false);
            $items[] = $item;
        }
        return $items;
    }

    /**
     * Only email/phone/first_name/last_name are ever allowed to leave the
     * site as event user_data -- matches services/customer-intelligence-
     * collector's USER_DATA_ALLOWED_KEYS and tracker.js's
     * COLLECTOR_USER_DATA_KEYS exactly (Mostafa's Batch 2 decision: email +
     * phone + full name, not full billing address). This feeds both the
     * PHP-side envelope() below (page_view, search, login, sign_up,
     * view_item, view_item_list, view_cart, begin_checkout -- none of
     * which pass through tracker.js) and, via wp_localize_script in
     * class-kepixel-wc-plugin.php, the browser's cfg.user_data (which does
     * pass through tracker.js's own identical scoping) -- scoping it here
     * once covers every consumer, and keeps company/billing address out of
     * the page's inline JSON entirely rather than relying on a second
     * filter downstream to catch it.
     */
    public static function customer_data(): array {
        $data = [];
        if (function_exists('WC') && WC()->customer) {
            $customer = WC()->customer;
            $data = [
                'email' => sanitize_email($customer->get_billing_email()),
                'phone' => self::normalize_phone($customer->get_billing_phone()),
                'first_name' => sanitize_text_field($customer->get_first_name()),
                'last_name' => sanitize_text_field($customer->get_last_name()),
            ];
        } elseif (is_user_logged_in()) {
            $user = wp_get_current_user();
            $data = [
                'email' => sanitize_email($user->user_email),
                'first_name' => sanitize_text_field((string) get_user_meta($user->ID, 'first_name', true)),
                'last_name' => sanitize_text_field((string) get_user_meta($user->ID, 'last_name', true)),
                'phone' => self::normalize_phone(get_user_meta($user->ID, 'billing_phone', true)),
            ];
        }
        return array_filter($data, static fn($value) => $value !== '');
    }

    /**
     * Only email/phone/first_name/last_name are ever allowed to leave the
     * site as event user_data -- matches services/customer-intelligence-
     * collector's USER_DATA_ALLOWED_KEYS and tracker.js's
     * COLLECTOR_USER_DATA_KEYS exactly (Mostafa's Batch 2 decision: email +
     * phone + full name, not full billing address). This is the PHP-side
     * equivalent of that same scoping for order events (purchase, refund,
     * payment_failed, booking_confirmed), which are rendered server-side
     * and never pass through tracker.js's envelope() filter.
     */
    public static function order_customer_data(WC_Order $order): array {
        return array_filter([
            'email' => sanitize_email($order->get_billing_email()),
            'phone' => self::normalize_phone($order->get_billing_phone()),
            'first_name' => sanitize_text_field($order->get_billing_first_name()),
            'last_name' => sanitize_text_field($order->get_billing_last_name()),
        ], static fn($value) => $value !== '');
    }

    public static function envelope(string $name, array $ecommerce = [], array $extra = [], string $stable_key = ''): array {
        $event_id = self::event_id($name, $stable_key);
        $payload = [
            'event' => 'kepixel_' . $name,
            'event_id' => $event_id,
            'kepixel' => array_merge([
                'schema_version' => '1.1',
                'event_name' => $name,
                'event_id' => $event_id,
                'channel' => 'browser',
                'source_type' => 'wordpress',
                'source_adapter' => 'kpx_wordpress_woocommerce_v2',
                'source_method' => 'KePixel WooCommerce Tracking Plugin',
                'source_transport' => 'web_gtm_data_layer',
            ], Kepixel_WC_Settings::identity()),
        ];
        if ($stable_key === '') $payload[self::PER_VIEW_ID_MARKER] = true;
        if ($ecommerce !== []) $payload['ecommerce'] = $ecommerce;
        $customer = self::customer_data();
        if ($customer !== []) $payload['user_data'] = $customer;
        return array_merge($payload, $extra);
    }
}
