=== WooBundles ===

Tags: woocommerce, products, bundles
Requires PHP: 7.4
Stable tag: 1.1.0

Create fixed product bundles that contain selected products. Each included
product is added to the cart as its own WooCommerce line, so its live price,
tax class, shipping, and stock behavior continue to use WooCommerce's product
and cart APIs. The bundle's displayed unit price is the sum of its components.

Requirements
------------

- WordPress with WooCommerce installed and active.
- PHP 7.4 or newer.

Install
-------

1. In WordPress, open Plugins > Add New > Upload Plugin.
2. Upload woobundles.zip, install it, and activate it.
3. Ensure WooCommerce is active.

Create a bundle
---------------

1. Go to Products > Add New (or edit a product).
2. Select "Product bundle" in the Product data type selector.
3. In the General tab, search for and select one or more published products.
   Simple products and individual variations can be selected; variable
   parent products and nested bundles cannot.
4. Publish or update the product. The bundle page lists its contents and its
   price is calculated from current component prices.

When a customer adds a bundle to the cart, each component is added using
WooCommerce's cart flow. Only component products appear as cart and order
lines; the bundle product itself is not retained in the cart. Component prices,
taxes, shipping, and stock use WooCommerce's normal product behavior. Cart
quantities for components from the same bundle stay in sync, removing any
component removes that bundle's remaining components, and a failed component
add rolls back the entire operation.

Configuration safety
--------------------

Admin changes require a valid nonce and product-editing permission. Only
published simple products and individual published variations are accepted as
components. Cart adds recheck component eligibility and use WooCommerce's cart
and stock validation. Test on a staging store first; this package has not been
tested against a live WordPress/WooCommerce installation.

Notes
-----

- A bundle with missing, unpublished, or currently unpurchasable components
  cannot be purchased.
- Price and stock are checked using current component products. Changes made
  after a customer has placed an order do not alter that order.
- This plugin intentionally supports fixed bundles only; it does not offer
  customer-selected options, independently configured component quantities,
  or bundle discounts.
