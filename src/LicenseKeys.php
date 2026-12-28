<?php
/**
 * License keys of sold software. A SKU's license sources say how its license is made: 'signed_block' signs one for the
 * buyer (config license_profiles: by the signing service or SignedLicense here), 'key_pool' hands out the next ready-made key. Each bought unit gets
 * one license per source, once: issuing an order again returns the licenses it already has.
 */
final class LicenseKeys {
    public const ISSUER_SIGNED = 'signed_block';
    public const ISSUER_POOL = 'key_pool';
    public const ISSUERS = [self::ISSUER_SIGNED, self::ISSUER_POOL];
    /** Licenses made by hand with the plugins' own tools are numbered from 1; the shop's start here. */
    public const FIRST_NUMBER = 100000;

    private static ?array $configOverride = null;

    public static function setConfigForTesting(?array $config): void {
        self::$configOverride = $config;
    }

    public static function orderHasLicenses(int $orderId): bool {
        if (!Db::tableExists('license_sources')) return false;
        $stmt = Db::get()->prepare('SELECT 1 FROM order_items oi JOIN license_sources ls ON ls.sku = oi.sku AND ls.active = 1
            WHERE oi.order_id = ? LIMIT 1');
        $stmt->execute([$orderId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Issue every license the paid order is still missing, except of its credited lines, and return all its active ones.
     * One that cannot be issued now does not stop the others: LicenseUnavailable is thrown after them (incompleteItems()).
     * @return list<array<string,mixed>>
     */
    public static function issueForOrder(int $orderId): array {
        $order = Orders::byId($orderId);
        if (!$order || DigitalDelivery::supply($order) !== 'yes') throw new RuntimeException("Licenses require paid order #{$orderId}");
        // A dispute the shop won pays the order again: the licenses it revoked are valid again (as DigitalDelivery's downloads).
        // Before the read: a write while SQLite still has a cursor open fails as locked when another worker wrote meanwhile.
        Db::get()->prepare("UPDATE licenses SET status = 'active', revoked_at = NULL, revoked_reason = NULL, updated_at = " . Db::now() . "
            WHERE order_id = ? AND status = 'revoked' AND revoked_reason = 'disputed'")->execute([$orderId]);
        $stmt = Db::get()->prepare('SELECT oi.id AS order_item_id, oi.quantity, ls.id AS source_id, ls.issuer, ls.profile
            FROM order_items oi JOIN license_sources ls ON ls.sku = oi.sku AND ls.active = 1
            WHERE oi.order_id = ?' . DigitalDelivery::notCreditedLineSql('oi.id') . ' ORDER BY oi.id, ls.id');
        $stmt->execute([$orderId]);
        [$unavailable, $waiting] = [[], []]; // a line that has to wait takes no key of its other sources
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
            if (isset($unavailable[(int)$line['source_id']])) $waiting[(int)$line['order_item_id']] = true;
            if (isset($waiting[(int)$line['order_item_id']])) continue;
            try {
                for ($unit = 1; $unit <= (int)$line['quantity']; $unit++) {
                    match ((string)$line['issuer']) {
                        self::ISSUER_SIGNED => self::issueSigned($order, $line, $unit),
                        self::ISSUER_POOL => Db::retryDeadlocks(static fn() => self::issuePooled($order, $line, $unit)),
                        default => throw new RuntimeException("Unknown license issuer '{$line['issuer']}'"),
                    };
                }
            } catch (LicenseUnavailable $e) {
                $unavailable[(int)$line['source_id']] = $e;
                $waiting[(int)$line['order_item_id']] = true;
            }
        }
        if ($unavailable) throw reset($unavailable);
        return array_values(array_filter(self::forOrder($orderId), static fn(array $row): bool => $row['status'] === 'active'));
    }

    /** @return list<array<string,mixed>> */
    public static function forOrder(int $orderId): array {
        if (!Db::tableExists('licenses')) return [];
        $stmt = Db::get()->prepare('SELECT l.*, ls.sku, ls.label, ls.issuer FROM licenses l JOIN license_sources ls ON ls.id = l.source_id
            WHERE l.order_id = ? ORDER BY l.order_item_id, l.unit_no, l.source_id');
        $stmt->execute([$orderId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<int> order_item ids (credited lines left out) with a license still to be issued */
    public static function incompleteItems(int $orderId): array {
        $stmt = Db::get()->prepare("SELECT DISTINCT oi.id FROM order_items oi JOIN license_sources ls ON ls.sku = oi.sku AND ls.active = 1
            WHERE oi.order_id = ? AND oi.quantity > (SELECT COUNT(*) FROM licenses l WHERE l.order_item_id = oi.id AND l.source_id = ls.id AND l.unit_no <= oi.quantity
                AND (l.license_text <> '' OR l.delivered_at IS NOT NULL OR l.status <> 'active'))" . DigitalDelivery::notCreditedLineSql('oi.id'));
        $stmt->execute([$orderId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array<string,mixed>> issued licenses to mail now: of the lines that have all of theirs and are not credited */
    public static function toDeliver(int $orderId): array {
        $incomplete = self::incompleteItems($orderId);
        return array_values(array_filter(self::forOrder($orderId), static fn(array $license): bool => $license['status'] === 'active' && $license['delivered_at'] === null
            && $license['license_text'] !== '' && !in_array((int)$license['order_item_id'], $incomplete, true) && !DigitalDelivery::lineCredited((int)$license['order_item_id'])));
    }

    /** How many licenses of the order (line × active source × unit) are still to be issued or mailed; none of a credited line. */
    public static function undelivered(int $orderId): int {
        if (!self::orderHasLicenses($orderId)) return 0;
        $stmt = Db::get()->prepare("SELECT COALESCE(SUM(oi.quantity - (SELECT COUNT(*) FROM licenses l WHERE l.order_item_id = oi.id AND l.source_id = ls.id
                AND l.unit_no <= oi.quantity AND (l.delivered_at IS NOT NULL OR l.status <> 'active'))), 0)
            FROM order_items oi JOIN license_sources ls ON ls.sku = oi.sku AND ls.active = 1 WHERE oi.order_id = ?" . DigitalDelivery::notCreditedLineSql('oi.id'));
        $stmt->execute([$orderId]);
        return (int)$stmt->fetchColumn();
    }

    /** @param list<int> $ids */
    public static function markDelivered(array $ids): void {
        if (!$ids) return;
        Db::get()->prepare('UPDATE licenses SET delivered_at = ' . Db::now() . ', updated_at = ' . Db::now() . '
            WHERE delivered_at IS NULL AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')->execute($ids);
    }

    /** Delivered, active licenses of the customer's orders in the current store, newest first (account downloads page). */
    public static function forCustomer(int $customerId): array {
        if (!Db::tableExists('licenses')) return [];
        $stmt = Db::get()->prepare("SELECT l.id, l.order_item_id, l.license_text, ls.label, ls.sku, o.id AS order_id, o.order_number,
                o.status AS order_status, o.payment_status
            FROM licenses l JOIN license_sources ls ON ls.id = l.source_id JOIN orders o ON o.id = l.order_id
            WHERE o.customer_id = ? AND o.store_id = ? AND l.status = 'active' AND l.delivered_at IS NOT NULL ORDER BY o.id DESC, l.id LIMIT 200");
        $stmt->execute([$customerId, StoreContext::current()->id()]);
        return array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), DigitalDelivery::orderCoversDownload(...)));
    }

    /** @return list<array<string,mixed>> delivered, active licenses the order still pays for (the page after checkout) */
    public static function deliveredForOrder(array $order): array {
        $paid = ['order_status' => $order['status'], 'payment_status' => $order['payment_status']];
        return array_values(array_filter(self::forOrder((int)$order['id']), static fn(array $row): bool => $row['status'] === 'active'
            && $row['delivered_at'] !== null && DigitalDelivery::orderCoversDownload($row + $paid)));
    }

    /** The license as a .txt attachment: a mail client that re-wraps the message text would break a signed block. */
    public static function attachment(array $license): array {
        $name = trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', self::label($license)), '-');
        return ['filename' => 'license-' . ($name !== '' ? $name . '-' : '') . ($license['license_no'] ?? $license['id']) . '.txt',
            'content_type' => 'text/plain; charset=UTF-8', 'data' => (string)$license['license_text']];
    }

    public static function label(array $license): string {
        return (string)($license['label'] ?: $license['sku']);
    }

    /** The plugins verify offline, so a revoked license keeps working there: this only records it in the shop. */
    public static function revokeOrder(int $orderId, string $reason): int {
        if (!Db::tableExists('licenses')) return 0;
        $stmt = Db::get()->prepare("UPDATE licenses SET status = 'revoked', revoked_at = " . Db::now() . ', revoked_reason = ?, updated_at = ' . Db::now() . "
            WHERE order_id = ? AND status = 'active'");
        $stmt->execute([mb_strcut($reason, 0, 190), $orderId]);
        return $stmt->rowCount();
    }

    /**
     * Add ready-made keys to a 'key_pool' source: whole "-----BEGIN … LICENSE-----" blocks, or one key per line. A key the
     * source already has (used or not) is skipped.
     * @return array{added:int, skipped:int}
     */
    public static function addKeys(int $sourceId, string $input): array {
        $input = str_replace(["\r\n", "\r"], "\n", $input);
        if (preg_match_all('/^-----BEGIN ([^\n]+)-----\n.*?^-----END \1-----$/ms', $input, $blocks)) {
            $keys = array_map(static fn(string $block): string => $block . "\n", $blocks[0]);
        } else {
            $keys = array_values(array_filter(array_map('trim', explode("\n", $input)), static fn(string $key): bool => $key !== ''));
        }
        $result = Db::retryDeadlocks(static function () use ($sourceId, $keys): array {
            $insert = Db::get()->prepare(Db::insertIgnore() . ' INTO license_keys (source_id, key_text, key_hash) VALUES (?, ?, ?)');
            $added = 0;
            foreach ($keys as $key) {
                $insert->execute([$sourceId, $key, hash('sha256', $key)]);
                $added += $insert->rowCount();
            }
            return ['added' => $added, 'skipped' => count($keys) - $added];
        });
        if ($result['added'] > 0) self::resumeWaiting($sourceId);
        return $result;
    }

    /**
     * SQL: whether a license the SKU `$skuExpr` needs cannot be issued now (no free ready-made key, a profile that cannot
     * sign). Such a download is not for sale (VariantAvailability): the customer would pay for nothing.
     */
    public static function blockedSql(string $skuExpr): string {
        if (!Db::tableExists('license_sources')) return '0 = 1';
        $ready = array_map(Db::get()->quote(...), array_filter(self::profileNames(), static fn(string $name): bool => self::profileReady($name, false)));
        return "EXISTS (SELECT 1 FROM license_sources ls WHERE ls.sku = {$skuExpr} AND ls.active = 1 AND NOT (
            (ls.issuer = '" . self::ISSUER_POOL . "' AND EXISTS (SELECT 1 FROM license_keys lk WHERE lk.source_id = ls.id AND lk.license_id IS NULL))"
            . ($ready ? " OR (ls.issuer = '" . self::ISSUER_SIGNED . "' AND ls.profile IN (" . implode(', ', $ready) . '))' : '') . '))';
    }

    /** @return list<int> orders of the active store whose digital_fulfill job waits for a license (WorkerJobs), oldest first */
    public static function waitingOrders(): array {
        $waiting = array_filter(JobQueue::openJobs('digital_fulfill') ?? [], static fn(array $payload): bool => !empty($payload['_license_waits']));
        $ids = array_values(array_unique(array_map(static fn(array $payload): int => (int)($payload['order_id'] ?? 0), $waiting)));
        sort($ids);
        return $ids;
    }

    /** Deliver the waiting orders of the source's SKU now instead of at their next try. */
    private static function resumeWaiting(int $sourceId): void {
        $stmt = Db::get()->prepare('SELECT COUNT(*) FROM order_items oi JOIN license_sources ls ON ls.sku = oi.sku WHERE ls.id = ? AND oi.order_id = ?');
        foreach (self::waitingOrders() as $orderId) {
            $stmt->execute([$sourceId, $orderId]);
            if ((int)$stmt->fetchColumn() > 0 && self::undelivered($orderId) > 0) JobQueue::push('digital_fulfill', ['order_id' => $orderId], 2);
        }
    }

    /** Add a source or change the one with the same SKU and key; the licenses it issued stay. */
    public static function saveSource(array $source): void {
        Db::get()->prepare('INSERT INTO license_sources (sku, source_key, label, issuer, profile, active) VALUES (?, ?, ?, ?, ?, ?) ' . Db::upsertClause(
            'sku, source_key',
            'label=excluded.label, issuer=excluded.issuer, profile=excluded.profile, active=excluded.active, updated_at=' . Db::now(),
            'label=VALUES(label), issuer=VALUES(issuer), profile=VALUES(profile), active=VALUES(active), updated_at=' . Db::now()
        ))->execute([$source['sku'], $source['source_key'], $source['label'], $source['issuer'], $source['profile'], (int)$source['active']]);
    }

    /** @return list<string> */
    public static function profileNames(): array {
        return array_map('strval', array_keys((array)(self::config()['license_profiles'] ?? [])));
    }

    /** Whether the profile can sign now (configured; its secrets file valid, or the signing service set). */
    public static function profileReady(string $name, bool $log = true): bool {
        try {
            self::profile($name);
            return true;
        } catch (RuntimeException $e) {
            if ($log) Logger::warning('license.profile_not_ready', ['profile' => $name, 'error' => $e->getMessage()]);
            return false;
        }
    }

    public static function freeKeys(int $sourceId): int {
        $stmt = Db::get()->prepare('SELECT COUNT(*) FROM license_keys WHERE source_id = ? AND license_id IS NULL');
        $stmt->execute([$sourceId]);
        return (int)$stmt->fetchColumn();
    }

    /** The next ready-made key, in one transaction: a unit that finds none is not claimed. */
    private static function issuePooled(array $order, array $line, int $unit): void {
        $licenseId = self::claimUnit($order, $line, $unit);
        if ($licenseId === null) return;
        Db::get()->prepare('UPDATE licenses SET license_text = ? WHERE id = ?')->execute([self::takeKey((int)$line['source_id'], $licenseId), $licenseId]);
    }

    /**
     * The unit and its number are stored first and signed after: when the answer of the signing service is lost, the next
     * try asks for the same number and gets the same license.
     */
    private static function issueSigned(array $order, array $line, int $unit): void {
        $name = (string)$line['profile'];
        $profile = self::profile($name);
        $db = Db::get();
        Db::retryDeadlocks(static function () use ($db, $order, $line, $unit, $name): void {
            $licenseId = self::claimUnit($order, $line, $unit);
            if ($licenseId !== null) $db->prepare('UPDATE licenses SET profile = ?, license_no = ? WHERE id = ?')->execute([$name, self::nextNumber($name), $licenseId]);
        });
        $stmt = $db->prepare("SELECT id, license_no FROM licenses WHERE order_item_id = ? AND source_id = ? AND unit_no = ?
            AND license_text = '' AND delivered_at IS NULL AND status = 'active' AND license_no IS NOT NULL");
        $stmt->execute([(int)$line['order_item_id'], (int)$line['source_id'], $unit]);
        $license = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$license) return;
        [$number, $day, $email, $buyer] = [(int)$license['license_no'], intdiv(time(), 86400), trim((string)$order['customer_email']), (string)$order['customer_name']];
        $text = isset($profile['secrets'])
            ? SignedLicense::issue($profile, $profile['secrets'], $number, $day, $email, $buyer)
            : self::askSigner((int)$license['id'], ['product' => $name, 'id' => $number, 'days' => $day, 'email' => $email, 'name' => SignedLicense::cleanName($buyer)]);
        $db->prepare("UPDATE licenses SET license_text = ? WHERE id = ? AND license_text = ''")->execute([$text, (int)$license['id']]);
    }

    /** Claims the unit (unique key): null when it is already claimed, so a concurrent or repeated job makes no second license. */
    private static function claimUnit(array $order, array $line, int $unit): ?int {
        $insert = Db::get()->prepare(Db::insertIgnore() . " INTO licenses (store_id, order_id, order_item_id, source_id, unit_no, license_text) VALUES (?, ?, ?, ?, ?, '')");
        $insert->execute([(string)$order['store_id'], (int)$order['id'], (int)$line['order_item_id'], (int)$line['source_id'], $unit]);
        return $insert->rowCount() === 0 ? null : (int)Db::get()->lastInsertId();
    }

    /** The license text from the signing service (deploy/license-signer). While it refuses or is down, the order waits. */
    private static function askSigner(int $licenseId, array $request): string {
        $signer = self::config()['license_signer'];
        try {
            $text = JsonHttpClient::request($signer['url'], '/index.php', 'POST', $request, ['X-License-Token: ' . $signer['token']], 10)['license'] ?? null;
        } catch (RuntimeException $e) {
            if ($e->getCode() === 422) throw $e; // the buyer's e-mail cannot be in a license: waiting does not help
            if ($e->getCode() === 409) { // the number is signed for another buyer (e.g. the order's e-mail was corrected since): the next try takes a new one
                Db::retryDeadlocks(static fn() => Db::get()->prepare('UPDATE licenses SET license_no = ? WHERE id = ? AND license_no = ?')
                    ->execute([self::nextNumber($request['product']), $licenseId, $request['id']]));
            }
            throw new LicenseUnavailable('License signer: ' . $e->getMessage(), 0, $e);
        }
        if (!is_string($text) || !preg_match('~\A-----BEGIN ([^\n]+) LICENSE-----\nLicensed to: [^\n]+\n[A-Za-z0-9+/=\n]+-----END \1 LICENSE-----\n\z~', $text)) {
            throw new LicenseUnavailable('License signer: the answer is not a license');
        }
        return $text;
    }

    /** @return array<string,mixed> the configured profile that can sign now, with its `secrets` unless the signing service has them */
    private static function profile(string $name): array {
        $profile = (self::config()['license_profiles'] ?? [])[$name] ?? null;
        if (is_array($profile) && !empty($profile['signer'])) {
            $signer = (array)(self::config()['license_signer'] ?? []);
            if (!str_starts_with((string)($signer['url'] ?? ''), 'https://') || strlen((string)($signer['token'] ?? '')) < 32) {
                throw new LicenseUnavailable("License profile '{$name}' needs license_signer (https url, token of 32+ characters)");
            }
            return $profile;
        }
        if (!is_array($profile) || (string)($profile['domain'] ?? '') === '' || (string)($profile['block'] ?? '') === '') {
            throw new LicenseUnavailable("License profile '{$name}' is not configured");
        }
        try {
            return ['secrets' => SignedLicense::loadSecrets((string)($profile['secrets_file'] ?? ''))] + $profile;
        } catch (RuntimeException $e) {
            throw new LicenseUnavailable($e->getMessage(), 0, $e);
        }
    }

    /** The counter row stays locked until the transaction ends, so two licenses never share a number. */
    private static function nextNumber(string $profile): int {
        $db = Db::get();
        $first = max(1, (int)(self::config()['license_signer']['first_number'] ?? self::FIRST_NUMBER));
        $db->prepare(Db::insertIgnore() . ' INTO license_counters (profile, next_no) VALUES (?, ?)')->execute([$profile, $first]);
        $db->prepare('UPDATE license_counters SET next_no = CASE WHEN next_no < ? THEN ? ELSE next_no END + 1 WHERE profile = ?')->execute([$first, $first, $profile]);
        $stmt = $db->prepare('SELECT next_no - 1 FROM license_counters WHERE profile = ?');
        $stmt->execute([$profile]);
        $number = (int)$stmt->fetchColumn();
        $stmt->closeCursor();
        return $number;
    }

    private static function takeKey(int $sourceId, int $licenseId): string {
        $db = Db::get();
        $stmt = $db->prepare('SELECT id, key_text FROM license_keys WHERE source_id = ? AND license_id IS NULL ORDER BY id LIMIT 1' . (Db::isMysql() ? ' FOR UPDATE' : ''));
        $stmt->execute([$sourceId]);
        $key = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$key) throw new LicenseUnavailable("No free license key left for license source #{$sourceId}");
        $db->prepare('UPDATE license_keys SET license_id = ? WHERE id = ?')->execute([$licenseId, (int)$key['id']]);
        return (string)$key['key_text'];
    }

    /** The upgrade's theme check renders products in a copy without config.php: no profiles there. */
    private static function config(): array {
        if (self::$configOverride !== null) return self::$configOverride;
        $file = AppConfig::path(dirname(__DIR__));
        return is_file($file) ? require $file : [];
    }
}
