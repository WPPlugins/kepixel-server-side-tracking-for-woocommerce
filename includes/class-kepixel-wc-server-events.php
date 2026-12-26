<?php

defined('ABSPATH') || exit;

/**
 * Server-side (channel: 'server') purchase delivery for confirmed
 * WooCommerce orders -- independent of whether a browser ever loads the
 * thank-you page.
 *
 * R32 / GA4 accuracy fix. Root cause confirmed against the real code
 * (DawaDose runs this exact plugin version, 2.2.0-rc.9, per
 * Kepixel-OS/shared/CUSTOMERS.md): the only existing 'purchase' fire, in
 * Kepixel_WC_Plugin::print_page_events(), is channel: 'browser' /
 * source_transport: 'web_gtm_data_layer' (Kepixel_WC_Data::envelope()) and used
 * to run on ANY visit to the thank-you page whose order was not yet
 * failed/cancelled/trash -- including a freshly-created 'pending'/'on-hold'
 * order (COD, bank transfer, ...) that later gets cancelled. GA4 has no
 * event-retraction mechanism, so that single browser fire is a permanent
 * overcount no dedup scheme downstream can undo -- consistent with
 * DawaDose's reported 283 GA4 purchases vs. 227 real Woo orders (+25%)
 * lining up with its 21-24% order cancellation rate.
 *
 * This class is the fix: it fires 'purchase' ONLY off a real WooCommerce
 * confirmed-order transition (processing/completed), server-to-server, so
 * GA4 only ever receives a purchase for an order that genuinely got that
 * far. It is additive -- it never touches the existing browser-channel
 * events here; see Kepixel_WC_Plugin::print_page_events()'s own updated
 * order_received condition for the companion fix (browser purchase now
 * requires the order to already be processing/completed, not merely "not
 * yet cancelled").
 *
 * This plugin never had a server channel before this: every existing
 * event here is browser-only. The wire contract below (schema_version,
 * field names, consent gate, relay origin/path, ack shape) is not invented
 * for this fix -- it is the exact, already-built and already-tested
 * contract used by services/wordpress-relay/src/app.mjs (validEvent()) and
 * by this repo's OTHER WordPress plugin,
 * sources/wordpress/plugin/release-candidate/kepixel-tracking/kepixel-tracking.php
 * (0.6.0-rc.3, a separate, not-yet-deployed "dedicated host" rewrite that
 * already has its own server relay for purchase/refund). Reusing it here
 * means no new backend validation/forwarding logic is needed -- only this
 * plugin's own identity settings (Kepixel_WC_Settings, already configured for
 * every connected site) and a WP HTTP POST.
 *
 * Dedup: deliberately reuses Kepixel_WC_Data::event_id('purchase',
 * 'order:<id>') -- the EXACT SAME deterministic id the browser purchase
 * event already uses for the same order (see that method's own comment).
 * When both fire for one order (the common case: a card-gateway order is
 * already 'processing' by the time the customer reaches the thank-you
 * page), every existing event_id-based dedup point downstream (KePixel
 * collector, usage meter, GA4 delivery reservation, Meta/TikTok/Snap
 * browser+server dedup) collapses them into one. The same order number
 * also lands in `transaction_id` on both sends, which is GA4's OWN
 * documented purchase/refund dedup key (destinations/ga4/README.md:
 * "Purchase and refund use transaction_id as the commerce deduplication
 * key"; GA4 Measurement Protocol otherwise gives no dedup guarantee at
 * all -- see services/delivery-runtime/src/ga4-live-runtime.js's own
 * comment, dedupe_guarantee: 'none' for everything else). Confirmed from
 * this repo's own code, not assumed: the task's working hypothesis of an
 * event_id-based client+server GA4 dedup was checked against
 * destinations/ga4/src/mapper.js and found to be transaction_id-based for
 * purchase/refund specifically, which this design already satisfies.
 *
 * Consent: this plugin has no consent/CMP signal of its own anywhere (see
 * tracker.js's own comment -- consent enforcement for the existing browser
 * events happens downstream, inside the Web GTM container's own Consent
 * Mode). A channel: 'server' event skips that downstream gate entirely
 * (there is no browser involved), so it must carry a real decision up
 * front -- services/wordpress-relay's own validEvent() hard-rejects
 * anything where consent.analytics_storage !== 'granted'. This reuses the
 * exact same, already-reviewed consent filter the
 * sibling 0.6.0 plugin already defines for this exact purpose
 * (its consent helper: fail-closed, defaults to 'denied' unless a site
 * explicitly hooks the filter with its own real CMP decision) rather than
 * inventing a second, unreviewed consent mechanism here.
 */
final class Kepixel_WC_Server_Events {
    private const PURCHASE_META = '_kepixel_purchase_delivered_server';
    private const RELAY_ORIGIN = 'https://kepixel-online-wordpress.web.app';
    private const RELAY_PATH = '/kpx/server/v1/events';
    private const MAX_RELAY_RESPONSE_BYTES = 65536;

    private static bool $booted = false;

    public static function boot(): void {
        if (self::$booted) return;
        self::$booted = true;
        // woocommerce_payment_complete covers gateways that call
        // WC_Order::payment_complete() directly without necessarily firing
        // one of the two status hooks below first; the two status hooks
        // cover every other path to 'processing'/'completed' (manual admin
        // change, a gateway that sets status without calling
        // payment_complete(), COD/bank-transfer orders an admin confirms
        // later). deliver_purchase() is itself idempotent (order-meta
        // guard), so firing from more than one hook for the same real
        // transition is safe -- the first call wins, every later call is a
        // no-op.
        add_action('woocommerce_payment_complete', [self::class, 'deliver_purchase'], 20, 1);
        add_action('woocommerce_order_status_processing', [self::class, 'deliver_purchase'], 20, 1);
        add_action('woocommerce_order_status_completed', [self::class, 'deliver_purchase'], 20, 1);
    }

    /** True only when a server-side purchase can really be sent for this
     *  site (settings configured AND a granted server consent decision).
     *  Kepixel_WC_Plugin uses this to decide whether the browser purchase may
     *  wait for the confirmed-order transition (rc.12). */
    public static function can_deliver(): bool {
        if (!Kepixel_WC_Settings::configured()) return false;
        $consent = self::consent_state();
        return ($consent['analytics_storage'] ?? 'denied') === 'granted';
    }

    public static function deliver_purchase(int $order_id): void {
        if (!Kepixel_WC_Settings::configured()) return;

        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) return;
        if (Kepixel_WC_Migration::order_meta($order, self::PURCHASE_META)) return;
        // 2.3.11: the browser already sent this order's purchase (same
        // event_id). Meta does not dedupe two server copies, so send none.
        $browser = $order->get_meta(Kepixel_WC_Plugin::BROWSER_PURCHASE_META, true);
        if ($browser !== '' && $browser !== null && $browser !== false) return;
        // The confirmed-order gate itself: a status hook can still observe
        // a status other than processing/completed by the time this runs
        // (e.g. a fast-follow cancellation), so this is checked directly
        // against the order rather than trusting which hook fired.
        if (!$order->has_status(['processing', 'completed'])) return;

        $consent = self::consent_state();
        if (($consent['analytics_storage'] ?? 'denied') !== 'granted') return;

        $event = self::build_purchase_event($order, $consent);
        if (self::send($event)) {
            $order->update_meta_data(self::PURCHASE_META, $event['event_id']);
            $order->save_meta_data();
        }
    }

    /** True once the server channel delivered this order's purchase. */
    public static function purchase_delivered(WC_Order $order): bool {
        $value = Kepixel_WC_Migration::order_meta($order, self::PURCHASE_META);
        return $value !== '' && $value !== null && $value !== false;
    }

    private static function consent_state(): array {
        $default = ['analytics_storage' => 'denied'];
        // 2.3.3: the filter is now kepixel_wordpress_consent_state. The
        // pre-2.3.3 name keeps working (deprecated) so existing site code
        // that hooks it still reports its consent decision.
        $filtered = apply_filters_deprecated('kpx_wordpress_consent_state', [$default], '2.3.3', 'kepixel_wordpress_consent_state');
        $filtered = apply_filters('kepixel_wordpress_consent_state', $filtered);
        if (!is_array($filtered)) return $default;
        $value = isset($filtered['analytics_storage']) ? (string) $filtered['analytics_storage'] : 'denied';
        return ['analytics_storage' => $value === 'granted' ? 'granted' : 'denied'];
    }

    private static function build_purchase_event(WC_Order $order, array $consent): array {
        $event_id = Kepixel_WC_Data::event_id('purchase', 'order:' . $order->get_id());
        return array_merge([
            'schema_version' => '1.0',
            'event_id' => $event_id,
            'event_name' => 'purchase',
            'channel' => 'server',
            'consent' => $consent,
            'source_type' => 'wordpress',
            'source_adapter' => 'kpx_wordpress_woocommerce_adapter',
            'source_transport' => 'wordpress_server_relay',
            'transaction_id' => (string) $order->get_order_number(),
            'currency' => strtoupper((string) $order->get_currency()),
            'value' => max(0, (float) $order->get_total()),
            'items' => Kepixel_WC_Data::order_items($order),
        ], Kepixel_WC_Settings::identity());
    }

    private static function site_origin(): string {
        $parts = wp_parse_url(home_url('/'));
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) return '';
        $origin = 'https://' . strtolower((string) $parts['host']);
        if (isset($parts['port'])) $origin .= ':' . absint($parts['port']);
        return $origin;
    }

    private static function send(array $event): bool {
        $site_origin = self::site_origin();
        if ($site_origin === '') return false;

        $body = wp_json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($body) || $body === '') return false;

        $url = self::RELAY_ORIGIN . self::RELAY_PATH;
        if (wp_http_validate_url($url) !== $url) return false;

        $response = wp_safe_remote_post($url, [
            'timeout' => 5,
            'redirection' => 0,
            'blocking' => true,
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'X-KePixel-Site-Origin' => $site_origin,
            ],
            'body' => $body,
            'data_format' => 'body',
            'sslverify' => true,
            'limit_response_size' => self::MAX_RELAY_RESPONSE_BYTES,
            'reject_unsafe_urls' => true,
        ]);

        return self::acknowledged($response, (string) $event['event_id']);
    }

    private static function acknowledged($response, string $event_id): bool {
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 202) return false;
        $content_type = strtolower((string) wp_remote_retrieve_header($response, 'content-type'));
        if (!str_starts_with($content_type, 'application/json')) return false;
        $body = wp_remote_retrieve_body($response);
        if (!is_string($body) || strlen($body) > self::MAX_RELAY_RESPONSE_BYTES) return false;
        $decoded = json_decode($body, true);
        return is_array($decoded)
            && array_keys($decoded) === ['event_id', 'status']
            && hash_equals($event_id, (string) ($decoded['event_id'] ?? ''))
            && in_array($decoded['status'] ?? '', ['accepted', 'deduplicated'], true);
    }
}
