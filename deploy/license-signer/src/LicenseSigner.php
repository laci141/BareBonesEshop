<?php
/**
 * The license signing service: runs on its own account, away from the shops, and is the only place with the signing
 * secrets. A shop asks for one license (product, number, day, buyer) and gets its text, nothing else. The same number
 * asked again gives the same license. It keeps a record of every license it signed, without the buyer: only a keyed hash,
 * enough to tell a repeated request from a different buyer (the signature itself is made again, it never differs).
 */
final class LicenseSigner {
    private const MAX_BODY_BYTES = 8192;

    public function __construct(private array $config) {}

    /** @return array{0:int, 1:array<string,mixed>} HTTP status and the JSON answer */
    public function handle(string $method, string $token, string $body): array {
        if ($method !== 'POST') return self::refuse(405, 'method');
        $client = $this->client($token);
        if ($client === null) return self::refuse(401, 'token');
        $request = strlen($body) <= self::MAX_BODY_BYTES ? json_decode($body, true) : null;
        if (!is_array($request)) return self::refuse(400, 'body', $client);
        [$product, $id, $days, $email, $name] = array_map(static fn(string $key): mixed => $request[$key] ?? null, ['product', 'id', 'days', 'email', 'name']);
        if (!is_string($product) || !is_int($id) || !is_int($days) || !is_string($email) || !is_string($name)) return self::refuse(400, 'fields', $client);
        $rights = $this->config['clients'][$client];
        if (!in_array($product, $rights['products'], true) || !isset($this->config['products'][$product])) return self::refuse(403, 'product', $client);
        if ($id < $rights['ids'][0] || $id > $rights['ids'][1]) return self::refuse(403, 'id', $client);
        if (abs($days - intdiv(time(), 86400)) > 1) return self::refuse(400, 'days', $client);
        return $this->sign($client, $product, $id, $days, $email, SignedLicense::cleanName($name));
    }

    private function sign(string $client, string $product, int $id, int $days, string $email, string $name): array {
        $profile = $this->config['products'][$product];
        $secrets = SignedLicense::loadSecrets($profile['secrets_file']);
        $buyer = hash_hmac('sha256', $email . "\n" . $name, $secrets['sign_seed']);
        $db = $this->db();
        $db->exec('BEGIN IMMEDIATE'); // the limit and the number are checked and taken by one request at a time
        try {
            $stmt = $db->prepare('SELECT client, days, buyer FROM signed WHERE product = ? AND id = ?');
            $stmt->execute([$product, $id]);
            $signed = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $refused = null;
            if ($signed) {
                if ($signed['client'] !== $client || !hash_equals($signed['buyer'], $buyer)) $refused = self::refuse(409, 'id_taken', $client);
                $days = (int)$signed['days'];
            } else {
                $stmt = $db->prepare('SELECT COUNT(*) FROM signed WHERE client = ? AND signed_at > ?');
                $stmt->execute([$client, time() - 3600]);
                $lastHour = (int)$stmt->fetchColumn();
                $stmt->closeCursor();
                if ($lastHour >= (int)$this->config['clients'][$client]['per_hour']) $refused = self::refuse(429, 'per_hour', $client);
            }
            if ($refused !== null) {
                $db->exec('ROLLBACK');
                return $refused;
            }
            $text = SignedLicense::issue($profile, $secrets, $id, $days, $email, $name);
            if (!$signed) {
                $db->prepare('INSERT INTO signed (product, id, client, days, buyer, signed_at) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$product, $id, $client, $days, $buyer, time()]);
            }
            $db->exec('COMMIT');
            return [200, ['license' => $text]];
        } catch (InvalidArgumentException $e) {
            $db->exec('ROLLBACK');
            return self::refuse(422, 'buyer', $client);
        } catch (Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function client(string $token): ?string {
        $hash = hash('sha256', $token);
        $found = null;
        foreach ($this->config['clients'] as $name => $client) {
            if (hash_equals(strtolower($client['token_sha256']), $hash)) $found = (string)$name;
        }
        return $found;
    }

    private function db(): PDO {
        $db = new PDO('sqlite:' . $this->config['database'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
        $db->exec('CREATE TABLE IF NOT EXISTS signed (product TEXT NOT NULL, id INTEGER NOT NULL, client TEXT NOT NULL, days INTEGER NOT NULL,
            buyer TEXT NOT NULL, signed_at INTEGER NOT NULL, PRIMARY KEY (product, id))');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_signed_client ON signed (client, signed_at)');
        return $db;
    }

    private static function refuse(int $status, string $code, string $client = '-'): array {
        error_log("license-signer: refused {$status} {$code} client={$client}");
        return [$status, ['error' => ['code' => $code]]];
    }
}
