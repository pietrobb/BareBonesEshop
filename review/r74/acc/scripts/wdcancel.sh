#!/bin/bash
# NEW finding: withdrawal before shipping (paid by bank transfer), merchant cancels the order as the panel says ("do not ship"),
# customer then opens the e-mailed IBAN link -> "link no longer valid"; the admin panel reads "settled" (green) while the
# 329,80 EUR is still held (payment Paid, refund.manual_required). INST=sq|my|ma ./wdcancel.sh
set -e; cd "$(dirname "$0")"; A=$(cd ..; pwd); INST=${INST:-sq}; export INST
php $A/app-$INST/tests/e2e/reset-rate-limits.php >/dev/null
EM=wdcancel$RANDOM@example.test
OUT=$(php mkorder.php $A/app-$INST $EM "$(INST=$INST php q.php 'select min(id) from products where weight_g < 2000 and stock > 5' | tail -1):1" bank_transfer paid 2>/dev/null); echo "$OUT"
ID=$(echo "$OUT" | awk '{print $2}'); ON=$(echo "$OUT" | awk '{print $3}')
node wdall.js "$ON" "$EM" SK3112000000198742637541 | tail -1 | cut -c1-120
node fsub2.js "/admin.php?p=order&id=$ID&lang=en" 'form[action$="action=status"]' '{"new_status":"cancelled"}' | grep FLASH
F=$(grep -l "$ON" $A/barebones-e2e-$INST/logs/emails/* | xargs grep -l "refund-account" | head -1)
U=$(python3 mlink.py "$F" refund-account | grep -v ')' | tail -1); echo "LINK $U"
node -e "const L=require('./lib.js');(async()=>{const b=await L.chromium.launch();const p=await b.newPage();await p.goto(process.argv[1]);console.log('CUSTOMER OPENS LINK:',(await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,200));await b.close();})()" "$U"
LANGQ='&lang=en' node wdpanel.js $ID > ../tmp/wdpanel.out; head -10 ../tmp/wdpanel.out
INST=$INST php q.php "select id,status,payment_status from orders where id=$ID" "select status,amount from payment_transactions where order_id=$ID order by id"
