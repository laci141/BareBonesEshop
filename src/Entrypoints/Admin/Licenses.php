<?php
/** Admin → Digital files: how the license keys of a SKU are made, and the stock of ready-made keys (LicenseKeys). */

function renderLicenseSources(): void {
    $sources = CatalogScope::licenseSources();
    $profiles = LicenseKeys::profileNames();
    ?>
    <div class="card" id="licenses">
        <h3><?= esc(I18n::t('admin.license.title')) ?></h3>
        <p class="muted"><?= esc(I18n::t('admin.license.hint')) ?></p>
        <form method="post" action="admin.php?p=digital_assets&action=license_save">
            <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
            <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(190px,1fr))">
                <div class="form-row"><label for="license-sku"><?= esc(I18n::t('admin.th.sku')) ?></label><input id="license-sku" name="sku" required maxlength="191"></div>
                <div class="form-row"><label for="license-source-key"><?= esc(I18n::t('admin.license.source_key')) ?></label><input id="license-source-key" name="source_key" value="default" required maxlength="80"></div>
                <div class="form-row"><label for="license-label"><?= esc(I18n::t('admin.th.name')) ?></label><input id="license-label" name="label" required maxlength="191"></div>
                <div class="form-row"><label for="license-issuer"><?= esc(I18n::t('admin.license.issuer')) ?></label><select id="license-issuer" name="issuer">
                    <?php foreach (LicenseKeys::ISSUERS as $issuer): ?><option value="<?= esc($issuer) ?>"><?= esc(I18n::t('admin.license.issuer.' . $issuer)) ?></option><?php endforeach; ?>
                </select></div>
                <div class="form-row"><label for="license-profile"><?= esc(I18n::t('admin.license.profile')) ?></label><select id="license-profile" name="profile">
                    <option value="">—</option>
                    <?php foreach ($profiles as $profile): ?><option value="<?= esc($profile) ?>"><?= esc($profile) ?></option><?php endforeach; ?>
                </select></div>
            </div>
            <?php if (!$profiles): ?><p class="muted"><?= esc(I18n::t('admin.license.no_profiles')) ?></p><?php endif; ?>
            <label><input type="checkbox" name="active" value="1" checked> <?= esc(I18n::t('admin.common.active')) ?></label>
            <button class="btn btn-primary" type="submit"><?= esc(I18n::t('admin.btn.save')) ?></button>
        </form>
    </div>
    <?php if ($sources) renderLicenseSourceList($sources);
}

function renderLicenseSourceList(array $sources): void {
    ?>
    <div class="card table-scroll">
        <table>
            <tr><th><?= esc(I18n::t('admin.th.sku')) ?></th><th><?= esc(I18n::t('admin.license.source_key')) ?></th><th><?= esc(I18n::t('admin.th.name')) ?></th><th><?= esc(I18n::t('admin.license.issuer')) ?></th><th><?= esc(I18n::t('admin.license.issued')) ?></th><th><?= esc(I18n::t('admin.th.status')) ?></th><th></th></tr>
            <?php foreach ($sources as $source): $id = (int)$source['id']; $pool = $source['issuer'] === LicenseKeys::ISSUER_POOL; $free = $pool ? LicenseKeys::freeKeys($id) : 0; ?>
            <tr>
                <td><?= esc($source['sku']) ?></td><td><?= esc($source['source_key']) ?></td><td><?= esc($source['label']) ?></td>
                <td><?= esc(I18n::t('admin.license.issuer.' . $source['issuer'])) ?><br>
                    <?php if ($pool): ?><span class="<?= $free > 0 ? 'muted' : 'badge badge-revoked' ?>"><?= esc(I18n::format('admin.license.free', ['count' => $free])) ?></span>
                    <?php elseif (LicenseKeys::profileReady((string)$source['profile'])): ?><span class="muted"><?= esc($source['profile']) ?></span>
                    <?php else: ?><span class="badge badge-revoked"><?= esc(I18n::format('admin.license.not_ready', ['profile' => $source['profile']])) ?></span><?php endif; ?></td>
                <td><?= (int)$source['license_count'] ?></td>
                <td><span class="badge badge-<?= (int)$source['active'] ? 'active' : 'draft' ?>"><?= esc(I18n::t((int)$source['active'] ? 'admin.common.enabled' : 'admin.common.disabled')) ?></span></td>
                <td>
                    <form method="post" action="admin.php?p=digital_assets&action=license_toggle">
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="source_id" value="<?= $id ?>">
                        <input type="hidden" name="active" value="<?= (int)$source['active'] ? 0 : 1 ?>">
                        <button class="btn btn-sm" type="submit"><?= esc(I18n::t((int)$source['active'] ? 'admin.common.deactivate' : 'admin.common.activate')) ?></button>
                    </form>
                    <?php if ($pool): ?>
                    <form method="post" action="admin.php?p=digital_assets&action=license_keys">
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="source_id" value="<?= $id ?>">
                        <label for="license-keys-<?= $id ?>"><?= esc(I18n::t('admin.license.keys_hint')) ?></label>
                        <textarea id="license-keys-<?= $id ?>" name="keys" rows="3" required></textarea>
                        <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.license.keys_add')) ?></button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>
    <?php
}

/** The order's licenses on its detail; the text itself opens on demand. */
function renderOrderLicenses(array $order): void {
    $licenses = LicenseKeys::forOrder((int)$order['id']);
    if (!$licenses) return;
    ?>
    <div class="card">
        <h3><?= esc(I18n::t('admin.license.title')) ?></h3>
        <table>
            <tr><th><?= esc(I18n::t('admin.th.sku')) ?></th><th><?= esc(I18n::t('admin.th.name')) ?></th><th><?= esc(I18n::t('admin.license.number')) ?></th><th><?= esc(I18n::t('admin.th.status')) ?></th><th><?= esc(I18n::t('admin.order.delivered')) ?></th><th></th></tr>
            <?php foreach ($licenses as $license): ?>
            <tr>
                <td><?= esc($license['sku']) ?></td><td><?= esc($license['label']) ?></td><td><?= esc((string)($license['license_no'] ?? '—')) ?></td>
                <td><span class="badge badge-<?= esc($license['status']) ?>"><?= esc(adminCodeLabel('admin.entitlement.status.', (string)$license['status'])) ?></span></td>
                <td><?= esc(I18n::dateTime((string)($license['delivered_at'] ?? '')) ?: '—') ?></td>
                <td><details><summary><?= esc(I18n::t('admin.license.show')) ?></summary><pre><?= esc($license['license_text']) ?></pre></details></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <p class="muted"><?= esc(I18n::t('admin.license.offline_note')) ?></p>
    </div>
    <?php
}

function handleLicenseSourceSave(): void {
    Security::adminRequire('products.edit');
    $source = ['sku' => trim(Security::str($_POST['sku'] ?? '')), 'source_key' => trim(Security::str($_POST['source_key'] ?? '')), 'label' => trim(Security::str($_POST['label'] ?? '')),
        'issuer' => Security::str($_POST['issuer'] ?? ''), 'profile' => Security::str($_POST['profile'] ?? ''), 'active' => !empty($_POST['active']) ? 1 : 0];
    if ($source['issuer'] === LicenseKeys::ISSUER_POOL) $source['profile'] = '';
    if (!preg_match('/^[A-Za-z0-9._-]{1,191}$/', $source['sku']) || !preg_match('/^[A-Za-z0-9._-]{1,80}$/', $source['source_key'])
        || $source['label'] === '' || mb_strlen($source['label']) > 191 || !in_array($source['issuer'], LicenseKeys::ISSUERS, true)
        || ($source['issuer'] === LicenseKeys::ISSUER_SIGNED && !in_array($source['profile'], LicenseKeys::profileNames(), true))
        || !CatalogScope::ownsSku($source['sku'])) {
        licenseRedirect('err', I18n::t('admin.license.invalid'));
    }
    LicenseKeys::saveSource($source);
    AuditLog::log('license_source', 0, null, $source, 'Admin license source save');
    licenseRedirect('ok', I18n::t('admin.license.saved'));
}

function handleLicenseSourceToggle(): void {
    Security::adminRequire('products.edit');
    $source = licensePostedSource();
    $active = !empty($_POST['active']) ? 1 : 0;
    LicenseKeys::saveSource(['active' => $active] + $source);
    AuditLog::log('license_source', (int)$source['id'], ['active' => (int)$source['active']], ['active' => $active], 'Admin license source toggle');
    licenseRedirect('ok', I18n::t('admin.license.saved'));
}

function handleLicenseKeysAdd(): void {
    Security::adminRequire('products.edit');
    $source = licensePostedSource();
    if ($source['issuer'] !== LicenseKeys::ISSUER_POOL) licenseRedirect('err', I18n::t('admin.license.invalid'));
    $result = LicenseKeys::addKeys((int)$source['id'], Security::str($_POST['keys'] ?? ''));
    AuditLog::log('license_source', (int)$source['id'], null, $result, 'Admin license keys added');
    licenseRedirect($result['added'] > 0 ? 'ok' : 'err', I18n::format('admin.license.keys_added', $result));
}

/** The posted source when it is one of the active catalog's; otherwise back with an error. */
function licensePostedSource(): array {
    $id = Security::int($_POST['source_id'] ?? 0);
    foreach (CatalogScope::licenseSources() as $source) {
        if ((int)$source['id'] === $id) return $source;
    }
    licenseRedirect('err', I18n::t('admin.common.record_missing'));
}

function licenseRedirect(string $type, string $message): never {
    setFlash($type, $message);
    header('Location: admin.php?p=digital_assets#licenses');
    exit;
}
