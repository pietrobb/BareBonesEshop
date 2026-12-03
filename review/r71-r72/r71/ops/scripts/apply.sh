#!/bin/bash
# apply.sh <N e.g. v212-sqliteA> <tag> <port>: old updater applies the signed package, then checks + smoke
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/ops
N=$1; T=$2; PORT=$3; SH=$W/upd/shop-$N
cd $SH
export BBE_INSTALLED_ROOT=$SH
php cli/update.php check --package=$W/upd/pkg-$T > $W/out/check-$N.log 2>&1; echo "check exit $?"; grep -E "BLOCK|modified|conflict|Ready" $W/out/check-$N.log | head
php cli/update.php apply --package=$W/upd/pkg-$T > $W/out/apply-$N.log 2>&1; echo "apply exit $?"; grep -cE "\[OK\]" $W/out/apply-$N.log; grep -E "FAIL|ERROR|Updated to|Applied|WARN|Rolled" $W/out/apply-$N.log | head
unset BBE_INSTALLED_ROOT
php cli/migrate.php 2>&1 | tail -1
php cli/setup.php doctor --json > $W/out/doctor-$N.json 2>/dev/null; php -r '$d=json_decode(file_get_contents("'$W'/out/doctor-'$N'.json"),true); foreach($d["checks"]??[] as $c) if(in_array($c["status"],["fail","warn"])) echo "  doctor ",$c["status"]," ",$c["name"],": ",substr($c["message"],0,220),"\n";'
php -r 'require "src/autoload.php"; $d=Db::get(); foreach(["orders","invoices","credit_notes","rma_requests","order_refunds","shipments","oss_threshold_activations","sales_daily"] as $t){ try{echo "$t=",$d->query("SELECT COUNT(*) FROM $t")->fetchColumn()," ";}catch(Throwable $e){echo "$t=? ";}} echo "\n";'
cat VERSION 2>/dev/null; echo
