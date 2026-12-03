#!/bin/bash
# killrestore.sh PATH DELAY_AFTER_MARKER
L=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/secA/lab; cd $L
T=$(./csrf.sh owner.jar)
curl -s -o /dev/null -w "restore %{http_code}\n" -H "Origin: http://127.0.0.1:18672" -c owner.jar -b owner.jar --data-urlencode "csrf_token=$T" --data-urlencode current_password=OwnerPass-123456 --data-urlencode "path=$1" -d confirm_restore=1 "http://127.0.0.1:18672/admin.php?p=backups&action=restore" &
for i in $(seq 1 400); do [ -e shop/.maintenance ] && break; sleep 0.05; done
sleep $2; kill -9 $(cat srv.pid); echo killed; wait
cat shop/.maintenance; echo; ls -la bareboneseshop-private/restore-recovery/
