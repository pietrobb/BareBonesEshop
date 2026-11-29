<?php
require_once __DIR__ . '/cli-only.php';
/**
 * R64: synthetic (post-deploy smoke) orders — lists them, or deletes them with --delete (SyntheticCheckout::purge).
 * Only an order flagged synthetic, cancelled (a pending one is closed first), that took no money and has no invoice,
 * refund, shipment, return, withdrawal or complaint is deleted; any other is listed with the reason and kept.
 * The daily cleanup job deletes them after a day by itself.
 *
 * Usage: php cli/synthetic-orders.php [--delete] [--older-than=MINUTES]   (default 60)
 * Exit: 0 done, 1 a synthetic order was kept (see the reason), 2 usage error.
 */
require_once __DIR__ . '/../src/autoload.php';

$options = getopt('', ['delete', 'older-than:']);
$minutes = $options['older-than'] ?? '60';
if (!is_string($minutes) || !ctype_digit($minutes)) {
    fwrite(STDERR, "Usage: php cli/synthetic-orders.php [--delete] [--older-than=MINUTES]\n");
    exit(2);
}
$dryRun = !isset($options['delete']);
$report = SyntheticCheckout::purge((int)$minutes * 60, $dryRun);
foreach ($report['closed'] as $number) echo ($dryRun ? 'would close ' : 'closed ') . $number . "\n";
foreach ($report['deleted'] as $number) echo ($dryRun ? 'would delete ' : 'deleted ') . $number . "\n";
foreach ($report['kept'] as $number => $reason) echo "kept {$number}: {$reason}\n";
printf("%s %d synthetic order(s), kept %d.%s\n", $dryRun ? 'Would delete' : 'Deleted', count($report['deleted']), count($report['kept']),
    $dryRun ? ' Dry run: add --delete to delete.' : '');
exit($report['kept'] ? 1 : 0);
