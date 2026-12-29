<?php
declare(strict_types=1);
/**
 * The country that issued the card an order was paid with, kept in orders.payment_method_snapshot.card_country as evidence
 * of where the buyer is; '' = Stripe names none (not a card). Only for a store that sells digital exports without VAT on
 * the billing country alone (digital_export_zero_vat). It changes neither the price nor the tax: the admin order page
 * points out an EU card on an order billed outside the EU.
 */
final class CardCountry
{
    public const JOB = 'card_country';

    /** After a Stripe payment: asked by the worker, so an unavailable Stripe API never delays the payment itself. */
    public static function queue(int $orderId, string $paymentIntent): void
    {
        if (!str_starts_with($paymentIntent, 'pi_') || empty(StoreContext::current()->config()['digital_export_zero_vat'])) return;
        JobQueue::push(self::JOB, ['order_id' => $orderId, 'payment_intent' => $paymentIntent], 7);
    }

    public static function handleJob(array $payload): void
    {
        $orderId = (int)($payload['order_id'] ?? 0);
        $gateway = Adapters::payment('stripe');
        if (!$gateway instanceof StripePayment || !Orders::byId($orderId)) return;
        $country = $gateway->cardCountry((string)($payload['payment_intent'] ?? ''));
        $db = Db::get();
        $db->beginTransaction();
        try {
            Orders::lockWithin($orderId);
            $order = Orders::byId($orderId);
            $snapshot = json_decode((string)($order['payment_method_snapshot'] ?? ''), true);
            $snapshot = ['card_country' => $country] + (is_array($snapshot) ? $snapshot : []);
            $db->prepare('UPDATE orders SET payment_method_snapshot = ? WHERE id = ? AND store_id = ?')
                ->execute([json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $orderId, StoreContext::current()->id()]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /** The recorded country, '' when Stripe named none, null when it was not asked (yet). */
    public static function of(array $order): ?string
    {
        $snapshot = json_decode((string)($order['payment_method_snapshot'] ?? ''), true);
        return is_array($snapshot) && isset($snapshot['card_country']) ? (string)$snapshot['card_country'] : null;
    }

    /** An EU card on an order billed outside the EU: the merchant checks where the buyer really is. */
    public static function needsReview(array $order): bool
    {
        $card = (string)self::of($order);
        $billing = (string)(OrderAddress::billing($order)['country'] ?? '');
        return $card !== '' && $billing !== '' && VatService::isEuCountry(VatService::vatTerritory($card))
            && !VatService::isEuCountry(VatService::vatTerritory($billing));
    }
}
