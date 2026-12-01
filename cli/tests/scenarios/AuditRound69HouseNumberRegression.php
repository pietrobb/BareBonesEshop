<?php
$pdo ??= test_commerce_fixture();

// R69 (review round 28, medium): the house number of a Packeta home-delivery address line (PacketaHomeShipping::
// parseStreet()). R68's parser cut ranges and lettered numbers ("12-14" → 12 and a note "14"), read the flat of a
// Hungarian line as the house number ("Fő u. 12. II. 4." → 4), missed the Polish "lok 3" without a dot, and found none
// in a village address without a street ("Č.p. 45 Dolná Lehota"). Home delivery also took a street without any number
// unless the carrier needed it apart.
echo "\n--- R69 house number: ranges, Hungarian and Polish flats, villages without a street, a street without a number ---\n";

try {
    $r69hCases = [
        // The regressions and the new forms.
        'Hlavná 12-14' => ['Hlavná', '12-14', ''], 'Krátka 1-3' => ['Krátka', '1-3', ''], 'Hlavná 12-A' => ['Hlavná', '12-A', ''],
        'Fő u. 12. II. 4.' => ['Fő u.', '12', 'II. 4.'], 'ul. Długa 5 lok 3' => ['ul. Długa', '5', 'lok 3'],
        'Č.p. 45 Dolná Lehota' => ['Dolná Lehota', '45', ''], 'č.p. 7, Horná Ves' => ['Horná Ves', '7', ''],
        // R68's table stays as it was.
        'Hlavná 12' => ['Hlavná', '12', ''], 'Českomoravská 2408/1a' => ['Českomoravská', '2408/1a', ''], 'Ulica 9. mája 14b' => ['Ulica 9. mája', '14b', ''],
        'Bratislavská 1, byt 4' => ['Bratislavská', '1', 'byt 4'], 'Mierová 75, č.d. 12' => ['Mierová', '75', 'č.d. 12'], 'Dolná 5 / 7' => ['Dolná', '5/7', ''],
        'Ul. 17. listopadu 1234/5' => ['Ul. 17. listopadu', '1234/5', ''], 'Lhota č.p. 12' => ['Lhota', '12', ''], 'Hlavná 12, 3. poschodie' => ['Hlavná', '12', '3. poschodie'],
        '1. mája 15 byt 3' => ['1. mája', '15', 'byt 3'], 'Fő u. 12. 3/4' => ['Fő u.', '12', '3/4'], 'ul. Długa 5 m. 4' => ['ul. Długa', '5', 'm. 4'],
        'Hauptstraße 12/3/4' => ['Hauptstraße', '12/3/4', ''], 'Hlavná 12 A' => ['Hlavná', '12A', ''], 'Nám. SNP 12' => ['Nám. SNP', '12', ''],
        'Námestie SNP' => ['Námestie SNP', '', ''], 'Hlavná, 5' => ['Hlavná', '5', ''], 'Andrássy út 1' => ['Andrássy út', '1', ''],
        'Hlavná 12 - byt 4' => ['Hlavná', '12', 'byt 4'], '29. augusta' => ['29. augusta', '', ''],
    ];
    $r69hGot = [];
    foreach (array_keys($r69hCases) as $r69hLine) $r69hGot[$r69hLine] = PacketaHomeShipping::parseStreet((string)$r69hLine);
    assert_equals($r69hCases, $r69hGot, 'R69 medium: ranges and lettered numbers stay whole, a Hungarian or Polish flat is not the house number, a village without a street has one (was: "12-14" → 12, "Fő u. 12. II. 4." → 4, none for "Č.p. 45 Dolná Lehota")');

    // Home delivery refuses a street without a house number whatever the carrier (without the synced list too).
    $r69hHome = Adapters::provider('shipping', 'packeta_home');
    assert_equals(['checkout.error.house_number_home', null, null], [
        $r69hHome->checkoutError('SK', '0905123456', ['street' => 'Námestie SNP', 'city' => 'Bratislava', 'name' => 'Ján Novák']),
        $r69hHome->checkoutError('SK', '0905123456', ['street' => 'Námestie SNP 12-14', 'city' => 'Bratislava', 'name' => 'Ján Novák']),
        $r69hHome->checkoutError('SK', '0905123456', ['street' => 'Č.p. 45', 'city' => 'Dolná Lehota', 'name' => 'Ján Novák']),
    ], 'R69 medium: home delivery asks for the house number of a street without one (was: only when the carrier needed it apart)');
} catch (Throwable $e) {
    assert_true(false, 'R69 house number (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}
