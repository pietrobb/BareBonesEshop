#!/bin/bash
A=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/acc
export TMPDIR=$A/tmp
declare -A P=([sk]=18571 [hu]=18572 [de]=18573 [cs]=18574)
for l in ${LANGS:-sk hu de cs}; do
 pgrep -f "php .*-S 127.0.0.1:${P[$l]}" >/dev/null || (cd $A/app-$l && TMPDIR=$A/tmp INST=$l setsid nohup php -d upload_max_filesize=50M -d post_max_size=60M -d auto_prepend_file=$A/scripts/packeta-mock.php -S 127.0.0.1:${P[$l]} router.php >> $A/php-$l.log 2>&1 &)
done
pgrep -f "smtpsink.py 18579" >/dev/null || setsid nohup python3 $A/scripts/smtpsink.py 18579 $A/mail > $A/smtp.log 2>&1 &
