#!/bin/sh
L=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/secA/lab; P=18672
if [ "$1" = start ]; then cd $L/shop && TMPDIR=$L/../tmp nohup php -d upload_max_filesize=64M -d post_max_size=64M -S 127.0.0.1:$P router.php > $L/out/http.log 2>&1 & echo $! > $L/srv.pid; sleep 1; else kill $(cat $L/srv.pid); fi
