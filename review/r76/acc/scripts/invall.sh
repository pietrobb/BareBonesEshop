#!/bin/bash
# R75 NEW (LOW-MEDIUM): an unpaid purchase-on-invoice order whose goods all came back and were credited (admin Return →
# Approve / Received / Refunded) stays in Awaiting payments at 0,00 € with "Mark as paid"; the Refunded flash says the
# whole amount "awaits its payout" (nothing was paid); "Mark as paid" books Paid 0,00 € ("fulfilment has started").
# INST=sq|my|ma ./invall.sh
set -e; cd "$(dirname "$0")"; INST=${INST:-sq}; export INST TMPDIR=$(cd ../tmp && pwd)
B=$(php mkmoney.php ../app-$INST inv-open mo$RANDOM@example.test 2>&1 | tail -1); echo "$B"; ID=$(echo $B | awk '{print $2}'); ON=$(echo $B | awk '{print $3}')
R=$(php -r 'chdir($argv[1]); require "src/autoload.php"; Bootstrap::initStoreContext("/","","default"); $u=[]; foreach(Orders::items((int)$argv[2]) as $it) $u[(int)$it["id"]]=(int)$it["quantity"]; echo Rma::create((int)$argv[2], null, "all back", $u, "")[1];' ../app-$INST $ID)
for bt in Approve Received Refunded; do node fsub2.js '/admin.php?p=rma&lang=en' "form:has(input[name=rma_id][value=\"$R\"]):has(button:has-text(\"$bt\"))" "$([ "$bt" = Received ] && echo '{"disposition":"restock"}' || echo '{}')" | grep FLASH; done
php q.php "select amount,status,payment_reference from order_refunds where order_id=$ID"
echo "--- Awaiting payments:"; node page.js "/admin.php?p=awaiting_payment&lang=en" | grep -A1 "$ON"
node fsub2.js "/admin.php?p=awaiting_payment&lang=en" "form:has(input[value=\"$ID\"]):has(button:has-text(\"Mark as paid\"))" '{}' | grep -E "FLASH"
php q.php "select status,amount,idempotency_key from payment_transactions where order_id=$ID" "select status,payment_status from orders where id=$ID"
