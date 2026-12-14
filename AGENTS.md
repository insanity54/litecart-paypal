# PayPal Payment Module — AGENTS.md

## Overview

Free PayPal payment module for LiteCart. Customers are redirected to
PayPal's hosted checkout to complete the payment, then return via the
success URL where the order is verified and marked as paid.

The module follows `pm_paypal.inc.php` conventions:

- `options()` returns the PayPal option when `status` is enabled and
  client credentials are present.
- `transfer($order, $success_url, $cancel_url)` saves the draft order
  if it has no id yet, calls the PayPal Orders API v2 to create an
  order, and returns a `GET` redirect to the approval link.
- `verify($order)` captures the order (or checks the status when already
  captured), validates the capture amount/currency, reference, and
  transaction, and surfaces `is_paid => true` plus LiteCart's canonical
  `transaction_id` / `receipt_url` keys on success.
- `pre_check()` refuses to start a transfer when credentials are
  incomplete (settings check only, no network call).

## File Map

| Path in repository                          | Installs to                                  | Purpose |
| ------------------------------------------- | -------------------------------------------- | ------- |
| `public_html/includes/modules/payment/pm_paypal.inc.php` | `includes/modules/payment/pm_paypal.inc.php` | LiteCart module class |
| `public_html/includes/paypal/autoload.php`  | `includes/paypal/autoload.php`               | PSR-4 autoloader (no Composer on store) |
| `public_html/includes/paypal/src/*`         | `includes/paypal/src/*`                      | Config, Client, Currency, exception, Auth/*, Http/* |
| `public_html/images/payment/paypal.png`     | `images/payment/paypal.png`                  | Bundled official PayPal logo (default payment-option icon) |

`AGENTS.md` and `README.md` at the repository root never ship to the store.

## The Order Object

The class is instantiated by `mod_payment` with settings attached. The
`$order` argument is an `ent_order` — everything lives under `$order->data`
(`id`, `currency_code`, `currency_value`, `payment_due`, `items`, `customer`,
`payment_option`, `shipping_option`). There is no `total` field: the
chargeable amount in the order currency is `payment_due / currency_value`.
Customer/address keys use LiteCart names (`firstname`, `lastname`,
`address1`, `postcode`, `zone_code`, `country_code`, `email`), with the
shipping address under `customer.shipping_address` (same keys); the
top-level customer is the billing address. When you need to stash extra
data across the transfer boundary, prefer session-scoped storage under
`session::$data['paypal']`; `payment_transaction_id` holds the final
capture transaction id once the payment succeeds — it is not a PayPal
order id, so never use it to look a PayPal order up.

## Settings Reference

| Key | Type | Purpose |
|-----|------|---------|
| `status` | toggle | Enables/disables the module |
| `client_id` | text | PayPal REST API Client ID |
| `client_secret` | password | PayPal REST API Client Secret |
| `sandbox` | toggle | Use sandbox credentials (`api-m.sandbox.paypal.com`) |
| `fee` | decimal | Flat fee added to each order |
| `tax_class_id` | tax_class | Tax class for the fee |
| `order_status_id` | order_status | Status assigned to orders paid with this method |
| `icon` | text | Path to an image shown next to the payment option |
| `debug` | toggle | Write errors to the PHP error log |
| `priority` | number | Module processing priority |

## PayPal API Notes

- **Orders API v2** — `POST /v2/checkout/orders` with `intent: "CAPTURE"`.
  Response includes `links` with `rel: "approve"` href. The purchase unit
  carries `reference_id`/`custom_id` = LiteCart order id and the converted
  `payment_due`; no line items are sent (they require whole-number
  quantities and a breakdown summing exactly to the total). Shipping goes
  in `purchase_units[].shipping` (`name.full_name` + `address`), payer at
  the top level; `application_context.return_url`/`cancel_url` complete
  the redirect flow. PayPal returns to the return URL with
  `?token=<paypal_order_id>` appended.
- **Capture** — `POST /v2/checkout/orders/{id}/capture` with
  `Prefer: return=representation`. Call only when the order status is
  `APPROVED`; a `COMPLETED` order must never be captured again.
- **Get order** — `GET /v2/checkout/orders/{id}` to re-read status.
- **OAuth2** — `POST /v1/oauth2/token` with Basic auth
  (`client_id:client_secret`) and `grant_type=client_credentials`; the
  library token provider caches the token per PHP request.
- **Idempotency** — create/capture send `PayPal-Request-Id`; create keys
  are derived from order id + currency + amount, capture keys from the
  PayPal order id, so retries cannot create or capture twice.
- Errors throw `PayPalException` carrying the HTTP status and PayPal's
  `name`/`details`/`debug_id`; only surface detail to customers when the
  module's `debug` setting is on.

Amounts are formatted per currency exponent (`LiteCartPayPal\Currency`:
JPY/HUF/TWD etc. have no decimals, KWD/TND have three) and compared as
formatted strings, to avoid IEEE-754 rounding bugs.

## Configuration Differences from LiteCart Defaults

- The module is the first PayPal module in this repository. Other LiteCart
  payment add-ons are paid; this one is deliberately free for small business
  owners — do not add licensing or upsell logic.
- `geo_zones` is not implemented. PayPal is available wherever the store's
  currency is supported.
- `after_process()` only cleans up session state; it never touches the
  database.
- No custom admin app and no vmods: settings are managed through
  LiteCart's standard Modules → Payment UI (`abs_module` persists the
  `settings()` definitions as JSON). `verify()` must return LiteCart's
  canonical `transaction_id` / `receipt_url` keys (older aliases are
  also returned for compatibility).

## Testing / Validation

Automated checks (lint, PHPStan level 6 on the library, PHPUnit with a
fake HTTP client — no network or LiteCart install needed):

```bash
composer install
composer check
```

Manual smoke test against the sandbox:

1. Create a sandbox app at <https://developer.paypal.com/apps/>.
2. Put the Client ID / Secret in the module settings; leave **Sandbox**
   enabled.
3. Place a test order and pay with the sandbox buyer account
   shown under **Accounts → Sandbox**.
4. Confirm the order shows as paid with the PayPal transaction id in the
   admin order view.

With the live credentials (sandbox disabled), the same flow hits
`api-m.paypal.com` and places real charges — never test the live endpoint
with a real card.
