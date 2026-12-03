#!/bin/bash
# finding 4 scenario: sc63.sh sqlite|mysql
cd "$(dirname "$0")"; d=$1; rm -rf tmp/ui63*
php ui63.php $d setup 0 399 1500 600 2>&1 | tail -1
r() { o=$1; sku=$2; q=$3; ch=$4; id=$(php ui63.php $d ret $o $sku $q | sed -n 's/^rma //p'); echo "## o$o ret $sku x$q rma=$id choice=$ch"; php ui63.php $d post $id $ch 2>&1 | grep -v "^   tx\|cn_check" | sed 's/^/   /'; php ui63.php $d state $o; }
r 1 C5 1 ''; r 1 C5 1 ''; r 1 A23 1 ''
r 2 C5 1 keep; r 2 A23 1 keep; r 2 C5 1 keep
r 3 C5 2 deduct; r 3 A23 1 keep
r 4 A23 1 keep; r 4 C5 1 deduct; r 4 C5 1 deduct
for o in 1 2 3 4; do echo "== o$o timeline"; php ui63.php $d order $o; php ui63.php $d post 0 2>/dev/null | grep -o 'cn_check.*' | head -0; done
