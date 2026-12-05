#!/bin/bash
# runprop75.sh: prop75 on SQLite (seeds 7-10), MySQL 8.4 and MariaDB 11.4 (seeds 1-3), one process at a time.
cd "$(dirname "$0")"; export TMPDIR=$PWD/tmp
for seed in 7 8 9 10; do timeout 1200 php prop75.php sqlite tmp/p75_$seed.db $seed 500 > tmp/p75_sqlite_$seed.out 2>&1; done
for port in 3307 3308; do for seed in 1 2 3; do MYPORT=$port timeout 1800 php prop75.php mysql bbe_r75_money_p$port $seed 300 > tmp/p75_${port}_$seed.out 2>&1; done; done
echo done > tmp/runprop75.done
