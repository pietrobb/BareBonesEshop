#!/bin/bash
cd "$(dirname "$0")"
while [ ! -f batch1.done ]; do sleep 10; done
lane() { for s in $(seq $1 4 $2); do (cd n && ./runwfz.sh sqlite $s 25); done; }
lane 1 40 & lane 2 40 & lane 3 40 & lane 4 40 & wait
(cd n && ./runwfz.sh mysql 1 20) & (cd n && ./runwfz.sh mysql 2 20) & wait
echo done > batch2.done
