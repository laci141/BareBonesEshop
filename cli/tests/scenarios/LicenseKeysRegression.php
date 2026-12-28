<?php

// Operator request 2026-12-28: license keys of sold software. The signed block must equal the plugins' own Python tools byte
// for byte (fixtures/license-vectors.json, made-up secrets), and no unit, number or pool key may be issued twice.
$licVectors = json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/license-vectors.json'), true);
$licRaw = static fn(array $secrets): array => array_map('hex2bin', array_intersect_key($secrets, ['k1' => 1, 'k2' => 1, 'sign_seed' => 1]));
foreach ($licVectors['products'] as $licProduct) {
    foreach ($licProduct['vectors'] as $licVector) {
        assert_equals($licVector['text'], SignedLicense::issue($licProduct, $licRaw($licProduct['secrets']), $licVector['id'], $licVectors['days'], $licVector['email'], $licVector['name']),
            "License block: {$licProduct['product']} #{$licVector['id']} equals the Python tool's");
    }
}
assert_equals('Jan Novak', SignedLicense::cleanName(" Jan\r\n\u{00A0}Novak\t"), 'License name: line breaks and no-break spaces become one space');
assert_equals([254, true], [strlen(SignedLicense::cleanName(str_repeat('Ž', 200))), mb_check_encoding(SignedLicense::cleanName(str_repeat('Ž', 200)), 'UTF-8')],
    'License name: cut to 255 bytes between characters');
$licRefused = static function (callable $fn): bool {
    try { $fn(); return false; } catch (InvalidArgumentException | RuntimeException $e) { return true; }
};
$licFirst = $licVectors['products'][0];
assert_true($licRefused(static fn() => SignedLicense::issue($licFirst, $licRaw($licFirst['secrets']), 1, 1, str_repeat('a', 256), ''))
    && $licRefused(static fn() => SignedLicense::issue($licFirst, $licRaw($licFirst['secrets']), SignedLicense::MAX_NUMBER + 1, 1, 'a@example.com', '')),
    'License block: an e-mail over 255 bytes and a number over 32 bits are refused');

$licRoot = test_fixture_path('license-keys');
mkdir($licRoot);
file_put_contents($licRoot . '/secrets.json', json_encode($licFirst['secrets']));
file_put_contents($licRoot . '/wrong-pub.json', json_encode(['sign_pub' => str_repeat('0', 64)] + $licFirst['secrets']));
assert_equals($licRaw($licFirst['secrets']), SignedLicense::loadSecrets($licRoot . '/secrets.json'), 'License secrets: read from the private file');
assert_true($licRefused(static fn() => SignedLicense::loadSecrets($licRoot . '/wrong-pub.json')) && $licRefused(static fn() => SignedLicense::loadSecrets($licRoot . '/none.json')),
    'License secrets: a missing file and a public key of another seed are refused');
assert_true($licRefused(static fn() => SignedLicense::loadSecrets(dirname(__DIR__) . '/fixtures/license-vectors.json')), 'License secrets: a file inside the application is refused');

file_put_contents($licRoot . '/run.php', <<<'PHP'
<?php
[, $driver, $phase, $root, $target] = $argv;
require $root . '/src/autoload.php';
$db = $driver === 'mysql'
    ? new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASS') ?: '', [PDO::ATTR_EMULATE_PREPARES => false])
    : new PDO('sqlite:' . $target, null, null, [PDO::ATTR_TIMEOUT => 20]);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
if ($phase === 'teardown') { $db->exec("DROP DATABASE IF EXISTS `{$target}`"); exit(0); }
if ($driver === 'mysql') {
    if ($phase === 'setup') $db->exec("CREATE DATABASE `{$target}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db->exec("USE `{$target}`");
    $db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ZERO_DATE'");
} else {
    $db->exec('PRAGMA foreign_keys = ON');
}
Db::init($db, $driver);
$vectors = json_decode((string)file_get_contents($root . '/cli/tests/fixtures/license-vectors.json'), true);
$product = $vectors['products'][0];
LicenseKeys::setConfigForTesting(['license_profiles' => ['low-lantern' => ['domain' => $product['domain'], 'block' => $product['block'], 'secrets_file' => __DIR__ . '/secrets.json']]]);
$count = static fn(string $sql): int => (int)$db->query($sql)->fetchColumn();
$orders = static fn(): array => array_map('intval', $db->query("SELECT id FROM orders WHERE order_number LIKE 'LIC-%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));

JobQueue::setDir(__DIR__ . '/jobs'); // addKeys() looks there for waiting orders
$blocked = static fn(): int => (int)$db->query('SELECT CASE WHEN ' . LicenseKeys::blockedSql("'LIC-BUNDLE'") . ' THEN 1 ELSE 0 END')->fetchColumn();
if ($phase === 'setup') {
    (new Migrator($db, $root . '/migrations', __DIR__ . "/migrate-{$driver}.lock"))->apply();
    $db->exec("INSERT INTO categories (name, slug) VALUES ('LIC', 'lic')");
    $db->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status) VALUES ('default', ?, 'LIC-BUNDLE', 'lic-bundle', 'Bundle', 1000, 50, 'active')")
        ->execute([(int)$db->lastInsertId()]);
    $productId = (int)$db->lastInsertId();
    $source = $db->prepare('INSERT INTO license_sources (sku, source_key, label, issuer, profile) VALUES (?, ?, ?, ?, ?)');
    $source->execute(['LIC-BUNDLE', 'lantern', 'Low Lantern', 'signed_block', 'low-lantern']);
    $source->execute(['LIC-BUNDLE', 'pool', 'Other plugin', 'key_pool', '']);
    $pool = (int)$db->lastInsertId();
    foreach ([1, 2] as $n) {
        $db->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id)
            VALUES (?, 'paid', 'paid', ?, 'lic@example.com', 'card', 3000, 3000, 'eur', 'default')")->execute(['LIC-' . $n, 'Ľuboš Žižka']);
        $db->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, 'LIC-BUNDLE', 'Bundle', 3, 1000, 3000)")->execute([(int)$db->lastInsertId(), $productId]);
    }
    $block = "-----BEGIN X LICENSE-----\nLicensed to: stock\nAAAA\n-----END X LICENSE-----\n";
    echo json_encode([
        LicenseKeys::addKeys($pool, "K-1\r\nK-2\n\n K-3 \nK-1\nK-4\n"), LicenseKeys::addKeys($pool, "text\n" . $block . "\n" . str_replace('AAAA', 'BBBB', $block)),
        LicenseKeys::freeKeys($pool), $db->query('SELECT key_text FROM license_keys ORDER BY id DESC LIMIT 1')->fetchColumn() === str_replace('AAAA', 'BBBB', $block),
    ]);
} elseif ($phase === 'worker') {
    while (!is_file(__DIR__ . "/go-{$driver}")) usleep(1000);
    foreach ($orders() as $orderId) LicenseKeys::issueForOrder($orderId);
    echo 'ok';
} else {
    [$first, $second] = $orders();
    $texts = static fn(int $orderId): array => array_column(LicenseKeys::issueForOrder($orderId), 'license_text');
    $before = $texts($first);
    $out = [
        'rows' => $count('SELECT COUNT(*) FROM licenses'),
        'texts' => $count("SELECT COUNT(DISTINCT license_text) FROM licenses WHERE license_text <> ''"),
        'numbers' => array_map('intval', $db->query('SELECT license_no FROM licenses WHERE license_no IS NOT NULL ORDER BY license_no')->fetchAll(PDO::FETCH_COLUMN)),
        'used_keys' => $count('SELECT COUNT(DISTINCT license_id) FROM license_keys WHERE license_id IS NOT NULL'),
        'again' => $before === $texts($first) && count($before) === 6,
        'addressed' => count(array_filter($before, static fn(string $text): bool => str_contains($text, "\nLicensed to: Ľuboš Žižka <lic@example.com>\n"))),
    ];
    $out['blocked'] = [$blocked()];
    // The pool is empty now: the order fails, and neither a license row nor a number is spent on the failed unit.
    $db->exec("UPDATE order_items SET quantity = 4 WHERE order_id = {$first}");
    try { LicenseKeys::issueForOrder($first); $out['empty_pool'] = 'issued'; } catch (RuntimeException $e) { $out['empty_pool'] = $e->getMessage(); }
    $out['after_failure'] = [$count('SELECT COUNT(*) FROM licenses'), $count("SELECT COUNT(*) FROM licenses WHERE license_text = ''")];
    $pool = $count("SELECT id FROM license_sources WHERE source_key = 'pool'");
    LicenseKeys::addKeys($pool, 'K-9');
    $out['blocked'][] = $blocked();
    $out['refilled'] = [count(LicenseKeys::issueForOrder($first)), $count("SELECT COUNT(*) FROM licenses WHERE license_text = 'K-9'")];
    $out['revoked'] = [LicenseKeys::revokeOrder($second, 'refunded'), LicenseKeys::revokeOrder($second, 'refunded'), count(LicenseKeys::issueForOrder($second))];
    $db->exec("UPDATE orders SET payment_status = 'pending' WHERE id = {$second}");
    try { LicenseKeys::issueForOrder($second); $out['unpaid'] = 'issued'; } catch (RuntimeException $e) { $out['unpaid'] = 'refused'; }
    $out['has'] = [LicenseKeys::orderHasLicenses($first), LicenseKeys::orderHasLicenses(999999)];
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
}
PHP);
$licStart = static function (array $args) use ($licRoot): array {
    $process = proc_open(array_merge([PHP_BINARY, $licRoot . '/run.php'], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    return [$process, $pipes];
};
$licFinish = static function (array $started): array {
    [$process, $pipes] = $started;
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), json_decode($out, true) ?? $out];
};
$licDrivers = ['sqlite' => $licRoot . '/licenses.sqlite'];
if (getenv('TEST_MYSQL_DSN')) $licDrivers['mysql'] = 'bbe_license_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '_test';
else print "  [SKIP] License keys on MySQL (set TEST_MYSQL_DSN)\n";
try {
    foreach ($licDrivers as $licDriver => $licTarget) {
        $licRun = static fn(string $phase): array => [$licDriver, $phase, dirname(TEST_CLI_DIR), $licTarget];
        assert_equals([0, [['added' => 4, 'skipped' => 1], ['added' => 2, 'skipped' => 0], 6, true]], $licFinish($licStart($licRun('setup'))),
            "License pool {$licDriver}: keys per line and whole blocks are added, a repeated key is skipped");
        $licWorkers = array_map(static fn(): array => $licStart($licRun('worker')), range(1, 6));
        usleep(500000);
        touch($licRoot . "/go-{$licDriver}");
        assert_equals(array_fill(0, 6, [0, 'ok']), array_map($licFinish, $licWorkers), "License race {$licDriver}: six workers issue the same two orders without an error");
        [$licCode, $licOut] = $licFinish($licStart($licRun('check')));
        assert_equals([0, [12, 12, range(100000, 100005), 6]], [$licCode, is_array($licOut) ? [$licOut['rows'], $licOut['texts'], $licOut['numbers'], $licOut['used_keys']] : $licOut],
            "License race {$licDriver}: one license per unit and source, no number skipped or repeated, every pool key used once");
        if (!is_array($licOut)) continue;
        assert_equals([true, 3], [$licOut['again'], $licOut['addressed']], "License {$licDriver}: issuing again returns the same licenses, signed for the buyer");
        assert_equals([true, [13, 0], [8, 1]], [str_contains($licOut['empty_pool'], 'No free license key'), $licOut['after_failure'], $licOut['refilled']],
            "License {$licDriver}: an empty pool fails the order without a half-made license, a refill completes it");
        assert_equals([1, 0], $licOut['blocked'], "License {$licDriver}: the SKU is blocked for sale while its pool is empty, free again after a refill");
        assert_equals([[6, 0, 0], 'refused', [true, false]], [$licOut['revoked'], $licOut['unpaid'], $licOut['has']],
            "License {$licDriver}: a revoked license is not issued again, an unpaid order gets none");
    }
} finally {
    if (isset($licDrivers['mysql'])) $licFinish($licStart(['mysql', 'teardown', dirname(TEST_CLI_DIR), $licDrivers['mysql']]));
    foreach (glob($licRoot . '/*') ?: [] as $licFile) @unlink($licFile);
    @rmdir($licRoot);
}
