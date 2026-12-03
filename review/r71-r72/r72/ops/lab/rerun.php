<?php
// php rerun.php <tree>: run every migration's up() a second time on an already migrated DB
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
$db = Db::get(); $isSqlite = Db::isSqlite();
foreach (glob($root . '/migrations/*.php') as $f) {
    $m = require $f;
    try { $t = microtime(true); $m->up($db, $isSqlite); if ($db->inTransaction()) $db->commit(); $r = sprintf('ok %.0fms', (microtime(true)-$t)*1000); }
    catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $r = 'FAIL ' . substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 200); }
    if (!str_starts_with($r, 'ok') || ($argv[2] ?? '') === 'v') echo basename($f), ': ', $r, "\n";
}
