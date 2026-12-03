<?php
// wide.php <root> <release> : over-approximating reachability from unapplied migrations (static, instance-by-name, new X)
[$_, $root, $rel] = $argv;
$fx = json_decode(file_get_contents("$root/cli/tests/fixtures/updater-preloaded-api.json"), true)['releases'][$rel];
$pre = $fx['classes']; $applied = array_flip($fx['migrations']);
$skip = array_flip(['prepare','execute','query','fetch','fetchall','fetchcolumn','exec','begintransaction','commit','rollback','intransaction','lastinsertid','quote','getattribute','setattribute','bindvalue','bindparam','rowcount','closecursor','format','modify','gettimestamp','settimezone','settime','setdate','gettimezone','getname','getmessage','getcode','getprevious','gettraceasstring','getline','getfile']);
require "$root/src/autoload.php";
$funcs = []; $byName = [];
function parse(string $file, ?string $forced, array &$funcs, array &$byName): array {
  $t = array_values(array_filter(token_get_all(file_get_contents($file)), fn($x) => !is_array($x) || !in_array($x[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])));
  $class = $forced; $depth = 0; $cd = null; $fn = null; $fd = null; $ec = false; $ef = false; $keys = [];
  for ($i = 0, $n = count($t); $i < $n; $i++) {
    $x = $t[$i];
    if (!is_array($x)) {
      if ($x === '{') { $depth++; $ec = false; if ($class !== null && $cd === null) $cd = $depth; if ($fn !== null && $fd === null) $fd = $depth; }
      elseif ($x === '}') { if ($fn !== null && $depth === $fd) { $fn = null; $fd = null; } if ($cd !== null && $depth === $cd) { $cd = null; if ($forced === null) $class = null; } $depth--; }
      elseif ($x === ';' && $fn !== null && $fd === null) $fn = null;
      continue;
    }
    [$id, $tx, $ln] = $x;
    if (in_array($id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) { $depth++; continue; }
    if (in_array($id, [T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM]) && $forced === null && !(is_array($t[$i-1] ?? null) && $t[$i-1][0] === T_DOUBLE_COLON)) { if (!(is_array($t[$i-1] ?? null) && $t[$i-1][0] === T_NEW)) $ec = true; continue; }
    if ($id === T_STRING && $ec) { $class = $tx; $ec = false; continue; }
    if ($id === T_FUNCTION) { $ef = true; continue; }
    if ($ef) { $ef = false; if ($id === T_STRING && $class !== null && $fn === null) { $fn = "$class::$tx"; $funcs[$fn] = ['calls' => [], 'file' => $file]; $byName[strtolower($tx)][] = $fn; $keys[] = $fn; continue; } }
    if ($fn === null) continue;
    $nx = $t[$i+1] ?? null;
    if (in_array($id, [T_STRING, T_STATIC, T_NAME_FULLY_QUALIFIED]) && is_array($nx) && $nx[0] === T_DOUBLE_COLON) {
      $m = $t[$i+2] ?? null;
      if (is_array($m) && in_array($m[0], [T_STRING, T_CLASS, T_VARIABLE])) {
        $c = ltrim($tx, '\\'); $c = in_array(strtolower($c), ['self','static']) ? $class : (strtolower($c) === 'parent' ? '*' : $c);
        $funcs[$fn]['calls'][] = [$c . '::' . ltrim($m[1], '$'), $m[2]];
      }
      continue;
    }
    if (in_array($id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && is_array($nx) && $nx[0] === T_STRING) {
      $c = (is_array($t[$i-1]) && $t[$i-1][1] === '$this') ? $class : '*';
      $funcs[$fn]['calls'][] = [$c . '::' . $nx[1], $nx[2]];
      continue;
    }
    if ($id === T_NEW && is_array($nx) && in_array($nx[0], [T_STRING, T_NAME_FULLY_QUALIFIED])) { $funcs[$fn]['calls'][] = [ltrim($nx[1], '\\') . '::__construct', $nx[2]]; continue; }
    // callables 'Class::method' or [Class::class, 'm'] handled by the static branch partially
  }
  return $keys;
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/src", FilesystemIterator::SKIP_DOTS)) as $f) if (str_ends_with($f, '.php')) parse((string)$f, null, $funcs, $byName);
$start = [];
foreach (glob("$root/migrations/*.php") as $m) { if (isset($applied[basename($m, '.php')])) continue; $start = array_merge($start, parse($m, 'mig:' . basename($m, '.php'), $funcs, $byName)); }
$extra = array_filter(explode(",", (string)getenv("WIDE_START"))); $start = $extra ?: $start;
$seen = []; $q = $start; $hits = []; $prev = [];
while ($q) {
  $k = array_shift($q); if (isset($seen[$k])) continue; $seen[$k] = true;
  foreach ($funcs[$k]['calls'] ?? [] as [$tg, $ln]) {
    [$c, $m] = explode('::', $tg, 2);
    $cands = $c === '*' ? array_keys($pre) : (isset($pre[$c]) ? [$c] : []);
    foreach ($cands as $pc) {
      $api = $pre[$pc];
      if (in_array($m, $api['methods']) || in_array($m, $api['constants']) || in_array($m, $api['props'] ?? []) || strtolower($m) === 'class') continue;
      if ($c === '*' && !method_exists($pc, $m)) continue; // name not a member of that class at all
      if ($c === '*' && !(new ReflectionClass($pc))->hasMethod($m)) continue;
      $rc = new ReflectionClass($pc); if (($rc->hasMethod($m) && $rc->getMethod($m)->getDeclaringClass()->isInternal()) || ($rc->hasConstant($m) && $rc->getReflectionConstant($m)->getDeclaringClass()->isInternal())) continue; // PHP's own (PDO)
      $ch=[$k]; $z=$k; while (isset($prev[$z]) && count($ch)<12) { $z=$prev[$z]; $ch[]=$z; } $hits[] = substr($funcs[$k]['file'], strlen($root) + 1) . ":$ln $c::$m (as $pc) via " . implode(' <- ', $ch);
    }
    if (isset($pre[$c])) continue;
    $next = $c === '*' ? (isset($skip[strtolower($m)]) ? [] : ($byName[strtolower($m)] ?? [])) : (isset($funcs[$tg]) ? [$tg] : []);
    foreach ($next as $nf) if (!isset($seen[$nf])) { $q[] = $nf; $prev[$nf] ??= $k; }
  }
}
echo "reached functions: ", count($seen), "\n";
foreach (array_unique($hits) as $h) echo "$h\n";
