<?php
require __DIR__ . '/lib50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/vatform.db', true); r36_store('default');
$db->exec("INSERT INTO categories (store_id, slug, name, parent_id, path, depth) VALUES ('default','c','C',NULL,'c',0)"); $cat = (int)$db->lastInsertId();
foreach (['books', 'luxury', 'BOOKS', ''] as $v) {
    $_POST = ['sku' => 'X1', 'name' => 'X', 'product_type' => 'simple', 'vat_class' => $v, 'price' => '9.90', 'stock' => '1', 'status' => 'active', 'category_id' => (string)$cat];
    $f = AdminForm::validate('admin-product', []);
    echo json_encode($v), " => ", $f === null ? 'REFUSED ' . AdminForm::firstError() : 'ok vat_class=' . json_encode($f['vat_class']), "\n";
}
