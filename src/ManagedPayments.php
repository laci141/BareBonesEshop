<?php
declare(strict_types=1);
/**
 * Orders Stripe sells for the shop (Managed Payments, config stripe_checkout.managed_payments): Stripe is the merchant of
 * record, taxes the sale in the buyer's country and sends the tax document. The shop therefore never invoices such an
 * order and does not count it toward the OSS threshold. The mode is kept in orders.payment_method_snapshot.checkout_mode.
 */
final class ManagedPayments
{
    public const MODE = 'managed_payments';

    public static function isManaged(array $order): bool
    {
        $snapshot = json_decode((string)($order['payment_method_snapshot'] ?? ''), true);
        return is_array($snapshot) && ($snapshot['checkout_mode'] ?? '') === self::MODE;
    }

    /**
     * What a gateway decides the mode by, added to the payment order of PaymentService::initiate(): the billing country,
     * whether everything ordered is a download, and each line's product type and price after discounts.
     */
    public static function context(array $payment, array $order): array
    {
        $payment['billing_country'] = strtoupper(trim((string)(OrderAddress::billing($order)['country'] ?? '')));
        $items = array_values($payment['items'] ?? []);
        $snapshot = json_decode((string)($order['financial_snapshot'] ?? ''), true);
        $lines = array_values(array_filter(is_array($snapshot) ? (array)($snapshot['components'] ?? []) : [],
            static fn($component): bool => is_array($component) && ($component['type'] ?? '') === 'product'));
        $type = Db::get()->prepare('SELECT product_type FROM products WHERE id = ?');
        $digital = $items !== [];
        foreach ($items as $position => $item) {
            $digital = $digital && (int)($item['digital'] ?? 0) === 1;
            $type->execute([(int)($item['product_id'] ?? 0)]);
            $items[$position]['product_type'] = (string)$type->fetchColumn();
            $type->closeCursor();
            if (count($lines) === count($items)) $items[$position]['charged_total'] = (int)($lines[$position]['gross'] ?? 0);
        }
        return ['items' => $items, 'is_all_digital' => $digital] + $payment;
    }

    /**
     * The confirmation of an order Stripe sells names Stripe as the seller and the shop as the support contact. It must not
     * look like a tax document: the shop's tax numbers stay out of it.
     */
    public static function mailVars(array $order): array
    {
        return self::isManaged($order) ? ['sold_by_stripe' => '1', 'seller_dic_sep' => '', 'seller_dic' => '', 'seller_ic_dph_sep' => '', 'seller_ic_dph' => ''] : [];
    }

    /** Keep the mode the order's payment session was opened in; '' (a gateway without modes) changes nothing. */
    public static function record(array $order, string $mode): void
    {
        $snapshot = json_decode((string)($order['payment_method_snapshot'] ?? ''), true);
        if ($mode === '' || !is_array($snapshot) || ($snapshot['checkout_mode'] ?? '') === $mode) return;
        $snapshot['checkout_mode'] = $mode;
        $db = Db::get();
        $db->prepare('UPDATE orders SET payment_method_snapshot = ? WHERE id = ? AND store_id = ?')
            ->execute([json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), (int)$order['id'], StoreContext::current()->id()]);
        OssThreshold::recordOrder($db, (int)$order['id']);
    }
}
