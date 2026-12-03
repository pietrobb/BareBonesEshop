#!/bin/bash
# runprop.sh script(cn_prop|cn_prop60) driver seed
cd "$(dirname "$0")"; export TMPDIR=$PWD/tmp; p=$1; drv=$2; s=$3; steps=${4:-250}
if [ $drv = sqlite ]; then t=$PWD/tmp/${p}_$s.db; else t=bbe_r71_money_b_${p}_$s; fi
php $p.php $drv $t $s $steps > out/${p}_${drv}_$s.txt 2>&1; echo "exit $?" >> out/${p}_${drv}_$s.txt; rm -f tmp/${p}_$s.db*
