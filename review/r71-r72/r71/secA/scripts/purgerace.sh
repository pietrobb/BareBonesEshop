#!/bin/sh
# inside unshare -m ; purgerace.sh ITER SECONDS
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/secA
mount -t tmpfs -o mode=755 tmpfs /mnt
mkdir -p /mnt/live/private/db /mnt/liveweb /mnt/liveadmin /mnt/stgweb /mnt/stg/private; chown -R nobody /mnt/stg
su -s /bin/sh nobody -c "mkdir /mnt/stg/private/db; echo STG > /mnt/stg/private/db/shop.sqlite"
cp $W/scripts/purgeracer.py /mnt/purgeracer.py
su -s /bin/sh nobody -c "python3 -I /mnt/purgeracer.py $2" &
sleep 0.3
echo LIVE-ORIG > /mnt/live/private/db/shop.sqlite; php $W/scripts/purge.php $W/lab/shop $1
wait
ls -la /mnt/live/private/db
