<?php
/**
 * Plugin Name:       Cart Quantity Alert
 * Description:       Shows an alert after WooCommerce confirms a cart item quantity change.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Wes
 * Text Domain:       cart-qty-alert
 */

// Stop the file doing anything if it's requested directly by URL instead of loaded by WordPress.
defined( 'ABSPATH' ) || exit;

/**
 * Write a [cqa] line to the PHP log, only when WP_DEBUG is on.
 *
 * Troubleshooting on a client site: turn on WP_DEBUG and WP_DEBUG_LOG, then filter
 * wp-content/debug.log for "[cqa]". Silent on live sites, so nothing piles up in their logs.
 *
 * @param string $message What happened.
 */
function cqa_log( $message ) {
	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		error_log( '[cqa] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-only by design.
	}
}

add_action( 'before_woocommerce_init', 'cqa_declare_blocks_compatibility' );

/**
 * Tell WooCommerce this plugin works with the Cart/Checkout blocks, so it doesn't flag it as incompatible.
 */
function cqa_declare_blocks_compatibility() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
}

add_action( 'wp_enqueue_scripts', 'cqa_enqueue_scripts' );

/**
 * Load the alert script on cart pages only; everywhere else it would be dead weight.
 */
function cqa_enqueue_scripts() {
	// is_cart() is a WooCommerce function: if WooCommerce isn't loaded, calling it would be a fatal error on every page.
	if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
		return;
	}

	$script_path = 'assets/js/cart-alert.js';

	wp_enqueue_script(
		'cqa-cart-alert',
		plugins_url( $script_path, __FILE__ ),
		array( 'wp-data', 'wc-blocks-data-store' ),
		// File modified time as the version, so the browser fetches the new file after every edit instead of a cached copy.
		(string) filemtime( plugin_dir_path( __FILE__ ) . $script_path ),
		array( 'in_footer' => true )
	);
}

// 4 accepted args: WordPress passes only the first one by default, and the old quantity is the third.
add_action( 'woocommerce_after_cart_item_quantity_update', 'cqa_record_quantity_change', 10, 4 );

/**
 * Record the most recent confirmed quantity change in the session.
 *
 * Each change gets an increasing ID so the browser can tell a new change
 * from one it has already seen (e.g. after a page refresh).
 *
 * @param string    $cart_item_key Cart line that changed.
 * @param int|float $quantity      New quantity, as accepted by WooCommerce.
 * @param int|float $old_quantity  Quantity before this change.
 * @param WC_Cart   $cart          The cart, used to look up the product.
 */
function cqa_record_quantity_change( $cart_item_key, $quantity, $old_quantity, $cart ) {
	cqa_log( "qty update key={$cart_item_key} old={$old_quantity} new={$quantity}" );

	// Cast both: WooCommerce quantities are int|float, and in PHP 5 === 5.0 is false.
	if ( (float) $quantity === (float) $old_quantity ) {
		cqa_log( 'no change, nothing recorded' );
		return;
	}

	cqa_save_change( $cart_item_key, $cart->cart_contents[ $cart_item_key ]['data'], $quantity );
}

// 2 accepted args: this hook passes the cart item key and the cart.
add_action( 'woocommerce_cart_item_removed', 'cqa_record_removal', 10, 2 );

/**
 * Record a removed cart item (bin icon, or quantity set to 0) as a change to quantity 0.
 *
 * Quantity 0 never reaches woocommerce_after_cart_item_quantity_update: set_quantity()
 * returns early into remove_cart_item(), which fires this hook after the item is gone.
 *
 * @param string  $cart_item_key Cart line that was removed.
 * @param WC_Cart $cart          The cart; the removed line is in removed_cart_contents.
 */
function cqa_record_removal( $cart_item_key, $cart ) {
	$removed = $cart->removed_cart_contents[ $cart_item_key ] ?? null;
	if ( ! $removed ) {
		return;
	}

	// WooCommerce strips the product object ('data') from removed lines, so load it again by ID.
	// variation_id is 0 for simple products, so ?: falls back to product_id.
	$product = wc_get_product( $removed['variation_id'] ?: $removed['product_id'] );
	if ( ! $product ) {
		return;
	}

	cqa_save_change( $cart_item_key, $product, 0 );
}

/**
 * Save a confirmed change as the session's last change, with the next change ID.
 *
 * Shared by updates and removals so change IDs come from one place and can't drift apart.
 *
 * @param string     $cart_item_key Cart line that changed.
 * @param WC_Product $product       Product on that line.
 * @param int|float  $quantity      Quantity after the change (0 for a removal).
 */
function cqa_save_change( $cart_item_key, $product, $quantity ) {
	// No shopper session in some contexts (e.g. admin order edits); calling get() on null would be fatal.
	if ( ! WC()->session ) {
		return;
	}

	$change_id = WC()->session->get( 'cqa_change_id', 0 ) + 1;
	WC()->session->set( 'cqa_change_id', $change_id );

	// Only the last change is kept, so when several items update at once the most recent one wins.
	WC()->session->set(
		'cqa_last_change',
		array(
			'id'       => $change_id,
			'key'      => $cart_item_key,
			'name'     => $product->get_name(),
			'sku'      => $product->get_sku(),
			'quantity' => $quantity,
		)
	);

	cqa_log( "change #{$change_id}: {$product->get_name()} ({$product->get_sku()}) - {$quantity}" );
}

// Register the data callback with the Store API, so the cart block can fetch it.
add_action( 'woocommerce_blocks_loaded', 'cqa_register_store_api_data' );

/**
 * Register the cart quantity alert data with the Store API.
 */
function cqa_register_store_api_data() {
	woocommerce_store_api_register_endpoint_data(
		array(
			'endpoint'      => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
			'namespace'     => 'cqa',
			// Not a hook: WooCommerce calls this itself every time it builds a cart response.
			'data_callback' => 'cqa_get_last_change',
		)
	);
}

/**
 * Supply the last recorded change for every cart response (update-item, batch, and the preloaded cart on page load).
 *
 * The browser compares last_change.id with the last ID it saw to decide whether to alert.
 *
 * @return array Data shown under extensions.cqa; last_change is null until the first change.
 */
function cqa_get_last_change() {
	// The Store API can run without a shopper session; get() on null would be fatal.
	if ( ! WC()->session ) {
		return array( 'last_change' => null );
	}

	// null (not array()) when there's no change yet: PHP's empty array becomes [] in JSON, which JS can't tell apart from a list.
	return array(
		'last_change' => WC()->session->get( 'cqa_last_change', null ),
	);
}