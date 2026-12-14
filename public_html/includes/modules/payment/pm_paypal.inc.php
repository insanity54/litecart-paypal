<?php

declare(strict_types=1);

use LiteCartPayPal\Client;
use LiteCartPayPal\Config;
use LiteCartPayPal\Currency;
use LiteCartPayPal\PayPalException;

require_once __DIR__ . '/../../paypal/autoload.php';

#[AllowDynamicProperties]
class pm_paypal
{
    public $id = __CLASS__;
    public $name = 'PayPal';
    public $description = '';
    public $author = 'insanity54';
    public $version = '1.0.1';
    public $support_link = 'https://github.com/insanity54/litecart-paypal';
    public $website = 'https://github.com/insanity54/litecart-paypal';
    public $priority = 0;

    /** Bundled official PayPal logo used when no custom icon is set. */
    private const DEFAULT_ICON = 'images/payment/paypal.png';

    private ?Client $client = null;
    private bool $clientInitialized = false;

    public function __construct()
    {
        $this->name = language::translate(__CLASS__ . ':title', 'PayPal');
    }

    /**
     * Build a PayPal client from the module settings. Returns null
     * when credentials are incomplete. No network call is made here;
     * the OAuth2 token is fetched lazily by the library on the first
     * API request of the flow.
     */
    private function getClient(): ?Client
    {
        if ($this->clientInitialized) {
            return $this->client;
        }

        $this->clientInitialized = true;

        if (empty($this->settings['client_id']) || empty($this->settings['client_secret'])) {
            $this->client = null;
            return null;
        }

        try {
            // Default to sandbox if the setting is absent or blank;
            // an explicit "0"/false from LiteCart still means live.
            $sandbox = $this->settings['sandbox'] ?? '1';
            if ($sandbox === '' || $sandbox === null) {
                $sandbox = '1';
            }

            $this->client = new Client(Config::fromArray([
                'client_id' => (string) $this->settings['client_id'],
                'client_secret' => (string) $this->settings['client_secret'],
                'sandbox' => $sandbox,
                'timeout' => 30,
            ]));
        } catch (\Throwable $e) {
            if (!empty($this->settings['debug'])) {
                error_log('PayPal client initialization error: ' . $e->getMessage());
            }
            $this->client = null;
        }

        return $this->client;
    }

    private function isConfigured(): bool
    {
        return !empty($this->settings['client_id']) && !empty($this->settings['client_secret']);
    }

    /**
     * Official PayPal logo shown on the checkout page inside the payment
     * option, on top of the small icon thumbnail LiteCart renders next to
     * every payment option.
     */
    private function checkoutLogo(): string
    {
        $src = class_exists('document') && defined('FS_DIR_STORAGE')
            ? document::href_rlink(FS_DIR_STORAGE . self::DEFAULT_ICON)
            : self::DEFAULT_ICON;

        return ' <img src="' . $src . '" alt="PayPal" style="display:block;max-width:150px;height:auto;margin-top:8px;">';
    }

    public function options($items, $subtotal, $tax, $currency_code, $customer)
    {
        if (empty($this->settings['status'])) {
            return;
        }

        // Do not offer a payment method that cannot be used yet.
        if (!$this->isConfigured()) {
            return;
        }

        $method = [
            'title' => $this->name,
            'description' => language::translate(__CLASS__ . ':description', 'Pay with PayPal using your PayPal account or credit card.'),
            'options' => [
                [
                    'id' => 'paypal',
                    'icon' => !empty($this->settings['icon']) ? $this->settings['icon'] : self::DEFAULT_ICON,
                    'name' => language::translate(__CLASS__ . ':title_paypal', 'PayPal'),
                    'description' => language::translate(__CLASS__ . ':description_paypal', 'Complete your purchase through PayPal.') . $this->checkoutLogo(),
                    'fields' => '',
                    'cost' => (float) ($this->settings['fee'] ?? 0),
                    'tax_class_id' => (int) ($this->settings['tax_class_id'] ?? 0),
                    'confirm' => language::translate(__CLASS__ . ':title_confirm_order', 'Confirm Order'),
                ],
            ],
        ];

        return $method;
    }

    public function pre_check($order)
    {
        if (!$this->isConfigured()) {
            return language::translate(__CLASS__ . ':error_not_configured', 'PayPal is not configured. Please enter your PayPal credentials.');
        }

        return false;
    }

    public function transfer($order, $success_url = '', $cancel_url = '')
    {
        $client = $this->getClient();
        if ($client === null) {
            return [
                'error' => language::translate(__CLASS__ . ':error_not_configured', 'PayPal is not configured. Please enter your PayPal credentials.'),
            ];
        }

        try {
            // Persist the draft order first so it has a stable id. The
            // id is sent to PayPal as the purchase-unit reference and
            // checked again on return; without saving, a first-time
            // order would still have id 0 at this point.
            if (empty($order->data['id'])) {
                $order->save();
            }

            [$currencyCode, $formattedTotal] = $this->orderAmount($order->data);

            if ((float) $formattedTotal <= 0) {
                return [
                    'error' => language::translate(__CLASS__ . ':error_invalid_amount', 'The order total must be greater than zero.'),
                ];
            }

            $orderId = (int) ($order->data['id'] ?? 0);
            $storeName = (string) settings::get('store_name');

            $customer = (isset($order->data['customer']) && is_array($order->data['customer']))
                ? $order->data['customer']
                : [];

            $shippingAddress = $customer['shipping_address'] ?? [];
            if (!is_array($shippingAddress) || empty($shippingAddress['address1'])) {
                $shippingAddress = $customer;
            }

            $orderDataPayload = [
                'currency_code' => $currencyCode,
                'total' => $formattedTotal,
                'reference_id' => (string) $orderId,
                'store_name' => $storeName,
                'success_url' => $this->appendParams((string) $success_url, ['order_id' => $orderId]),
                'cancel_url' => (string) $cancel_url,
                'description' => $this->orderDescription($orderId, $storeName),
                'shipping' => $this->normalizeShippingAddress(is_array($shippingAddress) ? $shippingAddress : []),
                'payer' => $this->payerFromCustomer($customer),
            ];

            // Deterministic idempotency key: retrying transfer for
            // the same order and amount replays the same create
            // request instead of leaving orphan PayPal orders behind.
            $requestId = 'litecart-' . $orderId . '-'
                . substr(hash('sha256', $orderId . '|' . $currencyCode . '|' . $formattedTotal), 0, 32);

            $createdOrder = $client->createOrder($orderDataPayload, $requestId);

            $paypalOrderId = (string) ($createdOrder['id'] ?? '');
            if ($paypalOrderId === '') {
                throw new PayPalException('PayPal did not return an order ID.');
            }

            $this->rememberPayPalOrder($paypalOrderId, [
                'order_id' => $orderId,
                'total' => $formattedTotal,
                'currency_code' => $currencyCode,
                'created_at' => date('Y-m-d H:i:s'),
                'status' => (string) ($createdOrder['status'] ?? ''),
            ]);

            $createdStatus = strtoupper((string) ($createdOrder['status'] ?? ''));

            // An idempotent replay on a retried confirm for the same
            // draft order can return the earlier PayPal order after
            // the payer has already approved it (or it was captured
            // before a later verify step failed). Such orders have no
            // approval link anymore. Send the browser to the success
            // URL so verify() re-reads and finalizes the order
            // instead of failing the checkout.
            if ($createdStatus === 'APPROVED' || $createdStatus === 'COMPLETED') {
                return [
                    'action' => $this->appendParams((string) $success_url, ['order_id' => $orderId]),
                    'method' => 'GET',
                    'fields' => [],
                ];
            }

            $approvalLink = $client->getApprovalLink($createdOrder);
            if ($approvalLink === null) {
                throw new PayPalException('PayPal did not return an approval link.');
            }

            return [
                'action' => $approvalLink,
                'method' => 'GET',
                'fields' => [],
            ];
        } catch (\Throwable $e) {
            if (!empty($this->settings['debug'])) {
                error_log('PayPal transfer error: ' . $e->getMessage());
            }

            return [
                'error' => $this->customerError($e, __CLASS__ . ':error_transfer_failed', 'PayPal payment could not be started. Please try again or choose another payment method.'),
            ];
        }
    }

    public function verify($order)
    {
        $client = $this->getClient();
        if ($client === null) {
            return [
                'error' => language::translate(__CLASS__ . ':error_not_configured', 'PayPal is not configured. Please enter your PayPal credentials.'),
            ];
        }

        $paypalOrderId = $this->resolvePayPalOrderId($order);

        if ($paypalOrderId === null || $paypalOrderId === '') {
            return [
                'error' => language::translate(__CLASS__ . ':error_no_transaction', 'No PayPal transaction found for this order.'),
            ];
        }

        // If the session knows this PayPal order, it must belong to
        // this LiteCart order. (The reference_id check against the
        // PayPal API below is the authoritative binding; this stops
        // a token minted for a different order being replayed here.)
        $sessionOrders = session::$data['paypal']['orders'] ?? null;
        $stored = (is_array($sessionOrders) && isset($sessionOrders[$paypalOrderId]) && is_array($sessionOrders[$paypalOrderId]))
            ? $sessionOrders[$paypalOrderId]
            : null;
        if ($stored !== null && !empty($order->data['id'])
            && (int) ($stored['order_id'] ?? 0) !== (int) $order->data['id']) {
            return [
                'error' => language::translate(__CLASS__ . ':error_reference_mismatch', 'The PayPal transaction does not belong to this order.'),
            ];
        }

        try {
            $orderStatus = $client->getOrder($paypalOrderId);
            $status = (string) ($orderStatus['status'] ?? '');

            if ($status === 'APPROVED') {
                try {
                    $orderStatus = $client->captureOrder($paypalOrderId);
                } catch (PayPalException $e) {
                    // Lost-response / double-verify race: PayPal may
                    // already have captured. Re-read instead of
                    // failing a paid order or capturing again.
                    if (!$this->isAlreadyCapturedError($e)) {
                        throw $e;
                    }
                    $orderStatus = $client->getOrder($paypalOrderId);
                }

                // A capture response without purchase units is
                // incomplete; re-read the authoritative order once.
                if (empty($orderStatus['purchase_units']) || !is_array($orderStatus['purchase_units'])) {
                    $orderStatus = $client->getOrder($paypalOrderId);
                }
                $status = (string) ($orderStatus['status'] ?? '');
            }
        } catch (\Throwable $e) {
            if (!empty($this->settings['debug'])) {
                error_log('PayPal verification error: ' . $e->getMessage());
            }

            return [
                'error' => $this->customerError($e, __CLASS__ . ':error_verification_failed', 'PayPal verification failed. Please try again or contact the store if you were charged.'),
            ];
        }

        if ($status !== 'COMPLETED') {
            return [
                'error' => language::translate(__CLASS__ . ':error_not_paid', 'The PayPal payment was not completed. Status: ') . $status,
            ];
        }

        $intent = (string) ($orderStatus['intent'] ?? '');
        if ($intent !== '' && $intent !== 'CAPTURE') {
            return [
                'error' => language::translate(__CLASS__ . ':error_not_paid', 'The PayPal payment was not completed. Status: ') . $status,
            ];
        }

        $purchaseUnits = $orderStatus['purchase_units'] ?? null;
        if (!is_array($purchaseUnits) || count($purchaseUnits) !== 1) {
            return [
                'error' => language::translate(__CLASS__ . ':error_verification_failed', 'PayPal verification failed. Please try again or contact the store if you were charged.'),
            ];
        }

        $unit = $purchaseUnits[0];
        if (!is_array($unit)) {
            return [
                'error' => language::translate(__CLASS__ . ':error_verification_failed', 'PayPal verification failed. Please try again or contact the store if you were charged.'),
            ];
        }

        // The purchase-unit reference is the LiteCart order id we
        // sent at transfer time. It binds this PayPal order to this
        // store order independently of the browser session.
        $expectedReference = (string) (int) ($order->data['id'] ?? 0);
        $actualReference = (string) ($unit['reference_id'] ?? '');
        if ($expectedReference !== '0' && $actualReference !== $expectedReference) {
            return [
                'error' => language::translate(__CLASS__ . ':error_reference_mismatch', 'The PayPal transaction does not belong to this order.'),
            ];
        }

        [$expectedCurrency, $expectedTotal] = $this->orderAmount($order->data);

        $captured = $this->completedCaptures($unit);
        if ($captured === null) {
            return [
                'error' => language::translate(__CLASS__ . ':error_not_paid', 'The PayPal payment was not completed. No transaction found.'),
            ];
        }

        [$transactionId, $capturedTotal, $capturedCurrency] = $captured;

        if ($capturedCurrency !== $expectedCurrency
            || !Currency::amountsEqual($capturedTotal, $expectedTotal, $expectedCurrency)) {
            return [
                'error' => language::translate(__CLASS__ . ':error_amount_mismatch', 'The PayPal order amount does not match the store order.'),
            ];
        }

        // Payer details are recorded for traceability only. A buyer
        // may legitimately pay from a PayPal account whose email
        // differs from the store checkout email, so a mismatch is
        // not a reason to reject a completed capture.
        $payerId = $this->payerValue($orderStatus, 'payer_id');
        $payerEmail = $this->payerValue($orderStatus, 'email_address');

        $metadata = [];
        if ($payerId !== '') {
            $metadata['payer_id'] = $payerId;
        }
        if ($payerEmail !== '') {
            $metadata['payer_email'] = $payerEmail;
        }
        $metadata['paypal_order_id'] = $paypalOrderId;

        $result = [
            'is_paid' => true,
            // Canonical LiteCart 2.7 keys read by order_process.inc.php.
            'transaction_id' => $transactionId,
            'receipt_url' => '',
            // Aliases for other LiteCart versions / integrations.
            'payment_transaction_id' => $transactionId,
            'payment_receipt_url' => '',
            'errors' => '',
            'metadata' => $metadata,
        ];

        $orderStatusId = (int) ($this->settings['order_status_id'] ?? 0);
        if ($orderStatusId > 0) {
            $result['order_status_id'] = $orderStatusId;
        }

        return $result;
    }

    public function after_process($order)
    {
        $orderId = (int) ($order->data['id'] ?? 0);
        if ($orderId <= 0) {
            return;
        }

        // Clean up stored PayPal state for this order only. Our own
        // session namespace plus the order-id match is sufficient;
        // the payment option id may be plain or module-prefixed.
        if (isset(session::$data['paypal']['orders']) && is_array(session::$data['paypal']['orders'])) {
            foreach (session::$data['paypal']['orders'] as $id => $record) {
                if (is_array($record) && (int) ($record['order_id'] ?? 0) === $orderId) {
                    unset(session::$data['paypal']['orders'][$id]);
                }
            }
        }
    }

    public function settings()
    {
        return [
            [
                'key' => 'status',
                'default_value' => '1',
                'title' => language::translate(__CLASS__ . ':title_status', 'Status'),
                'description' => language::translate(__CLASS__ . ':description_status', 'Enables or disables the PayPal module.'),
                'function' => 'toggle("e/d")',
            ],
            [
                'key' => 'client_id',
                'default_value' => '',
                'title' => language::translate(__CLASS__ . ':title_client_id', 'PayPal Client ID'),
                'description' => language::translate(__CLASS__ . ':description_client_id', 'Your PayPal REST API Client ID.'),
                'function' => 'text()',
            ],
            [
                'key' => 'client_secret',
                'default_value' => '',
                'title' => language::translate(__CLASS__ . ':title_client_secret', 'PayPal Client Secret'),
                'description' => language::translate(__CLASS__ . ':description_client_secret', 'Your PayPal REST API Client Secret.'),
                'function' => 'password()',
            ],
            [
                'key' => 'sandbox',
                'default_value' => '1',
                'title' => language::translate(__CLASS__ . ':title_sandbox', 'Sandbox Mode'),
                'description' => language::translate(__CLASS__ . ':description_sandbox', 'Use PayPal sandbox credentials for testing. Disable for live payments.'),
                'function' => 'toggle("e/d")',
            ],
            [
                'key' => 'fee',
                'default_value' => '0',
                'title' => language::translate(__CLASS__ . ':title_payment_fee', 'Payment Fee'),
                'description' => language::translate(__CLASS__ . ':description_payment_fee', 'Adds a payment fee to the order.'),
                'function' => 'decimal()',
            ],
            [
                'key' => 'tax_class_id',
                'default_value' => '',
                'title' => language::translate(__CLASS__ . ':title_tax_class', 'Tax Class'),
                'description' => language::translate(__CLASS__ . ':description_tax_class', 'The tax class for the fee.'),
                'function' => 'tax_class()',
            ],
            [
                'key' => 'order_status_id',
                'default_value' => '',
                'title' => language::translate('title_order_status', 'Order Status'),
                'description' => language::translate('modules:description_order_status', 'Give orders made with this payment method the following order status.'),
                'function' => 'order_status()',
            ],
            [
                'key' => 'icon',
                'default_value' => self::DEFAULT_ICON,
                'title' => language::translate(__CLASS__ . ':title_icon', 'Icon'),
                'description' => language::translate(__CLASS__ . ':description_icon', 'Path to an image to be displayed next to the PayPal option. Defaults to the bundled official PayPal logo.'),
                'function' => 'text()',
            ],
            [
                'key' => 'debug',
                'default_value' => '0',
                'title' => language::translate(__CLASS__ . ':title_debug', 'Debug Logging'),
                'description' => language::translate(__CLASS__ . ':description_debug', 'Write PayPal API errors to the PHP error log.'),
                'function' => 'toggle("e/d")',
            ],
            [
                'key' => 'priority',
                'default_value' => '0',
                'title' => language::translate('title_priority', 'Priority'),
                'description' => language::translate('modules:description_priority', 'Process this module in the given priority order.'),
                'function' => 'number()',
            ],
        ];
    }

    /**
     * The amount to charge for a LiteCart order, as
     * `[currency_code, formatted_amount]`.
     *
     * `ent_order` has no `total` field: `payment_due` is in the store
     * currency and must be converted into the order currency with
     * `payment_due / currency_value` (the same conversion
     * `currency::format_raw()` applies). A legacy `total` key is
     * honoured without conversion for test doubles / older orders.
     *
     * @param array<string, mixed> $orderData
     * @return array{0: string, 1: string}
     */
    private function orderAmount(array $orderData): array
    {
        $currencyCode = strtoupper(trim((string) ($orderData['currency_code'] ?? '')));
        if ($currencyCode === '') {
            $currencyCode = strtoupper(trim((string) settings::get('store_currency_code')));
        }
        if ($currencyCode === '') {
            $currencyCode = 'USD';
        }

        if (isset($orderData['payment_due']) && $orderData['payment_due'] !== '' && $orderData['payment_due'] !== null) {
            $currencyValue = (float) ($orderData['currency_value'] ?? 1);
            if ($currencyValue <= 0) {
                $currencyValue = 1.0;
            }
            $amount = (float) $orderData['payment_due'] / $currencyValue;
        } elseif (isset($orderData['total'])) {
            $amount = (float) $orderData['total'];
        } else {
            $amount = 0.0;
        }

        return [$currencyCode, Currency::format($amount, $currencyCode)];
    }

    /**
     * Resolve the PayPal order id for the return/verify request.
     *
     * PayPal appends `token=<paypal_order_id>` to the return URL, so
     * that is authoritative when present. Otherwise fall back to the
     * most recent order we stored in the session for this LiteCart
     * order. `payment_transaction_id` is deliberately not used: once
     * saved it holds the capture transaction id, not a PayPal order id.
     *
     * @param object $order ent_order
     */
    private function resolvePayPalOrderId($order): ?string
    {
        $orderId = (int) ($order->data['id'] ?? 0);
        $sessionOrders = session::$data['paypal']['orders'] ?? null;
        $sessionOrders = is_array($sessionOrders) ? $sessionOrders : [];

        if (isset($_GET['token']) && is_string($_GET['token']) && trim($_GET['token']) !== '') {
            return trim($_GET['token']);
        }

        $match = null;
        $matchCreatedAt = '';
        foreach ($sessionOrders as $id => $record) {
            if (!is_array($record) || (int) ($record['order_id'] ?? 0) !== $orderId || $orderId <= 0) {
                continue;
            }
            $createdAt = (string) ($record['created_at'] ?? '');
            if ($match === null || strcmp($createdAt, $matchCreatedAt) >= 0) {
                $match = (string) $id;
                $matchCreatedAt = $createdAt;
            }
        }

        return $match;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function rememberPayPalOrder(string $paypalOrderId, array $record): void
    {
        if (!isset(session::$data['paypal']) || !is_array(session::$data['paypal'])) {
            session::$data['paypal'] = [];
        }
        if (!isset(session::$data['paypal']['orders']) || !is_array(session::$data['paypal']['orders'])) {
            session::$data['paypal']['orders'] = [];
        }

        $existingOrderId = (int) ($record['order_id'] ?? 0);
        if ($existingOrderId > 0) {
            foreach (session::$data['paypal']['orders'] as $id => $existing) {
                if (is_array($existing) && (int) ($existing['order_id'] ?? 0) === $existingOrderId && (string) $id !== $paypalOrderId) {
                    unset(session::$data['paypal']['orders'][$id]);
                }
            }
        }

        session::$data['paypal']['orders'][$paypalOrderId] = $record;

        // Bound session growth from abandoned checkouts.
        while (count(session::$data['paypal']['orders']) > 10) {
            $oldestId = array_key_first(session::$data['paypal']['orders']);
            unset(session::$data['paypal']['orders'][$oldestId]);
        }
    }

    /**
     * Sum completed captures in a purchase unit.
     *
     * @param array<string, mixed> $unit
     * @return array{0: string, 1: string, 2: string}|null
     *         [first transaction id, formatted captured total, currency]
     *         or null when there is no completed capture or captures
     *         disagree on currency.
     */
    private function completedCaptures(array $unit): ?array
    {
        $payments = $unit['payments'] ?? null;
        if (!is_array($payments)) {
            return null;
        }

        $captures = $payments['captures'] ?? null;
        if (!is_array($captures) || $captures === []) {
            return null;
        }

        $transactionId = '';
        $total = 0.0;
        $currency = '';

        foreach ($captures as $capture) {
            if (!is_array($capture) || ($capture['status'] ?? '') !== 'COMPLETED') {
                continue;
            }

            $amount = $capture['amount'] ?? null;
            if (!is_array($amount) || !isset($amount['value']) || !is_numeric($amount['value'])) {
                continue;
            }

            $captureCurrency = strtoupper(trim((string) ($amount['currency_code'] ?? '')));
            if ($currency === '') {
                $currency = $captureCurrency;
            } elseif ($captureCurrency !== $currency) {
                return null;
            }

            if ($transactionId === '' && !empty($capture['id'])) {
                $transactionId = (string) $capture['id'];
            }

            $total += (float) $amount['value'];
        }

        if ($transactionId === '' || $currency === '') {
            return null;
        }

        return [$transactionId, Currency::format($total, $currency), $currency];
    }

    /**
     * Read a field from wherever PayPal places payer data on an
     * order: the deprecated top-level `payer` object, or the modern
     * `payment_source.paypal` object.
     *
     * @param array<string, mixed> $orderStatus
     */
    private function payerValue(array $orderStatus, string $field): string
    {
        $payer = $orderStatus['payer'] ?? null;
        if (is_array($payer) && isset($payer[$field]) && is_string($payer[$field]) && trim($payer[$field]) !== '') {
            return trim($payer[$field]);
        }

        $paymentSource = $orderStatus['payment_source'] ?? null;
        if (is_array($paymentSource)) {
            $paypal = $paymentSource['paypal'] ?? null;
            if (is_array($paypal) && isset($paypal[$field]) && is_string($paypal[$field])) {
                return trim($paypal[$field]);
            }
        }

        return '';
    }

    private function isAlreadyCapturedError(PayPalException $e): bool
    {
        $body = (string) $e->responseBody();

        return str_contains($e->getMessage(), 'ORDER_ALREADY_CAPTURED')
            || str_contains($body, 'ORDER_ALREADY_CAPTURED');
    }

    /**
     * @param array<string, mixed> $customer
     * @return array<string, mixed>|null
     */
    private function payerFromCustomer(array $customer): ?array
    {
        $payer = [];

        $email = trim((string) ($customer['email'] ?? ''));
        if ($email !== '') {
            $payer['email_address'] = $email;
        }

        $name = [];
        $givenName = trim((string) ($customer['firstname'] ?? $customer['first_name'] ?? ''));
        if ($givenName !== '') {
            $name['given_name'] = $givenName;
        }
        $surname = trim((string) ($customer['lastname'] ?? $customer['last_name'] ?? ''));
        if ($surname !== '') {
            $name['surname'] = $surname;
        }
        if ($name !== []) {
            $payer['name'] = $name;
        }

        return $payer !== [] ? $payer : null;
    }

    /**
     * Map a LiteCart address (`firstname`, `address1`, `zone_code`, …)
     * to a PayPal shipping_detail. Returns null when the address is
     * too incomplete for PayPal to accept (PayPal then collects /
     * uses the address on file instead of rejecting the order).
     *
     * @param array<string, mixed> $address
     * @return array<string, mixed>|null
     */
    private function normalizeShippingAddress(array $address): ?array
    {
        $addressLine1 = trim((string) ($address['address1'] ?? $address['address_line_1'] ?? ''));
        $countryCode = strtoupper(trim((string) ($address['country_code'] ?? '')));

        if ($addressLine1 === '' || preg_match('#^[A-Z]{2}$#', $countryCode) !== 1) {
            return null;
        }

        $zoneCode = trim((string) ($address['zone_code'] ?? $address['admin_area_1'] ?? ''));

        // PayPal requires admin_area_1 (state/province) for these
        // countries; without it, omit shipping rather than fail.
        $requiresAdminArea1 = ['AR', 'BR', 'CA', 'CN', 'ID', 'IN', 'JP', 'MX', 'TH', 'US'];
        if (in_array($countryCode, $requiresAdminArea1, true) && $zoneCode === '') {
            return null;
        }

        $paypalAddress = ['address_line_1' => $addressLine1];

        $addressLine2 = trim((string) ($address['address2'] ?? $address['address_line_2'] ?? ''));
        if ($addressLine2 !== '') {
            $paypalAddress['address_line_2'] = $addressLine2;
        }
        if ($zoneCode !== '') {
            $paypalAddress['admin_area_1'] = $zoneCode;
        }
        $city = trim((string) ($address['city'] ?? $address['admin_area_2'] ?? ''));
        if ($city !== '') {
            $paypalAddress['admin_area_2'] = $city;
        }
        $postcode = trim((string) ($address['postcode'] ?? $address['postal_code'] ?? ''));
        if ($postcode !== '') {
            $paypalAddress['postal_code'] = $postcode;
        }
        $paypalAddress['country_code'] = $countryCode;

        $shipping = ['address' => $paypalAddress];

        $fullName = trim(
            trim((string) ($address['firstname'] ?? $address['first_name'] ?? ''))
            . ' '
            . trim((string) ($address['lastname'] ?? $address['last_name'] ?? ''))
        );
        if ($fullName === '') {
            $fullName = trim((string) ($address['full_name'] ?? $address['name'] ?? ''));
        }
        if ($fullName !== '') {
            $shipping = ['name' => ['full_name' => $fullName]] + $shipping;
        }

        return $shipping;
    }

    private function orderDescription(int $orderId, string $storeName): string
    {
        $description = 'LiteCart Order #' . $orderId;

        $storeName = trim($storeName);
        if ($storeName !== '') {
            $description .= ' - ' . $storeName;
        }

        // purchase_units[].description is limited to 127 characters.
        return mb_substr($description, 0, 127);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function appendParams(string $url, array $params): string
    {
        $params = array_filter($params, static fn ($value): bool => $value !== '' && $value !== null);
        if ($url === '' || $params === []) {
            return $url;
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url . $separator . http_build_query($params);
    }

    private function customerError(\Throwable $e, string $translationKey, string $fallback): string
    {
        if (!empty($this->settings['debug'])) {
            return $e->getMessage();
        }

        return language::translate($translationKey, $fallback);
    }

    public function install()
    {
    }

    public function uninstall()
    {
    }
}
