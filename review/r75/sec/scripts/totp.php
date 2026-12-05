<?php require $argv[1] . '/src/Totp.php'; echo Totp::code(trim(file_get_contents($argv[2])));
