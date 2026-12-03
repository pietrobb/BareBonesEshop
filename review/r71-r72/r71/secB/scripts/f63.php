<?php
require __DIR__ . '/../tree/src/autoload.php';
$m = new ReflectionMethod('CheckoutService', 'logSafeMessage');
$m->setAccessible(true);
echo $m->invoke(null, 'Total mismatch: expected 18110 got 18111 for order 2811', ['zip' => '811', 'name' => 'Jan Novak']), "\n";
