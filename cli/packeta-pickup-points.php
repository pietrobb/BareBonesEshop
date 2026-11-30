<?php
require_once __DIR__ . '/cli-only.php';

/**
 * Refresh the Packeta pick-up points offered in checkout from the official v5 branch feed, and with "carriers" the
 * carrier list home delivery checks each parcel against (maximum weight, cash on delivery).
 *
 * Usage: php cli/packeta-pickup-points.php SK CZ [carriers]
 * Needs the Packeta API key (SHIP_PACKETA_API_KEY or Admin → Shipping → Packeta). Packeta asks for 1–4 refreshes a day, off the full hour, e.g.:
 *   23 7,11,15,19 * * * php /path/to/cli/packeta-pickup-points.php SK CZ carriers
 */
require_once __DIR__ . '/../src/autoload.php';

$countries = array_slice($argv ?? [], 1);
if ($countries === []) {
    fwrite(STDERR, "Usage: php cli/packeta-pickup-points.php SK [CZ ...] [carriers]\n");
    exit(2);
}
$adapter = Adapters::provider('shipping', 'packeta');
$failed = false;
foreach ($countries as $country) {
    $carriers = strtolower($country) === 'carriers';
    try {
        echo $carriers ? 'Carriers: ' . $adapter->syncCarriers() . " home-delivery carriers\n"
            : strtoupper($country) . ': ' . $adapter->syncPickupPoints($country) . " pick-up points\n";
    } catch (Throwable $e) {
        fwrite(STDERR, ($carriers ? 'Carriers' : strtoupper($country)) . ': ' . $e->getMessage() . "\n");
        $failed = true;
    }
}
exit($failed ? 1 : 0);
