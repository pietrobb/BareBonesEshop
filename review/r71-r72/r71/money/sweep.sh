#!/bin/bash
# regression sweep on n and b: sweep.sh v drv
cd "$(dirname "$0")/$1"; v=$1; d=$2; export TMPDIR=$PWD/tmp R50_JOBDIR=$PWD/tmp/sw_jobs_$d; mkdir -p $R50_JOBDIR out/sw
for f in rp59_*.php rp60_*.php rp61_*.php; do timeout 900 php $f $d > out/sw/${f%.php}_$d.txt 2>&1; echo "exit $?" >> out/sw/${f%.php}_$d.txt; done
if [ $d = mysql ]; then
  php race_paid.php setup bbe_r71_money_${v}_race > out/sw/race_$d.txt 2>&1; php race_paid.php stress bbe_r71_money_${v}_race 0 40 >> out/sw/race_$d.txt 2>&1
  php race_stripe60.php bbe_r71_money_${v}_rs >> out/sw/race_$d.txt 2>&1
  ./conc_close60.sh bbe_r71_money_${v}_cc60 15 > out/sw/cc60_$d.txt 2>&1
  for s in 1 2; do php sd_prop.php mysql bbe_r71_money_${v}_sdp$s $s 150 >> out/sw/sdprop_$d.txt 2>&1; done
else
  for tz in Asia/Kolkata America/Santiago; do t=$PWD/tmp/sdw.db; php sd60_window.php sqlite $t $tz >> out/sw/sd_$d.txt 2>&1; php sd60_backdate.php sqlite $t >> out/sw/sd_$d.txt 2>&1; rm -f $t*; done
  for s in 1 2 3 4 5 6; do php sd_prop.php sqlite $PWD/tmp/sdp$s.db $s 150 >> out/sw/sdprop_$d.txt 2>&1; rm -f tmp/sdp$s.db*; done
fi
echo done > out/sw/done_$d
