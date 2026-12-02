<?php
$pdo ??= test_commerce_fixture();

// R70 (review round 29, medium 4): the house number of a Packeta home-delivery address line (PacketaHomeShipping::
// parseStreet()). The checkout refused common lines that have a number ("Fő u. 12. II/4.", "Kossuth u. 1. fszt.",
// "Vajnorská 100/A1", "Hlavná 12a.", "Hlavná12") and others sent Packeta a wrong one without a warning
// ("Hauptstraße 5/Top 3" → 3, "Fő u. 12. fszt. 1." → 1, "ul. Długa 5 m 3" → "5m"). A table of real Slovak, Czech,
// Hungarian, Polish and Austrian lines: street, house number, and the flat/floor/door that goes to the packet note.
echo "\n--- R70 house number: Hungarian floors, Austrian Top/Stiege, Polish \"m\", lettered numbers, numbers typed onto the street ---\n";

try {
    $r70aCases = [
        // The review's lines: refused although the number is there.
        'Fő u. 12. II/4.' => ['Fő u.', '12', 'II/4.'], 'Kossuth u. 1. fszt.' => ['Kossuth u.', '1', 'fszt.'], 'Vajnorská 100/A1' => ['Vajnorská', '100/A1', ''],
        'Hlavná 12a.' => ['Hlavná', '12a', ''], 'Hlavná12' => ['Hlavná', '12', ''],
        // The review's lines: a wrong number sent.
        'Hauptstraße 5/Top 3' => ['Hauptstraße', '5', 'Top 3'], 'Fő u. 12. fszt. 1.' => ['Fő u.', '12', 'fszt. 1.'], 'ul. Długa 5 m 3' => ['ul. Długa', '5', 'm 3'],
        // More real forms of the same kinds.
        'Petőfi Sándor utca 23. 2. emelet 5.' => ['Petőfi Sándor utca', '23', '2. emelet 5.'], 'Rákóczi út 7. I/3' => ['Rákóczi út', '7', 'I/3'],
        'Kossuth Lajos u. 15/B. 3. em. 12.' => ['Kossuth Lajos u.', '15/B', '3. em. 12.'], 'Árpád u. 4. fsz. 2.' => ['Árpád u.', '4', 'fsz. 2.'],
        'Fő u.12.' => ['Fő u.', '12', ''], 'Mariahilfer Straße 45/2/14' => ['Mariahilfer Straße', '45/2/14', ''],
        'Landstraßer Hauptstraße 9/Stiege 2/Top 7' => ['Landstraßer Hauptstraße', '9', 'Stiege 2, Top 7'], 'Wiener Straße 12 Top 4' => ['Wiener Straße', '12', 'Top 4'],
        'Hauptplatz 3/Tür 5' => ['Hauptplatz', '3', 'Tür 5'], 'Hauptstraße 5 / Top 3' => ['Hauptstraße', '5', 'Top 3'],
        'ul. Marszałkowska 10/12' => ['ul. Marszałkowska', '10/12', ''], 'ul. Piękna 3 m. 15' => ['ul. Piękna', '3', 'm. 15'], 'ul. Polna 8/3' => ['ul. Polna', '8/3', ''],
        'ul. Kwiatowa 5 lok. 7' => ['ul. Kwiatowa', '5', 'lok. 7'], 'ul. Mickiewicza 12A m 4' => ['ul. Mickiewicza', '12A', 'm 4'], 'ul. Długa 5/7 m 3' => ['ul. Długa', '5/7', 'm 3'],
        'Al. Jerozolimskie 123A' => ['Al. Jerozolimskie', '123A', ''], 'ul. 3 Maja 12' => ['ul. 3 Maja', '12', ''],
        'Karlova 15/7, byt 12' => ['Karlova', '15/7', 'byt 12'], 'Nádražní 1234/56a' => ['Nádražní', '1234/56a', ''], 'Na Příkopě 3/854' => ['Na Příkopě', '3/854', ''],
        'Hlavná 5B' => ['Hlavná', '5B', ''], 'Hlavná 5 b' => ['Hlavná', '5b', ''], 'Hlavná12a' => ['Hlavná', '12a', ''], 'Hlavná 12 B byt 3' => ['Hlavná', '12B', 'byt 3'],
        'Štúrova 27/A' => ['Štúrova', '27/A', ''], 'Dlhá 1478/12 B' => ['Dlhá', '1478/12B', ''], 'Mlynské nivy 5/A, byt 2' => ['Mlynské nivy', '5/A', 'byt 2'],
        'SNP 15' => ['SNP', '15', ''], 'Kpt. Nálepku 12' => ['Kpt. Nálepku', '12', ''], 'Tomášikova 64A' => ['Tomášikova', '64A', ''],
        'Ružová dolina 6, 3. posch.' => ['Ružová dolina', '6', '3. posch.'], 'Mlynská 10 vchod B' => ['Mlynská', '10', 'vchod B'], 'Hviezdoslavova 22,' => ['Hviezdoslavova', '22', ''],
    ];
    $r70aGot = [];
    foreach (array_keys($r70aCases) as $r70aLine) $r70aGot[$r70aLine] = PacketaHomeShipping::parseStreet((string)$r70aLine);
    assert_equals($r70aCases, $r70aGot, 'R70 medium 4: the house number of real address lines (was: "Fő u. 12. II/4.", "Hlavná12", "Vajnorská 100/A1" none; "Hauptstraße 5/Top 3" → 3, "ul. Długa 5 m 3" → "5m")');

    // The checkout takes them (was: checkout.error.house_number_home, the order could not be placed).
    $r70aHome = Adapters::provider('shipping', 'packeta_home');
    $r70aRefused = [];
    foreach (['Fő u. 12. II/4.', 'Kossuth u. 1. fszt.', 'Vajnorská 100/A1', 'Hlavná 12a.', 'Hlavná12'] as $r70aLine) {
        $r70aRefused[$r70aLine] = $r70aHome->checkoutError('SK', '0905123456', ['street' => $r70aLine, 'city' => 'Bratislava', 'name' => 'Ján Novák']);
    }
    assert_equals(array_fill_keys(array_keys($r70aRefused), null), $r70aRefused, 'R70 medium 4: home delivery takes a line whose house number the customer wrote');
} catch (Throwable $e) {
    assert_true(false, 'R70 house number (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}
