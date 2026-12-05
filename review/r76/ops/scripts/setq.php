<?php
// php setq.php <shopRoot> <file|database>
$f = $argv[1] . '/config.php'; $c = require $f; $c['queue']['backend'] = $argv[2];
file_put_contents($f, "<?php\nreturn " . var_export($c, true) . ";\n"); echo "queue backend {$argv[2]}\n";
