=== Tagalong Gifts for WooCommerce ===
Contributors: moodithegamer
Tags: woocommerce, coupon, free gift, gift, promotion
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.3.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Give customers a free product when they apply a coupon. Choose the gift on the coupon screen and it's added to the cart at no cost.

== Description ==

Run offers like "Use code FREEMUG and get a mug free" with the coupons you already use.

Choose a **Free gift product** on any coupon. When a customer applies that coupon, one of that product is added to their cart for free. The gift tags along with the coupon: remove the coupon and the gift goes too, and the other way round. The gift is clearly labelled on the order, so whoever packs it knows why it's there.

= Features =

* **Adds the gift automatically** when the coupon is applied.
* **Really free.** The gift is priced at 0 in the cart total, not just labelled "Free".
* **One gift per coupon.** The customer can't raise the gift's quantity. If they also buy the same product, those units stay paid and appear as a separate line.
* **Coupon and gift stay together.** Remove one and the other goes too, including when WooCommerce drops the coupon because its rules are no longer met (for example, minimum spend).
* **Refuses a coupon whose gift isn't available** (out of stock, deleted or not for sale), with a clear message.
* **Comes with a purchase.** The gift needs another product in the cart, so nobody checks out with only the free item. You can turn this off for a coupon, for example to give away samples.
* **Coupon links.** Copy a link from the coupon and share it in emails or on social media. Customers don't have to type the code, and if their cart is empty, the gift is added with their first product.
* **Shows problems to you first.** The coupon list has a Free gift column, and warns you when a gift is out of stock, unpublished or has no price.
* **Labelled everywhere:** "Free gift: coupon freemug" in the cart, checkout, order emails, My Account and the order screen, plus a private order note.
* **Works with the Cart and Checkout blocks and the classic cart and checkout.**
* **Compatible with High-Performance Order Storage (HPOS).**
* Uses WooCommerce's own coupon rules: expiry dates, minimum spend, usage limits and so on.
* No settings page, no extra database tables, no scripts. A few lines of CSS for the gift label load on the cart, checkout and account pages only, and use your theme's font and colors.

= For developers =

* `tagalong_gift_coupon_map`: map coupon codes to product or variation IDs in code.
* `tagalong_gift_product_id`: decide the gift for a coupon at runtime.
* `tagalong_gift_needs_purchase`: decide in code whether the gift needs another product in the cart.
* `tagalong_remove_coupon_with_gift`: return `false` to keep the coupon when the gift is removed.
* `tagalong_free_price_html`: change the "Free" label in the classic cart.

The source code and end-to-end tests are on [GitHub](https://github.com/Mahmooodsaeed/Tagalong-Gifts-for-WooCommerce).

== Installation ==

1. Install and activate WooCommerce.
2. Go to **Plugins → Add New Plugin**, search for "Tagalong Gifts for WooCommerce", then install and activate it.
3. Go to **Marketing → Coupons** and create or edit a coupon.
4. On the **General** tab, search for a product under **Free gift product**. For a gift-only coupon, use **Fixed cart discount** with **Coupon amount 0**.
5. Publish the coupon.

== Frequently Asked Questions ==

= Which products can be a gift? =

A simple product, or one exact variation such as "Hoodie – Medium". Variable products can't be chosen, because the customer would need to pick options. The product needs a price and must be in stock. The customer never pays that price.

= How do I stop people buying the gift on its own? =

Edit the gift product and set **Catalog visibility** to **Hidden**. It can still be given as a gift.

= Can customers get the gift without buying anything? =

Not by default. The coupon needs another product in the cart, and if the customer removes that product, the gift and the coupon go too. To give the gift away with no purchase, check **Gift without a purchase** on the coupon's General tab. To require a certain amount, use WooCommerce's own **Minimum spend**.

= Does the gift count towards the coupon's own rules? =

No. The gift is ignored when WooCommerce checks minimum spend, required products, excluded products and sale items. Only what the customer is buying counts.

= How do I share a coupon as a link? =

Open the coupon and copy the **Coupon link** on the General tab. It looks like `yourstore.com/shop/?apply_coupon=freemug`. You can add `?apply_coupon=freemug` to any page of your store, or `?add-to-cart=123&apply_coupon=freemug` to add a product and its gift with one link. If the cart doesn't qualify yet, the coupon is saved and applied as soon as it does. Links work for coupons that have a free gift.

= Can a coupon give a discount as well as a gift? =

Yes. Set the coupon's discount type and amount as usual, then also choose a free gift product.

= What happens if the gift runs out of stock? =

New customers can't apply the coupon. They see "Sorry, the free gift for this coupon is out of stock right now." A customer who already has the gift in their cart gets WooCommerce's usual out-of-stock message at checkout, as with any product.

= Can the customer choose between several gifts? =

Not at the moment. Each coupon gives one specific product.

= Does it work when I add a coupon to an order in the admin? =

The coupon is applied, but the gift isn't added automatically. Add the gift product to the order by hand.

= What does it store, and what happens when I delete the plugin? =

It stores the chosen gift and the "Gift without a purchase" setting on each coupon, a hidden marker on gift order lines, and a flag on orders that got a gift note. Deleting the plugin removes the coupon settings. Past orders keep their gift details.

== Screenshots ==

1. The classic cart: the gift is shown as Free, its quantity is fixed, and the total doesn't include it.
2. The block cart: the gift's original price is crossed out and its quantity can't be changed.
3. Choose the Free gift product on the coupon's General tab, and copy the link to share.
4. The order screen shows the gift line and the coupon that added it.

== Changelog ==

= 2.3.0 =
* New: coupon links. Copy the **Coupon link** from a gift coupon and share it. If the customer's cart is empty or doesn't qualify yet, the coupon is saved and applied as soon as it does.
* Improved: the label under a gift is shorter, and shows the coupon code in a small tag that uses your theme's font and colors.

= 2.2.0 =
* Changed: the gift now needs another product in the cart, so customers can't check out with only the free gift. To allow that for a coupon, check the new **Gift without a purchase** box.
* New: Free gift column in the coupon list, and a warning on the coupon, when a gift is out of stock, unpublished, deleted or has no price.
* New: `tagalong_gift_needs_purchase` filter.
* Fixed: "Order again" added the old free gift to the cart at full price. The gift is now left out.
* Fixed: the gift counted towards its own coupon's rules. A coupon that requires a product stayed valid because of the free one, and a coupon that excludes the gift or sale items disappeared without a message.
* Fixed: when the last unit in stock was already in the cart, the block cart dropped the coupon without saying why. It now shows a message.
* Fixed: the `tagalong_remove_coupon_with_gift` filter had no effect.
* Fixed: `tagalong_gift_product_id` now runs on every lookup, so it can react to cart changes within the same request.

= 2.1.1 =
* Tested with WordPress 7.2 and WooCommerce 11.4.
* Uses WooCommerce's current cart API to decide whether the coupon row shows "Free gift", instead of an older property kept only for backward compatibility.

= 2.1.0 =
* First release on WordPress.org.
* Renamed to Tagalong Gifts for WooCommerce. Code prefix changed from `gcl_` to `tagalong_`. If you installed 2.0.0 from GitHub, choose the gift on your coupons again after updating.
* The coupon screen checks its security token and user permission itself before saving.

= 2.0.0 =
* Rewritten as a plugin: gift chosen on the coupon screen, gift really free and locked to quantity 1, coupon codes match in any letter case, Cart and Checkout blocks and HPOS supported, order note fixed, unavailable gifts refuse the coupon.

= 1.0.0 =
* Original code snippet.

== Upgrade Notice ==

= 2.3.0 =
New: share a gift coupon as a link. The gift label in the cart is shorter and clearer. No changes to your settings.

= 2.2.0 =
Fixes "Order again" charging for the free gift. Gifts now need another product in the cart. To give one away with no purchase, check "Gift without a purchase" on the coupon.

= 2.1.1 =
Tested with WordPress 7.2 and WooCommerce 11.4. No changes to your settings.

= 2.1.0 =
First WordPress.org release. If you used 2.0.0 from GitHub, choose the gift on your coupons again.
