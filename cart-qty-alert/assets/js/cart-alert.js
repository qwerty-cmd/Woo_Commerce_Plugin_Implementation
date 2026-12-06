/**
 * Block cart: watch WooCommerce's cart data store and alert when a confirmed
 * response carries a change ID we haven't seen yet.
 */
( function () {
	const STORE = 'wc/store/cart';

	// The plugin's PHP adds last_change to every cart response under extensions.cqa.
	function getLastChange() {
		return wp.data.select( STORE ).getCartData().extensions?.cqa?.last_change ?? null;
	}

	// undefined until the cart has loaded once; that first load (page load or
	// refresh) is recorded as seen, never alerted.
	let lastSeenId;

	// The block cart sends one request per item, ~400ms after each click, so a shopper
	// changing several items produces back-to-back confirmations, not one batch.
	// Changes confirmed within this window of each other count as one update.
	// Note: fixed window; a shopper slower than this gets one alert per item.
	const SETTLE_MS = 500;
	let settleTimer;

	// subscribe fires on every data store update so the change ID, not the update itself, decides whether to alert.
	wp.data.subscribe( () => {
		// The cart isn't always preloaded (e.g. after an add-to-cart on the shop page), so wait until it has loaded before seeding.
		if ( ! wp.data.select( STORE ).hasFinishedResolution( 'getCartData' ) ) {
			return;
		}

		const change = getLastChange();
		if ( lastSeenId === undefined ) {
			lastSeenId = change?.id ?? null;
			return;
		}

		if ( ! change || change.id === lastSeenId ) {
			return;
		}
		// An unseen change: (re)start the window, so any further cart activity pushes the alert back until the shopper has stopped.
		clearTimeout( settleTimer );
		settleTimer = setTimeout( alertLatest, SETTLE_MS );
	} );

	function alertLatest() {
		// A request still in flight will update the store, and subscribe restarts the window then.
		if ( wp.data.select( STORE ).hasPendingItemsOperations() ) {
			return;
		}
		// Read again rather than using the change that started the timer: a later one may have replaced it.
		const change = getLastChange();
		// Record it before alert(): alert blocks the page, and a queued update
		// must not alert for the same change twice.
		lastSeenId = change.id;
		// alert() freezes the page, so let the cart redraw first otherwise a removed row stays on screen.
		requestAnimationFrame( () => setTimeout( () => window.alert( buildMessage( change ) ), 0 ) );
	}

	function buildMessage( change ) {
		const sku = change.sku?.trim() || null;
		if ( ! sku ) {
			return `You just changed the quantity of this product to ${ change.quantity }`;
		}
		return `You just changed the quantity of ${ change.name } (SKU: ${ sku }) to ${ change.quantity }`;
	}
} )();