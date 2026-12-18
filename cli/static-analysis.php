<?php
require_once __DIR__ . '/cli-only.php';

/**
 * Dev-only dependency-free static and architecture checks.
 *
 * Budgets:
 * - $entrypointBudgets: web/CLI entrypoints at the repository root stay thin (a fixed line cap; the
 *   implementation lives under src/Entrypoints).
 * - $architectureBudgets: every src/Entrypoints module has a budget for lines, functions, longest function
 *   and coupling (distinct Class:: dependencies). Exceeding any of them fails the gate.
 * - Ratchet: every budget (lines, functions, max_function_lines, coupling) may hold at most
 *   ARCHITECTURE_HEADROOM (15%, rounded up) above the module's current value. When a module shrinks,
 *   lower its budget in the same change, so budgets never silently drift away from the code they guard.
 *   Raising a budget needs a comment saying why (see the entries below).
 * - Every src/Entrypoints module must have a budget.
 */
const ARCHITECTURE_HEADROOM = 0.15;
$root = dirname(__DIR__);
$errors = [];
$phpFiles = [];
$silentCatchLines = [];

foreach (glob($root . '/*.php') ?: [] as $file) $phpFiles[] = $file;
foreach (['src', 'adapters', 'cli', 'migrations', 'tests'] as $directory) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
            $phpFiles[] = $file->getPathname();
        }
    }
}
$phpFiles = array_values(array_unique($phpFiles));
sort($phpFiles);

/** @return array{functions: int, max_function_lines: int, coupling: int} */
function architectureMetrics(string $source): array {
    $tokens = token_get_all($source);
    $classes = [];
    $functionLines = [];
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            $class = ltrim($token[1], '\\');
            $next = $i + 1;
            while ($next < $count && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) $next++;
            if ($class !== '' && ctype_upper($class[0]) && $next < $count && is_array($tokens[$next]) && $tokens[$next][0] === T_DOUBLE_COLON) {
                $classes[$class] = true;
            }
        }
        if (!is_array($token) || $token[0] !== T_FUNCTION) continue;

        $name = null;
        $body = null;
        for ($j = $i + 1; $j < $count; $j++) {
            if ($tokens[$j] === '(') break;
            if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) $name = $tokens[$j][1];
        }
        if ($name === null) continue;
        for (; $j < $count; $j++) {
            if ($tokens[$j] === '{') { $body = $j; break; }
        }
        if ($body === null) continue;

        $line = $token[2];
        $depth = 0;
        for ($j = $i; $j < $count; $j++) {
            $part = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
            $line += substr_count($part, "\n");
            if ($j < $body) continue;
            if ($tokens[$j] === '{') $depth++;
            if ($tokens[$j] === '}' && --$depth === 0) {
                $functionLines[] = $line - $token[2] + 1;
                break;
            }
        }
    }

    return [
        'functions' => count($functionLines),
        'max_function_lines' => $functionLines === [] ? 0 : max($functionLines),
        'coupling' => count($classes),
    ];
}

/**
 * Lines of catch blocks that swallow a generic exception: no rethrow, no log, the exception unused. A comment is
 * not enough: the failure must reach the log (Logger::exception) or be rethrown.
 * @return list<int>
 */
function silentCatches(string $source): array {
    $tokens = token_get_all($source);
    $count = count($tokens);
    $silent = [];
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_CATCH) continue;
        $signature = '';
        for ($j = $i; $j < $count && $tokens[$j] !== '{'; $j++) $signature .= is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
        $depth = 0;
        $body = '';
        for (; $j < $count; $j++) {
            $token = $tokens[$j];
            $text = is_array($token) ? $token[1] : $token;
            if ($text === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) $depth++;
            if ($text === '}' && --$depth === 0) break;
            if (!is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) $body .= $text;
        }
        if (!preg_match('/catch\s*\(\s*\\\\?(Throwable|Exception|Error|RuntimeException|PDOException|LogicException|JsonException|ValueError)\b[^$)]*(\$\w+)?\s*\)\s*$/', $signature, $match)) continue;
        if (preg_match('/\bthrow\b|Logger::|error_log|->log\(|Log::|IncidentMonitor|Monitoring|fwrite\(STDERR/i', $body)) continue;
        if (isset($match[2]) && preg_match('/\\' . $match[2] . '\b/', $body)) continue;
        $silent[] = $tokens[$i][2];
    }
    return $silent;
}

/**
 * Ratchet for silent catch blocks in application code (src, adapters, root and CLI tools; tests excluded). New code
 * must log or rethrow; when one is fixed, lower the budget in the same change.
 */
const SILENT_CATCH_BUDGET = 85;

foreach ($phpFiles as $file) {
    $source = file_get_contents($file);
    if ($source === false) {
        $errors[] = "Unreadable PHP source: {$file}";
        continue;
    }
    try {
        $tokens = token_get_all($source, TOKEN_PARSE);
    } catch (ParseError $e) {
        $errors[] = str_replace($root . DIRECTORY_SEPARATOR, '', $file) . ': ' . $e->getMessage();
        continue;
    }
    foreach ($tokens as $token) {
        if (is_array($token) && $token[0] === T_EVAL) {
            $errors[] = str_replace($root . DIRECTORY_SEPARATOR, '', $file) . ":{$token[2]} uses eval";
        }
    }
    $relativeFile = str_replace('\\', '/', substr($file, strlen($root) + 1));
    if (!preg_match('#^(cli/tests/|cli/test[^/]*\.php$|tests/|migrations/)#', $relativeFile)) {
        foreach (silentCatches($source) as $silentLine) $silentCatchLines[] = "{$relativeFile}:{$silentLine}";
    }
}
if (count($silentCatchLines) > SILENT_CATCH_BUDGET) {
    $errors[] = count($silentCatchLines) . ' catch blocks swallow an exception without logging or rethrowing it (budget '
        . SILENT_CATCH_BUDGET . '); log the new one with Logger::exception or rethrow it: ' . implode(', ', $silentCatchLines);
} elseif (count($silentCatchLines) < SILENT_CATCH_BUDGET) {
    $errors[] = 'SILENT_CATCH_BUDGET ' . SILENT_CATCH_BUDGET . ' is above the ' . count($silentCatchLines) . ' silent catch blocks left; lower it to ' . count($silentCatchLines);
}

$entrypointBudgets = [
    'account.php' => 20,
    'admin.php' => 20,
    'api/v1/index.php' => 20,
    'index.php' => 20,
    'cli/test.php' => 20,
];
foreach ($entrypointBudgets as $relative => $budget) {
    $lines = file($root . '/' . $relative);
    if ($lines === false || count($lines) > $budget) {
        $errors[] = "{$relative} exceeds the {$budget}-line entrypoint budget";
    }
}

$architectureBudgets = [
    // Loads Shared/Request/StoreScope always and only the route's page modules (Admin/Modules.php).
    /* -3 lines R58 (review round 23, medium S3): the admin languages are the shipped ones (I18n::shippedLocales()); +2 R69: Backups page; R70 (capability review run 770): a restore's failed window serves Admin → Backups only (+8, +1 coupling); R71 (low 17): its menu links Backups only (+1) */ 'src/Entrypoints/Admin.php' => ['lines' => 295, 'functions' => 0, 'max_function_lines' => 0, 'coupling' => 6],
    // +2 functions, +10 lines R10: own or owner password/TOTP changes and creating an owner need the actor's current password; the legacy session that creates the first DB account is handed off and ended.
    /* R72 (review round 31, low 15): roles by name, the store permissions explained, the new TOTP as a QR code (+2, +1 coupling); R73 (medium 1): a minting action takes the actor's second factor (adminUsersActorMfa, adminUsersMfaField, +2) */ /* 2026-12 operator request: the role of an existing account can be changed (handleAdminUserRole), the account forms fold under each row (adminUsersAccountRows, so the page function shrinks) (+55, +2 functions) */ 'src/Entrypoints/Admin/AdminUsers.php' => ['lines' => 387, 'functions' => 19, 'max_function_lines' => 74, 'coupling' => 7],
    // R14 UX4: every signed-in admin account changes its own password and TOTP (current password, per-session throttle).
    'src/Entrypoints/Admin/MyAccount.php' => ['lines' => 105, 'functions' => 6, 'max_function_lines' => 40, 'coupling' => 4],
    'src/Entrypoints/Admin/B2b.php' => ['lines' => 180, 'functions' => 9, 'max_function_lines' => 64, 'coupling' => 5],
    // +2 coupling: AdminForm (server-rendered BBF forms replace inline bbf.js) and Import (shared CSV price format).
    // +1 coupling: CatalogScope keeps the catalog_scope-bound editor queries (categories, digital assets, attribute links) out of the entrypoint.
    // +1 coupling: ProductEditor validates and saves brand, GTIN/MPN, SEO, extra categories and translations outside the entrypoint.
    // +1 coupling: CsvExport streams the product export and reports a truncated one (log, incident, 500 when possible).
    // +15 lines: rejected product/CMS saves keep the typed input; product bulk actions report and keep the list filters.
    // +1 line: product save marks the catalog cache stale (Cache::catalogChanged).
    // +1 line: product save emits product.updated for API subscribers (round 6 review).
    // +1 coupling R8: Logger::phpLog masks e-mail addresses and secrets before the PHP error log.
    // +2 lines R9: the product save moves stock by the admin's change, so units sold meanwhile stay sold.
    // +12 lines, +1 function, +1 coupling R10 UX10: "Duplicate" in the product editor; the copy rules live in ProductDuplicator.
    // +3 lines R10 UX10: the product and CMS page editors load the rich-text editor (Catalog.php requires RichText.php).
    // +1 line R14 UX7: the product editor loads the image list script (ImageOrder.php).
    // +14 lines, +1 function, +1 coupling R16 low: product prices are typed in the currency, not in cents (Money).
    // +4 lines R18 feeds: a stock-only product save moves stock_updated_at, and rebuilds feeds only across in/out of stock.
    // +14 lines, +1 function, +2 coupling R18 currency: lossless CZK/HUF amounts, a new shared-catalog product in its currency.
    // +1 line R58: the product editor links to the categories when the catalog has none (the main category is required).
    'src/Entrypoints/Admin/Catalog.php' => ['lines' => 1336, 'functions' => 27, 'max_function_lines' => 210, 'coupling' => 24],
    // +1 coupling: ProductVariants owns variant validation, ledger stock booking and the delete/SKU-change guards.
    // +1 coupling: I18n gives the editor's labels in the admin language (A15.5).
    'src/Entrypoints/Admin/CatalogEditor.php' => ['lines' => 105, 'functions' => 4, 'max_function_lines' => 23, 'coupling' => 5],
    // R10 UX10: progressive rich-text editor for the admin HTML fields (one function returning the nonce'd script).
    'src/Entrypoints/Admin/RichText.php' => ['lines' => 72, 'functions' => 1, 'max_function_lines' => 63, 'coupling' => 2],
    // R14 UX7: image list of the product editor (move up/down, remove) over the "URL | alt" textarea.
    'src/Entrypoints/Admin/ImageOrder.php' => ['lines' => 55, 'functions' => 1, 'max_function_lines' => 45, 'coupling' => 2],
    // +1 coupling R10 UX6: statuses in the admin's language (OrderStatusLabels).
    // +10 lines R15: the GDPR page shows a guest's erasure (date, retained orders) and the erasure flash says what went and what stays.
    /* +2 lines R66: erasure reports refunds still owed; R63 g (open in R71): a failed erasure translated, its cause in the PHP log (+1, +1 coupling: GdprSaltPending) */ 'src/Entrypoints/Admin/Customers.php' => ['lines' => 343, 'functions' => 6, 'max_function_lines' => 133, 'coupling' => 11],
    'src/Entrypoints/Admin/EmailTemplates.php' => ['lines' => 135, 'functions' => 7, 'max_function_lines' => 46, 'coupling' => 3],
    // R23 UX: SMTP settings form (MailSettings) and test e-mail.
    // +59 lines, +4 functions, +19 max function lines, +4 coupling R68 (review round 27, low L5 and medium M3): mail.manage in every store, the
    // current password for a staging copy and the Telegram/Packeta secrets, every recorded staging copy and its nginx warning.
    // +19 lines, +1 function, +3 function lines, +1 coupling R68 (review round 27, low L5): "Send test alert" (IncidentMonitor::sendTest()).
    // R69 (review round 28, low): Admin → Backups, make and download a backup without a command line (BackupAdmin).
    /* R70 (M1): restore a listed backup and upload one in the admin (+57 lines, +3 functions); R70 lows: sizes in B and GB (+4); R70 (capability review run 770): a restore's failed window — its reason, the restore only (+8, +1 coupling); R71 (low 15): the restore's result after the sign-out, a killed restore's leftovers, the download's second factor (+50, +3 functions, +1 coupling: AdminIdentity); R71 (low 17): a failed action translated, the paths shortened (backupsFailed, +11, +1 function); R73 (medium 1): the second factor of an upload and a restore too, and of a backup made before a restore (backupsSecondFactor, +21, +1 function) */ 'src/Entrypoints/Admin/Backups.php' => ['lines' => 238, 'functions' => 13, 'max_function_lines' => 55, 'coupling' => 7],
    /* +6 lines, +1 function R70 (review round 29, low): the Packeta refresh flash names the carriers in the admin's language (integrationsPacketaResult()) */
    /* +6 lines, +1 coupling R70 (capability review run 772): the restore's password check of an admin signed in with AdminRecoveryLogin */ /* R72: its password and every-store checks moved to Shared.php (-25 lines, -3 functions, -4 coupling); R71 (low 17): the staging errors translated with the worker's text as detail (+1) */ 'src/Entrypoints/Admin/Integrations.php' => ['lines' => 215, 'functions' => 7, 'max_function_lines' => 117, 'coupling' => 11],
    /* R72 (review round 31, medium 2): every store and the current password (+19 lines, mailDeliveryRefused) */ 'src/Entrypoints/Admin/MailDelivery.php' => ['lines' => 157, 'functions' => 4, 'max_function_lines' => 74, 'coupling' => 6],
    // Data files: route => page modules, side menu and page permissions.
    'src/Entrypoints/Admin/Modules.php' => ['lines' => 65, 'functions' => 0, 'max_function_lines' => 0, 'coupling' => 0],
    'src/Entrypoints/Admin/Navigation.php' => ['lines' => 45, 'functions' => 0, 'max_function_lines' => 0, 'coupling' => 0],
    /* +1 line R69: Backups page */ 'src/Entrypoints/Admin/Permissions.php' => ['lines' => 51, 'functions' => 0, 'max_function_lines' => 0, 'coupling' => 0],
    // +lines: warehouse, feed and shipping/payment changes are audited; feeds are refused across stores (admin catalog audit).
    // +1 coupling R10 UX6: statuses in the admin's language (OrderStatusLabels).
    // +1 coupling R14 UX5: the payments page warns that bank transfer is hidden at checkout without a store IBAN (BankTransferInstructions).
    // coupling +1 R20: the audit log shows its values through AuditLogLabels.
    // +4 lines R21: the feed page lists the items its last sync refused.
    // +7 lines R23 UX: checklist checks titled in the admin's language, the doctor's text in a details element.
    // +1 line, +1 coupling R30: CSV import row errors in the admin's language (ImportErrorLabels).
    // +1 function R55 UX: the CSV import templates are downloaded from the import page (handleImportTemplate).
    // +1 function R57: shippingFileMethods() lists the shipping.json methods on the shipping page (R58: moved to ShippingFile.php).
    // +3 lines, +1 function R61: a rate keeps its delivery days saved before R60, a refused name says it shows nothing (methodSaveError).
    // +2 lines R65: the warehouse page shows its stock and moves it to another warehouse (WarehouseStock.php).
    /* +13 lines R66: provider-scope permission for shipping/payment writes; coupling +1 R66: CountryCodes (assigned ISO codes only) */ /* +2 R72 (low 15): the import names products whose image file is missing */ 'src/Entrypoints/Admin/Operations.php' => ['lines' => 780, 'functions' => 40, 'max_function_lines' => 74, 'coupling' => 25],
    // R58: Standard/Express of shipping.json switched and priced on the shipping page (settings in the data directory).
    // +5 lines R60: the page saves full Standard/Express settings and "Restore defaults" names the shipping.json values.
    // +15 lines, +1 function R62: the doctor's shipping "Fix" explains the edited file and unreadable settings in every store (shippingFileNotices).
    // +3 lines, +2 coupling R65: Standard/Express prices apply in every store — saved only with shipping.manage in all of them.
    'src/Entrypoints/Admin/ShippingFile.php' => ['lines' => 143, 'functions' => 4, 'max_function_lines' => 50, 'coupling' => 9],
    // Admin UI refresh: the dashboard moved out of Operations.php (tiles, 14-day revenue, health, checklist, incidents, monitoring).
    /* +1 coupling R69 (review round 28, low): an incident shows what to do (IncidentMonitor::hint()) */ 'src/Entrypoints/Admin/Dashboard.php' => ['lines' => 240, 'functions' => 11, 'max_function_lines' => 50, 'coupling' => 15],
    // +1 coupling: BankTransferInstructions owns the variable symbol a bank transfer is matched by (A13.6).
    // +1 coupling: SalesReport gives the sales overview shop-local day boundaries (A15.1).
    // +1 coupling: OrderExport owns the order list filters shared by the sales overview and the CSV export (A15.2).
    // +1 function, +21 lines: "Retry refund" re-queues a refund request no payment_refund job ever executed (round 4 final review).
    // +1 line: a cancellation that refunds captured money needs orders.refund (round 5 review).
    // +1 function, +14 lines: "Confirm refund" books a GoPay/ThePay partial refund the provider never confirms (round 6 review).
    // +6 lines, +1 coupling R10 UX3: the order detail's "Send payment link" button for an unpaid online order (PaymentLink).
    // +1 coupling R10 UX6: statuses in the admin's language (OrderStatusLabels).
    // +4 lines R10 UX7: "New order" button on the list, the line editor on the detail (ManualOrders.php, loaded like Shipments.php).
    // +3 lines R11 H8: the order detail explains that accepting a purchase on invoice issues its invoice due on the terms.
    // +4 lines, +1 coupling R11: payment and refund amounts are typed in the order currency, not in cents (Money).
    // +2 lines R15: the status select starts on an empty "choose" option (it preselected Cancelled for some orders).
    // +2 lines R16: a payment returned by hand offers no "Request refund" (nothing executes it) and its manual refund form names a request left in flight.
    // +9 lines R19: "Paid" with the amount 0 is refused, an amount above the order total is recorded with a warning.
    // +2 lines, +1 coupling R31: the order detail shows the billing address when it differs from the delivery one (OrderAddress).
    // +8 lines, +2 function lines R38: "Not executed" for a refund whose provider answer was lost; release without a provider check.
    // +4 lines R39: "Paid" is not offered for a refund the provider has, and on refund_pending it needs orders.refund.
    // +5 lines, +2 function lines R40: "Confirm executed" / "Not executed" post the refund the page showed (request key, amount).
    // +2 lines, +1 function line, +1 coupling R57: the detail and the list name the shipping method (ConsumerNotice::shippingMethod).
    // +12 lines R60: a fully refunded order keeps the money refunded outside it, and the credit note e-mail is offered for it.
    // +2 lines R61: "Refunded in full" names the amount it pays, and a return refunded by hand closes the payment.
    // +3 lines R62: no refund button before the invoice is issued, the refund by hand names its amount and admin.
    /* R49: a received return names the money refunded outside it and what "Refunded" still pays after counting it;
       +1 line, +1 coupling (Withdrawal) R70 (review round 29, medium 6/7): the list marks a business purchase and a parcel gone wrong */ /* +1 coupling R72 (low 15): the issued invoice mail is queued after the order's e-mails */ /* +10 lines, +1 coupling 2026-12 operator request: "Payment received" for a transfer awaiting payment (OfflinePaymentQueue) */ /* +2 lines 2026-12-18 operator: a store invoicing in its own system shows the uploaded invoices, no "Issue invoice" (UploadedInvoices.php) */ 'src/Entrypoints/Admin/Orders.php' => ['lines' => 1050, 'functions' => 17, 'max_function_lines' => 332, 'coupling' => 29],
    // R10 UX7: manual order form and the pending order's line editor; pricing and stock rules live in ManualOrder.
    // +4 lines, +3 function lines R31: the manual order form has the billing address fields.
    // +23 lines, +1 function R38: fields that are not UTF-8 are refused with 400 naming the field (was HTTP 500).
    'src/Entrypoints/Admin/ManualOrders.php' => ['lines' => 125, 'functions' => 6, 'max_function_lines' => 34, 'coupling' => 5],
    // +1 function, +3 coupling R10 UX3: handleOrderPaymentLink e-mails the customer a new payment link (PaymentLink, Orders, AuditLog).
    // +1 line R11: ?shipment= prints the delivery note of one parcel.
    // +1 coupling R48: the audit entry of a sent payment link stores the masked e-mail (AuditLogLabels::maskEmail).
    /* +7 lines, coupling +1 R66: the orders export needs orders.export and is audited (OrderExport::filters, AuditLog) */ 'src/Entrypoints/Admin/OrderOperations.php' => ['lines' => 98, 'functions' => 5, 'max_function_lines' => 32, 'coupling' => 12],
    // R65: the order's downloads card and "Deliver e-book" by hand (moved out of Orders.php, which is at its budget).
    'src/Entrypoints/Admin/OrderDigital.php' => ['lines' => 52, 'functions' => 2, 'max_function_lines' => 34, 'coupling' => 4],
    /* R66: cancelling a payout still owed; R68 (L6): the IBAN's source and confirmation, the admin enters one (+39, +2 functions); R69: the admin e-mails a new link (+21, +1 function) */ 'src/Entrypoints/Admin/RefundPayout.php' => ['lines' => 147, 'functions' => 7, 'max_function_lines' => 42, 'coupling' => 5],
    // R65: a warehouse's stock rows and moving free units to another warehouse (review round 25, medium 9).
    /* +6 lines R66: a stock transfer carries a one-time key (resubmitting moves nothing again) */ 'src/Entrypoints/Admin/WarehouseStock.php' => ['lines' => 87, 'functions' => 2, 'max_function_lines' => 50, 'coupling' => 5],
    // +1 coupling R50: Promotions lists the pricing.json cart rules that apply in checkout (Pricing::activeCartRules).
    // +1 coupling R50 (setup): the promotion and price-list forms name and post their target store (AdminStoreScope::targetField).
    'src/Entrypoints/Admin/PricingRules.php' => ['lines' => 235, 'functions' => 7, 'max_function_lines' => 115, 'coupling' => 7],
    // +1 coupling R48: top products link to the editor only for an admin with products.edit (Security::adminCan).
    'src/Entrypoints/Admin/Reports.php' => ['lines' => 90, 'functions' => 2, 'max_function_lines' => 74, 'coupling' => 5],
    'src/Entrypoints/Admin/Recovery.php' => ['lines' => 115, 'functions' => 4, 'max_function_lines' => 44, 'coupling' => 7],
    // R8 complaints list and the written decision; the transitions live in Complaints.
    'src/Entrypoints/Admin/Complaints.php' => ['lines' => 70, 'functions' => 2, 'max_function_lines' => 55, 'coupling' => 4],
    // +1 line R58: shipping:file_method_save.
    // +1 line R65: warehouse:stock_transfer.
    /* +2 lines R66: integrations actions; +1 R69: backups actions; +1 R70: restore and upload */ /* R72 (review round 31, medium 3): adminCatalogWriteAllowed() before any handler (+17 lines, +3 coupling) */ /* +1 2026-12: admin_users:role */ 'src/Entrypoints/Admin/Request.php' => ['lines' => 114, 'functions' => 2, 'max_function_lines' => 10, 'coupling' => 5],
    // +1 function, +1 coupling: adminCodeLabel shows stored codes (product/page status, attribute type) in the admin language (A15.5).
    // +lines: windowed pagination (first, last and a window around the current page) instead of one link per page.
    // +5 lines R21: a flash message lists its details (the rows an import or feed sync refused, and why).
    /* R72: the every-store and password checks of Integrations, used by E-mail delivery, Stores and Packeta too (+29, +3 functions, +4 coupling) */ 'src/Entrypoints/Admin/Shared.php' => ['lines' => 93, 'functions' => 8, 'max_function_lines' => 17, 'coupling' => 6],
    // R10 UX10: the admin layout script (delegated handlers, moved from Admin.php) + wide tables scroll in their own keyboard-reachable box on a phone.
    'src/Entrypoints/Admin/LayoutScript.php' => ['lines' => 70, 'functions' => 1, 'max_function_lines' => 63, 'coupling' => 1],
    // +1 coupling R8: Logger::phpLog masks e-mail addresses and secrets before the PHP error log.
    // +1 line, +1 max_function_lines R10 UX5: the stores page ends with the owner's add/remove store and legal-text cards (StoreManagement).
    // +5 lines, +5 max_function_lines R11 low: the "public store" switch of every store but the default one.
    // +6 lines, +6 max_function_lines, +1 coupling (DateTimeZone) R18 UX: the store time zone select.
    // +9 lines, +1 function R48: adminStoreIdentityIssue words the seller-identity badge in the admin's language.
    // +6 lines, +4 max_function_lines R58 (review round 23, medium S3): the storefront languages field, a failed save keeps the ticked ones.
    /* R37: the store form offers cross_border_pricing (Cart::keepsNetAbroad() default, +1 coupling); R54: the owner edits the store's domains (+7, +5 in the page function); R55: domains and URL prefix in a form of their own (+7, +6); R59: the store's country field (hreflang de-AT), a function of its own (+12, +1) */ /* R72 (review round 31, medium 2): the bank account with the current password (adminStoreBankChanged, +14) */ 'src/Entrypoints/Admin/StoreSettings.php' => ['lines' => 150, 'functions' => 6, 'max_function_lines' => 83, 'coupling' => 7],
    // R10 UX5: owner-only store add/remove and legal-text editor, saved to the private data directory when the code is read-only.
    // +2 lines, +1 max_function_lines R11: legal texts are listed and saved per store.
    // +4 lines R18 UX: legal-text buttons named like the storefront footer links, not by page id.
    'src/Entrypoints/Admin/StoreManagement.php' => ['lines' => 88, 'functions' => 4, 'max_function_lines' => 38, 'coupling' => 7],
    // +3 lines R11 H9: the parcel row shows its carrier label (ShipmentLabels.php) and the ship form keeps the label's tracking number;
    // +1 the parcel row shows the cash on delivery it collects.
    // +4 lines, +1 coupling (OrderWorkflow) R15 high 5: shipping the last goods moves the order to shipped and e-mails.
    // +1 coupling (MethodLabels) R15 medium: the parcel list names the carrier ("Packeta"), not its code.
    // +2 lines R18 acceptance: a withdrawal on a shipped or delivered order waits for the return.
    // +10 lines R19 medium: on a partly shipped order each withdrawn line says whether it already left or must not ship.
    // +2 lines, +1 coupling (ShippingService) R19 low: the carrier field starts with the carrier the customer chose.
    // +16 lines R20: a withdrawn line shipped in part (1 of 3) has its own state and text.
    // +2 lines R65 (review round 25, M2): a shipment change MySQL picked as a deadlock victim runs again (Db::retryDeadlocks()).
    /* R66: withdrawal refund to an IBAN */ /* R71 (review round 30, medium 3): a statement IBAN not confirmed yet shows masked and marked (+5) */ /* R73 (R71 #18): a settled withdrawal and its return's state (+4) */ /* R76 (review round 34): a refused parcel's "came back" (RefusedParcel.php, +2, +1 in the page function) */ /* 2026-12 operator request: "Create parcel and label" and "mark the transfer received first" (+12, +2 in the page function, +1 coupling OfflinePaymentQueue) */ /* 2026-12-18 operator: a parcel shipped without a label gets "Create label" (+1, +1 in the page function) */ 'src/Entrypoints/Admin/Shipments.php' => ['lines' => 345, 'functions' => 11, 'max_function_lines' => 111, 'coupling' => 16],
    // R76 (review round 34, medium 2): "refused parcel came back" on a refused parcel opens the return of exactly its units.
    // 2026-12-18 operator: invoices of the merchant's own accounting system uploaded to the order as PDF and mailed (UploadedInvoices).
    'src/Entrypoints/Admin/UploadedInvoices.php' => ['lines' => 173, 'functions' => 11, 'max_function_lines' => 52, 'coupling' => 7],
    'src/Entrypoints/Admin/RefusedParcel.php' => ['lines' => 40, 'functions' => 2, 'max_function_lines' => 13, 'coupling' => 6],
    // R11 H9: carrier label per parcel (create, COD amount from the order, carriers whose API is not connected) and the
    // cash on delivery of every parcel, shown also when no carrier API is connected.
    // +14 lines, +1 function R15: only the carrier the customer chose is offered (adminOrderLabelCarriers).
    // +7 lines, +1 function R23 medium: labels the carrier kept after a parcel or order cancel are shown (renderStrandedLabels).
    // +24 lines, +1 function, +1 coupling: the label download (PDF from the carrier, Packeta's fetched again when missing),
    // "Validate with Packeta" next to the label form and Packeta's refusal reasons shown to the admin.
    // +9 lines, +1 function R68 (review round 27, low): the labels of a shipped parcel are listed with "Download label" too
    // (renderShipmentLabelLinks), with the carrier's own tracking number; max_function_lines ratcheted to the current 22.
    // +1 line R69 (review round 28, low): a label shows a parcel gone wrong (ShippingService::labelCarrierState()).
    /* 2026-12 operator request: the one-click parcel label (adminQuickLabelCarrier, adminQuickLabel) and the label step both share (adminCreateShipmentLabel) (+30, +3 functions, +1 coupling Logger) */ /* 2026-12-18 operator: the label of a parcel shipped without one (adminShippedUnlabelled, renderShippedLabelForm; +25, +2 functions, +1 coupling Fulfillment) */ 'src/Entrypoints/Admin/ShipmentLabels.php' => ['lines' => 186, 'functions' => 13, 'max_function_lines' => 22, 'coupling' => 8],
    // Packeta settings card (Admin → Shipping, PacketaSettings) and "Validate with Packeta" (packetAttributesValid dry run).
    // +47 lines, +1 function, +2 max_function_lines, +3 coupling: home delivery (packeta_home) — the carrier per destination
    // country, chosen from the synced Packeta carrier list (renderPacketaHomeCarriers), and validation of home-delivery parcels.
    /* R71 (review round 30, medium 8): the API key, password and sender as on Integrations (+10) */ 'src/Entrypoints/Admin/PacketaAdmin.php' => ['lines' => 196, 'functions' => 8, 'max_function_lines' => 56, 'coupling' => 12],
    // A15.3: store switcher and per-request store activation, limited to the admin's granted stores (AdminStoreScope).
    'src/Entrypoints/Admin/StoreScope.php' => ['lines' => 70, 'functions' => 4, 'max_function_lines' => 23, 'coupling' => 5],
    'src/Entrypoints/Admin/Suppliers.php' => ['lines' => 175, 'functions' => 8, 'max_function_lines' => 75, 'coupling' => 5],
    'src/Entrypoints/Admin/Taxonomy.php' => ['lines' => 140, 'functions' => 7, 'max_function_lines' => 65, 'coupling' => 4],
    // +1 coupling: ApiRoute maps the /api/v1 route groups (storefront, options, webhooks, csp-report) to actions.
    // +1 coupling R8: Logger::phpLog masks e-mail addresses and secrets before the PHP error log.
    // +3 lines, +1 coupling R64: a failing API call raises a critical api.failed incident (IncidentMonitor); the client_error route.
    'src/Entrypoints/Api.php' => ['lines' => 78, 'functions' => 0, 'max_function_lines' => 0, 'coupling' => 8],
    // Bookshop #239: the first-visit web installer page (install.php); the steps live in WebInstaller.
    'src/Entrypoints/Install.php' => ['lines' => 110, 'functions' => 0, 'max_function_lines' => 0, 'coupling' => 2],
    // External key-authenticated API v1 (was api/v1/index.php), loaded by Api.php for non-browser routes.
    // +5 lines: the path below the install subdirectory / store prefix, and the prefix-vs-key store check.
    'src/Entrypoints/ApiExternal.php' => ['lines' => 55, 'functions' => 0, 'max_function_lines' => 0, 'coupling' => 6],
    // +1 coupling: Search::filtersFromQuery turns the search route's sort/price/category parameters into search options (A14.2).
    // +6 lines: the ?page=withdrawal route (R8 electronic withdrawal function, Directive 2011/83/EU art. 11a).
    // +6 lines: the ?page=complaint route (R8 complaints, Directive (EU) 2019/771).
    /* R9: Impressum page; R10 UX3: ?page=pay; R10 UX8: ?page=order-status and ?page=stock-notify (+11); R11 H1: ?page=account-claim (+6); R21: cart currency notice on a store change (+1); R64: a crashing page is a merchant incident and a plain 500 (StorefrontCrashGuard, +1, +1 coupling); R68: ?page=refund-account (+6) */ 'src/Entrypoints/Storefront.php' => ['lines' => 195, 'functions' => 0, 'max_function_lines' => 0, 'coupling' => 12],
    // Customer account portal behind the thin /account.php (registration, login, reset, GDPR, addresses, orders).
    // +1 coupling: Str::normalizeEmail is the one e-mail normalisation shared with Customers and Pricing.
    // +2 coupling: DigitalDelivery issues the downloads page's links; StoreContext limits the profile languages to the store's.
    // +8 lines, +1 coupling R10 UX3: the order detail's "Pay" button starts a payment for the unpaid order (PaymentLink).
    /* R14 #1: the verification link verifies only with the account's sign-in (+6); R17: registering a taken address reads like a new account (+7); R18: no sign-in before the e-mail is verified, even timing (+10, +1 coupling); R54: a verification mail only logged says so (+1); R64: StorefrontCrashGuard (+1); R65: the return form's IBAN (+1); R70 (M3): a domestic account shown as its IBAN to confirm (+3, +1 coupling) */ 'src/Entrypoints/Storefront/Account.php' => ['lines' => 487, 'functions' => 0, 'max_function_lines' => 0, 'coupling' => 19],
    // +2 lines: round-4 merge (canonical category links + trailing-slash/past-last-page 404).
    'src/Entrypoints/Storefront/CatalogPages.php' => ['lines' => 137, 'functions' => 10, 'max_function_lines' => 60, /* category page: bounded spec/subcat filter parsing; +1 coupling R8: legal pages render through ConsumerNotice, shared with the confirmation attachment */ 'coupling' => 9],
    // +2 functions: pending-payment page and the gateway cancel page (P0 2026-10-13 checkout redirect).
    // +1 coupling: BankTransferInstructions renders the IBAN / variable symbol / PAY by square block on order-done (A13.6).
    // +1 coupling: I18n::all() gives cart/checkout blocks the catalog their breadcrumb/pagination landmarks are labelled from.
    // +1 function: storefrontCartPrice() formats cart/checkout amounts in the cart currency (shared-catalog stores).
    // +1 line / +1 coupling: round-4 merge (cart-currency formatting + translated free/payment labels).
    // +2 lines (renderCheckout): the form's coupon attempts spend the coupon API's throttle (round 4 final review).
    // +1 coupling R8: Logger::phpLog masks e-mail addresses and secrets before the PHP error log.
    // +3 lines, +1 coupling R10 UX3: a failed payment on order-done offers a new payment link (PaymentLink) instead of "write to us".
    // +7 lines, +1 coupling R10 UX8: checkout sign-in link + save address, account offer on a guest order's confirmation (GuestPages, GuestCheckoutAccount).
    // +1 line R11: the page after paying asks PaymentLink::returnStatus() whether a retry is paid but not yet confirmed.
    /* #399: the cart page shows the "Buy later" list (SavedForLater::view, +1 coupling); R37: lines re-priced at the threshold VAT checkout charges; R49: the quoted total and a coupon of the re-priced goods; R72 (M8/M9): a cart with nothing sold here, no delivery method (+2 lines, +1 in renderCheckout); R72 (low 16): the refused field marked, invoice over the credit limit explained (+3); R63 f (open in R71): a failed checkout names its log reference (+1) */ 'src/Entrypoints/Storefront/CheckoutPages.php' => ['lines' => 286, 'functions' => 7, 'max_function_lines' => 119, 'coupling' => 18],
    // R10 UX3: ?page=pay — the e-mailed payment link (confirm → gateway); the rules live in PaymentLink.
    'src/Entrypoints/Storefront/PaymentLinkPages.php' => ['lines' => 40, 'functions' => 1, 'max_function_lines' => 30, 'coupling' => 6],
    // R11 H1: ?page=account-claim — the e-mailed link creates the guest's account; the rules live in GuestCheckoutAccount.
    'src/Entrypoints/Storefront/AccountClaimPages.php' => ['lines' => 33, 'functions' => 1, 'max_function_lines' => 28, 'coupling' => 5],
    // Ratcheted: canonical/robots/hreflang/JSON-LD moved to StorefrontSeo (storefront SEO audit).
    // +2 coupling: cart currency decimals for the JS config and the one-shot StorefrontFlash notice.
    /* R8: footer ADR body (ConsumerNotice), accessibility link, guest cookie settings; R9: Impressum link; R10 UX8: order status link; R19: cart_full text; R20: priceFormat */ 'src/Entrypoints/Storefront/Layout.php' => ['lines' => 150, 'functions' => 0, 'max_function_lines' => 0, 'coupling' => 11],
    // R10 UX8: guest order status lookup, back-in-stock form, checkout/confirmation account views; the rules live in BackInStock and GuestCheckoutAccount.
    // +4 lines R11 H1: the confirmation page's offer e-mails the account link instead of taking a password.
    // +26 lines, +1 function R15: the back-in-stock confirmation page (double opt-in); the rules live in BackInStock.
    'src/Entrypoints/Storefront/GuestPages.php' => ['lines' => 138, 'functions' => 7, 'max_function_lines' => 32, 'coupling' => 10],
    'src/Entrypoints/Storefront/ProductStatusPages.php' => ['lines' => 20, 'functions' => 1, 'max_function_lines' => 18, 'coupling' => 3],
    // R8 withdrawal function: identify → review → confirm; the rules live in Withdrawal.
    /* R66: the refund IBAN of an offline-paid order; R68 (M7b): a missing required IBAN, the hint (+3); R70 (M3): a domestic account shown as its IBAN to confirm (+5, +1 coupling); R70 (low): units per line (+4) */ /* R71 (review round 30, medium 4 / R72 low 11): the form keeps the chosen lines and units after an error (+5) */ 'src/Entrypoints/Storefront/WithdrawalPages.php' => ['lines' => 88, 'functions' => 1, 'max_function_lines' => 86, 'coupling' => 6],
    /* R68 (M7b + L6): the e-mailed link to give or confirm the refund's IBAN; R69: the IBAN on file retyped in full (+1); R70 (M3): a domestic account shown as its IBAN to confirm (+5) */ /* R71 (review round 30, medium 3): the same link for a withdrawal statement before dispatch (+7, +1 coupling Withdrawal) */ 'src/Entrypoints/Storefront/RefundAccountPages.php' => ['lines' => 58, 'functions' => 1, 'max_function_lines' => 50, 'coupling' => 5],
    // R8 complaint form: identify → line, defect, remedy; the rules live in Complaints (order lookup shared with Withdrawal).
    'src/Entrypoints/Storefront/ComplaintPages.php' => ['lines' => 66, 'functions' => 1, 'max_function_lines' => 64, 'coupling' => 8],
];
$forbiddenDependencies = [
    'src/Entrypoints/Admin/Catalog.php' => ['OrderWorkflow::', 'CheckoutService::', 'ApiHandlers'],
    'src/Entrypoints/Admin/Customers.php' => ['Products::', 'CheckoutService::', 'ApiHandlers'],
    'src/Entrypoints/Admin/Operations.php' => ['CheckoutService::', 'Orders::create(', 'ApiHandlers'],
    'src/Entrypoints/Admin/Orders.php' => ['Products::', 'ContentService::', 'ApiHandlers'],
    // Manual orders are priced and reserved only through ManualOrder (the checkout rules), never assembled here.
    'src/Entrypoints/Admin/ManualOrders.php' => ['Orders::create(', 'Orders::replaceItems(', 'CheckoutService::', 'ApiHandlers', 'Db::get('],
    'src/Entrypoints/Admin/Recovery.php' => ['Products::', 'CheckoutService::', 'ApiHandlers', 'Db::get('],
    'src/Entrypoints/Storefront/CatalogPages.php' => ['CheckoutService::', 'CheckoutSession::', 'Orders::'],
    'src/Entrypoints/Storefront/CheckoutPages.php' => ['Products::', 'Categories::', 'ContentService::'],
    'src/Entrypoints/Storefront/Layout.php' => ['CheckoutService::', 'CheckoutSession::', 'Orders::create('],
];
foreach ($architectureBudgets as $relative => $budget) {
    $path = $root . '/' . $relative;
    $source = is_file($path) ? file_get_contents($path) : false;
    if ($source === false) {
        $errors[] = "Missing architecture module: {$relative}";
        continue;
    }
    $metrics = architectureMetrics($source);
    $metrics['lines'] = count(file($path) ?: []);
    foreach ($budget as $metric => $limit) {
        if ($metrics[$metric] > $limit) {
            $errors[] = "{$relative} {$metric} {$metrics[$metric]} exceeds budget {$limit}";
        }
    }
    foreach ($budget as $metric => $limit) {
        // round() first: 0.15 is not exact in binary, so e.g. 20 * 1.15 must not ceil to 24.
        $ceiling = (int)ceil(round($metrics[$metric] * (1 + ARCHITECTURE_HEADROOM), 6));
        if ($limit > $ceiling) {
            $errors[] = "{$relative} {$metric} budget {$limit} has drifted more than " . (ARCHITECTURE_HEADROOM * 100)
                . "% above its current {$metrics[$metric]}; ratchet it down to at most {$ceiling}";
        }
    }
    foreach ($forbiddenDependencies[$relative] ?? [] as $forbidden) {
        if (str_contains($source, $forbidden)) {
            $errors[] = "{$relative} contains forbidden dependency {$forbidden}";
        }
    }
}
foreach (array_merge(glob($root . '/src/Entrypoints/*.php') ?: [], glob($root . '/src/Entrypoints/*/*.php') ?: []) as $entrypointModule) {
    $relative = substr($entrypointModule, strlen($root) + 1);
    if (!isset($architectureBudgets[$relative])) $errors[] = "{$relative} has no architecture budget";
}
foreach (['src/Entrypoints/Api.php', 'src/Http/ApiHandlers.php', 'cli/TestSuite.php', 'cli/tests/TestHarness.php', 'cli/tests/RegressionSuite.php'] as $relative) {
    if (!is_file($root . '/' . $relative)) $errors[] = "Missing architecture module: {$relative}";
}
// PHP 8.5 deprecations (CI runs 8.5): handle/resource closers that are no-ops on objects, and non-canonical casts.
foreach (['src', 'adapters', 'cli', 'extensions'] as $deprecationDir) {
    if (!is_dir($root . '/' . $deprecationDir)) continue;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $deprecationDir, FilesystemIterator::SKIP_DOTS)) as $deprecationFile) {
        if ($deprecationFile->getExtension() !== 'php') continue;
        $deprecationSource = (string)file_get_contents($deprecationFile->getPathname());
        if (preg_match('/(?<![\w\'"])(curl_close|curl_share_close|finfo_close|imagedestroy)\s*\(|\((integer|boolean|double|binary)\)/', $deprecationSource, $deprecated)) {
            $errors[] = str_replace('\\', '/', substr($deprecationFile->getPathname(), strlen($root) + 1)) . " uses {$deprecated[0]}, deprecated in PHP 8.5";
        }
    }
}
$testRunnerLines = count(file($root . '/cli/TestSuite.php') ?: []);
if ($testRunnerLines > 100) $errors[] = "cli/TestSuite.php lines {$testRunnerLines} exceeds budget 100";
// Thematic *Scenario.php modules are listed in cli/TestSuite.php; *Regression.php files are discovered by
// cli/tests/RegressionSuite.php, so adding either kind needs no change here.
$scenarioFiles = glob($root . '/cli/tests/scenarios/*Scenario.php') ?: [];
$testSuiteSource = (string)file_get_contents($root . "/cli/TestSuite.php");
foreach ($scenarioFiles as $scenarioFile) {
    if (!str_contains($testSuiteSource, "'" . basename($scenarioFile) . "'")) $errors[] = basename($scenarioFile) . " is not run by cli/TestSuite.php";
    $scenarioLines = count(file($scenarioFile) ?: []);
    if ($scenarioLines > 1800) {
        $errors[] = basename($scenarioFile) . " lines {$scenarioLines} exceeds budget 1800";
    }
}

require_once $root . '/src/autoload.php';
foreach ([ErpAdapter::class, PimAdapter::class, WmsAdapter::class] as $contract) {
    if (!interface_exists($contract)) $errors[] = "Missing extension contract: {$contract}";
}
if (!is_subclass_of(IntegrationAdapter::class, ErpAdapter::class, true)
    || !is_subclass_of(IntegrationAdapter::class, PimAdapter::class, true)
    || !is_subclass_of(IntegrationAdapter::class, WmsAdapter::class, true)) {
    $errors[] = 'IntegrationAdapter must compose ERP, PIM, and WMS contracts';
}
$events = DomainEvents::all();
if (count($events) !== count(array_unique($events))) $errors[] = 'Domain event names must be unique';
foreach ($events as $event) {
    if (!preg_match('/^[a-z][a-z0-9_.-]{1,190}$/', $event)) $errors[] = "Invalid domain event name: {$event}";
}

if ($errors !== []) {
    foreach ($errors as $error) fwrite(STDERR, "[FAIL] {$error}\n");
    exit(1);
}

printf("Static analysis passed: %d PHP files, %d stable domain events, %d thin entrypoints, %d bounded-context modules.\n", count($phpFiles), count($events), count($entrypointBudgets), count($architectureBudgets));
