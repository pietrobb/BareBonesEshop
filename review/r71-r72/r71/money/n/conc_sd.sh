#!/bin/bash
# conc_sd.sh db norders dur "mode:count ..."
cd "$(dirname "$0")"; T=$1; N=$2; DUR=$3; shift 3
export R50_JOBDIR=$PWD/tmp/csd_jobs_$T; rm -rf "$R50_JOBDIR"; mkdir -p "$R50_JOBDIR"
php conc_sd.php setup $T $N || exit 1
start=$(php -r 'echo microtime(true)+2.0;'); i=0
for spec in "$@"; do m=${spec%%:*}; c=${spec##*:}; for k in $(seq 1 $c); do i=$((i+1)); php conc_sd.php $m $T $start $DUR $i > tmp/csd_$i.out 2>&1 & done; done
wait; cat tmp/csd_*.out | cut -c1-900; rm -f tmp/csd_*.out
php check_sd.php mysql $T
