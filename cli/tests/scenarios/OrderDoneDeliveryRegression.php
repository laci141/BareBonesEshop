<?php

// Operator request 2026-12-28: the files and licenses of a paid order on the page after checkout, only in the browser that
// placed the order. Real HTTP through php -S: the order-done page and download.php, each browser with its own session cookie.
echo "\n--- Page after checkout: files and licenses of a paid order ---\n";

$oddRepo = dirname(TEST_CLI_DIR);
$oddRoot = test_fixture_path('order-done-delivery');
$oddServer = null;
$oddPipes = [];
$oddRemove = static function (string $dir) use (&$oddRemove): void {
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) is_dir("{$dir}/{$entry}") ? $oddRemove("{$dir}/{$entry}") : @unlink("{$dir}/{$entry}");
    @rmdir($dir);
};
try {
    foreach (['/sessions', '/jobs', '/assets/default'] as $dir) mkdir($oddRoot . $dir, 0777, true);
    $oddFile = random_bytes(3000);
    file_put_contents($oddRoot . '/assets/default/setup.exe', $oddFile);
    $oddPdo = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    $oddDb = new PDO('sqlite:' . $oddRoot . '/shop.sqlite', null, null, $oddPdo);
    (new Migrator($oddDb, $oddRepo . '/migrations', $oddRoot . '/migrate.lock'))->apply();
    $oddDb->exec("INSERT INTO categories (id, store_id, slug, name, path, depth) VALUES (99001, 'default', 'odd', 'Odd', 'odd', 0)");
    $oddDb->exec("INSERT INTO products (id, store_id, category_id, sku, slug, name, price, currency, stock, status) VALUES (99001, 'default', 99001, 'ODD-SKU', 'odd-p', 'Plugin', 1000, 'eur', 5, 'active')");
    $oddDb->exec("INSERT INTO orders (id, order_number, status, payment_status, customer_name, customer_email, payment_method, payment_method_snapshot, subtotal, total, currency, store_id, locale)
        VALUES (99001, 'ODD-1', 'pending', 'pending', 'Odd', 'odd@example.test', 'card', '{\"requires_online\":true}', 1000, 1000, 'eur', 'default', 'en')");
    $oddDb->exec("INSERT INTO order_items (id, order_id, product_id, sku, name, quantity, unit_price, total) VALUES (99001, 99001, 99001, 'ODD-SKU', 'Plugin', 1, 1000, 1000)");
    $oddDb->exec("INSERT INTO order_consents (order_id, consent_key, version, consent_text, user_agent) VALUES (99001, 'digital_delivery', '2026-10-22', 'odd', '')");
    $oddDb->exec("INSERT INTO digital_assets (id, sku, asset_key, label, storage_path, download_name, download_limit) VALUES (99001, 'ODD-SKU', 'default', 'Installer <1.0>', 'default/setup.exe', 'setup.exe', 3)");
    $oddDb->exec("INSERT INTO license_sources (id, sku, source_key, label, issuer, profile, active) VALUES (99001, 'ODD-SKU', 'pool', 'Low Lantern', 'key_pool', '', 1)");

    file_put_contents($oddRoot . '/router.php', <<<'PHP'
<?php
if (($_GET['ready'] ?? '') === '1') { echo 'ready'; return; }
[$app, $root] = [getenv('ODD_APP'), getenv('ODD_ROOT')];
require_once $app . '/src/autoload.php';
Db::init(new PDO('sqlite:' . $root . '/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 10]), 'sqlite');
(new ReflectionProperty(Security::class, 'cfg'))->setValue(null, ['app_url' => '', 'jobs_dir' => $root . '/jobs', 'operations' => ['web_worker' => false]]);
Security::setRateDbForTesting(new PDO('sqlite:' . $root . '/rate.sqlite'));
DigitalDelivery::setConfigForTesting(['app_url' => '', 'digital_assets_base_dir' => $root . '/assets']);
LicenseKeys::setConfigForTesting([]);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, ['default_store' => 'default', 'default_locale' => 'en', 'default_currency' => 'eur',
    'stores' => ['default' => ['name' => 'Odd', 'default_locale' => 'en', 'languages' => ['en', 'sk'], 'currency' => 'eur', 'theme' => 'default']]]);
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$_SERVER['SCRIPT_NAME'] = $path === '/shop/download.php' ? $path : '/shop/index.php';
if (isset($_GET['confirm'])) { // what checkout (placed) or a payment link (not placed) gives this browser
    Security::sessionStart();
    echo CheckoutSession::createConfirmation(99001, CheckoutSession::browserSessionId(), $_GET['confirm'] === 'placed');
    return;
}
require $app . ($path === '/shop/download.php' ? '/download.php' : '/src/Entrypoints/Storefront.php');
PHP);
    $oddProbe = stream_socket_server('tcp://127.0.0.1:0');
    $oddPort = (int)substr(strrchr((string)stream_socket_get_name($oddProbe, false), ':'), 1);
    fclose($oddProbe);
    $oddServer = test_spawn_server([PHP_BINARY, '-d', 'session.save_path=' . $oddRoot . '/sessions', '-d', 'display_errors=0', '-d', 'log_errors=1',
        '-d', 'error_log=' . $oddRoot . '/php-error.log', '-S', "127.0.0.1:{$oddPort}", $oddRoot . '/router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $oddRoot . '/server.log', 'a'], 2 => ['file', $oddRoot . '/server.log', 'a']], $oddPipes, $oddRoot,
        array_merge(getenv(), ['ODD_APP' => $oddRepo, 'ODD_ROOT' => $oddRoot]));
    $oddCookies = [];
    /** @return array{0: int, 1: string} status and body of a GET by $browser (its session cookie is kept) */
    $oddGet = static function (string $browser, string $path) use ($oddPort, &$oddCookies): array {
        $body = (string)@file_get_contents("http://127.0.0.1:{$oddPort}{$path}", false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 30,
            'header' => isset($oddCookies[$browser]) ? 'Cookie: ' . $oddCookies[$browser] : '']]));
        $head = implode("\n", $http_response_header ?? []);
        if (preg_match('/^Set-Cookie: (PHPSESSID=[^;]+)/mi', $head, $m)) $oddCookies[$browser] = $m[1];
        return [preg_match('~^HTTP/\S+ (\d+)~', $head, $m) ? (int)$m[1] : 0, $body];
    };
    for ($i = 0; $i < 100 && $oddGet('probe', '/?ready=1')[1] !== 'ready'; $i++) usleep(100000);

    $oddPage = static fn(string $token): string => '/shop/?page=order-done&order=ODD-1&confirmation_token=' . $token;
    $oddToken = $oddGet('buyer', '/shop/?confirm=placed')[1];
    /** What the page shows: [order number, file label, license text, a waiting message or ''] */
    $oddShows = static function (array $response): array {
        preg_match('~<p role="status">(.*?)</p>~s', $response[1], $m);
        return [str_contains($response[1], '<strong>ODD-1</strong>'), str_contains($response[1], 'Installer &lt;1.0&gt;'), str_contains($response[1], 'ODD-KEY-1'), html_entity_decode($m[1] ?? '', ENT_QUOTES)];
    };

    // 1. Back from the gateway before its notification, then paid but not mailed yet: the page says what it waits for.
    $oddWaits = [$oddShows($oddGet('buyer', $oddPage($oddToken)))];
    $oddDb->exec("UPDATE orders SET status = 'processing', payment_status = 'paid' WHERE id = 99001");
    $oddDb->exec("INSERT INTO licenses (id, store_id, order_id, order_item_id, source_id, unit_no, license_text) VALUES (99001, 'default', 99001, 99001, 99001, 1, 'ODD-KEY-1')");
    $oddMailed = bin2hex(random_bytes(32));
    $oddDb->prepare("INSERT INTO digital_entitlements (id, order_id, order_item_id, asset_id, token_hash, status, download_count, download_limit) VALUES (99001, 99001, 99001, 99001, ?, 'active', 0, 3)")->execute([hash('sha256', $oddMailed)]);
    $oddWaits[] = $oddShows($oddGet('buyer', $oddPage($oddToken)));
    $oddFileUrl = '/shop/download.php?entitlement=99001&confirmation_token=';
    assert_equals([[true, false, false, I18n::tIn('order_done.delivery_after_payment', 'en')], [true, false, false, I18n::tIn('order_done.delivery_preparing', 'en')], 404],
        [...$oddWaits, $oddGet('buyer', $oddFileUrl . $oddToken)[0]], 'Order page: before the payment is confirmed and before the delivery is mailed it says so and gives nothing out');

    // 2. Delivered: the file and the license, and the link on the page downloads the file without breaking the mailed one.
    $oddDb->exec("UPDATE licenses SET delivered_at = CURRENT_TIMESTAMP WHERE id = 99001");
    $oddDb->exec("UPDATE digital_entitlements SET delivered_at = CURRENT_TIMESTAMP WHERE id = 99001");
    $oddReady = $oddGet('buyer', $oddPage($oddToken));
    preg_match('~href="(/shop/download\.php[^"]+)"~', $oddReady[1], $oddLink);
    $oddHref = html_entity_decode($oddLink[1] ?? '', ENT_QUOTES);
    assert_equals([[true, true, true, ''], $oddFileUrl . $oddToken, [200, $oddFile], [200, $oddFile], 2],
        [$oddShows($oddReady), $oddHref, $oddGet('buyer', $oddHref), $oddGet('mail', '/shop/download.php?token=' . $oddMailed),
            (int)$oddDb->query('SELECT download_count FROM digital_entitlements WHERE id = 99001')->fetchColumn()],
        'Order page: a delivered order shows its file and license; its link downloads the file, counts it and leaves the mailed link working');

    // 3. Anyone else with the address, and a browser that only paid through a payment link: no file and no license.
    $oddOther = $oddGet('other', $oddPage($oddToken));
    $oddPayToken = $oddGet('payer', '/shop/?confirm=paid')[1];
    $oddPayer = $oddGet('payer', $oddPage($oddPayToken));
    assert_equals([[false, false, false, ''], 404, [true, false, false, ''], 404, 404, 404],
        [$oddShows($oddOther), $oddGet('other', $oddFileUrl . $oddToken)[0], $oddShows($oddPayer), $oddGet('payer', $oddFileUrl . $oddPayToken)[0],
            $oddGet('buyer', $oddFileUrl)[0], $oddGet('buyer', $oddFileUrl . '&confirmation_token[]=x')[0]],
        'Order page: another browser with the same address, or one that only paid, gets neither the file nor the license');

    // 4. A refunded order gives nothing out any more.
    $oddDb->exec("UPDATE orders SET status = 'refunded', payment_status = 'refunded' WHERE id = 99001");
    assert_equals([[true, false, false, ''], 404], [$oddShows($oddGet('buyer', $oddPage($oddToken))), $oddGet('buyer', $oddHref)[0]], 'Order page: after a refund neither the file nor the license is there');
} catch (Throwable $e) {
    assert_true(false, 'Order page delivery (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    $oddDb = null;
    test_stop_server($oddServer, $oddPipes);
    if (is_file($oddRoot . '/php-error.log')) echo '  php-error.log: ' . substr((string)file_get_contents($oddRoot . '/php-error.log'), 0, 3000) . "\n";
    $oddRemove($oddRoot);
}
