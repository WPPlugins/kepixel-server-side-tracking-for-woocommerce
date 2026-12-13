<?php

defined('ABSPATH') || exit;

/**
 * Persists the browser attribution snapshot on WooCommerce orders without
 * changing WooCommerce's native order-attribution fields or checkout flow.
 */
final class Kepixel_WC_Attribution {
    private const COOKIE = 'kpx_order_attribution_v1';
    private const LEGACY_COOKIE = 'kpx_attribution_v1';
    private const META = '_kepixel_attribution_v1';
    private const TTL_MS = 7776000000; // 90 days.

    private static bool $booted = false;

    public static function boot(): void {
        if (self::$booted) return;
        self::$booted = true;

        add_action('woocommerce_checkout_create_order', [self::class, 'capture_classic_checkout'], 20, 2);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [self::class, 'capture_store_api_checkout'], 20, 2);
        add_action('woocommerce_admin_order_data_after_order_details', [self::class, 'render_admin_summary'], 20, 1);
    }

    /**
     * Classic checkout: the order object has not been saved yet.
     */
    public static function capture_classic_checkout($order, $data = []): void {
        if (!$order instanceof WC_Order) return;
        self::capture_on_order($order);
    }

    /**
     * Checkout Blocks / Store API: WooCommerce saves the order after this hook.
     */
    public static function capture_store_api_checkout($order, $request = null): void {
        if (!$order instanceof WC_Order) return;
        self::capture_on_order($order);
    }

    private static function capture_on_order(WC_Order $order): void {
        if (!Kepixel_WC_Settings::configured()) return;

        $attribution = self::from_request_cookie();
        if ($attribution === []) return;

        $existing = self::get_order_attribution($order);
        if ($existing !== []) {
            if (!empty($existing['first_touch']) && is_array($existing['first_touch'])) {
                $attribution['first_touch'] = $existing['first_touch'];
            }
            if (empty($attribution['last_touch']) && !empty($existing['last_touch']) && is_array($existing['last_touch'])) {
                $attribution['last_touch'] = $existing['last_touch'];
            }
        }

        $order->update_meta_data(self::META, $attribution);
        self::write_index_meta($order, $attribution);
    }

    public static function get_order_attribution(WC_Order $order): array {
        $value = Kepixel_WC_Migration::order_meta($order, self::META);
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        return is_array($value) ? self::sanitize_payload($value, false) : [];
    }

    private static function from_request_cookie(): array {
        foreach ([self::COOKIE, self::LEGACY_COOKIE] as $name) {
            if (!isset($_COOKIE[$name]) || !is_scalar($_COOKIE[$name])) continue;

            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON cookie written by this plugin; it is json_decode()d below and every field is validated/sanitized by sanitize_payload() before use. sanitize_text_field() would corrupt the URL-encoded JSON.
            $raw = wp_unslash((string) $_COOKIE[$name]);
            if ($raw === '' || strlen($raw) > 16384) continue;

            foreach (array_unique([$raw, rawurldecode($raw)]) as $candidate) {
                $decoded = json_decode($candidate, true, 16, JSON_BIGINT_AS_STRING);
                if (!is_array($decoded)) continue;

                $payload = self::sanitize_payload($decoded, true);
                if ($payload !== []) return $payload;
            }
        }
        return [];
    }

    private static function sanitize_payload(array $value, bool $enforce_ttl = true): array {
        $updated_at = self::timestamp($value['updated_at'] ?? 0);
        $now = (int) floor(microtime(true) * 1000);
        if ($updated_at <= 0 || $updated_at > $now + 300000) return [];
        if ($enforce_ttl && ($now - $updated_at) > self::TTL_MS) return [];

        $first = self::sanitize_touch($value['first_touch'] ?? []);
        $last = self::sanitize_touch($value['last_touch'] ?? []);
        if ($first === [] && $last === []) return [];
        if ($first === []) $first = $last;
        if ($last === []) $last = $first;

        $payload = [
            'version' => '1.0',
            'first_touch' => $first,
            'last_touch' => $last,
            'updated_at' => $updated_at,
        ];
        // Flat keys = what the KePixel Data Client accepts in `attribution`.
        // msclkid / twclid / epik / rdt_cid / scid / rdt_uuid stay in the touches only.
        foreach (['gclid','gbraid','wbraid','fbclid','fbc','fbp','ttclid','ttp','sc_click_id','li_fat_id','utm_source','utm_medium','utm_campaign','utm_adset','utm_content','utm_term','landing_page','referrer'] as $key) {
            if (isset($last[$key]) && $last[$key] !== '') $payload[$key] = $last[$key];
        }
        return $payload;
    }

    private static function sanitize_touch($value): array {
        if (!is_array($value)) return [];

        $result = [];
        $limits = [
            'gclid' => 512,
            'gbraid' => 512,
            'wbraid' => 512,
            'fbclid' => 512,
            'fbc' => 512,
            'fbp' => 255,
            'ttclid' => 512,
            'ttp' => 255,
            'sc_click_id' => 512,
            'li_fat_id' => 512,
            'msclkid' => 512,
            'twclid' => 512,
            'epik' => 512,
            'rdt_cid' => 512,
            'scid' => 255,
            'rdt_uuid' => 255,
            'utm_source' => 120,
            'utm_medium' => 120,
            'utm_campaign' => 300,
            'utm_adset' => 300,
            'utm_content' => 300,
            'utm_term' => 200,
        ];

        foreach ($limits as $key => $limit) {
            if (!isset($value[$key]) || !is_scalar($value[$key])) continue;
            $clean = sanitize_text_field(wp_unslash((string) $value[$key]));
            if ($clean !== '') $result[$key] = self::limit($clean, $limit);
        }

        foreach (['landing_page', 'referrer'] as $key) {
            if (!isset($value[$key]) || !is_scalar($value[$key])) continue;
            $url = esc_url_raw(wp_unslash((string) $value[$key]));
            if ($url !== '') $result[$key] = self::limit($url, 1024);
        }

        $captured_at = self::timestamp($value['captured_at'] ?? 0);
        if ($captured_at > 0) $result['captured_at'] = $captured_at;

        return $result;
    }

    private static function limit(string $value, int $length): string {
        return function_exists('mb_substr') ? mb_substr($value, 0, $length) : substr($value, 0, $length);
    }

    private static function timestamp($value): int {
        if (is_int($value)) return $value;
        if (is_float($value)) return (int) floor($value);
        if (is_string($value) && preg_match('/^\d{10,16}$/', $value)) return (int) $value;
        return 0;
    }

    private static function write_index_meta(WC_Order $order, array $attribution): void {
        $first = $attribution['first_touch'] ?? [];
        $last = $attribution['last_touch'] ?? [];

        $fields = [
            '_kepixel_first_touch_source' => self::source($first),
            '_kepixel_first_touch_medium' => self::medium($first),
            '_kepixel_first_touch_campaign' => $first['utm_campaign'] ?? '',
            '_kepixel_first_touch_adset' => $first['utm_adset'] ?? '',
            '_kepixel_first_touch_content' => $first['utm_content'] ?? '',
            '_kepixel_first_touch_fbclid' => $first['fbclid'] ?? '',
            '_kepixel_first_touch_landing_page' => $first['landing_page'] ?? '',
            '_kepixel_first_touch_captured_at' => $first['captured_at'] ?? '',
            '_kepixel_last_touch_source' => self::source($last),
            '_kepixel_last_touch_medium' => self::medium($last),
            '_kepixel_last_touch_campaign' => $last['utm_campaign'] ?? '',
            '_kepixel_last_touch_adset' => $last['utm_adset'] ?? '',
            '_kepixel_last_touch_content' => $last['utm_content'] ?? '',
            '_kepixel_last_touch_fbclid' => $last['fbclid'] ?? '',
            '_kepixel_last_touch_landing_page' => $last['landing_page'] ?? '',
            '_kepixel_last_touch_captured_at' => $last['captured_at'] ?? '',
            '_kepixel_fbp' => $last['fbp'] ?? ($first['fbp'] ?? ''),
            '_kepixel_fbc' => $last['fbc'] ?? ($first['fbc'] ?? ''),
        ];

        foreach ($fields as $key => $value) {
            if ($value === '' || $value === null) {
                $order->delete_meta_data($key);
            } else {
                $order->update_meta_data($key, $value);
            }
        }
    }

    private static function source(array $touch): string {
        if (!empty($touch['utm_source'])) return (string) $touch['utm_source'];
        if (!empty($touch['fbclid']) || !empty($touch['fbc'])) return 'meta';
        if (!empty($touch['gclid']) || !empty($touch['gbraid']) || !empty($touch['wbraid'])) return 'google';
        if (!empty($touch['ttclid'])) return 'tiktok';
        if (!empty($touch['sc_click_id'])) return 'snapchat';
        if (!empty($touch['li_fat_id'])) return 'linkedin';
        if (!empty($touch['referrer'])) {
            $host = wp_parse_url((string) $touch['referrer'], PHP_URL_HOST);
            if (is_string($host) && $host !== '') return strtolower(preg_replace('/^www\./i', '', $host) ?: $host);
        }
        return 'direct';
    }

    private static function medium(array $touch): string {
        if (!empty($touch['utm_medium'])) return (string) $touch['utm_medium'];
        if (!empty($touch['fbclid']) || !empty($touch['fbc']) || !empty($touch['ttclid']) || !empty($touch['sc_click_id']) || !empty($touch['li_fat_id'])) return 'paid_social';
        if (!empty($touch['gclid']) || !empty($touch['gbraid']) || !empty($touch['wbraid'])) return 'cpc';
        if (!empty($touch['referrer'])) return 'referral';
        return 'none';
    }

    public static function render_admin_summary($order): void {
        if (!$order instanceof WC_Order || !current_user_can('manage_woocommerce')) return;
        $attribution = self::get_order_attribution($order);
        if ($attribution === []) return;

        $first = $attribution['first_touch'] ?? [];
        $last = $attribution['last_touch'] ?? [];
        $meta_match = !empty($last['fbc']) || !empty($first['fbc'])
            ? 'fbc captured'
            : ((!empty($last['fbclid']) || !empty($first['fbclid'])) ? 'fbclid captured' : 'not available');

        echo '<div class="order_data_column" style="clear:both;width:100%;padding-top:12px">';
        echo '<h4>' . esc_html__('KePixel Attribution', 'kepixel-server-side-tracking-for-woocommerce') . '</h4>';
        echo '<p><strong>' . esc_html__('Acquisition source:', 'kepixel-server-side-tracking-for-woocommerce') . '</strong> ' . esc_html(self::source($first) . ' / ' . self::medium($first)) . '<br>';
        if (!empty($first['utm_campaign'])) echo '<strong>' . esc_html__('Acquisition campaign:', 'kepixel-server-side-tracking-for-woocommerce') . '</strong> ' . esc_html((string) $first['utm_campaign']) . '<br>';
        if (!empty($first['utm_adset'])) echo '<strong>' . esc_html__('Acquisition ad set:', 'kepixel-server-side-tracking-for-woocommerce') . '</strong> ' . esc_html((string) $first['utm_adset']) . '<br>';
        echo '<strong>' . esc_html__('Closing source:', 'kepixel-server-side-tracking-for-woocommerce') . '</strong> ' . esc_html(self::source($last) . ' / ' . self::medium($last)) . '<br>';
        if (!empty($last['utm_campaign'])) echo '<strong>' . esc_html__('Closing campaign:', 'kepixel-server-side-tracking-for-woocommerce') . '</strong> ' . esc_html((string) $last['utm_campaign']) . '<br>';
        echo '<strong>' . esc_html__('Meta match:', 'kepixel-server-side-tracking-for-woocommerce') . '</strong> ' . esc_html($meta_match) . '</p>';
        echo '</div>';
    }
}
