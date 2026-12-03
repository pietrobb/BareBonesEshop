#!/bin/bash
# suite.sh <tag>: SQLite suite of scratchpad suite tree at /media (private mount ns), TMPDIR tmpfs 1777 at /mnt, with /proc/locks churn
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/ops; T=$1; ST=${2:-$W/suite}
exec unshare -m bash -c "
mount --make-rprivate / && mount --bind $ST /media && mount -t tmpfs -o mode=1777,size=3g tmpfs /mnt || exit 9
mkdir -p /mnt/churn && cd /mnt/churn && (python3 -I $W/lab/churn.py 1500 & echo \$! > /mnt/churn.pid)
cd /media; export TMPDIR=/mnt GIT_CONFIG_GLOBAL=/dev/null
php cli/test.php > $W/out/suite-$T.out 2> $W/out/suite-$T.err; echo exit \$? >> $W/out/suite-$T.err
kill \$(cat /mnt/churn.pid) 2>/dev/null
"
