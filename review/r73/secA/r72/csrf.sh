#!/bin/sh
# csrf.sh jar [page] [port]
P=${3:-18500}
curl -s -c $1 -b $1 "http://127.0.0.1:$P/admin.php?p=${2:-my_account}" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//'
