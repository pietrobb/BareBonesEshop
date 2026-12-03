#!/bin/bash
# fail.sh <tag> <sqlite|mysql> <port>: old updater applies a package whose last migration throws; rollback must leave a working old shop
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/ops
T=$1; D=$2; PORT=$3; N=${T//./}-${D}F; SH=$W/upd/shop-$N
{
$W/scripts/updsetup.sh $T $D F 2>&1 | tail -1
sed -i "s#127.0.0.1:18621#127.0.0.1:$PORT#" $SH/config.php; mkdir -p $SH/cache
cd $SH; php -r 'require "src/autoload.php"; echo "migrations before: ", Db::get()->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn(), "\n";' 2>&1 | tail -1
(find . -type f -not -path './cache/*' | sort | xargs sha256sum) > $W/tmp/tree-$N-pre.txt
BBE_INSTALLED_ROOT=$SH php cli/update.php apply --package=$W/upd/pkgfail-$T > $W/out/applyfail-$N.log 2>&1; echo "apply exit $?"
grep -E "FAIL|ERROR|Roll|roll|restor|Fatal|undefined|not found" $W/out/applyfail-$N.log | head -12
ls src/PathPattern.php 2>&1 | tail -1; ls -a | grep -i maint
(find . -type f -not -path './cache/*' | sort | xargs sha256sum) > $W/tmp/tree-$N-post.txt; echo "tree diff lines: $(diff $W/tmp/tree-$N-pre.txt $W/tmp/tree-$N-post.txt | grep -c '^[<>]')"; diff $W/tmp/tree-$N-pre.txt $W/tmp/tree-$N-post.txt | head -5
php -r 'require "src/autoload.php"; $d=Db::get(); echo "migrations after: ", $d->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn(); try { $d->query("SELECT 1 FROM r63_probe"); echo " r63_probe EXISTS"; } catch (Throwable $e) { echo " r63_probe absent"; } try { $d->query("SELECT 1 FROM sales_daily"); echo " sales_daily EXISTS"; } catch (Throwable $e) { echo " sales_daily absent"; } echo "\n";' 2>&1 | tail -1
(exec php -S 127.0.0.1:$PORT router.php > $W/tmp/srv-$N.log 2>&1) & SP=$!; sleep 1
node $W/scripts/smoke.js http://127.0.0.1:$PORT $W/upd/state-$N.json SK admin 2>&1 | grep -E "order |SMOKE|BAD|EXC"
kill $SP; wait $SP 2>/dev/null; grep -iE "fatal|uncaught" $W/tmp/srv-$N.log | head -3
} > $W/out/fail-$N.log 2>&1; cat $W/out/fail-$N.log
