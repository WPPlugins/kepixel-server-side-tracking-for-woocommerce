<?php
/**
 * Plugin Name: KePixel Server-Side Tracking for WooCommerce
 * Description: Server-side tracking for WordPress and WooCommerce: loads your KePixel Google Tag Manager container and sends clean lead, ecommerce and attribution events to Meta, Google, TikTok, Snapchat and more through KePixel.
 * Version: 2.3.12
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * WC requires at least: 8.0
 * Author: KePixel
 * Author URI: https://kepixel.online/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: kepixel-server-side-tracking-for-woocommerce
 */

defined('ABSPATH') || exit;

/*
 * Two copies of this plugin must never run together (duplicate events, and a
 * fatal "class already declared"). Older KePixel installs live in another
 * folder (e.g. kpx_wp_fbp_multi_platform/). WordPress loads plugins in folder
 * order, so the canonical wordpress.org copy (kepixel-server-side-tracking-for-woocommerce/)
 * usually loads first: it steps aside while another copy is active and asks
 * the admin to deactivate the old one. Settings move over automatically
 * (2.3.3 copies the pre-2.3.3 option to the new name once), so nothing has to
 * be re-entered.
 *
 * 2.3.3 renamed every plugin global from the kpx prefix to kepixel
 * (wordpress.org review). Copies older than 2.3.3 only look for their own old
 * class/constant names, so: this copy still steps aside when it sees those
 * old names, and when two non-canonical copies are active the one that loads
 * first steps aside so the later one (which may be an older copy that cannot
 * see this copy) is the only one running.
 */
if (!function_exists('kepixel_wc_other_active_copy')) {
    function kepixel_wc_other_active_copy(string $self): string {
        $active = (array) get_option('active_plugins', []);
        if (is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        foreach ($active as $plugin) {
            if (is_string($plugin) && $plugin !== $self && basename($plugin) === 'kepixel-woocommerce-tracking.php') {
                return $plugin;
            }
        }
        return '';
    }
}

$kepixel_wc_self = plugin_basename(__FILE__);
$kepixel_wc_other = kepixel_wc_other_active_copy($kepixel_wc_self);
$kepixel_wc_is_canonical = strpos($kepixel_wc_self, 'kepixel-server-side-tracking-for-woocommerce/') === 0;
if (
    class_exists('Kepixel_WC_Plugin', false) || defined('KEPIXEL_WC_VERSION')
    // A pre-2.3.3 copy already loaded (its old names, read only, never defined here).
    || class_exists('KPX_WC_Plugin', false) || defined('KPX_WC_V2_VERSION')
    || ($kepixel_wc_other !== '' && ($kepixel_wc_is_canonical || strcmp($kepixel_wc_other, $kepixel_wc_self) > 0))
) {
    add_action('admin_notices', static function () use ($kepixel_wc_other): void {
        if (!current_user_can('activate_plugins')) return;
        echo '<div class="notice notice-warning"><p>'
            . esc_html__('KePixel Server-Side Tracking for WooCommerce: another copy of this plugin is active, so this one is paused to avoid duplicate events. Deactivate the other copy and this one takes over with the same settings.', 'kepixel-server-side-tracking-for-woocommerce')
            . ($kepixel_wc_other !== '' ? ' <code>' . esc_html($kepixel_wc_other) . '</code>' : '')
            . '</p></div>';
    });
    return;
}
unset($kepixel_wc_self, $kepixel_wc_other, $kepixel_wc_is_canonical);

define('KEPIXEL_WC_VERSION', '2.3.12');
define('KEPIXEL_WC_FILE', __FILE__);
define('KEPIXEL_WC_DIR', plugin_dir_path(__FILE__));
define('KEPIXEL_WC_URL', plugin_dir_url(__FILE__));

require_once KEPIXEL_WC_DIR . 'includes/class-kepixel-wc-settings.php';
require_once KEPIXEL_WC_DIR . 'includes/class-kepixel-wc-migration.php';
require_once KEPIXEL_WC_DIR . 'includes/class-kepixel-wc-data.php';
require_once KEPIXEL_WC_DIR . 'includes/class-kepixel-wc-attribution.php';
require_once KEPIXEL_WC_DIR . 'includes/class-kepixel-wc-server-events.php';
require_once KEPIXEL_WC_DIR . 'includes/class-kepixel-wc-plugin.php';

add_action('plugins_loaded', static function (): void {
    Kepixel_WC_Plugin::instance()->boot();
}, 20);
