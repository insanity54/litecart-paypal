# PayPal Payment Module

LiteCart add-on that adds free **PayPal** payments to your store.

## Features

- ✅ Free (open source, no licensing fees)
- ✅ Supports card payments via PayPal's hosted Checkout page
- ✅ Seamless checkout flow — redirects customer to PayPal approval
- ✅ Automatic payment status update and order marking as paid
- ✅ Configurable client ID / secret, sandbox mode, fee, tax class, etc.
- ✅ Works with LiteCart's existing `mod_payment` orchestrator

## Quick Start

1. Upload this folder to:
   - `includes/modules/payment/pm_paypal.inc.php`
   - `public_html/includes/paypal/`

2. Add the autoloader to your project:
   ```bash
   composer require litecart/litecart-paypal
   ```
   Or copy the `autoload.php` file into your app.

3. In **Admin → Modules → Payment**, enable **PayPal Payment**.

4. Enter your **PayPal Client ID** and **Client Secret** in the settings.

5. Optionally set:
   - **Sandbox**: `1` for testing (uses sandbox URLs), `0` for live
   - **Fee**: amount added per order
   - **Tax Class ID**
   - **Order Status ID**

6. Save! Customers will be redirected to PayPal's secure checkout page.

## Configuration Settings

| Key | Default | Description |
|---|---|---|
| `status` | `1` | Enable/disable the module |
| `client_id` | *(empty)* | Your PayPal REST API Client ID |
| `client_secret` | *(empty)* | Your PayPal REST API Client Secret |
| `sandbox` | `1` | Use sandbox credentials (`paypal_test_...`) for testing |
| `fee` | `0` | Fee added to each order |
| `tax_class_id` | *(empty)* | Tax class applied to the fee |
| `order_status_id` | `0` | Order status assigned to orders made with this method |

## How It Works

1. **`options()`** returns a single payment option: `paypal`.
2. When an item is selected, **`transfer($order)`** creates a new order on PayPal via their Orders API v2, gets the approval link, and redirects the user there.
3. The buyer approves the order on PayPal. When they return to the success URL, **`verify($order)`** checks the order status; if completed, it captures the transaction and marks the order as paid.
4. After processing, **`after_process()`** cleans up stored state.

## Flow Diagram

```
Checkout → options() → select 'paypal' → transfer()
  └─> POST /v2/checkout/orders → approval link
    └─> User approves on paypal.com
      └─> Return to success URL → verify()
        ├─> GET /v2/checkout/orders/{id}
        └─> Capture if needed → mark is_paid=true
```

## Files

- `public_html/includes/modules/payment/pm_paypal.inc.php` — Main module class
- `public_html/includes/paypal/autoload.php` — PSR-4 autoloader
- `public_html/includes/paypal/src/Config.php` — Config factory
- `public_html/includes/paypal/src/Client.php` — PayPal HTTP client
- `public_html/includes/paypal/src/PayPalException.php` — Exception class

## License

Free for everyone. See [LiteCart](https://litecart.net) for more details.
