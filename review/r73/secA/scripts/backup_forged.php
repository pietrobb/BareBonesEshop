<?php
// R71 #9 verification: 7 forged bundles dated 2031 / labelled pre-restore-snapshot are uploaded (BackupBundle::import, what
// Admin -> Backups -> upload runs), then gc() and the scheduler's "newest backup" and a new backup run.
// usage: php backup_forged.php SHOP
chdir($argv[1]); require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
BackupService::init(Db::get(), null, getcwd());
for ($i = 0; $i < 4; $i++) { BackupService::create(['label' => 'scheduled']); usleep(20000); }
$real = BackupService::list()[0]['path'];
$members = BackupBundle::open($real);
$db = ''; foreach ($members as $m) if (isset($m['handle'])) { $db = stream_get_contents($m['handle']); }
BackupBundle::close($members);
$baseMeta = BackupService::stored($real)['meta'];
$tmp = sys_get_temp_dir();
for ($d = 1; $d <= 7; $d++) {
    $name = sprintf('2031/01/%02d/eshop-203101%02d-000000.db', $d, $d);
    $meta = ['timestamp' => sprintf('2031-01-%02dT00:00:00+00:00', $d), 'created_us' => (string)(1924992000 + $d * 86400) . '000000',
        'label' => $d % 2 ? 'pre-restore-snapshot' : 'scheduled', 'remote_path' => $name, 'filename' => basename($name), 'sha256' => hash('sha256', $db), 'size_bytes' => strlen($db)] + $baseMeta;
    unset($meta['files_archive']);
    $json = json_encode($meta);
    $members = [['name' => $name, 'size' => strlen($db), 'data' => $db], ['name' => $name . '.meta.json', 'size' => strlen($json), 'data' => $json]];
    $file = "$tmp/forged-$d.tar"; $out = fopen($file, 'wb'); BackupBundle::write($members, $out); fclose($out);
    echo 'import ', BackupBundle::import($file), "\n"; unlink($file);
}
$gc = BackupService::gc();
echo 'gc deleted: ', json_encode($gc['deleted']), "\n";
$left = array_map(fn($r) => $r['path'] . ' [' . ($r['meta']['label'] ?? '') . ' ' . ($r['meta']['timestamp'] ?? '') . ']', BackupService::list());
echo "left:\n  ", implode("\n  ", $left), "\n";
echo 'latestRestorePoint: ', BackupService::latestRestorePoint()['path'] ?? 'none', "\n";
$new = BackupService::create(['label' => 'scheduled']); $gc = BackupService::gc();
echo 'new backup ', $new['remote_path'] ?? '?', ' survives gc: ', BackupService::stored((string)($new['remote_path'] ?? '')) !== null ? 'yes' : 'NO', "\n";
