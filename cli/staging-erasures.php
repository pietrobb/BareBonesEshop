<?php
require_once __DIR__ . '/cli-only.php';
/**
 * R66: run on a STAGING copy by the live shop's `php cli/staging-clone.php --maintain` (src/StagingErasures.php):
 * reads live's GDPR erasures (JSON on stdin: store, account id or salted e-mail hash) and erases the same people here.
 * Prints {"customers":N,"guests":N,"skipped":N}. Exit: 0 done, 1 failed, 2 not a staging copy or bad input.
 */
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
