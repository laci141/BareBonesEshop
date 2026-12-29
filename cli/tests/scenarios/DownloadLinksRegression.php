<?php

// Operator request 2026-12-29 (guitar.sk: the hosting cuts PHP responses after 6-7 minutes): large files go out through temporary
// links the web server sends itself. Real files and hard links; download.php and the link over HTTP through php -S.
echo "\n--- Temporary links to large digital files ---\n";

$dlkRepo = dirname(TEST_CLI_DIR);
$dlkRoot = test_fixture_path('download-links');
$dlkOldDb = Db::get();
$dlkServer = null;
$dlkPipes = [];
$dlkRemove = static function (string $dir) use (&$dlkRemove): void {
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) is_dir("{$dir}/{$entry}") ? $dlkRemove("{$dir}/{$entry}") : @unlink("{$dir}/{$entry}");
    @rmdir($dir);
};
try {
    foreach (['/jobs', '/shop', '/assets/default'] as $dir) mkdir($dlkRoot . $dir, 0777, true);
    $dlkBytes = random_bytes(1048576 + 777);
    file_put_contents($dlkRoot . '/assets/default/kits.exe', $dlkBytes);
    file_put_contents($dlkRoot . '/assets/default/small.zip', 'small');
    file_put_contents($dlkRoot . '/assets/default/evil.zip', $dlkBytes);
    $dlkDb = new PDO('sqlite:' . $dlkRoot . '/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 10]);
    (new Migrator($dlkDb, $dlkRepo . '/migrations', $dlkRoot . '/migrate.lock'))->apply();
    Db::init($dlkDb, 'sqlite');
    $dlkDb->exec("INSERT INTO categories (id, store_id, slug, name, path, depth) VALUES (99001, 'default', 'dlk', 'Dlk', 'dlk', 0)");
    $dlkDb->exec("INSERT INTO products (id, store_id, category_id, sku, slug, name, price, currency, stock, status) VALUES (99001, 'default', 99001, 'DLK', 'dlk-p', 'Kits', 1000, 'eur', 5, 'active')");
    $dlkDb->exec("INSERT INTO orders (id, order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id, locale)
        VALUES (99001, 'DLK-1', 'processing', 'paid', 'Dlk', 'dlk@example.test', 'card', 1000, 1000, 'eur', 'default', 'en')");
    $dlkDb->exec("INSERT INTO order_items (id, order_id, product_id, sku, name, quantity, unit_price, total) VALUES (99001, 99001, 99001, 'DLK', 'Kits', 1, 1000, 1000)");
    // 1 large, 2 small, 3 a name Apache could run as PHP.
    $dlkDb->exec("INSERT INTO digital_assets (id, sku, asset_key, storage_path, download_name) VALUES (1, 'DLK', 'kits', 'default/kits.exe', 'Studio Kits.exe'),
        (2, 'DLK', 'small', 'default/small.zip', 'small.zip'), (3, 'DLK', 'evil', 'default/evil.zip', 'evil.php.zip')");
    $dlkTokens = [];
    $dlkGrant = static function (int $id, int $asset, ?int $limit) use ($dlkDb, &$dlkTokens): void {
        $dlkTokens[$id] = bin2hex(random_bytes(32));
        $dlkDb->prepare("INSERT INTO digital_entitlements (id, order_id, order_item_id, asset_id, token_hash, status, download_limit) VALUES (?, 99001, 99001, ?, ?, 'active', ?)")
            ->execute([$id, $asset, hash('sha256', $dlkTokens[$id]), $limit]);
    };
    $dlkConfig = ['app_url' => '', 'digital_assets_base_dir' => $dlkRoot . '/assets', 'digital_download_links' => true, 'digital_download_link_min_mb' => 1, 'digital_download_link_stock' => 2];
    DigitalDelivery::setConfigForTesting($dlkConfig);
    DownloadLinks::setRootForTesting($dlkRoot . '/shop');
    $dlkDirs = static fn(): array => is_dir($dlkRoot . '/shop/download-links') ? array_values(array_diff(scandir($dlkRoot . '/shop/download-links') ?: [], ['.', '..'])) : [];
    $dlkCount = static fn(int $id): int => (int)$dlkDb->query("SELECT download_count FROM digital_entitlements WHERE id = {$id}")->fetchColumn();
    $dlkResolve = static function (int $id) use (&$dlkTokens): ?array { return DigitalDelivery::resolve($dlkTokens[$id]); };
    $dlkOpen = static function (int $id, int $start = 0) use ($dlkResolve): string|false|null {
        $row = $dlkResolve($id);
        return $row === null ? false : DownloadLinks::open($row, (string)DigitalDelivery::resolvedPath($row), $start);
    };

    // 1. The stock: only the large file with a safe name, never more than asked for.
    assert_equals([['created' => 2, 'removed' => 0], ['created' => 0, 'removed' => 0], 2, [1, 1]],
        [DownloadLinks::maintain(), DownloadLinks::maintain(), count($dlkDirs()), array_map('intval', $dlkDb->query('SELECT asset_id FROM digital_download_links')->fetchAll(PDO::FETCH_COLUMN))],
        'Download links: the worker stocks links for the large file only, not for a small one or a name with a script extension');

    // 2. One download counts once, however often its link is asked for; the spent limit still leads to the valid link.
    $dlkGrant(1, 1, 1);
    $dlkFirst = $dlkOpen(1);
    assert_true(is_string($dlkFirst) && preg_match('#^/download-links/[0-9a-f]{64}/Studio_Kits\.exe$#D', $dlkFirst) === 1
        && hash_file('sha256', $dlkRoot . '/shop' . $dlkFirst) === hash('sha256', $dlkBytes), 'Download links: a purchase gets a random link to the whole file');
    assert_equals([$dlkFirst, $dlkFirst, 1], [$dlkOpen(1), $dlkOpen(1, 500), $dlkCount(1)], 'Download links: while it is valid the same link comes back and counts once');

    // 3. A resume without a link, a small file and an empty stock are left to PHP and count nothing here.
    $dlkGrant(2, 1, 1);
    $dlkGrant(3, 2, 1);
    $dlkGrant(4, 1, null);
    $dlkResume = $dlkOpen(2, 500);
    $dlkSmall = $dlkOpen(3);
    $dlkSecond = $dlkOpen(2);
    assert_equals([null, null, true, null, [1, 0, 0]], [$dlkResume, $dlkSmall, is_string($dlkSecond) && $dlkSecond !== $dlkFirst, $dlkOpen(4), [$dlkCount(2), $dlkCount(3), $dlkCount(4)]],
        'Download links: a resume, a small file and an empty stock go through PHP');

    // 4. A limit spent between the check and the link: refused, and the link goes back to the stock.
    DownloadLinks::maintain();
    $dlkGrant(5, 1, 1);
    $dlkStale = $dlkResolve(5);
    $dlkDb->exec('UPDATE digital_entitlements SET download_count = 1 WHERE id = 5');
    assert_equals([false, 2, 1], [DownloadLinks::open((array)$dlkStale, (string)DigitalDelivery::resolvedPath((array)$dlkStale), 0),
        (int)$dlkDb->query('SELECT COUNT(*) FROM digital_download_links WHERE expires_at IS NULL')->fetchColumn(), $dlkCount(5)], 'Download links: a spent limit gets no link');

    // 5. Over HTTP: download.php redirects to the link and the link holds the file; HEAD counts nothing.
    file_put_contents($dlkRoot . '/router.php', <<<'PHP'
<?php
if (($_GET['ready'] ?? '') === '1') { echo 'ready'; return; }
[$app, $root] = [getenv('DLK_APP'), getenv('DLK_ROOT')];
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/shop/download-links/')) { is_file($root . $path) ? readfile($root . $path) : http_response_code(404); return; }
require_once $app . '/src/autoload.php';
Db::init(new PDO('sqlite:' . $root . '/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 10]), 'sqlite');
(new ReflectionProperty(Security::class, 'cfg'))->setValue(null, ['app_url' => '', 'jobs_dir' => $root . '/jobs', 'operations' => ['web_worker' => false]]);
Security::setRateDbForTesting(new PDO('sqlite:' . $root . '/rate.sqlite'));
DigitalDelivery::setConfigForTesting(json_decode((string)getenv('DLK_CONFIG'), true));
DownloadLinks::setRootForTesting($root . '/shop');
$_SERVER['SCRIPT_NAME'] = '/shop/download.php';
require $app . '/download.php';
PHP);
    $dlkProbe = stream_socket_server('tcp://127.0.0.1:0');
    $dlkPort = (int)substr(strrchr((string)stream_socket_get_name($dlkProbe, false), ':'), 1);
    fclose($dlkProbe);
    $dlkServer = test_spawn_server([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $dlkRoot . '/php-error.log', '-S', "127.0.0.1:{$dlkPort}", $dlkRoot . '/router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $dlkRoot . '/server.log', 'a'], 2 => ['file', $dlkRoot . '/server.log', 'a']], $dlkPipes, $dlkRoot,
        array_merge(getenv(), ['DLK_APP' => $dlkRepo, 'DLK_ROOT' => $dlkRoot, 'DLK_CONFIG' => (string)json_encode($dlkConfig)]));
    /** @return array{0:int, 1:string, 2:string} status, Location, body */
    $dlkGet = static function (string $path, string $method = 'GET') use ($dlkPort): array {
        $body = (string)@file_get_contents("http://127.0.0.1:{$dlkPort}{$path}", false, stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 30, 'follow_location' => 0]]));
        $head = implode("\n", $http_response_header ?? []);
        return [preg_match('~^HTTP/\S+ (\d+)~', $head, $m) ? (int)$m[1] : 0, preg_match('~^Location: (\S+)~mi', $head, $m) ? $m[1] : '', $body];
    };
    for ($i = 0; $i < 100 && $dlkGet('/?ready=1')[2] !== 'ready'; $i++) usleep(100000);
    $dlkGrant(6, 1, 1);
    $dlkHead = $dlkGet('/shop/download.php?token=' . $dlkTokens[6], 'HEAD');
    $dlkHeadCount = $dlkCount(6);
    $dlkHttp = $dlkGet('/shop/download.php?token=' . $dlkTokens[6]);
    assert_equals([200, 0, 302, true, 1], [$dlkHead[0], $dlkHeadCount, $dlkHttp[0], $dlkHttp[1] !== '' && $dlkGet($dlkHttp[1])[2] === $dlkBytes, $dlkCount(6)],
        'Download links: download.php redirects to the link below the shop\'s base path and the whole file arrives');
    assert_equals([200, 'small'], [$dlkGet('/shop/download.php?token=' . $dlkTokens[3])[0], $dlkGet('/shop/download-links/' . str_repeat('0', 64) . '/x.zip')[0] === 404 ? 'small' : ''],
        'Download links: a small file still comes from download.php, an unknown link is 404');

    // 6. Expired: the file is gone at the next worker run and the spent limit is refused; the stock is full again.
    DownloadLinks::maintain();
    $dlkLater = time() + 121 * 60;
    $dlkExpired = DownloadLinks::live(1, $dlkLater);
    $dlkDb->exec('UPDATE digital_download_links SET expires_at = ' . (time() - 1) . ' WHERE entitlement_id = 1');
    DownloadLinks::maintain();
    assert_equals([null, false, false, 2], [$dlkExpired, is_file($dlkRoot . '/shop' . $dlkFirst), $dlkOpen(1), (int)$dlkDb->query('SELECT COUNT(*) FROM digital_download_links WHERE expires_at IS NULL')->fetchColumn()],
        'Download links: an expired link is deleted and the download limit holds');

    // 7. The entitlement's own end bounds the link. The web server's PHP may name the file by another absolute path than the worker.
    $dlkGrant(7, 1, null);
    $dlkEnd = time() + 300;
    $dlkDb->exec("UPDATE digital_entitlements SET expires_at = {$dlkEnd} WHERE id = 7");
    $dlkOtherPath = DownloadLinks::open((array)$dlkResolve(7), $dlkRoot . '/assets/default/../default/kits.exe', 0);
    assert_true(is_string($dlkOtherPath), 'Download links: the stock is found when the file has another absolute path in the web server\'s PHP');
    assert_equals($dlkEnd, (int)$dlkDb->query('SELECT expires_at FROM digital_download_links WHERE entitlement_id = 7')->fetchColumn(), 'Download links: a link never outlives its entitlement');

    // 8. A replaced file: links in stock hold the old one and are made again; one handed out stays as it was.
    unlink($dlkRoot . '/assets/default/kits.exe');
    file_put_contents($dlkRoot . '/assets/default/kits.exe', 'new' . $dlkBytes);
    DownloadLinks::maintain();
    $dlkGrant(8, 1, null);
    $dlkNew = (string)$dlkOpen(8);
    assert_equals([strlen($dlkBytes) + 3, strlen($dlkBytes)], [(int)@filesize($dlkRoot . '/shop' . $dlkNew), (int)@filesize($dlkRoot . '/shop' . (string)$dlkSecond)],
        'Download links: after the file is replaced new downloads get the new one');

    // Five links other customers took first must not hide the rest of the stock.
    DigitalDelivery::setConfigForTesting(['digital_download_link_stock' => 7] + $dlkConfig);
    DownloadLinks::maintain();
    foreach ($dlkDb->query('SELECT dir, link_file FROM digital_download_links WHERE expires_at IS NULL ORDER BY id LIMIT 5')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        unlink("{$dlkRoot}/shop/download-links/{$row['dir']}/{$row['link_file']}");
    }
    $dlkGrant(9, 1, null);
    assert_true(is_string($dlkOpen(9)), 'Download links: every link in stock is tried before PHP sends the file');
    DigitalDelivery::setConfigForTesting($dlkConfig);

    // 9. A refund and turning the feature off delete the links; the sold file itself stays.
    $dlkDb->exec("UPDATE orders SET status = 'refunded', payment_status = 'refunded' WHERE id = 99001");
    DownloadLinks::maintain();
    $dlkRefunded = [is_file($dlkRoot . '/shop' . $dlkNew), (int)$dlkDb->query('SELECT COUNT(*) FROM digital_download_links WHERE expires_at IS NOT NULL')->fetchColumn()];
    mkdir($dlkRoot . '/shop/download-links/' . str_repeat('a', 64)); // left by a killed worker
    DigitalDelivery::setConfigForTesting(['digital_download_links' => false] + $dlkConfig);
    DownloadLinks::maintain();
    assert_equals([[false, 0], [], 0, true], [$dlkRefunded, $dlkDirs(), (int)$dlkDb->query('SELECT COUNT(*) FROM digital_download_links')->fetchColumn(), is_file($dlkRoot . '/assets/default/kits.exe')],
        'Download links: a refund removes the link, turning the feature off removes all of them');

    // 10. The web server serves nothing else below download-links/.
    preg_match_all('#^RewriteRule (\^download-links/\S+) - \[F,L,NC\]$#m', str_replace("\r\n", "\n", (string)file_get_contents($dlkRepo . '/.htaccess')), $dlkRules);
    $dlkDenied = static fn(string $path): bool => array_filter($dlkRules[1], static fn(string $rule): bool => preg_match('#' . $rule . '#i', $path) === 1) !== [];
    $dlkHex = str_repeat('0a', 32);
    assert_equals([2, false, true, true, true, true, true], [count($dlkRules[1]), $dlkDenied("download-links/{$dlkHex}/Studio_Kits.exe"), $dlkDenied("download-links/{$dlkHex}/x.php"),
        $dlkDenied("download-links/{$dlkHex}/x.php.zip"), $dlkDenied("download-links/{$dlkHex}/"), $dlkDenied('download-links/x.zip'), $dlkDenied("download-links/{$dlkHex}/a/b.zip")],
        'Download links: .htaccess serves only a known file type in a random directory');
} catch (Throwable $e) {
    assert_true(false, 'Download links (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    test_stop_server($dlkServer, $dlkPipes);
    DigitalDelivery::setConfigForTesting(null);
    DownloadLinks::setRootForTesting(null);
    Db::init($dlkOldDb, $dlkOldDb->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'sqlite' : 'mysql');
    $dlkDb = null;
    if (is_file($dlkRoot . '/php-error.log')) echo '  php-error.log: ' . substr((string)file_get_contents($dlkRoot . '/php-error.log'), 0, 3000) . "\n";
    $dlkRemove($dlkRoot);
}
