<?php

// Review round 28 (R69, medium 2): live's staging maintenance runs cli/staging-erasures.php on a copy's config, so a
// failure is logged into the copy's private directory — which the staging account owns. A symlink planted there as
// logs/application.jsonl made live append "staging.erasures_failed" to any file live may write (verified on a file in
// the web root; the database or gdpr_salt alike). The structured log now writes only to a regular file at exactly its
// path: never through a symlink (file or directory), never creating a link's target, never to a hard-linked file.
echo "\n--- R69 log: the structured log never follows a symlink or a hard link ---\n";
$r69lBase = test_fixture_path('r69-log');
mkdir($r69lBase . '/private/logs', 0700, true);
mkdir($r69lBase . '/web', 0700, true);
$r69lVictim = $r69lBase . '/web/index.php';
file_put_contents($r69lVictim, "<?php echo 'shop';\n");
$r69lConfig = new ReflectionProperty(Logger::class, 'config');
$r69lPrevious = $r69lConfig->getValue();
$r69lWrite = static function (string $logFile) use ($r69lConfig): bool {
    $r69lConfig->setValue(null, ['structured_log_file' => $logFile]);
    $previousErrorLog = (string)ini_get('error_log');
    ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
    try {
        return Logger::write('error', 'staging.erasures_failed', ['exception' => 'RuntimeException']);
    } finally {
        ini_set('error_log', $previousErrorLog);
    }
};
$r69lCan = function_exists('symlink') && @symlink($r69lVictim, $r69lBase . '/probe-link') && @unlink($r69lBase . '/probe-link');
try {
    if (!$r69lCan) {
        echo "  [SKIP] R69 log: symlinks are not available here\n";
    } else {
        // A symlinked log file: nothing written to its target.
        symlink($r69lVictim, $r69lBase . '/private/logs/application.jsonl');
        $r69lViaFile = $r69lWrite($r69lBase . '/private/logs/application.jsonl');
        // A dangling symlink: its target is not created.
        unlink($r69lBase . '/private/logs/application.jsonl');
        symlink($r69lBase . '/web/created.php', $r69lBase . '/private/logs/application.jsonl');
        $r69lViaDangling = $r69lWrite($r69lBase . '/private/logs/application.jsonl');
        // A symlinked log directory.
        mkdir($r69lBase . '/private2', 0700);
        symlink($r69lBase . '/web', $r69lBase . '/private2/logs');
        $r69lViaDir = $r69lWrite($r69lBase . '/private2/logs/application.jsonl');
        // The rotation lock file through a symlink is not created either.
        mkdir($r69lBase . '/private3/logs', 0700, true);
        file_put_contents($r69lBase . '/private3/logs/application.jsonl', str_repeat('x', 100));
        symlink($r69lBase . '/web/lock.php', $r69lBase . '/private3/logs/application.jsonl.lock');
        $r69lConfig->setValue(null, ['structured_log_file' => $r69lBase . '/private3/logs/application.jsonl', 'structured_log_max_bytes' => 10]);
        Logger::info('r69.rotation', []);
        clearstatcache();
        assert_equals([false, false, false, "<?php echo 'shop';\n", false, false, false],
            [$r69lViaFile, $r69lViaDangling, $r69lViaDir, (string)file_get_contents($r69lVictim), is_file($r69lBase . '/web/created.php'),
                is_file($r69lBase . '/web/application.jsonl'), is_file($r69lBase . '/web/lock.php')],
            'R69 log: a symlinked log file, dangling link, log directory or rotation lock writes and creates nothing outside the log directory');
    }
    // A hard link to another file (where protected_hardlinks is off): not appended to.
    $r69lHard = $r69lBase . '/private4/logs';
    mkdir($r69lHard, 0700, true);
    if (function_exists('link') && @link($r69lVictim, $r69lHard . '/application.jsonl')) {
        assert_equals([false, "<?php echo 'shop';\n"], [$r69lWrite($r69lHard . '/application.jsonl'), (string)file_get_contents($r69lVictim)],
            'R69 log: a log file hard-linked to another file is not appended to');
    }
    // An ordinary log: created as a regular file, appended to, rotated.
    $r69lOwn = $r69lBase . '/private5/logs/application.jsonl';
    assert_equals([true, true, 2], [$r69lWrite($r69lOwn), $r69lWrite($r69lOwn), substr_count((string)file_get_contents($r69lOwn), 'staging.erasures_failed')],
        'R69 log: an ordinary structured log is created and appended to');
} finally {
    $r69lConfig->setValue(null, $r69lPrevious);
    $r69lRemove = static function (string $path) use (&$r69lRemove): void {
        if (is_link($path) || is_file($path)) { @unlink($path); return; }
        foreach (scandir($path) ?: [] as $entry) if ($entry !== '.' && $entry !== '..') $r69lRemove($path . '/' . $entry);
        @rmdir($path);
    };
    $r69lRemove($r69lBase);
}
