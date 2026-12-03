<?php

// R72 (review round 31, low 16): storefront lows — theme styles for variants and the review form, the profile language by
// name, field-level checkout refusals with aria-invalid, the invoice purchase over the credit limit explained, the welcome
// subject's grammatical case, the unit price in the order e-mail, the erase word of the customer's language, translated
// installer health details, and no empty home headings (with a checklist item) on a shop without products.
echo "\n--- R72 storefront lows: theme, profile language, checkout fields, credit limit, e-mails, erase word, fresh shop ---\n";

$r72sRoot = dirname(TEST_CLI_DIR);
$pdo = Db::get();
$r72sLocale = I18n::locale();
$r72sFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R72 low 16 {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};

// 1. The default theme styles the variant picker and the review form its product page uses.
$r72sCss = (string)file_get_contents($r72sRoot . '/themes/default/assets/storefront.css');
$r72sProduct = (string)file_get_contents($r72sRoot . '/themes/default/blocks/storefront/product-page.html');
foreach (['product-variants', 'review-form'] as $r72sClass) {
    assert_equals([true, true], [str_contains($r72sProduct, 'class="' . $r72sClass), str_contains($r72sCss, '.' . $r72sClass . '{') || str_contains($r72sCss, '.' . $r72sClass . ' ')],
        "R72 low 16: the default theme styles .{$r72sClass} used by the product page (was: unstyled)");
}

// 2. The profile offers the languages by their own name.
try {
    I18n::setLocale('sk');
    $r72sModel = AccountViewModel::build('profile', ['id' => 1, 'email' => 'r72s@example.test', 'name' => 'R72S', 'phone' => '', 'locale' => 'sk'], ['sk', 'en'], [], null, null);
    $r72sHtml = Template::render('storefront/account-page', $r72sModel);
    assert_equals([true, true, false], [str_contains($r72sHtml, '>' . I18n::localeName('sk') . '</option>'), str_contains($r72sHtml, '>' . I18n::localeName('en') . '</option>'), str_contains($r72sHtml, '>sk</option>')],
        'R72 low 16: the profile language select names the languages (was: "sk", "en")');
} catch (Throwable $e) {
    $r72sFail('profile language', $e);
}

// 3. Checkout refusals name the wrong field; the HTML checkout marks it aria-invalid and focuses it.
try {
    I18n::setLocale('en');
    $r72sRefusal = static fn(array $input): array => array_intersect_key(CheckoutService::execute($input + ['name' => 'Jana', 'email' => 'jana@example.test', 'country' => 'SK']), ['error_code' => 1, 'field' => 1]);
    assert_equals([
        ['error_code' => 'checkout.error.email_invalid', 'field' => 'email'],
        ['error_code' => 'checkout.error.email_required', 'field' => 'email'],
        ['error_code' => 'checkout.error.name_required', 'field' => 'name'],
        ['error_code' => 'checkout.error.phone_invalid', 'field' => 'phone'],
    ], [$r72sRefusal(['email' => 'jana@']), $r72sRefusal(['email' => '']), $r72sRefusal(['name' => '']), $r72sRefusal(['phone' => 'abc'])],
        'R72 low 16: "jana@" is an incomplete e-mail, a missing name or e-mail is named, a phone "abc" is refused (was: "Name and e-mail are required" and "abc" accepted)');
    http_response_code(200);
    assert_equals([true, true, false, false], [CheckoutService::phoneLooksValid('+421 900 123 456'), CheckoutService::phoneLooksValid('(02) 123-4567'), CheckoutService::phoneLooksValid('abc'), CheckoutService::phoneLooksValid('12')],
        'R72 low 16: a phone is digits with the usual separators');
    assert_equals([['email' => true], ['street' => true], ['zip' => true], []],
        [CheckoutService::invalidFields(['error_code' => 'checkout.error.email_invalid', 'field' => 'email']), CheckoutService::invalidFields(['error_code' => 'checkout.error.address_required']),
            CheckoutService::invalidFields(['error_code' => 'checkout.error.zip_invalid', 'field' => 'zip']), CheckoutService::invalidFields(['error_code' => 'checkout.error.invalid_country'])],
        'R72 low 16: a refusal points at its field, also when only its code names it');
    $r72sCheckout = Template::render('storefront/checkout', ['checkout_error' => 'Enter a complete e-mail address.', 'invalid' => ['email' => true]]);
    preg_match_all('~<input id="checkout-(name|email|phone)"[^>]*>~', $r72sCheckout, $r72sInputs);
    $r72sMarked = [];
    foreach ($r72sInputs[1] as $r72sI => $r72sField) $r72sMarked[$r72sField] = str_contains($r72sInputs[0][$r72sI], 'aria-invalid="true"') && str_contains($r72sInputs[0][$r72sI], 'autofocus');
    assert_equals(['name' => false, 'email' => true, 'phone' => false], $r72sMarked,
        'R72 low 16: the refused checkout field is aria-invalid, described by the error and focused (was: no field marked)');
} catch (Throwable $e) {
    $r72sFail('checkout fields', $e);
} finally {
    http_response_code(200);
}

// 4. A company buyer whose order exceeds the credit left is told why purchase on invoice is not offered.
$r72sInvoiceMethod = $pdo->query("SELECT active FROM payment_methods WHERE store_id = 'default' AND code = 'invoice'")->fetchColumn();
try {
    $pdo->exec("UPDATE payment_methods SET active = 1, min_amount = 0, max_amount = NULL, fixed_fee = 0 WHERE store_id = 'default' AND code = 'invoice'");
    $pdo->exec("INSERT INTO payment_method_countries (store_id, method_code, country) SELECT 'default', 'invoice', 'SK' WHERE NOT EXISTS (SELECT 1 FROM payment_method_countries WHERE store_id = 'default' AND method_code = 'invoice' AND country = 'SK')");
    $pdo->exec("INSERT INTO companies (store_id, code, legal_name, approval_status, credit_limit, payment_terms_days, invoice_purchase, active)
        VALUES ('default', 'r72s-co', 'R72S s.r.o.', 'approved', 10000, 14, 1, 1)");
    $r72sCompany = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO customers (store_id, email, password_hash, name, company_id, status) VALUES ('default', 'r72s-member@example.test', '!test!', 'R72S Member', ?, 'active')")->execute([$r72sCompany]);
    $r72sMember = (int)$pdo->lastInsertId();
    $r72sPrice = static fn(int $cents): string => I18n::price($cents, 'eur');
    $r72sOffered = static fn(int $amount): bool => in_array('invoice', array_column(PaymentService::availableMethods('SK', 'eur', $amount, '', $r72sMember), 'service_type'), true);
    $r72sNotice = static fn(int $amount): string => CheckoutService::invoiceOverLimitNotice(
        PaymentService::availableMethods('SK', 'eur', $amount, 'r72s-ship', $r72sMember), $r72sMember, 'SK', 'eur', 'r72s-ship', $amount, $r72sPrice);
    assert_equals([true, '', false, I18n::format('checkout.invoice_over_limit', ['credit' => $r72sPrice(10000)]), ''],
        [$r72sOffered(9000), $r72sNotice(9000), $r72sOffered(12000), $r72sNotice(12000), CheckoutService::invoiceOverLimitNotice([], null, 'SK', 'eur', 'r72s-ship', 12000, $r72sPrice)],
        'R72 low 16: over the credit left the checkout says why invoice is not offered and how much is left (was: the method silently missing); a guest is told nothing');
} catch (Throwable $e) {
    $r72sFail('credit limit', $e);
} finally {
    $pdo->prepare("UPDATE payment_methods SET active = ? WHERE store_id = 'default' AND code = 'invoice'")->execute([(int)$r72sInvoiceMethod]);
    $pdo->exec("DELETE FROM customers WHERE email = 'r72s-member@example.test'");
    $pdo->exec("DELETE FROM companies WHERE code = 'r72s-co'");
}

// 5. E-mails: the welcome subject keeps the shop name in the nominative; the order confirmation shows the unit price.
foreach (['sk' => 'Vitajte v Slovenský obchod', 'cs' => 'Vítejte v Slovenský obchod', 'pl' => 'Witamy w Slovenský obchod'] as $r72sLang => $r72sWrong) {
    $r72sSubject = trim(MailService::renderString((string)file_get_contents($r72sRoot . "/templates/emails/{$r72sLang}/account_welcome.subject.txt"), ['shop_name' => 'Slovenský obchod'], false));
    assert_true($r72sSubject !== $r72sWrong && str_contains($r72sSubject, 'Slovenský obchod'),
        "R72 low 16: the {$r72sLang} welcome subject does not decline the shop name ({$r72sSubject}; was: \"{$r72sWrong}\")");
}
try {
    foreach (['en', 'sk', 'cs', 'de', 'es', 'hu', 'pl'] as $r72sLang) {
        $r72sMail = MailService::render('order_confirmation', $r72sLang, ['shop_name' => 'R72S', 'order_number' => 'R72S-1', 'order_status' => 'pending', 'order_total' => '39,80 €',
            'items' => [['name' => 'Tričko', 'sku' => 'TS-1', 'quantity' => 2, 'unit_price' => '19,90 €', 'total' => '39,80 €']], 'totals' => []]);
        assert_true(str_contains($r72sMail['html'], '19,90 €') && str_contains($r72sMail['html'], '39,80 €'),
            "R72 low 16: the {$r72sLang} order confirmation shows the unit price next to the line total (was: the line total under \"Price\")");
    }
} catch (Throwable $e) {
    $r72sFail('order e-mail', $e);
}

// 6. The account erasure is confirmed with the word of the customer's language.
I18n::setLocale('sk');
assert_equals([true, true, false], [AccountViewModel::eraseConfirmed(I18n::t('account.gdpr_erase_word')), AccountViewModel::eraseConfirmed(' vymazať '), AccountViewModel::eraseConfirmed('DELETE')],
    'R72 low 16: a Slovak customer confirms the erasure with "' . I18n::t('account.gdpr_erase_word') . '" (was: the English DELETE)');
$r72sPrivacy = Template::render('storefront/account-page', ['account' => ['is_privacy' => true], 't' => I18n::all()]);
assert_equals([true, false], [str_contains($r72sPrivacy, 'placeholder="' . I18n::t('account.gdpr_erase_word') . '"'), str_contains($r72sPrivacy, 'pattern="DELETE"')],
    'R72 low 16: the erase form asks for that word and does not require DELETE');

// 7. Installer health details (backup, Packeta) and the dashboard checklist in the admin's language.
$r72sBackup = ScheduledMaintenance::backupCheck([], test_fixture_path('r72s-no-backup'));
$r72sDetail = SetupChecklist::detail(['name' => 'operations.backup'] + (isset($r72sBackup[3]) ? ['detail' => $r72sBackup[3]] : []));
assert_true($r72sBackup[0] === 'fail' && $r72sDetail !== null && $r72sDetail !== $r72sBackup[1],
    'R72 low 16: the backup finding has a Slovak detail (' . ($r72sDetail ?? 'none') . '; was: the English doctor text only)');
$r72sEn = require $r72sRoot . '/lang/en.php';
foreach (array_keys(array_filter($r72sEn, static fn($v, $k): bool => str_starts_with((string)$k, 'admin.doctor_detail.'), ARRAY_FILTER_USE_BOTH)) as $r72sKey) {
    foreach (['sk', 'cs', 'de', 'es', 'hu', 'pl'] as $r72sLang) {
        $r72sText = (string)((require $r72sRoot . "/lang/{$r72sLang}.php")[$r72sKey] ?? '');
        assert_true($r72sText !== '' && $r72sText !== $r72sEn[$r72sKey], "R72 low 16: {$r72sKey} is translated in {$r72sLang}");
    }
}
$r72sInstaller = (string)file_get_contents($r72sRoot . '/src/WebInstaller.php');
assert_true(str_contains($r72sInstaller, 'SetupChecklist::detail($check)'), 'R72 low 16: the installer health check shows the translated detail');

// 8. A shop without products: no empty "Categories" / "Latest products" headings, and the checklist says to add products.
try {
    $r72sEmpty = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r72sEmpty->exec("CREATE TABLE products (id INTEGER PRIMARY KEY, status TEXT)");
    $r72sCheck = Setup::catalogProductsCheck($r72sEmpty);
    assert_equals(['warn', 'catalog.products', 'products', true], [$r72sCheck['status'], $r72sCheck['name'], SetupChecklist::fixPage('catalog.products'), SetupChecklist::detail($r72sCheck) !== null],
        'R72 low 16: a catalog without an active product is a checklist item linking to Products (was: not mentioned)');
    assert_equals('pass', Setup::catalogProductsCheck($pdo)['status'], 'R72 low 16: a catalog with products passes');
    $r72sSections = [
        trim(Template::render('storefront/section-category-list', ['id' => 'c', 'data' => ['items' => []], 't' => I18n::all()])),
        trim(Template::render('storefront/section-product-list', ['id' => 'p', 'data' => ['items' => []], 't' => I18n::all()])),
        str_contains(Template::render('storefront/home', ['categories' => [], 'categories_label' => 'R72S-CATEGORIES', 'latest_html' => '']), 'R72S-CATEGORIES'),
    ];
    assert_equals(['', '', false], $r72sSections, 'R72 low 16: an empty category or product section renders no heading (was: "Categories", "Latest products" over nothing)');
} catch (Throwable $e) {
    $r72sFail('fresh shop', $e);
}
I18n::setLocale($r72sLocale);
