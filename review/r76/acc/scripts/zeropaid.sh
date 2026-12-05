#!/bin/bash
# R76 NEW (LOW, sibling of R75 #8): an unpaid invoice order whose goods all came back and were credited owes nothing; Awaiting payments
# no longer lists it, but the order page's "Change payment -> Paid" with the amount left empty books Paid 0,00 € (digital_fulfill queued),
# while "0" is refused with "leave the field empty for the full order total". INST=sq|my|ma ./zeropaid.sh [lang]
set -e; cd "$(dirname "$0")"; INST=${INST:-sq}; export INST TMPDIR=$(cd ../tmp && pwd); LG=${1:-en}
B=$(php mkmoney.php ../app-$INST inv-open zp$RANDOM@example.test 2>&1 | tail -1); echo "$B"; ID=$(echo $B | awk '{print $2}')
R=$(php -r 'chdir($argv[1]); require "src/autoload.php"; Bootstrap::initStoreContext("/","","default"); $u=[]; foreach(Orders::items((int)$argv[2]) as $it) $u[(int)$it["id"]]=(int)$it["quantity"]; echo Rma::create((int)$argv[2], null, "all back", $u, "")[1];' ../app-$INST $ID)
for bt in Approve Received Refunded; do node fsub2.js "/admin.php?p=rma&lang=$LG" "form:has(input[name=rma_id][value=\"$R\"])" "$([ "$bt" = Received ] && echo '{"disposition":"restock"}' || echo '{}')" | grep FLASH; done
echo "--- amount 0:"; node fsub2.js "/admin.php?p=order&id=$ID&lang=$LG" 'form[action$="action=payment_transition"]' '{"new_payment_status":"paid","amount":"0","note":"x"}' | grep FLASH
echo "--- amount empty:"; node fsub2.js "/admin.php?p=order&id=$ID&lang=$LG" 'form[action$="action=payment_transition"]' '{"new_payment_status":"paid","note":"x"}' | grep FLASH
php q.php "select status,amount,idempotency_key from payment_transactions where order_id=$ID" "select status,payment_status from orders where id=$ID"
grep -l "\"order_id\": *$ID[,}]" ../barebones-e2e-$INST/jobs/pending/* 2>/dev/null | xargs -r grep -ho '"type": *"[a-z_]*"' | sort | uniq -c
