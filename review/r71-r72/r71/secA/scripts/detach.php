<?php
// detach.php SHOP ITER: what refresh does after VACUUM INTO: open the copy's DB by path and StagingClone::detach() it
require $argv[1] . '/src/autoload.php';
$live = 0; $stg = 0;
for ($i = 0; $i < (int)$argv[2]; $i++) {
    clearstatcache(true);
    try { $db = new PDO('sqlite:/mnt/stg/private/db/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $who = $db->query('SELECT who FROM ident')->fetchColumn(); if ($who === 'LIVE') { $live++; StagingClone::detach($db); } else $stg++;
    } catch (Throwable $e) {}
    $db = null;
}
$l = new PDO('sqlite:/mnt/live/private/db/shop.sqlite');
echo "opened live=$live staging=$stg; live queue_jobs left=", $l->query('SELECT COUNT(*) FROM queue_jobs')->fetchColumn(), " feeds enabled=", $l->query('SELECT COUNT(*) FROM feeds WHERE enabled=1')->fetchColumn(), "\n";
