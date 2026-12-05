#!/bin/bash
# R74 sec (LOW): backupsSecondFactor() exempts a restore whenever a restore's failed window is open (MaintenanceMode::recovery()),
# also for a session that did NOT sign in with the window's record: a command-line restore that failed leaves the window
# without a record (RestoreRun clears it), so adminAuth() takes the ordinary DB session, and its restore needs the password only.
. "$(dirname "$0")/lib.sh"
J=$W/out/stolen3.jar
SEC=$W/out/attacker.totp; [ -s $SEC ] || SEC=$W/out/r74owner.totp
login $J r74owner R74-owner-password "$(php $W/scripts/totp.php $W/shop $SEC)"
P1=$(rows $J | grep -v -i 'before\|restore' | head -1 | cut -d'|' -f1); echo "backup: $P1"
# baseline outside a window: restore with the password only is refused (the R73 fix)
T=$(csrf $J); curl -s -b $J -c $J -o /dev/null -w "restore w/o code, no window: %{http_code}\n" --data-urlencode "csrf_token=$T" --data-urlencode "path=$P1" --data-urlencode confirm_restore=1 --data-urlencode current_password=R74-owner-password "$B?p=backups&action=restore"
flash $J
# the window a failed `php cli/restore.php` leaves (failed, restore_scope, no admin sign-in record)
printf '{"failed":true,"reason":"cli/restore.php X was interrupted before it finished (simulated)","restore_scope":"files","since":"%s"}' "$(date -u +%FT%TZ)" > $W/shop/.maintenance
ls $W/tmp/barebones-e2e-a/restore-recovery 2>/dev/null
curl -s -o /dev/null -w "storefront during window: %{http_code}\n" http://127.0.0.1:$P/
T=$(csrf $J); echo "csrf in window: ${T:0:8}..."
curl -s -b $J -c $J -o /dev/null -w "restore w/o code, in window, DB session: %{http_code}\n" --data-urlencode "csrf_token=$T" --data-urlencode "path=$P1" --data-urlencode confirm_restore=1 --data-urlencode current_password=R74-owner-password "$B?p=backups&action=restore"
curl -s -b $J "$B?p=backups" | grep -o 'flash flash-[a-z]*"[^>]*>[^<]*' | head -3
tail -3 $W/tmp/barebones-e2e-a/logs/application.jsonl | grep -o '"message":"[^"]*"\|"event":"[^"]*"' | head
ls -la $W/shop/.maintenance 2>&1 | head -1
