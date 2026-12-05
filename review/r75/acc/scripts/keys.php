<?php
// literal I18n keys used in src/ and templates that no lang file defines
$root = $argv[1]; $langs = [];
foreach (['en','sk','cs','hu','de','pl','es'] as $l) $langs[$l] = require "$root/lang/$l.php";
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/src"));
foreach ($it as $f) { if (!str_ends_with($f, '.php')) continue; $src = file_get_contents($f);
  preg_match_all("/I18n::(?:t|format|tIn|formatIn)\\(\\s*'([a-z0-9_.]+)'/", $src, $m, PREG_OFFSET_CAPTURE);
  foreach ($m[1] as [$k, $off]) { $miss = array_keys(array_filter($langs, fn($d) => !array_key_exists($k, $d)));
    if ($miss) echo substr($f, strlen($root)+1), ':', substr_count(substr($src, 0, $off), "\n")+1, " $k missing in ", implode(',', $miss), "\n"; } }
