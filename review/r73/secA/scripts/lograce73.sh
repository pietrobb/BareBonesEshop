#!/bin/sh
# inside unshare -m ; lograce.sh SECONDS MAXBYTES
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r73/secA
mount -t tmpfs -o mode=755 tmpfs /mnt
mkdir -p /mnt/live/logs /mnt/stg; chown nobody /mnt/stg; su -s /bin/sh nobody -c "mkdir -m 755 /mnt/stg/logs"
chmod 777 /mnt/live/logs  # victim dir writable by live's account (root here anyway)
printf 'LIVE-ORIGINAL\n' > /mnt/live/logs/application.jsonl
for i in 1 2 3; do printf "LIVE-ROTATED-$i\n" > /mnt/live/logs/application.jsonl.$i; done
cp $W/scripts/logracer.py $W/scripts/logwriter73.php /mnt/; mkdir /mnt/shop; cp -r $W/shop/src $W/shop/lang $W/shop/config.php /mnt/shop/
su -s /bin/sh nobody -c "python3 -I /mnt/logracer.py /mnt/stg /mnt/live/logs $1" &
sleep 0.3
php /mnt/logwriter73.php /mnt/shop /mnt/stg/logs/application.jsonl $1 $2
wait
echo "--- live dir:"; for f in /mnt/live/logs/*; do printf '%s: %s lines, first=%s\n' $f "$(wc -l < $f)" "$(head -c 60 $f | head -1)"; done
echo "--- stg dir:"; ls -la /mnt/stg/logs | head
