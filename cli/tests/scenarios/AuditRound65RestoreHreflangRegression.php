<?php
$pdo ??= test_commerce_fixture();

// Review round 25 (R65):
//  medium 7: cli/restore.php --force wrote a forged backup's files over the shop's downloads and invoice PDFs: paying
//            customers downloaded the forged e-book, an issued invoice came back with another IBAN;
//  medium 6: a second store of one language and country (an added /at store in German whose country stayed empty, so
//            de-DE like the German store) got no hreflang code, its prefix was then not stripped: its pages announced
//            /en/at/, /cs/at/ (404) and the sitemap gave it the German code its pages do not have.
echo "\n--- R65 restore --force keeps invoices and downloads; hreflang of a second store of one language and country ---\n";

$r65rRoot = sys_get_temp_dir() . '/bbe-r65r-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($r65rRoot, 0700, true);
$r65rRm = static function (string $path) use (&$r65rRm): void {
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') $r65rRm($path . '/' . $entry);
    }
    @rmdir($path);
};
$r65rShop = $r65rRoot . '/shop';
$r65rData = $r65rRoot . '/data';
$r65rInvoice = $r65rData . '/invoices/2026/11/F2026-0007.pdf';
$r65rLost = $r65rData . '/invoices/2026/11/F2026-0008.pdf';
$r65rBook = $r65rData . '/downloads/7/novel.epub';
@mkdir($r65rShop, 0700, true);
@mkdir(dirname($r65rInvoice), 0700, true);
@mkdir(dirname($r65rBook), 0700, true);
file_put_contents($r65rShop . '/config.php', "<?php return ['db_name' => 'r65'];");
$r65rAppCfg = ['private_runtime_dir' => $r65rData, 'jobs_dir' => $r65rData . '/jobs', 'invoice_storage_dir' => $r65rData . '/invoices',
    'uploads_dir' => $r65rShop . '/uploads', 'gdpr_salt_file' => $r65rData . '/gdpr_salt', 'digital_assets_base_dir' => $r65rData . '/downloads'];
$r65rPdo = new PDO('sqlite:' . $r65rRoot . '/files.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$r65rPdo->exec('CREATE TABLE x (id INTEGER PRIMARY KEY)');
try {
    BackupService::init($r65rPdo, ['enabled' => true, 'storage' => 'local', 'compression' => false, 'auto_gc_on_backup' => false,
        'retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'minimum_kept' => 5], 'storage_dir' => $r65rRoot . '/backups',
        'recovery_dir' => $r65rRoot . '/recovery', 'files' => BackupService::defaultFileSources($r65rAppCfg, $r65rShop)], $r65rShop);
    // The backup holds what a forger put there; the live shop holds what its customers and the tax office got.
    file_put_contents($r65rInvoice, '%PDF forged IBAN SK00 6666');
    file_put_contents($r65rLost, '%PDF F2026-0008');
    file_put_contents($r65rBook, 'forged e-book');
    $r65rPath = (string)BackupService::create(['label' => 'manual'])['remote_path'];
    file_put_contents($r65rInvoice, '%PDF issued IBAN SK31 1200');
    file_put_contents($r65rBook, 'the e-book customers paid for');
    unlink($r65rLost);

    $r65rForced = BackupService::restoreFiles($r65rPath, ['force' => true]);
    clearstatcache();
    $r65rAside = (string)($r65rForced['aside_dir'] ?? '');
    assert_equals(['%PDF issued IBAN SK31 1200', 'the e-book customers paid for'], [(string)file_get_contents($r65rInvoice), (string)file_get_contents($r65rBook)],
        'R65 medium 7: with --force a differing invoice PDF and download stay as they are (was: the backup\'s written over them)');
    assert_equals([['downloads/7/novel.epub', 'invoices/2026/11/F2026-0007.pdf'], []], [array_values(array_intersect(['downloads/7/novel.epub', 'invoices/2026/11/F2026-0007.pdf'], (array)($r65rForced['kept_live'] ?? []))), (array)($r65rForced['overwritten'] ?? null)],
        'R65 medium 7: they are reported as kept, not overwritten');
    assert_true($r65rAside !== '' && (string)@file_get_contents($r65rAside . '/invoices/2026/11/F2026-0007.pdf') === '%PDF forged IBAN SK00 6666'
        && (string)@file_get_contents($r65rAside . '/downloads/7/novel.epub') === 'forged e-book'
        && ($r65rForced['destinations']['invoices/2026/11/F2026-0007.pdf']['live'] ?? null) === $r65rInvoice,
        'R65 medium 7: the backup\'s copies are in the private recovery directory, each with where the live file is');
    assert_equals('%PDF F2026-0008', (string)@file_get_contents($r65rLost), 'R65 medium 7: an invoice PDF the shop lost still comes back from the backup');

    $r65rAgain = BackupService::restoreFiles($r65rPath);
    assert_true(in_array('invoices/2026/11/F2026-0007.pdf', (array)($r65rAgain['kept_live'] ?? []), true),
        'R65 medium 7: without --force the restore goes through as well and keeps the live invoice (no conflict to force)');
} catch (Throwable $e) {
    assert_true(false, 'R65 restore (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    BackupService::reset();
    $r65rPdo = null;
    gc_collect_cycles();
}
$r65rRm($r65rRoot);
$r65rCli = (string)file_get_contents(TEST_CLI_DIR . '/restore.php') . (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/RestoreRun.php');
assert_true(str_contains($r65rCli, "\$files['kept_live']") && str_contains($r65rCli, 'kept live:'),
    'R65 medium 7: cli/restore.php names the kept invoice PDFs and downloads and where the backup\'s copies are');

// Medium 6: the example stores and an added /at store in German that has no country of its own (DE, as the German store).
$r65hStoresProp = new ReflectionProperty(Bootstrap::class, 'stores');
$r65hStoresBefore = $r65hStoresProp->getValue();
$r65hHref = static function (string $href): string {
    $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5);
    $appUrl = Security::configuredAppUrl();
    if ($appUrl !== null && str_starts_with($href, $appUrl)) return substr($href, strlen($appUrl));
    return substr($href, strlen(Template::baseUrl()));
};
try {
    $r65hCfg = json_decode((string)file_get_contents(dirname(TEST_CLI_DIR) . '/stores.example.json'), true);
    foreach ($r65hCfg['stores'] as $r65hId => $r65hStore) $r65hCfg['stores'][$r65hId]['public'] = true;
    $r65hCfg['stores']['at'] = ['url_prefix' => '/at', 'name' => 'R65 AT'] + $r65hCfg['stores']['de'];
    unset($r65hCfg['stores']['at']['country']);
    $r65hStoresProp->setValue(null, $r65hCfg);
    StoreContext::activate(StoreContext::resolve($r65hCfg, '/at/', '', 'at'));

    $r65hAlt = Bootstrap::hreflangAlternates('/at/?page=contact');
    preg_match_all('#hreflang="([^"]+)" href="([^"]*)"#', (string)(new ReflectionMethod(StorefrontSeo::class, 'hreflang'))->invoke(null, $r65hAlt), $r65hM);
    $r65hPage = array_combine($r65hM[1], array_map($r65hHref, $r65hM[2]));
    $r65hBroken = array_filter($r65hPage, static fn(string $href): bool => preg_match('#^/[a-z]{2}/at(/|$)#', $href) === 1);
    // R66 (review 26, low): the /at page announces itself under the shared de-DE (self-reference); was: de-DE → /de/.
    assert_equals(['/', [], '/at/?page=contact', '/en/?page=contact'], [Bootstrap::hreflangAlternates('/at/')['pathNoPrefix'], $r65hBroken, $r65hPage['de-DE'] ?? null, $r65hPage['en'] ?? null],
        'R65 medium 6 + R66: the /at page strips its own prefix, links the English page and refers to itself under de-DE (was: /de/at/, /en/at/, /cs/at/ — 404): ' . json_encode($r65hPage));
    StoreContext::activate(StoreContext::resolve($r65hCfg, '/de/', '', 'de'));
    preg_match_all('#hreflang="([^"]+)" href="([^"]*)"#', (string)(new ReflectionMethod(StorefrontSeo::class, 'hreflang'))->invoke(null, Bootstrap::hreflangAlternates('/de/?page=contact')), $r65hM);
    $r65hDe = array_combine($r65hM[1], array_map($r65hHref, $r65hM[2]));
    assert_equals('/de/?page=contact', $r65hDe['de-DE'] ?? null, 'R66: the first German store keeps de-DE on its own pages: ' . json_encode($r65hDe));
    StoreContext::activate(StoreContext::resolve($r65hCfg, '/at/', '', 'at'));

    // The sitemap gives the /at home page the alternates its page announces (was: hreflang "de" → /at/ the page has not).
    preg_match_all('#hreflang="([^"]+)" href="([^"]*)"#', (string)(new ReflectionMethod(StorefrontSeo::class, 'hreflang'))->invoke(null, Bootstrap::hreflangAlternates('/at/')), $r65hM);
    $r65hHome = array_combine($r65hM[1], array_map($r65hHref, $r65hM[2]));
    ksort($r65hHome);
    $r65hXml = Sitemap::xml('https://shop.r65.example');
    preg_match('#<url>\s*<loc>https://shop\.r65\.example/at/</loc>(.*?)</url>#s', $r65hXml, $r65hEntry);
    preg_match_all('#hreflang="([^"]+)" href="https://shop\.r65\.example([^"]*)"#', $r65hEntry[1] ?? '', $r65hM);
    $r65hSitemap = array_combine($r65hM[1], $r65hM[2]);
    ksort($r65hSitemap);
    assert_true(($r65hEntry[1] ?? null) !== null && $r65hSitemap === $r65hHome,
        'R65 medium 6: the sitemap lists /at/ with the alternates its page has: ' . json_encode($r65hSitemap) . ' vs page ' . json_encode($r65hHome));
} catch (Throwable $e) {
    assert_true(false, 'R65 hreflang (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}
$r65hStoresProp->setValue(null, $r65hStoresBefore);
Bootstrap::initStoreContext('/', '', 'default');
