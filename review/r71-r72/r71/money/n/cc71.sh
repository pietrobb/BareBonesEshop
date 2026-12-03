#!/bin/bash
# cc71.sh db N "mode:count ..."
cd "$(dirname "$0")"; T=$1; N=$2; shift 2
export TMPDIR=$PWD/tmp R50_JOBDIR=$PWD/tmp/cc_jobs_$T; rm -rf "$R50_JOBDIR"; mkdir -p "$R50_JOBDIR"
php cc71.php setup $T $N || exit 1
start=$(php -r 'echo microtime(true)+1.5;'); i=0
for spec in "$@"; do m=${spec%%:*}; c=${spec##*:}; for k in $(seq 1 $c); do i=$((i+1)); php cc71.php child $T $m $start $i > tmp/cc_$i.out 2>&1 & done; done
wait; cat tmp/cc_*.out | cut -c1-600; rm -f tmp/cc_*.out
php cc71.php check $T
