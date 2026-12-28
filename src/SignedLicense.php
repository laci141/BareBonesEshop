<?php
/**
 * The signed license block the plugins verify offline (Low Lantern, Low Current, Blue Hour):
 *   payload = version 1, license number and issue day (u8, u32, u32 little-endian), K2 xor BLAKE2b-256(K1 || number),
 *             length-prefixed e-mail and name; base64(payload || Ed25519(domain || payload)) in lines of 64 characters.
 * Byte for byte the output of the plugins' own Python tools (cli/tests/fixtures/license-vectors.json).
 */
final class SignedLicense {
    public const MAX_NUMBER = 0xFFFFFFFF;
    private const MAX_FIELD_BYTES = 255;

    /**
     * @param array{domain:string, block:string} $profile
     * @param array{k1:string, k2:string, sign_seed:string} $secrets raw 32-byte values
     */
    public static function issue(array $profile, array $secrets, int $number, int $day, string $email, string $name): string {
        if ($number < 1 || $number > self::MAX_NUMBER) throw new InvalidArgumentException('License number out of range');
        if ($email === '' || strlen($email) > self::MAX_FIELD_BYTES || preg_match('/[\x00-\x20\x7F]/', $email)) {
            throw new InvalidArgumentException('License e-mail is empty, too long or not a single word');
        }
        $name = self::cleanName($name);
        $mask = sodium_crypto_generichash($secrets['k1'] . pack('V', $number), '', 32);
        $payload = pack('CVV', 1, $number, $day) . ($secrets['k2'] ^ $mask)
            . chr(strlen($email)) . $email . chr(strlen($name)) . $name;
        $key = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($secrets['sign_seed']));
        $body = chunk_split(base64_encode($payload . sodium_crypto_sign_detached($profile['domain'] . $payload, $key)), 64, "\n");
        return "-----BEGIN {$profile['block']} LICENSE-----\n"
            . 'Licensed to: ' . ($name !== '' ? "{$name} <{$email}>" : $email) . "\n"
            . $body . "-----END {$profile['block']} LICENSE-----\n";
    }

    /** One line of at most 255 bytes, cut between characters: a line break in "Licensed to" makes the plugin refuse the block. */
    public static function cleanName(string $name): string {
        $name = trim((string)preg_replace('/[\p{Z}\p{C}]+/u', ' ', mb_scrub($name, 'UTF-8')));
        return rtrim(mb_strcut($name, 0, self::MAX_FIELD_BYTES, 'UTF-8'));
    }

    /**
     * Secrets file of a signing profile (JSON with hex k1, k2, sign_seed and optionally sign_pub, as the plugins' tools
     * write it). It must lie outside the application: whoever reads it can make licenses.
     * @return array{k1:string, k2:string, sign_seed:string}
     */
    public static function loadSecrets(string $file): array {
        $real = $file !== '' ? realpath($file) : false;
        if ($real === false || !is_file($real) || !is_readable($real)) throw new RuntimeException('License secrets file is missing or not readable');
        $root = strtolower(str_replace('\\', '/', (string)realpath(dirname(__DIR__)))) . '/';
        if (str_starts_with(strtolower(str_replace('\\', '/', $real)), $root)) throw new RuntimeException('License secrets file must be outside the application directory');
        $data = json_decode((string)file_get_contents($real), true);
        $secrets = [];
        foreach (['k1', 'k2', 'sign_seed'] as $field) {
            $hex = is_array($data) ? ($data[$field] ?? null) : null;
            if (!is_string($hex) || !preg_match('/\A[0-9a-fA-F]{64}\z/', $hex)) throw new RuntimeException("License secrets file has no valid {$field}");
            $secrets[$field] = (string)hex2bin($hex);
        }
        $public = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($secrets['sign_seed']));
        if (isset($data['sign_pub']) && !hash_equals(bin2hex($public), strtolower((string)$data['sign_pub']))) {
            throw new RuntimeException('License secrets file: sign_pub does not belong to sign_seed');
        }
        return $secrets;
    }
}
