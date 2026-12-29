<?php

// Two shops on one Stripe account (goal #779): each endpoint receives the events of both, and both number their orders
// from 1. A payment of order N in the other shop must not touch order N here, while the shop's own payments, those started
// before the marker was set included, still settle. Real signed HTTP webhooks, SQLite and MySQL; Stripe's API stubbed.
echo "\n--- Stripe account shared by several shops: foreign events are ignored, own ones settle ---\n";
$ssaRoot = test_fixture_path('stripe-shared');
mkdir($ssaRoot . '/src/Http', 0700, true);
$ssaSecret = 'whsec_ssa_01234567890123456';
// The marker is in a file of its own: the running server's opcache may keep a rewritten config.php for seconds.
file_put_contents($ssaRoot . '/config.php', '<?php return ' . var_export(['stripe_webhook_secret' => $ssaSecret, 'stripe_secret_key' => 'rk_test_ssa'], true)
    . " + ['stripe_checkout' => ['metadata_app' => (string)file_get_contents(__DIR__ . '/marker')]];");
$ssaConfigure = static function(string $marker) use ($ssaRoot): void {
    file_put_contents($ssaRoot . '/marker', $marker);
};
copy(dirname(TEST_CLI_DIR) . '/src/Http/ApiHandlers.php', $ssaRoot . '/src/Http/ApiHandlers.php');
$ssaStores = ['default_store' => 'default', 'stores' => [
    'default' => ['name' => 'SSA', 'default_locale' => 'en', 'languages' => ['en'], 'currency' => 'eur', 'url_prefix' => '', 'domains' => [], 'permissions' => ['*'], 'channels' => ['storefront', 'api'], 'catalog_scope' => 'default', 'provider_scope' => 'default'],
]];
$ssaCommon = <<<'PHP'
<?php
$fx = json_decode(file_get_contents(__DIR__ . '/fixture.json'), true, 512, JSON_THROW_ON_ERROR);
require $fx['root'] . '/src/autoload.php';
require $fx['root'] . '/adapters/PaymentAdapter.php';
$db = $fx['driver'] === 'mysql'
    ? new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASS') ?: '', [PDO::ATTR_EMULATE_PREPARES => false])
    : new PDO('sqlite:' . $fx['target']);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
PHP;
file_put_contents($ssaRoot . '/setup.php', $ssaCommon . <<<'PHP'

if ($fx['driver'] === 'mysql') {
    if (($argv[1] ?? '') === 'teardown') { $db->exec("DROP DATABASE IF EXISTS `{$fx['target']}`"); exit(0); }
    $db->exec("CREATE DATABASE `{$fx['target']}`");
    $db->exec("USE `{$fx['target']}`");
}
Db::init($db, $fx['driver']);
(new Migrator($db, $fx['root'] . '/migrations', __DIR__ . '/migrate.lock'))->apply();
PHP);
file_put_contents($ssaRoot . '/router.php', $ssaCommon . <<<'PHP'

if ($fx['driver'] === 'mysql') $db->exec("USE `{$fx['target']}`");
require __DIR__ . '/src/Http/ApiHandlers.php';
$cfg = require __DIR__ . '/config.php';
Db::init($db, $fx['driver']);
JobQueue::setDir(__DIR__ . '/jobs');
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $fx['stores']);
StoreContext::activate(StoreContext::resolve($fx['stores'], $_SERVER['REQUEST_URI'], '', null, 'api'));
header('Content-Type: application/json');
class SsaStripe extends StripePayment {
    protected function apiCall(string $method, string $endpoint, array $params = [], array $extraHeaders = []): array {
        $payment = (string)($params['payment_intent'] ?? '');
        if ($method !== 'GET' || $endpoint !== '/v1/checkout/sessions' || $payment === 'pi_ssa_down') throw new RuntimeException('Stripe API: unreachable', 503);
        return ['data' => match ($payment) {
            'pi_ssa_other_shop' => [['id' => 'cs_ssa_other_shop', 'metadata' => ['app' => 'other-shop', 'order_id' => '1']]],
            'pi_ssa_unmarked' => [['id' => 'cs_ssa_unmarked', 'metadata' => []]],
            'pi_ssa_own_early' => [['id' => 'cs_ssa_own_early', 'metadata' => ['app' => 'my-shop']]],
            'pi_ssa_own_bound' => [['id' => 'cs_ssa_bound', 'metadata' => []]],
            default => [],
        }];
    }
}
(new ReflectionProperty(Adapters::class, 'instances'))->setValue(null, ['payment' => new SsaStripe($cfg)]);
echo json_encode(apiWebhookStripe(), JSON_THROW_ON_ERROR);
PHP);

// What the shop sends to Stripe.
$ssaSent = static function(string $marker): array {
    $gateway = new class(['stripe_secret_key' => 'sk_test_ssa', 'stripe_checkout' => ['metadata_app' => $marker]]) extends StripePayment {
        /** @var array<string, mixed> */
        public array $params = [];
        protected function apiCall(string $method, string $endpoint, array $params = [], array $extraHeaders = []): array {
            $this->params = $params;
            return ['id' => 'cs_ssa', 'url' => 'https://checkout.stripe.com/c/ssa'];
        }
    };
    $gateway->createSession(['order_id' => 7, 'order_number' => 'SSA-7', 'total' => 1000, 'currency' => 'eur', 'items' => [['name' => 'A', 'unit_price' => 1000, 'quantity' => 1]]]);
    return [$gateway->params['metadata'], $gateway->params['payment_intent_data'] ?? null];
};
$ssaPlain = ['order_id' => '7', 'financial_snapshot_id' => ''];
assert_equals([$ssaPlain, null], $ssaSent(''), 'Stripe shared account: without a marker the session is created as before');
assert_equals([$ssaPlain + ['app' => 'my-shop'], ['metadata' => $ssaPlain + ['app' => 'my-shop']]], $ssaSent(' my-shop '),
    'Stripe shared account: the marker is on the session and on its PaymentIntent');

$ssaDrivers = ['sqlite' => $ssaRoot . '/webhooks.sqlite'];
if (getenv('TEST_MYSQL_DSN')) $ssaDrivers['mysql'] = 'bbe_ssa_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '_test';
else print "  [SKIP] Stripe shared account native MySQL (set TEST_MYSQL_DSN)\n";
$ssaPhp = static function(array $args): array {
    $process = proc_open(array_merge([PHP_BINARY], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $out];
};
try {
    foreach ($ssaDrivers as $ssaDriver => $ssaTarget) {
        $ssaTag = "Stripe shared account {$ssaDriver}";
        file_put_contents($ssaRoot . '/fixture.json', json_encode(['driver' => $ssaDriver, 'target' => $ssaTarget, 'root' => dirname(TEST_CLI_DIR), 'stores' => $ssaStores], JSON_THROW_ON_ERROR));
        $ssaConfigure('my-shop');
        assert_equals([0, ''], $ssaPhp([$ssaRoot . '/setup.php']), "{$ssaTag}: fresh schema migrated");
        $ssaDb = $ssaDriver === 'mysql'
            ? new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASS') ?: '', [PDO::ATTR_EMULATE_PREPARES => false])
            : new PDO('sqlite:' . $ssaTarget);
        $ssaDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $ssaDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if ($ssaDriver === 'mysql') $ssaDb->exec("USE `{$ssaTarget}`");
        $ssaOrder = static function(string $number, string $paymentStatus = 'pending', string $paymentId = '') use ($ssaDb): int {
            $ssaDb->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, payment_id, subtotal, total, currency, store_id)
                VALUES (?, ?, ?, 'SSA', 'ssa@example.test', 'card', ?, 1000, 1000, 'eur', 'default')")->execute(['SSA-' . $number, $paymentStatus === 'pending' ? 'pending' : 'paid', $paymentStatus, $paymentId]);
            return (int)$ssaDb->lastInsertId();
        };
        $ssaState = static function(int $orderId) use ($ssaDb): string {
            $stmt = $ssaDb->prepare('SELECT payment_status FROM orders WHERE id = ?');
            $stmt->execute([$orderId]);
            return (string)$stmt->fetchColumn();
        };
        $ssaNoise = static fn(): array => [(int)$ssaDb->query('SELECT COUNT(*) FROM payment_webhook_inbox')->fetchColumn(), (int)$ssaDb->query('SELECT COUNT(*) FROM operational_incidents')->fetchColumn()];

        $ssaSocket = stream_socket_server('tcp://127.0.0.1:0');
        $ssaAddress = stream_socket_get_name($ssaSocket, false);
        fclose($ssaSocket);
        $ssaServer = test_spawn_server([PHP_BINARY, '-S', $ssaAddress, $ssaRoot . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $ssaRoot . '/server.log', 'a'], 2 => ['file', $ssaRoot . '/server.log', 'a']], $ssaPipes);
        fclose($ssaPipes[0]);
        try {
            $ssaReady = false;
            for ($ssaI = 0; $ssaI < 50 && !$ssaReady; $ssaI++) {
                $ssaProbe = @stream_socket_client('tcp://' . $ssaAddress, $ssaErrno, $ssaError, 0.1);
                if ($ssaProbe) { fclose($ssaProbe); $ssaReady = true; } else usleep(100000);
            }
            assert_true($ssaReady, "{$ssaTag}: isolated HTTP fixture starts");
            $ssaEvent = 0;
            $ssaStripe = static function(string $type, array $object) use ($ssaAddress, $ssaSecret, &$ssaEvent): array {
                $raw = json_encode(['id' => 'evt_ssa_' . ++$ssaEvent, 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
                $time = time();
                $stream = fopen('http://' . $ssaAddress . '/?action=webhook_stripe', 'r', false, stream_context_create(['http' => [
                    'method' => 'POST', 'content' => $raw, 'ignore_errors' => true, 'timeout' => 20,
                    'header' => "Content-Type: application/json\r\nStripe-Signature: t={$time},v1=" . hash_hmac('sha256', $time . '.' . $raw, $ssaSecret) . "\r\n",
                ]]));
                $body = stream_get_contents($stream);
                preg_match('/\s(\d{3})\s/', stream_get_meta_data($stream)['wrapper_data'][0], $status);
                fclose($stream);
                return [(int)$status[1], json_decode($body, true) ?? $body];
            };
            $ssaSession = static fn(string $id, int $orderId, ?string $app, int $amount = 1000): array => ['id' => 'cs_ssa_' . $id, 'payment_status' => 'paid', 'amount_total' => $amount, 'currency' => 'eur',
                'payment_intent' => 'pi_ssa_' . $id, 'metadata' => ['order_id' => (string)$orderId] + ($app === null ? [] : ['app' => $app])];
            $ssaIgnored = [200, ['status' => 'ignored']];
            $ssaOk = [200, ['status' => 'ok']];

            // The other shop's order of the same number, amount and currency.
            $ssaSame = $ssaOrder('SAME');
            assert_equals([$ssaIgnored, 'pending'], [$ssaStripe('checkout.session.completed', $ssaSession('foreign', $ssaSame, 'other-shop')), $ssaState($ssaSame)],
                "{$ssaTag}: a payment of the other shop's order of the same number and amount does not pay this one");
            assert_equals([$ssaIgnored, 'pending'], [$ssaStripe('checkout.session.completed', $ssaSession('nomark', $ssaSame, null)), $ssaState($ssaSame)],
                "{$ssaTag}: nor does one of an application that marks nothing");
            assert_equals([$ssaIgnored, 'pending'], [$ssaStripe('checkout.session.async_payment_failed', $ssaSession('foreign_failed', $ssaSame, 'other-shop')), $ssaState($ssaSame)],
                "{$ssaTag}: a failed payment of the other shop does not fail it");
            foreach (['charge.refunded' => ['id' => 'ch_ssa', 'amount_refunded' => 1000], 'refund.updated' => ['id' => 're_ssa', 'amount' => 1000, 'status' => 'succeeded'],
                'charge.dispute.created' => ['id' => 'dp_ssa', 'amount' => 1000]] as $ssaType => $ssaObject) {
                assert_equals($ssaIgnored, $ssaStripe($ssaType, $ssaObject + ['payment_intent' => 'pi_ssa_other_shop']), "{$ssaTag}: {$ssaType} of the other shop's payment is ignored");
                assert_equals($ssaIgnored, $ssaStripe($ssaType, $ssaObject + ['payment_intent' => 'pi_ssa_unmarked']), "{$ssaTag}: {$ssaType} of an unmarked application's session is ignored");
                assert_equals($ssaIgnored, $ssaStripe($ssaType, $ssaObject + ['payment_intent' => 'pi_ssa_direct']), "{$ssaTag}: {$ssaType} of a payment made without Checkout is ignored");
            }
            assert_equals([0, 0], $ssaNoise(), "{$ssaTag}: foreign events are neither parked nor reported as incidents");

            // The shop's own payments.
            assert_equals([$ssaOk, 'paid'], [$ssaStripe('checkout.session.completed', $ssaSession('own', $ssaSame, 'my-shop')), $ssaState($ssaSame)], "{$ssaTag}: the shop's own marked payment pays the order");
            $ssaOld = $ssaOrder('OLD');
            $ssaDb->prepare("INSERT INTO checkout_sessions (order_id, provider, session_id, status) VALUES (?, 'stripe', 'cs_ssa_old', 'pending')")->execute([$ssaOld]);
            assert_equals([$ssaOk, 'paid'], [$ssaStripe('checkout.session.completed', $ssaSession('old', $ssaOld, null)), $ssaState($ssaOld)],
                "{$ssaTag}: a payment started before the marker was set is recognised by its session");
            assert_equals([$ssaOk, 'disputed'], [$ssaStripe('charge.dispute.created', ['id' => 'dp_ssa_old', 'payment_intent' => 'pi_ssa_old', 'amount' => 1000]), $ssaState($ssaOld)],
                "{$ssaTag}: a dispute of a known payment is booked");
            $ssaRefund = $ssaOrder('REFUND', 'paid', 'pi_ssa_refund');
            assert_equals([$ssaOk, 'refunded'], [$ssaStripe('refund.updated', ['id' => 're_ssa_own', 'payment_intent' => 'pi_ssa_refund', 'amount' => 1000, 'status' => 'succeeded']), $ssaState($ssaRefund)],
                "{$ssaTag}: a refund of a known payment is booked");
            assert_equals([0, 0], [$ssaNoise()[0], 0], "{$ssaTag}: own events are not parked");

            // Own or unknown, but not bookable yet: retried, never dropped.
            $ssaDb->prepare("INSERT INTO checkout_sessions (order_id, provider, session_id, status) VALUES (?, 'stripe', 'cs_ssa_bound', 'pending')")->execute([$ssaOrder('BOUND')]);
            foreach (['pi_ssa_own_early' => 'a marked payment', 'pi_ssa_own_bound' => 'a payment of an own unmarked session', 'pi_ssa_down' => 'a payment Stripe cannot be asked about'] as $ssaPayment => $ssaWhat) {
                assert_equals(503, $ssaStripe('charge.dispute.created', ['id' => 'dp_' . $ssaPayment, 'payment_intent' => $ssaPayment, 'amount' => 1000])[0], "{$ssaTag}: a dispute of {$ssaWhat} not on an order yet is retried");
            }
            assert_equals(3, $ssaNoise()[0], "{$ssaTag}: the retried events are kept in the inbox");

            // A shop without a marker keeps settling its own unmarked payments and refuses those another shop marked.
            $ssaConfigure('');
            $ssaBare = $ssaOrder('BARE');
            assert_equals([$ssaIgnored, 'pending'], [$ssaStripe('checkout.session.completed', $ssaSession('bare_foreign', $ssaBare, 'other-shop')), $ssaState($ssaBare)],
                "{$ssaTag}: without a marker, a payment another shop marked is ignored");
            assert_equals([$ssaOk, 'pending'], [$ssaStripe('checkout.session.async_payment_failed', $ssaSession('bare_amount', $ssaBare, null, 2500)), $ssaState($ssaBare)],
                "{$ssaTag}: a failed payment of another amount does not fail the order");
            assert_equals([$ssaOk, 'failed'], [$ssaStripe('checkout.session.async_payment_failed', $ssaSession('bare_failed', $ssaBare, null)), $ssaState($ssaBare)],
                "{$ssaTag}: the order's own failed payment still does");
            $ssaBarePaid = $ssaOrder('BAREPAID');
            assert_equals([$ssaOk, 'paid'], [$ssaStripe('checkout.session.completed', $ssaSession('bare_paid', $ssaBarePaid, null)), $ssaState($ssaBarePaid)],
                "{$ssaTag}: without a marker anywhere the order is paid as before");
        } finally {
            proc_terminate($ssaServer);
            proc_close($ssaServer);
            $ssaDb = null;
            unset($ssaOrder, $ssaState, $ssaNoise);
        }
    }
} finally {
    if (isset($ssaDrivers['mysql'])) {
        file_put_contents($ssaRoot . '/fixture.json', json_encode(['driver' => 'mysql', 'target' => $ssaDrivers['mysql'], 'root' => dirname(TEST_CLI_DIR), 'stores' => $ssaStores], JSON_THROW_ON_ERROR));
        $ssaPhp([$ssaRoot . '/setup.php', 'teardown']);
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ssaRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $ssaFile) {
        $ssaFile->isDir() ? rmdir($ssaFile->getPathname()) : unlink($ssaFile->getPathname());
    }
    rmdir($ssaRoot);
}
