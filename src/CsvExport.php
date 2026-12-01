<?php
/**
 * Streams an unbuffered result set (Db::executeUnbuffered) into a CSV handle.
 *
 * A streamed export can fail half-way (MySQL net_write_timeout on a slow download, a lost
 * connection). A marker row would be read as data by CSV parsers, so a failure after the header
 * row is made visible instead by: a log entry `export.truncated` and an `export.truncated`
 * incident (with the number of rows written), then CsvExportTruncated. The HTTP handler answers
 * 500 when nothing was sent yet; once the response has started its status cannot change, so the
 * incident (admin operations page / alert mail) is the signal that the downloaded file is incomplete.
 */
final class CsvExport
{
    /**
     * R66 (review round 26, medium 10): ";" like the import templates (ImportTemplates::DELIMITER), so Excel in SK/CZ/DE
     * (list separator ";") opens the admin exports in columns; was "," and every row landed in one cell. The import reads
     * both delimiters, so an edited export still imports back.
     */
    public const DELIMITER = ImportTemplates::DELIMITER;

    /**
     * R68 (review round 27, low): an amount as Excel reads it where ";" separates the columns (DELIMITER; SK/CZ/DE/PL/HU):
     * with a decimal comma. Was "19.90", which those Excels read as text or a date. Import::parsePriceToCents() reads both.
     */
    public static function money(int $cents): string
    {
        return str_replace('.', ',', Import::formatCents($cents));
    }

    /**
     * R68 (review round 27, low): Security::csvCell() (a formula opens as text), and a number Excel would mangle kept as
     * text the same way: with a leading zero (ZIP 01001, an EAN 0…) or a phone number with "+" (+421…), which Excel turned
     * into 1001 and 4,21E+11. The apostrophe of the formula escape marks it (Excel shows it in the cell) and the shop's
     * own import removes it again (Import::csvCellDecode()).
     */
    public static function cell(mixed $value): string
    {
        $text = is_scalar($value) ? (string)$value : '';
        return preg_match('/^(?:0\d+|\+\d[\d ]*)$/D', $text) === 1 ? "'" . $text : Security::csvCell($text);
    }

    /**
     * @param resource $out
     * @param list<string> $header
     * @param callable(array<string,mixed>): list<mixed> $mapRow database row to CSV cells (already escaped)
     * @return int rows written
     * @throws CsvExportTruncated when the result set fails after the header row was written
     */
    public static function stream($out, PDOStatement $stmt, array $header, callable $mapRow, string $export): int
    {
        fputcsv($out, $header, self::DELIMITER, '"', '');
        $count = 0;
        try {
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                fputcsv($out, $mapRow($row), self::DELIMITER, '"', '');
                $count++;
            }
        } catch (PDOException $e) {
            try { $stmt->closeCursor(); } catch (Throwable) {}
            Logger::safeWrite('error', 'export.truncated', ['export' => $export, 'rows' => $count, 'error' => $e->getMessage()]);
            IncidentMonitor::report('export.truncated', 'export', 'error', ['count' => $count, 'exception' => $e]);
            throw new CsvExportTruncated($export, $count, $e);
        }
        return $count;
    }

    /** For HTTP handlers: a 500 when the response has not started yet; otherwise nothing more can be sent. */
    public static function abortResponse(): void
    {
        if (headers_sent()) return;
        while (ob_get_level() > 0) ob_end_clean();
        header_remove('Content-Disposition');
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo "Export failed; see the operations incidents.\n";
    }
}
