#!/bin/bash
# mkshop.sh <name> <src: shop|base> <sqlite|m84|maria> [httpport] : copy tree to inst/<name>, config, create DB (server default collation), migrate, seed 30
set -e
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r73/ops
N=$1; SRC=$2; K=$3; PORT=${4:-18801}; SH=$W/inst/$N; P=$W/inst/priv-$N; DB=bbe_r73_ops_$N
rm -rf $SH $P; mkdir -p $SH $P
cp -r $W/$SRC/. $SH/
case $K in sqlite) DRV=sqlite; DP=0;; m84) DRV=mysql; DP=3307; C=bbe-mysql84; CL=mysql;; maria) DRV=mysql; DP=3308; C=bbe-maria114; CL=mariadb;; m80) DRV=mysql; DP=3306; C=bbe-mysql; CL=mysql;; esac
${PHP:-php} $W/scripts/mkconfig.php $SH $P $DRV $DB $DP $PORT >/dev/null
if [ $DRV = mysql ]; then echo "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB;" | docker exec -i $C $CL -uroot -pupdate-root 2>/dev/null; fi
cd $SH
${PHP:-php} cli/migrate.php --skip-backup | tail -1
${PHP:-php} cli/seed.php --count=${SEED:-30} | tail -1
echo "shop $SH db $DB"
