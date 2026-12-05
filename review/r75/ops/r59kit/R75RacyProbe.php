<?php
// R75 (R74 low 20): make the catalog 'racy' right before AuditRound59SellerRegression's sitemap scenario: a product changed
// in this very second (as an earlier scenario of the full suite may), or stamped R75_RACY_AHEAD seconds ahead by PHP.
$pdo ??= test_commerce_fixture();
$r75Ahead = (int)(getenv('R75_RACY_AHEAD') ?: 0);
$r75Now = (string)Db::get()->query('SELECT ' . Db::now())->fetchColumn();
Db::get()->prepare('UPDATE products SET updated_at = ? WHERE id = (SELECT MAX(id) FROM products)')->execute([gmdate('Y-m-d H:i:s', strtotime($r75Now . ' UTC') + $r75Ahead)]);
echo "\nR75 probe: catalog stamped {$r75Ahead}s ahead of DB now {$r75Now}; racy=" . json_encode(PublicFeedCache::catalogState()['racy']) . "\n";
