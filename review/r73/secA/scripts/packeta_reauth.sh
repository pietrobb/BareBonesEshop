#!/bin/sh
# R71 #8 verification: the Packeta API key / sender change needs mail.manage in every store and the current password.
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r73/secA; P=18500
for who in "r73czmgr R73-czmanager-password czmgr" "r73owner R73-owner-password owner"; do set -- $who
  J=$W/out/$3.jar; sh $W/r72/login.sh $1 $2 $J >/dev/null
  for pw in "" "$2"; do
    T=$(sh $W/r72/csrf.sh $J shipping)
    curl -s -b $J -c $J -o /dev/null --data-urlencode "csrf_token=$T" --data-urlencode api_key=Attacker123456 --data-urlencode sender=evil \
      --data-urlencode "label_format=A6 on A6" --data-urlencode default_weight_kg=1 --data-urlencode "current_password=$pw" "http://127.0.0.1:$P/admin.php?p=shipping&action=packeta_save"
    echo "$3 pw='${pw:+set}': $(cat $W/tmp/barebones-e2e-a/packeta.json 2>/dev/null | tr -d '\n' | head -c 200) | $(curl -s -b $J "http://127.0.0.1:$P/admin.php?p=shipping" | grep -o 'flash flash-[a-z]*"[^>]*>[^<]*' | head -1)"
  done
done
