<?php

// Cookieless analytics (config cookieless_analytics, e.g. Umami): its script and CSP origin only when configured, never on a
// page whose address carries a bearer token. The browser side: tests/e2e/analytics.spec.js.
echo "\n--- Cookieless analytics ---\n";
$caSetting = ['cookieless_analytics' => ['script_url' => 'https://stats.example/script.js', 'website_id' => '277f50af-1f89-41d7']];
$caTag = '<script defer src="https://stats.example/script.js" data-website-id="277f50af-1f89-41d7"></script>';
assert_true(Security::cookielessAnalytics([]) === null && Security::cookielessAnalyticsTag([]) === '', 'Cookieless analytics: off unless configured');
foreach ([['script_url' => 'http://stats.example/s.js', 'website_id' => 'x'], ['script_url' => 'https://stats.example/s.js', 'website_id' => '"><script>'],
    ['script_url' => 'https://stats.example/s.js', 'website_id' => ''], ['script_url' => '', 'website_id' => 'x'],
    ['script_url' => 'https://stats.example; script-src *', 'website_id' => 'x']] as $caBad) {
    assert_true(Security::cookielessAnalytics(['cookieless_analytics' => $caBad]) === null, 'Cookieless analytics: an incomplete or unsafe setting is off: ' . json_encode($caBad));
}
assert_equals('https://stats.example:8443', (string)(Security::cookielessAnalytics(['cookieless_analytics' => ['script_url' => 'https://stats.example:8443/s.js', 'website_id' => 'x']])['origin'] ?? ''),
    'Cookieless analytics: the CSP origin keeps the port');

$caCfg = new ReflectionProperty(Security::class, 'cfg');
$caSavedCfg = Security::config();
$caSavedGet = $_GET;
$caDirective = static fn(string $csp, string $name): string => preg_match('~(?:^|; )' . $name . ' ([^;]*)~', $csp, $m) ? $m[1] : '';
try {
    $_GET = [];
    $caCfg->setValue(null, ['cookieless_analytics' => []] + $caSavedCfg);
    $caCspOff = Security::contentSecurityPolicy();
    $caPageOff = Template::document('Analytics', '<p>Content</p>');
    $caCfg->setValue(null, $caSetting + $caSavedCfg);
    $caCspOn = Security::contentSecurityPolicy();
    $caPageOn = Template::document('Analytics', '<p>Content</p>');
    assert_equals([false, true], [str_contains($caPageOff, 'data-website-id'), str_contains($caPageOn, $caTag)],
        'Cookieless analytics: the script is on the page without a cookie choice, only when configured');
    assert_equals($caCspOff, str_replace(' https://stats.example', '', $caCspOn), 'Cookieless analytics: the setting adds its origin to the CSP and changes nothing else');
    assert_equals([2, true, true], [substr_count($caCspOn, 'https://stats.example'), str_contains($caDirective($caCspOn, 'script-src'), 'https://stats.example'),
        str_contains($caDirective($caCspOn, 'connect-src'), 'https://stats.example')], 'Cookieless analytics: the origin is allowed for scripts and calls only');
    foreach (array_keys(Security::bearerQueryKeys()) as $caKey) {
        $_GET = [$caKey => 'secret'];
        assert_true(!str_contains(Template::document('Analytics', '<p>Content</p>'), 'data-website-id'), "Cookieless analytics: no script on a page whose address carries a bearer token ({$caKey})");
    }
} finally {
    $_GET = $caSavedGet;
    $caCfg->setValue(null, $caSavedCfg);
}
assert_true(in_array('cookieless_analytics', (new ReflectionClassConstant(StagingClone::class, 'RESET'))->getValue(), true),
    'Cookieless analytics: a staging copy does not count into the statistics of live');
