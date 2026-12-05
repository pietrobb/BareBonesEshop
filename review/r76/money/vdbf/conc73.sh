#!/bin/bash
# conc73.sh <db> <orders>   (MYPORT=3307|3308)
cd "$(dirname "$0")"; T=$1; N=$2
export R50_JOBDIR=$PWD/tmp/c73jobs_$T; rm -rf "$R50_JOBDIR"; mkdir -p "$R50_JOBDIR"
php conc73.php setup $T $N | tail -3 || exit 1
for sc in payowed refund2 wdrma; do
  n=2; [ $sc = refund2 ] && n=3
  start=$(php -r 'echo microtime(true)+1.5;')
  for i in $(seq 1 $n); do php conc73.php child $T $sc $start $i > tmp/c73_$i.out 2>&1 & done
  wait; cat tmp/c73_*.out | cut -c1-400; rm -f tmp/c73_*.out
done
php conc73.php check $T
