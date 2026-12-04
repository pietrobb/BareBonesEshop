<?php
// hold a maintenance window for N seconds (the lock lives with this process), then leave it
require $argv[1] . '/src/autoload.php'; MaintenanceMode::enter($argv[1], 'r73 acc test'); fwrite(STDOUT, "entered\n"); sleep((int)$argv[2]); MaintenanceMode::leave($argv[1]); fwrite(STDOUT, "left\n");
