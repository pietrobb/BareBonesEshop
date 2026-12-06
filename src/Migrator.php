<?php
/**
 * BareBones Shop — Database Migrations
 *
 * Forward-only schema migration runner.
 *
 * Files: migrations/<TIMESTAMP>_<snake_name>.php — each returns an anonymous
 * class with: public function up(PDO $db, bool $isSqlite): void.
 *
 * State: schema_migrations(name UNIQUE, checksum, applied_at, duration_ms). Extension migrations
 * (extensions/<code>/migrations) use the same runner with their own table and a "<code>/" name prefix.
 *
 * Concurrency (10s timeout): the lock must be the same for every process that migrates the same
 * database, whatever user or container runs it. SQLite: flock on "<database file>.migrations.lock"
 * (every writer can write the database directory, SQLite needs it for its journal). MySQL/MariaDB:
 * GET_LOCK named after the database, held on the migrating connection, plus the file lock below.
 * Otherwise a file lock on db/.migrations.lock; when db/ is not writable (read-only code mount)
 * the private runtime directory (config private_runtime_dir), else the system temp directory.
 *
 * Failure: SQLite wraps each migration in BEGIN/ROLLBACK. MySQL-family DDL
 * commits implicitly; on every driver the marker row is inserted only on success.
 *
 * Checksum mismatch (file changed after being applied) is a hard error.
 */
class Migrator {

    public const LOCK_TIMEOUT_SECONDS = 10;
    public const LOCK_FILENAME        = '.migrations.lock';

    private const LEGACY_CHECKSUMS = [
        '20260424000000_baseline' => [
            '0733ee8ec1141fe01a63fc86ff0f8a0efff517b7873f847759bcfe0e63500b29' => ['7a5bd29a8a0ee1100a0149e16a706ba95075f4fb75baa7a81b5f9304b0b8421f', '01d474a45922dd8f1de1f1f9adb1a62e85a8e5f8564c4024d8a954a3a7aacc28'],
            'b77aaf955c42756c146d861e36c942b6f6eba00b639846571dbb69b0c860700d' => ['7a5bd29a8a0ee1100a0149e16a706ba95075f4fb75baa7a81b5f9304b0b8421f', '01d474a45922dd8f1de1f1f9adb1a62e85a8e5f8564c4024d8a954a3a7aacc28'],
            '198e229704609cf3a2fd5943cb2a50a8b31872892e72e476ece36e64c1ccb832' => ['7a5bd29a8a0ee1100a0149e16a706ba95075f4fb75baa7a81b5f9304b0b8421f', '01d474a45922dd8f1de1f1f9adb1a62e85a8e5f8564c4024d8a954a3a7aacc28'],
            'a3ca08f0ad32a92cfa750126363c55ff7b6504e0c0b2819d05c5e8be227e248e' => ['7a5bd29a8a0ee1100a0149e16a706ba95075f4fb75baa7a81b5f9304b0b8421f', '01d474a45922dd8f1de1f1f9adb1a62e85a8e5f8564c4024d8a954a3a7aacc28'],
        ],
        '20260424221721_create_invoices' => [
            '5f3ae8cbe4351aa66dcf3950298614af9a931466cd5f89d75bb30abcce796e84' => ['9426aba6dde40d3b086f1ee3f6664fed9bd7235ef905dc2c230c8e8a127705d2', '39b27f592f626e102c1e01c09e3320b4e72d90b9a05dd8c790d8b54618221431'],
            '72f897ada616001f367632189e50c54b85e33c8915e2bc3b673afc1ff77d35dc' => ['9426aba6dde40d3b086f1ee3f6664fed9bd7235ef905dc2c230c8e8a127705d2', '39b27f592f626e102c1e01c09e3320b4e72d90b9a05dd8c790d8b54618221431'],
            'd723987d9ae0d85b069c69b5503e212afef19d4ddffda920fe916a69b6c1c919' => ['9426aba6dde40d3b086f1ee3f6664fed9bd7235ef905dc2c230c8e8a127705d2', '39b27f592f626e102c1e01c09e3320b4e72d90b9a05dd8c790d8b54618221431'],
            '77a943c7490abb854a2af0b107def2b54d1629a4dd6f2e3b9a83b4cde2613e90' => ['9426aba6dde40d3b086f1ee3f6664fed9bd7235ef905dc2c230c8e8a127705d2', '39b27f592f626e102c1e01c09e3320b4e72d90b9a05dd8c790d8b54618221431'],
        ],
        '20260425013405_add_vat_columns' => [
            'a1d5a426999bca90c2ffbe4b3e7c1f8bad06cf70d415a58d77ef6d137b44dce5' => ['e81e9601d9beae3ba845ea8d94624776cf96d8d6fe9a894f6e4b90e8b47ef475', '62c13dc02a6f69606a30847578783c9cb2f45b1f14cf643b55bbd47a04bd4e2c'],
            'e1d674c6cb8160bd322648d561030e52fdd3babfc340478bb74a51be1c1bd164' => ['e81e9601d9beae3ba845ea8d94624776cf96d8d6fe9a894f6e4b90e8b47ef475', '62c13dc02a6f69606a30847578783c9cb2f45b1f14cf643b55bbd47a04bd4e2c'],
        ],
        '20260425033813_add_gdpr_tables' => [
            'da4fb344cd73b8f42184691e276d2193fb5c8d3ecfec26714fd8ffc956f3238f' => ['2b8698f5da52f19fc93347b10e53fe76231c21c5aa801c0ed61849b1c8b345e1', '29e96c2aba08e105bb4c45b13222d7af6163a91c28eda7d7296d8c9283b5c543'],
            '8e7c68e6aa60d169b983ce37203206b05864e7c198dfeba4fe66cd41b9ce7af4' => ['2b8698f5da52f19fc93347b10e53fe76231c21c5aa801c0ed61849b1c8b345e1', '29e96c2aba08e105bb4c45b13222d7af6163a91c28eda7d7296d8c9283b5c543'],
        ],
        '20260425064000_shipping_methods_pricing_engine' => [
            '0b8f42a4a9049e68b01c265abc95fd78cb5ce1c598b7bc41f68c6891190cb18d' => ['7f108c8a25117d216a54f65e55789c5190830debac8535875b706835ba1a427b', 'e63f2701cbd3d93d9a915cfee251adea1262d2804941560061487e67ed4ebdb8'],
            '694ff0930cf8124307428f7105cbbfc8400675f05b6c2660beb62ef536e5baf5' => ['7f108c8a25117d216a54f65e55789c5190830debac8535875b706835ba1a427b', 'e63f2701cbd3d93d9a915cfee251adea1262d2804941560061487e67ed4ebdb8'],
            '94b031011374ad9de5e6d83673fe756d30005187ee0caab6d1dbde73b5fc83e3' => ['7f108c8a25117d216a54f65e55789c5190830debac8535875b706835ba1a427b', 'e63f2701cbd3d93d9a915cfee251adea1262d2804941560061487e67ed4ebdb8'],
            '4e7b78bf38e1fa90911645064a3bca1e74931bcca4e067e1a1f9718572b233a8' => ['7f108c8a25117d216a54f65e55789c5190830debac8535875b706835ba1a427b', 'e63f2701cbd3d93d9a915cfee251adea1262d2804941560061487e67ed4ebdb8'],
        ],
        '20260425071000_payment_methods_pricing_engine' => [
            '3c18e9bf7cf11472c3cf673db4727687b7c032e549143a73d5617ff72d9490f5' => ['6521e702499a264796764e29f7a486ed33a815174ed2ee82bf2a5e2652fa2a1c', 'b6728bb1845653db6e1ec5ea9f99f4a4745904de580562d93d2f787ff136605b'],
            '893fe8b1cbcfb6ba9776cf6532e4204d193d98c269d7d49f377b9a0a32be4354' => ['6521e702499a264796764e29f7a486ed33a815174ed2ee82bf2a5e2652fa2a1c', 'b6728bb1845653db6e1ec5ea9f99f4a4745904de580562d93d2f787ff136605b'],
            'c2ef36962e255089187c153531a9f099f5a32d0b42810b3e0d70dc1ee97c8d0e' => ['6521e702499a264796764e29f7a486ed33a815174ed2ee82bf2a5e2652fa2a1c', 'b6728bb1845653db6e1ec5ea9f99f4a4745904de580562d93d2f787ff136605b'],
            '82f59571d4625b7a4c93306505447efeec4a2bf5f8fd2e7ae5dc02b32f0592c7' => ['6521e702499a264796764e29f7a486ed33a815174ed2ee82bf2a5e2652fa2a1c', 'b6728bb1845653db6e1ec5ea9f99f4a4745904de580562d93d2f787ff136605b'],
        ],
        '20260426090000_create_product_reviews' => [
            'e0f7600c4d4f970dc8814bdb9972e779eb689862c1af0bf15f67817bb2de4524' => ['102aa40f08e1bc2807be64cb64200fa7bdb0613dc9996e43a3d82d5d36e52c6d', 'bde17066ffe3259c51ec2f0f31cec94a6fd38fab0bbe55ad9582b604e11a9efc'],
            '05da7bb75b1cc8e355565baeb3ba3d975b058c4a7145d69bbad32c545a5dab26' => ['102aa40f08e1bc2807be64cb64200fa7bdb0613dc9996e43a3d82d5d36e52c6d', 'bde17066ffe3259c51ec2f0f31cec94a6fd38fab0bbe55ad9582b604e11a9efc'],
            '8aeb582aa036dbea9f39545dc91510bc36c8660659943ebff6cd17fccaf1a1fb' => ['102aa40f08e1bc2807be64cb64200fa7bdb0613dc9996e43a3d82d5d36e52c6d', 'bde17066ffe3259c51ec2f0f31cec94a6fd38fab0bbe55ad9582b604e11a9efc'],
            '2062d966bd199d0e13043ae9c6c4854f315ff8c95d63a5d28bc7aa7b9de568cf' => ['102aa40f08e1bc2807be64cb64200fa7bdb0613dc9996e43a3d82d5d36e52c6d', 'bde17066ffe3259c51ec2f0f31cec94a6fd38fab0bbe55ad9582b604e11a9efc'],
        ],
        '20260426093000_create_wishlist_items' => [
            'a16b8762e4c656ac945ee4039367037eac23d08f5a76093662ad1f8549ec028f' => ['1d14ab07178305da1af1d8873decfadc46ccd53f5f05beb2b42f83d36e021a52', '0122c697ee59d7159ed1ae28f88e425dc731fa4d07fb88c2c30779585428acec'],
            '3ac343201b6b64efe8857f7333fbd3276a6fd33f3826c30948a56d29e6b3aec1' => ['1d14ab07178305da1af1d8873decfadc46ccd53f5f05beb2b42f83d36e021a52', '0122c697ee59d7159ed1ae28f88e425dc731fa4d07fb88c2c30779585428acec'],
        ],
        '20260426100000_create_rma' => [
            'ca2f151aa638e6cbdd484901d7650aff28890c62031067d1f41665aae1540d2e' => ['0b0d4537d06dfb0151bed02c03fcba9f86775f558a505948ece9a8f8f2e8fd03', '618122227d2494b7cde2a9ad7a2d563532cb6e3d8f4ad9bb2fe9e7cd8e275d81'],
            'e969d966581bb935484f1861a023d1fff5f3706c5be86df49e538c002c604017' => ['0b0d4537d06dfb0151bed02c03fcba9f86775f558a505948ece9a8f8f2e8fd03', '618122227d2494b7cde2a9ad7a2d563532cb6e3d8f4ad9bb2fe9e7cd8e275d81'],
            'a1fe6b14bee90fd52e63d45eb3ad16e03f370f0e1f15b013cd22a7e8e878971b' => ['0b0d4537d06dfb0151bed02c03fcba9f86775f558a505948ece9a8f8f2e8fd03', '618122227d2494b7cde2a9ad7a2d563532cb6e3d8f4ad9bb2fe9e7cd8e275d81'],
            'e2d9ab647dd5d932b9235606c365dfef1dc1f4f59780816c8c5fd2319eb7f0de' => ['0b0d4537d06dfb0151bed02c03fcba9f86775f558a505948ece9a8f8f2e8fd03', '618122227d2494b7cde2a9ad7a2d563532cb6e3d8f4ad9bb2fe9e7cd8e275d81'],
        ],
        '20260611213000_add_stock_restored_column' => [
            'a4803eb5d0df8cfaade336b4d7a3d6e32c08ab4b98f5978efd97847e257ff723' => ['31beb9b95a29f873f7e0249f3da76b58835865ed1e06bc1267abe86568c61ed7', 'b937a90ea83bfe5cb364f0f3bc6ca624735769793cc55f6bd4fad6fe4a3df7cc'],
            'b6886c3132db22443fd82679686eae92bdd0d6254c9aacb888176bbd0fbaf76a' => ['31beb9b95a29f873f7e0249f3da76b58835865ed1e06bc1267abe86568c61ed7', 'b937a90ea83bfe5cb364f0f3bc6ca624735769793cc55f6bd4fad6fe4a3df7cc'],
        ],
        '20260611220000_add_invoices_order_unique' => [
            '1bc4df38ae75bd7e3f93286d77142982db3a164d56a3c76e18efe79e6614cb5c' => ['cf8642838380d52c95cb0cd0479d6cc5dae6521c7eb4f98367b54b2c01cd7fdf', '3d3f4d14399840e1b063829b911ab7ccbf28941818e553bbf00ddaab1ff31d66'],
            'f84893a7eeea3a9c37c68f525d7633973c053b1da3da82d7ea7f4f97cfe5188b' => ['cf8642838380d52c95cb0cd0479d6cc5dae6521c7eb4f98367b54b2c01cd7fdf', '3d3f4d14399840e1b063829b911ab7ccbf28941818e553bbf00ddaab1ff31d66'],
        ],
        '20260801152000_store_context_scope' => [
            '0b588ab31c46c2f7422c8e1025b54b2412516c78f98a195d0ccb7d5a43b3bc5d' => ['01b933cc091825b5c2e40ba372b2c50b14ada9d3ea204192c60eb3995222361a', '217003f0fa321e85947b5940de5ba5c7759889961f5cd283c5c31ac1fbf8e791'],
            '1e283a525cc44f8fa6d74021c5b4dcf0b8aaa65d5f9796dc96f40123f540845a' => ['01b933cc091825b5c2e40ba372b2c50b14ada9d3ea204192c60eb3995222361a', '217003f0fa321e85947b5940de5ba5c7759889961f5cd283c5c31ac1fbf8e791'],
        ],
        '20260801190000_catalog_pricing_b2b' => [
            '9fa541278b995f2c0bf503e3618c7d49cfb2fa598b488f15b5003e71271a3fc5' => ['e67c01f7fb754fb70697eb3d2987f236037cc6c215f07d8d5ba3849696c04db3', 'f68cf24641e6b3dd1fd746eec588d7c7da60b10bb79452e6530c2707c15a0bb9'],
            '701e48346103c2aa044573a8d6533118c86f68f8e42514edd6265c516259487b' => ['e67c01f7fb754fb70697eb3d2987f236037cc6c215f07d8d5ba3849696c04db3', 'f68cf24641e6b3dd1fd746eec588d7c7da60b10bb79452e6530c2707c15a0bb9'],
        ],
        '20260801200000_inventory_ledger_fulfillment' => [
            'b23fb0394cefa71f14946a2bd798a8c741b3cac969a324dfb13446e98e69cb1e' => ['ac80c16baa1863e6544d9f8ad1526bd10f0f5ca135292471b6ae699ee6237552', '7868d06fd0f5e6a45a6c389dac99e6bd08b00fb01d69ae254be5655400694b59'],
            '390c4e1ff90cf07bc7c4a88a035424b5a55e3b8347dc37bdcca431c04ad2e6e5' => ['ac80c16baa1863e6544d9f8ad1526bd10f0f5ca135292471b6ae699ee6237552', '7868d06fd0f5e6a45a6c389dac99e6bd08b00fb01d69ae254be5655400694b59'],
        ],
        '20260801210000_returns_credit_notes' => [
            '82095206a469fa8ac4e4c3283efb69746ec16ec520d5c526a8ce42dcf17b58ba' => ['b0408cc34f360434f0e46a1508d0b619c793145dedff71e532b0d77d72c67e9e', '85c86823b2089908d631cb5711bf03dfff64b3221dafd84f79f9742dbaa7f1c6'],
            '3308eac2c61b07ebd9210611c2e8b11624fbe8ba545f5100d9dbb5404ae52526' => ['b0408cc34f360434f0e46a1508d0b619c793145dedff71e532b0d77d72c67e9e', '85c86823b2089908d631cb5711bf03dfff64b3221dafd84f79f9742dbaa7f1c6'],
        ],
        '20260801220000_admin_identity_queue_operations' => [
            'ba952316c8f6fe2b58408ccfb9bdef6f8d9bc0b058edb4ba0d88156a64c7b14a' => ['8f6343ed1384cf04a0f8cc2a52b29135038bdbf4a7751e82692c578868824703', '4637094322fef224a59c6e16e49aa92cb838c275a76af6f98645d3e66d48afd3'],
            '51135d0ae99b19b442c1b4a78e08bcd60692bfd1ed1163a8158977be6ac1e63b' => ['8f6343ed1384cf04a0f8cc2a52b29135038bdbf4a7751e82692c578868824703', '4637094322fef224a59c6e16e49aa92cb838c275a76af6f98645d3e66d48afd3'],
        ],
        '20260801230000_theme_content_marketing' => [
            '25b037d8ebf85a7ba7671fc8ee3ac169aba9523402b0cfb385a4d1b3b9e620ee' => ['18521c5bb67c210913edf59671785fbdc698a6d02f48697555c4e6862375d75f', '4f67a797a2e3ad34c4dc84694f306c679775ad1f8df0fdf3f4ee8993fabf4ad1'],
            '2d0fc8d86beed79179a3a06ea6d5b0d8d6e3d9c48cb3e2e684fd2f31e7e2f6e4' => ['18521c5bb67c210913edf59671785fbdc698a6d02f48697555c4e6862375d75f', '4f67a797a2e3ad34c4dc84694f306c679775ad1f8df0fdf3f4ee8993fabf4ad1'],
        ],
        // Gained the missing-table guard of its sibling migrations after release (same effect on existing tables).
        '20261015120000_processed_events_claim_state' => [
            '773fdbfd1b627d980bb6487a56a707e94b001a529d9b867e972b36a5563d083b' => ['8eff996a08aec22b5b262a0b5b2b0e47cf75710d4b2047b4a99b060d9085f9de', '0889dd2115fb075ae960de6c308b2ca9a35ea15852a8ee264e79b88eea7e680a'],
            'f1d101d228cebf018735beb147b88013963d32c8ebbac1566c4f6b9f3c28664d' => ['8eff996a08aec22b5b262a0b5b2b0e47cf75710d4b2047b4a99b060d9085f9de', '0889dd2115fb075ae960de6c308b2ca9a35ea15852a8ee264e79b88eea7e680a'],
        ],
        // Released in PR #19, then made resumable after a partial MySQL run in PR #20 (same effect on a completed run).
        '20261017093000_catalog_stock_erp_retry' => [
            'e4ac3a08ba525d6f70581fad4b417601b0b584fe0726d9c23e4c8087f0dc4ffd' => ['ec7fdca2d1764379f64fbe88542a4fff84b84e7a11d9ebef0249fe8a4ccef5d4', '4ad05503aefa1cd3973b16ffdcc5d333bcea8447510834d0d59608d7034587ab'],
            'b2675f26bd0a0a2c56550c48c98723cfa8f33671433a63aea52f9477b12dfb6e' => ['ec7fdca2d1764379f64fbe88542a4fff84b84e7a11d9ebef0249fe8a4ccef5d4', '4ad05503aefa1cd3973b16ffdcc5d333bcea8447510834d0d59608d7034587ab'],
        ],
        // Released in PR #47, made resumable after an interrupted MySQL run in the round-9 hotfix (same result on a completed run).
        '20261022110000_invoice_download_token_hash' => [
            'ab8f99730f8bf95c462b335a0fef268325e72f1c67e9cedddacba19431af03f7' => ['ac27ea320db89b379b096d9e3b7c276e02a48e27846e3bf5e2d587cd7b9f349d', 'b584a622fcec2cd3a873695c7578fff2f47f2887d23a6e0e7cef9e148ed5091e'],
            '5bf9702613ecc93d81200decb74d8e8e27ec6e66e897552e455877e61067e358' => ['ac27ea320db89b379b096d9e3b7c276e02a48e27846e3bf5e2d587cd7b9f349d', 'b584a622fcec2cd3a873695c7578fff2f47f2887d23a6e0e7cef9e148ed5091e'],
        ],
        '20261022230000_currency_price_lists' => [
            '549b0db0915613a15fafd126277159117a33bcd5c248b38490d42f5eda570f3a' => ['807d92c2fe823036b1000d1cb5bcf9989c920aff6f752581ac7947a7e6f5b7a4', '1e14e4412c6fd4a666e46075f4becd705c2e49c3eaa047d7627738dba933639b'],
            'bed148212279d2dea8f2dcb2e04bdf900b377cc339cb867d8233bd8705a9543b' => ['807d92c2fe823036b1000d1cb5bcf9989c920aff6f752581ac7947a7e6f5b7a4', '1e14e4412c6fd4a666e46075f4becd705c2e49c3eaa047d7627738dba933639b'],
        ],
        '20261020140000_order_delivered_at' => [
            'e8cf8afd4be2a873b5dcf43988d56f0bc08646436d9e4ef725ff718c9c1ce091' => ['1621dc527d633f9e2521591a2e9ccab31ca4574127a232d41499316cffc2339b', 'a6315e4f4a28e106803f153d67369299e0afb1833c44bb995403ab98555fec6b'],
            'a9507faf79de4e3a362300242ccae70e2cee06a137938233b1660cec4ef3a3c7' => ['1621dc527d633f9e2521591a2e9ccab31ca4574127a232d41499316cffc2339b', 'a6315e4f4a28e106803f153d67369299e0afb1833c44bb995403ab98555fec6b'],
        ],
        // R13 T11: the repair leaves a scope with a gap in the seed order (rows the merchant deleted) alone.
        '20261101150000_price_list_repair' => [
            '91ac2cc652a960de191c8a47784ad716ddaf5beb99e637e78b2628cc071e8b3a' => ['4d046caec20f4e1570aed21b81ac4ba3937dfb63e4ceb328444648ea22677af3', 'db192f25c1fa6caf149d8700bdea78bb9b8be0874dcc89fdf0be4a7963c0dd11'],
            'e6d5109094a1429adc3a5a0216b9373724ac9f09cd9d447dd031a0da67015642' => ['4d046caec20f4e1570aed21b81ac4ba3937dfb63e4ceb328444648ea22677af3', 'db192f25c1fa6caf149d8700bdea78bb9b8be0874dcc89fdf0be4a7963c0dd11'],
        ],
        // R13 low: the backfill reads the snapshot keys from the decoded attrs instead of a LIKE on the JSON.
        '20261103090000_order_item_digital' => [
            // R15: the batched version (same result); the earlier whole-table versions were applied by main installs.
            'cd4b8440632086049355bd8c1fb2249ea2faff1b371eb086e0a860d31e906602' => ['a20305ca19fd60641752e83dfedb82f19ea7b03d9680dfb8c1877e2dd30dcedd', '5566dfce8dcb9869f2f0b443bfa8a356fca4a229e1c0278b326b443b1a4f5817'],
            '920356b24b9c5aa670771f0eadc4a18756f0d95d440cbfd31f92cefcf86053cf' => ['a20305ca19fd60641752e83dfedb82f19ea7b03d9680dfb8c1877e2dd30dcedd', '5566dfce8dcb9869f2f0b443bfa8a356fca4a229e1c0278b326b443b1a4f5817'],
            'de6cbf665663278eca9ebf0cf9dcb99cf2d2e9cc24497238e4e4f0df283cacb4' => ['a20305ca19fd60641752e83dfedb82f19ea7b03d9680dfb8c1877e2dd30dcedd', '5566dfce8dcb9869f2f0b443bfa8a356fca4a229e1c0278b326b443b1a4f5817'],
            '3aa4204a9017a54a9ddf3bae77fe34522c600380e6a2e15a2e5ad643368a66bf' => ['a20305ca19fd60641752e83dfedb82f19ea7b03d9680dfb8c1877e2dd30dcedd', '5566dfce8dcb9869f2f0b443bfa8a356fca4a229e1c0278b326b443b1a4f5817'],
        ],
        // R47 low 5: the core tables' collation is the target, LOCK=SHARED; the R46 version was applied by main installs.
        '20261118110000_mysql_table_collation' => [
            '75f8a133ba6dcf871d173b276f98809fc23ee53b6131161eda72759110f78d08' => ['689b384429f84a82cc670eb197b358e463bac4905f5b73028c343104fa8c3782', '1f19891a27cc5474b937c7f3fa0af3eb8bbd897cbbf7af83d848a39587e0ef04'],
            'cb934d5997e476460808e55caf9efa2c25bd0565ee3d95b097d55572ed1a0dad' => ['689b384429f84a82cc670eb197b358e463bac4905f5b73028c343104fa8c3782', '1f19891a27cc5474b937c7f3fa0af3eb8bbd897cbbf7af83d848a39587e0ef04'],
        ],
        // R54 low: the daily-sales backfill runs for a few seconds and queues the rest; the R53 version was applied by main installs.
        // R60 (finding 6): the update queues the build job; the R53 and R54 versions were applied by main installs.
        '20261121120000_sales_daily' => [
            '08e3ad5a16857a57fad704d60a904e6e7766b31c3631e3a06e48ba619ab36333' => ['b97ff91222fe183c5f4a5e486b9a427ea6b4f05b37f1180aaf89f9db75be2526', 'b557479b00d914b5a85f58920c7315d09a5f92a19ef2bf011ec789d4098c4088'],
            '833184f12c7109517c9191e04ccf20336a9c8e5797729ffd7c2094e1f581fae5' => ['b97ff91222fe183c5f4a5e486b9a427ea6b4f05b37f1180aaf89f9db75be2526', 'b557479b00d914b5a85f58920c7315d09a5f92a19ef2bf011ec789d4098c4088'],
            'a3ce9774c9b165f3cd95b771f26cb18166f20bedaeb292abc54729863ae59619' => ['b97ff91222fe183c5f4a5e486b9a427ea6b4f05b37f1180aaf89f9db75be2526', 'b557479b00d914b5a85f58920c7315d09a5f92a19ef2bf011ec789d4098c4088'],
            'f8448e9bc79f84120547cf918bb930fae108715736760d9d731b3c39923b6ca5' => ['b97ff91222fe183c5f4a5e486b9a427ea6b4f05b37f1180aaf89f9db75be2526', 'b557479b00d914b5a85f58920c7315d09a5f92a19ef2bf011ec789d4098c4088'],
        ],
        // R71 (review round 30, medium 5): the backfill reads by store and IN list (same rows); the main 8362b958 version was applied by main installs.
        '20261129120000_rma_refund_iban' => [
            '73510d498feb2cdf61fc9c94933e1ed2e96bc91e4a7465349a6e0468d1ad7aa5' => ['ce9dacccef728f853e3b2a275ffc492e29e6b984fcb9d251effdb742bd118bd7', 'c791af5bb6cda3211a339934531551f8ec508905485e98ec4e897199b5c3eeab'],
            'be1e9823d79f1e3bd474840d0e7158c4ef5135764fb0416b860201f4886e1a24' => ['ce9dacccef728f853e3b2a275ffc492e29e6b984fcb9d251effdb742bd118bd7', 'c791af5bb6cda3211a339934531551f8ec508905485e98ec4e897199b5c3eeab'],
        ],
        // R76 (review round 34, medium 4, low 7): paid only by the parcels delivered by the credit's time; the main f58cebcc version was applied by main installs.
        '20261205090000_cod_door_cash_returns_paid_out' => [
            '59603bb13e20c361d7acd907922d34c947a36b5a36b5e77e6913dc7a77a36a28' => ['bf8839ae4b9fefa5b357b1a7ac7b6713f4ea397bbb161f02f1169021fe2ed0dc', '2c90b930471108b4c226ccad573ab1af9194d7d93e3b569fd3aee52b7712a404'],
            '4282b80ca87b32e380badff1cdfe08a3cd89e324508d3f87987064dc4a10da1f' => ['bf8839ae4b9fefa5b357b1a7ac7b6713f4ea397bbb161f02f1169021fe2ed0dc', '2c90b930471108b4c226ccad573ab1af9194d7d93e3b569fd3aee52b7712a404'],
        ],
    ];

    private PDO    $db;
    private bool   $isSqlite;
    private string $migrationsDir;
    private string $lockFile;
    private string $table;
    private string $namePrefix;
    /** @var resource|null */
    private $lockHandle = null;
    private ?string $dbLockName = null;

    public function __construct(?PDO $db = null, ?string $migrationsDir = null, ?string $lockFile = null, string $table = 'schema_migrations', string $namePrefix = '') {
        if (!preg_match('/^[a-z_]+$/', $table)) throw new \InvalidArgumentException('invalid migrations table name');
        $this->table         = $table;
        $this->namePrefix    = $namePrefix;
        $this->db            = $db ?? Db::get();
        $this->isSqlite      = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $this->migrationsDir = $migrationsDir ?? (dirname(__DIR__) . '/migrations');
        $this->lockFile = $lockFile ?? ($this->isSqlite ? self::sqliteLockFile($this->db) : null) ?? self::defaultLockFile();
    }

    /** "<main database file>.migrations.lock", or null for an in-memory/temporary database. */
    private static function sqliteLockFile(PDO $db): ?string {
        foreach ($db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (($row['name'] ?? '') === 'main' && (string)($row['file'] ?? '') !== '') return $row['file'] . self::LOCK_FILENAME;
        }
        return null;
    }

    /** First writable of: <app>/db, the private runtime directory, the system temp directory. */
    public static function defaultLockFile(?string $appRoot = null, ?array $config = null): string {
        $appRoot ??= dirname(__DIR__);
        $dbDir = $appRoot . '/db';
        if (!is_dir($dbDir)) @mkdir($dbDir, 0750, true);
        if (is_dir($dbDir) && is_writable($dbDir)) return $dbDir . '/' . self::LOCK_FILENAME;
        if ($config === null) {
            $config = is_file(AppConfig::path($appRoot)) ? (array)(require AppConfig::path($appRoot)) : [];
        }
        $runtimeDir = rtrim((string)($config['private_runtime_dir'] ?? ''), '/\\');
        if ($runtimeDir !== '' && is_dir($runtimeDir) && is_writable($runtimeDir)) {
            return $runtimeDir . '/' . self::LOCK_FILENAME;
        }
        // One lock per installation, so installations sharing the temp directory do not block each other.
        return rtrim(sys_get_temp_dir(), '/\\') . '/bbeshop-' . substr(hash('sha256', $appRoot), 0, 16) . self::LOCK_FILENAME;
    }

    // ------------------------------------------------------------
    // Public API
    // ------------------------------------------------------------

    /**
     * Apply all pending migrations in timestamp order.
     * Returns array of applied names.
     *
     * Optional `$preApplyHook` is called once with the array of pending names
     * BEFORE any migration runs (and only if there ARE pending). Throwing from
     * the hook aborts the apply() call without modifying any state. Used by
     * cli/migrate.php to take a pre-migration safety backup.
     */
    public function apply(?callable $logger = null, ?callable $preApplyHook = null): array {
        $logger = $logger ?? static fn(string $m) => null;
        $this->lock();
        try {
            $this->ensureMigrationsTable();
            $this->verifyChecksums();
            $pending = $this->pendingFiles();
            if ($pending && $preApplyHook) {
                $preApplyHook(array_keys($pending), $logger);
            }
            $applied = [];
            foreach ($pending as $name => $path) {
                $start    = microtime(true);
                $checksum = $this->fileChecksum($path);
                $logger("  [..] {$name}");
                $migration = $this->loadMigration($path);
                if ($this->isSqlite) {
                    $this->db->beginTransaction();
                }
                try {
                    $migration->up($this->db, $this->isSqlite);
                    $duration = (int)round((microtime(true) - $start) * 1000);
                    $stmt = $this->db->prepare(
                        "INSERT INTO {$this->table} (name, checksum, duration_ms) VALUES (?, ?, ?)"
                    );
                    $stmt->execute([$name, $checksum, $duration]);
                    if ($this->db->inTransaction()) {
                        $this->db->commit();
                    }
                    $applied[] = $name;
                    $logger("  [OK] {$name} ({$duration} ms)");
                } catch (\Throwable $e) {
                    if ($this->db->inTransaction()) {
                        $this->db->rollBack();
                    }
                    $logger("  [FAIL] {$name}: " . $e->getMessage());
                    throw $e;
                }
            }
            // A signed update runs this new Migrator inside the old process, where the old Db class
            // (v2.0.0 has neither optimize() nor forgetSchema()) is already loaded.
            if ($applied && $this->isSqlite && self::dbHas('optimize')) Db::optimize($this->db);
            return $applied;
        } finally {
            if (self::dbHas('forgetSchema')) Db::forgetSchema($this->db);
            $this->unlock();
        }
    }

    /** Whether the loaded Db class (possibly an older release's) has $method. */
    private static function dbHas(string $method): bool {
        return method_exists(Db::class, $method);
    }

    /**
     * Mark every existing migration file as applied — without running them.
     * Used once on existing production DB to "seed" schema_migrations so
     * subsequent runs only see new files as pending.
     *
     * Idempotent: existing rows are not duplicated.
     */
    public function baseline(?callable $logger = null): array {
        $logger = $logger ?? static fn(string $m) => null;
        $this->lock();
        try {
            $this->ensureMigrationsTable();
            $marked = [];
            foreach ($this->allFiles() as $name => $path) {
                $exists = $this->db->prepare("SELECT 1 FROM {$this->table} WHERE name = ?");
                $exists->execute([$name]);
                if ($exists->fetchColumn()) {
                    $logger("  [skip] {$name} (already recorded)");
                    continue;
                }
                $checksum = $this->fileChecksum($path);
                $stmt = $this->db->prepare(
                    "INSERT INTO {$this->table} (name, checksum, duration_ms) VALUES (?, ?, 0)"
                );
                $stmt->execute([$name, $checksum]);
                $marked[] = $name;
                $logger("  [seed] {$name}");
            }
            return $marked;
        } finally {
            $this->unlock();
        }
    }

    /**
     * Return status array with: applied (with checksum_ok flag), pending, missing.
     *  - applied: name → ['applied_at', 'checksum_ok' bool|null]
     *  - pending: list of file names not in DB
     *  - missing: rows in DB whose file is gone
     */
    public function status(): array {
        $this->ensureMigrationsTable();
        $rows = $this->ownRows($this->db->query(
            "SELECT name, checksum, applied_at FROM {$this->table} ORDER BY name"
        )->fetchAll(PDO::FETCH_ASSOC) ?: []);
        $files = $this->allFiles();

        $applied = [];
        foreach ($rows as $r) {
            $name = $r['name'];
            $ok   = null;
            if (isset($files[$name])) {
                $ok = $this->checksumMatches($name, $r['checksum'], $this->fileChecksum($files[$name]));
            }
            $applied[$name] = [
                'applied_at'  => $r['applied_at'],
                'checksum_ok' => $ok,
            ];
        }

        $pending = [];
        foreach ($files as $name => $_) {
            if (!isset($applied[$name])) $pending[] = $name;
        }

        $missing = [];
        foreach ($applied as $name => $_) {
            if (!isset($files[$name])) $missing[] = $name;
        }

        return ['applied' => $applied, 'pending' => $pending, 'missing' => $missing];
    }

    /**
     * Scaffold a new migration file. Returns absolute path of the created file.
     */
    public function create(string $name): string {
        $slug = preg_replace('/[^a-z0-9]+/i', '_', strtolower(trim($name)));
        $slug = trim($slug, '_');
        if ($slug === '') {
            throw new \InvalidArgumentException('Migration name cannot be empty after slugifying');
        }
        $ts   = gmdate('YmdHis');
        $file = "{$ts}_{$slug}.php";
        if (!is_dir($this->migrationsDir)) {
            @mkdir($this->migrationsDir, 0750, true);
        }
        $path = $this->migrationsDir . '/' . $file;

        $stub = <<<'PHP'
<?php
/**
 * Migration: %NAME%
 * Generated: %TS%
 */
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        // $now    = $isSqlite ? "datetime('now')" : "NOW()";
        // $autoinc = $isSqlite ? '' : ' AUTO_INCREMENT';
        // $db->exec("CREATE TABLE example (id INTEGER PRIMARY KEY{$autoinc})");
    }
};

PHP;
        $stub = str_replace(['%NAME%', '%TS%'], [$slug, gmdate('c')], $stub);
        file_put_contents($path, $stub);
        return $path;
    }

    // ------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------

    public function ensureMigrationsTable(): void {
        $autoinc = $this->isSqlite ? '' : ' AUTO_INCREMENT';
        $now     = $this->isSqlite ? "datetime('now')" : 'NOW()';
        $short   = MigrationSql::short($this->isSqlite);
        $date    = MigrationSql::datetime($this->isSqlite);
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS {$this->table} (
                id          INTEGER PRIMARY KEY{$autoinc},
                name        {$short} NOT NULL UNIQUE,
                checksum    {$short} NOT NULL,
                applied_at  {$date} NOT NULL DEFAULT ({$now}),
                duration_ms INTEGER NOT NULL DEFAULT 0
            )"
        );
    }

    /**
     * @return array<string,string> name => path, sorted by name (timestamp prefix)
     */
    public function allFiles(): array {
        if (!is_dir($this->migrationsDir)) return [];
        $files = glob(self::globQuote($this->migrationsDir) . '/*.php') ?: [];
        $out = [];
        foreach ($files as $f) {
            $name = $this->namePrefix . basename($f, '.php');
            $out[$name] = $f;
        }
        ksort($out);
        return $out;
    }

    /** @return array<string,string> name => path of files not yet applied */
    public function pendingFiles(): array {
        $rows = $this->db->query("SELECT name FROM {$this->table}")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $applied = array_flip($rows);
        $out = [];
        foreach ($this->allFiles() as $name => $path) {
            if (!isset($applied[$name])) $out[$name] = $path;
        }
        return $out;
    }

    private function loadMigration(string $path): object {
        $obj = require $path;
        if (!is_object($obj) || !method_exists($obj, 'up')) {
            throw new \RuntimeException("Migration {$path} must return an object with up() method");
        }
        return $obj;
    }

    public function fileChecksum(string $path): string {
        return hash_file('sha256', $path);
    }

    /**
     * Hard-fail if any applied migration's file checksum no longer matches
     * what was recorded — indicates the migration was edited after being run,
     * which would silently desync the DB.
     */
    private function verifyChecksums(): void {
        $rows = $this->ownRows($this->db->query(
            "SELECT name, checksum FROM {$this->table}"
        )->fetchAll(PDO::FETCH_ASSOC) ?: []);
        $files = $this->allFiles();
        foreach ($rows as $r) {
            $name = $r['name'];
            if (!isset($files[$name])) continue; // 'missing' handled separately
            $actual = $this->fileChecksum($files[$name]);
            if (!$this->checksumMatches($name, $r['checksum'], $actual)) {
                throw new \RuntimeException(
                    "Migration {$name} was modified after being applied " .
                    "(expected checksum {$r['checksum']}, got {$actual}). " .
                    "Refusing to continue. Restore the original file or write a new migration."
                );
            }
        }
    }

    /** Rows of this runner only: an extension's runner shares its table with other extensions. */
    private function ownRows(array $rows): array {
        if ($this->namePrefix === '') return $rows;
        return array_values(array_filter($rows, fn(array $row): bool => str_starts_with((string)$row['name'], $this->namePrefix)));
    }

    private function checksumMatches(string $name, string $recorded, string $actual): bool {
        if ($recorded === $actual) return true;
        return in_array($actual, self::LEGACY_CHECKSUMS[$name][$recorded] ?? [], true);
    }

    private function lock(): void {
        // R42 (review round 16, findings 1, 7): root no longer creates the lock (it runs as the private directory's owner),
        // but one root left (0644 root:root) stopped every migration of the web user at "Cannot open lock file". A lock is
        // only flocked, never written: a read-only descriptor holds it as well.
        $this->lockHandle = @fopen($this->lockFile, 'c') ?: (is_file($this->lockFile) ? @fopen($this->lockFile, 'r') : false);
        if (!$this->lockHandle) {
            throw new \RuntimeException("Cannot open lock file: {$this->lockFile}");
        }
        $deadline = microtime(true) + self::LOCK_TIMEOUT_SECONDS;
        while (true) {
            if (flock($this->lockHandle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                $this->lockDatabase(max(0, (int)ceil($deadline - microtime(true))));
                return;
            }
            if ((int)$wouldBlock !== 1 && PHP_OS_FAMILY !== 'Windows') { // R28: no file locks, not another migrate
                fclose($this->lockHandle);
                $this->lockHandle = null;
                // R63 (review round 28, finding 9): the 2.1.x updater runs this file with its own FileSystem loaded, which
                // has no noFileLocks(): "Call to undefined method" instead of the reason.
                /** @phpstan-ignore-next-line PHPStan sees only this release's FileSystem. */
                throw new \RuntimeException(method_exists('FileSystem', 'noFileLocks') ? \FileSystem::noFileLocks($this->lockFile)
                    : "{$this->lockFile} cannot be locked: its file system has no file locks (flock). Keep the private directory on a local file system or on a share with working locks.");
            }
            if (microtime(true) >= $deadline) {
                fclose($this->lockHandle);
                $this->lockHandle = null;
                throw new \RuntimeException(
                    "Could not acquire migrations lock within " . self::LOCK_TIMEOUT_SECONDS .
                    "s — another migrate process running?"
                );
            }
            usleep(100_000);
        }
    }

    /**
     * A file lock only excludes processes that see the same file; app servers or containers sharing
     * one MySQL database do not. GET_LOCK is server-wide and released with the connection.
     */
    private function lockDatabase(int $timeoutSeconds): void {
        if ($this->isSqlite) return;
        $name = 'bbe_migrations_' . substr(hash('sha256', (string)$this->db->query('SELECT DATABASE()')->fetchColumn() . '|' . $this->table), 0, 24);
        $stmt = $this->db->prepare('SELECT GET_LOCK(?, ?)');
        $stmt->execute([$name, $timeoutSeconds]);
        if ((int)$stmt->fetchColumn() !== 1) {
            $this->unlock();
            throw new \RuntimeException("Could not acquire migrations lock within " . self::LOCK_TIMEOUT_SECONDS .
                "s — another migrate process running against this database?");
        }
        $this->dbLockName = $name;
    }

    private function unlock(): void {
        if ($this->dbLockName !== null) {
            try {
                $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$this->dbLockName]);
            } catch (\Throwable) {
                // The server drops the lock with the connection anyway.
            }
            $this->dbLockName = null;
        }
        if ($this->lockHandle) {
            @flock($this->lockHandle, LOCK_UN);
            @fclose($this->lockHandle);
            $this->lockHandle = null;
        }
    }

    /**
     * R63 (review round 28, finding 8): a path quoted for glob(). Kept here rather than PathPattern: the 2.1.x updater
     * may run this file after the swap and roll back to a tree without that class.
     */
    private static function globQuote(string $literal): string
    {
        if (DIRECTORY_SEPARATOR === '\\') return $literal;
        return (string)preg_replace('/[\\\\*?\[\]{}]/', '\\\\$0', $literal);
    }
}
