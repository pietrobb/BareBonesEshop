<?php

// Review round 28 (R69, mail medium 1): the R68 templates rma_approved and refund_account use {{else}}, which the mail
// renderer did not know — the approval of an ordinary return lost its number, the order and the return address, a
// refused parcel's approval showed both texts, refund_account showed both or neither. The order confirmation's nested
// {{#if bank_account}} printed an empty "Account number" row. The R68 check only matched the template file with a
// regex; these cases render every template in every locale.
echo "\n--- R69 mail: {{else}} and nested {{#if}} rendered, every template and locale ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
$r69mDir = dirname(TEST_CLI_DIR) . '/templates/emails';
$r69mLocales = array_map('basename', glob($r69mDir . '/*', GLOB_ONLYDIR) ?: []);
sort($r69mLocales);

// The engine itself: else, nesting, else inside nesting, and an {{else}} outside any block prints nothing.
$r69mEngine = [];
foreach ([[true, true], [true, false], [false, true], [false, false]] as [$r69mA, $r69mB]) {
    $r69mVars = ['a' => $r69mA, 'b' => $r69mB, 'v' => 'V'];
    $r69mEngine[] = MailService::renderString('{{#if a}}A{{else}}!A{{/if}}|{{#if a}}x{{#if b}}y{{else}}n{{/if}}z{{else}}-{{#if b}}B{{/if}}-{{/if}}|{{v}}{{else}}', $r69mVars);
}
assert_equals(['A|xyz|V', 'A|xnz|V', '!A|-B-|V', '!A|--|V'], $r69mEngine,
    'R69 mail: {{#if}}…{{else}}…{{/if}} renders one branch, nested blocks pair with their own {{/if}}, a stray {{else}} prints nothing');

// Every template, every locale, every part: no template syntax is left and no branch text leaks.
$r69mLeft = [];
$r69mBase = EmailTemplates::SAMPLE + ['seller_address' => 'Hlavná 1, 811 01 Bratislava'];
foreach ($r69mLocales as $r69mLocale) {
    foreach (EmailTemplates::templates() as $r69mTemplate) {
        foreach ([$r69mBase, array_map(static fn($v) => is_bool($v) ? !$v : $v, $r69mBase)] as $r69mVars) {
            $r69mOut = MailService::render($r69mTemplate, $r69mLocale, $r69mVars);
            foreach ($r69mOut as $r69mPart => $r69mBody) {
                if (preg_match('/\{\{|\}\}|<strong>\s*<\/strong>|<td>\s*<\/td>/', $r69mBody)) $r69mLeft[] = "{$r69mLocale}/{$r69mTemplate}.{$r69mPart}";
            }
        }
    }
}
assert_equals([], array_values(array_unique($r69mLeft)), 'R69 mail: no rendered template part keeps {{ }} or an empty value cell');

// The branches of each {{#if X}}…{{else}}…{{/if}} in the files: X true prints the first text only, X false the second only.
$r69mBranches = [];
$r69mPlain = static fn(string $s): string => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)preg_replace('/\{\{[^}]*\}\}/', "\x01", $s)), ENT_QUOTES, 'UTF-8')));
foreach (glob($r69mDir . '/*/*.html') ?: [] as $r69mFile) {
    $r69mSource = (string)file_get_contents($r69mFile);
    if (!preg_match_all('/\{\{#if (\w+)\}\}((?:(?!\{\{#if ).)*?)\{\{else\}\}((?:(?!\{\{#if ).)*?)\{\{\/if\}\}/s', $r69mSource, $r69mMatches, PREG_SET_ORDER)) continue;
    $r69mLocale = basename(dirname($r69mFile));
    $r69mTemplate = basename($r69mFile, '.html');
    foreach ($r69mMatches as [, $r69mVar, $r69mThen, $r69mElse]) {
        // The first 25 characters where the two branches differ (both may open with the same sentence).
        [$r69mThenPlain, $r69mElsePlain] = [$r69mPlain($r69mThen), $r69mPlain($r69mElse)];
        for ($r69mAt = 0; mb_substr($r69mThenPlain, $r69mAt, 1) === mb_substr($r69mElsePlain, $r69mAt, 1) && $r69mAt < mb_strlen($r69mThenPlain); $r69mAt++);
        // Up to the next placeholder (its rendered value is not in the source).
        $r69mThenText = trim(explode("\x01", mb_substr($r69mThenPlain, $r69mAt, 25))[0]);
        $r69mElseText = trim(explode("\x01", mb_substr($r69mElsePlain, $r69mAt, 25))[0]);
        if ($r69mThenText === '' || $r69mElseText === '') {
            $r69mBranches[] = "{$r69mLocale}/{$r69mTemplate} {$r69mVar}: branches without own text";
            continue;
        }
        foreach ([true, false] as $r69mValue) {
            $r69mHtml = $r69mPlain(MailService::render($r69mTemplate, $r69mLocale, [$r69mVar => $r69mValue] + $r69mBase)['html']);
            $r69mWant = $r69mValue ? [true, false] : [false, true];
            $r69mGot = [str_contains($r69mHtml, $r69mThenText), str_contains($r69mHtml, $r69mElseText)];
            if ($r69mGot !== $r69mWant) $r69mBranches[] = "{$r69mLocale}/{$r69mTemplate} {$r69mVar}=" . var_export($r69mValue, true);
        }
    }
}
assert_equals([], $r69mBranches, 'R69 mail: each {{else}} block prints exactly the branch its condition picks');

// The cases the review named: an ordinary approval carries the return, the order and the return address; a refused
// parcel's approval no address; refund_account with an IBAN shows it masked, without one asks for it.
$r69mNamed = [];
foreach ($r69mLocales as $r69mLocale) {
    $r69mApproved = MailService::render('rma_approved', $r69mLocale, ['goods_back' => false] + $r69mBase)['html'];
    $r69mBack = MailService::render('rma_approved', $r69mLocale, ['goods_back' => true] + $r69mBase)['html'];
    $r69mWith = MailService::render('refund_account', $r69mLocale, ['has_iban' => true] + $r69mBase)['html'];
    $r69mWithout = MailService::render('refund_account', $r69mLocale, ['has_iban' => false] + $r69mBase)['html'];
    $r69mNamed[$r69mLocale] = [
        str_contains($r69mApproved, 'RMA-123-A1B2C3') && str_contains($r69mApproved, 'SK-2026-000123') && str_contains($r69mApproved, 'Hlavná 1'),
        str_contains($r69mBack, 'RMA-123-A1B2C3') && !str_contains($r69mBack, 'Hlavná 1'),
        str_contains($r69mWith, 'SK31 **** 7541'), !str_contains($r69mWithout, 'SK31 **** 7541') && str_contains($r69mWithout, 'refund-account'),
    ];
}
assert_equals(array_fill_keys($r69mLocales, [true, true, true, true]), $r69mNamed,
    'R69 mail: rma_approved has the return, order and address (none for a refused parcel), refund_account one IBAN text');

// The SK bank-transfer confirmation without a domestic account number has no empty "Číslo účtu" row; with one it has it.
$r69mNoAccount = MailService::render('order_confirmation', 'sk', ['bank_account' => ''] + $r69mBase)['html'];
$r69mAccount = MailService::render('order_confirmation', 'sk', ['bank_account' => '1987426375/1200'] + $r69mBase)['html'];
assert_equals([false, true, true, true],
    [str_contains($r69mNoAccount, 'Číslo účtu'), str_contains($r69mAccount, 'Číslo účtu'), str_contains($r69mAccount, '1987426375/1200'), str_contains($r69mNoAccount, 'Variabilný symbol')],
    'R69 mail: the order confirmation prints the account-number row only with an account number, the rest of the transfer block stays');

// The admin editor: a default with {{else}} is accepted as an override as it is, {{else}} outside a block is refused,
// and "else" is no variable name.
$r69mSource = EmailTemplates::fileSource('rma_approved', 'sk');
$r69mOk = EmailTemplates::validate('rma_approved', (string)$r69mSource['subject'], (string)$r69mSource['html'], (string)$r69mSource['text']);
$r69mStray = EmailTemplates::validate('rma_approved', (string)$r69mSource['subject'], (string)$r69mSource['html'] . '<p>{{else}}</p>', (string)$r69mSource['text']);
assert_equals([[], true, false], [$r69mOk, $r69mStray !== [], in_array('else', EmailTemplates::allowedVariables('rma_approved'), true)],
    'R69 mail: the editor accepts a default with {{else}}, refuses a stray {{else}} and does not list "else" as a variable');
