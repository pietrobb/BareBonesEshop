#!/bin/bash
cd "$(dirname "$0")"; export TMPDIR=$PWD/tmp; drv=$1; s=$2; n=${3:-25}
if [ $drv = sqlite ]; then t=$PWD/tmp/wfz_$s.db; else t=bbe_r71_money_n_wfz_$s; fi
php wfz71.php $drv $t $s $n > out/wfz_${drv}_$s.txt 2> out/wfz_${drv}_$s.dump; echo "exit $?" >> out/wfz_${drv}_$s.txt; rm -f tmp/wfz_$s.db*
