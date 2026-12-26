<?php

defined('ABSPATH') || exit;

final class Kepixel_WC_Plugin {
    private static ?self $instance = null;

    /**
     * 2.3.11 (2026-12-25): once per order. Set on the order when the browser
     * reports that the KePixel relay transport really took the purchase
     * (delivery callback accepted, then a beacon to the REST route below),
     * never when the page merely rendered. A reopened thank-you page
     * (seen on DawaDose: 74 repeats on 208 orders in 7 days, some more than
     * 48 h later, one order 13 times) then sends no second purchase, from any
     * device. Meta does not dedupe two server copies with the same event_id.
     */
    public const BROWSER_PURCHASE_META = '_kepixel_purchase_fired_browser';
    public const ONCE_MARKER = '__kepixel_once';
    public const REST_NAMESPACE = 'kepixel/v1';
    public const REST_PURCHASE_FIRED = '/purchase-fired';

    public static function instance(): self {
        return self::$instance ??= new self();
    }

    public function boot(): void {
        Kepixel_WC_Migration::boot();
        add_action('init', [$this, 'register_settings']);
        add_action('admin_menu', [$this, 'admin_menu']);

        add_action('rest_api_init', [self::class, 'register_rest_routes']);

        add_action('wp_login', [$this, 'mark_login'], 10, 2);
        add_action('user_register', [$this, 'mark_signup'], 10, 1);

        if (class_exists('WooCommerce')) {
            Kepixel_WC_Attribution::boot();
            Kepixel_WC_Server_Events::boot();
        }

        if (is_admin()) return;

        add_action('wp_head', [$this, 'print_loader'], 1);
        add_action('wp_body_open', [$this, 'print_noscript'], 1);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets'], 30);
        add_action('wp_footer', [$this, 'print_page_events'], 20);

        if (class_exists('WooCommerce')) {
            add_filter('woocommerce_loop_add_to_cart_args', [$this, 'loop_button_data'], 20, 2);
            add_action('woocommerce_after_add_to_cart_button', [$this, 'single_product_data']);
            add_filter('woocommerce_cart_item_remove_link', [$this, 'remove_link_data'], 20, 2);
        }
    }

    /*
     * Registered on init (it used to be admin_init only) so the setting is also
     * readable/writable through WordPress core's own /wp/v2/settings REST
     * route. Core gates that route on manage_options, and the plugin's own
     * sanitize() still runs on every write. This is how the KePixel
     * dashboard's one-click connect fills in these values after the site
     * owner approves the connection.
     */
    public function register_settings(): void {
        register_setting('kepixel_wc', Kepixel_WC_Settings::OPTION, [
            'type' => 'object',
            'sanitize_callback' => [Kepixel_WC_Settings::class, 'sanitize'],
            'default' => Kepixel_WC_Settings::defaults(),
            'show_in_rest' => ['schema' => Kepixel_WC_Settings::rest_schema()],
        ]);
    }

    public function admin_menu(): void {
        add_options_page('KePixel Tracking', 'KePixel Tracking', 'manage_options', 'kepixel-wc', [$this, 'settings_page']);
    }

    public function settings_page(): void {
        if (!current_user_can('manage_options')) return;
        $s = Kepixel_WC_Settings::all();
        $fields = [
            'gtm_container_id' => 'Web GTM Container ID',
            'workspace_id' => 'Workspace ID',
            'client_id' => 'Client ID',
            'site_id' => 'Site ID',
            'source_id' => 'Source ID',
            'runtime_binding_id' => 'Runtime Binding ID',
        ];
        echo '<div class="wrap"><h1>KePixel Server-Side Tracking for WooCommerce</h1><p>Version ' . esc_html(KEPIXEL_WC_VERSION) . '</p><form method="post" action="options.php">';
        settings_fields('kepixel_wc');
        echo '<table class="form-table"><tr><th>Enable</th><td><label><input type="checkbox" name="' . esc_attr(Kepixel_WC_Settings::OPTION) . '[enabled]" value="1" ' . checked($s['enabled'], '1', false) . '> Enable KePixel</label></td></tr>';
        foreach ($fields as $key => $label) {
            echo '<tr><th><label for="kepixel_' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td><input class="regular-text" id="kepixel_' . esc_attr($key) . '" name="' . esc_attr(Kepixel_WC_Settings::OPTION) . '[' . esc_attr($key) . ']" value="' . esc_attr($s[$key]) . '" autocomplete="off"></td></tr>';
        }
        $feature_labels = [
            'track_forms' => 'Forms and lead submissions',
            'track_contact_clicks' => 'WhatsApp, phone and email clicks',
            'track_downloads' => 'File downloads',
            'track_wishlist' => 'Wishlist events',
            'track_promotions' => 'Promotion view/select events',
            'track_business_events' => 'Coupon, checkout error and payment failure events',
        ];
        foreach ($feature_labels as $key => $label) {
            echo '<tr><th>' . esc_html($label) . '</th><td><label><input type="checkbox" name="' . esc_attr(Kepixel_WC_Settings::OPTION) . '[' . esc_attr($key) . ']" value="1" ' . checked($s[$key], '1', false) . '> Enabled</label></td></tr>';
        }
        echo '</table>';
        submit_button();
        echo '</form></div>';
    }

    public function print_loader(): void {
        if (!Kepixel_WC_Settings::configured()) return;
        $id = Kepixel_WC_Settings::clean_gtm(Kepixel_WC_Settings::all()['gtm_container_id']);
        // wordpress.org: inline JS goes through wp_print_inline_script_tag()
        // (CSP-nonce filters, attribute escaping) instead of a raw <script>.
        ob_start();
        ?>
(function(w,d,s,l,i){
  'use strict';

  var PREVIEW_KEY='__kpx_gtm_preview_session_v1';
  var PREVIEW_TTL=7200000;
  var PARAMS=['gtm_debug','gtm_auth','gtm_preview','gtm_cookies_win'];

  function safeSessionGet(){
    try{
      var raw=w.sessionStorage.getItem(PREVIEW_KEY);
      if(!raw)return null;
      var value=JSON.parse(raw);
      if(!value||typeof value!=='object'||!value.saved_at||Date.now()-value.saved_at>PREVIEW_TTL){
        w.sessionStorage.removeItem(PREVIEW_KEY);
        return null;
      }
      return value;
    }catch(e){return null;}
  }

  function safeSessionSet(value){
    try{w.sessionStorage.setItem(PREVIEW_KEY,JSON.stringify(value));}catch(e){}
  }

  function currentPreview(){
    var url;
    try{url=new URL(w.location.href);}catch(e){return null;}
    var result={saved_at:Date.now(),params:{}},found=false;
    PARAMS.forEach(function(name){
      var value=url.searchParams.get(name);
      if(value!==null&&value!==''){
        result.params[name]=value;
        found=true;
      }
    });
    return found?result:null;
  }

  function restorePreview(){
    var live=currentPreview();
    if(live){
      safeSessionSet(live);
      return live;
    }
    var stored=safeSessionGet();
    if(!stored||!stored.params)return null;
    try{
      var url=new URL(w.location.href),changed=false;
      PARAMS.forEach(function(name){
        if(stored.params[name]&&!url.searchParams.has(name)){
          url.searchParams.set(name,stored.params[name]);
          changed=true;
        }
      });
      if(changed&&w.history&&typeof w.history.replaceState==='function'){
        w.history.replaceState(w.history.state,d.title,url.toString());
      }
    }catch(e){}
    return stored;
  }

  function addPreviewToUrl(raw){
    var stored=safeSessionGet();
    if(!stored||!stored.params)return raw;
    try{
      var url=new URL(raw,w.location.href);
      if(url.origin!==w.location.origin)return raw;
      PARAMS.forEach(function(name){
        if(stored.params[name]&&!url.searchParams.has(name)){
          url.searchParams.set(name,stored.params[name]);
        }
      });
      return url.toString();
    }catch(e){return raw;}
  }

  restorePreview();

  d.addEventListener('click',function(event){
    var node=event.target;
    while(node&&node.nodeType===1&&node.tagName!=='A')node=node.parentNode;
    if(!node||node.tagName!=='A'||!node.href||node.hasAttribute('download'))return;
    var href=node.getAttribute('href')||'';
    if(!href||href.charAt(0)==='#'||/^mailto:|^tel:|^javascript:/i.test(href))return;
    var updated=addPreviewToUrl(node.href);
    if(updated!==node.href)node.href=updated;
  },true);

  d.addEventListener('submit',function(event){
    var form=event.target;
    if(!form||form.tagName!=='FORM')return;
    var stored=safeSessionGet();
    if(!stored||!stored.params)return;
    try{
      var action=new URL(form.action||w.location.href,w.location.href);
      if(action.origin!==w.location.origin)return;
      PARAMS.forEach(function(name){
        if(!stored.params[name])return;
        var existing=form.querySelector('input[name="'+name+'"]');
        if(existing){existing.value=stored.params[name];return;}
        var input=d.createElement('input');
        input.type='hidden';
        input.name=name;
        input.value=stored.params[name];
        input.setAttribute('data-kpx-preview-param','1');
        form.appendChild(input);
      });
    }catch(e){}
  },true);

  w.__kepixelLoaderV220=w.__kepixelLoaderV220||{};
  if(w.__kepixelLoaderV220[i])return;
  w.__kepixelLoaderV220[i]='loading';
  w[l]=w[l]||[];
  w[l].push({'gtm.start':Date.now(),event:'gtm.js','kpx.loader':'v2.2.0'});
  var j=d.createElement(s),f=d.getElementsByTagName(s)[0];
  j.async=true;
  j.src='https://www.googletagmanager.com/gtm.js?id='+encodeURIComponent(i);
  j.setAttribute('data-kpx-gtm-script','v2.2.0');
  j.setAttribute('data-kpx-container',i);
  j.onload=function(){w.__kepixelLoaderV220[i]='loaded';};
  j.onerror=function(){w.__kepixelLoaderV220[i]='error';};
  (f&&f.parentNode?f.parentNode:d.head||d.documentElement).insertBefore(j,f||null);
})(window,document,'script','dataLayer',<?php echo wp_json_encode($id, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
        <?php
        $loader = (string) ob_get_clean();
        wp_print_inline_script_tag($loader, ['data-kpx-loader' => 'v2.2.0', 'data-kpx-container' => $id]);
    }

    public function print_noscript(): void {
        if (!Kepixel_WC_Settings::configured()) return;
        $id = Kepixel_WC_Settings::clean_gtm(Kepixel_WC_Settings::all()['gtm_container_id']);
        echo '<noscript data-kpx-noscript="v2.2.0"><iframe src="https://www.googletagmanager.com/ns.html?id=' . esc_attr($id) . '" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>';
    }

    public function enqueue_assets(): void {
        if (!Kepixel_WC_Settings::configured()) return;
        wp_enqueue_script('kepixel-wc-tracker', KEPIXEL_WC_URL . 'assets/js/tracker.js', ['jquery'], KEPIXEL_WC_VERSION, true);
        wp_localize_script('kepixel-wc-tracker', 'KEPIXEL_WC', [
            'currency' => class_exists('WooCommerce') ? get_woocommerce_currency() : '',
            'identity' => Kepixel_WC_Settings::identity(),
            'version' => KEPIXEL_WC_VERSION,
            'is_checkout' => function_exists('is_checkout') && is_checkout() && !is_order_received_page(),
            'is_cart' => function_exists('is_cart') && is_cart(),
            'user_data' => Kepixel_WC_Data::customer_data(),
            'features' => Kepixel_WC_Settings::features(),
            'cart' => [
                'currency' => class_exists('WooCommerce') ? get_woocommerce_currency() : '',
                'value' => function_exists('WC') && WC()->cart ? (float) WC()->cart->get_total('edit') : 0,
                'items' => class_exists('WooCommerce') ? Kepixel_WC_Data::cart_items() : [],
            ],
        ]);
    }

    public function print_page_events(): void {
        if (!Kepixel_WC_Settings::configured()) return;

        $events = [Kepixel_WC_Data::envelope('page_view', [], [
            'page' => [
                'location' => esc_url_raw(home_url(add_query_arg([], $GLOBALS['wp']->request ?? ''))),
                'title' => wp_get_document_title(),
                'referrer' => wp_get_referer() ?: '',
            ],
        ])];

        if (is_search()) {
            $events[] = Kepixel_WC_Data::envelope('search', [], [
                'search_term' => sanitize_text_field((string) get_search_query()),
            ]);
        }

        if (is_user_logged_in()) {
            $uid = get_current_user_id();
            $login_token = Kepixel_WC_Migration::take_user_flag($uid, '_kepixel_emit_login_v21');
            if ($login_token !== '') {
                // Each wp_login stores its own token (mark_login), so every
                // real login gets its own event_id while a re-render of the
                // same login keeps it. A pre-rc.9 pending flag ('1') has no
                // per-login token and gets a per-view id instead of the old
                // 'user:<id>:login' key, which was identical for every login
                // of that user forever (all but the first were deduped).
                $login_key = $login_token === '1' ? '' : 'user:' . $uid . ':login:' . $login_token;
                $events[] = Kepixel_WC_Data::envelope('login', [], ['method' => 'wordpress'], $login_key);
            }
            if (Kepixel_WC_Migration::take_user_flag($uid, '_kepixel_emit_signup_v21') === '1') {
                $events[] = Kepixel_WC_Data::envelope('sign_up', [], ['method' => 'wordpress'], 'user:' . $uid . ':signup');
            }
        }

        if (class_exists('WooCommerce')) {
            if (is_product()) {
                $product = wc_get_product(get_queried_object_id());
                if ($product instanceof WC_Product) {
                    $events[] = Kepixel_WC_Data::envelope('view_item', [
                        'currency' => get_woocommerce_currency(),
                        'value' => (float) wc_get_price_to_display($product),
                        'items' => [Kepixel_WC_Data::item($product)],
                    ]);
                }
            }

            if (is_shop() || is_product_category() || is_product_tag() || is_search()) {
                global $wp_query;
                $items = [];
                $index = 1;
                foreach ((array) ($wp_query->posts ?? []) as $post) {
                    $product = wc_get_product($post->ID ?? 0);
                    if ($product instanceof WC_Product) $items[] = Kepixel_WC_Data::item($product, 1, $index++);
                }
                if ($items) {
                    $name = is_search() ? 'Search results' : (is_shop() ? 'Shop' : single_term_title('', false));
                    $events[] = Kepixel_WC_Data::envelope('view_item_list', [
                        'currency' => get_woocommerce_currency(),
                        'item_list_id' => sanitize_title((string) $name),
                        'item_list_name' => (string) $name,
                        'items' => $items,
                    ]);
                }
            }

            if (is_cart()) {
                $events[] = Kepixel_WC_Data::envelope('view_cart', [
                    'currency' => get_woocommerce_currency(),
                    'value' => WC()->cart ? (float) WC()->cart->get_cart_contents_total() : 0,
                    'items' => Kepixel_WC_Data::cart_items(),
                ]);
            }

            if (
                is_checkout()
                && !is_order_received_page()
                && function_exists('WC')
                && WC()->cart
                && !WC()->cart->is_empty()
            ) {
                $events[] = Kepixel_WC_Data::envelope('begin_checkout', [
                    'currency' => get_woocommerce_currency(),
                    'value' => (float) WC()->cart->get_total('edit'),
                    'coupon' => implode(',', WC()->cart->get_applied_coupons()),
                    'items' => Kepixel_WC_Data::cart_items(),
                ]);
            }

            $order_id = 0;
            $order_context = '';
            if (is_order_received_page()) {
                $order_id = absint(get_query_var('order-received'));
                $order_context = 'order_received';
            } elseif (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('view-order')) {
                $order_id = absint(get_query_var('view-order'));
                $order_context = 'view_order';
            } elseif (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay')) {
                $order_id = absint(get_query_var('order-pay'));
                $order_context = 'order_pay';
            }

            $order = $order_id ? wc_get_order($order_id) : false;
            if ($order instanceof WC_Order && $this->can_expose_order($order)) {
                $items = Kepixel_WC_Data::order_items($order);
                $order_user_data = Kepixel_WC_Data::order_customer_data($order);
                $order_attribution = Kepixel_WC_Attribution::get_order_attribution($order);

                // R32/GA4 accuracy fix: previously fired for ANY status not
                // yet failed/cancelled/trash, including 'pending'/'on-hold'
                // -- an order that later gets cancelled had already fired a
                // browser purchase with no way to retract it from GA4
                // (confirmed root cause of DawaDose's 283-vs-227, +25%,
                // purchase overcount; see class-kepixel-wc-server-events.php's
                // own comment). Now requires the order to already be a real
                // confirmed sale (processing/completed) at the moment the
                // thank-you page renders. A pending/on-hold order that later
                // gets confirmed still gets counted -- via
                // Kepixel_WC_Server_Events::deliver_purchase()'s server-side
                // fire on the real status transition, sharing this same
                // deterministic event_id/transaction_id so the two never
                // double-count.
                // rc.12 (CTO 2026-11-19): the processing/completed-only gate
                // above is only safe when the server-side purchase can really
                // fire later for a pending/on-hold order (COD, bank transfer).
                // On a site where it cannot (no granted server consent -- the
                // default), keep rc.9's behaviour so those orders are never
                // silently dropped from Meta/Google/Snap/GA4.
                $is_confirmed = $order->has_status(['processing', 'completed']);
                $server_can_follow_up = Kepixel_WC_Server_Events::can_deliver();
                // 2.3.11: once per order. A purchase the browser already
                // reported (or the server channel already delivered, same
                // event_id) is not sent again when the page is reopened.
                $already_sent = self::purchase_already_sent($order);
                if (!$already_sent && $order_context === 'order_received' && ($is_confirmed || (!$server_can_follow_up && !$order->has_status(['failed', 'cancelled', 'trash'])))) {
                    $once = self::once_marker($order);
                    $events[] = $once + Kepixel_WC_Data::envelope('purchase', [
                        'transaction_id' => (string) $order->get_order_number(),
                        'currency' => $order->get_currency(),
                        'value' => (float) $order->get_total(),
                        'tax' => (float) $order->get_total_tax(),
                        'shipping' => (float) $order->get_shipping_total(),
                        'coupon' => implode(',', $order->get_coupon_codes()),
                        'items' => $items,
                    ], array_filter([
                        'user_data' => $order_user_data,
                        'attribution' => $order_attribution,
                    ]), 'order:' . $order->get_id());

                    if ($this->order_has_booking($order)) {
                        $events[] = self::once_marker($order, 'booking') + Kepixel_WC_Data::envelope('booking_confirmed', [
                            'transaction_id' => (string) $order->get_order_number(),
                            'currency' => $order->get_currency(),
                            'value' => (float) $order->get_total(),
                            'items' => $items,
                        ], [
                            'booking' => ['order_id' => (string) $order->get_order_number()],
                            'user_data' => $order_user_data,
                            'attribution' => $order_attribution,
                        ], 'order:' . $order->get_id() . ':booking');
                    }
                }

                if ($order->has_status('failed')) {
                    $events[] = Kepixel_WC_Data::envelope('payment_failed', [
                        'transaction_id' => (string) $order->get_order_number(),
                        'currency' => $order->get_currency(),
                        'value' => (float) $order->get_total(),
                        'items' => $items,
                    ], [
                        'payment_type' => sanitize_text_field($order->get_payment_method()),
                        'user_data' => $order_user_data,
                        'attribution' => $order_attribution,
                    ], 'order:' . $order->get_id() . ':failed');
                }

                $refunded = abs((float) $order->get_total_refunded());
                if ($refunded > 0) {
                    $events[] = Kepixel_WC_Data::envelope('refund', [
                        'transaction_id' => (string) $order->get_order_number(),
                        'currency' => $order->get_currency(),
                        'value' => $refunded,
                        'items' => $items,
                    ], array_filter([
                        'user_data' => $order_user_data,
                        'attribution' => $order_attribution,
                    ]), 'order:' . $order->get_id() . ':refund:' . $refunded);
                }
            }
        }


        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display flag set by the booking provider's redirect; nothing is changed server-side.
        if (Kepixel_WC_Settings::features()['business_events'] && isset($_GET['booking_confirmed'])) {
            $booking_id = sanitize_text_field(wp_unslash((string) $_GET['booking_confirmed']));
            if ($booking_id !== '') {
                $events[] = Kepixel_WC_Data::envelope('booking_confirmed', [], [
                    'booking' => ['booking_id' => $booking_id],
                ], 'booking:' . $booking_id);
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $js = 'window.dataLayer=window.dataLayer||[];';
        // Per-view event ids (Kepixel_WC_Data::PER_VIEW_ID_MARKER): regenerated
        // in the browser on every page view, so a full-page cache serving the
        // same HTML to many visitors cannot make them share one event_id.
        // Events with a business key (purchase, refund, ...) keep their
        // deterministic PHP id. Same 'evt_' + 32 hex shape as tracker.js uid().
        $js .= 'window.KEPIXEL_WC_EVENT_ID=window.KEPIXEL_WC_EVENT_ID||function(){var c=window.crypto,h="";if(c&&typeof c.randomUUID==="function"){h=c.randomUUID().replace(/-/g,"");}else if(c&&typeof c.getRandomValues==="function"){var b=new Uint8Array(16);c.getRandomValues(b);for(var i=0;i<b.length;i++){h+=(b[i]<16?"0":"")+b[i].toString(16);}}else{h=Date.now().toString(16)+Math.random().toString(16).slice(2)+Math.random().toString(16).slice(2);}return "evt_"+(h+"00000000000000000000000000000000").slice(0,32);};';
        // Late merge of attribution/user_data/session_id/cookies happens in
        // KEPIXEL_WC_EMIT. Those come from tracker.js, which a cache/optimizer
        // (LiteSpeed "JS combine", seen on enayacare.com 14/12) can move into
        // a bundle that runs AFTER this inline script: every page_view then
        // left without session_id (Visits 0) or attribution. So when
        // tracker.js is not loaded yet, events wait in KEPIXEL_WC_PENDING;
        // tracker.js flushes them as soon as its helpers exist, and a 3 s
        // fallback flushes them anyway if it never loads. The per-view
        // event_id is still minted here, once per view.
        $js .= 'window.KEPIXEL_WC_EMIT=window.KEPIXEL_WC_EMIT||function(e){if(!e.attribution&&window.KEPIXEL_WC_ATTRIBUTION&&typeof window.KEPIXEL_WC_ATTRIBUTION.get==="function"){e.attribution=window.KEPIXEL_WC_ATTRIBUTION.get();}if(window.KEPIXEL_WC_USER_DATA&&typeof window.KEPIXEL_WC_USER_DATA.get==="function"){var u=window.KEPIXEL_WC_USER_DATA.get();if(u&&Object.keys(u).length){e.user_data=Object.assign({},e.user_data||{},u);}}if(!e.session_id&&window.KEPIXEL_WC_SESSION&&typeof window.KEPIXEL_WC_SESSION.get==="function"){var s=window.KEPIXEL_WC_SESSION.get();if(s&&s.session_id){e.session_id=s.session_id;}}if(window.KEPIXEL_WC_COOKIES&&typeof window.KEPIXEL_WC_COOKIES.get==="function"){var c=window.KEPIXEL_WC_COOKIES.get();if(c&&Object.keys(c).length){e.cookies=Object.assign({},e.cookies||{},c);}}window.dataLayer.push({ecommerce:null});window.dataLayer.push(e);};';
        // 2.3.11 once per order. An event carrying ONCE_MARKER is skipped when
        // this browser already sent it. Otherwise it is registered by
        // event_id, and the order is marked only when the KePixel relay
        // transport (window.kepixelSendEvent, injected by the KePixel Event
        // Relay tag) really took it: its delivery callback says accepted
        // (transport 2.x/3.x), or it returned true (1.x, no callback). A tag
        // held back by consent, a blocked GTM or a failed request never
        // calls it, so nothing is marked and the next real view still sends.
        // Marking = remember in this browser + a beacon to the site, which
        // sets the order flag (second device, cleared browser).
        $js .= 'window.KEPIXEL_WC_ONCE_PENDING=window.KEPIXEL_WC_ONCE_PENDING||{};';
        $js .= 'window.KEPIXEL_WC_ONCE_SEEN=window.KEPIXEL_WC_ONCE_SEEN||function(k){try{return !!(window.localStorage&&window.localStorage.getItem("kepixel_once:"+k));}catch(x){return false;}};';
        $js .= 'window.KEPIXEL_WC_ONCE_ACK=window.KEPIXEL_WC_ONCE_ACK||function(o){if(!o||o.done){return;}o.done=true;try{if(window.localStorage){window.localStorage.setItem("kepixel_once:"+o.k,String(Date.now()));}}catch(x){}if(!o.u){return;}var u=o.u+(o.u.indexOf("?")===-1?"?":"&")+"order_id="+encodeURIComponent(o.o)+"&key="+encodeURIComponent(o.y);try{var n=window.navigator;if(n&&typeof n.sendBeacon==="function"&&n.sendBeacon(u)){return;}if(typeof window.fetch==="function"){window.fetch(u,{method:"POST",keepalive:true,credentials:"omit"});}}catch(x){}};';
        $js .= '(function(w){if(w.__kepixelOnceHook){return;}w.__kepixelOnceHook=true;function wrap(fn){if(typeof fn!=="function"||fn.__kepixelOnce){return fn;}var g=function(env,url,path,cb){var o=env&&typeof env==="object"?w.KEPIXEL_WC_ONCE_PENDING[String(env.event_id||"")]:null;if(!o){return fn.apply(this,arguments);}var withCb=fn.length>=4||!!fn["__kpxVersion"];if(withCb){return fn.call(this,env,url,path,function(p){if(p&&p.accepted===true){w.KEPIXEL_WC_ONCE_ACK(o);}if(typeof cb==="function"){cb(p);}});}return fn.apply(this,arguments);};g.__kepixelOnce=true;if(fn["__kpxVersion"]){g["__kpxVersion"]=fn["__kpxVersion"];}return g;}var cur=wrap(w.kepixelSendEvent);try{Object.defineProperty(w,"kepixelSendEvent",{configurable:true,enumerable:true,get:function(){return cur;},set:function(v){cur=wrap(v);}});}catch(x){}})(window);';
        $js .= 'window.KEPIXEL_WC_PENDING=window.KEPIXEL_WC_PENDING||[];';
        $js .= 'window.KEPIXEL_WC_FLUSH=window.KEPIXEL_WC_FLUSH||function(){var q=window.KEPIXEL_WC_PENDING||[];window.KEPIXEL_WC_PENDING=[];for(var i=0;i<q.length;i++){window.KEPIXEL_WC_EMIT(q[i]);}};';
        foreach ($events as $event) {
            $js .= '(function(e){var o=e.' . self::ONCE_MARKER . ';delete e.' . self::ONCE_MARKER . ';if(o){if(window.KEPIXEL_WC_ONCE_SEEN(o.k)){return;}window.KEPIXEL_WC_ONCE_PENDING[String(e.event_id||"")]=o;}if(e.' . Kepixel_WC_Data::PER_VIEW_ID_MARKER . '===true){var id=window.KEPIXEL_WC_EVENT_ID();e.event_id=id;if(e.kepixel&&typeof e.kepixel==="object"){e.kepixel.event_id=id;}}delete e.' . Kepixel_WC_Data::PER_VIEW_ID_MARKER . ';if(window.KEPIXEL_WC_SESSION){window.KEPIXEL_WC_EMIT(e);}else{window.KEPIXEL_WC_PENDING.push(e);}})(' . wp_json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ');';
        }
        $js .= 'if(window.KEPIXEL_WC_PENDING.length){setTimeout(window.KEPIXEL_WC_FLUSH,3000);}';
        // JSON_HEX_TAG: a product/customer name containing "</script>" can
        // never close the inline script (\u003C is decoded back by JS).
        echo "\n<!-- KePixel page events v2.2.0 -->\n";
        wp_print_inline_script_tag($js, ['data-kpx-events' => 'v2.2.0']);
        echo "<!-- End KePixel page events v2.2.0 -->\n";
    }

    public function loop_button_data(array $args, $product): array {
        if (!$product instanceof WC_Product) return $args;
        $args['attributes'] = isset($args['attributes']) && is_array($args['attributes']) ? $args['attributes'] : [];
        $args['attributes']['data-kpx-item'] = wp_json_encode(Kepixel_WC_Data::item($product));
        $args['attributes']['data-kpx-list-name'] = is_product_category() ? single_term_title('', false) : 'Product list';
        return $args;
    }

    public function single_product_data(): void {
        global $product;
        if (!$product instanceof WC_Product) return;
        wp_print_inline_script_tag((string) wp_json_encode(Kepixel_WC_Data::item($product), JSON_HEX_TAG | JSON_HEX_AMP), ['type' => 'application/json', 'class' => 'kpx-product-data']);
    }

    public function remove_link_data(string $link, string $cart_item_key): string {
        if (!function_exists('WC') || !WC()->cart) return $link;
        $row = WC()->cart->get_cart_item($cart_item_key);
        $product = $row['data'] ?? null;
        if (!$product instanceof WC_Product) return $link;
        $json = esc_attr(wp_json_encode(Kepixel_WC_Data::item($product, (int) ($row['quantity'] ?? 1))));
        return preg_replace('/<a\s/', '<a data-kpx-item="' . $json . '" ', $link, 1) ?: $link;
    }

    /** True when this order's purchase was already sent (browser report
     *  or server-channel delivery, which shares the same event_id). */
    public static function purchase_already_sent(WC_Order $order): bool {
        $browser = $order->get_meta(self::BROWSER_PURCHASE_META, true);
        if ($browser !== '' && $browser !== null && $browser !== false) return true;
        return Kepixel_WC_Server_Events::purchase_delivered($order);
    }

    /** Browser-side once-per-order data for one event (removed before the
     *  dataLayer push). Only the order (number) and its own order key, which
     *  the buyer already has in the thank-you URL, are exposed. */
    private static function once_marker(WC_Order $order, string $kind = 'purchase'): array {
        $marker = [
            'k' => $kind . ':' . Kepixel_WC_Settings::all()['site_id'] . ':' . $order->get_id(),
        ];
        // Only the purchase reports back to the site; booking_confirmed rides
        // on the same order flag (purchase_already_sent skips both).
        if ($kind === 'purchase') {
            $marker['u'] = esc_url_raw(rest_url(self::REST_NAMESPACE . self::REST_PURCHASE_FIRED));
            $marker['o'] = (string) $order->get_id();
            $marker['y'] = (string) $order->get_order_key();
        }
        return [self::ONCE_MARKER => $marker];
    }

    public static function register_rest_routes(): void {
        register_rest_route(self::REST_NAMESPACE, self::REST_PURCHASE_FIRED, [
            'methods' => 'POST',
            // Public on purpose (a guest buyer has no login): the request
            // must carry the order's own secret order key.
            'permission_callback' => '__return_true',
            'args' => [
                'order_id' => ['required' => true, 'sanitize_callback' => 'absint'],
                'key' => ['required' => true, 'sanitize_callback' => 'sanitize_text_field'],
            ],
            'callback' => static function ($request) {
                $status = self::mark_purchase_fired((int) $request->get_param('order_id'), (string) $request->get_param('key'));
                return new WP_REST_Response(null, $status);
            },
        ]);
    }

    /** 204 = flagged (or already flagged), 404 = no such order or wrong key.
     *  Never reveals which of the two. */
    public static function mark_purchase_fired(int $order_id, string $key): int {
        // WooCommerce order keys are wc_order_<random>: anything not shaped
        // like one is refused before any database lookup.
        if ($order_id <= 0 || !preg_match('/^wc_[A-Za-z0-9_]{1,80}$/', $key) || !function_exists('wc_get_order')) return 404;
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order || !hash_equals((string) $order->get_order_key(), $key)) return 404;
        $current = $order->get_meta(self::BROWSER_PURCHASE_META, true);
        if ($current === '' || $current === null || $current === false) {
            $order->update_meta_data(self::BROWSER_PURCHASE_META, (string) time());
            $order->save_meta_data();
        }
        return 204;
    }

    private function can_expose_order(WC_Order $order): bool {
        if (current_user_can('manage_woocommerce')) return true;
        $customer_id = (int) $order->get_customer_id();
        if ($customer_id > 0 && is_user_logged_in() && $customer_id === get_current_user_id()) return true;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce's own order-key URL parameter (same check WooCommerce does on the thank-you page), sanitized by wc_clean() and only compared with hash_equals().
        $provided_key = isset($_GET['key']) ? wc_clean(wp_unslash((string) $_GET['key'])) : '';
        return $provided_key !== '' && hash_equals((string) $order->get_order_key(), $provided_key);
    }

    private function order_has_booking(WC_Order $order): bool {
        foreach ($order->get_items('line_item') as $line) {
            $product = $line->get_product();
            if ($product instanceof WC_Product && $product->is_type('booking')) return true;
            foreach ($line->get_meta_data() as $meta) {
                $key = strtolower((string) $meta->key);
                if (str_contains($key, 'booking') || str_contains($key, 'appointment')) return true;
            }
        }
        return false;
    }

    public function mark_login(string $user_login, WP_User $user): void {
        update_user_meta($user->ID, '_kepixel_emit_login_v21', bin2hex(random_bytes(8)));
    }

    public function mark_signup(int $user_id): void {
        update_user_meta($user_id, '_kepixel_emit_signup_v21', '1');
    }
}
