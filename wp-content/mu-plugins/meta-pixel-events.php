<?php
/**
 * Plugin Name: Meta Pixel Events
 * Description: Meta (Facebook) Pixel with recommended ecommerce events for WooCommerce.
 * Version: 1.0.0
 *
 * Setup:
 *   Add this file to wp-content/mu-plugins/meta-pixel-events.php
 *   (create the mu-plugins folder if it does not exist).
 *
 *   Pixel ID 686368660695203 (sheeraq888) is configured below.
 *   To use a different pixel, define META_PIXEL_ID in wp-config.php
 *   or use the 'meta_pixel_id' filter; either overrides the default.
 *
 *   Do not put a Conversions API access token in this file.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get the configured Pixel ID.
 */
function mpe_pixel_id() {
	$pixel_id = defined( 'META_PIXEL_ID' ) ? (string) META_PIXEL_ID : '686368660695203';
	$pixel_id = (string) apply_filters( 'meta_pixel_id', $pixel_id );
	return preg_match( '/^\d+$/', $pixel_id ) ? $pixel_id : '';
}

/**
 * Currency for event values.
 */
function mpe_currency() {
	return function_exists( 'get_woocommerce_currency' )
		? get_woocommerce_currency()
		: 'USD';
}

/**
 * Queue a one-time browser event via a short-lived cookie.
 * Used for actions that happen on a POST/redirect, e.g. registration
 * and non-AJAX add-to-cart, where there is no page to print JS on.
 */
function mpe_queue_event( $event_name, $params = array() ) {
	if ( headers_sent() ) {
		return;
	}
	$payload = wp_json_encode(
		array(
			'event'  => $event_name,
			'params' => $params,
		)
	);
	setcookie(
		'mpe_queued_event',
		base64_encode( $payload ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- transport only, not security.
		time() + 300,
		COOKIEPATH ? COOKIEPATH : '/',
		COOKIE_DOMAIN,
		is_ssl(),
		false // Must be readable/clearable by JS after firing.
	);
}

/**
 * Read and clear a queued event.
 */
function mpe_take_queued_event() {
	if ( empty( $_COOKIE['mpe_queued_event'] ) ) {
		return null;
	}
	$raw = sanitize_text_field( wp_unslash( $_COOKIE['mpe_queued_event'] ) );
	// Clear it so it only fires once.
	if ( ! headers_sent() ) {
		setcookie( 'mpe_queued_event', '', time() - 3600, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), false );
	}
	$decoded = json_decode( base64_decode( $raw, true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	if ( ! is_array( $decoded ) || empty( $decoded['event'] ) ) {
		return null;
	}
	// Only allow events this plugin queues.
	if ( ! in_array( $decoded['event'], array( 'AddToCart', 'CompleteRegistration' ), true ) ) {
		return null;
	}
	return $decoded;
}

/**
 * Events determined server-side for the current page.
 */
function mpe_page_events() {
	$events = array();

	// Search results page.
	if ( is_search() ) {
		$events[] = array(
			'event'  => 'Search',
			'params' => array(
				'search_string' => get_search_query(),
			),
		);
	}

	if ( function_exists( 'is_product' ) && is_product() ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( get_the_ID() ) : null;
		if ( $product ) {
			$events[] = array(
				'event'  => 'ViewContent',
				'params' => array(
					'content_ids'  => array( (string) $product->get_id() ),
					'content_name' => $product->get_name(),
					'content_type' => 'product',
					'value'        => (float) $product->get_price(),
					'currency'     => mpe_currency(),
				),
			);
		}
	}

	// Checkout page (but not the thank-you / order-received page).
	if ( function_exists( 'is_checkout' ) && is_checkout()
		&& ! ( function_exists( 'is_order_received_page' ) && is_order_received_page() )
		&& function_exists( 'WC' ) && WC() && WC()->cart && ! WC()->cart->is_empty() ) {
		$content_ids = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$content_ids[] = (string) $item['product_id'];
		}
		$events[] = array(
			'event'  => 'InitiateCheckout',
			'params' => array(
				'content_ids'  => $content_ids,
				'content_type' => 'product',
				'num_items'    => WC()->cart->get_cart_contents_count(),
				'value'        => (float) WC()->cart->get_total( 'edit' ),
				'currency'     => mpe_currency(),
			),
		);
	}

	$queued = mpe_take_queued_event();
	if ( $queued ) {
		$events[] = array(
			'event'  => $queued['event'],
			'params' => isset( $queued['params'] ) && is_array( $queued['params'] ) ? $queued['params'] : array(),
		);
	}

	return $events;
}

/**
 * Base pixel + PageView + page events, in <head>.
 */
add_action(
	'wp_head',
	function () {
		if ( is_admin() ) {
			return;
		}
		$pixel_id = mpe_pixel_id();
		if ( '' === $pixel_id ) {
			return; // Not configured yet: set META_PIXEL_ID in wp-config.php.
		}

		$events = mpe_page_events();
		?>
		<!-- Meta Pixel Code -->
		<script>
		!function(f,b,e,v,n,t,s)
		{if(f.fbq)return;n=f.fbq=function(){n.callMethod?
		n.callMethod.apply(n,arguments):n.queue.push(arguments)};
		if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
		n.queue=[];t=b.createElement(e);t.async=!0;
		t.src=v;s=b.getElementsByTagName(e)[0];
		s.parentNode.insertBefore(t,s)}(window, document,'script',
		'https://connect.facebook.net/en_US/fbevents.js');
		fbq('init', <?php echo wp_json_encode( $pixel_id ); ?>);
		fbq('track', 'PageView', {}, {eventID: <?php echo wp_json_encode( wp_generate_uuid4() ); ?>});
		<?php foreach ( $events as $mpe_event ) : ?>
		fbq('track', <?php echo wp_json_encode( $mpe_event['event'] ); ?>, <?php echo wp_json_encode( (object) $mpe_event['params'] ); ?>, {eventID: <?php echo wp_json_encode( wp_generate_uuid4() ); ?>});
		<?php endforeach; ?>
		</script>
		<noscript><img height="1" width="1" style="display:none"
			src="https://www.facebook.com/tr?id=<?php echo esc_attr( $pixel_id ); ?>&ev=PageView&noscript=1"
			alt="" /></noscript>
		<!-- End Meta Pixel Code -->
		<?php
	},
	1
);

/**
 * Browser-side events: AddToCart (AJAX), AddToWishlist, Lead, AddPaymentInfo.
 */
add_action(
	'wp_footer',
	function () {
		if ( is_admin() || '' === mpe_pixel_id() ) {
			return;
		}
		?>
		<script>
		(function () {
			if (typeof fbq !== 'function') return;
			var currency = <?php echo wp_json_encode( mpe_currency() ); ?>;
			function eventId() {
				return (window.crypto && crypto.randomUUID)
					? crypto.randomUUID()
					: 'mpe-' + Date.now() + '-' + Math.random().toString(36).slice(2);
			}
			function track(name, params) {
				fbq('track', name, params || {}, {eventID: eventId()});
			}

			// WooCommerce AJAX add-to-cart.
			if (window.jQuery) {
				jQuery(document.body).on('added_to_cart', function (e, fragments, cartHash, $button) {
					var id = $button && $button.data ? $button.data('product_id') : null;
					track('AddToCart', {
						content_ids: id ? [String(id)] : [],
						content_type: 'product',
						currency: currency
					});
				});

				// AddPaymentInfo when the customer submits checkout with a payment method.
				var paymentInfoSent = false;
				jQuery(document.body).on('checkout_place_order', function () {
					if (!paymentInfoSent) {
						paymentInfoSent = true;
						track('AddPaymentInfo', {currency: currency});
					}
				});
			}

			// AddToWishlist (common wishlist button patterns).
			document.addEventListener('click', function (e) {
				var el = e.target.closest(
					'.add_to_wishlist, .yith-wcwl-add-button a, [data-action="add_to_wishlist"], a[href*="add_to_wishlist"]'
				);
				if (!el) return;
				var holder = el.closest('[data-product-id], [data-product_id]');
				var id = el.getAttribute('data-product-id') || el.getAttribute('data-product_id')
					|| (holder && (holder.getAttribute('data-product-id') || holder.getAttribute('data-product_id')));
				track('AddToWishlist', {
					content_ids: id ? [String(id)] : [],
					content_type: 'product',
					currency: currency
				});
			});

			// Lead on successful form submissions (common form plugins).
			document.addEventListener('wpcf7mailsent', function () { track('Lead'); });
			if (window.jQuery) {
				jQuery(document).on('wpformsAjaxSubmitSuccess', function () { track('Lead'); });
				jQuery(document).on('gform_confirmation_loaded', function () { track('Lead'); });
			}
			if (window.jQuery) {
				jQuery(document).on('submit_success', '.elementor-form', function () { track('Lead'); });
			}
		})();
		</script>
		<?php
	}
);

/**
 * Non-AJAX add-to-cart: queue AddToCart for the next page load.
 * AJAX add-to-cart is handled in the browser above, so skip it here
 * to avoid double-counting.
 */
add_action(
	'woocommerce_add_to_cart',
	function ( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) {
		if ( wp_doing_ajax() || '' === mpe_pixel_id() ) {
			return;
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $variation_id ? $variation_id : $product_id ) : null;
		mpe_queue_event(
			'AddToCart',
			array(
				'content_ids'  => array( (string) $product_id ),
				'content_type' => 'product',
				'value'        => $product ? (float) $product->get_price() * (int) $quantity : 0,
				'currency'     => mpe_currency(),
			)
		);
	},
	10,
	6
);

/**
 * Purchase on the order-received page, once per order.
 */
add_action(
	'woocommerce_thankyou',
	function ( $order_id ) {
		if ( '' === mpe_pixel_id() || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( '_meta_pixel_purchase_tracked' ) ) {
			return;
		}
		$order->update_meta_data( '_meta_pixel_purchase_tracked', '1' );
		$order->save();

		$content_ids = array();
		$num_items   = 0;
		foreach ( $order->get_items() as $item ) {
			$content_ids[] = (string) $item->get_product_id();
			$num_items    += $item->get_quantity();
		}
		$params = array(
			'content_ids'  => $content_ids,
			'content_type' => 'product',
			'num_items'    => $num_items,
			'value'        => (float) $order->get_total(),
			'currency'     => $order->get_currency(),
		);
		?>
		<script>
		if (typeof fbq === 'function') {
			fbq('track', 'Purchase', <?php echo wp_json_encode( (object) $params ); ?>,
				{eventID: <?php echo wp_json_encode( 'purchase-' . $order_id ); ?>});
		}
		</script>
		<?php
	}
);

/**
 * CompleteRegistration after a new account is created.
 */
add_action(
	'user_register',
	function () {
		if ( '' !== mpe_pixel_id() ) {
			mpe_queue_event( 'CompleteRegistration' );
		}
	}
);
