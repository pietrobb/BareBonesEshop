<?php
declare(strict_types=1);

/**
 * Packeta parcel tracking by polling (Packeta pushes nothing to the shop): the worker queues one packeta_tracking job at
 * most every INTERVAL_SECONDS while tracking is switched on in Admin → Shipping → Packeta (off by default, and only with
 * the API connected). The job asks packetStatus for the shipped Packeta parcels of every store that are not final yet and
 * records their status like a tracking webhook (ShippingService::applyPolledTracking()):
 *  - 7 delivered: the label is delivered, and the order once its last parcel is (OrderWorkflow "delivered");
 *  - 9 posted back, 10 returned, 11 cancelled, 17/18 rejected, 20 storage time expired: the label is "failed" and the
 *    admin is told once per status (an incident on the dashboard and an audit row). The order is not moved: a return is
 *    received with the existing "returned" transition once the goods are back. R68 (review round 27, low): only 7, 10 and
 *    11 are final; a parcel posted back (9) or turning back (isReturning) is polled until it is returned (10).
 */
final class PacketaTracking
{
    public const JOB = 'packeta_tracking';
    public const INTERVAL_SECONDS = 3 * 3600;
    /** Labels asked about per store and run (the least recently checked first). */
    public const BATCH = 100;
    /** R71: a parcel labelled within this many days is asked about before the older open ones. */
    public const RECENT_DAYS = 30;
    /** Label statuses still worth asking about. */
    private const OPEN_STATUSES = ['created', 'in_transit', 'out_for_delivery', 'ready_for_pickup'];
    /** Packeta codes the admin must act on: code => what happened. */
    public const FLAGGED = [9 => 'returning', 10 => 'returned', 11 => 'cancelled', 17 => 'rejected', 18 => 'rejected', 20 => 'expired'];
    /** R68 (review round 27, low): Packeta codes after which a parcel changes no more: delivered, returned, cancelled. */
    public const FINAL_CODES = [7, 10, 11];
    /** R70: the stored code of a parcel Packeta does not know (PacketIdFault) or whose AWB is no packet id (reported once). */
    public const UNKNOWN_CODE = -1;
    /** R68: consecutive failed calls (Packeta unreachable, a wrong password) that end a run. */
    public const FAILURE_LIMIT = 5;
    /** R68: seconds one run may poll (all stores together); the rest waits for the next run. */
    public const TIME_BUDGET_SECONDS = 120;
    /** R73: an open parcel older than RECENT_DAYS is asked about once in this many seconds (a recent one every run). */
    public const OLDER_RECHECK_SECONDS = 86400;

    /**
     * Queue one tracking job when tracking is on and the last one was queued INTERVAL_SECONDS ago or longer. The marker is
     * claimed under an exclusive lock, so concurrent workers queue it once.
     */
    public static function enqueueIfDue(string $markerFile, ?int $now = null): bool
    {
        if (!PacketaSettings::trackingEnabled()) return false;
        $now ??= time();
        $dir = dirname($markerFile);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('PacketaTracking: cannot create marker directory');
        $handle = fopen($markerFile, 'c+');
        if ($handle === false) throw new RuntimeException('PacketaTracking: cannot open marker file');
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) return false;
            $last = (int)trim((string)stream_get_contents($handle));
            if ($last > 0 && $now - $last < self::INTERVAL_SECONDS) return false;
            JobQueue::push(self::JOB, [], 8);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string)$now);
            fflush($handle);
            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Worker job: poll every store's open Packeta parcels. @return array{polled: int, updated: int, flagged: int, stopped: bool} */
    public static function handleJob(array $payload = [], array $job = []): array
    {
        $totals = ['polled' => 0, 'updated' => 0, 'flagged' => 0, 'stopped' => false];
        if (!PacketaSettings::trackingEnabled()) return $totals;
        // R68 (review round 27, low): one run shares a time budget and the count of consecutive Packeta failures.
        $run = ['deadline' => microtime(true) + self::TIME_BUDGET_SECONDS, 'failures' => 0, 'stopped' => false];
        // R73 (review round 31, low 25): every open parcel not checked since the run began (an older one: for
        // OLDER_RECHECK_SECONDS) is asked about, page by page; a run whose time budget ends goes on in a follow-up job with
        // the same start. Was: one page of BATCH per store and run, so at most 800 parcels a day — 2000 open parcels of the
        // last 30 days were each checked once in ~3 days.
        $dueAt = (int)($payload['due_at'] ?? 0) ?: time();
        $previous = StoreContext::current();
        try {
            foreach (array_keys(Bootstrap::stores()['stores'] ?? []) as $storeCode) {
                if ($run['stopped']) break;
                try {
                    Bootstrap::initStoreContext('/', '', (string)$storeCode);
                    if (!StoreContext::current()->allows('shipping')) continue;
                    foreach (self::pollDue(null, $run, $dueAt) as $key => $count) {
                        if ($key !== 'stopped') $totals[$key] += $count;
                    }
                } catch (JobLeaseLost $e) {
                    throw $e; // another worker owns the job now: this run ends
                } catch (Throwable $e) {
                    Logger::exception('packeta.tracking_store_failed', $e, ['store' => (string)$storeCode]);
                }
            }
        } finally {
            StoreContext::activate($previous);
        }
        $totals['stopped'] = $run['stopped'];
        // Stopped by the time budget, not by Packeta failing: the parcels still due wait for the follow-up job only.
        if ($run['stopped'] && $run['failures'] < self::FAILURE_LIMIT) JobQueue::push(self::JOB, ['due_at' => $dueAt], 8);
        return $totals;
    }

    /**
     * R73: poll the current store's open parcels page by page until none is due at $dueAt (pollStore()) or the run stops.
     * Each asked parcel is touched, so every page is new and the loop ends.
     * @param array{deadline: ?float, failures: int, stopped: bool} $run
     * @param-out array{deadline: ?float, failures: int, stopped: bool} $run
     * @return array{polled: int, updated: int, flagged: int, stopped: bool}
     */
    public static function pollDue(?ShippingAdapter $adapter, array &$run, int $dueAt): array
    {
        $totals = ['polled' => 0, 'updated' => 0, 'flagged' => 0, 'stopped' => false];
        do {
            $page = self::pollStore($adapter, self::BATCH, $run, $dueAt);
            foreach (['polled', 'updated', 'flagged'] as $key) $totals[$key] += $page[$key];
        } while ($page['polled'] > 0 && !$run['stopped']);
        $totals['stopped'] = $run['stopped'];
        return $totals;
    }

    /**
     * Poll the current store's shipped Packeta parcels that are not final (label created … ready for pick-up, and a
     * parcel coming back), the least recently checked first. Each checked label is touched (updated_at), so a long list
     * is worked through over the runs.
     * R68 (review round 27, low): a run stops after FAILURE_LIMIT consecutive failed calls (Packeta unreachable, a wrong
     * password: every other parcel would wait its 20 s timeout too) or once its time budget is spent, and renews the
     * job's lease between calls (JobQueue::heartbeat(); was: 100 × 20 s per store against a 300 s lease). Code 9 "posted
     * back" is not final: the parcel is polled until 7 delivered, 10 returned or 11 cancelled, each flagged status (and a
     * parcel turning back, isReturning) reported once.
     * @param array{deadline: ?float, failures: int, stopped: bool}|null $run shared by the stores of one job run
     * @param-out array{deadline: ?float, failures: int, stopped: bool} $run
     * @return array{polled: int, updated: int, flagged: int, stopped: bool}
     */
    public static function pollStore(?ShippingAdapter $adapter = null, int $limit = self::BATCH, ?array &$run = null, ?int $dueAt = null): array
    {
        $run ??= ['deadline' => null, 'failures' => 0, 'stopped' => false];
        $counts = ['polled' => 0, 'updated' => 0, 'flagged' => 0, 'stopped' => false];
        $adapter ??= Adapters::provider('shipping', 'packeta');
        if (!$adapter instanceof ShippingAdapter) return $counts;
        $db = Db::get();
        $store = StoreContext::current()->id();
        $open = implode(',', array_fill(0, count(self::OPEN_STATUSES), '?'));
        // A parcel is on its way once its shipment is shipped, or (a label of the whole order) once the order is.
        $shipped = Db::hasColumn('shipping_labels', 'shipment_id')
            ? "(s.status = 'shipped' OR (l.shipment_id IS NULL AND o.status = 'shipped'))" : "o.status = 'shipped'";
        $join = Db::hasColumn('shipping_labels', 'shipment_id') ? ' LEFT JOIN shipments s ON s.id = l.shipment_id AND s.store_id = l.store_id' : '';
        $codes = Db::hasColumn('shipping_labels', 'carrier_status_code');
        // A parcel coming back ("failed" before its final code) is still asked about.
        $state = $codes ? "(l.status IN ({$open}) OR (l.status = 'failed' AND (l.carrier_status_code IS NULL OR l.carrier_status_code NOT IN (" . implode(',', self::FINAL_CODES) . '))))'
            : "l.status IN ({$open})";
        // Pick-up point and home-delivery packets alike: both are tracked by packetStatus.
        $limit = max(1, min(1000, $limit));
        $select = static function (string $age, int $count, ?int $checkedBefore) use ($db, $codes, $join, $state, $shipped, $store): array {
            // R73: within a run (handleJob) only the parcels not checked since $checkedBefore are due.
            $due = $checkedBefore === null ? '' : " AND COALESCE(l.updated_at, '') < ?";
            $stmt = $db->prepare("SELECT l.id, l.order_id, o.order_number, l.awb, l.status, l.carrier" . ($codes ? ', l.carrier_status_code, l.carrier_returning' : '') . " FROM shipping_labels l
                JOIN orders o ON o.id = l.order_id AND o.store_id = l.store_id{$join}
                WHERE l.store_id = ? AND l.carrier IN ('packeta', 'packeta_home') AND {$state} AND {$shipped} AND COALESCE(l.created_at, '') {$age} ?{$due}
                ORDER BY l.updated_at, l.id LIMIT {$count}");
            $stmt->execute([$store, ...self::OPEN_STATUSES, gmdate('Y-m-d H:i:s', time() - self::RECENT_DAYS * 86400),
                ...($checkedBefore === null ? [] : [gmdate('Y-m-d H:i:s', $checkedBefore)])]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };
        // R71 (review round 30, medium 7): the parcels of the last RECENT_DAYS first (three quarters of the batch), the older
        // open ones (a backlog of parcels never closed) in the rest, each part least recently checked first and filling what
        // the other leaves. Was: oldest check first over all, so behind 28 000 old open parcels a new one waited ~36 days.
        [$recent, $older] = [$select('>=', $limit, $dueAt), $select('<', $limit, $dueAt === null ? null : $dueAt - self::OLDER_RECHECK_SECONDS)];
        $recentTake = max(min(count($recent), $limit - intdiv($limit, 4)), $limit - count($older));
        $labels = array_slice($recent, 0, $recentTake);
        $labels = array_merge($labels, array_slice($older, 0, $limit - count($labels)));
        foreach ($labels as $label) {
            if ($run['deadline'] !== null && microtime(true) >= $run['deadline']) {
                Logger::info('packeta.tracking_budget_spent', ['store' => $store, 'polled' => $counts['polled']]);
                $run['stopped'] = true;
                break;
            }
            JobQueue::heartbeat();
            $counts['polled']++;
            $db->prepare('UPDATE shipping_labels SET updated_at = ' . Db::now() . ' WHERE id = ?')->execute([(int)$label['id']]);
            try {
                $tracking = $adapter->trackShipment((string)$label['awb']);
                $run['failures'] = 0;
            } catch (Throwable $e) {
                Logger::warning('packeta.tracking_failed', ['label_id' => (int)$label['id'], 'fault' => $e instanceof PacketaApiException ? $e->fault : get_class($e)]);
                // R69 (review round 28, low): a fault of this one parcel (an AWB that is no packet id, a packet Packeta
                // does not know) says nothing of Packeta: it neither counts towards the limit nor resets it. Was: five
                // such parcels in a row ended the run with a false "Packeta unavailable" incident.
                if (self::parcelFault($e)) {
                    // R70 (review round 29, low): reported for its order, once (UNKNOWN_CODE kept as its code). Was: only
                    // logged and asked about again every run; nobody learnt the parcel cannot be tracked.
                    $previous = $codes && $label['carrier_status_code'] !== null ? (int)$label['carrier_status_code'] : null;
                    if ($previous === self::UNKNOWN_CODE) continue;
                    if ($codes) $db->prepare('UPDATE shipping_labels SET carrier_status_code = ? WHERE id = ?')->execute([self::UNKNOWN_CODE, (int)$label['id']]);
                    $counts['flagged']++;
                    IncidentMonitor::report('shipping.packeta_parcel_unknown', 'shipping', 'warning', [
                        'order_id' => (int)$label['order_id'], 'order_number' => (string)$label['order_number'], 'awb' => (string)$label['awb'],
                        'fault' => $e instanceof PacketaApiException ? $e->fault : 'invalid_awb',
                    ]);
                    continue;
                }
                if (++$run['failures'] >= self::FAILURE_LIMIT) {
                    IncidentMonitor::report('shipping.packeta_tracking_unavailable', 'shipping', 'warning', ['count' => $run['failures']]);
                    $run['stopped'] = true;
                    break;
                }
                continue;
            }
            $code = (int)($tracking['status_code'] ?? 0);
            $returning = !empty($tracking['returning']);
            $previousCode = $codes && $label['carrier_status_code'] !== null ? (int)$label['carrier_status_code'] : null;
            $wasReturning = $codes && (int)$label['carrier_returning'] === 1;
            $status = PacketaShipping::trackingStatus($code);
            $handled = false;
            if ($status !== null && $status !== (string)$label['status']) {
                $event = $code . "\0" . (string)($tracking['events'][0]['timestamp'] ?? '');
                // R71 (review round 30, low 16): a parcel whose status cannot be applied now is still reported below and the
                // run goes on (the label keeps its status, so the next run applies it again). Was: the exception ended the
                // store's run after the new code was stored, so the next run saw no new code and the incident was lost.
                try {
                    $result = ShippingService::applyPolledTracking((string)$label['carrier'], (string)$label['awb'], $status, $event);
                    $handled = !empty($result['handled']);
                } catch (JobLeaseLost $e) {
                    throw $e;
                } catch (Throwable $e) {
                    Logger::exception('packeta.tracking_apply_failed', $e, ['label_id' => (int)$label['id']]);
                }
                if ($handled) {
                    $counts['updated']++;
                    AuditLog::log('shipping_label', (int)$label['id'], (string)$label['status'], $status . ' (Packeta ' . $code . ')', 'Packeta tracking');
                }
            }
            // Without the stored code (before migration 20261202090000) a flagged status is reported when the label changes.
            if (!$codes && !$handled) continue;
            // R69 (review round 28, low): a parcel turning back (isReturning) is reported when it starts to, whether or not
            // its code changed with it. Was: only together with a new code. A flagged code is reported when it is new.
            $flag = null;
            if (isset(self::FLAGGED[$code])) {
                if ($code !== $previousCode) $flag = self::FLAGGED[$code];
            } elseif ($returning && !$wasReturning) {
                $flag = 'returning';
            }
            if ($flag !== null && !($flag === 'returning' && $wasReturning)) {
                $counts['flagged']++;
                IncidentMonitor::report('shipping.packeta_parcel_' . $flag, 'shipping', 'warning', [
                    'order_id' => (int)$label['order_id'], 'order_number' => (string)$label['order_number'], 'awb' => (string)$label['awb'],
                    'status_code' => $code, 'status_text' => (string)($tracking['status_text'] ?? ''),
                ]);
            }
            // The code is stored once reported: what decides "new" is never recorded before its incident.
            if ($codes && ($code !== $previousCode || $returning !== $wasReturning)) {
                $db->prepare('UPDATE shipping_labels SET carrier_status_code = ?, carrier_returning = ? WHERE id = ?')->execute([$code, $returning ? 1 : 0, (int)$label['id']]);
            }
        }
        $counts['stopped'] = $run['stopped'];
        return $counts;
    }

    /** R69: the failure concerns the asked parcel only (its AWB is no packet id, or Packeta knows no such packet). */
    private static function parcelFault(Throwable $e): bool
    {
        return $e instanceof InvalidArgumentException || ($e instanceof PacketaApiException && $e->fault === 'PacketIdFault');
    }
}
