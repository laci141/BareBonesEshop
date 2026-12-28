<?php

// Operator request 2026-12-28: license keys of a paid order are issued by the digital_fulfill job, mailed with the download
// links (text and .txt attachment), shown in the account, revoked with the order and erased with the customer.
echo "\n--- License keys: delivery of a paid order ---\n";
foreach ($GLOBALS as $lidValue) if ($lidValue instanceof PDOStatement) $lidValue->closeCursor();
$lidDb = Db::get();
(require dirname(TEST_CLI_DIR) . '/migrations/20261228120000_license_keys.php')->up($lidDb, Db::isSqlite());
Db::forgetSchema();
$lidEnv = getenv('MAIL_ADAPTER');
putenv('MAIL_ADAPTER=smtp');
$lidJobs = test_fixture_path('lid-jobs');
JobQueue::setDir($lidJobs);
if (!class_exists('LidCaptureMail', false)) {
    class LidCaptureMail implements MailAdapter {
        /** @var list<array> */
        public array $sent = [];
        public string $status = 'sent';
        public function send(array $msg): array { $this->sent[] = $msg; return ['status' => $this->status, 'message' => '']; }
        public function adapterId(): string { return 'smtp'; }
    }
}
$lidRoot = test_fixture_path('license-delivery');
mkdir($lidRoot);
$lidProduct = json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/license-vectors.json'), true)['products'][0];
file_put_contents($lidRoot . '/secrets.json', json_encode($lidProduct['secrets']));
$lidSku = 'LID-' . bin2hex(random_bytes(3));
$lidMail = new LidCaptureMail();
$lidStore = StoreContext::current();
$lidConfig = ['app_url' => 'https://lid.example.test', 'license_profiles' => ['lid' => ['domain' => $lidProduct['domain'], 'block' => $lidProduct['block'], 'secrets_file' => $lidRoot . '/secrets.json']]]
    + require AppConfig::path(dirname(TEST_CLI_DIR));
try {
    LicenseKeys::setConfigForTesting($lidConfig);
    DigitalDelivery::setConfigForTesting($lidConfig);
    MailService::useAdapter($lidMail);
    $lidDb->prepare("INSERT INTO customers (email, name, password_hash, store_id) VALUES (?, 'Žofia Kováčová', 'x', 'default')")->execute([$lidSku . '@lid.example.test']);
    $lidCustomer = (int)$lidDb->lastInsertId();
    $lidDb->prepare("INSERT INTO categories (name, slug) VALUES (?, ?)")->execute([$lidSku, strtolower($lidSku)]);
    $lidDb->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status) VALUES ('default', ?, ?, ?, 'Plugin', 1000, 50, 'active')")
        ->execute([(int)$lidDb->lastInsertId(), $lidSku, strtolower($lidSku)]);
    $lidProductId = (int)$lidDb->lastInsertId();
    $lidDb->prepare("INSERT INTO digital_assets (sku, asset_key, label, storage_path, download_name) VALUES (?, 'default', 'Installer', 'lid/setup.exe', 'setup.exe')")->execute([$lidSku]);
    LicenseKeys::saveSource(['sku' => $lidSku, 'source_key' => 'signed', 'label' => 'Low <Lantern>', 'issuer' => LicenseKeys::ISSUER_SIGNED, 'profile' => 'lid', 'active' => 1]);
    LicenseKeys::saveSource(['sku' => $lidSku, 'source_key' => 'pool', 'label' => 'Other plugin', 'issuer' => LicenseKeys::ISSUER_POOL, 'profile' => '', 'active' => 1]);
    $lidPool = (int)$lidDb->query("SELECT id FROM license_sources WHERE sku = '{$lidSku}' AND source_key = 'pool'")->fetchColumn();
    $lidDb->prepare("INSERT INTO orders (order_number, customer_id, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id, locale)
        VALUES (?, ?, 'processing', 'paid', 'Žofia Kováčová', ?, 'card', 1000, 1000, 'eur', 'default', 'sk')")->execute([$lidSku, $lidCustomer, strtolower($lidSku) . '@lid.example.test']);
    $lidOrder = (int)$lidDb->lastInsertId();
    $lidDb->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, ?, 'Plugin', 1, 1000, 1000)")->execute([$lidOrder, $lidProductId, $lidSku]);
    $lidDb->prepare("INSERT INTO order_consents (order_id, consent_key, version, consent_text, user_agent) VALUES (?, 'digital_delivery', '2026-10-22', 'lid', '')")->execute([$lidOrder]);
    $lidRun = static function () use ($lidOrder): string {
        try { WorkerJobs::handleDigitalFulfill(['order_id' => $lidOrder], []); return 'ok'; } catch (Throwable $e) { return $e->getMessage(); }
    };
    $lidStates = static fn(): array => array_map(static fn(array $l): array => [$l['status'], $l['delivered_at'] !== null], LicenseKeys::forOrder($lidOrder));

    // 1. An empty key pool: nothing is mailed and no download link is granted; the order still has something to deliver.
    assert_equals([true, 0, 0, 2], [$lidRun() === 'ok' && LicenseKeys::waitingOrders() === [$lidOrder], count($lidMail->sent), count(DigitalDelivery::forOrder($lidOrder)), LicenseKeys::undelivered($lidOrder)],
        'License delivery: with an empty key pool the order waits, no link is granted and no mail sent');
    LicenseKeys::addKeys($lidPool, "POOL-1\nPOOL-2");

    // 2. A failed mail delivers nothing; the next try mails the same licenses.
    $lidMail->status = 'failed';
    $lidRun();
    $lidFirst = array_column(LicenseKeys::forOrder($lidOrder), 'license_text');
    assert_equals([[['active', false], ['active', false]], []], [$lidStates(), LicenseKeys::forCustomer($lidCustomer)],
        'License delivery: after a failed mail the licenses wait undelivered and are not in the account yet');
    $lidMail->status = 'sent';
    $lidMail->sent = [];
    assert_equals(['ok', [['active', true], ['active', true]], $lidFirst, 0], [$lidRun(), $lidStates(), array_column(LicenseKeys::forOrder($lidOrder), 'license_text'), LicenseKeys::undelivered($lidOrder)],
        'License delivery: the retry mails the same licenses and marks them delivered');
    $lidMsg = $lidMail->sent[0] ?? ['html' => '', 'text' => '', 'attachments' => []];
    assert_equals([1, true, true, true], [count($lidMail->sent), str_contains($lidMsg['html'], '>' . htmlspecialchars($lidFirst[0], ENT_QUOTES) . '</pre>') && str_contains($lidMsg['html'], 'Low &lt;Lantern&gt;'),
        str_contains($lidMsg['text'], $lidFirst[0]) && str_contains($lidMsg['text'], 'POOL-1'), str_contains($lidMsg['html'], 'download.php?token=')],
        'License delivery: one mail carries the download link and every license, unchanged in HTML and text');
    assert_equals([$lidFirst, true], [array_column($lidMsg['attachments'], 'data'), str_starts_with((string)($lidMsg['attachments'][0]['filename'] ?? ''), 'license-Low-Lantern-')],
        'License delivery: each license is attached as a .txt file byte for byte');
    // Django's check of a real mail: the .txt left as application/octet-stream, so its charset was lost. A long buyer line is not wrapped.
    $lidLong = 'Licensed to: ' . str_repeat('Štúdio ', 20) . '<lid@example.test>';
    $lidRaw = MimeMessage::build(['to' => 'lid@example.test', 'from' => 'shop@example.test', 'subject' => 'x', 'html' => "<pre>{$lidLong}</pre>", 'text' => $lidLong,
        'attachments' => [$lidMsg['attachments'][0], ['content_type' => "text/plain; charset=UTF-8\n", 'data' => 'x'], ['content_type' => 'text/plain; charset=x; name=y', 'data' => 'x']]]);
    assert_equals([1, 2, true], [substr_count($lidRaw, 'Content-Type: text/plain; charset=UTF-8; name='), substr_count($lidRaw, 'Content-Type: application/octet-stream; name='),
        str_contains(quoted_printable_decode($lidRaw), "\r\n{$lidLong}\r\n")], 'License delivery: on the wire the .txt is UTF-8 text and a long buyer line stays one line');
    $lidLog = (string)$lidDb->query("SELECT payload FROM email_log WHERE order_id = {$lidOrder} ORDER BY id DESC LIMIT 1")->fetchColumn();
    assert_true(!str_contains($lidLog, 'POOL-1') && !str_contains($lidLog, 'BEGIN') && str_contains($lidLog, '[redacted]'), 'License delivery: the e-mail log keeps no license key');

    // 3. The account shows them; a repeated paid event mails nothing.
    assert_equals([2, 'ok', 1], [count(LicenseKeys::forCustomer($lidCustomer)), $lidRun(), count($lidMail->sent)], 'License delivery: in the account once delivered, not mailed again by a repeated job');
    $lidAccount = (new ReflectionMethod(AccountViewModel::class, 'downloads'))->invoke(null, $lidCustomer);
    assert_equals([[$lidSku], [$lidSku, $lidSku]], [array_column($lidAccount, 'sku'), array_column(LicenseKeys::forCustomer($lidCustomer), 'sku')],
        'License delivery: the account\'s downloads and licenses carry the sku of their order line, so a theme can show them together');
    assert_equals('delivered', DigitalDelivery::queueManualDelivery(Orders::byId($lidOrder), 'lid-admin'), 'License delivery: delivery by hand says everything was delivered');

    // 4. A dispute revokes, winning it restores the same licenses without a mail; a refund revokes for good.
    WorkerJobs::handleDigitalRevoke(['order_id' => $lidOrder, 'reason' => 'disputed'], []);
    $lidDisputed = [$lidStates(), count(LicenseKeys::forCustomer($lidCustomer))];
    $lidRun();
    assert_equals([[[['revoked', true], ['revoked', true]], 0], [['active', true], ['active', true]], $lidFirst, 1],
        [$lidDisputed, $lidStates(), array_column(LicenseKeys::forOrder($lidOrder), 'license_text'), count($lidMail->sent)], 'License delivery: a won dispute restores the revoked licenses, no new ones and no mail');

    // 5. Export and erasure: the license text names the buyer.
    $lidExport = json_encode(GdprService::exportCustomer($lidCustomer), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    assert_true(str_contains((string)$lidExport, 'POOL-1'), 'License GDPR: the export carries the customer\'s licenses');
    GdprService::anonymizeCustomer($lidCustomer);
    assert_equals([['', ''], 2], [array_column(LicenseKeys::forOrder($lidOrder), 'license_text'), count($lidStates())], 'License GDPR: erasure removes the license text and keeps its record');

    WorkerJobs::handleDigitalRevoke(['order_id' => $lidOrder, 'reason' => 'refunded'], []);
    $lidRun();
    assert_equals([['revoked', true], ['revoked', true]], $lidStates(), 'License delivery: a refunded order\'s licenses stay revoked');

    // 6. A staging copy: no unsold key and no signing profile of live.
    $lidDb->beginTransaction();
    StagingClone::detach($lidDb);
    $lidFree = LicenseKeys::freeKeys($lidPool);
    $lidDb->rollBack();
    assert_equals([0, 1, true], [$lidFree, LicenseKeys::freeKeys($lidPool), in_array('license_profiles', (new ReflectionClassConstant(StagingClone::class, 'RESET'))->getValue(), true)],
        'License staging: the copy has no unsold license keys and no signing profile');

    // 7. Capability review run 816: through the shop's own checks and queue. A download whose license cannot be issued is not
    //    for sale; an order paid when the last key was gone waits in the queue and is delivered once keys are added.
    $lidDb->prepare("UPDATE products SET product_type = 'digital' WHERE id = ?")->execute([$lidProductId]);
    $lidOffered = static function () use ($lidProductId): array {
        $_SESSION['cart'] = [];
        $_SESSION['cart'][$lidProductId . ':0'] = ['product_id' => $lidProductId, 'variant_id' => null, 'qty' => 1];
        $line = Cart::enriched()['items'][0] ?? [];
        $_SESSION['cart'] = [];
        return [VariantAvailability::isPurchasable($lidProductId), VariantAvailability::purchasableMany([$lidProductId])[$lidProductId], $line['available'] ?? null];
    };
    $lidWork = static function (): int { // one pass of cli/worker.php over the ready digital_fulfill jobs
        $done = 0;
        foreach (JobQueue::pull(100) as $job) {
            if ($job['type'] !== 'digital_fulfill') continue;
            $claim = JobQueue::markProcessing($job);
            try { WorkerJobs::handleDigitalFulfill($job['payload'], $job); JobQueue::complete($claim); $done++; } catch (Throwable $e) { JobQueue::fail($claim, $job, $e->getMessage()); }
        }
        return $done;
    };
    $lidPaid = static function (string $suffix) use ($lidDb, $lidSku, $lidProductId): int {
        $lidDb->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id, locale)
            VALUES (?, 'processing', 'paid', 'Lid', ?, 'card', 1000, 1000, 'eur', 'default', 'sk')")->execute([$lidSku . $suffix, strtolower($lidSku . $suffix) . '@lid.example.test']);
        $order = (int)$lidDb->lastInsertId();
        $lidDb->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, ?, 'Plugin', 1, 1000, 1000)")->execute([$order, $lidProductId, $lidSku]);
        $lidDb->prepare("INSERT INTO order_consents (order_id, consent_key, version, consent_text, user_agent) VALUES (?, 'digital_delivery', '2026-10-22', 'lid', '')")->execute([$order]);
        FulfillmentDispatcher::queue('paid', ['id' => $order]);
        return $order;
    };
    $lidWithKey = $lidOffered();
    $lidDb->exec("DELETE FROM license_keys WHERE source_id = {$lidPool} AND license_id IS NULL");
    $lidNoKey = $lidOffered();
    LicenseKeys::addKeys($lidPool, 'POOL-3');
    LicenseKeys::setConfigForTesting(['license_profiles' => []] + $lidConfig);
    $lidNoProfile = $lidOffered();
    LicenseKeys::setConfigForTesting($lidConfig);
    assert_equals([[true, true, true], [false, false, false], [false, false, false]], [$lidWithKey, $lidNoKey, $lidNoProfile],
        'License sale: a download is for sale only while every license it needs can be issued (free key, signing profile)');

    $lidMail->sent = [];
    [$lidA, $lidB] = [$lidPaid('-A'), $lidPaid('-B')]; // both paid, one key left
    $lidWork();
    $lidShort = [LicenseKeys::undelivered($lidA), LicenseKeys::undelivered($lidB)];
    sort($lidShort); // either may take the last key: jobs of one second have no order
    $lidWaiting = [...$lidShort, count($lidMail->sent), $lidWork(), JobQueue::stats()['failed']];
    LicenseKeys::addKeys($lidPool, "POOL-4\nPOOL-5");
    $lidWork();
    assert_equals([[0, 2, 1, 0, 0], [0, 0, 2]], [$lidWaiting, [LicenseKeys::undelivered($lidA), LicenseKeys::undelivered($lidB), count($lidMail->sent)]],
        'License sale: an order paid after the last key waits without failing and is delivered when keys are added');
    LicenseKeys::addKeys($lidPool, 'POOL-6');
    assert_equals([0, 2], [$lidWork(), count($lidMail->sent)], 'License sale: adding more keys delivers nothing twice');

    // A signing profile that was not ready needs no key added: the waiting job itself delivers once its delay is over.
    LicenseKeys::setConfigForTesting(['license_profiles' => []] + $lidConfig);
    [$lidC, $lidD] = [$lidPaid('-C'), $lidPaid('-D')];
    $lidWork();
    LicenseKeys::addKeys($lidPool, 'POOL-7'); // the profile still cannot sign: no second waiting job
    $lidWork();
    $lidWaits = array_values(array_filter(JobQueue::openJobs('digital_fulfill') ?? [], static fn(array $payload): bool => in_array((int)$payload['order_id'], [$lidC, $lidD], true)));
    LicenseKeys::setConfigForTesting($lidConfig);
    $lidDb->prepare("UPDATE orders SET payment_status = 'refunded', status = 'refunded' WHERE id = ?")->execute([$lidD]);
    foreach ($lidWaits as $lidPayload) WorkerJobs::handleDigitalFulfill($lidPayload, []);
    assert_equals([2, 0, 0, 3], [count($lidWaits), LicenseKeys::undelivered($lidC), count(LicenseKeys::forOrder($lidD)), count($lidMail->sent)],
        'License sale: once the profile signs, the waiting order is delivered and one refunded meanwhile is not');

    // 8. Retention: the license text is kept as long as its order, by the country of the store that sold it.
    $lidStores = Bootstrap::stores();
    $lidDe = (string)array_key_first(array_filter($lidStores['stores'], static fn(array $s): bool => strtoupper((string)($s['legal']['country'] ?? '')) === 'DE'));
    $lidOld = $lidPaid('-E');
    $lidDb->prepare('UPDATE orders SET store_id = ? WHERE id = ?')->execute([$lidDe, $lidOld]);
    LicenseKeys::addKeys($lidPool, 'POOL-8');
    StoreContext::activate(StoreContext::resolve($lidStores, '/', '', $lidDe));
    LicenseKeys::issueForOrder($lidOld);
    $lidDb->prepare('UPDATE licenses SET created_at = ? WHERE order_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 3000 * 86400), $lidOld]);
    $lidPolicy = json_decode((string)file_get_contents(dirname(TEST_CLI_DIR) . '/config/data-retention.json'), true)['policies']['licenses_pii'];
    $lidDue = static fn(int $germanDays): int => (int)GdprService::applyRetention('licenses_pii', ['ttl_days' => 4000, 'ttl_days_by_country' => ['DE' => $germanDays]] + $lidPolicy, 'dry-run')['affected'];
    assert_equals([[$lidDe, $lidDe], 2, 0], [array_column(LicenseKeys::forOrder($lidOld), 'store_id'), $lidDue(2500), $lidDue(3500)],
        'License GDPR: retention erases the license text after the period of the selling store\'s country');
} catch (Throwable $e) {
    assert_true(false, 'License delivery (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    if ($lidDb->inTransaction()) $lidDb->rollBack();
    StoreContext::activate($lidStore);
    MailService::useAdapter(null);
    LicenseKeys::setConfigForTesting(null);
    DigitalDelivery::setConfigForTesting(null);
    putenv($lidEnv === false ? 'MAIL_ADAPTER' : "MAIL_ADAPTER={$lidEnv}");
    @unlink($lidRoot . '/secrets.json');
    @rmdir($lidRoot);
}
