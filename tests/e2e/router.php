<?php
/**
 * Browser-test server router: `php -S 127.0.0.1:8080 tests/e2e/router.php` from the repository root.
 * Everything goes through the shop's router.php (the .htaccess deny/rewrite rules, as production sees
 * them) except the HTTP fixtures csp-guard.spec.js and analytics.spec.js load from the shop origin; the rest
 * of tests/ stays denied.
 */
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$path = rawurldecode(explode('?', (string)($_SERVER['REQUEST_URI'] ?? '/'), 2)[0]);
foreach (['csp-guard-fixture.php', 'analytics-fixture.php'] as $fixture) {
    if ($path !== '/tests/e2e/' . $fixture) continue;
    require __DIR__ . '/' . $fixture;
    return true;
}
return require dirname(__DIR__, 2) . '/router.php';
