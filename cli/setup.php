<?php
require_once __DIR__ . '/cli-only.php';

$argv = $_SERVER['argv'] ?? [];
$command = (string)($argv[1] ?? 'doctor');
$json = in_array('--json', $argv, true);
$strict = in_array('--strict', $argv, true);
$root = dirname(__DIR__);
$usage = 'Usage: php cli/setup.php install|doctor|apply|repair-oss-cache|shipping-import [--json] [--strict]; shipping-import --from=FILE [--force] copies the Standard/Express settings of a hand-edited shipping.json (copied aside, the shipped file restored) to Admin → Shipping; doctor --oss-cache is an explicit deep audit; repair-oss-cache --writers-stopped requires all writers stopped and drained plus a database backup. Install: --app-url=URL --admin-email=ADDRESS --admin-username=NAME --db-driver=sqlite|mysql --db-host=HOST --db-port=PORT --db-name=NAME --db-user=USER (password in BBE_DB_PASSWORD).';

// R38 (low): "install --help" ran a real installation (config.php, migrations) in the checkout it was asked about. Help
// prints the usage; an install switch it does not know (a typo, --dry-run) refuses instead of installing anyway.
if (in_array($command, ['help', '--help', '-h'], true) || array_intersect(['--help', '-h'], $argv) !== []) {
    echo $usage . "\n";
    exit(0);
}
if ($command === 'install') {
    $valued = ['--admin-username', '--app-url', '--admin-email', '--db-driver', '--db-host', '--db-port', '--db-name', '--db-user'];
    $unknown = [];
    $args = array_values(array_slice($argv, 2));
    for ($i = 0; $i < count($args); $i++) {
        [$name] = explode('=', (string)$args[$i], 2);
        if (in_array($name, ['--json', '--strict'], true)) continue;
        if (!in_array($name, $valued, true)) { $unknown[] = (string)$args[$i]; continue; }
        if (!str_contains((string)$args[$i], '=')) $i++; // "--db-host HOST" (cli_long_options)
    }
    if ($unknown !== []) {
        fwrite(STDERR, 'Unknown install argument ' . implode(', ', $unknown) . "; nothing was installed.\n" . $usage . "\n");
        exit(2);
    }
}

// install runs before anything reads config.php or the bundled BBF forms library.
if ($command === 'install') {
    require_once __DIR__ . '/../src/Setup.php';
    require_once __DIR__ . '/../src/DataOverrides.php';
    $options = cli_long_options($argv, ['admin-username:', 'app-url:', 'admin-email:', 'db-driver:', 'db-host:', 'db-port:', 'db-name:', 'db-user:']);
    $adminUsername = trim((string)($options['admin-username'] ?? ''));
    // The database password, like the admin's, never travels in arguments (visible in the process list and shell history).
    $database = ['driver' => (string)($options['db-driver'] ?? ''), 'host' => (string)($options['db-host'] ?? ''), 'port' => (string)($options['db-port'] ?? ''),
        'name' => (string)($options['db-name'] ?? ''), 'user' => (string)($options['db-user'] ?? ''), 'password' => (string)(getenv('BBE_DB_PASSWORD') ?: '')];
    $log = static function (string $line) use ($json): void {
        fwrite($json ? STDERR : STDOUT, $line . "\n");
    };
    // Child output is returned, not echoed: JSON is parsed and the owner's TOTP secret is printed once.
    // $doctorReport: the child is setup.php doctor, whose exit 1 with a checklist means "not ready yet", not a failure.
    $run = static function (array $args, string $label, bool $echo = false, bool $doctorReport = false) use ($root, $log): string {
        $errFile = tempnam(sys_get_temp_dir(), 'bbe-setup');
        $process = proc_open(array_merge([PHP_BINARY], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, $root);
        if (!is_resource($process)) throw new RuntimeException("Cannot start {$label}");
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        $err = (string)@file_get_contents($errFile);
        @unlink($errFile);
        if ($doctorReport && $code === 1 && is_array(json_decode($out, true)['checks'] ?? null)) $code = 0;
        foreach (preg_split('/\R/', rtrim(($echo || $code !== 0 ? $out : '') . $err)) ?: [] as $line) if ($line !== '') $log('  ' . $line);
        if ($code !== 0) throw new RuntimeException("{$label} failed (exit {$code})");
        return $out;
    };
    $steps = [];
    try {
        if (!Setup::bundledFormsPresent($root)) throw new RuntimeException('vendor/bbf is missing. ' . Setup::SUBMODULE_ACTION);
        if ($adminUsername !== '' && (string)(getenv('BBE_ADMIN_PASSWORD') ?: '') === '') {
            throw new RuntimeException('--admin-username needs BBE_ADMIN_PASSWORD in the process environment');
        }
        $log('[1/4] config.php');
        $dbValues = Setup::databaseValues($database);
        if (($dbValues['db_driver'] ?? '') === 'mysql' && !is_file($root . '/config.php')) {
            // Checked before config.php exists: a typo must not leave a config that a re-run would keep ("unchanged").
            $problem = Setup::mysqlProblem($dbValues + (require $root . '/config.example.php'));
            if ($problem !== null) throw new RuntimeException($problem . ' (config.php not written; fix the --db-* switches or BBE_DB_PASSWORD)');
        }
        $steps['config'] = Setup::createConfig($root, trim((string)($options['app-url'] ?? '')), trim((string)($options['admin-email'] ?? '')), $database);
        $log('  ' . $steps['config']['action']);
        $ignored = array_values(array_filter(['app-url', 'admin-email', 'db-driver', 'db-host', 'db-port', 'db-name', 'db-user'], static fn(string $s): bool => trim((string)($options[$s] ?? '')) !== ''));
        $ignored = array_map(static fn(string $s): string => '--' . $s, $ignored);
        if ($steps['config']['action'] === 'unchanged' && $ignored !== []) {
            $steps['config']['warnings'][] = 'config.php already exists, so ' . implode(', ', $ignored) . ' were not applied: edit config.php instead.';
        }
        foreach ($steps['config']['warnings'] ?? [] as $warning) $log('  WARNING: ' . $warning);
        $log('[2/4] private runtime paths');
        $steps['apply'] = json_decode($run(['cli/setup.php', 'apply', '--json'], 'setup apply'), true)['changes'] ?? [];
        $log('[3/4] database schema, admin forms and import templates');
        // R14 #6: read before migrating. A new config.php over an existing database (lost config, new checkout over the
        // old private data) has no gateway keys yet: switching "keyless" online methods off there disabled a live
        // shop's card and GoPay payments.
        $freshDatabase = $steps['config']['action'] === 'created'
            && (json_decode($run(['cli/setup.php', 'database-fresh'], 'database check'), true)['fresh'] ?? false) === true;
        $run(['cli/migrate.php'], 'migrate', true);
        $run(['cli/schema-build.php'], 'schema-build', true);
        $steps['schema'] = 'applied';
        // A fresh config.php over an existing database carries a new admin_identity_key that cannot open the existing
        // admins' MFA secrets: undo, do not lock them out.
        if ($steps['config']['action'] === 'created') {
            $keyCheck = array_values(array_filter(json_decode($run(['cli/setup.php', 'doctor', '--json'], 'setup doctor', false, true), true)['checks'] ?? [], static fn(array $c): bool => $c['name'] === 'admin.mfa_key'))[0] ?? null;
            if (($keyCheck['status'] ?? 'pass') === 'fail') {
                @unlink($root . '/config.php');
                $steps['config']['action'] = 'removed';
                throw new RuntimeException('The database already has admin accounts whose MFA secrets need the previous admin_identity_key; the new config.php was removed. Restore the previous config.php (or set BBE_ADMIN_IDENTITY_KEY) and run install again.');
            }
        }
        if ($freshDatabase) {
            $steps['payments_off'] = json_decode($run(['cli/setup.php', 'install-payments'], 'install payments'), true) ?: [];
            if ($steps['payments_off'] !== []) $log('  online payment switched off until its keys are set (Admin → Payments): ' . implode(', ', $steps['payments_off']));
            // R59 (review round 24, finding 7): as the web installer, Standard 3.99 and Express 7.99 € start switched off
            // when the store has shipping methods of its own (was: only the web installer did).
            $steps['shipping_off'] = json_decode($run(['cli/setup.php', 'install-shipping'], 'install shipping'), true)['file'] ?? null;
            if ($steps['shipping_off'] !== null) $log('  Standard and Express delivery switched off until you set their prices (Admin → Shipping)');
        } elseif ($steps['config']['action'] === 'created') {
            $log('  existing database: payment methods left as they are (set the gateway keys in config.php)');
        }
        $existingAdmins = $adminUsername === '' ? [] : array_map(static fn(array $a): string => strtolower((string)($a['username'] ?? '')), json_decode($run(['cli/admin-user.php', 'list'], 'admin-user list'), true) ?: []);
        if ($adminUsername !== '' && in_array(strtolower($adminUsername), $existingAdmins, true)) {
            // A re-run keeps the existing owner (password, MFA and recovery codes) untouched.
            $log('[4/4] first owner account: ' . strtolower($adminUsername) . ' already exists, left unchanged');
            $steps['admin'] = 'exists';
        } elseif ($adminUsername !== '') {
            $log('[4/4] first owner account');
            $stores = DataOverrides::readStores($root, require $root . '/config.php');
            $admin = $run(['cli/admin-user.php', 'create', '--username=' . $adminUsername, '--role=owner', '--store=' . (string)($stores['default_store'] ?? 'default')], 'admin-user create');
            $steps['admin'] = json_decode($admin, true);
        } else {
            $log('[4/4] first owner account: skipped (BBE_ADMIN_PASSWORD=... php cli/setup.php install --admin-username=NAME, or php cli/admin-user.php create)');
            $steps['admin'] = 'skipped';
        }
        $doctor = json_decode($run(['cli/setup.php', 'doctor', '--json'], 'setup doctor', false, true), true);
    } catch (Throwable $e) {
        if ($json) echo json_encode(['status' => 'error', 'message' => $e->getMessage(), 'steps' => $steps], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        else fwrite(STDERR, 'Install failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
    if ($json) {
        echo json_encode(['status' => 'installed', 'steps' => $steps, 'doctor' => $doctor], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    } else {
        if (is_array($steps['admin'])) {
            echo "Owner account (store the TOTP secret and recovery codes now; they are not shown again):\n";
            echo json_encode($steps['admin'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            if (!empty($steps['admin']['uri'])) {
                if (function_exists('sapi_windows_vt100_support')) @sapi_windows_vt100_support(STDOUT, true);
                echo "Scan with an authenticator app (or type the secret above):\n" . Setup::terminalQr((string)$steps['admin']['uri']);
            }
        }
        foreach ($doctor['checks'] ?? [] as $check) {
            if ($check['status'] !== 'pass') echo '[' . strtoupper($check['status']) . "] {$check['name']}: {$check['message']}" . ($check['action'] !== '' ? " -> {$check['action']}" : '') . "\n";
        }
        echo "Installed. Doctor: {$doctor['status']} ({$doctor['counts']['pass']} pass, {$doctor['counts']['info']} info, {$doctor['counts']['warn']} warn, {$doctor['counts']['fail']} fail)\n";
        foreach ($steps['config']['warnings'] ?? [] as $warning) echo "WARNING: {$warning}\n";
        echo implode("\n", Setup::nextSteps(require $root . '/config.php')) . "\n";
    }
    exit($strict && ($doctor['status'] ?? '') !== 'ready' ? 1 : 0);
}

require_once __DIR__ . '/../src/autoload.php';

// Internal step of install, before migrating: a database without applied migrations is a new shop.
if ($command === 'database-fresh') {
    echo json_encode(['fresh' => Setup::databaseFresh(Db::get())]) . "\n";
    exit(0);
}

// Internal step of a fresh install: online methods whose gateway has no keys (the sample card method) start switched off.
if ($command === 'install-payments') {
    echo json_encode(PaymentReadiness::deactivateKeyless(Db::get(), require $root . '/config.php')) . "\n";
    exit(0);
}

// Internal step of a fresh install: the shipping.json methods start switched off beside the store's own (WebInstaller).
if ($command === 'install-shipping') {
    echo json_encode(['file' => WebInstaller::fileShippingMethodsOff(Db::get(), Bootstrap::stores(), require $root . '/config.php')]) . "\n";
    exit(0);
}

// R60 (review round 25, medium 3): the Standard/Express settings of a hand-edited shipping.json, copied aside before the
// shipped file was restored (for an update), into Admin → Shipping, so the shop does not go back to 3.99 € / 7.99 €.
if ($command === 'shipping-import') {
    $from = '';
    foreach (array_slice($argv, 2) as $arg) if (str_starts_with($arg, '--from=')) $from = substr($arg, 7);
    // The settings are laid over the shipped file: imported over an edited one, a zone the edit dropped would come back.
    if ($from === '' || Shipping::fileEdited()) {
        fwrite(STDERR, "shipping-import: copy the edited shipping.json aside (cp shipping.json ../shipping.json.edited), restore the shipped file"
            . " (git checkout shipping.json, or take it from the release), then run php cli/setup.php shipping-import --from=../shipping.json.edited\n");
        exit(1);
    }
    $config = require AppConfig::path($root);
    $edited = is_file($from) ? json_decode((string)file_get_contents($from), true) : null;
    if (!is_array($edited)) { fwrite(STDERR, "shipping-import: {$from} is not a readable shipping.json\n"); exit(1); }
    // R63 (review round 28, finding 5): the web installer's "switched off" (WebInstaller::fileShippingMethodsOff()) is no
    // setting of the merchant's: without this, the command the doctor names always asked for --force on such a shop.
    // A file it cannot read is not the installer's: its "switched off" stands in for settings that may be the merchant's.
    $saved = DataOverrides::shippingMethods($config);
    $existing = isset($saved['invalid']) ? $saved['methods'] : array_filter($saved['methods'] ?? [], static fn($m): bool => $m !== ['active' => false]);
    if ($existing !== [] && !in_array('--force', $argv, true)) {
        fwrite(STDERR, 'shipping-import: Admin → Shipping already has settings (' . DataOverrides::SHIPPING_METHODS . "); add --force to replace them\n");
        exit(1);
    }
    $import = Shipping::importSettings($edited, Shipping::fileConfig());
    // R63 (low c, open in R71): a method the installer switched off stays off; the import brings its prices and days
    // (was: switched on again by the file's "active", offering a delivery the merchant had turned down at installation).
    foreach (isset($saved['invalid']) ? [] : ($saved['methods'] ?? []) as $key => $setting) {
        if ($setting === ['active' => false] && isset($import['methods'][$key]) && $import['methods'][$key]['active'] !== false) {
            $import['methods'][$key]['active'] = false;
            $import['warnings'][] = "{$key}: stays switched off as the installer left it; switch it on in Admin → Shipping";
        }
    }
    // R65 (review round 25, low): values that are no setting are refused (was: saved as 0, "not served" or 3 cents).
    if ($import['errors'] !== []) {
        foreach ($import['errors'] as $error) fwrite(STDERR, "ERROR: {$error}\n");
        fwrite(STDERR, "shipping-import: nothing imported; correct {$from} and run the command again\n");
        exit(1);
    }
    if (!DataOverrides::saveShippingMethods($import['methods'], $config)) { fwrite(STDERR, "shipping-import: the data directory is not writable\n"); exit(1); }
    foreach ($import['warnings'] as $warning) fwrite(STDERR, "WARNING: {$warning}\n");
    echo json_encode(['status' => 'imported', 'from' => $from, 'methods' => $import['methods'], 'warnings' => $import['warnings']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
}

try {
    if ($command === 'doctor') {
        $result = Setup::doctor(ossCache: in_array('--oss-cache', $argv, true));
    } elseif ($command === 'apply') {
        $result = Setup::apply();
        $result['doctor'] = Setup::doctor();
    } elseif ($command === 'repair-oss-cache') {
        $result = OssThresholdCache::repair(Db::get(), in_array('--writers-stopped', $argv, true));
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"; exit(0);
    } else { throw new InvalidArgumentException($usage); }

    if ($json) {
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    } else {
        echo "BareBonesEshop merchant setup — {$command}\n";
        echo str_repeat('=', 42) . "\n";
        $doctor = $command === 'doctor' ? $result : $result['doctor'];
        foreach ($doctor['checks'] as $check) {
            echo '[' . strtoupper($check['status']) . "] {$check['name']}: {$check['message']}\n";
            // R38 (usability): a passing check needs no advice.
            if ($check['status'] !== 'pass' && $check['action'] !== '') echo "  -> {$check['action']}\n";
        }
        echo "Result: {$doctor['status']} ({$doctor['counts']['pass']} pass, {$doctor['counts']['info']} info, {$doctor['counts']['warn']} warn, {$doctor['counts']['fail']} fail)\n";
    }
    // A doctor that is not ready exits 1, so a deploy script stops on it (R16). apply reports what it changed: it fails
    // on an unready shop only with --strict, as install does.
    $doctor = $command === 'doctor' ? $result : $result['doctor'];
    exit(($command === 'doctor' || $strict) && $doctor['status'] !== 'ready' ? 1 : 0);
} catch (Throwable $e) {
    $error = ['status' => 'error', 'message' => $e->getMessage()];
    if ($json) echo json_encode($error, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    else fwrite(STDERR, 'Setup failed: ' . $e->getMessage() . "\n");
    exit(1);
}
