<?php
// auto_prepend: local Packeta double (no network). State in $A/pkmock/<port>.json
(function () {
    $root = getcwd();
    if (!is_file($root . '/src/PacketaApi.php')) { $root = dirname(__DIR__) . '/app-' . (getenv('INST') ?: 'sk'); }
    if (!is_file($root . '/src/PacketaApi.php')) return;
    require_once $root . '/src/PacketaApi.php';
    require_once $root . '/src/JsonHttpClient.php';
    $stateFile = dirname(__DIR__) . '/pkmock/' . basename($root) . '.json';
    @mkdir(dirname($stateFile), 0777, true);
    $logf = dirname(__DIR__) . '/pkmock/' . basename($root) . '.log';
    $load = fn() => is_file($stateFile) ? (json_decode((string)file_get_contents($stateFile), true) ?: []) : [];
    $save = fn($s) => file_put_contents($stateFile, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    $ok = fn(string $inner) => ['status' => 200, 'body' => '<?xml version="1.0" encoding="utf-8"?><response><status>ok</status>' . $inner . '</response>'];
    $pdf = base64_encode("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    PacketaApi::setFixtureTransport(function (string $url, string $body, array $headers, int $timeout) use ($load, $save, $ok, $pdf, $logf) {
        file_put_contents($logf, date('c') . ' ' . $url . ' ' . preg_replace('/<apiPassword>[^<]*/', '<apiPassword>***', $body) . "\n", FILE_APPEND);
        if (str_contains($url, '/widget/v1/validate')) {
            $req = json_decode($body, true); $id = (string)($req['point']['id'] ?? '');
            $country = strtoupper((string)($req['options']['country'] ?? 'sk'));
            $pts = ['4001' => ['Z-BOX Bratislava Obchodná', 'Obchodná 1', 'Bratislava', '81106', 'sk', 'zbox'],
                '4002' => ['Packeta Košice Hlavná', 'Hlavná 10', 'Košice', '04001', 'sk', ''],
                '5001' => ['Packeta Budapest Váci utca', 'Váci utca 5', 'Budapest', '1052', 'hu', ''],
                '6001' => ['Packeta Wien Mariahilfer', 'Mariahilfer Straße 1', 'Wien', '1060', 'at', ''],
                '7001' => ['Packeta Berlin Mitte', 'Friedrichstraße 10', 'Berlin', '10117', 'de', ''],
                '8001' => ['Zásilkovna Praha Václavské', 'Václavské nám. 1', 'Praha', '11000', 'cz', '']];
            if (!isset($pts[$id])) return ['status' => 200, 'body' => json_encode(['isValid' => false, 'errors' => [['code' => 'NotFound', 'description' => 'not found']]])];
            [$n, $st, $c, $z, $co, $g] = $pts[$id];
            return ['status' => 200, 'body' => json_encode(['isValid' => true, 'errors' => [], 'point' => ['name' => $n, 'address' => ['street' => $st, 'city' => $c, 'zip' => $z, 'country' => $co], 'country' => $co] + ($g ? ['group' => $g, 'type' => $g] : [])])];
        }
        $doc = new DOMDocument(); $doc->loadXML($body); $m = $doc->documentElement->nodeName;
        $pid = $doc->getElementsByTagName('packetId')->item(0)?->textContent;
        $s = $load();
        $env = getenv('PKMOCK_FAULT');
        if (is_file(dirname($logf) . '/fault') ) { $f = trim((string)file_get_contents(dirname($logf) . '/fault'));
            if ($f !== '' && str_starts_with($f, $m . ':')) { [$_, $fault, $text] = explode(':', $f, 3) + [2 => 'x'];
                return ['status' => 200, 'body' => '<response><status>fault</status><fault>' . $fault . '</fault><string>' . htmlspecialchars($text) . '</string>' . ($fault === 'PacketAttributesFault' ? '<detail><attributes><fault><name>street</name><fault>Street is too long</fault></fault></attributes></detail>' : '') . '</response>']; } }
        switch ($m) {
            case 'createPacket':
                $s['next'] = ($s['next'] ?? 1234500000) + 1; $id = (string)$s['next'];
                $s['packets'][$id] = ['status' => 1, 'attrs' => simplexml_import_dom($doc)->packetAttributes];
                $save($s);
                return $ok("<result><id>$id</id><barcode>Z$id</barcode><barcodeText>Z $id</barcodeText></result>");
            case 'packetAttributesValid': return $ok('');
            case 'packetLabelPdf': case 'packetsLabelsPdf': case 'packetCourierLabelPdf': return $ok("<result>$pdf</result>");
            case 'packetCourierNumberV2': return $ok('<result><courierNumber>CN' . $pid . '</courierNumber><courierTrackingNumber>TRK' . $pid . '</courierTrackingNumber></result>');
            case 'packetCourierNumber': return $ok('<result>CN' . $pid . '</result>');
            case 'cancelPacket': $s['packets'][$pid]['status'] = 'cancelled'; $save($s); return $ok('');
            case 'packetStatus':
                $code = (int)($s['status'][$pid] ?? 1);
                $texts = [1 => 'received data', 2 => 'arrived', 3 => 'prepared for departure', 4 => 'departed', 5 => 'ready for pickup', 6 => 'handed to carrier', 7 => 'delivered', 9 => 'posted back', 10 => 'returned', 11 => 'cancelled', 12 => 'collected', 14 => 'customs', 15 => 'reverse packet arrived', 16 => 'delivery attempt', 17 => 'rejected by recipient', 999 => 'unknown'];
                $ret = in_array($code, [9, 10, 17], true) ? 'true' : 'false';
                return $ok("<result><dateTime>2026-12-02T10:00:00</dateTime><statusCode>$code</statusCode><codeText>" . ($texts[$code] ?? 'x') . "</codeText><statusText>" . ($texts[$code] ?? 'x') . "</statusText><branchId>4002</branchId><destinationBranchId>4002</destinationBranchId><externalTrackingCode></externalTrackingCode><isReturning>$ret</isReturning><storedUntil></storedUntil><carrierId></carrierId><carrierName></carrierName></result>");
        }
        return ['status' => 200, 'body' => '<response><status>fault</status><fault>UnknownMethod</fault><string>mock: ' . $m . '</string></response>'];
    });
    JsonHttpClient::setFixtureTransport(function (string $method, string $url, string $body, array $headers) use ($logf) {
        file_put_contents($logf, date('c') . ' JSON ' . $method . ' ' . preg_replace('#/v5/[^/]+/#', '/v5/KEY/', $url) . "\n", FILE_APPEND);
        if (preg_match('#pickup-point\.api\.packeta\.com/v5/[^/]+/branch/json\?country=([a-z]{2})#', $url, $mm)) {
            $c = $mm[1]; $all = [
                ['4001', 'Z-BOX Bratislava Obchodná', 'Obchodná 1', 'Bratislava', '81106', 'sk'], ['4002', 'Packeta Košice Hlavná', 'Hlavná 10', 'Košice', '04001', 'sk'],
                ['5001', 'Packeta Budapest Váci utca', 'Váci utca 5', 'Budapest', '1052', 'hu'], ['6001', 'Packeta Wien Mariahilfer', 'Mariahilfer Straße 1', 'Wien', '1060', 'at'],
                ['7001', 'Packeta Berlin Mitte', 'Friedrichstraße 10', 'Berlin', '10117', 'de'], ['8001', 'Zásilkovna Praha Václavské', 'Václavské nám. 1', 'Praha', '11000', 'cz'],
                ['9001', 'Paczkomat Warszawa', 'Marszałkowska 1', 'Warszawa', '00-001', 'pl']];
            $out = [];
            foreach ($all as [$id, $n, $st, $ci, $z, $co]) if ($co === $c) $out[] = ['id' => $id, 'name' => $n, 'street' => $st, 'city' => $ci, 'zip' => $z, 'country' => $co, 'status' => ['statusId' => '1'], 'displayFrontend' => '1'];
            return ['status' => 200, 'body' => json_encode($out)];
        }
        if (str_contains($url, '/carrier/json')) {
            $c = fn($id, $n, $co, $sep) => ['id' => $id, 'name' => $n, 'country' => $co, 'available' => 'true', 'pickupPoints' => 'false', 'maxWeight' => '30', 'disallowsCod' => 'false', 'separateHouseNumber' => $sep, 'apiAllowed' => 'true', 'customsDeclarations' => 'false', 'requiresSize' => 'false', 'requiresEmail' => 'false', 'requiresPhone' => 'true'];
            return ['status' => 200, 'body' => json_encode([$c('131', 'SK Packeta Home', 'sk', 'false'), $c('106', 'CZ Zásilkovna domů HD', 'cz', 'false'), $c('80', 'AT Austrian Post', 'at', 'true'), $c('4159', 'HU Packeta Home', 'hu', 'true'), $c('3060', 'PL Packeta Home', 'pl', 'true'), $c('111', 'DE Hermes Home', 'de', 'true'), $c('762', 'RO Cargus', 'ro', 'false')])];
        }
        return ['status' => 503, 'body' => '{"error":"mock: no network"}'];
    });
})();
