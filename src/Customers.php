<?php
/**
 * BareBones Shop — Customer Accounts
 *
 * Handles registration, login, logout, password reset, profile and address
 * management. Uses PHP sessions (Security::sessionStart()) and bcrypt password
 * hashing (cost 12). Guest checkout remains supported; orders.customer_id is
 * nullable.
 */
class Customers {

    private const BCRYPT_COST = 12;
    private const RESET_TOKEN_TTL_SECONDS = 3600; // 1 hour
    // Bounds the open links per account; when reached, new requests are dropped, never older links evicted.
    private const MAX_ACTIVE_RESET_TOKENS = 5;
    private const EMAIL_VERIFY_TTL_SECONDS = 86400; // 24 hours
    private const MAX_ACTIVE_EMAIL_VERIFY_TOKENS = 5;
    private const SESSION_IDLE_TTL_SECONDS = 1800;
    public const MIN_PASSWORD_LEN = 8;
    private const SESSION_AUTH_KEYS = ['customer_id', 'customer_email', 'customer_auth_hash', 'customer_last_seen'];
    // Unknown e-mails are verified against this precomputed hash (of a discarded random secret) at
    // BCRYPT_COST, so the miss path costs one password_verify like a real account and never a password_hash().
    private const DUMMY_PASSWORD_HASH = '$2y$12$3aA7J9zu5aqoTiYlkeXhrueHZL9MGkKL7qR1FN6QOa6.LZiQGndeW';

    // ============================================================
    // Registration
    // ============================================================

    /**
     * Register a new customer. Returns [success, id|null, error|null].
     * Throws nothing; all errors returned as strings for form display.
     */
    public static function register(string $email, string $password, string $name = '', array $extras = []): array {
        $email = Str::normalizeEmail($email);
        // R72 (review round 31, low 14): customers.email is VARCHAR(191) on MySQL; a longer address failed the insert there.
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > CheckoutService::FIELD_MAX_LENGTH['email']) {
            return [false, null, 'invalid_email'];
        }
        if (strlen($password) < self::MIN_PASSWORD_LEN) {
            return [false, null, 'weak_password'];
        }
        // R37: reject invalid account text before hashing, persistence or outbox serialization.
        $textErrors = self::profileErrors(['name' => $name, 'phone' => $extras['phone'] ?? '']);
        if ($textErrors !== []) return [false, null, substr(reset($textErrors), strlen('account.err_'))];
        // R18: hashed before the lookup, so a taken address costs the same time as a new account (no enumeration by timing).
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => self::BCRYPT_COST]);
        $db = Db::get();
        $stmt = $db->prepare("SELECT id FROM customers WHERE email = ? AND store_id = ?");
        $stmt->execute([$email, StoreContext::current()->id()]);
        if ($stmt->fetchColumn()) {
            return [false, null, 'email_taken'];
        }
        $locale = $extras['locale'] ?? I18n::locale();
        $phone = trim($extras['phone'] ?? '');
        $ins = $db->prepare(
            "INSERT INTO customers (email, password_hash, name, phone, locale, status, store_id)
             VALUES (?, ?, ?, ?, ?, 'active', ?)"
        );
        $db->beginTransaction();
        try {
            $ins->execute([$email, $hash, trim($name), $phone, $locale, StoreContext::current()->id()]);
            $id = (int)$db->lastInsertId();
            Outbox::record(DomainEvents::CUSTOMER_CREATED, 'customer', $id, [
                'customer_id' => $id,
                'email' => $email,
                'name' => trim($name),
                'locale' => (string)$locale,
                'status' => 'active',
            ]);
            $db->commit();
            return [true, $id, null];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ($e instanceof PDOException && in_array($e->getCode(), ['23000', '23505'], true)) {
                return [false, null, 'email_taken'];
            }
            return [false, null, 'internal_error'];
        }
    }

    // ============================================================
    // Login / Logout
    // ============================================================

    /**
     * Attempt to log in. Returns [success, customer|null, error|null].
     * On success, populates $_SESSION['customer_id'] and regenerates the session id.
     * $requireVerifiedEmail (the storefront sign-in form): an account whose e-mail is not confirmed yet signs in only
     * together with a valid verification token of its own (the link from the mail) and otherwise fails with
     * 'email_unverified' and the customer id, before any session is touched. R18: a sign-up with a password the
     * attacker chose could be signed in at once, and that told whether the address had had an account.
     */
    public static function login(string $email, string $password, bool $requireVerifiedEmail = false, string $verifyToken = ''): array {
        $email = Str::normalizeEmail($email);
        $db = Db::get();
        $stmt = $db->prepare("SELECT * FROM customers WHERE email = ? AND store_id = ?");
        $stmt->execute([$email, StoreContext::current()->id()]);
        $c = $stmt->fetch(PDO::FETCH_ASSOC);
        $passwordValid = password_verify($password, (string)($c['password_hash'] ?? self::DUMMY_PASSWORD_HASH));
        if (!$c || ($c['status'] ?? 'active') !== 'active' || !$passwordValid) {
            return [false, null, 'invalid_credentials'];
        }
        if ($requireVerifiedEmail && empty($c['email_verified_at']) && !self::emailVerificationTokenValid($verifyToken, (int)$c['id'])) {
            return [false, ['id' => (int)$c['id']], 'email_unverified'];
        }
        // Rehash if PHP bumped defaults
        if (password_needs_rehash($c['password_hash'], PASSWORD_BCRYPT, ['cost' => self::BCRYPT_COST])) {
            $new = password_hash($password, PASSWORD_BCRYPT, ['cost' => self::BCRYPT_COST]);
            $db->prepare("UPDATE customers SET password_hash = ? WHERE id = ? AND store_id = ?")
               ->execute([$new, $c['id'], StoreContext::current()->id()]);
            // The session is bound to the stored hash; binding it to the replaced one logs the customer out on the next request.
            $c['password_hash'] = $new;
        }
        // Session setup
        Security::sessionStart();
        if (function_exists('session_regenerate_id')) {
            @session_regenerate_id(true);
        }
        // A pre-login CSRF token (possibly planted together with the session) must not survive authentication.
        Security::rotateCsrfToken();
        self::bindSessionToStore();
        $_SESSION['customer_id'] = (int)$c['id'];
        $_SESSION['customer_email'] = $c['email'];
        $_SESSION['customer_auth_hash'] = hash('sha256', (string)$c['password_hash']);
        $_SESSION['customer_last_seen'] = time();
        try {
            SavedForLater::mergeGuest((int)$c['id']);
        } catch (\Throwable $e) {
            // The guest's "buy later" list must never block signing in.
            Logger::safeWrite('error', 'saved_for_later.merge_failed', ['exception' => get_class($e)]);
        }
        $db->prepare("UPDATE customers SET last_login_at = " . Db::now() . ", updated_at = " . Db::now() . " WHERE id = ? AND store_id = ?")
           ->execute([$c['id'], StoreContext::current()->id()]);
        unset($c['password_hash']);
        return [true, $c, null];
    }

    public static function logout(): void {
        Security::sessionStart();
        self::bindSessionToStore();
        foreach (self::SESSION_AUTH_KEYS as $key) unset($_SESSION[$key]);
        unset($_SESSION['customer_store_logins']);
        // The next person at a shared computer must not inherit the cart, its contact e-mail or a coupon.
        unset($_SESSION['cart'], $_SESSION['cart_email'], $_SESSION['cart_email_at'], $_SESSION['checkout_coupon'], $_SESSION[CheckoutService::DRAFT_KEY], $_SESSION['saved_for_later']);
        if (function_exists('session_regenerate_id')) {
            @session_regenerate_id(true);
        }
        Security::rotateCsrfToken();
    }

    // ============================================================
    // Current customer
    // ============================================================

    public static function current(): ?array {
        Security::sessionStart();
        self::bindSessionToStore();
        $id = (int)($_SESSION['customer_id'] ?? 0);
        $lastSeen = (int)($_SESSION['customer_last_seen'] ?? 0);
        $sessionHash = (string)($_SESSION['customer_auth_hash'] ?? '');
        if ($id <= 0 || $lastSeen < time() - self::SESSION_IDLE_TTL_SECONDS || $sessionHash === '') {
            if ($id > 0) self::logout();
            return null;
        }
        $stmt = Db::get()->prepare("SELECT status, password_hash FROM customers WHERE id = ? AND store_id = ?");
        $stmt->execute([$id, StoreContext::current()->id()]);
        $auth = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$auth || ($auth['status'] ?? '') !== 'active'
            || !hash_equals(hash('sha256', (string)$auth['password_hash']), $sessionHash)) {
            self::logout();
            return null;
        }
        $_SESSION['customer_last_seen'] = time();
        return self::byId($id);
    }

    /**
     * Stores on one host share a PHP session, but accounts are per store. The flat customer_* keys
     * always describe the current store's login; another store's login is parked and restored when
     * the shopper returns, so visiting store B neither logs them out of A nor lends A's login to B.
     */
    private static function bindSessionToStore(): void {
        $store = StoreContext::current()->id();
        $owner = (string)($_SESSION['customer_store_id'] ?? '');
        if ($owner === $store) return;
        // A session from before store binding is validated against the current store by current().
        if ($owner === '') {
            $_SESSION['customer_store_id'] = $store;
            return;
        }
        if (!empty($_SESSION['customer_id'])) {
            $_SESSION['customer_store_logins'][$owner] = array_intersect_key($_SESSION, array_flip(self::SESSION_AUTH_KEYS));
        }
        foreach (self::SESSION_AUTH_KEYS as $key) unset($_SESSION[$key]);
        $parked = $_SESSION['customer_store_logins'][$store] ?? null;
        unset($_SESSION['customer_store_logins'][$store]);
        if (is_array($parked)) {
            foreach (self::SESSION_AUTH_KEYS as $key) if (isset($parked[$key])) $_SESSION[$key] = $parked[$key];
        }
        $_SESSION['customer_store_id'] = $store;
    }

    public static function isLoggedIn(): bool {
        return self::current() !== null;
    }

    public static function byId(int $id): ?array {
        $stmt = Db::get()->prepare(
            "SELECT id, email, name, phone, locale, status, email_verified_at,
                    last_login_at, created_at, updated_at
             FROM customers WHERE id = ? AND store_id = ?"
        );
        $stmt->execute([$id, StoreContext::current()->id()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    // ============================================================
    // Update profile
    // ============================================================

    public static function update(int $id, array $data): bool {
        $allowed = ['name', 'phone', 'locale', 'vat_id', 'vat_country', 'vat_validated_at'];
        $set = [];
        $params = [];
        foreach ($allowed as $k) {
            if (array_key_exists($k, $data)) {
                $set[] = "{$k} = ?";
                $params[] = $data[$k];
            }
        }
        if (!$set) return false;
        $set[] = "updated_at = " . (Db::isSqlite() ? "datetime('now')" : "NOW()");
        $params[] = $id;
        $params[] = StoreContext::current()->id();
        $sql = "UPDATE customers SET " . implode(', ', $set) . " WHERE id = ? AND store_id = ?";
        $db = Db::get();
        $db->beginTransaction();
        try {
            $updated = $db->prepare($sql)->execute($params);
            if ($updated) {
                Outbox::record(DomainEvents::CUSTOMER_UPDATED, 'customer', $id, [
                    'customer_id' => $id,
                    'changed_fields' => array_keys(array_intersect_key($data, array_flip($allowed))),
                ]);
            }
            $db->commit();
            return $updated;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /** Re-authentication for sensitive account actions (password change, account erasure). */
    public static function passwordMatches(int $id, string $password): bool {
        $stmt = Db::get()->prepare("SELECT password_hash FROM customers WHERE id = ? AND store_id = ?");
        $stmt->execute([$id, StoreContext::current()->id()]);
        $hash = $stmt->fetchColumn();
        return is_string($hash) && $hash !== '' && password_verify($password, $hash);
    }

    public static function changePassword(int $id, string $currentPassword, string $newPassword): array {
        if (strlen($newPassword) < self::MIN_PASSWORD_LEN) {
            return [false, 'weak_password'];
        }
        if (!self::passwordMatches($id, $currentPassword)) {
            return [false, 'invalid_current_password'];
        }
        $newHash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => self::BCRYPT_COST]);
        Db::get()->prepare("UPDATE customers SET password_hash = ? WHERE id = ? AND store_id = ?")
                 ->execute([$newHash, $id, StoreContext::current()->id()]);
        // A reset link mailed before the change (possibly to an attacker reading the mailbox) must not undo it.
        Db::get()->prepare("DELETE FROM password_reset_tokens WHERE customer_id = ?")->execute([$id]);
        Security::sessionStart();
        if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
        $_SESSION['customer_auth_hash'] = hash('sha256', $newHash);
        $_SESSION['customer_last_seen'] = time();
        return [true, null];
    }

    // ============================================================
    // Password reset
    // ============================================================

    /**
     * Start password reset. Generates a one-time token (1h expiry).
     * Returns the token string (caller must send via MailService).
     * Returns null if email does not match an active account — caller should
     * still display a generic success message to avoid enumeration.
     */
    public static function startPasswordReset(string $email): ?string {
        $email = Str::normalizeEmail($email);
        $db = Db::get();
        $stmt = $db->prepare("SELECT id FROM customers WHERE email = ? AND store_id = ? AND status = 'active'");
        $stmt->execute([$email, StoreContext::current()->id()]);
        $cid = (int)$stmt->fetchColumn();
        if ($cid <= 0) return null;
        $token = bin2hex(random_bytes(32));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + self::RESET_TOKEN_TTL_SECONDS);
        // Store only the SHA-256 hash; the plaintext token lives solely in the
        // emailed reset URL. A DB leak then cannot be used to hijack resets.
        $tokenHash = hash('sha256', $token);
        $now = gmdate('Y-m-d H:i:s');
        $db->beginTransaction();
        try {
            // Anyone can request a reset for any address: a new request must not cancel the link the owner
            // already has. Earlier links stay valid until they expire or one of them is used.
            $db->prepare("DELETE FROM password_reset_tokens WHERE customer_id = ? AND (used_at IS NOT NULL OR expires_at <= ?)")
               ->execute([$cid, $now]);
            $active = $db->prepare("SELECT COUNT(*) FROM password_reset_tokens WHERE customer_id = ?");
            $active->execute([$cid]);
            if ((int)$active->fetchColumn() >= self::MAX_ACTIVE_RESET_TOKENS) {
                $db->commit();
                return null;
            }
            $db->prepare(
                "INSERT INTO password_reset_tokens (customer_id, token, expires_at)
                 VALUES (?, ?, ?)"
            )->execute([$cid, $tokenHash, $expiresAt]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            Logger::exception('customer.password_reset_token_failed', $e, ['customer_id' => $cid]);
            return null;
        }
        return $token;
    }

    /**
     * Forgot-password form: requestPasswordReset() under a per-recipient throttle (3 reset mails an hour) that is
     * independent of the client IP. It is scoped to the store (accounts are) and only a mail actually sent to an
     * account counts, so requests for an address without an account here never block its owner's reset.
     * Outcome: throttled or requestPasswordReset()'s outcome.
     */
    public static function forgotPassword(string $email, string $locale, array $cfg): string {
        $recipientKey = 'account_forgot_recipient_' . StoreContext::current()->id() . '|' . hash('sha256', Str::normalizeEmail($email));
        if (!Security::rateLimitAllows($recipientKey, 3, 3600, false)) return 'throttled';
        $outcome = self::requestPasswordReset($email, $locale, $cfg);
        if ($outcome === 'sent') Security::rateLimitRecord($recipientKey, false);
        return $outcome;
    }

    /**
     * Forgot-password request. Callers show one generic result whatever happens;
     * the outcome (sent|logged|unknown|unavailable|failed) is only for logs and tests.
     */
    public static function requestPasswordReset(string $email, string $locale, array $cfg): string {
        try {
            // A store on its own domain resolves the store (and so the token) by host: the link must use that host.
            $baseUrl = Security::storeAppUrl(Security::appUrl($cfg), StoreContext::current()->config());
        } catch (RuntimeException $e) {
            // Never fall back to the Host header (reset-link poisoning): fail closed, but visibly.
            Logger::error('password_reset.app_url_invalid', ['message' => $e->getMessage()]);
            return 'unavailable';
        }
        $token = self::startPasswordReset($email);
        if ($token === null) return 'unknown';
        // Keep the store prefix: tokens are store-scoped, so the link must reopen the same store.
        $resetUrl = $baseUrl . Template::seoPath(Template::storeUrl('/account.php?p=reset&token=' . rawurlencode($token)));
        $mail = MailService::send('account_password_reset', $email, $locale, [
            'customer_name' => $email,
            'reset_url'     => $resetUrl,
            'expires_in'    => '1',
        ]);
        if (($mail['status'] ?? '') !== 'sent') {
            Logger::error('password_reset.mail_not_sent', ['status' => $mail['status'] ?? '', 'error' => $mail['error'] ?? '']);
            return 'failed';
        }
        // R26: only written to the log (the log provider), it reached nobody: not 'sent' (that counts against the
        // recipient's reset budget, and the account offer says the link was sent).
        return MailService::logged($mail) ? 'logged' : 'sent';
    }

    /**
     * Issues a verification token for an unverified active customer. R19: earlier links stay valid until they expire or
     * one is used (a sign-in attempt re-sends the link, and dropping the first one made the link from the first mail
     * fail); only the newest MAX_ACTIVE_EMAIL_VERIFY_TOKENS stay.
     */
    public static function startEmailVerification(int $customerId): ?string {
        $db = Db::get();
        $stmt = $db->prepare("SELECT email, email_verified_at FROM customers WHERE id = ? AND store_id = ? AND status = 'active'");
        $stmt->execute([$customerId, StoreContext::current()->id()]);
        $c = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$c || !empty($c['email_verified_at'])) return null;
        $token = bin2hex(random_bytes(32));
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM customer_email_verifications WHERE customer_id = ? AND used_at IS NULL AND expires_at <= ?')
               ->execute([$customerId, gmdate('Y-m-d H:i:s')]);
            $live = $db->prepare('SELECT id FROM customer_email_verifications WHERE customer_id = ? AND used_at IS NULL ORDER BY id DESC');
            $live->execute([$customerId]);
            $older = array_slice(array_map('intval', $live->fetchAll(PDO::FETCH_COLUMN)), self::MAX_ACTIVE_EMAIL_VERIFY_TOKENS - 1);
            if ($older !== []) {
                $db->prepare('DELETE FROM customer_email_verifications WHERE id IN (' . implode(',', array_fill(0, count($older), '?')) . ')')->execute($older);
            }
            $db->prepare('INSERT INTO customer_email_verifications (customer_id, email, token_hash, expires_at) VALUES (?, ?, ?, ?)')
               ->execute([$customerId, (string)$c['email'], hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + self::EMAIL_VERIFY_TTL_SECONDS)]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            Logger::error('email_verification.start_failed', ['customer_id' => $customerId, 'message' => $e->getMessage()]);
            return null;
        }
        return $token;
    }

    /**
     * Sends (or re-sends) the verification e-mail. Outcome: sent|logged|verified|unknown|throttled|unavailable|failed.
     * Re-sends are throttled per customer so the address cannot be mail-bombed through the account.
     */
    public static function requestEmailVerification(int $customerId, string $locale, array $cfg): string {
        $customer = self::byId($customerId);
        if (!$customer || ($customer['status'] ?? '') !== 'active') return 'unknown';
        if (!empty($customer['email_verified_at'])) return 'verified';
        if (!Security::rateLimit('account_email_verify_' . $customerId, 3, 3600, false)) return 'throttled';
        try {
            $baseUrl = Security::storeAppUrl(Security::appUrl($cfg), StoreContext::current()->config());
        } catch (RuntimeException $e) {
            Logger::error('email_verification.app_url_invalid', ['message' => $e->getMessage()]);
            return 'unavailable';
        }
        $token = self::startEmailVerification($customerId);
        if ($token === null) return 'failed';
        $url = $baseUrl . Template::seoPath(Template::storeUrl('/account.php?p=verify_email&token=' . rawurlencode($token)));
        $mail = MailService::send('account_email_verification', (string)$customer['email'], $locale, [
            'customer_name' => (string)(($customer['name'] ?? '') ?: $customer['email']),
            'verify_url'    => $url,
            'expires_in'    => (string)intdiv(self::EMAIL_VERIFY_TTL_SECONDS, 3600),
        ]);
        if (($mail['status'] ?? '') !== 'sent') {
            Logger::error('email_verification.mail_not_sent', ['status' => $mail['status'] ?? '', 'error' => $mail['error'] ?? '']);
            return 'failed';
        }
        // R26: only written to the log, it reached nobody: the account page does not say it was sent.
        return MailService::logged($mail) ? 'logged' : 'sent';
    }

    /**
     * Guest orders of this store placed with the customer's e-mail join the account, so they appear under My orders.
     * Call only once the same person has proven both the address and the account (verification link used while
     * authenticated as that account, guest-order claim link that sets the password): a sign-up with someone else's
     * e-mail must not see their orders. Returns the number of orders attached.
     */
    public static function attachGuestOrders(int $customerId): int {
        $db = Db::get();
        $store = StoreContext::current()->id();
        $email = $db->prepare('SELECT email FROM customers WHERE id = ? AND store_id = ? AND email_verified_at IS NOT NULL');
        $email->execute([$customerId, $store]);
        $email = Str::normalizeEmail((string)$email->fetchColumn());
        if ($email === '') return 0;
        $attach = $db->prepare('UPDATE orders SET customer_id = ?, updated_at = ' . Db::now() . ' WHERE store_id = ? AND customer_id IS NULL AND LOWER(TRIM(customer_email)) = ?');
        $attach->execute([$customerId, $store, $email]);
        return $attach->rowCount();
    }

    /**
     * Consumes a verification token once; it only verifies the address it was issued for. Returns the customer ID.
     * R14 #1: the link proves the mailbox, not who chose the password — anyone can sign up with someone else's e-mail.
     * $customerId is the account the caller has authenticated (signed-in session or password just checked), and the
     * token must belong to it: the mailbox owner clicking a link for an account they cannot sign in to verifies nothing
     * and hands over no guest orders.
     */
    /** An unused, fresh verification token of this account (checked, not consumed: verifyEmail() does that). */
    private static function emailVerificationTokenValid(string $token, int $customerId): bool {
        if (!preg_match('/^[a-f0-9]{64}$/', $token) || $customerId <= 0) return false;
        $find = Db::get()->prepare("SELECT 1 FROM customer_email_verifications v
            JOIN customers c ON c.id = v.customer_id
            WHERE v.token_hash = ? AND v.used_at IS NULL AND v.expires_at > ? AND c.store_id = ? AND c.email = v.email AND v.customer_id = ?");
        $find->execute([hash('sha256', $token), gmdate('Y-m-d H:i:s'), StoreContext::current()->id(), $customerId]);
        return $find->fetchColumn() !== false;
    }

    /** $firstTime: whether this link confirmed the address (R20: a further link of a confirmed account changes nothing). */
    public static function verifyEmail(string $token, int $customerId, bool &$firstTime = false): ?int {
        $firstTime = false;
        if (!preg_match('/^[a-f0-9]{64}$/', $token) || $customerId <= 0) return null;
        $db = Db::get();
        $hash = hash('sha256', $token);
        $now = gmdate('Y-m-d H:i:s');
        $db->beginTransaction();
        try {
            $find = $db->prepare("SELECT v.customer_id FROM customer_email_verifications v
                JOIN customers c ON c.id = v.customer_id
                WHERE v.token_hash = ? AND v.used_at IS NULL AND v.expires_at > ? AND c.store_id = ? AND c.email = v.email AND c.status = 'active' AND v.customer_id = ?");
            $find->execute([$hash, $now, StoreContext::current()->id(), $customerId]);
            $cid = (int)$find->fetchColumn();
            $consume = $db->prepare('UPDATE customer_email_verifications SET used_at = ? WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?');
            if ($cid <= 0 || !$consume->execute([$now, $hash, $now]) || $consume->rowCount() !== 1) {
                $db->rollBack();
                return null;
            }
            $verify = $db->prepare('UPDATE customers SET email_verified_at = ?, updated_at = ' . Db::now() . ' WHERE id = ? AND store_id = ? AND email_verified_at IS NULL');
            $verify->execute([$now, $cid, StoreContext::current()->id()]);
            $firstTime = $verify->rowCount() === 1;
            self::attachGuestOrders($cid);
            $db->commit();
            return $cid;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            Logger::error('email_verification.verify_failed', ['message' => $e->getMessage()]);
            return null;
        }
    }

    public static function verifyResetToken(string $token): ?int {
        $stmt = Db::get()->prepare(
            "SELECT prt.customer_id, prt.expires_at, prt.used_at
             FROM password_reset_tokens prt
             JOIN customers c ON c.id = prt.customer_id
             WHERE prt.token = ? AND c.store_id = ?"
        );
        $stmt->execute([hash('sha256', $token), StoreContext::current()->id()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        if (!empty($row['used_at'])) return null;
        if (strtotime($row['expires_at'] . ' UTC') <= time()) return null;
        return (int)$row['customer_id'];
    }

    public static function completePasswordReset(string $token, string $newPassword): array {
        if (strlen($newPassword) < self::MIN_PASSWORD_LEN) {
            return [false, 'weak_password'];
        }
        $db = Db::get();
        $tokenHash = hash('sha256', $token);
        $now = gmdate('Y-m-d H:i:s');
        $hash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => self::BCRYPT_COST]);
        $db->beginTransaction();
        try {
            $find = $db->prepare(
                "SELECT prt.customer_id FROM password_reset_tokens prt
                 JOIN customers c ON c.id = prt.customer_id
                 WHERE prt.token = ? AND c.store_id = ? AND prt.used_at IS NULL AND prt.expires_at > ?"
            );
            $find->execute([$tokenHash, StoreContext::current()->id(), $now]);
            $cid = (int)$find->fetchColumn();
            if ($cid <= 0) {
                $db->rollBack();
                return [false, 'invalid_or_expired_token'];
            }
            $consume = $db->prepare(
                "UPDATE password_reset_tokens SET used_at = " .
                (Db::isSqlite() ? "datetime('now')" : "NOW()") .
                " WHERE token = ? AND used_at IS NULL AND expires_at > ?"
            );
            $consume->execute([$tokenHash, $now]);
            if ($consume->rowCount() !== 1) {
                $db->rollBack();
                return [false, 'invalid_or_expired_token'];
            }
            // The reset link came by e-mail: it proves the address, so an account never confirmed (it cannot sign in) is now.
            $db->prepare("UPDATE customers SET password_hash = ?, email_verified_at = COALESCE(email_verified_at, ?) WHERE id = ? AND store_id = ?")
               ->execute([$hash, $now, $cid, StoreContext::current()->id()]);
            // The password is set: every other open reset link of the account dies with it.
            $db->prepare("DELETE FROM password_reset_tokens WHERE customer_id = ? AND used_at IS NULL")->execute([$cid]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            Logger::exception('customer.password_reset_failed', $e, ['customer_id' => $cid ?? null]);
            return [false, 'internal_error'];
        }
        return [true, null];
    }

    // ============================================================
    // Addresses
    // ============================================================

    public static function addresses(int $customerId, ?string $type = null): array {
        $sql = "SELECT * FROM customer_addresses WHERE customer_id = ?";
        $params = [$customerId];
        if ($type !== null) {
            $sql .= " AND type = ?";
            $params[] = $type;
        }
        $sql .= " ORDER BY is_default DESC, id DESC";
        $stmt = Db::get()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function defaultAddress(int $customerId, string $type = 'shipping'): ?array {
        $stmt = Db::get()->prepare(
            "SELECT * FROM customer_addresses
             WHERE customer_id = ? AND type = ?
             ORDER BY is_default DESC, id DESC LIMIT 1"
        );
        $stmt->execute([$customerId, $type]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Account address check: field => error message key. Name, street, city and ZIP are required and the
     * country must be one the shop delivers to (the checkout's country list); a billing address any billing country.
     * @return array<string,string>
     */
    public static function addressErrors(array $address): array {
        // R36 (low): text that is not UTF-8 failed the save on MySQL with a 500 ("Incorrect string value").
        $errors = self::invalidTextErrors($address, ['name', 'company', 'ico', 'dic', 'vat_id', 'street', 'city', 'zip', 'country', 'phone']);
        foreach (['name', 'street', 'city', 'zip', 'country'] as $field) {
            if (isset($errors[$field])) continue;
            // R58 (review round 23, low N2): a field of invisible characters alone (U+200B, U+3164, a combining mark) is empty.
            if (Security::typedText(Security::str($address[$field] ?? '')) === '') $errors[$field] = 'account.err_address_required';
        }
        // R58 (low N2): a Slovak or Czech postcode is five digits ("811 01"); other countries' are not checked.
        if (!isset($errors['zip']) && !isset($errors['country'])
            && OrderAddress::postcode(Security::str($address['zip'] ?? ''), Security::str($address['country'] ?? '')) === null) $errors['zip'] = 'account.err_address_zip';
        // R31: a billing address may be in any country the buyer is registered in, not only where the shop delivers.
        $countries = ($address['type'] ?? null) === 'billing' ? ShippingService::billingCountries() : ShippingService::destinationCountries();
        if (!isset($errors['country']) && !isset($countries[strtoupper((string)$address['country'])])) {
            $errors['country'] = 'account.err_address_country';
        }
        // R34: IČO and DIČ as the checkout accepts them (a longer value failed the VARCHAR(40) columns with a 500 on MySQL).
        foreach (self::ADDRESS_COMPANY_IDS as $column) {
            $id = self::normalizedCompanyId($address[$column] ?? '');
            if (!isset($errors[$column]) && $id !== '' && !preg_match('/^[A-Z0-9][A-Z0-9\/-]{1,19}$/', $id)) $errors[$column] = 'account.err_address_company_id';
        }
        // R35 (low): the VAT ID as the checkout accepts it (it was stored as typed), the text fields within their column
        // (VARCHAR(191) on MySQL: a longer company, name or street failed the save with a 500).
        $vatId = self::normalizedVatId($address['vat_id'] ?? '');
        if (!isset($errors['vat_id']) && $vatId !== '' && !preg_match('/^[A-Z]{2}[A-Z0-9+*]{6,14}$/', $vatId)) $errors['vat_id'] = 'account.err_address_vat_id';
        foreach (['name', 'company', 'vat_id', 'street', 'city', 'zip', 'phone'] as $field) {
            if (!isset($errors[$field]) && mb_strlen(trim(Security::str($address[$field] ?? ''))) > self::ADDRESS_FIELD_MAX) $errors[$field] = 'account.err_address_too_long';
        }
        return $errors;
    }

    public static function addAddress(int $customerId, array $data): int {
        $type = in_array($data['type'] ?? null, ['shipping', 'billing'], true) ? $data['type'] : 'shipping';
        $isDefault = !empty($data['is_default']) ? 1 : 0;
        $db = Db::get();
        if ($isDefault) {
            $db->prepare("UPDATE customer_addresses SET is_default = 0
                           WHERE customer_id = ? AND type = ?")
               ->execute([$customerId, $type]);
        }
        // R33: the company's IČO and DIČ are kept too (columns of migration 20261112100000; skipped before it runs).
        $ids = array_values(array_filter(self::ADDRESS_COMPANY_IDS, static fn(string $c): bool => Db::hasColumn('customer_addresses', $c)));
        $ins = $db->prepare(
            "INSERT INTO customer_addresses
             (customer_id, type, is_default, name, company, vat_id, street, city, zip, country, phone" . implode('', array_map(static fn(string $c): string => ", {$c}", $ids)) . ")
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?" . str_repeat(', ?', count($ids)) . ")"
        );
        $ins->execute(array_merge([
            $customerId, $type, $isDefault,
            Security::typedText(Security::str($data['name'] ?? '')),
            Security::typedText(Security::str($data['company'] ?? '')),
            self::normalizedVatId($data['vat_id'] ?? ''),
            Security::typedText(Security::str($data['street'] ?? '')),
            Security::typedText(Security::str($data['city'] ?? '')),
            self::addressZip($data['zip'] ?? '', $data['country'] ?? ''),
            strtoupper(trim(Security::str($data['country'] ?? ''))),
            trim(Security::str($data['phone'] ?? '')),
        ], array_map(static fn(string $c): string => self::normalizedCompanyId($data[$c] ?? ''), $ids)));
        return (int)$db->lastInsertId();
    }

    /**
     * R36 (low): profile check, field => error message key. A name or phone over its column (VARCHAR(191) on MySQL) or
     * not UTF-8 failed the save with a 500; now the field says what is wrong and nothing is saved.
     * @return array<string,string>
     */
    public static function profileErrors(array $profile): array {
        $errors = self::invalidTextErrors($profile, ['name', 'phone']);
        // R57 (review round 22, low): a name of invisible or combining characters alone, as the checkout refuses it.
        $name = Security::str($profile['name'] ?? '');
        if (!isset($errors['name']) && trim($name) !== '' && Security::typedText($name) === '') $errors['name'] = 'account.err_invalid_text';
        foreach (['name', 'phone'] as $field) {
            if (!isset($errors[$field]) && mb_strlen(trim(Security::str($profile[$field] ?? ''))) > self::ADDRESS_FIELD_MAX) $errors[$field] = 'account.err_address_too_long';
        }
        return $errors;
    }

    /**
     * @return array<string,string> fields that are not UTF-8 single-line text (no control characters). R49 (low): nor the
     * bidi embedding, override and isolate controls (U+202A–U+202E, U+2066–U+2069) that turn the text around wherever it is shown.
     */
    private static function invalidTextErrors(array $values, array $fields): array {
        $errors = [];
        foreach ($fields as $field) {
            $value = Security::str($values[$field] ?? '');
            // R55 (review round 20, low): and the directional marks U+200E, U+200F and U+061C the checkout strips (Security::plainText()).
            if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{Cc}\p{Zl}\p{Zp}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $value)) $errors[$field] = 'account.err_invalid_text';
        }
        return $errors;
    }

    /** R33: the buyer company's IDs a saved address keeps besides company and vat_id. */
    private const ADDRESS_COMPANY_IDS = ['ico', 'dic'];

    /** Characters an address text column holds (MigrationSql::short(): VARCHAR(191) on MySQL). */
    private const ADDRESS_FIELD_MAX = 191;

    /** An EU VAT ID as the checkout stores it: without spaces, dots and dashes, upper case. */
    private static function normalizedVatId(mixed $value): string {
        return strtoupper((string)preg_replace('/[\s.-]+/', '', Security::str($value)));
    }

    /** R58: a postcode as stored, trimmed, a Slovak or Czech one as its five digits (OrderAddress::postcode()). */
    private static function addressZip(mixed $zip, mixed $country): string {
        $zip = Security::typedText(Security::str($zip));
        return OrderAddress::postcode($zip, Security::str($country)) ?? $zip;
    }

    private static function addressCountry(int $customerId, int $addressId): string {
        $stmt = Db::get()->prepare('SELECT country FROM customer_addresses WHERE id = ? AND customer_id = ?');
        $stmt->execute([$addressId, $customerId]);
        return (string)$stmt->fetchColumn();
    }

    /** An IČO or DIČ as the checkout stores it: without spaces, upper case. */
    private static function normalizedCompanyId(mixed $value): string {
        return strtoupper((string)preg_replace('/\s+/', '', Security::str($value)));
    }

    public static function updateAddress(int $customerId, int $addressId, array $data): bool {
        // Ownership check
        $stmt = Db::get()->prepare(
            "SELECT type FROM customer_addresses WHERE id = ? AND customer_id = ?"
        );
        $stmt->execute([$addressId, $customerId]);
        $existingType = $stmt->fetchColumn();
        if ($existingType === false) return false;
        $type = in_array($data['type'] ?? null, ['shipping', 'billing'], true) ? $data['type'] : (string)$existingType;
        $isDefault = array_key_exists('is_default', $data) ? (!empty($data['is_default']) ? 1 : 0) : null;
        $db = Db::get();
        if ($isDefault === 1) {
            $db->prepare("UPDATE customer_addresses SET is_default = 0
                           WHERE customer_id = ? AND type = ? AND id <> ?")
               ->execute([$customerId, $type, $addressId]);
        }
        $fields = [];
        $params = [];
        $ids = array_values(array_filter(self::ADDRESS_COMPANY_IDS, static fn(string $c): bool => Db::hasColumn('customer_addresses', $c)));
        foreach (['name','company','vat_id','street','city','zip','country','phone', ...$ids] as $k) {
            if (array_key_exists($k, $data)) {
                $fields[] = "{$k} = ?";
                $params[] = match (true) {
                    $k === 'country' => strtoupper(trim(Security::str($data[$k]))),
                    $k === 'vat_id' => self::normalizedVatId($data[$k]), // R35: as the checkout stores it
                    in_array($k, self::ADDRESS_COMPANY_IDS, true) => self::normalizedCompanyId($data[$k]), // R34: as a new address
                    $k === 'zip' => self::addressZip($data[$k], $data['country'] ?? self::addressCountry($customerId, $addressId)),
                    in_array($k, ['name', 'company', 'street', 'city'], true) => Security::typedText(Security::str($data[$k])), // R58: as a new address
                    default => trim(Security::str($data[$k])),
                };
            }
        }
        $fields[] = "type = ?"; $params[] = $type;
        if ($isDefault !== null) { $fields[] = "is_default = ?"; $params[] = $isDefault; }
        $fields[] = "updated_at = " . (Db::isSqlite() ? "datetime('now')" : "NOW()");
        $params[] = $addressId;
        $params[] = $customerId;
        $sql = "UPDATE customer_addresses SET " . implode(', ', $fields)
             . " WHERE id = ? AND customer_id = ?";
        return $db->prepare($sql)->execute($params);
    }

    /**
     * Account address edit: the posted fields over the stored address, checked like a new one (addressErrors, plus a
     * known type) before anything is saved. [] = saved, field => error key = refused, null = not this customer's address.
     * @return array<string,string>|null
     */
    public static function updateCheckedAddress(int $customerId, int $addressId, array $posted): ?array {
        $existing = null;
        foreach (self::addresses($customerId) as $row) if ((int)$row['id'] === $addressId) $existing = $row;
        if ($existing === null) return null;
        $changes = [];
        foreach (['type', 'name', 'company', 'vat_id', 'street', 'city', 'zip', 'country', 'phone', ...self::ADDRESS_COMPANY_IDS] as $field) {
            if (array_key_exists($field, $posted)) $changes[$field] = trim(Security::str($posted[$field]), ' ');
        }
        if (isset($changes['country'])) $changes['country'] = strtoupper($changes['country']);
        if (array_key_exists('is_default', $posted)) $changes['is_default'] = !empty($posted['is_default']);
        $errors = self::addressErrors($changes + $existing);
        if (isset($changes['type']) && !in_array($changes['type'], ['shipping', 'billing'], true)) $errors['type'] = 'account.err_address_invalid';
        if ($errors === []) self::updateAddress($customerId, $addressId, $changes);
        return $errors;
    }

    public static function deleteAddress(int $customerId, int $addressId): bool {
        $stmt = Db::get()->prepare(
            "DELETE FROM customer_addresses WHERE id = ? AND customer_id = ?"
        );
        return $stmt->execute([$addressId, $customerId]) && $stmt->rowCount() > 0;
    }

    // ============================================================
    // Order history
    // ============================================================

    public static function orders(int $customerId, int $limit = 50, int $offset = 0): array {
        $stmt = Db::get()->prepare(
            "SELECT id, order_number, status, payment_status, total, currency,
                    tracking_number, carrier, created_at, delivered_at
             FROM orders
             WHERE customer_id = ? AND store_id = ?
             ORDER BY id DESC
             LIMIT ? OFFSET ?"
        );
        $stmt->execute([$customerId, StoreContext::current()->id(), $limit, $offset]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function orderCount(int $customerId): int {
        $stmt = Db::get()->prepare("SELECT COUNT(*) FROM orders WHERE customer_id = ? AND store_id = ?");
        $stmt->execute([$customerId, StoreContext::current()->id()]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Fetch a single order scoped to this customer. Returns null if order
     * belongs to another customer (or is guest-owned).
     */
    public static function order(int $customerId, int $orderId): ?array {
        $stmt = Db::get()->prepare(
            "SELECT * FROM orders WHERE id = ? AND customer_id = ? AND store_id = ?"
        );
        $stmt->execute([$orderId, $customerId, StoreContext::current()->id()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Line items of an order owned by this customer in the current store; [] for any other order. */
    public static function orderItems(int $customerId, int $orderId): array {
        $stmt = Db::get()->prepare(
            "SELECT oi.id, oi.product_id, oi.variant_id, oi.sku, oi.name, oi.quantity, oi.unit_price, oi.total
             FROM order_items oi JOIN orders o ON o.id = oi.order_id
             WHERE oi.order_id = ? AND o.customer_id = ? AND o.store_id = ?
             ORDER BY oi.id ASC"
        );
        $stmt->execute([$orderId, $customerId, StoreContext::current()->id()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ============================================================
    // B2B commercial profile
    // ============================================================

    public static function commerceProfile(?int $customerId): ?array {
        if ($customerId === null || $customerId <= 0) return null;
        try {
            $stmt = Db::get()->prepare("SELECT
                    c.id AS customer_id, c.customer_group_id, c.company_id,
                    cg.code AS customer_group_code, cg.discount_bps,
                    co.code AS company_code, co.legal_name, co.registration_number, co.vat_id, co.vat_country,
                    co.vat_validated_at, co.approval_status, co.credit_limit,
                    co.payment_terms_days, co.invoice_purchase, co.active AS company_active
                FROM customers c
                LEFT JOIN customer_groups cg ON cg.id = c.customer_group_id AND cg.store_id = c.store_id AND cg.active = 1
                LEFT JOIN companies co ON co.id = c.company_id AND co.store_id = c.store_id
                WHERE c.id = :id AND c.store_id = :store");
            $stmt->execute([':id' => $customerId, ':store' => StoreContext::current()->id()]);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (PDOException $e) {
            return null;
        }
    }

    /** An approved, active company account buys as a business; everyone else (guests included) is a consumer. */
    public static function isBusinessBuyer(?int $customerId): bool {
        $profile = self::commerceProfile($customerId);
        return $profile !== null && (int)($profile['company_id'] ?? 0) > 0 && !empty($profile['company_active'])
            && ($profile['approval_status'] ?? '') === 'approved';
    }

    public static function canInvoicePurchase(int $customerId, int $amount): bool {
        if ($amount < 0) return false;
        $profile = self::commerceProfile($customerId);
        if (!$profile
            || empty($profile['company_active'])
            || ($profile['approval_status'] ?? '') !== 'approved'
            || empty($profile['invoice_purchase'])
            || (int)($profile['payment_terms_days'] ?? 0) <= 0) {
            return false;
        }

        $creditLimit = max(0, (int)($profile['credit_limit'] ?? 0));
        if ($creditLimit === 0) return true;
        return self::companyOpenTotal((int)$profile['company_id']) + $amount <= $creditLimit;
    }

    /** Credit the customer's company has left for purchases on invoice (cents), or null when it buys on invoice without a limit or not at all. */
    public static function invoiceCreditLeft(int $customerId): ?int {
        if (!self::canInvoicePurchase($customerId, 0)) return null;
        $profile = (array)self::commerceProfile($customerId);
        $creditLimit = max(0, (int)($profile['credit_limit'] ?? 0));
        return $creditLimit === 0 ? null : max(0, $creditLimit - self::companyOpenTotal((int)$profile['company_id']));
    }

    /**
     * R50: the credit limit again inside the order transaction, under the company's row lock, so concurrent orders on
     * invoice of one company cannot together pass the limit (the payment offer checked each against the old total).
     * SQLite orders are already serialised by the checkout lock file.
     */
    public static function assertInvoiceCredit(int $customerId, int $amount, int $lockedCompany = 0): void {
        $profile = self::commerceProfile($customerId);
        $companyId = (int)($profile['company_id'] ?? 0);
        if ($companyId <= 0) return;
        $db = Db::get();
        $locking = !Db::isSqlite();
        $stmt = $db->prepare('SELECT credit_limit FROM companies WHERE id = :id AND store_id = :store' . ($locking ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $companyId, ':store' => StoreContext::current()->id()]);
        $creditLimit = max(0, (int)$stmt->fetchColumn());
        // Locked before the transaction's first plain read (lockInvoiceCredit()), its snapshot holds every order committed
        // under the company's lock: a plain read suffices. Otherwise the orders are read with a locking read.
        if ($creditLimit > 0 && self::companyOpenTotal($companyId, $locking && $lockedCompany !== $companyId) + $amount > $creditLimit) {
            throw new CreditLimitExceededException("Order exceeds the credit limit of company {$companyId}");
        }
    }

    /** The company whose credit an order on invoice of this customer uses (0: none). A plain read, before the order transaction. */
    public static function invoiceCreditCompany(int $customerId): int {
        if (Db::isSqlite()) return 0;
        $stmt = Db::get()->prepare('SELECT company_id FROM customers WHERE id = :id AND store_id = :store');
        $stmt->execute([':id' => $customerId, ':store' => StoreContext::current()->id()]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * R53 (review round 53, low): the company's row lock taken as the first statement of an order transaction on MySQL,
     * before any plain read. All the company's orders on invoice are placed under that lock, and InnoDB
     * takes a transaction's snapshot at its first plain read, so assertInvoiceCredit(..., $companyId) reads the open total
     * without a locking read. That locking read (idx_ord_customer, REPEATABLE READ) also locked the index gaps next to the
     * members' orders: a guest order or one of the newest customer waited for the B2B order to commit.
     */
    public static function lockInvoiceCredit(int $companyId): void {
        if ($companyId <= 0 || Db::isSqlite()) return;
        Db::get()->prepare('SELECT id FROM companies WHERE id = :id AND store_id = :store FOR UPDATE')
            ->execute([':id' => $companyId, ':store' => StoreContext::current()->id()]);
    }

    /**
     * Total of the company members' orders in this store that are neither cancelled nor paid (credit exposure).
     * Only unpaid payments count: a paid order stays paid when part of it is refunded or disputed. $locking reads the
     * latest committed orders (a MySQL locking read), not the transaction's older snapshot.
     * R51 (review round 51, low): the members are read first (idx_customers_store_company, no lock) and only their
     * orders are locked, through idx_ord_customer. A locking join locked every customer row it scanned — every customer
     * of the store when MySQL chose a scan — so the orders on invoice of all other companies waited on one.
     */
    public static function companyOpenTotal(int $companyId, bool $locking = false): int {
        $db = Db::get();
        $store = StoreContext::current()->id();
        $members = $db->prepare('SELECT id FROM customers' . Db::forceIndex('customers', 'idx_customers_store_company', $db) . ' WHERE store_id = ? AND company_id = ?');
        $members->execute([$store, $companyId]);
        $total = 0;
        foreach (array_chunk(array_map('intval', $members->fetchAll(PDO::FETCH_COLUMN)), 500) as $ids) {
            // R72 (review round 31, medium 4): a returned or refunded order owes nothing (its invoice is credited; was: it
            // held the limit for good), and the shipped part of an order whose rest was cancelled before payment stays owed
            // (was: left out with the cancelled order, so the company went over its limit).
            $uncharged = "(SELECT SUM(u.amount) FROM payment_transactions u WHERE u.order_id = o.id AND u.store_id = o.store_id AND u.status = '" . PaymentService::UNCHARGED . "')";
            // R73 (review round 31, medium 4): less the returns credited on the unpaid invoice (InvoiceService::credit(),
            // ManualRefundPayout::RECEIVABLE_REFERENCE). Was: a fully returned order held its whole total against the limit.
            $credited = "(SELECT SUM(r.amount) FROM order_refunds r WHERE r.order_id = o.id AND r.store_id = o.store_id AND r.status = 'succeeded'
                AND r.payment_reference = '" . ManualRefundPayout::RECEIVABLE_REFERENCE . "')";
            $stmt = $db->prepare("SELECT COALESCE(SUM(o.total - COALESCE({$uncharged}, 0) - COALESCE({$credited}, 0)), 0) FROM orders o" . Db::forceIndex('orders', 'idx_ord_customer', $db)
                . ' WHERE o.customer_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ") AND o.store_id = ?
                  AND ((o.status NOT IN ('cancelled', 'returned', 'refunded') AND COALESCE(o.payment_status, 'pending') IN ('pending', 'authorized'))
                    OR (o.status = 'cancelled' AND o.payment_status = 'cancelled' AND {$uncharged} > 0))"
                . (self::$excludedOrder !== null ? ' AND o.id <> ?' : '') . ($locking ? ' FOR UPDATE' : ''));
            $stmt->execute([...$ids, $store, ...(self::$excludedOrder !== null ? [self::$excludedOrder] : [])]);
            $total += (int)$stmt->fetchColumn();
        }
        return $total;
    }

    private static ?int $excludedOrder = null;

    /**
     * $fn() with order $orderId left out of companyOpenTotal(). R53 (low): pricing an admin edit of an order on invoice
     * offered "invoice" only if the company's open total, which still held the order's old total, plus its new total
     * fitted the limit: a 600 € order raised to 700 € on a 1000 € limit was refused (1300 €).
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function excludingOrder(int $orderId, callable $fn): mixed {
        $previous = self::$excludedOrder;
        self::$excludedOrder = $orderId;
        try {
            return $fn();
        } finally {
            self::$excludedOrder = $previous;
        }
    }

    // ============================================================
    // Admin customer management
    // ============================================================

    /** Account statuses an admin may toggle between (terminal 'anonymized' excluded). */
    public const ADMIN_STATUSES = ['active', 'blocked'];

    /**
     * List customers for the admin UI, optionally filtered by a free-text query
     * matching email, name, or numeric id. Newest first.
     */
    public static function adminList(string $query = '', int $limit = 50, int $offset = 0): array {
        [$where, $params] = self::adminFilter($query);
        $stmt = Db::get()->prepare("SELECT id, email, name, status, created_at, last_login_at FROM customers WHERE {$where} ORDER BY id DESC LIMIT ? OFFSET ?");
        $stmt->execute([...$params, $limit, max(0, $offset)]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Number of customers adminList() pages through for the same query. */
    public static function adminCount(string $query = ''): int {
        [$where, $params] = self::adminFilter($query);
        $stmt = Db::get()->prepare("SELECT COUNT(*) FROM customers WHERE {$where}");
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /** @return array{0:string,1:list<int|string>} */
    private static function adminFilter(string $query): array {
        $query = trim($query);
        $sql = "store_id = ?";
        $params = [StoreContext::current()->id()];
        if ($query !== '') {
            $sql .= ' AND (' . Db::lower('email') . " LIKE ? ESCAPE '!' OR " . Db::lower('name') . " LIKE ? ESCAPE '!'";
            $like = '%' . Db::likeLiteral(mb_strtolower($query)) . '%';
            $params[] = $like;
            $params[] = $like;
            if (ctype_digit($query)) {
                $sql .= " OR id = ?";
                $params[] = (int)$query;
            }
            $sql .= ')';
        }
        return [$sql, $params];
    }

    /**
     * Set an account's status. Only 'active' / 'blocked' are permitted, and an
     * already-anonymized (GDPR-erased) account can never be reactivated here.
     * Returns true when a row was updated.
     */
    public static function setStatus(int $id, string $status): bool {
        if ($id <= 0 || !in_array($status, self::ADMIN_STATUSES, true)) {
            return false;
        }
        $current = self::byId($id);
        if ($current === null || ($current['status'] ?? '') === 'anonymized') {
            return false;
        }
        $now = Db::isSqlite() ? "datetime('now')" : 'NOW()';
        $stmt = Db::get()->prepare("UPDATE customers SET status = ?, updated_at = {$now} WHERE id = ? AND store_id = ?");
        $stmt->execute([$status, $id, StoreContext::current()->id()]);
        return $stmt->rowCount() > 0;
    }
}
