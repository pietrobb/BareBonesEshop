<?php
// R75: more 8.5-deprecated forms for the R74 low 21 scan (cli/tests/scenarios/AuditRound73Php85Regression.php $r73pScan).
use PDO as Driver;
function r75q1(): int { return Driver::SQLITE_OPEN_READONLY; }                                   // aliased class name
function r75q2(PDO $db): mixed { return $db::MYSQL_ATTR_INIT_COMMAND; }                            // constant through an instance
class R75Pdo extends PDO { function f(): int { return self::SQLITE_OPEN_READONLY; } }               // self:: in a PDO subclass
function r75q3(array $l): array { return array_map(callback: 'str_getcsv', array: $l); }          // named callable argument
function r75q4(string $l): array { $f = 'str_getcsv'; return $f($l); }                             // callable in a variable
function r75q5(int $x): string { switch ($x) { case 1; return 'a'; default; return 'b'; } }        // 8.5: case/default with ';'
function r75q6(): string { return ord('ab') . chr(300); }                                         // 8.5: ord() of 2 bytes, chr() out of range
function r75q7(array $a): mixed { return $a[null] ?? array_key_exists(null, $a); }                // 8.5: null as an array offset
function r75q8(SplObjectStorage $s, object $o): bool { $s->attach($o); return $s->contains($o); }  // 8.5: SplObjectStorage::attach/contains
function r75q9(): void { $f = finfo_open(); finfo_close($f); $x = xml_parser_create(); xml_parser_free($x); }  // 8.5: no-op closers
function r75q10(): array { return \SplFileObject::class === 'x' ? [] : (new SplFileObject('php://memory'))->fgetcsv(...); } // first-class callable
