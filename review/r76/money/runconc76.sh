#!/bin/bash
# R76: conc75 canceldeliv (cancel of the rest vs the parcel's delivered webhook) repeated on MySQL 8.4 and MariaDB 11.4.
cd "$(dirname "$0")"; export TMPDIR=$PWD/tmp
for round in 1 2 3 4 5 6 7 8; do for port in 3307 3308; do
  echo "== round $round port $port"; SCEN=canceldeliv MYPORT=$port bash conc75.sh bbe_r76_money_c$port 25 2>&1 | grep -v '^LOG' | grep -E 'canceldeliv|^setup'
done; done
echo done
