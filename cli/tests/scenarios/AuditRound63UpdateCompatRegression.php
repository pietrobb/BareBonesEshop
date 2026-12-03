<?php

// Review round 28 (R63), finding 9 (goal #667): the static check of what a signed update from 2.1.x runs under the old
// updater's preloaded classes missed \Class::method() (one T_NAME_FULLY_QUALIFIED token), new X() and the methods called
// on the object it makes, and the code the old updater itself runs after the swap: Migrator, loaded only then, reached
// \FileSystem::noFileLocks(), which the preloaded 2.1.x FileSystem lacks ("Call to undefined method" on a file system
// without flock instead of the reason). The gate compared only class names with the recorded fixture, not the API.
echo "\n--- Audit round 63: the update compatibility check follows \\Class::, new X() and the old updater's calls after the swap ---\n";
require_once TEST_CLI_DIR . '/tests/UpdaterCompat.php';
$r63uRepo = dirname(TEST_CLI_DIR);
$r63uRoot = test_fixture_path('r63-update-compat');
mkdir($r63uRoot . '/tree/src', 0700, true);
mkdir($r63uRoot . '/tree/migrations', 0700, true);
mkdir($r63uRoot . '/migrator/src', 0700, true);
mkdir($r63uRoot . '/migrator/migrations', 0700, true);

try {
    $r63uFixture = json_decode((string)file_get_contents(TEST_CLI_DIR . '/tests/fixtures/updater-preloaded-api.json'), true);
    $r63uReleases = is_array($r63uFixture['releases'] ?? null) ? $r63uFixture['releases'] : [];
    $r63u212 = $r63uReleases['2.1.2'] ?? ['migrations' => [], 'classes' => []];
    assert_true($r63uReleases !== [] && array_filter($r63uReleases, static fn(array $r): bool => !in_array('Migrator::apply', $r['after_entries'] ?? [], true)
        || !in_array('Migrator', $r['loaded_after'] ?? [], true)) === [],
        'R63 compat: the fixture records, for every 2.1.x updater, that it loads Migrator after the swap and calls Migrator::apply()');
    assert_true(!in_array('noFileLocks', $r63u212['classes']['FileSystem']['methods'] ?? ['noFileLocks'], true),
        'R63 compat: the 2.1.2 updater has its own FileSystem loaded, without noFileLocks()');
    $r63uPdo = array_map(static fn(array $r): array => [$r['classes']['ShopPDO']['methods'] ?? null, $r['classes']['ShopPDO']['constants'] ?? null], $r63uReleases);
    assert_true($r63uPdo !== [] && array_filter($r63uPdo, static fn(array $api): bool => !is_array($api[0]) || !in_array('beginTransaction', $api[0], true)
        || in_array('prepare', $api[0], true) || in_array('getAvailableDrivers', $api[0], true) || $api[1] !== []) === [],
        'R63 compat: the fixture records the members ShopPDO declares (beginTransaction), not those PDO gives it, which differ by PHP version (was: recorded on PHP 8.1, the gate failed on 8.3)');
    foreach ($r63uReleases as $r63uVersion => $r63uRelease) {
        assert_equals([], (new UpdaterCompat($r63uRepo))->findings($r63uRelease),
            "R63 compat: nothing the {$r63uVersion} updater runs after the swap (migrations and its own calls) reaches a member its loaded classes lack");
    }

    // Migrator as main had it (no method_exists guard), started from the old updater's Migrator::apply().
    $r63uMigrator = (string)file_get_contents($r63uRepo . '/src/Migrator.php');
    $r63uUnguarded = preg_replace("/method_exists\\('FileSystem', 'noFileLocks'\\) \\? (\\\\FileSystem::noFileLocks\\(\\\$this->lockFile\\))\\s*:[^;]*;/", '$1);', $r63uMigrator, 1, $r63uReplaced);
    file_put_contents($r63uRoot . '/migrator/src/Migrator.php', (string)$r63uUnguarded);
    $r63uMain = (new UpdaterCompat($r63uRoot . '/migrator'))->findings(['after_entries' => ['Migrator::apply']] + $r63u212);
    assert_true($r63uReplaced === 1 && array_filter($r63uMain, static fn(string $f): bool => str_contains($f, 'FileSystem::noFileLocks')
        && str_contains($f, 'the Migrator::apply call of the old updater')) !== [],
        'R63 compat: main\'s unguarded \\FileSystem::noFileLocks() in the lock of Migrator::apply() is reported (was: not seen) (' . implode(' | ', $r63uMain) . ')');
    file_put_contents($r63uRoot . '/migrator/src/Migrator.php', $r63uMigrator);
    $r63uFixed = (new UpdaterCompat($r63uRoot . '/migrator'))->findings(['after_entries' => ['Migrator::apply']] + $r63u212);
    assert_true(array_filter($r63uFixed, static fn(string $f): bool => str_contains($f, 'noFileLocks')) === [],
        'R63 compat: the method_exists() guard in Migrator clears it (' . implode(' | ', $r63uFixed) . ')');

    // R71 (review round 30, R63 h): an entry this release does not declare is reported, not skipped.
    $r71hFindings = array_values(array_filter((new UpdaterCompat($r63uRoot . '/migrator'))->findings(['after_entries' => [
        'Migrator::apply', 'Migrator::__construct', 'Migrator::LOCK_FILENAME', 'Migrator::class', 'Migrator::applyAll', 'R71Gone::run',
    ]] + $r63u212), static fn(string $f): bool => !str_contains($f, ' via ')));
    assert_equals([
        'Migrator::applyAll is called by the old updater after the swap but this release does not declare it',
        'R71Gone::run is called by the old updater after the swap but this release does not declare it',
    ], $r71hFindings, 'R71 R63 h: an after-the-swap call of the old updater into a method or class this release no longer has is a finding; a method, constructor, constant or ::class it has is not (was: skipped silently)');

    // new X() runs X's constructor; $x = new X() and (new X())->m() are followed into X's methods.
    file_put_contents($r63uRoot . '/tree/src/R63Made.php', "<?php\nfinal class R63Made {\n"
        . "    public function __construct() { \\DataOverrides::readStores(); }\n"
        . "    public function go(): void { DataOverrides::readRegularFile('x'); }\n"
        . "    public function go2(): void { \\Security::typedText('x'); }\n"
        . "    public function quiet(): void { DataOverrides::readStores(); }\n}\n");
    file_put_contents($r63uRoot . '/tree/src/R63Maker.php', "<?php\nfinal class R63Maker {\n"
        . "    public static function run(): void { \$made = new R63Made(); \$made->go(); (new R63Made())->go2(); }\n}\n");
    file_put_contents($r63uRoot . '/tree/migrations/20991231000000_r63_probe.php',
        "<?php\nreturn new class { public function up(PDO \$db, bool \$isSqlite): void { R63Maker::run(); } };\n");
    $r63uProbe = (new UpdaterCompat($r63uRoot . '/tree'))->findings(['after_entries' => []] + $r63u212);
    sort($r63uProbe);
    assert_equals([
        'src/R63Made.php:3 DataOverrides::readStores via R63Made::__construct <- R63Maker::run <- migration 20991231000000_r63_probe::up',
        'src/R63Made.php:4 DataOverrides::readRegularFile via R63Made::go <- R63Maker::run <- migration 20991231000000_r63_probe::up',
        'src/R63Made.php:5 Security::typedText via R63Made::go2 <- R63Maker::run <- migration 20991231000000_r63_probe::up',
    ], $r63uProbe, 'R63 compat: \\DataOverrides:: in a constructor new X() runs, and the methods called on $x = new X() and (new X()) are reported; a method nothing calls is not');

    // The old updater's cli/update.php builds the Migrator in a plain function: code outside a class is read as {main}.
    file_put_contents($r63uRoot . '/update.php', "<?php\nfunction updateMigrationRunner(string \$root): Closure {\n"
        . "    return static function () use (\$root): void { \$migrator = new Migrator(Db::get(), \$root); \$migrator->apply(); };\n}\n");
    $r63uCalls = array_column((UpdaterCompat::functionsOf($r63uRoot . '/update.php')['{main}::updateMigrationRunner'] ?? ['calls' => []])['calls'], 0);
    assert_equals(['Migrator::__construct', 'Db::get', 'Migrator::apply'], $r63uCalls,
        'R63 compat: a plain function of the old cli/update.php records new Migrator(), Db::get() and $migrator->apply() (was: skipped)');
} catch (Throwable $e) {
    assert_true(false, 'R63 compat analysis (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}

// The gate checks the recorded API, not only the class names, and runs as root (finding 10).
$r63uGate = (string)file_get_contents($r63uRepo . '/cli/test-release-upgrade.php');
assert_true(str_contains($r63uGate, 'releaseUpgradeApi($fixed[\'classes\'][$class]) !== releaseUpgradeApi($api)')
    && str_contains($r63uGate, "'after_entries' => \$entries"),
    'R63 gate: a fixture recording another API of a preloaded class, or missing a class or call after the swap, fails the gate');
assert_true(substr_count($r63uGate, 'tar -x --no-same-permissions') === 2 && str_contains($r63uGate, "\$updateEnv['BBE_INSTALLED_ROOT'] = \$shop"),
    'R63 gate: run as root, the exported trees get the umask (was: the archive\'s 0664) and the 2.1.x updater is told the shop (BBE_INSTALLED_ROOT)');
