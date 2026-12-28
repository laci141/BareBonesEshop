<?php

// guitar.sk theme (2026-12-28): what a theme needs from the core. {{@t}}, {{@url}}, {{@asset}} in every block, `not_found`
// for its own 404, the microphone only on a CMS page whose template asks for it, `sku` of the checkout lines.
// Real HTTP through php -S, the shop in the subdirectory /shop, a child theme of default.
echo "\n--- Theme support: helpers, not_found, microphone permission, checkout sku ---\n";

$thsRepo = dirname(TEST_CLI_DIR);
$thsRoot = test_fixture_path('theme-support');
$thsServer = null;
$thsPipes = [];
$thsCopy = static function (string $from, string $to) use (&$thsCopy): void {
    mkdir($to, 0777, true);
    foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $entry) is_dir("{$from}/{$entry}") ? $thsCopy("{$from}/{$entry}", "{$to}/{$entry}") : copy("{$from}/{$entry}", "{$to}/{$entry}");
};
$thsRemove = static function (string $dir) use (&$thsRemove): void {
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) is_dir("{$dir}/{$entry}") ? $thsRemove("{$dir}/{$entry}") : @unlink("{$dir}/{$entry}");
    @rmdir($dir);
};
try {
    foreach (['/sessions', '/jobs'] as $dir) mkdir($thsRoot . $dir, 0777, true);
    $thsCopy($thsRepo . '/themes/default', $thsRoot . '/themes/default');
    $thsTheme = $thsRoot . '/themes/ths';
    foreach (['/blocks/storefront', '/assets/img', '/lang'] as $dir) mkdir($thsTheme . $dir, 0777, true);
    file_put_contents($thsTheme . '/theme.json', json_encode(['name' => 'Ths', 'version' => '1.2.0', 'parent' => 'default', 'blocks' => 'blocks', 'assets' => ['css' => [], 'js' => []]]));
    $thsSections = json_decode((string)file_get_contents($thsRepo . '/themes/default/layouts.json'), true)['pages']['cms'] ?? json_decode((string)file_get_contents($thsRepo . '/layouts.json'), true)['pages']['cms'];
    file_put_contents($thsTheme . '/layouts.json', json_encode(['pages' => ['tuner' => ['permissions' => ['microphone', 'camera']] + $thsSections]]));
    file_put_contents($thsTheme . '/lang/en.json', '{"ths.hello": "Hello <player>"}');
    file_put_contents($thsTheme . '/lang/sk.json', '{"ths.hello": "Ahoj <hráč>"}');
    file_put_contents($thsTheme . '/assets/img/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
    // status-message gets no `t`: exactly the block the helpers are for.
    file_put_contents($thsTheme . '/blocks/storefront/status-message.html', '<p id="ths">{{#if not_found}}404{{else}}message{{/if}}|{{@t ths.hello}}|{{@url page/help#contact}}|{{@asset img/logo.svg}}|{{@asset storefront.js}}|{{@asset img/none.svg}}|</p>');
    file_put_contents($thsTheme . '/blocks/storefront/checkout.html', '<p id="ths">{{#each items}}{{sku}} x {{quantity}}|{{/each}}</p>');

    $thsDb = new PDO('sqlite:' . $thsRoot . '/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    (new Migrator($thsDb, $thsRepo . '/migrations', $thsRoot . '/migrate.lock'))->apply();
    $thsPage = $thsDb->prepare("INSERT INTO pages (store_id, slug, title, body, status, template) VALUES ('default', ?, ?, '<p>x</p>', 'active', ?)");
    $thsPage->execute(['tuner', 'Tuner', 'tuner']);
    $thsPage->execute(['help', 'Help', 'cms']);
    $thsDb->exec("INSERT INTO categories (id, store_id, slug, name, path, depth) VALUES (99001, 'default', 'ths', 'Ths', 'ths', 0)");
    $thsDb->exec("INSERT INTO products (id, store_id, category_id, sku, slug, name, price, currency, stock, status) VALUES (99001, 'default', 99001, 'THS-SKU', 'ths-p', 'Ths product', 1000, 'eur', 5, 'active')");
    $thsDb->exec("INSERT INTO warehouse_stock (warehouse_id, sku, qty, reserved) SELECT id, 'THS-SKU', 5, 0 FROM warehouses WHERE is_default = 1");
    $thsDb = $thsPage = null;

    file_put_contents($thsRoot . '/router.php', <<<'PHP'
<?php
if (($_GET['ready'] ?? '') === '1') { echo 'ready'; return; }
[$app, $root] = [getenv('THS_APP'), getenv('THS_ROOT')];
require $app . '/src/autoload.php';
Db::init(new PDO('sqlite:' . $root . '/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]), 'sqlite');
(new ReflectionProperty(Security::class, 'cfg'))->setValue(null, ['app_url' => '', 'jobs_dir' => $root . '/jobs', 'operations' => ['web_worker' => false]]);
Security::setRateDbForTesting(new PDO('sqlite:' . $root . '/rate.sqlite'));
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, ['default_store' => 'default', 'default_locale' => 'en', 'default_currency' => 'eur',
    'stores' => ['default' => ['name' => 'Ths', 'default_locale' => 'en', 'languages' => ['en', 'sk'], 'currency' => 'eur', 'theme' => 'ths']]]);
Template::setThemesDir($root . '/themes');
$_SERVER['SCRIPT_NAME'] = '/shop/' . $_GET['script'];
session_start();
$_SESSION['cart'] = ($_GET['page'] ?? '') === 'checkout' ? ['99001:0' => ['product_id' => 99001, 'variant_id' => null, 'qty' => 2]] : [];
require $app . '/' . ($_GET['script'] === 'page.php' ? 'page.php' : 'src/Entrypoints/Storefront.php');
PHP);
    $thsProbe = stream_socket_server('tcp://127.0.0.1:0');
    $thsPort = (int)substr(strrchr((string)stream_socket_get_name($thsProbe, false), ':'), 1);
    fclose($thsProbe);
    $thsServer = test_spawn_server([PHP_BINARY, '-d', 'session.save_path=' . $thsRoot . '/sessions', '-d', 'display_errors=0', '-d', 'log_errors=1',
        '-d', 'error_log=' . $thsRoot . '/php-error.log', '-S', "127.0.0.1:{$thsPort}", $thsRoot . '/router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $thsRoot . '/server.log', 'a'], 2 => ['file', $thsRoot . '/server.log', 'a']], $thsPipes, $thsRoot,
        array_merge(getenv(), ['THS_APP' => $thsRepo, 'THS_ROOT' => $thsRoot]));
    /** @return array{status: int, microphone: list<string>, block: string} */
    $thsGet = static function (string $query) use ($thsPort): array {
        $body = (string)@file_get_contents("http://127.0.0.1:{$thsPort}/?{$query}", false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 30]]));
        $head = implode("\n", $http_response_header ?? []);
        preg_match_all('/^Permissions-Policy: (.+)$/mi', $head, $policies);
        return ['status' => preg_match('~^HTTP/\S+ (\d+)~', $head, $m) ? (int)$m[1] : 0, 'policy' => array_map('trim', $policies[1]),
            'block' => preg_match('~<p id="ths">(.*?)</p>~s', $body, $m) ? $m[1] : substr($body, 0, 300)];
    };
    for ($i = 0; $i < 100 && $thsGet('ready=1')['block'] !== 'ready'; $i++) usleep(100000);

    $thsEn = '|Hello &lt;player&gt;|/shop/page/help#contact|/shop/themes/ths/assets/img/logo.svg?v=1.2.0|/shop/themes/default/assets/storefront.js?v=' . Template::manifest('default')['version'] . '||';
    foreach (['script=page.php&slug=nothing' => 'CMS page', 'script=index.php&page=nothing' => 'page', 'script=index.php&page=product&slug=nothing' => 'product', 'script=index.php&page=category&slug=nothing' => 'category'] as $thsQuery => $thsWhat) {
        $thsR = $thsGet($thsQuery);
        assert_equals([404, '404' . $thsEn], [$thsR['status'], $thsR['block']], "Theme support: an unknown {$thsWhat} gives status-message not_found; @t, @url and @asset work without `t`");
    }
    $thsR = $thsGet('script=index.php&page=cart-unsubscribe&cart_unsubscribe=x');
    assert_equals('message' . $thsEn, $thsR['block'], 'Theme support: another status message has no not_found');
    $thsR = $thsGet('script=page.php&slug=nothing&lang=sk');
    assert_true(str_contains($thsR['block'], '|Ahoj &lt;hráč&gt;|/shop/page/help?lang=sk#contact|'), 'Theme support: in a further language @t is translated and @url keeps ?lang= before the #fragment (' . $thsR['block'] . ')');

    $thsOff = ['camera=(), microphone=(), geolocation=()'];
    assert_equals([[200, ['camera=(), microphone=(self), geolocation=()']], [200, ['camera=(), microphone=(self), geolocation=()']], [200, $thsOff], [404, $thsOff], $thsOff],
        [array_values(array_slice($thsGet('script=page.php&slug=tuner'), 0, 2)), array_values(array_slice($thsGet('script=page.php&slug=tuner&lang=sk'), 0, 2)),
            array_values(array_slice($thsGet('script=page.php&slug=help'), 0, 2)), array_values(array_slice($thsGet('script=page.php&slug=nothing'), 0, 2)), $thsGet('script=index.php&page=cart')['policy']],
        'Theme support: one Permissions-Policy header; the microphone only on the page whose template asks for it, the camera never');

    assert_equals('THS-SKU x 2|', $thsGet('script=index.php&page=checkout')['block'], 'Theme support: checkout lines carry their sku');
} catch (Throwable $e) {
    assert_true(false, 'Theme support (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    test_stop_server($thsServer, $thsPipes);
    if (is_file($thsRoot . '/php-error.log')) echo '  php-error.log: ' . substr((string)file_get_contents($thsRoot . '/php-error.log'), 0, 3000) . "\n";
    $thsRemove($thsRoot);
}
