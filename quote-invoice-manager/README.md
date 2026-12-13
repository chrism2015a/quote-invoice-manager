# Quote & Invoice Manager

A lightweight WordPress plugin (SproutInvoice-style workflow) that lets you:

1. **Create custom quotes** — line items, quantities, unit prices, discounts, tax, notes/terms, validity date, and auto-numbering (e.g. `QTE-0001`).
2. **Get quotes approved** — clients approve or decline from the front end via shortcodes (with optional email notifications).
3. **Generate invoices from approved quotes** — one click creates an invoice (`INV-0001`) and, when WooCommerce is active, a matching **payable WooCommerce order**. The invoice page shows a **Pay Now** button that goes straight to WooCommerce checkout, so any Woo payment gateway works.

## Requirements

- WordPress 6.0+
- PHP 7.4+
- WooCommerce (optional but required for online payments)

## Installation

1. Upload the `quote-invoice-manager` folder to `/wp-content/plugins/`.
2. Activate the plugin through the *Plugins* screen.
3. (Recommended) Go to **Quotes → Settings** to set your business details, numbering prefixes, default tax rate and email notifications.

## Usage

### Creating a quote

- Go to **Quotes → Add New Quote**.
- Fill in the client, add line items — either **custom items** (description, qty, unit price) or **from the WooCommerce catalogue** via the "Add from Catalogue" search picker — plus optional discount, tax rate and notes.
- The quote number is assigned automatically on first save.

### Approval workflow

Quote statuses: `Draft → Sent / Awaiting Approval → Approved → Invoiced` (plus `Declined` / `Expired`).

Set the status in the **Workflow** box on the quote editor, or let the client approve from the front end using the shortcodes below.

### Generating an invoice

When a quote is **Approved**, click **Generate Invoice** (quote editor sidebar or the Quotes list). This:

- Creates an invoice post with its own number and due date.
- Creates a WooCommerce order whose total exactly matches the invoice (line items + discount/tax reconciliation lines). Catalogue items use their real product; custom items use a generated placeholder product.
- Marks the quote as **Invoiced**.

### Editing invoices

Open any invoice under **Invoices** to edit its line items (catalogue or custom), discount, client details and status (Unpaid / Paid / Void). Saving recalculates the totals and **resyncs the WooCommerce order** — except for orders that are already paid or completed, which are never modified.

### Front-end shortcodes

| Shortcode | Purpose |
| --- | --- |
| `[qim_quotes]` | Lists the logged-in client's quotes with status badges. |
| `[qim_quote id="123"]` | Full quote view with **Approve** / **Decline** buttons. |
| `[qim_invoice id="456"]` | Invoice view with a **Pay Now** button linking to WooCommerce checkout. |

### Payments

Invoice payment uses standard WooCommerce orders, so **any** WooCommerce payment gateway (Stripe, PayPal, bank transfer, etc.) works out of the box. When an order moves to *Processing* or *Completed*, the invoice is automatically marked **Paid**.

## Versioning

This project follows:

- `x.x.1` — minor changes and bug fixes
- `x.1.x` — new features
- `1.x.x` — breaking changes

## License

GPL-2.0-or-later