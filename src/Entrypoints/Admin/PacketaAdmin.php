<?php
/**
 * Packeta in the admin (docs/PACKETA.md): the settings card on Admin → Shipping (API key and password, sender, label
 * format, default weight, checkout widget, tracking; stored by PacketaSettings, the password encrypted and never shown
 * again; values from the server environment win and are shown read-only) and "Validate with Packeta" on a planned
 * parcel of an order (packetAttributesValid: the packet data is checked, nothing is created).
 * The settings apply to every store, so saving them needs shipping.manage in every store (as Standard/Express prices).
 */

/** The posted form after a refused save: shown again instead of the saved values (never the password). */
$GLOBALS['adminPacketaDraft'] = null;

function packetaSettingsEditable(): bool {
    return AdminStoreScope::canEveryStore('shipping.manage', Bootstrap::stores(), $_SESSION);
}

/** Admin → Shipping → Packeta. */
function renderPacketaSettings(): void {
    $saved = PacketaSettings::raw();
    $values = $GLOBALS['adminPacketaDraft'] ?? $saved;
    $locked = PacketaSettings::environmentOverrides();
    $editable = packetaSettingsEditable();
    $status = PacketaSettings::configured() ? 'configured' : (PacketaSettings::apiKey() !== '' ? 'key_only' : 'not_configured');
    $field = static function (string $name, string $type, array $attributes = []) use ($values, $locked): string {
        $id = 'packeta-' . str_replace('_', '-', $name);
        $value = $type === 'password' ? '' : (string)($values[$name] ?? '');
        $html = '<div class="form-row"><label for="' . $id . '">' . esc(I18n::t('admin.packeta.' . $name)) . '</label>'
            . '<input id="' . $id . '" name="' . $name . '" type="' . $type . '" value="' . esc($value) . '" autocomplete="off"';
        foreach ($attributes as $attribute => $attributeValue) $html .= ' ' . $attribute . '="' . esc((string)$attributeValue) . '"';
        $html .= isset($locked[$name]) ? ' disabled>' : '>';
        if (isset($locked[$name])) {
            $note = I18n::format('admin.packeta.env_locked', ['name' => $locked[$name]]);
            $html .= '<p class="muted" data-packeta-env="' . esc($locked[$name]) . '">' . esc($note) . '</p>';
        }
        return $html . '</div>';
    };
    $weight = (int)($values['default_weight_g'] ?? PacketaSettings::DEFAULT_WEIGHT_G);
    $format = (string)($values['label_format'] ?? PacketaSettings::DEFAULT_LABEL_FORMAT);
    ?>
    <div class="card" id="packeta" data-packeta-status="<?= esc($status) ?>">
        <h3><?= esc(I18n::t('admin.packeta.heading')) ?></h3>
        <p class="muted"><?= esc(I18n::t('admin.packeta.intro')) ?></p>
        <p><strong><?= esc(I18n::t('admin.packeta.status.' . $status)) ?></strong></p>
        <?php if (PacketaSettings::passwordUnreadable()): ?><p class="flash flash-err" role="alert" data-packeta-password-unreadable><?= esc(I18n::t('admin.packeta.password_unreadable')) ?></p><?php endif; ?>
        <?php if (!$editable): ?><p class="flash flash-warn" data-packeta-every-store><?= esc(I18n::t('admin.packeta.every_store')) ?></p><?php endif; ?>
        <form method="post" action="admin.php?p=shipping&amp;action=packeta_save" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
            <fieldset style="border:0;padding:0"<?= $editable ? '' : ' disabled' ?>>
            <?= $field('api_key', 'text', ['maxlength' => 64, 'spellcheck' => 'false']) ?>
            <?= $field('api_password', 'password', ['maxlength' => 64, 'autocomplete' => 'new-password']) ?>
            <?php if ((string)($saved['api_password'] ?? '') !== '' && !isset($locked['api_password'])): ?>
            <p class="muted" data-packeta-password-saved><?= esc(I18n::t('admin.packeta.password_saved')) ?></p>
            <label><input type="checkbox" name="clear_password" value="1"> <?= esc(I18n::t('admin.packeta.clear_password')) ?></label>
            <?php endif; ?>
            <?= $field('sender', 'text', ['maxlength' => 64]) ?>
            <p class="muted"><?= esc(I18n::t('admin.packeta.sender_hint')) ?></p>
            <div class="form-row"><label for="packeta-label-format"><?= esc(I18n::t('admin.packeta.label_format')) ?></label>
                <select id="packeta-label-format" name="label_format"><?php foreach (PacketaApi::LABEL_FORMATS as $option): ?>
                    <option value="<?= esc($option) ?>"<?= $format === $option ? ' selected' : '' ?>><?= esc($option) ?></option>
                <?php endforeach; ?></select></div>
            <div class="form-row"><label for="packeta-default-weight-kg"><?= esc(I18n::t('admin.packeta.default_weight_kg')) ?></label>
                <input id="packeta-default-weight-kg" name="default_weight_kg" inputmode="decimal" value="<?= esc(rtrim(rtrim(number_format($weight / 1000, 3, '.', ''), '0'), '.')) ?>" style="width:6rem"></div>
            <label><input type="checkbox" name="widget" value="1"<?= !empty($values['widget']) ? ' checked' : '' ?>> <?= esc(I18n::t('admin.packeta.widget')) ?></label>
            <label><input type="checkbox" name="tracking" value="1"<?= !empty($values['tracking']) ? ' checked' : '' ?>> <?= esc(I18n::t('admin.packeta.tracking')) ?></label>
            <label><input type="checkbox" name="cod_zbox" value="1"<?= !empty($values['cod_zbox']) ? ' checked' : '' ?>> <?= esc(I18n::t('admin.packeta.cod_zbox')) ?></label>
            <?php renderPacketaHomeCarriers($values); ?>
            <?= integrationsPasswordField(I18n::t('admin.packeta.password_needed')) ?>
            <p><button class="btn btn-primary" type="submit"><?= esc(I18n::t('admin.btn.save')) ?></button></p>
            </fieldset>
        </form>
    </div>
    <?php
}

/**
 * Home delivery (method "packeta_home"): the Packeta carrier per destination country. A choice among the stored carrier
 * list (refreshed with the pick-up points, Admin → Integrations), else the carrier id as text; "none" = no home delivery
 * to that country.
 */
function renderPacketaHomeCarriers(array $values): void {
    $saved = is_array($values['home_carriers'] ?? null) ? $values['home_carriers'] : [];
    $chosen = $saved + PacketaSettings::HOME_CARRIER_DEFAULTS;
    ksort($chosen);
    try {
        $adapter = Adapters::provider('shipping', 'packeta');
        $list = $adapter instanceof PacketaShipping ? $adapter->homeCarrierList() : [];
    } catch (Throwable $e) {
        Logger::exception('packeta.home_carrier_list_failed', $e);
        $list = []; // the card falls back to a carrier id per country
    }
    $byCountry = [];
    foreach ($list as $carrier) $byCountry[$carrier['country']][$carrier['id']] = $carrier['name'];
    ?>
    <fieldset data-packeta-home-carriers style="border:0;padding:0;margin-top:1rem">
        <legend><strong><?= esc(I18n::t('admin.packeta.home_heading')) ?></strong></legend>
        <p class="muted"><?= esc(I18n::t($list === [] ? 'admin.packeta.home_hint_no_list' : 'admin.packeta.home_hint')) ?></p>
        <?php foreach ($chosen as $country => $id): $country = (string)$country; $id = (string)$id; $fieldId = 'packeta-home-' . strtolower($country); ?>
        <div class="form-row"><label for="<?= esc($fieldId) ?>"><?= esc(ShippingService::countryName($country)) ?> (<?= esc($country) ?>)</label>
            <?php if (isset($byCountry[$country]) || ($list !== [] && $id === '')): $options = $byCountry[$country] ?? []; ?>
            <select id="<?= esc($fieldId) ?>" name="home_carriers[<?= esc($country) ?>]">
                <option value=""<?= $id === '' ? ' selected' : '' ?>><?= esc(I18n::t('admin.packeta.home_none')) ?></option>
                <?php if ($id !== '' && !isset($options[$id])): ?><option value="<?= esc($id) ?>" selected><?= esc($id) ?></option><?php endif; ?>
                <?php foreach ($options as $optionId => $name): ?>
                <option value="<?= esc((string)$optionId) ?>"<?= (string)$optionId === $id ? ' selected' : '' ?>><?= esc($name . ' (' . $optionId . ')') ?></option>
                <?php endforeach; ?>
            </select>
            <?php else: ?>
            <input id="<?= esc($fieldId) ?>" name="home_carriers[<?= esc($country) ?>]" value="<?= esc($id) ?>" inputmode="numeric" maxlength="9" style="width:8rem">
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </fieldset>
    <?php
}

/**
 * Saves the posted settings for an admin who manages shipping in every store. Fields the environment sets are not
 * posted (disabled): the saved value stays. Never echoes or logs the password.
 * @return array{ok: bool, message: string}
 */
function packetaSettingsSave(array $post): array {
    if (!packetaSettingsEditable()) return ['ok' => false, 'message' => I18n::t('admin.packeta.every_store')];
    $locked = PacketaSettings::environmentOverrides();
    $saved = PacketaSettings::raw();
    foreach (array_keys($locked) as $name) $post[$name] = $name === 'api_password' ? '' : ($saved[$name] ?? '');
    [$values, $errors] = PacketaSettings::validate($post);
    $errors = array_diff_key($errors, $locked);
    // R71 (review round 30, medium 8): the API key and password and the sender (whose account parcels and COD go to) as on
    // Integrations — mail.manage in every store and the current password. Was: shipping.manage sufficed.
    $account = (string)$values['api_key'] !== (string)($saved['api_key'] ?? '') || (string)$values['sender'] !== (string)($saved['sender'] ?? '')
        || (string)$values['api_password'] !== '' || !empty($values['clear_password']);
    if ($errors === [] && $account && !integrationsEveryStore()) return ['ok' => false, 'message' => I18n::t('admin.integrations.every_store')];
    if ($errors === [] && $account && !integrationsReauthenticated()) {
        $GLOBALS['adminPacketaDraft'] = array_diff_key($values, ['api_password' => 1]);
        return ['ok' => false, 'message' => (string)($_SESSION['flash']['msg'] ?? I18n::t('admin.users.current_password_invalid'))];
    }
    if ($errors === []) {
        $error = PacketaSettings::save($values, null, 'admin:' . Security::adminUser());
        if ($error === null) return ['ok' => true, 'message' => I18n::t('admin.packeta.saved')];
        $errors = ['save' => $error];
    }
    $GLOBALS['adminPacketaDraft'] = array_diff_key($values, ['api_password' => 1]);
    return ['ok' => false, 'message' => implode(' ', array_map(static fn(string $code): string => I18n::t('admin.packeta.error.' . $code), array_values(array_unique($errors))))];
}

function handlePacketaSettingsSave(): void {
    Security::adminRequire('shipping.manage');
    $result = packetaSettingsSave($_POST);
    setFlash($result['ok'] ? 'ok' : 'err', $result['message']);
    if (!$result['ok'] && $GLOBALS['adminPacketaDraft'] !== null) return; // the page renders the refused values again
    header('Location: admin.php?p=shipping#packeta');
    exit;
}

/** "Validate with Packeta" next to the label form of a planned parcel of a Packeta order (Packet API connected). */
function renderPacketaValidateForm(array $order, array $shipment): void {
    if (!PacketaSettings::configured() || !in_array(ShippingService::orderCarrier($order), ['packeta', 'packeta_home'], true)) return; ?>
    <form method="post" action="admin.php?p=order&amp;id=<?= (int)$order['id'] ?>&amp;action=packeta_validate" style="margin-top:.25rem" data-packeta-validate>
        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
        <input type="hidden" name="shipment_id" value="<?= (int)$shipment['id'] ?>">
        <button class="btn btn-sm" type="submit" title="<?= esc(I18n::t('admin.packeta.validate_hint')) ?>"><?= esc(I18n::t('admin.packeta.validate')) ?></button>
    </form>
    <?php
}

/**
 * Dry run of the parcel's Packeta label (nothing is created at Packeta).
 * @return array{ok: bool, message: string}
 */
function packetaValidateResult(int $orderId, ?int $shipmentId): array {
    if (!PacketaSettings::configured()) return ['ok' => false, 'message' => I18n::t('admin.packeta.not_configured')];
    try {
        // The order's own Packeta service: pick-up point, or home delivery (packeta_home).
        $stmt = Db::get()->prepare('SELECT shipping_rate_snapshot FROM orders WHERE id = ? AND store_id = ?');
        $stmt->execute([$orderId, StoreContext::current()->id()]);
        $carrier = ShippingService::orderCarrier(['shipping_rate_snapshot' => (string)$stmt->fetchColumn()]) === 'packeta_home' ? 'packeta_home' : 'packeta';
        ShippingService::validateLabel($orderId, $carrier, $shipmentId);
        return ['ok' => true, 'message' => I18n::t('admin.packeta.validate_ok')];
    } catch (PacketaApiException $e) {
        Logger::info('packeta.validate_refused', ['order_id' => $orderId, 'fault' => $e->fault]);
        return ['ok' => false, 'message' => I18n::format('admin.packeta.refused', ['error' => $e->getMessage()])];
    } catch (Throwable $e) {
        Logger::warning('packeta.validate_failed', ['order_id' => $orderId, 'exception_type' => get_class($e)]);
        return ['ok' => false, 'message' => I18n::format('admin.packeta.refused', ['error' => Str::clip($e->getMessage())])];
    }
}

function handleOrderPacketaValidate(): void {
    Security::adminRequire('orders.ship');
    $orderId = Security::int($_GET['id'] ?? 0);
    $shipmentId = Security::int($_POST['shipment_id'] ?? 0);
    $result = packetaValidateResult($orderId, $shipmentId > 0 ? $shipmentId : null);
    setFlash($result['ok'] ? 'ok' : 'err', $result['message']);
    header("Location: admin.php?p=order&id={$orderId}#shipments");
    exit;
}
