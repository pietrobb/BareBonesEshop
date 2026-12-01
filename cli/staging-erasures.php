<?php
require_once __DIR__ . '/cli-only.php';
/**
 * R66: applies the live shop's GDPR erasures to a STAGING copy (src/StagingErasures.php): reads live's erasures (JSON on
 * stdin: store, account id or salted e-mail hash) and erases the same people there.
 * R68: the live shop's staging maintenance runs ITS OWN copy of this script with --config=<the copy's config as live
 * recorded it> (private-dir/staging-copies/<id>.config.php): live's code on the copy's database, never the copy's code.
 * Without --config it works on the shop it is in, which must be a staging copy.
 * Prints {"customers":N,"guests":N,"skipped":N}. Exit: 0 done, 1 failed, 2 not a staging copy or bad input.
 *
 * Usage: php cli/staging-erasures.php [--config=/srv/shop-private/staging-copies/<id>.config.php] < erasures.json
 */

$options = cli_long_options($argv ?? [], ['config:']);
$configFile = (string)($options['config'] ?? '');
if ($configFile !== '') {
    // Only a file the live shop wrote: in its private staging-copies/ directory, this user's, writable by nobody else.
    $real = realpath($configFile);
    $stat = $real !== false ? @lstat($real) : false;
    $owner = function_exists('posix_geteuid') ? posix_geteuid() : null;
    if ($real === false || is_link($configFile) || !is_array($stat) || ($stat['mode'] & 0170000) !== 0100000 || ($stat['mode'] & 0022) !== 0
        || ($owner !== null && (int)$stat['uid'] !== $owner) || !preg_match('#/staging-copies/[0-9a-f]{20}\.config\.php$#D', str_replace('\\', '/', $real))) {
        fwrite(STDERR, "--config must be a staging copy's config recorded by the live shop (private-dir/staging-copies/<id>.config.php)\n");
        exit(2);
    }
    define('BBE_STAGING_CONFIG_FILE', $real);
}
require_once __DIR__ . '/../src/autoload.php';

if (!StagingGuard::active()) {
    fwrite(STDERR, "Not a staging copy: live erasures are applied only to one\n");
    exit(2);
}
$erasures = json_decode((string)stream_get_contents(STDIN), true);
if (!is_array($erasures) || !array_is_list($erasures)) {
    fwrite(STDERR, "Expected a JSON list of erasures on stdin\n");
    exit(2);
}
try {
    echo json_encode(StagingErasures::apply($erasures)), "\n";
} catch (Throwable $e) {
    Logger::exception('staging.erasures_failed', $e);
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
exit(0);
