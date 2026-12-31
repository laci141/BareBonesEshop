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
     * Whether Stripe sells this order ($config: stripe_checkout.managed_payments): switched on, only downloads of an
     * eligible type, billed in an eligible country. eligible_billing_countries names them; empty = every country not in
     * excluded_billing_countries. The gateway and the checkout page both decide by it.
     */
    public static function sells(array $config, array $order): bool
    {
        if (empty($config['enabled']) || ($order['is_all_digital'] ?? null) !== true) return false;
        $country = strtoupper(trim((string)($order['billing_country'] ?? '')));
        if (!preg_match('/^[A-Z]{2}$/', $country)) return false;
        $list = static fn(string $key, callable $case): array => array_values(array_filter(array_map(
            static fn($value): string => $case(trim((string)$value)), is_array($config[$key] ?? null) ? $config[$key] : [])));
        $eligible = $list('eligible_billing_countries', 'strtoupper');
        if ($eligible ? !in_array($country, $eligible, true) : in_array($country, $list('excluded_billing_countries', 'strtoupper'), true)) return false;
        $types = $list('eligible_product_types', 'strtolower');
        foreach ($order['items'] ?? [] as $item) {
            if ($types && !in_array(strtolower((string)($item['product_type'] ?? '')), $types, true)) return false;
        }
        return true;
    }

    /** Whether Stripe would sell the cart lines $items billed in $country (the checkout, before the order exists). */
    public static function sellsCart(array $items, bool $digitalOnly, string $country): bool
    {
        // The updater's theme gate renders the checkout in a copy of the shop without config.php (ThemeUpgradeGate).
        if (!is_file(dirname(__DIR__) . '/config.php')) return false;
        $config = Security::config()['stripe_checkout']['managed_payments'] ?? null;
        return $items !== [] && is_array($config) && self::sells($config, ['is_all_digital' => $digitalOnly, 'billing_country' => $country, 'items' => $items]);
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
     * The e-mails of an order Stripe sells name Stripe as the seller, who also refunds it, and the shop as the support
     * contact. They must not look like a tax document: the shop's tax numbers stay out of them.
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
