<?php

// R70 (review round 29, lows, translations): English and Slovak leftovers a merchant saw in another language.
// 1. The staging copy's "cleared on staging: …" line (in the admin's language) listed "feeds disabled (3)" and
//    "operational_incidents (not on this schema: HY000)" in English.
// 2. A web install in Czech (or any language but Slovak) kept the sample warehouse "Hlavný sklad".
// 3. Admin → Alerts & integrations → refresh Packeta: the flash read "SK: 1200, carriers: 4".
echo "\n--- R70: staging detach list, sample warehouse and Packeta refresh flash in the shop's language ---\n";

$r70tLocale = I18n::locale();
try {
    // 1. Staging: what the copy cleared, in the admin's language in the admin, in English on the command line.
    $r70tDb = new PDO('sqlite::memory:');
    $r70tDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $r70tDb->exec('CREATE TABLE queue_jobs (id INTEGER PRIMARY KEY)');
    $r70tDb->exec('INSERT INTO queue_jobs (id) VALUES (1), (2)');
    $r70tDb->exec('CREATE TABLE feeds (id INTEGER PRIMARY KEY, enabled INTEGER)');
    $r70tDb->exec('INSERT INTO feeds (id, enabled) VALUES (1, 1), (2, 1), (3, 0)');
    I18n::setLocale('sk');
    $r70tSk = StagingClone::localized(static fn(): array => StagingClone::detach($r70tDb));
    $r70tSkText = implode(', ', $r70tSk);
    assert_true(!preg_match('~feeds disabled|not on this schema|queue_jobs|event_outbox|admin_sessions|operational_incidents~', $r70tSkText)
        && str_contains($r70tSkText, I18n::t('admin.staging.msg.detach_queue_jobs') . ' (2)') && str_contains($r70tSkText, I18n::t('admin.staging.msg.detach_feeds') . ' (2)'),
        'R70 translations: what the staging copy cleared is listed in the admin\'s language (was: "feeds disabled (2)", "event_outbox (not on this schema: …)"): ' . $r70tSkText);
    $r70tDb->exec('INSERT INTO queue_jobs (id) VALUES (3)');
    $r70tCli = implode(', ', StagingClone::detach($r70tDb));
    assert_true(str_contains($r70tCli, 'queued jobs (1)') && str_contains($r70tCli, 'supplier feeds disabled (0)') && str_contains($r70tCli, 'not on this schema'),
        'R70 translations: the command line keeps English: ' . $r70tCli);
    I18n::setLocale($r70tLocale);

    // 2. The sample warehouse of a plain web install, in the shop's language (Slovak stays as seeded).
    $r70tRoot = test_fixture_path('r70t-install');
    @mkdir($r70tRoot, 0700, true);
    file_put_contents($r70tRoot . '/child.php', <<<'PHP'
<?php
[, $root, $locale, $country, $currency] = $argv;
require $root . '/src/autoload.php';
$db = new PDO('sqlite:' . __DIR__ . "/shop-{$locale}.sqlite");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
Db::init($db, 'sqlite');
(new Migrator($db, $root . '/migrations', __DIR__ . "/migrate-{$locale}.lock"))->apply();
Bootstrap::initStoreContext('/', '', 'default');
$stores = ['default_store' => 'default', 'stores' => ['default' => ['currency' => $currency, 'provider_scope' => 'default', 'default_locale' => $locale,
    'legal' => ['country' => $country]]]];
WebInstaller::priceInStoreCurrency($db, $stores);
WebInstaller::localizeSampleMethods($db, $stores);
echo 'r70t ' . json_encode($db->query("SELECT name FROM warehouses WHERE code = 'main'")->fetchColumn(), JSON_UNESCAPED_UNICODE) . "\n";
PHP);
    $r70tInstall = static function (string $locale, string $country, string $currency) use ($r70tRoot): string {
        $out = [];
        exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, $r70tRoot . '/child.php', dirname(TEST_CLI_DIR), $locale, $country, $currency])) . ' 2>&1', $out);
        foreach ($out as $line) {
            if (str_starts_with($line, 'r70t ')) return (string)json_decode(substr($line, 5), true);
        }
        return 'error: ' . substr(implode(' | ', $out), 0, 300);
    };
    assert_equals(['cs' => 'Hlavní sklad', 'de' => 'Hauptlager', 'en' => 'Main warehouse', 'sk' => 'Hlavný sklad'],
        ['cs' => $r70tInstall('cs', 'CZ', 'czk'), 'de' => $r70tInstall('de', 'DE', 'eur'), 'en' => $r70tInstall('en', 'US', 'usd'), 'sk' => $r70tInstall('sk', 'SK', 'eur')],
        'R70 translations: a web install names the sample warehouse in the shop\'s language (was: "Hlavný sklad" in a Czech shop)');

    // 3. The Packeta refresh flash names the home-delivery carriers in the admin's language.
    if (!function_exists('integrationsPacketaResult')) {
        if (!function_exists('adminFieldErrors')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
        require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Integrations.php';
    }
    if (!function_exists('integrationsPacketaResult')) throw new RuntimeException('no integrationsPacketaResult()');
    I18n::setLocale('cs');
    $r70tFlash = integrationsPacketaResult(['CZ' => 2400, 'SK' => 1200, 'carriers' => 4]);
    assert_equals('CZ: 2400, SK: 1200, ' . I18n::t('admin.integrations.packeta_carriers') . ': 4', $r70tFlash,
        'R70 translations: the Packeta refresh flash names the carriers in the admin\'s language (was: "carriers: 4")');
    assert_true(I18n::t('admin.integrations.packeta_carriers') !== 'admin.integrations.packeta_carriers' && !str_contains($r70tFlash, 'carriers'),
        'R70 translations: the carriers label is translated');
} catch (Throwable $e) {
    assert_true(false, 'R70 translations (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    I18n::setLocale($r70tLocale);
}
