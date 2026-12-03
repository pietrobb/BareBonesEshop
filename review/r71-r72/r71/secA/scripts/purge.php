<?php
// purge.php SHOP ITER : live (this process) purges an expired staging copy whose private dir the staging account (nobody) owns
require $argv[1] . '/src/autoload.php';
$m = new ReflectionMethod(StagingClone::class, 'purge'); $m->setAccessible(true);
$live = ['private_runtime_dir' => '/mnt/live/private', 'db_driver' => 'sqlite', 'db_sqlite_path' => '/mnt/live/private/db/shop.sqlite',
    'jobs_dir' => '/mnt/live/private/jobs', 'invoice_storage_dir' => '/mnt/live/private/invoices'];
$record = ['target' => '/mnt/stgweb', 'private' => '/mnt/stg/private', 'driver' => 'sqlite', 'db_sqlite_path' => '/mnt/stg/private/db/shop.sqlite',
    'url' => 'https://x.invalid/staging', 'expires_at' => '2020-01-01T00:00:00+00:00'];
$hits = 0; $refused = 0; $iter = (int)$argv[2];
for ($i = 0; $i < $iter; $i++) { clearstatcache(true);
    if (!is_file('/mnt/live/private/db/shop.sqlite')) { $hits++; file_put_contents("/mnt/live/private/db/shop.sqlite", "LIVE-DB"); }
    try { $m->invoke(null, '/mnt/liveweb', $record, $live, '/mnt/liveadmin'); } catch (Throwable $e) { $refused++; $why[substr($e->getMessage(), 0, 90)] = ($why[substr($e->getMessage(), 0, 90)] ?? 0) + 1; }
    usleep(2000);
}
if (!is_file('/mnt/live/private/db/shop.sqlite')) $hits++;
print_r($why ?? []); echo "iterations=$iter live_db_deleted=$hits refused=$refused\n";
