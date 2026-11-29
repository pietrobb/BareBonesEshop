<?php
require_once __DIR__ . '/cli-only.php';
/**
 * R64: makes (or refreshes) a staging copy of this live shop on the same server — same code, themes, extensions,
 * settings and uploads, the live data in its own database and private directory (src/StagingClone.php). Run it in the
 * LIVE shop's root, as the shop's owner. Then upgrade the staging copy, run the browser scenarios against it
 * (cli/live-scenarios.php) and, when they pass, install the same package on live (docs/OPERATIONS_RUNBOOK.md).
 *
 * Usage:
 *   STAGING_PASSWORD=... php cli/staging-clone.php --target=/srv/www/shop/test --url=https://shop.example/test
 *       [--private-dir=/srv/shop-private-staging] [--mysql-database=shop_staging] [--refresh] [--dry-run]
 * STAGING_PASSWORD (at least 12 characters) protects every page (user "staging"); a refresh keeps the old one if unset.
 * Exit: 0 done (or the dry run's plan), 1 the copy failed, 2 usage/configuration error.
 */
require_once __DIR__ . '/../src/autoload.php';

$options = cli_long_options($argv ?? [], ['target:', 'url:', 'private-dir:', 'mysql-database:', 'refresh', 'dry-run']);
$root = dirname(__DIR__);
try {
    $live = require AppConfig::path($root);
    if (isset($live['staging'])) throw new InvalidArgumentException('This shop is itself a staging copy: run the clone in the live shop');
    $plan = StagingClone::plan($root, (array)$live, (array)(require $root . '/config.example.php'), [
        'target' => (string)($options['target'] ?? ''), 'url' => (string)($options['url'] ?? ''),
        'private_dir' => (string)($options['private-dir'] ?? ''), 'mysql_database' => (string)($options['mysql-database'] ?? ''),
        'password' => (string)(getenv('STAGING_PASSWORD') ?: ''), 'refresh' => array_key_exists('refresh', $options),
    ]);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}

echo "Staging copy of {$plan['root']}\n  web root: {$plan['target']}\n  private:  {$plan['private']}\n  URL:      {$plan['url']}\n"
    . '  database: ' . ($plan['driver'] === 'sqlite' ? $plan['config']['db_sqlite_path'] : "MySQL {$plan['mysql_database']}") . "\n";
foreach ($plan['warnings'] as $warning) echo "WARNING: {$warning}\n";
if (array_key_exists('dry-run', $options)) {
    echo "Dry run: nothing written.\n";
    exit(0);
}
try {
    StagingClone::run($plan, static function (string $line): void { echo "  {$line}\n"; });
} catch (Throwable $e) {
    Logger::exception('staging.clone_failed', $e);
    fwrite(STDERR, "Staging copy FAILED: {$e->getMessage()}\n");
    exit(1);
}
echo "Done. Next: install the update package on the staging copy (php {$plan['target']}/cli/update.php …), then\n"
    . "  LIVE_BASIC_AUTH=staging:<password> php cli/live-scenarios.php --url={$plan['url']} --alert-shop={$plan['root']}\n";
exit(0);
