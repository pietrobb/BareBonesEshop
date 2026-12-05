#!/bin/bash
# R75 NEW (LOW): admin payment messages call what the order owes "the order total"; the manual refund form is pre-filled with
# the whole balance, not the overpayment flagged. Invoice order of P1x2+P2x2, P2x2 returned and credited on the unpaid invoice.
# 1) "Paid" 195,74 €: "Recorded 195,74 €, 153,76 € more than the order total 41,98 €" (the page shows Total 195,74 €);
# 2) "Record manual refund" pre-filled 195,74 € (the overpayment is 153,76 €); 3) COD order, parcel 1 delivered (cash at the door),
# parcel 2 on its way: 41,98 € recorded -> "less than the order total 118,86 €": the door cash is shown nowhere on the page.
set -e; cd "$(dirname "$0")"; INST=${INST:-sq}; export INST TMPDIR=$(cd ../tmp && pwd)
B=$(php mkmoney.php ../app-$INST inv-return mo$RANDOM@example.test 2>&1 | tail -1); echo "$B"; ID=$(echo $B | awk '{print $2}')
TOTAL=$(php q.php "select total from orders where id=$ID" | tail -1); AMT=$(python3 -c "print('%d,%02d' % divmod($TOTAL,100))")
node fsub2.js "/admin.php?p=order&id=$ID&lang=en" 'form[action$="action=payment_transition"]' "{\"new_payment_status\":\"paid\",\"amount\":\"$AMT\",\"note\":\"paid the original invoice\"}" | grep FLASH
node forms.js $ID
C=$(php mkmoney.php ../app-$INST cod-open mc$RANDOM@example.test 2>&1 | tail -1); echo "$C"; CID=$(echo $C | awk '{print $2}')
DOOR=$(php q.php "select cod_amount from shipments where order_id=$CID and tracking_status='delivered'" | tail -1); DA=$(python3 -c "print('%d,%02d' % divmod($DOOR,100))")
node fsub2.js "/admin.php?p=order&id=$CID&lang=en" 'form[action$="action=payment_transition"]' "{\"new_payment_status\":\"paid\",\"amount\":\"$DA\",\"note\":\"carrier remittance parcel 1\"}" | grep FLASH
node page.js "/admin.php?p=order&id=$CID&lang=en" | sed -n '/^Payment status/p'
