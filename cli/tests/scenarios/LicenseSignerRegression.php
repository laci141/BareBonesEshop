<?php

// Peter's decision 2026-12-28: the signing secrets live in a separate service (deploy/license-signer), the shop never has
// them. The service runs here as its own process; the shop reaches it over HTTP (the transport only swaps https for it).
echo "\n--- License keys: signing service ---\n";
foreach ($GLOBALS as $lsgValue) if ($lsgValue instanceof PDOStatement) $lsgValue->closeCursor();
$lsgDb = Db::get();
(require dirname(TEST_CLI_DIR) . '/migrations/20261228120000_license_keys.php')->up($lsgDb, Db::isSqlite());
Db::forgetSchema();
$lsgRoot = test_fixture_path('license-signer');
mkdir($lsgRoot);
$lsgVectors = json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/license-vectors.json'), true);
$lsgToken = bin2hex(random_bytes(24));
$lsgOther = bin2hex(random_bytes(24));
$lsgProducts = [];
foreach ($lsgVectors['products'] as $lsgIndex => $lsgProduct) {
    file_put_contents("{$lsgRoot}/secrets-{$lsgIndex}.json", json_encode($lsgProduct['secrets']));
    $lsgProducts['plugin-' . $lsgIndex] = ['domain' => $lsgProduct['domain'], 'block' => $lsgProduct['block'], 'secrets_file' => "{$lsgRoot}/secrets-{$lsgIndex}.json"];
}
$lsgService = ['database' => $lsgRoot . '/signed.sqlite', 'products' => $lsgProducts, 'clients' => [
    'shop' => ['token_sha256' => hash('sha256', $lsgToken), 'products' => ['plugin-0', 'plugin-1', 'plugin-2'], 'ids' => [200000, 299999], 'per_hour' => 6],
    'other' => ['token_sha256' => hash('sha256', $lsgOther), 'products' => ['plugin-0'], 'ids' => [200000, 200001], 'per_hour' => 100],
]];
$lsgConfigure = static fn(array $config): int|false => file_put_contents($lsgRoot . '/config.php', '<?php return ' . var_export($config, true) . ';');
$lsgConfigure($lsgService);
// As installed on the server: the database is there already, valid but without tables; the service makes them itself.
(new PDO('sqlite:' . $lsgRoot . '/signed.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]))->exec('CREATE TABLE t (a); DROP TABLE t; VACUUM');
assert_equals('SQLite format 3', substr((string)file_get_contents($lsgRoot . '/signed.sqlite'), 0, 15), 'License signer: starts with an empty database that already exists');
$lsgProbe = stream_socket_server('tcp://127.0.0.1:0');
$lsgAddress = stream_socket_get_name($lsgProbe, false);
fclose($lsgProbe);
$lsgPublic = dirname(TEST_CLI_DIR) . '/deploy/license-signer/public';
$lsgServer = test_spawn_server([PHP_BINARY, '-d', 'opcache.enable_cli=0', '-S', $lsgAddress, '-t', $lsgPublic],
    [0 => ['pipe', 'r'], 1 => ['file', $lsgRoot . '/server.log', 'a'], 2 => ['file', $lsgRoot . '/server.log', 'a']], $lsgPipes, $lsgPublic,
    ['LICENSE_SIGNER_CONFIG' => $lsgRoot . '/config.php'] + getenv());
for ($lsgTry = 0; $lsgTry < 100 && !($lsgSocket = @stream_socket_client('tcp://' . $lsgAddress, $lsgErrno, $lsgError, 0.1)); $lsgTry++) usleep(50000);
if (!empty($lsgSocket)) fclose($lsgSocket);
$lsgHttp = static function (string $method, string $body, array $headers) use ($lsgAddress): array {
    $answer = file_get_contents("http://{$lsgAddress}/index.php", false, stream_context_create(['http' => ['method' => $method, 'content' => $body,
        'header' => implode("\r\n", array_merge(['Content-Type: application/json'], $headers)), 'ignore_errors' => true, 'timeout' => 10]]));
    preg_match('/ (\d{3})/', $http_response_header[0] ?? '', $m);
    return ['status' => (int)($m[1] ?? 0), 'body' => (string)$answer];
};
$lsgToday = intdiv(time(), 86400);
$lsgAsk = static function (array $fields, ?string $token = null, string $method = 'POST') use ($lsgHttp, $lsgToken, $lsgToday): array {
    $answer = $lsgHttp($method, (string)json_encode($fields + ['product' => 'plugin-0', 'id' => 200000, 'days' => $lsgToday, 'email' => 'jan@example.com', 'name' => 'Ján Novák']),
        ['X-License-Token: ' . ($token ?? $lsgToken)]);
    $data = json_decode($answer['body'], true);
    return [$answer['status'], $data['license'] ?? $data['error']['code'] ?? $answer['body']];
};
$lsgRaw = static fn(int $index): array => array_map('hex2bin', array_intersect_key($lsgVectors['products'][$index]['secrets'], ['k1' => 1, 'k2' => 1, 'sign_seed' => 1]));
$lsgMode = 'up';
try {
    // 1. The service itself.
    $lsgFirst = $lsgAsk([]);
    assert_equals([200, SignedLicense::issue($lsgProducts['plugin-0'], $lsgRaw(0), 200000, $lsgToday, 'jan@example.com', 'Ján Novák')], $lsgFirst, 'License signer: signs the license the plugin\'s own tool would');
    assert_equals([$lsgFirst, $lsgFirst], [$lsgAsk([]), $lsgAsk(['days' => $lsgToday - 1])], 'License signer: the same number asked again (also on another day) gives the same license');
    assert_equals([[409, 'id_taken'], [409, 'id_taken']], [$lsgAsk(['email' => 'eva@example.com']), $lsgAsk([], $lsgOther)], 'License signer: a signed number is refused to another buyer and another shop');
    assert_equals([[401, 'token'], [401, 'token'], [405, 'method'], [403, 'product'], [403, 'id'], [403, 'id'], [400, 'days'], [400, 'fields'], [422, 'buyer']],
        [$lsgAsk([], 'wrong'), $lsgAsk([], ''), $lsgAsk([], null, 'PUT'), $lsgAsk(['product' => 'plugin-1'], $lsgOther), $lsgAsk(['id' => 99999]), $lsgAsk(['id' => 300000]),
            $lsgAsk(['id' => 200001, 'days' => $lsgToday + 30]), $lsgAsk(['id' => '200001']), $lsgAsk(['id' => 200001, 'email' => 'not one word'])],
        'License signer: refuses a wrong token, method, product, number, day, type and e-mail');
    $lsgStore = (string)file_get_contents($lsgRoot . '/signed.sqlite') . file_get_contents($lsgRoot . '/server.log');
    assert_true(!str_contains($lsgStore, 'example.com') && !str_contains($lsgStore, 'Nov') && !str_contains($lsgStore, $lsgToken), 'License signer: its record and log hold no buyer and no token');

    // 2. The shop: an order of a bundle with three plugins; it has no secrets of its own.
    JsonHttpClient::setFixtureTransport(static function (string $method, string $url, string $body, array $headers) use ($lsgHttp, &$lsgMode): array {
        if ($url !== 'https://signer.example.test/index.php') throw new RuntimeException('Unexpected URL ' . $url);
        if ($lsgMode === 'down') throw new RuntimeException('Integration request failed: connection refused');
        $answer = $lsgHttp($method, $body, $headers);
        if ($lsgMode === 'lost') throw new RuntimeException('Integration request failed: timeout'); // signed, but the answer never arrived
        return $answer;
    });
    $lsgShop = ['license_profiles' => array_fill_keys(array_keys($lsgProducts), ['signer' => true]),
        'license_signer' => ['url' => 'https://signer.example.test', 'token' => $lsgToken, 'first_number' => 200010]];
    LicenseKeys::setConfigForTesting(['license_signer' => ['url' => 'http://signer.example.test']] + $lsgShop);
    $lsgPlain = LicenseKeys::profileReady('plugin-0');
    LicenseKeys::setConfigForTesting($lsgShop);
    assert_equals([false, true], [$lsgPlain, LicenseKeys::profileReady('plugin-0')], 'License signer: the profile is ready with an https address and a token only');

    $lsgSku = 'LSG-' . bin2hex(random_bytes(3));
    $lsgDb->prepare('INSERT INTO categories (name, slug) VALUES (?, ?)')->execute([$lsgSku, strtolower($lsgSku)]);
    $lsgDb->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status) VALUES ('default', ?, ?, ?, 'Bundle', 1000, 50, 'active')")
        ->execute([(int)$lsgDb->lastInsertId(), $lsgSku, strtolower($lsgSku)]);
    $lsgProductId = (int)$lsgDb->lastInsertId();
    foreach (array_keys($lsgProducts) as $lsgName) {
        LicenseKeys::saveSource(['sku' => $lsgSku, 'source_key' => $lsgName, 'label' => $lsgName, 'issuer' => LicenseKeys::ISSUER_SIGNED, 'profile' => $lsgName, 'active' => 1]);
    }
    $lsgOrder = static function (string $suffix) use ($lsgDb, $lsgSku, $lsgProductId): int {
        $lsgDb->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id)
            VALUES (?, 'paid', 'paid', 'Ľuboš Žižka', 'lubos@example.com', 'card', 1000, 1000, 'eur', 'default')")->execute([$lsgSku . $suffix]);
        $order = (int)$lsgDb->lastInsertId();
        $lsgDb->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, ?, 'Bundle', 1, 1000, 1000)")->execute([$order, $lsgProductId, $lsgSku]);
        return $order;
    };
    $lsgIssue = static function (int $order): string {
        try { return (string)count(LicenseKeys::issueForOrder($order)); } catch (Throwable $e) { return get_class($e); }
    };
    $lsgRows = static fn(int $order): array => array_map(static fn(array $l): array => [$l['profile'], (int)$l['license_no'], $l['license_text']], LicenseKeys::forOrder($order));
    $lsgExpected = static fn(int $number, string $email = 'lubos@example.com'): array => array_map(static fn(int $i): array => ['plugin-' . $i, $number,
        SignedLicense::issue($lsgProducts['plugin-' . $i], $lsgRaw($i), $number, $lsgToday, $email, 'Ľuboš Žižka')], [0, 1, 2]);

    $lsgA = $lsgOrder('-A');
    $lsgMode = 'down';
    assert_equals(['LicenseUnavailable', 3], [$lsgIssue($lsgA), LicenseKeys::undelivered($lsgA)], 'License signer: while the service is down the order waits');
    $lsgMode = 'lost';
    $lsgLost = $lsgIssue($lsgA);
    $lsgMode = 'up';
    assert_equals(['LicenseUnavailable', '3', $lsgExpected(200010)], [$lsgLost, $lsgIssue($lsgA), $lsgRows($lsgA)],
        'License signer: after a lost answer the order gets the same number, one license per plugin of the bundle');
    $lsgSigned = static fn(): int => (int)(new PDO('sqlite:' . $lsgRoot . '/signed.sqlite'))->query('SELECT COUNT(*) FROM signed')->fetchColumn();
    assert_equals(['3', 4], [$lsgIssue($lsgA), $lsgSigned()], 'License signer: issuing again signs nothing new');

    // 3. The answer was lost and the order's e-mail corrected before the next try: the old number belongs to the old address.
    $lsgB = $lsgOrder('-B');
    $lsgMode = 'lost';
    $lsgIssue($lsgB);
    $lsgMode = 'up';
    $lsgDb->prepare("UPDATE orders SET customer_email = 'opraveny@example.com' WHERE id = ?")->execute([$lsgB]);
    $lsgTries = [$lsgIssue($lsgB), $lsgIssue($lsgB)];
    // Numbers 200000, 200010 x3, 200011 (lost), 200012 are six licenses: the hourly limit stops the seventh.
    assert_equals([['LicenseUnavailable', 'LicenseUnavailable'], 200012, '', 6], [$lsgTries, $lsgRows($lsgB)[0][1], $lsgRows($lsgB)[1][2], $lsgSigned()],
        'License signer: a number signed for the old address is replaced; over the hourly limit the order waits');
    $lsgService['clients']['shop']['per_hour'] = 100;
    $lsgConfigure($lsgService);
    $lsgDone = $lsgIssue($lsgB);
    $lsgB0 = $lsgExpected(200012, 'opraveny@example.com')[0];
    assert_equals(['3', $lsgB0], [$lsgDone, $lsgRows($lsgB)[0]], 'License signer: once the limit allows it, the waiting order is completed for the corrected address');

    // 4. The service without its secrets answers an error, not a license.
    $lsgService['products']['plugin-0']['secrets_file'] = $lsgRoot . '/none.json';
    $lsgConfigure($lsgService);
    assert_equals([[503, 'not_ready'], 'LicenseUnavailable'], [$lsgAsk(['id' => 200500]), $lsgIssue($lsgOrder('-C'))], 'License signer: without its secrets it signs nothing and the order waits');
} catch (Throwable $e) {
    assert_true(false, 'License signer (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    JsonHttpClient::setFixtureTransport(null);
    LicenseKeys::setConfigForTesting(null);
    test_stop_server($lsgServer, $lsgPipes);
    foreach (glob($lsgRoot . '/*') ?: [] as $lsgFile) @unlink($lsgFile);
    @rmdir($lsgRoot);
}
