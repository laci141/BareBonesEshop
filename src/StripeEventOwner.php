<?php
/**
 * Whether a verified Stripe event belongs to another application of the same Stripe account. Every webhook endpoint of
 * an account receives the events of all its applications, and two shops number their orders alike: order 40 paid in one
 * shop would settle order 40 of the other at the same amount.
 *
 * A Checkout Session this shop opened is known by its id (checkout_sessions), whatever its metadata: payments started
 * before the marker was configured stay the shop's. Any other session is told by metadata[app], the shop's own marker
 * (config stripe_checkout.metadata_app). Without a marker on either side the event is processed as before.
 */
final class StripeEventOwner {
    /** @param array<string, mixed> $object the event's data.object */
    public static function foreign(string $eventType, array $object, string $marker): bool {
        if (str_starts_with($eventType, 'checkout.session.')) return self::foreignSession($object, $marker);
        if (!str_starts_with($eventType, 'charge.') && !str_starts_with($eventType, 'refund.')) return false;

        $paymentIntent = (string)($object['payment_intent'] ?? '');
        if ($paymentIntent === '' || self::ordered($paymentIntent)) return false;
        $app = self::app($object);
        if ($app !== '') return $app !== $marker;
        if ($marker === '') return false;
        // Refunds and disputes do not inherit the payment's metadata: Stripe is asked which session took the payment.
        try {
            $gateway = Adapters::payment('stripe');
            $session = $gateway instanceof StripePayment ? $gateway->sessionOfPayment($paymentIntent) : null;
        } catch (\RuntimeException $e) {
            Logger::exception('payment.stripe_owner_unknown', $e, ['payment_intent' => $paymentIntent]);
            return false; // unknown: retried like any event whose order is not found
        }
        if ($session === null) return false;
        // The shop takes payments through Checkout only: a payment without a session is not its own.
        return $session === [] || self::foreignSession($session, $marker);
    }

    /** @param array<string, mixed> $session */
    private static function foreignSession(array $session, string $marker): bool {
        $sessionId = (string)($session['id'] ?? '');
        if ($sessionId !== '' && CheckoutSession::resolveOrderId($sessionId, 'stripe') !== null) return false;
        return self::app($session) !== $marker;
    }

    /** @param array<string, mixed> $object */
    private static function app(array $object): string {
        $app = $object['metadata']['app'] ?? '';
        return is_string($app) ? trim($app) : '';
    }

    private static function ordered(string $paymentIntent): bool {
        $stmt = Db::get()->prepare('SELECT 1 FROM orders WHERE payment_id = ? LIMIT 1');
        $stmt->execute([$paymentIntent]);
        return $stmt->fetchColumn() !== false;
    }
}
