#!/bin/bash
# R71 #18 re-check (stale withdrawal panel, payout storno listed as a plain credit note). INST=sk|my, ORDER id 1 = a delivered,
# paid, invoiced order with 2+1 units (see order.js / fsub2.js calls in the report). Prints the order's withdrawal panel and invoices.
set -e; cd "$(dirname "$0")"; ON=${ORDER_NUMBER:?}; EM=${EMAIL:?}
SUBMIT='SK3112000000198742637541' node wdiban.js "$ON" "$EM" 'SK00 1234' 1          # withdraw 1 of 2 units (IBAN error first)
for b in Schváliť Prijaté Refundované; do node fsub2.js '/admin.php?p=rma' "form:has(button:has-text(\"$b\"))" "$([ $b = Prijaté ] && echo '{"disposition":"restock"}' || echo '{}')" | grep FLASH; done
# confirm the IBAN through the e-mailed link (ibanlink.js URL IBAN), then:
node fsub2.js '/admin.php?p=order&id=1' 'form[action$="action=refund_payout"]' '{"note":"VS 1"}' | grep FLASH
node wdall.js "$ON" "$EM" 'SK3112000000198742637541'                                 # withdraw the rest
for b in Schváliť Prijaté Refundované; do node fsub2.js '/admin.php?p=rma' "form:has(button:has-text(\"$b\"))" "$([ $b = Prijaté ] && echo '{"disposition":"restock"}' || echo '{}')" | grep FLASH; done
node fsub2.js '/admin.php?p=order&id=1' 'form[action$="action=refund_payout_cancel"]' '{"note":"storno"}' | grep FLASH
N=12000 node adm.js '/admin.php?p=order&id=1' | awk '/^Odstúpenie od zmluvy/{g=1} /^Zásielky/{g=0} g; /^Faktúry/{h=1} h'
