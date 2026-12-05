#!/bin/sh
# srv.sh start|stop [port]
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r75/sec; P=${2:-18500}
if [ "$1" = start ]; then cd $W/shop && TMPDIR=$W/tmp nohup php -S 127.0.0.1:$P router.php > $W/out/http-$P.log 2>&1 & echo $! > $W/srv-$P.pid; sleep 1; else kill $(cat $W/srv-$P.pid); rm -f $W/srv-$P.pid; fi
