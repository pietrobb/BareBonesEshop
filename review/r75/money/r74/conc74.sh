#!/bin/bash
# conc74.sh <db> <orders per scenario>   (MYPORT=3307|3308)
cd "$(dirname "$0")"; T=$1; N=$2
export TMPDIR=$PWD/tmp R50_JOBDIR=$PWD/tmp/c74jobs_$T; rm -rf "${R50_JOBDIR:?}"; mkdir -p "$R50_JOBDIR"
php conc74.php setup $T $N | tail -3 || exit 1
for sc in payrace queue overback codrace; do
  n=2; [ $sc = queue ] && n=3
  start=$(php -r 'echo microtime(true)+1.5;')
  for i in $(seq 1 $n); do php conc74.php child $T $sc $start $i > tmp/c74_${T}_$i.out 2>&1 & done
  wait; cat tmp/c74_${T}_*.out | cut -c1-400; rm -f tmp/c74_${T}_*.out
done
php conc74.php check $T
