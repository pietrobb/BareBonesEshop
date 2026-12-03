#!/bin/bash
# run.sh <tag> <sqlite|mysql> <A|B|C> <port>: full upgrade scenario with old updater, logs to out/run-<N>.log
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/ops
T=$1; D=$2; V=$3; PORT=$4; N=${T//./}-$D$V; SH=$W/upd/shop-$N
{
echo "=== $N"
$W/scripts/updsetup.sh $T $D $V 2>&1 | tail -3
sed -i "s#127.0.0.1:18621#127.0.0.1:$PORT#" $SH/config.php
mkdir -p $SH/cache
if [ $V = C ] || [ $V = D ]; then php $W/scripts/admin212.php $SH; fi
if [ $V = D ]; then php -r '$f=$argv[1]; $j=json_decode(file_get_contents($f),true); $j["stores"]["default"]["currency"]="CZK"; file_put_contents($f,json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)); echo "default currency -> CZK\n";' $(dirname $SH)/priv-barebones-e2e-$N/stores.json; fi
(cd $SH && exec php -S 127.0.0.1:$PORT router.php > $W/tmp/srv-$N-pre.log 2>&1) & SP=$!; sleep 1
node $W/scripts/smoke.js http://127.0.0.1:$PORT $W/upd/state-$N.json SK,CZ,DE 2>&1 | grep -E "order |SMOKE|BAD"
kill $SP; wait $SP 2>/dev/null
php $W/scripts/seedpaid.php $SH
php $W/scripts/seedmore.php $SH
if [ $V = B ]; then
  cp $W/upd/shipping.json.edited-b $SH/shipping.json
  (cd $SH && BBE_INSTALLED_ROOT=$SH php cli/update.php check --package=$W/upd/pkg-$T 2>&1 | grep -iE "shipping|conflict|Ready" | head -5)
  cp $SH/shipping.json $W/upd/shipping.json.edited-$N
  cp $W/rel/$T/shipping.json $SH/shipping.json
fi
$W/scripts/apply.sh $N $T $PORT
if [ $V = B ]; then (cd $SH && php cli/setup.php shipping-import --from=$W/upd/shipping.json.edited-$N 2>&1 | tail -12); fi
(cd $SH && exec php -S 127.0.0.1:$PORT router.php > $W/tmp/srv-$N-post.log 2>&1) & SP=$!; sleep 1
node $W/scripts/smoke.js http://127.0.0.1:$PORT $W/upd/state-$N.json SK,DE admin 2>&1 | grep -E "order |SMOKE|BAD|EXC"
kill $SP; wait $SP 2>/dev/null
grep -iE "fatal|warning:|uncaught" $W/tmp/srv-$N-post.log | head -3
} > $W/out/run-$N.log 2>&1
tail -1 $W/out/run-$N.log; grep -E "apply exit|SMOKE" $W/out/run-$N.log | tr '\n' ' '; echo
