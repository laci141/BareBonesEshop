<?php

// A coupon limited to products (an upgrade code for owners of an older version) discounts only their lines: never the
// other goods in the cart, neither at the order nor in its VAT snapshot, and it is refused without one of them.
echo "\n--- Coupon limited to products: only their lines are discounted, refused without them ---\n";
require_once dirname(TEST_CLI_DIR) . '/src/Http/ApiHandlers.php';
ConsentService::setDefinitionsForTesting([]);
I18n::setLocale('sk');
$cprPricing = (new ReflectionProperty(Pricing::class, 'config'))->getValue();
$cprActive = $pdo->query('SELECT id FROM promotions WHERE active = 1')->fetchAll(PDO::FETCH_COLUMN);
$pdo->exec('UPDATE promotions SET active = 0');
Pricing::setConfig([]);
$pdo->exec("INSERT INTO products (id, store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy) VALUES
    (9791, 'default', 1, 'CPR upgrade', 'cpr-upgrade', 'CPR-UPGRADE', 'simple', 2000, 'eur', 'active', 0, 'backorder'),
    (9792, 'default', 1, 'CPR studio', 'cpr-studio', 'CPR-STUDIO', 'simple', 9000, 'eur', 'active', 0, 'backorder'),
    (9793, 'default', 1, 'CPR other', 'cpr-other', 'CPR-OTHER', 'simple', 4900, 'eur', 'active', 0, 'backorder')");
$pdo->exec("INSERT INTO shipping_methods (code, carrier, name, service_type, supports_cod, supports_pickup, free_above, sort_order) VALUES ('cprship', 'gls', 'CPR parcel', 'parcel', 0, 0, NULL, 1)");
$pdo->exec("INSERT INTO shipping_rates (carrier, country, zone_code, method_code, weight_from_g, weight_to_g, price, cod_surcharge, sort_order) VALUES ('gls', '', 'domestic', 'cprship', 0, 999999, 400, 0, 1)");
$pdo->exec("INSERT INTO payment_methods (code, provider, name, description, service_type, min_amount, max_amount, fixed_fee, percent_fee_bps, free_above, requires_online, active, sort_order)
    VALUES ('cprpay', 'manual', 'CPR transfer', '', 'offline', 0, 0, 0, 0, NULL, 0, 1, 1)");
$pdo->exec("INSERT INTO payment_method_countries (method_code, country) VALUES ('cprpay', 'SK')");
$cprServer = array_intersect_key($_SERVER, array_flip(['REQUEST_METHOD', 'HTTP_HOST', 'REMOTE_ADDR']));
$cprSave = static fn(array $fields): array => PricingAdmin::savePromotion(0, $fields + ['scope' => 'cart', 'stacking' => 'exclusive', 'active' => '1', 'action_type' => 'discount_fixed', 'action_value' => '30.00']);
$cprRequest = static function(array $cart, array $post): void {
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    Cart::clear();
    foreach ($cart as $productId => $qty) Cart::add($productId, null, $qty);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '127.0.9.79';
    $_SESSION['csrf_token'] = 'cpr-checkout';
    $_POST = $post + ['csrf_token' => 'cpr-checkout'];
};
/** Places an order; returns [error code or 'placed', discount, discount of each line by product id]. */
$cprCheckout = static function(array $cart, string $coupon, string $email) use ($cprRequest): array {
    $cprRequest($cart, ['name' => 'CPR Buyer', 'email' => $email, 'phone' => '+421905123456', 'country' => 'SK', 'street' => 'Audit 9', 'city' => 'Bratislava', 'zip' => '81101',
        'shipping_method' => 'cprship', 'payment_method' => 'cprpay', 'coupon_code' => $coupon]);
    $result = apiCheckout();
    $_POST = [];
    Cart::clear();
    $order = Orders::byId((int)($result['order_id'] ?? 0)) ?: [];
    if ($order === []) return [(string)($result['error_code'] ?? $result['error'] ?? 'no order'), null, []];
    $snapshot = json_decode((string)$order['financial_snapshot'], true) ?: [];
    $lines = array_filter($snapshot['components'] ?? [], static fn(array $c): bool => ($c['type'] ?? '') === 'product');
    return ['placed', (int)$order['discount_amount'], array_column($lines, 'discount', 'product_id')];
};
$cprValidate = static function(array $cart, string $coupon) use ($cprRequest): array {
    $cprRequest($cart, ['code' => $coupon, 'subtotal' => '0', 'email' => 'cpr-api@example.com']);
    $result = apiValidateCoupon();
    $_POST = [];
    Cart::clear();
    return [$result['valid'] ?? null, $result['discount'] ?? $result['error'] ?? null];
};
try {
    // 1. The admin accepts products for a coupon only; the form shows the SKUs again.
    $cprSaved = $cprSave(['name' => 'CPR owner', 'coupon_code' => 'CPROWNER', 'cond_product_skus' => 'CPR-UPGRADE, CPR-STUDIO', 'cond_per_customer' => '1']);
    assert_true($cprSaved['ok'], 'Coupon products admin: a coupon can be limited to products (' . $cprSaved['message'] . ')');
    assert_equals('CPR-UPGRADE, CPR-STUDIO', PricingAdmin::promotionForm(PricingAdmin::promotion($cprSaved['id']))['cond_product_skus'] ?? null, 'Coupon products admin: the edit form shows its SKUs');
    $cprAutomatic = $cprSave(['name' => 'CPR automatic', 'cond_product_skus' => 'CPR-UPGRADE']);
    $cprUnknown = $cprSave(['name' => 'CPR unknown', 'coupon_code' => 'CPRUNKNOWN', 'cond_product_skus' => 'CPR-MISSING']);
    $cprBrand = $cprSave(['name' => 'CPR quantity', 'coupon_code' => 'CPRQTY', 'cond_min_qty' => '2']);
    assert_equals([false, false, false], [$cprAutomatic['ok'], $cprUnknown['ok'], $cprBrand['ok']],
        'Coupon products admin: a cart promotion without a code, an unknown SKU and a quantity condition stay refused');

    // 2. Without one of the products nothing is discounted and no order is placed; the reason is its own.
    assert_equals(['coupon_other_products', null, []], $cprCheckout([9793 => 1], 'CPROWNER', 'cpr-none@example.com'), 'Coupon products: an order of other goods is refused with its own reason');
    assert_equals([false, 'Not for these products'], $cprValidate([9793 => 1], 'CPROWNER'), 'Coupon products API: the coupon check refuses it too');
    assert_equals([false, 'Invalid coupon'], $cprValidate([9793 => 1], 'CPRNOPE'), 'Coupon products API: an unknown code still says only that it is invalid');

    // 3. 30 € off a 20 € product next to a 49 € one: 20 €, never the rest from the other product; the snapshot keeps it on the line.
    assert_equals([true, 2000], $cprValidate([9791 => 1, 9793 => 1], 'CPROWNER'), 'Coupon products API: the discount is capped at the products it is for');
    assert_equals(['placed', 2000, [9793 => 0, 9791 => 2000]], $cprCheckout([9793 => 1, 9791 => 1], 'CPROWNER', 'cpr-cap@example.com'),
        'Coupon products: the order discounts only the product of the coupon, on its own line');
    assert_equals(['placed', 3000, [9792 => 3000, 9793 => 0]], $cprCheckout([9792 => 1, 9793 => 1], 'CPROWNER', 'cpr-studio@example.com'), 'Coupon products: the full amount on a dearer product');

    // 4. Once per customer, whatever the case of the e-mail.
    assert_equals('coupon_invalid', $cprCheckout([9792 => 1], 'CPROWNER', 'CPR-Studio@example.com')[0], 'Coupon products: the second use by the same customer is refused');

    // 5. A stacking percentage is taken of what an automatic promotion leaves of the product: 15 € off 139 € takes 9.71 €
    //    of the 90 € product, 10 % of the remaining 80.29 € is 8.03 €.
    $pdo->exec("INSERT INTO promotions (store_id, code, name, scope, coupon_code, priority, stacking, conditions, actions, active)
        VALUES ('default', 'cprauto', 'CPR automatic 15', 'cart', NULL, 10, 'stack', '{}', '{\"type\":\"discount_fixed\",\"amount\":1500}', 1)");
    $cprSaved = $cprSave(['name' => 'CPR percent', 'coupon_code' => 'CPRPCT', 'stacking' => 'stack', 'action_type' => 'discount_percent', 'action_value' => '10', 'cond_product_skus' => 'CPR-STUDIO']);
    assert_true($cprSaved['ok'], 'Coupon products admin: a stacking percentage coupon (' . $cprSaved['message'] . ')');
    assert_equals(['placed', 2303, [9792 => 971 + 803, 9793 => 529]], $cprCheckout([9792 => 1, 9793 => 1], 'CPRPCT', 'cpr-pct@example.com'),
        'Coupon products: a stacking percentage applies to the product after its share of the automatic promotion');
    // The exclusive coupon is worth more than the promotion and replaces it; the other product keeps its full price.
    assert_equals(['placed', 3000, [9792 => 3000, 9793 => 0]], $cprCheckout([9792 => 1, 9793 => 1], 'CPROWNER', 'cpr-excl@example.com'), 'Coupon products: an exclusive coupon replaces the promotion');

    // 6. The checkout form's preview shows what the order charges.
    $cprItems = [['product_id' => 9792, 'qty' => 1, 'price' => 9000, 'total' => 9000], ['product_id' => 9793, 'qty' => 1, 'price' => 4900, 'total' => 4900]];
    $cprPreview = CheckoutService::discountPreview('CPRPCT', 13900, 'cpr-form@example.com', $cprItems, null);
    assert_equals([803, 1500, null], [$cprPreview['coupon_discount'], $cprPreview['promotion_discount'], $cprPreview['coupon_error']], 'Coupon products preview: the same discount as the order');
    assert_equals('coupon_other_products', CheckoutService::discountPreview('CPRPCT', 4900, null, [$cprItems[1]], null)['coupon_error'], 'Coupon products preview: the same refusal as the order');
} finally {
    $_POST = [];
    Cart::clear();
    Pricing::setConfig($cprPricing ?? []);
    $pdo->exec("DELETE FROM promotions WHERE name LIKE 'CPR %'");
    if ($cprActive) $pdo->exec('UPDATE promotions SET active = 1 WHERE id IN (' . implode(',', array_map('intval', $cprActive)) . ')');
    try {
        $cprOrders = implode(',', array_map('intval', $pdo->query("SELECT id FROM orders WHERE customer_name = 'CPR Buyer'")->fetchAll(PDO::FETCH_COLUMN)));
        if ($cprOrders !== '') {
            foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name != 'orders'")->fetchAll(PDO::FETCH_COLUMN) as $cprTable) {
                if (in_array('order_id', array_column($pdo->query('PRAGMA table_info("' . $cprTable . '")')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) $pdo->exec("DELETE FROM \"{$cprTable}\" WHERE order_id IN ({$cprOrders})");
            }
            $pdo->exec("DELETE FROM orders WHERE id IN ({$cprOrders})");
        }
    } catch (Throwable $e) {
        // Best effort: the fixtures below are removed either way.
    }
    $pdo->exec("DELETE FROM coupon_usage_counters WHERE coupon_code LIKE 'CPR%'");
    $pdo->exec('DELETE FROM products WHERE id IN (9791, 9792, 9793)');
    $pdo->exec("DELETE FROM shipping_rates WHERE method_code = 'cprship'");
    $pdo->exec("DELETE FROM shipping_methods WHERE code = 'cprship'");
    $pdo->exec("DELETE FROM payment_method_countries WHERE method_code = 'cprpay'");
    $pdo->exec("DELETE FROM payment_methods WHERE code = 'cprpay'");
    foreach (['REQUEST_METHOD', 'HTTP_HOST', 'REMOTE_ADDR'] as $cprKey) {
        if (array_key_exists($cprKey, $cprServer)) $_SERVER[$cprKey] = $cprServer[$cprKey];
        else unset($_SERVER[$cprKey]);
    }
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
}
