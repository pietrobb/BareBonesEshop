W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r73/secA
mount -t tmpfs -o mode=755 tmpfs /mnt
mkdir /mnt/shop /mnt/b; cp -r $W/shop/src $W/shop/lang $W/shop/config.php $W/shop/config.example.php /mnt/shop/; cp $W/scripts/refreshrace.php /mnt/; chmod -R a+rX /mnt; chown nobody /mnt/b
su -s /bin/sh nobody -c "php /mnt/refreshrace.php /mnt/shop $1"
