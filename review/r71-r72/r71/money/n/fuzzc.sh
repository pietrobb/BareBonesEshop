#!/bin/bash
# fuzzc.sh driver target nworkers ops seedbase
D=$1; T=$2; N=$3; OPS=$4; SB=${5:-100}
cd "$(dirname "$0")"
export R50_JOBDIR=$PWD/tmp/fzc_jobs_$(echo $T | md5sum | cut -c1-8); rm -rf $R50_JOBDIR; mkdir -p $R50_JOBDIR
php fuzzc.php $D $T 1 1 setup || exit 1
for i in $(seq 1 $N); do php fuzzc.php $D $T $((SB+i)) $OPS w > tmp/fzc_w$i.out 2>&1 & done
wait
for i in $(seq 1 $N); do echo "w$i: $(grep '== violations' tmp/fzc_w$i.out) exc=$(grep -c 'EXC' tmp/hist-$((SB+i)).txt 2>/dev/null) fatal=$(grep -c 'Fatal' tmp/fzc_w$i.out)"; grep -h "EXC" tmp/hist-$((SB+i)).txt | sed -E 's/^[0-9]+ //' ; done | sed -E 's/#[0-9]*/#/g' | sort | uniq -c | sort -rn | head -20
grep -h "PDO \|Fatal" tmp/fzc_w*.out | cut -c1-300 | sort | uniq -c | sort -rn | head
php chk51.php $D $T
