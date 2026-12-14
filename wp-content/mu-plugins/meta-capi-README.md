# Meta Conversions API for WooCommerce

Custom mu-plugin that sends Meta Pixel (browser) and Conversions API
(server) events for this WooCommerce store, with a shared `event_id` per
event so Meta deduplicates the pair into one event.

- Business: **67Kingdom Ads Run** (`25402587296960`)
- Dataset: **test campaign tracking** (`49802543691436`)
- File: `wp-content/mu-plugins/meta-capi-woocommerce.php`
  (mu-plugins load automatically; there is nothing to activate)

## Events

| Event | Browser | Server | Notes |
| --- | --- | --- | --- |
| PageView | Yes | Yes | Skipped server-side for known bots |
| ViewContent | Product pages | Yes | Product ID, value, currency |
| AddToCart | Shop + product pages | Yes, via `admin-ajax.php` | Value computed server-side |
| InitiateCheckout | Checkout page | Yes | Cart contents, value, currency |
| Purchase | Order-received page | Yes, on thank-you / payment complete | Deterministic `event_id`, order-meta guard against resending |

Customer data (email, phone, name, city, state, postcode, country,
external ID) is normalized and SHA-256 hashed before sending. IP address,
user agent, and the `_fbp` / `_fbc` cookies are sent unhashed, as Meta
requires. Order keys and tokens are stripped from the event source URL.

## Required setup: access token

Server events stay off until a Conversions API access token is configured.
The browser Pixel works without it, and wp-admin shows a warning while the
token is missing.

1. Generate the token in Events Manager for this dataset:
   https://business.facebook.com/events_manager2/list/dataset/49802543691436/settings?business_id=25402587296960
   (Settings → Conversions API → Generate access token. It is shown once.)
2. Store it on the **live server only**, as an environment variable /
   hosting secret named `META_CAPI_ACCESS_TOKEN`, or as a constant in the
   server-only `wp-config.php`:

   ```php
   define('META_CAPI_ACCESS_TOKEN', 'paste-token-on-the-server-only');
   ```

3. **Never commit the token to git**, paste it into chat, or put it in
   JavaScript. Note: this repo already contains a committed
   `wp-config.php` — if those database credentials/salts are real, rotate
   them, and keep the token out of the committed copy.

Optional configuration (environment variable or constant):

- `META_CAPI_DATASET_ID` — override the default dataset (`49802543691436`).
- `META_CAPI_TEST_EVENT_CODE` — set only while verifying (below), then remove.

## Verify with Test Events

1. In Events Manager, open the dataset → **Test Events** and copy the test
   event code.
2. Set `META_CAPI_TEST_EVENT_CODE` to that code on the server.
3. Visit the store, view a product, add it to the cart, start checkout,
   and place a test order.
4. In Test Events, each action should appear once as a deduplicated
   browser + server pair (same `event_id`), including Purchase with value,
   currency, and content IDs.
5. **Remove `META_CAPI_TEST_EVENT_CODE`** afterwards so events count in
   production reporting, then confirm events arrive in the dataset's
   Overview and check Event Match Quality.

## Customization hooks

- `meta_capi_wc_consent_granted` (bool, context) — return `false` until a
  visitor grants marketing consent. Wire this to your consent plugin;
  by default events are sent without a consent check.
- `meta_capi_wc_content_id` (string, product) — defaults to the
  WooCommerce product ID. Return the SKU instead if your Meta catalog
  identifies items by SKU, so events match catalog items.
- `meta_capi_wc_client_ip` (string) — return the real client IP if the
  site sits behind a trusted proxy. `X-Forwarded-For` is not trusted by
  default.
- `meta_capi_wc_graph_version` — defaults to `v21.0`.
- `meta_capi_wc_browser_events` — modify the page-level browser/server
  event list.

## Limitations

- This is custom code to maintain. The official Meta for WooCommerce
  plugin is the lower-maintenance alternative (catalog sync, automatic
  event mapping, partner-integration support) — do not run both at once,
  or events will double-count.
- AddToCart on a non-AJAX single-product form fires on submit; if
  WooCommerce then rejects the add (e.g. missing variation), the event
  may still have been sent.
- PageView server events are sent on shutdown after the page renders
  (`fastcgi_finish_request` when available). Purchase events use Action
  Scheduler when available so checkout is not slowed down.
- Removing the plugin: delete `meta-capi-woocommerce.php` from
  `wp-content/mu-plugins/`. Orders keep a `_meta_capi_purchase_sent`
  meta timestamp recording that their Purchase was sent.
