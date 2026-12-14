# PayPal Payment Module

[![Nightly](https://github.com/insanity54/litecart-paypal/actions/workflows/nightly.yml/badge.svg)](https://github.com/insanity54/litecart-paypal/actions/workflows/nightly.yml)

A free [LiteCart](https://www.litecart.net) add-on that adds **PayPal**
payments to your store. Customers are redirected to PayPal's hosted
Checkout page, approve and pay there (PayPal balance, bank, or card
where PayPal offers it), then return to your store, where the order
is captured and marked as paid.

The module is free for everyone — no licensing or upsell logic — so
small businesses can simply install it and start taking payments.

## Features

- PayPal Orders API v2 (`intent: CAPTURE`) with browser redirect to the
  PayPal approval page — no card data ever touches your store.
- Sandbox/live toggle — enter the credentials for the matching PayPal app.
- Optional flat payment fee with tax class, and an order status that
  paid PayPal orders are moved to.
- Honours LiteCart's own totals: the charged amount is
  `payment_due / currency_value` in the order's currency, exactly as
  displayed to the customer, formatted with the currency's PayPal
  decimal places (JPY has none, KWD/TND have three).
- On return, the PayPal order is re-read and captured if necessary,
  then verified before the order is marked paid:
  - the completed capture total and currency must match the store order,
  - the purchase-unit reference must be this store order's id,
  - capture must be `COMPLETED` with a transaction id.
- Idempotent requests: creating and capturing orders send
  `PayPal-Request-Id` keys, so a retry or a refreshed return page
  cannot double-charge or double-capture.
- No custom admin pages and no vmods: configuration lives in the
  standard LiteCart module settings.

## Requirements

- LiteCart 2.7.x
- PHP 8.1 or newer with the cURL and JSON extensions
- A PayPal account. Create a sandbox app at
  <https://developer.paypal.com/apps/> to test before going live.

## Installation

1. Copy the contents of this repository's `public_html/` folder into
   your store's `public_html/` folder, keeping the structure:

   - `includes/modules/payment/pm_paypal.inc.php`
   - `includes/paypal/autoload.php`
   - `includes/paypal/src/*` (`Client`, `Config`, `Currency`,
     `PayPalException`, `Auth/*`, `Http/*`)
   - `images/payment/paypal.png` (bundled official PayPal logo, used as
     the default payment-option icon)

   The bundled `autoload.php` registers the add-on's classes; there
   is no Composer step on the store.

2. In **Admin → Modules → Payment**, install and enable **PayPal**.

3. Enter your PayPal **Client ID** and **Client Secret** (from
   <https://developer.paypal.com/apps/>). Leave **Sandbox Mode**
   enabled while testing.

4. Optionally set a payment **Fee**, its **Tax Class**, the **Order
   Status** paid orders should receive, an **Icon** path, and
   **Debug Logging**.

5. Place a test order. With sandbox enabled, pay with a sandbox
   buyer account from **Accounts → Sandbox** in the PayPal developer
   dashboard. The LiteCart order should show as paid with the PayPal
   capture transaction id.

> With sandbox disabled the module uses live credentials and places
> real charges — never test the live endpoint.

## Configuration Settings

Managed in **Admin → Modules → Payment → PayPal** and stored by
LiteCart in the module's settings (the client secret uses LiteCart's
masked password field; anyone with admin access to the store can
view module settings, so restrict admin accounts accordingly).

| Key | Default | Description |
|---|---|---|
| `status` | `1` | Enable/disable the module. The payment option is only offered when credentials are also present. |
| `client_id` | *(empty)* | PayPal REST API Client ID |
| `client_secret` | *(empty)* | PayPal REST API Client Secret |
| `sandbox` | `1` | Use `api-m.sandbox.paypal.com` with sandbox credentials; disable for `api-m.paypal.com` live payments |
| `fee` | `0` | Flat fee added to each order |
| `tax_class_id` | *(empty)* | Tax class applied to the fee |
| `order_status_id` | *(empty)* | Order status for paid orders; leave empty to keep the order's current status |
| `icon` | `images/payment/paypal.png` | Path to an image shown next to the PayPal option; defaults to the bundled official PayPal logo |
| `debug` | `0` | Log detailed PayPal API errors to the PHP error log and show them in place of the generic customer message |
| `priority` | `0` | Module processing priority |

## How It Works

1. **`options()`** offers one payment option, `paypal`, when the
   module is enabled and configured.
2. **`pre_check($order)`** blocks checkout early if the PayPal
   credentials are missing (no network call is made).
3. **`transfer($order, $success_url, $cancel_url)`** saves the draft
   order if it has no id yet (so its id can be used as the PayPal
   purchase-unit reference), creates a PayPal order with
   `POST /v2/checkout/orders` (`intent: CAPTURE`, converted
   `payment_due`, shipping address and payer email when available),
   stores the PayPal order id in the session, and redirects the
   buyer to the approval link.
4. The buyer approves on PayPal and is redirected back with
   `?token=<paypal_order_id>`. **`verify($order)`** re-reads the
   order, captures it if it is still `APPROVED` (an
   already-`COMPLETED` order is never captured again), and validates
   the capture amount/currency, the order reference, and the
   capture transaction before returning `is_paid` with
   `transaction_id` (LiteCart's canonical key) and the configured
   order status.
5. **`after_process($order)`** removes the stored PayPal order from
   the session. It never writes to the database directly — LiteCart
   saves the order, transaction id, and paid date itself.

Two deliberate choices worth knowing:

- **No line items are sent to PayPal.** Orders v2 items require
  whole-number quantities and a breakdown summing exactly to the
  total; LiteCart totals include shipping, discounts, and fees, and
  quantities can be fractional. The amount alone is valid, so the
  buyer sees your store name and order description instead.
- **The payer email is not required to match the checkout email.**
  Buyers can legitimately pay from a different PayPal account. The
  payer id/email are kept as metadata for traceability, while the
  capture amount, currency, and order reference are the checks
  that decide whether the order is marked paid.

## Development

The library in `public_html/includes/paypal/` is framework-free and
covered by PHPUnit tests with a fake HTTP client (no network):

```bash
composer install
composer check   # lint + PHPStan (level 6) + PHPUnit
```

`composer.lock` is included. PHP itself is not bundled — use any
PHP 8.1+ CLI with Composer, e.g. `docker run --rm -v "$PWD:/app" -w /app composer:2 composer check`.

## Releases

Every commit builds `build/litecart-paypal-v<version>.zip` and publishes
it to the GitHub Release for the current module version, via the husky
pre-commit hook and the GitHub CLI (`gh`). The hook needs `zip`, plus an
authenticated `gh` (`gh auth login`) to publish — without `gh` it still
builds the zip locally and skips publishing. Re-committing at the same
version refreshes that release's zip; bump `$version` in
`pm_paypal.inc.php` for a new release. The zip holds the contents of
`public_html/` at its root, ready to upload into a LiteCart store or
share on the LiteCart add-ons site. Run `npm install` once to enable
husky; `git commit --no-verify` skips the hook.

## Files

- `public_html/includes/modules/payment/pm_paypal.inc.php` — LiteCart module class
- `public_html/includes/paypal/autoload.php` — PSR-4 autoloader for store installs without Composer
- `public_html/includes/paypal/src/Config.php` — credentials, endpoint, timeout
- `public_html/includes/paypal/src/Auth/*` — OAuth2 client-credentials token provider (cached per request)
- `public_html/includes/paypal/src/Client.php` — Orders API v2 client (create / get / capture)
- `public_html/includes/paypal/src/Currency.php` — PayPal amount formatting per currency
- `public_html/includes/paypal/src/Http/*` — HTTP transport (cURL) behind an interface
- `public_html/includes/paypal/src/PayPalException.php` — API/transport exceptions with PayPal error details
- `public_html/images/payment/paypal.png` — bundled official PayPal logo used as the default payment-option icon

`README.md` and `AGENTS.md` at the repository root never ship to the store.

## Created by

This code is freely provided by Chris Grimmett with the goal of helping
fellow small business owners set up a shop. If it has helped you, please
consider making a donation via [PayPal](https://www.paypal.com/paypalme/djcrispy),
[Liberapay](https://liberapay.com/insanity54/), or
[Bitcoin](https://btcpayserver.grimtech.net/api/v1/invoices?storeId=4DAiqBz5H3BPi7Ye4r1iMkRE36kPPqU3JmAmSnm6WjZd&price=1&currency=USD).

## License

Free for everyone. See [LiteCart](https://litecart.net) for more details.
