<?php
// logwriter.php SHOP LOGFILE SECONDS MAXBYTES
define('BBE_STAGING_CONFIG_FILE', '/nonexistent/staging-copies/0.config.php'); // as cli/staging-erasures.php --config defines it
require $argv[1] . '/src/autoload.php';
$c = new ReflectionProperty(Logger::class, 'config'); $c->setAccessible(true);
$c->setValue(null, ['structured_log_file' => $argv[2], 'structured_log_max_bytes' => (int)$argv[4], 'structured_log_max_files' => 3]);
ini_set('error_log', '/dev/null');
$end = microtime(true) + (float)$argv[3]; $n = 0; $ok = 0;
while (microtime(true) < $end) { $n++; if (Logger::write('error', 'staging.erasures_failed', ['i' => $n])) $ok++; }
echo "writes=$n ok=$ok\n";
