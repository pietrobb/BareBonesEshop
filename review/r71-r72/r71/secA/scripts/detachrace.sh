#!/bin/sh
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/secA
mount -t tmpfs -o mode=755 tmpfs /mnt
mkdir -p /mnt/live/private/db /mnt/stg/private; chown -R nobody /mnt/stg
php -r '$d=new PDO("sqlite:/mnt/live/private/db/shop.sqlite"); $d->exec("PRAGMA journal_mode=WAL; create table ident(who text); insert into ident values(\"LIVE\"); create table queue_jobs(id int); insert into queue_jobs values(1),(2),(3); create table feeds(id int, enabled int); insert into feeds values(1,1);");'
su -s /bin/sh nobody -c "mkdir /mnt/stg/private/db && php -r '\$d=new PDO(\"sqlite:/mnt/stg/private/db/shop.sqlite\"); \$d->exec(\"create table ident(who text); insert into ident values(\\\"STG\\\")\");'"
cp $W/scripts/purgeracer.py /mnt/purgeracer.py; sed -i "s/open(real + '\/shop.sqlite', 'w').write('STG')/pass/" /mnt/purgeracer.py
su -s /bin/sh nobody -c "python3 -I /mnt/purgeracer.py $2" &
sleep 0.3
php $W/scripts/detach.php $W/lab/shop $1
wait
