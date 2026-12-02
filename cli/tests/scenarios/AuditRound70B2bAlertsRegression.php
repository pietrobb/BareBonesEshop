<?php

// Review round 29 (R70), medium 6: a purchase for a business (company or VAT ID in the billing details) has no consumer
// right of withdrawal, yet its order confirmation offered one with the model form and promised the delivery refund, the
// withdrawal form took the statement, and the admin could not tell a company purchase from a consumer's.
// Medium 7: a parcel Packeta returned, refused or let expire was recorded as a warning incident that was never alerted
// (only checkout and browser errors were), the web installer left the alerts off, and the order list did not show it.
echo "\n--- R70 business purchase without consumer withdrawal; returned parcels alerted and listed ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
if (!function_exists('pageOrder')) {
    if (!function_exists('adminFieldErrors')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
    require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Orders.php';
}
$r70bFailed = static function (string $case, Throwable $e): void {
    assert_true(false, 'R70 ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r70bLocale = I18n::locale();
$r70bCompany = json_encode(['name' => 'R70B Buyer', 'company' => 'R70B s.r.o.', 'ico' => '12345678', 'street' => 'Obchodná 5', 'city' => 'Bratislava', 'zip' => '81106', 'country' => 'SK']);
$r70bOrder = static function (string $number, ?string $billing) use ($pdo): array {
    $pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, shipping_addr, billing_addr, subtotal, total, currency, status, payment_status,
            payment_method, payment_id, store_id, locale, created_at, delivered_at)
        VALUES (?, 'R70B Buyer', ?, '{\"name\":\"R70B Buyer\",\"street\":\"Hlavná 1\",\"city\":\"Bratislava\",\"zip\":\"81101\",\"country\":\"SK\"}', ?, 3000, 3000, 'eur',
            'delivered', 'paid', 'bank_transfer', '', 'default', 'sk', " . Db::now() . ', ' . Db::now() . ')')
        ->execute([$number, strtolower($number) . '@example.test', $billing]);
    return Orders::byId((int)$pdo->lastInsertId()) ?? [];
};

try {
    $r70bBusiness = $r70bOrder('R70B-FIRM', $r70bCompany);
    $r70bConsumer = $r70bOrder('R70B-HOME', null);

    // The withdrawal form refuses the business purchase with its own reason; the consumer's stays open.
    I18n::setLocale('sk');
    assert_equals(['business', false, true], [Withdrawal::refusal($r70bBusiness), Withdrawal::refusal($r70bConsumer) === 'business', I18n::t('withdrawal.business') !== 'withdrawal.business'],
        'R70 medium 6: the withdrawal form refuses a business purchase and says why (was: the statement was taken, the delivery refund promised)');

    // The order confirmation: the consumer's carries the withdrawal function and the model form, the business one neither.
    $r70bMail = static function (array $order, string $locale): string {
        $vars = ConsumerNotice::mailVars($order) + ['order_number' => (string)$order['order_number'], 'customer_name' => 'R70B Buyer', 'order_status' => 'paid', 'order_total' => '30,00 €', 'items' => []];
        return MailService::render('order_confirmation', $locale, $vars)['html'];
    };
    $r70bShown = [];
    foreach (['sk', 'cs', 'en', 'de', 'pl', 'hu', 'es'] as $r70bLang) {
        $r70bFirm = $r70bMail($r70bBusiness, $r70bLang);
        $r70bHome = $r70bMail($r70bConsumer, $r70bLang);
        $r70bShown[$r70bLang] = [str_contains($r70bHome, 'page=withdrawal'), str_contains($r70bFirm, 'page=withdrawal'), $r70bFirm !== $r70bHome];
    }
    assert_equals(array_fill_keys(['sk', 'cs', 'en', 'de', 'pl', 'hu', 'es'], [true, false, true]), $r70bShown,
        'R70 medium 6: the confirmation of a business purchase offers no withdrawal (link, period, model form, delivery refund) in any language; a consumer\'s still does');
    assert_true(str_contains($r70bMail($r70bBusiness, 'sk'), 'nákup pre firmu'), 'R70 medium 6: the business confirmation says why there is no withdrawal');

    // The default confirmation still passes as an override; the withdrawal link only in the business branch does not.
    $r70bDefault = EmailTemplates::fileSource('order_confirmation', 'sk');
    $r70bElse = str_replace("{{else}}\n<p>", "{{/if}}{{#if business_purchase}}\n<p>", (string)$r70bDefault['html']);
    assert_equals([[], true], [EmailTemplates::validate('order_confirmation', (string)$r70bDefault['subject'], (string)$r70bDefault['html'], ''),
            EmailTemplates::validate('order_confirmation', (string)$r70bDefault['subject'], $r70bElse, '') !== []],
        'R70 medium 6: the consumer information in the {{else}} of {{#if business_purchase}} counts as shown; moved to its first branch it is refused');

    // The admin sees the company purchase in the order list and the order.
    I18n::setLocale('en');
    $_GET = ['id' => (string)$r70bBusiness['id']];
    ob_start();
    try { pageOrder(); } finally { $r70bDetail = (string)ob_get_clean(); $_GET = []; }
    $_GET = ['id' => (string)$r70bConsumer['id']];
    ob_start();
    try { pageOrder(); } finally { $r70bHomeDetail = (string)ob_get_clean(); $_GET = []; }
    ob_start();
    try { pageOrders(); } finally { $r70bList = (string)ob_get_clean(); }
    $r70bRow = static function (string $number) use (&$r70bList): string {
        return preg_match('~<tr>\s*<td><input(?:(?!</tr>).)*?' . preg_quote($number, '~') . '.*?</tr>~s', $r70bList, $m) ? $m[0] : '';
    };
    assert_equals([true, false, true, false], [str_contains($r70bDetail, 'data-order-business'), str_contains($r70bHomeDetail, 'data-order-business'),
            str_contains($r70bRow('R70B-FIRM'), 'data-order-list-business'), str_contains($r70bRow('R70B-HOME'), 'data-order-list-business')],
        'R70 medium 6: the order and the order list mark a business purchase (was: nothing told it from a consumer\'s)');

    // Medium 7: the order list shows a parcel returned to the sender.
    $r70bParcel = $r70bOrder('R70B-BACK', null);
    $pdo->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data, carrier_status_code, carrier_returning) VALUES (?, 'default', 'packeta', 'Z7000000010', 'failed', '', 10, 0)")
        ->execute([(int)$r70bParcel['id']]);
    ob_start();
    try { pageOrders(); } finally { $r70bList = (string)ob_get_clean(); }
    assert_equals([true, false], [str_contains($r70bRow('R70B-BACK'), 'data-order-list-parcel="returned"'), str_contains($r70bRow('R70B-HOME'), 'data-order-list-parcel')],
        'R70 medium 7: the order list shows the parcel returned to the sender (was: only the order detail and the dashboard)');
    $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE awb = 'Z7000000010'");
} catch (Throwable $e) {
    if (ob_get_level() > 0) @ob_end_clean();
    $r70bFailed('business purchase', $e);
} finally {
    I18n::setLocale($r70bLocale);
    $_GET = [];
}

// Medium 7: a parcel Packeta returned, refused or let expire is alerted to the merchant (alerts on).
$r70bMonitor = new ReflectionProperty(IncidentMonitor::class, 'config');
$r70bJobs = new ReflectionProperty(JobQueue::class, 'jobsDir');
[$r70bOldMonitor, $r70bOldJobs] = [$r70bMonitor->getValue(), $r70bJobs->getValue()];
try {
    $r70bRoot = test_fixture_path('r70b-alerts');
    @mkdir($r70bRoot . '/jobs', 0700, true);
    $r70bMonitor->setValue(null, ['incident_alerts' => ['enabled' => true, 'window_seconds' => 900, 'cooldown_seconds' => 900]]);
    JobQueue::setDir($r70bRoot . '/jobs');
    $r70bStatus = [];
    foreach (['returned', 'rejected', 'expired', 'returning'] as $r70bFlag) {
        IncidentMonitor::report('shipping.packeta_parcel_' . $r70bFlag, 'shipping', 'warning', ['order_id' => 7001, 'awb' => 'Z7000000011', 'status_code' => 10]);
        $r70bStatus[$r70bFlag] = (string)$pdo->query("SELECT notification_status FROM operational_alert_state WHERE code = 'shipping.packeta_parcel_{$r70bFlag}'")->fetchColumn();
    }
    IncidentMonitor::report('r70b.some_warning', 'shipping', 'warning');
    $r70bStatus['other warning'] = (string)$pdo->query("SELECT notification_status FROM operational_alert_state WHERE code = 'r70b.some_warning'")->fetchColumn();
    assert_equals(['returned' => 'queued', 'rejected' => 'queued', 'expired' => 'queued', 'returning' => 'queued', 'other warning' => 'idle'], $r70bStatus,
        'R70 medium 7: a parcel coming back, returned, refused or not collected is alerted at once (was: recorded, never alerted); other warnings still are not');
} catch (Throwable $e) {
    $r70bFailed('parcel alerts', $e);
} finally {
    $r70bMonitor->setValue(null, $r70bOldMonitor);
    $r70bJobs->setValue(null, $r70bOldJobs);
}
