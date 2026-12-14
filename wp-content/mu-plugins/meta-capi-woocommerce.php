<?php
/**
 * Plugin Name: Meta Conversions API for WooCommerce (mu-plugin)
 * Description: Sends Meta Pixel (browser) and Conversions API (server) events
 *              for WooCommerce with a shared event_id for deduplication.
 * Version: 1.0.0
 * Author: Xianrun
 *
 * Configuration (never commit a real access token):
 *   META_CAPI_ACCESS_TOKEN  Required for server events. Set it as a hosting
 *                           environment variable / secret, or define it as a
 *                           constant in the server-only wp-config.php.
 *   META_CAPI_DATASET_ID    Optional override. Defaults to the dataset
 *                           selected for this store: 49802543691436
 *                           ("test campaign tracking", business
 *                           67Kingdom Ads Run).
 *   META_CAPI_TEST_EVENT_CODE
 *                           Optional. Set only while verifying in
 *                           Events Manager > Test Events, then remove it.
 *
 * Events: PageView, ViewContent, AddToCart, InitiateCheckout, Purchase.
 * Browser and server copies of an event share the same event_id so Meta
 * deduplicates them into one event.
 */

if (!defined('ABSPATH')) {
    exit;
}

/* -------------------------------------------------------------------------
 * Configuration
 * ---------------------------------------------------------------------- */

function meta_capi_wc_config_value($name, $default = '') {
    if (defined($name)) {
        $value = constant($name);
        return is_scalar($value) ? (string) $value : $default;
    }
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : (string) $value;
}

function meta_capi_wc_dataset_id() {
    $id = meta_capi_wc_config_value('META_CAPI_DATASET_ID', '49802543691436');
    return preg_replace('/\D+/', '', $id);
}

function meta_capi_wc_access_token() {
    $token = meta_capi_wc_config_value('META_CAPI_ACCESS_TOKEN');
    if ($token === '') {
        // Legacy name used by the capi_muse_test server.
        $token = meta_capi_wc_config_value('CAPI_ACCESS_TOKEN');
    }
    return trim($token);
}

function meta_capi_wc_test_event_code() {
    return trim(meta_capi_wc_config_value('META_CAPI_TEST_EVENT_CODE'));
}

function meta_capi_wc_graph_version() {
    $version = apply_filters('meta_capi_wc_graph_version', 'v21.0');
    return preg_match('/^v\d+\.\d+$/', (string) $version) ? $version : 'v21.0';
}

/**
 * Consent gate. Integrate a consent plugin by returning false from this
 * filter until the visitor has granted marketing consent, e.g.
 * add_filter('meta_capi_wc_consent_granted', fn() => my_consent_check());
 */
function meta_capi_wc_consent_granted($context = '') {
    return (bool) apply_filters('meta_capi_wc_consent_granted', true, $context);
}

function meta_capi_wc_is_bot() {
    if (empty($_SERVER['HTTP_USER_AGENT'])) {
        return true;
    }
    $ua = sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT']));
    return (bool) preg_match('/bot|crawl|spider|slurp|bingpreview|facebookexternalhit/i', $ua);
}

function meta_capi_wc_should_track_page() {
    if (is_admin() || wp_doing_ajax() || wp_doing_cron()) {
        return false;
    }
    if (defined('REST_REQUEST') && REST_REQUEST) {
        return false;
    }
    if (is_feed() || is_robots() || is_preview() || is_customize_preview()) {
        return false;
    }
    return meta_capi_wc_dataset_id() !== '' && meta_capi_wc_consent_granted('page');
}

/* -------------------------------------------------------------------------
 * User data: normalization + SHA-256 hashing (Meta's hashing spec)
 * ---------------------------------------------------------------------- */

function meta_capi_wc_normalize($key, $value) {
    $value = trim((string) $value);
    switch ($key) {
        case 'ph':
            return preg_replace('/\D+/', '', $value);
        case 'zp':
            return preg_replace('/\s+/', '', strtolower($value));
        case 'external_id':
            return $value; // Trimmed only, case preserved.
        default:
            return strtolower($value);
    }
}

function meta_capi_wc_hash_user_data($raw) {
    $hashed_fields = array('em', 'ph', 'fn', 'ln', 'ct', 'st', 'zp', 'country', 'external_id', 'db', 'ge');
    $out = array();
    foreach ($hashed_fields as $key) {
        if (!isset($raw[$key]) || trim((string) $raw[$key]) === '') {
            continue;
        }
        $normalized = meta_capi_wc_normalize($key, $raw[$key]);
        if ($normalized !== '') {
            $out[$key] = array(hash('sha256', $normalized));
        }
    }
    return $out;
}

function meta_capi_wc_client_ip() {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    // Do not trust X-Forwarded-For by default; a site behind a known proxy
    // can return the real client IP through this filter.
    $ip = apply_filters('meta_capi_wc_client_ip', $ip);
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}

function meta_capi_wc_base_user_data() {
    $raw = array();

    $user = wp_get_current_user();
    if ($user && $user->ID) {
        $raw['em'] = $user->user_email;
        $raw['fn'] = $user->first_name;
        $raw['ln'] = $user->last_name;
        $raw['external_id'] = (string) $user->ID;
    }

    $user_data = meta_capi_wc_hash_user_data($raw);

    $ip = meta_capi_wc_client_ip();
    if ($ip !== '') {
        $user_data['client_ip_address'] = $ip;
    }
    if (!empty($_SERVER['HTTP_USER_AGENT'])) {
        $user_data['client_user_agent'] = substr(
            sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])),
            0,
            512
        );
    }
    foreach (array('_fbp' => 'fbp', '_fbc' => 'fbc') as $cookie => $key) {
        if (!empty($_COOKIE[$cookie])) {
            $value = sanitize_text_field(wp_unslash($_COOKIE[$cookie]));
            if (preg_match('/^[A-Za-z0-9._-]+$/', $value)) {
                $user_data[$key] = $value;
            }
        }
    }
    return $user_data;
}

function meta_capi_wc_order_user_data($order) {
    $raw = array(
        'em'      => $order->get_billing_email(),
        'ph'      => $order->get_billing_phone(),
        'fn'      => $order->get_billing_first_name(),
        'ln'      => $order->get_billing_last_name(),
        'ct'      => $order->get_billing_city(),
        'st'      => $order->get_billing_state(),
        'zp'      => $order->get_billing_postcode(),
        'country' => $order->get_billing_country(),
    );
    if ($order->get_customer_id()) {
        $raw['external_id'] = (string) $order->get_customer_id();
    }
    // Order billing data is more complete than the logged-in profile, so it
    // wins; IP / user agent / fbp / fbc still come from the current request
    // when there is one (they may be absent on a payment webhook).
    return array_merge(meta_capi_wc_base_user_data(), meta_capi_wc_hash_user_data($raw));
}

/* -------------------------------------------------------------------------
 * Event queue + sending
 * ---------------------------------------------------------------------- */

function meta_capi_wc_current_url() {
    $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
    $url = home_url($uri);
    // Never send order keys or tokens to Meta as part of the source URL.
    return remove_query_arg(array('key', 'token', 'access_token', 'nonce', '_wpnonce'), $url);
}

function meta_capi_wc_queue_event($event_name, $event_id, $custom_data = array(), $user_data = null, $source_url = '', $order_id = 0) {
    global $meta_capi_wc_queue;
    if (!is_array($meta_capi_wc_queue)) {
        $meta_capi_wc_queue = array();
    }
    $event = array(
        'event_name'       => $event_name,
        'event_time'       => time(),
        'event_id'         => $event_id,
        'action_source'    => 'website',
        'event_source_url' => $source_url !== '' ? $source_url : meta_capi_wc_current_url(),
        'user_data'        => $user_data === null ? meta_capi_wc_base_user_data() : $user_data,
    );
    if (!empty($custom_data)) {
        $event['custom_data'] = $custom_data;
    }
    if ($order_id) {
        $event['_order_id'] = (int) $order_id; // Internal only, stripped before sending.
    }
    $meta_capi_wc_queue[] = $event;
    return $event;
}

/**
 * Send events to the Conversions API. Returns true on a 2xx response.
 * The token goes in the request body, never in the URL, and is never logged.
 */
function meta_capi_wc_send_events($events) {
    $token = meta_capi_wc_access_token();
    $dataset_id = meta_capi_wc_dataset_id();
    if ($token === '' || $dataset_id === '' || empty($events)) {
        return false;
    }

    $order_ids = array();
    foreach ($events as $i => $event) {
        if (!empty($event['_order_id'])) {
            $order_ids[] = (int) $event['_order_id'];
            unset($events[$i]['_order_id']);
        }
    }

    $payload = array(
        'data'         => array_values($events),
        'access_token' => $token,
    );
    $test_code = meta_capi_wc_test_event_code();
    if ($test_code !== '') {
        $payload['test_event_code'] = $test_code;
    }

    $url = 'https://graph.facebook.com/' . meta_capi_wc_graph_version() . '/' . $dataset_id . '/events';
    $response = wp_remote_post($url, array(
        'timeout' => 5,
        'headers' => array('Content-Type' => 'application/json'),
        'body'    => wp_json_encode($payload),
    ));

    if (is_wp_error($response)) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[meta-capi] send failed: ' . $response->get_error_message());
        }
        return false;
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    if ($status < 200 || $status >= 300) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            // Status only: the response body can echo event data back.
            error_log('[meta-capi] send failed with HTTP ' . $status);
        }
        return false;
    }

    foreach ($order_ids as $order_id) {
        $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
        if ($order) {
            $order->update_meta_data('_meta_capi_purchase_sent', time());
            $order->save();
        }
    }
    return true;
}

function meta_capi_wc_flush_queue() {
    global $meta_capi_wc_queue;
    if (empty($meta_capi_wc_queue)) {
        return;
    }
    $events = $meta_capi_wc_queue;
    $meta_capi_wc_queue = array();
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    meta_capi_wc_send_events($events);
}
add_action('shutdown', 'meta_capi_wc_flush_queue', 999);

// Action Scheduler (bundled with WooCommerce) handler for Purchase events,
// so checkout / payment webhooks are not slowed down by the Graph API call.
add_action('meta_capi_wc_send_events_async', function ($events) {
    if (is_array($events)) {
        meta_capi_wc_send_events($events);
    }
});

/* -------------------------------------------------------------------------
 * WooCommerce helpers
 * ---------------------------------------------------------------------- */

function meta_capi_wc_content_id($product) {
    // Default to the WooCommerce product ID. If your Meta catalog uses SKUs
    // or another identifier, return that here so events match the catalog.
    return (string) apply_filters('meta_capi_wc_content_id', (string) $product->get_id(), $product);
}

function meta_capi_wc_currency() {
    return function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD';
}

function meta_capi_wc_product_custom_data($product, $quantity = 1) {
    $quantity = max(1, (int) $quantity);
    $price = function_exists('wc_get_price_to_display')
        ? (float) wc_get_price_to_display($product)
        : (float) $product->get_price();
    return array(
        'content_ids'  => array(meta_capi_wc_content_id($product)),
        'content_type' => 'product',
        'content_name' => $product->get_name(),
        'contents'     => array(array(
            'id'         => meta_capi_wc_content_id($product),
            'quantity'   => $quantity,
            'item_price' => round($price, 2),
        )),
        'num_items'    => $quantity,
        'value'        => round($price * $quantity, 2),
        'currency'     => meta_capi_wc_currency(),
    );
}

function meta_capi_wc_cart_custom_data() {
    $content_ids = array();
    $contents = array();
    $num_items = 0;
    if (function_exists('WC') && WC()->cart) {
        foreach (WC()->cart->get_cart() as $item) {
            $product = isset($item['data']) ? $item['data'] : null;
            if (!$product) {
                continue;
            }
            $qty = max(1, (int) $item['quantity']);
            $content_ids[] = meta_capi_wc_content_id($product);
            $contents[] = array(
                'id'         => meta_capi_wc_content_id($product),
                'quantity'   => $qty,
                'item_price' => round((float) $product->get_price(), 2),
            );
            $num_items += $qty;
        }
        $value = (float) WC()->cart->get_total('edit');
    } else {
        $value = 0.0;
    }
    return array(
        'content_ids'  => $content_ids,
        'content_type' => 'product',
        'contents'     => $contents,
        'num_items'    => $num_items,
        'value'        => round($value, 2),
        'currency'     => meta_capi_wc_currency(),
    );
}

function meta_capi_wc_order_custom_data($order) {
    $content_ids = array();
    $contents = array();
    $num_items = 0;
    foreach ($order->get_items() as $item) {
        $product = $item->get_product();
        $qty = max(1, (int) $item->get_quantity());
        $id = $product ? meta_capi_wc_content_id($product) : (string) $item->get_product_id();
        $content_ids[] = $id;
        $contents[] = array(
            'id'         => $id,
            'quantity'   => $qty,
            'item_price' => $qty > 0 ? round((float) $item->get_total() / $qty, 2) : 0.0,
        );
        $num_items += $qty;
    }
    return array(
        'content_ids'  => $content_ids,
        'content_type' => 'product',
        'contents'     => $contents,
        'num_items'    => $num_items,
        'value'        => round((float) $order->get_total(), 2),
        'currency'     => $order->get_currency(),
        'order_id'     => (string) $order->get_id(),
    );
}

function meta_capi_wc_purchase_event_id($order_id) {
    // Deterministic, so the browser event on the order-received page and
    // the server event (which may fire from a payment webhook first)
    // deduplicate against each other.
    return 'purchase-' . hash('sha256', 'meta-capi-purchase-' . (int) $order_id);
}

function meta_capi_wc_order_from_request() {
    if (!function_exists('wc_get_order') || !function_exists('is_wc_endpoint_url')) {
        return null;
    }
    if (!is_wc_endpoint_url('order-received')) {
        return null;
    }
    global $wp;
    $order_id = isset($wp->query_vars['order-received']) ? absint($wp->query_vars['order-received']) : 0;
    $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
    if (!$order_id || $key === '') {
        return null;
    }
    $order = wc_get_order($order_id);
    if (!$order || !hash_equals($order->get_order_key(), $key)) {
        return null;
    }
    return $order;
}

/* -------------------------------------------------------------------------
 * Browser Pixel + matching server events for page-level events
 * ---------------------------------------------------------------------- */

function meta_capi_wc_browser_events() {
    $events = array();
    $is_bot = meta_capi_wc_is_bot();

    $events[] = array(
        'name'        => 'PageView',
        'event_id'    => wp_generate_uuid4(),
        'custom_data' => array(),
        'server'      => !$is_bot,
    );

    if (function_exists('is_product') && is_product()) {
        $product = wc_get_product(get_the_ID());
        if ($product) {
            $events[] = array(
                'name'        => 'ViewContent',
                'event_id'    => wp_generate_uuid4(),
                'custom_data' => meta_capi_wc_product_custom_data($product),
                'server'      => !$is_bot,
            );
        }
    }

    if (function_exists('is_checkout') && is_checkout() && !is_wc_endpoint_url('order-received')) {
        if (function_exists('WC') && WC()->cart && !WC()->cart->is_empty()) {
            $events[] = array(
                'name'        => 'InitiateCheckout',
                'event_id'    => wp_generate_uuid4(),
                'custom_data' => meta_capi_wc_cart_custom_data(),
                'server'      => !$is_bot,
            );
        }
    }

    $order = meta_capi_wc_order_from_request();
    if ($order) {
        $events[] = array(
            'name'        => 'Purchase',
            'event_id'    => meta_capi_wc_purchase_event_id($order->get_id()),
            'custom_data' => meta_capi_wc_order_custom_data($order),
            // The server Purchase is queued by the thank-you / payment
            // hooks below, with the same deterministic event_id.
            'server'      => false,
        );
    }

    return apply_filters('meta_capi_wc_browser_events', $events);
}

add_action('wp_head', function () {
    if (!meta_capi_wc_should_track_page()) {
        return;
    }
    $dataset_id = meta_capi_wc_dataset_id();
    $events = meta_capi_wc_browser_events();

    foreach ($events as $event) {
        if (!empty($event['server'])) {
            meta_capi_wc_queue_event($event['name'], $event['event_id'], $event['custom_data']);
        }
    }
    ?>
<script>
!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,
document,'script','https://connect.facebook.net/en_US/fbevents.js');
fbq('init', <?php echo wp_json_encode($dataset_id); ?>);
<?php foreach ($events as $event) : ?>
fbq('track', <?php echo wp_json_encode($event['name']); ?>, <?php echo wp_json_encode((object) $event['custom_data']); ?>, {eventID: <?php echo wp_json_encode($event['event_id']); ?>});
<?php endforeach; ?>
</script>
<noscript><img height="1" width="1" style="display:none" alt=""
src="https://www.facebook.com/tr?id=<?php echo esc_attr($dataset_id); ?>&amp;ev=PageView&amp;noscript=1" /></noscript>
    <?php
}, 20);

/* -------------------------------------------------------------------------
 * AddToCart: browser event + server event with the same event_id
 * ---------------------------------------------------------------------- */

// Expose price/currency on archive add-to-cart buttons so the browser
// event carries the same value as the server event.
add_filter('woocommerce_loop_add_to_cart_link', function ($link, $product) {
    if (!$product) {
        return $link;
    }
    $price = function_exists('wc_get_price_to_display')
        ? (float) wc_get_price_to_display($product)
        : (float) $product->get_price();
    $attrs = sprintf(
        ' data-meta-capi-price="%s" data-meta-capi-currency="%s"',
        esc_attr(number_format($price, 2, '.', '')),
        esc_attr(meta_capi_wc_currency())
    );
    return preg_replace('/<a\s/', '<a' . $attrs . ' ', $link, 1);
}, 10, 2);

add_action('wp_footer', function () {
    if (!meta_capi_wc_should_track_page()) {
        return;
    }
    $current = null;
    if (function_exists('is_product') && is_product()) {
        $product = wc_get_product(get_the_ID());
        if ($product) {
            $current = array(
                'id'       => (int) $product->get_id(),
                'price'    => round((float) wc_get_price_to_display($product), 2),
                'currency' => meta_capi_wc_currency(),
            );
        }
    }
    $config = array(
        'ajaxUrl'  => admin_url('admin-ajax.php'),
        'nonce'    => wp_create_nonce('meta_capi_wc_event'),
        'currency' => meta_capi_wc_currency(),
        'current'  => $current,
    );
    ?>
<script>
(function () {
  var cfg = <?php echo wp_json_encode($config); ?>;
  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
      var r = Math.random() * 16 | 0, v = c === 'x' ? r : (r & 0x3 | 0x8);
      return v.toString(16);
    });
  }
  function sendAddToCart(productId, quantity, price, currency) {
    if (!productId || typeof fbq !== 'function') return;
    quantity = Math.max(1, parseInt(quantity, 10) || 1);
    var eventId = uuid();
    var data = {
      content_ids: [String(productId)],
      content_type: 'product',
      num_items: quantity,
      currency: currency || cfg.currency
    };
    if (price !== null && price !== undefined && !isNaN(price)) {
      data.value = Math.round(price * quantity * 100) / 100;
    }
    fbq('track', 'AddToCart', data, {eventID: eventId});
    var body = new FormData();
    body.append('action', 'meta_capi_wc_add_to_cart');
    body.append('nonce', cfg.nonce);
    body.append('product_id', String(productId));
    body.append('quantity', String(quantity));
    body.append('event_id', eventId);
    if (navigator.sendBeacon) {
      navigator.sendBeacon(cfg.ajaxUrl, body);
    } else if (window.fetch) {
      fetch(cfg.ajaxUrl, {method: 'POST', body: body, keepalive: true, credentials: 'same-origin'});
    }
  }

  // Archive / shop buttons: AJAX buttons fire after WooCommerce confirms
  // the add; non-AJAX buttons fire on click before the page reloads.
  var pendingAjax = null;
  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('.add_to_cart_button') : null;
    if (!btn) return;
    var info = {
      id: btn.getAttribute('data-product_id'),
      price: parseFloat(btn.getAttribute('data-meta-capi-price')),
      currency: btn.getAttribute('data-meta-capi-currency')
    };
    if (btn.classList.contains('ajax_add_to_cart')) {
      pendingAjax = info;
    } else {
      sendAddToCart(info.id, 1, info.price, info.currency);
    }
  });
  if (window.jQuery) {
    jQuery(document.body).on('added_to_cart', function () {
      if (pendingAjax) {
        sendAddToCart(pendingAjax.id, 1, pendingAjax.price, pendingAjax.currency);
        pendingAjax = null;
      }
    });
  }

  // Single product form (including variations).
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.classList || !form.classList.contains('cart')) return;
    var variation = form.querySelector('input[name="variation_id"]');
    var addToCart = form.querySelector('button[name="add-to-cart"], input[name="add-to-cart"]');
    var qty = form.querySelector('input[name="quantity"]');
    var productId = (variation && variation.value && variation.value !== '0')
      ? variation.value
      : (addToCart ? addToCart.value : (cfg.current && cfg.current.id));
    var price = cfg.current ? cfg.current.price : null;
    // Variable products: use the selected variation's display price.
    try {
      var variations = JSON.parse(form.getAttribute('data-product_variations') || '[]');
      for (var i = 0; i < variations.length; i++) {
        if (String(variations[i].variation_id) === String(productId)) {
          price = variations[i].display_price;
          break;
        }
      }
    } catch (err) {}
    sendAddToCart(productId, qty ? qty.value : 1, price, cfg.currency);
  }, true);
})();
</script>
    <?php
}, 20);

function meta_capi_wc_ajax_add_to_cart() {
    check_ajax_referer('meta_capi_wc_event', 'nonce');
    if (!meta_capi_wc_consent_granted('add_to_cart') || !function_exists('wc_get_product')) {
        wp_send_json_error(array('message' => 'not_tracked'), 403);
    }
    $product_id = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
    $quantity = isset($_POST['quantity']) ? min(100, max(1, absint($_POST['quantity']))) : 1;
    $event_id = isset($_POST['event_id']) ? sanitize_text_field(wp_unslash($_POST['event_id'])) : '';
    if (!$product_id || !preg_match('/^[A-Za-z0-9._-]{8,128}$/', $event_id)) {
        wp_send_json_error(array('message' => 'bad_request'), 400);
    }
    $product = wc_get_product($product_id);
    if (!$product) {
        wp_send_json_error(array('message' => 'product_not_found'), 404);
    }
    // Value/currency are computed server-side; nothing about price is
    // trusted from the browser.
    $event = meta_capi_wc_queue_event(
        'AddToCart',
        $event_id,
        meta_capi_wc_product_custom_data($product, $quantity)
    );
    global $meta_capi_wc_queue;
    $meta_capi_wc_queue = array();
    $sent = meta_capi_wc_send_events(array($event));
    wp_send_json_success(array('sent' => $sent, 'event_id' => $event_id));
}
add_action('wp_ajax_meta_capi_wc_add_to_cart', 'meta_capi_wc_ajax_add_to_cart');
add_action('wp_ajax_nopriv_meta_capi_wc_add_to_cart', 'meta_capi_wc_ajax_add_to_cart');

/* -------------------------------------------------------------------------
 * Purchase: server event, deduplicated with the browser event
 * ---------------------------------------------------------------------- */

function meta_capi_wc_maybe_send_purchase($order_id) {
    if (!meta_capi_wc_consent_granted('purchase') || !function_exists('wc_get_order')) {
        return;
    }
    $order = wc_get_order($order_id);
    if (!$order || $order->get_meta('_meta_capi_purchase_sent')) {
        return;
    }
    if (meta_capi_wc_access_token() === '') {
        return; // Leave the guard unset so a later hook can retry once configured.
    }

    $source_url = meta_capi_wc_current_url();
    if (strpos($source_url, 'order-received') === false) {
        // Payment webhook / admin request: use the order-received URL
        // (without the order key) as the event source.
        $source_url = home_url('/checkout/order-received/' . $order->get_id() . '/');
    }

    $event = array(
        'event_name'       => 'Purchase',
        'event_time'       => time(),
        'event_id'         => meta_capi_wc_purchase_event_id($order->get_id()),
        'action_source'    => 'website',
        'event_source_url' => $source_url,
        'user_data'        => meta_capi_wc_order_user_data($order),
        'custom_data'      => meta_capi_wc_order_custom_data($order),
        '_order_id'        => $order->get_id(),
    );

    if (function_exists('as_enqueue_async_action')) {
        as_enqueue_async_action('meta_capi_wc_send_events_async', array(array($event)), 'meta-capi');
    } else {
        global $meta_capi_wc_queue;
        if (!is_array($meta_capi_wc_queue)) {
            $meta_capi_wc_queue = array();
        }
        $meta_capi_wc_queue[] = $event;
    }
}
// Thank-you page (pairs with the browser Purchase) and payment completion
// (covers gateways where the customer never returns to the site). The
// deterministic event_id + order-meta guard prevent double counting.
add_action('woocommerce_thankyou', 'meta_capi_wc_maybe_send_purchase', 20);
add_action('woocommerce_payment_complete', 'meta_capi_wc_maybe_send_purchase', 20);

/* -------------------------------------------------------------------------
 * Admin notice when the token is missing
 * ---------------------------------------------------------------------- */

add_action('admin_notices', function () {
    if (!current_user_can('manage_options') || meta_capi_wc_access_token() !== '') {
        return;
    }
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if ($screen && !in_array($screen->id, array('dashboard', 'plugins', 'woocommerce_page_wc-settings'), true)) {
        return;
    }
    $url = 'https://business.facebook.com/events_manager2/list/dataset/'
        . meta_capi_wc_dataset_id() . '/settings?business_id=25402587296960';
    echo '<div class="notice notice-warning"><p><strong>Meta Conversions API:</strong> '
        . 'the browser Pixel is installed, but server events are off because '
        . '<code>META_CAPI_ACCESS_TOKEN</code> is not set. '
        . '<a href="' . esc_url($url) . '" target="_blank" rel="noopener">Generate a token in Events Manager</a>, '
        . 'then store it as a hosting environment variable / secret (never commit it to git). '
        . 'See <code>wp-content/mu-plugins/meta-capi-README.md</code>.</p></div>';
});
