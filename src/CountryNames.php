<?php
declare(strict_types=1);
/**
 * Country names in the languages of the shop (lang/countries/<locale>.php, 237 countries in alphabetical order). Names only:
 * a country is offered in the checkout when the store has a shipping zone with it, never because it is named here
 * (ShippingService::billingCountries()).
 */
final class CountryNames
{
    /** @var array<string,array<string,string>> */
    private static array $names = [];

    /** @return array<string,string> code => name, sorted by name; English for a language without its own list */
    public static function all(string $locale): array
    {
        if (!isset(self::$names[$locale])) {
            $file = dirname(__DIR__) . '/lang/countries/' . $locale . '.php';
            self::$names[$locale] = preg_match('/^[a-z]{2}$/D', $locale) === 1 && is_file($file) ? require $file : require dirname(__DIR__) . '/lang/countries/en.php';
        }
        return self::$names[$locale];
    }
}
