#!/bin/bash
# conc50.sh driver target scenario nproc [arg]
D=$1; T=$2; SC=$3; N=$4; ARG=$5
cd "$(dirname "$0")"
start=$(php -r 'echo microtime(true)+2.0;')
for i in $(seq 1 $N); do php conc50.php child $D $T $SC $start $i "$ARG" > tmp/c_${SC}_$i.out 2>&1 & done
wait
cat tmp/c_${SC}_*.out | sort | uniq -c | sort -rn | cut -c1-300 | sed -E 's/"ms":[0-9]+,//' | head; rm -f tmp/c_${SC}_*.out
php conc50.php check $D $T
