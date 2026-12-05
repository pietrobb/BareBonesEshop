#!/bin/bash
# R73 #1 sibling check: Admin users create / TOTP reset by an MFA actor with the password only (expected: refused).
. "$(dirname "$0")/lib.sh"
J=$W/out/mint.jar; DB=$W/tmp/barebones-e2e-a/db/shop.sqlite
login $J r74owner R74-owner-password "$(php $W/scripts/totp.php $W/shop $W/out/r74owner.totp)"
T=$(csrf $J admin_users); curl -s -b $J -c $J -o /dev/null -w "create admin (password only) %{http_code}\n" --data-urlencode "csrf_token=$T" --data-urlencode username=r74mint --data-urlencode role=owner --data-urlencode password=Mint-password-12345 --data-urlencode current_password=R74-owner-password "$B?p=admin_users&action=create"
flash $J admin_users
ID=$(php $W/scripts/q.php $DB "select id from admin_accounts where username='r74czmgr'" | grep -o '[0-9]*')
T=$(csrf $J admin_users); curl -s -b $J -c $J -o /dev/null -w "TOTP reset of r74czmgr (password only) %{http_code}\n" --data-urlencode "csrf_token=$T" --data-urlencode "account_id=$ID" --data-urlencode current_password=R74-owner-password "$B?p=admin_users&action=mfa"
flash $J admin_users
php $W/scripts/q.php $DB "select username, mfa_required from admin_accounts where username in ('r74mint','r74czmgr')"
