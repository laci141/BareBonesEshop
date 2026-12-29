<?php
/** Order detail, under the payment method: who sold the order (ManagedPayments) and which country issued the card (CardCountry). */
function renderOrderPaymentOrigin(array $order): void {
    if (ManagedPayments::isManaged($order)): ?>
            <p data-managed-payments><span class="badge"><?= esc(I18n::t('admin.order.managed_payments')) ?></span><br><span class="muted"><?= esc(I18n::t('admin.order.managed_payments_hint')) ?></span></p>
    <?php endif;
    $country = CardCountry::of($order);
    if ($country === null) return; ?>
            <p class="muted" data-card-country><?= esc(I18n::t('admin.order.card_country')) ?>: <?= esc($country !== '' ? ShippingService::countryName($country) . ' (' . $country . ')' : I18n::t('admin.order.card_country_missing')) ?></p>
    <?php if (CardCountry::needsReview($order)): ?>
            <p style="color:#c62828" data-card-country-review><?= esc(I18n::t('admin.order.card_country_review')) ?></p>
    <?php endif;
}
