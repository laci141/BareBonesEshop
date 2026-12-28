<?php

// Capability review run 821: a paid order of two plugins, one of them without a free license key. The missing key held back
// the other plugin too, and once one line was refunded the waiting job ended silently: the plugin still paid for was never
// delivered, not even by hand. Credits and refunds go through the return, the credit note and the payment_refund job.
echo "\n--- License keys: an order refunded in part ---\n";
foreach ($GLOBALS as $lprValue) if ($lprValue instanceof PDOStatement) $lprValue->closeCursor();
$lprDb = Db::get();
(require dirname(TEST_CLI_DIR) . '/migrations/20261228120000_license_keys.php')->up($lprDb, Db::isSqlite());
Db::forgetSchema();
$lprEnv = getenv('MAIL_ADAPTER');
putenv('MAIL_ADAPTER=smtp');
JobQueue::setDir(test_fixture_path('lpr-jobs'));
if (!class_exists('LprMail', false)) {
    class LprMail implements MailAdapter {
        /** @var list<array> */
        public array $sent = [];
        public string $status = 'sent';
        public function send(array $msg): array { $this->sent[] = $msg; return ['status' => $this->status, 'message' => '']; }
        public function adapterId(): string { return 'smtp'; }
    }
    class LprStripe extends StripePayment {
        public string $status = 'succeeded';
        public function __construct() { parent::__construct([]); }
        public function refundWithIdempotency(string $paymentId, int $amount, string $idempotencyKey): array {
            return ['refund_id' => 're_lpr_' . substr(sha1($idempotencyKey), 0, 12), 'status' => $this->status];
        }
    }
}
$lprStore = StoreContext::current();
Bootstrap::initStoreContext('/', '', 'default');
VatService::reset();
$lprRoot = test_fixture_path('license-partial');
mkdir($lprRoot);
$lprVector = json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/license-vectors.json'), true)['products'][0];
file_put_contents($lprRoot . '/secrets.json', json_encode($lprVector['secrets']));
$lprConfig = ['app_url' => 'https://lpr.example.test', 'license_profiles' => ['lpr' => ['domain' => $lprVector['domain'], 'block' => $lprVector['block'], 'secrets_file' => $lprRoot . '/secrets.json']]]
    + require AppConfig::path(dirname(TEST_CLI_DIR));
$lprMail = new LprMail();
$lprStripe = new LprStripe();
$lprAdapters = new ReflectionProperty(Adapters::class, 'instances');
$lprSavedAdapters = $lprAdapters->getValue();
$lprTag = 'LPR' . bin2hex(random_bytes(3));
[$lprA, $lprB] = [$lprTag . '-A', $lprTag . '-B'];
try {
    $lprAdapters->setValue(null, ['payment' => $lprStripe] + $lprSavedAdapters);
    LicenseKeys::setConfigForTesting($lprConfig);
    DigitalDelivery::setConfigForTesting($lprConfig);
    MailService::useAdapter($lprMail);
    $lprDb->prepare('INSERT INTO categories (name, slug) VALUES (?, ?)')->execute([$lprTag, strtolower($lprTag)]);
    $lprCategory = (int)$lprDb->lastInsertId();
    $lprProducts = [];
    foreach ([$lprA, $lprB] as $lprSku) {
        $lprDb->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status, product_type) VALUES ('default', ?, ?, ?, ?, 1000, 50, 'active', 'digital')")
            ->execute([$lprCategory, $lprSku, strtolower($lprSku), $lprSku]);
        $lprProducts[$lprSku] = (int)$lprDb->lastInsertId();
        $lprDb->prepare("INSERT INTO digital_assets (sku, asset_key, label, storage_path, download_name) VALUES (?, 'default', ?, 'lpr/setup.exe', 'setup.exe')")->execute([$lprSku, 'Installer ' . $lprSku]);
    }
    LicenseKeys::saveSource(['sku' => $lprA, 'source_key' => 'signed', 'label' => 'Plugin A', 'issuer' => LicenseKeys::ISSUER_SIGNED, 'profile' => 'lpr', 'active' => 1]);
    LicenseKeys::saveSource(['sku' => $lprB, 'source_key' => 'pool', 'label' => 'Plugin B', 'issuer' => LicenseKeys::ISSUER_POOL, 'profile' => '', 'active' => 1]);
    $lprPool = (int)$lprDb->query("SELECT id FROM license_sources WHERE sku = '{$lprB}'")->fetchColumn();

    /** A paid, invoiced order of A and B; $paymentId '' = a bank transfer, refunded by hand. */
    $lprOrder = static function (string $tag, bool $card = true) use ($lprDb, $lprTag, $lprProducts): int {
        $ctx = ['seller_country' => 'SK', 'customer_country' => 'SK'];
        $lines = [];
        foreach ($lprProducts as $sku => $id) $lines[] = ['product_id' => $id, 'sku' => $sku, 'qty' => 1, 'price' => 1000, 'product_type' => 'digital'];
        $snapshot = VatService::buildSnapshot($lines, $ctx, ['currency' => 'eur']);
        $lprDb->prepare("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_addr, subtotal, total, currency, status, payment_status, payment_method, payment_id,
                payment_method_snapshot, shipping_method, vat_scenario, financial_snapshot, store_id, locale)
            VALUES (?, 'Lpr', ?, '', '{\"country\":\"SK\"}', 2000, 2000, 'eur', 'delivered', 'paid', ?, ?, ?, 'pickup', 'domestic', ?, 'default', 'sk')")
            ->execute([$lprTag . '-' . $tag, strtolower($lprTag . $tag) . '@lpr.example.test', $card ? 'stripe' : 'bank_transfer', $card ? 'pi_' . $lprTag . $tag : null,
                json_encode($card ? ['provider' => 'stripe', 'service_type' => 'online_card'] : ['provider' => 'manual', 'service_type' => 'bank_transfer']), json_encode($snapshot)]);
        $order = (int)$lprDb->lastInsertId();
        foreach ($lprProducts as $sku => $id) $lprDb->prepare('INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, ?, ?, 1, 1000, 1000)')->execute([$order, $id, $sku, $sku]);
        $lprDb->prepare("INSERT INTO order_consents (order_id, consent_key, version, consent_text, user_agent) VALUES (?, 'digital_delivery', '2026-10-22', 'lpr', '')")->execute([$order]);
        InvoiceService::issue($order);
        return $order;
    };
    /** The merchant takes back line B: return, credit note. Returns the payment_refund job's payload. */
    $lprCreditB = static function (int $order) use ($lprDb, $lprTag): array {
        $item = (int)Orders::items($order)[1]['id'];
        [, $rma, $error] = Rma::create($order, null, 'Plugin B back', [$item => 1]);
        if (!$rma) throw new RuntimeException('return refused: ' . $error);
        Rma::setStatus((int)$rma, 'approved');
        $returned = (int)Rma::items((int)$rma)[0]['id'];
        Rma::receive((int)$rma, [$returned => ['quantity' => 1, 'disposition' => 'repair']], $lprTag . '-receipt-' . $order);
        $invoice = (int)$lprDb->query("SELECT id FROM invoices WHERE order_id = {$order} AND type = 'invoice'")->fetchColumn();
        $credit = InvoiceService::credit($invoice, (int)$rma, [$returned => 1], $lprTag . '-credit-' . $order);
        return ['order_id' => $order, 'payment_id' => (string)(Orders::byId($order)['payment_id'] ?? ''), 'amount' => -(int)$credit['total_gross'],
            'refund_id' => (int)$credit['refund_id'], 'idempotency_key' => $lprTag . '-credit-' . $order];
    };
    /** Runs the order's open digital_fulfill jobs, delays over (each in turn, as the worker). */
    $lprWork = static function (int $order, ?array $payloads = null): void {
        $open = $payloads ?? array_values(array_filter(JobQueue::openJobs('digital_fulfill') ?? [], static fn(array $p): bool => (int)($p['order_id'] ?? 0) === $order));
        JobQueue::setDir(test_fixture_path('lpr-jobs-' . bin2hex(random_bytes(4))));
        foreach ($open as $payload) WorkerJobs::handleDigitalFulfill($payload, []);
    };
    $lprOpen = static fn(int $order): int => count(array_filter(JobQueue::openJobs('digital_fulfill') ?? [], static fn(array $p): bool => (int)($p['order_id'] ?? 0) === $order));
    /** [mails with A's license and link, mails with anything of B, A's active licenses, B's licenses, links] of the order. */
    $lprGot = static function (int $order) use ($lprMail, $lprDb, $lprTag, $lprA, $lprB): array {
        $to = (string)Orders::byId($order)['customer_email'];
        $mails = array_values(array_filter($lprMail->sent, static fn(array $m): bool => $m['to'] === $to));
        $licenses = array_filter(LicenseKeys::forOrder($order), static fn(array $l): bool => $l['delivered_at'] !== null);
        return [
            count(array_filter($mails, static fn(array $m): bool => str_contains($m['text'], 'LICENSE-----') && str_contains($m['text'], 'Installer ' . $lprA))),
            count(array_filter($mails, static fn(array $m): bool => str_contains($m['text'], 'LPR-KEY') || str_contains($m['text'], 'Installer ' . $lprB))),
            count(array_filter($licenses, static fn(array $l): bool => $l['sku'] === $lprA)),
            count(array_filter($licenses, static fn(array $l): bool => $l['sku'] === $lprB)),
            array_column(array_filter(DigitalDelivery::forOrder($order), static fn(array $e): bool => $e['status'] === 'active'), 'sku'),
        ];
    };
    $lprOnlyA = [1, 0, 1, 0, [$lprA]];
    $lprNothing = [0, 0, 0, 0, []];

    // 1. B has no free key: A is delivered at once, B waits, and comes in its own mail once a key is added.
    $lprSplit = $lprOrder('split');
    $lprWork($lprSplit, [['order_id' => $lprSplit]]);
    assert_equals([$lprOnlyA, 1], [$lprGot($lprSplit), $lprOpen($lprSplit)], 'License partial: the plugin that can be delivered is not held back by the one without a key, which waits');
    $lprWork($lprSplit);
    assert_equals([$lprOnlyA, 1], [$lprGot($lprSplit), $lprOpen($lprSplit)], 'License partial: the next try of the waiting line mails nothing again');
    LicenseKeys::addKeys($lprPool, 'LPR-KEY-1');
    $lprWork($lprSplit);
    assert_equals([1, 1, 1, 1, [$lprA, $lprB], 0], [...$lprGot($lprSplit), LicenseKeys::undelivered($lprSplit)], 'License partial: the waiting plugin is delivered alone when its key is added');

    // 2. Nothing can be issued (the signing profile is not ready either), B is credited meanwhile: A comes once it can be signed.
    LicenseKeys::setConfigForTesting(['license_profiles' => []] + $lprConfig);
    $lprCard = $lprOrder('card');
    $lprWork($lprCard, [['order_id' => $lprCard]]);
    $lprRefund = $lprCreditB($lprCard);
    $lprWork($lprCard);
    $lprStates = [(string)Orders::byId($lprCard)['payment_status'], $lprGot($lprCard), $lprOpen($lprCard)];
    WorkerJobs::handlePaymentRefund($lprRefund, []);
    $lprStates[] = (string)Orders::byId($lprCard)['payment_status'];
    LicenseKeys::setConfigForTesting($lprConfig);
    $lprWork($lprCard);
    assert_equals([['refund_pending', $lprNothing, 1, 'partially_refunded'], $lprOnlyA, 0, 0], [$lprStates, $lprGot($lprCard), $lprOpen($lprCard), LicenseKeys::undelivered($lprCard) + DigitalDelivery::undelivered($lprCard)],
        'License partial: after the other line is refunded at the provider the waiting plugin is still delivered, the refunded one never');
    LicenseKeys::addKeys($lprPool, 'LPR-KEY-2');
    $lprWork($lprCard);
    assert_equals([$lprOnlyA, 1], [$lprGot($lprCard), LicenseKeys::freeKeys($lprPool)], 'License partial: a key added later is not spent on the refunded line');

    // 3. The same without a waiting job: delivery by hand.
    $lprHand = $lprOrder('hand');
    WorkerJobs::handlePaymentRefund($lprCreditB($lprHand), []);
    $lprQueued = DigitalDelivery::queueManualDelivery(Orders::byId($lprHand), 'lpr-admin');
    $lprWork($lprHand);
    assert_equals(['queued', $lprOnlyA, 'delivered'], [$lprQueued, $lprGot($lprHand), DigitalDelivery::queueManualDelivery(Orders::byId($lprHand), 'lpr-admin')],
        'License partial: a partially refunded order can be delivered by hand, without its refunded line');

    // 4. A bank transfer refunded by hand stays 'paid' until the payout: the credited line gets neither key nor link.
    $lprBank = $lprOrder('bank', false);
    $lprCreditB($lprBank);
    $lprWork($lprBank, [['order_id' => $lprBank]]);
    assert_equals(['paid', $lprOnlyA, 0, 1], [(string)Orders::byId($lprBank)['payment_status'], $lprGot($lprBank), $lprOpen($lprBank), LicenseKeys::freeKeys($lprPool)],
        'License partial: a line credited on an order that stays paid neither blocks the other nor takes a key');

    // 5. Both issued, the mail failed, then B is credited: the retry mails A only.
    $lprRetry = $lprOrder('retry');
    $lprMail->status = 'failed';
    try { $lprWork($lprRetry, [['order_id' => $lprRetry]]); } catch (MailDeliveryFailed $e) { }
    $lprMail->status = 'sent';
    $lprMail->sent = [];
    WorkerJobs::handlePaymentRefund($lprCreditB($lprRetry), []);
    $lprWork($lprRetry, [['order_id' => $lprRetry]]);
    assert_equals($lprOnlyA, $lprGot($lprRetry), 'License partial: a license issued but not mailed before its line was refunded is not mailed');

    // 6. A refund of the whole payment requested: nothing is supplied while it is in flight (an offline license cannot be taken
    //    back). Declined, the order is delivered; paid out, it never is.
    LicenseKeys::addKeys($lprPool, "LPR-KEY-3\nLPR-KEY-4");
    $lprWhole = [];
    foreach (['failed', 'succeeded'] as $lprAnswer) {
        $order = $lprOrder('whole-' . $lprAnswer);
        PaymentService::requestRefundAndQueue($order, 2000, 'order_refund_request_' . $order);
        $lprWork($order, [['order_id' => $order]]);
        $state = [$lprGot($order), $lprOpen($order)];
        $payloads = array_values(array_filter(JobQueue::openJobs('digital_fulfill') ?? [], static fn(array $p): bool => (int)($p['order_id'] ?? 0) === $order));
        $lprStripe->status = $lprAnswer;
        WorkerJobs::handlePaymentRefund(['order_id' => $order, 'payment_id' => (string)Orders::byId($order)['payment_id'], 'amount' => 2000, 'idempotency_key' => 'order_refund_' . $order], []);
        $lprWork($order, $payloads);
        $lprWhole[$lprAnswer] = [...$state, (string)Orders::byId($order)['payment_status'], array_slice($lprGot($order), 0, 4), $lprOpen($order)];
    }
    $lprStripe->status = 'succeeded';
    assert_equals(['failed' => [$lprNothing, 1, 'paid', [1, 1, 1, 1], 0], 'succeeded' => [$lprNothing, 1, 'refunded', [0, 0, 0, 0], 0]], $lprWhole,
        'License partial: while the whole payment is being refunded the order waits; delivered when the refund is declined, not when it is paid out');
} catch (Throwable $e) {
    assert_true(false, 'License partial (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    if ($lprDb->inTransaction()) $lprDb->rollBack();
    $lprAdapters->setValue(null, $lprSavedAdapters);
    StoreContext::activate($lprStore);
    MailService::useAdapter(null);
    LicenseKeys::setConfigForTesting(null);
    DigitalDelivery::setConfigForTesting(null);
    putenv($lprEnv === false ? 'MAIL_ADAPTER' : "MAIL_ADAPTER={$lprEnv}");
    @unlink($lprRoot . '/secrets.json');
    @rmdir($lprRoot);
}
