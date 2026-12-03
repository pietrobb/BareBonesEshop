#!/bin/sh
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/secA
mount -t tmpfs -o mode=755 tmpfs /mnt
mkdir -p /mnt/live/private/db /mnt/liveweb /mnt/liveadmin /mnt/stgweb /mnt/stg/private/db; echo LIVE > /mnt/live/private/db/shop.sqlite; echo STG > /mnt/stg/private/db/shop.sqlite
php -r 'require "'$W'/lab/shop/src/autoload.php"; var_dump(StagingClone::purgeRefusal("/mnt/liveweb", ["target"=>"/mnt/stgweb","private"=>"/mnt/stg/private","driver"=>"sqlite","db_sqlite_path"=>"/mnt/stg/private/db/shop.sqlite"], ["private_runtime_dir"=>"/mnt/live/private","db_driver"=>"sqlite","db_sqlite_path"=>"/mnt/live/private/db/shop.sqlite"]));
$r = new ReflectionMethod(StagingClone::class, "normal"); $r->setAccessible(true); var_dump($r->invoke(null, "/mnt/stg/private/db/shop.sqlite"), $r->invoke(null, "/mnt/stg/private"));'
