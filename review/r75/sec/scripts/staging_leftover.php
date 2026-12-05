<?php
// R73 #13 re-check: a staging refresh that stops after VACUUM INTO (a refused open / failing detach) and a killed one's
// leftover. usage: php staging_leftover.php SHOP BASEDIR(empty, own)
require $argv[1] . '/src/autoload.php';
$base = $argv[2]; $live = "$base/www/shop"; $lp = "$base/shop-private"; $target = "$live/test"; $priv = "$base/shop-private-staging";
foreach (["$live/src", "$lp/db", "$lp/backups"] as $d) @mkdir($d, 0755, true);
chmod($lp, 0700);
file_put_contents("$live/index.php", '<?php // shop'); copy($argv[1] . '/config.example.php', "$live/config.example.php");
$lf = "$lp/db/shop.sqlite";
$ldb = new PDO('sqlite:' . $lf, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$ldb->exec('CREATE TABLE IF NOT EXISTS gdpr_events (id INTEGER PRIMARY KEY, action TEXT, customer_id INTEGER, email_hash TEXT, store_id TEXT)');
$ldb->exec('CREATE TABLE IF NOT EXISTS customers (id INTEGER PRIMARY KEY, email TEXT)'); $ldb->exec("INSERT INTO customers (email) VALUES ('secret@example.test')");
$ldb->exec('CREATE TABLE IF NOT EXISTS queue_jobs (id INTEGER PRIMARY KEY, type TEXT)'); $ldb->exec('CREATE TABLE IF NOT EXISTS feeds (id INTEGER PRIMARY KEY, enabled INTEGER)'); $ldb = null;
$cfg = ['db_driver' => 'sqlite', 'db_sqlite_path' => $lf, 'private_runtime_dir' => $lp, 'app_url' => 'https://shop.example', 'jobs_dir' => "$lp/jobs", 'admin_identity_key' => str_repeat('ab', 32)];
$ex = (array)(require $argv[1] . '/config.example.php');
$opts = ['target' => $target, 'url' => 'https://shop.example/test', 'password' => 'staging-password-1'];
StagingClone::run(StagingClone::plan($live, $cfg, $ex, $opts), fn($l) => null);
$list = fn() => implode(' ', array_values(array_filter(scandir("$priv/db"), fn($n) => $n[0] === '.' && $n !== '.' && $n !== '..')));
echo "after a clean clone, hidden files in db/: [", $list(), "]\n";
foreach (['open' => 'openOwnSqlite refuses', 'rename' => 'stops before the rename'] as $point => $what) {
    StagingClone::setRaceHook(function (string $p, string $path) use ($point) { if ($p === $point) throw new RuntimeException("simulated: $p"); });
    try { StagingClone::run(StagingClone::plan($live, $cfg, $ex, ['refresh' => true, 'password' => ''] + $opts), fn($l) => null); echo "refresh ok?!\n"; }
    catch (Throwable $e) { echo "refresh failed ($what): ", $e->getMessage(), "\n"; }
    StagingClone::setRaceHook(null);
    echo "  leftover snapshot files in db/: [", $list(), "]\n";
}
// a killed refresh's leftover (no finally ran): the next refresh removes it
$k = "$priv/db/.shop.sqlite." . bin2hex(random_bytes(8)) . '.staging-new';
copy($lf, $k); touch("$k-wal"); touch("$priv/db/.shop.sqlite.notours.staging-new");
echo "planted killed leftovers: [", $list(), "]\n";
StagingClone::run(StagingClone::plan($live, $cfg, $ex, ['refresh' => true, 'password' => ''] + $opts), fn($l) => null);
echo "after the next refresh: [", $list(), "]\n";
