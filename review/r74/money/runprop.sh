#!/bin/bash
# runprop.sh: prop74 on SQLite (seeds 4 5), MySQL 8.4 and MariaDB 11.4 (seeds 1 2 3), one process at a time.
cd "$(dirname "$0")"; export TMPDIR=$PWD/tmp
for seed in 4 5; do timeout 1200 php prop74.php sqlite tmp/prop_$seed.db $seed 250 > tmp/prop_sqlite_$seed.out 2>&1; done
for port in 3307 3308; do for seed in 1 2 3; do MYPORT=$port timeout 1800 php prop74.php mysql bbe_r74_money_p$port $seed 200 > tmp/prop_${port}_$seed.out 2>&1; done; done
echo done > tmp/runprop.done
