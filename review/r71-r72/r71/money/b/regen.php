<?php
require __DIR__ . '/lib50.php';
[, $driver, $target] = $argv; $db = r50_boot($driver, $target, false);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']); (new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default');
$res = [];
foreach ($db->query("SELECT id, number, credit_snapshot, type FROM invoices ORDER BY id")->fetchAll() as $i) {
    $kind = $i['type'] === 'invoice' ? 'invoice' : (json_decode((string)$i['credit_snapshot'], true)['kind'] ?? 'item');
    try { $p = InvoiceService::regeneratePdf((int)$i['id']); $ok = is_file(InvoiceService::pdfAbsolutePath(InvoiceService::byId((int)$i['id']))) ? 'ok' : 'nofile'; } catch (Throwable $e) { $ok = 'EXC ' . substr($e->getMessage(), 0, 80); }
    $res["$kind $ok"] = ($res["$kind $ok"] ?? 0) + 1;
}
echo json_encode($res), "\n";
