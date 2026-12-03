#!/bin/bash
# login.sh JAR USER PASS [MFA]
J=$1; U=http://127.0.0.1:18672
rm -f $J
T=$(curl -s -c $J -b $J "$U/admin.php" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -H "Origin: http://127.0.0.1:18672" -o $J.body -w "login %{http_code} %{redirect_url}\n" -c $J -b $J --data-urlencode "csrf_token=$T" --data-urlencode admin_login=1 --data-urlencode "admin_username=$2" --data-urlencode "admin_password=$3" --data-urlencode "admin_mfa=${4:-}" "$U/admin.php"
