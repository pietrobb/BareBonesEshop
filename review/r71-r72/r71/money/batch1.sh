#!/bin/bash
# fz62 sqlite 1-30 and cn_prop61 sqlite 1-60 on n and b, 4 parallel lanes
cd "$(dirname "$0")"
run() { v=$1; shift; (cd $v && "$@"); }
lane() { for s in $(seq $1 4 $2); do run n ./runfz.sh sqlite $s 30; run b ./runfz.sh sqlite $s 30; done; }
lane2() { for s in $(seq $1 4 $2); do run n ./runprop61.sh sqlite $s; run b ./runprop61.sh sqlite $s; done; }
lane 1 30 & lane 2 30 & lane 3 30 & lane 4 30 & wait
lane2 1 60 & lane2 2 60 & lane2 3 60 & lane2 4 60 & wait
echo done > batch1.done
