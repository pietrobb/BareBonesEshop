#!/bin/bash
# R76: COD order, parcel 1 (P1x2) delivered (cash at the door), parcel 2 (P2x1) refused (tracking failed).
# Shop's return of the refused P2 -> credited against the debt; return of 1 delivered P1 -> awaits payout; carrier remittance.
# INST=sq|my|ma ./codmix.sh [lang]
set -e; cd "$(dirname "$0")"; INST=${INST:-sq}; export INST TMPDIR=$(cd ../tmp && pwd); LG=${1:-en}
C=$(php mkmoney.php ../app-$INST cod-open cm$RANDOM@example.test 2>&1 | tail -1); echo "$C"; ID=$(echo $C | awk '{print $2}')
echo "--- cancel the rest in the admin"; node fsub2.js "/admin.php?p=order&id=$ID&lang=$LG" 'form[action$="action=status"]' "{\"new_status\":\"${ST:-cancelled}\",\"note\":\"status by admin\"}" | grep -E "FLASH|DIALOG"
php -r 'chdir($argv[1]); require "src/autoload.php"; Bootstrap::initStoreContext("/","","default"); $pdo=Db::get(); $s=$pdo->query("SELECT * FROM shipments WHERE order_id=".(int)$argv[2]." AND COALESCE(tracking_status, CHAR(32))<>CHAR(100,101,108,105,118,101,114,101,100) ORDER BY id DESC")->fetch(PDO::FETCH_ASSOC);
 echo json_encode((new ReflectionMethod(ShippingService::class, "applyShipmentTracking"))->invoke(null, $s, "gls", (string)$s["tracking_number"], "failed", "r76-failed-".$s["id"])), "\n"; $o=Orders::byId((int)$argv[2]); echo "after refused: {$o["status"]} {$o["payment_status"]} debt ".PaymentService::debt($o)." door ".PaymentService::codCollected($o)."\n";' ../app-$INST $ID
mk() { php -r 'chdir($argv[1]); require "src/autoload.php"; Bootstrap::initStoreContext("/","","default"); $its=Orders::items((int)$argv[2]); echo Rma::create((int)$argv[2], null, "r76", [(int)$its[(int)$argv[3]]["id"] => (int)$argv[4]], "SK3112000000198742637541")[1];' ../app-$INST $ID $1 $2; }
if [ "$MIX" = 1 ]; then RM=$(php -r 'chdir($argv[1]); require "src/autoload.php"; Bootstrap::initStoreContext("/","","default"); $its=Orders::items((int)$argv[2]); $r=Rma::create((int)$argv[2], null, "r76", [(int)$its[0]["id"] => 1, (int)$its[1]["id"] => 1], "SK3112000000198742637541"); echo $r[1] ?? $r[2];' ../app-$INST $ID); echo "one return of P1x1 + refused P2x1: rma $RM"; node rmaui.js $RM $LG
else
R2=$(mk 1 1); echo "shop return of refused P2x1: rma $R2"; node rmaui.js $R2 $LG
R1=$(mk 0 1); echo "return of delivered P1x1: rma $R1"; node rmaui.js $R1 $LG
fi
php q.php "select id,amount,status,payment_reference,rma_id from order_refunds where order_id=$ID"
php -r 'chdir($argv[1]); require "src/autoload.php"; Bootstrap::initStoreContext("/","","default"); $o=Orders::byId((int)$argv[2]); echo "now: {$o["status"]} {$o["payment_status"]} debt ".PaymentService::debt($o)." owedAfterCancel ".PaymentService::owedAfterCancel($o)." door ".PaymentService::codCollected($o)."\n";' ../app-$INST $ID
node page.js "/admin.php?p=order&id=$ID&lang=$LG" | grep -iE -A2 "payment status|awaiting payout|refunds awaiting" | head -20; node forms.js $ID
DOOR=$(php q.php "select cod_amount from shipments where order_id=$ID and tracking_status='delivered'" | tail -1); DA=$(python3 -c "print('%d,%02d' % divmod($DOOR,100))")
node fsub2.js "/admin.php?p=order&id=$ID&lang=$LG" 'form[action$="action=payment_transition"]' "{\"new_payment_status\":\"paid\",\"amount\":\"$DA\",\"note\":\"carrier remittance\"}" | grep FLASH
php q.php "select status,amount,idempotency_key from payment_transactions where order_id=$ID" "select status,payment_status from orders where id=$ID"
node page.js "/admin.php?p=awaiting_payment&lang=$LG" | grep -c "$(echo $C | awk '{print $3}')" || true
