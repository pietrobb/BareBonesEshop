#!/bin/bash
cd "$(dirname "$0")"; export TMPDIR=$PWD/tmp; root=${ROOT:-.}; drv=$1; s=$2; n=${3:-30}; tag=${TAG:-}
if [ $drv = sqlite ]; then t=$PWD/tmp/fz${tag}_$s.db; else t=bbe_r71_money_b_fz${tag}_$s; fi
(cd $root && php fz62.php $drv $t $s $n 1) > out/fz${tag}_${drv}_$s.txt 2> out/fz${tag}_${drv}_$s.dump; echo "exit $?" >> out/fz${tag}_${drv}_$s.txt; rm -f tmp/fz${tag}_$s.db*
