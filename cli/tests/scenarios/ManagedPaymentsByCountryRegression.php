<?php

// Goal #788: a shop leaves chosen countries to Stripe Managed Payments (Stripe sells, taxes and documents the order) and
// sells to the rest itself; a digital export carries no VAT at the full price. The real checkout places every order here;
// only Stripe's API is stubbed. A store without the new settings must charge and send exactly what it did.
echo "\n--- Managed Payments by billing country, digital export without VAT ---\n";
$mpcRoot = test_fixture_path('managed-payments');
mkdir($mpcRoot . '/sessions', 0700, true);
$mpcFixture = $mpcRoot . '/request.php';
file_put_contents($mpcFixture, <<<'PHP'
<?php
[, $driver, $phase, $root, $target, $dir, $extra] = $argv;
require $root . '/src/autoload.php';
require_once $root . '/adapters/PaymentAdapter.php';
$db = $driver === 'mysql'
    ? new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASS') ?: '', [PDO::ATTR_EMULATE_PREPARES => false])
    : new PDO('sqlite:' . $target);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
if ($driver === 'mysql') {
    if ($phase === 'setup') $db->exec("CREATE DATABASE `{$target}` CHARACTER SET utf8mb4");
    if ($phase === 'teardown') { $db->exec("DROP DATABASE IF EXISTS `{$target}`"); exit(0); }
    $db->exec("USE `{$target}`");
}
Db::init($db, $driver);
$args = json_decode($extra, true) ?: [];
if ($phase === 'setup') {
    (new Migrator($db, $root . '/migrations', $dir . '/migrate-' . $driver . '.lock'))->apply();
    $db->exec("INSERT INTO categories (store_id, slug, name, path, depth) VALUES ('default', 'mpc', 'MPC', 'mpc', 0)");
    $cat = (int)$db->lastInsertId();
    foreach ([['MPC-APP', 4900], ['MPC-SOUND', 2950], ['MPC-NOCODE', 1000]] as [$sku, $price]) {
        $db->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status, product_type) VALUES ('default', ?, ?, ?, ?, ?, 100, 'active', 'downloadable')")
            ->execute([$cat, $sku, strtolower($sku), $sku, $price]);
        $db->prepare("INSERT INTO digital_assets (sku, asset_key, storage_path, download_name) VALUES (?, 'default', 'default/mpc.zip', 'mpc.zip')")->execute([$sku]);
    }
    $db->exec("INSERT INTO payment_methods (store_id, code, provider, name, description, service_type, min_amount, max_amount, fixed_fee, percent_fee_bps, requires_online, active, sort_order)
        VALUES ('default', 'mpc-card', 'stripe', 'MPC card', '', 'card', 0, 0, 0, 0, 1, 1, 990)");
    foreach (['SK', 'DE', 'HU', 'US', 'CA', 'AU', 'BR', 'GB', 'CH', 'JP', 'TR', 'MC'] as $country) {
        $db->prepare("INSERT INTO payment_method_countries (store_id, method_code, country) VALUES ('default', 'mpc-card', ?)")->execute([$country]);
    }
    exit(0);
}
$config = ['app_url' => 'https://shop.example', 'stripe_secret_key' => 'sk_test_mpc', 'stripe_checkout' => $args['stripe'] ?? []] + (require AppConfig::path($root));
(new ReflectionProperty(Security::class, 'cfg'))->setValue(null, $config);
JobQueue::setDir($dir . '/jobs-' . $driver); // order ids repeat across the drivers
ini_set('session.use_cookies', '0');
session_save_path($dir . '/sessions');
session_start();
$_SERVER = ['REMOTE_ADDR' => '127.0.78.8', 'HTTP_HOST' => 'shop.example', 'REQUEST_URI' => '/index.php?page=checkout', 'REQUEST_METHOD' => 'POST'] + $_SERVER;
Bootstrap::initLocale('/index.php');
$stores = Bootstrap::stores();
unset($stores['stores']['default']['cross_border_pricing'], $stores['stores']['default']['digital_export_zero_vat']);
$stores['stores']['default'] = ($args['store'] ?? []) + ['oss_enabled' => false, 'invoicing' => 'auto'] + $stores['stores']['default'];
$stores['stores']['default']['legal'] = ['country' => 'SK', 'ic_dph' => 'SK2020202020'] + $stores['stores']['default']['legal'];
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores);
InvoiceService::setStoresConfigForTesting($stores);
Bootstrap::initStoreContext('/', '', 'default');
require_once $root . '/src/Http/ApiHandlers.php';
$db->exec('UPDATE promotions SET active = 0');
Pricing::setConfig(['cart_rules' => [['type' => 'coupon', 'active' => true, 'code' => 'MPC10', 'name' => 'MPC ten percent', 'discount_type' => 'percent', 'discount_value' => 10, 'stacking' => 'stack']]]);
class MpcStripe extends StripePayment {
    public static array $sent = [];
    public static ?string $card = null;
    protected function apiCall(string $method, string $endpoint, array $params = [], array $extraHeaders = []): array {
        if ($method === 'GET') return ['id' => basename($endpoint), 'latest_charge' => ($params['expand'] ?? null) === ['latest_charge']
            ? ['payment_method_details' => self::$card === null ? ['type' => 'link'] : ['type' => 'card', 'card' => ['country' => self::$card]]] : 'ch_mpc'];
        self::$sent = ['params' => $params, 'headers' => $extraHeaders];
        $id = 'cs_mpc_' . bin2hex(random_bytes(6));
        return ['id' => $id, 'url' => 'https://checkout.stripe.com/c/' . $id];
    }
}
(new ReflectionProperty(Adapters::class, 'instances'))->setValue(null, ['payment' => new MpcStripe($config)]);
$mailer = new class implements MailAdapter {
    public array $sent = [];
    public function send(array $msg): array { $this->sent[] = $msg; return ['status' => 'sent', 'message' => '', 'raw' => null]; }
    public function adapterId(): string { return 'mpc-capture'; }
};
MailService::useAdapter($mailer);
foreach (glob($root . '/src/Entrypoints/Admin/*.php') as $file) require_once $file;
$results = [];
foreach ($args['cases'] as $label => $case) {
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    $_SESSION = [];
    MpcStripe::$sent = [];
    VatService::reset();
    $db->exec('DELETE FROM oss_threshold_totals');
    $db->exec('DELETE FROM oss_threshold_activations');
    if (isset($case['history'])) $db->prepare("INSERT INTO oss_threshold_totals (store_id, year, currency, net) VALUES ('default', ?, 'eur', ?)")->execute([(int)ShopTime::date('Y'), (int)$case['history']]);
    $db->exec('DELETE FROM vat_id_cache');
    if (isset($case['vat_id'])) {
        $db->prepare("INSERT INTO vat_id_cache (vat_id, country, status, trader_name, checked_at, ttl_seconds) VALUES (?, ?, 'valid', '---', ?, 86400)")
            ->execute([$case['vat_id'], substr($case['vat_id'], 0, 2), gmdate('Y-m-d H:i:s')]);
    }
    foreach ($case['skus'] as $sku => $quantity) Cart::add((int)$db->query('SELECT id FROM products WHERE sku = ' . $db->quote($sku))->fetchColumn(), null, $quantity);
    // What the checkout page and the payment preview say about tax before the order exists.
    $vat = CheckoutService::previewVatContext($case['country'], '', 'digital');
    $_GET = ['country' => $case['country']];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $shown = [CheckoutService::residenceView($vat, $vat, [], '')['vat_reason'], apiPaymentMethods()['vat_id_notice'] ?? null, apiShippingRates()['vat_id_notice'] ?? null];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_GET = [];
    $consents = [];
    foreach (CheckoutService::consentDefinitions($case['country'], Cart::enriched()['items']) as $key => $definition) {
        $consents[$key] = true;
    }
    $result = CheckoutService::execute(['name' => 'MPC Buyer', 'email' => 'mpc@example.test', 'country' => $case['country'], 'payment_method' => 'mpc-card', 'consents' => $consents]
        + (isset($case['coupon']) ? ['coupon_code' => $case['coupon']] : []) + (isset($case['vat_id']) ? ['company' => 'MPC GmbH', 'vat_id' => $case['vat_id']] : []), $config);
    $order = isset($result['order_id']) ? Orders::byId((int)$result['order_id']) : null;
    $row = ['error' => $result['error_code'] ?? $result['error'] ?? $result['payment_error_code'] ?? null, 'sent' => MpcStripe::$sent, 'shown' => array_map(static fn(?string $text): string => match ($text) {
        I18n::t('checkout.vat_reason.managed_payments') => 'stripe', I18n::t('checkout.vat_reason.export') => 'export', '' => '', default => 'other' }, $shown)];
    if ($order) {
        $row += ['total' => (int)$order['total'], 'vat' => (int)$order['tax_amount'], 'scenario' => $order['vat_scenario'], 'oss_net' => (int)$order['oss_net'],
            'rate_country' => json_decode((string)$order['financial_snapshot'], true)['rate_country'] ?? null,
            'mode' => json_decode((string)$order['payment_method_snapshot'], true)['checkout_mode'] ?? null];
        if (array_key_exists('card', $case)) {
            // Paid through Stripe's webhook, then the worker's jobs of this order; the admin page and the e-mail as rendered.
            MpcStripe::$card = $case['card'];
            applyStripePaymentCompleted(['id' => 'cs_paid_' . $order['id'], 'amount_total' => (int)$order['total'], 'currency' => $order['currency'], 'payment_intent' => 'pi_mpc_' . $order['id']], 'cs_paid_' . $order['id'], (int)$order['id']);
            $mine = static fn(string $type): array => array_values(array_filter(JobQueue::openJobs($type), static fn(array $p): bool => (int)($p['order_id'] ?? 0) === (int)$order['id']));
            $row['card_jobs'] = count($mine('card_country'));
            foreach ($mine('card_country') as $payload) CardCountry::handleJob($payload);
            $mailer->sent = [];
            WorkerJobs::handleEmailSend(['template' => 'order_confirmation', 'to' => 'mpc@example.test', 'order_id' => (int)$order['id']], []);
            $row['mail'] = ['sent' => count($mailer->sent), 'tax_number' => str_contains((string)($mailer->sent[0]['html'] ?? ''), 'SK2020202020'),
                'stripe_seller' => str_contains((string)($mailer->sent[0]['html'] ?? ''), 'Stripe (Link)')];
            // Who refunds: the cancellation, the refund and the acknowledged withdrawal of the same order.
            $db->prepare("INSERT INTO withdrawal_requests (store_id, order_id, order_number, customer_name, customer_email, items, reason, received_at) VALUES ('default', ?, ?, 'MPC Buyer', 'mpc@example.test', ?, '', ?)")
                ->execute([(int)$order['id'], $order['order_number'], json_encode(array_fill_keys(array_column(Orders::items((int)$order['id']), 'id'), 1)), gmdate('Y-m-d H:i:s')]);
            $statement = (int)$db->lastInsertId();
            $mailer->sent = [];
            WorkerJobs::handleEmailSend(['template' => 'order_cancelled', 'to' => 'mpc@example.test', 'locale' => 'en', 'order_id' => (int)$order['id']], []);
            WorkerJobs::handleEmailSend(['template' => 'refund_issued', 'to' => 'mpc@example.test', 'locale' => 'en', 'order_id' => (int)$order['id'], 'refund_amount' => 4900], []);
            Withdrawal::acknowledgeStatement($statement);
            $row['refund_mails'] = array_map(static fn(array $msg): bool => str_contains((string)$msg['html'], 'Stripe (Link)'), $mailer->sent);
            $row['withdrawal_digital'] = !str_contains((string)($mailer->sent[2]['html'] ?? 'goods'), 'goods') && !str_contains((string)($mailer->sent[2]['html'] ?? ''), 'tovar');
            // The license ends with the last cent refunded, not with a part of the price.
            $mailer->sent = [];
            foreach (['part' => 100, 'rest' => (int)$order['total'] - 100] as $part => $amount) {
                $db->prepare("INSERT INTO payment_transactions (store_id, order_id, provider, provider_ref, status, amount, currency, idempotency_key, raw_response) VALUES ('default', ?, 'stripe', ?, 'partially_refunded', ?, 'EUR', ?, '{}')")
                    ->execute([(int)$order['id'], "re_mpc_{$part}", $amount, "mpc_{$part}_{$order['id']}"]);
                WorkerJobs::handleEmailSend(['template' => 'refund_issued', 'to' => 'mpc@example.test', 'locale' => 'en', 'order_id' => (int)$order['id'], 'refund_amount' => $amount], []);
            }
            $db->prepare('DELETE FROM payment_transactions WHERE idempotency_key IN (?, ?)')->execute(["mpc_part_{$order['id']}", "mpc_rest_{$order['id']}"]);
            $row['license_ended'] = array_map(static fn(array $msg): bool => str_contains((string)$msg['html'], 'the license has ended'), $mailer->sent);
            $paid = Orders::byId((int)$order['id']);
            $row['card'] = CardCountry::of($paid);
            $row['mode_kept'] = ManagedPayments::isManaged($paid);
            $_GET = ['p' => 'order', 'id' => (string)$order['id']];
            ob_start();
            pageOrder();
            $page = (string)ob_get_clean();
            $row['page'] = [str_contains($page, 'data-managed-payments'), str_contains($page, 'data-card-country>'), str_contains($page, 'data-card-country-review'), str_contains($page, 'action=invoice_issue')];
        } else $db->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid' WHERE id = ?")->execute([(int)$order['id']]);
        $row['can_issue'] = InvoiceService::canIssue(Orders::byId((int)$order['id']));
        // The upload by hand (a store with "invoicing": "external"): the empty file is refused only after the seller is checked.
        $uploadOrder = Orders::byId((int)$order['id']);
        ob_start();
        renderUploadedInvoices($uploadOrder);
        $row['upload'] = [UploadedInvoices::add((int)$order['id'], 'FV-1', $dir . '/none.pdf', 'none.pdf', 'mpc')['error'] ?? null, str_contains((string)ob_get_clean(), 'data-uploaded-form')];
        if (!empty($case['invoice'])) {
            WorkerJobs::handleInvoiceIssue(['order_id' => (int)$order['id']], []);
            $row['invoices'] = (int)$db->query('SELECT COUNT(*) FROM invoices WHERE order_id = ' . (int)$order['id'])->fetchColumn();
            try { InvoiceService::issue((int)$order['id']); $row['manual'] = 'issued'; } catch (RuntimeException $e) { $row['manual'] = str_contains($e->getMessage(), 'sold by Stripe') ? 'refused' : $e->getMessage(); }
        }
        $db->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([(int)$order['id']]);
    }
    $results[$label] = $row;
}
echo "\nMPCRESULT" . json_encode($results, JSON_THROW_ON_ERROR);
PHP);
$mpcRun = static function(array $args) use ($mpcFixture): array {
    $process = proc_open(array_merge([PHP_BINARY, $mpcFixture], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $raw = stream_get_contents($pipes[1]) . "\n" . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    $at = strrpos($raw, 'MPCRESULT');
    return [$exit, $at === false ? [] : (json_decode(strtok(substr($raw, $at + 9), "\n"), true) ?: []), trim(substr($raw, 0, $at === false ? 1500 : $at))];
};
$mpcStripe = ['managed_payments' => ['enabled' => true, 'eligible_billing_countries' => ['GB', 'CH', 'JP', 'TR'], 'tax_behavior' => 'inclusive', 'eligible_product_types' => ['downloadable']],
    'tax_codes' => ['by_sku' => ['MPC-APP' => 'txcd_10202000', 'MPC-SOUND' => 'txcd_10401100']]];
$mpcStore = ['digital_export_zero_vat' => true, 'cross_border_pricing' => 'gross'];
$mpcApp = ['MPC-APP' => 1];
$mpcCases = [];
foreach (['SK', 'DE', 'US', 'CA', 'AU', 'BR', 'GB', 'CH', 'JP', 'TR', 'MC'] as $mpcCountry) $mpcCases[$mpcCountry] = ['country' => $mpcCountry, 'skus' => $mpcApp];
$mpcCases['GB']['invoice'] = $mpcCases['US']['invoice'] = true;
$mpcCases += [
    'HU after the limit' => ['country' => 'HU', 'skus' => $mpcApp, 'history' => 1100000],
    'MC after the limit' => ['country' => 'MC', 'skus' => $mpcApp, 'history' => 1100000],
    'DE business' => ['country' => 'DE', 'skus' => $mpcApp, 'vat_id' => 'DE123456789'],
    'GB coupon' => ['country' => 'GB', 'skus' => ['MPC-APP' => 1, 'MPC-SOUND' => 1], 'coupon' => 'MPC10'],
    'US paid by a German card' => ['country' => 'US', 'skus' => $mpcApp, 'card' => 'DE'],
    'US paid by a US card' => ['country' => 'US', 'skus' => $mpcApp, 'card' => 'US'],
    'US paid without a card' => ['country' => 'US', 'skus' => $mpcApp, 'card' => null],
    'MC paid by a French card' => ['country' => 'MC', 'skus' => $mpcApp, 'card' => 'FR'],
    'GB paid by a British card' => ['country' => 'GB', 'skus' => $mpcApp, 'card' => 'GB'],
    'GB no tax code' => ['country' => 'GB', 'skus' => ['MPC-NOCODE' => 1]],
];
// Names alone offer no country: the checkout's lists are the same until a shipping zone names it.
assert_equals(203, count(CountryNames::EXTRA), 'Managed Payments: names of the 203 further countries');
assert_equals([], array_intersect_key(CountryNames::EXTRA, (new ReflectionClassConstant(ShippingService::class, 'COUNTRY_NAMES'))->getValue()), 'Managed Payments: no country is named twice');
assert_equals([], array_diff(array_keys(array_intersect_key(ShippingService::billingCountries(), CountryNames::EXTRA)), array_keys(ShippingService::destinationCountries())), 'Managed Payments: a named country is not offered for billing by itself');
assert_equals(['Canada', 'Kosovo', 'Slovensko', 'ZZ'], array_map([ShippingService::class, 'countryName'], ['ca', 'XK', 'SK', 'ZZ']), 'Managed Payments: country names');
foreach (['sk', 'cs', 'en', 'de', 'hu', 'pl', 'es'] as $mpcLocale) {
    $mpcMails = array_map(static fn(string $stripe): string => MailService::render('order_confirmation', $mpcLocale, ['sold_by_stripe' => $stripe, 'seller_email' => 'shop@mpc.example'] + EmailTemplates::SAMPLE)['html'], ['1', '']);
    assert_equals([true, true, false], [str_contains($mpcMails[0], 'Stripe (Link)'), str_contains($mpcMails[0], 'shop@mpc.example'), str_contains($mpcMails[1], 'Stripe')],
        "Managed Payments: the {$mpcLocale} confirmation names Stripe as the seller and the shop as the contact, only when Stripe sells");
    foreach (['order_cancelled', 'refund_issued', 'withdrawal_received'] as $mpcTemplate) {
        $mpcMails = array_map(static fn(bool $stripe): string => MailService::render($mpcTemplate, $mpcLocale, ['sold_by_stripe' => $stripe, 'digital_only' => $stripe] + EmailTemplates::SAMPLE)['html'], [true, false]);
        assert_equals([true, false, false], [str_contains($mpcMails[0], 'Stripe (Link)'), str_contains($mpcMails[1], 'Stripe'), str_contains($mpcMails[0] . $mpcMails[1], '{{')],
            "Managed Payments: the {$mpcLocale} {$mpcTemplate} names Stripe only when Stripe sells");
    }
    // Downloads: no goods to receive or send back, whoever sells them; an order with goods keeps its text.
    $mpcGoods = '~tovar|zboží|goods|Ware\b|Waren\b|towar|\báru|gastos de entrega~u';
    foreach (['order_confirmation' => '~\{\{withdrawal_days\}\}~', 'withdrawal_received' => '~partial_withdrawal~'] as $mpcTemplate => $mpcLine) {
        $mpcSource = array_values(preg_grep($mpcLine, explode("\n", (string)EmailTemplates::fileSource($mpcTemplate, $mpcLocale)['html'])))[0] ?? '';
        $mpcTexts = array_map(static fn(bool $digital): string => MailService::renderString($mpcSource, ['digital_only' => $digital] + EmailTemplates::SAMPLE), [true, false]);
        assert_equals([0, 1, true], [preg_match($mpcGoods, $mpcTexts[0]), preg_match($mpcGoods, $mpcTexts[1]), str_contains($mpcTexts[0], '14')],
            "Managed Payments: the {$mpcLocale} {$mpcTemplate} of downloads asks for no goods back");
    }
}
$mpcTargets = [];
try {
    foreach (['sqlite', 'mysql'] as $mpcDriver) {
        if ($mpcDriver === 'mysql' && !getenv('TEST_MYSQL_DSN')) { print "  [SKIP] Managed Payments native MySQL (set TEST_MYSQL_DSN)\n"; continue; }
        $mpcTarget = $mpcDriver === 'mysql' ? 'bbe_mpc_' . getmypid() . '_' . bin2hex(random_bytes(3)) . '_test' : $mpcRoot . '/shop.sqlite';
        $mpcTargets[] = [$mpcDriver, $mpcTarget];
        [$mpcExit, , $mpcNoise] = $mpcRun([$mpcDriver, 'setup', dirname(TEST_CLI_DIR), $mpcTarget, $mpcRoot, '{}']);
        assert_equals([0, ''], [$mpcExit, $mpcNoise], "Managed Payments {$mpcDriver}: isolated migrated fixture");
        $mpcShop = static fn(array $settings): array => $mpcRun([$mpcDriver, 'checkout', dirname(TEST_CLI_DIR), $mpcTarget, $mpcRoot, json_encode($settings)]);
        $mpcMoney = static fn(array $r): array => [$r['total'] ?? null, $r['vat'] ?? null, $r['scenario'] ?? null, $r['rate_country'] ?? null];

        [$mpcExit, $mpcR, $mpcNoise] = $mpcShop(['stripe' => $mpcStripe, 'store' => $mpcStore, 'cases' => $mpcCases]);
        assert_equals([0, count($mpcCases)], [$mpcExit, count($mpcR)], "Managed Payments {$mpcDriver}: every checkout completes ({$mpcNoise})");
        assert_equals(['GB no tax code' => 'checkout.error.payment_session_failed'], array_filter(array_map(static fn(array $r): ?string => $r['error'], $mpcR)), "Managed Payments {$mpcDriver}: only the order without a tax code is refused");
        foreach (['US', 'CA', 'AU', 'BR'] as $mpcCountry) {
            assert_equals([4900, 0, 'export', $mpcCountry, 'standard', false], [...$mpcMoney($mpcR[$mpcCountry]), $mpcR[$mpcCountry]['mode'] ?? null, isset($mpcR[$mpcCountry]['sent']['params']['managed_payments'])],
                "Managed Payments {$mpcDriver}: {$mpcCountry} pays the shop the full price without VAT");
        }
        foreach (['GB', 'CH', 'JP', 'TR'] as $mpcCountry) {
            $mpcSent = $mpcR[$mpcCountry]['sent'] ?? [];
            assert_equals([4900, 0, 'export', $mpcCountry, 'managed_payments', false, 0], [...$mpcMoney($mpcR[$mpcCountry]), $mpcR[$mpcCountry]['mode'] ?? null, $mpcR[$mpcCountry]['can_issue'] ?? null, $mpcR[$mpcCountry]['oss_net'] ?? null],
                "Managed Payments {$mpcDriver}: {$mpcCountry} is sold by Stripe at the full price, never invoiced nor counted by the shop");
            assert_equals([['enabled' => 'true'], 'txcd_10202000', 'inclusive', ['Stripe-Version: 2026-03-25.preview']], [$mpcSent['params']['managed_payments'] ?? null,
                $mpcSent['params']['line_items[0][price_data][product_data][tax_code]'] ?? null, $mpcSent['params']['line_items[0][price_data][tax_behavior]'] ?? null, $mpcSent['headers'] ?? null],
                "Managed Payments {$mpcDriver}: {$mpcCountry} session asks Stripe to sell, with the tax code and the price including tax");
        }
        foreach (['US', 'BR', 'GB', 'JP'] as $mpcCountry) {
            $mpcByStripe = in_array($mpcCountry, ['GB', 'JP'], true);
            assert_equals($mpcByStripe ? ['stripe', 'stripe', 'stripe'] : ['export', '', ''], $mpcR[$mpcCountry]['shown'] ?? null,
                "Managed Payments {$mpcDriver}: the checkout for {$mpcCountry} " . ($mpcByStripe ? 'names Stripe and the tax in the price' : 'says no VAT is charged') . ', and the previews tell the two apart');
        }
        assert_equals([['managed', false], ['managed', false], ['file', true], ['file', true]], [$mpcR['GB']['upload'] ?? null, $mpcR['JP']['upload'] ?? null, $mpcR['US']['upload'] ?? null, $mpcR['SK']['upload'] ?? null],
            "Managed Payments {$mpcDriver}: no invoice can be uploaded to an order Stripe sells, one can to the shop's own");
        assert_equals([4900, 916, 'domestic', 'SK'], $mpcMoney($mpcR['SK']), "Managed Payments {$mpcDriver}: Slovakia pays Slovak VAT");
        assert_equals([4900, 916, 'domestic_subthreshold', 'SK'], $mpcMoney($mpcR['DE']), "Managed Payments {$mpcDriver}: Germany below the limit pays Slovak VAT");
        assert_equals([4900, 1042, 'oss', 'HU'], $mpcMoney($mpcR['HU after the limit']), "Managed Payments {$mpcDriver}: Hungary past the limit pays Hungarian VAT within the same price");
        assert_equals([4900, 916, 'domestic_subthreshold', 'SK'], $mpcMoney($mpcR['MC']), "Managed Payments {$mpcDriver}: Monaco is no export");
        assert_true(($mpcR['MC']['oss_net'] ?? 0) === 3984, "Managed Payments {$mpcDriver}: Monaco counts toward the limit");
        assert_equals([4900, 817, 'oss', 'FR'], $mpcMoney($mpcR['MC after the limit']), "Managed Payments {$mpcDriver}: Monaco past the limit pays French VAT");
        assert_equals([3984, 0, 'reverse_charge', 'DE'], $mpcMoney($mpcR['DE business']), "Managed Payments {$mpcDriver}: a German business with a valid VAT ID is reverse charged");
        assert_equals([0, 'refused'], [$mpcR['GB']['invoices'] ?? null, $mpcR['GB']['manual'] ?? null], "Managed Payments {$mpcDriver}: neither the worker nor the admin can invoice a Stripe sale");
        assert_equals([1, 'issued'], [$mpcR['US']['invoices'] ?? null, $mpcR['US']['manual'] ?? null], "Managed Payments {$mpcDriver}: the shop's own export is invoiced");

        $mpcSent = $mpcR['GB coupon']['sent']['params'] ?? [];
        $mpcLines = [];
        for ($mpcI = 0; isset($mpcSent["line_items[{$mpcI}][quantity]"]); $mpcI++) {
            $mpcCode = $mpcSent["line_items[{$mpcI}][price_data][product_data][tax_code]"] ?? '';
            $mpcLines[$mpcCode] = ($mpcLines[$mpcCode] ?? 0) + $mpcSent["line_items[{$mpcI}][price_data][unit_amount]"] * $mpcSent["line_items[{$mpcI}][quantity]"];
        }
        assert_equals([['txcd_10202000' => 4410, 'txcd_10401100' => 2655], 7065, 'managed_payments'], [$mpcLines, $mpcR['GB coupon']['total'] ?? null, $mpcR['GB coupon']['mode'] ?? null],
            "Managed Payments {$mpcDriver}: a coupon over two tax codes stays with Stripe, each line at its discounted price");
        assert_equals(['checkout.error.payment_session_failed', []], [$mpcR['GB no tax code']['error'] ?? null, $mpcR['GB no tax code']['sent'] ?? null],
            "Managed Payments {$mpcDriver}: a product without a tax code is refused, never sold by the shop instead");

        // Card country, admin page [Managed Payments, card country, to review, invoice button] and confirmation e-mail.
        foreach (['US paid by a German card' => ['DE', false, [false, true, true, true]], 'US paid by a US card' => ['US', false, [false, true, false, true]],
            'US paid without a card' => ['', false, [false, true, false, true]], 'MC paid by a French card' => ['FR', false, [false, true, false, true]],
            'GB paid by a British card' => ['GB', true, [true, true, false, false]]] as $mpcLabel => [$mpcCard, $mpcIsManaged, $mpcPage]) {
            $mpcRow = $mpcR[$mpcLabel] ?? [];
            assert_equals([1, $mpcCard, $mpcIsManaged, $mpcPage], [$mpcRow['card_jobs'] ?? null, $mpcRow['card'] ?? null, $mpcRow['mode_kept'] ?? null, $mpcRow['page'] ?? null],
                "Managed Payments {$mpcDriver}: {$mpcLabel}: card country kept and shown in the admin");
            assert_equals([false, true], $mpcRow['license_ended'] ?? null, "Managed Payments {$mpcDriver}: {$mpcLabel}: the refund e-mail ends the license only when the full price went back");
            assert_equals([array_fill(0, 3, $mpcIsManaged), true], [$mpcRow['refund_mails'] ?? null, $mpcRow['withdrawal_digital'] ?? null],
                "Managed Payments {$mpcDriver}: {$mpcLabel}: cancellation, refund and withdrawal e-mails name who refunds and ask for no goods back");
            assert_equals(['sent' => 1, 'tax_number' => !$mpcIsManaged, 'stripe_seller' => $mpcIsManaged], $mpcRow['mail'] ?? null, "Managed Payments {$mpcDriver}: {$mpcLabel}: the confirmation carries the shop's VAT ID or names Stripe as the seller");
        }

        // A store without the new settings (aeon.sk): prices, VAT and what Stripe receives are as before.
        $mpcOldCases = ['SK' => $mpcCases['SK'], 'DE' => $mpcCases['DE'], 'US' => $mpcCases['US'], 'GB' => $mpcCases['GB'], 'DE business' => $mpcCases['DE business'], 'GB coupon' => $mpcCases['GB coupon'],
            'US paid by a German card' => $mpcCases['US paid by a German card']];
        [$mpcExit, $mpcOld, $mpcNoise] = $mpcShop(['stripe' => [], 'store' => [], 'cases' => $mpcOldCases]);
        assert_equals([0, count($mpcOldCases)], [$mpcExit, count($mpcOld)], "Managed Payments {$mpcDriver}: a store without the settings completes ({$mpcNoise})");
        foreach ($mpcOld as $mpcLabel => $mpcRow) {
            $mpcKeys = array_keys($mpcRow['sent']['params'] ?? []);
            assert_equals([null, [], []], [$mpcRow['mode'] ?? null, $mpcRow['sent']['headers'] ?? null, array_values(preg_grep('~managed|tax_code|tax_behavior|billing_address~', $mpcKeys))],
                "Managed Payments {$mpcDriver}: without the settings {$mpcLabel} gets the same standard session");
        }
        assert_equals([[4900, 916, 'domestic', 'SK'], [4900, 916, 'domestic', 'SK'], [1, 'issued']], [$mpcMoney($mpcOld['US']), $mpcMoney($mpcOld['GB']), [$mpcOld['GB']['invoices'] ?? null, $mpcOld['GB']['manual'] ?? null]],
            "Managed Payments {$mpcDriver}: without the settings a download outside the EU keeps Slovak VAT and its invoice");
        assert_equals([['file', true], false], [$mpcOld['GB']['upload'] ?? null, in_array('stripe', $mpcOld['GB']['shown'] ?? ['stripe'], true)], "Managed Payments {$mpcDriver}: without the settings nothing names Stripe and invoices can be uploaded");
        $mpcRow = $mpcOld['US paid by a German card'] ?? [];
        assert_equals([0, null, [false, false, false, true], ['sent' => 1, 'tax_number' => true, 'stripe_seller' => false]], [$mpcRow['card_jobs'] ?? null, $mpcRow['card'] ?? null, $mpcRow['page'] ?? null, $mpcRow['mail'] ?? null],
            "Managed Payments {$mpcDriver}: without the settings Stripe is not asked for the card and the admin page and e-mail stay");
    }
} finally {
    foreach ($mpcTargets as [$mpcDriver, $mpcTarget]) if ($mpcDriver === 'mysql') $mpcRun(['mysql', 'teardown', dirname(TEST_CLI_DIR), $mpcTarget, $mpcRoot, '{}']);
}
