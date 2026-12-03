<?php
// R72: checkout page total (quoted_total) vs checkoutExecute total.
require_once __DIR__ . '/lib50.php';
require_once R36_ROOT . '/src/Entrypoints/Storefront/CheckoutPages.php';
$GLOBALS['t'] = static fn(string $key): string => I18n::t($key);

/** Render the checkout form as the browser would after "Recalculate" with $post; returns quoted_total (int) or null + html. */
function r72_preview(array $post): array {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $post + ['checkout_refresh' => '1', 'csrf_token' => Security::csrfToken()];
    VatService::reset();
    $html = renderCheckout();
    $_POST = [];
    $q = preg_match('/name="quoted_total" value="(\d+)"/', $html, $m) ? (int)$m[1] : null;
    return [$q, $html];
}
