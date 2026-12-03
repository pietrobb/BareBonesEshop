#!/bin/bash
cd "$(dirname "$0")"
lane() { v=$1; for s in 1 2 3 4 5; do (cd $v && ./runprop61.sh mysql $s); (cd $v && ./runfz.sh mysql $s 30); done; }
lane n & lane b & wait
echo done > batch3.done
