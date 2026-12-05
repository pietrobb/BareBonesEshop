<?php
// R36 OSS probe harness: boot a migrated SQLite / MySQL shop from the tree copy, helpers for orders/invoices.
// Env: R36_DRIVER=sqlite|mysql, R36_TARGET=<sqlite path | mysql db name>
define('R36_ROOT', __DIR__ . '/shop');
define('R36_DIR', __DIR__);
require R36_ROOT . '/src/autoload.php';
require_once R36_ROOT . '/src/Http/ApiHandlers.php';

function r36_pdo(string $driver, string $target, bool $create = false): PDO {
    if ($driver === 'mysql') {
        $db = new PDO('mysql:host=127.0.0.1;port=' . (getenv('MYPORT') ?: '3307') . ';charset=utf8mb4', 'bbe_ci', 'bbe-ci-pass', [PDO::ATTR_EMULATE_PREPARES => false]);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($create) { $db->exec("DROP DATABASE IF EXISTS `{$target}`"); $db->exec("CREATE DATABASE `{$target}` CHARACTER SET utf8mb4"); }
        $db->exec("USE `{$target}`");
    } else {
        if ($create && is_file($target)) unlink($target);
        $db = new ShopPDO('sqlite:' . $target); $db->exec('PRAGMA journal_mode = WAL');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA busy_timeout = 10000');
    }
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $db;
}

/** Store config: default (SK, EUR), at2 (EUR storefront of the same seller, its own scope), cz (CZK, own seller), hu, pl. */
function r36_stores(array $patch = []): array {
    $root = json_decode((string)file_get_contents(R36_ROOT . '/stores.example.json'), true);
    foreach ($root['stores'] as $id => &$s) { $s['oss_enabled'] = false; unset($s['sample']); }
    unset($s);
    $at2 = $root['stores']['default'];
    $at2['id'] = 'at2'; $at2['name'] = 'Woodle Outlet'; $at2['url_prefix'] = '/outlet'; $at2['catalog_scope'] = 'at2'; $at2['provider_scope'] = 'at2';
    $at2['legal'] = ['seller' => 'default', 'country' => 'SK'] + $at2['legal'];
    $root['stores']['at2'] = $at2;
    foreach ($patch as $path => $value) {
        $ref = &$root;
        foreach (explode('.', $path) as $k) { if (!isset($ref[$k]) || !is_array($ref[$k])) $ref[$k] = $ref[$k] ?? []; $ref = &$ref[$k]; }
        $ref = $value;
        unset($ref);
    }
    return $root;
}

function r36_boot(string $driver, string $target, bool $setup = false, array $storePatch = []): PDO {
    $db = r36_pdo($driver, $target, $setup);
    Db::init($db, $driver);
    if ($setup) (new Migrator($db, R36_ROOT . '/migrations', R36_DIR . '/tmp/migrate-' . getmypid() . '.lock'))->apply();
    Db::forgetSchema($db);
    $stores = r36_stores($storePatch);
    (new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores);
    if (method_exists('InvoiceService', 'setStoresConfigForTesting')) InvoiceService::setStoresConfigForTesting($stores);
    $config = require R36_ROOT . '/config.php';
    // R51: invoice PDFs per database (a shared storage makes the restore guard skip numbers: gaps)
    $invDir = R36_DIR . '/tmp/inv-' . md5($driver . $target);
    if ($setup && is_dir($invDir)) exec('rm -rf ' . escapeshellarg($invDir));
    @mkdir($invDir, 0700, true);
    $config['invoice_storage_dir'] = $invDir;
    (new ReflectionProperty(InvoiceService::class, 'storageDir'))->setValue(null, realpath($invDir));
    (new ReflectionProperty(Security::class, 'cfg'))->setValue(null, ['app_url' => 'https://shop.example'] + $config);
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @mkdir(R36_DIR . '/tmp/sess', 0700, true);
        ini_set('session.use_cookies', '0');
        session_save_path(R36_DIR . '/tmp/sess');
        @session_start();
    }
    $_SERVER['REMOTE_ADDR'] = '127.0.36.' . random_int(1, 250);
    $_SERVER['HTTP_HOST'] = 'shop.example';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    Bootstrap::initStoreContext('/', '', 'default');
    VatService::reset();
    return $db;
}

function r36_store(string $id): void {
    Bootstrap::initStoreContext('/', '', $id);
    VatService::reset();
}

/** Products: simple goods of $price (in store currency) and weight; e-book. Returns ids. */
function r36_product(PDO $db, string $store, string $sku, int $price, string $currency, int $weight = 500, string $type = 'simple', string $vatClass = 'standard'): int {
    $cat = $db->prepare('SELECT id FROM categories WHERE store_id = ? LIMIT 1');
    $cat->execute([$store]);
    $catId = $cat->fetchColumn();
    if (!$catId) {
        $db->prepare('INSERT INTO categories (store_id, slug, name, parent_id, path, depth) VALUES (?, ?, ?, NULL, ?, 0)')->execute([$store, 'r36c-' . $store, 'Cat', 'r36c-' . $store]);
        $catId = $db->lastInsertId();
    }
    $db->prepare('INSERT INTO products (store_id, category_id, sku, slug, name, price, currency, stock, status, weight_g, product_type, vat_class, inventory_policy) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$store, $catId, $sku, strtolower($sku), 'P ' . $sku, $price, $currency, 1000000, 'active', $weight, $type, $vatClass, 'deny']);
    $id = (int)$db->lastInsertId();
    $w = $db->prepare('SELECT id FROM warehouses WHERE store_id = ? ORDER BY is_default DESC, id LIMIT 1');
    $w->execute([$store]);
    $wh = (int)$w->fetchColumn();
    if ($wh === 0) { $db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES (?, 'W', 10, 1, ?)")->execute(['w-' . $store, $store]); $wh = (int)$db->lastInsertId(); }
    $db->prepare('INSERT INTO warehouse_stock (warehouse_id, sku, qty, reserved, store_id) VALUES (?, ?, 1000000, 0, ?)')->execute([$wh, $sku, $store]);
    if ($type === 'digital') $db->prepare("INSERT INTO digital_assets (sku, storage_path, download_name) VALUES (?, ?, ?)")->execute([$sku, 'r36/' . $sku . '.pdf', $sku . '.pdf']);
    return $id;
}

/** An offline payment method without fee for the countries. */
function r36_payment(PDO $db, string $store, string $code, array $countries, int $fixedFee = 0, int $bps = 0, string $type = 'offline'): void {
    $db->prepare("INSERT INTO payment_methods (store_id, code, provider, name, description, service_type, min_amount, max_amount, fixed_fee, percent_fee_bps, requires_online, active, sort_order)
        VALUES (?, ?, 'manual', ?, '', ?, 0, 0, ?, ?, 0, 1, 990)")->execute([$store, $code, 'Pay ' . $code, $type, $fixedFee, $bps]);
    foreach ($countries as $c) $db->prepare('INSERT INTO payment_method_countries (store_id, method_code, country) VALUES (?, ?, ?)')->execute([$store, $code, $c]);
}

/** Place an order through checkoutExecute() with a fresh session cart. */
function r36_checkout(array $lines, array $input): array {
    $_SESSION = [];
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    foreach ($lines as $l) Cart::add($l[0], $l[2] ?? null, $l[1]);
    $input += ['zip' => ['SK' => '81101', 'CZ' => '11000', 'HU' => '1011', 'PL' => '00-950', 'DE' => '10115'][$input['country'] ?? 'AT'] ?? '1010'];
    $input += ['name' => 'R36 Buyer', 'email' => 'b' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '+421900000036',
        'street' => 'Str 1', 'city' => 'City', 'zip' => '1010', 'country' => 'AT', 'payment_method' => 'r36pay'];
    if (!isset($input['consents'])) {
        $cart = Cart::enriched();
        $input['consents'] = array_fill_keys(array_column(CheckoutService::consentDefinitions((string)$input['country'], $cart['items'] ?? []), 'key'), true);
    }
    VatService::reset();
    return checkoutExecute($input, require R36_ROOT . '/config.php');
}

function r36_pay_and_invoice(PDO $db, int $orderId): array {
    $db->prepare("UPDATE orders SET payment_status = 'paid', status = 'paid' WHERE id = ?")->execute([$orderId]);
    return InvoiceService::issue($orderId);
}

/** From-scratch oracle: seller's year sums in EUR cents from documents (documentNet) and open orders (orderNet). */
function r36_oracle(PDO $db, array $storeIds, int $year): array {
    $marks = implode(',', array_fill(0, count($storeIds), '?'));
    $by = [];
    $st = $db->prepare("SELECT i.* FROM invoices i JOIN orders o ON o.id = i.order_id WHERE o.store_id IN ({$marks}) AND i.status = 'issued' AND i.type IN ('invoice','credit_note') AND substr(i.issued_at,1,4) = ?");
    $st->execute([...$storeIds, (string)$year]);
    foreach ($st->fetchAll() as $doc) { $c = strtolower($doc['currency']); $by[$c] = ($by[$c] ?? 0) + OssThreshold::documentNet($db, $doc); }
    $docs = $by;
    $st = $db->prepare("SELECT o.* FROM orders o WHERE o.store_id IN ({$marks}) AND substr(o.created_at,1,4) = ? AND o.status NOT IN ('cancelled','refunded','failed')
        AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.order_id = o.id AND i.type = 'invoice' AND i.status = 'issued')");
    $st->execute([...$storeIds, (string)$year]);
    foreach ($st->fetchAll() as $o) { $c = strtolower($o['currency']); $by[$c] = ($by[$c] ?? 0) + OssThreshold::orderNet($db, $o); }
    $rates = array_change_key_case((array)(VatService::config()['eur_exchange_rates'] ?? []), CASE_LOWER);
    $sum = 0;
    foreach ($by as $c => $n) $sum += $c === 'eur' ? $n : (int)round($n * (float)($rates[$c] ?? 0));
    return ['sum' => $sum, 'by' => $by, 'docs' => $docs];
}

function r36_stored(PDO $db, array $storeIds, int $year): array {
    $marks = implode(',', array_fill(0, count($storeIds), '?'));
    $st = $db->prepare("SELECT currency, SUM(net) n FROM oss_threshold_totals WHERE store_id IN ({$marks}) AND year = ? GROUP BY currency");
    $st->execute([...$storeIds, $year]);
    return array_map('intval', array_column($st->fetchAll(), 'n', 'currency'));
}
