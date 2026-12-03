#!/bin/bash
# login.sh <base> <cookiejar>
B=$1; J=$2; rm -f $J
T=$(curl -s -c $J -b $J $B/admin.php | grep -oE 'name="csrf_token" value="[0-9a-f]+"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -c $J -b $J -o /dev/null -w "login %{http_code}\n" --data-urlencode "admin_login=1" --data-urlencode "csrf_token=$T" --data-urlencode "return_to=/admin.php" --data-urlencode "admin_username=opsadmin" --data-urlencode 'admin_password=R72-ops-Admin-pass!' --data-urlencode "admin_mfa=" $B/admin.php
