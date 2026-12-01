<?php
declare(strict_types=1);

/**
 * Packeta (Zásilkovna) Packet API client: REST/XML over HTTPS POST to ENDPOINT, no external library.
 * https://docs.packeta.com/docs/api-reference/api-methods (read 2026-11-30).
 *
 * The request body is the method name as root element with its arguments as children, the API password first:
 *   <createPacket><apiPassword>…</apiPassword><packetAttributes>…</packetAttributes></createPacket>
 * The answer is <response><status>ok</status><result>…</result></response>, or status "fault" with <fault> (its name),
 * <string> (its text) and, for PacketAttributesFault, <detail><attributes><fault><name/><fault/></fault></attributes></detail>.
 *
 * Every value is escaped by DOM (text nodes) and stripped of characters XML cannot carry; answers are parsed without
 * network access or entity expansion and a DOCTYPE is refused (no XXE). The API password travels only in the request
 * body: it is never logged and never part of an exception (PacketaApiException carries the answer's fault text only).
 * There is no Packeta sandbox: tests inject a transport (setFixtureTransport()).
 *
 * Details the docs do not state exactly were checked against the live API on 2026-11-30 (docs/PACKETA.md, "Checked
 * with live credentials"): REQUEST_CONTENT_TYPE, packetIdsArgument(), parsePacketDetail(), cancelPacket() and the
 * widget validate request/answer (widgetValidateRequest(), parseWidgetValidate()).
 */
final class PacketaApi
{
    public const ENDPOINT = 'https://www.zasilkovna.cz/api/rest';
    /** Not named by the docs; accepted by the live endpoint (2026-11-30). */
    public const REQUEST_CONTENT_TYPE = 'text/xml; charset=utf-8';
    /** Widget point validation (docs: pudo-delivery/widget, "server-side validation"); JSON shape checked live 2026-11-30. */
    public const WIDGET_VALIDATE_HOST = 'https://widget.packeta.com';
    public const WIDGET_VALIDATE_PATH = '/v6/pps/api/widget/v1/validate';
    /** Label formats of packetLabelPdf / packetsLabelsPdf (docs: api-methods). */
    public const LABEL_FORMATS = ['A6 on A6', 'A7 on A7', 'A6 on A4', 'A7 on A4', '105x35mm on A4', 'A8 on A8'];
    /** Largest answer read (a page of labels as base64). */
    private const MAX_RESPONSE_BYTES = 16 * 1048576;

    /** @var null|callable(string $url, string $body, list<string> $headers, int $timeout): array<string, mixed> a test transport: {status, body} */
    private static $fixtureTransport = null;

    public function __construct(private readonly string $apiPassword, private readonly int $timeout = 20)
    {
        if (!preg_match('/^[A-Za-z0-9]{8,64}$/', $apiPassword)) throw new PacketaApiException('Configuration', 'Packeta API password is not set or has an invalid format');
    }

    /** Test hook: answer every Packet API (and widget validate) request with $transport instead of the network. */
    public static function setFixtureTransport(?callable $transport): void
    {
        self::$fixtureTransport = $transport;
    }

    /**
     * Create a packet. Returns its id (10 digits, kept as a string), barcode ("Z" + id) and barcodeText.
     * @param array<string, mixed> $attributes PacketAttributes in documented order (PacketaShipping::packetAttributes())
     * @return array{id: string, barcode: string, barcodeText: string}
     */
    public function createPacket(array $attributes): array
    {
        return self::parsePacketDetail($this->call('createPacket', ['packetAttributes' => $attributes]));
    }

    /** Dry run of createPacket: nothing is created; a PacketaApiException lists the refused attributes. */
    public function packetAttributesValid(array $attributes): void
    {
        $this->call('packetAttributesValid', ['packetAttributes' => $attributes]);
    }

    /** The label of one packet as PDF bytes (the API answers base64). */
    public function packetLabelPdf(string $packetId, string $format, int $offset = 0): string
    {
        return self::pdf($this->call('packetLabelPdf', ['packetId' => self::packetId($packetId), 'format' => self::format($format), 'offset' => max(0, $offset)]));
    }

    /** Labels of several packets in one PDF (bulk printing). @param list<string> $packetIds */
    public function packetsLabelsPdf(array $packetIds, string $format, int $offset = 0): string
    {
        if ($packetIds === []) throw new InvalidArgumentException('No Packeta packets to print');
        return self::pdf($this->call('packetsLabelsPdf', ['packetIds' => self::packetIdsArgument(array_map([self::class, 'packetId'], $packetIds)),
            'format' => self::format($format), 'offset' => max(0, $offset)]));
    }

    /**
     * The number of a home-delivery packet in its carrier's system (needed for the carrier label). Answered as a bare
     * <result>number</result> (checked live 2026-11-30: SK Packeta Home, CZ, AT Post, HU).
     */
    public function packetCourierNumber(string $packetId): string
    {
        $number = $this->call('packetCourierNumber', ['packetId' => self::packetId($packetId)]);
        if (!is_string($number) || !preg_match('/^[A-Za-z0-9\-]{1,64}$/', trim($number))) {
            throw new PacketaApiException('InvalidResponse', 'Packeta packetCourierNumber answer has no courier number');
        }
        return trim($number);
    }

    /**
     * R68 (review round 27, low): the documented method for a home-delivery packet's number in its carrier's system,
     * packetCourierNumberV2 (docs: api-methods; the docs list only V2), which also names the carrier's own tracking number.
     * Its answer is not checked live yet: <result> with courierNumber (and courierTrackingNumber) children, or a bare
     * number like packetCourierNumber. Packeta's fault for the call (an account or carrier that does not know V2) falls
     * back to packetCourierNumber, which was checked live on 2026-11-30; a transport or password failure does not.
     * @return array{courier_number: string, tracking_number: string}
     */
    public function courierNumber(string $packetId): array
    {
        try {
            $result = $this->call('packetCourierNumberV2', ['packetId' => self::packetId($packetId)]);
            $number = is_array($result) ? ($result['courierNumber'] ?? $result['number'] ?? null) : $result;
            $tracking = is_array($result) ? ($result['courierTrackingNumber'] ?? $result['carrierTrackingNumber'] ?? $result['trackingNumber'] ?? '') : '';
            if (!is_string($number) || !preg_match('/^[A-Za-z0-9\-]{1,64}$/', trim($number))) {
                throw new PacketaApiException('InvalidResponse', 'Packeta packetCourierNumberV2 answer has no courier number');
            }
            $tracking = is_string($tracking) && preg_match('/^[A-Za-z0-9\-]{1,64}$/', trim($tracking)) ? trim($tracking) : '';
            return ['courier_number' => trim($number), 'tracking_number' => $tracking];
        } catch (PacketaApiException $e) {
            if (in_array($e->fault, ['Transport', 'Configuration', 'IncorrectApiPasswordFault', 'PacketIdFault'], true)) throw $e;
            Logger::info('packeta.courier_number_v2_fallback', ['fault' => $e->fault]);
        }
        return ['courier_number' => $this->packetCourierNumber($packetId), 'tracking_number' => ''];
    }

    /** The carrier's own label of a home-delivery packet as PDF bytes (A6 only, docs: label-printing/carrier-label). */
    public function packetCourierLabelPdf(string $packetId, string $courierNumber): string
    {
        return self::pdf($this->call('packetCourierLabelPdf', ['packetId' => self::packetId($packetId), 'courierNumber' => $courierNumber]));
    }

    /**
     * Current status of a packet: dateTime, statusCode, codeText, statusText, branchId, destinationBranchId,
     * externalTrackingCode, isReturning, storedUntil, carrierId, carrierName (strings as answered).
     * @return array<string, mixed>
     */
    public function packetStatus(string $packetId): array
    {
        $result = $this->call('packetStatus', ['packetId' => self::packetId($packetId)]);
        if (!is_array($result) || !isset($result['statusCode']) || !is_numeric($result['statusCode'])) {
            throw new PacketaApiException('InvalidResponse', 'Packeta packetStatus answer has no statusCode');
        }
        return $result;
    }

    /** Cancel a packet that was not handed in yet (CancelNotAllowedFault afterwards). <packetId> checked live 2026-11-30. */
    public function cancelPacket(string $packetId): void
    {
        $this->call('cancelPacket', ['packetId' => self::packetId($packetId)]);
    }

    /**
     * Server-side check of a point chosen in the Packeta widget (the selection itself can be forged).
     * @param array<string, mixed> $options the widget options the checkout used (country, vendors, weight …)
     * @return array{valid: bool, errors: list<string>, point: array<string, mixed>}
     */
    public static function validateWidgetPoint(string $apiKey, array $options, string $pointId, int $timeout = 10): array
    {
        $request = self::widgetValidateRequest($apiKey, $options, $pointId);
        $answer = self::$fixtureTransport !== null
            ? self::fixtureJson(self::WIDGET_VALIDATE_HOST . self::WIDGET_VALIDATE_PATH, $request, $timeout)
            : JsonHttpClient::request(self::WIDGET_VALIDATE_HOST, self::WIDGET_VALIDATE_PATH, 'POST', $request, [], $timeout);
        return self::parseWidgetValidate($answer, $pointId);
    }

    /**
     * The docs name the fields (apiKey, the widget's options and vendors, point {id}) but show no example body; this one
     * is accepted live (2026-11-30).
     * @return array<string, mixed>
     */
    public static function widgetValidateRequest(string $apiKey, array $options, string $pointId): array
    {
        return ['apiKey' => $apiKey, 'options' => $options, 'point' => ['id' => $pointId]];
    }

    /**
     * Live answer (2026-11-30): {isValid: bool, point: {name, address: {street, city, zip, country}, country, group?},
     * errors: [{code, description}]} — e.g. NotFound, InvalidVendor; the point has no id. Anything else is
     * not valid (the checkout then refuses the point rather than taking an unchecked one). A point the answer reports
     * with an error (vacation, full, closing, technical) is not valid either.
     * @return array{valid: bool, errors: list<string>, point: array<string, mixed>}
     */
    public static function parseWidgetValidate(array $answer, string $pointId): array
    {
        $errors = [];
        foreach ((array)($answer['errors'] ?? []) as $error) {
            $errors[] = is_array($error) ? (string)($error['code'] ?? $error['name'] ?? $error['type'] ?? json_encode($error)) : (string)$error;
        }
        $point = is_array($answer['point'] ?? null) ? $answer['point'] : [];
        $pointError = $point['error'] ?? null;
        if ($pointError !== null && $pointError !== '' && $pointError !== false) $errors[] = 'point:' . (is_scalar($pointError) ? (string)$pointError : 'error');
        if (isset($point['id']) && (string)$point['id'] !== $pointId) $errors[] = 'point:id_mismatch';
        $valid = ($answer['isValid'] ?? null) === true && $errors === [];
        return ['valid' => $valid, 'errors' => $errors, 'point' => $point];
    }

    /**
     * The request body of $method: root element = method name, apiPassword first, then the arguments in order.
     * Nested arrays become child elements; a list repeats its parent's element name; null values are left out.
     */
    public static function buildRequest(string $method, string $apiPassword, array $arguments): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $root = $doc->appendChild($doc->createElement(self::elementName($method)));
        self::appendChildren($doc, $root, ['apiPassword' => $apiPassword] + $arguments);
        $xml = $doc->saveXML();
        if ($xml === false) throw new PacketaApiException('Request', 'Packeta request could not be built');
        return $xml;
    }

    /**
     * The <result> of an "ok" answer as an array (or its text), or a PacketaApiException with the fault's readable text.
     * @return array<string, mixed>|string|null
     */
    public static function parseResponse(string $xml): array|string|null
    {
        $doc = self::loadXml($xml);
        $root = $doc->documentElement;
        if ($root === null || $root->nodeName !== 'response') throw new PacketaApiException('InvalidResponse', 'Packeta answered without a <response> element');
        $children = self::childElements($root);
        $status = strtolower(trim((string)($children['status'][0]->textContent ?? '')));
        if ($status === 'ok') {
            $result = $children['result'][0] ?? null;
            return $result === null ? null : self::toValue($result);
        }
        if ($status !== 'fault') throw new PacketaApiException('InvalidResponse', 'Packeta answered with an unknown status');
        $fault = trim((string)($children['fault'][0]->textContent ?? ''));
        $text = trim((string)($children['string'][0]->textContent ?? ''));
        $attributeFaults = [];
        $detail = $children['detail'][0] ?? null;
        if ($detail !== null) {
            foreach ($detail->getElementsByTagName('attributes') as $attributes) {
                foreach (self::childElements($attributes)['fault'] ?? [] as $attributeFault) {
                    $parts = self::childElements($attributeFault);
                    $attributeFaults[] = ['name' => mb_substr(trim((string)($parts['name'][0]->textContent ?? '')), 0, 100),
                        'message' => mb_substr(trim((string)($parts['fault'][0]->textContent ?? '')), 0, 300)];
                }
            }
        }
        $fault = preg_replace('/[^A-Za-z0-9_]/', '', $fault) ?: 'Fault';
        throw new PacketaApiException($fault, PacketaApiException::readable($fault, mb_substr($text, 0, 500), $attributeFaults), $attributeFaults);
    }

    /** A packet id as the API takes it (digits; a stored barcode "Z1234567890" works too). */
    public static function packetId(string $packetIdOrBarcode): string
    {
        $id = preg_replace('/\s+/', '', $packetIdOrBarcode) ?? '';
        if (!preg_match('/^Z?(\d{1,12})$/i', $id, $match)) throw new InvalidArgumentException('Not a Packeta packet id');
        return $match[1];
    }

    // ─── Private helpers ───────────────────────────────────────────────────────

    /** @return array<string, mixed>|string|null */
    private function call(string $method, array $arguments): array|string|null
    {
        $body = self::buildRequest($method, $this->apiPassword, $arguments);
        $headers = ['Content-Type: ' . self::REQUEST_CONTENT_TYPE, 'Accept: text/xml, application/xml', 'User-Agent: BareBonesEshop-Packeta/1'];
        try {
            $answer = self::$fixtureTransport !== null
                ? (self::$fixtureTransport)(self::ENDPOINT, $body, $headers, $this->timeout)
                : self::curl(self::ENDPOINT, $body, $headers, $this->timeout);
        } catch (PacketaApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            // A transport message names the host and the failure, never the body; the password is redacted all the same.
            throw new PacketaApiException('Transport', 'Packeta API could not be reached: ' . str_replace($this->apiPassword, '***', $e->getMessage()));
        }
        $status = (int)($answer['status'] ?? 0);
        $raw = (string)($answer['body'] ?? '');
        if ($raw !== '' && str_contains(ltrim($raw), '<response')) return self::parseResponse($raw);
        throw new PacketaApiException('InvalidResponse', "Packeta API answered HTTP {$status} without a Packet API response");
    }

    /** @return array{status: int, body: string} */
    private static function curl(string $url, string $body, array $headers, int $timeout): array
    {
        if (!function_exists('curl_init')) throw new PacketaApiException('Transport', 'cURL extension is required for the Packeta API');
        $responseBody = '';
        $tooLarge = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => max(1, min(60, $timeout)),
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody, &$tooLarge): int {
                if (strlen($responseBody) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $responseBody .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $error = $ok === false ? curl_error($ch) : '';
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($tooLarge) throw new PacketaApiException('Transport', 'Packeta API answer exceeds 16 MiB');
        if ($ok === false) throw new PacketaApiException('Transport', 'Packeta API could not be reached: ' . ($error !== '' ? $error : 'transport error'));
        return ['status' => $status, 'body' => $responseBody];
    }

    /** The widget validate call through the test transport (JSON in, JSON out). */
    private static function fixtureJson(string $url, array $request, int $timeout): array
    {
        if (self::$fixtureTransport === null) throw new LogicException('No Packeta test transport');
        $answer = (self::$fixtureTransport)($url, (string)json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ['Content-Type: application/json'], $timeout);
        $status = (int)($answer['status'] ?? 0);
        $decoded = json_decode((string)($answer['body'] ?? ''), true);
        if ($status < 200 || $status >= 300 || !is_array($decoded)) throw new RuntimeException("Integration returned HTTP {$status}");
        return $decoded;
    }

    /**
     * The createPacket result: <result> holds id, barcode ("Z" + id) and barcodeText (live 2026-11-30); a
     * packetIdDetail wrapper is accepted too, and the barcode is "Z" + id when the answer has none.
     * @return array{id: string, barcode: string, barcodeText: string}
     */
    private static function parsePacketDetail(array|string|null $result): array
    {
        $detail = is_array($result) ? (is_array($result['packetIdDetail'] ?? null) ? $result['packetIdDetail'] : $result) : [];
        $id = trim((string)($detail['id'] ?? ''));
        if (!preg_match('/^\d{1,12}$/', $id)) throw new PacketaApiException('InvalidResponse', 'Packeta createPacket answer has no packet id');
        $barcode = trim((string)($detail['barcode'] ?? '')) ?: 'Z' . $id;
        return ['id' => $id, 'barcode' => $barcode, 'barcodeText' => trim((string)($detail['barcodeText'] ?? '')) ?: $barcode];
    }

    /** packetsLabelsPdf takes its packet ids as repeated <id> children of <packetIds> (live 2026-11-30). */
    private static function packetIdsArgument(array $ids): array
    {
        return ['id' => array_values($ids)];
    }

    private static function pdf(array|string|null $result): string
    {
        $pdf = is_string($result) ? base64_decode(preg_replace('/\s+/', '', $result) ?? '', true) : false;
        if (!is_string($pdf) || !str_starts_with($pdf, '%PDF')) throw new PacketaApiException('InvalidResponse', 'Packeta label answer is not a PDF');
        return $pdf;
    }

    private static function format(string $format): string
    {
        if (!in_array($format, self::LABEL_FORMATS, true)) throw new InvalidArgumentException('Unknown Packeta label format');
        return $format;
    }

    private static function elementName(string $name): string
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9]{0,63}$/', $name)) throw new InvalidArgumentException('Invalid Packeta XML element name');
        return $name;
    }

    private static function appendChildren(DOMDocument $doc, DOMNode $parent, array $values): void
    {
        foreach ($values as $name => $value) {
            if ($value === null) continue;
            $name = self::elementName((string)$name);
            if (is_array($value) && array_is_list($value)) {
                foreach ($value as $item) self::appendValue($doc, $parent, $name, $item);
                continue;
            }
            self::appendValue($doc, $parent, $name, $value);
        }
    }

    private static function appendValue(DOMDocument $doc, DOMNode $parent, string $name, mixed $value): void
    {
        $element = $parent->appendChild($doc->createElement($name));
        if (is_array($value)) {
            self::appendChildren($doc, $element, $value);
            return;
        }
        $text = is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string)$value : '');
        $element->appendChild($doc->createTextNode(self::xmlText($text)));
    }

    /** Valid UTF-8 without the characters XML 1.0 cannot carry (control characters other than tab and newlines). */
    private static function xmlText(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        return (string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
    }

    private static function loadXml(string $xml): DOMDocument
    {
        // No DOCTYPE at all (entity declarations, external subsets); LIBXML_NONET forbids any network fetch and entities
        // are never substituted (no LIBXML_NOENT).
        if (trim($xml) === '' || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) throw new PacketaApiException('InvalidResponse', 'Packeta answered with invalid XML');
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new DOMDocument();
            $loaded = $doc->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || $doc->doctype !== null) throw new PacketaApiException('InvalidResponse', 'Packeta answered with invalid XML');
        return $doc;
    }

    /** @return array<string, list<DOMElement>> direct child elements by name */
    private static function childElements(DOMNode $node): array
    {
        $children = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) $children[$child->nodeName][] = $child;
        }
        return $children;
    }

    /** @return array<string, mixed>|string */
    private static function toValue(DOMElement $element): array|string
    {
        $children = self::childElements($element);
        if ($children === []) return trim($element->textContent);
        $value = [];
        foreach ($children as $name => $elements) {
            $items = array_map([self::class, 'toValue'], $elements);
            $value[$name] = count($items) === 1 ? $items[0] : $items;
        }
        return $value;
    }
}
