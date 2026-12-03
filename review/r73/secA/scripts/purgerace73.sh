#!/bin/sh
# unshare -m sh purgerace73.sh ITER SECONDS MODE   MODE=cross (root purges nobody's copy) | same (nobody purges its own copy, races itself)
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r73/secA
mount -t tmpfs -o mode=755 tmpfs /mnt
mkdir -p /mnt/live/private/db /mnt/liveweb /mnt/liveadmin /mnt/stgweb /mnt/stg/private
chmod 700 /mnt/stg/private
if [ "$3" = same ]; then chown -R nobody /mnt/live /mnt/stg /mnt/liveadmin; else chown -R nobody /mnt/stg; fi
su -s /bin/sh nobody -c "mkdir /mnt/stg/private/db; echo STG > /mnt/stg/private/db/shop.sqlite"
cp $W/scripts/purgeracer.py /mnt/purgeracer.py; mkdir /mnt/shop; cp -r $W/shop/src $W/shop/lang $W/shop/config.php $W/shop/config.example.php /mnt/shop/; cp $W/scripts/purge.php /mnt/purge.php; chmod -R a+rX /mnt/shop /mnt/purge.php
su -s /bin/sh nobody -c "python3 -I /mnt/purgeracer.py $2" &
sleep 0.3
if [ "$3" = same ]; then
  su -s /bin/sh nobody -c "echo LIVE-ORIG > /mnt/live/private/db/shop.sqlite; php /mnt/purge.php /mnt/shop $1"
else
  echo LIVE-ORIG > /mnt/live/private/db/shop.sqlite; php /mnt/purge.php /mnt/shop $1
fi
wait
ls -la /mnt/live/private/db
