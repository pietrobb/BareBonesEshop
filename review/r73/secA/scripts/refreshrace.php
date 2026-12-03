<?php
// refreshrace.php SHOP ITER: repeated staging refreshes of /mnt/www/shop into /mnt/www/shop/test while racer swaps db/
require $argv[1] . '/src/autoload.php';
$base = '/mnt/b'; $live = "$base/www/shop"; $lp = "$base/shop-private"; $target = "$live/test"; $priv = "$base/shop-private-staging";
foreach (["$live/src", "$lp/db", "$lp/backups"] as $d) @mkdir($d, 0755, true);
chmod($lp, 0700);
file_put_contents("$live/index.php", '<?php // shop'); copy($argv[1] . '/config.example.php', "$live/config.example.php");
$lf = "$lp/db/shop.sqlite";
$ldb = new PDO('sqlite:' . $lf, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$ldb->exec('CREATE TABLE gdpr_events (id INTEGER PRIMARY KEY, action TEXT, customer_id INTEGER, email_hash TEXT, store_id TEXT)');
$ldb->exec('CREATE TABLE queue_jobs (id INTEGER PRIMARY KEY, type TEXT)'); $ldb->exec('CREATE TABLE feeds (id INTEGER PRIMARY KEY, enabled INTEGER)');
$ldb->exec("INSERT INTO queue_jobs (type) VALUES ('a'),('b'),('c')"); $ldb->exec('INSERT INTO feeds (enabled) VALUES (1)'); $ldb = null;
$cfg = ['db_driver' => 'sqlite', 'db_sqlite_path' => $lf, 'private_runtime_dir' => $lp, 'app_url' => 'https://shop.example', 'jobs_dir' => "$lp/jobs", 'admin_identity_key' => str_repeat('ab', 32)];
$ex = (array)(require $argv[1] . '/config.example.php');
$opts = ['target' => $target, 'url' => 'https://shop.example/test', 'password' => 'staging-password-1'];
StagingClone::run(StagingClone::plan($live, $cfg, $ex, $opts), fn($l) => null);
touch('/mnt/b/go');
$why = []; $ok = 0;
for ($i = 0; $i < (int)$argv[2]; $i++) {
    try { StagingClone::run(StagingClone::plan($live, $cfg, $ex, ['refresh' => true, 'password' => ''] + $opts), fn($l) => null); $ok++; }
    catch (Throwable $e) { $k = substr($e->getMessage(), 0, 80); $why[$k] = ($why[$k] ?? 0) + 1; }
    clearstatcache();
    if (!is_file($lf)) { echo "LIVE DB DELETED at $i\n"; break; }
    $d = new PDO('sqlite:' . $lf); $q = (int)$d->query('SELECT COUNT(*) FROM queue_jobs')->fetchColumn(); $f = (int)$d->query('SELECT SUM(enabled) FROM feeds')->fetchColumn(); $d = null;
    if ($q !== 3 || $f !== 1) { echo "LIVE DETACHED at $i q=$q f=$f\n"; break; }
}
print_r($why); echo "refreshes ok=$ok\n";
