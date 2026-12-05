<?php
// R74: patterns PHP 8.5 deprecates, written in ways AuditRound73Php85Regression's token scan may not see.
function r74p1(): array { return [\PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY]; }       // leading backslash
function r74p2(?ReflectionProperty $r): void { $r?->setAccessible(true); }                         // nullsafe call
function r74p3(string $line): array { return \str_getcsv($line); }                                // fully qualified CSV call
function r74p4(SplFileObject $f): mixed { return $f->fgetcsv(); }                                  // SplFileObject method, no $escape
function r74p5(SplFileObject $f): void { $f->setCsvControl(','); }                                // SplFileObject::setCsvControl, no $escape
function r74p6(string $line): array { return str_getcsv($line, escape: ''); }                     // named $escape: fine, but counted as 2 arguments?
function r74p7(mixed $x): bool { return (boolean)$x; }                                            // 8.5: non-canonical cast
function r74p8(): string { return `echo hi`; }                                                   // 8.5: backtick operator
