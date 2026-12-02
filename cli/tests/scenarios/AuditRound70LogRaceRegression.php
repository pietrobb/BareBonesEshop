<?php

// Review round 29 (R70, medium 5): R69's structured log checked the log directory and the rotation lock for a symlink
// and then opened them by path (TOCTOU). The staging account, which owns a copy's private directory, swapped the log
// directory for a link to the live shop during writes: 2.7% of the lines went there; and a lock swapped for a link
// between the check and the open ('c' = O_CREAT) created any file, e.g. index.html in the web root. A second process
// swaps them in a loop while this one logs; nothing may be written or created outside the log directory.
echo "\n--- R70 log: a log directory or rotation lock swapped for a link during the write is not followed ---\n";
$r70lBase = test_fixture_path('r70-log');
$r70lConfig = new ReflectionProperty(Logger::class, 'config');
$r70lPrevious = $r70lConfig->getValue();
$r70lCan = PHP_OS_FAMILY !== 'Windows' && function_exists('symlink') && function_exists('proc_open');
// The swapper: until the stop file exists (at most 60 s), re-points the link $argv[1] between the directories $argv[2]
// and "$argv[2]-swapped" (atomically: a new link renamed over it; directory mode), or plants and removes a link
// $argv[1] → $argv[2] (lock mode).
$r70lSwapper = <<<'PHP'
[, $mode, $name, $target, $stop] = $argv;
touch($stop . '.started');
$deadline = microtime(true) + 60;
for ($i = 0; !file_exists($stop) && microtime(true) < $deadline; $i++) {
    if ($mode === 'dir') {
        foreach ([$target . '-swapped', $target] as $to) {
            @unlink($name . '.new');
            @symlink($to, $name . '.new');
            @rename($name . '.new', $name);
            usleep(50);
        }
    } else {
        @unlink($name);
        usleep(30);
        @symlink($target, $name);
        usleep(30);
    }
}
PHP;
$r70lRace = static function (string $mode, string $name, string $target, string $logFile, int $maxBytes, int $lines) use ($r70lBase, $r70lConfig, $r70lSwapper): array {
    $stop = $r70lBase . '/stop-' . $mode;
    $proc = proc_open([PHP_BINARY, '-r', $r70lSwapper, '--', $mode, $name, $target, $stop], [], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('cannot start the swapper');
    $r70lConfig->setValue(null, ['structured_log_file' => $logFile, 'structured_log_max_bytes' => $maxBytes, 'structured_log_max_files' => 2]);
    $previousErrorLog = (string)ini_get('error_log');
    ini_set('error_log', '/dev/null');
    $written = 0;
    try {
        for ($wait = 0; !file_exists($stop . '.started') && $wait < 500; $wait++) usleep(10000);
        // At least $lines lines and two seconds of writing while the swapper runs.
        $until = microtime(true) + 2.0;
        for ($i = 0; $i < $lines || microtime(true) < $until; $i++) {
            clearstatcache(true); // each line as a request of its own: nothing cached from the previous one
            $written += Logger::write('error', 'staging.erasures_failed', ['n' => $i]) ? 1 : 0;
        }
    } finally {
        ini_set('error_log', $previousErrorLog);
        touch($stop);
        proc_close($proc);
    }
    return [$written];
};
try {
    if (!$r70lCan) {
        echo "  [SKIP] R70 log: symlinks or proc_open are not available here\n";
    } else {
        // The log directory (private/current/logs) swapped for a link to the shop's directory while lines are written: the
        // staging account re-points "current" between its private directory and one whose "logs" links to the shop.
        mkdir($r70lBase . '/private/copy/logs', 0700, true);
        mkdir($r70lBase . '/private/copy-swapped', 0700, true);
        mkdir($r70lBase . '/web', 0700, true);
        symlink($r70lBase . '/web', $r70lBase . '/private/copy-swapped/logs');
        symlink($r70lBase . '/private/copy', $r70lBase . '/private/current');
        [$r70lWritten] = $r70lRace('dir', $r70lBase . '/private/current', $r70lBase . '/private/copy', $r70lBase . '/private/current/logs/application.jsonl', 0, 3000);
        clearstatcache();
        $r70lStray = array_values(array_diff(scandir($r70lBase . '/web') ?: [], ['.', '..']));
        $r70lInLog = substr_count((string)@file_get_contents($r70lBase . '/private/copy/logs/application.jsonl'), 'staging.erasures_failed');
        assert_equals([[], true], [$r70lStray, $r70lWritten > 0 && $r70lInLog === $r70lWritten],
            "R70 medium 5: with the log directory swapped for a link during writes nothing lands in the shop's directory (written {$r70lWritten}, in the log {$r70lInLog}; was: 2.7% of the lines)");

        // The rotation lock planted as a link to web/index.html between the check and the open: never created.
        mkdir($r70lBase . '/private2/logs', 0700, true);
        mkdir($r70lBase . '/web2', 0700, true);
        $r70lLog2 = $r70lBase . '/private2/logs/application.jsonl';
        file_put_contents($r70lLog2, str_repeat('x', 100));
        $r70lRace('lock', $r70lLog2 . '.lock', $r70lBase . '/web2/index.html', $r70lLog2, 10, 3000);
        clearstatcache();
        assert_equals([], array_values(array_diff(scandir($r70lBase . '/web2') ?: [], ['.', '..'])),
            'R70 medium 5: a rotation lock swapped for a link creates nothing (was: O_CREAT through the link, e.g. index.html in the web root)');

        // The log file itself planted as a dangling link while it is rotated away and created again: its target is never
        // created (was: fopen('x'), which PHP opens by the link's resolved target).
        mkdir($r70lBase . '/private3/logs', 0700, true);
        mkdir($r70lBase . '/web3', 0700, true);
        $r70lLog3 = $r70lBase . '/private3/logs/application.jsonl';
        $r70lRace('lock', $r70lLog3, $r70lBase . '/web3/index.html', $r70lLog3, 10, 3000);
        clearstatcache();
        assert_equals([], array_values(array_diff(scandir($r70lBase . '/web3') ?: [], ['.', '..'])),
            'R70 medium 5: a log file planted as a link while it is created creates nothing (was: the link\'s target, any file)');
    }
} catch (Throwable $e) {
    assert_true(false, 'R70 log race (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    $r70lConfig->setValue(null, $r70lPrevious);
    $r70lRemove = static function (string $path) use (&$r70lRemove): void {
        if (is_link($path) || is_file($path)) { @unlink($path); return; }
        foreach (scandir($path) ?: [] as $entry) if ($entry !== '.' && $entry !== '..') $r70lRemove($path . '/' . $entry);
        @rmdir($path);
    };
    if (is_dir($r70lBase) || is_link($r70lBase)) $r70lRemove($r70lBase);
}
