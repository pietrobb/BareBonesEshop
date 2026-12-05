#!/bin/bash
# R76 #8 (stale tab): INST=sq|my|ma ./invstale.sh [lang]
set -e; cd "$(dirname "$0")"; INST=${INST:-sq}; export INST TMPDIR=$(cd ../tmp && pwd)
B=$(php mkmoney.php ../app-$INST inv-open st$RANDOM@example.test 2>&1 | tail -1); echo "$B"; ID=$(echo $B | awk '{print $2}')
R=$(php -r 'chdir($argv[1]); require "src/autoload.php"; Bootstrap::initStoreContext("/","","default"); $u=[]; foreach(Orders::items((int)$argv[2]) as $it) $u[(int)$it["id"]]=(int)$it["quantity"]; echo Rma::create((int)$argv[2], null, "all back", $u, "")[1];' ../app-$INST $ID)
node invstale.js $ID $R ${1:-en}
php q.php "select status,amount,idempotency_key from payment_transactions where order_id=$ID" "select status,payment_status from orders where id=$ID" "select amount,status,payment_reference from order_refunds where order_id=$ID"
