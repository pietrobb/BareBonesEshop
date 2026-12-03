#!/bin/bash
cd "$(dirname "$0")"; export TMPDIR=$PWD/tmp; root=${ROOT:-.}; drv=$1; s=$2; steps=${3:-250}; tag=${TAG:-}
if [ $drv = sqlite ]; then t=$PWD/tmp/cnp61${tag}_$s.db; else t=bbe_r71_money_b_cnp61${tag}_$s; fi
(cd $root && php cn_prop61.php $drv $t $s $steps 1) > out/cnp61${tag}_${drv}_$s.txt 2> out/cnp61${tag}_${drv}_$s.dump; echo "exit $?" >> out/cnp61${tag}_${drv}_$s.txt; rm -f tmp/cnp61${tag}_$s.db*
