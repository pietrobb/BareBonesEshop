#!/bin/bash
# mailretry.sh <tree>: run the worker over ~25 s with the SMTP port closed, then show which mail jobs are dead-lettered
T=$1; L=$(dirname $0)
php $L/mailretry2.php $T setup
for w in 0 6 18; do sleep $w; (cd $T && php cli/worker.php --once >/dev/null 2>&1); done
php $L/mailretry2.php $T status
