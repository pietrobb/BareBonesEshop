<?php
chdir(__DIR__ . '/../tree');
require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
$rma = (int)Db::get()->query("SELECT id FROM rma_requests WHERE store_id='default' ORDER BY id LIMIT 1")->fetchColumn();
echo ManualRefundPayout::issueIbanToken($rma), "\n";
