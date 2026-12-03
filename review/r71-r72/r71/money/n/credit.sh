#!/bin/bash
# credit.sh driver target nproc kind [kind2 nproc2]
D=$1; T=$2; N=$3; K=$4; K2=$5; N2=$6
cd "$(dirname "$0")"
php credit.php setup $D $T >/dev/null || exit 1
start=$(php -r 'echo microtime(true)+2.5;')
for i in $(seq 1 $N); do php credit.php child $D $T $start $i $K > tmp/cr_$i.out 2>&1 & done
if [ -n "$K2" ]; then for i in $(seq 1 $N2); do php credit.php child $D $T $start $((i+100)) $K2 > tmp/cr2_$i.out 2>&1 & done; fi
wait
cat tmp/cr_*.out tmp/cr2_*.out 2>/dev/null | cut -c1-400; rm -f tmp/cr_*.out tmp/cr2_*.out
php credit.php check $D $T
