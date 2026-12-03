#!/bin/bash
# updsetup.sh <tag> <sqlite|mysql> <variant> : install release <tag> at upd/shop-<tag>-<d><v> with seed data, baseline, signed package to 0554b16
set -e
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/ops
T=$1; D=$2; V=$3; N=${T//./}-$D$V; SH=$W/upd/shop-$N; P=$W/upd/priv-barebones-e2e-$N; DB=bbe_r71_ops_${T//./}$V${D:0:1}_e2e_test
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=tar.umask GIT_CONFIG_VALUE_0=022
rm -rf $SH $P; mkdir -p $SH $P
git -C $W/clone archive $T | tar -x -C $SH
git -C $W/clone/vendor/bbf archive $(git -C $W/clone ls-tree $T vendor/bbf | awk '{print $3}') | tar -x -C $SH/vendor/bbf
php $W/scripts/mkconfig.php $SH $P $D $DB - 18621 >/dev/null
php -r '$f="'$SH'/config.php"; $c=require $f; $c["update_public_key"]=trim(file_get_contents("'$W'/upd/pub.key")); $c["update_mysql_probe_database"]="'$DB'_update_probe"; $c["monitoring"]["synthetic_token"]=str_repeat("s",40); file_put_contents($f, "<?php\nreturn ".var_export($c,true).";\n");'
if [ $D = mysql ]; then php -r '$p=new PDO("mysql:host=127.0.0.1","bbe_ci","bbe-ci-pass");$p->exec("DROP DATABASE IF EXISTS '$DB'");$p->exec("DROP DATABASE IF EXISTS '$DB'_update_probe");$p->exec("CREATE DATABASE '$DB' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");'; fi
cd $SH
php cli/migrate.php --skip-backup | tail -1
php cli/seed.php --count=30 | tail -1
E2E_STATE_PATH=$W/upd/state-$N.json php tests/e2e/seed.php | tail -1
php cli/update.php baseline --version=${BV:-${T#v}} | tail -1
echo "shop $SH"
