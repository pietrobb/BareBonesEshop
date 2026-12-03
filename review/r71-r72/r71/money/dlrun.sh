#!/bin/bash
# dlrun.sh tag dur specs...  -> runs base then new, outputs out/dl_<tag>_{b,n}.txt
cd "$(dirname "$0")"; tag=$1; dur=$2; shift 2
for v in b n; do (cd $v && ./dl63.sh bbe_r71_money_${v}_dl $dur "$@") > $v/out/dl_${tag}.txt 2>&1; done
