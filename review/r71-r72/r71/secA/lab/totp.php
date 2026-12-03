<?php
// totp.php SHOPDIR ENCRYPTED_SECRET_OR_USERNAME [offset]
chdir($argv[1]); require $argv[1] . '/src/autoload.php';
$enc = $argv[2];
if (strlen($enc) < 40) { $enc = Db::get()->query("select totp_secret_encrypted from admin_accounts where username=" . Db::get()->quote($enc))->fetchColumn(); }
$m = new ReflectionMethod('AdminIdentity', 'decrypt'); $m->setAccessible(true); $secret = $m->invoke(null, $enc);
$r = new ReflectionClass('Totp'); 
foreach ($r->getMethods() as $mm) if ($mm->isStatic()) $names[] = $mm->getName();
$t = time() + 30 * (int)($argv[3] ?? 0);
if (method_exists('Totp', 'code')) { echo Totp::code($secret, $t), "\n"; exit; }
fwrite(STDERR, implode(',', $names) . "\n");
