#!/bin/bash
A=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r76/acc
export TMPDIR=$A/tmp PATH=/opt/mariadb-client/bin:$PATH
declare -A P=([sq]=18901 [my]=18902 [ma]=18903)
for l in "$@"; do
 pgrep -f "php -S 127.0.0.1:${P[$l]} " >/dev/null || (cd $A/app-$l && setsid nohup php -S 127.0.0.1:${P[$l]} tests/e2e/router.php >> $A/php-$l.log 2>&1 &)
done
pgrep -f "php -S 127.0.0.1:18909 " >/dev/null || (cd $A/app-sq && setsid nohup php -S 127.0.0.1:18909 tests/e2e/mock-gateway.php >> $A/gw.log 2>&1 &)
