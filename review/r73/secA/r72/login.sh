#!/bin/sh
# login.sh user pass jar [port]
P=${4:-18500}; J=$3
rm -f $J
T=$(curl -s -c $J -b $J http://127.0.0.1:$P/admin.php | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -c $J -b $J -o /dev/null -w "login %{http_code} %{redirect_url}\n" --data-urlencode "csrf_token=$T" --data-urlencode "admin_login=1" --data-urlencode "admin_username=$1" --data-urlencode "admin_password=$2" http://127.0.0.1:$P/admin.php
