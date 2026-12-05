#!/bin/bash
# R71 #18 UI re-check (R74): withdrawal panel through approve/received/refunded/payout, payout storno labels, settled panel.
# INST=sq|my|ma ./r71-18.sh   (creates its own delivered, paid order of 2+1 units)
set -e; cd "$(dirname "$0")"; A=$(cd ..; pwd); INST=${INST:-sq}; export INST
php $A/app-$INST/tests/e2e/reset-rate-limits.php >/dev/null
EM=r7118$RANDOM@example.test; IB=SK3112000000198742637541
P1=$(php q.php 'select min(id) from products where weight_g < 3000 and stock > 5' | tail -1); P2=$(php q.php "select min(id) from products where weight_g < 3000 and stock > 5 and id > $P1" | tail -1)
OUT=$(php mkorder.php $A/app-$INST $EM "$P1:2,$P2:1" bank_transfer delivered 2>/dev/null); echo "$OUT"; ID=$(echo "$OUT" | awk '{print $2}'); ON=$(echo "$OUT" | awk '{print $3}')
link() { F=$(ls -t $(grep -l "$ON" $A/barebones-e2e-$INST/logs/emails/*) | xargs grep -l "refund-account" | head -1); python3 mlink.py "$F" refund-account | grep -v ')' | tail -1; }
rma() { for bt in "$@"; do node fsub2.js '/admin.php?p=rma&lang=en' "form:has(button:has-text(\"$bt\"))" "$([ "$bt" = Received ] && echo '{"disposition":"restock"}' || echo '{}')" | grep FLASH; done; }
panel() { echo "--- $1"; LANGQ='&lang=en' node wdpanel.js $ID > $A/tmp/panel.out; grep -v "^$" $A/tmp/panel.out | head -${2:-20}; }
SUBMIT=$IB node wdiban.js "$ON" "$EM" 'SK00 1234' 1 | grep RESULT | cut -c1-80
node ibanlink.js "$(link)" $IB | grep AFTER | cut -c1-80
rma Approve; panel approved 9; rma Received; panel received 9; rma Refunded; panel 'refunded, payout pending' 9
node fsub2.js "/admin.php?p=order&id=$ID&lang=en" 'form[action$="action=refund_payout"]' '{"note":"VS 1"}' | grep FLASH; panel 'payout confirmed' 9
node wdall.js "$ON" "$EM" $IB | tail -1 | cut -c1-80; node ibanlink.js "$(link)" $IB | grep AFTER | cut -c1-80
rma Approve Received Refunded
node fsub2.js "/admin.php?p=order&id=$ID&lang=en" 'form[action$="action=refund_payout_cancel"]' '{"note":"storno"}' | grep FLASH; panel 'payout cancelled (storno)' 30
rma Refunded; node fsub2.js "/admin.php?p=order&id=$ID&lang=en" 'form[action$="action=refund_payout"]' '{"note":"VS 2"}' | grep FLASH; panel 'all settled' 30
