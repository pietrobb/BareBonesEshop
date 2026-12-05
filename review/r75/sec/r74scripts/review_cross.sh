#!/bin/bash
# R73 #10 re-check: a manager granted only store "cz" (catalog_scope "default") moderates reviews of the shared catalog.
. "$(dirname "$0")/lib.sh"
DB=$W/tmp/barebones-e2e-a/db/shop.sqlite; q() { php $W/scripts/q.php $DB "$1"; }
J=$W/out/czmgr.jar
PID=$(q "select id from products where store_id='default' and status='active' order by id limit 1" | grep -o '[0-9]*')
q "delete from product_reviews where title like 'R74 %'" >/dev/null
q "insert into product_reviews (product_id, author_name, rating, title, body, status) values ($PID, 'Jana', 1, 'R74 negative', 'Do not buy', 'approved')" >/dev/null
q "insert into product_reviews (product_id, author_name, rating, title, body, status) values ($PID, 'Shill', 5, 'R74 shill', 'Buy now', 'pending')" >/dev/null
NEG=$(q "select id from product_reviews where title='R74 negative'" | grep -o '[0-9]*'); POS=$(q "select id from product_reviews where title='R74 shill'" | grep -o '[0-9]*')
login $J r74czmgr R74-czmanager-password
curl -s -c $J -b $J -o /dev/null -w "switch to cz: %{http_code}\n" "$B?p=reviews&store=cz"
for a in "reject $NEG" "approve $POS"; do set -- $a
  T=$(csrf $J reviews); curl -s -b $J -c $J -o /dev/null -w "reviews:$1 %{http_code}\n" --data-urlencode "csrf_token=$T" --data-urlencode "review_id=$2" "$B?p=reviews&action=$1"
  flash $J reviews; done
q "select id, status, title from product_reviews where id in ($NEG, $POS)"
# control: the same manager on a store-only setup (grant every store) can moderate
php $W/scripts/mkadmin.php $W/shop r74allmgr R74-allmanager-password manager default cz pl hu de us >/dev/null
A=$W/out/allmgr.jar; login $A r74allmgr R74-allmanager-password
T=$(csrf $A reviews); curl -s -b $A -c $A -o /dev/null -w "control (every store) reviews:reject %{http_code}\n" --data-urlencode "csrf_token=$T" --data-urlencode "review_id=$NEG" "$B?p=reviews&action=reject"
q "select id, status from product_reviews where id=$NEG"
