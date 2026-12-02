<?php

// R70 (review round 29, low): when PCRE gave up on an e-mail template (backtrack or JIT limit), the {{#if}} pass
// stopped and the {{var}} pass then blanked the {{#if}}/{{else}}/{{/if}} tags: both branches went out (a business
// buyer told they may withdraw); a failed pass cast to '' sent an empty message. The renderer now refuses instead,
// so the mail job fails and is retried rather than sending the wrong text.
echo "\n--- R70: the mail renderer refuses a template PCRE could not process ---\n";

$r70pTpl = '<p>Hi {{name}}</p>{{#if business_purchase}}<p>R70P business: no withdrawal</p>{{else}}<p>R70P you may withdraw within 14 days</p>{{/if}}';
$r70pVars = ['name' => 'Eva', 'business_purchase' => true];
assert_equals('<p>Hi Eva</p><p>R70P business: no withdrawal</p>', MailService::renderString($r70pTpl, $r70pVars),
    'R70 renderer: within the PCRE limits the business branch alone is rendered');

$r70pJit = ini_get('pcre.jit');
$r70pLimit = ini_get('pcre.backtrack_limit');
$r70pOutcomes = [];
try {
    ini_set('pcre.jit', '0');
    foreach (['1', '2', '3', '5', '8', '12', '20', '50'] as $r70pBudget) {
        ini_set('pcre.backtrack_limit', $r70pBudget);
        try {
            $r70pOutcomes[$r70pBudget] = 'rendered: ' . MailService::renderString($r70pTpl, $r70pVars);
        } catch (RuntimeException $e) {
            $r70pOutcomes[$r70pBudget] = str_contains($e->getMessage(), 'could not be rendered') ? 'refused' : 'other: ' . $e->getMessage();
        }
    }
} finally {
    ini_set('pcre.backtrack_limit', (string)$r70pLimit);
    ini_set('pcre.jit', (string)$r70pJit);
}
// How far PCRE gets within a budget depends on its version and on JIT (patterns compiled earlier stay cached), so
// each budget may render or refuse; what it may never do is send anything but the business branch.
assert_equals('refused', $r70pOutcomes['1'], 'R70 renderer: with no PCRE budget left the template is refused');
assert_equals([], array_filter($r70pOutcomes, static fn(string $outcome): bool => $outcome !== 'refused'
        && $outcome !== 'rendered: <p>Hi Eva</p><p>R70P business: no withdrawal</p>'),
    'R70 renderer: a template PCRE gives up on is refused, never sent wrong (was: both branches, the withdrawal promise to a business buyer, or an empty message)');
assert_equals('<p>Hi Eva</p><p>R70P business: no withdrawal</p>', MailService::renderString($r70pTpl, $r70pVars),
    'R70 renderer: with the limits restored the same template renders again');
