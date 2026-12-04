<?php
/**
 * Store-scoped sales figures for the admin: totals, AOV, daily trend and top products.
 * Money is never summed across currencies — every figure is keyed by lower-case currency code
 * (the key I18n::price() formats with). orders.created_at is UTC; day boundaries follow the
 * PHP display timezone, so "today" means the merchant's calendar day. Revenue is money received:
 * only orders whose payment came in count, less what was refunded of them. Unpaid (pending,
 * failed, awaiting transfer or cash on delivery), cancelled/refunded and synthetic (post-deploy
 * smoke) orders are not revenue.
 *
 * R51 (review round 51, low): a 365-day report took 13 s at 500 000 orders on MySQL, joining every order and order
 * line of the period to its refunds and credits. The reports now sum the orders and lines from covering indexes alone
 * (idx_orders_store_payment_cover, idx_oi_order_cover) and correct them only for the orders that have a refund or a
 * credit note.
 *
 * R52 (idea 61): still 3.8 s for 365 days. Whole days that have closed are read from the daily totals SalesDaily keeps
 * (computed by these same queries for one day each); only the days still open are summed from the orders.
 */
final class SalesReport {
    public const PERIODS = [7, 30, 90, 365];
    private const NOT_REVENUE = "('cancelled', 'refunded')";
    public const PAID = "('paid', 'refund_pending', 'partially_refunded', 'disputed')";
    /** R72: and the rest of a part-shipped order cancelled before payment (PaymentService::UNCHARGED), never received. */
    private const REFUNDED = "('partially_refunded', 'refunded', 'refund_succeeded', 'cancelled_unpaid')";
    /** @var array<string, true> R55: stores whose SalesDaily::refresh() failed in this request */
    public static array $refreshFailed = [];
    /** @var array<string, true> R58: while a page's refreshOnce() is held, the stores its reports refreshed */
    private static array $pageRefreshed = [];
    /** R59: how many refreshOnce() objects are held (nested pages, a page rendering another's part). */
    private static int $pageDepth = 0;
    /** revenueBy() bucket: UTC hour and its quarter ('Y-m-d H:i'). */
    private const QUARTER = -1;

    /**
     * R58 (review round 23, low L2): an admin page holds the returned object while it renders: its reports refresh each
     * store's daily totals at most once, the later ones read what that refresh left (the days it did not get to are
     * summed from the orders). It ends when the object is released (the page function returns). Was: the dashboard
     * refreshed for today's revenue and again for the trend, 9.7 s under a backlog of 1.59 million changes on MySQL.
     * R59 (review round 24, low): held objects are counted and the refreshed stores forgotten when the last one is
     * released. Was: each object restored the copy it took when opened, so a nested one released forgot what the outer
     * page had refreshed meanwhile (refreshed again), and one released out of order brought back a finished page's set.
     */
    public static function refreshOnce(): object {
        self::$pageDepth++;
        $end = static function (): void {
            if (--self::$pageDepth <= 0) {
                self::$pageDepth = 0;
                self::$pageRefreshed = [];
            }
        };
        return new class($end) {
            public function __construct(private readonly Closure $end) {}
            public function __destruct() { ($this->end)(); }
        };
    }

    /**
     * FROM clause of revenue orders `o` with `r.refunded` = what was refunded of each, and its parameters (merge them
     * with :store of revenueCondition()). R50 (review round 20, low): with $sinceUtc only the refunds of orders placed
     * since then are summed (was every refund of the store's history for a 90-day report, ~4.5 s at 500 000 orders), and
     * MySQL reads the store's paid orders of the period through an index starting with store, the PAID states, then
     * the created_at range, instead of a store-wide index.
     * @return array{0: string, 1: array<string, string>}
     */
    public static function revenueSource(string $storeId, ?string $sinceUtc = null): array {
        [$join, $params] = self::refundJoin($storeId, $sinceUtc);
        return ['orders o' . Db::forceIndex('orders', 'idx_orders_store_payment_cover') . $join, $params];
    }

    /**
     * " LEFT JOIN ... r" giving r.refunded of order `o`, and its parameters.
     * @return array{0: string, 1: array<string, string>}
     */
    private static function refundJoin(string $storeId, ?string $sinceUtc, ?string $untilUtc = null): array {
        if (!Db::tableExists('payment_transactions')) return [' LEFT JOIN (SELECT 0 AS order_id, 0 AS refunded) r ON 1 = 0', []];
        $params = [':rstore' => $storeId];
        $bound = '';
        if ($sinceUtc !== null) {
            $bound = ' AND order_id IN (SELECT id FROM orders WHERE store_id = :rostore AND created_at >= :rsince' . ($untilUtc !== null ? ' AND created_at < :runtil' : '') . ')';
            $params += [':rostore' => $storeId, ':rsince' => $sinceUtc] + ($untilUtc !== null ? [':runtil' => $untilUtc] : []);
        }
        $ledger = "SELECT order_id, amount FROM payment_transactions WHERE store_id = :rstore AND status IN " . self::REFUNDED . ' AND ' . PaymentService::goodsRefundSql() . $bound;
        // R65 (review round 25, medium 8): and the item refunds paid back by hand (offLedgerRefunds()).
        if (Db::tableExists('order_refunds')) {
            [$byHand, $byHandParams] = self::offLedgerRefunds($storeId, $sinceUtc, $untilUtc, 'rh');
            $ledger .= " UNION ALL SELECT order_id, amount FROM ({$byHand}) h";
            $params += $byHandParams;
        }
        return [" LEFT JOIN (SELECT order_id, SUM(amount) AS refunded FROM ({$ledger}) l GROUP BY order_id) r ON r.order_id = o.id", $params];
    }

    /**
     * R65 (review round 25, medium 8): the item refunds of returns paid back by hand (an order without a payment id; the
     * admin confirmed the payout, ManualRefundPayout) as rows order_id, amount, of the orders placed in the period. They
     * book no payment transaction (PaymentService::offLedgerCredits()), so the totals kept that money (17.91 € returned,
     * the revenue unchanged). $p prefixes the parameter names.
     * @return array{0: string, 1: array<string, string>}
     */
    private static function offLedgerRefunds(string $storeId, ?string $sinceUtc, ?string $untilUtc, string $p): array {
        $sql = "SELECT x.order_id, x.amount FROM order_refunds x JOIN orders xo ON xo.id = x.order_id
            WHERE x.store_id = :{$p}store AND x.status = 'succeeded' AND (xo.payment_id IS NULL OR xo.payment_id = '')";
        $params = [":{$p}store" => $storeId];
        if ($sinceUtc !== null) {
            $sql .= " AND xo.created_at >= :{$p}since" . ($untilUtc !== null ? " AND xo.created_at < :{$p}until" : '');
            $params += [":{$p}since" => $sinceUtc] + ($untilUtc !== null ? [":{$p}until" => $untilUtc] : []);
        }
        return [$sql, $params];
    }

    /**
     * WHERE condition of revenue orders `o` of :store. R72 (review round 31, low 12): a cancelled order that shipped part of
     * its goods counts (what was not refunded of it is the shipped part's money); was no revenue at all.
     */
    public static function revenueCondition(): string {
        return "o.store_id = :store AND o.is_synthetic = 0 AND (o.status NOT IN " . self::NOT_REVENUE . " OR (o.status = 'cancelled' AND "
            . Fulfillment::shippedPartSql('o') . ")) AND o.payment_status IN " . self::PAID;
    }

    /**
     * revenueCondition() of the orders placed since :since, answerable from idx_orders_store_payment_cover alone.
     * orders.status does not fit into that index on MySQL (key length), so the few cancelled or refunded orders of the
     * period are left out by id (found through idx_orders_store_status_created). status is NOT NULL, so this is the
     * same set of orders.
     * @return array{0: string, 1: array<string, string>}
     */
    private static function revenueWhere(string $storeId, string $sinceUtc, ?string $untilUtc = null): array {
        $until = $untilUtc !== null ? ' AND o.created_at < :until' : '';
        $xUntil = $untilUtc !== null ? ' AND x.created_at < :xuntil' : '';
        return ["o.store_id = :store AND o.is_synthetic = 0 AND o.payment_status IN " . self::PAID . " AND o.created_at >= :since{$until}
            AND o.id NOT IN (SELECT x.id FROM orders x" . Db::forceIndex('orders', 'idx_orders_store_status_created') . " WHERE x.store_id = :xstore AND x.status IN " . self::NOT_REVENUE . " AND x.created_at >= :xsince{$xUntil}
                AND NOT (x.status = 'cancelled' AND " . Fulfillment::shippedPartSql('x') . "))",
            [':store' => $storeId, ':since' => $sinceUtc, ':xstore' => $storeId, ':xsince' => $sinceUtc] + ($untilUtc !== null ? [':until' => $untilUtc, ':xuntil' => $untilUtc] : [])];
    }

    /** UTC timestamp of local midnight at the start of the period ending today (1 = today only). */
    public static function sinceUtc(int $days, ?DateTimeImmutable $now = null): string {
        $local = ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $start = $local->setTime(0, 0)->modify('-' . max(0, $days - 1) . ' days');
        return $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Revenue orders placed since $sinceUtc (and before $untilUtc) and their revenue (total less what was refunded of
     * them), per currency and, with $hourly, per UTC hour ('' otherwise). The orders are counted from the index; the
     * refunds of those orders are summed from the refunds and taken off. $bucket: the leading characters of created_at that
     * @return list<array{currency:string, hour_utc:string, orders:int, revenue:int}>
     */
    private static function revenueBy(string $storeId, string $sinceUtc, ?string $untilUtc, int $bucket): array {
        $db = Db::get();
        // R55 (review round 20, low): QUARTER groups an hour by its quarters (a zone off by a half or three quarters of
        // an hour starts its day on one); was by the minute, which ran out of memory at 300 000 orders.
        // R57 (review round 22, low): the quarter's number from one minute read (was: a CASE of three string compares,
        // in the select and the grouping, five times slower on MariaDB).
        $quarter = Db::isSqlite() ? 'CAST(SUBSTR(o.created_at, 15, 2) AS INTEGER) / 15' : 'MINUTE(o.created_at) DIV 15';
        $length = $bucket === self::QUARTER ? 13 : $bucket;
        $columns = 'LOWER(o.currency) AS currency, ' . ($length > 0 ? "SUBSTR(o.created_at, 1, {$length})" : "''") . ' AS hour_utc'
            . ($bucket === self::QUARTER ? ", {$quarter} AS quarter" : '');
        $group = 'LOWER(o.currency)' . ($length > 0 ? ", SUBSTR(o.created_at, 1, {$length})" : '') . ($bucket === self::QUARTER ? ", {$quarter}" : '');
        [$where, $params] = self::revenueWhere($storeId, $sinceUtc, $untilUtc);
        $stmt = $db->prepare("SELECT {$columns}, COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS revenue
            FROM orders o" . Db::forceIndex('orders', 'idx_orders_store_payment_cover', $db) . " WHERE {$where} GROUP BY {$group}");
        $stmt->execute($params);
        $rows = [];
        $at = static fn(array $row): string => (string)$row['hour_utc'] . (isset($row['quarter']) ? ':' . sprintf('%02d', (int)$row['quarter'] * 15) : '');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[$row['currency'] . '|' . $at($row)] = ['currency' => (string)$row['currency'], 'hour_utc' => $at($row),
                'orders' => (int)$row['orders'], 'revenue' => (int)$row['revenue']];
        }
        if ($rows !== [] && Db::tableExists('payment_transactions')) {
            $until = $untilUtc !== null ? ' AND o.created_at < :until' : '';
            // R52: a short period (a day SalesDaily builds, today) starts from its orders, not from every refund of the
            // store (MySQL started from the refunds: 28 ms a day at 500 000 orders, of which 10 000 refunded).
            $short = strtotime(($untilUtc ?? gmdate('Y-m-d H:i:s')) . ' UTC') - strtotime($sinceUtc . ' UTC') <= 31 * 86400;
            $from = $short ? 'orders o' . Db::forceIndex('orders', 'idx_orders_store_payment_cover', $db) . ' JOIN payment_transactions pt ON pt.order_id = o.id'
                : 'payment_transactions pt JOIN orders o ON o.id = pt.order_id';
            $stmt = $db->prepare("SELECT {$columns}, COALESCE(SUM(pt.amount), 0) AS refunded
                FROM {$from}
                WHERE pt.store_id = :rstore AND pt.status IN " . self::REFUNDED . ' AND ' . PaymentService::goodsRefundSql('pt.') . ' AND ' . self::revenueCondition() . " AND o.created_at >= :since{$until}
                GROUP BY {$group}");
            $stmt->execute([':rstore' => $storeId, ':store' => $storeId, ':since' => $sinceUtc] + ($untilUtc !== null ? [':until' => $untilUtc] : []));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = $row['currency'] . '|' . $at($row);
                if (isset($rows[$key])) $rows[$key]['revenue'] -= (int)$row['refunded'];
            }
        }
        if ($rows !== [] && Db::tableExists('order_refunds')) {
            [$byHand, $byHandParams] = self::offLedgerRefunds($storeId, $sinceUtc, $untilUtc, 'h');
            $stmt = $db->prepare("SELECT {$columns}, COALESCE(SUM(h.amount), 0) AS refunded FROM ({$byHand}) h JOIN orders o ON o.id = h.order_id
                WHERE " . self::revenueCondition() . " GROUP BY {$group}");
            $stmt->execute($byHandParams + [':store' => $storeId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = $row['currency'] . '|' . $at($row);
                if (isset($rows[$key])) $rows[$key]['revenue'] -= (int)$row['refunded'];
            }
        }
        return array_values($rows);
    }

    /**
     * R52: revenue orders placed in [$sinceUtc, $untilUtc) and their revenue per currency, as totals() counts them
     * (SalesDaily stores them per day).
     * @return array<string, array{orders:int, revenue:int}>
     */
    public static function revenueRows(string $storeId, string $sinceUtc, string $untilUtc): array {
        $out = [];
        foreach (self::revenueBy($storeId, $sinceUtc, $untilUtc, 0) as $row) $out[$row['currency']] = ['orders' => $row['orders'], 'revenue' => $row['revenue']];
        return $out;
    }

    /**
     * R52: how a report of the orders placed since $sinceUtc is read: the whole days [from, to) SalesDaily has built,
     * and the UTC ranges [since, until|null) summed from the orders (a first part day, the days still open). Without
     * the daily totals (migration not applied) everything is summed from the orders.
     * @return array{0: ?array{0: string, 1: string}, 1: list<array{0: string, 1: ?string}>}
     */
    private static function parts(string $storeId, string $sinceUtc, ?DateTimeImmutable $now = null, bool $afterRefresh = false): array {
        $from = SalesDaily::dayOf($sinceUtc);
        $raw = [];
        if (SalesDaily::dayStartUtc($from) !== $sinceUtc) {
            $from = SalesDaily::nextDay($from);
            $raw[] = [$sinceUtc, SalesDaily::dayStartUtc($from)];
        }
        // R58 (review round 23, low L2): a period without a closed day (today's revenue on the dashboard and the order
        // list) is summed from the orders whatever the built days are, so it does not refresh them. Was: a refresh for
        // it, 4.95 s for the order list under a backlog of changes on MySQL.
        if ($from >= SalesDaily::openDay($now)) return [null, [[$sinceUtc, null]]];
        // R55 (review round 20, medium 3): a refresh that fails (SQLite "database is locked" behind a writer holding it
        // for longer than the busy timeout, a MySQL lock wait timeout) answered the reports and the dashboard with a 500.
        // The report then sums the orders; the next request or the worker builds the days. The other reports of the same
        // request (the dashboard reads three) do not wait for the lock again.
        $refreshed = false;
        if (!isset(self::$refreshFailed[$storeId])) {
            try {
                // R57 (review round 22, low): a second report of the same page reads what the first one's refresh left
                // (the days it did not get to are summed from the orders, SalesDaily::builtUntil()). Was: the Reports
                // page refreshed for the trend and again for the best sellers, twice the request's seconds. R58: any
                // report of a page that opened refreshOnce() after the first one that refreshed.
                if ($afterRefresh || isset(self::$pageRefreshed[$storeId])) {
                    $refreshed = SalesDaily::available();
                } else {
                    if (self::$pageDepth > 0) self::$pageRefreshed[$storeId] = true;
                    $refreshed = SalesDaily::refresh($storeId, SalesDaily::$requestSeconds);
                }
            } catch (PDOException $e) {
                if (Db::transactionOpen()) throw $e;
                Logger::warning('sales_daily.refresh_failed', ['store' => $storeId, 'error' => $e->getMessage()]);
                self::$refreshFailed[$storeId] = true;
            }
        }
        if (!$refreshed) return [null, [[$sinceUtc, null]]];
        $to = min(SalesDaily::openDay($now), SalesDaily::builtUntil($storeId));
        if ($from >= $to) return [null, [[$sinceUtc, null]]];
        $raw[] = [SalesDaily::dayStartUtc($to), null];
        return [[$from, $to], $raw];
    }

    /** @return array<string, array{orders:int, revenue:int, aov:int}> currency => figures, sorted by currency */
    public static function totals(string $storeId, string $sinceUtc): array {
        $sums = [];
        [$days, $raw] = self::parts($storeId, $sinceUtc);
        if ($days !== null) {
            foreach (SalesDaily::days($storeId, $days[0], $days[1]) as $currency => $perDay) {
                foreach ($perDay as $figures) {
                    $sums[$currency]['orders'] = ($sums[$currency]['orders'] ?? 0) + $figures['orders'];
                    $sums[$currency]['revenue'] = ($sums[$currency]['revenue'] ?? 0) + $figures['revenue'];
                }
            }
        }
        foreach ($raw as [$since, $until]) {
            foreach (self::revenueBy($storeId, $since, $until, 0) as $row) {
                $sums[$row['currency']]['orders'] = ($sums[$row['currency']]['orders'] ?? 0) + $row['orders'];
                $sums[$row['currency']]['revenue'] = ($sums[$row['currency']]['revenue'] ?? 0) + $row['revenue'];
            }
        }
        $out = [];
        foreach ($sums as $currency => $figures) {
            $orders = $figures['orders'];
            $revenue = $figures['revenue'];
            $out[$currency] = ['orders' => $orders, 'revenue' => $revenue, 'aov' => $orders > 0 ? (int)round($revenue / $orders) : 0];
        }
        ksort($out);
        return $out;
    }

    /**
     * totals() of the period of a trend() (the same orders), without reading them again.
     * @param array<string, array<string, array{orders:int, revenue:int}>> $trend
     * @return array<string, array{orders:int, revenue:int, aov:int}>
     */
    public static function totalsOf(array $trend): array {
        $out = [];
        foreach ($trend as $currency => $days) {
            $orders = array_sum(array_column($days, 'orders'));
            $revenue = array_sum(array_column($days, 'revenue'));
            if ($orders > 0) $out[$currency] = ['orders' => $orders, 'revenue' => $revenue, 'aov' => (int)round($revenue / $orders)];
        }
        ksort($out);
        return $out;
    }

    /**
     * Daily revenue per currency for the last $days local days, oldest first, zero-filled.
     * @return array<string, array<string, array{orders:int, revenue:int}>> currency => Y-m-d => figures
     */
    public static function trend(string $storeId, int $days, ?DateTimeImmutable $now = null): array {
        $since = self::sinceUtc($days, $now);
        // Hour buckets keep the SQL portable (SQLite/MySQL) and let PHP shift them into local days.
        $zone = new DateTimeZone(date_default_timezone_get());
        $utc = new DateTimeZone('UTC');
        $emptyDays = [];
        $day = new DateTimeImmutable($since, $utc);
        for ($i = 0; $i < max(1, $days); $i++) {
            $emptyDays[$day->setTimezone($zone)->modify("+{$i} days")->format('Y-m-d')] = ['orders' => 0, 'revenue' => 0];
        }
        $out = [];
        [$built, $raw] = self::parts($storeId, $since, $now);
        if ($built !== null) {
            foreach (SalesDaily::days($storeId, $built[0], $built[1]) as $currency => $perDay) {
                $out[$currency] ??= $emptyDays;
                foreach ($perDay as $localDay => $figures) {
                    if (!isset($out[$currency][$localDay])) continue;
                    $out[$currency][$localDay]['orders'] += $figures['orders'];
                    $out[$currency][$localDay]['revenue'] += $figures['revenue'];
                }
            }
        }
        // R54 (low): a zone off by a half or three quarters of an hour (Kathmandu, Newfoundland) starts its day inside a UTC
        // hour: the orders of the day's first minutes counted the day before. Its orders are grouped by the minute.
        // R55 (review round 20, low): every offset the zone has in the period, not only those at its ends (Lord Howe is
        // +10:30 in winter, +11 in summer: a year from summer to summer was grouped by the hour), and by the quarter hour.
        $startAt = new DateTimeImmutable($since, $utc);
        $endAt = $now ?? new DateTimeImmutable('now');
        $offsets = [$zone->getOffset($startAt), $zone->getOffset($endAt)];
        foreach ($zone->getTransitions($startAt->getTimestamp(), max($startAt->getTimestamp(), $endAt->getTimestamp())) ?: [] as $transition) {
            $offsets[] = (int)$transition['offset'];
        }
        $bucket = array_filter($offsets, static fn(int $offset): bool => $offset % 3600 !== 0) === [] ? 13 : self::QUARTER;
        foreach ($raw as [$rawSince, $rawUntil]) {
            foreach (self::revenueBy($storeId, $rawSince, $rawUntil, $bucket) as $row) {
                $currency = $row['currency'];
                $out[$currency] ??= $emptyDays;
                $localDay = (new DateTimeImmutable($row['hour_utc'] . ($bucket === 13 ? ':00:00' : ':00'), $utc))->setTimezone($zone)->format('Y-m-d');
                // An order stamped after today (a clock ahead, an import) counts today, as totals() counts it.
                // The first hour of a zone off by a half hour starts before the first local day: it is that day.
                if (!isset($out[$currency][$localDay])) $localDay = (string)($localDay < array_key_first($emptyDays) ? array_key_first($emptyDays) : array_key_last($emptyDays));
                $out[$currency][$localDay]['orders'] += $row['orders'];
                $out[$currency][$localDay]['revenue'] += $row['revenue'];
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Best sellers by revenue, one row per variant (each variant has its own SKU and name). Revenue is money received
     * like totals(): an item refund (a completed credit note line) is taken off the line it refunded; the rest of what
     * was refunded of an order (a full or amount refund, shipping) off its lines in proportion to what is left of them,
     * so a product never shows more than the order brought in and an item refund never lowers another product.
     * SKU and name are those of the product's latest line of the period.
     * $afterRefresh: another report of this request refreshed the store just before (trend() on the Reports page).
     * @return array<string, list<array{product_id:int, variant_id:?int, sku:string, name:string, quantity:int, revenue:int}>> currency => best sellers by revenue
     */
    public static function topProducts(string $storeId, string $sinceUtc, int $limit = 10, bool $afterRefresh = false): array {
        $db = Db::get();
        [$built, $raw] = self::parts($storeId, $sinceUtc, null, $afterRefresh);
        $rawGroups = array_map(static fn(array $part): array => self::productGroups($storeId, $part[0], $part[1]), $raw);
        // R53: ranked in SQL (a year of a large catalogue took 3.1 s here): the $limit best sellers of the built days and
        // every built group of a product sold in the days summed from the orders, which may climb above them. Any other
        // group's revenue is what was built, below those $limit (what the orders add is never negative).
        $alsoProducts = array_values(array_unique(array_merge([], ...array_map(static fn(array $part): array => array_column($part, 'product_id'), $rawGroups))));
        $groups = $built !== null ? SalesDaily::productGroups($storeId, $built[0], $built[1], max(0, $limit), $alsoProducts) : [];
        foreach ($rawGroups as $part) {
            foreach ($part as $key => $group) {
                $groups[$key] = isset($groups[$key]) ? [
                    'variant_id' => $groups[$key]['variant_id'] ?? $group['variant_id'],
                    'line_id' => max($groups[$key]['line_id'], $group['line_id']),
                    'quantity' => $groups[$key]['quantity'] + $group['quantity'],
                    'revenue' => $groups[$key]['revenue'] + $group['revenue'],
                ] + $groups[$key] : $group;
            }
        }
        usort($groups, static fn(array $a, array $b): int => [$b['revenue'], $b['quantity'], $a['product_id'], $a['variant_id'] ?? -1]
            <=> [$a['revenue'], $a['quantity'], $b['product_id'], $b['variant_id'] ?? -1]);
        $picked = [];
        foreach ($groups as $group) {
            if (count($picked[$group['currency']] ?? []) < $limit) $picked[$group['currency']][] = $group;
        }
        $lines = array_merge(...array_map(static fn(array $rows): array => array_column($rows, 'line_id'), array_values($picked)));
        $names = [];
        if ($lines !== []) {
            $stmt = $db->prepare('SELECT id, sku, name FROM order_items WHERE id IN (' . implode(',', array_fill(0, count($lines), '?')) . ')');
            $stmt->execute($lines);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $line) $names[(int)$line['id']] = $line;
        }
        $out = [];
        foreach ($picked as $currency => $rows) {
            foreach ($rows as $row) {
                $out[$currency][] = [
                    'product_id' => $row['product_id'],
                    'variant_id' => $row['variant_id'],
                    'sku' => (string)($names[$row['line_id']]['sku'] ?? ''),
                    'name' => (string)($names[$row['line_id']]['name'] ?? ''),
                    'quantity' => $row['quantity'],
                    'revenue' => (int)round($row['revenue']),
                ];
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * R52: best-seller groups of the revenue orders placed in [$sinceUtc, $untilUtc) (open-ended without $untilUtc), keyed
     * "currency|product_id|variant_key": quantity, revenue as topProducts() counts it (refunds and credit notes taken off)
     * and the latest line (for SKU and name). SalesDaily stores them per day.
     * @return array<string, array{currency:string, product_id:int, variant_id:?int, line_id:int, quantity:int, revenue:float}>
     */
    public static function productGroups(string $storeId, string $sinceUtc, ?string $untilUtc = null): array {
        $db = Db::get();
        $group = 'LOWER(o.currency), oi.product_id, COALESCE(oi.variant_id, 0)';
        // What a line brings in when its order has neither a refund nor a credit note (see refundCorrections()).
        $plain = 'CASE WHEN oi.total <= 0 OR o.total <= 0 THEN 0 ELSE oi.total END';
        [$where, $params] = self::revenueWhere($storeId, $sinceUtc, $untilUtc);
        $stmt = $db->prepare("SELECT LOWER(o.currency) AS currency, oi.product_id, COALESCE(oi.variant_id, 0) AS variant_key, MAX(oi.variant_id) AS variant_id,
                MAX(oi.id) AS line_id, COALESCE(SUM(oi.quantity), 0) AS quantity, COALESCE(SUM({$plain}), 0) AS revenue
            FROM orders o" . Db::forceIndex('orders', 'idx_orders_store_payment_cover', $db)
            . ' JOIN order_items oi' . Db::forceIndex('order_items', 'idx_oi_order_cover', $db) . " ON oi.order_id = o.id
            WHERE {$where} AND o.status <> 'cancelled' GROUP BY {$group}");
        $stmt->execute($params);
        $groups = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $groups[$row['currency'] . '|' . $row['product_id'] . '|' . $row['variant_key']] = [
                'currency' => (string)$row['currency'],
                'product_id' => (int)$row['product_id'],
                'variant_id' => $row['variant_id'] === null ? null : (int)$row['variant_id'],
                'line_id' => (int)$row['line_id'],
                'quantity' => (int)$row['quantity'],
                'revenue' => (float)$row['revenue'],
            ];
        }
        foreach (self::refundCorrections($db, $storeId, $sinceUtc, $untilUtc, $plain, $group) as $row) {
            $key = $row['currency'] . '|' . $row['product_id'] . '|' . $row['variant_key'];
            if (isset($groups[$key])) $groups[$key]['revenue'] += (float)$row['delta'];
        }
        foreach (self::cancelledShippedGroups($db, $storeId, $sinceUtc, $untilUtc) as $key => $row) {
            if (!isset($groups[$key])) {
                $groups[$key] = $row;
                continue;
            }
            $groups[$key]['quantity'] += $row['quantity'];
            $groups[$key]['revenue'] += $row['revenue'];
            $groups[$key]['line_id'] = max($groups[$key]['line_id'], $row['line_id']);
        }
        return $groups;
    }

    /**
     * R73 (review round 31, low 15): the best-seller groups of the period's cancelled orders that shipped part of their goods
     * (revenueCondition()): the shipped units only, each line's shipped slice (Fulfillment::shippedSlices()) less its
     * credit notes, in the share of the order's revenue (its total less refunds) to what it charged for the shipped part.
     * Was: every line counted whole, the goods never shipped among the best sellers. A few orders: built line by line.
     * @return array<string, array{currency:string, product_id:int, variant_id:?int, line_id:int, quantity:int, revenue:float}>
     */
    private static function cancelledShippedGroups(PDO $db, string $storeId, string $sinceUtc, ?string $untilUtc): array {
        [$where, $params] = self::revenueWhere($storeId, $sinceUtc, $untilUtc);
        [$refunds, $refundParams] = self::refundJoin($storeId, $sinceUtc, $untilUtc);
        $stmt = $db->prepare("SELECT o.id, COALESCE(r.refunded, 0) AS refunded FROM orders o{$refunds} WHERE {$where} AND o.status = 'cancelled'");
        $stmt->execute($params + $refundParams);
        $credited = Db::tableExists('credit_note_items') ? $db->prepare("SELECT cni.order_item_id, SUM(cni.gross) AS gross FROM credit_note_items cni
            JOIN order_refunds rf ON rf.id = cni.refund_id WHERE rf.order_id = ? AND rf.store_id = ? AND rf.status = 'succeeded' GROUP BY cni.order_item_id") : null;
        $groups = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $order = Orders::byId((int)$row['id']);
            if (!$order) continue;
            $credits = [];
            if ($credited !== null) {
                $credited->execute([(int)$order['id'], $storeId]);
                $credits = array_map('intval', array_column($credited->fetchAll(PDO::FETCH_ASSOC), 'gross', 'order_item_id'));
            }
            $slices = Fulfillment::shippedSlices($order);
            $charged = min((int)$order['total'] - (int)Fulfillment::unshippedGross((int)$order['id']), PaymentService::chargedTotal($order)) - array_sum($credits);
            $kept = (int)$order['total'] - (int)$row['refunded'];
            foreach (Orders::items((int)$order['id']) as $item) {
                [$units, $gross] = $slices[(int)$item['id']] ?? [0, 0];
                if ($units <= 0) continue;
                $line = max(0, $gross - ($credits[(int)$item['id']] ?? 0));
                $revenue = $charged <= 0 || $kept <= 0 ? 0.0 : $line * min(1.0, $kept / $charged);
                $key = strtolower((string)$order['currency']) . '|' . (int)$item['product_id'] . '|' . (int)($item['variant_id'] ?? 0);
                $groups[$key] ??= ['currency' => strtolower((string)$order['currency']), 'product_id' => (int)$item['product_id'],
                    'variant_id' => $item['variant_id'] === null ? null : (int)$item['variant_id'], 'line_id' => 0, 'quantity' => 0, 'revenue' => 0.0];
                $groups[$key]['quantity'] += $units;
                $groups[$key]['revenue'] += $revenue;
                $groups[$key]['line_id'] = max($groups[$key]['line_id'], (int)$item['id']);
            }
        }
        return $groups;
    }

    /**
     * For the revenue orders of the period that have a refund or a credit note: per best-seller group, what their lines
     * really brought in less the $plain amount topProducts() counted for them.
     * @return list<array{currency:string, product_id:int|string, variant_key:int|string, delta:float|int|string}>
     */
    private static function refundCorrections(PDO $db, string $storeId, string $sinceUtc, ?string $untilUtc, string $plain, string $group): array {
        // R52: only the orders of the period (a day's build read every refunded order of the store, 130 ms a day).
        $periodOrders = 'SELECT id FROM orders WHERE store_id = :aostore AND created_at >= :aosince' . ($untilUtc !== null ? ' AND created_at < :aountil' : '');
        $affected = [];
        $params = [];
        if (Db::tableExists('payment_transactions')) {
            $affected[] = 'SELECT order_id FROM payment_transactions WHERE store_id = :astore AND status IN ' . self::REFUNDED . " AND order_id IN ({$periodOrders})";
            $params += [':astore' => $storeId, ':aostore' => $storeId, ':aosince' => $sinceUtc] + ($untilUtc !== null ? [':aountil' => $untilUtc] : []);
        }
        $credits = '';
        if (Db::tableExists('credit_note_items') && Db::tableExists('order_refunds')) {
            $affected[] = "SELECT rf.order_id FROM order_refunds rf JOIN credit_note_items cni ON cni.refund_id = rf.id WHERE rf.store_id = :afstore AND rf.status = 'succeeded'
                AND rf.order_id IN (" . str_replace([':aostore', ':aosince', ':aountil'], [':afostore', ':afosince', ':afountil'], $periodOrders) . ')';
            $params += [':afstore' => $storeId, ':afostore' => $storeId, ':afosince' => $sinceUtc] + ($untilUtc !== null ? [':afountil' => $untilUtc] : []);
            $credited = "SELECT %s, SUM(cni.gross) AS credited FROM credit_note_items cni JOIN order_refunds rf ON rf.id = cni.refund_id
                WHERE rf.store_id = :cstore AND rf.status = 'succeeded'
                  AND rf.order_id IN (SELECT id FROM orders WHERE store_id = :cstore_o AND created_at >= :csince" . ($untilUtc !== null ? ' AND created_at < :cuntil' : '') . ") GROUP BY %s";
            $credits = ' LEFT JOIN (' . sprintf($credited, 'cni.order_item_id', 'cni.order_item_id') . ') ci ON ci.order_item_id = oi.id'
                . ' LEFT JOIN (' . sprintf(str_replace([':cstore', ':csince', ':cuntil'], [':costore', ':cosince', ':countil'], $credited), 'rf.order_id', 'rf.order_id') . ') co ON co.order_id = o.id';
            $params += [':cstore' => $storeId, ':cstore_o' => $storeId, ':csince' => $sinceUtc, ':costore' => $storeId, ':costore_o' => $storeId, ':cosince' => $sinceUtc];
            if ($untilUtc !== null) $params += [':cuntil' => $untilUtc, ':countil' => $untilUtc];
        }
        if ($affected === []) return [];
        [$refunds, $refundParams] = self::refundJoin($storeId, $sinceUtc, $untilUtc);
        $line = $credits === '' ? 'oi.total' : '(oi.total - COALESCE(ci.credited, 0))';
        $order = $credits === '' ? 'o.total' : '(o.total - COALESCE(co.credited, 0))';
        $rest = $credits === '' ? 'COALESCE(r.refunded, 0)' : '(COALESCE(r.refunded, 0) - COALESCE(co.credited, 0))';
        $kept = "CASE WHEN {$line} <= 0 OR {$order} <= 0 THEN 0 WHEN {$rest} <= 0 THEN {$line}
            WHEN {$rest} >= {$order} THEN 0 ELSE {$line} * 1.0 * ({$order} - {$rest}) / {$order} END";
        $stmt = $db->prepare("SELECT LOWER(o.currency) AS currency, oi.product_id, COALESCE(oi.variant_id, 0) AS variant_key, SUM({$kept}) - SUM({$plain}) AS delta
            FROM (" . implode(' UNION ', $affected) . ") a JOIN orders o ON o.id = a.order_id{$refunds} JOIN order_items oi ON oi.order_id = o.id{$credits}
            WHERE " . self::revenueCondition() . " AND o.status <> 'cancelled' AND o.created_at >= :since" . ($untilUtc !== null ? ' AND o.created_at < :until' : '') . "
            GROUP BY {$group}");
        $stmt->execute($params + $refundParams + [':store' => $storeId, ':since' => $sinceUtc] + ($untilUtc !== null ? [':until' => $untilUtc] : []));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
