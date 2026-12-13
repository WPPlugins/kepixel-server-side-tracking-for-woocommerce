<?php

defined('ABSPATH') || exit;

/**
 * 2.3.3 renamed every stored key from the "kpx" prefix to "kepixel"
 * (wordpress.org review: prefixes must be longer than 4 characters). This
 * class moves existing sites over without losing anything:
 *
 * - the settings option is copied to its new name once, if the new one does
 *   not exist yet (the old option is kept for one version, so a site that
 *   rolls back to an older copy still has its settings);
 * - order meta written before 2.3.3 is copied to the new keys in the
 *   background (WooCommerce's own Action Scheduler, one small batch per run);
 *   until a given order is copied, the readers fall back to the old key
 *   (legacy_order_meta()), so nothing depends on the copy having finished.
 *
 * The old names below are the only "kpx" option/meta names left in the
 * plugin, and they are only ever read, never written.
 */
final class Kepixel_WC_Migration {
    public const LEGACY_SETTINGS_OPTION = 'kpx_wc_v2_settings';

    /** Old order meta key => new order meta key. */
    public const LEGACY_ORDER_META = [
        '_kpx_attribution_v1' => '_kepixel_attribution_v1',
        '_kpx_v22_purchase_delivered_server' => '_kepixel_purchase_delivered_server',
        '_kpx_first_touch_source' => '_kepixel_first_touch_source',
        '_kpx_first_touch_medium' => '_kepixel_first_touch_medium',
        '_kpx_first_touch_campaign' => '_kepixel_first_touch_campaign',
        '_kpx_first_touch_adset' => '_kepixel_first_touch_adset',
        '_kpx_first_touch_content' => '_kepixel_first_touch_content',
        '_kpx_first_touch_fbclid' => '_kepixel_first_touch_fbclid',
        '_kpx_first_touch_landing_page' => '_kepixel_first_touch_landing_page',
        '_kpx_first_touch_captured_at' => '_kepixel_first_touch_captured_at',
        '_kpx_last_touch_source' => '_kepixel_last_touch_source',
        '_kpx_last_touch_medium' => '_kepixel_last_touch_medium',
        '_kpx_last_touch_campaign' => '_kepixel_last_touch_campaign',
        '_kpx_last_touch_adset' => '_kepixel_last_touch_adset',
        '_kpx_last_touch_content' => '_kepixel_last_touch_content',
        '_kpx_last_touch_fbclid' => '_kepixel_last_touch_fbclid',
        '_kpx_last_touch_landing_page' => '_kepixel_last_touch_landing_page',
        '_kpx_last_touch_captured_at' => '_kepixel_last_touch_captured_at',
        '_kpx_fbp' => '_kepixel_fbp',
        '_kpx_fbc' => '_kepixel_fbc',
    ];

    /** Old user meta key => new user meta key (one-shot login/sign-up flags). */
    public const LEGACY_USER_META = [
        '_kpx_emit_login_v21' => '_kepixel_emit_login_v21',
        '_kpx_emit_signup_v21' => '_kepixel_emit_signup_v21',
    ];

    /** Orders that carry any pre-2.3.3 meta always carry one of these two. */
    private const ANCHOR_META = ['_kpx_attribution_v1', '_kpx_v22_purchase_delivered_server'];

    private const STATE_OPTION = 'kepixel_wc_meta_migration';
    private const ORDER_ACTION = 'kepixel_wc_migrate_order_meta';
    private const GROUP = 'kepixel-server-side-tracking-for-woocommerce';
    private const BATCH = 50;

    private static bool $booted = false;

    public static function boot(): void {
        if (self::$booted) return;
        self::$booted = true;

        self::migrate_settings();
        add_action(self::ORDER_ACTION, [self::class, 'migrate_order_batch'], 10, 2);
        // Action Scheduler must not be called before init.
        add_action('init', [self::class, 'schedule_order_migration'], 20);
    }

    /** Copies the pre-2.3.3 settings option to its new name once. */
    public static function migrate_settings(): void {
        // Passing an explicit default bypasses register_setting()'s default,
        // so null really means "the new option does not exist yet".
        if (get_option(Kepixel_WC_Settings::OPTION, null) !== null) return;
        $legacy = get_option(self::LEGACY_SETTINGS_OPTION, null);
        if (!is_array($legacy)) return;
        // Before 2.3.3 a key missing from the stored option meant its default
        // (all() merged the defaults in), and the feature switches default
        // to on. sanitize() reads a missing checkbox as off, so the defaults
        // are merged first: an option saved without the track_* keys (one-click
        // connect, older versions) keeps forms/WhatsApp/download tracking on.
        add_option(Kepixel_WC_Settings::OPTION, Kepixel_WC_Settings::sanitize(wp_parse_args($legacy, Kepixel_WC_Settings::defaults())));
    }

    public static function schedule_order_migration(): void {
        if (get_option(self::STATE_OPTION, '') !== '') return;
        if (!function_exists('as_enqueue_async_action') || !function_exists('wc_get_orders')) return;
        update_option(self::STATE_OPTION, 'running', false);
        as_enqueue_async_action(self::ORDER_ACTION, ['anchor' => 0, 'page' => 1], self::GROUP);
    }

    /**
     * One batch: orders carrying anchor meta key #$anchor, page $page (ID
     * order). Old keys are never deleted, so the result set is stable and
     * plain paging walks it exactly once.
     */
    public static function migrate_order_batch($anchor = 0, $page = 1): void {
        $anchor = (int) $anchor;
        $page = max(1, (int) $page);
        if (!isset(self::ANCHOR_META[$anchor]) || !function_exists('wc_get_orders')) {
            update_option(self::STATE_OPTION, 'done', false);
            return;
        }

        $orders = wc_get_orders([
            'type' => 'shop_order',
            'limit' => self::BATCH,
            'paged' => $page,
            'orderby' => 'ID',
            'order' => 'ASC',
            'meta_key' => self::ANCHOR_META[$anchor], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time background migration, small batches.
            'meta_compare' => 'EXISTS',
        ]);
        foreach ((array) $orders as $order) {
            if ($order instanceof WC_Order) self::copy_order_meta($order);
        }

        if (is_array($orders) && count($orders) === self::BATCH) {
            $next = ['anchor' => $anchor, 'page' => $page + 1];
        } elseif (isset(self::ANCHOR_META[$anchor + 1])) {
            $next = ['anchor' => $anchor + 1, 'page' => 1];
        } else {
            update_option(self::STATE_OPTION, 'done', false);
            return;
        }
        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action(self::ORDER_ACTION, $next, self::GROUP);
        }
    }

    /** Copies each old key to its new key when the new one is not set yet. */
    public static function copy_order_meta(WC_Order $order): void {
        $changed = false;
        foreach (self::LEGACY_ORDER_META as $old => $new) {
            if ($order->meta_exists($new) || !$order->meta_exists($old)) continue;
            $order->update_meta_data($new, $order->get_meta($old, true));
            $changed = true;
        }
        if ($changed) $order->save_meta_data();
    }

    /** New order meta value, falling back to the pre-2.3.3 key until copied. */
    public static function order_meta(WC_Order $order, string $new) {
        $value = $order->get_meta($new, true);
        if ($value !== '' && $value !== null && $value !== false) return $value;
        $old = array_search($new, self::LEGACY_ORDER_META, true);
        return is_string($old) ? $order->get_meta($old, true) : $value;
    }

    /** Reads and clears a one-shot user flag under its new and old key. */
    public static function take_user_flag(int $user_id, string $new): string {
        $value = (string) get_user_meta($user_id, $new, true);
        $old = array_search($new, self::LEGACY_USER_META, true);
        if (is_string($old)) {
            $legacy = (string) get_user_meta($user_id, $old, true);
            if ($value === '') $value = $legacy;
            if ($legacy !== '') delete_user_meta($user_id, $old);
        }
        if ($value !== '') delete_user_meta($user_id, $new);
        return $value;
    }
}
