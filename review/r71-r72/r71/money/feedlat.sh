#!/bin/bash
# feedlat.sh N  -> base then new
cd "$(dirname "$0")"; N=$1
for v in b n; do (cd $v; db=bbe_r71_money_${v}_fl; php feedlat.php setup $db $N >/dev/null; php feedlat.php feed $db $N; 
  (php feedlat.php shop $db A0000 ${DUR:-20} > tmp/fl_a.out 2>&1 &); (php feedlat.php shop $db ZZZZZ ${DUR:-20} > tmp/fl_z.out 2>&1 &); sleep 1; php feedlat.php feed $db $N; php feedlat.php feed $db $N; while pgrep -f "feedlat.php shop $db" >/dev/null; do sleep 1; done; echo "[$v]"; cat tmp/fl_a.out tmp/fl_z.out); done
