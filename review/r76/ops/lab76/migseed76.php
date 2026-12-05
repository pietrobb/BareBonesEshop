<?php
// php migseed76.php <tree> seed|show : crafts pre-R74 rows that migration 20261205090000 repairs (schema/SQL coverage on
// every engine, not the data semantics): U1 a customer's return of delivered COD goods credited against the debt
// ('unpaid-invoice', succeeded) -> reopened as a pending payout; U3 the shop's return of a refused parcel -> unchanged;
// U4 a customer's return larger than the door cash -> unchanged.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php'; require __DIR__ . '/../lab75/common.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get();
$f = __DIR__ . '/migseed76-' . md5($root) . '.json';
if ($argv[2] === 'seed') {
    $db->prepare("INSERT INTO customers (store_id, email, password_hash, name, status) VALUES ('default', ?, '!x!', 'Mig', 'active')")->execute(['mig-' . bin2hex(random_bytes(3)) . '@example.test']);
    $cid = (int)$db->lastInsertId();
    $mk = function (string $tag, string $tracking, int $cash, ?int $customer, int $amount) use ($db) {
        $oid = r75_codOrder("mig-$tag-" . bin2hex(random_bytes(2)) . '@example.test');
        $it = Orders::items($oid)[0];
        $db->prepare("UPDATE orders SET status = 'cancelled', payment_status = 'pending' WHERE id = ?")->execute([$oid]);
        $db->prepare("INSERT INTO shipments (order_id, store_id, idempotency_key, status, tracking_status, cod_amount, carrier, tracking_number) VALUES (?, 'default', ?, 'shipped', ?, ?, 'gls', ?)")
            ->execute([$oid, "mig-$tag-$oid", $tracking, $cash, "T$oid"]);
        $sid = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO shipment_items (shipment_id, order_item_id, sku, quantity) VALUES (?, ?, ?, 1)")->execute([$sid, (int)$it['id'], $it['sku']]);
        if ($tracking === 'failed') { // the order also had a delivered parcel collecting cash (else not selected)
            $db->prepare("INSERT INTO shipments (order_id, store_id, idempotency_key, status, tracking_status, cod_amount, carrier, tracking_number) VALUES (?, 'default', ?, 'shipped', 'delivered', 100, 'gls', ?)")
                ->execute([$oid, "mig-$tag-d-$oid", "TD$oid"]);
        }
        $db->prepare("INSERT INTO rma_requests (rma_number, order_id, store_id, customer_id, status, reason) VALUES (?, ?, 'default', ?, 'refunded', 'mig')")->execute(["RMA-MIG-$tag-$oid", $oid, $customer]);
        $rma = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO rma_items (rma_id, order_item_id, quantity, refunded_quantity) VALUES (?, ?, 1, 1)")->execute([$rma, (int)$it['id']]);
        $ri = (int)$db->lastInsertId();
        $cn = 900000 + $oid; // credit note id (an invoices row in this schema; not read by the migration)
        $db->prepare("INSERT INTO order_refunds (order_id, store_id, rma_id, credit_note_id, amount, currency, idempotency_key, status, payment_reference) VALUES (?, 'default', ?, ?, ?, 'eur', ?, 'succeeded', 'unpaid-invoice')")
            ->execute([$oid, $rma, $cn, $amount, "mig-$tag-$oid"]);
        $rf = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO credit_note_items (credit_note_id, refund_id, order_item_id, rma_item_id, sku, name, quantity, unit_gross, gross, net, vat, rate_basis_points) VALUES (?, ?, ?, ?, ?, 'x', 1, ?, ?, ?, 0, 0)")
            ->execute([$cn, $rf, (int)$it['id'], $ri, $it['sku'], $amount, $amount, $amount]);
        return $oid;
    };
    $ids = ['U1' => $mk('U1', 'delivered', 5000, $cid, 4000), 'U3' => $mk('U3', 'failed', 5000, null, 4000), 'U4' => $mk('U4', 'delivered', 3000, $cid, 4000)];
    file_put_contents($f, json_encode($ids));
    echo "seeded ", json_encode($ids), "\n";
    exit;
}
$ids = json_decode((string)file_get_contents($f), true);
$out = [];
foreach ($ids as $k => $oid) {
    $r = $db->query("SELECT r.status, COALESCE(r.payment_reference, '-') ref, q.status rs, i.refunded_quantity rq FROM order_refunds r JOIN rma_requests q ON q.id = r.rma_id JOIN rma_items i ON i.rma_id = q.id WHERE r.order_id = $oid")->fetch(PDO::FETCH_ASSOC);
    $out[] = "$k:" . implode('/', $r);
}
$m = $db->query("SELECT COUNT(*) FROM schema_migrations WHERE name LIKE '20261205090000%'")->fetchColumn();
echo implode(' ', $out), " | sales_daily_changes=", $db->query('SELECT COUNT(*) FROM sales_daily_changes')->fetchColumn(), " | migration recorded=$m\n";
