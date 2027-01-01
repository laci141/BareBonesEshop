<?php
$pdo ??= test_commerce_fixture();

// config sitemap_extra: static pages next to the shop (not CMS pages) in /sitemap.xml, each once, without language versions.
echo "\n--- Sitemap: static pages from the config (sitemap_extra) ---\n";
$seCfg = new ReflectionProperty(Security::class, 'cfg');
$seSavedCfg = Security::config();
$seXml = static function (mixed $extra) use ($seCfg, $seSavedCfg): string {
    $seCfg->setValue(null, ['sitemap_extra' => $extra] + $seSavedCfg);
    return Sitemap::xml('https://shop.example/test');
};
try {
    $seOff = $seXml([]);
    $seCfg->setValue(null, array_diff_key($seSavedCfg, ['sitemap_extra' => true]));
    assert_equals($seOff, Sitemap::xml('https://shop.example/test'), 'Sitemap extra: a config without the setting gives the sitemap of an empty list');

    $seOn = $seXml(['/infinite-drums/', '/manual/index.html', '/infinite-drums/']);
    $seEntry = static fn(string $path): string => "  <url>\n    <loc>https://shop.example/test{$path}</loc>\n  </url>\n";
    assert_equals(str_replace("</urlset>\n", $seEntry('/infinite-drums/') . $seEntry('/manual/index.html') . "</urlset>\n", $seOff), $seOn,
        'Sitemap extra: each path once under the shop address, without hreflang and ?lang=, the rest of the sitemap unchanged');

    assert_equals($seOff, $seXml(['infinite-drums/', '//other.example/', 'https://other.example/', '/', '', '/a b', '/a?lang=sk', '/a#b', "/a\n", '/a"><x>', '/\\other.example', null, 5, ['/a']]),
        'Sitemap extra: only local paths starting with one "/" are listed');
    assert_equals($seOff, $seXml('/infinite-drums/'), 'Sitemap extra: a setting that is not a list adds nothing');

    Sitemap::setMaxUrlsForTesting(1);
    $seIndex = $seXml(['/infinite-drums/']);
    $seParts = substr_count($seIndex, '<sitemap>');
    assert_true($seParts > 1 && str_contains(Sitemap::xml('https://shop.example/test', $seParts), $seEntry('/infinite-drums/')),
        'Sitemap extra: in a sitemap split into parts the page is in the last one');
} finally {
    Sitemap::setMaxUrlsForTesting(null);
    $seCfg->setValue(null, $seSavedCfg);
}
assert_true(str_contains((string)file_get_contents(dirname(TEST_CLI_DIR) . '/sitemap.php'), 'Sitemap::extraPaths()'),
    'Sitemap extra: the cached sitemap is rebuilt when the setting changes');
