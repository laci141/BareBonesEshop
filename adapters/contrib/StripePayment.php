<?php
/**
 * BareBones Shop — Stripe Payment Adapter
 * Uses Stripe Checkout (hosted flow) via raw HTTP API.
 * Zero external dependencies — curl only.
 */
class StripePayment implements IdempotentRefundAdapter, RefundLookupAdapter, HostedCheckoutAdapter, CancellablePaymentAdapter, SignedWebhookPaymentAdapter {
    /** The refund metadata key that carries the shop's refund key (the payment_refund job's idempotency key). */
    public const REFUND_KEY_METADATA = 'bbe_refund_key';

    private string $secretKey;
    private string $webhookSecret;
    private string $marker;
    private array $checkout;

    /** Managed Payments (Stripe is the seller) is a preview feature: its sessions need this API version. */
    private const MANAGED_PAYMENTS_API_VERSION = '2026-03-25.preview';

    public function __construct(array $cfg) {
        $this->checkout = is_array($cfg['stripe_checkout'] ?? null) ? $cfg['stripe_checkout'] : [];
        $this->secretKey = $cfg['stripe_secret_key'] ?? '';
        $this->webhookSecret = $cfg['stripe_webhook_secret'] ?? '';
        $this->marker = self::marker($cfg);
    }

    /** This shop's mark on its payments (metadata[app]) when several applications share the Stripe account; '' = none. */
    public static function marker(array $cfg): string {
        return trim((string)($cfg['stripe_checkout']['metadata_app'] ?? ''));
    }

    public function redirectOrigins(): array {
        return ['https://checkout.stripe.com'];
    }

    /**
     * Create a Stripe Checkout session.
     * Returns ['url' => redirect_url, 'session_id' => id], with Managed Payments switched on also 'checkout_mode'.
     */
    public function createSession(array $order): array {
        $managed = $this->managedPayments($order);
        $lineItems = $managed ? $this->managedLineItems($order) : $this->buildLineItems($order);

        $params = [
            'mode' => 'payment',
            'success_url' => $order['success_url'] ?? '',
            'cancel_url' => $order['cancel_url'] ?? '',
            'client_reference_id' => $order['order_number'] ?? '',
            'metadata' => [
                'order_id' => (string)($order['order_id'] ?? ''),
                'financial_snapshot_id' => (string)($order['financial_snapshot_id'] ?? ''),
            ],
        ];
        if ($managed) {
            $params['managed_payments'] = ['enabled' => 'true'];
            $params['billing_address_collection'] = 'required';
            $params['metadata']['order_mode'] = ManagedPayments::MODE;
        }
        if ($this->marker !== '') {
            $params['metadata']['app'] = $this->marker;
            // The PaymentIntent does not inherit the session's metadata; its charge copies the PaymentIntent's.
            $params['payment_intent_data'] = ['metadata' => $params['metadata']];
        }
        $email = (string)($order['customer_email'] ?? '');
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $params['customer_email'] = $email;

        foreach ($lineItems as $i => $line) {
            $params["line_items[{$i}][price_data][currency]"] = $line['price_data']['currency'];
            $params["line_items[{$i}][price_data][unit_amount]"] = $line['price_data']['unit_amount'];
            $params["line_items[{$i}][price_data][product_data][name]"] = $line['price_data']['product_data']['name'];
            if ($managed) {
                $params["line_items[{$i}][price_data][product_data][tax_code]"] = $line['price_data']['product_data']['tax_code'];
                $params["line_items[{$i}][price_data][tax_behavior]"] = $this->managedConfig()['tax_behavior'] ?? 'inclusive';
            }
            $params["line_items[{$i}][quantity]"] = $line['quantity'];
        }

        $response = $this->apiCall('POST', '/v1/checkout/sessions', $params, $managed ? ['Stripe-Version: ' . self::MANAGED_PAYMENTS_API_VERSION] : []);

        return [
            'url' => $response['url'] ?? '',
            'session_id' => $response['id'] ?? '',
        ] + (empty($this->managedConfig()['enabled']) ? [] : ['checkout_mode' => $managed ? ManagedPayments::MODE : 'standard']);
    }

    private function managedConfig(): array {
        return is_array($this->checkout['managed_payments'] ?? null) ? $this->checkout['managed_payments'] : [];
    }

    /**
     * Whether Stripe sells this order (Managed Payments): switched on, only downloads of an eligible type, billed in an
     * eligible country. eligible_billing_countries names them; empty = every country not in excluded_billing_countries.
     */
    private function managedPayments(array $order): bool {
        $config = $this->managedConfig();
        if (empty($config['enabled']) || ($order['is_all_digital'] ?? null) !== true) return false;
        $country = strtoupper(trim((string)($order['billing_country'] ?? '')));
        if (!preg_match('/^[A-Z]{2}$/', $country)) return false;
        $list = static fn(string $key, callable $case): array => array_values(array_filter(array_map(
            static fn($value): string => $case(trim((string)$value)), is_array($config[$key] ?? null) ? $config[$key] : [])));
        $eligible = $list('eligible_billing_countries', 'strtoupper');
        if ($eligible ? !in_array($country, $eligible, true) : in_array($country, $list('excluded_billing_countries', 'strtoupper'), true)) return false;
        $types = $list('eligible_product_types', 'strtolower');
        foreach ($order['items'] ?? [] as $item) {
            if ($types && !in_array(strtolower((string)($item['product_type'] ?? '')), $types, true)) return false;
        }
        return true;
    }

    /**
     * Lines of a Managed Payments session: each with its tax code, by which Stripe taxes it, at what the buyer pays for it
     * after discounts ('charged_total'). A line without a code, or lines that do not add up to the total, are refused: the
     * standard session would silently make this shop the seller in a country it left to Stripe.
     */
    private function managedLineItems(array $order): array {
        $currency = strtolower((string)($order['currency'] ?? 'eur'));
        $lines = [];
        $sum = 0;
        foreach ($order['items'] ?? [] as $item) {
            $quantity = max(1, (int)($item['quantity'] ?? 1));
            $total = (int)($item['charged_total'] ?? (int)($item['unit_price'] ?? 0) * $quantity);
            $sum += $total;
            if ($total === 0) continue; // free with the order (a coupon, buy X get Y)
            $sku = (string)($item['sku'] ?? '');
            $code = $this->taxCode($item);
            if ($code === '') throw new RuntimeException("Stripe Managed Payments: no tax code for product {$sku} (stripe_checkout.tax_codes)");
            $name = (string)($item['name'] ?? 'Item');
            $even = $total % $quantity === 0;
            $lines[] = [
                'price_data' => ['currency' => $currency, 'unit_amount' => $even ? intdiv($total, $quantity) : $total,
                    'product_data' => ['name' => $even ? $name : $name . ' × ' . $quantity, 'tax_code' => $code]],
                'quantity' => $even ? $quantity : 1,
            ];
        }
        if ($lines === [] || $sum !== (int)($order['total'] ?? 0)) throw new RuntimeException('Stripe Managed Payments: the lines do not add up to the order total');
        return $lines;
    }

    /** Stripe tax code of an order line: by SKU, else product type, else the default; '' = none. */
    private function taxCode(array $item): string {
        $codes = is_array($this->checkout['tax_codes'] ?? null) ? $this->checkout['tax_codes'] : [];
        return trim((string)(($codes['by_sku'][(string)($item['sku'] ?? '')] ?? '')
            ?: ($codes['by_product_type'][strtolower((string)($item['product_type'] ?? ''))] ?? '')
            ?: ($codes['default'] ?? '')));
    }

    private function buildLineItems(array $order): array {
        $currency = strtolower((string)($order['currency'] ?? 'eur'));
        $expectedTotal = (int)($order['total'] ?? 0);
        if ($expectedTotal <= 0) {
            throw new RuntimeException('Stripe Checkout requires a positive order total');
        }
        // Stripe takes HUF and TWD in cents but only charges whole units of them.
        if (in_array($currency, ['huf', 'twd'], true) && $expectedTotal % 100 !== 0) {
            throw new RuntimeException('Stripe Checkout requires a ' . strtoupper($currency) . ' total that is a multiple of 100');
        }

        $lineItems = [];
        $lineTotal = 0;
        foreach ($order['items'] ?? [] as $item) {
            $quantity = max(1, (int)($item['quantity'] ?? 1));
            $unitAmount = (int)($item['unit_price'] ?? 0);
            if ($unitAmount < 0) throw new RuntimeException('Stripe line item amount cannot be negative');
            $lineItems[] = [
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $unitAmount,
                    'product_data' => ['name' => (string)($item['name'] ?? 'Item')],
                ],
                'quantity' => $quantity,
            ];
            $lineTotal += $unitAmount * $quantity;
        }

        $shippingCost = max(0, (int)($order['shipping_cost'] ?? 0));
        if ($shippingCost > 0) {
            $lineItems[] = [
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $shippingCost,
                    'product_data' => ['name' => 'Shipping'],
                ],
                'quantity' => 1,
            ];
            $lineTotal += $shippingCost;
        }

        if ($lineTotal === $expectedTotal && $lineItems) return $lineItems;

        return [[
            'price_data' => [
                'currency' => $currency,
                'unit_amount' => $expectedTotal,
                'product_data' => ['name' => 'Order ' . (string)($order['order_number'] ?? '')],
            ],
            'quantity' => 1,
        ]];
    }

    /**
     * Handle incoming Stripe webhook.
     * Returns ['event_type' => type, 'data' => data, 'event_id' => id]
     */
    public function handleWebhook(array $payload): array {
        return [
            'event_type' => $payload['type'] ?? '',
            'event_id' => $payload['id'] ?? '',
            'data' => $payload['data']['object'] ?? [],
        ];
    }

    /**
     * Refund a payment (full or partial).
     * Returns ['refund_id' => id, 'status' => status]
     */
    public function refund(string $paymentId, int $amount): array {
        return $this->performRefund($paymentId, $amount, null);
    }

    public function refundWithIdempotency(string $paymentId, int $amount, string $idempotencyKey): array {
        return $this->performRefund($paymentId, $amount, $idempotencyKey);
    }

    private function performRefund(string $paymentId, int $amount, ?string $idempotencyKey): array {
        $params = ['payment_intent' => $paymentId];
        if ($amount > 0) $params['amount'] = $amount;
        // R25: the shop's refund key travels with the refund, so a refund.updated or charge.refunded naming this refund is
        // recognised as the shop's own (PaymentService::bookProviderRefund()), also before this call's result is booked.
        if ($idempotencyKey !== null) $params['metadata'] = [self::REFUND_KEY_METADATA => $idempotencyKey];
        $headers = $idempotencyKey === null ? [] : ['Idempotency-Key: ' . hash('sha256', $idempotencyKey)];
        try {
            $response = $this->apiCall('POST', '/v1/refunds', $params, $headers);
        } catch (\RuntimeException $e) {
            // R29: a 4xx is Stripe's answer to this request (idempotent: a retry gets it again), not a transient failure;
            // 401/403 (a wrong key, fixed in the config), 409 (idempotency conflict) and 429 (rate limit) are worth retrying.
            if ($e->getCode() >= 400 && $e->getCode() < 500 && !in_array($e->getCode(), [401, 403, 409, 429], true)) {
                throw new \PaymentRefundDeclined($e->getMessage(), $e->getCode(), $e);
            }
            throw $e;
        }
        return [
            'refund_id' => $response['id'] ?? '',
            // requires_action (some bank refunds) is not returned yet either: the refund webhook settles it.
            'status' => ($response['status'] ?? 'failed') === 'requires_action' ? 'pending' : ($response['status'] ?? 'failed'),
        ];
    }

    /** R34: the refund of the PaymentIntent the shop created under $idempotencyKey (its metadata), see RefundLookupAdapter. */
    public function refundByKey(string $paymentId, string $idempotencyKey): ?array {
        if ($this->secretKey === '' || $paymentId === '' || $idempotencyKey === '') return null;
        $response = $this->apiCall('GET', '/v1/refunds', ['payment_intent' => $paymentId, 'limit' => 100]);
        if (!isset($response['data']) || !is_array($response['data'])) throw new \RuntimeException('Stripe refund list is incomplete');
        foreach ($response['data'] as $refund) {
            if (!is_array($refund) || (string)($refund['metadata'][self::REFUND_KEY_METADATA] ?? '') !== $idempotencyKey) continue;
            $status = (string)($refund['status'] ?? 'failed');
            return ['refund_id' => (string)($refund['id'] ?? ''), 'status' => $status === 'requires_action' ? 'pending' : $status, 'amount' => (int)($refund['amount'] ?? 0)];
        }
        if (!empty($response['has_more'])) throw new \RuntimeException('Stripe refund list is incomplete');
        return ['status' => 'none'];
    }

    /**
     * The refunds of a charge (charge.refunded events of current API versions no longer embed them),
     * or null when no secret key is configured to ask.
     *
     * @return list<array<string, mixed>>|null
     */
    public function chargeRefunds(string $chargeId): ?array {
        if ($this->secretKey === '' || $chargeId === '') return null;
        $response = $this->apiCall('GET', '/v1/refunds', ['charge' => $chargeId, 'limit' => 100]);
        if (!isset($response['data']) || !is_array($response['data']) || !empty($response['has_more'])) {
            throw new \RuntimeException('Stripe refund list is incomplete');
        }
        return array_values(array_filter($response['data'], 'is_array'));
    }

    /**
     * The Checkout Session that took a payment, [] when it was not made through one, or null when no secret key is
     * configured to ask.
     *
     * @return array<string, mixed>|null
     */
    public function sessionOfPayment(string $paymentIntent): ?array {
        if ($this->secretKey === '' || $paymentIntent === '') return null;
        $response = $this->apiCall('GET', '/v1/checkout/sessions', ['payment_intent' => $paymentIntent, 'limit' => 1]);
        if (!isset($response['data']) || !is_array($response['data'])) throw new \RuntimeException('Stripe session list is incomplete');
        return is_array($response['data'][0] ?? null) ? $response['data'][0] : [];
    }

    /** Country that issued the card of a payment (ISO code), '' when it was not paid by a card or Stripe does not say. */
    public function cardCountry(string $paymentIntent): string {
        $charge = $this->apiCall('GET', '/v1/payment_intents/' . rawurlencode($paymentIntent), ['expand' => ['latest_charge']])['latest_charge'] ?? null;
        $country = is_array($charge) ? strtoupper((string)($charge['payment_method_details']['card']['country'] ?? '')) : '';
        return preg_match('/^[A-Z]{2}$/', $country) ? $country : '';
    }

    /** Expire an open Checkout Session or cancel an uncaptured PaymentIntent. */
    public function cancelPayment(string $paymentId): void {
        if (str_starts_with($paymentId, 'cs_')) {
            $path = '/v1/checkout/sessions/' . rawurlencode($paymentId);
            if (($this->apiCall('GET', $path)['status'] ?? '') === 'open') $this->apiCall('POST', $path . '/expire');
            return;
        }
        $path = '/v1/payment_intents/' . rawurlencode($paymentId);
        $cancellable = ['requires_payment_method', 'requires_confirmation', 'requires_action', 'requires_capture'];
        if (in_array($this->apiCall('GET', $path)['status'] ?? '', $cancellable, true)) $this->apiCall('POST', $path . '/cancel');
    }

    /**
     * Get payment status for a payment intent.
     */
    public function getStatus(string $paymentId): string {
        $endpoint = str_starts_with($paymentId, 'cs_')
            ? '/v1/checkout/sessions/' . rawurlencode($paymentId)
            : '/v1/payment_intents/' . rawurlencode($paymentId);
        $response = $this->apiCall('GET', $endpoint);
        if (($response['payment_status'] ?? '') === 'paid') return 'paid';
        $intent = $response['payment_intent'] ?? null;
        $intent = is_array($intent) ? (string)($intent['id'] ?? '') : (string)$intent;
        if (str_starts_with($paymentId, 'cs_') && ($response['status'] ?? '') === 'complete' && $intent !== '') {
            // A delayed method (SEPA Direct Debit) completes the session unpaid. A failed debit sends its PaymentIntent
            // back to requires_payment_method (or canceled): final, so the unpaid order can expire and free its stock.
            $intentStatus = (string)($this->apiCall('GET', '/v1/payment_intents/' . rawurlencode($intent))['status'] ?? '');
            if ($intentStatus === 'succeeded') return 'paid';
            return in_array($intentStatus, ['requires_payment_method', 'canceled'], true) ? 'failed' : 'processing';
        }
        return $response['status'] ?? 'unknown';
    }

    /**
     * Verify Stripe webhook signature.
     */
    public function verifySignature(string $payload, string $sigHeader): bool {
        if (strlen($this->webhookSecret) < 16 || trim($this->webhookSecret) !== $this->webhookSecret) return false;

        $timestamp = '';
        $signatures = [];
        foreach (explode(',', $sigHeader) as $pair) {
            [$key, $value] = explode('=', trim($pair), 2) + [1 => ''];
            if ($key === 't') {
                if ($timestamp !== '' && $timestamp !== $value) return false;
                $timestamp = $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = strtolower($value);
            }
        }
        if ($timestamp === '' || !ctype_digit($timestamp) || !$signatures) return false;
        if (abs(time() - (int)$timestamp) > 300) return false;

        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $this->webhookSecret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) return true;
        }
        return false;
    }

    /**
     * Raw Stripe API call using curl.
     */
    protected function apiCall(string $method, string $endpoint, array $params = [], array $extraHeaders = []): array {
        if (empty($this->secretKey)) {
            throw new \RuntimeException('Stripe secret key not configured');
        }

        $url = 'https://api.stripe.com' . $endpoint;
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge([
            'Authorization: Bearer ' . $this->secretKey,
        ], $extraHeaders));
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        } else {
            if ($params) {
                $url .= '?' . http_build_query($params);
            }
        }

        curl_setopt($ch, CURLOPT_URL, $url);
        $body = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        if ($error) {
            throw new \RuntimeException("Stripe API error: {$error}");
        }

        $data = json_decode($body, true) ?? [];

        if ($httpCode >= 400) {
            $msg = $data['error']['message'] ?? "HTTP {$httpCode}";
            throw new \RuntimeException("Stripe API: {$msg}", (int)$httpCode);
        }

        return $data;
    }
}
