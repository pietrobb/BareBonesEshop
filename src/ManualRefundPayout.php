<?php
/**
 * R65 (review round 25, medium 8): the item refund of a return on an order paid back by hand (bank transfer, cash on
 * delivery: no payment id, no provider refund) waits for the merchant's payout. "Refunded" on the return issues its
 * credit note and leaves the item refund pending, "awaiting payout" to the IBAN the customer gave on the return form.
 * The admin confirms the transfer on the order page: the refund completes, the payment moves to partially refunded
 * (refunded and the order closed once all of it went back), the sales totals take the money off, and only then is the
 * customer told the money was sent. Was: completed at once, "we sent back 17.91 €" e-mailed before anything was sent,
 * the payment stayed "Paid" and the sales totals kept the money.
 */
final class ManualRefundPayout {

    /**
     * R68 (review round 27, low L6): where a return's IBAN came from (rma_requests.iban_source). One typed on the public
     * withdrawal form (anyone knowing the order number and e-mail can use it) pays out only once the customer confirmed it
     * through the link e-mailed to the order's address (SOURCE_LINK, or iban_confirmed_at set): ibanUsable().
     */
    public const SOURCE_WITHDRAWAL_FORM = 'withdrawal_form';
    public const SOURCE_ACCOUNT = 'account';
    public const SOURCE_ADMIN = 'admin';
    public const SOURCE_LINK = 'link';

    /** R71 (review round 30, medium 11): payment reference of an item refund set against an unpaid invoice (no payout). */
    public const RECEIVABLE_REFERENCE = 'unpaid-invoice';

    /** Whether the order's item refunds are paid back by hand (no payment id: no provider refund job pays them). */
    public static function paidBackByHand(array $order): bool {
        return trim((string)($order['payment_id'] ?? '')) === '';
    }

    /**
     * R71 (review round 30, medium 11): whether a return of the order pays money back by hand: paid back by hand, and not a
     * purchase on invoice whose invoice is unpaid (its credit note lowers what the company owes; nothing is paid out, no
     * IBAN is asked for). Was: a payout awaited and the customer was told "money sent" for money the shop never got.
     */
    public static function paysOutMoney(array $order): bool {
        // R73 (capability review 789): nor the shipped part of an order cancelled before payment, whatever its payment method
        // (PaymentService::owedAfterCancel(), the same notion creditLowersDebt() sets the credit against). Was: only an
        // unpaid invoice, so cash on delivery or a bank transfer cancelled after a parcel shipped asked for an IBAN while
        // the credit note set the return against what the order still owes. A payment merely pending (cash on delivery on
        // its way, a transfer not booked yet) is still expected before the goods come back: its IBAN is asked (R68 M7b, L1).
        // R74 (review round 32, medium 3): cash on delivery the delivered parcels collected (PaymentService::codCollected()) is
        // money in: their goods returned are paid out. Was: set against a "debt" the customer had paid at the door.
        return self::paidBackByHand($order) && !OrderWorkflow::isUnpaidInvoicePurchase($order)
            && (PaymentService::owedAfterCancel($order) === 0 || PaymentService::codCollected($order) > 0);
    }

    /**
     * R73 (capability review 789): whether a return credited on the order now lowers what it owes instead of being paid
     * out: paid back by hand and its money has not come in (PaymentService::paymentAwaited(): pending, or the shipped part
     * of an order cancelled before payment), whatever the payment method. InvoiceService::credit() books such a refund with
     * RECEIVABLE_REFERENCE (PaymentService::debtCreditsSql()). Where paysOutMoney() is false this is true. R75 (review round
     * 33, medium 1): this is every return of the order; once a parcel's cash was collected, unpaidQuantities() decides by unit.
     */
    public static function creditLowersDebt(array $order): bool {
        // R74 (review round 32, medium 3): not once a parcel's cash on delivery was collected (paysOutMoney()).
        return self::paidBackByHand($order) && PaymentService::paymentAwaited($order) && PaymentService::codCollected($order) === 0;
    }

    /**
     * R75 (review round 33, medium 1): which of the returned units ([rma item id => quantity]) the customer has not paid for,
     * so their credit lowers what the order owes (InvoiceService::credit() books it RECEIVABLE_REFERENCE) and nothing is paid
     * out. All of them where creditLowersDebt(); none where the money came in. Cash on delivery some parcels collected is
     * decided by parcel: units of a parcel delivered (its cash collected) were paid, units of a refused one (tracking failed)
     * or one still on its way were not. A unit of a line split over both counts, in the shop's return (a refused parcel come
     * back), the refused parcel first, then the delivered, then those on the way; in the customer's return (customerReturnSql(),
     * goods received only) the delivered first (capability review 807: was refused first whoever returned it, so the
     * customer's return credited before the refused one was set against the debt and never paid out); units credited before
     * take their places first. Was: the
     * whole order paid out once any parcel's cash was collected, so the 30 € of a refused parcel awaited a payout while the
     * order still "owed" them and the carrier's 80 € could not be recorded.
     * @param array<int, int> $quantities
     * @return array<int, int>
     */
    public static function unpaidQuantities(array $order, array $quantities): array {
        $quantities = array_filter(array_map('intval', $quantities), static fn(int $quantity): bool => $quantity > 0);
        if ($quantities === [] || !self::paidBackByHand($order) || !PaymentService::paymentAwaited($order)) return [];
        if (PaymentService::codCollected($order) === 0) return $quantities;
        $db = Db::get();
        $orderId = (int)$order['id'];
        $store = StoreContext::current()->id();
        // R76 (review round 34, medium 2): a return opened since records its paid units (rma_items.paid_quantity, paidPlaces()):
        // those not credited yet are paid out first, the rest lowers the debt, whatever other parcel was delivered since. Was: decided by
        // the parcels delivered when the return was credited, so a refused unit returned before the other parcel arrived
        // was paid out and the order kept "owing" it.
        $unpaid = [];
        // Capability review 810: plus its units bound to a parcel then on its way (rma_item_parcels) that was delivered since.
        if (Db::hasColumn('rma_items', 'paid_quantity')) {
            $deliveredSince = Db::tableExists('rma_item_parcels') ? "COALESCE((SELECT SUM(p.quantity) FROM rma_item_parcels p JOIN shipments s ON s.id = p.shipment_id
                    WHERE p.rma_item_id = ri.id AND s.status = 'shipped' AND s.tracking_status = 'delivered'), 0)" : '0';
            $recorded = $db->prepare('SELECT ri.id, ri.paid_quantity + ' . $deliveredSince . ', COALESCE((SELECT SUM(ci.quantity) FROM credit_note_items ci JOIN order_refunds r ON r.id = ci.refund_id
                    WHERE ci.rma_item_id = ri.id AND r.status IN (\'pending\', \'succeeded\') AND COALESCE(r.payment_reference, \'\') <> ?), 0)
                FROM rma_items ri WHERE ri.paid_quantity IS NOT NULL AND ri.id IN (' . implode(', ', array_fill(0, count($quantities), '?')) . ')');
            $recorded->execute(array_merge([self::RECEIVABLE_REFERENCE], array_keys($quantities)));
            foreach ($recorded->fetchAll(PDO::FETCH_NUM) as [$rmaItemId, $paid, $paidCredited]) {
                $quantity = $quantities[(int)$rmaItemId];
                unset($quantities[(int)$rmaItemId]);
                $fromPaid = min($quantity, max(0, (int)$paid - (int)$paidCredited));
                if ($quantity > $fromPaid) $unpaid[(int)$rmaItemId] = $quantity - $fromPaid;
            }
            if ($quantities === []) return $unpaid;
        }
        $lines = $db->prepare('SELECT ri.id, ri.order_item_id, ' . self::customerReturnSql('r') . ' FROM rma_items ri JOIN rma_requests r ON r.id = ri.rma_id
            WHERE ri.id IN (' . implode(', ', array_fill(0, count($quantities), '?')) . ')');
        $lines->execute(array_keys($quantities));
        $lineOf = $customerReturn = [];
        foreach ($lines->fetchAll(PDO::FETCH_NUM) as [$rmaItemId, $item, $own]) {
            $lineOf[(int)$rmaItemId] = (int)$item;
            $customerReturn[(int)$rmaItemId] = (int)$own === 1;
        }
        // Per order item: units in refused parcels and in delivered parcels (the rest is on its way: unpaid).
        $parcels = $db->prepare("SELECT si.order_item_id, s.tracking_status, SUM(si.quantity) FROM shipment_items si
            JOIN shipments s ON s.id = si.shipment_id WHERE s.order_id = ? AND s.store_id = ? AND s.status = 'shipped'
            AND s.tracking_status IN ('failed', 'delivered') GROUP BY 1, 2");
        $parcels->execute([$orderId, $store]);
        $refused = $delivered = [];
        foreach ($parcels->fetchAll(PDO::FETCH_NUM) as [$item, $tracking, $units]) {
            if ($tracking === 'failed') $refused[(int)$item] = ($refused[(int)$item] ?? 0) + (int)$units;
            else $delivered[(int)$item] = ($delivered[(int)$item] ?? 0) + (int)$units;
        }
        // Units credited before: set against the debt (unpaid places), or paid out or awaiting their payout (paid places).
        $credited = $db->prepare("SELECT ci.order_item_id, CASE WHEN r.payment_reference = ? THEN 1 ELSE 0 END, SUM(ci.quantity)
            FROM credit_note_items ci JOIN order_refunds r ON r.id = ci.refund_id
            WHERE r.order_id = ? AND r.store_id = ? AND r.status IN ('pending', 'succeeded') AND ci.rma_item_id > 0 GROUP BY 1, 2");
        $credited->execute([self::RECEIVABLE_REFERENCE, $orderId, $store]);
        foreach ($credited->fetchAll(PDO::FETCH_NUM) as [$item, $receivable, $units]) {
            $item = (int)$item;
            $units = (int)$units;
            if ((int)$receivable === 1) $refused[$item] = max(0, ($refused[$item] ?? 0) - $units);
            else $delivered[$item] = max(0, ($delivered[$item] ?? 0) - $units);
        }
        foreach ($quantities as $rmaItemId => $quantity) {
            $item = $lineOf[$rmaItemId] ?? 0;
            // Capability review 807: the customer can send back only goods received, so the customer's return takes the
            // delivered places first; the shop's return (a refused parcel come back) the refused ones.
            $fromDelivered = ($customerReturn[$rmaItemId] ?? false) ? min($quantity, $delivered[$item] ?? 0) : 0;
            $delivered[$item] = ($delivered[$item] ?? 0) - $fromDelivered;
            $fromRefused = min($quantity - $fromDelivered, $refused[$item] ?? 0);
            $refused[$item] = ($refused[$item] ?? 0) - $fromRefused;
            $more = min($quantity - $fromDelivered - $fromRefused, $delivered[$item]);
            $delivered[$item] -= $more;
            $fromDelivered += $more;
            if ($quantity - $fromDelivered > 0) $unpaid[$rmaItemId] = $quantity - $fromDelivered;
        }
        return $unpaid;
    }

    /**
     * Capability review 807 of R75 medium 1: 1 when the return of rma_requests $alias is the customer's (opened from the
     * account: its customer; or by a withdrawal statement: its owner, or a guest's statement linked to it), so it holds
     * only goods the customer received; 0 for a return the shop opened (a refused parcel come back).
     */
    public static function customerReturnSql(string $alias): string {
        $own = ["COALESCE({$alias}.customer_id, 0) > 0"];
        if (Db::hasColumn('withdrawal_requests', 'rma_id')) {
            $own[] = "EXISTS (SELECT 1 FROM withdrawal_requests w WHERE w.rma_id = {$alias}.id)";
        }
        return 'CASE WHEN ' . implode(' OR ', $own) . ' THEN 1 ELSE 0 END';
    }

    /**
     * R76 (review round 34, medium 1-2): of a return being opened ([order item id => units]), how many units of each line
     * came in a delivered parcel ([order item id => units]): rma_items.paid_quantity, read by unpaidQuantities(). The
     * customer's return (goods received) takes the delivered units first, then those of parcels still on their way, never
     * a refused one's; the shop's return the refused ones first, then the delivered, then those on their way; a refused
     * parcel's return ($refusedParcel) none. Units other returns of the order hold take their places first. Capability
     * review 810: the units of a parcel on its way are bound to it (rma_item_parcels, 'parcels' [order item id =>
     * [shipment id => units]]) and decided when credited by how it ended. Was: recorded unpaid for good, so the door cash
     * of a parcel delivered after the return was opened was set against the debt and never paid back.
     * @param array<int, int> $quantities
     * @return array{paid: array<int, int>, parcels: array<int, array<int, int>>}
     */
    public static function paidPlaces(int $orderId, array $quantities, bool $customersGoods, bool $refusedParcel = false): array {
        $paid = array_map(static fn(): int => 0, $quantities);
        if ($refusedParcel || $quantities === []) return ['paid' => $paid, 'parcels' => []];
        $db = Db::get();
        $store = StoreContext::current()->id();
        $parcels = $db->prepare("SELECT si.order_item_id, s.id, s.tracking_status, SUM(si.quantity) FROM shipment_items si
            JOIN shipments s ON s.id = si.shipment_id WHERE s.order_id = ? AND s.store_id = ? AND s.status = 'shipped'
            GROUP BY 1, 2, 3 ORDER BY 2");
        $parcels->execute([$orderId, $store]);
        $refused = $delivered = $travelling = $ended = [];
        foreach ($parcels->fetchAll(PDO::FETCH_NUM) as [$item, $shipment, $tracking, $units]) {
            $ended[(int)$shipment] = (string)$tracking;
            if ($tracking === 'failed') $refused[(int)$item] = ($refused[(int)$item] ?? 0) + (int)$units;
            elseif ($tracking === 'delivered') $delivered[(int)$item] = ($delivered[(int)$item] ?? 0) + (int)$units;
            else $travelling[(int)$item][(int)$shipment] = ($travelling[(int)$item][(int)$shipment] ?? 0) + (int)$units;
        }
        // Units of the other live returns bound to a parcel take its places: delivered or refused by now, or still on its way.
        $bound = [];
        if (Db::tableExists('rma_item_parcels')) {
            $boundStmt = $db->prepare("SELECT ri.id, ri.order_item_id, p.shipment_id, p.quantity FROM rma_item_parcels p
                JOIN rma_items ri ON ri.id = p.rma_item_id JOIN rma_requests r ON r.id = ri.rma_id
                WHERE r.order_id = ? AND r.store_id = ? AND r.status <> 'rejected'");
            $boundStmt->execute([$orderId, $store]);
            foreach ($boundStmt->fetchAll(PDO::FETCH_NUM) as [$rmaItem, $item, $shipment, $units]) {
                [$item, $shipment, $units] = [(int)$item, (int)$shipment, (int)$units];
                $bound[(int)$rmaItem] = ($bound[(int)$rmaItem] ?? 0) + $units;
                $tracking = $ended[$shipment] ?? '';
                if ($tracking === 'failed') $refused[$item] = max(0, ($refused[$item] ?? 0) - $units);
                elseif ($tracking === 'delivered') $delivered[$item] = max(0, ($delivered[$item] ?? 0) - $units);
                elseif (isset($travelling[$item][$shipment])) $travelling[$item][$shipment] = max(0, $travelling[$item][$shipment] - $units);
            }
        }
        // The other live returns of the order: their recorded split, or (opened before it was recorded) their units credited.
        $held = $db->prepare("SELECT ri.id, ri.order_item_id, ri.quantity, ri.paid_quantity,
                COALESCE((SELECT SUM(ci.quantity) FROM credit_note_items ci JOIN order_refunds f ON f.id = ci.refund_id
                    WHERE ci.rma_item_id = ri.id AND f.status IN ('pending', 'succeeded') AND f.payment_reference = ?), 0),
                COALESCE((SELECT SUM(ci.quantity) FROM credit_note_items ci JOIN order_refunds f ON f.id = ci.refund_id
                    WHERE ci.rma_item_id = ri.id AND f.status IN ('pending', 'succeeded') AND COALESCE(f.payment_reference, '') <> ?), 0)
            FROM rma_items ri JOIN rma_requests r ON r.id = ri.rma_id WHERE r.order_id = ? AND r.store_id = ? AND r.status <> 'rejected'");
        $held->execute([self::RECEIVABLE_REFERENCE, self::RECEIVABLE_REFERENCE, $orderId, $store]);
        foreach ($held->fetchAll(PDO::FETCH_NUM) as [$rmaItem, $item, $quantity, $paidQuantity, $unpaidCredited, $paidCredited]) {
            $item = (int)$item;
            [$heldPaid, $heldUnpaid] = $paidQuantity === null ? [(int)$paidCredited, (int)$unpaidCredited]
                : [(int)$paidQuantity, max(0, (int)$quantity - (int)$paidQuantity - ($bound[(int)$rmaItem] ?? 0))];
            $delivered[$item] = max(0, ($delivered[$item] ?? 0) - $heldPaid);
            $refused[$item] = max(0, ($refused[$item] ?? 0) - $heldUnpaid);
        }
        $onTheWay = [];
        foreach ($quantities as $item => $quantity) {
            $fromRefused = $customersGoods ? 0 : min($quantity, $refused[$item] ?? 0);
            $paid[$item] = min($quantity - $fromRefused, $delivered[$item] ?? 0);
            $left = $quantity - $fromRefused - $paid[$item];
            foreach ($travelling[$item] ?? [] as $shipment => $units) {
                if ($left <= 0) break;
                $take = min($left, $units);
                if ($take > 0) $onTheWay[$item][$shipment] = $take;
                $left -= $take;
            }
        }
        return ['paid' => $paid, 'parcels' => $onTheWay];
    }

    /** R69 (review round 28, low): days an e-mailed IBAN link stays valid; the admin may send a new one (resendIbanLink()). */
    public const IBAN_LINK_DAYS = 30;

    /** An IBAN as typed (spaces, hyphens, dots, lower case) in its compact upper-case form. */
    public static function normalizeIban(string $iban): string {
        return strtoupper((string)preg_replace('/[\s.\-]+/u', '', $iban));
    }

    /**
     * R70 (review round 29, medium 3): the bank codes of Slovak (NBS) and Czech (ČNB) domestic payments, current and of
     * banks whose accounts still circulate. The two sets do not overlap: the bank code tells the account's country.
     */
    private const SK_BANK_CODES = ['0200', '0720', '0900', '1100', '1111', '3000', '3100', '5200', '5600', '5900', '6500', '7300', '7500', '7930',
        '8020', '8050', '8100', '8120', '8130', '8160', '8170', '8180', '8191', '8300', '8320', '8330', '8350', '8360', '8370', '8380', '8390',
        '8400', '8410', '8420', '8430', '8440', '9950', '9951', '9952'];
    private const CZ_BANK_CODES = ['0100', '0300', '0600', '0710', '0800', '2010', '2020', '2060', '2070', '2100', '2200', '2220', '2240', '2250',
        '2260', '2275', '2600', '2700', '3030', '3050', '3060', '3500', '4000', '4300', '5500', '5800', '6000', '6100', '6200', '6210', '6300',
        '6363', '6600', '6700', '6800', '7101', '7910', '7950', '7960', '7970', '7990', '8030', '8040', '8060', '8090', '8150', '8190', '8198',
        '8199', '8200', '8220', '8250', '8255', '8265', '8270', '8280', '8293', '8299', '8500', '8610', '8620', '8660'];

    /** R70: 'SK' or 'CZ' for a domestic bank code of that country, null for one neither knows. */
    public static function bankCountry(string $code): ?string {
        if (in_array($code, self::SK_BANK_CODES, true)) return 'SK';
        return in_array($code, self::CZ_BANK_CODES, true) ? 'CZ' : null;
    }

    /**
     * R69 (review round 28, low): the IBAN of a typed account — an IBAN as normalizeIban(), or a Czech or Slovak account
     * in its domestic form "[prefix-]number/bank code" ("19-2000145399/0800") turned into its IBAN when the prefix and
     * number pass the national weighted check (mod 11). Anything else is returned normalized (an invalid IBAN the caller
     * refuses).
     * R70 (review round 29, medium 3): the country is the bank code's (bankCountry()); an unknown bank code is refused.
     * Was: the order's country, so a Czech account given for a Slovak order became a valid but wrong SK IBAN and was paid to.
     */
    public static function ibanFromInput(string $typed): string {
        return self::domesticIban($typed) ?? self::normalizeIban($typed);
    }

    /**
     * R70 (review round 29, medium 3): the IBAN of $typed when it is a Czech or Slovak account in its domestic form, else
     * null. The customer forms show it for confirmation before it is saved (the account number does not show the IBAN).
     */
    public static function domesticIban(string $typed): ?string {
        $compact = (string)preg_replace('/\s+/u', '', $typed);
        if (!preg_match('~^(?:(\d{1,6})-)?(\d{2,10})/(\d{4})$~', $compact, $m)) return null;
        $country = self::bankCountry($m[3]);
        if ($country === null) return null;
        $prefix = str_pad($m[1], 6, '0', STR_PAD_LEFT);
        $number = str_pad($m[2], 10, '0', STR_PAD_LEFT);
        $weighted = static function (string $digits, array $weights): bool {
            $sum = 0;
            foreach (str_split($digits) as $i => $digit) $sum += (int)$digit * $weights[$i];
            return $sum % 11 === 0;
        };
        if (!$weighted($prefix, [10, 5, 8, 4, 2, 1]) || !$weighted($number, [6, 3, 7, 9, 10, 5, 8, 4, 2, 1]) || (int)$number === 0) return null;
        $bban = $m[3] . $prefix . $number;
        $remainder = 0;
        foreach (str_split($bban . (ord($country[0]) - 55) . (ord($country[1]) - 55) . '00') as $digit) $remainder = ($remainder * 10 + (int)$digit) % 97;
        return $country . str_pad((string)(98 - $remainder), 2, '0', STR_PAD_LEFT) . $bban;
    }

    /**
     * R70 (review round 29, medium 3): for a typed domestic account, its IBAN (formatted) and the customer's prompt to
     * check and confirm it (the forms show it instead of saving the account as typed); null for anything else.
     * @return array{iban: string, text: string}|null
     */
    public static function confirmationPrompt(?string $typed): ?array {
        $iban = $typed === null ? null : self::domesticIban($typed);
        if ($iban === null) return null;
        $shown = self::formatIban($iban);
        return ['iban' => $shown, 'text' => I18n::format('account.return_iban_converted', ['account' => trim((string)$typed), 'iban' => $shown])];
    }

    /** Country, check digits and the last four characters only ("SK31 **** 1234"), for lists and the customer's account. */
    public static function maskIban(string $iban): string {
        $iban = self::normalizeIban($iban);
        if ($iban === '') return '';
        return strlen($iban) < 8 ? '****' : substr($iban, 0, 4) . ' **** ' . substr($iban, -4);
    }

    /** The IBAN in groups of four, as a bank's payment form reads it. */
    public static function formatIban(string $iban): string {
        return trim(chunk_split(self::normalizeIban($iban), 4, ' '));
    }

    /**
     * $text with every valid IBAN in it masked (an admin's note that names the account goes to the audit log). R66
     * (review round 26, low): also one written with double spaces, non-breaking spaces or dots between its groups, and
     * one glued to "IBAN" ("IBANSK31…"); before, those stayed in the log in full.
     */
    public static function maskIbansIn(string $text): string {
        return (string)preg_replace_callback('/(?:(?<=iban)|(?<![a-z0-9]))[a-z]{2}\d{2}(?:[\s.\-]{0,3}[a-z0-9]){11,30}(?![a-z0-9])/iu', static function (array $m): string {
            // The run may go on past the IBAN ("SK31 … 7541 ref 42"): the longest valid start is the IBAN.
            for ($end = strlen($m[0]); $end >= 15; $end--) {
                if (ctype_alnum($m[0][$end - 1]) && BankTransferInstructions::validIban(self::normalizeIban(substr($m[0], 0, $end)))) return self::maskIban(substr($m[0], 0, $end)) . substr($m[0], $end);
            }
            return $m[0];
        }, $text);
    }

    /**
     * R75 (review round 33, low 8): the admin's message after return $rmaId was credited ($credit) on an order paid back by
     * hand: what of it awaits a payout, or that it was taken off what the order owes (unpaidQuantities()). Null when a
     * provider refunds it. Was: "awaits its payout, send the money" by paidBackByHand() alone, also for 270,90 € the
     * customer never paid.
     */
    public static function rmaCreditMessage(array $order, int $rmaId, array $credit): ?string {
        if (!self::paidBackByHand($order)) return null;
        $currency = (string)($credit['currency'] ?? $order['currency'] ?? 'eur');
        $payout = array_sum(array_column(array_filter(self::awaiting($order), static fn(array $refund): bool => $refund['rma_id'] === $rmaId), 'amount'));
        return $payout > 0
            ? I18n::format('admin.rma.payout_awaiting', ['id' => $rmaId, 'amount' => I18n::price($payout, $currency)])
            : I18n::format('admin.rma.credited_against_debt', ['id' => $rmaId, 'amount' => I18n::price(-(int)$credit['total_gross'], $currency)]);
    }

    /**
     * The order's item refunds awaiting their payout, oldest first.
     * R68 (review round 27, low L6): with where its IBAN came from and whether it may be paid to (ibanUsable()).
     * R76 (review round 34, low 13): 'erased' — the return's customer was erased (GDPR), so no IBAN link is e-mailed.
     * @return list<array{refund_id:int, amount:int, credit_note_id:int, rma_id:int, rma_number:string, iban:string, iban_source:string, iban_usable:bool, erased:bool, created_at:string}>
     */
    public static function awaiting(array $order): array {
        if (!self::paidBackByHand($order)) return [];
        $sourced = Db::hasColumn('rma_requests', 'iban_source');
        $erasable = Db::hasColumn('rma_requests', 'erased_at');
        $stmt = Db::get()->prepare("SELECT r.id, r.amount, r.credit_note_id, r.created_at, r.rma_id, q.rma_number, q.refund_iban"
            . ($sourced ? ', q.iban_source, q.iban_confirmed_at' : '') . ($erasable ? ', q.erased_at' : '') . "
            FROM order_refunds r LEFT JOIN rma_requests q ON q.id = r.rma_id AND q.store_id = r.store_id
            WHERE r.order_id = :order AND r.store_id = :store AND r.status = 'pending' ORDER BY r.id");
        $stmt->execute([':order' => (int)$order['id'], ':store' => StoreContext::current()->id()]);
        return array_map(static fn(array $row): array => ['refund_id' => (int)$row['id'], 'amount' => (int)$row['amount'],
            'credit_note_id' => (int)$row['credit_note_id'], 'rma_id' => (int)($row['rma_id'] ?? 0), 'rma_number' => (string)($row['rma_number'] ?? ''),
            'iban' => (string)($row['refund_iban'] ?? ''), 'iban_source' => (string)($row['iban_source'] ?? ''), 'iban_usable' => self::ibanUsable($row),
            'erased' => trim((string)($row['erased_at'] ?? '')) !== '', 'created_at' => (string)($row['created_at'] ?? '')], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * R68 (review round 27, low L6): whether a return's IBAN ($rma: its rma_requests row) may be paid to: a valid one the
     * customer's account, the admin or the e-mailed link gave, or one from the public withdrawal form the customer then
     * confirmed through that link. One from before R68 (no source) counts as given.
     */
    public static function ibanUsable(array $rma): bool {
        $iban = (string)($rma['refund_iban'] ?? '');
        if ($iban === '' || !BankTransferInstructions::validIban($iban)) return false;
        return (string)($rma['iban_source'] ?? '') !== self::SOURCE_WITHDRAWAL_FORM || trim((string)($rma['iban_confirmed_at'] ?? '')) !== '';
    }

    /**
     * R68 (review round 27, medium M7b + low L6): a new link token for the customer to give or confirm the IBAN of this
     * return's refund (its hash stored on the return, the token itself only e-mailed: Withdrawal::refundAccountMail()). '' without the
     * columns (migration window).
     */
    public static function issueIbanToken(int $rmaId, ?int $now = null): string {
        if ($rmaId <= 0 || !Db::hasColumn('rma_requests', 'iban_token')) return '';
        $token = self::newLinkToken($now);
        // R70 (review round 29, low): only while the IBAN may not be paid to yet (ibanUsable(), checked in the same
        // statement) — one confirmed after the caller read the return gets no new link that could replace it.
        // R71 (review round 30, high 1): iban_confirmed_at is NULL or a time, never compared with '' — MySQL in strict mode
        // refuses '' as a DATETIME in an UPDATE (error 1292), so no link was ever issued there.
        $unconfirmed = Db::hasColumn('rma_requests', 'iban_source')
            ? " AND (refund_iban IS NULL OR refund_iban = '' OR (iban_source = ? AND iban_confirmed_at IS NULL))" : '';
        $stmt = Db::get()->prepare('UPDATE rma_requests SET iban_token = ? WHERE id = ? AND store_id = ?' . $unconfirmed);
        $stmt->execute(array_merge([hash('sha256', $token), $rmaId, StoreContext::current()->id()], $unconfirmed !== '' ? [self::SOURCE_WITHDRAWAL_FORM] : []));
        return $stmt->rowCount() === 1 ? $token : '';
    }

    /**
     * A new IBAN link token. R69 (review round 28, low): the issue time rides in the token (its hash covers it, so it cannot
     * be changed): a token is refused after IBAN_LINK_DAYS. Was: valid until used.
     */
    private static function newLinkToken(?int $now = null): string {
        return bin2hex(random_bytes(24)) . sprintf('%08x', $now ?? time());
    }

    /**
     * R71 (review round 30, medium 3): a new link token for the customer to give or confirm the refund's IBAN of a withdrawal
     * statement no return took over yet (goods not delivered: none opens until they are, and none ever when the merchant
     * cancels). Only while its IBAN is not confirmed. '' without the columns (migration window) or once a return took it.
     */
    public static function issueStatementToken(int $statementId, ?int $now = null): string {
        if ($statementId <= 0 || !Db::hasColumn('withdrawal_requests', 'iban_token')) return '';
        $token = self::newLinkToken($now);
        // R74 (review round 32, low 10): nor once its customer's data is erased (a withdrawal_account_mail job queued before
        // the erasure retries for hours: it minted a token on the erased statement and mailed a dead link).
        $notErased = Db::hasColumn('withdrawal_requests', 'erased_at') ? ' AND erased_at IS NULL' : '';
        $stmt = Db::get()->prepare('UPDATE withdrawal_requests SET iban_token = ? WHERE id = ? AND store_id = ? AND rma_id IS NULL AND iban_confirmed_at IS NULL' . $notErased);
        $stmt->execute([hash('sha256', $token), $statementId, StoreContext::current()->id()]);
        return $stmt->rowCount() === 1 ? $token : '';
    }

    /**
     * R71: the withdrawal statement a link token belongs to, while no return took it over (null: unknown, used or expired).
     * R73 (review round 31, low 12): and while its customer's data is not erased and the shop still holds the order's money
     * (Withdrawal::holdsPayment()). Was: the link took an IBAN after the erasure and after the refund, kept for good.
     */
    public static function statementByIbanToken(string $token, ?int $now = null): ?array {
        if (!preg_match('/^[a-f0-9]{48}([a-f0-9]{8})$/', $token, $m) || !Db::hasColumn('withdrawal_requests', 'iban_token')) return null;
        $notErased = Db::hasColumn('withdrawal_requests', 'erased_at') ? ' AND erased_at IS NULL' : '';
        $stmt = Db::get()->prepare('SELECT * FROM withdrawal_requests WHERE iban_token = ? AND store_id = ? AND rma_id IS NULL' . $notErased . ' LIMIT 1');
        $stmt->execute([hash('sha256', $token), StoreContext::current()->id()]);
        $statement = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($statement === null || !hash_equals((string)$statement['iban_token'], hash('sha256', $token))) return null;
        if (($now ?? time()) - (int)hexdec($m[1]) > self::IBAN_LINK_DAYS * 86400) return null;
        $order = Orders::byId((int)$statement['order_id']);
        return $order !== null && Withdrawal::holdsPayment($order) ? $statement : null;
    }

    /** R71: whether a withdrawal statement's IBAN (typed on the public form) was confirmed through the e-mailed link. */
    public static function statementIbanConfirmed(array $statement): bool {
        return BankTransferInstructions::validIban((string)($statement['refund_iban'] ?? '')) && trim((string)($statement['iban_confirmed_at'] ?? '')) !== '';
    }

    /**
     * R70 (review round 29, low): the link $token replaced ($previousHash: the stored hash before it) is put back — its
     * e-mail did not go out, so the customer still has only the old link. Nothing when the token was used or replaced since.
     */
    public static function restoreIbanToken(int $rmaId, string $token, string $previousHash, string $table = 'rma_requests'): void {
        Db::get()->prepare('UPDATE ' . ($table === 'withdrawal_requests' ? 'withdrawal_requests' : 'rma_requests') . ' SET iban_token = ? WHERE id = ? AND store_id = ? AND iban_token = ?')
            ->execute([$previousHash !== '' ? $previousHash : null, $rmaId, StoreContext::current()->id(), hash('sha256', $token)]);
    }

    /**
     * The open return a link token belongs to (null: unknown, used, expired or its return closed). R69: a token is valid
     * IBAN_LINK_DAYS from its issue (one from before R69, without the time, from its return's opening).
     */
    public static function returnByIbanToken(string $token, ?int $now = null): ?array {
        if (!preg_match('/^[a-f0-9]{48}([a-f0-9]{8})?$/', $token, $m) || !Db::hasColumn('rma_requests', 'iban_token')) return null;
        $stmt = Db::get()->prepare("SELECT * FROM rma_requests WHERE iban_token = ? AND store_id = ? AND status IN ('requested', 'approved', 'received') LIMIT 1");
        $stmt->execute([hash('sha256', $token), StoreContext::current()->id()]);
        $rma = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($rma === null || !hash_equals((string)$rma['iban_token'], hash('sha256', $token))) return null;
        $issued = isset($m[1]) ? (int)hexdec($m[1]) : (int)strtotime((string)$rma['created_at'] . ' UTC');
        return ($now ?? time()) - $issued <= self::IBAN_LINK_DAYS * 86400 ? $rma : null;
    }

    /**
     * R69 (review round 28, low): the admin e-mails the customer a new link to give or confirm the IBAN of this order's
     * return (the old link stops working). 'refused' when the return is not this order's, or its IBAN may be paid to already.
     * R76 (review round 34, low 12 and 13): 'queued' when the mail did not go out (refused, rate-limited, or only written to
     * the log for a misconfigured provider) — the customer's old link keeps working and job rma_account_mail sends the new
     * one (was: told sent, the working link replaced, nothing queued); 'erased' for a return whose customer was erased
     * (GDPR): nothing is mailed, the admin enters the IBAN the customer gives another way (was: told the IBAN was confirmed).
     * @return 'sent'|'queued'|'erased'|'refused'
     */
    public static function resendIbanLink(int $orderId, int $rmaId): string {
        $order = Orders::byId($orderId);
        $rma = Rma::byId($rmaId);
        if (!$order || !self::paidBackByHand($order) || !$rma || (int)$rma['order_id'] !== $orderId || self::ibanUsable($rma)) return 'refused';
        if (trim((string)($rma['erased_at'] ?? '')) !== '') return 'erased';
        $status = Withdrawal::refundAccountMail($order, $rmaId, $result);
        if ($status === 'skipped') return 'refused';
        if (Withdrawal::ibanLinkMailed($result)) return 'sent';
        WorkerJobs::retryCustomerMail('rma_account_mail', ['order_id' => $orderId, 'rma_id' => $rmaId], $result);
        return 'queued';
    }

    /**
     * R68 (review round 27, M7b + L6): the customer gave ($iban) or confirmed (R69: $iban the same as the one on file) the
     * account of the return's refund through the e-mailed link. The token is used up. Errors: invalid_link, iban_invalid, iban_required.
     * @return array{ok: bool, error: ?string, rma_id: int}
     */
    public static function confirmIbanByToken(string $token, string $iban): array {
        $rma = self::returnByIbanToken($token);
        if ($rma === null) return self::confirmStatementIban($token, $iban);
        $iban = self::ibanFromInput($iban);
        if ($iban !== '' && !BankTransferInstructions::validIban($iban)) return ['ok' => false, 'error' => 'iban_invalid', 'rma_id' => (int)$rma['id']];
        $kept = self::normalizeIban((string)($rma['refund_iban'] ?? ''));
        // R69 (review round 28, low): the IBAN on file is confirmed by typing it again in full — whoever only knows the
        // order number and e-mail typed it, and one click on its masked form confirmed it. Was: an empty field confirmed it.
        if ($iban === '') return ['ok' => false, 'error' => 'iban_required', 'rma_id' => (int)$rma['id']];
        $source = $iban === $kept ? (string)($rma['iban_source'] ?? '') : self::SOURCE_LINK;
        $stmt = Db::get()->prepare('UPDATE rma_requests SET refund_iban = ?, iban_source = ?, iban_confirmed_at = ?, iban_token = NULL, updated_at = ' . Db::now() . '
            WHERE id = ? AND store_id = ? AND iban_token = ?');
        $stmt->execute([$iban, $source !== '' ? $source : self::SOURCE_LINK, gmdate('Y-m-d H:i:s'), (int)$rma['id'], StoreContext::current()->id(), hash('sha256', $token)]);
        if ($stmt->rowCount() !== 1) return ['ok' => false, 'error' => 'invalid_link', 'rma_id' => (int)$rma['id']];
        AuditLog::log('rma_refund_iban', (int)$rma['id'], null, null, 'Refund IBAN ' . ($iban !== $kept ? 'given' : 'confirmed')
            . ' by the customer through the e-mailed link: ' . self::maskIban($iban));
        return ['ok' => true, 'error' => null, 'rma_id' => (int)$rma['id']];
    }

    /**
     * R71 (review round 30, medium 3): confirmIbanByToken() for the link of a withdrawal statement (statementByIbanToken()):
     * the IBAN given or typed again in full is stored on the statement as confirmed; the return opened for its goods later
     * carries it confirmed (Withdrawal::openStatementReturn()), and the admin sees it as confirmed.
     * @return array{ok: bool, error: ?string, rma_id: int}
     */
    private static function confirmStatementIban(string $token, string $iban): array {
        $statement = self::statementByIbanToken($token);
        if ($statement === null) return ['ok' => false, 'error' => 'invalid_link', 'rma_id' => 0];
        $iban = self::ibanFromInput($iban);
        if ($iban === '') return ['ok' => false, 'error' => 'iban_required', 'rma_id' => 0];
        if (!BankTransferInstructions::validIban($iban)) return ['ok' => false, 'error' => 'iban_invalid', 'rma_id' => 0];
        // R73: not once erased in between (statementByIbanToken() read it before).
        $stmt = Db::get()->prepare('UPDATE withdrawal_requests SET refund_iban = ?, iban_confirmed_at = ?, iban_token = NULL
            WHERE id = ? AND store_id = ? AND iban_token = ? AND rma_id IS NULL' . (Db::hasColumn('withdrawal_requests', 'erased_at') ? ' AND erased_at IS NULL' : ''));
        $stmt->execute([$iban, gmdate('Y-m-d H:i:s'), (int)$statement['id'], StoreContext::current()->id(), hash('sha256', $token)]);
        if ($stmt->rowCount() !== 1) return ['ok' => false, 'error' => 'invalid_link', 'rma_id' => 0];
        $kept = self::normalizeIban((string)($statement['refund_iban'] ?? ''));
        AuditLog::log('withdrawal', (int)$statement['id'], null, null, 'Refund IBAN ' . ($iban !== $kept ? 'given' : 'confirmed')
            . ' by the customer through the e-mailed link: ' . self::maskIban($iban));
        return ['ok' => true, 'error' => null, 'rma_id' => 0];
    }

    /**
     * R68 (review round 27, M7b): the admin enters the IBAN of a return of this order paid back by hand (the customer gave
     * it by phone or letter); it may be paid to at once. False when the IBAN is invalid or the return is not this order's.
     */
    public static function setIbanByAdmin(int $orderId, int $rmaId, string $iban, string $actor): bool {
        $order = Orders::byId($orderId);
        $iban = self::ibanFromInput($iban);
        $rma = Rma::byId($rmaId);
        if ($iban === '' || !BankTransferInstructions::validIban($iban) || !$order || !self::paidBackByHand($order) || !$rma || (int)$rma['order_id'] !== $orderId) return false;
        $sourced = Db::hasColumn('rma_requests', 'iban_source');
        Db::get()->prepare('UPDATE rma_requests SET refund_iban = ?' . ($sourced ? ', iban_source = ?, iban_confirmed_at = ?, iban_token = NULL' : '') . ', updated_at = ' . Db::now() . '
            WHERE id = ? AND store_id = ?')->execute(array_merge([$iban], $sourced ? [self::SOURCE_ADMIN, gmdate('Y-m-d H:i:s')] : [], [$rmaId, StoreContext::current()->id()]));
        AuditLog::log('rma_refund_iban', $rmaId, null, null, "Refund IBAN entered by {$actor}: " . self::maskIban($iban));
        return true;
    }

    /** What the return's item refunds awaiting their payout pay (0: none awaits). */
    public static function awaitingForRma(int $rmaId): int {
        $stmt = Db::get()->prepare("SELECT COALESCE(SUM(r.amount), 0) FROM order_refunds r JOIN orders o ON o.id = r.order_id
            WHERE r.rma_id = :rma AND r.store_id = :store AND r.status = 'pending' AND (o.payment_id IS NULL OR o.payment_id = '')");
        $stmt->execute([':rma' => $rmaId, ':store' => StoreContext::current()->id()]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * The admin sent the item refund's money ($note: how, e.g. the bank reference): completed, the payment settled, the
     * customer told. False when it is not a pending refund of this order paid back by hand (a double click: done already).
     */
    public static function confirm(int $orderId, int $refundId, string $actor, string $note): bool {
        $note = trim($note);
        if ($note === '') return false;
        // R66 (review round 26, low): the refund, its audit entry, the payment's settlement and the erased IBAN in one
        // transaction. Was: the refund committed first, so a failure after it (a deadlock settling the payment) left it
        // paid out with the payment still "Paid" and nothing to click again; the customer's e-mail went before both.
        $done = self::pendingRefundWithin($orderId, $refundId, static function (array $order, array $refund) use ($orderId, $refundId, $actor, $note): ?bool {
            // R68 (review round 27, low L6): not to an IBAN from the public withdrawal form the customer has not confirmed
            // through the e-mailed link (anyone knowing the order number and e-mail could have typed it).
            $rma = Rma::byId((int)$refund['rma_id']);
            if ($rma !== null && (string)($rma['refund_iban'] ?? '') !== '' && !self::ibanUsable($rma)) return null;
            if (!Rma::completeRefund($refundId, 'manual-admin')) return null;
            AuditLog::log('order_refund', $orderId, 'pending', 'succeeded', 'Item refund of ' . AuditLogLabels::amount((int)$refund['amount'], (string)($order['currency'] ?? 'eur'))
                . " paid out by hand by {$actor}: " . self::maskIbansIn($note));
            $closed = PaymentService::settleManualItemRefundWithin($orderId, $actor);
            self::forgetErasedIban((int)$refund['rma_id']);
            return $closed;
        });
        if ($done === null) return false;
        [$closed, $refund] = $done;
        if ($closed) PaymentService::closeRefundedOrder($orderId, 'Returns refunded by hand');
        PaymentService::mailManualItemRefund($orderId, (int)$refund['amount'], (int)$refund['credit_note_id']);
        return true;
    }

    /**
     * Runs $work(order, refund) in a transaction holding the order's lock, when $refundId is a pending item refund of
     * this order paid back by hand (read again under the lock: a double click finds it done). A deadlock is retried.
     * @param callable(array, array): ?bool $work null: nothing done (rolled back)
     * @return array{0: bool, 1: array}|null [$work's result, the refund] or null
     */
    private static function pendingRefundWithin(int $orderId, int $refundId, callable $work): ?array {
        $db = Db::get();
        if ($db->inTransaction()) throw new LogicException('ManualRefundPayout runs in its own transaction');
        for ($attempt = 1; ; $attempt++) {
            $db->beginTransaction();
            try {
                Orders::lockWithin($orderId);
                $order = Orders::byId($orderId);
                $refund = Rma::refundById($refundId);
                $result = $order && self::paidBackByHand($order) && $refund && (int)$refund['order_id'] === $orderId && $refund['status'] === 'pending'
                    ? $work($order, $refund) : null;
                if ($result === null) {
                    $db->rollBack();
                    return null;
                }
                $db->commit();
                return [$result, $refund];
            } catch (Throwable $e) {
                if (Db::transactionOpen($db)) $db->rollBack();
                if ($attempt >= 3 || !Db::deadlocked($e)) throw $e;
                usleep(random_int(5_000, 40_000) * $attempt);
            }
        }
    }

    /**
     * R66 (review round 26, medium 9): the admin will not send this payout (the transfer came back, "Refunded" was a
     * wrong click; $note says why). The item refund fails as a declined provider refund does (Rma::failRefund()): its
     * credit note is reversed and the returned units count as not refunded, so the return offers "Refunded" again. The
     * customer is not e-mailed. Was: no way out but a false "Payout sent", which e-mailed the customer that money was sent.
     * False when it is not a pending refund of this order paid back by hand, or the note is missing.
     */
    public static function cancel(int $orderId, int $refundId, string $actor, string $note): bool {
        $note = trim($note);
        if ($note === '') return false;
        // R68 (review round 27, medium M7c): the IBAN an erasure kept stays: the return is open again and its refund owed.
        return self::pendingRefundWithin($orderId, $refundId, static function (array $order, array $refund) use ($refundId, $actor, $note): ?bool {
            return Rma::failRefund($refundId, "Payout of item refund #{$refundId} cancelled by {$actor}: " . self::maskIbansIn($note)) ? true : null;
        }) !== null;
    }

    /**
     * R66: the IBAN an erasure kept for a payout still owed (GdprService) goes once nothing of the return awaits one.
     * Others stay for the retention period of closed returns (data-retention.json rma_requests_text).
     * R68 (review round 27, medium M7c + low L2): once the return can no longer lead to a payout — refunded (paid out or
     * closed without payout) or rejected, with no payout pending — and by the erasure's own flag (rma_requests.erased_at).
     * Was: on any payout confirm or cancel (a cancelled payout is owed again: its IBAN went), and only for a return whose
     * reason carried the erasure marker (a withdrawal's return of an erased guest kept it for good).
     */
    public static function forgetErasedIban(int $rmaId): void {
        if ($rmaId <= 0) return;
        $flagged = Db::hasColumn('rma_requests', 'erased_at');
        Db::get()->prepare("UPDATE rma_requests SET refund_iban = NULL WHERE id = :rma AND store_id = :store AND refund_iban IS NOT NULL
            AND " . ($flagged ? 'erased_at IS NOT NULL' : 'reason LIKE :erased') . " AND status IN ('refunded', 'rejected')
            AND NOT EXISTS (SELECT 1 FROM order_refunds r WHERE r.rma_id = rma_requests.id AND r.status = 'pending')")
            ->execute([':rma' => $rmaId, ':store' => StoreContext::current()->id()] + ($flagged ? [] : [':erased' => GdprService::ERASURE_MARKER_PREFIX . '%']));
    }
}
