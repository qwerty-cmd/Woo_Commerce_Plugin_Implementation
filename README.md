# Cart Quantity Alert

A WooCommerce plugin that alerts a shopper after WooCommerce confirms a quantity change in the block-based Cart.

## What’s included

- `cart-qty-alert/` — installable plugin source: PHP and its enqueued JavaScript.
- This README — installation, implementation, limitations, and troubleshooting notes.

The plugin targets the **block-based Cart** on the WooCommerce Cart page. The classic `[woocommerce_cart]` cart is not implemented in the browser.

## Requirements and installation

### Requirements

- WordPress 6.5 or later
- PHP 7.4 or later
- WooCommerce installed and active
- A WooCommerce Cart page using the **Cart block**. The classic `[woocommerce_cart]` cart is not supported by this browser-side implementation.

### Install the plugin

Choose either method below. In both cases, keep the plugin files together in a folder named `cart-qty-alert`. The main file must end up at `wp-content/plugins/cart-qty-alert/cart-qty-alert.php`, with the JavaScript at `wp-content/plugins/cart-qty-alert/assets/js/cart-alert.js`.

**Option 1: Copy the folder**

1. Copy the `cart-qty-alert` folder from this submission into your WordPress installation’s `wp-content/plugins/` directory. For example, on a typical XAMPP Windows setup, the destination may be `C:\xampp\htdocs\your-site\wp-content\plugins\cart-qty-alert\`.
2. Sign in to WordPress admin and open **Plugins → Installed Plugins**.
3. Find **Cart Quantity Alert** and select **Activate**.

**Option 2: Upload a plugin ZIP**

1. Create a ZIP archive from the `cart-qty-alert` folder only. The ZIP should contain `cart-qty-alert/cart-qty-alert.php` at its top level. Do not ZIP the entire `submission` folder.
2. In WordPress admin, open **Plugins → Add New Plugin → Upload Plugin**.
3. Choose the ZIP file, select **Install Now**, then select **Activate Plugin**.

After activation, confirm the Cart block is on the page selected as the Cart page in **WooCommerce → Settings → Advanced**. Open that page and change a quantity to check that the alert appears after WooCommerce updates the cart.

## What shoppers see

- A change is announced only after WooCommerce accepts and processes it.
- If the product has a SKU: `You just changed the quantity of {product name} (SKU: {sku}) to X`
- If the product has no SKU: `You just changed the quantity of this product to X`
- Removing an item with the bin button is announced as a change to quantity `0`.
- Loading or refreshing the cart does not repeat the previous alert.
- Unchanged quantities do not produce an alert.

The block cart sends individual requests for quantity changes rather than one form submission for several fields. The browser waits for a 500 ms settling period after the latest observed change and for cart-item operations to finish, then alerts for the latest confirmed change. Further changes during that period restart the timer.

## How it works

The server records changes and includes the latest one in WooCommerce’s Store API cart response. The JavaScript watches the Cart block’s data store for that response; it does not inspect the page’s HTML.

1. **`woocommerce_after_cart_item_quantity_update`** runs after WooCommerce applies a quantity change. WordPress hooks let a plugin register a callback at a specific point in WordPress or WooCommerce’s execution. This hook provides the cart item key, old and new quantities, and the cart. The plugin compares old and new quantities as numbers and ignores an unchanged value.
2. **`woocommerce_cart_item_removed`** handles removals separately. A quantity of zero takes WooCommerce’s removal path rather than the quantity-update hook. The plugin reloads the removed product to obtain its name and SKU, then records the change as quantity `0`.
3. The plugin saves the latest change, including an increasing change ID, in the shopper’s WooCommerce session. A session is server-side state associated with the shopper; the ID lets the browser distinguish a new change from one already present when the page loads.
4. **`woocommerce_blocks_loaded`** registers that data as `extensions.cqa` in the Store API cart response. This uses WooCommerce’s endpoint-data extension mechanism, keeping the plugin’s data alongside the cart response rather than making an extra request.
5. The JavaScript waits until the `wc/store/cart` data store has finished loading. On that first load it records the current ID without alerting. It then subscribes to store updates, waits for the settling period, and displays the latest message with `window.alert()`.

Supporting hooks have separate setup purposes:

- **`before_woocommerce_init`** declares compatibility with WooCommerce Cart and Checkout blocks.
- **`wp_enqueue_scripts`** loads `assets/js/cart-alert.js` only when WooCommerce identifies the page as the Cart page. Enqueuing is WordPress’s standard way to load a separate script file; the plugin does not put JavaScript inline in a template.

The main quantity hook is used because it runs after the update, exposes both old and new quantities, and is shared by WooCommerce’s cart implementations. The browser-side listener is specific to the block cart’s data store.

## Flow diagram

This sequence diagram shows how a confirmed change travels from the Cart block to the shopper’s alert:

![Cart Quantity Alert block Cart flow diagram](./cart-qty-alert-flow.png)

## Scope and limitations

- The block Cart must be the configured WooCommerce Cart page. A Cart block placed on an unrelated page is not detected by the `is_cart()` check.
- The classic cart is **not built**. Its server-side quantity changes can be recorded by the shared WooCommerce hook, but this plugin does not include a classic-cart browser listener, so it will not show the alert there. A future adapter could listen for the classic cart’s `updated_cart_totals` event, fetch the Store API cart, and reuse the message logic.
- On the block cart, entering `0` in the quantity control is normalized by WooCommerce to its minimum quantity; use the bin button to remove an item and trigger the `0` alert.
- The alert uses the browser’s blocking `window.alert()` because the brief asks for an alert. A production client implementation might use a styled, non-blocking notice.
- This implementation relies on WooCommerce’s public hook names, Store API extension mechanism, `wc/store/cart` store, and its cart-loading signals. These are dependencies, but WooCommerce DOM or markup changes alone should not affect the plugin because it does not query HTML elements.

## Testing and troubleshooting

Check the full behavior on a staging or local site:

1. **Load and refresh:** Open the configured Cart page, then refresh it. Neither the initial load nor the refresh should show an alert.
2. **Leave the quantity unchanged:** Note an item’s current quantity, enter that same value again, and commit the field. No alert should appear.
3. **Check both message formats:** Increase a product with a SKU, such as AirPods, and verify the alert includes its product name, SKU, and confirmed quantity. Then increase a product without a SKU, such as iPhone 18, and verify the exact fallback: `You just changed the quantity of this product to X`.
4. **Change multiple items:** Change one item, wait for its cart request to finish, then change another item within the 500 ms settling window. Verify the cart retains both confirmed quantities and only one alert appears for the latest change. Waiting for the first request avoids overlapping cart updates.
5. **Remove an item:** Select its bin button. Verify the alert reports the removed product and ends with `to 0`.
6. **Check refresh protection:** After an alert, refresh the Cart page. The same change should not alert again.

If an alert stops working, trace one change through the system and find the first missing step:

1. Confirm this is the configured **block Cart** page and that the plugin is active.
2. In browser DevTools **Network**, check that `cart-alert.js` loads. If it does not, check the page/cart configuration and whether `is_cart()` is true.
3. Change a quantity and inspect the Store API request/response. The response should include `extensions.cqa.last_change`. If it is absent, investigate the PHP hook and Store API registration.
4. In DevTools **Console**, check for JavaScript errors and whether `wp.data.select('wc/store/cart')` is available.
5. On a staging site, enable `WP_DEBUG` and `WP_DEBUG_LOG` in `wp-config.php`, then inspect `wp-content/debug.log` for `[cqa]` entries, WooCommerce deprecation notices, or PHP errors. The plugin logs its diagnostic lines only when `WP_DEBUG` is enabled.
6. If it broke after a WooCommerce update, check whether the hook, Store API extension data, or cart data store contract changed. If it broke after a theme/plugin or caching change, reproduce with a default theme and only WooCommerce plus this plugin, and ensure the cart page and `/wp-json/wc/store/` are not served from stale cache.

## Development assistance disclosure

I used Claude Code as an AI coding assistant to help with parts of the implementation, investigate WordPress and WooCommerce behavior, and assist with debugging and refining the plugin. I made the final design decisions and take responsibility for the submitted work. I’m disclosing this assistance so the development process is represented honestly.
