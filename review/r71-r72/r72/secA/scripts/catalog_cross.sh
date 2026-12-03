#!/bin/sh
# Repro: a manager granted only the "cz" store (catalog_scope "default", shared with the default store) archives and
# reprices products the default store sells, through Admin -> Products bulk actions in its own store.
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r72/secA; J=$W/out/czmgr.jar; P=18500
$W/scripts/login.sh r72czmgr R72-czmanager-password $J
ID=$(php $W/scripts/q.php "select id from products where store_id='default' and status='active' order by id desc limit 1" | grep -o '[0-9]*')
echo "before: $(php $W/scripts/q.php "select id, store_id, price, status from products where id=$ID")"
curl -s -b $J "http://127.0.0.1:$P/admin.php?p=products&store=default" -o /dev/null -w "cz manager opening the default store: %{http_code}\n"
T=$($W/scripts/csrf.sh $J products)
curl -s -b $J -c $J -o /dev/null -w "bulk price %{http_code}\n" --data-urlencode "csrf_token=$T" --data-urlencode "bulk_action=$1" --data-urlencode "product_ids[]=$ID" "http://127.0.0.1:$P/admin.php?p=products&action=bulk"
echo "after:  $(php $W/scripts/q.php "select id, store_id, price, status from products where id=$ID")"
curl -s "http://127.0.0.1:$P/?page=search&q=x" -o /dev/null
