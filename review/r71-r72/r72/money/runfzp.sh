#!/bin/bash
cd "$(dirname "$0")"; export TMPDIR=$PWD/tmp; drv=$1; s=$2; n=${3:-60}
if [ $drv = sqlite ]; then t=$PWD/tmp/fzp_$s.db; else t=bbe_r72_money_fzp_$s; fi
php fzp.php $drv $t $s $n > out/fzp_${drv}_$s.txt 2>&1; echo "exit $?" >> out/fzp_${drv}_$s.txt; rm -f tmp/fzp_$s.db* ; rm -rf tmp/inv-* tmp/jobs-*
