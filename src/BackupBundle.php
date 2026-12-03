<?php
declare(strict_types=1);

/**
 * R70 (review round 29, mediums 1 and 2): a backup taken off the server as one tar file (ustar) holding everything a
 * restore needs: the database (.db or .sql), its metadata (.meta.json: identity, size, SHA-256), and the files archive
 * with its metadata. Members keep their storage paths (YYYY/MM/DD/eshop-...), so the bundle unpacked into the backup
 * storage directory is a stored backup again; import() does that with every check (cli/restore.php --import, Admin →
 * Backups). Was: the admin served the .db or .files.tar alone, which cli/restore.php refused (no metadata).
 *
 * The download streams the stored objects (local storage read in place): no full plain copy in the temporary directory
 * that an interrupted download left behind.
 */
final class BackupBundle
{
    private const NAME = '#^(\d{4}/\d{2}/\d{2}/eshop-\d{8}-\d{6}(?:-\d{1,3})?\.(?:db|sql))(\.files\.tar)?(\.meta\.json)?$#D';
    private const MAX_META = 1048576;
    private const MAX_SIZE = 077777777777;

    /**
     * Opens the members of $remotePath's bundle. Each: name, size, and a read handle (with the staged copy behind it, if
     * any) or the metadata JSON. close() them after.
     * @return list<array{name: string, size: int, handle?: resource, staged?: ?string, data?: string}>
     */
    public static function open(string $remotePath): array
    {
        $main = BackupService::stored($remotePath);
        if ($main === null || !is_array($main['meta'] ?? null) || $main['meta'] === []) {
            throw new RuntimeException("Backup or its metadata not found: {$remotePath}");
        }
        $objects = [[$remotePath, $main['meta']]];
        $files = (string)($main['meta']['files_archive'] ?? '');
        if ($files !== '') {
            $archive = BackupService::stored($files);
            if ($archive === null || !is_array($archive['meta'] ?? null)) throw new RuntimeException("The backup's files archive is missing: {$files}");
            $objects[] = [$files, $archive['meta']];
        }
        $members = [];
        try {
            foreach ($objects as [$path, $meta]) {
                $staged = null;
                $handle = BackupService::openStored($path, $staged);
                $size = fstat($handle)['size'] ?? -1;
                $members[] = ['name' => $path, 'size' => $size, 'handle' => $handle, 'staged' => $staged];
                // R70 (review round 29, low): an object still being written (its size not yet the one its metadata
                // records) is not served.
                if ($size !== (int)($meta['size_bytes'] ?? -2)) throw new RuntimeException("Backup object incomplete or changed: {$path}");
                $json = (string)json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $members[] = ['name' => $path . '.meta.json', 'size' => strlen($json), 'data' => $json];
            }
        } catch (Throwable $e) {
            self::close($members);
            throw $e;
        }
        return $members;
    }

    /** Bytes the bundle of $members takes (Content-Length). */
    public static function length(array $members): int
    {
        $length = 1024;
        foreach ($members as $member) $length += 512 + self::padded($member['size']);
        return $length;
    }

    /** Writes the bundle to $out; false when the receiver went away (the members are closed by the caller). */
    public static function write(array $members, $out): bool
    {
        foreach ($members as $member) {
            if (@fwrite($out, self::header($member['name'], $member['size'])) !== 512) return false;
            if (isset($member['data'])) {
                if (@fwrite($out, $member['data']) !== strlen($member['data'])) return false;
            } elseif (stream_copy_to_stream($member['handle'], $out, $member['size']) !== $member['size']) {
                return false;
            }
            $pad = self::padded($member['size']) - $member['size'];
            if ($pad > 0 && @fwrite($out, str_repeat("\0", $pad)) !== $pad) return false;
        }
        return @fwrite($out, str_repeat("\0", 1024)) === 1024;
    }

    public static function close(array $members): void
    {
        foreach ($members as $member) {
            if (isset($member['handle']) && is_resource($member['handle'])) fclose($member['handle']);
            if (isset($member['staged'])) BackupService::discardStaged($member['staged']);
        }
    }

    /** The bundle's file name: the backup's, with .tar. */
    public static function filename(string $remotePath): string
    {
        return (string)preg_replace('/[^A-Za-z0-9._-]/', '_', basename($remotePath)) . '.tar';
    }

    /**
     * Puts the backup of the bundle $tarPath into the backup storage after checking it as a restore does (names, each
     * object's size and SHA-256 against its metadata, the files archive the backup names). Returns its storage path; a
     * backup already stored with the same content is not stored again, another one under that name is refused.
     */
    public static function import(string $tarPath): string
    {
        $in = @fopen($tarPath, 'rb');
        if ($in === false) throw new RuntimeException('The backup file cannot be read');
        $objects = [];
        $metas = [];
        try {
            while (true) {
                $header = (string)fread($in, 512);
                if (strlen($header) < 512) throw new RuntimeException('The backup file is not a complete bundle (cut off)');
                if ($header === str_repeat("\0", 512)) break;
                [$name, $size] = self::parseHeader($header);
                if (isset($objects[$name]) || isset($metas[$name]) || count($objects) + count($metas) >= 4 || preg_match(self::NAME, $name) !== 1) {
                    throw new RuntimeException('The backup file holds something other than one backup: ' . self::shown($name));
                }
                if (str_ends_with($name, '.meta.json')) {
                    if ($size > self::MAX_META) throw new RuntimeException('Backup metadata too large: ' . self::shown($name));
                    $json = $size > 0 ? (string)fread($in, $size) : '';
                    $meta = strlen($json) === $size ? json_decode($json, true) : null;
                    if (!is_array($meta)) throw new RuntimeException('Backup metadata unreadable: ' . self::shown($name));
                    $metas[substr($name, 0, -10)] = $meta;
                } else {
                    $staged = BackupService::stagedFile('.import-' . count($objects));
                    $objects[$name] = $staged;
                    $out = @fopen($staged, 'xb');
                    $copied = $out === false ? -1 : stream_copy_to_stream($in, $out, $size);
                    if ($out !== false) fclose($out);
                    if ($copied !== $size) throw new RuntimeException('The backup file is not a complete bundle (cut off)');
                }
                $pad = self::padded($size) - $size;
                if ($pad > 0 && strlen((string)fread($in, $pad)) !== $pad) throw new RuntimeException('The backup file is not a complete bundle (cut off)');
            }
            $mains = array_values(array_filter(array_keys($objects), static fn(string $name): bool => !str_ends_with($name, '.files.tar')));
            if (count($mains) !== 1) throw new RuntimeException('The backup file holds no backup database');
            $main = $mains[0];
            $files = (string)($metas[$main]['files_archive'] ?? '');
            $expected = $files === '' ? [$main] : [$main, $files];
            if ($files !== '' && $files !== $main . '.files.tar') throw new RuntimeException('The backup names another files archive: ' . self::shown($files));
            sort($expected);
            $have = array_keys($objects);
            sort($have);
            $described = array_keys($metas);
            sort($described);
            if ($have !== $expected || $described !== $expected) {
                throw new RuntimeException('The backup file lacks the files archive or metadata of its backup (download it again from Admin → Backups)');
            }
            foreach ($expected as $name) self::verify($name, $metas[$name], $objects[$name], $name === $files);
            // R71 (review round 30, medium 9): the bundle's date and label are whatever its maker wrote. Seven bundles dated
            // 2031 made gc() delete every real backup (and each new one at once) while doctor saw a backup "0 h ago"; a
            // bundle labelled pre-restore-snapshot made a restore prune its own snapshot. Stored as uploaded now, at the
            // time of the upload; what the bundle said stays for the admin to read (source_*).
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $source = static fn(mixed $value): string => is_string($value) ? mb_substr(mb_scrub($value, 'UTF-8'), 0, 40) : '';
            $metas[$main] = ['timestamp' => $now->format('c'), 'created_us' => $now->format('Uu'), 'label' => BackupService::UPLOADED_LABEL,
                'trigger' => 'upload', 'source_timestamp' => $source($metas[$main]['timestamp'] ?? null),
                'source_label' => $source($metas[$main]['label'] ?? null)] + $metas[$main];
            return BackupService::locked(static function () use ($main, $files, $metas, $objects): string {
                $stored = BackupService::stored($main);
                if ($stored !== null) {
                    if (strtolower((string)($stored['meta']['sha256'] ?? '')) === strtolower((string)$metas[$main]['sha256'])) return $main;
                    throw new RuntimeException("Another backup is stored under {$main}; nothing was imported");
                }
                try {
                    if ($files !== '') BackupService::storage()->put($objects[$files], $files, $metas[$files]);
                    BackupService::storage()->put($objects[$main], $main, $metas[$main]);
                } catch (Throwable $e) {
                    foreach (array_filter([$main, $files]) as $path) {
                        try { BackupService::storage()->delete($path); } catch (Throwable $cleanup) { Logger::exception('backup.import_cleanup_failed', $cleanup); }
                    }
                    throw new RuntimeException('The backup could not be stored: ' . $e->getMessage(), 0, $e);
                }
                BackupService::log("IMPORT OK path={$main} sha256=" . (string)$metas[$main]['sha256']);
                return $main;
            });
        } finally {
            fclose($in);
            foreach ($objects as $staged) BackupService::discardStaged($staged);
        }
    }

    private static function verify(string $name, array $meta, string $staged, bool $isFiles): void
    {
        $sha = strtolower((string)($meta['sha256'] ?? ''));
        $size = filter_var($meta['size_bytes'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!preg_match('/^[0-9a-f]{64}$/D', $sha) || $size === false || (string)($meta['remote_path'] ?? '') !== $name
            || (string)($meta['filename'] ?? '') !== basename($name) || ($isFiles && ($meta['kind'] ?? '') !== 'files')) {
            throw new RuntimeException('Backup metadata does not describe ' . self::shown($name));
        }
        if (filesize($staged) !== $size || !hash_equals($sha, (string)hash_file('sha256', $staged))) {
            throw new RuntimeException('Backup damaged: ' . self::shown($name) . ' does not match its metadata (size or SHA-256)');
        }
    }

    /** @return array{0: string, 1: int} a regular file's name and size; anything else refused */
    private static function parseHeader(string $header): array
    {
        $recorded = trim(substr($header, 148, 8), " \0");
        $sum = array_sum(unpack('C*', substr_replace($header, '        ', 148, 8)) ?: []);
        if (preg_match('/^[0-7]+$/D', $recorded) !== 1 || octdec($recorded) !== $sum) {
            throw new RuntimeException('The backup file is not a backup bundle (tar)');
        }
        if (!in_array($header[156], ['0', "\0"], true)) throw new RuntimeException('The backup file holds something other than files');
        $name = rtrim(substr($header, 0, 100), "\0");
        $prefix = substr($header, 257, 5) === 'ustar' ? rtrim(substr($header, 345, 155), "\0") : '';
        if ($prefix !== '') $name = $prefix . '/' . $name;
        $size = trim(substr($header, 124, 12), " \0");
        if ($size === '' || preg_match('/^[0-7]+$/D', $size) !== 1) throw new RuntimeException('The backup file is not a backup bundle (tar)');
        return [$name, (int)octdec($size)];
    }

    private static function header(string $name, int $size): string
    {
        if (strlen($name) > 100) throw new RuntimeException("Backup path too long for a bundle: {$name}");
        if ($size > self::MAX_SIZE) throw new RuntimeException("Backup object over 8 GiB, download it from the server instead: {$name}");
        $header = str_pad($name, 100, "\0") . sprintf("%07o\0%07o\0%07o\0%011o\0%011o\0", 0600, 0, 0, $size, time())
            . '        ' . '0' . str_repeat("\0", 100) . "ustar\0" . '00' . str_repeat("\0", 32 + 32 + 8 + 8 + 155 + 12);
        $sum = array_sum(unpack('C*', $header) ?: []);
        return substr_replace($header, sprintf("%06o\0 ", $sum), 148, 8);
    }

    private static function padded(int $size): int
    {
        return (int)(ceil($size / 512) * 512);
    }

    private static function shown(string $name): string
    {
        return (string)json_encode(mb_scrub(mb_substr($name, 0, 120), 'UTF-8'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
