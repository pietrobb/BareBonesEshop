<?php
declare(strict_types=1);

/**
 * Packeta parcel tracking by polling (Packeta pushes nothing to the shop): the worker queues one packeta_tracking job at
 * most every INTERVAL_SECONDS while tracking is switched on in Admin → Shipping → Packeta (off by default, and only with
 * the API connected). The job asks packetStatus for the shipped Packeta parcels of every store that are not final yet and
 * records their status like a tracking webhook (ShippingService::applyPolledTracking()):
 *  - 7 delivered: the label is delivered, and the order once its last parcel is (OrderWorkflow "delivered");
 *  - 9 posted back, 10 returned, 11 cancelled, 17/18 rejected, 20 storage time expired: the label ends as "failed" and the
 *    admin is told (an incident on the dashboard and an audit row). The order is not moved: a return is received with
 *    the existing "returned" transition once the goods are back.
 */
final class PacketaTracking
{
    public const JOB = 'packeta_tracking';
    public const INTERVAL_SECONDS = 3 * 3600;
    /** Labels asked about per store and run (the least recently checked first). */
    public const BATCH = 100;
    /** Label statuses still worth asking about. */
    private const OPEN_STATUSES = ['created', 'in_transit', 'out_for_delivery', 'ready_for_pickup'];
    /** Packeta codes the admin must act on: code => what happened. */
    public const FLAGGED = [9 => 'returning', 10 => 'returned', 11 => 'cancelled', 17 => 'rejected', 18 => 'rejected', 20 => 'expired'];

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

    /** Worker job: poll every store's open Packeta parcels. @return array{polled: int, updated: int, flagged: int} */
    public static function handleJob(array $payload = [], array $job = []): array
    {
        $totals = ['polled' => 0, 'updated' => 0, 'flagged' => 0];
        if (!PacketaSettings::trackingEnabled()) return $totals;
        $previous = StoreContext::current();
        try {
            foreach (array_keys(Bootstrap::stores()['stores'] ?? []) as $storeCode) {
                try {
                    Bootstrap::initStoreContext('/', '', (string)$storeCode);
                    if (!StoreContext::current()->allows('shipping')) continue;
                    foreach (self::pollStore() as $key => $count) $totals[$key] += $count;
                } catch (Throwable $e) {
                    Logger::exception('packeta.tracking_store_failed', $e, ['store' => (string)$storeCode]);
                }
            }
        } finally {
            StoreContext::activate($previous);
        }
        return $totals;
    }

    /**
     * Poll the current store's shipped Packeta parcels that are not final (label created … ready for pick-up), the least
     * recently checked first. Each checked label is touched (updated_at), so a long list is worked through over the runs.
     * @return array{polled: int, updated: int, flagged: int}
     */
    public static function pollStore(?ShippingAdapter $adapter = null, int $limit = self::BATCH): array
    {
        $counts = ['polled' => 0, 'updated' => 0, 'flagged' => 0];
        $adapter ??= Adapters::provider('shipping', 'packeta');
        if (!$adapter instanceof ShippingAdapter) return $counts;
        $db = Db::get();
        $store = StoreContext::current()->id();
        $open = implode(',', array_fill(0, count(self::OPEN_STATUSES), '?'));
        // A parcel is on its way once its shipment is shipped, or (a label of the whole order) once the order is.
        $shipped = Db::hasColumn('shipping_labels', 'shipment_id')
            ? "(s.status = 'shipped' OR (l.shipment_id IS NULL AND o.status = 'shipped'))" : "o.status = 'shipped'";
        $join = Db::hasColumn('shipping_labels', 'shipment_id') ? ' LEFT JOIN shipments s ON s.id = l.shipment_id AND s.store_id = l.store_id' : '';
        // Pick-up point and home-delivery packets alike: both are tracked by packetStatus.
        $stmt = $db->prepare("SELECT l.id, l.order_id, l.awb, l.status, l.carrier FROM shipping_labels l
            JOIN orders o ON o.id = l.order_id AND o.store_id = l.store_id{$join}
            WHERE l.store_id = ? AND l.carrier IN ('packeta', 'packeta_home') AND l.status IN ({$open}) AND {$shipped}
            ORDER BY l.updated_at, l.id LIMIT " . max(1, min(1000, $limit)));
        $stmt->execute([$store, ...self::OPEN_STATUSES]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $label) {
            $counts['polled']++;
            $db->prepare('UPDATE shipping_labels SET updated_at = ' . Db::now() . ' WHERE id = ?')->execute([(int)$label['id']]);
            try {
                $tracking = $adapter->trackShipment((string)$label['awb']);
            } catch (Throwable $e) {
                Logger::warning('packeta.tracking_failed', ['label_id' => (int)$label['id'], 'fault' => $e instanceof PacketaApiException ? $e->fault : get_class($e)]);
                continue;
            }
            $code = (int)($tracking['status_code'] ?? 0);
            $status = PacketaShipping::trackingStatus($code);
            if ($status === null || $status === (string)$label['status']) continue;
            $event = $code . "\0" . (string)($tracking['events'][0]['timestamp'] ?? '');
            $result = ShippingService::applyPolledTracking((string)$label['carrier'], (string)$label['awb'], $status, $event);
            if (empty($result['handled'])) continue;
            $counts['updated']++;
            AuditLog::log('shipping_label', (int)$label['id'], (string)$label['status'], $status . ' (Packeta ' . $code . ')', 'Packeta tracking');
            if (isset(self::FLAGGED[$code])) {
                $counts['flagged']++;
                IncidentMonitor::report('shipping.packeta_parcel_' . self::FLAGGED[$code], 'shipping', 'warning', [
                    'order_id' => (int)$label['order_id'], 'awb' => (string)$label['awb'], 'status_code' => $code,
                    'status_text' => (string)($tracking['status_text'] ?? ''),
                ]);
            }
        }
        return $counts;
    }
}
