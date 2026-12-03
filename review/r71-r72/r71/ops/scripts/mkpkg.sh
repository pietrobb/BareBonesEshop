#!/bin/bash
# mkpkg.sh <from-ref> [to-ref=r63]: LF exports to rel/, signed package upd/pkg-<from>
set -e
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/ops
F=$1; TO=${2:-r71}
for R in $F $TO; do [ -d $W/rel/$R ] || { mkdir -p $W/rel/$R; git -C $W/clone -c core.autocrlf=false archive $R | tar -x --no-same-permissions -C $W/rel/$R; }; done
BV=${BV:-${F#v}}; NV=${NV:-2.2.0}
rm -rf $W/upd/pkg-$F
php $W/rel/$TO/cli/build-update.php --from=$W/rel/$F --to=$W/rel/$TO --base-version=$BV --version=$NV --output=$W/upd/pkg-$F --secret-key=$W/upd/sec.key | tail -2
echo "base $BV -> $NV"
