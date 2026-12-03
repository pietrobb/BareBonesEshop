<?php
// Pending bank-transfer order edited by the admin: is the confirmation resent with the new amount / QR?
require __DIR__ . '/lib50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/rp_tr.db', true);
foreach (['default' => 'SK3112000000198742637541', 'cz' => 'CZ6508000000192000145399'] as $s => $iban) $p["stores.$s.legal.iban"] = $iban;
$stores = r36_stores($p + ['stores.cz.catalog_scope' => 'cz']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
class CapMail implements MailAdapter { public static array $sent = []; public function send(array $m): array { self::$sent[] = $m; return ['status' => 'sent', 'provider_message_id' => 'x' . count(self::$sent)]; } public function adapterId(): string { return 'cap'; } }
MailService::useAdapter(new CapMail());
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
r50_product($db, 'default', 'MUG', 1990, 'eur', [$wh => 50]);
$r = r36_checkout([[(int)$db->query("SELECT id FROM products WHERE sku='MUG'")->fetchColumn(), 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'bank_transfer']);
$oid = (int)$r['order_id']; $before = Orders::byId($oid);
$log = [];
$run = function () use (&$log) { foreach (glob($GLOBALS['r50_jobdir'] . '/pending/*.json') as $f) { $j = json_decode(file_get_contents($f), true); if (($j['type'] ?? '') === 'email_send') { WorkerJobs::handleEmailSend($j['payload'], $j); $log[] = $j['payload']['template']; } unlink($f); } };
$run(); CapMail::$sent = [];
echo "placed total={$before['total']}\n";
$res = ManualOrder::editItems($oid, ManualOrder::parseLines('MUG 3')['lines']);
echo "edit: ", json_encode($res), "\n";
$after = Orders::byId($oid);
echo "after total={$after['total']}\n";
$run();
foreach (CapMail::$sent as $m) {
    preg_match_all('/(\d+[.,]\d{2})\s*(?:&nbsp;|\x{a0}| )?€/u', $m['text'] ?? '', $mm);
    echo "MAIL to={$m['to']} subject={$m['subject']} amounts=", json_encode(array_values(array_unique($mm[1]))), " attachments=", json_encode(array_map(fn($a) => $a['filename'], $m['attachments'] ?? [])), "\n";
    $png = array_values(array_filter($m['attachments'] ?? [], fn($a) => str_starts_with($a['filename'], 'payment-qr')));
}
$bank = BankTransferInstructions::forApi($after);
echo "QR payload for new order: format={$bank['qr_format']} amount={$bank['amount']} payload=", substr($bank['qr_payload'], 0, 40), "\n";
echo "text excerpt: ", substr(preg_replace('/\s+/', ' ', CapMail::$sent[0]['text'] ?? ''), 0, 1500), "\n";
// edit that keeps total: no mail
CapMail::$sent = [];
ManualOrder::editItems($oid, ManualOrder::parseLines('MUG 3')['lines']); $run();
echo "same-total edit mails: ", count(CapMail::$sent), "\n";
