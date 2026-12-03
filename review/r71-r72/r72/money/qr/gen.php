<?php
require __DIR__ . '/../tree/src/autoload.php';
mt_srand((int)($argv[1] ?? 1));
$out = [];
for ($i = 0; $i < 400; $i++) {
  $notes = ['Objednávka ORD-'.mt_rand(), str_repeat('Žluťoučký kůň ', mt_rand(1, 20)), 'x', "tab\there", ''];
  $p = ['iban' => 'SK31 1200 0000 1987 4263 7541', 'bic' => mt_rand(0,1) ? 'TATRSKBX' : '', 'amount' => [1, 5, 99, 100, 1000, 12345, 99999999, mt_rand(1, 100000000)][mt_rand(0,7)],
    'currency' => 'EUR', 'variable_symbol' => (string)mt_rand(1, 9999999999), 'due_date' => '20261231', 'note' => $notes[mt_rand(0,4)], 'beneficiary' => 'Woodle s.r.o. Ľubica'];
  $out[] = ['in' => $p, 'qr' => PayBySquare::encode($p), 'note' => PayBySquare::text($p['note'])];
}
echo json_encode($out);
