<?php
// php r63f.php <tree>: R63 f — what CheckoutService::logSafeMessage() writes for typical checkout failures
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
$m = new ReflectionMethod(CheckoutService::class, 'logSafeMessage');
$input = ['name' => 'Ján Novák', 'street' => 'Str 101', 'city' => 'Pre', 'zip' => '101', 'email' => 'jan@example.test', 'phone' => '+421 905 123 456', 'company' => 'Con s.r.o.'];
foreach (['SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry for key orders.order_number ORD-20261203-101A0F',
  'Payment for Ján Novák, Str 101, 101 Prešov failed; call +421905123456 or 0905 123 456', 'Order 1101 total 10101 cents; NOVÁK JÁN',
  'Shipping to Prešov (zip 101) not available'] as $msg) echo "IN : $msg\nOUT: ", $m->invoke(null, $msg, $input), "\n";
