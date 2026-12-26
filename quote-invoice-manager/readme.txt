=== Quote & Invoice Manager ===
Contributors: chrism2015a
Tags: quotes, invoices, woocommerce, billing, pdf
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 0.10.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create custom quotes, get them approved, and generate WooCommerce-payable invoices.

== Description ==

Quote & Invoice Manager gives you a SproutInvoice-style workflow inside WordPress:

* Build custom quotes with line items, discounts, tax, notes and auto-numbering.
* Clients approve or decline quotes from the front end via shortcodes.
* One click turns an approved quote into an invoice with a payable WooCommerce order — any Woo gateway works.
* Invoices auto-mark as paid when the WooCommerce order is completed.

== Installation ==

1. Upload the `quote-invoice-manager` folder to `/wp-content/plugins/`.
2. Activate through the Plugins screen.
3. Configure under Quotes → Settings.

== Licensing ==

Quote & Invoice Manager requires a license key. Keys are sold through the
WooCommerce License Manager store at https://hotmess.group.

After activating the plugin, go to Quotes → Settings and enter your license key
in the License panel. The key is validated against the store; until it validates,
the customer-facing side (the portal, quote/invoice views, and turning invoices
into payable WooCommerce orders) stays off. The admin screens — creating and
editing quotes and invoices — remain available so you can always enter or replace
a key.

The license is re-checked automatically once a day so a revocation is noticed
even on a quiet site, and a short grace window keeps the site working through a
temporary store outage.

== Changelog ==

= 0.10.1 =
* Changed: plugin author is now "Mottershead IT Services" (with an author URI), matching the branding used elsewhere. The WordPress.org contributor slug is unchanged.

= 0.10.0 =
* Feature: the plugin now requires a license key, validated against the WooCommerce License Manager store at hotmess.group. Enter it under Quotes → Settings. Until it validates, the customer-facing side (portal, quote/invoice views, and turning invoices into payable WooCommerce orders) is gated off, while the admin screens stay reachable so a key can always be entered or replaced. Includes a masked key field, a daily automatic re-check (so a revocation is caught even on a quiet site), and a grace window so a temporary store outage does not take a working site offline. See the Licensing section.

= 0.9.0 =
* Feature: when a quote has been approved (and once invoiced), the quote page now shows a direct link to the invoices page (the client portal) so customers can find their invoice and payment link without hunting through emails.

= 0.8.2 =
* Fix (root cause of the "no payment methods on the order-pay page" issue): the order-pay payment URL built by the plugin was missing the pay_for_order=true argument. WooCommerce only renders the payment form (gateways + Pay button) when the order-pay request carries BOTH pay_for_order=true and the order key; without pay_for_order it shows the order-details receipt view instead, with no way to pay. The payment URL now includes pay_for_order=true, matching WooCommerce core's get_checkout_payment_url(). This restores the payment methods and Pay button on the order-pay page.

= 0.8.1 =
* Improvement: hardened the order-pay form-pay template override. It now runs at the highest filter priority and is reinforced by a wc_get_template safety filter, so the bundled complete payment form is always used for order-pay even if the active theme ships an incomplete checkout/form-pay.php. (Note: the missing pay_for_order argument — fixed in 0.8.2 — was the actual cause of the payment form not appearing.)

= 0.8.0 =
* Feature: quote and invoice numbers can now use a date + daily sequence format (e.g. QTE-20261213-001, INV-20261213-001). The sequence resets each day. Choose between "Date + daily sequence" (new default) and the legacy "Sequential" format per document type under Quotes → Settings.
* Feature: added a Client Address (billing address) field to quote and invoice creation. The address is copied from quote to invoice, shown on the quote/invoice document ("Bill To"), included in quote and invoice emails, and set as the WooCommerce order's billing address so it appears on the order-pay page and in order records.
* Fix: the WooCommerce order-pay (checkout payment) page now always renders the payment methods and Pay button. Previously a theme-shipped incomplete checkout/form-pay.php could show only the order details with no way to pay. The plugin now bundles a complete order-pay template (matching WooCommerce core) and uses it via the woocommerce_locate_template filter.

= 0.7.10 =
* Fix: WooCommerce payment (order-pay) URLs are now built against the checkout page permalink. Previously wc_get_endpoint_url() was called without a base, so on a quote/invoice (or portal) request it produced an endpoint URL under that page's permalink (e.g. /invoices/<slug>/order-pay/<id>/) which WordPress canonicalised back to the document URL — a redirect loop that prevented customers from reaching the payment page. This also fixes the 0.7.9 stale-link forwarding, which looped for the same reason.

= 0.7.9 =
* Fix: a stale/legacy payment link of the form /invoices/<invoice>/?key=wc_order_... (the invoice permalink carrying a WooCommerce order-pay key) no longer gets bounced to the portal login — the portal now forwards it to the order's real WooCommerce checkout payment page, so customers can pay straight away. The order-pay key is verified against the order linked to the invoice before forwarding.

= 0.7.8 =
* Fix: portal login/registration handlers now run before the emailed-link handler and document gating, so a portal form POST carrying redirect_to=<document URL> can no longer be re-redirected to the registration view — after logging in or registering, customers land back on the quote/invoice they came from (and can then pay).
* Fix: portal login/registration validation errors are now actually displayed to logged-out visitors (previously keyed to user 0 and skipped) and keep the redirect_to context, so failed attempts no longer silently drop the customer.
* Fix: login/register switch links ("Create one" / "Log in") preserve the redirect_to parameter instead of dropping it.
* Fix: the [qim_invoice] shortcode and the invoice document renderer no longer let a failed WooCommerce order creation abort the page — order creation is wrapped against throwables and only attempted for unpaid invoices without an order.
* Fix: invoice emails now guarantee a payment URL — if no payable order exists one is created at send time, with the document URL (then permalink) as a last-resort fallback, so the "Pay Securely Now" button never goes out empty.
* Fix: customers whose email already has an account are sent to the portal login (not the registration form) when clicking a quote/invoice link or landing on a gated document, so they are never told to "create an account" they already have.

= 0.7.7 =
* Fix: the invoice "Pay Now" button could send the customer to the portal registration page instead of the WooCommerce checkout — the pay URL silently fell back to the invoice permalink (which the portal gates behind login/registration) when no live payment order existed. The permalink fallback is now opt-in and every customer-facing pay link (portal list, invoice page, [qim_invoice] shortcode, emails, admin payment link) suppresses it.
* Fix: refunded/cancelled/failed payment orders no longer count as payable, so a stale Pay link can no longer point at a dead checkout.
* Fix: logging in through the portal now claims documents addressed to the account's email (previously only registration did), so existing invoices and their Pay links appear immediately after login.

= 0.7.6 =
* Fix: fatal "Call to undefined function user_exists()" when submitting the portal registration form — user_exists() is not a WordPress function; the existing-email check now uses get_user_by( 'email', ... ) only.

= 0.7.5 =
* Fix: internal errors recorded via QIM_Emails::record_error() (invoice creation failures, WooCommerce order creation failures) are now also written to the persistent email log on the settings screen — previously they only appeared in a 5-minute admin transient notice and were lost once dismissed.
* Fix: a failed wp_mail() no longer writes a duplicate row into the email log (the send failure was logged twice — once as a send row, once as an internal error row).
* Fix: stale comment/message claimed the invoice post type requires WooCommerce to be active; it has always been registered unconditionally since 0.7.2.

= 0.7.4 =
* Fix: registration redirect sent the client name as ?name=, a reserved WordPress query var — WP matched it as a post slug and returned 404 for logged-out visitors clicking emailed quote/invoice links. The name is now sent as ?qim_name= (registration form prefills as before).

= 0.7.3 =
* Fix: fatal "Call to undefined method WP::get()" in QIM_Urls::redirect_legacy() — read the resolved pagename from query vars instead of the nonexistent WP::get() method (introduced in 0.7.1).

= 0.7.2 =
* Fix: quote and invoice rewrite slugs no longer read from settings at registration time (settings may not be loaded yet) — fixed defaults "quotes" and "invoices" are used, matching the portal routing.

= 0.3.0 =
* New: front-end document renderer for quotes and invoices. Their permalinks now display a full quote/invoice (items table, totals, notes, Approve/Decline or Pay Now button) inside your theme instead of a blank page.
* New: `qim_before_document` / `qim_after_document` action hooks for theme customisation.
* Fix: approve/decline can now be submitted directly from the quote page.

= 0.2.2 =
* Fix: quote/invoice post types no longer register `editor` support or REST exposure at registration time, so the block editor cannot appear on quote/invoice screens — the items table is the only editing surface.
* Fix: quote/invoice editor screen hides leftover editor placeholders and emphasises the title field.

= 0.2.1 =
* Fix: the standard WordPress editor no longer appears on quote/invoice screens — the items table is now the main editing surface.
* Fix: quote/invoice meta boxes are forced visible and cannot be accidentally hidden via Screen Options.

= 0.2.0 =
* New: add items from the WooCommerce catalogue (searchable picker) or as custom items, in both quotes and invoices.
* New: invoice editor — edit line items, discount and status directly; totals recalculate and the WooCommerce order resyncs on save (paid orders are never modified).
* Items now record their source (catalogue product or custom) and catalogue items use their real product on the WooCommerce order.

= 0.1.0 =
* Initial release: quotes, approval workflow, invoice generation, WooCommerce payable orders, shortcodes, settings page.