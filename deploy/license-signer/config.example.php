<?php
/**
 * License signing service. It must not share a server account with a shop: whoever reads the secrets can make licenses.
 * Needs PHP 8.1+ with sodium and pdo_sqlite, and HTTPS.
 *
 *   ~/app/public/index.php        the only web-visible directory (document root)
 *   ~/app/src/LicenseSigner.php
 *   ~/app/src/SignedLicense.php   copy of the shop's src/SignedLicense.php
 *   ~/config.php                  this file, filled in (another place: environment variable LICENSE_SIGNER_CONFIG)
 *   ~/secrets/*.json              the plugins' secrets (hex k1, k2, sign_seed), chmod 600
 *   ~/signed.sqlite               the record of every signed license: back it up
 *
 * In the shop's config.php: 'license_signer' (url, token, first_number) and 'license_profiles' => ['low-lantern' => ['signer' => true]].
 */
return [
    'database' => __DIR__ . '/signed.sqlite',
    // The keys are the shop's license_profiles names.
    'products' => [
        'low-lantern' => ['domain' => 'KBLIC1', 'block' => 'KONTRABAS', 'secrets_file' => __DIR__ . '/secrets/low-lantern.json'],
        'low-current' => ['domain' => 'BGLIC1', 'block' => 'LOW CURRENT', 'secrets_file' => __DIR__ . '/secrets/low-current.json'],
        'blue-hour' => ['domain' => 'BHLIC1', 'block' => 'BLUE HOUR', 'secrets_file' => __DIR__ . '/secrets/blue-hour.json'],
    ],
    'clients' => [
        'guitar.sk' => [
            // SHA-256 of the shop's license_signer token (php -r "echo hash('sha256', '<token>');").
            'token_sha256' => '',
            'products' => ['low-lantern', 'low-current', 'blue-hour'],
            // License numbers of this shop. Two shops must not share a number: give each its own range, and set the shop's
            // first_number to its start. Numbers below 100000 are the licenses made by hand.
            'ids' => [100000, 199999],
            // More new licenses in an hour are refused (the shop's orders wait and are tried again). It counts licenses, not
            // orders: a bundle of three plugins takes three.
            'per_hour' => 90,
        ],
    ],
];
