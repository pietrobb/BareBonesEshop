#!/bin/sh
# R73 secA: a manager granted only store "cz" (catalog_scope "default") moderates product reviews that the default store
# (and every other store sharing the catalog) shows: hides a negative approved review, publishes a pending one.
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r73/secA; J=$W/out/czmgr.jar; P=18500
php $W/r72/q.php "insert into product_reviews (product_id, author_name, rating, title, body, status) values (31, 'Jana', 1, 'Broke after a week', 'Do not buy', 'approved')"
php $W/r72/q.php "insert into product_reviews (product_id, author_name, rating, title, body, status) values (31, 'Shill', 5, 'Best ever', 'Buy now', 'pending')"
NEG=$(php $W/r72/q.php "select max(id) id from product_reviews where status='approved'" | grep -o '[0-9]*'); POS=$(php $W/r72/q.php "select max(id) id from product_reviews where status='pending'" | grep -o '[0-9]*')
sh $W/r72/login.sh r73czmgr R73-czmanager-password $J
echo "default store product page before: $(curl -s "http://127.0.0.1:$P/product.php?slug=e2e-oss-mug" | grep -o 'Broke after a week\|Best ever' | sort -u | tr '\n' ' ')"
T=$(sh $W/r72/csrf.sh $J reviews)
curl -s -b $J -c $J -o /dev/null -w "reviews:reject %{http_code}\n" --data-urlencode "csrf_token=$T" --data-urlencode "review_id=$NEG" "http://127.0.0.1:$P/admin.php?p=reviews&action=reject"
T=$(sh $W/r72/csrf.sh $J reviews)
curl -s -b $J -c $J -o /dev/null -w "reviews:approve %{http_code}\n" --data-urlencode "csrf_token=$T" --data-urlencode "review_id=$POS" "http://127.0.0.1:$P/admin.php?p=reviews&action=approve"
php $W/r72/q.php "select id, product_id, status, title from product_reviews where id in ($NEG, $POS)"
echo "default store product page after: $(curl -s "http://127.0.0.1:$P/product.php?slug=e2e-oss-mug" | grep -o 'Broke after a week\|Best ever' | sort -u | tr '\n' ' ')"
