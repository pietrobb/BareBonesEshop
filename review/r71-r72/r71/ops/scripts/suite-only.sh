#!/bin/bash
# suite-only.sh <tag> <tree> <only>: suite --only in private mount ns, no churn
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/ops; T=$1; ST=$2; O=$3
exec unshare -m bash -c "mount --make-rprivate / && mount --bind $ST /media && mount -t tmpfs -o mode=1777,size=1g tmpfs /mnt || exit 9
cd /media; export TMPDIR=/mnt GIT_CONFIG_GLOBAL=/dev/null; php cli/test.php --only=$O > $W/out/suite-$T.out 2> $W/out/suite-$T.err; echo exit \$? >> $W/out/suite-$T.err"
