<?php
$pdo ??= test_commerce_fixture();

// The country lists mixed languages ("Hrvatska", "Ελλάδα" and "Chad" on a Slovak page). Every name is in the language of
// the page, e-mail or document now, in the alphabet of that language, with and without PHP's intl extension.
echo "\n--- Country names by language ---\n";

$cnlLocale = I18n::locale();
$cnlLocales = array_map(static fn(string $f): string => basename($f, '.php'), glob(dirname(TEST_CLI_DIR) . '/lang/*.php') ?: []);
$cnlCodes = array_keys(CountryNames::all('en'));
sort($cnlCodes);
try {
    foreach ($cnlLocales as $cnlL) {
        $cnlNames = CountryNames::all($cnlL);
        $cnlHas = array_keys($cnlNames);
        sort($cnlHas);
        assert_true(is_file(dirname(TEST_CLI_DIR) . "/lang/countries/{$cnlL}.php") && $cnlHas === $cnlCodes && count(array_unique($cnlNames)) === count($cnlNames)
            && array_filter($cnlNames, static fn(string $n): bool => trim($n) === '') === [], "Country names: {$cnlL} names all the countries, each differently");
        if (class_exists(Collator::class)) {
            $cnlSorted = $cnlNames;
            (new Collator($cnlL))->asort($cnlSorted);
            $cnlOff = array_keys(array_filter(array_map(static fn(string $a, string $b): bool => $a !== $b, array_values($cnlNames), array_values($cnlSorted))));
            assert_true($cnlOff === [], "Country names: the {$cnlL} list is in alphabetical order (first difference: " . ($cnlOff === [] ? '-' : array_values($cnlNames)[$cnlOff[0]]) . ')');
        }
    }

    $cnlExpected = ['sk' => ['Chorvátsko', 'Grécko', 'Čad', 'Nemecko'], 'cs' => ['Chorvatsko', 'Řecko', 'Čad', 'Německo'], 'en' => ['Croatia', 'Greece', 'Chad', 'Germany'],
        'de' => ['Kroatien', 'Griechenland', 'Tschad', 'Deutschland'], 'hu' => ['Horvátország', 'Görögország', 'Csád', 'Németország'],
        'pl' => ['Chorwacja', 'Grecja', 'Czad', 'Niemcy'], 'es' => ['Croacia', 'Grecia', 'Chad', 'Alemania'], 'xx' => ['Croatia', 'Greece', 'Chad', 'Germany']];
    foreach ($cnlExpected as $cnlL => $cnlWant) {
        assert_equals($cnlWant, array_map(static fn(string $c): string => ShippingService::countryNameIn($c, $cnlL), ['HR', 'gr', ' td ', 'DE']), "Country names: in {$cnlL}");
    }

    foreach (['sk' => 'Chorvátsko', 'en' => 'Croatia', 'de' => 'Kroatien'] as $cnlL => $cnlCroatia) {
        I18n::setLocale($cnlL);
        $cnlState = CheckoutService::formState([], false);
        assert_equals($cnlCroatia, $cnlState['billing_countries']['HR'] ?? null, "Country names: the {$cnlL} checkout names Croatia in its language");
        $cnlOrder = array_flip(array_keys(CountryNames::all($cnlL)));
        foreach (['countries', 'billing_countries'] as $cnlList) {
            $cnlPositions = array_map(static fn(string $c): int => $cnlOrder[$c], array_keys($cnlState[$cnlList]));
            $cnlAscending = $cnlPositions;
            sort($cnlAscending);
            assert_true($cnlPositions === $cnlAscending && $cnlPositions !== [], "Country names: {$cnlList} of the {$cnlL} checkout is in alphabetical order");
        }
        assert_true(in_array($cnlCroatia, OrderAddress::lines(['name' => 'CNL', 'country' => 'HR']), true), "Country names: an address on a {$cnlL} page too");
    }
    assert_equals(['HR' => 'Kroatien', 'ZZ' => 'ZZ'], ShippingService::sortedByName(['ZZ' => 'ZZ', 'HR' => 'Kroatien'], 'de'), 'Country names: a code without a name comes last');
    assert_true(in_array('Chorvátsko', OrderAddress::mailVars(['customer_name' => 'CNL', 'shipping_addr' => '{"street":"Ulica 1","city":"Zagreb","zip":"10000","country":"HR"}'], 'sk')['delivery_address'], true),
        'Country names: an e-mail names the country in its own language, not in the page\'s');
} finally {
    I18n::setLocale($cnlLocale);
}
