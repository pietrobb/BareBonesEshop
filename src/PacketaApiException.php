<?php
declare(strict_types=1);

/**
 * A Packeta Packet API call that did not succeed: a fault the API answered (PacketAttributesFault, IncorrectApiPasswordFault,
 * CancelNotAllowedFault …), an answer that is not the documented XML, or a transport failure. The message is meant for
 * the admin: the fault text and every attribute Packeta refused ("phone: invalid format"). It never carries the API
 * password (PacketaApi never puts the request body into an exception).
 */
final class PacketaApiException extends RuntimeException
{
    /**
     * @param string $fault Packeta fault name (e.g. PacketAttributesFault), or Transport / InvalidResponse
     * @param list<array{name: string, message: string}> $attributeFaults per-attribute faults of a PacketAttributesFault
     */
    public function __construct(
        public readonly string $fault,
        string $message,
        public readonly array $attributeFaults = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** One readable line: "Failed to validate attributes (PacketAttributesFault): phone: invalid; addressId: unknown". */
    public static function readable(string $fault, string $text, array $attributeFaults): string
    {
        $text = trim($text) !== '' ? trim($text) : $fault;
        $line = $text . ($fault !== '' && !str_contains($text, $fault) ? " ({$fault})" : '');
        $details = array_map(static fn(array $f): string => trim($f['name'] . ': ' . $f['message'], ': '), $attributeFaults);
        $details = array_values(array_filter($details, static fn(string $d): bool => $d !== ''));
        return mb_substr($line . ($details !== [] ? ': ' . implode('; ', $details) : ''), 0, 1000);
    }
}
