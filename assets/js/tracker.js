(function (w, d, $) {
  'use strict';
  var cfg = w.KEPIXEL_WC || {};
  var features = cfg.features || {};
  w.dataLayer = w.dataLayer || [];
  var recent = {};
  var pendingForms = typeof WeakMap === 'function' ? new WeakMap() : null;
  var liveUserData = {};
  var DOCTOR_REG_PENDING_KEY = '__kpx_doctor_registration_pending_v1';
  var DOCTOR_REG_EMITTED_KEY = '__kpx_doctor_registration_emitted_v1';
  var DOCTOR_REG_TTL_MS = 60 * 60 * 1000;

  var ATTR_STORAGE_KEY = '__kpx_attribution_v1';
  var ATTR_COOKIE_KEY = 'kpx_attribution_v1';
  var ORDER_ATTR_COOKIE_KEY = 'kpx_order_attribution_v1';
  var ATTR_TTL_MS = 90 * 24 * 60 * 60 * 1000;
  var ATTR_FIELDS = [
    'gclid',
    'gbraid',
    'wbraid',
    'fbclid',
    'ttclid',
    'sc_click_id',
    'li_fat_id',
    'utm_source',
    'utm_medium',
    'utm_campaign',
    'utm_adset',
    'utm_content',
    'utm_term'
  ];
  // Extended click ids (Microsoft, X, Pinterest, Reddit, Snapchat cookie),
  // ONLY when features.extended_click_ids is on. Off = the stored touches and
  // every payload are exactly as before. On: they join the stored touches
  // and are sent as a separate top-level `click_ids` object, never in
  // `attribution` (the KePixel Data Client rejects the whole event for an
  // unknown key, so the site's Data Client must accept click_ids first).
  var EXTENDED = features.extended_click_ids === true;
  var EXTENDED_URL_FIELDS = ['msclkid', 'twclid', 'epik', 'rdt_cid'];
  var EXTENDED_CLICK_IDS = EXTENDED_URL_FIELDS.concat(['scid', 'rdt_uuid']);
  var TOUCH_FIELDS = EXTENDED ? ATTR_FIELDS.concat(EXTENDED_URL_FIELDS) : ATTR_FIELDS;

  function clean(value, max) {
    if (value === undefined || value === null) return '';
    value = String(value).replace(/\s+/g, ' ').trim();
    return value ? value.slice(0, max || 512) : '';
  }
  function cleanAttrValue(value) {
    return clean(value, 512);
  }
  function readCookie(name) {
    try {
      var target = name + '=',
        parts = (d.cookie || '').split(';');
      for (var i = 0; i < parts.length; i++) {
        var part = parts[i].trim();
        if (part.indexOf(target) === 0) return decodeURIComponent(part.slice(target.length));
      }
    } catch (e) {}
    return '';
  }
  function writeCookie(name, value) {
    try {
      d.cookie =
        name +
        '=' +
        encodeURIComponent(value) +
        '; Max-Age=' +
        90 * 24 * 60 * 60 +
        '; Path=/; SameSite=Lax; Secure';
    } catch (e) {}
  }
  function randomDigits() {
    try {
      if (w.crypto && typeof w.crypto.getRandomValues === 'function') {
        var values = new Uint32Array(1);
        w.crypto.getRandomValues(values);
        return String(values[0]);
      }
    } catch (e) {}
    return String(Math.floor(Math.random() * 10000000000));
  }
  function ensureFbp(value) {
    value = cleanAttrValue(value);
    if (!value) value = 'fb.1.' + Date.now() + '.' + randomDigits();
    if (readCookie('_fbp') !== value) writeCookie('_fbp', value);
    return value;
  }
  function ensureFbc(fbclid, value) {
    fbclid = cleanAttrValue(fbclid);
    value = cleanAttrValue(value);
    if (fbclid) {
      var suffix = '.' + fbclid;
      if (!value || value.slice(-suffix.length) !== suffix) value = 'fb.1.' + Date.now() + '.' + fbclid;
    }
    if (value && readCookie('_fbc') !== value) writeCookie('_fbc', value);
    return value;
  }
  function safeStorageGet() {
    try {
      var raw = w.localStorage.getItem(ATTR_STORAGE_KEY);
      if (!raw) return null;
      var parsed = JSON.parse(raw);
      if (!parsed || typeof parsed !== 'object') return null;
      if (!parsed.updated_at || Date.now() - parsed.updated_at > ATTR_TTL_MS) {
        w.localStorage.removeItem(ATTR_STORAGE_KEY);
        return null;
      }
      return parsed;
    } catch (e) {
      return null;
    }
  }
  function compactTouch(value) {
    value = value && typeof value === 'object' ? value : {};
    var out = {},
      limits = {
        gclid: 512,
        gbraid: 512,
        wbraid: 512,
        fbclid: 512,
        fbc: 512,
        fbp: 255,
        ttclid: 512,
        ttp: 255,
        sc_click_id: 512,
        li_fat_id: 512,
        msclkid: 512,
        twclid: 512,
        epik: 512,
        rdt_cid: 512,
        scid: 255,
        rdt_uuid: 255,
        utm_source: 120,
        utm_medium: 120,
        utm_campaign: 300,
        utm_adset: 300,
        utm_content: 300,
        utm_term: 200,
        landing_page: 768,
        referrer: 768
      };
    Object.keys(limits).forEach(function (key) {
      var v = clean(value[key], limits[key]);
      if (v) out[key] = v;
    });
    if (value.captured_at && isFinite(Number(value.captured_at)))
      out.captured_at = Math.floor(Number(value.captured_at));
    return out;
  }
  function encodedJsonLength(value) {
    try {
      return encodeURIComponent(JSON.stringify(value)).length;
    } catch (e) {
      return 999999;
    }
  }
  function compactOrderAttribution(value) {
    var snapshot = {
      version: '1.0',
      first_touch: compactTouch(value && value.first_touch),
      last_touch: compactTouch(value && value.last_touch),
      updated_at: (value && value.updated_at) || Date.now()
    };
    if (encodedJsonLength(snapshot) > 3500) {
      delete snapshot.first_touch.landing_page;
      delete snapshot.first_touch.referrer;
      delete snapshot.last_touch.landing_page;
      delete snapshot.last_touch.referrer;
    }
    if (encodedJsonLength(snapshot) > 3500) {
      ['utm_campaign', 'utm_adset', 'utm_content', 'utm_term'].forEach(function (key) {
        if (snapshot.first_touch[key]) snapshot.first_touch[key] = clean(snapshot.first_touch[key], 80);
        if (snapshot.last_touch[key]) snapshot.last_touch[key] = clean(snapshot.last_touch[key], 80);
      });
    }
    if (encodedJsonLength(snapshot) > 3500) {
      [
        'fbp',
        'fbc',
        'ttp',
        'gclid',
        'gbraid',
        'wbraid',
        'ttclid',
        'sc_click_id',
        'li_fat_id',
        'msclkid',
        'twclid',
        'epik',
        'rdt_cid',
        'scid',
        'rdt_uuid'
      ].forEach(
        function (key) {
          if (snapshot.first_touch[key] && snapshot.first_touch[key] === snapshot.last_touch[key])
            delete snapshot.first_touch[key];
        }
      );
    }
    if (encodedJsonLength(snapshot) > 3500) {
      ['utm_campaign', 'utm_adset', 'utm_content', 'utm_term'].forEach(function (key) {
        if (snapshot.first_touch[key]) snapshot.first_touch[key] = clean(snapshot.first_touch[key], 40);
        if (snapshot.last_touch[key]) snapshot.last_touch[key] = clean(snapshot.last_touch[key], 40);
      });
    }
    if (encodedJsonLength(snapshot) > 3500) {
      [
        'scid',
        'rdt_uuid',
        'epik',
        'rdt_cid',
        'twclid',
        'msclkid',
        'ttp',
        'li_fat_id',
        'sc_click_id',
        'ttclid',
        'wbraid',
        'gbraid'
      ].forEach(function (key) {
        delete snapshot.first_touch[key];
        delete snapshot.last_touch[key];
      });
    }
    return encodedJsonLength(snapshot) <= 3800 ? snapshot : null;
  }
  function safeStorageSet(value) {
    var raw = '';
    try {
      raw = JSON.stringify(value);
      w.localStorage.setItem(ATTR_STORAGE_KEY, raw);
    } catch (e) {}
    try {
      if (raw && encodeURIComponent(raw).length <= 3800)
        d.cookie =
          ATTR_COOKIE_KEY +
          '=' +
          encodeURIComponent(raw) +
          '; Max-Age=' +
          90 * 24 * 60 * 60 +
          '; Path=/; SameSite=Lax; Secure';
    } catch (e) {}
    try {
      var orderSnapshot = compactOrderAttribution(value);
      if (orderSnapshot) writeCookie(ORDER_ATTR_COOKIE_KEY, JSON.stringify(orderSnapshot));
    } catch (e) {}
  }
  function cookieFallback() {
    try {
      var raw = readCookie(ATTR_COOKIE_KEY);
      if (!raw) return null;
      var parsed = JSON.parse(raw);
      if (!parsed || typeof parsed !== 'object') return null;
      if (!parsed.updated_at || Date.now() - parsed.updated_at > ATTR_TTL_MS) return null;
      return parsed;
    } catch (e) {
      return null;
    }
  }
  function externalReferrer() {
    try {
      if (!d.referrer) return '';
      var ref = new URL(d.referrer, w.location.href);
      return ref.hostname && ref.hostname !== w.location.hostname ? ref.href : '';
    } catch (e) {
      return '';
    }
  }
  function buildTouch(stored) {
    var touch = {
      captured_at: Date.now(),
      landing_page: cleanAttrValue(w.location.href),
      referrer: cleanAttrValue(externalReferrer())
    };
    try {
      var url = new URL(w.location.href);
      TOUCH_FIELDS.forEach(function (name) {
        var value = cleanAttrValue(url.searchParams.get(name));
        if (value) touch[name] = value;
      });
      var snapClickId = cleanAttrValue(
        url.searchParams.get('ScCid') || url.searchParams.get('scclid') || url.searchParams.get('sc_click_id')
      );
      if (snapClickId) touch.sc_click_id = snapClickId;
    } catch (e) {}
    var last = (stored && stored.last_touch) || {},
      first = (stored && stored.first_touch) || {};
    var fbp = ensureFbp(readCookie('_fbp') || last.fbp || first.fbp);
    var fbc = ensureFbc(touch.fbclid, readCookie('_fbc') || last.fbc || first.fbc);
    var ttp = cleanAttrValue(readCookie('_ttp'));
    var liCookie = cleanAttrValue(readCookie('li_fat_id'));
    if (fbp) touch.fbp = fbp;
    if (fbc) touch.fbc = fbc;
    if (ttp) touch.ttp = ttp;
    if (EXTENDED) {
      var scid = clean(readCookie('_scid'), 255);
      var rdtUuid = clean(readCookie('_rdt_uuid'), 255);
      if (scid) touch.scid = scid;
      if (rdtUuid) touch.rdt_uuid = rdtUuid;
    }
    if (!touch.li_fat_id && liCookie) touch.li_fat_id = liCookie;
    return touch;
  }
  // Platform cookies that only fill a missing id; never a new campaign touch.
  function cookieOnlyIds() {
    if (!EXTENDED) return {};
    var out = {},
      epik = cleanAttrValue(readCookie('_epik')),
      uet = cleanAttrValue(readCookie('_uetmsclkid'));
    if (epik) out.epik = epik;
    if (uet) out.msclkid = uet.indexOf('_uet') === 0 ? uet.slice(4) : uet;
    return out;
  }
  // Sites that are never where a visit came from: payment pages (a shopper
  // coming back from paying) and sign-in pages. Same list as IGNORE in
  // packages/domain/src/traffic-source.js; a test keeps the copies equal.
  var NOT_A_SOURCE = [
    'tap.company', 'checkout.com', 'paymob.com', 'hyperpay.com', 'oppwa.com', 'tabby.ai', 'tamara.co',
    'stripe.com', 'paypal.com', 'moyasar.com', 'myfatoorah.com', 'payfort.com', 'paytabs.com', 'telr.com',
    'urway', 'geidea.net', 'kashier.io', 'fawry', 'noonpayments.com', 'stcpay.com.sa', 'sadad', 'mada.com.sa',
    'amazonpay', 'payments.amazon', 'apple.com', 'applepay', 'klarna.com', 'afterpay.com', 'postpay.io',
    'valu.com.eg', 'paysky.io', 'checkout.shopify.com', 'shop.app', 'shopify.com', 'salla.sa', 'salla.network',
    'zid.sa', 'zid.store', 'mastercard', 'visa.com', 'cardinalcommerce.com', '3dsecure', 'arcot.com',
    'accounts.google.com', 'appleid.apple.com', 'nafath'
  ];
  function siteRoot(host) {
    var parts = host.split('.');
    if (parts.length <= 2) return host;
    var tail = parts.slice(-2).join('.');
    return /^(com|co|net|org|gov|edu|ac)\.[a-z]{2}$/.test(tail) ? parts.slice(-3).join('.') : tail;
  }
  // True when the referrer is another site that can have sent this visit:
  // not this site (or a subdomain of it), not a payment or sign-in page.
  function isSourceReferrer(referrer) {
    var host, own;
    try {
      host = new URL(referrer).hostname.toLowerCase().replace(/^www\./, '');
      own = new URL(w.location.href).hostname.toLowerCase().replace(/^www\./, '');
    } catch (e) {
      return false;
    }
    if (!host || host === own || siteRoot(host) === siteRoot(own)) return false;
    for (var i = 0; i < NOT_A_SOURCE.length; i++) {
      var name = NOT_A_SOURCE[i];
      if (name.indexOf('.') < 0) {
        if (host.indexOf(name) >= 0) return false;
      } else if (host === name || host.slice(-(name.length + 1)) === '.' + name) return false;
    }
    return true;
  }
  function hasCampaignSignal(touch) {
    if (!touch || typeof touch !== 'object') return false;
    for (var i = 0; i < TOUCH_FIELDS.length; i++) {
      if (touch[TOUCH_FIELDS[i]]) return true;
    }
    return isSourceReferrer(touch.referrer);
  }
  function captureAttribution() {
    var stored = safeStorageGet() || cookieFallback() || {},
      touch = buildTouch(stored),
      now = Date.now();
    if (!stored.first_touch) stored.first_touch = touch;
    if (hasCampaignSignal(touch) || !stored.last_touch) stored.last_touch = touch;
    else {
      stored.last_touch = stored.last_touch || touch;
      var refresh = ['fbp', 'fbc', 'ttp', 'li_fat_id'];
      if (EXTENDED) refresh = refresh.concat(['scid', 'rdt_uuid']);
      refresh.forEach(function (key) {
        if (touch[key]) stored.last_touch[key] = touch[key];
      });
    }
    var fill = cookieOnlyIds();
    Object.keys(fill).forEach(function (key) {
      if (fill[key] && !stored.last_touch[key]) stored.last_touch[key] = fill[key];
    });
    stored.updated_at = now;
    safeStorageSet(stored);
    return stored;
  }
  function attributionPayload() {
    var stored = captureAttribution(),
      last = stored.last_touch || {},
      payload = { first_touch: stored.first_touch || {}, last_touch: last };
    [
      'gclid',
      'gbraid',
      'wbraid',
      'fbclid',
      'fbc',
      'fbp',
      'ttclid',
      'ttp',
      'sc_click_id',
      'li_fat_id',
      'utm_source',
      'utm_medium',
      'utm_campaign',
      'utm_adset',
      'utm_content',
      'utm_term',
      'landing_page',
      'referrer'
    ].forEach(function (key) {
      var value = cleanAttrValue(last[key]);
      if (value) payload[key] = value;
    });
    return payload;
  }
  // EXTENDED_CLICK_IDS of the current last touch, canonical names (or null).
  function extendedClickIds() {
    var stored = safeStorageGet() || cookieFallback() || {},
      last = stored.last_touch || {},
      out = {};
    EXTENDED_CLICK_IDS.forEach(function (key) {
      var value = clean(last[key], 500);
      if (value) out[key] = value;
    });
    return Object.keys(out).length ? out : null;
  }
  w.KEPIXEL_WC_ATTRIBUTION = {
    capture: captureAttribution,
    get: attributionPayload,
    clickIds: extendedClickIds,
    storage_key: ATTR_STORAGE_KEY,
    version: '1.2'
  };
  captureAttribution();

  var SESSION_STORAGE_KEY = '__kpx_session_v1';
  var SESSION_COOKIE_KEY = 'kpx_session_v1';
  var SESSION_TTL_MS = 30 * 60 * 1000;
  function validSessionState(parsed) {
    return !!(
      parsed &&
      typeof parsed === 'object' &&
      typeof parsed.session_id === 'string' &&
      parsed.session_id &&
      parsed.last_activity
    );
  }
  function sessionStorageGet() {
    try {
      var raw = w.localStorage.getItem(SESSION_STORAGE_KEY);
      if (!raw) return null;
      var parsed = JSON.parse(raw);
      if (!validSessionState(parsed)) return null;
      if (Date.now() - parsed.last_activity > SESSION_TTL_MS) {
        w.localStorage.removeItem(SESSION_STORAGE_KEY);
        return null;
      }
      return parsed;
    } catch (e) {
      return null;
    }
  }
  function sessionStorageSet(value) {
    try {
      w.localStorage.setItem(SESSION_STORAGE_KEY, JSON.stringify(value));
    } catch (e) {}
    try {
      d.cookie =
        SESSION_COOKIE_KEY +
        '=' +
        encodeURIComponent(JSON.stringify(value)) +
        '; Max-Age=' +
        30 * 60 +
        '; Path=/; SameSite=Lax; Secure';
    } catch (e) {}
  }
  function sessionCookieFallback() {
    try {
      var raw = readCookie(SESSION_COOKIE_KEY);
      if (!raw) return null;
      var parsed = JSON.parse(raw);
      if (!validSessionState(parsed)) return null;
      if (Date.now() - parsed.last_activity > SESSION_TTL_MS) return null;
      return parsed;
    } catch (e) {
      return null;
    }
  }
  function captureSession() {
    var stored = sessionStorageGet() || sessionCookieFallback(),
      now = Date.now();
    if (!validSessionState(stored) || now - stored.last_activity > SESSION_TTL_MS) {
      stored = { session_id: 'ses_' + uid(), last_activity: now };
    } else {
      stored.last_activity = now;
    }
    sessionStorageSet(stored);
    return stored;
  }
  function sessionPayload() {
    var stored = captureSession();
    return { session_id: clean(stored.session_id, 256) };
  }
  w.KEPIXEL_WC_SESSION = {
    capture: captureSession,
    get: sessionPayload,
    storage_key: SESSION_STORAGE_KEY,
    version: '1.0'
  };
  captureSession();

  // #394 (Kepixel-OS shared/GTM_ARCHITECTURE.md §16): GA4's own Measurement
  // Protocol client_id lives in the browser's first-party _ga cookie, which
  // the server-side tagging host (sgtm.kepixel.online, not a CNAME on the
  // customer's own domain) can never see directly -- the browser only ever
  // sends _ga to the customer's own origin. Read it here (same-origin, same
  // as every other identity cookie this file already reads) and forward it
  // explicitly under the canonical event's generic `cookies` field, exactly
  // like _fbp/_fbc are forwarded under `attribution` today. The raw cookie
  // value is sent as-is (no "GA<version>.<domainDepth>." prefix stripping --
  // that normalization is the server-side destination template's job, kept
  // in one place per the architecture doc).
  //
  // No consent gate is applied here: as of this change, this plugin has no
  // consent/CMP signal anywhere (no `cfg.consent`, no analytics_storage/
  // ad_storage check for _fbp/_fbc either -- confirmed by reading the whole
  // file; ensureFbp()/ensureFbc() above read/write their cookies
  // unconditionally). This mirrors that exact, already-shipped pattern
  // rather than inventing a new, unreviewed client-side consent mechanism.
  // Real consent enforcement for this field happens downstream: the Web GTM
  // "KePixel Event Relay" tag reports real Consent Mode state via
  // isConsentGranted(), and the GA4 destination's own contract check
  // (destinations/ga4/src/contract.js's evaluateGa4Consent) refuses to send
  // without analytics_storage:granted. Flagged as a known platform-wide gap
  // (not solved here) rather than silently papered over.
  function cookiesPayload() {
    var out = {},
      ga = cleanAttrValue(readCookie('_ga'));
    if (ga) out._ga = ga;
    return out;
  }
  w.KEPIXEL_WC_COOKIES = { get: cookiesPayload, version: '1.0' };

  function uid() {
    if (w.crypto && typeof w.crypto.randomUUID === 'function')
      return w.crypto.randomUUID().replace(/-/g, '').slice(0, 32);
    return (
      Date.now().toString(16) +
      Math.random().toString(16).slice(2) +
      '00000000000000000000000000000000'
    ).slice(0, 32);
  }
  function parse(raw) {
    try {
      return typeof raw === 'string' ? JSON.parse(raw) : raw || null;
    } catch (e) {
      return null;
    }
  }
  function number(v) {
    v = parseFloat(v);
    return isFinite(v) ? v : 0;
  }
  function normalizePhone(value) {
    var raw = clean(value, 40),
      plus = raw.charAt(0) === '+',
      digits = raw.replace(/\D/g, '');
    if (digits.length < 7 || digits.length > 15) return '';
    return (plus ? '+' : '') + digits;
  }
  function normalizeEmail(value) {
    value = clean(value, 254).toLowerCase();
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value) ? value : '';
  }
  function safeUrl(raw, stripQuery) {
    try {
      var u = new URL(raw || '', w.location.href);
      if (stripQuery) {
        u.search = '';
        u.hash = '';
      }
      return u.toString().slice(0, 1024);
    } catch (e) {
      return '';
    }
  }
  function textOf(node) {
    return clean(
      node &&
        (node.innerText ||
          node.textContent ||
          node.value ||
          (node.getAttribute && node.getAttribute('aria-label'))),
      180
    );
  }
  function pageData() {
    return {
      location: safeUrl(w.location.href, false),
      title: clean(d.title, 300),
      referrer: safeUrl(d.referrer, false)
    };
  }
  function normalize(item) {
    item = item && typeof item === 'object' ? item : {};
    var out = {
      item_id: String(item.item_id || ''),
      item_name: String(item.item_name || 'Product'),
      price: number(item.price),
      quantity: Math.max(1, parseInt(item.quantity || 1, 10) || 1)
    };
    [
      'item_brand',
      'item_category',
      'item_category2',
      'item_category3',
      'item_category4',
      'item_category5',
      'item_variant',
      'image_url',
      'index'
    ].forEach(function (k) {
      if (item[k] !== undefined && item[k] !== null && item[k] !== '') out[k] = item[k];
    });
    return out;
  }
  function sanitizeUserData(input) {
    input = input && typeof input === 'object' ? input : {};
    var out = {};
    var email = normalizeEmail(input.email || input.billing_email || input.user_email);
    if (email) out.email = email;
    var phone = normalizePhone(input.phone || input.billing_phone || input.mobile || input.tel);
    if (phone) out.phone = phone;
    var map = {
      customer_id: 'customer_id',
      first_name: 'first_name',
      last_name: 'last_name',
      company: 'company',
      billing_city: 'billing_city',
      billing_state: 'billing_state',
      billing_postcode: 'billing_postcode',
      billing_country: 'billing_country'
    };
    Object.keys(map).forEach(function (k) {
      var v = clean(input[k], 160);
      if (v) out[map[k]] = v;
    });
    return out;
  }
  function mergeUserData(a, b) {
    var out = sanitizeUserData(a);
    var extra = sanitizeUserData(b);
    Object.keys(extra).forEach(function (k) {
      out[k] = extra[k];
    });
    return out;
  }
  // Only these 4 fields are ever allowed to leave the browser as event
  // user_data -- matches services/customer-intelligence-collector's
  // USER_DATA_ALLOWED_KEYS exactly (Mostafa's Batch 2 decision: email +
  // phone + full name, not full billing address). sanitizeUserData/
  // formUserData above still capture company/billing_* locally for any
  // other local use of KEPIXEL_WC_USER_DATA, but none of that may reach the
  // collector -- it fails closed on anything outside this set.
  var COLLECTOR_USER_DATA_KEYS = ['email', 'phone', 'first_name', 'last_name'];
  function rememberUserData(input) {
    liveUserData = mergeUserData(liveUserData, input);
    return liveUserData;
  }
  function currentUserData() {
    return mergeUserData({}, liveUserData);
  }
  function envelope(name, ecommerce, extra) {
    var id = 'evt_' + uid();
    var payload = {
      event: 'kepixel_' + name,
      event_id: id,
      kepixel: Object.assign(
        {
          schema_version: '1.1',
          event_name: name,
          event_id: id,
          channel: 'browser',
          source_type: 'wordpress',
          source_adapter: 'kpx_wordpress_woocommerce_v2',
          source_method: 'KePixel WooCommerce Tracking Plugin',
          source_transport: 'web_gtm_data_layer'
        },
        cfg.identity || {}
      ),
      page: pageData()
    };
    if (ecommerce && Object.keys(ecommerce).length) payload.ecommerce = ecommerce;
    if (w.KEPIXEL_WC_SESSION && typeof w.KEPIXEL_WC_SESSION.get === 'function') {
      var sessionData = w.KEPIXEL_WC_SESSION.get();
      if (sessionData && sessionData.session_id) payload.session_id = sessionData.session_id;
    }
    if (w.KEPIXEL_WC_ATTRIBUTION && typeof w.KEPIXEL_WC_ATTRIBUTION.get === 'function')
      payload.attribution = w.KEPIXEL_WC_ATTRIBUTION.get();
    var canSendClickIds =
      w.KEPIXEL_WC_ATTRIBUTION && typeof w.KEPIXEL_WC_ATTRIBUTION.clickIds === 'function';
    if (EXTENDED && canSendClickIds) {
      var clickIds = w.KEPIXEL_WC_ATTRIBUTION.clickIds();
      if (clickIds) payload.click_ids = clickIds;
    }
    if (w.KEPIXEL_WC_COOKIES && typeof w.KEPIXEL_WC_COOKIES.get === 'function') {
      var cookiesData = w.KEPIXEL_WC_COOKIES.get();
      if (cookiesData && Object.keys(cookiesData).length) payload.cookies = cookiesData;
    }
    extra = extra && typeof extra === 'object' ? extra : {};
    var user = mergeUserData(cfg.user_data || {}, liveUserData);
    user = mergeUserData(user, extra.user_data || {});
    var collectorUser = {};
    COLLECTOR_USER_DATA_KEYS.forEach(function (k) {
      if (user[k]) collectorUser[k] = user[k];
    });
    if (Object.keys(collectorUser).length) payload.user_data = collectorUser;
    Object.keys(extra).forEach(function (k) {
      if (k !== 'user_data') payload[k] = extra[k];
    });
    return payload;
  }
  var WHATSAPP_WIDGET_SELECTOR =
    '#ht-ctc-chat,.ht-ctc-chat,.joinchat__button,.joinchat__open,.wa__button,.qlwapp__button,[data-kpx-whatsapp]';
  // Joinchat and QL WhatsApp can open a small chat box first. That button only
  // opens the box; the send button inside it is the one that opens WhatsApp.
  function opensChatBoxOnly(el) {
    var toggle =
      el.matches && el.matches('.joinchat__button,.qlwapp__button--bubble') && el.closest('.joinchat,.qlwapp');
    return !!(toggle && toggle.querySelector('.joinchat__chatbox,.joinchat__box,.qlwapp__box'));
  }
  // Click to Chat keeps its whole greeting dialog inside the widget. Then only
  // these open WhatsApp: the dialog's send button, once the visitor has opted
  // in where the site asks for it; ticking that opt-in box; and a chat
  // shortcode placed in the greeting text. Any other click opens or closes the
  // dialog, or shows the opt-in box.
  function greetingClickOpensNothing(el, target) {
    if (!el.matches || !el.matches('#ht-ctc-chat,.ht-ctc-chat')) return false;
    if (!el.querySelector('.ht_ctc_chat_greetings_box')) return false;
    if (target.closest('.ht-ctc-sc-chat')) return false;
    var optIn = el.querySelector('#ctc_opt');
    if (optIn && target === optIn) return !optIn.checked;
    if (!target.closest('.ht_ctc_chat_greetings_box_link')) return true;
    return !!(optIn && !optIn.checked && !ctcOptedInBefore());
  }
  function ctcOptedInBefore() {
    try {
      return !!(parse(w.localStorage.getItem('ht_ctc_storage')) || {}).g_optin;
    } catch (e) {
      return false;
    }
  }
  function whatsappWidgetNumber(el) {
    var direct = el.getAttribute && (el.getAttribute('data-number') || el.getAttribute('data-kpx-whatsapp'));
    if (direct) return direct;
    try {
      if (w.ht_ctc_chat_var && w.ht_ctc_chat_var.number) return w.ht_ctc_chat_var.number;
      if (w.joinchat_obj && w.joinchat_obj.settings && w.joinchat_obj.settings.telephone)
        return w.joinchat_obj.settings.telephone;
    } catch (e) {}
    return '';
  }
  function push(name, ecommerce, extra, key, windowMs) {
    key = key || name + ':' + JSON.stringify(ecommerce || {});
    var now = Date.now(),
      ttl = windowMs || 5000;
    if (recent[key] && now - recent[key] < ttl) return;
    recent[key] = now;
    w.dataLayer.push({ ecommerce: null });
    w.dataLayer.push(envelope(name, ecommerce, extra));
  }
  function fromElement(el) {
    var node = el && el.nodeType ? el : null;
    if (!node) return null;
    var raw = node.getAttribute && node.getAttribute('data-kpx-item');
    if (!raw && node.querySelector) {
      var nested = node.querySelector('[data-kpx-item]');
      raw = nested && nested.getAttribute('data-kpx-item');
    }
    if (!raw && node.closest) {
      var holder = node.closest('[data-kpx-item]');
      raw = holder && holder.getAttribute('data-kpx-item');
    }
    var item = parse(raw);
    if (item) return normalize(item);
    var form = node.closest && node.closest('form.cart');
    if (form) {
      var script = form.querySelector('.kpx-product-data') || d.querySelector('.kpx-product-data');
      item = parse(script && script.textContent);
      if (item) {
        item = normalize(item);
        var q = form.querySelector('input.qty');
        if (q) item.quantity = Math.max(1, parseInt(q.value || 1, 10) || 1);
        var variation = form.querySelector('input.variation_id');
        if (variation && variation.value) item.item_variant = String(variation.value);
        return item;
      }
    }
    return null;
  }
  function cartItemsFromDom() {
    var items = [];
    d.querySelectorAll(
      '.woocommerce-cart-form .cart_item,[data-block-name="woocommerce/cart-items-block"] .wc-block-cart-items__row'
    ).forEach(function (row) {
      var item = fromElement(row);
      if (item) items.push(item);
    });
    if (!items.length && cfg.cart && Array.isArray(cfg.cart.items)) items = cfg.cart.items.map(normalize);
    return items;
  }
  function cartValueFromDom() {
    var selectors = [
      '.order-total .woocommerce-Price-amount',
      '.cart_totals .order-total .woocommerce-Price-amount',
      '.wc-block-components-totals-footer-item .wc-block-formatted-money-amount',
      '.wc-block-components-totals-item__value'
    ];
    for (var i = 0; i < selectors.length; i++) {
      var el = d.querySelector(selectors[i]);
      if (el) {
        var n = number(
          String(el.textContent || '')
            .replace(/[^0-9.,-]/g, '')
            .replace(',', '.')
        );
        if (n) return n;
      }
    }
    return cfg.cart ? number(cfg.cart.value) : 0;
  }

  function fieldValue(form, aliases) {
    if (!form || !form.querySelectorAll) return '';
    var controls = form.querySelectorAll('input,select,textarea');
    for (var i = 0; i < controls.length; i++) {
      var el = controls[i],
        type = String(el.type || '').toLowerCase();
      if (
        type === 'password' ||
        type === 'hidden' ||
        type === 'file' ||
        type === 'submit' ||
        type === 'button' ||
        type === 'checkbox' ||
        type === 'radio'
      )
        continue;
      // The input type counts too: builders such as WPForms name fields
      // wpforms[fields][2] with id wpforms-18-field_2, so type="email" /
      // type="tel" is the only hint that the field is the email or phone.
      var key = [
        type === 'email' || type === 'tel' ? type : '',
        el.name,
        el.id,
        el.getAttribute('autocomplete'),
        el.getAttribute('aria-label'),
        el.placeholder
      ]
        .join(' ')
        .toLowerCase();
      for (var j = 0; j < aliases.length; j++) {
        if (key.indexOf(aliases[j]) !== -1) {
          var value = clean(el.value, 254);
          if (value) return value;
        }
      }
    }
    return '';
  }
  function formUserData(form) {
    var full = fieldValue(form, ['full_name', 'fullname', 'your-name', 'name']);
    var first = fieldValue(form, ['first_name', 'firstname', 'given-name', 'billing_first_name']);
    var last = fieldValue(form, ['last_name', 'lastname', 'family-name', 'billing_last_name']);
    if (full && !first) {
      var parts = full.split(' ');
      first = parts.shift() || '';
      last = last || parts.join(' ');
    }
    return sanitizeUserData({
      email: fieldValue(form, ['email', 'e-mail', 'billing_email']),
      phone: fieldValue(form, ['phone', 'mobile', 'telephone', 'tel', 'billing_phone']),
      first_name: first,
      last_name: last,
      company: fieldValue(form, ['company', 'organization', 'organisation']),
      billing_city: fieldValue(form, ['city', 'billing_city']),
      billing_state: fieldValue(form, ['state', 'region', 'province', 'billing_state']),
      billing_postcode: fieldValue(form, ['postcode', 'postal', 'zip', 'billing_postcode']),
      billing_country: fieldValue(form, ['country', 'billing_country'])
    });
  }
  function checkoutRoot() {
    return d.querySelector('form.checkout,.wc-block-checkout,[data-block-name="woocommerce/checkout"]');
  }
  // R55: add_to_cart never carries user_data, and begin_checkout only does
  // for an already-logged-in/returning visitor whose billing session was
  // already populated at page-load time -- a guest's first checkout visit
  // has nothing to send at that point. This keeps capturing identity as the
  // checkout form fills in (unchanged), but now also fires ONE identity-only
  // ping (customer_identified) the first time it becomes non-empty, so the
  // collector can retroactively attach the real, earlier cart timestamp
  // instead of losing the cart entirely. See
  // services/customer-intelligence-collector/src/collector.js's
  // IDENTIFY_ONLY_EVENT_NAME for the server-side half of this fix.
  //
  // 2.3.8: the ping waits until a field is finished. It used to fire on the
  // first keystroke ('input') that made the value look valid, so it often
  // carried a half-typed address ("name@gmail.c") or the first 7 digits of
  // a phone number -- downstream that became a wrong identity. Now only a
  // committed value counts: page load (pre-filled checkout), 'change' (the
  // shopper left the field) and explicit capture() calls. A corrected value
  // may fire once more (one ping per final value, at most
  // IDENTIFY_PING_LIMIT per page).
  //
  // 2.3.10: a phone counts from 9 digits (2.3.8 asked for 10). A Jordanian
  // or Saudi mobile typed without the leading 0 is 9 digits (7XXXXXXXX,
  // 5XXXXXXXX), and a shopper who gave only that number never got a ping.
  // The completed-field timing above still keeps half-typed numbers out.
  var IDENTIFY_PING_LIMIT = 3;
  var IDENTIFY_MIN_PHONE_DIGITS = 9;
  var identifyPingsSent = {},
    identifyPingCount = 0;
  function completeIdentity(user) {
    var phone =
      user.phone && user.phone.replace(/\D/g, '').length >= IDENTIFY_MIN_PHONE_DIGITS ? user.phone : '';
    return { email: user.email || '', phone: phone };
  }
  function maybeSendIdentifyPing() {
    var id = completeIdentity(currentUserData());
    if (!id.email && !id.phone) return;
    var key = id.email + '|' + id.phone;
    if (identifyPingsSent[key] || identifyPingCount >= IDENTIFY_PING_LIMIT) return;
    identifyPingsSent[key] = true;
    identifyPingCount += 1;
    push('customer_identified', {}, {}, 'customer_identified:' + identifyPingCount);
  }
  function captureCheckoutUserData(root, typing) {
    root = root || checkoutRoot();
    if (root) rememberUserData(formUserData(root));
    if (!typing) maybeSendIdentifyPing();
    return currentUserData();
  }
  function checkoutExtra() {
    var user = captureCheckoutUserData();
    return Object.keys(user).length ? { user_data: user } : null;
  }
  function checkoutFieldChanged(event) {
    var target = event && event.target,
      root =
        target &&
        target.closest &&
        target.closest('form.checkout,.wc-block-checkout,[data-block-name="woocommerce/checkout"]');
    // 'input' = still typing: remember the value, never ping on it.
    if (root) captureCheckoutUserData(root, event.type === 'input');
  }
  if (cfg.is_checkout) {
    captureCheckoutUserData();
    d.addEventListener('input', checkoutFieldChanged, true);
    d.addEventListener('change', checkoutFieldChanged, true);
    if (d.readyState === 'loading')
      d.addEventListener(
        'DOMContentLoaded',
        function () {
          captureCheckoutUserData();
        },
        false
      );
  }
  // KEPIXEL_WC_USER_DATA.get() is read directly by class-kepixel-wc-plugin.php's
  // inline dataLayer-push wrapper for every server-rendered event (see
  // print_page_events() -- that path never runs through this file's own
  // envelope()/COLLECTOR_USER_DATA_KEYS filter above), so it must already
  // be scoped here rather than relying on a downstream filter that path
  // doesn't have. .capture's return value is unaffected -- it flows into
  // checkoutExtra()'s extra.user_data, which does still pass through
  // envelope()'s own filter.
  function scopedUserData() {
    var user = currentUserData(),
      out = {};
    COLLECTOR_USER_DATA_KEYS.forEach(function (k) {
      if (user[k]) out[k] = user[k];
    });
    return out;
  }
  w.KEPIXEL_WC_USER_DATA = { capture: captureCheckoutUserData, get: scopedUserData, version: '1.0' };
  // Server-rendered page events that ran before this file (a JS optimizer
  // moved it later) wait in KEPIXEL_WC_PENDING; send them now that the
  // session/attribution/user_data/cookie helpers above exist.
  if (typeof w.KEPIXEL_WC_FLUSH === 'function') w.KEPIXEL_WC_FLUSH();
  function formProvider(form) {
    var marker =
      ((form && form.id) || '') +
      ' ' +
      ((form && form.className) || '') +
      ' ' +
      ((form && form.getAttribute && form.getAttribute('action')) || '');
    marker = String(marker).toLowerCase();
    if (marker.indexOf('wpcf7') !== -1) return 'contact_form_7';
    if (marker.indexOf('elementor-form') !== -1) return 'elementor';
    if (marker.indexOf('wpforms') !== -1) return 'wpforms';
    if (marker.indexOf('gform_') !== -1 || marker.indexOf('gravity') !== -1) return 'gravity_forms';
    if (marker.indexOf('fluent') !== -1) return 'fluent_forms';
    if (marker.indexOf('forminator') !== -1) return 'forminator';
    if (marker.indexOf('hubspot') !== -1 || marker.indexOf('hs-form') !== -1) return 'hubspot';
    return 'generic';
  }
  function formIntent(form) {
    var text =
      ((form && form.id) || '') +
      ' ' +
      ((form && form.className) || '') +
      ' ' +
      ((form && form.getAttribute && form.getAttribute('name')) || '') +
      ' ' +
      ((form && form.getAttribute && form.getAttribute('action')) || '') +
      ' ' +
      textOf(form);
    text = text.toLowerCase();
    if (/subscribe|newsletter|mailchimp|email list|اشتراك|النشرة/.test(text)) return 'subscribe';
    if (/quote|estimate|quotation|rfq|request.?quote|عرض سعر|طلب سعر/.test(text)) return 'request_quote';
    if (/appointment|booking|book now|reserve|schedule|موعد|حجز/.test(text)) return 'appointment_submitted';
    return 'generate_lead';
  }
  function formMeta(form) {
    return {
      form_id: clean((form && form.id) || '', 120),
      form_name: clean((form && form.getAttribute && form.getAttribute('name')) || '', 120),
      form_provider: formProvider(form),
      form_action: safeUrl((form && form.action) || w.location.href, true),
      form_method: clean((form && form.method) || 'get', 20).toLowerCase(),
      form_type: formIntent(form)
    };
  }
  function rememberForm(form) {
    var value = { form: formMeta(form), user_data: formUserData(form), saved_at: Date.now() };
    if (pendingForms && form) pendingForms.set(form, value);
    return value;
  }
  function rememberedForm(form) {
    return (pendingForms && form && pendingForms.get(form)) || rememberForm(form);
  }
  function emitFormSuccess(form, forced) {
    var value = rememberedForm(form),
      name = forced || value.form.form_type || 'generate_lead';
    push(
      name,
      {},
      { form: value.form, user_data: value.user_data, lead_type: name },
      'form-success:' +
        value.form.form_provider +
        ':' +
        (value.form.form_id || value.form.form_name || value.form.form_action),
      10000
    );
  }

  function doctorRegistrationForm(form) {
    if (!form || !form.querySelector) return false;
    var path = clean((w.location && w.location.pathname) || '', 300).toLowerCase();
    var wrapper = form.closest && form.closest('#docregcustomform,#doc-reg-form');
    return !!(
      form.querySelector('#drs_email,[name="drs_email"]') &&
      form.querySelector('#drs_phone,[name="drs_phone"]') &&
      form.querySelector('#drs_username,[name="drs_username"]') &&
      (wrapper || path.indexOf('/doctor-registration') !== -1)
    );
  }
  function doctorControl(form, selector) {
    var el = form && form.querySelector ? form.querySelector(selector) : null;
    return clean(el && el.value, 254);
  }
  function doctorRegistrationUserData(form) {
    var full = doctorControl(form, '#drs_username,[name="drs_username"]'),
      parts = full.split(' '),
      first = parts.shift() || '',
      last = parts.join(' ');
    var countryCode = doctorControl(form, '#drs_country_code,[name="drs_country_code"]'),
      localPhone = doctorControl(form, '#drs_phone,[name="drs_phone"]');
    var phone = '';
    if (localPhone) {
      if (localPhone.charAt(0) === '+') phone = normalizePhone(localPhone);
      else if (countryCode) {
        var codeDigits = countryCode.replace(/\D/g, ''),
          localDigits = localPhone.replace(/\D/g, '');
        phone = normalizePhone('+' + codeDigits + localDigits);
      } else phone = normalizePhone(localPhone);
    }
    return sanitizeUserData({
      email: doctorControl(form, '#drs_email,[name="drs_email"]'),
      phone: phone,
      first_name: first,
      last_name: last,
      company: doctorControl(form, '#drs_company,[name="drs_company"]')
    });
  }
  function doctorRegistrationMeta(form) {
    return {
      form_id: 'doctor_registration',
      form_name: 'Doctor Registration',
      form_provider: 'dawadose_doctor_registration',
      form_action: safeUrl((form && form.action) || w.location.href, true),
      form_method: clean((form && form.method) || 'post', 20).toLowerCase(),
      form_type: 'generate_lead'
    };
  }
  function writeDoctorRegistrationPending(form) {
    if (!w.sessionStorage || !doctorRegistrationForm(form)) return null;
    var value = {
      submission_id: uid(),
      saved_at: Date.now(),
      form: doctorRegistrationMeta(form),
      user_data: doctorRegistrationUserData(form)
    };
    try {
      w.sessionStorage.setItem(DOCTOR_REG_PENDING_KEY, JSON.stringify(value));
    } catch (e) {}
    return value;
  }
  function readDoctorRegistrationPending() {
    if (!w.sessionStorage) return null;
    try {
      var raw = w.sessionStorage.getItem(DOCTOR_REG_PENDING_KEY),
        value = raw ? JSON.parse(raw) : null;
      if (!value || !value.saved_at || Date.now() - value.saved_at > DOCTOR_REG_TTL_MS) {
        w.sessionStorage.removeItem(DOCTOR_REG_PENDING_KEY);
        return null;
      }
      return value;
    } catch (e) {
      return null;
    }
  }
  function doctorRegistrationSucceeded() {
    try {
      return clean(new URL(w.location.href).searchParams.get('dr_reg'), 20).toLowerCase() === 'success';
    } catch (e) {
      return false;
    }
  }
  function emitDoctorRegistrationSuccess() {
    if (!features.forms || !doctorRegistrationSucceeded()) return;
    var pending = readDoctorRegistrationPending();
    if (!pending || !pending.submission_id) return;
    var emitted = '';
    try {
      emitted = w.sessionStorage.getItem(DOCTOR_REG_EMITTED_KEY) || '';
    } catch (e) {}
    if (emitted === pending.submission_id) return;
    push(
      'generate_lead',
      {},
      { form: pending.form || {}, user_data: pending.user_data || {}, lead_type: 'doctor_registration' },
      'doctor-registration-success:' + pending.submission_id,
      60000
    );
    try {
      w.sessionStorage.setItem(DOCTOR_REG_EMITTED_KEY, pending.submission_id);
      w.sessionStorage.removeItem(DOCTOR_REG_PENDING_KEY);
    } catch (e) {}
  }

  // WooCommerce's own forms (update cart, coupon, shipping calculator, track an
  // order, account details, password reset, pay for order, confirm email) and WordPress's comment / product
  // review form are not leads.
  var STORE_FORMS =
    'form.woocommerce-cart-form,form.checkout_coupon,form.woocommerce-form-coupon,form.woocommerce-shipping-calculator,' +
    'form.woocommerce-form-track-order,form.track_order,form.woocommerce-EditAccountForm,form.woocommerce-ResetPassword,' +
    'form.lost_reset_password,form#order_review,form#add_payment_method,form.woocommerce-verify-email,form#commentform';
  function ignoredForm(form) {
    if (!form) return true;
    var marker = ((form.id || '') + ' ' + (form.className || '')).toLowerCase();
    return (
      !!(
        form.matches &&
        form.matches(
          'form.cart,form.checkout,.woocommerce-form-login,.woocommerce-form-register,.search-form,[role="search"],' +
            STORE_FORMS
        )
      ) ||
      !!(form.querySelector && form.querySelector('.woocommerce-address-fields')) || /login|register|search/.test(marker)
    );
  }

  d.addEventListener(
    'submit',
    function (event) {
      if (!features.forms) return;
      var form = event.target;
      if (!form || form.tagName !== 'FORM') return;
      if (doctorRegistrationForm(form)) {
        writeDoctorRegistrationPending(form);
        return;
      }
      if (ignoredForm(form)) return;
      var value = rememberForm(form),
        provider = value.form.form_provider,
        intent = value.form.form_type;
      if (provider !== 'generic') return;
      var eventName = intent === 'generate_lead' ? 'form_submit' : intent;
      push(
        eventName,
        {},
        { form: value.form, user_data: value.user_data, lead_type: intent },
        'form-submit:' + (value.form.form_id || value.form.form_name || value.form.form_action),
        10000
      );
    },
    true
  );

  d.addEventListener(
    'focusin',
    function (event) {
      if (!features.forms) return;
      var form = event.target && event.target.closest && event.target.closest('form');
      if (!form || ignoredForm(form)) return;
      var meta = formMeta(form);
      if (meta.form_type === 'appointment_submitted')
        push(
          'appointment_started',
          {},
          { form: meta, user_data: formUserData(form) },
          'appointment-start:' + (meta.form_id || meta.form_action),
          60000
        );
    },
    true
  );

  emitDoctorRegistrationSuccess();

  d.addEventListener(
    'wpcf7mailsent',
    function (event) {
      if (!features.forms) return;
      var form =
        event.target && event.target.tagName === 'FORM'
          ? event.target
          : event.target && event.target.querySelector && event.target.querySelector('form');
      if (form) emitFormSuccess(form);
    },
    false
  );
  d.addEventListener(
    'wpformsAjaxSubmitSuccess',
    function (event) {
      if (!features.forms) return;
      var form = event.target && event.target.closest ? event.target.closest('form') : event.target;
      if (form) emitFormSuccess(form);
    },
    false
  );
  d.addEventListener(
    'forminator:form:submit:success',
    function (event) {
      if (!features.forms) return;
      var form = event.target && event.target.closest ? event.target.closest('form') : event.target;
      if (form) emitFormSuccess(form);
    },
    false
  );
  d.addEventListener(
    'fluentform_submission_success',
    function (event) {
      if (!features.forms) return;
      var form = event.target && event.target.closest ? event.target.closest('form') : event.target;
      if (form) emitFormSuccess(form);
    },
    false
  );
  w.addEventListener(
    'message',
    function (event) {
      if (!features.forms || !event || !event.data) return;
      var data = event.data;
      if (typeof data === 'string') {
        try {
          data = JSON.parse(data);
        } catch (e) {
          return;
        }
      }
      if (data && data.type === 'hsFormCallback' && data.eventName === 'onFormSubmitted') {
        var extra = {
          form: {
            form_id: clean(data.id || data.formGuid || '', 120),
            form_name: '',
            form_provider: 'hubspot',
            form_action: '',
            form_method: 'post',
            form_type: 'generate_lead'
          },
          user_data: sanitizeUserData(data.data || {})
        };
        push('generate_lead', {}, extra, 'hubspot:' + extra.form.form_id, 10000);
      }
    },
    false
  );

  d.addEventListener(
    'click',
    function (event) {
      // Floating WhatsApp chat widgets (Click to Chat / HoliThemes, Joinchat,
      // WP Social Chat, QL WhatsApp) render a <div>, not an <a href="wa.me">,
      // and open WhatsApp from script -- the anchor check below never sees
      // them, so their clicks were never tracked (Kifayat 2026-12-01).
      var widget =
        features.contact_clicks && event.target && event.target.closest
          ? event.target.closest(WHATSAPP_WIDGET_SELECTOR)
          : null;
      // A real link, the widget itself or one inside it, is handled by the
      // anchor path below, which reads the number from the link.
      if (widget && widget.getAttribute && widget.getAttribute('href')) widget = null;
      var innerLink = widget && event.target.closest('a[href]');
      if (innerLink && (innerLink === widget || (widget.contains && widget.contains(innerLink)))) widget = null;
      if (widget && (opensChatBoxOnly(widget) || greetingClickOpensNothing(widget, event.target))) return;
      if (widget) {
        var widgetPhone = normalizePhone(String(whatsappWidgetNumber(widget) || '').replace(/\D/g, ''));
        push(
          'whatsapp_click',
          {},
          {
            contact: {
              method: 'whatsapp',
              destination_phone: widgetPhone,
              button_text: textOf(widget),
              link_url: widgetPhone ? 'https://wa.me/' + widgetPhone : '',
              has_prefilled_message: false
            }
          },
          'whatsapp:widget',
          60000
        );
        return;
      }
      var node =
        event.target && event.target.closest ? event.target.closest('a,button,[role="button"]') : null;
      if (!node) return;
      var href = clean(node.getAttribute && node.getAttribute('href'), 2048),
        lower = href.toLowerCase(),
        label = textOf(node);
      if (features.contact_clicks) {
        if (/^(whatsapp:|https?:\/\/(wa\.me|api\.whatsapp\.com|web\.whatsapp\.com))/.test(lower)) {
          var phone = '';
          try {
            var u = new URL(href, w.location.href);
            phone = normalizePhone((u.pathname || '').replace(/\D/g, ''));
          } catch (e) {}
          push(
            'whatsapp_click',
            {},
            {
              contact: {
                method: 'whatsapp',
                destination_phone: phone,
                button_text: label,
                link_url: safeUrl(href, false),
                has_prefilled_message: /[?&]text=/.test(href)
              }
            },
            'whatsapp:' + href,
            5000
          );
          return;
        }
        if (lower.indexOf('tel:') === 0) {
          push(
            'phone_click',
            {},
            {
              contact: {
                method: 'phone',
                destination_phone: normalizePhone(href.slice(4)),
                button_text: label
              }
            },
            'phone:' + href,
            5000
          );
          return;
        }
        if (lower.indexOf('mailto:') === 0) {
          push(
            'email_click',
            {},
            {
              contact: {
                method: 'email',
                destination_email: normalizeEmail(href.slice(7).split('?')[0]),
                button_text: label
              }
            },
            'email:' + href,
            5000
          );
          return;
        }
      }
      if (features.downloads && href) {
        var cleanHref = href.split('?')[0].split('#')[0],
          match = cleanHref.match(/\.([a-z0-9]{2,6})$/i),
          ext = match ? match[1].toLowerCase() : '';
        if (/^(pdf|doc|docx|xls|xlsx|csv|ppt|pptx|zip|rar|7z|mp3|mp4|mov|avi|apk|dmg)$/.test(ext))
          push(
            'file_download',
            {},
            {
              file: {
                file_name: clean(decodeURIComponent(cleanHref.split('/').pop() || ''), 255),
                file_extension: ext,
                link_url: safeUrl(href, false),
                link_text: label
              }
            },
            'download:' + href,
            5000
          );
      }
      if (
        features.wishlist &&
        node.matches &&
        node.matches(
          '.add_to_wishlist,.yith-wcwl-add-button a,.tinvwl_add_to_wishlist_button,.woosw-btn,[data-action="add-to-wishlist"],[data-kpx-wishlist]'
        )
      ) {
        var item = fromElement(node);
        push(
          'add_to_wishlist',
          item
            ? { currency: cfg.currency || '', value: number(item.price) * item.quantity, items: [item] }
            : {},
          { wishlist: { button_text: label } },
          'wishlist:' + (item ? item.item_id : href || label),
          5000
        );
      }
      if (features.promotions) {
        var promo =
          node.closest &&
          node.closest('[data-kpx-promotion-id],[data-promotion-id],[data-kpx-promotion-name]');
        if (promo) {
          var id = clean(
              promo.getAttribute('data-kpx-promotion-id') || promo.getAttribute('data-promotion-id'),
              120
            ),
            name = clean(
              promo.getAttribute('data-kpx-promotion-name') ||
                promo.getAttribute('data-promotion-name') ||
                textOf(promo),
              180
            );
          push(
            'select_promotion',
            {
              promotion_id: id,
              promotion_name: name,
              creative_name: clean(promo.getAttribute('data-kpx-creative-name'), 180),
              creative_slot: clean(promo.getAttribute('data-kpx-creative-slot'), 120)
            },
            null,
            'promo-select:' + id + ':' + name,
            5000
          );
        }
      }
      if (features.business_events && node.matches && node.matches('[data-kpx-booking-confirmed]'))
        push(
          'booking_confirmed',
          {},
          {
            booking: {
              booking_id: clean(node.getAttribute('data-kpx-booking-confirmed'), 120),
              button_text: label
            }
          },
          'booking-confirmed:' + clean(node.getAttribute('data-kpx-booking-confirmed'), 120),
          10000
        );
    },
    true
  );

  if (features.promotions && 'IntersectionObserver' in w) {
    var observer = new IntersectionObserver(
      function (entries) {
        entries.forEach(function (entry) {
          if (!entry.isIntersecting || entry.intersectionRatio < 0.5) return;
          var promo = entry.target,
            id = clean(
              promo.getAttribute('data-kpx-promotion-id') || promo.getAttribute('data-promotion-id'),
              120
            ),
            name = clean(
              promo.getAttribute('data-kpx-promotion-name') ||
                promo.getAttribute('data-promotion-name') ||
                textOf(promo),
              180
            );
          push(
            'view_promotion',
            {
              promotion_id: id,
              promotion_name: name,
              creative_name: clean(promo.getAttribute('data-kpx-creative-name'), 180),
              creative_slot: clean(promo.getAttribute('data-kpx-creative-slot'), 120)
            },
            null,
            'promo-view:' + id + ':' + name,
            86400000
          );
          observer.unobserve(promo);
        });
      },
      { threshold: [0.5] }
    );
    d.querySelectorAll('[data-kpx-promotion-id],[data-promotion-id],[data-kpx-promotion-name]').forEach(
      function (el) {
        observer.observe(el);
      }
    );
  }

  if (!$) return;

  $(d).on('submit_success', '.elementor-form', function () {
    if (features.forms) emitFormSuccess(this);
  });
  // WPForms fires these with $form.trigger(name, json): the form is the
  // event target and the second argument is the AJAX response, not the form
  // (before 2.3.9 every WPForms AJAX lead was silently missed). Completed
  // also fires for failed submissions, so only a successful response counts.
  $(d).on('wpformsAjaxSubmitSuccess wpformsAjaxSubmitCompleted', function (e, data) {
    if (!features.forms) return;
    if (e.type === 'wpformsAjaxSubmitCompleted' && !(data && data.success)) return;
    var node = e.target && e.target.tagName === 'FORM' ? e.target : data && data.jquery ? data[0] : data;
    if (node && node.tagName === 'FORM') emitFormSuccess(node);
  });
  $(d).on('gform_confirmation_loaded', function (e, formId) {
    if (!features.forms) return;
    var form = d.getElementById('gform_' + formId);
    if (form) emitFormSuccess(form);
  });
  $(d).on('fluentform_submission_success', function (e, data) {
    if (!features.forms) return;
    var form = e.target && e.target.closest ? e.target.closest('form') : null;
    if (form) emitFormSuccess(form);
  });
  $(d).on('forminator:form:submit:success', function (e) {
    if (!features.forms) return;
    var form = e.target && e.target.closest ? e.target.closest('form') : null;
    if (form) emitFormSuccess(form);
  });

  $(d).on(
    'click',
    '.products a.woocommerce-LoopProduct-link,.wc-block-grid__product-link,.wc-block-components-product-name',
    function () {
      var item = fromElement(this);
      if (item)
        push(
          'select_item',
          {
            currency: cfg.currency || '',
            item_list_name: String(
              $(this).closest('[data-kpx-list-name]').data('kpx-list-name') || 'Product list'
            ),
            items: [item]
          },
          null,
          'select:' + item.item_id
        );
    }
  );
  $(d).on(
    'click',
    '[data-kpx-item].add_to_cart_button,[data-kpx-item] .add_to_cart_button,.single_add_to_cart_button',
    function () {
      var item = fromElement(this);
      if (item)
        push(
          'add_to_cart',
          { currency: cfg.currency || '', value: number(item.price) * item.quantity, items: [item] },
          null,
          'add:' + item.item_id + ':' + item.quantity
        );
    }
  );
  $(d.body).on('added_to_cart', function (e, fragments, hash, button) {
    var item = fromElement(button && button[0] ? button[0] : button);
    if (item)
      push(
        'add_to_cart',
        { currency: cfg.currency || '', value: number(item.price) * item.quantity, items: [item] },
        null,
        'add:' + item.item_id + ':' + item.quantity
      );
  });
  $(d).on('submit', 'form.cart', function () {
    var item = fromElement(this);
    if (item)
      push(
        'add_to_cart',
        { currency: cfg.currency || '', value: number(item.price) * item.quantity, items: [item] },
        null,
        'add:' + item.item_id + ':' + item.quantity
      );
  });
  $(d.body).on('removed_from_cart', function (e, fragments, hash, button) {
    var item = fromElement(button && button[0] ? button[0] : button);
    if (item)
      push(
        'remove_from_cart',
        { currency: cfg.currency || '', value: number(item.price) * item.quantity, items: [item] },
        null,
        'remove:' + item.item_id + ':' + item.quantity
      );
  });
  $(d).on(
    'click',
    '.woocommerce-cart-form .product-remove a[data-kpx-item],.wc-block-cart-item__remove-link',
    function () {
      var item = fromElement(this);
      if (item)
        push(
          'remove_from_cart',
          { currency: cfg.currency || '', value: number(item.price) * item.quantity, items: [item] },
          null,
          'remove:' + item.item_id + ':' + item.quantity
        );
    }
  );

  $(d).on(
    'change',
    'form.checkout input[name^="shipping_method"],form.checkout select.shipping_method,.wc-block-components-shipping-rates-control input[type="radio"]',
    function () {
      push(
        'add_shipping_info',
        {
          currency: cfg.currency || '',
          value: cartValueFromDom(),
          shipping_tier: String(this.value || ''),
          items: cartItemsFromDom()
        },
        checkoutExtra(),
        'shipping:' + String(this.value || ''),
        5000
      );
    }
  );
  $(d).on(
    'change',
    'form.checkout input[name="payment_method"],.wc-block-components-radio-control--highlight-checked input[type="radio"][name*="payment"]',
    function () {
      push(
        'add_payment_info',
        {
          currency: cfg.currency || '',
          value: cartValueFromDom(),
          payment_type: String(this.value || ''),
          items: cartItemsFromDom()
        },
        checkoutExtra(),
        'payment:' + String(this.value || ''),
        5000
      );
    }
  );
  $(d).on(
    'change',
    '.woocommerce-cart-form input.qty,.wc-block-components-quantity-selector__input',
    function () {
      var item = fromElement(this);
      if (item) {
        item.quantity = Math.max(1, parseInt(this.value || 1, 10) || 1);
        push(
          'view_cart',
          { currency: cfg.currency || '', value: cartValueFromDom(), items: cartItemsFromDom() },
          null,
          'cart-update:' + item.item_id + ':' + item.quantity,
          5000
        );
      }
    }
  );
  $(d.body).on('updated_checkout updated_cart_totals wc_fragments_refreshed', function () {
    if (cfg.is_checkout) captureCheckoutUserData();
    if (cfg.is_cart)
      push(
        'view_cart',
        { currency: cfg.currency || '', value: cartValueFromDom(), items: cartItemsFromDom() },
        null,
        'cart-refresh',
        5000
      );
  });
  $(d.body).on('applied_coupon applied_coupon_in_checkout', function (e, coupon) {
    if (features.business_events)
      push(
        'coupon_applied',
        {
          currency: cfg.currency || '',
          value: cartValueFromDom(),
          coupon: clean(coupon, 120),
          items: cartItemsFromDom()
        },
        cfg.is_checkout ? checkoutExtra() : null,
        'coupon:' + clean(coupon, 120),
        5000
      );
  });
  $(d.body).on('checkout_error', function () {
    if (!features.business_events) return;
    var error = d.querySelector('.woocommerce-error,.wc-block-components-notice-banner.is-error'),
      message = clean(error && error.textContent, 300),
      payment = /payment|card|declin|gateway|transaction|bank|دفع|بطاقة|بنك/i.test(message),
      extra = checkoutExtra() || {};
    extra.error = { message: message, error_type: payment ? 'payment' : 'checkout' };
    push(
      payment ? 'payment_failed' : 'checkout_error',
      { currency: cfg.currency || '', value: cartValueFromDom(), items: cartItemsFromDom() },
      extra,
      (payment ? 'payment-failed:' : 'checkout-error:') + message,
      10000
    );
  });
  $(d.body).on('added_to_wishlist tinvwl_wishlist_added woosw_added', function (e, button) {
    if (!features.wishlist) return;
    var item = fromElement(button && button[0] ? button[0] : button);
    push(
      'add_to_wishlist',
      item ? { currency: cfg.currency || '', value: number(item.price) * item.quantity, items: [item] } : {},
      null,
      'wishlist-event:' + (item ? item.item_id : 'unknown'),
      5000
    );
  });
})(window, document, window.jQuery);
