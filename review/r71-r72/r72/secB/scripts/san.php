<?php
chdir($argv[1]); require 'src/autoload.php';
foreach (array_slice($argv, 2) as $in) { echo $in, "\n  => ", Security::sanitizeRichHtml($in), "\n"; }
