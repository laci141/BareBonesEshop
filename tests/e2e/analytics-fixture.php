<?php
// Shop-origin fixture for tests/e2e/analytics.spec.js: the real home page with cookieless_analytics configured
// (?analytics=on) or not. Browser test servers only (php -S).
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$root = dirname(__DIR__, 2);
require_once $root . '/src/autoload.php';
$setting = ($_GET['analytics'] ?? '') === 'on' ? ['script_url' => 'https://stats.example/script.js', 'website_id' => 'e2e-website'] : [];
(new ReflectionProperty(Security::class, 'cfg'))->setValue(null, ['cookieless_analytics' => $setting] + Security::config());
unset($_GET['analytics']);
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $root . '/index.php';
