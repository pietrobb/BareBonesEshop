<?php
// php bk.php <shopRoot> <cmd> [n]: create N manual backups via BackupAdmin | list | count
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1', 'default');
$cmd = $argv[2]; $n = (int)($argv[3] ?? 1);
if ($cmd === 'create') { for ($i = 0; $i < $n; $i++) { $t = microtime(true); try { $m = BackupAdmin::create('ops'); printf("created %s %.1fs size=%d\n", $m['remote_path'], microtime(true) - $t, $m['size_bytes']); } catch (Throwable $e) { echo "REFUSED/FAILED: ", $e->getMessage(), "\n"; } usleep(1100000); } }
$labels = []; foreach (BackupService::list() as $r) { $l = (string)($r['meta']['label'] ?? '?'); $labels[$l] = ($labels[$l] ?? 0) + 1; }
echo "list: ", json_encode($labels), " restorePoints=", count(BackupAdmin::restorePoints()), "\n";
