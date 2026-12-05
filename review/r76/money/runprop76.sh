#!/bin/bash
# runprop76.sh: prop76 (per-parcel physical returns) on SQLite (seeds 4-9), MySQL 8.4 and MariaDB 11.4 (seeds 1-3), one process at a time.
cd "$(dirname "$0")"; export TMPDIR=$PWD/tmp
for seed in 4 5 6 7 8 9; do timeout 1500 php prop76.php sqlite tmp/p76_$seed.db $seed 800 > tmp/p76_sqlite_$seed.out 2>&1; done
for port in 3307 3308; do for seed in 1 2 3; do MYPORT=$port timeout 2400 php prop76.php mysql bbe_r76_money_p$port $seed 500 > tmp/p76_${port}_$seed.out 2>&1; done; done
echo done > tmp/runprop76.done
