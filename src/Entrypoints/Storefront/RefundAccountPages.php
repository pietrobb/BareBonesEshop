<?php
/**
 * R68 (review round 27, M7b + L6): ?page=refund-account&t=TOKEN — the link e-mailed to the order's address when a return of
 * an order paid back by hand opened without an IBAN, or with one typed on the public withdrawal form. The customer gives
 * the IBAN, or confirms the one on file (shown masked) by typing it again in full (R69); only then is it paid to
 * (ManualRefundPayout::ibanUsable()). A GET
 * changes nothing (mail scanners open links); the token is used up by the POST.
 */
function renderRefundAccount(): string {
    $t = static fn(string $key, array $vars = []): string => I18n::format($key, $vars);
    $token = mb_substr(Security::str($_POST['t'] ?? $_GET['t'] ?? ''), 0, 64);
    $view = ['error' => '', 'done' => '', 'show_form' => false, 'has_iban' => false, 'iban_masked' => '', 'rma_number' => '', 'order_number' => '', 'token' => $token, 'iban_value' => ''];
    $rma = ManualRefundPayout::returnByIbanToken($token);
    // R71 (review round 30, medium 3): or the link of a withdrawal statement whose goods were not delivered (no return yet).
    if ($rma === null && ($statement = ManualRefundPayout::statementByIbanToken($token)) !== null) {
        $rma = ['refund_iban' => BankTransferInstructions::validIban((string)($statement['refund_iban'] ?? '')) ? (string)$statement['refund_iban'] : '',
            'rma_number' => '', 'order_number' => (string)$statement['order_number']];
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!Security::csrfValidate()) {
            http_response_code(403);
            $view['error'] = $t('withdrawal.expired');
        } elseif (!Security::rateLimit('refund_account', 20, 600)) {
            http_response_code(429);
            $view['error'] = $t('withdrawal.throttled');
        } else {
            $typed = mb_substr(Security::str($_POST['refund_iban'] ?? ''), 0, 64);
            // R70 (review round 29, medium 3): a domestic account is shown as its IBAN to check and send again (link kept).
            $prompt = $rma !== null ? ManualRefundPayout::confirmationPrompt($typed) : null;
            $result = $prompt === null ? ManualRefundPayout::confirmIbanByToken($token, $typed) : ['ok' => false, 'error' => ''];
            if ($prompt !== null) {
                [$view['error'], $view['iban_value']] = [$prompt['text'], $prompt['iban']];
            } elseif ($result['ok']) {
                $view['done'] = $t('refund_account.done');
                $rma = null;
            } else {
                $view['error'] = $t(match ($result['error']) { 'iban_invalid' => 'account.return_iban_invalid', 'iban_required' => 'account.return_iban_required', default => 'refund_account.invalid' });
            }
        }
    }
    if ($rma !== null) {
        $iban = (string)($rma['refund_iban'] ?? '');
        $view = array_merge($view, ['show_form' => true, 'has_iban' => $iban !== '', 'iban_masked' => ManualRefundPayout::maskIban($iban), 'rma_number' => (string)$rma['rma_number'],
            'order_number' => (string)($rma['order_number'] ?? '')]);
    } elseif ($view['done'] === '' && $view['error'] === '') {
        http_response_code(404);
        $view['error'] = $t('refund_account.invalid');
    }
    return Template::render('storefront/refund-account', $view + [
        'title' => $t('refund_account.title'),
        'intro' => $t(($view['has_iban'] ? 'refund_account.intro_confirm' : 'refund_account.intro_give') . ($view['order_number'] !== '' ? '_order' : ''),
            ['rma' => $view['rma_number'], 'order' => $view['order_number'], 'iban' => $view['iban_masked']]),
        'csrf_token' => Security::csrfToken(),
        'iban_label' => $t($view['has_iban'] ? 'refund_account.retype_iban' : 'account.refund_iban'),
        'iban_hint' => $t('account.refund_iban_hint'),
        'submit_label' => $t($view['has_iban'] ? 'refund_account.confirm' : 'refund_account.save'),
    ]);
}
