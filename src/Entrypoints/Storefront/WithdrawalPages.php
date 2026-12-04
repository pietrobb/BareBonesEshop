<?php
/** R8: storefront withdrawal function (?page=withdrawal) — identify the order, review, confirm. See Withdrawal. */
function renderWithdrawal(): string {
    $t = static fn(string $key, array $vars = []): string => I18n::format($key, $vars);
    $values = [
        'order_number' => mb_substr(Security::str($_POST['order_number'] ?? $_GET['order'] ?? ''), 0, 64),
        'email' => mb_substr(Security::str($_POST['email'] ?? ''), 0, 191),
        'name' => mb_substr(Security::str($_POST['name'] ?? ''), 0, 191),
        'reason' => mb_substr(Security::str($_POST['reason'] ?? ''), 0, 2000),
        'refund_iban' => mb_substr(Security::str($_POST['refund_iban'] ?? ''), 0, 64),
    ];
    $view = ['error' => '', 'done' => '', 'review' => false, 'show_form' => true, 'items' => [], 'asks_iban' => false];
    $step = $_SERVER['REQUEST_METHOD'] === 'POST' ? Security::str($_POST['withdrawal_step'] ?? '') : '';
    if ($step !== '') {
        if (!Security::csrfValidate()) {
            http_response_code(403);
            $view['error'] = $t('withdrawal.expired');
        } elseif (!Security::rateLimit('withdrawal', 20, 600)) {
            http_response_code(429);
            $view['error'] = $t('withdrawal.throttled');
        } else {
            $order = Withdrawal::findOrder($values['order_number'], $values['email']);
            $refusal = $order === null ? 'not_found' : Withdrawal::refusal($order);
            $ibanError = null;
            $itemIds = array_map('intval', array_filter((array)($_POST['items'] ?? []), 'is_scalar'));
            // R70 (review round 29, low): how many units of each line (order_item id => units; the rest stays open).
            $quantities = [];
            foreach ((array)($_POST['qty'] ?? []) as $itemId => $qty) if (is_scalar($qty)) $quantities[(int)$itemId] = Security::int($qty);
            // R70 (review round 29, medium 3): a domestic account is shown as its IBAN to check and send again, not saved as typed.
            $prompt = $refusal === null && $step === 'confirm' && Withdrawal::asksIban($order) ? ManualRefundPayout::confirmationPrompt($values['refund_iban']) : null;
            if ($prompt !== null) {
                [$ibanError, $values['refund_iban']] = [$prompt['text'], $prompt['iban']];
            } elseif ($refusal === null && $step === 'confirm') {
                $result = Withdrawal::submit($order, $values['name'], $itemIds, $values['reason'], isset($_POST['refund_iban']) ? $values['refund_iban'] : null, $quantities);
                $refusal = $result['error'];
                if ($result['ok']) {
                    $view['done'] = $t(match ($result['confirmation']) { 'sent' => 'withdrawal.done', 'logged' => 'withdrawal.done_logged', default => 'withdrawal.done_no_mail' },
                        ['at' => ShopTime::stamp($result['received_at']), 'email' => (string)$order['customer_email'], 'order' => (string)$order['order_number']]);
                    $view['show_form'] = false;
                }
                // R66: a mistyped IBAN shows the review again, with the account form's message. R69 (review round 28,
                // medium 5): a missing one is accepted (asked for by e-mail).
                if ($refusal === 'iban_invalid') {
                    [$ibanError, $view['iban_invalid']] = [$t('account.return_iban_invalid'), true]; // R73 (review round 31, low 23): the field is marked invalid, as checkout's are
                    $refusal = null;
                }
            }
            if ($refusal === null && ($step !== 'confirm' || $ibanError !== null)) {
                $view['review'] = true;
                $view['show_form'] = false;
                if ($values['name'] === '') $values['name'] = (string)$order['customer_name'];
                // R71 (review round 30, low 4): shown again after an IBAN error, the lines and units chosen stay chosen (was:
                // every line ticked in full, so withdrawing 1 of 2 units became the whole order).
                $again = $step === 'confirm';
                $view['items'] = array_map(static fn(array $item): array => [
                    'id' => (int)$item['id'], 'name' => (string)$item['name'], 'quantity' => (int)$item['quantity'],
                    'checked' => !$again || in_array((int)$item['id'], $itemIds, true),
                    'chosen' => $again && isset($quantities[(int)$item['id']]) ? max(1, min((int)$item['quantity'], $quantities[(int)$item['id']])) : (int)$item['quantity'],
                ], Withdrawal::openItems($order));
                $view['asks_iban'] = Withdrawal::asksIban($order);
                // R68 (review round 27, M7b + L6): the hint says what it is for and that it is confirmed by e-mail.
                $view['iban_hint'] = $t(Withdrawal::holdsPayment($order) ? 'withdrawal.iban_hint_paid' : 'withdrawal.iban_hint_optional');
                if ($ibanError !== null) [$view['error'], $view['iban_focus']] = [$ibanError, $view['asks_iban']]; // R73 (low 23): the IBAN to fix or check gets the focus
            }
            if ($refusal !== null) {
                if ($refusal === 'not_found') http_response_code(422);
                $view['error'] = $t('withdrawal.' . $refusal);
            }
        }
    }
    return Template::render('storefront/withdrawal', $view + [
        'title' => $t('withdrawal.title'),
        'intro' => $t('withdrawal.intro', ['days' => (string)Withdrawal::PERIOD_DAYS]),
        'csrf_token' => Security::csrfToken(),
        'values' => $values,
        'order_number_label' => $t('withdrawal.order_number'),
        'email_label' => $t('withdrawal.email'),
        'name_label' => $t('withdrawal.name'),
        'reason_label' => $t('withdrawal.reason'),
        'continue_label' => $t('withdrawal.continue'),
        'review_hint' => $t('withdrawal.review_hint'),
        'items_label' => $t('withdrawal.items'),
        'qty_label' => $t('quantity'),
        'confirm_label' => $t('withdrawal.confirm'),
        'iban_label' => $t('account.refund_iban'),
        'iban_hint' => $t('account.refund_iban_hint'),
    ]);
}
