#!/bin/bash
# conc_cn.sh tag n workers
cd "$(dirname "$0")"; T=$1; N=$2; W=$3
DB=$PWD/tmp/cn_$T.db; JD=$PWD/tmp/cnjobs_$T; rm -rf $JD $DB*; mkdir -p $JD
php conc_cn.php setup $DB $JD $N
start=$(php -r 'echo microtime(true)+2.0;')
for i in $(seq 1 $W); do php conc_cn.php worker $DB $JD $start > tmp/cnw_$T_$i.out 2>&1 & done
php conc_cn.php writer $DB $JD $start > tmp/cnwr_$T.out 2>&1 &
wait; cat tmp/cnw_$T_*.out tmp/cnwr_$T.out | cut -c1-600; rm -f tmp/cnw_$T_*.out tmp/cnwr_$T.out
php conc_cn.php check $DB $JD
