<?php
/** JSON-lines operational logger with correlation IDs and recursive secret redaction. */
class Logger
{
    private static ?string $correlationId = null;
    private static ?array $config = null;

    public static function correlationId(): string
    {
        if (self::$correlationId !== null) return self::$correlationId;
        self::$correlationId = bin2hex(random_bytes(12));
        return self::$correlationId;
    }

    public static function setCorrelationId(?string $id): void
    {
        if ($id !== null && !preg_match('/^[A-Za-z0-9._-]{8,80}$/', $id)) {
            throw new InvalidArgumentException('Invalid correlation ID');
        }
        self::$correlationId = $id;
    }

    public static function info(string $event, array $context = []): void { self::safeWrite('info', $event, $context); }
    public static function warning(string $event, array $context = []): void { self::safeWrite('warning', $event, $context); }
    public static function error(string $event, array $context = []): void { self::safeWrite('error', $event, $context); }

    public static function exception(string $event, Throwable $exception, array $context = []): void
    {
        $context['exception'] = get_debug_type($exception);
        // Exception messages may contain customer input, SQL values or provider secrets.
        self::error($event, $context);
    }

    public static function write(string $level, string $event, array $context = []): bool
    {
        if (!preg_match('/^[a-z][a-z0-9_.-]{1,79}$/', $event)) {
            throw new InvalidArgumentException('Invalid structured log event');
        }
        $record = [
            'timestamp' => gmdate('c'),
            'level' => $level,
            'event' => $event,
            'correlation_id' => self::correlationId(),
            'store_id' => class_exists('StoreContext', false) && StoreContext::hasCurrent() ? StoreContext::current()->id() : null,
            'channel_id' => class_exists('StoreContext', false) && StoreContext::hasCurrent() ? StoreContext::current()->channel() : null,
            'context' => self::redact($context),
        ];
        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        // R71 (review round 30, medium 10): live's cli/staging-erasures.php on a copy's recorded config would log into the
        // copy's private directory, which the staging account owns and can swap for a link to live's logs between any
        // check and the open or rename (PHP resolves paths itself; there is no openat): 10k of 156k lines went to live's
        // log and the rotation renamed live's application.jsonl.*. Live writes nothing there: the line goes to stderr,
        // which live's staging maintenance reads into its own error (StagingClone::runErasures()).
        if (defined('BBE_STAGING_CONFIG_FILE')) {
            error_log(rtrim($line));
            return false;
        }
        $cfg = self::config();
        $runtimeDir = rtrim((string)($cfg['private_runtime_dir'] ?? ''), '/\\');
        $path = trim((string)($cfg['structured_log_file'] ?? ($runtimeDir !== '' ? $runtimeDir . '/logs/application.jsonl' : '')));
        if ($path === '' || !self::isPrivateAbsolutePath($path)) {
            error_log(rtrim($line));
            return false;
        }
        // R42: in the private directory as its owner when root updates the tree (cli/update.php, PrivateOwner).
        $append = static function () use ($path, $line, $cfg): bool {
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return false;
            $found = self::logDirectory($dir);
            if ($found === null) return false;
            $file = $found['path'] . DIRECTORY_SEPARATOR . basename($path);
            self::rotate($found, $file, (int)($cfg['structured_log_max_bytes'] ?? 10485760), (int)($cfg['structured_log_max_files'] ?? 5));
            return self::appendNoFollow($found, $file, $line);
        };
        if (!(class_exists('PrivateOwner', false) ? PrivateOwner::run($append) : $append())) {
            error_log(rtrim($line));
            return false;
        }
        return true;
    }

    public static function safeWrite(string $level, string $event, array $context = []): bool
    {
        try {
            return self::write($level, $event, $context);
        } catch (Throwable $e) {
            // Do not call the logger recursively when its own storage is unavailable.
            try { @error_log('BareBones operational log unavailable'); } catch (Throwable $ignored) {}
            return false;
        }
    }

    /**
     * R70 (review round 29, medium 5): the log directory as found now — a directory, not a link — by its resolved path
     * and identity (device, inode). The files are named by that path and checked against that identity after they are
     * opened (stillDirectory()): a directory swapped for a link between the check and the open is not written through.
     * Was: is_link($dir) once (from PHP's stat cache, too), then the open resolved the path again: with the directory
     * swapped meanwhile, 2.7% of the lines went to the live shop's directory.
     * @return array{path: string, dev: int, ino: int}|null
     */
    private static function logDirectory(string $dir): ?array
    {
        clearstatcache(true);
        $found = @lstat($dir);
        if (!is_array($found) || ($found['mode'] & 0170000) !== 0040000) return null;
        $real = realpath($dir);
        $resolved = $real === false ? false : @lstat($real);
        if (!is_array($resolved) || $resolved['dev'] !== $found['dev'] || $resolved['ino'] !== $found['ino']) return null;
        return ['path' => $real, 'dev' => (int)$found['dev'], 'ino' => (int)$found['ino']];
    }

    /** R70: $dir's path still names that directory (not a link to another one). */
    private static function stillDirectory(array $dir): bool
    {
        clearstatcache(true);
        $now = @lstat($dir['path']);
        return is_array($now) && ($now['mode'] & 0170000) === 0040000 && $now['dev'] === $dir['dev'] && $now['ino'] === $dir['ino'];
    }

    /**
     * R69 (review round 28, medium 2): the regular file at exactly $path, opened for writing, never through a link — live's
     * staging maintenance logs into a copy's private directory, which the staging account owns and could plant a symlink
     * in. The file is opened without O_CREAT ('r+': a dangling link creates nothing) and kept only when the open file is
     * the one $path names in the log directory $dir and has no other name.
     * R70 (review round 29, medium 5): a missing file is created under a random name (tempnam()) and linked to $path:
     * link() refuses a name that exists, a planted link too, and never follows one. Was: fopen('x'), which PHP opens by
     * the link's resolved target, so a dangling link planted after the check created its target (any file).
     * @return resource|null
     */
    private static function openNoFollow(array $dir, string $path)
    {
        clearstatcache(true);
        if (@lstat($path) === false && self::stillDirectory($dir)) {
            $new = @tempnam($dir['path'], '.log-');
            if (is_string($new)) {
                if (dirname($new) === $dir['path']) {
                    @chmod($new, 0666 & ~umask());
                    @link($new, $path);
                }
                @unlink($new);
            }
        }
        clearstatcache(true);
        if (is_link($path) || !is_file($path)) return null;
        $handle = @fopen($path, 'r+');
        if ($handle === false) return null;
        $opened = fstat($handle);
        clearstatcache(true);
        $named = @lstat($path);
        if (is_array($opened) && is_array($named) && ($named['mode'] & 0170000) === 0100000 && $opened['ino'] === $named['ino']
            && $opened['dev'] === $named['dev'] && $opened['dev'] === $dir['dev'] && $opened['nlink'] === 1 && self::stillDirectory($dir)) {
            return $handle;
        }
        fclose($handle);
        return null;
    }

    private static function appendNoFollow(array $dir, string $path, string $line): bool
    {
        $handle = self::openNoFollow($dir, $path);
        if ($handle === null) return false;
        try {
            // R29: without file locks (NFS without lockd, CIFS nobrl) LOCK_EX fails; the line is appended without it.
            $locked = @flock($handle, LOCK_EX);
            try {
                return fseek($handle, 0, SEEK_END) === 0 && fwrite($handle, $line) === strlen($line) && fflush($handle);
            } finally {
                if ($locked) flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Size-based rotation (file → file.1 → … → file.N) under an exclusive lock on the log file itself, so concurrent
     * writers do not rotate twice (a writer appending meanwhile waits for the lock and lands in file.1).
     * R70 (review round 29, medium 5): the lock is the log file (openNoFollow()). Was: a separate file.lock opened with
     * O_CREAT after is_link(), so a link swapped in between created any file, e.g. index.html in the web root.
     */
    private static function rotate(array $dir, string $path, int $maxBytes, int $maxFiles): void
    {
        clearstatcache(true, $path);
        if ($maxBytes <= 0 || is_link($path) || !is_file($path) || (int)filesize($path) < $maxBytes) return;
        $handle = self::openNoFollow($dir, $path);
        if ($handle === null) return;
        try {
            if (!@flock($handle, LOCK_EX)) return;
            $stat = fstat($handle);
            clearstatcache(true);
            $named = @lstat($path);
            // Another writer may have rotated it while this one waited for the lock: then $path is a new file.
            if (!is_array($stat) || (int)$stat['size'] < $maxBytes || !is_array($named) || $named['ino'] !== $stat['ino'] || !self::stillDirectory($dir)) return;
            $maxFiles = max(1, $maxFiles);
            @unlink($path . '.' . $maxFiles);
            for ($i = $maxFiles - 1; $i >= 1; $i--) {
                if (is_file($path . '.' . $i)) @rename($path . '.' . $i, $path . '.' . ($i + 1));
            }
            @rename($path, $path . '.1');
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * A secret's value after its key: `token=x`, `password: x`, and in JSON or quoted form `"client_secret":"x"`
     * (the quote between key and colon used to hide it), also as part of a longer key (`stripe_secret_key`,
     * `access_token`). The value stops at a quote, `&`, `,`, `;` or `}`; a value already masked by SECRET_PATTERNS stays.
     */
    private const SECRET_VALUE = '/(Bearer\s+)[A-Za-z0-9._~+\/=-]+|((?:secret|token|password|passwd|pwd|(?<![a-z])pass(?![a-z])|private[_-]?key|api[_-]?key)[\w-]*["\'\]]?\s*(?:=>|[=:](?!>))\s*["\']?)(?!\[REDACTED)[^\s"\'&,;}]+/i';

    /**
     * Secrets recognisable without a key: HTTP Basic credentials (maskSecrets), the password in a URL (`scheme://user:pass@host`),
     * Stripe-style secret and restricted keys and webhook secrets, and PEM private keys. They run before SECRET_VALUE:
     * that one stops at whitespace, so after `secret: ` it would mask only `-----BEGIN` and leave the PEM body behind.
     */
    private const SECRET_PATTERNS = [
        '/-----BEGIN ([A-Z0-9 ]*)PRIVATE KEY-----.*?(?:-----END [A-Z0-9 ]*PRIVATE KEY-----|$)/s' => '[REDACTED $1PRIVATE KEY]',
        '/\b(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{8,}|\bwhsec_[A-Za-z0-9]{8,}/' => '[REDACTED]',
        // The password of a URL runs to the last "@" before the host: "user:p@ss@host" must not leave "ss" behind.
        '#([a-z][a-z0-9+.-]*://[^\s:/@]*:)[^\s/?\#]+@#i' => '$1[REDACTED]@',
        // Whatever credentials an Authorization header carries, however short, with or without a scheme (R23 T15).
        '/(\bAuthorization["\']?\s*[:=]\s*["\']?(?!(?:(?:Basic|Bearer|Digest|Token|NTLM|Negotiate)\s+)?\[REDACTED)(?:(?:Basic|Bearer|Digest|Token|NTLM|Negotiate)\s+)?)[^\s"\',;]+/i' => '$1[REDACTED]',
        // JSON inside a JSON string: the quotes are escaped ({\"password\":\"x y\"}), the value runs to the next escaped quote
        // of the same level; a quote escaped once more inside the value (\\\") does not end it.
        '/((?:secret|token|password|passwd|pwd|(?<![a-z])pass(?![a-z])|passphrase|private[_-]?key|api[_-]?key)[\w-]*\\\\+["\']\s*[=:]\s*)(\\\\+["\'])(?!\[REDACTED).*?(?<!\\\\)\2/is' => '$1$2[REDACTED]$2',
        // XML elements (<password>x</password>, <ns:ClientSecret>, CDATA included): the text up to the next tag.
        '/(<([\w:-]*(?:secret|token|password|passwd|pwd|(?<![a-z])pass(?![a-z])|passphrase|private[_-]?key|api[_-]?key)[\w-]*)(?:\s[^>]*)?>)(?!\[REDACTED)(?:<!\[CDATA\[.*?\]\]>|[^<])+/is' => '$1[REDACTED]',
        // Card security codes, keyed (cvc=123, "cvv2": "1234", card_cvc, security_code), escaped quotes included.
        '/((?<![a-z0-9])(?:cvc|cvv2?|cvn|csc|security[_-]?code)(?:\\\\*["\'])?\s*[=:]\s*(?:\\\\*["\'])?)\d{3,4}(?!\d)/i' => '$1[REDACTED]',
        // Cookie headers and session ids: the whole cookie string up to the line end or the closing quote.
        '/(\b(?:Set-)?Cookie(?:\\\\*["\'])?\s*[=:]\s*(?:\\\\*["\'])?)(?!\[REDACTED)[^\r\n"\'\\\\]+/i' => '$1[REDACTED]',
        '/\b((?:PHPSESSID|bbe_install)=)(?!\[REDACTED)[^\s;"\'&,\\\\]+/i' => '$1[REDACTED]',
        // A quoted value is masked up to its closing quote, spaces included ("password": "correct horse battery"); R30: also
        // after a PHP array arrow ('pass' => 'x', as var_export() and print_r() of a config write it).
        '/((?:secret|token|password|passwd|pwd|(?<![a-z])pass(?![a-z])|passphrase|private[_-]?key|api[_-]?key)[\w-]*["\'\]]?\s*(?:=>|[=:](?!>))\s*)(["\'])(?!\[REDACTED)(?:(?!\2)[^\\\\]|\\\\.)*\2/i' => '$1$2[REDACTED]$2',
        // An unquoted password may contain spaces: it runs on until the next "key=" / "key:" or a separator.
        '/((?:password|passwd|pwd|(?<![a-z])pass(?![a-z])|passphrase)[\w-]*["\'\]]?\s*(?:=>|[=:](?!>))\s*)(?![\["\'])[^\s"\'&,;}]+(?:[ \t]+(?![\w.-]+["\']?\s*[=:])(?!\[REDACTED)[^\s"\'&,;}]+)*/i' => '$1[REDACTED]',
        self::SECRET_VALUE => '$1$2[REDACTED]',
    ];

    private static function maskSecrets(string $text): string
    {
        // HTTP Basic credentials: base64 of "user:password" — recognised by decoding, so letters-only and short ones too,
        // while the word "Basic" in prose ("Basic shipping plan") stays.
        $text = (string)preg_replace_callback('/(\bBasic\s+)([A-Za-z0-9+\/]{4,}={0,2})(?![\w+\/=])/i', static function (array $m): string {
            $decoded = base64_decode($m[2], true);
            $credentials = is_string($decoded) && str_contains($decoded, ':') && preg_match('//u', $decoded) && !preg_match('/[\x00-\x1F\x7F]/', $decoded);
            return $credentials || preg_match('/[0-9+\/=]/', $m[2]) && strlen($m[2]) >= 8 ? $m[1] . '[REDACTED]' : $m[0];
        }, $text);
        // Payment card numbers (spaces or dashes allowed, Luhn-valid: isCardNumber), with or without a key. A run of digit
        // groups may also hold a CVC, an expiry or a quantity next to the card, and may end a sentence (a full stop that
        // does not start decimals), so whole groups inside the run are tried: maskCardGroups. Possessive, so a long run
        // of digits cannot exhaust the PCRE stack (preg would return null and the whole value would be lost).
        // Groups may also be separated URL- or form-encoded (%20, %2D, +), and follow an encoded character (card%3D4242…).
        $text = (string)preg_replace_callback('/(?:(?<![\w.])|(?<=%[0-9A-Fa-f]{2}))\d++(?:(?:[ -]|%20|%2[Dd]|\+)\d++)*+/', static function (array $m) use ($text): string {
            $next = substr($text, $m[0][1] + strlen($m[0][0]), 2);
            // The last group glued to a word or the integer part of a decimal is not part of a card number.
            $glued = preg_match('/^(?:[A-Za-z_]|\.\d)/', $next) === 1;
            return self::maskCardGroups($m[0][0], $glued);
        }, $text, flags: PREG_OFFSET_CAPTURE);
        return (string)preg_replace(array_keys(self::SECRET_PATTERNS), array_values(self::SECRET_PATTERNS), $text);
    }

    /**
     * Digit groups separated by single spaces/dashes: from each group on, the longest run of whole groups that is a card
     * number becomes [REDACTED CARD]; separators and the other groups stay. $keepLast: the last group is never part of one.
     */
    private static function maskCardGroups(string $run, bool $keepLast): string
    {
        $parts = preg_split('/([ -]|%20|%2[Dd]|\+)/', $run, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$run];
        $tail = $keepLast ? (string)array_pop($parts) : '';
        $count = count($parts);
        $out = '';
        for ($i = 0; $i < $count; $i += 2) {
            $digits = '';
            $end = null;
            for ($j = $i; $j < $count; $j += 2) {
                $digits .= $parts[$j];
                if (strlen($digits) > 19) break;
                if (strlen($digits) >= 14 && self::isCardNumber($digits)) $end = $j;
            }
            $out .= $end === null ? $parts[$i] : '[REDACTED CARD]';
            $i = $end ?? $i;
            $out .= $parts[$i + 1] ?? '';
        }
        return $out . $tail;
    }

    /**
     * 15–19 digits of a card scheme range (first digit 2–6), or 14 starting with 3 (Diners), passing the Luhn check.
     * 13-digit EANs and 14-digit YYYYMMDDhhmmss timestamps are not card numbers.
     */
    private static function isCardNumber(string $digits): bool
    {
        if (!preg_match('/^(?:[2-6]\d{14,18}|3\d{13})$/D', $digits)) return false;
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $i => $digit) {
            $d = (int)$digit * ($i % 2 === 1 ? 2 : 1);
            $sum += $d > 9 ? $d - 9 : $d;
        }
        return $sum % 10 === 0;
    }

    /**
     * PHP error log line with e-mail addresses and secret-looking values masked (exception messages carry customer
     * input), on one line: CR/LF and other control characters are escaped so input cannot forge further log lines.
     */
    public static function phpLog(string $line): void
    {
        $masked = self::maskText($line);
        error_log((string)preg_replace_callback('/[\x00-\x1F\x7F]/', static fn(array $m): string => match ($m[0]) {
            "\n" => '\n', "\r" => '\r', "\t" => '\t', default => sprintf('\x%02X', ord($m[0])),
        }, $masked));
    }

    /** Secrets, e-mail addresses and the personal data maskPersonal() recognises masked in free text. */
    private static function maskText(string $text): string
    {
        // No brackets in the local part: "https://shop:[REDACTED]@host" keeps its user and host.
        return self::maskPersonal((string)preg_replace('/[^\s@<>"\'(),;:\[\]]+@[^\s@<>"\'(),;:]+\.[a-z]{2,}/i', '[email]', self::maskSecrets($text)));
    }

    /** Keys whose value is a customer's name, phone, bank account or address (first_name, "customerPhone", iban, street…). */
    private const PERSONAL_KEY = '(?<![a-z])(?:(?:first|last|full|given|family|customer|billing|shipping|company|account|holder|recipient|contact|card)[_-]?)?(?:name|phone|telephone|mobile|tel|iban|street|address|city|zip|postcode|postal[_-]?code)(?:[_-]?(?:line)?\d)?(?![a-z])';
    /** Keys whose value is a person's name: the *name keys of PERSONAL_KEY and a bare holder, payer, buyer, recipient or customer. */
    private const NAME_KEY = '(?<![a-z])(?:(?:(?:first|last|full|given|family|customer|billing|shipping|company|account|holder|recipient|contact|card|payer|buyer)[_-]?)?name(?:[_-]?\d)?|holder|payer|buyer|recipient|customer)(?![a-z])';

    /**
     * R53 (review round 53, low): the personal data a database or payment gateway puts into an exception message — an
     * IBAN (mod-97 valid), an international phone number (+/00, 8–15 digits), the value MySQL quotes (Duplicate entry
     * '…', Incorrect string value: '…') and the value after a name/phone/IBAN/address key — never reaches the PHP log.
     */
    private static function maskPersonal(string $text): string
    {
        $text = (string)preg_replace_callback('/\b[A-Z]{2}\d{2}(?: ?[A-Z0-9]){11,30}\b/', static function (array $m): string {
            $iban = str_replace(' ', '', $m[0]);
            $digits = '';
            foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $c) $digits .= ctype_digit($c) ? $c : (string)(ord($c) - 55);
            $rest = 0;
            foreach (str_split($digits, 7) as $chunk) $rest = (int)(($rest . $chunk)) % 97;
            return $rest === 1 ? '[iban]' : $m[0];
        }, $text);
        $text = (string)preg_replace('/((?:Duplicate entry|(?:Truncated )?Incorrect [\w ]+ value:?)\s*)\'(?:[^\'\\\\]|\\\\.|\'\')*\'/i', "\$1'[value]'", $text);
        $key = '(?:' . self::PERSONAL_KEY . '|' . self::NAME_KEY . ')';
        $text = (string)preg_replace('/(' . $key . '(?:\\\\*["\'\]])?\s*(?:=>|[=:](?!>))\s*)(\\\\*["\'])(?!\[personal)(?:(?!\2).)*\2/i', '$1$2[personal]$2', $text);
        // R66 (review 26, low): an unquoted name runs on over its further words whatever their case or letters (jan novak,
        // de la Cruz, O'Neil), up to five words, a separator or the next "key=". Was: only capitalised words or words with
        // diacritics continued it, so "billing_name: jan novak" left "novak" in the log.
        $word = '(?:[^\s"\'&,;}|()\[\]=:]|\'(?=[A-Za-z\x80-\xFF]))+';
        $text = (string)preg_replace('/((?i:' . self::NAME_KEY . ')\s*(?:=>|[=:](?!>))\s*)(?![\["\'\\\\])' . $word
            . '(?:[ \t]+(?![\w.-]+["\']?\s*(?:=>|[=:]))' . $word . '){0,4}/', '$1[personal]', $text);
        // Unquoted, the value runs on over further capitalised words (Ján Novák) or digit groups (0905 123 456).
        $text = (string)preg_replace('/((?i:' . $key . ')\s*(?:=>|[=:](?!>))\s*)(?![\["\'\\\\])[^\s"\'&,;}]+(?:[ \t]+(?:[A-Z\x80-\xFF][^\s"\'&,;}|]*|\+?\d[\d-]*(?![^\s"\'&,;}|])))*/', '$1[personal]', $text);
        return (string)preg_replace_callback('/(?<![\w+.\/:-])(?:\+|00)[1-9](?:[ .\/-]?\(?\d\)?){7,16}(?![\w]|[.\/-]\d)/', static function (array $m): string {
            $digits = strlen((string)preg_replace('/\D/', '', $m[0])) - (str_starts_with($m[0], '00') ? 2 : 0);
            // R55 (review round 20, low): an unbroken run of digits after 00 is an EAN, a variable symbol or a tracking
            // number as often as a phone (was: all masked); a 00 number counts as a phone written in groups only.
            if (str_starts_with($m[0], '00') && ctype_digit($m[0])) return $m[0];
            return $digits >= 8 && $digits <= 15 ? '[phone]' : $m[0];
        }, $text);
    }

    public static function redact(array $value): array
    {
        foreach ($value as $key => &$item) {
            if (preg_match('/(?:secret|token|password|passwd|passphrase|pwd|private[_-]?key|authorization|api[_-]?key|credential|cookie|payload|post|message|errors|card_?number|cc_?number|security_?code|(?:^|_)(?:name|email|address|ip|session|card|pan|cvv|cvv2|cvc|cvn|csc|pass)(?:$|_))/i', (string)$key)) {
                $item = '[REDACTED]';
            } elseif (is_int($item) && self::isCardNumber((string)$item)) {
                $item = '[REDACTED CARD]';
            } elseif (is_array($item)) {
                $item = self::redact($item);
            } elseif (is_string($item)) {
                // R54 (review round 19, low): a value under a key that names no personal data ("detail", "reason",
                // "error") is free text too: e-mails, IBANs and phone numbers in it were written to the log (was: secrets only).
                $item = self::maskText($item);
            } elseif (is_object($item)) {
                $item = '[OBJECT]';
            }
        }
        unset($item);
        return $value;
    }

    private static function isPrivateAbsolutePath(string $path): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $path)) return false;
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path);
        if (!$absolute) return false;
        $normalized = strtolower(rtrim(str_replace('\\', '/', $path), '/'));
        $root = strtolower(rtrim(str_replace('\\', '/', dirname(__DIR__)), '/'));
        return $normalized !== $root && !str_starts_with($normalized, $root . '/');
    }

    private static function config(): array
    {
        if (self::$config === null) self::$config = require AppConfig::path(dirname(__DIR__));
        return self::$config;
    }
}
