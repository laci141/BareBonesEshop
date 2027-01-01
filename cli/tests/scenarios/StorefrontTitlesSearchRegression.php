<?php
// Audit of the guitar.sk shop: titles per language, empty categories in the sitemap, exact names and "F#" in the search.
echo "\n--- Storefront titles, sitemap categories and search order ---\n";
$tsSaved = [Db::get(), Db::driver(), I18n::locale()];
$tsLock = test_fixture_path('titles-search.lock');
$tsStores = new ReflectionProperty(Bootstrap::class, 'stores');
$tsSavedStores = Bootstrap::stores();
$tsSavedStore = StoreContext::current();
$tsDbs = ['sqlite' => null];
if (getenv('TEST_MYSQL_DSN')) $tsDbs['mysql'] = 'bbe_ts_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '_test';
else print "  [SKIP] Titles and search on MySQL (set TEST_MYSQL_DSN)\n";
foreach ($tsDbs as $tsDriver => $tsName) {
    $tsDb = $tsDriver === 'mysql'
        ? new PDO((string)getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASS') ?: '', [PDO::ATTR_EMULATE_PREPARES => false])
        : new PDO('sqlite::memory:');
    $tsDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $tsDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    try {
        if ($tsName !== null) { $tsDb->exec("CREATE DATABASE `{$tsName}`"); $tsDb->exec("USE `{$tsName}`"); }
        (new Migrator($tsDb, TEST_CLI_DIR . '/../migrations', $tsLock))->apply(static fn($m) => null);
        Db::init($tsDb, $tsDriver);
        $tsCatalog = StoreContext::current()->catalogId();
        $tsCategory = static function (string $slug, string $path, ?int $parent = null) use ($tsDb, $tsCatalog): int {
            $tsDb->prepare('INSERT INTO categories (store_id, name, slug, path, parent_id, depth) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$tsCatalog, $slug, $slug, $path, $parent, substr_count($path, '/')]);
            return (int)$tsDb->lastInsertId();
        };
        $tsFull = $tsCategory('ts-full', 'ts-full');
        $tsParent = $tsCategory('ts-parent', 'ts-parent');
        $tsChild = $tsCategory('ts-child', 'ts-parent/ts-child', $tsParent);
        $tsExtra = $tsCategory('ts-extra', 'ts-extra');
        $tsCategory('ts-empty', 'ts-empty');
        $tsCategory('ts-full-empty', 'ts-full-empty');
        $tsDraft = $tsCategory('ts-draft', 'ts-draft');
        $tsProduct = static function (string $sku, string $name, int $category, string $summary = '', array $translations = [], string $status = 'active', ?string $seo = null) use ($tsDb, $tsCatalog): int {
            $tsDb->prepare("INSERT INTO products (store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, summary, tags, translations, search_names, seo_title)
                VALUES (?, ?, ?, ?, ?, 'simple', 1000, 'eur', ?, 5, ?, '[]', ?, ?, ?)")
                ->execute([$tsCatalog, $category, $name, strtolower($sku), $sku, $status, $summary, json_encode($translations), Search::translatedNames($translations), $seo]);
            return (int)$tsDb->lastInsertId();
        };
        $tsProduct('TS-BUNDLE', 'Blue Hour Blue Hour bundle', $tsFull, 'Blue Hour, Blue Hour and Blue Hour', ['sk' => ['name' => 'Balík', 'summary' => 'Modrá hodina Modrá hodina']]);
        $tsBlue = $tsProduct('TS-BLUE', 'Blue Hour', $tsChild, 'An electric guitar with a long description that mentions many other things besides its name', ['sk' => ['name' => 'Modrá hodina', 'summary' => 'Elektrická gitara s dlhým opisom, ktorý spomína aj mnoho iných vecí', 'seo_title' => 'Kúpiť Modrú hodinu']], 'active', 'Buy Blue Hour');
        $tsProduct('TS-FSHARP', 'Flute in F# minor', $tsFull);
        $tsProduct('TS-FLAT', 'Flute in F minor', $tsFull);
        $tsProduct('TS-DRAFT', 'Draft', $tsDraft, '', [], 'draft');
        $tsDb->prepare('INSERT INTO product_categories (product_id, category_id) VALUES (?, ?)')->execute([$tsBlue, $tsExtra]);
        $tsSkus = static fn(string $q, array $opts = []): array => array_map(static fn(array $p): string => (string)$p['sku'], Search::query($q, 1, 24, $opts)['products']);
        $tsSorted = static function (array $skus): array { sort($skus); return $skus; };

        I18n::setLocale('en');
        assert_equals(['TS-BLUE', 'TS-BUNDLE'], $tsSkus('blue  HOUR'), "Search {$tsDriver}: the product named exactly so comes before a bundle that mentions it");
        assert_equals(['TS-BUNDLE', 'TS-BLUE'], $tsSkus('Blue Hour', ['sort' => 'name_desc']), "Search {$tsDriver}: a chosen sort order is kept");
        I18n::setLocale('sk');
        assert_equals(['TS-BLUE', 'TS-BUNDLE'], $tsSkus('modrá hodina'), "Search {$tsDriver}: the name in the page's language counts as the exact name");
        $tsDb->exec("UPDATE products SET translations = 'not json' WHERE sku = 'TS-BUNDLE'");
        assert_equals(['TS-BLUE', 'TS-BUNDLE'], $tsSkus('modrá hodina'), "Search {$tsDriver}: broken translations of a product do not break the search");
        assert_equals(['TS-FSHARP'], $tsSkus('F#'), "Search {$tsDriver}: F# finds only the product with F#");
        assert_equals(['TS-FSHARP'], $tsSkus('flute f# min'), "Search {$tsDriver}: F# combines with other words");
        assert_equals([], $tsSkus('C++'), "Search {$tsDriver}: C++ does not find words starting with C");
        assert_equals(['TS-FLAT', 'TS-FSHARP'], $tsSorted($tsSkus('flute')), "Search {$tsDriver}: a word without a sign is searched as before");
        assert_equals(['Flute in F# minor'], array_column(Search::suggest('F#'), 'name'), "Search {$tsDriver}: suggestions for F# keep the sign");

        $tsListed = ['/category/ts-child', '/category/ts-extra', '/category/ts-full', '/category/ts-parent'];
        assert_equals($tsListed, array_values(array_filter(Sitemap::paths(), static fn(string $p): bool => str_starts_with($p, '/category/ts-'))),
            "Sitemap {$tsDriver}: categories with an active product of their own, an extra one or one in a subcategory; not empty or draft-only ones");
        preg_match_all('#<loc>https://shop\.example(/category/ts-[a-z-]+)</loc>#', Sitemap::xml('https://shop.example'), $tsLocs);
        assert_equals($tsListed, $tsLocs[1], "Sitemap {$tsDriver}: the XML lists the same categories");

        if ($tsDriver !== 'sqlite') continue;
        $tsConfig = $tsSavedStores;
        $tsConfig['stores'][$tsSavedStore->id()]['storefront']['pages']['home'] = ['title' => 'Drum software', 'description' => 'Drums your song.', 'sections' => [],
            'translations' => ['sk' => ['title' => 'Bicie do počítača', 'description' => 'Zabubnuje skladbu.'], 'de' => ['title' => 'Schlagzeug']]];
        $tsStores->setValue(null, $tsConfig);
        StoreContext::activate(StoreContext::resolve($tsConfig, '/', '', $tsSavedStore->id()));
        $tsHome = static function (string $locale): array {
            I18n::setLocale($locale);
            $page = StorefrontViewModel::home()['page'];
            return [$page['title'], $page['seo']['title'], $page['seo']['description']];
        };
        assert_equals([['Bicie do počítača', 'Bicie do počítača', 'Zabubnuje skladbu.'], ['Schlagzeug', 'Schlagzeug', 'Drums your song.'], ['Drum software', 'Drum software', 'Drums your song.']],
            [$tsHome('sk'), $tsHome('de'), $tsHome('en')], 'Homepage: title and description in the language of the page, a missing one from the page itself');
        unset($tsConfig['stores'][$tsSavedStore->id()]['storefront']['pages']['home']['title'], $tsConfig['stores'][$tsSavedStore->id()]['storefront']['pages']['home']['translations']);
        $tsStores->setValue(null, $tsConfig);
        StoreContext::activate(StoreContext::resolve($tsConfig, '/', '', $tsSavedStore->id()));
        assert_equals(I18n::t('home'), $tsHome('en')[0], 'Homepage: without a title it is still "Home"');
    } finally {
        $tsStores->setValue(null, $tsSavedStores);
        StoreContext::activate($tsSavedStore);
        Db::init($tsSaved[0], $tsSaved[1]);
        I18n::setLocale($tsSaved[2]);
        if ($tsName !== null) $tsDb->exec("DROP DATABASE IF EXISTS `{$tsName}`");
        @unlink($tsLock);
    }
}
$tsEntrypoint = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Storefront.php');
assert_equals(2, substr_count($tsEntrypoint, "['storefront_view_model']['page']['seo']['title']"), 'Storefront: the browser title of the homepage and of a product is their SEO title');
