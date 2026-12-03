<?php
$innermost = '/\{\{#if\s+(\w+)\}\}((?:(?!\{\{#if\s|\{\{\/if\}\}).)*+)\{\{\/if\}\}/s';
foreach ([1000, 10000, 50000, 100000, 500000, 2000000] as $n) {
  $tpl = '{{#if a}}' . str_repeat('x', $n) . '{{/if}}';
  $r = preg_replace_callback($innermost, fn($m) => 'OK', $tpl, -1, $c);
  echo $n, ' => ', $r === null ? 'NULL ' . preg_last_error_msg() : strlen($r), "\n";
}
